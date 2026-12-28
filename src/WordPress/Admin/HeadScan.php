<?php declare(strict_types=1);

namespace Taxmod\WordPress\Admin;

use Taxmod\Core\Renderer\ScanCode;
use Taxmod\WordPress\Draw\ScanButton;

/**
 * The scan field in the head of every Taxmod page (Stefan 2026-12-28, «Scan-Modul zentral in den Kopf», drawing
 * /mnt/project-files/kopf-scanfeld/breit.png and schmal.png): one input with the camera button between the message field and the
 * version. A hand scanner (USB, Bluetooth — a keyboard, D-1206) needs no click into it; `assets/head-scan.js` catches its fast keys
 * anywhere outside a field.
 *
 * Where a code goes:
 *
 * ```mermaid
 * flowchart LR
 *   S["scan · camera · Enter"] --> T{"visible target on the page takes the code?"}
 *   T -- yes --> P["into the process field (Einbuchen, Umbuchen …)"]
 *   T -- no --> G["GET to the module's find page"]
 *   G --> O{"records"}
 *   O -- one --> R[open it]
 *   O -- several or by name --> L[list of hits]
 * ```
 *
 * The modeller draws the field and routes on the page; what a code or a name finds and where it opens is the modules' (filter
 * {@see self::URL_FILTER} for the find page, {@see self::FIND_FILTER} for hits by name, `taxmod_scan_links` for where a record opens).
 * Without a module that answers the head stays as it was.
 */
final class HeadScan
{
    /** A module's find page; the head sends the code there as {@see self::FIELD}. Empty: no scan field in the head. */
    public const URL_FILTER = 'taxmod_head_scan_url';

    /**
     * Hits for a typed name on the find page: each module adds its records,
     * `list<array{kind: string, title: string, url: string, meta?: string}>` — the find page groups them by `kind`.
     */
    public const FIND_FILTER = 'taxmod_head_find';

    /** The query key of the scanned or typed text. */
    public const FIELD = 'taxmod_code';

    /** The id of the head's input; the script and the camera find it by it. */
    public const INPUT_ID = 'taxmod-head-scan-code';

    /** The marker of a process field a scan goes into ({@see self::target()}). */
    public const TARGET_ATTRIBUTE = 'data-taxmod-scan-target';

    /** The field for {@see ListPage::heading()}; '' while no module offers a find page. Escaped. */
    public static function markup(): string
    {
        $url = (string) apply_filters(self::URL_FILTER, '');

        if ($url === '') {
            return '';
        }

        $hidden = '';
        $query  = (string) wp_parse_url($url, PHP_URL_QUERY);
        parse_str($query, $pairs);

        foreach ($pairs as $key => $value) {
            if (is_string($value) && $key !== self::FIELD) {
                $hidden .= '<input type="hidden" name="' . esc_attr((string) $key) . '" value="' . esc_attr($value) . '">';
            }
        }

        $word  = __('Scan or search …', 'taxmod');
        $input = '<input type="search" id="' . esc_attr(self::INPUT_ID) . '" name="' . esc_attr(self::FIELD) . '" class="taxmod-head-scan-input"'
            . ' autocomplete="off" enterkeyhint="search" placeholder="' . esc_attr($word) . '" aria-label="' . esc_attr($word) . '"'
            . ' title="' . esc_attr__('Scan a label, an EAN or a distributor\'s code, or type a name or a number', 'taxmod') . '">';

        return '<form method="get" class="taxmod-head-scan" role="search" action="' . esc_url(strtok($url, '?') ?: admin_url('admin.php')) . '">'
            . $hidden . ScanButton::around($input, self::INPUT_ID, ScanCode::Text->value, true) . '</form>';
    }

    /**
     * A process field that takes a scan instead of the head (Einbuchen's place, Umbuchen's material …): `$inner` wrapped and marked
     * with the codes it takes — label letters («O», «K», «M» …) and `gtin` for an EAN. Only a visible target takes a code; the one
     * last touched wins, else the first still empty. Escaped where `$inner` is.
     *
     * @param list<string> $takes
     */
    public static function target(string $inner, array $takes): string
    {
        $takes = array_values(array_filter(array_map(static fn (string $take): string => trim($take), $takes), static fn (string $take): bool => $take !== ''));

        if ($takes === [] || $inner === '') {
            return $inner;
        }

        return '<span class="taxmod-scan-target" ' . self::TARGET_ATTRIBUTE . '="' . esc_attr(implode(' ', $takes)) . '">' . $inner . '</span>';
    }

    /** The words of `assets/head-scan.js`. */
    public static function words(): array
    {
        return [
            /* translators: %s: the scanned code */
            'taken' => __('Scanned «%s» into the field', 'taxmod'),
            /* translators: %s: the scanned code */
            'none'  => __('«%s» fits no record in this field', 'taxmod'),
        ];
    }
}
