<?php declare(strict_types=1);

/**
 * Load time 22.12.: a dialog whose body is a {@see \Taxmod\WordPress\Admin\ListPage::lazyDetails()} placeholder loads it when the
 * dialog opens, once only — not with the page (the print dialog per lot in «Eingebucht» was 311 dialogs drawn in the page).
 *
 * In a real browser, with the markup this WordPress draws (DialogMarkup + lazyDetails) and admin-ajax answered by the check:
 * - nothing is asked while the page loads;
 * - opening the dialog asks once, fills the body and says so (`taxmod:details`);
 * - closing and opening again asks nothing more; a second dialog asks for its own.
 *
 *     WP_ROOT=/path/to/wordpress php scripts/dev/lazy-dialog-check.php
 *
 * Needs node with playwright.
 */

define('WP_ADMIN', true);
define('WP_USE_THEMES', false);
require (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress') . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';

use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Draw\DialogMarkup;

$failed = 0;
$claim  = static function (string $what, bool $holds, string $detail = '') use (&$failed): void {
    echo ($holds ? 'ok   ' : 'FAIL ') . $what . ($holds || $detail === '' ? '' : ' — ' . $detail) . "\n";
    $failed += $holds ? 0 : 1;
};

wp_set_current_user(1);
$dialog = static fn (string $id, string $lot): string => DialogMarkup::of($id, 'Print', 'Print a label',
    '<span class="taxmod-dialog-body">' . ListPage::lazyDetails('check_lot_label', ['lot' => $lot]) . '</span>', '', 'button', 'OK', 'Cancel');
$markup = $dialog('dlg-a', '11') . $dialog('dlg-b', '12');
$markup = str_replace(esc_url(admin_url('admin-ajax.php')), 'http://taxmod.test/ajax', $markup);

$dir = sys_get_temp_dir() . '/taxmod-lazy-dialog-' . getmypid();
@mkdir($dir);
file_put_contents($dir . '/page.html', '<!doctype html><html><head><meta charset="utf-8"></head><body>' . $markup
    . '<script>window.loaded=[];document.addEventListener("taxmod:details",function(e){window.loaded.push(e.target.textContent)});</script></body></html>');
file_put_contents($dir . '/measure.js', <<<'JS'
const { chromium } = require('playwright');
const fs = require('fs');
const dir = process.argv[2];
(async () => {
  const out = { errors: [], asks: [] };
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage();
    page.on('pageerror', e => out.errors.push(String(e)));
    await page.route('http://taxmod.test/**', route => {
      const r = route.request();
      if (r.url().endsWith('/ajax')) {
        const args = JSON.parse(new URLSearchParams(r.postData()).get('args'));
        out.asks.push(args.lot);
        return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ success: true, data: { html: '<b class="filled">lot ' + args.lot + '</b>' } }) });
      }
      return route.fulfill({ contentType: 'text/html', body: fs.readFileSync(dir + '/page.html') });
    });
    await page.goto('http://taxmod.test/page.html');
    await page.waitForTimeout(300);
    out.atLoad = out.asks.length;
    await page.click('label[for="dlg-a"]');
    await page.waitForSelector('#dlg-a ~ .taxmod-dialog .filled, .filled', { timeout: 3000 }).catch(() => null);
    out.afterOpen = out.asks.slice();
    out.filled = await page.$$eval('.filled', e => e.map(x => x.textContent));
    out.events = await page.evaluate(() => window.loaded.slice());
    await page.evaluate(() => { const s = document.getElementById('dlg-a'); s.checked = false; s.dispatchEvent(new Event('change', { bubbles: true })); });
    await page.click('label[for="dlg-a"]');
    await page.waitForTimeout(300);
    out.again = out.asks.length;
    await page.click('label[for="dlg-b"]');
    await page.waitForTimeout(500);
    out.second = out.asks.slice();
  } catch (e) { out.errors.push(String(e)); }
  await browser.close();
  console.log(JSON.stringify(out));
})();
JS);

$raw = (string) shell_exec('cd ' . escapeshellarg($dir) . ' && NODE_PATH=$(npm root -g) node measure.js ' . escapeshellarg($dir) . ' 2>&1');
$out = json_decode(trim((string) strrchr("\n" . trim($raw), "\n")), true);

if (! is_array($out)) {
    echo "FAIL browser — " . $raw . "\n";
    exit(1);
}

$claim('no script error', $out['errors'] === [], implode(' | ', $out['errors']));
$claim('the page asks nothing while it loads', $out['atLoad'] === 0, (string) $out['atLoad']);
$claim('opening the dialog asks once for its body', $out['afterOpen'] === ['11'], json_encode($out['afterOpen']));
$claim('the body is filled and says so', $out['filled'] === ['lot 11'] && $out['events'] === ['lot 11'], json_encode([$out['filled'], $out['events']]));
$claim('opening again asks nothing more', $out['again'] === 1, (string) $out['again']);
$claim('a second dialog asks for its own', $out['second'] === ['11', '12'], json_encode($out['second']));

echo $failed === 0 ? "lazy-dialog-check: all green\n" : "lazy-dialog-check: {$failed} FAILED\n";
exit($failed === 0 ? 0 : 1);
