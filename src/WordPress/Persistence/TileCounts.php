<?php declare(strict_types=1);

namespace Taxmod\WordPress\Persistence;

/**
 * The counts (and sums) on tiles, kept until the data under them change (D-1198): a tile asks for its counts under a scope, the one
 * data class that writes that scope's table forgets them on every write. Forgetting raises the scope's generation, so every
 * cached count of the scope is gone with one small option write; old entries run out on their own.
 *
 * ```mermaid
 * flowchart LR
 *   T["tile: remember(scope, source, count)"] --> K{"cached under\nscope generation?"}
 *   K -->|yes| R["counts"]
 *   K -->|no| C["count() · store"] --> R
 *   W["data class writes"] --> F["forget(scope): generation + 1"]
 * ```
 *
 * @see docs/gestaltung-und-architektur.md
 */
final class TileCounts
{
    /** Every count read from the model's records: forgotten by every write to them. */
    public const MODEL = 'model';

    /** The print jobs table. */
    public const PRINT_JOBS = 'print_jobs';

    private const GENERATION = 'taxmod_tile_generation';

    private const PREFIX = 'taxmod_tiles_';

    /** *A safety net only: a write outside the data classes is seen after this at the latest.* */
    private const LIFETIME = HOUR_IN_SECONDS;

    /**
     * Scopes forgotten in this request and not counted since: a bulk write of a thousand rows raises the generation once
     * now and once more when the request ends, so a count taken by another request in between does not outlive the writes.
     *
     * @var array<string, true>
     */
    private static array $forgotten = [];

    /**
     * @param callable(): array<string, int|float> $count
     * @return array<string, int|float>
     */
    public static function remember(string $scope, string $source, callable $count): array
    {
        // Review 2026-11-17 (DB7): one entry per scope and source, the generation beside the counts — a key with the generation in
        // it left a new option behind after every write until it ran out, many a day with the hourly imports.
        $key        = self::key($scope, $source);
        $generation = self::generations()[$scope] ?? 0;
        $cached     = get_transient($key);

        if (is_array($cached) && ($cached['generation'] ?? null) === $generation && is_array($cached['counts'] ?? null)) {
            return $cached['counts'];
        }

        $counts = array_map(static fn (int|float|string $v): int|float => is_string($v) ? +$v : $v, $count());
        unset(self::$forgotten[$scope]);
        set_transient($key, ['generation' => $generation, 'counts' => $counts], self::LIFETIME);

        return $counts;
    }

    /**
     * D-1738: counts that name the nodes they read are kept until one of those nodes, or the model, changed — by the stamps of
     * D-1733 ({@see BlockStamps}), not by the generation every record write raises. A computed field written into one of these
     * nodes from another (D-1627) is a write in this node and counts. While this request has writes not yet stamped, nothing is
     * kept or read: the stamp would still be the old one.
     *
     * @param list<int> $nodes
     * @param callable(): array<string, int|float> $count
     * @return array<string, int|float>
     */
    public static function rememberFor(array $nodes, string $source, callable $count): array
    {
        if ($nodes === []) {
            return self::remember(self::MODEL, $source, $count);
        }

        sort($nodes);
        $key     = self::key('nodes:' . implode(',', $nodes), $source);
        $pending = BlockStamps::hasPending();
        $stamp   = BlockStamps::stampOf($nodes);
        $cached  = $pending ? false : get_transient($key);

        if (is_array($cached) && ($cached['stamp'] ?? null) === $stamp && is_array($cached['counts'] ?? null)) {
            return $cached['counts'];
        }

        $counts = array_map(static fn (int|float|string $v): int|float => is_string($v) ? +$v : $v, $count());

        if (! $pending) {
            set_transient($key, ['stamp' => $stamp, 'counts' => $counts], DAY_IN_SECONDS);
        }

        return $counts;
    }

    public static function forget(string $scope): void
    {
        if (isset(self::$forgotten[$scope])) {
            return;
        }

        self::raise($scope);
        self::$forgotten[$scope] = true;
        add_action('shutdown', static fn () => self::raise($scope));
    }

    private static function raise(string $scope): void
    {
        $generations         = self::generations();
        $generations[$scope] = ($generations[$scope] ?? 0) + 1;
        update_option(self::GENERATION, $generations, true);
    }

    private static function key(string $scope, string $source): string
    {
        return self::PREFIX . md5($scope . '|' . $source);
    }

    /** @return array<string, int> */
    private static function generations(): array
    {
        $stored = get_option(self::GENERATION, []);

        return is_array($stored) ? array_map('intval', $stored) : [];
    }
}
