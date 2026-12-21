<?php declare(strict_types=1);

/**
 * Design-Nachtcheck 21.12.: two building blocks the modules drew by hand.
 *
 * - ListPage::dialogAction with `needs`: the confirm button starts off, carries data-taxmod-needs and its reason as title;
 *   admin.js turns it on once a field of that name holds a value and off again when it is emptied.
 * - ListPage::dialogOpener: a second opener of a dialog — the icon square with its word as tooltip, for the dialog's id.
 *
 *     php scripts/dev/dialog-needs-check.php
 *
 * Needs no WordPress (the few escaping functions are stood in for); needs node with playwright.
 */

foreach (['esc_attr', 'esc_html', 'esc_url', 'esc_html__', 'esc_attr__'] as $stub) {
    if (! function_exists($stub)) {
        eval('function ' . $stub . '($text, $domain = "") { return htmlspecialchars((string) $text, ENT_QUOTES); }');
    }
}

if (! function_exists('__')) {
    function __(string $text, string $domain = ''): string
    {
        return $text;
    }
}

$self = dirname(__DIR__, 2);
require $self . '/vendor/autoload.php';

use Taxmod\WordPress\Admin\ListPage;

$failed = 0;

function claim(string $what, bool $holds, string $detail = ''): void
{
    global $failed;
    echo ($holds ? 'ok   ' : 'FAIL ') . $what . ($holds || $detail === '' ? '' : ' — ' . $detail) . "\n";
    $failed += $holds ? 0 : 1;
}

$body   = '<input type="text" name="group[1]" value="">';
$needs  = ListPage::dialogAction('needs', 'New', 'Create new', $body, 'do', 'make', 'Create', needs: 'group[1]', needsTitle: 'Choose a group first.');
$plain  = ListPage::dialogAction('plain', 'Move', 'Move', '<p>Where?</p>', 'do', 'move', 'Move');
$opener = ListPage::dialogOpener('needs', 'New project box', 'plus');

claim('needs: the button starts off with its field and reason', str_contains($needs, 'value="make" disabled data-taxmod-needs="group[1]" title="Choose a group first."'), $needs);
claim('plain: unchanged, no needs', ! str_contains($plain, 'data-taxmod-needs') && str_contains($plain, 'value="move">Move</button>'));
claim('opener: label for the dialog with its word as tooltip', str_starts_with($opener, '<label class="button taxmod-square" for="needs" title="New project box">'), $opener);

try {
    ListPage::dialogOpener('x', ' ', 'plus');
    claim('opener: refuses an empty word', false);
} catch (\InvalidArgumentException) {
    claim('opener: refuses an empty word', true);
}

$dir = sys_get_temp_dir() . '/taxmod-dialog-needs-' . getmypid();
@mkdir($dir);
copy($self . '/assets/admin.js', $dir . '/admin.js');
file_put_contents($dir . '/page.html', '<!doctype html><html><head><meta charset="utf-8"><title>needs</title></head><body><div class="wrap">'
    . '<form id="f" method="post" action="http://taxmod.test/sent">' . $needs . '</form></div>'
    . '<script src="admin.js"></script></body></html>');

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
    await page.route('http://taxmod.test/**', route => {
      const name = new URL(route.request().url()).pathname.replace(/^\//, '');
      return route.fulfill({ contentType: name.endsWith('.js') ? 'application/javascript' : 'text/html', body: fs.readFileSync(dir + '/' + name) });
    });
    await page.goto('http://taxmod.test/page.html');
    const off = () => page.evaluate(() => document.querySelector('button[data-taxmod-needs]').disabled);
    out.start = await off();
    await page.evaluate(() => { const i = document.querySelector('[name="group[1]"]'); i.value = '42'; i.dispatchEvent(new Event('change', { bubbles: true })); });
    out.filled = await off();
    await page.evaluate(() => { const i = document.querySelector('[name="group[1]"]'); i.value = ''; i.dispatchEvent(new Event('input', { bubbles: true })); });
    out.emptied = await off();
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
    claim('the page throws nothing', $answer['errors'] === [], implode(' | ', $answer['errors']));
    claim('off while the field is empty', $answer['start'] === true);
    claim('on once the field holds a value', $answer['filled'] === false);
    claim('off again when emptied', $answer['emptied'] === true);
}

echo $failed === 0 ? "\nall green\n" : "\n{$failed} failed\n";
exit($failed === 0 ? 0 : 1);
