<?php declare(strict_types=1);

namespace Taxmod\WordPress\Persistence;

/**
 * The raw values of a large node, kept between requests until anything in the model is written ([D-1744](../../../docs/NewConcept/90-decision-log.md); Stefan 12.12. 01:27, card
 * «Ja, Tabellen-Cache je Knoten»).
 *
 * ⚠️ *Live 12.12.: «Eingebucht» 4,6 s, «Angekommen» 3,6 s — each streamed about ten whole nodes (Bestellpositionen 36 886 rows,
 * Posten 24 773, Bestellungen 24 744, …) again, 1–1,4 s in the database alone on the hosting server. A node's rows do not change
 * between two clicks unless somebody writes; then the chronicle has a new row.*
 *
 * Rules:
 * - **Valid under the chronicle's stamp** (the changelog's MAX(id), as {@see WpdbChangelog::stamp()}), this modeller version and the
 *   generation of {@see ShapeSnapshots}. Kept per node, one file each, overwritten.
 * - **Followed through the chronicle window** (load time 22.12., {@see ChronicleWindow}): when only user records were written since,
 *   a node none of whose records changed keeps its file; a node with a few changed records reads only those again. Anything else
 *   written since — a node, a field, a setting, a default record, a write beside the chronicle — and the file is read anew.
 * - **Made anew at least every {@see KEEP_SECONDS}**, whatever the window says.
 * - **Never while this request has written** ({@see Query::modelWrites()}): it may see its own rows not yet committed.
 * - **Stored only when the stamp did not move while the rows were read**: a write in between would have been half seen.
 * - **Never a node that holds a confidential value** (D-1514): the rows here are opened, and the file must not hold them.
 * - Only nodes with many records: a small one is read faster than its file.
 * - Switch `taxmod_node_snapshots` = `0` turns it off; every read goes to the database as before (D-1611).
 *
 * The rows are the stored values, not stock: what a page works out from them is still worked out on every call (D-956).
 *
 * ```mermaid
 * flowchart LR
 *   R["records(node)"] --> S{"file under\nthe same stamp?"}
 *   S -->|yes| H["rows from the file"]
 *   S -->|no| D["rows from the database"] --> W{"stamp unchanged,\nnothing confidential,\nlarge?"}
 *   W -->|yes| F["write the file"]
 * ```
 */
final class NodeSnapshots
{
    public const SWITCH = 'taxmod_node_snapshots';

    /** From so many records a node is kept. */
    public const MIN_RECORDS = 500;

    /** `apply_filters(MIN_FILTER, MIN_RECORDS)`: the threshold — the check lowers it to try a small test node. */
    public const MIN_FILTER = 'taxmod_node_snapshots_min_records';

    private const FORMAT = 2;

    /** A file older than this is read anew in full (in doubt: fresh). */
    public const KEEP_SECONDS = 900;

    /** More changed records than this in one node: the whole node is read again. */
    public const MAX_PATCH = 200;

    /** @var array<int, true> nodes this request followed through the window with a fresh read of their changed records */
    private static array $patched = [];

    private const GUARD = "<?php exit; ?>\n";

    /** @var array<int, true> nodes this request took from their file */
    private static array $hits = [];

    /**
     * @param callable(): array<int, array<int, list<string>>> $read the node's raw values from the database
     * @param (callable(list<int>): array<int, array<int, list<string>>>)|null $readRecords the raw values of these records, as far
     *        as they are records of this node now
     * @return array<int, array<int, list<string>>>
     */
    public static function remember(int $node, callable $read, ?callable $readRecords = null): array
    {
        $dir = self::usable() ? self::dir() : null;

        if ($dir === null || $node <= 0) {
            return $read();
        }

        [$stamp, $chronicle] = self::stamp();
        $file  = $dir . '/node-' . $node . '-' . substr(md5(self::secret() . '|' . $node), 0, 12) . '.php';
        $kept  = self::load($file, $node, $stamp);

        if ($kept !== null && $kept['since'] >= time() - self::KEEP_SECONDS) {
            $window  = ChronicleWindow::between($kept['chronicle'], $chronicle);
            $changed = $window === null ? null : array_keys($window['records'][$node] ?? []);

            if ($changed === []) {
                BlockStamps::noteRead($node);
                self::$hits[$node] = true;

                return $kept['rows'];
            }

            if ($changed !== null && $readRecords !== null && count($changed) <= self::MAX_PATCH) {
                $rows = $kept['rows'];
                $now  = $readRecords($changed);

                foreach ($changed as $record) {
                    unset($rows[$record]);
                }

                foreach ($now as $record => $values) {
                    $rows[$record] = $values;
                }

                ksort($rows);
                BlockStamps::noteRead($node);
                self::$patched[$node] = true;

                if (self::stamp() === [$stamp, $chronicle] && ! self::holdsConfidential($now)) {
                    self::store($dir, $file, ['format' => self::FORMAT, 'node' => $node, 'stamp' => $stamp, 'chronicle' => $chronicle, 'since' => $kept['since'], 'rows' => $rows]);
                }

                return $rows;
            }
        }

        $rows = $read();

        if (count($rows) >= (int) apply_filters(self::MIN_FILTER, self::MIN_RECORDS) && self::stamp() === [$stamp, $chronicle] && ! self::holdsConfidential($rows)) {
            self::store($dir, $file, ['format' => self::FORMAT, 'node' => $node, 'stamp' => $stamp, 'chronicle' => $chronicle, 'since' => time(), 'rows' => $rows]);
        }

        return $rows;
    }

    /** @return list<int> the nodes this request followed through the chronicle window, reading only their changed records */
    public static function patched(): array
    {
        return array_keys(self::$patched);
    }

    /** @return list<int> the nodes this request took from their file — for the page times */
    public static function hits(): array
    {
        return array_keys(self::$hits);
    }

    private static function usable(): bool
    {
        return function_exists('wp_upload_dir')
            && get_option(self::SWITCH, '1') !== '0'
            && Query::modelWrites() === 0;
    }

    /**
     * Read anew each time (one small statement): a snapshot is as current as a read from the database at that moment, so the
     * nodes of one page do not mix an older stamp with newer rows.
     *
     * @return array{0: string, 1: int} this modeller and the generation, and the chronicle's stamp
     */
    private static function stamp(): array
    {
        global $wpdb;

        // ⚠️ *Past the request's memory of statements ({@see Query::value()} keeps an answer until this request writes): another
        // request's write must show here.*
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT (SELECT MAX(id) FROM ' . Schema::table('changelog') . ") AS c, (SELECT option_value FROM {$wpdb->options} WHERE option_name = %s) AS g",
            ShapeSnapshots::GENERATION
        ), ARRAY_A);

        return [\Taxmod\WordPress\Plugin::VERSION . ':' . (string) ($row['g'] ?? '0'), (int) ($row['c'] ?? 0)];
    }

    /** The folder, made once with its guards; null when it cannot be written. */
    private static function dir(): ?string
    {
        $base = wp_upload_dir(null, false);

        if (! empty($base['error']) || ! is_string($base['basedir'] ?? null) || $base['basedir'] === '') {
            return null;
        }

        $dir = rtrim($base['basedir'], '/') . '/taxmod-cache';

        if (! is_dir($dir) && ! wp_mkdir_p($dir)) {
            return null;
        }

        if (! is_file($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
            @file_put_contents($dir . '/index.php', "<?php // Silence is golden.\n");
        }

        return is_writable($dir) ? $dir : null;
    }

    private static function secret(): string
    {
        return function_exists('wp_salt') ? wp_salt('auth') : (defined('AUTH_KEY') ? (string) AUTH_KEY : 'taxmod');
    }

    /** @return array{chronicle: int, since: int, rows: array<int, array<int, list<string>>>}|null */
    private static function load(string $file, int $node, string $stamp): ?array
    {
        if (! is_file($file)) {
            return null;
        }

        $text = @file_get_contents($file);

        if (! is_string($text) || ! str_starts_with($text, self::GUARD)) {
            return null;
        }

        $kept = @unserialize(substr($text, strlen(self::GUARD)), ['allowed_classes' => false]);

        return is_array($kept) && ($kept['format'] ?? null) === self::FORMAT && ($kept['node'] ?? null) === $node && ($kept['stamp'] ?? null) === $stamp
            && is_int($kept['chronicle'] ?? null) && is_int($kept['since'] ?? null) && is_array($kept['rows'] ?? null)
            ? ['chronicle' => $kept['chronicle'], 'since' => $kept['since'], 'rows' => $kept['rows']] : null;
    }

    /** @param array<string, mixed> $kept */
    private static function store(string $dir, string $file, array $kept): void
    {
        $temp = $dir . '/.tmp-' . bin2hex(random_bytes(6));

        if (@file_put_contents($temp, self::GUARD . serialize($kept), LOCK_EX) === false) {
            @unlink($temp);

            return;
        }

        if (! @rename($temp, $file)) {
            @unlink($temp);
        }
    }

    /** @param array<int, array<int, list<string>>> $rows */
    private static function holdsConfidential(array $rows): bool
    {
        $edges = \Taxmod\WordPress\Privacy\FieldSeal::confidentialRelations();

        if ($edges === []) {
            return false;
        }

        foreach ($rows as $values) {
            foreach ($values as $relation => $_) {
                if (isset($edges[$relation])) {
                    return true;
                }
            }
        }

        return false;
    }
}
