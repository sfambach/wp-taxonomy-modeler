<?php declare(strict_types=1);

/**
 * Stefan 01.12. 08:32 («Material im Baum wählen», «10» → «Nichts gefunden», the tree empty): a request the server refused read
 * as an empty answer. The tree dialog says a failure as a failure and does not keep it as the answer. D-1619: it is the one
 * dialog for choosing a record or a stock, with the chips and options of each use.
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
    // D-1619: one tree dialog — chips on top, the round search, the options of each use, a stock chosen by its place.
    'the tree dialog has no chips'                => str_contains($script, 'function baumChips( dialog )') && str_contains($script, "'<span class=\"taxmod-browse-chips\" hidden></span>'"),
    'the tree dialog searches only the page\'s way' => str_contains($script, 'function sucheVon( wahl )') && str_contains($script, 'var quelle = sucheVon( baumFuer );'),
    'a hit shows no stocks to choose'             => str_contains($script, "b.className = 'taxmod-browse-stock';") && str_contains($script, "new CustomEvent( 'taxmod-record-stock'"),
    'a use that books has no confirming button'   => str_contains($script, "new CustomEvent( 'taxmod-browse-ok'"),
    'the tree\'s search field is not round'      => str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/assets/admin.css'), 'border-radius: 20px;'),
    'a use cannot open the tree dialog directly'  => str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/RecordPick.php'), 'public static function browseButton('),
    // D-1387 under D-1619 (Prüftor-Grenzlauf 01.12.): a plain name the use opens with stays the search text of the dialog.
    'a use cannot open the dialog with a search word' => str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/RecordPick.php'), "'title', 'term'])")
        && str_contains($script, "getAttribute( 'data-browse-term' )") && str_contains($script, "'.taxmod-browse-filter' ).value = begriff;"),
] as $what => $green) {
    if (! $green) {
        echo "FAIL {$what}\n";
        $red++;
    }
}

echo $red === 0 ? "browse-failed-check: green\n" : "browse-failed-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
