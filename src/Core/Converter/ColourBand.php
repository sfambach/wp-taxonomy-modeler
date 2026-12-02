<?php declare(strict_types=1);

namespace Taxmod\Core\Converter;

/**
 * One ring of a colour code: the colour a browser draws and the colour's name from the master data (D-1643).
 *
 * @see docs/NewConcept/90-decision-log.md D-1643
 */
final class ColourBand
{
    public function __construct(
        /** `#rrggbb`. */
        public readonly string $colour,
        /** The colour's own word from the master data «Farben» (`AR-2`: a label stored in the model, never a code string). */
        public readonly string $name,
    ) {
    }
}
