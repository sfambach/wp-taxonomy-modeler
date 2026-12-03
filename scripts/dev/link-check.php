<?php declare(strict_types=1);
/**
 * Links and browser tabs (D-1680): one building block decides the tab — same area same tab, another area its own named tab,
 * a foreign site or a page outside Taxmod a new tab, and every link leaving the tab carries ↗ with its tooltip.
 *
 *     php scripts/dev/link-check.php [path/to/wordpress]
 *
 * @see docs/NewConcept/90-decision-log.md D-1680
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

$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $bad;
    echo ($passed ? '  OK   ' : '  FAIL ') . $what . ($passed || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $passed ? 0 : 1;
}

// The rules themselves, without what the active modules answer (their own checks test that).
remove_all_filters(Link::AREAS);
remove_all_filters(Link::AREA);

$material = admin_url('admin.php?page=taxmod-stock&tab=material&thing=42&view=bestand');
$order    = admin_url('admin.php?page=taxmod-lager-modul&module=taxmod-fertigung&auftrag=7');

check('L6: the area of a page is its page', Link::area($material) === 'taxmod-stock');
check('L6: the area of a module page is its module', Link::area($order) === 'taxmod-fertigung');
check('L6: two pages of the modeller are one area', Link::area(admin_url('admin.php?page=taxmod-inbox')) === Link::area(admin_url('admin.php?page=taxmod&taxmod_node=4')));
check('L2: a jump between two pages of the modeller stays in the tab', Link::target(admin_url('admin.php?page=taxmod-inbox'), Link::area(admin_url('admin.php?page=taxmod'))) === '');

add_filter(Link::AREAS, static fn (array $areas): array => $areas + ['taxmod-stock' => 'taxmod-lager', 'taxmod-stock-einkauf' => 'taxmod-lager']);
check('L6: a module names the area of its pages', Link::area($material) === 'taxmod-lager');
check('L2: two pages of one module give the same target \'\'', Link::target(admin_url('admin.php?page=taxmod-stock-einkauf'), Link::area($material)) === '');
check('L3: from a module to the modeller opens the modeller\'s tab', Link::target(admin_url('admin.php?page=taxmod'), 'taxmod-lager') === 'taxmod');
remove_all_filters(Link::AREAS);

add_filter(Link::AREA, static fn (string $area, string $page, string $tab): string => $page === 'taxmod-stock' ? ($tab === 'material' ? 'stammdaten' : 'bestand') : $area, 10, 3);
check('L6: a module can answer the area per tab (one page, two areas)', Link::area($material) === 'stammdaten' && Link::area(admin_url('admin.php?page=taxmod-stock&tab=verbrauch')) === 'bestand');
check('L3: from one tab of a page to a tab in another area opens a tab', Link::target($material, 'bestand') === 'stammdaten');
remove_all_filters(Link::AREA);

check('L2: same area, same tab', Link::target($material, 'taxmod-stock') === '');
check('L3/L4: another area opens in that area\'s named tab', Link::target($material, 'taxmod-fertigung') === 'taxmod-stock');
check('L5: a foreign site opens in a new tab', Link::target('https://example.invalid/item/1', 'taxmod-stock') === '_blank');
check('L5: a page outside Taxmod opens in a new tab', Link::target(admin_url('post.php?post=1&action=edit'), 'taxmod-stock') === '_blank');
check('an anchor on the page stays in the tab', Link::target('#taxmod-stock-lot-5', 'taxmod-stock') === '');

$same  = Link::to($material, 'Widerstand <10k>', 'taxmod-record-link', '', 'taxmod-stock');
$other = Link::to($material, 'Widerstand', '', '', 'taxmod-fertigung');

check('L1: the label is the escaped link text', str_contains($same, 'Widerstand &lt;10k&gt;') && str_contains($same, 'class="taxmod-record-link"'));
check('L2: a link in the same tab has no target and no ↗', ! str_contains($same, 'target=') && ! str_contains($same, 'dashicons-external'));
check('L4: a link to another area names its tab', str_contains($other, 'target="taxmod-stock"') && str_contains($other, 'rel="noopener"'));
check('L5: a link leaving the tab carries ↗ with its tooltip', str_contains($other, 'dashicons-external') && str_contains($other, 'title="'));

$_GET['page'] = 'taxmod-fertigung';
$button = \Taxmod\WordPress\Admin\ListPage::button('Nachbestellen', $material, true);
$square = \Taxmod\WordPress\Admin\ListPage::iconLink('hammer', 'Fertigung', $material);
$act    = \Taxmod\WordPress\Admin\ListPage::button('Herunterladen', admin_url('admin-post.php?action=taxmod_export'));
$here   = \Taxmod\WordPress\Admin\ListPage::button('Zur Liste', admin_url('admin.php?page=taxmod-fertigung&tab=boxes'));
unset($_GET['page']);

check('L1: a text button that is a link to another area opens that area\'s tab with ↗', str_contains($button, 'target="taxmod-stock"') && str_contains($button, 'dashicons-external'));
check('L1: an icon square to another area opens that tab and says so in its tooltip', str_contains($square, 'target="taxmod-stock"') && str_contains($square, 'opens in a new tab'));
check('L1: a button to an act (admin-post) or into the same area stays in the tab', ! str_contains($act, 'target=') && ! str_contains($here, 'target='));

exit($bad === 0 ? 0 : 1);
