<?php declare(strict_types=1);

namespace Taxmod\WordPress\Draw;

/**
 * The one dialog for «a bulk action left rows behind» — every module shows the same: what was done, then per row the row
 * (linked) and why it was not done.
 *
 * ⚠️ *Stefan 22.12.2026: «sollte popup mit fehlerprotokoll kommen bei massenaktion sonst sieht man den fehler vielleicht nicht» —
 * a put-away of ticked rows stopped at one row's price check and the notice beside the heading went unseen. Open when the page
 * arrives, like {@see ConflictDialog}, and closed only by its button or ✕ (D-804). Without a row left behind, no dialog: the notice
 * says it as before.*
 */
final class ReportDialog
{
    public const SWITCH = 'taxmod-report-dialog';

    /**
     * @param string                    $title  the dialog's title, translated by the caller
     * @param string                    $summary what was done, translated by the caller (plain text)
     * @param list<array{0: string, 1: string}> $rows per row left behind: the row as ready markup (a link), the reason as plain text
     * @param array{0: string, 1: string} $heads the column words, translated by the caller
     * @param string                    $close  the label of the button that closes
     */
    public static function markup(string $title, string $summary, array $rows, array $heads, string $close): string
    {
        if ($rows === []) {
            return '';
        }

        $cells = array_map(static fn (array $row): array => [$row[0], Html::escape($row[1])], $rows);

        return '<div class="taxmod-report">' . DialogMarkup::of(
            self::SWITCH,
            '',
            Html::escape($title),
            '<span class="taxmod-dialog-body"><p>' . Html::escape($summary) . '</p>'
                . '<span class="taxmod-table-scroll">' . GridMarkup::table([[$heads[0]], [$heads[1]]], $cells, '', 'taxmod-report-rows') . '</span></span>',
            '',
            'taxmod-report-opener',
            // The dialog block draws «Close» as its OK button (D-804), which closes without a script.
            ok: $close,
            open: true,
            wide: true,
        ) . '</div>';
    }
}
