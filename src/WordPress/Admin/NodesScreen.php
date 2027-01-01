<?php declare(strict_types=1);

namespace Taxmod\WordPress\Admin;

use Taxmod\Core\Description\InputKind;
use Taxmod\Core\Event\Address;
use Taxmod\Core\Event\ControlPressed;
use Taxmod\Core\Exception\ConcurrentChange;
use Taxmod\Core\Exception\DomainError;
use Taxmod\Core\Exception\NodeNotFound;
use Taxmod\Core\Listing\ChoiceFilter;
use Taxmod\Core\Exception\NotYetStorable;
use Taxmod\Core\Model\Branch;
use Taxmod\Core\Model\Node;
use Taxmod\Core\Model\NodeClass\Contracts;
use Taxmod\Core\Model\NodeRecord;
use Taxmod\Core\Model\RecordStamp;
use Taxmod\Core\Model\RecordType;
use Taxmod\Core\Model\Relation;
use Taxmod\Core\Model\RelationKind;
use Taxmod\Core\Model\IdentitySpace;
use Taxmod\Core\Model\Label;
use Taxmod\Core\Model\EdgeColumn;
use Taxmod\Core\Model\Multiplicity;
use Taxmod\Core\Model\SeededRole;
use Taxmod\Core\Model\SettingCategory;
use Taxmod\Core\Model\SimpleType;
use Taxmod\Core\Model\TypedValue;
use Taxmod\Core\Renderer\Control;
use Taxmod\WordPress\Draw\ControlMarkup;
use Taxmod\WordPress\Draw\DialogMarkup;
use Taxmod\WordPress\Draw\Html;
use Taxmod\Core\Renderer\ChooserRenderer;
use Taxmod\WordPress\Draw\ConflictDialog;
use Taxmod\Core\Renderer\Dialog;
use Taxmod\Core\Renderer\FieldRowRenderer;
use Taxmod\Core\Renderer\HeadRenderer;
use Taxmod\WordPress\Draw\HintMarkup;
use Taxmod\WordPress\Draw\IconMarkup;
use Taxmod\WordPress\Draw\PickOpenerMarkup;
use Taxmod\WordPress\Draw\Markup;
use Taxmod\Core\Renderer\Level;
use Taxmod\Core\Renderer\PageSlot;
use Taxmod\Core\Renderer\Purpose;
use Taxmod\Core\Renderer\Section;
use Taxmod\Core\Renderer\LabelSlot;
use Taxmod\Core\Renderer\LabelsRenderer;
use Taxmod\Core\Renderer\SettingsRenderer;
use Taxmod\Core\Renderer\Submission;
use Taxmod\Core\Renderer\RenderedField;
use Taxmod\Core\Repository\Changelog;
use Taxmod\Core\Repository\FrameworkNodes;
use Taxmod\Core\Repository\TypeNodes;
use Taxmod\WordPress\Persistence\CatalogueBase;
use Taxmod\Core\Model\CatalogueRole;
use Taxmod\Core\Service\FieldCatalogue;
use Taxmod\Core\Service\ModelEditor;
use Taxmod\Core\Service\RestoreResult;
use Taxmod\Core\Service\DataEntry;
use Taxmod\Core\Service\Labels;
use Taxmod\Core\Service\Rendering;
use Taxmod\Core\Service\Tree;
use Taxmod\WordPress\Persistence\Transaction;
use Taxmod\WordPress\Plugin;

/**
 * The modelling screen: the tree on the left, the selected node on the right.
 *
 * ⚠️ **The split is [D-343](../../../docs/NewConcept/90-decision-log.md)**, and the layout table
 * holding it is scaffolding — a borderless table because that is the cheapest thing that will be
 * thrown away ([D-344](../../../docs/NewConcept/90-decision-log.md)). What survives is the split
 * itself, which the tree renderer will express properly.
 *
 * ⚠️ **It renders by returning a string** (`CD-8`). Nothing here echoes, which is what keeps the
 * output testable and stops half a page from being sent before an error is noticed.
 *
 * The order in {@see handlePost()} is the one the code standard prescribes and never varies:
 * **capability → nonce → validate → sanitize → act → escape on output** (`CD-5`).
 *
 * @see docs/NewConcept/20-interaction.md
 */
final class NodesScreen
{
    /** @var list<array{record: int, field: int, part: int, reason: string}> parts a save left out, for the ability's answer */
    private array $unwritten = [];

    private const ACTION = 'taxmod_node';

    /** D-1222: the layout field that names the node of the record — what the part is. */
    public const LABEL_NODE_FIELD = 'node';

    /**
     * The form field the record's values arrive under, as `taxmod_value[<relation id>]`.
     *
     * ⚠️ **Keyed by the relation, never by position.** A checkbox does not submit when it is unticked,
     * so parallel `relation_id[]` / `value[]` arrays would shift every later value onto the wrong
     * attribute — silently, and only in the rows somebody unticked.
     */
    private const VALUE_FIELD = 'taxmod_value';

    /**
     * Der **eigene Wert des Knotens** — die Wertzeile mit `relation_id = 0`
     * ([D-673](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Ein eigener Name und nicht `taxmod_value[0]`: **die Null ist keine Kantennummer**, sondern
     * ihre Abwesenheit. Sie in dieselbe Reihe zu stellen hiesse, dass jeder Leser dieser Maske erst
     * herausfinden muss, dass eine der Nummern keine ist.*
     */
    private const OWN_VALUE_FIELD = 'taxmod_own_value';

    /** A setting's own control, as `taxmod_setting[<key>]` — one row, one form, one key. */
    private const SETTING_FIELD = 'taxmod_setting';

    /**
     * Die Angaben einer **Feldzeile**, als `taxmod_field_setting[<Kanten-Id>][<Schlüssel>]`.
     *
     * ⚠️ **Ein eigener Vorsatz und je Zeile ein eigener Name** — *sein Befund: «kann es aber nicht mit
     * dem Speichern-Knopf in der Seite speichern». **Gemessen:** jede der Feldzeilen schickte ihre
     * Multiplizität als `taxmod_setting[multiplicity]`, und in **einem** Seitenformular wäre das eine
     * Angabe für sechzig Zeilen — die letzte hätte gewonnen. Deshalb trägt der Vorsatz die Kanten-Id,
     * genau wie {@see self::VALUE_FIELD} es längst tut.*
     *
     * ⚠️ *Und nicht in {@see self::SETTING_FIELD} hineingeschachtelt: dort liegen die Angaben des
     * **Knotens**, und ein Zahlenschlüssel neben `range_min` ist genau die Verwechslung, die der
     * Kommentar an {@see self::NAME_FIELD} beschreibt.*
     */
    private const ROW_SETTING_FIELD = 'taxmod_field_setting';

    /**
     * Where an attribute's new name is submitted, keyed by relation id.
     *
     * ⚠️ **Its own prefix rather than sharing the settings one**, because two different kinds of
     * thing under one name — `taxmod_setting[multiplicity]` beside `taxmod_setting[418]` — is how a
     * numeric key ends up read as a setting key by whoever maintains this next.
     */
    private const NAME_FIELD = 'taxmod_field_name';

    /** Where the labels panel submits its texts, keyed by role. */
    private const LABEL_FIELD = 'taxmod_label';

    /**
     * What `taxmod_collapsed` says when somebody deliberately unfolded **everything**.
     *
     * ⚠️ **A word rather than an empty value, because an empty value cannot be told from an absent
     * one.** *The tree now starts folded ([list row 60](../../../docs/NewConcept/97-implementation-plan.md#the-working-list)),
     * so «no parameter» has to mean «fresh page» — and `add_query_arg` drops an empty string, which
     * would turn *I opened all of it* back into *I have not touched it* on the very next click.*
     *
     * ⚠️ *Not a translated string and not user-visible: it is a token in a URL, so `AR-2` does not
     * reach it. It is read back through `absint()`, which makes it `0` and drops it — the marker
     * needs no case of its own.*
     */
    private const ALL_EXPANDED = 'none';

    /**
     * Der Faltzustand, wie ihn die Links dieser Seite tragen müssen.
     *
     * ⚠️ **Er steht hier, weil eine frische Seite ihn sonst in keinem Link trägt** und der nächste
     * Klick die Vorgabe neu berechnet — *«wenn ich zwischen zwei Knoten arbeite und dauernd die Äste
     * zugehen, das ist ziemlich nervig»*. {@see render()} füllt ihn, {@see backTo()} greift darauf
     * zurück, wenn die Anfrage selbst nichts mitbringt.
     *
     * ⚠️ *`null` heisst «`render()` lief nicht» — das ist der POST-Weg, und dort trägt das Formular den
     * Zustand ({@see submissionFor()}), weshalb er dort auch nicht von hier kommen darf.*
     */
    private ?string $foldStateForLinks = null;

    /** What this drawing took, part by part (Ladezeit S0); the detail half adds its blocks (S4). */
    private ?DrawingTimes $times = null;

    /**
     * One block of the detail half, measured when the developer mode asks for it.
     *
     * @param callable(): string $draw
     */
    private function block(string $name, callable $draw): string
    {
        return $this->times === null ? $draw() : $this->times->measure(sprintf(/* translators: %s: a block of the node page */ __('Detail: %s', 'taxmod'), $name), $draw);
    }

    /**
     * Für welchen Knoten der Weg schon einmal geöffnet wurde.
     *
     * ⚠️ **Er trennt «ich habe den Knoten gerade gewählt» von «ich sehe ihn schon die ganze Zeit an»**
     * — und ohne diese Trennung gewinnt die Vorgabe gegen eine ausdrückliche Handlung: der Benutzer
     * klappt einen Ast zu, in dem der gewählte Knoten liegt, und {@see render()} macht ihn im selben
     * Aufruf wieder auf ([D-612](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Die Zeile, die ihn aufmacht, bleibt richtig ([D-480](../../../docs/NewConcept/90-decision-log.md),
     * [D-615](../../../docs/NewConcept/90-decision-log.md): die **Knoten**-Angabe öffnet einen Weg).
     * Sie greift nur noch beim **Wechsel** der Auswahl, denn genau dann ist der Weg neu.*
     *
     * ⚠️ *`null` heisst «keine Auswahl» — dann gibt es auch nichts zu öffnen.*
     */
    private ?string $openedPathForLinks = null;

    /**
     * Was eine Modulseite fest vorgibt, wenn sie diese Seite einbettet (D-1574): Umstand ⇒ Wert, nur als Rückfall hinter der Adresse.
     *
     * @var array<string, string>
     */
    private array $embedded = [];

    /** Der Name des Merkers in der Adresse. */
    private const OPENED_FOR = 'taxmod_open_for';

    /**
     * Welche Feldzeilen ihren Einstellungsbereich offen zeigen — Kanten-Ids, mit Komma.
     *
     * ⚠️ **Ein Umstand und kein Modellzustand** ([D-389](../../../docs/NewConcept/90-decision-log.md)):
     * *wer gerade wohin sieht, gehört in die Adresse und nicht in die Datenbank. Er reist deshalb mit
     * {@see self::circumstances()}, damit ein Speichern die Zeile nicht wieder zuklappt.*
     *
     * ⚠️ **Und er ist der ganze skriptfreie Weg** ([D-666](../../../docs/NewConcept/90-decision-log.md)):
     * *der Knopf schickt `toggle_field_settings`, die Weiterleitung setzt diesen Parameter, und die
     * Seite zeichnet die Zeile aufgeklappt neu. **Ein Seitenaufruf ist die einfachste Form von
     * «nachfordern»** und braucht kein Skript.*
     */
    private const OPEN_ROWS = 'taxmod_open_rows';
    private const SCOPE = 'taxmod_scope';
    private const HOST = 'taxmod_host';
    private const SCOPED_TAB = 'taxmod_scoped_tab';

    /** Welche Seite der Datensätze gezeigt wird — eine Zahl oder `last` ([D-763](../../../docs/NewConcept/90-decision-log.md)). */
    private const RECORD_PAGE = 'taxmod_record_page';

    /** Der Filter der Satztabelle — Kante ⇒ Zeichen, als ein Parameter ([D-768](../../../docs/NewConcept/90-decision-log.md)). */
    private const RECORD_FILTER = 'taxmod_record_filter';

    /** Der Satz, den die Vorschau zeigt und bearbeitet — gewählt in der Tabelle darunter ([D-785](../../../docs/NewConcept/90-decision-log.md)). */
    private const PREVIEW_RECORD = 'taxmod_preview_record';

    /** D-1590 (2): the record just made with «New record» under a filter — its form shows the filter's values as a suggestion. */
    private const SUGGEST_FOR = 'taxmod_suggest_for';

    /** Where a record edited on a module's page goes back to after an act (D-1025). */
    private const RETURN_TO = 'taxmod_return';

    /** Marks a save sent by the autosave in the background: answered as JSON instead of a redirect ([D-1089](../../../docs/NewConcept/90-decision-log.md)). */
    public const QUIET = 'taxmod_quiet';

    /** The versions a record form read — record and parts, `id:version,…` (D-1148). */
    public const RECORD_VERSIONS = 'taxmod_record_versions';

    /** The key of a conflicting save kept for «Save mine anyway» (D-1148). */
    private const CONFLICT = 'taxmod_conflict';

    /** The key under which the complaints of the last act wait for the page (plan step 5, D-632). */
    private const COMPLAINTS = 'taxmod_complaints';

    /**
     * The acts a background save may finish without a new page: they only write values the form already shows (D-1089).
     *
     * ⚠️ *Every other act changes what the page is made of (a new record, a row, a move) and still sends the page to its address.*
     */
    private const QUIET_ACTS = ['put_setting', 'save_record'];

    /** D-1550: admin-ajax — the fields of a node, for a field choice refilled on the page. */
    public const NODE_FIELDS_ACTION = 'taxmod_node_fields';

    /** D-1552: admin-ajax answering the values a field takes when it chooses from a list. */
    public const FIELD_VALUES_ACTION = 'taxmod_field_values';

    /** Ein Satz, der über seinen Link geöffnet wird — der Knoten dazu wird beim Öffnen nachgeschlagen (D-852). */
    private const OPEN_RECORD = 'taxmod_open_record';

    /** D-1483: `(?string $url, int $recordId, int $nodeId)` — the page of the module that owns a record, for every record link. */
    public const RECORD_HOME_FILTER = 'taxmod_record_home';

    /** D-1666: `(string $url, int $nodeId, string $page)` — where a module page makes a record of the node; empty draws no link (Design-Crawl 09.12.). */
    public const RECORD_CREATE_FILTER = 'taxmod_record_create_url';

    /** Der Akt, der eine Feldzeile auf- oder zuklappt. */
    private const TOGGLE_ROW_SETTINGS = 'toggle_field_settings';

    /**
     * Der Aufklappzustand nach diesem Akt — `false` heisst «unberührt», `null` heisst «alles zu».
     *
     * ⚠️ *Drei Zustände, weil zwei nicht reichen: «unberührt» muss den mitgeschickten Umstand
     * fortschreiben, «alles zu» muss ihn löschen. Derselbe Unterschied, den {@see self::ALL_EXPANDED}
     * für den Faltzustand des Baums nötig gemacht hat.*
     */
    private string|false|null $openRowsAfterAct = false;

    /** Der Filter nach diesem Akt — `false` «unberührt», `null` «kein Filter» (D-768), dieselben drei Zustände wie oben. */
    private string|false|null $filterAfterAct = false;

    /**
     * Ein Artwechsel, der auf seine Bestätigung wartet — `<Kante>:<Art>:<Sätze>:<Werte>`.
     *
     * ⚠️ **[D-699](../../../docs/NewConcept/90-decision-log.md), sein Wort:** *«einen hinweis geben und der
     * benutzer muss bestätigen die daten werden gelöscht und das setting bekommt neue».* *Wird ein Feld
     * mit Benutzersätzen eine Einstellung, wandert nichts: die Seite sagt, wie viele Sätze in den Schatten
     * gehen, und die Zeile bekommt einen Haken. Erst mit ihm wechselt die Art. Derselbe skriptfreie Weg
     * wie die Sperre aus D-689 und der Aufklapper aus D-666.*
     */
    private const KIND_PENDING = 'taxmod_kind_pending';

    private string|false $kindPendingAfterAct = false;

    /**
     * Ein Umzug unter `Primitives` oder `Settings`, der auf seine Bestätigung wartet — `<Knoten>:<Ziel>:<Sätze>:<Werte>`.
     *
     * ⚠️ **[D-701](../../../docs/NewConcept/90-decision-log.md), sein Beschluss:** *«Fall 1 bleibt ganz,
     * Fall 2 wird gezeigt der benutzer muss bestätigen».* *Einträge ohne Verwender haben unter `Primitives`
     * keinen Ort; die Seite zeigt ihre Zahl und einen Knopf, und erst der Knopf zieht um.*
     */
    private const MOVE_PENDING = 'taxmod_move_pending';

    /** Das Feld, mit dem der zweite Umzugsakt sagt «ich habe es gelesen». */
    private const MOVE_CONFIRM = 'taxmod_move_confirm';

    private string|false $movePendingAfterAct = false;

    /**
     * Ein Umzug, der geerbte Felder kostet und auf seine Bestätigung wartet — `<Knoten>:<Ziel>` (D-155, F47).
     *
     * *Die Liste wird auf der Seite neu gerechnet, nicht durch die Adresse getragen: Namen und Zahlen ändern sich, die zwei Nummern nicht.*
     */
    private const MOVE_LOSES = 'taxmod_move_loses';

    /** Das Feld, mit dem der Umzugsakt sagt «die wegfallenden Felder habe ich gelesen». */
    private const MOVE_CONFIRM_FIELDS = 'taxmod_move_confirm_fields';

    private string|false $moveLosesAfterAct = false;

    /** Stands in for the chosen locale until the browser puts the real one in its place. */
    private const LOCALE_MARKER = '__taxmod_locale__';

    /**
     * The icons a node may be given — **Dashicon keys, without the `dashicons-` prefix**.
     *
     * ⚠️ **An icon is picked from an allow-list, never typed** — D-251, and
     * [harvest 02](../../../docs/NewConcept/_harvest/02-settings-page.md): *Settings — Tree icons.
     * An allow-list of the icons that may be assigned on a node. 39 icons, most enabled.*
     *
     * ⚠️ **The owner: *for now this should simply be the stock WordPress offers.*** So the list is
     * WordPress's Dashicons and it lives **here**, at the boundary, because Dashicons are a
     * WordPress fact — the core knows only that an icon is a key. **Curating it in Settings**
     * (*unchecking an icon hides it from pickers*) is the next step, not this one.
     */
    private const ICONS = [
        'marker', 'location', 'flag', 'star-filled', 'yes-alt', 'warning', 'info',
        'category', 'tag', 'archive', 'portfolio', 'index-card', 'id', 'clipboard',
        'admin-generic', 'admin-tools', 'admin-settings', 'screenoptions', 'forms',
        'list-view', 'editor-ul', 'editor-ol', 'editor-table', 'chart-bar', 'chart-pie',
        'media-default', 'media-document', 'media-spreadsheet', 'images-alt2',
        'cart', 'products', 'tickets-alt', 'money-alt', 'building', 'store',
        'groups', 'businessman', 'hammer', 'art', 'lightbulb', 'palmtree', 'shield',
    ];

    public function __construct(
        private readonly ModelEditor $editor,
        private readonly Tree $tree,
        private readonly Labels $labels,
        private readonly DataEntry $data,
        private readonly FrameworkNodes $framework,
        private readonly Rendering $rendering,
        // ⚠️ **Here so an act can have a number** ([list row 45](../../../docs/NewConcept/97-implementation-plan.md#the-working-list)).
        // *The screen does not write history — the services do — but it is the only place that knows
        // where **one act** starts and ends, which is what a change number means. And it has to be
        // the **same** object the services hold: seven `new WpdbChangelog(…)` in `Plugin` are now one
        // ({@see \Taxmod\WordPress\Plugin::changelog()}).*
        private readonly Changelog $changelog,
        // ⚠️ **Nur für die Vorauswahl im Feldziel-Dialog.** *Auf sein Wort: «das ist schon richtig
        // das der data types ast bei fields als default ast übergeben werden soll am besten noch
        // text als knoten». Der Weg dorthin geht über `SimpleType::Text` und die Klasse in
        // `nodes.implemented_by` — **nicht über den Namen des Knotens**, den er umbenennen darf
        // (`CD`-Verbot: kein Sonderfall über einen Anzeigenamen).*
        private readonly ?TypeNodes $types = null,
        /**
         * Schreibt Attribute in das Einstellungsmodell — Schritt 5 des Bauplans
         * ([D-712](../../../docs/NewConcept/90-decision-log.md)). *Fehlt er, schreibt die Seite noch
         * wie bis Schritt 4: in Einstellungskanten und Sätze.*
         */
        private readonly ?\Taxmod\Core\Service\SettingsEditor $attributes = null,
    ) {
    }

    /**
     * Whether a field's chosen value is a record (D-812) — the question the drawing asks, for a module that reads the node
     * ([D-1487](../../../docs/NewConcept/90-decision-log.md)): «Modell» names its type `node_ref` and still holds records.
     */
    public function choosesRecords(Relation $relation, ?SimpleType $type): bool
    {
        return $relation->kind === RelationKind::Aggregation && ($type === null || $this->rendering->referencesRecords($relation));
    }

    /**
     * Die Felder eines Knotens mit ihrem einfachen Typ — für die Abilities, aus demselben Zeichenlauf wie die Maske ([D-911](../../../docs/NewConcept/90-decision-log.md)).
     *
     * @return list<array{relation: Relation, type: SimpleType|null, addons: list<string>}> `addons`: the names of the add-ons chosen at the edge
     */
    public function fieldsWithTypes(int $nodeId): array
    {
        $felder = $this->editor->fieldsOf($nodeId);
        $types  = $this->rendering->typesFor($felder);
        $addons = $this->rendering->addonNamesAt($felder);

        return array_map(static fn (Relation $r): array => ['relation' => $r, 'type' => $types[$r->id] ?? null, 'addons' => $addons[$r->id] ?? []], $felder);
    }

    /**
     * Any fields with their simple type — the field list across all nodes (konzept.md §8 M-b), from the same reads as {@see fieldsWithTypes()}.
     *
     * @param  list<Relation> $relations
     * @return array<int, SimpleType|null> relation id => type
     */
    public function typesOfFields(array $relations): array
    {
        return $this->rendering->typesFor($relations);
    }

    /**
     * The stored values of these fields that their validators would refuse if written again — the measure of what D-1549 now refuses
     * on rows of a list and fields of a part, which went past every validator before. Reads, never writes.
     *
     * @param  list<Relation> $relations
     * @param  \Closure(list<int>): array<int, list<\Taxmod\Core\Model\RelationRecord>> $valuesOn the stored values of the named fields, by record
     * @return list<array{field: int, record: int, value: string, complaint: string}>
     */
    public function storedValuesRefused(array $relations, \Closure $valuesOn): array
    {
        $pruefer = [\Taxmod\Core\Addon\RangeValidator::NAME, \Taxmod\Core\Addon\ShapeValidator::NAME, \Taxmod\Core\Addon\SyntaxValidator::NAME];
        $namen   = $this->rendering->addonNamesAt($relations);
        $geprueft = [];

        foreach ($relations as $r) {
            if (array_intersect($namen[$r->id] ?? [], $pruefer) !== []) {
                $geprueft[$r->id] = $r;
            }
        }

        $aus = [];

        foreach ($valuesOn(array_keys($geprueft)) as $recordId => $werte) {
            foreach ($werte as $wert) {
                foreach ($this->rendering->complaintsFor($geprueft[$wert->relationId], $wert->value) as $complaint) {
                    $aus[] = ['field' => $wert->relationId, 'record' => (int) $recordId, 'value' => (string) $wert->value->rawValue(), 'complaint' => $this->complaintText($complaint)];
                }
            }
        }

        return $aus;
    }

    /**
     * {@see choosesRecords()} for many fields in one batch (`CD-7`).
     *
     * @param  list<Relation>               $relations
     * @param  array<int, SimpleType|null>  $types from {@see typesOfFields()}
     * @return array<int, true> relation id => chooses records, only those that do
     */
    public function recordChoosersAmong(array $relations, array $types): array
    {
        $fragen = array_values(array_filter($relations, static fn (Relation $r): bool => $r->kind === RelationKind::Aggregation && ($types[$r->id] ?? null) !== null));
        $mit    = $this->rendering->referencingRecords($fragen);
        $aus    = [];

        foreach ($relations as $r) {
            if ($r->kind === RelationKind::Aggregation && (($types[$r->id] ?? null) === null || ($mit[$r->id] ?? false))) {
                $aus[$r->id] = true;
            }
        }

        return $aus;
    }

    /**
     * Ein Satz zum Bearbeiten an fremder Stelle — die Seite «Admin» der Vorschau samt «Speichern», für ein Modul ([D-1025](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Sein Wort: «warum springt er zum bearbeiten in den tax wir haben doch die renderer dafür». Dieselbe Zeichnung und derselbe
     * Akt wie in der Vorschau; nur der Rückweg ist `$returnTo`, damit man nach dem Speichern dort bleibt, wo man war.*
     */
    /**
     * @param list<string|list<string>> $toolbar the module's own button groups, after «Save» (D-1308)
     * @param array<int, int|list<int>> $roots   relation id → the roots its choice offers, read from a structure setting (D-1546)
     */
    public function recordEditor(int $recordId, string $returnTo, array $toolbar = [], array $roots = []): string
    {
        $satz   = $this->data->find($recordId) ?? throw new \InvalidArgumentException("No record {$recordId}.");
        $knoten = $this->editor->find($satz->nodeId) ?? throw new \InvalidArgumentException("No node {$satz->nodeId}.");
        $felder = $this->editor->fieldsOf($knoten->id);

        if ($felder === []) {
            return '';
        }

        $held = [];

        foreach ($this->data->valuesOf($recordId) as $wert) {
            $held[$wert->relationId] = $wert->value;
        }

        $claimed  = $this->claimedFields($recordId, $knoten->id);
        $resolved = $this->rendering->settingsForUseSites($felder);
        $formId   = 'taxmod-preview-record-' . $recordId;
        $shown    = array_values(array_filter($this->rendering->previewVisibilityFor($felder, $resolved)['shown'], static fn (Relation $one): bool => ! isset($claimed[$one->id])));

        // ⚠️ *Auf der Seite eines Moduls steht weder der gemeinsame Auswahlbaum noch die Vorlage der Satzdialoge — also zeichnet der
        // Editor beides selbst (D-1135). Sein Befund an der Platzart: «teile platzart kann ich nicht auswählen» — der Dialog war leer.*
        // ⚠️ *Gleiche Satzdialoge einmal als Vorlage am Ende des Editors, grosse nur als Adresse (D-866, D-898). Gemessen 13.12. an Revision
        // 43508: 48 Dialoge = 682 KB von 1 MB, 21× derselbe «Wählen: Einheit» — Stefan: «Dialoge erst bei Klick».*
        $koerper = new \Taxmod\Core\Renderer\SharedBodies();

        // Picture upload (Stefan 2026-12-28): the record the mask names its pictures after, read by assets/picture-upload.js.
        return '<div class="taxmod-preview-side taxmod-record-editor" id="taxmod-preview-edit" data-taxmod-picture-record="' . $recordId . '">'
            // A22: on a module's page the refused save comes back here — the same dialog, and «anyway» comes back here too.
            . $this->conflictDialog($knoten->id, $returnTo)
            // Earth r84: a refused save comes back to the module's page — its words stand here, not only in the address.
            . $this->refusalOnModulePage()
            // A22, D-089: who else has this record open — advisory only.
            . EditPresence::notice($recordId)
            . self::reviewNote($recordId)
            // D-1308: the save above the form, as the toolbar.
            . '<div class="taxmod-preview-acts">' . Bar::buttons([ControlMarkup::actsForm(
                $formId,
                new Submission(
                    admin_url('admin-post.php'),
                    [
                        'action'         => self::ACTION,
                        'id'             => (string) $knoten->id,
                        'node_record_id' => (string) $recordId,
                        self::RECORD_VERSIONS => $this->stampFor($recordId),
                        '_taxmod_nonce'  => wp_create_nonce(self::ACTION . '_' . $knoten->id),
                        self::RETURN_TO  => $returnTo,
                    ]
                ),
                [Control::saving('do', 'save_record', __('Save', 'taxmod'), __('Write these values', 'taxmod'))->at(Address::ofRecord($knoten->id, $recordId)), $this->moveRecordControl($satz, $knoten)]
            ), ...$toolbar]) . '</div>'
            // On a module's page the fields it shows in the head are not drawn again (Stefan 2027-01-01); the modeller's own preview keeps them.
            . $this->claimedRows($recordId, $felder, array_filter($claimed, static fn (array $claim): bool => ! ($claim['head'] ?? false)))
            . $this->presetsLine($knoten, $recordId, [self::RETURN_TO => $returnTo])
            . \Taxmod\WordPress\Draw\Markup::of($this->rendering->withRootsAt(self::rootLists($roots))->withSharedRecordBodies($koerper)->withoutSharedPicker()->withPartActs(__('Add row', 'taxmod'), __('Remove this row', 'taxmod'), __('Add several', 'taxmod'), __('Insert a row below this one', 'taxmod'), __('Remove from this list — the record itself stays', 'taxmod'))
                ->withRecordLinks(fn (int $andererSatz, int $knoten = 0, int $eigener = 0): string => $this->recordAddress($andererSatz, $knoten, $eigener))
                // ⚠️ *Ohne die Adresse blieb ein Sprung (D-769) im Formular eines Moduls eine leere Zeile — gemessen an Satz 46700, «Kompatibilität».*
                ->withJumps($this->jumpAddress(...), __('Open the matching records', 'taxmod'))
                ->withRecordCreation(...$this->recordCreation())
                ->nodeAsForm(
                    $knoten,
                    $shown,
                    $this->rendering->previewValuesFor($felder, $resolved, $held),
                    Purpose::Edit,
                    self::VALUE_FIELD . '[' . $recordId . ']',
                    $this->localeFromRequest(),
                    Level::Admin,
                    true,
                    // D-1278: a module's edit form is not the preview of D-748 — it is a form, one field under the other,
                    // never the one-row table a node chose for showing its records (his finding at «Mäuse»).
                    $this->rendering->editContainerFor($knoten),
                    $this->rendering->partsOfRecord($recordId, $felder),
                    formId: $formId,
                    recordId: $recordId,
                    addable: $this->compactFields($knoten, $shown, $held),
                    addWords: ['add' => __('+ Setting', 'taxmod'), 'remove' => __('Remove this setting', 'taxmod'), 'choose' => __('— choose —', 'taxmod')],
                ))
            . \Taxmod\WordPress\Draw\SharedTemplates::of($koerper->bodies(), new \Taxmod\WordPress\Draw\EdgeDrawer(), $this->grosseKoerperAuslagern(...))
            // Picture upload (Stefan 2026-12-28): the mask «+ media library» at a picture list opens first.
            . \Taxmod\WordPress\Media\PictureUpload::dialog()
            . '</div>' . RecordPick::words();
    }

    /**
     * D-1571: where the node's group property «compact form» is on, its optional fields with a simple value or a choice — relation
     * id → true while empty, false once filled. Required fields, settings and fields with parts of their own always show.
     *
     * @param list<Relation>              $shown
     * @param array<int, TypedValue>      $held
     * @return array<int, bool>
     */
    private function compactFields(Node $node, array $shown, array $held): array
    {
        if (! isset(\Taxmod\WordPress\ModelDoor::properties()[\Taxmod\WordPress\Plugin::FORM_COMPACT])
            || ((new \Taxmod\WordPress\ModelDoor())->propertiesOf([$node->id], \Taxmod\WordPress\Plugin::FORM_COMPACT)[$node->id] ?? false) !== true) {
            return [];
        }

        $types = $this->rendering->typesFor($shown);
        $out   = [];

        foreach ($shown as $relation) {
            $plain = isset($types[$relation->id]) || $relation->kind === RelationKind::Aggregation;

            if ($relation->multiplicity->requiresOne() || $relation->isSetting() || ! $plain || $relation->multiplicity->allowsMany()) {
                continue;
            }

            $out[$relation->id] = ! isset($held[$relation->id]) || $held[$relation->id]->isNothing();
        }

        return $out;
    }

    /**
     * Parts in a reader's view ordered by the «Rang in Stücklisten» of the record each part points at (D-1341): the rank is a group
     * property (D-1259), inherited, so one setting at «Widerstände» orders every bill of materials. Parts without a rank keep their
     * stored order behind the ranked ones. Three queries for any number of parts (CD-7).
     *
     * @param array<int, list<array{id: int, nodeId: int, werte: array<int, TypedValue>, teile: array}>> $parts relation id → parts
     * @return array<int, list<array{id: int, nodeId: int, werte: array<int, TypedValue>, teile: array}>>
     */
    public static function rankedParts(array $parts): array
    {
        $target = [];

        foreach ($parts as $list) {
            foreach ($list as $part) {
                foreach ($part['werte'] as $value) {
                    if ($value->reference !== null && $value->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Record) {
                        $target[$part['id']] = $value->reference;

                        break;
                    }
                }
            }
        }

        if ($target === [] || ! isset(\Taxmod\WordPress\ModelDoor::properties()[\Taxmod\WordPress\Plugin::BOM_RANK])) {
            return $parts;
        }

        $nodeOf = [];

        foreach ((new \Taxmod\WordPress\Persistence\WpdbRecordRepository())->byIds(array_values(array_unique($target))) as $id => $record) {
            $nodeOf[$id] = $record->nodeId;
        }

        $ranks = $nodeOf === [] ? [] : (new \Taxmod\WordPress\ModelDoor())->propertiesOf(array_values(array_unique($nodeOf)), \Taxmod\WordPress\Plugin::BOM_RANK);
        $rank  = static fn (array $part): int => $ranks[$nodeOf[$target[$part['id']] ?? 0] ?? 0] ?? PHP_INT_MAX;

        foreach ($parts as $relationId => $list) {
            $order = array_flip(array_column($list, 'id'));
            usort($list, static fn (array $a, array $b): int => [$rank($a), $order[$a['id']]] <=> [$rank($b), $order[$b['id']]]);
            $parts[$relationId] = $list;
        }

        return $parts;
    }

    /**
     * The fields a module changes only through its own dialog (D-1334), checked: a field of the node, a label, an address.
     *
     * @return array<int, array{label: string, url: string, head: bool}> relation id → the module's button
     */
    private function claimedFields(int $recordId, int $nodeId): array
    {
        $asked  = $recordId > 0 ? apply_filters(\Taxmod\WordPress\Plugin::CLAIMED_FIELDS_FILTER, [], $recordId, $nodeId) : [];
        $fields = [];

        foreach ($this->editor->fieldsOf($nodeId) as $relation) {
            $fields[$relation->id] = true;
        }

        $out = [];

        foreach (is_array($asked) ? $asked : [] as $relationId => $claim) {
            $label = is_array($claim) ? trim((string) ($claim['label'] ?? '')) : '';
            $url   = is_array($claim) ? (string) ($claim['url'] ?? '') : '';

            // An empty address: read-only without a button, the module's page offers the dialog itself (Stefan 2026-11-18, «Rolle wechseln» doppelt).
            if (isset($fields[(int) $relationId]) && $label !== '') {
                // Stefan 2027-01-01 («es soll sich in den gesamten Kopf integrieren»): a claim the module shows in the page's head is
                // not drawn again in the form — still read-only, and the save still leaves it alone.
                $out[(int) $relationId] = ['label' => $label, 'url' => $url, 'head' => is_array($claim) && ($claim['head'] ?? false) === true];
            }
        }

        return $out;
    }

    /**
     * A claimed field as the record shows it, with the module's button instead of a control (D-1334).
     *
     * @param list<Relation>                                 $felder
     * @param array<int, array{label: string, url: string, head?: bool}> $claimed
     */
    private function claimedRows(int $recordId, array $felder, array $claimed): string
    {
        $relations = array_values(array_filter($felder, static fn (Relation $r): bool => isset($claimed[$r->id])));

        if ($relations === []) {
            return '';
        }

        $words = $this->fieldTexts([$recordId], $relations);
        $rows  = '';

        foreach ($relations as $relation) {
            $rows .= '<p class="taxmod-claimed-field"><strong>' . esc_html($relation->name) . ':</strong> '
                . esc_html((string) ($words[$relation->id][$recordId] ?? '—'))
                . ($claimed[$relation->id]['url'] === '' ? '' : ' ' . ListPage::button($claimed[$relation->id]['label'], $claimed[$relation->id]['url'])) . '</p>';
        }

        return '<div class="taxmod-claimed-fields">' . $rows . '</div>';
    }

    /**
     * admin-ajax `taxmod_node_fields` (D-1550): the fields of the node just chosen, so a field choice refills without a save.
     * Capability → nonce → validate → answer (CD-5); read only.
     */
    public function nodeFields(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            wp_send_json_error(['message' => __('Not allowed.', 'taxmod')], 403);
        }

        check_ajax_referer(self::NODE_FIELDS_ACTION, 'nonce');
        $node = absint(wp_unslash($_GET['node'] ?? 0));
        $kind = absint(wp_unslash($_GET['kind'] ?? 0));
        $out  = [];

        // D-1552: a row's kind names the node whose fields it offers; a kind naming none keeps the rule's node.
        if ($kind > 0) {
            $node = $this->rendering->nodeOfKind($kind, absint(wp_unslash($_GET['key'] ?? 0)), absint(wp_unslash($_GET['from'] ?? 0))) ?: $node;
        }

        foreach ($node > 0 ? $this->rendering->fieldNamesOf($node) : [] as $id => $name) {
            $out[] = ['id' => (string) $id, 'name' => $name];
        }

        wp_send_json_success($out);
    }

    /**
     * admin-ajax `taxmod_field_values` (D-1552): what the field just chosen in a filter row takes — a list of values where it
     * chooses from a list, else nothing (one line). Capability → nonce → validate → answer (CD-5); read only.
     */
    public function fieldValues(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            wp_send_json_error(['message' => __('Not allowed.', 'taxmod')], 403);
        }

        // The same read-only question family as the field list: the page asks with the field choice's own address (D-1550).
        check_ajax_referer(self::NODE_FIELDS_ACTION, 'nonce');
        $field = absint(wp_unslash($_GET['field'] ?? 0));
        $out   = [];

        foreach ($this->rendering->valueOptionsOf($field) as $id => $word) {
            $out[] = ['id' => (string) $id, 'name' => $word];
        }

        wp_send_json_success($out);
    }

    /**
     * Roots as a module hands them in — one id or a list per relation — as lists of positive ids (D-1546).
     *
     * @param array<int, mixed> $roots
     * @return array<int, list<int>>
     */
    private static function rootLists(array $roots): array
    {
        $out = [];

        foreach ($roots as $relation => $ids) {
            $ids = array_values(array_unique(array_filter(array_map('absint', is_array($ids) ? $ids : [$ids]))));

            if ((int) $relation > 0 && $ids !== []) {
                $out[(int) $relation] = $ids;
            }
        }

        return $out;
    }

    /**
     * The modeller's own controls for some fields of a node, for a module's form (D-1250): the same renderer, type and
     * converter as in the record editor, so a quantity is the unit-value field it is everywhere else. Values come from
     * `$recordId`, or `$values` (as a person would type them, «10 St») where there is no record yet; a missing value stays empty.
     *
     * @param list<int>          $relations
     * @param array<int, string> $values    characters by relation id, for a record not yet written
     * @param array<int, int|list<int>> $roots relation id → a node below the field's target, the only branch offered (D-1298), or several (D-1546)
     * @param list<int>          $required  relations whose choice the form demands an answer for, though the model allows none
     * @return array<int, string> relation id → control markup, escaped; posted as `prefix[relation id]`
     */
    public function fieldControls(int $nodeId, array $relations, string $prefix, string $formId = '', int $recordId = 0, array $values = [], array $roots = [], array $required = []): array
    {
        $gefragt = array_flip($relations);
        $felder  = array_values(array_filter($this->editor->fieldsOf($nodeId), static fn (Relation $r): bool => isset($gefragt[$r->id])));

        // D-1298: only in memory and only for this form — the field keeps its target; a root outside it is not narrowed to.
        // D-1546: one root narrows the target as before; several stay a filter on the choice (withRootsAt below).
        $roots  = self::rootLists($roots);
        $felder = array_map(
            static fn (Relation $r): Relation => count($roots[$r->id] ?? []) === 1 && $roots[$r->id][0] !== $r->toNodeId
                && in_array($roots[$r->id][0], (new \Taxmod\WordPress\Persistence\WpdbNodeRepository())->subtreeIds($r->toNodeId), true)
                ? $r->retargetedTo($roots[$r->id][0], $r->kind)
                : $r,
            $felder
        );
        $several = array_filter($roots, static fn (array $ids): bool => count($ids) > 1);

        if ($felder === []) {
            return [];
        }

        $held = [];

        foreach ($recordId > 0 ? $this->data->valuesOf($recordId) : [] as $wert) {
            $held[$wert->relationId] ??= $wert->value;
        }

        $typed = array_filter(array_map(static fn (mixed $one): string => is_array($one) ? '' : (string) $one, $values), static fn (string $one): bool => $one !== '');

        foreach ($typed === [] ? [] : $this->rendering->valuesFrom($felder, $typed) as $relationId => $value) {
            $held[$relationId] = $value;
        }

        $out = [];

        // D-1274: on a module's page there is neither the shared dialog template nor the shared tree, so the controls draw both
        // themselves, like the record editor (D-1135); with a stub only, the manufacturer dialog showed nothing but «—».
        // D-1298: a module's form asks for these fields to fill them in, so a node reference is a choice here even where the chain chose
        // `reference` for showing it.
        $rendering = $this->rendering->withRootsAt($several)->withoutSharedRecordBodies()->withoutSharedPicker()->withRecordCreation(...$this->recordCreation())
            ->withChoiceAt(array_map(static fn (Relation $r): int => $r->id, $felder))->withRequiredAt(array_map('absint', $required));

        // D-1538: a part field (a unit value) shows the part the record holds, addressed by its id, as the record editor does.
        // A part handed in, in the form typed() gives back, stands in its controls instead — a form drawn again after a GET keeps them.
        $parts = $this->partsFromTyped($felder, $values) + ($recordId > 0 ? $this->rendering->partsOfRecord($recordId, $felder) : []);

        foreach ($rendering->fieldsFor($felder, $held, Purpose::Edit, $prefix, $this->localeFromRequest(), Level::Admin, true, $formId, parts: $parts, recordId: $recordId) as $field) {
            // D-1715: the field's help from the Feldkatalog stands beside its control, as in the record form (D-662) — a module's form
            // has no row to carry it.
            $out[$field->relation->id] = \Taxmod\WordPress\Draw\Markup::of($field->result) . HintMarkup::icon($field->hint);
        }

        // D-1271: a chooser among these controls may create a record from its dialog; the address rides with the first control.
        if ($out !== []) {
            $first       = array_key_first($out);
            $out[$first] .= RecordPick::words();
        }

        return $out;
    }

    /**
     * What was typed into those controls, as raw values for `taxmod/write-data` — the converter's way back, so «10 St» is
     * stored as the unit value it means. An empty field is left out: unanswered, never a made-up default (D-1250).
     *
     * A part field (a composition, such as a weight or a size as unit value) posts its own fields one level deeper; it comes
     * back in the part form `taxmod/write-data` takes, part key ⇒ inner relation ⇒ characters, for the writer to convert (D-1538).
     *
     * @param array<int|string, mixed> $submitted relation id → characters, as posted (slashed)
     * @return array<int, string|array<int|string, array<int, string>>> relation id → raw value, or part key → inner relation → characters
     */
    public function typedValues(int $nodeId, array $submitted): array
    {
        $felder = $this->editor->fieldsOf($nodeId);
        $typed  = [];
        $parts  = [];

        foreach ($felder as $relation) {
            $roh = $submitted[$relation->id] ?? null;

            if ($relation->kind === RelationKind::Composition && is_array($roh) && ! isset($roh['values'])) {
                $filled = $this->typedParts($roh, $relation->toNodeId);

                if ($filled !== []) {
                    $parts[$relation->id] = $filled;
                }
            }
        }

        $byId = [];

        foreach ($felder as $relation) {
            $byId[$relation->id] = $relation;
        }

        foreach ($submitted as $relationId => $roh) {
            // Stefan 22.12. (offer 130083: «Sternchen und keine Umbrüche»): a module's form saved a multi-line field through the one-line
            // filter, and every line break of the offer text was gone. Like the record editor (D-1735), each field keeps its kind of text.
            $relation = $byId[absint($relationId)] ?? null;
            $zeichen  = is_array($roh) ? '' : ($relation === null ? self::typedText((string) $roh) : $this->typedFor($relation, (string) $roh));

            if ($zeichen !== '') {
                $typed[absint($relationId)] = $zeichen;
            }
        }

        $out   = array_map(static fn (TypedValue $v): string => $v->rawValue(), $this->rendering->valuesFrom($felder, $typed));
        $types = $this->rendering->typesFor($felder);

        // A record chooser (the manufacturer of a material) has no simple type: what it sends is the chosen record's id.
        foreach ($felder as $relation) {
            $chosen = $typed[$relation->id] ?? '';

            if (! isset($out[$relation->id]) && ($types[$relation->id] ?? null) === null && ctype_digit($chosen) && (int) $chosen > 0) {
                $out[$relation->id] = $chosen;
            }
        }

        return $out + $parts;
    }

    /**
     * Parts in the form {@see typedValues()} gives back, as the drawing takes them: relation ⇒ rows of part id, node, values, parts.
     * The characters go through each inner field's converter, as when they are saved (D-1538). Read once per level (CD-7).
     *
     * @param list<Relation>            $felder
     * @param array<int|string, mixed>  $values relation id ⇒ characters, or part key ⇒ inner relation ⇒ characters
     * @return array<int, list<array{id: int, nodeId: int, werte: array<int, TypedValue>, teile: array}>>
     */
    private function partsFromTyped(array $felder, array $values, int $depth = 0): array
    {
        $out = [];

        foreach ($depth > 3 ? [] : $felder as $relation) {
            $given = $values[$relation->id] ?? null;

            if ($relation->kind !== RelationKind::Composition || ! is_array($given) || isset($given['values'])) {
                continue;
            }

            $inner = $this->editor->fieldsOf($relation->toNodeId);

            foreach ($given as $partKey => $byField) {
                if (! is_array($byField)) {
                    continue;
                }

                $characters = array_filter(array_map(static fn (mixed $one): string => is_array($one) ? '' : trim((string) $one), $byField), static fn (string $one): bool => $one !== '');

                $out[$relation->id][] = [
                    'id'     => absint($partKey),
                    'nodeId' => $relation->toNodeId,
                    'werte'  => $characters === [] ? [] : $this->rendering->valuesFrom($inner, $characters),
                    'teile'  => $this->partsFromTyped($inner, $byField, $depth + 1),
                ];
            }
        }

        return $out;
    }

    /**
     * The parts of a part field as posted, part key ⇒ inner relation ⇒ characters — or, for a part inside a part (the length of a
     * size is itself a unit value), the same form again one level down (D-1538). Empty parts are left out.
     *
     * @param array<int|string, mixed> $byPart
     * @return array<string, array<int, string|array<string, mixed>>>
     */
    private function typedParts(array $byPart, int $partNode, int $depth = 0): array
    {
        $out   = [];
        $inner = [];

        // 29.12. (project 147787, the section texts of a post): a part's text field kept one line whatever its renderer — every list,
        // table and code line of a section text ran into one. Each inner field keeps its kind of text, as at the record (D-1735).
        foreach ($depth > 3 || $partNode <= 0 ? [] : $this->editor->fieldsOf($partNode) as $relation) {
            $inner[$relation->id] = $relation;
        }

        foreach ($depth > 3 ? [] : $byPart as $partKey => $innerValues) {
            if (! is_array($innerValues)) {
                continue;
            }

            $filled = [];

            foreach ($innerValues as $relationId => $one) {
                if (absint($relationId) === 0) {
                    continue;
                }

                $field = $inner[absint($relationId)] ?? null;
                $value = is_array($one)
                    ? (isset($one['values']) ? [] : $this->typedParts($one, $field?->toNodeId ?? 0, $depth + 1))
                    : ($field === null ? self::typedText((string) $one) : $this->typedFor($field, (string) $one));

                if ($value !== '' && $value !== []) {
                    $filled[absint($relationId)] = $value;
                }
            }

            if ($filled !== []) {
                $out[sanitize_key((string) $partKey)] = $filled;
            }
        }

        return $out;
    }

    /**
     * Ein Satz, wie ein Leser ihn sieht — die Seite «Anzeige» der Vorschau ([D-547](../../../docs/NewConcept/90-decision-log.md)), für den Block im Beitrag ([D-912](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Dieselbe Zeichnung wie links in der Vorschau: `Purpose::Display` auf `Level::FrontEnd`, ohne Akte und ohne Links in die
     * Verwaltung. Ein Feld gewählt, steht nur dieses da; Felder gewählt (D-991), stehen nur diese da — oder, mit `$except`,
     * alle ausser diesen (D-1214).*
     *
     * @param list<int> $fields
     * @param ?\Closure  $links  Where a referenced record leads; null draws no links into the administration (the block, the scanner).
     */
    public function recordForReaders(int $recordId, int $onlyField, string $locale, array $fields = [], bool $except = false, ?\Closure $links = null, bool $postsAmongSources = false): string
    {
        $satz   = $this->data->find($recordId) ?? throw new \InvalidArgumentException("No record {$recordId}.");
        $knoten = $this->editor->find($satz->nodeId) ?? throw new \InvalidArgumentException("No node {$satz->nodeId}.");
        $felder = $this->editor->fieldsOf($knoten->id);

        if ($felder === []) {
            return '';
        }

        $held = [];

        foreach ($this->data->valuesOf($recordId) as $wert) {
            $held[$wert->relationId] = $wert->value;
        }

        $resolved = $this->rendering->settingsForUseSites($felder);
        $gezeigte = $this->rendering->previewVisibilityFor($felder, $resolved)['shown'];

        if ($onlyField !== 0) {
            $gezeigte = array_values(array_filter($gezeigte, static fn (Relation $r): bool => $r->id === $onlyField));
        }

        if ($fields !== []) {
            $gezeigte = array_values(array_filter($gezeigte, static fn (Relation $r): bool => in_array($r->id, $fields, true) !== $except));
        }

        $teile = self::rankedParts($this->rendering->partsOfRecord($recordId, $felder));

        // Stefan 2026-12-30: on a module's record page the own posts are the first rows of «Quellen», not a section of their own.
        $merge = $postsAmongSources ? \Taxmod\Core\Service\PostsAmongSources::fromRoles(\Taxmod\WordPress\Roles::current()) : null;

        if ($merge !== null) {
            // A module's own rows after the posts (Stefan 2026-12-30: the original page and our repository at a revision).
            $mehr = array_values(array_filter(
                (array) apply_filters(\Taxmod\WordPress\Plugin::RECORD_SOURCES_FILTER, [], $recordId),
                static fn (mixed $one): bool => is_array($one) && is_string($one['address'] ?? null)
            ));
            $mehr = array_map(static fn (array $one): array => [
                'label'    => sanitize_text_field((string) ($one['label'] ?? '')),
                'address'  => esc_url_raw((string) $one['address']),
                'category' => absint($one['category'] ?? 0),
            ], $mehr);

            [$gezeigte, $teile] = $merge->merge($gezeigte, $teile, $mehr);
        }

        return \Taxmod\WordPress\Draw\Markup::of(($links === null ? $this->rendering : $this->rendering->withRecordLinks($links))->nodeAsForm(
            $knoten,
            $gezeigte,
            $this->rendering->previewValuesFor($felder, $resolved, $held),
            Purpose::Display,
            '',
            $locale,
            Level::FrontEnd,
            false,
            $this->rendering->containerChosenFor($knoten) ? '' : \Taxmod\Core\Renderer\TableRenderer::NAME,
            $teile,
            recordId: $recordId
        ));
    }

    /**
     * A record as a reader sees it, on a module's page (D-1666): the drawing of {@see recordForReaders}, but a referenced record is
     * a link — to the page of the module that keeps it (D-1483), else back to the host's page with the record named, never to the
     * modeller's.
     *
     * ```mermaid
     * flowchart LR
     *   V["Satz-Verweis"] --> H{"taxmod_record_home"}
     *   H -->|"ein Modul hält ihn"| M["Seite des Moduls"]
     *   H -->|"sonst"| G["Seite des Gastgebers, taxmod_open_record"]
     * ```
     */
    public function recordView(int $recordId, string $hostUrl): string
    {
        return $this->recordForReaders($recordId, 0, $this->localeFromRequest(), links: $this->hostLinks($hostUrl), postsAmongSources: true);
    }

    /** How many pictures a record head draws at most; the page shows of them as many as fit in one row. */
    private const HEAD_PICTURES = 12;

    /** WP Usefull Blocks' shared gallery (Stefan 2026-12-31); unanswered, the head draws its own strip. */
    public const HEAD_GALLERY_FILTER = 'wp_usefull_blocks_gallery_html';

    /**
     * The head of a record page (Stefan 2026-12-18: «der soll ja die wichtigsten Daten eines Objekts zeigen. Und das Bild.»), one for
     * every module: the text left — number and path, the fields `head_fields` names, the module's own facts —, the pictures right of
     * it, the title picture first, each shown whole (Materialkopf, his word 2026-12-12) — or, with WP Usefull Blocks, as its gallery
     * (2026-12-31). A record without pictures of its own shows
     * those of the records it refers to that the module names (his choice 2026-12-18: «Bilder des Bezugsobjekts»).
     *
     * ```mermaid
     * flowchart LR
     *   S["Satz"] --> T["Nr · Pfad · head_fields · Fakten des Moduls"]
     *   S --> B{"eigene Bilder?"}
     *   B -->|"ja"| P["Bilder"]
     *   B -->|"nein"| R["Bilder der Bezugssätze"]
     * ```
     *
     * @param list<int>                         $pictureRecords records whose pictures stand in when the record has none, in order
     * @param list<array{0: string, 1: string, 2?: int}> $facts label (plain), value (escaped HTML) — computed by the module; a third
     *                                                  entry names the head field (relation id) it stands for, which then is not
     *                                                  drawn a second time (R9 2.0: an order's derived «Status» over the stored one)
     * @param string                            $line           escaped HTML in place of «Nr. · path»; '' draws that
     * @param string                            $text           escaped HTML below the facts (a description, chips …)
     * @param bool                              $code           the QR code to the phone page (D-1860); off on that page itself
     */
    public function recordHead(int $recordId, array $pictureRecords = [], array $facts = [], string $line = '', string $text = '', bool $code = true): string
    {
        $satz   = $recordId > 0 ? $this->data->find($recordId) : null;
        $fields = $satz === null ? [] : $this->rendering->headFieldsOf($satz->nodeId);
        $taken  = array_flip(array_filter(array_map(static fn (array $fact): int => (int) ($fact[2] ?? 0), $facts)));
        $fields = array_values(array_filter($fields, static fn ($field): bool => ! isset($taken[(int) $field->id])));
        $facts  = array_map(static fn (array $fact): array => [$fact[0], $fact[1]], $facts);
        $words  = $fields === [] ? [] : $this->fieldTexts([$recordId], $fields);

        foreach ($fields as $field) {
            $word = (string) ($words[$field->id][$recordId] ?? '');

            if ($word !== '') {
                $facts[] = [$field->name, esc_html($word)];
            }
        }

        if ($line === '' && $satz !== null) {
            $line = esc_html(sprintf(/* translators: %d: record id */ __('No. %d', 'taxmod'), $recordId)) . ' · ' . esc_html($this->headPath($satz->nodeId));
        }

        $pictures = $this->headPictures($satz === null ? [] : [$recordId]);
        $pictures = $pictures === '' ? $this->headPictures(array_values(array_filter(array_map('intval', $pictureRecords)))) : $pictures;

        if ($line === '' && $facts === [] && $text === '' && $pictures === '') {
            return '';
        }

        $html = '<div class="taxmod-record-head"><div class="taxmod-record-head-text">'
            . ($line === '' ? '' : '<p class="taxmod-record-head-line">' . $line . '</p>')
            // The «·» between two facts is drawn by the stylesheet after each fact but the last, so it wraps with its fact.
            . ($facts === [] ? '' : '<p class="taxmod-record-head-facts">' . implode(' ', array_map(
                static fn (array $fact): string => '<span class="taxmod-record-head-fact">' . esc_html($fact[0]) . ': <strong>' . $fact[1] . '</strong></span>',
                $facts
            )) . '</p>')
            . $text . '</div>';

        // Stefan 2026-12-28 («Das wäre dann was für den Seitenkopf»): a QR code that opens the picture upload on the phone.
        $code = $code && $satz !== null && $this->pictureField($recordId) > 0 ? \Taxmod\WordPress\Media\PictureUpload::headCode($recordId) : '';

        // Before the pictures in the markup (a module reads the pictures box up to the head's end), drawn last by the stylesheet.
        return $html . $code . $pictures . '</div>';
    }

    /**
     * The record's picture list — the field with the role `images` (D-1205), where the record's node has it; 0 where not.
     * The phone page and the head's QR code hang pictures there.
     */
    public function pictureField(int $recordId): int
    {
        $field = (int) \Taxmod\WordPress\Roles::current()->find('fields', 'images');
        $satz  = $field > 0 && $recordId > 0 ? $this->data->find($recordId) : null;

        if ($satz === null) {
            return 0;
        }

        foreach ($this->editor->fieldsOf($satz->nodeId) as $relation) {
            if ($relation->id === $field) {
                return $field;
            }
        }

        return 0;
    }

    /** The record's name as a search shows it ({@see recordWords()}) — what its pictures are named after (picture upload, 2026-12-28). */
    public function recordName(int $recordId): string
    {
        $satz = $recordId > 0 ? $this->data->find($recordId) : null;

        return $satz === null ? '' : trim((string) ($this->recordWords([$recordId], $satz->nodeId)[$recordId] ?? ''));
    }

    /** The page a record is opened on — its module's where one owns it (D-1483), else the modeller's. */
    public function recordPage(int $recordId): string
    {
        return $this->recordAddress($recordId);
    }

    /** The node's names below its data branch, joined by «›» — where the record lies. */
    private function headPath(int $nodeId): string
    {
        $names = $this->rendering->pathNamesOf($nodeId);

        // The root and the data branch say nothing about the record; from there on the path reads like the tree.
        return implode(' › ', array_slice($names, min(2, max(0, count($names) - 1))));
    }

    /**
     * The pictures of the first of these records that has any: «Titelbild», then «Bilder» (roles `title_image`, `images`), each once —
     * in WP Usefull Blocks' gallery where it answers {@see self::HEAD_GALLERY_FILTER}, else as a strip: WordPress cuts its size
     * «thumbnail» square, so the strip takes «medium» and shows it whole. A click opens the picture.
     *
     * @param list<int> $records
     */
    private function headPictures(array $records): string
    {
        $roles  = \Taxmod\WordPress\Roles::current();
        $fields = array_values(array_filter([$roles->find('fields', 'title_image'), $roles->find('fields', 'images')]));

        if ($records === [] || $fields === []) {
            return '';
        }

        $values = $this->data->valuesOfMany($records);
        // The relations whose element is the role relations' element — every candidate relation of these records in one read (CD-7).
        $candidates = [];

        foreach ($values as $list) {
            foreach ($list as $wert) {
                if (! in_array($wert->relationId, $fields, true) && str_starts_with((string) ($wert->value->text ?? ''), 'media:')) {
                    $candidates[$wert->relationId] = true;
                }
            }
        }

        $pictureRelations = [];

        if ($candidates !== []) {
            $known    = $this->editor->relationsByIds([...$fields, ...array_keys($candidates)]);
            $elements = array_fill_keys(array_map(static fn (int $f): int => isset($known[$f]) ? $known[$f]->toNodeId : 0, $fields), true);
            unset($elements[0]);

            foreach (array_keys($candidates) as $relation) {
                if (isset($known[$relation]) && isset($elements[$known[$relation]->toNodeId])) {
                    $pictureRelations[$relation] = true;
                }
            }
        }

        foreach ($records as $record) {
            $media = [];

            foreach ($fields as $field) {
                foreach ($values[$record] ?? [] as $wert) {
                    $raw = (string) ($wert->value->text ?? '');

                    if ($wert->relationId === $field && str_starts_with($raw, 'media:') && ! in_array($id = (int) substr($raw, 6), $media, true) && $id > 0) {
                        $media[] = $id;
                    }
                }
            }

            // 2026-12-28 (Stefan, supplier logo in the order head, as the gate asked): a node whose «Bilder» is a
            // relation of its own (e.g. «Organisation», 149000112510) holds no value under the role's relation — then a value counts
            // when its relation carries the same field catalog element as a role relation; no other picture field (schematic, sheet).
            foreach ($media === [] ? ($values[$record] ?? []) : [] as $wert) {
                $raw = (string) ($wert->value->text ?? '');
                $id  = str_starts_with($raw, 'media:') ? (int) substr($raw, 6) : 0;

                if ($id > 0 && isset($pictureRelations[$wert->relationId]) && ! in_array($id, $media, true)) {
                    $media[] = $id;
                }
            }

            $out   = '';
            $shown = array_slice($media, 0, self::HEAD_PICTURES);

            // Grundlast 29.12. (Prüftor, Earth 39279): the head's pictures and their metadata in two reads, not two per picture.
            _prime_post_caches($shown, false, true);

            // Stefan 2026-12-31 («so eine coole Galerie … ein großes Bild und dann die kleinen Formate»): where WP Usefull Blocks
            // answers, its shared gallery draws the pictures — the title picture large, the others in a strip beside it, arrows,
            // and «Bild öffnen», which opens the picture whole in a new tab (a file is no page of Taxmod, D-1680). Without that
            // plugin, or one too old to answer, the head keeps the strip of whole pictures below ("auf Standardmittel zurückgreifen").
            $gallery = $shown === [] ? '' : (string) apply_filters(self::HEAD_GALLERY_FILTER, '', $shown, [
                'size'          => 'large',
                'link_to'       => 'media',
                'link_target'   => '_blank',
                'open_button'   => true,
                'arrows'        => true,
                'focus_caption' => true,
                'image_crop'    => false,
                'layout'        => 'side',
            ]);

            if ($gallery !== '') {
                return '<div class="taxmod-record-head-images taxmod-record-head-gallery">' . $gallery . '</div>';
            }

            foreach ($shown as $id) {
                $image = (string) wp_get_attachment_image($id, 'medium', false, ['class' => 'taxmod-record-head-image', 'loading' => 'lazy', 'decoding' => 'async']);
                $url   = (string) wp_get_attachment_url($id);

                if ($image === '' || $url === '') {
                    continue;
                }

                // Which tab the picture opens in is the one link rule's answer (D-1680): a file is no page of Taxmod, so a new one.
                $tab   = Link::target($url, Link::currentArea());
                $attrs = ['href' => esc_url($url), 'title' => $tab === '' ? __('View image large', 'taxmod') : __('View image large (opens in a new tab)', 'taxmod')]
                    + ($tab === '' ? [] : ['target' => $tab, 'rel' => 'noopener']);
                $out  .= '<a' . implode('', array_map(static fn (string $name, string $value): string => ' ' . $name . '="' . esc_attr($value) . '"', array_keys($attrs), $attrs)) . '>' . $image . '</a>';
            }

            if ($out !== '') {
                return '<div class="taxmod-record-head-images">' . $out . '</div>';
            }
        }

        return '';
    }

    /** «Referred to by» of a record on a module's page (D-1666, D-902), linked like {@see recordView}; drawn when its section is opened. */
    public function recordViewReferrers(int $recordId, string $hostUrl): string
    {
        return $this->referrersLine($recordId, $this->hostLinks($hostUrl));
    }

    private function hostLinks(string $hostUrl): \Closure
    {
        return fn (int $satz, int $knoten = 0, int $eigener = 0): string
            => $this->recordHome($satz, $knoten, $eigener) ?? add_query_arg([self::OPEN_RECORD => (string) $satz], $hostUrl);
    }

    /** The query argument a host's page reads to show a record (D-1666) — the modeller's own word for it, so links agree. */
    public static function openRecordArgument(): string
    {
        return self::OPEN_RECORD;
    }

    /**
     * Die Sätze am Ende eines Weges als Tabelle für Leser — die Datenblätter einer Stückliste ([D-955](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Sein Wort: «unter sonstiges Datenblätter dann nur noch eine Auflistung aller Datenblätter dieser BOM … eine Tabelle, die praktisch
     * wieder nur dieses eine Feld darstellt und die Beschreibung». Gezeichnet wie eine Satztabelle, ohne Akte und ohne Vorspalten.*
     *
     * @param list<int> $path    Feld-Ids vom Hauptsatz bis zu den gesammelten Sätzen.
     * @param list<int> $columns Felder der gesammelten Sätze, in ihrer Reihenfolge.
     */
    public function collectedForReaders(int $recordId, array $path, array $columns, int $whereField, int $whereValue, string $locale): string
    {
        return $this->recordsTableForReaders($this->data->recordsAlong($recordId, $path, $whereField, $whereValue), $columns, $locale);
    }

    /**
     * Die Sätze, deren Feld `via` auf diesen Satz zeigt, als Tabelle für Leser — die Anzeige «Rückverweise» (D-916): etwa die Käufe
     * unter einer Platinen-Revision. Felder des Ziels einer Spalte hängt die Tabelle über `target_columns` an (D-955).
     *
     * @param list<int> $columns
     */
    public function referrersForReaders(int $recordId, int $via, array $columns, string $locale, bool $except = false): string
    {
        return $via === 0 ? '' : $this->recordsTableForReaders($this->data->referrersVia($recordId, $via), $columns, $locale, $except);
    }

    /**
     * Die Sätze, deren Feld `via` auf diesen Satz zeigt, je als Form untereinander (D-991): Darstellung und Quelle getrennt.
     *
     * @param list<int> $fields
     */
    public function referrerFormsForReaders(int $recordId, int $via, array $fields, string $locale, bool $except = false): string
    {
        $html = '';

        foreach ($via === 0 ? [] : $this->data->referrersVia($recordId, $via) as $id) {
            $html .= $this->recordForReaders($id, 0, $locale, $fields, $except);
        }

        return $html;
    }

    /**
     * Ein Satz als Tabelle mit einer Zeile (D-991): die Darstellung «Tabelle» ohne Feld, über das Sätze hierher zeigen.
     *
     * @param list<int> $columns
     */
    public function recordAsTableForReaders(int $recordId, array $columns, string $locale, bool $except = false): string
    {
        return $this->recordsTableForReaders([$recordId], $columns, $locale, $except);
    }

    /** @param list<int> $ids @param list<int> $columns */
    private function recordsTableForReaders(array $ids, array $columns, string $locale, bool $except = false): string
    {
        if ($ids === []) {
            return '';
        }

        $saetze = $this->data->recordsByIds($ids);
        $erster = $saetze[$ids[0]] ?? null;
        $knoten = $erster === null ? null : $this->editor->find($erster->nodeId);

        if ($knoten === null) {
            return '';
        }

        // ⚠️ *No column ticked: every field the node shows (D-991), as the form does. With `$except` the ticked ones are the
        // columns left out of that (D-1214).*
        $felder = $columns === [] || $except
            ? array_values(array_filter(
                $this->rendering->previewVisibilityFor($alle = $this->editor->fieldsOf($knoten->id), $this->rendering->settingsForUseSites($alle))['shown'],
                static fn (Relation $r): bool => !in_array($r->id, $columns, true)
            ))
            : array_values(array_filter(array_map(fn (int $id): ?Relation => $this->editor->relationById($id), $columns)));
        $werte  = $this->data->valuesOfMany($ids);
        $zeilen = [];

        foreach ($ids as $id) {
            $gehalten = [];

            foreach ($werte[$id] ?? [] as $wert) {
                $gehalten[$wert->relationId] ??= $wert->value;
            }

            $zeilen[] = ['id' => $id, 'values' => $gehalten, 'lead' => [], 'acts' => [], 'submits' => new Submission(''), 'editable' => false];
        }

        return \Taxmod\WordPress\Draw\Markup::of($this->rendering->recordsAsTable($knoten, $felder, $zeilen, '', '', false, Purpose::Display, $locale, Level::FrontEnd));
    }

    /**
     * Mehrere Sätze als Vergleich im Beitrag, einer davon der Hauptsatz ([D-916](../../../docs/NewConcept/90-decision-log.md), [D-920](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ```mermaid
     * flowchart LR
     *   V{"via gesetzt?"} -->|nein| E["Zeilen = Felder der Sätze"]
     *   V -->|ja| R["Zeilen = Sätze, die über «via» auf die Spalten zeigen, gruppiert nach «rowKey», Zelle = «value»"]
     *   E --> T["ComparisonTable"]
     *   R --> T
     * ```
     *
     * ⚠️ *Die zweite Form ist der Fall der Messwerte: ein Messwert zeigt auf seinen Testaufbau (`via`) und seine Messgrösse
     * (`rowKey`) und trägt den Wert (`value`); `rowFields` sind die Felder der Messgrösse, die die Zeile beschriften. Wie Zeilen
     * und Spalten gewählt werden, sagte D-916 nicht — das ist meine Form (INFERRED), beim Bau gewählt.* Jeder Schritt liest alle
     * Sätze auf einmal (`CD-7`).
     *
     * @param list<int> $recordIds
     * @param list<int> $rowFields
     */
    public function comparisonForReaders(
        array $recordIds,
        int $mainId,
        \Taxmod\Core\Renderer\ComparisonPosition $position,
        int $via,
        int $rowKey,
        array $rowFields,
        int $valueField,
        string $mainWord,
        string $otherWord,
        int $groupBy = 0,
        int $columnLabel = 0,
    ): string {
        $ids = array_values(array_unique(array_filter(array_map('intval', $recordIds))));

        if ($mainId !== 0 && !in_array($mainId, $ids, true)) {
            array_unshift($ids, $mainId);
        }

        if ($ids === []) {
            return '';
        }

        $saetze = $this->data->recordsByIds($ids);
        $erster = $saetze[$ids[0]] ?? throw new \InvalidArgumentException("No record {$ids[0]}.");
        $felder = array_values($this->editor->fieldsOf($erster->nodeId));

        if ($felder === []) {
            return '';
        }

        // *Der Spaltenkopf: das gewählte Feld der Sätze (D-925), sonst ihre eigenen Worte.*
        $kopfFeld = $columnLabel === 0 ? null : $this->ownFieldOf($felder, $columnLabel);
        $namen    = $kopfFeld === null
            ? ($this->rendering->summaryTextsOf([['relation' => $felder[0], 'records' => $ids, 'ownWords' => true]])[$felder[0]->id] ?? [])
            : ($this->comparisonFieldTexts($ids, [$kopfFeld])[$kopfFeld->id] ?? []);
        $spalten = [];

        foreach ($ids as $id) {
            if (isset($saetze[$id])) {
                $name      = trim((string) ($namen[$id] ?? ''));
                $spalten[] = ['id' => $id, 'label' => $name === '' ? '#' . $id : $name];
            }
        }

        [$koepfe, $zeilen] = $via === 0
            ? $this->comparisonOwnRows(array_column($spalten, 'id'), $felder, $rowFields)
            : $this->comparisonReferrerRows(array_column($spalten, 'id'), $via, $rowKey, $rowFields, $valueField, $groupBy);

        return \Taxmod\WordPress\Draw\ComparisonTableMarkup::render($spalten, $mainId, $position, $koepfe, $zeilen, $mainWord, $otherWord);
    }

    /**
     * What the block editor needs to offer a node's records and fields by name instead of by number ([D-924](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Records are named by their own words, the same that head a comparison column. The fields that point **at** this
     * node or one of its ancestors are where measurements come from (`via`); their owners' fields are fetched only when one
     * is picked.* Each part is one read for all (`CD-7`).
     *
     * @return array{id: int, name: string, fields: list<array{id: int, name: string, target: int}>, records: list<array{id: int, label: string, search: string}>, referrers: list<array{id: int, name: string, owner: int, ownerName: string}>}
     */
    public function blockEditorNode(int $nodeId, bool $withRecords = true, int $labelField = 0): array
    {
        $node   = $this->editor->find($nodeId) ?? throw new \InvalidArgumentException("No node {$nodeId}.");
        $felder = array_values($this->editor->fieldsOf($nodeId));
        $saetze = [];

        if ($withRecords && $felder !== []) {
            $ids   = array_map(
                static fn (NodeRecord $r): int => $r->id,
                array_values(array_filter(
                    $this->data->recordsOf($nodeId),
                    static fn (NodeRecord $r): bool => $r->recordType === RecordType::User
                ))
            );
            $namen = $ids === [] ? [] : ($this->rendering->summaryTextsOf([['relation' => $felder[0], 'records' => $ids, 'ownWords' => true]])[$felder[0]->id] ?? []);
            $feld  = $labelField === 0 ? null : $this->ownFieldOf($felder, $labelField);
            $wahl  = $feld === null || $ids === [] ? [] : ($this->comparisonFieldTexts($ids, [$feld])[$feld->id] ?? []);

            // ⚠️ *His wish on 2026-10-19: «386 eingeben und dann werden nur boards mit 386 angezeigt» — the board's name does not
            // say its CPU, its values do. So each record carries the words of all its fields, read in one run (`CD-7`).*
            $alles = $ids === [] ? [] : $this->comparisonFieldTexts($ids, $felder);

            foreach ($ids as $id) {
                $name     = trim((string) (($wahl[$id] ?? '') !== '' ? $wahl[$id] : ($namen[$id] ?? '')));
                $worte    = array_filter(array_map(static fn (array $jeSatz): string => (string) ($jeSatz[$id] ?? ''), $alles));
                $saetze[] = ['id' => $id, 'label' => $name === '' ? '#' . $id : $name, 'search' => implode(' ', $worte)];
            }

            // ⚠️ *Two records with the same words cannot be told apart in a list — then the number goes with them. Measured at «CPUs»,
            // whose own words are the maker alone: 118 records, «Intel» dozens of times.*
            $haeufig = array_count_values(array_column($saetze, 'label'));

            foreach ($saetze as $i => $satz) {
                if ($haeufig[$satz['label']] > 1) {
                    $saetze[$i]['label'] .= ' (#' . $satz['id'] . ')';
                }
            }

            usort($saetze, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
        }

        $verweise = $withRecords ? $this->editor->fieldsPointingAt([...$node->ancestorIds(), $nodeId]) : [];
        $besitzer = $this->editor->findMany(array_values(array_unique(array_map(static fn (Relation $r): int => $r->fromNodeId, $verweise))));

        return [
            'id'        => $node->id,
            'name'      => $node->name,
            'fields'    => array_map(static fn (Relation $f): array => ['id' => $f->id, 'name' => $f->name, 'target' => $f->toNodeId], $felder),
            'records'   => $saetze,
            'referrers' => array_map(static fn (Relation $r): array => [
                'id'        => $r->id,
                'name'      => $r->name,
                'owner'     => $r->fromNodeId,
                'ownerName' => ($besitzer[$r->fromNodeId] ?? null)?->name ?? '#' . $r->fromNodeId,
            ], $verweise),
        ];
    }

    /**
     * Zeilen aus den eigenen Feldern der Sätze — die gewählten in ihrer Reihenfolge, ohne Wahl alle, die die Anzeige zeigt.
     *
     * ⚠️ *Die Zellen sind die Worte, die ein Wähler für das Feld zeigt ([D-925](../../../docs/NewConcept/90-decision-log.md)): ein
     * Einheitenwert heisst «66 MHz», nicht «#31522». Bis 0.1.9 stand hier die Nummer des Teils. Alle Felder in einem Lauf (`CD-7`).*
     *
     * @param  list<int>      $ids
     * @param  list<Relation> $felder
     * @param  list<int>      $rowFields
     * @return array{0: list<string>, 1: list<array{labels: list<string>, cells: array<int, string>}>}
     */
    private function comparisonOwnRows(array $ids, array $felder, array $rowFields = []): array
    {
        if ($rowFields === []) {
            $resolved = $this->rendering->settingsForUseSites($felder);
            $gezeigte = $this->rendering->previewVisibilityFor($felder, $resolved)['shown'];
        } else {
            $gezeigte = array_values(array_filter(array_map(fn (int $f): ?Relation => $this->ownFieldOf($felder, $f), $rowFields)));
        }

        $texte  = $this->comparisonFieldTexts($ids, $gezeigte);
        $zeilen = [];

        foreach ($gezeigte as $feld) {
            $zellen = [];

            foreach ($ids as $id) {
                $zellen[$id] = $texte[$feld->id][$id] ?? '';
            }

            if (implode('', $zellen) !== '') {
                $zeilen[] = ['labels' => [$feld->name], 'cells' => $zellen];
            }
        }

        return [[''], $zeilen];
    }

    /**
     * The fields a field is composed of at this node — a computed «Bezeichnung» ([D-888](../../../docs/NewConcept/90-decision-log.md));
     * the field's own id among them stands for the node's name. Empty when the field is typed by the user.
     *
     * @return list<int>
     */
    public function composedOf(Relation $relation, int $at): array
    {
        return $this->rendering->zusammensetzungAn($relation, $at);
    }

    /** D-733 as the page does it — the class first, then the settings the new contract does not declare fall (D-1297). */
    public function changeClass(int $nodeId, string $klasse): \Taxmod\Core\Model\Node
    {
        $gewechselt = $this->editor->changeClass($nodeId, $klasse);
        $this->attributes?->dropWhatDoesNotApply($gewechselt);

        return $gewechselt;
    }

    /**
     * Die Worte dieser Sätze, wie die Suche sie zeigt — über eine gedachte Kante auf `$at`, ohne Feldwahl, also das erste Textfeld
     * je Satz; alle in einem Lauf (`CD-7`, [D-1209](../../../docs/NewConcept/90-decision-log.md)).
     *
     * @param  list<int> $ids
     * @return array<int, string> Satz-Id ⇒ Wort
     */
    public function recordWords(array $ids, int $at): array
    {
        if ($ids === []) {
            return [];
        }

        $kante = Relation::attribute(0, $at, $at, \Taxmod\Core\Model\RelationKind::Aggregation, 'search', 0);

        return array_map('strval', $this->rendering->summaryTextsOf([['relation' => $kante, 'records' => $ids]])[0] ?? []);
    }

    /**
     * @param list<array{field: int, value: string}> $filters
     * @return list<array{0: string, 1: string}>
     */
    public function filterWords(array $filters): array
    {
        return $this->rendering->filterWords($filters);
    }

    /**
     * Je Feld die Worte der Sätze dafür, für eine Abfrage von aussen ([D-1209](../../../docs/NewConcept/90-decision-log.md)) — derselbe
     * Weg wie der Vergleich.
     *
     * @param  list<int>      $ids
     * @param  list<Relation> $felder
     * @return array<int, array<int, string>> Feld-Id ⇒ Satz-Id ⇒ Text
     */
    public function fieldTexts(array $ids, array $felder): array
    {
        return $this->comparisonFieldTexts($ids, $felder);
    }

    /**
     * Je Feld die Worte der Sätze dafür — der Weg der Zusammenfassung mit genau diesem einen Feld ({@see Rendering::summaryTextsOf()}).
     *
     * ⚠️ *Ein Satz oder Teil ohne Wert bekommt dort seine Nummer («#31521») — hier ist das eine leere Zelle. Ein Datum ohne Uhrzeit verliert
     * die Nullen der Uhr.*
     *
     * @param  list<int>      $ids
     * @param  list<Relation> $felder
     * @return array<int, array<int, string>> Feld-Id ⇒ Satz-Id ⇒ Text
     */
    private function comparisonFieldTexts(array $ids, array $felder): array
    {
        if ($ids === [] || $felder === []) {
            return [];
        }

        // ⚠️ *Die Zusammenfassung nennt bei einem Feld mit mehreren Werten nur den ersten (gemessen: «FPU» statt «FPU, SMM, MMX»)
        // — solche Felder gehen den Weg der Messwerte, der alle nennt.*
        $mehrere = array_values(array_filter($felder, static fn (Relation $f): bool => $f->multiplicity->allowsMany()));
        $einzeln = array_values(array_filter($felder, static fn (Relation $f): bool => !$f->multiplicity->allowsMany()));
        $roh     = $einzeln === [] ? [] : $this->rendering->summaryTextsOf(array_map(
            static fn (Relation $f): array => ['relation' => $f, 'records' => $ids, 'fields' => [$f->id]],
            $einzeln
        ));

        if ($mehrere !== []) {
            foreach ($this->comparisonTexts($this->data->valuesOfMany($ids), $mehrere) as $satz => $jeFeld) {
                foreach ($jeFeld as $feld => $text) {
                    $roh[$feld][$satz] = $text;
                }
            }
        }

        $aus = [];

        foreach ($roh as $feld => $jeSatz) {
            foreach ($jeSatz as $satz => $text) {
                $text = trim((string) $text);
                $text = preg_match('/^#\d+$/', $text) === 1 ? '' : (string) preg_replace('/^(\d{4}-\d{2}-\d{2}) 00:00:00$/', '$1', $text);

                $aus[$feld][$satz] = $text;
            }
        }

        return $aus;
    }

    /** @param list<Relation> $felder */
    private function ownFieldOf(array $felder, int $id): ?Relation
    {
        foreach ($felder as $feld) {
            if ($feld->id === $id) {
                return $feld;
            }
        }

        return null;
    }

    /**
     * Zeilen aus den Sätzen, die auf die Spalten zeigen — je Ziel von `rowKey` eine Zeile.
     *
     * @param  list<int> $ids
     * ⚠️ *`groupBy` ist ein Feld des Zeilenziels (der Benchmark einer Messgrösse): je Wert eine Kopfzeile, die Zeilen einer Gruppe stehen
     * beisammen in der Reihenfolge ihres ersten Auftretens ([D-922](../../../docs/NewConcept/90-decision-log.md)). Sind alle
     * Beschriftungsfelder einer Zeile leer, heisst sie wie ihr Satz — Landmark [CPU] hat weder Szenario noch Einheit.*
     *
     * @param  list<int> $rowFields
     * @return array{0: list<string>, 1: list<array{group?: string, labels: list<string>, cells: array<int, string>}>}
     */
    private function comparisonReferrerRows(array $ids, int $via, int $rowKey, array $rowFields, int $valueField, int $groupBy = 0): array
    {
        $verweise = [];

        foreach ($this->data->referrersOfMany($ids) as $spalte => $zeilen) {
            foreach ($zeilen as $zeile) {
                if ($zeile->relationId === $via) {
                    $verweise[$zeile->recordId] = $spalte;
                }
            }
        }

        $kanten = $this->editor->relationsByIds(array_values(array_unique(array_filter([$valueField, $groupBy, ...$rowFields]))));
        $werte  = $this->data->valuesOfMany(array_keys($verweise));
        $texte  = $this->comparisonTexts($werte, array_values(array_filter([$kanten[$valueField] ?? null])));
        $zellen = [];

        foreach ($werte as $satz => $eigene) {
            foreach ($eigene as $wert) {
                if ($wert->relationId === $rowKey && $wert->value->reference !== null) {
                    $zellen[$wert->value->reference][$verweise[$satz]] = $texte[$satz][$valueField] ?? '';
                }
            }
        }

        $schluessel = array_keys($zellen);
        sort($schluessel);

        // *Das eigene Wort jeder Zeile — Beschriftung, wenn keine Felder gewählt sind oder alle gewählten leer.*
        $zeilenKante = $this->editor->relationById($rowKey);
        $worte       = $zeilenKante === null || $schluessel === [] ? [] : ($this->rendering->summaryTextsOf([['relation' => $zeilenKante, 'records' => $schluessel, 'ownWords' => true]])[$rowKey] ?? []);
        $mitGruppe   = array_values(array_filter([$groupBy, ...$rowFields]));
        $beschrift   = $mitGruppe === [] || $schluessel === [] ? [] : $this->comparisonTexts($this->data->valuesOfMany($schluessel), array_values(array_filter(array_map(static fn (int $f): ?Relation => $kanten[$f] ?? null, $mitGruppe))));
        $zeilen      = [];

        foreach ($schluessel as $ziel) {
            // *Eine Zeile ohne einen einzigen Wert sagt nichts — Speedsys MB/S L2 hat bei keinem Celeron einen.*
            if (implode('', $zellen[$ziel]) === '') {
                continue;
            }

            $labels = array_map(static fn (int $f): string => $beschrift[$ziel][$f] ?? '', $rowFields);

            if (implode('', $labels) === '') {
                $labels = [trim((string) ($worte[$ziel] ?? ''))];
            }

            $zeile = ['labels' => $labels, 'cells' => $zellen[$ziel]];

            if ($groupBy !== 0) {
                $zeile['group'] = $beschrift[$ziel][$groupBy] ?? '';
            }

            $zeilen[] = $zeile;
        }

        if ($groupBy !== 0) {
            // *Stabil nach dem ersten Auftreten der Gruppe — innerhalb bleibt die Reihenfolge der Sätze.*
            $rang = [];

            foreach ($zeilen as $i => $zeile) {
                $rang[$zeile['group']] ??= $i;
            }

            $nummeriert = array_map(null, array_keys($zeilen), $zeilen);
            usort($nummeriert, static fn (array $a, array $b): int => [$rang[$a[1]['group']], $a[0]] <=> [$rang[$b[1]['group']], $b[0]]);
            $zeilen = array_column($nummeriert, 1);
        }

        $koepfe = $rowFields === []
            ? [$zeilenKante?->name ?? '']
            : array_map(static fn (int $f): string => ($kanten[$f] ?? null)?->name ?? '', $rowFields);

        return [$koepfe, $zeilen];
    }

    /**
     * Die Werte dieser Felder als Lesetext, Verweise mit dem Wort ihres Satzes — alle Verweise in einem Lauf (`CD-7`).
     *
     * @param  array<int, list<\Taxmod\Core\Model\RelationRecord>> $werte
     * @param  list<Relation>                                         $felder
     * @return array<int, array<int, string>> Satz-Id ⇒ Feld-Id ⇒ Text
     */
    private function comparisonTexts(array $werte, array $felder): array
    {
        $gesucht = [];

        foreach ($felder as $feld) {
            $gesucht[$feld->id] = $feld;
        }

        $verweise = [];
        $knoten   = [];

        foreach ($werte as $eigene) {
            foreach ($eigene as $wert) {
                if (isset($gesucht[$wert->relationId]) && $wert->value->reference !== null && $wert->value->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Record) {
                    $verweise[$wert->relationId][$wert->value->reference] = $wert->value->reference;
                } elseif (isset($gesucht[$wert->relationId]) && $wert->value->reference !== null && $wert->value->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Node) {
                    $knoten[$wert->value->reference] = $wert->value->reference;
                }
            }
        }

        // *Ein Verweis auf einen Knoten (eine Auswahl wie «MMX») heisst wie der Knoten.*
        $knotenNamen = array_map(static fn (Node $n): string => $n->name, $this->editor->findMany(array_values($knoten)));

        $worte = $verweise === [] ? [] : $this->rendering->summaryTextsOf(array_map(
            static fn (int $kante): array => ['relation' => $gesucht[$kante], 'records' => array_values($verweise[$kante]), 'ownWords' => true],
            array_keys($verweise)
        ));

        $aus = [];

        foreach ($werte as $satz => $eigene) {
            foreach ($eigene as $wert) {
                if (!isset($gesucht[$wert->relationId]) || ($wert->locale !== '' && $wert->locale !== SettingsScreen::neutralLocale())) {
                    continue;
                }

                $v    = $wert->value;
                $text = match (true) {
                    $v->reference !== null && $v->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Node => $knotenNamen[$v->reference] ?? '',
                    $v->reference !== null => trim((string) ($worte[$wert->relationId][$v->reference] ?? '')),
                    $v->decimal !== null   => str_contains($v->decimal, '.') ? rtrim(rtrim($v->decimal, '0'), '.') : $v->decimal,
                    // *Ein Datum in seiner Genauigkeit — «1994», nicht der erste Januar (D-932).*
                    default                => (string) ($v->text ?? ($v->date === null ? null : $v->rawValue()) ?? ($v->int === null ? '' : (string) $v->int)),
                };

                // *Ein Feld mit mehreren Werten nennt sie alle, nicht nur den letzten.*
                $alt                        = $aus[$satz][$wert->relationId] ?? '';
                $aus[$satz][$wert->relationId] = $alt === '' ? $text : $alt . ', ' . $text;
            }
        }

        return $aus;
    }

    /**
     * Eine Listeneinstellung des Knotens selbst auf genau diese Glieder setzen — der Weg der Haken in der Maske (D-732, D-752),
     * für die Fähigkeit `taxmod/apply` ([D-923](../../../docs/NewConcept/90-decision-log.md)).
     *
     * @param list<int> $members Ids der gewählten Felder oder Knoten.
     * @return int Wie viele Glieder sich geändert haben.
     */
    public function setListMembers(int $nodeId, string $attribut, array $members, ?int $fieldId = null): int
    {
        $knoten = $this->editor->find($nodeId) ?? throw new \InvalidArgumentException("No node {$nodeId}.");
        $kante  = $fieldId === null ? null : ($this->editor->relationById($fieldId) ?? throw new \InvalidArgumentException("No field {$fieldId}."));

        if ($this->attributes === null) {
            throw new \RuntimeException('Settings cannot be written here.');
        }

        // ⚠️ *Mit Feld gilt die Liste nur an dieser Verwendungsstelle (D-712), etwa die erlaubten Einheiten eines Preisfelds (D-930).*
        return $this->attributes->setMembers($knoten, $attribut, $members, $kante);
    }

    /** Eine einfache Einstellung am Knoten oder, mit Feld, an dieser Verwendungsstelle — wie die Maske sie schreibt (D-999). */
    public function setSetting(int $nodeId, string $attribut, string $characters, ?int $fieldId = null): bool
    {
        $knoten = $this->editor->find($nodeId) ?? throw new \InvalidArgumentException("No node {$nodeId}.");
        $kante  = $fieldId === null ? null : ($this->editor->relationById($fieldId) ?? throw new \InvalidArgumentException("No field {$fieldId}."));

        if ($this->attributes === null) {
            throw new \RuntimeException('Settings cannot be written here.');
        }

        return $this->attributes->put($knoten, $attribut, $characters, $kante, true);
    }

    /** Der Schreibweg der Sätze, den auch die Maske benutzt — mit ihrem Nachlauf (D-885) und ihrer Vorbelegung (D-649). */
    public function entries(): DataEntry
    {
        return $this->data;
    }

    /** D-1482: the records become the variants of a new parent; answers the parent. One act when called inside the apply bracket. */
    public function makeVariants(array $recordIds): int
    {
        return $this->variantMaker()->make($recordIds);
    }

    /** D-1765: free records join the variant group of $into; answers the parent. One act when called inside the apply bracket. */
    public function joinVariants(int $into, array $recordIds): int
    {
        return $this->variantMaker()->join($into, $recordIds);
    }

    /**
     * D-1765: the variants stand free again with their parent's values; the parent stays.
     *
     * @return array{released: list<int>, parents: list<int>}
     */
    public function releaseVariants(array $recordIds): array
    {
        return ['released' => array_values(array_map('intval', $recordIds)), 'parents' => $this->variantMaker()->release($recordIds)];
    }

    private function variantMaker(): \Taxmod\Core\Service\VariantMaker
    {
        return new \Taxmod\Core\Service\VariantMaker(
            $this->data,
            new \Taxmod\WordPress\Persistence\WpdbRelationRepository(),
            new \Taxmod\WordPress\Persistence\WpdbNodeRepository(),
            $this->framework,
            $this->types ?? throw new \LogicException('No type nodes.'),
            $this->rendering
        );
    }

    /**
     * D-1480: a doubled record merged into the one that stays; the modules answer through the filter, applied in the same act.
     *
     * @return array{moved: array<int, int>, dropped: int, trashed: list<int>}
     */
    public function mergeRecords(int $from, int $into): array
    {
        $answer = (new \Taxmod\Core\Service\RecordMerger(
            new \Taxmod\WordPress\Persistence\WpdbRecordRepository(),
            $this->data,
            new \Taxmod\WordPress\Persistence\WpdbRelationRepository(),
            new \Taxmod\WordPress\Persistence\WpdbNodeRepository(),
            $this->framework,
            $this->types ?? throw new \LogicException('No type nodes.'),
            $this->rendering,
            $this->changelog,
            // event bridge (D-1499): the filter stays until every module listens to `RecordsMerging` and is live.
            [new \Taxmod\Core\Event\SharedMergeParticipant(), new \Taxmod\WordPress\FilterMergeParticipant()]
        ))->merge($from, $into);

        \Taxmod\WordPress\Persistence\RecordReviews::clear($from);

        return $answer;
    }

    /**
     * D-1482: a new variant beside `$recordId` — of its parent when it is a variant, of itself when it has variants, else the
     * record first becomes the only variant of a new parent. Answers the new variant; its values come in a set_values after.
     */
    public function addVariant(int $recordId): int
    {
        $record    = $this->data->find($recordId) ?? throw new \InvalidArgumentException("No record {$recordId}.");
        $variantOf = $this->data->variantFieldsOf($record->nodeId)['variantOf'];
        $parent    = 0;

        foreach ($this->data->valuesOf($recordId) as $row) {
            $parent = $row->relationId === $variantOf && $row->value->reference !== null ? $row->value->reference : $parent;
        }

        if ($parent === 0) {
            $parent = in_array($variantOf, array_map(static fn ($row): int => $row->relationId, $this->data->referrersOf($recordId)), true)
                ? $recordId
                : $this->makeVariants([$recordId]);
        }

        $variant = $this->data->create($record->nodeId)->id;
        $this->data->put($variant, $variantOf, \Taxmod\Core\Model\TypedValue::ofRecordReference($parent));

        return $variant;
    }

    public function render(): string
    {
        // ⚠️ *Beim Zeichnen merkt sich das Repository die Beschriftungen, die es gelesen hat — nur für diesen Lauf (D-814).*
        return \Taxmod\WordPress\Persistence\WpdbLabelRepository::whileDrawing(fn (): string => $this->drawPage());
    }

    private function drawPage(): string
    {
        // ⚠️ **Ein Satzlink nennt nur den Satz** ([D-852](../../../docs/NewConcept/90-decision-log.md)); *welcher Knoten ihn trägt, wird erst beim
        // Klick nachgeschlagen — sonst kostete jeder angezeigte Verweis eine Abfrage (gemessen: 156 statt höchstens 150 auf der Bezugsseite).*
        $geoeffnet = isset($_GET[self::OPEN_RECORD]) ? absint(wp_unslash((string) $_GET[self::OPEN_RECORD])) : 0;
        $satz      = $geoeffnet === 0 ? null : $this->data->find($geoeffnet);

        if ($satz !== null) {
            $_GET['taxmod_node']         = (string) $satz->nodeId;
            $_GET[self::PREVIEW_RECORD]  = (string) $satz->id;
        }

        // ⚠️ *Ein Zeichenlauf liest vieles mehrfach; für seine Dauer wird Gelesenes behalten ([D-814](../../../docs/NewConcept/90-decision-log.md)).*
        return \Taxmod\WordPress\Persistence\Query::remembering(fn (): string => $this->drawn());
    }

    private function drawn(): string
    {
        $scope = $this->scopeFromRequest();
        $root  = $scope ?? $this->framework->root();
        $trash = $this->framework->trash();
        $times = $this->times = new DrawingTimes();
        $tree  = __('Tree', 'taxmod');

        // Two queries for the whole tree, whatever its depth — the traversal is solved once,
        // in Tree, and this screen only draws what comes back (`CD-7`).
        $selected   = $this->selectedFromRequest();
        $showHidden = $this->showsHidden();

        // ⚠️ **A fresh page starts folded** ([list row 60](../../../docs/NewConcept/97-implementation-plan.md#the-working-list)).
        // The owner: *«wenn ich die Seite neu aufmach, dann sollte Kolleps sein — das bitte die beste
        // Übersicht.»* *The mechanism is untouched — the set still lives in the URL and `Tree` still
        // answers what is drawn; only the **default** moved, which is why {@see collapsedFromRequest()}
        // now says `null` instead of `[]` for a request that carries nothing.*
        //
        // ⚠️ *`$selected` is read **before** the walks because the default needs it: the path to the
        // node whose detail is on the right is unfolded, or the page would show a node the tree beside
        // it does not contain.*
        // ⚠️ **Der Faltzustand wird fortgeschrieben, nicht bei jedem Klick neu berechnet.** Der
        // Eigentümer, nachdem das Einklappen gebaut war: *«ich hätte lieber, dass der Status — welcher
        // Knoten offen ist und welcher nicht — **fortgeschrieben** wird. Sobald ich auf Taxonomie
        // Modeller klicke, kriege ich den resetteten Baum, und wenn ich dann darin arbeite, dann
        // bestimme **ich**, welcher Ast eingeklappt oder aufgeklappt ist. Wenn ich zwischen zwei Knoten
        // arbeite und dauernd die Äste zugehen, das ist ziemlich nervig.»*
        //
        // ⚠️ **Und genau das tat es: eine frische Seite trug den Zustand in *keinem* Link.** *Ohne
        // Parameter gab `circumstance()` `null`, `backTo()` liess den Schlüssel weg, und der nächste
        // Klick berechnete die Vorgabe neu — **also ging jeder Ast wieder zu, den er eben geöffnet
        // hatte.** Der Zustand lag in der URL und niemand schrieb ihn hinein.*
        $carried   = $this->collapsedFromRequest();
        $collapsed = $carried ?? $this->tree->collapsedByDefault($selected);

        // ⚠️ **Der ausgewählte Ast bleibt offen, auch wenn der mitgeführte Zustand ihn zuklappt.** *Das
        // ist die zweite Hälfte seiner Bitte — «der aktuelle Ast bleibt offen, das finde ich auch gut»
        // — und ohne diese Zeile widerspricht sie der ersten: ein fortgeschriebener Zustand enthält den
        // Vorfahren des **vorher** gewählten Knotens und würde den neuen zuklappen.*
        //
        // ⚠️ *`collapsedByDefault()` tut dasselbe für den Fall ohne Parameter, deshalb steht es hier
        // nur für den mitgeführten.*
        //
        // ⚠️ **Und sie greift nur beim *Wechsel* der Auswahl** ([D-612](../../../docs/NewConcept/90-decision-log.md)).
        // *Sonst gewinnt die Vorgabe gegen die Hand: der Benutzer klappt einen Ast zu, in dem der
        // gewählte Knoten liegt, und derselbe Aufruf macht ihn wieder auf — der Klick tat sichtbar
        // nichts. **Was der Benutzer tut, schlägt, was die Seite vorschlägt.*** {@see $openedPathForLinks}
        $openedFor = $this->circumstance(self::OPENED_FOR);

        if ($carried !== null && $selected !== null && $openedFor !== (string) $selected->id) {
            $collapsed = array_values(array_diff($collapsed, $selected->ancestorIds()));
        }

        $this->openedPathForLinks = $selected === null ? null : (string) $selected->id;

        // ⚠️ **Ab hier trägt jeder Link den Zustand**, auch der einer frischen Seite — das ist das
        // «Fortschreiben». *Ein Klick auf den Menüpunkt hat keinen Parameter und setzt damit zurück,
        // was er ausdrücklich so wollte.*
        $this->foldStateForLinks = self::foldState($collapsed);

        [$rows, $parked] = $times->measure($tree, fn (): array => [
            $this->tree->rowsUnder($root, [$trash->id], $collapsed, $showHidden, $scope !== null || $this->showsRoot()),
            $scope !== null ? [] : $this->tree->rowsUnder($trash, [], $collapsed, $showHidden),
        ]);

        // ⚠️ **`hide` finally does something** ([D-396](../../../docs/NewConcept/90-decision-log.md)).
        // The owner: *I would have a use for `hide` on a node for the first time — I would like to hide
        // some prefixes. For that we need a switch on the tree view, «show hidden nodes», default off.*
        //
        // ⚠️ **He also reported it as broken, and it was not: it stored and nothing read it.** A
        // setting nothing consumes looks exactly like a setting that will not save — *which is why a
        // flag and its effect belong in the same package.*
        //
        // ⚠️ **The filter that stood here is gone into the walk**
        // ([D-467](../../../docs/NewConcept/90-decision-log.md)). *`hide` sits on the **inheritance
        // relation**, which is the one thing that puts a node in the tree — so `Tree::rowsUnder()` already
        // has the answer in the relations it just loaded, and a hidden placement is simply not followed.
        // **That takes the subtree with it by construction**, where this screen had to reconstruct the
        // ancestry from `path` to get the same result.*

        $left  = $this->heading(
            __('The tree', 'taxmod'),
            __('Everything you have modelled. A node set to «hide» is left out unless you ask for it.', 'taxmod'),
            'h2'
        );
        $left .= $this->hiddenToggle($showHidden);
        // ⚠️ **Alles auf, alles zu** ([D-829](../../../docs/NewConcept/90-decision-log.md)) — *sein Wort: «button collaps ellaps all fehlt im baum».*
        $left .= ' ' . $this->foldAllToggles();
        // ⚠️ *Neben seinem Geschwister, weil es dieselbe Art Schalter ist: eine Ansicht, kein
        // gespeicherter Vorzug. Der Eigentuemer braucht die Wurzel, um ihr Felder zu geben.*
        // ⚠️ **Er wird nur angeboten, wenn der Entwicklermodus an ist und sein Haken steht**
        // ([D-705](../../../docs/NewConcept/90-decision-log.md)). *Sein Nachtrag: «das show root node
        // aus der baumansicht sollte auch in den developer mode wandern.» **Wandern heisst nicht
        // umziehen** — er bleibt ein Ansichtsschalter in der Adresse, weil er kurzzeitig gemeint ist
        // ([D-273](../../../docs/NewConcept/90-decision-log.md)); er wird nur nicht mehr angeboten.*
        if (SettingsScreen::developerShows('taxmod_dev_root_toggle')) {
            $left .= ' ' . $this->rootToggle($this->showsRoot());
        }

        // ⚠️ **Hier stand ein Formular «Add a subject area under Model», und es ist gefallen**
        // ([D-692](../../../docs/NewConcept/90-decision-log.md)). *Der Eigentümer: «knoten unter
        // model anlegen können wir schon mit +, somit hat das feld und add keinen bestand mehr.»
        // **Es versprach eine Sorte und legte einen gewöhnlichen Knoten an** — `createNode()` an
        // der Model-Wurzel, ohne Merkmal und ohne Regel —, und das `+` in der Zeile tut
        // dasselbe, wählt den neuen Knoten gleich aus und lügt dabei nicht.*
        //
        // ⚠️ **Und [D-273](../../../docs/NewConcept/90-decision-log.md) verlangte es nie.** *Sein
        // Inhalt ist «ein Baum für alle Themengebiete statt eines Baums je Thema»; der Satz «the
        // top level of Model is the list of subject areas» war eine **Feststellung** über die
        // Position, und daraus hier ein eigener **Akt** zu machen war meine Lesart, nicht seine.
        // **Ein Sachgebiet bleibt eine Position und wird kein Merkmal.***
        // WICHTIG: Beim Suchen wird voll aufgeklappt und auf Treffer plus deren Weg eingedampft.
        // Sein Befund: "knoten filter geht nicht" -- und der Grund war, dass die Seitenansicht
        // zugeklappt ist: 11 von 145 Zeilen stehen im Dokument, und was nicht dasteht, findet
        // kein Skript. Deshalb sucht hier der Server.
        $gesucht = $this->searchTerm();

        if ($gesucht !== '') {
            $rows = $times->measure($tree, fn (): array => $this->matching($this->tree->rowsUnder($root, [$trash->id], [], $showHidden, $scope !== null || $this->showsRoot()), $gesucht));
        }

        // WICHTIG: Ein Suchfeld, nicht zwei. Der Baum zeichnet es selbst (der Kern kennt keine
        // URL, CD-1), das Formular steht nur darum, damit die Eingabetaste sucht.
        //
        // WICHTIG: Der Klappzustand reist mit, sonst wirft jede Suche ihn weg (D-390-Fehler noch
        // einmal, diesmal am Suchfeld statt am Aktionsformular): ohne dieses Feld fehlte
        // `taxmod_collapsed` in der Adresse, {@see self::collapsedFromRequest()} las «nichts» und
        // die Vorgabe griff -- ein leeres Suchfeld liess den Baum dann so aussehen, als sei er
        // aufgeklappt geblieben.
        // ⚠️ **Das Formular schliesst vor dem Baum, und das Suchfeld nennt es über `form="…"`.** *Sein Befund 2026-09-13:
        // «add node with + is currently not working». Gemessen: dieses `<form method="get">` umschloss die ganze Tabelle,
        // also stand jedes Zeilenformular darin. **Ein Browser verwirft ein Formular im Formular** — das «+» schickte die
        // Suche ab statt `add_child`, und ebenso jeder andere Knopf der Zeile. Der Server sah den Fehler nie.*
        //
        // ⚠️ **Die Suche lädt die Seite nicht mehr neu** ([D-1340](../../../docs/NewConcept/90-decision-log.md)). *Sein Wort:
        // «beim suchen baut die seite dauernd neu auf schon getippt filter verschwinden». `data-taxmod-live` nennt den Bereich,
        // den `assets/live.js` aus der Antwort austauscht; der Server sucht weiter allein, ohne Skript lädt Enter wie bisher.*
        $left .= '<form method="get" id="' . self::TREE_SEARCH_FORM . '" class="taxmod-tree-searchform"'
            . ' data-taxmod-live="' . self::TREE_LIVE . '">'
            . '<input type="hidden" name="page" value="taxmod">'
            . '<input type="hidden" name="taxmod_node" value="'
            . esc_attr(isset($_GET['taxmod_node']) ? (string) absint($_GET['taxmod_node']) : '') . '">'
            . $this->circumstanceFields()
            . '</form>'
            . '<div id="' . self::TREE_LIVE . '">'
            . $times->measure($tree, fn (): string => $this->table($rows, 'tree', $collapsed, $selected, $gesucht, $root))
            . '</div>';
        // ⚠️ **Der Papierkorb steht nur, wenn die Einstellung es sagt**
        // ([D-693](../../../docs/NewConcept/90-decision-log.md)). *Der Eigentümer: «trash sollte auch
        // sichtbar unsichtbar schaltbar sein in dein einstellungen». **Eine Option und kein
        // Ansichtsschalter** — die beiden daneben reisen in der Adresse mit, weil sie kurzzeitig
        // gemeint sind; einen Papierkorb, den man nicht sehen will, will man dauerhaft nicht sehen.*
        //
        // ⚠️ *Geparkt bleibt geparkt: die Zeilen liegen weiter unter dem Papierkorbknoten, es steht
        // nur keine Liste mehr da. **Mit ihr geht `Clear`** — und der Aufräumbildschirm
        // ([D-479](../../../docs/NewConcept/90-decision-log.md)) trägt die zweite Hälfte, weshalb die
        // Vorgabe trotzdem «sichtbar» heisst.*
        // ⚠️ *Ein eingegrenzter Baum (D-1574) zeigt nur seinen Ast; der Papierkorb gehört dem ganzen Modell.*
        if ($scope === null && SettingsScreen::showsTrash()) {
            // ⚠️ *Ein eigener Rahmen, damit «der Papierkorb steht da» eine Frage mit einer Antwort
            // ist. Ohne ihn müsste ein Wächter das Wort «Trash» suchen — und das steht auch im
            // Vorlesetext des Papierkorbknopfes jeder Zeile.*
            $left .= '<div class="taxmod-trash">';
            $left .= $this->heading(
                __('Trash', 'taxmod'),
                __('Parked, not deleted. Anything that pointed at one of these still points at something, so nothing breaks while it sits here. «Clear» is the other half: it removes them for good and keeps their ids and their history, so nothing is ever handed out twice and the changelog still says what was there.', 'taxmod'),
                'h2'
            );
            // ⚠️ **The clear button, on the owner's ask** — *build a button behind the Trash label,
            // «clear», so we can tidy up.* **Only when there is something to clear**: a button that can
            // never act is furniture ([D-429](../../../docs/NewConcept/90-decision-log.md)), and an empty
            // trash needs no act. *Marked `destroys`, which is what makes it red on every surface without
            // a colour being written here.*
            if ($parked !== []) {
                $left .= $this->form(
                    $trash->id,
                    // ⚠️ *A word and not an icon: the tree's bin **parks**, and a second bin next to it
                    // that **deletes** would be two pictures for two opposite acts. The word says which.*
                    [['clear_trash', __('Clear', 'taxmod'), __('Remove everything in the trash for good — the ids and the changelog stay', 'taxmod'), '', true]]
                );
            }

            $left .= $times->measure($tree, fn (): string => $this->table($parked, 'trash', $collapsed, $selected));
            $left .= '</div>';
        }

        // ⚠️ **The chosen sizes reach the stylesheet as custom properties** — the file stays static
        // and cacheable, and the two numbers a person picked ride on the page ([D-397](../../../docs/NewConcept/90-decision-log.md)).
        // *The alternative was an inline style block again, which is what the stylesheet was extracted from.*
        // ⚠️ **Der Auswahlbaum steht nicht mehr in der Seite, nur seine Adresse** (Ladezeit S1, nach D-898). *Gemessen 17.11.: alle
        // 837 Knoten, ~360 KB in jeder Knotenseite, meist ungeöffnet. Er wird beim ersten Öffnen geholt. Früher hier zuerst gezeichnet,
        // weil sein Lauf die Einstellungen aller Knoten für die Detailhälfte vorlud (D-814) — die Messzeile (S0) zeigt, was das jetzt kostet.*
        // ⚠️ **Fragt das Skript nur den Baum, wird nur der Baum gezeichnet** (Ladezeit S2, D-1417). *Ein Dreieck und die Suche tauschen nur
        // die linke Hälfte; Detail, Auswahlbaum und Satzdialoge würden gezeichnet und weggeworfen.*
        $nurBaum = self::asksTreeOnly();
        // Stefan 19.12. (Materialgruppen): «Verschieben … da öffnet sich der Dialog nicht» — the big tree shows its rows with no node chosen,
        // and every row's «Verschieben» opens this one shared tree; without it the click found nothing. Only its address, so it costs nothing.
        $picker  = $nurBaum ? '' : $this->sharedPickerStub();

        $attributes = ' data-taxmod-tree-click="' . (SettingsScreen::treeClickJumps() ? 'jump' : 'stay') . '"'
            // ⚠️ *Ladezeit S2/S3 (D-1417): ein Link dieser Seite lädt sie nicht neu — `assets/live.js` holt sie im Hintergrund und setzt das
            // Geänderte ein; ein Dreieck holt nur den Baum. Der Faltzustand der Adresse gilt für jeden Link, auch einen älteren (F1: die URL
            // bleibt sein Träger, nachgeführt per replaceState).*
            . ' data-taxmod-live-links data-taxmod-fold-part="' . self::TREE_PANE . '" data-taxmod-carry="taxmod_collapsed taxmod_hidden ' . self::SCOPE . ' ' . self::HOST . '"'
            // ⚠️ *Automatisch speichern steht an der Seite (D-854); das Skript liest es dort, wie schon den Baumklick.*
            . ' data-taxmod-autosave="' . (SettingsScreen::autosaves() ? 'on' : 'off') . '"'
            . ' style="--taxmod-icon:' . SettingsScreen::defaultIconSize() . 'px;'
            . '--taxmod-font:' . SettingsScreen::defaultFontSize() . 'px"';
        $html = $this->notice() . ($selected === null ? '' : $this->moveLosesForm($selected) . $this->movePendingForm($selected));
        // The owner's proportions: a third for the tree, two thirds for the detail.
        //
        // ⚠️ **Each half scrolls on its own and the page itself does not.** The owner asked for the
        // settings half first and then saw the consequence: *the tree is so big that it needs a
        // scrollbar too, and then the general one should hopefully go away.* It does — a page
        // scrollbar exists only because something overflows the page, so once **both** columns are
        // bounded there is nothing left to scroll. *With only one of them bounded the tree slides
        // away while one reads the settings, which is the worse of the two halves to lose: the tree
        // is what one navigates by.*
        //
        // ⚠️ *`calc` rather than a fixed height, because the admin bar, the heading and the notice
        // are all variable — guessing a number would leave a gap on one screen and clip on another.*
        //
        // ⚠️ **Ersetzt: ein Rollbalken, der der Seite** ([D-807](../../../docs/NewConcept/90-decision-log.md)) — sein Wort: *«i think we should
        // reduce vertical scroll bars to one at the side an page»*. *Die Hälften rollen nicht mehr; `clip` statt `hidden`, weil `hidden` die
        // Hälfte wieder zu einem Rollbehälter machte und der mitlaufende Balken der Satztabelle an ihr statt am Fenster klebte.*
        // ⚠️ *`table-layout:fixed`, damit die rechte Zelle wirklich 73 % bleibt — sonst wächst sie mit dem breitesten Inhalt, und der Satzblock
        // hat nichts, woran er scrollen könnte. Sein Befund: «no scrollbar, and records are shrinked to size of the page».*
        // D-1610, his word 2026-12-01: «eine Ganzseitenbaumansicht» — a host that asks for it gets the tree over the whole width
        // while no node is chosen; choosing one gives the tree its usual third beside the node. One tree, two sizes.
        $bigHost = $scope !== null && $this->hostOptions()['big_tree'];
        $big     = $bigHost && $selected === null;
        // D-1704, Stefan 2026-12-04: «auf der vollen Breite des Bildschirms, und wie bei der Tabelle, wenn du draufklickst, kriegst du
        // dann die Detailansicht. Und mit zurück kannst du wieder in die Mengenansicht.» — on such a host a chosen node takes the whole
        // width too, and «Zurück zum Baum» leads back into the tree with its fold state; the tree is not drawn beside it.
        $alone   = $bigHost && $selected !== null;

        // Stefan 21.12.: the two panes (tree | node) are the split layout, not a layout table (G24) — the same building block as
        // every other page with areas side by side.
        $panes = [];

        if (! $alone) {
            // ⚠️ *35 zu 65 — erst «mach mal die baumansicht etwas breiter» (40 %), dann «baum kann 2/3 so breit sein wie jetzt» (D-776, 27 %),
            // dann am 18.11. «der baum zu schmal» (D-1449, 35 %), und mit der Zeile je Knoten «noch ein bisschen schmaler» (D-1450, 31 %).*
            $panes[] = ['class' => $big ? 'taxmod-tree-column-full' : 'taxmod-tree-column', 'width' => $big ? Split::REST : '31%',
                'html' => '<div class="taxmod-tree-pane taxmod-pane-clip" id="' . self::TREE_PANE . '">' . $left . '</div>'];
        }

        if (! $big) {
            $panes[] = ['class' => $alone ? 'taxmod-detail-column-full' : 'taxmod-detail-column',
                // O4 (Stefan 19.12.): «Zurück zum Baum» stands in the node's own bar under its head ({@see self::scopedDetail()}).
                'html' => '<div class="taxmod-detail-pane taxmod-pane-clip">'
                    . ($nurBaum ? '' : $times->measure(__('Detail', 'taxmod'), fn (): string => $this->detail($selected, $rows, $root)))
                    . '</div>'];
        }

        $html .= Split::layout($panes, 'taxmod-node-layout' . ($big ? ' taxmod-tree-big' : ''));

        // ⚠️ *Der eine Auswahlbaum der Seite, ausserhalb jedes Formulars — seine Zeilen schicken nie etwas ab (D-815). Dahinter die Körper der
        // Satzdialoge, einmal je gleichem Körper (D-866) — zuletzt, weil erst jetzt alle gezeichnet sind.*
        // ⚠️ *Das Wort für den Fall, dass eine nachgeladene Liste abgelaufen ist (D-898) — übersetzt hier, gelesen vom Skript.*
        // ⚠️ *Wohin der Wähler über «jeden Satz unter Model» fragt (D-958) — Adresse samt Nonce einmal je Seite, nicht je Feld.*
        $worte = '<span hidden id="taxmod-words"' . self::wordAttributes() . '></span>';

        $html .= $picker . ($nurBaum ? '' : $times->measure(__('Record dialogs', 'taxmod'), fn (): string => \Taxmod\WordPress\Draw\SharedTemplates::of($this->rendering->sharedRecordBodies(), new \Taxmod\WordPress\Draw\EdgeDrawer(), $this->grosseKoerperAuslagern(...)))) . $worte;

        // e2e 12.12.: embedded in a module's page (Gesamtbaum, Materialgruppen, Feldkatalog) the head names that page, not «Modell».
        $title = $this->pageSlug() !== 'taxmod' && function_exists('get_admin_page_title') ? trim(wp_strip_all_tags((string) get_admin_page_title())) : '';
        // O1b (Stefan 19.12.): a node standing alone is named large in the page head, like a material («Materialgruppen – Widerstände»).
        $title = $alone && $title !== '' ? $title . ' – ' . $selected->name : $title;

        return Screen::list($title !== '' ? $title : __('Model', 'taxmod'), [['html' => $html . $times->line(strlen($html))]], attributes: $attributes);
    }

    /** Ab welcher Grösse ein Satzdialog-Körper nachgeladen wird statt in der Seite zu stehen ([D-898](../../../docs/NewConcept/90-decision-log.md)). */
    private const NACHLADEN_AB = 20000;

    /** Der Akt, unter dem das Skript einen ausgelagerten Körper holt (D-898). */
    public const SHARED_BODY_ACTION = 'taxmod_shared_body';

    /**
     * Einen grossen Körper ablegen und die Adresse geben, unter der das Skript ihn holt — sonst null, dann steht er in der Seite.
     *
     * ⚠️ *Abgelegt als Transient unter seinem Schlüssel, und der Schlüssel ist der Hash des Inhalts (D-866): ein veralteter Körper
     * kann nicht ausgeliefert werden, weil ein geänderter einen anderen Schlüssel hat. Ein Tag reicht für eine offene Seite; ist er
     * abgelaufen, sagt das Skript es und bittet ums Neuladen.*
     */
    private function grosseKoerperAuslagern(string $schluessel, string $koerper): ?string
    {
        if (strlen($koerper) < self::NACHLADEN_AB) {
            return null;
        }

        // Review 2026-11-17 (E8): written only when missing — the key is the content's hash, so a body already there is this one,
        // and every write would make the drawing run's read memory forget.
        if (get_transient('taxmod_body_' . $schluessel) === false) {
            set_transient('taxmod_body_' . $schluessel, $koerper, DAY_IN_SECONDS);
        }

        return add_query_arg([
            'action'        => self::SHARED_BODY_ACTION,
            'key'           => $schluessel,
            '_taxmod_nonce' => wp_create_nonce(self::SHARED_BODY_ACTION),
        ], admin_url('admin-post.php'));
    }

    /** Einen ausgelagerten Körper ausliefern (D-898) — Fähigkeit, Nonce, Schlüssel prüfen, dann nur der abgelegte Inhalt. */
    public function handleSharedBody(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            wp_die(esc_html__('You are not allowed to shape the model.', 'taxmod'), '', ['response' => 403]); // G12: fragment fetched by script; a redirect would put a whole page into its slot (owner: review thread, D-1392)
        }

        check_admin_referer(self::SHARED_BODY_ACTION, '_taxmod_nonce');

        $schluessel = isset($_GET['key']) ? sanitize_key(wp_unslash($_GET['key'])) : '';
        $koerper    = preg_match('/^b[0-9a-f]{12}$/', $schluessel) === 1 ? get_transient('taxmod_body_' . $schluessel) : false;

        if (! is_string($koerper)) {
            wp_die(esc_html__('This list is no longer available. Please reload the page.', 'taxmod'), '', ['response' => 404]); // G12: fragment fetched by script; a redirect would put a whole page into its slot (owner: review thread, D-1392)
        }

        header('Content-Type: text/html; charset=utf-8');

        echo $koerper; // phpcs:ignore WordPress.Security.EscapeOutput — gezeichnet und escaped beim Zeichnen der Seite

        exit;
    }

    /**
     * The addresses and words the record choosers' script reads from its carrier (D-958, D-1011, D-1171) — once per page. The
     * model page carries them on `#taxmod-words`; a module's form on {@see RecordPick::words()}, because a field with 500 records
     * or more searches instead of loading (D-1587) and found no address on a module page.
     */
    public static function wordAttributes(): string
    {
        return ' data-reload-list="' . esc_attr__('This list is no longer available. Please reload the page.', 'taxmod') . '"'
            . ' data-record-search="' . esc_url(add_query_arg([
                'action'        => self::RECORD_SEARCH_ACTION,
                '_taxmod_nonce' => wp_create_nonce(self::RECORD_SEARCH_ACTION),
            ], admin_url('admin-post.php'))) . '"'
            // ⚠️ *Und woher der Baum daneben seine Knoten und die Sätze eines Knotens holt (D-1011) — beides erst, wenn er aufgeht.*
            . ' data-record-nodes="' . esc_url(add_query_arg([
                'action'      => self::RECORD_NODES_ACTION,
                '_ajax_nonce' => wp_create_nonce(self::RECORD_NODES_ACTION),
            ], admin_url('admin-post.php'))) . '"'
            . ' data-record-branch="' . esc_url(add_query_arg([
                'action'      => self::RECORD_BRANCH_ACTION,
                '_ajax_nonce' => wp_create_nonce(self::RECORD_BRANCH_ACTION),
            ], admin_url('admin-post.php'))) . '"'
            // D-1642: *und woher ein Wähler mit Vorgaben seine Chips holt.*
            . ' data-record-demands="' . esc_url(add_query_arg([
                'action'      => self::RECORD_DEMANDS_ACTION,
                '_ajax_nonce' => wp_create_nonce(self::RECORD_DEMANDS_ACTION),
            ], admin_url('admin-post.php'))) . '"'
            . ' data-demand-any="' . esc_attr__('any value', 'taxmod') . '"'
            . ' data-demand-hint="' . esc_attr__('Click: change the rule (= ≥ ≤ ≈ any). ×: any value.', 'taxmod') . '"'
            . ' data-demand-reset="' . esc_attr__('Reset the demands: every key value as its group says', 'taxmod') . '"'
            // ⚠️ *Und wohin ein neuer Satz aus dem Dialog geht (D-1171).*
            . ' data-record-create="' . esc_url(add_query_arg([
                'action'      => self::RECORD_CREATE_ACTION,
                '_ajax_nonce' => wp_create_nonce(self::RECORD_CREATE_ACTION),
            ], admin_url('admin-post.php'))) . '"'
            // F26b: *a record created in the tree dialog goes to the group chosen on its left.*
            . ' data-create-where="' . esc_attr__('Choose its group on the left first', 'taxmod') . '"'
            . ' data-browse-title="' . esc_attr__('Choose from the tree', 'taxmod') . '"'
            . ' data-browse-filter="' . esc_attr__('Search the tree …', 'taxmod') . '"'
            . ' data-node-filter="' . esc_attr__('Search the tree …', 'taxmod') . '"'
            . ' data-no-hits="' . esc_attr__('Nothing found.', 'taxmod') . '"'
            . ' data-other-family="' . esc_attr__('other logic family', 'taxmod') . '"'
            . ' data-searching="' . esc_attr__('Searching …', 'taxmod') . '"'
            . ' data-ok="' . esc_attr__('OK', 'taxmod') . '"'
            . ' data-take="' . esc_attr__('Take', 'taxmod') . '"'
            // D-804/K2 (Nacht-Review 12.12. D7): *der Baumdialog hat unten wie jeder Dialog «Abbrechen» neben seinem Knopf.*
            . ' data-cancel="' . esc_attr__('Cancel', 'taxmod') . '"'
            . ' data-failed="' . esc_attr__('Search failed: the server did not answer. Please try again.', 'taxmod') . '"'
            // ⚠️ *Was das Speichern im Hintergrund sagt, wenn keine Antwort kommt (D-1089).*
            . ' data-save-failed="' . esc_attr__('Not saved — the connection failed. Your input is still here.', 'taxmod') . '"';
    }

    /** D-1642: where the tree dialog of a choice with demands asks for its chips. */
    public const RECORD_DEMANDS_ACTION = 'taxmod_record_demands';

    /** Der Akt, unter dem der Wähler über «jeden Satz unter Model» seine Treffer holt ([D-958](../../../docs/NewConcept/90-decision-log.md), F3a). */
    public const RECORD_SEARCH_ACTION = 'taxmod_record_search';

    public const RECORD_NODES_ACTION = 'taxmod_record_nodes';

    public const RECORD_BRANCH_ACTION = 'taxmod_record_branch';

    /** Höchstens so viele Sätze zeigt ein Ast im Baum der Satzauswahl — wer mehr hat, sucht oder klickt tiefer (D-1011). */
    private const ASTSAETZE = 300;

    /** Höchstens so viele Treffer je Anfrage — die Liste unter dem Suchfeld, keine Seite. */
    private const SUCHTREFFER = 30;

    /**
     * Unter welchem Knoten die Satzauswahl sucht: `under` aus der Anfrage, sonst ganz `Model` ([D-1587](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Der Knoten kommt vom Wähler, also wird er geprüft: er muss unter `Model` liegen und nicht im Papierkorb — sonst gibt es keine
     * Wurzel und der Aufrufer antwortet 404. Aufgerufen erst nach Fähigkeit und Nonce (`CD-5`).*
     */
    private function searchRoot(): ?\Taxmod\Core\Model\Node
    {
        $model = $this->framework->rootOf(Branch::Model);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the callers check the nonce first.
        $unter = isset($_GET['under']) ? absint($_GET['under']) : 0;

        if ($unter === 0 || $unter === $model->id) {
            return $model;
        }

        // e2e 10.12. (Bezugsquelle › Firma, `under=13` «Organisation» unter Kontakt 3083): ein Ziel ausserhalb von Model ist auch ein
        // Ziel, wenn sein Zweig Sätze hält. Prüftor 10.12. (D-958): nie die oberste Wurzel oder ein Knoten über einer Zweig-Wurzel
        // (Primitives) — sonst wäre der ganze Baum durchsuchbar; nie Typen, Konstanten, Kombinierte (D-183); nie der Papierkorb.
        $knoten = (new \Taxmod\WordPress\Persistence\WpdbNodeRepository())->find($unter);

        if ($knoten === null || $knoten->parentId() === null) {
            return null;
        }

        $zweig = $this->framework->branchOf($knoten);
        $muell = $this->framework->trash();

        if ($zweig !== null && ! $zweig->holdsData()) {
            return null;
        }

        if ($knoten->id === $muell->id || $knoten->isDescendantOf($muell)) {
            return null;
        }

        foreach (Branch::cases() as $art) {
            $wurzel = $this->framework->rootOf($art);

            if ($zweig === null && ($wurzel->id === $knoten->id || $wurzel->isDescendantOf($knoten))) {
                return null;
            }
        }

        return $knoten;
    }

    /**
     * Für welches Feld gesucht wird: `for` ist der Name des Auswahlknopfs, wie die Seite ihn trägt — `…[Halter][Kante][Zeile][Feld]` oder
     * `…[Satz][Feld]` ([D-1587](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Geprüft, nicht geglaubt: das Feld muss es geben, es muss eine Vorbelegung tragen und auf die Wurzel der Suche zeigen — sonst
     * gilt keine Vorbelegung und die Suche antwortet wie ohne. Die Sätze dienen nur dem Urteil über die Treffer; ihre Werte verlassen den
     * Rand nicht.*
     *
     * @return array{relation: \Taxmod\Core\Model\Relation, row: int, holder: int}|null
     */
    private function searchField(\Taxmod\Core\Model\Node $wurzel): ?array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the callers check the nonce first.
        $name = isset($_GET['for']) ? sanitize_text_field(wp_unslash($_GET['for'])) : '';

        if (preg_match_all('/\[(\d+)\]/', $name, $treffer) < 2) {
            return null;
        }

        $zahlen   = array_map(intval(...), $treffer[1]);
        $anzahl   = count($zahlen);
        $relation = (new \Taxmod\WordPress\Persistence\WpdbRelationRepository())->byId($zahlen[$anzahl - 1]);

        if ($relation === null || $relation->toNodeId !== $wurzel->id || ! $this->rendering->shapesOffer($relation)) {
            return null;
        }

        return ['relation' => $relation, 'row' => $zahlen[$anzahl - 2], 'holder' => $anzahl >= 4 ? $zahlen[$anzahl - 4] : 0];
    }

    /**
     * Die Treffer, wie die Vorbelegung des Feldes sie will: was sie nicht behält, fällt weg; was passt, steht vorn und ist gekennzeichnet.
     *
     * @param array{relation: \Taxmod\Core\Model\Relation, row: int, holder: int}|null $feld
     * @param list<int> $ids
     * @return array{0: list<int>, 1: array<int, true>}
     */
    private function shapedByPreset(?array $feld, array $ids, int $hoechstens): array
    {
        if ($feld === null || $ids === []) {
            return [array_slice($ids, 0, $hoechstens), []];
        }

        [$behalten, $vorn] = $this->rendering->presetVerdictFor($feld['relation'], $ids, $feld['row'], $feld['holder']);

        if ($behalten !== null) {
            $ids = array_values(array_filter($ids, static fn (int $id): bool => isset($behalten[$id])));
        }

        if ($vorn !== null) {
            // *Stabil: unter gleich Passenden bleibt die Reihenfolge der Suche.*
            $stelle = array_flip($ids);
            usort($ids, static fn (int $a, int $b): int => (($vorn[$b] ?? 0) <=> ($vorn[$a] ?? 0)) ?: ($stelle[$a] <=> $stelle[$b]));
        }

        $ids = array_slice($ids, 0, $hoechstens);

        return [$ids, array_fill_keys(array_intersect($ids, array_keys($vorn ?? [])), true)];
    }

    /**
     * Sätze unter `Model` suchen und als JSON geben: je Treffer Id und Wort ([D-958](../../../docs/NewConcept/90-decision-log.md), F3a).
     *
     * ⚠️ *In der Reihenfolge von `CD-5`: Fähigkeit, Nonce, prüfen, säubern, dann eine Abfrage. Jedes Suchwort muss treffen — in einem
     * Textwert des Satzes oder im Namen seines Knotens («Transistor BC547» findet den BC547 unter Transistor). Das Wort jedes Treffers
     * rechnet dieselbe Zusammenfassung wie die Anzeige, damit Treffer und gewählter Satz gleich heissen.*
     */
    public function handleRecordSearch(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            wp_send_json_error(['message' => __('You are not allowed to shape the model.', 'taxmod')], 403);
        }

        if (! check_admin_referer(self::RECORD_SEARCH_ACTION, '_taxmod_nonce')) {
            wp_send_json_error([], 403);
        }

        $eingabe = isset($_GET['term']) ? sanitize_text_field(wp_unslash($_GET['term'])) : '';
        // D-1590 (3): the chips the chooser opens with — each a whole part of a hit's name; their words look the candidates up.
        $chips   = isset($_GET['chips']) && is_array($_GET['chips'])
            ? array_slice(array_values(array_filter(array_map(static fn (mixed $chip): string => sanitize_text_field(wp_unslash((string) $chip)), $_GET['chips']), static fn (string $chip): bool => $chip !== '')), 0, 8)
            : []; // `mixed`: a query value, made a string here
        $woerter = array_slice([...\Taxmod\Core\Listing\NameChips::words($chips), ...array_values(array_filter(preg_split('/\s+/u', mb_strtolower(trim($eingabe))) ?: [], static fn (string $w): bool => mb_strlen($w) >= 2))], 0, 5);
        // D-1642: chips with a rule — the guide record and the rules that differ from its category's; the hits are what fits it.
        $richt   = isset($_GET['guide']) ? absint($_GET['guide']) : 0;

        if ($richt > 0) {
            $this->sendFittingHits($richt, isset($_GET['demands']) && is_array($_GET['demands']) ? $_GET['demands'] : [], $woerter);
        }

        if ($woerter === []) {
            wp_send_json_success([]);
        }

        $model = $this->searchRoot();

        if ($model === null) {
            wp_send_json_error([], 404);
        }

        // *Unter einem Ziel gehören seine eigenen Sätze dazu; unter `Model` selbst liegt keiner (D-1587).*
        $knoten = $model->id === $this->framework->rootOf(Branch::Model)->id ? [] : [$model->id => $model];

        foreach ($this->tree->rowsUnder($model, [$this->framework->trash()->id]) as $zeile) {
            $knoten[$zeile['node']->id] = $zeile['node'];
        }

        $bedingungen = [];

        foreach ($woerter as $wort) {
            $treffen = [];

            foreach ($knoten as $id => $k) {
                if (str_contains(mb_strtolower($k->name), $wort)) {
                    $treffen[] = $id;
                }
            }

            $bedingungen[] = ['text' => $wort, 'nodes' => $treffen];
        }

        $records = new \Taxmod\WordPress\Persistence\WpdbRecordRepository();
        $feld    = $this->searchField($model);
        // *Eine Vorbelegung urteilt über die Treffer, also braucht sie mehr als die gezeigten — sonst bliebe nach dem Filtern nichts.*
        // *Chips urteilen erst über die Namen, also kommen wie bei einer Vorbelegung mehr Kandidaten als gezeigt.*
        // *Live-Check 63b: die Treffer kamen in der Reihenfolge der Datenbank — es werden mehr gelesen und nach ihrem Wort gereiht (SearchRank).*
        // Scan-Engine (Stefan 2026-12-18): a label code, an EAN or a part number off a distributor's label names its records — those
        // under this target stand alone; anything else is searched by its words.
        $gescannt = $eingabe === '' ? [] : \Taxmod\WordPress\Printing\ScanLookup::recordsAt($eingabe, array_keys($knoten));
        $ids      = $gescannt !== [] ? $gescannt : $records->recordsMatching(array_keys($knoten), $bedingungen, self::ASTSAETZE);
        [$ids, $passend] = $this->shapedByPreset($feld, $ids, self::ASTSAETZE);

        if ($ids === []) {
            wp_send_json_success([]);
        }

        // *Das Wort aus der Zusammenfassung über eine gedachte Kante auf `Model` — ohne Feldwahl, also das erste Textfeld je Satz.*
        $kante = \Taxmod\Core\Model\Relation::attribute(0, $model->id, $model->id, \Taxmod\Core\Model\RelationKind::Aggregation, 'search', 0);
        $worte = $this->rendering->summaryTextsOf([['relation' => $kante, 'records' => $ids]])[0] ?? [];
        // *Vorbelegte Treffer bleiben vorn (D-1587), dahinter die übrigen nach ihrem Wort; gezeigt werden höchstens SUCHTREFFER.*
        $nachSatz = [];

        foreach ($records->byIds($ids) as $satz) {
            $nachSatz[$satz->id] = $satz->nodeId;
        }

        // *Live-Check 64: «1×8 polig · Stiftleiste» trifft über seinen Knoten — der Ort zählt beim Reihen mit, wie er in der Liste steht.*
        $orte    = [];

        foreach ($ids as $id) {
            $orte[$id] = isset($nachSatz[$id], $knoten[$nachSatz[$id]]) ? $knoten[$nachSatz[$id]]->name : '';
        }

        $gereiht = \Taxmod\Core\Listing\SearchRank::ordered($ids, $worte, $woerter, $orte);
        $vorn    = array_values(array_filter($gereiht, static fn (int $id): bool => isset($passend[$id])));
        $rest    = array_values(array_filter($gereiht, static fn (int $id): bool => ! isset($passend[$id])));
        $ids     = array_slice([...$vorn, ...$rest], 0, $chips === [] ? self::SUCHTREFFER : self::ASTSAETZE);

        if ($chips !== []) {
            $ids = array_slice(array_values(array_filter($ids, static fn (int $id): bool => \Taxmod\Core\Listing\NameChips::keeps((string) ($worte[$id] ?? ''), $chips))), 0, self::SUCHTREFFER);

            if ($ids === []) {
                wp_send_json_success([]);
            }
        }

        $aus = [];

        foreach ($ids as $id) {
            $aus[] = ['id' => $id, 'word' => (string) ($worte[$id] ?? '#' . $id), 'node' => $orte[$id] ?? '', 'match' => isset($passend[$id]), 'other' => self::otherFamily((string) ($worte[$id] ?? ''), $woerter)];
        }

        wp_send_json_success($aus);
    }

    /**
     * D-1642: the hits of a choice under its chips with a rule — the records of the guide's group (and below) that fit the guide under
     * these demands, by the one comparison of the bill of materials ({@see \Taxmod\WordPress\ModelDoor::fittingKeyValuesOf()}),
     * narrowed by the typed words. One read of the candidates, one comparison (CD-7).
     *
     * @param array<mixed>  $rawDemands `mixed`: query input, key field → rule
     * @param list<string>  $woerter    the typed words and the words of plain chips
     */
    private function sendFittingHits(int $richt, array $rawDemands, array $woerter): never
    {
        $vorgaben = [];

        foreach (array_slice($rawDemands, 0, 16, true) as $feld => $regel) {
            $regel = \Taxmod\Core\Addon\SubstituteRule::tryFrom(sanitize_key(wp_unslash((string) $regel)));

            if (absint($feld) > 0 && $regel !== null) {
                $vorgaben[] = ['field' => absint($feld), 'rule' => $regel->value];
            }
        }

        $records = new \Taxmod\WordPress\Persistence\WpdbRecordRepository();
        $satz    = $records->byIds([$richt])[$richt] ?? null;
        $gruppe  = $satz === null ? null : $this->editor->find($satz->nodeId);

        if ($gruppe === null) {
            wp_send_json_success([]);
        }

        $knoten = [$gruppe->id => $gruppe];

        foreach ($this->tree->rowsUnder($gruppe, [$this->framework->trash()->id]) as $zeile) {
            $knoten[$zeile['node']->id] = $zeile['node'];
        }

        $tuer = new \Taxmod\WordPress\ModelDoor();

        if ($woerter === []) {
            $ids = array_keys($tuer->recordsOf(array_keys($knoten), self::ASTSAETZE));
        } else {
            $bedingungen = [];

            foreach ($woerter as $wort) {
                $bedingungen[] = ['text' => $wort, 'nodes' => array_keys(array_filter($knoten, static fn ($k): bool => str_contains(mb_strtolower($k->name), $wort)))];
            }

            $ids = $records->recordsMatching(array_keys($knoten), $bedingungen, self::ASTSAETZE);
        }

        $ids = array_values(array_unique([$richt, ...array_map('intval', $ids)]));
        $ids = $tuer->fittingKeyValuesOf([0 => ['record' => $richt, 'candidates' => $ids, 'demands' => $vorgaben]])[0] ?? [];

        if ($ids === []) {
            wp_send_json_success([]);
        }

        $kante = \Taxmod\Core\Model\Relation::attribute(0, $gruppe->id, $gruppe->id, RelationKind::Aggregation, 'search', 0);
        $worte = $this->rendering->summaryTextsOf([['relation' => $kante, 'records' => $ids]])[0] ?? [];
        $orte  = [];

        foreach ($records->byIds($ids) as $treffer) {
            $orte[$treffer->id] = isset($knoten[$treffer->nodeId]) ? $knoten[$treffer->nodeId]->name : '';
        }

        $aus = [];

        foreach (array_slice(\Taxmod\Core\Listing\SearchRank::ordered($ids, $worte, $woerter, $orte), 0, self::SUCHTREFFER) as $id) {
            $aus[] = ['id' => $id, 'word' => (string) ($worte[$id] ?? '#' . $id), 'node' => $orte[$id] ?? '', 'match' => $id === $richt, 'other' => self::otherFamily((string) ($worte[$id] ?? ''), $woerter)];
        }

        wp_send_json_success($aus);
    }

    /**
     * N26 (Plan 2.0): a hit found only as the same function in another logic family — level and supply may differ, so the
     * chooser marks it; nothing is replaced on its own.
     *
     * @param list<string> $terms
     */
    private static function otherFamily(string $word, array $terms): bool
    {
        foreach ($terms as $term) {
            if (\Taxmod\Core\Listing\LogicPart::otherFamily($word, $term)) {
                return true;
            }
        }

        return false;
    }

    /**
     * D-1642: the chips of a record choice with demands — each key value of the guide record with its field, words and rule; the rule
     * is the row's own demand where it has one, else its category's (`base`). Also which fields of a demand take key field, rule and
     * value, and the row's demands that name no chip, so the script can empty them.
     *
     * ```mermaid
     * flowchart LR
     *   G[guide record] -->|composed_of, D-1540| C["chips: field · words · base rule"]
     *   H[holder row] -->|vorgaben_feld| D["its demands: part · field · rule"]
     *   C --> M[chip with its rule and part]
     *   D --> M
     * ```
     *
     * ⚠️ *In the order of `CD-5`: capability, nonce, validate. A fixed number of reads whatever the row holds (CD-7).*
     */
    public function handleRecordDemands(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            wp_send_json_error([], 403);
        }

        if (! check_ajax_referer(self::RECORD_DEMANDS_ACTION, false, false)) {
            wp_send_json_error([], 403);
        }

        $guide   = isset($_GET['guide']) ? absint($_GET['guide']) : 0;
        $holder  = isset($_GET['holder']) ? absint($_GET['holder']) : 0;
        $kante   = isset($_GET['demands']) ? absint($_GET['demands']) : 0;
        $vorgabe = $kante > 0 ? $this->editor->relationById($kante) : null;

        if ($guide === 0 || $vorgabe === null || $vorgabe->kind !== RelationKind::Composition) {
            wp_send_json_error([], 404);
        }

        $felder = $this->rendering->demandFieldsOf(array_values($this->editor->fieldsOf($vorgabe->toNodeId)));

        if ($felder['field'] === 0 || $felder['rule'] === 0) {
            wp_send_json_error([], 404);
        }

        $chips = (new \Taxmod\WordPress\ModelDoor())->demandChipsOf($guide);
        $namen = [];

        foreach ($chips === [] ? [] : (new \Taxmod\WordPress\Persistence\WpdbRelationRepository())->byIds(array_map(static fn (array $chip): int => $chip['field'], $chips)) as $relation) {
            $namen[$relation->id] = $relation->name;
        }

        // *Die Vorgaben der Zeile: nur Teile, die der Halter über genau diese Kante hält — eine Id aus der Anfrage ist Eingabe.*
        $teile = [];

        foreach ($holder === 0 ? [] : $this->data->valuesOf($holder) as $zeile) {
            if ($zeile->relationId === $kante && $zeile->value->reference !== null) {
                $teile[] = (int) $zeile->value->reference;
            }
        }

        $vorgaben = [];

        foreach ($teile === [] ? [] : $this->data->valuesOfMany($teile) as $teil => $zeilen) {
            $feld  = 0;
            $regel = '';

            foreach ($zeilen as $zeile) {
                if ($zeile->relationId === $felder['field']) {
                    $feld = (int) ($zeile->value->int ?? 0);
                } elseif ($zeile->relationId === $felder['rule']) {
                    $regel = (string) ($zeile->value->text ?? '');
                }
            }

            $vorgaben[] = ['part' => (int) $teil, 'field' => $feld, 'rule' => $regel];
        }

        $aus    = [];
        $belegt = [];

        foreach ($chips as $chip) {
            $eigene = null;

            foreach ($vorgaben as $v) {
                if ($v['field'] === $chip['field'] && ! isset($belegt[$v['part']])) {
                    $eigene = $v;
                    $belegt[$v['part']] = true;

                    break;
                }
            }

            $regel = \Taxmod\Core\Addon\SubstituteRule::tryFrom((string) ($eigene['rule'] ?? ''))?->value ?? $chip['rule'];
            $aus[]  = [
                'field'    => $chip['field'],
                'name'     => (string) ($namen[$chip['field']] ?? ''),
                'word'     => $chip['word'],
                'rule'     => $regel,
                'base'     => $chip['rule'],
                'quantity' => $chip['quantity'],
                'part'     => (int) ($eigene['part'] ?? 0),
            ];
        }

        wp_send_json_success([
            'chips'  => $aus,
            'fields' => $felder,
            // *Vorgaben ohne Chip (ein Kennwert, den das Richtmaterial nicht mehr trägt) gehen beim Übernehmen mit.*
            'loose'  => array_values(array_map(static fn (array $v): int => $v['part'], array_filter($vorgaben, static fn (array $v): bool => ! isset($belegt[$v['part']])))),
        ]);
    }

    /**
     * Die Knoten unter `Model` für den Baum neben der Suche — Id, Name, Tiefe, ohne Sätze ([D-1011](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Sein Wort am 2026-10-28: «Erst Text, dann Baum». Der ganze Baum samt Sätzen war zu schwer (D-898, D-958); also kommen erst nur
     * die Knoten, und die Sätze eines Knotens fragt {@see self::handleRecordBranch()}, wenn er angeklickt wird.*
     */
    public function handleRecordNodes(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            wp_send_json_error([], 403);
        }

        if (! check_ajax_referer(self::RECORD_NODES_ACTION, false, false)) {
            wp_send_json_error([], 403);
        }

        $wurzel = $this->searchRoot();

        if ($wurzel === null) {
            wp_send_json_error([], 404);
        }

        // *Unter einem Ziel steht es selbst zuoberst — seine eigenen Sätze brauchen einen Knoten zum Anklicken (D-1587).*
        $eigene = $wurzel->id !== $this->framework->rootOf(Branch::Model)->id;
        $aus    = $eigene ? [['id' => $wurzel->id, 'name' => $wurzel->name, 'depth' => 0]] : [];

        foreach ($this->tree->rowsUnder($wurzel, [$this->framework->trash()->id]) as $zeile) {
            if ($zeile['hidden'] ?? false) {
                continue;
            }

            $aus[] = ['id' => $zeile['node']->id, 'name' => $zeile['node']->name, 'depth' => (int) $zeile['depth'] + ($eigene ? 1 : 0)];
        }

        wp_send_json_success($aus);
    }

    /**
     * Die Sätze eines Knotens unter `Model` und seiner Unterknoten, mit dem Wort der Suche — höchstens {@see self::ASTSAETZE}
     * ([D-1011](../../../docs/NewConcept/90-decision-log.md)).
     */
    public function handleRecordBranch(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            wp_send_json_error([], 403);
        }

        if (! check_ajax_referer(self::RECORD_BRANCH_ACTION, false, false)) {
            wp_send_json_error([], 403);
        }

        $gefragt = isset($_GET['node']) ? absint($_GET['node']) : 0;
        // e2e 10.12.: a target outside Model (contacts) opens its branches too — the asked node lies under the field's target.
        $wurzel  = $this->searchRoot() ?? $this->framework->rootOf(Branch::Model);
        $knoten  = [$wurzel->id => $wurzel];

        foreach ($this->tree->rowsUnder($wurzel, [$this->framework->trash()->id]) as $zeile) {
            $knoten[$zeile['node']->id] = $zeile['node'];
        }

        if (! isset($knoten[$gefragt])) {
            wp_send_json_error([], 404);
        }

        $ast = [$gefragt];

        foreach ($this->tree->rowsUnder($knoten[$gefragt], [$this->framework->trash()->id]) as $zeile) {
            $ast[] = $zeile['node']->id;
        }

        $records = new \Taxmod\WordPress\Persistence\WpdbRecordRepository();
        $ids     = [];
        $ort     = [];

        foreach ($records->ofNodes($ast) as $knotenId => $saetze) {
            foreach ($saetze as $satz) {
                if (count($ids) >= self::ASTSAETZE || $satz->recordType === \Taxmod\Core\Model\RecordType::Settings) {
                    continue;
                }

                $ids[]          = $satz->id;
                $ort[$satz->id] = $knotenId;
            }
        }

        // *Auch im Baum gilt die Vorbelegung des Feldes: gefiltert bleibt gefiltert, Passendes steht vorn (D-1587).*
        [$ids, $passend] = $this->shapedByPreset($this->searchField($wurzel), $ids, self::ASTSAETZE);

        $kante = \Taxmod\Core\Model\Relation::attribute(0, $gefragt, $gefragt, \Taxmod\Core\Model\RelationKind::Aggregation, 'branch', 0);
        $worte = $ids === [] ? [] : ($this->rendering->summaryTextsOf([['relation' => $kante, 'records' => $ids]])[0] ?? []);
        $aus   = [];

        foreach ($ids as $id) {
            // *Live-Check 02.12.: «node» ist der Name der Gruppe, wie bei der Suche — als Zahl stand ihre ID im Baum.*
            $aus[] = ['id' => $id, 'word' => (string) ($worte[$id] ?? '#' . $id), 'node' => isset($ort[$id], $knoten[$ort[$id]]) ? $knoten[$ort[$id]]->name : '', 'match' => isset($passend[$id])];
        }

        wp_send_json_success($aus);
    }

    /**
     * «Review nötig» above the form of a record created with its name only (D-1255); saving the form clears it.
     */
    public static function reviewNote(int $recordId): string
    {
        if ($recordId <= 0 || \Taxmod\WordPress\Persistence\RecordReviews::among([$recordId]) === []) {
            return '';
        }

        return '<p class="taxmod-review-needed">' . \Taxmod\Core\Renderer\IconMarkup::dashicon('flag', __('Review needed', 'taxmod'))
            . ' ' . esc_html__('Review needed: created with its name only. Check the fields and save once to confirm.', 'taxmod') . '</p>';
    }

    /** Der Akt, unter dem der Satzdialog an einem Knoten einen neuen Satz mit Namen anlegt ([D-1171](../../../docs/NewConcept/90-decision-log.md)). */
    public const RECORD_CREATE_ACTION = 'taxmod_record_create';

    /**
     * Einen neuen Satz aus dem Satzdialog anlegen und als JSON geben: Id und Wort ([D-1171](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Sein Wort: «man soll auch eine neue eingeben können zum beispiel in bauteil». Der Name geht in das erste Pflichtfeld des Knotens,
     * das Text hält und hier nicht gerechnet wird ([D-888](../../../docs/NewConcept/90-decision-log.md)); hat der Knoten keins, bleibt das
     * «+» mit der Seite des Knotens. Ein Akt, eine Änderungsnummer — rückgängig wie jedes Anlegen.*
     */
    public function handleRecordCreate(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::WRITE_DATA)) {
            wp_send_json_error(['message' => __('You are not allowed to shape the model.', 'taxmod')], 403);
        }

        if (! check_ajax_referer(self::RECORD_CREATE_ACTION, false, false)) {
            wp_send_json_error(['message' => __('This page is out of date. Please reload it.', 'taxmod')], 403);
        }

        $gefragt = isset($_POST['node']) ? absint($_POST['node']) : 0;
        $name    = isset($_POST['name']) ? trim(sanitize_text_field(wp_unslash($_POST['name']))) : '';

        if ($name === '') {
            wp_send_json_error(['message' => __('Enter a name first.', 'taxmod')], 400);
        }

        // D-1509: records stand under Model and under a main branch of their own (Kontakt since D-884) — the same line as D-890
        // draws for writing: no framework node, nothing in the trash, nothing under the value branches.
        $knoten = $gefragt > 0 ? (new \Taxmod\WordPress\Persistence\WpdbNodeRepository())->find($gefragt) : null;
        $ast = $knoten === null ? null : $this->framework->branchOf($knoten);
        $anlegbar = $knoten !== null
            && ! $this->framework->isProtected($knoten)
            && ! in_array($this->framework->trash()->id, [...$knoten->ancestorIds(), $knoten->id], true)
            && ($ast === null || $ast === Branch::Model);

        if (! $anlegbar) {
            wp_send_json_error(['message' => __('No records can be created here.', 'taxmod')], 404);
        }

        $namensfeld = null;

        foreach ($this->fieldsWithTypes($gefragt) as ['relation' => $r, 'type' => $type]) {
            if ($namensfeld === null && $type === SimpleType::Text && $r->kind === RelationKind::Composition && $r->multiplicity === Multiplicity::ExactlyOne
                && ! $r->readOnly && ! $this->rendering->zusammengesetztHier($r, $gefragt)) {
                $namensfeld = $r;
            }
        }

        if ($namensfeld === null) {
            wp_send_json_error(['message' => __('This node has no name field — use + to create the record on its page.', 'taxmod')], 409);
        }

        $this->changelog->beginAct();
        $akt = null;

        try {
            $satz = $this->savedWhole(function () use ($gefragt, $namensfeld, $name): NodeRecord {
                $satz = $this->data->create($gefragt, RecordType::User);
                $this->writeRecord($gefragt, $satz->id, wp_slash([$namensfeld->id => $name]), null, null, self::neutralLocale());
                // D-1255: a record with only its name needs a review, until it is saved once in the full form.
                \Taxmod\WordPress\Persistence\RecordReviews::mark($satz->id);

                return $satz;
            });
            // D-1488: the record created from a chooser is one change number, undone like any other.
            $akt = $this->changelog->currentAct();
        } catch (DomainError $error) {
            wp_send_json_error(['message' => $error->getMessage()], 422);
        } finally {
            $this->changelog->endAct();
        }

        wp_send_json_success(['id' => $satz->id, 'word' => $name, 'act' => $akt]);
    }

    /**
     * «+» beside a choice list (D-1755): a new value in the list by its name, as JSON — id and word. *Stefan 12.12. «Und 1:1 Patch, Kreuz,
     * Null-Modem … würde ich da gerne hinzufügen, aber hier fehlt wieder der Plus-Button»; Karte «'+' an erweiterbaren Listen».* Only a
     * list the renderer offers it for ({@see \Taxmod\Core\Service\Rendering::takesNewValues()}); a name already in the list is that
     * value, not a second one. One act — undone like every creation.
     */
    public function handleChoiceAdd(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::MODEL)) {
            wp_send_json_error(['message' => __('You are not allowed to shape the model.', 'taxmod')], 403);
        }

        if (! check_ajax_referer(\Taxmod\WordPress\Draw\EdgeDrawer::CHOICE_ADD_ACTION, false, false)) {
            wp_send_json_error(['message' => __('This page is out of date. Please reload it.', 'taxmod')], 403);
        }

        $liste = isset($_POST['node']) ? absint($_POST['node']) : 0;
        $name  = isset($_POST['name']) ? trim(sanitize_text_field(wp_unslash($_POST['name']))) : '';

        if ($name === '') {
            wp_send_json_error(['message' => __('Enter a name first.', 'taxmod')], 400);
        }

        $feld = isset($_POST['field']) ? absint($_POST['field']) : 0;

        if (! $this->rendering->takesNewValues($liste, $feld)) {
            wp_send_json_error(['message' => __('This list takes no new values.', 'taxmod')], 409);
        }

        $knoten = new \Taxmod\WordPress\Persistence\WpdbNodeRepository();
        $vater  = $knoten->find($liste);

        foreach ($vater === null ? [] : $knoten->childrenOf($vater) as $kind) {
            if (mb_strtolower(trim($kind->name)) === mb_strtolower($name)) {
                wp_send_json_success(['id' => $kind->id, 'word' => $kind->name, 'act' => null]);
            }
        }

        $this->changelog->beginAct();

        try {
            $neu = $this->createChild($name, $liste, null);
            $akt = $this->changelog->currentAct();
        } catch (DomainError $error) {
            wp_send_json_error(['message' => $error->getMessage()], 422);
        } finally {
            $this->changelog->endAct();
        }

        wp_send_json_success(['id' => $neu->id, 'word' => $neu->name, 'act' => $akt]);
    }

    // ---------------------------------------------------------------- the tree

    /**
     * @param list<array{node: Node, depth: int, hasChildren: bool, collapsed: bool, isFirst: bool, isLast: bool}> $rows
     * @param list<int>                                                                                           $collapsed
     */
    /**
     * Wonach gerade gesucht wird — leer, wenn nicht gesucht wird.
     */
    private function searchTerm(): string
    {
        return isset($_GET['taxmod_search'])
            ? trim(sanitize_text_field(wp_unslash($_GET['taxmod_search'])))
            : '';
    }

    /**
     * Nur die Zeilen, die passen — mitsamt dem Weg zu ihnen.
     *
     * ⚠️ **Der Weg gehoert dazu, sonst haengen die Treffer in der Luft.** *Ein Treffer drei Ebenen
     * tief ohne seine Vorfahren waere eine Zeile ohne Zusammenhang — und die Einrueckung wuerde
     * eine Hierarchie behaupten, die im Bild fehlt.*
     *
     * @param list<array{node: Node, depth: int, hasChildren: bool, collapsed: bool}> $rows
     * @return list<array{node: Node, depth: int, hasChildren: bool, collapsed: bool}>
     */
    private function matching(array $rows, string $gesucht): array
    {
        $nadel   = mb_strtolower($gesucht);
        $behalten = [];

        foreach ($rows as $row) {
            if (! str_contains(mb_strtolower($row['node']->name), $nadel)) {
                continue;
            }

            $behalten[$row['node']->id] = true;

            foreach ($row['node']->ancestorIds() as $id) {
                $behalten[$id] = true;
            }
        }

        $aus = [];

        foreach ($rows as $row) {
            if (isset($behalten[$row['node']->id])) {
                $aus[] = $row;
            }
        }

        return $aus;
    }

    private function table(array $rows, string $mode, array $collapsed, ?Node $selected, string $gesucht = '', ?Node $leer = null): string
    {
        // ⚠️ **Eine erfolglose Suche nimmt das Suchfeld nicht mit**
        // ([D-694](../../../docs/NewConcept/90-decision-log.md)). *Sein Befund: «wenn ich eine suche
        // eingebe und der baum nichts findet verschwindet auch das suchfeld, das ist falsch.»
        // **Hier stand die frühe Rückgabe über allem**, also auch über dem Feld — und damit war die
        // Seite eine Sackgasse: kein Treffer, kein Feld, kein Weg zurück ausser über das Menü.*
        //
        // ⚠️ *Zwei verschiedene Sätze, weil es zwei verschiedene Lagen sind: **leer** heisst «hier
        // ist noch nichts», **nichts gefunden** heisst «hier ist etwas, nur nicht das».*
        if ($rows === []) {
            if ($gesucht === '' || $leer === null) {
                return '<p><em>' . esc_html__('Nothing here yet.', 'taxmod') . '</em></p>';
            }

            return \Taxmod\WordPress\Draw\Markup::of($this->rendering->treeFor(
                [],
                cell: \Taxmod\Core\Renderer\TreeNodeRenderer::NAME,
                level: \Taxmod\Core\Renderer\Level::Admin,
                developerMode: $this->zeigtSchreibzahl(),
                filterName: 'taxmod_search',
                filterValue: $gesucht,
                leer: $leer,
                filterForm: self::TREE_SEARCH_FORM
            ))
                . '<p><em>' . esc_html__('Nothing matches that.', 'taxmod') . '</em></p>';
        }

        // ⚠️ **The whole row is the cell's now** (D-367). The boundary supplies only what the core
        // cannot make — a **URL** and the **buttons**, both of which carry WordPress facts and
        // depend on what is allowed for that node — and the renderer decides the shape: link around
        // icon and name, controls after it.
        $actions = [];
        $hrefs   = [];
        $submits = [];
        $toggles = [];

        // ⚠️ **Resolved once for every row** (`CD-7`): the eye has to know whether it is offering to
        // hide or to reveal, and asking per row would be a walk per row.
        //
        // ⚠️ *`showsHidden()` is asked again here rather than threaded down as a parameter. It is a
        // fact about **this request** and it already has exactly one reader — passing it through two
        // methods would make a second place that could disagree with the first.*
        $hidden     = $this->hiddenAmong($rows);
        $showHidden = $this->showsHidden();
        // D-1574 (D): im eingegrenzten Baum parkt nur eine leere Gruppe — welche Sätze tragen, einmal für alle Zeilen (`CD-7`).
        $this->filledNodes = $this->scopeFromRequest() === null ? [] : $this->nodesWithRecords(array_map(static fn (array $row): int => $row['node']->id, $rows));

        foreach ($rows as $row) {
            $node               = $row['node'];
            $actions[$node->id] = $this->rowActions($row, $mode, $hidden[$node->id] ?? false, $showHidden);
            $submits[$node->id] = $this->submissionFor($node->id);
            // ⚠️ **The fragment is what keeps the tree where it was.** Selecting a node is a full page
            // load, so a fresh document starts at the top and the row a person just clicked is off
            // screen again. *`#taxmod-node-<id>` makes the browser scroll that row into view — inside
            // the tree's own scroll pane — with no script and nothing stored.*
            // ⚠️ **No `#fragment` any more, and dropping it is the third time the same lesson.** It was
            // the interim for a screen with no script; the script exists now
            // ([D-408](../../../docs/NewConcept/90-decision-log.md)) and restores the exact offset — so
            // the fragment was competing with it: the browser jumped to the row, then the script moved
            // the tree back, one visible flicker per click.
            //
            // ⚠️ *`scroll-margin-top` went for exactly this reason an hour earlier, and it is worth
            // stating as a habit rather than as three coincidences: **a workaround that outlives its
            // reason becomes a second answer to a question that already has one.***
            //
            // ⚠️ *The row still keeps its `id` — nothing points at it now, and it costs a few bytes to
            // leave an address in place for whatever wants to link to a node later.*
            $hrefs[$node->id] = $this->backTo($node->id);

            if ($row['hasChildren']) {
                $toggles[$node->id] = $this->toggleUrl($node->id, $row['collapsed'], $collapsed);
            }
        }

        // ⚠️ **Nothing here builds markup any more.** The walker nests, the cell draws, and the
        // screen supplies only what the core cannot make: URLs, nonces and the words on the
        // controls. That is `R1` for the left-hand side.
        return \Taxmod\WordPress\Draw\Markup::of($this->rendering->treeFor(
            $rows,
            $actions,
            $hrefs,
            $submits,
            $toggles,
            $selected?->id,
            \Taxmod\Core\Renderer\TreeNodeRenderer::NAME,
            '',
            \Taxmod\Core\Renderer\Level::Admin,
            // ⚠️ **A circumstance, read from the option** (D-389) — the write count is a diagnostic
            // and waits for developer mode, which is now a fact about the installation.
            //
            // ⚠️ **Und seit [D-705](../../../docs/NewConcept/90-decision-log.md) hat er seinen eigenen
            // Haken darunter.** *Ein Modus, vier Sichtfilter — der Haken zieht nur, während der Modus
            // an ist ({@see SettingsScreen::developerShows()}).*
            $this->zeigtSchreibzahl(),
            // Nur der Modellbaum sucht ueber den Server -- der Auswahldialog hat alle Zeilen da
            // und filtert im Browser. Der Feldname entscheidet, welches von beidem gilt.
            $mode === 'tree' ? 'taxmod_search' : '',
            $gesucht,
            null,
            // ⚠️ **Die Klasse steht im Baum dabei** ([D-716](../../../docs/NewConcept/90-decision-log.md)),
            // übersetzt hier am Rand (`AR-2`) — nur im Modellbaum, nicht im Papierkorb.
            $mode === 'tree' ? $this->classLabelsFor($rows) : [],
            filterForm: $mode === 'tree' ? self::TREE_SEARCH_FORM : ''
        ));
    }

    /**
     * Je Zeile der übersetzte Name der Knotenklasse.
     *
     * @param  list<array{node: Node}> $rows
     * @return array<int, string>
     */
    private function classLabelsFor(array $rows): array
    {
        $labels = [];

        foreach ($rows as $row) {
            $labels[$row['node']->id] = self::className($row['node']->klasse);
        }

        return $labels;
    }

    /**
     * Wie eine Knotenklasse für einen Menschen heisst — **hier** übersetzt, weil der Kern nur den
     * Schlüssel kennt (`AR-2`, {@see \Taxmod\Core\Model\NodeClass\NodeClass::classKey()}).
     */
    public static function className(string $klasse): string
    {
        $key = Contracts::isKnown($klasse) ? Contracts::of($klasse)->key : $klasse;

        return match ($key) {
            'category'   => __('Category', 'taxmod'),
            'choice'     => __('Choice', 'taxmod'),
            'constant'   => __('Constant', 'taxmod'),
            'unit'       => __('Unit', 'taxmod'),
            'quantity'   => __('Quantity', 'taxmod'),
            'unit value' => __('Unit value', 'taxmod'),
            'composite type' => __('Composite data type', 'taxmod'),
            'integer', 'int'     => __('Integer', 'taxmod'),
            'double', 'decimal'  => __('Decimal', 'taxmod'),
            'text'               => __('Text', 'taxmod'),
            'character', 'char'  => __('Character', 'taxmod'),
            'bool'               => __('Boolean', 'taxmod'),
            'email'              => __('Email', 'taxmod'),
            'datetime'           => __('Date and time', 'taxmod'),
            'color'              => __('Color', 'taxmod'),
            'version'            => __('Version', 'taxmod'),
            'node_ref'           => __('Node reference', 'taxmod'),
            'user_ref'           => __('User reference', 'taxmod'),
            default              => ucfirst($key),
        };
    }

    /**
     * Die Klasse, die das Formular für ein neues Kind nennt — oder `null` für die Vorwahl des Vaters.
     *
     * ⚠️ *Nur ein Name aus dem Inventar kommt durch (`CD-5`: validieren, dann handeln); alles andere
     * ist «nichts gewählt», und der Kern nimmt die Vorwahl ([D-716](../../../docs/NewConcept/90-decision-log.md)).*
     */
    private function requestedClass(): ?string
    {
        $klasse = isset($_POST['klasse']) ? sanitize_text_field(wp_unslash((string) $_POST['klasse'])) : '';

        return $klasse !== '' && Contracts::isKnown($klasse) ? $klasse : null;
    }

    /**
     * Der Dialog hinter dem «+»: Name (leer heisst «New node») und Klasse, dann anlegen oder abbrechen
     * ([D-730](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Ein Dialog je «+», also einer je Baumzeile und einer im Kopf — jeder mit eigener Schalter-Id, sonst öffnete
     * ein Klick alle.*
     */
    /**
     * Der Dialog vor «in die Kinder schieben»: die Kinder als Haken (D-750).
     *
     * @param list<Node> $kinder
     */
    private function pushToChildrenDialog(Relation $relation, array $kinder): Dialog
    {
        $body = '';

        foreach ($kinder as $kind) {
            $body .= '<label class="taxmod-dialog-field"><input type="checkbox" name="children[]" value="' . (int) $kind->id . '"><span>' . esc_html($kind->name) . '</span></label>';
        }

        return new Dialog(
            'taxmod-push-' . $relation->id,
            /* translators: %s: the name of the field. */
            sprintf(__('Move «%s» into which children?', 'taxmod'), $relation->name),
            $body,
            __('Move', 'taxmod'),
            __('Cancel', 'taxmod')
        );
    }

    private ?FieldCatalogue $catalogue = null;

    /** The Feldkatalog's base types of this model, read once per request; null without type nodes ([D-1553](../../../docs/NewConcept/90-decision-log.md)). */
    private function catalogue(): ?FieldCatalogue
    {
        return $this->types === null ? null : ($this->catalogue ??= CatalogueBase::catalogue($this->types));
    }

    /** D-1553: a relation never points at a base type directly — refused, with what to do instead (U2). */
    private function baseTypeRefusal(int $target): ?string
    {
        $node = $target > 0 ? $this->editor->find($target) : null;

        if ($node === null || $this->catalogue()?->roleOf($node) !== CatalogueRole::BaseType) {
            return null;
        }

        /* translators: %s: the name of the base type, e.g. Integer. */
        return sprintf(__('«%s» is a base type. A field points at a data element: choose one below it, or create one there first.', 'taxmod'), $node->name);
    }

    /**
     * D-1555: creating a node below a base type makes a data element, so the similar ones below the same base type are shown
     * first; only with «Create anyway» ticked is it made anyway (U3, U4). Same name rule as MCP similar-fields. The dialog
     * shows them while the name is typed ({@see similarInDialog()}); this refusal holds when the act arrives without.
     */
    private function similarRefusal(string $name, int $parentId): ?string
    {
        $parent  = $parentId > 0 ? $this->editor->find($parentId) : null;
        $similar = $parent === null || ! empty($_POST['create_anyway']) ? [] : $this->similarTo($name, $parent);

        if ($similar === []) {
            return null;
        }

        return sprintf(
            /* translators: %s: the similar data elements, e.g. «Jahr» (#12), «Baujahr» (#40). */
            __('Similar data elements exist: %s. Use one of them, or tick «Create anyway».', 'taxmod'),
            implode(', ', array_map(static fn (Node $n): string => '«' . $n->name . '» (#' . $n->id . ')', array_slice($similar, 0, 5)))
        );
    }

    /** @return list<Node> the data elements below the same base type whose name is like $name; empty outside the catalogue. */
    private function similarTo(string $name, Node $parent): array
    {
        $catalogue = $this->catalogue();
        $base      = $catalogue?->baseTypeOf($parent);
        $baseNode  = $base === null ? null : $this->editor->find($base);

        return $name === '' || $catalogue === null || $baseNode === null ? []
            : $catalogue->similarElements($name, $parent, (new \Taxmod\WordPress\Persistence\WpdbNodeRepository())->subtreeOf($baseNode));
    }

    /**
     * D-1555 U3/U4 in the dialog: follows the typed name over `taxmod:chosen` (D-1551) and lists the similar data elements,
     * each with «Use», and only then «Create anyway». Nothing similar, nothing shown.
     */
    private function similarInDialog(Node $parent, string $id): string
    {
        $typed   = ChosenValue::of('name');
        $similar = is_string($typed) ? array_slice($this->similarTo(trim($typed), $parent), 0, 5) : [];
        $html    = '';

        if ($similar !== []) {
            $html .= '<span class="taxmod-similar-head">' . esc_html__('Similar data elements exist. Use one of them?', 'taxmod') . '</span>';

            foreach ($similar as $element) {
                $html .= '<span class="taxmod-similar-row"><span>' . esc_html($element->name) . ' <code>#' . (int) $element->id . '</code></span>'
                    . ListPage::button(__('Use', 'taxmod'), add_query_arg(['page' => 'taxmod', 'taxmod_node' => $element->id], admin_url('admin.php'))) . '</span>';
            }

            $html .= '<label class="taxmod-dialog-field">' . ListPage::field(InputKind::Tick, 'create_anyway', '1') . '<span>' . esc_html__('Create anyway', 'taxmod') . '</span></label>';
        }

        return '<span id="' . esc_attr($id . '-similar') . '" class="taxmod-similar" data-taxmod-follows="name">' . $html . '</span>';
    }

    /**
     * Die Detailseite im eingegrenzten Baum (D-1574, Prüftor C), seit O1–O5 (Stefan 19.12., «vor 1.0 umbauen» 22.12.) wie die Seite
     * eines Materials: der Kopf (Nummer, der Weg mit der übergeordneten Gruppe als Link, Kerndaten), darunter die eine Leiste mit
     * «Zurück zum Baum» vorn und den Akten des Knotens, dann die Reiter — «Felder» (nur die Feldliste), «Beschriftungen», zuletzt die
     * eines Moduls ({@see Plugin::SCOPED_TABS_FILTER}, im Lager «Materialien»). Gezeichnet wird nur der offene Reiter: ein Modul darf
     * seinen Inhalt als Closure geben, die erst beim Öffnen läuft (O2: «Materialien» brauchte über 5 s, auch wenn niemand sie ansah).
     *
     * @param list<array{node: Node, depth: int, hasChildren: bool, collapsed: bool, isFirst: bool, isLast: bool}> $rows
     */
    private function scopedDetail(Node $selected, array $rows, Node $root, Node $scope): string
    {
        // The fifth argument says the modeller draws a Closure only for the open tab; an older modeller passes four, and a module then
        // hands its HTML as before.
        $offered = (array) apply_filters(Plugin::SCOPED_TABS_FILTER, [], $selected->id, $scope->id, $this->backTo($selected->id), true);
        $tabs    = [];

        // D-1610, his word 2026-12-01: «eine schicke Datenansicht des Knotens und nicht diese technische Ansicht» — first, where the host asks.
        if ($this->hostOptions()['data_tab']) {
            $tabs['data'] = ['key' => 'data', 'label' => __('Data', 'taxmod'), 'count' => null, 'html' => fn (): string => $this->block(__('Data', 'taxmod'), fn (): string => $this->dataView($selected, $scope))];
        }

        // O3 (Stefan 19.12.): the tab says what it holds — the fields, nothing else. Its key stays `properties`, so older addresses still open it.
        $tabs['properties'] = ['key' => 'properties', 'label' => __('Fields', 'taxmod'), 'count' => null,
            'html' => fn (): string => $this->block(__('Fields', 'taxmod'), fn (): string => $this->attributes($selected, $rows))];
        // O5: the labels are a tab of their own instead of a box above the tabs. Their fields name the page form, so «Save» writes them
        // from this tab; on another tab they are not sent, and the save leaves them as they are ({@see self::saveLabels()}).
        $tabs['labels'] = ['key' => 'labels', 'label' => __('Labels', 'taxmod'), 'count' => null,
            'html' => fn (): string => $this->block(__('Labels', 'taxmod'), fn (): string => $this->labelsPanel($selected))];

        // O2: a module's tabs stand last (rightmost), so the page opens on the modeller's own tab and loads a module's list only when asked.
        foreach ($offered as $tab) {
            if (is_array($tab) && is_string($tab['key'] ?? null) && ! isset($tabs[sanitize_key($tab['key'])]) && is_string($tab['label'] ?? null)
                && (is_string($tab['html'] ?? null) || ($tab['html'] ?? null) instanceof \Closure)) {
                $tabs[sanitize_key($tab['key'])] = $tab + ['count' => null];
            }
        }

        $asked  = sanitize_key((string) $this->circumstance(self::SCOPED_TAB));
        $active = isset($tabs[$asked]) ? $asked : (string) array_key_first($tabs);
        $html   = $tabs[$active]['html'];
        // D-1704: on a big-tree host the node stands alone, and the way back into the tree leads its bar.
        $back   = $this->hostOptions()['big_tree']
            ? ListPage::button(__('Back to the tree', 'taxmod'), $this->backTo(null), icon: 'arrow-left-alt2')
            : '';

        return $this->block(__('Head', 'taxmod'), fn (): string => $this->scopedHead($selected, $scope))
            . '<div class="taxmod-record-bar taxmod-tree-back">' . $back
            . '<div class="taxmod-head-toolbar">' . $this->headToolbar($selected, $root) . '</div></div>'
            . '<div class="taxmod-page-block taxmod-scoped-tabs">'
            . StatusBar::views(array_map(static fn (array $tab): array => [(string) $tab['key'], (string) $tab['label'], is_int($tab['count']) ? $tab['count'] : null], array_values($tabs)), $active,
                fn (string $key): string => $this->backTo($selected->id, [self::SCOPED_TAB => $key]))
            . '<div class="taxmod-scoped-tab" data-taxmod-tab="' . esc_attr($active) . '">' . ($html instanceof \Closure ? (string) $html() : $html) . '</div></div>';
    }

    /**
     * O1/O1b/O4 (Stefan 19.12.): the head of a node in a scoped tree, the record head every detail page has (D-1788): its number and
     * the way down to it — each group above it a link, the last one the parent group — then the core data. The name itself stands
     * large in the page head ({@see self::drawPage()}).
     *
     * ⚠️ *Two reads: the groups above it in one `findMany`, the nodes below it; the fields come from the editor's cache the tab fills too.*
     */
    private function scopedHead(Node $selected, Node $scope): string
    {
        $above  = array_values(array_filter($selected->ancestorIds(), static fn (int $id): bool => $id !== $selected->id));
        $inside = array_slice($above, (int) array_search($scope->id, $above, true));
        $nodes  = in_array($scope->id, $above, true) ? $this->editor->findMany($inside) : [];
        $path   = [];

        foreach ($inside as $id) {
            if (isset($nodes[$id])) {
                $path[] = '<a href="' . esc_url($this->backTo($id)) . '">' . esc_html($nodes[$id]->name) . '</a>';
            }
        }

        $fields = array_values(array_filter($this->editor->fieldsOf($selected->id), static fn (Relation $r): bool => ! $r->isSetting()));
        $own    = count(array_filter($fields, static fn (Relation $r): bool => $r->fromNodeId === $selected->id));
        $parent = $path === [] ? '' : (string) end($path);

        return $this->recordHead(
            0,
            [],
            array_values(array_filter([
                $parent === '' ? null : [__('Parent group', 'taxmod'), $parent],
                [__('Subgroups', 'taxmod'), esc_html((string) count($this->editor->childrenOf($selected->id)))],
                /* translators: 1: number of fields, 2: how many of them the node declares itself. */
                [__('Fields', 'taxmod'), esc_html(sprintf(__('%1$d (%2$d own)', 'taxmod'), count($fields), $own))],
                [__('Version', 'taxmod'), esc_html((string) $selected->version)],
            ])),
            esc_html(sprintf(/* translators: %d: node id */ __('No. %d', 'taxmod'), $selected->id)) . ($path === [] ? '' : ' · ' . implode(' › ', $path))
        );
    }

    /**
     * D-1610: the node as a reader sees it — its fields, the nodes below it, and where it is used — read-only; shaping it stays
     * on «Properties». A link stays on the host's page while it points inside the branch, otherwise it is only a word.
     *
     * ⚠️ *Three reads for the whole view — the fields, the fields pointing here, and their owners in one `findMany` (`CD-7`).*
     */
    private function dataView(Node $selected, Node $scope): string
    {
        $inside = static fn (Node $node): bool => $node->id === $scope->id || in_array($scope->id, $node->ancestorIds(), true);
        $nameOf = function (Node $node) use ($inside): string {
            return $inside($node) ? '<a href="' . esc_url($this->backTo($node->id)) . '">' . esc_html($node->name) . '</a>' : esc_html($node->name);
        };
        $row    = static fn (string ...$cells): string => '<tr><th scope="row" class="check-column"></th><td>' . implode('</td><td>', $cells) . '</td><td></td></tr>';
        // Nacht-Review 12.12.: `Table::list` always draws the tick and the actions column — a row has a cell for both (the head counted five, a row four).
        $empty  = static fn (int $columns, string $word): string => '<tr class="no-items"><td class="colspanchange" colspan="' . ($columns + 2) . '">' . esc_html($word) . '</td></tr>';

        $fields  = $this->editor->fieldsOf($selected->id);
        $usedBy  = $this->editor->usedBy($selected->id);
        $nodes   = $this->editor->findMany(array_values(array_unique([...array_map(static fn (Relation $r): int => $r->toNodeId, $fields), ...array_map(static fn (Relation $r): int => $r->fromNodeId, $usedBy)])));
        $below   = $this->editor->childrenOf($selected->id);

        $fieldRows = '';
        foreach ($fields as $field) {
            $target     = $nodes[$field->toNodeId] ?? null;
            $fieldRows .= $row(esc_html($field->name), $target === null ? esc_html('#' . $field->toNodeId) : $nameOf($target), esc_html($field->multiplicity->value));
        }

        $useRows = '';
        foreach ($usedBy as $use) {
            $owner    = $nodes[$use->fromNodeId] ?? null;
            $useRows .= $row(esc_html($use->name), $owner === null ? esc_html('#' . $use->fromNodeId) : $nameOf($owner));
        }

        $belowRows = implode('', array_map(static fn (Node $child): string => $row($nameOf($child)), $below));

        return Screen::title(sprintf('%s (%s)', __('Fields', 'taxmod'), ListPage::count(count($fields))))
            . Bar::list('')
            . Table::list([[__('Name', 'taxmod'), ''], [__('Type', 'taxmod'), ''], [__('Multiplicity', 'taxmod'), '8em']], $fieldRows === '' ? $empty(3, __('No fields.', 'taxmod')) : $fieldRows)
            . Screen::title(sprintf('%s (%s)', __('Used by', 'taxmod'), ListPage::count(count($usedBy))))
            . Bar::list('')
            . Table::list([[__('Field', 'taxmod'), ''], [__('On node', 'taxmod'), '']], $useRows === '' ? $empty(2, __('Nothing uses it.', 'taxmod')) : $useRows)
            . Screen::title(sprintf('%s (%s)', __('Below it', 'taxmod'), ListPage::count(count($below))))
            . Bar::list('')
            . Table::list([[__('Name', 'taxmod'), '']], $belowRows === '' ? $empty(1, __('Nothing below it.', 'taxmod')) : $belowRows);
    }

    /**
     * Der Name des «+»: im eingegrenzten Baum legt es eine Untergruppe an, im ganzen Baum ein Kind (Prüftor zu Live-Check 15).
     *
     * @return array{label: string, title: string}
     */
    private function addChildWords(): array
    {
        return $this->scopeFromRequest() !== null
            ? ['label' => __('Add subgroup', 'taxmod'), 'title' => __('Add a subgroup under this group', 'taxmod')]
            : ['label' => __('Add child', 'taxmod'), 'title' => __('Add a child under this node', 'taxmod')];
    }

    /** The rename dialog's field (F38): not `name`, which the «+» dialog in the same row form sends too. */
    private const RENAME_FIELD = 'rename_to';

    /** The new name of a `rename`: the dialog's own field; `name` where an older tab or a caller sends only that. */
    private function renameTo(string $name): string
    {
        return isset($_POST[self::RENAME_FIELD]) ? sanitize_text_field(wp_unslash((string) $_POST[self::RENAME_FIELD])) : $name;
    }

    /** Umbenennen aus der Zeile (D-1574): der Name im Dialog, der Akt `rename` beim Bestätigen. */
    private function renameDialog(Node $node): Dialog
    {
        return new Dialog(
            'taxmod-rename-' . $node->id,
            /* translators: %s: the name of the node. */
            sprintf(__('Rename %s', 'taxmod'), $node->name),
            '<label class="taxmod-dialog-field"><span>' . esc_html__('Name', 'taxmod') . '</span>'
            // F38 (Abnahme 18.12.): the row's «+» and «Rename» dialogs sit in one form; under the same field name the prefilled
            // rename field came last and named every new child after its parent. Its own field name keeps the two apart.
            . ListPage::field(\Taxmod\Core\Description\InputKind::Line, self::RENAME_FIELD, $node->name, ['class' => 'taxmod-toolbar-name']) . '</label>',
            __('Rename', 'taxmod'),
            __('Cancel', 'taxmod')
        );
    }

    /**
     * Verschieben aus der Zeile (D-1574): der gemeinsame Wahlbaum, «OK» schickt `move` ab. Im eingegrenzten Baum öffnet er im Ast.
     *
     * ⚠️ *Gesperrt ist nur der Knoten selbst — seine Nachfahren je Zeile zu sammeln wäre ein Gang je Zeile (`CD-7`); unter sich
     * selbst verschieben lehnt der Editor ab, aus dem Ast heraus {@see refuseOutsideScope()}.*
     */
    private function movePick(Node $node): \Taxmod\Core\Description\PickOpener
    {
        $scope = $this->scopeFromRequest();

        return new \Taxmod\Core\Description\PickOpener('target', '', $node->parentId(), null, [$node->id], $scope === null ? array_slice($node->ancestorIds(), 0, 2) : [$scope->id],
            __('Move this node under another', 'taxmod'), \Taxmod\Core\Description\Icon::named('move', __('Move', 'taxmod')));
    }

    private function newChildDialog(Node $parent, string $id): Dialog
    {
        $imKatalog = $this->catalogue()?->baseTypeOf($parent) !== null;

        return new Dialog(
            $id,
            /* translators: %s: the name of the parent node. */
            sprintf(__('New node under %s', 'taxmod'), $parent->name),
            '<label class="taxmod-dialog-field"><span>' . esc_html__('Name', 'taxmod') . '</span>'
            . '<input type="text" name="name" placeholder="' . esc_attr__('New node', 'taxmod') . '" class="taxmod-toolbar-name"' . ($imKatalog ? ' data-taxmod-typed' : '') . '></label>'
            . '<label class="taxmod-dialog-field"><span>' . esc_html__('Class', 'taxmod') . '</span>' . $this->classChooser($parent) . '</label>'
            . ($imKatalog ? $this->similarInDialog($parent, $id) : ''),
            __('Add', 'taxmod'),
            __('Cancel', 'taxmod')
        );
    }

    /**
     * Der Wähler für die **eigene** Klasse in der Systemzeile ([D-733](../../../docs/NewConcept/90-decision-log.md)): nur, was
     * der Vater erlaubt; die Kinder prüft der Editor beim Speichern. Ein geschützter Knoten und die Wurzel zeigen nur.
     */
    private function ownClassSwitch(Node $selected): string
    {
        $parent = $selected->parentNodeId === null ? null : $this->editor->find($selected->parentNodeId);

        if ($parent === null || $this->framework->isProtected($selected)) {
            return '<code>' . esc_html(self::className($selected->klasse)) . '</code>';
        }

        $klassen = [];

        foreach (array_unique([...Contracts::childClassesUnder($parent->klasse), $selected->klasse]) as $klasse) {
            $klassen[$klasse] = self::className($klasse);
        }

        // ⚠️ *Das eine Auswahlfeld — ist nur eine Klasse erlaubt, steht sie ausgegraut da (D-380).*
        return \Taxmod\WordPress\Draw\SelectMarkup::of('klasse', $klassen, $selected->klasse, false, self::pageForm($selected), ['class' => 'taxmod-toolbar-class', 'title' => __('The class of this node — saved with the page', 'taxmod')]);
    }

    /**
     * Der Wähler für die Klasse eines neuen Kindes: nur, was die Vaterklasse erlaubt, die Vorwahl
     * vorgewählt (Anforderung 6.3).
     */
    private function classChooser(Node $parent): string
    {
        $vertrag = Contracts::of($parent->klasse);
        $klassen = [];

        foreach (Contracts::childClassesUnder($parent->klasse) as $klasse) {
            $klassen[$klasse] = self::className($klasse);
        }

        // *Das eine Auswahlfeld (D-380). Ein gesperrtes Feld schickt nichts — die eine erlaubte Klasse reist darum zusätzlich verborgen mit.*
        $wahl = \Taxmod\WordPress\Draw\SelectMarkup::of('klasse', $klassen, $vertrag->defaultChildClass, false, '', ['class' => 'taxmod-toolbar-class', 'title' => __('Class of the new child — not the class of this node', 'taxmod')]);

        return \Taxmod\WordPress\Draw\SelectMarkup::operable($klassen, false) || $klassen === []
            ? $wahl
            : $wahl . '<input type="hidden" name="klasse" value="' . esc_attr((string) array_key_first($klassen)) . '">';
    }

    /**
     * ⚠️ **Only what is used constantly stays in the row** ([U1](../../../docs/NewConcept/20-interaction.md)).
     * Renaming and moving moved to the right, where there is room for a field — the owner's own
     * call, and it is also what stops the row from carrying seven controls again.
     *
     * @param array{node: Node, depth: int, hasChildren: bool, collapsed: bool, isFirst: bool, isLast: bool} $row
     */
    private function rowActions(array $row, string $mode, bool $hidden = false, bool $showHidden = false): array
    {
        $stelle = Address::ofNode($row['node']->id);

        if ($mode === 'trash') {
            return [(new Control('do', 'restore', __('Restore', 'taxmod'), __('Put it back where it came from', 'taxmod')))->at($stelle)];
        }

        // ⚠️ **The eye, and it is the first thing in the row.** The owner: *before the plus, so nobody
        // hits delete by accident* — a button pressed twenty times in a row while tidying belongs as far
        // from the bin as the row is wide.
        //
        // ⚠️ **Only while *show hidden nodes* is on, and that is a different rule from
        // [D-370](../../../docs/NewConcept/90-decision-log.md)'s «greyed, never absent».** That rule is
        // about an act that is impossible *for this node* — the last child has no «down» — and greying
        // keeps the row's shape steady. **This is a mode, not a node**: with the toggle off, hiding a row
        // makes it vanish on the spot, so the eye would be a button whose result you cannot see. *Every
        // row loses it together, so the shape stays consistent either way.*
        //
        // ⚠️ *And it needed no renderer, which is the owner's own remark: **it is of course a renderer** —
        // and it already was. A row draws the `Control`s it is handed ([D-367](../../../docs/NewConcept/90-decision-log.md)),
        // so an act arrives as data and `R1` holds without a line being written for it.*
        $eye = [];

        if ($showHidden) {
            $eye[] = new Control(
                'do',
                'toggle_hide',
                $hidden ? __('Show', 'taxmod') : __('Hide', 'taxmod'),
                // ⚠️ The glyph says what the **click** does, not what the state is. A hidden row offers
                // an open eye — *make this visible* — and a visible row a crossed one. *Labelling the
                // state instead would make every eye in the tree a question about which it means.*
                $hidden
                    ? __('Show this node again — it is hidden from the tree and from every chooser', 'taxmod')
                    : __('Hide this node from the tree and from every chooser', 'taxmod'),
                // A protected node stays visible: the framework's own nodes are how a person finds
                // anything at all ([D-194](../../../docs/NewConcept/90-decision-log.md)).
                ! $this->framework->isProtected($row['node']),
                icon: $hidden ? 'visibility' : 'hidden',
                address: $stelle
            );
        }

        // ⚠️ **Always the same four, in the same order** ([D-370](../../../docs/NewConcept/90-decision-log.md)).
        // What cannot be done now is **greyed**, not left out — the owner's reversal of
        // [U8](../../../docs/NewConcept/20-interaction.md), so that a position can be learnt instead
        // of shifting whenever a row happens to be first or last.
        //
        // ⚠️ **The bin parks the node only; the whole branch stays on the right.** That split is the
        // legacy's and it is documented: *Trash = node only (children move up); networking icon =
        // whole branch* ([harvest 02](../../../docs/NewConcept/_harvest/02-settings-page.md)). U1
        // keeps the row to what is used constantly, and the variant that takes a subtree with it
        // deserves the explanation it has over there.
        // D-1610: an act the host does not allow is left out, like the eye — a mode of the page, not of the node (D-370 greys only that).
        return array_values(array_filter([
            ...$eye,
            // ⚠️ Icons rather than characters for the same reason as the bin (D-380): `+`, `↑` and `↓`
            // are text glyphs whose weight follows the body font, so they read as hairlines beside a
            // 17px icon. A Dashicon takes `font-size` and `color` and comes out solid.
            // ⚠️ **Ein «+», und es fragt erst** ([D-730](../../../docs/NewConcept/90-decision-log.md)) — *sein Wort: «im baum erstellt
            // automatisch kategorie knoten … nur ein + bei beiden … es kommt ein dialog hoch, lässt den benutzer den type des
            // knoten wählen und mit ok anlegen / abbruch auch möglich».* Derselbe Dialog wie im Kopf der Seite.
            // D-1574, Prüftor zu Live-Check 15: derselbe Knopf in beiden Bäumen (D-1511 Regel 3), nur sein Name folgt dem Zusammenhang.
            new Control('do', 'add_child', $this->addChildWords()['label'], $this->addChildWords()['title'], icon: 'plus-alt2', opens: $this->newChildDialog($row['node'], 'taxmod-add-' . $row['node']->id), address: $stelle),
            new Control('do', 'rename', __('Rename', 'taxmod'), __('Rename this node', 'taxmod'), ! $this->framework->isProtected($row['node']), icon: 'edit', opens: $this->renameDialog($row['node']), address: $stelle),
            new Control('do', 'move', __('Move', 'taxmod'), __('Move this node under another', 'taxmod'), ! $this->framework->isProtected($row['node']), icon: 'move', address: $stelle,
                picks: $this->movePick($row['node'])),
            // ⚠️ **Duplicate, asked for three times** — the owner, in the end plainly: *duplicating
            // `my_int` does not work, no button in the tree nor in the head.* The title says what does
            // **not** come along, because a copy that silently dropped forty children would be a
            // surprise and a copy that silently brought them would be a different one.
            new Control(
                'do',
                'duplicate',
                __('Duplicate', 'taxmod'),
                __('Copy this node beside itself, with its own settings and fields — not its children and not its records', 'taxmod'),
                // A protected node cannot be copied: a second Trash would give the framework two
                // places to look and one of them would be wrong (D-194).
                ! $this->framework->isProtected($row['node']),
                icon: 'admin-page',
                address: $stelle
            ),
            new Control('do', 'up', __('Up', 'taxmod'), __('Move up among its siblings', 'taxmod'), ! $row['isFirst'], icon: 'arrow-up-alt2', address: $stelle),
            new Control('do', 'down', __('Down', 'taxmod'), __('Move down among its siblings', 'taxmod'), ! $row['isLast'], icon: 'arrow-down-alt2', address: $stelle),
            new Control(
                'do',
                'trash_node',
                // ⚠️ The **label** stays a word even though an icon is drawn — it is the accessible
                // name, and `🗑` was replaced because an emoji outline cannot be thickened (D-380).
                $this->emptyInScope($row['node']->id, $row['hasChildren']) ? __('Park', 'taxmod') : __('Only an empty group can be parked: move its materials and subgroups away first', 'taxmod'),
                __('Park this node; its children move up to its parent', 'taxmod'),
                // A protected node cannot be parked (D-194) — the core refuses it anyway.
                ! $this->framework->isProtected($row['node']) && $this->emptyInScope($row['node']->id, $row['hasChildren']),
                // ⚠️ It takes something away, and the renderer paints that. *Parking is not
                // destroying — the trash is a place (D-123) — but it is the one act in this row
                // that removes a node from where it was.*
                destroys: true,
                icon: 'trash',
                address: $stelle
            ),
        ], fn (Control $control): bool => $this->allowsAct($control->value)));
    }

    /**
     * Where a row's controls submit to, and what rides with them.
     *
     * ⚠️ **The two values a renderer cannot invent, and only those** — the URL and the nonce
     * (`CD-1`, `CD-5`). Everything else about the form is built by the renderer.
     */
    private function submissionFor(int $id): Submission
    {
        // ⚠️ **The circumstances travel in the form, and this is where my first fix was wrong.**
        // {@see backTo()} reads them out of the request — but an act is a **POST to
        // `admin-post.php`**, and a POST has no query string at all. So carrying them on the redirect
        // was carrying nothing: there was nothing left to read by then.
        //
        // ⚠️ *The owner reported it twice, and the second time was after I had «fixed» it: **the show
        // hidden setting still disappears when choosing a function at the node.** He was right both
        // times — the first report was the missing redirect, the second the missing hidden fields, and
        // only the second closes it.*
        return new Submission(
            admin_url('admin-post.php'),
            array_filter([
                'action'        => self::ACTION,
                'id'            => (string) $id,
                '_taxmod_nonce' => wp_create_nonce(self::ACTION . '_' . $id),
                ...$this->circumstances(),
            ])
        );
    }

    /**
     * @param list<array{0: string, 1: string, 2: string}> $buttons value, label, title
     */
    /**
     * A little form of acts.
     *
     * ⚠️ **Composed through {@see ControlMarkup} like every other button on the screen**, so an
     * icon-only act is marked as one and no surface has to guess from its contents. *Four renderers
     * already went through that door; this was the last place still writing `<button>` by hand, and it
     * is why the toolbar's icons came back with boxes round them.*
     *
     * @param list<array{0: string, 1: string, 2: string, 3?: string, 4?: bool, 5?: bool, 6?: bool}> $buttons value, label, title, icon, destroys, icon with label, available
     *        value · label · title · optional Dashicon key · optional *destroys*
     */
    /**
     * Empty the trash and say what went — the boundary half of {@see ModelEditor::clearTrash()}.
     *
     * ⚠️ **The counts are reported and not swallowed**, because this is the one act on the screen that
     * cannot be undone. *A silent «done» after an irreversible act leaves a person guessing whether it
     * ran, and the guess is answered by looking at the tree — which is exactly when it is too late.*
     *
     * ⚠️ *And it names what stayed, not only what went: the ids and the changelog. Otherwise the
     * honest design ([D-340](../../../docs/NewConcept/90-decision-log.md), [D-065](../../../docs/NewConcept/90-decision-log.md))
     * looks like a purge that missed something.*
     */
    private function clearedTrash(): string
    {
        $gone = $this->editor->clearTrash();

        if ($gone['nodes'] === 0) {
            return __('The trash was already empty.', 'taxmod');
        }

        return sprintf(
            /* translators: 1: nodes, 2: relations, 3: settings, 4: labels. */
            __('Trash cleared: %1$d nodes, %2$d relations, %3$d settings and %4$d labels are gone. Their ids and their changelog entries stay.', 'taxmod'),
            $gone['nodes'],
            $gone['relations'],
            $gone['settings'],
            $gone['labels']
        );
    }

    private function form(int $id, array $buttons, string $extra = '', string $formId = ''): string
    {
        // ⚠️ *Eine Kennung nur, wo eine Bedienung **ausserhalb** des Formulars steht und über
        // `form="…"` hereinzeigt — sonst bliebe sie stumm. Vorschau und Feldzeile machen das.*
        $html = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-acts"'
            . ($formId === '' ? '' : ' id="' . esc_attr($formId) . '"') . '>'
            . $this->hidden($id) . $extra;

        foreach ($buttons as $button) {
            $html .= ControlMarkup::button(new Control(
                'do',
                $button[0],
                $button[1] === '' ? $button[2] : $button[1],
                $button[2],
                $button[6] ?? true,
                $button[4] ?? false,
                $button[3] ?? '',
                iconWithLabel: $button[5] ?? false,
                address: $id > 0 ? Address::ofNode($id) : null
            ));
        }

        return $html . '</form>';
    }

    /**
     * @param array{node: Node, depth: int, hasChildren: bool, collapsed: bool, isFirst: bool, isLast: bool} $row
     * @param list<int>                                                                                     $collapsed
     */
    /**
     * Where folding one row leads.
     *
     * ⚠️ **Only the address is the boundary's; the triangle is the walker's** (D-367, D-368). The
     * set lives in the URL and not in a stored preference — whether it should be remembered is
     * [OQ-082](../../../docs/NewConcept/91-open-questions.md) and a scaffolding screen does not
     * answer it.
     *
     * @param list<int> $collapsed
     */
    private function toggleUrl(int $id, bool $isCollapsed, array $collapsed): string
    {
        $next = $isCollapsed
            ? array_values(array_diff($collapsed, [$id]))
            : array_values(array_unique([...$collapsed, $id]));

        return add_query_arg(
            array_filter([
                'page' => $this->pageSlug(),
                // ⚠️ **The marker, and it is why unfolding the last branch is not the same as arriving.**
                // *`implode(',', [])` is the empty string, which `array_filter` drops and
                // {@see collapsedFromRequest()} would then read as «no parameter» — the fresh page,
                // which is now folded. So the empty set says so in a word ({@see self::ALL_EXPANDED}).*
                'taxmod_collapsed' => self::foldState($next),
                'taxmod_node'      => isset($_GET['taxmod_node']) ? absint($_GET['taxmod_node']) : null,
                // ⚠️ *Der Merker reist mit, sonst wäre der nächste Aufruf wieder «neu gewählt» und
                // machte den eben zugeklappten Ast auf ({@see $openedPathForLinks}).*
                self::OPENED_FOR   => $this->openedPathForLinks,
            ]),
            admin_url('admin.php')
        );
    }

    // ------------------------------------------------------------- the details

    /**
     * @param list<array{node: Node, depth: int, hasChildren: bool, collapsed: bool, isFirst: bool, isLast: bool}> $rows
     */
    private function detail(?Node $selected, array $rows, Node $root): string
    {
        if ($selected === null) {
            // ⚠️ *«Nothing selected» ist die **Meldung** und bleibt stehen; wie man daran etwas
            // ändert, ist die **Erklärung** und steht seit
            // [D-661](../../../docs/NewConcept/90-decision-log.md) hinter dem Fragezeichen.*
            return Screen::title('', 'taxmod-heading-with-hint', '', HintMarkup::behind(
                esc_html__('Nothing selected', 'taxmod'),
                __('Click a name in the tree and it appears here.', 'taxmod')
            ));
        }

        if (($scope = $this->scopeFromRequest()) !== null) {
            return $this->scopedDetail($selected, $rows, $root, $scope);
        }

        // ⚠️ **The frame is the renderer's; this only says what goes in which slot** (R20a, and
        // [PageSlot](../../../src/Core/Renderer/PageSlot.php) holds the order). The screen decides
        // **what**, never **where** — that is the whole point of the order being decided.
        $sections = [
            // ⚠️ **No heading, because this band becomes a toolbar.** The owner: *«what can be
            // done» can go too — we put a toolbar there with save, delete, move in it.* A heading over
            // a row of buttons names what the buttons already say; a toolbar names itself by being
            // one. *Only the heading goes today — the toolbar itself is on the roadmap beside
            // page-level saving, because what «save» means at page scope is not decided yet.*
            // ⚠️ **One row, and the acts carry icons** — the owner: *the toolbar is not quite perfect
            // yet, it should be one line, icons for move and trash … the select would have to be the
            // tree chooser.* It was three lines because it was three separate `<form>`s stacked; they
            // are still three forms (three different acts, three different fields) but laid out as one
            // strip, which is what a toolbar is.
            //
            // ⚠️ **`outdent` for *trash node only*, and that is not decoration.** The act promotes the
            // children one level up — *outdent* means exactly that, so the glyph says what happens
            // rather than merely looking destructive. The **branch** act gets the bin, because the
            // whole subtree goes.
            // ⚠️ **One head over three rows now, drawn by {@see HeadRenderer}** — the owner's own
            // sketch, and his question that settled where it belongs: *the head as we discussed it is
            // still not there, that is a renderer, right?* `R1`, so yes.
            //
            // ⚠️ *`PageSlot::Fixed` and `PageSlot::Name` hold nothing of their own any more: their
            // meanings became the head's second and third rows — `Fixed` is «what cannot be changed»,
            // which is exactly the constants row. **So this is a layout change and not a new concept**,
            // and the path stops being a chip behind the name because it now has a row that is
            // honestly about derived facts.*
            PageSlot::Acts->value => new Section(
                '',
                $this->block(__('Head', 'taxmod'), fn (): string => $this->head($selected, $root))
            ),

            // ⚠️ **Labels sit in `display` and R20a names no slot for them** — an assumption, and
            // it is written down in `PageSlot` rather than hidden here.
            PageSlot::Display->value => new Section(
                '',
                // ⚠️ **The icon leads the band, and it is not a setting row** (D-382). The owner:
                // *the icon looks out of place in the settings, it is only a property or mark of the
                // node.* He is right, and the code had already said so — its control had to be lifted
                // out of the panel because a form cannot sit inside a form, which I had dismissed as
                // an HTML limitation. `PageSlot::Display`'s own docblock places labels here because *a
                // label is what a thing is called*; an icon is how it is **marked**, the same band.
                // ⚠️ **Hier stand für eine Stunde ein eigener Renderer-Wähler, und er war falsch.**
                // *Der Eigentümer hat es gestellt: «ich verstehe nicht, warum es nicht im Setting
                // `Display Option` angezeigt wird, das ist genau dafür da, und das ist glaube ich das,
                // was du am Konzept vorbei machst.» **Er hatte recht, und das Konzept sagt es wörtlich:**
                // «der Eingabemechanismus existiert bereits: die Einstellungsseite»
                // ([02-field-and-setting.md](../../../docs/NewConcept/02-field-and-setting.md)).*
                //
                // ⚠️ *Ein zweites Steuerelement für dieselbe Angabe ist genau das, was `R1` verbietet —
                // und es hätte zwei Wege zum selben Wert gegeben, die auseinanderlaufen können. **Der
                // Renderer wird jetzt in der Wertspalte des Einstellungsblocks gesetzt**, wie jede
                // andere Angabe des Modells.*
                $this->block(__('Labels', 'taxmod'), fn (): string => $this->labelsPanel($selected))
            ),

            // ⚠️ **No band heading, because the panel carries its own** — with the `?` on it. Two
            // identical headings, one above the other, was the duplication the owner's *leave out a
            // few headings* was pointing at even where he had not counted them.
            PageSlot::Attributes->value => new Section(
                '',
                // ⚠️ **Der Einstellungsbereich des Knotens aus dem Vertrag** (Schritt 4 des Bauplans):
                // *seine Attribute, der gewählte Renderer, dessen Attribute — über den Feldern.
                // Leer, solange kein Auflöser verdrahtet ist.*
                $this->block(__('Settings', 'taxmod'), fn (): string => Markup::of($this->rendering->settingsPanelForNode(
                    $selected,
                    self::SETTING_FIELD,
                    self::pageForm($selected),
                    $this->settingsPanelWords(),
                    $this->localeFromRequest()
                )))
                . $this->block(__('Fields', 'taxmod'), fn (): string => $this->attributes($selected, $rows))
            ),

            // ⚠️ **The slot has been empty since Package 4 and it was not idle, it was blocked —
            // on the wrong thing.** I had it waiting for the test-data column; [D-160](../../../docs/NewConcept/90-decision-log.md)
            // says *defaults remain the fallback*, so it was buildable all along. *The owner asked
            // for it because it is the only surface on which `hide` and `read_only` show an effect.*
            PageSlot::Preview->value => new Section(
                '',
                $this->block(__('Preview', 'taxmod'), fn (): string => $this->previewPanel($selected))
            ),

            // ⚠️ **Der Abschnitt hält **eine** Richtung, und das ist [D-199](../../../docs/NewConcept/90-decision-log.md)s
            // Entscheidung samt der Bedingung, unter der sie gilt.** *Die ausgehende Richtung steht
            // schon dreimal auf dieser Seite — Attribute, Elternteil im Kopf, Kinder im Baum. Der
            // Platz war seit Paket 4 leer, weil die eingehende Richtung nirgends abgefragt wurde.*
        ];

        // ⚠️ **Records are outside the frame, deliberately.** R20a's order is about the **model** —
        // what a node *is* — and says nothing about a panel of entered data. Putting them in a slot
        // would be inventing one.
        // ⚠️ *The same box as a band, though it is not one* — it sits outside the frame by the note
            // above, and looking like the odd one out would suggest that was an accident (D-392).
        // ⚠️ **No heading with the node name.** The owner: *the heading with the node name goes.* *The
        // head's first row already holds that name as an editable field — printing it again above in
        // larger type was the duplication, and he saw it the moment the head existed.*
        return \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsPage($selected, $sections))
            // ⚠️ *Ein eigener Name für den Satzblock, damit er waagerecht scrollt statt die Seite zu dehnen — sein Befund: «scrollbar for records
            // disappeared webside is again stretched to wide» (D-777, verloren mit D-785).*
            . '<div class="taxmod-page-block taxmod-records-block">' . $this->block(__('Records', 'taxmod'), fn (): string => $this->recordsPanel($selected)) . '</div>'
            // ⚠️ **«Used by» ganz unten und zugeklappt** (D-781) — sein Wort: «den Used by Bereich ganz nach unten und
            // macht den ausklappbar, standardmäßig eingeklappt».
            . '<div class="taxmod-page-block"><details class="taxmod-used-by-block">' . $this->usedByPanel($selected) . '</details></div>'
            . (($log = $this->changelogPanel($selected)) === '' ? '' : '<div class="taxmod-page-block taxmod-changelog-block">' . $log . '</div>');
    }

    /**
     * How this node reads when it is filled in — and the only place the flags show their effect.
     *
     * The owner, 2026-08-26: *we need the preview to fix the flag and renderer concept errors.* That
     * is the argument for building it now rather than after the test-data column: **`hide` and
     * `read_only` were stored, resolved and invisible.** A settings panel draws the *switch*; nothing
     * drew what the switch *does*, so a concept fault in either could not be seen at all.
     *
     * ```mermaid
     * flowchart TB
     *   V["values: a record · else the defaults"] --> D["as a reader sees it — Purpose::Display"]
     *   V --> E["as an editor sees it — Purpose::Edit"]
     *   H["hide = true"] --> N["named below, drawn in neither"]
     * ```
     *
     * ⚠️ **Two renderings of one descent, not two features.** [D-160](../../../docs/NewConcept/90-decision-log.md)
     * says the preview *is the same single mode, fed with realistic values* — so this pulls the same
     * renderers through `Purpose::Display` and `Purpose::Edit` and lets the difference be the point.
     * *`read_only` is exactly the setting whose whole meaning is that those two differ.*
     *
     * ⚠️ **Defaults are the decided fallback, not a shortcut** — [D-160](../../../docs/NewConcept/90-decision-log.md)
     * in as many words: *defaults remain the fallback where no pack covers the model.* Which is why
     * this row was buildable today and I had listed it as blocked: the test-data column
     * ([C28](../../../docs/NewConcept/10-domain-core.md), list row 17) improves the middle rung of
     * *real data → marked rows → sample value*, and the first and third already exist.
     *
     * ⚠️ **A hidden row is named rather than silently absent.** *A preview that quietly drops a field
     * is indistinguishable from a preview that forgot it* — and the owner is using this screen to
     * judge whether `hide` is right, so what it removed has to be legible.
     */
    /**
     * A node that **is** a field, drawn both ways — or `''` where it is not one.
     *
     * ⚠️ **The two columns are the whole point** ([D-101](../../../docs/NewConcept/90-decision-log.md),
     * [D-160](../../../docs/NewConcept/90-decision-log.md)): `read_only` is the setting whose entire
     * meaning is that display and edit differ, and at a **type** there is no second row to compare
     * against — so the comparison has to be the two purposes.
     *
     * ⚠️ *Empty string rather than `null`, because every other panel on this screen returns markup and
     * a second convention would be one more thing to remember.*
     */
    private function typePreview(Node $selected): string
    {
        // ⚠️ **Data types only, and measuring found the reason.** `Rendering::typeOf()` answers
        // `node_ref` for anything under `Constants` ([D-232](../../../docs/NewConcept/90-decision-log.md)),
        // so a constant would preview as a **chooser with no candidates handed in** — which draws the
        // red *nothing draws this* marker. *Measured on `Prefixes`: `<input class="taxmod-no-renderer">`.
        // A preview that invents a fault where there is none is worse than no preview.*
        //
        // ⚠️ *And it is the scope the owner asked about: «why no preview on the simple **data
        // types**». A constant previewed as a reference needs its candidates walked and handed in,
        // which is a different job.*
        // ⚠️ **Konstanten sind seit dem 2026-09-06 dabei** — *sein Wort zu `Gramm`: «Preview geht
        // nicht — du hast Knoten, du hast Renderer, Daten gibts hier keine, sollte aber ausreichend
        // sein.» **Der Grund, der sie ausschloss, ist mit demselben Tag weggefallen:** *hier stand,
        // eine Konstante würde «als Wähler ohne übergebene Kandidaten» gezeichnet und bekäme den roten
        // «nichts zeichnet das»-Hinweis. Seit die Basiseinheiten `reference` tragen und ein Verweis
        // sich selbst auflöst, zeichnet sie ihre Beschriftung — «g», wenn die Rolle `symbol` gilt.*
        $ast = $this->framework->branchOf($selected);

        if ($ast !== Branch::DataTypes && $ast !== Branch::Constants) {
            return '';
        }

        // ⚠️ **Mit dem Beispielsatz, wo einer steht** — *sein Befund am 2026-09-12 an `Prefixes`: «wir haben ein example
        // wird aber nicht angezeigt in preview».* Dieselbe Stufenfolge wie bei der Feldvorschau ({@see self::previewSource()}).
        $gesehen = $this->previewSource($selected);
        $wert    = $gesehen['held'][0] ?? null;

        $display = $this->rendering->valueOfType($selected, Purpose::Display, $wert, $this->localeFromRequest());

        if ($display === null) {
            return '';
        }

        // ⚠️ **Das Eingabefeld der Vorschau ist jetzt eine Eingabe** — *sein Vorschlag: «was mir da
        // einfällt wir könnten bei der preview eingabe einen button hinzufügen add as example».*
        //
        // ⚠️ **Und es ist die fehlende Maske aus [D-673](../../../docs/NewConcept/90-decision-log.md).**
        // *Sein Fehlerbericht am selben Tag: «Ich kann zu date time kein example anlegen». Gemessen
        // war der **Satz** entstanden und leer geblieben — der Satzblock zeichnet ein Feld je
        // erklärter Kante, und `datetime` hat keine. **Hier steht das Feld, das den Typ selbst
        // zeichnen kann**, und es steht schon da; es warf seine Eingabe nur weg.*
        $edit = $this->rendering->valueOfType(
            $selected,
            Purpose::Edit,
            $wert,
            $this->localeFromRequest(),
            fieldName: self::OWN_VALUE_FIELD,
            formId: 'taxmod-example-' . $selected->id
        );

        $html = $this->heading(
            __('Preview', 'taxmod'),
            __('What a field of this type looks like with the settings above. If the two sides differ, that is «read only» doing its job. The value shown is the example record where one is marked, otherwise this type\'s default.', 'taxmod')
        );

        $html .= '<p class="description taxmod-preview-source">' . esc_html($gesehen['says']) . '</p>';

        // ⚠️ **Der Knopf nur, wo die Bearbeiten-Seite ein Feld zeichnet** — *sein Befund an `Gramm`: «add as example scheint
        // entweder nicht zu funktionieren oder der satz wird danach nicht angezeigt». Eine Konstante wird nicht getippt,
        // sie zeigt ihre Beschriftung; der Knopf schickte ein Feld, das es nicht gab, und «nichts im Feld» war die Antwort.*
        $mitFeld = str_contains(\Taxmod\WordPress\Draw\Markup::of($edit ?? null), 'name="' . self::OWN_VALUE_FIELD . '"');

        // ⚠️ **The same two sides as the attribute preview, and the same words** — the owner: *the
        // render field and the output sit next to each other without separation; maybe put a heading
        // over them.* **He was looking at a table I had put inside `.taxmod-preview`**, a class that
        // exists to lay out two labelled columns. *So the fix is not a new heading but the shape that
        // was already there: two `taxmod-preview-side` blocks, each with its own `<h4>`.*
        //
        // ⚠️ *His own words are the headings — «As a reader sees it» / «As an editor sees it» — because
        // two previews on one screen saying the same thing differently is worse than either wording.*
        $html .= '<div class="taxmod-preview">';

        foreach ([
            [__('As a reader sees it', 'taxmod'), $display, false],
            [__('As an editor sees it', 'taxmod'), $edit, true],
        ] as [$title, $side, $mitKnopf]) {
            $mitKnopf = $mitKnopf && $mitFeld;

            // ⚠️ **Der Knopf steht in der Bearbeiten-Seite, unter dem Feld, das er festhält** (TASK-071).
            // *Sein Befund: «der button save as example ist auch nicht im edit preview sichtbar». Er
            // stand unter **beiden** Seiten, weil ein `<form>` in einem `<p>` die Spalten umlegte —
            // hier steht er als eigenes Kind der Seite, **nach** dem Absatz, und legt nichts um. Das
            // Feld nennt sein Formular über `form="…"`, wie bisher.*
            $html .= '<div class="taxmod-preview-side">'
                . '<h4>' . esc_html($title) . '</h4>'
                . '<p><strong>' . esc_html($selected->name) . '</strong> '
                . (\Taxmod\WordPress\Draw\Markup::of($side ?? null))
                . '</p>'
                . (! $mitKnopf ? '' : $this->form(
                    $selected->id,
                    [[
                        'add_example',
                        esc_html__('Add as example', 'taxmod'),
                        __('Keep what stands in the field as an example record of this type', 'taxmod'),
                    ]],
                    '',
                    'taxmod-example-' . $selected->id
                ))
                . '</div>';
        }

        return $html . '</div>';
    }

    private function previewPanel(Node $selected): string
    {
        $branch = $this->framework->branchOf($selected);

        // ⚠️ **A simple type previews *itself*** ([D-430](../../../docs/NewConcept/90-decision-log.md)).
        // The owner: *why no preview on the simple data types?* **Because the check below answers «does
        // this node hold records» when the useful question is «can it be drawn as a field»** — and for
        // a data type the first is no and the second is what it *is*. *`range_min`, `range_step`,
        // `renderer` and `read_only` are configured here, so this was the one screen that could show
        // what they do and the one screen that said there was nothing to show.*
        $asValue = $this->typePreview($selected);

        if ($asValue !== '') {
            return $asValue;
        }

        // ⚠️ **Gefragt ist «lässt sich das zeichnen», nicht «hält es Benutzerdaten» — und seit
        // [D-677](../../../docs/NewConcept/90-decision-log.md) sind das zwei Fragen.**
        //
        // ⚠️ *Hier stand `holdsData()` allein, und das war bis heute dieselbe Antwort. **Dann hat er
        // `Einheitenwert` nach `Combined` gehängt**, wo `holdsData()` `false` sagt — und die Vorschau
        // eines Typs, der aus drei Feldern besteht, verschwand mit dem Satz «nichts zu zeigen».
        // Gemessen: 0 Bytes, und `preview-check` fiel an zehn Stellen. **Ein zusammengesetzter
        // Datentyp ist genau das, was eine Vorschau zeigen soll.***
        //
        // ⚠️ *Es ist derselbe Denkfehler, den der Absatz darüber schon einmal benennt: «the check
        // below answers «does this node hold records» when the useful question is «can it be drawn
        // as a field»». Er stand nur noch an einer zweiten Stelle.*
        $hatFelder = $this->editor->fieldsOf($selected->id) !== [];

        if (($branch === null || ! $branch->holdsData()) && ! $hatFelder) {
            return $this->heading(
                __('Preview', 'taxmod'),
                __('Only a node that can be drawn has something to preview: one with fields of its own, or a simple type. A model is drawn by a renderer that does not exist yet.', 'taxmod')
            ) . '<p><em>' . esc_html__('Nothing to preview here.', 'taxmod') . '</em></p>';
        }

        $relations = $this->editor->fieldsOf($selected->id);

        $html = $this->heading(
            __('Preview', 'taxmod'),
            __('How this node reads when it is filled in. The left column is what a reader sees, the right what an editor sees — a field that differs between them is read-only, and that is the point of looking.', 'taxmod')
        );

        if ($relations === []) {
            return $html . '<p><em>' . esc_html__('No fields yet, so there is nothing to fill in.', 'taxmod') . '</em></p>';
        }

        // ⚠️ **Über die eine Naht des Kerns und nicht direkt an die Settings-Tabelle** ({@see Rendering::settingsForUseSites()}).
        // *Hier stand `$this->settings->resolveForUseSites($relations)` — die alte Tabelle allein, und die
        // hat heute fünf Zeilen. **`read_only` lag im Datensatz und die Vorschau sah es nie**: der achte
        // Fall von «Daten umgezogen, Leser stehengeblieben» an derselben Naht.*
        //
        // ⚠️ *Der Eigentümer hat den Grund benannt: «hätte man diesen Settings-Mechanismus komplett
        // gekapselt und dann rausgenommen, hätte man sehen können, überall da, wo er knallt». **Solange
        // es zwei Wege gab, konnte ein Aufrufer den falschen nehmen — und der falsche antwortete
        // plausibel statt zu knallen.***
        $resolved = $this->rendering->settingsForUseSites($relations);
        $seen     = $this->previewSource($selected);

        $values     = $this->rendering->previewValuesFor($relations, $resolved, $seen['held']);
        // ⚠️ *Die Werte eines zusammengesetzten Feldes stehen in seinem eigenen Teil (D-577) — die Vorschau braucht sie (D-743).*
        $teile      = ($seen['record'] ?? 0) === 0 ? [] : $this->rendering->partsOfRecord($seen['record'], $relations);
        $visibility = $this->rendering->previewVisibilityFor($relations, $resolved);
        $locale     = $this->localeFromRequest();

        $html .= '<p class="description taxmod-preview-source">' . esc_html($seen['says']) . '</p>';
        $html .= $this->referrersLine((int) ($seen['record'] ?? 0));

        $html .= '<div class="taxmod-preview">';

        // ⚠️ **Zwei Seiten, und sie heissen jetzt, was sie sind** — *auf sein Wort: «was machen wir mit
        // der Preview, soll ja eigentlich nur **Anzeige** und **Admin** zeigen, also wird aktuell nix
        // gerendert».*
        //
        // ⚠️ *Vorher hiessen sie «as a reader sees it» und «as an editor sees it» und **beide liefen auf
        // `Level::Admin`** — zwei Frontend-Ansichten an einer Stelle, die keine ist. Jetzt zeigt die
        // eine das Frontend und die andere das Modell.*
        //
        // ⚠️ **Drei Seiten, und die dritte ist seine Entscheidung** ([D-547](../../../docs/NewConcept/90-decision-log.md)):
        // *«es gibt eine dritte Form neben Admin und Show, machen wir jetzt Settings.»*
        //
        // ⚠️ **Mein Fehler davor, und er hat ihn an der Seite gesehen:** *ich hatte die Einstellungen in
        // die **Admin**-Seite gelegt — und auf `Adresse` standen sie danach **zwischen** den Feldern:
        // Street, Display Option, No., validator, Post Code, City, Country, read_only. Er: «man sieht den
        // Render in Settings, aber auch in der Preview vom Modell, und das darf nicht sein.» **Zwei
        // Dinge in einer Liste, die nichts miteinander zu tun haben.***
        //
        // ⚠️ *Also trennt jetzt die Ansicht, was vorher eine Liste war: **Anzeige** und **Admin** zeigen
        // die Felder — die eine fürs Frontend, die andere fürs Modell —, und **Settings** zeigt die
        // Einstellungen. Jede Seite bekommt genau die Kanten, die zu ihr gehören.*
        // ⚠️ *Die dritte Seite «Settings» zeichnete die Einstellungskanten; seit Schritt 7 des Bauplans gibt es keine mehr —
        // nur die geparkte Kante `position` an der Wurzel, und die gehört nicht in die Vorschau (sein Befund, 2026-09-11).*
        // ⚠️ **`Settings` bekommt eine eigene Zeile über die ganze Breite** — *auf sein Wort: «ich würde
        // noch Settings-Preview in eine neue Zeile packen und alles in einer Linie, also wie eine
        // Tabellenzeile anzeigen — ergibt auch Sinn, weil es hier Table View ist. Wahrscheinlich ist das
        // schon so.»*
        //
        // ⚠️ **Halb war es schon so, und die andere Hälfte war der eigentliche Punkt.** *Gemessen: die
        // Hülle ist ein Raster `repeat(auto-fit, minmax(20em, 1fr))`, die drei Seiten stehen also längst
        // in einer Linie. Aber **Anzeige und Admin sind gestapelte Formularzeilen, `Settings` ist eine
        // echte Tabelle** ([D-546](../../../docs/NewConcept/90-decision-log.md)) — und eine Tabelle in
        // einem Drittel der Breite bricht um. Seine «Tabellenzeile» braucht die Zeile.*
        //
        // ⚠️ *Die Breite wird nicht hier gerechnet, sondern über eine Klasse gesagt: `grid-column: 1/-1`
        // steht im Stylesheet, wo der Rest des Rasters auch steht. **Ein Layout an zwei Orten ist ein
        // Layout, das auseinanderläuft.***
        // ⚠️ **Die Admin-Seite bearbeitet den gezeigten Satz** ([D-785](../../../docs/NewConcept/90-decision-log.md)) — *sein Wort:
        // «wir zeigen unten die Records nur noch an und benutzen die Eingabe … um's zu editieren oder neue Sätze einzufügen».*
        // *Hier stand «a preview must not be submittable: two forms with the same field names on one page is how a person saves
        // the thing they were only looking at». Das gilt weiter — nur ist die Tabelle jetzt die Seite, die nichts abschickt, und
        // die Vorschau die eine, die es tut. Ohne Satz (nur Vorgaben) bleibt sie ohne Namen.*
        $satz     = (int) ($seen['record'] ?? 0);
        $formular = $satz === 0 ? '' : 'taxmod-preview-record-' . $satz;
        $claimed  = $this->claimedFields($satz, $selected->id);
        $changeable = array_values(array_filter($visibility['shown'], static fn (Relation $one): bool => ! isset($claimed[$one->id])));

        foreach ([
            [__('Display', 'taxmod'), Purpose::Display, false, Level::FrontEnd, $visibility['shown'], '', ''],
            [__('Admin', 'taxmod'), Purpose::Edit, true, Level::Admin, $changeable, '', $formular],
        ] as [$title, $purpose, $editable, $level, $gezeigte, $breite, $formId]) {
            // Picture upload (Stefan 2026-12-28): the edited record for the mask, as on a module's page ({@see recordEditor()}).
            $html .= '<div class="taxmod-preview-side' . $breite . '"' . ($formId === '' ? '' : ' id="taxmod-preview-edit" data-taxmod-picture-record="' . $satz . '"') . '>'
                . '<h4>' . esc_html($title) . '</h4>'
                . ($formId === '' ? '' : self::reviewNote($satz))
                // D-1308: the buttons above the form, as the toolbar.
                . ($formId === '' ? '' : $this->previewActs($selected, $satz, $formId) . $this->variantsLine($selected, $satz) . $this->presetsLine($selected, $satz, array_filter($this->circumstances())) . $this->claimedRows($satz, $relations, $claimed))
                . \Taxmod\WordPress\Draw\Markup::of($this->rendering->withPartActs(__('Add row', 'taxmod'), __('Remove this row', 'taxmod'), __('Add several', 'taxmod'), __('Insert a row below this one', 'taxmod'), __('Remove from this list — the record itself stays', 'taxmod'))->withRecordLinks(
                    // ⚠️ *Die Seite des Knotens, dem der Satz gehört, mit ihm in der Vorschau (D-852).*
                    fn (int $satz, int $knoten = 0): string => $this->recordAddress($satz, $knoten)
                )->withRecordCreation(...$this->recordCreation())->nodeAsForm(
                    $selected,
                    $gezeigte,
                    $values,
                    $purpose,
                    $formId === '' ? '' : self::VALUE_FIELD . '[' . $satz . ']',
                    $locale,
                    $level,
                    $editable,
                    // ⚠️ *Ohne gewählten Behälter zeichnet die Vorschau als Tabelle (D-748).*
                    $this->rendering->containerChosenFor($selected) ? '' : \Taxmod\Core\Renderer\TableRenderer::NAME,
                    $teile,
                    formId: $formId,
                    // ⚠️ *Damit die Zeilen eines mehrfachen Feldes wissen, aus welchem Satz sie lesen (D-842).*
                    recordId: $satz
                ))
                . ($formId === '' ? '' : \Taxmod\WordPress\Media\PictureUpload::dialog())
                . '</div>';
        }

        $html .= '</div>';

        if ($visibility['hidden'] !== []) {
            $names = [];

            foreach ($visibility['hidden'] as $relation) {
                $names[] = $relation->name;
            }

            $html .= '<p class="description taxmod-preview-hidden">'
                . esc_html(sprintf(
                    /* translators: %s: comma-separated attribute names. */
                    __('Left out by hide: %s', 'taxmod'),
                    implode(', ', $names)
                ))
                . '</p>';
        }

        // ⚠️ **Ein eigener Satz, weil es ein anderer Grund ist.** *Eine Einstellung ist keine Daten und
        // gehört darum nicht in die Vorschau ([D-518](../../../docs/NewConcept/90-decision-log.md)) — das
        // ist keine Sichtbarkeitswahl, die jemand getroffen hat. Vorher standen beide unter «Left out by
        // hide», also las jeder Knoten so, als hätte jemand drei Zeilen versteckt.*
        if ($visibility['settings'] !== []) {
            $namen = [];

            foreach ($visibility['settings'] as $relation) {
                $namen[] = $relation->name;
            }

            // ⚠️ *Die Namen sind **Auskunft** und bleiben sichtbar; das «warum nicht hier» ist der
            // erklärende Nebensatz und steht seit
            // [D-661](../../../docs/NewConcept/90-decision-log.md) hinter dem Fragezeichen.*
            $html .= '<p class="description taxmod-preview-settings">'
                . HintMarkup::behind(
                    esc_html(sprintf(
                        /* translators: %s: comma-separated setting names. */
                        __('Not previewed: %s', 'taxmod'),
                        implode(', ', $namen)
                    )),
                    __('These are settings, not data. A setting is not shown in the preview, because the preview shows what a record holds.', 'taxmod')
                )
                . '</p>';
        }

        if ($visibility['fixed'] !== []) {
            // ⚠️ *Die Zahl ist **Auskunft** und bleibt stehen; was «read-only» für die Vorschau
            // bedeutet, ist die Erklärung und steht hinter dem Fragezeichen
            // ([D-661](../../../docs/NewConcept/90-decision-log.md)).*
            $html .= '<p class="description">'
                . HintMarkup::behind(
                    esc_html(sprintf(
                        /* translators: %d: how many attributes are read-only. */
                        _n('%d field is read-only.', '%d fields are read-only.', count($visibility['fixed']), 'taxmod'),
                        count($visibility['fixed'])
                    )),
                    __('A read-only field is drawn on both sides of the preview and editable on neither.', 'taxmod')
                )
                . '</p>';
        }

        return $html;
    }

    /** From this size on a field's markup is counted out — below it there is nothing to explain. */
    private const MARKUP_COUNTED_FROM_KB = 100;

    /** From this many statements on a field names the shapes of what it asked. */
    private const STATEMENTS_COUNTED_FROM = 50;

    /**
     * A statement without anything a record could have put into it: every text and every number, hexadecimal ones too, becomes `?`, a list of them
     * one `(?…)`, a long one shortened in its middle (D-1482, Nachtrag 3). What is left is the wording the code wrote — enough to tell which read
     * runs once per candidate (`CD-7`).
     */
    private static function statementShape(string $sql): string
    {
        return \Taxmod\Core\Service\PageTimes::shapeOf($sql);
    }

    /**
     * What a large piece of markup consists of: its most frequent elements and class names, counted (D-1482, Nachtrag 3).
     *
     * Class names are written by the code, never by a record, so the answer still carries no value.
     *
     * @return array{tags: array<string, int>, classes: array<string, int>}
     */
    private static function markupCounts(string $html): array
    {
        $top = static function (string $pattern, int $most) use ($html): array {
            preg_match_all($pattern, $html, $found);
            $counted = array_count_values($found[1]);
            arsort($counted);

            return array_slice($counted, 0, $most, true);
        };

        return ['tags' => $top('/<([a-z][a-z0-9]*)\\b/', 10), 'classes' => $top('/\\bclass="([a-z0-9_ -]+)"/', 30)];
    }

    /**
     * What the editable preview of one record takes, step by step and field by field (D-1482, Nachtrag 2) — numbers and field names only.
     *
     * His line 2026-11-21: «Detail: Vorschau 15825 ms / 661 Abfragen» at one node, while the same preview rebuilt from
     * invented records took 0.3 s: what is slow lies in his data, so the measurement runs where the data is. Each field is
     * drawn alone, as the admin side draws it; the steps before it are those of {@see previewPanel()}. Nothing is written.
     *
     * ```mermaid
     * flowchart LR
     *   A["node + record"] --> S["steps: settings, values, parts, visibility, referrers, claims, acts"]
     *   S --> F["each shown field alone: ms, statements, KB"]
     *   F --> W["both sides whole, as the page draws them"]
     * ```
     *
     * @return array{steps: list<array{step: string, ms: int, queries: int, kb: int}>, fields: list<array{relation_id: int, name: string, ms: int, queries: int, kb: int, markup?: array{tags: array<string, int>, classes: array<string, int>}, statements?: array<string, int>}>}
     * @see docs/pakete/ladezeit/konzept.md
     */
    public function previewTimes(Node $selected, int $recordId): array
    {
        $steps = [];
        /**
         * @template T
         * @param  callable(): T $work
         * @return T
         */
        $timed = static function (string $step, callable $work, ?array &$into = null) use (&$steps): mixed {
            $start   = hrtime(true);
            $queries = \Taxmod\WordPress\Persistence\Query::asked();
            $made    = $work();
            $row     = [
                'ms'      => (int) round((hrtime(true) - $start) / 1e6),
                'queries' => \Taxmod\WordPress\Persistence\Query::asked() - $queries,
                'kb'      => is_string($made) ? (int) round(strlen($made) / 1024) : 0,
            ];

            if ($into === null) {
                $steps[] = ['step' => $step] + $row;
            } else {
                $into = $row;
            }

            return $made;
        };

        $relations  = $timed('fields', fn (): array => $this->editor->fieldsOf($selected->id));
        $resolved   = $timed('settings', fn (): array => $this->rendering->settingsForUseSites($relations));
        $held       = [];

        foreach ($recordId > 0 ? $this->data->valuesOf($recordId) : [] as $value) {
            $held[$value->relationId] = $value->value;
        }

        $values     = $timed('values', fn (): array => $this->rendering->previewValuesFor($relations, $resolved, $held));
        $teile      = $timed('parts', fn (): array => $recordId === 0 ? [] : $this->rendering->partsOfRecord($recordId, $relations));
        $visibility = $timed('visibility', fn (): array => $this->rendering->previewVisibilityFor($relations, $resolved));
        $locale     = $this->localeFromRequest();
        $formId     = $recordId === 0 ? '' : 'taxmod-preview-record-' . $recordId;

        $timed('referrers', fn (): string => $this->referrersLine($recordId));

        $claimed = $timed('claims', fn (): array => $this->claimedFields($recordId, $selected->id));

        if ($formId !== '') {
            $timed('acts', fn (): string => $this->previewActs($selected, $recordId, $formId) . $this->variantsLine($selected, $recordId) . $this->claimedRows($recordId, $relations, $claimed));
        }

        $changeable = array_values(array_filter($visibility['shown'], static fn (Relation $one): bool => ! isset($claimed[$one->id])));
        $draw       = fn (array $gezeigte, Purpose $purpose, Level $level, bool $editable, string $form): string => \Taxmod\WordPress\Draw\Markup::of(
            $this->rendering->withPartActs(__('Add row', 'taxmod'), __('Remove this row', 'taxmod'), __('Add several', 'taxmod'), __('Insert a row below this one', 'taxmod'), __('Remove from this list — the record itself stays', 'taxmod'))
                ->withRecordLinks(fn (int $satz, int $knoten = 0, int $eigener = 0): string => $this->recordAddress($satz, $knoten, $eigener))
                ->withRecordCreation(...$this->recordCreation())
                ->nodeAsForm(
                    $selected,
                    $gezeigte,
                    $values,
                    $purpose,
                    $form === '' ? '' : self::VALUE_FIELD . '[' . $recordId . ']',
                    $locale,
                    $level,
                    $editable,
                    $this->rendering->containerChosenFor($selected) ? '' : \Taxmod\Core\Renderer\TableRenderer::NAME,
                    $teile,
                    formId: $form,
                    recordId: $recordId
                )
        );
        $fields = [];
        $shapes = [];
        $seen   = static function (string $sql) use (&$shapes): string {
            $shape          = self::statementShape($sql);
            $shapes[$shape] = ($shapes[$shape] ?? 0) + 1;

            return $sql;
        };

        add_filter('query', $seen);

        foreach ($changeable as $relation) {
            $row    = [];
            $shapes = [];
            $drawn  = $timed('', fn (): string => $draw([$relation], Purpose::Edit, Level::Admin, true, $formId), $row);

            if ($row['kb'] >= self::MARKUP_COUNTED_FROM_KB) {
                $row['markup'] = self::markupCounts($drawn);
            }

            if ($row['queries'] >= self::STATEMENTS_COUNTED_FROM) {
                arsort($shapes);
                $row['statements'] = array_slice($shapes, 0, 8, true);
            }

            $fields[] = ['relation_id' => $relation->id, 'name' => $relation->name] + $row;
        }

        remove_filter('query', $seen);

        $timed('display side, whole', fn (): string => $draw($visibility['shown'], Purpose::Display, Level::FrontEnd, false, ''));
        $timed('admin side, whole', fn (): string => $draw($changeable, Purpose::Edit, Level::Admin, true, $formId));

        return ['steps' => $steps, 'fields' => $fields];
    }

    /**
     * Die Bedienung der bearbeitbaren Vorschau: die Art des Satzes, Speichern, ein neuer Satz ([D-785](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Ein eigenes Formular mit eigener Id — die Zeile desselben Satzes in der Tabelle behält ihr `taxmod-record-<id>` für
     * Verschieben und Löschen, und zwei Formulare mit einer Id wären eines zu viel. Gespeichert wird über denselben Akt wie
     * vorher in der Zeile, also gelten dieselben Prüfungen und Validatoren.*
     */
    private function previewActs(Node $selected, int $recordId, string $formId): string
    {
        $satz = $this->data->find($recordId);

        // D-1308: one toolbar — save | the kind of record | a new record | what the modules offer.
        return '<div class="taxmod-preview-acts">' . Bar::buttons([
            ControlMarkup::actsForm(
                $formId,
                new Submission(
                    admin_url('admin-post.php'),
                    [
                        'action'         => self::ACTION,
                        'id'             => (string) $selected->id,
                        'node_record_id' => (string) $recordId,
                        self::RECORD_VERSIONS => $this->stampFor($recordId),
                        '_taxmod_nonce'  => wp_create_nonce(self::ACTION . '_' . $selected->id),
                        ...array_filter($this->circumstances()),
                    ]
                ),
                [Control::saving('do', 'save_record', __('Save', 'taxmod'), __('Write these values', 'taxmod'))->at($recordId > 0 ? Address::ofRecord($selected->id, $recordId) : Address::ofNode($selected->id))]
            ),
            $satz === null ? '' : $this->recordTypeChoice($satz->recordType, $formId, $this->framework->branchOf($selected)),
            ControlMarkup::button(new Control('do', 'add_record', __('New record', 'taxmod'), __('Start a new record against this node and open it here', 'taxmod'), true, false, 'plus-alt2', $formId, address: Address::ofNode($selected->id))),
            // D-1482: «Variante anlegen» where the node has a field «Variante von»; the new variant opens here to fill its own values.
            $satz === null || $this->data->variantFieldsOf($selected->id)['variantOf'] === 0 ? '' : ControlMarkup::button(new Control('do', 'add_variant', __('New variant', 'taxmod'), __('Add a variant of this material: it reads every field from the parent except the ones marked «Je Variante»', 'taxmod'), true, false, 'networking', $formId, address: Address::ofRecord($selected->id, $recordId))),
            $this->moduleActions($selected->id, $recordId),
        ]) . '</div>';
    }

    /**
     * D-1794: which fields of the record follow a group's live preset — named with the group they come from — and, where the
     * record holds a value of its own beside a live preset, the button «Gruppenwert übernehmen» that drops it. One read (CD-7).
     *
     * @param array<string, string> $hidden what the page's own forms carry besides (return address, circumstances)
     */
    private function presetsLine(Node $node, int $recordId, array $hidden): string
    {
        $presets = $recordId > 0 ? $this->data->livePresetsOf($recordId) : [];

        if ($presets === []) {
            return '';
        }

        $names = [];

        foreach ($this->editor->fieldsOf($node->id) as $field) {
            $names[$field->id] = ['name' => $field->name, 'readOnly' => $field->readOnly];
        }

        $own = [];

        foreach ($this->data->valuesOf($recordId) as $row) {
            if (! $row->isPreset()) {
                $own[$row->relationId] = true;
            }
        }

        $following = [];
        $buttons   = [];

        foreach ($presets as $field => $rows) {
            if (! isset($names[$field])) {
                continue;
            }

            if ($names[$field]['readOnly'] || ! isset($own[$field])) {
                $following[$rows[0]->presetFrom][] = $names[$field]['name'];

                continue;
            }

            $formId    = 'taxmod-take-preset-' . $recordId . '-' . $field;
            $buttons[] = '<span class="taxmod-preset-own">' . esc_html($names[$field]['name']) . ' '
                . ControlMarkup::actsForm($formId, new Submission(admin_url('admin-post.php'), [
                    'action'         => self::ACTION,
                    'id'             => (string) $node->id,
                    'node_record_id' => (string) $recordId,
                    'relation'       => (string) $field,
                    '_taxmod_nonce'  => wp_create_nonce(self::ACTION . '_' . $node->id),
                    ...$hidden,
                ]), [new Control('do', 'take_preset', __('Take the group value', 'taxmod'), __('Drop the own value: the record follows the group\'s preset again', 'taxmod'), true, false, 'undo', $formId, address: Address::ofEdge($node->id, $field))])
                . '</span>';
        }

        $groups = $following === [] ? [] : $this->editor->findMany(array_keys($following));
        $parts  = [];

        foreach ($following as $from => $fields) {
            $parts[] = esc_html(isset($groups[$from]) ? $groups[$from]->name : '#' . $from) . ': ' . esc_html(implode(', ', $fields));
        }

        return '<div class="description taxmod-presets">'
            . ($parts === [] ? '' : '<p><strong>' . esc_html__('From the group', 'taxmod') . '</strong> ' . implode(' · ', $parts) . '</p>')
            . ($buttons === [] ? '' : '<p><strong>' . esc_html__('Own value beside the group\'s', 'taxmod') . '</strong> ' . implode(' ', $buttons) . '</p>')
            . '</div>';
    }

    /**
     * D-1482: at a parent its variants, at a variant its parent — each a link that opens it here. One read for the links, one
     * for the words (CD-7).
     */
    private function variantsLine(Node $selected, int $recordId): string
    {
        $variantOf = $recordId > 0 ? $this->data->variantFieldsOf($selected->id)['variantOf'] : 0;

        if ($variantOf === 0) {
            return '';
        }

        $parent = 0;

        foreach ($this->data->valuesOf($recordId) as $row) {
            $parent = $row->relationId === $variantOf && $row->value->reference !== null ? $row->value->reference : $parent;
        }

        $variants = $parent > 0 ? [] : $this->data->referrersVia($recordId, $variantOf);
        $ids      = $parent > 0 ? [$parent] : $variants;

        if ($ids === []) {
            return '';
        }

        $words = $this->recordWords($ids, $selected->id);
        $links = array_map(fn (int $id): string => '<a href="' . esc_url($this->recordAddress($id, $selected->id)) . '">#' . $id . ' ' . esc_html($words[$id] ?? '') . '</a>', $ids);

        return '<p class="description taxmod-variants"><strong>' . esc_html($parent > 0 ? __('Variant of', 'taxmod') : __('Variants', 'taxmod')) . '</strong> '
            . implode(' · ', $links) . '</p>';
    }

    /**
     * D-1631: the record's way to its module page — the only module button at a record. ⚠️ *His word 01.12.: «das ist prozess und
     * hat doch nix zu suchen» — process buttons stand on the module's page, never here (D-998's filter is gone).*
     */
    private function moduleActions(int $nodeId, int $recordId): string
    {
        $html = $this->recordHomeButton($recordId, $nodeId);

        return $html === '' ? '' : '<span class="taxmod-record-module-actions">' . $html . '</span>';
    }

    /**
     * What the preview is filled with, and a sentence saying so.
     *
     * ⚠️ **The provenance is shown, not implied.** *A filled preview is worth looking at only if a
     * person knows whether they are seeing real data or the defaults* — otherwise a good-looking
     * preview over sample values reads as proof that the model holds real ones.
     *
     * @return array{held: array<int, \Taxmod\Core\Model\TypedValue>, says: string}
     */
    private function previewSource(Node $selected): array
    {
        // ⚠️ **Reading only.** *A preview draws; it does not enter data.* The test record
        // [D-028](../../../docs/NewConcept/90-decision-log.md) speaks of is a **row somebody
        // marked**, not one this method would create — a preview that wrote a record in order to
        // have something to draw would put sample values into the data it is supposed to report on.
        $records = $this->data->recordsOf($selected->id);

        // ⚠️ **The rung between real data and the defaults, and the core owns the rule**
        // ({@see Rendering::previewRecordAmong()}): *real data → rows marked as test data → the
        // type's sample.* Before schema 13 there was no column to ask, so this took `records[0]`
        // and a marked row could outrank real data purely by having the lower id.
        // ⚠️ **Und welche davon überhaupt etwas tragen** ([D-653](../../../docs/NewConcept/90-decision-log.md)):
        // *ein leerer `default` zählt nicht als vorhanden. In **einer** Abfrage für alle (`CD-7`) —
        // je Satz nachzusehen wäre ein Lauf je Datensatz.*
        // ⚠️ **Der in der Tabelle gewählte Satz geht vor** ([D-785](../../../docs/NewConcept/90-decision-log.md)) — *sein Wort:
        // «wenn ich unten eine Zeile markiere, dann erscheinen die Einträge oben … und ich kann's dann ändern und speichern».
        // Nur ein Satz dieses Knotens, und nie ein Einstellungssatz; sonst gilt die Leiter wie bisher.*
        $gewuenscht = absint($this->circumstance(self::PREVIEW_RECORD) ?? 0);
        $gezeigt    = null;

        foreach ($records as $satz) {
            if ($satz->id === $gewuenscht && $satz->recordType !== RecordType::Settings) {
                $gezeigt = $satz;
            }
        }

        $chosen = $gezeigt ?? $this->rendering->previewRecordAmong(
            $records,
            $this->data->filledAmong(array_map(
                static fn (\Taxmod\Core\Model\NodeRecord $satz): int => $satz->id,
                $records
            ))
        );

        if ($chosen === null) {
            return [
                'held'   => [],
                'record' => 0,
                'says'   => __('Filled from the defaults — nothing has been entered against this node yet.', 'taxmod'),
            ];
        }

        // ⚠️ **Which record within a rung is still the first and not a chosen one.** *Which of
        // several real records to preview is a question nobody has asked yet, and inventing an
        // answer would be `PR-4`'s failure — so it takes the first and says which.*
        $held = [];

        foreach ($this->data->valuesOf($chosen->id) as $value) {
            $held[$value->relationId] = $value->value;
        }

        $vorschlag = $gezeigt !== null && absint($this->circumstance(self::SUGGEST_FOR) ?? 0) === $chosen->id
            ? array_diff_key($this->filterSuggestion($selected), $held)
            : [];

        if ($vorschlag !== []) {
            return [
                'held'   => $held + $vorschlag,
                'record' => $chosen->id,
                'says'   => sprintf(
                    /* translators: %d: the record's id. */
                    __('New record #%d — the values of the filter are suggested; change them here and save.', 'taxmod'),
                    $chosen->id
                ),
            ];
        }

        return [
            'held' => $held,
            // ⚠️ *Der Satz selbst, damit die Vorschau seine Teile laden kann (D-577, D-743).*
            'record' => $chosen->id,
            // ⚠️ **The mark is named, because that is the whole point of a provenance line.** *A
            // preview filled from test data that reads exactly like one filled from real data is
            // the fault this sentence exists to prevent — and
            // [D-241](../../../docs/NewConcept/90-decision-log.md) says the mark governs what is
            // shown, so a surface that has it and stays silent about it is throwing it away.*
            'says' => $gezeigt !== null
                ? sprintf(
                    /* translators: %d: the record's id. */
                    __('Record #%d, chosen in the table below — change it here and save.', 'taxmod'),
                    $chosen->id
                )
                : ($chosen->recordType === RecordType::Example
                ? sprintf(
                    /* translators: %d: the record's id. */
                    __('Filled from record #%d, which is marked as test data — no real data has been entered here yet.', 'taxmod'),
                    $chosen->id
                )
                : sprintf(
                    /* translators: %d: the record's id. */
                    __('Filled from record #%d, with the defaults where it says nothing.', 'taxmod'),
                    $chosen->id
                )),
        ];
    }
    /**
     * D-1590 (2): what the record filter of this node says, as values — the suggestion for a record made under it. Read the way
     * the filter reads it ({@see self::recordFilter()}), so a field not of this node is not believed (`CD-5`).
     *
     * @return array<int, TypedValue> relation id ⇒ value
     */
    private function filterSuggestion(Node $selected): array
    {
        $felder  = array_values(array_filter($this->editor->fieldsOf($selected->id), static fn (Relation $r): bool => ! $r->isSetting()));
        $zeichen = $this->recordFilter($felder);
        $werte   = $this->rendering->valuesFrom($felder, $zeichen);

        foreach ($zeichen as $kante => $eins) {
            if (! isset($werte[$kante]) && ctype_digit($eins)) {
                $werte[$kante] = TypedValue::ofRecordReference((int) $eins);
            }
        }

        return $werte;
    }

    /**
     * `Used by` — the attributes of other nodes that are typed by this one.
     *
     * ⚠️ **One direction, and [D-199](../../../docs/NewConcept/90-decision-log.md) says why.** The
     * owner: *«everything going out of the current node is in the attributes. As long as that stays
     * so, we do not need to show them in the relations.»* *Outgoing non-inheritance relations **are** the
     * attributes table, the parent relation is a chip in the head, the children are the tree.* **The
     * incoming direction appeared nowhere, which is what left this slot empty since Package 4.**
     *
     * ```mermaid
     * flowchart LR
     *   O["another node"] -->|its attribute| S["this node"]
     *   S -->|its attributes| T["their targets · the attributes table"]
     *   S -.->|children · the tree| C["…"]
     * ```
     *
     * ⚠️ **His condition is checked and not assumed.** *The section may hold one direction only
     * because every outgoing relation is visible elsewhere — «if an outgoing relation ever appears that is
     * neither an attribute nor inheritance, the section has to grow back or it quietly stops being
     * complete.» Measured on the model before building: 102 inheritance relations, 29 composition, 5
     * aggregation, and **every** composition and aggregation relation carries a name. There is no third
     * case, so the condition still holds.*
     *
     * ⚠️ **An impact estimate rather than a listing** ([D-199](../../../docs/NewConcept/90-decision-log.md)):
     * it is the same list a conflict resolver would pull — *who breaks on delete* — but voluntarily
     * and beforehand. **Model only.** *Which records point at a record is a different question and
     * belongs to a record's own screen; the same decision draws that line.*
     */
    private function usedByPanel(Node $selected): string
    {
        // ⚠️ **Zugeklappt, also erst beim Öffnen gezeichnet** (Ladezeit S4). *Der Block steht seit je in einem geschlossenen `<details>`;
        // seine Abfragen liefen trotzdem bei jedem Knotenklick.*
        return '<summary class="taxmod-pointer">' . $this->heading(
            __('Used by', 'taxmod'),
            __('Which attributes of other nodes are typed by this one. Everything going out of this node is in the attributes above; this is the direction that appears nowhere else, and it is what would break if this node were deleted.', 'taxmod'),
            'strong'
        ) . '</summary>' . $this->laterPart(self::PART_USED_BY, ['node' => (string) $selected->id]);
    }

    /** What «Used by» lists, drawn when the block is opened (Ladezeit S4). */
    private function usedByList(Node $selected): string
    {
        $relations = $this->editor->usedBy($selected->id);
        $html      = '';

        if ($relations === []) {
            // ⚠️ *Gesagt statt weggelassen: «nichts verweist hierher» und «ich habe nicht
            // nachgesehen» sehen in einem leeren Kasten gleich aus, und nur das erste ist eine
            // Antwort auf «was bricht, wenn ich das lösche».*
            return $html . '<p><em>' . esc_html__('Nothing points at this node.', 'taxmod') . '</em></p>';
        }

        // ⚠️ **Die Besitzer in **einer** Abfrage** (`CD-7`) — pro Kante nachzuschlagen wäre genau die
        // Schleife, die der Kodierstandard verbietet.
        $owners = $this->editor->ownersOf($relations);

        $html .= '<ul class="taxmod-used-by">';

        foreach ($relations as $relation) {
            $owner = $owners[$relation->fromNodeId] ?? null;

            $html .= '<li>'
                . '<code>' . esc_html($relation->name) . '</code> '
                . esc_html__('on', 'taxmod') . ' '
                . ($owner === null
                    // ⚠️ *Ein Besitzer, den es nicht mehr gibt, wird **benannt** und nicht
                    // verschwiegen — eine Kante ohne ihren Knoten ist ein Befund
                    // ([D-485](../../../docs/NewConcept/90-decision-log.md)) und keine leere Zeile.*
                    ? '<span class="taxmod-nothing">#' . (int) $relation->fromNodeId . '</span>'
                    // ⚠️ *Drawn in its own request (Ladezeit S4), so not `backTo()`: that builds on the address of this request. The
                    // view state comes from the page's address when clicked (`data-taxmod-carry`, D-1417).*
                    : '<a href="' . esc_url(add_query_arg(['page' => 'taxmod', 'taxmod_node' => $owner->id], admin_url('admin.php'))) . '" class="taxmod-used-by-link">'
                        . esc_html($owner->name) . '</a>')
                . '</li>';
        }

        return $html . '</ul>';
    }

    /**
     * The detail head, as the owner drew it: three labelled rows, two columns.
     *
     * His sketch: *form, 3 rows, 2 columns — left column Action, System, Name; right column the tool
     * buttons and parts, then constants like path, id and version, creation, last change, change
     * owner; the name field's Rename goes and is saved by the page save.*
     *
     * ⚠️ **The labels live here and not in the renderer**, because *Action*, *System* and *Name* are
     * user-visible software strings and go through the text domain (`AR-2`) — the core has no `__()`
     * and must not grow one (`CD-1`). *The renderer is handed three titled sections and decides only
     * the shape.*
     *
     * ⚠️ **Rename is gone.** [D-392](../../../docs/NewConcept/90-decision-log.md): *what is actually
     * saved is the page, not the single value.* The name field names the settings form with
     * `form="…"`, so the page save writes it.
     */
    /**
     * Die Id des Formulars, das **die Seite** abschickt — nicht die eines Blocks darin.
     *
     * ⚠️ **Es gab sie nicht, und das ist am 2026-08-29 aufgefallen, als der Einstellungsblock ging.**
     * *Bis dahin lieh sich die Seite `SettingsRenderer::formFor()` — das Formular **des Panels**. Als
     * das Panel entfiel ([D-517](../../../docs/NewConcept/90-decision-log.md)), zeigten die fünf
     * Labelfelder und der Speicherknopf im Kopf auf ein `<form>`, **das es nicht mehr gab**. `form="…"`
     * findet dann nichts und schickt lautlos nichts — genau der Fehler, vor dem
     * `labels-page-save-check` warnt, und **die Prüfung hat ihn gefangen**.*
     *
     * ⚠️ *Der Grund, dass es überhaupt so war: [D-392](../../../docs/NewConcept/90-decision-log.md)
     * machte das Seitenspeichern zum einen Akt, und das Panel war damals der einzige Block mit einem
     * `<form>`. **Ein Block, an dem die Seite hängt, ist eine Abhängigkeit in die falsche Richtung.***
     */
    private static function pageForm(Node $selected): string
    {
        return 'taxmod-page-' . $selected->id;
    }

    private function head(Node $selected, Node $root): string
    {
        return \Taxmod\WordPress\Draw\Markup::of($this->rendering->headFor($selected, [
            HeadRenderer::NODE   => new Section('', '<div class="taxmod-head-toolbar">' . $this->headToolbar($selected, $root) . '</div>'),
            HeadRenderer::SYSTEM => new Section('', $this->constants($selected)),
        ]));
    }

    /**
     * The node page's toolbar — its form, save, «+», copy, park, trash and move — without the head around it: the scoped detail
     * (O1–O5, Stefan 19.12.) puts it in the bar under the record head, beside «Back to the tree».
     */
    private function headToolbar(Node $selected, Node $root): string
    {
        // ⚠️ **Das Formular der Seite, mit nichts als seinen versteckten Feldern.** *Alles, was dazu
        // gehört — Name, Labels, der Speicherknopf — nennt es über `form="…"` und steht ausserhalb.
        // Das ist reines HTML und braucht kein Skript.*
        //
        // ⚠️ *`relation` ist `0`, weil ein Knoten keine Verwendungsstelle ist — dieselbe Bedeutung, die
        // das entfallene `settingSubmission` der Null immer gegeben hat.*
        $pageForm = '<form method="post" id="' . esc_attr(self::pageForm($selected)) . '"'
            . ' action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="id" value="' . esc_attr((string) $selected->id) . '">'
            . '<input type="hidden" name="relation" value="0">'
            // ⚠️ **Enter im Namensfeld ist Speichern** — sein Befund am 2026-09-11: «sagt unknown action». *Die Knöpfe
            // stehen ausserhalb des Formulars (`form=`), also schickt ein Enter das Formular ohne Akt. Der stille Akt des
            // Seitenformulars ist Speichern; ein Knopf mit eigenem `do` steht in der Sendung danach und gewinnt.*
            . '<input type="hidden" name="do" value="' . esc_attr(SettingsRenderer::WRITE) . '">'
            . '<input type="hidden" name="_taxmod_nonce" value="'
            . esc_attr(wp_create_nonce(self::ACTION . '_' . $selected->id)) . '">'
            // ⚠️ *Auch hier, und es ist dasselbe Versäumnis: das Seitenformular ist der Knopf, den man
            // am häufigsten drückt — ohne die Umstände klappte der Baum bei jedem Speichern zu.*
            . $this->circumstanceFields()
            . '</form>';
        // ⚠️ **The name field first, and the acts behind it** — the owner, correcting his own sketch
        // after seeing it: *name into the first row, actions not their own row but behind the name
        // field.* It names the settings form with `form="…"`, so the page save writes it
        // ([D-392](../../../docs/NewConcept/90-decision-log.md)) and `Rename` is gone.
        // ⚠️ **Hier stand der Wähler für die Sorte, und er ist mit `nodes.field_type` gefallen**
        // ([D-621](../../../docs/NewConcept/90-decision-log.md)): *«die Kante sagt, was etwas hier ist
        // — nicht der Knoten und nicht der Ast.» **Wer eine Einstellung will, gibt der Kante die Art**
        // (TASK-053, [D-618](../../../docs/NewConcept/90-decision-log.md)); ein zweiter Ort für
        // dieselbe Aussage wäre die Doppelung, die diese Entscheidung beseitigt hat.*
        // ⚠️ **D-1453: eine Toolbar-Zeile, Speichern ganz links, der Papierkorb ganz rechts** — sein Wort 18.11.: «die Buttonleiste
        // kommt einzeln oben drüber, so als Toolbar … Der Mülleimer ganz nach rechts und das Speichern ganz nach links». Name und Klasse
        // stehen seitdem oben in der Box «Labels» ({@see self::nameRow()}).*
        $node = $pageForm
            . ControlMarkup::button(Control::saving(
                'do',
                SettingsRenderer::WRITE,
                __('Save', 'taxmod'),
                __('Save every setting on this page', 'taxmod'),
                true,
                self::pageForm($selected),
            )->at(Address::ofNode($selected->id)))
            . $this->form(
                $selected->id,
                [],
                ! $this->allowsAct('add_child') ? '' : ControlMarkup::button(new Control('do', 'add_child', $this->addChildWords()['label'], $this->addChildWords()['title'], icon: 'plus-alt2', opens: $this->newChildDialog($selected, 'taxmod-add-head-' . $selected->id), address: Address::ofNode($selected->id)))
            )
            // ⚠️ **The save button submits the settings panel from outside it.** `form="…"` is plain
            // HTML — a button may name the form it belongs to — so nothing needs scripting.
            // ⚠️ **No `button-primary`, and it was contradicting itself** ([row 38](../../../docs/NewConcept/97-implementation-plan.md#the-working-list)).
            // The owner: *why a diskette with a blue background?* Because it carried
            // `button-primary` **and** `taxmod-icon-button`, and the second exists precisely to take
            // a button's background away. *Whichever the cascade favoured won, so the one button in
            // the row that is styled like the others was styled unlike them.*
            // ⚠️ **Through the one place, like every other button now** — the owner: *every time new
            // buttons appear they look odd again; is there a button renderer? Let us build it and use
            // it everywhere.* *This was the last of four written out by hand, and the one his blue
            // diskette came from.*
            // ⚠️ No Dashicon: the icon font has no diskette, and `dashicons-saved` is a **tick** — which
            // the owner spotted. So the character is handed in and the label stays the name.
            // ⚠️ *This one was the only one of five that got the slot right, and it says nothing about
            // care: it got it right because it was written out with all ten arguments. The other four
            // were short calls and counted wrong. {@see Control::saving()} removes the counting.*
            . $this->form(
                $selected->id,
                // ⚠️ **Der Papierkorbknopf steht hier nur, solange niemand den Knoten benutzt**
                // ([D-604](../../../docs/NewConcept/90-decision-log.md), TASK-037). *Wird er benutzt,
                // ist der Knopf der **Öffner eines Dialogs** und kein Akt mehr — sein Wort: «ein
                // Knoten, der verwendet wird, darf nicht einfach so gelöscht werden».*
                array_values(array_filter([
                    ! $this->allowsAct('duplicate') ? null : ['duplicate', '', __('Copy this node beside itself, with its own settings and fields — not its children and not its records', 'taxmod'), 'admin-page'],
                    // F41 (Abnahme 18.12.): in a branch page only an empty group may be parked — greyed with the reason, like the row,
                    // instead of a button the server then refuses.
                    ! $this->allowsAct('trash_node') ? null : ($this->parkableHere($selected->id)
                        ? ['trash_node', '', __('Its children move up to its parent, and lose what they inherited from it', 'taxmod'), 'editor-outdent', true]
                        : ['trash_node', '', __('Only an empty group can be parked: move its materials and subgroups away first', 'taxmod'), 'editor-outdent', true, false, false]),
                    $this->allowsAct('trash') && $this->editor->usedBy($selected->id) === []
                        ? ['trash', '', __('Trash this node and everything under it', 'taxmod'), 'trash', true]
                        : null,
                ])),
                // ⚠️ **The move button *is* the dialog's opener** — the owner: *button move with dialog
                // tree chooser*, and then *nicht inline*. So the chooser no longer sits beside a move
                // button; it is behind it, and its own confirm lives inside the overlay.
                ($this->allowsAct('move') ? $this->parentChooser($selected, $root) : '')
                . ($this->allowsAct('trash') ? $this->trashDialog($selected) : '')
            );

        return $node;
    }

    /**
     * What cannot be changed — `PageSlot::Fixed`'s meaning, as a row of chips.
     *
     * ⚠️ **Every one of these is derived**, which is what makes them belong together: `path` comes off
     * the relations ([D-014](../../../docs/NewConcept/90-decision-log.md)), `id` is handed out once and
     * never reissued ([D-340](../../../docs/NewConcept/90-decision-log.md)), `version` rises so a
     * record can say what it was written against ([D-060](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ **Creation, last change and who changed it were «a wiring gap rather than a missing
     * decision» — and the wire arrived** with [list row 45](../../../docs/NewConcept/97-implementation-plan.md#the-working-list),
     * which had to give this screen a changelog for a different reason entirely. *`summaryOf()` and
     * {@see \Taxmod\Core\Model\ChangeSummary} had been built and checked and unreachable, which is the
     * same fault shape as `hide` storing correctly while nothing read it
     * ([D-396](../../../docs/NewConcept/90-decision-log.md)). **Three of those in a row is what made
     * that a habit worth naming.***
     *
     * ⚠️ *A chip only appears where something is known: a node seeded before the changelog existed has
     * no history, and «created: —» reads as a fault rather than as an honest absence
     * ({@see ChangeSummary::isKnown()}).*
     *
     * ⚠️ **The user id becomes a name here and only here.** *Who user 1 **is** belongs to WordPress and
     * the core has no idea (`CD-1`, [D-171](../../../docs/NewConcept/90-decision-log.md)) — so the
     * boundary turns the number into a name, exactly as it turns a nonce into a form.*
     */
    private function constants(Node $selected): string
    {
        // ⚠️ *D-1453, sein Wort 18.11.: «eine schmalere, also nicht so hohe Box. Als erstes ID, Pfad und Version» — die Klasse steht
        // seitdem bei Name und Labels, Angelegt und Geändert in der Box «Changelog» ganz unten ({@see self::changelogPanel()}).*
        $chips = [
            [__('Id', 'taxmod'), (string) $selected->id, __('Handed out once and never reissued.', 'taxmod')],
            [__('Path', 'taxmod'), $selected->path, __('Where it hangs in the tree. Derived from the relations and never edited.', 'taxmod')],
            [__('Version', 'taxmod'), (string) $selected->version, __('The version of the node itself: it rises when its class, its place or its order changes. Labels count their own versions.', 'taxmod')],
        ];
        $html = '';

        foreach ($chips as [$label, $value, $why]) {
            $html .= '<span class="taxmod-chip" title="' . esc_attr($why) . '">'
                . '<span class="taxmod-chip-label">' . esc_html($label) . '</span> '
                . '<code>' . esc_html($value) . '</code></span>';
        }

        return $html;
    }

    /** D-1453: the node's name and its own class, at the top of the box «Labels». */
    private function nameRow(Node $selected): string
    {
        return '<div class="taxmod-name-row">'
            . '<label class="taxmod-name-row-name"><span class="taxmod-chip-label">' . esc_html__('Name', 'taxmod') . '</span> '
            . ListPage::field(InputKind::Line, 'name', $selected->name, ['required' => true, 'form' => self::pageForm($selected)]) . '</label>'
            . '<span class="taxmod-name-row-class" title="' . esc_attr__('Given when the node was created. It may be changed to any class the parent allows and the children fit; settings the new class does not declare are dropped.', 'taxmod') . '">'
            . '<span class="taxmod-chip-label">' . esc_html__('Class of this node', 'taxmod') . '</span> ' . $this->ownClassSwitch($selected) . '</span>'
            . '</div>';
    }

    /** D-1453, sein Wort 18.11.: «created und changed, die packen wir ganz runter unter alles andere als neue Box und machen da Changelog draus». */
    private function changelogPanel(Node $selected): string
    {
        $history = $this->changelog->summaryOf($selected->id);
        $rows    = [];

        if ($history->createdAt !== null) {
            $rows[] = [__('Created', 'taxmod'), $this->when($history->createdAt, $history->createdBy)];
        }

        if ($history->changedAt !== null) {
            $rows[] = [__('Changed', 'taxmod'), $this->when($history->changedAt, $history->changedBy) . ($history->lastAct === null ? '' : ' · ' . $history->lastAct)];
        }

        if ($rows === []) {
            return '';
        }

        $html = '';

        foreach ($rows as [$label, $value]) {
            $html .= '<span class="taxmod-chip"><span class="taxmod-chip-label">' . esc_html($label) . '</span> ' . esc_html($value) . '</span>';
        }

        return $this->heading(__('Changelog', 'taxmod'), __('The first and the last entry in the changelog of this node. Read from there and stored nowhere else.', 'taxmod'))
            . '<div class="taxmod-changelog-row">' . $html . '</div>';
    }

    /**
     * A moment, and who was behind it, in the reader's own settings.
     *
     * ⚠️ **`date_i18n()` and not `date()`** — the format and the timezone are the installation's
     * choice, and hardcoding either would show a German administrator an American date on his own
     * screen (`AR-2`'s argument, applied to a format rather than to a word).
     *
     * ⚠️ *A missing user is the **machine**, not an unknown person: a change made by cron, WP-CLI or an
     * import records no user on purpose ([D-296](../../../docs/NewConcept/90-decision-log.md)) — a
     * wrong name in the history is worse than no name.*
     */
    private function when(string $at, ?int $byUserId): string
    {
        $stamp = strtotime($at);

        $shown = $stamp === false
            ? $at
            : date_i18n(get_option('date_format') . ' ' . get_option('time_format'), $stamp);

        if ($byUserId === null) {
            return $shown . ' · ' . __('the machine', 'taxmod');
        }

        $user = get_userdata($byUserId);

        return $shown . ' · ' . ($user === false ? '#' . $byUserId : $user->display_name);
    }

    /**
     * Where this node could go — everywhere except itself and its own subtree.
     *
     * ⚠️ **The impossible targets are left out rather than refused.** The core still refuses
     * them, because a screen is not a guarantee; but offering a choice that always fails is a
     * trap laid for the person using it.
     *
     * ⚠️ **Er holt seine Zeilen selbst, und das ist der Punkt von TASK-054.** *Vorher bekam er die
     * Zeilen der Seitenansicht — mit deren Faltzustand und, wenn gefiltert war, nur den Treffern.
     * **Damit war der Faltzustand der Seite der des Dialogs**, obwohl beide verschiedene Fragen
     * stellen. Jetzt geht er ueber {@see \Taxmod\Core\Service\Rendering::nodeChooser()} wie jeder
     * andere Dialog und beginnt jedes Mal an derselben Stelle: alles zu ausser dem Einstiegsast und
     * dem Weg zum heutigen Elternknoten ([D-615](../../../docs/NewConcept/90-decision-log.md)).*
     */
    private function parentChooser(Node $node, Node $root): string
    {
        $rows = $this->tree->rowsUnder($root, [$this->framework->trash()->id]);

        // ⚠️ **A tree chooser and no longer a flat `<select>`** ([D-395](../../../docs/NewConcept/90-decision-log.md)).
        // The owner, looking at eighty entries prefixed with middle dots: *the select would have to be
        // the tree chooser.* **It also could not say no:** every branch root was in the list, and
        // `Model`, `Primitives` and `Label roles` are not sensible parents for a subject area.
        //
        // ⚠️ *Its own subtree is now **barred** rather than **omitted** — the cell draws such a row as
        // text with no radio. Leaving it out tore a hole in the hierarchy, because a child of an
        // impossible parent can be a perfectly good one.*
        $barred = [];

        foreach ($rows as $row) {
            $candidate = $row['node'];

            if ($candidate->id === $node->id || $candidate->isDescendantOf($node)) {
                $barred[] = $candidate->id;
            }
        }

        // ⚠️ **The move button opens the dialog and a second one inside it confirms.** The owner:
        // *button move with dialog tree chooser*, then *nicht inline*. **A `<label>` is the opener**,
        // because a `<button>` inside a form would submit it — so the trigger looks like a button and
        // is not one, and the only real button is the confirm inside the overlay.
        // ⚠️ **The classes go on the `<label>` itself and not on a `<span>` inside it.** A `<span
        // class="button">` is styled like a button and laid out like a span, which is why the owner saw
        // the move button *«leicht versetzt»* beside the others. *The label is the control; nesting a
        // fake one inside it gave the box model two owners.*
        $ast = $this->framework->branchOf($node);

        // ⚠️ **Der Öffner des gemeinsamen Baums** ([D-815](../../../docs/NewConcept/90-decision-log.md)) — *«OK» trägt die Wahl in
        // `target` und schickt `move` ab; die Bestätigung «Move here» im eigenen Dialog ist damit fort.*
        return $this->pickOpener(
            'target',
            '',
            $node->parentId(),
            null,
            $barred,
            // Der Einstiegsast: der, in dem der Knoten heute liegt — wer verschiebt, bleibt meistens in der Naehe.
            $ast === null ? [] : [$this->framework->rootOf($ast)->id],
            'move',
            __('Move this node under another', 'taxmod'),
            'move',
            __('Move', 'taxmod'),
            Address::ofNode($node->id)
        );
    }

    /**
     * Löschen fragt nach den Verwendungen — der Dialog aus [D-604](../../../docs/NewConcept/90-decision-log.md).
     *
     * **Sein Wort:** *«ein Knoten, der verwendet wird, darf nicht einfach so gelöscht werden. Es muss
     * einen Dialog für den Benutzer geben, der fragt, ob die Verwendungen mitgelöscht werden sollen.
     * Bei ja müssen diese auch in den Papierkorb wandern, bei nein haben wir Leichen im Baum, die auf
     * nichts mehr zeigen — das muss sichtbar sein, also am Feld in der Kante.»*
     *
     * ⚠️ **Der Dialog **nennt** die Verwendungen, er zählt sie nicht.** *«3 Verwendungen» ist keine
     * Antwort auf «was bricht» — der Benutzer muss die Namen sehen, um sich zu entscheiden, und es
     * sind dieselben Zeilen wie unter {@see usedByPanel()}: die Kanten anderer Knoten, die diesen
     * als Typ haben.*
     *
     * ⚠️ **Zwei Knöpfe, beide sagen was sie tun, und keiner ist der Standard.** *«Ja» parkt die
     * Verwendungen mit, «nein» lässt sie stehen — beides ist nach D-604 erlaubt, und genau darum darf
     * die Maske keins von beidem vorwegnehmen. Geschlossen wird der Dialog über die Schattenfläche,
     * und dann ist nichts geschehen.*
     *
     * ⚠️ **Wo die Verwendung sitzt, gehört dazu.** *Eine Kante `menge` sagt nichts; `menge an
     * Bestellposition` sagt, wohin man sehen muss, wenn man «nein» wählt.*
     *
     * ⚠️ **Leer heisst: kein Dialog.** *Der gewöhnliche Papierkorbknopf steht dann wie bisher in der
     * Reihe — ein Dialog, der «nichts zeigt hierher, wirklich löschen?» fragt, wäre die Rückfrage, die
     * [D-123](../../../docs/NewConcept/90-decision-log.md) mit den zwei Stufen gerade abgeschafft hat.*
     *
     * ⚠️ **Die Hülle ist dieselbe wie beim Baumdialog** — verborgenes Kontrollkästchen, `<label>` als
     * Öffner, Schattenfläche zum Schliessen, alles ohne Skript ({@see ChooserRenderer}). *Sie
     * steht hier und nicht dort, weil dieser Dialog keinen Knoten **wählt**: er stellt eine Frage mit
     * zwei Antworten, und der Wähler-Renderer hätte einen Baum zeichnen müssen, den niemand braucht.*
     */
    private function trashDialog(Node $selected): string
    {
        $uses = $this->editor->usedBy($selected->id);

        if ($uses === []) {
            return '';
        }

        // ⚠️ **Die Besitzer in **einer** Abfrage** (`CD-7`) — dieselbe Regel wie unter {@see usedByPanel()}.
        $owners = $this->editor->ownersOf($uses);
        $switch = 'taxmod-trash-' . $selected->id;

        $liste = '';

        foreach ($uses as $use) {
            $owner = $owners[$use->fromNodeId] ?? null;

            $liste .= '<span class="taxmod-trash-use taxmod-block">'
                . '<code>' . esc_html($use->name) . '</code> '
                . esc_html__('on', 'taxmod') . ' '
                . ($owner === null
                    ? '<span class="taxmod-nothing">#' . (int) $use->fromNodeId . '</span>'
                    : esc_html($owner->name))
                . '</span>';
        }

        // D-1661: the opener and the frame are the shared dialog's (D-804), so the trash looks and closes like every other dialog.
        return DialogMarkup::of(
            $switch,
            IconMarkup::dashicon('trash', __('Trash', 'taxmod')),
            '',
            '<span class="taxmod-trash-uses taxmod-block">'
                . '<span class="taxmod-block">' . esc_html__('These fields are typed by it. Should they go into the trash as well?', 'taxmod') . '</span>'
                . $liste
                . '<span class="taxmod-block"><em>' . esc_html__('If they stay, they point at nothing — which is allowed, and the field says so where it sits.', 'taxmod') . '</em></span>'
                . '</span>',
            ControlMarkup::button(new Control(
                'do',
                'trash_with_uses',
                __('Trash it and its uses', 'taxmod'),
                __('The node and every field typed by it go into the trash together', 'taxmod'),
                true,
                true,
                '',
                '',
                true,
                address: Address::ofNode($selected->id)
            )) . ControlMarkup::button(new Control(
                'do',
                'trash',
                __('Trash it only', 'taxmod'),
                __('The fields stay and point at nothing', 'taxmod'),
                true,
                true,
                address: Address::ofNode($selected->id)
            )),
            cancel: __('Cancel', 'taxmod'),
            openerTitle: __('Trash this node and everything under it — it is used, so this asks first', 'taxmod'),
            /* translators: %s: the name of the node being trashed. */
            title: sprintf(__('Trash «%s» — it is used', 'taxmod'), $selected->name)
        );
    }

    /**
     * What the selected node has — its own attributes and the ones it inherits.
     *
     * ⚠️ **It draws no value**: names, targets and the kind, nothing rendered. The moment a
     * value has to appear it goes through a renderer
     * ([R20a](../../../docs/NewConcept/30-renderer.md)), and this panel is deleted rather than
     * grown ([D-344](../../../docs/NewConcept/90-decision-log.md)).
     *
     * @param list<array{node: Node, depth: int, hasChildren: bool, collapsed: bool, isFirst: bool, isLast: bool}> $rows
     */
    private function attributes(Node $selected, array $rows): string
    {
        $relations = $this->editor->fieldsOf($selected->id);
        $body  = '';

        // ⚠️ **Through the renderer, and the acts arrive as **facts** rather than as markup**
        // ([D-376](../../../docs/NewConcept/90-decision-log.md)). The boundary knows the nonce, the
        // URL, the words and what is allowed; the renderer decides the shape of the row. That is the
        // difference between `R1` being followed and a renderer that concatenates somebody's HTML.
        $actions = [];
        $submits = [];

        // ⚠️ **Which row is first and which is last** — the owner: *the attribute row should have up and
        // down buttons like the nodes in the tree.* *A button that cannot act is left out
        // ([D-429](../../../docs/NewConcept/90-decision-log.md)), so the ends of the list have to be
        // known before the row is drawn — exactly as the tree already passes `isFirst` and `isLast`.*
        //
        // ⚠️ **Hier stand «only its own» ([D-376](../../../docs/NewConcept/90-decision-log.md)), und das
        // ist gefallen** ([D-698](../../../docs/NewConcept/90-decision-log.md), sein Wort: *«kind darf
        // felder neu anordnen»*). *Eine geerbte Zeile wird am Kind angeordnet, ohne die Kante des
        // Besitzers anzufassen — die Anordnung wohnt im Satz `Knoten × Kante` wie jede andere Einstellung
        // der Stelle, also gilt sie hier und darunter, nicht für alle.*

        // ⚠️ *Einmal für die ganze Tabelle, nicht je Zeile (`CD-7`) — die Werte der Teile werden weiter
        // unten noch einmal gebraucht, und der Knopf «Zeile hinzufügen» will vorher wissen, ob es
        // überhaupt Teile gibt.*

        // ⚠️ *Feldzeilen werden angeordnet; die Einstellungskanten der Wurzel — `read_only`, `renderer` —
        // bleiben beim Besitzer, wie bisher: die Enden je Sorte.*
        // ⚠️ *Die Einstellungskante `position` an der Wurzel steht noch (Modell 2.4 offen) und erbt sich
        // auf jeden Knoten — in der Feldliste hat sie nichts zu suchen.*
        $feldzeilen  = array_values(array_filter($relations, static fn (Relation $r): bool => ! $r->isSetting()));
        $ersteZeile  = $feldzeilen[0]->id ?? 0;
        $letzteZeile = $feldzeilen === [] ? 0 : $feldzeilen[count($feldzeilen) - 1]->id;

        // ⚠️ **Die geerbten Felder erst auf Wunsch** ([D-871](../../../docs/NewConcept/90-decision-log.md)) — sein Wort: *«nachladen bauen»*.
        // *Gemessen am 2026-09-19 an «CPUs»: 35 geerbte Zeilen zu je rund 5 KB, die meisten Knöpfe gesperrt, weil ein geerbtes Feld dem
        // Vorfahren gehört. Ohne Skript lädt der Knopf die Seite mit dem Merker neu; mit Skript holt er nur diese Zeilen.*
        $geerbt       = array_values(array_filter($feldzeilen, static fn (Relation $r): bool => $r->fromNodeId !== $selected->id));
        $geerbtZu     = $this->geerbtModus === null && $geerbt !== [] && $this->circumstance(self::SHOW_INHERITED) !== '1';

        if ($this->geerbtModus === 'only') {
            $feldzeilen = $geerbt;
        } elseif ($geerbtZu) {
            $feldzeilen = array_values(array_filter($feldzeilen, static fn (Relation $r): bool => $r->fromNodeId === $selected->id));
        }

        // ⚠️ **Welche Zeilen offen sind, einmal für die ganze Tabelle** ([D-666](../../../docs/NewConcept/90-decision-log.md)).
        // *Alles andere bleibt zu — und «zu» heisst hier **nicht gelesen**, nicht «versteckt».*
        $offeneZeilen = $this->openFieldRows();

        foreach ($relations as $relation) {
            $own = $relation->fromNodeId === $selected->id;
            $kinderDesKnotens ??= $this->editor->childrenOf($selected->id);

            $actions[$relation->id] = [
                // ⚠️ The two words the core cannot make ([OQ-087](../../../docs/NewConcept/91-open-questions.md)):
                // the text domain is the boundary's (`AR-2`), so they travel with the controls.
                new Control('word:own', '', __('own', 'taxmod')),
                new Control('word:inherited', '', __('inherited', 'taxmod')),
                // D-1453: an inherited field's name leads to the node that declares it.
                new Control('word:owner_href', '', $own ? '' : $this->backTo($relation->fromNodeId)),
                new Control('word:owner_name', '', $own ? '' : sprintf(/* translators: %s: node name */ __('declared in: %s', 'taxmod'), (string) $this->editor->find($relation->fromNodeId)?->name)),
                new Control('word:settings', '', __('Settings of this use site', 'taxmod')),
                // ⚠️ **Die drei Sätze der Sperre** ([D-689](../../../docs/NewConcept/90-decision-log.md)): *Herkunft in
                // Worten, der Haken, und der Grund einer automatischen Wahl — mit `%s` für den Namen.*
                new Control('word:inherited_from', '', /* translators: %s is the name of the node the value is inherited from. */ __('inherited from %s', 'taxmod')),
                new Control('word:override', '', __('override', 'taxmod')),
                new Control('word:automatic', '', /* translators: %s is the inherited value that is not permitted here. */ __('chosen automatically — %s is not permitted here', 'taxmod')),
                // ⚠️ **Der Auf- und Zuklapper, und er ist ein gewöhnlicher Akt**
                // ([D-666](../../../docs/NewConcept/90-decision-log.md)). *Ein Knopf im Formular der
                // Zeile: er schickt ab, die Weiterleitung setzt den Umstand, die Seite zeichnet die
                // Zeile aufgeklappt neu. **Das ist der skriptfreie Weg**, und es ist genau der
                // Seitenaufruf, den der Beschluss ausdrücklich erlaubt.*
                //
                // ⚠️ **Eine Klappleiste unter der Zeile, nicht ein Zahnrad rechts in der Icon-Reihe** —
                // *er hatte den Knopf dort nicht gefunden («ich sehe die Einstellung am Feld nicht»),
                // und am 2026-09-06 ein Bild aus einer früheren Oberfläche mitgeschickt: «zum
                // Ausklappen von Settings — das fand ich ganz gut, wie es aussehen sollte.» **Ein
                // Balken über die volle Breite, der Knopf am rechten Ende.***
                //
                // ⚠️ **Das Wort «Settings» bleibt der Name des Knopfes, auch wo nur das Zeichen steht.**
                // *Ein Knopf ohne Namen ist im Screenreader eine Form ohne Bedeutung
                // ({@see \Taxmod\Core\Renderer\IconMarkup::glyph()}), und ein Balken voller namenloser
                // Dreiecke wäre genau das. Sichtbar ist das Zeichen, gesagt wird das Wort.*
                //
                // ⚠️ *Das Auge sagt den **Zustand**, nicht den Klick — dieselbe Regel wie in der
                // Baumzeile, und dieselben zwei Zeichen ({@see \Taxmod\Core\Renderer\TreeRenderer::fold()}).*
                new Control(
                    'do',
                    self::TOGGLE_ROW_SETTINGS,
                    __('Settings', 'taxmod'),
                    __('The settings that apply to this field here — resolved only when it is open', 'taxmod'),
                    true,
                    // ⚠️ *Der Knopf steht in einer eigenen Zeile und damit **ausserhalb** des Formulars
                    // der Feldzeile; `form` hängt ihn wieder daran. Ohne das schickt er nichts ab —
                    // derselbe Fehler wie beim Umbenennen-Feld eine Zelle weiter.*
                    form: FieldRowRenderer::formFor($relation),
                    glyph: isset($offeneZeilen[$relation->id]) ? '▾' : '▸'
                ),
                // ⚠️ **Der Verstecken-Schalter am Feld** — der Fall, den
                // [D-467](../../../docs/NewConcept/90-decision-log.md) als Grund nannte und für den es
                // nie einen Knopf gab. *Gemessen am 2026-08-30: sieben versteckte Kanten, alle sieben
                // Vererbungskanten, kein einziges Feld.*
                //
                // ⚠️ *Das Auge sagt, was der **Klick** tut, nicht was der Zustand ist — dieselbe Regel
                // wie in der Baumzeile, damit nicht jedes Auge im Schirm eine Rückfrage ist.*
                //
                // ⚠️ **Auch an einem geerbten Feld** ([D-1144](../../../docs/NewConcept/90-decision-log.md)) — *sein Wort:
                // «die relation müsste überschreibbar sein». Am Besitzer schaltet das Auge die Spalte der Kante; an jedem
                // anderen Knoten gilt es nur für diesen Knoten und seinen Unterbaum, die Kante bleibt, wie sie ist.*
                new Control(
                    'do',
                    'toggle_field_hide',
                    $relation->hide ? __('Show', 'taxmod') : __('Hide', 'taxmod'),
                    $own
                        ? ($relation->hide
                            ? __('Show this field again — it is hidden from forms and from the preview', 'taxmod')
                            : __('Hide this field — it stays in the model and is not drawn', 'taxmod'))
                        : ($relation->hide
                            ? __('Show this inherited field again here and below', 'taxmod')
                            : __('Hide this inherited field here and below — elsewhere it stays', 'taxmod')),
                    true,
                    icon: $relation->hide ? 'visibility' : 'hidden'
                ),
                // ⚠️ **Die Diskette der Zeile ist weg, und das ist sein Wunsch von zweimal:** *«biete
                // keinen Button an» und «Save in Fields sollte eigentlich auch über die Seite gehen».*
                // *Sie schrieb Name und «wie oft» — beide hängen jetzt am Seitenformular
                // ({@see self::saveFieldRows()}), also hätte dieser Knopf «Speichern» gesagt und
                // **nichts** abgeschickt. **Ein Knopf, der nichts mehr trägt, ist schlimmer als keiner.***
                //
                // ⚠️ *Sein Befund war der Anlass: «kann es aber nicht mit dem Speichern-Knopf in der
                // Seite speichern» — zwei Speicherwege für eine Angabe, und der offensichtliche war der
                // stumme.*
                // ⚠️ **Eine Zeile mehr, wo die Multiplizität mehrere zulässt.** *Der Eigentümer bestand
                // darauf, dass `Display Option` `1..*` ist und nicht `0..*`: «somit muss ich Zeilen
                // hinzufügen können». Und der Grund ist seiner —
                // [D-548](../../../docs/NewConcept/90-decision-log.md): mehrere Renderer entstehen über
                // mehrere `DisplayOption`s, für das Farbschema.*
                //
                // ⚠️ **Angeboten nur, wo wirklich ein Teil entstehen kann.** *`allowsMany()` allein
                // genügt nicht: zeigt die Kante auf ein Ziel ohne eigene Felder, gibt es keinen Teil, und
                // der Kern verweigert. **Ein Knopf, der verlässlich absagt, ist schlimmer als keiner** —
                // also wird gefragt, ob diese Kante heute schon Teile hat.*
                // ⚠️ **Up and down, the same two the tree row has** — the owner: *the attribute row
                // should have up and down buttons like the nodes in the tree; `position` is part of node
                // and also part of relation.* **Measured: it is part of the relation only** — a node's order is
                // its *inheritance* relation's position, so this is the same column reached through a
                // different sibling list, not a fact waiting for a shared base class.
                //
                // ⚠️ *And it is the missing half of [row 30](../../../docs/NewConcept/97-implementation-plan.md#the-working-list):
                // [D-407](../../../docs/NewConcept/90-decision-log.md) made `position` the single home
                // for order and removed the `order` setting — **and nobody built the gesture**, so until
                // now the order of attributes was the order they happened to be created in.*
                new Control(
                    'do',
                    'field_up',
                    __('Up', 'taxmod'),
                    __('Move this field up — arranged here; the owner keeps its own order', 'taxmod'),
                    $relation->id !== $ersteZeile,
                    false,
                    'arrow-up-alt2'
                ),
                new Control(
                    'do',
                    'field_down',
                    __('Down', 'taxmod'),
                    __('Move this field down — arranged here; the owner keeps its own order', 'taxmod'),
                    $relation->id !== $letzteZeile,
                    false,
                    'arrow-down-alt2'
                ),
                // ⚠️ **Duplicate, and only for an own attribute** — the owner: *duplicate for the
                // attribute is missing too.* An inherited one belongs to the ancestor that declared
                // it, so copying it from here would put a second declaration where the first never was.
                //
                // ⚠️ *The copy needs a **different name**: [D-281](../../../docs/NewConcept/90-decision-log.md)
                // refuses an relation with the same `from`, `kind`, `to` **and name**, because the name is
                // part of what makes an relation itself. So the boundary supplies «(copy)» — a translatable
                // word the core has no business inventing (`AR-2`).*
                new Control(
                    'do',
                    'duplicate_field',
                    __('Duplicate', 'taxmod'),
                    __('Copy this field with its settings — under a new name, because an relation is partly its name', 'taxmod'),
                    $own,
                    icon: 'admin-page'
                ),
                // ⚠️ **Only an own attribute can be removed here.** An inherited one belongs to the
                // ancestor that declared it; removing it from a descendant would be
                // [D-155](../../../docs/NewConcept/90-decision-log.md)'s *moved down* by another
                // route, which is a different act and not this button. **Greyed rather than absent**
                // (D-370), so the row keeps its shape.
                // ⚠️ **Ein Feld in den Vater oder in gewählte Kinder schieben** ([D-750](../../../docs/NewConcept/90-decision-log.md)) —
                // *seine Form: «beim Feld an der Deklaration: schiebe es in den Vater; am Vater: schiebe es in die Kinder, und dann
                // Kinder auswählen, die es bekommen sollen».* Der zweite Knopf fragt erst, wie das «+» im Baum (D-730).
                new Control(
                    'do',
                    'field_to_parent',
                    __('To parent', 'taxmod'),
                    __('Move this field up to the parent — it keeps its values, and every sibling inherits it from now on', 'taxmod'),
                    $own && $selected->parentNodeId !== null && $selected->parentNodeId !== $this->framework->root()->id,
                    // D-1312: ⤒ / ⤓ move between levels, ˄ / ˅ only reorder — he pressed the wrong one (2026-11-12).
                    glyph: '⤒'
                ),
                new Control(
                    'do',
                    'field_to_children',
                    __('To children', 'taxmod'),
                    __('Move this field down into chosen children — each gets its own copy, and this one is parked', 'taxmod'),
                    $own && $kinderDesKnotens !== [],
                    glyph: '⤓',
                    // ⚠️ *Der Dialog nur, wo die Aktion geht (D-869) — sonst stand je Feldzeile ein leerer, gesperrter Dialog, gemessen an «CPUs»
                    // 71-mal zu rund 800 Byte. Der ausgegraute Knopf bleibt.*
                    opens: $own && $kinderDesKnotens !== [] ? $this->pushToChildrenDialog($relation, $kinderDesKnotens) : null
                ),
                new Control(
                    'do',
                    'remove_field',
                    __('Remove', 'taxmod'),
                    __('Remove this field — parked, not purged', 'taxmod'),
                    $own,
                    true,
                    'trash'
                ),
            ];

            // *Jeder Akt der Zeile nennt die Stelle: der Knoten der Seite und die Kante des Feldes (Plan Schritt 1, D-1424).*
            $kante                  = Address::ofEdge($selected->id, $relation->id);
            $actions[$relation->id] = array_map(static fn (Control $c): Control => $c->name === 'do' ? $c->at($kante) : $c, $actions[$relation->id]);

            $submits[$relation->id] = new Submission(
                admin_url('admin-post.php'),
                [
                    'action'         => self::ACTION,
                    'id'             => (string) $selected->id,
                    'relation'           => (string) $relation->id,
                    'setting_key'    => EdgeColumn::MULTIPLICITY,
                    '_taxmod_nonce'  => wp_create_nonce(self::ACTION . '_' . $selected->id),
                    ...array_filter($this->circumstances()),
                ]
            );
        }

        // ⚠️ **One address per target, built from the same method the tree rows use.** *The owner
        // asked for a jump link on the attribute's target, and `backTo()` is a pure URL builder — no
        // query, no id check — so the map costs nothing even when two attributes point at one node.*
        //
        // ⚠️ *No `#fragment` on purpose. It was taken off the tree links because it fought the
        // scroll-restore script — «the browser jumped to the row, then the script moved the tree
        // back, one visible flicker per click» — and re-adding it here would buy back that fight.
        // **Selecting the target is the jump; where the tree then sits is the script's business.***
        $targetHrefs = [];

        foreach ($relations as $relation) {
            $targetHrefs[$relation->toNodeId] ??= $this->backTo($relation->toNodeId);
        }

        // ⚠️ **Zwei Blöcke, ein Renderer** ([D-518](../../../docs/NewConcept/90-decision-log.md)). Der
        // Eigentümer: *«dass wir praktisch den Renderer zweimal aufrufen, einmal für Fields und einmal
        // für Settings, und dann jeweils eine andere Überschrift setzen.»*
        //
        // ⚠️ **Damit ist [D-506](../../../docs/NewConcept/90-decision-log.md) zum ersten Mal auch auf
        // dem Schirm wahr** — *«somit ist im Grunde alles ein Feld». Ein eigener Einstellungs-Renderer
        // wäre die zweite Art, dasselbe zu zeichnen, die `R1` verbietet; **dieselbe Tabelle, anders
        // gefiltert**, ist keine.*
        //
        // ⚠️ **Die Einteilung kommt von der **Kante**, nicht vom Zielknoten** ([D-526](../../../docs/NewConcept/90-decision-log.md)).
        //
        // ⚠️ *Vorher fragte diese Stelle die Sorte des **Ziels** — und der Eigentümer hat den Widerspruch
        // in einer einzigen Zeile gesehen: auf dem Knoten `form` stand `with_label` **in der Tabelle
        // Fields**, und in ihrer eigenen Spalte «Kind» stand `setting`. **Gemessen: fünf von sieben
        // Einstellungskanten lagen unter Fields** — `orientation`, `exponent`, `label_role`,
        // `with_label` und die vier Ziele, deren Knotensorte `field` ist.*
        //
        // ⚠️ **Seine Frage war «falscher Relationstyp gewählt?» — nein, die Art war richtig.** *Die
        // Kante sagt es seit [D-526](../../../docs/NewConcept/90-decision-log.md) selbst, und die Sorte
        // des Zielknotens ist eine zweite Abschrift derselben Aussage. **Zwei Angaben, die dasselbe
        // sagen sollen, und eine sagt es falsch** — dieselbe Auflösung wie bei `mandatory`
        // ([D-405](../../../docs/NewConcept/90-decision-log.md)) und `persistent`
        // ([D-538](../../../docs/NewConcept/90-decision-log.md)), und beide Male kam der Satz von ihm.*
        $html = '';

        // ⚠️ **Eine Tabelle: die Felder.** *Die zweite — die Einstellungszeilen — ist mit Schritt 7 des Bauplans
        // (2026-09-11) gefallen ([D-712](../../../docs/NewConcept/90-decision-log.md)): Einstellungen sind Attribute
        // der Klasse und stehen im Einstellungsbereich darüber, nicht als Kanten in dieser Liste.*
        $teile = [];

        $body = '';

        foreach ($this->rendering->fieldRowsFor(
            $feldzeilen,
            $selected->id,
            $actions,
            $submits,
            self::NAME_FIELD,
            self::ROW_SETTING_FIELD,
            '',
            \Taxmod\Core\Renderer\Level::Admin,
            $targetHrefs,
            // ⚠️ **Der Wert je Angabe, damit die Zeile ihn zeigen und annehmen kann.** *Auf sein
            // Wort — «ich verstehe nicht, warum es nicht im Setting `Display Option` angezeigt
            // wird, das ist genau dafür da» — und das Konzept sagt dasselbe: «der
            // Eingabemechanismus existiert bereits: die Einstellungsseite».*
            //
            // ⚠️ *In **einem** Zug für alle Zeilen (`CD-7`), aus dem `default`-Satz des Knotens.*
            [],
            self::VALUE_FIELD,
            // ⚠️ *Ein Speichern oben und keines je Wert — sein Wunsch: «Save in Fields sollte
            // eigentlich auch über die Seite gehen».*
            self::pageForm($selected),
            // ⚠️ **Die Teile, damit die Wertspalte zeigt, was gespeichert ist.** *Er hat den Mangel
            // gefunden: «auch bezweifle ich, dass dies Datensätze sind, die wir hier sehen». Bei
            // `1..*` sind es mehrere, und jeder wird eine Zeile
            // ([D-548](../../../docs/NewConcept/90-decision-log.md)).*
            // ⚠️ *Einmal oben geholt und hier nur benutzt — zwei Abfragen für dieselbe Auskunft
            // wären zwei Gelegenheiten, verschieden zu antworten.*
            $teile,
            // WICHTIG: Ein Auswahldialog je Feldzeile -- TASK-029, auf sein Wort: "Points at
            // ist der type und type muss aenderbar sein. Auswahl ist Mussfeld, also leere
            // Auswahl nicht moeglich". Nur fuer eigene Felder: ein geerbtes gehoert dem
            // Vorfahren und wird dort geaendert (D-376, dieselbe Regel wie beim Umbenennen).
            $this->targetChoosersFor($relations, $selected),
            // WICHTIG: Nur die Einstellungen haben eine Wertspalte -- auf sein Wort: "die
            // ganze Spalte Value muss weg". Ein Feld ist Benutzerdaten fuer einen Datensatz,
            // nicht fuer das Modell; die Zeile hier definiert nur seinen Typ.
            false,
            // ⚠️ **Nur die aufgeklappten Zeilen lösen auf** ([D-666](../../../docs/NewConcept/90-decision-log.md)).
            $offeneZeilen,
            // ⚠️ *Die Worte des Bereichs — der Kern kann keins machen (`AR-2`).*
            $this->settingsPanelWords()
        ) as $row) {
            $body .= \Taxmod\WordPress\Draw\Markup::of($row->result);
        }

        if ($this->geerbtModus === 'only') {
            return $body;
        }

        if ($geerbtZu) {
            // The list head keeps this row where it stands (a prompt, not a field) when it sorts or narrows the rows.
            $body = '<tr class="taxmod-inherited-toggle taxmod-list-prompt"><td colspan="8">'
                . ListPage::button(
                    /* translators: %d: the number of inherited fields. */
                    sprintf(_n('Show %d inherited field', 'Show %d inherited fields', count($geerbt), 'taxmod'), count($geerbt)),
                    $this->backTo($selected->id, [self::SHOW_INHERITED => '1']),
                    attributes: ['data-taxmod-inherited' => esc_url_raw(add_query_arg([
                        'action'        => self::INHERITED_ACTION,
                        'id'            => $selected->id,
                        '_taxmod_nonce' => wp_create_nonce(self::ACTION . '_' . $selected->id),
                        ...array_filter($this->circumstances()),
                        // Stefan 19.12. (Materialgruppen): «geerbtes Feld ausblenden … minimiert dann wieder die Feldliste» — the rows fetched
                        // here are shown, so their acts say so; the script tells the page's own forms the same (D-871).
                        self::SHOW_INHERITED => '1',
                    ], admin_url('admin-post.php')))]
                )
                . '</td></tr>' . $body;
        }

        $html .= $this->heading(...$this->fieldBlockHeading(false));

        $html .= $body === ''
            ? '<p><em>' . esc_html__('None yet.', 'taxmod') . '</em></p>'
            // Stefan 21.12. («gleiche Darstellung = gleicher Baustein», «das lass uns gleich korrigieren»): the field rows are a list
            // like every other — the shared head (sort, search, columns), the scroll frame, the stripes —, drawn by Table::list. No
            // ticks: a field row has no bulk action; each row stays an edit form of its own.
            // WICHTIG: "Type", nicht "Points at" -- auf sein Wort: "points at in type umbenennen". Die Spalte zeigt das Ziel des
            // Feldes, und das ist sein Typ.
            // ⚠️ *Sein Wort am 2026-09-12: «den schalter unique (eindeutig) und readonly direkt an der kante» (D-735).*
            : Table::list([
                [__('Name', 'taxmod')],
                [__('Type', 'taxmod')],
                [__('Kind', 'taxmod'), '8em'],
                [__('From', 'taxmod'), '5em'],
                [__('How many', 'taxmod'), '11em'],
                [__('Read only', 'taxmod'), '4.5em'],
                [__('Unique', 'taxmod'), '4.5em'],
            ], $body, '', true, '', false);

        // ⚠️ **Das Formular «Feld anlegen» und die geparkten Felder gehören unter die Felder, nicht
        // hinter beide Blöcke.** *Der Eigentümer: «aktuell ist das Feld, um ein Field hinzuzufügen,
        // unter Settings — dort ist es falsch, müsste unter Fields sein.» Er hat recht, und der
        // Fehler war meiner: die zwei Blöcke wurden eine Schleife, und was danach stand, fiel
        // hinter den **letzten**.*
        //
        // ⚠️ *Unter «Fields» und nicht doppelt, weil es der **allgemeine** Akt ist: nach
        // [D-506](../../../docs/NewConcept/90-decision-log.md) ist alles ein Feld. **Was daraus
        // wird, entscheidet das Ziel** — zeigt das neue Feld auf einen Knoten, der eine Einstellung
        // ist, erscheint die Zeile danach im Settings-Block.*
        $html .= $this->removedFields($selected) . $this->fieldForm($selected);

        // ⚠️ **Hier stand der eigene Renderer-Block, und er ist gefallen**
        // ([D-644](../../../docs/NewConcept/90-decision-log.md)). *Antwort 1 lautet vollständig «dann
        // zeichnet die Wertspalte den Wähler von selbst, **und der eigene Block fällt weg**»; sein Wort
        // dazu: «Renderer-Box ist übrigens immer noch da, die muss weg!».*
        //
        // ⚠️ **Was ihn stehen liess, war eine Lücke in der Menge und nicht der Block**: *die Zeile
        // `renderer` sammelte ihre Möglichkeiten aus den Kindern des Kantenziels
        // ([D-540](../../../docs/NewConcept/90-decision-log.md)) und verlor mit dem Fall der Marke die
        // sechs unter `render with label` (`INF-043`). **Die Menge kommt jetzt aus den Renderer-Knoten,
        // gesiebt durch die Registratur** ({@see \Taxmod\Core\Renderer\RendererChoiceRenderer},
        // [D-603](../../../docs/NewConcept/90-decision-log.md), [D-647](../../../docs/NewConcept/90-decision-log.md)),
        // also gibt es nichts mehr, was nur dieser Block konnte — und die Wahl steht dort, wo jede
        // andere Einstellung steht.*
        return $html;
    }

    /** Den neuen Aufklappzustand merken, damit die Weiterleitung ihn trägt. */
    private function rememberOpenRows(?string $offen): void
    {
        $this->openRowsAfterAct = $offen;
    }

    /**
     * Die Worte, die der aufgeklappte Einstellungsbereich braucht.
     *
     * ⚠️ **Der Kern kann kein Wort machen** (`AR-2`, [OQ-087](../../../docs/NewConcept/91-open-questions.md)):
     * *sie reisen als `word:<key>`, wie «own» und «inherited» in der Zeile selbst. Was hier nicht
     * steht — die Gruppe, die nach einem **Typ** heisst — zeigt seinen Schlüssel, sichtbar. **Ein
     * bemerktes falsches Wort schlägt ein geratenes.***
     *
     * @return list<Control>
     */
    private function settingsPanelWords(): array
    {
        // ⚠️ **Ein wartender Artwechsel reist als Wort mit** ([D-699](../../../docs/NewConcept/90-decision-log.md)):
        // *`<Kante>:<Art>:<Sätze>:<Werte>` aus dem Umstand; die Zeile zeigt die gewünschte Art vorgewählt,
        // den Satz dazu und den Haken. Der Kern macht kein Wort (`AR-2`), also kommen Satz und Haken von hier.*
        $wartend = [];
        $roh     = $this->circumstance(self::KIND_PENDING);

        if ($roh !== null && preg_match('/^(\d+):([a-z]+):(\d+):(\d+)$/', $roh, $t) === 1) {
            $wartend = [
                new Control('word:kind_target:' . $t[1], '', sanitize_key($t[2])),
                new Control('word:kind_pending:' . $t[1], '', sprintf(
                    /* translators: 1: number of entries, 2: number of values. */
                    _n(
                        '%1$d entry with %2$d values goes to the shadow when this becomes a setting.',
                        '%1$d entries with %2$d values go to the shadow when this becomes a setting.',
                        (int) $t[3],
                        'taxmod'
                    ),
                    (int) $t[3],
                    (int) $t[4]
                )),
            ];
        }

        // ⚠️ *Die Worte der Abschnitte (sein Wort: «rules als kategorie und dann darunter jump field») — je Klasse, je Renderer, je Zusatzfunktion.*
        $abschnitte = [new Control('word:section:node', '', __('Every node', 'taxmod'))];

        foreach (Contracts::all() as $klasse) {
            $abschnitte[] = new Control(
                'word:section:class:' . Contracts::of($klasse)->key,
                '',
                in_array($klasse, \Taxmod\Core\Model\Type\SpecialisedTypes::CLASSES, true)
                    /* translators: %s is the name of a field type, e.g. Jump. */
                    ? sprintf(__('%s field', 'taxmod'), self::className($klasse))
                    /* translators: %s is the name of a node class, e.g. Category. */
                    : sprintf(__('%s node', 'taxmod'), self::className($klasse))
            );
        }

        foreach (\Taxmod\Core\Renderer\ShippedRenderers::registry()->namesForNodes() as $name) {
            /* translators: %s is the name of a renderer, e.g. complex. */
            $abschnitte[] = new Control('word:section:renderer:' . $name, '', sprintf(__('Renderer «%s»', 'taxmod'), $name));
        }

        foreach (\Taxmod\Core\Addon\ShippedAddons::registry()->names() as $name) {
            /* translators: %s is the key of an add-on function, e.g. preset. */
            $abschnitte[] = new Control('word:section:addon:' . $name, '', sprintf(__('Function «%s»', 'taxmod'), $name));
        }

        return [
            ...$wartend,
            ...$abschnitte,
            new Control('word:kind_confirm', '', __('I confirm — move them to the shadow', 'taxmod')),
            new Control('word:' . SettingCategory::Display->value, '', __('Display', 'taxmod')),
            new Control('word:' . SettingCategory::Rules->value, '', __('Rules', 'taxmod')),
            new Control('word:inherited_from', '', /* translators: %s is the name of the node the value is inherited from. */ __('inherited from %s', 'taxmod')),
            new Control('word:override', '', __('override', 'taxmod')),
            new Control('word:automatic', '', /* translators: %s is the inherited value that is not permitted here. */ __('chosen automatically — %s is not permitted here', 'taxmod')),
            // ⚠️ *Die Erklärungen hinter dem Fragezeichen je Einstellung (D-795) — sein Wort: «question mark explaining what this area does».*
            new Control('word:hint:renderer', '', __('How this is drawn — as a form, a table, compact in one line, or complex (parts as a table).', 'taxmod')),
            new Control('word:hint:converter', '', __('Shows a stored value in another notation, e.g. a number as hexadecimal. The stored value itself does not change.', 'taxmod')),
            new Control('word:hint:addons', '', __('Extra functions for this place, each with its own fields: a preset that filters or sorts the offered records by comparing a field here with a field on them, «Add several» for lines chosen in a dialog, and checks that run before a value is saved. Order them with the arrows.', 'taxmod')),
            new Control('word:hint:preset_behaviour', '', __('A preset compares against this value: filter shows only matching records, sort keeps all and puts matching ones first. Applies to everything below unless set there.', 'taxmod')),
            new Control('word:hint:with_label', '', __('Whether each part is shown with its field name in front of it.', 'taxmod')),
            new Control('word:hint:orientation', '', __('Horizontal: the parts side by side in one line. Vertical: one part per line.', 'taxmod')),
            new Control('word:hint:display_size', '', __('The width of the input, in characters.', 'taxmod')),
            new Control('word:hint:' . \Taxmod\Core\Renderer\ScanCode::KEY, '', __('What a camera may scan into this field: off, a label code (M-, O-, K- …), an EAN/GTIN, or any code (tracking, part or serial number). Set at the data element, it holds for every field using it.', 'taxmod')),
            new Control('word:hint:dialog', '', __('Open the choice in a dialog instead of showing the tree in place.', 'taxmod')),
            new Control('word:hint:label_role', '', __('Which label of the chosen entry is shown — its name, its symbol, the selection text …', 'taxmod')),
            new Control('word:hint:summary_fields', '', __('Which fields make up the one-line summary of a record, e.g. in a parts list. Tick the fields and put them in order with the arrows; unticked, the first text field is used.', 'taxmod')),
            new Control('word:hint:head_fields', '', __('Which fields the head of a record page shows beside its number, path and pictures, in this order. Set here, it counts for everything below unless set there; none: number, path and pictures only.', 'taxmod')),
            new Control('word:hint:erlaubte_einheiten', '', __('Which units a value of this field may have. Exactly one: it is preselected and cannot be changed. None: every unit.', 'taxmod')),
            new Control('word:hint:erlaubte_praefixe', '', __('Which prefixes this unit offers, e.g. p n µ m for Farad. None: every prefix.', 'taxmod')),
            new Control('word:hint:mit_praefix', '', __('Whether this unit takes a prefix at all — Ohm does, Percent does not.', 'taxmod')),
            new Control('word:hint:symbol', '', __('The short sign of the unit, e.g. Ω or %.', 'taxmod')),
            new Control('word:hint:direkt_an_zahl', '', __('Sign directly after the number, without a space: 0,91″. Off by default, because the SI and DIN 1338 put a space between number and unit (5 V, 33 µF); the exceptions are the angle signs ° ′ ″, which are also used for inch.', 'taxmod')),
            new Control('word:hint:wahl_unter', '', __('Which branches this choice offers for records of this group: the nodes named and everything below them. None: the whole list.', 'taxmod')),
            new Control('word:hint:vorgaben_feld', '', __('Which list of the same row takes the demands of this choice: the key values of the chosen record then stand as chips in the tree dialog, each with its rule (=, ≥, ≤, ≈, any).', 'taxmod')),
            new Control('word:hint:wahl_vorgabe', '', __('The choice that stands chosen for a new record of this group; it can be changed.', 'taxmod')),
            new Control('word:hint:raster_felder', '', __('Two fields that a record\'s name shows as a grid: first the rows, then the total. The name then reads rows×(total/rows), e.g. 2×20 polig; without rows 1×40.', 'taxmod')),
            new Control('word:hint:mass_felder', '', __('Fields that a record\'s name shows as one measure, in this order: the numbers joined by ×, the shared unit once, e.g. 6 × 6 × 13 mm. An empty field drops out.', 'taxmod')),
            new Control('word:hint:' . \Taxmod\Core\Renderer\SummaryRenderer::SEPARATORS, '', __('What stands between the parts of the name rule, gap by gap: entries separated by |, _ for a space, an empty entry joins two parts. «||_·_» turns Series · Family · Number · Package into 74HCT125 · DIP-14. Empty: « · » everywhere.', 'taxmod')),
            new Control('word:hint:' . \Taxmod\Core\Renderer\SummaryRenderer::PREFIX, '', __('Text before the own word of a record that is named after its holder, _ for a space: «Rev_» turns «ESP32 BT2PS2 · 1» into «ESP32 BT2PS2 · Rev 1». Left out where the word already begins with it.', 'taxmod')),
            new Control('word:hint:zahlen_verbinder', '', __('What joins the two numbers of such a value in a record\'s name: × for a grid (20 × 4 characters). It always stands between two spaces, as SI and DIN 1338 write a multiplication sign. Empty: they read as a range, 4 … 20.', 'taxmod')),
        ];
    }

    /**
     * Ein Auswahldialog je eigener Feldzeile, damit ihr Ziel geändert werden kann.
     *
     * ⚠️ **Nur für **eigene** Felder.** *Ein geerbtes gehört dem Vorfahren; es von hier zu ändern
     * änderte es für jeden anderen Benutzer mit — dieselbe Regel, die
     * [D-376](../../../docs/NewConcept/90-decision-log.md) fürs Umbenennen aufgestellt hat.*
     *
     * ⚠️ *Der Einstiegsast ist der Ast, in dem das heutige Ziel liegt: wer einen Typ ändert, will
     * meistens einen anderen aus derselben Familie.*
     *
     * @param list<Relation> $relations
     * @return array<int, string>
     */
    /** Der Name der Wahl im gemeinsamen Auswahlbaum — sie wird nie abgeschickt, das Skript trägt sie in das Feld des Öffners. */
    private const PICK_FIELD = 'taxmod_pick';

    /**
     * Der eine Auswahlbaum der Seite — einmal gezeichnet, jede Stelle öffnet ihn ([D-815](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Sein Wort: «one shared window for the whole page». Gemessen stand der ganze Baum bis zu 19-mal in einer Seite, je
     * Feldzeile ein eigener Dialog. **Der Dialog braucht Skript** ([D-821](../../../docs/NewConcept/90-decision-log.md), «3 ok»):
     * welche Zeile gewählt hat, was gesperrt und was offen ist, trägt der Öffner und liest das Skript.*
     */
    /**
     * A part of the page that is not drawn with it: an empty template with its address, fetched by `assets/admin.js` when first
     * needed — the D-898 way, the same script (Ladezeit S1/S4, architecture thread 17.11.: «kein zweiter Holmechanismus»).
     *
     * @param array<string, string> $args what the part needs besides its name, e.g. the node
     */
    private function laterPart(string $part, array $args = []): string
    {
        $adresse = add_query_arg([
            'action'        => self::PAGE_PART_ACTION,
            'part'          => $part,
            'taxmod_locale' => $this->localeFromRequest(),
            '_taxmod_nonce' => wp_create_nonce(self::PAGE_PART_ACTION),
        ] + $args, admin_url('admin-post.php'));

        return '<template class="taxmod-shared-body" data-taxmod-body="' . esc_attr($part . ($args === [] ? '' : '-' . implode('-', $args))) . '" data-taxmod-src="' . esc_url($adresse) . '"></template>';
    }

    /** Where the shared tree is drawn now: only its address (Ladezeit S1, D-1416). */
    private function sharedPickerStub(): string
    {
        return '<div class="taxmod-shared-pick">' . $this->laterPart(self::PART_PICK) . '</div>';
    }

    /** The act under which the script fetches a part of the model page drawn later (Ladezeit S1/S4). */
    public const PAGE_PART_ACTION = 'taxmod_page_part';

    /** The shared node tree (D-815). */
    private const PART_PICK = 'pick';

    /** «Used by» of a node — shut on the page, drawn when opened. */
    private const PART_USED_BY = 'used-by';

    /** admin-post: capability → nonce → validate → the part, drawn now — nothing stored, so it is never stale. */
    public function handlePagePart(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::MODEL)) {
            wp_die(esc_html__('You are not allowed to shape the model.', 'taxmod'), '', ['response' => 403]); // G12: fragment fetched by script; a redirect would put a whole page into its slot (owner: review thread, D-1392)
        }

        check_admin_referer(self::PAGE_PART_ACTION, '_taxmod_nonce');

        $part = isset($_GET['part']) ? sanitize_key(wp_unslash((string) $_GET['part'])) : '';
        $node = isset($_GET['node']) ? $this->editor->find(absint($_GET['node'])) : null;

        $draw = match (true) {
            $part === self::PART_PICK                      => fn (): string => $this->sharedPickerTree(),
            $part === self::PART_USED_BY && $node !== null => fn (): string => $this->usedByList($node),
            default                                        => null,
        };

        if ($draw === null) {
            wp_die(esc_html__('This list is no longer available. Please reload the page.', 'taxmod'), '', ['response' => 404]); // G12: fragment fetched by script; a redirect would put a whole page into its slot (owner: review thread, D-1392)
        }

        header('Content-Type: text/html; charset=utf-8');

        echo \Taxmod\WordPress\Persistence\WpdbLabelRepository::whileDrawing(fn (): string => \Taxmod\WordPress\Persistence\Query::remembering($draw)); // phpcs:ignore WordPress.Security.EscapeOutput — escaped while drawn

        exit;
    }

    private function sharedPickerTree(): string
    {
        return \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeChooser(
                $this->framework->root(),
                self::PICK_FIELD,
                null,
                null,
                [$this->framework->trash()->id],
                [],
                null,
                __('Nothing here can be chosen.', 'taxmod'),
                ChooserRenderer::NAME,
                $this->localeFromRequest(),
                Level::Admin,
                settings: ChooserRenderer::asDialog()
            ));
    }

    /**
     * Der Knoten-Wähler für die Seite eines Moduls — dieselbe Ansicht wie im Modeller: Dialog, Suchfeld am Baum, ein Klick wählt (D-727, D-740, D-1075).
     *
     * ⚠️ *Sein Wort: «wir hatte in tax mal festegelgt dass es immer die gleich ansicht ist der tax chooser evtl müssen wir den noch erweitern
     * um mehrer äste ein und auszuschlissen aber der ist immer die ansicht».* Ein Ast steht über `root`, ausgeschlossene Äste über `exclude`
     * (mit allem darunter), sichtbare, aber nicht wählbare Knoten über `unpickable`. Mit `$inline` steht der Baum fest auf der Seite und ein
     * Klick öffnet `$pickUrl` (`__ID__` steht für den Knoten, D-1175).
     *
     * @param list<int> $exclude
     * @param list<int> $unpickable
     */
    public function nodeChooserForModule(string $name, int $root, array $exclude = [], array $unpickable = [], ?int $preselected = null, string $formId = '', bool $inline = false, string $pickUrl = '', bool $shared = false): string
    {
        $wurzel = $this->editor->find($root) ?? $this->framework->root();
        $wahl   = $preselected === null ? null : $this->editor->find($preselected);

        // ⚠️ *Die Seite des Moduls gibt keine geteilten Vorlagen aus (D-866) — der Baum muss im Stück selbst stehen; es sei denn, das
        // Modul sagt `shared` und gibt die Vorlagen selbst aus ({@see self::moduleTemplates()}).*
        $baum = \Taxmod\WordPress\Draw\Markup::of($this->forModule($shared && ! $inline && $formId !== '')->nodeChooser(
            $wurzel,
            $name,
            null,
            $wahl?->id,
            [...$exclude, $this->framework->trash()->id],
            $unpickable,
            $wahl?->name,
            __('Nothing here can be chosen.', 'taxmod'),
            ChooserRenderer::NAME,
            $this->localeFromRequest(),
            Level::Admin,
            formId: $formId,
            settings: $inline ? [] : ChooserRenderer::asDialog()
        ));

        // ⚠️ *D-1175: fest auf der Seite wie der Satzbaum (D-1090) — ein Klick öffnet `$pickUrl`, dasselbe Skript wie dort.*
        return $inline ? '<div class="taxmod-record-tree"' . ($pickUrl === '' ? '' : ' data-taxmod-pick="' . esc_attr($pickUrl) . '"') . '>' . $baum . '</div>' : $baum;
    }

    /**
     * Der Satz-Wähler für die Seite eines Moduls — die Sätze eines Knotens als Baum über ihr «Übergeordnet»-Feld, in derselben Ansicht
     * wie der Knoten-Wähler ([D-1084](../../../docs/NewConcept/90-decision-log.md), [D-1075](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Sein Wort: «ja sätze im baum passen». Sätze und Verweise kommen in **einer** Abfrage ({@see \Taxmod\Core\Repository\RecordRepository::parentLinksOf()}),
     * die Worte der Sätze in einem Lauf für alle ({@see \Taxmod\Core\Service\Rendering::summaryTextsOf()}); der Baum entsteht im Speicher
     * ({@see \Taxmod\Core\Service\RecordTree::walk()}) — keine Abfrage je Ebene (`CD-7`).*
     *
     * @param list<int> $exclude
     * @param list<int> $unpickable
     */
    /**
     * D-1084, D-1090: the records of one node as a tree for a module — in the chooser's dialog, or with `$inline` on the page,
     * where a click opens `$pickUrl` (`__ID__` stands for the record) and, with `$drag`, records can be dropped on records.
     *
     * @param array<int, string> $suffix record id → text after its word (a count, a mark)
     */
    /**
     * D-1160, his word 2026-11-04: «ich übergebe dann im Grunde diesen Etikett einen Knoten, und sagt, drucken, dann holt er sich
     * die entsprechenden Felder aus dem Knoten raus» — the words of one record for the fields a label layout names, by field name
     * (as on the screen, any case) or by field id; a reference gives the word of the record it points at. All fields in one run.
     *
     * @param list<string> $fields what the layout names
     * @return array{values: array<string, string>, unknown: list<string>, node: int} field as named ⇒ text; names that match no field
     */
    public function labelValues(int $record, array $fields): array
    {
        $found = $this->data->find($record);

        if ($found === null) {
            return ['values' => [], 'unknown' => $fields, 'node' => 0];
        }

        $byName = [];
        foreach ($this->fieldsWithTypes($found->nodeId) as ['relation' => $relation]) {
            $byName[mb_strtolower(trim($relation->name))] ??= $relation->id;
            $byName[(string) $relation->id] = $relation->id;
        }

        $jobs = $named = $unknown = $values = [];
        foreach (array_values(array_unique($fields)) as $i => $field) {
            // D-1222: «node» is what the part is — the name of the node its record belongs to («LED», «Widerstand»).
            if (mb_strtolower(trim($field)) === self::LABEL_NODE_FIELD && ! isset($byName[self::LABEL_NODE_FIELD])) {
                $values[$field] = trim((string) ($this->editor->find($found->nodeId)?->name ?? ''));
                continue;
            }
            $id = $byName[mb_strtolower(trim($field))] ?? 0;
            if ($id === 0) {
                $unknown[] = $field;
                continue;
            }
            // ⚠️ *Each field its own made-up edge, so the answer keeps them apart (it is keyed by edge id).*
            $edge         = \Taxmod\Core\Model\Relation::attribute($i + 1, $found->nodeId, $found->nodeId, \Taxmod\Core\Model\RelationKind::Aggregation, 'label', 0);
            $jobs[]       = ['relation' => $edge, 'records' => [$record], 'fields' => [$id]];
            $named[$i + 1] = $field;
        }

        foreach ($jobs === [] ? [] : $this->rendering->summaryTextsOf($jobs) as $edge => $texts) {
            if (isset($named[$edge])) {
                $text = trim((string) ($texts[$record] ?? ''));
                // ⚠️ *An empty field reads «#<record>» in a summary; on a label it is empty, so «Farbe|Typ» falls through to the next one.*
                $values[$named[$edge]] = $text === '#' . $record ? '' : $text;
            }
        }

        return ['values' => $values, 'unknown' => $unknown, 'node' => $found->nodeId];
    }

    /** @var array<string, array{0: array<int, int|null>, 1: array<int, string>}> {@see self::recordsAsTree()}, once per request */
    private array $recordTrees = [];

    /**
     * The records of a node with their parent and their word — read once per request, not once per chooser.
     *
     * ⚠️ *Measured 2026-11-18 on the stock's «Angekommen»: one place chooser per purchase row, each reading the same places and
     * their words again — 13 statements a row.*
     *
     * @param int|list<int> $labelField
     * @return array{0: array<int, int|null>, 1: array<int, string>} record ⇒ parent, record ⇒ word
     */
    /** @var array<string, list<array{record: \Taxmod\Core\Model\RecordInTree, depth: int, hasChildren: bool}>> the walks of {@see self::recordChooserForModule()} */
    private array $walkedTrees = [];

    private function recordsAsTree(int $node, int $parentField, int|array $labelField): array
    {
        $key = $node . '/' . $parentField . '/' . implode(',', (array) $labelField);

        if (isset($this->recordTrees[$key])) {
            return $this->recordTrees[$key];
        }

        $records = new \Taxmod\WordPress\Persistence\WpdbRecordRepository();
        $links   = $parentField > 0 ? $records->parentLinksOf($node, $parentField) : array_fill_keys(array_map(static fn ($r): int => $r->id, array_filter($records->ofNode($node), static fn ($r): bool => $r->recordType !== \Taxmod\Core\Model\RecordType::Settings)), null);

        // *Ohne Feldwahl dasselbe Wort, das die Satzauswahl des Modellers zeigt (D-1011); mit `label_field` das Wort aus diesem Feld.*
        $kante = \Taxmod\Core\Model\Relation::attribute(0, $node, $node, \Taxmod\Core\Model\RelationKind::Aggregation, 'record-chooser', 0);
        $worte = $links === [] ? [] : ($this->rendering->summaryTextsOf([array_filter([
            'relation' => $kante,
            'records'  => array_keys($links),
            'fields'   => is_array($labelField) ? array_values($labelField) : ($labelField > 0 ? [$labelField] : []),
        ], static fn ($v): bool => $v !== [])])[0] ?? []);

        return $this->recordTrees[$key] = [$links, $worte];
    }

    /**
     * The chooser bodies modules share on their page (D-866), until the module takes them as templates.
     *
     * ⚠️ *Of the request, not of this screen: the screen that draws the choosers is built anew after a write
     * ({@see \Taxmod\WordPress\Plugin::chooserScreen()}), and a placeholder already on the page must still find its template.*
     */
    private static ?\Taxmod\Core\Renderer\SharedBodies $moduleBodies = null;

    /** @var array<int, Rendering> the drawings of {@see self::forModule()}: 1 sharing, 0 not — kept, so the choosers of a page share what they read */
    private array $moduleDrawings = [];

    /** The drawing for a module's chooser: its tree in the piece itself, or — asked by the module — once per page as a template. */
    private function forModule(bool $shared): Rendering
    {
        return $this->moduleDrawings[(int) $shared] ??= $shared
            ? $this->rendering->withSharedRecordBodies(self::$moduleBodies ??= new \Taxmod\Core\Renderer\SharedBodies())
            : $this->rendering->withoutSharedRecordBodies();
    }

    /**
     * The templates of the choosers a module drew with `shared` since it last asked — for the end of its piece, outside every
     * form; a large one only as an address the script fetches when a chooser opens (D-898), the same way as on the model page.
     */
    public function moduleTemplates(): string
    {
        $bodies             = self::$moduleBodies?->bodies() ?? [];
        self::$moduleBodies = null;
        unset($this->moduleDrawings[1]);

        return $bodies === [] ? '' : \Taxmod\WordPress\Draw\SharedTemplates::of($bodies, new \Taxmod\WordPress\Draw\EdgeDrawer(), $this->grosseKoerperAuslagern(...));
    }

    public function recordChooserForModule(string $name, int $node, int $parentField, int|array $labelField = 0, int $root = 0, array $exclude = [], array $unpickable = [], ?int $preselected = null, string $formId = '', bool $inline = false, string $pickUrl = '', bool $drag = false, array $suffix = [], array $preferred = [], array $rank = [], bool $rankable = false, bool $shared = false, string $chooses = '', array $rowActions = []): string
    {
        if ($node <= 0 || $this->editor->find($node) === null) {
            return '';
        }

        // Load time 11.12.: a page draws the same chooser once per row (Eingebucht: 100) — the tree is walked once.
        $walkKey = md5(serialize([$node, $parentField, $labelField, $root, $exclude, $suffix, $preferred, $rank]));
        $zeilen  = $this->walkedTrees[$walkKey] ?? null;

        if ($zeilen === null) {
            [$links, $worte] = $this->recordsAsTree($node, $parentField, $labelField);

            $eintraege = [];

            foreach ($links as $id => $parent) {
                $wort        = trim((string) ($worte[$id] ?? ''));
                $wort        = ($wort === '' ? '#' . $id : $wort) . (($suffix[$id] ?? '') === '' ? '' : ' ' . $suffix[$id]);
                $eintraege[] = new \Taxmod\Core\Model\RecordInTree($id, $parent, $wort, isset($rank[$id]) ? (int) $rank[$id] : null);
            }

            $zeilen = \Taxmod\Core\Service\RecordTree::walk($eintraege, $root > 0 ? $root : null, $exclude);
            $zeilen = $this->walkedTrees[$walkKey] = \Taxmod\Core\Service\RecordTree::preferredOnTop($zeilen, $preferred, __('Preferred', 'taxmod'));
        }

        // ⚠️ *Die Seite des Moduls gibt keine geteilten Vorlagen aus (D-866) — der Baum muss im Stück selbst stehen; es sei denn, das
        // Modul sagt `shared` und gibt die Vorlagen selbst aus ({@see self::moduleTemplates()}).*
        $baum = \Taxmod\WordPress\Draw\Markup::of($this->forModule($shared && ! $inline && $formId !== '')->recordChooser(
            $zeilen,
            $name,
            $preselected,
            [...$unpickable, \Taxmod\Core\Service\RecordTree::PREFERRED_GROUP],
            __('Nothing here can be chosen.', 'taxmod'),
            $this->localeFromRequest(),
            Level::Admin,
            $formId,
            $inline ? [] : ChooserRenderer::asDialog(),
            $chooses
        ));

        if (! $inline) {
            return $baum;
        }

        // ⚠️ *D-1090: der Modeller meldet nur, was geschah (Wahl, Ablage); was daraus wird, entscheidet das Modul.*
        return '<div class="taxmod-record-tree"'
            . ($pickUrl === '' ? '' : ' data-taxmod-pick="' . esc_attr($pickUrl) . '"')
            . ($drag ? ' data-taxmod-drag="1"' : '') . ($drag && $rankable ? ' data-taxmod-drag-order="1"' : '') . '>' . $baum . $this->treeRowActions($rowActions) . '</div>';
    }

    /**
     * F50 (Stefan 19.12.): the module's acts behind every row of an inline tree — drawn once as a template, the script puts a copy
     * behind each row with `__ID__` for its record.
     *
     * @param list<array{icon: string, label: string, url: string}> $actions
     */
    private function treeRowActions(array $actions): string
    {
        if ($actions === []) {
            return '';
        }

        return '<template class="taxmod-row-actions">' . implode('', array_map(
            static fn (array $act): string => ListPage::iconLink($act['icon'], $act['label'], $act['url']),
            $actions
        )) . '</template>';
    }

    /**
     * Ein Öffner des gemeinsamen Auswahlbaums: das Feld, in das die Wahl geht, und — wo einer ist — der Akt, der danach abschickt.
     *
     * @param list<int> $barred Knoten, die hier nicht gewählt werden können.
     * @param list<int> $open   Knoten, deren Ast beim Öffnen offen steht (der Einstiegsast, D-615).
     */
    private function pickOpener(
        string $field,
        string $formId,
        ?int $chosen,
        ?int $initial,
        array $barred,
        array $open,
        string $act,
        string $title,
        string $icon,
        string $label,
        ?Address $address = null,
    ): string {
        // ⚠️ *Der Öffner selbst ist an einer Stelle gebaut ({@see PickOpenerMarkup}) — der Kern braucht ihn ebenso für einen Verweis auf
        // einen ganzen Baum; mit einem Akt dahinter zeichnet ihn der gemeinsame Knopf samt verstecktem Abschicken (D-1574, D-1661).*
        $opener = new \Taxmod\Core\Description\PickOpener($field, $formId, $chosen, $initial, $barred, $open, $title, \Taxmod\Core\Description\Icon::named($icon, $label));

        return $act === ''
            ? PickOpenerMarkup::of($opener)
            : ControlMarkup::button(new Control('do', $act, $label, form: $formId, address: $address, picks: $opener));
    }

    /** @var list<int>|null Einmal je Seite ({@see barredTargets()}), nicht je Feldzeile. */
    private ?array $barredTargetsOnce = null;

    private function targetChoosersFor(array $relations, Node $selected): array
    {
        $aus = [];

        foreach ($relations as $relation) {
            if ($relation->fromNodeId !== $selected->id) {
                continue;
            }

            $ziel = $this->editor->find($relation->toNodeId);
            $ast  = $ziel === null ? null : $this->framework->branchOf($ziel);

            // ⚠️ **Ein Öffner des gemeinsamen Baums statt eines eigenen Dialogs je Zeile** ([D-815](../../../docs/NewConcept/90-decision-log.md)).
            // *Feld und Akt nennen das Formular der Feldzeile — sie stehen ausserhalb davon, in der Zielzelle; ohne das schickte der
            // Akt nichts (sein Befund, 2026-09-11). Die gesperrten Ziele sind für jede Zeile dieselben, also einmal gerechnet.*
            $aus[$relation->id] = $this->pickOpener(
                'retarget_' . $relation->id,
                \Taxmod\Core\Renderer\FieldRowRenderer::formFor($relation),
                $relation->toNodeId,
                null,
                $this->barredTargetsOnce ??= $this->barredTargets(),
                $ast === null ? [] : [$this->framework->rootOf($ast)->id],
                'retarget_field',
                __('Change what this field points at', 'taxmod'),
                'networking',
                __('Change type', 'taxmod'),
                Address::ofEdge($selected->id, $relation->id)
            );
        }

        return $aus;
    }

    /**
     * Welche Knoten kein Ziel sein können — Zweigwurzeln und alles ausserhalb eines Zweiges.
     *
     * @return list<int>
     */
    private function barredTargets(): array
    {
        $zeilen = $this->tree->rowsUnder($this->framework->root(), [$this->framework->trash()->id]);

        // ⚠️ **Ein Knoten *über* einer Astwurzel ist kein Ziel — der Rest schon**
        // ([D-678](../../../docs/NewConcept/90-decision-log.md)). *`Primitives` und die Wurzel selbst
        // spannen mehrere Äste; ein Feld dorthin hätte keine **eine** Speicherantwort. Über die
        // Abstammung gefragt und nicht über einen Namen, damit ein Behälter, den er morgen anlegt,
        // von selbst mitzählt.*
        $ueber = [];

        foreach (Branch::cases() as $ast) {
            foreach ($this->framework->rootOf($ast)->ancestorIds() as $id) {
                $ueber[$id] = true;
            }
        }

        $aus = [];

        foreach ($zeilen as $row) {
            $knoten = $row['node'];
            $ast    = $this->framework->branchOf($knoten);

            // ⚠️ **Hier stand «oder in gar keinem Ast», und der Halbsatz stand auf keinem Beschluss.**
            // *[D-238](../../../docs/NewConcept/90-decision-log.md) sagt: «Everything except the
            // branch root is selectable by default.» **Sein Befund, an `Combined` gemessen:** «ich
            // verstehe nicht warum wir noch einen ausschluss haben … combined zählt definitiv nicht
            // dazu». Vier Knoten von 127 waren gesperrt, alle im `Primitives`-Zweig, und `Address`
            // hatte längst eine Kante auf einen davon — der Ausschluss schützte vor nichts.*
            // ⚠️ **Die Wurzel `Model` ist wählbar** ([D-958](../../../docs/NewConcept/90-decision-log.md), F3a) — *als Ziel eines Verweises
            // heisst sie «jeder Satz unter Model». Eine Komposition dorthin weist der Kern ab, mit Grund.*
            if (isset($ueber[$knoten->id])
                || ($ast !== null && $ast !== Branch::Model && $knoten->id === $this->framework->rootOf($ast)->id)
            ) {
                $aus[] = $knoten->id;
            }
        }

        return $aus;
    }

    /**
     * Überschrift und Hinweis eines der zwei Blöcke.
     *
     * ⚠️ *An **einer** Stelle, weil die zwei Aufrufe sonst zwei Orte wären, an denen dasselbe über
     * dieselbe Tabelle gesagt wird — und der eine würde beim Ändern vergessen.*
     *
     * ⚠️ **Die Kantenart trennt die zwei Blöcke, keine Knotensorte** (TASK-076, [D-621](../../../docs/NewConcept/90-decision-log.md):
     * *«die Kante sagt, was etwas hier ist»*). *Die Zeilen werden oben schon an der Kante getrennt;
     * hier stand trotzdem `FieldType`, eine aus den Kanten **abgeleitete** Knotensorte, als zweite
     * Fassung derselben Auskunft. Die Überschrift fragt jetzt dasselbe wie die Zeilen.*
     *
     * @return array{0:string,1:string}
     */
    private function fieldBlockHeading(bool $istEinstellung): array
    {
        // ⚠️ *Der Satz über «Kind» und «own/inherited» gilt für beide Blöcke — es ist dieselbe Tabelle.*
        //
        // ⚠️ **Hier stand «‹Kind› is not a choice — it follows from where the target sits in the
        // tree», und der Satz war nie wahr** ([D-618](../../../docs/NewConcept/90-decision-log.md),
        // TASK-053). *Der Code legte `Renderer --converter--> Converter` als Aggregation an, obwohl
        // das Ziel im Einstellungsast liegt — es fiel nur seinem Blick auf. **Und `setting` konnte
        // gar nicht aus einem Ast folgen**, weil kein Ast sie hergibt. Sein Wort: «der benutzer legt
        // fest, automation machen wir später aber auch nur vielleicht».*
        $gemeinsam = __('«Kind» says what the relation is: composition, aggregation or setting. It is chosen when the field is added, not read off the tree. «own» means declared here; «inherited» means it belongs to a node further up and can only be changed there.', 'taxmod');

        if ($istEinstellung) {
            return [
                __('Settings', 'taxmod'),
                // ⚠️ *«der Autor» und nicht «hier stehen Einstellungen»: nach
                // [D-508](../../../docs/NewConcept/90-decision-log.md) ist der Unterschied genau, **wo
                // der Wert liegt** — im Datensatz oder am Modell.*
                __('The same thing, for values that belong to the model rather than to an entry — what used to be called settings.', 'taxmod') . ' ' . $gemeinsam,
            ];
        }

        return [
            __('Fields', 'taxmod'),
            __('What this node has, and what a person enters.', 'taxmod') . ' ' . $gemeinsam,
        ];
    }

    /**
     * @param list<array{node: Node, depth: int, hasChildren: bool, collapsed: bool, isFirst: bool, isLast: bool}> $rows
     */
    /**
     * The removed attributes, behind a disclosure — D-128's *show deleted*.
     *
     * ⚠️ **Hidden by default and one click away, because that is what [D-128](../../../docs/NewConcept/90-decision-log.md)
     * decided:** *a model full of ghost attributes is unreadable — one «show deleted» toggle away,
     * greyed, labelled «deleted with X», with a restore action.* The label names the **act** that
     * removed it, which is what `parked_by_group_id` carries ([D-371](../../../docs/NewConcept/90-decision-log.md)).
     */
    /** Ob die entfernten Felder gezeigt werden — erst dann werden sie gelesen ([D-820](../../../docs/NewConcept/90-decision-log.md)). */
    private const SHOW_REMOVED = 'taxmod_show_removed';

    /** Ob die Zeilen der geerbten Felder in der Feldtabelle stehen — sonst eine Zeile, die sie nachlädt ([D-871](../../../docs/NewConcept/90-decision-log.md)). */
    private const SHOW_INHERITED = 'taxmod_inherited';

    /** Der Akt, unter dem das Skript die Zeilen der geerbten Felder nachfordert ([D-871](../../../docs/NewConcept/90-decision-log.md)). */
    public const INHERITED_ACTION = 'taxmod_inherited_fields';

    /** `only`, während {@see self::handleInheritedFields()} nur die geerbten Zeilen zeichnet. */
    private ?string $geerbtModus = null;

    private function removedFields(Node $selected): string
    {
        // ⚠️ **Erst beim Öffnen gelesen, und dann ohne Zahl davor** ([D-820](../../../docs/NewConcept/90-decision-log.md)) — *sein Wort
        // «2 a and b». Das Öffnen ist ein Seitenaufruf mit einem Umstand in der Adresse, wie das Aufklappen einer Feldzeile (D-666).*
        if ($this->circumstance(self::SHOW_REMOVED) === null) {
            return '<p class="taxmod-removed-fields"><a href="' . esc_url($this->backTo($selected->id, [self::SHOW_REMOVED => '1'])) . '">'
                . esc_html__('Show removed fields', 'taxmod') . '</a></p>';
        }

        $parked = $this->editor->removedFieldsOf($selected->id);
        $zu     = '<a href="' . esc_url($this->backTo($selected->id, [self::SHOW_REMOVED => null])) . '">'
            . esc_html__('Hide removed fields', 'taxmod') . '</a>';

        if ($parked === []) {
            return '<p class="taxmod-removed-fields">' . esc_html__('No removed fields.', 'taxmod') . ' ' . $zu . '</p>';
        }

        $rows = '';

        foreach ($parked as $relation) {
            $rows .= '<div class="taxmod-removed-field-row">'
                . '<span class="taxmod-fill"><s>' . esc_html($relation->name) . '</s> '
                . '<span class="description">' . esc_html(sprintf(
                    /* translators: %d is the id of the act that removed it. */
                    __('removed by act #%d', 'taxmod'),
                    (int) $relation->parkedByGroup
                )) . '</span></span>'
                . $this->form(
                    $selected->id,
                    [['restore_field', esc_html__('Restore', 'taxmod'), __('Put it back', 'taxmod')]],
                    '<input type="hidden" name="relation" value="' . (int) $relation->id . '">'
                )
                . '</div>';
        }

        return '<details open class="taxmod-removed-fields"><summary class="taxmod-pointer">'
            . esc_html(sprintf(
                /* translators: %d is how many attributes were removed. */
                _n('%d removed field', '%d removed fields', count($parked), 'taxmod'),
                count($parked)
            ))
            . ' ' . $zu . '</summary>' . $rows . '</details>';
    }

    private function fieldForm(Node $selected): string
    {
        // ⚠️ **Der Zielbaum ist nicht die Ansicht, und das war ein Fehler.** *Diese Methode bekam
        // die Zeilen des Schirms — samt seinem **Faltzustand** — und baute daraus beides: die
        // Sperrliste und den Wähler. **Wer den Baum zuklappte, konnte kein Feld mehr anlegen**,
        // weil dann nur noch Zweigwurzeln und zweiglose Knoten sichtbar waren und die Bedingung
        // «alle gesperrt» zutraf. Der Eigentümer hat es gemeldet: «nach dem Speichern kann ich
        // keine Felder mehr eingeben, bis ich auf einem Knoten war, der schon Felder hatte» —
        // ein solcher Knoten klappt seinen Ast auf, und damit kam der Wähler zurück.*
        //
        // ⚠️ *Gemessen war es eindeutig: eingeklappt **8 Zeilen, 8 gesperrt**; aufgeklappt
        // **94 Zeilen, 16 gesperrt**. Was wählbar ist, ist eine Tatsache über das Modell und
        // nicht darüber, was jemand gerade aufgeklappt hat.*
        //
        // ⚠️ *Versteckte bleiben draussen — ein verstecktes Vorkommen ist kein Ziel — und die
        // Wurzel ebenso, denn sie ist ohnehin gesperrt.*
        // WICHTIG: Nur der Einstiegsast steht offen, alles andere zugeklappt -- auf sein Wort:
        // "aufgeklappt werden soll nur der einstiegs ast ... bekommt optionaler default knoten,
        // einstiegs ast und root knoten als parameter".
        //
        // WICHTIG: Das ersetzt eine Sortierung, die ich vorher gebaut hatte und die falsch war:
        // sie riss den Ast aus seinem Elternknoten und stellte ihn oben hin, wodurch der Dialog
        // eine andere Hierarchie zeigte als die Seitenansicht. Er hat es sofort gesehen.
        // WICHTIG: Der Rand rechnet den Klappzustand nicht mehr aus -- der Chooser traegt sein
        // eigenes Konzept (Wurzel, offener Ast, Vorauswahl). Sein Einwand: "ausserdem hast du
        // nicht das gemacht was besprochen war, wir haben ein Konzept fuer den Knoten-Chooser".
        // Die Zeilen werden hier nur noch geholt, um die unmoeglichen Ziele zu bestimmen.
        $rows = $this->tree->rowsUnder($this->framework->root(), [$this->framework->trash()->id]);
        // ⚠️ **The last flat `<select>` on this screen, and now it is a tree** ([D-395](../../../docs/NewConcept/90-decision-log.md)).
        // The owner: *the type selection in the attribute should be the tree chooser too.* It was the
        // same eighty entries with middle dots that the parent chooser had before — and worse here,
        // because a target may be any node in four branches, so the list was the whole model flattened.
        //
        // ⚠️ **An impossible target is barred rather than omitted**, the same way the move chooser does
        // it: a branch root cannot be a target ([D-238](../../../docs/NewConcept/90-decision-log.md)),
        // and neither can a node in no branch at all — but **leaving them out tears a hole in the
        // hierarchy**, because a child of an impossible target can be a perfectly good one. *The cell
        // draws such a row as text with no radio.*
        $barred = $this->barredTargets();

        if (count($barred) === count($rows)) {
            return '<p><em>'
                . esc_html__('Nothing to point at yet: put a node under Model, Compositions, Data Types or Constants first.', 'taxmod')
                . '</em></p>';
        }

        // ⚠️ *The dialog rather than the inline chooser, because that is the default
        // ([D-244](../../../docs/NewConcept/90-decision-log.md)) and because this sits inside a form
        // that already has a name field — a tree unfolding in place would push the button it belongs to
        // off the screen.*
        // ⚠️ **Ein Öffner des gemeinsamen Baums** ([D-815](../../../docs/NewConcept/90-decision-log.md)). *Eigener Feldname und nicht
        // `target`: «wohin geht dieser Knoten» und «worauf zeigt dieses Feld» sind zwei Fragen. Vorausgewählt bleibt der Text — sein
        // Wort «am besten noch text als knoten» —, und es gibt keinen Akt dahinter: gewählt wird hier, angelegt mit dem Knopf der
        // Zeile ("tree chooser ist ein standard dialog, sollte keine zusaetzliche Funktion haben").*
        $textId  = $this->types?->nodeId(SimpleType::Text);
        $chooser = $this->pickOpener(
            'field_target',
            '',
            $textId,
            $textId,
            $barred,
            // Der offene Ast: die einfachen Typen, weil sie am meisten gebraucht werden.
            [$this->framework->rootOf(Branch::DataTypes)->id],
            '',
            __('Choose what this field points at', 'taxmod'),
            'networking',
            __('Choose a target', 'taxmod')
        );

        // WICHTIG: Der Anlegen-Knopf steht in der Zeile, nicht im Dialog -- das dreht D-392 fuer
        // diesen Fall um, und zwar auf sein Wort. Die Begruendung dort war "zwei Knoepfe fuer
        // einen Akt"; hier sind es nicht zwei Knoepfe fuer einen Akt, sondern zwei Akte: waehlen
        // und anlegen. Was gewaehlt wurde, steht dazwischen sichtbar im gesperrten Feld.
        return $this->form(
            $selected->id,
            [],
            // WICHTIG: Ohne Namen wird der Knotenname benutzt -- TASK-026, auf sein Wort: "wenn
            // kein name eingegeben wird, wird der knoten name verwendet". Der Schalter steht
            // auf «Knotennamen benutzen», weil das der haeufigere Fall ist; er hat es so
            // entschieden. Das Feld ist deshalb auch nicht mehr Pflicht.
            // WICHTIG: Voreinstellung aus, nicht an -- auf sein Wort: "der Haken fuer use nodename
            // sollte Standard aus sein, passt besser". Das Namensfeld ist deshalb auch nicht mehr
            // gesperrt: der Schalter selbst entscheidet das per Skript ({@see admin.js}).
            '<label class="taxmod-usename">' . ListPage::field(InputKind::Tick, 'use_node_name', '1') . ' '
            . esc_html__('Use the node name', 'taxmod') . '</label>'
            . '<input type="text" name="name" placeholder="' . esc_attr__('Name of the field', 'taxmod') . '" class="taxmod-fill">'
            // WICHTIG: Erst das Anzeigefeld, dann der Baumknopf -- auf sein Wort: "tree knop bei
            // der erstellung von feldern rechts vom anzeige feld". Dieselbe Reihenfolge wie jetzt
            // bei bestehenden Feldern ({@see FieldRowRenderer::targetCell()}).
            . '<input type="text" class="taxmod-chosen taxmod-fill" readonly tabindex="-1"'
            . ' placeholder="' . esc_attr__('Nothing chosen yet', 'taxmod') . '">'
            . $chooser
            // ⚠️ **Die Art wird angegeben, nicht geraten** ([D-618](../../../docs/NewConcept/90-decision-log.md),
            // TASK-053). *Sein Wort: «der benutzer legt fest». **Sie stand vorher nirgends auf der
            // Seite** — der Akt las sie am Zielast ab, und die Tabelle behauptete darunter, das sei
            // keine Wahl. Seit [D-639](../../../docs/NewConcept/90-decision-log.md) sind es genau
            // drei Werte mit je einer Klasse, also drei Einträge und kein vierter.*
            //
            // ⚠️ **Vorbelegt mit «composition», und das ist eine Messung und keine Meinung:**
            // *gemessen am 2026-09-05 tragen **42** benannte Kanten `composition`, **12** `setting`,
            // **4** `aggregation`. Eine Vorbelegung, die auf dem Schirm steht, ist etwas anderes als
            // eine Ableitung, die niemand sieht — sie ist zu ändern, bevor der Knopf gedrückt wird.*
            // ⚠️ **Ein Wort je Eintrag, die Erklärung ans Fragezeichen** — *und das ist keine
            // Kosmetik, sondern sein Befund am 2026-09-06: «du machst wieder Sonderfälle. Ein
            // Select-Feld sollte immer gleich gerendert werden, nicht einmal so und einmal so …
            // das lässt darauf schliessen, dass du die Design-Regeln nicht befolgst.» **Er hat
            // recht:** die Satzart hatte ich eine Stunde vorher genau so gekürzt
            // ([D-661](../../../docs/NewConcept/90-decision-log.md)) und diese Liste dabei
            // übersehen — zwei Auswahlfelder auf einer Seite, zwei Macharten.*
            . \Taxmod\WordPress\Draw\SelectMarkup::of('relation_kind', [
                'composition' => __('composition', 'taxmod'),
                'aggregation' => __('aggregation', 'taxmod'),
                'setting'     => __('setting', 'taxmod'),
            ], 'composition', false)
            . HintMarkup::icon(
                __('composition — the target belongs to this node. aggregation — the target stands on its own. setting — a value the model carries, not an entry.', 'taxmod')
            )
            . ControlMarkup::button(new Control(
                'do',
                'add_field',
                __('Add field', 'taxmod'),
                '',
                true,
                false,
                'plus-alt2',
                '',
                // ⚠️ *Nicht mehr blau (D-861): «führend» war meine Einordnung, nicht seine — sein Wort: «gibts einen grund warum der button blau ist ?».*
                false,
                // *Wort und «+» (D-861) — sein Wort: «gleiche für add field».*
                iconWithLabel: true,
                address: Address::ofNode($selected->id)
            ))
        );
    }

    

    /**
     * What the node is called — **through the renderer**, and enterable.
     *
     * ⚠️ **The third hand-built panel to go** ([D-384](../../../docs/NewConcept/90-decision-log.md)),
     * after the attribute table and the settings panel. It printed `esc_html` into a table and had no
     * way to **enter** anything: every text went through a role-plus-locale form at the bottom, which
     * is the *select something at the bottom* the owner had already had removed once from the settings
     * side.
     *
     * ⚠️ **His layout, and each part of it earns its place:** the locale is chosen **once** at the top,
     * because a person works in a language and not in a language per field; the short roles share one
     * line because they hold words; `help` gets its own row because it holds a sentence *that doubles
     * as the tooltip and ends the chain* ([D-209](../../../docs/NewConcept/90-decision-log.md)); and a
     * blank line marks the seam, which is the one distinction this panel makes.
     *
     * ⚠️ **The texts go with the page now**, on the owner's word — *labels should be saved with the
     * page too.* So the panel names the settings form ({@see SettingsRenderer::formFor()}) instead of
     * drawing one, the same `form="…"` seam the page-head save button already uses
     * ([D-392](../../../docs/NewConcept/90-decision-log.md)) — **pointing the other way**: there a
     * button stands outside its form, here five fields do.
     *
     * ⚠️ **Only `label_locale` rides along, because the rest is already in that form.** *`action`,
     * `id`, `relation` and the nonce are the settings panel's hidden fields; sending them a second time
     * would put two `id` fields in one submission, where the last one silently wins.*
     *
     * ⚠️ *And the locale **must** ride along: it is chosen by a `GET` and lives in the URL, which a
     * `POST` to `admin-post.php` cannot see. Without the hidden field every page save would write the
     * right text against the neutral locale.*
     */
    private function labelsPanel(Node $selected): string
    {
        $locale   = $this->localeFromRequest();
        $pageForm = self::pageForm($selected);
        $stored = [];

        // ⚠️ *Die Maske hat einen **Knoten** offen — der Raum ist damit gesagt und nicht geraten
        // (Fassung 31, `INF-035`).*
        foreach ($this->labels->storedFor($selected->id, IdentitySpace::Node) as $label) {
            $stored[$label->role->value . "\0" . $label->locale] = $label->text;
        }

        $slots = [];

        foreach (SeededRole::cases() as $role) {
            if (self::nameBelongsToTheNodeField($role, $locale)) {
                continue;
            }

            $slots[] = new LabelSlot(
                $role->value,
                // ⚠️ What the chain answers — another locale, `help`, and in the end the node's own
                // name (D-020). It becomes the field's placeholder, so an empty box reads as *nothing
                // is stored here* rather than as *this has no name*.
                $this->labels->of($selected, $role, $locale),
                $stored[$role->value . "\0" . $locale] ?? null,
                self::LABEL_FIELD . '[' . $role->value . ']',
                // ⚠️ `help` is the long one, and that is read off the role rather than off a list of
                // names in this method — a sixth role lands somewhere sensible by itself (`CD-9`).
                $role === SeededRole::Help,
                // ⚠️ **Jede Rolle ist übersetzbar, seit [D-645](../../../docs/NewConcept/90-decision-log.md)
                // auch `symbol`.** *«Symbol wird sprachabhängig» — hier stand die Ausnahme, die es
                // sprachneutral zeichnete, samt dem Hinweis «the same in every language». Beides ist
                // fort, weil es nicht mehr stimmt.*
                true,
                ''
            );
        }

        $html = $this->heading(
            __('Labels', 'taxmod'),
            __('What this node is called, in the language chosen on the left. Leave a field empty and the grey text is what will be shown instead — in the end, the node\'s own name.', 'taxmod')
        );

        return $html . $this->nameRow($selected) . \Taxmod\WordPress\Draw\Markup::of($this->rendering->labelsPanelFor(
            $selected,
            $slots,
            // ⚠️ **Kein eigener Knopf mehr — der Eigentümer hat entschieden.** *Er stand hier eine
            // Fassung lang und war ein **Duplikat** des Kopf-Knopfes: seit die Texte im Seitenformular
            // liegen ([D-488](../../../docs/NewConcept/90-decision-log.md)), schickte er dasselbe ab
            // wie der Kopf. Auf die Frage «soll er weg» — «zu 1: ja».*
            //
            // ⚠️ *Warum er nicht einfach «nur Texte» behalten konnte, und das ist HTML und keine
            // Geschmacksfrage: **ein Feld gehört zu genau einem Formular**, `form="…"` überschreibt die
            // Verschachtelung. Ein Knopf, der ein anderes Formular abschickt, hätte die Einstellungen
            // daneben **stillschweigend weggeworfen**.*
            [],
            new Submission(admin_url('admin-post.php'), ['label_locale' => $locale, ...array_filter($this->circumstances())]),
            ['locale' => new Section(__('Locale', 'taxmod'), $this->localePicker($locale, $selected->id))],
            Purpose::Edit,
            $locale,
            Level::Admin,
            $pageForm
        ));
    }

    /**
     * The locale, switched without carrying anything along.
     *
     * ⚠️ **A `GET` and not a form of its own inside the panel**, because switching language is
     * **navigation**: it must not save half-typed entries, and the chosen locale then survives in the
     * URL the way the folded set does ([OQ-082](../../../docs/NewConcept/91-open-questions.md)).
     *
     * ⚠️ *The offered set is the neutral row plus whatever WordPress has installed — a boundary fact
     * (`CD-1`), which is why it is composed here and handed in as a finished control.*
     */
    private function localePicker(string $current, int $nodeId): string
    {
        // ⚠️ **One locale *is* the neutral one, rather than «neutral» being a choice of its own**
        // ([D-387](../../../docs/NewConcept/90-decision-log.md)). The owner: *neutral is probably too
        // much — we declare `en_US` as neutral in the admin config.* The empty `locale` column stays
        // exactly what it was — **a row that is valid everywhere** — but a person no longer picks it
        // as a language, because it is not one.
        //
        // ⚠️ *Which locale plays the part belongs on an installation screen that does not exist yet —
        // the same hole `developer` sits in ([OQ-039](../../../docs/NewConcept/91-open-questions.md)).
        // Until it does, the **site's own language** plays it, which is admin configuration in
        // WordPress's own terms and needs nothing invented.*
        $offered = [];

        foreach (get_available_languages() as $one) {
            $offered[$one] = $one;
        }

        // ⚠️ **«default» and not «everywhere», on the owner's word** — *everywhere is odd, default
        // would be nicer.* He is right: *everywhere* describes the **row**, which is stored without a
        // locale and therefore valid anywhere; a person choosing a language wants to know which one is
        // **the** one. *And he is right to be unsure it belongs in the list at all — see the working
        // list: once the admin page can declare it, this is a fact about the installation and the
        // picker can simply show the language.*
        // ⚠️ **The suffix is gone, on the owner's word** ([row 39](../../../docs/NewConcept/97-implementation-plan.md#the-working-list)):
        // *«default» is too wide, not fully readable — maybe just leave it out, we have the setting
        // now.* **The interesting half is his reason**: the neutral locale is moving off a WordPress
        // option onto the installation identity ([D-397](../../../docs/NewConcept/90-decision-log.md)),
        // so a select that announces which locale is *the* default repeats a fact that is about to
        // have its own screen. *A narrow control saying half a word is worse than one saying the
        // language, and the language is all a person is choosing here.*
        $offered[self::neutralLocale()] = self::neutralLocale();

        ksort($offered);


        // ⚠️ The screen works in `''` where the neutral locale was picked, so the option to
        // mark is the neutral one — otherwise the picker would show nothing selected on the
        // very language it is working in.
        $gewaehlteSprache = $current === '' ? self::neutralLocale() : $current;

        // ⚠️ **A bare `select` that navigates, and no form of its own** — because the owner wants it
        // on the same line as the short fields (*then we save space*), and those live **inside** the
        // entry form, where HTML forbids a second one. *It carries no `name`, so it submits nothing
        // when the entry form is saved: it is a control that moves, not a value that is written.*
        //
        // ⚠️ *The cost is honest and small: without scripting it does nothing, so the locale is
        // reachable only through the URL. The admin screen already depends on scripting for the
        // Dashicon glyphs and the fold state; a hidden submit button beside it would be a second way
        // to do one thing, which is what `R1` argues against everywhere else.*
        // ⚠️ *Über {@see backTo()} und nicht mit einer eigenen Adresse: die eigene liess den
        // Faltzustand fallen, und ein Sprachwechsel klappte den Baum zu — genau der Fall, den
        // [D-480](../../../docs/NewConcept/90-decision-log.md) beschreibt, an der letzten Stelle, die
        // ihre Adresse noch selbst baute.*
        $base = $this->backTo((int) $nodeId);

        // ⚠️ The address is built with a marker and the marker is replaced in the browser, so the
        // locale never has to be spliced into a URL by string arithmetic on either side.
        $pattern = esc_url_raw(add_query_arg('taxmod_locale', self::LOCALE_MARKER, $base));

        // *Das eine Auswahlfeld (D-380); ohne Namen, es schickt nichts.*
        return \Taxmod\WordPress\Draw\SelectMarkup::of('', array_map('strval', $offered), (string) $gewaehlteSprache, false, '', [
            'class'    => 'taxmod-locale taxmod-max-full-width',
            'onchange' => 'location.href=' . wp_json_encode($pattern) . '.replace(' . wp_json_encode(self::LOCALE_MARKER) . ',encodeURIComponent(this.value))',
        ]);
    }

    /**
     * Write every field of one record.
     *
     * ⚠️ **Nothing is guessed any more, and that is [D-350](../../../docs/NewConcept/90-decision-log.md)
     * closing.** The raw surface read a number as a number and everything else as text, which was
     * defensible only for as long as no renderer existed. Each attribute now has a **type**, and
     * the type reads its own characters back ({@see \Taxmod\Core\Model\SimpleType::valueFrom()}) —
     * refusing what cannot have been meant instead of storing a zero nobody typed.
     *
     * ⚠️ **Only submitted attributes are touched.** A hidden field is not in the form, and a
     * hidden field is not a cleared one.
     */
    /** D-1642: the key of a held part in the form that removes it with the save. */
    public const DROP_PART = '_drop';

    /**
     * Die Teile eines zusammengesetzten Feldes schreiben — **jeder ein eigener Satz, über seine Id angesprochen**
     * ([D-577](../../../docs/NewConcept/90-decision-log.md), D-758).
     *
     * ⚠️ **Löst den flachen Weg aus D-741 ab** — *sein Wort 2026-09-13: «mehrere Sätze sollten möglich sein, ein komplexer Typ
     * wird gruppiert gespeichert». Dort landeten die inneren Werte im Satz des Besitzers, und zwei Adressen hätten sich eine Kante
     * geteilt. `0` heisst «noch kein Teil» — er entsteht, sobald darin etwas steht.*
     *
     * @param array<int|string, mixed> $submittedByPart Teil-Id => (innere Kante => Wert oder Liste)
     */
    private function saveParts(int $holderId, int $relationId, array $submittedByPart): void
    {
        // ⚠️ *Eine Teil-Id aus der Maske ist Eingabe: geschrieben wird nur in einen Teil, den dieser Halter hält.*
        $gehalten = [];

        foreach ($this->data->valuesOf($holderId) as $zeile) {
            if ($zeile->relationId === $relationId && $zeile->value->reference !== null) {
                $gehalten[$zeile->value->reference] = true;
            }
        }

        // ⚠️ *A field taking one part already holds it when the holder is new (D-541) — «0» or a name then means that part, not a
        // second one, as {@see ModelAbilities::intoHeldParts()} says for the first level. Deeper down nothing did: an import writing
        // a purchase as a part of its order (D-1097) left the required price empty beside a second, filled one.*
        $einzeln = count($gehalten) === 1 && ! ($this->editor->relationById($relationId)?->multiplicity->allowsMany() ?? true)
            ? (int) array_key_first($gehalten)
            : 0;

        foreach ($submittedByPart as $rawPart => $inner) {
            $partId = absint($rawPart);

            if (! is_array($inner)) {
                continue;
            }

            if ($partId === 0 && $einzeln !== 0) {
                if ((string) $rawPart !== '0' && ! $this->holdsNothing($einzeln)) {
                    throw new \InvalidArgumentException(sprintf('Record %d already holds part %d with values; write it with part key "0" instead of "%s".', $holderId, $einzeln, (string) $rawPart));
                }

                $partId = $einzeln;
            } elseif ($partId === 0) {
                if (! $this->holdsSomething($this->withoutShownWhenEmpty($this->withoutPresetUnit($inner)))) {
                    $this->notWritten($holderId, $relationId, 0, $inner, 'only a preset unit, prefix or shown default was sent, so no new part was made');

                    continue;
                }

                $partId = $this->newRow($holderId, $relationId)->id;
            } elseif (! isset($gehalten[$partId])) {
                $this->notWritten($holderId, $relationId, $partId, $inner, 'this record does not hold that part');

                continue;
            }

            // D-1642: a part the form drops goes with the same save, one act — the demands a chip set back to its rule (D-1611).
            if (isset($inner[self::DROP_PART]) && isset($gehalten[$partId])) {
                $this->data->removeRecord($partId);

                continue;
            }

            // D-1692 (Earth profile 09.12.): a held part still empty, sent back with only the unit or currency the form presets beside an
            // empty number, stays as it was — the preset is no change (8 writes per empty price on every save of an order head).
            if (isset($gehalten[$partId]) && $this->holdsNothing($partId) && ! $this->holdsSomething($this->withoutShownWhenEmpty($this->withoutPresetUnit($inner)))) {
                $this->notWritten($holderId, $relationId, $partId, $inner, 'the part is empty and only a preset unit, prefix or shown default was sent; write the part record itself');

                continue;
            }

            foreach ($inner as $rawInner => $rawValue) {
                $innerId  = absint($rawInner);
                $relation = $innerId === 0 ? null : $this->editor->relationById($innerId);

                if ($relation === null) {
                    continue;
                }

                if (is_array($rawValue)) {
                    // ⚠️ *Auch in einer Teilzeile: mehrfache Werte unter `values` (D-842).*
                    if (isset($rawValue['values']) && is_array($rawValue['values'])) {
                        $this->saveValueRows($partId, $relation, $rawValue['values']);
                    } else {
                        $this->saveParts($partId, $innerId, $rawValue);
                    }

                    continue;
                }

                $characters = $this->typedFor($relation, (string) $rawValue);

                if ($characters === '') {
                    $this->data->clear($partId, $innerId);

                    continue;
                }

                // ⚠️ **Eine Satzauswahl ist ein Satzverweis, auch in einer Teilzeile** ([D-812](../../../docs/NewConcept/90-decision-log.md)) — *sein
                // Befund: «u1 is missing after that». Hier ging «Part» über seinen Typ `node_ref` und legte die Satznummer als Knotenverweis ab.*
                if ($relation->kind === RelationKind::Aggregation && ctype_digit($characters) && $this->rendering->referencesRecords($relation)) {
                    $this->data->put($partId, $innerId, TypedValue::ofRecordReference((int) $characters));

                    continue;
                }

                $type = $this->rendering->typesFor([$relation])[$innerId] ?? null;

                if ($type === null) {
                    throw NotYetStorable::thatFieldHasNoTypeYet($relation->name);
                }

                if ($this->savedAsSeveral($partId, $relation, $type, $characters)) {
                    continue;
                }

                $this->data->put($partId, $innerId, $type->valueFrom($characters));
            }
        }
    }

    /**
     * Ein Textfeld, das mehrere Werte tragen darf, schreibt jeden durch Komma getrennten Wert als eigene Zeile ([D-811](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Sein Befund: «add row does not work». Die Position «C1, C2» trug zwei Werte, die Maske zeigte einen, und `put()` verweigerte das
     * Feld — damit fiel jeder Akt der Stückliste, der zuerst speichert. Nur Text: eine Zahl mit Komma wäre eine andere Zahl.*
     *
     * @return bool Ob das Feld hier geschrieben wurde.
     */
    private function savedAsSeveral(int $recordId, Relation $relation, SimpleType $type, string $characters): bool
    {
        if ($type !== SimpleType::Text || ! $relation->multiplicity->allowsMany()) {
            return false;
        }

        $werte = array_values(array_filter(array_map('trim', explode(',', $characters)), static fn (string $wert): bool => $wert !== ''));
        $jetzt = array_values(array_map(
            static fn ($zeile): string => (string) $zeile->value->text,
            array_filter($this->data->valuesOf($recordId), static fn ($zeile): bool => $zeile->relationId === $relation->id)
        ));

        if ($werte === $jetzt) {
            return true;
        }

        if (count($werte) <= 1 && count($jetzt) <= 1) {
            return false;
        }

        $this->data->clear($recordId, $relation->id);

        foreach ($werte as $wert) {
            $this->data->appendValue($recordId, $relation->id, $type->valueFrom($wert));
        }

        return true;
    }

    /**
     * Ein Kind anlegen und ihm gleich seinen Renderer geben ([D-808](../../../docs/NewConcept/90-decision-log.md)) — aus seinem Typ, sonst
     * aus dem, was am Vater gilt.
     *
     * ⚠️ *Sein Wort: «every node has a renderer, it is defined by its type or by the type of the father node during creation». Kennt die
     * Klasse des Kindes `renderer` nicht, bleibt es beim Anlegen.*
     */
    private function createdChild(string $name, int $parentId): Node
    {
        return $this->createChild($name, $parentId, $this->requestedClass());
    }

    /**
     * Dasselbe Anlegen ohne Anfrage — die Abilities rufen es mit ihrer eigenen, geprüften Klasse ([D-911](../../../docs/NewConcept/90-decision-log.md)).
     *
     * @param class-string<\Taxmod\Core\Model\NodeClass\NodeClass>|null $klasse
     */
    public function createChild(string $name, int $parentId, ?string $klasse): Node
    {
        $kind = $this->editor->createNode($name, $parentId, $klasse);

        if ($this->attributes !== null && $this->attributes->knows($kind, 'renderer')) {
            $this->attributes->put($kind, 'renderer', $this->rendering->rendererForNewNode($kind, $this->editor->find($parentId)), null, true);
        }

        return $kind;
    }

    /**
     * Die Zeilen eines mehrfachen Feldes schreiben ([D-842](../../../docs/NewConcept/90-decision-log.md)) — je Zeile ein Wert, leere Zeilen
     * fallen weg, die Reihenfolge ist die der Maske.
     *
     * ⚠️ *Sein Wort: «ja bau das so, sonst kann man ja auch keine zeilen eingeben». Die Maske schickt `…[<Kante>][values][<Stelle>]`; ein
     * Satzverweis wird als Satzverweis gelesen (D-812), alles andere über den Typ. Geschrieben wird erst gelöscht, dann angehängt — so
     * bleibt die Reihenfolge, und «eindeutig» prüft jede Zeile ([D-838](../../../docs/NewConcept/90-decision-log.md)).*
     *
     * @param array<int|string, mixed> $zeilen
     */
    private function saveValueRows(int $recordId, Relation $relation, array $zeilen): void
    {
        $type  = $this->rendering->typesFor([$relation])[$relation->id] ?? null;
        $werte = [];

        foreach ($zeilen as $roh) {
            if (is_array($roh)) {
                continue;
            }

            $zeichen = self::typedText((string) $roh);

            if ($zeichen === '') {
                continue;
            }

            if ($relation->kind === RelationKind::Aggregation && ctype_digit($zeichen) && ($type === null || $this->rendering->referencesRecords($relation))) {
                $werte[] = TypedValue::ofRecordReference((int) $zeichen);

                continue;
            }

            if ($type === null) {
                throw NotYetStorable::thatFieldHasNoTypeYet($relation->name);
            }

            $werte[] = $type->valueFrom($zeichen);
        }

        $vorher = array_values(array_filter(
            $this->data->valuesOf($recordId),
            static fn ($zeile): bool => $zeile->relationId === $relation->id
        ));

        // ⚠️ *Ein Eingabefeld für einen ganzen Zeitpunkt schickt ein Jahr als ersten Januar zurück — derselbe Zeitpunkt behält die gemerkte
        // Genauigkeit, sonst machte jedes Speichern aus «1994» den 1. Januar 1994 (D-932).*
        foreach ($werte as $stelle => $wert) {
            $alt = $vorher[$stelle]->value ?? null;

            if ($wert->date !== null && $wert->precision === null && $alt?->precision !== null && $alt->date === $wert->date) {
                $werte[$stelle] = $alt;
            }
        }

        // *Nichts zu tun, wenn dieselben Werte in derselben Reihenfolge schon stehen — sonst schriebe jedes Speichern die Zeilen neu.*
        $gleich = count($vorher) === count($werte);

        foreach ($werte as $stelle => $wert) {
            $gleich = $gleich && ($vorher[$stelle]->value->equals($wert));
        }

        if ($gleich) {
            return;
        }

        $this->data->clear($recordId, $relation->id);

        foreach ($werte as $wert) {
            $this->data->appendValue($recordId, $relation->id, $wert);
        }
    }

    /**
     * Ein neuer Teil ohne eigene Eingabe bleibt leer, auch wenn seine Einheit schon gewählt dasteht.
     *
     * ⚠️ *Eine Pflicht-Einheit bietet kein «—» an (D-931) und wird darum immer mitgeschickt — ohne diesen Abzug
     * legte jedes Speichern eines Kaufs ohne Preis einen Teil «€» an.*
     *
     * @param array<int|string, mixed> $inner
     * @return array<int|string, mixed>
     */
    /**
     * 22.12. (act 3a, RXEF025): what a save left out on purpose (D-1692: a form's preset unit beside an empty number is no change) —
     * an ability answered «applied» for it and wrote nothing. Only what was sent counts; an empty submission is no loss.
     *
     * @param array<int|string, mixed> $inner
     */
    private function notWritten(int $holderId, int $relationId, int $partId, array $inner, string $reason): void
    {
        if (array_filter($inner, static fn (mixed $v): bool => is_array($v) ? $v !== [] : trim((string) $v) !== '') === []) {
            return;
        }

        $this->unwritten[] = ['record' => $holderId, 'field' => $relationId, 'part' => $partId, 'reason' => $reason];
    }

    /** @return list<array{record: int, field: int, part: int, reason: string}> what the saves since the last call left out, then forgotten */
    public function takeUnwritten(): array
    {
        [$out, $this->unwritten] = [$this->unwritten, []];

        return $out;
    }

    private function withoutPresetUnit(array $inner): array
    {
        $einheiten = $this->framework->anchor(\Taxmod\Core\Model\NodeClass\Anchor::Units);
        // D-1389: a prefix alone is no value either — the form may show a preset one beside an empty number.
        $praefixe  = $this->framework->anchor(\Taxmod\Core\Model\NodeClass\Anchor::Prefixes);

        return $einheiten === null ? $inner : array_filter($inner, function (mixed $wert, int|string $kante) use ($einheiten, $praefixe): bool {
            $relation = absint($kante) === 0 ? null : $this->editor->relationById(absint($kante));

            if ($relation !== null && $praefixe !== null && $relation->toNodeId === $praefixe->id) {
                return false;
            }

            return $relation === null || $relation->toNodeId !== $einheiten->id || ! $relation->multiplicity->requiresOne();
        }, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Without the values a form shows in a field it cannot leave empty — a filter row's «gleich» alone is no new row (Stefan 21.11.).
     *
     * @param array<int|string, mixed> $inner
     * @return array<int|string, mixed>
     */
    private function withoutShownWhenEmpty(array $inner): array
    {
        $relations = array_values(array_filter(array_map(fn (int|string $kante): ?\Taxmod\Core\Model\Relation => absint($kante) === 0 ? null : $this->editor->relationById(absint($kante)), array_keys($inner))));
        $shown     = $relations === [] ? [] : $this->rendering->shownWhenEmpty($relations);

        return array_filter($inner, static fn (mixed $wert, int|string $kante): bool => ! (isset($shown[absint($kante)]) && is_string($wert) && trim(wp_unslash($wert)) === $shown[absint($kante)]), ARRAY_FILTER_USE_BOTH);
    }

    /** Whether a held part is still empty — the one its holder's multiplicity made, not yet written. */
    private function holdsNothing(int $partId): bool
    {
        foreach ($this->data->valuesOf($partId) as $row) {
            if (! $row->value->isNothing()) {
                return false;
            }
        }

        return true;
    }

    /** How many input variables a request carried — each leaf counts once, as PHP counts them against max_input_vars. */
    private static function inputCount(array $input): int
    {
        $count = 0;

        foreach ($input as $value) {
            $count += is_array($value) ? max(1, self::inputCount($value)) : 1;
        }

        return $count;
    }

    /** Ob in einer geschickten Liste irgendwo ein Zeichen steht — ein leerer neuer Teil wird nicht angelegt. */
    private function holdsSomething(array $submitted): bool
    {
        foreach ($submitted as $schluessel => $wert) {
            if (is_array($wert) && (string) $schluessel === 'values') {
                if ($this->holdsSomething($wert)) {
                    return true;
                }

                continue;
            }

            // ⚠️ Stefan 12.12. (Kabelende 134372, auch 88103): a nested part (Polzahl) sent only its preset unit, counted as input, and an
            // empty Kabelende was made whose inner part was then rightly skipped. Inner levels drop the presets as the first one does.
            if (is_array($wert) ? $this->holdsSomething($this->withoutShownWhenEmpty($this->withoutPresetUnit($wert))) : trim((string) $wert) !== '') {
                return true;
            }
        }

        return false;
    }

    /** Speichern, dann eine Zeile an ein mehrfaches Teilfeld hängen (D-758) — der Knopf nennt `do[<Halter>-<Kante>]`. */
    private function addedPart(int $nodeId): void
    {
        $this->saveRecord($nodeId);

        [$halter, $kante] = array_map(absint(...), explode('-', $this->actKey()) + [0, 0]);

        if ($halter !== 0 && $kante !== 0) {
            $this->newRow($halter, $kante);
        }
    }

    /**
     * Eine neue Zeile an einem mehrfachen Feld: an einer Komposition ein Teil, an einer Verweisliste ein eigener Satz am Ziel, auf den
     * der Halter verweist ([D-937](../../../docs/NewConcept/90-decision-log.md), [D-498](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Dieselbe Unterscheidung wie beim Zurücklesen eines Satzverweises in {@see self::saveParts()}: die Art der Kante. Geprüft wird
     * im Kern — {@see DataEntry::createPart()} weist eine Aggregation ab, {@see DataEntry::createReferencedRecord()} eine Komposition.*
     */
    private function newRow(int $holderId, int $relationId): \Taxmod\Core\Model\NodeRecord
    {
        return $this->editor->relationById($relationId)?->kind === RelationKind::Aggregation
            ? $this->data->createReferencedRecord($holderId, $relationId)
            : $this->data->createPart($holderId, $relationId);
    }

    /**
     * Speichern, dann einen Satz aus einer Verweisliste nehmen (D-937) — der Knopf nennt `do[<Halter>-<Kante>-<Satz>]`.
     *
     * ⚠️ **Nur der Verweis geht, der Satz bleibt** — *eine Aggregation besitzt nicht ([D-498](../../../docs/NewConcept/90-decision-log.md)).
     * Halter, Kante und Satz sind Eingabe: der Kern nimmt nur eine Zeile weg, die es an diesem Halter auf dieser Kante gibt. Der Halter
     * muss der gespeicherte Satz sein — eine Verweisliste wird nur auf der ersten Stufe als Tabelle gezeichnet.*
     */
    private function unlinkedPart(int $nodeId): void
    {
        $this->saveRecord($nodeId);

        [$halter, $kante, $satz] = array_map(absint(...), explode('-', $this->actKey()) + [0, 0, 0]);
        $gespeichert             = isset($_POST['node_record_id']) ? absint($_POST['node_record_id']) : 0;

        if ($halter !== 0 && $kante !== 0 && $satz !== 0 && $halter === $gespeichert) {
            $this->data->unlinkReferencedRecord($halter, $kante, $satz);
        }
    }

    /**
     * Speichern, dann je gewähltem Satz eine Zeile anlegen, deren Wahlfeld auf ihn zeigt ([D-806](../../../docs/NewConcept/90-decision-log.md)) —
     * der Knopf nennt `do[<Halter>-<Kante>]`, die Haken `taxmod_multi[<Halter>-<Kante>][]`.
     *
     * ⚠️ *Sein Wort: «i select multiple parts and for each part a item is created». Das Wahlfeld wird nicht geglaubt, sondern nachgeschlagen
     * (`pick_field` an der Kante, `CD-5`); ohne es geschieht nichts. Die übrigen Felder der neuen Zeilen bleiben leer.*
     */
    private function addedParts(int $nodeId): void
    {
        $this->saveRecord($nodeId);

        $schluessel       = $this->actKey();
        [$halter, $kante] = array_map(absint(...), explode('-', $schluessel) + [0, 0]);
        $roh              = $_POST['taxmod_multi'][$schluessel] ?? [];
        $saetze           = is_array($roh) ? array_values(array_unique(array_filter(array_map(absint(...), wp_unslash($roh))))) : [];
        $relation         = $kante === 0 ? null : $this->editor->relationById($kante);
        $wahlFeld         = $relation === null ? null : $this->rendering->pickFieldOf($relation);

        if ($halter === 0 || $wahlFeld === null) {
            return;
        }

        foreach ($saetze as $satz) {
            $teil = $this->data->createPart($halter, $kante);
            $this->data->put($teil->id, $wahlFeld->id, \Taxmod\Core\Model\TypedValue::ofRecordReference($satz));
        }
    }

    /** Speichern, dann eine Teil-Zeile entfernen (D-758) — umkehrbar, der Verweis geht mit ({@see DataEntry::removeRecord()}). */
    private function removedPart(int $nodeId): void
    {
        $this->saveRecord($nodeId);

        $teil = absint($this->actKey());

        if ($teil !== 0 && isset($this->data->holdersOf([$teil])[$teil])) {
            $this->data->removeRecord($teil);
        }
    }

    /**
     * Speichern, dann unter dieser Teilzeile eine gleicher Art einfügen ([D-830](../../../docs/NewConcept/90-decision-log.md)) — der Knopf
     * nennt `do[<Teil>]`. *Halter und Kante werden nicht geglaubt, sondern nachgeschlagen: ein Teil, den niemand hält, fügt nichts ein.*
     */
    private function insertedPart(int $nodeId): void
    {
        $this->saveRecord($nodeId);

        $teil   = absint($this->actKey());
        $halter = $teil === 0 ? null : ($this->data->holdersOf([$teil])[$teil] ?? null);

        if ($halter !== null) {
            $this->data->createPartAfter($halter->recordId, $halter->relationId, $teil);
        }
    }

    /** Der Schlüssel, den ein Knopf in `do[<Schlüssel>]` nennt — leer, wo `do` ein Wort ist. */
    private function actKey(): string
    {
        $raw = $_POST['do'] ?? '';

        return is_array($raw) ? sanitize_text_field(wp_unslash((string) array_key_first($raw))) : '';
    }

    /**
     * Die Zelle für den eigenen Wert eines Satzes — leer, wo der Knoten keinen eigenen Typ hat.
     *
     * ⚠️ *Ein Feld, kein `<code>`: er soll den Wert **ändern** können, nicht nur lesen. Es trägt
     * das Formular seiner Zeile über `form="…"`, weil eine Tabellenzelle kein `<form>` umschliessen
     * darf — dieselbe Regel, die schon zweimal Bedienelemente stumm gemacht hat.*
     *
     * @return array<string, string>
     */
    private function ownValueCell(Node $node, NodeRecord $record, array $werte): array
    {
        // ⚠️ *Aus den schon gelesenen Werten des Satzes und nicht je Zeile nachgefragt ([D-814](../../../docs/NewConcept/90-decision-log.md)) —
        // dieselbe Auswahl wie `DataEntry::ownValueOf()`: die erste Zeile ohne Kante in der gewählten Sprache.*
        $eigener = null;

        foreach ($werte as $zeile) {
            if ($zeile->relationId === 0 && $zeile->locale === $this->localeFromRequest()) {
                $eigener = $zeile->value;

                break;
            }
        }

        $feld = $this->rendering->valueOfType(
            $node,
            Purpose::Edit,
            $eigener,
            $this->localeFromRequest(),
            fieldName: self::OWN_VALUE_FIELD,
            formId: 'taxmod-record-' . $record->id
        );

        if ($feld === null) {
            return [];
        }

        return [__('Value', 'taxmod') => \Taxmod\WordPress\Draw\Markup::of($feld)];
    }

    /**
     * Was im Vorschaufeld steht, als Beispielsatz festhalten.
     *
     * ⚠️ **Sein Vorschlag** ([D-679](../../../docs/NewConcept/90-decision-log.md)): *«was mir da
     * einfällt wir könnten bei der preview eingabe einen button hinzufügen add as example».*
     *
     * ⚠️ **Und es ist der Weg, der bei `datetime` fehlte** (`INF-067`): *der Satzblock zeichnet ein
     * Feld je erklärter Kante, und ein einfacher Datentyp hat keine. **Der Satz entstand und blieb
     * leer.** Hier steht der Wert in einer Wertzeile mit `relation_id = 0` — dem Fach, das
     * [D-673](../../../docs/NewConcept/90-decision-log.md) dafür geöffnet hat.*
     *
     * ⚠️ *Ein leeres Feld legt **keinen** Satz an. Ein Beispiel ohne Beispiel wäre eine leere Zeile,
     * die aussieht, als hätte jemand etwas gesagt.*
     */
    private function addExample(int $nodeId): string
    {
        $node = $this->editor->find($nodeId)
            ?? throw new \InvalidArgumentException('Keinen solchen Knoten.');

        $characters = isset($_POST[self::OWN_VALUE_FIELD])
            ? self::typedText((string) $_POST[self::OWN_VALUE_FIELD])
            : '';

        if ($characters === '') {
            return __('Nothing in the field — no example was kept.', 'taxmod');
        }

        $type = $this->rendering->typeOfNode($node);

        if ($type === null) {
            throw NotYetStorable::thatFieldHasNoTypeYet($node->name);
        }

        // ⚠️ **Durch denselben Wandler wie ein Feldwert** — *ein Feld, das `XII` zeichnet und `XII`
        // als Text speichert, hat seinen Wert verloren ([R36](../../../docs/NewConcept/30-renderer.md)).
        // Der Kern beantwortet das für einen **Knoten** genauso wie für eine Kante.*
        $value  = $this->rendering->valueOfNodeFrom($node, $characters) ?? $type->valueFrom($characters);
        $record = $this->data->create($nodeId, RecordType::Example);

        $this->data->putOwnValue($record->id, $value, $this->localeFromRequest());

        return __('Kept as an example.', 'taxmod');
    }

    /**
     * Einen Akt ganz schreiben oder gar nicht.
     *
     * ⚠️ *Gemessen am 2026-10-28 an Satz 45930: ein abgewiesener Wert mitten im Satz (Toleranz «+20») liess stehen, was davor
     * geschrieben war, und verlor alles danach — der Satz zeigte «-20 %» und keine Kapazität. Ein Satz ist eine Eingabe; er kommt
     * als Ganzes an oder die Meldung sagt, warum nicht. Unter der Klammer der Wächter ist schon eine Transaktion offen, darum ein
     * Sicherungspunkt — {@see Transaction}.*
     *
     * @return mixed was der Akt zurückgibt — die Akte des Bildschirms geben Verschiedenes zurück (`CD-4`).
     */
    private function savedWhole(callable $act): mixed
    {
        return Transaction::whole('taxmod_save_record', $act);
    }

    private function saveRecord(int $nodeId): void
    {
        // PHP drops every input past max_input_vars without a word; a list field cut there would be saved shorter (Earth 11.12.: order form 5011 fields, live limit 4000).
        $limit = (int) ini_get('max_input_vars');

        if ($limit > 0 && self::inputCount($_POST) >= $limit) {
            throw new \Taxmod\Core\Exception\RefusedByValidators(sprintf(
                /* translators: %d: the server's max_input_vars. */
                __('Not saved — the form sends more fields than the server accepts (max_input_vars %d); nothing was written. Reload the page and save again; if this repeats, raise max_input_vars in the PHP settings of the server.', 'taxmod'),
                $limit
            ), []);
        }

        $recordId  = isset($_POST['node_record_id']) ? absint($_POST['node_record_id']) : 0;
        $submitted = isset($_POST[self::VALUE_FIELD]) && is_array($_POST[self::VALUE_FIELD])
            ? $_POST[self::VALUE_FIELD]
            : [];

        // ⚠️ **Der Datensatzblock schickt seine Felder unter der Satz-Id, und dieser Leser hat die
        // erste Ebene fuer die Kante gehalten.** *Gemessen am 2026-09-06, auf seinen Befund: «einen
        // neuen Datensatz anlegen funktioniert, aber keine Werte». Die Zeile zeichnet mit dem
        // Praefix `taxmod_value[<Satz-Id>]` ({@see \Taxmod\Core\Service\Rendering::recordsAsTable()}),
        // also kommt `taxmod_value[4756][75475]` an. **Hier stand `foreach ($submitted as
        // $rawRelation => …)`** — das las `4756` als Kanten-Id, fand dazu keine Kante des Knotens
        // und uebersprang **jeden** Wert. Anlegen ging, weil das ein anderer Akt ist; schreiben nie.*
        //
        // ⚠️ *Beide Formen werden gelesen: die geschachtelte, die der Block schickt, und die flache,
        // falls ein anderer Aufrufer sie noch benutzt. **Die geschachtelte gewinnt**, weil sie sagt,
        // zu welchem Satz die Werte gehoeren — und der Satz steht ohnehin schon in `node_record_id`.*
        if ($recordId !== 0 && isset($submitted[$recordId]) && is_array($submitted[$recordId])) {
            $submitted = $submitted[$recordId];
        }

        // D-1334: a field a module claimed is changed only through its dialog — a stale or forged form value is dropped here.
        $submitted = array_diff_key($submitted, $this->claimedFields($recordId, $nodeId));

        // ⚠️ Stefan 12.12., Material 46990 (twice): «Verdrahtung» was emptied by a save that never touched it — the form still held the
        // state from before somebody else set it. A plain field the form says it did not change (admin.js `taxmod_changed[]`) is not
        // written; lists and parts go as before. A form that sends no list is written whole, as before.
        $submitted = $this->withoutUntouchedPlainFields($submitted, $recordId);

        $this->writeRecord(
            $nodeId,
            $recordId,
            $submitted,
            RecordType::tryFrom(isset($_POST['record_type']) ? sanitize_key(wp_unslash((string) $_POST['record_type'])) : ''),
            isset($_POST[self::OWN_VALUE_FIELD]) ? (string) $_POST[self::OWN_VALUE_FIELD] : null,
            $this->localeFromRequest()
        );
    }

    /**
     * Die Werte eines Satzes schreiben, wie die Maske sie schickt — für die Maske und für die Abilities ([D-911](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Eingaben in der Form der Anfrage, also **mit Schrägstrichen** wie `$_POST`: die Leser hier drin nehmen sie mit
     * `wp_unslash()` ab. Ein anderer Aufrufer reicht `wp_slash()` seiner Werte, statt einen zweiten Leser zu bekommen.*
     *
     * @param array<int|string, mixed> $submitted Kanten-Id → Zeichen, `['values' => [...]]` oder Teile.
     */
    public function writeRecord(int $nodeId, int $recordId, array $submitted, ?RecordType $gewaehlteArt, ?string $ownValue, string $locale): void
    {
        // ⚠️ **Die Art wird an der Zeile umgestellt** — *sein Wort: «default / user / example muss
        // einstellbar sein.»* *Sie kommt mit demselben Speichern wie die Werte: eine Handlung, eine
        // Aenderungsgruppe ([D-348](../../../docs/NewConcept/90-decision-log.md)) — der Akt ist
        // draussen schon geoeffnet.*
        //
        // ⚠️ **`tryFrom` und nicht `fromStorage()`, und der Unterschied ist der ganze Schutz:**
        // *`fromStorage()` antwortet auf eine fehlende Angabe mit `user`. **Ein alter Reiter ohne die
        // Auswahl haette damit jeden `default`-Satz beim Speichern still zu einer Benutzereingabe
        // gemacht** — und nach [D-654](../../../docs/NewConcept/90-decision-log.md) waere das keine
        // Beschriftung, sondern der Wegfall einer Vorbelegung. **Keine Angabe heisst hier: nichts
        // umstellen.***
        // ⚠️ **Erst prüfen, dann schreiben** ([D-760](../../../docs/NewConcept/90-decision-log.md), Zeile 8): *die Validatoren jeder
        // Stelle sehen jeden geschickten Wert, bevor irgendetwas dieses Satzes geschrieben wird — auch die Art und der eigene
        // Wert. Eine Beschwerde, und nichts wird gespeichert; alle Beschwerden stehen in der Meldung.*
        $attributes = [];

        foreach ($this->editor->fieldsOf($nodeId) as $relation) {
            $attributes[$relation->id] = $relation;
        }

        $types   = $this->rendering->typesFor(array_values($attributes));
        $typedIn = [];

        foreach ($submitted as $rawRelation => $rawValue) {
            $relationId = absint($rawRelation);

            if (isset($attributes[$relationId]) && ! is_array($rawValue)) {
                $typedIn[$relationId] = $this->typedFor($attributes[$relationId], (string) $rawValue);
            }
        }

        $values = $this->rendering->valuesFrom(
            array_values($attributes),
            array_filter($typedIn, static fn (string $one): bool => $one !== '')
        );

        $beschwerden = [];
        $gesammelt   = [];
        $gemeldet    = [];

        foreach ($typedIn as $relationId => $characters) {
            $type = $types[$relationId] ?? null;

            if ($characters === '' || $type === null) {
                continue;
            }

            foreach ($this->rendering->complaintsFor($attributes[$relationId], $values[$relationId] ?? $type->valueFrom($characters)) as $complaint) {
                // *Jede Beschwerde behält ihre Stelle, jetzt mit dem Satz (Plan Schritt 5, D-632).*
                $mitStelle = $complaint->address !== null && $recordId > 0 ? $complaint->at($complaint->address->withRecord($recordId)) : $complaint;

                // D-1554: a range error is saved and reported, only a form error refuses.
                if (self::onlyReported($complaint)) {
                    $gemeldet[] = $mitStelle;

                    continue;
                }

                $beschwerden[] = $attributes[$relationId]->name . ': ' . $this->complaintText($complaint);
                $gesammelt[]   = $mitStelle;
            }
        }

        // ⚠️ **Auch die Zeilen eines mehrfachen Feldes und die Felder eines Teils** (konzept.md §8 M-e, Stefan 2026-11-21: «Fehler sofort
        // sehen statt später»). *Gemessen am Code: der Lauf oben sah nur einfache Werte; `{values: [...]}` und Teile gingen an jedem
        // Prüfer vorbei in {@see saveValueRows()} und {@see saveParts()} und wurden still gespeichert.*
        $verschachtelt = $this->nestedValuesToCheck($attributes, $submitted);
        $innenFelder   = [];

        foreach ($verschachtelt as [$relation]) {
            $innenFelder[$relation->id] = $relation;
        }

        $innenTypen    = $this->rendering->typesFor(array_values($innenFelder));

        foreach ($verschachtelt as [$relation, $characters]) {
            $type = $innenTypen[$relation->id] ?? null;

            if ($type === null) {
                continue;
            }

            $wert = $this->rendering->valuesFrom([$relation], [$relation->id => $characters])[$relation->id] ?? $type->valueFrom($characters);

            foreach ($this->rendering->complaintsFor($relation, $wert) as $complaint) {
                $mitStelle = $complaint->address !== null && $recordId > 0 ? $complaint->at($complaint->address->withRecord($recordId)) : $complaint;

                if (self::onlyReported($complaint)) {
                    $gemeldet[] = $mitStelle;

                    continue;
                }

                $beschwerden[] = $relation->name . ': ' . $this->complaintText($complaint);
                $gesammelt[]   = $mitStelle;
            }
        }

        // ⚠️ **Auswahl aus Feld** ([D-1520](../../../docs/NewConcept/90-decision-log.md)): *gewählt werden darf nur, was das Quellfeld
        // desselben Satzes trägt — nach diesem Speichern, also das geschickte Quellfeld, sonst das gespeicherte.*
        $quellen   = $this->rendering->choiceSourcesOf(array_values($attributes));
        $gespeichert = null;

        foreach ($quellen as $relationId => $quelle) {
            if (! array_key_exists($relationId, $submitted)) {
                continue;
            }

            $gewaehlt = self::recordIdsIn($submitted[$relationId]);

            if ($gewaehlt === []) {
                continue;
            }

            if (array_key_exists($quelle, $submitted)) {
                $erlaubt = self::recordIdsIn($submitted[$quelle]);
            } else {
                $gespeichert ??= $recordId === 0 ? [] : $this->data->valuesOf($recordId);
                $erlaubt       = [];

                foreach ($gespeichert as $zeile) {
                    if ($zeile->relationId === $quelle && $zeile->value->reference !== null) {
                        $erlaubt[] = (int) $zeile->value->reference;
                    }
                }
            }

            foreach (\Taxmod\Core\Addon\ChoiceFromFieldAddon::complaintsAbout($gewaehlt, $erlaubt) as $complaint) {
                $quellName     = isset($attributes[$quelle]) ? $attributes[$quelle]->name : '#' . $quelle;
                $beschwerden[] = $attributes[$relationId]->name . ': ' . str_replace('{field}', $quellName, $this->complaintText($complaint));
                $gesammelt[]   = $complaint->at(\Taxmod\Core\Event\Address::ofEdge($attributes[$relationId]->fromNodeId, $relationId));
            }
        }

        if ($beschwerden !== []) {
            throw new \Taxmod\Core\Exception\RefusedByValidators(sprintf('Not saved — %s.', implode('; ', $beschwerden)), $gesammelt);
        }

        if ($recordId !== 0 && $gewaehlteArt !== null) {
            $this->data->retypeRecord($recordId, $gewaehlteArt);
        }

        // ⚠️ **Der eigene Wert des Knotens wird mit derselben Zeile geschrieben**
        // ([D-673](../../../docs/NewConcept/90-decision-log.md)). *Er steht in der Vorspalte, nicht
        // zwischen den Feldern, weil er keines ist — aber er gehört demselben Formular, also
        // demselben Speichern und derselben Änderungsgruppe.*
        //
        // ⚠️ *Ein leeres Feld heisst hier **nicht beantwortet** und nimmt die Zeile weg, genau wie
        // bei einem Feld weiter unten — sonst gäbe es keinen Weg, einen Wert wieder loszuwerden.*
        if ($recordId !== 0 && $ownValue !== null) {
            $eigene = self::typedText($ownValue);
            $node   = $this->editor->find($nodeId);

            if ($node !== null) {
                if ($eigene === '') {
                    $this->data->clearOwnValue($recordId, $locale);
                } else {
                    $wert = $this->rendering->valueOfNodeFrom($node, $eigene);

                    if ($wert !== null) {
                        $this->data->putOwnValue($recordId, $wert, $locale);
                    }
                }
            }
        }

        // ⚠️ *Hier stand «nichts geschickt, nichts zu tun». Seit D-755 stimmt das nicht mehr: ein Weg-Feld wird bei jedem
        // Speichern gerechnet und geschrieben, auch wenn die Maske sonst nichts schickt — ein Satz, dessen einziges Feld
        // ein Weg ist, wäre sonst nie zu speichern.*
        // ⚠️ *Felder, Typen und Werte stehen seit der Vorprüfung oben — einmal gelesen, zweimal gebraucht.*

        foreach ($submitted as $rawRelation => $rawValue) {
            $relationId = absint($rawRelation);
            $relation   = $attributes[$relationId] ?? null;

            // ⚠️ **Ein Teil schickt seine Felder als Liste** ([D-741](../../../docs/NewConcept/90-decision-log.md)) — *sein Befund an
            // `Organisation`: «die daten für adresse werden nicht gespeichert oder nicht angezeigt». Der Satz zeichnet
            // `taxmod_value[<Satz>][<aussen>][<innen>]`, und dieser Leser machte aus der Liste das Wort «Array».*
            if ($relation !== null && is_array($rawValue)) {
                // ⚠️ *Die Zeilen eines mehrfachen Feldes kommen unter `values` (D-842); alles andere sind Teile mit eigenen Sätzen (D-741).*
                if (isset($rawValue['values']) && is_array($rawValue['values'])) {
                    $this->saveValueRows($recordId, $relation, $rawValue['values']);
                } else {
                    $this->saveParts($recordId, $relationId, $rawValue);
                }

                continue;
            }

            if ($relation === null) {
                // An relation id from a form is input. DataEntry refuses it as well; refusing twice
                // costs nothing and this one keeps a stale form from reaching the core at all.
                continue;
            }

            $characters = $this->typedFor($relation, (string) $rawValue);

            if ($characters === '') {
                // Empty means unanswered — the row goes, which is a third state beside a value
                // and an explicit nothing.
                $this->data->clear($recordId, $relationId);

                continue;
            }

            $type = $types[$relationId] ?? null;

            // ⚠️ *Ein Feld ohne Typ, das auf einen Knoten mit Sätzen zeigt — eine Aggregation —, bekommt aus dem Wähler der
            // Zusammenfassung die Nummer eines Satzes (D-753). Alles andere ohne Typ ist noch nicht ablegbar.*
            if ($relation->kind === RelationKind::Aggregation && ctype_digit($characters) && ($type === null || $this->rendering->referencesRecords($relation))) {
                $this->data->put($recordId, $relationId, TypedValue::ofRecordReference((int) $characters));

                continue;
            }

            if ($type === null) {
                throw NotYetStorable::thatFieldHasNoTypeYet($relation->name);
            }

            if ($this->savedAsSeveral($recordId, $relation, $type, $characters)) {
                continue;
            }

            // ⚠️ *Already read above, converter and all. The `??` is not a fallback for a missing
            // value — `valuesFrom()` answers for every relation that had a type, and this one does.*
            $this->data->put($recordId, $relationId, $values[$relationId] ?? $type->valueFrom($characters));
        }

        // ⚠️ **Ein Weg-Feld wird mit jedem Speichern in den Satz geschrieben** ([D-755](../../../docs/NewConcept/90-decision-log.md)) —
        // *sein Wort: «und das in den Datensatz auch reinschreiben». Die Maske schickt es nicht, es ist nie eingebbar (D-751);
        // gerechnet wird es hier, aus dem Knoten des Satzes.*
        if ($recordId !== 0) {
            $this->writePathFields($recordId, $nodeId);
        }

        // D-1554: what was saved although a validator named it — said in the answer of every write path.
        $this->reported = [...$this->reported, ...$gemeldet];
    }

    /** @var list<\Taxmod\Core\Addon\Complaint> */
    private array $reported = [];

    /**
     * D-1554: «a form error is refused, a range error is saved and reported» — the range validator only reports; shape, syntax and
     * every other check refuse as before.
     */
    private static function onlyReported(\Taxmod\Core\Addon\Complaint $complaint): bool
    {
        return $complaint->validator === \Taxmod\Core\Addon\RangeValidator::NAME;
    }

    /**
     * The complaints saved anyway since the last call, each with its place — and forgotten, so the next write starts empty.
     *
     * @return list<\Taxmod\Core\Addon\Complaint>
     */
    public function takeReported(): array
    {
        $out            = $this->reported;
        $this->reported = [];

        return $out;
    }

    /** The words of a reported complaint, as the record editor says it. */
    public function reportedText(\Taxmod\Core\Addon\Complaint $complaint): string
    {
        return $this->complaintText($complaint);
    }

    /**
     * Die Worte zu einer Beschwerde — der Rand macht sie, der Kern kennt nur den Schlüssel (`AR-2`, D-158: *named placeholders*).
     *
     * ⚠️ *Eine vom Autor ersetzte Meldung (D-158) ist noch nicht gebaut; hier steht die mitgelieferte.*
     */
    /**
     * Die Satz-Ids eines geschickten Verweisfelds — ein Wert oder `['values' => [...]]` (D-1520).
     *
     * @return list<int>
     */
    private static function recordIdsIn(mixed $raw): array
    {
        // *`mixed`, weil die Maske einen Wert oder eine Liste schickt.*
        $roh = is_array($raw) ? ($raw['values'] ?? []) : [$raw];
        $aus = [];

        foreach (is_array($roh) ? $roh : [] as $eines) {
            if (! is_array($eines) && ($id = absint(wp_unslash((string) $eines))) > 0) {
                $aus[] = $id;
            }
        }

        return $aus;
    }

    /**
     * The values below the first level of a submitted record — each row of a field taking several (D-842) and each field of a part
     * (D-741), parts of parts included — as field and characters, for the validators of {@see writeRecord()}.
     *
     * @param  array<int, Relation> $known     the fields at this level, by id; a part's fields are looked up
     * @param  array<mixed>         $submitted `mixed`: form input in the shape of `$_POST`
     * @return list<array{0: Relation, 1: string}>
     */
    private function nestedValuesToCheck(array $known, array $submitted, bool $inPart = false): array
    {
        $aus = [];

        foreach ($submitted as $rawRelation => $rawValue) {
            $relationId = absint($rawRelation);
            $relation   = $known[$relationId] ?? ($inPart && $relationId > 0 ? $this->editor->relationById($relationId) : null);

            if ($relation === null) {
                continue;
            }

            if (! is_array($rawValue)) {
                // *The first level's plain values are checked by the loop in writeRecord already.*
                if ($inPart && ($characters = $this->typedFor($relation, (string) $rawValue)) !== '') {
                    $aus[] = [$relation, $characters];
                }

                continue;
            }

            if (isset($rawValue['values']) && is_array($rawValue['values'])) {
                foreach ($rawValue['values'] as $row) {
                    if (! is_array($row) && ($characters = self::typedText((string) $row)) !== '') {
                        $aus[] = [$relation, $characters];
                    }
                }

                continue;
            }

            foreach ($rawValue as $inner) {
                if (is_array($inner)) {
                    $aus = [...$aus, ...$this->nestedValuesToCheck([], $inner, true)];
                }
            }
        }

        return $aus;
    }

    private function complaintText(\Taxmod\Core\Addon\Complaint $complaint): string
    {
        $text = match ($complaint->key) {
            'below_min'   => __('below the minimum of {min}', 'taxmod'),
            'above_max'   => __('above the maximum of {max}', 'taxmod'),
            'wrong_shape' => __('«{value}» does not have the required shape', 'taxmod'),
            /* translators: {line} and {column} are where the JSON text first goes wrong. */
            'invalid_json' => __('invalid JSON in line {line}, column {column}', 'taxmod'),
            /* translators: {record} is the number of the chosen record, {field} the field it must come from (D-1520). */
            'not_in_source' => __('record #{record} is not in «{field}» of this record', 'taxmod'),
            default       => $complaint->validator . ': ' . $complaint->key,
        };

        foreach ($complaint->values as $name => $wert) {
            $text = str_replace('{' . $name . '}', (string) $wert, $text);
        }

        return $text;
    }

    /**
     * Move a record to the parent or a child of its node, for `taxmod/apply` — refused when a value would fall (D-1057).
     *
     * ⚠️ *The screen announces lost values in its dialog; an op has no dialog, so it never drops one — unless the caller has
     * announced them itself and says so with `$drop` (D-1073: the stock's material page asks first).*
     */
    public function moveRecordKeepingValues(int $recordId, int $targetId, bool $anywhere = false, bool $drop = false): NodeRecord
    {
        $verloren = array_map(static fn (Relation $r): string => $r->name, $this->data->lostOnMove($recordId, $targetId));

        if ($verloren !== [] && ! $drop) {
            throw new \InvalidArgumentException(sprintf('move_record %d would drop values of: %s.', $recordId, implode(', ', $verloren)));
        }

        $danach = $this->data->moveRecord($recordId, $targetId, $anywhere);
        $this->writePathFields($recordId, $danach->nodeId);

        return $danach;
    }

    /** Die Weg-Felder eines Satzes aus seinem Knoten rechnen und schreiben (D-755) — beim Speichern und nach dem Verschieben. */
    private function writePathFields(int $recordId, int $nodeId): void
    {
        $felder = $this->editor->fieldsOf($nodeId);
        $types  = $this->rendering->typesFor($felder);

        foreach ($felder as $weg) {
            if (($types[$weg->id] ?? null) !== SimpleType::Path) {
                continue;
            }

            $gerechnet = $this->rendering->pathTextFor($weg, $nodeId);

            if ($gerechnet->isNothing()) {
                $this->data->clear($recordId, $weg->id);
            } else {
                $this->data->put($recordId, $weg->id, $gerechnet);
            }
        }
    }

    /**
     * Einen Satz in den Vater oder ein Kind verschieben, und seine Weg-Felder neu schreiben (D-756).
     *
     * @return string Die Meldung — wohin er ging, und was dabei fiel.
     */
    private function movedRecord(int $nodeId, int $recordId, int $targetId): string
    {
        $verloren = array_map(static fn (Relation $r): string => $r->name, $this->data->lostOnMove($recordId, $targetId));
        $danach   = $this->data->moveRecord($recordId, $targetId);
        $this->writePathFields($recordId, $danach->nodeId);
        $ziel = $this->editor->find($danach->nodeId)?->name ?? (string) $danach->nodeId;

        if ($verloren === []) {
            /* translators: %s: the name of the node the record now belongs to. */
            return sprintf(__('Moved to «%s».', 'taxmod'), $ziel);
        }

        return sprintf(
            /* translators: 1: the node's name, 2: comma-separated field names whose values were removed. */
            __('Moved to «%1$s» — values removed, because it has no such fields: %2$s.', 'taxmod'),
            $ziel,
            implode(', ', $verloren)
        );
    }

    /**
     * Der Dialog vor «Satz verschieben»: der Vater und die Kinder als Wahl — und beim Vater die Ansage, welche Werte fallen (D-756).
     *
     * ⚠️ *Sein Wort: «zum Vater werden Felder gelöscht, wenn dieser weniger hat, und zum Kind können neue leere hinzukommen — aber
     * nicht stillschweigend, nur mit Ansage».*
     */
    /**
     * @param list<Node>     $kinder  die Kinder des gewählten Knotens — für alle Sätze der Seite dieselben, also einmal gelesen
     * @param list<Relation> $verloren was dieser Satz beim Vater verlöre — für die ganze Seite in einem Zug bestimmt (D-764)
     */
    /**
     * «Move» for one record on a module's page — the same dialog as in the modeller's record table (D-756), so a material
     * moves into a group just created below its own without leaving the module (D-1343).
     */
    private function moveRecordControl(NodeRecord $record, Node $node): Control
    {
        $parent = $node->parentNodeId === null ? null : $this->editor->find($node->parentNodeId);
        $parent = $parent !== null && ! $this->framework->isProtected($parent) ? $parent : null;
        $kinder = $this->editor->childrenOf($node->id);

        return new Control(
            'do',
            'move_record',
            __('Move', 'taxmod'),
            __('Move this record up to the parent or down into a child — its values travel with it', 'taxmod'),
            // *Nowhere to go — no parent that holds records, no child: greyed, no empty dialog (gate 18.11. on D-1436).*
            $parent !== null || $kinder !== [],
            icon: 'randomize',
            opens: $parent === null && $kinder === [] ? null : $this->moveRecordDialog($record, $parent, $kinder, $parent === null ? [] : $this->data->lostOnMove($record->id, $parent->id)),
            address: Address::ofRecord($node->id, $record->id)
        );
    }

    private function moveRecordDialog(NodeRecord $record, ?Node $parent, array $kinder, array $verloren): Dialog
    {
        $body   = '';
        $wahl   = [];

        if ($parent !== null) {
            $faellt = array_map(static fn (Relation $r): string => $r->name, $verloren);
            $wahl[$parent->id] = sprintf(
                /* translators: %s: the parent node's name. */
                __('Up to «%s»', 'taxmod'),
                $parent->name
            ) . ($faellt === [] ? '' : ' — ' . sprintf(
                /* translators: %s: comma-separated field names. */
                __('loses the values of: %s', 'taxmod'),
                implode(', ', $faellt)
            ));
        }

        foreach ($kinder as $kind) {
            $wahl[$kind->id] = sprintf(
                /* translators: %s: the child node's name. */
                __('Down into «%s» — its extra fields start empty', 'taxmod'),
                $kind->name
            );
        }

        foreach ($wahl as $zielId => $wort) {
            $body .= '<label class="taxmod-dialog-field"><input type="radio" name="target" value="' . (int) $zielId . '"><span>' . esc_html($wort) . '</span></label>';
        }

        return new Dialog(
            'taxmod-move-record-' . $record->id,
            /* translators: %d: the record's id. */
            sprintf(__('Move record #%d where?', 'taxmod'), $record->id),
            $body,
            __('Move', 'taxmod'),
            __('Cancel', 'taxmod')
        );
    }

    /**
     * Which locale the screen is working in, as the **storage** spells it.
     *
     * ⚠️ **The neutral locale maps to the empty column, and that mapping lives here alone**
     * ([D-387](../../../docs/NewConcept/90-decision-log.md)). The owner: *we declare `en_US` as
     * neutral in the admin config.* So a person picks a real language, and the one declared neutral
     * is stored as the **row that is valid everywhere** — which is what an empty `locale` has always
     * meant ([D-317](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *One place, because a mapping done in two would eventually store `en_US` in one and `''` in
     * the other, and the two rows would then disagree with nobody able to say which is right.*
     */
    private function localeFromRequest(): string
    {
        // ⚠️ **Hier stand die Abbildung «Standardsprache → leere Spalte»** ([D-387](../../../docs/NewConcept/90-decision-log.md)).
        // *Sie ist mit [D-645](../../../docs/NewConcept/90-decision-log.md) gefallen: **es gibt keine
        // sprachneutrale Zeile mehr**, die Standardsprache steht als sie selbst da. Sein Wort: «das mit
        // der sprachneutralen Zeile hatten wir behoben.» **Solange die Abbildung stand, schrieb jedes
        // Speichern in der Standardsprache eine Zeile ohne Sprache** — gemessen am 2026-09-05.*
        //
        // ⚠️ **Und hier stand das Lesen der Adresse selbst; es ist zu {@see SettingsScreen::requestedLocale()}
        // gewandert** (TASK-061). *Nicht aus Ordnungsliebe: **der Knotenspeicher braucht dieselbe
        // Antwort**, sonst zeigt die Maske Deutsch und der Schreiber trifft die englische Zeile —
        // genau der Fehler, den der Eigentümer an «Straße /Haus Nr.» gefunden hat.*
        return SettingsScreen::requestedLocale();
    }

    /**
     * Which language stands for *everywhere*.
     *
     * ⚠️ **The site's own, until there is a screen to declare it on.** An installation posture
     * belongs on an installation screen and there is none — the same hole `developer` sits in
     * ([OQ-039](../../../docs/NewConcept/91-open-questions.md)). *Reading `get_locale()` is admin
     * configuration in WordPress's own terms, so nothing is invented and nothing has to be migrated
     * when the screen arrives: one function changes.*
     */
    private static function neutralLocale(): string
    {
        // ⚠️ **Declared on the installation screen now** ([D-397](../../../docs/NewConcept/90-decision-log.md)),
        // and it still falls back to the site language where nobody has declared one — so an
        // installation that never opens that screen behaves exactly as it did.
        return SettingsScreen::neutralLocale();
    }

    /**
     * Records entered against this node, and a way to enter one.
     *
     * ⚠️ **[D-350](../../../docs/NewConcept/90-decision-log.md) is closed here, on its own
     * terms.** That decision bent [D-344](../../../docs/NewConcept/90-decision-log.md) once to
     * allow *one raw text field per attribute*, and said in as many words: **deleted, not
     * evolved, the moment the renderers arrive.** They have arrived. The field is gone and every
     * value on this screen now goes through {@see \Taxmod\Core\Service\Rendering} — the same
     * descent the real surface will use, so there is no second way to draw a field
     * ([R20a](../../../docs/NewConcept/30-renderer.md)).
     *
     * ⚠️ **What is still scaffolding is the frame, not the fields.** The row, the box and the
     * diagnostics below are markup that will be thrown away with the rest
     * ([D-344](../../../docs/NewConcept/90-decision-log.md)). What will not be thrown away is the
     * rendering, because it is not drawn here at all.
     */
    private function recordsPanel(Node $selected): string
    {
        // ⚠️ **Ohne die Einstellungskanten, und das ist gemessen.** *Sie standen als Spalten in jedem
        // Benutzer-Datensatz — `Display Option`, `validator`, `read_only` — und waren **immer leer**:
        // gemessen am 2026-08-31 gibt es **null** Werte an Einstellungskanten in Benutzer-Datensätzen und
        // 148 in `default`-Sätzen. **Eine Einstellung wohnt im `default`-Satz** ([D-026](../../../docs/NewConcept/90-decision-log.md):
        // «at model level there are no values, only defaults»), also war die Spalte nicht bloss leer,
        // sondern das Angebot, eine Einstellung an die falsche Stelle zu schreiben.*
        //
        // ⚠️ *Dieselbe Trennung, die die Vorschau schon macht ([D-518](../../../docs/NewConcept/90-decision-log.md)):
        // eine Einstellung ist keine Daten. Und sie ist genau das, was seine «schmale Zeile» braucht.*
        $attributes = [];

        foreach ($this->editor->fieldsOf($selected->id) as $relation) {
            if (! $relation->isSetting()) {
                $attributes[] = $relation;
            }
        }

        // ⚠️ **Die Frage ist «hat er Felder», nicht «in welchem Zweig liegt er»**
        // ([D-522](../../../docs/NewConcept/90-decision-log.md)). *Der Eigentümer: «so ein Record, den
        // ich hier im Modell eingebe, ist auch einfach nur ein Record zur Kante — gehört er zu Field,
        // ist es ein Default-Wert; gehört er zu Settings, ist es eine Einstellung.»*
        //
        // ⚠️ **[D-183](../../../docs/NewConcept/90-decision-log.md) sagte das Gegenteil und war schon
        // falsch, bevor jemand daran rührte:** *gemessen hängen **232 Setting-Zeilen** an Knoten
        // ausserhalb von `Model` und `Compositions`, darunter `kilo`s Exponent 3. **Die Daten waren da
        // — sie lagen in einer anderen Tabelle und hiessen anders.***
        //
        // ⚠️ *Ein Knoten ohne Felder hat nichts aufzuzeichnen. Das schliesst aus, was auch vorher
        // nichts konnte — aber aus einem Grund, der am Knoten steht statt an seinem Zweig.*
        $branch = $this->framework->branchOf($selected);

        // ⚠️ **Eine Einstellungskante zählt mit, und dass sie es nicht tat, war ein Fehler**
        // *(sein Befund am 2026-09-06: «ich habe doch schon einen Knoten `With Label` unter `Bool`
        // angelegt, hier muss ich einen Default-Wert eingeben können»).* **Gemessen war der Schirm
        // enger als der Kern:** *{@see \Taxmod\Core\Service\DataEntry::create()} legte denselben Satz
        // anstandslos an, während dieser Kasten «hier kann nichts eingetragen werden» sagte — und den
        // **einen Satz, der schon dastand, nicht einmal zeigte**.*
        //
        // ⚠️ **Der Wert einer Einstellung wohnt genau hier** ([D-026](../../../docs/NewConcept/90-decision-log.md):
        // «at model level there are no values, only defaults»). *Ein Knoten, dessen einzige Felder
        // Einstellungen sind, konnte über den Schirm nie einen `default`-Satz bekommen — also war die
        // Vorgabe einer Einstellung nur über den Kode zu setzen.*
        $eigeneKanten = $this->editor->fieldsOf($selected->id);

        foreach ($eigeneKanten as $relation) {
            if ($relation->isSetting() && $relation->fromNodeId === $selected->id) {
                $attributes[] = $relation;
            }
        }

        // ⚠️ **Ein einfacher Datentyp darf Sätze haben, auch ohne eigene Felder**
        // ([D-671](../../../docs/NewConcept/90-decision-log.md)). *Sein Wort: «bezüglich default
        // daten für simple datentypen wozu auch with label zählt hatten wir gesagt default, example
        // darf sein.» **`With Label` hat null eigene Kanten** — wie `min` und `max` unter `Integer` —
        // und kam deshalb über die Maske nie an einen Vorgabewert.*
        //
        // ⚠️ *Gefragt wird nicht der Name, sondern die **Abstammung**: was unter einem Datentyp
        // hängt, ist einer. Eine Spezialisierung, die er morgen anlegt, zählt damit von selbst mit,
        // ohne dass jemand eine Liste pflegt (`CD`, keine Sonderfälle nach Namen).*
        // ⚠️ *Am **Ast** gemessen und nicht am aufgelösten Typ: `typeOfNode()` antwortet auch für eine
        // Konstante wie `Ampere` — mit `node_ref` —, und dann bekäme **jeder** Knoten unter
        // `Constants` Datensätze. Gemeint sind die Datentypen und ihre Spezialisierungen.*
        // ⚠️ **Die Regel steht an `Primitives` und nicht mehr an `Data Types`**
        // ([D-677](../../../docs/NewConcept/90-decision-log.md)). *Sein Wort: «vielleicht müssen wir
        // data types regeln nach oben zu primitives schicken» — und davor die Begründung: «combined
        // keine user daten enthält nur example oder default wie bei typ». **Hier stand ein Vergleich
        // gegen genau einen Ast; `Combined` wäre die dritte Abschrift derselben Regel geworden.***
        $istEinfacherTyp = $branch !== null && $branch->underPrimitives();

        if ($attributes === [] && ! $istEinfacherTyp && ($branch === null || ! $branch->holdsData())) {
            return $this->heading(
                __('Records', 'taxmod'),
                __('Nothing can be entered here, because this node has no fields. A node records values for its fields — under «Fields» that is what a person enters, under «Settings» what the author set.', 'taxmod')
            );
        }
        // ⚠️ **Der Einstellungssatz steht im Block nur, wenn der Entwicklerschalter an ist — und dann
        // kenntlich** (TASK-069). *Sein Wort: «ich würde die settings records gerne unten in den
        // records sehen. Das soll mit dem developer flag im installation menü ein und ausgeschaltet
        // werden.» Der `default`-Satz ist der, in dem die Einstellungen wohnen ([D-529](../../../docs/NewConcept/90-decision-log.md));
        // seine Werte hängen an Einstellungskanten, nicht an Feldern — deshalb braucht er keine
        // Spalte, sondern eine Marke und seine Werte in Worten.*
        // ⚠️ *Sein eigener Haken ([D-705](../../../docs/NewConcept/90-decision-log.md)).*
        $entwickler = SettingsScreen::developerShows('taxmod_dev_settings_record');
        $records    = array_values(array_filter(
            $this->data->recordsOf($selected->id),
            static fn (NodeRecord $record): bool => $entwickler || $record->recordType !== RecordType::Settings
        ));

        $html = $this->heading(
            __('Records', 'taxmod'),
            __('Things entered against this node. Each field looks the way its type says it should; a field marked «no renderer» is missing something, not styled oddly.', 'taxmod')
        );

        // ⚠️ **Die Art wird gewaehlt und nicht mehr angenommen** ([D-651](../../../docs/NewConcept/90-decision-log.md),
        // [D-653](../../../docs/NewConcept/90-decision-log.md)). *Sein Wort: «bei neuem Record im
        // Backend wuerde ich gern waehlen koennen, ob default oder user» — und mit D-653 kam die
        // dritte dazu. **Der Kern nahm bisher `user` als Vorgabewert des Parameters**, also war die
        // Wahl nicht bloss unbedienbar, sondern unsichtbar.*
        //
        // ⚠️ *Was die drei bedeuten, steht in der Beschriftung und nicht in einem Hilfetext:
        // [D-654](../../../docs/NewConcept/90-decision-log.md) — «der `default` macht eine Vorgabe,
        // die auch bei der Eingabe verwendet werden soll; ein `example` wird nur gezeigt».*
        $html .= $this->form(
            $selected->id,
            // ⚠️ *Ein Symbol statt des Wortes (D-847) — sein Wort: «new record gibt es noch als button könnte auch ein + werden».*
            [['add_record', __('New record', 'taxmod'), __('Start a record against this node', 'taxmod'), 'plus-alt2', false, true]],
            $this->recordTypeChoice(null, '', $branch)
        );

        if ($records === []) {
            return $html . '<p><em>' . esc_html__('None yet.', 'taxmod') . '</em></p>';
        }

        // ⚠️ **Der Filter greift vor dem Blättern** ([D-768](../../../docs/NewConcept/90-decision-log.md)). *Sein Wort:
        // «repliziere die felder des satzes für die den filter» — die Filterzeile trägt dieselben Felder wie ein Satz, und ein
        // Satz bleibt stehen, wenn jedes ausgefüllte Filterfeld zu einem seiner Werte passt. Die Werte aller Sätze kommen dafür
        // in **einer** Abfrage (`CD-7`).*
        $filterFelder = array_values(array_filter($attributes, static fn (Relation $r): bool => ! $r->isSetting()));
        $filterZeichen = $this->recordFilter($filterFelder);
        $filterWerte   = $this->rendering->valuesFrom($filterFelder, $filterZeichen);

        // ⚠️ *Ein Satzverweis hat keinen einfachen Typ, also liest `valuesFrom()` ihn nicht — der Sprung filtert aber genau so:
        // «von = aktuelle Zeile» (D-769). Eine Satznummer wird darum als Verweis gelesen, und nur eine Nummer.*
        foreach ($filterZeichen as $kante => $zeichen) {
            if (! isset($filterWerte[$kante]) && ctype_digit($zeichen)) {
                $filterWerte[$kante] = \Taxmod\Core\Model\TypedValue::ofRecordReference((int) $zeichen);
            }
        }
        $ungefiltert  = count($records);

        if ($filterWerte !== []) {
            $alleWerte = $this->data->valuesOfMany(array_map(static fn (NodeRecord $r): int => $r->id, $records));
            $ziele     = [];

            foreach ($filterFelder as $feld) {
                $ziele[$feld->id] = $feld->toNodeId;
            }

            $records   = array_values(array_filter(
                $records,
                fn (NodeRecord $r): bool => $this->matchesFilter($alleWerte[$r->id] ?? [], $filterWerte, $ziele)
            ));
        }

        // ⚠️ **Seiten zu fünf** ([D-763](../../../docs/NewConcept/90-decision-log.md)). *Sein Wort: «dies nur auf
        // seiten aufteilen und immer nur 5 laden». Gemessen am 2026-09-13 an `CPUs` mit 59 Sätzen: 5,8 s,
        // 4 939 Abfragen, 10 MB HTML — der Baum allein 0,14 s. **Die Zeit liegt im Zeichnen je Satz**, also
        // wird nur gezeichnet, was die Seite zeigt; die Satzliste selbst ist eine Abfrage und bleibt ganz.*
        $gesamt    = count($records);
        $seiten    = max(1, (int) ceil($gesamt / SettingsScreen::recordsPerPage()));
        $gewuenscht = $this->circumstance(self::RECORD_PAGE);
        $seite     = $gewuenscht === 'last' ? $seiten : min($seiten, max(1, absint($gewuenscht)));
        $records   = array_slice($records, ($seite - 1) * SettingsScreen::recordsPerPage(), SettingsScreen::recordsPerPage());
        $blaettern = $this->recordPager($selected, $seite, $seiten, $gesamt);

        // ⚠️ **Hier stand die Spalte «Belongs to» und sie ist gefallen** — *sein Wort: «die Spalte
        // belongs to kann weg.»* *Sie nannte den Knoten, der den Satz hält; **auf derselben Seite
        // steht dieser Knoten ohnehin schon**, denn es ist der ausgewählte. Was sie darüber hinaus
        // verriet — dass ein **Teil** ein Datensatz wie jeder andere ist und im Block seines
        // Zielknotens auftaucht —, bleibt wahr und braucht keine Spalte in jeder Zeile.*
        //
        // ⚠️ *Mit ihr geht die Abfrage nach den Haltern und die Methode, die sie las. **Toter Kode
        // wird nicht aufbewahrt** (`CLAUDE.md`); `DataEntry::holdersOf()` bleibt, wo es gebraucht
        // wird — das Löschen eines Teils hängt daran.*
        $zeilen = [];

        // ⚠️ *Was der Dialog «Move» je Satz braucht, ist für die ganze Seite dasselbe Ziel — also einmal gelesen und nicht
        // je Zeile (D-764; gemessen: drei Einzelabfragen je Satz, auch wenn niemand den Dialog öffnet).*
        $vater    = $selected->parentNodeId === null ? null : $this->editor->find($selected->parentNodeId);
        $vater    = $vater !== null && ! $this->framework->isProtected($vater) ? $vater : null;
        $kinder   = $this->editor->childrenOf($selected->id);
        $verluste = $vater === null ? [] : $this->data->lostOnMoveMany(
            array_map(static fn (NodeRecord $r): int => $r->id, $records),
            $vater->id
        );

        // ⚠️ *Hervorgehoben wird nur der ausdrücklich geöffnete Satz — ihn aus der Leiter der Vorschau zu errechnen hiesse,
        // sie ein zweites Mal zu laufen (`CD-7`).*
        $gezeigterSatz = absint($this->circumstance(self::PREVIEW_RECORD) ?? 0);

        // ⚠️ *Die Werte aller Sätze der Seite in einer Abfrage — hier stand eine je Satz ([D-814](../../../docs/NewConcept/90-decision-log.md)).*
        $werteJeSatz = $this->data->valuesOfMany(array_map(static fn (NodeRecord $r): int => $r->id, $records));

        foreach ($records as $record) {
            $held = [];

            foreach ($werteJeSatz[$record->id] ?? [] as $value) {
                $held[$value->relationId] = \Taxmod\Core\Service\Rendering::collectedValue($held[$value->relationId] ?? null, $value->value);
            }

            // ⚠️ **Die Zeile zeigt nur an; die Nummer öffnet den Satz in der Vorschau** ([D-785](../../../docs/NewConcept/90-decision-log.md)).
            // *Sein Wort: «wenn ich unten eine Zeile markiere, dann erscheinen die Einträge oben». Ohne Skript ein Link — der Satz,
            // der oben steht, ist hervorgehoben. Ein einfacher Datentyp behält seinen eigenen Wert in der Zeile: er hat keine Felder,
            // die die Vorschau zeigen könnte.*
            $imBlick = $record->id === $gezeigterSatz;
            $nummer  = '<code>#' . esc_html((string) $record->id) . '</code>';

            $zeilen[] = [
                'id'       => $record->id,
                'values'   => $held,
                'editable' => false,
                // ⚠️ *Das Ziel hinter der Anzahl eines 1..n-Teils in der Tabelle (D-825) — derselbe Weg wie die Satznummer.*
                'link'     => $record->recordType === RecordType::Settings ? '' : $this->backTo($selected->id, [self::PREVIEW_RECORD => (string) $record->id]) . '#taxmod-preview-edit',
                'lead'     => [
                    __('Record', 'taxmod')     => $record->recordType === RecordType::Settings
                        ? $nummer
                        // ⚠️ *Mit Anker: die Seite hält an der Eingabe an, nicht oben (D-788).*
                        : '<a class="taxmod-record-open' . ($imBlick ? ' taxmod-record-in-preview' : '') . '" href="' . esc_url($this->backTo($selected->id, [self::PREVIEW_RECORD => (string) $record->id]) . '#taxmod-preview-edit') . '"'
                            . ' title="' . esc_attr__('Open this record in the preview above to change it', 'taxmod') . '">'
                            . ($imBlick ? '<strong>▸ ' . $nummer . '</strong>' : $nummer) . '</a>',
                    // ⚠️ **Die Art wird hier auch **umgestellt** und nicht nur angezeigt** — *sein
                    // Wort: «default / user / example muss einstellbar sein.» Bisher stand hier der
                    // Wert in einem `<code>`: eine Angabe, die man beim Anlegen macht und danach nie
                    // wieder anfassen kann.*
                    //
                    // ⚠️ *Am Formular **dieser Zeile**, also wird sie mit ihrem «Speichern»
                    // geschrieben — zwei Datensaetze sind zwei Dinge, und ein Speichern darf nicht
                    // beide umstellen.*
                    // ⚠️ **Die Auskunft steht vorn, das Bedienbare bei den anderen Feldern** — *sein
                    // Wort am 2026-09-06: «schieb mal die Version vor die Eingabefelder; im Grunde
                    // brauchen wir die Informationen nicht, kann aber auch nichts schaden.» Nummer
                    // und Version sind zum **Lesen**, der Wähler ist zum **Tun**; er gehört neben
                    // die Werte und nicht zwischen zwei Angaben, die niemand anfasst.*
                    __('Version', 'taxmod')    => esc_html((string) $record->nodeVersion),
                    // ⚠️ *Die Art wird jetzt oben in der Vorschau umgestellt (D-785); hier steht sie nur noch.*
                    __('Kind', 'taxmod')       => $record->recordType === RecordType::Settings
                        ? $this->settingsRecordMark($held)
                        : ($istEinfacherTyp
                            ? $this->recordTypeChoice($record->recordType, 'taxmod-record-' . $record->id, $branch)
                            : '<code>' . esc_html($record->recordType->value) . '</code>'),
                    // ⚠️ **Der eigene Wert des Knotens** ([D-673](../../../docs/NewConcept/90-decision-log.md)) —
                    // *die Zelle, die bei `datetime` fehlte (`INF-067`). Der Satzblock zeichnet sonst
                    // ein Feld je erklärter Kante, und ein einfacher Datentyp hat keine: **der Satz
                    // entstand und blieb leer.***
                    //
                    // ⚠️ **In der Vorspalte und nicht als Feldzeile, weil es kein Feld ist.** *Eine
                    // Kante mit der Nummer 0 zu erfinden, nur damit es in die Reihe passt, wäre
                    // genau das, was {@see \Taxmod\Core\Service\Rendering::valueOfType()} sich
                    // verbietet — «a fake `Relation` in the core to satisfy a parameter list is the
                    // kind of thing that later gets stored».*
                    ...$this->ownValueCell($selected, $record, $werteJeSatz[$record->id] ?? []),
                ],
                'acts'   => array_map(static fn (Control $c): Control => $c->at(Address::ofRecord($selected->id, $record->id)), [
                    // ⚠️ *Speichern nur, wo die Zeile selbst noch etwas trägt — der eigene Wert eines einfachen Datentyps (D-785).*
                    ...($istEinfacherTyp ? [Control::saving('do', 'save_record', __('Save', 'taxmod'), __('Write these values', 'taxmod'))] : []),
                    // ⚠️ **Das Loeschen aus [D-653](../../../docs/NewConcept/90-decision-log.md)**
                    // — *«Baue mal die Auswahl und das Loeschen».* Es ist umkehrbar
                    // ({@see \Taxmod\Core\Service\DataEntry::removeRecord()}), also traegt es die
                    // rote Marke, aber keine Warnung, die es nicht braucht.
                    // ⚠️ *«Datensatz in Kindknoten oder Vater verschieben» (D-756) — fragt erst, wie das «+» im Baum (D-730).*
                    new Control(
                        'do',
                        'move_record',
                        __('Move', 'taxmod'),
                        __('Move this record up to the parent or down into a child — its values travel with it', 'taxmod'),
                        $vater !== null || $kinder !== [],
                        icon: 'randomize',
                        opens: $vater === null && $kinder === [] ? null : $this->moveRecordDialog($record, $vater, $kinder, $verluste[$record->id] ?? [])
                    ),
                    // ⚠️ *«record duplizieren fehlt» (D-1012) — eine Kopie neben dem Satz, die sich gleich zum Bearbeiten öffnet.*
                    new Control(
                        'do',
                        'duplicate_record',
                        __('Duplicate', 'taxmod'),
                        __('Copy this record with all its values beside itself — then change what differs', 'taxmod'),
                        true,
                        icon: 'admin-page'
                    ),
                    new Control(
                        'do',
                        'delete_record',
                        __('Delete', 'taxmod'),
                        __('Take this record away — it stays in the shadow and can be brought back', 'taxmod'),
                        true,
                        true,
                        'trash'
                    ),
                ]),
                'submits' => new Submission(
                    admin_url('admin-post.php'),
                    [
                        'action'        => self::ACTION,
                        'id'            => (string) $selected->id,
                        'node_record_id'     => (string) $record->id,
                        self::RECORD_VERSIONS => $record->id . ':' . $record->version,
                        '_taxmod_nonce' => wp_create_nonce(self::ACTION . '_' . $selected->id),
                        ...array_filter($this->circumstances()),
                    ]
                ),
            ];
        }

        // ⚠️ **Die Filterzeile steht über den Sätzen** ([D-768](../../../docs/NewConcept/90-decision-log.md)) — *dieselben Felder,
        // gezeichnet wie eine Satzzeile, mit einem eigenen Formular (Satz-Id 0). Zusammengesetzte Felder zeichnet sie mit, filtert
        // aber noch nicht über sie (Zeile 140).*
        $vorspalten = $zeilen === []
            ? [__('Record', 'taxmod') => '', __('Version', 'taxmod') => '', __('Kind', 'taxmod') => '']
            : array_fill_keys(array_keys($zeilen[0]['lead']), '');
        $vorspalten[array_key_first($vorspalten)] = '<strong>' . esc_html__('Filter', 'taxmod') . '</strong>'
            . ($filterWerte === [] ? '' : ' <em>' . esc_html(sprintf(
                /* translators: 1: records that match the filter, 2: all records of this node */
                __('%1$d of %2$d', 'taxmod'),
                $gesamt,
                $ungefiltert
            )) . '</em>');

        array_unshift($zeilen, [
            'id'      => 0,
            'values'  => $filterWerte,
            'lead'    => $vorspalten,
            'acts'    => [
                new Control('do', 'filter_records', __('Filter', 'taxmod'), __('Show only the records whose fields match what is filled in here', 'taxmod'), true, false, 'filter', address: Address::ofNode($selected->id)),
                new Control('do', 'clear_filter', __('Reset filter', 'taxmod'), __('Show all records again', 'taxmod'), $filterWerte !== [], false, 'dismiss', address: Address::ofNode($selected->id)),
            ],
            'submits' => new Submission(
                admin_url('admin-post.php'),
                [
                    'action'        => self::ACTION,
                    'id'            => (string) $selected->id,
                    '_taxmod_nonce' => wp_create_nonce(self::ACTION . '_' . $selected->id),
                    ...array_filter($this->circumstances()),
                ]
            ),
        ]);

        // ⚠️ *Die Worte der Knöpfe an mehrfachen Teilen (D-758) — der Kern macht keine (`AR-2`).*
        return $html . $blaettern . \Taxmod\WordPress\Draw\Markup::of($this->rendering->withPartActs(__('Add row', 'taxmod'), __('Remove this row', 'taxmod'), __('Add several', 'taxmod'), __('Insert a row below this one', 'taxmod'), __('Remove from this list — the record itself stays', 'taxmod'))->withJumps(
            $this->jumpAddress(...),
            __('Open the matching records', 'taxmod')
        // ⚠️ *Derselbe Weg zum Anlegen wie in der Vorschau — sonst unterschiede sich der Satzdialog von «neuer Satz» von dem der Vorschau und
        // liesse sich nicht teilen (D-866; gemessen: 107 und 58 KB für dasselbe Feld «Nachfolger»).*
        )->withRecordCreation(...$this->recordCreation())->recordsAsTable(
            $selected,
            $attributes,
            $zeilen,
            self::VALUE_FIELD,
            '',
            // ⚠️ **Der Modus selbst und kein eigener Haken** ([D-705](../../../docs/NewConcept/90-decision-log.md)).
            // *Er entscheidet hier über die **Renderer-Diagnose** in {@see \Taxmod\Core\Renderer\RecordRenderer}.
            // Gemessen am 2026-09-09 füllte sie niemand (TASK-085); seit [D-711](../../../docs/NewConcept/90-decision-log.md)
            // reicht der Kern je Satz die gezeichneten Felder herauf, und {@see self::drawnByPerCell()}
            // macht daraus den Text — **je Zelle**, sein Wort.*
            SettingsScreen::inDeveloperMode(),
            diagnose: SettingsScreen::inDeveloperMode() ? $this->drawnByPerCell(...) : null
        )) . $blaettern;
    }

    /**
     * Die Blätterleiste der Datensätze — nur, wenn es mehr als eine Seite gibt ([D-763](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Links und keine Formulare: Blättern ändert nichts, also ist es ein Aufruf und kein Akt, und die
     * Seitenzahl reist in der Adresse wie der Faltzustand ({@see backTo()}).*
     */
    private function recordPager(Node $selected, int $seite, int $seiten, int $gesamt): string
    {
        if ($seiten <= 1) {
            return '';
        }

        // D-1661: the icon square of the one button, borderless like every icon of this page (Live-Check 19); where it cannot go, its word says why.
        $link = static fn (string $ziel, string $icon, string $titel, bool $moeglich): string => $moeglich
            ? ListPage::iconButton($icon, $titel, $ziel, attributes: ['class' => ControlMarkup::ICON_ONLY])
            : ListPage::iconButton($icon, '', disabled: $titel, attributes: ['class' => ControlMarkup::ICON_ONLY]);
        $nach = fn (int $blatt): string => $this->backTo($selected->id, [self::RECORD_PAGE => (string) $blatt]);

        return '<p class="taxmod-record-pager">'
            . $link($nach(1), 'controls-skipback', __('First page', 'taxmod'), $seite > 1) . ' '
            . $link($nach($seite - 1), 'arrow-left-alt2', __('Previous page', 'taxmod'), $seite > 1) . ' '
            . '<span class="taxmod-record-pager-where">' . esc_html(sprintf(
                /* translators: 1: first record shown, 2: last record shown, 3: all records, 4: this page, 5: all pages */
                __('Records %1$d–%2$d of %3$d · page %4$d of %5$d', 'taxmod'),
                ($seite - 1) * SettingsScreen::recordsPerPage() + 1,
                min($gesamt, $seite * SettingsScreen::recordsPerPage()),
                $gesamt,
                $seite,
                $seiten
            )) . '</span> '
            . $link($nach($seite + 1), 'arrow-right-alt2', __('Next page', 'taxmod'), $seite < $seiten) . ' '
            . $link($nach($seiten), 'controls-skipforward', __('Last page', 'taxmod'), $seite < $seiten)
            . '</p>';
    }

    /**
     * Die abgeschickte Filterzeile als **ein** Adressparameter — Kante ⇒ Zeichen, JSON, base64url ([D-768](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Ein Parameter und nicht einer je Feld: so reist der Filter durch {@see circumstances()} in jedes Formular der
     * Seite, wie die Seitenzahl, und kein Formular muss wissen, welche Felder dieser Knoten hat. Zusammengesetzte Felder
     * kommen als Liste an und fallen hier noch heraus (Zeile 140).*
     */
    private function submittedFilter(): ?string
    {
        $roh = isset($_POST[self::VALUE_FIELD][0]) && is_array($_POST[self::VALUE_FIELD][0])
            ? wp_unslash($_POST[self::VALUE_FIELD][0])
            : [];
        $filter = [];

        foreach ($roh as $kante => $zeichen) {
            $id = absint($kante);

            if ($id === 0 || is_array($zeichen)) {
                continue;
            }

            $zeichen = trim(sanitize_text_field((string) $zeichen));

            if ($zeichen !== '') {
                $filter[$id] = $zeichen;
            }
        }

        return $filter === [] ? null : self::encodeFilter($filter);
    }

    /**
     * Ein Filter als Adressparameter — **eine** Form für die Filterzeile und den Sprung (D-768, D-769).
     *
     * @param array<int, string> $filter Kante ⇒ Zeichen
     */
    private static function encodeFilter(array $filter): string
    {
        return rtrim(strtr(base64_encode((string) wp_json_encode($filter)), '+/', '-_'), '=');
    }

    /** Merkt sich den Filter für die Umleitung; ein Akt, der nichts schreibt, hat nichts zu melden. */
    private function rememberFilter(?string $filter): void
    {
        $this->filterAfterAct = $filter;
    }

    /**
     * Der Filter aus der Adresse, beschränkt auf die Felder dieses Knotens — was keine seiner Kanten ist, wird nicht geglaubt (`CD-5`).
     *
     * @param  list<Relation>     $felder
     * @return array<int, string>
     */
    private function recordFilter(array $felder): array
    {
        $roh = $this->circumstance(self::RECORD_FILTER);

        if ($roh === null) {
            return [];
        }

        $json   = base64_decode(strtr($roh, '-_', '+/'), true);
        $daten  = $json === false ? null : json_decode($json, true);

        if (! is_array($daten)) {
            return [];
        }

        $erlaubt = array_flip(array_map(static fn (Relation $r): int => $r->id, $felder));
        $aus     = [];

        foreach ($daten as $kante => $zeichen) {
            $id = absint($kante);

            if (isset($erlaubt[$id]) && is_string($zeichen) && trim($zeichen) !== '') {
                $aus[$id] = sanitize_text_field($zeichen);
            }
        }

        return $aus;
    }

    /** @var array<int, string> Die Adresse eines Satzes, je Seite einmal gebaut (`CD-7`). */
    private array $satzAdressen = [];

    /**
     * Die Adresse eines Satzes: die Seite seines Knotens, mit ihm in der Vorschau ([D-852](../../../docs/NewConcept/90-decision-log.md)).
     * Leer, wo es den Satz nicht mehr gibt — dann bleibt das Wort ohne Link.
     */
    /**
     * Der Weg zum Anlegen eines Satzes aus dem Satzdialog: die Seite des Knotens und das Wort dazu (D-792, Zeile 154).
     *
     * @return array{0: \Closure(int): string, 1: string, 2: string, 3: string}
     */
    private function recordCreation(): array
    {
        return [
            // ⚠️ *Ein neuer Satz entsteht auf der Seite seines Knotens — ohne Filter, Seite und geöffneten Satz von hier.*
            // D-1666, Design-Crawl 09.12.: on a module's page the link went to the modeller (`page=taxmod`) — there a module names its own
            // page through the filter, else none is drawn and the dialog's own «Neu hier …» (D-1171) stays the way to make one.
            fn (int $knoten): string => $this->creationAddress($knoten),
            __('Add a new record here — opens in a new tab; reload this page afterwards', 'taxmod'),
            // *Dazu das Feld im Dialog selbst (D-1171): Name tippen, «Anlegen», und der neue Satz ist gewählt.*
            __('New here …', 'taxmod'),
            __('Create «%s»', 'taxmod'),
            // F26b: the «+» beside a chooser that searches (500 records or more, D-1587).
            __('Create a new record: type its name and choose its group in the tree', 'taxmod'),
            /* translators: %s: the field's name */
            __('No «%s» yet to choose from.', 'taxmod'),
        ];
    }

    /** Where a record of `$knoten` is made from a record dialog: the node page on the modeller's own pages, a module's page elsewhere. */
    private function creationAddress(int $knoten): string
    {
        // Revisionen-Seite 13.12.: every row of a parts list draws the same tree again — one address per node and page.
        return $this->anlegenAdressen[$knoten] ??= $this->creationAddressBuilt($knoten);
    }

    /** @var array<int, string> node id → where a record of it is made, built once per page */
    private array $anlegenAdressen = [];

    private function creationAddressBuilt(int $knoten): string
    {
        $own  = $this->backTo($knoten, [self::PREVIEW_RECORD => null, self::RECORD_PAGE => null, self::RECORD_FILTER => null]);
        $here = self::requestedPage();

        if ($here === '' || $here === 'taxmod' || $this->pageSlug() !== 'taxmod') {
            return $own;
        }

        $url = apply_filters(self::RECORD_CREATE_FILTER, '', $knoten, $here);

        return is_string($url) ? $url : '';
    }

    /** The admin page the drawing is for; an AJAX request (a dialog, a lazy section) is asked from the page it was sent from. */
    private static function requestedPage(): string
    {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash((string) $_GET['page'])) : '';

        if ($page === '' && wp_doing_ajax()) {
            $from = wp_get_referer();
            parse_str((string) wp_parse_url(is_string($from) ? $from : '', PHP_URL_QUERY), $query);
            $page = sanitize_key((string) ($query['page'] ?? ''));
        }

        return $page;
    }

    /** Wie viele verweisende Sätze je Feld genannt werden, bevor der Rest nur gezählt wird (D-902). */
    private const VERWEISE_HOECHSTENS = 20;

    /**
     * «Verwiesen von» am geöffneten Satz — welche anderen Sätze auf ihn zeigen, je Feld, als Links (D-902).
     *
     * ⚠️ **Sein Wort** auf den Vorschlag, die Kauffelder am Exemplar zu streichen und dort den Kauf zu zeigen: *«ok»*
     * ([D-902](../../../docs/NewConcept/90-decision-log.md)). *[D-199](../../../docs/NewConcept/90-decision-log.md) hatte die Linie
     * gezogen: «Which records point at a record is a different question and belongs to a record's own screen» — hier ist sie. Ein
     * Teil (ein Anschluss einer Karte) wird durch den Satz ersetzt, der ihn hält: gemeint ist die Karte, nicht ihre Zeile.*
     */
    private function referrersLine(int $satzId, ?\Closure $links = null): string
    {
        if ($satzId === 0) {
            return '';
        }

        $zeilen = $this->data->referrersOf($satzId);

        if ($zeilen === []) {
            return '';
        }

        // *Ein Teil zählt als sein Halter — eine Abfrage für alle (`CD-7`). Teil ist nur, was über eine **Komposition** gehalten wird:
        // gemessen am 2026-09-22 nannte `holdersOf()` für ein Exemplar den Kauf, der es aufzählt, und das Exemplar verschwand.*
        $halter        = $this->data->holdersOf(array_map(static fn ($z): int => $z->recordId, $zeilen));
        $halterKanten  = $this->editor->relationsByIds(array_values(array_unique(array_map(static fn ($h): int => $h->relationId, $halter))));
        $gruppen       = [];

        foreach ($zeilen as $zeile) {
            $durch = $halter[$zeile->recordId] ?? null;
            $durch = $durch !== null && ($halterKanten[$durch->relationId] ?? null)?->kind === \Taxmod\Core\Model\RelationKind::Composition ? $durch : null;
            $kante = $durch === null ? $zeile->relationId : $durch->relationId;
            $satz  = $durch === null ? $zeile->recordId : $durch->recordId;

            if ($satz !== $satzId) {
                $gruppen[$kante][$satz] = $satz;
            }
        }

        if ($gruppen === []) {
            return '';
        }

        $kanten  = $this->editor->relationsByIds(array_keys($gruppen));
        $besitzer = $this->editor->ownersOf(array_values($kanten));
        $worte   = $this->rendering->summaryTextsOf(array_values(array_filter(array_map(
            static fn (int $kante): ?array => isset($kanten[$kante]) ? ['relation' => $kanten[$kante], 'records' => array_values($gruppen[$kante]), 'ownWords' => true] : null,
            array_keys($gruppen)
        ))));

        $teile = [];

        foreach ($gruppen as $kante => $saetze) {
            $relation = $kanten[$kante] ?? null;
            $wo       = $relation === null ? '#' . $kante : (($besitzer[$relation->fromNodeId] ?? null)?->name ?? '#' . $relation->fromNodeId) . ' · ' . $relation->name;
            $verweise = [];

            foreach (array_slice(array_values($saetze), 0, self::VERWEISE_HOECHSTENS) as $satz) {
                $wort    = trim((string) ($worte[$kante][$satz] ?? ''));
                $address = $links === null ? $this->recordAddress($satz, $relation?->fromNodeId ?? 0) : $links($satz, $relation?->fromNodeId ?? 0);
                $verweise[] = '<a class="taxmod-record-link" href="' . esc_url($address) . '">' . esc_html($wort === '' ? '#' . $satz : $wort) . '</a>';
            }

            $rest = count($saetze) - self::VERWEISE_HOECHSTENS;

            if ($rest > 0) {
                /* translators: %d: how many more records point here. */
                $verweise[] = esc_html(sprintf(__('and %d more', 'taxmod'), $rest));
            }

            $teile[] = '<span class="taxmod-referrers-where">' . esc_html($wo) . ':</span> ' . implode(', ', $verweise);
        }

        // *Je Feld eine Zeile: ein Satzwort trägt selbst oft ein « · » (die Zusammenfassung), in einer Zeile liefen die Gruppen ineinander.*
        return '<div class="description taxmod-referrers"><strong>' . esc_html__('Referred to by', 'taxmod') . '</strong><br>' . implode('<br>', $teile) . '</div>';
    }

    private function recordAddress(int $satzId, int $knotenId = 0, int $eigenerKnoten = 0): string
    {
        return $this->satzAdressen[$satzId] ??= $this->recordHome($satzId, $knotenId, $eigenerKnoten)
            // *Keine Abfrage hier: die Adresse nennt den Satz, die Seite schlägt beim Öffnen seinen Knoten nach.*
            ?? add_query_arg(['page' => 'taxmod', self::OPEN_RECORD => (string) $satzId], admin_url('admin.php')) . '#taxmod-preview-edit';
    }

    /** D-1483: in the one toolbar (D-1403) the module page of a record a module owns, so the record is one click from its process. */
    private function recordHomeButton(int $satzId, int $knotenId): string
    {
        $home = $satzId > 0 ? $this->recordHome($satzId, $knotenId) : null;

        // *Ein Icon-Quadrat mit Tooltip wie die anderen Knöpfe der Toolbar (seine Regel 18.11.: «Buttons einheitliche Größe, Icon-Quadrate mit Tooltip»).*
        return $home === null ? '' : ' ' . ListPage::iconLink('external', __('Open in its module', 'taxmod'), $home, ['class' => ControlMarkup::ICON_ONLY . ' taxmod-record-home']);
    }

    /**
     * D-1483: a module that owns the record (orders, stock, sales) names its own page; null leaves the Modeller's.
     *
     * ⚠️ *The fourth argument is the record's own node where the drawing has read it already, else 0 — so a module that needs it does not
     * ask once per record (`CD-7`).*
     */
    private function recordHome(int $satzId, int $knotenId, int $eigenerKnoten = 0): ?string
    {
        $home = apply_filters(self::RECORD_HOME_FILTER, null, $satzId, $knotenId, $eigenerKnoten);

        return is_string($home) && $home !== '' ? $home : null;
    }

    /** @var array<int, string> Der Weg eines Knotens, je Seite einmal gelesen — für den Filter über Unterbäume (D-791, D-1477). */
    private array $wege = [];

    /** Der Weg eines Knotens, je Seite einmal gelesen; leer, wo es ihn nicht mehr gibt. */
    private function wegVon(int $knotenId): string
    {
        return $this->wege[$knotenId] ??= $this->editor->find($knotenId)?->path ?? '';
    }

    /**
     * Passt ein Satz zum Filter? Jedes ausgefüllte Feld muss zu einem seiner Werte passen.
     *
     * ⚠️ *Wie verglichen wird, ist meine Form und nicht sein Wort (D-768): Text **enthält** (ohne Gross/klein), ein Datum
     * trifft den **Tag**, eine Zahl ist **gleich** als Zahl (`8` trifft `8.0000000000`), ein Verweis zeigt auf **dasselbe**.*
     *
     * @param list<\Taxmod\Core\Model\RelationRecord> $werte
     * @param array<int, TypedValue>                   $filter
     * @param array<int, int>                          $ziele  Kante ⇒ ihr Ziel, für D-1477
     */
    private function matchesFilter(array $werte, array $filter, array $ziele): bool
    {
        foreach ($filter as $kante => $gesucht) {
            $passt = false;

            foreach ($werte as $wert) {
                if ($wert->relationId !== $kante) {
                    continue;
                }

                $passt = match (true) {
                    $gesucht->text !== null => mb_stripos($wert->value->rawValue(), $gesucht->text) !== false,
                    $gesucht->date !== null => str_starts_with($wert->value->rawValue(), substr($gesucht->date, 0, 10)),
                    $gesucht->int !== null, $gesucht->decimal !== null => $wert->value->comparedTo($gesucht) === 0,
                    // ⚠️ **Ein Knotenverweis trifft, was der Kern sagt** ({@see ChoiceFilter}): *den Knoten, alles darunter
                    // ([D-791](../../../docs/NewConcept/90-decision-log.md), «SMD» trifft «0603») und jeden Vorfahren bis zum Ziel des
                    // Feldes ([D-1477](../../../docs/NewConcept/90-decision-log.md), «alle Computer» trifft «XT»). Die Wege je Seite einmal gelesen.*
                    $gesucht->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Node && $gesucht->reference !== null
                        && $wert->value->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Node && $wert->value->reference !== null
                                            => ChoiceFilter::fits($this->wegVon($wert->value->reference), $this->wegVon($gesucht->reference), isset($ziele[$kante]) ? $this->wegVon($ziele[$kante]) : ''),
                    default                 => $wert->value->rawValue() === $gesucht->rawValue(),
                };

                if ($passt) {
                    break;
                }
            }

            if (! $passt) {
                return false;
            }
        }

        return true;
    }

    /**
     * Das Auswahlfeld fuer die **Satzart** beim Anlegen.
     *
     * ⚠️ **Die drei Arten kommen aus der Aufzaehlung und nicht aus einer Liste hier**
     * ({@see RecordType}). *Kaeme eine vierte dazu, stuende sie hier von selbst — eine
     * abgeschriebene Liste waere die zweite Fassung derselben Menge (`CD`).*
     *
     * ⚠️ *Die Beschriftungen gehen durch die Textdomaene (`AR-2`); der **Wert** ist die Kennung der
     * Aufzaehlung und wird nie uebersetzt.*
     */
    /**
     * Die Marke des Einstellungssatzes, mit seinen Werten in Worten — nur im Entwicklermodus zu sehen (TASK-069).
     *
     * ⚠️ *Keine Auswahl der Art: dieser Satz wird nicht zu einem Eintrag, indem jemand eine Liste
     * umstellt. Und keine Spalten: seine Werte hängen an Einstellungskanten, die der Block nicht als
     * Felder führt — also stehen sie hier als `name = wert`, damit man sieht, was der Satz trägt.*
     *
     * @param array<int, TypedValue> $held
     */
    private function settingsRecordMark(array $held): string
    {
        $werte = [];

        foreach ($held as $relationId => $value) {
            $name = $relationId === 0
                ? __('own value', 'taxmod')
                : ($this->editor->relationById((int) $relationId)?->name ?? ('#' . $relationId));
            $werte[] = esc_html($name . ' = ' . ($value->text ?? $value->describe()));
        }

        return '<code class="taxmod-settings-record">' . esc_html__('settings', 'taxmod') . '</code>'
            . ' ' . HintMarkup::icon(__('The record that holds this node’s settings. It is shown because developer mode is on; its values hang on setting relations, not on fields.', 'taxmod'))
            . ($werte === [] ? '' : '<div class="description taxmod-settings-record-values">' . implode('<br>', $werte) . '</div>');
    }

    private function recordTypeChoice(
        ?RecordType $gewaehlt = null,
        string $formId = '',
        // ⚠️ **Unter `Primitives` gibt es keine Eingabe, nur Vorgabe und Beispiel**
        // ([D-664](../../../docs/NewConcept/90-decision-log.md), an `Primitives` gehoben durch
        // [D-677](../../../docs/NewConcept/90-decision-log.md)). *Sein Wort: «combined keine user
        // daten enthält nur example oder default wie bei typ». **Die Art wurde bisher angeboten und
        // erst beim Schreiben abgelehnt** — eine Wahl, die man treffen darf und die dann nicht
        // gilt, ist schlechter als keine.*
        ?Branch $branch = null,
    ): string {
        // ⚠️ **Ein Wort je Art, und die Erklaerung steht am Fragezeichen** — *sein Wort am
        // 2026-09-06: «hier nur noch Example / Default / Record, Feld ist sonst zu breit». Der
        // erklaerende Nachsatz machte das Auswahlfeld breiter als die Spalte, die es beschreibt,
        // und er stand dreimal fast gleich da. **Er ist nicht verschwunden, sondern umgezogen**
        // ([D-661](../../../docs/NewConcept/90-decision-log.md)): der Hinweis unter dem Feld sagt
        // weiter, was die Arten unterscheidet.*
        $worte = [
            RecordType::User->value    => __('Entry', 'taxmod'),
            RecordType::Default->value => __('Default', 'taxmod'),
            RecordType::Settings->value => __('Settings', 'taxmod'),
            RecordType::Example->value => __('Example', 'taxmod'),
        ];

        $nurBeispiele = $branch !== null && $branch->underPrimitives();

        // ⚠️ *Und die Vorauswahl folgt mit: an einem Primitivknoten ist ein Wert ein `example`
        // ([D-675](../../../docs/NewConcept/90-decision-log.md)) — sein Wort: «an int würde ich aber
        // eher ein beispiel als eine vorgaben sehen».*
        $steht = $gewaehlt ?? ($nurBeispiele ? RecordType::Example : RecordType::standard());

        $optionen = [];

        foreach (RecordType::cases() as $art) {
            // ⚠️ *Ein Einstellungssatz entsteht beim ersten Schreiben, nie von Hand ([D-704](../../../docs/NewConcept/90-decision-log.md), [D-609](../../../docs/NewConcept/90-decision-log.md)).*
            if ($art === RecordType::Settings || ($nurBeispiele && $art === RecordType::User)) {
                continue;
            }

            $optionen[$art->value] = $worte[$art->value] ?? $art->value;
        }

        // ⚠️ **Der Hinweis steht an der Bedienung und nicht bloss im Kode**
        // ([D-654](../../../docs/NewConcept/90-decision-log.md)): *«der Unterschied ist, dass der
        // `default` eine Vorgabe macht, die auch bei der Eingabe verwendet werden soll — eine
        // Vorbelegung.»* **Umstellen aendert also, was mit kuenftigen Datensaetzen geschieht**, und
        // wer das an einer Zeile tut, muss es dort lesen koennen und nicht im Entscheidungsprotokoll.
        // ⚠️ *Der Satz steht nicht mehr **neben** der Auswahl, sondern hinter ihrem Fragezeichen
        // ([D-661](../../../docs/NewConcept/90-decision-log.md)) — er ist Erklärung und nicht
        // Auskunft, und in einer Tabellenzeile kostete er jede Zeile Platz.*
        $hinweis = $formId === ''
            ? ''
            : ' ' . HintMarkup::icon(
                __('Changing this changes what future records start with: a default presets them, an example does not.', 'taxmod')
            );

        // ⚠️ *Ohne `form="…"` schickt die Auswahl lautlos nichts, wenn sie ausserhalb ihres Formulars
        // steht — eine Tabellenzelle neben der Zelle mit dem `<form>`. Beim Anlegen steht sie **in**
        // ihrem Formular, dort bleibt das Attribut weg.*
        return '<label class="taxmod-record-type">'
            . '<span class="screen-reader-text">' . esc_html__('Kind of record', 'taxmod') . '</span>'
            . \Taxmod\WordPress\Draw\SelectMarkup::of('record_type', $optionen, $steht->value, false, $formId)
            . '</label>' . $hinweis . ' ';
    }

    // ⚠️ *Hier stand `belongsTo()`, der Zeichner der Spalte «Belongs to». Er ist mit ihr gegangen
    // (sein Wort: «die Spalte belongs to kann weg») — **eine Methode, die niemand ruft, ist toter
    // Kode**, und die Spalte selbst ist oben begründet.*

    /**
     * One rendered attribute in the record box.
     *
     * ⚠️ **The renderer's markup goes out as it is, and that is deliberate.** `CD-5` ends with
     * *escape on output*, and it has already happened: a renderer escapes with
     * {@see \Taxmod\Core\Renderer\Html::escape()} before returning, because markup that
     * left unescaped would have no second chance (`CD-1` bars it from `esc_html()`). **Escaping it
     * again here would print the tags instead of the field.** Everything this method adds around
     * it — names, types, words — is escaped in the ordinary way.
     *
     * ⚠️ **`no renderer` is shown, not hidden.** It means the chain named none and the type has no
     * default, which [R14b](../../../docs/NewConcept/30-renderer.md) says must look like the fault
     * it is rather than like a plain field.
     */
    /**
     * Which renderer drew what — a diagnostic beside the form, never inside it, **one line per record,
     * one entry per cell** ([D-711](../../../docs/NewConcept/90-decision-log.md), sein Wort: «je zelle»).
     *
     * ⚠️ **It earns its place by what it has caught.** In one afternoon: a `field` where a
     * `reference` belonged, every constant reading *no renderer*, a spinner offered for a supplier,
     * and eight settings rows drawn empty. **None of those was visible in the markup itself** —
     * only in the answer to *which renderer drew this*.
     *
     * ⚠️ *Bis zum 2026-09-10 hiess dieser Helfer `drawnBy()` und wurde von niemandem gerufen (TASK-085):
     * der Kern zeichnete, der Rand hatte die Worte, und keiner reichte dem anderen etwas. Jetzt gibt
     * {@see \Taxmod\Core\Service\Rendering::recordsAsTable()} je Satz seine gezeichneten Felder herauf.*
     *
     * @param list<array{id:int}>       $rows
     * @param list<list<RenderedField>> $perRow
     */
    private function drawnByPerCell(array $rows, array $perRow): string
    {
        $lines = '';

        foreach ($perRow as $i => $fields) {
            // ⚠️ *Die Filterzeile (Satz-Id 0, D-768) ist kein Satz — eine Diagnose «je Satz» nennt sie nicht.*
            if ((int) ($rows[$i]['id'] ?? 0) === 0) {
                continue;
            }

            $cells = [];

            foreach ($fields as $field) {
                $what = $field->hasNoRenderer()
                    ? '<strong class="taxmod-record-diagnostic-none">' . esc_html__('no renderer', 'taxmod') . '</strong>'
                    : esc_html(($field->type?->value ?? '—') . ' · ' . $field->rendererName);

                $cells[] = '<code>' . esc_html($field->relation->name) . '</code> — ' . $what
                    . ($field->isHidden() ? ' · ' . esc_html__('hidden by a setting', 'taxmod') : '');
            }

            $lines .= '<li class="taxmod-record-diagnostic-row"><strong>'
                /* translators: %d is the record id. */
                . esc_html(sprintf(__('#%d', 'taxmod'), (int) ($rows[$i]['id'] ?? 0)))
                . '</strong> · ' . ($cells === [] ? '—' : implode(' · ', $cells)) . '</li>';
        }

        return $lines === ''
            ? ''
            : '<ul class="taxmod-record-diagnostic-cells description">' . $lines . '</ul>';
    }

    // ------------------------------------------------------------------ acting

    /*
     * Hier stand `settingChain()` — die Kette, an deren letztes Glied eine Einstellung geschrieben
     * wurde ([D-381](../../../docs/NewConcept/90-decision-log.md)). **Mit der `settings`-Tabelle
     * ([D-579](../../../docs/NewConcept/90-decision-log.md)) ist auch die Kette gestrichen**: es
     * gibt keinen Schreiber mehr, der ein Ziel bräuchte.
     */

    /**
     * ⚠️ **Read once per request, not once per caller.** *Three places ask for the selected node and
     * measuring showed two of them hitting the database — the owner's ask was «simply make sure objects
     * are not loaded twice» ([D-455](../../../docs/NewConcept/90-decision-log.md)), and this is the
     * smaller half of it. The larger half was one shared {@see \Taxmod\WordPress\Plugin} store.*
     *
     * ⚠️ **Keyed on the requested id, and that is not belt-and-braces — the unkeyed version was a real
     * regression and the boundary run caught it in one minute.** *`preview-check` and `package7-check`
     * change `$_GET['taxmod_node']` between two renders of the same screen, so a memo that remembered
     * «already asked» handed back the **previous** node. One request has one query string in production;
     * a checker is a legitimate caller that does not, and **a memo must not outlive the thing it depends
     * on.***
     *
     * ⚠️ *The key is the raw id and not a null check on `$selected`, because **null is a real answer**:
     * no `taxmod_node`, or an id nothing answers to. Keying on the id keeps that answer cached too.*
     *
     * @var array<int, ?Node>
     */
    private array $selected = [];

    private function selectedFromRequest(): ?Node
    {
        if (! isset($_GET['taxmod_node'])) {
            return null;
        }

        $id = absint($_GET['taxmod_node']);

        return array_key_exists($id, $this->selected)
            ? $this->selected[$id]
            : $this->selected[$id] = $this->editor->find($id);
    }

    /**
     * The folded set this request carries — **`null` when it carries none**.
     *
     * ⚠️ **`null` and `[]` are two different states and the difference is the whole of
     * [list row 60](../../../docs/NewConcept/97-implementation-plan.md#the-working-list).** *`null` is
     * «nobody has folded anything on this page yet», which now means **everything folded**
     * ({@see \Taxmod\Core\Service\Tree::collapsedByDefault()}); `[]` is «somebody unfolded the last
     * branch», which has to stay unfolded. **Returning `[]` for a missing parameter would make the
     * two indistinguishable** — a person who deliberately opened the whole tree would find it shut
     * again on the next click.*
     *
     * ⚠️ **That is what {@see self::ALL_EXPANDED} is for.** *An empty list cannot be written into a
     * query string — `add_query_arg` and `array_filter` both drop an empty value, and one that
     * survived would still be read back as «absent» here. So the empty set travels as a word.*
     *
     * @return list<int>|null
     */
    private function collapsedFromRequest(): ?array
    {
        if (! isset($_GET['taxmod_collapsed'])) {
            return null;
        }

        $raw = sanitize_text_field(wp_unslash($_GET['taxmod_collapsed']));

        // ⚠️ *Die kurze Form (D-869) beginnt mit «z»: Abstände zur vorigen Nummer in Basis 36. Die alte Kommaliste gilt weiter — Lesezeichen
        // und Wächter tragen sie noch.*
        if (str_starts_with($raw, 'z')) {
            $ids  = [];
            $lauf = 0;

            foreach (explode('.', substr($raw, 1)) as $abstand) {
                $lauf  += (int) base_convert($abstand, 36, 10);
                $ids[] = $lauf;
            }

            return array_values(array_filter($ids));
        }

        // `absint()` turns the marker into 0 and `array_filter` drops it, so the deliberate empty
        // set arrives as an empty list rather than as a missing parameter.
        return array_values(array_filter(array_map('absint', explode(',', $raw))));
    }

    /**
     * Der Faltzustand, wie Links und Formulare ihn tragen — kurz: «z», dann die Abstände der sortierten Nummern in Basis 36.
     *
     * ⚠️ *Gemessen am 2026-09-19: dieselbe Liste von 83 zwölfstelligen Nummern stand 299-mal auf der Seite «CPUs», 259 von 1529 KB
     * ([D-869](../../../docs/NewConcept/90-decision-log.md), [D-818](../../../docs/NewConcept/90-decision-log.md)). Die Nummern liegen dicht
     * beieinander, also sind die Abstände kurz. Was gilt, ändert sich nicht — nur, wie es geschrieben wird. Die leere Menge bleibt das Wort
     * {@see self::ALL_EXPANDED}.*
     *
     * @param list<int> $ids
     */
    private static function foldState(array $ids): string
    {
        if ($ids === []) {
            return self::ALL_EXPANDED;
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);
        $vorher   = 0;
        $abstaende = [];

        foreach ($ids as $id) {
            $abstaende[] = base_convert((string) ($id - $vorher), 10, 36);
            $vorher      = $id;
        }

        return 'z' . implode('.', $abstaende);
    }

    /**
     * One row of the attribute table, saved — its name and how often it may occur.
     *
     * ⚠️ **Two acts behind one button, and each runs only where something changed.** The owner asked
     * for this shape on the settings side — *first the buttons at the top as the concept describes,
     * not every value on its own* — and a row with two independent submits has no answer to *what
     * does Enter do*. **Writing unconditionally would be worse than not offering the button**: every
     * click would land a changelog entry and a version bump for a row nobody touched, and
     * [D-349](../../../docs/NewConcept/90-decision-log.md)'s write count would stop meaning
     * *somebody changed this*.
     *
     * ⚠️ *The multiplicity is written through the ordinary settings path, so `D-312`'s narrowing rule
     * still applies and a widening is still refused by the core rather than here.*
     */
    private function saveField(int $id, int $relation, string $name, string $multiplicity, string $kind = '', bool $confirmed = false, string $readOnly = '', string $unique = ''): void
    {
        $existing = $this->editor->ownAttribute($id, $relation);

        // ⚠️ **`read_only` ist eine Spalte der Kante** ([D-714](../../../docs/NewConcept/90-decision-log.md)):
        // *der Schalter schickt `0` oder `1`; leer heisst «nicht gezeichnet» und lässt die Spalte stehen.*
        if ($readOnly !== '' && ($readOnly === '1') !== $existing->readOnly) {
            $existing = $this->editor->setReadOnly($id, $relation, $readOnly === '1');
        }

        // ⚠️ *«unique (eindeutig) … direkt an der kante» (D-735) — dieselbe Form wie `read_only`.*
        if ($unique !== '' && ($unique === '1') !== $existing->unique) {
            $existing = $this->editor->setUnique($id, $relation, $unique === '1');
        }

        // ⚠️ **Die Art wechselt — und wird ein Feld mit Benutzersätzen eine Einstellung, wandert nichts**
        // (TASK-066, [D-699](../../../docs/NewConcept/90-decision-log.md)). *Sein Wort: «einen hinweis
        // geben und der benutzer muss bestätigen die daten werden gelöscht und das setting bekommt
        // neue». Ohne Haken bleibt die Art, und die Seite sagt, was der Haken kostet; mit Haken gehen
        // die Sätze in den Schatten ([D-536](../../../docs/NewConcept/90-decision-log.md): umkehrbar),
        // dann wechselt die Art. Ein unbekanntes Wort ist keine Angabe, kein Fehler.*
        // ⚠️ *`setting` ist keine wählbare Art mehr ([D-715](../../../docs/NewConcept/90-decision-log.md)); ein solcher Wunsch wird überlesen.*
        $gewuenschteArt = $kind === '' || $kind === RelationKind::Setting->value ? null : RelationKind::tryFrom($kind);

        if ($gewuenschteArt !== null && $gewuenschteArt !== $existing->kind) {
            $betroffen = $gewuenschteArt === RelationKind::Setting && ! $existing->isSetting()
                ? $this->data->userRecordsHoldingValuesOn($id, $relation)
                : ['records' => 0, 'values' => 0];

            if ($betroffen['records'] > 0 && ! $confirmed) {
                $this->kindPendingAfterAct = implode(':', [$relation, $gewuenschteArt->value, $betroffen['records'], $betroffen['values']]);

                // ⚠️ *Ein Fehler des Kerns, den der Rand als Satz zeigt — wie jeder andere aus
                // {@see NotYetStorable}; die Weiterleitung trägt den wartenden Wechsel mit.*
                throw NotYetStorable::kindChangeNeedsConfirmation($existing->name, $betroffen['records'], $betroffen['values']);
            }

            if ($betroffen['records'] > 0) {
                $this->data->shadowUserRecordsHoldingValuesOn($id, $relation);
            }

            $existing = $this->editor->setKind($id, $relation, $gewuenschteArt);
        }

        if ($name !== '' && $name !== $existing->name) {
            $this->editor->renameField($id, $relation, $name);
        }

        if ($multiplicity === '') {
            return;
        }

        // ⚠️ **An die Kante geschrieben, nicht in die Settings-Tabelle** ([D-528](../../../docs/NewConcept/90-decision-log.md)).
        // *Der Vergleich davor braucht keine Auflösung mehr: die Kante trägt ihren Wert selbst, und es
        // gibt keine Kette, aus der er kommen könnte.*
        $gewuenscht = Multiplicity::tryFrom($multiplicity);

        // ⚠️ *Ein unbekannter Wert wird still verworfen und nicht geraten — die vier Konstanten sind
        // die ganze Liste ([D-351](../../../docs/NewConcept/90-decision-log.md)), und ein fünfter
        // Wert kommt nur aus einem manipulierten Formular.*
        if ($gewuenscht === null || $existing->multiplicity === $gewuenscht) {
            return;
        }

        $this->editor->setMultiplicity($id, $relation, $gewuenscht);
    }

    

    /**
     * Every label of one node, for one locale, in one act.
     *
     * ⚠️ **An empty field means *forget it here*, not *store an empty text*.** The two are different
     * ([D-020](../../../docs/NewConcept/90-decision-log.md)): a stored empty string would **end** the
     * fallback chain and the node would read as nameless, while an absent row lets the chain answer.
     * *So a cleared box removes the row, which is what clearing a box means.*
     *
     * ⚠️ *Written only where something changed, so a save on an untouched panel is not five writes and
     * five changelog entries — the same reasoning as the attribute row's.*
     *
     * ⚠️ **Since the texts travel with the page save, «unchanged» carries the whole weight of that
     * sentence.** *A text field always submits, empty or not — the same shape of trap the settings
     * panel had with a switch that always sends `0` or `1`
     * ([D-392](../../../docs/NewConcept/90-decision-log.md)), where every untouched switch counted as
     * changed and wrote `persistent=false` onto every node somebody opened. Here the comparison is
     * against what is **stored in this locale** and not against what the chain answers, which is the
     * one right yardstick: the chain's answer is the field's **placeholder**, so treating it as the
     * value would write the fallback into a row on the first save of any page.*
     *
     * ⚠️ **An empty field where a row exists **removes** it, and that is D-384 rather than a
     * refinement.** *It was written as `put(…, '')`, which stores a row that says nothing — and the
     * fallback reader only survives it because it happens to skip empty texts. Measured before the
     * change: 46 label rows, **0** of them empty, so nothing existing depends on the old shape.*
     */
    /**
     * Ob die Rolle `name` in dieser Sprache dem **Namensfeld** des Knotens gehört und nicht der
     * Beschriftungsmaske.
     *
     * ⚠️ **Zwei Felder für denselben Text sind ein Feld zu viel** (TASK-019, D-646). *Seit der Name
     * sprachabhängig ist, ist er eine Beschriftung wie jede andere — **in der Standardsprache steht er
     * aber schon im Namensfeld oben**. Stünde er zusätzlich hier, schriebe das eine das andere
     * stillschweigend zurück, weil beide Masken in einem POST gespeichert werden.*
     *
     * ⚠️ *In **jeder anderen** Sprache gehört er hierher, und das ist der ganze Zweck von D-646:
     * «sonst schaltet man die Sprache um und alle Knoten haben noch den gleichen Namen».*
     *
     * ⚠️ **Seit [D-1577](../../../docs/NewConcept/90-decision-log.md) schreibt das Namensfeld in die gewählte Sprache, nicht in die
     * Standardsprache** — also gehört ihm der Name in genau dieser Sprache. *Hier stand die Standardsprache: bei Admin de_DE und Standard
     * en_US schrieb das Namensfeld «petrol», die Maske darunter im selben POST ihren alten Text zurück (Befund 02.12., kopiertes «Grün»).*
     */
    private static function nameBelongsToTheNodeField(SeededRole $role, string $locale): bool
    {
        return $role === SeededRole::Name && $locale === SettingsScreen::requestedLocale();
    }

    private function saveLabels(int $nodeId, string $locale): void
    {
        $submitted = isset($_POST[self::LABEL_FIELD]) && is_array($_POST[self::LABEL_FIELD])
            ? wp_unslash($_POST[self::LABEL_FIELD])
            : [];

        $stored = [];

        foreach ($this->labels->storedFor($nodeId, IdentitySpace::Node) as $label) {
            if ($label->locale === $locale) {
                $stored[$label->role->value] = $label->text;
            }
        }

        foreach (SeededRole::cases() as $role) {
            if (! array_key_exists($role->value, $submitted) || self::nameBelongsToTheNodeField($role, $locale)) {
                continue;
            }

            $text   = sanitize_textarea_field((string) $submitted[$role->value]);
            $before = $stored[$role->value] ?? null;

            if ($text === (string) $before) {
                continue;
            }

            $label = new Label($nodeId, IdentitySpace::Node, $role, Label::BASE_NUMBER, $locale, $text);

            if ($text === '') {
                $this->labels->forget($label);

                continue;
            }

            $this->labels->put($label);
        }
    }

    /**
     * A heading with its explanation folded into a question mark.
     *
     * The owner: *banish the text into a question-mark icon and make it user-friendly.* ⚠️ **Two
     * asks, and the second is the one that matters.** Hiding a sentence saves a line; the sentences
     * themselves were written for somebody who had read the concept — *each value is drawn by the
     * renderer its key asks for; the chain runs installation → model root → ancestors → node* is
     * true and it is not an explanation. **So they were rewritten as well as tucked away.**
     *
     * ⚠️ **A `title`, not a panel that opens.** The text is a hint and nothing depends on reading
     * it; a disclosure would add a thing to click on every heading of the screen. *And the icon is a
     * Dashicon for the same reason the bin is ([D-380](../../../docs/NewConcept/90-decision-log.md)):
     * `?` as a character is a hairline beside a 17px glyph.*
     *
     * ⚠️ *Not a renderer, and `R1` is not bent: this shows no model data. It is a **software string**
     * belonging to the boundary (`AR-2`) — the same class of thing as the word on a button.*
     */
    private function heading(string $text, string $hint, string $level = 'h3'): string
    {
        return '<' . $level . ' class="taxmod-heading-with-hint">'
            // ⚠️ *Hier stand das Fragezeichen **von Hand hingeschrieben**, und es war die einzige
            // Stelle, die es hatte. Seit [D-661](../../../docs/NewConcept/90-decision-log.md) ist es
            // die allgemeine Lösung, also gehört das Wissen darüber, wie so ein Zeichen aussieht, in
            // {@see HintMarkup} und nicht in eine Überschriftenmethode.*
            . HintMarkup::behind(esc_html($text), $hint)
            . '</' . $level . '>';
    }

    

    /**
     * Which act was clicked, whether it named a key or not.
     *
     * ⚠️ **A settings row's act submits as `do[<key>]`** and everything else as plain `do`
     * ([D-392](../../../docs/NewConcept/90-decision-log.md)). One form holds the whole panel now, so
     * the key cannot ride in a hidden field — a single field could only say one row.
     */
    /**
     * Das neue Ziel eines Feldes, wie der Dialog «Change type» es schickt: das Radio `retarget_<Kante>`.
     *
     * ⚠️ **Gefehlt seit dem Commit, der den Akt einführte** — der Rand rief eine Methode, die es nie gab; jeder
     * Klick endete stumm. *Sein Befund am 2026-09-11: «change type button macht nichts».* Gelesen wie das Ziel
     * beim Verschieben (`CD-5`): eine Zahl, sonst null — und null lässt den Kern den fehlenden Knoten benennen.
     */
    private function retargetTo(int $relation): int
    {
        return isset($_POST['retarget_' . $relation]) ? absint($_POST['retarget_' . $relation]) : 0;
    }

    private function submittedAct(): string
    {
        $raw = $_POST['do'] ?? '';

        if (is_array($raw)) {
            $raw = reset($raw);
        }

        return sanitize_key(wp_unslash((string) $raw));
    }

    /**
     * Everything the node page holds — its name, its settings and its texts — in one act.
     *
     * The owner, 2026-08-28: *labels should be saved with the page too.*
     *
     * ⚠️ **One method because it is one act, not because the two writes are alike.** The bracket that
     * gives a change its number is around the whole POST ([D-470](../../../docs/NewConcept/90-decision-log.md)),
     * so a rename, a setting and a text saved together already share one `change_group_id` — *what
     * this method adds is that they are saved together at all.*
     *
     * ⚠️ **The order is settings first and it matters for exactly one thing:** a bounding setting may
     * only be narrowed and the core refuses ([D-312](../../../docs/NewConcept/90-decision-log.md)), so
     * a refusal stops the act before the texts are written. *That is the interim `saveSettings()`
     * already documents — failing loudly on a partial batch — and putting the labels after it keeps
     * one rule for the whole page instead of two.*
     *
     * ⚠️ *`$locale` comes from a hidden field and not from the URL: the page is saved by a `POST` to
     * `admin-post.php`, which never sees the `taxmod_locale` the panel was drawn with.*
     */
    private function saveNodePage(int $nodeId, int $relationId, string $name, string $locale): string
    {
        $this->saveSettings($nodeId, $relationId, $name);
        $this->saveFieldRows($nodeId);
        $geschrieben = $this->saveAttributes($nodeId) + $this->saveListEntries($nodeId) + $this->saveSetMembers($nodeId) + $this->saveAddons($nodeId);
        $this->saveLabels($nodeId, $locale);

        // ⚠️ **Der Akt sagt, was er getan hat** ([D-683](../../../docs/NewConcept/90-decision-log.md)).
        // *Sein Wort: «das problem mit dem nicht speichern ist nun schon öffters aufgetreten wie
        // behebst du das». **Ein «ok», das «geschrieben» und «nichts gefunden» gleich aussehen
        // lässt, ist der Grund, warum diese Klasse von Fehler so lange lebt** — sie zeigt sich erst
        // beim nächsten Aufruf, und dann weiss niemand mehr, was abgeschickt wurde.*
        return $geschrieben === 0
            ? 'ok'
            : sprintf(
                /* translators: %d is the number of settings written. */
                _n('Saved — %d setting written.', 'Saved — %d settings written.', $geschrieben, 'taxmod'),
                $geschrieben
            );
    }

    /**
     * Die Feldzeilen des Knotens — Name und «wie oft» — mit der Seite gespeichert.
     *
     * ⚠️ **Auf seinen Befund, und es war kein Rechenfehler, sondern ein fehlender Leser:** *«in Display
     * Option hatte ich für Converter die `1..1`-Beziehung angegeben, das ist falsch, ich wollte es in
     * `0..1` ändern, kann es aber nicht mit dem Speichern-Knopf in der Seite speichern.»* **Die Angabe
     * lag im Formular der Zeile und wurde nur von der Diskette der Zeile abgeschickt** — der
     * Seiten-Knopf sah sie nie.
     *
     * ⚠️ **Und es ist sein alter Wunsch, jetzt fällig:** *«Save in Fields sollte eigentlich auch über die
     * Seite gehen».* Er lag zurückgestellt, weil ein `required` in einer von sechzig Zeilen das Speichern
     * der ganzen Seite gesperrt hätte — *diese Sperre ist weg
     * ([Zeile 94](../../../docs/NewConcept/97-implementation-plan.md#the-working-list)), also geht es.*
     *
     * ⚠️ **Nur eigene Kanten** ([D-376](../../../docs/NewConcept/90-decision-log.md)): *eine geerbte
     * gehört dem Vorfahren, und {@see \Taxmod\Core\Service\ModelEditor::ownAttribute()} verweigert sie —
     * die Zeile zeichnet sie gar nicht bedienbar, aber ein verändertes Formular darf es auch nicht
     * (`CD-5`).*
     *
     * ⚠️ *Geschrieben wird je Zeile nur, was sich geändert hat — {@see self::saveField()} entscheidet
     * das, und damit landet ein Speichern auf einer unberührten Tabelle nicht als sechzig Einträge im
     * Änderungsbuch.*
     */
    private function saveFieldRows(int $nodeId): void
    {
        $namen = isset($_POST[self::NAME_FIELD]) && is_array($_POST[self::NAME_FIELD])
            ? wp_unslash($_POST[self::NAME_FIELD])
            : [];

        $angaben = isset($_POST[self::ROW_SETTING_FIELD]) && is_array($_POST[self::ROW_SETTING_FIELD])
            ? wp_unslash($_POST[self::ROW_SETTING_FIELD])
            : [];

        if ($namen === [] && $angaben === []) {
            return;
        }

        foreach ($this->editor->fieldsOf($nodeId) as $kante) {
            // ⚠️ **Die Einstellungen einer geerbten Kante werden hier trotzdem geschrieben**
            // ([D-015](../../../docs/NewConcept/90-decision-log.md),
            // [D-602](../../../docs/NewConcept/90-decision-log.md): näher schlägt ferner).
            //
            // ⚠️ **Hier stand ein `continue` für jede geerbte Kante, und das war die Ursache seines
            // ganzen Fehlerbündels vom 2026-09-07:** *«with without label wurd auch nicht
            // mitgespiechert ich musste es erst umstellen obwohl ich rendere umgestellt hatte».* **Die
            // `renderer`-Kante ist an `Root` erklärt** — an jedem anderen Knoten also geerbt —, und
            // damit wurde **jede** Einstellung, die durch diese Einstellungsbereich kam, stillschweigend
            // weggeworfen. *Auch die Zählung aus [D-683](../../../docs/NewConcept/90-decision-log.md)
            // sah es nicht: sie sitzt in einem anderen Leser.*
            //
            // ⚠️ *Was am Besitz hängen **bleibt**, ist der Name und «wie oft»: beides gehört der
            // Kante, und eine geerbte Kante gehört dem Vorfahren
            // ([D-376](../../../docs/NewConcept/90-decision-log.md)). **Eine Einstellung gehört
            // dagegen der Stelle.***
            $eigene = $kante->fromNodeId === $nodeId;

            $this->saveUseSiteSettings($nodeId, $kante, is_array($angaben[$kante->id] ?? null) ? $angaben[$kante->id] : []);

            if (! $eigene) {
                continue;
            }

            $name = isset($namen[$kante->id]) && ! is_array($namen[$kante->id])
                ? sanitize_text_field((string) $namen[$kante->id])
                : '';

            $wieOft = isset($angaben[$kante->id][EdgeColumn::MULTIPLICITY])
                && ! is_array($angaben[$kante->id][EdgeColumn::MULTIPLICITY])
                ? sanitize_text_field((string) $angaben[$kante->id][EdgeColumn::MULTIPLICITY])
                : '';

            // ⚠️ **`read_only` ist eine Spalte der Kante** ([D-714](../../../docs/NewConcept/90-decision-log.md)):
            // *der Schalter schickt `0` oder `1`; nichts heisst «nicht gezeichnet», also nicht anfassen.*
            $nurLesen = isset($angaben[$kante->id][EdgeColumn::READ_ONLY])
                && ! is_array($angaben[$kante->id][EdgeColumn::READ_ONLY])
                ? sanitize_text_field((string) $angaben[$kante->id][EdgeColumn::READ_ONLY])
                : '';
            $eindeutig = isset($angaben[$kante->id][EdgeColumn::UNIQUE])
                && ! is_array($angaben[$kante->id][EdgeColumn::UNIQUE])
                ? sanitize_text_field((string) $angaben[$kante->id][EdgeColumn::UNIQUE])
                : '';

            // ⚠️ **Alles ausser «wie oft» ist eine Einstellung dieser Verwendungsstelle**
            // ([`INF-011`](../../../docs/pakete/modelltabellen/inbox.md)). *Gezeichnet wurden sie
            // längst — als **Feldzeilen im Settings-Block**, wie
            // [D-520](../../../docs/NewConcept/90-decision-log.md) es verlangt —, angenommen hat sie
            // niemand: diese Schleife las genau einen Schlüssel und liess die übrigen fallen. **Ein
            // Steuerelement, das man bedienen kann und das nichts bewirkt**, ist derselbe Mangel, den
            // der Eigentümer am Renderer gefunden hat.*
            //
            // ⚠️ *«wie oft» geht weiter seinen eigenen Weg: es ist eine **Spalte** der Kante
            // ([D-351](../../../docs/NewConcept/90-decision-log.md)) und keine Zeile in einem Satz.*
            // ⚠️ *Die Art aus der Zeile (TASK-066) — dieselbe Adresse wie «wie oft», neben ihr.*
            $art = isset($angaben[$kante->id][Rendering::KIND_KEY]) && ! is_array($angaben[$kante->id][Rendering::KIND_KEY])
                ? sanitize_key((string) $angaben[$kante->id][Rendering::KIND_KEY])
                : '';

            if ($name === '' && $wieOft === '' && $art === '' && $nurLesen === '') {
                continue;
            }

            // ⚠️ *Der Haken «ich bestätige» aus D-699 — neben der Art, unter demselben Namen.*
            $bestaetigt = ! empty($angaben[$kante->id][Rendering::KIND_CONFIRM_KEY]) && ! is_array($angaben[$kante->id][Rendering::KIND_CONFIRM_KEY]);

            $this->saveField($nodeId, $kante->id, $name, $wieOft, $art, $bestaetigt, $nurLesen, $eindeutig);
        }
    }

    /**
     * Die Angaben **einer Feldzeile** annehmen — die Einstellungen dieser einen Verwendungsstelle.
     *
     * ⚠️ **Das fehlende Gegenstück zum Leser** ({@see \Taxmod\Core\Service\ModelValues::forUseSite()}).
     * *`label_role` an `Einheitenwert.prefix`, `converter` an einem Feld: der Leser sucht sie im Satz
     * des Besitzers unter `<Verwendungsstelle>.<Einstellungskante>`, und geschrieben hat sie zuletzt
     * `Settings::put()` in die mit [D-579](../../../docs/NewConcept/90-decision-log.md) gestrichene
     * Tabelle.*
     *
     * ⚠️ **Keine zweite Einstellungsbereich** ([D-520](../../../docs/NewConcept/90-decision-log.md)): *die Angaben
     * stehen als Feldzeilen im Settings-Block und kommen unter der Adresse an, die diese Zeilen schon
     * zeichnen. **Hier entsteht kein neues Steuerelement**, nur der Weg, den das gezeichnete nimmt.*
     *
     * ⚠️ **Der Schlüssel wird nachgeschlagen und nicht geglaubt** (`CD-5`): *nur eine
     * Einstellungskante, die das Ziel dieser Stelle wirklich trägt, darf geschrieben werden — sonst
     * schriebe ein verändertes Formular an eine Adresse, die niemand liest.*
     *
     * ⚠️ *Ein leerer Wert **löscht**, wie überall sonst auf dieser Seite: er kommt nur an, wenn ein
     * Steuerelement dastand, und «nichts» ist eine Wahl
     * ([D-232](../../../docs/NewConcept/90-decision-log.md)s dritter Zustand).*
     *
     * @param array<array-key, mixed> $angaben Schlüssel ⇒ eingereichter Text.
     */

    private function saveUseSiteSettings(int $nodeId, Relation $useSite, array $angaben): void
    {
        // ⚠️ **Zwei Adressen, und der Ort des Bereichs sagt welche** ([D-685](../../../docs/NewConcept/90-decision-log.md)).
        //
        // ⚠️ *Seine Unterscheidung, wörtlich: «wir haben einstellungen am knoten und wir haben
        // einstellungen an der kante die die des knoten überschreiben». **Der Bereich unter einer
        // Einstellungszeile ist die erste Art** — «wenn *dieser Knoten* gezeichnet wird, zeig das
        // Label» —, der unter einer Feldzeile die zweite.*
        //
        // ⚠️ **Hier ging beides durch den Kanten-Schreiber, und der kennt keinen Knoten**
        // ({@see DataEntry::putSettingAtUseSite()} nimmt nur eine Kantennummer). *Die
        // `renderer`-Kante ist an `Root` erklärt — der Wert landete also **an Root, für alle**, oder
        // gar nicht. Sein Befund: «with without label wurd auch nicht mitgespiechert».*

        $geltendAnDerStelle = $this->rendering->settingsForUseSites([$useSite])[$useSite->id] ?? [];
        $hakenAnDerStelle   = isset($_POST[self::ROW_SETTING_FIELD . '_override'][$useSite->id])
            && is_array($_POST[self::ROW_SETTING_FIELD . '_override'][$useSite->id])
            ? wp_unslash($_POST[self::ROW_SETTING_FIELD . '_override'][$useSite->id])
            : [];

        foreach ($angaben as $schluessel => $roh) {
            $key = sanitize_key((string) $schluessel);

            // «wie oft» ist eine Spalte der Kante und wird von saveField() geschrieben.

            // ⚠️ *Die Spalten der Kante und die Art gehen ihren eigenen Weg ({@see self::saveField()}) —
            // sie sind keine Einstellungen und landen in keinem Satz ([D-713](../../../docs/NewConcept/90-decision-log.md),
            // [D-714](../../../docs/NewConcept/90-decision-log.md)).*
            if (EdgeColumn::isOne((string) $key) || $key === Rendering::KIND_KEY || $key === Rendering::KIND_CONFIRM_KEY || is_array($roh)) {
                continue;
            }

            // ⚠️ **Ein Attribut aus dem Vertrag wird an der Kante überschrieben** (Schritt 5 des
            // Bauplans, Anforderung 5.1, 5.2): *eine Zeile mit `kante_id`, nur wenn jemand sie setzt —
            // eine geerbte, gesperrte Zeile braucht den Haken «hier überschreibe ich».*
            $ziel = $this->attributes === null ? null : $this->editor->find($useSite->toNodeId);

            if ($ziel !== null && $this->attributes->knows($ziel, $key, $useSite)) {
                $angabe = $geltendAnDerStelle[$key] ?? null;

                if ($angabe !== null && $angabe->isLocked() && empty($hakenAnDerStelle[$schluessel])) {
                    continue;
                }

                // ⚠️ *Gesperrt und angehakt heisst «hier festhalten», auch mit dem geerbten Wert (D-798) — sein Befund: «override renderer
                // does not save».*
                $this->attributes->put(
                    $ziel,
                    $key,
                    sanitize_text_field((string) $roh),
                    $useSite,
                    holdHere: $angabe !== null && $angabe->isLocked() && ! empty($hakenAnDerStelle[$schluessel])
                );

                continue;
            }

        }

        // ⚠️ **Die Glieder zuletzt** (Schritt 6 des Bauplans). *Die Maske schickt den Wähler und die Glieder in
        // einem Formular; der Wähler nennt das erste aktive Glied von vorhin. Erst er — er ist dann ein
        // Nichts-tun —, dann die Schalter und Stellen. Andersherum sähe der Wähler nach dem Umordnen ein
        // fremdes erstes Glied und ersetzte die Liste. Gemessen am 2026-09-11.*
        $this->saveListEntries($nodeId, $useSite);
        $this->saveSetMembers($nodeId, $useSite);
        $this->saveAddons($nodeId, $useSite);
    }

    /**
     * Die Zusatzfunktionen einer Stelle: `<prefix>_addons[<glied>][name|fields]` in der Reihenfolge der Liste, dazu `[present]`
     * ([D-845](../../../docs/NewConcept/90-decision-log.md)). Ohne `present` wurde die Liste nicht gezeichnet — dann bleibt alles, wie es ist.
     *
     * ⚠️ *Die Namen werden nicht geglaubt (`CD-5`): der Kern kennt nur Funktionen seiner Registratur und nur Felder ihrer Klasse.*
     *
     * @return int 1, wenn die Liste geschrieben wurde.
     */
    private function saveAddons(int $nodeId, ?Relation $useSite = null): int
    {
        $feld = $useSite === null ? self::SETTING_FIELD . '_addons' : self::ROW_SETTING_FIELD . '_addons';
        $roh  = $useSite === null ? ($_POST[$feld] ?? null) : ($_POST[$feld][$useSite->id] ?? null);

        if ($this->attributes === null || ! is_array($roh) || empty($roh['present'])) {
            return 0;
        }

        $node = $this->editor->find($useSite === null ? $nodeId : $useSite->toNodeId);

        if ($node === null || ! $this->attributes->knows($node, \Taxmod\Core\Addon\AddonRegistry::ATTRIBUTE, $useSite)) {
            return 0;
        }

        $gewollt = [];

        foreach (wp_unslash($roh) as $glied => $angabe) {
            if ($glied === 'present' || ! is_array($angabe)) {
                continue;
            }

            $felder = [];

            foreach (is_array($angabe['fields'] ?? null) ? $angabe['fields'] : [] as $name => $wert) {
                if (! is_array($wert)) {
                    $felder[sanitize_key((string) $name)] = sanitize_text_field((string) $wert);
                }
            }

            $gewollt[] = ['name' => sanitize_key((string) ($angabe['name'] ?? '')), 'fields' => $felder];
        }

        if (! $this->attributes->putAddons($node, $gewollt, $useSite)) {
            return 0;
        }

        if ($useSite !== null) {
            $this->formulaChanged($useSite);
        }

        return 1;
    }

    /** Der Schreiber der gerechneten Felder ([D-1022](../../../docs/NewConcept/90-decision-log.md)); ohne ihn wird nach einer Formel nichts gerechnet. */
    private ?\Taxmod\Core\Service\CalculationWriter $calculations = null;

    public function withCalculations(\Taxmod\Core\Service\CalculationWriter $calculations): self
    {
        $this->calculations = $calculations;

        return $this;
    }

    /**
     * Die Zusatzfunktionen einer Verwendungsstelle setzen, wie die Maske sie schickt — für die Fähigkeit `taxmod/apply`
     * ([D-1022](../../../docs/NewConcept/90-decision-log.md)).
     *
     * @param list<array{name?: string, fields?: array<string, string>}> $addons
     */
    public function setAddons(int $nodeId, array $addons, ?int $fieldId = null): bool
    {
        $knoten = $this->editor->find($nodeId) ?? throw new \InvalidArgumentException("No node {$nodeId}.");
        $kante  = $fieldId === null ? null : ($this->editor->relationById($fieldId) ?? throw new \InvalidArgumentException("No field {$fieldId}."));

        if ($this->attributes === null) {
            throw new \RuntimeException('Settings cannot be written here.');
        }

        $geschrieben = $this->attributes->putAddons($knoten, $addons, $kante);

        // ⚠️ *Auch ohne Änderung wird neu gerechnet: dieselbe Formel noch einmal zu schicken ist der Weg, den Bestand nachzurechnen
        // (gebraucht am 2026-10-29, als 0.1.93 die Wahl zwischen doppelten Werten änderte).*
        if ($kante !== null) {
            $this->formulaChanged($kante);
        }

        return $geschrieben;
    }

    /**
     * Nach geänderten Rechenschritten: das Feld ist gesperrt, solange es gerechnet wird, und jeder Satz wird neu gerechnet.
     *
     * ⚠️ *Sein Wort zum gerechneten Feld steht im Konzept als «read-only for the user» ([D-043](../../../docs/NewConcept/90-decision-log.md));
     * die Sperre folgt den Schritten, damit Formel und Sperre nicht auseinanderlaufen.*
     */
    private function formulaChanged(Relation $kante): void
    {
        if ($this->calculations === null) {
            return;
        }

        $gerechnet = $this->calculations->stepsOf($kante) !== [];

        if ($kante->readOnly !== $gerechnet) {
            $this->editor->setReadOnly($kante->fromNodeId, $kante->id, $gerechnet);
        }

        if ($gerechnet) {
            // D-1633: the recalculation of every record writes records only — the model holds, its reads stay remembered.
            \Taxmod\WordPress\Persistence\Query::whileModelHolds(fn (): int => $this->calculations->refreshNode($kante->fromNodeId));
        }
    }

    /**
     * Die Werte, die in einem **Teil** eingegeben wurden — adressiert über seine Satz-Id.
     *
     * ⚠️ **Die Satz-Id ist die Adresse, und das ist seine Lehre.** *Zweimal hat er mich gestossen —
     * «warum wieder path? verstehe ich nicht» und «arbeitest auf einmal mit Pfaden anstatt mit den Ids,
     * die wir haben» — und als es dastand: «siehst du, Satz-Id».*
     *
     * ⚠️ **Sie ist eindeutig, wo eine Kette es nicht wäre:** *bei mehreren Teilen
     * ([D-548](../../../docs/NewConcept/90-decision-log.md), für das Farbschema) tragen alle **dieselben**
     * Kanten — nur der Satz unterscheidet sie.*
     *
     * ⚠️ **Und die Id aus dem Formular wird nicht geglaubt** (`CD-5`). *Erlaubt ist nur ein Teil, den
     * dieser Knoten wirklich hat, und darin nur eine Kante, die dem Knoten des Teils gehört. Sonst
     * könnte ein verändertes Formular in einen fremden Datensatz schreiben.*
     */

    /**
     * Every setting on the panel, written in one act.
     *
     * The owner: *the save button goes in the page header* — so there is no single key to write, and
     * the panel submits every control it drew.
     *
     * ⚠️ **Only what changed is written.** A save on an untouched panel would otherwise land a
     * changelog entry per key, and [D-349](../../../docs/NewConcept/90-decision-log.md)'s write count
     * would stop meaning *somebody changed this*.
     *
     * ⚠️ **A field that is absent is not the same as one that is empty.** A `select` that is disabled
     * — R28–R32's greyed control — submits **nothing**, and treating that as *set it to nothing* would
     * wipe a value by drawing the row. *So only keys actually present are considered.*
     *
     * ⚠️ **A refusal on one key does not silently pass.** A bounding setting may only be narrowed
     * ([D-312](../../../docs/NewConcept/90-decision-log.md)), so the core can refuse one of thirty —
     * the first refusal is reported and the rest of the batch is abandoned. *What a page-level save
     * should do with a partial batch is genuinely undecided and is on the roadmap; failing loudly is
     * the honest interim rather than writing twenty-nine and mentioning none.*
     */
    /**
     * Die Attribute des Knotens aus dem Einstellungsbereich schreiben — `taxmod_setting[<attribut>]`
     * (Schritt 5 des Bauplans, [D-712](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Der Schlüssel wird nachgeschlagen und nicht geglaubt (`CD-5`): nur ein Attribut, das der
     * Vertrag an diesem Knoten kennt, wird geschrieben. Was der Vertrag nicht kennt, wird
     * übergangen — es ist kein Fehler, dass ein altes Formular noch Kantennummern schickt.*
     *
     * @return int Wie viele Werte geschrieben wurden.
     */
    private function saveAttributes(int $nodeId): int
    {
        if ($this->attributes === null || ! isset($_POST[self::SETTING_FIELD]) || ! is_array($_POST[self::SETTING_FIELD])) {
            return 0;
        }

        $node = $this->editor->find($nodeId);

        if ($node === null) {
            return 0;
        }

        $geschrieben = 0;

        foreach (wp_unslash($_POST[self::SETTING_FIELD]) as $schluessel => $roh) {
            $attribut = sanitize_key((string) $schluessel);

            if (is_array($roh) || $attribut === '' || ! $this->attributes->knows($node, $attribut)) {
                continue;
            }

            if ($this->attributes->put($node, $attribut, sanitize_text_field((string) $roh))) {
                $geschrieben++;
            }
        }

        return $geschrieben;
    }

    /**
     * Die Glieder der Listen am Knoten schalten und ordnen — `taxmod_setting_list[<attribut>][<zeile>]`
     * (Schritt 6 des Bauplans). Der Kern vergleicht; nur Geändertes wird geschrieben.
     *
     * @return int Wie viele Glieder geschrieben wurden.
     */
    /**
     * Die Schalterkaskade einer Verweisliste: `<prefix>_set[<attribut>][<knoten>] = 0|1` je Kandidat
     * ([D-732](../../../docs/NewConcept/90-decision-log.md)) — gesetzt wird die Menge der Einsen.
     */
    private function saveSetMembers(int $nodeId, ?Relation $useSite = null): int
    {
        $feld = $useSite === null ? self::SETTING_FIELD . '_set' : self::ROW_SETTING_FIELD . '_set';
        $roh  = $useSite === null ? ($_POST[$feld] ?? null) : ($_POST[$feld][$useSite->id] ?? null);

        if ($this->attributes === null || ! is_array($roh)) {
            return 0;
        }

        $node = $this->editor->find($useSite === null ? $nodeId : $useSite->toNodeId);

        if ($node === null) {
            return 0;
        }

        $geschrieben = 0;

        foreach (wp_unslash($roh) as $schluessel => $schalter) {
            $attribut = sanitize_key((string) $schluessel);

            if ($attribut === '' || ! is_array($schalter) || ! $this->attributes->knows($node, $attribut, $useSite)) {
                continue;
            }

            $gewollt = [];

            foreach ($schalter as $knoten => $an) {
                if (ctype_digit((string) $knoten) && (string) $an === '1') {
                    $gewollt[] = (int) $knoten;
                }

                // ⚠️ *Das Auswahlfeld «hinzufügen» (D-799): ohne Skript gewählt und mit der Seite gespeichert, kommt es als `[add]` an.*
                if ((string) $knoten === 'add' && ctype_digit((string) $an)) {
                    $gewollt[] = (int) $an;
                }
            }

            $geschrieben += $this->attributes->setMembers($node, $attribut, $gewollt, $useSite);
        }

        return $geschrieben;
    }

    private function saveListEntries(int $nodeId, ?Relation $useSite = null): int
    {
        $feld = $useSite === null ? self::SETTING_FIELD . '_list' : self::ROW_SETTING_FIELD . '_list';
        $roh  = $useSite === null ? ($_POST[$feld] ?? null) : ($_POST[$feld][$useSite->id] ?? null);

        if ($this->attributes === null || ! is_array($roh)) {
            return 0;
        }

        $node = $this->editor->find($useSite === null ? $nodeId : $useSite->toNodeId);

        if ($node === null) {
            return 0;
        }

        $geschrieben = 0;

        foreach (wp_unslash($roh) as $schluessel => $glieder) {
            $attribut = sanitize_key((string) $schluessel);

            if ($attribut === '' || ! is_array($glieder) || ! $this->attributes->knows($node, $attribut, $useSite)) {
                continue;
            }

            foreach ($glieder as $zeile => $angabe) {
                if (! ctype_digit((string) $zeile) || ! is_array($angabe)) {
                    continue;
                }

                $aktiv    = isset($angabe['aktiv']) ? (string) $angabe['aktiv'] === '1' : null;
                $position = isset($angabe['position']) && is_numeric((string) $angabe['position']) ? max(0, (int) $angabe['position']) : null;

                if ($this->attributes->setListEntry($node, $attribut, (int) $zeile, $aktiv, $position, $useSite)) {
                    $geschrieben++;
                }
            }
        }

        return $geschrieben;
    }

    private function saveSettings(int $nodeId, int $relationId, string $name = ''): void
    {
        // ⚠️ **The page save writes the name too, and forgetting that was a regression I shipped.**
        // [D-392](../../../docs/NewConcept/90-decision-log.md) put the name field inside this form and
        // dropped `Rename`; this method only ever read `taxmod_setting[…]`, so **the name arrived and
        // was thrown away**. The owner found it in one try: *changing and saving a node name does not
        // work at the moment — name not in the form?* **It was in the form; nothing read it.**
        //
        // ⚠️ *Only for a node. An **relation**'s name is `save_attribute`'s business, and only where the
        // attribute is declared ([D-376](../../../docs/NewConcept/90-decision-log.md)) — renaming an
        // inherited one from a descendant would rename it for everybody, silently.*
        // ⚠️ **Der Klassenwechsel kommt mit der Seite** ([D-733](../../../docs/NewConcept/90-decision-log.md)): *erst der Knoten,
        // dann fallen die Einstellungen, die der neue Vertrag nicht erklärt — «gehen dabei verloren», sein Wort.*
        $klasse = $this->requestedClass();

        if ($relationId === 0 && $klasse !== null && ($vorher = $this->editor->find($nodeId)) !== null && $vorher->klasse !== $klasse) {
            $gewechselt = $this->editor->changeClass($nodeId, $klasse);
            $this->attributes?->dropWhatDoesNotApply($gewechselt);
        }

        if ($relationId === 0 && $name !== '') {
            $node = $this->editor->find($nodeId);

            // ⚠️ *Only when it actually differs.* A page save posts the name every time, and renaming
            // a node to what it already is would write a changelog entry per save — «renamed» twenty
            // times with nothing renamed.
            if ($node !== null && $node->name !== $name) {
                $this->editor->rename($nodeId, $name);
            }
        }

        // ⚠️ **Hier stand der Schreiber der Renderer-Wahl über den Schlüssel** (TASK-052, TASK-057).
        // *Er gehörte zum eigenen Block, und beide sind mit [D-644](../../../docs/NewConcept/90-decision-log.md)
        // gefallen. **Geschrieben wird jetzt über die Kante**, wie bei jeder anderen Einstellung —
        // {@see self::saveSettingValues()} schlüsselt über `fieldsOf()`, und die Einstellungskante
        // `renderer` ist eine davon.*
        //
        // ⚠️ **Hier stand der Schreiber der `settings`-Tabelle**, der jeden geaenderten Wert der
        // Einstellungsbereich in eine Zeile schrieb. *Die Tabelle ist mit [D-579](../../../docs/NewConcept/90-decision-log.md)
        // gestrichen. **Der Schreiber war schon vorher wirkungslos**: seit
        // [D-543](../../../docs/NewConcept/90-decision-log.md) liest {@see \Taxmod\Core\Service\ModelValues}
        // aus Datensaetzen und **gewinnt** — der Eigentuemer hat es an der Oberflaeche gesehen («den
        // Render kann ich noch nicht setzen»), und `einstellungen-check.php` bewacht seither, dass
        // geschrieben wird, wo gelesen wird. **Was hier fiel, war ein Schreiber ohne Leser.***
    }

    /**
     * Whether the installation is in developer mode.
     *
     * ⚠️ **A WordPress option and no longer a setting on a node**
     * ([D-389](../../../docs/NewConcept/90-decision-log.md)). The owner: *develop is not a setting on
     * the node but a setting in the WordPress admin settings menu.* A posture is a fact about the
     * installation, and on the settings chain it could differ per branch — which is meaningless.
     *
     * ⚠️ *It has no screen to be set on yet, so it is off unless somebody sets the option by hand.
     * That is the same interim `developer` always had, one layer out: the option exists, the screen
     * for it does not, and one function changes when it arrives.*
     */
    public const DEVELOPER_OPTION = 'taxmod_developer';

    /** Ob die Schreibzahl im Baum steht — der eigene Haken aus [D-705](../../../docs/NewConcept/90-decision-log.md). */
    private function zeigtSchreibzahl(): bool
    {
        return SettingsScreen::developerShows('taxmod_dev_writes');
    }

    /**
     * Whether hidden nodes are being shown.
     *
     * ⚠️ **Off unless asked, which is the owner's word and also the only safe default.** *A switch
     * nobody set is off* — and a tree that showed hidden nodes by default would make `hide` look
     * broken all over again.
     *
     * ⚠️ *In the URL, like the folded set: a posture of **this view** rather than of the installation,
     * so two tabs can differ and nothing is stored. Whether it should be remembered is
     * [OQ-082](../../../docs/NewConcept/91-open-questions.md)'s neighbourhood and not decided.*
     */
    private function showsHidden(): bool
    {
        return isset($_GET['taxmod_hidden']) && $_GET['taxmod_hidden'] === '1';
    }

    /**
     * Ob die Wurzel selbst als Zeile im Baum steht.
     *
     * ⚠️ **Der Eigentümer braucht sie, um ihr Felder zu geben** — und sie war bisher nicht
     * erreichbar: `Tree::collect()` gibt nur Kinder aus, also stand sie in keiner Zeile und
     * kein Link führte hin. *Fachlich ging ein Feld an ihr schon immer; `addField()` prüft nur
     * das **Ziel**, nie den Besitzer.*
     *
     * ⚠️ **Und es ist kein neuer Gedanke:** *der Vorgänger hatte den Schalter, mit Vorgabe
     * «verborgen», und [D-273](../../../docs/NewConcept/90-decision-log.md) nennt ihn
     * ausdrücklich «already the right answer». **Gefehlt hat er, nicht die Entscheidung.***
     *
     * ⚠️ *Ein Ansichts-Schalter und kein gespeicherter Vorzug — sein Wort: «wenn ich dem
     * Wurzelknoten Felder geben möchte, muss ich ihn **kurzzeitig** sehen können.» Damit gehört
     * er neben {@see self::showsHidden()} und nicht auf die Einstellungsseite.*
     */
    /**
     * Der Ast, auf den die Seite eingegrenzt ist, oder `null` für den ganzen Baum.
     *
     * ⚠️ **Stefan 21.11.: «im grunde haben wir das ja schon du musst das halt nur auf den/die
     * materilast/äste einschränken»** ([D-1574](../../../docs/NewConcept/90-decision-log.md)). *Die
     * Adresse wird nicht geglaubt (`CD-5`): nur ein Knoten unter der Wurzel und nicht im Papierkorb
     * grenzt ein, alles andere zeigt den ganzen Baum.*
     */
    private function scopeFromRequest(): ?Node
    {
        $id = absint($this->circumstance(self::SCOPE) ?? '0');

        // ⚠️ *Einmal je Id gelesen: jede Zeile fragt, ob eingegrenzt ist (`CD-7`).*
        if (! array_key_exists($id, $this->scopes)) {
            $this->scopes[$id] = $this->scopeNode($id);
        }

        return $this->scopes[$id];
    }

    /** @var array<int, Node|null> */
    private array $scopes = [];

    private function scopeNode(int $id): ?Node
    {
        $node = $id === 0 ? null : $this->editor->find($id);

        if ($node === null || $node->id === $this->framework->trash()->id) {
            return null;
        }

        $ancestors = $node->ancestorIds();

        return in_array($this->framework->root()->id, $ancestors, true) && ! in_array($this->framework->trash()->id, $ancestors, true)
            ? $node
            : null;
    }

    /**
     * Die Seite auf einen Ast eingegrenzt, innerhalb der Seite eines Moduls (D-1574, Live-Check 15: «Seitentemplate des Lagers
     * mit Stammdaten-Navigation»). Links und Rücksprünge führen auf `$host` statt auf die Seite des Modellers.
     */
    public function embeddedIn(int $scope, string $host): static
    {
        $this->embedded = [self::SCOPE => (string) $scope, self::HOST => sanitize_key($host)];

        return $this;
    }

    /**
     * Wohin Links und Rücksprünge führen: die einbettende Modulseite, solange die Eingrenzung gilt, sonst der Modeller.
     *
     * ⚠️ *Die Adresse wird nicht geglaubt (`CD-5`): nur mit gültigem Ast und nur eine Seite, die ein Modul als Gastgeber angemeldet
     * hat ({@see Plugin::NODE_SCREEN_HOSTS_FILTER}, Prüftor zu Live-Check 15), sonst wäre `taxmod_host` ein Sprung auf eine beliebige
     * Seite des Adminbereichs.*
     */
    private function pageSlug(): string
    {
        $host  = sanitize_key((string) $this->circumstance(self::HOST));
        $hosts = (array) apply_filters(Plugin::NODE_SCREEN_HOSTS_FILTER, []);

        return $host !== '' && in_array($host, $hosts, true) && $this->scopeFromRequest() !== null ? $host : 'taxmod';
    }

    /** D-1610: which tree act a group of the host's options stands for; an act not named here is no tree act and stays. */
    private const TREE_ACT_GROUPS = [
        'add_child' => 'add', 'rename' => 'rename', 'move' => 'move', 'duplicate' => 'duplicate', 'up' => 'order', 'down' => 'order',
        'trash' => 'trash', 'trash_node' => 'trash', 'trash_with_uses' => 'trash', 'toggle_hide' => 'hide',
    ];

    /**
     * D-1610: how the host draws this page ({@see Plugin::NODE_SCREEN_OPTIONS_FILTER}) — on the modeller's own page, and for a
     * host that says nothing, the page as it always was.
     *
     * @return array{acts: list<string>|null, big_tree: bool, data_tab: bool}
     */
    private function hostOptions(): array
    {
        $host = $this->pageSlug();

        if (! isset($this->hostOptions[$host])) {
            $asked = $host === 'taxmod' ? [] : apply_filters(Plugin::NODE_SCREEN_OPTIONS_FILTER, [], $host);
            $asked = is_array($asked) ? $asked : [];
            $this->hostOptions[$host] = [
                'acts'     => is_array($asked['acts'] ?? null) ? array_values(array_map('strval', $asked['acts'])) : null,
                'big_tree' => ! empty($asked['big_tree']),
                'data_tab' => ! empty($asked['data_tab']),
            ];
        }

        return $this->hostOptions[$host];
    }

    /** @var array<string, array{acts: list<string>|null, big_tree: bool, data_tab: bool}> */
    private array $hostOptions = [];

    /** D-1610, his word 2026-12-01: «verschieben müssen wir wahrscheinlich erlauben und verbieten» — a tree act the host allows. */
    private function allowsAct(string $do): bool
    {
        $acts  = $this->hostOptions()['acts'];
        $group = self::TREE_ACT_GROUPS[$do] ?? null;

        return $acts === null || $group === null || in_array($group, $acts, true);
    }

    /**
     * Ein eingegrenzter Baum ist Ansicht, keine Berechtigung — aber kein Akt aus ihm verlässt ihn (D-1574, Prüftor 21.11.).
     *
     * ⚠️ *Der Akt muss an einem Knoten im Ast hängen, ein Verschieben in ihm landen; den Ast selbst verschiebt oder parkt man
     * hier nicht, und den Papierkorb leert man im ganzen Baum.*
     */
    private function refuseOutsideScope(string $do, int $id, int $target): void
    {
        $scope = $this->scopeFromRequest();

        if ($scope === null) {
            return;
        }

        $inside = function (int $nodeId) use ($scope): bool {
            $node = $nodeId === 0 ? null : $this->editor->find($nodeId);

            return $node !== null && ($node->id === $scope->id || in_array($scope->id, $node->ancestorIds(), true));
        };

        // D-1610: what the host does not allow is refused here too, not only left out of the row.
        if (! $this->allowsAct($do)) {
            ListPage::fail(__('This page does not allow this.', 'taxmod'));
        }

        $whole  = __('This page shows one branch only; do this in the whole model tree.', 'taxmod');
        $movesBranch = in_array($do, ['trash', 'trash_with_uses', 'trash_node', 'move', 'up', 'down'], true);

        if ($do === 'clear_trash' || ($movesBranch && $id === $scope->id)) {
            ListPage::fail($whole);
        }

        if (! $inside($id)) {
            ListPage::fail(__('This node lies outside the branch this page shows.', 'taxmod'));
        }

        if ($do === 'move' && ! $inside($target)) {
            ListPage::fail(__('A node cannot be moved out of the branch this page shows.', 'taxmod'));
        }

        // D-1574 (D): «Papierkorb nur für eine leere Gruppe, ohne Materialien und Untergruppen».
        if (in_array($do, ['trash', 'trash_with_uses', 'trash_node'], true)
            && ($this->editor->childrenOf($id) !== [] || $this->nodesWithRecords([$id]) !== [])) {
            ListPage::fail(__('Only an empty group can be parked: move its materials and subgroups away first', 'taxmod'));
        }
    }

    /** Whether the head may park this node: always in the whole tree, in a branch page only without children and records (D-1574, F41). */
    private function parkableHere(int $nodeId): bool
    {
        return $this->scopeFromRequest() === null
            || ($this->editor->childrenOf($nodeId) === [] && $this->nodesWithRecords([$nodeId]) === []);
    }

    /** @var array<int, true> Knoten der gezeichneten Zeilen, die eigene Sätze tragen (D-1574) */
    private array $filledNodes = [];

    /** Ob ein Knoten hier geparkt werden darf: im ganzen Baum immer, im eingegrenzten nur leer (D-1574, D). */
    private function emptyInScope(int $nodeId, bool $hasChildren): bool
    {
        return $this->scopeFromRequest() === null || (! $hasChildren && ! isset($this->filledNodes[$nodeId]));
    }

    /**
     * Welche dieser Knoten eigene Sätze tragen — eine Abfrage für alle (`CD-7`), dieselbe Bedingung wie die Satzliste des Knotens.
     *
     * @param list<int> $nodeIds
     * @return array<int, true>
     */
    private function nodesWithRecords(array $nodeIds): array
    {
        return array_fill_keys((new \Taxmod\WordPress\Persistence\WpdbRecordRepository())->nodesWithRecords($nodeIds), true);
    }

    private function showsRoot(): bool
    {
        // ⚠️ **Die Bedingung steht **hier** und nicht nur am Schalter**
        // ([D-705](../../../docs/NewConcept/90-decision-log.md)). *Sonst käme ein Lesezeichen auf
        // `taxmod_root=1` an dem Haken vorbei, den es gerade nicht mehr gibt — **ein Schalter, den
        // man nicht sieht, darf nicht trotzdem stehen.***
        if (! SettingsScreen::developerShows('taxmod_dev_root_toggle')) {
            return false;
        }

        return isset($_GET['taxmod_root']) && $_GET['taxmod_root'] === '1';
    }

    /** Der Umschalter dafür, gebaut wie {@see self::hiddenToggle()}. */
    private function rootToggle(bool $showing): string
    {
        $to = $this->backTo(
            $this->selectedFromRequest()?->id,
            ['taxmod_root' => $showing ? null : '1']
        );

        return '<a class="taxmod-show-hidden" href="' . esc_url($to) . '">'
            . IconMarkup::dashicon($showing ? 'admin-home' : 'admin-home') . ' '
            . esc_html($showing ? __('hiding the root again', 'taxmod') : __('show the root', 'taxmod'))
            . '</a>';
    }

    /**
     * «Alles aufklappen» und «alles zuklappen» über dem Baum ([D-829](../../../docs/NewConcept/90-decision-log.md)) — gebaut wie
     * {@see self::hiddenToggle()}: Ansichtsschalter in der Adresse.
     *
     * ⚠️ *Auf ist das Wort {@see self::ALL_EXPANDED}; zu ist **kein** Parameter — das ist der frische Aufruf, der alles faltet und den Weg
     * zum gewählten Knoten offen lässt (D-478). Ein leerer Wert statt des Worts würde von `add_query_arg` verschluckt.*
     */
    private function foldAllToggles(): string
    {
        $knoten = $this->selectedFromRequest()?->id;
        $auf    = $this->backTo($knoten, ['taxmod_collapsed' => self::ALL_EXPANDED]);
        $zu     = $this->backTo($knoten, ['taxmod_collapsed' => null]);

        return '<a class="taxmod-show-hidden taxmod-fold-all" href="' . esc_url($auf) . '">'
            . IconMarkup::dashicon('arrow-down-alt2') . ' ' . esc_html__('expand all', 'taxmod') . '</a> '
            . '<a class="taxmod-show-hidden taxmod-fold-all" href="' . esc_url($zu) . '">'
            . IconMarkup::dashicon('arrow-right-alt2') . ' ' . esc_html__('collapse all', 'taxmod') . '</a>';
    }

    /**
     * Rows whose resolved `hide` is true, left out.
     *
     * ⚠️ **A subtree disappears for free, and it is the *resolution chain* doing it — not attribute
     * inheritance.** The owner sharpened this and he was right: *your argument for `hide` was
     * inheritance, but a setting on a node has nothing to do with attribute inheritance.* The glossary
     * keeps them apart — **inheritance** is the relation kind that forms the tree and says what a node
     * **has**; the **resolution chain** is *installation → model root → ancestors → node → use site,
     * walked key by key* ([D-079](../../../docs/NewConcept/90-decision-log.md), [D-093](../../../docs/NewConcept/90-decision-log.md)),
     * and says what a **key** answers here.
     *
     * ⚠️ *They are confusable because the chain **walks the inheritance relations**: the same ancestors,
     * two different questions. `hide` moves down the **chain**, so a child of a hidden node resolves to
     * hidden and nothing here has to walk or remember. A filter tracking ancestors itself would be a
     * second implementation of **the chain**.*
     *
     * ⚠️ **It no longer says «once hidden, never revealed further down».** That was
     * [D-312](../../../docs/NewConcept/90-decision-log.md)'s narrowing rule, and
     * [D-399](../../../docs/NewConcept/90-decision-log.md) took `hide` out of it —
     * [D-411](../../../docs/NewConcept/90-decision-log.md) then ended the rule altogether. *A descendant
     * may reveal what an ancestor hid, which is what the eye in the row depends on.*
     *
     * ⚠️ **One query for the whole tree** (`CD-7`): every row's chain is resolved in one batch, not
     * one per row.
     *
     * @param  list<array{node: Node, depth: int, hasChildren: bool, collapsed: bool, isFirst: bool, isLast: bool}> $rows
     * @return array<int, bool>                                                                          Keyed by node id.
     */
    private function hiddenAmong(array $rows): array
    {
        $hidden = [];

        // ⚠️ **Off the row, which carries it since [D-467](../../../docs/NewConcept/90-decision-log.md).**
        // *`hide` lives on the **inheritance relation**, and `Tree::rowsUnder()` loads those relations anyway —
        // so the walk answers it and this method only rearranges. **What stood here before was a query**
        // resolving every visible node's settings, and its only consumer was this one flag.*
        //
        // ⚠️ *True only while «show hidden» is on: with it off a hidden row is not in `$rows` at all,
        // because the walk did not follow its relation.*
        foreach ($rows as $row) {
            $hidden[$row['node']->id] = $row['hidden'];
        }

        return $hidden;
    }

    /**
     * Turn `hide` on or off for one node, and leave it selected.
     *
     * ⚠️ **Written at the node, which is what makes it revocable** ([D-406](../../../docs/NewConcept/90-decision-log.md)).
     * Until that decision `hide` could only ever be turned **on** further down — so an eye in the row
     * would have been a one-way button, which is not a toggle. *The eye is only buildable because that
     * half of D-399 got built.*
     *
     * ⚠️ **Flipped against the resolved value, not against a stored one.** A node with no row of its
     * own inherits `false`, and a toggle that read the absent row as *unknown* would need a first click
     * that does nothing.
     */
    private function toggleHidden(int $nodeId): int
    {
        // ⚠️ **The eye writes the node's **inheritance relation**, not the node**
        // ([D-467](../../../docs/NewConcept/90-decision-log.md)). *That relation is what puts the node in
        // the tree ([D-014](../../../docs/NewConcept/90-decision-log.md)), so hiding it is hiding the
        // placement — which is what the owner meant: «I do not simply create a model node and then say
        // I will not draw it».*
        //
        // ⚠️ *The root has no inheritance relation and therefore cannot be hidden. **That is correct rather
        // than a gap**: it is machinery ([D-194](../../../docs/NewConcept/90-decision-log.md)), and the
        // editor answers with the id unchanged instead of failing.*
        $this->editor->hidePlacement($nodeId);

        return $nodeId;
    }

    // ⚠️ *`withoutHidden()` stood here and is gone into `Tree::rowsUnder()`
    // ([D-467](../../../docs/NewConcept/90-decision-log.md)). It filtered rows **after** the walk and
    // had to read every node's `path` to find a hidden ancestor. **The walk owns both facts**: it
    // loads the inheritance relations anyway, and not following one takes its subtree with it — so the
    // subtree disappears by construction rather than by a second pass.*

    /**
     * The switch that shows them anyway.
     *
     * ⚠️ **A link and not a form**, because it changes what this view shows and nothing else — the
     * same shape as folding a branch. *It carries the folded set and the selected node along, or
     * asking to see hidden nodes would silently unfold the tree and lose the page.*
     */
    private function hiddenToggle(bool $showing): string
    {
        // ⚠️ *One place assembles this address now ({@see backTo()}) — this method used to carry the
        // folded set itself, the row links carried it too, and the redirect after an act carried
        // neither. **Three careful copies that disagreed**, which is what the owner reported as «show
        // hidden flips when I press a button».*
        $to = $this->backTo(
            $this->selectedFromRequest()?->id,
            ['taxmod_hidden' => $showing ? null : '1']
        );

        return '<a class="taxmod-show-hidden" href="' . esc_url($to) . '">'
            . IconMarkup::dashicon($showing ? 'visibility' : 'hidden') . ' '
            . esc_html($showing ? __('hiding hidden nodes again', 'taxmod') : __('show hidden nodes', 'taxmod'))
            . '</a>';
    }

    private function hidden(int $id): string
    {
        return '<input type="hidden" name="action" value="' . self::ACTION . '">'
            . '<input type="hidden" name="id" value="' . (int) $id . '">'
            // ⚠️ **Von Hand und nicht über `wp_nonce_field()`, weil das eine **Id** aus dem Namen
            // macht.** *Eine Seite trägt mehrere dieser Formulare — gemessen vier —, also stand
            // `id="_taxmod_nonce"` viermal da. **Ungültiges HTML, und `form="…"` sowie
            // `getElementById` nehmen den ersten Treffer**: derselbe Fehler, an dem eine feste
            // Panel-Id schon einmal gescheitert ist ([D-381](../../../docs/NewConcept/90-decision-log.md)).
            // Gefunden von der Zusicherung, die `package7-check` beim Umbau bekam
            // ([D-520](../../../docs/NewConcept/90-decision-log.md)).*
            . '<input type="hidden" name="_taxmod_nonce" value="'
                . esc_attr(wp_create_nonce(self::ACTION . '_' . $id)) . '">'
            . '<input type="hidden" name="_wp_http_referer" value="'
                . esc_attr(wp_unslash($_SERVER['REQUEST_URI'] ?? '')) . '">'
            // ⚠️ **Der Zustand des Baums reist mit, sonst klappt jeder Akt ihn zu.** *Der Eigentümer:
            // «Clear von Trash sorgt immer dafür, dass der Tree collapsed». **Gemessen ist es nicht
            // «Clear»**: diese verborgenen Felder schickt **jedes** Aktionsformular, und der Zustand
            // fehlte in allen. {@see self::backTo()} sucht ihn in `$_POST` — und fand nichts, weil ihn
            // niemand hineinlegte. Ihm ist es am Papierkorb aufgefallen, weil man dort einen tief
            // geöffneten Baum vor sich hat.*
            . $this->circumstanceFields();
    }

    /** Dieselben Umstände wie {@see circumstances()}, nur als verborgene Felder statt als Paare. */
    private function circumstanceFields(): string
    {
        $felder = '';

        foreach ($this->circumstances() as $name => $wert) {
            $felder .= '<input type="hidden" name="' . esc_attr($name) . '" value="'
                . esc_attr((string) $wert) . '">';
        }

        return $felder;
    }

    /** Die Id des Suchformulars am Baum — das Suchfeld steht ausserhalb und nennt es (kein Formular im Formular). */
    private const TREE_SEARCH_FORM = 'taxmod-tree-search';

    /** The tree's rows and search field, swapped in place by a search (D-1340). */
    private const TREE_LIVE = 'taxmod-tree-live';

    /** The left half — tree, search, trash — swapped in place by a fold triangle (Ladezeit S2, D-1417). */
    private const TREE_PANE = 'taxmod-tree-pane';

    /**
     * Whether `assets/live.js` asked for nothing but the tree: its header names the parts it will take from the answer (D-1417).
     * A plain page load sends none and gets everything.
     */
    private static function asksTreeOnly(): bool
    {
        $asked = isset($_SERVER['HTTP_X_TAXMOD_LIVE']) ? sanitize_text_field(wp_unslash((string) $_SERVER['HTTP_X_TAXMOD_LIVE'])) : '';
        $parts = array_values(array_filter(explode(' ', $asked)));

        return $parts !== [] && array_diff($parts, [self::TREE_PANE, self::TREE_LIVE]) === [];
    }

    /** Der Name des Akts, unter dem der Rand den Einstellungsbereich nachfordert. */
    public const FRAGMENT_ACTION = 'taxmod_field_settings';

    /**
     * Den Einstellungsbereich **einer** Feldzeile nachliefern — der Rückweg vom Rand in den Kern.
     *
     * ```mermaid
     * flowchart LR
     *   K["Knopf «aufklappen»"] -->|"ohne Skript"| S["ganze Seite neu"]
     *   K -->|"mit Skript"| F[this]
     *   S & F --> P["Rendering::settingsPanelForUseSite()"]
     * ```
     *
     * ⚠️ **Beide Wege enden im selben Kernaufruf, und das ist Absicht**
     * ([D-666](../../../docs/NewConcept/90-decision-log.md), `R1`): *ein Bereich, der mit Skript
     * anders aussieht als ohne, wäre die zweite Machart, die
     * [D-665](../../../docs/NewConcept/90-decision-log.md) an zwei Auswahlfeldern beanstandet hat.*
     *
     * ⚠️ **Der erste Rückweg im Projekt** — *gemessen 0 REST-Routen und 0 AJAX, bevor dies hier stand.
     * Er läuft über `admin-post.php`, weil das der Weg ist, den jeder andere Akt dieser Seite schon
     * geht: dieselbe Nonce, dieselbe Fähigkeitsprüfung, keine zweite Registratur.
     * [D-627](../../../docs/NewConcept/90-decision-log.md)s zweiter Fall kann daneben treten, ohne
     * dass hier etwas verallgemeinert werden müsste.*
     *
     * ⚠️ **Die Kante wird nachgeschlagen und nicht geglaubt** (`CD-5`): *nur eine, die dieser Knoten
     * wirklich trägt. Sonst liesse sich über eine veränderte Adresse die Auflösung fremder Kanten
     * abfragen.*
     */
    /**
     * Die Zeilen der geerbten Felder nachliefern ([D-871](../../../docs/NewConcept/90-decision-log.md)) — derselbe Rückweg wie
     * {@see self::handleFieldSettings()}: dieselbe Fähigkeit, dieselbe Nonce, und gezeichnet wird mit derselben Methode wie die Seite.
     */
    public function handleInheritedFields(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::MODEL)) {
            wp_die(esc_html__('You are not allowed to shape the model.', 'taxmod'), '', ['response' => 403]); // G12: fragment fetched by script; a redirect would put a whole page into its slot (owner: review thread, D-1392)
        }

        $id = isset($_GET['id']) ? absint($_GET['id']) : 0;

        check_admin_referer(self::ACTION . '_' . $id, '_taxmod_nonce');

        $knoten = $this->editor->find($id);

        if ($knoten === null) {
            wp_die(esc_html__('No such node.', 'taxmod'), '', ['response' => 404]); // G12: fragment fetched by script; a redirect would put a whole page into its slot (owner: review thread, D-1392)
        }

        header('Content-Type: text/html; charset=utf-8');

        echo $this->inheritedFieldRows($knoten); // phpcs:ignore WordPress.Security.EscapeOutput

        exit;
    }

    /** Dieselben Zeilen als Zeichenkette — die Stelle, an der ein Wächter sie greifen kann (hinter keinem `exit`). */
    public function inheritedFieldRows(Node $node): string
    {
        $this->geerbtModus = 'only';

        try {
            return \Taxmod\WordPress\Persistence\WpdbLabelRepository::whileDrawing(fn (): string => $this->attributes($node, []));
        } finally {
            $this->geerbtModus = null;
        }
    }

    public function handleFieldSettings(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::MODEL)) {
            wp_die(esc_html__('You are not allowed to shape the model.', 'taxmod'), '', ['response' => 403]); // G12: fragment fetched by script; a redirect would put a whole page into its slot (owner: review thread, D-1392)
        }

        $id = isset($_GET['id']) ? absint($_GET['id']) : 0;

        check_admin_referer(self::ACTION . '_' . $id, '_taxmod_nonce');

        $relationId = isset($_GET['relation']) ? absint($_GET['relation']) : 0;
        $kante      = null;

        foreach ($this->editor->fieldsOf($id) as $eine) {
            if ($eine->id === $relationId) {
                $kante = $eine;

                break;
            }
        }

        $knoten = $this->editor->find($id);

        if ($kante === null || $knoten === null) {
            wp_die(esc_html__('No such field here.', 'taxmod'), '', ['response' => 404]); // G12: fragment fetched by script; a redirect would put a whole page into its slot (owner: review thread, D-1392)
        }

        // ⚠️ *Ausgegeben wird, was der Kern zeichnet — der Rand hängt nichts an. `wp_kses_post()`
        // wäre hier falsch: der Einstellungsbereich enthält Formularfelder, und ein Filter, der sie wegnimmt,
        // machte aus einem bedienbaren Bereich einen stummen (`CD-8`, die Zeichenkette **kommt**
        // aus dem Renderer und wird nur weitergereicht).*
        header('Content-Type: text/html; charset=utf-8');

        echo $this->fieldSettingsFragment($knoten, $kante); // phpcs:ignore WordPress.Security.EscapeOutput

        exit;
    }

    /**
     * Derselbe Bereich, als Zeichenkette — **die Stelle, an der ein Wächter ihn greifen kann**.
     *
     * ⚠️ *Getrennt von {@see self::handleFieldSettings()}, weil der mit `exit` endet und ein Lauf
     * über die Maske dann nicht weiterläuft. **Was geprüft werden soll, darf nicht hinter einem
     * `exit` liegen** — dieselbe Trennung, die {@see self::render()} von `handlePost()` hat.*
     */
    public function fieldSettingsFragment(Node $node, Relation $useSite): string
    {
        return Markup::of($this->rendering->settingsPanelForUseSite(
            $useSite,
            $node->id,
            self::ROW_SETTING_FIELD . '[' . $useSite->id . ']',
            self::pageForm($node),
            $this->settingsPanelWords(),
            $this->localeFromRequest()
        ));
    }

    /**
     * ⚠️ **The order below is `CD-5` and does not vary**, not even on a screen only an
     * administrator can reach: capability, nonce, validate, sanitize, act.
     */
    /** The acts on records and the looks at them; every other act of the node page shapes the model (D-1585). */
    private const DATA_ACTS = ['save_record', 'save_record_anyway', 'add_record', 'duplicate_record', 'add_variant', 'delete_record', 'move_record', 'add_part', 'add_parts', 'insert_part', 'remove_part', 'unlink_part', 'take_preset'];
    private const VIEW_ACTS = ['filter_records', 'clear_filter'];

    /** The right an act of the node page needs: the one the button is drawn with and the one the handler checks (D-1586). */
    public static function rightOf(string $do): string
    {
        return match (true) {
            in_array($do, self::DATA_ACTS, true) => \Taxmod\WordPress\Rights::WRITE_DATA,
            in_array($do, self::VIEW_ACTS, true) => \Taxmod\WordPress\Rights::VIEW,
            default                              => \Taxmod\WordPress\Rights::MODEL,
        };
    }

    public function handlePost(): void
    {
        $id = isset($_POST['id']) ? absint($_POST['id']) : 0;
        $do = $this->submittedAct();

        // D-1585: an act on records needs the right to write data, a look at them the right to see, everything else shapes the model.
        if (! current_user_can(self::rightOf($do))) {
            ListPage::fail(__('You are not allowed to do this.', 'taxmod'));
        }

        ListPage::nonce(self::ACTION . '_' . $id, '_taxmod_nonce');


        // ⚠️ **`do` may arrive as an array**, because a settings row's act names its key in the
        // button — `do[range_min]` ([D-392](../../../docs/NewConcept/90-decision-log.md)). One form
        // now holds every row, so a hidden `setting_key` could only ever say one of them. *Reading it
        // as a string would have warned and then acted on nothing, which is the worst of the three
        // outcomes.*
        $this->refuseOutsideScope($do, $id, isset($_POST['target']) ? absint($_POST['target']) : 0);
        $name   = isset($_POST['name']) ? sanitize_text_field(wp_unslash($_POST['name'])) : '';
        $target       = isset($_POST['target']) ? absint($_POST['target']) : 0;
        // ⚠️ *Its own name so the two choosers cannot share a radio group ({@see fieldForm()}).*
        $pointsAt     = isset($_POST['field_target']) ? absint($_POST['field_target']) : 0;
        // ⚠️ **Die Kantenart kommt vom Benutzer** ([D-618](../../../docs/NewConcept/90-decision-log.md),
        // TASK-053). *`tryFrom()` und nicht `from()`: was nicht eine der drei Arten ist, ist keine
        // Angabe — dann rät der Rand nicht, sondern reicht `null` durch, und der Kern nimmt seinen
        // benannten Rückfall. **Ein Ausnahmefehler wäre hier falsch**, weil ein alter Reiter ohne das
        // Feld sonst mit «Unknown action» abbräche, statt zu tun, was er bisher tat.*
        $relationKind = RelationKind::tryFrom(
            isset($_POST['relation_kind']) ? sanitize_key(wp_unslash((string) $_POST['relation_kind'])) : ''
        );
        // ⚠️ *Die Satzart, gelesen wie jede andere Eingabe (`CD-5`) — siehe `add_record` unten.*
        $recordType   = RecordType::fromStorage(
            isset($_POST['record_type']) ? sanitize_key(wp_unslash((string) $_POST['record_type'])) : ''
        );
        $relation         = isset($_POST['relation']) ? absint($_POST['relation']) : 0;
        $children         = isset($_POST['children']) && is_array($_POST['children']) ? array_map(absint(...), $_POST['children']) : [];
        $settingKey   = isset($_POST['setting_key']) ? sanitize_text_field(wp_unslash($_POST['setting_key'])) : '';
        // Each setting is edited where it sits, under `taxmod_setting[<key>]`.
        $settingValue = isset($_POST[self::SETTING_FIELD][$settingKey])
            ? sanitize_text_field(wp_unslash((string) $_POST[self::SETTING_FIELD][$settingKey]))
            : '';
        // ⚠️ *`$attributeName` stand hier für **eine** Kante, weil die Diskette der Zeile nur ihre
        // eigene abschickte. Das Seitenformular bringt alle mit, also liest
        // {@see self::saveFieldRows()} sie dort — je Kante ihren eigenen Namen.*
        // ⚠️ *Leer heisst «die Standardsprache» und nicht «keine Sprache» — die neutrale Zeile ist mit
        // [D-645](../../../docs/NewConcept/90-decision-log.md) gefallen.*
        $labelLocale  = isset($_POST['label_locale']) ? sanitize_text_field(wp_unslash($_POST['label_locale'])) : '';
        $labelLocale  = $labelLocale === '' ? self::neutralLocale() : $labelLocale;
        // ⚠️ *`$rendererName` stand hier und ist mit seinem Wähler gegangen: der Renderer kommt jetzt
        // als **Wert** in der Spalte des Einstellungsblocks, unter `taxmod_value`, wie jede andere
        // Angabe des Modells.*
        $stay   = $id;

        // ⚠️ **One act, one change number** ([list row 45](../../../docs/NewConcept/97-implementation-plan.md#the-working-list)).
        // The owner: *whatever was changed in one change — relation, node, setting — if they were changed
        // together they should have one change number.* **This `match` is where an act begins**: one
        // POST is one thing a person did, and everything it writes belongs together.
        //
        // ⚠️ *Measured before the bracket: a node renamed, its relation reordered and its setting written
        // in one act produced **three** groups. `change_group_id` existed, was decided
        // ([D-348](../../../docs/NewConcept/90-decision-log.md)) and grouped nothing — 1609 of 1945
        // groups held a single row.*
        //
        // ⚠️ **In `finally`, so a refusal still closes it.** *An act that throws has written whatever
        // it wrote before throwing, and leaving the bracket open would put the **next** person's act
        // in the same group. A half-written act is a fact; a group that swallows the following one is
        // a lie.*
        $this->changelog->beginAct();

        try {
            // *Jede Kennung eine Anmeldung, nicht ein Zweig: der Anbieter wählt nach Klasse und Kennung (Plan Schritt 4, D-633, D-1424).*
            $acts = new \Taxmod\Core\Event\ListenerProvider();

            // ⚠️ *Ohne Namen heisst das Kind «New node» — der Dialog verlangt keinen (D-730); `add_child_here` ist darin aufgegangen.*
            // D-1555: under a base type the new node is a data element — similar ones are shown first, «new» only when ticked (U3, U4).
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->similarRefusal($name, $id) ?? $e->stayAt($this->createdChild($name === '' ? __('New node', 'taxmod') : $name, $id)->id)), 'add_child');
            // ⚠️ **The new node becomes the selected one.** The `+` in a row is the one act
            // whose whole point is *and now I want to work on that* — it makes a node with a
            // placeholder name, so leaving the parent selected means the very next thing a
            // person does is hunt for what they just made.
            // ⚠️ **The copy becomes the selected node**, for the same reason `add_child_here`
            // does: the point of duplicating is *and now I want to work on that one*, and it
            // carries the original's name, so leaving the original selected would show two
            // identical rows and no way to tell which is which.
            // ⚠️ *`$stay` keeps the node selected. Hiding it does not deselect it — with **show
            // hidden** off the row vanishes from the tree while its detail page stays open, and
            // that is the one arrangement in which the act can be undone by the same button.*
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($e->stayAt($this->toggleHidden($id))), 'toggle_hide');
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($e->stayAt($this->editor->duplicate($id)->id)), 'duplicate');
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->editor->rename($id, $this->renameTo($name))), 'rename');
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->movedTo($id, $target)), 'move');
            // ⚠️ **Dieselbe Spalte, andere Geschwisterliste** ([D-435](../../../docs/NewConcept/90-decision-log.md)):
            // ein Knoten ordnet seine Vererbungskante, ein Attribut seine eigene.
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->movedFieldRow($id, $relation, -1)), 'field_up');
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->movedFieldRow($id, $relation, 1)), 'field_down');
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->editor->moveUp($id)), 'up');
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->editor->moveDown($id)), 'down');
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->editor->restore($id)), 'restore');
            // ⚠️ **Der endgueltige Akt** ([Zeile 10](../../../docs/NewConcept/97-implementation-plan.md#the-working-list)),
            // auf seine Bitte: *bau mal einen Button hinter Trash Label clear damit wir aufraeumen
            // koennen.* **Was bleibt, ist Absicht**: Identitaeten ([D-340](../../../docs/NewConcept/90-decision-log.md))
            // und Changelog ([D-065](../../../docs/NewConcept/90-decision-log.md)) ueberleben die Sache.
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->clearedTrash()), 'clear_trash');
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->editor->moveToTrash($id)), 'trash');
            // ⚠️ **Der zweite Akt ist die Zusage aus dem Dialog** ([D-604](../../../docs/NewConcept/90-decision-log.md),
            // TASK-037). *Er ist ein **eigener** Akt und kein Häkchen an `trash`: was ein Benutzer
            // bestätigt hat, steht damit im Änderungsbuch unter eigenem Namen, und ein alter
            // Knopf, der nur `trash` kennt, kann die Verwendungen nicht versehentlich mitnehmen.*
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->editor->moveToTrash($id, true)), 'trash_with_uses');
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->editor->moveToTrashPromotingChildren($id)), 'trash_node');
            // WICHTIG: Leerer Name heisst «nimm den des Zielknotens» (TASK-026). Entschieden
            // wird es hier und nicht im Kern: welcher Name gemeint ist, ist eine Frage der
            // Maske, und addField() soll weiter genau das anlegen, was man ihm sagt.
            // D-1553: «a base type is not chosen directly» — the field points at a data element (U2).
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->baseTypeRefusal($pointsAt) ?? $this->editor->addField(
                    $id,
                    $pointsAt,
                    $name === '' ? ($this->editor->find($pointsAt)?->name ?? '') : $name,
                    // WICHTIG: Die Art kommt aus der Zeile und nicht aus dem Ast -- TASK-053,
                    // D-618: "der benutzer legt fest".
                    $relationKind
                )), 'add_field');
            // Parked, not purged — D-123's two stages, so it can come back.
            // WICHTIG: Den Typ eines eigenen Feldes aendern -- TASK-029. Sein Regel fuer die
            // Daten: "sollten keine Daten da sein einfach aendern, wenn Daten da sind neue
            // Version und Konflikt". Die Kante wird ueber ihre Version gespeichert, also
            // meldet ein gleichzeitiger Umbau sich als Konflikt statt still zu gewinnen.
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->editor->retargetField($id, $relation, $this->retargetTo($relation))), 'retarget_field');
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->editor->removeField($id, $relation)), 'remove_field');
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->editor->moveFieldToParent($id, $relation)), 'field_to_parent');
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($children === []
                    ? __('No child chosen — the field stays where it is.', 'taxmod')
                    : $this->editor->pushFieldToChildren($id, $relation, $children)), 'field_to_children');
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->editor->restoreField($id, $relation)), 'restore_field');
            // ⚠️ **Renamed only where it is declared** (D-376) — the act refuses it otherwise,
            // because an inherited attribute belongs to the ancestor and renaming it from a
            // descendant would rename it for every other user, silently.
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->toggledFieldHide($id, $relation)), 'toggle_field_hide');
            // ⚠️ **Der einzige Akt auf dieser Seite, der nichts schreibt**
            // ([D-666](../../../docs/NewConcept/90-decision-log.md)). *Er ändert einen **Umstand**
            // — wer gerade wohin sieht — und Umstände reisen in der Adresse
            // ([D-389](../../../docs/NewConcept/90-decision-log.md)). Der Rückgabewert ist die neue
            // Menge, und {@see backTo()} nimmt sie unten als `$extra` auf; ohne diesen Umweg würde
            // {@see circumstances()} die **alte** Menge fortschreiben und der Klick bliebe wirkungslos.*
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->rememberOpenRows($this->openFieldRowsToggled($relation))), self::TOGGLE_ROW_SETTINGS);
            // ⚠️ *`save_field` stand hier und ist mit der Diskette der Zeile gegangen — Name und «wie
            // oft» kommen jetzt mit dem Seitenformular ({@see self::saveFieldRows()}).*
            // ⚠️ **Eine Zeile mehr** — *auf sein Bestehen, dass `Display Option` `1..*` ist: «somit
            // muss ich Zeilen hinzufügen können». Ein Teil ist eine Zeile
            // ([D-546](../../../docs/NewConcept/90-decision-log.md)), und mehrere Teile sind mehrere
            // Renderer, für das Farbschema ([D-548](../../../docs/NewConcept/90-decision-log.md)).*
            // ⚠️ **The «(copy)» comes from here, not from the core.** [D-281] refuses an relation
            // with the same name, and inventing a suffix is writing user-visible text — which
            // goes through the text domain at the boundary (`AR-2`) and never in `Taxmod\Core`.
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->editor->duplicateField(
                    $id,
                    $relation,
                    sprintf(
                        /* translators: %s: the name of the attribute being copied. */
                        __('%s (copy)', 'taxmod'),
                        $this->editor->ownAttribute($id, $relation)->name
                    )
                )->id), 'duplicate_field');
            // ⚠️ **`$relation` decides the owner** (D-381): the same three acts serve a node and a use site,
            // and a write meant for one attribute must not land on the type it points at.
            // ⚠️ **The whole panel at once** (D-392): the button sits in the page head and the
            // panel is one form, so there is no single key to write — every changed value is.
            // ⚠️ **And the labels come with it**, on the owner's word — *labels should be saved
            // with the page too* ([D-488](../../../docs/NewConcept/90-decision-log.md)).
            //
            // ⚠️ **Ein Name, nicht zwei.** *Es standen kurz `put_setting` und `put_labels` hier, weil
            // es zwei Knöpfe gab. Der eigene Knopf des Labels-Bereichs ist weg — der Eigentümer, auf
            // die Frage «soll er weg»: «zu 1: ja» — und damit schickte **niemand** mehr `put_labels`.
            // **Ein Akt, den kein Knopf abschickt, ist toter Code**, und `CLAUDE.md` verbietet ihn
            // ausdrücklich. Er ist mit seiner Konstante `LabelsRenderer::WRITE` verschwunden.*
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->saveNodePage($id, $relation, $name, $labelLocale)), 'put_setting');
            // ⚠️ Checked against what **exists**, not against what is eligible (D-360): the
            // eligible set is what the screen offers, and an unusual choice is a special case
            // rather than an error. A name no renderer answers to is the error.
            // ⚠️ **Geschrieben, wo es gelesen wird** ([D-543](../../../docs/NewConcept/90-decision-log.md)).
            // *Hier stand `settings->put()` — die alte Tabelle. Und {@see \Taxmod\Core\Service\ModelValues}
            // liest aus Datensätzen und **gewinnt**, also blieb jede Wahl an den 26 Knoten, die
            // ihren Renderer im Datensatz tragen, **spurlos**. Der Eigentümer hat es gesehen: «den
            // Render kann ich noch nicht setzen» — und es war kein fehlender Renderer, sondern ein
            // Schreiber an der alten Stelle.*
            // ⚠️ *Hier standen die Zeilen-Akte `empty_setting` und `reset_setting`. Ihre Knöpfe
            // sind mit dem Einstellungsbereich gegangen ([D-520](../../../docs/NewConcept/90-decision-log.md)) —
            // `einstellungen-check.php` misst, dass kein `do[<key>]` mehr auf der Seite steht — und ihr
            // Ziel, die `settings`-Tabelle, mit [D-579](../../../docs/NewConcept/90-decision-log.md).*
            // ⚠️ *An die Kante, seit [D-528](../../../docs/NewConcept/90-decision-log.md). Ein
            // unbekannter Wert wird verworfen und nicht geraten — die vier Konstanten sind die
            // ganze Liste ([D-351](../../../docs/NewConcept/90-decision-log.md)).*
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->editor->setMultiplicity(
                    $id,
                    $relation,
                    Multiplicity::tryFrom($settingValue)
                        ?? throw new \InvalidArgumentException('Keine solche Multiplizitaet.')
                )), 'put_multiplicity');
            // ⚠️ **Die Art kommt vom Benutzer** ([D-651](../../../docs/NewConcept/90-decision-log.md),
            // [D-653](../../../docs/NewConcept/90-decision-log.md)). *`fromStorage()` und nicht
            // `from()`: was keine der drei Arten ist, ist keine Angabe — dann raet der Rand nicht,
            // sondern nimmt den benannten Rueckfall des Kerns. **Ein Ausnahmefehler waere hier
            // falsch**, weil ein alter Reiter ohne das Feld sonst mit «Unknown action» abbraeche,
            // statt zu tun, was er bisher tat. Dieselbe Form wie bei `relation_kind`.*
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->data->create($id, $recordType)), 'add_record');
            // ⚠️ **Sein Vorschlag, an der Stelle, an der die Eingabe ohnehin steht**
            // ([D-679](../../../docs/NewConcept/90-decision-log.md)): *«was mir da einfällt wir
            // könnten bei der preview eingabe einen button hinzufügen add as example».*
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->addExample($id)), 'add_example');
            // ⚠️ *D-1148: first the check against what the form read, inside the same transaction as the write.*
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->savedWhole(function () use ($id): void {
                    $this->data->claim($this->submittedStamp());
                    $this->saveRecord($id);
                    // D-1255: saved once in the full form is reviewed.
                    \Taxmod\WordPress\Persistence\RecordReviews::clear(isset($_POST['node_record_id']) ? absint($_POST['node_record_id']) : 0);
                })), 'save_record');
            // ⚠️ *«Save mine anyway» from the conflict dialog: the kept input, written over the newer state — one act, undoable.*
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->savedWhole(fn () => $this->saveKeptInput($id))), 'save_record_anyway');
            // ⚠️ *Filtern schreibt nichts — es trägt die Filterzeile in die Adresse (D-768).*
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->rememberFilter($this->submittedFilter())), 'filter_records');
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->rememberFilter(null)), 'clear_filter');
            // ⚠️ *Zeilen eines mehrfachen Teilfeldes (D-758, D-577).*
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->addedPart($id)), 'add_part');
            // ⚠️ *Mehrere Zeilen auf einmal, je gewähltem Satz eine (D-806).*
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->addedParts($id)), 'add_parts');
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->removedPart($id)), 'remove_part');
            // ⚠️ *Aus einer Verweisliste nehmen, der Satz bleibt (D-937).*
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->unlinkedPart($id)), 'unlink_part');
            // ⚠️ *Unter dieser Zeile eine gleicher Art einfügen (D-830).*
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->insertedPart($id)), 'insert_part');
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->data->duplicate(
                    isset($_POST['node_record_id']) ? absint($_POST['node_record_id']) : 0
                )), 'duplicate_record');
            // D-1794: «Gruppenwert übernehmen» — the record's own value goes, it follows the node's live preset again.
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->claimed()->data->clear(
                    isset($_POST['node_record_id']) ? absint($_POST['node_record_id']) : 0,
                    $relation
                )), 'take_preset');
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->data->find($this->addVariant(
                    isset($_POST['node_record_id']) ? absint($_POST['node_record_id']) : 0
                ))), 'add_variant');
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($this->claimed()->data->removeRecord(
                    isset($_POST['node_record_id']) ? absint($_POST['node_record_id']) : 0
                )), 'delete_record');
            $acts->listen(ControlPressed::class, fn (ControlPressed $e): mixed => $e->answer($target === 0
                    ? __('No target chosen — the record stays where it is.', 'taxmod')
                    : $this->claimed()->movedRecord($id, isset($_POST['node_record_id']) ? absint($_POST['node_record_id']) : 0, $target)), 'move_record');

            $pressed = new ControlPressed($do, $id > 0 ? ($relation > 0 ? Address::ofEdge($id, $relation) : Address::ofNode($id)) : null);

            // *Eine unbekannte Kennung wirft weiterhin (Plan §4, do-parity-check).*
            if (! $acts->heard($pressed)) {
                throw new \InvalidArgumentException('Unknown action.');
            }

            (new \Taxmod\Core\Event\Dispatcher($acts))->dispatch($pressed);

            $outcome = $pressed->outcome();
            $stay    = $pressed->stay() ?? $stay;

            // ⚠️ A restore that leaves children behind must say so — it is the one outcome
            // where *done* would be a lie (D-347).
            // ⚠️ **An act that returns a sentence of its own keeps it.** *Clearing the trash is the one
            // act on this screen that cannot be undone, and a silent «Done.» would leave a person
            // guessing whether it ran — the answer then sits in the tree, which is exactly too late.*
            $message = 'ok';

            if (is_string($outcome) && $outcome !== '') {
                $message = $outcome;
            } elseif ($outcome instanceof RestoreResult && ! $outcome->everythingCameBack()) {
                $message = sprintf(
                    /* translators: %s is a comma-separated list of node names. */
                    __('Restored — but these were left where they are, because they were moved since: %s', 'taxmod'),
                    implode(', ', $outcome->leftBehind)
                );
            }
        } catch (\Taxmod\Core\Exception\RefusedByValidators $abgewiesen) {
            // *Alle Beschwerden des Akts sammelt sein Ereignis; sie überleben den Seitenwechsel mit ihrer Adresse (Plan Schritt 5, D-632).*
            $message = $abgewiesen->getMessage();
            ($pressed ?? null)?->complain(...$abgewiesen->complaints);
        } catch (ConcurrentChange $conflict) {
            // ⚠️ *D-1148: nothing was written. The input is kept for the dialog, which offers the current state or «save mine anyway».*
            $message  = __('Somebody else saved this record in the meantime. Nothing was written.', 'taxmod');
            $konflikt = $this->keepConflictingInput($do);
        } catch (DomainError $error) {
            // Exceptions inside the core, translated at the boundary (`CD-10`). The message is
            // the domain's own words, so it survives the redirect rather than being replaced by
            // a generic failure the person cannot act on.
            $message = $error->getMessage();

            // D-1909 (Earth r84): a value the chosen node does not allow, said in the person's language with the value.
            if ($error instanceof \Taxmod\Core\Exception\NotYetStorable && $error->choiceSays !== null) {
                /* translators: 1: the field, e.g. «Breite»; 2: what is allowed, e.g. «mittel». */
                $message = sprintf(__('«%1$s» follows the chosen value of another field: only %2$s is possible here. Nothing was saved.', 'taxmod'), $error->choiceSays['attribute'], $error->choiceSays['allowed']);
            }
        } catch (\InvalidArgumentException) {
            $message = __('Unknown action.', 'taxmod');
        } finally {
            $this->changelog->endAct();
        }

        // D-1554: saved, and still said — a value outside its range stands at its field and in the message.
        $gemeldet = $this->takeReported();

        if ($gemeldet !== []) {
            /* translators: %s: what the validators said, e.g. «below the minimum 3». */
            $message = trim(($message === 'ok' ? '' : $message) . ' ' . sprintf(__('Saved with a note: %s', 'taxmod'), implode('; ', array_map($this->complaintText(...), $gemeldet))));
            ($pressed ?? null)?->complain(...$gemeldet);
        }

        // Everything now happens **at** a node, so the person stays there rather than being
        // sent back to a screen with nothing selected.
        $extra = ['taxmod_message' => rawurlencode($message)];

        if (isset($konflikt) && $konflikt !== '') {
            $extra[self::CONFLICT] = $konflikt;
        }

        if (isset($pressed) && $pressed->complaints() !== []) {
            $extra[self::COMPLAINTS] = $this->keptComplaints($pressed->complaints());
        }

        // ⚠️ *Ein neuer Satz steht hinten — ohne diese Zeile landete er auf einer Seite, die niemand ansieht,
        // und «New record» sähe aus wie «nichts passiert» (D-763).*
        if (in_array($do, ['add_record', 'add_example', 'duplicate_record', 'add_variant'], true)) {
            $extra[self::RECORD_PAGE] = 'last';
        }

        // ⚠️ *Ein neuer Satz öffnet sich in der Vorschau, dort wird er ausgefüllt; ein gelöschter verlässt sie (D-785).*
        if (in_array($do, ['add_record', 'duplicate_record', 'add_variant'], true) && isset($outcome) && $outcome instanceof NodeRecord) {
            $extra[self::PREVIEW_RECORD] = (string) $outcome->id;
        }

        // D-1590 (2): «New record» under a filter takes the filter's values into the new record's form, as a suggestion.
        if ($do === 'add_record' && isset($outcome) && $outcome instanceof NodeRecord && $this->circumstance(self::RECORD_FILTER) !== null) {
            $extra[self::SUGGEST_FOR] = (string) $outcome->id;
        }

        if ($do === 'delete_record') {
            $extra[self::PREVIEW_RECORD] = null;
        }

        // ⚠️ *Ein neuer Filter beginnt bei Seite 1 — Seite 3 von zwölf Sätzen gibt es unter drei Treffern nicht (D-768).*
        if ($this->filterAfterAct !== false) {
            $extra[self::RECORD_FILTER] = $this->filterAfterAct;
            $extra[self::RECORD_PAGE]   = null;
        }

        // ⚠️ **`false` heisst «dieser Akt hat am Aufklappzustand nichts geändert»** — *und `null`
        // heisst «alles zu». Die zwei auseinanderzuhalten ist der ganze Punkt: schriebe ein
        // geschlossener Zustand nichts in `$extra`, fiele {@see backTo()} auf den **mitgeschickten**
        // Umstand zurück, und die Zeile ginge nie wieder zu.*
        if ($this->openRowsAfterAct !== false) {
            $extra[self::OPEN_ROWS] = $this->openRowsAfterAct;
        }

        if ($this->kindPendingAfterAct !== false) {
            $extra[self::KIND_PENDING] = $this->kindPendingAfterAct;
        }

        if ($this->movePendingAfterAct !== false) {
            $extra[self::MOVE_PENDING] = $this->movePendingAfterAct;
        }

        if ($this->moveLosesAfterAct !== false) {
            $extra[self::MOVE_LOSES] = $this->moveLosesAfterAct;
        }

        // ⚠️ *Ist ein Satz in der Vorschau geöffnet, landet die Seite nach dem Akt wieder an seiner Eingabe (D-788) — sein Befund an der
        // Stückliste: «add line … is reloading the page and losses the selected dataset». Gemessen blieb der Satz in der Adresse; ohne
        // Anker sprang die Seite aber nach oben, weg von der Zeile, die gerade dazukam.*
        $adresse = $this->backTo($stay, $extra);

        if (str_contains($adresse, self::PREVIEW_RECORD . '=')) {
            $adresse .= '#taxmod-preview-edit';
        }

        // ⚠️ *Bearbeitet auf der Seite eines Moduls (D-1025): zurück dorthin, mit der Meldung des Akts.*
        $zurueck = isset($_POST[self::RETURN_TO]) ? wp_validate_redirect(esc_url_raw(wp_unslash((string) $_POST[self::RETURN_TO])), '') : '';

        if ($zurueck !== '' && str_starts_with($zurueck, admin_url())) {
            // A22: a conflict keeps its key, so the module's page opens the same dialog as the modeller's ({@see recordEditor()}).
            $adresse = add_query_arg(['taxmod_message' => $extra['taxmod_message'], self::CONFLICT => $extra[self::CONFLICT] ?? null], $zurueck);
        }

        if (! empty($_POST[self::QUIET])) {
            $this->answerQuietly($do, $message, $adresse, isset($konflikt));
        }

        wp_safe_redirect($adresse);
        exit;
    }

    /**
     * The answer to a background save: the page stays and keeps what was typed meanwhile ([D-1089](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *An act outside {@see self::QUIET_ACTS} still names the address the page must go to; the script goes there.*
     */
    private function answerQuietly(string $do, string $message, string $adresse, bool $conflict = false): never
    {
        $ok = $message === 'ok';

        wp_send_json([
            'ok'      => $ok,
            'message' => $ok ? __('Saved.', 'taxmod') : $message,
            // ⚠️ *A conflict goes to the page with its dialog (D-1148); staying would let the next autosave meet the same refusal.*
            'goto'    => in_array($do, self::QUIET_ACTS, true) && ! $conflict ? null : $adresse,
            // ⚠️ *The versions after this save, so the form's next autosave carries them and does not collide with itself (D-1148).*
            'versions' => $ok && $do === 'save_record' ? $this->stampFor(isset($_POST['node_record_id']) ? absint($_POST['node_record_id']) : 0) : null,
        ]);

        exit;
    }

    /**
     * The address a person should land on after an act — **with every circumstance still on it**.
     *
     * ```mermaid
     * flowchart LR
     *   A["an act"] --> B["backTo()"]
     *   B --> N["the node"] & C["the folded branches"] & H["show hidden"]
     * ```
     *
     * ⚠️ **This exists because a circumstance was dropped three times in a row.** The owner reported
     * the third: *when I press delete, «show hidden nodes» flips.* It did — and so did the folded set,
     * which nobody had noticed: the redirect carried only `page`, the message and the node, while the
     * **links** in the tree carried `taxmod_collapsed` and the hidden toggle carried both. *Three
     * places assembling the same URL, each remembering a different subset.*
     *
     * ⚠️ **So there is one place now, and adding a fourth circumstance means changing one line.** That
     * is the whole reason it is a method rather than three careful copies — the copies were careful and
     * still disagreed.
     *
     * ⚠️ *A circumstance is not model state ([D-389](../../../docs/NewConcept/90-decision-log.md),
     * [D-396](../../../docs/NewConcept/90-decision-log.md)) — it is who is looking, right now. It rides
     * in the query string precisely so that it is **not** stored, and the price of that is having to
     * carry it, which is what this pays.*
     *
     * @param array<string, string> $extra
     */
    /**
     * A typed value as the person meant it: tags stripped, but a lone `<` stays a `<`.
     *
     * ⚠️ *`sanitize_text_field()` turns a lone `<` into the entity `&lt;` before it strips tags, and the
     * core escapes on output — so «< 120°» was stored as `&lt; 120°` and shown as «&amp;lt; 120°».*
     */
    private static function typedText(string $raw): string
    {
        return trim(str_replace('&lt;', '<', self::keepingOctets(self::keepingPlaceholders(wp_unslash($raw)), 'sanitize_text_field')));
    }

    /**
     * A placeholder in angle brackets is text, not a tag: «tcp://<IP-der-Bridge>:8888» was stored as «tcp://:8888» (29.12., project
     * 147787). Only a word that names no HTML element and carries no attribute (no «=», no quotes) is kept; its «<» goes through the
     * filter as «&lt;» and comes back as «<» with the others. A real tag such as «<b>» is still taken out.
     */
    private static function keepingPlaceholders(string $text): string
    {
        $kept = (string) preg_replace_callback('/<([\p{L}\p{N}][\p{L}\p{N} ._:\/-]*)>/u', static function (array $m): string {
            $name = strtolower((string) preg_split('/[\s\/]/', $m[1])[0]);

            return in_array($name, self::HTML_ELEMENTS, true) ? $m[0] : '&lt;' . $m[1] . '>';
        }, $text);

        // Earth r105: a «<» that cannot open a tag — «<->», «<=», «< 5V» — is text as well: «Spannungsregler 230V <-> 5V» lost its
        // arrow. A tag, a comment or a doctype starts with a letter, «/», «!» or «?»; only such a «<» is left to the filter.
        return (string) preg_replace('/<(?![\p{L}\/!?])/u', '&lt;', $kept);
    }

    /** The element names a placeholder may not take: what WordPress and a browser would read as a tag. */
    private const HTML_ELEMENTS = ['a', 'abbr', 'address', 'area', 'article', 'aside', 'audio', 'b', 'base', 'bdi', 'bdo', 'blockquote', 'body', 'br',
        'button', 'canvas', 'caption', 'cite', 'code', 'col', 'colgroup', 'data', 'datalist', 'dd', 'del', 'details', 'dfn', 'dialog', 'div', 'dl',
        'dt', 'em', 'embed', 'fieldset', 'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'head', 'header', 'hr',
        'html', 'i', 'iframe', 'img', 'input', 'ins', 'kbd', 'label', 'legend', 'li', 'link', 'main', 'map', 'mark', 'math', 'menu', 'meta',
        'meter', 'nav', 'noscript', 'object', 'ol', 'optgroup', 'option', 'output', 'p', 'param', 'picture', 'pre', 'progress', 'q', 'rp', 'rt',
        'ruby', 's', 'samp', 'script', 'section', 'select', 'slot', 'small', 'source', 'span', 'strong', 'style', 'sub', 'summary', 'sup', 'svg',
        'table', 'tbody', 'td', 'template', 'textarea', 'tfoot', 'th', 'thead', 'time', 'title', 'tr', 'track', 'u', 'ul', 'var', 'video', 'wbr'];

    /**
     * Sanitises a text but keeps its percent-encoded octets.
     *
     * ⚠️ *`sanitize_text_field` and `sanitize_textarea_field` drop every `%xx`: a source link sent as `…/ISA%20Ram%20Board%20v1.pdf` was
     * stored as `…/ISARamBoardv1.pdf` — a dead link, and `altered` said nothing because the field is a media field (record 136464,
     * acts 857732/857735). The octets are hidden from the filter and put back afterwards; the value is stored as sent, not decoded.*
     *
     * @param callable(string): string $sanitize
     */
    private static function keepingOctets(string $text, callable $sanitize): string
    {
        $mark = "\u{E000}";

        return str_replace($mark, '%', $sanitize((string) preg_replace('/%([0-9A-Fa-f]{2})/', $mark . '$1', str_replace($mark, '', $text))));
    }

    /**
     * Ein Wert, wie er für sein Feld gespeichert wird: Blockmarkup bleibt Markup, alles andere schlichter Text (D-1734).
     *
     * ⚠️ *Gemessen am 2026-12-08 (Akt 839435): `sanitize_text_field` nahm der Seitenvorlage «Retro Projekt» jedes Tag und jeden
     * Zeilenumbruch aus «Vorgabe» — die Vorlage stand ohne Blöcke da. Ein Feld, dessen Code-Renderer die Sprache «html» trägt,
     * behält sein Markup; wer `unfiltered_html` nicht hat, bekommt es durch `wp_kses_post`, wie WordPress einen Beitrag speichert.*
     */
    private function typedFor(Relation $relation, string $raw): string
    {
        if (! $this->rendering->holdsMarkup($relation)) {
            // D-1735: a multi-line field (textarea, code) keeps its line breaks; every other text stays one line.
            return $this->rendering->isMultiline($relation)
                // A browser sends a text area's breaks as \r\n; stored is one kind of break, \n.
                ? trim(str_replace(["\r\n", "\r", '&lt;'], ["\n", "\n", '<'], self::keepingOctets(self::keepingPlaceholders(wp_unslash($raw)), 'sanitize_textarea_field')))
                : self::typedText($raw);
        }

        $text = wp_unslash($raw);

        return trim(current_user_can('unfiltered_html') ? $text : wp_kses_post($text));
    }

    /**
     * One circumstance, from wherever this request happens to be carrying it.
     *
     * ⚠️ **A page load has it in the query string, an act has it in the posted form.** Those are the
     * only two ways it can arrive, and a reader that knows one of them works exactly half the time —
     * which is how «show hidden» kept disappearing after the first fix.
     *
     * ⚠️ *Never `$_REQUEST`: it folds cookies in too, and a circumstance that could come from a cookie
     * would be one that outlives the visit it belongs to.*
     */
    private function circumstance(string $key): ?string
    {
        $raw = $_POST[$key] ?? $_GET[$key] ?? null;

        if ($raw === null || $raw === '') {
            return $this->embedded[$key] ?? null;
        }

        return sanitize_text_field(wp_unslash((string) $raw));
    }

    /**
     * Alle Umstände dieser Seite, wie ein Formular sie mitschicken muss.
     *
     * ⚠️ **Eine Stelle, weil es vorher fünf waren und sie sich unterschieden.** *{@see hidden()}
     * legte den Faltzustand samt Rückfall hinein, {@see submissionFor()} las nur `$_GET` — und drei
     * von Hand gebaute {@see Submission} legten gar nichts hinein. **Gemessen an der Seite von
     * `Adresse`: 10 von 17 Formularen trugen den Faltzustand nicht**, und jeder Akt aus einem von
     * ihnen liess die Seite auf «alles zu» zurückfallen.*
     *
     * ⚠️ **Der Rückfall auf den gemerkten Zustand ist der Kern** ({@see $foldStateForLinks}): eine
     * frische Seite bringt keinen Parameter mit, hat aber eine berechnete Vorgabe. Wer nur `$_GET`
     * liest, schickt dort nichts — und «nichts» heisst beim nächsten Aufruf «alles zu»
     * ([D-480](../../../docs/NewConcept/90-decision-log.md), [D-615](../../../docs/NewConcept/90-decision-log.md)).
     *
     * @return array<string, string|null> leere Werte fallen im `array_filter` des Aufrufers heraus
     */
    private function circumstances(): array
    {
        return [
            'taxmod_collapsed' => $this->circumstance('taxmod_collapsed') ?? $this->foldStateForLinks,
            'taxmod_hidden'    => $this->circumstance('taxmod_hidden'),
            self::OPENED_FOR   => $this->openedPathForLinks,
            // ⚠️ *Sonst klappt jedes Speichern die Zeile wieder zu, die man gerade aufgeklappt hat —
            // derselbe Verlust, den der Faltzustand dreimal erlitten hat.*
            self::OPEN_ROWS    => $this->circumstance(self::OPEN_ROWS),
            // ⚠️ *Sonst verlässt jeder Akt den eingegrenzten Ast (D-1574).*
            self::SCOPE        => $this->circumstance(self::SCOPE),
            self::HOST         => $this->circumstance(self::HOST),
            self::SCOPED_TAB   => $this->circumstance(self::SCOPED_TAB),
            // ⚠️ *Sonst springt jedes Speichern auf Seite 1 zurück, weg von dem Satz, den man gerade bearbeitet hat (D-763).*
            self::RECORD_PAGE  => $this->circumstance(self::RECORD_PAGE),
            // ⚠️ *Sonst hebt jedes Speichern den Filter auf, unter dem man gerade arbeitet (D-768).*
            self::RECORD_FILTER => $this->circumstance(self::RECORD_FILTER),
            // ⚠️ *Sonst verschwindet die Liste der entfernten Felder nach «Restore» wieder (D-820).*
            self::SHOW_REMOVED => $this->circumstance(self::SHOW_REMOVED),
            // ⚠️ *Sonst klappt jeder Akt an einem geerbten Feld seine Zeilen wieder weg (D-871).*
            self::SHOW_INHERITED => $this->circumstance(self::SHOW_INHERITED),
            // ⚠️ *Sonst wechselt die Vorschau nach jedem Speichern auf den ersten Satz zurück (D-785).*
            self::PREVIEW_RECORD => $this->circumstance(self::PREVIEW_RECORD),
        ];
    }

    /**
     * Welche Feldzeilen aufgeklappt sind — Kanten-Id ⇒ `true`.
     *
     * ⚠️ **Leer ist die Vorgabe, und das ist der Beschluss und keine Gestaltung**
     * ([D-666](../../../docs/NewConcept/90-decision-log.md)): *«Standard ist nicht ausgeklappt — das
     * heisst auch nicht gelesen.» Eine leere Menge heisst hier: keine einzige Kette über Kante,
     * Zielknoten und Vorfahren ([D-602](../../../docs/NewConcept/90-decision-log.md)).*
     *
     * ⚠️ *Durch `absint()` gelesen, also fällt heraus, was keine Id ist — die Adresse wird nicht
     * geglaubt (`CD-5`). Ob die Kante zu diesem Knoten gehört, entscheidet der Zeichner: sie kann nur
     * aufklappen, was er ohnehin zeichnet.*
     *
     * @return array<int, bool>
     */
    private function openFieldRows(): array
    {
        $roh = $this->circumstance(self::OPEN_ROWS);

        if ($roh === null) {
            return [];
        }

        $aus = [];

        foreach (explode(',', $roh) as $eine) {
            $id = absint($eine);

            if ($id !== 0) {
                $aus[$id] = true;
            }
        }

        return $aus;
    }

    /**
     * Dieselbe Menge, mit einer Kante mehr oder weniger — als Zeichenkette für die Adresse.
     *
     * ⚠️ *Ein Umschalter und kein Öffner: derselbe Knopf schliesst wieder, wie das Auge in der
     * Baumzeile. Leer wird zu `null`, damit `add_query_arg` den Parameter fallen lässt statt ein
     * leeres «offen» mitzuschleppen.*
     */
    private function openFieldRowsToggled(int $relationId): ?string
    {
        $offen = $this->openFieldRows();

        if (isset($offen[$relationId])) {
            unset($offen[$relationId]);
        } else {
            $offen[$relationId] = true;
        }

        return $offen === [] ? null : implode(',', array_keys($offen));
    }

    /** Ein Sprung ist ein Aufruf des Zielknotens mit gesetztem Filter und ab Seite 1 ([D-769](../../../docs/NewConcept/90-decision-log.md)). */
    private function jumpAddress(int $ziel, int $feld, string $wert): string
    {
        return $this->backTo($ziel, [
            self::RECORD_FILTER => self::encodeFilter([$feld => $wert]),
            self::RECORD_PAGE   => null,
        ]);
    }

    private function backTo(?int $nodeId, array $extra = []): string
    {
        return add_query_arg(
            array_filter([
                'page'        => $this->pageSlug(),
                'taxmod_node' => $nodeId,
                // ⚠️ **From the query string *or* the posted form**, and it has to be both. A page
                // load carries them in the URL; an **act** is a POST to `admin-post.php`, which has no
                // query string — so the form carries them instead ({@see submissionFor()}). *Reading
                // only `$_GET` was my first attempt at this and it fixed nothing, because by the time
                // the redirect is built there is no `$_GET` left.*
                // ⚠️ **Der gemerkte Zustand als Rückfall, und das ist das «Fortschreiben».** *Eine
                // frische Seite bringt keinen Parameter mit, hat aber eine berechnete Vorgabe — die
                // muss in die Links, sonst rechnet der nächste Klick neu und klappt zu, was gerade
                // aufgeklappt wurde. {@see $foldStateForLinks}*
                'taxmod_collapsed' => $this->circumstance('taxmod_collapsed') ?? $this->foldStateForLinks,
                'taxmod_hidden'    => $this->circumstance('taxmod_hidden'),
                // ⚠️ **Nur, wenn das Ziel dasselbe ist.** *Der Merker sagt «für diesen Knoten ist der
                // Weg schon offen» — führt der Link auf einen **anderen** Knoten, ist das nicht mehr
                // wahr, und ihn trotzdem mitzunehmen hiesse, dessen Weg zugeklappt zu lassen.*
                //
                // ⚠️ *Auf dem POST-Weg lief {@see render()} nicht — dort bringt ihn das Formular mit
                // ({@see submissionFor()}), genauso wie den Faltzustand.*
                self::OPENED_FOR   => $nodeId !== null
                    && (string) $nodeId === ($this->openedPathForLinks ?? $this->circumstance(self::OPENED_FOR))
                        ? (string) $nodeId
                        : null,
                // ⚠️ *Die aufgeklappten Feldzeilen sind ein Umstand wie der Faltzustand — sie müssen
                // jeden Akt überleben, sonst klappt das Speichern zu, was man gerade geöffnet hat.*
                self::OPEN_ROWS    => $this->circumstance(self::OPEN_ROWS),
                // ⚠️ *Sonst verlässt jeder Link den eingegrenzten Ast (D-1574).*
                self::SCOPE        => $this->circumstance(self::SCOPE),
                self::HOST         => $this->circumstance(self::HOST),
                self::SCOPED_TAB   => $this->circumstance(self::SCOPED_TAB),
                // ⚠️ *Die Seite der Datensätze gilt nur für den Knoten, auf dem geblättert wurde — ein Link
                // auf einen anderen beginnt bei Seite 1, wie der Merker oben (D-763).*
                self::RECORD_PAGE  => $nodeId !== null && $nodeId === absint(wp_unslash($_POST['id'] ?? $_GET['taxmod_node'] ?? 0))
                    ? $this->circumstance(self::RECORD_PAGE)
                    : null,
                // ⚠️ *Der Filter nennt Kanten dieses Knotens — auf einem anderen hiesse er nichts (D-768).*
                self::RECORD_FILTER => $nodeId !== null && $nodeId === absint(wp_unslash($_POST['id'] ?? $_GET['taxmod_node'] ?? 0))
                    ? $this->circumstance(self::RECORD_FILTER)
                    : null,
                // ⚠️ *Der Satz in der Vorschau gehört diesem Knoten — auf einem anderen gibt es ihn nicht (D-785).*
                self::PREVIEW_RECORD => $nodeId !== null && $nodeId === absint(wp_unslash($_POST['id'] ?? $_GET['taxmod_node'] ?? 0))
                    ? $this->circumstance(self::PREVIEW_RECORD)
                    : null,
                // ⚠️ *Die aufgeklappten geerbten Felder gelten für diesen Knoten; ein anderer beginnt zugeklappt (D-871).*
                self::SHOW_INHERITED => $nodeId !== null && $nodeId === absint(wp_unslash($_POST['id'] ?? $_GET['taxmod_node'] ?? 0))
                    ? $this->circumstance(self::SHOW_INHERITED)
                    : null,
                // ⚠️ *Die offene Liste der entfernten Felder gilt für diesen Knoten; ein anderer beginnt geschlossen (D-820).*
                self::SHOW_REMOVED => $nodeId !== null && $nodeId === absint(wp_unslash($_POST['id'] ?? $_GET['taxmod_node'] ?? 0))
                    ? $this->circumstance(self::SHOW_REMOVED)
                    : null,
                // ⚠️ **`$extra` comes last so a caller can override a circumstance rather than only add
                // to it.** The hidden toggle is the caller that needs it: passing `null` for
                // `taxmod_hidden` replaces the ambient value and `array_filter` then drops the key —
                // which is what *stop showing hidden nodes* has to mean in a URL.
                ...$extra,
            ]),
            admin_url('admin.php')
        );
    }

    /**
     * The message after an act — **and it does not push the page down**.
     *
     * ⚠️ **The owner found the real cause of the jump here, after three attempts at the tree:** *I see
     * now why the whole page jumps — because of the message output at the top. Can that be prevented and
     * the messages still kept?* **Yes**, and it is the better diagnosis: the tree was being restored
     * correctly and then everything below a newly inserted notice moved down anyway.
     *
     * ⚠️ **So the notice leaves the flow.** `position: fixed` means it overlays instead of displacing —
     * the page after an act is laid out exactly as the page before it, which is what makes a restored
     * scroll offset land where it was measured.
     *
     * ⚠️ **Its own class rather than WordPress's `notice`, and that is deliberate.** `wp-admin` moves
     * every `.notice` to just under the `h1` with script of its own, which would put it back into the
     * flow and undo this. *Keeping the colours means writing them; keeping the position means not being
     * called `notice`.*
     *
     * ⚠️ *It fades on its own after a few seconds, because a fixed overlay that stays would sit on top
     * of the tree until the next reload. The animation is CSS, so nothing here has to know about time.*
     */
    /**
     * Verschieben — und **ohne Ziel steht ein Satz da**, kein Fehler aus der Maschine.
     *
     * ⚠️ *Gemessen am 2026-09-06: ein abgeschicktes `move` ohne gewaehltes Ziel kam als `target=0`
     * an, der Kern suchte den Knoten 0 und der Benutzer las «No node with id 0.» — englisch, an der
     * Textdomaene vorbei (`AR-2`) und ueber etwas, das er nie getan hat. **Ein leeres Ziel ist keine
     * Stoerung, sondern eine unfertige Eingabe**, und die wird hier beantwortet, wo Benutzertext
     * hingehoert.*
     *
     * @return Node|string Der verschobene Knoten, oder der Grund, warum nichts geschah.
     */
    private function movedTo(int $id, int $target): Node|string
    {
        if ($target <= 0) {
            return __('Nothing was chosen — pick a node in the dialog first, then «Move here».', 'taxmod');
        }

        // ⚠️ **Unter `Primitives` und `Settings` gibt es keine Einträge** ([D-677](../../../docs/NewConcept/90-decision-log.md),
        // [D-691](../../../docs/NewConcept/90-decision-log.md)) — *und wer dorthin zieht, nimmt seine
        // Einträge mit: die mit Verwender bleiben Teile, die ohne gehen nach Bestätigung in den Schatten
        // ([D-701](../../../docs/NewConcept/90-decision-log.md)). Nichts wird still gelöscht.*
        $knoten = $this->editor->find($id);
        $ziel   = $this->editor->find($target);
        $ast    = $ziel === null ? null : $this->framework->branchOf($ziel);

        if ($knoten !== null && $ziel !== null && $ast !== null && $ast->underPrimitives()) {
            $ohneVerwender = $this->data->unheldUserRecordsUnder($knoten);
            $bestaetigt    = ! empty($_POST[self::MOVE_CONFIRM]);

            if ($ohneVerwender['records'] > 0 && ! $bestaetigt) {
                $this->movePendingAfterAct = implode(':', [$id, $target, $ohneVerwender['records'], $ohneVerwender['values']]);

                throw NotYetStorable::moveNeedsConfirmation($knoten->name, $ziel->name, $ohneVerwender['records'], $ohneVerwender['values']);
            }

            if ($ohneVerwender['records'] > 0) {
                $this->data->shadowUnheldUserRecordsUnder($knoten);
            }
        }

        // ⚠️ **[D-155](../../../docs/NewConcept/90-decision-log.md): vor dem Umzug sagen, welche geerbten Felder wegfallen und wie viele
        // Sätze dort einen Wert haben** — F47 (19.12.): «Motortreiber» ging von «Module» nach «Motoren» ohne ein Wort, neun Felder
        // mit Werten in vier Sätzen waren danach nur noch versteckt. *Die Werte bleiben gespeichert; erst die Bestätigung zieht um. Nach der Frage unter
        // `Primitives` (D-701): deren Bestätigung deckt den Umzug ganz.*
        if ($knoten !== null && $ziel !== null && empty($_POST[self::MOVE_CONFIRM_FIELDS]) && empty($_POST[self::MOVE_CONFIRM])) {
            $verloren = $this->data->fieldsLostByMove($knoten, $ziel);

            if ($verloren !== []) {
                $this->moveLosesAfterAct = $id . ':' . $target;

                // *Ein Satz an den Benutzer, kein Fehler aus dem Kern — übersetzt wie jedes Wort dieser Seite (Earth-e2e 0.2.423).*
                return sprintf(
                    /* translators: 1: node, 2: target, 3: number of fields. */
                    _n(
                        'Under «%2$s», «%1$s» no longer inherits %3$d field. Nothing was moved yet — read below what comes along and confirm.',
                        'Under «%2$s», «%1$s» no longer inherits %3$d fields. Nothing was moved yet — read below what comes along and confirm.',
                        count($verloren),
                        'taxmod'
                    ),
                    $knoten->name,
                    $ziel->name,
                    count($verloren)
                );
            }
        }

        return $this->moveKeepingFields($id, $target);
    }

    /**
     * Verschieben, ohne dass Daten verschwinden: geerbte Felder, die danach fehlen und im Ast Werte haben, werden eigene Felder des
     * Knotens, mit ihren Werten (D-155, D-750; F47, sein Wort 19.12. «verschwinden dürfen sie nicht einfach»). Felder ohne Wert im Ast
     * bleiben beim alten Besitzer zurück. *Der eine Weg für die Maske und `apply` `move_node`.*
     */
    public function moveKeepingFields(int $id, int $target): Node
    {
        $knoten = $this->editor->find($id);
        $ziel   = $this->editor->find($target);
        $mit    = $knoten === null || $ziel === null ? [] : array_values(array_map(
            static fn (array $f): \Taxmod\Core\Model\Relation => $f['relation'],
            array_filter($this->data->fieldsLostByMove($knoten, $ziel), static fn (array $f): bool => $f['records'] > 0)
        ));
        $gezogen = $this->editor->move($id, $target);

        if ($mit !== []) {
            $this->editor->takeFieldsAlong($id, $mit);
        }

        return $gezogen;
    }

    /**
     * Der wartende Umzug, als Satz mit Knopf — gezeichnet auf der Seite des Knotens, der ziehen soll.
     *
     * ⚠️ *Skriptfrei wie die Sperre (D-689) und der Aufklapper (D-666): der Umstand kommt über die
     * Weiterleitung, der Knopf ist derselbe Akt «move» mit dem Feld «ich bestätige».*
     */
    private function movePendingForm(Node $selected): string
    {
        $roh = $this->circumstance(self::MOVE_PENDING);

        if ($roh === null || preg_match('/^(\d+):(\d+):(\d+):(\d+)$/', $roh, $t) !== 1 || (int) $t[1] !== $selected->id) {
            return '';
        }

        $ziel = $this->editor->find((int) $t[2]);

        if ($ziel === null) {
            return '';
        }

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-acts taxmod-move-pending">'
            . $this->hidden($selected->id)
            . '<input type="hidden" name="target" value="' . (int) $t[2] . '">'
            . '<input type="hidden" name="' . self::MOVE_CONFIRM . '" value="1">'
            . '<span class="description">' . esc_html(sprintf(
                /* translators: 1: node, 2: target, 3: entries, 4: values. */
                _n(
                    'Move «%1$s» under «%2$s»: %3$d entry with %4$d values that nothing refers to goes to the shadow.',
                    'Move «%1$s» under «%2$s»: %3$d entries with %4$d values that nothing refers to go to the shadow.',
                    (int) $t[3],
                    'taxmod'
                ),
                $selected->name,
                $ziel->name,
                (int) $t[3],
                (int) $t[4]
            )) . '</span> '
            . ControlMarkup::button(new Control('do', 'move', __('I confirm — move it', 'taxmod'), __('The entries go to the shadow and can be brought back from there.', 'taxmod'), true, true, 'trash', address: Address::ofNode($selected->id)))
            . '</form>';
    }

    /**
     * Der Umzug, der geerbte Felder kostet, als Satz mit Knopf (D-155, F47) — jedes Feld mit der Zahl der Sätze, die dort einen Wert haben.
     *
     * *Skriptfrei wie {@see movePendingForm()}: derselbe Akt «move», mit dem Feld «die Felder habe ich gelesen».*
     */
    private function moveLosesForm(Node $selected): string
    {
        $roh = $this->circumstance(self::MOVE_LOSES);

        if ($roh === null || preg_match('/^(\d+):(\d+)$/', $roh, $t) !== 1 || (int) $t[1] !== $selected->id) {
            return '';
        }

        $ziel     = $this->editor->find((int) $t[2]);
        $verloren = $ziel === null ? [] : $this->data->fieldsLostByMove($selected, $ziel);

        if ($verloren === []) {
            return '';
        }

        $mit  = array_values(array_filter($verloren, static fn (array $f): bool => $f['records'] > 0));
        $ohne = array_values(array_filter($verloren, static fn (array $f): bool => $f['records'] === 0));
        $saetze = [];

        if ($mit !== []) {
            $saetze[] = sprintf(
                /* translators: %s: fields with the records holding a value. */
                __('Fields with values come along as fields of their own, with their values: %s.', 'taxmod'),
                implode(', ', array_map(
                    /* translators: 1: field, 2: records holding a value. */
                    static fn (array $f): string => sprintf(_n('%1$s (%2$d record with a value)', '%1$s (%2$d records with a value)', $f['records'], 'taxmod'), $f['relation']->name, $f['records']),
                    $mit
                ))
            );
        }

        if ($ohne !== []) {
            $saetze[] = sprintf(
                /* translators: %s: fields without a value. */
                __('Fields without a value stay behind with their owner: %s.', 'taxmod'),
                implode(', ', array_map(static fn (array $f): string => $f['relation']->name, $ohne))
            );
        }

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-acts taxmod-move-pending">'
            . $this->hidden($selected->id)
            . '<input type="hidden" name="target" value="' . (int) $t[2] . '">'
            . '<input type="hidden" name="' . self::MOVE_CONFIRM_FIELDS . '" value="1">'
            . '<span class="description">' . esc_html(sprintf(
                /* translators: 1: node, 2: target. */
                __('Move «%1$s» under «%2$s»: there it no longer inherits every field.', 'taxmod'),
                $selected->name,
                $ziel->name
            ) . ' ' . implode(' ', $saetze)) . '</span> '
            . ControlMarkup::button(new Control('do', 'move', __('I confirm — move it', 'taxmod'), __('The node moves; fields with values become its own.', 'taxmod'), true, true, 'warning', address: Address::ofNode($selected->id)))
            . '</form>';
    }

    /** What the form read (D-1148); a form without the field — an old tab — is not checked, as before. */
    private function submittedStamp(): RecordStamp
    {
        return RecordStamp::parse(isset($_POST[self::RECORD_VERSIONS]) ? sanitize_text_field(wp_unslash((string) $_POST[self::RECORD_VERSIONS])) : '');
    }

    /** This screen after the check of what the row read — for the acts on a whole record, delete and move (D-1148). */
    private function claimed(): self
    {
        $this->data->claim($this->submittedStamp());

        return $this;
    }

    /**
     * The versions of a record and of every part it shows, as the form carries them (D-1148).
     *
     * ⚠️ *A part belongs to its head (composition): somebody changing a part changes what this form shows, so its version is in the
     * stamp too. Asked for one record — the one open in the form — so the page does not pay it per row.*
     */
    private function stampFor(int $recordId): string
    {
        $satz = $recordId > 0 ? $this->data->find($recordId) : null;

        if ($satz === null) {
            return '';
        }

        $ids     = [$recordId];
        $sammeln = static function (array $teile) use (&$sammeln, &$ids): void {
            foreach ($teile as $liste) {
                foreach ($liste as $teil) {
                    $ids[] = (int) $teil['id'];
                    $sammeln($teil['teile'] ?? []);
                }
            }
        };

        $sammeln($this->rendering->partsOfRecord($recordId, $this->editor->fieldsOf($satz->nodeId)));

        return $this->data->stampOf(array_values(array_unique($ids)))->text();
    }

    /**
     * Keep the refused input for «Save mine anyway» — per person and for an hour, then it is gone (D-1148).
     *
     * @return string the key the dialog names, empty when there is nothing to keep
     */
    private function keepConflictingInput(string $do): string
    {
        if ($do !== 'save_record') {
            return '';
        }

        // ⚠️ *Lower case, because the key comes back through `sanitize_key()`, and the option cache knows names only as written.*
        $key = strtolower(wp_generate_password(12, false));

        set_transient(self::CONFLICT . '_' . get_current_user_id() . '_' . $key, [
            'node_record_id'      => isset($_POST['node_record_id']) ? absint($_POST['node_record_id']) : 0,
            self::VALUE_FIELD     => isset($_POST[self::VALUE_FIELD]) && is_array($_POST[self::VALUE_FIELD]) ? $_POST[self::VALUE_FIELD] : [],
            self::OWN_VALUE_FIELD => isset($_POST[self::OWN_VALUE_FIELD]) ? (string) $_POST[self::OWN_VALUE_FIELD] : null,
            'record_type'         => isset($_POST['record_type']) ? (string) $_POST['record_type'] : null,
            'label_locale'        => isset($_POST['label_locale']) ? (string) $_POST['label_locale'] : null,
            // Stefan 12.12. (Material 46990): which fields the person changed — only these are written «anyway» (admin.js sends them).
            self::CHANGED_FIELDS  => isset($_POST[self::CHANGED_FIELDS]) && is_array($_POST[self::CHANGED_FIELDS]) ? array_map('strval', $_POST[self::CHANGED_FIELDS]) : null,
        ], HOUR_IN_SECONDS);

        return $key;
    }

    /** «Save mine anyway»: the kept input goes through the same save, now without the check — the person has seen the conflict. */
    private function saveKeptInput(int $nodeId): void
    {
        $key  = isset($_POST[self::CONFLICT]) ? sanitize_key(wp_unslash((string) $_POST[self::CONFLICT])) : '';
        $name = self::CONFLICT . '_' . get_current_user_id() . '_' . $key;
        $kept = $key === '' ? false : get_transient($name);

        if (! is_array($kept)) {
            throw NotYetStorable::refusedByValidators(__('The kept input is no longer there — please enter it again.', 'taxmod'));
        }

        delete_transient($name);

        // ⚠️ Stefan 12.12., Material 46990: somebody else had set «Verdrahtung» meanwhile; «save mine anyway» wrote the whole old form
        // and emptied it. Only what the person changed is written now; a form that did not say what changed is written whole, as before.
        $geaendert = $kept[self::CHANGED_FIELDS] ?? null;
        unset($kept[self::CHANGED_FIELDS]);

        if (is_array($geaendert) && is_array($kept[self::VALUE_FIELD] ?? null)) {
            $kept[self::VALUE_FIELD] = self::onlyChanged($kept[self::VALUE_FIELD], array_fill_keys(array_map(static fn (string $g): string => wp_unslash($g), $geaendert), true), self::VALUE_FIELD);
        }

        foreach ($kept as $feld => $wert) {
            if ($wert !== null) {
                $_POST[$feld] = $wert;
            }
        }

        $this->saveRecord($nodeId);
    }

    /**
     * The submitted values without the plain (one-input) fields the form reports untouched.
     *
     * @param array<int|string, mixed> $submitted relation id ⇒ characters or rows, as posted
     * @return array<int|string, mixed>
     */
    private function withoutUntouchedPlainFields(array $submitted, int $recordId): array
    {
        // A new record takes what its form shows, presets included; only an existing record keeps what nobody touched.
        if ($recordId === 0 || ! isset($_POST[self::CHANGED_FIELDS]) || ! is_array($_POST[self::CHANGED_FIELDS])) {
            return $submitted;
        }

        $changed = array_fill_keys(array_map(static fn (mixed $g): string => wp_unslash((string) $g), $_POST[self::CHANGED_FIELDS]), true);

        return array_filter($submitted, static function (mixed $value, int|string $relation) use ($changed, $recordId): bool {
            if (is_array($value)) {
                return true;
            }

            return isset($changed[self::VALUE_FIELD . '[' . $relation . ']'])
                || isset($changed[self::VALUE_FIELD . '[' . $recordId . '][' . $relation . ']']);
        }, ARRAY_FILTER_USE_BOTH);
    }

    /** The form field names a person changed, as admin.js names them (`taxmod_changed[]`). */
    private const CHANGED_FIELDS = 'taxmod_changed';

    /**
     * The submitted values whose field is among the changed ones — a field is named like its inputs up to `[values]` (admin.js `group()`).
     *
     * @param array<int|string, mixed> $submitted
     * @param array<string, true>      $changed
     * @return array<int|string, mixed>
     */
    private static function onlyChanged(array $submitted, array $changed, string $prefix): array
    {
        $out = [];

        foreach ($submitted as $key => $value) {
            $name = $prefix . '[' . $key . ']';

            if (isset($changed[$name])) {
                $out[$key] = $value;
            } elseif (is_array($value) && (string) $key !== 'values') {
                $inner = self::onlyChanged($value, $changed, $name);

                if ($inner !== []) {
                    $out[$key] = $inner;
                }
            }
        }

        return $out;
    }

    /** The one conflict dialog (D-1148, D-804): what happened, the current state behind it, and the way to write one's own input anyway. */
    private function conflictDialog(?int $node = null, string $returnTo = ''): string
    {
        $key  = isset($_GET[self::CONFLICT]) ? sanitize_key(wp_unslash((string) $_GET[self::CONFLICT])) : '';
        $node ??= isset($_GET['taxmod_node']) ? absint($_GET['taxmod_node']) : 0;

        if ($key === '' || $node === 0 || get_transient(self::CONFLICT . '_' . get_current_user_id() . '_' . $key) === false) {
            return '';
        }

        $formular = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="id" value="' . esc_attr((string) $node) . '">'
            . '<input type="hidden" name="' . esc_attr(self::CONFLICT) . '" value="' . esc_attr($key) . '">'
            . ($returnTo === '' ? '' : '<input type="hidden" name="' . esc_attr(self::RETURN_TO) . '" value="' . esc_attr($returnTo) . '">')
            . wp_nonce_field(self::ACTION . '_' . $node, '_taxmod_nonce', true, false)
            . ListPage::button(__('Save my input anyway', 'taxmod'), '', false, 'do', 'save_record_anyway') // G28: a decision in the conflict dialog, always pressable, not a form's save
            . '</form>';

        return ConflictDialog::markup(
            __('Saved by somebody else', 'taxmod'),
            __('This record was changed by somebody else after you opened it. Nothing of yours was written. The page now shows the current state; your input is kept for an hour.', 'taxmod'),
            $formular,
            __('Show the current state', 'taxmod')
        );
    }

    /** The refusal of the last act on a module's page (D-1909, Earth r84): the module draws no notice of its own. */
    private function refusalOnModulePage(): string
    {
        if (! isset($_GET['taxmod_message'])) {
            return '';
        }

        $message = sanitize_text_field(wp_unslash($_GET['taxmod_message']));

        return $message === '' || $message === 'ok' ? '' : '<div class="taxmod-toast taxmod-toast-bad" role="alert">' . esc_html($message) . '</div>';
    }

    private function notice(): string
    {
        if (! isset($_GET['taxmod_message'])) {
            return '';
        }

        $message = sanitize_text_field(wp_unslash($_GET['taxmod_message']));
        $ok      = $message === 'ok';

        return '<div class="taxmod-toast' . ($ok ? ' taxmod-toast-ok' : ' taxmod-toast-bad') . '" role="status">'
            . esc_html($ok ? __('Done.', 'taxmod') : $message)
            . $this->complaintList()
            . '</div>'
            . $this->conflictDialog();
    }

    /**
     * Keeps the complaints of an act for the next page, each with its address and its words — one hour, for this person only.
     *
     * @param list<\Taxmod\Core\Addon\Complaint> $complaints
     */
    private function keptComplaints(array $complaints): string
    {
        $key = strtolower(wp_generate_password(12, false));

        set_transient(self::COMPLAINTS . '_' . get_current_user_id() . '_' . $key, array_map(
            fn (\Taxmod\Core\Addon\Complaint $c): array => ['address' => $c->address?->token() ?? '', 'text' => $this->complaintText($c)],
            $complaints
        ), HOUR_IN_SECONDS);

        return $key;
    }

    /** The kept complaints, once: one line each, carrying its address so it can stand at its field (plan step 6). */
    private function complaintList(): string
    {
        $key = isset($_GET[self::COMPLAINTS]) ? sanitize_key(wp_unslash((string) $_GET[self::COMPLAINTS])) : '';

        if ($key === '') {
            return '';
        }

        $name  = self::COMPLAINTS . '_' . get_current_user_id() . '_' . $key;
        $liste = get_transient($name);
        delete_transient($name);

        if (! is_array($liste) || $liste === []) {
            return '';
        }

        $html = '';

        foreach ($liste as $eine) {
            $html .= '<li data-taxmod-address="' . esc_attr((string) ($eine['address'] ?? '')) . '">' . esc_html((string) ($eine['text'] ?? '')) . '</li>';
        }

        return '<ul class="taxmod-complaints">' . $html . '</ul>';
    }

    /**
     * Das Auge an der Feldzeile: am Besitzer die Spalte der Kante, sonst das Verstecken an diesem Knoten
     * ([D-1144](../../../docs/NewConcept/90-decision-log.md)).
     */
    private function toggledFieldHide(int $nodeId, int $relationId): Relation|bool
    {
        foreach ($this->editor->fieldsOf($nodeId) as $zeile) {
            if ($zeile->id !== $relationId) {
                continue;
            }

            if ($zeile->fromNodeId === $nodeId) {
                return $this->editor->hideField($nodeId, $relationId);
            }

            return $this->data->hideFieldAt($nodeId, $relationId, ! $zeile->hide);
        }

        return $this->editor->hideField($nodeId, $relationId);
    }

    /**
     * Eine Feldzeile um einen Schritt verschieben — die eigene beim Besitzer über `sort_order`
     * ([D-435](../../../docs/NewConcept/90-decision-log.md)), jede andere als Anordnung an diesem Knoten
     * ([D-698](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Sobald an diesem Knoten eine Anordnung gilt — eigene oder geerbte —, geht auch die eigene Zeile
     * über sie: zwei Ordnungen nebeneinander, und die Knöpfe sagten einmal dies und einmal das.*
     */
    private function movedFieldRow(int $nodeId, int $relationId, int $direction): void
    {
        $zeilen  = $this->editor->fieldsOf($nodeId);
        $ordnung = $this->editor->fieldOrder();
        $felder  = $ordnung === null ? $zeilen : $ordnung->fieldRowsOf($zeilen);
        $zeile   = null;
        $nachbar = null;

        foreach ($felder as $stelle => $eine) {
            if ($eine->id === $relationId) {
                $zeile   = $eine;
                $nachbar = $felder[$stelle + ($direction < 0 ? -1 : 1)] ?? null;
            }
        }

        // ⚠️ *Eine Einstellungskante der Wurzel, oder zwei eigene Zeilen nebeneinander, ohne dass hier
        // eine Anordnung gilt: das ist der Fall von D-435, und er bleibt bei `sort_order`.*
        $beimBesitzer = $zeile === null
            || $zeile->isSetting()
            || ($zeile->fromNodeId === $nodeId && $nachbar !== null && $nachbar->fromNodeId === $nodeId
                && ($ordnung === null || ! $ordnung->isArrangedAt($nodeId, $felder)));

        if ($beimBesitzer) {
            $this->editor->moveField($nodeId, $relationId, $direction);

            return;
        }

        $this->data->moveFieldAt($nodeId, $zeilen, $relationId, $direction);
    }
}
