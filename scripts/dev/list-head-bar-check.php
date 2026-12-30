<?php declare(strict_types=1);

/**
 * Stefan 30.12.2026 (Eingebucht: «Der Kopffilter scheint allgemein nicht mehr zu funktionieren … oben die Toolbar zweizeilig
 * mittlerweile wieder»): the head of a list whose server draws no filter row and no menu «Columns», under a bar with a search of
 * the server's, two pages long (not `data-taxmod-complete`) — as nearly every module list is drawn.
 *
 * - the head's own filter row narrows the drawn rows (it was ignored whenever the server's search stood on the page);
 * - a form with nothing to see between the bar and the list (the receipt form) does not make the head draw a second bar;
 * - «Group by» stands in the head's own menu «Columns», not beside it in the bar;
 * - a date written out («30. Dezember 2026») is found by «30.12.», and a list of several pages says the filter narrows this page;
 * - ranges («>15», «1-25») work in the own row, and a cell's lines are read apart (Earth r82).
 *
 * Needs WordPress (markup helpers, stylesheets) and node with playwright.
 *
 *     php scripts/dev/list-head-bar-check.php [path/to/wordpress]
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Table;

$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $bad;
    echo ($passed ? '  OK   ' : '  FAIL ') . $what . ($passed || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $passed ? 0 : 1;
}

$admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
wp_set_current_user((int) ($admins[0] ?? 1));

$bar  = ListPage::bulkBar('b', 'taxmod-check', ['print' => 'Etiketten drucken'], '60 Bestellpositionen', '', false, [],
    ListPage::searchBox('f', '', 'Bestellung, Händler …', ['page' => 'taxmod-check']), '<span class="pagination-links">1 von 2</span>');
$rows = '';

foreach ([['AP0010', 'Widerstand', '10<br><span class="description">2 gebucht</span>', '30. Dezember 2026'], ['AP0020', 'Kondensator', '20', '3. Dezember 2026'], ['XY0030', 'Diode', '30', '30. November 2026']] as $i => $cells) {
    // Earth r81: a date cell as the modules draw it, its sort value (ISO) on an inner element, the written form shown.
    $iso    = ['30. Dezember 2026' => '2026-12-30', '3. Dezember 2026' => '2026-12-03', '30. November 2026' => '2026-11-30'][$cells[3]];
    $cells[3] = '<span data-taxmod-sort="' . $iso . '">' . $cells[3] . '</span>';
    $rows .= ListPage::row('b', (string) $i, $cells, '<a class="button button-small" href="#">Öffnen</a>', '');
}

// As the receipt form of «Eingebucht»: hidden fields and a default button only, between the bar and its list.
$form = '<form id="r" method="post"><input type="hidden" name="action" value="x"><button type="submit" aria-hidden="true" tabindex="-1" class="taxmod-default-submit"></button></form>';
$list = $bar . $form . Table::list([['Bestellung', ''], ['Material', ''], ['Menge', '6em'], ['Eingebucht am', '9em']], $rows);

$styles = '';

foreach (['wp-includes/css/dashicons.css', 'wp-includes/css/buttons.css', 'wp-admin/css/common.css', 'wp-admin/css/forms.css', 'wp-admin/css/list-tables.css'] as $sheet) {
    if (is_readable($root . '/' . $sheet)) {
        $styles .= '<link rel="stylesheet" href="file://' . $root . '/' . $sheet . '">';
    }
}

$assets = dirname(__DIR__, 2) . '/assets/';
$styles .= '<link rel="stylesheet" href="file://' . $assets . 'admin.css"><link rel="stylesheet" href="file://' . $assets . 'screen.css">';

$dir = sys_get_temp_dir() . '/taxmod-list-head-bar-' . getmypid();
@mkdir($dir);
file_put_contents($dir . '/page.html', '<!doctype html><html class="wp-toolbar"><head><meta charset="utf-8">' . $styles . '</head><body class="wp-admin wp-core-ui">'
    . '<div id="wpbody-content"><div class="wrap taxmod-page" style="width:1200px">' . $list . '</div></div>'
    . '<script src="file://' . $assets . 'list-head.js"></script></body></html>');

$measure = <<<'JS'
const { chromium } = require('playwright');
(async () => {
  const browser = await chromium.launch();
  const page = await browser.newPage({ viewport: { width: 1400, height: 900 } });
  await page.goto('file://' + process.argv[2] + '/page.html');
  const shown = () => page.evaluate(() => Array.from(document.querySelector('table.taxmod-list').tBodies[0].rows).filter(r => !r.hidden).length);
  const out = {};
  out.bars = await page.evaluate(() => document.querySelectorAll('.tablenav.top').length);
  out.groupInBar = await page.evaluate(() => !!document.querySelector('.tablenav.top select:not(.taxmod-columns-panel select)')
    && Array.from(document.querySelectorAll('.tablenav.top select')).some(s => !s.closest('.taxmod-columns-panel') && Array.from(s.options).some(o => o.value === '' && o.index === 0) && s.name === ''));
  out.groupInMenu = await page.evaluate(() => !!document.querySelector('.taxmod-columns-panel .taxmod-list-head-group select'));
  out.before = await shown();
  await page.click('button.taxmod-square[aria-expanded]');
  await page.fill('tr.taxmod-filter-row-client input >> nth=0', 'AP00');
  out.filtered = await shown();
  await page.fill('tr.taxmod-filter-row-client input >> nth=0', '');
  out.cleared = await shown();
  out.count = await page.evaluate(() => document.querySelector('.tablenav.top .displaying-num').textContent);
  await page.fill('tr.taxmod-filter-row-client input >> nth=3', '30.12.');
  out.date = await shown();
  out.countPage = await page.evaluate(() => document.querySelector('.tablenav.top .displaying-num').textContent);
  await page.fill('tr.taxmod-filter-row-client input >> nth=3', '03.12.2026');
  out.datePadded = await shown();
  await page.fill('tr.taxmod-filter-row-client input >> nth=3', '30. Dez');
  out.dateWord = await shown();
  await page.fill('tr.taxmod-filter-row-client input >> nth=3', 'Dezember');
  out.month = await shown();
  await page.fill('tr.taxmod-filter-row-client input >> nth=3', '30.12.2026');
  out.full = await shown();
  await page.fill('tr.taxmod-filter-row-client input >> nth=3', '');
  // Earth r82: ranges in the own row, and a cell's lines read apart («10», «2 gebucht» — not «102 gebucht»).
  const qty = async term => { await page.fill('tr.taxmod-filter-row-client input >> nth=2', term); return shown(); };
  out.more = await qty('>15');
  out.span = await qty('1-25');
  out.glued = await qty('102');
  out.line = await qty('2 gebucht');
  await qty('');
  console.log(JSON.stringify(out));
  await browser.close();
})().catch(e => { console.log(JSON.stringify({ error: String(e) })); });
JS;
file_put_contents($dir . '/measure.js', $measure);
$m = json_decode((string) shell_exec('node ' . escapeshellarg($dir . '/measure.js') . ' ' . escapeshellarg($dir) . ' 2>&1'), true);

check('the browser measured', is_array($m) && ! isset($m['error']), is_array($m) ? (string) ($m['error'] ?? '') : 'no answer from node/playwright');
$m = is_array($m) ? $m : [];
check('one bar: the head uses the bar above, past a form with nothing to see', ($m['bars'] ?? 0) === 1, 'bars ' . ($m['bars'] ?? '?'));
check('«Group by» stands in the menu «Columns», not in the bar', ($m['groupInMenu'] ?? false) === true && ($m['groupInBar'] ?? true) === false);
check('the head\'s filter row narrows the drawn rows under a server search, not complete', ($m['before'] ?? 0) === 3 && ($m['filtered'] ?? 0) === 2,
    sprintf('%s rows, %s after «AP00»', $m['before'] ?? '?', $m['filtered'] ?? '?'));
check('an emptied filter shows every row again', ($m['cleared'] ?? 0) === 3);
check('a date column reads «30.12.» as «30. Dezember 2026»', ($m['date'] ?? 0) === 1, ($m['date'] ?? '?') . ' rows');
check('… and «03.12.2026» as «3. Dezember 2026»', ($m['datePadded'] ?? 0) === 1, ($m['datePadded'] ?? '?') . ' rows');
check('… and the written form as before', ($m['dateWord'] ?? 0) === 1, ($m['dateWord'] ?? '?') . ' rows');
check('… «Dezember» finds both December dates (cell with an ISO sort value)', ($m['month'] ?? 0) === 2, ($m['month'] ?? '?') . ' rows');
check('… «30.12.2026» finds one', ($m['full'] ?? 0) === 1, ($m['full'] ?? '?') . ' rows');
check('«>15» in a number column finds 20 and 30 (own row, Earth r82)', ($m['more'] ?? 0) === 2, ($m['more'] ?? '?') . ' rows');
check('«1-25» finds 10 and 20', ($m['span'] ?? 0) === 2, ($m['span'] ?? '?') . ' rows');
check('a cell\'s lines are read apart: «102» finds nothing, «2 gebucht» finds its row', ($m['glued'] ?? 1) === 0 && ($m['line'] ?? 0) === 1,
    sprintf('«102» %s, «2 gebucht» %s', $m['glued'] ?? '?', $m['line'] ?? '?'));
check('a list of several pages says the filter narrows this page', str_contains((string) ($m['countPage'] ?? ''), 'on this page'), (string) ($m['countPage'] ?? ''));

if (getenv('TAXMOD_KEEP') === false) {
    array_map('unlink', glob($dir . '/*') ?: []);
    @rmdir($dir);
}

exit($bad === 0 ? 0 : 1);
