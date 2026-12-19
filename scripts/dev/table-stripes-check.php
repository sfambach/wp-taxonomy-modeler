<?php declare(strict_types=1);

/**
 * Rows of every table alternate grey and white (Stefan 16.12.2026, card «Grau-weiß abwechselnd überall»; changes D-1673's
 * «no stripes»): a list (Table::list, `taxmod-list`) and a read-only grid (Table::plain, `taxmod-grid`) paint their odd rows
 * #f6f7f7 over white; a list with unfolded detail rows keeps its paired stripes (ListPage::detailsStyle) and is left out here.
 *
 *     php scripts/dev/table-stripes-check.php
 *
 * Reads the stylesheet and the source only; needs no WordPress.
 */

$root = dirname(__DIR__, 2);
$look = (string) file_get_contents($root . '/assets/screen.css');
$page = (string) file_get_contents($root . '/src/WordPress/Admin/ListPage.php');
$red  = 0;

foreach ([
    'a list row is not white'                          => str_contains($look, ".taxmod-page table.wp-list-table.taxmod-list > tbody > tr {\n\tbackground: #fff;\n}"),
    'odd list rows are not grey'                       => str_contains($look, ".taxmod-page table.wp-list-table.taxmod-list > tbody:not(:has(> tr.taxmod-list-details)) > tr:nth-child(odd) {\n\tbackground: #f6f7f7;\n}"),
    'a grid row is not white'                          => str_contains($look, ".taxmod-page table.taxmod-grid > tbody > tr {\n\tbackground: #fff;\n}"),
    'odd grid rows are not grey'                       => str_contains($look, ".taxmod-page table.taxmod-grid > tbody > tr:nth-child(odd) {\n\tbackground: #f6f7f7;\n}"),
    'odd grid rows are painted white again (D-1673 old)' => ! str_contains($look, 'table.taxmod-grid.striped > tbody > :nth-child(odd) {'),
    // Stefan 16.12. (Einheiten › Präfixe): the sticky actions cell takes its row's grey instead of painting white over it.
    'the sticky actions cell paints white over the row\'s grey' => str_contains($look, "> tbody > tr:not(.taxmod-list-details):not(.no-items) > td:last-child:not([colspan]):has(.button) {\n\tbackground: inherit;\n}"),
    'a list with detail rows lost its paired stripes'  => str_contains($page, '.taxmod-list.striped>tbody:has(>tr.taxmod-list-details)>tr{background:transparent}'),
] as $what => $green) {
    if (! $green) {
        echo "FAIL {$what}\n";
        $red++;
    }
}

echo $red === 0 ? "table-stripes-check: green\n" : "table-stripes-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
