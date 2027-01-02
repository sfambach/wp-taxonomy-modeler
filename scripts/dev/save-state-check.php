<?php declare(strict_types=1);

/**
 * «Speichern» is grey until its form changed, then blue (D-1668 (5), D-1671; Stefan 2026-12-12 on Material › Bearbeiten: «dass der
 * Speichern-Knopf nur … aktiviert wird, wenn was geändert wurde»): the renderer marks the button, one script holds the state, the
 * stylesheet draws the two looks, and the script is on every page that has the stylesheet.
 *
 *     php scripts/dev/save-state-check.php
 *
 * Reads the source only; needs no WordPress.
 */

$root   = dirname(__DIR__, 2);
$script = (string) file_get_contents($root . '/assets/save-state.js');
$look   = (string) file_get_contents($root . '/assets/screen.css');
$plugin = (string) file_get_contents($root . '/src/WordPress/Plugin.php');
$markup = (string) file_get_contents($root . '/src/WordPress/Draw/ControlMarkup.php');
$admin  = (string) file_get_contents($root . '/assets/admin.js');
$red    = 0;

foreach ([
    'the renderer no longer marks the save button'            => str_contains($markup, "public const SAVE = 'taxmod-save';"),
    'the script is not on the pages with the stylesheet'      => str_contains($plugin, "'taxmod-save-state'") && str_contains($plugin, "plugins_url('assets/save-state.js'"),
    'a button is not idle when the page is drawn'             => str_contains($script, "button.classList.toggle( 'taxmod-save-idle', ! awake );"),
    'typing does not wake the button'                         => str_contains($script, "document.addEventListener( 'input', touched, true );") && str_contains($script, "document.addEventListener( 'change', touched, true );"),
    'F25: a hit taken from the quick search does not wake the button' => str_contains($script, "document.addEventListener( 'taxmod-record-picked', touched, true );"),
    'a search wakes the button'                               => str_contains($script, "field.type === 'search'"),
    'an idle button can be pressed'                           => str_contains($script, "closest( '.taxmod-save.taxmod-save-idle' )") && str_contains($script, 'event.stopImmediatePropagation();'),
    'a saved form stays awake'                                => str_contains($script, "document.addEventListener( 'taxmod:saved'") && str_contains($script, 'changed.delete( form );'),
    'a page updated in place forgets typed, unsaved words'    => str_contains($script, 'var changed = new WeakSet();') && str_contains($script, "document.addEventListener( 'taxmod:replaced'"),
    'the idle button is not grey'                             => str_contains($look, ".button.taxmod-save.taxmod-save-idle,\n"),
    'the changed button is not blue'                          => str_contains($look, ".wp-core-ui .button.taxmod-save.taxmod-save-changed,\n"),
    // F30 (Stefan 17.12.: «Bilder ändern ohne Speichern-Kopf, Änderung verloren»): arrows, star, «+» and bin of a value list change
    // hidden fields only — the list reports a «change» so the button wakes.
    'a value list does not report its change'                 => substr_count($admin, 'listeGeaendert( liste );') >= 3
        && str_contains($admin, "melder.dispatchEvent( new Event( 'change', { bubbles: true } ) );"),
    'a switch list does not report add and remove'            => str_contains($admin, "mitglied.dispatchEvent( new Event( 'change', { bubbles: true } ) );")
        && str_contains($admin, "feld.dispatchEvent( new Event( 'change', { bubbles: true } ) );"),
    // F62 (Stefan 28.12.2026, Fertigung 147524): a status step asks before another form's unsaved words are lost.
    'F62: a status step does not ask first'                   => str_contains($script, "form.hasAttribute( 'data-taxmod-leaves' )")
        && str_contains($script, "window.addEventListener( 'submit', function ( event ) {\n\t\tvar form      = event.target;")
        && str_contains($markup, "public const LEAVES = 'data-taxmod-leaves';"),
    'F62: the question has no «Speichern und weiter» / «Ohne Speichern weiter»' => str_contains($script, '[ saveGo, goOn ]')
        && str_contains($plugin, "'saveGo'   => __('Save and go on', 'taxmod')") && str_contains($plugin, "'goOn'     => __('Go on without saving', 'taxmod')"),
    'F62: «Speichern und weiter» does not wait for the save in place' => str_contains($script, "if ( done.detail && done.detail.live && ! typedWhileSaving.has( target ) ) {\n\t\t\t\t\tgo( copy );"),
] as $what => $green) {
    if (! $green) {
        echo "FAIL {$what}\n";
        $red++;
    }
}

echo $red === 0 ? "save-state-check: green\n" : "save-state-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
