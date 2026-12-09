<?php declare(strict_types=1);

namespace Taxmod\WordPress\Persistence;

/**
 * The state of the data a `taxmod/record` block is drawn from (D-919): per node the last chronicle row that changed one of
 * its records, and one stamp for everything else (nodes, fields, settings, a record moved or gone). A block keeps the nodes
 * its request had read when it was drawn; it is drawn again only when one of them, or the model, changed since.
 *
 * ```mermaid
 * flowchart LR
 *   W["Chronik-Zeile"] -->|Satz| N["Stempel des Knotens"]
 *   W -->|sonst| M["Stempel des Modells"]
 *   B["Block"] -->|gelesene Knoten| S["max(Knoten) + Modell"]
 * ```
 *
 * ⚠️ *INFERRED: two requests writing at the same moment may lose one node's raise in the option; the block's key also holds
 * the day, so such a drawing is renewed by the next day at the latest (D-919: «nicht so schlimm, wenn die Daten mal eine
 * Stunde oder so veraltet sind»).*
 */
final class BlockStamps
{
    public const OPTION = 'taxmod_block_stamps';

    /** @var list<array{0: int, 1: int, 2: string, 3: string}> chronicle row, owner, owner kind, what */
    private static array $pending = [];

    private static bool $hooked = false;

    /** @var array<int, true> */
    private static array $reading = [];

    public static function noteWrite(int $row, int $owner, string $kind, string $what): void
    {
        self::$pending[] = [$row, $owner, $kind, $what];

        if (! self::$hooked && function_exists('add_action')) {
            self::$hooked = true;
            add_action('shutdown', [self::class, 'flush']);
        }
    }

    /** Whether this request wrote rows that have not raised their nodes' stamps yet (D-1738). */
    public static function hasPending(): bool
    {
        return self::$pending !== [];
    }

    /** At the end of an act and of the request: the rows written so far raise their nodes' stamps, in one read and one write. */
    public static function flush(): void
    {
        global $wpdb;

        if (self::$pending === []) {
            return;
        }

        $pending      = self::$pending;
        self::$pending = [];
        $stamps       = self::stamps();
        $records      = [];

        foreach ($pending as [$row, $owner, $kind, $what]) {
            if ($owner > 0 && in_array($kind, ['record', 'record_value'], true) && $what !== 'record moved') {
                $records[$owner] = max($records[$owner] ?? 0, $row);
            } else {
                $stamps['model'] = max($stamps['model'], $row);
            }
        }

        if ($records !== []) {
            $ids   = array_keys($records);
            $nodes = [];

            foreach ((array) $wpdb->get_results($wpdb->prepare(
                'SELECT id, node_id FROM ' . Schema::table('node_records') . ' WHERE id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')',
                ...$ids
            ), ARRAY_A) as $r) {
                $nodes[(int) $r['id']] = (int) $r['node_id'];
            }

            foreach ($records as $record => $row) {
                // A record that is gone named a node no longer known here: everything is drawn again.
                if (isset($nodes[$record])) {
                    $stamps['nodes'][$nodes[$record]] = max($stamps['nodes'][$nodes[$record]] ?? 0, $row);
                } else {
                    $stamps['model'] = max($stamps['model'], $row);
                }
            }
        }

        update_option(self::OPTION, $stamps, true);
    }

    /**
     * The nodes whose records this request has read so far. A drawing keeps all of them, not only its own: what the request
     * read before may sit in a memory of the renderer, and a second block would not read it again.
     *
     * @return list<int>
     */
    public static function nodesRead(): array
    {
        return array_keys(self::$reading);
    }

    public static function noteRead(int $node): void
    {
        if ($node > 0) {
            self::$reading[$node] = true;
        }
    }

    /** @param list<int> $nodes */
    public static function stampOf(array $nodes): string
    {
        $stamps = self::stamps();
        $last   = 0;

        foreach ($nodes as $node) {
            $last = max($last, $stamps['nodes'][$node] ?? 0);
        }

        return $stamps['model'] . ':' . $last;
    }

    /** @return array{model: int, nodes: array<int, int>} */
    private static function stamps(): array
    {
        $stamps = get_option(self::OPTION, null);

        // Before the first write after the update: the whole chronicle is the model's stamp, so every older drawing is renewed once.
        if (! is_array($stamps)) {
            $stamps = ['model' => (int) WpdbChangelog::stamp(), 'nodes' => []];
            add_option(self::OPTION, $stamps, '', true);

            return $stamps;
        }

        return ['model' => (int) ($stamps['model'] ?? 0), 'nodes' => array_map('intval', (array) ($stamps['nodes'] ?? []))];
    }
}
