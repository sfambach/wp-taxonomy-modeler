<?php declare(strict_types=1);

/**
 * The split layout (Stefan 21.12., «Split Layout … für mehrere Splits, nicht nur für 2»): any number of areas side by side as one
 * CSS grid, widths from the page, unsafe widths fall back to the rest; the model editor's tree | node is drawn by it, not by a table.
 *
 *     php scripts/dev/split-layout-check.php [path/to/wordpress]
 *
 * Renders in a local WordPress inside the no-write bracket.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';

use Taxmod\WordPress\Admin\Split;

$red = 0;
$say = static function (bool $ok, string $what) use (&$red): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
    $red += $ok ? 0 : 1;
};

$three = Split::layout([
    ['html' => '<p>A</p>', 'width' => '300px', 'class' => 'one'],
    ['html' => '<p>B</p>', 'width' => '2fr', 'id' => 'mid'],
    ['html' => '<p>C</p>'],
], 'outer');

$say(str_starts_with($three, '<div class="taxmod-split outer" style="--taxmod-split-columns:300px 2fr minmax(0,1fr)">'), 'three areas: one grid, the widths in order, the last takes the rest');
$say(substr_count($three, 'class="taxmod-split-pane') === 3, 'every area is a pane of its own');
$say(str_contains($three, '<div class="taxmod-split-pane one"><p>A</p></div>') && str_contains($three, 'id="mid"'), 'a pane keeps its look and its anchor');
$say(! str_contains($three, '<table'), 'no layout table');

$bad = Split::layout([['html' => 'x', 'width' => '1px;background:red'], ['html' => 'y', 'width' => '31%']]);
$say(str_contains($bad, '--taxmod-split-columns:minmax(0,1fr) 31%'), 'a width that is no plain length falls back to the rest');

$nodes = (string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/NodesScreen.php');
$say(str_contains($nodes, "Split::layout(\$panes, 'taxmod-node-layout'") && ! str_contains($nodes, '<table class="taxmod-node-layout'), 'the model editor draws tree | node with the split layout');

$css = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/admin.css');
$say(str_contains($css, 'grid-template-columns: var(--taxmod-split-columns') && str_contains($css, '@media (max-width: 782px) { .taxmod-split { grid-template-columns: minmax(0,1fr); } }'), 'the stylesheet lays the areas out and stacks them on a narrow screen');

echo $red === 0 ? "split-layout-check: green\n" : "split-layout-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
