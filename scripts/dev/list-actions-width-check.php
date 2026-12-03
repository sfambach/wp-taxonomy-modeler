<?php declare(strict_types=1);

/**
 * The actions column of a list (his screenshot 2026-11-21 17:14): a list may name its own width. Where it names none the column
 * is as wide as its buttons (D-1606, his screenshot 2026-11-30 «Aufträge»: until then it kept 21em, and the gap beside
 * «Abschließen» was the room the names lacked).
 *
 *     php scripts/dev/list-actions-width-check.php
 *
 * Reads the source only; needs no WordPress.
 */

$root = dirname(__DIR__, 2);
$page = (string) file_get_contents($root . '/src/WordPress/Admin/ListPage.php') . file_get_contents($root . '/src/WordPress/Admin/Table.php'); // D-1665: the table and its bar are drawn by Table now
$red  = 0;

foreach ([
    'the default width is not «as wide as its buttons»'     => str_contains($page, "public const ACTIONS_WIDTH = '';"),
    'table() does not take the width with that default'       => preg_match('/function table\([^)]*string \$actionsWidth = self::ACTIONS_WIDTH\)/', $page) === 1,
    // G7 (2026-12-03, D-1068): the width it was given arrives as --taxmod-column-width, the rule stands in admin.css (PR-9, named).
    'the actions head does not draw the width it was given'  => str_contains($page, "--taxmod-column-width:' . esc_attr(\$actionsWidth)"),
    'the actions push the list past its box'                 => str_contains($page, "td:last-child{white-space:normal}"),
    'a button breaks inside itself'                          => str_contains($page, "td:last-child .button{white-space:nowrap"),
    'a fixed width is left in the actions head'             => ! str_contains($page, 'style="width:21em;text-align:right"'),
] as $what => $green) {
    if (! $green) {
        echo "FAIL {$what}\n";
        $red++;
    }
}

echo $red === 0 ? "list-actions-width-check: green\n" : "list-actions-width-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
