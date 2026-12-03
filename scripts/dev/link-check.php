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

$material = admin_url('admin.php?page=taxmod-stock&tab=material&thing=42&view=bestand');
$order    = admin_url('admin.php?page=taxmod-lager-modul&module=taxmod-fertigung&auftrag=7');

check('L6: the area of a page is its page', Link::area($material) === 'taxmod-stock');
check('L6: the area of a module page is its module', Link::area($order) === 'taxmod-fertigung');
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

exit($bad === 0 ? 0 : 1);
