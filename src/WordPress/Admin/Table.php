<?php declare(strict_types=1);

namespace Taxmod\WordPress\Admin;

use Taxmod\WordPress\Plugin;

/**
 * The one table renderer (D-1665): a list with ticks, sortable heads, the shared head tools and an actions column (`list`, D-1227,
 * D-1462), or a plain grid of values without them (`plain`, formerly `ListPage::grid`). Replaces `ListPage::table/grid`, which now
 * call it.
 *
 * @see docs/gestaltung-und-architektur.md
 */
final class Table
{
    /** How many tables on this page needed their own id for the narrow rules (Live-Check 7). */
    private static int $ranked = 0;

    /**
     * The table: a checkbox column first, the given columns, the actions column last. A column with a sort address is
     * sortable; its state says whether the list is sorted by it now.
     *
     * @param list<array{0: string, 1?: string|null, 2?: string, 3?: ''|'asc'|'desc', 4?: bool}> $columns label, CSS width or {@see ListPage::FIT}, sort address, state, secondary (gives way when narrow)
     * @param string $filterRow from {@see ListPage::filterRow()}, under the heads
     * @param bool   $complete  every row of the answer stands in `$rows` (no further page): the head may narrow and sort them on
     *                          the page without asking the server (D-1462)
     * @param string $actionsWidth CSS width of the actions column; empty: as wide as its buttons (D-1606), so the names get
     *                          the room (his screenshots 2026-11-21 17:14 «boar eh was für ne anzeige» and 2026-11-30).
     * @param bool   $ticks     the checkbox column; off for a list whose rows have no bulk action (the model editor's field rows,
     *                          Stefan 21.12. «gleiche Darstellung = gleicher Baustein») — its rows then start with the first column
     */
    public static function list(array $columns, string $rows, string $filterRow = '', bool $complete = false, string $actionsWidth = ListPage::ACTIONS_WIDTH, bool $ticks = true): string
    {
        $head = '<tr>' . ($ticks ? '<td class="manage-column column-cb check-column"><input type="checkbox" aria-label="' . esc_attr__('Select all', 'taxmod') . '"></td>' : '');

        // D-1606: a head breaks after a slash too («Bestückt/» · «Fertig»), so a narrow column is not held wide by its head.
        $words = static fn (string $label): string => str_replace('/', '/<wbr>', esc_html($label));

        foreach ($columns as $column) {
            $width = match ($column[1] ?? '') {
                ''       => '',
                ListPage::FIT => ' data-taxmod-fit',
                default  => ' data-taxmod-width style="--taxmod-column-width:' . esc_attr((string) $column[1]) . '"',
            };

            if (! isset($column[2]) || $column[2] === '') {
                $head .= '<th scope="col" class="manage-column"' . $width . '>' . $words($column[0]) . '</th>';

                continue;
            }

            $state = $column[3] ?? '';
            $head .= '<th scope="col" class="manage-column ' . ($state === '' ? 'sortable desc' : 'sorted ' . $state) . '"' . $width . '><a href="' . esc_url($column[2]) . '"><span>'
                . $words($column[0]) . '</span><span class="sorting-indicators"><span class="sorting-indicator asc" aria-hidden="true"></span><span class="sorting-indicator desc" aria-hidden="true"></span></span></a></th>';
        }

        $head .= '<th scope="col" class="manage-column taxmod-actions-head"' . ($actionsWidth === '' ? '' : ' data-taxmod-width style="--taxmod-column-width:' . esc_attr($actionsWidth) . '"') . '>' . esc_html__('Actions', 'taxmod') . '</th></tr>';

        // Live-Check 7 (21.11.2026): beside the navigation a list has 706 px. A secondary column gives way below NARROW — by its
        // place in the row, so the head, the filter row and every row lose the same cell; the details row spans them all.
        $ranked = '';
        $table  = '';

        $fit    = '';
        $fitHead = '';

        foreach (array_values($columns) as $at => $column) {
            $cell = ':nth-child(' . ($at + ($ticks ? 2 : 1)) . ')';

            if (($column[4] ?? false) === true) {
                $table  = $table === '' ? 'taxmod-list-' . ++self::$ranked : $table;
                $ranked .= ($ranked === '' ? '' : ',') . "#{$table}>thead>tr>{$cell},#{$table}>tbody>tr:not(.taxmod-list-details)>{$cell},#{$table}>tfoot>tr>{$cell}";
            }

            // D-1606: a short value never breaks inside itself — «9/9», a date —, only at its spaces; the head breaks too.
            if (($column[1] ?? '') === ListPage::FIT) {
                $table = $table === '' ? 'taxmod-list-' . ++self::$ranked : $table;
                $fit  .= ($fit === '' ? '' : ',') . "#{$table}>tbody>tr:not(.taxmod-list-details)>td{$cell}";
                $fitHead .= ($fitHead === '' ? '' : ',') . "#{$table}>thead>tr>th{$cell},#{$table}>tfoot>tr>th{$cell}";
            }
        }

        $ranked = ($ranked === '' ? '' : ":has(>.taxmod-table-scroll>#{$table}){container-type:inline-size}@container (max-width:" . ListPage::NARROW . "){{$ranked}{display:none}}")
            // Live-Check 30.11. (2): a value of a short column is not hyphenated («Be-reit-stel-lung», «No-vem-ber»); its head is.
            . ($fit === '' ? '' : "{$fit}{overflow-wrap:normal;hyphens:manual}{$fitHead}{overflow-wrap:normal}");

        // D-1227: every list sorts, groups and filters by the same head, drawn by one script over the rows drawn here.
        wp_enqueue_script(Plugin::LIST_HEAD_SCRIPT);

        return '<style>.taxmod-list-toggle{display:inline-flex;align-items:center;justify-content:center;vertical-align:middle;padding:0}.taxmod-list-toggle .dashicons{width:20px;height:20px;font-size:20px;line-height:1;transition:transform .15s}.taxmod-list-toggle[aria-expanded="true"] .dashicons{transform:rotate(180deg)}'
            // D-1068: one height for every button in a list, his word 2026-11-01 «button höhen us sollten generell definiert werden damit sie übgerall gleich aussehen».
            . '.wp-core-ui .taxmod-list .button{display:inline-flex;align-items:center;justify-content:center;box-sizing:border-box;height:30px;min-height:30px;line-height:1;padding-top:0;padding-bottom:0;vertical-align:middle;font-size:13px}'
            // D-1230: a row opened by its link (#id) stands out, e.g. a lot from the Platzbestand.
            . '.taxmod-list tr:target > *{background:#fff8c5}'
            // Live-Check 7: a long head word («Mindestbestand») breaks at its syllables instead of widening a narrow column.
            . '.taxmod-list > thead th, .taxmod-list > tfoot th{hyphens:auto;overflow-wrap:break-word}'
            // D-1606 (Live-Check 30.11.: «Atar/i/260/0», Projekt 46 px): a name breaks at its syllables, never inside a letter run —
            // `anywhere` (Live-Check 17) let the columns of text shrink to a letter while short values and buttons took the room.
            . '.taxmod-list > tbody > tr > td{hyphens:auto;overflow-wrap:break-word}'
            // D-1606: the widths follow what the columns hold — the browser measures them (inside the Logistik frame since
            // Lager's LogisticsShell, now in every list). The actions stand on one line where there is room and break between
            // their buttons where there is not (Live-Check 30.11.: 395 px of buttons pushed «Alle» 195 px past its box).
            . '.wp-list-table.taxmod-list{table-layout:auto}'
            . '.taxmod-list > tbody > tr:not(.taxmod-list-details):not(.no-items) > td:last-child{white-space:normal}'
            . '.taxmod-list > tbody > tr > td:last-child .button{white-space:nowrap;margin-bottom:2px}'
            . '.taxmod-list-under{display:block;font-weight:400;color:#50575e}'
            // Nacht-Review 12.12. (D5): a list wider than its card rolls inside this frame instead of running out of the card.
            . '.taxmod-table-scroll{overflow-x:auto;max-width:100%}'
            . ListPage::detailsStyle() . $ranked . '</style>' . ListPage::detailsScript()
            . '<div class="taxmod-table-scroll"><table' . ($table === '' ? '' : ' id="' . $table . '"') . ' class="wp-list-table widefat fixed striped table-view-list taxmod-list"' . ($complete ? ' data-taxmod-complete' : '') . ($ticks ? '' : ' data-taxmod-no-ticks') . '><thead>' . $head . $filterRow . '</thead><tbody>' . $rows . '</tbody>'
            // His screenshot 2026-11-19 05:47: on a table with no rows the foot reads as the head twice; it repeats the head only below rows.
            . (trim($rows) === '' || str_contains($rows, 'class="no-items') ? '' : '<tfoot>' . $head . '</tfoot>') . '</table></div>';
    }

    /**
     * A plain grid of values — no ticks, no head tools, no actions (formerly `ListPage::grid`).
     *
     * @param list<array{0: string, 1?: string}> $columns label and optionally `GridMarkup::NUMBER`
     * @param list<list<string>>                 $rows    cells as escaped HTML
     */
    public static function plain(array $columns, array $rows, string $empty = '', string $class = ''): string
    {
        // D-1754 (Nacht-Review 12.12., D5): a grid wider than its card rolls inside the same frame as a list.
        return '<div class="taxmod-table-scroll">' . \Taxmod\WordPress\Draw\GridMarkup::table($columns, $rows, $empty, $class) . '</div>';
    }
}
