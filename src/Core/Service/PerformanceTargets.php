<?php declare(strict_types=1);

namespace Taxmod\Core\Service;

/**
 * The performance targets of D-1692 and the one place that says which kind of call a page is — booking, list or record page.
 *
 * ```mermaid
 * flowchart LR
 *   C["call: page, switches, wrote?"] --> K{kindOf}
 *   K -->|action that wrote| B["booking ≤ 500 ms"]
 *   K -->|page with a record switch| R["record page ≤ 1 500 ms"]
 *   K -->|other page| L["list ≤ 1 000 ms"]
 *   K -->|action that only read| N["no target"]
 * ```
 *
 * Measured as `ms − b` (without loading WordPress and the plugins), judged on the median of the last seven days of a page with
 * at least three calls; one slow call alone is no breach.
 *
 * @see docs/NewConcept/90-decision-log.md D-1692
 */
final class PerformanceTargets
{
    public const BOOKING = 'booking';
    public const LIST    = 'list';
    public const RECORD  = 'record';

    /** @var array<string, int> kind → target in ms */
    public const TARGET_MS = [self::BOOKING => 500, self::LIST => 1000, self::RECORD => 1500];

    /** Fewer calls than this in the seven days say nothing about a page. */
    public const MIN_CALLS = 3;

    /** How many days are judged. */
    public const DAYS = 7;

    /**
     * Switches (D-1482 addendum) that open one record — a material, an order, a record, a node — instead of a list.
     * INFERRED from the switches the ring showed live on 03.12.; `bedarf` and `kauf` (one demand, one purchase in the Einkauf)
     * measured live on 05.12. as lists although they open one record.
     */
    private const RECORD_SWITCHES = ['thing', 'auftrag', 'record', 'taxmod_node', 'taxmod_open_record', 'bedarf', 'kauf'];

    /**
     * The kind of a call, or null for an action that wrote nothing (a search, a fragment): D-1692 names a target for writing
     * actions only.
     */
    public static function kindOf(string $page, string $switches, bool $wrote): ?string
    {
        if (str_starts_with($page, 'action:')) {
            return $wrote ? self::BOOKING : null;
        }

        $named = $switches === '' ? [] : explode(',', $switches);

        return array_intersect($named, self::RECORD_SWITCHES) === [] ? self::LIST : self::RECORD;
    }

    public static function targetOf(string $kind): int
    {
        return self::TARGET_MS[$kind] ?? throw new \InvalidArgumentException('No performance target for «' . $kind . '».');
    }
}
