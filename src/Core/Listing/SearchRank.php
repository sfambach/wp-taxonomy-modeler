<?php declare(strict_types=1);

namespace Taxmod\Core\Listing;

/**
 * The order of a record chooser's search hits (D-1587): a hit whose own word holds the searched word whole comes first, then one
 * where a part of its word starts with it, then one that only contains it; its node's name counts as part of the word, as the
 * list shows it; a hit found only through another field last. Equal ones: the shorter word first, else as found.
 *
 * ⚠️ *Live-Check 63b (Prüftor 30.11.): «Stiftleiste» showed an OLED and a card slot on places 3 and 4, «0603» its real 0603 parts
 * only from place 6 — the hits came in the order the database found them.*
 *
 * @see docs/NewConcept/90-decision-log.md D-1587
 */
final class SearchRank
{
    /**
     * @param list<int>          $ids   the hits as found
     * @param array<int, string> $words record id → the word shown for it
     * @param list<string>       $terms the searched words, lower case
     * @param array<int, string> $places record id → the name of its node, shown beside the word and counted with it (Live-Check 64)
     * @return list<int>
     */
    public static function ordered(array $ids, array $words, array $terms, array $places = []): array
    {
        $score = [];

        foreach ($ids as $place => $id) {
            $word       = mb_strtolower((string) ($words[$id] ?? ''));
            $shown      = trim($word . ' · ' . mb_strtolower((string) ($places[$id] ?? '')), ' ·');
            $score[$id] = [-self::points($shown, $terms), mb_strlen($word), $place];
        }

        usort($ids, static fn (int $a, int $b): int => $score[$a] <=> $score[$b]);

        return $ids;
    }

    /** @param list<string> $terms */
    private static function points(string $word, array $terms): int
    {
        $points = 0;

        foreach ($terms as $term) {
            $quoted = preg_quote($term, '/');
            $points += match (true) {
                $term === ''                                                 => 0,
                (bool) preg_match('/(?<![\p{L}\p{N}])' . $quoted . '(?![\p{L}\p{N}])/u', $word) => 3,
                (bool) preg_match('/(?<![\p{L}\p{N}])' . $quoted . '/u', $word) => 2,
                str_contains($word, $term)                                   => 1,
                default                                                      => 0,
            };
        }

        return $points;
    }
}
