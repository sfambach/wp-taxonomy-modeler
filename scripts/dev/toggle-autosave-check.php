<?php declare(strict_types=1);

/**
 * Stefan 21.12.: «saving at once is a property of the form; the switch only sends its event».
 *
 * - A ToggleMarkup switch inside a form with data-taxmod-autosave="act" posts the form as soon as it is flipped,
 *   as an ordinary act of the page (no save button, no hand-made button around the track).
 * - A plain checkbox in an autosave form still waits until its group is left.
 *
 *     php scripts/dev/toggle-autosave-check.php
 *
 * Needs no WordPress (the few escaping functions are stood in for); needs node with playwright.
 */

foreach (['esc_attr', 'esc_html', 'esc_url'] as $stub) {
    if (! function_exists($stub)) {
        eval('function ' . $stub . '($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }');
    }
}

$self = dirname(__DIR__, 2);
require $self . '/vendor/autoload.php';

use Taxmod\WordPress\Draw\ToggleMarkup;

$failed = 0;

function claim(string $what, bool $holds, string $detail = ''): void
{
    global $failed;
    echo ($holds ? 'ok   ' : 'FAIL ') . $what . ($holds || $detail === '' ? '' : ' — ' . $detail) . "\n";
    $failed += $holds ? 0 : 1;
}

$switch = '<form id="act" method="post" action="http://taxmod.test/sent" data-taxmod-autosave="act">'
    . '<input type="hidden" name="do" value="active"><input type="hidden" name="printer" value="7">'
    . ToggleMarkup::input('on', false) . '</form>';
$plain  = '<form id="plain" method="post" action="http://taxmod.test/sent" data-taxmod-autosave="on">'
    . '<input type="checkbox" id="box" name="box" value="1"></form>';

$dir = sys_get_temp_dir() . '/taxmod-toggle-autosave-' . getmypid();
@mkdir($dir);
copy($self . '/assets/admin.js', $dir . '/admin.js');
file_put_contents($dir . '/page.html', '<!doctype html><html><head><meta charset="utf-8"><title>toggle</title></head><body><div class="wrap">'
    . $switch . $plain . '</div><script src="admin.js"></script></body></html>');
file_put_contents($dir . '/sent', 'sent');

file_put_contents($dir . '/measure.js', <<<'JS'
const { chromium } = require('playwright');
const fs = require('fs');
const dir = process.argv[2];
(async () => {
  const out = { errors: [], posts: [] };
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage();
    page.on('pageerror', e => out.errors.push(String(e)));
    await page.route('http://taxmod.test/**', route => {
      const request = route.request();
      const name = new URL(request.url()).pathname.replace(/^\//, '');
      if (request.method() === 'POST') {
        out.posts.push(request.postData() || '');
      }
      return route.fulfill({ contentType: name.endsWith('.js') ? 'application/javascript' : 'text/html', body: fs.readFileSync(dir + '/' + name) });
    });
    await page.goto('http://taxmod.test/page.html');
    await page.check('#box');
    await page.waitForTimeout(600);
    out.plainPosts = out.posts.length;
    await page.goto('http://taxmod.test/page.html');
    out.posts = [];
    await page.click('#act label.taxmod-toggle');
    await page.waitForTimeout(800);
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
    $post = (string) ($answer['posts'][0] ?? '');
    parse_str($post, $sent);
    claim('the page throws nothing', $answer['errors'] === [], implode(' | ', $answer['errors']));
    claim('a plain checkbox still waits for its group to be left', $answer['plainPosts'] === 0, 'posts: ' . $answer['plainPosts']);
    claim('flipping the switch posts its form once', count($answer['posts']) === 1, 'posts: ' . count($answer['posts']));
    claim('the post carries the form and the new state', ($sent['do'] ?? '') === 'active' && ($sent['printer'] ?? '') === '7' && ($sent['on'] ?? '') === '1', $post);
}

echo $failed === 0 ? "\nall green\n" : "\n{$failed} failed\n";
exit($failed === 0 ? 0 : 1);
