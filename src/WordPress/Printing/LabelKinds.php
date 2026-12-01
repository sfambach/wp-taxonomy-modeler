<?php declare(strict_types=1);

namespace Taxmod\WordPress\Printing;

/**
 * The kinds of label code the modules register (D-1632): a letter in front of the record id and the word for it. The
 * modeller knows none of its own; the stock module registers place, box, material, copy and lot.
 *
 * ```mermaid
 * flowchart LR
 *   L["Lager: O · K · M · E · P"] -->|taxmod_label_kinds| K[LabelKinds::all]
 *   X["any module: its letter"] -->|taxmod_label_kinds| K
 *   K --> S["Scanner: read the code, name its kind"]
 * ```
 *
 * @see docs/pakete/etikettenarten/umzug.md
 */
final class LabelKinds
{
    /** `(array<string, string> $kinds)`: letter (one of A–Z) → the word for its kind, translated by the module. */
    public const FILTER = 'taxmod_label_kinds';

    /** @return array<string, string> letter → word, only single upper-case letters with a word */
    public static function all(): array
    {
        $given = apply_filters(self::FILTER, []);
        $kinds = [];

        foreach (is_array($given) ? $given : [] as $letter => $word) {
            if (is_string($letter) && preg_match('/^[A-Z]$/', $letter) === 1 && is_string($word) && trim($word) !== '') {
                $kinds[$letter] = $word;
            }
        }

        return $kinds;
    }
}
