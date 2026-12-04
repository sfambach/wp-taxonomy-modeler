<?php declare(strict_types=1);

namespace Taxmod\Core\Service;

/**
 * Which existing records look like the one about to be made: the same identifier, or a similar name — one rule for a module's
 * «create» dialog and for the MCP, as {@see SimilarFields} is for fields (Idealbild W1-06, item 4).
 *
 * ```mermaid
 * flowchart LR
 *   C["candidate: values of the chosen fields"] --> I["identifier fields: key per value"]
 *   C --> N["name fields: one name key"]
 *   E["existing records under a root"] --> I
 *   E --> N
 *   I -- "same key" --> R["reason identifier, score 1"]
 *   N -- "similarity ≥ threshold" --> S["reason name, score 0..1"]
 *   R --> O["identifier first, then best name"]
 *   S --> O
 * ```
 *
 * ⚠️ *The rule knows no field by meaning: the caller says which fields count as identifiers and which make up the name. A part
 * number, a supplier's article number or a contact's name are the caller's words, never this class's.*
 *
 * ⚠️ *The threshold, the minimum identifier length and the separators an identifier drops are assumptions of this build, not
 * decided (listed in the report of the build).*
 *
 * @see docs/NewConcept/90-decision-log.md
 */
final class SimilarRecords
{
    public const REASON_IDENTIFIER = 'identifier';

    public const REASON_NAME = 'name';

    /** From here on a name counts as similar, unless the caller gives its own threshold. */
    public const NAME_THRESHOLD = 0.85;

    /** An identifier shorter than this after normalising is not compared — «1» or «A» would match half a catalogue. */
    public const MIN_IDENTIFIER = 3;

    /** Letters with a mark, spelled without it — umlauts and ß spelled out, as {@see SimilarFields::folded()} does. */
    private const FOLD = [
        'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'æ' => 'ae', 'œ' => 'oe', 'ø' => 'o', 'å' => 'a',
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ā' => 'a', 'ă' => 'a', 'ą' => 'a',
        'ç' => 'c', 'ć' => 'c', 'č' => 'c', 'ď' => 'd', 'đ' => 'd',
        'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ē' => 'e', 'ė' => 'e', 'ę' => 'e', 'ě' => 'e',
        'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ī' => 'i', 'į' => 'i', 'ı' => 'i',
        'ł' => 'l', 'ľ' => 'l', 'ĺ' => 'l', 'ñ' => 'n', 'ń' => 'n', 'ň' => 'n',
        'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ō' => 'o', 'ő' => 'o',
        'ŕ' => 'r', 'ř' => 'r', 'ś' => 's', 'š' => 's', 'ş' => 's', 'ș' => 's', 'ť' => 't', 'ţ' => 't', 'ț' => 't',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ū' => 'u', 'ů' => 'u', 'ű' => 'u', 'ų' => 'u',
        'ý' => 'y', 'ÿ' => 'y', 'ź' => 'z', 'ż' => 'z', 'ž' => 'z', 'µ' => 'u',
    ];

    /**
     * @param array<int, list<string>>             $candidate        field id → the values typed for the record about to be made
     * @param list<int>                            $identifierFields fields whose values identify a record; compared as one pool, so a
     *                                                               number typed into the other identifier field is found too
     * @param list<int>                            $nameFields       fields whose first values, joined, make up the name
     * @param array<int, array<int, list<string>>> $existing         record id → field id → its values
     * @param float                                $threshold        0..1, from where a name counts as similar
     * @return list<array{record: int, reason: string, score: float, field: int, value: string, title: string}> identifier
     *         matches first, then names best first; `field` and `value` say what matched, `title` is the record's own name
     *         (else its first identifier)
     */
    public function among(array $candidate, array $identifierFields, array $nameFields, array $existing, float $threshold = self::NAME_THRESHOLD, int $limit = 20): array
    {
        $threshold = max(0.0, min(1.0, $threshold));
        $wantedIds = [];

        foreach ($identifierFields as $field) {
            foreach ($candidate[$field] ?? [] as $value) {
                $key = self::identifierKey($value);

                if (strlen($key) >= self::MIN_IDENTIFIER) {
                    $wantedIds[$key] = true;
                }
            }
        }

        $wantedName = self::nameKey(self::joinedName($candidate, $nameFields));
        $wantedRun  = self::nameKey(self::joinedName($candidate, $nameFields), false);
        $found      = [];

        foreach ($existing as $record => $fields) {
            $title = self::titleOf($fields, $identifierFields, $nameFields);
            $match = $wantedIds === [] ? null : self::identifierMatch($fields, $identifierFields, $wantedIds);

            if ($match !== null) {
                $found[] = ['record' => (int) $record, 'reason' => self::REASON_IDENTIFIER, 'score' => 1.0, 'field' => $match[0], 'value' => $match[1], 'title' => $title];

                continue;
            }

            if ($wantedName === '') {
                continue;
            }

            $name  = self::joinedName($fields, $nameFields);
            $score = max(self::nameSimilarity($wantedName, self::nameKey($name), $threshold), self::nameSimilarity($wantedRun, self::nameKey($name, false), $threshold));

            if ($score >= $threshold && $score > 0.0) {
                $found[] = ['record' => (int) $record, 'reason' => self::REASON_NAME, 'score' => round($score, 3), 'field' => $nameFields[0], 'value' => $name, 'title' => $title];
            }
        }

        usort($found, static fn (array $a, array $b): int => [$a['reason'] !== self::REASON_IDENTIFIER, $b['score'], $a['record']] <=> [$b['reason'] !== self::REASON_IDENTIFIER, $a['score'], $b['record']]);

        return array_slice($found, 0, max(1, $limit));
    }

    /** Lower case, marks folded, spaces, dashes, dots, slashes and underscores dropped, signs at either end trimmed: «LM-317 T.» is «lm317t». */
    public static function identifierKey(string $value): string
    {
        $folded = strtr(mb_strtolower(trim($value)), self::FOLD);
        $joined = (string) preg_replace('/[\s\-\x{2010}-\x{2015}\x{2212}_.\/\\\\]+/u', '', $folded);

        return (string) preg_replace('/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', $joined);
    }

    /**
     * Lower case, marks folded, apostrophes dropped, other signs a space, words sorted: «Müller, Hans-Peter» is «hans mueller
     * peter». Unsorted, the words stay in their order and are run together — «DIP-8» and «DIP8» are then one, which sorting the
     * words «dip» and «8» apart would hide; a name is compared both ways and the better counts.
     */
    public static function nameKey(string $name, bool $sorted = true): string
    {
        $folded = strtr(mb_strtolower($name), self::FOLD);
        $folded = (string) preg_replace('/[\'\x{2018}\x{2019}`´]+/u', '', $folded);
        $words  = preg_split('/[^\p{L}\p{N}]+/u', $folded, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (! $sorted) {
            return implode('', $words);
        }

        sort($words, SORT_STRING);

        return implode(' ', $words);
    }

    /**
     * 1 for the same key, else one minus the edit distance per character of the longer. Keys whose lengths alone rule out
     * `$atLeast` are not measured — the length difference is the least the edit distance can be.
     */
    public static function nameSimilarity(string $a, string $b, float $atLeast = 0.0): float
    {
        if ($a === '' || $b === '') {
            return 0.0;
        }

        if ($a === $b) {
            return 1.0;
        }

        $longer = max(strlen($a), strlen($b));

        if (1 - abs(strlen($a) - strlen($b)) / $longer < $atLeast) {
            return 0.0;
        }

        return max(0.0, 1 - levenshtein($a, $b) / $longer);
    }

    /**
     * @param array<int, list<string>> $fields
     * @param list<int>                $identifierFields
     * @param array<string, true>      $wanted
     * @return array{0: int, 1: string}|null the field and the stored value that matched
     */
    private static function identifierMatch(array $fields, array $identifierFields, array $wanted): ?array
    {
        foreach ($identifierFields as $field) {
            foreach ($fields[$field] ?? [] as $value) {
                if (isset($wanted[self::identifierKey($value)])) {
                    return [$field, $value];
                }
            }
        }

        return null;
    }

    /**
     * @param array<int, list<string>> $fields
     * @param list<int>                $nameFields
     */
    private static function joinedName(array $fields, array $nameFields): string
    {
        $parts = [];

        foreach ($nameFields as $field) {
            $first = trim((string) ($fields[$field][0] ?? ''));

            if ($first !== '') {
                $parts[] = $first;
            }
        }

        return implode(' ', $parts);
    }

    /**
     * @param array<int, list<string>> $fields
     * @param list<int>                $identifierFields
     * @param list<int>                $nameFields
     */
    private static function titleOf(array $fields, array $identifierFields, array $nameFields): string
    {
        $name = self::joinedName($fields, $nameFields);

        if ($name !== '') {
            return $name;
        }

        foreach ($identifierFields as $field) {
            $first = trim((string) ($fields[$field][0] ?? ''));

            if ($first !== '') {
                return $first;
            }
        }

        return '';
    }
}
