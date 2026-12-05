<?php declare(strict_types=1);

namespace Taxmod\Core\Service;

use Taxmod\Core\Converter\ConverterRegistry;
use Taxmod\Core\Model\Node;
use Taxmod\Core\Model\NodeClass\AttributeDeclaration;
use Taxmod\Core\Model\NodeClass\AttributeType;
use Taxmod\Core\Model\NodeClass\Contract;
use Taxmod\Core\Model\NodeClass\Contracts;
use Taxmod\Core\Model\NodeClass\UnitValue;
use Taxmod\Core\Model\Relation;
use Taxmod\Core\Model\ResolvedSetting;
use Taxmod\Core\Model\Setting\ListEntry;
use Taxmod\Core\Model\Setting\SettingsValue;
use Taxmod\Core\Model\TypedValue;
use Taxmod\Core\Renderer\RendererRegistry;
use Taxmod\Core\Repository\NodeRepository;
use Taxmod\Core\Repository\SettingsRepository;
use Taxmod\Core\Addon\Addon;
use Taxmod\Core\Addon\AddonRegistry;
use Taxmod\Core\Addon\ChosenAddon;

/**
 * **Die Auflösung: Kante → Knoten → Vertrag** (Anforderung 5.7) — aus `settings_value`, nie aus einer
 * Einstellungskante.
 *
 * ```mermaid
 * flowchart LR
 *   K["Kante · Zeilen mit kante_id"] -->|"nichts?"| N["Knoten · Zeilen ohne kante_id"]
 *   N -->|"nichts?"| V["Vertrag · Vorgabe der Klasse"]
 *   V --> R["array‹name, ResolvedSetting›"]
 * ```
 *
 * ⚠️ **Sein Wort** ([D-712](../../../docs/NewConcept/90-decision-log.md)): *«vererbung von
 * knoten-settings in knoten ist grundsätzlich raus … jeder knoten hat eine klasse, klasse liefert
 * settings.»* Es gibt keine Stufe «Vater» mehr. Und zur Kante: *«ein knoten-datensatz, der zusätzlich
 * zum knoten noch die kante bekommt»* — eine Zeile mit `kante_id` überschreibt die ohne.
 *
 * ⚠️ **Was herauskommt, ist dieselbe Form wie bisher** — `array<string, ResolvedSetting>` nach
 * Attributname —, damit kein Renderer sich ändert: jeder liest weiter `RenderContext::setting()`.
 * *Der gewählte Renderer erscheint als sein Name unter `renderer`, seine eigenen Attribute
 * (`orientation`, `with_label`, …) liegen daneben, wie es {@see ModelValues::forChosenRenderer()}
 * vorher tat. Ein Knotenverweis wird zum Namen des Knotens ([D-105](../../../docs/NewConcept/90-decision-log.md)).*
 *
 * ⚠️ **Eine Liste zeichnet ihr erstes aktives Glied** (`INFERRED`): *der Vertrag erlaubt mehrere
 * Renderer, Konverter, Validatoren (3.6.1); was heute gezeichnet wird, ist einer. Der erste in der
 * Reihenfolge ist der gewählte — bis eine Zusage sagt, was die übrigen tun.*
 *
 * @see docs/einstellungen-anforderungen.md
 */
final class SettingsResolver
{
    /** @var array<int, array<string, ResolvedSetting>> Je Knoten, einmal je Anfrage. */
    private array $held = [];

    /** @var array<int, list<SettingsValue>> Zeilen je Knoten, vorgeladen (CD-7). */
    private array $rows = [];

    /** @var array<int, list<SettingsValue>> Zeilen je Objekt, vorgeladen. */
    private array $objectRows = [];

    /** @var array<int, \Taxmod\Core\Model\Setting\SettingsObject> */
    private array $objects = [];

    /** @var array<string, string> Klassenname → Name in der Registratur. */
    private array $names = [];

    /** @var array<int, Node> die Knoten, die schon durch die Hand gingen — kein `find` je Kante */
    private array $known = [];

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly NodeRepository $nodes,
        private readonly RendererRegistry $renderers,
        private readonly ?ConverterRegistry $converters = null,
        private readonly ?AddonRegistry $addons = null,
        /** ⚠️ *Nur für das Wort eines Feldverweises (D-752) — wer keinen mitgibt, sieht die Nummer.* */
        private readonly ?\Taxmod\Core\Repository\RelationRepository $relations = null,
    ) {
    }

    /**
     * Alles auf einmal laden, was ein Bildschirm braucht — eine Abfrage je Tabelle statt einer je
     * Zeile (`CD-7`).
     *
     * @param list<Node> $nodes
     */
    public function preload(array $nodes): void
    {
        $ids = [];

        foreach ($nodes as $node) {
            $this->known[$node->id] = $node;

            if (! isset($this->rows[$node->id])) {
                $ids[] = $node->id;
            }
        }

        if ($ids === []) {
            return;
        }

        foreach ($this->settings->valuesOfNodes($ids) as $nodeId => $rows) {
            $this->rows[$nodeId] = $rows;
        }

        $zeilen = array_merge(...array_values(array_map(fn (int $id): array => $this->rows[$id] ?? [], $ids)));

        $this->loadObjectsBehind($zeilen);
        $this->kantenVorladen($zeilen);
    }

    /**
     * Die Kanten, auf die geladene Zeilen zeigen, in **einer** Abfrage ([INF-063](../../../docs/neues-konzept-eingang.md)).
     *
     * ⚠️ *Gemessen am 2026-09-20: je Feldverweis eine Abfrage — 28 auf «Kompatibilität», 27 auf «Parts List», Decke 20
     * ([D-814](../../../docs/NewConcept/90-decision-log.md)). Seit [D-888](../../../docs/NewConcept/90-decision-log.md)
     * zeigen mehr Listen auf Felder, und damit wurde aus einer Unart ein roter Wächter.*
     *
     * @param list<\Taxmod\Core\Model\Setting\SettingsValue> $zeilen
     */
    private function kantenVorladen(array $zeilen): void
    {
        $fehlend = [];

        foreach ($zeilen as $zeile) {
            if ($zeile->value->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Relation
                && $zeile->value->reference !== null
                && ! array_key_exists($zeile->value->reference, $this->gemerkteKanten)) {
                $fehlend[$zeile->value->reference] = $zeile->value->reference;
            }
        }

        if ($fehlend === [] || $this->relations === null) {
            return;
        }

        $gelesen = $this->relations->byIds(array_values($fehlend));

        foreach ($fehlend as $id) {
            $this->gemerkteKanten[$id] = $gelesen[$id] ?? null;
        }
    }

    /**
     * Die Einstellungen eines Knotens, aufgelöst: Knoten → Vertrag.
     *
     * @return array<string, ResolvedSetting>
     */
    public function forNode(Node $node): array
    {
        if (isset($this->held[$node->id])) {
            return $this->held[$node->id];
        }

        $this->preload([$node]);

        return $this->held[$node->id] = $this->resolve($node, null);
    }

    /**
     * Die Zielknoten mehrerer Kanten in einem Zug holen und ihre Zeilen laden — ein Formular mit
     * vierzehn Feldern kostet dieselbe Zahl Abfragen wie eines mit sieben (`CD-7`).
     *
     * @param list<Relation> $relations
     */
    public function preloadUseSites(array $relations): void
    {
        $fehlend = [];

        foreach ($relations as $relation) {
            if (! isset($this->known[$relation->toNodeId])) {
                $fehlend[$relation->toNodeId] = $relation->toNodeId;
            }
        }

        $this->preload($fehlend === [] ? [] : $this->nodes->byIds(array_values($fehlend)));
    }

    /**
     * Die Einstellungen an einer Verwendungsstelle: Kante → Zielknoten → Vertrag.
     *
     * @return array<string, ResolvedSetting>
     */
    public function forUseSite(Relation $relation, ?Node $target = null): array
    {
        $target ??= $this->known[$relation->toNodeId] ?? $this->nodes->find($relation->toNodeId);

        if ($target === null) {
            return [];
        }

        $this->preload([$target]);

        return $this->resolve($target, $relation);
    }

    /**
     * Was ein Knoten **selbst** gesetzt hat — nur die Zeilen ohne Kante, ohne Vorgabe.
     *
     * @return array<string, ResolvedSetting>
     */
    public function ownOf(Node $node): array
    {
        $this->preload([$node]);

        $aus = [];

        foreach ($this->rows[$node->id] ?? [] as $row) {
            if ($row->relationId === null && ! $row->holdsAnObject()) {
                $aus[$row->attribut] = new ResolvedSetting($row->attribut, $this->asWord($row->value), $node->id, true);
            }
        }

        return $aus;
    }

    /**
     * Die Glieder einer Listeneinstellung, wie die Maske sie zeigt — **auch die abgeschalteten**, mit
     * Schalter und Stelle. An der Kante liegen die Zeilen des Knotens darunter; eine Zeile mit Kante,
     * die dasselbe Glied nennt, sagt dort, ob es an ist und wo es steht (Z3, Z3a).
     *
     * @return list<ListEntry>
     */
    public function listOf(Node $node, string $attribut, ?Relation $edge = null): array
    {
        $erklaert = Contracts::of($node->klasse)->attribute($attribut);

        if ($erklaert === null || ! $erklaert->list) {
            return [];
        }

        $this->preload([$node]);

        $rows     = $this->rows[$node->id] ?? [];
        $amKnoten = $this->rowsFor($rows, $erklaert, null);
        $anKante  = $edge === null ? [] : $this->rowsFor($rows, $erklaert, $edge->id);
        $ueberlagert = [];

        foreach ($anKante as $row) {
            $ueberlagert[$this->identityOf($row)] = $row;
        }

        $aus = [];

        foreach ($amKnoten as $row) {
            $schluessel = $this->identityOf($row);
            $oben       = $ueberlagert[$schluessel] ?? null;
            unset($ueberlagert[$schluessel]);
            $aus[] = new ListEntry(
                (int) ($oben?->id ?? $row->id),
                $this->wordOf($row),
                $oben?->aktiv ?? $row->aktiv,
                $oben?->position ?? $row->position,
                $edge === null || $oben !== null,
                $row->value->reference
            );
        }

        foreach ($ueberlagert as $row) {
            $aus[] = new ListEntry((int) $row->id, $this->wordOf($row), $row->aktiv, $row->position, true, $row->value->reference);
        }

        usort($aus, static fn (ListEntry $a, ListEntry $b): int => [$a->position, $a->rowId] <=> [$b->position, $b->rowId]);

        return $aus;
    }

    /**
     * The units a data element allows: its own list (with the use site's rows), else the list of the nearest unit-value
     * ancestor that has one.
     *
     * ⚠️ **His word** ([D-1559](../../../docs/NewConcept/90-decision-log.md)): *«a child only narrows its parent»*. Without the walk a
     * child without a list of its own would allow every unit and so widen its parent. It is the one exception to
     * [D-712](../../../docs/NewConcept/90-decision-log.md) (no inheritance between nodes), and it holds only between data elements of the
     * class Einheitenwert. The walk ends at the first ancestor of another class.
     *
     * ```mermaid
     * flowchart LR
     *   K["Kind «Maximalspannung» · keine Liste"] -->|"leer?"| V["Vater «Spannung» · Volt"]
     *   V -->|"leer?"| W["… bis zur ersten Klasse, die kein Einheitenwert ist"]
     * ```
     *
     * @return list<ListEntry>
     */
    public function allowedUnitsOf(Node $element, ?Relation $edge = null): array
    {
        $own = $this->listOf($element, UnitValue::ERLAUBTE_EINHEITEN, $edge);

        if ($own !== [] || $element->klasse !== UnitValue::class) {
            return $own;
        }

        foreach ($this->unitValueAncestors($element) as $ancestor) {
            $theirs = $this->listOf($ancestor, UnitValue::ERLAUBTE_EINHEITEN);

            if ($theirs !== []) {
                return $theirs;
            }
        }

        return [];
    }

    /**
     * The field a relation setting names at a node or, with an edge, at that use site — the edge's row first, then the node's own (D-1643).
     */
    public function relationAt(Node $node, string $attribut, ?Relation $edge = null): ?int
    {
        $declared = Contracts::of($node->klasse)->attribute($attribut);

        if ($declared === null || $declared->list) {
            return null;
        }

        $this->preload([$node]);

        foreach ($edge === null ? [null] : [$edge->id, null] as $edgeId) {
            foreach ($this->rowsFor($this->rows[$node->id] ?? [], $declared, $edgeId) as $row) {
                $field = (int) ($row->value->reference ?? $row->value->rawValue());

                if ($field > 0) {
                    return $field;
                }
            }
        }

        return null;
    }

    /** D-1612: the field that holds since when the stopwatch of this duration runs — only at the field itself, null without one. */
    public function stopwatchSinceOf(Node $element, Relation $edge): ?int
    {
        $declared = $element->klasse === UnitValue::class ? Contracts::of($element->klasse)->attribute(UnitValue::STOPPUHR_SEIT) : null;

        if ($declared === null) {
            return null;
        }

        $this->preload([$element]);

        foreach ($this->rowsFor($this->rows[$element->id] ?? [], $declared, $edge->id) as $row) {
            $field = (int) ($row->value->reference ?? $row->value->rawValue());

            if ($field > 0) {
                return (int) $field;
            }
        }

        return null;
    }

    /**
     * The prefix preselected for a data element: its own (or the use site's), else the nearest unit-value ancestor's — the same
     * walk as {@see self::allowedUnitsOf()}, so a child of «Länge» keeps «milli».
     */
    public function defaultPrefixOf(Node $element, ?Relation $edge = null): ?int
    {
        return $this->presetOf($element, UnitValue::VORGABE_PRAEFIX, $edge);
    }

    /** D-1667: the unit preselected for a data element — the same walk as {@see self::defaultPrefixOf()}. */
    public function defaultUnitOf(Node $element, ?Relation $edge = null): ?int
    {
        return $this->presetOf($element, UnitValue::VORGABE_EINHEIT, $edge);
    }

    /**
     * D-1715: the fewest decimals a number of this data element shows — its own (or the use site's), else the nearest unit-value
     * ancestor's, the walk of {@see self::defaultPrefixOf()}; 0 without one. Clamped to 0…6.
     */
    public function minDecimalsOf(Node $element, ?Relation $edge = null): int
    {
        if ($element->klasse !== UnitValue::class) {
            return 0;
        }

        foreach ([$element, ...$this->unitValueAncestors($element)] as $i => $node) {
            $declared = Contracts::of($node->klasse)->attribute(UnitValue::MIN_NACHKOMMASTELLEN);

            if ($declared === null) {
                return 0;
            }

            $this->preload([$node]);

            foreach ($i === 0 && $edge !== null ? [$edge->id, null] : [null] as $edgeId) {
                foreach ($this->rowsFor($this->rows[$node->id] ?? [], $declared, $edgeId) as $row) {
                    $raw = trim((string) ($row->value->int ?? $row->value->rawValue()));

                    if ($raw !== '' && is_numeric($raw)) {
                        return max(0, min(6, (int) $raw));
                    }
                }
            }
        }

        return 0;
    }

    private function presetOf(Node $element, string $attribut, ?Relation $edge): ?int
    {
        $own = $this->referenceAt($element, $attribut, $edge);

        if ($own !== null || $element->klasse !== UnitValue::class) {
            return $own;
        }

        foreach ($this->unitValueAncestors($element) as $ancestor) {
            $theirs = $this->referenceAt($ancestor, $attribut);

            if ($theirs !== null) {
                return $theirs;
            }
        }

        return null;
    }

    /**
     * The units a child allows of its own that its parent does not — empty when it only narrows (D-1559). The guard reports
     * every other answer.
     *
     * @return list<int>
     */
    public function unitsBeyondParent(Node $element): array
    {
        if ($element->klasse !== UnitValue::class) {
            return [];
        }

        $own    = $this->activeReferences($this->listOf($element, UnitValue::ERLAUBTE_EINHEITEN));
        $parent = $this->unitValueAncestors($element)[0] ?? null;

        if ($own === [] || $parent === null) {
            return [];
        }

        $allowed = $this->activeReferences($this->allowedUnitsOf($parent));

        return $allowed === [] ? [] : array_values(array_diff($own, $allowed));
    }

    /**
     * The unbroken line of unit-value ancestors, nearest first, read in one query (`CD-7`).
     *
     * @return list<Node>
     */
    private function unitValueAncestors(Node $element): array
    {
        $ids     = array_reverse($element->ancestorIds());
        $fehlend = array_values(array_filter($ids, fn (int $id): bool => ! isset($this->known[$id])));

        foreach ($fehlend === [] ? [] : $this->nodes->byIds($fehlend) as $node) {
            $this->known[$node->id] = $node;
        }

        $aus = [];

        foreach ($ids as $id) {
            $node = $this->known[$id] ?? null;

            if ($node === null || $node->klasse !== UnitValue::class) {
                break;
            }

            $aus[] = $node;
        }

        $this->preload($aus);

        return $aus;
    }

    /**
     * @param  list<ListEntry> $entries
     * @return list<int>
     */
    private function activeReferences(array $entries): array
    {
        return array_values(array_map(
            static fn (ListEntry $e): int => (int) $e->reference,
            array_filter($entries, static fn (ListEntry $e): bool => $e->aktiv && $e->reference !== null)
        ));
    }

    /**
     * The node a scalar reference setting names at a node or, with an edge, at that use site — the edge's row first, then the
     * node's own (D-1389). The resolved settings give the word; a preset needs the id, and a name is no address (`CD · Prohibited`).
     */
    public function referenceAt(Node $node, string $attribut, ?Relation $edge = null): ?int
    {
        $erklaert = Contracts::of($node->klasse)->attribute($attribut);

        if ($erklaert === null || $erklaert->list) {
            return null;
        }

        $this->preload([$node]);

        $rows = $this->rows[$node->id] ?? [];

        foreach ($edge === null ? [null] : [$edge->id, null] as $edgeId) {
            foreach ($this->rowsFor($rows, $erklaert, $edgeId) as $row) {
                if ($row->value->reference !== null) {
                    return (int) $row->value->reference;
                }
            }
        }

        return null;
    }

    /** @var array<int, \Taxmod\Core\Model\Relation|null> Kanten, einmal je Auflösung gelesen — auch die, die es nicht gibt. */
    private array $gemerkteKanten = [];

    /**
     * Eine Kante, einmal gelesen ([INF-063](../../../docs/neues-konzept-eingang.md)).
     *
     * ⚠️ *Gemessen am 2026-09-20: auf «Kompatibilität» stand dieselbe Kantenabfrage 28-mal auf der Seite, auf «Parts List» 27-mal —
     * je Feldverweis eine, und dieselben Felder kommen je Zeile wieder. Die Decke des Wächters liegt bei 20 ([D-814](../../../docs/NewConcept/90-decision-log.md)).*
     */
    private function gemerkteKante(int $id): ?\Taxmod\Core\Model\Relation
    {
        return $this->gemerkteKanten[$id] ??= $this->relations?->byId($id);
    }

    /** Das Wort eines Glieds: der Name des Objekts in der Registratur, der Knotenname, sonst der Wert selbst. */
    private function wordOf(SettingsValue $row): string
    {
        if ($row->valueObjectId !== null) {
            $objekt = $this->objects[$row->valueObjectId] ?? null;

            return $objekt === null ? '' : ($this->nameOf($objekt->klasse) ?? Contracts::shortName($objekt->klasse));
        }

        return (string) $this->asWord($row->value)->rawValue();
    }

    /**
     * Die gewählten Objekte eines Knotens je Objektattribut — die Klasse des ersten aktiven Glieds:
     * `renderer` → ein Renderer, `umrechnung` → der Umrechnungssatz. An der Kante gilt deren Wahl.
     *
     * @return array<string, class-string>
     */
    public function chosenObjectClasses(Node $node, ?Relation $edge = null): array
    {
        $this->preload([$node]);

        $rows = $this->rows[$node->id] ?? [];
        $aus  = [];

        foreach (Contracts::of($node->klasse)->attributes as $name => $erklaert) {
            // ⚠️ *Zusatzfunktionen haben ihre eigene Liste mit ihren eigenen Feldern je Glied (D-845) — mehrere derselben Art an einer
            // Stelle; ihre Felder unter dem Knoten auszubreiten hiesse, dass die zweite Vorbelegung die erste überschreibt.*
            if ($erklaert->type !== AttributeType::Object || $erklaert->objectClass === Addon::class) {
                continue;
            }

            $amKnoten  = $this->rowsFor($rows, $erklaert, null);
            $anKante   = $edge === null ? [] : $this->rowsFor($rows, $erklaert, $edge->id);
            $eintraege = $erklaert->list ? $this->listEntries($amKnoten, $anKante) : [$anKante[0] ?? $amKnoten[0] ?? null];
            $erstes    = $eintraege[0] ?? null;
            $objekt    = $erstes?->valueObjectId === null ? null : ($this->objects[$erstes->valueObjectId] ?? null);

            if ($objekt !== null && class_exists($objekt->klasse)) {
                $aus[$name] = $objekt->klasse;
            }
        }

        return $aus;
    }

    /** @return array<string, ResolvedSetting> */
    private function resolve(Node $node, ?Relation $edge): array
    {
        $vertrag = Contracts::of($node->klasse);
        $rows    = $this->rows[$node->id] ?? [];
        $aus     = [];

        foreach ($vertrag->attributes as $name => $erklaert) {
            $amKnoten = $this->rowsFor($rows, $erklaert, null);
            $anKante  = $edge === null ? [] : $this->rowsFor($rows, $erklaert, $edge->id);

            if ($erklaert->type === AttributeType::Object && $erklaert->objectClass === Addon::class) {
                continue;
            }

            if ($erklaert->type === AttributeType::Object) {
                $aus = [...$aus, ...$this->resolveObject($erklaert, $amKnoten, $anKante, $node, $edge)];

                continue;
            }

            if ($erklaert->list) {
                // ⚠️ *Eine Liste einfacher Werte — heute nur `erlaubte_praefixe`. Sie wird als
                // Mehrfachverweis gereicht: der erste Eintrag unter dem Namen, alle unter `name[]`.*
                $eintraege = $this->listEntries($amKnoten, $anKante);

                if ($eintraege !== []) {
                    $aus[$name] = new ResolvedSetting($name, $this->asWord($eintraege[0]->value), $this->ownerOf($eintraege[0], $node, $edge), $eintraege[0]->relationId !== null || $edge === null);
                }

                continue;
            }

            $zeile = $anKante[0] ?? $amKnoten[0] ?? null;

            if ($zeile !== null) {
                $aus[$name] = new ResolvedSetting($name, $this->asWord($zeile->value), $this->ownerOf($zeile, $node, $edge), $edge === null ? $zeile->relationId === null : $zeile->relationId !== null);

                continue;
            }

            if ($erklaert->default !== null) {
                $aus[$name] = new ResolvedSetting($name, $this->asWord($erklaert->default), 0, false);
            }
        }

        // ⚠️ *Was eine gewählte Zusatzfunktion an diesem Knoten bedingt (D-845), steht nur am Knoten selbst — an der Kante gibt es das nicht.*
        if ($edge === null) {
            foreach ($this->requirementsAt($node) as $name => $bedingt) {
                foreach ($rows as $row) {
                    if ($row->klasse === $bedingt->declaredBy && $row->attribut === $name && $row->relationId === null) {
                        $aus[$name] = new ResolvedSetting($name, $row->value, $node->id, true);

                        break;
                    }
                }
            }
        }

        // ⚠️ **Der Renderer ist nie leer** — sein Wort am 2026-09-11: *«renderer muss gesetzt sein darf nicht leer
        // sein».* *Wo niemand gewählt hat, gilt die Vorgabe: der Standard der Registratur für den Typ des Knotens,
        // das Formular für alles andere — als Vorgabe (kein Besitzer, nicht hier gesetzt), wie die Vorgaben des Vertrags.*
        if (! isset($aus['renderer']) && $vertrag->attribute('renderer') !== null) {
            $aus['renderer'] = new ResolvedSetting('renderer', TypedValue::ofText($this->defaultRendererName($node)), 0, false);
        }

        return $aus;
    }

    /** Der Renderer, der ohne Wahl zeichnet: der Typstandard, sonst das Formular. */
    private function defaultRendererName(Node $node): string
    {
        $typ = \Taxmod\Core\Model\Type\SpecialisedTypes::ofClass($node->klasse);

        return $typ === null ? \Taxmod\Core\Renderer\FormRenderer::NAME : $this->renderers->defaultFor($typ)->name();
    }

    /**
     * Ein Objektattribut: `renderer`, `converter`, `validator`, `umrechnung`.
     *
     * *Das erste aktive Glied ist das gewählte; sein Klassenname wird zum Namen in der Registratur
     * (`renderer` = `compact`), seine eigenen Zeilen kommen daneben — an der Kante überschrieben,
     * wo eine Zeile des Objekts die Kante nennt.*
     *
     * @param list<SettingsValue> $amKnoten
     * @param list<SettingsValue> $anKante
     * @return array<string, ResolvedSetting>
     */
    private function resolveObject(AttributeDeclaration $erklaert, array $amKnoten, array $anKante, Node $node, ?Relation $edge): array
    {
        $eintraege = $erklaert->list ? $this->listEntries($amKnoten, $anKante) : [$anKante[0] ?? $amKnoten[0] ?? null];
        $erstes    = $eintraege[0] ?? null;

        if ($erstes === null || $erstes->valueObjectId === null) {
            return [];
        }

        $objekt = $this->objects[$erstes->valueObjectId] ?? null;

        // ⚠️ *Ein Objekt, dessen Klasse mit einem Plugin verschwand, zeichnet nichts Eigenes — der
        // Typstandard gilt. Abgewiesen wird ein fremder Name beim Schreiben (D-360), nicht beim Lesen.*
        if ($objekt === null || ! class_exists($objekt->klasse)) {
            return [];
        }

        $aus  = [];
        $name = $this->nameOf($objekt->klasse) ?? Contracts::shortName($objekt->klasse);

        if ($name !== null) {
            // D-798, D-1594: an edge row naming the inherited object is the node's member in the list, but the edge said it too.
            $gehalten = $erstes->relationId === null && array_filter($anKante, fn (SettingsValue $row): bool => $row->aktiv && $this->identityOf($row) === $this->identityOf($erstes)) !== [];

            $aus[$erklaert->name] = new ResolvedSetting($erklaert->name, TypedValue::ofText($name), $this->ownerOf($erstes, $node, $edge), $edge === null ? $erstes->relationId === null : $erstes->relationId !== null, heldAtEdge: $gehalten);
        }

        // ⚠️ *Die Attribute des Objekts, mit der Vorgabe seiner Klasse — und an der Kante
        // überschrieben, wo eine Zeile des Objekts die Kante nennt (5.4).*
        $innen = Contracts::ofValueClass($objekt->klasse);
        $rows  = $this->objectRows[$objekt->id] ?? [];

        foreach ($innen->attributes as $attribut => $erklaertInnen) {
            if ($erklaertInnen->type === AttributeType::Object) {
                continue;
            }

            $zeile = null;

            foreach ($rows as $row) {
                if ($row->attribut !== $attribut) {
                    continue;
                }

                if ($edge !== null && $row->relationId === $edge->id) {
                    $zeile = $row;

                    break;
                }

                if ($row->relationId === null) {
                    $zeile ??= $row;
                }
            }

            if ($zeile !== null) {
                $aus[$attribut] = new ResolvedSetting($attribut, $this->asWord($zeile->value), $zeile->relationId ?? $node->id, $edge === null ? $zeile->relationId === null : $zeile->relationId !== null);
            } elseif ($erklaertInnen->default !== null) {
                $aus[$attribut] = new ResolvedSetting($attribut, $this->asWord($erklaertInnen->default), 0, false);
            }
        }

        return $aus;
    }

    /**
     * Die Zeilen eines Attributs an einem Träger — am Knoten (`$edgeId` null) oder an dieser Kante.
     *
     * @param  list<SettingsValue> $rows
     * @return list<SettingsValue> in Reihenfolge der Stelle
     */
    private function rowsFor(array $rows, AttributeDeclaration $erklaert, ?int $edgeId): array
    {
        $aus = [];

        foreach ($rows as $row) {
            if ($row->klasse === $erklaert->declaredBy && $row->attribut === $erklaert->name && $row->relationId === $edgeId) {
                $aus[] = $row;
            }
        }

        usort($aus, static fn (SettingsValue $a, SettingsValue $b): int => [$a->position, $a->id] <=> [$b->position, $b->id]);

        return $aus;
    }

    /**
     * Die Liste, wie sie an der Kante gilt: die Glieder des Knotens, ergänzt um die der Kante, in
     * der Reihenfolge der Kante, ohne die dort abgeschalteten (5.5).
     *
     * @param  list<SettingsValue> $amKnoten
     * @param  list<SettingsValue> $anKante
     * @return list<SettingsValue>
     */
    private function listEntries(array $amKnoten, array $anKante): array
    {
        // ⚠️ *Ein am Knoten abgeschaltetes Glied zählt nicht — es sei denn, eine Zeile mit Kante nennt es
        // wieder an (Z3a: der Schalter der Kante gilt über dem des Knotens).*
        $amKnoten = array_values(array_filter($amKnoten, static fn (SettingsValue $row): bool => $row->aktiv));

        if ($anKante === []) {
            return $amKnoten;
        }

        // ⚠️ *Eine Kantenzeile zu einem geerbten Glied nennt dessen Objekt oder Wert und trägt
        // `aktiv` und `position`; eine Kantenzeile ohne Gegenstück am Knoten ist ein eigenes Glied.*
        $vomKnoten = [];

        foreach ($amKnoten as $row) {
            $vomKnoten[$this->identityOf($row)] = $row;
        }

        $aus = [];

        foreach ($anKante as $row) {
            $schluessel = $this->identityOf($row);

            if (isset($vomKnoten[$schluessel])) {
                if ($row->aktiv) {
                    $aus[] = $vomKnoten[$schluessel]->movedTo($row->position);
                }

                unset($vomKnoten[$schluessel]);

                continue;
            }

            if ($row->aktiv) {
                $aus[] = $row;
            }
        }

        $aus = [...array_values($vomKnoten), ...$aus];

        usort($aus, static fn (SettingsValue $a, SettingsValue $b): int => [$a->position, $a->id] <=> [$b->position, $b->id]);

        return $aus;
    }

    private function identityOf(SettingsValue $row): string
    {
        return $row->valueObjectId !== null ? 'o' . $row->valueObjectId : 'v' . $row->value->typeName() . ':' . $row->value->rawValue();
    }

    /** Wem eine Zeile «gehört» — der Kante, wenn sie eine nennt, sonst dem Knoten. */
    private function ownerOf(SettingsValue $row, Node $node, ?Relation $edge): int
    {
        return $row->relationId ?? $node->id;
    }

    /** Ein Knotenverweis wird zum Namen des Knotens — Renderer lesen Worte, keine Nummern (D-105, D-363). */
    private function asWord(TypedValue $value): TypedValue
    {
        if (! $value->isAReference() || $value->reference === null) {
            return $value;
        }

        // ⚠️ *Ein Feldverweis (D-752) heisst wie sein Feld; ohne Kantenspeicher bleibt die Nummer, gekennzeichnet.*
        if ($value->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Relation) {
            $feld = $this->gemerkteKante($value->reference);

            return TypedValue::ofText($feld === null ? "#" . $value->reference : $feld->name);
        }

        // ⚠️ *Gemerkt wie jeder andere Knoten (D-764): seit `label_role = symbol` an `Base units` (D-780) fragte jeder Satz
        // mit einer Einheit den Rollenknoten neu — gemessen, fünf Sätze mehr, zehn Abfragen mehr.*
        $knoten = $this->known[$value->reference] ?? $this->nodes->find($value->reference);

        if ($knoten !== null) {
            $this->known[$knoten->id] = $knoten;
        }

        return $knoten === null ? $value : TypedValue::ofText($knoten->name);
    }

    /** @param list<SettingsValue> $rows */
    private function loadObjectsBehind(array $rows): void
    {
        $ids = [];

        foreach ($rows as $row) {
            if ($row->valueObjectId !== null && ! isset($this->objects[$row->valueObjectId])) {
                $ids[] = $row->valueObjectId;
            }
        }

        if ($ids === []) {
            return;
        }

        $ids = array_values(array_unique($ids));

        foreach ($this->settings->objectsByIds($ids) as $id => $objekt) {
            $this->objects[$id] = $objekt;
        }

        foreach ($this->settings->valuesOfObjects($ids) as $id => $objektZeilen) {
            $this->objectRows[$id] = $objektZeilen;
        }

        // ⚠️ *Ein Objekt darf ein Objekt halten (2c) — die nächste Stufe nachladen, bis nichts mehr kommt.*
        $this->loadObjectsBehind(array_merge(...array_values(array_map(fn (int $id): array => $this->objectRows[$id] ?? [], $ids))));
    }

    /** Der Name einer Wertklasse in ihrer Registratur — `CompactRenderer` → `compact`. */
    private function nameOf(string $class): ?string
    {
        if (array_key_exists($class, $this->names)) {
            return $this->names[$class];
        }

        foreach ($this->renderers->namesForNodes() as $name) {
            if ($this->renderers->classFor($name) === $class) {
                return $this->names[$class] = $name;
            }
        }

        foreach ($this->renderers->namesForSurfaces() as $name) {
            if ($this->renderers->classFor($name) === $class) {
                return $this->names[$class] = $name;
            }
        }

        foreach ($this->converters?->namesForNodes() ?? [] as $name) {
            if ($this->converters?->classFor($name) === $class) {
                return $this->names[$class] = $name;
            }
        }

        foreach ($this->addons?->names() ?? [] as $name) {
            if ($this->addons?->classFor($name) === $class) {
                return $this->names[$class] = $name;
            }
        }

        return $this->names[$class] = null;
    }

    /** Nur für Tests und Wächter: alles Gehaltene vergessen. */
    public function forget(): void
    {
        $this->held = $this->rows = $this->objectRows = $this->objects = $this->known = [];
        $this->addonRows = null;
    }

    /**
     * Die Zusatzfunktionen, die an einer Stelle gelten ([D-845](../../../docs/NewConcept/90-decision-log.md)) — mit ihren eigenen Feldern,
     * in ihrer Reihenfolge, nur die aktiven.
     *
     * ⚠️ **Angenommen, nicht von ihm gesagt:** *hat die Kante eigene Glieder, gelten nur sie; sonst die des Knotens. Anders als bei den
     * Renderern wird nicht Glied für Glied überlagert — ein Vergleichspaar an der Kante ist eine andere Vorbelegung, keine abgeänderte.*
     *
     * @return list<ChosenAddon>
     */
    public function addonsAt(Node $node, ?Relation $edge = null): array
    {
        $erklaert = Contracts::of($node->klasse)->attribute(\Taxmod\Core\Addon\AddonRegistry::ATTRIBUTE);

        if ($erklaert === null) {
            return [];
        }

        $this->preload([$node]);

        $rows    = $this->rows[$node->id] ?? [];
        $anKante = $edge === null ? [] : $this->rowsFor($rows, $erklaert, $edge->id);
        $hier    = $anKante !== [] || $edge === null;
        $glieder = $anKante !== [] ? $anKante : $this->rowsFor($rows, $erklaert, null);
        $aus     = [];

        foreach ($glieder as $row) {
            $objekt = $row->valueObjectId === null ? null : ($this->objects[$row->valueObjectId] ?? null);

            if (! $row->aktiv || $objekt === null || ! class_exists($objekt->klasse)) {
                continue;
            }

            $felder = [];

            foreach ($this->objectRows[$objekt->id] ?? [] as $innen) {
                $felder[$innen->attribut] ??= $innen->value;
            }

            foreach (Contracts::ofValueClass($objekt->klasse)->attributes as $name => $innenErklaert) {
                if (! isset($felder[$name]) && $innenErklaert->default !== null) {
                    $felder[$name] = $innenErklaert->default;
                }
            }

            $aus[] = new ChosenAddon($objekt->klasse, $objekt->id, $felder, $hier);
        }

        return $aus;
    }

    /**
     * The names of the add-ons chosen at each of these edges — so a reader outside the modeller can tell which field is
     * «Variante von» and which carry «Je Variante» (D-1208). The targets and their settings are read once for all edges (CD-7).
     *
     * @param  list<Relation> $relations
     * @return array<int, list<string>> relation id → add-on names; edges without one are left out
     */
    public function addonNamesAt(array $relations): array
    {
        $relations = array_values(array_filter($relations, static fn (Relation $r): bool => ! $r->isSetting()));
        $this->preloadUseSites($relations);
        $aus = [];

        foreach ($relations as $relation) {
            $ziel = $this->known[$relation->toNodeId] ?? null;

            foreach ($ziel === null ? [] : $this->addonsAt($ziel, $relation) as $gewaehlt) {
                $name = $this->addons?->byClass($gewaehlt->klasse)?->name();

                if ($name !== null) {
                    $aus[$relation->id][] = $name;
                }
            }
        }

        return $aus;
    }

    /**
     * The settings of one add-on chosen at each of these edges — the rule of a key value (D-1619 F2). Read like
     * {@see self::addonNamesAt()}, once for all edges (CD-7).
     *
     * @param  list<Relation>              $relations
     * @param  class-string<\Taxmod\Core\Addon\Addon> $klasse
     * @return array<int, array<string, \Taxmod\Core\Model\TypedValue>> relation id → the add-on's settings; edges without it are left out
     */
    public function addonSettingsAt(array $relations, string $klasse): array
    {
        $relations = array_values(array_filter($relations, static fn (Relation $r): bool => ! $r->isSetting()));
        $this->preloadUseSites($relations);
        $aus = [];

        foreach ($relations as $relation) {
            $ziel = $this->known[$relation->toNodeId] ?? null;

            foreach ($ziel === null ? [] : $this->addonsAt($ziel, $relation) as $gewaehlt) {
                if ($gewaehlt->klasse === $klasse) {
                    $aus[$relation->id] = $gewaehlt->settings;
                }
            }
        }

        return $aus;
    }

    /**
     * Die Textschritte jeder dieser Kanten, in ihrer Reihenfolge ([D-1641](../../../docs/NewConcept/90-decision-log.md)) — nur, was an
     * der Kante selbst gewählt ist, wie die Rechenschritte (D-1022). Gelesen wie {@see self::addonSettingsAt()}, einmal für alle Kanten (`CD-7`).
     *
     * @param  list<Relation> $relations
     * @return array<int, list<array{field: ?int, mapping: string, text: string}>> relation id → steps; edges without any are left out
     */
    public function textStepsAt(array $relations): array
    {
        $relations = array_values(array_filter($relations, static fn (Relation $r): bool => ! $r->isSetting() && $r->kind !== \Taxmod\Core\Model\RelationKind::Aggregation));
        $this->preloadUseSites($relations);
        $aus = [];

        foreach ($relations as $relation) {
            $ziel = $this->known[$relation->toNodeId] ?? null;

            foreach ($ziel === null ? [] : $this->addonsAt($ziel, $relation) as $gewaehlt) {
                if ($gewaehlt->klasse !== \Taxmod\Core\Addon\TextStep::class || ! $gewaehlt->setHere) {
                    continue;
                }

                $feld = ($gewaehlt->settings['field'] ?? null)?->reference;
                $aus[$relation->id][] = [
                    'field'   => $feld === null ? null : (int) $feld,
                    'mapping' => (string) (($gewaehlt->settings['mapping'] ?? null)?->text ?? ''),
                    'text'    => (string) (($gewaehlt->settings['text'] ?? null)?->text ?? ''),
                ];
            }
        }

        return $aus;
    }

    /** @var list<\Taxmod\Core\Model\Setting\SettingsValue>|null Jede gewählte Zusatzfunktion im Modell, einmal je Lauf gelesen (`CD-7`). */
    private ?array $addonRows = null;

    /**
     * Die Kanten, über die irgendein Rechenschritt im Modell liest (`via`, [D-1393](../../../docs/NewConcept/90-decision-log.md)) —
     * aus derselben einmal gelesenen Liste aller gewählten Zusatzfunktionen wie {@see self::requirementsAt()}.
     *
     * ⚠️ *Für [D-1627](../../../docs/NewConcept/90-decision-log.md): ein Speichern fragt erst nach Verweisern, wenn ein Satz am Ziel
     * einer dieser Kanten liegt — sonst kostet jedes Speichern eine Abfrage mehr (save-record-reads-check, Prüftor 01.12.).*
     *
     * @return list<\Taxmod\Core\Model\Relation>
     */
    public function calculationViaRelations(): array
    {
        return $this->calculationStepRelations('via');
    }

    /**
     * D-1629: the edges a backward step sums over (`from`) — the records pointing through them are summed at the record they point at.
     * A save of such a record then reckons its target again.
     *
     * @return list<\Taxmod\Core\Model\Relation>
     */
    public function calculationFromRelations(): array
    {
        return $this->calculationStepRelations('from');
    }

    /** @return list<\Taxmod\Core\Model\Relation> the edges named by this attribute of any chosen calculation step */
    private function calculationStepRelations(string $attribut): array
    {
        if ($this->addons === null || $this->relations === null) {
            return [];
        }

        if ($this->addonRows === null) {
            $this->addonRows = $this->settings->valuesNamed(\Taxmod\Core\Addon\AddonRegistry::ATTRIBUTE);
            $this->loadObjectsBehind($this->addonRows);
        }

        $aus = [];

        foreach ($this->addonRows as $row) {
            $objekt = $row->valueObjectId === null ? null : ($this->objects[$row->valueObjectId] ?? null);

            if (! $row->aktiv || $objekt === null || $objekt->klasse !== \Taxmod\Core\Addon\CalculationStep::class) {
                continue;
            }

            foreach ($this->objectRows[$objekt->id] ?? [] as $innen) {
                $kante = $innen->attribut === $attribut && $innen->value->reference !== null ? $this->gemerkteKante($innen->value->reference) : null;

                if ($kante !== null) {
                    $aus[$kante->id] = $kante;
                }
            }
        }

        return array_values($aus);
    }

    /**
     * Was gewählte Zusatzfunktionen an **diesem** Knoten bedingen ([D-845](../../../docs/NewConcept/90-decision-log.md)). Ein Feld erscheint
     * nur, wo das Feld `atValuesOf` einer gewählten Funktion hinzeigen kann: an dessen Ziel und darunter.
     *
     * @return array<string, AttributeDeclaration>
     */
    public function requirementsAt(Node $node): array
    {
        if ($this->addons === null || $this->relations === null) {
            return [];
        }

        if ($this->addonRows === null) {
            $this->addonRows = $this->settings->valuesNamed(\Taxmod\Core\Addon\AddonRegistry::ATTRIBUTE);
            $this->loadObjectsBehind($this->addonRows);
        }

        $oben = array_flip([...$node->ancestorIds(), $node->id]);
        $aus  = [];

        foreach ($this->addonRows as $row) {
            $objekt = $row->valueObjectId === null ? null : ($this->objects[$row->valueObjectId] ?? null);
            $addon  = $objekt === null ? null : $this->addons->byClass($objekt->klasse);

            if (! $row->aktiv || $addon === null) {
                continue;
            }

            foreach ($addon->requirements() as $bedingt) {
                if (isset($aus[$bedingt->attribut])) {
                    continue;
                }

                foreach ($this->objectRows[$objekt->id] ?? [] as $innen) {
                    if ($innen->attribut !== $bedingt->atValuesOf || $innen->value->reference === null) {
                        continue;
                    }

                    $feld = $this->gemerkteKante($innen->value->reference);

                    if ($feld !== null && isset($oben[$feld->toNodeId])) {
                        $aus[$bedingt->attribut] = new AttributeDeclaration($objekt->klasse, $bedingt->attribut, AttributeType::Enum, enumClass: $bedingt->enumClass);
                    }
                }
            }
        }

        return $aus;
    }

    /**
     * Der Wert eines bedingten Feldes an einem Knoten oder, ohne eigenen, am nächsten Vorfahren, der einen trägt — «SMD» sagt «filter»,
     * und das gilt für «0603» darunter mit.
     */
    public function requirementValue(Node $node, string $addonClass, string $attribut): ?string
    {
        $kette   = array_reverse([...$node->ancestorIds(), $node->id]);
        $fehlend = array_values(array_filter($kette, fn (int $id): bool => ! isset($this->known[$id])));

        if ($fehlend !== []) {
            foreach ($this->nodes->byIds($fehlend) as $geholt) {
                $this->known[$geholt->id] = $geholt;
            }
        }

        $this->preload(array_values(array_filter(array_map(fn (int $id): ?Node => $this->known[$id] ?? null, $kette))));

        foreach ($kette as $id) {
            foreach ($this->rows[$id] ?? [] as $row) {
                if ($row->klasse === $addonClass && $row->attribut === $attribut && $row->relationId === null && $row->value->text !== null) {
                    return $row->value->text;
                }
            }
        }

        return null;
    }

    /** Der Vertrag eines Knotens — die Maske zeichnet daraus, was es zu zeichnen gibt. */
    public function contractOf(Node $node): Contract
    {
        return Contracts::of($node->klasse);
    }
}
