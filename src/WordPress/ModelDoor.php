<?php declare(strict_types=1);

namespace Taxmod\WordPress;

use Taxmod\Core\Addon\VariantAddon;
use Taxmod\Core\Addon\VariantOfAddon;
use Taxmod\Core\Exception\ModelDoorRefused;
use Taxmod\Core\Model\RecordType;
use Taxmod\Core\Model\Setting\InheritedSettingValues;
use Taxmod\Core\Model\Setting\NodeProperties;
use Taxmod\Core\Model\Variants;
use Taxmod\Core\Rules\RuleBook;
use Taxmod\WordPress\Persistence\WpdbRecordRepository;

/**
 * The one door a module has into the model (D-1186): reads through `taxmod/read-node` and `taxmod/read-tree`, writes
 * through `taxmod/write-data` (D-936), and the few reads no ability offers through the modeller's own record repository —
 * so no module touches the persistence classes or copies this door.
 *
 * A door reads a node at most once (CD-7) and forgets it when the request writes, on whichever path — the request's write
 * count says so ({@see self::shared()}, D-1644). That is why one door can serve every module of a request.
 *
 * ```mermaid
 * flowchart LR
 *   Lager & Fertigung --> D[ModelDoor] -->|read-node · read-tree · write-data| A[Abilities]
 *   D -->|byIds · ofNodes · valuesOfMany · recordsMatching| R[WpdbRecordRepository]
 * ```
 *
 * @see docs/gestaltung-und-architektur.md R1, R2
 */
final class ModelDoor
{
    /** From how many records {@see self::firstValuesOf()} keeps its answer between requests. */
    public const KEPT_FROM = 200;

    /** @var (\Closure(): \Taxmod\Core\Repository\Changelog)|null the modeller's one changelog, handed in at boot (D-1419) */
    private static ?\Closure $changelog = null;

    /** @var array<string, array<int, array<int, list<string>>>> node id → its records as read (D-1489) */
    private array $read = [];

    /** @var array<string, array<string, mixed>> node| → the answer of `read-node` without records: the fields of the node */
    private array $narrow = [];

    /** @var array<int, array{number: string, prefix: int, unit: int}|null> D-1656: unit-value parts as read, kept like {@see self::$read} */
    private array $parts = [];

    /** @var array<string, mixed> D-1656: what the shape of the model answers — the unit-value fields, which fields hold unit values */
    private array $shapeAnswers = [];

    /** The one door of this request (D-1644, S1); null until somebody asks for it. */
    private static ?self $shared = null;

    /** The request's write count when this door last read — another count means somebody wrote, and no record read is kept. */
    private int $readAt = -1;

    /**
     * The count of writes to the model's shape (nodes, fields, labels, settings) when this door last read its fields and trees.
     * ⚠️ *Prüftor 02.12. (D-1644 S1): a booking of 76 lots wrote records 76 times, and each write made the shared door read the
     * fields of its nodes again — CD-7 broke in the stock's checks. A record write does not change a field.*
     */
    private int $shapeAt = -1;

    /**
     * The door every module reads through in this request (D-1644, S1) — so a node is streamed once and held once, whichever
     * module asks. 626 statements and 128 MB on one order page (30.11.): stock, manufacturing and sales each read the same nodes
     * through their own door and kept their own copy.
     *
     * ⚠️ *A shared memory goes stale where a door's own did not — a write through `taxmod/apply` or a modeller screen passes by
     * this door. So it is not trusted across a write: every read first compares the request's count of writes into the
     * modeller's tables ({@see Persistence\Query::modelWrites()}), which sees every such statement, whoever sends it.*
     *
     * ```mermaid
     * flowchart LR
     *   L[Lager] & F[Fertigung] & V[Verkauf] --> S["ModelDoor::shared()"]
     *   S -->|"write count unchanged"| M["what it read"]
     *   S -->|"write count moved"| R["read again"]
     * ```
     */
    public static function shared(): self
    {
        return self::$shared ??= new self();
    }

    /**
     * How often this request wrote into the model so far, on any path (D-1644, S1) — what a module compares before it trusts
     * something it worked out from earlier reads (a stock ledger, a cached service).
     */
    public static function writes(): int
    {
        return Persistence\Query::modelWrites();
    }

    /** The records of a node as a table (D-1644, S1) — what each module built from {@see self::records()} for itself. */
    public function table(int $node): \Taxmod\Core\Model\RecordTable
    {
        return new \Taxmod\Core\Model\RecordTable($this->records($node));
    }

    /**
     * Only these records as a table, in one query (D-1644, S1) — for a few records of a node too large to read whole.
     *
     * @param list<int> $records
     */
    public function tableOf(array $records): \Taxmod\Core\Model\RecordTable
    {
        return new \Taxmod\Core\Model\RecordTable($records === [] ? [] : $this->valuesOf($records));
    }

    /** Forgets what was read when the request wrote since — by this door or by any other path. */
    private function fresh(): void
    {
        $now = Persistence\Query::modelWrites();

        if ($now !== $this->readAt) {
            $this->read   = [];
            $this->parts  = [];
            $this->readAt = $now;
        }

        $shape = Persistence\Query::modelShapeWrites();

        if ($shape !== $this->shapeAt) {
            $this->narrow       = [];
            $this->shapeAnswers = [];
            $this->trees   = [];
            $this->shapeAt = $shape;
        }
    }

    /** @var array<string, array<string, mixed>> root|depth → the answer of `read-tree` */
    private array $trees = [];

    /**
     * The records of a node with their raw values — a variant with the values it shows (D-1208).
     *
     * Folded straight from the value rows (D-1489): the answer of `read-node` for a node with thousands of records cost some
     * 1600 bytes a value while it was built, and the door kept it beside its own result.
     *
     * @return array<int, array<int, list<string>>> record id → relation id → values
     */
    public function records(int $node): array
    {
        $this->fresh();

        // D-1744, Stefan 12.12. (card «Tabellen-Cache je Knoten»): a large node's rows from its snapshot while nothing was written.
        return $this->read[$node] ??= $this->shown(
            Persistence\NodeSnapshots::remember(
                $node,
                static fn (): array => (new WpdbRecordRepository())->rawValuesOfNode($node),
                static fn (array $records): array => (new WpdbRecordRepository())->rawValuesOfRecords($node, $records),
            ),
            $this->addonsAt($node)
        );
    }

    /** @return array<int, list<string>> relation id → the names of the add-ons on that field */
    private function addonsAt(int $node): array
    {
        $addons = [];

        foreach ($this->fieldList($node) as $field) {
            $addons[(int) $field['relation_id']] = array_map('strval', (array) ($field['addons'] ?? []));
        }

        return $addons;
    }

    /**
     * The fields of a node without its records, asked once.
     *
     * @return list<array<string, mixed>> `mixed`: a field as `read-node` lists it
     */
    private function fieldList(int $node): array
    {
        $this->fresh();

        return ($this->narrow[$node . '|'] ??= $this->execute('taxmod/read-node', ['node' => $node, 'records' => false, 'used_by' => false]))['fields'] ?? [];
    }

    /**
     * The fields of a node as the modeller lists them, inherited ones included — from the same read as its records.
     *
     * @return array<int, array{name: string, target: int, type: string|null, kind: string, multiplicity: string, addons: list<string>, records: bool, declared: int, composed: bool}> relation id → field
     */
    public function fields(int $node): array
    {
        $out = [];

        foreach ($this->fieldList($node) as $field) {
            $out[(int) $field['relation_id']] = [
                'name'         => (string) ($field['name'] ?? ''),
                'target'       => (int) ($field['target'] ?? 0),
                'type'         => isset($field['type']) ? (string) $field['type'] : null,
                'kind'         => (string) ($field['kind'] ?? ''),
                'multiplicity' => (string) ($field['multiplicity'] ?? ''),
                'addons'       => array_map('strval', (array) ($field['addons'] ?? [])),
                // D-1487: whether its value is a record — «Modell» says `node_ref` and holds records.
                'records'      => ! empty($field['records']),
                // Stefan 09.12. (Bestellungskopf): the node the field is declared at — a module tells its own fields from inherited ones.
                'declared'     => (int) ($field['declared_at'] ?? 0),
                // F37 (Stefan 18.12.: «Namensregel gewinnt»): whether the field is composed at this node (D-888) — a module then asks for
                // no value of it, which the modeller would overwrite in the same act.
                'composed'     => ! empty($field['composed_of']),
            ];
        }

        return $out;
    }

    /**
     * D-1284: the node a field points to, read by the field's own id — a module names a field, not the node beneath it (one
     * query, no node read). 0 when the field is unknown.
     */
    public function targetOf(int $relation): int
    {
        return (new Persistence\WpdbRelationRepository())->byId($relation)?->toNodeId ?? 0;
    }

    /**
     * The node each of these fields points to, in one query (CD-7) — e.g. Lager's stale roles: a field role whose field is gone has
     * no entry. 0 and unknown ids are left out.
     *
     * @param list<int> $relations
     * @return array<int, int> relation id → node id
     */
    public function targetsOf(array $relations): array
    {
        $ids = array_values(array_filter(array_map('intval', $relations), static fn (int $id): bool => $id > 0));
        $out = [];

        foreach ($ids === [] ? [] : (new Persistence\WpdbRelationRepository())->byIds($ids) as $id => $relation) {
            $out[(int) $id] = (int) $relation->toNodeId;
        }

        return $out;
    }

    /**
     * D-1762 (Fertigung, Bestück-Reihenfolge nach Höhe): every field that points at this node — e.g. each «Höhe» of the Feldkatalog
     * element, wherever it is used. One query, whatever the number of owners (CD-7); setting edges are left out.
     *
     * @return list<int> relation ids
     */
    public function fieldsPointingAt(int $node): array
    {
        $out = [];

        foreach ($node > 0 ? (new Persistence\WpdbRelationRepository())->fieldRelationsTo([$node]) : [] as $relation) {
            if ($relation->kind !== \Taxmod\Core\Model\RelationKind::Setting) {
                $out[] = (int) $relation->id;
            }
        }

        return $out;
    }

    /**
     * The records among these that still need a review: created with their name only, not yet saved in the full form (D-1255).
     *
     * @param list<int> $records
     * @return list<int>
     */
    public function needingReview(array $records): array
    {
        return Persistence\RecordReviews::among($records);
    }

    /**
     * Mark records a module created with only what it could derive as «Review needed» (D-1255); saving them once in the full form
     * clears the mark. Needs the capability to write data.
     *
     * @param list<int> $records
     */
    public function markForReview(array $records): void
    {
        if (! current_user_can(Rights::WRITE_DATA)) {
            throw ModelDoorRefused::because('Not allowed to mark records for review.');
        }

        foreach (array_unique(array_map('intval', $records)) as $record) {
            Persistence\RecordReviews::mark($record);
        }
    }

    /**
     * The group properties modules have declared (D-1259): a label alone is a yes/no, `['label' => …, 'type' => 'id']` holds an id.
     *
     * @return array<string, array{label: string, type: string}>
     */
    public static function properties(): array
    {
        $out = [];

        foreach ((array) apply_filters(Plugin::NODE_PROPERTIES_FILTER, []) as $key => $declared) {
            $key   = sanitize_key((string) $key);
            $label = is_array($declared) ? (string) ($declared['label'] ?? '') : (string) $declared;
            $type  = is_array($declared) && in_array($declared['type'] ?? '', [NodeProperties::ID, NodeProperties::NUMBER], true) ? (string) $declared['type'] : NodeProperties::YES_NO;

            if ($key !== '' && $label !== '') {
                $out[$key] = ['label' => $label, 'type' => $type];
            }
        }

        return $out;
    }

    /** The declared properties as the core knows them: key → type. */
    public static function propertyTypes(): NodeProperties
    {
        return new NodeProperties(array_map(static fn (array $p): string => $p['type'], self::properties()));
    }

    /**
     * The roles of this site (D-1394): which node, field or value a module means by `board_revision`, `revision_layers` …
     * A module names roles, never ids; a role not set throws `RoleMissing`.
     */
    public static function roles(): \Taxmod\Core\Role\RoleMap
    {
        return Roles::current();
    }

    /**
     * Take a module's own role table into the shared one (D-1394), once per module release while it moves over. Nothing set
     * is overwritten; a role set to another id comes back as a conflict.
     *
     * @param array<string, mixed> $roles {nodes: {name: id}, fields: {…}, values: {…}}
     * @return list<array{group: string, key: string, stored: int, offered: int}>
     */
    public static function adoptRoles(array $roles): array
    {
        return Roles::adopt($roles);
    }

    /**
     * The required roles modules declared over `taxmod_roles` that this site has not set.
     *
     * @return list<array{module: string, group: string, key: string}>
     */
    public static function missingRoles(): array
    {
        return Roles::missing();
    }

    /**
     * Whether a group property holds at each of these nodes — its own value or the nearest ancestor's, null where none says (D-1259).
     * Two queries for any number of nodes (CD-7).
     *
     * @param list<int> $nodes
     * @return array<int, bool|int|null> node id → value: a yes/no as bool, an id as int
     */
    public function propertiesOf(array $nodes, string $key): array
    {
        $found = (new Persistence\WpdbNodeRepository())->byIds(array_values(array_unique(array_map('intval', $nodes))));

        return self::propertyTypes()->inherited(array_values($found), (new Persistence\WpdbSettingsRepository())->valuesNamed($key), $key);
    }

    /**
     * The values these nodes carry themselves, without inheritance (D-1259) — a form shows «own» apart from «as above». One query.
     *
     * @param list<int> $nodes
     * @return array<int, bool|int> node id → own value; nodes without one are left out
     */
    public function ownPropertiesOf(array $nodes, string $key): array
    {
        return array_intersect_key(self::propertyTypes()->own((new Persistence\WpdbSettingsRepository())->valuesNamed($key), $key), array_flip(array_map('intval', $nodes)));
    }

    /**
     * The values of these setting edges at these nodes, as stored (ids for parts and choices, text otherwise) — with `$inherit` the
     * node's own, else the nearest ancestor's (D-1259), without it only the node's own. An empty list inherits; a list is taken
     * whole, never merged with the one above (the development module joins the levels itself). A relation that is no setting edge
     * is left out. At most five reads for any number of nodes (CD-7): edges, nodes, the settings records of every path, their
     * values and whether a group preset is live.
     *
     * @param list<int> $nodes
     * @param list<int> $relations setting edges
     * @return array<int, array<int, list<string>>> node id → relation id → values; every known node and every setting edge asked
     */
    public function settingValuesOf(array $nodes, array $relations, bool $inherit = true): array
    {
        $nodes     = array_values(array_unique(array_filter(array_map('intval', $nodes), static fn (int $id): bool => $id > 0)));
        $relations = array_values(array_unique(array_filter(array_map('intval', $relations), static fn (int $id): bool => $id > 0)));

        if ($nodes === [] || $relations === []) {
            return [];
        }

        $settingEdges = [];

        foreach ((new Persistence\WpdbRelationRepository())->byIds($relations) as $id => $relation) {
            if ($relation->isSetting()) {
                $settingEdges[] = (int) $id;
            }
        }

        if ($settingEdges === []) {
            return [];
        }

        $paths = [];

        foreach ((new Persistence\WpdbNodeRepository())->byIds($nodes) as $node) {
            $paths[$node->id] = $inherit ? [...$node->ancestorIds(), $node->id] : [$node->id];
        }

        $holderOf = [];

        foreach ((new WpdbRecordRepository())->ofNodes(array_values(array_unique(array_merge(...array_values($paths))))) as $node => $records) {
            foreach ($records as $record) {
                if ($record->recordType === RecordType::Settings && $record->relationId === 0) {
                    $holderOf[(int) $record->id] = (int) $node;
                }
            }
        }

        $wanted = array_flip($settingEdges);
        $own    = [];

        foreach ($this->rawValuesOf(array_keys($holderOf)) as $record => $values) {
            foreach (array_intersect_key($values, $wanted) as $relation => $list) {
                $own[$holderOf[$record]][$relation] = array_merge($own[$holderOf[$record]][$relation] ?? [], $list);
            }
        }

        return InheritedSettingValues::resolve($paths, $own, $settingEdges, $inherit);
    }

    /**
     * Set a group property at one node: a bool for a yes/no, an int for an id; null drops the node's own value so it inherits
     * again (D-1259). One act, undoable.
     */
    public function setProperty(int $node, string $key, bool|int|null $value): void
    {
        if (! isset(self::properties()[$key])) {
            throw ModelDoorRefused::because('No module declared the property ' . $key . '.');
        }

        $this->read = [];
        $this->narrow = [];
        $this->trees = [];
        $this->execute('taxmod/apply', ['changes' => [['op' => 'set_setting', 'node' => $node, 'attribute' => $key, 'value' => match (true) {
            $value === null => '',
            is_bool($value) => $value ? '1' : '0',
            default         => (string) $value,
        }]]]);
    }

    /**
     * Create a node below `$parent` with the parent's default child class (D-716) — a module's «+ new subgroup» (D-1331).
     * One act, undoable; the name is a label the person typed, never a value the module made up.
     */
    public function createChild(int $parent, string $name): int
    {
        $this->read = [];
        $this->narrow = [];
        $this->trees = [];
        $answer = $this->execute('taxmod/apply', ['changes' => [['op' => 'create_node', 'parent' => $parent, 'name' => $name]]]);
        $id     = (int) ($answer['applied'][0]['id'] ?? 0);

        return $id > 0 ? $id : throw ModelDoorRefused::because('The modeller created no node below ' . $parent . '.');
    }

    /**
     * D-1474: Stammdaten › Auswahllisten — the model's changes a module may ask for on a choice list, each one act through
     * `taxmod/apply`, so the person's capability for the modeller applies and the answer's change number takes it back.
     */
    public function renameNode(int $node, string $name): int
    {
        return $this->applied([['op' => 'rename_node', 'node' => $node, 'name' => $name]]);
    }

    /**
     * D-1666 Gesamtbaum (Design-Crawl 09.12.): the branches that hold data — the model, the compositions, the constants — id → name,
     * for a module's overview of the whole tree. The data types are the Feldkatalog's (D-1555).
     *
     * @return array<int, string>
     */
    public function dataBranches(): array
    {
        $this->fresh();

        // Revisionen-Seite 13.12. (4,95 s): asked once per node of every record dialog's tree — the roots do not move in a request.
        return $this->shapeAnswers['data-branches'] ??= $this->dataBranchesRead();
    }

    /** @return array<int, string> */
    private function dataBranchesRead(): array
    {
        $framework = new Persistence\SeededFrameworkNodes(new Persistence\WpdbNodeRepository(), new Persistence\WpdbRelationRepository(), new Persistence\WpdbChangelog(new SystemClock()));
        $out       = [];

        foreach ([\Taxmod\Core\Model\Branch::Model, \Taxmod\Core\Model\Branch::Compositions, \Taxmod\Core\Model\Branch::Constants] as $branch) {
            $node           = $framework->rootOf($branch);
            $out[$node->id] = $node->name;
        }

        return $out;
    }

    /** D-1666: the data branch ({@see dataBranches()}) a node lies in — the branch itself included; 0 for none. */
    public function branchOf(int $node): int
    {
        if ($node <= 0) {
            return 0;
        }

        $this->fresh();

        return $this->shapeAnswers['branch|' . $node] ??= $this->branchOfRead($node);
    }

    private function branchOfRead(int $node): int
    {
        $found = $node > 0 ? (new Persistence\WpdbNodeRepository())->find($node) : null;

        if ($found === null) {
            return 0;
        }

        $line = [...$found->ancestorIds(), $found->id];

        foreach (array_keys($this->dataBranches()) as $branch) {
            if (in_array($branch, $line, true)) {
                return $branch;
            }
        }

        return 0;
    }

    /** D-1474: the node every choice list hangs below (D-1474: «Konstanten», one category per module) — the framework says which. */
    public function constantsRoot(): int
    {
        $nodes = new Persistence\WpdbNodeRepository();

        return (new Persistence\SeededFrameworkNodes($nodes, new Persistence\WpdbRelationRepository(), new Persistence\WpdbChangelog(new SystemClock())))->rootOf(\Taxmod\Core\Model\Branch::Constants)->id;
    }

    /**
     * The Feldkatalog ([D-1555](../../docs/NewConcept/90-decision-log.md)): the branch «Data Types» and every composite data type
     * with what is below it, in tree order — each entry with its role and how many fields point at it. The Logistik page shows
     * this branch and keeps no copy. Three reads, whatever the size (`CD-7`): the tree, the composites, the fields.
     *
     * @return list<array{id: int, name: string, parent: int, depth: int, role: string, uses: int}>
     */
    public function catalogue(): array
    {
        if (! current_user_can(Rights::VIEW)) {
            return [];
        }

        $nodes     = new Persistence\WpdbNodeRepository();
        $relations = new Persistence\WpdbRelationRepository();
        $framework = new Persistence\SeededFrameworkNodes($nodes, $relations, new Persistence\WpdbChangelog(new SystemClock()));
        $katalog   = Persistence\CatalogueBase::catalogue(new Persistence\SeededTypeNodes($nodes, $framework));
        $typen     = $framework->rootOf(\Taxmod\Core\Model\Branch::DataTypes);
        $uses      = [];

        foreach ($relations->everyFieldRelation() as $relation) {
            if ($relation->kind !== \Taxmod\Core\Model\RelationKind::Setting) {
                $uses[$relation->toNodeId] = ($uses[$relation->toNodeId] ?? 0) + 1;
            }
        }

        $out = [];

        foreach ((new \Taxmod\Core\Service\Tree($nodes))->rowsUnder($framework->root(), [$framework->trash()->id], [], true, true) as $row) {
            $node = $row['node'];
            $role = $katalog->roleOf($node);

            if ($role === \Taxmod\Core\Model\CatalogueRole::Outside && ! $node->isDescendantOf($typen)) {
                continue;
            }

            $out[] = ['id' => $node->id, 'name' => $node->name, 'parent' => (int) $node->parentNodeId, 'depth' => $row['depth'], 'role' => $role->value, 'uses' => $uses[$node->id] ?? 0];
        }

        return $out;
    }

    /**
     * D-1755: whether «+» beside a select may add values to these choice lists — the list's own switch `extendable`; a list without one
     * is extendable (the default). Stammdaten › Auswahllisten shows it and switches it.
     *
     * @param  list<int>         $nodes
     * @return array<int, bool>
     */
    public function extendableLists(array $nodes): array
    {
        $out = array_fill_keys(array_map('intval', $nodes), true);

        foreach ((new Persistence\WpdbSettingsRepository())->valuesNamed(\Taxmod\Core\Model\NodeClass\Choice::EXTENDABLE) as $row) {
            if ($row->relationId === null && isset($out[(int) $row->nodeId])) {
                $out[(int) $row->nodeId] = $row->value->asBool() ?? true;
            }
        }

        return $out;
    }

    /** D-1755: switch «+» for a choice list on or off — one act, its change number takes it back. */
    public function setExtendable(int $node, bool $on): int
    {
        return $this->applied([['op' => 'set_setting', 'node' => $node, 'attribute' => \Taxmod\Core\Model\NodeClass\Choice::EXTENDABLE, 'value' => $on ? '1' : '0']]);
    }

    /** D-1458, D-1474: every choice of `$from` chooses `$into`, `$from` goes to the trash; the modeller's rules refuse with a reason. */
    public function mergeConstant(int $from, int $into): int
    {
        return $this->applied([['op' => 'merge_constant', 'from' => $from, 'into' => $into]]);
    }

    /** D-1474: a value nothing chooses into the trash; one still chosen is refused, naming how many choose it. */
    public function trashUnusedConstant(int $node): int
    {
        return $this->applied([['op' => 'trash_unused_constant', 'node' => $node]]);
    }

    /**
     * D-1771: the units as the Logistik page «Einheiten» keeps them — every quantity (Größe) under the base units with its
     * reference unit and its units, each with symbol, factor, offset and whether it takes a prefix; and the prefixes with their
     * factors. The nodes stay where D-1770 put them; the page shows them as one table. Three reads, whatever the size (CD-7):
     * the two trees, the settings of all their nodes, their symbols. `factorShown` is the factor as the converter chosen at the node
     * (or inherited from the prefixes or base units) reads it — «10²⁴» with `scientific`; without one, the factor itself.
     *
     * @return array{root: int, prefixRoot: int, prefixes: array<int, array{name: string, symbol: string, factor: string, factorShown: string}>,
     *               quantities: array<int, array{name: string, reference: int, units: array<int, array{name: string, symbol: string, factor: string, factorShown: string, offset: string, prefix: bool}>}>}
     */
    public function unitCatalogue(): array
    {
        $root       = (int) get_option(Persistence\UnitScaffold::NODE_OPTION_PREFIX . 'base_units', 0);
        $prefixRoot = (int) get_option(Persistence\UnitScaffold::NODE_OPTION_PREFIX . 'prefixes', 0);
        $out        = ['root' => $root, 'prefixRoot' => $prefixRoot, 'prefixes' => [], 'quantities' => []];

        if ($root === 0 || ! current_user_can(Rights::VIEW)) {
            return $out;
        }

        $baum    = $this->tree($root, 3);
        $praefix = $prefixRoot === 0 ? [] : $this->tree($prefixRoot, 1);
        $ids     = array_values(array_unique([...array_keys($baum), ...array_keys($praefix)]));
        $nodes   = (new Persistence\WpdbNodeRepository())->byIds($ids);
        $resolver = $this->resolver();
        $resolver->preload(array_values($nodes));
        $zeichen = $this->symbolsOf($ids);
        $wert    = static function (array $settings, string $name): string {
            return isset($settings[$name]) && $settings[$name]->fromOwnerId !== 0 ? (string) $settings[$name]->value->rawValue() : '';
        };
        // D-1784 (Stefan 16.12.): the factor reads as the converter chosen in the model says («10²⁴» with `scientific`) — never formatted by the page.
        $wandler = \Taxmod\Core\Converter\ShippedConverters::registry();
        // ⚠️ *A prefix is a Constant under the Choice «Prefixes», a unit a Unit under its Quantity: the class chain does not carry a
        // setting from one to the other, so the node's own converter wins and else the one of its parent — chosen once for all.*
        $gezeigt = static function (array $settings, string $faktor, array $vater = []) use ($wandler): string {
            $name = ($settings['converter'] ?? null)?->value->text;
            $name = $name === null || $name === '' ? ($vater['converter'] ?? null)?->value->text : $name;

            if ($faktor === '' || $name === null || $name === '' || ! $wandler->knows($name)
                || ! in_array(\Taxmod\Core\Model\SimpleType::Decimal, $wandler->byName($name)->handles(), true)) {
                return $faktor;
            }

            return $wandler->byName($name)->shown(\Taxmod\Core\Model\TypedValue::ofDecimal($faktor));
        };

        $praefixWurzel = isset($nodes[$prefixRoot]) ? $resolver->forNode($nodes[$prefixRoot]) : [];

        foreach ($praefix as $id => $row) {
            if ($id !== $prefixRoot && $row['parent'] === $prefixRoot && isset($nodes[$id])) {
                $einstellungen = $resolver->forNode($nodes[$id]);
                $faktor        = $wert($einstellungen, 'factor');
                $out['prefixes'][$id] = ['name' => $row['name'], 'symbol' => $zeichen[$id] ?? '', 'factor' => $faktor, 'factorShown' => $gezeigt($einstellungen, $faktor, $praefixWurzel)];
            }
        }

        foreach ($baum as $id => $row) {
            $node = $nodes[$id] ?? null;

            if ($node === null || $row['parent'] !== $root || $node->klasse !== \Taxmod\Core\Model\NodeClass\Quantity::class) {
                continue;
            }

            $out['quantities'][$id] = ['name' => $row['name'], 'reference' => (int) ($resolver->referenceAt($node, \Taxmod\Core\Model\NodeClass\Quantity::BEZUGSEINHEIT) ?? 0), 'units' => []];
        }

        foreach ($baum as $id => $row) {
            $node = $nodes[$id] ?? null;

            if ($node === null || ! isset($out['quantities'][$row['parent']]) || $node->klasse !== \Taxmod\Core\Model\NodeClass\Unit::class) {
                continue;
            }

            $settings = $resolver->forNode($node);
            $out['quantities'][$row['parent']]['units'][$id] = [
                'name'   => $row['name'],
                'symbol' => $zeichen[$id] ?? '',
                'factor' => $wert($settings, 'factor'),
                'factorShown' => $gezeigt($settings, $wert($settings, 'factor'), isset($nodes[$row['parent']]) ? $resolver->forNode($nodes[$row['parent']]) : []),
                'offset' => $wert($settings, 'offset'),
                'prefix' => ($settings['mit_praefix'] ?? null)?->value->asBool() === true,
            ];
        }

        return $out;
    }

    /**
     * D-1771: one change of the page «Einheiten» as one act of the modeller; its number takes it back ({@see undoModel()}). Only
     * these ops, and only on the quantities, units and prefixes of {@see unitCatalogue()} — the page cannot reach any other node:
     * create_node (a quantity under the base units, a unit under a quantity, a prefix under the prefixes), rename_node, move_node (a
     * unit to another quantity), set_label (symbol), set_setting (umrechnung, factor, offset, mit_praefix, bezugseinheit).
     *
     * @param list<array<string, mixed>> $changes
     */
    public function keepUnits(array $changes): int
    {
        $katalog = $this->unitCatalogue();
        $root    = $katalog['root'];
        $praefix = $katalog['prefixRoot'];
        $mengen  = $katalog['quantities'];
        $einheit = [];

        foreach ($mengen as $menge) {
            $einheit += array_fill_keys(array_keys($menge['units']), true);
        }

        $knoten = static fn (mixed $id): bool => is_string($id) && str_starts_with($id, '@')
            || isset($mengen[(int) $id]) || isset($einheit[(int) $id]) || isset($katalog['prefixes'][(int) $id]);
        $erlaubt = ['umrechnung', 'factor', 'offset', 'mit_praefix', 'bezugseinheit'];

        foreach ($changes as $change) {
            $op = (string) ($change['op'] ?? '');
            $ok = match ($op) {
                'create_node' => ((int) ($change['parent'] ?? 0) === $root && ($change['class'] ?? '') === 'Quantity')
                    || (isset($mengen[(int) ($change['parent'] ?? 0)]) || str_starts_with((string) ($change['parent'] ?? ''), '@')) && ($change['class'] ?? '') === 'Unit'
                    || ($praefix !== 0 && (int) ($change['parent'] ?? 0) === $praefix && ($change['class'] ?? '') === 'Constant'),
                'rename_node' => $knoten($change['node'] ?? 0),
                'move_node'   => isset($einheit[(int) ($change['node'] ?? 0)]) && isset($mengen[(int) ($change['parent'] ?? 0)]),
                'set_label'   => $knoten($change['node'] ?? 0) && ($change['role'] ?? '') === 'symbol',
                'set_setting' => $knoten($change['node'] ?? 0) && in_array((string) ($change['attribute'] ?? ''), $erlaubt, true),
                default       => false,
            };

            if (! $ok) {
                throw ModelDoorRefused::because('The page «Einheiten» may not do «' . $op . '» there.');
            }
        }

        return $this->applied($changes);
    }

    /** D-1474: take back one of the acts above (or {@see createChild()}) by its number; its answer is the undo's own number. */
    public function undoModel(int $act): int
    {
        return $this->applied([['op' => 'undo_act', 'act' => $act]]);
    }

    /**
     * D-1656: fields of plain numbers become one new unit-value data element and keep every number, as one act — the element under
     * «Einheitenwert» with its allowed units, then each field converted. `dry_run` writes nothing and answers whether it fits; `backup`
     * makes the nightly backup first, as before any mass change.
     *
     * @param list<array{node: int, field: int, unit: int, units: array<int, int>, prefixes: array<int, int>}> $fields
     * @param list<int>                                                                                         $allowedUnits
     * @return array{act: int, fits: bool|null, refused: string} `mixed` nowhere: the answer of `taxmod/apply` cut to these
     */
    public function convertToUnitValues(string $name, array $allowedUnits, array $fields, bool $dryRun, bool $backup = false): array
    {
        $changes = [
            ['op' => 'create_node', 'ref' => 'element', 'name' => $name, 'parent' => (int) Persistence\UnitScaffold::unitValueId(), 'class' => 'UnitValue'],
            ['op' => 'set_list', 'node' => '@element', 'attribute' => \Taxmod\Core\Model\NodeClass\UnitValue::ERLAUBTE_EINHEITEN, 'members' => array_values(array_map('strval', array_unique($allowedUnits)))],
        ];

        foreach ($fields as $field) {
            $changes[] = ['op' => 'convert_to_unit_value', 'node' => $field['node'], 'field' => $field['field'], 'target' => '@element', 'unit' => $field['unit'],
                'units' => array_map('intval', $field['units']), 'prefixes' => array_map('intval', $field['prefixes'])];
        }

        $this->read = [];
        $this->trees = [];
        $answer = $this->execute('taxmod/apply', ['changes' => $changes, 'dry_run' => $dryRun, 'brief' => true] + ($backup && ! $dryRun ? ['backup' => true] : []));

        return ['act' => (int) ($answer['act'] ?? 0), 'fits' => isset($answer['fits']) ? (bool) $answer['fits'] : null, 'refused' => (string) ($answer['refused'] ?? $answer['first_refusal'] ?? '')];
    }

    /**
     * D-1667: fields of plain numbers join a unit-value data element that already exists — as {@see convertToUnitValues()}, without
     * creating the element; its allowed units stay as they are. One act; `dry_run` writes nothing.
     *
     * @param list<array{node: int, field: int, unit: int, units: array<int, int>, prefixes: array<int, int>}> $fields
     * @return array{act: int, fits: bool|null, refused: string}
     */
    public function convertIntoUnitValue(int $element, array $fields, bool $dryRun, bool $backup = false): array
    {
        $changes = [];

        foreach ($fields as $field) {
            $changes[] = ['op' => 'convert_to_unit_value', 'node' => $field['node'], 'field' => $field['field'], 'target' => $element, 'unit' => $field['unit'],
                'units' => array_map('intval', $field['units']), 'prefixes' => array_map('intval', $field['prefixes'])];
        }

        if ($changes === []) {
            return ['act' => 0, 'fits' => true, 'refused' => ''];
        }

        $this->read = [];
        $this->trees = [];
        $answer = $this->execute('taxmod/apply', ['changes' => $changes, 'dry_run' => $dryRun, 'brief' => true] + ($backup && ! $dryRun ? ['backup' => true] : []));

        return ['act' => (int) ($answer['act'] ?? 0), 'fits' => isset($answer['fits']) ? (bool) $answer['fits'] : null, 'refused' => (string) ($answer['refused'] ?? $answer['first_refusal'] ?? '')];
    }

    /**
     * D-1474: how many values (records and settings) choose each of these nodes, in one query — a list page shows it per row.
     *
     * @param list<int> $nodes
     * @return array<int, int> node id → values choosing it; a node nothing chooses is absent
     */
    public function constantUses(array $nodes): array
    {
        return $nodes === [] ? [] : (new WpdbRecordRepository())->nodeReferrerCounts($nodes);
    }

    /** @param list<array<string, mixed>> $changes */
    private function applied(array $changes): int
    {
        $this->read = [];
        $this->trees = [];
        $act         = (int) ($this->execute('taxmod/apply', ['changes' => $changes])['act'] ?? 0);

        return $act > 0 ? $act : throw ModelDoorRefused::because('The modeller wrote no change for ' . (string) ($changes[0]['op'] ?? '') . '.');
    }

    /**
     * The modeller's own controls for these fields of `$node` (D-1250) — a quantity is the unit-value control it is in the
     * material, never an input of the module's own. Posted as `$prefix[relation id]`; read back with {@see typed()}.
     *
     * @param list<int>          $relations
     * @param array<int, string> $values characters by relation id where there is no record yet; leave out what is not known
     * @param array<int, int>    $roots  relation id → a node below the field's target: the chooser offers only that branch (D-1298);
     *                                   a node outside the target is ignored. The handler still checks what came back.
     * @param list<int>          $required relations whose choice this form demands an answer for, though the model lets them stay empty:
     *                                     the select keeps its empty entry and carries `required`. The handler still checks the answer.
     * @return array<int, string> relation id → control markup, escaped
     */
    public function controls(int $node, array $relations, string $prefix, string $formId = '', int $record = 0, array $values = [], array $roots = [], array $required = []): array
    {
        $controls = apply_filters(Plugin::FIELD_CONTROLS_FILTER, [], $node, $relations, $prefix, $formId, $record, $values, $roots, $required);

        return is_array($controls) ? $controls : [];
    }

    /**
     * What was typed into {@see controls()}, as raw values for {@see write()}; an empty field is left out. A part field
     * (composition, e.g. a unit value) comes back in the part form of write-data: part key → inner relation → characters (D-1538).
     *
     * @param array<int|string, mixed> $submitted `$_POST[$prefix]`, as posted
     * @return array<int, string|array<int|string, array<int, string>>> relation id → raw value, or the parts
     */
    public function typed(int $node, array $submitted): array
    {
        $values = apply_filters(Plugin::TYPED_VALUES_FILTER, [], $node, $submitted);

        return is_array($values) ? $values : [];
    }

    /**
     * Every node under `$root` with its name and parent.
     *
     * @return array<int, array{name: string, parent: int, class: string, hidden: bool}>
     */
    public function tree(int $root, int $depth = 12): array
    {
        $out = [];

        foreach ($this->readTree($root, $depth)['rows'] ?? [] as $row) {
            $out[(int) $row['id']] = ['name' => (string) ($row['name'] ?? ''), 'parent' => (int) ($row['parent'] ?? 0), 'class' => (string) ($row['class'] ?? ''), 'hidden' => ! empty($row['hidden'])];
        }

        return $out;
    }

    /**
     * The symbol of each of these nodes (D-1534) — a code that stays when the name is translated, such as the ISO code of a
     * country under «Länder» («DE» beside «Deutschland» / «Germany»). Only a stored symbol counts, never the name as a
     * fallback: a node without one is absent. The default language wins over another one. One query (CD-7).
     *
     * @param list<int> $nodes
     * @return array<int, string> node id → symbol
     */
    public function symbolsOf(array $nodes): array
    {
        $ids     = array_values(array_unique(array_map('intval', $nodes)));
        $default = Admin\SettingsScreen::neutralLocale();
        $out     = [];

        foreach ($ids === [] ? [] : (new Persistence\WpdbLabelRepository())->forOwners($ids, \Taxmod\Core\Model\IdentitySpace::Node) as $label) {
            if ($label->role === \Taxmod\Core\Model\SeededRole::Symbol && $label->number === \Taxmod\Core\Model\Label::BASE_NUMBER && $label->text !== ''
                && (! isset($out[$label->ownerId]) || $label->locale === $default)) {
                $out[$label->ownerId] = $label->text;
            }
        }

        return $out;
    }

    /** @return array<int, string> child node id → name */
    public function children(int $node): array
    {
        $out = [];

        foreach ($this->readTree($node, 1)['rows'] ?? [] as $row) {
            if ((int) ($row['parent'] ?? 0) === $node) {
                $out[(int) $row['id']] = (string) $row['name'];
            }
        }

        return $out;
    }

    /**
     * The nodes below a node with their distance from it, and the node's own name.
     *
     * @return array{name: string, steps: array<int, int>} node id → steps below `$root` (the root itself is 0)
     */
    public function subtree(int $root): array
    {
        $parents = [];
        $name    = '';

        foreach ($this->readTree($root, 12)['rows'] ?? [] as $row) {
            $parents[(int) $row['id']] = (int) ($row['parent'] ?? 0);
            $name                      = (int) $row['id'] === $root ? (string) ($row['name'] ?? '') : $name;
        }

        $steps = [$root => 0];

        foreach (array_keys($parents) as $node) {
            $path = [];

            for ($at = $node; ! isset($steps[$at]) && isset($parents[$at]) && ! in_array($at, $path, true); $at = $parents[$at]) {
                $path[] = $at;
            }

            if (isset($steps[$at])) {
                foreach (array_reverse($path) as $i => $on) {
                    $steps[$on] = $steps[$at] + $i + 1;
                }
            }
        }

        return ['name' => $name, 'steps' => $steps];
    }

    /**
     * Which node each record belongs to, in one query — no ability says it, and reading every node would be hundreds of reads.
     *
     * @param list<int> $records
     * @return array<int, int> record id → node id
     */
    public function nodesOf(array $records): array
    {
        $out = [];

        foreach ($records === [] ? [] : (new WpdbRecordRepository())->byIds($records) as $id => $record) {
            $out[(int) $id] = (int) $record->nodeId;
        }

        return $out;
    }

    /**
     * D-1794: each node's path — its ancestors and itself, root first — so a module finds the node several records share. One read
     * of the nodes the modeller keeps for the request.
     *
     * @param list<int> $nodes
     * @return array<int, list<int>> node id → path
     */
    public function pathsOf(array $nodes): array
    {
        $out = [];

        foreach ($nodes === [] ? [] : (new Persistence\WpdbNodeRepository())->byIds(array_values(array_unique(array_map('intval', $nodes)))) as $node) {
            $out[$node->id] = [...$node->ancestorIds(), $node->id];
        }

        return $out;
    }

    /**
     * D-1794 (Stefan 19.12. «bau die Einstellung auch im Lager»): the node's preset record (D-654, the first `default` record), so
     * a module can open it in the record editor ({@see Plugin::RECORD_EDITOR_FILTER}). 0 when it has none; with `$create` an
     * empty one is made first — one act, undoable.
     */
    public function presetRecordOf(int $node, bool $create = false): int
    {
        foreach ((new WpdbRecordRepository())->ofNode($node) as $record) {
            if ($record->recordType === RecordType::Default) {
                return $record->id;
            }
        }

        if (! $create) {
            return 0;
        }

        $this->read   = [];
        $this->narrow = [];

        return (int) ($this->execute('taxmod/apply', ['changes' => [['op' => 'create_record', 'ref' => 'preset', 'node' => $node, 'record_type' => RecordType::Default->value]]])['refs']['preset'] ?? 0);
    }

    /**
     * D-1794: the user records standing directly in a node — a variant group's members, without its preset record.
     *
     * @return list<int>
     */
    public function userRecordsOf(int $node): array
    {
        return array_values(array_map(static fn ($record): int => $record->id, array_filter((new WpdbRecordRepository())->ofNode($node), static fn ($record): bool => $record->recordType === RecordType::User)));
    }

    /**
     * D-1794: the presets of the nodes in their paths that live at these records, as stored (ids, not words) — record → field →
     * values, and the node each comes from — so a module can write them back into the records before it dissolves a group.
     *
     * @param list<int> $records
     * @return array<int, array<int, array{node: int, values: list<string>}>>
     */
    public function livePresetsOf(array $records): array
    {
        $out = [];

        foreach ($records === [] ? [] : (new WpdbRecordRepository())->livePresetsOf(array_map('intval', $records)) as $record => $fields) {
            foreach ($fields as $field => $rows) {
                $out[(int) $record][(int) $field] = ['node' => $rows[0]->presetFrom, 'values' => array_map(static fn ($row): string => $row->value->rawValue(), $rows)];
            }
        }

        return $out;
    }

    /**
     * The records under `$root` that look like the one about to be made (Idealbild W1-06, item 4) — through `taxmod/similar-records`,
     * the one rule the MCP asks too. The module names which of its fields identify a record and which make up its name; the
     * modeller knows none of them by meaning.
     *
     * @param array<int, string|list<string>> $values           field id → what was typed for the new record
     * @param list<int>                       $identifierFields fields compared by their normalised value (one pool)
     * @param list<int>                       $nameFields       fields whose first values, joined, are compared as a name
     * @param list<int>                       $exclude          records left out, e.g. the one being edited
     * @return list<array{record: int, node: int, title: string, reason: string, score: float, field: int, value: string}>
     *         identifier matches first, then names best first
     * @throws ModelDoorRefused when the ability refuses (no right, unknown root, no fields named)
     */
    public function similarRecords(int $root, array $values, array $identifierFields, array $nameFields, array $exclude = [], ?float $threshold = null, int $limit = 20): array
    {
        // `mixed` below: a module may hand a number where text was typed; it is compared as its text.
        $answer = $this->execute('taxmod/similar-records', array_filter([
            'root'              => $root,
            'values'            => array_map(static fn (mixed $v): string|array => is_array($v) ? array_values(array_map('strval', $v)) : (string) $v, $values),
            'identifier_fields' => array_values(array_map('intval', $identifierFields)),
            'name_fields'       => array_values(array_map('intval', $nameFields)),
            'exclude'           => array_values(array_map('intval', $exclude)),
            'threshold'         => $threshold,
            'limit'             => $limit,
        ], static fn (mixed $v): bool => $v !== null));

        return array_values((array) ($answer['matches'] ?? []));
    }

    /**
     * The records in these nodes that every condition matches — the modeller's own record search (D-958 F3a).
     *
     * @param list<int>                                   $nodes
     * @param list<array{text: string, nodes: list<int>}> $conditions a word, found in a text value or in the name of one of these nodes
     * @return list<int>
     */
    public function recordsMatching(array $nodes, array $conditions, int $limit): array
    {
        return array_map(intval(...), (new WpdbRecordRepository())->recordsMatching($nodes, $conditions, $limit));
    }

    /**
     * The records of a node whose date field `$relation` falls on `$from` to `$to` (both included), in two queries however large
     * the node — Live-Check 53: the stock's period view read its whole book (214 MB) to show one day.
     *
     * @return list<int> record ids, ascending
     * @throws ModelDoorRefused for a day that is not `Y-m-d` or a window that ends before it starts
     */
    public function recordsDated(int $node, int $relation, string $from, string $to): array
    {
        try {
            $window = \Taxmod\Core\Repository\DateBetween::of($from, $to);
        } catch (\InvalidArgumentException $e) {
            throw ModelDoorRefused::because($e->getMessage());
        }

        return $node <= 0 || $relation <= 0 ? [] : (new WpdbRecordRepository())->recordsWhere([$node], [$window->on($relation)], PHP_INT_MAX, 0)['ids'];
    }

    /**
     * The records whose field `$relation` points at one of these records, in one query — the few records of a large node
     * that belong to one thing, instead of the whole node (D-1195).
     *
     * @param list<int> $records
     * @return list<int>
     */
    public function referrers(array $records, int $relation): array
    {
        return $records === [] ? [] : (new WpdbRecordRepository())->referringRecords($records, $relation);
    }

    /**
     * Which records point at these records through any field, in one query (D-1268) — so a module can tell whether a record
     * it is about to remove is still referred to anywhere, also by fields of other modules it does not know.
     *
     * @param list<int> $records
     * @return array<int, list<int>> referred record id → the records pointing at it; a record nobody refers to is absent
     */
    public function referrersOf(array $records): array
    {
        $out = [];

        foreach ($records === [] ? [] : (new WpdbRecordRepository())->referrersOfMany($records) as $referred => $values) {
            foreach ($values as $value) {
                $out[(int) $referred][$value->recordId] = true;
            }
        }

        return array_map(array_keys(...), $out);
    }

    /**
     * The user records of these nodes, at most `$limit`, with the node each lives in.
     *
     * @param list<int> $nodes
     * @return array<int, int> record id → node id
     */
    public function recordsOf(array $nodes, int $limit): array
    {
        $out = [];

        foreach ($nodes === [] ? [] : (new WpdbRecordRepository())->ofNodes($nodes) as $node => $records) {
            foreach ($records as $record) {
                if (count($out) >= $limit) {
                    break 2;
                }

                if ($record->recordType !== RecordType::Settings) {
                    $out[(int) $record->id] = (int) $node;
                }
            }
        }

        return $out;
    }

    /** Whether any record holds exactly the text `$text` (e.g. `media:<id>` — is the picture still in use). */
    public function holdsText(string $text): bool
    {
        return $text !== '' && in_array($text, (new WpdbRecordRepository())->textsStartingWith($text), true);
    }

    /**
     * Only these records with their values, in one query — for a few records of a node too large to read whole. A variant
     * comes with the values it shows (D-1208).
     *
     * @param list<int> $records
     * @return array<int, array<int, list<string>>> record id → relation id → values
     */
    public function valuesOf(array $records): array
    {
        $out = $this->rawValuesOf($records);

        if ($out === []) {
            return [];
        }

        $relations = array_keys(array_replace(...array_values($out)));

        return $this->shown($out, self::addonsOf($relations));
    }

    /**
     * Load time 22.12. (Slot 4: the Lager named its ~2700 materials on every list page, 80–122 ms): the first value of these
     * fields of these records — as {@see self::valuesOf()} shows them, so a name a naming rule or a group preset computes is the
     * computed one. A large set is kept between requests under the stamp of the model's shape ({@see Persistence\ShapeSnapshots}):
     * any change of a record, a rule, a setting or a module option, and another language or kind of user, reads it afresh.
     *
     * @param list<int> $records
     * @param list<int> $fields
     * @return array<int, array<int, string>> record id → field id → its first value (a field without one is absent)
     */
    public function firstValuesOf(array $records, array $fields): array
    {
        $records = array_values(array_unique(array_filter(array_map('intval', $records))));
        $fields  = array_values(array_unique(array_filter(array_map('intval', $fields))));
        sort($records);

        if ($records === [] || $fields === []) {
            return [];
        }

        $read = function () use ($records, $fields): array {
            $out = [];

            foreach ($this->valuesOf($records) as $record => $values) {
                foreach ($fields as $field) {
                    if (isset($values[$field][0])) {
                        $out[(int) $record][$field] = (string) $values[$field][0];
                    }
                }
            }

            return $out;
        };

        // A few records are read as before: the file is for the long lists, not for every single name.
        return count($records) < self::KEPT_FROM
            ? $read()
            : Persistence\ShapeSnapshots::remember('first-values:' . md5(implode(',', $records) . '|' . implode(',', $fields)), $read);
    }

    /**
     * D-1540: which candidates carry the same key values of their category as the record — the fields the category computes
     * its name from, a quantity compared in its base unit. One call for all records (CD-7): a read for the nodes of the
     * records, one field read per category, one for the values, one for the parts and one for the conversions they name.
     *
     * @param array<int, list<int>> $candidates record → candidates
     * @return array<int, list<int>> record → the candidates that match; a record without match is absent
     */
    public function sameKeyValuesOf(array $candidates): array
    {
        return $this->keyValuesFor($candidates)?->matching($candidates) ?? [];
    }

    /**
     * D-1642: the candidates that fit a position of a bill of materials — its guide material compared under the position's demands,
     * which go before the rule of the category (D-1626). What matches fits the position; it is no stand-in. One comparison for all
     * positions (CD-7): the reads of {@see self::sameKeyValuesOf()} once, then each position's demands on the same data.
     *
     * @param array<int|string, array{record: int, candidates: list<int>, demands: list<array{field: int, rule: string, value?: ?string}>}> $positions
     * @return array<int|string, list<int>> position → the candidates that fit; a position without one is absent
     */
    public function fittingKeyValuesOf(array $positions): array
    {
        $candidates = [];

        foreach ($positions as $position) {
            $record = (int) ($position['record'] ?? 0);

            if ($record > 0) {
                $candidates[$record] = array_values(array_unique([...($candidates[$record] ?? []), ...array_map('intval', (array) ($position['candidates'] ?? []))]));
            }
        }

        $keys = $this->keyValuesFor($candidates);

        if ($keys === null) {
            return [];
        }

        $out = [];

        foreach ($positions as $key => $position) {
            $record = (int) ($position['record'] ?? 0);
            $others = array_values(array_map('intval', (array) ($position['candidates'] ?? [])));
            $fit    = $record > 0 && $others !== [] ? ($keys->under(self::demandsOf((array) ($position['demands'] ?? [])))->matching([$record => $others])[$record] ?? []) : [];

            if ($fit !== []) {
                $out[$key] = $fit;
            }
        }

        return $out;
    }

    /**
     * D-1642: the chips of a record choice that takes demands — each key value of the guide record with its field, its words, the
     * rule of its category and whether it is a quantity. One comparison read and one word read for the record (CD-7).
     *
     * @return list<array{field: int, word: string, rule: string, quantity: bool}>
     */
    public function demandChipsOf(int $guide): array
    {
        $keys   = $guide > 0 ? $this->keyValuesFor([$guide => []]) : null;
        $fields = $keys?->keyFieldsOf($guide) ?? [];

        if ($fields === []) {
            return [];
        }

        $words = $this->fieldWords([$guide], array_map(static fn (array $field): int => $field['field'], $fields));
        $out   = [];

        foreach ($fields as $field) {
            $word = trim((string) ($words[$field['field']][$guide] ?? ''));

            // *Ein leerer Kennwert ist kein Chip: es gibt nichts, wovon er abweichen könnte.*
            if ($word !== '') {
                $out[] = ['field' => $field['field'], 'word' => $word, 'rule' => $field['rule']->value, 'quantity' => $field['quantity']];
            }
        }

        return $out;
    }

    /**
     * The demands of one position as the comparison takes them; a demand without a known rule is left out (CD-10 at the edge: no guess).
     *
     * @param array<mixed> $rows mixed: the module hands in what it read
     * @return array<int, \Taxmod\Core\Service\Demand> key field → demand
     */
    private static function demandsOf(array $rows): array
    {
        $out = [];

        foreach ($rows as $row) {
            $field = is_array($row) ? (int) ($row['field'] ?? 0) : 0;
            $rule  = is_array($row) ? \Taxmod\Core\Addon\SubstituteRule::tryFrom((string) ($row['rule'] ?? '')) : null;

            if ($field > 0 && $rule !== null) {
                $value       = isset($row['value']) && is_scalar($row['value']) ? (string) $row['value'] : null;
                $out[$field] = new \Taxmod\Core\Service\Demand($rule, $value);
            }
        }

        return $out;
    }

    /**
     * D-1619 F2: for a record nothing matches outright, the stand-ins that differ in exactly one key value whose rule is «nearest»,
     * nearest first, each with the deviation in the screen's words — «250 mA statt 200 mA» is said by the module.
     * With `$choice` also one deviation in a choice (D-1718, box first: «THT allgemein statt radial RM 2 mm»).
     *
     * @param array<int, list<int>> $candidates record → candidates
     * @return array<int, array<int, array{have: string, want: string}>> record → candidate → the differing value of each
     */
    public function nearKeyValuesOf(array $candidates, bool $choice = false): array
    {
        $near = $this->keyValuesFor($candidates)?->near($candidates, $choice) ?? [];

        if ($near === []) {
            return [];
        }

        $records = [];
        $fields  = [];

        foreach ($near as $record => $others) {
            $records[$record] = true;

            foreach ($others as $other => $field) {
                $records[$other] = true;
                $fields[$field]  = true;
            }
        }

        $words = $this->fieldWords(array_keys($records), array_keys($fields));
        $out   = [];

        foreach ($near as $record => $others) {
            foreach ($others as $other => $field) {
                $out[$record][$other] = ['have' => (string) ($words[$field][$other] ?? ''), 'want' => (string) ($words[$field][$record] ?? '')];
            }
        }

        return $out;
    }

    /**
     * The comparison of D-1540 for these records and their candidates, with the substitute rule of each key field (D-1619 F2).
     *
     * @param array<int, list<int>> $candidates record → candidates
     */
    private function keyValuesFor(array $candidates): ?\Taxmod\Core\Service\KeyValues
    {
        $records = [];

        foreach ($candidates as $record => $others) {
            $records[(int) $record] = true;

            foreach ($others as $other) {
                $records[(int) $other] = true;
            }
        }

        if ($records === []) {
            return null;
        }

        $nodes     = $this->nodesOf(array_keys($records));
        $byNode    = [];
        $keyFields = [];

        foreach ($nodes as $record => $node) {
            $keyFields[$record] = $byNode[$node] ??= $this->keyFieldsOf($node);
        }

        $repository = new WpdbRecordRepository();
        $rows       = $repository->valuesOfMany(array_keys($records));
        $parts      = [];

        foreach ($rows as $record => $values) {
            $wanted = array_flip($keyFields[$record] ?? []);

            foreach ($values as $value) {
                if (isset($wanted[$value->relationId]) && $value->value->reference !== null && $value->value->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Record) {
                    $parts[$value->value->reference] = true;
                }
            }
        }

        $partRows = $parts === [] ? [] : $repository->valuesOfMany(array_keys($parts));

        $all   = array_values(array_unique(array_merge([], ...array_values($keyFields))));
        $rules = $all === [] ? [] : apply_filters(Plugin::SUBSTITUTE_RULES_FILTER, [], $all);
        $rules = array_filter(array_map(static fn (mixed $rule): ?\Taxmod\Core\Addon\SubstituteRule => \Taxmod\Core\Addon\SubstituteRule::tryFrom((string) $rule) /* mixed: a filter's answer */, is_array($rules) ? $rules : []));

        // Stefan 20.12.: the paths of the nodes chosen in key fields, so a choice below another fulfils it (one read, CD-7).
        $chosen = [];

        foreach ($rows as $record => $values) {
            $wanted = array_flip($keyFields[$record] ?? []);

            foreach ($values as $value) {
                if (isset($wanted[$value->relationId]) && $value->value->reference !== null && $value->value->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Node) {
                    $chosen[$value->value->reference] = true;
                }
            }
        }

        $paths = [];

        foreach ($chosen === [] ? [] : (new Persistence\WpdbNodeRepository())->byIds(array_keys($chosen)) as $node) {
            $paths[$node->id] = $node->path;
        }

        return new \Taxmod\Core\Service\KeyValues($keyFields, $rows, $partRows, $this->conversionsIn($partRows), $rules, [], $paths);
    }

    /**
     * Plan 2.0 (Stefan 23.12., Material-Liste): the parts of a category's naming rule in their order — a module lists them as
     * columns of their own beside the name, so the main values line up and compare. Empty where the category names none.
     *
     * @return list<int> relation ids
     */
    public function nameParts(int $node): array
    {
        return $this->keyFieldsOf($node);
    }

    /**
     * The fields a category computes its name from (`composed_of` of its name field), without the name field itself.
     *
     * @return list<int>
     */
    private function keyFieldsOf(int $node): array
    {
        foreach ($this->fieldList($node) as $field) {
            $parts = array_map('intval', (array) ($field['composed_of'] ?? []));

            if ($parts !== []) {
                return array_values(array_diff($parts, [(int) $field['relation_id']]));
            }
        }

        return [];
    }

    /**
     * The conversions (factor, offset) of the nodes these part rows point at — a prefix, a unit with a factor.
     *
     * @param array<int, list<\Taxmod\Core\Model\RelationRecord>> $partRows
     * @return array<int, array{factor: string, offset: string}>
     */
    private function conversionsIn(array $partRows): array
    {
        $ids = [];

        foreach ($partRows as $rows) {
            foreach ($rows as $row) {
                if ($row->value->reference !== null && $row->value->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Node) {
                    $ids[$row->value->reference] = true;
                }
            }
        }

        return $this->conversionsOfNodes(array_keys($ids));
    }

    /**
     * The conversions (factor, offset) of these nodes; a node without one is absent. D-1770: a unit under a «Größe» carries that
     * quantity, and the quantity's reference unit is there as × 1, marked `reference` (still the base, no conversion, for a writer).
     *
     * @param list<int> $ids
     * @return array<int, array{factor: string, offset: string, quantity?: int, reference?: bool}>
     */
    /**
     * Stage 2.0 item B17 (D-1770): the conversions of unit and prefix nodes for the writer of computed fields (one read, CD-7).
     *
     * @param list<int> $ids
     * @return array<int, array{factor: string, offset: string, quantity?: int, reference?: bool}>
     */
    public function unitConversions(array $ids): array
    {
        return $this->conversionsOfNodes(array_values(array_unique(array_map('intval', $ids))));
    }

    /**
     * @param list<int> $ids
     * @return array<int, array{factor: string, offset: string, quantity?: int, reference?: bool}>
     */
    private function conversionsOfNodes(array $ids): array
    {
        $nodes = $ids === [] ? [] : (new Persistence\WpdbNodeRepository())->byIds($ids);

        if ($nodes === []) {
            return [];
        }

        $resolver = $this->resolver();
        $repository = new Persistence\WpdbNodeRepository();

        // D-1770: a unit belongs to its quantity — the parent of class «Größe» that names a reference unit. One read for
        // the parents of all units asked (CD-7).
        $elternIds = [];

        foreach ($nodes as $node) {
            if ($node->klasse === \Taxmod\Core\Model\NodeClass\Unit::class && $node->parentNodeId !== null) {
                $elternIds[(int) $node->parentNodeId] = true;
            }
        }

        $eltern = $elternIds === [] ? [] : $repository->byIds(array_keys($elternIds));
        $resolver->preload([...array_values($nodes), ...array_values($eltern)]);
        $bezug = [];

        foreach ($eltern as $groesse) {
            if ($groesse->klasse === \Taxmod\Core\Model\NodeClass\Quantity::class) {
                $bezug[(int) $groesse->id] = (int) ($resolver->referenceAt($groesse, \Taxmod\Core\Model\NodeClass\Quantity::BEZUGSEINHEIT) ?? 0);
            }
        }

        $out = [];

        foreach ($nodes as $node) {
            $settings = $resolver->forNode($node);
            $factor   = isset($settings['factor']) && $settings['factor']->fromOwnerId !== 0 ? $settings['factor']->value->rawValue() : null;
            // ⚠️ *°C carries only its offset: a factor of 1 is the default and is not stored, so the offset alone makes a conversion.*
            $factor   = ($factor === null || $factor === '') && isset($settings['offset']) && $settings['offset']->fromOwnerId !== 0 ? '1' : $factor;

            $groesse = $node->klasse === \Taxmod\Core\Model\NodeClass\Unit::class ? (int) ($node->parentNodeId ?? 0) : 0;

            // D-1770: the reference unit of a quantity folds as × 1 into that quantity — it stays the base (no conversion) for a writer.
            if ($groesse !== 0 && ($bezug[$groesse] ?? 0) === (int) $node->id) {
                $out[(int) $node->id] = ['factor' => '1', 'offset' => '0', 'quantity' => $groesse, 'reference' => true];

                continue;
            }

            if ($factor !== null && $factor !== '') {
                $out[(int) $node->id] = [
                    'factor' => (string) $factor,
                    'offset' => isset($settings['offset']) ? (string) $settings['offset']->value->rawValue() : '0',
                ];

                // D-1770: a unit under a quantity carries it, so only units of one quantity meet.
                if ($groesse !== 0 && isset($bezug[$groesse])) {
                    $out[(int) $node->id]['quantity'] = $groesse;
                }
            }
        }

        return $out;
    }

    private function resolver(): \Taxmod\Core\Service\SettingsResolver
    {
        return new \Taxmod\Core\Service\SettingsResolver(
            new Persistence\WpdbSettingsRepository(),
            new Persistence\WpdbNodeRepository(),
            \Taxmod\Core\Renderer\ShippedRenderers::registry(),
            \Taxmod\Core\Converter\ShippedConverters::registry(),
            \Taxmod\Core\Addon\ShippedAddons::registry(),
            new Persistence\WpdbRelationRepository()
        );
    }

    /**
     * Which of these fields hold a unit value — a module reads and writes those through {@see self::amountsOf()} and
     * {@see self::putAmount()}, the others as the number they were (Feldkatalog 9/10/12). One read for the fields, one for their targets.
     *
     * @param list<int> $fields
     * @return list<int> in the order asked
     */
    public function amountFields(array $fields): array
    {
        $this->fresh();

        return $this->shapeAnswers['amounts|' . implode(',', array_map('intval', $fields))] ??= $this->amountFieldsRead($fields);
    }

    /**
     * @param list<int> $fields
     * @return list<int>
     */
    private function amountFieldsRead(array $fields): array
    {
        $relations = $fields === [] ? [] : (new Persistence\WpdbRelationRepository())->byIds(array_map('intval', $fields));
        $targets   = [];

        foreach ($relations as $relation) {
            $targets[$relation->toNodeId] = true;
        }

        $nodes = $targets === [] ? [] : (new Persistence\WpdbNodeRepository())->byIds(array_keys($targets));
        $out   = [];

        foreach ($relations as $relation) {
            if (($nodes[$relation->toNodeId] ?? null)?->klasse === \Taxmod\Core\Model\NodeClass\UnitValue::class) {
                $out[(int) $relation->id] = true;
            }
        }

        return array_values(array_filter(array_map('intval', $fields), static fn (int $field): bool => isset($out[$field])));
    }

    /**
     * The numbers of these unit-value fields in their base unit — 62 mm as 0.062, a prefix and a unit with a conversion folded in
     * as D-1540 compares them. Only a unit value answers; an old number or an empty field is absent. One read for the values, one for
     * the parts, one for the conversions they name (CD-7).
     *
     * @param list<int> $records
     * @param list<int> $fields
     * @return array<int, array<int, float>> record id → field id → number in the base unit
     */
    public function amountsOf(array $records, array $fields): array
    {
        if ($records === [] || $fields === []) {
            return [];
        }

        $repository = new WpdbRecordRepository();
        $rows       = $repository->valuesOfMany(array_values(array_unique(array_map('intval', $records))));
        $wanted     = array_flip(array_map('intval', $fields));
        $parts      = [];

        foreach ($rows as $values) {
            foreach ($values as $value) {
                if (isset($wanted[$value->relationId]) && $value->value->reference !== null && $value->value->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Record) {
                    $parts[$value->value->reference] = true;
                }
            }
        }

        $partRows = $parts === [] ? [] : $repository->valuesOfMany(array_keys($parts));

        return (new \Taxmod\Core\Service\Amounts($rows, $partRows, $this->conversionsIn($partRows)))->of(array_keys($wanted));
    }

    /**
     * Stage 2.0 item B2 (plausibility hints, provisional): every unit value of these records in its base unit, with the symbol of
     * the reference unit of its quantity — «100 nF» as 1.0E-7 with «F», «50 V» as 50 with «V» — so a module can weigh a key value
     * against a form without naming any field. A unit outside a quantity answers with its own symbol; a part without one number,
     * or without a unit, is left out. One read for the values, one for the parts, one for the conversions, the unit catalogue once (CD-7).
     *
     * @param list<int> $records
     * @return array<int, list<array{field: int, base: float, symbol: string}>> record id → its unit values; a record without one is absent
     */
    public function quantitiesOf(array $records): array
    {
        $records = array_values(array_unique(array_filter(array_map('intval', $records))));

        if ($records === []) {
            return [];
        }

        $this->fresh();
        [, $unitField] = $this->unitValueFields();
        $repository = new WpdbRecordRepository();
        $rows       = $repository->valuesOfMany($records);
        $parts      = [];

        foreach ($rows as $values) {
            foreach ($values as $value) {
                if ($value->value->reference !== null && $value->value->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Record) {
                    $parts[$value->value->reference] = true;
                }
            }
        }

        $partRows = $parts === [] ? [] : $repository->valuesOfMany(array_keys($parts));
        $unitOf   = [];

        foreach ($partRows as $part => $values) {
            foreach ($values as $value) {
                if ($value->relationId === $unitField && $value->value->reference !== null) {
                    $unitOf[(int) $part] = (int) $value->value->reference;
                }
            }
        }

        if ($unitOf === []) {
            return [];
        }

        $symbol = $this->shapeAnswers['reference-symbols'] ??= $this->referenceSymbols();
        $own    = $this->symbolsOf(array_values(array_diff(array_unique(array_values($unitOf)), array_keys($symbol))));
        $conversions = $this->conversionsIn(array_intersect_key($partRows, $unitOf));
        $out    = [];

        foreach ($rows as $record => $values) {
            foreach ($values as $value) {
                $part = $value->value->reference;

                if ($part === null || $value->value->referenceSpace !== \Taxmod\Core\Model\ReferenceSpace::Record || ! isset($unitOf[$part])) {
                    continue;
                }

                $base = \Taxmod\Core\Service\Amounts::baseOf($partRows[$part], $conversions);
                $sign = $symbol[$unitOf[$part]] ?? $own[$unitOf[$part]] ?? '';

                if ($base !== null && $sign !== '') {
                    $out[(int) $record][] = ['field' => (int) $value->relationId, 'base' => (float) $base, 'symbol' => $sign];
                }
            }
        }

        return $out;
    }

    /** @return array<int, string> unit id → the symbol of the reference unit of its quantity (D-1770) */
    private function referenceSymbols(): array
    {
        $out = [];

        foreach ($this->unitCatalogue()['quantities'] as $quantity) {
            $sign = $quantity['units'][$quantity['reference']]['symbol'] ?? '';

            foreach ($sign === '' ? [] : array_keys($quantity['units']) as $unit) {
                $out[(int) $unit] = $sign;
            }
        }

        return $out;
    }

    /**
     * D-1656: what these unit-value parts hold — the number as stored, the prefix and the unit chosen — for a module that already
     * holds the part ids from a table read. One read for the parts not read before in this request (CD-7); the conversions are not
     * read here: {@see self::factorsOf()} for the few that need one.
     *
     * @param list<int> $parts
     * @return array<int, array{number: string, prefix: int, unit: int}> part id → its value; a part without one number is absent
     */
    public function unitValueParts(array $parts): array
    {
        $this->fresh();
        $parts   = array_values(array_unique(array_filter(array_map('intval', $parts))));
        $missing = array_values(array_filter($parts, fn (int $part): bool => ! array_key_exists($part, $this->parts)));

        if ($missing !== []) {
            $read = function () use ($missing): array {
                [$numberField, $unitField, $prefixField] = $this->unitValueFields();
                $out = array_fill_keys($missing, null);

                foreach ((new WpdbRecordRepository())->valuesOfMany($missing) as $part => $rows) {
                    $held    = ['number' => '', 'prefix' => 0, 'unit' => 0];
                    $numbers = 0;

                    foreach ($rows as $row) {
                        if ($row->relationId === $numberField && $row->value->decimal !== null) {
                            $held['number'] = \Taxmod\Core\Service\KeyValues::normal($row->value->decimal);
                            $numbers++;
                        } elseif ($row->relationId === $unitField) {
                            $held['unit'] = (int) $row->value->reference;
                        } elseif ($prefixField !== 0 && $row->relationId === $prefixField) {
                            $held['prefix'] = (int) $row->value->reference;
                        }
                    }

                    $out[(int) $part] = $numbers === 1 ? $held : null;
                }

                return $out;
            };

            // Load time 22.12. (Slot 4: the Lager folded the quantities of every lot on every page, 92–139 ms): a large set is kept
            // between requests under the shape stamp, like {@see self::firstValuesOf()}.
            sort($missing);
            $read = count($missing) < self::KEPT_FROM ? $read() : Persistence\ShapeSnapshots::remember('unit-parts:' . md5(implode(',', $missing)), $read);

            foreach ($read as $part => $held) {
                $this->parts[(int) $part] = $held;
            }
        }

        $out = [];

        foreach ($parts as $part) {
            if (($this->parts[$part] ?? null) !== null) {
                $out[$part] = $this->parts[$part];
            }
        }

        return $out;
    }

    /**
     * D-1656: the factor of each of these prefixes or units to its base — 0.001 for milli; a node without a conversion is absent.
     *
     * @param list<int> $nodes
     * @return array<int, float>
     */
    public function factorsOf(array $nodes): array
    {
        return array_map(static fn (array $conversion): float => (float) $conversion['factor'], $this->conversionsOfNodes(array_values(array_filter(array_map('intval', $nodes)))));
    }

    /**
     * Write a number in its base unit into a unit-value field, as one change with an undo (D-1410). The unit is the one unit the
     * field allows without a conversion (Meter, dpi); the prefix stays empty.
     *
     * ⚠️ *INFERRED (Feldkatalog 21.11.): refused for a field that still holds a plain number — only the module knows that number's
     * old scale — and when the field allows no such unit or more than one; nothing is guessed.*
     *
     * @return int the change number, for `undo`
     */
    public function putAmount(int $record, int $field, float $base): int
    {
        if ($this->amountFields([$field]) === []) {
            throw ModelDoorRefused::because(sprintf('Field %d holds no unit value.', $field));
        }

        $relation = (new Persistence\WpdbRelationRepository())->byId($field) ?? throw ModelDoorRefused::because(sprintf('Field %d is unknown.', $field));
        $element  = (new Persistence\WpdbNodeRepository())->byId($relation->toNodeId);
        $allowed  = [];

        foreach ($this->resolver()->allowedUnitsOf($element, $relation) as $entry) {
            if ($entry->aktiv && $entry->reference !== null) {
                $allowed[] = (int) $entry->reference;
            }
        }

        $baseUnits = array_values(array_diff($allowed, array_keys(array_filter($this->conversionsOfNodes($allowed), static fn (array $conversion): bool => ! ($conversion['reference'] ?? false)))));

        if (count($baseUnits) !== 1) {
            throw ModelDoorRefused::because(sprintf('Field %d allows %d units without a conversion; one is needed.', $field, count($baseUnits)));
        }

        [$numberField, $unitField, $prefixField] = $this->unitValueFields();
        // A held part is rewritten in place ("0"), its prefix emptied; only a field without one gets a new part.
        $held = ($this->rawValuesOf([$record])[$record][$field] ?? []) !== [];
        $part = [$numberField => \Taxmod\Core\Service\KeyValues::normal(number_format($base, 10, '.', '')), $unitField => (string) $baseUnits[0]];

        if ($held && $prefixField !== 0) {
            $part[$prefixField] = '';
        }

        $answer = $this->write([['op' => 'set_values', 'record' => (string) $record, 'values' => [$field => [($held ? '0' : 'neu') => $part]]]]);

        return (int) ($answer['act'] ?? 0);
    }

    /**
     * D-1612: the units a duration field allows, by symbol, with their factor to the base unit — the model's own conversions,
     * the base unit (no conversion) as 1. A unit without a symbol is left out: a person types the symbol.
     *
     * @return array<string, float> symbol → factor, e.g. ['s' => 1, 'min' => 60, 'h' => 3600]
     */
    public function durationUnits(int $field): array
    {
        $relation = (new Persistence\WpdbRelationRepository())->byId($field);
        $element  = $relation === null ? null : (new Persistence\WpdbNodeRepository())->byId($relation->toNodeId);

        if ($relation === null || $element?->klasse !== \Taxmod\Core\Model\NodeClass\UnitValue::class) {
            return [];
        }

        $units = [];

        foreach ($this->resolver()->allowedUnitsOf($element, $relation) as $entry) {
            if ($entry->aktiv && $entry->reference !== null) {
                $units[] = (int) $entry->reference;
            }
        }

        $conversions = $this->conversionsOfNodes($units);
        $out         = [];

        foreach ($this->symbolsOf($units) as $unit => $symbol) {
            $out[$symbol] = isset($conversions[$unit]) ? (float) $conversions[$unit]['factor'] : 1.0;
        }

        return $out;
    }

    /**
     * D-1612: the stopwatch of a duration field as it stands — the time in the base unit, since when it runs (UTC, null when
     * stopped) and the field that holds it (null: this field has no stopwatch). One read for the values (CD-7).
     *
     * @param list<int> $records
     * @return array<int, array{seconds: float, since: ?string}> record → state
     */
    public function stopwatchesOf(array $records, int $field): array
    {
        $partner = $this->stopwatchPartner($field);
        $amounts = $this->amountsOf($records, [$field]);
        $raw     = $partner === null ? [] : $this->rawValuesOf($records);
        $out     = [];

        foreach (array_map('intval', $records) as $record) {
            $since        = substr((string) ($raw[$record][$partner][0] ?? ''), 0, 19);
            $out[$record] = ['seconds' => (float) ($amounts[$record][$field] ?? 0.0), 'since' => $since === '' ? null : $since];
        }

        return $out;
    }

    /** D-1612: the field that holds since when the stopwatch of this duration field runs; null: no stopwatch there. */
    public function stopwatchPartner(int $field): ?int
    {
        $relation = (new Persistence\WpdbRelationRepository())->byId($field);
        $element  = $relation === null ? null : (new Persistence\WpdbNodeRepository())->byId($relation->toNodeId);

        return $relation === null || $element === null ? null : $this->resolver()->stopwatchSinceOf($element, $relation);
    }

    /**
     * D-1612: start the stopwatch — the partner field gets the moment, one change. Running already (a double click, a page left
     * open): nothing is written and the first moment stays.
     *
     * @return ?int the change number, null when it was running
     */
    public function startStopwatch(int $record, int $field, string $now): ?int
    {
        $partner = $this->stopwatchPartner($field) ?? throw ModelDoorRefused::because(sprintf('Field %d has no stopwatch.', $field));

        if (($this->stopwatchesOf([$record], $field)[$record]['since'] ?? null) !== null) {
            return null;
        }

        $answer = $this->write([['op' => 'set_values', 'record' => (string) $record, 'values' => [$partner => $now]]]);

        return isset($answer['act']) ? (int) $answer['act'] : null;
    }

    /**
     * D-1612: stop it — the stretch since the start is added to the duration and the partner emptied, in one change, so one undo
     * takes both back. Stopped already: nothing is written.
     *
     * @return ?int the change number, null when it was not running
     */
    public function stopStopwatch(int $record, int $field, string $now): ?int
    {
        $partner = $this->stopwatchPartner($field) ?? throw ModelDoorRefused::because(sprintf('Field %d has no stopwatch.', $field));
        $state   = $this->stopwatchesOf([$record], $field)[$record];

        if ($state['since'] === null) {
            return null;
        }

        $from = strtotime($state['since'] . ' UTC');
        $to   = strtotime($now . ' UTC');
        $add  = $from === false || $to === false ? 0.0 : (float) max(0, $to - $from);

        return self::inAct(function () use ($record, $field, $partner, $state, $add): void {
            $this->write([['op' => 'set_values', 'record' => (string) $record, 'values' => [$partner => '']]]);
            $this->putAmount($record, $field, $state['seconds'] + $add);
        })['act'];
    }

    /**
     * D-1612: a time typed into a duration field — «1:30», «90 min», «1,5 h» — in the field's own units, one change. Nothing
     * typed writes nothing; what is not understood is refused ({@see \Taxmod\Core\Exception\NotADuration}), never 0.
     *
     * @return ?int the change number, null when nothing was typed or the time is the same
     */
    public function putDuration(int $record, int $field, string $typed): ?int
    {
        $seconds = (new \Taxmod\Core\Service\Duration($this->durationUnits($field)))->parse($typed);

        if ($seconds === null || abs($seconds - ($this->amountsOf([$record], [$field])[$record][$field] ?? -1.0)) < 0.5) {
            return null;
        }

        return $this->putAmount($record, $field, $seconds);
    }

    /**
     * The number and the unit field of the unit value, by what they point at — the decimal type and the base units — since the
     * option that notes a scaffold field is written only when the scaffold runs.
     *
     * @return array{0: int, 1: int, 2: int} number field, unit field, prefix field (0 when there is none)
     */
    public function unitValueFields(): array
    {
        $this->fresh();

        return $this->shapeAnswers['unit-fields'] ??= $this->unitValueFieldsRead();
    }

    /** @return array{0: int, 1: int, 2: int} */
    private function unitValueFieldsRead(): array
    {
        $unitValue = (int) Persistence\UnitScaffold::unitValueId();
        $units     = (int) get_option(Persistence\UnitScaffold::NODE_OPTION_PREFIX . 'base_units', 0);
        $decimal   = (new Persistence\WpdbNodeRepository())->byImplementations([\Taxmod\Core\Model\Type\DecimalType::class])[\Taxmod\Core\Model\Type\DecimalType::class] ?? null;
        $prefixes  = (int) get_option(Persistence\UnitScaffold::NODE_OPTION_PREFIX . 'prefixes', 0);
        $number    = 0;
        $unit      = 0;
        $prefix    = 0;

        foreach ((new Persistence\WpdbRelationRepository())->fieldRelationsOf([$unitValue]) as $relation) {
            if ($relation->fromNodeId !== $unitValue || $relation->isSetting()) {
                continue;
            }

            if ($decimal !== null && $relation->toNodeId === $decimal->id && $number === 0) {
                $number = (int) $relation->id;
            } elseif ($relation->toNodeId === $units && $unit === 0) {
                $unit = (int) $relation->id;
            } elseif ($relation->toNodeId === $prefixes && $prefix === 0) {
                $prefix = (int) $relation->id;
            }
        }

        if ($number === 0 || $unit === 0) {
            throw ModelDoorRefused::because('The unit value has no number or no unit field.');
        }

        return [$number, $unit, $prefix];
    }

    /**
     * D-1479: which records of these nodes are variants, and of which parent — for a list that sums a parent's stock and
     * draws its variants beneath it. A read for the nodes, one for their fields, one per «Variante von» field (CD-7).
     *
     * @param list<int> $nodeIds
     * @return array<int, int> variant → parent
     */
    public function variantParents(array $nodeIds): array
    {
        $nodes = $nodeIds === [] ? [] : (new Persistence\WpdbNodeRepository())->byIds(array_values(array_unique($nodeIds)));
        $owners = [];

        foreach ($nodes as $node) {
            foreach ([...$node->ancestorIds(), $node->id] as $owner) {
                $owners[$owner] = true;
            }
        }

        $fields = $owners === [] ? [] : array_filter(
            (new Persistence\WpdbRelationRepository())->fieldRelationsOf(array_keys($owners)),
            static fn (\Taxmod\Core\Model\Relation $field): bool => $field->kind === \Taxmod\Core\Model\RelationKind::Aggregation && isset($owners[$field->toNodeId])
        );
        $out    = [];

        foreach (self::addonsOf(array_map(static fn ($field): int => $field->id, array_values($fields))) as $relation => $names) {
            if (! in_array(VariantOfAddon::NAME, $names, true)) {
                continue;
            }

            foreach ((new WpdbRecordRepository())->parentLinksOf(array_map(static fn ($node): int => $node->id, array_values($nodes)), (int) $relation) as $variant => $parent) {
                if ($parent !== null && $parent > 0) {
                    $out[(int) $variant] = $parent;
                }
            }
        }

        return $out;
    }

    /**
     * D-1295: the words of one record for the fields a label names — by field name (any case) or id, «node» for the node's
     * name; a reference gives the word of the record it points at, an empty field is empty (D-1160, D-1222).
     *
     * @param list<string> $fields
     * @return array{values: array<string, string>, unknown: list<string>, node: int}
     */
    public function labelValues(int $record, array $fields): array
    {
        $answer = apply_filters(Plugin::LABEL_VALUES_FILTER, null, $record, $fields);

        return is_array($answer) ? $answer : ['values' => [], 'unknown' => $fields, 'node' => 0];
    }

    /**
     * D-1294: queue a finished print job — the module renders the PDF with all its pages; the print service fetches it as it is.
     *
     * @param array{queue?: string, options?: list<string>, retry?: int, roll?: int|float} $delivery printer queue, options (D-1191), roll width in mm
     * @return int the job's id
     */
    public function queuePrint(string $pdf, string $format, string $code, string $title, int $copies = 1, array $delivery = [], bool $test = false): int
    {
        return (new Printing\PrintJobs())->queuePdf($pdf, $format, $code, $title, $copies, $delivery, $test);
    }

    /**
     * D-1517: where a queued job stands and what the service said about it, or null when there is no such job — the label
     * module's print dialog waits on it, and without it took every job as lost and printed again in the browser (29.11.).
     *
     * @return array{0: \Taxmod\Core\Printing\PrintJobStatus, 1: string}|null
     */
    public function printStatus(int $job): ?array
    {
        return $job > 0 ? (new Printing\PrintJobs())->statusOf($job) : null;
    }

    /**
     * D-1291: the words of these fields of these records, as the modeller's screen shows them — a price with its unit — in one
     * run (CD-7). A module shows them as they are and formats no value itself.
     *
     * @param list<int> $records
     * @param list<int> $relations
     * @return array<int, array<int, string>> relation id → record id → word
     */
    public function fieldWords(array $records, array $relations): array
    {
        $answer = $records === [] || $relations === [] ? [] : apply_filters(Plugin::FIELD_WORDS_FILTER, [], $records, $relations);

        return is_array($answer) ? $answer : [];
    }

    /**
     * D-1558: rule filters in words — the field by its name, the value by the option it names.
     *
     * @param list<array{field: int, value: string}> $filters
     * @return list<array{0: string, 1: string}> field name, value word, in the order asked
     */
    public function filterWords(array $filters): array
    {
        $answer = $filters === [] ? [] : apply_filters(Plugin::FILTER_WORDS_FILTER, [], $filters);

        return is_array($answer) ? $answer : [];
    }

    /**
     * The add-on names chosen at these fields, asked of the modeller's one resolver (D-1208).
     *
     * @param list<int> $relations
     * @return array<int, list<string>> relation id → add-on names
     */
    private static function addonsOf(array $relations): array
    {
        $answer = $relations === [] ? [] : apply_filters(Plugin::FIELD_ADDONS_FILTER, [], $relations);

        return is_array($answer) ? $answer : [];
    }

    /**
     * What a variant shows instead of its raw values: its parent's on every field but the «Je Variante» ones (D-1208). A
     * parent outside `$values` costs one more read for all of them together (CD-7).
     *
     * @param array<int, array<int, list<string>>> $values record → relation → values
     * @param array<int, list<string>>             $addons relation → add-on names
     * @return array<int, array<int, list<string>>>
     */
    private function shown(array $values, array $addons): array
    {
        $variantOf = 0;
        $flagged   = [];

        foreach ($addons as $relation => $names) {
            if (in_array(VariantOfAddon::NAME, $names, true)) {
                $variantOf = (int) $relation;
            }

            if (in_array(VariantAddon::NAME, $names, true)) {
                $flagged[] = (int) $relation;
            }
        }

        $parents = $variantOf === 0 ? [] : Variants::parents($values, $variantOf);

        if ($parents === []) {
            return $values;
        }

        $missing = array_values(array_diff(array_unique(array_values($parents)), array_keys($values)));
        $known   = array_intersect_key($values, array_flip($parents)) + $this->rawValuesOf($missing);

        return Variants::shown($values, $known, $variantOf, $flagged);
    }

    /**
     * D-1629: these records' values as stored — references as ids, moments as written — for a reader that needs the ids rather than
     * the words {@see valuesOf()} shows. One query (CD-7).
     *
     * @param list<int> $records
     * @return array<int, array<int, list<string>>> record id → relation id → values
     */
    public function storedValuesOf(array $records): array
    {
        return $this->rawValuesOf($records);
    }

    /**
     * @param list<int> $records
     * @return array<int, array<int, list<string>>> record id → relation id → values, as stored
     */
    private function rawValuesOf(array $records): array
    {
        $out = [];

        foreach ($records === [] ? [] : (new WpdbRecordRepository())->valuesOfMany($records) as $id => $values) {
            $out[(int) $id] = [];

            foreach ($values as $value) {
                $out[(int) $id][(int) $value->relationId][] = (string) $value->value->rawValue();
            }
        }

        return $out;
    }

    /**
     * One writer at a time under `$key` for the length of the request (D-1147): two pickers who both read «1 left» must not
     * both book it. Throws {@see \Taxmod\Core\Exception\ConcurrentChange} when the other one holds it too long.
     */
    public static function serially(string $key, callable $work): mixed
    {
        return Persistence\WriteLock::around($key, $work);
    }

    /**
     * A call that must not act twice (A23, as D-1434 for forms): the first call with `$key` under `$scope` runs `$work`, a
     * repeat answers what the first answered. For a module's booking abilities and filters that carry `request_key`.
     *
     * @return mixed `mixed`: the work's answer or the first call's
     */
    public static function once(string $scope, string $key, callable $work): mixed
    {
        return Admin\OnceMark::answerOnce($scope, $key, $work);
    }

    /**
     * The modeller's read memory around one drawn page (D-814): the same statement asked twice while `$work` runs is answered
     * once, and any write makes it forget. A module draws its pages inside it instead of reaching into the persistence layer
     * (D-1186, design guard G5).
     */
    public static function remembering(callable $work): mixed
    {
        return Persistence\Query::remembering($work);
    }

    /**
     * The first rule whose every condition and filter holds — one rule set for printing and testing (D-1541), so no module
     * builds its own. The module reads its rule records and hands them in; an empty answer is the caller's default.
     *
     * @param list<array{id: int, position: int, conditions: array<int, int>, filters?: list<array{field: int, value: string, operator?: string}>}> $rules
     * @param array<int, list<int>>    $context condition key → the nodes that count, a thing with every node above
     * @param array<int, list<string>> $values  field → the thing's values, for the filters
     * @param ?\Closure(int): bool     $usable  a further test the caller adds per rule
     */
    public function firstRule(array $rules, array $context, array $values = [], ?\Closure $usable = null): ?int
    {
        $book = new RuleBook($rules);

        return $book->first($context, $values, $usable, $this->nodesAbove($book->fieldsBelow(), $values));
    }

    /**
     * D-1563: for «liegt unter», each value of these fields with the nodes above it — read from the nodes' own path in one query
     * (CD-7), never a walk per level.
     *
     * @param list<int>                $fields
     * @param array<int, list<string>> $values
     * @return array<string, list<string>>
     */
    private function nodesAbove(array $fields, array $values): array
    {
        $ids = [];
        foreach ($fields as $field) {
            foreach ($values[$field] ?? [] as $value) {
                if (ctype_digit($value)) {
                    $ids[(int) $value] = true;
                }
            }
        }
        $out = [];
        foreach ($ids === [] ? [] : (new Persistence\WpdbNodeRepository())->byIds(array_keys($ids)) as $node) {
            $out[(string) $node->id] = array_map('strval', $node->ancestorIds());
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $changes
     * @return array<string, mixed> the modeller's answer, with the new ids under `refs` and its change number under `act` (D-1410)
     */
    public function write(array $changes): array
    {
        // Fields and trees follow the count of writes to the model's shape ({@see fresh()}); a record write keeps them.
        $this->read = [];

        // D-1692 (booking ≤ 500 ms): a write outside an act held nothing of the model either — measured 03.12. on Earth, one
        // «Umbuchen» read single nodes 349 times (556 with «Quelle leer»), each after a record write had emptied the memory. A
        // write to the model's shape still forgets everything ({@see Persistence\Query::whileModelHolds()}).
        return Persistence\Query::whileModelHolds(fn (): array => $this->execute('taxmod/write-data', ['changes' => $changes]));
    }

    /**
     * The versions of these records as a module's form carries them (D-1148, A22): `12:3,40:1`, for a hidden field and for
     * {@see writeExpecting()} when the form comes back. One query for all (CD-7).
     *
     * @param list<int> $records
     */
    public static function stamp(array $records): string
    {
        $records = array_values(array_filter(array_map('intval', $records), static fn (int $id): bool => $id > 0));

        return $records === [] ? '' : (new \Taxmod\Core\Model\RecordStamp((new WpdbRecordRepository())->versionsOf($records)))->text();
    }

    /**
     * {@see write()} for a form that read its records first (D-1148, A22): when one of the stamped records moved on since, nothing
     * is written and {@see \Taxmod\Core\Exception\ConcurrentChange} names it — the module shows {@see conflictDialog()}. An empty
     * stamp writes as {@see write()}.
     *
     * @param list<array<string, mixed>> $changes
     * @return array<string, mixed>
     * @throws \Taxmod\Core\Exception\ConcurrentChange
     */
    public function writeExpecting(array $changes, string $stamp): array
    {
        $expect = [];

        foreach (\Taxmod\Core\Model\RecordStamp::parse($stamp)->versions as $record => $version) {
            $expect[] = ['record' => $record, 'version' => $version];
        }

        if ($expect === []) {
            return $this->write($changes);
        }

        $this->read = [];
        $ability    = function_exists('wp_get_ability') ? wp_get_ability('taxmod/write-data') : null;

        if ($ability === null) {
            throw ModelDoorRefused::because('taxmod/write-data is not available — is the Taxonomy Modeller active?');
        }

        $result = $ability->execute(['changes' => $changes, 'expect' => $expect, 'dry_run' => false]);

        if (is_wp_error($result) && $result->get_error_code() === 'taxmod_conflict') {
            $data = $result->get_error_data();

            throw \Taxmod\Core\Exception\ConcurrentChange::onRecords(is_array($data) && is_array($data['records'] ?? null) ? $data['records'] : []);
        }

        if (is_wp_error($result)) {
            throw ModelDoorRefused::because($result->get_error_message());
        }

        return is_array($result) ? $result : [];
    }

    /**
     * The one conflict dialog (D-1148) on a module's page, in the modeller's words: nothing was written, the page shows the
     * current state, and `$anyway` — the module's own form with its kept input — writes it anyway; empty where there is none.
     */
    public static function conflictDialog(string $anyway = ''): string
    {
        return Draw\ConflictDialog::markup(
            __('Saved by somebody else', 'taxmod'),
            __('This record was changed by somebody else after you opened it. Nothing of yours was written. The page now shows the current state; your input is kept for an hour.', 'taxmod'),
            $anyway,
            __('Show the current state', 'taxmod')
        );
    }

    /**
     * The courtesy notice «also editing» over a module's form for this record (D-089, A22): advisory, renewed by the heartbeat,
     * hidden while nobody else has it open.
     */
    public static function presence(int $record): string
    {
        return Admin\EditPresence::notice($record);
    }

    /** Plugin boot hands in its one changelog; a second copy could not hold the act open for the first (D-1419). */
    public static function useChangelog(\Closure $changelog): void
    {
        self::$changelog ??= $changelog;
    }

    /**
     * Several writes of a module — its own and those it asks other modules for through their filters — as one change number,
     * whole or not at all (D-1419, D-1410): the answer's `act` takes all of them back with one `undo_act`. A write that fails
     * rolls back every write before it in the bracket.
     *
     * ```mermaid
     * flowchart LR
     *   B[beginAct] --> T["Transaction::whole"] --> W1[write] --> W2["filter → write"] --> E[endAct]
     *   W2 -->|throws| R["rollback all"] --> E
     * ```
     *
     * @template T
     * @param callable(): T $work
     * @return array{result: T, act: ?int} act: null when nothing was written
     */
    public static function inAct(callable $work): array
    {
        $changelog = (self::$changelog ?? throw ModelDoorRefused::because('The modeller has not handed in its changelog — is it active?'))();
        $changelog->beginAct();

        try {
            // D-1644 S2 (as D-1633 for recalculating): an act writes records, not the model's shape — what it read of nodes and
            // fields stays known across its writes. Measured 02.12. live: «Bestücken und abschließen» read single nodes 5 614 times.
            $result = Persistence\Query::whileModelHolds(static fn (): mixed => Persistence\Transaction::whole('taxmod_module_act', $work));
            $act    = $changelog->currentAct();
        } finally {
            $changelog->endAct();
        }

        return ['result' => $result, 'act' => $act];
    }

    /**
     * Prüftor 10.12. (D-1611, D-1701): the act each record was created in, from the changelog — so a module's Storno can take back
     * what the act it reverses created besides its bookings (e.g. a «Bezugsquelle» the Wareneingang added), without a mark of its own.
     *
     * @param list<int> $records
     * @return array<int, int> record → act; a record without a «record created» entry in an act is left out
     */
    public static function createdInAct(array $records): array
    {
        return Persistence\WpdbChangelog::createdInActs($records);
    }

    /**
     * Stefan 30.12. (Bedarf «Änderungen»): the latest acts that touched these records, newest first, with their rows — so a module
     * lists a record's changes in its own words and offers «Undo» ({@see \Taxmod\WordPress\Admin\ChangesScreen::undoButton()}).
     * `entries`: per row the record, `record` (created/moved/removed) or `record_value` (a value set, appended, cleared …), the
     * field (relation id, 0 for a record row) and the raw value before and after (null: none).
     *
     * @param list<int> $records
     * @return list<array{act: int, at: string, by_user: ?int, actor_kind: ?string, undone_by: ?int, entries: list<array{record: int, kind: string, what: string, relation: int, before: ?string, after: ?string}>}>
     */
    public static function actsOf(array $records, int $limit = 30): array
    {
        return Persistence\WpdbChangelog::actsOfRecords($records, $limit);
    }

    /**
     * Prüftor 29.12.: the latest act that set or appended field `$field` on each record, from the changelog — so a module's way
     * back finds what one of its acts wrote into a field (e.g. a maker number taken over) without a store of its own. `how`
     * `appended` (a list field): `values` are what the act put beside the others, and only they are to be taken away.
     *
     * @param list<int> $records
     * @return array<int, array{act: int, at: string, how: 'set'|'appended', before: ?string, after: ?string, values: list<string>, confirmed_by: ?int}> record → act, when, how, value before (null: empty) and after, what it wrote, who confirmed it
     */
    public static function valueSetInAct(array $records, int $field): array
    {
        return Persistence\WpdbChangelog::valuesSetInActs($records, $field);
    }

    /**
     * Prüftor 29.12.: `$work` writes as confirmed by the signed-in person — e.g. «Übernehmen» of an AI proposal; the changelog names
     * them (`confirmed_by`), so a way back can tell such an act from other writes without a store of its own.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function confirming(callable $work): mixed
    {
        return Persistence\ChangeActor::confirming(get_current_user_id(), $work);
    }

    /** D-1629: the number of the act running now inside {@see inAct()}, once something in it was written; null outside or before. */
    public static function actNow(): ?int
    {
        return self::$changelog === null ? null : (self::$changelog)()->currentAct();
    }

    /**
     * Take back a change this module wrote, by the number its answer named as `act` (D-1410). Refused, naming the other change, when
     * the same records were written since; only a change that wrote records alone.
     *
     * @return array<string, mixed> the modeller's answer; its `act` is the undo's own number
     */
    public function undo(int $act): array
    {
        return $this->write([['op' => 'undo_act', 'act' => $act]]);
    }

    /** @return array<string, mixed> */
    private function readTree(int $root, int $depth): array
    {
        $this->fresh();

        return $this->trees[$root . '|' . $depth] ??= $this->execute('taxmod/read-tree', ['root' => $root, 'depth' => $depth]);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function execute(string $name, array $input): array
    {
        $ability = function_exists('wp_get_ability') ? wp_get_ability($name) : null;

        if ($ability === null) {
            throw ModelDoorRefused::because($name . ' is not available — is the Taxonomy Modeller active?');
        }

        // D-1884: a door writes for real unless its caller asked for a dry run — said out loud, as the abilities require.
        $input += in_array($name, ['taxmod/apply', 'taxmod/write-data'], true) ? ['dry_run' => false] : [];
        $result = $ability->execute($input);

        if (is_wp_error($result)) {
            throw ModelDoorRefused::because($result->get_error_message());
        }

        $result = is_array($result) ? $result : [];
        ScheduledReader::counted($result);

        return $result;
    }

    /**
     * D-1805: `$work` reads as the scheduled reader of the cron hook `$hook` — without a user, read only, while that hook runs
     * and is registered on `taxmod_scheduled_readers` ({@see ScheduledReader}).
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public static function asScheduledReader(string $hook, \Closure $work): mixed
    {
        return ScheduledReader::run($hook, $work);
    }
}
