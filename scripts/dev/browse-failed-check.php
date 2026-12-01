<?php declare(strict_types=1);

/**
 * Stefan 01.12. 08:32 («Material im Baum wählen», «10» → «Nichts gefunden», the tree empty): a request the server refused read
 * as an empty answer. The tree dialog says a failure as a failure and does not keep it as the answer.
 *
 *     php scripts/dev/browse-failed-check.php
 *
 * Reads the source only; needs no WordPress.
 */

$script = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/admin.js');
$screen = (string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/NodesScreen.php');
$red    = 0;

foreach ([
    'a failed search reads «Nothing found»'       => str_contains($script, "( saetze === null && worte.getAttribute( 'data-failed' ) )") && str_contains($screen, ' data-failed="'),
    'a failed tree is kept as an empty tree'      => str_contains($script, 'delete baumKnoten[ wurzel ];'),
    'a failed branch is kept as an empty branch'  => str_contains($script, "if ( saetze !== null ) {\n\t\t\t\tbaumSaetze[ stelle ] = saetze;"),
] as $what => $green) {
    if (! $green) {
        echo "FAIL {$what}\n";
        $red++;
    }
}

echo $red === 0 ? "browse-failed-check: green\n" : "browse-failed-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
