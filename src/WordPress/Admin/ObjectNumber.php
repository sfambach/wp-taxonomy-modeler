<?php declare(strict_types=1);

namespace Taxmod\WordPress\Admin;

use Taxmod\WordPress\Printing\LabelKinds;

/**
 * The number of a business object as every page shows it (D-1703): the letter of its kind, a dash, its record id — `M-12345` —
 * and, where it has a page, a link by the one link rule (D-1680, D-1682). The number is the record id (D-995) and is never
 * issued anew (D-340); the letter is the one its module registered for labels (D-1032, D-1632), so screen, label and scan
 * read the same code.
 *
 * ```mermaid
 * flowchart LR
 *   M["module: kind letter, record id, address"] --> N[ObjectNumber::link]
 *   K["taxmod_label_kinds<br/>letter → word"] --> N
 *   N -->|letter registered| C["«M-12345» as link, word as tooltip"]
 *   N -->|letter unknown| B["«12345» as link"]
 * ```
 *
 * @see docs/pakete/nummernkreise/nummernkreise.md
 */
final class ObjectNumber
{
    public const CSS_CLASS = 'taxmod-object-number';

    /** `K-12` for a registered letter, the bare id otherwise — a letter no module registered would not scan back. */
    public static function text(string $kind, int $record): string
    {
        return array_key_exists($kind, LabelKinds::all()) ? $kind . '-' . $record : (string) $record;
    }

    /** The number as a link to `$url` (no link when the address is empty), the kind's word as its tooltip. */
    public static function link(string $kind, int $record, string $url): string
    {
        $word = LabelKinds::all()[$kind] ?? '';
        $text = self::text($kind, $record);

        if ($url === '') {
            return '<span class="' . self::CSS_CLASS . '"' . ($word === '' ? '' : ' title="' . esc_attr($word) . '"') . '>' . esc_html($text) . '</span>';
        }

        return Link::to($url, $text, self::CSS_CLASS, $word);
    }
}
