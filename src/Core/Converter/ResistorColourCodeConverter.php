<?php declare(strict_types=1);

namespace Taxmod\Core\Converter;

use Taxmod\Core\Model\TypedValue;
use Taxmod\Core\Service\KeyValues;

/**
 * The colour rings of a resistor (IEC 60062): the significant digits, then the power of ten, then the tolerance — each ring a colour of
 * the master data «Farben» (D-1643). It draws and does not read: reading rings off a part in hand comes later (D-150).
 *
 * ⚠️ *Three value rings for up to two significant digits, four for three (an E96 value like 8.06 Ω) — INFERRED, not said by the
 * concept. The tolerance does not change the count: the converter knows no unit, so «1 % or finer» is no rule it could check. Without a tolerance in the record there is no tolerance ring. **A value or a
 * tolerance the data has no colour for gives no rings at all** — never a guessed one (Prüftor 02.12.).*
 *
 * ```mermaid
 * flowchart LR
 *   B["4700 Ω"] -->|47 · 10²| D["4 · 7 · 2"]
 *   T["±5 %"] --> R
 *   D -->|Farben| R["gelb violett rot gold"]
 * ```
 *
 * @see docs/NewConcept/90-decision-log.md D-1643
 */
final class ResistorColourCodeConverter implements QuantityConverter
{
    public const NAME = 'resistor_colour_code';

    private const LOWEST_POWER  = -2;
    private const HIGHEST_POWER = 9;

    public function name(): string
    {
        return self::NAME;
    }

    public function kind(): ConverterKind
    {
        return ConverterKind::Lookup;
    }

    public function isInvertible(): bool
    {
        return false;
    }

    public function handles(): array
    {
        return [];
    }

    /** No characters: the rings are drawn, not written (D-1643). */
    public function shown(TypedValue $value): string
    {
        return '';
    }

    public function codeFor(string $baseValue): ?string
    {
        return null;
    }

    public function written(string $characters, ?\Taxmod\Core\Model\SimpleType $type = null): TypedValue
    {
        throw new \LogicException(self::NAME . ' draws and does not read (D-076)');
    }

    /**
     * The rings of a value in its base unit, or `null` where the value or the tolerance has no colour in the table.
     *
     * @param  string|null $tolerance the record's tolerance in the base unit, positive (`0.05` for ±5 %); null without one
     * @return list<ColourBand>|null
     */
    public function bandsFor(string $baseValue, ?string $tolerance, ColourTable $table): ?array
    {
        if (preg_match('/^\d+(\.\d+)?$/', $baseValue) !== 1) {
            return null;
        }

        [$digits, $power] = self::significant(KeyValues::normal($baseValue));
        if ($digits === '' || strlen($digits) > 3) {
            return null;
        }

        $width = max(strlen($digits), 2);

        $power -= $width - strlen($digits);
        $digits = str_pad($digits, $width, '0');

        if ($power < self::LOWEST_POWER || $power > self::HIGHEST_POWER) {
            return null;
        }

        $bands = [];

        foreach ([...array_map('intval', str_split($digits)), $power] as $value) {
            $band = $table->forValue($value);

            if ($band === null) {
                return null;
            }

            $bands[] = $band;
        }

        if ($tolerance !== null) {
            $band = $table->forTolerance(KeyValues::normal($tolerance));

            if ($band === null) {
                return null;
            }

            $bands[] = $band;
        }

        return $bands;
    }

    /** @return array{0: string, 1: int} the significant digits and the power of ten of the last one: `4700` → [`47`, 2] */
    private static function significant(string $decimal): array
    {
        [$whole, $part] = array_pad(explode('.', $decimal, 2), 2, '');
        $all    = ltrim($whole . $part, '0');
        $digits = rtrim($all, '0');

        return [$digits, -strlen($part) + strlen($all) - strlen($digits)];
    }
}
