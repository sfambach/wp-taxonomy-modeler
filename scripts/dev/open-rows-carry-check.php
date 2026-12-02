<?php declare(strict_types=1);

/**
 * A field row opened by the script stays open through the next act: its edge id is carried in the address and in every form
 * that sends the page's circumstances (`taxmod_open_rows`), and closing it takes the id out again.
 *
 * ⚠️ *His report 2026-12-02: «wenn ich ein feld ausblende minimiert sich die Feldansicht automatisch». The act ran without a
 * reload (D-1408), but the server never heard of the row the script had opened, drew it closed, and the page update removed it.*
 *
 *     php scripts/dev/open-rows-carry-check.php
 *
 * Needs no WordPress; needs node with playwright.
 *
 * @see docs/NewConcept/90-decision-log.md D-666, D-1408
 */

$self   = dirname(__DIR__, 2);
$failed = 0;

function claim(string $what, bool $holds, string $detail = ''): void
{
    global $failed;
    echo ($holds ? 'ok   ' : 'FAIL ') . $what . ($holds || $detail === '' ? '' : ' — ' . $detail) . "\n";
    $failed += $holds ? 0 : 1;
}

$circumstances = '<input type="hidden" name="taxmod_collapsed" value="x"><input type="hidden" name="taxmod_open_for" value="7">';
$rowForm       = static fn (int $edge): string => '<form method="post" id="f' . $edge . '" action="http://taxmod.test/admin-post.php">'
    . '<input type="hidden" name="action" value="taxmod_node"><input type="hidden" name="id" value="7">'
    . '<input type="hidden" name="_taxmod_nonce" value="n">' . $circumstances
    . '<button name="do" value="toggle_field_hide">hide</button></form>';
$row           = static fn (int $edge): string => '<tr data-taxmod-relation="' . $edge . '"><td>' . $rowForm($edge) . '</td></tr>'
    . '<tr class="taxmod-field-fold"><td><button id="fold' . $edge . '" name="do" value="toggle_field_settings" form="f' . $edge . '">'
    . '<span class="taxmod-icon-glyph">▸</span></button></td></tr>';

$dir = sys_get_temp_dir() . '/taxmod-open-rows-' . getmypid();
@mkdir($dir);
copy($self . '/assets/admin.js', $dir . '/admin.js');
file_put_contents($dir . '/page.html', '<!doctype html><html><head><meta charset="utf-8"><title>rows</title></head><body><div class="wrap">'
    . '<table><tbody>' . $row(11) . $row(12) . '</tbody></table>'
    . '<form method="post" id="plain" action="http://taxmod.test/admin-post.php"><input name="x"></form>'
    . '</div><script src="admin.js"></script></body></html>');

file_put_contents($dir . '/measure.js', <<<'JS'
const { chromium } = require('playwright');
const fs = require('fs');
const dir = process.argv[2];
(async () => {
  const out = { errors: [] };
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage();
    page.on('pageerror', e => out.errors.push(String(e)));
    let posted = 0;
    await page.route('http://taxmod.test/**', route => {
      const url = new URL(route.request().url());
      const name = url.pathname.replace(/^\//, '');
      if (name === 'admin-post.php') {
        if (route.request().method() === 'POST') { posted++; }
        return route.fulfill({ contentType: 'text/html', body: '<p class="fragment">settings ' + url.searchParams.get('relation') + '</p>' });
      }
      return route.fulfill({ contentType: name.endsWith('.js') ? 'application/javascript' : 'text/html', body: fs.readFileSync(dir + '/' + name) });
    });
    await page.goto('http://taxmod.test/page.html?page=taxmod');
    const carried = () => page.evaluate(() => ({
      url: new URL(location.href).searchParams.get('taxmod_open_rows'),
      f11: (document.querySelector('#f11 input[name="taxmod_open_rows"]') || {}).value,
      f12: (document.querySelector('#f12 input[name="taxmod_open_rows"]') || {}).value,
      plain: !! document.querySelector('#plain input[name="taxmod_open_rows"]'),
      open: Array.from(document.querySelectorAll('tr.taxmod-field-settings-row')).filter(r => ! r.hidden).length,
    }));
    await page.click('#fold11');
    await page.waitForSelector('tr.taxmod-field-settings-row');
    out.afterOpen = await carried();
    await page.click('#fold12');
    await page.waitForFunction(() => document.querySelectorAll('tr.taxmod-field-settings-row').length === 2);
    out.afterSecond = await carried();
    await page.click('#fold11');
    out.afterClose = await carried();
    out.posted = posted;
  } catch (e) {
    out.error = String(e);
  }
  await browser.close();
  console.log(JSON.stringify(out));
})();
JS);

$raw    = (string) shell_exec('cd ' . escapeshellarg($dir) . ' && node measure.js ' . escapeshellarg($dir) . ' 2>&1');
$answer = json_decode($raw, true);
array_map('unlink', glob($dir . '/*') ?: []);
@rmdir($dir);

claim('the browser measured', is_array($answer) && ! isset($answer['error']), is_array($answer) ? (string) ($answer['error'] ?? '') : 'no answer from node/playwright: ' . substr($raw, 0, 300));

if (is_array($answer) && ! isset($answer['error'])) {
    $open   = $answer['afterOpen'];
    $second = $answer['afterSecond'];
    $close  = $answer['afterClose'];

    claim('the page throws nothing', $answer['errors'] === [], implode(' | ', $answer['errors']));
    claim('opening fetches the area and sends no act', $open['open'] === 1 && $answer['posted'] === 0, json_encode($open) . ' posted ' . $answer['posted']);
    claim('opened: the address carries the row', $open['url'] === '11', (string) $open['url']);
    claim('opened: every form with the circumstances carries it — its own and the others', $open['f11'] === '11' && $open['f12'] === '11', json_encode($open));
    claim('a form without circumstances gets nothing', $open['plain'] === false);
    claim('a second row joins the first', $second['url'] === '11,12' && $second['f11'] === '11,12' && $second['f12'] === '11,12', json_encode($second));
    claim('closing takes the row out again', $close['url'] === '12' && $close['f11'] === '12' && $close['f12'] === '12' && $close['open'] === 1, json_encode($close));
}

echo $failed === 0 ? "\nall green\n" : "\n{$failed} failed\n";
exit($failed === 0 ? 0 : 1);
