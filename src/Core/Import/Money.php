<?php declare(strict_types=1);

namespace Taxmod\Core\Import;

use Taxmod\Core\Exception\WriteRefused;

/**
 * Decimal strings as whole units of the model's own precision, so prices add up without float drift. ⚠️ *D-1663 (after
 * D-057): an amount is read with any number of places and never refused for them — a price each of «0.219667» broke the
 * inbox on 2026-12-02. The scale is the ten places the model stores a decimal with; a place beyond them is one the model
 * could not keep either, so it is rounded there. Rounding for the eye happens only where an amount is shown.*
 *
 * @see docs/pakete/import/konzept.md §3.6
 */
final class Money
{
    public const PLACES = 10;
    public const SCALE = 10_000_000_000;

    /** The largest whole part that still fits the units in a 64-bit integer. */
    private const WHOLE_DIGITS = 8;

    public static function toUnits(?string $amount): ?int
    {
        if ($amount === null || trim($amount) === '') {
            return null;
        }

        if (preg_match('/^(-)?0*(\d+)(?:\.(\d+))?$/', trim($amount), $match) !== 1) {
            throw WriteRefused::because('not a decimal amount: ' . $amount);
        }

        if (strlen($match[2]) > self::WHOLE_DIGITS) {
            throw WriteRefused::because('amount too large: ' . $amount);
        }

        $digits = str_pad($match[3] ?? '', self::PLACES + 1, '0');
        $fraction = (int) substr($digits, 0, self::PLACES) + ((int) $digits[self::PLACES] >= 5 ? 1 : 0);
        $units = (int) $match[2] * self::SCALE + $fraction;

        return $match[1] === '-' ? -$units : $units;
    }

    /** «12.5», «0.219667», «3» — trailing zeros dropped, as the model shows them anyway. */
    public static function format(int $units): string
    {
        $text = sprintf('%s%d.%0' . self::PLACES . 'd', $units < 0 ? '-' : '', intdiv(abs($units), self::SCALE), abs($units) % self::SCALE);

        return rtrim(rtrim($text, '0'), '.');
    }
}
