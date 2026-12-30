<?php declare(strict_types=1);

namespace Taxmod\Core\Description;

/**
 * A link to a medium — file, image, private document or address — with the word that names it.
 *
 * @see docs/pakete/renderer-ereignisse/umsetzung-2026-11.md
 */
final class MediaLink implements Describes
{
    public function __construct(
        public readonly MediaLook $look,
        public readonly string $word,
        public readonly string $url = '',
        public readonly string $thumbnail = '',
        public readonly bool $newTab = true,
        public readonly string $state = '',
        /** Stands as the value of a field. */
        public readonly bool $asValue = false,
        /** Drawn as a small symbol with the word as its title — a datasheet beside a parts-list row (D-xxxx). */
        public readonly bool $asSymbol = false,
    ) {
    }

    public function asValue(): self
    {
        return new self($this->look, $this->word, $this->url, $this->thumbnail, $this->newTab, $this->state, true, $this->asSymbol);
    }

    public function asSymbol(): self
    {
        return new self($this->look, $this->word, $this->url, $this->thumbnail, $this->newTab, $this->state, $this->asValue, true);
    }

    public function toArray(): array
    {
        return ['media' => $this->look->value, 'word' => $this->word, 'url' => $this->url, 'thumbnail' => $this->thumbnail, 'new_tab' => $this->newTab, 'state' => $this->state, 'as_value' => $this->asValue, 'as_symbol' => $this->asSymbol];
    }
}
