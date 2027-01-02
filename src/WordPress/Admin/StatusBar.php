<?php declare(strict_types=1);

namespace Taxmod\WordPress\Admin;

/**
 * The bar at the top (D-1665): one building block for a process (arrows with counts, «Alle» at the end, D-1197, D-1664), the
 * status of one record (the same arrows, display only, D-1376) and views without an order (tabs). Replaces `ListPage::steps/tabs`,
 * which now call it.
 *
 * @see docs/gestaltung-und-architektur.md
 */
final class StatusBar
{
    /**
     * The stages of a process as links, each with its count; `$all` closes the row, `$beside` follows as tabs (D-1197, D-1664).
     *
     * @param list<array{0: string, 1: string, 2?: int|null}|list<array{0: string, 1: string, 2?: int|null}>> $steps as for {@see self::draw()}
     * @param callable(string): string $url the address of a step or tab
     * @param list<array{0: string, 1: string, 2?: int|null}> $beside
     * @param array{0: string, 1: string, 2?: int|null}|array{} $all
     * @param array{0: string, 1: string, 2?: int|null}|array{} $lead a view that feeds the process, before its first stage
     */
    public static function process(array $steps, string $active, callable $url, array $beside = [], array $all = [], array $lead = []): string
    {
        return self::draw($steps, $active, $url, $beside, $all, $lead);
    }

    /**
     * The status of one record: the same arrows, without links (D-1376).
     *
     * @param list<array{0: string, 1: string, 2?: int|null}|list<array{0: string, 1: string, 2?: int|null}>> $steps as for {@see self::draw()}
     */
    public static function status(array $steps, string $active): string
    {
        return self::draw($steps, $active, null);
    }

    /**
     * The stages of a process as arrow tiles that grip into each other, in their order, each with its count (D-1197);
     * views beside the process follow as plain tabs. The view over the whole process («all») closes the row: a tile with a straight
     * end, set apart from the stages, marked like a stage when it is the open one (D-1530, changed by Stefan 2026-12-03).
     *
     * @param list<array{0: string, 1: string, 2?: int|null}|list<array{0: string, 1: string, 2?: int|null}>> $steps slug, label, optional
     *        count — in process order; the last may be a list of steps, the ends a process can take side by side (half-high arrows
     *        stacked, e.g. «done» and «cancelled», D-1346)
     * @param list<array{0: string, 1: string, 2?: int|null}> $beside slug, label, optional count
     * @param (callable(string): string)|null $url the address of a step or tab; null draws the arrows as a display of a
     *        record's status, without links (D-1376)
     * @param array{0: string, 1: string, 2?: int|null}|array{} $all slug, label, optional count of the view over every stage
     * @param array{0: string, 1: string, 2?: int|null}|array{} $lead slug, label, optional count of a view that feeds the first stage —
     *        a box like «Alle», before the arrows (Stefan 30.12.2026: «Mindestbestand … als erstes Kästchen ohne Pfeil, so wie alle, nur davor»)
     */
    private static function draw(array $steps, string $active, ?callable $url, array $beside = [], array $all = [], array $lead = []): string
    {
        // D-1530, changed 2026-12-03: «Alle» stays in the same row, but at its end. ⚠️ *His word: «mach mal "alle" immer ans ende
        // mit graden strich bei allen seiten … hier startet der Balken also mit Projekte und hört mit alle auf».*
        $all  = $url === null ? [] : $all;
        $lead = $url === null ? [] : $lead;

        $html  = '<nav class="taxmod-steps' . ($url === null ? ' is-status' : '') . '" aria-label="' . esc_attr__('Process', 'taxmod') . '"><ol>';
        $arrow = static fn (array $step): string => ($url === null ? '<span' : '<a') . ' class="taxmod-step' . ($step[0] === $active ? ' is-active' : '') . (($step[2] ?? null) === 0 ? ' is-empty' : '') . '"'
            . ($url === null ? '' : ' href="' . esc_url($url($step[0])) . '"')
            . ($step[0] === $active ? ' aria-current="step"' : '') . '><span class="taxmod-step-label">' . esc_html($step[1]) . '</span>'
            . (isset($step[2]) ? self::count((int) $step[2]) : '') . ($url === null ? '</span>' : '</a>');

        $html .= $lead === [] ? '' : '<li class="taxmod-steps-total taxmod-steps-lead">' . $arrow($lead) . '</li>';

        foreach ($steps as $step) {
            $html .= is_array($step[0] ?? null)
                ? '<li class="taxmod-steps-ends">' . implode('', array_map($arrow, $step)) . '</li>'
                : '<li>' . $arrow($step) . '</li>';
        }

        $html .= ($all === [] ? '' : '<li class="taxmod-steps-total">' . $arrow($all) . '</li>') . '</ol>';

        foreach ($url === null ? [] : $beside as $tab) {
            $html .= '<a class="nav-tab taxmod-steps-beside' . ($tab[0] === $active ? ' nav-tab-active' : '') . '" href="' . esc_url($url($tab[0])) . '">' . esc_html($tab[1])
                . (isset($tab[2]) ? ' <span class="count">(' . (int) $tab[2] . ')</span>' : '') . '</a>';
        }

        return $html . '</nav>';
    }

    /**
     * A tile's count; from 1000 on shortened to thousands, the full number in its tooltip (Stefan 30.12.2026: «Bei Archiv
     * könnte man es mit 2K abkürzen»).
     */
    private static function count(int $value): string
    {
        if ($value < 1000) {
            return '<span class="taxmod-step-count">' . esc_html(ListPage::count($value)) . '</span>';
        }

        $tenths = $value < 10000 ? (int) round($value / 100) % 10 : 0;
        /* translators: %s: a count in thousands, short, in a process bar tile (Stefan 30.12.2026: «2K») */
        $short  = sprintf(__('%sK', 'taxmod'), number_format_i18n($tenths === 0 ? round($value / 1000) : $value / 1000, $tenths === 0 ? 0 : 1));

        return '<span class="taxmod-step-count" title="' . esc_attr(ListPage::count($value)) . '">' . esc_html($short) . '</span>';
    }

    /**
     * Views without an order — tabs with counts, as WordPress draws them (D-1197: ordered stages are {@see self::process()}).
     *
     * @param list<array{0: string, 1: string, 2?: int|null}> $tabs slug, label, optional count
     * @param callable(string): string $url the address of a tab
     */
    public static function views(array $tabs, string $active, callable $url): string
    {
        $html = '<nav class="nav-tab-wrapper">';

        foreach ($tabs as $tab) {
            $html .= '<a class="nav-tab' . ($tab[0] === $active ? ' nav-tab-active' : '') . '" href="' . esc_url($url($tab[0])) . '">' . esc_html($tab[1])
                . (isset($tab[2]) ? ' <span class="count">(' . (int) $tab[2] . ')</span>' : '') . '</a>';
        }

        return $html . '</nav>';
    }
}
