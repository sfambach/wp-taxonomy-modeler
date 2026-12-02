<?php declare(strict_types=1);

namespace Taxmod\Core\Converter;

use Taxmod\Core\Exception\NotAValueOfThatType;
use Taxmod\Core\Model\TypedValue;
use Taxmod\Core\Service\KeyValues;

/**
 * The capacitor code printed on the part: two digits and a count of zeros in picofarad, `104` = 10 × 10⁴ pF = 100 nF; below 10 pF the
 * point is an «R», `4R7` = 4.7 pF.
 *
 * ⚠️ *[D-150](../../../docs/NewConcept/90-decision-log.md): «the capacitor gets a converter first — the value is in the input, since `104`
 * is printed on the part and someone wants to type it into a search and find it». Invertible, so it may read as well (D-076).*
 *
 * ⚠️ *A value with three significant digits (`1.05 nF`) or above 10⁶ in the last digit has no code; it is not rounded into one, because a
 * search on a rounded form answers wrong (D-076).*
 *
 * ```mermaid
 * flowchart LR
 *   B["0.0000001 F"] -->|× 10¹²| P["100000 pF"]
 *   P -->|10 · 10⁴| C["104"]
 * ```
 *
 * @see docs/NewConcept/90-decision-log.md D-150
 */
final class CapacitorCodeConverter implements QuantityConverter
{
    public const NAME = 'capacitor_code';

    /** Picofarad in the base unit. */
    private const PICO = 12;

    /** The largest count of zeros printed. */
    private const MOST_ZEROS = 6;

    public function name(): string
    {
        return self::NAME;
    }

    public function kind(): ConverterKind
    {
        return ConverterKind::Scale;
    }

    public function isInvertible(): bool
    {
        return true;
    }

    public function handles(): array
    {
        return [];
    }

    public function shown(TypedValue $value): string
    {
        return $this->codeFor((string) ($value->decimal ?? $value->int ?? '')) ?? '—';
    }

    public function codeFor(string $baseValue): ?string
    {
        if (preg_match('/^\d+(\.\d+)?$/', $baseValue) !== 1) {
            return null;
        }

        [$digits, $power] = self::significant(KeyValues::normal($baseValue));

        if ($digits === '' || strlen($digits) > 2) {
            return null;
        }

        $two   = str_pad($digits, 2, '0');
        $zeros = $power + self::PICO - (2 - strlen($digits));

        return match (true) {
            $zeros >= 0 && $zeros <= self::MOST_ZEROS => $two . $zeros,
            $zeros === -1                             => $two[0] . 'R' . $two[1],
            $zeros === -2                             => 'R' . rtrim($two, '0'),
            default                                   => null,
        };
    }

    public function written(string $characters, ?\Taxmod\Core\Model\SimpleType $type = null): TypedValue
    {
        $code = strtoupper(trim($characters));

        if (preg_match('/^(\d)(\d)([0-6])$/', $code, $m) === 1) {
            return TypedValue::ofDecimal(self::base($m[1] . $m[2], (int) $m[3]));
        }

        if (preg_match('/^(\d?)R(\d{1,2})$/', $code, $m) === 1 && ($m[1] !== '' || $m[2] !== '')) {
            $picofarad = ($m[1] === '' ? '0' : $m[1]) . '.' . $m[2];

            return TypedValue::ofDecimal(KeyValues::normal(KeyValues::multiply($picofarad, '0.' . str_repeat('0', self::PICO - 1) . '1')));
        }

        throw NotAValueOfThatType::submitted($characters, self::NAME);
    }

    /** `digits` × 10^`zeros` pF in the base unit. */
    private static function base(string $digits, int $zeros): string
    {
        return KeyValues::normal(KeyValues::multiply($digits . str_repeat('0', $zeros), '0.' . str_repeat('0', self::PICO - 1) . '1'));
    }

    /**
     * A positive decimal as its significant digits and the power of ten of the last one: `0.00000047` → [`47`, -8].
     *
     * @return array{0: string, 1: int}
     */
    private static function significant(string $decimal): array
    {
        [$whole, $part] = array_pad(explode('.', $decimal, 2), 2, '');
        $all    = ltrim($whole . $part, '0');
        $power  = -strlen($part);
        $digits = rtrim($all, '0');
        $power += strlen($all) - strlen($digits);

        return [$digits, $power];
    }
}
