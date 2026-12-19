<?php declare(strict_types=1);

namespace Taxmod\Core\Converter;

use Taxmod\Core\Model\SimpleType;
use Taxmod\Core\Model\TypedValue;

/**
 * A decimal written as a power where it is one: «10²⁴» for yotta's factor, «10⁻³» for milli's, «2¹⁰» for kibi's — anything else stays
 * the number as stored. Stefan 16.12.2026: the factors on the Logistik page «Einheiten» stood as 25 digits and cut the column; «Scientific
 * Notation ist eine gute Idee» and «ein Konverter könnte es auch sein» — chosen with `converter` at the field, never in a page's code.
 *
 * ```mermaid
 * flowchart LR
 *   V["stored decimal"] --> T{"1 and ≥ 3 zeros / 0.0…01 / 2^(10k)?"}
 *   T -- yes --> P["10ⁿ · 2ⁿ"]
 *   T -- no --> Z["the number as stored"]
 * ```
 *
 * ⚠️ *Display only (D-076): a person types the factor as a number, and a search runs against the number, never against «10²⁴».*
 *
 * @see docs/NewConcept/90-decision-log.md D-1784
 * @see docs/NewConcept/30-renderer.md R33a
 */
final class ScientificNotationConverter implements Converter
{
    public const NAME = 'scientific';

    private const SUPERSCRIPT = ['-' => '⁻', '0' => '⁰', '1' => '¹', '2' => '²', '3' => '³', '4' => '⁴', '5' => '⁵', '6' => '⁶', '7' => '⁷', '8' => '⁸', '9' => '⁹'];

    public function name(): string
    {
        return self::NAME;
    }

    public function kind(): ConverterKind
    {
        return ConverterKind::Format;
    }

    public function isInvertible(): bool
    {
        return false;
    }

    public function handles(): array
    {
        return [SimpleType::Decimal];
    }

    public function shown(TypedValue $value): string
    {
        $zahl = trim((string) ($value->decimal ?? ''));

        return self::power($zahl) ?? $zahl;
    }

    public function written(string $characters, ?SimpleType $type = null): TypedValue
    {
        throw new \LogicException(self::NAME . ' draws and does not read (D-076)');
    }

    /** «10ⁿ» from 10³ and 10⁻³ on, «2ⁿ» for 2¹⁰, 2²⁰ … 2⁶⁰; null for any other number. */
    public static function power(string $stored): ?string
    {
        if (preg_match('/^1(0{3,})(?:\.0*)?$/', $stored, $m) === 1) {
            return '10' . strtr((string) strlen($m[1]), self::SUPERSCRIPT);
        }

        if (preg_match('/^0\.(0{2,})1$/', $stored, $m) === 1) {
            return '10' . strtr((string) -(strlen($m[1]) + 1), self::SUPERSCRIPT);
        }

        if (preg_match('/^\d{4,}$/', $stored) === 1) {
            $n = (int) round(log((float) $stored, 2));

            if ($n >= 10 && $n < 63 && $n % 10 === 0 && $stored === (string) (1 << $n)) {
                return '2' . strtr((string) $n, self::SUPERSCRIPT);
            }
        }

        return null;
    }
}
