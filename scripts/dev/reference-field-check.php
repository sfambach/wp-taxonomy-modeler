<?php declare(strict_types=1);
/**
 * D-1684: a reference field stands with its functions in one line — field · tree · create · view; «view» appears once something
 * is chosen and follows the link rule (D-1680/D-1682).
 *
 *     php scripts/dev/reference-field-check.php [path/to/wordpress]
 *
 * @see docs/NewConcept/90-decision-log.md D-1684
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Taxmod\WordPress\Admin\Link;
use Taxmod\WordPress\Admin\ListPage;

$bad = 0;

function check(string $what, bool $passed): void
{
    global $bad;
    echo ($passed ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $passed ? 0 : 1;
}

remove_all_filters(Link::AREAS);
remove_all_filters(Link::AREA);
$_GET = ['page' => 'taxmod-logistik'];

$field  = '<input type="text" name="model_search[7]"><input type="hidden" name="model[7]" value="">';
$tree   = '<button type="button" class="button taxmod-square">T</button>';
$create = '<button type="button" class="button taxmod-square">+</button>';
$url    = admin_url('admin.php?page=taxmod-stock&tab=material&thing=%d&view=daten');

$empty  = ListPage::referenceField($field, $tree, $create, '', $url, 'model[7]');
$chosen = ListPage::referenceField($field, $tree, $create, sprintf($url, 42));
$alone  = ListPage::referenceField($field);
$js     = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/admin.js');
$css    = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/admin.css');

check('V1: field · tree · create · view in one line, in that order', strpos($empty, 'model_search') < strpos($empty, '>T<') && strpos($empty, '>T<') < strpos($empty, '>+<') && strpos($empty, '>+<') < strpos($empty, 'taxmod-reference-view') && str_starts_with($empty, '<span class="taxmod-ref">'));
check('V3: nothing chosen — «view» waits hidden, knowing where to point', str_contains($empty, '<a hidden ') && str_contains($empty, 'data-taxmod-ref-input="model[7]"') && str_contains($empty, 'data-taxmod-ref-view="'));
check('V3: waiting, «view» already knows the tab of the area it will open', str_contains($empty, 'target="taxmod-stock"'));
check('V3: something chosen — «view» shows, pointing at it', ! str_contains($chosen, '<a hidden ') && str_contains($chosen, 'thing=42'));
check('V3: «view» follows the link rule: another area opens its tab', str_contains($chosen, 'target="taxmod-stock"') && (str_contains($chosen, 'öffnet in neuem Tab') || str_contains($chosen, 'opens in a new tab')));
check('V4: «view» is a square with its word as tooltip', str_contains($chosen, 'taxmod-square') && preg_match('/title="Ansehen|title="View/', $chosen) === 1);
check('a field without functions stays just the field', $alone === '<span class="taxmod-ref">' . $field . '</span>');
$proto = ListPage::referenceView($url, 'thing[');
check('V3, a list: «view» is drawn once for the page, for the fields of one chooser', str_starts_with($proto, '<template data-taxmod-ref-proto="thing["') && str_contains($proto, 'data-taxmod-ref-view="') && str_contains($proto, 'target="taxmod-stock"'));
check('the script copies the page\'s «view» into a field once something is chosen there', str_contains($js, 'template[data-taxmod-ref-proto]') && str_contains($js, 'cloneNode'));
check('the script shows «view» on a choice and fills the address', str_contains($js, 'data-taxmod-ref-view') && str_contains($js, "replace( '%d'"));
check('the script reads a record picker\'s checked radio, not its first', str_contains($js, '"]:checked\'') );
check('the stylesheet keeps the line together', str_contains($css, '.taxmod-ref {') && str_contains($css, 'display: inline-flex'));
// Sichtprüfung Earth 03.12. (0.2.323): two eyes on a chosen row, an eye on an empty row, no tree beside a choice, a row wider than its card.
check('a field that draws its own «view» gets no second one from the page', str_contains($js, "'[data-taxmod-ref-view], .taxmod-reference-view'"));
check('a hidden «view» stays hidden although a square sets its display', str_contains($css, ".taxmod-ref [hidden] {\n    display: none !important;"));
check('V1: the tree stays beside a chosen record', str_contains($css, '.taxmod-ref .taxmod-record-taken > .taxmod-record-browse[hidden]'));
check('a control in a fixed table never grows past its cell (Lagerort and Aktionen stay in the card)', str_contains($css, ".wp-list-table.fixed td select,") && str_contains($css, "max-width: 100%;\n    min-width: 0;\n    box-sizing: border-box;"));
check('a field and its save button share a fixed cell (Einkauf, Bedarf: «Menge»)', str_contains($css, ".wp-list-table.fixed td form.taxmod-nowrap { display: flex;") && str_contains($css, ".wp-list-table.fixed td form.taxmod-nowrap > input { flex: 1 1 auto; width: auto; }"));
check('the line breaks before it widens its table', str_contains($css, "flex-wrap: wrap;\n    align-items: center;\n    gap: 10px;"));

exit($bad === 0 ? 0 : 1);
