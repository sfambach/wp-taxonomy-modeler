<?php declare(strict_types=1);

namespace Taxmod\Core\Listing;

/**
 * The one rule for what a search or a filter term matches (D-1357): «contains», ignoring case, and «*» stands for any
 * characters, none included. Nothing else is special — «?», «%» and «_» are what they are. His word 2026-11-14: «Als
 * Wildcard hätte ich gerne das Sternchen.» `assets/list-head.js` repeats this rule for the rows a page drew; SQL takes it
 * through {@see self::parts()} and {@see self::spellings()}.
 *
 * D-1378: what a keyboard cannot type is not needed to find it. Both sides are read in one spelling ({@see self::canonical()}):
 * «µ» is «u», «Ω» is «ohm», a space between a number and its unit does not count, and a decimal comma is a point — so «10 uf»,
 * «10uF» and «10 µF» are the same. His word 2026-11-15: *«ich kann nach 10 uf nicht suchen und micro zeichen kann ich nicht auf
 * der tastatur»*.
 *
 * «×» between two numbers is «x», and spaces around it do not count: «1 x 12», «1x12» and «1×12» are the same. His word
 * 2026-11-22: *«wenn ich im filter suche»* — «1 x 12» did not find the Buchsenleiste «1×12».
 *
 * D-1888 (replaces the part of D-1357 by which a term had to stand in one piece): the words of a term may stand in any order —
 * every word must be in the text, each word with its own «*». His choice 2026-12-29 («Ja, Reihenfolge egal»): «DIP-28 Speicher»
 * did not find «Speicher DIP-28 …». So that a number keeps its unit but not the next word, the space after a number goes only
 * before a unit (at most four letters, or a sign such as «%»): «10 uf» stays «10uf», «28 Speicher» stays two words.
 *
 * @see docs/NewConcept/90-decision-log.md D-1357, D-1378
 */
final class Wildcard
{
    /** The micro signs (U+00B5, Greek U+03BC) and the ohm signs (U+2126, Greek U+03A9 and its small letter) a search reads as typed. */
    private const SIGNS = ["\u{00B5}" => 'u', "\u{03BC}" => 'u', "\u{2126}" => 'ohm', "\u{03A9}" => 'ohm', "\u{03C9}" => 'ohm'];

    /** At most this many spellings of one piece go into SQL — a term with many numbers stays one short query. */
    private const MOST_SPELLINGS = 48;

    /** Whether `$text` holds every word of `$term`, in any order, each word's pieces between «*» in their order. An empty term matches everything. */
    public static function matches(string $text, string $term): bool
    {
        foreach (self::words($term) as $word) {
            if (! self::holdsWord($text, $word)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The words of a term in the search's spelling: «1 x 12» and «10 uf» are one word each, «DIP-28 Speicher» two. SQL ANDs one
     * LIKE group per word; `assets/list-head.js` splits the same way.
     *
     * @return list<string>
     */
    public static function words(string $term): array
    {
        return self::split(self::canonical($term));
    }

    /**
     * The same words as {@see self::words()}, as typed — for SQL, whose spellings start with the typed piece: «µF» alone must
     * still look for «µF», not only for «uf».
     *
     * @return list<string>
     */
    public static function typedWords(string $term): array
    {
        return self::split(self::glued(strtr($term, ["\u{00D7}" => 'x'])));
    }

    /** @return list<string> */
    private static function split(string $text): array
    {
        return array_values(array_filter(preg_split('/[\s\x{00A0}\x{2009}\x{202F}]+/u', trim($text)) ?: [], static fn (string $word): bool => $word !== ''));
    }

    /** «1 x 12» as «1x12», and the space after a number gone before its unit (at most four letters, or a sign). */
    private static function glued(string $text): string
    {
        $text = (string) preg_replace('/(?<=\d)[\s\x{00A0}\x{2009}\x{202F}]*[xX\x{00D7}][\s\x{00A0}\x{2009}\x{202F}]*(?=\d)/u', 'x', $text);

        return (string) preg_replace('/(\d)[\s\x{00A0}\x{2009}\x{202F}]+(?=\p{L}{1,4}(?!\p{L})|[^\p{L}\d\s\x{00A0}\x{2009}\x{202F}])/u', '$1', $text);
    }

    private static function holdsWord(string $text, string $word): bool
    {
        // N26 (Plan 2.0): a logic IC type also finds the same function in another family — «74HCT125» finds «74LS125».
        if (! str_contains($word, '*') && LogicPart::of($word) !== null && LogicPart::inText($text, $word)) {
            return true;
        }

        $at   = 0;
        $text = self::canonical($text);

        foreach (self::parts($word) as $part) {
            $part  = self::canonical($part);
            $found = $part === '' ? $at : mb_strpos($text, $part, $at);

            if ($found === false) {
                return false;
            }

            $at = $found + mb_strlen($part);
        }

        return true;
    }

    /**
     * The pieces of a term between its «*», empty ones dropped: SQL joins them, each escaped, with «%» into one LIKE.
     *
     * @return list<string>
     */
    public static function parts(string $term): array
    {
        return array_values(array_filter(explode('*', trim($term)), static fn (string $part): bool => $part !== ''));
    }

    /**
     * D-1378: the one spelling a search compares — lower case, «µ» → «u», «Ω» → «ohm», no space between a number and its unit
     * (at most four letters, or a sign), a comma between digits a point. `assets/list-head.js` repeats it.
     */
    public static function canonical(string $text): string
    {
        $text = self::glued(strtr(mb_strtolower($text), self::SIGNS));

        return (string) preg_replace('/(?<=\d),(?=\d)/u', '.', $text);
    }

    /**
     * D-1378: the ways a stored text may spell one piece, for SQL, which cannot read it in {@see self::canonical()}: with and without
     * the space after a number, «u» after a number also as either micro sign, «ohm» after a number also as either ohm sign, a decimal
     * point also as a comma. The piece itself always comes first.
     *
     * @return list<string>
     */
    public static function spellings(string $part): array
    {
        $spellings = [''];
        $chars     = mb_str_split(self::canonical($part));
        $count     = count($chars);

        for ($i = 0; $i < $count; $i++) {
            $char      = $chars[$i];
            $nachZahl  = $i > 0 && ctype_digit($chars[$i - 1]);
            $optionen  = [$char];

            if ($char === 'o' && implode('', array_slice($chars, $i, 3)) === 'ohm') {
                // *«ohm» wherever it stands — «10kohm» is «10 kΩ»; no word of the model holds «ohm» otherwise.*
                $optionen = ['ohm', "\u{03A9}", "\u{2126}"];
                $i       += 2;
            } elseif ($char === '.' && $nachZahl && ctype_digit($chars[$i + 1] ?? '')) {
                $optionen[] = ',';
            } elseif ($char === 'x' && $nachZahl && ctype_digit($chars[$i + 1] ?? '')) {
                // *«1x12» is also «1×12» and «1 x 12».*
                $optionen = ['x', "\u{00D7}", 'x ', "\u{00D7} "];
            } elseif ($char === 'u' && $nachZahl) {
                // *Only right after a number: «usb» stays «usb».*
                $optionen = ['u', "\u{00B5}", "\u{03BC}"];
            }

            if ($nachZahl && ! ctype_digit($char) && $char !== '.') {
                $optionen = [...$optionen, ...array_map(static fn (string $o): string => ' ' . $o, $optionen)];
            }

            $weiter = [];

            foreach ($spellings as $vorne) {
                foreach ($optionen as $option) {
                    $weiter[] = $vorne . $option;
                }
            }

            $spellings = array_slice($weiter, 0, self::MOST_SPELLINGS);
        }

        return array_values(array_unique([trim($part), ...$spellings]));
    }
}
