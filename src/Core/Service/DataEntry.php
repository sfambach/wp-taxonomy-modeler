<?php declare(strict_types=1);

namespace Taxmod\Core\Service;

use Taxmod\Core\Exception\NotYetStorable;
use Taxmod\Core\Exception\ConcurrentChange;
use Taxmod\Core\Model\RecordStamp;
use Taxmod\Core\Model\Branch;
use Taxmod\Core\Model\FrozenState;
use Taxmod\Core\Model\Node;
use Taxmod\Core\Model\NodeClass\Choice;
use Taxmod\Core\Model\NodeClass\Constant;
use Taxmod\Core\Model\NodeClass\Unit;
use Taxmod\Core\Model\NodeRecord;
use Taxmod\Core\Model\RecordType;
use Taxmod\Core\Model\RelationKind;
use Taxmod\Core\Model\ReferenceSpace;
use Taxmod\Core\Model\Relation;
use Taxmod\Core\Model\RelationRecord;
use Taxmod\Core\Model\Storage;
use Taxmod\Core\Model\TypedValue;
use Taxmod\Core\Port\Presets;
use Taxmod\Core\Privacy\Confidentiality;
use Taxmod\Core\Repository\Changelog;
use Taxmod\Core\Repository\Clock;
use Taxmod\Core\Repository\FrameworkNodes;
use Taxmod\Core\Repository\NodeRepository;
use Taxmod\Core\Repository\RecordRepository;
use Taxmod\Core\Repository\RelationRepository;

/**
 * Entering something against a model, and finding it again.
 *
 * ⚠️ **Where a value goes is not a choice either** (D-232, D-938). A simple type or a choice
 * answers for itself; for everything else the edge says where the value is kept:
 *
 * ```mermaid
 * flowchart LR
 *   T["edge and target"] --> D["Data Types → inside the record, by path"]
 *   T --> K["Constants, choices → a reference to a node"]
 *   T --> M["aggregation → a reference to a record"]
 *   T --> C["composition → records of its own"]
 * ```
 *
 * ⚠️ **Multiplicity plays no part in it.** Five integers are five **paths** in one record, not
 * five records (D-232).
 *
 * @see docs/NewConcept/10-domain-core.md
 */
final class DataEntry
{
    /** Wie tief der Abstieg in geschachtelte Teile geht -- ein Knoten kann auf sich selbst zeigen. */
    private const TEILE_TIEFSTENS = 4;

    /*
     * ⚠️ *Hier nahm der Dienst zusaetzlich einen `Settings` entgegen, um `persistent` aufzuloesen.
     * **Der Schluessel ist mit D-538 gefallen und die Tabelle mit D-579** — was nicht speichert,
     * sagt seither die Art der Kante.*
     */
    public function __construct(
        private readonly RecordRepository $records,
        private readonly RelationRepository $relations,
        private readonly NodeRepository $nodes,
        private readonly FrameworkNodes $framework,
        private readonly Clock $clock,
        /**
         * Das Änderungsbuch dieses Dienstes — **es gab keines, und das war die gröbere Hälfte der
         * Lücke** ([D-634](../../../docs/NewConcept/90-decision-log.md)).
         *
         * ⚠️ *Gemessen: **4 354 Schattenzeilen bei Datensatzwerten und null Chronikzeilen** — wer
         * einen Wert änderte, erzeugte keine Chronik. Der Schatten wusste alles, das Buch nichts.*
         *
         * ⚠️ *Nachgestellt und nullbar wie bei {@see Labels}, damit die vorhandenen Aufrufer
         * weiterlaufen; der Rand ({@see \Taxmod\WordPress\Plugin}) reicht es durch.*
         */
        private readonly ?Changelog $changelog = null,
        /**
         * Was ein Feld schon trägt, bevor jemand etwas eingetragen hat — {@see Presets}.
         *
         * ⚠️ **Es gibt sie, weil der Datensatz beim **ersten Schreiben** entsteht**
         * ([D-609](../../../docs/NewConcept/90-decision-log.md), sein Wort: *«ein Datensatz entsteht
         * beim ersten Schreiben, nicht beim Ansehen? ja bitte»*). *Genau dort muss die Id des
         * angemeldeten Benutzers hinein — sein Wort zu `user_ref`: «bei Anlegen gibt es noch keinen
         * Datensatz, dann muss hier automatisch die Benutzer-Id hinterlegt werden, damit sie beim
         * Speichern in den Datensatz kommt» ([D-649](../../../docs/NewConcept/90-decision-log.md)).*
         *
         * ⚠️ *Nachgestellt und nullbar wie das Änderungsbuch: ohne die Naht entsteht der Satz wie
         * bisher, nur ohne Vorbelegung.*
         */
        private readonly ?Presets $presets = null,
        /** D-1208: which fields carry «Variante von» and «Je Variante». Without it nothing is locked. */
        private readonly ?\Taxmod\Core\Port\FieldAddons $addons = null,
    ) {
    }

    /** @var \Psr\EventDispatcher\EventDispatcherInterface|null Where model changes are sent; by default the one listener that writes the chronicle. */
    private ?\Psr\EventDispatcher\EventDispatcherInterface $events = null;

    /** Send model changes to this dispatcher instead of the chronicle's own (renderer plan step 3, D-1424). */
    public function sendingTo(\Psr\EventDispatcher\EventDispatcherInterface $events): static
    {
        $this->events = $events;

        return $this;
    }

    /**
     * A change in the model, sent as its event; the chronicle's listener writes it and names the act (plan step 3, D-631).
     * Same parameters as {@see \Taxmod\Core\Repository\Changelog::record()}, so every report stays row for row what it was.
     */
    private function report(int $ownerId, string $ownerKind, string $what, ?string $before, ?string $after, ?int $version, ?int $changeGroupId = null): int
    {
        return $this->dispatched(\Taxmod\Core\Event\ModelChanged::of($ownerKind, $ownerId, $what, $before, $after, $version, $changeGroupId))->act();
    }

    /** @template T of object @param T $event @return T */
    private function dispatched(object $event): object
    {
        $this->events ??= \Taxmod\Core\Event\JournalListener::dispatcherFor($this->changelog ?? throw new \LogicException('No chronicle.'));
        $this->events->dispatch($event);

        return $event;
    }

    /** @var array<int, array{variantOf: int, own: array<int, true>}> node id → its variant fields, asked once */
    private array $variantFields = [];

    /**
     * Refuse a value a variant does not hold itself, and a parent link that breaks the rules (D-1208): one parent, no
     * variant of a variant, no variant of itself.
     */
    private function refuseNotOwn(NodeRecord $record, Relation $relation, ?TypedValue $value = null): void
    {
        ['variantOf' => $variantOf, 'own' => $own] = $this->variantFieldsOf($record->nodeId);

        if ($variantOf === 0 || isset($own[$relation->id]) || $this->derived) {
            return;
        }

        if ($relation->id === $variantOf) {
            $parent = $value === null || $value->isNothing() ? 0 : (int) ($value->reference ?? $value->int ?? 0);
            $known  = [];

            foreach ($parent === 0 ? [] : $this->valuesOn($parent, $variantOf, '') as $row) {
                $known[$parent] = (int) ($row->value->reference ?? $row->value->int ?? 0);
            }

            foreach ($this->records->findByRelationValue($variantOf, TypedValue::ofRecordReference($record->id)) as $child) {
                $known[$child] = $record->id;
            }

            foreach (\Taxmod\Core\Model\Variants::complaints($record->id, $parent, array_filter($known)) as $why) {
                throw NotYetStorable::thatCannotBeAVariant($record->id, $parent, $why);
            }

            unset($this->parentOf[$record->id]);

            return;
        }

        if (! array_key_exists($record->id, $this->parentOf)) {
            $this->parentOf[$record->id] = 0;

            foreach ($this->valuesOn($record->id, $variantOf, '') as $row) {
                $this->parentOf[$record->id] = (int) ($row->value->reference ?? $row->value->int ?? 0);
            }
        }

        $parent = $this->parentOf[$record->id];

        if ($parent === 0) {
            return;
        }

        // A form sends every field back; a value already stored is no change, so it does not block the save.
        foreach ($value === null ? [] : $this->valuesOn($record->id, $relation->id, '') as $row) {
            if ($row->value->rawValue() === $value->rawValue()) {
                return;
            }
        }

        throw NotYetStorable::thatFieldIsTheParents($relation->name, $parent);
    }

    /** @var array<int, int> record id → its parent, 0 for none; read once per record and write path (CD-7) */
    private array $parentOf = [];

    /**
     * Which field of a node is «Variante von» and which carry «Je Variante» (D-1208); 0 and none without variants.
     *
     * @return array{variantOf: int, own: array<int, true>}
     */
    public function variantFieldsOf(int $nodeId): array
    {
        if (isset($this->variantFields[$nodeId])) {
            return $this->variantFields[$nodeId];
        }

        $variantOf = 0;
        $own       = [];
        $model     = $this->addons === null ? null : $this->nodes->byId($nodeId);
        $fields    = $model === null ? [] : $this->relations->fieldRelationsOf($this->framework->inheritanceOwnersOf($model));

        foreach ($fields === [] ? [] : $this->addons->addonNamesAt(array_values($fields)) as $relation => $names) {
            if (in_array(\Taxmod\Core\Addon\VariantOfAddon::NAME, $names, true)) {
                $variantOf = (int) $relation;
            }

            if (in_array(\Taxmod\Core\Addon\VariantAddon::NAME, $names, true)) {
                $own[(int) $relation] = true;
            }
        }

        return $this->variantFields[$nodeId] = ['variantOf' => $variantOf, 'own' => $own];
    }

    /**
     * Was nach jedem geschriebenen Wert geschieht — der Rand hängt hier das Neuschreiben der Zusammenfassungen ein
     * ([D-885](../../../docs/NewConcept/90-decision-log.md), sein Wort: «bei jeder Änderung muss es natürlich neu geschrieben werden»).
     *
     * @var (\Closure(list<int>): void)|null
     */
    private ?\Closure $nachSchreiben = null;

    /** ⚠️ *Der Nachlauf schreibt selbst, und sein Schreiben darf ihn nicht wieder auslösen.* */
    private bool $imNachlauf = false;

    /**
     * Records touched while {@see self::followUpOnce()} runs, waiting for the one follow-up at its end; null outside it.
     *
     * @var array<int, true>|null
     */
    private ?array $gesammelt = null;

    /** @param (\Closure(list<int>): void)|null $was */
    public function afterWrite(?\Closure $was): void
    {
        $this->nachSchreiben = $was;
    }

    /**
     * Run `$was` and give the records it touched to the follow-up once at its end, all together, instead of once per value.
     *
     * ⚠️ *Measured 24.12.2026 (slow pages tile, «Manufacturing finish» 10 s live, 2 729 statements): one change list writes dozens of
     * values, and each woke the follow-up for its record — the holders three steps up and the calculated fields read and written anew
     * for every value, a quarter of all statements. The values a change list writes are one change; their derived fields follow it
     * once, from the stand after the last value. Nested calls join the outermost; nothing follows when `$was` throws, since its
     * writes are rolled back.*
     *
     * @template T
     * @param  \Closure(): T $was
     * @return T
     */
    public function followUpOnce(\Closure $was): mixed
    {
        if ($this->gesammelt !== null || $this->nachSchreiben === null || $this->imNachlauf) {
            return $was();
        }

        $this->gesammelt = [];

        try {
            $ergebnis = $was();
            $saetze   = array_keys($this->gesammelt);
        } finally {
            $this->gesammelt = null;
        }

        $this->rewriteDerivedOf(array_map('intval', $saetze));

        return $ergebnis;
    }

    /**
     * D-1391: the derived fields (calculated, summary) of these records written anew — for a change of the settings they derive from,
     * which touches no record itself. Same follow-up as a write, once for all.
     *
     * @param list<int> $recordIds
     */
    public function rewriteDerivedOf(array $recordIds): void
    {
        $recordIds = array_values(array_filter(array_unique($recordIds), static fn (int $id): bool => $id > 0));

        if ($this->nachSchreiben === null || $this->imNachlauf || $recordIds === []) {
            return;
        }

        $this->imNachlauf = true;

        try {
            ($this->nachSchreiben)($recordIds);
        } finally {
            $this->imNachlauf = false;
        }
    }

    /**
     * Run `$was` as part of the follow-up: what it writes does not wake the follow-up again.
     *
     * ⚠️ *D-1633 (for D-1627), measured 01.12. on 3 000 lots: `set_addons` recalculated every lot, and each derived write woke the follow-up for
     * its own record again — 144 106 statements and 105 s for one act, the live server stopped at 60 s. The recalculation is the
     * follow-up; its writes are not new changes to follow.*
     *
     * @template T
     * @param  \Closure(): T $was
     * @return T
     */
    public function asFollowUp(\Closure $was): mixed
    {
        if ($this->imNachlauf) {
            return $was();
        }

        $this->imNachlauf = true;

        try {
            return $was();
        } finally {
            $this->imNachlauf = false;
        }
    }

    /** Ein Satz wurde angefasst — der Nachlauf bekommt ihn, einmal und ohne sich selbst zu wecken. */
    private function angefasst(int $recordId): void
    {
        if ($this->nachSchreiben === null || $this->imNachlauf || $recordId <= 0) {
            return;
        }

        if ($this->gesammelt !== null) {
            $this->gesammelt[$recordId] = true;

            return;
        }

        $this->imNachlauf = true;

        try {
            ($this->nachSchreiben)([$recordId]);
        } finally {
            $this->imNachlauf = false;
        }
    }

    /**
     * Eine Zeile ins Änderungsbuch — der einzige Weg dieses Dienstes dorthin.
     *
     * ⚠️ **Die Version ist Pflicht und wird an jeder Stelle vom Speicher erfragt**
     * ([D-634](../../../docs/NewConcept/90-decision-log.md)): *{@see RecordRepository::putValue()} und
     * die drei Vergess-Wege geben sie zurück, weil `RelationRecord` sie nicht trägt. **Geraten wird sie
     * nirgends.***
     *
     * ⚠️ *Der Betreff ist der **Datensatz**, nicht die Wertzeile: so steht die Geschichte eines Satzes
     * an einer Stelle beieinander, und die Adresse innerhalb des Satzes trägt der Zustand als `path`.
     * Die Version bleibt die der geänderten Zeile.*
     */
    private function melden(
        int $ownerId,
        string $ownerKind,
        string $what,
        ?string $before,
        ?string $after,
        ?int $version,
    ): void {
        if ($this->changelog !== null) {
            $this->report($ownerId, $ownerKind, $what, $before, $after, $version);
        }

        // ⚠️ *Only a change that changed something moves the record (like `Identity::$version`): the same value saved again — every
        // autosave of an untouched field — must not turn the next person's save into a conflict.*
        if ($before !== $after) {
            $this->stamped($ownerId, $ownerKind);
        }
    }

    /**
     * Records whose version this request has already raised — once per record is enough to tell any other reader (D-1148).
     *
     * @var array<int, true>
     */
    private array $gestempelt = [];

    /**
     * A value or a part changed, so the record that owns it changes its version ([D-089](../../../docs/NewConcept/90-decision-log.md),
     * [D-1148](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *A `record` entry raised the version itself (create, move, retype, remove); only a `record_value` entry needs the touch. Once
     * per request: a save of twelve fields is one change to the record, not twelve.*
     */
    private function stamped(int $recordId, string $ownerKind): void
    {
        if ($recordId <= 0 || isset($this->gestempelt[$recordId])) {
            return;
        }

        $this->gestempelt[$recordId] = true;

        if ($ownerKind === 'record_value') {
            $this->records->touch($recordId);
        }
    }

    /**
     * Refuse the write when any of these records moved on since they were read ([D-1148](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Called first in the act, inside its transaction: the rows stay locked to the commit, so two saves of one record cannot both
     * pass. Nothing is written when it refuses, and the exception names what changed for the conflict dialog.*
     *
     * @throws ConcurrentChange
     */
    public function claim(RecordStamp $stamp): void
    {
        if ($stamp->isEmpty()) {
            return;
        }

        $changed = $stamp->changedAgainst($this->records->versionsOf($stamp->ids(), true));

        if ($changed !== []) {
            throw ConcurrentChange::onRecords($changed);
        }
    }

    /**
     * The versions of these records as stored now — what a form carries, and what a quiet save hands back to it.
     *
     * @param list<int> $ids
     */
    public function stampOf(array $ids): RecordStamp
    {
        return new RecordStamp($this->records->versionsOf($ids));
    }

    /**
     * Was eine Wertzeile für die Chronik einfriert — Adresse und Wert, im Format aller anderen
     * Melder ({@see FrozenState}).
     *
     * ⚠️ *`value` steht zuletzt, weil es das einzige Feld ist, das Leerzeichen enthalten darf; jede
     * andere Reihenfolge wird von {@see FrozenState::of()} abgewiesen.*
     *
     * ⚠️ **Das Feld heisst `relation`, seit die Adresse eine Kante ist** (Fassung 39, TASK-002,
     * [D-667](../../../docs/NewConcept/90-decision-log.md)). *Die alten Einträge behalten `path` —
     * Geschichte wird nicht umgeschrieben ([D-065](../../../docs/NewConcept/90-decision-log.md)),
     * dieselbe Regel wie beim Umbenennen von `kind` zu `record_type` (TASK-015). **Sie tragen
     * dieselbe Zahl**: jeder gemessene Pfad war die Kanten-Id.*
     */
    private function wertZustand(int $recordId, int $relationId, string $locale, ?TypedValue $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return FrozenState::of([
            'record'   => $recordId,
            'relation' => $relationId,
            'locale'   => $locale,
            'type'     => $value->typeName(),
            'value'    => $value->rawValue(),
        ])->write();
    }

    /** Was ein Datensatz für die Chronik einfriert. */
    private function satzZustand(NodeRecord $record): string
    {
        return FrozenState::of([
            'node'          => $record->nodeId,
            'node_version'  => $record->nodeVersion,
            // ⚠️ *Der Schlüssel heisst wie die Spalte, seit sie `record_type` heisst (TASK-015).
            // **Die alten Einträge behalten `kind`** — Geschichte ist eingefroren
            // ([D-065](../../../docs/NewConcept/90-decision-log.md)), dieselbe Regel wie beim
            // Eintrag «field type set».*
            'record_type'   => $record->recordType->value,
        ])->write();
    }

    /**
     * Whether values given through this attribute are kept at all.
     *
     * ⚠️ **The teeth behind [D-378](../../../docs/NewConcept/90-decision-log.md).** The owner brought
     * the distinction from object orientation — *there are attributes that get persisted and ones
     * that do not; a multiplicator is not persistent* — and a flag nothing enforces is decoration.
     * **So a write through a non-persistent attribute is refused rather than dropped**: dropping it
     * silently would let a form appear to save and lose the value, which is worse than either
     * storing it or saying no.
     *
     * ⚠️ *Resolved along the ordinary chain, so a **type** may declare itself non-persistent once and
     * every attribute using it inherits that — the owner's arrangement.*
     */
    public function keepsValues(Relation $relation): bool
    {
        // ⚠️ **Die Art der Kante sagt es** ([D-538](../../../docs/NewConcept/90-decision-log.md)).
        // *Seine Herleitung: «für den Benutzer werden ja nur die **Felder** gespeichert, nicht die
        // Settings, weil die Settings Eigenschaften des Modells sind.» **Damit können «nicht
        // speichernd» und «ist eine Einstellung» nie auseinanderfallen** — und zwei Angaben, die nie
        // widersprechen können, sind eine.*
        if ($relation->isSetting()) {
            return false;
        }

        // ⚠️ **Hier stand bis zum 2026-08-30 ein Lauf durch die Auflösungskette, und er ist
        // ersatzlos weg.** *Er las den Schlüssel `persistent`, dessen 148 Zeilen mit
        // [D-538](../../../docs/NewConcept/90-decision-log.md) gefallen sind. **Von diesen 148 sagten
        // 146 nur die Vorgabe, eine erreichte nichts, und die einzige wirksame war
        // `Prefixes.exponent`** — die jetzt eine Einstellungskante ist und oben beantwortet wird.*
        //
        // ⚠️ *Zwei Warnungen, die hier standen, gehen mit: die über `??` vor `?->` und die über das
        // `?? true`, das der Eigentümer zweimal gefangen hat. **Sie waren richtig, solange es eine
        // Kette gab; jetzt gibt es keine.***
        return true;
    }

    /**
     * Start a record against a model node.
     *
     * ⚠️ **Only a branch that has instances can have one** (D-183). A data type has no
     * instances of its own — a `Text` node is not a thing somebody owns three of.
     */
    /**
     * @param RecordType $kind Wer die Zeile schreibt — ein Mensch, der Autor, oder das Bauen
     *                         ([C65](../../../docs/NewConcept/10-domain-core.md)).
     */
    public function create(int $nodeId, RecordType $kind = RecordType::User): NodeRecord
    {
        $model = $this->nodes->byId($nodeId);

        // ⚠️ **Nicht mehr «welcher Zweig», sondern «hat er überhaupt Felder»**
        // ([D-522](../../../docs/NewConcept/90-decision-log.md)). *Der Eigentümer: «so ein Record, den
        // ich hier im Modell eingebe, ist auch einfach nur ein Record zur Kante — gehört er zu Field,
        // ist es ein Default-Wert; gehört er zu Settings, ist es eine Einstellung.»*
        //
        // ⚠️ **[D-183](../../../docs/NewConcept/90-decision-log.md) sagte das Gegenteil — «everything
        // under Definition has none, it is only a means to an end» — und war schon falsch, bevor
        // jemand daran rührte.** *Gemessen: **232 Setting-Zeilen** hängen an Knoten ausserhalb von
        // `Model` und `Compositions`, darunter `kilo`s Exponent 3. **Die Daten waren da; sie lagen nur
        // in einer anderen Tabelle und hiessen anders.***
        //
        // ⚠️ *Die neue Bedingung ist die, die etwas bedeutet: **ein Knoten ohne Felder hat nichts
        // aufzuzeichnen.** Sie schliesst dieselben Knoten aus, die auch vorher nichts konnten — nur
        // aus einem Grund, der am Knoten steht statt an seinem Zweig.*
        // ⚠️ **Additiv, nicht ersetzend, und das hat ein Test gezeigt.** *Meine erste Fassung fragte
        // **nur** nach Feldern — und nahm damit einem Modellknoten **ohne** Felder das Anlegen weg, das
        // er vorher konnte. Ein Modell, an dem noch nichts erklärt ist, ist eine Baustelle und kein
        // Fehler.*
        $branch = $this->framework->branchOf($model);
        $hatFelder = $this->relations->fieldRelationsOf($this->framework->inheritanceOwnersOf($model)) !== [];

        if (($branch === null || ! $branch->holdsData()) && ! $hatFelder) {
            throw NotYetStorable::thatBranchHasNoRecords($model->name);
        }

        $record = new NodeRecord(
            0,
            $model->id,
            $model->version,
            $this->clock->now()->format('Y-m-d H:i:s'),
            $kind
        );

        // ⚠️ *Eine Änderungsgruppe um den ganzen Akt: der Satz und die Teile, die seine Multiplizität
        // verlangt, sind **eine** Änderung ([D-348](../../../docs/NewConcept/90-decision-log.md)).*
        $this->changelog?->beginAct();

        try {
            $id = $this->records->add($record);

            // ⚠️ *Version 1: die Spalte `records.version` hat genau diese Vorgabe — abgelesen, nicht
            // angenommen.*
            $this->melden($id, 'record', 'record created', null, $this->satzZustand($record), 1);

            $this->ensureRequiredParts($id, $model, $kind);
            $this->ensurePresets($id, $model, $kind);
        } finally {
            $this->changelog?->endAct();
        }

        // ⚠️ *Die Marke faehrt mit, sonst gibt die Methode etwas zurueck, das anders aussieht als das,
        // was sie geschrieben hat. **Gemessen war genau das der Fall**: die Spalte trug `default`, das
        // zurueckgegebene Exemplar sagte `user`.*
        return new NodeRecord($id, $record->nodeId, $record->nodeVersion, $record->createdAt, $record->recordType);
    }

    /**
     * Was die Multiplizität verlangt, entsteht mit dem Datensatz.
     *
     * ⚠️ **Auf sein Wort, und es ist dieselbe Regel wie bei den Eingaben:** *«genauso bei `1..*` muss ein
     * Record vorhanden sein»* — gesagt unmittelbar nach *«wenn `1..1` steht, muss ein Wert gesetzt
     * sein»*. **Einmal für den Wert, einmal für den Datensatz.**
     *
     * ⚠️ *Bis heute war das ein einmaliger Nachtrag: 61 Knoten bekamen ihre `DisplayOption` per Skript.
     * **Ein Nachtrag hält die Regel für den Bestand und nicht für das nächste, was jemand anlegt.***
     *
     * ⚠️ **Nur Kanten, die in diesem Datensatz überhaupt etwas halten.** *Eine Einstellung hält in einem
     * **Benutzer**satz nichts ([D-538](../../../docs/NewConcept/90-decision-log.md)), also entstünde dort
     * ein Teil, den niemand füllen darf.*
     *
     * ⚠️ *Und nur, wo das Ziel einen eigenen Satz braucht — das entscheidet
     * {@see self::ownsItsRecord()} nach [D-541](../../../docs/NewConcept/90-decision-log.md), und
     * {@see self::createPart()} sagt Nein, wenn es anders ist.*
     */
    private function ensureRequiredParts(int $recordId, Node $model, RecordType $kind): void
    {
        foreach ($this->relations->fieldRelationsOf($this->framework->inheritanceOwnersOf($model)) as $relation) {
            if (! $relation->multiplicity->requiresOne() || $relation->hide) {
                continue;
            }

            if ($kind === RecordType::User && ! $this->keepsValues($relation)) {
                continue;
            }

            $ziel = $this->nodes->find($relation->toNodeId);

            if ($ziel === null || ! $this->ownsItsRecord($relation, $ziel)) {
                continue;
            }

            // WICHTIG: Ist das Ziel ein Basisknoten, aus dem gewaehlt wird, entsteht hier nichts.
            // Seit D-584 sagt die node_id des Datensatzes, *welcher* Renderer es ist -- ein im
            // Voraus angelegter Satz truege den Basisknoten und damit eine Wahl, die niemand
            // getroffen hat. Gemessen: jeder Lauf legte so einen Satz von «Renderer» an, 16 Stueck,
            // auf die nichts zeigte. Der Satz entsteht durch die Wahl (D-583), nicht davor.
            if ($this->isChosenFrom($ziel)) {
                continue;
            }

            $this->createPart($recordId, $relation->id);
        }
    }

    /**
     * Was ein Feld schon trägt, sobald der Datensatz entsteht — heute genau `user_ref`.
     *
     * ⚠️ **Hier und nicht beim Speichern des Formulars, und der Unterschied ist Datenverlust.**
     * *Beim Anlegen gibt es noch keinen Wert; ein gesperrtes Feld schickt nichts, also käme über den
     * Formularweg nie etwas an. **Und würde die Id bei jedem Speichern nachgetragen, überschriebe der
     * nächste Bearbeiter den, der angelegt hat** — genau die Auskunft, für die das Feld da ist
     * ([D-649](../../../docs/NewConcept/90-decision-log.md): «schreibgeschützt deckt den Fall ‹wer hat
     * das angelegt›»).*
     *
     * ⚠️ **Dieselben Ausschlüsse wie bei {@see self::ensureRequiredParts()}**, aus denselben Gründen:
     * *eine versteckte Kante wird nicht gezeichnet, und was in einem Benutzersatz nichts hält, bekommt
     * dort auch keine Vorbelegung ([D-538](../../../docs/NewConcept/90-decision-log.md)).*
     *
     * ⚠️ *Welche Felder eine Vorbelegung haben, entscheidet **die Typklasse** und nicht dieser Dienst
     * ([D-650](../../../docs/NewConcept/90-decision-log.md)). Er fragt und schreibt.*
     */
    private function ensurePresets(int $recordId, Node $model, RecordType $kind): void
    {
        if ($this->presets === null) {
            return;
        }

        $kanten = [];

        foreach ($this->relations->fieldRelationsOf($this->framework->inheritanceOwnersOf($model)) as $relation) {
            if ($relation->hide) {
                continue;
            }

            if ($kind === RecordType::User && ! $this->keepsValues($relation)) {
                continue;
            }

            $kanten[$relation->id] = $relation;
        }

        foreach ($this->presets->presetsFor(array_values($kanten)) as $relationId => $value) {
            $this->put($recordId, $relationId, $value);
        }
    }

    /**
     * Wird aus diesem Knoten *gewaehlt*, statt ihn selbst zu benutzen?
     *
     * WICHTIG: Ja, sobald andere Knoten von ihm erben -- dann ist er der Basisknoten einer Auswahl
     * (D-584: die Vererbung sagt, was gewaehlt werden darf). «Adresse» hat keine erbenden Knoten
     * und wird deshalb direkt benutzt.
     */
    private function isChosenFrom(Node $target): bool
    {
        if ($this->nodes->childrenOf($target) === []) {
            return false;
        }

        // ⚠️ *D-541: «hat es eigene Felder, braucht er einen Teil». Seit «Einheitenwert» Kinder hat (D-1559), bekam ein Pflichtfeld
        // dorthin sonst keinen Teil mehr — gelesen wird nur, wo Kinder da sind; geerbte Felder zählen (Kind-Datenelement).*
        foreach ($this->relations->fieldRelationsOf($this->framework->inheritanceOwnersOf($target)) as $feld) {
            if (! $feld->isSetting()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Put a value in at one attribute of the record's model.
     *
     * @param string $locale Only ever non-empty for an attribute declared translatable (D-317).
     */
    /** D-1482: set while a derived value (a name, a calculation) is written — a variant holds those itself, no person types them. */
    private bool $derived = false;

    /** {@see self::put()} for a value the model derives; a variant's lock does not apply (D-1482). */
    public function putDerived(int $recordId, int $relationId, TypedValue $value, string $locale = ''): void
    {
        $this->derived = true;

        try {
            $this->put($recordId, $relationId, $value, $locale);
        } finally {
            $this->derived = false;
        }
    }

    public function put(int $recordId, int $relationId, TypedValue $value, string $locale = ''): void
    {
        [$satz, $relation] = $this->writable($recordId, $relationId, $value);
        $vorhanden = $this->valuesOn($recordId, $relation->id, $locale);

        // ⚠️ **Eindeutig heisst geprüft** ([D-735](../../../docs/NewConcept/90-decision-log.md)): *über den Index der Kante,
        // eine Frage je Schreiben — nicht das Auspacken aller Sätze.*
        if ($relation->unique && ! $value->isNothing()) {
            foreach ($this->records->findByRelationValue($relation->id, $value) as $anderer) {
                if ($anderer !== $recordId) {
                    throw NotYetStorable::thatValueIsTaken($relation->name, (string) $value->rawValue(), $anderer);
                }
            }
        }

        // ⚠️ **Sonst schriebe jedes Speichern eine zweite Zeile** ([D-530](../../../docs/NewConcept/90-decision-log.md)).
        // *Bis dahin tat `$wpdb->replace()` das über den eindeutigen Schlüssel; **der ist weg**, und
        // damit muss dieser Dienst sagen, welche Zeile er meint.*
        if (count($vorhanden) > 1) {
            throw NotYetStorable::thatFieldHasSeveralValues($relation->name, count($vorhanden));
        }

        // D-1794: the value the node presets live is no difference — nothing is stored, and a difference stored before goes, so the
        // record follows the node again (rule 3 of the build brief, «gleicher Wert wie Knoten = nichts speichern»).
        $preset = $this->derived || $value->isNothing() ? [] : ($this->records->livePresetsOf([$recordId])[$recordId][$relation->id] ?? []);

        // D-1909 (Polzahl aus der Bauform): what the chosen node fixes or allows is the only thing this field can hold.
        if (! $this->derived && ! $value->isNothing()) {
            if ($preset !== [] && $preset[0]->fixed && ! \Taxmod\Core\Model\LivePresets::says($preset, $value, $locale)) {
                throw NotYetStorable::thatChoiceSaysOtherwise($relation->name, $this->wordsOfAllowed([$preset[0]->value]));
            }

            $allowed = $preset === [] ? $this->records->allowedByChoiceOf($recordId, $relation->id) : [];

            if ($allowed !== [] && ! \Taxmod\Core\Model\LivePresets::allows($allowed, $value)) {
                throw NotYetStorable::thatChoiceSaysOtherwise($relation->name, $this->wordsOfAllowed($allowed));
            }
        }

        if ($preset !== [] && \Taxmod\Core\Model\LivePresets::says($preset, $value, $locale)) {
            if ($vorhanden !== [] && $this->wertLeeren($recordId, $relation->id, $locale)) {
                $this->angefasst($recordId);
            }

            return;
        }

        // ⚠️ *Ein Eingabefeld für einen ganzen Zeitpunkt schickt ein Jahr als ersten Januar zurück — derselbe Zeitpunkt lässt die gemerkte
        // Genauigkeit stehen, sonst machte jedes Speichern aus «1994» den 1. Januar 1994 (D-932).*
        $alt = $vorhanden[0]->value ?? null;

        if ($value->date !== null && $value->precision === null && $alt?->precision !== null && $alt->date === $value->date) {
            return;
        }

        // ⚠️ *Derselbe Wert ist kein Schreiben (D-1692, Stefan 09.12. «speichern kopf von bestellung braucht ewigkeiten»): der Satzeditor
        // schickt das ganze Formular samt aller Positionen; jedes unveränderte Feld schrieb Schatten, Chronik und den Nachlauf — live 96 s.*
        if ($alt !== null && $alt->equals($value) && $alt->referenceSpace === $value->referenceSpace) {
            return;
        }

        $neu = $vorhanden === []
            ? RelationRecord::direct($recordId, $relation->id, $value, $locale)
            : new RelationRecord($recordId, $relation->id, $locale, $value, $vorhanden[0]->id, $vorhanden[0]->position);

        $version = $this->records->putValue($neu, $satz->nodeId);

        $this->melden(
            $recordId,
            'record_value',
            'value set',
            $this->wertZustand($recordId, $neu->relationId, $locale, $vorhanden[0]->value ?? null),
            $this->wertZustand($recordId, $neu->relationId, $locale, $value),
            $version
        );

        $this->angefasst($recordId);
    }

    /**
     * Den Wert **des Knotens selbst** setzen — die Wertzeile mit `relation_id = 0`.
     *
     * ⚠️ **[D-673](../../../docs/NewConcept/90-decision-log.md), und es ist der Fall ohne Feld.**
     * *Sein Wort: «ja, macht das mit relation_id gleich null». Ein einfacher Datentyp hat keine
     * eigenen Kanten — `datetime` hat null, `With Label` hat null —, also gab es **kein Fach** für
     * seinen eigenen Wert. Die Wertzeile sagt sonst, **welches Feld** gemeint ist; hier ist keines
     * gemeint, und genau das heisst die Null.*
     *
     * ⚠️ **Nicht {@see self::put()} mit einer 0**, *weil das über {@see self::writableRelation()}
     * geht und dort eine Kante geladen wird, die es nicht gibt. Ein eigener Weg sagt, was er tut;
     * eine 0, die sich durch eine Kantenprüfung mogelt, wäre eine Falle für den nächsten Leser.*
     *
     * ⚠️ **Nur `default` und `example`, nie eine Eingabe**
     * ([D-664](../../../docs/NewConcept/90-decision-log.md),
     * [D-677](../../../docs/NewConcept/90-decision-log.md)): *sein Wort, «combined keine user daten
     * enthält nur example oder default wie bei typ». **Die Prüfung steht hier und nicht nur an der
     * Maske**, sonst hinge sie an einem Bildschirm.*
     */
    public function putOwnValue(int $recordId, TypedValue $value, string $locale = ''): void
    {
        $record = $this->records->find($recordId) ?? throw NotYetStorable::noSuchRecord($recordId);

        $vorhanden = $this->valuesOn($recordId, 0, $locale);

        if (count($vorhanden) > 1) {
            throw NotYetStorable::thatFieldHasSeveralValues('', count($vorhanden));
        }

        $neu = $vorhanden === []
            ? RelationRecord::direct($recordId, 0, $value, $locale)
            : new RelationRecord($recordId, 0, $locale, $value, $vorhanden[0]->id, $vorhanden[0]->position);

        $version = $this->records->putValue($neu, $record->nodeId);

        $this->melden(
            $recordId,
            'record_value',
            'own value set',
            $this->wertZustand($recordId, 0, $locale, $vorhanden[0]->value ?? null),
            $this->wertZustand($recordId, 0, $locale, $value),
            $version
        );
    }

    /**
     * Den eigenen Wert wieder herausnehmen — leer heisst **nicht beantwortet**.
     *
     * ⚠️ *Derselbe dritte Zustand wie bei einem Feld ({@see self::clear()}): ein Wert, eine
     * ausdrückliche Leere und «nichts gesagt» sind drei Dinge, und ohne diesen Weg gäbe es keinen,
     * einen eigenen Wert wieder loszuwerden.*
     */
    public function clearOwnValue(int $recordId, string $locale = ''): void
    {
        $this->wertLeeren($recordId, 0, $locale);
    }

    /** Der eigene Wert eines Satzes, oder `null`, wenn keiner darin steht. */
    public function ownValueOf(int $recordId, string $locale = ''): ?TypedValue
    {
        $meine = $this->valuesOn($recordId, 0, $locale);

        return $meine === [] ? null : $meine[0]->value;
    }

    /**
     * Einen Wert **an einer Verwendungsstelle** setzen — «das Feld B des Feldes A dieses Datensatzes».
     *
     * ⚠️ **Kein neues Mittel, sondern das vorhandene tiefer benutzt.** *Der Eigentümer: «wir haben
     * alle Mittel, einer Kanten-Knoten-Kombination in jeglicher Schachtelung Daten zuzuweisen — warum
     * brauche ich hier ein zusätzliches?» **Das ist die Antwort:** ein Wert im Datensatz des
     * Besitzers, adressiert über die Kette der Kanten.*
     *
     * ⚠️ **Die Kette wird abgegangen und geprüft, aber nicht mehr aufgeschrieben** (Fassung 39,
     * TASK-002). *Adressiert wird über die **letzte** Kante — sie allein sagt, welches Feld gemeint
     * ist, und der Satz sagt, wem er gehört ([D-667](../../../docs/NewConcept/90-decision-log.md)).
     * **Der Wert der Kette bleibt die Prüfung** ({@see self::walkedRelations()}), nicht die Adresse.*
     *
     * @param list<int> $relationIds Von aussen nach innen.
     */
    public function putAt(int $recordId, array $relationIds, TypedValue $value, string $locale = ''): void
    {
        $kette  = $this->walkedRelations($recordId, $relationIds);
        $letzte = $kette[array_key_last($kette)];
        $satz   = $this->records->find($recordId) ?? throw NotYetStorable::noSuchRecord($recordId);

        $this->refuseUnwritable($letzte, $satz->recordType);
        $this->refuseNotOwn($satz, $kette[0], count($kette) === 1 ? $value : null);

        $vorhanden = $this->valuesOn($recordId, $letzte->id, $locale);

        if (count($vorhanden) > 1) {
            throw NotYetStorable::thatFieldHasSeveralValues($letzte->name, count($vorhanden));
        }

        $version = $this->records->putValue(
            $vorhanden === []
                ? RelationRecord::direct($recordId, $letzte->id, $value, $locale)
                : new RelationRecord($recordId, $letzte->id, $locale, $value, $vorhanden[0]->id, $vorhanden[0]->position),
            $satz->nodeId
        );

        $this->melden(
            $recordId,
            'record_value',
            'value set',
            $this->wertZustand($recordId, $letzte->id, $locale, $vorhanden[0]->value ?? null),
            $this->wertZustand($recordId, $letzte->id, $locale, $value),
            $version
        );
    }

    /**
     * Die Werte an einer Verwendungsstelle, in ihrer Reihenfolge.
     *
     * @param  list<int> $relationIds
     * @return list<RelationRecord>
     */
    public function valuesAt(int $recordId, array $relationIds, string $locale = ''): array
    {
        $kette = $this->walkedRelations($recordId, $relationIds);

        return $this->valuesOn($recordId, $kette[array_key_last($kette)]->id, $locale);
    }

    /**
     * Die Kette abgehen und dabei jede Stufe prüfen.
     *
     * ⚠️ **Das ist inzwischen der ganze Wert dieser Methode.** *Sie setzte einmal auch den Pfad
     * zusammen; **die Spalte ist mit Fassung 39 gefallen** (TASK-002), die Prüfung nicht. Eine Kette
     * wie «Feld 4654, darin Feld 7788» ist nur dann etwas wert, wenn 7788 wirklich ein Feld des
     * Zieles von 4654 ist. **Ohne sie könnte man an jede erfundene Stelle schreiben**, und es fiele
     * erst auf, wenn jemand dort etwas sucht.*
     *
     * @param  list<int>      $relationIds
     * @return list<Relation>
     */
    private function walkedRelations(int $recordId, array $relationIds): array
    {
        if ($relationIds === []) {
            throw new \InvalidArgumentException('Eine Kette ohne Kante adressiert nichts.');
        }

        $record   = $this->records->find($recordId) ?? throw NotYetStorable::noSuchRecord($recordId);
        $besitzer = $this->nodes->byId($record->nodeId);
        $kette    = [];

        foreach ($relationIds as $relationId) {
            $gefunden = null;

            foreach ($this->relations->fieldRelationsOf($this->framework->inheritanceOwnersOf($besitzer)) as $kante) {
                if ($kante->id === $relationId) {
                    $gefunden = $kante;
                }
            }

            if ($gefunden === null) {
                throw NotYetStorable::notAFieldOfThisModel($relationId, $besitzer->name);
            }

            $kette[]  = $gefunden;
            $besitzer = $this->nodes->byId($gefunden->toNodeId);
        }

        return $kette;
    }

    /**
     * Die Zeilen, die ein Feld in diesem Datensatz belegt — in ihrer Reihenfolge.
     *
     * @return list<RelationRecord>
     */
    private function valuesOn(int $recordId, int $relationId, string $locale): array
    {
        $meine = [];

        foreach ($this->records->valuesOf($recordId) as $wert) {
            // D-1794: a node's live preset is no row of the record — a write sees only what the record holds.
            if ($wert->relationId === $relationId && $wert->locale === $locale && ! $wert->isPreset()) {
                $meine[] = $wert;
            }
        }

        return $meine;
    }

    /**
     * Einen **weiteren** Wert an ein Feld hängen — die Mehrfachheit von der Werteseite.
     *
     * ⚠️ **Mehrere Werte sind mehrere Zeilen auf derselben Kante** ([D-530](../../../docs/NewConcept/90-decision-log.md)).
     * *Hier stand «mehrere Pfade» — der eindeutige Schlüssel `(node_record_id, path, locale)` sah das
     * einmal vor, und **gemessen am 2026-08-30 hatte es niemand je benutzt:** alle 43 Wertzeilen
     * trugen einen Pfad, der schlicht die Kanten-Id war. **Die Spalte ist mit Fassung 39 gefallen**
     * (TASK-002); getrennt werden die Zeilen durch ihre Id, geordnet durch `position`.*
     *
     * ⚠️ **Die neue Zeile hängt sich hinten an** — `position` eins über der höchsten. *Die Zeilen-Id
     * trennt sie von ihren Geschwistern, `position` ordnet sie, und beide sind Spalten, die es schon
     * gab ([D-530](../../../docs/NewConcept/90-decision-log.md)).*
     *
     * ⚠️ *Ob ein Feld überhaupt mehrere tragen darf, sagt seine Mehrfachheit
     * ({@see \Taxmod\Core\Model\Multiplicity::allowsMany()}) — **hier wird es nicht geprüft**, weil
     * die Mehrfachheit an der Verwendungsstelle aufgelöst wird und dieser Dienst die Kette nicht
     * kennt. Der Rand fragt, bevor er den Knopf zeichnet.*
     *
     */
    public function appendValue(int $recordId, int $relationId, TypedValue $value, string $locale = ''): void
    {
        [$satz, $relation] = $this->writable($recordId, $relationId, $value);
        $hinterste = -1;

        // ⚠️ **Eindeutig gilt auch beim Anhängen** ([D-838](../../../docs/NewConcept/90-decision-log.md)) — *sein Wort: «nur zu einem eine platine
        // ist etwas sehr spezielles». Ein mehrfaches Feld hängt Werte an, statt sie zu setzen; ohne diese Prüfung stünde dieselbe Platine
        // über «Platinen» in zwei Projekten, obwohl die Kante eindeutig ist (D-735).*
        if ($relation->unique && ! $value->isNothing()) {
            foreach ($this->records->findByRelationValue($relation->id, $value) as $anderer) {
                if ($anderer !== $recordId) {
                    throw NotYetStorable::thatValueIsTaken($relation->name, (string) $value->rawValue(), $anderer);
                }
            }
        }

        foreach ($this->valuesOn($recordId, $relation->id, $locale) as $vorhanden) {
            $hinterste = max($hinterste, $vorhanden->position);
        }

        $neu     = RelationRecord::direct($recordId, $relation->id, $value, $locale, $hinterste + 1);
        $version = $this->records->putValue($neu, $satz->nodeId);

        // ⚠️ *Ein eigenes Verb: ein angehängter Wert **ersetzt** keinen, er stellt sich daneben — ein
        // «value set» ohne Vorher liesse beides gleich aussehen.*
        $this->melden(
            $recordId,
            'record_value',
            'value appended',
            null,
            $this->wertZustand($recordId, $neu->relationId, $locale, $value),
            $version
        );

        $this->angefasst($recordId);
    }

    /**
     * Wie viele Werte ein Feld in diesem Datensatz trägt.
     *
     * ⚠️ *Über die **Kanten-Id**: alle Werte eines Feldes teilen sich eine Kante
     * ([D-530](../../../docs/NewConcept/90-decision-log.md)).*
     */
    public function countValues(int $recordId, int $relationId): int
    {
        $n = 0;

        foreach ($this->records->valuesOf($recordId) as $value) {
            if ($value->relationId === $relationId) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * Die Kante, in die geschrieben werden darf — mit allen Wächtern, an einer Stelle.
     *
     * ⚠️ **Herausgezogen, damit `put()` und {@see appendValue()} nicht zwei Sätze Wächter haben.**
     * *Zwei Kopien einer Prüfung sind zwei Orte, an denen die nächste Regel vergessen wird.*
     */
    private function writableRelation(int $recordId, int $relationId, ?TypedValue $value = null): Relation
    {
        return $this->writable($recordId, $relationId, $value)[1];
    }

    /**
     * Like {@see self::writableRelation()}, with the record it read — a writer passes its node on to `putValue` without
     * reading it again (D-1578, CD-7).
     *
     * @return array{0: NodeRecord, 1: Relation}
     */
    private function writable(int $recordId, int $relationId, ?TypedValue $value = null): array
    {
        $record = $this->records->find($recordId) ?? throw NotYetStorable::noSuchRecord($recordId);
        $relation   = $this->relationOf($record, $relationId);

        $this->refuseUnwritable($relation, $record->recordType);
        $this->refuseNotOwn($record, $relation, $value);

        return [$record, $relation];
    }

    /**
     * Die zwei Verweigerungen, die für jede Schreibstelle gelten — **einmal, nicht zweimal**.
     *
     * ⚠️ *Herausgezogen, als {@see putAt()} dieselben Prüfungen brauchte. Zwei Kopien einer Prüfung
     * sind zwei Orte, an denen die nächste Regel vergessen wird.*
     */
    /**
     * Braucht der Wert dieses Feldes einen **eigenen Datensatz**, oder ist er ein Verweis?
     *
     * ⚠️ **Für eine Einstellung sagt es das Ziel, nicht der Zweig.** *Der Eigentümer, dreimal und
     * zuletzt deutlich: «im Grunde sind alle Einstellungen Kompositionen … mit «sie halten keine
     * Daten» meinst du, **sie werden im verwendenden Modell gespeichert** — genau das sagt Komposition
     * aus, und Settings ist davon abgeleitet.»*
     *
     * ⚠️ **Ich hatte daraus einen Konflikt gebaut, den es nicht gibt.** *Eine Wertzeile im
     * verwendenden Datensatz trägt entweder eine Zahl, einen Knotenverweis oder einen Verweis auf
     * einen eigenen Teil — **alles drei liegt im verwendenden Datensatz**. Was der Verweis meint,
     * sagt das Ziel ([D-540](../../../docs/NewConcept/90-decision-log.md)): hat es **eigene Felder**,
     * müssen deren Werte irgendwo stehen, also in einem Teil; hat es nur **Kinder**, wählt man eines
     * davon aus.*
     *
     * ⚠️ *Für alles, was **keine** Einstellung ist, antwortet die **Kante** — Komposition besitzt,
     * Aggregation verweist ([D-938](../../../docs/NewConcept/90-decision-log.md)). Bis dahin antwortete
     * der Zweig, und eine Komposition auf einen Knoten ausserhalb von `Compositions` bekam keinen Teil.*
     */
    private function ownsItsRecord(Relation $relation, Node $target): bool
    {
        if ($relation->isSetting()) {
            return $this->hasOwnFields($target);
        }

        if ($this->framework->isProtected($target)) {
            return false;
        }

        $auswahl = in_array($target->klasse, [Choice::class, Constant::class, Unit::class, \Taxmod\Core\Model\NodeClass\Quantity::class], true);

        return Storage::forField($relation->kind, $this->framework->branchOf($target), $auswahl) === Storage::OwnRecords;
    }

    /**
     * Hat dieser Knoten Felder, die **er selbst** erklärt hat?
     *
     * ⚠️ **Nicht die geerbten, und das ist der ganze Trick.** *Ein Feld an der Wurzel erscheint an
     * **allen** Knoten ([OQ-133](../../../docs/NewConcept/91-open-questions.md) hat es gemessen: 124),
     * also hätte «hat Felder» für jeden Knoten `true` gesagt und die Unterscheidung wäre keine.*
     */
    private function hasOwnFields(Node $target): bool
    {
        foreach ($this->relations->fieldRelationsOf([$target->id]) as $relation) {
            if ($relation->fromNodeId === $target->id) {
                return true;
            }
        }

        return false;
    }

    private function refuseUnwritable(Relation $relation, RecordType $kind = RecordType::User): void
    {
        $target = $this->nodes->byId($relation->toNodeId);

        // ⚠️ **Kein benannter Ast mehr** ([D-890](../../../docs/NewConcept/90-decision-log.md), sein Wort: «bitte keine benannten äste»).
        // *Hier stand «liegt das Ziel in keinem Ast, gibt es dort keine Sätze» — seit [D-884](../../../docs/NewConcept/90-decision-log.md)
        // ist `Kontact` ein eigener Hauptast, und damit war **kein Verweis auf einen Kontakt mehr zu schreiben**, obwohl unter
        // `Manufacturer` 56 Sätze stehen (gemessen am 2026-09-20). **Ein Rahmenknoten bleibt verwehrt**: er benennt einen Ort.*
        // ⚠️ **Ausnahme: ein Verweis auf die Wurzel `Model` heisst «jeder Satz unter Model»** ([D-958](../../../docs/NewConcept/90-decision-log.md), F3a).
        // *Das Anlegen erlaubte ihn seit 0.1.33, das Schreiben nicht — live gemessen am 2026-10-21: die erste Inventur scheiterte an
        // «Bezug Ding», und kein Exemplar liess sich mehr mit «Modell» speichern. Gespeichert wird die Satz-Id, also hat das Ziel eine Antwort.*
        $jederSatzUnterModel = $relation->kind === RelationKind::Aggregation && $this->framework->branchOf($target) === Branch::Model;

        if ($this->framework->isProtected($target) && ! $jederSatzUnterModel) {
            throw NotYetStorable::thatBranchHasNoRecords($target->name);
        }

        // ⚠️ **A non-persistent attribute has no place to put a value** (D-378) — it exists to be
        // read by a calculation, and its model-level value is its `default` (D-026). Refused rather
        // than dropped: a silent drop lets a form look as though it saved.
        // ⚠️ **«Nicht speichernd» heisst «landet nicht im Benutzerdatensatz» — nicht «hat keinen
        // Wert»** ([D-538](../../../docs/NewConcept/90-decision-log.md)). *Der Eigentümer: «für den
        // Benutzer werden ja nur die Felder gespeichert, nicht die Settings, weil die Settings
        // Eigenschaften des Modells sind.» **Ein Vorgabewert ist genau so eine Eigenschaft**, und
        // [D-026](../../../docs/NewConcept/90-decision-log.md) sagt, wo er lebt: «at model level there
        // are no values, only defaults». Ohne diese Ausnahme liesse sich der Exponent von `kilo` nicht
        // hinschreiben — der einzige echte nicht-speichernde Fall im ganzen Modell.*
        if ($kind === RecordType::User && ! $this->keepsValues($relation)) {
            throw NotYetStorable::thatFieldKeepsNothing($relation->name);
        }

        // ⚠️ Refused rather than guessed: a composed part is a record of its own, and nothing
        // here creates one yet. Storing it inline would put the value in the wrong place and
        // look right until somebody tried to share it.
        if ($this->ownsItsRecord($relation, $target)) {
            throw NotYetStorable::compositionsNeedTheirOwnRecords($relation->name);
        }
    }

    /**
     * Start a **composed part** — a record of its own, owned by the holder.
     *
     * ⚠️ **This is what [D-232](../../../docs/NewConcept/90-decision-log.md) asks for and nothing had
     * built.** *A composition gets **its own records** ([D-938](../../../docs/NewConcept/90-decision-log.md); until then: a target in `Compositions`)*, and the reason underneath is the
     * owner's own: **does the member need an identity?** *A row does — you point at it, order it,
     * delete a single one. A number in a list does not.* He drew the same line himself: *simple types
     * and composed types can just be stored there; where it gets harder is whole row types, whole
     * tables — there I would insist it is external.*
     *
     * ```mermaid
     * flowchart LR
     *   H["the holder's record"] -->|value_ref| P["the part's own record"]
     *   P --> V["its own values, by path"]
     * ```
     *
     * ⚠️ **The link is the holder's `value_ref` and there is no back-link.** A part has no owner
     * column: it is reached from above, which is what makes *dies with the holder* a walk rather than
     * a flag to keep in step ([C12](../../../docs/NewConcept/10-domain-core.md)).
     *
     * ⚠️ **One part per occurrence, and asking twice makes a second one.** *That is the point of it
     * having an identity* — two positions on an order are two positions, and a method that quietly
     * reused the first would make them one thing wearing two names. **Zwei Teile an derselben Kante
     * sind zwei Zeilen** ([D-530](../../../docs/NewConcept/90-decision-log.md)), unterschieden durch
     * ihre Id; der Pfad, der sie einmal unterschied, ist mit Fassung 39 gefallen (TASK-002).
     */
    /**
     * Einen zusammengesetzten Teil **an einer Verwendungsstelle** anlegen.
     *
     * ⚠️ **Derselbe Akt wie {@see createPart()}, nur mit geprüfter Kette.** *Jener glaubt die Kante,
     * die man ihm nennt; dieser geht die Kette ab und weist eine Stufe ab, die am Ziel der vorigen
     * kein Feld ist ({@see self::walkedRelations()}). **Ohne die Prüfung könnte man an jede erfundene
     * Stelle schreiben**, und es fiele erst auf, wenn jemand dort etwas sucht.*
     *
     * ⚠️ *Die Kette wird nicht mehr zu einem Pfad zusammengesetzt (Fassung 39, TASK-002): angelegt
     * wird der Teil an der **letzten** Kante, und wem er gehört, sagt sein Satz
     * ([D-667](../../../docs/NewConcept/90-decision-log.md)).*
     *
     * @param list<int> $relationIds Von aussen nach innen; die **letzte** ist die zusammengesetzte Kante.
     */
    public function createPartAt(int $recordId, array $relationIds): NodeRecord
    {
        $kette = $this->walkedRelations($recordId, $relationIds);

        return $this->createPart($recordId, $kette[array_key_last($kette)]->id);
    }

    /**
     * Dieselbe Sache, an einer Kante, die die Saat nicht aufgeschrieben hat.
     *
     * ⚠️ **Der allgemeine Fall, und {@see self::putSettingValue()} ist jetzt sein Sonderfall.** *Der
     * Eigentümer: «gut, ich sehe die Settings, kann sie aber nicht einstellen.» Und die Angaben, die er
     * einstellen will — `with_label`, `label_role`, `read_only` — sind gewöhnliche Einstellungskanten
     * ohne Eintrag im Verzeichnis. **Ein Schreiber, der nur die drei aufgeschriebenen kennt, hilft ihm
     * nicht.***
     *
     * ⚠️ *`$innen === 0` heisst «der Wert liegt direkt an der Kante». Zeigt die Kante trotzdem auf ein
     * Ziel mit eigenen Feldern, sagt {@see self::refuseUnwritable()} Nein — **die Entscheidung fällt
     * dort und wird hier nicht geraten.***
     */
    /**
     * Wie viele Benutzersätze dieses Knotens auf dieser Kante Werte tragen — und wie viele Zeilen.
     *
     * ⚠️ *[D-699](../../../docs/NewConcept/90-decision-log.md): wird ein Feld mit Benutzersätzen eine
     * Einstellung, sagt die Seite, was der Haken kostet. Die Zahl kommt von hier.*
     *
     * @return array{records: int, values: int}
     */
    public function userRecordsHoldingValuesOn(int $nodeId, int $relationId): array
    {
        $saetze = 0;
        $zeilen = 0;

        foreach ($this->records->ofNode($nodeId) as $satz) {
            if ($satz->recordType !== RecordType::User) {
                continue;
            }

            $meine = count($this->valuesOn($satz->id, $relationId, ''));

            if ($meine > 0) {
                ++$saetze;
                $zeilen += $meine;
            }
        }

        return ['records' => $saetze, 'values' => $zeilen];
    }

    /**
     * Die Benutzersätze, die auf dieser Kante Werte tragen, in den Schatten — nach seiner Bestätigung.
     *
     * ⚠️ **Sein Wort ([D-699](../../../docs/NewConcept/90-decision-log.md)):** *«der benutzer muss
     * bestätigen die daten werden gelöscht und das setting bekommt neue».* *Gelöscht heisst hier
     * gewandert ([D-536](../../../docs/NewConcept/90-decision-log.md)): jeder Satz geht mit allen seinen
     * Zeilen über {@see self::removeRecord()} in den Schatten und ist von dort zurückholbar.*
     *
     * @return int Wie viele Sätze gingen.
     */
    public function shadowUserRecordsHoldingValuesOn(int $nodeId, int $relationId): int
    {
        $gegangen = 0;

        foreach ($this->records->ofNode($nodeId) as $satz) {
            if ($satz->recordType !== RecordType::User || $this->valuesOn($satz->id, $relationId, '') === []) {
                continue;
            }

            $this->removeRecord($satz->id);
            ++$gegangen;
        }

        return $gegangen;
    }

    /**
     * Die Benutzersätze unter einem Knoten, auf die kein Verwendersatz zeigt — und was sie tragen.
     *
     * ⚠️ **[D-701](../../../docs/NewConcept/90-decision-log.md), sein Beschluss:** *«Fall 1 bleibt ganz,
     * Fall 2 wird gezeigt der benutzer muss bestätigen».* *Fall 1 ist ein Satz, auf den ein anderer Satz
     * zeigt — ein Teil, seine Adresse ist der Verweis (D-541); der bleibt. Fall 2 hat keinen Verwender und
     * damit unter `Primitives` keinen Ort: der wird gezählt, gezeigt, und geht nach Bestätigung.*
     *
     * @return array{records: int, values: int, ids: list<int>}
     */
    public function unheldUserRecordsUnder(Node $root): array
    {
        $knoten = [$root->id => true];

        foreach ($this->nodes->subtreeOf($root) as $unten) {
            $knoten[$unten->id] = true;
        }

        $kandidaten = [];

        foreach ($this->records->ofNodes(array_keys($knoten)) as $saetze) {
            foreach ($saetze as $satz) {
                if ($satz->recordType === RecordType::User && $satz->relationId === 0) {
                    $kandidaten[$satz->id] = $satz;
                }
            }
        }

        if ($kandidaten === []) {
            return ['records' => 0, 'values' => 0, 'ids' => []];
        }

        $gehalten = $this->records->holdersOf(array_keys($kandidaten));
        $ids      = [];
        $zeilen   = 0;

        foreach ($kandidaten as $id => $satz) {
            if (isset($gehalten[$id])) {
                continue;
            }

            $ids[]   = $id;
            $zeilen += count($this->records->valuesOf($id));
        }

        return ['records' => count($ids), 'values' => $zeilen, 'ids' => $ids];
    }

    /**
     * The inherited fields a node and its branch lose when moved under `$target`, and how many of their records hold a value.
     *
     * ⚠️ **[D-155](../../../docs/NewConcept/90-decision-log.md): moving never loses data, but it changes who has the field — and
     * warns before, naming what is lost and how many records hold a value.** *F47 (19.12.): «Motortreiber» went from «Module» to
     * «Motoren» without a word, and nine fields with values in four records were only hidden afterwards.* Own fields travel with
     * the node; what the new ancestors declare too stays. Nothing is written here — fields with values are taken along by
     * {@see \Taxmod\Core\Service\ModelEditor::takeFieldsAlong()}.
     *
     * @return list<array{relation: Relation, records: int}> in the order of the old ancestors, top first
     */
    public function fieldsLostByMove(Node $node, Node $target): array
    {
        $bleiben = array_flip([...$this->framework->inheritanceOwnersOf($target), $node->id]);
        $weg     = array_values(array_filter($this->framework->inheritanceOwnersOf($node), static fn (int $id): bool => ! isset($bleiben[$id])));

        if ($weg === []) {
            return [];
        }

        $felder = $this->relations->fieldRelationsOf($weg);

        if ($felder === []) {
            return [];
        }

        $saetze = [];

        foreach ($this->records->ofNodes([$node->id, ...array_map(static fn (Node $n): int => $n->id, $this->nodes->subtreeOf($node))]) as $liste) {
            foreach ($liste as $satz) {
                $saetze[$satz->id] = true;
            }
        }

        $verloren = [];

        foreach ($felder as $feld) {
            $mit = $saetze === [] ? 0 : count(array_filter($this->records->recordsWithValuesOn($feld->id), static fn (int $id): bool => isset($saetze[$id])));
            $verloren[] = ['relation' => $feld, 'records' => $mit];
        }

        return $verloren;
    }

    /**
     * Die Benutzersätze ohne Verwender unter einem Knoten in den Schatten — nach seiner Bestätigung (D-701).
     *
     * @return int Wie viele Sätze gingen.
     */
    public function shadowUnheldUserRecordsUnder(Node $root): int
    {
        $gegangen = 0;

        foreach ($this->unheldUserRecordsUnder($root)['ids'] as $id) {
            $this->removeRecord($id);
            ++$gegangen;
        }

        return $gegangen;
    }

    /**
     * Eine Angabe **an einer Verwendungsstelle** festschreiben — «hier, an dieser einen Kante».
     *
     * ⚠️ **Das Stück, das gefehlt hat** ([`INF-011`](../../../docs/pakete/modelltabellen/inbox.md)).
     * *{@see self::putSettingAt()} schreibt am **Knoten**; für `label_role` an `Einheitenwert.prefix`
     * gab es genau einen Schreiber, und der war `Settings::put()` in die mit
     * [D-579](../../../docs/NewConcept/90-decision-log.md) gestrichene Tabelle. **Zwei Wächter legten
     * die Zeile deshalb selbst über die Speicher an** — ein Behelf in einer Prüfung.*
     *
     * ⚠️ **Keine neue Ablage, und das ist der ganze Punkt.** *Die Adresse steht schon fest, weil der
     * Leser sie schon liest: {@see ModelValues::forUseSite()} sucht im Satz des **Besitzers** unter
     * `<Verwendungsstelle>.<Einstellungskante>`. Hier wird nur an dieselbe Stelle geschrieben —
     * {@see self::putAt()} tut es, samt geprüfter Adresse.*
     *
     * ⚠️ *Der Satz ist der **`default`** des Besitzers, wie bei jeder Angabe des Modells
     * ([D-026](../../../docs/NewConcept/90-decision-log.md): «at model level there are no values, only
     * defaults»). Der Besitzer ist `fromNodeId` und nicht das Ziel — sonst stünde die Angabe am Typ und
     * gälte für alle, die ihn verwenden, was genau die Unterscheidung ist, um die es hier geht.*
     *
     * ```mermaid
     * flowchart LR
     *   B["Besitzer"] --> D["sein default-Satz"]
     *   D -->|"Kanten-Id . Einstellungskante"| W["der Wert dieser einen Stelle"]
     * ```
     */

    /**
     * Die Teile eines Teils, rekursiv -- Kanten-Id => Liste von Teilen.
     *
     * WICHTIG: Ein Renderer-Datensatz kann selbst einen tragen (ein Konverter, ein Unter-Renderer).
     * Die Tiefe ist begrenzt, weil ein Knoten auf sich selbst zeigen kann und der Abstieg sonst
     * nie endet -- derselbe Grund, aus dem der Zeichner eine Grenze hat.
     *
     * @return array<int, list<array{id:int, nodeId:int, werte:array<int, TypedValue>, teile:array}>>
     */
    private function partsBelow(int $recordId, int $tiefe): array
    {
        if ($tiefe > self::TEILE_TIEFSTENS) {
            return [];
        }

        $aus = [];

        foreach ($this->records->valuesOf($recordId) as $wert) {
            if ($wert->value->reference === null) {
                continue;
            }

            $satz = $this->records->find($wert->value->reference);

            if ($satz === null) {
                continue;
            }

            $werte = [];

            foreach ($this->records->valuesOf($satz->id) as $innen) {
                if (! $innen->value->isNothing()) {
                    $werte[$innen->relationId] = $innen->value;
                }
            }

            $aus[$wert->relationId][] = [
                'id'     => $satz->id,
                'nodeId' => $satz->nodeId,
                'werte'  => $werte,
                'teile'  => $this->partsBelow($satz->id, $tiefe + 1),
            ];
        }

        return $aus;
    }

    /**
     * Der `default`-Satz eines Knotens — angelegt, wenn es noch keinen gibt.
     *
     * ⚠️ *Genau **einer**: mehrere `default`-Sätze an einem Knoten wären zwei Antworten auf eine Frage,
     * und der Leser nimmt den ersten. Gibt es schon einen, wird er benutzt und nicht ein zweiter
     * daneben gestellt.*
     */

    /**
     * Derselbe Satz, aber **nur gesucht** — `0`, wenn es ihn nicht gibt.
     *
     * ⚠️ **[D-609](../../../docs/NewConcept/90-decision-log.md): ein Datensatz entsteht beim ersten
     * Schreiben, nicht beim Ansehen.** *Wer liest oder löscht, fragt hier; nur wer schreibt, ruft
     * {@see self::settingsRecordOf()} und nimmt das Anlegen in Kauf. **Die beiden Wege getrennt zu
     * haben ist der ganze Fix von BUG-004** — vorher gab es nur den anlegenden.*
     */
    /**
     * Der Einstellungssatz eines Knotens — angelegt beim ersten Schreiben ([D-609](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ **Die vierte Satzart** ([D-704](../../../docs/NewConcept/90-decision-log.md)): *hier wohnen die
     * Einstellungen; der `default`-Satz daneben trägt Vorgabewerte ([D-524](../../../docs/NewConcept/90-decision-log.md))
     * und den eigenen Wert ([D-673](../../../docs/NewConcept/90-decision-log.md)). Bis zum 2026-09-09 war
     * das ein Satz mit einem Wort für zwei Dinge.*
     */
    private function settingsRecordOf(int $nodeId): int
    {
        $vorhanden = $this->findSettingsRecord($nodeId);

        return $vorhanden !== 0 ? $vorhanden : $this->create($nodeId, RecordType::Settings)->id;
    }

    private function findSettingsRecord(int $nodeId): int
    {
        foreach ($this->records->ofNode($nodeId) as $satz) {
            if ($satz->recordType === RecordType::Settings && $satz->relationId === 0) {
                return $satz->id;
            }
        }

        return 0;
    }

    /**
     * Dieselbe Frage, **ohne** dass es einen Datensatz geben muss.
     *
     * ⚠️ *Die Antwort hängt an der Kante und am Zielknoten — der Datensatz war nur der Umweg, über den
     * der Knoten gefunden wurde. Ihn dafür anzulegen wäre genau das, was
     * [D-609](../../../docs/NewConcept/90-decision-log.md) verbietet.*
     */
    private function targetOwnsItsRecordAtNode(int $nodeId, int $relationId): bool
    {
        $relation = $this->fieldRelationOf($nodeId, $relationId);

        return $this->ownsItsRecord($relation, $this->nodes->byId($relation->toNodeId));
    }

    /**
     * Einen Einstellungsdatensatz **waehlen** -- den vorhandenen umhaengen oder einen anlegen.
     *
     * WICHTIG: Die Zeile *ist* der Datensatz (D-583). Die Wahl erzeugt nichts Zweites: gibt es den
     * Teil schon, bekommt er den neuen Knoten; gibt es ihn nicht, entsteht er. Ein zweiter
     * Erzeugungsweg waere genau das, was der Eigentuemer korrigiert hat.
     *
     * WICHTIG: Der alte Teil wird weggeworfen, wenn ein anderer Renderer gewaehlt wird -- seine
     * Felder sind die des alten Knotens und sagen ueber den neuen nichts. Stehen zu lassen hiesse,
     * Werte zu behalten, die niemand mehr lesen kann.
     */
    private function chooseSettingRecord(int $recordId, int $relationId, int $chosenNodeId): void
    {
        // ⚠️ **Die Wahl ist ein Verweis auf den *Knoten*, nicht auf einen Teildatensatz**
        // ([D-684](../../../docs/NewConcept/90-decision-log.md)). *Sein Wort: «knoten record ->
        // relation_record parallel zum konstrukt des knotens».*
        //
        // ⚠️ **Was der Teil gekostet hat, gemessen:** *dreimal umgestellt hiess dreimal ein neuer
        // Satz — 13520, 13521, 13522 —, und die alten blieben herrenlos liegen. **Das war sein
        // «default wert, der nach dem Speichern wiederkommt»** (`INF-071`, `INF-073`). Jetzt ändert
        // ein Wechsel **eine Wertzeile**, und es gibt nichts, was übrig bleiben könnte.*
        //
        // ⚠️ *Ein Teil aus der alten Form wird beim ersten Schreiben mit aufgelöst — seine Werte
        // sind schon gewandert ({@see scripts/dev/setting-part-migrate.php}), er selbst ist dann nur
        // noch die leere Hülle.*
        $teilId = $this->partsOf($recordId)[$relationId] ?? null;

        if ($teilId !== null) {
            $teil = $this->records->find($teilId);

            // ⚠️ **Erst der Verweis, dann der Teil — und ohne die erste Zeile blieb ein Zeiger auf
            // einen Satz stehen, den es nicht mehr gibt.** *{@see RecordRepository::forgetRecord()}
            // raeumt die Werte **des Teils** weg und den Teil selbst; die Zeile im Besitzer, die auf
            // ihn zeigt, gehoert ihm nicht und blieb liegen. {@see self::createPart()} legt danach
            // eine **zweite** an, weil eine Wertzeile ohne Id immer eingefuegt wird.*
            //
            // ⚠️ *Gemessen am 2026-09-05, als der Renderer mit TASK-057 auf seine Kante zurueckzog:
            // **drei Zeilen an einer Kante mit `1..1`** nach drei Wahlen, und die Aufloesung nahm die
            // erste — also die aelteste. **Der Fehler war schon da; die Spalte hatte ihn nur
            // zugedeckt**, weil sie eine Zahl haelt und keine Zeilen.*
            $this->records->forgetValue($recordId, $relationId, '');

            $this->satzEntfernen($teilId);
        }

        // ⚠️ *Über {@see RecordRepository::putValue()} und nicht über {@see self::put()}: die Prüfung
        // dort verlangt für ein Ziel mit eigenen Feldern einen Teil — **und den gibt es nicht mehr**.
        // Die Regel ist nicht umgangen, sie ist mit [D-684](../../../docs/NewConcept/90-decision-log.md)
        // gefallen.*
        $vorhanden = $this->valuesOn($recordId, $relationId, '');
        $wert      = TypedValue::ofReference($chosenNodeId);
        $vorher    = $this->wertZustand($recordId, $relationId, '', $vorhanden[0]->value ?? null);

        $version = $this->records->putValue($vorhanden === []
            ? RelationRecord::direct($recordId, $relationId, $wert, '')
            : new RelationRecord($recordId, $relationId, '', $wert, $vorhanden[0]->id, $vorhanden[0]->position));

        $this->melden(
            $recordId,
            'record_value',
            'setting chosen',
            $vorher,
            $this->wertZustand($recordId, $relationId, '', $wert),
            $version
        );
    }

    public function createPart(int $recordId, int $relationId, int $chosenNodeId = 0): NodeRecord
    {
        $record = $this->records->find($recordId) ?? throw NotYetStorable::noSuchRecord($recordId);
        $relation   = $this->relationOf($record, $relationId);
        $target = $this->nodes->byId($relation->toNodeId);
        $branch = $this->framework->branchOf($target);

        // ⚠️ Refused rather than accommodated: a part is only a part where the edge owns it (D-938).
        // Anywhere else the value belongs *in* the holder's record and a part would be a second home for it.
        if (! $this->ownsItsRecord($relation, $target)) {
            throw NotYetStorable::thatIsNotAComposedPart($relation->name);
        }

        // ⚠️ **Ein Teil erbt die Art seines Besitzers.** *Ein Teil eines `default`-Satzes ist selbst
        // eine Vorgabe, kein Benutzerwert — [D-026](../../../docs/NewConcept/90-decision-log.md): «at
        // model level there are no values, only defaults».*
        //
        // ⚠️ **Ohne das lässt sich eine Einstellung mit eigenen Feldern nicht als Einstellung markieren.**
        // *Gemessen am 2026-08-30: die 51 Teile von `DisplayOption` waren Art `user`, und
        // {@see self::refuseUnwritable()} verweigert eine Einstellungskante in einem Benutzersatz. Der
        // Eigentümer hatte gerade gefragt, warum `render` und `converter` als **Felder** erscheinen —
        // «nur damit du rendern kannst, das ist falsch» —, und die Antwort hing an dieser Zeile.*
        // ⚠️ **Der Datensatz ist einer des *gewählten* Knotens, nicht des Kantenziels**
        // ([D-584](../../../docs/NewConcept/90-decision-log.md)). *Die Kante zeigt auf den
        // Basisknoten — `Renderer` —, gewählt wird ein erbender: `compact`. **Ohne das wäre jeder
        // Renderer-Datensatz einer von `Renderer` und trüge dessen Felder statt seiner eigenen.***
        //
        // ⚠️ *Geprüft statt geglaubt: der gewählte Knoten muss unter dem Kantenziel liegen. Sonst
        // liesse sich als Renderer irgendein Knoten eintragen, und der Fehler fiele erst beim
        // Zeichnen auf.*
        $gewaehlt = $target;

        if ($chosenNodeId !== 0 && $chosenNodeId !== $target->id) {
            $gewaehlt = $this->nodes->byId($chosenNodeId);

            if (! $gewaehlt->isDescendantOf($target)) {
                throw NotYetStorable::thatIsNotAComposedPart($relation->name);
            }
        }

        // ⚠️ *Der Teil und der Verweis auf ihn sind **ein** Akt: ohne die Klammer stünde der Satz in
        // einer Änderungsgruppe und der Verweis, der ihn hält, in einer anderen.*
        $this->changelog?->beginAct();

        try {
            return $this->teilAnlegen($recordId, $relationId, $gewaehlt, $record->recordType);
        } finally {
            $this->changelog?->endAct();
        }
    }

    /** Der Teil selbst und der Verweis, der ihn hält — innerhalb der Klammer von {@see createPart()}. */
    private function teilAnlegen(int $recordId, int $relationId, Node $gewaehlt, RecordType $kind): NodeRecord
    {
        $part = $this->create($gewaehlt->id, $kind);

        // The holder points at it, which is the whole of the relationship.
        // ⚠️ *Ein **Datensatz**verweis und kein Knotenverweis — die einzige Stelle im Kern, die
        // einen schreibt. Der Raum wandert seit TASK-005 mit in die Spalte `value_ref_kind`.*
        $verweis = TypedValue::ofRecordReference($part->id);

        // ⚠️ *Hinten angehängt: zwei Adressen sind zwei Wertzeilen, «und die Reihenfolge braucht `sort_order`» (D-577).*
        $hinterste = -1;

        foreach ($this->valuesOn($recordId, $relationId, '') as $vorhanden) {
            $hinterste = max($hinterste, $vorhanden->position);
        }

        $version = $this->records->putValue(RelationRecord::direct($recordId, $relationId, $verweis, '', $hinterste + 1));

        $this->melden(
            $recordId,
            'record_value',
            'part linked',
            null,
            $this->wertZustand($recordId, $relationId, '', $verweis),
            $version
        );

        $this->vorgabenUebernehmen($part, $gewaehlt);

        return $part;
    }

    /**
     * Eine neue Zeile in einer **Verweisliste**: ein eigener Satz am Ziel, und der Besitzer hängt einen Verweis auf ihn an
     * ([D-937](../../../docs/NewConcept/90-decision-log.md), nach [D-758](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Das Gegenstück zu {@see self::createPart()} an einer Aggregation — «eine Komposition ist eine Aggregation mit genau einem
     * Besitzer» ([D-498](../../../docs/NewConcept/90-decision-log.md)), und dieselbe Ablage für beide
     * ([D-587](../../../docs/NewConcept/90-decision-log.md)): eine Wertzeile mit dem Satzverweis. Der neue Satz gehört dem Besitzer nicht,
     * er wird nur verwiesen. Satz und Verweis sind **ein** Akt.* *Meine Form (INFERRED, D-937): der neue Satz bekommt die Art des
     * Besitzers, wie ein Teil.*
     */
    public function createReferencedRecord(int $recordId, int $relationId): NodeRecord
    {
        $record   = $this->records->find($recordId) ?? throw NotYetStorable::noSuchRecord($recordId);
        // ⚠️ *Verweigert eine Komposition («a composed part is a record of its own»), einen Rahmenknoten und was nichts behält.*
        $relation = $this->writableRelation($recordId, $relationId);
        $target   = $this->nodes->byId($relation->toNodeId);

        if ($relation->isSetting() || ! ($this->framework->branchOf($target)?->holdsData() ?? true)) {
            throw NotYetStorable::thatBranchHasNoRecords($target->name);
        }

        $this->changelog?->beginAct();

        try {
            $neu = $this->create($target->id, $record->recordType);
            $this->appendValue($recordId, $relation->id, TypedValue::ofRecordReference($neu->id));

            return $neu;
        } finally {
            $this->changelog?->endAct();
        }
    }

    /**
     * Eine Zeile aus einer Verweisliste nehmen: **nur der Verweis** geht, der verwiesene Satz bleibt
     * ([D-937](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Eine Aggregation besitzt nicht, also stirbt nichts mit ihr ([D-498](../../../docs/NewConcept/90-decision-log.md)) — ein Kauf,
     * der aus einer Bestellung genommen wird, ist weiter ein Kauf. Angesprochen über den verwiesenen Satz, nicht über die Kante: an einer
     * Kante mit mehreren Werten fielen sonst alle. Eine Komposition weist {@see self::writableRelation()} ab — ihr Teil geht über
     * {@see self::removeRecord()}.*
     */
    public function unlinkReferencedRecord(int $recordId, int $relationId, int $referencedId): void
    {
        $relation = $this->writableRelation($recordId, $relationId);

        foreach ($this->valuesOn($recordId, $relation->id, '') as $zeile) {
            if ($zeile->value->referenceSpace !== ReferenceSpace::Record || $zeile->value->reference !== $referencedId) {
                continue;
            }

            $this->changelog?->beginAct();

            try {
                $this->halterZeileLeeren($zeile);
                $this->angefasst($recordId);
            } finally {
                $this->changelog?->endAct();
            }

            return;
        }
    }

    /**
     * Einen **bestehenden** Satz als Teil an einen Halter hängen — hinten angehängt, wie ein neuer Teil ([D-833](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Gebraucht beim Umbau Stückliste → Revision: Platine, Revision, Positionen und die Betriebsspannung gab es schon; sie bekommen
     * einen neuen Halter. {@see self::appendValue()} verweigert das zu Recht («a composed part is a record of its own»), und
     * {@see self::createPart()} legt einen neuen an. Geprüft wie dort: die Kante hält eigene Sätze, und der Satz liegt am Ziel oder darunter.*
     */
    public function attachPart(int $recordId, int $relationId, int $partId): void
    {
        $record   = $this->records->find($recordId) ?? throw NotYetStorable::noSuchRecord($recordId);
        $relation = $this->relationOf($record, $relationId);
        $target   = $this->nodes->byId($relation->toNodeId);
        $part     = $this->records->find($partId) ?? throw NotYetStorable::noSuchRecord($partId);
        $teilKnoten = $this->nodes->byId($part->nodeId);

        if (! $this->ownsItsRecord($relation, $target) || ($teilKnoten->id !== $target->id && ! $teilKnoten->isDescendantOf($target))) {
            throw NotYetStorable::thatIsNotAComposedPart($relation->name);
        }

        $verweis   = TypedValue::ofRecordReference($partId);
        $hinterste = -1;

        foreach ($this->valuesOn($recordId, $relationId, '') as $vorhanden) {
            if ($vorhanden->value->reference === $partId) {
                return;
            }

            $hinterste = max($hinterste, $vorhanden->position);
        }

        $this->changelog?->beginAct();

        try {
            $version = $this->records->putValue(RelationRecord::direct($recordId, $relationId, $verweis, '', $hinterste + 1));
            $this->melden($recordId, 'record_value', 'part linked', null, $this->wertZustand($recordId, $relationId, '', $verweis), $version);
        } finally {
            $this->changelog?->endAct();
        }
    }

    /**
     * Eine Teilzeile direkt **unter** einer bestehenden einfügen ([D-830](../../../docs/NewConcept/90-decision-log.md)) — am selben
     * Knoten und in derselben Art wie diese Zeile; die Zeilen dahinter rücken eine Stelle nach.
     *
     * ⚠️ *Sein Wort: «mach doch gleich mal ein plus hinter jede zeile von der postions tabelle so dass man eine zeile einfügen kann (ist
     * automatisch gleiche typ (entry ... ) wie die zeile». Angelegt wird über {@see self::createPart()} — dieselbe Prüfung, derselbe
     * Vorgabesatz (D-827); danach nur die Stellen der Zeiger neu gezählt, alles in einer Änderungsgruppe.*
     */
    public function createPartAfter(int $recordId, int $relationId, int $afterPartId): NodeRecord
    {
        $nach = $this->records->find($afterPartId) ?? throw NotYetStorable::noSuchRecord($afterPartId);

        $this->changelog?->beginAct();

        try {
            $teil = $this->createPart($recordId, $relationId, $nach->nodeId);

            if ($teil->recordType !== $nach->recordType) {
                $this->retypeRecord($teil->id, $nach->recordType);
                $teil = $this->records->find($teil->id) ?? $teil;
            }

            $zeiger = $this->valuesOn($recordId, $relationId, '');
            usort($zeiger, static fn (RelationRecord $a, RelationRecord $b): int => [$a->position, $a->id] <=> [$b->position, $b->id]);

            $reihe = [];

            foreach ($zeiger as $zeile) {
                if ($zeile->value->reference === $teil->id) {
                    continue;
                }

                $reihe[] = $zeile;

                if ($zeile->value->reference === $afterPartId) {
                    foreach ($zeiger as $neu) {
                        if ($neu->value->reference === $teil->id) {
                            $reihe[] = $neu;
                        }
                    }
                }
            }

            foreach ($reihe as $stelle => $zeile) {
                if ($zeile->position === $stelle) {
                    continue;
                }

                $version = $this->records->putValue(new RelationRecord($zeile->recordId, $zeile->relationId, $zeile->locale, $zeile->value, $zeile->id, $stelle));
                $this->melden($recordId, 'record_value', 'part moved', null, $this->wertZustand($recordId, $relationId, $zeile->locale, $zeile->value), $version);
            }

            return $teil;
        } finally {
            $this->changelog?->endAct();
        }
    }

    /**
     * Eine neue Teilzeile übernimmt die Werte aus dem gefüllten `default`-Satz ihres Knotens ([D-827](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Sein Wort: «3 stimmt» — auf die Frage, ob neue Zeilen die Anzahl 1 bekommen. Nicht am Feldnamen, sondern am Vorgabesatz
     * (D-026: «at model level there are no values, only defaults»). Nur einfache Werte und Knotenverweise: ein Satzverweis oder ein Teil
     * des Vorgabesatzes gehört diesem und darf nicht in zwei Zeilen stehen. Eine Vorgabe selbst übernimmt nichts.*
     */
    private function vorgabenUebernehmen(NodeRecord $part, Node $knoten): void
    {
        if ($part->recordType === RecordType::Default) {
            return;
        }

        foreach ($this->records->defaultsOfNode($knoten->id) as $vorgabe) {
            $werte = $this->records->valuesOf($vorgabe->id);

            if ($werte === []) {
                continue;
            }

            foreach ($werte as $wert) {
                if ($wert->value->isNothing() || $wert->value->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Record) {
                    continue;
                }

                $this->put($part->id, $wert->relationId, $wert->value, $wert->locale);
            }

            return;
        }
    }

    /**
     * Every part a record owns, by the relation that reaches it.
     *
     * ⚠️ **Read from the holder's own values**, because that is the only place the link lives. *One
     * query per level rather than one per value: a parts list of thirty rows asks once, which is what
     * `CD-7` is about.*
     *
     * ⚠️ *Geschlüsselt über die **Kante** und nicht mehr über einen Pfad (Fassung 39, TASK-002).
     * **Trägt eine Kante mehrere Teile** ([D-548](../../../docs/NewConcept/90-decision-log.md)),
     * nennt diese Liste den ersten — sie beantwortet «welcher Teil hängt an dieser Kante», und wer
     * alle braucht, fragt {@see self::settingPartsOf()}.*
     *
     * @return array<int, int> Kanten-Id ⇒ the part record's id
     */
    public function partsOf(int $recordId): array
    {
        $record = $this->records->find($recordId);

        if ($record === null) {
            return [];
        }

        $model = $this->nodes->byId($record->nodeId);
        $owned = [];

        foreach ($this->relations->fieldRelationsOf($this->framework->inheritanceOwnersOf($model)) as $relation) {
            $target = $this->nodes->byId($relation->toNodeId);
            $branch = $this->framework->branchOf($target);

            if ($this->ownsItsRecord($relation, $target)) {
                $owned[$relation->id] = true;
            }
        }

        $parts = [];

        // ⚠️ **Ein Verweis auf einen *Knoten* ist kein Teil** ([D-684](../../../docs/NewConcept/90-decision-log.md)).
        // *Seit die Renderer-Wahl den gewählten Knoten nennt statt einen Teildatensatz, stünde hier
        // sonst eine Knotennummer als Satznummer — **gemessen: «There is no record 43511», und 43511
        // ist der Knoten `form`.** Der Raum steht an der Zeile ([D-597](../../../docs/NewConcept/90-decision-log.md)),
        // also wird er gefragt und nicht geraten.*
        foreach ($this->records->valuesOf($recordId) as $value) {
            if (isset($owned[$value->relationId])
                && $value->value->reference !== null
                && $value->value->referenceSpace !== ReferenceSpace::Node
            ) {
                $parts[$value->relationId] ??= $value->value->reference;
            }
        }

        return $parts;
    }

    /**
     * Take a value out again, so the attribute is simply unanswered (D-232's three states).
     *
     * ⚠️ **Hier stand ein zweiter Weg `clearPath()` daneben, und er ist mit der Spalte gefallen**
     * (Fassung 39, TASK-002). *Er nahm eine Adresse als Text entgegen, weil der zweite Wert eines
     * Feldes einmal `<Kante>.1` hiess — **gemessen hat so keine lebende Zeile je geheissen**, und
     * mehrere Werte sind seit [D-530](../../../docs/NewConcept/90-decision-log.md) mehrere Zeilen auf
     * derselben Kante. **Wer genau eine davon meint, nimmt ihre Id** ({@see self::removeRecord()},
     * {@see \Taxmod\Core\Repository\RecordRepository::forgetValueById()}), nicht einen längeren Text.*
     */
    public function clear(int $recordId, int $relationId, string $locale = ''): void
    {
        if ($this->wertLeeren($recordId, $relationId, $locale)) {
            $this->angefasst($recordId);
        }
    }

    /**
     * Eine Wertzeile herausnehmen **und es melden**.
     *
     * ⚠️ *Der Vorher-Zustand wird vor dem Entfernen gelesen — danach gäbe es ihn nicht mehr, und ein
     * «gelöscht, aber was?» ist keine Chronik. Die Version, die diese Änderung erzeugt hat, gibt der
     * Speicher zurück: es ist die, mit der die Zeile in den Schatten geht.*
     */
    /** @return bool whether a value was there to take out */
    private function wertLeeren(int $recordId, int $relationId, string $locale): bool
    {
        $vorher = null;

        foreach ($this->records->valuesOf($recordId) as $stand) {
            if ($stand->relationId === $relationId && $stand->locale === $locale && ! $stand->isPreset()) {
                $vorher = $this->wertZustand($recordId, $relationId, $locale, $stand->value);
                break;
            }
        }

        // D-1692: nothing there is nothing to take out — no statement for each empty field of a whole form.
        if ($vorher === null) {
            return false;
        }

        $version = $this->records->forgetValue($recordId, $relationId, $locale);

        // ⚠️ *Nichts zu löschen ist kein Ereignis — ein Buch, das Nicht-Ereignisse aufschreibt, liest
        // niemand (dieselbe Regel wie bei {@see Labels}).*
        $this->melden($recordId, 'record_value', 'value cleared', $vorher, null, $version);

        return true;
    }

    /**
     * **Genau die** Zeile, die einen Teil hält — über ihre Id, nicht über ihre Kante.
     *
     * ⚠️ **Der Unterschied zählt, seit die Adresse eine Kante ist** (Fassung 39, TASK-002). *Eine
     * Kante mit `1..*` trägt mehrere Teile ([D-548](../../../docs/NewConcept/90-decision-log.md)),
     * und die sind mehrere **Zeilen** auf derselben Kante
     * ([D-530](../../../docs/NewConcept/90-decision-log.md)). Über die Kante geleert fielen **alle** —
     * also über die Id. **Vorher unterschied der Pfad sie**, und genau diese Unterscheidung darf mit
     * ihm nicht verlorengehen.*
     */
    private function halterZeileLeeren(RelationRecord $halter): void
    {
        if ($halter->id === null) {
            return;
        }

        $vorher  = $this->wertZustand($halter->recordId, $halter->relationId, $halter->locale, $halter->value);
        $version = $this->records->forgetValueById($halter->id);

        if ($version === null) {
            return;
        }

        $this->melden($halter->recordId, 'record_value', 'value cleared', $vorher, null, $version);
    }

    /**
     * Einen Datensatz entfernen — **umkehrbar**, mit Schattenzeilen, Änderungsgruppe und Version.
     *
     * ⚠️ **Sein Beschluss** ([D-653](../../../docs/NewConcept/90-decision-log.md)): *«Baue mal die
     * Auswahl und das Löschen».* **Der Weg dorthin war schon da und nur nicht erreichbar:**
     * *{@see self::satzEntfernen()} meldet seit jeher, und {@see \Taxmod\Core\Repository\RecordRepository::forgetRecord()}
     * legt Satz und Werte in den Schatten ([D-536](../../../docs/NewConcept/90-decision-log.md),
     * [D-537](../../../docs/NewConcept/90-decision-log.md)) — es gab nur keinen öffentlichen Weg
     * dahin, sondern nur den Nebenweg der Renderer-Wahl.*
     *
     * ⚠️ **Ist der Satz ein *Teil*, geht die Zeile mit, die auf ihn zeigt** — *sonst bliebe ein
     * `value_ref` auf einen Satz stehen, den es nicht mehr gibt. **Genau dieser Fehler ist am
     * 2026-09-05 schon einmal gemacht worden**, als die Renderer-Wahl den Teil wegnahm und den
     * Zeiger stehenliess ({@see self::chooseSettingRecord()}); `dangling-reference-check` misst ihn.*
     *
     * ⚠️ *Beides in **einer** Änderungsgruppe ([D-348](../../../docs/NewConcept/90-decision-log.md)):
     * der Zeiger und der Satz sind eine Handlung, und ein Rückgängig, das nur die Hälfte zurückholt,
     * wäre keines.*
     *
     * ⚠️ **Seine eigenen Teile gehen mit, rekursiv** ([D-535](../../../docs/NewConcept/90-decision-log.md): *«Löschen nimmt Werte
     * und eigene Teile mit»*; [D-1097](../../../docs/NewConcept/90-decision-log.md): *«wird der kopf gelöscht stirbt auch dei
     * postion»*). *Jeder Teil geht wie der Satz selbst in den Schatten, im selben Akt.*
     *
     * ⚠️ **Verweigert, solange ein Satz ausserhalb dieses Kopfes auf einen seiner Teile zeigt**
     * ([D-1099](../../../docs/NewConcept/90-decision-log.md), *«f3 verweigern»*). *Verweise der Teile untereinander und vom Kopf
     * hindern nicht (seine Form, INFERRED dort).*
     *
     * ⚠️ **Ist der Satz selbst ein Teil, gilt dieselbe Sperre für ihn** ([D-1110](../../../docs/NewConcept/90-decision-log.md),
     * *«1-4»*): *ein Verweis von ausserhalb seines Kopfes verweigert; vom Kopf und von dessen anderen Teilen nicht (seine Form,
     * INFERRED dort). Ein Verweis auf einen Satz, der kein Teil ist, hindert weiterhin nicht
     * ([D-604](../../../docs/NewConcept/90-decision-log.md) macht ihn sichtbar).*
     *
     * ```mermaid
     * flowchart LR
     *   K["Satz"] --> T["eigene Teile, Ebene für Ebene, eine Abfrage je Ebene"]
     *   T --> V{"fremder Verweis auf einen Teil — oder, ist der Satz ein Teil, auf ihn?"}
     *   V -->|ja| X["verweigert, nennt wer"]
     *   V -->|nein| S["Kopf und Teile in den Schatten, ein Akt"]
     * ```
     */
    public function removeRecord(int $recordId): void
    {
        $satz = $this->records->find($recordId) ?? throw NotYetStorable::noSuchRecord($recordId);

        $teile = $this->eigeneTeileRekursiv($satz->id);

        $this->fremdeVerweiseVerweigern($satz->id, $teile);

        // D-1270: only a row that *owns* the record is emptied with it. A row that merely points at it (an aggregation, e.g.
        // the place of a booking line) stays as it is; emptying it falsified the stock (measured by the Lager thread, D-1093).
        $verweise = $this->records->referrersOfMany([$satz->id])[$satz->id] ?? [];
        $besitzt  = $this->besitzendeKanten(array_values(array_unique(array_map(static fn (RelationRecord $z): int => $z->relationId, $verweise))));
        $halter   = array_values(array_filter($verweise, static fn (RelationRecord $z): bool => $besitzt[$z->relationId] ?? false));

        // D-1629: what the record points at may sum it (a backward calculation step) — read before it goes, reckoned again in the same
        // act, so the sum falls at once and an undo brings both back.
        $verwiesen = [];

        foreach ($this->records->valuesOfMany([$satz->id, ...$teile]) as $zeilen) {
            foreach ($zeilen as $zeile) {
                if ($zeile->value->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Record && $zeile->value->reference !== null) {
                    $verwiesen[$zeile->value->reference] = true;
                }
            }
        }

        $verwiesen = array_values(array_diff(array_keys($verwiesen), [$satz->id, ...$teile]));

        $this->changelog?->beginAct();

        try {
            foreach ($halter as $zeile) {
                $this->halterZeileLeeren($zeile);
            }

            $this->satzEntfernen($recordId);

            foreach ($teile as $teil) {
                $this->satzEntfernen($teil);
            }

            $this->rewriteDerivedOf($verwiesen);
        } finally {
            $this->changelog?->endAct();
        }
    }

    /**
     * Alle Teile, die dieser Satz besitzt, und deren Teile — Ebene für Ebene, **eine** Abfrage je Ebene und Repository (`CD-7`).
     *
     * ⚠️ *Ein Teil ist, worauf ein Satz über eine besitzende Kante zeigt ({@see self::ownsItsRecord()}, [D-938](../../../docs/NewConcept/90-decision-log.md)),
     * nie ein Knotenverweis. Wer schon gesehen wurde, wird nicht noch einmal betreten — ein Kreis endet so von selbst.*
     *
     * @return list<int> Die Teil-Ids, oben zuerst; ohne den Satz selbst.
     */
    private function eigeneTeileRekursiv(int $recordId): array
    {
        $gesehen = [$recordId => true];
        $teile   = [];
        $ebene   = [$recordId];
        $besitzt = [];

        while ($ebene !== []) {
            $werte = $this->records->valuesOfMany($ebene);
            $offen = [];

            foreach ($werte as $zeilen) {
                foreach ($zeilen as $zeile) {
                    if (! isset($besitzt[$zeile->relationId]) && $zeile->value->reference !== null) {
                        $offen[$zeile->relationId] = $zeile->relationId;
                    }
                }
            }

            $besitzt += $this->besitzendeKanten(array_values($offen));
            $naechste = [];

            foreach ($werte as $zeilen) {
                foreach ($zeilen as $zeile) {
                    $ziel = $zeile->value->reference;

                    if ($ziel === null
                        || $zeile->value->referenceSpace === ReferenceSpace::Node
                        || ! ($besitzt[$zeile->relationId] ?? false)
                        || isset($gesehen[$ziel])
                    ) {
                        continue;
                    }

                    $gesehen[$ziel] = true;
                    $naechste[]     = $ziel;
                }
            }

            // *Nur was es gibt: ein Verweis ins Leere ist kein Teil, den man löschen könnte.*
            $ebene = array_keys($this->records->byIds($naechste));
            $teile = [...$teile, ...$ebene];
        }

        return $teile;
    }

    /**
     * Welche dieser Kanten ihren Satz besitzt — für alle in einem Zug: Kanten, Ziele und für Einstellungen deren eigene Felder.
     *
     * ⚠️ *Dieselbe Antwort wie {@see self::ownsItsRecord()}, nur ohne eine Abfrage je Kante (`CD-7`).*
     *
     * @param  list<int>         $relationIds
     * @return array<int, bool>  Kanten-Id ⇒ besitzt; eine unbekannte Kante besitzt nichts.
     */
    private function besitzendeKanten(array $relationIds): array
    {
        if ($relationIds === []) {
            return [];
        }

        $kanten = $this->relations->byIds($relationIds);
        $ziele  = $this->nodes->byIds(array_values(array_unique(array_map(static fn (Relation $r): int => $r->toNodeId, $kanten))));
        $mitFeldern = [];

        $einstellungsZiele = [];

        foreach ($kanten as $kante) {
            if ($kante->isSetting()) {
                $einstellungsZiele[$kante->toNodeId] = $kante->toNodeId;
            }
        }

        if ($einstellungsZiele !== []) {
            foreach ($this->relations->fieldRelationsOf(array_values($einstellungsZiele)) as $feld) {
                $mitFeldern[$feld->fromNodeId] = true;
            }
        }

        $aus = array_fill_keys($relationIds, false);

        foreach ($kanten as $id => $kante) {
            $ziel = $ziele[$kante->toNodeId] ?? null;

            if ($ziel === null) {
                continue;
            }

            $aus[$id] = $kante->isSetting()
                ? isset($mitFeldern[$ziel->id])
                : $this->ownsItsRecord($kante, $ziel);
        }

        return $aus;
    }

    /**
     * [D-1099](../../../docs/NewConcept/90-decision-log.md): zeigt ein Satz ausserhalb dieses Kopfes auf einen seiner Teile, wird
     * nicht gelöscht. [D-1110](../../../docs/NewConcept/90-decision-log.md): ist der Satz **selbst** ein Teil, gilt dieselbe Sperre
     * für ihn — Verweise von seinem Kopf und von den Teilen dieses Kopfes hindern nicht (seine Form, INFERRED dort).
     *
     * ⚠️ *Eine Abfrage für die Verweise auf Satz und Teile zusammen, eine für die Namen der Felder; ist der Satz ein Teil, dazu die
     * Kanten-Frage und die Teile seines Kopfes, Ebene für Ebene (`CD-7`).*
     *
     * @param list<int> $teile
     */
    private function fremdeVerweiseVerweigern(int $satzId, array $teile): void
    {
        $verweise = $this->records->referrersOfMany([$satzId, ...$teile]);
        $drinnen  = array_fill_keys([$satzId, ...$teile], true);
        $fremd    = [];

        $aufSich = $verweise[$satzId] ?? [];

        if ($aufSich !== []) {
            $besitzt = $this->besitzendeKanten(array_values(array_unique(array_map(static fn (RelationRecord $z): int => $z->relationId, $aufSich))));
            $kopf    = null;

            foreach ($aufSich as $zeile) {
                if ($besitzt[$zeile->relationId] ?? false) {
                    $kopf = $zeile->recordId;
                    break;
                }
            }

            if ($kopf !== null) {
                $familie = $drinnen + array_fill_keys([$kopf, ...$this->eigeneTeileRekursiv($kopf)], true);

                foreach ($aufSich as $zeile) {
                    if (! isset($familie[$zeile->recordId])) {
                        $fremd[] = [$satzId, $zeile];
                    }
                }
            }
        }

        foreach ($teile as $teil) {
            foreach ($verweise[$teil] ?? [] as $zeile) {
                if (! isset($drinnen[$zeile->recordId])) {
                    $fremd[] = [$teil, $zeile];
                }
            }
        }

        if ($fremd === []) {
            return;
        }

        $namen = $this->relations->byIds(array_values(array_unique(array_map(static fn (array $f): int => $f[1]->relationId, $fremd))));
        $wer   = [];

        foreach ($fremd as [$teil, $zeile]) {
            $wer[] = sprintf(
                'part #%d ← record #%d («%s»)',
                $teil,
                $zeile->recordId,
                $namen[$zeile->relationId]->name ?? '#' . $zeile->relationId
            );
        }

        throw NotYetStorable::partsStillReferenced($satzId, $wer);
    }

    /**
     * Einen Teil an einen anderen Kopf hängen, über dasselbe Feld — **die Id bleibt**, also bleibt jeder Verweis auf ihn gültig.
     *
     * ⚠️ *[D-1098](../../../docs/NewConcept/90-decision-log.md), sein Wort: «f2 wecheln erlauben» — «der Teil wird umgehängt, nicht
     * neu angelegt». Die Zeile beim alten Kopf geht, eine neue steht hinten in der Liste des neuen: ein Akt
     * ([D-348](../../../docs/NewConcept/90-decision-log.md)). Meine Form (INFERRED dort): nur innerhalb desselben Feldes.*
     */
    public function movePart(int $partId, int $toRecordId, int $relationId): void
    {
        $this->records->find($partId) ?? throw NotYetStorable::noSuchRecord($partId);
        $neu    = $this->records->find($toRecordId) ?? throw NotYetStorable::noSuchRecord($toRecordId);
        $kante  = $this->relationOf($neu, $relationId);
        $halter = $this->records->holdersOf([$partId])[$partId] ?? null;

        if (! $this->ownsItsRecord($kante, $this->nodes->byId($kante->toNodeId))) {
            throw NotYetStorable::thatIsNotAComposedPart($kante->name);
        }

        if ($halter === null || $halter->relationId !== $kante->id) {
            throw NotYetStorable::notAPartOnThatField($partId, $kante->name);
        }

        if ($halter->recordId === $toRecordId) {
            return;
        }

        if ($toRecordId === $partId || in_array($toRecordId, $this->eigeneTeileRekursiv($partId), true)) {
            throw NotYetStorable::notAPartOnThatField($partId, $kante->name);
        }

        $dort = $this->valuesOn($toRecordId, $kante->id, '');

        if (! $kante->multiplicity->allowsMany() && $dort !== []) {
            throw NotYetStorable::fieldAlreadyHoldsItsPart($kante->name, $toRecordId);
        }

        $hinterste = -1;

        foreach ($dort as $vorhanden) {
            $hinterste = max($hinterste, $vorhanden->position);
        }

        $verweis = TypedValue::ofRecordReference($partId);

        $this->changelog?->beginAct();

        try {
            $this->halterZeileLeeren($halter);

            $version = $this->records->putValue(RelationRecord::direct($toRecordId, $kante->id, $verweis, '', $hinterste + 1));
            $this->melden($toRecordId, 'record_value', 'part linked', null, $this->wertZustand($toRecordId, $kante->id, '', $verweis), $version);
        } finally {
            $this->changelog?->endAct();
        }

        $this->angefasst($halter->recordId);
        $this->angefasst($toRecordId);
    }

    /**
     * D-1404: the references a field holds in a new order — the pin rows of a display stored as pin 1 … 8, then the SD pins. The rows are
     * written anew at the positions of the list; ids and every reference to them stay. One act.
     *
     * @param list<int> $order the record or node ids the field holds, each once, in the order wanted
     */
    public function reorderValues(int $recordId, int $relationId, array $order): void
    {
        $satz  = $this->records->find($recordId) ?? throw NotYetStorable::noSuchRecord($recordId);
        $kante = $this->relationOf($satz, $relationId);
        $zeilen = [];

        foreach ($this->valuesOn($recordId, $kante->id, '') as $zeile) {
            if (! $zeile->value->isAReference() || $zeile->value->reference === null) {
                throw NotYetStorable::orderDoesNotMatch($kante->name, $recordId);
            }

            $zeilen[$zeile->value->reference] = $zeile;
        }

        $order = array_map('intval', $order);

        if (count($order) !== count($zeilen) || count(array_unique($order)) !== count($order) || array_diff($order, array_keys($zeilen)) !== []) {
            throw NotYetStorable::orderDoesNotMatch($kante->name, $recordId);
        }

        $this->changelog?->beginAct();

        try {
            foreach ($zeilen as $zeile) {
                $this->halterZeileLeeren($zeile);
            }

            foreach ($order as $stelle => $id) {
                $wert    = $zeilen[$id]->value;
                $version = $this->records->putValue(RelationRecord::direct($recordId, $kante->id, $wert, '', $stelle));
                $this->melden($recordId, 'record_value', 'value reordered', null, $this->wertZustand($recordId, $kante->id, '', $wert), $version);
            }
        } finally {
            $this->changelog?->endAct();
        }

        $this->angefasst($recordId);
    }

    /**
     * Einen Satz neben sich kopieren — mit allen Werten; was er als Teil besitzt (eine Komposition), wird mitkopiert, was er nur
     * verweist, wird weiter verwiesen. Ein Akt.
     *
     * ⚠️ *Sein Wort am 2026-10-28: «record duplizieren fehlt 1% toleranz copieren und 6% draus machen» — ein Widerstand wie der andere,
     * nur ein Wert anders. Die Kopie entsteht ohne Vorbelegung und ohne Pflichtteile, weil sie beides vom Original mitbringt.*
     */
    public function duplicate(int $recordId): NodeRecord
    {
        $satz = $this->records->find($recordId) ?? throw NotYetStorable::noSuchRecord($recordId);

        $this->changelog?->beginAct();

        try {
            $kopie = $this->satzKopieren($satz);

            // 22.12. (1.0.1): an order item copied stood alone without its order — a part copied «next to itself» hangs at the same
            // holder, as its sibling (D-498: a part belongs to exactly one holder, so the copy gets its own place there).
            $halter = $this->records->holdersOf([$satz->id])[$satz->id] ?? null;

            if ($halter !== null && ($besitzer = $this->records->find($halter->recordId)) !== null) {
                $kante = $this->relationOf($besitzer, $halter->relationId);

                // A field taking one keeps its one part; the copy then stands alone as before.
                if ($kante->multiplicity->allowsMany() && $this->ownsItsRecord($kante, $this->nodes->byId($kante->toNodeId))) {
                    $this->attachPart($besitzer->id, $kante->id, $kopie->id);
                    $this->angefasst($besitzer->id);
                }
            }
        } finally {
            $this->changelog?->endAct();
        }

        $this->angefasst($kopie->id);

        return $kopie;
    }

    /** D-1481: a part copied with its own parts, for another holder — {@see self::attachPart()} hangs it there. Answers the copy's id. */
    public function copyPart(int $partId): int
    {
        $teil = $this->records->find($partId) ?? throw NotYetStorable::noSuchRecord($partId);

        $this->changelog?->beginAct();

        try {
            return $this->satzKopieren($teil)->id;
        } finally {
            $this->changelog?->endAct();
        }
    }

    private function satzKopieren(NodeRecord $satz): NodeRecord
    {
        $neu = new NodeRecord(0, $satz->nodeId, $satz->nodeVersion, $this->clock->now()->format('Y-m-d H:i:s'), $satz->recordType);
        $id  = $this->records->add($neu);
        $this->melden($id, 'record', 'record created', null, $this->satzZustand($neu), 1);

        $model    = $this->nodes->byId($satz->nodeId);
        $besessen = [];

        foreach ($this->relations->fieldRelationsOf($this->framework->inheritanceOwnersOf($model)) as $relation) {
            $besessen[$relation->id] = $this->ownsItsRecord($relation, $this->nodes->byId($relation->toNodeId));
        }

        foreach ($this->records->valuesOf($satz->id) as $wert) {
            // D-1794: the copy stands in the same node and follows its presets as the original does — they are not copied in.
            if ($wert->isPreset()) {
                continue;
            }

            $value = $wert->value;

            // *Ein Teil gehört genau einem Besitzer (D-498) — die Kopie bekommt ihren eigenen, kein zweiter Verweis auf den alten.*
            if (($besessen[$wert->relationId] ?? false) && $value->reference !== null && $value->referenceSpace !== ReferenceSpace::Node) {
                $teil = $this->records->find($value->reference);

                if ($teil !== null) {
                    $value = TypedValue::ofRecordReference($this->satzKopieren($teil)->id);
                }
            }

            $version = $this->records->putValue(RelationRecord::direct($id, $wert->relationId, $value, $wert->locale, $wert->position));
            $this->melden($id, 'record_value', 'value copied', null, $this->wertZustand($id, $wert->relationId, $wert->locale, $value), $version);
        }

        return new NodeRecord($id, $neu->nodeId, $neu->nodeVersion, $neu->createdAt, $neu->recordType);
    }

    /**
     * Die **Art** eines bestehenden Datensatzes umstellen.
     *
     * ⚠️ **Sein Wort:** *«default / user / example muss einstellbar sein.»* *Gewaehlt wurde sie beim
     * Anlegen ([D-651](../../../docs/NewConcept/90-decision-log.md),
     * [D-653](../../../docs/NewConcept/90-decision-log.md)) und danach nie wieder — sie stand als
     * Spalte da, und was man einmal falsch waehlt, blieb falsch.*
     *
     * ⚠️ **Was umgestellt wird, ist eine Wirkung und keine Beschriftung**
     * ([D-654](../../../docs/NewConcept/90-decision-log.md)): *«der Unterschied ist, dass der
     * `default` eine Vorgabe macht, die auch bei der Eingabe verwendet werden soll — eine
     * Vorbelegung.»* **Ein Satz, der zu `default` wird, greift ab sofort in jeden neuen Datensatz
     * dieses Knotens ein; einer, der es aufhoert zu sein, tut es nicht mehr.**
     *
     * ⚠️ *Gleiche Art heisst: nichts geschieht. **Kein Akt, keine Version, keine Schattenzeile** — ein
     * Formular, das seinen eigenen Zustand zurueckschickt, ist kein Ereignis, und eine Chronik voll
     * solcher Zeilen waere die Chronik unbrauchbar.*
     */
    /**
     * Einen Satz in den Vater oder in ein Kind seines Knotens verschieben.
     *
     * ⚠️ **Sein Wort, 2026-09-12 ([D-756](../../../docs/NewConcept/90-decision-log.md)):** *«Datensatz in Kindknoten oder Vater
     * verschieben».* *Die Werte bleiben, denn sie hängen an Kanten, nicht am Knoten: nach unten sieht das Kind jedes Feld des
     * Vaters; nach oben bleiben Werte an Feldern, die der Vater nicht hat, in der Zeile stehen und werden erst wieder sichtbar,
     * wenn der Satz zurückkommt. Nur Nachbarn — Vater oder direktes Kind —, ein Schritt je Akt.*
     *
     * ⚠️ **`$anywhere`: in jeden Knoten desselben Astes** ([D-1073](../../../docs/NewConcept/90-decision-log.md)) — sein Wort
     * 2026-11-01: *«wo es abgelegt ist im tax baum das müsste ich ja auch ändern können daraufhin müssen sich die felder ändern»*.
     * *Für die Materialseite des Lagers; die Maske bleibt beim Schritt zu den Nachbarn.*
     */
    public function moveRecord(int $recordId, int $targetNodeId, bool $anywhere = false): NodeRecord
    {
        $satz   = $this->records->find($recordId) ?? throw NotYetStorable::noSuchRecord($recordId);
        $knoten = $this->nodes->byId($satz->nodeId);
        $ziel   = $this->nodes->byId($targetNodeId);

        if ($ziel->id === $knoten->id) {
            return $satz;
        }

        if ($anywhere ? ($this->framework->branchOf($knoten) === null || $this->framework->branchOf($knoten) !== $this->framework->branchOf($ziel)) : ($knoten->parentNodeId !== $ziel->id && $ziel->parentNodeId !== $knoten->id)) {
            throw $anywhere ? NotYetStorable::notInTheTreeOf($ziel->name, $knoten->name) : NotYetStorable::notANeighbourOf($ziel->name, $knoten->name);
        }

        // ⚠️ *Ein Verweis, der den Satz bisher wählen durfte, darf es danach auch noch — sonst zeigte er auf einen Satz ausserhalb
        // seiner Auswahl («alle Sätze unter dem Ziel», D-753). Abgewiesen, nicht geräumt: der Verweis gehört einem anderen Satz.*
        $gestrandet = array_map(static fn (Relation $r): string => $r->name, $this->strandedOnMove($recordId, $ziel->id));

        if ($gestrandet !== []) {
            throw NotYetStorable::wouldStrandReferences($satz->id, $ziel->name, implode(', ', array_unique($gestrandet)));
        }

        $vorher = $this->satzZustand($satz);
        $danach = new NodeRecord($satz->id, $ziel->id, $ziel->version, $satz->createdAt, $satz->recordType, $satz->relationId);

        $this->changelog?->beginAct();

        try {
            // ⚠️ **Nach oben fallen die Werte an Feldern, die der Vater nicht hat — mit Ansage, nie still** (sein Wort: *«zum Vater
            // werden Felder gelöscht, wenn dieser weniger hat … aber nicht stillschweigend, nur mit Ansage»*). *Die Ansage macht der
            // Dialog aus {@see self::lostOnMove()}; hier wird geräumt, jede Zeile im Buch.*
            foreach ($this->lostOnMove($recordId, $ziel->id) as $verloren) {
                foreach ($this->valuesOn($recordId, $verloren->id, '') as $zeile) {
                    $this->clear($recordId, $verloren->id, $zeile->locale);
                }
            }

            $version = $this->records->moveRecord($recordId, $ziel->id);
            $this->melden($recordId, 'record', 'record moved', $vorher, $this->satzZustand($danach), $version);

            // ⚠️ *Der neue Knoten rechnet und setzt zusammen, was er rechnet und zusammensetzt (D-885, D-1022) — im selben Akt.*
            $this->angefasst($recordId);
        } finally {
            $this->changelog?->endAct();
        }

        return $danach;
    }

    /**
     * Die Felder fremder Sätze, die auf diesen Satz zeigen und ihn am Ziel nicht mehr wählen dürften (D-753, D-1073).
     *
     * ⚠️ *Nur, was vorher passte: ein Verweis, der schon heute ausserhalb seiner Auswahl zeigt, hält den Umzug nicht auf.*
     *
     * @return list<Relation>
     */
    public function strandedOnMove(int $recordId, int $targetNodeId): array
    {
        $satz = $this->records->find($recordId);

        if ($satz === null) {
            return [];
        }

        $alt  = $this->nodes->byId($satz->nodeId);
        $neu  = $this->nodes->byId($targetNodeId);
        $deckt = static fn (int $feldZiel, Node $knoten): bool => $feldZiel === $knoten->id || in_array($feldZiel, $knoten->ancestorIds(), true);
        $aus  = [];

        foreach ($this->records->referrersOf($recordId) as $zeile) {
            $feld = $this->relations->byId($zeile->relationId);

            if ($feld === null || $feld->isSetting() || $feld->kind !== RelationKind::Aggregation) {
                continue;
            }

            if ($deckt($feld->toNodeId, $alt) && ! $deckt($feld->toNodeId, $neu)) {
                $aus[$feld->id] = $feld;
            }
        }

        return array_values($aus);
    }

    /**
     * Welche Felder ihre Werte verlieren, wenn der Satz zu diesem Knoten geht — die Ansage vor dem Verschieben (D-756).
     *
     * @return list<Relation> Felder, an denen der Satz Werte hält und die das Ziel nicht hat.
     */
    public function lostOnMove(int $recordId, int $targetNodeId): array
    {
        return $this->lostOnMoveMany([$recordId], $targetNodeId)[$recordId] ?? [];
    }

    /**
     * Dieselbe Ansage für mehrere Sätze zum selben Ziel — in wenigen Abfragen statt einigen je Satz (`CD-7`, [D-764](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Gemessen am 2026-09-13: der Dialog «Move» fragte je Satz das Ziel, dessen Felder und jedes verlorene Feld einzeln —
     * drei und mehr Abfragen je Zeile der Satztabelle, auch wenn niemand den Dialog öffnet.*
     *
     * @param  list<int>                   $recordIds
     * @return array<int, list<Relation>> Satz-Id ⇒ Felder, an denen er Werte hält und die das Ziel nicht hat.
     */
    public function lostOnMoveMany(array $recordIds, int $targetNodeId): array
    {
        if ($recordIds === []) {
            return [];
        }

        $ziel = $this->nodes->byId($targetNodeId);
        $dort = [];

        foreach ($this->relations->fieldRelationsOf($this->framework->inheritanceOwnersOf($ziel)) as $feld) {
            $dort[$feld->id] = true;
        }

        $felder = [];
        $aus    = [];

        foreach ($this->records->valuesOfMany($recordIds) as $satzId => $werte) {
            $verloren = [];

            foreach ($werte as $zeile) {
                // D-1794: a preset of the old node is no value the record loses — it simply stops showing there.
                if ($zeile->isPreset() || isset($dort[$zeile->relationId]) || isset($verloren[$zeile->relationId])) {
                    continue;
                }

                if (! array_key_exists($zeile->relationId, $felder)) {
                    $felder[$zeile->relationId] = $this->relations->byId($zeile->relationId);
                }

                if ($felder[$zeile->relationId] !== null) {
                    $verloren[$zeile->relationId] = $felder[$zeile->relationId];
                }
            }

            $aus[(int) $satzId] = array_values($verloren);
        }

        return $aus;
    }

    public function retypeRecord(int $recordId, RecordType $kind): void
    {
        $satz = $this->records->find($recordId) ?? throw NotYetStorable::noSuchRecord($recordId);

        if ($satz->recordType === $kind) {
            return;
        }

        $vorher = $this->satzZustand($satz);

        $this->changelog?->beginAct();

        try {
            $version = $this->records->retypeRecord($recordId, $kind);

            $this->melden(
                $recordId,
                'record',
                'record retyped',
                $vorher,
                // ⚠️ *Der Zustand danach wird aus dem Satz gebaut, den wir schon haben — ein zweites
                // Lesen aus der Datenbank waere eine Abfrage fuer eine Angabe, die hier feststeht.*
                $this->satzZustand(new NodeRecord(
                    $satz->id,
                    $satz->nodeId,
                    $satz->nodeVersion,
                    $satz->createdAt,
                    $kind
                )),
                $version
            );
        } finally {
            $this->changelog?->endAct();
        }
    }

    /** Einen Datensatz entfernen **und es melden** — mit dem Zustand, den er zuletzt hatte. */
    private function satzEntfernen(int $recordId): void
    {
        $satz    = $this->records->find($recordId);
        $version = $this->records->forgetRecord($recordId);

        if ($satz === null) {
            return;
        }

        $this->melden($recordId, 'record', 'record removed', $this->satzZustand($satz), null, $version);
    }

    /**
     * D-1794: the presets of the nodes in its path that live at this record — field → rows, each marked with its node.
     *
     * @return array<int, list<RelationRecord>>
     */
    public function livePresetsOf(int $recordId): array
    {
        return $this->records->livePresetsOf([$recordId])[$recordId] ?? [];
    }

    /** @return list<RelationRecord> */
    public function valuesOf(int $recordId): array
    {
        return $this->records->valuesOf($recordId);
    }

    /**
     * Die Werte vieler Sätze in einer Abfrage (`CD-7`) — der Filter der Satztabelle prüft alle Sätze eines Knotens, nicht nur die der Seite ([D-768](../../../docs/NewConcept/90-decision-log.md)).
     *
     * @param  list<int>                                                $recordIds
     * @return array<int, list<\Taxmod\Core\Model\RelationRecord>>
     */
    public function valuesOfMany(array $recordIds): array
    {
        return $recordIds === [] ? [] : $this->records->valuesOfMany($recordIds);
    }

    /**
     * Die Werte aller Sätze eines Knotens nur in den genannten Feldern, in einer Abfrage ([D-1486](../../../docs/NewConcept/90-decision-log.md)).
     *
     * @param  list<int>                                                $relationIds
     * @return array<int, list<\Taxmod\Core\Model\RelationRecord>> ein Satz ohne Wert in diesen Feldern fehlt
     */
    public function valuesOfNode(int $nodeId, array $relationIds): array
    {
        return $relationIds === [] ? [] : $this->records->valuesOfNode($nodeId, $relationIds);
    }

    /**
     * Welche dieser Datensätze überhaupt eine Wertzeile tragen — **in einer Abfrage** (`CD-7`).
     *
     * ⚠️ **Gebraucht, seit ein leerer `default` nicht mehr als vorhanden zählt**
     * ([D-653](../../../docs/NewConcept/90-decision-log.md)): *«ist ein `default`-Satz da **und
     * gefuellt**, zeichnet er; sonst der `example`-Satz».* **Ohne diese Frage kann der Zeichenweg
     * «gefüllt» nicht von «da» unterscheiden** — und gemessen sind 390 von 454 `default`-Sätzen leer.
     *
     * @param  list<int> $recordIds
     * @return list<int> Die Ids derer, die mindestens eine Wertzeile haben.
     */
    public function filledAmong(array $recordIds): array
    {
        if ($recordIds === []) {
            return [];
        }

        $aus = [];

        foreach ($this->records->valuesOfMany($recordIds) as $recordId => $werte) {
            if ($werte !== []) {
                $aus[] = $recordId;
            }
        }

        return $aus;
    }

    public function countRecordsOf(int $nodeId): int
    {
        return $this->records->countOfNode($nodeId);
    }

    /** @return list<NodeRecord> */
    public function recordsOf(int $nodeId): array
    {
        return $this->records->ofNode($nodeId);
    }

    /**
     * Wer diese Datensätze **hält** — je Satz die Wertzeile, die auf ihn zeigt.
     *
     * ⚠️ *Ein Durchgriff und keine Logik: die Frage ist eine Abfrage, und sie steht im Repository, weil
     * sie eine Abfrage ist. Hier steht sie, damit der Rand nicht am Repository vorbei fragen muss.*
     *
     * @param  list<int> $recordIds
     * @return array<int, \Taxmod\Core\Model\RelationRecord>
     */
    public function holdersOf(array $recordIds): array
    {
        return $this->records->holdersOf($recordIds);
    }
    public function find(int $recordId): ?NodeRecord
    {
        return $this->records->find($recordId);
    }

    /**
     * Alle Wertzeilen, die auf diesen Satz zeigen ([D-902](../../../docs/NewConcept/90-decision-log.md)).
     *
     * @return list<\Taxmod\Core\Model\RelationRecord>
     */
    public function referrersOf(int $recordId): array
    {
        return $this->records->referrersOf($recordId);
    }

    /**
     * Die verweisenden Wertzeilen vieler Sätze in einer Abfrage (D-916).
     *
     * @param  list<int>                                              $recordIds
     * @return array<int, list<\Taxmod\Core\Model\RelationRecord>>
     */
    public function referrersOfMany(array $recordIds): array
    {
        return $recordIds === [] ? [] : $this->records->referrersOfMany($recordIds);
    }

    /**
     * Die Sätze, die über das Feld `$fieldId` auf diesen Satz zeigen, in der Reihenfolge ihrer Nummern — die «Rückverweise» des
     * Satz-Blocks (D-916). Eine Abfrage (`CD-7`).
     *
     * @return list<int>
     */
    public function referrersVia(int $recordId, int $fieldId): array
    {
        $ids = [];

        foreach ($this->referrersOf($recordId) as $zeile) {
            if ($zeile->relationId === $fieldId) {
                $ids[$zeile->recordId] = true;
            }
        }

        $ids = array_keys($ids);
        sort($ids);

        return $ids;
    }

    /**
     * Die Sätze am Ende eines Weges über Satzverweise — je Schritt eine Abfrage (`CD-7`), jeder Satz einmal, in der Reihenfolge des Findens ([D-955](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Gebaut für die Datenblätter einer Stückliste: Revision → Positionen → Part → Quellen. Mit `$whereField` bleibt am Ende nur, wer
     * dort auf den Knoten `$whereValue` zeigt (Art = Datenblatt).*
     *
     * @param  list<int> $path Feld-Ids, eines je Schritt.
     * @return list<int>
     */
    public function recordsAlong(int $startId, array $path, int $whereField = 0, int $whereValue = 0): array
    {
        $saetze = [$startId];

        foreach ($path as $feldId) {
            $weiter = [];

            foreach ($this->valuesOfMany($saetze) as $zeilen) {
                foreach ($zeilen as $zeile) {
                    if ($zeile->relationId === $feldId && $zeile->value->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Record && $zeile->value->reference !== null) {
                        $weiter[$zeile->value->reference] = true;
                    }
                }
            }

            $saetze = array_keys($weiter);

            if ($saetze === []) {
                return [];
            }
        }

        if ($whereField === 0) {
            return $saetze;
        }

        $werte = $this->valuesOfMany($saetze);

        return array_values(array_filter($saetze, static function (int $satz) use ($werte, $whereField, $whereValue): bool {
            foreach ($werte[$satz] ?? [] as $zeile) {
                if ($zeile->relationId === $whereField && $zeile->value->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Node && $zeile->value->reference === $whereValue) {
                    return true;
                }
            }

            return false;
        }));
    }

    /**
     * Mehrere Sätze nach Nummer (D-902).
     *
     * @param  list<int> $recordIds
     * @return array<int, NodeRecord>
     */
    public function recordsByIds(array $recordIds): array
    {
        return $recordIds === [] ? [] : $this->records->byIds($recordIds);
    }

    /**
     * Every record holding this value at this attribute.
     *
     * @return list<NodeRecord>
     */
    public function findByValue(int $relationId, TypedValue $value): array
    {
        $found = [];

        foreach ($this->records->findByRelationValue($relationId, $value) as $id) {
            $record = $this->records->find($id);

            if ($record !== null) {
                $found[] = $record;
            }
        }

        return $found;
    }

    /**
     * The attribute must belong to the record's model — its own or an inherited one.
     *
     * ⚠️ **Checked rather than trusted.** An relation id arriving from a form is input, and a value
     * written against an attribute the model does not have is a value nothing will ever read.
     */
    private function relationOf(NodeRecord $record, int $relationId): \Taxmod\Core\Model\Relation
    {
        return $this->fieldRelationOf($record->nodeId, $relationId);
    }

    /**
     * Dieselbe Suche am Knoten statt am Datensatz — die Kette ist ohnehin die des Knotens.
     */
    private function fieldRelationOf(int $nodeId, int $relationId): \Taxmod\Core\Model\Relation
    {
        $model = $this->nodes->byId($nodeId);
        $owned = $this->relations->fieldRelationsOf($this->framework->inheritanceOwnersOf($model));

        foreach ($owned as $relation) {
            if ($relation->id === $relationId) {
                return $relation;
            }
        }

        throw NotYetStorable::notAFieldOfThisModel($relationId, $model->name);
    }

    /**
     * Ein geerbtes Feld an diesem Knoten verstecken oder wieder zeigen — für ihn und seinen Unterbaum.
     *
     * ⚠️ **[D-1144](../../../docs/NewConcept/90-decision-log.md), sein Wort:** *«die relation müsste überschreibbar sein»*.
     * *Dieselbe Adresse wie {@see self::moveFieldAt()}: der Satz `Knoten × Kante`, darin `hidden`. Die Kante des Besitzers
     * bleibt, wie sie ist; die Werte des Feldes auch.*
     *
     * @return bool Ob etwas geschrieben wurde — `false`, solange Fassung 57 die Einstellung nicht angelegt hat.
     */
    public function hideFieldAt(int $nodeId, int $relationId, bool $hide): bool
    {
        $kante = (new FieldVisibility($this->records, $this->relations, $this->nodes, $this->framework))->hiddenRelation();

        return $kante !== null && $this->fieldSettingAt($nodeId, $relationId, $kante, TypedValue::ofBool($hide));
    }

    /**
     * «Vertraulich» für einen Knoten und seinen Unterbaum an- oder abschalten (D-1578) — dieselbe Adresse wie «hidden»
     * (D-1144): der Satz `Knoten × Kante`, darin die Einstellung `confidential` der Wurzel. Näher schlägt ferner; was an der
     * Kante steht, gilt, wo kein Knoten etwas sagt.
     *
     * ⚠️ **Stefan 21.11.2026 22:14:** *«Firmennamen soll lesbar bleiben»* — *Person und Organisation teilen das Feld «Name»;
     * nur das Verhalten unterscheidet sich (F2, D-1573).*
     *
     * @return bool Ob etwas geschrieben wurde — `false`, solange die Wurzel die Einstellung `confidential` nicht trägt.
     */
    public function confidentialAt(int $nodeId, int $relationId, bool $confidential): bool
    {
        $kante = null;

        foreach ($this->relations->fieldRelationsOf([$this->framework->root()->id]) as $wurzelKante) {
            if ($wurzelKante->isSetting() && $wurzelKante->name === Confidentiality::SETTING) {
                $kante = $wurzelKante;
            }
        }

        return $kante !== null && $this->fieldSettingAt($nodeId, $relationId, $kante, TypedValue::ofBool($confidential));
    }

    /** Eine Einstellung der Wurzel an der Adresse `Knoten × Kante` schreiben, als ein Akt (D-1144, D-1578). */
    private function fieldSettingAt(int $nodeId, int $relationId, Relation $kante, TypedValue $wert): bool
    {
        $this->fieldRelationOf($nodeId, $relationId);

        $traeger = $this->nodes->byId($nodeId);

        $this->changelog?->beginAct();

        try {
            $satz = $this->records->ofRelationAt($nodeId, $relationId);

            if ($satz === null) {
                $neu    = new NodeRecord(0, $nodeId, $traeger->version, $this->clock->now()->format('Y-m-d H:i:s'), RecordType::Settings, $relationId);
                $satzId = $this->records->add($neu);
                $this->melden($satzId, 'record', 'record created', null, $this->satzZustand($neu), 1);
            } else {
                $satzId = $satz->id;
            }

            $vorhanden = $this->valuesOn($satzId, $kante->id, '');
            $version   = $this->records->putValue(
                $vorhanden === []
                    ? RelationRecord::direct($satzId, $kante->id, $wert, '')
                    : new RelationRecord($satzId, $kante->id, '', $wert, $vorhanden[0]->id, $vorhanden[0]->position),
                $nodeId
            );
            $this->melden(
                $satzId,
                'record_value',
                'value set',
                $this->wertZustand($satzId, $kante->id, '', $vorhanden[0]->value ?? null),
                $this->wertZustand($satzId, $kante->id, '', $wert),
                $version
            );
        } finally {
            $this->changelog?->endAct();
        }

        return true;
    }

    /**
     * Eine Feldzeile an diesem Knoten um einen Schritt verschieben — auch eine geerbte.
     *
     * ⚠️ **[D-698](../../../docs/NewConcept/90-decision-log.md), sein Wort:** *«würde sagen kind darf
     * felder neu anordnen».* *Die Anordnung wohnt an derselben Adresse wie jede andere Einstellung der
     * Stelle — der Satz `Knoten × Kante` ([D-667](../../../docs/NewConcept/90-decision-log.md)), darin
     * `position`. Die Kante des Besitzers bleibt, wie sie ist.*
     *
     * ⚠️ **Geschrieben wird die ganze Liste, nicht nur die zwei Getauschten.** *Eine Position ist nur
     * gegen die anderen eine Aussage; stünde sie allein, hinge die Reihenfolge davon ab, welche Zeile
     * ein Vorfahre später noch anordnet. Mit der ganzen Liste sagt der Knoten, was er sieht.*
     *
     * @return bool Ob sich etwas bewegt hat — `false` am Rand der Liste.
     */
    public function moveFieldAt(int $nodeId, array $relations, int $relationId, int $direction): bool
    {
        $ordnung = new FieldOrder($this->records, $this->relations, $this->nodes, $this->framework);
        $kante   = $ordnung->positionRelation();
        $liste   = $kante === null ? null : $ordnung->movedAt($nodeId, $relations, $relationId, $direction);

        if ($kante === null || $liste === null) {
            return false;
        }

        $this->writePositionsAt($nodeId, $liste, $kante);

        return true;
    }

    /**
     * Stefan 2027-01-01 (Revision umsortieren): the whole order of a node's fields in one act — the fields named first, as named,
     * then every other field in the order it stands now. Written like the arrows write it ({@see self::moveFieldAt()}), the
     * owner's `sort_order` stays.
     *
     * @param list<Relation> $relations the node's rows
     * @param list<int>      $order     field ids, each a field of the node
     */
    public function arrangeFieldsAt(int $nodeId, array $relations, array $order): bool
    {
        $ordnung = new FieldOrder($this->records, $this->relations, $this->nodes, $this->framework);
        $kante   = $ordnung->positionRelation();

        if ($kante === null) {
            return false;
        }

        $jetzt = $ordnung->fieldRowsOf($ordnung->orderedAt($nodeId, $relations));
        $nach  = [];

        foreach ($jetzt as $zeile) {
            $nach[$zeile->id] = $zeile;
        }

        $fremd = array_diff($order, array_keys($nach));

        if ($fremd !== [] || count($order) !== count(array_unique($order))) {
            throw new \InvalidArgumentException('reorder_fields: ' . ($fremd !== [] ? 'the node has no field ' . implode(', ', $fremd) : 'a field is named twice') . '.');
        }

        $liste = array_merge(array_map(static fn (int $id): Relation => $nach[$id], $order), array_values(array_diff_key($nach, array_flip($order))));
        $this->writePositionsAt($nodeId, $liste, $kante);

        return true;
    }

    /** @param list<Relation> $liste the rows in their new order, each written with its place (D-698) */
    private function writePositionsAt(int $nodeId, array $liste, Relation $kante): void
    {
        $traeger = $this->nodes->byId($nodeId);

        $this->changelog?->beginAct();

        try {
            foreach ($liste as $stelle => $zeile) {
                $satz = $this->records->ofRelationAt($nodeId, $zeile->id);

                if ($satz === null) {
                    $neu    = new NodeRecord(0, $nodeId, $traeger->version, $this->clock->now()->format('Y-m-d H:i:s'), RecordType::Settings, $zeile->id);
                    $satzId = $this->records->add($neu);
                    $this->melden($satzId, 'record', 'record created', null, $this->satzZustand($neu), 1);
                } else {
                    $satzId = $satz->id;
                }

                // ⚠️ *Wie {@see self::putSettingAtUseSite()}, nicht über {@see self::put()}: der prüft
                // das Ziel der Kante, und `Integer` wohnt unter `Compositions` — eine Einstellung ist
                // aber kein Teil, sie ist eine Zahl im Satz der Stelle.*
                $wert      = TypedValue::ofInt($stelle);
                $vorhanden = $this->valuesOn($satzId, $kante->id, '');
                $version   = $this->records->putValue(
                    $vorhanden === []
                        ? RelationRecord::direct($satzId, $kante->id, $wert, '')
                        : new RelationRecord($satzId, $kante->id, '', $wert, $vorhanden[0]->id, $vorhanden[0]->position)
                );
                $this->melden(
                    $satzId,
                    'record_value',
                    'value set',
                    $this->wertZustand($satzId, $kante->id, '', $vorhanden[0]->value ?? null),
                    $this->wertZustand($satzId, $kante->id, '', $wert),
                    $version
                );
            }
        } finally {
            $this->changelog?->endAct();
        }
    }

    /**
     * D-1909: what the chosen node allows, in words — a node by its name (Earth r84: «only (a reference) is possible here»).
     *
     * @param list<TypedValue> $values
     */
    private function wordsOfAllowed(array $values): string
    {
        $nodes = array_values(array_filter(array_map(
            static fn (TypedValue $one): ?int => $one->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Node ? $one->reference : null,
            $values
        )));
        $named = $nodes === [] ? [] : $this->nodes->byIds($nodes);

        return implode(' / ', array_map(
            static fn (TypedValue $one): string => $one->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Node && isset($named[$one->reference])
                ? '«' . $named[$one->reference]->name . '»'
                : $one->describe(),
            $values
        ));
    }
}
