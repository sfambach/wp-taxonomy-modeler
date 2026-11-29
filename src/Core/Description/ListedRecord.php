<?php declare(strict_types=1);

namespace Taxmod\Core\Description;

/**
 * One record of a reference list that stands as a block of its own instead of as a table row (D-1594): its fields below each
 * other, and what the row could do — look at the record, take it from the list — at its head.
 *
 * @see docs/pakete/ladezeit/konzept.md
 */
final class ListedRecord implements Describes
{
    public function __construct(
        public readonly Describes $fields,
        public readonly ?Describes $acts,
    ) {
    }

    public function toArray(): array
    {
        return ['listed_record' => $this->fields->toArray(), 'acts' => $this->acts?->toArray()];
    }
}
