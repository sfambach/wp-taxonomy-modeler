<?php declare(strict_types=1);

namespace Taxmod\WordPress;

use Taxmod\Core\Model\CatalogueRole;

use Taxmod\Core\Model\IdentitySpace;
use Taxmod\Core\Exception\ConcurrentChange;
use Taxmod\Core\Model\RecordStamp;
use Taxmod\Core\Model\Branch;
use Taxmod\Core\Model\Label;
use Taxmod\Core\Model\Multiplicity;
use Taxmod\Core\Model\Node;
use Taxmod\Core\Model\NodeClass\Contracts;
use Taxmod\Core\Model\RecordInTree;
use Taxmod\Core\Model\RecordType;
use Taxmod\Core\Model\RelationKind;
use Taxmod\Core\Model\SeededRole;
use Taxmod\Core\Model\SimpleType;
use Taxmod\Core\Service\BlockUsage;
use Taxmod\Core\Service\ModelEditor;
use Taxmod\Core\Service\RecordQuery;
use Taxmod\Core\Service\SimilarFields;
use Taxmod\Core\Service\SimilarRecords;
use Taxmod\Core\Service\Tree;
use Taxmod\Core\Repository\Changelog;
use Taxmod\WordPress\Admin\NodesScreen;
use Taxmod\WordPress\Admin\SettingsScreen;
use Taxmod\WordPress\Persistence\WpdbLabelRepository;
use Taxmod\WordPress\Persistence\LatestNightlyCopy;
use Taxmod\WordPress\Persistence\Query;
use Taxmod\WordPress\Persistence\Schema;
use Taxmod\WordPress\Persistence\SeededFrameworkNodes;
use Taxmod\WordPress\Persistence\Transaction;
use Taxmod\WordPress\Persistence\WpdbRecordRepository;

/**
 * Das Modell über die WordPress-Abilities lesen und ändern — damit es online gepflegt werden kann, auch von einem KI-Werkzeug ([D-911](../../docs/NewConcept/90-decision-log.md)).
 *
 * ```mermaid
 * flowchart LR
 *   C["Aufruf (MCP / REST)"] --> P["Fähigkeit + Stand prüfen"]
 *   P --> R["read-tree · read-node"]
 *   P --> A["apply: Liste von Änderungen"]
 *   A --> T["eine Transaktion, ein Akt im Änderungsbuch"]
 *   T --> W["dieselben Wege wie die Maske"]
 * ```
 *
 * ⚠️ **Kein zweiter Schreibweg.** *Jede Änderung geht durch {@see ModelEditor} oder die Maske selbst
 * ({@see NodesScreen::createChild()}, {@see NodesScreen::writeRecord()}) — Typen, Wandler, Prüfer, Vorbelegung und
 * Zusammenfassung gelten hier genau wie dort.*
 *
 * ⚠️ **Alles oder nichts.** *Eine Liste ist eine Handlung: eine Änderungsnummer, eine Transaktion. Scheitert ein Schritt,
 * wird zurückgerollt und der Schritt genannt.*
 *
 * @see docs/NewConcept/90-decision-log.md
 */
final class ModelAbilities
{
    public const CATEGORY = 'taxmod';

    /** So viele Ebenen liefert `read-tree` höchstens — mehr wäre eine Antwort, die niemand liest. */
    private const MAX_TREE_DEPTH = 12;

    /**
     * What each op of `apply` takes and refuses — read on demand through `taxmod/help`, so the schema every session loads stays short (D-1210).
     *
     * ⚠️ *Plain English for the caller, not user-visible text: the texts are read by a model, not shown on a screen.*
     */
    private const OP_HELP = [
        'create_node' => '{name, parent, class?}',
        'rename_node' => '{node, name}',
        'set_class' => '{node, class} — switches the node to another class, as the page does; refused unless the parent allows it and it allows every child; settings the new class does not declare fall (D-733)',
        'trash_node' => '{node}',
        'trash_unused_constant' => '{node} — a value of a choice list into the trash, one act; refused if it has children, is a field target, is a framework node, or any record or setting still chooses it (then merge_constant) (D-1474)',
        'move_node' => '{node, parent} — hangs the node and its subtree under another parent; inherited fields it loses there that hold values in its branch become its own fields with those values, empty ones stay behind (D-155)',
        'add_field' => '{node, target, name?, kind?, multiplicity?}',
        'rename_field' => '{node, field, name}',
        'remove_field' => '{node, field} — parks a field the node owns, with its values',
        'move_field' => '{node, field, to} — declares the field at another node, values stay; refused if a record with values would end up outside it',
        'retarget_field' => '{node, field, target, drop_values?} — points the field at another node and keeps its kind; refused while stored values would not fit the new target (a plain value on a part field or the reverse), unless drop_values: true removes them (D-1371); what is set at the field (calculation steps, units, renderer) goes with it to the new target, and a retarget to the same target carries what an earlier one left behind (D-1647)',
        'convert_to_unit_value' => '{node, field, target, unit, units?, prefixes?} — points a field of plain numbers at a unit-value element and turns each stored number into a part with the same number and a unit: units {record: unit node id} per record, unit for the rest, prefixes {record: prefix node id} where the number counts milli-, kilo- … of it; one act, undo_act brings back the numbers (D-1656)',
        'drop_unfit_values' => '{node, field} — removes the stored values of the field that do not fit its target, e.g. numbers left on a field that now holds unit-value parts (D-1371)',
        'make_variants' => '{records} — records of one node become the variants of a new parent: the parent takes the values they share, each keeps its «Je Variante» values, id, stock and labels; refused naming field and records where they differ elsewhere, or where one already is or has a variant; the node needs a field with «Variante von»; one change number (D-1482)',
        'add_variant' => '{record, values?} — a new variant beside record (of its parent, of itself when it has variants, else record first becomes the only variant of a new parent); values only on «Je Variante» fields (D-1482)',
        'join_variants' => '{into, records} — free records of into\'s node join the variant group of into (its parent, or the parent of the variant named); same rule as make_variants: every field outside «Je Variante» equal to the parent\'s, else refused naming field and records; the values are cleared at the joining records; a free into makes a new group of all; one change number (D-1765)',
        'make_group' => '{parent, name, ref?, presets?: {relation_id: text or list}} — D-1794: a variant group, a new node below parent with «Vorbelegung lebend» on and these presets in its default record; the records follow with move_record (and set_values clearing what the group now presets) in the same act; allowed through write-data',
        'dissolve_group' => '{node} — D-1794: the way back, the emptied variant group goes to the trash (restorable); refused while it holds records or nodes, or is no variant group (its own «Vorbelegung lebend» off); move its records out first (move_record, set_values writing the presets back) in the same act',
        'release_variants' => '{records} — the way back: each variant takes its parent\'s shared values as its own again and stands free (id, stock, labels stay); the parent stays, also without variants (never delete); one change number, undo_act takes it back (D-1765)',
        'merge_record' => '{from, into} — a doubled record: every reference to from points at into, a reference that would then stand twice falls, from and the modules\' own records of it (Lager-Stammsatz) go to the trash; one change number. Refused unless both stand in the same node, where from holds a value into lacks or holds differently (fields named), where a module vetoes, or where a taxmod/record block in a post names from (post ids named). The answer names moved per field, dropped, trashed (D-1480)',
        'merge_constant' => '{from, into} — a doubled constant: every value (records and settings) that chose from chooses into, a value that would then stand twice in the same field falls, from goes to the trash; one change number, so undo_act takes it back. Refused if from has children, is a field target, or a field holding it cannot choose into (retarget_field first) (D-1458)',
        'merge_field' => '{node, field, into, under?, first?} — moves the values of the field onto another field with the same target and parks it; refused if a record would end up outside «into» or already holds values there; with under only records below that node, and the field stays; with first the values go to the front of the other field\'s list, its own values move back and a value already there stands only once (D-1205)',
        'create_record' => '{node, record_type?, values?, locale?} — values as for set_values, written in the same act',
        'set_values' => '{record, values: {relation_id or @ref: text or @ref, or {values: [text, ...]} or a plain list for a field taking several (a list of exactly one for a field taking one; any other list is refused), or {part key: {inner relation_id: text}} for parts — key \"0\" fills the part the record already holds there, any other non-numeric key adds a new part; a list of record ids is refused there, an existing part joins with move_part}, own_value?, record_type?, locale?}',
        'undo_act' => '{act} — takes back change number act (the "act" of an earlier answer) as a new change: what it created is removed, what it changed or deleted gets its state from before, labels their text. Refused, naming the change, if another change wrote the same data since — take that back first; nothing is undone in part. Through write-data only a change that wrote records alone (D-1410)',
        'remove_record' => '{record} — removes the record with its own parts, nested ones included; refused while a record outside it references one of its parts, naming who',
        'reorder_fields' => '{node, members: [field ids]} — the order of the node\'s fields in its forms, the named first as listed, every other after them as it stands (as the up/down arrows of the node would write it); the owner\'s order stays',
        'reorder_nodes'  => '{node, members: [child node ids]} — stores the order of a node\'s children as listed (as the up/down arrows would, e.g. «DIP-6 … DIP-48» in a list of package forms); members must name exactly the node\'s children, each once',
        'reorder_values' => '{record, field, order: [record or node ids]} — stores the references the field holds in this order (e.g. pin rows by pin number); order must name exactly what the field holds, each once (D-1404)',
        'move_part' => '{part, to, field} — hangs a part held through field onto another record\'s list of the same field, keeping its id',
        'set_kind' => '{node, field, kind} — switches a field the node owns between aggregation and composition, the values stay',
        'set_multiplicity' => '{node, field, multiplicity} — sets how often a field the node owns may hold a value (1..1 makes it mandatory), the values stay',
        'move_record' => '{record, node, anywhere?, drop?} — moves a record to the parent or a child of its node (with anywhere: to any node of its branch) and rewrites its path, calculated and summary fields; refused if a value would be dropped, unless drop is true, and always if a field of another record that chooses it could not choose it at the new node',
        'set_list' => '{node, attribute, members: [relation or node ids]} — sets a list setting of the node itself (e.g. summary_fields) to exactly these members; with field {set_list, node: target of the field, field, attribute, members} only at that use site (e.g. erlaubte_einheiten of a unit-value field)',
        'set_label' => '{node, field?, role, text, locale?} — sets one label of the node (role help, select, form …) as the labels box would; with field the label belongs to that field of the node, e.g. its own help before the help of its target (D-1524); empty text removes it',
        'set_addons' => '{node, field?, addons: [{name, fields: {attribute: text or @ref}}]} — replaces the add-on functions of the node or, with field, of that use site (node then being the target of the field), in this order; name calculate with fields operation (plus, minus, times, divided_by, times_two_to_the = × 2^field, the field a whole number 0–62) and field (a field of the record) makes the field a calculated one: read-only, every record recalculated (also when the steps are unchanged — sending them again recalculates); name metric on a node with fields title, measure (count, sum), value_field, date_field, filter_field (fields of the node), filter_value and months makes a key figure shown as a tile per month',
        'hide_field'  => '{node, field, hidden} — the eye at a field row: at the field\'s owner it hides the field everywhere, at any other node only there and below (D-1144); hidden true or false.',
        'set_confidential' => '{node, field, confidential} — «Vertraulich» for this node and below on one field (D-1578): true seals its values there, false keeps them readable; the nearer node wins, the edge\'s «Vertraulich» add-on holds where no node says anything. Needs the «confidential» setting at the root. Existing values follow with taxmod/field-seal (unseal true opens what no longer needs sealing).',
        'set_setting' => '{node, attribute, value, field?} — sets one plain setting (e.g. with_label, name_as_link_text) as the screen would; with field only at that use site, node then being the target of the field; an empty value removes it; for an object setting such as renderer the value «settings_object_id:N» (as taxmod/fields shows it) copies that stored object, its class and the settings inside it, to here.',
        'duplicate_record' => '{record} — copies a record with its values and own parts next to itself.',
    ];

    /** So viele Sätze liefert eine Seite von `read-node` höchstens. */
    private const MAX_RECORDS_PAGE = 1000;

    /** `taxmod/record-profile`: records asked per call, and records profiled in all with their parts and referrers. */
    private const MAX_PROFILES = 20;

    private const MAX_PROFILED = 200;

    /** `taxmod/resolve-names`: beyond this many records to choose from, a search is the way. */
    private const MAX_NAME_CANDIDATES = 3000;

    /** So viele Felder liefert eine Seite von `fields` höchstens. */
    private const MAX_FIELDS_PAGE = 1000;

    /** Die Spalten einer kompakten Feldzeile — einmal genannt statt in jeder Zeile (D-1210). */
    private const FIELD_COLUMNS = ['id', 'name', 'node', 'node_name', 'target', 'target_name', 'type', 'kind', 'multiplicity', 'chooses_records', 'values', 'records', 'uses', 'settings', 'target_role'];

    /** So viele Änderungen nimmt ein Aufruf — darüber teilt der Aufrufer. */
    private const MAX_CHANGES = 500;

    /** Wer nur Sätze schreiben darf, das Modell aber nicht ändern (D-936) — ein Importer. */
    public const DATA_CAPABILITY = Rights::WRITE_DATA;

    /** Die Rolle, die nur diese Fähigkeit trägt — zusätzlich zur Rolle des Benutzers vergeben. */
    public const DATA_ROLE = Rights::DATA_WRITER_ROLE;

    /** Was `write-data` annimmt: Sätze und Werte, kein Knoten, kein Feld, keine Einstellung. */
    // D-1073: moving a record is data too — the stock's material page moves a material to another group.
    // D-1098: a part changing its head is data too — the stock moves a purchase between a requirement and a supplier draft.
    // D-1135: copying a record is data too — the stock copies a material and a storage place.
    // D-1482: making variants changes records only — the stock asks it of its own material list.
    /**
     * D-1884: the ops that remove or fold data. A change list holding one of them must say dry_run (true or false) — a forgotten
     * dry_run wrote a merge live on 29.12.2026 (88150 into 88212), because apply writes when the key is missing.
     */
    private const HARD_OPS = ['merge_record', 'remove_record', 'trash_node', 'remove_field', 'merge_field', 'merge_constant', 'dissolve_group', 'drop_unfit_values'];

    private const DATA_OPS = ['create_record', 'set_values', 'remove_record', 'make_variants', 'add_variant', 'join_variants', 'release_variants', 'make_group', 'dissolve_group', 'merge_record', 'move_record', 'move_part', 'reorder_values', 'duplicate_record', 'undo_act'];

    /** Whether the running change list came through `write-data` — an undo there may only take back record rows (D-1410). */
    private bool $onlyRecords = false;

    /** @var array{moved: array<int, int>, dropped: int, trashed: list<int>}|null what the last merge_record did, for its answer line (D-1480) */
    private ?array $merged = null;

    /** @var array{released: list<int>, parents: list<int>}|null what the last release_variants freed and removed (D-1765) */
    private ?array $released = null;

    /**
     * D-1736: text values the store kept other than they were sent (a filter took tags or line breaks), per call.
     *
     * @var list<array{record: int, field: int, sent: int, stored: int}>
     */
    private array $altered = [];

    /** @var list<array{record: int, field: int, part: int, reason: string}> 22.12.: what set_values left out, named in the answer */
    private array $unwritten = [];

    /**
     * @param \Closure(): NodesScreen $screen Erst beim Ausführen gebaut — das Registrieren läuft in jeder Anfrage.
     * @param \Closure(): ModelEditor $editor
     * @param \Closure(): Changelog   $changelog
     * @param \Closure(): SeededFrameworkNodes $framework
     */
    public function __construct(
        private readonly \Closure $screen,
        private readonly \Closure $editor,
        private readonly \Closure $changelog,
        private readonly \Closure $framework,
    ) {
    }

    public function registerCategory(): void
    {
        wp_register_ability_category(self::CATEGORY, [
            'label'       => __('Taxonomy Modeller', 'taxmod'),
            'description' => __('Read and change the model of the Taxonomy Modeller.', 'taxmod'),
        ]);
    }

    public function register(): void
    {
        $id = ['type' => 'integer', 'minimum' => 1];

        wp_register_ability('taxmod/read-tree', [
            'label'               => __('Read the model tree', 'taxmod'),
            'description'         => __('Lists the nodes under a node (default: the root) with id, name, parent, class and depth. The trash is left out. Saves tokens: name (part of the name, searches the whole depth unless depth is given), class, compact (columns once, rows as lists, without class and hidden).', 'taxmod'),
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'       => 'object',
                'properties' => [
                    'root'    => $id + ['description' => __('Start node id; empty means the root.', 'taxmod')],
                    'depth'   => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_TREE_DEPTH, 'default' => 3],
                    'name'    => ['type' => 'string', 'description' => __('Only nodes whose name contains this text, case ignored.', 'taxmod')],
                    'class'   => ['type' => 'string', 'description' => __('Only nodes of this class (short name as in the rows).', 'taxmod')],
                    'compact' => ['type' => 'boolean', 'default' => false],
                ],
                'additionalProperties' => false,
            ],
            'execute_callback'    => fn (mixed $input = null) => $this->guarded(fn (): array => $this->readTree(is_array($input) ? $input : [])),
            'permission_callback' => $this->allowedToRead(...),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);

        wp_register_ability('taxmod/read-node', [
            'label'               => __('Read a node', 'taxmod'),
            'description'         => __('One node with its children, its fields (relation id, name, target, kind, multiplicity, simple type), used_by (the fields that choose from this node: relation id, name, owning node; used_by false leaves it out) and its records with their values; total_records counts them all. Saves tokens: records false (structure only), limit and offset (a page of records), fields (only these relation ids), compact (values as {relation_id: value}, a list where a field holds several, "relation_id@locale" only off the neutral locale). A field computed at this node (e.g. Bezeichnung) names its parts in composed_of — its own id there stands for the node name; a value written to it is overwritten.', 'taxmod'),
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'       => 'object',
                'properties' => [
                    'node'    => $id,
                    'records' => ['type' => 'boolean', 'default' => true],
                    'limit'   => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_RECORDS_PAGE],
                    'offset'  => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
                    'fields'  => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1]],
                    'compact' => ['type' => 'boolean', 'default' => false],
                    'used_by' => ['type' => 'boolean', 'default' => true],
                ],
                'required'   => ['node'],
                'additionalProperties' => false,
            ],
            'execute_callback'    => fn (mixed $input = null) => $this->guarded(fn (): array => $this->readNode((int) (is_array($input) ? ($input['node'] ?? 0) : 0), is_array($input) ? $input : [])),
            'permission_callback' => $this->allowedToRead(...),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);

        // *D-1209: ask for the records that matter instead of reading a whole node — «is anything stored under Alex?» once meant 561 lots.*
        wp_register_ability('taxmod/query', [
            'label'               => __('Query records', 'taxmod'),
            'description'         => __('Records of a node (and its subtree unless subtree is false) that meet every condition, one page of them with the total. where: list of {field: relation id, op: eq | in | contains | empty | not_empty | within | fits, value or values}; eq and in compare the stored value (text, number, date YYYY-MM-DD, or the id a reference points at), contains a text ignoring case; within {field, value: record id, parent_field} matches a reference to that record or any record below it by its parent field (e.g. a storage place and its sub-places); fits {field, value: node id} on a field choosing a node matches that node, any node below it, and each ancestor of it up to the target of the field (e.g. «all computers» is found for XT). referenced / not_referenced {field} (no value) match the records that some record does / does not point at through that field of another node (e.g. records an article names). search: a word in any text value. fields: relation ids or names to answer with, as the words the screen shows; without fields each record comes with its own word only. A part (e.g. a position of a transaction) names its head as part_of. Without node the search covers everything under Model. limit 1–500 (default 50), offset. Each record comes with link, the page it opens on for the owner (the module that keeps it, else the modeller), unless links is false.', 'taxmod'),
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'       => 'object',
                'properties' => [
                    'node'    => $id,
                    'subtree' => ['type' => 'boolean', 'default' => true],
                    'where'   => ['type' => 'array', 'items' => ['type' => 'object']],
                    'search'  => ['type' => 'string'],
                    'fields'  => ['type' => 'array', 'items' => ['type' => ['integer', 'string']]],
                    'limit'   => ['type' => 'integer', 'minimum' => 1, 'maximum' => RecordQuery::MAX_LIMIT, 'default' => RecordQuery::DEFAULT_LIMIT],
                    'offset'  => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
                    'links'   => ['type' => 'boolean', 'default' => true, 'description' => __('Each record with the page it opens on (link); false leaves the links out.', 'taxmod')],
                    'empty_of' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1], 'maxItems' => 50, 'description' => __('Relation ids: each record names under empty which of these fields hold no value there.', 'taxmod')],
                    'compact' => ['type' => 'boolean', 'default' => false, 'description' => __('Records as bare ids, or as [id, empty] with empty_of; no words, links or values.', 'taxmod')],
                ],
                'additionalProperties' => false,
            ],
            'execute_callback'    => fn (mixed $input = null) => $this->guarded(fn (): array => $this->query(is_array($input) ? $input : [])),
            'permission_callback' => $this->allowedToRead(...),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);

        $ziel = ['type' => ['integer', 'string'], 'description' => __('A node id, or "@ref" of a node created earlier in this list.', 'taxmod')];

        wp_register_ability('taxmod/apply', [
            'label'               => __('Change the model', 'taxmod'),
            'description'         => __(
                'Applies a list of changes as one act (one change number, all or nothing). The answer names its change number as "act"; undo_act {act} takes a change back. Ops: create_node, rename_node, trash_node, trash_unused_constant, move_node, reorder_nodes, reorder_fields, add_field, rename_field, remove_field, move_field, retarget_field, convert_to_unit_value, merge_field, create_record, set_values, remove_record, make_variants, add_variant, join_variants, release_variants, merge_record, move_part, reorder_values, duplicate_record, set_kind, set_multiplicity, move_record, set_list, set_label, set_addons, set_setting, hide_field, set_confidential. Fields and rules of one op: taxmod/help {op}. Any op may carry "ref"; later ops use "@ref" in place of an id. Values are typed as on the admin screen. brief: true answers with the count and the refs only. dry_run: true writes nothing: a list of only merge_field answers what each would move (records, both, duplicates); any other list is run whole and rolled back, answering fits, not_asked (module vetoes are not asked), applied, refs, reported, altered (text values stored other than sent: record, field, sent and stored length), not_written (parts a set_values left out, e.g. a unit alone into an empty part: record, field, part, reason; also without dry_run) and the first refusal. A list holding merge_record, remove_record, trash_node, remove_field, merge_field, merge_constant, dissolve_group or drop_unfit_values must state dry_run (true or false), else it is refused and nothing is written (D-1884).',
                'taxmod'
            ),
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'       => 'object',
                'properties' => [
                    'changes' => [
                        'type'     => 'array',
                        'minItems' => 1,
                        'maxItems' => self::MAX_CHANGES,
                        'items'    => [
                            'type'       => 'object',
                            'properties' => [
                                'op'          => ['type' => 'string', 'enum' => ['create_node', 'rename_node', 'set_class', 'trash_node', 'trash_unused_constant', 'move_node', 'reorder_nodes', 'reorder_fields', 'add_field', 'rename_field', 'remove_field', 'move_field', 'merge_field', 'merge_constant', 'retarget_field', 'convert_to_unit_value', 'drop_unfit_values', 'create_record', 'set_values', 'remove_record', 'make_variants', 'add_variant', 'join_variants', 'release_variants', 'make_group', 'dissolve_group', 'merge_record', 'move_record', 'move_part', 'reorder_values', 'duplicate_record', 'set_kind', 'set_multiplicity', 'set_list', 'set_setting', 'hide_field', 'set_confidential', 'set_label', 'set_addons', 'undo_act']],
                                'act'         => ['type' => 'integer', 'minimum' => 1],
                                'ref'         => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]+$'],
                                'name'        => ['type' => 'string'],
                                'parent'      => $ziel,
                                'presets'     => ['type' => 'object'],
                                'node'        => $ziel,
                                'target'      => $ziel,
                                'record'      => $ziel,
                                'part'        => $ziel,
                                'anywhere'    => ['type' => 'boolean'],
                                'drop'        => ['type' => 'boolean'],
                                'field'       => $ziel,
                                'to'          => $ziel,
                                'from'        => $ziel,
                                'into'        => $ziel,
                                'records'     => ['type' => 'array', 'items' => $ziel],
                                'under'       => $ziel,
                                'first'       => ['type' => 'boolean'],
                                'class'       => ['type' => 'string'],
                                'kind'        => ['type' => 'string', 'enum' => array_map(static fn (RelationKind $k): string => $k->value, RelationKind::cases())],
                                'multiplicity' => ['type' => 'string', 'enum' => array_map(static fn (Multiplicity $m): string => $m->value, Multiplicity::cases())],
                                'record_type' => ['type' => 'string', 'enum' => array_map(static fn (RecordType $t): string => $t->value, RecordType::cases())],
                                'values'      => ['type' => 'object'],
                                'own_value'   => ['type' => 'string'],
                                'locale'      => ['type' => 'string'],
                                'attribute'   => ['type' => 'string', 'pattern' => '^[a-z_]+$'],
                                'members'     => ['type' => 'array', 'items' => $ziel],
                                // reorder_values {record, field, order} (D-1404): missing here, the schema refused the op it lists.
                                'order'       => ['type' => 'array', 'items' => $ziel],
                                'value'       => ['type' => 'string'],
                                'role'        => ['type' => 'string', 'enum' => array_map(static fn (SeededRole $r): string => $r->value, SeededRole::cases())],
                                'text'        => ['type' => 'string'],
                                'addons'      => ['type' => 'array', 'items' => ['type' => 'object']],
                            ],
                            'required'   => ['op'],
                        ],
                    ],
                    'backup'  => ['type' => 'boolean', 'default' => false, 'description' => __('No copy is made per change list; the answer names the nightly full copy (uploads/taxmod-backups, the newest seven kept) and when it was made.', 'taxmod')],
                    'brief'   => ['type' => 'boolean', 'default' => false],
                    // D-1884: no default — a client that fills defaults would send false for a forgotten dry_run.
                    'dry_run' => ['type' => 'boolean', 'description' => 'Required (true or false) when the list holds merge_record, remove_record, trash_node, remove_field, merge_field, merge_constant, dissolve_group or drop_unfit_values.'],
                ],
                'required'   => ['changes'],
                'additionalProperties' => false,
            ],
            'execute_callback'    => fn (mixed $input = null) => $this->guarded(fn (): array => $this->apply(self::statedDryRun(is_array($input) ? $input : []))),
            'permission_callback' => $this->allowed(...),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => false]],
        ]);

        // His word 2026-11-19: «dass du das mal mitloggst, vielleicht für jede Seite … dann musst du nicht messen».
        wp_register_ability('taxmod/page-times', [
            'label'               => __('Read the page times', 'taxmod'),
            'description'         => __('What the last Taxmod admin pages took: per page the calls, the middle and the longest time in ms and the middle count of database statements, slowest first; then the last calls themselves (limit, default 50, newest first) and the environment (PHP, OPcache as the newest page call had it and as this request has it, versions, what one empty database statement costs in microseconds). Per call also: ms until WordPress was loaded, until the page was drawn, and ms waiting for other servers. Then the pages whose median of the last seven days (ms without loading WordPress) breaks its target of D-1692: booking 500, list 1000, record page 1500 ms. Last, the heavy calls (from 1 s or 200 statements): their streamed reads by node and caller (reads, rows, ms, KB held) and their most frequent statement shapes. Measurements only, no values.', 'taxmod'),
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'       => 'object',
                'properties' => [
                    'limit' => ['type' => 'integer', 'minimum' => 0, 'maximum' => \Taxmod\Core\Service\PageTimes::KEEP, 'default' => 50],
                    'page'  => ['type' => 'string', 'description' => __('Only calls of this page, as the summary names it.', 'taxmod')],
                ],
                'additionalProperties' => false,
            ],
            'execute_callback'    => fn (mixed $input = null) => $this->guarded(fn (): array => $this->pageTimes(is_array($input) ? $input : [])),
            'permission_callback' => $this->allowedToRead(...),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);

        // His line 2026-11-21: «Detail: Vorschau 15825 ms / 661 Abfragen» — which field it is, measured where his data is (D-1482, Nachtrag 2).
        wp_register_ability('taxmod/preview-times', [
            'label'               => __('Measure the preview of a record', 'taxmod'),
            'description'         => __('What the editable preview of one record takes on the model page: the steps before the fields, then each field drawn alone, then both sides whole — ms, database statements and KB of markup each. Field names and numbers only, no values. Reads only.', 'taxmod'),
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'       => 'object',
                'properties' => [
                    'node'   => ['type' => 'integer', 'minimum' => 1],
                    'record' => ['type' => 'integer', 'minimum' => 1],
                ],
                'required'   => ['node', 'record'],
                'additionalProperties' => false,
            ],
            'execute_callback'    => fn (mixed $input = null) => $this->guarded(fn (): array => $this->previewTimes(is_array($input) ? $input : [])),
            'permission_callback' => $this->allowedToRead(...),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);

        wp_register_ability('taxmod/help', [
            'label'               => __('Explain an op of apply', 'taxmod'),
            'description'         => __('What one op of taxmod/apply takes and refuses; without op, all of them.', 'taxmod'),
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'       => 'object',
                'properties' => ['op' => ['type' => 'string', 'enum' => array_keys(self::OP_HELP)]],
                'additionalProperties' => false,
            ],
            'execute_callback'    => fn (mixed $input = null) => $this->guarded(fn (): array => $this->help(is_array($input) ? (string) ($input['op'] ?? '') : '')),
            'permission_callback' => $this->allowedToRead(...),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);

        // ⚠️ **Daten schreiben, ohne das Modell ändern zu dürfen** ([D-936](../../docs/NewConcept/90-decision-log.md)) — *für den
        // Importer der Bestellmails. Derselbe Weg wie `apply`, nur mit drei Ops und nur an Benutzersätzen.*
        wp_register_ability('taxmod/write-data', [
            'label'               => __('Write records', 'taxmod'),
            'description'         => __(
                'Like taxmod/apply, but only for data: create_record, set_values, remove_record, make_variants, add_variant, join_variants, release_variants, merge_record, move_record, move_part, reorder_values, duplicate_record on user records, and undo_act {act} for a change that wrote records only. Nodes, fields and settings cannot be changed here. One change number, all or nothing; "ref" and "@ref" work as in apply. A value a form validator (shape, syntax) refuses — also a row of a field taking several or a field of a part — refuses the whole list with error taxmod_invalid, its data listing every complaint (validator, key, values, node, field, record). A value outside its range is saved and listed under reported, with the same places (D-1554). dry_run: true runs the list whole and rolls it back, as in apply; a list holding merge_record, remove_record or dissolve_group must state dry_run (true or false), else it is refused and nothing is written (D-1884).',
                'taxmod'
            ),
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'       => 'object',
                'properties' => [
                    'changes' => [
                        'type'     => 'array',
                        'minItems' => 1,
                        'maxItems' => self::MAX_CHANGES,
                        'items'    => [
                            'type'       => 'object',
                            'properties' => [
                                'op'        => ['type' => 'string', 'enum' => self::DATA_OPS],
                                'act'       => ['type' => 'integer', 'minimum' => 1],
                                'ref'       => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]+$'],
                                'node'      => $ziel,
                                'record'    => $ziel,
                                'part'      => $ziel,
                                'to'        => $ziel,
                                'field'     => $ziel,
                                'anywhere'  => ['type' => 'boolean'],
                                'drop'      => ['type' => 'boolean'],
                                'values'    => ['type' => 'object'],
                                'own_value' => ['type' => 'string'],
                                'locale'    => ['type' => 'string'],
                                // D-1482 make_variants, D-1480 merge_record.
                                'records'   => ['type' => 'array', 'items' => $ziel],
                                'from'      => $ziel,
                                'into'      => $ziel,
                                // D-1794 make_group.
                                'parent'    => $ziel,
                                'name'      => ['type' => 'string'],
                                'presets'   => ['type' => 'object'],
                                // D-1404 reorder_values — Fertigung › Bestückfolge saves through here (Stefan 01.01.2027: «order ist keine gültige Eigenschaft»).
                                'order'     => ['type' => 'array', 'items' => $ziel],
                            ],
                            'required'   => ['op'],
                            'additionalProperties' => false,
                        ],
                    ],
                    // ⚠️ *D-1148: the versions the caller read — a record that moved on since refuses the whole list (`taxmod_conflict`).*
                    'expect'  => [
                        'type'  => 'array',
                        'items' => [
                            'type'       => 'object',
                            'properties' => ['record' => ['type' => 'integer', 'minimum' => 1], 'version' => ['type' => 'integer', 'minimum' => 1]],
                            'required'   => ['record', 'version'],
                            'additionalProperties' => false,
                        ],
                    ],
                    // D-1884: the same dry run as apply — run whole, rolled back, nothing written.
                    'dry_run' => ['type' => 'boolean', 'description' => 'true writes nothing: the list is run whole and rolled back, answering fits, applied, refs and the first refusal. Required (true or false) when the list holds merge_record, remove_record or dissolve_group.'],
                ],
                'required'   => ['changes'],
                'additionalProperties' => false,
            ],
            // D-1884: write-data has its own dry run now; a dry_run sent here was dropped before and the list was written.
            'execute_callback'    => fn (mixed $input = null) => $this->guarded(fn (): array => $this->apply(self::statedDryRun(is_array($input) ? ['changes' => $input['changes'] ?? null, 'expect' => $input['expect'] ?? null] + (array_key_exists('dry_run', $input) ? ['dry_run' => $input['dry_run']] : []) : []), true)),
            'permission_callback' => $this->allowedToWriteData(...),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => false]],
        ]);

        // *D-1288: before a record is removed, who points at it — a pointer to the record itself survives the removal (D-1270).*
        wp_register_ability('taxmod/referrers', [
            'label'               => __('List referrers', 'taxmod'),
            'description'         => __('For each given record id, every record that points at it: the pointing record, its node, the field (relation id) and link, the page the pointing record opens on. Read this before remove_record: a pointer to the record itself is not cleared by the removal.', 'taxmod'),
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'       => 'object',
                'properties' => ['records' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1], 'minItems' => 1, 'maxItems' => 500]],
                'required'   => ['records'],
                'additionalProperties' => false,
            ],
            'execute_callback'    => fn (mixed $input = null) => $this->guarded(fn (): array => $this->referrers(array_values(array_unique(array_map('intval', is_array($input['records'] ?? null) ? $input['records'] : []))))),
            'permission_callback' => $this->allowedToRead(...),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);

        // D-1547, Stefan 2026-11-21: «lass uns das ruhig mal einbauen, sodass wir da Gewissheit haben» — where settings stand before
        // deciding that they stand only at the data element (taxmod-felder/konzept.md §6). Reads, never writes.
        wp_register_ability('taxmod/settings-usage', [
            'label'               => __('Count settings by carrier', 'taxmod'),
            'description'         => __('How many setting rows each attribute (renderer, dialog, max …) has at a node, at a field (one use site) and inside a settings object, plus inactive rows; most field rows first. With attribute: also the rows of that attribute at fields — field (relation id), node, value — a page of them (limit, offset).', 'taxmod'),
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'       => 'object',
                'properties' => [
                    'attribute' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]*$'],
                    'limit'     => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'default' => 100],
                    'offset'    => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
                ],
                'additionalProperties' => false,
            ],
            'execute_callback'    => fn (mixed $input = null) => $this->guarded(fn (): array => $this->settingsUsage(is_array($input) ? $input : [])),
            'permission_callback' => $this->allowedToRead(...),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);

        // konzept.md §8 M-b (Stefan 2026-11-21: «möglichst fehlerfrei und schnell und mit wenig Token»): every field in one call
        // instead of read-node per node, which costs hundreds of calls against the host's rate limit. Reads, never writes.
        wp_register_ability('taxmod/fields', [
            'label'               => __('List fields', 'taxmod'),
            'description'         => __('Every field of every live node in one call, a page of them: relation id, name, owning node, target, simple type, kind, multiplicity, chooses_records, the settings stored at the field itself, how many values and records it holds, and uses (fields with the same target). Filters: name (part, case and umlauts folded), node (owner), under (owners in that subtree), target, type, kind (setting edges only with kind setting), with_values, target_role (base_type, data_element, composite, outside: what the target is to the Feldkatalog, D-1553). Compact rows with columns unless compact is false.', 'taxmod'),
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'       => 'object',
                'properties' => [
                    'name'        => ['type' => 'string'],
                    'node'        => ['type' => 'integer', 'minimum' => 1],
                    'under'       => ['type' => 'integer', 'minimum' => 1],
                    'target'      => ['type' => 'integer', 'minimum' => 1],
                    'type'        => ['type' => 'string'],
                    'kind'        => ['type' => 'string', 'enum' => array_map(static fn (RelationKind $k): string => $k->value, RelationKind::cases())],
                    'with_values' => ['type' => 'boolean'],
                    'target_role' => ['type' => 'string', 'enum' => array_map(static fn (CatalogueRole $r): string => $r->value, CatalogueRole::cases())],
                    'compact'     => ['type' => 'boolean', 'default' => true],
                    'limit'       => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_FIELDS_PAGE, 'default' => 200],
                    'offset'      => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
                ],
                'additionalProperties' => false,
            ],
            'execute_callback'    => fn (mixed $input = null) => $this->guarded(fn (): array => $this->fields(is_array($input) ? $input : [])),
            'permission_callback' => $this->allowedToRead(...),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);

        // konzept.md §8 M-c, U3: the same likeness the «create field» dialog is to ask — one logic for a person and for the MCP,
        // in the core ({@see SimilarFields}). Reads, never writes.
        wp_register_ability('taxmod/similar-fields', [
            'label'               => __('Find similar fields', 'taxmod'),
            'description'         => __('Fields that look like the one described: same simple type (if given), the given settings (attribute: value, compared with the settings at the field over those of its target node) and a similar name (case, umlauts and signs folded). Best first, each with score, name_similarity, matching_settings, differing_settings and its field row (as taxmod/fields, uses = fields with the same target). Setting edges are not searched.', 'taxmod'),
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'       => 'object',
                'properties' => [
                    'name'     => ['type' => 'string'],
                    'type'     => ['type' => 'string'],
                    'settings' => ['type' => 'object', 'additionalProperties' => ['type' => ['string', 'integer', 'number']]],
                    'exclude'  => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1], 'maxItems' => 500],
                    'limit'    => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 20],
                ],
                'additionalProperties' => false,
            ],
            'execute_callback'    => fn (mixed $input = null) => $this->guarded(fn (): array => $this->similarFields(is_array($input) ? $input : [])),
            'permission_callback' => $this->allowedToRead(...),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);

        // Idealbild W1-06 item 4: the likeness a module's «create» dialog asks before a record is made — one rule for a person and for
        // the MCP, in the core ({@see \Taxmod\Core\Service\SimilarRecords}), as similar-fields is for fields. Reads, never writes.
        wp_register_ability('taxmod/similar-records', [
            'label'               => __('Find similar records', 'taxmod'),
            'description'         => __('Records under root (its subtree, without the trash) that look like the one about to be made: the same value in one of identifier_fields (case, spaces, dashes, dots, slashes and signs at either end ignored; the identifier fields are one pool; at least 3 characters), or a similar name made of the first values of name_fields (case, umlauts, accents and signs folded, words sorted; score from threshold, default 0.85). values: {field id: text or [texts]} of the new record. The caller names the fields; the rule knows none by meaning. Identifier matches first, then names best first, each with record, node, title, reason (identifier or name), score, field and the stored value that matched. exclude leaves records out, e.g. the one being edited.', 'taxmod'),
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'       => 'object',
                'properties' => [
                    'root'              => $id,
                    'values'            => ['type' => 'object', 'additionalProperties' => ['type' => ['string', 'integer', 'number', 'array'], 'items' => ['type' => ['string', 'integer', 'number']]]],
                    'identifier_fields' => ['type' => 'array', 'items' => $id, 'maxItems' => 50],
                    'name_fields'       => ['type' => 'array', 'items' => $id, 'maxItems' => 50],
                    'exclude'           => ['type' => 'array', 'items' => $id, 'maxItems' => 500],
                    'threshold'         => ['type' => 'number', 'minimum' => 0.5, 'maximum' => 1, 'default' => SimilarRecords::NAME_THRESHOLD],
                    'limit'             => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 20],
                ],
                'required'             => ['root', 'values'],
                'additionalProperties' => false,
            ],
            'execute_callback'    => fn (mixed $input = null) => $this->guarded(fn (): array => $this->similarRecords(is_array($input) ? $input : [])),
            'permission_callback' => $this->allowedToRead(...),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);

        // D-1514 point 8: what a field held before it became confidential — counted first, sealed only when asked.
        wp_register_ability('taxmod/field-seal', [
            'label'               => __('Seal old values of confidential fields', 'taxmod'),
            'description'         => __('How many values on fields marked «Confidential» are still plain (plain) and how many are still sealed with a former key after a change of key (resealing_left; per former key: sealed_with_old_keys), each as live rows, history rows and chronicle entries; and how many are sealed although they are no longer confidential for the node of their record (unseal_left, e.g. the name of an organisation once «Confidential» stands only at Person, D-1578). dry_run (default true) only counts. dry_run false seals and reseals one batch (limit, default 500, at most 5000), with unseal true also opens what is no longer confidential, and answers how many rows it changed (sealed) and what is left; call again until nothing is left. This changes the stored form, not the value: it is no act and has no undo, because an undo would bring plain text back (D-1514, D-1562). Needs the data key.', 'taxmod'),
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'       => 'object',
                'properties' => [
                    'dry_run' => ['type' => 'boolean', 'default' => true],
                    'limit'   => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5000, 'default' => 500],
                    'unseal'  => ['type' => 'boolean', 'default' => false],
                ],
                'additionalProperties' => false,
            ],
            'execute_callback'    => fn (mixed $input = null) => $this->guarded(fn (): array => $this->fieldSeal(is_array($input) ? $input : [])),
            'permission_callback' => $this->allowed(...),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => true]],
        ]);

        // D-1657: the test system fetches the night's copy before each data package instead of an SQL export.
        wp_register_ability('taxmod/backup-latest', [
            'label'               => __('Describe the newest nightly backup', 'taxmod'),
            'description'         => __('The newest nightly full copy of the model (uploads/taxmod-backups, without media, D-1407): file name, time (at), size in bytes, sha256, stale (older than 36 hours) with a warning, and the download address. Makes no copy and reads no table. The file itself comes from that address with GET and an application password of an administrator, streamed as ZIP; strict true answers 409 instead when the copy is older than 36 hours. last_pickup names when a copy last left the server (time, file, whether its sha256 matched, copies), as the backup pull at home reports it through POST …/backup-latest/received; null when none did. Administrators only.', 'taxmod'),
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => ['strict' => ['type' => 'boolean', 'default' => false]],
                'additionalProperties' => false,
                'default'              => [],
            ],
            'execute_callback'    => static fn (mixed $input = null) => LatestNightlyCopy::describe(! empty(is_array($input) ? ($input['strict'] ?? false) : false)),
            'permission_callback' => LatestNightlyCopy::allowed(...),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);

        // *Vor und nach jedem Umbau an einem Renderer: welche Beiträge zeigen welchen Satz ([D-1052](../../docs/NewConcept/90-decision-log.md)).*
        // Night run 02.01.2027 (4 of 324 materials, the host refusing after a few calls): everything a record holds and lacks in one call.
        wp_register_ability('taxmod/record-profile', [
            'label'               => __('Profile of records', 'taxmod'),
            'description'         => __('Up to 20 records in one call, each with what it holds and what it lacks. shapes: per node once its fields (id, name, kind, type, many, target, records when it chooses records, computed when it is built from others). Per record: id, node, word, link, v {field id: the text the screen shows}, ref {field id: the id a reference points at, a list where it holds several}, empty (the field ids without value; computed fields never), parts {field id: profiles of its part records, e.g. a supplier reference with company and number}, and with referrers [relation ids] the records pointing at it through those fields, profiled the same way (e.g. an article that names the record). fields narrows v, ref and empty to these relation ids (shapes stay whole). At most 200 records are profiled in all; truncated says so.', 'taxmod'),
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'       => 'object',
                'properties' => [
                    'records'   => ['type' => 'array', 'minItems' => 1, 'maxItems' => self::MAX_PROFILES, 'items' => $id],
                    'fields'    => ['type' => 'array', 'items' => $id],
                    'parts'     => ['type' => 'boolean', 'default' => true],
                    'referrers' => ['type' => 'array', 'maxItems' => 5, 'items' => $id],
                    'links'     => ['type' => 'boolean', 'default' => true],
                ],
                'required'   => ['records'],
                'additionalProperties' => false,
            ],
            'execute_callback'    => fn (mixed $input = null) => $this->guarded(fn (): array => $this->recordProfile(is_array($input) ? $input : [])),
            'permission_callback' => $this->allowedToRead(...),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);

        wp_register_ability('taxmod/resolve-names', [
            'label'               => __('Ids for names', 'taxmod'),
            'description'         => __('The id a field would take for each name, e.g. a package «TO-252» for a field choosing a node or a unit «°C» for a field choosing a record. field: the relation id of the field that is to hold the value (inside a part, the field of the part). names: up to 50. Matches the name exactly (case ignored), else only its letters and digits, and only when one candidate fits; otherwise id is null and candidates lists up to 5 that contain the name — nothing is guessed. Answers space (node or record) and target (the node the field chooses from).', 'taxmod'),
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'       => 'object',
                'properties' => [
                    'field' => $id,
                    'names' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 50, 'items' => ['type' => 'string']],
                ],
                'required'   => ['field', 'names'],
                'additionalProperties' => false,
            ],
            'execute_callback'    => fn (mixed $input = null) => $this->guarded(fn (): array => $this->resolveNames(is_array($input) ? $input : [])),
            'permission_callback' => $this->allowedToRead(...),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);

        wp_register_ability('taxmod/block-usage', [
            'label'               => __('List record block usage', 'taxmod'),
            'description'         => __('Every taxmod/record block in posts and pages of any status: post id, title, status, type, display, node, record, records, field, via and row fields; also as CSV.', 'taxmod'),
            'category'            => self::CATEGORY,
            'input_schema'        => ['type' => 'object', 'properties' => [], 'additionalProperties' => false],
            'execute_callback'    => fn (mixed $input = null) => $this->guarded(fn (): array => $this->blockUsage()),
            'permission_callback' => $this->allowed(...),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);
    }

    /**
     * @param  list<int> $ids
     * @return array{referrers: array<int, list<array{record: int, node: int, field: int}>>}
     */
    private function referrers(array $ids): array
    {
        $repository = new WpdbRecordRepository();
        $found      = $ids === [] ? [] : $repository->referrersOfMany($ids);
        $holders    = [];

        foreach ($found as $values) {
            foreach ($values as $value) {
                $holders[$value->recordId] = true;
            }
        }

        $nodes = [];

        foreach ($holders === [] ? [] : $repository->byIds(array_keys($holders)) as $id => $record) {
            $nodes[(int) $id] = (int) $record->nodeId;
        }

        $out   = [];
        $links = AgentLinks::of($nodes);

        foreach ($ids as $id) {
            $out[$id] = [];

            foreach ($found[$id] ?? [] as $value) {
                $out[$id][] = ['record' => $value->recordId, 'node' => $nodes[$value->recordId] ?? 0, 'field' => $value->relationId] + (isset($links[$value->recordId]) ? ['link' => $links[$value->recordId]] : []);
            }
        }

        return ['referrers' => $out];
    }

    /**
     * @param  array<string, mixed> $input `mixed`: the ability's input, checked by its schema
     * @return array<string, mixed>
     */
    private function fields(array $input): array
    {
        $catalogue = $this->fieldCatalogue(isset($input['kind']) ? (string) $input['kind'] : null, isset($input['under']) ? (int) $input['under'] : null);
        $name      = SimilarFields::folded((string) ($input['name'] ?? ''));
        $rows      = array_values(array_filter($catalogue['rows'], static fn (array $row): bool =>
            ($name === '' || str_contains(SimilarFields::folded($row['name']), $name))
            && (! isset($input['node']) || $row['node'] === (int) $input['node'])
            && (! isset($input['target']) || $row['target'] === (int) $input['target'])
            && (! isset($input['type']) || $row['type'] === (string) $input['type'])
            && (empty($input['with_values']) || $row['values'] > 0)
            && (! isset($input['target_role']) || $row['target_role'] === (string) $input['target_role'])));
        $limit     = max(1, min(self::MAX_FIELDS_PAGE, (int) ($input['limit'] ?? 200)));
        $page      = $this->withRecordChoosers(array_slice($rows, max(0, (int) ($input['offset'] ?? 0)), $limit), $catalogue['relations']);
        $compact   = ($input['compact'] ?? true) !== false;

        return ['total' => count($rows), 'offset' => max(0, (int) ($input['offset'] ?? 0))]
            + ($compact
                ? ['columns' => self::FIELD_COLUMNS, 'rows' => array_map(static fn (array $row): array => array_map(static fn (string $c): mixed => $c === 'settings' ? (object) $row[$c] : $row[$c], self::FIELD_COLUMNS), $page)]
                : ['rows' => array_map(static fn (array $row): array => ['settings' => (object) $row['settings']] + $row, $page)]);
    }

    /**
     * @param  array<string, mixed> $input `mixed`: the ability's input, checked by its schema
     * @return array{count: int, matches: list<array<string, mixed>>}
     */
    private function similarFields(array $input): array
    {
        $catalogue = $this->fieldCatalogue(null, null);
        $exclude   = array_flip(array_map('intval', is_array($input['exclude'] ?? null) ? $input['exclude'] : []));
        $byId      = [];
        $fields    = [];

        foreach ($catalogue['rows'] as $row) {
            if (isset($exclude[$row['id']])) {
                continue;
            }

            $byId[$row['id']] = $row;
            $fields[]         = ['relation' => $row['id'], 'name' => $row['name'], 'type' => $row['type'], 'target' => $row['target'], 'settings' => $row['compared'], 'uses' => $row['uses']];
        }

        $wanted  = ['type' => isset($input['type']) ? (string) $input['type'] : null, 'name' => (string) ($input['name'] ?? ''), 'settings' => array_map('strval', is_array($input['settings'] ?? null) ? $input['settings'] : [])];
        $matches = (new SimilarFields())->among($wanted, $fields, max(1, min(200, (int) ($input['limit'] ?? 20))));
        $rows    = $this->withRecordChoosers(array_map(static fn (array $m): array => $byId[$m['relation']], $matches), $catalogue['relations']);
        $answer  = [];

        foreach ($matches as $i => $match) {
            $answer[] = $match + ['field' => array_combine(self::FIELD_COLUMNS, array_map(static fn (string $c): mixed => $c === 'settings' ? (object) $rows[$i][$c] : $rows[$i][$c], self::FIELD_COLUMNS))];
        }

        return ['count' => count($answer), 'matches' => $answer];
    }

    /**
     * The records under a root that look like the one described — in three reads whatever their number (`CD-7`): the subtree,
     * its records, the values on the named fields.
     *
     * @param  array<string, mixed> $input `mixed`: the ability's input, checked by its schema
     * @return array{count: int, matches: list<array{record: int, node: int, title: string, reason: string, score: float, field: int, value: string}>}
     * @throws \InvalidArgumentException when neither identifier nor name fields are named
     */
    private function similarRecords(array $input): array
    {
        $ids         = static fn (mixed $list): array => array_values(array_unique(array_filter(array_map('intval', is_array($list) ? $list : []), static fn (int $i): bool => $i > 0)));
        $identifiers = $ids($input['identifier_fields'] ?? []);
        $names       = $ids($input['name_fields'] ?? []);

        if ($identifiers === [] && $names === []) {
            throw new \InvalidArgumentException('similar-records needs identifier_fields or name_fields.');
        }

        $candidate = [];

        // *An object from JSON, an array from PHP — both are the schema's object.*
        foreach ((array) ($input['values'] ?? []) as $field => $given) {
            $candidate[(int) $field] = array_values(array_map('strval', is_array($given) ? $given : [$given]));
        }

        $framework = $this->framework();
        $nodes     = [];

        foreach ((new Tree(new Persistence\WpdbNodeRepository()))->rowsUnder($this->node((int) ($input['root'] ?? 0)), [$framework->trash()->id], [], true, true) as $row) {
            $nodes[] = $row['node']->id;
        }

        $repository = new WpdbRecordRepository();
        $exclude    = array_flip($ids($input['exclude'] ?? []));
        $inRoot     = [];

        foreach ($repository->ofNodes($nodes) as $node => $records) {
            foreach ($records as $record) {
                if ($record->recordType === RecordType::User && ! isset($exclude[(int) $record->id])) {
                    $inRoot[(int) $record->id] = (int) $node;
                }
            }
        }

        $existing = [];

        foreach ($repository->valuesOnFields([...$identifiers, ...$names]) as $record => $values) {
            if (! isset($inRoot[$record])) {
                continue;
            }

            foreach ($values as $value) {
                $existing[$record][$value->relationId][] = $value->value->rawValue();
            }
        }

        $matches = (new SimilarRecords())->among(
            $candidate,
            $identifiers,
            $names,
            $existing,
            (float) ($input['threshold'] ?? SimilarRecords::NAME_THRESHOLD),
            max(1, min(200, (int) ($input['limit'] ?? 20)))
        );
        $answer  = array_map(static fn (array $m): array => [
            'record' => $m['record'],
            'node'   => $inRoot[$m['record']],
            'title'  => $m['title'] !== '' ? $m['title'] : '#' . $m['record'],
            'reason' => $m['reason'],
            'score'  => $m['score'],
            'field'  => $m['field'],
            'value'  => $m['value'],
        ], $matches);

        return ['count' => count($answer), 'matches' => $answer];
    }

    /**
     * Every field of every live node with what the list shows — in five reads whatever the number of fields (`CD-7`): the fields,
     * the tree, the types, the value counts, the settings. «chooses_records» is left to {@see withRecordChoosers()}, for a page only.
     *
     * @return array{rows: list<array<string, mixed>>, relations: array<int, \Taxmod\Core\Model\Relation>} `mixed`: one field row, its columns as {@see FIELD_COLUMNS} plus `compared`
     */
    private function fieldCatalogue(?string $kind, ?int $under): array
    {
        $framework = $this->framework();
        $tree      = new Tree(new Persistence\WpdbNodeRepository());
        $nodes     = [];

        foreach ($tree->rowsUnder($framework->root(), [$framework->trash()->id], [], true, true) as $row) {
            $nodes[$row['node']->id] = $row['node'];
        }

        $owners = $under === null ? $nodes : [];

        if ($under !== null) {
            foreach ($tree->rowsUnder($this->node($under), [$framework->trash()->id], [], true, true) as $row) {
                $owners[$row['node']->id] = true;
            }
        }

        $relations = array_values(array_filter(
            (new Persistence\WpdbRelationRepository())->everyFieldRelation(),
            static fn (\Taxmod\Core\Model\Relation $r): bool => isset($owners[$r->fromNodeId], $nodes[$r->fromNodeId]) && ($kind === null ? $r->kind !== RelationKind::Setting : $r->kind->value === $kind)
        ));
        $types     = $this->screen()->typesOfFields($relations);
        $counts    = (new WpdbRecordRepository())->valueCountsByField();
        $settings  = (new Persistence\WpdbSettingsRepository())->plainValuesByCarrier();
        $uses      = array_count_values(array_map(static fn (\Taxmod\Core\Model\Relation $r): int => $r->toNodeId, $relations));
        // D-1553: what each target is to the Feldkatalog.
        $roles     = Persistence\CatalogueBase::catalogue(new Persistence\SeededTypeNodes(new Persistence\WpdbNodeRepository(), $framework));
        $rows      = [];
        $byId      = [];

        foreach ($relations as $r) {
            $byId[$r->id] = $r;
            $own          = $settings['field'][$r->id] ?? [];
            $rows[]       = [
                'id'              => $r->id,
                'name'            => $r->name,
                'node'            => $r->fromNodeId,
                'node_name'       => isset($nodes[$r->fromNodeId]) ? $nodes[$r->fromNodeId]->name : '',
                'target'          => $r->toNodeId,
                'target_name'     => isset($nodes[$r->toNodeId]) ? $nodes[$r->toNodeId]->name : '',
                'type'            => ($types[$r->id] ?? null)?->value,
                'kind'            => $r->kind->value,
                'multiplicity'    => $r->multiplicity->value,
                'chooses_records' => false,
                'values'          => $counts[$r->id]['values'] ?? 0,
                'records'         => $counts[$r->id]['records'] ?? 0,
                'uses'            => $uses[$r->toNodeId] ?? 0,
                'settings'        => $own,
                // *What similar-fields compares: the field's own settings over those of its target node.*
                'compared'        => $own + ($settings['node'][$r->toNodeId] ?? []),
                'target_role'     => isset($nodes[$r->toNodeId]) ? $roles->roleOf($nodes[$r->toNodeId])->value : CatalogueRole::Outside->value,
            ];
        }

        return ['rows' => $rows, 'relations' => $byId];
    }

    /**
     * @param  list<array<string, mixed>>                     $rows `mixed`: field rows of {@see fieldCatalogue()}
     * @param  array<int, \Taxmod\Core\Model\Relation>    $relations
     * @return list<array<string, mixed>>
     */
    private function withRecordChoosers(array $rows, array $relations): array
    {
        $screen = $this->screen();
        $page   = array_values(array_filter(array_map(static fn (array $row): ?\Taxmod\Core\Model\Relation => $relations[$row['id']] ?? null, $rows)));
        $types  = [];

        foreach ($rows as $row) {
            $types[$row['id']] = $row['type'] === null ? null : SimpleType::from($row['type']);
        }

        $choosers = $screen->recordChoosersAmong($page, $types);

        return array_map(static fn (array $row): array => ['chooses_records' => isset($choosers[$row['id']])] + $row, $rows);
    }

    /** @return array{count: int, rows: list<array<string, int|string>>, csv: string} */
    /**
     * @param  array<string, mixed> $input `mixed`: the ability's input, checked by its schema
     * @return array{summary: list<array<string, int|string>>, fields?: list<array<string, bool|int|string>>}
     */
    /**
     * @param array{dry_run?: bool, limit?: int, unseal?: bool} $input
     * @return array<string, mixed> dry_run, edges, key, key_id, plain, unseal_left, resealing_left, sealed_with_old_keys; after a run also sealed and left
     */
    private function fieldSeal(array $input): array
    {
        $seal   = \Taxmod\WordPress\Privacy\FieldSeal::class;
        $job    = \Taxmod\WordPress\Privacy\FieldSealJob::class;
        $answer = [
            'dry_run'              => ($input['dry_run'] ?? true) !== false,
            'edges'                => count($seal::confidentialRelations()),
            'key'                  => $seal::cipher() !== null,
            'key_id'               => $seal::keyId(),
            'plain'                => $job::plainLeft(),
            'unseal_left'          => $job::unsealLeft(),
            'resealing_left'       => $job::resealLeft(),
            'sealed_with_old_keys' => $job::sealedWithRetired(),
        ];

        if ($answer['dry_run']) {
            return $answer;
        }

        if (! $answer['key']) {
            throw \Taxmod\Core\Exception\FieldDoesNotOpen::withoutKey();
        }

        $answer['sealed'] = $job::runBatch(max(1, min(5000, (int) ($input['limit'] ?? 500))), ($input['unseal'] ?? false) === true);
        $answer['left']   = ['plain' => $job::plainLeft(), 'unseal' => $job::unsealLeft(), 'resealing' => $job::resealLeft(), 'sealed_with_old_keys' => $job::sealedWithRetired()];
        $seal::noteSealedWith($answer['left']['sealed_with_old_keys'], time());

        return $answer;
    }

    private function settingsUsage(array $input): array
    {
        $repository = new \Taxmod\WordPress\Persistence\WpdbSettingsRepository();
        $answer     = ['summary' => (new \Taxmod\Core\Service\SettingsUsage())->summary($repository->usageGroups())];
        $attribute  = sanitize_key((string) ($input['attribute'] ?? ''));

        if ($attribute !== '') {
            $answer['fields'] = $repository->atFieldsNamed($attribute, max(1, min(500, (int) ($input['limit'] ?? 100))), max(0, (int) ($input['offset'] ?? 0)));
        }

        return $answer;
    }

    private function blockUsage(): array
    {
        global $wpdb;

        $usage = new BlockUsage();
        $posts = [];

        foreach (Query::rows('Beiträge mit Satz-Block lesen', $wpdb->prepare(
            "SELECT ID, post_title, post_status, post_type, post_content FROM {$wpdb->posts} WHERE post_type <> 'revision' AND post_content LIKE %s ORDER BY ID",
            '%' . $wpdb->esc_like('<!-- wp:' . BlockUsage::BLOCK) . '%'
        )) as $post) {
            $posts[] = [
                'id'     => (int) $post['ID'],
                'title'  => (string) $post['post_title'],
                'status' => (string) $post['post_status'],
                'type'   => (string) $post['post_type'],
                'blocks' => parse_blocks((string) $post['post_content']),
            ];
        }

        $rows    = $usage->rows($posts);
        $missing = $usage->recordsWithoutNode($rows);
        $nodes   = [];

        foreach ($missing === [] ? [] : (new WpdbRecordRepository())->byIds($missing) as $id => $record) {
            $nodes[(int) $id] = (int) $record->nodeId;
        }

        $rows = $usage->withNodes($rows, $nodes);

        return ['count' => count($rows), 'rows' => $rows, 'csv' => $usage->csv($rows)];
    }

    public function allowed(mixed $input = null): bool
    {
        return current_user_can(Rights::MODEL);
    }

    public function allowedToWriteData(mixed $input = null): bool
    {
        return current_user_can(Rights::WRITE_DATA);
    }

    /** Wer Sätze schreiben darf, muss sie finden können — darum trägt der Datenschreiber auch das Sehen ({@see Rights::roles()}). */
    public function allowedToRead(mixed $input = null): bool
    {
        // D-1805: a scheduled run of a module reads without a user, only inside its bracket ({@see ScheduledReader}).
        return current_user_can(Rights::VIEW) || ScheduledReader::allows();
    }

    /**
     * Die Grenze: ein veralteter Stand wird nicht beschrieben, eine Ausnahme des Kerns wird ein `WP_Error` (`CD-10`).
     *
     * ⚠️ *Ein Aufruf über MCP durchläuft kein `admin_init`, also auch keinen Umbau der Tabellen. Steht die Schema-Version
     * nicht, wo der Code sie erwartet, oder scheiterte die Aktivierung, antwortet jede Ability mit dem Grund
     * ([D-909](../../docs/NewConcept/90-decision-log.md)).*
     *
     * @param \Closure(): array<string, mixed> $work
     * @return array<string, mixed>|\WP_Error
     */
    private function guarded(\Closure $work): array|\WP_Error
    {
        $stand   = (int) get_option(Schema::VERSION_OPTION, 0);
        $fehler  = (string) get_option(Plugin::ACTIVATION_FAILURE, '');

        if ($stand !== Schema::VERSION || $fehler !== '') {
            return new \WP_Error('taxmod_not_ready', sprintf(
                /* translators: 1: stored schema version, 2: expected schema version, 3: activation error */
                __('The model is not ready (schema %1$d, expected %2$d). Open wp-admin once, or restore a backup. %3$s', 'taxmod'),
                $stand,
                Schema::VERSION,
                $fehler
            ));
        }

        try {
            return $work();
        } catch (\Throwable $e) {
            // ⚠️ *A conflict has its own code (D-1148), so a module can show the conflict dialog instead of a plain refusal.*
            $konflikt = $e instanceof ConcurrentChange ? $e : ($e->getPrevious() instanceof ConcurrentChange ? $e->getPrevious() : null);

            if ($konflikt !== null) {
                return new \WP_Error('taxmod_conflict', $konflikt->getMessage(), ['records' => $konflikt->records]);
            }

            // konzept.md §8 M-e: a validator's complaints come back one by one with their place, so a caller sees every wrong value
            // of the list at once and where it stands — nothing was written.
            $abgewiesen = $e;

            while ($abgewiesen !== null && ! $abgewiesen instanceof \Taxmod\Core\Exception\RefusedByValidators) {
                $abgewiesen = $abgewiesen->getPrevious();
            }

            if ($abgewiesen !== null) {
                return new \WP_Error('taxmod_invalid', $e->getMessage(), ['complaints' => array_map(static fn (\Taxmod\Core\Addon\Complaint $c): array => [
                    'validator' => $c->validator,
                    'key'       => $c->key,
                    'values'    => (object) $c->values,
                    'node'      => $c->address?->nodeId,
                    'field'     => $c->address?->edgeId,
                    'record'    => $c->address?->recordId,
                ], $abgewiesen->complaints)]);
            }

            return new \WP_Error('taxmod_refused', $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array{root: int, rows: list<array<string, mixed>>}
     */
    private function readTree(array $input): array
    {
        $framework = $this->framework();
        $root      = isset($input['root']) ? $this->node((int) $input['root']) : $framework->root();
        $name      = mb_strtolower(trim((string) ($input['name'] ?? '')));
        $klasse    = trim((string) ($input['class'] ?? ''));
        // ⚠️ *A name search looks through the whole branch unless the caller limits it — the point is not to page through levels (D-1210).*
        $depth     = max(1, min(self::MAX_TREE_DEPTH, (int) ($input['depth'] ?? ($name !== '' ? self::MAX_TREE_DEPTH : 3))));
        $compact   = ! empty($input['compact']);
        $tree      = new Tree(new Persistence\WpdbNodeRepository());
        $rows      = [];

        foreach ($tree->rowsUnder($root, [$framework->trash()->id], [], true, true) as $row) {
            if ($row['depth'] > $depth) {
                continue;
            }

            $zeile = $this->nodeRow($row['node']) + ['depth' => $row['depth'], 'has_children' => $row['hasChildren']];

            if (($name !== '' && ! str_contains(mb_strtolower((string) $zeile['name']), $name)) || ($klasse !== '' && $zeile['class'] !== $klasse)) {
                continue;
            }

            $rows[] = $compact ? [$zeile['id'], $zeile['name'], $zeile['parent'], $zeile['depth'], $zeile['has_children']] : $zeile;
        }

        return $compact
            ? ['root' => $root->id, 'columns' => ['id', 'name', 'parent', 'depth', 'has_children'], 'rows' => $rows]
            : ['root' => $root->id, 'rows' => $rows];
    }

    /** @return array<string, mixed> */
    /**
     * @param array<string, mixed> $input `records`, `limit`, `offset`, `fields`, `compact` — each one only shortens the answer (D-1210).
     */
    private function readNode(int $id, array $input = []): array
    {
        if (($input['records'] ?? true) !== false) {
            return $this->readNodeNow($id, $input);
        }

        // Slot 4 22.12. (qprof): a module's door asks this for 7–26 nodes a page, 150–250 statements; the shape is kept between
        // requests until anything in the model is written (ShapeSnapshots). The permission check stays in front (guarded).
        $fields = array_map('intval', is_array($input['fields'] ?? null) ? $input['fields'] : []);
        $key    = 'read-node:' . $id . ':' . implode(',', $fields) . ':' . (($input['used_by'] ?? true) === false ? '0' : '1');

        return Persistence\ShapeSnapshots::remember($key, fn (): array => $this->readNodeNow($id, $input));
    }

    /** @param array<string, mixed> $input */
    private function readNodeNow(int $id, array $input = []): array
    {
        $node    = $this->node($id);
        $screen  = $this->screen();
        $entries = $screen->entries();
        $felder  = [];

        $nur     = array_map('intval', is_array($input['fields'] ?? null) ? $input['fields'] : []);
        $compact = ! empty($input['compact']);

        foreach ($screen->fieldsWithTypes($id) as ['relation' => $r, 'type' => $type, 'addons' => $addons]) {
            if ($nur !== [] && ! in_array($r->id, $nur, true)) {
                continue;
            }

            $felder[] = [
                'relation_id'  => $r->id,
                'name'         => $r->name,
                'target'       => $r->toNodeId,
                'declared_at'  => $r->fromNodeId,
                'kind'         => $r->kind->value,
                'multiplicity' => $r->multiplicity->value,
                'type'         => $type?->value,
            ] + ($addons === [] ? [] : ['addons' => $addons])
              // D-1487: a module tells a record reference from text and from a choice of nodes by this, not by the type.
              + ($screen->choosesRecords($r, $type) ? ['records' => true] : [])
              // D-1288: a computed field says what it is made of here, or a write to it is silently overwritten.
              + (($aus = $screen->composedOf($r, $id)) === [] ? [] : ['composed_of' => $aus]);
        }

        // Who asks without records — a module's door asking for the fields — gets their number, and no record is built for it.
        $ohne    = ($input['records'] ?? true) === false;
        $records = $ohne ? [] : $entries->recordsOf($id);
        $gesamt  = $ohne ? $entries->countRecordsOf($id) : count($records);
        $seite   = [];

        if (! $ohne) {
            $limit = isset($input['limit']) ? max(1, min(self::MAX_RECORDS_PAGE, (int) $input['limit'])) : null;
            $seite = array_slice($records, max(0, (int) ($input['offset'] ?? 0)), $limit);
        }

        // D-1486: asked for named fields and for every record, only those values are read — measured 2026-11-19 with purchases
        // as wide as the live ones, a goods receipt tab that read every value peaked at twice the memory. A page of records
        // keeps the read by ids.
        $werte   = match (true) {
            $seite === []                            => [],
            $nur !== [] && count($seite) === $gesamt => $entries->valuesOfNode($id, $nur),
            default                                  => $entries->valuesOfMany(array_map(static fn ($r): int => $r->id, $seite)),
        };
        // D-1255: which of them still need a review, in one query.
        $pruefen = array_flip(\Taxmod\WordPress\Persistence\RecordReviews::among(array_map(static fn ($r): int => $r->id, $seite)));
        $neutral = $compact ? SettingsScreen::neutralLocale() : '';
        $saetze  = [];

        foreach ($seite as $record) {
            $zeilen = [];

            foreach ($werte[$record->id] ?? [] as $wert) {
                if ($nur !== [] && ! in_array($wert->relationId, $nur, true)) {
                    continue;
                }

                if ($compact) {
                    $schluessel = (string) $wert->relationId . ($wert->locale !== '' && $wert->locale !== $neutral ? '@' . $wert->locale : '');
                    $roh        = $wert->value->rawValue();
                    $zeilen[$schluessel] = array_key_exists($schluessel, $zeilen) ? [...(array) $zeilen[$schluessel], $roh] : $roh;
                    continue;
                }

                $zeilen[] = [
                    'relation_id' => $wert->relationId,
                    'locale'      => $wert->locale,
                    'type'        => $wert->value->typeName(),
                    'value'       => $wert->value->rawValue(),
                ];
            }

            $review   = isset($pruefen[$record->id]) ? ['needs_review' => true] : [];
            $saetze[] = $compact
                ? ['id' => $record->id, 'version' => $record->version] + ($record->recordType === RecordType::User ? [] : ['record_type' => $record->recordType->value]) + $review + ['v' => (object) $zeilen]
                : ['id' => $record->id, 'version' => $record->version, 'record_type' => $record->recordType->value] + $review + ['values' => $zeilen];
        }

        return [
            'node'          => $this->nodeRow($node),
            'children'      => array_map($this->nodeRow(...), $this->editor()->childrenOf($id)),
            'fields'        => $felder,
            // D-1458: the fields that choose from this node — a merge or a retarget needs them, and nothing else reads backwards.
            // A module's door asks without it: one query per node read, which no drawing needs (measured 18.11., +8 on «Angekommen»).
            'used_by'       => ($input['used_by'] ?? true) === false ? [] : array_map(static fn ($r): array => ['relation_id' => $r->id, 'name' => $r->name, 'node' => $r->fromNodeId], $this->editor()->usedBy($id)),
            'records'       => $saetze,
            'total_records' => $gesamt,
        ];
    }

    /**
     * The records a question needs and only the fields it names (D-1209): conditions in one query, the words in one run.
     *
     * @param array<string, mixed> $input
     * @return array{total: int, offset: int, records: list<array{id: int, node: int, word: string, part_of?: int, values?: array<string, string>}>, unknown_fields?: list<string>}
     */
    /** D-1391: the records at and below a node, their derived fields written anew in one follow-up. */
    private function rewriteNamesUnder(NodesScreen $screen, \Taxmod\Core\Model\Node $node): void
    {
        $nodes = [$node->id];

        foreach ((new Tree(new Persistence\WpdbNodeRepository()))->rowsUnder($node, [$this->framework()->trash()->id]) as $row) {
            $nodes[] = $row['node']->id;
        }

        $ids = [];

        foreach ((new WpdbRecordRepository())->ofNodes($nodes) as $records) {
            foreach ($records as $record) {
                $ids[] = $record->id;
            }
        }

        $screen->entries()->rewriteDerivedOf($ids);
    }

    private function query(array $input): array
    {
        $q         = RecordQuery::from($input);
        $framework = $this->framework();
        $start     = (int) ($input['node'] ?? 0) > 0 ? $this->node((int) $input['node']) : $framework->rootOf(Branch::Model);
        $nodes     = [$start->id];

        if ($q->subtree) {
            foreach ((new Tree(new Persistence\WpdbNodeRepository()))->rowsUnder($start, [$framework->trash()->id]) as $row) {
                $nodes[] = $row['node']->id;
            }
        }

        $records  = new WpdbRecordRepository();
        $screen   = $this->screen();
        $resolved = [];

        foreach ($q->conditions as $i => $c) {
            if ($c['op'] === 'fits') {
                $resolved[$i] = $this->fitting($screen, $nodes, $c['field'], (int) $c['values'][0]);
                continue;
            }

            if ($c['op'] !== 'within') {
                continue;
            }

            $target = $this->node($this->targetOf($screen, $nodes, $c['field']));
            $places = [$target->id];
            $tree   = [];

            foreach ((new Tree(new Persistence\WpdbNodeRepository()))->rowsUnder($target, [$framework->trash()->id]) as $row) {
                $places[] = $row['node']->id;
            }

            foreach ($records->parentLinksOf($places, $c['parent_field']) as $record => $parent) {
                $tree[] = new RecordInTree($record, $parent, '');
            }

            $resolved[$i] = RecordQuery::within($tree, (int) $c['values'][0]);
        }

        $page  = $records->recordsWhere($nodes, $q->forTable($resolved), $q->limit, $q->offset);
        $ids   = $page['ids'];
        $words = $screen->recordWords($ids, $start->id);
        $at    = [];

        $parts = [];

        foreach ($ids === [] ? [] : $records->byIds($ids) as $id => $record) {
            $at[(int) $id] = (int) $record->nodeId;

            if ($record->relationId !== 0) {
                $parts[(int) $id] = $record->relationId;
            }
        }

        // *A part names its head, so «which transaction is this position of» needs no second call.*
        $heads = [];

        foreach ($parts === [] ? [] : $records->holdersOf(array_keys($parts)) as $id => $holder) {
            if ($holder->relationId === $parts[(int) $id]) {
                $heads[(int) $id] = $holder->recordId;
            }
        }

        $values  = [];
        $unknown = [];

        if ($q->fields !== [] && $ids !== []) {
            $felder = [];

            foreach (array_values(array_unique($at)) as $node) {
                foreach ($screen->fieldsWithTypes($node) as ['relation' => $r]) {
                    $felder[$r->id] ??= $r;
                }
            }

            $chosen = [];

            foreach ($q->fields as $asked) {
                $found = null;

                foreach ($felder as $r) {
                    if ($r->id === $asked || (is_string($asked) && mb_strtolower(trim($r->name)) === mb_strtolower($asked))) {
                        $found = $r;
                        break;
                    }
                }

                if ($found === null) {
                    $unknown[] = (string) $asked;
                } else {
                    $chosen[$found->id] = $found;
                }
            }

            foreach ($chosen === [] ? [] : $screen->fieldTexts($ids, array_values($chosen)) as $feld => $texts) {
                foreach ($texts as $record => $text) {
                    if ($text !== '') {
                        $values[(int) $record][$chosen[$feld]->name] = $text;
                    }
                }
            }
        }

        // Night run 02.01.2027: which of the named fields are empty at each record, ids only — a work list without the values.
        $gapsOf = array_values(array_unique(array_filter(array_map('intval', is_array($input['empty_of'] ?? null) ? $input['empty_of'] : []))));
        $filled = $gapsOf === [] || $ids === [] ? [] : $records->filledFields($ids, $gapsOf);

        if (($input['compact'] ?? false) === true) {
            $rows = [];

            foreach ($ids as $id) {
                $rows[] = $gapsOf === [] ? $id : [$id, array_values(array_diff($gapsOf, $filled[$id] ?? []))];
            }

            return ['total' => $page['total'], 'offset' => $q->offset, 'records' => $rows] + ($gapsOf === [] ? [] : ['columns' => ['id', 'empty']]);
        }

        $rows  = [];
        $links = ($input['links'] ?? true) === false ? [] : AgentLinks::of(array_intersect_key($at, array_flip($ids)));

        foreach ($ids as $id) {
            $row = ['id' => $id, 'node' => $at[$id] ?? 0, 'word' => trim((string) ($words[$id] ?? ''))] + (isset($heads[$id]) ? ['part_of' => $heads[$id]] : []) + (isset($links[$id]) ? ['link' => $links[$id]] : []);

            if ($q->fields !== []) {
                $row['values'] = $values[$id] ?? [];
            }

            if ($gapsOf !== []) {
                $row['empty'] = array_values(array_diff($gapsOf, $filled[$id] ?? []));
            }

            $rows[] = $row;
        }

        return ['total' => $page['total'], 'offset' => $q->offset, 'records' => $rows] + ($unknown === [] ? [] : ['unknown_fields' => $unknown]);
    }

    /**
     * `taxmod/record-profile`: the records asked, their parts and the records pointing at them, in as few reads as the ids allow —
     * one read of values, one of words per node, one of texts for all (night run 02.01.2027).
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function recordProfile(array $input): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', is_array($input['records'] ?? null) ? $input['records'] : []))));

        if ($ids === [] || count($ids) > self::MAX_PROFILES) {
            throw new \InvalidArgumentException(sprintf('records: 1 to %d record ids.', self::MAX_PROFILES));
        }

        $repo      = new WpdbRecordRepository();
        $nur       = array_map('intval', is_array($input['fields'] ?? null) ? $input['fields'] : []);
        $verweise  = array_values(array_filter(array_map('intval', is_array($input['referrers'] ?? null) ? $input['referrers'] : [])));
        $mitLinks  = ($input['links'] ?? true) !== false;
        $budget    = self::MAX_PROFILED;
        $formen    = [];
        $gekappt   = false;

        $profile = function (array $satzIds, bool $mitTeilen) use (&$profile, &$budget, &$formen, &$gekappt, $repo, $nur, $mitLinks): array {
            if (count($satzIds) > $budget) {
                $satzIds = array_slice($satzIds, 0, max(0, $budget));
                $gekappt = true;
            }

            $budget -= count($satzIds);
            $saetze  = $satzIds === [] ? [] : $repo->byIds($satzIds);

            if ($saetze === []) {
                return [];
            }

            $screen = $this->screen();
            $jeKnoten = [];

            foreach ($saetze as $satz) {
                $jeKnoten[(int) $satz->nodeId][] = (int) $satz->id;
            }

            $felderAn = [];
            $alle     = [];

            foreach (array_keys($jeKnoten) as $knoten) {
                $felderAn[$knoten] = [];
                $neu               = ! isset($formen[$knoten]);

                foreach ($screen->fieldsWithTypes($knoten) as ['relation' => $r, 'type' => $type]) {
                    $berechnet = $screen->composedOf($r, $knoten) !== [];
                    $felderAn[$knoten][] = ['relation' => $r, 'computed' => $berechnet];
                    $alle[$r->id] ??= $r;

                    if ($neu) {
                        $formen[$knoten]['fields'][] = ['id' => $r->id, 'name' => $r->name, 'kind' => $r->kind->value, 'type' => $type?->value, 'many' => $r->multiplicity->allowsMany(), 'target' => $r->toNodeId]
                            + ($screen->choosesRecords($r, $type) ? ['records' => true] : [])
                            + ($berechnet ? ['computed' => true] : []);
                    }
                }

                $formen[$knoten]['name'] ??= $this->node($knoten)->name;
                $formen[$knoten]['fields'] ??= [];
            }

            $gewaehlt = $nur === [] ? array_values($alle) : array_values(array_filter($alle, static fn ($r): bool => in_array($r->id, $nur, true)));
            $texte    = $screen->fieldTexts(array_keys($saetze), $gewaehlt);
            $werte    = $repo->valuesOfMany(array_keys($saetze));
            $worte    = [];

            foreach ($jeKnoten as $knoten => $drin) {
                $worte += $screen->recordWords($drin, $knoten);
            }

            $links = $mitLinks ? AgentLinks::of(array_map(static fn ($s): int => (int) $s->nodeId, $saetze)) : [];
            $aus   = [];
            $teileVon = [];

            foreach ($saetze as $satzId => $satz) {
                $satzId = (int) $satzId;
                $v      = [];
                $ref    = [];
                $belegt = [];

                foreach ($werte[$satzId] ?? [] as $wert) {
                    $belegt[$wert->relationId] = true;

                    if ($nur !== [] && ! in_array($wert->relationId, $nur, true)) {
                        continue;
                    }

                    $ziel = $wert->value->reference;

                    if ($ziel === null) {
                        continue;
                    }

                    $feld = $alle[$wert->relationId] ?? null;

                    if ($mitTeilen && $feld !== null && $feld->kind === RelationKind::Composition && $wert->value->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Record) {
                        $teileVon[$satzId][$wert->relationId][] = $ziel;
                    }

                    $ref[$wert->relationId] = array_key_exists($wert->relationId, $ref) ? [...(array) $ref[$wert->relationId], $ziel] : $ziel;
                }

                foreach ($gewaehlt as $r) {
                    $text = (string) ($texte[$r->id][$satzId] ?? '');

                    if ($text !== '' && isset($belegt[$r->id])) {
                        $v[$r->id] = $text;
                    }
                }

                $leer = [];

                foreach ($felderAn[(int) $satz->nodeId] ?? [] as ['relation' => $r, 'computed' => $berechnet]) {
                    if (! $berechnet && ! isset($belegt[$r->id]) && ($nur === [] || in_array($r->id, $nur, true))) {
                        $leer[] = $r->id;
                    }
                }

                $aus[$satzId] = ['id' => $satzId, 'node' => (int) $satz->nodeId, 'word' => trim((string) ($worte[$satzId] ?? ''))]
                    + (isset($links[$satzId]) ? ['link' => $links[$satzId]] : [])
                    + ['v' => (object) $v, 'ref' => (object) $ref, 'empty' => $leer];
            }

            // Parts one level down, all records' parts in one go; a part's own parts (e.g. a value with its unit) stay references.
            $alleTeile = [];

            foreach ($teileVon as $jeFeld) {
                foreach ($jeFeld as $teile) {
                    array_push($alleTeile, ...$teile);
                }
            }

            $teilProfile = $alleTeile === [] ? [] : $profile(array_values(array_unique($alleTeile)), false);

            foreach ($teileVon as $satzId => $jeFeld) {
                foreach ($jeFeld as $feld => $teile) {
                    foreach ($teile as $teil) {
                        if (isset($teilProfile[$teil])) {
                            $aus[$satzId]['parts'][(string) $feld][] = $teilProfile[$teil];
                        }
                    }
                }
            }

            return $aus;
        };

        $aus     = $profile($ids, ($input['parts'] ?? true) !== false);
        $fehlend = array_values(array_diff($ids, array_keys($aus)));

        if ($verweise !== [] && $aus !== []) {
            $von = [];

            foreach ($repo->referrersOfMany(array_keys($aus)) as $ziel => $zeilen) {
                foreach ($zeilen as $zeile) {
                    if (in_array($zeile->relationId, $verweise, true)) {
                        $von[(int) $ziel][$zeile->relationId][] = $zeile->recordId;
                    }
                }
            }

            $alleVon = [];

            foreach ($von as $jeFeld) {
                foreach ($jeFeld as $liste) {
                    array_push($alleVon, ...$liste);
                }
            }

            $verweisProfile = $alleVon === [] ? [] : $profile(array_values(array_unique($alleVon)), ($input['parts'] ?? true) !== false);

            foreach ($von as $ziel => $jeFeld) {
                foreach ($jeFeld as $feld => $liste) {
                    foreach (array_unique($liste) as $quelle) {
                        if (isset($verweisProfile[$quelle])) {
                            $aus[$ziel]['referrers'][(string) $feld][] = $verweisProfile[$quelle];
                        }
                    }
                }
            }
        }

        $geordnet = [];

        foreach ($ids as $id) {
            if (isset($aus[$id])) {
                $geordnet[] = $aus[$id];
            }
        }

        $formenAus = [];

        foreach ($formen as $knoten => $form) {
            $formenAus[(string) $knoten] = ['name' => $form['name'] ?? '', 'fields' => $form['fields'] ?? []];
        }

        return ['shapes' => (object) $formenAus, 'records' => $geordnet]
            + ($fehlend === [] ? [] : ['missing' => $fehlend])
            + ($gekappt ? ['truncated' => true] : []);
    }

    /**
     * `taxmod/resolve-names`: the ids a field would take for names, among what that field chooses from — the nodes below its
     * target, or the records there ({@see NameMatch}).
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function resolveNames(array $input): array
    {
        $feld = (new Persistence\WpdbRelationRepository())->byId((int) ($input['field'] ?? 0));

        if ($feld === null) {
            throw new \InvalidArgumentException(sprintf('There is no field %d.', (int) ($input['field'] ?? 0)));
        }

        $screen = $this->screen();
        $type   = $screen->typesOfFields([$feld])[$feld->id] ?? null;

        if ($feld->kind === RelationKind::Composition) {
            throw new \InvalidArgumentException(sprintf('Field %d holds parts of its own; name the field inside the part (node %d).', $feld->id, $feld->toNodeId));
        }

        $ziel    = $this->node($feld->toNodeId);
        $knoten  = [$ziel->id => $ziel->name];

        foreach ((new Tree(new Persistence\WpdbNodeRepository()))->rowsUnder($ziel, [$this->framework()->trash()->id]) as $row) {
            $knoten[$row['node']->id] = $row['node']->name;
        }

        $raum = $screen->choosesRecords($feld, $type) ? 'record' : 'node';
        $kandidaten = $knoten;

        if ($raum === 'record') {
            $jeKnoten = [];
            $anzahl   = 0;

            foreach ((new WpdbRecordRepository())->ofNodes(array_keys($knoten)) as $liste) {
                foreach ($liste as $satz) {
                    if ($satz->recordType !== RecordType::Settings) {
                        $jeKnoten[(int) $satz->nodeId][] = (int) $satz->id;
                        $anzahl++;
                    }
                }
            }

            if ($anzahl > self::MAX_NAME_CANDIDATES) {
                throw new \InvalidArgumentException(sprintf('Field %d chooses among %d records; use taxmod/query with search instead.', $feld->id, $anzahl));
            }

            // Prüftor 02.01.2027: each record's word at its own node, as record-profile does — a node below may name its records otherwise.
            $kandidaten = [];

            foreach ($jeKnoten as $knotenId => $drin) {
                foreach ($screen->recordWords($drin, $knotenId) as $satzId => $wort) {
                    $kandidaten[(int) $satzId] = trim((string) $wort);
                }
            }
        }

        $namen = [];

        foreach (is_array($input['names'] ?? null) ? array_slice($input['names'], 0, 50) : [] as $name) {
            if (is_scalar($name) && trim((string) $name) !== '') {
                $namen[] = ['name' => (string) $name] + \Taxmod\Core\Service\NameMatch::of($kandidaten, (string) $name);
            }
        }

        return ['field' => $feld->id, 'target' => $ziel->id, 'space' => $raum, 'names' => $namen];
    }

    /**
     * `fits` as ids (D-1477): the wanted node, its ancestors and its subtree are the candidates — one read for the ancestors,
     * one walk below — and the core rule picks among them.
     *
     * @param list<int> $nodes
     * @return list<string>
     */
    private function fitting(NodesScreen $screen, array $nodes, int $field, int $wanted): array
    {
        $target   = $this->node($this->targetOf($screen, $nodes, $field));
        $node     = $this->node($wanted);
        $repo     = new Persistence\WpdbNodeRepository();
        $candidates = [$node, ...array_values($repo->byIds($node->ancestorIds()))];

        foreach ((new Tree($repo))->rowsUnder($node, [$this->framework()->trash()->id]) as $row) {
            $candidates[] = $row['node'];
        }

        return RecordQuery::fitting($candidates, $node->path, $target->path);
    }

    /**
     * The node a reference field points at, from the fields of the nodes asked — `within` walks that node's records.
     *
     * @param list<int> $nodes
     */
    private function targetOf(NodesScreen $screen, array $nodes, int $field): int
    {
        foreach ($nodes as $node) {
            foreach ($screen->fieldsWithTypes($node) as ['relation' => $r]) {
                if ($r->id === $field) {
                    return $r->toNodeId;
                }
            }
        }

        throw new \InvalidArgumentException(sprintf('field %d is not a field of node %d or below it.', $field, $nodes[0] ?? 0));
    }

    /**
     * D-1884: a change list that removes or folds data must say whether it is a dry run. A missing dry_run used to mean «write»,
     * and a probe that forgot it merged two records live (29.12.2026). Only the abilities ask this; a file upload is its own act.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function statedDryRun(array $input): array
    {
        if (array_key_exists('dry_run', $input) && is_bool($input['dry_run'])) {
            return $input;
        }

        $hart = [];

        foreach (is_array($input['changes'] ?? null) ? $input['changes'] : [] as $change) {
            $op = is_array($change) ? (string) ($change['op'] ?? '') : '';

            if (in_array($op, self::HARD_OPS, true)) {
                $hart[$op] = true;
            }
        }

        if ($hart !== []) {
            throw new \InvalidArgumentException(sprintf('dry_run must be stated (true or false) for a list holding %s — nothing was written.', implode(', ', array_keys($hart))));
        }

        return $input;
    }

    /**
     * Eine Änderungsliste aus einer hochgeladenen Datei ([D-973](../../docs/NewConcept/90-decision-log.md)) — derselbe Weg wie
     * `apply`, eine Handlung je Datei.
     *
     * ⚠️ *Die Grenze je Aufruf gilt hier nicht: sie schützt die Anfrage über das Netz, und gerade dort brach eine grosse Liste
     * am Webserver ab (HTTP 400 ab etwa 40 KB). Die Datei liegt schon auf dem Server.*
     *
     * @param list<mixed>        $changes
     * @param array<string, int> $refs Was frühere Dateien desselben Pakets angelegt haben — «@ref» gilt über die Datei hinaus.
     * @return array{applied: list<array{op: string, id: int|null}>, refs: array<string, int>, backup: string|null}
     */
    public function applyChangeList(array $changes, array $refs): array
    {
        return $this->apply(['changes' => $changes], false, $refs, PHP_INT_MAX);
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, int>   $refs
     * @return array<string, mixed>
     */
    private function apply(array $input, bool $onlyData = false, array $refs = [], int $limit = self::MAX_CHANGES): array
    {
        $changes = is_array($input['changes'] ?? null) ? array_values($input['changes']) : [];

        if ($changes === [] || count($changes) > $limit) {
            throw new \InvalidArgumentException(sprintf('Between 1 and %d changes per call.', $limit));
        }

        // ⚠️ *Der Trockenlauf vor einem Umbau (D-1205): dieselben Prüfungen, kein Schreiben, nur die Zahlen. Nur für merge_field, weil nur
        // dort die Zahl gefragt war; jede andere Op würde stillschweigend «geprüft» heissen, ohne geprüft zu sein.*
        $probe = ! empty($input['dry_run']);

        if ($probe && array_filter($changes, static fn (mixed $change): bool => ! is_array($change) || ($change['op'] ?? '') !== 'merge_field') === []) {
            return ['dry_run' => array_map(fn (mixed $change): array => $this->mergePreview(is_array($change) ? $change : [], $refs), $changes)];
        }

        // ⚠️ *No copy per change list any more (D-1407): a full copy took half a minute live; the nightly one stands, and the
        // answer names it.*
        $nacht     = ! $probe && ! $onlyData && ! empty($input['backup']) ? \Taxmod\WordPress\Persistence\DailyBackup::latest() : null;
        $sicherung = $nacht['file'] ?? null;
        $warnung   = ! $probe && ! $onlyData && ! empty($input['backup']) ? \Taxmod\WordPress\Persistence\DailyBackup::warning($nacht) : null;
        $ergebnis  = [];
        $changelog = ($this->changelog)();

        $changelog->beginAct();
        $this->onlyRecords = $onlyData;
        $akt               = null;
        $stehtGanz         = false;
        // *Nothing left from a call before this one (D-1554).*
        $this->screen()->takeReported();
        $this->screen()->takeUnwritten();
        $this->altered = [];
        $this->unwritten = [];
        $erwartet = RecordStamp::fromList(is_array($input['expect'] ?? null) ? array_values(array_filter($input['expect'], 'is_array')) : []);

        try {
            // ⚠️ *A plain closure, not `fn`: an arrow function would take $refs and $ergebnis by value, and the run would fill copies.*
            $lauf = function () use ($erwartet, $changes, $onlyData, $probe, &$refs, &$ergebnis): void {
                Transaction::whole('taxmod_apply', function () use ($erwartet, $changes, $onlyData, $probe, &$refs, &$ergebnis): void {
                // ⚠️ *First, inside the transaction, so the rows stay held to the commit (D-1148).*
                $this->screen()->entries()->claim($erwartet);

                // *The derived fields follow the whole list once, not each value of it (slow pages 24.12.2026).*
                $this->screen()->entries()->followUpOnce(function () use ($changes, $onlyData, &$refs, &$ergebnis): void {
                foreach ($changes as $stelle => $change) {
                    try {
                        if ($onlyData) {
                            $this->refuseUnlessData(is_array($change) ? $change : [], $refs);
                        }

                        $id = $this->applyOne(is_array($change) ? $change : [], $refs);
                    } catch (\Throwable $e) {
                        throw new \RuntimeException(sprintf('Change %d (%s) refused, nothing was written: %s', $stelle, (string) ($change['op'] ?? '?'), $e->getMessage()), 0, $e);
                    }

                    if (isset($change['ref']) && $id !== null) {
                        $refs[(string) $change['ref']] = $id;
                    }

                    $ergebnis[] = ['op' => (string) $change['op'], 'id' => $id] + ($this->merged === null ? [] : ['merged' => $this->merged]) + ($this->released === null ? [] : ['released' => $this->released]);
                    $this->merged = null;
                    $this->released = null;
                }
                });

                // ⚠️ *Der Probelauf jeder Op (Prüftor 21.11. 11:37, Pflicht vor einem grossen Umzug): dieselbe Liste, dieselben Prüfungen,
                // derselbe Akt — und am Ende zurückgerollt, also auch das Journal. Ein Umzug ohne Kopie der Nachtsicherung wird so prüfbar.*
                if ($probe) {
                    throw new ProbeRolledBack();
                }
                });
            };
            // D-1561: a dry run is heard by no module — what it wrote is rolled back, so nobody may act on it.
            $probe ? \Taxmod\Core\Event\SharedListeners::silenced($lauf) : $lauf();

            // *The number of this act, for its undo (D-1410); null when nothing was journaled.*
            $akt       = $changelog->currentAct();
            $stehtGanz = true;
        } catch (\RuntimeException $e) {
            if (! $probe) {
                throw $e;
            }

            $this->forgetProbe();

            return $this->probeAnswer($e instanceof ProbeRolledBack, $ergebnis, $refs, $e instanceof ProbeRolledBack ? null : $e->getMessage());
        } finally {
            // ⚠️ *A refused act was rolled back whole; the rows it still remembers as unjournaled no longer exist, and the closing act
            // would journal them as «rows written» — a change number for nothing (08.12.2026). Not inside an outer act, whose own
            // rows still stand.*
            if (! $stehtGanz && ! Persistence\Transaction::open()) {
                Persistence\ActStamp::discard();
            }

            $changelog->endAct();
            $this->onlyRecords = false;
        }

        $beruehrt = array_values(array_unique([...$erwartet->ids(), ...array_filter(array_column($ergebnis, 'id'), 'is_int')]));

        // ⚠️ *The versions after the write, for the records the caller named or touched — its next change list can expect them (D-1148).*
        $versionen = $onlyData ? $this->screen()->entries()->stampOf($beruehrt)->versions : [];

        // D-1554: a range error was saved and is said here, each with its place — only when there is one.
        $screen   = $this->screen();
        $gemeldet = array_map(static fn (\Taxmod\Core\Addon\Complaint $c): array => [
            'validator' => $c->validator,
            'key'       => $c->key,
            'values'    => (object) $c->values,
            'text'      => $screen->reportedText($c),
            'node'      => $c->address?->nodeId,
            'field'     => $c->address?->edgeId,
            'record'    => $c->address?->recordId,
        ], $screen->takeReported());
        $extra    = ($gemeldet === [] ? [] : ['reported' => $gemeldet]) + ($this->altered === [] ? [] : ['altered' => $this->altered]) + ($this->unwritten === [] ? [] : ['not_written' => $this->unwritten]);

        // ⚠️ *brief: the caller already holds its list; echoing every op back is tokens for nothing (D-1210).*
        return (! empty($input['brief'])
            ? ['count' => count($ergebnis), 'act' => $akt, 'refs' => $refs, 'backup' => $sicherung, 'backup_made' => $nacht === null ? null : false, 'backup_at' => $nacht['at'] ?? null, 'backup_warning' => $warnung, 'versions' => $versionen]
            : ['applied' => $ergebnis, 'act' => $akt, 'refs' => $refs, 'backup' => $sicherung, 'backup_made' => $nacht === null ? null : false, 'backup_at' => $nacht['at'] ?? null, 'backup_warning' => $warnung, 'versions' => $versionen]) + $extra;
    }

    /**
     * D-1736: compares each plain text value sent with what the store now holds and notes the ones that differ — a filter that took
     * markup or line breaks (Akt 839435) must show in the answer, above all in a dry run, which answered «fits» without a word.
     *
     * @param array<int, mixed> $values
     */
    private function noteAltered(int $recordId, int $nodeId, array $values): void
    {
        $text = [];

        // Stage 2.0 item B16: a field of several values (0..*) sends a list — each text of it is compared by its place.
        foreach ($this->screen()->fieldsWithTypes($nodeId) as ['relation' => $feld, 'type' => $typ]) {
            if (! in_array($typ, [\Taxmod\Core\Model\SimpleType::Text, \Taxmod\Core\Model\SimpleType::Media], true) || ! isset($values[$feld->id])) {
                continue;
            }

            $liste = is_array($values[$feld->id]) ? array_values(is_array($values[$feld->id]['values'] ?? null) ? $values[$feld->id]['values'] : $values[$feld->id]) : [$values[$feld->id]];
            $liste = array_values(array_map(static fn (string $one): string => trim($one), array_filter($liste, static fn (mixed $one): bool => is_string($one) && trim($one) !== '')));

            if ($liste !== []) {
                $text[$feld->id] = ['many' => is_array($values[$feld->id]), 'sent' => $liste];
            }
        }

        if ($text === []) {
            return;
        }

        $gespeichert = [];

        foreach ($this->screen()->entries()->valuesOf($recordId) as $zeile) {
            if (isset($text[$zeile->relationId]) && $zeile->locale === '') {
                $gespeichert[$zeile->relationId][] = (string) $zeile->value->rawValue();
            }
        }

        foreach ($text as $feld => ['many' => $many, 'sent' => $liste]) {
            foreach ($liste as $i => $gesendet) {
                $da = $gespeichert[$feld][$i] ?? '';

                if ($da !== $gesendet) {
                    $this->altered[] = ['record' => $recordId, 'field' => $feld, 'sent' => strlen($gesendet), 'stored' => strlen($da)] + ($many ? ['index' => $i] : []);
                }
            }
        }
    }

    /**
     * D-1561: after a rolled-back dry run nothing it wrote may still be remembered — not the act's pending rows (else the closing act
     * would journal them), not the reads of this request, not the object cache (options and transients it touched).
     */
    private function forgetProbe(): void
    {
        Persistence\ActStamp::discard();
        Persistence\Query::forget();
        \Taxmod\WordPress\Privacy\FieldSeal::forget();

        if (wp_using_ext_object_cache()) {
            wp_cache_flush();
        } else {
            wp_cache_flush_runtime();
        }
    }

    /**
     * The answer of a dry run over any op: what would have been applied, the refs it would have made, the range notes (D-1554), and
     * the first refusal — nothing written, no act. Ids in it are those the run had; a real run may get others.
     *
     * @param list<array<string, mixed>> $applied
     * @param array<string, int>         $refs
     * @return array<string, mixed>
     */
    private function probeAnswer(bool $fits, array $applied, array $refs, ?string $refused): array
    {
        $screen   = $this->screen();
        $gemeldet = array_map(static fn (\Taxmod\Core\Addon\Complaint $c): array => ['key' => $c->key, 'text' => $screen->reportedText($c), 'node' => $c->address?->nodeId, 'field' => $c->address?->edgeId, 'record' => $c->address?->recordId], $screen->takeReported());

        // D-1561: modules hear nothing in a dry run, so their vetoes (stock on merge_record) were not asked — fits is no guarantee.
        return ['dry_run' => true, 'written' => false, 'fits' => $fits, 'not_asked' => ['module vetoes'], 'applied' => $applied, 'refs' => $refs]
            + ($refused === null ? [] : ['refused' => $refused])
            + ($gemeldet === [] ? [] : ['reported' => $gemeldet])
            + ($this->altered === [] ? [] : ['altered' => $this->altered]) + ($this->unwritten === [] ? [] : ['not_written' => $this->unwritten]);
    }

    /**
     * @param array<string, mixed> $change
     * @param array<string, int>   $refs
     * @return array{op: string, records: int, both: int, duplicates: int}
     */
    private function mergePreview(array $change, array $refs): array
    {
        if ((string) ($change['op'] ?? '') !== 'merge_field') {
            throw new \InvalidArgumentException('dry_run is only for merge_field.');
        }

        $at = fn (string $key): int => $this->resolve($change[$key] ?? null, $refs, $key);

        return ['op' => 'merge_field'] + $this->editor()->mergeFieldPreview(
            $at('node'),
            $at('field'),
            $at('into'),
            isset($change['under']) ? $this->node($at('under'))->id : null,
            ! empty($change['first'])
        );
    }

    /**
     * Eine Änderung — die Wege sind dieselben wie die Knöpfe der Maske.
     *
     * @param array<string, mixed> $change
     * @param array<string, int>   $refs
     * @return int|null Die Id dessen, was angelegt oder geändert wurde.
     */
    private function applyOne(array $change, array $refs): ?int
    {
        $editor = $this->editor();
        $screen = $this->screen();
        $name   = trim(sanitize_text_field((string) ($change['name'] ?? '')));
        $at     = fn (string $key): int => $this->resolve($change[$key] ?? null, $refs, $key);

        switch ((string) ($change['op'] ?? '')) {
            case 'create_node':
                if ($name === '') {
                    throw new \InvalidArgumentException('create_node needs a name.');
                }

                return $screen->createChild($name, $this->node($at('parent'))->id, $this->nodeClass((string) ($change['class'] ?? '')))->id;

            case 'rename_node':
                return $editor->rename($at('node'), $name)->id;

            case 'set_class':
                // ⚠️ *Gebaut, weil eine Konstante Unterarten bekommen soll und die Klasse bisher nur in der Maske wechselte (D-1297).*
                $klasse = $this->nodeClass((string) ($change['class'] ?? '')) ?? throw new \InvalidArgumentException('set_class needs a class.');

                return $screen->changeClass($this->node($at('node'))->id, $klasse)->id;

            case 'trash_node':
                return $editor->moveToTrash($at('node'))->id;

            case 'trash_unused_constant':
                // D-1474: «Löschen» of a choice-list value in Stammdaten — only what nothing chooses (merge_constant for the rest).
                return $editor->trashUnusedConstant($at('node'))->id;

            case 'move_node':
                // ⚠️ *Built so a currency can hang under «Base units» without a hand in the admin (D-928).*
                // D-155, F47: inherited fields with values in the branch come along as the node's own fields — nothing disappears.
                return $screen->moveKeepingFields($at('node'), $this->node($at('parent'))->id)->id;

            case 'reorder_fields':
                // Stefan 2027-01-01 («Felder … umsortieren» at the revision): the arrows of the node page, for a whole list at once.
                $nodeId = $this->node($at('node'))->id;
                $order  = array_map(fn (mixed $m): int => $this->resolve($m, $refs, 'members'), is_array($change['members'] ?? null) ? $change['members'] : []);

                if ($order === []) {
                    throw new \InvalidArgumentException('reorder_fields needs members: the field ids in their new order.');
                }

                if (! $screen->entries()->arrangeFieldsAt($nodeId, $editor->fieldsOf($nodeId), $order)) {
                    throw new \InvalidArgumentException('reorder_fields: this model has no setting «position» yet (Fassung 45).');
                }

                return $nodeId;

            case 'reorder_nodes':
                // The order a choice list shows is the children's sort_order (D-581); a list grown over time stands in the order
                // it was made (DIP-18 after «radial RM 2 mm»). Same write as the arrows, one per child whose place changes.
                $parentId = $at('node');
                $kinder   = $editor->childrenOf($parentId);
                $children = array_map(static fn ($n): int => $n->id, $kinder);
                $order    = array_map(fn (mixed $m): int => $this->resolve($m, $refs, 'members'), is_array($change['members'] ?? null) ? $change['members'] : []);

                if (count($order) !== count(array_unique($order)) || array_diff($children, $order) !== [] || array_diff($order, $children) !== []) {
                    throw new \InvalidArgumentException('reorder_nodes needs members naming exactly the children of the node, each once.');
                }

                // ⚠️ *One place per parent (key `one_place`): first every child to a free place behind the list, then to its own.*
                $frei = max(array_map(static fn ($n): int => $n->sortOrder, $kinder) ?: [0]) + 1;

                foreach ($order as $place => $child) {
                    $editor->reorder($child, $frei + $place);
                }

                foreach ($order as $place => $child) {
                    $editor->reorder($child, $place);
                }

                return $parentId;

            case 'add_field':
                $target = $this->node($at('target'));
                $kind   = isset($change['kind']) ? RelationKind::from((string) $change['kind']) : null;

                $field  = $editor->addField($at('node'), $target->id, $name === '' ? $target->name : $name, $kind);

                // ⚠️ *Ohne Angabe gilt die Vorgabe der Maske (1..1); eine Liste wie «Bauteile» braucht 0..* (D-914).*
                return isset($change['multiplicity'])
                    ? $editor->setMultiplicity($field->fromNodeId, $field->id, Multiplicity::from((string) $change['multiplicity']))->id
                    : $field->id;

            case 'set_multiplicity':
                // ⚠️ *Gebaut für D-1171: «Bezeichnung» an «Alternative Bezeichnung» wird 0..1, wenn der Eintrag einen Satz wählt.*
                return $editor->setMultiplicity($at('node'), $at('field'), Multiplicity::from((string) ($change['multiplicity'] ?? '')))->id;

            case 'rename_field':
                return $editor->renameField($at('node'), $at('field'), $name === '' ? throw new \InvalidArgumentException('rename_field needs a name.') : $name)->id;

            case 'remove_field':
                return $editor->removeField($at('node'), $at('field'))->id;

            case 'move_field':
                // ⚠️ *Gebaut für den Umbau nach D-940: das Feld wandert, die Werte bleiben an ihrer Kante (D-941).*
                return $editor->moveFieldTo($at('node'), $at('field'), $this->node($at('to'))->id)->id;

            case 'retarget_field':
                // D-1371: values that no longer fit the new target refuse the move, unless drop_values says to remove them.
                return $editor->retargetField($at('node'), $at('field'), $this->node($at('target'))->id, true, ! empty($change['drop_values']))->id;

            case 'convert_to_unit_value':
                // D-1656: the numbers of a field become unit-value parts with the same number — one act, its undo brings them back.
                [$number, $unitField, $prefixField] = (new ModelDoor())->unitValueFields();
                $unitOf   = [];
                $prefixOf = [];

                // Ids, not refs: thousands of records name a handful of nodes — each distinct one is looked up once, an unknown one refused.
                foreach (is_array($change['units'] ?? null) ? $change['units'] : [] as $record => $unit) {
                    $unitOf[(int) $record] = (int) $unit;
                }

                foreach (is_array($change['prefixes'] ?? null) ? $change['prefixes'] : [] as $record => $prefix) {
                    $prefixOf[(int) $record] = (int) $prefix;
                }

                foreach (array_unique([...array_values($unitOf), ...array_values($prefixOf)]) as $named) {
                    $this->node($named);
                }

                // *Thousands of record writes after one shape write: the model read once is kept across them (D-1633).*
                $conversion = new \Taxmod\Core\Service\UnitValueConversion($editor, $screen->entries(), new WpdbRecordRepository());
                $target     = $this->node($at('target'))->id;
                $unit       = $this->node($at('unit'))->id;
                \Taxmod\WordPress\Persistence\Query::whileModelHolds(static fn (): int => $conversion->convert($at('node'), $at('field'), $target, $number, $unitField, $unit, $unitOf, $prefixField, $prefixOf));

                return $at('field');

            case 'drop_unfit_values':
                // D-1371: what an earlier retarget left behind — plain values on a part field, or parts on a plain one.
                $editor->dropUnfitValues($at('node'), $at('field'));

                return $at('field');

            case 'merge_constant':
                $editor->mergeConstant($this->node($at('from'))->id, $this->node($at('into'))->id);

                return $this->node($at('into'))->id;

            case 'merge_field':
                return $editor->mergeField($at('node'), $at('field'), $at('into'), isset($change['under']) ? $this->node($at('under'))->id : null, ! empty($change['first']))->id;

            case 'create_record':
                $type = isset($change['record_type']) ? RecordType::from((string) $change['record_type']) : RecordType::User;

                $created = $screen->entries()->create($this->node($at('node'))->id, $type)->id;

                // D-1276: values sent with create_record were ignored without a word, though the call said «applied» — now they
                // are written in the same act, as a set_values right after would.
                if (is_array($change['values'] ?? null) && $change['values'] !== []) {
                    $this->applyOne(['op' => 'set_values', 'record' => $created] + array_intersect_key($change, array_flip(['values', 'own_value', 'locale'])), $refs);
                }

                return $created;

            case 'set_values':
                $recordId = $at('record');
                $record   = $screen->entries()->find($recordId) ?? throw new \InvalidArgumentException("No record {$recordId}.");
                $values   = [];

                // ⚠️ *Ein Feld aus derselben Liste heisst hier «@ref» — erst so lässt sich eine Initiative in einem Aufruf anlegen.*
                foreach (is_array($change['values'] ?? null) ? $change['values'] : [] as $kante => $wert) {
                    $values[$this->resolve($kante, $refs, 'values')] = $this->resolveValues($wert, $refs);
                }

                // ⚠️ *A field the record's node does not have is refused by name, never written to nowhere: a list of ops with a wrong
                // field id reported success and wrote nothing, not even an act (Prüftor 19.11., found by the D-1487 migration run).*
                $felder = array_flip(array_map(static fn (array $f): int => $f['relation']->id, $screen->fieldsWithTypes($record->nodeId)));
                $fremd  = array_diff(array_map('intval', array_keys($values)), array_keys($felder));

                if ($fremd !== []) {
                    throw new \InvalidArgumentException('Record ' . $recordId . ' has no field ' . implode(', ', $fremd) . ' — its node ' . $record->nodeId . ' does not carry it.');
                }

                // ⚠️ *A field of parts takes {part key: {inner field: value}}. A list of record ids there was skipped part by part and the op
                // reported success with nothing written (Prüftor 21.11., act 608123 at rule 87580): refused by name instead (CD-10).*
                foreach ($screen->fieldsWithTypes($record->nodeId) as ['relation' => $feld, 'type' => $typ, 'addons' => $zusaetze]) {
                    $teile = $values[$feld->id] ?? null;

                    // ⚠️ *A calculated field is read-only (D-1022): the follow-up writes it anew after every write, so a value sent here was
                    // dropped again — silently, or with «There is no record …» when the part it had just created was removed under the save
                    // (Set-Stückpreise 03.12., «Wert je Stück» at a lot). Refused by name before anything is written (CD-10).*
                    if (array_key_exists($feld->id, $values) && in_array(\Taxmod\Core\Addon\CalculationStep::NAME, $zusaetze, true)) {
                        throw new \InvalidArgumentException(sprintf('«%s» is calculated (D-1022) and read-only: every write calculates it anew from its steps. Write the field its steps read instead.', $feld->name));
                    }

                    if ($typ === null && $feld->kind === RelationKind::Composition && is_array($teile) && ! isset($teile['values'])
                        && array_filter($teile, static fn (mixed $teil): bool => ! is_array($teil)) !== []) {
                        throw new \InvalidArgumentException(sprintf('«%s» holds parts: write each as {part key: {inner field: value}} — "0" the part held there, any other key a new part; to hang an existing part onto this record use move_part.', $feld->name));
                    }

                    if (($typ !== null || $feld->kind === RelationKind::Aggregation) && $feld->kind !== RelationKind::Setting && is_array($teile) && ! isset($teile['values'])) {
                        $values[$feld->id] = $this->asValueList($feld, $typ, $teile, $recordId);
                    }

                    // 22.12. (act 890385, a set's content row): the material of a part sent as ["141472"] at a field taking one went
                    // to the parts path inside the part and was dropped — no «altered», no refusal, though the field is 1..1. A part's
                    // own fields take the same forms as the record's (CD-10).
                    if ($typ === null && $feld->kind === RelationKind::Composition && is_array($teile) && ! isset($teile['values'])) {
                        foreach ($teile as $schluessel => $innen) {
                            if (is_array($innen)) {
                                $values[$feld->id][$schluessel] = $this->partValueLists($feld->toNodeId, $innen, $recordId);
                            }
                        }
                    }
                }

                $values   = $this->intoHeldParts($recordId, $record->nodeId, $values);
                $own      = isset($change['own_value']) ? (string) $change['own_value'] : null;
                $locale   = sanitize_text_field((string) ($change['locale'] ?? ''));

                // ⚠️ *`wp_slash()`, weil {@see NodesScreen::writeRecord()} Eingaben in der Form von `$_POST` liest.*
                $screen->writeRecord(
                    $record->nodeId,
                    $recordId,
                    wp_slash($values),
                    isset($change['record_type']) ? RecordType::from((string) $change['record_type']) : null,
                    $own === null ? null : wp_slash($own),
                    $locale === '' ? SettingsScreen::neutralLocale() : $locale
                );

                $this->noteAltered($recordId, $record->nodeId, $values);
                array_push($this->unwritten, ...$screen->takeUnwritten());

                return $recordId;

            case 'make_variants':
                // D-1482: «Als Varianten zusammenfassen» — refused with field and records named where they differ outside «Je Variante».
                return $screen->makeVariants(array_map(fn (mixed $one): int => $this->resolve($one, $refs, 'records'), is_array($change['records'] ?? null) ? $change['records'] : []));

            case 'join_variants':
                // D-1765: free records join an existing variant group — the logistics' «Zu Variantengruppe».
                return $screen->joinVariants($at('into'), array_map(fn (mixed $one): int => $this->resolve($one, $refs, 'records'), is_array($change['records'] ?? null) ? $change['records'] : []));

            case 'release_variants':
                // D-1765: the way back — the variants stand free again; the parent stays.
                $this->released = $screen->releaseVariants(array_map(fn (mixed $one): int => $this->resolve($one, $refs, 'records'), is_array($change['records'] ?? null) ? $change['records'] : []));

                return null;

            case 'make_group':
                // D-1794 «Zu Variantengruppe zusammenfassen»: a node of its own whose presets live — data the logistics may write.
                if ($name === '') {
                    throw new \InvalidArgumentException('make_group needs a name.');
                }

                $group = $screen->createChild($name, $this->node($at('parent'))->id, null)->id;
                $screen->setSetting($group, Persistence\LivePresetReads::SWITCH, '1', null);

                if (is_array($change['presets'] ?? null) && $change['presets'] !== []) {
                    $this->applyOne(['op' => 'create_record', 'node' => $group, 'record_type' => RecordType::Default->value, 'values' => $change['presets']], $refs);
                }

                return $group;

            case 'dissolve_group':
                // D-1794 «Gruppe auflösen»: only an emptied variant group goes, to the trash — never a node with records or below it.
                $group = $this->node($at('node'));
                $own   = ModelDoor::shared()->ownPropertiesOf([$group->id], Persistence\LivePresetReads::SWITCH);

                if (($own[$group->id] ?? false) !== true) {
                    throw new \InvalidArgumentException("Node {$group->id} is no variant group: its own «Vorbelegung lebend» is off.");
                }

                if ((new Persistence\WpdbNodeRepository())->childrenOf($group) !== [] || (new ModelDoor())->userRecordsOf($group->id) !== []) {
                    throw new \InvalidArgumentException("Variant group {$group->id} still holds records or nodes; move them out first.");
                }

                return $editor->moveToTrash($group->id)->id;

            case 'add_variant':
                // D-1482: «Variante anlegen» at a record; its own values in the same act.
                $variant = $screen->addVariant($at('record'));

                if (is_array($change['values'] ?? null) && $change['values'] !== []) {
                    $this->applyOne(['op' => 'set_values', 'record' => $variant, 'values' => $change['values']], $refs);
                }

                return $variant;

            case 'merge_record':
                // D-1480: a post block naming from would show nothing afterwards — refused with the post ids, never rewritten.
                $from  = $at('from');
                $posts = [];

                foreach ($this->blockUsage()['rows'] as $row) {
                    if ((int) $row['record'] === $from || in_array($from, array_map('intval', explode(',', (string) $row['records'])), true)) {
                        $posts[(int) $row['post']] = true;
                    }
                }

                if ($posts !== []) {
                    throw new \InvalidArgumentException(sprintf('#%d is named by a taxmod/record block in post %s — change the block first.', $from, implode(', ', array_keys($posts))));
                }

                $this->merged = $screen->mergeRecords($from, $at('into'));

                return $at('into');

            case 'remove_record':
                $recordId = $at('record');
                $screen->entries()->removeRecord($recordId);

                return $recordId;

            case 'undo_act':
                return \Taxmod\WordPress\Persistence\Restore::act((int) ($change['act'] ?? 0), ($this->changelog)(), $this->onlyRecords)['undone_by'];

            case 'move_part':
                // ⚠️ *D-1098, his word «f2 wecheln erlauben»: the part is re-hung, not created anew — its id and every reference to it stay.*
                $partId = $at('part');
                $screen->entries()->movePart($partId, $at('to'), $at('field'));

                return $partId;

            case 'reorder_values':
                $recordId = $at('record');
                $screen->entries()->reorderValues($recordId, $at('field'), array_map('intval', (array) ($change['order'] ?? [])));

                return $recordId;

            case 'duplicate_record':
                // ⚠️ *D-1135, his word «die meisten objekt in tax sollten kopierbarsein»: the same copy as the record's button (D-1012)
                // — every value, an own copy of each part; the id answers «ref», so the list can change the copy in the same act.*
                return $screen->entries()->duplicate($at('record'))->id;

            case 'set_kind':
                // ⚠️ *D-1097: «Positionen» become compositions without moving a value — both kinds store alike (D-587). Only the two
                // kinds a person can choose; «setting» is not one (D-715).*
                $kind = RelationKind::tryFrom((string) ($change['kind'] ?? ''));

                if ($kind !== RelationKind::Aggregation && $kind !== RelationKind::Composition) {
                    throw new \InvalidArgumentException('set_kind needs kind aggregation or composition.');
                }

                return $editor->setKind($at('node'), $at('field'), $kind)->id;

            case 'move_record':
                // ⚠️ *Built to merge the two «Mikrocontroller» nodes: his choice on 2026-10-31, «Zusammenführen» (D-1057).*
                // D-1073: «anywhere» moves within the branch in one step, «drop» lets announced values fall.
                return $screen->moveRecordKeepingValues($at('record'), $this->node($at('node'))->id, ! empty($change['anywhere']), ! empty($change['drop']))->id;

            case 'set_list':
                // ⚠️ *Gebaut, weil die Feldwahl der Benchmarks sonst nur in der Maske zu setzen war (D-923, INF-068).*
                $nodeId  = $this->node($at('node'))->id;
                $members = array_map(fn (mixed $m): int => $this->resolve($m, $refs, 'members'), is_array($change['members'] ?? null) ? $change['members'] : []);

                $attribute = sanitize_key((string) ($change['attribute'] ?? ''));
                $screen->setListMembers($nodeId, $attribute, $members, isset($change['field']) ? $at('field') : null);

                // D-1391: a list that names derive from rewrites the names of every record at and below the node (D-1390 left them old).
                if (in_array($attribute, [\Taxmod\Core\Renderer\SummaryRenderer::FIELDS, \Taxmod\Core\Model\NodeClass\Category::RASTER_FELDER, \Taxmod\Core\Model\NodeClass\Category::MASS_FELDER], true)) {
                    $this->rewriteNamesUnder($screen, $this->node($nodeId));
                }

                return $nodeId;

            case 'set_setting':
                // ⚠️ *Gebaut, weil «name_as_link_text» und «with_label» an den Quellen sonst nur in der Maske zu setzen waren (D-999).*
                $nodeId = $this->node($at('node'))->id;

                // D-1552: a value naming a node or field made in the same act («@ref») is that id, as everywhere else in a change.
                $value = (string) ($change['value'] ?? '');
                $value = str_starts_with($value, '@') ? (string) $at('value') : $value;

                $screen->setSetting($nodeId, sanitize_key((string) ($change['attribute'] ?? '')), $value, isset($change['field']) ? $at('field') : null);

                return $nodeId;

            case 'hide_field':
                // D-1348: the eye of D-1144 for an agent — hiding an inherited field at a subgroup was only possible in the screen.
                $nodeId = $this->node($at('node'))->id;
                $field  = $at('field');
                $hidden = filter_var($change['hidden'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? throw new \InvalidArgumentException('hide_field needs hidden true or false.');
                $owned  = null;

                foreach ($editor->fieldsOf($nodeId) as $row) {
                    if ($row->id === $field) {
                        $owned = $row->fromNodeId === $nodeId;
                    }
                }

                if ($owned === null) {
                    throw new \InvalidArgumentException('hide_field: the node has no such field.');
                }

                if ($owned) {
                    $editor->hideField($nodeId, $field, $hidden);
                } elseif (! $screen->entries()->hideFieldAt($nodeId, $field, $hidden)) {
                    throw new \RuntimeException('hide_field: this model has no «hidden» setting at its root (D-1144), so a node cannot hide an inherited field.');
                }

                return $nodeId;

            case 'set_confidential':
                $nodeId       = $this->node($at('node'))->id;
                $field        = $at('field');
                $confidential = filter_var($change['confidential'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? throw new \InvalidArgumentException('set_confidential needs confidential true or false.');

                if (! in_array($field, array_map(static fn ($row): int => $row->id, $editor->fieldsOf($nodeId)), true)) {
                    throw new \InvalidArgumentException('set_confidential: the node has no such field.');
                }

                if (! $screen->entries()->confidentialAt($nodeId, $field, $confidential)) {
                    throw new \RuntimeException('set_confidential: this model has no «confidential» setting at its root (D-1578).');
                }

                \Taxmod\WordPress\Privacy\FieldSeal::forget();

                return $nodeId;

            case 'set_addons':
                // ⚠️ *Gebaut für die gerechneten Felder (D-1022): die Rechenschritte sind Zusatzfunktionen an der Kante, und die gab es
                // bisher nur in der Maske.*
                $nodeId = $this->node($at('node'))->id;
                $addons = [];

                foreach (is_array($change['addons'] ?? null) ? $change['addons'] : [] as $eintrag) {
                    $felder = $this->resolveValues(is_array($eintrag['fields'] ?? null) ? $eintrag['fields'] : [], $refs);
                    $addons[] = [
                        'name'   => sanitize_key((string) ($eintrag['name'] ?? '')),
                        'fields' => array_map(static fn (mixed $v): string => sanitize_text_field((string) $v), array_combine(array_map(static fn (mixed $k): string => sanitize_key((string) $k), array_keys($felder)), array_values($felder))),
                    ];
                }

                $screen->setAddons($nodeId, $addons, isset($change['field']) ? $at('field') : null);

                return $nodeId;

            case 'set_label':
                // ⚠️ *Gebaut für die Hilfe an den Bauformen: sein Wort am 2026-10-29, «die tht unterschiede kenne ich nicht … kannst das
                // mal anpassen so das man das beim auswählen sieht». Eine Beschriftung des Knotens wie in der Maske; leer entfernt sie.*
                $nodeId = $this->node($at('node'))->id;
                $role   = SeededRole::tryFrom((string) ($change['role'] ?? '')) ?? throw new \InvalidArgumentException('set_label needs a role.');
                // *D-1524: a field's own label — its help belongs to the use, not to the node it points at.*
                $feld   = isset($change['field']) ? $this->editor()->ownAttribute($nodeId, $at('field')) : null;
                // *Ohne Sprache die Standardsprache: die Hilfe fällt nur auf sie zurück, nie auf eine sprachneutrale Zeile (D-645).*
                $locale = (string) ($change['locale'] ?? '') === '' ? SettingsScreen::neutralLocale() : (string) $change['locale'];
                $label  = new Label($feld?->id ?? $nodeId, $feld === null ? IdentitySpace::Node : IdentitySpace::Relation, $role, Label::BASE_NUMBER, $locale, sanitize_textarea_field((string) ($change['text'] ?? '')));
                // *Über den Dienst, damit die Änderung im Änderungsbuch steht und sich zurücknehmen lässt (D-1010).*
                $labels = new \Taxmod\Core\Service\Labels(new WpdbLabelRepository(), SettingsScreen::neutralLocale(), ($this->changelog)());

                $label->text === '' ? $labels->forget($label) : $labels->put($label);

                return $feld?->id ?? $nodeId;
        }

        throw new \InvalidArgumentException('Unknown op.');
    }

    /**
     * Was über `write-data` kommt, darf nur Benutzersätze berühren — eine Einstellung ist ein Satz, aber Teil des Modells (D-936).
     *
     * @param array<string, mixed> $change
     * @param array<string, int>   $refs
     */
    private function refuseUnlessData(array $change, array $refs): void
    {
        $op = (string) ($change['op'] ?? '');

        if (! in_array($op, self::DATA_OPS, true)) {
            throw new \InvalidArgumentException("{$op} changes the model; only " . implode(', ', self::DATA_OPS) . ' are allowed here.');
        }

        if (isset($change['record_type']) && (string) $change['record_type'] !== RecordType::User->value) {
            throw new \InvalidArgumentException('Only user records can be written here.');
        }

        // *move_part touches two records, the part and its new head; both must be user records. undo_act checks its rows itself.*
        // *make_variants and merge_record name their records under their own keys; every one must be a user record (D-1482, D-1480).*
        $named = match (true) {
            in_array($op, ['create_record', 'undo_act', 'make_group', 'dissolve_group'], true) => [],
            $op === 'move_part'                               => [['part', $change['part'] ?? null], ['to', $change['to'] ?? null]],
            $op === 'merge_record'                            => [['from', $change['from'] ?? null], ['into', $change['into'] ?? null]],
            $op === 'join_variants'                           => [['into', $change['into'] ?? null], ...array_map(static fn (mixed $one): array => ['records', $one], is_array($change['records'] ?? null) ? $change['records'] : [])],
            in_array($op, ['make_variants', 'release_variants'], true) => array_map(static fn (mixed $one): array => ['records', $one], is_array($change['records'] ?? null) ? $change['records'] : []),
            default                                           => [['record', $change['record'] ?? null]],
        };

        foreach ($named as [$key, $one]) {
            $recordId = $this->resolve($one, $refs, $key);
            $record   = $this->screen()->entries()->find($recordId) ?? throw new \InvalidArgumentException("No record {$recordId}.");

            if ($record->recordType !== RecordType::User) {
                throw new \InvalidArgumentException("Record {$recordId} is a {$record->recordType->value} record; only user records can be written here.");
            }
        }
    }

    /**
     * Teil «0» heisst hier: der Teil, den der Satz an diesem Feld schon hält — sonst ein neuer.
     *
     * ⚠️ *Ein neuer Satz bekommt für jedes Pflichtfeld aus Teilen gleich einen leeren Teil (die Vorbelegung beim ersten Schreiben).
     * Die Maske zeigt dessen Id und schreibt hinein; ein Aufrufer von aussen kennt sie nicht. Ohne diese Abbildung stünde neben dem
     * leeren Teil ein zweiter, und die Zusammenfassung läse den leeren.*
     *
     * ⚠️ **An einem Feld mit höchstens einem Wert ist auch ein neuer Teil («neu») der gehaltene** — *gemessen am 2026-10-23: 41
     * Bauteile aus dem Reichelt-Wareneingang trugen an Toleranz, Widerstandswert und Leistung je zwei Teile, den leeren vorbelegten
     * und den geschriebenen, und ihre Bezeichnung las «#43780 · #43779 · 0207». Ein leerer gehaltener Teil wird gefüllt; hält er schon
     * Werte, wird abgelehnt, statt einen zweiten anzulegen.*
     *
     * @param array<int, mixed> $values
     * @return array<int, mixed>
     */
    private function intoHeldParts(int $recordId, int $nodeId, array $values): array
    {
        $entries  = $this->screen()->entries();
        $gehalten = [];

        foreach ($entries->valuesOf($recordId) as $zeile) {
            if ($zeile->value->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Record && $zeile->value->reference !== null) {
                $gehalten[$zeile->relationId] ??= $zeile->value->reference;
            }
        }

        $einzeln = [];

        foreach ($this->screen()->fieldsWithTypes($nodeId) as ['relation' => $r]) {
            if (! $r->multiplicity->allowsMany()) {
                $einzeln[$r->id] = $r->name;
            }
        }

        foreach ($values as $kante => $teile) {
            if (! is_array($teile) || isset($teile['values']) || ! isset($gehalten[$kante])) {
                continue;
            }

            if (array_key_exists(0, $teile)) {
                $teile[$gehalten[$kante]] = $teile[0];
                unset($teile[0]);
            }

            if (isset($einzeln[$kante])) {
                foreach (array_keys($teile) as $schluessel) {
                    if (is_int($schluessel) || ctype_digit((string) $schluessel)) {
                        continue;
                    }

                    $leer = true;

                    foreach ($entries->valuesOf($gehalten[$kante]) as $zeile) {
                        $leer = $leer && $zeile->value->isNothing();
                    }

                    if (! $leer) {
                        throw new \InvalidArgumentException(sprintf('«%s» takes one part and record %d already holds part %d with values; write it with part key "0" instead of "%s".', $einzeln[$kante], $recordId, $gehalten[$kante], $schluessel));
                    }

                    $teile[$gehalten[$kante]] = $teile[$schluessel];
                    unset($teile[$schluessel]);
                }
            }

            $values[$kante] = $teile;
        }

        return $values;
    }

    /**
     * Ein Wert «@ref» wird die Id des früher Angelegten — so zeigt eine Position auf ein Bauteil aus derselben Liste.
     *
     * @param array<string, int> $refs
     */
    /**
     * A list sent to a field holding values, not parts: its rows for a field taking several, its one entry for a field taking one.
     *
     * ⚠️ *e2e 04.12. (eBay-Angebote): {feld: ["Text4"]} and {feld: {"0": "Text5"}} at a text field went to the parts path, which skips
     * what is no part — «applied», nothing written. Anything that is not such a list is refused naming field, record and form (CD-10).*
     *
     * @param  array<array-key, mixed> $liste
     * @return string|array{values: list<string>}
     */
    private function asValueList(\Taxmod\Core\Model\Relation $feld, ?SimpleType $typ, array $liste, int $recordId): string|array
    {
        $mehrere = $feld->multiplicity->allowsMany();
        $form    = $mehrere ? 'text, a list of texts or {values: [text, ...]}' : 'text, or a list of exactly one text';
        $flach   = array_filter(array_keys($liste), static fn (int|string $k): bool => ! is_int($k) && ! ctype_digit($k)) === []
            && array_filter($liste, static fn (mixed $w): bool => ! is_scalar($w) && $w !== null) === [];

        if (! $flach) {
            if ($typ === null) {
                return $liste;
            }

            throw new \InvalidArgumentException(sprintf('«%s» (field %d) of record %d holds a value, not parts: write it as %s.', $feld->name, $feld->id, $recordId, $form));
        }

        $zeilen = array_map(static fn (mixed $w): string => (string) $w, array_values($liste));

        if ($mehrere) {
            return ['values' => $zeilen];
        }

        if (count($zeilen) > 1) {
            throw new \InvalidArgumentException(sprintf('«%s» (field %d) of record %d takes one value, %d were sent: write it as %s.', $feld->name, $feld->id, $recordId, count($zeilen), $form));
        }

        return $zeilen[0] ?? '';
    }

    /**
     * The inner values of one part, each list at a field holding values made its rows or its one entry, as at the record itself.
     *
     * @param  array<array-key, mixed> $innen
     * @return array<array-key, mixed>
     */
    private function partValueLists(int $partNode, array $innen, int $recordId): array
    {
        foreach ($this->screen()->fieldsWithTypes($partNode) as ['relation' => $feld, 'type' => $typ]) {
            $wert = $innen[$feld->id] ?? null;

            if (($typ !== null || $feld->kind === RelationKind::Aggregation) && $feld->kind !== RelationKind::Setting && is_array($wert) && ! isset($wert['values'])) {
                $innen[$feld->id] = $this->asValueList($feld, $typ, $wert, $recordId);
            }
        }

        return $innen;
    }

    private function resolveValues(mixed $wert, array $refs): mixed
    {
        if (is_array($wert)) {
            $aus = [];

            // ⚠️ *Auch die Schlüssel: in einem Teil heisst das innere Feld «@betrag», wenn es in derselben Liste angelegt wurde.
            // Bis 0.1.11 blieb es stehen, und der Teil wurde leer angelegt.*
            foreach ($wert as $schluessel => $inner) {
                $schluessel       = is_string($schluessel) && preg_match('/^@[A-Za-z0-9_-]+$/', $schluessel) === 1 ? $this->resolve($schluessel, $refs, 'values') : $schluessel;
                $aus[$schluessel] = $this->resolveValues($inner, $refs);
            }

            return $aus;
        }

        return is_string($wert) && preg_match('/^@[A-Za-z0-9_-]+$/', $wert) === 1 ? (string) $this->resolve($wert, $refs, 'values') : $wert;
    }

    /** @param array<string, int> $refs */
    private function resolve(mixed $given, array $refs, string $key): int
    {
        if (is_string($given) && str_starts_with($given, '@')) {
            return $refs[substr($given, 1)] ?? throw new \InvalidArgumentException("Unknown reference {$given} in {$key}.");
        }

        $id = is_numeric($given) ? (int) $given : 0;

        if ($id <= 0) {
            throw new \InvalidArgumentException("{$key} is missing.");
        }

        return $id;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{environment: array<string, string|bool|int>, pages: array<string, array<string, int|string>>, calls: list<array<string, int|string|bool>>} times as the site's clock says them
     */
    private function pageTimes(array $input): array
    {
        global $wpdb;

        $entries = Admin\PageTimesLog::entries();
        $page    = (string) ($input['page'] ?? '');
        $calls   = $page === '' ? $entries : array_values(array_filter($entries, static fn (array $e): bool => ($e['p'] ?? '') === $page));
        $limit   = max(0, min(\Taxmod\Core\Service\PageTimes::KEEP, (int) ($input['limit'] ?? 50)));

        return [
            'environment' => [
                'modeller' => Plugin::VERSION,
                'php'      => PHP_VERSION,
                'opcache'  => Admin\PageTimesLog::opcacheOfPages(),
                'opcache_here' => Admin\PageTimesLog::opcache(),
                'database' => (string) $wpdb->db_version(),
                'kept'     => count($entries),
                'db_round_trip_us' => Persistence\Query::roundTripMicroseconds(),
            ],
            'pages'       => array_map(
                static fn (array $took): array => ['last' => (string) wp_date('Y-m-d H:i:s', (int) $took['last'])] + $took,
                \Taxmod\Core\Service\PageTimes::summary($entries)
            ),
            'calls'       => $limit === 0 ? [] : array_map(static fn (array $e): array => [
                'at'      => (string) wp_date('Y-m-d H:i:s', (int) ($e['t'] ?? 0)),
                'page'    => (string) ($e['p'] ?? ''),
                'ms'      => (int) ($e['ms'] ?? 0),
                'queries' => (int) ($e['q'] ?? 0),
                'mb'      => (int) ($e['mb'] ?? 0),
                'opcache' => (int) ($e['o'] ?? 0) === 1,
                'loaded_ms' => (int) ($e['b'] ?? 0),
                'drawn_ms'  => (int) ($e['r'] ?? 0),
                'http_ms'   => (int) ($e['h'] ?? 0),
                'db_ms'     => (int) ($e['d'] ?? 0),
                'stream_ms' => (int) ($e['s'] ?? 0),
                'switches'  => (string) ($e['a'] ?? ''),
            ], array_reverse(array_slice($calls, -$limit))),
            // D-1692: the pages whose median of the last seven days breaks its target, as the stock cockpit shows them.
            'slow'        => Admin\PageTimesLog::slowPages(),
            // D-1644, S0: the heavy calls with where their time and memory went.
            'heavy'       => array_map(static fn (array $e): array => [
                'at'         => (string) wp_date('Y-m-d H:i:s', (int) ($e['t'] ?? 0)),
                'page'       => (string) ($e['p'] ?? ''),
                'ms'         => (int) ($e['ms'] ?? 0),
                'queries'    => (int) ($e['q'] ?? 0),
                'mb'         => (int) ($e['mb'] ?? 0),
                'streamed'   => (array) ($e['x'] ?? []),
                'statements' => (array) ($e['f'] ?? []),
            ], array_reverse(array_slice(array_values(array_filter(Admin\PageTimesLog::details(), static fn (array $e): bool => $page === '' || ($e['p'] ?? '') === $page)), -max(1, min(Admin\PageTimesLog::DETAIL_KEEP, $limit))))),
        ];
    }

    /**
     * D-1482, Nachtrag 2: the preview of one record, measured inside the read memory as the page draws it.
     *
     * @param array<string, mixed> $input
     * @return array{node: int, record: int, total_ms: int, total_queries: int, mb: int, steps: list<array<string, int|string>>, fields: list<array<string, int|string>>}
     */
    private function previewTimes(array $input): array
    {
        $node   = $this->node((int) ($input['node'] ?? 0));
        $record = (int) ($input['record'] ?? 0);
        $screen = ($this->screen)();

        if (! in_array($record, array_map(static fn (\Taxmod\Core\Model\NodeRecord $one): int => $one->id, $screen->entries()->recordsOf($node->id)), true)) {
            throw new \InvalidArgumentException("Record {$record} is not a record of node {$node->id}.");
        }

        $start   = hrtime(true);
        $queries = Persistence\Query::asked();
        $took    = Persistence\Query::remembering(static fn (): array => $screen->previewTimes($node, $record));

        return [
            'node'          => $node->id,
            'record'        => $record,
            'total_ms'      => (int) round((hrtime(true) - $start) / 1e6),
            'total_queries' => Persistence\Query::asked() - $queries,
            'mb'            => (int) round(memory_get_peak_usage(true) / 1048576),
        ] + $took;
    }

    private function node(int $id): Node
    {
        return $this->editor()->find($id) ?? throw new \InvalidArgumentException("No node {$id}.");
    }

    /** @return class-string<\Taxmod\Core\Model\NodeClass\NodeClass>|null */
    private function nodeClass(string $given): ?string
    {
        if ($given === '') {
            return null;
        }

        foreach (Contracts::all() as $klasse) {
            if ($klasse === $given || substr(strrchr('\\' . $klasse, '\\'), 1) === $given) {
                return $klasse;
            }
        }

        throw new \InvalidArgumentException("Unknown class {$given}.");
    }

    /** @return array<string, string> op => what it takes and refuses */
    private function help(string $op): array
    {
        if ($op === '') {
            return self::OP_HELP;
        }

        return [$op => self::OP_HELP[$op] ?? throw new \InvalidArgumentException(sprintf('No op %s.', $op))];
    }

    /** @return array<string, mixed> */
    private function nodeRow(Node $node): array
    {
        return [
            'id'     => $node->id,
            'name'   => $node->name,
            'parent' => $node->parentNodeId,
            'class'  => substr(strrchr('\\' . $node->klasse, '\\'), 1),
            'hidden' => $node->hide,
        ];
    }

    private ?NodesScreen $screenOnce = null;

    private ?ModelEditor $editorOnce = null;

    /** Einmal je Anfrage gebaut — die Maske trägt Zeichenlauf und Nachlauf, die nicht je Änderung neu entstehen sollen. */
    private function screen(): NodesScreen
    {
        return $this->screenOnce ??= ($this->screen)();
    }

    private function editor(): ModelEditor
    {
        return $this->editorOnce ??= ($this->editor)();
    }

    private function framework(): SeededFrameworkNodes
    {
        return ($this->framework)();
    }
}
