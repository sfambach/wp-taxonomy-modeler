<?php declare(strict_types=1);

/**
 * Stefan 10.12. (Material › Einkauf › Bezugsquellen, Firma, tree button): the dialog said «Material im Baum wählen» and searched
 * the materials — the field's target (D-1587, `data-under`) went to the module's `#taxmod-words`, which knows only its own records.
 * A chooser with a target takes the modeller's carrier (RecordPick::words); the firm's cell keeps its placeholder readable.
 *
 *     php scripts/dev/under-words-check.php
 *
 * Reads the source only; needs no WordPress.
 */

$root   = dirname(__DIR__, 2);
$script = (string) file_get_contents($root . '/assets/admin.js');
$style  = (string) file_get_contents($root . '/assets/admin.css');
$drawer = (string) file_get_contents($root . '/src/WordPress/Draw/EdgeDrawer.php');
$red    = 0;

foreach ([
    'a chooser with a target asks the module\'s carrier' => str_contains($script, "var eigene = wahl && wahl.hasAttribute( 'data-under' ) ? document.querySelector( '.taxmod-pick-words[data-record-search]' ) : null;"),
    'the search of a chooser ignores its target'        => str_contains($script, "function sucheVon( wahl ) {\n\t\tvar worte = worteTraeger( wahl );"),
    'the tree button ignores its chooser'               => str_contains($script, "var worte = worteTraeger( knopf ? knopf.closest( '.taxmod-record-pick' ) : null );"),
    'a branch of the tree ignores its chooser'          => str_contains($script, "var id    = knoten.getAttribute( 'data-node' );\n\t\tvar worte = worteTraeger( baumFuer );"),
    'a long chooser in a table is cut'                  => str_contains($style, 'td.taxmod-cell-chooser .taxmod-record-quick {'),
    'the cut placeholder cannot be read'                => str_contains($drawer, "title=\"' . self::e(\$p->searchWord) . '\""),
] as $what => $green) {
    if (! $green) {
        echo "FAIL {$what}\n";
        $red++;
    }
}

echo $red === 0 ? "under-words-check: green\n" : "under-words-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
