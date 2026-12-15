<?php declare(strict_types=1);

namespace Taxmod\Core\Description;

/**
 * A value to read, not to change.
 *
 * @see docs/pakete/renderer-ereignisse/umsetzung-2026-11.md
 */
final class ShownValue implements Describes
{
    public function __construct(
        public readonly string $text,
        public readonly ValueKind $kind = ValueKind::Text,
        /** Where a jump leads, or the language of code. */
        public readonly string $target = '',
        /** Der Farbwert (`#rrggbb`) des verwiesenen Satzes, als Kästchen davor — leer ohne. */
        public readonly string $colour = '',
        /** @var list<\Taxmod\Core\Converter\ColourBand> D-1643: the colour rings after the word — empty without. */
        public readonly array $bands = [],
        /** D-1771: the value in the reference unit of its quantity, what a table sorts by — empty without. */
        public readonly string $sortKey = '',
    ) {
    }

    public function toArray(): array
    {
        return ['shown' => $this->kind->value, 'text' => $this->text, 'target' => $this->target] + ($this->colour === '' ? [] : ['colour' => $this->colour])
            + ($this->bands === [] ? [] : ['bands' => array_map(static fn (\Taxmod\Core\Converter\ColourBand $b): array => ['colour' => $b->colour, 'name' => $b->name], $this->bands)])
            + ($this->sortKey === '' ? [] : ['sort' => $this->sortKey]);
    }
}
