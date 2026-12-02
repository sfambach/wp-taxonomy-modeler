<?php declare(strict_types=1);

namespace Taxmod\Core\Converter;

/**
 * A converter for a quantity with prefix and unit: it maps the value in its base unit, never a part of it.
 *
 * ⚠️ *[D-219](../../../docs/NewConcept/90-decision-log.md): «`2k7` encodes number and prefix, so it hangs on `quantity`». The base value
 * is the one fact behind «100 nF» and «0.1 µF» alike; a code read from the number alone would give two codes for one capacitor.
 * It takes no simple type ({@see Converter::handles()} is empty), so no plain field is ever mapped by it.*
 *
 * ```mermaid
 * flowchart LR
 *   P["100 · nano · F"] -->|prefix and unit folded| B["0.0000001"]
 *   B -->|codeFor| C["104"]
 *   C -->|written, invertible only| B
 * ```
 *
 * @see docs/NewConcept/90-decision-log.md D-150
 */
interface QuantityConverter extends Converter
{
    /** The code of a value in its base unit, or `null` where this notation cannot write it — then nothing is added. */
    public function codeFor(string $baseValue): ?string;
}
