<?php declare(strict_types=1);

namespace Taxmod\Core\Listing;

/**
 * A logic IC of the 74/54 series read from one word: maker prefix, series, logic family, function number, package suffix — so a
 * search finds the same function in every family. His word 2026-12-23 (Plan 2.0, N26): *«74125 wurde nicht gefunden, wenn ich
 * 74 HCT 125 eingebe»*. A search for «74HCT125» also finds «74125», «SN74LS125N» or «74HC125D»; the exact one ranks first (it
 * holds the searched word, {@see SearchRank}), the others are marked as another family, since level and supply may differ.
 * Nothing is ever replaced on its own.
 *
 * A single-gate type keeps its gate count in the number (74AHCT1G125 is «1g125», not «125»); CD4000 types are no 74/54 type.
 *
 * The family is read from the type only (the model's «Logikfamilie» may be empty); no field of its own (thread «Materialnamen»,
 * 23.12.: the type holds the full order number).
 */
final class LogicPart
{
    /** The logic families a type may name between series and number, «» for the original TTL. */
    private const FAMILIES = ['', 'l', 'h', 's', 'ls', 'as', 'als', 'f', 'c', 'hc', 'hct', 'hcu', 'ac', 'act', 'acq', 'ahc', 'ahct',
        'lv', 'lvc', 'lvx', 'lvq', 'alvc', 'avc', 'auc', 'aup', 'abt', 'bct', 'fct', 'vhc', 'vhct', 'lcx'];

    /** @return array{series: string, family: string, number: string}|null */
    public static function of(string $word): ?array
    {
        $word = mb_strtolower(trim($word));

        if (preg_match('/^[a-z]{0,3}(74|54)([a-z]{0,4}?)((?:[123]g)?\d{2,5})[a-z]{0,3}\d{0,3}$/', $word, $teile) !== 1
            || ! in_array($teile[2], self::FAMILIES, true)) {
            return null;
        }

        return ['series' => $teile[1], 'family' => $teile[2], 'number' => $teile[3]];
    }

    /**
     * The words a stored text may hold for the same function in another family — for SQL, which cannot read a word as a type.
     *
     * @return list<string>
     */
    public static function alike(string $term): array
    {
        $teil = self::of($term);

        return $teil === null ? [] : array_map(static fn (string $family): string => $teil['series'] . $family . $teil['number'], self::FAMILIES);
    }

    /** Whether `$text` holds a word of the same series and function number as the type `$term`. */
    public static function inText(string $text, string $term): bool
    {
        return self::found($text, $term) !== [];
    }

    /** Whether `$text` holds the function of `$term` only in another family — not the searched type itself. */
    public static function otherFamily(string $text, string $term): bool
    {
        $teil = self::of($term);

        if ($teil === null) {
            return false;
        }

        $families = array_column(self::found($text, $term), 'family');

        return $families !== [] && ! in_array($teil['family'], $families, true);
    }

    /** @return list<array{series: string, family: string, number: string}> */
    private static function found(string $text, string $term): array
    {
        $teil = self::of($term);

        if ($teil === null) {
            return [];
        }

        $treffer = [];

        foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text)) ?: [] as $word) {
            $anderer = $word === '' ? null : self::of($word);

            if ($anderer !== null && $anderer['series'] === $teil['series'] && $anderer['number'] === $teil['number']) {
                $treffer[] = $anderer;
            }
        }

        return $treffer;
    }
}
