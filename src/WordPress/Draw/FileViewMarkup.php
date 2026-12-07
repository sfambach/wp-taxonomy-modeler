<?php declare(strict_types=1);

namespace Taxmod\WordPress\Draw;

use Taxmod\Core\Listing\DelimitedText;

/**
 * The body of the file dialog ({@see \Taxmod\WordPress\Admin\ListPage::fileDialog()}): a CSV as a table, switchable to the raw
 * text without script (two radios, CSS), anything else raw only.
 *
 * ⚠️ **Only phrasing content — spans, no `div`/`pre`/`table`.** *e2e 07.12. (run 20261207-142544-s1): the Lager put the dialog
 * into a `<p>`; the browser closed the `<p>` before `<pre>`/`<table>`, and content, Download and Close fell out of the dialog
 * onto the page.* The table is spans drawn as a table by CSS, so the building block holds wherever it stands.
 */
final class FileViewMarkup
{
    /** @param string $tableWord the switch's word for the table, translated by the caller; `$rawWord` the same for the raw text */
    public static function body(string $switch, string $text, bool $head, string $tableWord, string $rawWord): string
    {
        $read = DelimitedText::read($text);
        $raw  = '<span class="taxmod-file-dialog-raw">' . Html::escape($text) . '</span>';

        if (! $read->isTable()) {
            return '<span class="taxmod-file-dialog-body">' . $raw . '</span>';
        }

        $width = $read->width();
        $table = '';

        foreach ($read->rows as $i => $row) {
            $table .= '<span class="taxmod-file-dialog-row' . ($head && $i === 0 ? ' taxmod-file-dialog-head' : '') . '">';

            for ($c = 0; $c < $width; $c++) {
                $table .= '<span class="taxmod-file-dialog-cell">' . Html::escape($row[$c] ?? '') . '</span>';
            }

            $table .= '</span>';
        }

        $mode = static fn (string $as, string $word, bool $checked): string => '<input type="radio" class="taxmod-file-dialog-as taxmod-file-dialog-as-' . $as . '"'
            . ' name="' . Html::escape($switch) . '-as" id="' . Html::escape($switch . '-' . $as) . '"' . ($checked ? ' checked' : '') . '>'
            . '<label class="button taxmod-file-dialog-tab" for="' . Html::escape($switch . '-' . $as) . '">' . Html::escape($word) . '</label>';

        return '<span class="taxmod-file-dialog-body">' . $mode('table', $tableWord, true) . $mode('raw', $rawWord, false)
            . '<span class="taxmod-file-dialog-table" role="table">' . $table . '</span>' . $raw . '</span>';
    }
}
