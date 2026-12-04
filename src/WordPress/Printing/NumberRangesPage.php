<?php declare(strict_types=1);

namespace Taxmod\WordPress\Printing;

use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Admin\Table;

/**
 * Logistik › Stammdaten › Nummernkreise (D-1705, on D-1703): every kind of object number the modules registered, in one list — letter,
 * kind, an example, what the number is, whether it goes on a label, the module, and that it is fixed. The fixed ranges are the
 * modules' letters; nothing here is typed or stored, so the list cannot disagree with what labels, screens and the scan read.
 *
 * ```mermaid
 * flowchart LR
 *   K["taxmod_label_kinds<br/>letter → word"] --> P[Nummernkreise]
 *   D["taxmod_label_kind_details<br/>letter → module, label"] --> P
 *   P --> R["one row per letter, 🔒 fixed by the system"]
 * ```
 *
 * @see docs/pakete/nummernkreise/nummernkreise.md
 */
final class NumberRangesPage
{
    public const SLUG = 'taxmod-number-ranges';

    /**
     * `(array<string, array{module?: string, printed?: bool}> $details)`: per registered letter the module's own name and whether
     * a label is printed for it. A letter without details shows «—».
     */
    public const DETAILS_FILTER = 'taxmod_label_kind_details';

    private const FORM = 'taxmod-number-ranges';

    public static function boot(): void
    {
        add_filter(PrintTab::LOGISTICS_FILTER, static function (array $pages): array {
            $pages[] = [
                'slug'   => self::SLUG,
                'label'  => __('Number ranges', 'taxmod'),
                'area'   => 'masterdata',
                'render' => static fn (): string => self::page(),
            ];

            return $pages;
        });
    }

    /** D-1665: a list page of the one kind — head «Nummernkreise (n)», its bar, the table. */
    public static function page(): string
    {
        $kinds = LabelKinds::all();
        ksort($kinds);
        // D-1545: every list is cut into pages by the one pager, even a short one.
        $paged = ListPage::paged('number-ranges', array_keys($kinds), static fn (array $query): string => add_query_arg($query));

        return Screen::list(__('Number ranges', 'taxmod'), [[
            'kinds'  => __('Number ranges', 'taxmod'),
            'count'  => $paged['total'],
            'notice' => '<p class="description">' . esc_html__('Each kind of object carries its letter before its record id, on the screen, on the label and in the scan. The ranges of the system are fixed, so printed labels stay valid.', 'taxmod') . '</p>',
            'bar'    => Bar::list('', '', '', false, '', $paged['pages']),
            'table'  => self::table(array_map('strval', $paged['rows']), $paged['complete']),
        ]]);
    }

    /** @param list<string>|null $letters the letters of this page, all when null */
    public static function table(?array $letters = null, bool $complete = true): string
    {
        $kinds   = LabelKinds::all();
        $kinds   = $letters === null ? $kinds : array_intersect_key($kinds, array_flip($letters));
        $given   = apply_filters(self::DETAILS_FILTER, []);
        $details = is_array($given) ? $given : [];
        $rows    = '';

        ksort($kinds);

        foreach ($kinds as $letter => $word) {
            $detail  = is_array($details[$letter] ?? null) ? $details[$letter] : [];
            $module  = is_string($detail['module'] ?? null) ? $detail['module'] : '';
            $printed = $detail['printed'] ?? null;
            $rows   .= ListPage::row(self::FORM, $letter, [
                '<strong>' . esc_html($letter) . '</strong>',
                esc_html($word),
                esc_html($letter . '-12345'),
                esc_html__('Record id', 'taxmod'),
                esc_html(is_bool($printed) ? ($printed ? __('yes', 'taxmod') : __('no', 'taxmod')) : '—'),
                esc_html($module === '' ? '—' : $module),
                ListPage::icon('lock', __('Fixed by the system: the letter cannot be changed, printed labels stay valid.', 'taxmod')) . ' ' . esc_html__('fixed', 'taxmod'),
            ], '', '', false, [$letter, $word, $module]);
        }

        if ($rows === '') {
            return '<p class="description">' . esc_html__('No module has registered a kind of object number.', 'taxmod') . '</p>';
        }

        return Table::list([
            [__('Letter', 'taxmod'), ListPage::FIT],
            [__('Kind', 'taxmod')],
            [__('Example', 'taxmod'), ListPage::FIT],
            [__('Number', 'taxmod'), ListPage::FIT],
            [__('Label', 'taxmod'), ListPage::FIT],
            [__('Module', 'taxmod')],
            [__('Status', 'taxmod'), ListPage::FIT],
        ], $rows, '', $complete);
    }
}
