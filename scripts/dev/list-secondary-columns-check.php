<?php declare(strict_types=1);

/**
 * Narrow lists (Live-Check 7, 21.11.2026: 706 px beside the navigation): a column marked secondary gives way below a container
 * width, by its place in the row, never by its name; a column the user chose himself stays. The details toggle is a square like
 * every other row button (D-1511 rule 3).
 *
 *     php scripts/dev/list-secondary-columns-check.php
 *
 * Reads the source only; needs no WordPress.
 */

$root   = dirname(__DIR__, 2);
$page   = (string) file_get_contents($root . '/src/WordPress/Admin/ListPage.php') . file_get_contents($root . '/src/WordPress/Admin/Table.php') . file_get_contents($root . '/src/WordPress/Admin/Bar.php'); // D-1665: the table and its bar are drawn by Table/Bar now
$column = (string) file_get_contents($root . '/src/Core/Listing/ListColumn.php');
$rules  = (string) file_get_contents($root . '/src/WordPress/Admin/RulesPage.php');
$css    = (string) file_get_contents($root . '/assets/admin.css');
$red    = 0;

foreach ([
    'a column cannot be secondary'                           => str_contains($column, 'public readonly bool $secondary = false,'),
    'the heads mark a secondary column despite a choice'     => str_contains($page, '$column->secondary && ! $view->chose()'),
    // Stefan 21.12.: a list without ticks (the model editor's field rows) counts its columns from 1, with ticks from 2.
    'a secondary column does not give way by its place'      => str_contains($page, "\$cell = ':nth-child(' . (\$at + (\$ticks ? 2 : 1)) . ')';"),
    'the details row loses a cell with the columns'          => str_contains($page, '>tbody>tr:not(.taxmod-list-details)>'),
    'the width is not asked of the list\'s own container'    => str_contains($page, '{container-type:inline-size}@container (max-width:'),
    'a rule type cannot name its secondary fields'           => str_contains($rules, "\$this->types[\$type]['secondary']"),
    'the details toggle is no square'                        => str_contains($page, 'class="button taxmod-square taxmod-list-toggle"'),
    'the details toggle keeps its own padding'               => ! str_contains($page, 'vertical-align:middle;padding:0 6px}'),
    'a long head word does not break at its syllables'       => str_contains($page, '{hyphens:auto;overflow-wrap:break-word}'),
    'the rules list keeps the 21em actions column'           => str_contains($rules, ", '', false, self::ACTIONS_WIDTH),"),
    // Live-Check 7: the choices in the bar shrank to 2 px and their selects overlapped.
    // Live-Check 81: where the bar has no room, it breaks into a second row instead of running past the list.
    'a bar without room breaks, it does not run past'        => str_contains($page, '.tablenav.taxmod-list-bar{display:flex;flex-wrap:wrap;row-gap:6px;'),
    // Live-Check 79 (D-1606): «Mehrfa…» — a select in the bar is as wide as its words, never cut.
    // Live-Check 82: «Keine Gruppierung» needs 118 px of text plus its arrow — the grouping gets 11.5em.
    'the grouping shows «Keine Gruppierung» whole'           => str_contains($page, '.taxmod-list-head-group select{max-width:11.5em}'),
    'a select in the bar is as wide as its words'            => str_contains($page, '.wp-core-ui .tablenav.taxmod-list-bar select{flex:none;width:auto;max-width:10em}.wp-core-ui .tablenav.taxmod-list-bar .bulkactions select{max-width:none}'),
    // Live-Check 13: a clipped switch (`position:absolute`) without a frame widened the whole page past the list's scroll box.
    'a chooser gives its switch no frame'                    => str_contains($css, ".taxmod-chooser {\n    display: inline-block;\n    max-width: 100%;\n    /* Live-Check 13") && str_contains($css, "    position: relative;\n}"),
    'a toggle gives its input no frame'                      => str_contains($css, "    cursor: pointer;\n    position: relative;\n}"),
    // D-1606 (Live-Check 30.11.) replaced Live-Check 17's `anywhere`: a name breaks at its syllables, not inside a letter run.
    'a name in a cell breaks inside a letter run'             => str_contains($page, ".taxmod-list > tbody > tr > td{hyphens:auto;overflow-wrap:break-word}"),
    // Live-Check 65: below 782 px WordPress' list rules showed every closed details panel and the hidden filter row.
    'a hidden list row shows below the phone break'          => str_contains($page, ".taxmod-list>thead>tr[hidden],.taxmod-list>tbody>tr[hidden]{display:none!important}"),
    // Stefan 30.11.: sticky action cells of later rows lay over an open dialog's shade, their buttons could be pressed.
    'a cell with an open dialog stays below later sticky cells' => str_contains($css, ":is(td, th):has(.taxmod-dialog-switch:checked) {\n    z-index: 100000;"),
] as $what => $green) {
    if (! $green) {
        echo "FAIL {$what}\n";
        $red++;
    }
}

echo $red === 0 ? "list-secondary-columns-check: green\n" : "list-secondary-columns-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
