<?php declare(strict_types=1);

namespace Taxmod\Core\Service;

/**
 * D-1629: the time entries of one object read as totals — per kind and in all, a running entry counted up to now, a settled one
 * left out of what is still open. Pure: the entries come in, nothing is read or written here.
 *
 * ```mermaid
 * flowchart LR
 *   E["entries: kind, start, end, seconds, settled"] --> O{"settled?"}
 *   O -->|no| K["open: per kind + total"]
 *   O -->|yes| A["all: per kind + total"]
 *   E --> R["running: no end, a start"]
 * ```
 *
 * @see docs/NewConcept/90-decision-log.md D-1629
 */
final class TimeLog
{
    /** @param list<array{id: int, kind: string, start: ?string, end: ?string, seconds: float, person: int, settled: int, info?: string}> $entries */
    public function __construct(private readonly array $entries)
    {
    }

    /** The entry of this person that runs (a start, no end), or null. */
    public function runningOf(int $person): ?array
    {
        foreach ($this->entries as $entry) {
            if ($entry['person'] === $person && $entry['start'] !== null && $entry['end'] === null) {
                return $entry;
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>> every entry that runs (a start, no end), whoever runs it */
    public function running(): array
    {
        return array_values(array_filter($this->entries, static fn (array $e): bool => $e['start'] !== null && $e['end'] === null));
    }

    /**
     * @param string $now UTC «Y-m-d H:i:s», for a running entry
     * @return array<string, float> kind => seconds, the key '' holds the total
     */
    public function totals(string $now, bool $openOnly = false): array
    {
        $out = ['' => 0.0];

        foreach ($this->entries as $entry) {
            if ($openOnly && $entry['settled'] !== 0) {
                continue;
            }

            $seconds = $entry['seconds'] + ($entry['start'] !== null && $entry['end'] === null ? self::between($entry['start'], $now) : 0.0);
            $out[$entry['kind']] = ($out[$entry['kind']] ?? 0.0) + $seconds;
            $out['']            += $seconds;
        }

        return $out;
    }

    /** @return list<int> the entries no settlement has taken yet, of one kind when named */
    public function unsettled(?string $kind = null): array
    {
        return array_values(array_map(static fn (array $e): int => $e['id'], array_filter($this->entries, static fn (array $e): bool => $e['settled'] === 0 && ($kind === null || $e['kind'] === $kind))));
    }

    /**
     * Stefan 2026-12-18 «Schritte werden untereinander angezeigt»: the entries of one kind, the oldest first — the lines under a
     * step's row. An entry without a start (a typed time) stands by its id, which grows with time.
     *
     * @return list<array{id: int, kind: string, start: ?string, end: ?string, seconds: float, person: int, settled: int, info?: string}>
     */
    public function entriesOf(string $kind): array
    {
        $of = array_values(array_filter($this->entries, static fn (array $e): bool => $e['kind'] === $kind));
        usort($of, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        return $of;
    }

    /** Stefan 2026-12-18 «vorbelegt aus vorangegangenen»: the info of the newest entry of a kind that has one, '' when none has. */
    public function lastInfo(string $kind): string
    {
        $info = '';

        foreach ($this->entriesOf($kind) as $entry) {
            $info = ($entry['info'] ?? '') !== '' ? (string) $entry['info'] : $info;
        }

        return $info;
    }

    /** The entry by its id, or null when it is not one of this object's. */
    public function entry(int $id): ?array
    {
        foreach ($this->entries as $entry) {
            if ($entry['id'] === $id) {
                return $entry;
            }
        }

        return null;
    }

    public static function between(string $from, string $to): float
    {
        $a = strtotime($from . ' UTC');
        $b = strtotime($to . ' UTC');

        return $a === false || $b === false ? 0.0 : (float) max(0, $b - $a);
    }
}
