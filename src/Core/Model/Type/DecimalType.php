<?php declare(strict_types=1);

namespace Taxmod\Core\Model\Type;

use Taxmod\Core\Model\SimpleType;
use Taxmod\Core\Model\TypedValue;

/**
 * Exakte Dezimalzahlen, aus demselben Grund wie {@see IntType}
 * ([D-057](../../../../docs/NewConcept/90-decision-log.md)).
 *
 * @see docs/NewConcept/10-domain-core.md
 */
final class DecimalType extends SpecialisedType
{
    // ⚠️ **Dieselben Namen wie am Integer, im eigenen Typ** (Anforderung 3.3.3, sein Wort:
    // *«klassenname + attributname ist dann wieder eindeutig, beispiel int/double min/max»*).
    #[\Taxmod\Core\Model\NodeClass\Attribut(decimal: true, band: 'bounds')]
    public ?string $min = null;

    #[\Taxmod\Core\Model\NodeClass\Attribut(decimal: true, band: 'bounds')]
    public ?string $max = null;

    #[\Taxmod\Core\Model\NodeClass\Attribut(decimal: true, band: 'bounds')]
    public string $step = '1';

    public function type(): SimpleType
    {
        return SimpleType::Decimal;
    }

    public function nodeName(): string
    {
        return 'Decimal';
    }

    public function humanName(): string
    {
        return 'double';
    }

    public function column(): string
    {
        return 'value_decimal';
    }

    // ⚠️ *Ein Vorzeichen «+» und das deutsche Komma werden angenommen und beim Lesen weggerechnet. Gemessen am 2026-10-28, sein
    // Befund: «habe farad toleranz und kapa eingegeben aber wird nur toleranz angezeigt» — er tippte die Toleranz «-20» bis «+20»,
    // «+20» wurde abgewiesen, und Kapazität und Spannung danach kamen nie an.*
    /** Stefan 2026-12-02 «leerzeichen waren das problem beim preis also immer trim vorsehen»: spaces at the edge pass; valueFrom() trims them. */
    public function pattern(): ?string
    {
        return '\s*[+\-]?\d+([.,]\d+)?\s*';
    }

    public function inputMode(): ?string
    {
        return 'decimal';
    }

    public function hasBounds(): bool
    {
        return true;
    }

    /** Bleibt als die Zeichen, als die er ankam — eine Dezimalzahl wird nie ein Float (D-057). */
    public function valueFrom(string $characters): TypedValue
    {
        // D-1715: trimmed, protected spaces too (02.12. «Zahleingaben immer trimmen»), before the shape is asked.
        $characters = trim(str_replace(["\u{00A0}", "\u{202F}"], ' ', $characters));

        $this->mustMatchItsShape($characters);

        return TypedValue::ofDecimal(str_replace(',', '.', ltrim($characters, '+')));
    }
}
