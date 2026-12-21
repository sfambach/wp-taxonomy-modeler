<?php declare(strict_types=1);

/**
 * Stefan 21.12. («gleiche Darstellung = gleicher Baustein»): a module page is one of the page kinds, so Screen::list carries
 * what stands beside its lists too — a form or notice as a section card, a list without its own head, tiles under the bar.
 *
 *     WP_ROOT=… php scripts/dev/screen-list-sections-check.php
 */

define('WP_ADMIN', true);
define('WP_USE_THEMES', false);

require (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress') . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

wp_set_current_user(1);

use Taxmod\Core\Tile\Tile;
use Taxmod\WordPress\Admin\Screen;

$red = 0;

function claim(string $what, bool $holds, string $detail = ''): void
{
    global $red;
    echo ($holds ? 'ok   ' : 'FAIL ') . $what . ($holds || $detail === '' ? '' : ' — ' . substr($detail, 0, 400)) . "\n";
    $red += $holds ? 0 : 1;
}

$plain = Screen::list('Things', [['kinds' => 'Things', 'count' => 3, 'bar' => '<div id="bar1"></div>', 'table' => '<table id="t1"></table>']]);
$mixed = Screen::list('Things', [
    ['html' => '<form id="form1"></form>'],
    ['kinds' => 'Things', 'count' => 3, 'bar' => '<div id="bar2"></div>', 'table' => '<table id="t2"></table>', 'head' => false],
    ['title' => 'Defaults', 'html' => '<form id="form2"></form>'],
], '<nav id="steps"></nav>', tiles: [new Tile('Ready', '#', '2')]);

claim('a plain list keeps its head «Things (3)»', str_contains($plain, 'Things (3)'), $plain);
claim('a section without kinds is a card of its own', (bool) preg_match('#<section class="taxmod-page-section taxmod-card"><form id="form1">#', $mixed), $mixed);
claim('a section keeps its title', (bool) preg_match('#<section class="taxmod-page-section taxmod-card"><h2>Defaults</h2><form id="form2">#', $mixed), $mixed);
claim('head false leaves the list head out', ! str_contains($mixed, 'Things (3)') && str_contains($mixed, '<div id="bar2"></div><table id="t2">'), $mixed);
claim('the bar at the top and the tiles stand in the first card', (bool) preg_match('#taxmod-page-top"><nav id="steps"></nav>.*Ready#s', $mixed), $mixed);
claim('the order of the entries is kept', strpos($mixed, 'form1') < strpos($mixed, 't2') && strpos($mixed, 't2') < strpos($mixed, 'form2'));

claim('Screen::title draws the one part heading', Screen::title('Place types') === '<h2>Place types</h2>');
claim('Screen::title takes a named look and an anchor', Screen::title('Period', 'taxmod-tiles-heading', 'p') === '<h2 id="p" class="taxmod-tiles-heading">Period</h2>');
claim('Screen::title keeps a mark inside the heading', Screen::title('Order 7', after: ' <span>late</span>') === '<h2>Order 7 <span>late</span></h2>');

echo $red === 0 ? "screen-list-sections-check: green\n" : "screen-list-sections-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
