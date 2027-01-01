<?php declare(strict_types=1);

/**
 * Earth r103/r104 (Einkauf «Position hinzufügen»): the chooser's row «+ «Wort» anlegen · Gruppe» is a WordPress `.button`. It
 * must wrap and grow with its lines — in a plain dialog and in a dialog inside a Taxmod bar (toolbar, record bar, list bar),
 * whose own button rules set one height (screen.css, admin.css --taxmod-control-height). Measured in the browser: the text fits
 * in the button (scrollHeight ≤ clientHeight) and the line below is not covered.
 *
 *     php scripts/dev/record-create-wrap-check.php
 *
 * Needs no WordPress; WordPress's own button rule is stood in for. Needs node with playwright.
 */

$self   = dirname(__DIR__, 2);
$failed = 0;

function claim(string $what, bool $holds, string $detail = ''): void
{
    global $failed;
    echo ($holds ? 'ok   ' : 'FAIL ') . $what . ($holds || $detail === '' ? '' : ' — ' . $detail) . "\n";
    $failed += $holds ? 0 : 1;
}

$dir = sys_get_temp_dir() . '/taxmod-record-create-wrap-' . getmypid();
@mkdir($dir);
copy($self . '/assets/admin.css', $dir . '/admin.css');
copy($self . '/assets/screen.css', $dir . '/screen.css');

$row = static fn (string $id): string => '<div class="taxmod-browse-list" style="width:240px"><button type="button" id="' . $id . '" class="button taxmod-record-create taxmod-browse-create">'
    . '+ «Spannungsregler 230C -&gt; 5V» anlegen · Spannungsregler</button><span class="taxmod-record-nohit" id="' . $id . '-after">Nichts gefunden.</span></div>';

file_put_contents($dir . '/page.html', '<!doctype html><html><head><meta charset="utf-8"><title>wrap</title>'
    // WordPress 7's own rule for every .button: one line, fixed height.
    . '<style>.wp-core-ui .button{display:inline-block;height:30px;min-height:30px;line-height:2.15384615;padding:0 10px;white-space:nowrap;box-sizing:border-box;font-size:13px}</style>'
    . '<link rel="stylesheet" href="admin.css"><link rel="stylesheet" href="screen.css"></head>'
    . '<body class="wp-core-ui"><div class="wrap taxmod-page">'
    . '<div id="plain">' . $row('p') . '</div>'
    . '<div class="taxmod-toolbar">' . $row('t') . '</div>'
    . '<div class="taxmod-record-bar">' . $row('r') . '</div>'
    . '<div class="taxmod-list-bar">' . $row('l') . '</div>'
    . '</div></body></html>');

file_put_contents($dir . '/measure.js', <<<'JS'
const { chromium } = require('playwright');
const fs = require('fs');
const dir = process.argv[2];
(async () => {
  const out = { errors: [] };
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage({ viewport: { width: 390, height: 800 } });
    page.on('pageerror', e => out.errors.push(String(e)));
    await page.route('http://taxmod.test/**', route => {
      const name = new URL(route.request().url()).pathname.replace(/^\//, '');
      return route.fulfill({ contentType: name.endsWith('.css') ? 'text/css' : 'text/html', body: fs.readFileSync(dir + '/' + name) });
    });
    await page.goto('http://taxmod.test/page.html');
    out.rows = await page.evaluate(() => ['p', 't', 'r', 'l'].map(id => {
      const b = document.getElementById(id), a = document.getElementById(id + '-after');
      const br = b.getBoundingClientRect(), ar = a.getBoundingClientRect();
      return { id, scroll: b.scrollHeight, client: b.clientHeight, height: Math.round(br.height), ws: getComputedStyle(b).whiteSpace, below: ar.top >= br.bottom - 1 };
    }));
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
    $where = ['p' => 'plain dialog', 't' => 'inside a toolbar', 'r' => 'inside a record bar', 'l' => 'inside a list bar'];

    foreach ($answer['rows'] as $row) {
        claim($where[$row['id']] . ': the create row wraps and grows with its lines (text fits, nothing below covered)',
            $row['ws'] === 'normal' && $row['scroll'] <= $row['client'] + 1 && $row['height'] > 32 && $row['below'], (string) json_encode($row));
    }
}

echo $failed === 0 ? "\nall green\n" : "\n{$failed} failed\n";
exit($failed === 0 ? 0 : 1);
