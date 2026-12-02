<?php declare(strict_types=1);

namespace Taxmod\Core\Model;

/**
 * The records of one node with their raw values, as the model door hands them out — one class for every module (D-1644, S1).
 *
 * A value is the stored text: a number, a date, or the id of the record or node it points at. Stock, manufacturing and labels
 * each kept a copy of this class; they read through this one now.
 *
 * @see docs/NewConcept/90-decision-log.md D-1644
 */
final class RecordTable
{
    /** @param array<int, array<int, list<string>>> $records record id → relation id → values */
    public function __construct(private readonly array $records)
    {
    }

    /** @return list<int> */
    public function ids(): array
    {
        return array_keys($this->records);
    }

    public function has(int $recordId): bool
    {
        return isset($this->records[$recordId]);
    }

    public function first(int $recordId, int $relationId): ?string
    {
        return $this->records[$recordId][$relationId][0] ?? null;
    }

    /** @return list<string> */
    public function all(int $recordId, int $relationId): array
    {
        return $this->records[$recordId][$relationId] ?? [];
    }

    /** @return array<int, list<string>> relation id → values */
    public function valuesOf(int $recordId): array
    {
        return $this->records[$recordId] ?? [];
    }

    /** The same records with one value replaced — what a booking reads when it writes that value in the same step. */
    public function with(int $recordId, int $relationId, string $value): self
    {
        $records                         = $this->records;
        $records[$recordId][$relationId] = [$value];

        return new self($records);
    }
}
