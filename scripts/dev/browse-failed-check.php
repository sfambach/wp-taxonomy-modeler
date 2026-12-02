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
    // D-1619 F1 (Stefan 01.12. 12:43 «nur einen Dialog … überall gleich»): the choice of a node opens the same tree dialog, built from
    // the chooser's own radios, and chooses through them; the old dialog stays only where no script runs (D-730).
    'a node choice opens a dialog of its own'     => str_contains($script, 'function knotenWahlOeffnen( wahl )') && str_contains($script, "dialog.setAttribute( 'data-mode', 'node' );")
        && str_contains($script, "wahl.closest( '.taxmod-shared-pick' )") && str_contains($script, "radio.dispatchEvent( new Event( 'change', { bubbles: true } ) );"),
    'the node choice searches records'            => str_contains($script, "if ( dialog.getAttribute( 'data-mode' ) !== 'node' ) {\n\t\t\t\tsaetzeSuchen( dialog, this );"),
    // Stefan 01.12. 18:51 «Ich brauche irgendeine Rückmeldung, wenn er lädt»: the dialog shows at once that it searches, also when a chip goes.
    'the tree dialog searches without a sign'     => str_contains($script, 'function baumSucht( dialog )') && substr_count($script, 'baumSucht( dialog );') === 2
        && str_contains($script, "dialog.setAttribute( 'aria-busy', 'true' );") && str_contains($screen, ' data-searching="'),
    // Stefan 01.12. 18:53 «ich selektiere das und dann wird Übernehmen freigeschaltet, wenn was selektiert ist»: a click only marks; the button takes.
    'a click in the tree dialog takes at once'    => str_contains($script, 'function baumGewaehlt( dialog, element )') && str_contains($script, 'function baumUebernehmen( dialog )')
        && str_contains($script, "baumGewaehlt( dialog, satz );") && str_contains($script, "baumGewaehlt( dialog, bestand );") && ! str_contains($script, 'taxmod-browse-taken')
        && str_contains($screen, ' data-take="'),
    // Live-Check 02.12.: an opened group named the group by its id, and Escape closed the dialog below the tree dialog too.
    'an opened group shows the id of its group'   => str_contains($screen, "'node' => isset(\$ort[\$id], \$knoten[\$ort[\$id]]) ? \$knoten[\$ort[\$id]]->name : ''"),
    'Escape closes the dialog below the tree'     => str_contains($script, "ereignis.stopImmediatePropagation();\n\t\t\tbaumZu();\n\t\t}\n\t}, true );"),
    // Stefan 02.12. 19:30 «nicht noch ein blaues Kästchen drunter»: a material at one place is chosen by its own row.
    'a material at one place needs a second box'  => str_contains($script, "satz.places.length === 1") && str_contains($script, "closest( '.taxmod-browse-list [data-place]' )")
        && str_contains($script, "querySelector( '.taxmod-browse-list [data-place].is-taken' )"),
] as $what => $green) {
    if (! $green) {
        echo "FAIL {$what}\n";
        $red++;
    }
}

echo $red === 0 ? "browse-failed-check: green\n" : "browse-failed-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
