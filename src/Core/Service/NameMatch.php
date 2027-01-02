<?php declare(strict_types=1);

namespace Taxmod\Core\Service;

/**
 * Which of the things a field can take a name means — for `taxmod/resolve-names`, so a caller writes «DO-201» or «°C» without
 * reading siblings for their ids (night run 02.01.2027: three to five reads per material only to find ids).
 *
 * A name matches exactly (case, spaces at the ends ignored) or, failing that, loosely (only letters and digits compared);
 * a match counts only when it is the one candidate. Anything else answers without id and with the candidates that contain
 * the name, so the caller sees why — never a guess.
 */
final class NameMatch
{
    public const MAX_CANDIDATES = 5;

    /**
     * @param array<int, string> $candidates id => name
     * @return array{id: int|null, word: string|null, candidates: list<array{id: int, word: string}>}
     */
    public static function of(array $candidates, string $name): array
    {
        $exact = self::norm($name);
        $loose = self::loose($name);

        foreach ([static fn (string $w): bool => self::norm($w) === $exact, static fn (string $w): bool => $loose !== '' && self::loose($w) === $loose] as $test) {
            $hits = array_filter($candidates, $test);

            if (count($hits) === 1) {
                return ['id' => (int) array_key_first($hits), 'word' => (string) reset($hits), 'candidates' => []];
            }

            if (count($hits) > 1) {
                return ['id' => null, 'word' => null, 'candidates' => self::listed($hits)];
            }
        }

        $near = $loose === '' ? [] : array_filter($candidates, static fn (string $w): bool => str_contains(self::loose($w), $loose));

        return ['id' => null, 'word' => null, 'candidates' => self::listed($near)];
    }

    private static function norm(string $s): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($s)));
    }

    private static function loose(string $s): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}°Ωµ]+/u', '', mb_strtolower($s));
    }

    /**
     * @param array<int, string> $hits
     * @return list<array{id: int, word: string}>
     */
    private static function listed(array $hits): array
    {
        $out = [];

        foreach (array_slice($hits, 0, self::MAX_CANDIDATES, true) as $id => $word) {
            $out[] = ['id' => (int) $id, 'word' => $word];
        }

        return $out;
    }
}
