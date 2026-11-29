<?php declare(strict_types=1);

/**
 * D-1587: in a table drawn inside a cell, the column of a searching picker is wide enough for its name. Architecture gate 29.11.
 * (Live-Check 42): «Die Spalte „Part“ ist weiterhin nur 66 px breit. Die Stückliste hat table-layout: fixed, 8 Spalten zu je 66 px …
 * die td mit overflow: hidden schneidet ihn ab.» Measured in a browser, with the real drawer and the real stylesheet. Needs WordPress
 * (for its stylesheets) and node with playwright.
 *
 *     php scripts/dev/search-column-check.php [path/to/wordpress]
 *
 * @see docs/NewConcept/90-decision-log.md D-1587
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

use Taxmod\Core\Description\RecordPicker;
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
$words  = ['open' => 'Open', 'clear' => 'Clear', 'search' => 'Search', 'tree' => 'Tree'];
$name   = 'Arduino Uno Rev3 SMD';
// Live-Check 44: «9 von 17 Namen enden mit „…“» — a name longer than the column.
$long   = 'Widerstand Metallschicht 10 kΩ · ±1 % · 0207 · 0,6 W · axial';
// The part list as it stands live: eight columns, the second one a picker that searches (from 500 records under its target).
$heads  = array_map(static fn (string $n): array => ['name' => $n, 'hint' => ''], ['Ref', 'Part', 'Quantity', 'Value', 'Package', 'Side', 'Note', 'DNP']);
$input  = '<input type="text" style="width:100%">';
$row    = static fn (int $i, ?int $chosen, string $word = ''): array => [
    'lead'  => [],
    'cells' => [$input, RecordPicker::bySearch('v[' . $i . ']', 'f', $chosen, $chosen === null ? '' : ($word === '' ? $name : $word), null, $words, false, '', 7), $input, $input, $input, $input, $input, $input],
    'acts'  => null,
];
$inner  = new TableView([], $heads, [$row(1, 11), $row(2, null), $row(3, 12, $long)], false, Orientation::Horizontal, true, false);
$plain  = new TableView([], $heads, [['lead' => [], 'cells' => array_fill(0, 8, $input), 'acts' => null]], false, Orientation::Horizontal, true, false);
// Live-Check 44: «Die Revisionen-Tabelle ist 4337 px breit» — a table of two columns must not ask for the width of eight.
$small  = new TableView([], array_slice($heads, 0, 2), [['lead' => [], 'cells' => [$input, $input], 'acts' => null]], false, Orientation::Horizontal, true, false);
$outer  = static fn (TableView $in): string => $drawer->draw(new TableView([], [['name' => 'Revision', 'hint' => ''], ['name' => 'Positions', 'hint' => '']],
    [['lead' => [], 'cells' => [$input, $in], 'acts' => null]], false, Orientation::Horizontal, true, false));

$styles = '';

foreach (['wp-includes/css/dashicons.css', 'wp-includes/css/buttons.css', 'wp-admin/css/common.css', 'wp-admin/css/forms.css'] as $sheet) {
    if (is_readable($root . '/' . $sheet)) {
        $styles .= '<link rel="stylesheet" href="file://' . $root . '/' . $sheet . '">';
    }
}

$styles .= '<link rel="stylesheet" href="file://' . dirname(__DIR__, 2) . '/assets/admin.css">';

$dir = sys_get_temp_dir() . '/taxmod-search-column-' . getmypid();
@mkdir($dir);
// The preview's editing side is about 520 px wide; the record block scrolls sideways.
file_put_contents($dir . '/page.html', '<!doctype html><html class="wp-toolbar"><head><meta charset="utf-8">' . $styles . '</head><body class="wp-admin wp-core-ui">'
    . '<div class="taxmod-record-form" style="width:520px;overflow-x:auto"><div id="searching">' . $outer($inner) . '</div><div id="plain">' . $outer($plain) . '</div></div>'
    . '<div class="taxmod-record-form" style="width:60px;overflow-x:auto"><div id="small">' . $outer($small) . '</div><div id="wide">' . $outer($plain) . '</div></div></body></html>');

$measure = <<<'JS'
const { chromium } = require('playwright');
(async () => {
  const browser = await chromium.launch();
  const page = await browser.newPage({ viewport: { width: 1400, height: 900 } });
  await page.goto('file://' + process.argv[2] + '/page.html');
  const out = await page.evaluate(() => {
    const table = id => document.querySelector('#' + id + ' td .taxmod-table');
    const widths = t => Array.from(t.querySelectorAll('thead th')).map(h => Math.round(h.getBoundingClientRect().width));
    const t = table('searching'), word = t.querySelector('.taxmod-record-taken .taxmod-record-word'), cell = word.closest('td');
    const quick = t.querySelector('.taxmod-record-remote:not(.taxmod-record-taken) .taxmod-record-quick');
    // The name as wide as it would be on one line, without the opener's own ellipsis.
    const probe = document.createElement('span'); probe.style.cssText = 'position:absolute;visibility:hidden;white-space:nowrap;font:' + getComputedStyle(word).font;
    probe.textContent = word.textContent; document.body.appendChild(probe);
    const lang = t.querySelectorAll('.taxmod-record-taken .taxmod-record-word')[1], line = parseFloat(getComputedStyle(lang).lineHeight) || 20;
    const taken = Array.from(cell.querySelector('.taxmod-record-pick').children).filter(e => e.offsetParent !== null);
    const used = taken.reduce((sum, e) => sum + e.getBoundingClientRect().width, 0) + (taken.length - 1) * (parseFloat(getComputedStyle(cell.querySelector('.taxmod-record-pick')).columnGap) || 0);
    const inner = cell.clientWidth - parseFloat(getComputedStyle(cell).paddingLeft) - parseFloat(getComputedStyle(cell).paddingRight);
    return { free: Math.round(inner - used), longCut: lang.scrollWidth > lang.clientWidth + 1, longLines: Math.round(lang.getBoundingClientRect().height / line),
      longInCell: lang.getBoundingClientRect().right <= lang.closest('td').getBoundingClientRect().right + 1,
      small: Math.round(table('small').getBoundingClientRect().width), wide: Math.round(table('wide').getBoundingClientRect().width),
      em: parseFloat(getComputedStyle(table('wide')).fontSize), layout: getComputedStyle(t).tableLayout, searching: widths(t), plain: widths(table('plain')), name: Math.ceil(probe.getBoundingClientRect().width),
      word: Math.round(word.getBoundingClientRect().width), cut: word.scrollWidth > word.clientWidth,
      buttonsInCell: Array.from(cell.querySelectorAll('.button, button')).filter(e => e.offsetParent !== null).every(e => e.getBoundingClientRect().right <= cell.getBoundingClientRect().right + 1),
      cellOverflow: getComputedStyle(cell).overflowX, quick: Math.round(quick.getBoundingClientRect().width),
      quickInCell: quick.getBoundingClientRect().right <= quick.closest('td').getBoundingClientRect().right + 1 };
  });
  console.log(JSON.stringify(out));
  await browser.close();
})().catch(e => { console.log(JSON.stringify({ error: String(e) })); });
JS;
file_put_contents($dir . '/measure.js', $measure);
$m = json_decode((string) shell_exec('node ' . escapeshellarg($dir . '/measure.js') . ' ' . escapeshellarg($dir) . ' 2>&1'), true);

check('the browser measured', is_array($m) && ! isset($m['error']), is_array($m) ? (string) ($m['error'] ?? '') : 'no answer from node/playwright');

$m        = is_array($m) ? $m : [];
$column   = (int) ($m['searching'][1] ?? 0);
$others   = array_values(array_diff_key($m['searching'] ?? [], [1 => true]));
$plainMin = ($m['plain'] ?? []) === [] ? 0 : min($m['plain']);

check('the nested table keeps its fixed columns', ($m['layout'] ?? '') === 'fixed');
check('the column of the searching picker is wide enough for its name', $column >= 200 && $column >= (int) ($m['name'] ?? 999), "column {$column} px, name " . ($m['name'] ?? '?') . ' px');
check('the chosen name is not cut', ($m['cut'] ?? true) === false && (int) ($m['word'] ?? 0) >= (int) ($m['name'] ?? 999), 'word ' . ($m['word'] ?? '?') . ' px');
check('the picker and its buttons stay inside their cell', ($m['buttonsInCell'] ?? false) === true);
check('the search field of an empty row stands inside its cell', ($m['quickInCell'] ?? false) === true && (int) ($m['quick'] ?? 0) >= 150, 'field ' . ($m['quick'] ?? '?') . ' px');
check('the cell lets the list of hits reach past it', ($m['cellOverflow'] ?? '') === 'visible');
check('the other columns are no narrower than without a searching picker', $others !== [] && $plainMin > 0 && min($others) >= $plainMin - 1, 'others ' . implode(', ', $others) . ', plain ' . $plainMin);

check('the name takes the whole cell beside its buttons', abs((int) ($m['free'] ?? 99)) <= 4, 'free ' . ($m['free'] ?? '?') . ' px');
check('a name longer than the column breaks into lines and is not cut', ($m['longCut'] ?? true) === false && (int) ($m['longLines'] ?? 0) >= 2 && ($m['longInCell'] ?? false) === true, ($m['longLines'] ?? '?') . ' lines');

$em = (float) ($m['em'] ?? 0);
check('a nested table of eight columns keeps its 42em', $em > 0 && abs((int) ($m['wide'] ?? 0) - 42 * $em) <= 3, ($m['wide'] ?? '?') . ' px');
check('a nested table of two columns is no wider than two columns need', $em > 0 && (int) ($m['small'] ?? 9999) <= 14 * $em + 3, ($m['small'] ?? '?') . ' px, 14em = ' . round(14 * $em));
check('the searching table grows by its picker\'s column, not by more', $em > 0 && array_sum($m['searching'] ?? []) <= 57 * $em + 3 && $column >= 20 * $em - 2, 'table ' . array_sum($m['searching'] ?? []) . ' px, 57em = ' . round(57 * $em));

if (getenv('TAXMOD_KEEP') === false) {
    array_map('unlink', glob($dir . '/*') ?: []);
    @rmdir($dir);
}

exit($bad === 0 ? 0 : 1);
