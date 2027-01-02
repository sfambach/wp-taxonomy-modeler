<?php declare(strict_types=1);

/**
 * Stefan 02.01.2027 («Mehrfachaktion umbuchen nach funktioniert nicht. Dialog öffnet sich nicht»): a bar's «Anwenden» opens its
 * dialog inside its own submit and stops that submit (`return false`). A dialog with one chooser is the one tree dialog; the
 * listener that closes the tree when another form is sent (Earth #835) closed it again at once. A stopped submit leaves the tree
 * open; a submit that goes still closes it.
 *
 *     php scripts/dev/tree-dialog-stopped-submit-check.php
 *
 * Needs no WordPress; the repository's admin.js in a real browser (node with playwright).
 */

$self   = dirname(__DIR__, 2);
$failed = 0;

function claim(string $what, bool $holds, string $detail = ''): void
{
    global $failed;
    echo ($holds ? 'ok   ' : 'FAIL ') . $what . ($holds || $detail === '' ? '' : ' — ' . $detail) . "\n";
    $failed += $holds ? 0 : 1;
}

$dir = sys_get_temp_dir() . '/taxmod-tree-stopped-submit-' . getmypid();
@mkdir($dir);
copy($self . '/assets/admin.js', $dir . '/admin.js');

// The bar as Bar::bulk draws it: its submit opens the tree and stops (as the bar's confirm does), a second form that is really sent.
file_put_contents($dir . '/page.html', '<!doctype html><html><head><meta charset="utf-8"><title>tree</title></head><body class="wp-core-ui">'
    . '<form id="bar" action="javascript:void(0)" onsubmit="document.querySelector(\'.taxmod-browse\').hidden=false;return false"><button type="submit" id="apply">Anwenden</button></form>'
    . '<form id="other" action="javascript:void(0)"><button type="submit" id="send">Senden</button></form>'
    . '<div class="taxmod-browse" hidden><div class="taxmod-browse-panel">Baum</div></div>'
    . '<script src="admin.js"></script></body></html>');

file_put_contents($dir . '/run.js', <<<'JS'
const { chromium } = require('playwright');
const fs = require('fs');
const dir = process.argv[2];
(async () => {
  const out = { errors: [] };
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage({ viewport: { width: 1200, height: 800 } });
    page.on('pageerror', e => out.errors.push(String(e)));
    await page.route('http://taxmod.test/**', route => {
      const name = new URL(route.request().url()).pathname.replace(/^\//, '');
      return route.fulfill({ contentType: name.endsWith('.js') ? 'text/javascript' : 'text/html', body: fs.readFileSync(dir + '/' + name) });
    });
    await page.goto('http://taxmod.test/page.html');
    const open = () => page.evaluate(() => ! document.querySelector('.taxmod-browse').hidden);
    await page.click('#apply');
    await page.waitForTimeout(100);
    out.afterApply = await open();
    await page.click('#send');
    await page.waitForTimeout(100);
    out.afterSend = await open();
  } catch (e) {
    out.error = String(e);
  }
  await browser.close();
  console.log(JSON.stringify(out));
})();
JS);

$raw    = (string) shell_exec('cd ' . escapeshellarg($dir) . ' && node run.js ' . escapeshellarg($dir) . ' 2>&1');
$answer = json_decode($raw, true);
array_map('unlink', glob($dir . '/*') ?: []);
@rmdir($dir);

claim('the browser ran the page', is_array($answer) && ! isset($answer['error']), is_array($answer) ? (string) ($answer['error'] ?? '') : 'no answer from node/playwright: ' . substr($raw, 0, 300));

if (is_array($answer) && ! isset($answer['error'])) {
    claim('no script error', $answer['errors'] === [], (string) json_encode($answer['errors']));
    claim('Stefan 02.01.2027: the tree a bar\'s «Anwenden» opens in its stopped submit stays open', $answer['afterApply'] === true, (string) json_encode($answer));
    claim('Earth #835: another form really sent closes the tree over the page', $answer['afterSend'] === false, (string) json_encode($answer));
}

echo $failed === 0 ? "\nall green\n" : "\n{$failed} failed\n";
exit($failed === 0 ? 0 : 1);
