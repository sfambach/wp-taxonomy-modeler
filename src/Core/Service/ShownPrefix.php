<?php declare(strict_types=1);

namespace Taxmod\Core\Service;

/**
 * D-1772: a unit value is shown in the prefix that fits its size — «256 Kibit» rather than «262144 bit», «1 MiB» rather than
 * «1048576 Byte». Only the shown words change; the stored number and prefix stay as they are, and a stored text never uses this.
 *
 * ```mermaid
 * flowchart LR
 *   V["number × prefix"] --> R{"1 ≤ |n| < step?"}
 *   R -- yes --> K["kept as stored"]
 *   R -- no --> P["largest allowed prefix of the same family not above the value"]
 * ```
 *
 * ⚠️ *Only when the stored number is out of range: «25 cm» stays «25 cm», «0,91″» stays «0,91″». Out of range, a unit without offset
 * whose quantity's reference unit takes prefixes is shown in that unit (Stefan 15.12.: «262144 bit» → «32 KiB»); °C never becomes K. The family of the
 * stored prefix decides the steps — binary (Ki, Mi, Gi: 1024ⁿ) or decimal (k, M, m, µ: 1000ⁿ); a prefix such as c or h never comes in
 * by itself. Without a stored prefix the unit's allowed list decides: binary only where every allowed prefix is binary (Byte).*
 *
 * @see docs/NewConcept/90-decision-log.md D-1772
 */
final class ShownPrefix
{
    /**
     * The numbers and the prefix to show, or `null` to keep what is stored.
     *
     * @param list<string>                                        $numbers the stored numbers of the part (one, or two for a range)
     * @param array{id: int, factor: string, symbol: string}|null $stored  the stored prefix
     * @param list<array{id: int, factor: string, symbol: string}> $allowed the prefixes the unit offers (all of them when it names none)
     * @param bool                                                 $named   whether the unit names its allowed prefixes
     * @return array{numbers: list<string>, symbol: string}|null
     */
    public static function of(array $numbers, ?array $stored, array $allowed, bool $named): ?array
    {
        if ($numbers === [] || count($numbers) > 2 || $allowed === []) {
            return null;
        }

        if (self::fits($numbers, $stored, $allowed, $named)) {
            return null;
        }

        $faktor  = $stored === null ? 1.0 : (float) $stored['factor'];
        $binaer  = self::binaryFamily($stored, $allowed, $named);
        $groesst = max(array_map(static fn (string $zahl): float => abs((float) $zahl), $numbers));

        $basis     = $groesst * $faktor;
        $kandidaten = [['id' => 0, 'factor' => 1.0, 'symbol' => '']];

        foreach ($allowed as $praefix) {
            $f = (float) $praefix['factor'];

            if ($f > 0.0 && ($binaer ? self::isBinary($f) : self::isDecimalStep($f))) {
                $kandidaten[] = ['id' => $praefix['id'], 'factor' => $f, 'symbol' => $praefix['symbol']];
            }
        }

        usort($kandidaten, static fn (array $a, array $b): int => $a['factor'] <=> $b['factor']);

        // *The largest step not above the value; below every step the smallest one (0,0001 F → 100 µF, with µ allowed).*
        $wahl = $kandidaten[0];

        foreach ($kandidaten as $kandidat) {
            if ($basis / $kandidat['factor'] >= 1.0 - 1e-9) {
                $wahl = $kandidat;
            }
        }

        if (($stored['id'] ?? 0) === $wahl['id']) {
            return null;
        }

        return [
            'numbers' => array_map(static fn (string $zahl): string => self::rounded((float) $zahl * $faktor / $wahl['factor']), $numbers),
            'symbol'  => $wahl['symbol'],
        ];
    }

    /**
     * Whether the stored number already reads well: 1 ≤ |n| < 1000 (1024 for a binary prefix), or zero.
     *
     * @param list<string>                                         $numbers
     * @param array{id: int, factor: string, symbol: string}|null  $stored
     * @param list<array{id: int, factor: string, symbol: string}> $allowed
     */
    public static function fits(array $numbers, ?array $stored, array $allowed, bool $named): bool
    {
        if ($numbers === []) {
            return true;
        }

        $schritt = self::binaryFamily($stored, $allowed, $named) ? 1024.0 : 1000.0;
        $groesst = max(array_map(static fn (string $zahl): float => abs((float) $zahl), $numbers));

        return $groesst === 0.0 || ($groesst >= 1.0 && $groesst < $schritt);
    }

    /** The number as it reads in the reference unit: × the stored prefix × the unit's factor (rounded only once it is shown). */
    public static function inReference(string $number, ?array $stored, string $unitFactor): string
    {
        return KeyValues::normal(sprintf('%.15F', (float) $number * ($stored === null ? 1.0 : (float) $stored['factor']) * (float) $unitFactor));
    }

    /** @param list<array{id: int, factor: string, symbol: string}> $allowed */
    private static function binaryFamily(?array $stored, array $allowed, bool $named): bool
    {
        return $stored !== null
            ? self::isBinary((float) $stored['factor'])
            : ($named && $allowed !== [] && array_filter($allowed, static fn (array $p): bool => ! self::isBinary((float) $p['factor'])) === []);
    }

    private static function isBinary(float $factor): bool
    {
        if ($factor < 1024.0) {
            return false;
        }

        $n = log($factor, 1024);

        return abs($n - round($n)) < 1e-9;
    }

    private static function isDecimalStep(float $factor): bool
    {
        $n = log10($factor) / 3;

        return abs($n - round($n)) < 1e-9;
    }

    /** At most three places after the point, without trailing zeros: 465.661 rather than 465.66128730773926. */
    public static function rounded(float $number): string
    {
        return KeyValues::normal(sprintf('%.3F', round($number, 3)));
    }
}
