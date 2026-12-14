<?php declare(strict_types=1);

/**
 * Column widths of a list follow what the columns hold (D-1606, Stefan 2026-11-30 on «Fertigung › Aufträge»: «9 von 9 … könnte
 * eigentlich umbrechen … da, wo du viel Text hast, die ist genauso schmal»): the browser measures the columns, a column of short
 * values marked `ListPage::FIT` is as narrow as its values with its head breaking, and a second name stands beneath the first
 * in one cell (`ListPage::named`). Since the Nacht-Review 12.12.2026: a list rolls inside its frame, the actions column holds
 * four buttons side by side, and the parts of a compound field carry no heading inside a table row.
 *
 *     php scripts/dev/list-column-width-check.php
 *
 * Reads the source and the stylesheet only; needs no WordPress.
 */

$root = dirname(__DIR__, 2);
$page = (string) file_get_contents($root . '/src/WordPress/Admin/ListPage.php') . file_get_contents($root . '/src/WordPress/Admin/Table.php'); // D-1665: the table and its bar are drawn by Table now
$look = (string) file_get_contents($root . '/assets/screen.css');
$head = (string) file_get_contents($root . '/assets/list-head.js');
$script = (string) file_get_contents($root . '/assets/admin.js');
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
    // Nacht-Review 12.12. (Stefan: «es sollten mindestens 4 Knöpfe reingehen»; befunde.md D4, D5).
    'a list wider than its card runs out of it'             => str_contains($page, '<div class="taxmod-table-scroll"><table') && str_contains($page, '.taxmod-table-scroll{overflow-x:auto;max-width:100%}'),
    'the narrow-list rule lost its container'               => str_contains($page, ':has(>.taxmod-table-scroll>#{$table}){container-type:inline-size}'),
    'the head looks for its bar inside the frame'           => str_contains($head, 'frame( table ).previousElementSibling') && str_contains($head, 'frame( table ).before( bar )'),
    'the actions column holds fewer than four buttons'      => str_contains($look, "td:last-child:not([colspan]) .button) > :is(thead, tfoot) > tr > th.taxmod-actions-head {\n\tmin-width: 144px;"),
    'a list without row buttons keeps an empty actions column wide' => ! str_contains($look, "th.taxmod-actions-head {\n\twidth: 1%;\n\tmin-width: 144px;"),
    'a form around a button of a row stands on its own line' => str_contains($look, '> td:last-child:not([colspan]):has(.button) > :is(form, div):not([hidden]):not([class*="taxmod-dialog"]) {'),
    'a width asked by the page keeps an empty column wide'  => str_contains($look, 'th[data-taxmod-width]:not(.taxmod-actions-head) {' . "\n\twidth: auto;"),
    'a short word breaks at its syllables'                  => str_contains($look, 'hyphenate-limit-chars: 14 6 6;'),
    // Stefan 12.12. 09:53 («Diese Überschriften sollen ausgeblendet werden … Standard»).
    // Stefan 12.12. 10:02 («die linke Spalte … nach dem längsten Text»).
    'a record read on a page shares its width between names and values' => str_contains($look, ".taxmod-page .taxmod-record-block .taxmod-form > .taxmod-form-row > .taxmod-form-label {\n\twidth: 1%;"),
    'part headings push the fields of a table row down'     => str_contains($look, ".taxmod-table td .taxmod-compact-horizontal .taxmod-compact-label,\n.taxmod-page table.taxmod-list td .taxmod-compact-horizontal .taxmod-compact-label {\n\tposition: absolute;"),
    // Nacht-Review 12.12. (N7): the plain grid in its frame.
    'the button of a grid row rolls out of sight'           => str_contains($look, ".taxmod-table-scroll > table.taxmod-grid > tbody > tr > td:last-child:not([colspan]):has(.button) {\n\tposition: sticky;"),
    'a page with only a grid has no rolling frame'          => str_contains($look, ".taxmod-table-scroll {\n\tmax-width: 100%;\n\toverflow-x: auto;\n}"),
    'a printed table is cut at the frame'                   => str_contains($look, "@media print {\n\t.taxmod-table-scroll {\n\t\toverflow: visible;"),
    // Earth e2e 12.12. (photos 81, 83): the frame no longer stops cutting while a hit list is open — the table then ran out of its
    // card. It gets room below instead, measured by the script.
    'a table of parts rolls beside an empty column'          => str_contains($look, ".taxmod-form-row > .taxmod-form-field:has(> .taxmod-table) {\n\tgrid-column: 2 / -1;"),
    'a chooser in a form table keeps its 22em'               => str_contains($look, "td.taxmod-table-cell .taxmod-record-pick > :is(.taxmod-record-quick, .taxmod-record-dialog-open) {\n\tflex: 1 1 auto;"),
    'the frame cuts the hits of a search field in a row'    => str_contains($look, ".taxmod-table-scroll {\n\tpadding-bottom: var(--taxmod-float-room, 0px);") && str_contains($script, "rahmen.style.setProperty( RAUM, mehr + 'px' )")
        && str_contains($script, "var RAUM    = '--taxmod-float-room';"),
    // Earth e2e 12.12. (Inventur): the column «Aktionen» of a list in which no row holds an act is not drawn.
    'an empty actions column takes room'                    => str_contains($look, "> td:last-child:not([colspan]):empty):not(:has(> tbody > tr:not(.taxmod-list-details):not(.no-items) > td:last-child:not([colspan]):not(:empty))) > :is(thead, tfoot) > tr > th.taxmod-actions-head,")
        && str_contains($look, "> td:last-child:not([colspan]):empty {\n\tdisplay: none;"),
    'the table runs out of its card while a hit list is open' => ! str_contains($look, ".taxmod-table-scroll:has(.taxmod-record-hits"),
    'a long head keeps a grid column wide'                  => str_contains($look, ".taxmod-page table.taxmod-grid > thead > tr > th {\n\twhite-space: normal;\n\thyphens: auto;"),
    // e2e 12.12. (Lager 0.64.390): the row's hover reaches the sticky actions cell, as specific as its white.
    'the hover stops before the sticky actions'             => str_contains($look, "> tbody > tr:not(.taxmod-list-details):not(.no-items):hover > td:last-child:not([colspan]):has(.button) {"),
] as $what => $green) {
    if (! $green) {
        echo "FAIL {$what}\n";
        $red++;
    }
}

echo $red === 0 ? "list-column-width-check: green\n" : "list-column-width-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
