<?php declare(strict_types=1);

namespace Taxmod\Core\Http;

/**
 * A web API's limits as a rule for every call (his wish 2026-12-05 «als genereller Punkt … in die API für API-Calls»):
 * a least gap between two calls and a most per day, counted under a name of the module's choosing. The one rule of
 * every API module instead of a copy each (eBay's CallBudget, the supplier modules' throttles).
 *
 * The day is UTC, as most suppliers count it. This only decides; {@see LimitedTransport} keeps the state and waits.
 *
 * @see docs/NewConcept/90-decision-log.md D-1713
 */
final class CallLimit
{
    /**
     * @param string $name   the counter, e.g. `farnell` or `ebay-trading`
     * @param float  $gap    seconds at least between two calls (2 a second: 0.5), 0 for none
     * @param int    $perDay calls at most per day, 0 for no limit
     */
    public function __construct(public readonly string $name, public readonly float $gap = 0.0, public readonly int $perDay = 0)
    {
    }

    /** At most `$perSecond` calls a second and `$perDay` a day. */
    public static function perSecond(string $name, float $perSecond, int $perDay = 0): self
    {
        return new self($name, $perSecond > 0.0 ? 1.0 / $perSecond : 0.0, $perDay);
    }

    /** Seconds the API is left alone after it answered «too many» (HTTP 429) — it is not asked again at once. */
    public const BUSY_PAUSE = 60.0;

    /**
     * What to do before the next call.
     *
     * @param array{day?: string, count?: int, last?: float, until?: float} $state the state after the last call
     * @return array{allowed: bool, why: string, wait: float, state: array{day: string, count: int, last: float, until: float}}
     *         the wait in seconds and the state to keep once the call is made; not allowed when the day is used up
     *         (`why` = `day`) or the API said «too many» a moment ago (`busy`)
     */
    public function next(array $state, string $today, float $now): array
    {
        $count = ($state['day'] ?? '') === $today ? (int) ($state['count'] ?? 0) : 0;
        $last  = (float) ($state['last'] ?? 0.0);
        $until = (float) ($state['until'] ?? 0.0);
        $kept  = ['day' => $today, 'count' => $count, 'last' => $last, 'until' => $until];

        if ($until > $now) {
            return ['allowed' => false, 'why' => 'busy', 'wait' => 0.0, 'state' => $kept];
        }

        if ($this->perDay > 0 && $count >= $this->perDay) {
            return ['allowed' => false, 'why' => 'day', 'wait' => 0.0, 'state' => $kept];
        }

        $wait = max(0.0, $last + $this->gap - $now);

        return ['allowed' => true, 'why' => '', 'wait' => $wait, 'state' => ['day' => $today, 'count' => $count + 1, 'last' => $now + $wait, 'until' => 0.0]];
    }

    /**
     * The state after the API answered «too many»: left alone for {@see BUSY_PAUSE}.
     *
     * @param array{day?: string, count?: int, last?: float, until?: float} $state
     * @return array{day: string, count: int, last: float, until: float}
     */
    public function busy(array $state, float $now): array
    {
        return ['day' => (string) ($state['day'] ?? ''), 'count' => (int) ($state['count'] ?? 0), 'last' => (float) ($state['last'] ?? 0.0), 'until' => $now + self::BUSY_PAUSE];
    }
}
