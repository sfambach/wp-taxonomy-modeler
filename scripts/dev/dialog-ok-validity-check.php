<?php declare(strict_types=1);

/**
 * Earth r113 (Stefan 01.01.2027 «47 nF … nicht in den Positionsdialog übernommen»): a dialog's «OK» does not close over a field
 * the browser finds invalid (a number field with «47n») — the dialog stays open and the field says why; a valid one closes.
 * A form sent with an invalid field in a closed dialog opens that dialog, so the browser can show the field.
 *
 *     php scripts/dev/dialog-ok-validity-check.php
 *
 * Needs no WordPress; the repository's admin.js and admin.css in a real browser (node with playwright).
 */

$self   = dirname(__DIR__, 2);
$failed = 0;

function claim(string $what, bool $holds, string $detail = ''): void
{
    global $failed;
    echo ($holds ? 'ok   ' : 'FAIL ') . $what . ($holds || $detail === '' ? '' : ' — ' . $detail) . "\n";
    $failed += $holds ? 0 : 1;
}

$dir = sys_get_temp_dir() . '/taxmod-dialog-ok-validity-' . getmypid();
@mkdir($dir);
copy($self . '/assets/admin.js', $dir . '/admin.js');
copy($self . '/assets/admin.css', $dir . '/admin.css');

// As DialogMarkup::of draws a mask: switch, opener, panel with a number field of the decimal pattern, «OK» as the switch's label.
$dialog = '<span class="taxmod-chooser"><input type="checkbox" class="taxmod-dialog-switch" id="mask">'
    . '<label class="button taxmod-dialog-open" for="mask">Neues Material</label>'
    . '<span class="taxmod-dialog"><span class="taxmod-dialog-shade"></span><span class="taxmod-dialog-panel">'
    . '<span class="taxmod-dialog-head"><span class="taxmod-dialog-title">Neues Material</span></span>'
    . '<label>Kapazität <input type="text" id="amount" name="f[1][4234]" pattern="-?[0-9]+([.,][0-9]+)?"></label>'
    . '<input type="hidden" name="newname" id="name" value="">'
    . '<span class="taxmod-dialog-foot"><label class="button button-primary taxmod-dialog-ok" for="mask">Übernehmen</label></span>'
    . '</span></span></span>'
    // The chooser the mask belongs to: a search typed before, its hits still shown.
    . '<span class="taxmod-record-pick" data-browse-mask="mask" data-browse-mask-name="newname"><input type="text" class="taxmod-record-quick" id="quick" value="47n" placeholder="Suchen">'
    . '<span class="taxmod-record-hits" id="hits">alt</span></span>';

file_put_contents($dir . '/page.html', '<!doctype html><html><head><meta charset="utf-8"><title>ok</title><link rel="stylesheet" href="admin.css"></head>'
    . '<body class="wp-core-ui"><form id="f" action="javascript:void(0)">' . $dialog . '<button type="submit" id="send">Hinzufügen</button></form>'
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
      const type = name.endsWith('.css') ? 'text/css' : (name.endsWith('.js') ? 'text/javascript' : 'text/html');
      return route.fulfill({ contentType: type, body: fs.readFileSync(dir + '/' + name) });
    });
    await page.goto('http://taxmod.test/page.html');
    const open = () => page.evaluate(() => document.getElementById('mask').checked);
    await page.click('.taxmod-dialog-open');
    out.opened = await open();
    await page.fill('#amount', '47n');
    await page.click('.taxmod-dialog-ok');
    out.afterInvalid = await open();
    out.message = await page.evaluate(() => document.getElementById('amount').validationMessage);
    out.shown = await page.evaluate(() => { const e = document.querySelector('.taxmod-dialog-panel .taxmod-error[role=alert]'); return e && e.offsetParent !== null ? e.textContent : ''; });
    await page.fill('#amount', '47');
    out.shownAfterFix = await page.evaluate(() => !!document.querySelector('.taxmod-dialog-panel .taxmod-error[role=alert]'));
    await page.evaluate(() => { document.getElementById('name').value = '47 nF · 1206'; });
    await page.click('.taxmod-dialog-ok');
    out.afterValid = await open();
    out.quick = await page.evaluate(() => { const q = document.getElementById('quick'); return { value: q.value, placeholder: q.placeholder, hits: document.getElementById('hits').hidden }; });
    await page.evaluate(() => { document.getElementById('amount').value = '47n'; });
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
    claim('the opener opens the mask', $answer['opened'] === true);
    claim('«OK» over «47n» in a number field keeps the mask open', $answer['afterInvalid'] === true, (string) json_encode($answer));
    claim('the field says why (validation message)', trim((string) $answer['message']) !== '', (string) json_encode($answer));
    claim('the mask shows the message visibly in the dialog (role=alert)', str_contains((string) $answer['shown'], '47n'), (string) json_encode($answer));
    claim('a corrected value takes the message away', $answer['shownAfterFix'] === false, (string) json_encode($answer));
    claim('«OK» over a valid number closes the mask', $answer['afterValid'] === false, (string) json_encode($answer));
    claim('after «OK» the search typed before and its hits give way to «+ name»', $answer['quick']['value'] === '' && $answer['quick']['placeholder'] === '+ 47 nF · 1206' && $answer['quick']['hits'] === true, (string) json_encode($answer['quick']));
    claim('sending the form with an invalid field in the closed mask opens it', $answer['afterSend'] === true, (string) json_encode($answer));
}

echo $failed === 0 ? "\nall green\n" : "\n{$failed} failed\n";
exit($failed === 0 ? 0 : 1);
