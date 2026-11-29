<?php declare(strict_types=1);

/**
 * D-1594: a reference list set to stand below each other fits its side. «A reference list under the complex renderer can be set, as a
 * setting at the field, to show its records one below the other instead of as a table: each record a block … fields that are tables
 * themselves beneath their name across the full width. Without the setting the table of D-937 stays.» Occasion, measured live at
 * record 45520: 16 columns, 3931 px against 683 px visible. Measured in a browser at that width, with the real renderer, drawer and
 * stylesheet. Needs WordPress (for its stylesheets) and node with playwright.
 *
 *     php scripts/dev/list-below-check.php [path/to/wordpress]
 *
 * @see docs/NewConcept/90-decision-log.md D-1594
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

use Taxmod\Core\Description\ComplexView;
use Taxmod\Core\Description\ListedRecord;
use Taxmod\Core\Description\TableView;
use Taxmod\Core\Renderer\Orientation;
use Taxmod\WordPress\Draw\EdgeDrawer;

$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $bad;
    echo ($passed ? '  OK   ' : '  FAIL ') . $what . ($passed || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $passed ? 0 : 1;
}

$drawer = new EdgeDrawer();
$input  = '<input type="text" style="width:100%">';
$heads  = static fn (array $names): array => array_map(static fn (string $n): array => ['name' => $n, 'hint' => ''], $names);
$table  = static fn (array $names, int $rows): TableView => new TableView([], $heads($names),
    array_fill(0, $rows, ['lead' => [], 'cells' => array_fill(0, count($names), $input), 'acts' => null]), false, Orientation::Horizontal, true, false);
// The sixteen columns measured live, three of them tables themselves.
$simple = ['Version', 'Bestückung', 'Aufbauaufwand', 'Geschätzte Kosten', 'Fertiger', 'Besonderheiten', 'Lagen', 'Stärke', 'Oberfläche', 'Kupfer aussen', 'Kupfer innen', 'Status', 'Lötstoppfarbe'];
$parts  = $table(['Ref', 'Part', 'Quantity', 'Value', 'Package', 'Side', 'Note', 'DNP'], 3);
$steps  = $table(['Schritt', 'Soll'], 2);
$lines  = implode('', array_map(static fn (string $n): string => '<div class="taxmod-form-row"><label class="taxmod-form-label">' . $n . '</label><span class="taxmod-form-field">' . $input . '</span></div>', $simple));
$record = new ComplexView([], [
    ['heading' => null, 'hint' => '', 'body' => ['<div class="taxmod-form">' . $lines . '</div>']],
    ['heading' => 'Positionen', 'hint' => '', 'body' => [$parts]],
    ['heading' => 'Prüfschritte', 'hint' => '', 'body' => [$steps]],
]);
$trash  = new \Taxmod\Core\Renderer\Control('do[1-2-3]', 'unlink_part', 'Take from the list', '', true, true, 'trash', 'f');
$below  = $drawer->draw(new ComplexView([], [['heading' => 'Revisionen', 'hint' => '', 'body' => [new ListedRecord($record, $trash), new ListedRecord($record, $trash)]]]));
$asRow  = ['lead' => [], 'cells' => [...array_fill(0, count($simple), $input), $parts, $steps], 'acts' => null];
$beside = $drawer->draw(new ComplexView([], [['heading' => 'Revisionen', 'hint' => '', 'body' => [new TableView([], $heads([...$simple, 'Positionen', 'Prüfschritte']), [$asRow, $asRow], false, Orientation::Horizontal, true, false)]]]));

check('set, each record is drawn as a block of its own', substr_count($below, '<div class="taxmod-list-record">') === 2 && ! str_contains(strstr($below, '<table', true) ?: '', '<tr'));
check('not set, the records stay rows of one table', ! str_contains($beside, 'taxmod-list-record') && substr_count($beside, '<table') === 5);

$styles = '';

foreach (['wp-includes/css/dashicons.css', 'wp-includes/css/buttons.css', 'wp-admin/css/common.css', 'wp-admin/css/forms.css'] as $sheet) {
    if (is_readable($root . '/' . $sheet)) {
        $styles .= '<link rel="stylesheet" href="file://' . $root . '/' . $sheet . '">';
    }
}

$styles .= '<link rel="stylesheet" href="file://' . dirname(__DIR__, 2) . '/assets/admin.css">';

$dir = sys_get_temp_dir() . '/taxmod-list-below-' . getmypid();
@mkdir($dir);
// The editing side of the preview as measured live: 683 px, scrolling sideways when something is wider.
$side = static fn (string $id, string $markup): string => '<div id="' . $id . '" class="taxmod-preview-side taxmod-record-form" style="width:683px;overflow-x:auto">' . $markup . '</div>';
file_put_contents($dir . '/page.html', '<!doctype html><html class="wp-toolbar"><head><meta charset="utf-8">' . $styles . '</head><body class="wp-admin wp-core-ui">'
    . $side('below', $below) . $side('beside', $beside) . '</body></html>');

$measure = <<<'JS'
const { chromium } = require('playwright');
(async () => {
  const browser = await chromium.launch();
  const page = await browser.newPage({ viewport: { width: 1400, height: 900 } });
  await page.goto('file://' + process.argv[2] + '/page.html');
  const out = await page.evaluate(() => {
    const below = document.getElementById('below'), beside = document.getElementById('beside');
    const boxes = Array.from(below.querySelectorAll('.taxmod-list-record'));
    const parts = below.querySelector('.taxmod-list-record .taxmod-complex-block > .taxmod-table');
    const act = boxes[0].querySelector(':scope > .taxmod-list-record-acts'), first = boxes[0].getBoundingClientRect();
    return { visible: below.clientWidth, below: below.scrollWidth, beside: beside.querySelector('.taxmod-complex-block > .taxmod-table').scrollWidth,
      boxes: boxes.map(b => Math.round(b.getBoundingClientRect().width)), under: boxes[1].getBoundingClientRect().top >= first.bottom - 1,
      partsBox: Math.round(parts.getBoundingClientRect().width), partsScroll: getComputedStyle(parts.parentElement).overflowX, partsLayout: getComputedStyle(parts).tableLayout,
      em: parseFloat(getComputedStyle(parts).fontSize), blockBox: Math.round(parts.parentElement.getBoundingClientRect().width),
      partsUnderName: parts.getBoundingClientRect().top >= parts.parentElement.querySelector('h4').getBoundingClientRect().bottom - 1,
      actInBox: act.getBoundingClientRect().right <= first.right + 1 && act.getBoundingClientRect().left > first.left + first.width / 2 && act.getBoundingClientRect().top >= first.top - 1 && act.getBoundingClientRect().top < first.top + 60 };
  });
  console.log(JSON.stringify(out));
  await browser.close();
})().catch(e => { console.log(JSON.stringify({ error: String(e) })); });
JS;
file_put_contents($dir . '/measure.js', $measure);
$m = json_decode((string) shell_exec('node ' . escapeshellarg($dir . '/measure.js') . ' ' . escapeshellarg($dir) . ' 2>&1'), true);

check('the browser measured', is_array($m) && ! isset($m['error']), is_array($m) ? (string) ($m['error'] ?? '') : 'no answer from node/playwright');

$m       = is_array($m) ? $m : [];
$visible = (int) ($m['visible'] ?? 0);

check('set, the side does not scroll sideways at 683 px', $visible > 0 && (int) ($m['below'] ?? 9999) <= $visible, 'needs ' . ($m['below'] ?? '?') . ' px of ' . $visible);
check('each block is as wide as the side, no wider', ($m['boxes'] ?? []) !== [] && max($m['boxes']) <= $visible && min($m['boxes']) >= $visible - 40, implode(', ', $m['boxes'] ?? []));
check('the blocks stand one below the other', ($m['under'] ?? false) === true);
check('a field that is a table stands beneath its name, and its block scrolls within itself', ($m['partsUnderName'] ?? false) === true && (int) ($m['blockBox'] ?? 9999) <= $visible && ($m['partsScroll'] ?? '') === 'auto', 'block ' . ($m['blockBox'] ?? '?') . ' px');
// Live-Check 49: «Positionen» 1327 px and «Anschlüsse» 1075 px at 637 px inside the box, 738 and 546 as cells of the table before.
check('a table in the box keeps the fixed columns of a table in a cell: eight columns take 42em, not their free width', ($m['partsLayout'] ?? '') === 'fixed' && (float) ($m['em'] ?? 0) > 0 && (int) ($m['partsBox'] ?? 9999) <= max($visible, (int) ceil(42 * $m['em']) + 3), 'table ' . ($m['partsBox'] ?? '?') . ' px');
check('what the row could do stands at the head of its block, on the right', ($m['actInBox'] ?? false) === true);
check('not set, the same records as a table need more than twice the side', (int) ($m['beside'] ?? 0) > 2 * $visible, ($m['beside'] ?? '?') . ' px');

if (getenv('TAXMOD_KEEP') === false) {
    array_map('unlink', glob($dir . '/*') ?: []);
    @rmdir($dir);
}

exit($bad === 0 ? 0 : 1);
