<?php declare(strict_types=1);

namespace Taxmod\Core\Scheduling;

/**
 * The last moments a server cron called in, and what follows from them (D-1623): its measured beat, whether «server only»
 * may be chosen, and whether the beat has gone missing.
 *
 * ```mermaid
 * flowchart LR
 *   C["server cron calls wp-cron.php"] --> R["recorded(): one more moment"]
 *   R --> I["interval(): median gap"]
 *   I --> A["allowsServerOnly(): ≤ 5 min"]
 *   I --> M["missed(): more than 3 beats silent"]
 * ```
 *
 * @see docs/NewConcept/90-decision-log.md
 */
final class ServerBeats
{
    /** Enough moments for a median that one late call does not move. */
    public const KEPT = 5;
    /** A call within a minute of the last one is the same beat, so a busy cron does not write on every call. */
    public const SAME_BEAT_SECONDS = 60;
    /** The mail fetch beats every 5 minutes; a cron a little late on that still counts as 5 minutes. */
    public const SERVER_ONLY_MAX_SECONDS = 6 * 60;
    public const MISSED_BEATS = 3;

    /** @param list<int> $moments Unix seconds, oldest first. */
    private function __construct(private readonly array $moments)
    {
    }

    /** @param array<mixed> $stored Whatever the option held; anything but a positive whole number is dropped. */
    public static function of(array $stored): self
    {
        $moments = array_values(array_filter(array_map('intval', array_filter($stored, 'is_numeric')), static fn (int $moment): bool => $moment > 0));
        sort($moments);

        return new self(array_slice($moments, -self::KEPT));
    }

    public function recorded(int $now): self
    {
        $last = $this->last();

        if ($last !== null && $now - $last < self::SAME_BEAT_SECONDS) {
            return $this;
        }

        return self::of([...$this->moments, $now]);
    }

    /** @return list<int> */
    public function moments(): array
    {
        return $this->moments;
    }

    public function last(): ?int
    {
        return $this->moments === [] ? null : $this->moments[array_key_last($this->moments)];
    }

    /** Seconds between two calls, the median of the gaps; null before the second call. */
    public function interval(): ?int
    {
        $gaps = [];

        for ($i = 1, $count = count($this->moments); $i < $count; $i++) {
            $gaps[] = $this->moments[$i] - $this->moments[$i - 1];
        }

        if ($gaps === []) {
            return null;
        }

        sort($gaps);
        $middle = intdiv(count($gaps), 2);

        return count($gaps) % 2 === 1 ? $gaps[$middle] : intdiv($gaps[$middle - 1] + $gaps[$middle], 2);
    }

    public function allowsServerOnly(): bool
    {
        $interval = $this->interval();

        return $interval !== null && $interval <= self::SERVER_ONLY_MAX_SECONDS;
    }

    /** No call for more than three of its own beats — or none measured at all. */
    public function missed(int $now): bool
    {
        $last = $this->last();
        $interval = $this->interval();

        return $last === null || $interval === null || $now - $last > self::MISSED_BEATS * $interval;
    }

    /** What is in force: «server only» falls back to the page views while the server beat is missing. */
    public function effective(CronClockMode $chosen, int $now): CronClockMode
    {
        return $chosen === CronClockMode::ServerOnly && $this->missed($now) ? CronClockMode::ServerAndWordPress : $chosen;
    }
}
