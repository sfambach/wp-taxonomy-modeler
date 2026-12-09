<?php declare(strict_types=1);
/**
 * A form a page draws itself has the layout of the modeller's form renderer: label column, field, «?» hint, buttons below.
 *
 *     php scripts/dev/form-check.php [path/to/wordpress]
 *
 * @see docs/gestaltung-und-architektur.md A8
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';
// ⚠️ **No check writes into the owner's model** — the bracket rolls everything back at the end (Grenzlauf 2026-11-17, D-1427: this run had none).
require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Taxmod\WordPress\Admin\ListPage;

$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $bad;
    echo ($passed ? '  OK   ' : '  FAIL ') . $what . ($passed || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $passed ? 0 : 1;
}

$html = ListPage::form([
    ['label' => 'Menge <1>', 'control' => '<input id="q" name="q">', 'for' => 'q', 'hint' => 'Wie viele'],
    ['label' => 'Grund', 'control' => '<input name="g">'],
], '<button class="button button-primary">Buchen</button>');

check('the form is the renderer\'s form', str_starts_with($html, '<div class="taxmod-form">'));
check('each field is a form row with label and field', substr_count($html, 'class="taxmod-form-row"') === 2 && substr_count($html, 'class="taxmod-form-field"') === 2);
check('a label names its control', str_contains($html, '<label class="taxmod-form-label" for="q">'));
check('the label is escaped', str_contains($html, 'Menge &lt;1&gt;'));
check('the hint is the «?» of the renderer, not a line of text', substr_count($html, 'taxmod-hint') >= 1 && str_contains($html, 'Wie viele'));
// D-1308 (changed with the concept, PR-9): the buttons stand above the fields, as the toolbar — before, this checked «below».
check('the buttons stand above the fields, in the toolbar (D-1308)', strpos($html, 'class="taxmod-toolbar"') !== false && strpos($html, 'class="taxmod-toolbar"') < strpos($html, 'taxmod-form-row') && str_contains($html, 'Buchen</button>'));
// A11y (Prüftor 09.12., e2e Lager 0.64.347): every row's name is the label of its first visible input, centrally here.
check('a row without «for» labels its first input with an id given here', (bool) preg_match('~<label class="taxmod-form-label" for="(taxmod-form-field-\d+)">Grund</label><span class="taxmod-form-field"><input id="\1" name="g">~', $html), $html);
$own = ListPage::form([
    ['label' => 'Ort', 'control' => '<input type="hidden" name="h" value="1"><select class="x" id="ort" name="o"></select>'],
    ['label' => 'Chips', 'control' => '<span class="taxmod-chip">A</span>'],
    ['label' => 'Quelle', 'control' => '<label><input type="checkbox" name="e"> leer</label>'],
]);
check('a hidden input is passed over and an input\'s own id is kept', str_contains($own, '<label class="taxmod-form-label" for="ort">Ort</label>') && substr_count($own, 'id="ort"') === 1, $own);
check('a row with no input keeps a plain name', str_contains($own, '<span class="taxmod-form-label">Chips</span>'), $own);
check('an input inside a label of its own keeps that label alone, the row a plain name', str_contains($own, '<span class="taxmod-form-label">Quelle</span>') && str_contains($own, '<label><input type="checkbox" name="e"> leer</label>'), $own);
$bar = ListPage::toolbar([['<button>' . \Taxmod\Core\Renderer\Control::SAVE_GLYPH . '</button>'], '', ['<button>A</button>', '<button>B</button>'], '<a>X</a>']);
check('the toolbar draws a group per entry, a divider between them, empty groups fall away', substr_count($bar, 'taxmod-toolbar-group') === 3 && substr_count($bar, 'taxmod-toolbar-sep') === 2, $bar);
check('no buttons, no toolbar', ListPage::toolbar(['', []]) === '');
$css = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/admin.css');
check('the stylesheet places the toolbar on the left', str_contains($css, '.taxmod-toolbar {') && str_contains($css, 'justify-content: flex-start') && ! str_contains($css, '.taxmod-form-actions'));

$js = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/admin.js');
check('background save reads the form\'s action attribute, not form.action (a field named «action» shadows it)', ! preg_match('/\b(formular|form)\.action\b/', $js));

$nodes = (string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/NodesScreen.php');
check('moving a field between levels uses ⤒ / ⤓, not the arrows of the order (D-1312)', (bool) preg_match("/'field_to_parent',.*?glyph: '⤒'/s", $nodes) && (bool) preg_match("/'field_to_children',.*?glyph: '⤓'/s", $nodes));

$back = ListPage::back('https://example.org/wp-admin/admin.php?page=x&a=1&b=2');
check('the back link is ← with its address, as an icon button (D-1316)', str_contains($back, 'dashicons-arrow-left-alt') && str_contains($back, 'taxmod-back') && str_contains($back, '&#038;b=2'), $back);

check('a long dialog scrolls between head and buttons, the panel never ends before them (D-1313)', str_contains($css, '.taxmod-dialog-panel > :not(.taxmod-dialog-head):not(.taxmod-dialog-foot)') && str_contains($css, 'min-height: 0;'));

// D-1521, his word 2026-11-20 «die Beschreibung des Textfelds, das könnten wir ein bisschen länger machen».
check('a text field fills its column up to a readable width (D-1521)', (bool) preg_match('~\.taxmod-form-field > input\[type="text"\][^{]*\{[^}]*width: 100%;[^}]*max-width: 40em;~', $css));
check('the box beside a form wraps its words instead of leaving the screen (D-1521)', (bool) preg_match('~\.taxmod-beside-facts \{[^}]*min-width: 0;[^}]*overflow-wrap: anywhere;~', $css));
check('the «?» or the explanation stands right after the field, the three columns shared by every row (D-1521)', (bool) preg_match('~\.taxmod-form-row \{[^}]*grid-template-columns: minmax\(6em, 14em\) minmax\(0, 40em\) minmax\(0, 1fr\);~', $css) && str_contains($css, ".taxmod-form-row > :nth-child(3) {\n    justify-self: start;"));
// Stefan 01.12. «bei Formularfeldern sollte der Text oben sein und nicht in der Mitte».
check('a field word stands level with the first line of its field, not in the middle of a tall field', (bool) preg_match('~\.taxmod-form-row \{[^}]*align-items: start;~', $css) && (bool) preg_match('~> \.taxmod-form-label,\s*\.taxmod-form-row > \.taxmod-hint \{[^}]*min-height: min\(100%, 40px\);~', $css));

echo $bad === 0 ? "\nall green\n" : "\n$bad failed\n";
exit($bad === 0 ? 0 : 1);
