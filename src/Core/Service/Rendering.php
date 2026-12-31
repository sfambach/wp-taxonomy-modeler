<?php declare(strict_types=1);

namespace Taxmod\Core\Service;
use Taxmod\Core\Description\AddChosen;
use Taxmod\Core\Description\ChoicePurpose;
use Taxmod\Core\Description\Choosing;
use Taxmod\Core\Renderer\DecimalText;
use Taxmod\Core\Renderer\SummaryRenderer;

use Taxmod\Core\Converter\Converter;
use Taxmod\Core\Converter\ConverterRegistry;
use Taxmod\Core\Model\Branch;
use Taxmod\Core\Model\Identity;
use Taxmod\Core\Renderer\Renderable;
use Taxmod\Core\Model\EdgeColumn;
use Taxmod\Core\Model\LivePresets;
use Taxmod\Core\Model\Multiplicity;
use Taxmod\Core\Model\Node;
use Taxmod\Core\Model\NodeRecord;
use Taxmod\Core\Model\RecordInTree;
use Taxmod\Core\Model\RecordType;
use Taxmod\Core\Model\ReferenceSpace;
use Taxmod\Core\Model\RelationKind;
use Taxmod\Core\Model\Relation;
use Taxmod\Core\Model\ResolvedSetting;
use Taxmod\Core\Model\SeededRole;
use Taxmod\Core\Model\SettingShape;
use Taxmod\Core\Model\SimpleType;
use Taxmod\Core\Model\TypedValue;
use Taxmod\Core\Renderer\FieldRowRenderer;
use Taxmod\Core\Renderer\Choice;
use Taxmod\Core\Renderer\CheckboxRenderer;
use Taxmod\Core\Renderer\ChoiceRenderer;
use Taxmod\Core\Renderer\ToggleRenderer;
use Taxmod\Core\Renderer\HeadRenderer;
use Taxmod\Core\Renderer\ChooserCellRenderer;
use Taxmod\Core\Renderer\ChooserRenderer;
use Taxmod\Core\Renderer\ReferenceRenderer;
use Taxmod\Core\Renderer\Control;
use Taxmod\Core\Renderer\DrawnRow;
use Taxmod\Core\Renderer\FormRenderer;
use Taxmod\Core\Renderer\LabelSlot;
use Taxmod\Core\Renderer\LabelsRenderer;
use Taxmod\Core\Renderer\PageRenderer;
use Taxmod\Core\Renderer\RecordRenderer;
use Taxmod\Core\Renderer\Section;
use Taxmod\Core\Renderer\SettingsRenderer;
use Taxmod\Core\Renderer\TreeRenderer;
use Taxmod\Core\Renderer\Submission;
use Taxmod\Core\Renderer\Level;
use Taxmod\Core\Renderer\Purpose;
use Taxmod\Core\Renderer\RenderContext;
use Taxmod\Core\Renderer\RenderedField;
use Taxmod\Core\Renderer\RenderedSetting;
use Taxmod\Core\Renderer\RenderResult;
use Taxmod\Core\Renderer\Surroundings;
use Taxmod\Core\Renderer\TableRenderer;
use Taxmod\Core\Renderer\TreeNodeRenderer;
use Taxmod\Core\Renderer\Renderer;
use Taxmod\Core\Renderer\RendererRegistry;
use Taxmod\Core\Repository\FrameworkNodes;
use Taxmod\Core\Repository\NodeRepository;
use Taxmod\Core\Repository\RelationRepository;
use Taxmod\Core\Repository\TypeNodes;
use Taxmod\Core\Model\Type\SpecialisedTypes;
use Taxmod\Core\Port\Presets;
use Taxmod\Core\Port\Users;

/**
 * The descent, for the attributes of one node.
 *
 * ```mermaid
 * flowchart LR
 *   E["attribute relation"] --> T["its target"] --> Y["the simple type<br/>own name, else an ancestor's"]
 *   Y --> R["the renderer<br/>the chain, else the type default"]
 *   R --> M["markup"]
 * ```
 *
 * ⚠️ **Everything is loaded before the first renderer is called** (D-159). Targets in one query,
 * their ancestors in a second, every chain in a third — because the alternative is a query per
 * field, which is the loop `CD-7` forbids outright.
 *
 * ⚠️ **The policy living here is what to do with a purpose nobody can answer for, and it is not
 * the same answer twice.** A **value** must never silently disappear, so display and edit fall
 * back and the fallback marks itself (R14b). A **filter** that cannot be executed must never
 * appear, so search yields nothing — which is D-217's *not searchable*, reached through a missing
 * capability rather than a special case.
 *
 * @see docs/NewConcept/30-renderer.md
 */
final class Rendering implements Presets, \Taxmod\Core\Port\FieldAddons
{
    public function __construct(
        private readonly NodeRepository $nodes,
        private readonly FrameworkNodes $framework,
        private readonly RendererRegistry $renderers,
        /**
         * ⚠️ **Required, and that is the decision rather than an oversight** ([D-510](../../../docs/NewConcept/90-decision-log.md)).
         * *An optional binding with a name fallback behind it would mean a wiring nobody did looks
         * exactly like a wiring that worked — which is how the whole fault being fixed here survived
         * three days. The Notnagel lives in **one** place, in the implementation, where it can write
         * the id down.*
         */
        private readonly TypeNodes $typeNodes,
        private readonly ?Labels $labels = null,
        /**
         * ⚠️ **Optional, so every existing caller keeps working with no converter in effect** — which
         * is a complete state and not a gap ([R33b](../../../docs/NewConcept/30-renderer.md#r33b--several-are-eligible-exactly-one-is-in-effect)):
         * *no converter means the value is shown as it is stored.* Same shape as `$labels`, for the
         * same reason.
         */
        private readonly ?ConverterRegistry $converters = null,
        /**
         * Die Angaben, die schon an ihrer neuen Stelle liegen — im Modell, als Datensätze.
         *
         * ⚠️ **Die Brücke für [D-529](../../../docs/NewConcept/90-decision-log.md), und sie ist
         * absichtlich optional:** *solange eine Angabe noch in der Settings-Tabelle steht, antwortet
         * diese Quelle «nichts» und der alte Weg trägt weiter. **Erst wenn eine Angabe umgezogen ist,
         * gewinnt die neue Stelle** — sonst hätte der Umzug keine Wirkung.*
         */

        /**
         * ⚠️ **Damit der Abstieg durch die Knoten gehen kann.** *Der Eigentümer hat es diagnostiziert:
         * «heisst wohl Renderkette ist unterbrochen» — und: «Form-Render sollte ja die Knoten
         * durchgehen». **Durchgehen ja, nachladen nein:** ein Renderer darf nichts holen
         * ([D-159](../../../docs/NewConcept/90-decision-log.md)), und {@see FormRenderer} legt nur aus,
         * was ihm gegeben wurde ([D-366](../../../docs/NewConcept/90-decision-log.md)). Also gehört der
         * Gang hierher — und hier fehlten die Kanten.*
         *
         * ⚠️ *Gemessen an `Kontakt`: das Feld `Address` bekam Typ «keiner» und `plain`, während `Adresse`
         * fünf eigene Felder trägt — strasse, hausnummer, plz, ort, land. **Vier von fünf waren nie zu
         * sehen.***
         *
         * ⚠️ *Nachträglich und mit `null` als Vorgabe, damit die bestehenden Aufrufstellen unverändert
         * bleiben — dieselbe Form, in der `$model` dazukam.*
         */
        private readonly ?RelationRepository $relations = null,
        /**
         * Die Auflösung Kante → Knoten → Vertrag aus `settings_value` — Schritt 4 des Bauplans
         * ([D-712](90-decision-log.md)).
         *
         * ⚠️ *Ist er da, liest der Zeichner **nur** noch ihn: {@see withModelValues()},
         * {@see withRendererValues()} und {@see zutreffendeKanten()} fragen keine Einstellungskante
         * mehr. Ist er nicht da, gilt der alte Weg über {@see ModelValues} — die Übergangszeit,
         * die der Bauplan bewusst nennt, bis Schritt 7 die Kanten fallen lässt.*
         */
        private readonly ?SettingsResolver $resolver = null,

        /**
         * Der Rand, soweit er über **Benutzer** Auskunft gibt — der Name und der Angemeldete.
         *
         * ⚠️ **Gereicht, nie geholt** (`CD-1`, [D-649](../../../docs/NewConcept/90-decision-log.md)):
         * *«wer ist gerade angemeldet» ist eine Frage an WordPress. Der Kern **nimmt eine Vorbelegung
         * entgegen, er beschafft sie nicht.** Dieselbe Bauart wie `$labels`: ohne die Naht antwortet
         * der Zeichenlauf «kein Name» und die Id zeigt sich als ungelöst — nicht als Zahl.*
         */
        private readonly ?Users $users = null,
        /** ⚠️ *Für die Zusammenfassung verwiesener Sätze (D-753) — die Sätze eines Blocks in einer Abfrage.* */
        private readonly ?\Taxmod\Core\Repository\RecordRepository $records = null,
        /** ⚠️ *Die Zusatzfunktionen (D-845): Vorbelegung, «Mehrere hinzufügen», Prüfen beim Speichern — ohne Registratur greift keine ein.* */
        private readonly ?\Taxmod\Core\Addon\AddonRegistry $addons = null,
        /** ⚠️ *Die Mediathek des Randes (D-865): eine Datei wird mit ihrer Id gespeichert, Adresse und Vorschaubild reicht der Rand.* */
        private readonly ?\Taxmod\Core\Port\MediaLibrary $media = null,
        /** ⚠️ *Für den abgeleiteten Euro-Betrag neben einem Betrag in fremder Währung (D-064, D-966); ohne ihn steht nur der Betrag.* */
        private readonly ?ReferenceCurrency $referenceCurrency = null,
        /**
         * ⚠️ *Das Dezimalzeichen in gerechneten Namen ([D-1175](../../../docs/NewConcept/90-decision-log.md)): «0,91″» statt
         * «0.91 ″». Welches Zeichen gilt, sagt der Rand nach der Sprache der Website; der Kern entscheidet keine Sprache (`CD-1`).
         * Ohne Angabe bleibt der Punkt, wie gespeichert.*
         */
        private readonly string $decimalSeparator = '.',
    ) {
    }

    /**
     * Was in einem Feld stehen soll, bevor jemand etwas eingetragen hat — {@see Presets}.
     *
     * ⚠️ **Hier, weil hier schon aufgelöst wird, was die Frage braucht:** *welcher Typ hinter der
     * Kante steht und was `read_only` an dieser Verwendungsstelle sagt. **Der Schreibweg fragt und
     * rechnet nicht selbst** — eine zweite Auflösung wäre die Doppelung, die auseinanderläuft.*
     *
     * ⚠️ **Und die Entscheidung selbst fällt hier nicht.** *Es gibt keine Abfrage «wenn der Typ
     * `user_ref` ist» ([D-650](../../../docs/NewConcept/90-decision-log.md): «die Regel wohnt in
     * `UserRefType`»); gefragt wird **die Typklasse**, und alle übrigen antworten `null`.*
     *
     * @param  list<Relation>         $relations
     * @return array<int, TypedValue>
     */
    public function presetsFor(array $relations): array
    {
        if ($relations === [] || $this->users === null) {
            return [];
        }

        $signedIn = $this->users->signedIn();
        $types    = $this->typesOf($relations);
        $resolved = $this->settingsForUseSites($relations);
        $presets  = [];

        foreach ($relations as $relation) {
            $type = $types[$relation->id] ?? null;

            if ($type === null) {
                continue;
            }

            // ⚠️ *Der Schlüssel und seine eigene Vorgabe, nie ein `?? false` daneben — dieselbe Zeile
            // wie in {@see \Taxmod\Core\Renderer\RenderContext::mayEdit()}
            // ([D-401](../../../docs/NewConcept/90-decision-log.md)).*
            $readOnly = ($resolved[$relation->id][EdgeColumn::READ_ONLY] ?? null)?->value->asBool() ?? false;

            $preset = SpecialisedTypes::for($type)->presetFor($readOnly, $signedIn);

            if ($preset !== null) {
                $presets[$relation->id] = $preset;
            }
        }

        return $presets;
    }

    /**
     * Die Namen der Benutzer, auf die diese Werte zeigen — in **einem** Zug, wie bei den Verweisen.
     *
     * ⚠️ **Der Kern deutet die Id nicht** ([D-171](../../../docs/NewConcept/90-decision-log.md)): *er
     * beschreibt «Benutzerverweis, Wert 17» und der Rand macht den Namen daraus
     * ([D-649](../../../docs/NewConcept/90-decision-log.md)). **Er ist der Einzige, der WordPress
     * fragen darf** (`CD-1`).*
     *
     * ⚠️ *Eine Abfrage für alle Zeilen und nicht eine je Zeile — `CD-7`, genau wie
     * {@see self::namesOfReferences()}.*
     *
     * @param  list<Relation>            $relations
     * @param  array<int, TypedValue>    $values
     * @param  array<int, SimpleType|null> $types
     * @return array<int, string>        Nach Kanten-Id.
     */
    private function namesOfUsers(array $relations, array $values, array $types): array
    {
        if ($this->users === null) {
            return [];
        }

        $wanted = [];

        foreach ($relations as $relation) {
            if (($types[$relation->id] ?? null) !== SimpleType::UserRef) {
                continue;
            }

            $value = $values[$relation->id] ?? null;

            if ($value === null || $value->isNothing()) {
                continue;
            }

            $wanted[$value->describe()][] = $relation->id;
        }

        if ($wanted === []) {
            return [];
        }

        $names = [];

        // ⚠️ **`array_map('strval', …)`, und das ist keine Formsache — es war ein Fehler.** *PHP macht
        // aus dem Schlüssel `'17'` beim Ablegen wortlos die **Zahl** 17. Der Rand bekam also Zahlen,
        // wo die Naht Zeichenketten verspricht ([D-171](../../../docs/NewConcept/90-decision-log.md)),
        // und `ctype_digit(17)` ist `false` — **jeder Name fiel heraus und jeder Benutzer zeichnete
        // sich als ungelöst.** Am Rand gemessen, nachdem der Kerntest grün war: seine Doppelgängerin
        // verglich Schlüssel mit Schlüsseln und sah denselben Wandel auf beiden Seiten.*
        foreach ($this->users->namesFor(array_map('strval', array_keys($wanted))) as $id => $name) {
            foreach ($wanted[$id] ?? [] as $relationId) {
                $names[$relationId] = $name;
            }
        }

        return $names;
    }

    /**
     * What was typed into a form, as values to store — the converter's other direction.
     *
     * ⚠️ **The mirror of {@see self::fieldsFor()}, and it has to be, or the round trip is broken.**
     * *A field that draws `XII` and saves `XII` as text is a field that lost its value. [R36](../../../docs/NewConcept/30-renderer.md)
     * puts the reason plainly: the converter runs **on the way in as well**, and that is what makes
     * `> XII` in a search box possible at all.*
     *
     * ⚠️ **One resolution for the whole form, not one per field** (`CD-7`). *Same construction as the
     * drawing side: settings and types for every relation at once, then a loop with no query in it.*
     *
     * ⚠️ **Only an invertible converter is asked** ([D-076](../../../docs/NewConcept/90-decision-log.md)).
     * *A lossy one is display only, so what a person typed into it is read by the type — which is the
     * honest reading: the characters on screen were never the whole value.*
     *
     * @param  list<Relation>        $relations      The attributes the form drew.
     * @param  array<int, string>    $characters What was typed, by relation id. Empty strings belong to
     *                                           the caller: an empty field means *unanswered* and the
     *                                           row goes, which is not this method's decision.
     * @return array<int, TypedValue>            By relation id, for every relation that had a type.
     */
    public function valuesFrom(array $relations, array $characters): array
    {
        if ($relations === []) {
            return [];
        }

        $types    = $this->typesOf($relations);
        $resolved = $this->settingsForUseSites($relations);
        $values   = [];

        foreach ($relations as $relation) {
            $typed = $characters[$relation->id] ?? null;
            $type  = $types[$relation->id] ?? null;

            if ($typed === null || $type === null) {
                continue;
            }

            $converter = $this->readingConverter($resolved[$relation->id] ?? [], $type);

            // ⚠️ *`NotAValueOfThatType` travels on either way — from the converter or from the type.
            // Both refuse rather than coerce, and the boundary turns it into a `WP_Error` (`CD-10`).*
            $values[$relation->id] = $converter === null
                ? $type->valueFrom($typed)
                : $converter->written($typed, $type);
        }

        return $values;
    }

    /**
     * Was jemand an einem **Knoten** geschrieben hat, als Wert zum Speichern.
     *
     * ⚠️ **Dieselbe Naht wie {@see self::valuesFrom()}, nur ohne Kante** — *der Gegenstück-Weg zu
     * {@see self::valueOfType()}, das den Knoten als Wert **zeichnet**. Zeichnen und Zurücklesen
     * gehören zusammen ([R36](../../../docs/NewConcept/30-renderer.md)): **ein Feld, das `XII`
     * zeichnet und `XII` als Text speichert, hat seinen Wert verloren.***
     *
     * ⚠️ *Die Einstellungen kommen aus {@see self::withRendererValues()} und nicht aus der Kette
     * des Knotens allein — sonst fände `converter` nicht statt, wo er am Satz des gewählten
     * Renderers steht. Dieselbe Quelle, aus der die Vorschau zeichnet; **zwei Quellen wären zwei
     * Antworten auf «welcher Wandler gilt hier».***
     *
     * ⚠️ *`null`, wo der Knoten kein einfacher Typ ist — dann hat der Aufrufer nichts zu speichern
     * und soll es sagen, statt einen Text abzulegen.*
     */
    public function valueOfNodeFrom(Node $node, string $characters): ?TypedValue
    {
        $type = $this->typeOf($node, $this->gemerkteKnoten($node->ancestorIds()));

        if ($type === null) {
            return null;
        }

        $converter = $this->readingConverter($this->withRendererValues($node), $type);

        return $converter === null
            ? $type->valueFrom($characters)
            : $converter->written($characters, $type);
    }

    /**
     * The converter that may read this field back, or `null` where none may.
     *
     * @param array<string, ResolvedSetting> $settings
     */
    private function readingConverter(array $settings, ?SimpleType $type): ?Converter
    {
        if ($this->converters === null || $type === null) {
            return null;
        }

        $name = ($settings['converter'] ?? null)?->value->text;

        if ($name === null || $name === '' || ! $this->converters->knows($name)) {
            return null;
        }

        $converter = $this->converters->byName($name);

        // ⚠️ *Three conditions and all three are load-bearing: registered, eligible for this type, and
        // **invertible**. Dropping the last one would let a rounding converter parse `8.50` back and
        // store the rounded number over the one that was there.*
        if (! $converter->isInvertible() || ! in_array($type, $converter->handles(), true)) {
            return null;
        }

        return $converter;
    }

    /**
     * The characters the converter in effect produces, or `null` where none is.
     *
     * ⚠️ **Resolved here and never in a renderer** ([D-159](../../../docs/NewConcept/90-decision-log.md),
     * [D-445](../../../docs/NewConcept/90-decision-log.md)): the descent knows the chain, the registry
     * and the type, so it runs the mapping and hands the result over.
     *
     * ⚠️ **A converter nobody registered is left as it is rather than refused.** *`byName()` throws, and
     * `NotAPossibleTarget` here would take down a whole form because one attribute names a converter a
     * data pack removed. **The value is still true** — it just is not mapped — so the honest failure is
     * to show it stored, the same way [R14b](../../../docs/NewConcept/30-renderer.md)'s fallback shows
     * rather than hides. Refusing belongs at the **write**, where the name is chosen
     * ([D-360](../../../docs/NewConcept/90-decision-log.md)), and that is `SettingDoesNotApply`'s job.*
     *
     * ⚠️ *A mapping that cannot read the value it was handed is the same case: `range_min` on a text,
     * `roman` on `4000`. It says so in its own output ({@see \Taxmod\Core\Converter\RomanNumeralConverter::shown()}),
     * which is where a reader can see it.*
     *
     * @param array<string, ResolvedSetting> $settings
     */
    /** @var array{add?: string, remove?: string} Die Worte der Knöpfe an mehrfachen Teilen — vom Rand (`AR-2`). Leer: keine Knöpfe. */
    private array $partActs = [];

    /** @var (\Closure(int, int, string): string)|null Die Adresse eines Sprungs: Zielknoten, Filterfeld, Wert — vom Rand, weil der Kern keine Adresse kennt (D-769). */
    private ?\Closure $jumpUrl = null;

    /** Das Wort des Sprung-Links für den Screenreader — vom Rand (`AR-2`). */
    private string $jumpWord = '';

    /**
     * Die Knoten, die dieser Zeichner schon gelesen hat — Id ⇒ Knoten, `null` für «gibt es nicht».
     *
     * ⚠️ **Gemessen am 2026-09-13, und der Grund für diese drei Methoden** ([D-764](../../../docs/NewConcept/90-decision-log.md)):
     * *`CPUs` mit fünf Sätzen auf der Seite — **1 208** Einzelabfragen nach je einem Knoten, 1,17 s von 1,5 s SQL. Jeder
     * Satz und jeder seiner Teile fragte **dieselben** Knoten neu (`Einheitenwert`, `Text`, `Hertz`, `Bit`); die Werte
     * selbst kosteten 115 Abfragen.* **Also merkt sich der Zeichner, was er gelesen hat** — *so wie er sich schon Ketten
     * und Sätze merkt. Er schreibt nicht, und wer nach einem Schreiben neu zeichnen will, nimmt einen frischen Zeichner
     * (das tun Rand und Wächter ohnehin: ein Aufruf, ein Zeichner).*
     *
     * @var array<int, Node|null>
     */
    private array $gelesen = [];

    /** @var array<int, bool> field → whether it shapes its offer, asked once ({@see self::formsOffer()}) */
    private array $formtAngebot = [];

    /** @var array<int, list<Node>> Unterbäume, nach der Id ihrer Wurzel. */
    private array $gelesenUnter = [];

    /** @var array<string, string|null> Die Beschriftung einer Wahl im Wähler, nach Rolle, Locale und Id ([D-780](../../../docs/NewConcept/90-decision-log.md)). */
    private array $gelesenWahlNamen = [];

    /** @var array<int, SeededRole> Die Rolle, die ein Ziel selbst sagt, nach seiner Id. */
    private array $gelesenZielRollen = [];

    /**
     * Die gewählte Einheit als ihr Zeichen — gemerkt, denn jeder Satz auf der Seite fragt dieselben Einheiten (D-764).
     *
     * @param array<string, ResolvedSetting> $settings
     */
    private function gemerkterWahlName(int $id, array $settings, Node $ziel, string $locale): ?string
    {
        $rolle = isset($settings[self::LABEL_ROLE])
            ? $this->roleOf($settings)
            : ($this->gelesenZielRollen[$ziel->id] ??= $this->roleOf([], $ziel));
        $key   = $rolle->value . '|' . $locale . '|' . $id;

        if (! array_key_exists($key, $this->gelesenWahlNamen)) {
            $knoten                       = $this->gemerkterKnoten($id);
            $this->gelesenWahlNamen[$key] = $knoten === null ? null
                : (($this->labels?->forNodes([$knoten], $rolle, $locale) ?? [])[$id] ?? $knoten->name);
        }

        return $this->gelesenWahlNamen[$key];
    }

    /** What a copy shares with its original: the model as read, which a setting of the copy does not change. */
    private const GETEILTE_LESUNGEN = ['gelesen', 'gelesenUnter', 'gelesenKinder', 'gelesenWahlNamen', 'gelesenZielRollen'];

    /**
     * A copy for a `with…()` that reads the model into the same memory as its original.
     *
     * ⚠️ *Gemessen am 2026-12-02 (D-1656): ein Modul zeichnet je Formular eine Kopie (`fieldControls`), und jede las Knoten, Kinder
     * und Namen neu — ein Einheitenwert-Feld kostete die Bestandsseite 54 Abfragen mehr als die Zahl davor.*
     */
    private function kopie(): static
    {
        $kopie = clone $this;

        foreach (self::GETEILTE_LESUNGEN as $lesung) {
            $kopie->{$lesung} = &$this->{$lesung};
        }

        return $kopie;
    }

    private function gemerkterKnoten(int $id): ?Node
    {
        if (! array_key_exists($id, $this->gelesen)) {
            $speicher          = $this->nodes;
            $this->gelesen[$id] = $speicher->find($id);
        }

        return $this->gelesen[$id];
    }

    /**
     * Wie `byIds()`, aber nur die noch nicht gelesenen gehen an die Datenbank — in **einer** Abfrage.
     *
     * @param  list<int>|array<int> $ids
     * @return array<int, Node>
     */
    private function gemerkteKnoten(array $ids): array
    {
        $ids    = array_values(array_unique(array_map(intval(...), array_filter($ids))));
        $fehlen = array_values(array_filter($ids, fn (int $id): bool => ! array_key_exists($id, $this->gelesen)));

        if ($fehlen !== []) {
            $speicher = $this->nodes;
            $geholt   = $speicher->byIds($fehlen);

            foreach ($fehlen as $id) {
                $this->gelesen[$id] = $geholt[$id] ?? null;
            }
        }

        $aus = [];

        foreach ($ids as $id) {
            if ($this->gelesen[$id] !== null) {
                $aus[$id] = $this->gelesen[$id];
            }
        }

        return $aus;
    }

    /** @return list<Node> */
    private function gemerkterUnterbaum(Node $wurzel): array
    {
        if (! isset($this->gelesenUnter[$wurzel->id])) {
            $speicher                         = $this->nodes;
            $this->gelesenUnter[$wurzel->id] = $speicher->subtreeOf($wurzel);

            foreach ($this->gelesenUnter[$wurzel->id] as $knoten) {
                $this->gelesen[$knoten->id] ??= $knoten;
            }
        }

        return $this->gelesenUnter[$wurzel->id];
    }

    /** @var array<int, list<Node>> Sichtbare Kinder, nach der Id ihres Vaters — auch leere Listen, damit ein kinderloser Vater nicht neu gefragt wird. */
    private array $gelesenKinder = [];

    /**
     * Wie `visibleChildrenOf()`, aber jeder Vater nur einmal je Zeichner (D-764).
     *
     * ⚠️ *Gemessen am 2026-09-13 an `CPUs` mit zwanzig Sätzen: die Auswahlfelder lasen die Kinder ihres Ankers **je Satz**
     * neu — 192 von 325 verbliebenen Knotenabfragen.*
     *
     * @param  list<int>              $parentIds
     * @return array<int, list<Node>> wie das Original: nur Väter, die Kinder haben
     */
    private function gemerkteSichtbareKinder(array $parentIds): array
    {
        $parentIds = array_values(array_unique(array_map(intval(...), $parentIds)));
        $fehlen    = array_values(array_filter($parentIds, fn (int $id): bool => ! isset($this->gelesenKinder[$id])));

        if ($fehlen !== []) {
            $speicher = $this->nodes;
            $geholt   = $speicher->visibleChildrenOf($fehlen);

            foreach ($fehlen as $id) {
                $this->gelesenKinder[$id] = $geholt[$id] ?? [];
            }
        }

        $aus = [];

        foreach ($parentIds as $id) {
            if ($this->gelesenKinder[$id] !== []) {
                $aus[$id] = $this->gelesenKinder[$id];
            }
        }

        return $aus;
    }

    /** @var array<int, NodeRecord|null> Sätze, einmal je Zeichner gelesen — auch die, die es nicht gibt. */
    private array $gelesenSaetze = [];

    /** D-1365: between the words of the several records one field holds, inside a derived name. */
    public const LIST_JOINER = ' / ';

    /** Ein Glied der Feldwahl, das für den Namen des Knotens des Satzes steht — gesetzt von {@see SummaryWriter} (D-954 Regel 4). */
    public const KNOTENNAME = -1;

    /** Einstellung einer Einheit: ihr Zeichen steht ohne Abstand an der Zahl («0,91″», D-1175). */
    public const DIREKT_AN_ZAHL = 'direkt_an_zahl';

    /** Einstellung eines Einheitenwert-Knotens: womit seine zwei Zahlen verbunden werden («×» für ein Raster, D-1189). */
    public const ZAHLEN_VERBINDER = 'zahlen_verbinder';

    /** @var array<int, SimpleType|null> Der Typ je Feld, für {@see self::adressenVon()} — ein Feld ändert seinen Typ nicht während eines Laufs. */
    private array $feldTypGelesen = [];

    /** @var array<int, list<\Taxmod\Core\Model\RelationRecord>> Wertzeilen je Satz, einmal je Zeichner gelesen. */
    private array $gelesenSatzWerte = [];

    /** @var array<int, string> Satz-Id => Farbwert seines Feldes vom Typ Farbe, leer ohne — {@see self::farbwerteDerSaetze()}. */
    private array $farbeJeSatz = [];

    /**
     * Diese Sätze noch einmal lesen — für den, der zwischen zwei Rechnungen schreibt
     * ([D-885](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Ein Zeichenlauf liest jeden Satz einmal, und das ist richtig, solange er nur zeichnet. Wer während desselben
     * Laufs schreibt — der Nachlauf der Zusammenfassung —, bekäme sonst den Stand von vorhin. Gemessen: die zweite
     * Änderung an einem Teil ging nicht mehr in die Zusammenfassung.*
     *
     * @param list<int> $recordIds
     */
    public function forgetRecords(array $recordIds): void
    {
        foreach ($recordIds as $id) {
            unset($this->gelesenSaetze[(int) $id], $this->gelesenSatzWerte[(int) $id], $this->farbeJeSatz[(int) $id]);
        }

        // *Wer eine Revision hält, kann sich mit jedem Schreiben ändern (D-903).*
        $this->gehaltenAn = [];
        // *Die gemerkten Worte tragen die Werte der Sätze in sich — nach einem Schreiben neu.*
        $this->gemerkteWorte         = [];
        $this->gewaehlteJeFeld       = [];
        $this->gemerkteAngebotsWorte = [];
    }

    /**
     * Sätze und ihre Wertzeilen — nur die noch nicht gelesenen gehen an die Datenbank, in je einer Abfrage.
     *
     * ⚠️ *Gemessen am 2026-09-15: die Satztabelle fragte die Zusammenfassung **je Zeile** — 103 Satz- und 103 Wertabfragen auf fünf
     * Seiten ([D-814](../../../docs/NewConcept/90-decision-log.md)).*
     *
     * @param  list<int>|array<int> $ids
     * @return array{0: array<int, NodeRecord>, 1: array<int, list<\Taxmod\Core\Model\RelationRecord>>} Sätze nach Id; Werte je angefragter Id, notfalls leer.
     */
    /** @var array<int, list<int>> Knoten-Id ⇒ die eindeutigen Kanten, die ihn als letzte Stufe halten (D-903). */
    private array $eindeutigeKantenJeKnoten = [];

    /** @var array<int, array<int, int>> Kanten-Id ⇒ gehaltener Satz ⇒ Halter, je Zeichenlauf einmal gelesen (D-903). */
    private array $gehaltenAn = [];

    /**
     * Der Halter jedes Satzes, der als **letzte Stufe** einer eindeutigen Kette hängt — Satz-Id ⇒ Halter-Id ([D-903](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Eindeutig heisst: an einer Aggregation mit `unique` (D-838, D-853) — Platine › Revision, Mainboard › Revision, Projekt › Platine,
     * Reihe › Modell. **Letzte Stufe** heisst: der Knoten des Satzes hält selbst nichts eindeutig. So bekommen die Revisionen den Namen
     * ihres Boards, die Platinen und Modelle aber nicht den ihres Projekts oder ihrer Reihe — über die hat er nichts gesagt, und dort
     * stünde der Hersteller doppelt («Octek · Jaguar · Octek · IV 386»). Das ist meine Grenze, im Beschluss als Annahme genannt.*
     *
     * @param  array<int, \Taxmod\Core\Model\NodeRecord> $saetze
     * @return array<int, int>
     */
    private function eindeutigeHalter(array $saetze): array
    {
        if ($saetze === [] || $this->relations === null || $this->records === null) {
            return [];
        }

        $knotenIds = array_values(array_unique(array_map(static fn (\Taxmod\Core\Model\NodeRecord $s): int => $s->nodeId, $saetze)));
        $fehlen    = array_values(array_filter($knotenIds, fn (int $id): bool => ! array_key_exists($id, $this->eindeutigeKantenJeKnoten)));

        if ($fehlen !== []) {
            $eindeutig = static fn (Relation $r): bool => $r->unique && $r->kind === \Taxmod\Core\Model\RelationKind::Aggregation;
            $hinein    = array_values(array_filter($this->relations->fieldRelationsTo($fehlen), $eindeutig));
            $hinaus    = array_values(array_filter($this->relations->fieldRelationsOf($fehlen), $eindeutig));
            $haeltSelbst = array_fill_keys(array_map(static fn (Relation $r): int => $r->fromNodeId, $hinaus), true);

            foreach ($fehlen as $id) {
                $this->eindeutigeKantenJeKnoten[$id] = [];
            }

            foreach ($hinein as $kante) {
                if (! isset($haeltSelbst[$kante->toNodeId])) {
                    $this->eindeutigeKantenJeKnoten[$kante->toNodeId][] = $kante->id;
                }
            }
        }

        $aus = [];

        foreach ($saetze as $satz) {
            foreach ($this->eindeutigeKantenJeKnoten[$satz->nodeId] ?? [] as $kanteId) {
                $this->gehaltenAn[$kanteId] ??= $this->records->recordRefsHeldAt($kanteId);

                if (isset($this->gehaltenAn[$kanteId][$satz->id])) {
                    $aus[$satz->id] = $this->gehaltenAn[$kanteId][$satz->id];
                    break;
                }
            }
        }

        return $aus;
    }

    /**
     * Die Adresse je Satz, der eine trägt — der erste Wert eines Medienfelds ([D-955](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Ein angezeigter Verweis auf eine Quelle führt zu ihrer Datei, nicht zum Satz: sein Wort «in der bom links zu ihnen» (den
     * Datenblättern). Aus den schon gelesenen Werten; die Felder in einer Abfrage (`CD-7`).*
     *
     * @param  list<int>          $satzIds
     * @return array<int, string>
     */
    private function adressenVon(array $satzIds): array
    {
        if ($satzIds === [] || $this->relations === null) {
            return [];
        }

        [, $werte] = $this->gemerkteSaetze($satzIds);
        $feldIds   = [];

        foreach ($werte as $zeilen) {
            foreach ($zeilen as $zeile) {
                $feldIds[$zeile->relationId] = true;
            }
        }

        $fehlen = array_values(array_diff(array_keys($feldIds), array_keys($this->feldTypGelesen)));

        if ($fehlen !== []) {
            $this->feldTypGelesen += array_replace(array_fill_keys($fehlen, null), $this->typesOf(array_values($this->relations->byIds($fehlen))));
        }

        $typen = $this->feldTypGelesen;
        $aus   = [];

        foreach ($satzIds as $satzId) {
            foreach ($werte[$satzId] ?? [] as $zeile) {
                $text = trim((string) $zeile->value->text);

                if ($text !== '' && ($typen[$zeile->relationId] ?? null) === SimpleType::Media) {
                    $aus[$satzId] = $text;

                    break;
                }
            }
        }

        return $aus;
    }

    /**
     * Zu einem Satzverweis die gewählten Felder des verwiesenen Satzes als eigene Spalten am Ende der Zeile — nur beim Anzeigen ([D-955](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Gebaut für die Stückliste: neben «Part» die Quellen des Bauteils (Datenblatt) oder seine Bestell-Nr. ([INF-084](../../../docs/neues-konzept-eingang.md)).
     * Die Wahl `target_columns` steht am Ziel des Verweises, an der Kante überschreibbar, wie `summary_fields`. Alle verwiesenen Sätze in einer
     * Abfrage, die Spaltenfelder in einer (`CD-7`).*
     *
     * @param  list<list<RenderedField>>              $zeilen
     * @param  list<list<Relation>>                   $zeilenFelder
     * @param  list<array<int, mixed>>                $zeilenWerte
     * @return list<list<RenderedField>>
     */
    private function mitSpaltenDesZiels(array $zeilen, array $zeilenFelder, array $zeilenWerte, string $locale, Level $level): array
    {
        if ($this->resolver === null || $this->relations === null) {
            return $zeilen;
        }

        $spaltenJeKante = [];
        $verwiesen      = [];

        foreach ($zeilenFelder as $i => $felder) {
            foreach ($felder as $feld) {
                if ($feld->isSetting() || $feld->kind !== RelationKind::Aggregation) {
                    continue;
                }

                if (! array_key_exists($feld->id, $spaltenJeKante)) {
                    $ziel   = $this->gemerkterKnoten($feld->toNodeId);
                    $glieder = $ziel === null ? [] : $this->resolver->listOf($ziel, TableRenderer::TARGET_COLUMNS, $feld);
                    $spaltenJeKante[$feld->id] = array_values(array_filter(array_map(
                        static fn ($glied): int => $glied->aktiv ? (int) $glied->reference : 0,
                        $glieder
                    )));
                }

                $wert = $zeilenWerte[$i][$feld->id] ?? null;

                if ($spaltenJeKante[$feld->id] !== [] && $wert instanceof TypedValue && $wert->referenceSpace === ReferenceSpace::Record && $wert->reference !== null) {
                    $verwiesen[$wert->reference] = true;
                }
            }
        }

        $alleSpalten = array_values(array_unique(array_merge([], ...array_values($spaltenJeKante))));

        if ($alleSpalten === []) {
            return $zeilen;
        }

        $spaltenFelder = $this->relations->byIds($alleSpalten);
        $fehlend       = array_values(array_filter(array_keys($verwiesen), fn (int $id): bool => ! isset($this->werteJeSatzGelesen[$id])));

        if ($fehlend !== [] && $this->records !== null) {
            foreach ($this->records->valuesOfMany($fehlend) + array_fill_keys($fehlend, []) as $id => $werte) {
                $this->werteJeSatzGelesen[$id] ??= $werte;
            }
        }

        // ⚠️ *Die Spalten aus dem verwiesenen Satz stehen am Ende der Zeile — sein Wort: «datenblatt bitte ganz nach recht in der bom».*
        foreach ($zeilen as $i => $zeile) {
            $hinten = [];

            foreach ($zeile as $gezeichnet) {
                $feld  = $gezeichnet->relation;
                $wert  = $zeilenWerte[$i][$feld->id] ?? null;
                $ids   = $spaltenJeKante[$feld->id] ?? [];

                if ($ids === []) {
                    continue;
                }

                $spalten = array_values(array_filter(array_map(static fn (int $id): ?Relation => $spaltenFelder[$id] ?? null, $ids)));
                $satz    = $wert instanceof TypedValue && $wert->referenceSpace === ReferenceSpace::Record ? (int) $wert->reference : 0;
                $werte   = [];

                foreach ($satz === 0 ? [] : ($this->werteJeSatzGelesen[$satz] ?? []) as $zeileWert) {
                    $werte[$zeileWert->relationId] ??= $zeileWert->value;
                }

                // D-1890: a linked medium of the referenced record stands as a small symbol — the datasheet beside «Part», his word
                // «einfach so ein Symbol dahin machen … dann nimmt das nicht viel Platz weg». No value, no symbol.
                foreach ($this->fieldsFor($spalten, $werte, Purpose::Display, '', $locale, $level, false, recordId: $satz) as $spalte) {
                    $hinten[] = $spalte->showing(self::asSymbols($spalte->result->piece));
                }
            }

            $zeilen[$i] = [...$zeile, ...$hinten];
        }

        return $zeilen;
    }

    /**
     * A linked medium as a symbol, inside a list too; any other piece stays as it is (D-1890).
     */
    private static function asSymbols(?\Taxmod\Core\Description\Describes $piece): ?\Taxmod\Core\Description\Describes
    {
        if ($piece instanceof \Taxmod\Core\Description\MediaLink) {
            return $piece->asSymbol();
        }

        if ($piece instanceof \Taxmod\Core\Description\ShownList) {
            return new \Taxmod\Core\Description\ShownList(
                array_map(static fn (\Taxmod\Core\Description\Describes $teil): \Taxmod\Core\Description\Describes => $teil instanceof \Taxmod\Core\Description\MediaLink ? $teil->asSymbol() : $teil, $piece->items),
                $piece->media,
                $piece->pictures,
                $piece->count,
            );
        }

        return $piece;
    }

    private function gemerkteSaetze(array $ids): array
    {
        $ids    = array_values(array_unique(array_map(intval(...), array_filter($ids))));
        $fehlen = array_values(array_filter($ids, fn (int $id): bool => ! array_key_exists($id, $this->gelesenSaetze)));

        if ($fehlen !== [] && $this->records !== null) {
            $saetze = $this->records->byIds($fehlen);
            $werte  = $this->records->valuesOfMany($fehlen);

            foreach ($fehlen as $id) {
                $this->gelesenSaetze[$id]    = $saetze[$id] ?? null;
                $this->gelesenSatzWerte[$id] = $werte[$id] ?? [];
            }
        }

        $saetze = [];
        $werte  = [];

        foreach ($ids as $id) {
            if (($this->gelesenSaetze[$id] ?? null) !== null) {
                $saetze[$id] = $this->gelesenSaetze[$id];
            }

            $werte[$id] = $this->gelesenSatzWerte[$id] ?? [];
        }

        return [$saetze, $werte];
    }

    /** @var array<string, array<int, array<string, mixed>>> Zeilen des Baumwählers, nach Wurzel und Ausnahmen. */
    private array $gelesenZeilen = [];

    /**
     * Die Zeilen unter einer Wurzel für den Baumwähler — einmal je Wurzel und Ausnahmen, nicht je Satz (D-764).
     *
     * ⚠️ *Gemessen: der Wähler eines Knotenverweises lief den Unterbaum für jeden Satz neu, 63 Abfragen bei zwanzig Sätzen.*
     *
     * @param  list<int>                            $skip
     * @return array<int, array<string, mixed>>
     */
    private function gemerkteZeilenUnter(Tree $laeufer, Node $root, array $skip): array
    {
        $schluessel = $root->id . '|' . implode(',', array_map(intval(...), $skip));

        return $this->gelesenZeilen[$schluessel] ??= $laeufer->rowsUnder($root, $skip);
    }

    /** Dieselbe Zeichnung, aber mit Knöpfen zum Hinzufügen und Entfernen von Teil-Zeilen (D-758); die Worte kommen vom Rand. */
    public function withPartActs(string $add, string $remove, string $many = '', string $insert = '', string $unlink = ''): static
    {
        $kopie           = $this->kopie();
        // *Dazu das Wort für «mehrere hinzufügen» (D-806), für «darunter einfügen» (D-830) und für «aus der Liste nehmen» (D-937).*
        $kopie->partActs = ['add' => $add, 'remove' => $remove, 'many' => $many, 'insert' => $insert, 'unlink' => $unlink];

        return $kopie;
    }

    /**
     * Das Feld, über das eine neue Zeile eines mehrfachen Teils gewählt wird — `pick_field` am Ziel, an der Kante überschreibbar
     * ([D-806](../../../docs/NewConcept/90-decision-log.md)). `null`, wo keines eingestellt ist.
     */
    public function pickFieldOf(Relation $relation): ?Relation
    {
        if ($this->resolver === null || $this->relations === null) {
            return null;
        }

        $ziel = $this->gemerkterKnoten($relation->toNodeId);

        if ($ziel === null) {
            return null;
        }

        // ⚠️ *Seit D-845 die Zusatzfunktion «Mehrere hinzufügen» an der Kante (oder am Ziel) und nicht mehr ein Feld jeder Kategorie.*
        foreach ($this->resolver->addonsAt($ziel, $relation) as $gewaehlt) {
            $addon = $this->addons?->byClass($gewaehlt->klasse);
            $feld  = $addon instanceof \Taxmod\Core\Addon\PicksRows ? $addon->pickField($gewaehlt->settings) : null;

            if ($feld !== null) {
                return $this->relations->byId($feld);
            }
        }

        return null;
    }

    /**
     * The names of the add-ons chosen at each of these edges, from the resolver the drawing reads (D-1208).
     *
     * @param  list<Relation> $relations
     * @return array<int, list<string>> relation id → add-on names; edges without one are left out
     */
    public function addonNamesAt(array $relations): array
    {
        return $this->resolver?->addonNamesAt($relations) ?? [];
    }

    /**
     * Dieselbe Zeichnung, aber mit Sprung-Feldern, die eine Adresse haben ([D-769](../../../docs/NewConcept/90-decision-log.md)).
     *
     * @param \Closure(int, int, string): string $url  Zielknoten, Filterfeld am Ziel, eingesetzter Wert ⇒ Adresse
     */
    public function withJumps(\Closure $url, string $word): static
    {
        $kopie           = $this->kopie();
        $kopie->jumpUrl  = $url;
        $kopie->jumpWord = $word;

        return $kopie;
    }

    /** @var array{ok?: string, cancel?: string} Die Worte der Dialogknöpfe, vom Rand (D-804). Leer: kein Fuss, wo der Aufrufer keinen gibt. */
    private array $dialogWords = [];

    /**
     * Dieselbe Zeichnung, aber jeder Dialog mit «OK» und «Abbrechen» ([D-804](../../../docs/NewConcept/90-decision-log.md)) — *sein Wort: «they
     * should have buttons ok/confirm, cancel … this is a general rule for all dialogs».*
     */
    public function withDialogWords(string $ok, string $cancel, string $tree = '', string $upload = '', string $clear = '', string $link = '', string $search = '', string $open = '', string $choose = ''): static
    {
        $kopie              = $this->kopie();
        // *Dazu das Wort des Schalters für den Baum im Satzdialog (D-805), das des Dateiknopfs (D-846), das des Mülleimers an einer
        // gesetzten Referenz (D-851), das des Linkknopfs (D-857) und das der Suche über «jeden Satz unter Model» (D-958).*
        $kopie->dialogWords = ['ok' => $ok, 'cancel' => $cancel, 'tree' => $tree, 'upload' => $upload, 'clear' => $clear, 'link' => $link, 'search' => $search, 'open' => $open, 'choose' => $choose];

        return $kopie;
    }

    /** @var array<string, string> D-1552: the rule book's operators → the software's word for each, from the boundary (AR-2). */
    private array $operatorWords = [];

    /** @param array<string, string> $words operator → word */
    public function withOperatorWords(array $words): static
    {
        $kopie                = $this->kopie();
        $kopie->operatorWords = $words;

        return $kopie;
    }

    /** @var array<string, string> D-1642: the substitute rules → the software's short word for each, from the boundary (AR-2). */
    private array $substituteRuleWords = [];

    /** @param array<string, string> $words rule → word */
    public function withSubstituteRuleWords(array $words): static
    {
        $kopie                      = $this->kopie();
        $kopie->substituteRuleWords = $words;

        return $kopie;
    }

    /** Ob die Seite den einen Auswahlbaum zeichnet — dann öffnet ein ganzer Knotenbaum ihn, statt einen eigenen zu tragen (D-815). */
    private bool $sharedPicker = false;

    /** @var array<int, true> Kanten, an denen ein Modulformular ausdrücklich eine Wahl verlangt (D-1298). */
    private array $wahlVerlangt = [];

    /** @var array<int, true> relations whose choice a module's form demands an answer for, though the model allows none */
    private array $antwortVerlangt = [];

    /** @var array<int, list<int>> relation id → the roots its choice offers, from a structure setting (D-1546) */
    private array $wurzelnAt = [];

    /**
     * Der Abschnitt einer Einstellung: wer sie erklärt — ein Schlüssel, das Wort macht der Rand (`AR-2`). Sein Wort: «rules als kategorie
     * und dann darunter jump field».
     */
    private function sectionOf(string $klasse, string $knotenKlasse = ''): string
    {
        // *Was die gemeinsame Oberklasse der Typen erklärt (`display_size`), gehört zum Typ, der gerade eingestellt wird — «jump field».*
        if ($klasse === \Taxmod\Core\Model\Type\SpecialisedType::class && $knotenKlasse !== '') {
            $klasse = $knotenKlasse;
        }

        if ($klasse === \Taxmod\Core\Model\NodeClass\NodeAttributes::class) {
            return 'node';
        }

        if (\Taxmod\Core\Model\NodeClass\Contracts::isKnown($klasse)) {
            return 'class:' . \Taxmod\Core\Model\NodeClass\Contracts::of($klasse)->key;
        }

        if (is_subclass_of($klasse, \Taxmod\Core\Addon\Addon::class)) {
            return 'addon:' . ($this->addons?->byClass($klasse)?->name() ?? strtolower(\Taxmod\Core\Model\NodeClass\Contracts::shortName($klasse)));
        }

        if (is_subclass_of($klasse, Renderer::class)) {
            foreach ([...$this->renderers->namesForNodes(), ...$this->renderers->namesForSurfaces()] as $name) {
                if ($this->renderers->classFor($name) === $klasse) {
                    return 'renderer:' . $name;
                }
            }
        }

        return strtolower(\Taxmod\Core\Model\NodeClass\Contracts::shortName($klasse));
    }

    /**
     * Welche Medienfelder dieser Reihe ihre Beschriftung aus einem Nachbarfeld nehmen ([D-856](../../../docs/NewConcept/90-decision-log.md)).
     *
     * @param  list<Relation>               $relations
     * @param  array<int, SimpleType|null>  $types
     * @return array<int, int> Medienfeld ⇒ Beschriftungsfeld
     */
    private function captionFieldsOf(array $relations, array $types): array
    {
        if ($this->resolver === null) {
            return [];
        }

        $hier = array_flip(array_map(static fn (Relation $r): int => $r->id, $relations));
        $aus  = [];

        foreach ($relations as $relation) {
            if (($types[$relation->id] ?? null) !== SimpleType::Media) {
                continue;
            }

            $ziel = $this->gemerkterKnoten($relation->toNodeId);

            foreach ($ziel === null ? [] : $this->resolver->listOf($ziel, \Taxmod\Core\Model\Type\MediaType::CAPTION_FIELD, $relation) as $glied) {
                if ($glied->aktiv && $glied->reference !== null && isset($hier[$glied->reference])) {
                    $aus[$relation->id] = (int) $glied->reference;

                    break;
                }
            }
        }

        return $aus;
    }

    /**
     * Ob ein Medienfeld in einem neuen Tab öffnet — seine Einstellung `new_tab` ([D-858](../../../docs/NewConcept/90-decision-log.md)).
     *
     * @param list<Relation> $felder
     */
    private function mediaOpensNewTab(array $felder, int $medium): bool
    {
        foreach ($felder as $feld) {
            if ($feld->id === $medium) {
                $wert = ($this->settingsForUseSites([$feld])[$feld->id][\Taxmod\Core\Model\Type\MediaType::NEW_TAB] ?? null)?->value;

                return $wert === null || $wert->isNothing() || (bool) $wert->rawValue();
            }
        }

        return true;
    }

    /** @var \Closure(int, int, int): string|null Satz-Id, Zielknoten, eigener Knoten des Satzes (0: nicht gelesen) ⇒ Adresse seiner Seite, vom Rand (D-852, D-1483). */
    private ?\Closure $recordLink = null;

    /**
     * Der Knoten eines Satzes, soweit diese Zeichnung ihn schon gelesen hat — sonst 0, ohne Abfrage (`CD-7`).
     *
     * ⚠️ *Gemessen am 2026-11-26: je Zeile einer Stückliste fragte ein Modul den Knoten des gewählten Satzes einzeln nach, um seine Seite
     * zu nennen (D-1483) — 33 Einzelabfragen an einer Revision. Der Kern hat den Satz für sein Wort längst gelesen und reicht den Knoten mit.*
     */
    private function readNodeOf(int $recordId): int
    {
        return ($this->gelesenSaetze[$recordId] ?? null)?->nodeId ?? 0;
    }

    /**
     * Dieselbe Zeichnung, aber ein angezeigter Satzverweis ist ein Link auf den Satz ([D-852](../../../docs/NewConcept/90-decision-log.md)) —
     * *sein Wort: «wäre gut wenn man unten in der ansicht dann auf octek (link) klicken könnte und landet im entsprechenden knoten mit
     * aktiviertem datensatz».* Der Kern baut keine Adressen (`CD-1`); die Naht bekommt die Satznummer und antwortet mit der Adresse.
     *
     * @param \Closure(int, int, int): string $url Satz-Id, Knoten des Verweisziels (D-1483), eigener Knoten des Satzes oder 0
     */
    public function withRecordLinks(\Closure $url): static
    {
        $kopie             = $this->kopie();
        $kopie->recordLink = $url;

        return $kopie;
    }

    /** @var array<string, string> Die Worte der Zusatzfunktionen, vom Rand (D-845): `addon:<name>`, `field:<feld>`, `enum:<wert>`, `add`, `inherited`. */
    private array $addonWords = [];

    /**
     * Dieselbe Zeichnung, mit den Worten der Zusatzfunktionen ([D-845](../../../docs/NewConcept/90-decision-log.md)); ohne sie stehen die Schlüssel da.
     *
     * @param array<string, string> $words
     */
    public function withAddonWords(array $words): static
    {
        $kopie             = $this->kopie();
        $kopie->addonWords = $words;

        return $kopie;
    }

    /**
     * Die Zusatzfunktionen einer Stelle als geordnete Liste ([D-845](../../../docs/NewConcept/90-decision-log.md)) — je Glied Name, eigene
     * Felder, Pfeile und Mülleimer; darunter die Wahl einer weiteren mit «+». Gestalt wie die Schalterliste (D-794, D-799).
     *
     * ⚠️ *Die Adresse ist `<prefix>_addons[<glied>][name]` und `…[fields][<feld>]`, dazu `[present]`, damit eine geleerte Liste ankommt.
     * Die Reihenfolge der Glieder ist die, in der die Maske sie schickt. Für ein neues Glied liegt je wählbarer Funktion eine Vorlage bereit.*
     *
     * ⚠️ **Angenommen, nicht von ihm gesagt:** *an einer Kante ohne eigene Glieder stehen die des Knotens grau darüber und werden nicht
     * mitgeschickt; wer an der Kante eine hinzufügt, ersetzt sie dort.*
     */
    private function drawAddons(Renderable $subject, string $fieldPrefix, string $formId): RenderResult
    {
        $knoten = $subject instanceof Node ? $subject : ($subject instanceof Relation ? $this->gemerkterKnoten($subject->toNodeId) : null);

        if ($knoten === null || $this->resolver === null || $this->addons === null) {
            return RenderResult::nothing();
        }

        $kante = $subject instanceof Relation ? $subject : null;
        $orte  = [\Taxmod\Core\Addon\AddonSite::Node];

        if ($kante !== null) {
            $orte = [\Taxmod\Core\Addon\AddonSite::Edge];

            if ($kante->multiplicity->allowsMany()) {
                $orte[] = \Taxmod\Core\Addon\AddonSite::ManyEdge;
            }

            if ($this->referencesRecords($kante)) {
                $orte[] = \Taxmod\Core\Addon\AddonSite::RecordEdge;
            }
        }

        $wort    = fn (string $schluessel, string $sonst): string => $this->addonWords[$schluessel] ?? $sonst;
        $prefix  = (string) preg_replace('/^([A-Za-z0-9_]+)/', '$1_addons', $fieldPrefix, 1);
        $gewaehlt = $this->resolver->addonsAt($knoten, $kante);
        $eigene  = array_values(array_filter($gewaehlt, static fn (\Taxmod\Core\Addon\ChosenAddon $eine): bool => $eine->setHere));
        $geerbt  = [];

        foreach ($eigene === [] ? $gewaehlt : [] as $eine) {
            $addon    = $this->addons->byClass($eine->klasse);
            $geerbt[] = $addon === null ? $eine->klasse : $wort('addon:' . $addon->name(), $addon->name());
        }

        $glieder = [];

        foreach ($eigene as $stelle => $eine) {
            $addon = $this->addons->byClass($eine->klasse);

            if ($addon !== null) {
                $glieder[] = $this->addonEntry($addon, $eine->settings, $prefix . '[' . $stelle . ']', $formId, $knoten, $kante, $stelle === 0, $stelle === count($eigene) - 1);
            }
        }

        $vorlagen = [];
        $wahlen   = [];

        foreach ($this->addons->forSites($orte) as $addon) {
            $wahlen[$addon->name()] = $wort('addon:' . $addon->name(), $addon->name());
            $vorlagen[]             = $this->addonEntry($addon, [], $prefix . '[__glied__]', $formId, $knoten, $kante, false, false);
        }

        // *Das eine Auswahlfeld (Choosing): ohne wählbare Funktion ausgegraut, der «+» mit (D-380, D-370).*
        return RenderResult::described(new \Taxmod\Core\Description\AddonChain(
            $prefix,
            $formId,
            $geerbt,
            $wort('inherited', ''),
            $glieder,
            $vorlagen,
            Choosing::offer('', $wahlen, null, true, $formId, ChoicePurpose::AddonCandidate),
            AddChosen::beside($wahlen, $wort('add', '+'), ChoicePurpose::AddonCandidate),
        ));
    }

    /**
     * Ein Glied der Liste: verborgener Name, Wort, je eigenes Feld ein Steuerelement, Pfeile und Mülleimer.
     *
     * @param array<string, TypedValue> $werte
     */
    private function addonEntry(\Taxmod\Core\Addon\Addon $addon, array $werte, string $name, string $formId, Node $knoten, ?Relation $kante, bool $erstes, bool $letztes): \Taxmod\Core\Description\AddonEntry
    {
        $wort   = fn (string $schluessel, string $sonst): string => $this->addonWords[$schluessel] ?? $sonst;
        $felder = [];

        foreach (\Taxmod\Core\Model\NodeClass\Contracts::ofValueClass($addon::class)->attributes as $feldName => $erklaert) {
            $wert = $werte[$feldName] ?? $erklaert->default;
            $feld = $name . '[fields][' . $feldName . ']';

            if ($erklaert->type === \Taxmod\Core\Model\NodeClass\AttributeType::RelationRef) {
                $wertUnten = Choosing::offer($feld, $this->addonFieldCandidates($erklaert->fieldsFrom, $knoten, $kante), $wert?->reference === null ? null : (string) $wert->reference, true, $formId);
            } elseif ($erklaert->type === \Taxmod\Core\Model\NodeClass\AttributeType::Enum) {
                $faelle = [];

                foreach ($erklaert->enumCases() as $fall) {
                    $faelle[$fall] = $wort('enum:' . $fall, $fall);
                }

                $wertUnten = Choosing::offer($feld, $faelle, $wert?->text, false, $formId);
            } elseif ($erklaert->type === \Taxmod\Core\Model\NodeClass\AttributeType::Bool) {
                $wertUnten = (bool) $wert?->rawValue();
            } else {
                $wertUnten = (string) ($wert?->rawValue() ?? '');
            }

            $felder[] = new \Taxmod\Core\Description\AddonField($wort('field:' . $feldName, $feldName), $feld, $wertUnten);
        }

        return new \Taxmod\Core\Description\AddonEntry($addon->name(), $wort('addon:' . $addon->name(), $addon->name()), $name, $formId, $felder, $erstes, $letztes);
    }

    /**
     * Die Felder, die ein Feldverweis einer Zusatzfunktion anbietet ([D-844](../../../docs/NewConcept/90-decision-log.md)): am angebotenen Satz
     * die Felder des Ziels; im tragenden Satz die Felder des Knotens, von dem die Kante ausgeht, und die der Knoten, die ihn halten.
     *
     * @return array<int, string>
     */
    private function addonFieldCandidates(?\Taxmod\Core\Model\NodeClass\FieldSource $quelle, Node $knoten, ?Relation $kante): array
    {
        if ($this->relations === null) {
            return [];
        }

        $felderVon = function (Node $traeger, string $vorn): array {
            $aus = [];

            foreach ($this->relations?->fieldRelationsOf($this->framework->inheritanceOwnersOf($traeger)) ?? [] as $feld) {
                if (! $feld->isSetting()) {
                    $aus[$feld->id] = $vorn . $feld->name;
                }
            }

            return $aus;
        };

        if ($quelle === \Taxmod\Core\Model\NodeClass\FieldSource::ChosenTarget) {
            // *Das gewählte Ziel derselben Stelle, erstes aktives Glied von `ziel`.*
            foreach ($this->resolver?->listOf($knoten, \Taxmod\Core\Model\Type\JumpType::ZIEL, $kante) ?? [] as $glied) {
                $ziel = $glied->aktiv && $glied->reference !== null ? $this->gemerkterKnoten($glied->reference) : null;

                if ($ziel !== null) {
                    return $felderVon($ziel, '');
                }
            }

            return [];
        }

        if ($quelle === \Taxmod\Core\Model\NodeClass\FieldSource::ChosenProvider) {
            // *Der gewählte Anbieter-Ast derselben Stelle, erstes aktives Glied von `link_anbieter` (D-1484).*
            foreach ($this->resolver?->listOf($knoten, \Taxmod\Core\Model\Type\TextType::LINK_ANBIETER, $kante) ?? [] as $glied) {
                $ast = $glied->aktiv && $glied->reference !== null ? $this->gemerkterKnoten($glied->reference) : null;

                if ($ast !== null) {
                    return $felderVon($ast, '');
                }
            }

            return [];
        }

        if ($quelle === \Taxmod\Core\Model\NodeClass\FieldSource::Owner) {
            $eigner = $kante === null ? $knoten : $this->gemerkterKnoten($kante->fromNodeId);

            return $eigner === null ? [] : $felderVon($eigner, '');
        }

        if ($kante === null || $quelle !== \Taxmod\Core\Model\NodeClass\FieldSource::Holder) {
            return $felderVon($knoten, '');
        }

        $traeger = $this->gemerkterKnoten($kante->fromNodeId);

        if ($traeger === null) {
            return [];
        }

        $aus = $felderVon($traeger, $traeger->name . ' › ');

        foreach ($this->relations->fieldRelationsTo([$traeger->id]) as $haltend) {
            $halter = $this->gemerkterKnoten($haltend->fromNodeId);

            if ($halter !== null && ! $haltend->isSetting()) {
                $aus += $felderVon($halter, $halter->name . ' › ');
            }
        }

        return $aus;
    }

    /** Wohin die Körper der Satzdialoge gehen, wenn die Seite sie teilt (D-866) — ein Exemplar, das alle Kopien dieser Zeichnung teilen. */
    private ?\Taxmod\Core\Renderer\SharedBodies $geteilteKoerper = null;

    /**
     * Dieselbe Zeichnung, aber jeder gleiche Satzdialog-Körper steht einmal als Vorlage ([D-866](../../../docs/NewConcept/90-decision-log.md)) —
     * nur für eine Seite, die {@see sharedRecordBodies()} am Ende ausgibt.
     */
    public function withSharedRecordBodies(\Taxmod\Core\Renderer\SharedBodies $koerper): static
    {
        $kopie                  = $this->kopie();
        $kopie->geteilteKoerper = $koerper;

        return $kopie;
    }

    /** Dieselbe Zeichnung ohne geteilte Körper — für ein Stück, das auf einer fremden Seite steht, die keine Vorlagen ausgibt (D-1075). */
    public function withoutSharedRecordBodies(): static
    {
        $kopie                  = $this->kopie();
        $kopie->geteilteKoerper = null;

        return $kopie;
    }

    /**
     * Die gesammelten Körper — leer, wenn die Seite nicht teilt; der Rand zeichnet sie als Vorlagen.
     *
     * @return array<string, \Taxmod\Core\Description\Describes|string> Schlüssel ⇒ Körper
     */
    public function sharedRecordBodies(): array
    {
        return $this->geteilteKoerper?->bodies() ?? [];
    }

    /** Dieselbe Zeichnung, aber ganze Knotenbäume öffnen den gemeinsamen Auswahlbaum — nur für eine Seite, die ihn zeichnet ([D-815](../../../docs/NewConcept/90-decision-log.md)). */
    public function withSharedPicker(): static
    {
        $kopie               = $this->kopie();
        $kopie->sharedPicker = true;

        return $kopie;
    }

    /** Dieselbe Zeichnung, aber jeder Knotenbaum bringt seinen eigenen Wähler mit — für ein Stück auf einer fremden Seite, die den gemeinsamen nicht zeichnet (D-1135). */
    /**
     * Diese Kanten zeichnen beim Bearbeiten den Wähler, auch wo die Kette `reference` gewählt hat — ein Modulformular hat einen Ast
     * zum Wählen genannt ([D-1298](../../../docs/NewConcept/90-decision-log.md)). Gemessen: «Art» am Vorgang zielt unter
     * `Constants`, das dort `reference` erbt, und zeigte im Formular nur einen leeren Namen.
     *
     * @param list<int> $relationIds
     */
    public function withChoiceAt(array $relationIds): static
    {
        $kopie               = $this->kopie();
        $kopie->wahlVerlangt = array_fill_keys($relationIds, true);

        return $kopie;
    }

    /**
     * A module's form demands an answer at these relations' choices (a booking needs its kind), though the model lets the field stay
     * empty: the select keeps its empty entry — nothing is chosen in advance — and carries `required`, so the browser asks for a choice.
     *
     * @param list<int> $relationIds
     */
    public function withRequiredAt(array $relationIds): static
    {
        $kopie                  = $this->kopie();
        $kopie->antwortVerlangt = array_fill_keys(array_filter(array_map('intval', $relationIds)), true);

        return $kopie;
    }

    /**
     * A choice offers only what lies under the given roots (D-1546): the field keeps its target, a setting may name several roots.
     * A root outside the field's target offers nothing of its own; ancestors of the roots stay as unpickable context rows.
     *
     * @param array<int, list<int>> $roots relation id → roots
     */
    public function withRootsAt(array $roots): static
    {
        $kopie            = $this->kopie();
        $kopie->wurzelnAt = array_filter(array_map(static fn (array $ids): array => array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0))), $roots));

        return $kopie;
    }

    public function withoutSharedPicker(): static
    {
        $kopie               = $this->kopie();
        $kopie->sharedPicker = false;

        return $kopie;
    }

    /** @var (\Closure(int): string)|null Die Adresse, unter der man an einem Knoten einen neuen Satz anlegt — vom Rand (D-792, Zeile 154). */
    private ?\Closure $newRecordUrl = null;

    /** Das Wort dazu, für den Screenreader und den Titel (`AR-2`). */
    private string $newRecordWord = '';

    /** Die Worte des Felds im Dialog, in dem man den neuen Satz gleich benennt (D-1171) — leer: nur das «+». */
    private string $newNameWord = '';

    private string $createWord = '';

    /** F26b: the tooltip of the «+» beside a chooser that searches — a record is created in its tree dialog. */
    private string $createTitle = '';

    /** Stefan 22.12.: what a record list says while its target holds no record yet, `%s` the field's name. */
    private string $noneYetWord = '';

    /**
     * Words a module adds to the records a choice offers (Stefan 2026-12-28 at the offer's «Versandarten»: «so kann ich Großbrief vom
     * Maxi nicht unterscheiden»): target node and the offered record ids in, record id → words out, shown after the record's own word.
     * From the edge, because the core asks no module (`CD-1`); without it the offer stays as it was.
     *
     * @var (\Closure(int, list<int>): array<int, string>)|null
     */
    private ?\Closure $offerWords = null;

    /** @param \Closure(int, list<int>): array<int, string> $words {@see self::$offerWords} */
    public function withOfferWords(\Closure $words): static
    {
        $kopie             = $this->kopie();
        $kopie->offerWords = $words;

        return $kopie;
    }

    /**
     * Dieselbe Zeichnung, aber mit einem Weg zum Anlegen im Satzdialog ([D-792](../../../docs/NewConcept/90-decision-log.md), Zeile 154) —
     * *sein Wort: «if the part does not exists he needs to enter a new one».*
     *
     * @param \Closure(int): string $url Knoten ⇒ Adresse seiner Seite
     */
    public function withRecordCreation(\Closure $url, string $word, string $newName = '', string $create = '', string $createTitle = '', string $noneYet = ''): static
    {
        $kopie                = $this->kopie();
        $kopie->noneYetWord   = $noneYet;
        $kopie->newRecordUrl  = $url;
        $kopie->newRecordWord = $word;
        $kopie->newNameWord   = $newName;
        $kopie->createWord    = $create;
        $kopie->createTitle   = $createTitle;

        return $kopie;
    }

    /**
     * Die Teile **eines** Satzes für diese Felder — für eine Zeichnung ausserhalb des Satzblocks, etwa die Vorschau (D-743, D-577).
     *
     * ⚠️ *Mit den Sätzen seiner Verweislisten ([D-937](../../../docs/NewConcept/90-decision-log.md)): der Komplex-Renderer zeichnet sie
     * als Tabelle (D-758). Geladen wird hier, ohne den Behälter zu kennen — eine Stufe mehr in derselben Abfrage je Stufe (`CD-7`);
     * ein anderer Behälter fasst sie zusammen wie bisher und braucht sie nicht.*
     *
     * @param  list<Relation> $relations
     * @return array<int, list<array{id: int, nodeId: int, werte: array<int, TypedValue>, teile: array}>>
     */
    public function partsOfRecord(int $recordId, array $relations): array
    {
        return $this->partsOfRecords([$recordId], $relations, $this->subgraph($relations, self::TIEFSTENS), true)[$recordId] ?? [];
    }

    /**
     * Die Teile mehrerer Sätze, Stufe um Stufe — **ein zusammengesetzter Wert ist ein eigener Satz, auf den der Besitzer zeigt**.
     *
     * ⚠️ **[D-577](../../../docs/NewConcept/90-decision-log.md), von ihm aufgebaut:** *«Eine Adresse — sie bekommt ihren eigenen
     * `node_record`, der Kunde verweist darauf. Zwei Adressen — zwei Wertzeilen, und die Reihenfolge braucht `sort_order`.»*
     * *Nur Kompositionen: ein Verweis an einer Aggregation zeigt auf einen fremden Satz und wird zusammengefasst (D-753) — ausser, auf
     * Wunsch, die Verweislisten der gezeichneten Sätze selbst (`$mitVerweislisten`, [D-937](../../../docs/NewConcept/90-decision-log.md)):
     * deren Sätze kommen mit, damit der Komplex-Renderer sie als Tabelle zeichnen kann. Nur auf der ersten Stufe, wie dort gezeichnet wird.*
     *
     * ```mermaid
     * flowchart LR
     *   S["Satz"] -->|Kante · position| T1["Teil 1"]
     *   S -->|Kante · position| T2["Teil 2"]
     *   T1 --> W["seine Werte, seine Teile"]
     * ```
     *
     * @param  list<int>                  $recordIds
     * @param  list<Relation>             $relations
     * @param  array<int, list<Relation>> $unterbau
     * @return array<int, array<int, list<array{id: int, nodeId: int, werte: array<int, TypedValue>, teile: array}>>>
     */
    private function partsOfRecords(array $recordIds, array $relations, array $unterbau, bool $mitVerweislisten = false): array
    {
        if ($this->records === null || $recordIds === []) {
            return [];
        }

        $kompositionen = [];
        $verweislisten = [];

        if ($mitVerweislisten) {
            $typen    = $this->typesOf($relations);
            $angaben  = $this->settingsForUseSites($relations);
            // Read with the first target asked, not before — a page that never asks reads nothing more (CD-7).
            $this->geteiltVorgemerkt = array_map(static fn (Relation $kante): int => $kante->toNodeId, $relations);

            foreach ($relations as $kante) {
                if ($this->listsRecordsAsTable($kante, $typen[$kante->id] ?? null, $angaben[$kante->id] ?? [])) {
                    $verweislisten[$kante->id] = true;
                }
            }
        }

        foreach ([$relations, ...array_values($unterbau)] as $liste) {
            foreach ($liste as $kante) {
                if ($kante->kind === RelationKind::Composition && ! $kante->isSetting()) {
                    $kompositionen[$kante->id] = true;
                }
            }
        }

        $gehalten = [];
        $werte    = [];
        $knoten   = [];
        $gesehen  = array_fill_keys($recordIds, true);
        $ebene    = $recordIds;

        // ⚠️ *Eine Abfrage je Stufe für die Werte, eine für die Knoten der neuen Teile — nie eine je Teil (`CD-7`).*
        for ($stufe = 0; $stufe <= self::TIEFSTENS && $ebene !== []; $stufe++) {
            $weiter = [];

            foreach ($this->records->valuesOfMany($ebene) as $halter => $zeilen) {
                foreach ($zeilen as $zeile) {
                    $wert = $zeile->value;

                    if ((isset($kompositionen[$zeile->relationId]) || ($stufe === 0 && isset($verweislisten[$zeile->relationId])))
                        && $wert->reference !== null && $wert->referenceSpace === ReferenceSpace::Record
                    ) {
                        $gehalten[$halter][$zeile->relationId][] = [$wert->reference, $zeile->position];

                        if (! isset($gesehen[$wert->reference])) {
                            $gesehen[$wert->reference] = true;
                            $weiter[]                  = $wert->reference;
                        }

                        continue;
                    }

                    $werte[$halter][$zeile->relationId] = self::collectedValue($werte[$halter][$zeile->relationId] ?? null, $wert);
                }
            }

            foreach ($weiter === [] ? [] : $this->records->byIds($weiter) as $id => $satz) {
                $knoten[$id] = $satz->nodeId;
            }

            $ebene = $weiter;
        }

        $bauen = static function (int $halter, array $weg) use (&$bauen, $gehalten, $werte, $knoten): array {
            $aus = [];

            foreach ($gehalten[$halter] ?? [] as $kanteId => $liste) {
                usort($liste, static fn (array $a, array $b): int => $a[1] <=> $b[1]);

                foreach ($liste as [$teilId]) {
                    if (isset($weg[$teilId])) {
                        continue;
                    }

                    $aus[$kanteId][] = [
                        'id'     => $teilId,
                        'nodeId' => $knoten[$teilId] ?? 0,
                        'werte'  => $werte[$teilId] ?? [],
                        'teile'  => $bauen($teilId, $weg + [$teilId => true]),
                    ];
                }
            }

            return $aus;
        };

        $aus = [];

        foreach ($recordIds as $id) {
            $aus[$id] = $bauen($id, [$id => true]);
        }

        return $aus;
    }

    /** Ein gespeicherter Wert als Zeichen, wie er dasteht — für eine Zusammenfassung (D-758). */
    private function wordsOf(TypedValue $value): string
    {
        return (string) ($value->text ?? $value->decimal ?? $value->date ?? ($value->int === null ? '' : (string) $value->int));
    }

    /**
     * D-1715: a decimal as a person reads and types it — the site's decimal sign, at least the decimals its data element asks for
     * («2,90» for money). Read back by {@see \Taxmod\Core\Model\Type\DecimalType::valueFrom()}, which takes the comma.
     */
    private function decimalShown(TypedValue $value, ?SimpleType $type, int $minDecimals): ?string
    {
        if ($type !== SimpleType::Decimal || $value->isNothing() || $value->decimal === null) {
            return null;
        }

        $stored = $value->decimal;
        $stored = str_contains($stored, '.') ? rtrim(rtrim($stored, '0'), '.') : $stored;

        return DecimalText::shown(DecimalText::padded($stored, $minDecimals), $this->decimalSeparator);
    }

    private function convertedCharacters(
        TypedValue $value,
        array $settings,
        ?SimpleType $type,
    ): ?string {
        if ($this->converters === null || $value->isNothing() || $type === null) {
            return null;
        }

        $chosen = $settings['converter'] ?? null;
        $name   = $chosen?->value->text;

        if ($name === null || $name === '' || ! $this->converters->knows($name)) {
            return null;
        }

        $converter = $this->converters->byName($name);

        // ⚠️ *Eligibility is checked here too, not only when the name is chosen: a type can change
        // under a stored setting — an attribute repointed from `Integer` to `Text` — and running an
        // integer mapping over characters would invent a reading rather than refuse one.*
        if (! in_array($type, $converter->handles(), true)) {
            return null;
        }

        return $converter->shown($value);
    }

    /**
     * The free key an attribute uses to say **which label** its reference should show.
     *
     * ⚠️ **Free rather than reserved, and that is [D-364](90-decision-log.md)'s own ruling.** It
     * says the free-key mechanism *has a real job* — *`cols` and `rows` are free keys today and
     * correctly so … it is how one renderer draws* — and settles who writes them: **whoever writes
     * renderers, not whoever models.** A label role is the same kind of thing as `rows`: no record
     * answers *which role*, so by D-364's own test it is a setting and not an attribute, and by its
     * precedent it needs no place on the reserved list.
     *
     * ⚠️ **This is the setting [D-049](90-decision-log.md) promised and nobody had built.** It said
     * the choice of text *is a setting on the renderer naming the label role* — and the role was
     * nailed to `form` here, so no author could ask for `symbol` and a prefix could only ever read
     * `kilo` where `k` was wanted. *The owner found it by asking the one question that mattered:
     * **which field do we hang the renderer on?** The answer is the referring relation, and this is the
     * key it carries.*
     *
     * ⚠️ *[D-264](90-decision-log.md) wants a **pattern** here eventually — roles and fixed
     * characters, `symbol – form` — and a single role is its first step rather than a rival to it.*
     */
    public const LABEL_ROLE = 'label_role';

    /** Der Schlüssel, unter dem die Art einer eigenen Feldzeile als Auswahlfeld mitreist (TASK-066). */
    public const KIND_KEY = 'kind';

    /** Der Haken «ich bestätige», mit dem ein Feld mit Benutzersätzen eine Einstellung werden darf (D-699). */
    public const KIND_CONFIRM_KEY = 'kind_confirm';

    /**
     * What the referenced nodes are called, for every reference in this batch, in one query
     * **per role** that anybody asked for.
     *
     * ⚠️ **Resolved before the descent begins** (D-159). A reference is drawn as its target's
     * label (D-105) and a renderer fetches nothing, so this is the only place the labels can come
     * from — and it is one query for the whole form rather than one per row, which is what `CD-7`
     * forbids and what made the legacy parts list slow.
     *
     * ⚠️ **Keyed by *relation*, not by target, because the role belongs to the relation.** The same node
     * reached from two attributes may want `symbol` in one and `form` in the other — *a parts list
     * showing `k` and a heading showing `kilo`* — so a map keyed by target could only hold one of
     * them and would silently give the second row the first one's answer.
     *
     * ⚠️ **Grouped by role rather than asked per relation.** `CD-7` bounds this at *one query per
     * distinct role*, which is at most a handful whatever the size of the form; asking per relation
     * would be the loop again, one level down and harder to see.
     *
     * @param  list<Relation>                                          $relations
     * @param  array<int, TypedValue>                                  $values
     * @param  array<int, array<string, \Taxmod\Core\Model\ResolvedSetting>> $resolved
     * @return array<int, string>                                      Keyed by the **relation's** id.
     */
    private function namesOfReferences(array $relations, array $values, array $resolved, string $locale): array
    {
        if ($this->labels === null) {
            return [];
        }

        // Which targets each role has to answer for — the role is read off the relation that points,
        // und wo die nichts sagt, vom Ziel selbst (D-728). *Die Ziele in einem Zug geladen (`CD-7`).*
        $wanted = [];
        $ziele  = $this->gemerkteKnoten(array_values(array_filter(array_map(
            // ⚠️ *Nur Knotenverweise: ein Satzverweis (D-753) trägt eine Satz-Id, und die ist kein Knoten — gemessen, als die Nummer 1 «Root» hiess.*
            static fn (Relation $r): ?int => (($values[$r->id] ?? null)?->referenceSpace === ReferenceSpace::Node) ? $values[$r->id]->reference : null,
            $relations
        ))));
        $this->resolver?->preload(array_values($ziele));
        $vaeter = [];

        foreach ($relations as $relation) {
            $wert      = $values[$relation->id] ?? null;
            $reference = $wert?->referenceSpace === ReferenceSpace::Node ? $wert->reference : null;

            if ($reference === null) {
                continue;
            }

            $role = $this->roleOf($resolved[$relation->id] ?? [], $ziele[$reference] ?? null);

            $wanted[$role->value][$reference][] = $relation->id;

            // ⚠️ *«schalter für Vater» (D-734): der Vater wird in derselben Rolle mitgeholt, in einem Zug.*
            $vater = ($ziele[$reference] ?? null)?->parentNodeId;

            if ($vater !== null && (($resolved[$relation->id][\Taxmod\Core\Renderer\ReferenceRenderer::WITH_PARENT] ?? null)?->value->asBool() ?? false)) {
                $vaeter[$relation->id] = $vater;
                $wanted[$role->value][$vater][] = -$relation->id;
            }
        }

        $names      = [];
        $vaterNamen = [];

        foreach ($wanted as $role => $targets) {
            $resolvedNames = $this->labels->forNodes(
                array_values($this->gemerkteKnoten(array_keys($targets))),
                SeededRole::from($role),
                $locale
            );

            foreach ($targets as $target => $relationIds) {
                foreach ($relationIds as $relationId) {
                    // ⚠️ Absent stays absent: a dangling reference is drawn as a marked fault
                    // rather than as its id (D-363), and that decision is the renderer's to make.
                    if ($relationId < 0) {
                        $vaterNamen[-$relationId] = $resolvedNames[$target] ?? null;
                    } elseif (isset($resolvedNames[$target])) {
                        $names[$relationId] = $resolvedNames[$target];
                    }
                }
            }
        }

        foreach ($vaeter as $relationId => $vater) {
            if (isset($names[$relationId]) && ($vaterNamen[$relationId] ?? null) !== null) {
                $names[$relationId] = $vaterNamen[$relationId] . ' ' . $names[$relationId];
            }
        }

        return $names;
    }

    /**
     * Die Hilfe je Feld — **die Beschriftung in der Rolle `help` am Ziel der Kante**.
     *
     * ⚠️ **[D-662](../../../docs/NewConcept/90-decision-log.md), sein Wort:** *«überall dort, wo help
     * label ist, sollte auch ein kleines Fragezeichen hinter dem Feld stehen.»*
     *
     * ⚠️ **Am **Ziel** und nicht an der Kante, weil dort auch die sichtbare Beschriftung herkommt.**
     * *{@see self::namesOfReferences()} und {@see self::fieldRowsFor()} holen den Namen eines Feldes
     * genauso — als Beschriftung des Knotens, auf den es zeigt. **Die Hilfe folgt der Beschriftung**,
     * sonst erklärte das Fragezeichen etwas anderes, als daneben steht.*
     *
     * ⚠️ *Zwei Abfragen für die ganze Zeile und keine je Feld (`CD-7`,
     * [D-159](../../../docs/NewConcept/90-decision-log.md)) — dieselbe Form wie die Nachbarn darüber.*
     *
     * @param  list<Relation>     $relations
     * @return array<int, string> Nach Kanten-Id; **fehlt**, wo keine Hilfe geschrieben ist.
     */
    private function hintsOfFields(array $relations, string $locale): array
    {
        if ($this->labels === null || $relations === []) {
            return [];
        }

        $targets = $this->gemerkteKnoten(array_map(static fn (Relation $e): int => $e->toNodeId, $relations));
        $hilfen  = $this->labels->helpFor(array_values($targets), $locale);
        // ⚠️ *Die Hilfe am Feld selbst geht vor (D-1524) — der Knoten, auf den es zeigt, ist nur der Rückfall.*
        $eigene  = $this->labels->helpForFields(array_map(static fn (Relation $e): int => $e->id, $relations), $locale);

        $found = [];

        foreach ($relations as $relation) {
            $text = $eigene[$relation->id] ?? $hilfen[$relation->toNodeId] ?? '';

            if ($text !== '') {
                $found[$relation->id] = $text;
            }
        }

        return $found;
    }

    /**
     * Which label role this relation asked for, or the ordinary one.
     *
     * ⚠️ **An unknown role falls back rather than throwing.** The set is seeded
     * ([D-196](90-decision-log.md)) and a typo, an import or a pack could name something outside it;
     * refusing to draw the whole form over one misspelt setting would be the wrong trade. *It is
     * still visible as wrong, because the text that appears is the `form` label and not the one the
     * author meant.*
     *
     * @param array<string, \Taxmod\Core\Model\ResolvedSetting> $settings
     */
    /**
     * Welche Namensrolle diese Verwendungsstelle zeichnet.
     *
     * ⚠️ **Von aussen fragbar, damit eine Randpruefung das Verhalten festnageln kann** — *und es ist
     * eine echte Frage, die auch ein Schirm stellen darf: «welchen der Namen zeigt dieses Feld».*
     *
     * ⚠️ *Sie geht denselben Weg wie das Zeichnen, einschliesslich der neuen Quelle
     * ([D-529](../../../docs/NewConcept/90-decision-log.md)) — eine Pruefung, die einen kuerzeren Weg
     * nimmt, prueft etwas anderes als das, was der Benutzer sieht.*
     */
    public function labelRoleFor(Relation $relation): SeededRole
    {
        return $this->roleOf($this->settingsForUseSites([$relation])[$relation->id] ?? []);
    }

    /**
     * Was die **Kante selbst** über sich sagt — heute genau die Multiplizität.
     *
     * ⚠️ **Das ist der Rest der alten Auflösungskette** ([D-579](../../../docs/NewConcept/90-decision-log.md)).
     * *Vor dem Streichen der `settings`-Tabelle las diese Stelle deren Zeilen und legte die
     * Spalte darüber. **Gemessen trug die Tabelle zuletzt 13 Zeilen**, und was daraus noch gelesen
     * wurde, war `label_role` an drei Kanten — der Verlust, den [D-579](../../../docs/NewConcept/90-decision-log.md)
     * benannt und in Kauf genommen hat. Alles andere kommt aus dem Datensatz
     * ({@see self::withModelValues()}) und gewann schon vorher.*
     *
     * ⚠️ *Die Spalte `multiplicity` ist `NOT NULL` seit [D-528](../../../docs/NewConcept/90-decision-log.md) —
     * es gibt kein «sagt nichts» mehr, darum steht hier keine Bedingung.*
     *
     * @param  list<Relation>                            $relations
     * @return array<int, array<string, ResolvedSetting>> Nach Kanten-Id.
     */
    /**
     * Die Angaben eines **Knotens**, über dieselbe Naht wie die einer Verwendungsstelle.
     *
     * ⚠️ *Das Gegenstück zu {@see self::settingsForUseSites()} und aus demselben Grund öffentlich:
     * **eine Stelle im Kern beantwortet die Frage.** Vor [D-579](../../../docs/NewConcept/90-decision-log.md)
     * fragten Randprüfungen die `settings`-Tabelle direkt und bekamen eine zweite, plausible
     * Antwort.*
     *
     * @return array<string, ResolvedSetting>
     */
    public function settingsForNode(Node $node): array
    {
        // ⚠️ **Auch die Angaben des geltenden Renderers** ([D-684](../../../docs/NewConcept/90-decision-log.md)).
        // *Der Name sagt «was an diesem Knoten gilt», und `with_label`, `label_role` und
        // `orientation` gelten dort ebenso — sie stehen nur an einer anderen Kette
        // ({@see self::withRendererValues()}, dieselbe Naht, aus der auch gezeichnet wird).*
        //
        // ⚠️ **Was das Fehlen gekostet hat:** *der Schreiber vergleicht mit dieser Auskunft, ob eine
        // Angabe schon so dasteht ([D-609](../../../docs/NewConcept/90-decision-log.md)). **Ohne die
        // Renderer-Angaben fand er nie einen Vergleichswert**, und jedes Speichern legte am Kind eine
        // eigene Zeile an — aus «geerbt» wurde still «hier gesetzt» (`INF-076`).*
        return $this->withRendererValues($node);
    }

    private function vonDenKnoten(array $nodes): array
    {
        $aus = [];

        // ⚠️ *Alle Knoten in einem Zug vorladen — sonst fragt `forNode()` je Knoten einzeln: gemessen ~320 Abfragen je Seite ([D-814](../../../docs/NewConcept/90-decision-log.md)).*
        $this->resolver?->preload(array_values($nodes));

        foreach ($nodes as $node) {
            $aus[$node->id] = $this->withModelValues([], $node);
        }

        return $aus;
    }

    private function vonDenKanten(array $relations): array
    {
        $aus = [];

        foreach ($relations as $relation) {
            // ⚠️ **Zwei Spalten der Kante, als Angaben gereicht** ([D-713](90-decision-log.md),
            // [D-714](90-decision-log.md)): *keine Einstellungen, aber die Feldzeile zeichnet sie
            // neben den Einstellungen, und ein Renderer fragt `read_only` unter diesem Namen
            // ({@see RenderContext::mayEdit()}). Die Spalte ist die Wahrheit, die Angabe ihr Abbild.*
            $aus[$relation->id] = [
                EdgeColumn::MULTIPLICITY => new ResolvedSetting(
                    EdgeColumn::MULTIPLICITY,
                    TypedValue::ofText($relation->multiplicity->value),
                    $relation->id,
                    true
                ),
                EdgeColumn::READ_ONLY => new ResolvedSetting(
                    EdgeColumn::READ_ONLY,
                    TypedValue::ofBool($relation->readOnly),
                    $relation->id,
                    true
                ),
                EdgeColumn::UNIQUE => new ResolvedSetting(
                    EdgeColumn::UNIQUE,
                    TypedValue::ofBool($relation->unique),
                    $relation->id,
                    true
                ),
            ];
        }

        return $aus;
    }

    /**
     * Der Name eines Ziels in einer Rolle — mit dem Namen des Vaters davor, wo `with_parent` gilt (D-734).
     *
     * @param array<string, ResolvedSetting> $settings
     */
    private function nameWithParent(Node $ziel, SeededRole $role, string $locale, array $settings): string
    {
        $vater  = $ziel->parentNodeId === null ? null : $this->gemerkterKnoten($ziel->parentNodeId);
        $knoten = $vater === null ? [$ziel] : [$ziel, $vater];
        $namen  = $this->labels?->forNodes($knoten, $role, $locale) ?? [];
        $eigen  = $namen[$ziel->id] ?? $ziel->name;

        if ($vater === null || ! (($settings[\Taxmod\Core\Renderer\ReferenceRenderer::WITH_PARENT] ?? null)?->value->asBool() ?? false)) {
            return $eigen;
        }

        return ($namen[$vater->id] ?? $vater->name) . ' ' . $eigen;
    }

    /**
     * Die Rolle, in der ein Verweis beschriftet wird.
     *
     * ⚠️ *Seit dem Einstellungsmodell (D-712) ist `label_role` ein **Verweis** auf den Rollenknoten, dessen Name das
     * Wort der Rolle ist — hier stand nur `->text`, und jede gewählte Rolle las sich als «keine».* ⚠️ **Und die
     * Konstante sagt selbst, welches Label sie zeigt** ([D-728](../../../docs/NewConcept/90-decision-log.md), sein
     * Wort: «einfacher wäre im typ»): *sagt die Stelle nichts, gilt, was am Ziel steht; sonst die Formularrolle.*
     */
    private function roleOf(array $settings, ?Node $ziel = null): SeededRole
    {
        $wahl  = ($settings[self::LABEL_ROLE] ?? null)?->value;
        $asked = $wahl?->text ?? ($wahl?->reference === null ? null : $this->gemerkterKnoten($wahl->reference)?->name);

        if ($asked === null && $ziel !== null && $this->resolver !== null) {
            return $this->roleOf($this->resolver->forNode($ziel));
        }

        return $asked === null ? SeededRole::Form : (SeededRole::tryFrom($asked) ?? SeededRole::Form);
    }

    /**
     * Draw every attribute of a record.
     *
     * @param  list<Relation>         $relations       The attributes, in the order they are shown.
     * @param  array<int, TypedValue> $values      What the record holds, keyed by relation id. A
     *                                             missing key is *not answered* (D-232).
     * @param  string                 $fieldPrefix Form fields become `prefix[relation id]`. Keyed by
     *                                             the relation and never by position: a checkbox that
     *                                             does not submit when unticked would shift every
     *                                             later field onto the wrong attribute.
     * @return list<RenderedField>
     */
    public function fieldsFor(
        array $relations,
        array $values,
        Purpose $purpose,
        string $fieldPrefix = '',
        string $locale = '',
        Level $level = Level::Admin,
        bool $editable = true,
        /**
         * ⚠️ *Das Formular, in das die Bedienung gehört, wenn sie **ausserhalb** von ihm steht. Eine
         * Tabellenzeile ist ein `<tr>`, und ein Formular darf keine Zellen umschliessen — dieselbe
         * Regel, die {@see FieldRowRenderer::formFor()} beschreibt und die zweimal Bedienelemente
         * stumm gemacht hat.*
         */
        string $formId = '',
        /**
         * ⚠️ **Die Bremse des Abstiegs.** *Ein Feld kann auf einen Knoten zeigen, dessen Feld wieder
         * hierher zeigt — dann liefe der Gang endlos. **Drei Stufen**, weil `Kontakt → Adresse → Text`
         * zwei braucht und die dritte Luft ist; tiefer wird nicht gezeichnet, sondern der gewöhnliche
         * Renderer genommen, damit sichtbar bleibt, dass dort etwas ist.*
         */
        int $tiefe = 0,
        /**
         * ⚠️ **Der Unterbau, **vor** dem Abstieg geladen** ([D-159](../../../docs/NewConcept/90-decision-log.md):
         * *«the descent has two inputs, both loaded before it starts»*).
         *
         * ⚠️ **Und das ist keine Formalie: mein erster Entwurf hat es falsch gemacht.** *Er hätte je
         * zusammengesetztem Feld die Kanten des Ziels nachgeladen — «a descent that fetches per relation is
         * N+1 by construction», sagt dieselbe Entscheidung. **Jetzt eine Abfrage je Stufe**, nicht eine
         * je Feld: drei Stufen sind drei Abfragen, egal wie breit das Modell ist.*
         *
         * @var array<int, list<Relation>> Knoten-Id => seine Feldkanten.
         */
        array $unterbau = [],
        /**
         * ⚠️ **Wo der Abstieg schon war — gegen die Selbstbezüglichkeit.**
         *
         * ⚠️ *Der Eigentümer hat es auf der Seite von `DisplayOption` gesehen: `render` und `converter`
         * standen **doppelt** in jedem Datensatz. Der Grund steht schon im Konzept — `DisplayOption`
         * erbt `Display Option` **mit sich selbst als Ziel**, die Lage, die
         * [D-503](../../../docs/NewConcept/90-decision-log.md) verbietet und
         * [OQ-133](../../../docs/NewConcept/91-open-questions.md) verfolgt. **Der Abstieg hat sie nicht
         * verursacht, er hat sie sichtbar gemacht.***
         *
         * ⚠️ *Die Tiefenbremse allein reicht nicht: sie hätte dreimal dasselbe gezeigt statt endlos.
         * **Ein Ziel, in dem der Lauf schon war, wird nicht wieder aufgeklappt.***
         *
         * @var array<int, true> Knoten-Ids, die auf diesem Weg schon besucht wurden.
         */
        array $gesehen = [],
        /**
         * ⚠️ **Die Teile je Trägerkante — der Grund, warum in der Wertspalte nichts stand.**
         *
         * ⚠️ *Der Eigentümer: «auch bezweifle ich, dass dies Datensätze sind, die wir hier sehen». **Er
         * hatte recht:** gezeichnet wurden die **Kanten** des Teils, und kein einziger seiner
         * Kanten-Datensätze wurde gelesen. Gemessen an `Passiv`: im Teil steht `render = form`, der
         * Auswahlkasten zeigte nichts.*
         *
         * ⚠️ *Eine **Liste** je Kante, weil eine Einstellung mehrere Teile haben kann
         * ([D-548](../../../docs/NewConcept/90-decision-log.md), für das Farbschema) — und **ein Teil
         * ist eine Zeile** ([D-546](../../../docs/NewConcept/90-decision-log.md)).*
         *
         * @var array<int, list<array{id: int, werte: array<int, TypedValue>}>>
         */
        array $parts = [],
        /**
         * ⚠️ *Der Knoten, dessen Angaben hier gezeichnet werden — gebraucht für **eine** Frage: welche
         * Renderer er verträgt ([Zeile 92](../../../docs/NewConcept/97-implementation-plan.md#the-working-list)).
         * `0` heisst «unbekannt», und dann wird nichts eingeschränkt.*
         */
        int $forNode = 0,
        /**
         * Nur eine Einstellungskante steigt in ihr Ziel ab -- der Rest bleibt beim Verweis stehen.
         *
         * WICHTIG: Fuer die Wertspalte der Feldtabelle, nicht fuer die Vorschau. Auf sein Wort:
         * "Felder sind nur fuer Settings-Relation sichtbar" -- ein gewoehnliches Feld auf eine
         * Komposition (z.B. eine Adresse) zeigte dort deren eigene Glieder als Eingabezeilen, wo
         * nur der **Typ** definiert wird und niemand einen Datensatz ausfuellt. Die Vorschau
         * ([D-159](../../../docs/NewConcept/90-decision-log.md), "Renderkette geht durch ein
         * zusammengesetztes Feld") braucht den vollen Abstieg weiterhin und laesst dies auf
         * Vorgabe stehen.
         */
        bool $onlySettingParts = false,
        /** Der Satz, dessen Werte hier stehen — ein Sprung-Feld setzt ihn als Filterwert ein (D-769). `0` heisst «kein Satz», dann zeichnet ein Sprung nichts. */
        int $recordId = 0,
        /** @var array<int, list<int>> Je Feld die erlaubten Knoten seines Wählers — gesetzt vom Teil, der die Felder trägt (D-783). Fehlt ein Feld, gilt alles. */
        array $allowedChoices = [],
        /** @var array<int, TypedValue> Die Werte des Satzes, der diesen Teil hält — die Vorbelegung eines Filters liest auch dort (D-791 Schritt 3). */
        array $ownerValues = [],
        /** Ob der Komplex-Renderer diese Felder auslegt — dann wird eine Verweisliste zur Tabelle ihrer Sätze (D-937, {@see self::listsRecordsAsTable()}). */
        bool $recordListsAsTables = false,
        /** D-1715: the fewest decimals a decimal here shows — the part's data element says it («Geldbetrag» 2), 0 is as stored. */
        int $minDecimals = 0,
    ): array {
        if ($relations === []) {
            return [];
        }

        $this->primeMedia($values, $recordId);

        // D-1715: the record of a data element itself — its preview, its row in the list of records — shows the decimals it asks for,
        // as the summary and a part below an owner do (Earth r43: «1,1 €» there). 0 stays as stored.
        if ($minDecimals === 0 && $forNode > 0 && $this->resolver !== null && ($eigener = $this->gemerkterKnoten($forNode)) !== null) {
            $minDecimals = $this->resolver->minDecimalsOf($eigener);
        }

        // ⚠️ **The abort, and it is the descent's job rather than a renderer's**
        // ([D-450](90-decision-log.md), [D-452](90-decision-log.md), [D-457](90-decision-log.md)): a
        // hidden placement is not drawn and **not enumerated**. *Before, a renderer returned an empty
        // string — which means it had already been asked, and for a composed value its members had
        // already been drawn and thrown away.*
        //
        // ⚠️ **The relation's `hide`, and deliberately not the target node's.** *That distinction is what
        // keeps [D-426](90-decision-log.md)'s fix: as a setting, `hide` on a **type** reached every
        // field of that type and blanked them all — measured twice. A field is one **placement** of a
        // type, so hiding the type must not hide the fields that point at it. **A node's own `hide`
        // stops the walk where the walk enters the node** — the tree, and a composed value's members —
        // not where something merely points at it.* Recorded as [OQ-118](91-open-questions.md), because
        // the concept says «render no further» and does not say which walk.
        $relations = array_values(array_filter($relations, static fn (Relation $relation): bool => ! $relation->hide));

        if ($relations === []) {
            return [];
        }

        // ⚠️ *Hier stand für einen Augenblick eine Sortierung «Einstellungen hinten» — und sie war an
        // der falschen Stelle: der **Behälter** legt aus, nicht der Zeichenlauf
        // ([D-366](../../../docs/NewConcept/90-decision-log.md)), und {@see FormRenderer::groupOf()} hat
        // die Gruppen dafür. **Gemessen: der Form-Renderer sortierte danach wieder nach `position` und
        // machte sie zunichte** — zwei Stellen für eine Reihenfolge, und die zweite gewann.*
        $types    = $this->typesOf($relations);
        $resolved = $this->settingsForUseSites($relations);
        $names    = $this->namesOfReferences($relations, $values, $resolved, $locale);
        // ⚠️ *Dieselbe Naht, ein anderes fremdes System: `refersTo` heisst «wie heisst das, worauf
        // dieser Wert zeigt» ([D-649](../../../docs/NewConcept/90-decision-log.md)).*
        $userNames = $this->namesOfUsers($relations, $values, $types);
        // ⚠️ *Die Hilfen der Zeile, in **einem** Zug (`CD-7`) — [D-662](../../../docs/NewConcept/90-decision-log.md).*
        $hilfen   = $this->hintsOfFields($relations, $locale);
        $wahl     = $this->optionsFor($relations);
        // ⚠️ *Die Zusammenfassungen verwiesener Sätze, für alle Verweise dieses Blocks in einer Abfrage (D-753, D-363).*
        $mehrfach = [];

        // ⚠️ *Ein mehrfacher Verweis trägt mehrere Sätze; die Werte-Liste des Satzes nennt alle, die Einzelwerte nur einen (D-859).*
        if ($recordId !== 0 && $this->records !== null) {
            $vielfach = [];

            foreach ($relations as $relation) {
                if (! $relation->isSetting() && $relation->multiplicity->allowsMany()) {
                    $vielfach[$relation->id] = true;
                }
            }

            foreach ($vielfach === [] ? [] : $this->werteJeSatz($recordId) as $zeile) {
                if (isset($vielfach[$zeile->relationId]) && $zeile->value->referenceSpace === ReferenceSpace::Record && $zeile->value->reference !== null) {
                    $mehrfach[$zeile->relationId][] = $zeile->value->reference;
                }
            }
        }

        $saetze   = $this->summariesOf($relations, $values, $resolved, $purpose, $types, $ownerValues, $mehrfach);
        // ⚠️ *Text aus Textschritten, für alle Felder dieses Blocks in einem Zug ([D-1641](../../../docs/NewConcept/90-decision-log.md), `CD-7`).*
        $gebildet = $recordId !== 0 ? $this->gebildeteTexte($relations, $values) : [];
        $festDurchWahl = $recordId > 0 && $purpose === Purpose::Edit && $editable ? $this->festDurchWahl($recordId) : [];
        // D-1909: the fields here that follow another field's chosen node — their setting stands at the use site.
        $folgend = [];

        foreach ($recordId > 0 && $purpose === Purpose::Edit && $editable ? $relations : [] as $eine) {
            // ⚠️ *Resolved for the screen the setting reads as the field's name; the field itself comes from the resolver.*
            $ziel   = isset($resolved[$eine->id][LivePresets::FOLLOWS]) ? $this->gemerkterKnoten($eine->toNodeId) : null;
            $quelle = $ziel === null ? null : $this->resolver?->relationAt($ziel, LivePresets::FOLLOWS, $eine);

            if ($quelle !== null) {
                $folgend[$eine->id] = $quelle;
            }
        }
        $fields   = [];
        // ⚠️ *Ein Verweis auf einen Satz mit Farbwert zeigt dessen Kästchen ([D-1635](../../../docs/NewConcept/90-decision-log.md)) — aus den schon gelesenen Sätzen.*
        $farbeJeSatz = $this->farbwerteDerSaetze(array_merge(
            ...array_map(static fn (array $angebot): array => array_keys($angebot), array_values($saetze['angebot'] ?? [])),
            ...array_values($mehrfach),
            ...[array_values(array_filter(array_map(static fn (TypedValue $v): int => $v->referenceSpace === ReferenceSpace::Record ? (int) $v->reference : 0, $values)))]
        ));
        // D-1643: the colour rings of a unit value whose node chose them, with the tolerance of this record — only where it is shown.
        $ringeJeSatz = $purpose === Purpose::Display && $recordId !== 0 ? $this->colourBandsOf($relations, $values) : [];
        // D-1771: a unit value sorts by its value in the reference unit of its quantity — only where it is shown.
        $bezugJeSatz = $purpose === Purpose::Display && $recordId !== 0 ? $this->referenceValuesOf($this->unitValuePartsIn($relations, $values)) : [];
        // ⚠️ *Ein Medienfeld mit Beschriftungsfeld zeigt die Beschriftung als Linktext (D-856); angezeigt steht die Beschriftung dann nicht
        // noch einmal daneben.*
        $beschriftet     = $this->captionFieldsOf($relations, $types);
        $alsBeschriftung = array_flip(array_values($beschriftet));

        // ⚠️ *Einmal, ganz oben, in einer festen Zahl von Abfragen — und danach rührt der Abstieg die
        // Datenbank nicht mehr an.*
        if ($tiefe === 0 && $unterbau === []) {
            $unterbau = $this->subgraph($relations, self::TIEFSTENS);
        }

        foreach ($relations as $relation) {
            if ($purpose === Purpose::Display && isset($alsBeschriftung[$relation->id])) {
                continue;
            }

            $type     = $types[$relation->id] ?? null;
            // ⚠️ **Hier kommen die Werte des gewählten Renderers ausdrücklich *nicht* dazu, und der
            // Grund ist gemessen** ({@see self::withRendererValues()} tut es für den Behälter).
            // *Am Satz von `slider` steht `converter = hexadecimal`, am Satz von `checkbox` auch.
            // Liesse man den Satz des Renderers auch am Feld gelten, stünde **jede** Ganzzahl mit
            // Schieber als Hexzahl da — `einstellungen-check` sagt genau das («die 12 steht als 12 da»).
            // **Ob eine Abbildung eine Eigenschaft des Renderers ist oder des Feldes, ist nicht
            // entschieden** und steht als Frage im Eingangsblatt (`PR-4`); bis dahin bleibt sie da,
            // wo sie heute wirkt.*
            $settings = $this->withModelValues($resolved[$relation->id] ?? [], $relation);

            // ⚠️ *Für Leser ausgeblendet (Stefan 05.12.2026): das Feld fällt im Beitrag weg wie ein verstecktes — Zeile, Spalte, alles.*
            if ($purpose === Purpose::Display && $level === Level::FrontEnd
                && (($settings[Level::HIDE_FOR_READERS] ?? null)?->value->asBool() ?? false) === true) {
                continue;
            }

            $renderer = $this->renderers->chosenFor($relation, $settings, $purpose, $type);

            // ⚠️ **Ein Verweis auf einen Satz zeigt seine Zusammenfassung von selbst** ([D-753](../../../docs/NewConcept/90-decision-log.md),
            // berichtigt): *sein Wort: «an der Kante bin ich mir unsicher, ob wir einen Renderer brauchen, aber da es kein simpler
            // Datentyp ist, muss eine Zusammenfassung gezeigt werden». Der Knoten behält seinen Behälter; die Kante braucht keine Wahl.*
            // ⚠️ **Eine Verweisliste unter dem Komplex-Renderer ist eine Tabelle ihrer Sätze** (D-937, D-758) — *nur auf der ersten Stufe
            // (tiefer steht die Zusammenfassung), nur wo das Ziel Felder hat und nicht der gezeichnete Knoten selbst ist.*
            $verweisTabelle = $recordListsAsTables && $tiefe === 0
                && ! isset($gesehen[$relation->toNodeId])
                && array_filter($unterbau[$relation->toNodeId] ?? [], static fn (Relation $innen): bool => ! $innen->hide && ! $innen->isSetting()) !== []
                && $this->listsRecordsAsTable($relation, $type, $resolved[$relation->id] ?? []);

            $alsZusammenfassung = ! $verweisTabelle && $this->drawsAsSummary($relation, $type, $resolved[$relation->id] ?? []);

            if ($alsZusammenfassung) {
                $renderer = $this->renderers->byName(SummaryRenderer::NAME);
            }

            // ⚠️ **[D-540](../../../docs/NewConcept/90-decision-log.md), und die Regel ist seine:**
            // *«ein Feld ist eine **Auswahl**, wenn sein Ziel sichtbare, unmarkierte Kinder hat».*
            //
            // ⚠️ **Nur wenn niemand einen Renderer genannt hat.** *Eine gesetzte Einstellung ist eine
            // Aussage einer Person und schlägt eine Regel; sonst wäre die Einstellung eine Anzeige
            // ohne Wirkung.*
            //
            // ⚠️ **Und nur beim Bearbeiten.** *Beim Anzeigen ist eine Auswahl ein Wort, und das kann
            // der Verweis-Renderer besser — ein ausgegrautes `<select>` wäre eine Bedienung, die
            // keine ist.*
            //
            // ⚠️ *Gemessen, wie es vorher aussah: `label_role` und `orientation` standen als nacktes
            // Textfeld mit `taxmod-no-renderer` da, obwohl ihre fünf beziehungsweise zwei
            // Möglichkeiten längst als Kinder im Modell stehen.*
            $gewaehlt = $values[$relation->id] ?? null;

            // ⚠️ **Ein gespeicherter Satzverweis zeigt seine Zusammenfassung, was auch immer das Ziel ist** (D-753). *Sein Befund:
            // «warum sieht das anders aus als summary bei Hersteller» — der Nachfolger zeigt auf «Software», das Kinder hat, und ist
            // darum nach D-540 eine Knotenauswahl; der Satz darin wurde als Nummer gezeichnet. Der Raum des Wertes entscheidet die Anzeige.*
            // ⚠️ *Nicht an einer Komposition: dort zeigt der Verweis auf den eigenen Teil, und der wird gezeichnet, nicht zusammengefasst (D-577).*
            // ⚠️ *Ausser beim Anzeigen eines Einheitenwerts: dort ist sein Name der Wert, «3,3 … 5 V» statt der nackten Teile «3.3 5 V»
            // (D-1215, sein Wort: «bei der versogungspannung ist nur 3.3 5v zu sehen das ist unschön»).*
            $satzverweis = ! $verweisTabelle && $gewaehlt?->referenceSpace === ReferenceSpace::Record
                && ($relation->kind !== RelationKind::Composition || ($purpose === Purpose::Display && $this->gemerkterKnoten($relation->toNodeId)?->klasse === \Taxmod\Core\Model\NodeClass\UnitValue::class));

            if ($satzverweis && ! $renderer instanceof SummaryRenderer) {
                $renderer = $this->renderers->byName(SummaryRenderer::NAME);
            }

            // ⚠️ *Wer Sätze anbietet, ist keine Knotenauswahl — sonst schlüge die Kinderregel (D-540) die Satzauswahl wieder.*
            $istWahl = $purpose === Purpose::Edit && $type === SimpleType::NodeRef && ! $satzverweis && ! $alsZusammenfassung && ! $verweisTabelle;

            // ⚠️ **Ein Weg wird gerechnet, nicht gelesen, und ist nie eingebbar** ([D-751](../../../docs/NewConcept/90-decision-log.md)).
            // *Was im Satz steht, zählt nicht; die Kette der Namen vom erklärenden Vater bis hierher ist der Wert.*
            if ($type === SimpleType::Path) {
                $gewaehlt = $this->pathValueFor($relation, $forNode, $settings);
                $settings[EdgeColumn::READ_ONLY] = new ResolvedSetting(EdgeColumn::READ_ONLY, TypedValue::ofBool(true), $relation->id, true);
            }

            // ⚠️ **Eine Zusammenfassung wird geschrieben, nicht eingegeben** ([D-885](../../../docs/NewConcept/90-decision-log.md)).
            // *Sie steht im Satz wie jeder andere Wert — gelesen wird sie von dort —, aber die Maske bietet sie nicht zum Tippen an.*
            // ⚠️ *Dasselbe gilt für ein Textfeld, an dem **hier** steht, woraus es sich zusammensetzt ([D-888](../../../docs/NewConcept/90-decision-log.md),
            // sein Wort: «bezeichnung sollte eigentlich abgeleitet sein somit readonly für den benutzer»): die Bezeichnung eines Bauteils
            // kommt aus seinen Werten, und was gerechnet wird, tippt niemand.*
            // ⚠️ *Die Filterzeile ist Satz 0 und bleibt tippbar — gerade nach einem gerechneten Feld will er suchen (D-885).*
            $gerechnet = $recordId !== 0 && ($type === SimpleType::Summary || $this->zusammengesetztHier($relation, $forNode));

            if ($gerechnet) {
                $settings[EdgeColumn::READ_ONLY] = new ResolvedSetting(EdgeColumn::READ_ONLY, TypedValue::ofBool(true), $relation->id, true);
            }

            // D-1909 (Polzahl aus der Bauform): what the chosen node fixes is shown, never typed.
            if (isset($festDurchWahl[$relation->id])) {
                $settings[EdgeColumn::READ_ONLY] = new ResolvedSetting(EdgeColumn::READ_ONLY, TypedValue::ofBool(true), $relation->id, true);
            }

            // ⚠️ **Ein Sprung wird gerechnet, nicht gelesen, und ist nie eingebbar** ([D-769](../../../docs/NewConcept/90-decision-log.md)).
            if ($type === SimpleType::Jump) {
                $gewaehlt = $this->jumpValueFor($relation, $settings, $values, $recordId);
                $settings[EdgeColumn::READ_ONLY] = new ResolvedSetting(EdgeColumn::READ_ONLY, TypedValue::ofBool(true), $relation->id, true);
            }

            // ⚠️ **Ein Text aus Textschritten wird gebildet, nicht gelesen, und ist nie eingebbar** ([D-1641](../../../docs/NewConcept/90-decision-log.md)).
            // *Was im Satz steht, zählt nicht — gespeichert wird er nie (keine doppelte Tatsache).*
            if (array_key_exists($relation->id, $gebildet)) {
                $gewaehlt = $gebildet[$relation->id] === null ? TypedValue::nothing() : TypedValue::ofText($gebildet[$relation->id]);
                $settings[EdgeColumn::READ_ONLY] = new ResolvedSetting(EdgeColumn::READ_ONLY, TypedValue::ofBool(true), $relation->id, true);
            }

            $moeglich = $wahl[$relation->id] ?? [];

            // D-1379: the record's group narrows a choice to its branches and may preset one.
            if ($istWahl && $forNode > 0 && $moeglich !== []) {
                [$zweige, $vorgabe] = $this->wahlDerGruppe($forNode, $relation);

                if ($zweige !== []) {
                    $moeglich = $this->unterZweigen($zweige);
                    $allowedChoices[$relation->id] = array_map('intval', array_keys($moeglich));
                }

                if ($purpose === Purpose::Edit && ($gewaehlt === null || $gewaehlt->isNothing()) && $vorgabe !== null && isset($moeglich[$vorgabe])) {
                    $gewaehlt = TypedValue::ofReference($vorgabe);
                }
            }

            // D-1909: the node chosen in the field this one follows allows only some values — only those are offered.
            if ($istWahl && $moeglich !== [] && isset($folgend[$relation->id]) && $this->records !== null) {
                $erlaubt = array_values(array_filter(array_map(
                    static fn (TypedValue $one): ?int => $one->referenceSpace === ReferenceSpace::Node ? $one->reference : null,
                    $this->records->allowedByChoiceOf($recordId, $relation->id)
                )));

                if ($erlaubt !== []) {
                    $moeglich = array_intersect_key($moeglich, array_flip($erlaubt));
                    $allowedChoices[$relation->id] = array_map('intval', array_keys($moeglich));
                }
            }

            // ⚠️ **Für den Renderer sagt die Registratur, was es gibt — nicht der Baum**
            // ([D-603](../../../docs/NewConcept/90-decision-log.md)): *«wofür ein Konverter oder ein
            // Renderer taugt, bleibt im Kode — `handles()` an der Klasse»*, und `eligibleFor()`
            // verengt auf den Typ, **am Knoten der Knoten selbst**.
            //
            // ⚠️ **Warum die Kinderregel hier nicht mehr trägt** ([D-644](../../../docs/NewConcept/90-decision-log.md)):
            // *[D-540](../../../docs/NewConcept/90-decision-log.md) sammelt die Kinder des Kantenziels
            // und sah früher durch **markierte** Knoten hindurch ([D-544](../../../docs/NewConcept/90-decision-log.md)).
            // Mit dem Fall der Marke wurde der Zwischenknoten `render with label` selbst eine
            // Möglichkeit statt eines Durchgangs — **gemessen verschwanden `form`, `table`, `compact`,
            // `chooser-inline` und `chooser-dialog` aus der Wahl**, und der eigene Renderer-Block war
            // der letzte Weg zu ihnen. *`reference` gehört zwar auch unter den Zwischenknoten, war aber
            // nie darunter: er zeichnet nur zum Anzeigen.*
            //
            // ⚠️ **Und die naheliegende Ersatzregel ist gemessen falsch:** *«ein Knoten mit Kindern ist
            // ein Durchgang» machte `Base units` von 2 auf 14 wählbare Werte und `Electronic Parts`
            // von 2 auf 4 — man könnte `With prefix` und `Passiv` nicht mehr wählen.*
            //
            // ⚠️ *Keine Sonderregel für **einen Knoten**: gefragt wird der Einstellungsschlüssel
            // `renderer`, nicht ein Name und nicht ein Ast (`CD · Prohibited`). Ein Knoten, der unter
            // `Renderer` hängt, aber in der Registratur fehlt, ist damit keine Möglichkeit.*
            //
            // ⚠️ **Seit [D-647](../../../docs/NewConcept/90-decision-log.md) liegt die Logik in einer
            // Klasse und nicht mehr hier verteilt** ({@see RendererChoiceRenderer}). *Hier steht nur
            // noch, **dass** diese Zeile die Renderer-Wahl ist; **was** sie anbietet und **was**
            // darin vorausgewählt steht, beantwortet der Wähler selbst.*

            // ⚠️ **Die Wahl wird gebaut und nicht stückweise ausgerechnet** ({@see Choice}). *Der
            // Eigentümer hat den Grund benannt: «von der Multiplizität zum Choice ist ein Weg … und es
            // kann sein, dass du den mehrfach erfindest». **Gemessen stand der Weg viermal**, und ein
            // Kerntest zählt jetzt nach, dass er einmal steht.*
            $dieWahl = Choice::atUseSite(
                $relation->multiplicity,
                $istWahl ? $moeglich : [],
                $gewaehlt,
                $editable
            );

            // ⚠️ **Ein gespeicherter Verweis ist immer ein Eintrag, auch wenn er heute nicht angeboten
            // würde** ([D-360](../../../docs/NewConcept/90-decision-log.md)).
            //
            // ⚠️ **Ohne das versteckt eine leere Auswahl den Wert, und ein Kerntest hat es gefangen.**
            // *Ein Verweis auf `Gramm` mit null Möglichkeiten wäre als leeres gesperrtes `<select>`
            // gezeichnet worden — **der Wert stand nirgends mehr auf dem Schirm**, und das nächste
            // Speichern hätte «nichts» geschrieben. Die Zusage hiess «damit die Lücke sichtbar bleibt»;
            // sie war für genau diesen Fall geschrieben.*
            //
            // ⚠️ *Der Name kommt aus {@see self::namesOfReferences()} — schon aufgelöst, in einem Zug für
            // alle Zeilen (`CD-7`). Löst er **nicht** auf, hängt der Verweis ins Leere, und dann wird kein
            // Eintrag erfunden: [D-363](../../../docs/NewConcept/90-decision-log.md) will einen
            // markierten Fehler sehen und nicht eine Id, die wie ein Name aussieht.*
            $verweis = $gewaehlt?->reference;

            if ($istWahl && $verweis !== null && isset($names[$relation->id])) {
                $dieWahl = $dieWahl->including($verweis, $names[$relation->id]);
            }

            // ⚠️ *Der gespeicherte Wert ist über {@see Choice::including()} schon darin
            // ([D-360](../../../docs/NewConcept/90-decision-log.md)) — die Menge selbst kommt für den
            // Renderer aus der Registratur, oben.*
            $angebot = $dieWahl->options;

            // ⚠️ **Eine Auswahl bleibt eine Auswahl, auch wenn nichts zu wählen ist** —
            // *[R28](../../../docs/NewConcept/30-renderer.md#r28r32--the-rule-complete): «mit **keinem**
            // verfügbaren Eintrag gibt es nichts zu wählen und das Bedienelement ist **gesperrt**».*
            //
            // ⚠️ **Hier stand `$angebot !== []`, und das war die Regel andersherum.** *Der Eigentümer an
            // `validator`: «müsste eigentlich Select-Feld sein, `choice_renderer`, ausgegraut, weil
            // aktuell kein Validator existiert.» Gemessen stand dort ein nacktes `<input type="text"
            // class="taxmod-no-renderer">` — **die Einladung, einen Namen hinzuschreiben, den niemand
            // kennt.** Ohne Einträge fiel die Zeile aus der Auswahl heraus und landete beim Rückfall.*
            //
            // ⚠️ *`ChoiceRenderer` kann den Fall längst: null Ausgänge heisst gesperrt **und markiert**,
            // und bei `0..*` mit leerer Wahl. Es hat nur niemand hingeschickt.*
            //
            // ⚠️ **Drei Fälle und nicht zwei — der dritte hat mich beim ersten Versuch erwischt, und ein
            // Kerntest hat ihn gefangen:**
            //
            // | Möglichkeiten | gespeicherter Wert | was gezeichnet wird |
            // |---|---|---|
            // | ja | egal | Auswahl; der gespeicherte Wert ist ein Eintrag ([D-360](../../../docs/NewConcept/90-decision-log.md)) |
            // | nein | keiner | Auswahl, leer, **gesperrt und markiert** ([R28](../../../docs/NewConcept/30-renderer.md#r28r32--the-rule-complete)) — der Fall `validator` |
            // | nein | einer, dessen Name nicht auflöst | **Rückfall**, denn eine leere Auswahl würde den Wert **verschwinden lassen** |
            //
            // *Der dritte ist keine Feinheit: das nächste Speichern hätte «nichts» geschrieben. Die Zusage
            // heisst «damit die Lücke sichtbar bleibt» — und ein Rückfall, der den Wert zeigt und den
            // Grund nennt, hält sie besser als ein leerer Kasten.*
            //
            // ⚠️ **Die Renderer-Wahl nimmt ihren eigenen** ([D-647](../../../docs/NewConcept/90-decision-log.md)).
            // *Er zeichnet dasselbe Auswahlfeld — {@see RendererChoiceRenderer::render()} reicht an
            // `choice` weiter, weil [R28–R32](../../../docs/NewConcept/30-renderer.md#r28r32--the-rule-complete)
            // nur an einer Stelle stehen dürfen. **Was ihn unterscheidet, ist die Menge, nicht die
            // Gestalt.***
            // ⚠️ *Ohne Kandidaten ist es keine Liste — ein Verweis auf den Typ selbst bekommt den Wähler über den ganzen Baum
            // ({@see self::chooserMarkup()}); sein Befund an `Organisation`: «type in preview ist leer» (D-740).*
            if ($istWahl && ($moeglich !== [] || $verweis !== null) && $dieWahl->canShowItsState() && $this->chosenRendererName($settings) === '') {
                $renderer = $this->renderers->byName(
                    ChoiceRenderer::NAME
                );
            }

            // ⚠️ *Ein Verweis auf den Typ «Node reference» selbst, ohne Wahl: der Wähler über den ganzen Baum (D-740) — auch wenn
            // der Typstandard sonst der Anzeige-Renderer wäre.*
            if ($istWahl && $moeglich === [] && $this->chosenRendererName($settings) === '' && $this->typeNodes->nodeId(SimpleType::NodeRef) === $relation->toNodeId) {
                $renderer = $this->renderers->byName(ChooserRenderer::NAME);
            }

            // ⚠️ *Beim Bearbeiten ist ein Knotenverweis eine Wahl, auch wenn die Kette nur den Anzeige-Renderer fand. Gemessen am 2026-10-28,
            // sein Befund an Kondensatoren: «bauform nicht auswählbar und condensator typ fehlt» — das Ziel trug den Renderer `form`, der
            // keinen Knotenverweis zeichnet; übrig blieb `reference`, und der zeigt nur einen Namen. Wer `reference` ausdrücklich wählt
            // (Base units), behält ihn.*
            if ($istWahl && $moeglich !== [] && $renderer instanceof ReferenceRenderer && ($this->chosenRendererName($settings) !== ReferenceRenderer::NAME || isset($this->wahlVerlangt[$relation->id]))) {
                $renderer = $this->renderers->byName(ChooserRenderer::NAME);
                // *Ein Baum im Formular nimmt die halbe Seite ein; er öffnet sich als Dialog wie der Satzwähler. Eine flache Liste bleibt ein Auswahlfeld.*
                $settings = $this->hatEnkel($relation->toNodeId) ? [...$settings, ...ChooserRenderer::asDialog()] : $settings;
            }

            // ⚠️ *D-1543, sein Wort 21.11. 06:55: «bei Formularen das immer der Button ist und dann Dialog und nicht Inline». Auch ein an der
            // Stelle gewählter Wähler öffnet einen Baum als Dialog, solange niemand `dialog` ausdrücklich gesetzt hat; im Dialog steht er an
            // Ort und Stelle (D-1488). Eine flache Liste bleibt ein Auswahlfeld (D-727).*
            if ($istWahl && $renderer instanceof ChooserRenderer && (($settings[ChooserRenderer::DIALOG] ?? null)?->fromOwnerId ?? 0) === 0 && $this->hatEnkel($relation->toNodeId)) {
                $settings = [...$settings, ...ChooserRenderer::asDialog()];
            }

            if ($renderer === null) {
                if ($purpose === Purpose::Search) {
                    continue;
                }

                $renderer = $this->renderers->fallback();
            }

            $value = $gewaehlt ?? TypedValue::nothing();
            // ⚠️ *Der Farb-Renderer zeigt je Farbe ihr Kästchen (D-1080): die Farbwerte der angebotenen Konstanten, in einem Zug.*
            $farbwerte = $farbeJeSatz;
            // D-1541: a field of the node chosen in the record (or the record holding it) — the field of a rule filter.
            $feldwahl = $renderer instanceof \Taxmod\Core\Renderer\FieldChoiceRenderer ? $this->felderDesGewaehlten($settings, $values + $ownerValues) : null;
            // ⚠️ *Live check 21.11. B2: a rule without a node offers no fields, and the field it keeps stood there as «#149000104307».
            // The kept field is still named by its name — one relation read (CD-7).*
            if ($feldwahl !== null) {
                $feldwahl = $this->withKeptField($feldwahl, (int) ($value->int ?? 0));
            }
            // D-1552: a rule filter's operator, among those the rule book knows, in the software's words.
            if ($renderer instanceof \Taxmod\Core\Renderer\OperatorChoiceRenderer) {
                $feldwahl = [];

                foreach (\Taxmod\Core\Rules\RuleBook::OPERATORS as $operator) {
                    $feldwahl[$operator] = $this->operatorWords[$operator] ?? $operator;
                }
            }

            // D-1642: a position's demand, among the substitute rules, in the software's words.
            if ($renderer instanceof \Taxmod\Core\Renderer\SubstituteRuleChoiceRenderer) {
                $feldwahl = [];

                foreach (\Taxmod\Core\Addon\SubstituteRule::cases() as $rule) {
                    $feldwahl[$rule->value] = $this->substituteRuleWords[$rule->value] ?? $rule->value;
                }
            }

            // D-1552: a rule filter's value is entered as the field chosen in the same row takes it.
            if ($renderer instanceof \Taxmod\Core\Renderer\FieldValueRenderer) {
                $gefolgt  = ($settings[\Taxmod\Core\Renderer\FieldValueRenderer::FIELD_FIELD] ?? null)?->value->int ?? 0;
                $feldwahl = $this->valueOptionsOf($gefolgt > 0 ? (int) (($values[$gefolgt] ?? null)?->int ?? 0) : 0);
            }

            // D-1909 (Earth r84): the one node the chosen node allows is read, not chosen — no list, nothing posted.
            $festGewaehlt = isset($festDurchWahl[$relation->id]) && $istWahl && $value->referenceSpace === ReferenceSpace::Node && $value->reference !== null
                ? RenderResult::described(new \Taxmod\Core\Description\ShownValue($this->gemerkterKnoten($value->reference)?->name ?? ''))
                : null;

            $context = new RenderContext(
                purpose: $purpose,
                value: $value,
                settings: $settings,
                locale: $locale,
                level: $level,
                // ⚠️ *Ein gerechnetes Feld wird gezeigt, nicht getippt (D-885, D-888) — sonst stünde eine Eingabe da, die beim nächsten
                // Schreiben überschrieben wird.*
                // D-1909: what the chosen node fixes is shown, not chosen (Earth r84: one allowed width stayed a choice of all).
                editable: $editable && ! $gerechnet && ! isset($festDurchWahl[$relation->id]),
                fieldName: $fieldPrefix === '' ? '' : $fieldPrefix . '[' . $relation->id . ']',
                type: $type,
                surroundings: new Surroundings(
                    // ⚠️ By **relation**, not by target: the role that decided this text belongs to the
                    // relation, so two attributes pointing at one node can show `k` and `kilo`.
                    // ⚠️ *Ein Benutzerverweis ist kein Knotenverweis — sein Wert ist Text
                    // ([D-171](../../../docs/NewConcept/90-decision-log.md)), also kommt sein Name aus
                    // der anderen Naht. **Dasselbe Feld**, weil es dieselbe Aussage ist.*
                    refersTo: $type === SimpleType::Media && (($settings[\Taxmod\Core\Model\Type\MediaType::NAME_AS_LINK_TEXT] ?? null)?->value->asBool() ?? false)
                        // *Der Feldname als Linktext (D-999): «Webseite», «Datei».*
                        ? $relation->name
                        : (isset($beschriftet[$relation->id])
                        // *Das Wort eines Mediums ist seine Beschriftung (D-856); leer heisst: die aus der Datei gerechnete.*
                        ? (string) (($values[$beschriftet[$relation->id]] ?? null)?->text ?? '')
                        : ($value->reference === null
                            ? ($userNames[$relation->id] ?? null)
                            : ($names[$relation->id] ?? $saetze['worte'][$relation->id] ?? null))),
                    // ⚠️ **Already known, so it is handed over rather than looked up** (D-445). A
                    // reference with no simple type behind it is a reference to a record: `typeOf()`
                    // answers `node_ref` for a constant and a real type for a data type, so `null`
                    // here is the composed case — *and it is the summary renderer (D-106) that is
                    // missing, not a renderer that is mis-set.*
                    refersToARecord: $value->reference !== null && $type === null,
                    // *Wohin der Linkdialog die Beschriftung schreibt: das Nachbarfeld derselben Zeile (D-857).*
                    captionName: isset($beschriftet[$relation->id]) && $fieldPrefix !== '' ? $fieldPrefix . '[' . $beschriftet[$relation->id] . ']' : '',
                    // *Beim Anzeigen führt ein Satzverweis zu seinem Satz (D-852); beim Bearbeiten steht dort der Wähler.*
                    // *Trägt der verwiesene Satz eine Adresse, führt der Link zu ihr (D-955).*
                    href: $purpose === Purpose::Display && $value->referenceSpace === ReferenceSpace::Record && $value->reference !== null
                        ? (isset($this->adressenVon([$value->reference])[$value->reference])
                            ? (\Taxmod\Core\Renderer\MediaRenderer::fileOf($this->adressenVon([$value->reference])[$value->reference], $this->media)?->url
                                ?? \Taxmod\Core\Renderer\MediaRenderer::absolute($this->adressenVon([$value->reference])[$value->reference]))
                            : ($this->recordLink === null ? null : ($this->recordLink)($value->reference, $relation->toNodeId, $this->readNodeOf($value->reference))))
                        // D-1255: in the form, the chosen record opens beside the chooser, so a record created with its name only can be completed.
                        : ($purpose === Purpose::Edit && $value->referenceSpace === ReferenceSpace::Record && $value->reference !== null && $this->recordLink !== null
                            ? ($this->recordLink)($value->reference, $relation->toNodeId, $this->readNodeOf($value->reference))
                            : null),
                    // ⚠️ *Ohne Knotenangebot die Sätze des Ziels, zusammengefasst — der Wähler der Zusammenfassung (D-753).*
                    options: $feldwahl ?? ($angebot !== [] ? $angebot : ($saetze['angebot'][$relation->id] ?? [])),
                    // ⚠️ *Dieselben Sätze als Baum ihrer Knoten — der Dialog der Satzauswahl (D-791).*
                    recordTree: $saetze['baum'][$relation->id] ?? [],
                    searchesRemotely: isset($saetze['fern'][$relation->id]),
                    searchRoot: (int) ($saetze['fern'][$relation->id] ?? 0),
                    offersChips: isset($saetze['fern'][$relation->id]) && $this->formsOffer($relation),
                    demandsField: $purpose === Purpose::Edit && isset($saetze['fern'][$relation->id]) ? $this->vorgabenFeld($forNode, $relation) : 0,
                    // F26b: where the form may create records (D-1171), the chooser that searches creates one in its tree dialog too.
                    dialogWords: $this->dialogWords + ($purpose === Purpose::Edit && $this->createWord !== '' && $this->newNameWord !== ''
                        ? ['create' => $this->createWord, 'new' => $this->createTitle] : []),
                    mediaLibrary: $this->media,
                    sharedBodies: $this->geteilteKoerper,
                    swatches: $farbwerte,
                    bands: $ringeJeSatz,
                    sortKeys: $bezugJeSatz,
                    // ⚠️ **«Nichts» ist eine Möglichkeit nur dort, wo die Multiplizität es zulässt.**
                    //
                    // ⚠️ *Der Eigentümer: «`render` ist `1..1` in `DisplayOption`, sollte somit nicht die
                    // Möglichkeit haben, keinen Wert einzugeben — also ist es ja nicht `0..1`. Ist eine
                    // Regel, die wir für Auswahllisten festgelegt hatten.» **Die Regel steht wörtlich**
                    // ([D-380](../../../docs/NewConcept/90-decision-log.md), [R28–R32](../../../docs/NewConcept/30-renderer.md)):
                    // die Zahl der Ausgänge ist `Möglichkeiten + (nichts ist eine Antwort ? 1 : 0)`, und
                    // «`mayBeNothing` ist eine eigene Angabe und **nicht aus der Liste ableitbar**».*
                    //
                    // ⚠️ **Sie war nirgends abgeleitet, also stand überall ein Leereintrag.** *Der
                    // Listen-Renderer setzt die Regel längst um — gesperrt bei null Ausgängen,
                    // ausgegraut bei genau einem, echte Bedienung darüber. **Ihm fehlte nur die
                    // Angabe.***
                    mayBeNothing: $dieWahl->mayBeNothing,
                    formId: $formId,
                    // D-1755: a single choice from a flat list of the constants, switched on, gets «+» beside it.
                    growsUnder: $istWahl && ($this->flacheListen[$relation->toNodeId] ?? false) && ! $relation->multiplicity->allowsMany()
                        && ! isset($allowedChoices[$relation->id])
                        && ((($settings[\Taxmod\Core\Model\NodeClass\Choice::EXTENDABLE] ?? null)?->value->asBool()) ?? true)
                        ? $relation->toNodeId : 0,
                    growsField: $relation->id,
                    required: isset($this->antwortVerlangt[$relation->id]),
                ),
                shown: $type === SimpleType::Jump ? $this->jumpWord : ($this->convertedCharacters($value, $settings, $type) ?? $this->decimalShown($value, $type, $minDecimals)),
            );

            // ⚠️ **Hier war die Kette unterbrochen**, und die Diagnose ist seine: *«heisst wohl
            // Renderkette ist unterbrochen»*, *«Form-Render sollte ja die Knoten durchgehen»*. *Zeigt ein
            // Feld auf einen Knoten mit **eigenen Feldern**, ist sein Wert ein eigener Teil
            // ([D-541](../../../docs/NewConcept/90-decision-log.md)) — und dessen Felder gehören
            // gezeichnet. Vorher endete der Abstieg hier und lieferte `plain`.*
            // ⚠️ *Eine Zusammenfassung steigt nicht ab: sie zeigt Worte des verwiesenen Satzes, nicht die Felder des Ziels (D-753) —
            // das wäre die dritte Stufe, «expand» (D-106).*
            $tiefer = ($onlySettingParts && ! $relation->isSetting()) || ($renderer instanceof SummaryRenderer && ! $verweisTabelle)
                ? null
                // D-1909: what the chosen node fixes is the node's own part — shown, never typed into (it would change the node's value).
                : $this->partBelow($relation, $type, $purpose, $fieldPrefix, $locale, $level, $editable && ! isset($festDurchWahl[$relation->id]), $formId, $tiefe, $unterbau, $values, $gesehen, $parts[$relation->id] ?? [], $forNode, $settings, $verweisTabelle);

            if ($tiefer === null) {
                // ⚠️ **Mehrfach heisst Zeilen, gleich welcher Art das Feld ist** ([D-842](../../../docs/NewConcept/90-decision-log.md)) — *sein
                // Wort: «ja bau das so, sonst kann man ja auch keine zeilen eingeben». Zeilen entstanden bisher nur für Teile mit eigenen Sätzen.*
                $tiefer = $this->valueListBelow($relation, $context, $purpose, $fieldPrefix, $formId, $editable, $recordId, $saetze['mehrfach'][$relation->id] ?? []);
            }

            // D-1484: a shown text with a link template becomes a link — the provider's template, `{nr}` = this text.
            $feldLink = $purpose === Purpose::Display && $tiefer === null && $type === SimpleType::Text && ! $value->isNothing()
                ? $this->fieldLinkFor($relation, $settings, $values, $value)
                : null;
            $feldLink = $feldLink === null ? null : RenderResult::described(new \Taxmod\Core\Description\ShownValue($this->convertedCharacters($value, $settings, $type) ?? $value->rawValue(), \Taxmod\Core\Description\ValueKind::Link, $feldLink));

            $fields[] = new RenderedField(
                $relation,
                $type,
                $tiefer === null ? $renderer->name() : $tiefer['renderer'],
                // WICHTIG: Bei einer Auswahl bleiben *beide* stehen -- der Kasten, in dem gewaehlt
                // wird, und daneben die Felder des Gewaehlten (D-583: "einfach rechts davon
                // anhaengen finde ich am schoensten"). Vorher ersetzte der Abstieg den Kasten,
                // und der Renderer liess sich nicht mehr wechseln.
                $feldLink ?? $festGewaehlt ?? ($tiefer === null
                    // ⚠️ *Das Ziel wird nur für einen Wähler-Renderer nachgeschlagen — sonst wäre es eine Abfrage je Feld (CD-7).*
                    // ⚠️ *Auch ein Auswahlfeld bietet nur die erlaubten an (D-783): in «Abmessung» stand an der Einheit `choice`, und es bot
                    // die Gruppen «With prefix / Without prefix» statt «m» an — sein Befund: «das auswahlfeld wird nicht richtig gerendert» (D-1140).*
                    ? (($renderer instanceof ChooserRenderer || ($renderer instanceof ChoiceRenderer && (isset($allowedChoices[$relation->id]) || $relation->id === ($this->praefixFolge['prefix'] ?? 0)))
                        ? $this->chooserMarkup($this->gemerkterKnoten($relation->toNodeId), $renderer, $context->settings, $value, $context->fieldName, $formId, $locale, $level, ...$this->followingPrefix($relation->id, $allowedChoices[$relation->id] ?? null), required: $relation->multiplicity->requiresOne(), demanded: isset($this->antwortVerlangt[$relation->id]), wurzeln: $this->wurzelnAt[$relation->id] ?? [], clearable: $editable && ! $relation->multiplicity->requiresOne() && ! $relation->multiplicity->allowsMany(), chooses: $relation->label(), growsUnder: $context->surroundings->growsUnder, growsField: $relation->id, editable: $context->editable)
                        : null) ?? $renderer->render($relation, $context))
                    : $this->chosenAndItsFields($relation, $type, $renderer, $context, $tiefer['result'])),
                // Carried for the **layout**: R75 puts read-only values first, as context rather
                // than as something to fill in. A container must not resolve the chain again.
                $context->setting(EdgeColumn::READ_ONLY)?->asBool() ?? false,
                '',
                // ⚠️ *Aus demselben Grund mitgegeben: der Behälter zeichnet das Fragezeichen und
                // darf nichts nachschlagen ([D-662](../../../docs/NewConcept/90-decision-log.md)).*
                $hilfen[$relation->id] ?? '',
                $tiefer['rows'] ?? [],
                // ⚠️ *Die Worte des Wertes, ohne Bedienelement — die Zusammenfassung eines tieferen Teils (D-758).*
                $context->shown ?? $context->surroundings->refersTo ?? $this->wordsOf($value),
                $tiefer['rowActs'] ?? [],
                $tiefer['after'] ?? null,
                // ⚠️ *Was an der Stelle selbst eingestellt ist, reist mit den Zeilen (D-999).*
                [
                    ...array_filter($resolved[$relation->id] ?? [], static fn (mixed $s): bool => $s instanceof ResolvedSetting && $s->setHere),
                    // D-1909: the followed field as itself, for the form that marks the follower (D-1551).
                    ...(isset($folgend[$relation->id]) ? [LivePresets::FOLLOWS => new ResolvedSetting(LivePresets::FOLLOWS, TypedValue::ofRelationReference($folgend[$relation->id]), $relation->id, true)] : []),
                ]
            );
        }

        // ⚠️ *His word of 2026-10-25 (D-992): «sollten in der Landeswährung sein … wenn jemand aus UK das liest, dass er das in
        // Pfund liest zum Beispiel. Und bei US dann Dollar» — for readers one amount, in their currency, in place of the parts.*
        $leser = $this->referenceCurrency?->reader;

        if ($leser !== null && $purpose === Purpose::Display && $level === Level::FrontEnd && ($betrag = $this->leserBetrag($relations, $values, $leser)) !== null) {
            return [$betrag];
        }

        if ($this->referenceCurrency !== null && $purpose === Purpose::Display && isset($values[$this->referenceCurrency->rateFieldId])) {
            $fields = [...$fields, ...$this->bezugsBetrag($relations, $values)];
        }

        return $fields;
    }

    /**
     * A unit value as the reader sees it (D-992): the one amount, in the reader's currency — the original where it is that
     * currency already, otherwise through the euro: the frozen rate for a foreign amount, the amount itself for a euro one.
     * Nothing where the currency is neither known nor convertible.
     *
     * @param list<Relation>         $relations
     * @param array<int, TypedValue> $values
     */
    private function leserBetrag(array $relations, array $values, ReaderCurrency $reader): ?RenderedField
    {
        $bezug = $this->referenceCurrency;
        $betraege = array_values(array_filter($relations, static fn (Relation $r): bool => ($values[$r->id] ?? null)?->decimal !== null && $r->id !== $bezug?->rateFieldId));

        if ($bezug === null || count($betraege) !== 1) {
            return null;
        }

        // ⚠️ *Only references to a node count as a unit: a record id may carry the same number.*
        $einheiten = array_values(array_map(static fn (TypedValue $v): ?int => $v->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Node ? $v->reference : null, $values));
        $betrag = (string) $values[$betraege[0]->id]->decimal;
        $kurs = $values[$bezug->rateFieldId] ?? null;

        $gezeigt = match (true) {
            $reader->unitNodeId !== null && in_array($reader->unitNodeId, $einheiten, true) => number_format((float) $betrag, 2, '.', ''),
            $kurs !== null && $kurs->decimal !== null => ($euro = ReferenceCurrency::converted($betrag, $kurs->decimal)) === null ? null : $reader->fromEuro($euro),
            in_array($bezug->unitNodeId, $einheiten, true) => $reader->fromEuro($betrag),
            default => null,
        };

        if ($gezeigt === null) {
            return null;
        }

        return new RenderedField(
            $betraege[0]->renamedTo($reader->code),
            SimpleType::Decimal,
            'plain',
            RenderResult::described(new \Taxmod\Core\Description\ShownValue($reader->sign . ' ' . $gezeigt)),
            readOnly: true,
            summary: $reader->sign . ' ' . $gezeigt,
        );
    }

    /**
     * Der Euro-Betrag neben einem Betrag in fremder Währung, abgeleitet aus dem eingefrorenen Kurs (D-064, D-966) — nur zum Lesen.
     *
     * ⚠️ *Die Kante `kurs` ist versteckt, also kommt sie hier nicht an — nur ihr Wert. Steht ein Kurs da, ist die Währung nicht die
     * Bezugswährung (D-067: dort wird keiner gespeichert); der Betrag ist die eine Dezimalzahl daneben, und dessen Kante trägt die
     * Zeile, umbenannt in das Zeichen der Bezugswährung: «22.29 $ · € 19.16».*
     *
     * @param list<Relation>         $relations die sichtbaren Kanten dieses Teils
     * @param array<int, TypedValue> $values
     * @return list<RenderedField> eines oder keines
     */
    private function bezugsBetrag(array $relations, array $values): array
    {
        $kurs = $this->referenceCurrency === null ? null : ($values[$this->referenceCurrency->rateFieldId] ?? null);
        $betraege = array_values(array_filter(
            $relations,
            static fn (Relation $relation): bool => ($values[$relation->id] ?? null)?->decimal !== null
        ));

        if ($kurs === null || $kurs->decimal === null || count($betraege) !== 1 || $this->referenceCurrency === null) {
            return [];
        }

        $umgerechnet = ReferenceCurrency::converted((string) $values[$betraege[0]->id]->decimal, $kurs->decimal);
        $einheit = $this->gemerkterKnoten($this->referenceCurrency->unitNodeId);

        if ($umgerechnet === null || $einheit === null) {
            return [];
        }

        $zeichen = (string) ($this->labels?->forNodes([$einheit], SeededRole::Symbol, '')[$einheit->id] ?? '');
        $wort = $zeichen === '' ? $einheit->name : $zeichen;

        return [new RenderedField(
            $betraege[0]->renamedTo($wort),
            SimpleType::Decimal,
            'plain',
            // ⚠️ *His screenshot of 2026-10-25 showed «0.527 $ 0.45»: in a part drawn as one line the label falls away, and with
            // it the euro sign. The value carries its sign itself, after the separator the docblock promises.*
            RenderResult::described(new \Taxmod\Core\Description\ShownValue('· ' . ($zeichen === '' ? $umgerechnet . ' ' . $wort : $zeichen . ' ' . $umgerechnet))),
            readOnly: true,
            summary: $zeichen === '' ? $umgerechnet . ' ' . $wort : $zeichen . ' ' . $umgerechnet,
        )];
    }

    /**
     * A node drawn **as a value** — what a field of this type looks like, with this node's settings.
     *
     * ⚠️ **[D-430](../../../docs/NewConcept/90-decision-log.md), and it exists because the descent
     * takes relations while a type node has none.** The owner: *why no preview on the simple data types?*
     * The panel refused them for a reason that answers a different question — *only a node that can
     * hold records has something to preview* — which is right about **records** and wrong about
     * **fields**: a data type does not hold one, it **is** one.
     *
     * ⚠️ **No synthetic relation.** {@see RendererRegistry::chosenFor()} and {@see Renderer::render()}
     * already accept a `Node`, so nothing has to be invented to fit a signature — *a fake `Relation`
     * in the core to satisfy a parameter list is the kind of thing that later gets stored.*
     *
     * ⚠️ **It resolves the chain once and finds its own example.** The value is the node's resolved
     * `default`, which is the same third rung {@see previewValuesFor()} uses — *real data → rows
     * marked as test data → the type's sample.* A type has no records, so the first two cannot apply
     * and the third is the whole of it.
     *
     * ⚠️ *Returns `null` where the node is no simple type at all, so the surface can say so rather
     * than draw an empty box: a composed node or a model wants [row 36](../../../docs/NewConcept/97-implementation-plan.md#the-working-list)'s
     * composite renderer, which does not exist.*
     */
    public function valueOfType(
        Node $node,
        Purpose $purpose,
        ?TypedValue $value = null,
        string $locale = '',
        Level $level = Level::Admin,
        bool $editable = true,
        /**
         * ⚠️ **Leer heisst Vorschau, gesetzt heisst Eingabe** ([D-679](../../../docs/NewConcept/90-decision-log.md)).
         *
         * *Sein Vorschlag: «was mir da einfällt wir könnten bei der preview eingabe einen button
         * hinzufügen add as example». **Und das Feld kann es schon** — es kennt den Typ, den
         * Renderer und die Kette; es warf seine Eingabe nur weg, weil es absichtlich namenlos war.
         * Ein Name macht daraus die Maske für den eigenen Wert des Knotens
         * ([D-673](../../../docs/NewConcept/90-decision-log.md)), ohne dass eine zweite gebaut wird.*
         */
        string $fieldName = '',
        string $formId = '',
    ): ?RenderResult {
        $type = $this->typeOf($node, $this->gemerkteKnoten($node->ancestorIds()));

        if ($type === null) {
            return null;
        }

        // ⚠️ **Auch aus den Datensätzen** ([D-529](../../../docs/NewConcept/90-decision-log.md)) — *hier
        // stand nur die Auflösung über die `settings`-Tabelle, und der Eigentümer hat die Folge gesehen:
        // «Renderer-Änderung ändert die Preview nicht, selbst nach Speichern». **Gemessen: `Integer`
        // sagt im Modell `slider`, und diese Methode zeichnete ein Textfeld** — den Typvorgabewert.*
        //
        // ⚠️ **Sechster Fall derselben Sache an einem Tag:** *Daten umgezogen, ein Leser
        // stehengeblieben. Dieselbe Zeile wie in {@see self::containerFor()} und aus demselben Grund.*
        // ⚠️ **Auch die Angaben des gewählten Renderers, seit dem 2026-09-06** — *hier stand nur
        // `withModelValues()`, und damit fehlten genau die drei, die am Renderer selbst hängen:
        // `converter`, `with_label`, `label_role`. **Gemessen an `Gramm`:** *mit `label_role = symbol`
        // an `Base units` zeichnete die Vorschau weiter «Gramm» statt «g» — die Rolle lag im Satz des
        // Renderers, und dieser Leser sah nur die Kette des Knotens.*
        //
        // ⚠️ *Dieselbe Naht wie in {@see self::containerFor()}, die es schon macht — **der Gezeichnete
        // gewinnt, wo beide sprechen** ({@see self::withRendererValues()}).*
        $settings = $this->withRendererValues($node);

        if ($value === null || $value->isNothing()) {
            $value = ($settings['default'] ?? null)?->value ?? TypedValue::nothing();
        }

        // ⚠️ **Eine Konstante ist ihr eigener Wert** — *sein Wort am 2026-09-06 zu `Gramm`: «Preview
        // geht nicht — du hast Knoten, du hast Renderer, Daten gibts hier keine, sollte aber
        // ausreichend sein.» **Er hat recht:** ein Knoten unter `Constants` hält keinen Wert, er
        // **ist** einer. Ohne diese Zeilen zeichnete die Vorschau einen leeren Kasten oder — mit
        // `reference` — den roten Hinweis «Verweis zeigt ins Leere», weil niemand einen Wert
        // hineingab.*
        //
        // ⚠️ *Die Beschriftung kommt in der aufgelösten **Rolle** ([D-539](../../../docs/NewConcept/90-decision-log.md)):
        // steht `label_role = symbol`, zeigt die Vorschau «g» und nicht «Gramm» — genau das, was auf
        // der Seite später herauskommt.*
        $eigenerVerweis = $type === SimpleType::NodeRef && $value->isNothing();

        if ($eigenerVerweis) {
            $value = TypedValue::ofReference($node->id);
        }

        // ⚠️ *The fallback rather than nothing, for the same reason a field falls back: a value must
        // never silently disappear, and the fallback marks itself (R14b).*
        $renderer = $this->renderers->chosenFor($node, $settings, $purpose, $type)
            ?? $this->renderers->fallback();

        // ⚠️ **Jeder Verweis bekommt seinen Namen, nicht nur der auf sich selbst** — *gemessen am 2026-09-12 an `Prefixes`
        // mit Beispielsatz: die Leser-Seite zeigte `#3990` als verwaist, weil nur der eigene Verweis beschriftet wurde.
        // Die Rolle: die der Stelle, sonst die des Ziels (D-728).*
        $verwiesen = $value->reference === null ? null : $this->gemerkterKnoten($value->reference);

        if (($wahl = $this->chooserMarkup($node, $renderer, $settings, $value, $fieldName, $formId, $locale, $level)) !== null) {
            return $wahl;
        }

        return $renderer->render($node, new RenderContext(
            purpose: $purpose,
            value: $value,
            settings: $settings,
            locale: $locale,
            level: $level,
            editable: $editable,
            // ⚠️ **Namenlos, solange es eine Vorschau ist**: *ein benanntes Feld im
            // Einstellungsformular würde mitgeschickt, als hätte es jemand ausgefüllt.* **Mit einem
            // Namen ist es die Eingabe für den eigenen Wert** ([D-679](../../../docs/NewConcept/90-decision-log.md)).
            fieldName: $fieldName,
            type: $type,
            surroundings: new Surroundings(
                // ⚠️ *Aufgelöst hereingegeben und nicht im Renderer nachgeschlagen — dieselbe Naht wie
                // im Formular ({@see self::fieldsOf()}): der Kern löst, der Renderer zeichnet.*
                refersTo: $verwiesen === null
                    ? null
                    : $this->nameWithParent($verwiesen, $this->roleOf($settings, $verwiesen), $locale, $settings),
                formId: $formId,
            ),
        ));
    }

    

    /**
     * What a subject is called, in one locale — the labels panel.
     *
     * ⚠️ **The rows arrive resolved**, because a renderer fetches nothing ([D-159](90-decision-log.md))
     * and because *what is stored here* and *what the chain answers* are two different facts the
     * panel needs side by side ([D-020](90-decision-log.md)).
     *
     * @param  list<LabelSlot>       $slots
     * @param  list<Control>         $acts
     * @param  array<string, Section> $sections The locale picker, keyed `locale`.
     * @param  string                $formId   The page's form, when the panel is to be saved **with
     *                                         the page** rather than by a button of its own — then it
     *                                         draws no form and its fields name this one.
     */
    public function labelsPanelFor(
        Renderable $subject,
        array $slots,
        array $acts = [],
        ?Submission $submits = null,
        array $sections = [],
        Purpose $purpose = Purpose::Edit,
        string $locale = '',
        Level $level = Level::Admin,
        string $formId = '',
    ): RenderResult {
        return $this->renderers->byName(LabelsRenderer::NAME)->render(
            $subject,
            new RenderContext(
                purpose: $purpose,
                value: TypedValue::nothing(),
                locale: $locale,
                level: $level,
                surroundings: new Surroundings(
                    actions: $acts,
                    submits: $submits,
                    rows: $slots,
                    sections: $sections,
                    formId: $formId
                )
            )
        );
    }

    /**
     * Walked rows plus their drawn cells, as the walker wants them.
     *
     * ⚠️ *One place, because the modelling tree and the chooser both need it and the shape is
     * [D-367](90-decision-log.md)'s seam: **depth, cell, and whether it folds**. A second copy would
     * be the drift that decision exists to prevent — collapsing worked in the tree and not in the
     * trash, one function, two call sites, one forgotten ([D-346](90-decision-log.md)).*
     *
     * @param  list<array{node: Node, depth: int, hasChildren: bool, collapsed: bool, isFirst: bool, isLast: bool}> $walked
     * @param  array<int, RenderResult> $cells
     * @param  array<int, string>       $toggles
     * @return list<DrawnRow>
     */
    private function drawnRows(array $walked, array $cells, array $toggles = [], ?int $highlight = null): array
    {
        $rows = [];

        foreach ($walked as $row) {
            $node = $row['node'];

            $rows[] = new DrawnRow(
                $row['depth'],
                $cells[$node->id],
                $row['hasChildren'],
                $row['collapsed'],
                $toggles[$node->id] ?? null,
                $node->id === $highlight
            );
        }

        return $rows;
    }

    /**
     * A **tree chooser** — the candidates walked, each row drawn as a pickable one.
     *
     * The owner, looking at the flat eighty-entry `<select>` the toolbar had: *the select would have
     * to be the tree chooser.* He is right, and it is the same walker the modelling tree uses —
     * [D-367](90-decision-log.md)'s *one walker, several cells* finally has its second cell.
     *
     * ```mermaid
     * flowchart LR
     *   W["walked rows"] --> C["chooser cell · a radio per node"]
     *   C --> T["the walker · nests them"]
     *   T --> D["dialog · or inline"]
     * ```
     *
     * ⚠️ **A row that cannot be picked is drawn and not left out.** Its child may be perfectly
     * pickable, so removing it would tear a hole in the hierarchy — the cell draws it as text without
     * a radio ({@see ChooserCellRenderer}).
     *
     * ⚠️ **Which chooser draws it is the ordinary choice**: the dialog by default
     * ([D-244](90-decision-log.md)) and the inline one where somebody asked for it, resolved through
     * the chain like any renderer setting.
     *
     * @param list<array{node: Node, depth: int, hasChildren: bool, collapsed: bool, isFirst: bool, isLast: bool}> $walked
     * @param list<int>  $unpickable Node ids that may not be chosen — its own subtree, the protected.
     * @param string     $chooser    Which of the two to draw it with.
     */
    /**
     * Die PHP-Klasse hinter einem Renderer-Namen, oder `null` (TASK-009).
     *
     * ⚠️ *Die Oberfläche kennt den **Namen**, den der Benutzer gewählt hat, und die Spalte am Knoten
     * kennt die **Klasse**. Dies ist das Stück dazwischen — durchgereicht statt der Registratur
     * selbst, damit der Rand nicht anfängt, sich Renderer zu bauen.*
     */
    public function rendererClassFor(string $name): ?string
    {
        return $this->renderers->classFor($name);
    }

    public function chooserFor(
        array $walked,
        string $fieldName,
        ?int $chosen = null,
        array $unpickable = [],
        ?string $chosenName = null,
        string $nothingToChoose = '',
        string $chooser = ChooserRenderer::NAME,
        string $locale = '',
        Level $level = Level::Admin,
        // ⚠️ **What opens the dialog, and what confirms inside it** — both boundary markup, because
        // both are buttons with capabilities, titles and translated labels behind them. *The owner
        // wants the **move button** to be the opener: «button move with dialog tree chooser», then
        // «nicht inline». So the surface hands in its own trigger and the renderer stops guessing.*
        string $trigger = '',
        string $confirm = '',
        string $formId = '',
        /** @var array<string, ResolvedSetting> Die Angaben des Wählers — `dialog`, `display_size`; die Knotenseite gibt {@see ChooserRenderer::asDialog()}. */
        array $settings = [],
        /** What the dialog chooses, for its title (D-1436) — the field's name. */
        string $chooses = '',
    ): RenderResult {
        $barred = [];

        foreach ($unpickable as $id) {
            $barred[$id] = [new Control(ChooserCellRenderer::UNPICKABLE, '', '')];
        }

        $nodes = array_map(static fn (array $row): Node => $row['node'], $walked);

        // ⚠️ **One value for every cell, because the radio has to know which row is checked** — and
        // the checked row is a property of the *chooser*, not of the node. *`cellsFor()` hands every
        // cell the same context apart from its own settings, which is exactly what is wanted here.*
        $cells = $this->cellsForChoosing($nodes, $fieldName, $chosen, $barred, $locale, $level, $formId);

        return $this->drawnChooser(
            $this->drawnRows($walked, $cells, $this->foldsInPlace($walked)),
            $nodes[0] ?? Node::create(0, '', null),
            $fieldName,
            $chosen,
            $chosenName,
            $nothingToChoose,
            $chooser,
            $locale,
            $level,
            $trigger,
            $confirm,
            $settings,
            $chooses
        );
    }

    /**
     * The drawn rows nested by the tree and put into the chooser — the half the node chooser and the record chooser share (D-1084).
     *
     * ⚠️ *One place for both, so a record tree looks and behaves like the node tree: same tree, same search field, same dialog
     * ([D-1075](../../../docs/NewConcept/90-decision-log.md): «der ist immer die ansicht»).*
     *
     * @param list<DrawnRow>                 $rows
     * @param array<string, ResolvedSetting> $settings
     */
    private function drawnChooser(
        array $rows,
        Renderable $subject,
        string $fieldName,
        ?int $chosen,
        ?string $chosenName,
        string $nothingToChoose,
        string $chooser,
        string $locale,
        Level $level,
        string $trigger,
        string $confirm,
        array $settings,
        string $chooses = '',
        string $signature = '',
    ): RenderResult {
        $tree = $this->renderers->byName(TreeRenderer::NAME)->render(
            $subject,
            new RenderContext(
                purpose: Purpose::Edit,
                value: TypedValue::nothing(),
                locale: $locale,
                level: $level,
                // WICHTIG: Klapper fuer jede Zeile mit Kindern, damit der Dialog aussieht und sich
                // verhaelt wie die Baumansicht. '#' statt einer Adresse: hier klappt das Skript,
                // weil ein Seitenneuaufbau den Dialog schliessen wuerde.
                surroundings: new Surroundings(rows: $rows),
            )
        );

        return $this->renderers->byName($chooser)->render(
            $subject,
            new RenderContext(
                purpose: Purpose::Edit,
                value: $chosen === null ? TypedValue::nothing() : TypedValue::ofReference($chosen),
                locale: $locale,
                level: $level,
                // ⚠️ **The field name reaches the chooser, and it has to.** {@see ChooserRenderer}
                // builds its switch id from the subject **and** this — and both choosers on the node
                // page are built from the *first walked node*, so without it the ids matched and **each
                // trigger opened both dialogs**. *Measured: `taxmod-dialog-402` twice.*
                fieldName: $fieldName,
                settings: $settings,
                surroundings: new Surroundings(
                    refersTo: $chosenName,
                    sections: [
                        ChooserRenderer::CANDIDATES => new Section($nothingToChoose, '', piece: $tree->piece),
                        ChooserRenderer::TRIGGER    => new Section('', $trigger),
                        ChooserRenderer::CONFIRM    => new Section('', $confirm),
                    ],
                    dialogWords: $this->dialogWords,
                    sharedBodies: $this->geteilteKoerper,
                    chooses: $chooses,
                    sharedSignature: $signature,
                ),
            )
        );
    }

    /**
     * A **record chooser** — the records of one node as a tree, in the node chooser's dialog ([D-1084](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *His word: «ja sätze im baum passen». The rows come from {@see RecordTree::walk()}; each row is the node chooser's own
     * cell ({@see ChooserCellRenderer}), and tree, search field and dialog are the same ({@see self::drawnChooser()}). Every branch
     * starts closed apart from the way to the preselected record — the rule of {@see self::closedApartFrom()}.*
     *
     * @param list<array{record: RecordInTree, depth: int, hasChildren: bool}> $walked
     * @param list<int>                                                        $unpickable Shown, not offered.
     * @param array<string, ResolvedSetting>                                   $settings   `dialog`, `display_size` — {@see ChooserRenderer::asDialog()}.
     * @param string                                                           $chooses    What is chosen, for the dialog's title; empty: the first row.
     */
    public function recordChooser(
        array $walked,
        string $fieldName,
        ?int $chosen = null,
        array $unpickable = [],
        string $nothingToChoose = '',
        string $locale = '',
        Level $level = Level::Admin,
        string $formId = '',
        array $settings = [],
        string $chooses = '',
    ): RenderResult {
        $barred = array_fill_keys($unpickable, true);
        $offen  = [];
        $chain  = [];

        foreach ($walked as $row) {
            $chain[$row['record']->id] = $row['record']->parentId;
        }

        // *The way to the chosen record stands open; the chosen record itself stays closed, as in the node chooser.*
        $seen = [];

        // *A group above the tree (a negative id, D-1360) stands open: it is there to be seen first.*
        foreach (array_keys($chain) as $zeile) {
            if ($zeile < 0) {
                $offen[$zeile] = true;
            }
        }

        // ⚠️ *Shared (D-866), the way to the choice stays shut, as in the node chooser: the script opens it when it puts the body in —
        // so fields with different choices share one template.*
        $geteilt = $this->geteilteKoerper !== null && $formId !== '';
        $id      = $chosen === null || $geteilt ? null : ($chain[$chosen] ?? null);

        while ($id !== null && array_key_exists($id, $chain) && ! isset($seen[$id])) {
            $seen[$id]  = true;
            $offen[$id] = true;
            $id         = $chain[$id];
        }

        $cell = $this->renderers->byName(ChooserCellRenderer::NAME);
        $rows = [];

        // ⚠️ *Load time 11.12. (Eingebucht: 100 rows, one «Umbuchen» place chooser each, ¼ of the page): shared, the tree is a template
        // that is the same for every field — only the name, the form and the choice differ, and they stand in the placeholder. A chooser
        // whose tree was shared already draws only the rows the placeholder reads (the first offered one, the chosen one) and takes the
        // template by its signature ({@see SharedBodies::keyFor()}).*
        $signature = $geteilt ? $this->sharedSignature($walked, $unpickable, $chosen, $nothingToChoose, $locale, $level, $settings, $chooses) : '';
        $drawn     = $signature !== '' && $this->geteilteKoerper->keyFor($signature) !== null
            ? $this->placeholderRows($walked, $barred, $chosen)
            : $walked;

        foreach ($drawn as $row) {
            $record = $row['record'];
            $rows[] = new DrawnRow(
                $row['depth'],
                $cell->render(
                    $record,
                    new RenderContext(
                        purpose: Purpose::Edit,
                        value: $chosen === null ? TypedValue::nothing() : TypedValue::ofReference($chosen),
                        locale: $locale,
                        level: $level,
                        fieldName: $fieldName,
                        surroundings: new Surroundings(
                            actions: isset($barred[$record->id]) ? [new Control(ChooserCellRenderer::UNPICKABLE, '', '')] : [],
                            formId: $formId,
                        ),
                    )
                ),
                $row['hasChildren'],
                ! isset($offen[$record->id]),
                $row['hasChildren'] ? '#' : null
            );
        }

        $chosenName = null;

        foreach ($walked as $row) {
            if ($row['record']->id === $chosen) {
                $chosenName = $row['record']->label();
            }
        }

        return $this->drawnChooser(
            $rows,
            $walked[0]['record'] ?? new RecordInTree(0, null, ''),
            $fieldName,
            $chosen,
            $chosenName,
            $nothingToChoose,
            ChooserRenderer::NAME,
            $locale,
            $level,
            '',
            '',
            $settings,
            // Stefan 03.12. «Wählen: Bauteile» on the place chooser of «Umbuchen»: the caller names what is chosen (D-1436).
            $chooses,
            $signature
        );
    }

    /**
     * What makes a shared record tree what it is: its rows, what cannot be chosen, the choice (it may mark its row), the words and
     * settings — not the field's name nor its form, which the template leaves out.
     *
     * @param list<array{record: RecordInTree, depth: int, hasChildren: bool}> $walked
     * @param list<int>                                                        $unpickable
     * @param array<string, ResolvedSetting>                                   $settings
     */
    private function sharedSignature(array $walked, array $unpickable, ?int $chosen, string $nothingToChoose, string $locale, Level $level, array $settings, string $chooses): string
    {
        $rows = [];

        foreach ($walked as $row) {
            $r      = $row['record'];
            $rows[] = $r->id . ':' . ($r->parentId ?? '') . ':' . ($r->rank ?? '') . ':' . $row['depth'] . ':' . ($row['hasChildren'] ? 1 : 0) . ':' . $r->label();
        }

        return md5(serialize([$rows, $unpickable, $chosen, $nothingToChoose, $locale, $level->name, $settings, $chooses]));
    }

    /**
     * The rows a placeholder reads, in the order of the walk: the first (the dialog's subject), the first offered one (its name and
     * form) and the chosen one.
     *
     * @param list<array{record: RecordInTree, depth: int, hasChildren: bool}> $walked
     * @param array<int, true>                                                 $barred
     * @return list<array{record: RecordInTree, depth: int, hasChildren: bool}>
     */
    private function placeholderRows(array $walked, array $barred, ?int $chosen): array
    {
        $keep    = [];
        $offered = false;

        foreach ($walked as $i => $row) {
            $id    = $row['record']->id;
            $first = ! $offered && ! isset($barred[$id]);
            $offered = $offered || $first;

            if ($i === 0 || $first || $id === $chosen) {
                $keep[] = $row;
            }
        }

        return $keep;
    }

    /**
     * Every candidate as a pickable cell.
     *
     * ⚠️ *Its own method rather than a flag on {@see cellsFor()}: that one draws rows of a tree a
     * person **works** in and hands each cell its own acts, and this one hands every cell the same
     * field name and the same chosen value. Two different jobs that happen to share a walker.*
     *
     * @param  list<Node>                $nodes
     * @param  array<int, list<Control>> $barred
     * @return array<int, RenderResult>
     */
    private function cellsForChoosing(
        array $nodes,
        string $fieldName,
        ?int $chosen,
        array $barred,
        string $locale,
        Level $level,
        string $formId = '',
    ): array {
        if ($nodes === []) {
            return [];
        }

        $settings = $this->vonDenKnoten($nodes);
        $renderer = $this->renderers->byName(ChooserCellRenderer::NAME);
        $cells    = [];

        foreach ($nodes as $node) {
            $cells[$node->id] = $renderer->render(
                $node,
                new RenderContext(
                    purpose: Purpose::Edit,
                    value: $chosen === null ? TypedValue::nothing() : TypedValue::ofReference($chosen),
                    settings: $settings[$node->id] ?? [],
                    locale: $locale,
                    level: $level,
                    fieldName: $fieldName,
                    // ⚠️ *Das Formular, zu dem die Wahl gehört — ohne es schickt ein Radio in einer Tabellenzelle nichts
                    // (sein Befund am 2026-09-11: «change type button macht nichts»).*
                    surroundings: new Surroundings(actions: $barred[$node->id] ?? [], formId: $formId),
                )
            );
        }

        // ⚠️ *Die Hilfe eines wählbaren Werts steht klein daneben — sein Wort am 2026-10-29 an den Bauformen: «die tht unterschiede
        // kenne ich nicht … kannst das mal anpassen so das man das beim auswählen sieht». Nur an Konstanten: ein Ast, in den man
        // verschiebt, trägt Hilfe für seine Seite, nicht für den Dialog. Einmal für alle Zeilen gefragt (`CD-7`).*
        $konstanten = array_values(array_filter($nodes, static fn (Node $n): bool => $n->klasse === \Taxmod\Core\Model\NodeClass\Constant::class));

        foreach ($this->labels?->helpFor($konstanten, $locale) ?? [] as $id => $hilfe) {
            if (isset($cells[$id])) {
                $cells[$id] = $cells[$id]->followedBy(RenderResult::described(new \Taxmod\Core\Description\Hint($hilfe, beside: true)));
            }
        }

        return $cells;
    }

    /**
     * One record as a block — heading, its drawn form, its acts.
     *
     * ⚠️ **The form is drawn here and placed there**: the descent draws the fields and
     * {@see RecordRenderer} frames them.
     *
     * ⚠️ **This is how it was built and not what any decision requires** — the owner asked *«who told
     * you a renderer has no access to the registry?»* and the answer was **nobody.** *[D-159](90-decision-log.md)
     * says the narrower thing: «the descent has two inputs, **both loaded before it starts**», «a
     * descent that fetches per relation is N+1 by construction» and «the renderer never writes». **A
     * registry lookup is neither a fetch nor a write**, so nothing decided forbids a renderer from
     * descending. Three docblocks claimed it did, citing D-159, and then got quoted back as though
     * D-159 had said it — `PR-10`'s dangling rule, with a citation to make it look agreed.*
     *
     * @param list<Relation>         $relations  The model's attributes, in the order they are shown.
     * @param array<int, TypedValue> $values What this record holds, keyed by relation id.
     * @param list<Control>          $acts
     */
    /**
     * **Alle** Datensätze eines Knotens als **eine** Tabelle — eine Zeile je Satz.
     *
     * ⚠️ **Auf sein Wort:** *«Action sollte rechts sein, Record, Version davor, sodass wir eine schmale
     * Zeile bekommen. Würde alle Datensätze in eine Tabelle packen, ist kompakter und sieht besser aus.
     * Und zu welchem Knoten/Kante es gehört, würde ich auch noch vorne dran schreiben.»*
     *
     * ⚠️ **Die letzte Spalte ist nicht Deko, und das ist gemessen.** *An `Einheitenwert` stehen 23
     * Datensätze; **einer davon ist ein Teil** des Datensatzes von `__uv Resistor`, angehängt über die
     * Kante `resistance`. Er stand zwischen den anderen, ohne dass irgendetwas ihn unterschied — und er
     * ist kein Datensatz von `Einheitenwert` im gewöhnlichen Sinn, sondern ein Stück eines fremden.*
     *
     * ⚠️ **Ein Formular je Zeile, nicht eines für die Tabelle.** *Zwei Datensätze auf einem Schirm sind
     * zwei verschiedene Dinge, und ein Speichern darf nicht beide schreiben. Ein `<tr>` kann kein
     * `<form>` umschliessen, also steht es in der Aktionszelle und die Wertfelder nennen es über
     * `form="…"` — dieselbe Naht wie in der Feldzeile.*
     *
     * ```mermaid
     * flowchart LR
     *   S["je Satz: Werte, Vorspalten, Akte"] --> D["der Abstieg zeichnet die Felder"]
     *   D --> T["table: Vorspalten · Felder · Akte"]
     *   T --> R["record: Rahmen und Diagnose"]
     * ```
     *
     * @param list<Relation>                                                                                        $relations  Die Felder des Modells, in ihrer Reihenfolge.
     * @param list<array{id: int, values: array<int, TypedValue>, lead: array<string,string>, acts: list<Control>, submits: Submission}> $rows
     */
    public function recordsAsTable(
        Node $model,
        array $relations,
        array $rows,
        string $fieldPrefix = '',
        string $diagnostic = '',
        bool $developerMode = false,
        Purpose $purpose = Purpose::Edit,
        string $locale = '',
        Level $level = Level::Admin,
        /**
         * ⚠️ **Die Renderer-Diagnose, je Zelle** ([D-711](../../../docs/NewConcept/90-decision-log.md),
         * sein Wort: «je zelle»). *Gemessen am 2026-09-09 füllte sie niemand (TASK-085): der Rand hatte
         * die Worte, der Kern die Zeichnung, und keiner reichte dem anderen etwas. Jetzt bekommt der Rand
         * nach dem Zeichnen je Satz seine gezeichneten Felder und macht daraus den Text — die Worte
         * bleiben am Rand (`AR-2`), das Wissen, wer gezeichnet hat, im Kern.*
         *
         * @var (\Closure(list<array{id:int}>, list<list<RenderedField>>): string)|null
         */
        ?\Closure $diagnose = null,
    ): RenderResult {
        $gezeichnet = [];
        $vorne      = [];
        $akte       = [];
        $links      = [];

        // ⚠️ **Die Teile aller Sätze, vor dem Abstieg geladen** ([D-577](../../../docs/NewConcept/90-decision-log.md),
        // D-159, `CD-7`): *ein zusammengesetzter Wert ist ein eigener Satz, auf den der Besitzer zeigt — je Stufe eine Abfrage.*
        $unterbau = $this->subgraph($relations, self::TIEFSTENS);
        $teile    = $this->partsOfRecords(array_map(static fn (array $row): int => $row['id'], $rows), $relations, $unterbau);

        // ⚠️ *Die Sätze, auf die irgendeine Zeile zeigt, und eine Stufe tiefer, samt ihrer Knoten — in je einer Abfrage vor den Zeilen;
        // sonst liest die Zusammenfassung je Zeile nach ([D-814](../../../docs/NewConcept/90-decision-log.md)).*
        $verwiesen = [];
        $knoten    = [];

        foreach ($rows as $row) {
            foreach ($row['values'] as $wert) {
                if ($wert instanceof TypedValue && $wert->referenceSpace === ReferenceSpace::Record && $wert->reference !== null) {
                    $verwiesen[] = $wert->reference;
                }
            }
        }

        for ($stufe = 0; $stufe < 2 && $verwiesen !== []; $stufe++) {
            [, $werteVerwiesen] = $this->gemerkteSaetze($verwiesen);
            $verwiesen          = [];

            foreach ($werteVerwiesen as $zeilen) {
                foreach ($zeilen as $zeile) {
                    if ($zeile->value->reference === null) {
                        continue;
                    }

                    if ($zeile->value->referenceSpace === ReferenceSpace::Record) {
                        $verwiesen[] = $zeile->value->reference;
                    } elseif ($zeile->value->referenceSpace === ReferenceSpace::Node) {
                        $knoten[] = $zeile->value->reference;
                    }
                }
            }
        }

        $this->gemerkteKnoten($knoten);

        // ⚠️ *Die Werte aller Zeilen in **einer** Abfrage — ein mehrfacher Verweis liest je Satz alle seine Werte (D-859), und je Zeile
        // gefragt war das die Abfrage, die die Seitenlast gesprengt hat (gemessen: 27-mal auf einer Seite, `CD-7`).*
        $fehlend = array_values(array_filter(
            array_map(static fn (array $row): int => (int) $row['id'], $rows),
            fn (int $id): bool => $id !== 0 && ! isset($this->werteJeSatzGelesen[$id])
        ));

        if ($fehlend !== [] && $this->records !== null) {
            foreach ($this->records->valuesOfMany($fehlend) + array_fill_keys($fehlend, []) as $id => $zeilen) {
                $this->werteJeSatzGelesen[$id] ??= $zeilen;
            }
        }

        // D-1772/D-1771: a unit-value cell reads as its words with the prefix that fits and sorts by its reference value — all rows at once.
        $teilJeZeile = [];
        $auftrag     = [];

        foreach ($relations as $relation) {
            if ($relation->kind !== RelationKind::Composition || $relation->isSetting() || $relation->multiplicity->allowsMany()
                || $this->gemerkterKnoten($relation->toNodeId)?->klasse !== \Taxmod\Core\Model\NodeClass\UnitValue::class) {
                continue;
            }

            foreach ($rows as $row) {
                $teil = (int) ($teile[$row['id']][$relation->id][0]['id'] ?? 0);

                if ($teil !== 0) {
                    $teilJeZeile[$row['id']][$relation->id] = $teil;
                    $auftrag[$relation->id]['records'][]    = $teil;
                    $auftrag[$relation->id]['relation']     = $relation;
                }
            }
        }

        $teilWorte = $auftrag === [] ? [] : $this->summaryTextsOf(array_map(static fn (array $eines): array => $eines + ['ownWords' => true], array_values($auftrag)));
        $teilBezug = $auftrag === [] ? [] : $this->referenceValuesOf(array_merge(...array_map(static fn (array $eines): array => $eines['records'], array_values($auftrag))));

        // ⚠️ *In der Satztabelle steht von mehreren Medien nur ihre Anzahl (D-878) — der Merker gilt nur, solange die Zeilen gezeichnet werden.*
        $this->inSatztabelle = true;

        foreach ($rows as $row) {
            $formId = 'taxmod-record-' . $row['id'];

            // ⚠️ *Der Knoten selbst gilt als «schon besucht»: eine Einstellung, die auf ihn zeigt, würde
            // ihn sonst ein zweites Mal aufklappen ([OQ-133](../../../docs/NewConcept/91-open-questions.md)).*
            // ⚠️ **Eine Zeile darf nur anzeigen** ([D-785](../../../docs/NewConcept/90-decision-log.md)) — *sein Wort: «zeigen wir unten
            // die Records nur noch an und benutzen die Eingabe … oben». Eine solche Zeile trägt keine Feldnamen: sie schickt nichts ab.*
            $nurAnzeige = ($row['editable'] ?? true) === false;

            // ⚠️ **In der Tabelle steht ein zusammengesetzter Teil als Worte** ([D-889](../../../docs/NewConcept/90-decision-log.md),
            // sein Befund an der Adresse: *«das sieht auch nicht so schön aus»*) — *vier Eingaben in einer Zelle waren es vorher.
            // In der Filterzeile (Satz 0) bleibt die Zelle leer: über zusammengesetzte Felder filtert die Zeile ohnehin nicht (D-768).*
            $teilHier = $teilJeZeile[$row['id']] ?? [];
            $alsWorte = static fn (array $felder): array => array_map(
                static fn (RenderedField $feld): RenderedField => $feld->rows === [] || $feld->relation->isSetting() || $feld->isHidden()
                    ? $feld
                    : \Taxmod\Core\Renderer\ComplexRenderer::asWords(
                        $feld,
                        $row['id'] === 0,
                        isset($teilHier[$feld->relation->id]) ? (($teilWorte[$feld->relation->id][$teilHier[$feld->relation->id]] ?? null) ?: null) : null,
                        isset($teilHier[$feld->relation->id]) ? ($teilBezug[$teilHier[$feld->relation->id]] ?? '') : ''
                    ),
                $felder
            );

            $gezeichnet[] = $alsWorte($this->fieldsFor(
                $relations,
                $row['values'],
                $nurAnzeige ? Purpose::Display : $purpose,
                $fieldPrefix === '' || $nurAnzeige ? '' : $fieldPrefix . '[' . $row['id'] . ']',
                $locale,
                $level,
                ! $nurAnzeige,
                $formId,
                0,
                $unterbau,
                [$model->id => true],
                $teile[$row['id']] ?? [],
                // ⚠️ *Der Satz gehört diesem Knoten — ein Weg-Feld (D-751) rechnet aus ihm seine Kette.*
                $model->id,
                // ⚠️ *Und ein Sprung-Feld (D-769) setzt den Satz selbst als Filterwert ein.*
                recordId: $row['id']
            ));

            $vorne[] = $row['lead'];
            // *Ohne Akte beim Anzeigen kein leeres Formular je Zeile — die Sammeltabelle für Leser (D-955).*
            $akte[]  = $row['acts'] === [] && $purpose === Purpose::Display ? null : new \Taxmod\Core\Description\ActsForm($formId, $row['submits'], $row['acts']);
            // ⚠️ *Wohin die Anzahl eines 1..n-Teils führt: der Satz der Zeile, geöffnet an seiner Eingabe (D-825).*
            $links[] = (string) ($row['link'] ?? '');
        }

        $this->inSatztabelle = false;

        $tabelle = $this->renderers->byName(TableRenderer::NAME)->render(
            $model,
            new RenderContext(
                purpose: $purpose,
                value: TypedValue::nothing(),
                locale: $locale,
                level: $level,
                surroundings: new Surroundings(
                    records: $gezeichnet,
                    rowLead: $vorne,
                    rowActs: array_filter($akte) === [] ? [] : $akte,
                    rowLinks: $links
                ),
                // ⚠️ **Sonst käme der Umschalter nie an** (TASK-063). *Hier stand gar keine Angabe —
                // derselbe leere Zeichenkontext, den er am Kompaktrenderer gemeldet hat («compact mit
                // horizontal und ohne Label gewählt, aber gerendert wird vertikal»). `orientation` und
                // `with_label` hängen am **Satz des gewählten Renderers**, also holt sie
                // {@see self::withRendererValues()} und nicht die Kette des gezeichneten Knotens.*
                settings: $this->withRendererValues($model),
            )
        );

        $sections = [RecordRenderer::FORM => new Section('', '', piece: $tabelle->piece)];

        if ($diagnostic === '' && $diagnose !== null) {
            $diagnostic = (string) $diagnose($rows, $gezeichnet);
        }

        if ($diagnostic !== '') {
            $sections[RecordRenderer::DIAGNOSTIC] = new Section('', $diagnostic);
        }

        // ⚠️ *`submits: null` mit Absicht: der Rahmen zieht **kein** Formular um die Tabelle — jede Zeile
        // hat ihr eigenes. Ohne das lägen Formulare ineinander, was HTML verbietet.*
        return $this->renderers->byName(RecordRenderer::NAME)->render(
            $model,
            new RenderContext(
                purpose: $purpose,
                value: TypedValue::nothing(),
                locale: $locale,
                level: $level,
                surroundings: new Surroundings(sections: $sections),
                developerMode: $developerMode,
            )
        );
    }

    public function recordAsBlock(
        Node $model,
        array $relations,
        array $values,
        string $title,
        array $acts = [],
        ?Submission $submits = null,
        string $fieldPrefix = '',
        string $diagnostic = '',
        bool $developerMode = false,
        Purpose $purpose = Purpose::Edit,
        string $locale = '',
        Level $level = Level::Admin,
    ): RenderResult {
        // ⚠️ **Ein Datensatz wird immer als **Tabelle** gezeichnet, nicht mit dem Renderer des
        // Knotens.** *Auf sein Wort: «ich würde die Records immer als Tabelle zeigen, also Table-Renderer,
        // nicht den Renderer des Knotens».*
        //
        // ⚠️ **Und es ist dieselbe Regel, die für Einstellungen schon gilt** ([D-546](90-decision-log.md)):
        // *wie eine Sache **im Modelleditor** angeordnet wird, ist nicht die Anzeigewahl des Knotens. Der
        // Renderer des Knotens sagt, wie er einem **Leser** erscheint; hier arbeitet ein Autor an einer
        // Liste von Sätzen, und die liest sich als Tabelle. **Vorher konnte ein Knoten mit `compact` seine
        // Datensätze zu einer Zeile zusammenschieben** — dieselbe Ansicht, unbrauchbar geworden durch eine
        // Wahl, die für die Anzeige gedacht war.*
        $sections = [
            RecordRenderer::FORM => new Section(
                $title,
                '',
                piece: $this->nodeAsForm(
                    $model,
                    $relations,
                    $values,
                    $purpose,
                    $fieldPrefix,
                    $locale,
                    $level,
                    true,
                    TableRenderer::NAME
                )->piece
            ),
        ];

        if ($diagnostic !== '') {
            $sections[RecordRenderer::DIAGNOSTIC] = new Section('', $diagnostic);
        }

        return $this->renderers->byName(RecordRenderer::NAME)->render(
            $model,
            new RenderContext(
                purpose: $purpose,
                value: TypedValue::nothing(),
                locale: $locale,
                level: $level,
                surroundings: new Surroundings(actions: $acts, submits: $submits, sections: $sections),
                developerMode: $developerMode,
            )
        );
    }

    

    /**
     * Draw a node's attributes as rows — one renderer per attribute, the subject being the **relation**.
     *
     * ⚠️ **The attribute table was the last hand-built markup on the detail page**, which `R1`
     * forbids: *everything that is displayed must be a renderer.* The owner found it by asking for
     * the one thing it could not do — *the name of the attributes should be changeable*
     * ([D-376](90-decision-log.md)).
     *
     * ```mermaid
     * flowchart LR
     *   E["each attribute relation"] --> C["its multiplicity, drawn"]
     *   E --> T["its target's name"]
     *   E --> A["what may be done, from the boundary"]
     *   C & T & A --> R["the attribute renderer · one row"]
     * ```
     *
     * ⚠️ **`editable` carries *declared here*, and it is not a second fact.** An attribute may be
     * renamed exactly where it is declared, so the flag the renderer reads to decide *field or text*
     * is the same one that decides *own or inherited*. Two fields for one truth would drift.
     *
     * ⚠️ **The multiplicity is drawn by the settings side rather than built here** — it is an
     * ordinary setting on the relation ([D-351](90-decision-log.md)), and a second select composed in
     * this method would be the same control twice. *That is precisely the defect D-376 records: the
     * hand-built one had been posting to a field name nobody read since the settings panel moved.*
     *
     * @param  list<Relation>                  $relations     The attributes, in the order shown.
     * @param  array<int, list<Control>>       $actions   What may be done, keyed by **relation** id.
     * @param  array<int, Submission>          $submits   Where those go, keyed by relation id.
     * @param  int                             $declaredBy The node whose page this is — an
     *                                                    attribute is editable only on the node that
     *                                                    declares it.
     * @param  array<int, string>              $targetHrefs Where a target node is reached, keyed by
     *                                                    **node** id — not by relation id, because two
     *                                                    attributes pointing at one node share the
     *                                                    address.
     * @return list<RenderedField>
     */
    public function fieldRowsFor(
        array $relations,
        int $declaredBy,
        array $actions = [],
        array $submits = [],
        string $namePrefix = '',
        string $settingPrefix = '',
        string $locale = '',
        Level $level = Level::Admin,
        // ⚠️ *Hier standen `$settingActs`, `$settingSubmits` und `$settingsTitle` — die Zutaten des
        // Einstellungsblocks je Zeile, der mit [D-520](../../../docs/NewConcept/90-decision-log.md)
        // entfallen ist. **Sie waren danach reine Mitläufer**: der Aufrufer baute sie, die Methode nahm
        // sie an, und niemand las sie mehr.*
        array $targetHrefs = [],
        /**
         * ⚠️ **Der Wert je Angabe, damit die Zeile ihn zeigen kann** — *auf sein Wort: «ich verstehe
         * nicht, warum es nicht im Setting `Display Option` angezeigt wird, das ist genau dafür da».
         * Und das Konzept sagt dasselbe: «der Eingabemechanismus existiert bereits: die
         * Einstellungsseite».*
         *
         * @var array<int, TypedValue> Kanten-Id => Wert
         */
        array $values = [],
        /** ⚠️ *Der Namensvorsatz der Wertbedienungen — leer heisst «nur zeigen, nicht abschicken».* */
        string $valuePrefix = '',
        /**
         * ⚠️ *Das Formular, in das die Wertbedienungen gehören. **Nicht das der Zeile**: sein Wunsch war
         * ein Speichern oben und keiner je Wert — «Save in Fields sollte eigentlich auch über die Seite
         * gehen».*
         */
        string $pageForm = '',
        /**
         * ⚠️ *Die Teile je Trägerkante, geladen **vor** dem Zeichnen
         * ([D-159](../../../docs/NewConcept/90-decision-log.md)) — sonst zeigte die Wertspalte leere
         * Bedienelemente, obwohl im Teil ein Wert stand.*
         *
         * @var array<int, list<array{id: int, werte: array<int, TypedValue>}>>
         */
        array $parts = [],
        /**
         * Der Auswahldialog je Kante, fertig gezeichnet vom Rand -- TASK-029.
         *
         * @var array<int, string> Kanten-Id => Markup
         */
        array $targetChoosers = [],
        /**
         * Ob diese Zeilen ueberhaupt eine Wertspalte haben.
         *
         * WICHTIG: Fuer Felder aus, fuer Einstellungen an -- auf sein Wort: "die ganze Spalte
         * Value muss weg". Ein Feld ist Benutzerdaten, die in einem Datensatz stehen, nicht im
         * Modell; eine Einstellung ist Modelldaten, und ihr Wert gehoert hier gezeichnet
         * (D-546, D-548).
         */
        bool $showValue = true,
        /**
         * Welche Zeilen ihren Einstellungsbereich **aufgeklappt** zeigen — Kanten-Id ⇒ `true`.
         *
         * ⚠️ **Das ist die ganze Zusage aus [D-666](../../../docs/NewConcept/90-decision-log.md):**
         * *«Standard ist nicht ausgeklappt — das heisst auch nicht gelesen.» Eine Zeile, die hier
         * nicht steht, geht **nicht** durch {@see self::withModelValues()} und bekommt aus
         * {@see self::settingsFor()} nur «wie oft», das als Spalte an der Kante steht. Der Unterschied
         * ist messbar: keine Kette über Kante, Zielknoten und dessen Vorfahren
         * ([D-602](../../../docs/NewConcept/90-decision-log.md)), und im Markup steht kein einziges
         * Steuerelement des Bereichs.*
         *
         * @var array<int, bool>
         */
        array $expanded = [],
        /**
         * Die Worte des Randes für den aufgeklappten Bereich — Gruppennamen, «geerbt».
         *
         * ⚠️ *Der Kern kann kein Wort machen (`AR-2`, [OQ-087](../../../docs/NewConcept/91-open-questions.md)),
         * also reisen sie als `word:<key>` mit, wie in der Zeile selbst.*
         *
         * @var list<Control>
         */
        array $settingsWords = [],
    ): array {
        if ($relations === []) {
            return [];
        }

        $renderer = $this->renderers->byName(FieldRowRenderer::NAME);
        $resolved = $this->vonDenKanten($relations);
        $targets  = $this->gemerkteKnoten(array_map(static fn (Relation $e): int => $e->toNodeId, $relations));

        // ⚠️ One query for the whole table, not one per row (`CD-7`) — and through the ordinary
        // label walk, so an attribute's target reads the same here as it does anywhere else.
        $names = $this->labels === null
            ? []
            : $this->labels->forNodes(array_values($targets), SeededRole::Form, $locale);

        // ⚠️ **Die Kette des Knotens, an dem die Zeilen stehen — einmal, nicht je Zeile** (`CD-7`).
        // *Sie sagt der Wertspalte einer Einstellungszeile, ob der gezeigte Wert geerbt ist
        // ([D-689](../../../docs/NewConcept/90-decision-log.md): dann gesperrt) und von wem — und ob
        // er hier überhaupt zulässig ist ([D-687](../../../docs/NewConcept/90-decision-log.md)).*
        $knotenHier = $showValue && $valuePrefix !== '' && $declaredBy !== 0 ? $this->gemerkterKnoten($declaredBy) : null;
        $ketteHier  = $knotenHier === null ? [] : $this->withRendererValues($knotenHier);

        $rows = [];

        foreach ($relations as $relation) {
            $offen = $expanded[$relation->id] ?? false;

            // ⚠️ **Zugeklappt heisst nicht aufgelöst** ([D-666](../../../docs/NewConcept/90-decision-log.md)).
            // *`withModelValues()` geht für eine Kante die Kette über Ziel und Vorfahren
            // ([D-602](../../../docs/NewConcept/90-decision-log.md)); «wie oft» braucht sie nicht — das
            // ist eine **Spalte** der Kante ([D-351](../../../docs/NewConcept/90-decision-log.md)) und
            // liegt schon in `$resolved`. **Ein `display:none` hätte hier trotzdem gelesen**, und
            // genau das war der Beschluss.*
            $settings = $offen
                ? $this->withModelValues($resolved[$relation->id] ?? [], $relation)
                : ($resolved[$relation->id] ?? []);

            // The multiplicity, drawn once by the settings side and handed to the row.
            $configured = [];

            // ⚠️ **Die Angabe gehört ins Seitenformular, nicht ins Formular der Zeile** — *sein Befund:
            // «in Display Option hatte ich für Converter die `1..1`-Beziehung angegeben, das ist falsch,
            // ich wollte es in `0..1` ändern, kann es aber nicht mit dem Speichern-Knopf in der Seite
            // speichern.» **Gemessen war es genau das:** der Auswahlkasten nannte `taxmod-field-<Kante>`,
            // und den schickt nur die Diskette der Zeile ab. Ein `<tr>` kann kein `<form>` umschliessen,
            // aber `form="…"` darf jedes Formular nennen — also das der Seite, wie die Wertspalte längst.*
            //
            // ⚠️ **Und je Zeile ihr eigener Name, sonst gewinnt die letzte.** *Alle Zeilen hiessen
            // `taxmod_setting[multiplicity]`; in **einem** Formular wäre das eine Angabe für die ganze
            // Tabelle. Der Vorsatz trägt jetzt die Kanten-Id, wie es die Wertspalte schon tut.*
            //
            // ⚠️ **Dieselbe Angabe wie die Zeile selbst** ([D-376](../../../docs/NewConcept/90-decision-log.md)):
            // *eine geerbte Kante gehört dem Vorfahren, und «wie oft» hier zu ändern hiesse, es für alle
            // zu ändern — still. Die Zeile wusste es und gab es nicht weiter.*
            $rowSettings = $settingPrefix === '' ? '' : $settingPrefix . '[' . $relation->id . ']';
            $rowForm     = $pageForm === '' ? FieldRowRenderer::formFor($relation) : $pageForm;

            foreach ($this->settingsFor(
                $relation,
                $settings,
                Purpose::Edit,
                $rowSettings,
                $locale,
                $level,
                [],
                $rowForm,
                $relation->fromNodeId === $declaredBy,
                // ⚠️ *Zugeklappt: genau der eine Schlüssel, den die Zeile selbst zeigt.*
                // ⚠️ *Die drei Spalten der Kante stehen in der Zeile selbst — «readonly direkt an der kante» (D-735).*
                $offen ? [] : [EdgeColumn::MULTIPLICITY, EdgeColumn::READ_ONLY, EdgeColumn::UNIQUE],
                // ⚠️ *Der Knoten dieser Seite — er sagt, welcher Renderer hier gilt
                // ([D-682](../../../docs/NewConcept/90-decision-log.md)).*
                $declaredBy
            ) as $drawn) {
                $configured[$drawn->key] = $drawn;
            }

            // ⚠️ **Die Art ist in der eigenen Zeile änderbar** (TASK-066, [D-618](../../../docs/NewConcept/90-decision-log.md):
            // *«der benutzer legt fest»*). *Dasselbe Auswahlfeld wie beim Anlegen
            // ([D-665](../../../docs/NewConcept/90-decision-log.md): ein Auswahlfeld wird überall gleich
            // gezeichnet), unter dem Namen der Zeile — der Rand liest es neben «wie oft». Eine geerbte
            // Zeile zeigt die Art wie bisher als Wort: sie gehört dem Vorfahren.*
            if ($rowSettings !== '' && $relation->fromNodeId === $declaredBy) {
                $configured[self::KIND_KEY] = $this->kindChoice($relation, $rowSettings, $rowForm, $locale, $level, $settingsWords);
            }

            // ⚠️ **Der Bereich unter der Zeile, und er wird nur gezeichnet, wenn er offen ist**
            // ([D-666](../../../docs/NewConcept/90-decision-log.md)). *Gezeichnet von
            // {@see SettingsRenderer} — dem Einstellungsbereich, die es für genau diesen Zweck schon gibt —, damit
            // die Einstellungen einer Kante aussehen wie die eines Knotens und nicht wie eine zweite
            // Machart ([D-665](../../../docs/NewConcept/90-decision-log.md), `R1`).*
            //
            // ⚠️ *«wie oft» bleibt draussen: es steht als eigene Spalte in der Zeile, und zweimal
            // dasselbe Steuerelement ist genau der Mangel, den `R1` verbietet.*
            $bereich = ! $offen ? null : $this->settingsPanel(
                $relation,
                $configured,
                $settingsWords,
                $rowForm,
                $locale,
                $level,
                $relation->fromNodeId === $declaredBy
            );

            // ⚠️ **Der Wert der Angabe, gezeichnet vom gewöhnlichen Abstieg.** *Bei `Display Option`
            // steigt der in den Teil hinein und liefert **beide** Felder — `render` und `converter`;
            // sein Satz dazu: «es sollte ja auch das zweite Feld für Converter zu sehen sein». Bei
            // `read_only` kommt ein Schalter, bei `label_role` eine Auswahl.*
            //
            // ⚠️ *Ein Aufruf je Zeile, und er kostet keine Abfrage: die Kanten des Unterbaus holt
            // {@see self::subgraph()} in einer festen Zahl von Abfragen
            // ([D-159](../../../docs/NewConcept/90-decision-log.md)).*
            // ⚠️ **Die drei Einstellungen des aufgelösten Renderers stehen an *jedem* Knoten** — seine
            // Regel, wörtlich: *«jeder knoten hat einen renderer vater knoten kann ihn vorgeben aber
            // nicht definieren»*, und der Fall dazu: *«wenn ich ein bool haben und darunter ein
            // read_only kann ich am readonly sagen das er als checkbox dargestellt wird»*.
            //
            // ⚠️ **Gemessen am 2026-09-06:** *an `Base units` (eigene Wahl, Teil #11691, `chooser-dialog`)
            // standen `converter`, `label_role` und `with_label` da; an `Gramm` **keine der drei**, weil
            // sein Renderer nur geerbt ist (Satz #11693 am Elternknoten #4032, `reference`) und die Werte
            // im Satz des Renderers wohnen. **Und heran kam er auch nicht**: die Renderer-Liste an `Gramm`
            // hat einen Eintrag und ist ausgegraut.*
            //
            // ⚠️ *Der geliehene Teil trägt die Satz-Id `0`; {@see self::partBelow()} macht daraus die
            // Adresse des **Knotens**, und der eigene Teil entsteht beim ersten Schreiben
            // ([D-609](../../../docs/NewConcept/90-decision-log.md)).*
            $dieseTeile = $parts;

            $sperre = $knotenHier === null ? null : $this->sperreFuer($relation, $values, $ketteHier);

            $gezeichneterWert = ! $showValue ? [] : $this->fieldsFor(
                [$relation],
                $values,
                Purpose::Edit,
                $valuePrefix,
                $locale,
                $level,
                true,
                $pageForm,
                0,
                [],
                // ⚠️ *Der Knoten dieser Seite gilt als «schon besucht» — sonst klappt eine Einstellung,
                // die auf ihn selbst zeigt, ihn ein zweites Mal auf ([OQ-133](../../../docs/NewConcept/91-open-questions.md)).*
                [$declaredBy => true],
                $dieseTeile,
                // ⚠️ *Wessen Angaben hier stehen — damit die Renderer-Auswahl auf das eingeschränkt
                // werden kann, was **dieser** Knoten verträgt ([Zeile 92](../../../docs/NewConcept/97-implementation-plan.md#the-working-list)).*
                $declaredBy,
                // WICHTIG: Diese Wertspalte definiert den Typ, sie fuellt keinen Datensatz --
                // ein Feld auf eine Komposition (z.B. Adresse) bekommt hier keine eigene
                // Eingabezeile fuer ihre Glieder, nur eine Einstellungskante steigt ab.
                true
            );

            $context = new RenderContext(
                purpose: Purpose::Edit,
                value: TypedValue::nothing(),
                settings: $settings,
                locale: $locale,
                level: $level,
                editable: $relation->fromNodeId === $declaredBy,
                fieldName: $namePrefix === '' ? '' : $namePrefix . '[' . $relation->id . ']',
                surroundings: new Surroundings(
                    refersTo: $names[$relation->toNodeId] ?? null,
                    actions: $actions[$relation->id] ?? [],
                    // ⚠️ **The target's address, so the row can be a way *to* it.** The owner,
                    // 2026-08-26: *should have a jump link to the node.* Reading a model meant
                    // finding `BOM Position` in the tree by eye.
                    //
                    // ⚠️ *Keyed by the **target's** id and handed in, because a URL is a boundary
                    // fact (`CD-1`) and one lookup per row would be `CD-7`'s loop. The screen
                    // builds it from the same method the tree rows use.*
                    href: $targetHrefs[$relation->toNodeId] ?? null,
                    // WICHTIG: Der Auswahldialog dieser Zeile -- TASK-029. Er kommt fertig vom
                    // Rand, weil er URL und Nonce braucht, und wird nur durchgereicht.

                    submits: $submits[$relation->id] ?? null,
                    // ⚠️ *Das Formular der **Seite**, damit das Namensfeld mit ihr gespeichert wird —
                    // sein Wunsch: «Save in Fields sollte eigentlich auch über die Seite gehen». Leer
                    // heisst «keins», und dann nimmt die Zeile wieder ihr eigenes.*
                    formId: $pageForm,
                    // ⚠️ **Die Sperre aus [D-607](../../../docs/NewConcept/90-decision-log.md), hier
                    // nur weitergereicht.** *Die Regel wohnt an einer Stelle
                    // ({@see ModelValues::inheritanceBlocked()}); die Zeile kann sie nicht selbst
                    // stellen, weil sie den Knoten der Seite nicht kennt — genau dafür ist
                    // `$declaredBy` da. **Weggelassen wird die Zeile nicht**
                    // ([D-608](../../../docs/NewConcept/90-decision-log.md)).*
                    locked: false,
                    configured: $configured,
                    // ⚠️ **The same panel as a node's, drawn here and placed there** — so the attribute
                    // row cannot grow a settings list of its own.
                    //
                    // ⚠️ **The reason given here used to be «a renderer cannot call another renderer
                    // (D-159)», and that rule does not exist.** *[D-452](../../../docs/NewConcept/90-decision-log.md)
                    // withdrew it — [R5](../../../docs/NewConcept/30-renderer.md) says the opposite in
                    // the owner's own words, *«a renderer may work with trees and **call other
                    // renderers**»*, and D-159 says only that the descent's inputs are loaded before it
                    // starts. **The withdrawal reached two docblocks out of three and this was the
                    // third** — the same shape [D-469](../../../docs/NewConcept/90-decision-log.md)
                    // measured for documents, in code.*
                    //
                    // ⚠️ *The arrangement stands on its own merit and needs no rule: the panel is drawn
                    // **once** at this level and placed in every row, so there is one place that knows
                    // what a settings panel looks like. That is `R1`, not a prohibition.*
                    // ⚠️ **Hier stand der Einstellungsblock je Feldzeile, und er ist weg.** *Der
                    // Eigentümer: «wenn ich Settings unter einem Field aufklappe, habe ich immer noch
                    // den Settings-Renderer — kannst du den mal auskommentieren?» **Nach
                    // [D-518](../../../docs/NewConcept/90-decision-log.md) ist er eine Doppelung**:
                    // dieselben Angaben stehen jetzt als Feldzeilen im Settings-Block, gezeichnet vom
                    // Feldzeilen-Renderer — und `R1` erlaubt **eine** Art, eine Sache zu zeichnen.*
                    //
                    // ⚠️ *Die Mehrfachheit bleibt: sie hängt an `surroundings->configured` und hat ihre
                    // eigene Spalte in der Zeile, nicht diesen Block.*
                    // ⚠️ **Der gezeichnete Wert der Angabe** — *die Spalte, ohne die eine Einstellung
                    // nicht einzustellen war. Bei `Display Option` stehen hier beide Felder des Teils.*
                    //
                    // ⚠️ *Der **Teildatensatz** wird nicht hier angelegt, obwohl die Multiplizität
                    // `1..*` ihn verlangt: eine Seite anzusehen darf nichts schreiben. Er entsteht beim
                    // ersten Speichern, in {@see \Taxmod\Core\Service\DataEntry::putSettingAt()}.*
                    sections: array_merge(
                        // ⚠️ **Nur, wo es die Spalte gibt** ({@see self::fieldRowsFor()}'s
                        // `$showValue`) — sonst schriebe eine leer gezeichnete Feldzeile denselben
                        // Gedankenstrich, den eine Einstellung ohne Wert zeigt, in eine Tabelle,
                        // die den Kopf dafür gar nicht hat.
                        ! $showValue
                            ? []
                            : [
                                // ⚠️ *Der Haken zuerst, als eigene Spalte — sein Wort am 2026-09-10; leer, wo nichts gesperrt ist.*
                                FieldRowRenderer::OVERRIDE => new Section(
                                    '',
                                    '',
                                    piece: $this->overrideTick(
                                        $gezeichneterWert,
                                        $sperre,
                                        $valuePrefix === '' ? '' : $valuePrefix . '[' . $relation->id . ']',
                                        $pageForm,
                                        $settingsWords
                                    )
                                ),
                                FieldRowRenderer::VALUE => new Section(
                                    '',
                                    '',
                                    piece: $this->valueColumn(
                                        $gezeichneterWert,
                                        $sperre,
                                        $valuePrefix === '' ? '' : $valuePrefix . '[' . $relation->id . ']',
                                        $pageForm,
                                        $settingsWords
                                    )
                                ),
                            ],
                        // WICHTIG: Der Auswahldialog dieser Zeile -- TASK-029. Er kommt fertig vom
                        // Rand, weil er URL und Nonce braucht (CD-1), und wird durchgereicht.
                        isset($targetChoosers[$relation->id])
                            ? ['target-chooser' => new Section('', $targetChoosers[$relation->id])]
                            : [],
                        // ⚠️ *Nur wenn aufgeklappt. Die Abwesenheit des Abschnitts **ist** die
                        // Aussage «nicht gelesen» — die Zeile zeichnet dann keine zweite Zeile.*
                        $bereich === null
                            ? []
                            : [FieldRowRenderer::SETTINGS => new Section('', '', piece: $bereich->piece)]
                    )
                ),
            );

            $rows[] = new RenderedField(
                $relation,
                null,
                $renderer->name(),
                $renderer->render($relation, $context),
                false
            );
        }

        return $rows;
    }

    /**
     * Ein Wort, das der Rand übersetzt hat — leer, wenn er keins geschickt hat.
     *
     * ⚠️ *Der Kern kann kein Wort machen (`AR-2`), also reisen sie als `word:<key>`, wie «own» und
     * «inherited» in der Feldzeile längst. **Leer statt Schlüssel:** ein `title`, in dem der Schlüssel
     * steht, ist eine Programmierausgabe an einem Ort, an dem ein Satz stehen sollte.*
     *
     * @param list<Control> $woerter
     */
    /**
     * Ob die Wertspalte dieser Einstellungszeile gesperrt ist — und von wem der Wert kommt.
     *
     * ⚠️ **Geerbt heisst gesperrt** ([D-689](../../../docs/NewConcept/90-decision-log.md)): *ein Wert,
     * der hier nur **gezeigt** wird, darf nicht aussehen wie einer, der hier gesetzt ist — genau so
     * entstand sein Befund «in der gui eine default schalterstellung steht diese aber nicht
     * gespeichert ist». Eigen ist, was im `default`-Satz dieses Knotens steht (`$values`); alles
     * andere, was die Kette liefert, ist geerbt.*
     *
     * @param  array<int, TypedValue>              $values Die eigenen Werte des Knotens, je Kante.
     * @param  array<string, ResolvedSetting>      $kette  Die Kette des Knotens, je Schlüssel.
     * @return array{von: string, wert: string}|null
     */
    private function sperreFuer(Relation $relation, array $values, array $kette): ?array
    {
        if (! $relation->isSetting() || isset($values[$relation->id])) {
            return null;
        }

        $angabe = $kette[$relation->name] ?? null;

        if ($angabe === null || ! $angabe->isLocked() || $angabe->value->isNothing()) {
            return null;
        }

        $text = (string) ($angabe->value->text ?? '');

        return [
            'von'        => (string) ($this->gemerkterKnoten($angabe->fromOwnerId)?->name ?? ''),
            'wert'       => $text !== '' ? $text : $angabe->value->describe(),
            // Woran der geerbte Wert im gezeichneten Auswahlfeld zu erkennen ist: als Wert oder als Beschriftung.
            'kandidaten' => array_values(array_filter([$text, (string) ($angabe->value->reference ?? '')], static fn (string $k): bool => $k !== '')),
        ];
    }

    /**
     * Die Wertspalte — und bei einem geerbten Wert die Sperre, der Haken und die Herkunft darum herum.
     *
     * ⚠️ **Im Konflikt fällt die Sperre von selbst** ([D-688](../../../docs/NewConcept/90-decision-log.md),
     * [D-689](../../../docs/NewConcept/90-decision-log.md)): *ist der geerbte Wert hier nicht zulässig,
     * zeigt die Auswahl den Typ-Standard als gewählt und nicht ihn — dann steht die Zeile offen, der
     * Haken ist gesetzt, und der Satz daneben nennt, was ersetzt wurde. Gelesen wird das am
     * gezeichneten Steuerelement, weil dort und nirgends sonst die Menge steht, aus der hier gewählt
     * werden darf.*
     *
     * @param list<RenderedField> $gezeichnet
     * @param array{von: string, wert: string}|null $sperre
     * @param list<Control> $woerter
     */
    private function valueColumn(array $gezeichnet, ?array $sperre, string $feldName, string $formId, array $woerter): ?\Taxmod\Core\Description\Describes
    {
        if ($gezeichnet === []) {
            return null;
        }

        $stueck = $gezeichnet[0]->result->piece();

        if ($sperre === null || $feldName === '') {
            return $stueck;
        }

        $automatisch = $this->automatischGewaehlt($stueck, $sperre);

        // ⚠️ *Der Haken steht nicht mehr hier, sondern vorn in der Zeile, als eigene Spalte
        // ({@see self::overrideTick()}) — sein Wort: «als richtige spalte».*
        return new \Taxmod\Core\Description\InheritedValue(
            $stueck,
            $automatisch,
            $automatisch ? $this->satzAus($woerter, 'automatic', $sperre['wert']) : $this->satzAus($woerter, 'inherited_from', $sperre['von'])
        );
    }

    /**
     * Der Haken «hier überschreibe ich» für die erste Spalte der Zeile — keiner, wo nichts gesperrt ist.
     *
     * ⚠️ **Sein Wort am 2026-09-10:** *«das override tickfeld mal an den anfang der setting zeile und als
     * richtige spalte».* *Derselbe Haken wie vorher, dieselbe Adresse (`<Feld>_override[...]`), nur nicht
     * mehr hinter dem Steuerelement. Ob er vorgesetzt ist, sagt dasselbe Merkmal wie bei der Wertspalte:
     * ein geerbter Eintrag, den die Stelle nicht zulässt, ist automatisch ersetzt ([D-688](../../../docs/NewConcept/90-decision-log.md)).*
     */
    private function overrideTick(array $gezeichnet, ?array $sperre, string $feldName, string $formId, array $woerter): ?\Taxmod\Core\Description\OverrideTick
    {
        if ($gezeichnet === [] || $sperre === null || $feldName === '') {
            return null;
        }

        return new \Taxmod\Core\Description\OverrideTick(
            (string) preg_replace('/^([A-Za-z_]+)/', '$1_override', $feldName),
            $formId,
            $this->automatischGewaehlt($gezeichnet[0]->result->piece(), $sperre),
            $this->wortAus($woerter, 'override')
        );
    }

    /**
     * Ob der Wähler einen Eintrag als gewählt zeigt, den die Sperre nicht als geerbten Kandidaten kennt (D-688).
     *
     * ⚠️ *Nur das **erste** Auswahlfeld ist die Wahl — darunter stehen die Untereinstellungen des Gewählten mit ihren eigenen gewählten
     * Einträgen. **Automatisch ist die Zeile, wenn das Auswahlfeld etwas anderes als gewählt zeigt als die Kette liefert**: dann hat
     * {@see RendererRegistry::chosenFor()} den geerbten Namen verworfen und den Typ-Standard eingesetzt. Gelesen an der Beschreibung des
     * Auswahlfelds (A19), nicht mehr an seinem Markup.*
     */
    private function automatischGewaehlt(\Taxmod\Core\Description\Describes $stueck, array $sperre): bool
    {
        $wahl = self::firstChoosing($stueck);

        if ($wahl === null) {
            return false;
        }

        $gewaehlt = null;

        if ($wahl->mayBeNothing && ($wahl->now === null || $wahl->now === '')) {
            $gewaehlt = ['', $wahl->nothingWord];
        } else {
            foreach ($wahl->options as $wert => $wort) {
                // *R30: mit genau einer Möglichkeit ist sie die Antwort und steht gewählt da.*
                if ($wahl->now === (string) $wert || ($wahl->decided && ! $wahl->mayBeNothing && count($wahl->options) === 1)) {
                    $gewaehlt = [(string) $wert, $wort];
                    break;
                }
            }
        }

        return $gewaehlt !== null
            && ! in_array(trim($gewaehlt[0]), $sperre['kandidaten'], true)
            && ! in_array(trim($gewaehlt[1]), $sperre['kandidaten'], true);
    }

    /** Das erste Auswahlfeld eines beschriebenen Steuerelements, in der Reihenfolge, in der es dasteht. */
    private static function firstChoosing(\Taxmod\Core\Description\Describes $stueck): ?\Taxmod\Core\Description\Choosing
    {
        if ($stueck instanceof \Taxmod\Core\Description\Choosing) {
            return $stueck;
        }

        foreach ($stueck instanceof \Taxmod\Core\Description\Sequence ? $stueck->pieces : ($stueck instanceof \Taxmod\Core\Description\Locked ? [$stueck->inner] : []) as $teil) {
            if (($wahl = self::firstChoosing($teil)) !== null) {
                return $wahl;
            }
        }

        return null;
    }

    /** Ein Satz des Randes mit `%s` für einen Namen — oder der Name allein, wo der Rand keinen schickte. */
    private function satzAus(array $woerter, string $schluessel, string $name): string
    {
        $vorlage = $this->wortAus($woerter, $schluessel);

        return str_contains($vorlage, '%s') ? sprintf($vorlage, $name) : trim($vorlage . ' ' . $name);
    }

    /**
     * Die Art einer eigenen Feldzeile als Auswahlfeld — drei Werte, die der Benutzer festlegt.
     *
     * ⚠️ *[D-639](../../../docs/NewConcept/90-decision-log.md): die Kantenart ist eine Spalte mit drei
     * Werten; [D-618](../../../docs/NewConcept/90-decision-log.md): der Benutzer legt sie fest. Die
     * Wörter sind die Werte selbst — so stehen sie auch im Anlegeformular und in der Spalte «Kind».*
     */
    private function kindChoice(Relation $relation, string $rowSettings, string $formId, string $locale, Level $level, array $woerter = []): RenderedSetting
    {
        $options = [];

        // ⚠️ **Zwei Kantenklassen** ([D-715](../../../docs/NewConcept/90-decision-log.md)): *`setting` wird nicht mehr
        // angeboten. Die Art lebt nur noch an der geparkten Kante `position` der Wurzel (Modell 2.4 offen).*
        foreach (RelationKind::cases() as $kind) {
            if ($kind === RelationKind::Setting) {
                continue;
            }

            $options[$kind->value] = $kind->value;
        }

        // ⚠️ **Ein wartender Artwechsel** ([D-699](../../../docs/NewConcept/90-decision-log.md)): *der Rand
        // sagt als Wort, welche Art gewünscht war und was sie kostet; die Zeile zeigt sie vorgewählt,
        // den Satz und den Haken «ich bestätige». Ohne Haken bleibt beim nächsten Speichern alles.*
        $gewuenscht = $this->wortAus($woerter, 'kind_target:' . $relation->id);
        $satz       = $this->wortAus($woerter, 'kind_pending:' . $relation->id);
        $wartend    = $gewuenscht !== '' && RelationKind::tryFrom($gewuenscht) !== null;

        $setting = new ResolvedSetting(self::KIND_KEY, TypedValue::ofText($wartend ? $gewuenscht : $relation->kind->value), $relation->id, true);

        $auswahl = $this->renderers->byName(ChoiceRenderer::NAME)->render(
            $relation,
            new RenderContext(
                purpose: Purpose::Edit,
                value: $setting->value,
                settings: [],
                locale: $locale,
                level: $level,
                fieldName: $rowSettings . '[' . self::KIND_KEY . ']',
                surroundings: new Surroundings(options: $options, mayBeNothing: false, formId: $formId)
            )
        );

        if ($wartend) {
            $auswahl = RenderResult::described(new \Taxmod\Core\Description\Sequence(
                $auswahl->piece(),
                new \Taxmod\Core\Description\KindConfirm($rowSettings . '[' . self::KIND_CONFIRM_KEY . ']', $formId, $this->wortAus($woerter, 'kind_confirm'), $satz)
            ));
        }

        return new RenderedSetting(
            self::KIND_KEY,
            SettingShape::ARegisteredName,
            null,
            $setting,
            $auswahl,
            ChoiceRenderer::NAME
        );
    }

    private function wortAus(array $woerter, string $schluessel): string
    {
        foreach ($woerter as $control) {
            if ($control->name === 'word:' . $schluessel) {
                return $control->label;
            }
        }

        return '';
    }

    /**
     * Die Einstellungen **einer Verwendungsstelle**, für sich allein gezeichnet — der Rückweg.
     *
     * ```mermaid
     * flowchart LR
     *   R["der Rand: «diese Zeile wurde aufgeklappt»"] --> K[this]
     *   K --> A["Auflösung über Kante, Ziel, Vorfahren"]
     *   A --> P["der Einstellungsbereich · SettingsRenderer"]
     * ```
     *
     * ⚠️ **Das ist der erste Fall von [D-627](../../../docs/NewConcept/90-decision-log.md) in Code**,
     * *und deshalb ist der Zuschnitt so eng: der Rand stellt fest, **dass** etwas geschah — eine Zeile
     * wurde aufgeklappt — und fragt den Kern nach dem, was dazugehört. **Keine WordPress-Eigenheit
     * kommt herein** (`CD-1`): eine Kanten-Id, ein Knoten, zwei Namensvorsätze und die Worte, die der
     * Rand übersetzt hat. **Ein allgemeines Ereignissystem ist das hier ausdrücklich nicht** — es ist
     * die eine Naht, an der ein zweiter Fall ansetzen kann.*
     *
     * ⚠️ **Und es ist die einzige Stelle, die auflöst, wenn eine Zeile allein nachgeholt wird**
     * ([D-666](../../../docs/NewConcept/90-decision-log.md)): *für die Seite tut es
     * {@see self::fieldRowsFor()}, und beide enden in derselben Einstellungsbereich — eine Machart, nicht zwei
     * ([D-665](../../../docs/NewConcept/90-decision-log.md), `R1`).*
     *
     * @param list<Control> $words Die Worte des Randes, als `word:<key>`.
     */
    public function settingsPanelForUseSite(
        Relation $relation,
        int $declaredBy,
        string $fieldPrefix = '',
        string $formId = '',
        array $words = [],
        string $locale = '',
        Level $level = Level::Admin,
    ): RenderResult {
        $editable   = $relation->fromNodeId === $declaredBy;
        $settings   = $this->withModelValues($this->vonDenKanten([$relation])[$relation->id] ?? [], $relation);
        $configured = [];

        foreach ($this->settingsFor(
            $relation,
            $settings,
            Purpose::Edit,
            $fieldPrefix,
            $locale,
            $level,
            [],
            $formId,
            $editable
        ) as $drawn) {
            $configured[$drawn->key] = $drawn;
        }

        return $this->settingsPanel($relation, $configured, $words, $formId, $locale, $level, $editable);
    }

    /**
     * Dieselbe Frage mit den Kanten — und mit der Kette des **Gewählten**.
     *
     * ⚠️ **Zwei Lücken auf einmal, beide gemessen** ([D-682](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *(1) **Die Kette des Gewählten, nicht die des Kantenziels.** Sein Satz, der es entscheidet:
     * «aber das ist doch eine einstellung am renderer». `with_label` hängt an `render with label`,
     * `orientation` an `compact` — beide **unter** dem Kantenziel `Renderer`, und die Auskunft ging
     * vom Ziel nur nach oben. **Gemessen boten `Root`, `Model` und `Kontact` nur `converter` an**,
     * während `Parts List` alle drei zeigte — dort lag ein Teil, dessen Werte ohnehin schon
     * dastanden. Sein Wort dazu: «und nur weil ich ihn schon mal den rendere geändert habe wird er
     * richtig angezeigt».*
     *
     * ⚠️ *(2) **Ein Name ohne Aufzählungsfall kommt trotzdem durch.** `label_role` ist an der Kante
     * erklärt und war keiner der dreizehn Fälle in {@see SettingKey} — also fiel er lautlos heraus.
     * Was er ist, sagt jetzt seine eigene Kante ({@see ModelValues::declaredSettingEdges()}).*
     *
     * @return array<string, ?SettingKey> Name → sein Aufzählungsfall, oder `null`, wenn er keinen hat.
     */
    private function zutreffendeKanten(Node|Relation $node, ?SimpleType $subject, int $forNode = 0): array
    {
        $istKante = $node instanceof Relation;

        // ⚠️ **Seit Schritt 4 des Bauplans sagt der Vertrag, was es zu zeichnen gibt** ([D-712](90-decision-log.md),
        // Anforderung 2.4.2): *die Attribute der Knotenklasse, dazu die des gewählten Renderers —
        // keine Kante, kein Schlüssel. `null` als Wert heisst «kein Kantenobjekt», wie bei den Spalten.*
        $aus = [];

        if ($this->resolver !== null) {

            if ($istKante) {
                foreach (EdgeColumn::all() as $spalte) {
                    $aus[$spalte] = null;
                }
            }

            foreach (array_keys($this->attributesDrawnFor($node)) as $name) {
                $aus[$name] = null;
            }

            // ⚠️ *Die Hakenliste der erlaubten Kinder ([D-697](90-decision-log.md)) hängt noch an
            // einer Einstellungskante und ihren Sätzen — sie bleibt gezeichnet, bis Schritt 7 die
            // Kanten fallen lässt und `erlaubte_praefixe` (Anforderung 3.6.5) sie ablöst.*

            return $aus;
        }

        return $aus;
    }

    /**
     * Die Einstellungsbereich selbst — **eine Stelle, damit es eine Machart bleibt** (`R1`).
     *
     * ⚠️ *«wie oft» bleibt draussen: es hat seine eigene Spalte in der Zeile
     * ([D-351](../../../docs/NewConcept/90-decision-log.md)), und zweimal dasselbe Steuerelement ist
     * genau der Mangel, den [D-376](../../../docs/NewConcept/90-decision-log.md) gekostet hat.*
     *
     * ⚠️ *Kein `submits`, also **kein eigenes Formular**: die Steuerelemente nennen über `form="…"`
     * das Formular der Seite, und gespeichert wird oben
     * ([D-392](../../../docs/NewConcept/90-decision-log.md)).*
     *
     * @param array<string, RenderedSetting> $configured
     * @param list<Control>                  $words
     */
    /**
     * Der Einstellungsbereich eines **Knotens** — seine Attribute aus dem Vertrag, mit dem gewählten
     * Renderer und dessen Attributen (Schritt 4/5 des Bauplans, [D-712](90-decision-log.md)).
     *
     * ⚠️ *Leer ohne Auflöser: dann zeichnet die Seite ihre Einstellungen noch als Feldzeilen der
     * Einstellungskanten, wie bis Schritt 4.*
     *
     * @param array<string, string> $words
     */
    public function settingsPanelForNode(
        Node $node,
        string $fieldPrefix = '',
        string $formId = '',
        array $words = [],
        string $locale = '',
        Level $level = Level::Admin,
    ): RenderResult {
        if ($this->resolver === null) {
            return RenderResult::nothing();
        }

        $configured = [];

        foreach ($this->settingsFor($node, $this->settingsForNode($node), Purpose::Edit, $fieldPrefix, $locale, $level, [], $formId) as $drawn) {
            $configured[$drawn->key] = $drawn;
        }

        return $this->settingsPanel($node, $configured, $words, $formId, $locale, $level, true);
    }

    private function settingsPanel(
        Node|Relation $relation,
        array $configured,
        array $words,
        string $formId,
        string $locale,
        Level $level,
        bool $editable,
    ): RenderResult {
        // ⚠️ *«Wie oft» und die Art stehen in eigenen Zellen der Feldzeile; `read_only` bleibt im
        // Bereich, als Schalter ([D-714](90-decision-log.md)).*
        // ⚠️ **Die drei Spalten der Kante stehen in der Zeile selbst (D-735) und nicht noch einmal hier** — sein Befund am
        // 2026-09-12: «read only verschwindet nach Speichern, das hatten wir jetzt schon mehrfach». *Gemessen: die offene Zeile
        // trug `read_only` und `unique` zweimal unter einem Namen — die Spalte und die Kopie im Bereich —, und der Browser schickt
        // die zweite, deren verborgene 0. Der Wächter schickt die Seite seither wie ein Browser (D-754).*
        unset($configured[EdgeColumn::MULTIPLICITY], $configured[EdgeColumn::READ_ONLY], $configured[EdgeColumn::UNIQUE], $configured[self::KIND_KEY]);

        if ($configured === []) {
            return RenderResult::nothing();
        }

        return $this->renderers->byName(SettingsRenderer::NAME)->render(
            $relation,
            new RenderContext(
                purpose: Purpose::Edit,
                value: TypedValue::nothing(),
                locale: $locale,
                level: $level,
                editable: $editable,
                surroundings: new Surroundings(
                    actions: $words,
                    configured: $configured,
                    formId: $formId,
                ),
            )
        );
    }

    /**
     * Draw the settings resolved for a node — the settings side, through the renderers.
     *
     * ⚠️ **This is [R20a](30-renderer.md#r20a--the-detail-view-is-not-a-special-screen) applied
     * where it had not been.** *The settings side is a series of attributes rendered under the edit
     * purpose*, and it was printing key and value as text because nothing said what type a
     * setting's own value has. {@see SettingKey::typeFor()} says it, and the same renderers that
     * draw a record draw this — so there is no second way to draw a field.
     *
     * ⚠️ **Three rows come back undrawn, each for its own honest reason:** a **choice** wants a
     * chooser and none is built; a **free key** has no type the engine can know; and a *borrowing*
     * key on a subject with no type of its own has no shape to be drawn in.
     *
     * @param  array<string, \Taxmod\Core\Model\ResolvedSetting> $resolved
     * @return list<RenderedSetting>
     */
    public function settingsFor(
        Identity $node,
        array $resolved,
        Purpose $purpose = Purpose::Display,
        string $fieldPrefix = '',
        string $locale = '',
        Level $level = Level::Admin,
        array $choices = [],
        string $formId = '',
        /**
         * ⚠️ *Ob eine Angabe **hier** geändert werden darf — an einer geerbten Kante nicht
         * ([D-376](../../../docs/NewConcept/90-decision-log.md)). Vorgabe `true`, damit die
         * Aufrufstellen unverändert bleiben, die eine eigene Sache zeichnen.*
         */
        bool $editable = true,
        /**
         * ⚠️ **Welche Schluessel ueberhaupt gezeichnet werden — leer heisst «alle».**
         *
         * *Das ist der Ort, an dem [D-666](../../../docs/NewConcept/90-decision-log.md)s «nicht
         * gelesen» wirksam wird: eine **zugeklappte** Feldzeile braucht genau einen Schluessel,
         * «wie oft», und der steht als Spalte an der Kante selbst. Ohne diese Schranke materialisiert
         * die Schleife unten jeden Schluessel, der auf das Ziel zutrifft, und zeichnet ihn — dreizehn
         * Steuerelemente je Zeile, die niemand sieht.*
         *
         * @var list<string>
         */
        array $onlyKeys = [],
        /**
         * ⚠️ **Der Knoten, an dem diese Zeile steht** — *für die Kette des Gewählten
         * ([D-682](../../../docs/NewConcept/90-decision-log.md)). Ohne ihn lässt sich nicht fragen,
         * welcher Renderer hier **gilt**, und die Einstellungen eines geerbten bleiben unsichtbar.*
         */
        int $forNode = 0,
    ): array {
        // ⚠️ **A use site is configured too, and its type is its target's.** [C8](../../../docs/NewConcept/10-domain-core.md)
        // gives an relation settings of its own and [D-091](90-decision-log.md) resolves them the same
        // way; what differs is only where the type comes from — a node *is* the type, an relation
        // *points* at it. *Until the attribute renderer wanted the multiplicity drawn, nothing had
        // ever asked this method about an relation, so the narrower signature had never been wrong.*
        $subject = $node instanceof Relation ? $this->typeAt($node) : $this->typeOfNode($node);

        // ⚠️ **Every key that applies, not only the ones somebody wrote.** The owner, on an `int`
        // node whose chain was empty: *the settings that belong firmly to the data type — min,
        // max, step — should be shown as such.* An unset key becomes a row with an empty control
        // and `setHere = false`, which is the truth about it: nothing along the chain has said.
        //
        // ⚠️ **Aber «zutreffend» sagt das Modell und nicht der Kode** — *sein Befund am 2026-09-06:
        // «auch scheinen es einfach alle Einstellungen zu sein, nicht nur die vom Typ Text».
        // {@see SettingKey::applyingTo()} beantwortet die Frage «lässt sich dafür ein Steuerelement
        // zeichnen», und das lässt sich für fast jeden Schlüssel — deshalb standen `min`, `max`,
        // `step`, `factor` und `offset` an einem Textfeld. **Zutreffend ist, was an der Kette als
        // Kante erklärt ist** ({@see ModelValues::declaredSettingKeys()}), und das ist der Weg, den
        // [D-529](../../../docs/NewConcept/90-decision-log.md) vorschreibt.*
        //
        // ⚠️ *Ohne `ModelValues` bleibt es bei der alten Auskunft: eine Vorschau ohne Modellzugang
        // hat keine Kette zu fragen, und eine leere Einstellungsbereich wäre dort die falschere Antwort.*
        //
        // ⚠️ **`multiplicity` applies only to an relation** and is the one key that does (D-351) — a
        // node describes a thing, and a thing has no multiplicity. *Sie hängt als **Spalte** an der
        // Kante und ist deshalb nirgends als Kante erklärt — sie käme aus dem Modell nie zurück.*
        // ⚠️ *Über die **Namen** und nicht über die Aufzählung: ein im Modell erklärter Schlüssel
        // ohne Fall in {@see SettingKey} soll eine Zeile bekommen wie jeder andere
        // ([D-682](../../../docs/NewConcept/90-decision-log.md)).*
        $kanten = $this->zutreffendeKanten($node, $subject, $forNode);

        foreach (array_keys($kanten) as $name) {
            $resolved[$name] ??= new ResolvedSetting($name, TypedValue::nothing(), 0, false);
        }

        // ⚠️ *Die Schranke wirkt **nach** dem Auffüllen und nicht davor: was der Aufrufer verlangt,
        // soll er auch dann bekommen, wenn niemand es geschrieben hat — eine leere Zeile ist die
        // Wahrheit über den Schlüssel ([D-266](90-decision-log.md)).*
        if ($onlyKeys !== []) {
            $resolved = array_intersect_key($resolved, array_flip($onlyKeys));
        }

        // ⚠️ **In der Reihenfolge des Vertrags, nicht des Alphabets** ([D-736](../../../docs/NewConcept/90-decision-log.md)) — *sein
        // Befund: «min und max sollten vertauscht sein». Was der Vertrag nicht kennt, kommt danach, alphabetisch.*
        $reihenfolge = $node instanceof Node || $node instanceof Relation ? array_flip(array_keys($this->attributesDrawnFor($node))) : [];
        uksort($resolved, static fn (string $a, string $b): int => (($reihenfolge[$a] ?? PHP_INT_MAX) <=> ($reihenfolge[$b] ?? PHP_INT_MAX)) ?: strcmp($a, $b));

        $drawn = [];

        // ⚠️ **`hide` puts the renderer out of force** ([D-399](90-decision-log.md)). The owner:
        // *`hide` would have to override the renderer — so **no renderer is valid**, because it is
        // not used here; the field should then be greyed out.* **This is the honest answer to an
        // empty renderer**, and it narrows [D-352](90-decision-log.md) rather than breaking it: a
        // renderer is always resolved *where something is drawn*, and a hidden field draws nothing.
        //
        // ⚠️ *Read with `($a['x'] ?? null)?->y` and never `$a['x']?->y` — the second warns on a
        // missing key, which is a bug that was written two files from this line on 2026-08-26.*
        // ⚠️ **Read off the subject now** ([D-457](90-decision-log.md)): `hide` is a column on
        // {@see \Taxmod\Core\Model\Identity}, so there is no resolved setting to ask.
        //
        // ⚠️ **And [D-399](90-decision-log.md)'s second half is narrowed away by [D-448](90-decision-log.md)**:
        // *a hidden **node** has a renderer choice like any other, so the greying lost its ground.*
        // What survives is the case this line was written for — **a hidden placement draws nothing,
        // so «which renderer draws it» has no answer to force.*
        // ⚠️ *`$hidden` stood here, read for [D-399](90-decision-log.md)'s greying. With
        // [D-448](90-decision-log.md) the greying is gone, and so is its reader — a variable that
        // decides nothing is the dead code `CLAUDE.md` forbids outright.*

        foreach ($resolved as $key => $setting) {
            // ⚠️ **Die zwei Spalten der Kante zuerst** ([D-713](90-decision-log.md), [D-714](90-decision-log.md)):
            // *keine Schlüssel, keine Kanten — Spalten, und als solche gezeichnet. Nur «wie oft» folgt
            // dem Besitzer der Kante ([D-376](90-decision-log.md)); `read_only` gehört der Stelle.*
            if ($node instanceof Relation && $key === EdgeColumn::MULTIPLICITY) {
                $drawn[] = $this->drawMultiplicity($node, $setting, $purpose, $fieldPrefix, $locale, $level, $subject, $formId, $editable);

                continue;
            }

            if ($node instanceof Relation && ($key === EdgeColumn::READ_ONLY || $key === EdgeColumn::UNIQUE)) {
                $drawn[] = $this->drawEdgeSwitch($node, $key, $setting, $purpose, $fieldPrefix, $locale, $level, $subject, $formId);

                continue;
            }

            $shape = SettingShape::Words;

            // ⚠️ **A choice is drawn now, by the choice renderer** — it was one of three rows that
            // came back undrawn, and the honest reason was *a chooser wants a set and none is
            // built*. It is built, so the reason is gone. *The other two remain honest: a free key
            // has no type the engine can know, and a borrowing key on a subject with no type of its
            // own has no shape to be drawn in.*

            // A free key, or a borrowed type the subject does not have. Nothing is drawn, and the
            // caller is told which of the two it is by the shape.
            // ⚠️ **Ein im Modell erklärter Schlüssel ist ein Feld und wird als eines gezeichnet**
            // ([D-529](../../../docs/NewConcept/90-decision-log.md)). *Sein Bau: «knoten -> relation
            // typ setting -> type». **Eine Einstellung *ist* eine Kante auf einen Typ**, also weiss
            // ihre eigene Kante, was zu zeichnen ist — `label_role` zeigt auf `Label roles` und wird
            // eine Auswahl, `with_label` auf `Boolean` und wird ein Schalter.*
            //
            // ⚠️ **Hier stand eine leere Zeile für jeden Namen, den die Aufzählung nicht kennt**, und
            // das war die Lücke, die [D-682](../../../docs/NewConcept/90-decision-log.md) offenliess:
            // *`label_role` stand als **Beschriftung ohne Bedienelement** da, obwohl das Modell die
            // Einstellung erklärt. **Eine geschlossene Liste von dreizehn Namen entschied, was
            // bedienbar ist** — gegen [D-529](../../../docs/NewConcept/90-decision-log.md).*
            // ⚠️ **Ein Attribut aus dem Vertrag wird aus dem Vertrag gezeichnet** (Schritt 4 des
            // Bauplans, [D-712](90-decision-log.md)): *Typ, Wahl und Vorgabe kennt die Erklärung;
            // die Zeile bringt den Wert. Keine Kante, kein Schlüssel.*
            if ($this->resolver !== null && ($erklaert = $this->attributesDrawnFor($node)[$key] ?? null) !== null) {
                $drawn[] = $this->drawAttribute($node, $erklaert, $setting, $purpose, $fieldPrefix, $locale, $level, $subject, $formId)->inSection($this->sectionOf($erklaert->declaredBy, $node instanceof Node ? $node->klasse : ($this->gemerkterKnoten($node->toNodeId)?->klasse ?? '')));

                continue;
            }

            $kante = $kanten[$key] ?? null;

            // ⚠️ **Die Liste der erlaubten Kinder — eine Hakenliste über dem Angebot des Feldes**
            // ([D-697](../../../docs/NewConcept/90-decision-log.md)). *Erkannt an der Struktur: eine
            // Einstellungskante auf `Node reference` mit mehreren Werten, an einer Verwendungsstelle
            // mit Kindern. Alle an heisst «nichts gespeichert, alle erlaubt»; abwählen verengt.
            // Gespeichert werden die erlaubten, an der Adresse Knoten × Kante.*

            // ⚠️ **Woher der Wert kommt, sagt die Auflösung am *Knoten*** — *nicht die an der
            // Kante ([D-684](../../../docs/NewConcept/90-decision-log.md)). Der Aufrufer reicht
            // die Einstellungen der **Verwendungsstelle** herein, und die melden «hier
            // gesetzt» für alles, was sie kennen. **Damit fehlte der Pfeil «geerbt»**, und
            // «zurücksetzen» stand an einer Zeile, an der es nichts zurückzusetzen gibt.*
            if ($kante !== null && $forNode !== 0) {
                $knotenHier = $this->gemerkterKnoten($forNode);

                if ($knotenHier !== null) {
                    $setting = $this->withRendererValues($knotenHier)[$key] ?? $setting;
                }
            }

            $gezeichnet = $kante === null
                ? []
                : $this->fieldsFor(
                    [$kante],
                    [$kante->id => $setting->value],
                    $purpose,
                    $fieldPrefix === '' ? '' : $fieldPrefix,
                    $locale,
                    $level,
                    true,
                    $formId
                );

            $feld = $gezeichnet[0] ?? null;

            $drawn[] = new RenderedSetting(
                $key,
                $shape,
                $feld?->type,
                $setting,
                $feld?->result,
                $feld?->rendererName,
                $subject
            );

        }

        // ⚠️ **Herkunft in Worten, und das Feld für «hier überschreibe ich»**
        // ([D-689](../../../docs/NewConcept/90-decision-log.md)). *Der Name des Kettenglieds kommt aus
        // dem Speicher, weil ein Renderer nichts holt ([D-159](../../../docs/NewConcept/90-decision-log.md));
        // das Überschreib-Feld heisst wie das Steuerelement, mit `_override` am Wortstamm — so findet
        // der Rand beide unter derselben Adresse. Ein Aufrufer ohne Vorsatz zeigt nur, und bekommt
        // kein Feld.*
        foreach ($drawn as $i => $eine) {
            $traeger = $kanten[$eine->key] ?? null;
            $frei    = $traeger !== null;
            $name    = $fieldPrefix === ''
                ? ''
                : $fieldPrefix . '[' . ($frei ? $traeger->id : $eine->key) . ']';
            $von     = $eine->setting->isInherited() && $eine->setting->fromOwnerId !== 0
                ? (string) ($this->gemerkterKnoten($eine->setting->fromOwnerId)?->name ?? '')
                : '';

            $drawn[$i] = $eine->withOrigin(
                $von,
                $name === '' ? '' : (string) preg_replace('/^([A-Za-z_]+)/', '$1_override', $name)
            );
        }

        return $drawn;
    }

    /**
     * A node drawn as a whole — its members through the descent, then laid out by a container.
     *
     * ⚠️ **This is the shape [R46](30-renderer.md#r46r47--a-container-renderer-is-the-same-recursion)
     * asks for, arranged so that D-159 still holds.** *Every cell goes back to the registry* — and
     * the descent is what asks, because a renderer reaches out to nothing. The container receives
     * the finished members in the context and regroups them (R75).
     *
     * ⚠️ **The container is chosen the same way a field's renderer is** — the chain, then the
     * structural default. A node with no simple type has no *typed* renderer and this is what fits
     * it, which is why `eligibleFor()` on a supplier stopped being empty the moment the form
     * renderer existed.
     *
     * @param list<Relation>        $relations
     * @param array<int, TypedValue> $values
     */
    /**
     * What a preview should be filled with, when nothing has been entered.
     *
     * ⚠️ **[D-160](90-decision-log.md) is explicit that this exists**: *the preview loads the test
     * data and renders that … **defaults remain the fallback** where no pack covers the model.* The
     * owner's reason is the whole point of a preview — *a form of empty fields shows that the
     * structure exists, a filled one shows whether it **reads***.
     *
     * ⚠️ **This is not «no record is the default record».** That was the tempting version and
     * [D-160](90-decision-log.md) turned it down: a missing value is **not answered**
     * ([D-232](90-decision-log.md)), and a real form must keep showing it that way. *So the
     * substitution happens here, for the preview only, and never on the way into storage.*
     *
     * ⚠️ **A default is a `choosing` setting, so it may be anything the type permits**
     * ([D-312](90-decision-log.md)) — which is why this reads the resolved chain rather than the
     * relation: a default written at the type is exactly the one a preview should show.
     *
     * @param  list<Relation>                                    $relations
     * @param  array<int, array<string, ResolvedSetting>>         $resolved Settings per relation id.
     * @param  array<int, TypedValue>                             $held     What a record holds, if any.
     * @return array<int, TypedValue>                                       Keyed by relation id.
     */

    /**
     * Which of a node's records a preview draws from — **real data before a row marked as test data**.
     *
     * ⚠️ **The middle rung of the decided order, and it was missing rather than deferred.**
     * [D-028](90-decision-log.md): *«Testdaten sind gewöhnliche Daten, gekennzeichnet. Zeilen können
     * als Testdaten markiert werden; die Vorschau zeichnet den Knoten in der Datenansicht über diesen
     * Zeilen und fällt auf die Vorgaben zurück, wo keine da sind.»* The order is
     * **real data → rows marked as test data → the type's sample**, and until schema 13 the column
     * did not exist, so the surface took whichever record came first by id.
     *
     * ```mermaid
     * flowchart LR
     *   A["records of the node"] --> R{"any not marked?"}
     *   R -- yes --> N["the first unmarked one"]
     *   R -- no --> T["the first marked one"]
     *   R -- none at all --> D["null · the defaults draw"]
     * ```
     *
     * ⚠️ **It chooses a record, it does not blend two.** *Taking the real values and topping them up
     * from a test row would answer «which record does a preview show» twice in one preview, and that
     * question is still nobody's — {@see previewValuesFor()} tops up from the **defaults**, which are
     * a fact about the type rather than about a second row.*
     *
     * ⚠️ **Order within a rung is left as it arrives**, so *which* real record is still the caller's
     * first — the unanswered half of the same question, and this method does not pretend to close it.
     *
     * ⚠️ **Ein *leerer* `default` zählt seit [D-653](../../../docs/NewConcept/90-decision-log.md)
     * nicht mehr als vorhanden.** *Sein Beschluss: «Wenn es ein default gibt und der gefuellt ist,
     * soll er den zum Rendern verwenden, ansonsten einen example-Satz.» **Und der Anlass ist gemessen:**
     * die Vorschau sagte «Filled from record #4756» und zog ihre Anzeige aus dem `default`-Satz —
     * **ein leerer Satz gewann also gegen ein gefülltes Beispiel und zeigte nichts.** Von 454
     * `default`-Sätzen waren 390 leer.*
     *
     * ⚠️ *Nur der `default` wird so geprüft, und das ist Absicht: ein leerer `user`-Satz ist eine
     * **Eingabe, die noch leer ist**, und die darf gezeichnet werden. Ein leerer `default` ist eine
     * Vorgabe, die nichts vorgibt.*
     *
     * @param  list<NodeRecord> $records
     * @param  list<int>        $filled Ids der Sätze, die mindestens eine Wertzeile tragen
     *                                  ({@see \Taxmod\Core\Service\DataEntry::filledAmong()}).
     */
    public function previewRecordAmong(array $records, array $filled = []): ?NodeRecord
    {
        $marked = null;

        foreach ($records as $record) {
            // ⚠️ *Die Reihenfolge ist **unverändert**: was nicht als Testdaten markiert ist, geht vor.
            // **Wo ein Autoren-Datensatz einzuordnen ist, ist nicht entschieden**
            // ([D-521](../../../docs/NewConcept/90-decision-log.md)) — er zählt darum vorerst wie eine
            // gewöhnliche Eingabe, was genau das ist, was `is_test = 0` bisher tat.*
            if ($record->recordType === RecordType::Example) {
                $marked ??= $record;

                continue;
            }

            // ⚠️ *Ein Einstellungssatz ist kein Eintrag und wird nie vorgeschaut ([D-704](../../../docs/NewConcept/90-decision-log.md)).*
            if ($record->recordType === RecordType::Settings) {
                continue;
            }

            if ($record->recordType === RecordType::Default && ! in_array($record->id, $filled, true)) {
                continue;
            }

            return $record;
        }

        return $marked;
    }

    public function previewValuesFor(array $relations, array $resolved, array $held = []): array
    {
        $values = [];

        // ⚠️ **Über die gehaltenen Werte, nicht über die Kanten des Knotens** — sein Befund am 2026-09-12:
        // *«Datensatz wird jetzt gespeichert, aber nicht in Preview angezeigt».* *Die Adresse eines Satzes
        // liegt an den **inneren** Kanten (D-742), und diese Schleife lief nur über die äusseren — alles
        // darunter fiel heraus, die Vorschau zeichnete die Adressfelder leer, der Satzblock daneben voll.
        // Der Satz ist gewählt ({@see previewRecordAmong()}), also gilt alles, was er trägt.*
        //
        // ⚠️ **Real data wins, and the rung between it and the defaults is
        // {@see previewRecordAmong()}** — the caller has already chosen *which* record the
        // values came from, so what is left here is the decided *«fällt auf die Vorgaben
        // zurück, wo keine da sind»* of [D-028](90-decision-log.md).
        foreach ($held as $relationId => $value) {
            if (! $value->isNothing()) {
                $values[$relationId] = $value;
            }
        }

        return $values;
    }

    /**
     * Which relations a preview may leave out, and which it must draw dead rather than absent.
     *
     * ⚠️ **This is what the owner is after** — *we need the preview to fix the flag and renderer
     * concept errors.* `hide` and `read_only` are stored, resolved and had **no surface that showed
     * them doing anything**: a settings panel draws the switch, not its effect. **Here they have
     * one.**
     *
     * ```mermaid
     * flowchart LR
     *   H["hide = true"] --> G["gone from the preview"]
     *   R["read_only = true"] --> D["drawn, not editable"]
     * ```
     *
     * ⚠️ **The two are not variations of one thing.** `hide` removes the row; `read_only` keeps it
     * and refuses the edit — *a computed value a reader should see and nobody may type*. Collapsing
     * them would make a read-only field invisible, which is the opposite of what it is for.
     *
     * @param  list<Relation>                            $relations
     * @param  array<int, array<string, ResolvedSetting>> $resolved
     * @return array{shown: list<Relation>, hidden: list<Relation>, settings: list<Relation>, fixed: list<int>}
     */
    public function previewVisibilityFor(array $relations, array $resolved): array
    {
        $shown    = [];
        $hidden   = [];
        $settings = [];
        $fixed    = [];

        foreach ($relations as $relation) {
            $keys = $resolved[$relation->id] ?? [];

            // ⚠️ `($a['x'] ?? null)?->y` and **not** `$a['x']?->y` — the second is a warning on a
            // missing key, which is a bug this file's own docblock warns about and which was written
            // two files away on 2026-08-26.
            // ⚠️ *The relation's own column ([D-457](90-decision-log.md)) — no chain, no resolution.*
            if ($relation->hide) {
                $hidden[] = $relation;

                continue;
            }

            // ⚠️ **Eine Einstellung ist keine Daten, also gehört sie nicht in die Vorschau.**
            // *Der Eigentümer hat es am Knoten `Kontakt` gesehen: dort stand «Fields: None yet» und
            // die Vorschau zeigte trotzdem drei Zeilen — `renderer`, `validator`, `read_only`, die
            // **geerbten Einstellungskanten der Wurzel**. Zwei davon als nacktes Textfeld mit
            // `taxmod-no-renderer`, über der Zeile «nothing has been entered against this node yet».*
            //
            // ⚠️ **Und er hat die Diagnose gestellt, die ich nicht hatte:** *«du renderst die Settings,
            // und dort solltest du eigentlich die Settings nicht rendern — also haben wir das im
            // Grunde schon, es ist nur fehlgeleitet.» **Die Fähigkeit fehlte nie, sie stand am
            // falschen Ort.***
            //
            // ⚠️ **Eigene Liste, denn «versteckt» und «keine Daten» sind zwei Gründe.** *Hier stand
            // `$hidden[]`, und der Schirm schreibt über diese Liste «Left out by hide» — also stand an
            // jedem Knoten «Left out by hide: Display Option, validator, read_only», obwohl niemand etwas
            // versteckt hatte. **Ein Etikett, das den falschen Grund nennt, ist schlimmer als keines**,
            // und `preview-check.php` hat genau daran drei Zusagen verloren.*
            if ($relation->isSetting()) {
                $settings[] = $relation;

                continue;
            }

            $shown[] = $relation;

            if ((($keys[EdgeColumn::READ_ONLY] ?? null)?->value->asBool() ?? false) === true) {
                $fixed[] = $relation->id;
            }
        }

        return ['shown' => $shown, 'hidden' => $hidden, 'settings' => $settings, 'fixed' => $fixed];
    }
    /**
     * The detail head — three labelled rows, drawn by {@see HeadRenderer}.
     *
     * ⚠️ **The screen states the facts and the renderer decides the shape**, which is the same seam
     * every other panel uses ([D-393](90-decision-log.md)): the buttons, the constants and the name
     * field are boundary matter — they carry nonces, capabilities and translated labels — and how
     * they are arranged is not.
     *
     * @param array<string, Section> $rows Keyed by `HeadRenderer::ACTION` / `SYSTEM` / `NAME_ROW`.
     */
    public function headFor(
        Node $node,
        array $rows,
        Purpose $purpose = Purpose::Edit,
        string $locale = '',
        Level $level = Level::Admin,
    ): RenderResult {
        return $this->renderers->byName(HeadRenderer::NAME)->render(
            $node,
            new RenderContext(
                purpose: $purpose,
                value: TypedValue::nothing(),
                settings: [],
                locale: $locale,
                level: $level,
                surroundings: new Surroundings(sections: $rows)
            )
        );
    }
    public function nodeAsForm(
        Node $node,
        array $relations,
        array $values,
        Purpose $purpose,
        string $fieldPrefix = '',
        string $locale = '',
        Level $level = Level::Admin,
        bool $editable = true,
        /**
         * ⚠️ *Der Behälter, wenn der Aufrufer ihn **festlegt** statt ihn aus dem Modell zu holen —
         * siehe {@see self::recordAsBlock()}. Leer heisst: das Modell entscheidet.*
         */
        string $containerName = '',
        /**
         * ⚠️ *Die Teile des gezeichneten Satzes, aus {@see self::partsOfRecord()} — ohne sie stünden die Felder eines
         * zusammengesetzten Wertes leer da, denn ihre Werte liegen im eigenen Teil (D-577).*
         *
         * @var array<int, list<array{id: int, nodeId: int, werte: array<int, TypedValue>, teile: array}>>
         */
        array $recordParts = [],
        /** Der Satz, der gezeichnet wird — die Zeilen eines mehrfachen Feldes lesen aus ihm ([D-842](../../../docs/NewConcept/90-decision-log.md)). */
        int $recordId = 0,
        /** Das Formular, zu dem die Felder gehören, wenn sie ausserhalb von ihm stehen — die bearbeitbare Vorschau (D-785). */
        string $formId = '',
        /** D-1571: a compact form's optional fields, relation id → empty; see {@see Surroundings::$addable}. @var array<int, bool> */
        array $addable = [],
        /** @var array<string, string> */
        array $addWords = [],
    ): RenderResult {
        // ⚠️ *Der gezeichnete Knoten gilt als «schon besucht» — sonst klappt ein Feld, das auf ihn
        // selbst zeigt, ihn ein zweites Mal auf. Genau das war auf `DisplayOption` zu sehen.*
        // ⚠️ *Der Knoten reist als `forNode` mit — ein Weg-Feld (D-751) rechnet aus ihm seine Kette.*
        $container = $containerName === ''
            ? $this->containerFor($node, $purpose)
            : $this->renderers->byName($containerName);

        // ⚠️ *Der Behälter zuerst: legt der Komplex-Renderer aus, werden Verweislisten zu Tabellen (D-937).*
        $parts = $this->fieldsFor($relations, $values, $purpose, $fieldPrefix, $locale, $level, $editable, $formId, 0, [], [$node->id => true], $recordParts, $node->id, recordId: $recordId, recordListsAsTables: $container instanceof \Taxmod\Core\Renderer\ComplexRenderer);

        return $container->render(
            $node,
            new RenderContext(
                purpose: $purpose,
                value: TypedValue::nothing(),
                // ⚠️ **Hier stand nichts, und das war der ganze Fehler.** *Der Behälter wurde aus dem
                // Modell **gewählt** und dann ohne eine einzige Angabe gerufen — er konnte seine Achse
                // nicht kennen, weil ihm niemand etwas sagte.*
                settings: $this->withRendererValues($node),
                locale: $locale,
                level: $level,
                editable: $editable,
                surroundings: new Surroundings(parts: $parts, addable: $addable, addWords: $addWords),
            )
        );
    }

    /**
     * Which container lays out a node's members — the chain, then the structural default.
     *
     * ⚠️ **This existed as a sentence in {@see nodeAsForm()}'s docblock and not as code.** *That
     * docblock said «the container is chosen the same way a field's renderer is — the chain, then the
     * structural default», while the line beneath it read `byName(FormRenderer::NAME)` and asked
     * nothing. **`form` worked only because it was the only one**, and the moment
     * {@see CompactRenderer} arrived the owner could choose it and nothing changed on screen.*
     *
     * ⚠️ *Same shape as `hide` stored-and-never-read ([D-396](90-decision-log.md)) and `label_role`
     * storable-and-unreachable — **written, decided, and not built**. It keeps happening at the seam
     * where a setting is offered before anything consumes it, and the owner keeps being the one who
     * finds it: «ich kann irgendwie hier noch nichts richtig aufsetzen».*
     *
     * ⚠️ **Eligibility is asked, not re-invented** ([D-481](90-decision-log.md)): a name only counts
     * if `eligibleFor()` would have offered it for this node. *So the read side and the write side
     * ask one question, and a name that is no longer offerable falls back instead of drawing nothing.*
     *
     * ⚠️ *The fallback is {@see FormRenderer} and deliberately **not** the registry's fallback: a
     * container that cannot lay out its members would drop them, and losing a person's fields is
     * worse than laying them out plainly. [R14b](30-renderer.md)'s «the fallback marks itself» is
     * about a **value**, not about a frame.*
     */
    /**
     * Die aufgelösten Angaben, ergänzt um das, was schon im Modell steht.
     *
     * ⚠️ **Die neue Stelle gewinnt, und das ist der ganze Sinn** ([D-529](../../../docs/NewConcept/90-decision-log.md)):
     * *ein Umzug, nach dem der alte Wert weiter gilt, hat nichts bewegt. Umgekehrt darf die neue Quelle
     * nichts überschreiben, wozu sie nichts sagt — **darum wird ergänzt und nicht ersetzt**.*
     *
     * @param  array<string,\Taxmod\Core\Model\ResolvedSetting> $resolved
     * @return array<string,\Taxmod\Core\Model\ResolvedSetting>
     */
    /**
     * The value a form shows in a field it cannot leave empty — a rule filter's operator shows «gleich» (D-1541) — so a new row
     * that holds only such values is no row (Stefan 21.11.: «beim Speichern legt er deswegen gleich wieder eine Zeile an»).
     *
     * @param  list<Relation> $relations
     * @return array<int, string> relation id → the value shown when nothing is stored
     */
    public function shownWhenEmpty(array $relations): array
    {
        $resolved = $this->settingsForUseSites($relations);
        $types    = $this->typesFor($relations);
        $out      = [];

        foreach ($relations as $relation) {
            $settings = $this->withModelValues($resolved[$relation->id] ?? [], $relation);

            $chosen = $this->renderers->chosenFor($relation, $settings, Purpose::Edit, $types[$relation->id] ?? null);

            if ($chosen instanceof \Taxmod\Core\Renderer\OperatorChoiceRenderer) {
                $out[$relation->id] = \Taxmod\Core\Rules\RuleBook::EQUALS;
            } elseif ($chosen instanceof \Taxmod\Core\Renderer\SubstituteRuleChoiceRenderer) {
                $out[$relation->id] = \Taxmod\Core\Addon\SubstituteRule::Equal->value;
            }
        }

        return $out;
    }

    /**
     * D-1642: which fields of a demand (an entry of `vorgaben_feld`) carry its key field, its rule and its value — read from the
     * renderers chosen there (field choice, substitute rule choice) and the one number left, never from a field's name.
     *
     * @param  list<Relation> $relations the fields of the demand's node
     * @return array{field: int, rule: int, value: int} 0 where the node has none
     */
    public function demandFieldsOf(array $relations): array
    {
        $resolved = $this->settingsForUseSites($relations);
        $types    = $this->typesFor($relations);
        $out      = ['field' => 0, 'rule' => 0, 'value' => 0];

        foreach ($relations as $relation) {
            $settings = $this->withModelValues($resolved[$relation->id] ?? [], $relation);
            $chosen   = $this->renderers->chosenFor($relation, $settings, Purpose::Edit, $types[$relation->id] ?? null);

            if ($chosen instanceof \Taxmod\Core\Renderer\FieldChoiceRenderer && $out['field'] === 0) {
                $out['field'] = $relation->id;
            } elseif ($chosen instanceof \Taxmod\Core\Renderer\SubstituteRuleChoiceRenderer && $out['rule'] === 0) {
                $out['rule'] = $relation->id;
            } elseif (($types[$relation->id] ?? null) === SimpleType::Decimal && $out['value'] === 0) {
                $out['value'] = $relation->id;
            }
        }

        return $out;
    }

    /**
     * Was das Modell über diese Verwendungsstellen sagt — **die eine Naht**, die jeder Aufrufer nimmt.
     *
     * ⚠️ **Der Eigentümer hat den Grund benannt, bevor ich den achten Fall gefunden hatte:** *«umso
     * wichtiger, dass wir unseren Code richtig kapseln, denn dann können wir ja ganze Teile herauslösen
     * und durch neue ersetzen … hätte man diesen Settings-Mechanismus komplett gekapselt und dann
     * rausgenommen, hätte man sehen können, überall da, wo er knallt.»*
     *
     * ⚠️ **Genau daran hat es gefehlt, und es ist messbar.** *Die Vorschau fragte `resolveForUseSites()`
     * allein — die alte Tabelle mit ihren fünf Zeilen — und bekam für `read_only` nichts. Der Wert lag im
     * Datensatz. **Weil es zwei Wege gab, konnte ein Aufrufer den falschen nehmen, und der falsche
     * antwortete plausibel statt zu knallen.** Das ist derselbe Fehler, den `PR-12` sechsmal an einem
     * Abend gezählt hat, und der Grund ist jedes Mal: zwei Leser für eine Sache.*
     *
     * ⚠️ *Deshalb ist diese Methode öffentlich und {@see self::withModelValues()} bleibt privat: **eine
     * Stelle im Kern beantwortet die Frage**, und wenn die alte Tabelle herausgenommen wird, knallt es
     * hier — an einer Stelle — und nicht still an acht.*
     *
     * @param  list<Relation> $relations
     * @return array<int, array<string, \Taxmod\Core\Model\ResolvedSetting>> Kanten-Id => Angaben
     */
    public function settingsForUseSites(array $relations): array
    {
        $resolved = $this->vonDenKanten($relations);

        // ⚠️ *Alle Ketten auf einmal, bevor die erste gelesen wird (`CD-7`,
        // [D-602](../../../docs/NewConcept/90-decision-log.md)). Sieben Felder eines Formulars zeigen
        // auf sieben Typen, deren Vorfahren sich fast vollständig überschneiden — je Feld nachzusehen
        // wäre linear in der Zahl der Felder, und genau das misst `einstellungen-check.php`.*
        $this->resolver?->preloadUseSites($relations);

        $aus = [];

        foreach ($relations as $relation) {
            $aus[$relation->id] = $this->withModelValues($resolved[$relation->id] ?? [], $relation);
        }

        return $aus;
    }

    /**
     * Die Angaben, mit denen der **gewählte Renderer** zeichnet — seine eigenen unter denen des
     * Gezeichneten.
     *
     * ⚠️ **Sein Befund, zweimal gemeldet:** *«compact mit horizontal und ohne Label gewählt, aber
     * gerendert wird vertikal».* **Gemessen war der Zeichenkontext dieser Behälter leer** — hier stand
     * gar keine Angabe, und {@see \Taxmod\Core\Service\ModelValues::forChosenRenderer()} erklärt, warum
     * auch die Kette des Knotens die drei nicht kennt: sie hängen am Satz des Renderers.
     *
     * ⚠️ **Der Gezeichnete gewinnt, wo beide sprechen.** *Näher schlägt ferner, wie überall in der
     * Kette — und praktisch kollidiert heute nichts: `orientation` ist an `compact` erklärt, also kann
     * ein gewöhnlicher Knoten sie gar nicht tragen.*
     *
     * @return array<string,\Taxmod\Core\Model\ResolvedSetting>
     */
    private function withRendererValues(Node $subject): array
    {
        // ⚠️ **Seit Schritt 4 des Bauplans aus der Auflösung** ([D-712](90-decision-log.md)):
        // *der gewählte Renderer und seine Attribute kommen aus `settings_value` und dem Vertrag —
        // die Einstellungskanten werden nicht mehr gelesen, solange ein Auflöser da ist.*
        return $this->resolver === null ? [] : $this->resolver->forNode($subject);
    }

    private function withModelValues(array $resolved, Node|Relation $subject): array
    {
        if ($this->resolver !== null) {
            $ausDerAufloesung = $subject instanceof Node
                ? $this->resolver->forNode($subject)
                : $this->resolver->forUseSite($subject);

            return [...$resolved, ...$ausDerAufloesung];
        }

        return $resolved;
    }

    /**
     * Der gewählte Renderer als Name — leer, wo nur die Vorgabe der Auflösung steht (kein Besitzer, nicht hier
     * gesetzt): *die Vorgabe zeigt die Maske, damit der Renderer nie leer ist (sein Wort, 2026-09-11); gezeichnet
     * wird dann, wie Typ und Zweck es sagen — genau wie ohne Wahl.*
     */
    /**
     * Ob der Knoten selbst einen Behälter gewählt hat — die Vorschau nimmt sonst die Tabelle (D-748).
     *
     * ⚠️ *Sein Wort am 2026-09-12: «wenn keine Tabelle, Form oder sonstiger gruppierender Renderer involviert ist,
     * sollte der Standard Tabelle sein». Der Rückfall in {@see self::containerFor()} bleibt das Formular — er gilt
     * für Teile in einer Maske, wo eine einzeilige Tabelle nichts gewinnt; die Vorschau ist die Seite, die er meint.*
     */
    public function containerChosenFor(Node $node): bool
    {
        return $this->chosenRendererName($this->withModelValues([], $node)) !== '';
    }

    /**
     * The container a form for editing one record of this node uses (D-1278): the node's chosen one when it lays out a form
     * (form, complex), else the form — a table or a compact row shows many records side by side and, around one record being
     * edited, became a single row cut off on the right.
     */
    public function editContainerFor(Node $node): string
    {
        $chosen = $this->chosenRendererName($this->withModelValues([], $node));

        return in_array($chosen, [\Taxmod\Core\Renderer\FormRenderer::NAME, \Taxmod\Core\Renderer\ComplexRenderer::NAME], true)
            ? $chosen
            : \Taxmod\Core\Renderer\FormRenderer::NAME;
    }

    /**
     * Der Wert eines Weg-Feldes: die Namen vom erklärenden Vater bis zum Vater des Knotens, mit dem Knoten
     * selbst, wo `with_node` gilt (D-751).
     *
     * ⚠️ *Beginnt am Knoten, der das Feld erklärt, nicht an der Wurzel — sonst stünde überall «Root → Model → …»
     * davor. Am erklärenden Knoten selbst ist der Weg leer. Eine Abfrage je Weg-Feld (`byIds`), kein Aufstieg je Stufe.*
     *
     * @param array<string, ResolvedSetting> $settings
     */
    /**
     * Der Weg eines Feldes für einen Knoten, mit den Angaben der Verwendungsstelle — für den Satz, der ihn
     * **speichert** ([D-755](../../../docs/NewConcept/90-decision-log.md): *«und das in den Datensatz auch reinschreiben»*).
     */
    /**
     * Der Wert eines Sprung-Feldes: die Adresse zum Zielknoten, gefiltert nach dem eingestellten Feld ([D-769](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Gerechnet beim Zeichnen, nie gespeichert — wie der Weg. Ohne Adressgeber vom Rand, ohne Satz, ohne Ziel oder ohne
     * Filterfeld zeichnet das Feld nichts: ein halb eingestellter Sprung führt nirgendwohin, statt irgendwohin.*
     *
     * @param array<string, ResolvedSetting> $settings Was an dieser Stelle gilt — `ziel` steht darin.
     * @param array<int, TypedValue>         $values   Die Werte des Satzes, für ein eingestelltes Quellfeld.
     */
    private function jumpValueFor(Relation $relation, array $settings, array $values, int $recordId): TypedValue
    {
        if ($this->jumpUrl === null || $recordId === 0 || $this->resolver === null) {
            return TypedValue::nothing();
        }

        $typKnoten = $this->gemerkterKnoten($relation->toNodeId);

        if ($typKnoten === null) {
            return TypedValue::nothing();
        }

        // ⚠️ *Über `listOf()` und nicht über `$settings`: aufgelöste Einstellungen sind Wörter, die Glieder einer Liste tragen ihre Nummer.*
        $erstes = static function (iterable $glieder): ?int {
            foreach ($glieder as $glied) {
                if ($glied->aktiv && $glied->reference !== null) {
                    return (int) $glied->reference;
                }
            }

            return null;
        };

        $ziel       = $erstes($this->resolver->listOf($typKnoten, \Taxmod\Core\Model\Type\JumpType::ZIEL, $relation));
        $filterFeld = $erstes($this->resolver->listOf($typKnoten, \Taxmod\Core\Model\Type\JumpType::FILTER_FELD, $relation));

        if ($ziel === null || $filterFeld === null) {
            return TypedValue::nothing();
        }

        // ⚠️ *Leer heisst «der Satz selbst» — sein Wort: «setzte filter von = aktulle zeile».*
        $quellFeld = $erstes($this->resolver->listOf($typKnoten, \Taxmod\Core\Model\Type\JumpType::QUELL_FELD, $relation));
        $wert      = $quellFeld === null ? (string) $recordId : (($values[$quellFeld] ?? null)?->rawValue() ?? '');

        if ($wert === '') {
            return TypedValue::nothing();
        }

        return TypedValue::ofText(($this->jumpUrl)((int) $ziel, $filterFeld, $wert));
    }

    /** @var array<string, array{namen: array<string, int>, werte: array<int, array<int, string>>}> Je Anbieter-Ast und Vorlage seine Sätze, einmal gelesen (CD-7). */
    private array $anbieter = [];

    /**
     * D-1484: die Adresse, zu der ein angezeigter Text führt — die Vorlage des Anbieters, `{nr}` = der Inhalt. Der Anbieter kommt aus einem
     * Feld desselben Satzes (ein Verweis auf ihn, oder sein Name als Text wie in der Logistik, D-1249) oder ist fest benannt.
     *
     * @param array<string, ResolvedSetting> $settings
     * @param array<int, TypedValue>          $values
     */
    private function fieldLinkFor(Relation $relation, array $settings, array $values, TypedValue $value): ?string
    {
        $inhalt = $value->isNothing() ? '' : trim($value->rawValue());

        if ($inhalt === '' || $this->resolver === null || $this->records === null) {
            return null;
        }

        $typKnoten = $this->gemerkterKnoten($relation->toNodeId);

        if ($typKnoten === null) {
            return null;
        }

        $erstes = static function (iterable $glieder): ?int {
            foreach ($glieder as $glied) {
                if ($glied->aktiv && $glied->reference !== null) {
                    return (int) $glied->reference;
                }
            }

            return null;
        };

        $ast     = $erstes($this->resolver->listOf($typKnoten, \Taxmod\Core\Model\Type\TextType::LINK_ANBIETER, $relation));
        $vorlage = $erstes($this->resolver->listOf($typKnoten, \Taxmod\Core\Model\Type\TextType::LINK_VORLAGE, $relation));

        if ($ast === null || $vorlage === null) {
            return null;
        }

        // D-1739: `link_quelle` ist ein Pfad — das erste aktive Glied ist ein Feld dieses Satzes, jedes weitere ein Feld des Satzes,
        // auf den der vorige Schritt zeigt. Ein leerer Schritt hält an: der zuletzt gefundene Satz gilt (Plattform = Marktplatz des
        // Händlers, sonst der Händler selbst).
        $pfad    = [];

        foreach ($this->resolver->listOf($typKnoten, \Taxmod\Core\Model\Type\TextType::LINK_QUELLE, $relation) as $glied) {
            if ($glied->aktiv && $glied->reference !== null) {
                $pfad[] = (int) $glied->reference;
            }
        }

        $quelle  = $pfad[0] ?? null;
        $genannt = $quelle === null ? null : ($values[$quelle] ?? null);
        $bekannt = $this->anbieterVon($ast, $vorlage);

        if ($genannt !== null && $genannt->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Record && $genannt->reference !== null) {
            $satz = $this->pfadEnde((int) $genannt->reference, array_slice($pfad, 1));
        } else {
            $name = $quelle === null
                ? trim((string) (($settings[\Taxmod\Core\Model\Type\TextType::LINK_FESTER_ANBIETER] ?? null)?->value->rawValue() ?? ''))
                : ($genannt === null || $genannt->isNothing() ? '' : trim($genannt->rawValue()));
            $satz = $bekannt['namen'][mb_strtolower($name)] ?? null;
        }

        return $satz === null ? null : \Taxmod\Core\Model\Type\TextType::linkFrom($bekannt['werte'][$satz][$vorlage] ?? '', $inhalt);
    }

    /**
     * D-1739: Vom Satz eines Verweises den weiteren Feldern folgen, solange jedes auf einen Satz zeigt; der letzte gefundene gilt.
     *
     * @param list<int> $schritte Kanten-Ids nach dem ersten Schritt
     */
    private function pfadEnde(int $satz, array $schritte): int
    {
        foreach ($schritte as $kante) {
            $weiter = null;

            foreach ($this->records?->valuesOfMany([$satz])[$satz] ?? [] as $zeile) {
                if ($zeile->relationId === $kante && $zeile->value->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Record && $zeile->value->reference !== null) {
                    $weiter = (int) $zeile->value->reference;
                    break;
                }
            }

            if ($weiter === null) {
                break;
            }

            $satz = $weiter;
        }

        return $satz;
    }

    /**
     * Die Sätze unter einem Anbieter-Ast: je Name — sein Satzwort, klein geschrieben — der Satz, und je Satz seine Vorlage. ⚠️ *Ein Name, den
     * zwei Sätze tragen, findet keinen (Prüftor 19.11.): lieber kein Link als einer zum falschen Anbieter.*
     *
     * @return array{namen: array<string, int>, werte: array<int, array<int, string>>}
     */
    private function anbieterVon(int $ast, int $vorlage): array
    {
        if (isset($this->anbieter[$ast . ':' . $vorlage])) {
            return $this->anbieter[$ast . ':' . $vorlage];
        }

        $knoten = $this->gemerkterKnoten($ast);
        $kante  = $this->relations?->byId($vorlage);
        $ids    = [];

        foreach ($knoten === null || $kante === null ? [] : $this->records?->ofNodes([$knoten->id, ...array_map(static fn (Node $n): int => $n->id, $this->nodes->subtreeOf($knoten))]) ?? [] as $saetze) {
            foreach ($saetze as $satz) {
                $ids[] = $satz->id;
            }
        }

        $namen = [];
        $werte = [];
        $doppelt = [];

        if ($ids !== [] && $kante !== null) {
            foreach ($this->records->valuesOfMany($ids) as $id => $zeilen) {
                foreach ($zeilen as $zeile) {
                    if ($zeile->relationId === $vorlage && $zeile->value->text !== null) {
                        $werte[$id][$vorlage] ??= $zeile->value->text;
                    }
                }
            }

            // *Das Satzwort, das auch der Wähler zeigt (D-885) — der Name des Anbieters, nicht irgendein Text von ihm.*
            foreach ($this->summaryTextsOf([['relation' => $kante, 'records' => $ids, 'ownWords' => true]])[$kante->id] ?? [] as $id => $wort) {
                $name = mb_strtolower(trim((string) $wort));

                if ($name === '') {
                    continue;
                }

                if (isset($namen[$name])) {
                    $doppelt[$name] = true;
                }

                $namen[$name] ??= (int) $id;
            }
        }

        return $this->anbieter[$ast . ':' . $vorlage] = ['namen' => array_diff_key($namen, $doppelt), 'werte' => $werte];
    }

    public function pathTextFor(Relation $relation, int $forNode): TypedValue
    {
        $resolved = $this->settingsForUseSites([$relation]);

        return $this->pathValueFor($relation, $forNode, $this->withModelValues($resolved[$relation->id] ?? [], $relation));
    }

    /**
     * Ob dieses Feld **an diesem Knoten** zusammengesetzt wird ([D-888](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Die Zusage steht als `summary_fields` am Knoten **zur Kante** — dieselbe Adresse, an der ein Kind geerbte Felder
     * anordnet ([D-698](../../../docs/NewConcept/90-decision-log.md)). Steht dort eine Liste, schreibt {@see SummaryWriter}
     * das Feld, und die Maske sperrt es. Steht nichts, ist es ein gewöhnliches Feld.*
     */
    public function zusammengesetztHier(Relation $relation, int $forNode): bool
    {
        return $this->zusammensetzungAn($relation, $forNode) !== [];
    }

    /**
     * Die Felder, aus denen dieses Feld **an diesem Knoten** zusammengesetzt wird — leer heisst: wird es nicht.
     *
     * ⚠️ *Nur, was die Zeile **zur Kante** nennt (`setHere`): die Liste am Knoten ohne Kante sagt, was ein Wähler zeigt.
     * Gemessen am 2026-09-20: solange die Rechnung nur die Knotenliste nahm, blieb «am Feld auswählen, was es zusammenfasst»
     * ([D-885](../../../docs/NewConcept/90-decision-log.md)) eine Zusage ohne Wirkung — der Steckertyp stand weiter im Namen.*
     *
     * @return list<int>
     */
    public function zusammensetzungAn(Relation $relation, int $forNode): array
    {
        // ⚠️ *Ein Verweis auf Sätze wird nie zusammengesetzt — er hält Verweise, keinen Text (D-999). Gemessen an den Quellen: «Quellen» zeigt
        // auf das Quellenverzeichnis selbst, also las sich die Feldwahl seiner Wähler («Kategorie») als «hier zusammengesetzt», und der
        // Nachlauf schrieb «Gerber» als Text in das Feld — auf der Seite ein verwaistes «#».*
        if ($forNode <= 0 || $relation->isSetting() || $relation->kind === RelationKind::Aggregation || $this->resolver === null) {
            return [];
        }

        $knoten = $this->gemerkterKnoten($forNode);

        if ($knoten === null) {
            return [];
        }

        $aus = [];

        foreach ($this->resolver->listOf($knoten, SummaryRenderer::FIELDS, $relation) as $glied) {
            // ⚠️ *`setHere` ist der Unterschied, auf den es ankommt: die Liste **am Knoten** sagt, was ein Wähler zeigt, und gilt für
            // jedes Feld. Nur eine Zeile, die diese **Kante** nennt, sagt «dieses Feld wird hier zusammengesetzt». Gemessen: ohne die
            // Unterscheidung galt an einem Bauteil auch «Alternative Bezeichnungen» als zusammengesetzt.*
            if ($glied->setHere && $glied->aktiv && $glied->reference !== null) {
                $aus[] = $glied->reference;
            }
        }

        return $aus;
    }

    /**
     * Die Texte der Felder mit Textschritten ([D-1641](../../../docs/NewConcept/90-decision-log.md)) — gebildet beim Zeichnen, nie gespeichert.
     *
     * ⚠️ *Ein Feld, das ein Teil ist (Einheitenwert wie «Pole»), gibt seine Zahl: die Teile kommen aus dem Gedächtnis der Sätze, eine
     * Abfrage für alle — in der Satztabelle sind sie vor den Zeilen geladen (`CD-7`).*
     *
     * @param  list<Relation>         $relations
     * @param  array<int, TypedValue> $values
     * @return array<int, ?string> relation id → text; `null`: not composable (a named field is empty)
     */
    /**
     * D-1909 (Polzahl aus der Bauform): the fields of a record whose value the node chosen in another field fixes — one read through the
     * presets the record's values were read with (CD-7).
     *
     * @return array<int, true>
     */
    private function festDurchWahl(int $recordId): array
    {
        $out = [];

        foreach ($this->records?->livePresetsOf([$recordId])[$recordId] ?? [] as $field => $rows) {
            if (($rows[0] ?? null)?->fixed === true) {
                $out[(int) $field] = true;
            }
        }

        return $out;
    }

    private function gebildeteTexte(array $relations, array $values): array
    {
        $schritte = $this->resolver?->textStepsAt($relations) ?? [];

        if ($schritte === []) {
            return [];
        }

        $teile = [];

        foreach ($schritte as $liste) {
            foreach ($liste as $schritt) {
                $wert = $schritt['field'] === null ? null : ($values[$schritt['field']] ?? null);

                if ($wert?->referenceSpace === ReferenceSpace::Record && $wert->reference !== null) {
                    $teile[] = $wert->reference;
                }
            }
        }

        $teilWerte = $teile === [] ? [] : $this->gemerkteSaetze($teile)[1];

        $wortVon = function (int $feld) use ($values, $teilWerte): ?string {
            $wert = $values[$feld] ?? null;

            if ($wert === null || $wert->isNothing()) {
                return null;
            }

            if ($wert->referenceSpace === ReferenceSpace::Record) {
                $zahlen = array_values(array_filter(
                    $teilWerte[(int) $wert->reference] ?? [],
                    static fn ($zeile): bool => $zeile->locale === '' && ($zeile->value->int !== null || $zeile->value->decimal !== null)
                ));

                return count($zahlen) === 1 ? self::zahlWort($zahlen[0]->value) : null;
            }

            if ($wert->referenceSpace === ReferenceSpace::Node) {
                return $this->gemerkterKnoten((int) $wert->reference)?->name;
            }

            return $wert->int !== null || $wert->decimal !== null ? self::zahlWort($wert) : $wert->rawValue();
        };

        $aus = [];

        foreach ($schritte as $kante => $liste) {
            $aus[$kante] = TextComposer::compose($liste, $wortVon);
        }

        return $aus;
    }

    /** «2.0000» heisst «2», «2.50» heisst «2.5» — die Zahl, wie man sie schreibt, ohne Gebietsschema (sie ist Teil eines Kürzels). */
    private static function zahlWort(TypedValue $wert): string
    {
        if ($wert->int !== null) {
            return (string) $wert->int;
        }

        $zahl = (string) $wert->decimal;

        return str_contains($zahl, '.') ? rtrim(rtrim($zahl, '0'), '.') : $zahl;
    }

    private function pathValueFor(Relation $relation, int $forNode, array $settings): TypedValue
    {
        $knoten = $forNode === 0 ? null : $this->gemerkterKnoten($forNode);

        if ($knoten === null) {
            return TypedValue::nothing();
        }

        $vorfahren = $knoten->ancestorIds();
        $start     = array_search($relation->fromNodeId, $vorfahren, true);
        $glieder   = $start === false ? [] : array_slice($vorfahren, $start);

        // ⚠️ **Nur der Ast** ([D-755](../../../docs/NewConcept/90-decision-log.md)): *das erste Glied unter dem erklärenden Knoten —
        // an «Internal» unter «PC → Hardware» also «Hardware»; am direkten Kind ist es das Kind selbst.*
        if (($settings[\Taxmod\Core\Model\Type\PathType::ONLY_DIRECT_CHILD] ?? null)?->value->asBool() === true) {
            $ast = $start === false ? null : ($vorfahren[$start + 1] ?? $knoten->id);

            if ($ast === null || $ast === $relation->fromNodeId) {
                return TypedValue::nothing();
            }

            $glieder = [$ast];
        } elseif (($settings[\Taxmod\Core\Model\Type\PathType::WITH_NODE] ?? null)?->value->asBool() === true) {
            $glieder[] = $knoten->id;
        }

        if ($glieder === []) {
            return TypedValue::nothing();
        }

        $namen  = $this->gemerkteKnoten($glieder);
        $worte  = [];

        foreach ($glieder as $id) {
            $worte[] = ($namen[$id] ?? null)?->name ?? '#' . $id;
        }

        return TypedValue::ofText(implode(\Taxmod\Core\Model\Type\PathType::SEPARATOR, $worte));
    }

    /**
     * Die Zusammenfassungen verwiesener Sätze — je Verweis das Wort des gezeigten Satzes und das Angebot der
     * Sätze des Ziels, **in einer Abfrage** für den ganzen Block ([D-753](../../../docs/NewConcept/90-decision-log.md),
     * [D-363](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Nur Verweise, die der Summary-Renderer zeichnet. Die Felder sagt der Zielknoten in `summary_fields`, an der
     * Kante überschreibbar; ohne Wahl das erste Textfeld des Ziels. Verweise in einem Satz werden nicht ausgeschrieben —
     * eine Zusammenfassung fasst Worte, keine Verweise.*
     *
     * @param  list<Relation>                                  $relations
     * @param  array<int, TypedValue>                          $values
     * @param  array<int, array<string, ResolvedSetting>>      $resolved
     * @return array{worte: array<int, string>, angebot: array<int, array<int, string>>}
     */
    /**
     * Ob ein Feld als Zusammenfassung gezeichnet wird: ohne einfachen Typ, an einer Aggregation — es sei denn, an der
     * Stelle ist ausdrücklich ein anderer Renderer gewählt.
     *
     * @param array<string, ResolvedSetting> $resolved
     */
    private function drawsAsSummary(Relation $relation, ?SimpleType $type, array $resolved): bool
    {
        if ($relation->kind !== RelationKind::Aggregation) {
            return false;
        }

        // ⚠️ **Ein Ziel mit Sätzen bietet Sätze an, auch wenn es Kinder hat** — *sein Bild der leeren Position in `Parts List`:
        // «Part» ohne Auswahl. Gemessen: `Electronic Parts` hat Kinder, also antwortete der Typ `node_ref`, und eine leere Zeile
        // bekam den Anzeige-Renderer eines Knotenverweises; erst ein gespeicherter Satzverweis machte daraus die Satzauswahl.
        // Die Sätze liegen aber genau dort (D-753: «alle Sätze unter dem Ziel»). Eine Auswahl von Knoten bleibt, was eine ist:
        // eine `Choice`, eine Konstante, eine Einheit — auch wenn sie im Datenast liegt wie `Bestückungsseiten`.*
        if ($type !== null) {
            $ziel = $type === SimpleType::NodeRef ? $this->gemerkterKnoten($relation->toNodeId) : null;

            if ($ziel === null
                || in_array($ziel->klasse, [\Taxmod\Core\Model\NodeClass\Choice::class, \Taxmod\Core\Model\NodeClass\Constant::class, \Taxmod\Core\Model\NodeClass\Unit::class, \Taxmod\Core\Model\NodeClass\Quantity::class], true)
                // ⚠️ *Ohne benannten Ast hält ein Knoten Sätze, solange er kein Rahmenknoten ist ([D-890](../../../docs/NewConcept/90-decision-log.md)).
                // Sein Bild an BerryBase: «übernommen durch» → `Organisation` unter `Kontakt` stand ohne Auswahl da, weil hier `false` der Rückfall war.*
                || ! ($this->framework->branchOf($ziel)?->holdsData() ?? ! $this->framework->isProtected($ziel))
            ) {
                return false;
            }
        }

        // ⚠️ **Nur eine Wahl an der Kante zählt, nicht der Behälter des Zielknotens** (D-786) — *sein Bild der leeren Position
        // in `Parts List`: «Part» ohne Auswahl. Gemessen: seit `complex` an `Electronic Parts` steht, las diese Zeile die Wahl des
        // Knotens als Wahl der Stelle, und die neue Zeile bekam kein Auswahlfeld; gefüllte Zeilen retteten sich über ihren
        // Satzverweis. Ein Behälter sagt, wie der Knoten seine Felder legt — nicht, wie ein Verweis auf seine Sätze aussieht.*
        $name = $this->rendererChosenAtEdge($relation, $resolved);

        // ⚠️ *Eine ausdrücklich gewählte Tabelle ist dieselbe Tabelle wie ohne Wahl, nur mit Einstellungen an der Stelle — etwa ohne
        // Kopfzeile (D-999). Ohne diese Zeile fiel die Quellenliste der Revision auf die Zusammenfassung zurück, sobald «table» dort stand.*
        return $name === '' || $name === SummaryRenderer::NAME || $name === TableRenderer::NAME;
    }

    /**
     * Ob die Kante den Komplex-Renderer festhält, den ihr Ziel schon hat — die Einstellung «untereinander» an einer Verweisliste,
     * deren Ziel selbst so gezeichnet wird ([D-1594](../../../docs/NewConcept/90-decision-log.md), D-798).
     *
     * @param array<string, ResolvedSetting> $resolved
     */
    private function holdsComplexAtEdge(array $resolved): bool
    {
        $wahl = $resolved['renderer'] ?? null;

        return $wahl instanceof ResolvedSetting && $wahl->heldAtEdge && ($wahl->value->text ?? '') === \Taxmod\Core\Renderer\ComplexRenderer::NAME;
    }

    /**
     * Der Renderer, der **an dieser Kante** gewählt ist — leer, wo dort nichts gewählt ist (D-786).
     *
     * @param array<string, ResolvedSetting> $resolved
     */
    private function rendererChosenAtEdge(Relation $relation, array $resolved): string
    {
        $wahl = $resolved['renderer'] ?? null;

        // ⚠️ *«Hier gesetzt», nicht «Besitzer = Kanten-Id»: Knoten und Kanten zählen ihre Ids getrennt, und ein Zielknoten mit derselben Id
        // wie die Kante gab seinen Renderer als Wahl der Stelle aus — das Verweisfeld wurde eine Knotenauswahl ohne Satzdialog (#568).*
        return $wahl instanceof ResolvedSetting && $wahl->setHere ? (string) ($wahl->value->text ?? '') : '';
    }

    /**
     * **Die eine Stelle, die sagt, ob eine Aggregation als Tabelle ihrer Sätze gezeichnet wird** — wenn der Komplex-Renderer ihren
     * Besitzer auslegt ([D-937](../../../docs/NewConcept/90-decision-log.md), nach [D-758](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ **Sein Wort zu D-758:** *«darunter die komplexen jeweils mit Überschrift, die eine Multiplizität von mehr als 1 haben, in
     * Tabellenform … bei höherer Multiplizität Datensätze hinzufügen und entfernen»*. *Gebaut war das nur für Kompositionen; eine
     * Liste von Satzverweisen («Positionen» an «Bestellungen» auf «Käufe», [D-933](../../../docs/NewConcept/90-decision-log.md)) stand als
     * Auswahlfelder da. Sein Wort am 2026-10-18: «das ist aber keine neue regel schau mal in der doku nach».*
     *
     * ⚠️ *Was hier zählt: eine Aggregation, keine Einstellung, mehrere Werte, und ihr Ziel hält Sätze — dieselbe Frage, die
     * {@see self::referencesRecords()} stellt; ein Verweis auf Knoten (`Herkunft`, eine Konstante) bleibt eine Auswahl. **Und an der
     * Kante ist kein Renderer gewählt**: die Anzeige einer Aggregation ist eine Wahl an der Kante
     * ([D-106](../../../docs/NewConcept/90-decision-log.md)) — wer dort etwas wählt, bekommt es, auch `summary`. Der Komplex-Renderer legt
     * nur aus, was niemand anders bestimmt hat.*
     *
     * @param array<string, ResolvedSetting> $resolved
     */
    /** @var array<int, bool> whether more than one field points at a node (CD-7: once per node and request) */
    private array $geteilteZiele = [];

    /** Whether more than one field points at this node — its records are then master data shared by several holders. */
    /**
     * {@see self::sharedTarget()} for many targets in one read — Revisionen-Seite 13.12.: 26 reads, one per field of a parts list.
     *
     * @param list<int> $nodeIds
     */
    private function sharedTargets(array $nodeIds): void
    {
        $offen = array_values(array_diff(array_unique($nodeIds), array_keys($this->geteilteZiele)));

        if ($this->relations === null || $offen === []) {
            return;
        }

        $zahl = array_fill_keys($offen, 0);

        foreach ($this->relations->fieldRelationsTo($offen) as $r) {
            if (! $r->isSetting() && isset($zahl[$r->toNodeId])) {
                $zahl[$r->toNodeId]++;
            }
        }

        foreach ($zahl as $id => $n) {
            $this->geteilteZiele[$id] = $n > 1;
        }
    }

    /** @var list<int> targets {@see self::sharedTarget()} will be asked about next, read together with the first one asked */
    private array $geteiltVorgemerkt = [];

    private function sharedTarget(int $nodeId): bool
    {
        if ($this->relations === null) {
            return false;
        }

        if (! isset($this->geteilteZiele[$nodeId])) {
            $this->sharedTargets([$nodeId, ...$this->geteiltVorgemerkt]);
            $this->geteiltVorgemerkt = [];
        }

        return $this->geteilteZiele[$nodeId] ??= count(array_filter(
            $this->relations->fieldRelationsTo([$nodeId]),
            static fn (Relation $r): bool => ! $r->isSetting()
        )) > 1;
    }

    private function listsRecordsAsTable(Relation $relation, ?SimpleType $type, array $resolved): bool
    {
        // ⚠️ *Und wer dort den Komplex-Renderer wählt, bekommt dieselben Sätze untereinander statt als Tabelle
        // ([D-1594](../../../docs/NewConcept/90-decision-log.md)) — dieselben Zeilen, nur anders ausgelegt, darum derselbe Weg.*
        $wahl = $this->rendererChosenAtEdge($relation, $resolved);

        // ⚠️ *Auch wo das Ziel selbst schon den Komplex-Renderer hat und die Kante ihn nur festhält (D-798): gemessen live am 2026-11-29
        // an «Revisionen» — der Akt war gesetzt, die Zeile der Kante nannte das Objekt des Knotens, und die Tabelle blieb.*
        if ($wahl === '' && $this->holdsComplexAtEdge($resolved)) {
            $wahl = \Taxmod\Core\Renderer\ComplexRenderer::NAME;
        }

        // ⚠️ Stefan 12.12. (Kabel › Schnittstelle: «wir haben schon für Schnittstellen einen Datensatz … das ist ein Designfehler»):
        // a list whose target several fields point at holds master data (Stammdaten) — it is chosen (Feld · Baum · Anlegen · Ansehen),
        // never edited inline as rows; saving an empty row there made empty master records. Without a choice at the field only a
        // target of this one field stays a table of its records (D-937). A choice at the field (table, complex) still holds.
        if ($wahl === '' && $this->sharedTarget($relation->toNodeId)) {
            return false;
        }

        return $relation->kind === RelationKind::Aggregation
            && ! $relation->isSetting()
            && $relation->multiplicity->allowsMany()
            && in_array($wahl, ['', TableRenderer::NAME, \Taxmod\Core\Renderer\ComplexRenderer::NAME], true)
            && $this->drawsAsSummary($relation, $type, $wahl === \Taxmod\Core\Renderer\ComplexRenderer::NAME ? [] : $resolved);
    }

    /**
     * Die Zusammenfassung dieser Sätze als Text — dieselben Worte, die ein Wähler zeigt
     * ([D-885](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Für ein Feld vom Typ «Zusammenfassung»: die Kante sagt über ihre Einstellung `summary_fields`, welche Felder
     * zusammengefasst werden; ohne Wahl gilt derselbe Rückfall wie im Wähler. Alle Sätze einer Kante in **einem** Lauf
     * (`CD-7`) — deshalb die Liste je Kante und nicht je Satz.*
     *
     * ⚠️ *`ownWords`: die Sätze mit ihren eigenen Worten benennen, ohne die Feldwahl am Ziel der Kante (D-902).*
     *
     * @param  list<array{relation: Relation, records: list<int>, fields?: list<int>, ownWords?: bool}> $auftrag
     * @return array<int, array<int, string>> Kanten-Id ⇒ Satz-Id ⇒ Text
     */
    public function summaryTextsOf(array $auftrag, bool $codes = true): array
    {
        $relations = [];
        $mehrfach  = [];
        $feldwahl  = [];

        foreach ($auftrag as $eines) {
            $relations[]                        = $eines['relation'];
            $mehrfach[$eines['relation']->id]   = array_values($eines['records']);

            if (($eines['fields'] ?? []) !== [] || ($eines['ownWords'] ?? false)) {
                $feldwahl[$eines['relation']->id] = array_values($eines['fields'] ?? []);
            }
        }

        if ($relations === []) {
            return [];
        }

        return $this->summariesOf($relations, [], [], Purpose::Display, [], [], $mehrfach, $feldwahl, $codes)['mehrfach'] ?? [];
    }

    /** @param bool $codes D-150: a unit value adds the code of its node's converter («100 nF (104)») — not in a text that is stored. */
    private function summariesOf(array $relations, array $values, array $resolved, Purpose $purpose, array $types = [], array $ownerValues = [], array $mehrfach = [], array $feldwahl = [], bool $codes = true): array
    {
        // *`mehrfach`: je mehrfachem Verweis alle seine Sätze, damit jeder ein Wort bekommt und nicht nur der erste (D-859).*
        $leer = ['worte' => [], 'angebot' => [], 'baum' => [], 'mehrfach' => [], 'fern' => []];

        if ($this->records === null || $this->resolver === null) {
            return $leer;
        }

        $betroffen = [];

        foreach ($relations as $relation) {
            if ($this->drawsAsSummary($relation, $types[$relation->id] ?? null, $resolved[$relation->id] ?? [])
                || ($values[$relation->id] ?? null)?->referenceSpace === ReferenceSpace::Record
                // ⚠️ *Auch eine Kante, für die nur Sätze genannt sind — der Weg von {@see self::summaryTextsOf()} (D-885).*
                || ($mehrfach[$relation->id] ?? []) !== []) {
                $betroffen[] = $relation;
            }
        }

        if ($betroffen === []) {
            return $leer;
        }

        $ziele    = $this->gemerkteKnoten(array_values(array_unique(array_map(static fn (Relation $r): int => $r->toNodeId, $betroffen))));
        $angebote = [];
        $satzIds  = [];

        // ⚠️ **Das Angebot sind alle Sätze unter dem Ziel, nicht nur die am Ziel selbst.** *Sein Befund: «Software hat Hersteller,
        // Version als Summary, aber angezeigt wird die Id» — die Sätze der Betriebssysteme liegen an DOS, Windows, OS/2 unter
        // «Software»; das Angebot kannte nur das Ziel, der gewählte Satz stand nicht darin, also blieb die Nummer.* Ein Unterbaum
        // je Ziel, dann **eine** Abfrage für alle Sätze aller Knoten (`CD-7`).
        $unterZiel = [];

        if ($purpose === Purpose::Edit) {
            foreach ($ziele as $ziel) {
                // ⚠️ **«Jeder Satz unter Model» wird nicht geladen, sondern gesucht** ([D-958](../../../docs/NewConcept/90-decision-log.md), F3a).
                // *Das wären alle Sätze des Modells samt Werten auf jeder Seite mit einem solchen Feld — die Auswahl «Models» allein war
                // schon 171 KB (D-898). Der Wähler fragt den Rand nach Treffern; geladen wird hier nur das Wort des gewählten Satzes.*
                if ($this->framework->isProtected($ziel) && $this->framework->branchOf($ziel) === Branch::Model) {
                    foreach ($betroffen as $relation) {
                        if ($relation->toNodeId === $ziel->id) {
                            // *Der Wert ist der Knoten, unter dem gesucht wird — 0 heisst: unter ganz `Model`.*
                            $leer['fern'][$relation->id] = 0;
                        }
                    }

                    continue;
                }

                $unterZiel[$ziel->id] = [$ziel->id, ...array_map(static fn (Node $n): int => $n->id, $this->gemerkterUnterbaum($ziel))];
            }
        }

        $saetzeJeKnoten = $unterZiel === [] ? [] : $this->records->ofNodes(array_values(array_unique(array_merge(...array_values($unterZiel)))));

        // ⚠️ **Ab {@see self::SUCHEN_AB} Sätzen unter dem Ziel wird gesucht statt geladen** ([D-1587](../../../docs/NewConcept/90-decision-log.md)).
        // *Gemessen am 2026-11-21 live: «Variante von» eines Bauplans 1,8 s für 2 KB Ausgabe — die Zeit lag im Lesen der Werte aller
        // Materialien, nur damit jeder einen Namen hat. Gezählt wird an den schon gelesenen Satzzeilen, ohne Werte; gesucht wird unter dem
        // Ziel, nicht unter ganz `Model`. Eine Vorbelegung urteilt dann über die Treffer der Suche ({@see self::presetVerdictFor()}).*
        foreach ($unterZiel as $zielId => $knotenIds) {
            $zahl = 0;

            foreach ($knotenIds as $knotenId) {
                foreach ($saetzeJeKnoten[$knotenId] ?? [] as $satz) {
                    $zahl += $satz->recordType === RecordType::Settings ? 0 : 1;
                }
            }

            if ($zahl < self::SUCHEN_AB) {
                continue;
            }

            foreach ($betroffen as $relation) {
                if ($relation->toNodeId === $zielId) {
                    $leer['fern'][$relation->id] = $zielId;
                }
            }
        }

        foreach ($betroffen as $relation) {
            if ($purpose === Purpose::Edit && ! isset($leer['fern'][$relation->id])) {
                foreach ($unterZiel[$relation->toNodeId] ?? [] as $knotenId) {
                    foreach ($saetzeJeKnoten[$knotenId] ?? [] as $satz) {
                        if ($satz->recordType !== RecordType::Settings) {
                            $angebote[$relation->id][] = $satz->id;
                            $satzIds[]                 = $satz->id;
                        }
                    }
                }
            }

            $wert = $values[$relation->id] ?? null;

            if ($wert?->referenceSpace === ReferenceSpace::Record && $wert->reference !== null) {
                $satzIds[] = $wert->reference;
            }

            foreach ($mehrfach[$relation->id] ?? [] as $weiterer) {
                $satzIds[] = $weiterer;
            }

            // ⚠️ **Eine Zeile liest die gewählten Sätze aller Zeilen ihrer Stückliste, nicht nur den eigenen** (`CD-7`, [D-1587](../../../docs/NewConcept/90-decision-log.md)).
            // *Gemessen am 2026-11-29 live an «Revisionen»: 307 Abfragen statt 249, bei 17 Fernfeldern. Ohne Angebot — beim Fernfeld und
            // beim blossen Zeigen — bleibt je Zeile nur ihr gewählter Satz: der Schlüssel unten war je Zeile ein anderer, und die Worte samt
            // Feldern, Einstellungen und Knoten wurden je Zeile neu gelesen. Mit den Sätzen aller Zeilen ist er einer je Stückliste.*
            foreach (array_keys($this->gewaehlteJeFeld[$relation->id] ?? []) as $mitgewaehlt) {
                $satzIds[] = $mitgewaehlt;
            }
        }

        $satzIds = array_values(array_unique($satzIds));

        if ($satzIds === []) {
            // Stefan 22.12. («versandart + macht nix»): with no record to offer yet, the dialog still shows the branch where one is made.
            if ($purpose === Purpose::Edit && $this->newRecordUrl !== null) {
                foreach ($betroffen as $relation) {
                    if (! isset($leer['fern'][$relation->id]) && isset($ziele[$relation->toNodeId])) {
                        $leer['baum'][$relation->id] = $this->recordTreeOf($ziele[$relation->toNodeId], [], []);
                    }
                }
            }

            return $leer;
        }

        // ⚠️ **Die Worte aller angebotenen Sätze einmal je Angebot, nicht je Zeile** (`CD-7`, D-1482 Nachtrag 3). *Gemessen am 2026-11-21
        // live: das Feld «Revisionen» eines Bauplans 15,7 s bei 108 Abfragen — jede Position der Stückliste lief für ihren Wähler «Part»
        // alle Sätze unter dem Ziel neu durch, obwohl sich von Zeile zu Zeile nur der gewählte Satz und die Vorbelegung ändern. Was nicht
        // von der Zeile abhängt, hängt an: den Kanten, dem Zweck, den Sätzen und der mitgebrachten Feldwahl.*
        $geordnet = $satzIds;
        sort($geordnet);
        $schluessel = implode(',', array_map(static fn (Relation $r): int => $r->id, $betroffen)) . '|' . $purpose->name . '|' . md5(implode(',', $geordnet)) . '|' . md5(serialize($feldwahl)) . ($codes ? '' : '|ohne-code');

        if (isset($this->gemerkteWorte[$schluessel])) {
            [$wort, $eigenesWort, $suche, $felder, $werte] = $this->gemerkteWorte[$schluessel];

            return $this->summaryAnswer($leer, $betroffen, $values, $ownerValues, $mehrfach, $feldwahl, $purpose, $ziele, $angebote, $saetzeJeKnoten, $unterZiel, $wort, $eigenesWort, $suche, $felder, $werte, $schluessel);
        }

        [$saetze, $werte] = $this->gemerkteSaetze($satzIds);

        // ⚠️ *Die Halter der Revisionen gleich mitladen — ihr Wort steht vor dem des Satzes (D-903), samt ihren inneren Verweisen.*
        $halter = $this->eindeutigeHalter($saetze);

        if ($halter !== []) {
            [$halterSaetze, $halterWerte] = $this->gemerkteSaetze(array_values($halter));
            $saetze += $halterSaetze;
            $werte  += $halterWerte;
        }

        // ⚠️ **Ein Verweis in der Zusammenfassung bekommt selbst sein Wort — eine Stufe tief.** *Sein Wort: «ist doch ein Verweis auf
        // den Datensatz, eigentlich sollte da Microsoft Corp. DOS 4.0 stehen». Ein Knotenverweis heisst wie sein Knoten, ein
        // Satzverweis wie die Zusammenfassung seines Satzes. Die inneren Sätze und Knoten in je einer Abfrage mehr.*
        // ⚠️ **Seit [D-935](../../../docs/NewConcept/90-decision-log.md) zwei Stufen, und dort ist Schluss.** *Sein Wort «gleiche regel
        // fürs mainboard»: das Board im Vergleich hiess «386-SC-HG» statt «FIC · 386-SC-HG», weil sein Hersteller ein Satzverweis eine
        // Stufe tief ist. Die zweite Stufe nennt ihre Sätze mit ihren eigenen Worten und folgt keinem Verweis mehr — sonst läse die Seite
        // Satz für Satz weiter. Ihre Sätze in **einer** Abfrage mehr (`CD-7`).*
        $innereSaetze = [];
        $innereKnoten = [];

        foreach ($werte as $zeilen) {
            foreach ($zeilen as $zeile) {
                if ($zeile->value->reference === null) {
                    continue;
                }

                if ($zeile->value->referenceSpace === ReferenceSpace::Record) {
                    $innereSaetze[$zeile->value->reference] = true;
                } elseif ($zeile->value->referenceSpace === ReferenceSpace::Node) {
                    $innereKnoten[$zeile->value->reference] = true;
                }
            }
        }

        $innereSaetze = array_values(array_diff(array_keys($innereSaetze), $satzIds));
        $innen        = [];
        $zweiteStufe  = [];

        if ($innereSaetze !== []) {
            [$innereSaetzeGelesen, $innereWerte] = $this->gemerkteSaetze($innereSaetze);
            $saetze += $innereSaetzeGelesen;
            $werte  += $innereWerte;

            // *Auch ein innerer Satz kann eine Revision sein — das Exemplar nennt sein Board über sie.*
            $innereHalter = $this->eindeutigeHalter($innereSaetzeGelesen);

            if ($innereHalter !== []) {
                $halter += $innereHalter;
                [$halterSaetze, $halterWerte] = $this->gemerkteSaetze(array_values($innereHalter));
                $saetze += $halterSaetze;
                $werte  += $halterWerte;
            }

            // *Die zweite Stufe (D-935): worauf die inneren Sätze und ihre Halter zeigen, was noch nicht gelesen ist — alle auf einmal.*
            $innen = [...array_keys($innereSaetzeGelesen), ...array_values($innereHalter)];

            foreach ($innen as $innererSatz) {
                foreach ($werte[$innererSatz] ?? [] as $zeile) {
                    if ($zeile->value->referenceSpace === ReferenceSpace::Record && $zeile->value->reference !== null
                        && ! array_key_exists($zeile->value->reference, $werte)) {
                        $zweiteStufe[$zeile->value->reference] = true;
                    }
                }
            }

            if ($zweiteStufe !== []) {
                [$zweiteSaetze, $zweiteWerte] = $this->gemerkteSaetze(array_keys($zweiteStufe));
                $saetze += $zweiteSaetze;
                $werte  += $zweiteWerte;
            }
        }

        $knotenNamen = [];

        // *Auch die Knoten der Teile — ein Einheitenwert nennt seine Einheit und sein Präfix erst eine Stufe tiefer («330 Ohm»).*
        // *Und die der zweiten Stufe und der inneren Halter, denn auch dort steht ein Teil (D-935).*
        foreach ([...$innereSaetze, ...$innen, ...array_keys($zweiteStufe)] as $innererSatz) {
            foreach ($werte[$innererSatz] ?? [] as $zeile) {
                if ($zeile->value->referenceSpace === ReferenceSpace::Node && $zeile->value->reference !== null) {
                    $innereKnoten[$zeile->value->reference] = true;
                }
            }
        }

        // ⚠️ *Die Bezugswährung mit, damit ihr Zeichen da ist, wenn ein Betrag in fremder Währung umgerechnet wird (D-966).*
        if ($innereKnoten !== [] && $this->referenceCurrency !== null) {
            $innereKnoten[$this->referenceCurrency->unitNodeId] = true;
        }

        foreach ($innereKnoten === [] ? [] : $this->gemerkteKnoten(array_keys($innereKnoten)) as $knoten) {
            $knotenNamen[$knoten->id] = $knoten->name;
        }

        // ⚠️ **Präfix und Einheit als Zeichen** ([D-797](../../../docs/NewConcept/90-decision-log.md)) — *sein Bild: «33 Farad micro»
        // und «-20 20 Prozent» in der Stückliste, sein Wort: «should be -/+20%». Erkannt am Anker des Gerüsts (Kind von `Prefixes`,
        // unter `Base units`), nicht am Namen; das Zeichen ist die Beschriftung der Rolle `symbol`, sonst der Name.*
        $praefixAnker = $this->framework->anchor(\Taxmod\Core\Model\NodeClass\Anchor::Prefixes);
        $einheitAnker = $this->framework->anchor(\Taxmod\Core\Model\NodeClass\Anchor::Units);
        $istPraefix   = [];
        $istEinheit   = [];
        $bekannte     = $innereKnoten === [] ? [] : $this->gemerkteKnoten(array_keys($innereKnoten));

        foreach ($bekannte as $knoten) {
            if ($praefixAnker !== null && $knoten->parentNodeId === $praefixAnker->id) {
                $istPraefix[$knoten->id] = true;
            } elseif ($einheitAnker !== null && in_array($einheitAnker->id, array_map('intval', $knoten->ancestorIds()), true)) {
                $istEinheit[$knoten->id] = true;
            }
        }

        $zeichenKnoten = array_values(array_intersect_key($bekannte, $istPraefix + $istEinheit));
        $zeichen       = $zeichenKnoten === [] ? [] : ($this->labels?->forNodes($zeichenKnoten, SeededRole::Symbol, '') ?? []);

        // ⚠️ *Eine Einheit, deren Zeichen ohne Abstand an der Zahl steht («0,91″», [D-1175](../../../docs/NewConcept/90-decision-log.md)),
        // sagt das selbst mit der Einstellung `direkt_an_zahl` — keine Einheit wird hier mit Namen erkannt.*
        $ohneAbstand = [];

        foreach ($zeichenKnoten as $knoten) {
            if (isset($istEinheit[$knoten->id]) && $this->resolver !== null) {
                if (($this->resolver->ownOf($knoten)[self::DIREKT_AN_ZAHL] ?? null)?->value->asBool() === true) {
                    $ohneAbstand[$knoten->id] = true;
                }
            }
        }

        // D-1772: per unit shown here, the prefixes it offers with their factor and sign — only for shown words, never a stored text.
        $praefixWahl = $codes ? $this->prefixChoicesOf(array_values(array_intersect_key($bekannte, $istEinheit)), $praefixAnker) : [];

        $dezimal = $this->decimalSeparator;


        $felder = [];

        foreach ($betroffen as $relation) {
            $ziel = $ziele[$relation->toNodeId] ?? null;

            if ($ziel === null) {
                continue;
            }

            $gewaehlt = [];
            $anKante  = false;

            foreach ($this->resolver->listOf($ziel, SummaryRenderer::FIELDS, $relation) as $glied) {
                $anKante = $anKante || $glied->setHere;

                if ($glied->aktiv && $glied->reference !== null) {
                    $gewaehlt[] = $glied->reference;
                }
            }

            // D-1367: only a choice made at the edge speaks for every record. Without one, the list at the target is just the nearest
            // ancestor's default, and a record's own node (or a node between it and the target) with its own list must win. Measured
            // 2026-11-14: «Kabel» chose [Bezeichnung], and «USB-Kabel»'s own [Bezeichnung, Kabelenden, Länge] was never asked.
            $gewaehlt = $anKante ? $gewaehlt : [];

            // ⚠️ *Wer die Felder selbst mitbringt, bekommt sie auch — der Weg von {@see self::summaryTextsOf()} (D-885).*
            // ⚠️ *Eine leere Liste heisst «die Worte des Satzes selbst», nicht «keine Wahl» (D-902): wer die verweisenden Sätze benennt,
            // fragt über deren Kante — und die Feldwahl ihres Ziels gehört zum Satz, auf den gezeigt wird, nicht zu ihnen.*
            $felder[$relation->id] = array_key_exists($relation->id, $feldwahl) ? $feldwahl[$relation->id] : $gewaehlt;
        }

        // ⚠️ **Ohne Wahl das erste Textfeld — beim Knoten des Satzes, nicht am Ziel der Kante.** *Sein Befund am
        // 2026-09-12: «warum sieht das anders aus als summary bei Hersteller» — der Nachfolger zeigte «#20068», weil die Kante auf
        // «Software» zeigt und Software keine Felder hat; die Felder des Satzes gehören OS, dem Vater seines Knotens. Die Sätze
        // liegen unter dem Ziel, also entscheidet ihr Knoten. Alle Besitzer in einer Abfrage, dann je Knoten das erste Textfeld.*
        $knotenIds = [];

        foreach ($saetze as $satz) {
            $knotenIds[$satz->nodeId] = true;
        }

        $alleFelder         = [];
        $erstesTextfeld     = [];
        $feldwahlJeKnoten   = [];
        $trennerJeKnoten  = [];
        $vorsatzJeKnoten  = [];
        $rasterJeKnoten     = [];
        $massJeKnoten       = [];
        $kantenWahl         = [];
        $textfelderJeKnoten = [];
        $artNamen           = [];

        if ($knotenIds !== [] && $this->relations !== null) {
            $besitzerJeKnoten = [];
            $alleBesitzer     = [];

            $satzKnoten = $this->gemerkteKnoten(array_keys($knotenIds));
            $zuLaden    = [];

            foreach ($satzKnoten as $knoten) {
                foreach ($this->framework->inheritanceOwnersOf($knoten) as $besitzerId) {
                    $zuLaden[$besitzerId] = true;
                }
            }

            // ⚠️ **Die Einstellungen aller Knoten und Besitzer in einem Zug** (`CD-7`, D-1482 Nachtrag 3). *Gemessen am 2026-11-21 an
            // «Variante von»: 565 Abfragen für ein Feld — je Knoten unter dem Ziel fragte {@see SettingsResolver::listOf()} seine
            // Zeilen, das Objekt dahinter und dessen Zeilen einzeln, drei Abfragen je Knoten.*
            $this->resolver->preload(array_values($this->gemerkteKnoten(array_keys($zuLaden))));

            foreach ($satzKnoten as $knoten) {
                $besitzerJeKnoten[$knoten->id] = $this->framework->inheritanceOwnersOf($knoten);
                $alleBesitzer                  = [...$alleBesitzer, ...$besitzerJeKnoten[$knoten->id]];

                // ⚠️ *Die Feldwahl eines inneren Satzes kommt von seinem Knoten oder dem nächsten Vorfahren, der eine trägt —
                // `summary_fields` steht an «Software», der Satz liegt an «DOS». Gesucht vom Knoten aufwärts, der nächste gewinnt.*
                foreach (array_reverse($besitzerJeKnoten[$knoten->id]) as $besitzerId) {
                    $besitzer = $besitzerId === $knoten->id ? $knoten : $this->gemerkterKnoten($besitzerId);

                    if ($besitzer === null) {
                        continue;
                    }

                    $gewaehlt = [];

                    foreach ($this->resolver->listOf($besitzer, SummaryRenderer::FIELDS) as $glied) {
                        if ($glied->aktiv && $glied->reference !== null) {
                            $gewaehlt[] = $glied->reference;
                        }
                    }

                    if ($gewaehlt !== []) {
                        $feldwahlJeKnoten[$knoten->id] = $gewaehlt;
                        // N27 (2.0): the separators come from the node that gives the rule.
                        $trenner = SummaryRenderer::separators((string) (($this->resolver->ownOf($besitzer)[SummaryRenderer::SEPARATORS] ?? null)?->value->text ?? ''));

                        if ($trenner !== []) {
                            $trennerJeKnoten[$knoten->id] = $trenner;
                        }

                        break;
                    }
                }

                // Prefix before a part's own word where it is named after its holder (D-903), from the nearest owner that sets one.
                foreach (array_reverse($besitzerJeKnoten[$knoten->id]) as $besitzerId) {
                    $besitzer = $besitzerId === $knoten->id ? $knoten : $this->gemerkterKnoten($besitzerId);
                    $vorsatz  = $besitzer === null ? '' : SummaryRenderer::prefix((string) (($this->resolver->ownOf($besitzer)[SummaryRenderer::PREFIX] ?? null)?->value->text ?? ''));

                    if ($vorsatz !== '') {
                        $vorsatzJeKnoten[$knoten->id] = $vorsatz;

                        break;
                    }
                }

                // D-1390: the nearest owner naming two grid fields (rows, total) makes the total read «rows×(total/rows)».
                foreach (array_reverse($besitzerJeKnoten[$knoten->id]) as $besitzerId) {
                    $besitzer = $besitzerId === $knoten->id ? $knoten : $this->gemerkterKnoten($besitzerId);

                    if ($besitzer === null) {
                        continue;
                    }

                    $paar = [];

                    foreach ($this->resolver->listOf($besitzer, \Taxmod\Core\Model\NodeClass\Category::RASTER_FELDER) as $glied) {
                        if ($glied->aktiv && $glied->reference !== null) {
                            $paar[] = (int) $glied->reference;
                        }
                    }

                    if (count($paar) === 2) {
                        $rasterJeKnoten[$knoten->id] = $paar;
                        break;
                    }
                }

                // D-1399: the nearest owner naming measure fields makes them one word «6 × 6 × 13 mm».
                foreach (array_reverse($besitzerJeKnoten[$knoten->id]) as $besitzerId) {
                    $besitzer = $besitzerId === $knoten->id ? $knoten : $this->gemerkterKnoten($besitzerId);

                    if ($besitzer === null) {
                        continue;
                    }

                    $masse = [];

                    foreach ($this->resolver->listOf($besitzer, \Taxmod\Core\Model\NodeClass\Category::MASS_FELDER) as $glied) {
                        if ($glied->aktiv && $glied->reference !== null) {
                            $masse[] = (int) $glied->reference;
                        }
                    }

                    if ($masse !== []) {
                        $massJeKnoten[$knoten->id] = $masse;
                        break;
                    }
                }
            }

            $alleFelder = $this->relations->fieldRelationsOf(array_values(array_unique($alleBesitzer)));
            $typen      = $this->typesOf($alleFelder);

            // D-1402: a choice made at the edge a part is reached through speaks for the part's word inside a name too — the pin rows of a
            // display read their signals «GND / VCC / SCL / SDA», while elsewhere they keep their own word.
            foreach ($alleFelder as $feld) {
                if ($feld->isSetting() || isset($typen[$feld->id])) {
                    continue;
                }

                $ziel = $this->gemerkterKnoten($feld->toNodeId);

                if ($ziel === null) {
                    continue;
                }

                $gewaehlt = [];
                $anKante  = false;

                foreach ($this->resolver->listOf($ziel, SummaryRenderer::FIELDS, $feld) as $glied) {
                    $anKante = $anKante || $glied->setHere;

                    if ($glied->aktiv && $glied->reference !== null) {
                        $gewaehlt[] = (int) $glied->reference;
                    }
                }

                if ($anKante && $gewaehlt !== []) {
                    $kantenWahl[$feld->id] = $gewaehlt;
                }
            }

            // *Der Name des Knotens jedes Satzes — für ein Glied {@see self::KNOTENNAME} der Feldwahl (D-954 Regel 4).*
            foreach ($this->gemerkteKnoten(array_keys($knotenIds)) as $knoten) {
                $artNamen[$knoten->id] = $knoten->name;
            }
            $nachBesitzer = [];

            $alleTexte = [];

            foreach ($alleFelder as $feld) {
                if (! $feld->isSetting() && ($typen[$feld->id] ?? null) === SimpleType::Text) {
                    $nachBesitzer[$feld->fromNodeId] ??= $feld->id;
                    $alleTexte[$feld->fromNodeId][] = $feld->id;
                }
            }

            foreach ($besitzerJeKnoten as $knotenId => $besitzer) {
                foreach ($besitzer as $einer) {
                    if (isset($nachBesitzer[$einer])) {
                        $erstesTextfeld[$knotenId] = $nachBesitzer[$einer];
                        break;
                    }
                }

                // ⚠️ *Alle Textfelder in Erbfolge, von oben nach unten — der Rückfall nimmt das erste, das im Satz einen Wert hat. Gemessen am
                // Mainboard: das erste Textfeld von oben war leer, und die Revision zeigte «#29946» statt ihrer Bezeichnung «1.3».*
                foreach ($besitzer as $einer) {
                    foreach ($alleTexte[$einer] ?? [] as $textfeld) {
                        $textfelderJeKnoten[$knotenId][] = $textfeld;
                    }
                }
            }

            // ⚠️ **Wo eine Namensregel den Namen bildet, ist er das Wort des Satzes** (Live-Befund 23.12.2026: CPUs nannten den Hersteller
            // doppelt, Boards ohne Version — die eigene Wortliste des Knotens folgte der Regel nicht). *Gespeicherter und gezeigter Name
            // kommen so aus einer Regel: wird das Namensfeld (das erste Textfeld in Erbfolge, «Bezeichnung») an diesem Knoten zusammengesetzt ({@see self::zusammengesetztHier()},
            // derselbe Weg wie {@see SummaryWriter}), schlägt es die Liste am Knoten. Ein anderes zusammengesetztes Feld ist kein Name. Eine Feldwahl an der Kante gilt weiter.*
            $feldNachId = [];

            foreach ($alleFelder as $feld) {
                $feldNachId[$feld->id] = $feld;
            }

            foreach ($erstesTextfeld as $knotenId => $textfeld) {
                if (isset($feldNachId[$textfeld]) && $this->zusammengesetztHier($feldNachId[$textfeld], $knotenId)) {
                    $feldwahlJeKnoten[$knotenId] = [$textfeld];
                }
            }
        }

        // ⚠️ *Zwei Zahlen eines Teils verbindet sein Knoten selbst, wenn er es sagt (`zahlen_verbinder`, [D-1189](../../../docs/NewConcept/90-decision-log.md)):
        // ein Raster «20 × 4 Zeichen» statt des Bereichs «4 … 20». Das Zeichen steht zwischen zwei Leerzeichen wie ein Malzeichen nach SI/DIN 1338
        // ([D-1194](../../../docs/NewConcept/90-decision-log.md)); die Einstellung schneidet Leerzeichen ab. Ohne Angabe bleibt der Bereich.*
        $verbinder = [];
        $stellen   = [];

        if ($this->resolver !== null && $knotenIds !== []) {
            foreach ($this->gemerkteKnoten(array_keys($knotenIds)) as $knoten) {
                $text = ($this->resolver->ownOf($knoten)[self::ZAHLEN_VERBINDER] ?? null)?->value->text;
                // D-1715: «2,90 €», not «2,9 €» — the fewest decimals the data element (or its group «Geldbetrag») asks for.
                $stellen[$knoten->id] = $this->resolver->minDecimalsOf($knoten);

                if ($text !== null && $text !== '') {
                    $verbinder[$knoten->id] = $text;
                }
            }
        }

        // D-1715 at the field's target (Earth r44, 29.12.): a part stored at the general unit value («Einheitenwert» 4232) still shows the
        // decimals of the element its field points at («Preis» → «Geldbetrag» 2). The field that holds the part says it, not the part's node.
        $stellenJeSatz = [];

        if ($this->resolver !== null && $this->relations !== null) {
            $d1715Teile = [];

            // Earth r45: the records asked for through a field are its targets — the owner page's preview and list show a unit value
            // part by its summary, asked of the part alone. They follow that field's target, too. Not where the field is itself among the
            // fields asked (fieldWords): there the records are its owners, and their parts follow below.
            foreach ($betroffen as $d1715Feld) {
                if (in_array($d1715Feld->id, $feldwahl[$d1715Feld->id] ?? [], true)) {
                    continue;
                }

                $d1715Wert = $values[$d1715Feld->id] ?? null;

                foreach ([
                    ...($d1715Wert?->referenceSpace === ReferenceSpace::Record && $d1715Wert->reference !== null ? [(int) $d1715Wert->reference] : []),
                    ...array_map('intval', $mehrfach[$d1715Feld->id] ?? []),
                    ...array_map('intval', array_keys($this->gewaehlteJeFeld[$d1715Feld->id] ?? [])),
                ] as $d1715Teil) {
                    $d1715Teile[$d1715Feld->id][] = $d1715Teil;
                }
            }

            foreach ($werte as $d1715Zeilen) {
                foreach ($d1715Zeilen as $d1715Zeile) {
                    if ($d1715Zeile->value->referenceSpace === ReferenceSpace::Record && $d1715Zeile->value->reference !== null) {
                        $d1715Teile[$d1715Zeile->relationId][] = (int) $d1715Zeile->value->reference;
                    }
                }
            }

            $d1715Felder = $d1715Teile === [] ? [] : $this->relations->byIds(array_keys($d1715Teile));
            $d1715Ziele  = $this->gemerkteKnoten(array_map(static fn (Relation $f): int => $f->toNodeId, array_values($d1715Felder)));

            foreach ($d1715Felder as $d1715Feld) {
                $d1715Ziel = $d1715Ziele[$d1715Feld->toNodeId] ?? null;
                $d1715Zahl = $d1715Ziel === null ? 0 : $this->resolver->minDecimalsOf($d1715Ziel, $d1715Feld);

                foreach ($d1715Zahl === 0 ? [] : $d1715Teile[$d1715Feld->id] ?? [] as $d1715Teil) {
                    $stellenJeSatz[$d1715Teil] = max($stellenJeSatz[$d1715Teil] ?? 0, $d1715Zahl);
                }
            }
        }

        // ⚠️ *Gemessen live am 2026-12-02 (0.2.292): 195 der 199 Kapazitäten liegen nicht am Knoten «Kapazität (elektrisch)», auf den das
        // Feld zeigt — der Konverter wird darum am Ziel des Feldes gelesen, das den Teil hält, und erst dann am Knoten des Teils.*
        $zielJeFeld = [];

        foreach ([...$betroffen, ...$alleFelder] as $feld) {
            $zielJeFeld[$feld->id] = $feld->toNodeId;
        }

        [$wandler, $umrechnungen] = $codes ? $this->quantityCodesFor(array_values(array_unique([...array_keys($knotenIds), ...array_values($zielJeFeld)])), $bekannte) : [[], []];
        $wandlerJeTeil = [];

        foreach ($wandler === [] ? [] : $betroffen as $relation) {
            $einer = $wandler[$relation->toNodeId] ?? null;

            foreach ($einer === null ? [] : [($values[$relation->id] ?? null)?->reference, ...($mehrfach[$relation->id] ?? [])] as $teil) {
                if ($teil !== null) {
                    $wandlerJeTeil[(int) $teil] = $einer;
                }
            }
        }

        foreach ($wandler === [] ? [] : $werte as $zeilen) {
            foreach ($zeilen as $zeile) {
                $einer = $wandler[$zielJeFeld[$zeile->relationId] ?? 0] ?? null;

                if ($einer !== null && $zeile->value->referenceSpace === ReferenceSpace::Record && $zeile->value->reference !== null) {
                    $wandlerJeTeil[(int) $zeile->value->reference] = $einer;
                }
            }
        }

        $bezugsWaehrung = $this->referenceCurrency;
        $eigenesWort = static function (int $satzId, array $feldIds, int $stufe = 0, bool $ohneWahl = false) use (&$wort, &$eigenesWort, $werte, $saetze, $erstesTextfeld, $feldwahlJeKnoten, $textfelderJeKnoten, $knotenNamen, $zeichen, $istPraefix, $istEinheit, $artNamen, $bezugsWaehrung, $ohneAbstand, $dezimal, $verbinder, $stellen, $stellenJeSatz, $rasterJeKnoten, $massJeKnoten, $kantenWahl, $wandler, $wandlerJeTeil, $umrechnungen, $praefixWahl, $trennerJeKnoten): string {
            $teile    = [];
            $beginn   = [];
            $knotenId = ($saetze[$satzId] ?? null)?->nodeId;
            $ausWahl  = false;

            if ($feldIds === [] && ! $ohneWahl && $knotenId !== null && isset($feldwahlJeKnoten[$knotenId])) {
                $feldIds = $feldwahlJeKnoten[$knotenId];
                $ausWahl = true;
            } elseif ($feldIds === [] && $knotenId !== null) {
                // *Ohne Feldwahl das erste Textfeld mit Wert, in Erbfolge von oben; hat keines einen, das erste überhaupt.*
                $gefuellt = [];

                foreach ($werte[$satzId] ?? [] as $zeile) {
                    if ($zeile->value->text !== null && trim($zeile->value->text) !== '') {
                        $gefuellt[$zeile->relationId] = true;
                    }
                }

                foreach ($textfelderJeKnoten[$knotenId] ?? [] as $textfeld) {
                    if (isset($gefuellt[$textfeld])) {
                        $feldIds = [$textfeld];

                        break;
                    }
                }

                if ($feldIds === [] && isset($erstesTextfeld[$knotenId])) {
                    $feldIds = [$erstesTextfeld[$knotenId]];
                }
            }

            // ⚠️ **Ein Teil ohne Feldwahl und ohne Textfeld zeigt seine Werte** — *gemessen an einem Widerstand: die Zusammenfassung las
            // «0207 · #24558 · #25187», weil «Widerstandswert» ein Einheitenwert-Teil ist und keinen Text trägt. Eine Stufe tief also alle
            // Werte in ihrer Reihenfolge: «330 Ohm», «-20 20 Prozent».* *Auch ganz oben, wenn die Teile selbst gefragt sind — der Vergleich
            // nannte mehrere Takte eines Mainboards «#33615, #33616» (gemessen am 2026-10-17, D-925).*
            if ($feldIds === []) {
                $zahlen     = [];
                $roheZahlen = [];
                $praefix    = '';
                $einheit    = '';
                $einheitId  = null;
                $praefixId  = null;
                $sonst      = [];
                $kurs       = null;
                $bezug      = $bezugsWaehrung;

                foreach ($werte[$satzId] ?? [] as $zeile) {
                    $v = $zeile->value;

                    if ($v->isNothing() || $v->referenceSpace === ReferenceSpace::Record) {
                        continue;
                    }

                    // ⚠️ *Der eingefrorene Kurs ist keine zweite Zahl des Betrags — sonst läse «22.29 $» als Bereich «22.29 … 1.16» (D-966).*
                    if ($bezug !== null && $zeile->relationId === $bezug->rateFieldId) {
                        $kurs = $v->decimal ?? ($v->int === null ? null : (string) $v->int);

                        continue;
                    }

                    if ($v->referenceSpace === ReferenceSpace::Node && $v->reference !== null) {
                        $knotenWort = (string) ($zeichen[$v->reference] ?? $knotenNamen[$v->reference] ?? '');

                        if (isset($istPraefix[$v->reference])) {
                            $praefix   = $knotenWort;
                            $praefixId = $v->reference;
                        } elseif (isset($istEinheit[$v->reference])) {
                            $einheit   = $knotenWort;
                            $einheitId = $v->reference;
                        } else {
                            $sonst[] = $knotenWort;
                        }
                    } elseif ($v->decimal !== null || $v->int !== null) {
                        $roh      = $v->decimal ?? (string) $v->int;
                        $zahl     = str_contains($roh, '.') ? rtrim(rtrim($roh, '0'), '.') : $roh;
                        $roheZahlen[] = $zahl;
                        $zahlen[]     = DecimalText::shown($v->decimal === null ? $zahl : DecimalText::padded($zahl, max($stellenJeSatz[$satzId] ?? 0, $stellen[$knotenId ?? 0] ?? 0)), $dezimal);
                    } elseif (! $v->isAReference()) {
                        $sonst[] = $v->rawValue();
                    }
                }

                // D-1772: a number out of range shows in the prefix that fits — in the reference unit of its quantity where the unit is a
                // plain multiple of it («262144 bit» → «32 KiB»), else in its own unit. The part itself stays as it is stored.
                $wahl      = $einheitId === null || $kurs !== null ? null : ($praefixWahl[$einheitId] ?? null);
                $gespeichert = $wahl === null || $praefixId === null ? null : ($wahl['all'][$praefixId] ?? null);

                if ($wahl !== null && ! \Taxmod\Core\Service\ShownPrefix::fits($roheZahlen, $gespeichert, $wahl['offered'], $wahl['named'])) {
                    $gezeigt = null;

                    if ($wahl['reference'] !== null) {
                        $imBezug = array_map(static fn (string $zahl): string => \Taxmod\Core\Service\ShownPrefix::inReference($zahl, $gespeichert, $wahl['reference']['factor']), $roheZahlen);
                        $gezeigt = \Taxmod\Core\Service\ShownPrefix::of($imBezug, null, $wahl['reference']['offered'], $wahl['reference']['named'])
                            ?? ['numbers' => array_map(static fn (string $zahl): string => \Taxmod\Core\Service\ShownPrefix::rounded((float) $zahl), $imBezug), 'symbol' => ''];
                        $einheit = $wahl['reference']['symbol'];
                    } elseif ($wahl['offered'] !== []) {
                        $gezeigt = \Taxmod\Core\Service\ShownPrefix::of($roheZahlen, $gespeichert, $wahl['offered'], $wahl['named']);
                    }

                    if ($gezeigt !== null) {
                        $praefix = $gezeigt['symbol'];
                        $zahlen  = array_map(static fn (string $zahl): string => DecimalText::shown($zahl, $dezimal), $gezeigt['numbers']);
                    }
                }

                // ⚠️ *Zwei Zahlen sind ein Bereich: gleich gross mit verschiedenem Vorzeichen «±20», sonst «-20 … 80»; eine Zahl steht allein.
                // Präfix und Einheit folgen als Zeichen: «±20 %», «33 µF», «250 mW» (D-797).*
                $betrag = match (true) {
                    count($zahlen) === 2 && $knotenId !== null && isset($verbinder[$knotenId])
                                           => $zahlen[0] . ' ' . trim($verbinder[$knotenId]) . ' ' . $zahlen[1],
                    count($zahlen) === 2 && ltrim($zahlen[0], '-') === ltrim($zahlen[1], '-') && str_starts_with($zahlen[0], '-') !== str_starts_with($zahlen[1], '-')
                                           => '±' . ltrim($zahlen[0], '-'),
                    count($zahlen) === 2   => $zahlen[0] . ' … ' . $zahlen[1],
                    default                => implode(' ', $zahlen),
                };

                // ⚠️ *Ein Betrag in fremder Währung mit eingefrorenem Kurs zeigt den Euro-Betrag dahinter: «22.29 $ (19.16 €)» (D-064, D-966).*
                $umgerechnet = $bezug !== null && $kurs !== null && count($zahlen) === 1 && $praefix === '' && $einheitId !== null && $einheitId !== $bezug->unitNodeId
                    ? ReferenceCurrency::converted($roheZahlen[0], $kurs)
                    : null;
                $bezugsZeichen = $bezug === null ? '' : (string) ($zeichen[$bezug->unitNodeId] ?? $knotenNamen[$bezug->unitNodeId] ?? '');

                if ($umgerechnet !== null && $bezugsZeichen !== '') {
                    $sonst = [...$sonst, '(' . DecimalText::shown($umgerechnet, $dezimal) . ' ' . $bezugsZeichen . ')'];
                }

                $teile = array_values(array_filter(
                    [$betrag === '' ? '' : trim($betrag . ($praefix === '' && $einheitId !== null && isset($ohneAbstand[$einheitId]) ? '' : ' ') . $praefix . $einheit), ...$sonst],
                    static fn (string $teil): bool => $teil !== ''
                ));

                // D-150: the converter of the part's node adds its code, «100 nF (104)» — from the base value, so «0.1 µF» says the same.
                $einWandler = $wandlerJeTeil[$satzId] ?? ($knotenId === null ? null : ($wandler[$knotenId] ?? null));
                $code       = $einWandler !== null && count($roheZahlen) === 1
                    ? (($basis = \Taxmod\Core\Service\Amounts::baseOf($werte[$satzId] ?? [], $umrechnungen)) === null ? null : $einWandler->codeFor($basis))
                    : null;

                if ($code !== null && $teile !== []) {
                    $teile[0] .= ' (' . $code . ')';
                }

                // ⚠️ *Ein leerer Teil hat kein Wort — nicht «#43780» (gemessen am 2026-10-23 an 41 Reichelt-Bauteilen, eine Stufe tief).
                // D-1280: auch ganz oben; im Satz-Block las er «#45705» als kaputten Verweis.*
                return implode(' ', $teile);
            }

            // D-1390: the first number of the part a field holds — the rows and the total of a grid.
            $zahlIn = static function (int $feldId) use ($werte, $satzId): ?string {
                foreach ($werte[$satzId] ?? [] as $zeile) {
                    if ($zeile->relationId !== $feldId || $zeile->value->referenceSpace !== ReferenceSpace::Record || $zeile->value->reference === null) {
                        continue;
                    }

                    foreach ($werte[$zeile->value->reference] ?? [] as $teil) {
                        if ($teil->value->int !== null) {
                            return (string) $teil->value->int;
                        }

                        if ($teil->value->decimal !== null) {
                            $roh = $teil->value->decimal;

                            return str_contains($roh, '.') ? rtrim(rtrim($roh, '0'), '.') : $roh;
                        }
                    }
                }

                return null;
            };

            [$reihenFeld, $gesamtFeld] = $knotenId !== null && isset($rasterJeKnoten[$knotenId]) && in_array($rasterJeKnoten[$knotenId][1], $feldIds, true)
                ? $rasterJeKnoten[$knotenId]
                : [null, null];

            $massFelder = $knotenId !== null && isset($massJeKnoten[$knotenId])
                ? array_values(array_intersect($massJeKnoten[$knotenId], $feldIds))
                : [];
            $massDa = false;

            foreach ($feldIds as $feldIndex => $feldId) {
                // N27: where the parts of each rule field begin, for its separator.
                $beginn[$feldIndex] = count($teile);

                if ($feldId === $reihenFeld) {
                    continue;
                }

                // D-1399: the measure fields speak once, where the first of them stands: numbers joined by « × » (D-1194), the unit once.
                if (in_array($feldId, $massFelder, true)) {
                    if ($massDa) {
                        continue;
                    }

                    $massDa = true;
                    $worte  = [];
                    $zahlen = [];
                    $reste  = [];

                    foreach ($massFelder as $massFeld) {
                        foreach ($werte[$satzId] ?? [] as $zeile) {
                            if ($zeile->relationId !== $massFeld || $zeile->value->referenceSpace !== ReferenceSpace::Record || $zeile->value->reference === null || $stufe >= 2) {
                                continue;
                            }

                            $innen = $wort($zeile->value->reference, [], $stufe + 1);

                            if ($innen !== '') {
                                $roh      = $zahlIn($massFeld);
                                $zahl     = $roh === null ? null : DecimalText::shown($roh, $dezimal);
                                $worte[]  = $innen;
                                $zahlen[] = (string) $zahl;
                                $reste[]  = $zahl !== null && str_starts_with($innen, $zahl) ? substr($innen, strlen($zahl)) : null;
                            }

                            break;
                        }
                    }

                    // *One unit for all only when every part has a number and the same rest; otherwise each part keeps its own word.*
                    $eineEinheit = $worte !== [] && ! in_array(null, $reste, true) && count(array_unique($reste)) === 1;

                    if ($worte !== []) {
                        $teile[] = $eineEinheit ? implode(' × ', $zahlen) . $reste[0] : implode(' × ', $worte);
                    }

                    continue;
                }

                if ($feldId === $gesamtFeld) {
                    $gesamt = $zahlIn($feldId);
                    $reihen = $zahlIn((int) $reihenFeld) ?? '1';
                    $wortDa = count($teile);

                    foreach ($werte[$satzId] ?? [] as $zeile) {
                        if ($zeile->relationId === $feldId && $zeile->value->referenceSpace === ReferenceSpace::Record && $zeile->value->reference !== null && $stufe < 2) {
                            $innen = $wort($zeile->value->reference, [], $stufe + 1);

                            // *Only a whole split replaces the number; an uneven one keeps the total as it stands — nothing is invented.*
                            if ($gesamt !== null && ctype_digit($gesamt) && ctype_digit($reihen) && (int) $reihen > 0 && (int) $gesamt % (int) $reihen === 0
                                && str_starts_with($innen, $gesamt)) {
                                $innen = $reihen . '×' . intdiv((int) $gesamt, (int) $reihen) . substr($innen, strlen($gesamt));
                            }

                            if ($innen !== '') {
                                $teile[] = $innen;
                            }

                            break;
                        }
                    }

                    if (count($teile) > $wortDa) {
                        continue;
                    }
                }

                if ($feldId === self::KNOTENNAME) {
                    $teile[] = $knotenId === null ? '' : ($artNamen[$knotenId] ?? '');

                    continue;
                }

                // D-1365: the records a field holds all speak, joined by « / » and each word once (a cable «USB-A / Micro-USB»);
                // a plain value or a node still gives the first only.
                $satzWorte = [];

                foreach ($werte[$satzId] ?? [] as $zeile) {
                    if ($zeile->relationId !== $feldId || $zeile->value->isNothing()) {
                        continue;
                    }

                    if ($zeile->value->referenceSpace === ReferenceSpace::Node) {
                        $teile[] = $knotenNamen[$zeile->value->reference] ?? '#' . $zeile->value->reference;
                    } elseif ($zeile->value->referenceSpace === ReferenceSpace::Record) {
                        // *Zwei Stufen, dann Schluss (D-935) — ganz unten zählen nur die eigenen Worte des Satzes.*
                        if ($stufe < 2 && $zeile->value->reference !== null) {
                            $innen = $wort($zeile->value->reference, $kantenWahl[$feldId] ?? [], $stufe + 1);

                            // *Ein Teil ohne Wort zählt nicht.*
                            if ($innen !== '') {
                                $satzWorte[$innen] = true;
                            }
                        }

                        continue;
                    } elseif (! $zeile->value->isAReference()) {
                        $teile[] = $zeile->value->rawValue();
                    }

                    break;
                }

                if ($satzWorte !== []) {
                    $teile[] = implode(self::LIST_JOINER, array_keys($satzWorte));
                }
            }

            // ⚠️ **Gibt die Feldwahl eines inneren Satzes kein Wort, gilt der Rückfall ohne Wahl** — *gemessen am 2026-10-18 im Vergleich
            // der PC-Konfigurationen: die Zeile «CPU» fehlte bei jedem Satz. Der Verweis auf «Am386DX-40» wird eine Stufe tief benannt, und
            // dort fallen Satzverweise weg; bestand die Wahl an «CPUs» nur aus solchen, blieb «#29802», und der Vergleich macht daraus eine
            // leere Zelle. Also das erste Textfeld mit Wert, wie ohne Wahl. Ganz oben und wo die Wahl ein Wort gibt, bleibt alles, wie es war.*
            if ($teile === [] && $ausWahl && $stufe > 0) {
                return $eigenesWort($satzId, [], $stufe, true);
            }

            return $teile === [] ? '#' . $satzId
                : SummaryRenderer::joinParts($teile, $beginn, $ausWahl && $knotenId !== null ? ($trennerJeKnoten[$knotenId] ?? []) : []);
        };

        // ⚠️ **Eine Revision heisst mit ihrem Halter** ([D-903](../../../docs/NewConcept/90-decision-log.md)) — *sein «ok» auf den Vorschlag
        // «FIC 386-SC-HG · A». Gemessen am 2026-09-22: das Board im Escom-PC hiess nur «A». Das Wort des Halters ohne dessen eigenen
        // Halter, damit die Kette nicht wächst. Was vorn schon im Halter steht, fällt weg — die Revision erbt den Hersteller und hiess
        // sonst «Fujitsu · D3400-A · Fujitsu · A11 GS 5».*
        $wort = static function (int $satzId, array $feldIds, int $stufe = 0) use (&$eigenesWort, $halter, $saetze, $vorsatzJeKnoten): string {
            if (! isset($halter[$satzId])) {
                return $eigenesWort($satzId, $feldIds, $stufe);
            }

            $vorn  = explode(SummaryRenderer::SEPARATOR, $eigenesWort($halter[$satzId], [], $stufe));
            $roh   = $eigenesWort($satzId, $feldIds, $stufe);

            // Stefan 29.12.2026 (Koordinator-Wahl): a revision without a word of its own (no version yet) is named by its holder
            // alone — «A500 HDD · Platine», not «A500 HDD · Rev #147890». The id says nothing; no version is made up.
            if ($roh === '#' . $satzId) {
                return implode(SummaryRenderer::SEPARATOR, $vorn);
            }

            $eigen = explode(SummaryRenderer::SEPARATOR, $roh);

            while (count($eigen) > 1 && in_array($eigen[0], $vorn, true)) {
                array_shift($eigen);
            }

            $eigen[0] = SummaryRenderer::withPrefix($eigen[0], $vorsatzJeKnoten[($saetze[$satzId] ?? null)?->nodeId ?? 0] ?? '');

            return implode(SummaryRenderer::SEPARATOR, [...$vorn, ...$eigen]);
        };

        // ⚠️ **Was die Suche im Dialog durchsucht** ([D-791](../../../docs/NewConcept/90-decision-log.md) Schritt 2, Zeile 150) — *jeder
        // Wert des Satzes und eine Stufe tiefer die seiner Teile; ein Knotenverweis mit den Namen seiner Vorfahren, damit «SMD» auch einen
        // Satz mit «0603» unter SMD findet. Aus den schon geladenen Werten; Knoten und Vorfahren in zwei Zügen (`CD-7`).*
        $suche = [];

        if ($purpose === Purpose::Edit) {
            $knotenVerweise = [];

            foreach ($werte as $zeilen) {
                foreach ($zeilen as $zeile) {
                    if ($zeile->value->referenceSpace === ReferenceSpace::Node && $zeile->value->reference !== null) {
                        $knotenVerweise[$zeile->value->reference] = true;
                    }
                }
            }

            $verwiesen    = $knotenVerweise === [] ? [] : $this->gemerkteKnoten(array_keys($knotenVerweise));
            $vorfahrenIds = [];

            foreach ($verwiesen as $knoten) {
                foreach ($knoten->ancestorIds() as $vorfahrId) {
                    $vorfahrenIds[(int) $vorfahrId] = true;
                }
            }

            $vorfahren  = $vorfahrenIds === [] ? [] : $this->gemerkteKnoten(array_keys($vorfahrenIds));
            // *Nicht `static`: sie fragt das Gerüst, welche Vorfahren nichts sagen — gemessen, `static` warf «Using $this» in record-pages.*
            $knotenWort = function (int $id) use ($verwiesen, $vorfahren): string {
                $knoten = $verwiesen[$id] ?? null;

                if ($knoten === null) {
                    return '';
                }

                $namen = [];

                foreach ($knoten->ancestorIds() as $vorfahrId) {
                    // *Die Knoten des Gerüsts (Root, Primitives, Constants …) sagen über einen Satz nichts — gemessen standen sie in
                    // jedem Suchtext und hätten «units» oder «model» überall treffen lassen.*
                    if (isset($vorfahren[(int) $vorfahrId]) && ! $this->framework->isProtected($vorfahren[(int) $vorfahrId])) {
                        $namen[] = $vorfahren[(int) $vorfahrId]->name;
                    }
                }

                return implode(' ', [...$namen, $knoten->name]);
            };
            $worteVon = static function (int $satzId, int $stufe) use (&$worteVon, $werte, $knotenWort): string {
                $teile = [];

                foreach ($werte[$satzId] ?? [] as $zeile) {
                    $wert = $zeile->value;

                    if ($wert->isNothing()) {
                        continue;
                    }

                    if ($wert->referenceSpace === ReferenceSpace::Node && $wert->reference !== null) {
                        $teile[] = $knotenWort($wert->reference);
                    } elseif ($wert->referenceSpace === ReferenceSpace::Record && $wert->reference !== null) {
                        if ($stufe === 0) {
                            $teile[] = $worteVon($wert->reference, 1);
                        }
                    } elseif ($wert->decimal !== null) {
                        // ⚠️ *Ohne Nullen hinten (D-792, Zeile 153): «1.7» und «330» statt «1.7000000000» — sonst träfe eine getippte «1» auch «100».*
                        $teile[] = str_contains($wert->decimal, '.') ? rtrim(rtrim($wert->decimal, '0'), '.') : $wert->decimal;
                    } elseif (! $wert->isAReference()) {
                        $roh = (string) $wert->rawValue();

                        // ⚠️ *Gesucht wird, was einen Satz benennt, nicht seine Prosa ([D-877](../../../docs/NewConcept/90-decision-log.md)):
                        // ein Text über SUCHTEXT_HOECHSTENS Zeichen bleibt draussen, ein Datum ohne seine Mitternacht. Gemessen am 2026-09-19:
                        // mit 25 Mainboards wuchs die Satzauswahl «Models» auf 208 KB, zwei Drittel davon Suchtext, meist Herkunftshinweise.*
                        if ($wert->date !== null) {
                            $teile[] = str_replace(' 00:00:00', '', $roh);
                        } elseif (mb_strlen($roh) <= self::SUCHTEXT_HOECHSTENS) {
                            $teile[] = $roh;
                        }
                    }
                }

                return implode(' ', $teile);
            };

            foreach ($satzIds as $satzId) {
                $suche[$satzId] = mb_strtolower($worteVon($satzId, 0));
            }
        }

        $this->gemerkteWorte[$schluessel] = [$wort, $eigenesWort, $suche, $felder, $werte];

        return $this->summaryAnswer($leer, $betroffen, $values, $ownerValues, $mehrfach, $feldwahl, $purpose, $ziele, $angebote, $saetzeJeKnoten, $unterZiel, $wort, $eigenesWort, $suche, $felder, $werte, $schluessel);
    }

    /**
     * The quantity converter chosen at each of these nodes, and the conversions (factor, offset) of the prefixes and units the parts name
     * (D-150) — one preload for all of them (`CD-7`). Nothing where no node chose one.
     *
     * @param list<int>        $knotenIds the nodes of the records being named
     * @param array<int, Node> $inner     the prefixes and units the parts point at
     * @return array{0: array<int, \Taxmod\Core\Converter\QuantityConverter>, 1: array<int, array{factor: string, offset: string}>}
     */
    private function quantityCodesFor(array $knotenIds, array $inner): array
    {
        if ($this->converters === null || $this->resolver === null || $knotenIds === [] || $this->converters->forQuantities() === []) {
            return [[], []];
        }

        $knoten = $this->gemerkteKnoten($knotenIds);
        $this->resolver->preload(array_values($knoten));
        $wandler = [];

        foreach ($knoten as $einer) {
            $name = $einer->klasse === \Taxmod\Core\Model\NodeClass\UnitValue::class ? ($this->resolver->forNode($einer)['converter'] ?? null)?->value->text : null;
            $gewaehlt = $name === null || $name === '' ? null : $this->converters->quantityNamed($name);

            if ($gewaehlt !== null) {
                $wandler[$einer->id] = $gewaehlt;
            }
        }

        if ($wandler === []) {
            return [[], []];
        }

        return [$wandler, $this->conversionsOfNodes(array_values($inner))];
    }

    /**
     * The conversions (factor, offset) of these prefixes and units, in one preload (`CD-7`); a node without one is absent.
     *
     * @param  list<Node> $nodes
     * @return array<int, array{factor: string, offset: string}>
     */
    private function conversionsOfNodes(array $nodes): array
    {
        if ($this->resolver === null || $nodes === []) {
            return [];
        }

        $this->resolver->preload($nodes);
        $umrechnungen = [];

        foreach ($nodes as $einer) {
            $einstellungen = $this->resolver->forNode($einer);
            $faktor        = isset($einstellungen['factor']) && $einstellungen['factor']->fromOwnerId !== 0 ? (string) $einstellungen['factor']->value->rawValue() : '';

            // ⚠️ *°C carries only its offset: a factor of 1 is the default and is not stored, so the offset alone makes a conversion.*
            if ($faktor === '' && isset($einstellungen['offset']) && $einstellungen['offset']->fromOwnerId !== 0) {
                $faktor = '1';
            }

            if ($faktor !== '') {
                $umrechnungen[$einer->id] = ['factor' => $faktor, 'offset' => isset($einstellungen['offset']) ? (string) $einstellungen['offset']->value->rawValue() : '0'];
            }
        }

        return $umrechnungen;
    }

    /**
     * The colour rings of the unit-value parts these fields hold, where the part's node chose a ring converter (D-1643): the value folded
     * into its base unit, the tolerance from the record's field the use site names (`toleranz_feld`), the colours from the table whose
     * field `farbcode_wert` names. Fixed number of reads per form, none per ring (`CD-7`).
     *
     * @param  list<Relation>          $relations
     * @param  array<int, TypedValue>  $values    relation id → the record's value
     * @return array<int, list<\Taxmod\Core\Converter\ColourBand>> part record id → its rings; a part without rings is absent
     */
    private function colourBandsOf(array $relations, array $values): array
    {
        if ($this->converters === null || $this->resolver === null || $this->records === null || $this->relations === null) {
            return [];
        }

        $teile = [];

        foreach ($relations as $relation) {
            $wert = $values[$relation->id] ?? null;

            if ($relation->kind === RelationKind::Composition && $wert?->referenceSpace === ReferenceSpace::Record && $wert->reference !== null
                && $this->gemerkterKnoten($relation->toNodeId)?->klasse === \Taxmod\Core\Model\NodeClass\UnitValue::class) {
                $teile[$relation->id] = (int) $wert->reference;
            }
        }

        if ($teile === []) {
            return [];
        }

        [$saetze] = $this->gemerkteSaetze(array_values($teile));
        $aus      = [];

        foreach ($teile as $relationId => $teil) {
            $knoten   = $this->gemerkterKnoten(($saetze[$teil] ?? null)?->nodeId ?? 0);
            $relation = null;

            foreach ($relations as $eine) {
                $relation = $eine->id === $relationId ? $eine : $relation;
            }

            $ziel     = $relation === null ? null : $this->gemerkterKnoten($relation->toNodeId);
            // ⚠️ *Am Ziel des Feldes zuerst: live liegen die Teile meist an einem anderen Knoten als dem, auf den das Feld zeigt.*
            $name     = $ziel === null ? null : ($this->resolver->forNode($ziel)['converter'] ?? null)?->value->text;
            $name     = $name === null || $name === '' ? ($knoten === null ? null : ($this->resolver->forNode($knoten)['converter'] ?? null)?->value->text) : $name;
            $wandler  = $name === null || $name === '' ? null : $this->converters->quantityNamed($name);
            $knoten ??= $ziel;

            if (! $wandler instanceof \Taxmod\Core\Converter\ResistorColourCodeConverter || $ziel === null || $relation === null || $knoten === null) {
                continue;
            }

            $wertFeld = $this->resolver->relationAt($knoten, \Taxmod\Core\Model\NodeClass\UnitValue::FARBCODE_WERT)
                ?? $this->resolver->relationAt($ziel, \Taxmod\Core\Model\NodeClass\UnitValue::FARBCODE_WERT);
            $tolFeld  = $this->resolver->relationAt($knoten, \Taxmod\Core\Model\NodeClass\UnitValue::FARBCODE_TOLERANZ)
                ?? $this->resolver->relationAt($ziel, \Taxmod\Core\Model\NodeClass\UnitValue::FARBCODE_TOLERANZ);
            $tabelle  = $wertFeld === null ? null : $this->colourTableOf($wertFeld, $tolFeld);

            if ($tabelle === null) {
                continue;
            }

            $toleranzFeld = $this->resolver->relationAt($ziel, \Taxmod\Core\Model\NodeClass\UnitValue::TOLERANZ_FELD, $relation);
            $toleranzTeil = $toleranzFeld === null ? null : ($values[$toleranzFeld] ?? null);
            $toleranz     = $toleranzTeil?->referenceSpace === ReferenceSpace::Record && $toleranzTeil->reference !== null
                ? $this->widestOf((int) $toleranzTeil->reference)
                : null;

            [, $werte] = $this->gemerkteSaetze([$teil]);
            $basis     = \Taxmod\Core\Service\Amounts::baseOf($werte[$teil] ?? [], $this->conversionsOfNodes($this->nodesNamedIn($werte[$teil] ?? [])));
            $ringe     = $basis === null ? null : $wandler->bandsFor($basis, $toleranz, $tabelle);

            if ($ringe !== null) {
                $aus[$teil] = $ringe;
            }
        }

        return $aus;
    }

    /** @var array<string, \Taxmod\Core\Converter\ColourTable|null> the colour table per pair of fields, read once per request */
    private array $farbtabellen = [];

    /**
     * The colour table the ring-value field belongs to (D-1643): every record of the node owning that field, with its colour (the field of
     * type colour), its word, its ring value and its tolerance. `null` where the table holds no colour at all.
     */
    private function colourTableOf(int $wertFeld, ?int $tolFeld): ?\Taxmod\Core\Converter\ColourTable
    {
        $schluessel = $wertFeld . '|' . ($tolFeld ?? 0);

        if (array_key_exists($schluessel, $this->farbtabellen)) {
            return $this->farbtabellen[$schluessel];
        }

        $feld = $this->relations?->byId($wertFeld);

        if ($feld === null || $this->records === null) {
            return $this->farbtabellen[$schluessel] = null;
        }

        $ids = [];

        foreach ($this->records->ofNodes([$feld->fromNodeId]) as $saetze) {
            foreach ($saetze as $satz) {
                if ($satz->recordType !== RecordType::Settings) {
                    $ids[] = $satz->id;
                }
            }
        }

        $farben = $this->farbwerteDerSaetze($ids);
        $worte  = $farben === [] ? [] : ($this->summaryTextsOf([['relation' => $feld, 'records' => array_keys($farben), 'ownWords' => true]], false)[$feld->id] ?? []);
        [, $werte] = $this->gemerkteSaetze(array_keys($farben));
        $jeWert = [];
        $jeToleranz = [];

        foreach ($farben as $id => $hex) {
            $ring = new \Taxmod\Core\Converter\ColourBand($hex, (string) ($worte[$id] ?? ''));

            foreach ($werte[$id] ?? [] as $zeile) {
                if ($zeile->relationId === $wertFeld && ($zeile->value->int !== null || $zeile->value->decimal !== null)) {
                    $jeWert[(int) ($zeile->value->int ?? $zeile->value->decimal)] = $ring;
                } elseif ($tolFeld !== null && $zeile->relationId === $tolFeld && $zeile->value->referenceSpace === ReferenceSpace::Record && $zeile->value->reference !== null) {
                    $weite = $this->widestOf((int) $zeile->value->reference);

                    if ($weite !== null) {
                        $jeToleranz[$weite] = $ring;
                    }
                }
            }
        }

        return $this->farbtabellen[$schluessel] = $jeWert === [] ? null : new \Taxmod\Core\Converter\ColourTable($jeWert, $jeToleranz);
    }

    /** The widest number of a range part in its base unit, without sign: ±5 % → `0.05`; null without a number. */
    private function widestOf(int $teil): ?string
    {
        [, $werte] = $this->gemerkteSaetze([$teil]);
        $zeilen       = $werte[$teil] ?? [];
        $umrechnungen = $this->conversionsOfNodes($this->nodesNamedIn($zeilen));
        $weiteste     = null;

        foreach ($zeilen as $zeile) {
            if ($zeile->value->decimal === null && $zeile->value->int === null) {
                continue;
            }

            $zahl = ltrim(\Taxmod\Core\Service\Amounts::folded((string) ($zeile->value->decimal ?? $zeile->value->int), \Taxmod\Core\Service\Amounts::conversionsOf($zeilen, $umrechnungen)), '-');

            if ($weiteste === null || str_starts_with(\Taxmod\Core\Service\KeyValues::add($weiteste, '-' . $zahl), '-')) {
                $weiteste = $zahl;
            }
        }

        return $weiteste === null ? null : \Taxmod\Core\Service\KeyValues::normal($weiteste);
    }

    /**
     * D-1772: per unit shown here, what its words may become — the prefixes it offers (the named list, or every prefix where it names
     * none; nothing when it takes none) and, for a unit without offset, the reference unit of its quantity with that unit's prefixes.
     * Read in one go for all units of a page (`CD-7`).
     *
     * @param  list<Node> $einheiten
     * @return array<int, array{all: array<int, array{id: int, factor: string, symbol: string}>, offered: list<array{id: int, factor: string, symbol: string}>, named: bool, reference: ?array{factor: string, symbol: string, offered: list<array{id: int, factor: string, symbol: string}>, named: bool}}>
     */
    private function prefixChoicesOf(array $einheiten, ?Node $praefixAnker): array
    {
        if ($this->resolver === null || $praefixAnker === null || $einheiten === []) {
            return [];
        }

        $praefixe = $this->nodes->childrenOf($praefixAnker);
        $faktoren = $this->conversionsOfNodes($praefixe);
        $zeichen  = $this->labels?->forNodes($praefixe, SeededRole::Symbol, '') ?? [];
        $alle     = [];

        foreach ($praefixe as $praefix) {
            if (isset($faktoren[$praefix->id])) {
                $alle[$praefix->id] = ['id' => $praefix->id, 'factor' => $faktoren[$praefix->id]['factor'], 'symbol' => (string) ($zeichen[$praefix->id] ?? $praefix->name)];
            }
        }

        $groessen = [];

        foreach ($einheiten as $einheit) {
            $groessen[$einheit->parentNodeId] = true;
        }

        $bezugJeGroesse = [];

        foreach ($this->gemerkteKnoten(array_keys($groessen)) as $groesse) {
            if ($groesse->klasse === \Taxmod\Core\Model\NodeClass\Quantity::class) {
                $bezug = $this->resolver->referenceAt($groesse, \Taxmod\Core\Model\NodeClass\Quantity::BEZUGSEINHEIT);
                $bezugJeGroesse[$groesse->id] = $bezug === null ? 0 : (int) $bezug;
            }
        }

        $bezugsKnoten = $this->gemerkteKnoten(array_values(array_filter($bezugJeGroesse)));
        $jeId = [];

        foreach ([...$einheiten, ...array_values($bezugsKnoten)] as $knoten) {
            $jeId[$knoten->id] = $knoten;
        }

        $alleEinheiten = array_values($jeId);
        $this->resolver->preload($alleEinheiten);
        $umrechnungen = $this->conversionsOfNodes($alleEinheiten);
        $einheitZeichen = $this->labels?->forNodes($alleEinheiten, SeededRole::Symbol, '') ?? [];

        $angebot = function (Node $einheit) use ($alle): array {
            if (($this->resolver?->forNode($einheit)['mit_praefix'] ?? null)?->value->asBool() !== true) {
                return [[], false];
            }

            $genannt = [];

            foreach ($this->resolver?->listOf($einheit, \Taxmod\Core\Model\NodeClass\Unit::ERLAUBTE_PRAEFIXE) ?? [] as $glied) {
                if ($glied->aktiv && $glied->reference !== null && isset($alle[(int) $glied->reference])) {
                    $genannt[] = $alle[(int) $glied->reference];
                }
            }

            return [$genannt === [] ? array_values($alle) : $genannt, $genannt !== []];
        };

        $aus = [];

        foreach ($einheiten as $einheit) {
            [$eigene, $genannt] = $angebot($einheit);
            $bezugId  = $bezugJeGroesse[$einheit->parentNodeId] ?? 0;
            $bezug    = $bezugId === 0 || $bezugId === $einheit->id ? null : ($bezugsKnoten[$bezugId] ?? null);
            $umrechnung = $umrechnungen[$einheit->id] ?? null;
            $wechsel  = null;

            // ⚠️ *Only a unit that is a plain multiple of its reference unit — «°C» has an offset and stays «°C».*
            if ($bezug !== null && $umrechnung !== null && KeyValues::normal($umrechnung['offset']) === '0') {
                [$bezugsPraefixe, $bezugGenannt] = $angebot($bezug);

                if ($bezugsPraefixe !== []) {
                    $wechsel = ['factor' => $umrechnung['factor'], 'symbol' => (string) ($einheitZeichen[$bezug->id] ?? $bezug->name), 'offered' => $bezugsPraefixe, 'named' => $bezugGenannt];
                }
            }

            if ($eigene !== [] || $wechsel !== null) {
                $aus[$einheit->id] = ['all' => $alle, 'offered' => $eigene, 'named' => $genannt, 'reference' => $wechsel];
            }
        }

        return $aus;
    }

    /**
     * The unit-value parts these values point at, through a composition to a unit-value element.
     *
     * @param  list<Relation>         $relations
     * @param  array<int, TypedValue> $values
     * @return array<int, int> relation id → part record id
     */
    private function unitValuePartsIn(array $relations, array $values): array
    {
        $aus = [];

        foreach ($relations as $relation) {
            $wert = $values[$relation->id] ?? null;

            if ($relation->kind === RelationKind::Composition && $wert?->referenceSpace === ReferenceSpace::Record && $wert->reference !== null
                && $this->gemerkterKnoten($relation->toNodeId)?->klasse === \Taxmod\Core\Model\NodeClass\UnitValue::class) {
                $aus[$relation->id] = (int) $wert->reference;
            }
        }

        return $aus;
    }

    /**
     * D-1771: each part's one number in the reference unit of its quantity (prefix first, then factor and offset) — what a table
     * sorts by. One read for all parts and one for their prefixes and units (`CD-7`); a part without one number is absent.
     *
     * @param  array<int, int>|list<int> $teile part record ids
     * @return array<int, string> part record id → reference value
     */
    private function referenceValuesOf(array $teile): array
    {
        $teile = array_values(array_unique(array_filter(array_map('intval', $teile))));

        if ($teile === []) {
            return [];
        }

        [, $werte] = $this->gemerkteSaetze($teile);
        $alle      = [];

        foreach ($teile as $teil) {
            $alle = [...$alle, ...($werte[$teil] ?? [])];
        }

        $umrechnungen = $this->conversionsOfNodes($this->nodesNamedIn($alle));
        $aus          = [];

        foreach ($teile as $teil) {
            $bezug = \Taxmod\Core\Service\Amounts::baseOf($werte[$teil] ?? [], $umrechnungen);

            if ($bezug !== null) {
                $aus[$teil] = $bezug;
            }
        }

        return $aus;
    }

    /**
     * The nodes these rows point at — the prefix and unit of a part.
     *
     * @param  list<\Taxmod\Core\Model\RelationRecord> $zeilen
     * @return list<Node>
     */
    private function nodesNamedIn(array $zeilen): array
    {
        $ids = [];

        foreach ($zeilen as $zeile) {
            if ($zeile->value->referenceSpace === ReferenceSpace::Node && $zeile->value->reference !== null) {
                $ids[] = (int) $zeile->value->reference;
            }
        }

        return array_values($this->gemerkteKnoten($ids));
    }

    /**
     * @var array<string, array{0: \Closure, 1: \Closure, 2: array<int, string>, 3: array<int, list<int>>, 4: array<int, list<object>>}>
     *      what {@see self::summariesOf()} worked out for one offer, kept while this page is drawn — emptied by {@see self::forgetRecords()}
     */
    private array $gemerkteWorte = [];

    /** @var array<int, array<int, true>> je Feld die gewählten Sätze aller Zeilen einer Stückliste — geleert von {@see self::forgetRecords()} */
    private array $gewaehlteJeFeld = [];

    /** @var array<string, array<string, string>> the words {@see self::summaryAnswer()} said for the records of one offer */
    private array $gemerkteAngebotsWorte = [];

    /**
     * The part of {@see self::summariesOf()} that belongs to one row: the word of its chosen record, its presets, its offer and tree.
     *
     * @param array<string, array<int, mixed>> $leer
     * @param list<Relation>                   $betroffen
     * @return array<string, array<int, mixed>>
     */
    private function summaryAnswer(array $leer, array $betroffen, array $values, array $ownerValues, array $mehrfach, array $feldwahl, Purpose $purpose, array $ziele, array $angebote, array $saetzeJeKnoten, array $unterZiel, \Closure $wort, \Closure $eigenesWort, array $suche, array $felder, array $werte, string $schluessel): array
    {
        $aus = $leer;

        // D-1281: sind die gewählten Felder eines Satzes leer, heisst er wie ohne Wahl (erstes Textfeld mit Wert), nicht «#<id>» — sein
        // Wort «schauen wo evtl noch nummern drinne stehen und das beheben»; rund 650 Materialien hiessen so, obwohl die Bezeichnung stand.
        // Nur, wo die Wahl aus dem Modell kommt: wer die Felder selbst mitbringt (Vergleich, eine Zelle je Feld), bekommt weiter die leere Zelle.
        // *Das Wort eines Satzes hängt an Satz und Feldwahl, nicht an der Zeile — je Angebot einmal gebildet (D-1482 Nachtrag 3).*
        $gesagtes     = &$this->gemerkteAngebotsWorte[$schluessel];
        $gesagtes   ??= [];
        $wortOderName = static function (int $satzId, array $feldIds, bool $mitgebracht) use ($wort, $eigenesWort, &$gesagtes): string {
            $stelle = $satzId . '|' . implode(',', $feldIds) . '|' . ($mitgebracht ? '1' : '0');

            if (isset($gesagtes[$stelle])) {
                return $gesagtes[$stelle];
            }

            // ⚠️ *Wer Felder mitbringt, will ihre Werte, nicht den Satz: ohne den Halter von D-903. Gemessen im Live-Check 21 (Prüftor
            // 21.11.): JLCPCB las für die Stärke von 48255 «MCEBlaster (THT) Rev 0.1 · 1,6 mm».*
            $gesagt = $mitgebracht && $feldIds !== [] ? $eigenesWort($satzId, $feldIds) : $wort($satzId, $feldIds);

            if ($mitgebracht || $gesagt !== '#' . $satzId) {
                return $gesagtes[$stelle] = $gesagt;
            }

            return $gesagtes[$stelle] = $eigenesWort($satzId, [], 0, true);
        };

        foreach ($betroffen as $relation) {
            $feldIds = $felder[$relation->id] ?? [];
            $mitgebracht = array_key_exists($relation->id, $feldwahl);
            $wert    = $values[$relation->id] ?? null;

            if ($wert?->referenceSpace === ReferenceSpace::Record && $wert->reference !== null) {
                $aus['worte'][$relation->id] = $wortOderName($wert->reference, $feldIds, $mitgebracht);
            }

            foreach ($mehrfach[$relation->id] ?? [] as $weiterer) {
                $aus['mehrfach'][$relation->id][$weiterer] = $wortOderName($weiterer, $feldIds, $mitgebracht);
            }

            // ⚠️ **Die Vorbelegung** ([D-791](../../../docs/NewConcept/90-decision-log.md) Schritt 3): *«filter» lässt nur passende
            // Sätze im Angebot, «first» behält alle und reicht die passenden an den Baum. Ohne Einstellung oder ohne Wert: nichts.*
            // ⚠️ *Seit D-844/D-845 sagen die gewählten Vorbelegungen der Stelle, was bleibt und was nach vorn gehört — je Paar gefiltert
            // oder sortiert.*
            [$behalten, $vorn] = $purpose === Purpose::Edit
                ? $this->presetFor($relation, $ziele[$relation->toNodeId] ?? null, $angebote[$relation->id] ?? [], $werte, $values, $ownerValues, $mehrfach)
                : [null, null];
            $passend = $vorn === null ? null : array_fill_keys(array_keys($vorn), true);
            $reihe   = $angebote[$relation->id] ?? [];

            if ($vorn !== null) {
                usort($reihe, static fn (int $a, int $b): int => ($vorn[$b] ?? 0) <=> ($vorn[$a] ?? 0));
            }

            foreach ($reihe as $satzId) {
                if ($behalten !== null && ! isset($behalten[$satzId])) {
                    continue;
                }

                $aus['angebot'][$relation->id][$satzId] = $wortOderName($satzId, $feldIds, $mitgebracht);
            }

            // ⚠️ **Wer im Angebot kein eigenes Wort hat, trägt seinen Namen vorn** ([D-1078](../../../docs/NewConcept/90-decision-log.md)) — *sein
            // Befund: «quellen sind nicht wirklich auswählbar da wird nur die beitragsnummer gezeigt suchen geht auch nicht». Die Feldwahl der
            // Quellen ist «Kategorie»: 266 ohne Kategorie hiessen «#31204», die anderen alle «Datenblatt». Leer oder doppelt → «Name · Wort».*
            if ($purpose === Purpose::Edit && ($aus['angebot'][$relation->id] ?? []) !== []) {
                $haeufig = array_count_values($aus['angebot'][$relation->id]);

                foreach ($aus['angebot'][$relation->id] as $satzId => $angebotWort) {
                    $leerWort = $angebotWort === '' || $angebotWort === '#' . $satzId;

                    if (! $leerWort && $haeufig[$angebotWort] < 2) {
                        continue;
                    }

                    $name = $eigenesWort($satzId, [], 0, true);

                    if ($name === '' || $name === '#' . $satzId || $name === $angebotWort) {
                        continue;
                    }

                    $aus['angebot'][$relation->id][$satzId] = $leerWort ? $name : $name . SummaryRenderer::SEPARATOR . $angebotWort;
                }
            }

            // Stefan 2026-12-28: a module may add what tells the offered records apart (a shipping method: today's price, its format).
            // The ones already chosen of a field of several say it too, so the list reads like the choice.
            $gezeigt = ($aus['angebot'][$relation->id] ?? []) + ($aus['mehrfach'][$relation->id] ?? []);

            if ($purpose === Purpose::Edit && $this->offerWords !== null && $gezeigt !== []) {
                $mehr = ($this->offerWords)($relation->toNodeId, array_map('intval', array_keys($gezeigt)));

                foreach (is_array($mehr) ? $mehr : [] as $satzId => $zusatz) {
                    $zusatz = trim((string) $zusatz);

                    foreach ($zusatz === '' ? [] : ['angebot', 'mehrfach'] as $wo) {
                        if (isset($aus[$wo][$relation->id][$satzId])) {
                            $aus[$wo][$relation->id][$satzId] .= SummaryRenderer::SEPARATOR . $zusatz;
                        }
                    }
                }
            }

            // ⚠️ *Der gewählte Satz steht im Angebot, auch wenn er nicht unter dem Ziel liegt — sonst zeigt das Auswahlfeld eine Nummer.*
            if ($purpose === Purpose::Edit && $wert?->referenceSpace === ReferenceSpace::Record && $wert->reference !== null && ! isset($aus['angebot'][$relation->id][$wert->reference])) {
                $aus['angebot'][$relation->id][$wert->reference] = $wort($wert->reference, $feldIds);
            }

            // ⚠️ **Der Baum des Dialogs** ([D-791](../../../docs/NewConcept/90-decision-log.md), Zeile 149) — *sein Wort: «einen baum
            // ansicht … wo ich erst den knoten auswähle … dann … datensatz aus». Dieselben Sätze wie das Angebot, nur nach ihren Knoten
            // gelegt; aus dem schon geladenen Unterbaum, ohne weitere Abfrage.*
            if ($purpose === Purpose::Edit && isset($ziele[$relation->toNodeId])) {
                $ziel = $ziele[$relation->toNodeId];
                $aus['baum'][$relation->id] = $this->recordTreeOf($ziel, $saetzeJeKnoten, $aus['angebot'][$relation->id] ?? [], $suche, $passend, $this->parentsInOffer($ziel, $unterZiel[$ziel->id] ?? [$ziel->id], $aus['angebot'][$relation->id] ?? [], $werte));
            }
        }

        return $aus;
    }

    /** Ob eine Vorbelegung das Angebot dieser Kante formt (D-791 Schritt 3) — sie urteilt über die Werte der angebotenen Sätze. */
    /**
     * {@see self::shapesOffer()} once per field and request: a parts list asks it for every row (CD-7).
     */
    private function formsOffer(Relation $relation): bool
    {
        return $this->formtAngebot[$relation->id] ??= $this->shapesOffer($relation);
    }

    public function shapesOffer(Relation $relation): bool
    {
        $ziel = $this->gemerkterKnoten($relation->toNodeId);

        if ($ziel === null || $this->resolver === null || $this->addons === null) {
            return false;
        }

        foreach ($this->resolver->addonsAt($ziel, $relation) as $gewaehlt) {
            if ($this->addons->byClass($gewaehlt->klasse) instanceof \Taxmod\Core\Addon\ShapesOffer) {
                return true;
            }
        }

        return false;
    }

    /**
     * Das Urteil der Vorbelegung über die Treffer einer Suche ([D-1587](../../../docs/NewConcept/90-decision-log.md)) — sein Ja am
     * 2026-11-26 zum Vorschlag: «Die Vorbelegung („passende zuerst“) wirkt in großen Listen nur noch auf die Treffer der Suche».
     *
     * ⚠️ *Dieselbe Regel wie beim geladenen Angebot ({@see self::presetFor()}), nur über die gefundenen Sätze: die gespeicherten Werte
     * der Zeile, dahinter die des haltenden Satzes. Eine neue Zeile hat noch keine — dann zählen die des Halters allein (D-826).
     * Je zwei Lesezüge, gleich wie viele Treffer (`CD-7`).*
     *
     * @param list<int> $treffer
     * @return array{0: array<int, mixed>|null, 1: array<int, int>|null} was bleibt (null: alles) und was nach vorn gehört (null: nichts)
     */
    public function presetVerdictFor(Relation $relation, array $treffer, int $zeile, int $halter): array
    {
        if ($treffer === [] || ! $this->shapesOffer($relation)) {
            return [null, null];
        }

        [, $werte]       = $this->gemerkteSaetze($treffer);
        [, $eigeneWerte] = $this->gemerkteSaetze(array_values(array_filter([$zeile, $halter])));
        $stand           = [$zeile => [], $halter => []];
        $mehrfach        = [];

        foreach ([$zeile, $halter] as $satz) {
            foreach ($satz === 0 ? [] : ($eigeneWerte[$satz] ?? []) as $wert) {
                $stand[$satz][$wert->relationId] ??= $wert->value;

                if ($satz === $zeile && $wert->value->referenceSpace === ReferenceSpace::Record && $wert->value->reference !== null) {
                    $mehrfach[$wert->relationId][] = $wert->value->reference;
                }
            }
        }

        return $this->presetFor($relation, $this->gemerkterKnoten($relation->toNodeId), $treffer, $werte, $stand[$zeile], $stand[$halter], $mehrfach);
    }

    /**
     * Die Vorbelegung an einem Verweisfeld ([D-791](../../../docs/NewConcept/90-decision-log.md) Schritt 3, als Vergleichspaare seit
     * [D-844](../../../docs/NewConcept/90-decision-log.md)/[D-845](../../../docs/NewConcept/90-decision-log.md)): welche der angebotenen Sätze
     * bleiben und welche nach vorn gehören.
     *
     * ⚠️ *Jedes Paar vergleicht eine Stufe: ein Feld des Satzes, in dem das Feld steht, oder des Satzes, der ihn hält, mit einem Feld des
     * angebotenen. Der Weg über mehrere Stufen ist mit D-844 entfallen. Ohne Wert gibt es kein Urteil — dann steht alles da wie ohne sie.*
     *
     * @param  list<int>                                                  $angebot
     * @param  array<int, list<\Taxmod\Core\Model\RelationRecord>>        $werte       Die Werte der angebotenen Sätze.
     * @param  array<int, TypedValue>                                     $values      Die Werte des Satzes, in dem das Feld steht.
     * @param  array<int, TypedValue>                                     $ownerValues Die Werte des Satzes, der ihn hält.
     * @param  array<int, list<int>>                                      $mehrfach    Die Sätze der mehrfachen Verweise des Satzes (D-1520).
     * @return array{0: array<int, true>|null, 1: array<int, int>|null} Was bleibt (`null`: alles) und je Satz, wie viele Paare ihn nach vorn stellen.
     */
    private function presetFor(Relation $relation, ?Node $ziel, array $angebot, array $werte, array $values, array $ownerValues, array $mehrfach = []): array
    {
        if ($ziel === null || $this->resolver === null || $this->addons === null) {
            return [null, null];
        }

        $angebotWerte = null;
        $urteile      = [];

        foreach ($this->resolver->addonsAt($ziel, $relation) as $gewaehlt) {
            $addon = $this->addons->byClass($gewaehlt->klasse);

            if (! $addon instanceof \Taxmod\Core\Addon\ShapesOffer) {
                continue;
            }

            if ($angebotWerte === null) {
                $angebotWerte = [];

                foreach ($angebot as $satzId) {
                    foreach ($werte[$satzId] ?? [] as $zeile) {
                        $angebotWerte[$satzId][$zeile->relationId][] = $zeile->value;
                    }
                }
            }

            $urteile[] = $addon->judge(
                $angebot,
                $angebotWerte,
                $values + $ownerValues,
                $gewaehlt->settings,
                fn (TypedValue $wert, TypedValue $gesucht): bool => $this->presetValueMatches($wert, $gesucht),
                // *Das Bedingte am gesuchten Wert: «SMD filter, THT filter, fast SMD sort» (D-845).*
                function (TypedValue $gesucht) use ($addon): ?string {
                    if ($gesucht->referenceSpace !== ReferenceSpace::Node || $gesucht->reference === null) {
                        return null;
                    }

                    $knoten = $this->gemerkterKnoten($gesucht->reference);

                    return $knoten === null ? null : $this->resolver?->requirementValue($knoten, $addon::class, \Taxmod\Core\Addon\PresetAddon::BEHAVIOUR);
                },
                $mehrfach
            );
        }

        $behalten = null;
        $vorn     = null;

        // *Die Urteile zusammen: behalten wird, was jedes filternde Paar behält; nach vorn kommt, was die meisten Paare treffen.*
        foreach ($urteile as $urteil) {
            if ($urteil->keep !== null) {
                $behalten = $behalten === null ? $urteil->keep : array_intersect_key($behalten, $urteil->keep);
            }

            if ($urteil->first !== null) {
                $vorn ??= [];

                foreach (array_keys($urteil->first) as $satzId) {
                    $vorn[$satzId] = ($vorn[$satzId] ?? 0) + 1;
                }
            }
        }

        return [$behalten, $vorn];
    }

    /**
     * Passt ein Wert eines angebotenen Satzes zum vorbelegten Wert? Wie die Filterzeile: ein Knotenverweis trifft auch alles darunter,
     * Text enthält, eine Zahl ist gleich (D-768, D-791).
     */
    private function presetValueMatches(TypedValue $wert, TypedValue $gesucht): bool
    {
        if ($gesucht->referenceSpace === ReferenceSpace::Node && $gesucht->reference !== null) {
            if ($wert->referenceSpace !== ReferenceSpace::Node || $wert->reference === null) {
                return false;
            }

            return $wert->reference === $gesucht->reference
                || in_array($gesucht->reference, array_map('intval', $this->gemerkterKnoten($wert->reference)?->ancestorIds() ?? []), true);
        }

        return match (true) {
            $gesucht->text !== null => $wert->text !== null && mb_stripos($wert->text, $gesucht->text) !== false,
            $gesucht->int !== null, $gesucht->decimal !== null => $wert->comparedTo($gesucht) === 0,
            default => $wert->rawValue() === $gesucht->rawValue(),
        };
    }

    /** @var array<int, ?int> Je Ziel die Kante, über die seine Sätze einander als Vater tragen (D-1521). */
    private array $vaterKante = [];

    /**
     * Welcher angebotene Satz welchen anderen angebotenen Satz als Vater trägt ([D-1521](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Der Vater ist keine Sonderregel für Lagerorte: es ist die **eine** einwertige Kante, die aus dem Ziel (oder einem Knoten darunter)
     * wieder auf das Ziel zeigt. Gibt es keine oder mehrere, bleibt es eine Liste. Aus den schon gelesenen Werten, ohne weitere Abfrage
     * je Satz (`CD-7`).*
     *
     * @param  list<int>                $unter  das Ziel und seine Knoten
     * @param  array<int, string>       $angebot
     * @param  array<int, list<\Taxmod\Core\Model\RelationRecord>> $werte
     * @return array<int, int> Satz ⇒ Vater
     */
    private function parentsInOffer(Node $ziel, array $unter, array $angebot, array $werte): array
    {
        if ($angebot === [] || $this->relations === null) {
            return [];
        }

        if (! array_key_exists($ziel->id, $this->vaterKante)) {
            $innen   = array_fill_keys($unter, true);
            $kandidat = array_values(array_filter(
                $this->relations->fieldRelationsTo([$ziel->id]),
                static fn (Relation $r): bool => isset($innen[$r->fromNodeId]) && ! $r->multiplicity->allowsMany()
            ));
            $this->vaterKante[$ziel->id] = count($kandidat) === 1 ? $kandidat[0]->id : null;
        }

        $kante = $this->vaterKante[$ziel->id];

        if ($kante === null) {
            return [];
        }

        $eltern = [];

        foreach (array_keys($angebot) as $satzId) {
            foreach ($werte[$satzId] ?? [] as $zeile) {
                $vater = $zeile->value->reference;

                if ($zeile->relationId === $kante && $zeile->value->referenceSpace === ReferenceSpace::Record && $vater !== null && $vater !== $satzId && isset($angebot[$vater])) {
                    $eltern[$satzId] = $vater;
                    break;
                }
            }
        }

        return $eltern;
    }

    /**
     * Die Sätze unter einem Ziel als Baum seiner Knoten — je Knoten Tiefe, Name und seine eigenen Sätze; ein Ast ohne Satz fällt
     * weg, damit der Dialog nicht durch leere Ordner führt (D-791).
     *
     * @param  array<int, list<\Taxmod\Core\Model\NodeRecord>> $saetzeJeKnoten
     * @param  array<int, string>                              $worte Die Zusammenfassung je Satz-Id.
     * @param  array<int, string>                              $suche Was die Suche im Dialog je Satz-Id durchsucht (Schritt 2).
     * @return list<array{depth: int, name: string, records: array<int, string>, search: array<int, string>}>
     */
    private function recordTreeOf(Node $ziel, array $saetzeJeKnoten, array $worte, array $suche = [], ?array $passend = null, array $eltern = []): array
    {
        $kinder = [];

        foreach ($this->gemerkterUnterbaum($ziel) as $knoten) {
            if ($knoten->id !== $ziel->id && $knoten->parentNodeId !== null && ! $knoten->hide) {
                $kinder[$knoten->parentNodeId][] = $knoten;
            }
        }

        foreach ($kinder as $vater => $reihe) {
            usort($reihe, static fn (Node $a, Node $b): int => [$a->sortOrder, $a->name] <=> [$b->sortOrder, $b->name]);
            $kinder[$vater] = $reihe;
        }

        $zeilen = [];
        $lauf   = function (Node $knoten, int $tiefe) use (&$lauf, &$zeilen, $kinder, $saetzeJeKnoten, $worte, $suche, $passend, $eltern): bool {
            $eigene  = [];
            $gesucht = [];

            foreach ($saetzeJeKnoten[$knoten->id] ?? [] as $satz) {
                if (isset($worte[$satz->id])) {
                    $eigene[$satz->id]  = $worte[$satz->id];
                    // *Die Zusammenfassung und der Knotenname gehören mit hinein — «Condensator» soll den Kondensator finden.*
                    // ⚠️ *Jedes Wort einmal (D-869): gesucht wird, ob jedes getippte Wort vorkommt — ein zweites «intel» findet nichts mehr, kostete
                    // aber in der Satzauswahl über alle Models ein Viertel der Vorlage.*
                    $gesucht[$satz->id] = implode(' ', array_unique(preg_split('/\s+/u', trim(
                        mb_strtolower($worte[$satz->id] . ' ' . $knoten->name) . ' ' . ($suche[$satz->id] ?? '')
                    )) ?: []));
                }
            }

            $stelle   = count($zeilen);
            // ⚠️ *Passende zuerst (D-791 Schritt 3) — innerhalb des Astes, damit der Baum der Baum bleibt.*
            $treffer = $passend === null ? [] : array_intersect_key($passend, $eigene);

            if ($treffer !== []) {
                $eigene = array_replace(array_intersect_key($eigene, $treffer), $eigene);
            }

            // ⚠️ **Sätze, die einander als Vater tragen, stehen als Baum** ([D-1521](../../../docs/NewConcept/90-decision-log.md)) — *sein Wort
            // 2026-11-20: «wenn die Struktur nur 1 tief ist … dann ist es eine Liste. Und wenn es tiefer ist, ist es ein Baum».* Am Knoten
            // stehen nur die Sätze ohne Vater im Angebot; die Kinder eines Satzes folgen als eigener Ast unter seinem Wort.
            $kinderSaetze = [];

            foreach (array_keys($eigene) as $satzId) {
                if (isset($eltern[$satzId])) {
                    $kinderSaetze[$eltern[$satzId]][] = $satzId;
                }
            }

            $oben = array_diff_key($eigene, $eltern);

            $zeilen[] = [
                'depth'   => $tiefe,
                'name'    => $knoten->name,
                'records' => $kinderSaetze === [] ? $eigene : $oben,
                'search'  => $gesucht,
                'match'   => $treffer,
                // *Wo ein neuer Satz entstehen kann — die Seite des Knotens, vom Rand (Zeile 154).*
                'add'     => $this->newRecordUrl === null ? '' : ($this->newRecordUrl)($knoten->id),
                'addWord' => $this->newRecordWord,
                // *Wo der neue Satz gleich im Dialog benannt wird (D-1171): der Knoten und die zwei Worte.*
                'node'       => $knoten->id,
                'newWord'    => $this->newRecordUrl === null ? '' : $this->newNameWord,
                'createWord' => $this->createWord,
            ];
            $etwas    = $eigene !== [];

            if ($kinderSaetze !== []) {
                $satzAst = function (int $vater, int $tief, array $gesehen) use (&$satzAst, &$zeilen, $kinderSaetze, $eigene, $gesucht, $treffer, $knoten): void {
                    $reihe = array_intersect_key($eigene, array_flip($kinderSaetze[$vater] ?? []));
                    $zeilen[] = [
                        'depth'   => $tief,
                        'name'    => (string) ($eigene[$vater] ?? '#' . $vater),
                        'records' => $reihe,
                        'search'  => array_intersect_key($gesucht, $reihe),
                        'match'   => array_intersect_key($treffer, $reihe),
                        'node'    => $knoten->id,
                    ];

                    foreach (array_keys($reihe) as $kind) {
                        if (isset($kinderSaetze[$kind]) && ! isset($gesehen[$kind])) {
                            $satzAst($kind, $tief + 1, $gesehen + [$kind => true]);
                        }
                    }
                };

                foreach (array_keys($oben) as $wurzel) {
                    if (isset($kinderSaetze[$wurzel])) {
                        $satzAst($wurzel, $tiefe + 1, [$wurzel => true]);
                    }
                }
            }

            foreach ($kinder[$knoten->id] ?? [] as $kind) {
                $etwas = $lauf($kind, $tiefe + 1) || $etwas;
            }

            // *Ein leerer Ast bleibt stehen, wo man dort anlegen kann — sonst fände man den Knoten nicht, in dem der neue Satz entstehen soll.*
            if (! $etwas && $this->newRecordUrl === null) {
                array_splice($zeilen, $stelle);
            }

            return $etwas;
        };

        $lauf($ziel, 0);

        return $zeilen;
    }

    /**
     * Welche Felder ihre Wahl aus einem anderen Feld desselben Satzes nehmen ([D-1520](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Der Rand prüft damit beim Speichern über **alle** geschickten Werte zugleich — das Quellfeld kann im selben Speichern
     * mitkommen, also gehört die Prüfung nicht an einen einzelnen Wert ({@see self::complaintsFor()}).*
     *
     * @param  list<Relation>  $relations
     * @return array<int, int> Kanten-Id ⇒ Kanten-Id des Quellfelds
     */
    public function choiceSourcesOf(array $relations): array
    {
        if ($this->addons === null || $this->resolver === null) {
            return [];
        }

        $aus = [];

        foreach ($relations as $relation) {
            $ziel = $this->gemerkterKnoten($relation->toNodeId);

            if ($ziel === null) {
                continue;
            }

            foreach ($this->resolver->addonsAt($ziel, $relation) as $gewaehlt) {
                $quelle = $this->addons->byClass($gewaehlt->klasse) instanceof \Taxmod\Core\Addon\ChoiceFromFieldAddon
                    ? \Taxmod\Core\Addon\ChoiceFromFieldAddon::sourceOf($gewaehlt->settings)
                    : null;

                if ($quelle !== null && $quelle !== $relation->id) {
                    $aus[$relation->id] = $quelle;
                }
            }
        }

        return $aus;
    }

    /**
     * Ob ein Feld mehrzeilig ist: sein Renderer ist ein Textbereich oder der Code-Editor (beide tragen `rows`) — dort bleiben beim
     * Speichern die Zeilenumbrüche stehen (D-1735).
     */
    public function isMultiline(Relation $relation): bool
    {
        $wahl = ($this->settingsForUseSites([$relation])[$relation->id] ?? [])['renderer'] ?? null;

        return $wahl instanceof ResolvedSetting
            && in_array($wahl->value->text ?? '', [\Taxmod\Core\Renderer\TextareaRenderer::NAME, \Taxmod\Core\Renderer\CodeRenderer::NAME], true);
    }

    /**
     * Ob ein Feld Markup hält: sein Renderer ist der Code-Editor mit der Sprache «html» (D-1734).
     */
    public function holdsMarkup(Relation $relation): bool
    {
        $einstellungen = $this->settingsForUseSites([$relation])[$relation->id] ?? [];
        $wahl          = $einstellungen['renderer'] ?? null;

        if (! $wahl instanceof ResolvedSetting || ($wahl->value->text ?? '') !== \Taxmod\Core\Renderer\CodeRenderer::NAME) {
            return false;
        }

        $werte = [];

        foreach ($einstellungen as $key => $resolved) {
            $werte[$key] = $resolved->value;
        }

        return \Taxmod\Core\Renderer\CodeLanguage::fromSettings($werte) === \Taxmod\Core\Renderer\CodeLanguage::Html;
    }

    /**
     * Was die Validatoren einer Stelle an einem Wert auszusetzen haben — leer heisst: der Wert darf gespeichert werden.
     *
     * ⚠️ **Zeile 8, gebaut nach [D-158](../../../docs/NewConcept/90-decision-log.md) und [D-760](../../../docs/NewConcept/90-decision-log.md):**
     * *die Validatoren kommen aus der Einstellung `validator` der Stelle (Vorgabe am Typ, am Knoten, an der Kante), die Grenzen aus
     * denselben Einstellungen; alle laufen, und jede Beschwerde wird gemeldet — «einen Menschen nicht dreimal speichern lassen,
     * um drei Dinge zu erfahren».* Die Worte macht der Rand aus dem Schlüssel der Beschwerde (`AR-2`).
     *
     * @return list<\Taxmod\Core\Addon\Complaint>
     */
    public function complaintsFor(Relation $relation, TypedValue $value): array
    {
        if ($this->addons === null || $this->resolver === null || $value->isNothing()) {
            return [];
        }

        $ziel = $this->gemerkterKnoten($relation->toNodeId);

        if ($ziel === null) {
            return [];
        }

        // ⚠️ *Seit D-845 jede gewählte Zusatzfunktion, die beim Speichern prüft — nicht mehr nur die erste gewählte.*
        $gewaehlt = array_values(array_filter(
            $this->resolver->addonsAt($ziel, $relation),
            fn (\Taxmod\Core\Addon\ChosenAddon $eine): bool => $this->addons?->byClass($eine->klasse) instanceof \Taxmod\Core\Addon\ChecksOnSave
        ));

        if ($gewaehlt === []) {
            return [];
        }

        $einstellungen = [];

        foreach ($this->settingsForUseSites([$relation])[$relation->id] ?? [] as $key => $resolved) {
            $einstellungen[$key] = $resolved->value;
        }

        // *Jede Beschwerde nennt ihre Stelle — Knoten und Kante —, damit sie später an ihrem Feld stehen kann (Plan Schritt 1, D-1424).*
        $stelle = \Taxmod\Core\Event\Address::ofEdge($relation->fromNodeId, $relation->id);

        return array_map(
            static fn (\Taxmod\Core\Addon\Complaint $eine): \Taxmod\Core\Addon\Complaint => $eine->at($stelle),
            $this->addons->complaintsAbout($value, $this->typeAt($relation), $gewaehlt, $einstellungen)
        );
    }

    /**
     * Nur die Renderer-Wahl, die an dieser Stelle selbst gesetzt ist (D-759).
     *
     * @param array<string,ResolvedSetting> $settings
     * @return array<string,ResolvedSetting>
     */
    private function chosenHereOnly(array $settings): array
    {
        $wahl = $settings['renderer'] ?? null;

        if ($wahl instanceof ResolvedSetting && ! $wahl->setHere) {
            unset($settings['renderer']);
        }

        return $settings;
    }

    private function chosenRendererName(array $settings): string
    {
        $wahl = $settings['renderer'] ?? null;

        if (! $wahl instanceof ResolvedSetting || ($wahl->fromOwnerId === 0 && ! $wahl->setHere)) {
            return '';
        }

        return (string) ($wahl->value->text ?? '');
    }

    /**
     * Ein Wähler-Renderer (Dialog, Inline) zeichnet einen Baum der Kandidaten — die Kinder des Ziels. Den
     * reicht ihm kein Aufrufer, denn die Kandidaten stehen nicht in einer Angabe, sondern im Modell; hier wird
     * er gebaut. *Sein Befund am 2026-09-11 an `Prefixes` mit `chooser-inline`: «warum kein auswahlfeld
     * angezeigt wird» — der Renderer bekam keinen Baum und zeichnete ein leeres Stück.*
     */
    /** Ob unter den Kindern dieses Knotens noch Kinder stehen — dann ist die Wahl ein Baum und keine Liste. */
    private function hatEnkel(int $nodeId): bool
    {
        $kinder = $this->gemerkteSichtbareKinder([$nodeId])[$nodeId] ?? [];

        return $kinder !== [] && array_filter($this->gemerkteSichtbareKinder(array_map(static fn (Node $k): int => $k->id, $kinder))) !== [];
    }

    /**
     * @param array<string, ResolvedSetting> $settings Die aufgelösten Angaben der Stelle — darunter `dialog` und `display_size` des Wählers.
     */
    /** @param list<int> $wurzeln the roots the choice offers (D-1546); empty is the whole target */
    private function chooserMarkup(?Node $target, Renderer $renderer, array $settings, TypedValue $value, string $fieldName, string $formId, string $locale, Level $level, ?array $erlaubt = null, bool $required = false, array $wurzeln = [], bool $clearable = false, string $chooses = '', int $growsUnder = 0, int $growsField = 0, array $unitPrefixes = [], string $prefixFollows = '', bool $editable = true, bool $demanded = false): ?RenderResult
    {
        if ($target === null || ! ($renderer instanceof ChooserRenderer || ($renderer instanceof ChoiceRenderer && $erlaubt !== null))) {
            return null;
        }

        $gewaehlt = $value->reference !== null && $value->reference !== $target->id ? $value->reference : null;

        // ⚠️ **Nur die erlaubten, wo der Teil sie nennt** (D-783) — *erlaubte Einheiten am Feld, erlaubte Präfixe an der Einheit.*
        // *Eine leere Liste, die der Teil **nennt**, heisst «nichts zu wählen» — der Präfix einer Einheit ohne Präfix.*
        if ($erlaubt !== null) {
            return $erlaubt === [] ? RenderResult::nothing() : $this->allowedChoiceMarkup($target, $erlaubt, $gewaehlt, $fieldName, $formId, $locale, $level, $settings, $required, $unitPrefixes, $prefixFollows, $editable, $demanded);
        }

        // ⚠️ **Ein Verweis auf den Typ «Node reference» selbst ist unbeschränkt: der ganze Baum, als Dialog** ([D-740](../../../docs/NewConcept/90-decision-log.md)) —
        // *sein Befund an `Organisation`: «preview funktioniert nicht reference type type … type in preview ist leer».*
        if ($this->typeNodes->nodeId(SimpleType::NodeRef) === $target->id) {
            $wurzel = $this->framework->root();

            // ⚠️ **Wo die Seite den einen Auswahlbaum zeichnet, öffnet der Verweis ihn** ([D-815](../../../docs/NewConcept/90-decision-log.md)) —
            // *gemessen am 2026-09-15 trug `Mikrocontroller` den ganzen Baum hier noch zweimal (Vorschau und neuer Satz), 310 KB.*
            if ($this->sharedPicker) {
                $name = $gewaehlt === null ? null : $this->gemerkterKnoten($gewaehlt)?->name;

                return RenderResult::described(new \Taxmod\Core\Description\PickOpener(
                    $fieldName,
                    $formId,
                    $gewaehlt,
                    $gewaehlt,
                    [$wurzel->id],
                    [],
                    $name ?? '',
                    // ⚠️ *Ohne Wahl trägt der Öffner kein lesbares Wort — der Name des Gegenstands steht für den Vorleser dabei, wie im Wähler selbst.*
                    $name === null ? \Taxmod\Core\Description\CurrentChoice::nothing($target->name) : \Taxmod\Core\Description\CurrentChoice::named($name),
                    true
                ));
            }

            return $this->nodeChooser(
                $wurzel,
                $fieldName,
                null,
                $gewaehlt,
                [$this->framework->trash()->id],
                [$wurzel->id],
                $gewaehlt === null ? null : $this->gemerkterKnoten($gewaehlt)?->name,
                '',
                ChooserRenderer::NAME,
                $locale,
                $level,
                '',
                '',
                $formId,
                [...$settings, ...ChooserRenderer::asDialog()]
            );
        }

        // ⚠️ **Eine Ebene ist eine Liste, kein Baum** — *sein Wort am 2026-09-12 an `Prefixes`: «sollte eine normale
        // dropdown liste anzeigen ist nur eine ebene, sollte list label zur anzeige verwenden».* Haben die Kinder des
        // Ziels selbst keine Kinder, zeichnet der Wähler ein Auswahlfeld, beschriftet mit der Rolle `select` — *ausser
        // jemand hat den Dialog eingeschaltet ([D-727](../../../docs/NewConcept/90-decision-log.md)): dann bleibt der Baum.*
        if ($wurzeln === [] && ($settings[ChooserRenderer::DIALOG] ?? null)?->value->asBool() !== true) {
            $kinder = $this->gemerkteSichtbareKinder([$target->id])[$target->id] ?? [];
            $enkel  = $kinder === [] ? [] : array_filter($this->gemerkteSichtbareKinder(array_map(static fn (Node $k): int => $k->id, $kinder)));

            if ($kinder !== [] && $enkel === []) {
                $namen   = $this->labels?->forNodes($kinder, SeededRole::Select, $locale) ?? [];
                $options = [];

                foreach ($kinder as $kind) {
                    $options[$kind->id] = $namen[$kind->id] ?? $kind->name;
                }

                return $this->renderers->byName(ChoiceRenderer::NAME)->render($target, new RenderContext(
                    purpose: Purpose::Edit,
                    value: $gewaehlt === null ? TypedValue::nothing() : TypedValue::ofReference($gewaehlt),
                    // ⚠️ *Nur die Breite reist mit — die übrigen Angaben gehören dem Wähler, nicht dem Auswahlfeld.*
                    settings: isset($settings['display_size']) ? ['display_size' => $settings['display_size']] : [],
                    locale: $locale,
                    level: $level,
                    editable: true,
                    fieldName: $fieldName,
                    type: SimpleType::NodeRef,
                    // D-1755, e2e 12.12.: a list with a renderer at its node comes this way — the «+» comes with it.
                    surroundings: new Surroundings(options: $options, mayBeNothing: true, formId: $formId, growsUnder: $growsUnder, growsField: $growsField, required: $demanded),
                ));
            }
        }

        // ⚠️ **Die gewählte Einheit steht als ihr Zeichen da** ([D-780](../../../docs/NewConcept/90-decision-log.md)) —
        // *sein Wort: «sollte eigentlich das Ohmzeichen sein und bei Watt W».* Die Rolle sagt die Stelle oder das Ziel;
        // fehlt die Beschriftung in der Rolle, bleibt der Name.
        $gewaehlterName = $gewaehlt === null ? null : $this->gemerkterWahlName($gewaehlt, $settings, $target, $locale);

        $wahl = $this->nodeChooser(
            $target,
            $fieldName,
            $target,
            $gewaehlt,
            [],
            [$target->id],
            $gewaehlterName,
            '',
            $renderer->name(),
            $locale,
            $level,
            '',
            '',
            $formId,
            $settings,
            $wurzeln,
            $chooses
        );

        // ⚠️ *Live 21.11. 16:47, sein Befund an «Bauform»: «bauform kann nicht mehr gelöscht werden». Eine Knotenwahl im Dialog (D-1543) hatte
        // keinen Mülleimer, die Satzwahl daneben schon (D-851, D-1138). Gleiche Funktion, gleicher Baustein (D-1511 Regel 3): ein Feld, das leer
        // bleiben darf, bekommt dieselbe Hülle mit Mülleimer; er wählt den leeren Knopf, gespeichert wird mit der Seite.*
        $dialog = $wahl->piece;

        if (! $clearable || ! $dialog instanceof \Taxmod\Core\Description\DialogBox || $fieldName === '') {
            return $wahl;
        }

        return RenderResult::described(\Taxmod\Core\Description\RecordPicker::aroundNodeDialog(
            $dialog,
            $gewaehlt !== null,
            (string) ($this->dialogWords['clear'] ?? ''),
            $fieldName,
            $formId
        ), ...$wahl->usedRelations);
    }

    /**
     * Der an der Verwendungsstelle gewählte Behälter, wenn er für das Ziel taugt — sonst `null` (D-749).
     *
     * @param array<string, \Taxmod\Core\Model\ResolvedSetting> $useSiteSettings
     */
    private function containerChosenAt(array $useSiteSettings, Node $ziel, Purpose $purpose): ?Renderer
    {
        $name = $this->chosenRendererName($useSiteSettings);

        if ($name === '') {
            return null;
        }

        foreach ($this->renderers->eligibleFor($ziel, null, $purpose) as $one) {
            if ($one->name() === $name) {
                return $one;
            }
        }

        return null;
    }

    private function containerFor(Node $node, Purpose $purpose): Renderer
    {
        // ⚠️ **Ein Einstellungsknoten wird als Tabelle gezeichnet** ([D-546](../../../docs/NewConcept/90-decision-log.md)),
        // *dieselbe Regel wie für eine Einstellungskante, eine Ebene höher: er ist dasselbe Ding, nur
        // von aussen betrachtet. **Und er hat keine Renderer-Einstellung** — seit
        // [D-545](../../../docs/NewConcept/90-decision-log.md) erbt nichts im Settings-Ast von der
        // Wurzel, also gäbe es unten nichts zu lesen und `form` käme als stille Vorgabe heraus.*
        // ⚠️ **Die Auskunft kommt aus der Kante, nicht mehr aus einer Spalte am Knoten**
        // ([D-621](../../../docs/NewConcept/90-decision-log.md)): *«die Kante sagt, was etwas hier
        // ist.» Ein Knoten, den nur Vererbung erreicht — die neunzehn Renderer unter `Renderer` —,
        // bekommt seinen Charakter von der Kante über seinem nächsten Vorfahren.*

        // ⚠️ **Auch aus den Datensätzen, und ohne dies war die Wahl wirkungslos** ([D-529](../../../docs/NewConcept/90-decision-log.md)).
        // *Hier stand nur die Auflösung über die `settings`-Tabelle. Der Renderer liegt seit dem Umzug
        // im Datensatz — also hätte der Eigentümer `table` wählen können und weiter ein Formular
        // gesehen. **Fünfter Fall derselben Sache an einem Tag:** Daten umgezogen, ein Leser
        // stehengeblieben.*
        $chosen = $this->chosenRendererName($this->withModelValues([], $node));

        if ($chosen === null || $chosen === '') {
            return $this->renderers->byName(FormRenderer::NAME);
        }

        foreach ($this->renderers->eligibleFor($node, $this->typeOfNode($node), $purpose) as $one) {
            if ($one->name() === $chosen) {
                return $one;
            }
        }

        return $this->renderers->byName(FormRenderer::NAME);
    }

    /**
     * A tree's worth of nodes, each drawn by the cell — **three queries whatever the depth**.
     *
     * ⚠️ **The batching is the point, not an optimisation.** A cell draws the node's icon (D-251),
     * which is a setting on the chain — so asking per row would be a walk per row, and `CD-7`
     * forbids the loop. One query for every node's settings, then every cell drawn in memory.
     *
     * ⚠️ **No labels are fetched, because the tree shows the node's own name**
     * ([D-369](90-decision-log.md)). That closed [OQ-091](91-open-questions.md)'s second half and
     * saved a query with it.
     *
     * ⚠️ **Which cell is a parameter, and that is [D-367](90-decision-log.md)'s whole point:** the
     * modelling tree, the chooser and the trash walk one hierarchy and draw the node differently.
     *
     * @param  list<Node>                    $nodes
     * @param  array<int, list<Control>>     $actions What can be done to each node, **described**
     *                                               — the renderer builds the buttons.
     * @param  array<int, string>            $hrefs   Where each node is reached, per node id.
     * @param  array<int, Submission>        $submits Where its controls submit to, with the nonce.
     * @return array<int, RenderResult>      Keyed by node id.
     */
    public function cellsFor(
        array $nodes,
        array $actions = [],
        array $hrefs = [],
        array $submits = [],
        string $cell = TreeNodeRenderer::NAME,
        string $locale = '',
        Level $level = Level::Admin,
        bool $developerMode = false,
        array $hidden = [],
        /** @var array<int, string> Je Knoten der übersetzte Name seiner Klasse — leer heisst: nicht anschreiben. */
        array $classLabels = [],
    ): array {
        if ($nodes === []) {
            return [];
        }

        $settings = $this->vonDenKnoten($nodes);
        $renderer = $this->renderers->byName($cell);

        $cells = [];

        foreach ($nodes as $node) {
            $eigene = $settings[$node->id] ?? [];

            // ⚠️ **Das Icon der Klasse, wo der Knoten keines trägt** ([D-723](90-decision-log.md)):
            // *«jede klasse nennt im vertrag ein icon, der baum zeichnet es; ein label-icon am knoten
            // geht vor.» Der Vertrag ist Code und wird einmal gelesen — keine Abfrage je Zeile.*
            if (($eigene['icon'] ?? null)?->value->text === null || ($eigene['icon']?->value->text ?? '') === '') {
                $eigene['icon'] = new ResolvedSetting(
                    'icon',
                    TypedValue::ofText(\Taxmod\Core\Model\NodeClass\Contracts::of($node->klasse)->icon),
                    0,
                    false
                );
            }

            $cells[$node->id] = $renderer->render(
                $node,
                new RenderContext(
                    purpose: Purpose::Display,
                    value: TypedValue::nothing(),
                    settings: $eigene,
                    locale: $locale,
                    level: $level,
                    editable: false,
                    surroundings: new Surroundings(
                        actions: $actions[$node->id] ?? [],
                        href: $hrefs[$node->id] ?? null,
                        submits: $submits[$node->id] ?? null,
                        // ⚠️ *Prepared, not asked: a cell draws a **node** and `hide` sits on its
                        // **relation** ([D-467](90-decision-log.md), [D-445](90-decision-log.md)).*
                        hidden: $hidden[$node->id] ?? false,
                        classLabel: $classLabels[$node->id] ?? ''
                    ),
                    // ⚠️ **A circumstance and not a setting** (D-389): developer mode is a fact about
                    // the installation, so the boundary reads it from a WordPress option and hands it
                    // in — it never travelled the settings chain, where it could differ per branch.
                    developerMode: $developerMode,
                )
            );
        }

        return $cells;
    }

    /**
     * A whole tree — the walker over the cells.
     *
     * ⚠️ **Two renderers, one call** ([D-367](90-decision-log.md)): every node goes through the
     * **cell**, and the **walker** nests what came back. Which cell is a parameter, because the
     * modelling tree, the chooser and the trash draw a node differently and must not each grow
     * their own walker — that is the fault [D-346](90-decision-log.md) demonstrated.
     *
     * @param list<array{node: Node, depth: int, hasChildren: bool, collapsed: bool, isFirst: bool, isLast: bool}> $walked
     * @param array<int, list<Control>>  $actions
     * @param array<int, string>         $hrefs
     * @param array<int, Submission>     $submits
     * @param array<int, string>         $toggles Where folding a row leads, per node id.
     */
    public function treeFor(
        array $walked,
        array $actions = [],
        array $hrefs = [],
        array $submits = [],
        array $toggles = [],
        ?int $highlight = null,
        string $cell = TreeNodeRenderer::NAME,
        string $locale = '',
        Level $level = Level::Admin,
        bool $developerMode = false,
        /**
         * Feldname des Suchfeldes, leer = keines.
         *
         * WICHTIG: Die Seitenansicht ist zugeklappt -- gemessen 11 von 145 Zeilen. Was nicht im
         * Dokument steht, findet kein Skript, und genau daran ist seine Suche gescheitert.
         * Traegt das Feld einen Namen, sucht der Server.
         */
        string $filterName = '',
        string $filterValue = '',
        /**
         * Wessen Baum es wäre, wenn keine Zeile übrig bleibt.
         *
         * ⚠️ **Nur für den leeren Fall mit Suchfeld** ([D-694](90-decision-log.md)). *Der Zeichner
         * braucht ein Subjekt, und ohne Zeile gibt es keines — dabei muss das Feld stehen bleiben,
         * sonst kommt man aus einer erfolglosen Suche nicht mehr heraus. **Er wird nie gezeichnet**:
         * der Baumzeichner rührt sein Subjekt nicht an, er nestet Zeilen.*
         */
        ?Node $leer = null,
        /** @var array<int, string> Je Knoten der übersetzte Name seiner Klasse ([D-716](90-decision-log.md)). */
        array $classLabels = [],
        /** Das Formular, dem das Suchfeld gehört — es steht ausserhalb des Baums, weil die Zeilen eigene Formulare tragen. */
        string $filterForm = '',
    ): RenderResult {
        if ($walked === [] && ($filterName === '' || $leer === null)) {
            return RenderResult::nothing();
        }

        $nodes = $walked === []
            ? [$leer]
            : array_map(static fn (array $row): Node => $row['node'], $walked);
        // ⚠️ *The rows already carry it — {@see \Taxmod\Core\Service\Tree::rowsUnder()} reads it off
        // the inheritance relations it loads anyway ([D-467](90-decision-log.md)). No parameter at the
        // boundary, and no query here.*
        $hidden = [];

        foreach ($walked as $row) {
            $hidden[$row['node']->id] = $row['hidden'] ?? false;
        }

        $cells = $this->cellsFor($nodes, $actions, $hrefs, $submits, $cell, $locale, $level, $developerMode, $hidden, $classLabels);

        $rows = $this->drawnRows($walked, $cells, $toggles, $highlight);

        return $this->renderers->byName(TreeRenderer::NAME)->render(
            $nodes[0],
            new RenderContext(
                purpose: Purpose::Display,
                value: TypedValue::nothing(),
                locale: $locale,
                level: $level,
                editable: false,
                surroundings: new Surroundings(rows: $rows, filterName: $filterName, filterValue: $filterValue, formId: $filterForm),
            )
        );
    }

    /**
     * A node as a page — the frame of [R20a](30-renderer.md#r20a--the-detail-view-is-not-a-special-screen).
     *
     * ⚠️ **The order is not a parameter.** It lives in {@see PageSlot} because
     * [R20a](30-renderer.md) decided it and wrote down why: *the owner walked that order out loud as
     * the sequence in which a person actually works on a node, and it is written down so a rebuild
     * does not reshuffle it for looks.* The caller says **what** goes in a slot, never **where**.
     *
     * @param array<string, Section> $sections Keyed by {@see PageSlot}'s values.
     */
    public function nodeAsPage(
        Node $node,
        array $sections,
        Purpose $purpose = Purpose::Edit,
        string $locale = '',
        Level $level = Level::Admin,
    ): RenderResult {
        return $this->renderers->byName(PageRenderer::NAME)->render(
            $node,
            new RenderContext(
                purpose: $purpose,
                value: TypedValue::nothing(),
                locale: $locale,
                level: $level,
                surroundings: new Surroundings(sections: $sections),
            )
        );
    }

    /** What this attribute's value has to be read back as. */
    public function typeAt(Relation $relation): ?SimpleType
    {
        return $this->typesFor([$relation])[$relation->id] ?? null;
    }

    /**
     * The same question for a whole form's worth of attributes, in two queries.
     *
     * ⚠️ **Public because writing needs it too.** A form comes back as characters and each one has
     * to be read as its own type; asking per field would be a query per field on **save** as well
     * as on draw, which is the loop `CD-7` forbids either way round.
     *
     * @param  list<Relation> $relations
     * @return array<int, SimpleType|null>
     */
    public function typesFor(array $relations): array
    {
        return $this->typesOf($relations);
    }

    /**
     * Ob eine Kante Sätze anbietet, also ein gewählter Wert ein Satzverweis ist ([D-812](../../../docs/NewConcept/90-decision-log.md)) —
     * dieselbe Frage, die das Zeichnen stellt, damit Zeichnen und Zurücklesen nicht zwei Antworten geben.
     */
    public function referencesRecords(Relation $relation): bool
    {
        return $this->referencingRecords([$relation])[$relation->id] ?? false;
    }

    /**
     * The same question for many fields at once, in the batched reads of {@see typesOf()} and {@see settingsForUseSites()} (`CD-7`) —
     * for the field list of the Feldkatalog migration, which asks it for a page of fields.
     *
     * @param  list<Relation> $relations
     * @return array<int, bool> relation id => offers records; only aggregations are named, any other kind never offers records
     */
    public function referencingRecords(array $relations): array
    {
        $aggregations = array_values(array_filter($relations, static fn (Relation $one): bool => $one->kind === RelationKind::Aggregation));

        if ($aggregations === []) {
            return [];
        }

        $types    = $this->typesOf($aggregations);
        $resolved = $this->settingsForUseSites($aggregations);
        $answer   = [];

        foreach ($aggregations as $relation) {
            $answer[$relation->id] = $this->drawsAsSummary($relation, $types[$relation->id] ?? null, $resolved[$relation->id] ?? []);
        }

        return $answer;
    }

    /**
     * Der Renderer, den ein neuer Knoten bekommt ([D-808](../../../docs/NewConcept/90-decision-log.md)): der Standard seines Typs, sonst
     * der, der am Vater gilt, sonst das Formular.
     *
     * ⚠️ *Sein Wort: «every node has a renderer, it is defined by its type or by the type of the father node during creation». Der
     * Rückfall ist nie die Antwort — er ist die Fehlermarke (R14b) und nicht wählbar.*
     */
    public function rendererForNewNode(Node $node, ?Node $parent): string
    {
        $typ = $this->typeOfNode($node);

        if ($typ !== null && ($standard = $this->renderers->defaultFor($typ)) !== $this->renderers->fallback()) {
            return $standard->name();
        }

        $amVater = $parent === null ? null : $this->rendererNameFor($parent, Purpose::Display);

        return $amVater !== null && $this->renderers->knows($amVater) ? $amVater : FormRenderer::NAME;
    }

    /**
     * Mehrere Werte eines einfachen Textfeldes für die Eingabe zusammengelegt ([D-811](../../../docs/NewConcept/90-decision-log.md)): «C1, C2».
     *
     * ⚠️ *Sein Befund: «add row does not work». Die Maske zeigte nur den letzten Wert, und das nächste Speichern verweigerte das Feld.
     * Nur Text wird zusammengelegt — eine Zahl mit Komma wäre eine andere Zahl.*
     */
    public static function collectedValue(?TypedValue $vorher, TypedValue $neu): TypedValue
    {
        if ($vorher === null || $vorher->text === null || $neu->text === null || $vorher->isAReference() || $neu->isAReference()) {
            return $neu;
        }

        return TypedValue::ofText($vorher->text . self::VALUE_JOIN . $neu->text);
    }

    /** Was mehrere Textwerte in einer Eingabe trennt ([D-811](../../../docs/NewConcept/90-decision-log.md)). */
    public const VALUE_JOIN = ', ';

    /**
     * Draw one choosing setting through the choice renderer.
     *
     * ⚠️ **The set comes from here and never from the renderer** ([D-159](90-decision-log.md)). Two
     * shapes, two sources, and they are genuinely different kinds of set: `OneOfFour` is the closed
     * list of [D-351](90-decision-log.md), fixed forever; `ARegisteredName` is whatever the registry
     * answers to, which grows with every renderer added ([R14](30-renderer.md)).
     *
     * ⚠️ **A setting may always be left unset, so *nothing* is always an outcome here.** That is not
     * [R29](30-renderer.md)'s multiplicity rule being ignored — it is that rule applied to a
     * setting: settings are **sparse** ([D-015](90-decision-log.md)), an absent one means *nothing
     * along the chain has said*, and there is no such thing as a mandatory setting. *R29's `1` and
     * `1..*` cases belong to a **value**, where the concept placed them.*
     *
     * ⚠️ *`converter` therefore arrives as an empty set and draws as a disabled control — the honest
     * state, because [D-219](90-decision-log.md) decided converters and none is built. R28–R32 asked
     * for exactly that rather than an empty box that looks fillable.*
     */
    /**
     * Die Attribute, die der Einstellungsbereich für dieses Subjekt zeichnet: die der Knotenklasse,
     * dazu die des gewählten Renderers (Anforderung 2.4.2, 3.6.3) — aus dem Vertrag, nie aus Kanten.
     *
     * ⚠️ *Für eine Verwendungsstelle ist es der Vertrag des **Ziels**: die Kante hat keine eigenen
     * Attribute ([D-714](90-decision-log.md)), sie überschreibt die des Knotens.*
     *
     * @return array<string, \Taxmod\Core\Model\NodeClass\AttributeDeclaration>
     */
    private function attributesDrawnFor(Node|Relation $node): array
    {
        if ($this->resolver === null) {
            return [];
        }

        $knoten = $node instanceof Node ? $node : $this->gemerkterKnoten($node->toNodeId);

        if ($knoten === null) {
            return [];
        }

        $aus = $this->resolver->contractOf($knoten)->attributes;

        // ⚠️ *Was eine gewählte Zusatzfunktion an diesem Knoten bedingt (D-845) — nur am Knoten, und nur wo sie hinzeigt.*
        if ($node instanceof Node) {
            foreach ($this->resolver->requirementsAt($knoten) as $name => $bedingt) {
                $aus[$name] ??= $bedingt;
            }
        }

        // ⚠️ *Die Attribute des gewählten Renderers stehen daneben — `orientation`, `with_label`,
        // `label_role` —, wie {@see ModelValues::forChosenRenderer()} sie vorher lieferte.*
        // ⚠️ *Und die Attribute jedes gewählten Objekts — des Renderers wie des Umrechnungssatzes — unter
        // ihrem eigenen Namen (Schritt 7 des Bauplans).*
        foreach ($this->resolver->chosenObjectClasses($knoten, $node instanceof Relation ? $node : null) as $klasse) {
            foreach (\Taxmod\Core\Model\NodeClass\Contracts::ofValueClass($klasse)->attributes as $name => $erklaert) {
                $aus[$name] ??= $erklaert;
            }
        }

        return $aus;
    }

    /**
     * Ein Attribut aus dem Vertrag zeichnen — nach seinem Typ (Anforderung 3.1): eine Zahl als
     * Zahlenfeld, ein Schalter als Schalter, ein Enum, ein Verweis und ein Objekt als Wahl.
     *
     * ⚠️ *Was die Wahl anbietet, sagt die Erklärung: die Fälle des Enums, die Knoten der
     * Verweisklasse, die Namen der Registratur. **Eine Liste zeichnet ihr erstes Glied** — mehr
     * kommt mit Schritt 5, wenn geschrieben wird.*
     */
    private function drawAttribute(
        Renderable $subject,
        \Taxmod\Core\Model\NodeClass\AttributeDeclaration $erklaert,
        ResolvedSetting $setting,
        Purpose $purpose,
        string $fieldPrefix,
        string $locale,
        Level $level,
        ?SimpleType $subjectType,
        string $formId,
    ): RenderedSetting {
        $key       = $erklaert->name;
        $fieldName = $fieldPrefix === '' ? '' : $fieldPrefix . '[' . $key . ']';
        $typ       = $erklaert->type;

        // ⚠️ **Die Zusatzfunktionen als geordnete Liste mit ihren Feldern je Glied** ([D-845](../../../docs/NewConcept/90-decision-log.md)).
        if ($typ === \Taxmod\Core\Model\NodeClass\AttributeType::Object && $erklaert->objectClass === \Taxmod\Core\Addon\Addon::class) {
            return new RenderedSetting($key, SettingShape::Switch, null, $setting, $fieldPrefix === '' ? RenderResult::nothing() : $this->drawAddons($subject, $fieldPrefix, $formId), CheckboxRenderer::NAME, $subjectType, band: $erklaert->band);
        }

        [$shape, $simple] = match ($typ) {
            \Taxmod\Core\Model\NodeClass\AttributeType::Bool    => [SettingShape::Switch, SimpleType::Bool],
            \Taxmod\Core\Model\NodeClass\AttributeType::Int     => [SettingShape::Whole, SimpleType::Int],
            \Taxmod\Core\Model\NodeClass\AttributeType::Decimal => [SettingShape::Exact, SimpleType::Decimal],
            \Taxmod\Core\Model\NodeClass\AttributeType::Text    => [SettingShape::Words, SimpleType::Text],
            \Taxmod\Core\Model\NodeClass\AttributeType::Date    => [SettingShape::Words, SimpleType::DateTime],
            default                                             => [SettingShape::ARegisteredName, null],
        };

        if ($simple !== null) {
            $renderer = $this->renderers->defaultFor($simple);

            return new RenderedSetting(
                $key,
                $shape,
                $simple,
                $setting,
                $renderer->render($subject, new RenderContext(
                    purpose: $purpose,
                    value: $setting->value,
                    settings: [],
                    locale: $locale,
                    level: $level,
                    editable: true,
                    fieldName: $fieldName,
                    type: $simple,
                    surroundings: new Surroundings(formId: $formId),
                )),
                $renderer->name(),
                $subjectType,
                band: $erklaert->band
            );
        }

        // ⚠️ **Eine Verweisliste mit Anker ist eine Kaskade von Schaltern, kein Auswahlfeld** ([D-732](../../../docs/NewConcept/90-decision-log.md)).
        // *Sein Befund an `erlaubte_praefixe`: «müsste multi auswahl sein ist es aber nicht, ausserdem würde ich eine schalter
        // kaskade netter finden als jedes einzeln aus der liste auszuwählen».*
        // ⚠️ *Eine Liste von Feldern (D-752) wird wie eine verankerte Knotenliste gezeichnet: Haken je Kandidat, die Kandidaten sind die Felder des Knotens.*
        if ($erklaert->list && $fieldPrefix !== '' && (($typ === \Taxmod\Core\Model\NodeClass\AttributeType::NodeRef && $erklaert->from !== null) || $typ === \Taxmod\Core\Model\NodeClass\AttributeType::RelationRef)) {
            return new RenderedSetting($key, SettingShape::Switch, null, $setting, $this->switchCascade($subject, $erklaert, $fieldPrefix, $formId, $locale), CheckboxRenderer::NAME, $subjectType, band: $erklaert->band);
        }

        $options = match ($typ) {
            \Taxmod\Core\Model\NodeClass\AttributeType::Enum    => array_combine($erklaert->enumCases(), $erklaert->enumCases()),
            \Taxmod\Core\Model\NodeClass\AttributeType::NodeRef => $this->nodesOffered($erklaert),
            \Taxmod\Core\Model\NodeClass\AttributeType::RelationRef => [],
            default                                             => $this->objectsOffered($erklaert, $subject),
        };

        // ⚠️ **Die Auswahl zeigt den Renderer, der gilt, nie bloss die erste Zeile** ([D-808](../../../docs/NewConcept/90-decision-log.md)) — *sein
        // Wort: «you see the renderer that is choosen not one that is the first line in the select and not chooseen». Ohne eigene Wahl steht
        // hier die Vorgabe der Auflösung; gilt am Knoten ein anderer, steht der da, und fehlt er unter den angebotenen, wird er vorn angeboten.*
        $gezeigt = $setting->value;

        if ($key === 'renderer' && $typ === \Taxmod\Core\Model\NodeClass\AttributeType::Object) {
            if ($subject instanceof Node && $setting->fromOwnerId === 0 && ! $setting->setHere) {
                $gilt    = $this->rendererNameFor($subject, Purpose::Display);
                $gezeigt = $gilt !== null && $this->renderers->knows($gilt) ? TypedValue::ofText($gilt) : $gezeigt;
            }

            $name = (string) ($gezeigt->text ?? '');

            if ($name !== '' && ! isset($options[$name])) {
                $options = [$name => $name] + $options;
            }
        }

        $renderer  = $this->renderers->byName(ChoiceRenderer::NAME);
        $gezeichnet = $renderer->render($subject, new RenderContext(
            purpose: $purpose,
            value: $gezeigt,
            settings: [],
            locale: $locale,
            level: $level,
            editable: true,
            fieldName: $fieldName,
            surroundings: new Surroundings(options: $options, mayBeNothing: $setting->value->isNothing() || $typ !== \Taxmod\Core\Model\NodeClass\AttributeType::Object || $key !== 'renderer', formId: $formId),
        ));

        if ($erklaert->list && $fieldPrefix !== '') {
            $liste      = $this->settingList($subject, $erklaert, $fieldPrefix, $formId);
            $mitListe   = $liste === null ? null : RenderResult::described(new \Taxmod\Core\Description\Sequence($gezeichnet->piece(), $liste));
            $gezeichnet = $mitListe === null ? $gezeichnet : $gezeichnet->showing($mitListe->piece());
        }

        return new RenderedSetting($key, $shape, null, $setting, $gezeichnet, $renderer->name(), $subjectType, band: $erklaert->band);
    }

    /**
     * Die Glieder einer Liste unter ihrem Wähler: je Glied ein Schalter «an» und seine Stelle
     * (Schritt 6 des Bauplans, Z3/Z3a). Der Wähler oben setzt das erste Glied; die Zeilen darunter
     * schalten und ordnen, was steht — auch ein geerbtes Glied an der Kante.
     *
     * *Die Felder heissen `<prefix>_list[<attribut>][<zeile>][aktiv|position]`; aus
     * `taxmod_field_setting[7]` wird `taxmod_field_setting_list[7]` — dieselbe Adresse, ein Wort weiter.*
     */
    private function settingList(Renderable $subject, \Taxmod\Core\Model\NodeClass\AttributeDeclaration $erklaert, string $fieldPrefix, string $formId): ?\Taxmod\Core\Description\SettingList
    {
        if ($this->resolver === null || ! ($subject instanceof Node || $subject instanceof Relation)) {
            return null;
        }

        $knoten = $subject instanceof Node ? $subject : $this->gemerkterKnoten($subject->toNodeId);

        if ($knoten === null) {
            return null;
        }

        $glieder = $this->resolver->listOf($knoten, $erklaert->name, $subject instanceof Relation ? $subject : null);

        if ($glieder === []) {
            return null;
        }

        $prefix = (string) preg_replace('/^([A-Za-z0-9_]+)/', '$1_list', $fieldPrefix, 1) . '[' . $erklaert->name . ']';
        $zeilen = array_map(static fn ($glied): array => [
            'name'      => $prefix . '[' . $glied->rowId . ']',
            'word'      => $glied->word,
            'active'    => $glied->aktiv,
            'position'  => $glied->position,
            'inherited' => ! $glied->setHere,
        ], $glieder);

        return new \Taxmod\Core\Description\SettingList($formId, array_values($zeilen));
    }

    /**
     * Je Kandidat des Ankers ein Schalter: an, wenn ein aktives Glied auf ihn zeigt. Die Felder heissen
     * `<prefix>_set[<attribut>][<knoten>]` mit `0`/`1`; die Beschriftung ist die Rolle `select` des Kandidaten.
     */
    private function switchCascade(Renderable $subject, \Taxmod\Core\Model\NodeClass\AttributeDeclaration $erklaert, string $fieldPrefix, string $formId, string $locale): RenderResult
    {
        $knoten = $subject instanceof Node ? $subject : ($subject instanceof Relation ? $this->gemerkterKnoten($subject->toNodeId) : null);

        if ($knoten === null) {
            return RenderResult::nothing();
        }

        // ⚠️ **Die Kandidaten: Kinder des Ankers für eine Knotenliste, die Felder des Knotens für eine Feldliste**
        // ([D-752](../../../docs/NewConcept/90-decision-log.md)). *Je Kandidat Id und Wort; für Felder ist das Wort
        // der Feldname, denn das Feld ist es, das gewählt wird.*
        $kandidaten = [];

        if ($erklaert->type === \Taxmod\Core\Model\NodeClass\AttributeType::RelationRef && $erklaert->fieldsFrom !== null) {
            // ⚠️ *Woher die Felder kommen, sagt die Erklärung (D-844, D-769) — derselbe Weg wie bei den Zusatzfunktionen. Sein Befund am Sprung
            // «Kompatibilität»: «felder sind hier aber nicht definiert» — gesucht wurde am Typ «Jump», der keine Felder hat.*
            $kandidaten = $this->addonFieldCandidates($erklaert->fieldsFrom, $knoten, $subject instanceof Relation ? $subject : null);
        } elseif ($erklaert->type === \Taxmod\Core\Model\NodeClass\AttributeType::RelationRef) {
            foreach ($this->relations?->fieldRelationsOf($this->framework->inheritanceOwnersOf($knoten)) ?? [] as $feld) {
                if (! $feld->isSetting()) {
                    $kandidaten[$feld->id] = $feld->name;
                }
            }
        } else {
            $anker = $erklaert->from === null ? null : $this->framework->anchor($erklaert->from);

            if ($anker === null) {
                return RenderResult::nothing();
            }

            $kinder = $this->candidatesUnder($anker, $erklaert);
            $namen  = $this->labels?->forNodes($kinder, SeededRole::Select, $locale) ?? [];

            foreach ($kinder as $kind) {
                $kandidaten[$kind->id] = $namen[$kind->id] ?? $kind->name;
            }

            // D-1359: candidates gathered from several groups (the units under «With prefix» and «Without prefix») have no order of
            // their own — the tree's order is per group — so they are offered alphabetically. Children of one parent keep the order
            // set in the model (prefixes by magnitude).
            if (count(array_unique(array_map(static fn (Node $kind): ?int => $kind->parentNodeId, $kinder))) > 1) {
                uasort($kandidaten, static fn (string $a, string $b): int => strnatcasecmp($a, $b));
            }
        }

        $an     = [];
        $zeile  = [];
        $stelle = [];

        foreach ($this->resolver?->listOf($knoten, $erklaert->name, $subject instanceof Relation ? $subject : null) ?? [] as $glied) {
            if ($glied->reference === null) {
                continue;
            }

            $zeile[$glied->reference]  = $glied->rowId;
            $stelle[$glied->reference] = $glied->position;

            if ($glied->aktiv) {
                $an[$glied->reference] = true;
            }
        }

        // ⚠️ **Eine geordnete Liste, deren Glieder sich verschieben lassen** ([D-794](../../../docs/NewConcept/90-decision-log.md)) — *sein
        // Wort an `summary_fields`: «should be a ordered list and position should be moveable». Die gewählten stehen oben in ihrer
        // Reihenfolge, jede mit ihrer Stelle; die übrigen darunter, wie der Anker oder der Knoten sie liefert. Ohne Skript: die Stelle
        // ist eine Zahl und wird mit der Seite gespeichert, über denselben Weg wie die Glieder einer Liste (`_list`).*
        $gewaehlt = array_values(array_filter(array_keys($an), static fn (int $id): bool => isset($kandidaten[$id])));
        usort($gewaehlt, static fn (int $a, int $b): int => ($stelle[$a] ?? 0) <=> ($stelle[$b] ?? 0));

        $prefix     = (string) preg_replace('/^([A-Za-z0-9_]+)/', '$1_set', $fieldPrefix, 1) . '[' . $erklaert->name . ']';
        $listPrefix = (string) preg_replace('/^([A-Za-z0-9_]+)/', '$1_list', $fieldPrefix, 1) . '[' . $erklaert->name . ']';
        // ⚠️ **Gewählte als Liste, der Rest als Auswahlfeld mit «hinzufügen»** ([D-799](../../../docs/NewConcept/90-decision-log.md)) — *sein
        // Wort an `erlaubte_einheiten`: «to space consuming, better would be a selection list and an add button. select unit and press add,
        // added showing up in a list and can be removed again … also used for the field selections». Ein gewähltes Glied reist als
        // verborgene 1 (entfernt: 0), das Auswahlfeld als `[add]` — ohne Skript wählt man dort und speichert die Seite.*
        // ⚠️ *Verschoben mit Pfeilen — sein Wort: «more ordered by arrows». Die Stelle reist verborgen; nur ein geschriebenes Glied hat eine.*
        $glieder = [];

        foreach ($gewaehlt as $platz => $kandidatId) {
            $glieder[] = [
                'id'           => (int) $kandidatId,
                'word'         => $kandidaten[$kandidatId],
                'name'         => $prefix . '[' . $kandidatId . ']',
                'positionName' => isset($an[$kandidatId], $zeile[$kandidatId]) ? $listPrefix . '[' . $zeile[$kandidatId] . '][position]' : null,
                'position'     => (int) ($stelle[$kandidatId] ?? $platz),
            ];
        }

        $frei = [];

        foreach (array_diff(array_keys($kandidaten), $gewaehlt) as $kandidatId) {
            $frei[(int) $kandidatId] = $kandidaten[$kandidatId];
        }

        // *Das eine Auswahlfeld (Choosing): sein Befund an `filter_feld` — «select felder leer aber nicht ausgegraut».*
        return RenderResult::described(new \Taxmod\Core\Description\OrderedChoice(
            $glieder,
            $formId,
            Choosing::offer($prefix . '[add]', $frei, null, true, $formId, ChoicePurpose::Candidate),
            AddChosen::beside($frei, $erklaert->name)
        ));
    }

    /**
     * Die Kandidaten unter einem Anker: seine Kinder — oder, wo die Kinder nicht von der Verweisklasse sind, die Knoten dieser
     * Klasse im ganzen Ast.
     *
     * ⚠️ *Die Einheiten liegen unter «With prefix» und «Without prefix», eine Ebene tiefer als die Präfixe (D-783). Wo die Kinder
     * schon passen — Präfixe, Rollen —, bleibt es bei den Kindern.*
     *
     * @return list<Node>
     */
    private function candidatesUnder(Node $anker, \Taxmod\Core\Model\NodeClass\AttributeDeclaration $erklaert): array
    {
        $kinder = $this->nodes->childrenOf($anker);

        if ($erklaert->refersTo === null || array_filter($kinder, static fn (Node $kind): bool => $kind->klasse !== $erklaert->refersTo) === []) {
            return $kinder;
        }

        return array_values(array_filter(
            $this->gemerkterUnterbaum($anker),
            static fn (Node $knoten): bool => $knoten->id !== $anker->id && $knoten->klasse === $erklaert->refersTo
        ));
    }

    /**
     * Welche Knoten die Wähler in einem Teil anbieten dürfen: die Einheiten, die das tragende Feld erlaubt (D-783), und die
     * Präfixe, die die gewählte Einheit erlaubt ([D-697](../../../docs/NewConcept/90-decision-log.md)). Leer heisst alle — dann
     * fehlt das Feld in der Antwort.
     *
     * ⚠️ *Erkannt am Ziel des inneren Feldes, das ein Anker des Gerüsts ist — nicht an einem Namen (`CD · Prohibited`). Ist keine
     * Einheit gewählt, aber genau eine erlaubt, gilt sie: sonst stünde bei einem neuen Satz die volle Präfixliste neben «Ohm».*
     *
     * @param  list<Relation>         $felder
     * @param  array<int, TypedValue> $werte
     * @return array<int, list<int>>
     */
    private function allowedChoicesIn(Node $ziel, Relation $traeger, array $felder, array $werte): array
    {
        if ($this->resolver === null) {
            return [];
        }

        $einheiten = $this->framework->anchor(\Taxmod\Core\Model\NodeClass\Anchor::Units);
        $praefixe  = $this->framework->anchor(\Taxmod\Core\Model\NodeClass\Anchor::Prefixes);
        $aktive    = static fn (array $glieder): array => array_values(array_map(
            static fn ($glied): int => (int) $glied->reference,
            array_filter($glieder, static fn ($glied): bool => $glied->aktiv && $glied->reference !== null)
        ));
        $aus     = [];
        $einheit = null;
        // F55: what the prefix choice does when the unit changes, for this use site; set below where the units are named.
        $this->praefixFolge = null;
        $einheitFeld = 0;
        $erlaubteEinheiten = [];

        foreach ($felder as $feld) {
            if ($einheiten === null || $feld->toNodeId !== $einheiten->id) {
                continue;
            }

            $erlaubt = $aktive($this->resolver->allowedUnitsOf($ziel, $traeger));
            $einheitFeld = $feld->id;
            $erlaubteEinheiten = $erlaubt;

            if ($erlaubt !== []) {
                $aus[$feld->id] = $erlaubt;
            }

            $einheit = ($werte[$feld->id] ?? null)?->reference ?? (count($erlaubt) === 1 ? $erlaubt[0] : null);

            // F55, his word 2026-12-19: «bei Stück gibt's eigentlich kein Präfix» — an empty part shows the unit its element presets
            // (D-1667), so the prefix choice follows that unit, not the full list.
            if ($einheit === null) {
                $vorgabe = $this->resolver->defaultUnitOf($ziel, $traeger);
                $einheit = $vorgabe !== null && ($erlaubt === [] || in_array((int) $vorgabe, $erlaubt, true)) ? (int) $vorgabe : null;
            }
        }

        $einheitKnoten = $einheit === null ? null : $this->gemerkterKnoten($einheit);

        foreach ($felder as $feld) {
            if ($praefixe === null || $einheitKnoten === null || $feld->toNodeId !== $praefixe->id) {
                continue;
            }

            // ⚠️ *Eine Einheit ohne Präfix (`mit_praefix` aus — Prozent, Kelvin) bietet keinen an: die leere Liste heisst hier «keiner»,
            // nicht «alle». Gemessen an `Toleranz`: neben «% - Prozent» stand die ganze Präfixliste.*
            if (($this->resolver->forNode($einheitKnoten)['mit_praefix'] ?? null)?->value->asBool() !== true) {
                $aus[$feld->id] = [];

                continue;
            }

            $erlaubt = $aktive($this->resolver->listOf($einheitKnoten, \Taxmod\Core\Model\NodeClass\Unit::ERLAUBTE_PRAEFIXE));

            if ($erlaubt !== []) {
                $aus[$feld->id] = $erlaubt;
            }
        }

        // F55, Stefan 2026-12-19: switching the unit shows, narrows or hides the prefix choice at once — only where the use site names
        // its units (a select of them), and only with more than one to switch between.
        $praefixFeld = 0;

        foreach ($felder as $feld) {
            if ($praefixe !== null && $feld->toNodeId === $praefixe->id) {
                $praefixFeld = $feld->id;
            }
        }

        if ($praefixFeld > 0 && $einheitFeld > 0 && count($erlaubteEinheiten) > 1) {
            $schluessel = $ziel->id . '-' . $traeger->id;
            $karte      = $this->praefixKarten[$schluessel] ??= $this->prefixesPerUnit($erlaubteEinheiten, $praefixe);
            $alle       = array_values(array_unique(array_merge(...array_values($karte) ?: [[]])));

            if ($alle !== []) {
                $this->praefixFolge = ['unit' => $einheitFeld, 'prefix' => $praefixFeld, 'map' => $karte, 'all' => $alle];
            }
        }

        return $aus;
    }

    /**
     * F55: the allowed choices of a unit value's unit and prefix field while its prefix follows the unit — the unit carries the map, the
     * prefix offers every prefix of the allowed units and is hidden ('off') while the unit takes none; admin.js narrows it.
     *
     * @param list<int>|null $erlaubt what {@see self::allowedChoicesIn()} said for this field
     * @return array{erlaubt: list<int>|null, unitPrefixes: array{field?: int, map?: array<int, list<int>>}, prefixFollows: string}
     */
    private function followingPrefix(int $relation, ?array $erlaubt): array
    {
        $folge = $this->praefixFolge;

        if ($folge !== null && $relation === $folge['unit']) {
            return ['erlaubt' => $erlaubt, 'unitPrefixes' => ['field' => $folge['prefix'], 'map' => $folge['map']], 'prefixFollows' => ''];
        }

        if ($folge !== null && $relation === $folge['prefix']) {
            return ['erlaubt' => $folge['all'], 'unitPrefixes' => [], 'prefixFollows' => $erlaubt === [] ? 'off' : 'on'];
        }

        return ['erlaubt' => $erlaubt, 'unitPrefixes' => [], 'prefixFollows' => ''];
    }

    /** @var array{unit: int, prefix: int, map: array<int, list<int>>, all: list<int>}|null F55: the part being drawn, see allowedChoicesIn() */
    private ?array $praefixFolge = null;

    /** @var array<string, array<int, list<int>>> F55: per data element and use site, the prefixes each allowed unit takes */
    private array $praefixKarten = [];

    /**
     * F55: per unit the prefixes it allows — none without `mit_praefix`, its named list, else every prefix. The units come in one read
     * (`CD-7`); their settings are the resolver's.
     *
     * @param list<int> $einheiten
     * @return array<int, list<int>>
     */
    private function prefixesPerUnit(array $einheiten, ?Node $praefixAnker): array
    {
        if ($this->resolver === null || $praefixAnker === null) {
            return [];
        }

        $jeder = array_map(static fn (Node $k): int => $k->id, $this->gemerkteSichtbareKinder([$praefixAnker->id])[$praefixAnker->id] ?? []);
        $karte = [];

        foreach ($this->gemerkteKnoten($einheiten) as $einheit) {
            if (($this->resolver->forNode($einheit)['mit_praefix'] ?? null)?->value->asBool() !== true) {
                $karte[$einheit->id] = [];

                continue;
            }

            $genannt = array_values(array_map(
                static fn ($glied): int => (int) $glied->reference,
                array_filter($this->resolver->listOf($einheit, \Taxmod\Core\Model\NodeClass\Unit::ERLAUBTE_PRAEFIXE), static fn ($glied): bool => $glied->aktiv && $glied->reference !== null)
            ));
            $karte[$einheit->id] = $genannt === [] ? $jeder : $genannt;
        }

        return $karte;
    }

    /**
     * D-1678: true when the use site names its allowed units and not one of them takes a prefix (`mit_praefix`) — the currencies of a
     * money field. Nothing named means every unit, and some take one. The units are read in one go (`CD-7`).
     */
    private function noAllowedUnitTakesAPrefix(Node $ziel, Relation $traeger): bool
    {
        if ($this->resolver === null || $ziel->klasse !== \Taxmod\Core\Model\NodeClass\UnitValue::class) {
            return false;
        }

        $erlaubt = array_values(array_map(
            static fn ($glied): int => (int) $glied->reference,
            array_filter($this->resolver->allowedUnitsOf($ziel, $traeger), static fn ($glied): bool => $glied->aktiv && $glied->reference !== null)
        ));

        if ($erlaubt === []) {
            return false;
        }

        foreach ($this->gemerkteKnoten($erlaubt) as $einheit) {
            if (($this->resolver->forNode($einheit)['mit_praefix'] ?? null)?->value->asBool() === true) {
                return false;
            }
        }

        return true;
    }

    /**
     * The values of a part as the form draws them: an empty prefix shows the one the use site presets (D-1389), if the unit takes
     * prefixes and allows that one. Nothing is written — a part without a number is not created (see `withoutPresetUnit`).
     *
     * @param list<Relation>         $felder
     * @param array<int, TypedValue> $werte
     * @param array<int, list<int>>  $erlaubt what {@see self::allowedChoicesIn()} said for these fields
     * @return array<int, TypedValue>
     */
    private function withPresetPrefix(Node $ziel, Relation $traeger, array $felder, array $werte, array $erlaubt): array
    {
        $praefixe = $this->framework->anchor(\Taxmod\Core\Model\NodeClass\Anchor::Prefixes);
        $einheiten = $this->framework->anchor(\Taxmod\Core\Model\NodeClass\Anchor::Units);

        if ($this->resolver === null || ($praefixe === null && $einheiten === null)) {
            return $werte;
        }

        foreach ($felder as $feld) {
            $istPraefix = $praefixe !== null && $feld->toNodeId === $praefixe->id;
            $istEinheit = $einheiten !== null && $feld->toNodeId === $einheiten->id;

            if ((! $istPraefix && ! $istEinheit) || ! (($werte[$feld->id] ?? null)?->isNothing() ?? true)) {
                continue;
            }

            // D-1667: the unit is preset the same way — «Stück» for «Menge» — only while the part holds none.
            $vorgabe = $istPraefix ? $this->resolver->defaultPrefixOf($ziel, $traeger) : $this->resolver->defaultUnitOf($ziel, $traeger);

            // *A unit without prefixes gets an empty list here, and a list that leaves the preset out wins over it.*
            if ($vorgabe === null || (isset($erlaubt[$feld->id]) && ! in_array((int) $vorgabe, $erlaubt[$feld->id], true))) {
                continue;
            }

            $werte[$feld->id] = TypedValue::ofReference((int) $vorgabe);
        }

        return $werte;
    }

    /**
     * Ein Wähler, der nur die erlaubten Knoten anbietet — als Auswahlfeld, gleich wie tief sie im Ziel liegen (D-783).
     *
     * ⚠️ *Sein Wort: «only Ohms allowed, and so this is preselected and not changeable». Bei genau einem erlaubten Knoten zeichnet
     * {@see ChoiceRenderer} ihn vorgewählt und ausgegraut (R30). Ein gesperrtes Feld schickt nichts ab — also trägt ein verstecktes
     * Feld den Wert, damit auch ein neuer Satz ihn speichert. Ein gespeicherter Wert, der nicht mehr erlaubt ist, bleibt ein
     * Eintrag ([D-360](../../../docs/NewConcept/90-decision-log.md)).*
     *
     * @param list<int>                      $erlaubt
     * @param array<string, ResolvedSetting> $settings
     */
    /** @var array<string, int> node|relation → the list taking the demands of that choice (D-1642) */
    private array $vorgabenFelder = [];

    /**
     * D-1642: the composition of the row that takes the demands of this record choice — `vorgaben_feld` at the use site, the nearest
     * owner naming it wins; 0 without one. Asked once per node and field (CD-7).
     */
    private function vorgabenFeld(int $forNode, Relation $relation): int
    {
        $schluessel = $forNode . '|' . $relation->id;

        if (isset($this->vorgabenFelder[$schluessel])) {
            return $this->vorgabenFelder[$schluessel];
        }

        $feld = 0;

        // ⚠️ *Live-Check 02.12.: in einer Tabellenzeile (Stückliste einer Revision) ist `forNode` der äussere Knoten, nicht der der
        // Zeile — also auch der Knoten, an dem das Feld steht.*
        foreach (array_unique(array_filter([$forNode, $relation->fromNodeId])) as $start) {
            $knoten = $this->gemerkterKnoten((int) $start);

            if ($knoten === null || $this->resolver === null) {
                continue;
            }

            foreach (array_reverse($this->framework->inheritanceOwnersOf($knoten)) as $besitzerId) {
                $besitzer = $besitzerId === $knoten->id ? $knoten : $this->gemerkterKnoten($besitzerId);

                foreach ($besitzer === null ? [] : $this->resolver->listOf($besitzer, \Taxmod\Core\Model\NodeClass\Category::VORGABEN_FELD, $relation) as $glied) {
                    if ($glied->aktiv && $glied->reference !== null) {
                        $feld = (int) $glied->reference;

                        break 3;
                    }
                }
            }
        }

        return $this->vorgabenFelder[$schluessel] = $feld;
    }

    /**
     * D-1379: the branches and the preset a choice has at the record's group — the nearest owner naming them wins, each on its own.
     *
     * @return array{0: list<int>, 1: ?int}
     */
    private function wahlDerGruppe(int $forNode, Relation $relation): array
    {
        $knoten = $this->gemerkterKnoten($forNode);

        if ($knoten === null || $this->resolver === null) {
            return [[], null];
        }

        $zweige  = null;
        $vorgabe = null;

        foreach (array_reverse($this->framework->inheritanceOwnersOf($knoten)) as $besitzerId) {
            $besitzer = $besitzerId === $knoten->id ? $knoten : $this->gemerkterKnoten($besitzerId);

            if ($besitzer === null) {
                continue;
            }

            $aktiv = static fn (array $glieder): array => array_values(array_map(
                static fn ($glied): int => (int) $glied->reference,
                array_filter($glieder, static fn ($glied): bool => $glied->aktiv && $glied->reference !== null)
            ));

            if ($zweige === null) {
                $hier   = $aktiv($this->resolver->listOf($besitzer, \Taxmod\Core\Model\NodeClass\Category::WAHL_UNTER, $relation));
                $zweige = $hier === [] ? null : $hier;
            }

            if ($vorgabe === null) {
                $vorgabe = $aktiv($this->resolver->listOf($besitzer, \Taxmod\Core\Model\NodeClass\Category::WAHL_VORGABE, $relation))[0] ?? null;
            }

            if ($zweige !== null && $vorgabe !== null) {
                break;
            }
        }

        return [$zweige ?? [], $vorgabe];
    }

    /**
     * D-1379: what a choice offers under these branches — every node below them, in tree order; the branches themselves are the
     * grouping, as the target is (one subtree read per branch, few by nature).
     *
     * @param  list<int>          $zweige
     * @return array<int, string>
     */
    private function unterZweigen(array $zweige): array
    {
        $aus = [];

        foreach ($this->gemerkteKnoten($zweige) as $zweig) {
            foreach ($this->nodes->subtreeOf($zweig) as $knoten) {
                if (! $knoten->hide) {
                    $aus[$knoten->id] = $knoten->name;
                }
            }
        }

        return $aus;
    }

    private function allowedChoiceMarkup(Node $target, array $erlaubt, ?int $gewaehlt, string $fieldName, string $formId, string $locale, Level $level, array $settings, bool $required = false, array $unitPrefixes = [], string $prefixFollows = '', bool $editable = true, bool $demanded = false): RenderResult
    {
        $ids    = $gewaehlt === null || in_array($gewaehlt, $erlaubt, true) ? $erlaubt : [...$erlaubt, $gewaehlt];
        $knoten = $this->gemerkteKnoten($ids);
        $namen  = $this->labels?->forNodes(array_values($knoten), SeededRole::Select, $locale) ?? [];
        $options = [];

        foreach ($ids as $id) {
            if (isset($knoten[$id])) {
                $options[$id] = $namen[$id] ?? $knoten[$id]->name;
            }
        }

        // F55: a prefix that follows its unit stays a select, so the page can narrow it.
        $einzig = count($options) === 1 && $prefixFollows === '' ? (int) array_key_first($options) : null;
        $wert   = $gewaehlt ?? $einzig;

        $auswahl = $this->renderers->byName(ChoiceRenderer::NAME)->render($target, new RenderContext(
            purpose: Purpose::Edit,
            value: $wert === null ? TypedValue::nothing() : TypedValue::ofReference($wert),
            settings: isset($settings['display_size']) ? ['display_size' => $settings['display_size']] : [],
            locale: $locale,
            level: $level,
            editable: true,
            fieldName: $fieldName,
            type: SimpleType::NodeRef,
            // ⚠️ *Ein Pflichtfeld bietet kein «—» an: die Währung eines Preises ist nie leer (D-931).*
            surroundings: new Surroundings(options: $options, mayBeNothing: ($einzig === null && ! $required) || $prefixFollows !== '', formId: $formId, unitPrefixes: $unitPrefixes, prefixFollows: $prefixFollows, required: $demanded),
        ));

        if ($einzig === null || $fieldName === '') {
            return $auswahl;
        }

        // ⚠️ **Eine einzige erlaubte Einheit steht als ihr Zeichen da, nicht als gesperrtes Auswahlfeld** — wie die gewählte Einheit
        // (D-780). *Sein Befund an «Abmessung» am 2026-11-03: «einheitswert wird zu breit gerendert» — drei gesperrte «m - Meter»-Felder
        // nebeneinander sprengten die Zeile (D-1140).*
        $zeichen = $this->gemerkterWahlName($einzig, $settings, $target, $locale) ?? $options[$einzig];

        // D-1909: shown, not editable (a part the chosen node fixes), the sign goes without its hidden field — nothing to post.
        $fest = RenderResult::described(new \Taxmod\Core\Description\FixedUnit($zeichen, $editable ? $fieldName : '', $einzig, $formId));

        return $auswahl->showing($fest->piece());
    }

    /**
     * Die Knoten, die ein Verweisattribut anbietet: alle der Verweisklasse, nach Namen.
     *
     * @return array<string, string> Name ⇒ Name — der Wert einer Zeile ist der Verweis, gezeichnet wird das Wort (D-105)
     */
    private function nodesOffered(\Taxmod\Core\Model\NodeClass\AttributeDeclaration $erklaert): array
    {
        if ($erklaert->refersTo === null) {
            return [];
        }

        $aus = [];

        // ⚠️ *Mit Anker aus dessen Kindern, sonst aus allen der Klasse — sein Befund: «warum werden die konstanten bei
        // label role angezeigt» (D-728).*
        $anker = $erklaert->from === null ? null : $this->framework->anchor($erklaert->from);

        foreach ($erklaert->from === null ? $this->nodes->ofClass($erklaert->refersTo) : ($anker === null ? [] : $this->candidatesUnder($anker, $erklaert)) as $knoten) {
            $aus[$knoten->name] = $knoten->name;
        }

        return $aus;
    }

    /**
     * Die Wertklassen, die ein Objektattribut anbietet — aus der Registratur, die zur Klasse passt.
     *
     * @return array<string, string>
     */
    private function objectsOffered(\Taxmod\Core\Model\NodeClass\AttributeDeclaration $erklaert, Renderable $subject): array
    {
        $aus = [];

        if ($erklaert->objectClass === Renderer::class) {
            foreach ($this->choicesForWhatIsDrawn($subject) as $one) {
                $aus[$one->name()] = $one->name();
            }

            return $aus;
        }

        // ⚠️ *Eine feste Wertklasse — der Umrechnungssatz — wird unter ihrem Kurznamen angeboten.*
        if (! interface_exists($erklaert->objectClass) && class_exists($erklaert->objectClass)) {
            $kurz = \Taxmod\Core\Model\NodeClass\Contracts::shortName($erklaert->objectClass);

            return [$kurz => $kurz];
        }

        if ($erklaert->objectClass === Converter::class && $this->converters !== null) {
            $forType = $subject instanceof Relation ? $this->typeAt($subject) : ($subject instanceof Node ? $this->typeOfNode($subject) : null);

            foreach ($this->converters->eligibleFor($forType) as $one) {
                $aus[$one->name()] = $one->name();
            }

            // D-150: a unit value is set up at its node, and its converters map the whole quantity («104» for 100 nF).
            if ($subject instanceof Node && $subject->klasse === \Taxmod\Core\Model\NodeClass\UnitValue::class) {
                foreach ($this->converters->forQuantities() as $one) {
                    $aus[$one->name()] = $one->name();
                }
            }

            return $aus;
        }

        // ⚠️ *Validatoren: keine Registratur im Zeichner, und heute prüft ohnehin keiner beim
        // Schreiben — das Attribut steht im Vertrag, die Wahl kommt, wenn Schritt 5 schreibt.*
        return $aus;
    }

    /**
     * «Wie oft» — die Spalte `multiplicity` der Kante, als Wahl aus den vier Werten gezeichnet
     * ([D-713](90-decision-log.md)).
     *
     * ⚠️ **Nie nichts** (D-379): *der Wähler bietet keine leere Zeile an; ungesetzt liest sich die
     * Vorgabe.* ⚠️ **Die Zielklasse schränkt ein** (Modell 1.2.3): *ein `bool` bekommt nur `1..1`
     * angeboten — sein Wort «bool = 1..1, an knotenklasse bool». Gefragt wird der Vertrag der
     * Zielklasse und keine Liste hier.* ⚠️ *Nur «wie oft» folgt dem Besitzer der Kante
     * ([D-376](90-decision-log.md)): eine geerbte Kante gehört dem Vorfahren, also ist der Wähler
     * dort gesperrt.*
     */
    private function drawMultiplicity(
        Relation $subject,
        ResolvedSetting $setting,
        Purpose $purpose,
        string $fieldPrefix,
        string $locale,
        Level $level,
        ?SimpleType $subjectType,
        string $formId,
        bool $editable,
    ): RenderedSetting {
        $setting = new ResolvedSetting(
            EdgeColumn::MULTIPLICITY,
            TypedValue::ofText(Multiplicity::fromSetting($setting->value->text)->value),
            $setting->fromOwnerId,
            $setting->setHere
        );

        $ziel    = $this->gemerkterKnoten($subject->toNodeId);
        $vertrag = $ziel === null ? null : \Taxmod\Core\Model\NodeClass\Contracts::of($ziel->klasse);
        $options = [];

        foreach (Multiplicity::cases() as $one) {
            if ($vertrag !== null && ! $vertrag->allowsMultiplicity($one)) {
                continue;
            }

            // ⚠️ The **notation**, deliberately not translated — `0..1` is not English and
            // survives a locale change without a label.
            $options[$one->value] = $one->notation();
        }

        $renderer = $this->renderers->byName(ChoiceRenderer::NAME);

        return new RenderedSetting(
            EdgeColumn::MULTIPLICITY,
            SettingShape::OneOfFour,
            null,
            $setting,
            $renderer->render(
                $subject,
                new RenderContext(
                    purpose: $purpose,
                    value: $setting->value,
                    settings: [],
                    locale: $locale,
                    level: $level,
                    fieldName: $fieldPrefix === '' ? '' : $fieldPrefix . '[' . EdgeColumn::MULTIPLICITY . ']',
                    editable: $editable,
                    surroundings: new Surroundings(options: $options, mayBeNothing: false, formId: $formId)
                )
            ),
            $renderer->name(),
            $subjectType
        );
    }

    /**
     * Ein Schalter der Kante — heute `read_only` ([D-714](90-decision-log.md)) — als Schiebeschalter.
     *
     * ⚠️ *Eine Spalte, kein Schlüssel und keine Kante: die Angabe kommt aus {@see vonDenKanten()},
     * das Feld heisst wie die Spalte, und der Rand schreibt sie in die Spalte zurück
     * ({@see \Taxmod\WordPress\Admin\NodesScreen::saveField()}). Der Schalter schickt `0` oder `1`
     * ([D-370](90-decision-log.md)), also gibt es kein «nichts».*
     */
    private function drawEdgeSwitch(
        Relation $subject,
        string $column,
        ResolvedSetting $setting,
        Purpose $purpose,
        string $fieldPrefix,
        string $locale,
        Level $level,
        ?SimpleType $subjectType,
        string $formId,
    ): RenderedSetting {
        $renderer = $this->renderers->byName(ToggleRenderer::NAME);

        return new RenderedSetting(
            $column,
            SettingShape::Switch,
            SimpleType::Bool,
            $setting,
            $renderer->render(
                $subject,
                new RenderContext(
                    purpose: $purpose,
                    value: TypedValue::ofBool($setting->value->asBool()),
                    settings: [],
                    locale: $locale,
                    level: $level,
                    fieldName: $fieldPrefix === '' ? '' : $fieldPrefix . '[' . $column . ']',
                    type: SimpleType::Bool,
                    editable: true,
                    surroundings: new Surroundings(formId: $formId)
                )
            ),
            $renderer->name(),
            $subjectType
        );
    }

    /**
     * Which renderers a person may choose at this use site — the registry's second job (R14a).
     *
     * @return list<Renderer>
     */
    public function choicesFor(Relation $relation, ?Purpose $purpose = null): array
    {
        // ⚠️ *Gewählt wird aus den Kindern des **Ziels** — dorthin zeigt die Kante, und dort liegen
        // die Möglichkeiten.*
        $type = $this->typeAt($relation);

        // ⚠️ **Zeigt das Feld auf einen Knoten ohne Typ — eine Kategorie, eine Auswahl —, wird der Zielknoten
        // ausgelegt, also gelten seine Behälter** (D-749). *Sein Wort am 2026-09-12: «Klasse/Knoten Kategorie sollte
        // auch table, form, compact haben». Gemessen: die Auswahl am Feld `Address` war leer, weil Formular, Tabelle
        // und Compact nur einen Knoten annehmen und hier die Kante gefragt wurde.*
        $subject = $type === null ? ($this->gemerkterKnoten($relation->toNodeId) ?? $relation) : $relation;

        return $this->renderers->eligibleFor(
            $subject,
            $type,
            $purpose,
            $this->hatEtwasZurAuswahl($relation->toNodeId)
        );
    }

    /**
     * Ob dieser Knoten Kinder hat — die Menge, aus der eine Auswahlliste wählt.
     *
     * ⚠️ **Sein Befund am 2026-09-06:** *«aktuell werden die beiden chooser angeboten das kann aber
     * nicht richig sein weil der knoten keine kinder hat»* — gemessen an `Ampere`, einem Blatt unter
     * `Base units`.
     *
     * ⚠️ *Gefragt wird der Speicher und nicht ein Feld am Knoten: **Kinder sind kein Zustand, den
     * ein Knoten mit sich trägt**, sondern eine Beziehung. Wer sie am Exemplar ablesen wollte,
     * müsste sie beim Laden mitschleppen — und hätte sie in dem Augenblick falsch, in dem jemand
     * ein Kind anlegt.*
     */
    private function hatEtwasZurAuswahl(int $nodeId): bool
    {
        $knoten = $this->gemerkterKnoten($nodeId);

        return $knoten !== null && $this->nodes->childrenOf($knoten) !== [];
    }

    /**
     * The same question asked of a node — *what may this type be drawn by?*
     *
     * ⚠️ **This is what a person actually needs, and the owner said so plainly:** a renderer is
     * **chosen**, never typed. *There are only certain ones for the current purpose — and how
     * would the user know the name?* So the eligible set is the control, and the name never has to
     * be known. It holds for converters and validators in the same way (D-358).
     *
     * @return list<Renderer>
     */
    /**
     * Welche Renderer für **das** in Frage kommen, was hier gezeichnet wird.
     *
     * ⚠️ **Sein Befund am 2026-09-06, mit Bild:** *am Knoten `Ampere` bot die Renderer-Zeile
     * `chooser-dialog` und `chooser-inline` an. **Gemessen war der Gegenstand der Frage falsch:** die
     * Zeile fragte die **Einstellungskante** `renderer` — deren Ziel ist der Knoten `Renderer`, und
     * die Frage «was zeichnet einen Verweis auf einen Renderer» beantworten genau die zwei Chooser.
     * **Gefragt gehört, was `Ampere` zeichnet.***
     *
     * ⚠️ **Die Unterscheidung, auf die es ankommt:**
     * *eine **Einstellungskante** beschreibt nicht, was gezeichnet wird — sie hängt an dem, was
     * gezeichnet wird. Also ist der Gegenstand ihr **Besitzer**. Eine **Feldkante** dagegen ist die
     * Verwendungsstelle selbst; dort wird ihr Ziel gezeichnet, und danach fragt {@see self::choicesFor()}.*
     *
     * ⚠️ **Ohne Zweck gefragt, und das ist kein Versehen.** *Der Zweck des **Schirms** ist «bearbeiten»
     * — der Zweck der **Zeichnung** ist damit nicht festgelegt. Ein Konstantenknoten wie `Ampere` wird
     * angezeigt und nicht eingegeben; fragte man mit `Edit`, bliebe die Liste leer, und die Wahl, die
     * gilt, wäre nicht mehr sichtbar ([R33c](../../../docs/NewConcept/30-renderer.md)).*
     *
     * @return list<Renderer>
     */
    private function choicesForWhatIsDrawn(Node|Relation $subject): array
    {
        if ($subject instanceof Node) {
            return $this->choicesForNode($subject);
        }

        if (! $subject->isSetting()) {
            return $this->choicesFor($subject);
        }

        $besitzer = $this->gemerkterKnoten($subject->fromNodeId);

        return $besitzer === null ? [] : $this->choicesForNode($besitzer);
    }

    public function choicesForNode(Node $node, ?Purpose $purpose = null): array
    {
        return $this->renderers->eligibleFor(
            $node,
            $this->typeOfNode($node),
            $purpose,
            $this->nodes->childrenOf($node) !== []
        );
    }

    /**
     * Whether a renderer of this name exists — **not** whether it is the obvious choice.
     *
     * ⚠️ **The eligible set is guidance, not a fence** (D-360). The owner drew the line: *you
     * cannot turn a text into a binary number — well, you can, it just makes no sense, unless you
     * have a special use case.* [R14](30-renderer.md#r12r17) puts the type declaration behind the
     * **offer**, and reading it as a prohibition forecloses the special case for everybody in
     * order to prevent a mistake nobody has made yet.
     */

    /**
     * Das ganze Angebot eines Auswahlfeldes, unverengt — damit der Rand «alle gesetzt» erkennen kann.
     *
     * @return array<int, string> Knoten-Id => Name
     */
    public function offeredFor(Relation $useSite): array
    {
        return $this->offeredUnder([$useSite->toNodeId])[$useSite->toNodeId] ?? [];
    }

    /**
     * Das Angebot je Auswahlfeld eines Satzes, **verengt** — so, wie der Abstieg es dem Wähler gibt (D-697).
     *
     * @param  list<Relation>                 $relations
     * @param  array<int, TypedValue>         $values  Die Werte des Satzes, je Kante — sie entscheiden über die Geschwister.
     * @return array<int, array<int, string>> Kanten-Id => (Knoten-Id => Name)
     */
    public function offerIn(array $relations, array $values, int $forNode = 0): array
    {
        return $this->optionsFor($relations);
    }

    public function knowsRenderer(string $name): bool
    {
        return $this->renderers->knows($name);
    }

    /**
     * Welcher Renderer an diesem Knoten **jetzt** gilt.
     *
     * ⚠️ **Damit eine Auswahl zeigen kann, was gesetzt ist.** *Eine Auswahlliste ohne Vorauswahl ist
     * keine Auskunft, sondern eine Falle: sie zeigt immer den ersten Eintrag, und der nächste Klick
     * schreibt ihn — **auch wenn niemand ihn wollte**.*
     *
     * ⚠️ *Über {@see self::withModelValues()}, also einschliesslich dessen, was im Datensatz steht.
     * `valueOfType()` tut das an dieser Stelle noch nicht und liest nur die alte Tabelle — notiert, nicht
     * hier mitgeändert.*
     */
    public function rendererNameFor(Node $node, Purpose $purpose = Purpose::Edit): ?string
    {
        $settings = $this->withModelValues([], $node);

        return $this->renderers->chosenFor($node, $settings, $purpose, $this->typeOfNode($node))?->name();
    }

    /**
     * The simple type a node **is**, rather than the one an attribute points at.
     *
     * ⚠️ *It used to load every ancestor to read their names. Since the binding is by id
     * ([D-510](../../../docs/NewConcept/90-decision-log.md)) the ids off the node's own path are
     * enough, and the query is gone with the names.*
     */
    public function typeOfNode(Node $node): ?SimpleType
    {
        return $this->typeOf($node);
    }

    /**
     * The simple type behind each attribute's target, keyed by relation id.
     *
     * ⚠️ **A subtype of a type is still that type.** A node `Description` under `text` has no
     * `SimpleType` of its own name and stores exactly what a text stores — so the nearest ancestor
     * that **is** one answers, walked from the node upwards, because the closest statement wins
     * everywhere else in this model too.
     *
     * ⚠️ **Only inside `Data Types`.** A node called `text` sitting under `Model` is somebody's
     * own thing that happens to share a word, and reading a type off its name would be exactly
     * the special-casing-by-name the code standard forbids.
     *
     * ⚠️ *The ancestors are no longer read. They were loaded only to have names to compare, and
     * since the binding is by id ([D-510](../../../docs/NewConcept/90-decision-log.md)) the ids a
     * node's path already carries answer the same question with one query fewer.*
     *
     * @param  list<Relation> $relations
     * @return array<int, SimpleType|null>
     */
    private function typesOf(array $relations): array
    {
        $targets = $this->gemerkteKnoten(array_map(static fn (Relation $e): int => $e->toNodeId, $relations));

        $types = [];
        $offen = [];

        foreach ($relations as $relation) {
            $target           = $targets[$relation->toNodeId] ?? null;
            $types[$relation->id] = $target === null ? null : $this->typeOf($target);

            if ($target !== null && $types[$relation->id] === null) {
                $offen[$relation->id] = $target->id;
            }
        }

        // ⚠️ **[D-540](../../../docs/NewConcept/90-decision-log.md), und die Regel ist seine:** *ein
        // Feld ist eine **Auswahl**, wenn sein Ziel sichtbare, unmarkierte Kinder hat — sonst eine
        // Eingabe. **Der Zweig entscheidet das nicht.***
        //
        // ⚠️ **Erst der Typ, dann die Kinder, und die Reihenfolge trägt Gewicht.** *Gemessen: `Boolean`
        // hat ein Kind. Fragte man zuerst nach Kindern, würde jede `Boolean`-Einstellung zur Auswahl
        // zwischen einem einzigen Eintrag statt zum Schalter, den sie ist. **Ein Ziel mit eigenem Typ
        // ist fertig beantwortet; die Kinderfrage gilt nur für die, die keinen haben.***
        //
        // ⚠️ *In einer Abfrage für alle offenen Ziele zusammen (`CD-7`), nicht einer je Zeile.*
        if ($offen !== []) {
            $kinder = $this->gemerkteSichtbareKinder(array_values(array_unique($offen)));
            $teile  = $this->compositionTargetsWithOwnFields($relations, $offen, $kinder);

            foreach ($offen as $relationId => $targetId) {
                // ⚠️ *D-541: «hat es eigene Felder, braucht er einen Teil; hat es nur Kinder, wählt man eines aus.» Seit Schritt 4 hat
                // «Einheitenwert» Kinder (D-1559), und jede Polzahl wurde eine Auswahl aus «Frequenz, Länge …» — sein Befund 21.11. 17:08.*
                if (($kinder[$targetId] ?? []) !== [] && ! isset($teile[$relationId])) {
                    $types[$relationId] = SimpleType::NodeRef;
                    unset($offen[$relationId]);
                }
            }
        }

        // ⚠️ **Ein Ziel im Ast `Settings` ohne eigene Felder ist ein Verweis — auch mit **null** Kindern.**
        //
        // ⚠️ *Der Eigentümer: «`validator` müsste eigentlich Select-Feld sein, `choice_renderer`,
        // ausgegraut, weil aktuell kein Validator existiert.» Und es braucht keine neue Regel:
        // [D-541](../../../docs/NewConcept/90-decision-log.md) sagt es wörtlich — «hat es eigene Felder,
        // braucht er einen Teil; **hat es nur Kinder, wählt man eines aus**». `Validator` hat weder, also
        // ist es der Wahlfall mit **keinem** Ausgang, und [R28](../../../docs/NewConcept/30-renderer.md#r28r32--the-rule-complete)
        // sagt, was dann gilt: **gesperrt und markiert.***
        //
        // ⚠️ **Die Kinderregel allein konnte das nicht sehen**: sie fragt «hat das Ziel Kinder», und null
        // Kinder heisst dort «keine Auswahl» — was als **Eingabefeld** endete. *Ein Textfeld für einen
        // Validator ist die Einladung, einen Namen hinzuschreiben, den niemand kennt.*
        //
        // ⚠️ **Nur im Ast `Settings`, und das ist Absicht.** *Ein Ziel im Ast `Model` ist ein Verweis auf
        // einen **Datensatz** und will den Zusammenfassungs-Renderer ([D-106](../../../docs/NewConcept/90-decision-log.md));
        // es hier zum Knotenverweis zu machen wäre ein Verweis auf die falsche Art Sache. Gemessen ändert
        // die Regel genau **eine** Kante: `validator`.*
        //
        // ⚠️ *In **einer** Abfrage für alle offenen Ziele (`CD-7`) — die Felder eines Ziels sind Kanten,
        // und `fieldRelationsOf()` nimmt eine Liste.*
        if ($offen !== [] && $this->relations !== null) {
            $mitFeldern = [];

            foreach ($this->relations->fieldRelationsOf(array_values(array_unique($offen))) as $eine) {
                $mitFeldern[$eine->fromNodeId] = true;
            }

            foreach ($offen as $relationId => $targetId) {
                $ziel = $targets[$targetId] ?? null;

                if ($ziel === null || isset($mitFeldern[$targetId])) {
                    continue;
                }

            }
        }

        return $types;
    }

    /**
     * The compositions among the open ones whose target has children and declares fields of its own: a part, not a choice
     * ([D-541](../../../docs/NewConcept/90-decision-log.md)). One read for all (`CD-7`).
     *
     * @param  list<Relation>         $relations
     * @param  array<int, int>        $offen     relation id => target id
     * @param  array<int, list<Node>> $kinder    target id => visible children
     * @return array<int, true>       by relation id
     */
    private function compositionTargetsWithOwnFields(array $relations, array $offen, array $kinder): array
    {
        $gefragt = [];

        foreach ($relations as $relation) {
            if (isset($offen[$relation->id]) && $relation->kind === RelationKind::Composition && ($kinder[$relation->toNodeId] ?? []) !== []) {
                $gefragt[$relation->id] = $relation->toNodeId;
            }
        }

        if ($gefragt === [] || $this->relations === null) {
            return [];
        }

        // ⚠️ *Geerbte Felder zählen mit: ein Kind-Datenelement wie «Polzahl» (D-1559) erklärt keine eigenen, es erbt wert/prefix/einheit
        // von «Einheitenwert». Die Vererbung endet an der Astwurzel (inheritanceOwnersOf).*
        $besitzer = [];

        foreach ($this->gemerkteKnoten(array_values(array_unique($gefragt))) as $ziel) {
            $besitzer[$ziel->id] = $this->framework->inheritanceOwnersOf($ziel);
        }

        $erklaerend = [];

        foreach ($besitzer === [] ? [] : $this->relations->fieldRelationsOf(array_values(array_unique(array_merge(...array_values($besitzer))))) as $feld) {
            if (! $feld->isSetting()) {
                $erklaerend[$feld->fromNodeId] = true;
            }
        }

        $mitFeldern = [];

        foreach ($besitzer as $zielId => $reihe) {
            if (array_filter($reihe, static fn (int $id): bool => isset($erklaerend[$id])) !== []) {
                $mitFeldern[$zielId] = true;
            }
        }

        return array_map(static fn (): bool => true, array_filter($gefragt, static fn (int $ziel): bool => isset($mitFeldern[$ziel])));
    }

    /**
     * Woraus eine Auswahl besteht — je Kante die Kinder ihres Ziels.
     *
     * ⚠️ **Dieselbe Frage wie in {@see typesOf()}, mit derselben Antwort.** *[D-540](../../../docs/NewConcept/90-decision-log.md)
     * sagt beides in einem Satz: dass es eine Auswahl **ist** und woraus sie **besteht**, hängt an den
     * sichtbaren Kindern des Ziels. Deshalb ein Leser für beides.*
     *
     * ⚠️ **Auch für ein Ziel mit eigenem Typ, wenn es Kinder hat** — *und das ist nicht dasselbe wie
     * oben: `Boolean` bekommt seinen Schalter, weil der **Typ** zuerst gefragt wird; hier zählt nur,
     * ob es etwas zu wählen gibt. Die Zeile bekommt am Ende genau eines von beidem, und diese Methode
     * entscheidet es nicht.*
     *
     * ⚠️ *Nicht `choicesFor()` — den Namen trägt schon eine andere Frage: **welche Renderer** an einer
     * Verwendungsstelle wählbar sind (`R14a`). Zwei Fragen, ein Wort, und beim Lesen fällt es nicht
     * auf; deshalb heisst diese nach dem, was sie füllt ({@see Surroundings::$options}).*
     *
     * @param  list<Relation>                 $relations
     * @return array<int, array<int, string>> Kanten-Id => (Knoten-Id => Name)
     */
    /**
     * Wie tief der Abstieg geht.
     *
     * ⚠️ *`Kontakt → Adresse → Text` braucht zwei Stufen; die dritte ist Luft. **Eine Bremse muss es
     * geben**: ein Feld kann auf einen Knoten zeigen, dessen Feld wieder hierher zeigt, und dann liefe
     * der Gang endlos. Tiefer wird nicht abgebrochen, sondern der gewöhnliche Renderer genommen — dann
     * bleibt sichtbar, dass dort etwas ist.*
     */
    private const TIEFSTENS = 3;

    /** Ab so vielen Sätzen unter dem Ziel sucht ein Auswahlfeld, statt alle zu laden ([D-1587](../../../docs/NewConcept/90-decision-log.md)). */
    public const SUCHEN_AB = 500;

    /** Längster Text, der noch in den Suchtext einer Satzauswahl kommt ([D-877](../../../docs/NewConcept/90-decision-log.md)). */
    private const SUCHTEXT_HOECHSTENS = 120;

    /**
     * Unter diesem Namen kommen die Werte eines **Teils** zurück — `taxmod_part[<Satz-Id>][<Kanten-Id>]`.
     *
     * ⚠️ **Die Satz-Id ist die Adresse, und das ist seine Lehre von heute Abend.** *Zweimal hat er mich
     * gestossen — «warum wieder path? verstehe ich nicht» und «arbeitest auf einmal mit Pfaden anstatt
     * mit den Ids, die wir haben» — und beim dritten Mal, als es dastand: «siehst du, Satz-Id».*
     *
     * ⚠️ *Sie ist eindeutig, wo eine Kette es nicht wäre: bei mehreren Teilen
     * ([D-548](../../../docs/NewConcept/90-decision-log.md)) tragen alle **dieselben** Kanten, und nur
     * der Satz unterscheidet sie.*
     */
    public const PART_FIELD = 'taxmod_part';

    /**
     * Alle Feldkanten, die der Abstieg brauchen wird — **eine Abfrage je Stufe**.
     *
     * ⚠️ **[D-159](../../../docs/NewConcept/90-decision-log.md), und der Satz gilt wörtlich:** *«the
     * descent has two inputs, both loaded before it starts … a descent that fetches per relation is N+1 by
     * construction».*
     *
     * ⚠️ *Deshalb wird je **Stufe** geladen und nicht je Feld: `fieldRelationsOf()` nimmt eine Liste von
     * Besitzern, also kostet eine Ebene eine Abfrage, gleich wie breit sie ist. Drei Stufen sind drei
     * Abfragen.*
     *
     * ```mermaid
     * flowchart LR
     *   A["Kanten der Stufe 0"] --> B["ihre Ziele"]
     *   B --> C["eine Abfrage: Feldkanten aller Ziele"]
     *   C --> D["deren Ziele … bis TIEFSTENS"]
     * ```
     *
     * @param  list<Relation>            $relations
     * @return array<int, list<Relation>> Knoten-Id => seine Feldkanten
     */
    private function subgraph(array $relations, int $tiefstens): array
    {
        if ($this->relations === null) {
            return [];
        }

        $unterbau = [];
        $offen    = array_values(array_unique(array_map(static fn (Relation $e): int => $e->toNodeId, $relations)));

        for ($stufe = 0; $stufe < $tiefstens && $offen !== []; $stufe++) {
            // ⚠️ *Nur Ziele, die überhaupt eigene Felder haben könnten — ein `Text` hat keine, und ihn
            // zu fragen wäre eine Abfrage für eine Antwort, die schon feststeht.*
            //
            // ⚠️ **Und die Ausnahmeliste sagt, wer **keine** hat, nicht wer welche hat.** *Mein erster
            // Entwurf fragte nur `Compositions` — und `DisplayOption` liegt seit
            // [D-541](../../../docs/NewConcept/90-decision-log.md) unter **`Settings`**. **Damit blieb
            // genau die Zeile leer, um die es ging**: der Eigentümer sah eine Wertspalte ohne Wert.
            // Eine Liste der erlaubten Äste ist eine Liste, die beim nächsten Zweig wieder falsch ist.*
            $knoten = $this->gemerkteKnoten($offen);
            $fragen = [];

            foreach ($offen as $id) {
                $ziel = $knoten[$id] ?? null;

                if ($ziel === null || isset($unterbau[$id])) {
                    continue;
                }

                $ast = $this->framework->branchOf($ziel);

                if ($ast === Branch::DataTypes || $ast === Branch::Constants || $ast === null) {
                    continue;
                }

                $fragen[] = $id;
            }

            if ($fragen === []) {
                break;
            }

            $weiter = [];
            // ⚠️ *Ein Kind-Datenelement (D-1559) erklärt keine eigenen Felder; es erbt wert/prefix/einheit von den Einheitenwert-Vorfahren.
            // Ohne sie fehlte «Stärke» im Bearbeiten ganz (Live-Check 7, 21.11.). Nur die Einheitenwert-Kette, wie SettingsResolver.*
            $erbt = $this->unitValueAncestorsOf(array_values(array_filter(array_map(static fn (int $id): ?Node => $knoten[$id] ?? null, $fragen))));
            $vonVorfahren = [];

            foreach ($this->relations->fieldRelationsOf(array_values(array_unique(array_merge($fragen, ...array_values($erbt ?: [[]]))))) as $kante) {
                if (in_array($kante->fromNodeId, $fragen, true)) {
                    $unterbau[$kante->fromNodeId][] = $kante;
                    $weiter[]                       = $kante->toNodeId;
                }

                $vonVorfahren[$kante->fromNodeId][] = $kante;
            }

            foreach ($erbt as $id => $vorfahren) {
                $geerbt = [];

                foreach ($vorfahren as $vorfahr) {
                    foreach ($vonVorfahren[$vorfahr] ?? [] as $kante) {
                        $geerbt[] = $kante;
                        $weiter[] = $kante->toNodeId;
                    }
                }

                $unterbau[$id] = [...$geerbt, ...($unterbau[$id] ?? [])];
            }

            // ⚠️ *Ein Besitzer ohne Kanten bekommt einen leeren Eintrag — sonst würde die nächste Runde
            // ihn wieder fragen, und das wäre die Abfrage je Feld, die vermieden werden soll.*
            foreach ($fragen as $id) {
                $unterbau[$id] ??= [];
            }

            $offen = array_values(array_unique($weiter));
        }

        return $unterbau;
    }

    /**
     * For each unit-value node among these, its unit-value ancestors from the top down (D-1559) — the chain whose fields it inherits.
     * One read for all ancestors (`CD-7`).
     *
     * @param  list<Node>            $nodes
     * @return array<int, list<int>> node id => ancestor ids; only nodes that have such ancestors
     */
    private function unitValueAncestorsOf(array $nodes): array
    {
        $ketten = [];

        foreach ($nodes as $node) {
            if ($node->klasse === \Taxmod\Core\Model\NodeClass\UnitValue::class) {
                $ketten[$node->id] = array_values(array_filter($this->framework->inheritanceOwnersOf($node), static fn (int $id): bool => $id !== $node->id));
            }
        }

        if ($ketten === []) {
            return [];
        }

        $vorfahren = $this->gemerkteKnoten(array_values(array_unique(array_merge(...array_values($ketten)))));
        $aus       = [];

        foreach ($ketten as $id => $kette) {
            $wert = array_values(array_filter($kette, static fn (int $a): bool => ($vorfahren[$a] ?? null)?->klasse === \Taxmod\Core\Model\NodeClass\UnitValue::class));

            if ($wert !== []) {
                $aus[$id] = $wert;
            }
        }

        return $aus;
    }

    /**
     * Ein **mehrfaches** Feld als geordnete Liste ([D-842](../../../docs/NewConcept/90-decision-log.md), Gestalt nach
     * [D-794](../../../docs/NewConcept/90-decision-log.md)/[D-799](../../../docs/NewConcept/90-decision-log.md)) — je Wert eine Zeile mit
     * Pfeilen und Mülleimer, darunter die Eingabe für den nächsten mit «+».
     *
     * ⚠️ *Sein Wort: «wir haben grundsätzlich schon eine darstellungsform für multiple ordered lists mit aktivierung die sollten wir auch
     * für den renderer verwenden» — also dieselben Klassen wie die Schalterliste der Einstellungen, damit Bild und Skript dieselben sind.*
     *
     * ⚠️ *Die Reihenfolge ist die der Zeilen: die Adresse lautet `…[<Kante>][values][]`, und der Rand liest sie in der Reihenfolge, in der
     * die Maske sie schickt. Ein Haken zum Abschalten gibt es hier nicht — ein Wert steht oder steht nicht.*
     */
    private function valueListBelow(
        Relation $relation,
        RenderContext $context,
        Purpose $purpose,
        string $fieldPrefix,
        string $formId,
        bool $editable,
        int $recordId,
        /** @var array<int, string> Satz-Id ⇒ Wort, für die Sätze eines mehrfachen Verweises (D-859). */
        array $woerter = []
    ): ?array {
        if ($recordId === 0 || $relation->isSetting() || ! $relation->multiplicity->allowsMany() || $this->records === null) {
            return null;
        }

        $werte = [];

        foreach ($this->werteJeSatz($recordId) as $zeile) {
            if ($zeile->relationId === $relation->id && ! $zeile->value->isNothing()) {
                $werte[] = $zeile->value;
            }
        }

        // Grundlast 30.12. (Earth, material 46750 with 13 pictures): the list's pictures were asked one by one, so the library passed its
        // SINGLE_READS and read every media id of the model (`LIKE 'media:%'` over all value rows, 146 ms Earth). One question for the list.
        $this->primeMedia($werte, 0);

        // Stefan 22.12. («versandart + macht nix»): a record chooser whose target holds no record yet still has its record tree (the
        // branch where one is created); without it the list fell back to a free text field whose «+» added nothing.
        $verweise = $woerter !== [] || $context->surroundings->options !== [] || $context->surroundings->recordTree !== []
            || array_filter($werte, static fn (TypedValue $w): bool => $w->referenceSpace === ReferenceSpace::Record) !== [];

        // ⚠️ **Angezeigt stehen alle Werte** ([D-859](../../../docs/NewConcept/90-decision-log.md)) — sein Befund: beim IV 386 stand nur eine
        // CPU, obwohl zwei eingetragen sind. *Ein Satzverweis ist ein Link auf seinen Satz (D-852).*
        if ($purpose === Purpose::Display) {
            // ⚠️ *Mehrere Medien — «Bilder», «Quellen» — jedes für sich (D-865): gemessen stand sonst «media:15685, media:15686, …» als
            // ein einziger Link da, weil der alte Weg die Werte mit Komma zu einem verklebt. Bilder nebeneinander, Dateien untereinander.*
            if ($werte !== [] && $this->typeAt($relation) === SimpleType::Media && $this->inSatztabelle) {
                // ⚠️ **In der Tabelle nur die Anzahl** ([D-878](../../../docs/NewConcept/90-decision-log.md)) — sein Wort: *«records titelbild
                // anzuzeigen ist ganz nett, die andern stören aber eher also nur anzahl zeigen»*. Ein einzelnes Medium (Titelbild) bleibt Bild.*
                // ⚠️ **Das erste Bild ist das Titelbild** ([D-1205](../../../docs/NewConcept/90-decision-log.md)) — sein Wort: *«bei eBay ist
                // es ja so, dass die Bilder alle in einen Haufen sind, nur eins ist als Titelbild markiert»*. Es steht vor der Anzahl.*
                $titel = null;

                foreach ($werte as $wert) {
                    $adresse = trim((string) $wert->text);

                    if (\Taxmod\Core\Renderer\MediaRenderer::fileOf($adresse, $this->media)?->isImage() === true) {
                        $titel = \Taxmod\Core\Renderer\MediaRenderer::linkTo($adresse, '', $this->mediaOpensNewTab([$relation], $relation->id), $this->media);
                        break;
                    }
                }

                return ['renderer' => \Taxmod\Core\Renderer\MediaRenderer::NAME, 'rows' => [], 'rowActs' => [], 'after' => null, 'result' => RenderResult::described(
                    new \Taxmod\Core\Description\ShownList([], true, $titel === null ? [] : [$titel], count($werte))
                )];
            }

            if ($werte !== [] && $this->typeAt($relation) === SimpleType::Media) {
                $neuerTab = $this->mediaOpensNewTab([$relation], $relation->id);
                $bilder   = [];
                $dateien  = [];

                foreach ($werte as $wert) {
                    $adresse = trim((string) $wert->text);
                    $link    = \Taxmod\Core\Renderer\MediaRenderer::linkTo($adresse, '', $neuerTab, $this->media);

                    if (\Taxmod\Core\Renderer\MediaRenderer::fileOf($adresse, $this->media)?->isImage() === true) {
                        $bilder[] = $link;
                    } else {
                        $dateien[] = $link;
                    }
                }

                return ['renderer' => \Taxmod\Core\Renderer\MediaRenderer::NAME, 'rows' => [], 'rowActs' => [], 'after' => null, 'result' => RenderResult::described(new \Taxmod\Core\Description\ShownList($dateien, true, $bilder))];
            }

            // ⚠️ **Auch mehrere Konstanten stehen alle da** (D-900) — *gemessen am 2026-09-21 an der Netzwerkkarte #37641: drei
            // Herkunftsarten gespeichert, in der Zelle stand nur «Vermutung». Beim Anzeigen gibt es kein Angebot, also galt ein Verweis
            // auf Knoten nicht als Liste, und die Zelle fiel auf den Einzelwert zurück. Die Namen kommen wie im Wähler aus den Labels.*
            $aufKnoten = array_values(array_filter(
                $werte,
                static fn (TypedValue $w): bool => $w->referenceSpace === ReferenceSpace::Node && $w->reference !== null
            ));

            if ($woerter === [] && count($aufKnoten) > 1) {
                $knoten = $this->gemerkteKnoten(array_map(static fn (TypedValue $w): int => (int) $w->reference, $aufKnoten));
                $namen  = $this->labels?->forNodes(array_values($knoten), SeededRole::Select, $context->locale) ?? [];

                return ['renderer' => SummaryRenderer::NAME, 'rows' => [], 'rowActs' => [], 'after' => null, 'result' => RenderResult::described(new \Taxmod\Core\Description\ShownList(array_map(
                    static fn (TypedValue $w): \Taxmod\Core\Description\ShownValue => new \Taxmod\Core\Description\ShownValue($namen[(int) $w->reference] ?? $knoten[(int) $w->reference]->name ?? '#' . (int) $w->reference, \Taxmod\Core\Description\ValueKind::Record),
                    $aufKnoten
                )))];
            }

            if ($werte === [] || ! $verweise) {
                return null;
            }

            $teile    = [];
            $adressen = $this->adressenVon(array_values(array_filter(array_map(
                static fn (TypedValue $w): int => $w->referenceSpace === ReferenceSpace::Record ? (int) $w->reference : 0,
                $werte
            ))));

            $farben = $this->farbwerteDerSaetze(array_values(array_filter(array_map(
                static fn (TypedValue $w): int => $w->referenceSpace === ReferenceSpace::Record ? (int) $w->reference : 0,
                $werte
            ))));

            foreach ($werte as $wert) {
                $roh  = $woerter[(int) $wert->reference] ?? '#' . (int) $wert->reference;

                // *Trägt der Satz eine Adresse, führt der Verweis dorthin (D-955).*
                if (isset($adressen[(int) $wert->reference])) {
                    $teile[] = \Taxmod\Core\Renderer\MediaRenderer::linkTo($adressen[(int) $wert->reference], $roh, true, $this->media);

                    continue;
                }

                $ziel = $this->recordLink === null || $wert->reference === null ? '' : ($this->recordLink)($wert->reference, $relation->toNodeId, $this->readNodeOf($wert->reference));
                $teile[] = new \Taxmod\Core\Description\ShownValue($roh, \Taxmod\Core\Description\ValueKind::Record, $ziel, $farben[(int) $wert->reference] ?? '');
            }

            return ['renderer' => SummaryRenderer::NAME, 'rows' => [], 'rowActs' => [], 'after' => null, 'result' => RenderResult::described(new \Taxmod\Core\Description\ShownList($teile))];
        }

        if ($purpose !== Purpose::Edit || ! $editable || $fieldPrefix === '') {
            return null;
        }

        // ⚠️ **Mehrfache Verweise als Zeilen wie die Teile** ([D-859](../../../docs/NewConcept/90-decision-log.md)) — sein Wort: *«ja bitte folge
        // deinen vorschlag für mehrfach verweise»*. Je Wert eine Zeile mit dem Auswahlfeld, dahinter «+» (eine leere Zeile darunter) und
        // der Mülleimer; ohne Wert eine leere Zeile. Gespeichert wird in der Reihenfolge der Zeilen.
        if ($verweise) {
            return $this->referenceRows($relation, $context, $fieldPrefix, $formId, $recordId, $werte, $woerter);
        }

        $name    = $fieldPrefix . '[' . $relation->id . '][values][]';
        $angebot = $context->surroundings->options;
        $medium  = $this->typeAt($relation) === SimpleType::Media;
        $bibliothek = $this->media;
        $wortVon    = static function (TypedValue $wert) use ($angebot, $medium, $bibliothek): string {
            if ($wert->reference !== null) {
                return (string) ($angebot[$wert->reference] ?? '#' . $wert->reference);
            }

            // *Ein Medium heisst wie seine Datei (D-846), nicht wie seine Adresse.*
            return $medium ? \Taxmod\Core\Renderer\MediaRenderer::describe((string) $wert->rawValue(), $bibliothek) : (string) $wert->rawValue();
        };

        $glieder = array_map(static fn (TypedValue $wert): array => ['value' => (string) ($wert->reference ?? $wert->rawValue()), 'word' => $wortVon($wert)], $werte);
        $genommen = array_map(static fn (TypedValue $wert): string => (string) ($wert->reference ?? $wert->rawValue()), $werte);

        // ⚠️ *Eine eindeutige Kante bietet nicht an, was schon ein anderer Satz hält (D-838) — sein Befund: «zusätzliche pcb [speichert] nicht».
        // Die Platine gehört einem Projekt; angeboten und dann beim Speichern abgewiesen war sie eine Falle.*
        $waehlt = $angebot !== [];

        if ($relation->unique && $angebot !== [] && $this->records !== null) {
            foreach ($this->records->recordRefsHeldAt($relation->id) as $satz => $halter) {
                if ($halter !== $recordId) {
                    unset($angebot[$satz]);
                }
            }
        }

        // *Ein Verweis wählt aus dem Angebot; gewählte Sätze stehen nicht noch einmal darin.*
        $frei = array_filter($angebot, static fn ($wort, $id): bool => ! in_array((string) $id, $genommen, true), ARRAY_FILTER_USE_BOTH);

        // ⚠️ *Bleibt nichts zu wählen, sind Auswahl und «+» ausgegraut — sein Wort: «eine leere auswahl müssen wir denke ich nicht anzeigen
        // bzw ausgrauen» — und das ist die bestehende Regel: D-380 «select fields always greyed out when there is no entry», D-370 eine unmögliche
        // Handlung ist ausgegraut, nicht weg. Hier von Hand gebaut, weil die Liste nicht durch den ChoiceRenderer geht; ein gesperrtes Feld wird nicht geschickt.*
        // *Das eine Auswahlfeld (Choosing) — ohne freie Wahl gesperrt und ausgegraut, der «+» mit. Alles andere wird geschrieben: ein Feld für
        // den nächsten Wert, in der Gestalt seines Typs.* ⚠️ *Ein mehrfaches Medienfeld bekommt dieselben Knöpfe wie ein einfaches (D-858):
        // Mediathek und Linkdialog füllen das Feld für den nächsten Wert. Eine Bildliste trägt die Marke, an der der Rand «Als Titelbild»
        // anbietet (D-1205): das erste Bild ist das Titelbild.*
        $kette = new \Taxmod\Core\Description\ValueChain(
            $name,
            $formId,
            $medium,
            $glieder,
            $waehlt ? Choosing::offer($name, array_map('strval', $frei), null, true, $formId, ChoicePurpose::ValueCandidate) : null,
            ! $waehlt && $medium ? \Taxmod\Core\Renderer\MediaRenderer::buttonsFor('', '', $this->dialogWords, true) : null,
            $waehlt ? AddChosen::beside($frei, $relation->name) : AddChosen::beside(['x' => ''], $relation->name),
        );

        return [
            'renderer' => $context->surroundings->options !== [] ? SummaryRenderer::NAME : 'field',
            // *Keine Zeilen für den Behälter: die Liste ist ein Bedienelement wie jedes andere und steht bei den einfachen Feldern.*
            'rows'     => [],
            'rowActs'  => [],
            'after'    => null,
            'result'   => RenderResult::described($kette),
        ];
    }

    /**
     * Die Zeilen eines mehrfachen Verweises beim Bearbeiten ([D-859](../../../docs/NewConcept/90-decision-log.md)).
     *
     * @param list<TypedValue>   $werte
     * @param array<int, string> $woerter
     * @return array{renderer: string, rows: list<mixed>, rowActs: list<string>, after: string, result: RenderResult}
     */
    private function referenceRows(Relation $relation, RenderContext $context, string $fieldPrefix, string $formId, int $recordId, array $werte, array $woerter): array
    {
        $name    = $fieldPrefix . '[' . $relation->id . '][values][]';
        $angebot = array_map('strval', $context->surroundings->options);

        // *Eine eindeutige Kante bietet nicht an, was ein anderer Satz hält (D-838).*
        if ($relation->unique && $angebot !== [] && $this->records !== null) {
            foreach ($this->records->recordRefsHeldAt($relation->id) as $satz => $halter) {
                if ($halter !== $recordId) {
                    unset($angebot[$satz]);
                }
            }
        }

        // Stefan 22.12. («Ich kann keine Versandart wählen», «Plus legt nur eine neue Zeile an»): with no record to choose and none held,
        // the field says so and leads to where one is made — no grey empty line whose «+» only adds another one.
        if ($angebot === [] && $werte === [] && $this->noneYetWord !== '') {
            return [
                'renderer' => SummaryRenderer::NAME,
                'rows'     => [],
                'rowActs'  => [],
                'after'    => null,
                'result'   => RenderResult::described(new \Taxmod\Core\Description\ReferenceList(
                    $name,
                    $formId,
                    [],
                    '',
                    '',
                    null,
                    $relation->name,
                    noneYet: sprintf($this->noneYetWord, $relation->name),
                    createAt: $this->newRecordUrl === null ? '' : ($this->newRecordUrl)($relation->toNodeId),
                    createWord: $this->newRecordWord,
                )),
            ];
        }

        $zeilen = [];
        $farben = $this->farbwerteDerSaetze(array_merge(array_map('intval', array_keys($angebot)), array_map(static fn (TypedValue $w): int => (int) $w->reference, $werte)));

        foreach ($werte === [] ? [null] : $werte as $wert) {
            $jetzt    = $wert?->reference;
            $optionen = $angebot;

            if ($jetzt !== null && ! isset($optionen[$jetzt])) {
                $optionen = [$jetzt => (string) ($woerter[$jetzt] ?? '#' . $jetzt)] + $optionen;
            }

            $zeilen[] = Choosing::offer($name, $optionen, $jetzt === null ? null : (string) $jetzt, true, $formId, ChoicePurpose::ReferenceRow, swatches: $farben);
        }

        // ⚠️ **Suchen und Baum auch hier** ([D-1078](../../../docs/NewConcept/90-decision-log.md)) — *derselbe Satzdialog wie bei der Einzelwahl
        // (D-791, D-805), je Satz ein Haken; «OK» setzt die Haken als Zeilen ein. Die Haken tragen keinen Namen: geschickt werden nur die Zeilen.*
        $baum    = $context->surroundings->recordTree;
        $knopf   = static fn (string $wert, bool $an, string $wort, string $suche = '', bool $passt = false): \Taxmod\Core\Description\RecordChoice => \Taxmod\Core\Description\RecordChoice::forRows($wert, $wort, $suche, $passt);
        $liste   = new \Taxmod\Core\Description\ReferenceList(
            $name,
            $formId,
            $zeilen,
            (string) ($this->partActs['insert'] ?? ''),
            (string) ($this->partActs['remove'] ?? ''),
            $baum === [] ? null : SummaryRenderer::browserBody($baum, $knopf, null, [], $this->dialogWords),
            $relation->name,
            (string) ($this->dialogWords['search'] ?? ''),
            (string) ($this->dialogWords['ok'] ?? 'OK'),
            (string) ($this->dialogWords['cancel'] ?? ''),
        );

        return [
            'renderer' => SummaryRenderer::NAME,
            'rows'     => [],
            'rowActs'  => [],
            'after'    => null,
            'result'   => RenderResult::described($liste),
        ];
    }

    /** Der Teil und dahinter, was eine Zeile hinzufügt (D-758) — ein Ergebnis, mit den Kanten und der Bedingung des Teils. */
    private function mitDanach(RenderResult $teil, \Taxmod\Core\Description\PartAdd $danach): RenderResult
    {
        $beide = RenderResult::described(new \Taxmod\Core\Description\Sequence($teil->piece(), $danach));

        return $teil->showing($beide->piece());
    }

    /** @var array<int, list<\Taxmod\Core\Model\RelationRecord>> Die Werte eines Satzes, einmal je Zeichenlauf gelesen (`CD-7`). */
    private array $werteJeSatzGelesen = [];

    /** Ob gerade die Zeilen einer Satztabelle gezeichnet werden (D-878). */
    private bool $inSatztabelle = false;

    /**
     * Grundlast 29.12. (Prüftor, Earth 39279): the media files these fields show, asked of the library in one call before the fields
     * are drawn — each media field then answers from what the library knows, instead of one read per picture. Only values already
     * at hand: the record's rows only where this drawing has read them anyway.
     *
     * @param array<int, mixed> $values
     */
    private function primeMedia(array $values, int $recordId): void
    {
        if ($this->media === null) {
            return;
        }

        $ids = [];

        foreach ([...array_values($values), ...array_map(static fn (\Taxmod\Core\Model\RelationRecord $row): TypedValue => $row->value, $this->werteJeSatzGelesen[$recordId] ?? [])] as $value) {
            foreach (is_array($value) ? $value : [$value] as $one) {
                $id = $one instanceof TypedValue && is_string($one->text) ? \Taxmod\Core\Model\Type\MediaType::libraryIdOf($one->text) : null;

                if ($id !== null) {
                    $ids[$id] = true;
                }
            }
        }

        if (count($ids) > 1) {
            $this->media->filesFor(array_keys($ids));
        }
    }

    /** @return list<\Taxmod\Core\Model\RelationRecord> */
    private function werteJeSatz(int $recordId): array
    {
        return $this->werteJeSatzGelesen[$recordId] ??= ($this->records?->valuesOfMany([$recordId])[$recordId] ?? []);
    }

    /**
     * Der Teil unter einem zusammengesetzten Feld, gezeichnet wie ein Knoten.
     *
     * ⚠️ **Seine Diagnose:** *«heisst wohl Renderkette ist unterbrochen»* — *und «Form-Render sollte ja
     * die Knoten durchgehen». Durchgehen tut der **Abstieg**; der Behälter legt aus, was er bekommt
     * ([D-366](../../../docs/NewConcept/90-decision-log.md)).*
     *
     * ⚠️ *Gemessen an `Kontakt`: `Address` bekam Typ «keiner» und `plain`, während `Adresse` fünf eigene
     * Felder trägt. **Vier von fünf waren nie zu sehen.***
     *
     * @return array{renderer: string, rows: list<list<RenderedField>>, result: RenderResult}|null `null`, wenn hier kein Teil liegt.
     */
    /**
     * Die Werte eines Teils, dazu der Verweis auf jeden seiner Einheitenwert-Teile — damit er beim Anzeigen als sein Name steht.
     *
     * ⚠️ *Live-Check an 48255 (21.11.): in der Tabelle «Anschlüsse» stand «15, polig» — der innere Teil wurde als Formular gezeichnet und
     * die Zelle fasste seine Felder mit Komma zusammen. Oben steht ein Einheitenwert als sein Name, «15 polig» (D-1215); eine Ebene
     * tiefer fehlte der Verweis, weil die Teile getrennt von den Werten reisen. Die Worte holt derselbe Aufruf je Zeile wie bisher.*
     *
     * @param list<Relation>       $felder
     * @param array<string, mixed> $teil
     * @return array<int, TypedValue>
     */
    private function withUnitValueParts(array $felder, array $teil): array
    {
        $werte = $teil['werte'] ?? [];

        foreach ($felder as $feld) {
            $innerer = $teil['teile'][$feld->id][0]['id'] ?? 0;

            if ($innerer === 0 || $feld->kind !== RelationKind::Composition || $feld->multiplicity->allowsMany() || isset($werte[$feld->id])
                || $this->gemerkterKnoten($feld->toNodeId)?->klasse !== \Taxmod\Core\Model\NodeClass\UnitValue::class
            ) {
                continue;
            }

            $werte[$feld->id] = TypedValue::ofRecordReference((int) $innerer);
        }

        return $werte;
    }

    private function partBelow(
        Relation $relation,
        ?SimpleType $type,
        Purpose $purpose,
        string $fieldPrefix,
        string $locale,
        Level $level,
        bool $editable,
        string $formId,
        int $tiefe,
        array $unterbau,
        array $values,
        array $gesehen = [],
        array $teile = [],
        int $forNode = 0,
        /** @var array<string, \Taxmod\Core\Model\ResolvedSetting> Was an der Verwendungsstelle gilt — der dort gewählte Behälter zählt (D-749). */
        array $useSiteSettings = [],
        /** Eine Verweisliste, die als Tabelle ihrer Sätze gezeichnet wird (D-937) — ihre Zeilen sind verwiesene Sätze, keine Teile. */
        bool $verweisliste = false,
    ): ?array {
        // ⚠️ *Ein Ziel mit eigenem Typ ist fertig beantwortet — `int` hat keine Felder, und der Abstieg
        // hat dort nichts zu suchen.*
        // WICHTIG: Ein Teil schlaegt den Typ. Diese Zeile hiess "$type !== null" und stammt aus der
        // Zeit, in der ein Knotenverweis nie Felder hatte -- die Kante "render" traegt den Typ
        // NodeRef, und damit endete der Abstieg genau an der Auswahl. Seit D-583 ist ein gewaehlter
        // Renderer ein Datensatz mit eigenen Feldern (D-585: converter, geerbt). Ein Teil entsteht
        // nur, wo das Modell sagt, dass das Ziel einen eigenen Satz braucht -- also ist sein
        // Vorhandensein der bessere Beleg als der Typ.
        // ⚠️ **Ohne Teil, aber mit einem geltenden Knoten, wird trotzdem abgestiegen**
        // ([D-684](../../../docs/NewConcept/90-decision-log.md)). *Seit die Teile gefallen sind, ist
        // «kein Teil» der **Normalfall** und nicht mehr «nichts gewählt» — die Wahl steht als
        // Knotenverweis in der Wertzeile. **Ohne diese Zeile verschwänden `converter`, `with_label`
        // und `orientation` von jeder Seite**, weil sie an einem Teil hingen, den es nicht mehr gibt.*
        $aufgeloest = 0;

        // ⚠️ *Eine leere Verweisliste steigt trotzdem ab (D-937): ihr Ziel kann Kinder haben und darum den Typ `node_ref` tragen, und
        // ohne Zeile gäbe es keinen Weg zur ersten.*
        if (($type !== null && $teile === [] && $aufgeloest === 0 && ! $verweisliste) || $tiefe >= self::TIEFSTENS) {
            return null;
        }

        // ⚠️ **Ein Ziel, in dem der Lauf schon war, wird nicht wieder aufgeklappt.** *`DisplayOption`
        // erbt `Display Option` mit **sich selbst** als Ziel ([OQ-133](../../../docs/NewConcept/91-open-questions.md)),
        // und ohne diese Zeile stand `render` in jedem seiner Datensätze doppelt.*
        if (isset($gesehen[$relation->toNodeId])) {
            return null;
        }

        $innen = $unterbau[$relation->toNodeId] ?? [];

        // ⚠️ *Eine Tabelle verwiesener Sätze zeigt auch ihre geerbten Felder, voran die Bezeichnung (D-999) — gemessen an den Quellen der
        // Revision: die Zeile stand ohne Namen da, «Webseite · Gerber · Datei». Eine Abfrage je Liste, nicht je Zeile (`CD-7`).*
        // *Nur beim Anzeigen: dort fallen leere Spalten weg (D-954); in der Eingabe stünden sonst alle geerbten Felder als leere Spalten.*
        if ($verweisliste && $purpose === Purpose::Display && $this->relations !== null) {
            $zielKnoten = $this->gemerkterKnoten($relation->toNodeId);
            $innen      = $zielKnoten === null ? $innen : $this->relations->fieldRelationsOf($this->framework->inheritanceOwnersOf($zielKnoten));
        }

        // ⚠️ **Was aus einem Teil gezeichnet wird, hängt daran, was der Teil ist.**
        //
        // ⚠️ *Ist die tragende Kante ein **Feld**, gehören die Einstellungen des Teils nicht in die
        // Maske — dieselbe Trennung, die die Vorschau macht: niemand füllt beim Erfassen einer Adresse
        // deren Renderer aus.*
        //
        // ⚠️ *Ist sie eine **Einstellung**, sind ihre Einstellungen der ganze Inhalt. **Gemessen, als
        // `render` und `converter` auf sein Wort zu Einstellungskanten wurden — «warum sehe ich hier
        // wieder die Einstellungen als Fields, nur damit du rendern kannst, das ist falsch»: die Zelle
        // von `Display Option` wurde im selben Zug leer, weil dieser Filter sie wegnahm.***
        $nurEchte = ! $relation->isSetting();

        $innen = array_values(array_filter(
            $innen,
            static fn (Relation $e): bool => ! $e->hide && ($nurEchte === false || ! $e->isSetting())
        ));

        if ($innen === []) {
            return null;
        }

        // ⚠️ *Eine leere Verweisliste zeigt beim Anzeigen nichts (D-1026). Ihre leere Zeile las die Werte des äusseren Satzes — die geerbten
        // Felder haben dieselben Kanten —, und so stand unter «Quellen» der Satz selbst mit Titelbild und Bildern (sein Fund am 2026-10-30:
        // «bilder sollten hier auch nur einmal bei bildern angezeigt werden»).*
        if ($verweisliste && $teile === [] && $purpose === Purpose::Display) {
            return null;
        }

        // ⚠️ *Ein leerer Teil zeigt beim Anzeigen nichts — Live-Check 9 (21.11.): leere Zahl-mit-Einheit-Felder standen als «wert prefix
        // einheit» da. Leer heisst: kein Teil, kein aufgelöster Knoten, und keines der inneren Felder trägt im Satz einen Wert (D-667).*
        if ($purpose === Purpose::Display && $teile === [] && $aufgeloest === 0 && ! $relation->isSetting()
            && array_filter($innen, static fn (Relation $e): bool => isset($values[$e->id]) && ! $values[$e->id]->isNothing()) === []) {
            return null;
        }

        $ziel = $this->gemerkterKnoten($relation->toNodeId);

        if ($ziel === null) {
            return null;
        }

        // D-1678: a field none of whose allowed units takes a prefix (money) offers no prefix choice at all.
        // ⚠️ *Je Zeile gefiltert, nach der Wahl der Felder: ein Teil, der noch unter einem anderen Knoten angelegt ist (e2e 03.12.: leerer
        // Preis eines Kaufs), bringt seine eigenen Felder mit, und dort stand die Präfix-Wahl wieder.*
        $ohnePraefix = $purpose === Purpose::Edit && $this->noAllowedUnitTakesAPrefix($ziel, $relation)
            ? $this->framework->anchor(\Taxmod\Core\Model\NodeClass\Anchor::Prefixes)?->id
            : null;
        $praefixWeg  = static fn (array $felder): array => $ohnePraefix === null
            ? $felder
            : array_values(array_filter($felder, static fn (Relation $e): bool => $e->toNodeId !== $ohnePraefix));
        $innen       = $praefixWeg($innen);

        // ⚠️ *Der Name des Feldes trägt den Weg: `v[<aussen>][<innen>]`. Damit ist die Adresse im
        // Formular dieselbe Kette von Kanten-Ids, die auch der Pfad im Datensatz ist.*
        // ⚠️ **Ein Teil wird über seine Satz-Id angesprochen, nicht über eine Kette von Kanten.**
        //
        // ⚠️ *Hier stand `v[<aussen>][<innen>]` — die Kette. Der Eigentümer hat mich zweimal daran
        // gestossen: «warum wieder path? verstehe ich nicht» und «arbeitest auf einmal mit Pfaden
        // anstatt mit den Ids, die wir haben». **Die Daten geben ihm recht:** die Werte eines Teils
        // liegen in **seinem eigenen** Knoten-Datensatz, dort über seine eigenen Kanten geschlüsselt;
        // verbunden wird über den Verweis. Also ist die Satz-Id die Adresse — und sie ist eindeutig,
        // auch bei mehreren Teilen ([D-548](../../../docs/NewConcept/90-decision-log.md)).*
        //
        // ⚠️ **Je Teil eine Zeile.** *Ohne Teil eine leere Zeile **ohne Namen**, also ohne Adresse: sie
        // kann nichts abschicken, und das ist richtig — es gibt nichts, worin sie schreiben könnte.*
        $zeilen  = [];
        // *Je Zeile ihre Felder und Werte — für den Link hinter den Knöpfen (D-856).*
        $zeilenFelder = [];
        $zeilenWerte  = [];
        $teilIds = [];

        // ⚠️ **Die Zeile sagt, dass sie geliehen ist**, so wie die Einstellungstafel es tut
        // ({@see SettingsRenderer::whereFrom()}: der Pfeil, das Wort im `title`). *Ohne die Kennzeichnung
        // sähe ein geerbter Wert aus wie ein hier gesetzter — und genau davor warnt jene Spalte: einen
        // Wert des Vorfahren zu überschreiben im Glauben, das Feld sei leer.*
        //
        // ⚠️ *Das Wort kommt vom Rand mit dem Teil (`AR-2`); ohne Wort bleibt die Vorspalte weg.*
        $vorspalten = [];

        // ⚠️ **Die gewählten Sätze aller Zeilen in einem Lesezug** (`CD-7`, [D-1587](../../../docs/NewConcept/90-decision-log.md)). *Sucht der
        // Wähler einer Zeile, statt sein Angebot zu laden, liest jede Zeile nur noch ihren gewählten Satz — ohne dies einzeln, Zeile für Zeile.
        // Beim blossen Zeigen ist es dasselbe: auch dort gibt es kein Angebot.*
        $gewaehlte = [];

        foreach ($teile as $teil) {
            foreach ($teil['werte'] ?? [] as $feldId => $wert) {
                if ($wert instanceof TypedValue && $wert->referenceSpace === ReferenceSpace::Record && $wert->reference !== null) {
                    $gewaehlte[$wert->reference] = true;
                    // *Je Feld gemerkt: daran erkennt {@see self::summariesOf()} die Sätze der Nachbarzeilen eines Fernfeldes.*
                    $this->gewaehlteJeFeld[(int) $feldId][$wert->reference] = true;
                }
            }
        }

        if ($gewaehlte !== []) {
            $this->gemerkteSaetze(array_keys($gewaehlte));
        }

        foreach ($teile === [] ? [null] : $teile as $teil) {
            // ⚠️ *Erkannt an der **Satz-Id `0`** und nicht am Wort: fehlt dem Rand die Übersetzung, wäre
            // die Zeile sonst still ungekennzeichnet — und ungekennzeichnet ist genau der Zustand, den
            // diese Vorspalte verhindern soll.*
            $wort      = (string) ($teil['geerbt'] ?? '');
            $teilIds[] = (int) ($teil['id'] ?? 0);

            $vorspalten[] = $teil === null || ($teil['id'] ?? 0) !== 0
                ? []
                : ['' => new \Taxmod\Core\Description\InheritedMark($wort)];

            // WICHTIG: Die Felder des *gewaehlten* Knotens, nicht die des Kantenziels (D-584).
            // Die Kante zeigt auf den Basisknoten «Renderer»; im Datensatz steht «compact», und
            // gezeichnet gehoeren dessen Felder. Ohne das endet der Abstieg an der Auswahl.
            // ⚠️ *Ohne Teil sagt die Kette des **geltenden** Knotens, was hier steht — dieselbe
            // Auskunft wie mit Teil, nur ist die Quelle die Auflösung statt der Satz
            // ([D-684](../../../docs/NewConcept/90-decision-log.md)).*
            $dieseFelder = $praefixWeg($teil === null
                ? ($aufgeloest === 0
                    ? $innen
                    : $this->fieldsOfChosen(['nodeId' => $aufgeloest], $relation->toNodeId, $innen, $nurEchte))
                : $this->fieldsOfChosen($teil, $relation->toNodeId, $innen, $nurEchte));

            // ⚠️ **Ohne Teil kommen die Werte aus dem Einstellungssatz des Knotens** — sein Fund am
            // 2026-09-10 an `Prefixes`: `label_role` gespeichert, die Zeile darunter zeigte «leer». *Seit
            // [D-684](../../../docs/NewConcept/90-decision-log.md) ist die Wahl ein Verweis und kein Teil;
            // was der Knoten zu `converter`, `label_role`, `with_label` sagt, liegt in seinem eigenen Satz
            // ({@see \Taxmod\Core\Service\ModelValues::ownSettingValuesOf()}).*
            // ⚠️ **Ohne eigenen Teil tragen die inneren Felder die Werte des Satzes** — *adressiert über die letzte Kante (D-667),
            // also stehen sie im selben Vorrat wie die äusseren; hier stand `[]`, und die Adresse blieb leer (D-741).*
            $erlaubteWahl = $purpose === Purpose::Edit ? $this->allowedChoicesIn($ziel, $relation, $dieseFelder, $teil === null ? $values : $teil['werte']) : [];

            // *Die leere Zeile einer Verweisliste ist ein neuer Satz, kein Teil des äusseren: ohne dessen Werte (D-1026).*
            $zeilenWerte[]  = $teil === null ? ($verweisliste ? [] : $values) : $teil['werte'];
            $zeilenFelder[] = $dieseFelder;
            // D-1389: a preset prefix only stands in the drawn form; the values of the part stay as they are.
            $gezeichnet = $purpose === Purpose::Edit
                ? $this->withPresetPrefix($ziel, $relation, $dieseFelder, $teil === null ? ($verweisliste ? [] : $values) : $teil['werte'], $erlaubteWahl)
                : ($teil === null ? ($verweisliste ? [] : $values) : $this->withUnitValueParts($dieseFelder, $teil));
            $zeilen[] = $this->fieldsFor(
                $dieseFelder,
                $gezeichnet,
                $purpose,
                // ⚠️ **Ein geliehener Teil hat keine Satz-Id, also nimmt er die Adresse des Knotens.**
                // *`taxmod_value[<Trägerkante>][<innere Kante>]` ist die zweistufige Form, die
                // {@see \Taxmod\WordPress\Admin\NodesScreen::saveSettingValues()} längst versteht — und
                // über sie legt {@see \Taxmod\Core\Service\DataEntry::putSettingAt()} beim **ersten
                // Schreiben** den eigenen Teil an ([D-609](../../../docs/NewConcept/90-decision-log.md)).
                // **Angesehen wird dabei nichts geschrieben.***
                // ⚠️ **Adressiert wird über Knoten und Kante, nicht über die Satz-Id**
                // ([D-684](../../../docs/NewConcept/90-decision-log.md)). *Sein Wort: «settings
                // müssen zum knoten/kante geichert werden nicht zum datensatz». **Die Satz-Id war
                // eine Adresse, die derselbe Aufruf ersetzen konnte** — deshalb ging `with_label`
                // verloren, wenn er im selben Speichern den Renderer umstellte (`INF-072`).*
                //
                // ⚠️ *Ohne Teil bekommen die Felder trotzdem einen Namen, sobald ein Knoten gilt —
                // sonst wären sie zu sehen und nicht zu bedienen.*
                // ⚠️ **Die Zeilen unter einer Einstellung heissen anders als die Einstellung selbst** —
                // sein Fund am 2026-09-10 an `Parts List`: «stelle table ein → speichern → form steht wieder
                // da». *Die Wahl hiess `taxmod_value[<Kante>]`, die Zeilen darunter
                // `taxmod_value[<Kante>][<innen>]` — **derselbe Name, einmal als Wert, einmal als Liste**,
                // und PHP behält beim Lesen die Liste. Die Wahl kam nie an. Jetzt: `taxmod_value_inner[…]`.*
                // ⚠️ **Ein Feld ohne Teil trägt trotzdem seinen Namen** — sein Befund am 2026-09-12, nach D-741:
                // «Adresse bei entry immer noch leer … eingegeben, gespeichert, Inhalt der Felder leer». *Gemessen:
                // die Adressfelder standen im Satz, aber **ohne `name`** — diese Bedingung nahm ihn jeder Kante ohne
                // Teil, und ein Feld auf einen zusammengesetzten Typ hat nie einen. Die Maske schickte nichts, und
                // D-741s Leser bekam nichts zu lesen. Namenlos bleibt nur die **Einstellung** ohne geltenden Knoten.*
                $fieldPrefix === '' || ($teil === null && $aufgeloest === 0 && $relation->isSetting())
                    ? ''
                    : ($relation->isSetting()
                        ? (string) preg_replace('/^([A-Za-z_]+)/', '$1_inner', $fieldPrefix) . '[' . $relation->id . ']'
                        // ⚠️ **Ein Teil ist ein eigener Satz und wird über seine Id angesprochen** ([D-577](../../../docs/NewConcept/90-decision-log.md),
                        // sein Wort 2026-09-13: «ein komplexer Typ wird gruppiert gespeichert»): `[<Kante>][<Teil>]`, `0` für einen, der
                        // beim ersten Speichern entsteht. *Hier stand `[<Kante>]` allein, und D-741 schrieb die inneren Werte flach in den Besitzer.*
                        : $fieldPrefix . '[' . $relation->id . '][' . (int) ($teil['id'] ?? 0) . ']'),
                $locale,
                $level,
                $editable,
                $formId,
                $tiefe + 1,
                $unterbau,
                [...$gesehen, $relation->toNodeId => true],
                // WICHTIG: Hier stand eine leere Liste, und daran endete der Abstieg. Die Teile
                // *dieses* Teils sind der gewaehlte Renderer und was unter ihm haengt (D-583).
                $teil['teile'] ?? [],
                $forNode,
                allowedChoices: $erlaubteWahl,
                // ⚠️ *Der haltende Satz: eine Position liest die Vorbelegung ihres Filters aus der Stückliste (D-791 Schritt 3).*
                ownerValues: $values,
                minDecimals: $this->resolver?->minDecimalsOf($ziel, $relation) ?? 0
            );

            // F55: the prefix follows only the unit of this part.
            $this->praefixFolge = null;
        }

        if ($purpose === Purpose::Display) {
            $zeilen = $this->mitSpaltenDesZiels($zeilen, $zeilenFelder, $zeilenWerte, $locale, $level);
        }

        $teile = $zeilen[0] ?? [];

        // ⚠️ **Eine Einstellung wird immer als Tabelle gezeichnet, auf sein Wort:** *«bei Einstellung
        // kann ich damit rechnen — ich möchte, dass sie immer mit table_render gerendert wird, egal ob
        // ein Feld oder mehrere, egal ob Multiplizität `0..1` oder `...*`»*
        // ([D-546](../../../docs/NewConcept/90-decision-log.md)).
        //
        // ⚠️ **Das ist die Auflösung seines Dilemmas.** *Eine Einstellung muss gezeichnet werden, und
        // das, was sagt **wie**, ist selbst eine Einstellung — erben Einstellungen Einstellungen,
        // entsteht die Selbstbezüglichkeit, die [D-545](../../../docs/NewConcept/90-decision-log.md)
        // beseitigt hat; erben sie keine, sagt niemand, wie sie zu zeichnen sind. **Also wird es nicht
        // gesagt, sondern abgeleitet:** der Behälter ist die Tabelle, und was in den Zellen steht,
        // entscheidet seine Regel [D-540](../../../docs/NewConcept/90-decision-log.md) — Auswahl oder
        // Eingabe. **Nichts stellt seine eigene Bearbeitungsfläche ein.***
        //
        // ⚠️ *Kein `Level`-Vorbehalt: eine Einstellung wird nur im Modell bearbeitet, nie im Frontend
        // gezeichnet — eine Bedingung darauf hätte einen Fall unterschieden, den es nicht gibt.*
        $behaelter = $relation->isSetting()
            ? $this->renderers->byName(TableRenderer::NAME)
            : ($relation->multiplicity->allowsMany()
                // ⚠️ *Mehrere Teile sind Zeilen: ohne Wahl **an der Stelle** zeichnet die Tabelle — ein Formular zeigte nur den ersten (D-758, D-759).
                // Die Wahl am Zielknoten zählt hier nicht: `form` an `Part List Item` liess an einer neuen Liste nur die erste Position stehen (D-914).*
                // *An einer Verweisliste zählt auch der festgehaltene Komplex-Renderer des Ziels (D-1594) — sonst bliebe sie eine Tabelle.*
                ? ($this->containerChosenAt($verweisliste && $this->holdsComplexAtEdge($useSiteSettings) ? $useSiteSettings : $this->chosenHereOnly($useSiteSettings), $ziel, $purpose) ?? $this->renderers->byName(TableRenderer::NAME))
                : ($this->containerChosenAt($useSiteSettings, $ziel, $purpose) ?? $this->containerFor($ziel, $purpose)));

        // ⚠️ **Zeilen hinzufügen und entfernen** (D-758, sein Wort: *«bei höherer Multiplizität Datensätze hinzufügen und entfernen»*).
        // *Nur beim Bearbeiten, nur an einer Komposition mit mehreren, nur mit Worten vom Rand (`AR-2`). Der Halter ist der Satz, dessen
        // Name zuletzt im Präfix steht — ein Teil, den es noch nicht gibt (`0`), bekommt keine eigenen Kinder.*
        $akte   = [];
        $danach = null;

        // ⚠️ *Und an einer Verweisliste unter dem Komplex-Renderer (D-937): dort nimmt der Mülleimer nur den Verweis weg.*
        if ($purpose === Purpose::Edit && $editable && $this->partActs !== [] && $fieldPrefix !== ''
            && ! $relation->isSetting() && ($relation->kind === RelationKind::Composition || $verweisliste) && $relation->multiplicity->allowsMany()
        ) {
            $halter = preg_match('/\[(\d+)\]$/', $fieldPrefix, $treffer) === 1 ? (int) $treffer[1] : 0;

            foreach ($teilIds as $teilId) {
                // ⚠️ **Aus der Liste nehmen, nicht löschen** (D-937, INFERRED): *eine Aggregation besitzt nicht (D-498) — der verwiesene Satz
                // bleibt, nur der Verweis geht. Der Knopf nennt Halter, Kante und Satz, weil ein verwiesener Satz mehrere Halter haben kann.
                // Kein «+» je Zeile: «darunter einfügen» (D-830) legt einen Teil an, den es hier nicht gibt; neue Zeilen kommen über «Add row».*
                if ($verweisliste) {
                    $akte[] = $teilId === 0 || $halter === 0 ? null
                        : new \Taxmod\Core\Renderer\Control('do[' . $halter . '-' . $relation->id . '-' . $teilId . ']', 'unlink_part', ($this->partActs['unlink'] ?? '') === '' ? $this->partActs['remove'] : $this->partActs['unlink'], '', true, true, 'trash', $formId);

                    continue;
                }

                // ⚠️ *Erst das «+», das direkt unter dieser Zeile eine gleicher Art einfügt (D-830), dann der Mülleimer — sein Wort: «bitte + und
                // müll tauschen erst + dann müll» (D-831).*
                $akte[] = $teilId === 0 ? null : new \Taxmod\Core\Description\Sequence(...[
                    ...(($this->partActs['insert'] ?? '') === '' ? [] : [new \Taxmod\Core\Renderer\Control('do[' . $teilId . ']', 'insert_part', $this->partActs['insert'], '', true, false, 'plus-alt2', $formId)]),
                    new \Taxmod\Core\Renderer\Control('do[' . $teilId . ']', 'remove_part', $this->partActs['remove'], '', true, true, 'trash', $formId),
                ]);
            }

            // ⚠️ **Hinter «+» und Mülleimer der gezeichnete Link** ([D-856](../../../docs/NewConcept/90-decision-log.md)) — sein Wort:
            // *«reihenfolge address feld, beschriftungs feld +, müll link gerendert»*. Nur wo ein Medienfeld der Zeile ein Beschriftungsfeld hat.
            foreach ($akte as $i => $akt) {
                $felder = $zeilenFelder[$i] ?? [];
                $werte  = $zeilenWerte[$i] ?? [];

                foreach ($this->captionFieldsOf($felder, $this->typesOf($felder)) as $medium => $beschriftung) {
                    $adresse    = trim((string) (($werte[$medium] ?? null)?->text ?? ''));
                    $neuerTab   = $this->mediaOpensNewTab($felder, $medium);
                    $teilPrefix = $fieldPrefix . '[' . $relation->id . '][' . ($teilIds[$i] ?? 0) . ']';
                    // ⚠️ *Sein Wort: «alle buttons bitte nach rechts» (D-858): Mediathek und Linkdialog vor «+» und Mülleimer, der Link dahinter.*
                    $akte[$i]   = new \Taxmod\Core\Description\Sequence(...[
                        \Taxmod\Core\Renderer\MediaRenderer::buttonsFor($teilPrefix . '[' . $medium . ']', $teilPrefix . '[' . $beschriftung . ']', $this->dialogWords, $neuerTab),
                        ...($akt === null ? [] : [$akt]),
                        ...($adresse === '' ? [] : [new \Taxmod\Core\Description\Words(' '), \Taxmod\Core\Renderer\MediaRenderer::linkTo($adresse, (string) (($werte[$beschriftung] ?? null)?->text ?? ''), $neuerTab, $this->media)]),
                    ]);
                }
            }

            if ($halter !== 0) {
                // ⚠️ **Mehrere hinzufügen** ([D-806](../../../docs/NewConcept/90-decision-log.md)) — *sein Wort: «i select multiple parts and for
                // each part a item is created … propose a button to add multiple». Nur, wo die Kante sagt, über welches Feld gewählt wird
                // (`pick_field`); der Dialog ist der Satzdialog mit Baum und Liste, je Satz ein Haken; «bestätigen» schickt `add_parts`.*
                $mehrere  = null;
                $wahlFeld = ($this->partActs['many'] ?? '') === '' || $verweisliste ? null : $this->pickFieldOf($relation);

                if ($wahlFeld !== null) {
                    // ⚠️ **Die Vorbelegung gilt auch hier** (D-826) — *sein Wort: «2. ja». Eine neue Zeile hat noch keine Werte; der Weg der
                    // Vorbelegung fällt darum auf die Werte des haltenden Satzes zurück, wie bei der Einzelwahl einer leeren Zeile.*
                    // ⚠️ *Ab der Schwelle sucht auch dieser Dialog, statt das Angebot zu laden ([D-1587](../../../docs/NewConcept/90-decision-log.md)) —
                    // gemessen live am 2026-11-29: das Feld «Revisionen» blieb bei 2,8 s und 1126 KB, weil hier alle Materialien standen.*
                    $wahlSaetze = $this->summariesOf([$wahlFeld], [], $this->settingsForUseSites([$wahlFeld]), Purpose::Edit, $this->typesOf([$wahlFeld]), $values);
                    $wahlBaum   = $wahlSaetze['baum'][$wahlFeld->id] ?? [];
                    $schluessel = $halter . '-' . $relation->id;
                    $oeffner    = new \Taxmod\Core\Description\Sequence(\Taxmod\Core\Description\Icon::named('plus-alt', $this->partActs['many']), new \Taxmod\Core\Description\Words(' ' . $this->partActs['many']));
                    $schalter   = 'taxmod-multi-dialog-' . preg_replace('/[^a-z0-9_-]/i', '', $formId . $schluessel);
                    $senden     = new \Taxmod\Core\Renderer\Control('do[' . $schluessel . ']', 'add_parts', $this->partActs['many'], '', true, false, '', $formId, true);

                    if (($wahlSaetze['fern'][$wahlFeld->id] ?? 0) > 0) {
                        $mehrere = SummaryRenderer::multiDialogBySearch(
                            (int) $wahlSaetze['fern'][$wahlFeld->id],
                            (string) ($this->gemerkterKnoten($wahlFeld->toNodeId)?->name ?? ''),
                            'taxmod_multi[' . $schluessel . '][]',
                            $formId,
                            $schalter,
                            $oeffner,
                            $senden,
                            $this->dialogWords,
                            // *Eine neue Zeile hat noch keine Werte: Zeile 0, der Halter zählt (D-826).*
                            $fieldPrefix . '[' . $relation->id . '][0][' . $wahlFeld->id . ']'
                        );
                    } elseif ($wahlBaum !== []) {
                        $mehrere = SummaryRenderer::multiDialog(
                            $wahlBaum,
                            'taxmod_multi[' . $schluessel . '][]',
                            $formId,
                            $schalter,
                            $oeffner,
                            $senden,
                            $this->dialogWords
                        );
                    }
                }

                // ⚠️ **«Add row» nur, solange es keine Zeile gibt** ([D-832](../../../docs/NewConcept/90-decision-log.md)) — *sein Bild mit zwei «+»:
                // «zweimal plus». Jede Zeile trägt ihr eigenes «+» (D-830); unter der letzten eingefügt ist dasselbe wie hinten angehängt.
                // Ohne Zeile gäbe es sonst keinen Weg zur ersten.*
                $zeilenDa = array_filter($teilIds, static fn (int $id): bool => $id !== 0) !== [];
                $danach   = new \Taxmod\Core\Description\PartAdd(
                    $zeilenDa && ($this->partActs['insert'] ?? '') !== '' && ! $verweisliste ? null
                        : new \Taxmod\Core\Renderer\Control('do[' . $halter . '-' . $relation->id . ']', 'add_part', $this->partActs['add'], '', true, false, 'plus-alt2', $formId),
                    $mehrere
                );
            }
        }

        $gezeichnet = $behaelter->render(
                $ziel,
                new RenderContext(
                    purpose: $purpose,
                    value: TypedValue::nothing(),
                    // ⚠️ *Dieselbe Naht wie in {@see self::nodeAsForm()}: ein Teil wird von demselben
                    // gewählten Behälter gezeichnet und muss dieselben Angaben bekommen.*
                    // D-1538: what this use site says about its container (`with_label` of a compact unit value at one field) wins over
                    // what the target says for everywhere, as the choice of the container itself does.
                    settings: $relation->isSetting() ? [] : [...$this->withRendererValues($ziel), ...($this->resolver?->forUseSite($relation) ?? [])],
                    locale: $locale,
                    level: $level,
                    editable: $editable,
                    // ⚠️ **`node_records` ist der Platz, den der Table-Renderer für mehrere Zeilen hat, und
                    // er stand leer** — *der Grund, warum eine Einstellung mit `1..*` trotzdem nur eine
                    // Zeile zeigte. `parts` bleibt daneben für die Behälter, die nur einen Satz kennen.*
                    surroundings: new Surroundings(parts: $teile, records: $zeilen, formId: $formId, rowLead: $vorspalten, rowActs: array_filter($akte) === [] ? [] : $akte, partOfField: true),
                )
            );

        return [
            'renderer' => $behaelter->name(),
            // ⚠️ *Die Zeilen einzeln, für den Komplex-Renderer, der sie selbst auslegt (D-758) — mit ihren Knöpfen.*
            'rows'     => $zeilen,
            'rowActs'  => $akte,
            'after'    => $danach,
            'result'   => $danach === null ? $gezeichnet : $this->mitDanach($gezeichnet, $danach),
        ];
    }

    /**
     * Welche Felder ein Teil zeigt -- die seines eigenen Knotens.
     *
     * WICHTIG: Mit Vererbung, sonst fehlt genau das, was der Basisknoten beisteuert -- seit D-585
     * ist das der «converter», den jeder Renderer erbt.
     *
     * WICHTIG: Faellt auf die Felder des Kantenziels zurueck, wenn der Knoten des Teils derselbe ist
     * oder nichts zu holen war. Ohne den Rueckfall waere eine Zeile leer, sobald etwas fehlt -- und
     * eine leere Maske sieht aus wie «nichts eingestellt» statt wie ein Fehler.
     *
     * @param array{nodeId?:int} $teil
     * @param list<Relation> $innen
     * @return list<Relation>
     */

    private function fieldsOfChosen(array $teil, int $targetId, array $innen, bool $nurEchte = false): array
    {
        $gewaehlt = $teil['nodeId'] ?? 0;

        if ($gewaehlt === 0 || $gewaehlt === $targetId || $this->relations === null) {
            return $innen;
        }

        $knoten = $this->gemerkterKnoten($gewaehlt);

        if ($knoten === null) {
            return $innen;
        }

        $eigene = array_values(array_filter(
            $this->relations->fieldRelationsOf($this->framework->inheritanceOwnersOf($knoten)),
            // ⚠️ *Dieselbe Trennung wie für {@see self::partBelow()}s `$innen`: unter einem Feld gehören die Einstellungen des Teils nicht in
            // die Maske. Live-Check 10 (21.11.): ein Teil, der noch unter «Einheitenwert» angelegt war, während sein Feld schon auf ein
            // Kind-Datenelement zeigt (D-1559), zeigte «position» und «hidden» als Felder.*
            static fn (Relation $e): bool => ! $e->hide && ($nurEchte === false || ! $e->isSetting())
        ));

        return $eigene === [] ? $innen : $eigene;
    }

    /**
     * Der Auswahlkasten und die Felder des Gewaehlten, nebeneinander.
     *
     * WICHTIG: Nur bei einem Knotenverweis. Ein zusammengesetztes Feld -- eine Adresse in einem
     * Kunden -- hat nichts zu waehlen; dort waere ein Kasten davor sinnlos.
     */
    private function chosenAndItsFields(
        Relation $relation,
        ?SimpleType $type,
        Renderer $renderer,
        RenderContext $context,
        RenderResult $tiefer
    ): RenderResult {
        // ⚠️ *Ein mehrfaches Feld wählt in seinen Zeilen (D-859) — ein Kasten davor war ein zweites, leeres Auswahlfeld ohne «+» (D-881, sein
        // Befund: «bei voltage blaster herkunft sieht komisch aus gleich zwei leere felder übereinander»).*
        if ($type !== SimpleType::NodeRef || $relation->multiplicity->allowsMany()) {
            return $tiefer;
        }

        $wahl = $renderer->render($relation, $context);

        return new RenderResult(
            new \Taxmod\Core\Description\Sequence($wahl->piece(), $tiefer->piece()),
            [...$wahl->usedRelations, ...$tiefer->usedRelations],
            $tiefer->condition
        );
    }

    /**
     * Ein Klapper je Zeile mit Kindern, der im Browser klappt statt die Seite zu laden.
     *
     * @param list<array{node: Node, hasChildren: bool}> $walked
     * @return array<int, string>
     */
    private function foldsInPlace(array $walked): array
    {
        $aus = [];

        foreach ($walked as $row) {
            if ($row['hasChildren']) {
                $aus[$row['node']->id] = '#';
            }
        }

        return $aus;
    }

    /**
     * Der Baumlaeufer, aus den Behaeltern gebaut, die es ohnehin hat.
     *
     * WICHTIG: Als Parameter waere er an elf Stellen nachzutragen gewesen, und einer davon haette
     * ihn vergessen -- package7-check hat genau das sofort gemeldet. Tree ist ein reiner
     * Kerndienst ueber zwei Behaeltern, also kann er hier entstehen statt hereingereicht zu werden.
     */
    private function walker(): ?Tree
    {
        return $this->relations === null ? null : new Tree($this->nodes);
    }

    /**
     * Ein Knoten-Chooser aus seinen drei Angaben -- Wurzel, offener Ast, Vorauswahl.
     *
     * ⚠️ **Das ist sein Konzept, und es gehoert hierher und nicht in die Maske.** *Er hat es
     * benannt: «wir haben ein Konzept fuer den Knoten-Chooser: Root-Knoten, optional Ast der
     * [aufgeklappt] ist, optional Knoten der vorselektiert ist.» **Ich hatte es im Feldformular
     * ausgerechnet** — damit haette der naechste Aufrufer es noch einmal ausgerechnet, und die
     * zweite Rechnung waere irgendwann anders ausgefallen.*
     *
     * ⚠️ *Der offene Ast schliesst seinen Weg mit ein: liegt er zwei Ebenen tief, muessen seine
     * Vorfahren offen sein, sonst waere «offen» eine Angabe ueber etwas, das niemand sieht.*
     *
     * ⚠️ **Ungekuerzt geholt.** *Der Dialog klappt nur im Browser -- ein Neuaufbau haelt ihn nicht
     * offen, also gibt es keinen zweiten Weg zum Server, der einen erst jetzt gebrauchten Ast
     * nachliefern koennte. Jede Zeile muss also schon im Dokument stehen, auch die eines
     * geschlossenen Astes; nur ihre Anzeige startet zu.* **Gemessen:** «Compositions» liess sich im
     * Dialog nicht aufklappen, weil die alte Fassung `Tree::rowsUnder()` mit dem geschlossenen Ast
     * fuetterte und der genau dort aufhoert zu sammeln (`Tree::collect()`).
     *
     * @param list<int> $unpickable
     */
    public function nodeChooser(
        Node $root,
        string $fieldName,
        ?Node $expanded = null,
        ?int $preselected = null,
        array $skip = [],
        array $unpickable = [],
        ?string $chosenName = null,
        string $nothingToChoose = '',
        string $chooser = ChooserRenderer::NAME,
        string $locale = '',
        Level $level = Level::Admin,
        string $trigger = '',
        string $confirm = '',
        string $formId = '',
        /** @var array<string, ResolvedSetting> Die Angaben des Wählers — `dialog`, `display_size`; die Knotenseite gibt {@see ChooserRenderer::asDialog()}. */
        array $settings = [],
        /** @var list<int> Only these roots and what lies under them are offered (D-1546); their ancestors stay as context, unpickable. */
        array $within = [],
        /** What the dialog chooses, for its title (D-1436) — the field's name. */
        string $chooses = '',
    ): RenderResult {
        $laeufer = $this->walker();

        if ($laeufer === null) {
            return RenderResult::nothing();
        }

        // ⚠️ *Teilt die Seite die Körper (D-866), klappt der Baum eines Satzformulars nicht auf die Wahl hin auf — sonst wäre jeder Baum ein
        // anderer und keiner teilbar (gemessen: 25 Einheitenbäume, 25 Vorlagen). Das Skript öffnet den Ast der Wahl nach dem Einsetzen.*
        $geteilt = $this->geteilteKoerper !== null && $formId !== '';
        $walked  = $this->closedApartFrom($this->gemerkteZeilenUnter($laeufer, $root, $skip), $expanded, $geteilt ? null : $preselected);

        if ($within !== []) {
            [$walked, $kontext] = self::rowsWithin($walked, $within);
            $unpickable         = [...$unpickable, ...$kontext];
        }

        return $this->chooserFor(
            $walked,
            $fieldName,
            $preselected,
            $unpickable,
            $chosenName,
            $nothingToChoose,
            $chooser,
            $locale,
            $level,
            $trigger,
            $confirm,
            $formId,
            $settings,
            $chooses
        );
    }

    /**
     * Dieselben Zeilen, nur die Klapp-Markierung neu gesetzt: offen ist der Ast und sein Weg,
     * zu ist der Rest.
     *
     * ⚠️ *Der offene Ast schliesst seinen Weg mit ein: liegt er zwei Ebenen tief, muessen seine
     * Vorfahren offen sein, sonst waere «offen» eine Angabe ueber etwas, das niemand sieht.*
     *
     * ⚠️ **Und der Weg zum vorgewaehlten Knoten kommt dazu — additiv, nicht ausschliessend.**
     * *[D-615](../../../docs/NewConcept/90-decision-log.md) trennt die beiden Angaben: der **Ast**
     * oeffnet einen Ast und schliesst den Rest, der **Knoten** oeffnet nur seinen Weg. Beides hier,
     * damit der Dialog den vorgewaehlten Knoten auch sieht, wenn er in einem anderen Ast liegt.*
     *
     * ⚠️ *Der vorgewaehlte Knoten selbst bleibt zu — seine Vorfahren machen ihn sichtbar, ihn
     * aufzuklappen oeffnete einen Ast, den niemand sehen wollte (dieselbe Regel wie in
     * {@see Tree::collapsedByDefault()}).*
     *
     * @param  list<array{node: Node, depth: int, hasChildren: bool, collapsed: bool, isFirst: bool, isLast: bool, hidden: bool}> $walked
     * @return list<array{node: Node, depth: int, hasChildren: bool, collapsed: bool, isFirst: bool, isLast: bool, hidden: bool}>
     */
    /**
     * The rows of the roots and below them, plus the rows on the way down to a root as unpickable context (D-1546).
     *
     * @param list<array{node: Node}> $walked
     * @param list<int>               $roots
     * @return array{0: list<array{node: Node}>, 1: list<int>} the rows kept, and the context ids
     */
    public static function rowsWithin(array $walked, array $roots): array
    {
        $wurzel = array_fill_keys($roots, true);
        $weg    = [];

        foreach ($walked as $row) {
            if (isset($wurzel[$row['node']->id])) {
                foreach ($row['node']->ancestorIds() as $id) {
                    $weg[$id] = true;
                }
            }
        }

        $kept = [];

        foreach ($walked as $row) {
            $node = $row['node'];

            if (isset($wurzel[$node->id]) || isset($weg[$node->id]) || array_intersect_key(array_flip($node->ancestorIds()), $wurzel) !== []) {
                $kept[] = $row;
            }
        }

        return [$kept, array_map('intval', array_keys(array_diff_key($weg, $wurzel)))];
    }

    private function closedApartFrom(array $walked, ?Node $expanded, ?int $preselected = null): array
    {
        // WICHTIG: Ohne genannten Ast ist ALLES zu, nicht alles offen. Auf sein Wort: "der
        // gewaehlte Ast im Dialog entscheidet nur, welcher Ast expanded ist, die anderen sollten
        // collapsed sein, nicht mehr und nicht weniger". Vorher kamen die Zeilen unveraendert
        // zurueck -- gemessen 125 Zeilen mit dem ganzen Modellast darin.
        $offen = [];

        if ($expanded !== null) {
            $offen = [$expanded->id => true];

            foreach ($expanded->ancestorIds() as $id) {
                $offen[$id] = true;
            }
        }

        if ($preselected !== null) {
            foreach ($walked as $row) {
                if ($row['node']->id === $preselected) {
                    foreach ($row['node']->ancestorIds() as $id) {
                        $offen[$id] = true;
                    }

                    break;
                }
            }
        }

        foreach ($walked as &$row) {
            $row['collapsed'] = ! isset($offen[$row['node']->id]);
        }

        return $walked;
    }

    /**
     * The fields of the node chosen in `knoten_feld`, inherited ones included, by name (D-1541) — what a field choice offers.
     *
     * @param array<string, mixed>   $settings `mixed`: resolved settings by key
     * @param array<int, TypedValue> $values   the record's values and those of the record holding it
     * @return array<string, string> relation id → field name; empty while no node is chosen
     */
    private function felderDesGewaehlten(array $settings, array $values): array
    {
        $knoten = $this->offeringNode($settings, $values);

        return $knoten > 0 ? $this->fieldNamesOf($knoten) : [];
    }

    /**
     * A field choice keeps the field it stores in its offer, by that field's name — also where the node offers it no longer or
     * no node is chosen (live check 21.11. B2: «#149000104307» stood for «Bauform»). A field that is gone stays «#id».
     *
     * @param array<string, string> $offer relation id → field name
     * @return array<string, string>
     */
    public function withKeptField(array $offer, int $kept): array
    {
        if ($kept <= 0 || isset($offer[(string) $kept])) {
            return $offer;
        }

        $relation = $this->relations?->byId($kept);

        return $relation === null ? $offer : $offer + [(string) $kept => $relation->name];
    }

    /**
     * The node whose fields a field choice offers: the node the row's kind names (D-1552), else the node chosen in `knoten_feld`.
     *
     * @param array<string, mixed>   $settings `mixed`: resolved settings by key
     * @param array<int, TypedValue> $values
     */
    public function offeringNode(array $settings, array $values): int
    {
        $setting = static fn (string $key): int => ($settings[$key] ?? null)?->value->int ?? 0;
        $artFeld = $setting(\Taxmod\Core\Renderer\FieldChoiceRenderer::KIND_FIELD);
        $art     = $artFeld > 0 ? (int) (($values[$artFeld] ?? null)?->reference ?? 0) : 0;
        $von     = $art > 0 ? $this->nodeOfKind($art, $setting(\Taxmod\Core\Renderer\FieldChoiceRenderer::KIND_KEY), $setting(\Taxmod\Core\Renderer\FieldChoiceRenderer::KIND_FIELDS_FROM)) : 0;

        if ($von > 0) {
            return $von;
        }

        $feld  = $setting(\Taxmod\Core\Renderer\FieldChoiceRenderer::NODE_FIELD);
        $value = $feld > 0 ? ($values[$feld] ?? null) : null;

        if ($value === null || ($value->reference ?? 0) <= 0) {
            return 0;
        }

        // D-1642: a field naming a record (the guide material of a position) offers the fields of the record's node — one read.
        if ($value->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Record) {
            // Revisionen-Seite 13.12.: the rows' chosen records are read in one go ({@see self::gemerkteSaetze()}); 19 single reads before.
            $id = (int) $value->reference;

            return (int) ((array_key_exists($id, $this->gelesenSaetze) ? $this->gelesenSaetze[$id] : $this->records?->find($id))?->nodeId ?? 0);
        }

        return (int) $value->reference;
    }

    /** D-1552: the node a kind's record names in its list — one indexed lookup and one read (CD-7); 0 when it names none. */
    public function nodeOfKind(int $kind, int $keyField, int $fieldsFrom): int
    {
        if ($this->records === null || $keyField <= 0 || $fieldsFrom <= 0) {
            return 0;
        }

        foreach ($this->records->findByRelationValue($keyField, TypedValue::ofReference($kind)) as $record) {
            foreach ($this->records->valuesOf($record) as $value) {
                if ($value->relationId === $fieldsFrom && ($value->value->reference ?? 0) > 0) {
                    return (int) $value->value->reference;
                }
            }
        }

        return 0;
    }

    /**
     * D-1552: what a field takes when it chooses from a list — node id → word, as its own choice offers it; empty for any other
     * field (one line then).
     *
     * @return array<string, string>
     */
    public function valueOptionsOf(int $relationId): array
    {
        $relation = $relationId > 0 ? $this->relations?->byId($relationId) : null;
        $ziel     = $relation === null || $relation->isSetting() ? null : $this->gemerkterKnoten($relation->toNodeId);

        if ($ziel === null || ! in_array($ziel->klasse, [\Taxmod\Core\Model\NodeClass\Choice::class, \Taxmod\Core\Model\NodeClass\Constant::class, \Taxmod\Core\Model\NodeClass\Unit::class, \Taxmod\Core\Model\NodeClass\Quantity::class], true)) {
            return [];
        }

        $angebot = [];

        foreach ($this->optionsFor([$relation])[$relation->id] ?? [] as $id => $wort) {
            $angebot[(string) $id] = (string) $wort;
        }

        return $angebot;
    }

    /**
     * D-1558: the words of rule filters as a list shows them — the field by its name, the value by the option it names where the
     * field chooses among options, else as it is. One relation read per field, each field's options once (CD-7).
     *
     * @param list<array{field: int, value: string}> $filters
     * @return list<array{0: string, 1: string}> field name, value word
     */
    public function filterWords(array $filters): array
    {
        $options   = [];
        $relations = [];
        $records   = [];

        foreach ($filters as $filter) {
            $field = $filter['field'];
            $relations[$field] ??= $field > 0 ? $this->relations?->byId($field) : null;
            $options[$field]   ??= $this->valueOptionsOf($field);

            // ⚠️ *Live check 21.11. B2: «Platzart gleich 48236» — a field that chooses records kept the record's number. Its words
            // come the way a chooser shows them, all records of a field in one run (CD-7).*
            if ($options[$field] === [] && $relations[$field] !== null && ! $relations[$field]->isSetting() && ctype_digit($filter['value']) && (int) $filter['value'] > 0) {
                $records[$field][] = (int) $filter['value'];
            }
        }

        $wordsOf = [];

        foreach ($records as $field => $ids) {
            $wordsOf[$field] = $this->summaryTextsOf([['relation' => $relations[$field], 'records' => array_values(array_unique($ids))]])[$field] ?? [];
        }

        $out = [];

        foreach ($filters as $filter) {
            $field = $filter['field'];
            $word  = $options[$field][$filter['value']] ?? (string) ($wordsOf[$field][(int) $filter['value']] ?? '');
            $out[] = [$relations[$field]?->name ?? ($field > 0 ? '#' . $field : ''), $word !== '' ? $word : $filter['value']];
        }

        return $out;
    }

    /**
     * The names of a node's ancestors and its own, from the root down — read with the nodes {@see self::headFieldsOf()} reads, so a
     * record head asks for its path once (CD-7).
     *
     * @return list<string>
     */
    public function pathNamesOf(int $nodeId): array
    {
        $node = $this->gemerkterKnoten($nodeId);

        if ($node === null) {
            return [];
        }

        $ids   = $this->framework->inheritanceOwnersOf($node);
        $found = $this->gemerkteKnoten($ids);

        return array_values(array_map(static fn (int $id): string => isset($found[$id]) ? $found[$id]->name : '#' . $id, $ids));
    }

    /**
     * The fields the head of a record page shows for records of this node: `head_fields` of the node or of the nearest owner above
     * that names some — found the way `summary_fields` is (Stefan 2026-12-18, one head for every record page).
     *
     * @return list<Relation> in the order chosen; hidden fields and settings left out
     */
    public function headFieldsOf(int $nodeId): array
    {
        $node = $this->gemerkterKnoten($nodeId);

        if ($node === null || $this->relations === null) {
            return [];
        }

        $besitzer = $this->framework->inheritanceOwnersOf($node);
        $this->resolver->preload(array_values($this->gemerkteKnoten($besitzer)));

        foreach (array_reverse($besitzer) as $besitzerId) {
            $traeger = $besitzerId === $node->id ? $node : $this->gemerkterKnoten($besitzerId);

            if ($traeger === null) {
                continue;
            }

            $gewaehlt = [];

            foreach ($this->resolver->listOf($traeger, \Taxmod\Core\Model\NodeClass\Category::HEAD_FIELDS) as $glied) {
                if ($glied->aktiv && $glied->reference !== null) {
                    $gewaehlt[] = (int) $glied->reference;
                }
            }

            if ($gewaehlt === []) {
                continue;
            }

            $kanten = [];

            foreach ($this->relations->fieldRelationsOf($besitzer) as $kante) {
                $kanten[$kante->id] = $kante;
            }

            return array_values(array_filter(
                array_map(static fn (int $id): ?Relation => $kanten[$id] ?? null, $gewaehlt),
                static fn (?Relation $kante): bool => $kante !== null && ! $kante->isSetting() && ! $kante->hide
            ));
        }

        return [];
    }

    /**
     * The fields of a node, inherited ones included, by name — what a field choice offers (D-1541); asked again from the page when
     * the node is chosen anew (D-1550).
     *
     * @return array<string, string> relation id => name
     */
    public function fieldNamesOf(int $nodeId): array
    {
        $node = $this->gemerkterKnoten($nodeId);

        if ($node === null || $this->relations === null) {
            return [];
        }

        $angebot = [];

        foreach ($this->relations->fieldRelationsOf($this->framework->inheritanceOwnersOf($node)) as $kante) {
            if (! $kante->isSetting() && ! $kante->hide) {
                $angebot[(string) $kante->id] = $kante->name;
            }
        }

        return $angebot;
    }

    /**
     * Der Farbwert je Satz: der Wert seines Feldes vom Typ Farbe — gezeigt als Kästchen am Verweis auf den Satz ([D-1635](../../../docs/NewConcept/90-decision-log.md),
     * Stefan 02.12.: «jede Farbe einen Farbrenderer»). Welches Feld, sagt sein Typ, kein Name.
     *
     * ⚠️ *Die Werte kommen aus den schon gelesenen Sätzen ({@see self::gemerkteSaetze()}); ihre Kanten und Typen in je einer Abfrage (`CD-7`).*
     *
     * @param  list<int>          $satzIds
     * @return array<int, string> Satz-Id => `#rrggbb`; ein Satz ohne Farbwert hat keinen Eintrag
     */
    private function farbwerteDerSaetze(array $satzIds): array
    {
        $satzIds = array_values(array_unique(array_filter(array_map(intval(...), $satzIds))));
        $neu     = array_values(array_filter($satzIds, fn (int $id): bool => ! array_key_exists($id, $this->farbeJeSatz)));

        if ($neu !== [] && $this->records !== null) {
            [, $werte] = $this->gemerkteSaetze($neu);
            $kanten    = [];

            foreach ($werte as $zeilen) {
                foreach ($zeilen as $zeile) {
                    $kanten[$zeile->relationId] = true;
                }
            }

            $typen = $kanten === [] ? [] : $this->typesOf(array_values($this->relations->byIds(array_keys($kanten))));

            foreach ($neu as $id) {
                $this->farbeJeSatz[$id] = '';

                foreach ($werte[$id] ?? [] as $zeile) {
                    if (($typen[$zeile->relationId] ?? null) === SimpleType::Color && ! $zeile->value->isNothing()) {
                        $this->farbeJeSatz[$id] = (string) $zeile->value->text;
                        break;
                    }
                }
            }
        }

        $farben = [];

        foreach ($satzIds as $id) {
            if (($this->farbeJeSatz[$id] ?? '') !== '') {
                $farben[$id] = $this->farbeJeSatz[$id];
            }
        }

        return $farben;
    }

    private function optionsFor(array $relations): array
    {
        $ziele = [];

        foreach ($relations as $relation) {
            $ziele[$relation->id] = $relation->toNodeId;
        }

        if ($ziele === []) {
            return [];
        }

        $unter = $this->offeredUnder(array_values(array_unique($ziele)));
        $wahl  = [];

        foreach ($ziele as $relationId => $targetId) {
            $angebot = $unter[$targetId] ?? [];

            if ($angebot !== []) {
                $wahl[$relationId] = $angebot;
            }
        }

        return $wahl;
    }

    /**
     * Woraus unter diesen Knoten gewählt werden kann: unter einer **Konstante** das Ziel selbst und alles darunter
     * ([D-1477](../../../docs/NewConcept/90-decision-log.md)), sonst die sichtbaren Kinder ([D-540](../../../docs/NewConcept/90-decision-log.md)).
     *
     * @param  list<int>                       $parentIds
     * @return array<int, array<int, string>>  Eltern-Id => (Knoten-Id => Name)
     */
    private function offeredUnder(array $parentIds): array
    {
        $angebot    = array_fill_keys($parentIds, []);
        $konstanten = [];

        foreach ($this->nodes->byIds($parentIds) as $id => $ziel) {
            if ($this->framework->branchOf($ziel) === Branch::Constants) {
                $konstanten[$id] = $ziel;
            }
        }

        // ⚠️ **Eine Konstante wählt auch das Ziel selbst und jede Ebene darunter** ([D-1477](../../../docs/NewConcept/90-decision-log.md)).
        // *Sein Wort: «sodass man auch den Vaterknoten auswählen könnte … Dann weiß man, dass es alles ist.» Das Ziel steht
        // vorn und heisst, wie es heisst; tiefere Knoten tragen den Weg ab dem Ziel («PC › XT»), damit gleiche Namen
        // unterscheidbar bleiben. Eine Abfrage je Ebene für alle Ziele zusammen (`CD-7`).*
        $kinder = [];
        $ebene  = array_keys($konstanten);

        for ($tiefe = 0; $tiefe < self::KONSTANTEN_TIEFE && $ebene !== []; $tiefe++) {
            $gelesen = $this->gemerkteSichtbareKinder($ebene);
            $ebene   = [];

            foreach ($gelesen as $vater => $reihe) {
                $kinder[$vater] = $reihe;

                foreach ($reihe as $kind) {
                    $ebene[] = $kind->id;
                }
            }
        }

        foreach ($konstanten as $id => $ziel) {
            $flach = array_filter($kinder[$id] ?? [], static fn (Node $kind): bool => ($kinder[$kind->id] ?? []) !== []) === [];
            // D-1477 «Vaterknoten auswählen … dann weiß man, dass es alles ist» gilt für Listen mit Ebenen; eine flache Liste bietet nur
            // ihre Werte an — e2e 12.12.: «Beziehung» bot «Bezeichnungsbeziehungen» selbst als Wert an. Ein gespeicherter Wert bleibt (D-360).
            $angebot[$id] = $flach && ($kinder[$id] ?? []) !== [] ? [] : [$id => $ziel->name];
            $this->unterMitWeg($id, '', $kinder, $angebot[$id]);
            // D-1755: a flat list of the constants takes new values beside its select (whether it is switched on decides the use site).
            $this->flacheListen[$id] = $flach && $ziel->klasse === \Taxmod\Core\Model\NodeClass\Choice::class && ! $this->framework->isProtected($ziel);
        }

        $sonst = array_values(array_diff($parentIds, array_keys($konstanten)));

        foreach ($sonst === [] ? [] : $this->gemerkteSichtbareKinder($sonst) as $vater => $reihe) {
            foreach ($reihe as $kind) {
                $angebot[$vater][$kind->id] = $kind->name;
            }
        }

        return $angebot;
    }

    /** @var array<int, bool> D-1755: target id ⇒ a flat choice list under «Konstanten» that is no framework node. */
    private array $flacheListen = [];

    /**
     * D-1755: whether «+» beside a select may add a value to this list — Stefan 12.12. «ein Plus an erweiterbaren Listen»: a flat choice
     * list under «Konstanten» (as Stammdaten › Auswahllisten keeps them, D-1474), not a framework node, and its switch `extendable` on.
     * The server asks this before it creates anything; the form asks the same through {@see self::$flacheListen} and its use site.
     */
    public function takesNewValues(int $nodeId, int $fieldId = 0): bool
    {
        $ziel = $nodeId > 0 ? $this->gemerkterKnoten($nodeId) : null;

        if ($ziel === null) {
            return false;
        }

        $this->offeredUnder([$nodeId]);

        // *Wie jede Einstellung: die Liste gibt die Vorgabe, das Feld (die Verwendungsstelle) entscheidet — Stefan 12.12.: «wir benutzen
        // Felder … aus'm Feldkatalog».*
        $feld = $fieldId > 0 ? $this->relations?->byId($fieldId) : null;
        $feld = $feld !== null && $feld->toNodeId === $nodeId ? $feld : null;
        $gesetzt = $feld !== null ? ($this->resolver?->forUseSite($feld, $ziel) ?? []) : ($this->resolver?->forNode($ziel) ?? []);

        return ($this->flacheListen[$nodeId] ?? false)
            && (($gesetzt[\Taxmod\Core\Model\NodeClass\Choice::EXTENDABLE] ?? null)?->value->asBool() ?? true);
    }

    /** Wie tief eine Konstantenauswahl hinabsteigt — eine Grenze gegen einen Fehler im Baum, keine des Modells (D-1477). */
    private const KONSTANTEN_TIEFE = 12;

    /**
     * @param array<int, list<Node>> $kinder
     * @param array<int, string>     $angebot
     */
    private function unterMitWeg(int $vater, string $weg, array $kinder, array &$angebot): void
    {
        foreach ($kinder[$vater] ?? [] as $kind) {
            $name               = $weg === '' ? $kind->name : $weg . ' › ' . $kind->name;
            $angebot[$kind->id] = $name;
            $this->unterMitWeg($kind->id, $name, $kinder, $angebot);
        }
    }

    private function typeOf(Node $target): ?SimpleType
    {
        $branch = $this->framework->branchOf($target);

        // ⚠️ **A constant is drawn as a reference, and [D-232](90-decision-log.md) is where that
        // comes from** — the branch decides where a value lives, and for `Constants` the value
        // **is** a reference to a node. So the type to draw is `node_ref` whatever the constant
        // happens to be called; nothing is read off its name.
        //
        // ⚠️ A `Model` target is a reference to a **record**, which has no simple type of its own
        // and no renderer either — it wants the summary renderer (D-106) and stays undrawn until
        // then, honestly rather than as a reference to the wrong kind of thing.
        if ($branch === Branch::Constants) {
            return SimpleType::NodeRef;
        }

        if ($branch !== Branch::DataTypes) {
            return null;
        }

        // ⚠️ **By the id the seed wrote down, never by the node's name** ([D-510](../../../docs/NewConcept/90-decision-log.md)).
        // *A name is a beschriftung and may change; [D-022](../../../docs/NewConcept/90-decision-log.md)
        // says node names are deliberately not unique, so a name could never have been a key. The
        // Notnagel — and the writing-back of the id — sits in {@see TypeNodes}, in one place.*
        $own = $this->typeNodes->typeOf($target->id);

        if ($own !== null) {
            return $own;
        }

        foreach (array_reverse($target->ancestorIds()) as $id) {
            $found = $this->typeNodes->typeOf($id);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }
}
