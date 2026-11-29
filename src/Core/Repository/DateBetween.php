<?php declare(strict_types=1);

namespace Taxmod\Core\Repository;

/**
 * The days `from` to `to`, both included, as a condition of {@see RecordRepository::recordsWhere()} — the records of a
 * node dated in a window, read by id instead of the whole node (Live-Check 53: the stock's period view read its whole book).
 *
 * @see docs/NewConcept/10-domain-core.md
 */
final class DateBetween
{
    public const OP = 'between';

    private function __construct(public readonly string $from, public readonly string $to)
    {
    }

    /** @throws \InvalidArgumentException for a day that is not `Y-m-d` or a window that ends before it starts */
    public static function of(string $from, string $to): self
    {
        foreach ([$from, $to] as $day) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);

            if ($parsed === false || $parsed->format('Y-m-d') !== $day) {
                throw new \InvalidArgumentException('Not a day (Y-m-d): ' . $day);
            }
        }

        if ($to < $from) {
            throw new \InvalidArgumentException('The window ends before it starts: ' . $from . ' to ' . $to);
        }

        return new self($from, $to);
    }

    /** @return array{field: int, op: string, values: list<string>} */
    public function on(int $field): array
    {
        return ['field' => $field, 'op' => self::OP, 'values' => [$this->from, $this->to]];
    }

    /** Whether a stored date or date-time falls on one of the days; what is no date at all never does. */
    public function contains(?string $stored): bool
    {
        $day = substr(trim((string) $stored), 0, 10);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) === 1 && $day >= $this->from && $day <= $this->to;
    }
}
