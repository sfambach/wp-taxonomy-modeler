<?php declare(strict_types=1);

/**
 * Column widths of a list follow what the columns hold (D-1606, Stefan 2026-11-30 on «Fertigung › Aufträge»: «9 von 9 … könnte
 * eigentlich umbrechen … da, wo du viel Text hast, die ist genauso schmal»): the browser measures the columns, a column of short
 * values marked `ListPage::FIT` is as narrow as its values with its head breaking, and a second name stands beneath the first
 * in one cell (`ListPage::named`).
 *
 *     php scripts/dev/list-column-width-check.php
 *
 * Reads the source only; needs no WordPress.
 */

$root = dirname(__DIR__, 2);
$page = (string) file_get_contents($root . '/src/WordPress/Admin/ListPage.php') . file_get_contents($root . '/src/WordPress/Admin/Table.php'); // D-1665: the table and its bar are drawn by Table now
$red  = 0;

foreach ([
    'there is no width for a column of short values'        => str_contains($page, "public const FIT = 'fit';"),
    // G7 (2026-12-03, D-1068): the 1 % stands in admin.css on `th[data-taxmod-fit]`, no longer inline (PR-9, named).
    'a short column is not drawn as narrow as its values'   => str_contains($page, "ListPage::FIT => ' data-taxmod-fit'"),
    'a short value may break inside itself'                 => str_contains($page, '"{$fit}{overflow-wrap:normal;hyphens:manual}{$fitHead}{overflow-wrap:normal}"'),
    'a head does not break after a slash'                   => str_contains($page, "str_replace('/', '/<wbr>', esc_html(\$label))"),
    'the browser does not measure the columns'              => str_contains($page, '.wp-list-table.taxmod-list{table-layout:auto}'),
    'a head may not break at its syllables'                 => str_contains($page, '{hyphens:auto;overflow-wrap:break-word}'),
    'there is no second name beneath the first'             => str_contains($page, 'public static function named(string $name, string $under): string'),
] as $what => $green) {
    if (! $green) {
        echo "FAIL {$what}\n";
        $red++;
    }
}

echo $red === 0 ? "list-column-width-check: green\n" : "list-column-width-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
