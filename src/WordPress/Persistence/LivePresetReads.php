<?php declare(strict_types=1);

namespace Taxmod\WordPress\Persistence;

use Taxmod\Core\Model\LivePresets;
use Taxmod\Core\Model\RelationRecord;
use Taxmod\Core\Model\Setting\NodeProperties;

/**
 * D-1794: what {@see LivePresets} needs for a batch of records, read at the one place every record read passes through
 * ({@see WpdbRecordRepository}) — the records' nodes, the presets of the nodes in their paths, the switch «Vorbelegung lebend»
 * and which fields are read-only.
 *
 * ```mermaid
 * flowchart LR
 *   R["records"] --> N["node + kind (user only)"] --> P["path: node + ancestors"]
 *   P --> D["default records of the path: field → rows"]
 *   P --> S["switch, nearest owner wins"]
 *   D --> L["LivePresets::at"]
 *   S --> L
 * ```
 *
 * ⚠️ *Remembered for the request (CD-7): a list of a thousand records of one node costs three short reads, not three per record.
 * The presets are read again only after a write to a `default` record ({@see self::defaultWritten()}); switch and read-only only
 * after the shape of the model changed.*
 */
final class LivePresetReads
{
    /** The group property (D-1259) that turns a node's presets live; inherited, the nearest owner in the path wins. */
    public const SWITCH = 'live_presets';

    /** @var array<int, array{node: int, user: bool}> record → its node and whether it is a user record */
    private static array $records = [];

    /** @var array<int, string> node → its path */
    private static array $paths = [];

    /** @var array<int, array<int, list<RelationRecord>>> node → field → rows of its `default` record */
    private static array $presets = [];

    /** @var array<int, true>|null node ids with the switch on (own value), null until read */
    private static ?array $switchOn = null;

    /** @var array<int, bool> node → own switch value */
    private static array $switchOwn = [];

    /** @var array<int, bool> field → read-only */
    private static array $readOnly = [];

    private static int $shape = -1;

    /** Whether any preset can live at all — false costs every later read nothing (CD-7); null until asked. */
    private static ?bool $anything = null;

    /**
     * What could change the answer above: a `default` record written or one of unknown kind ({@see self::defaultWritten()}), a record
     * that changed its kind ({@see self::recordChanged()}) — counted here — or the shape of the model (switch, read-only).
     *
     * ⚠️ *Measured 24.12.2026 (slow pages tile, «Manufacturing finish» 10 s live): asked again after every model write, the answer cost
     * one statement per value written — 249 of 1 973 for one completion. A value written onto a known user record cannot change it.*
     */
    private static int $generation = 0;

    /** The generation and the shape stand the answer was read at. */
    private static int $askedAt = -1;

    private static int $askedShape = -1;

    /**
     * The presets that live at each of these records: record → field → rows, only where a field lives.
     *
     * @param list<int>        $recordIds
     * @param array<int, int>  $nodeOf    record → node where the caller knows it (all user records)
     * @return array<int, array<int, list<RelationRecord>>>
     */
    public static function forRecords(array $recordIds, array $nodeOf = []): array
    {
        self::watchShape();

        if (! self::anythingLives()) {
            return [];
        }

        $recordIds = array_values(array_unique(array_filter(array_map('intval', $recordIds))));

        foreach ($nodeOf as $record => $node) {
            self::$records[(int) $record] ??= ['node' => (int) $node, 'user' => true];
        }

        self::readRecords(array_values(array_filter($recordIds, static fn (int $id): bool => ! isset(self::$records[$id]))));

        $nodes = [];

        foreach ($recordIds as $id) {
            if ((self::$records[$id]['user'] ?? false) === true) {
                $nodes[self::$records[$id]['node']] = true;
            }
        }

        if ($nodes === []) {
            return [];
        }

        $paths = self::pathsOf(array_keys($nodes));
        $owners = array_values(array_unique(array_merge(...array_values($paths))));
        self::readPresets($owners);

        $withPresets = array_values(array_filter($owners, static fn (int $node): bool => (self::$presets[$node] ?? []) !== []));

        if ($withPresets === []) {
            return [];
        }

        $fields = [];

        foreach ($withPresets as $node) {
            foreach (array_keys(self::$presets[$node]) as $field) {
                $fields[$field] = true;
            }
        }

        $readOnly = self::readOnlyOf(array_keys($fields));
        self::readSwitch();

        $live = [];

        foreach ($paths as $node => $path) {
            $live[$node] = false;

            foreach (array_reverse($path) as $owner) {
                if (array_key_exists($owner, self::$switchOwn)) {
                    $live[$node] = self::$switchOwn[$owner];

                    break;
                }
            }
        }

        $out = [];

        foreach ($recordIds as $id) {
            $record = self::$records[$id] ?? null;

            if ($record === null || ! $record['user']) {
                continue;
            }

            $at = LivePresets::at($id, $paths[$record['node']] ?? [], self::$presets, $live[$record['node']] ?? false, $readOnly);

            if ($at !== []) {
                $out[$id] = $at;
            }
        }

        return $out;
    }

    /**
     * The rows each record shows: its own rows with the live presets laid over them ({@see LivePresets::shown()}).
     *
     * @param array<int, list<RelationRecord>> $own record → rows as stored
     * @param array<int, int>                  $nodeOf record → node where the caller knows it
     * @return array<int, list<RelationRecord>>
     */
    public static function shownOf(array $own, array $nodeOf = []): array
    {
        $presets = self::forRecords(array_keys($own), $nodeOf);

        if ($presets === []) {
            return $own;
        }

        $readOnly = self::$readOnly;

        foreach ($presets as $record => $fields) {
            $own[$record] = LivePresets::shown($own[$record] ?? [], $fields, array_filter($readOnly));
        }

        return $own;
    }

    /** Whether a field that has a live preset is read-only — known once {@see self::forRecords()} read its presets. */
    public static function isReadOnly(int $field): bool
    {
        return self::$readOnly[$field] ?? false;
    }

    /** A `default` record was written, or a record of unknown kind: the presets are read again. */
    public static function defaultWritten(int $recordId = 0): void
    {
        if ($recordId > 0 && isset(self::$records[$recordId]) && self::$records[$recordId]['user']) {
            return;
        }

        self::$presets = [];
        ++self::$generation;
    }

    /** A record moved, changed its kind, came or went: its node and kind are read again. */
    public static function recordChanged(int $recordId): void
    {
        unset(self::$records[$recordId]);
        self::$presets = [];
        ++self::$generation;
    }

    /** A stand that moves whenever a `default` record may have been written or a record changed its kind — for who keeps presets. */
    public static function generation(): int
    {
        return self::$generation;
    }

    /** A record's node and kind, as a read or a write of it just learnt them — a value written onto it next needs no new read. */
    public static function knowRecord(int $recordId, int $nodeId, bool $user): void
    {
        if ($recordId > 0) {
            self::$records[$recordId] = ['node' => $nodeId, 'user' => $user];
        }
    }

    /** Everything read again — for a check that changes the model under one request. */
    public static function forget(): void
    {
        self::$records  = [];
        self::$paths    = [];
        self::$presets  = [];
        self::$switchOn = null;
        self::$switchOwn = [];
        self::$readOnly = [];
        self::$anything = null;
        ++self::$generation;
    }

    /**
     * One short read decides whether anything can live: no node switched on and no read-only field preset, nothing — and every
     * record read after it costs nothing more until a write that could change it.
     */
    private static function anythingLives(): bool
    {
        $shape = Query::modelShapeWrites();

        if (self::$anything === null || self::$askedAt !== self::$generation || self::$askedShape !== $shape) {
            self::$askedAt    = self::$generation;
            self::$askedShape = $shape;
            self::$anything   = WpdbRecordRepository::anyPresetLives(self::SWITCH);
        }

        return self::$anything;
    }

    private static function watchShape(): void
    {
        $shape = Query::modelShapeWrites();

        if ($shape !== self::$shape) {
            self::$shape     = $shape;
            self::$paths     = [];
            self::$switchOn  = null;
            self::$switchOwn = [];
            self::$readOnly  = [];
        }
    }

    /** @param list<int> $ids */
    private static function readRecords(array $ids): void
    {
        global $wpdb;

        if ($ids === []) {
            return;
        }

        foreach (Query::rows('Knoten und Art von Saetzen fuer lebende Vorbelegungen lesen', $wpdb->prepare(
            'SELECT id, node_id, record_type, relation_id FROM ' . Schema::table('node_records') . ' WHERE id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')',
            ...$ids
        )) as $row) {
            self::$records[(int) $row['id']] = ['node' => (int) $row['node_id'], 'user' => (string) $row['record_type'] === 'user' && (int) $row['relation_id'] === 0];
        }

        foreach ($ids as $id) {
            self::$records[$id] ??= ['node' => 0, 'user' => false];
        }
    }

    /**
     * @param list<int> $nodes
     * @return array<int, list<int>> node → its ancestors and itself, root first
     */
    private static function pathsOf(array $nodes): array
    {
        $missing = array_values(array_filter($nodes, static fn (int $node): bool => ! isset(self::$paths[$node])));

        if ($missing !== []) {
            // The node reader keeps the model's nodes for the request; the path comes with each (Ancestry).
            foreach ((new WpdbNodeRepository())->byIds($missing) as $found) {
                self::$paths[$found->id] = $found->path;
            }
        }

        $out = [];

        foreach ($nodes as $node) {
            $path = self::$paths[$node] ?? (string) $node;
            $out[$node] = array_values(array_filter(array_map('intval', explode('.', $path))));
        }

        return $out;
    }

    /** @param list<int> $nodes */
    private static function readPresets(array $nodes): void
    {
        $missing = array_values(array_filter($nodes, static fn (int $node): bool => ! isset(self::$presets[$node])));

        if ($missing === []) {
            return;
        }

        foreach ($missing as $node) {
            self::$presets[$node] = [];
        }

        foreach (self::presetRows($missing) as $row) {
            $node  = (int) $row['node_id'];
            $field = (int) $row['relation_id'];
            $value = WpdbRecordRepository::rowOf($row);

            // One `default` record per node gives its presets; a second one of the same node does not mix in (D-653: the first counts).
            if (isset(self::$presets[$node][$field]) && self::$presets[$node][$field][0]->recordId !== $value->recordId) {
                continue;
            }

            self::$presets[$node][$field][] = $value;
        }
    }

    /**
     * Load time 22.12.: the preset rows of these nodes, kept between requests like the model's shape ({@see ShapeSnapshots}) —
     * the stamp moves with every write to the model, a `default` record's included, so a changed preset is read fresh.
     *
     * @param list<int> $nodes
     * @return list<array<string, mixed>>
     */
    private static function presetRows(array $nodes): array
    {
        sort($nodes);

        return array_values(ShapeSnapshots::remember('preset-rows:' . md5(implode(',', $nodes)), static fn (): array => WpdbRecordRepository::presetRowsOf($nodes)));
    }

    private static function readSwitch(): void
    {
        if (self::$switchOn !== null) {
            return;
        }

        self::$switchOwn = (new NodeProperties([self::SWITCH => NodeProperties::YES_NO]))->own((new WpdbSettingsRepository())->valuesNamed(self::SWITCH), self::SWITCH);
        self::$switchOn  = array_map(static fn (): bool => true, array_filter(self::$switchOwn));
    }

    /**
     * @param list<int> $fields
     * @return array<int, true>
     */
    private static function readOnlyOf(array $fields): array
    {
        global $wpdb;

        $missing = array_values(array_filter($fields, static fn (int $field): bool => ! isset(self::$readOnly[$field])));

        if ($missing !== []) {
            foreach ($missing as $field) {
                self::$readOnly[$field] = false;
            }

            foreach (Query::column('Schreibgeschuetzte Felder mit Vorbelegung lesen', $wpdb->prepare(
                'SELECT id FROM ' . Schema::table('relations') . ' WHERE read_only = 1 AND id IN (' . implode(',', array_fill(0, count($missing), '%d')) . ')',
                ...$missing
            )) as $id) {
                self::$readOnly[(int) $id] = true;
            }
        }

        $out = [];

        foreach ($fields as $field) {
            if (self::$readOnly[$field] ?? false) {
                $out[$field] = true;
            }
        }

        return $out;
    }
}
