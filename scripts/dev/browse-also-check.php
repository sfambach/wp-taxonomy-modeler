<?php declare(strict_types=1);

/**
 * Stefan 30.12.2026, goods-in («hier wäre es jetzt schön, wenn man sagen könnte, duplizieren und anpassen»; «Das Auge muss man da
 * machen? … dann hinterlegt einfach hinter dem Text»; «wenn ich hier abspringe … macht er eine neue Tab auf»). Two promises of
 * the reference field, measured in a browser on the real drawer and assets/admin.js:
 *
 * 1. A chooser naming `also` shows a second button beside «Apply» in the one tree dialog — grey until a record is marked, then
 *    it closes the dialog and reports the marked record as `taxmod-browse-also` (id, word) on the chooser. Without `also` no button.
 * 2. In a reference field with «view» (D-1684) the chosen word is the link itself: role link, opened in a new tab, the page stays;
 *    the eye beside it is not shown.
 *
 *     php scripts/dev/browse-also-check.php
 *
 * Needs no WordPress; needs node with playwright and `composer install`.
 */

$self   = dirname(__DIR__, 2);
$failed = 0;

require $self . '/vendor/autoload.php';

function claim(string $what, bool $holds, string $detail = ''): void
{
    global $failed;
    echo ($holds ? 'ok   ' : 'FAIL ') . $what . ($holds || $detail === '' ? '' : ' — ' . $detail) . "\n";
    $failed += $holds ? 0 : 1;
}

$picker = static fn (string $name, ?int $chosen, string $word, array $browse): string => \Taxmod\WordPress\Draw\Markup::of(\Taxmod\Core\Description\RecordPicker::bySearch(
    $name, 'f', $chosen, $word, null, ['search' => 'Search', 'tree' => 'Show the tree', 'clear' => 'Remove this choice'], browse: $browse
));
$view = static fn (string $input): string => '<a class="taxmod-reference-view" hidden href="#" title="View material" data-taxmod-ref-view="http://taxmod.test/material.html?thing=%d" data-taxmod-ref-input="' . $input . '">👁</a>';

$dir = sys_get_temp_dir() . '/taxmod-browse-also-' . getmypid();
@mkdir($dir);
copy($self . '/assets/admin.js', $dir . '/admin.js');
copy($self . '/assets/admin.css', $dir . '/admin.css');
file_put_contents($dir . '/material.html', '<!doctype html><title>material</title>');
file_put_contents($dir . '/page.html', '<!doctype html><html><head><meta charset="utf-8"><title>also</title><link rel="stylesheet" href="admin.css"></head><body><div class="wrap">'
    . '<span id="taxmod-words" hidden data-record-search="http://taxmod.test/admin-post.php?action=search" data-record-nodes="http://taxmod.test/admin-post.php?action=nodes&under="'
    . ' data-record-branch="http://taxmod.test/admin-post.php?action=branch" data-take="Übernehmen" data-cancel="Abbrechen"></span>'
    . '<form method="post" id="f" action="http://taxmod.test/admin-post.php"></form>'
    . '<div id="a"><span class="taxmod-ref">' . $picker('thing[1]', null, '', ['also' => 'Duplizieren und anpassen']) . $view('thing[1]') . '</span></div>'
    . '<div id="b"><span class="taxmod-ref">' . $picker('thing[2]', 139729, 'IC-Sockel · DIP-16', []) . $view('thing[2]') . '</span></div>'
    . '</div><script src="admin.js"></script></body></html>');

file_put_contents($dir . '/measure.js', <<<'JS'
const { chromium } = require('playwright');
const fs = require('fs');
const dir = process.argv[2];
(async () => {
  const out = { errors: [] };
  const browser = await chromium.launch();
  try {
    const context = await browser.newContext();
    const page = await context.newPage();
    page.on('pageerror', e => out.errors.push(String(e)));
    await context.route('http://taxmod.test/**', route => {
      const url = new URL(route.request().url());
      const name = url.pathname.replace(/^\//, '');
      const json = data => route.fulfill({ contentType: 'application/json', body: JSON.stringify({ success: true, data }) });
      if (name === 'admin-post.php') {
        const action = url.searchParams.get('action');
        if (action === 'search') { return json([{ id: 139729, word: 'IC-Sockel · DIP-16', node: 'ZIF-Sockel', match: true }]); }
        if (action === 'nodes') { return json([{ id: 3634, name: 'Bauteile', depth: 0 }]); }
        return json([]);
      }
      const type = name.endsWith('.js') ? 'application/javascript' : (name.endsWith('.css') ? 'text/css' : 'text/html');
      return route.fulfill({ contentType: type, body: fs.readFileSync(dir + '/' + name) });
    });
    await page.goto('http://taxmod.test/page.html');
    await page.evaluate(() => document.addEventListener('taxmod-browse-also', e => { window.also = { id: e.detail.id, word: e.detail.word, from: e.target.closest('#a') ? 'a' : 'other' }; }));

    // 1. the second button
    await page.click('#a .taxmod-record-browse:not(.taxmod-record-browse-create)');
    await page.waitForSelector('.taxmod-browse:not([hidden]) .taxmod-browse-filter');
    const also = page.locator('.taxmod-browse-also');
    out.shown = await also.isVisible();
    out.word = (await also.textContent()).trim();
    out.greyFirst = await also.isDisabled();
    await page.fill('.taxmod-browse-filter', 'DIP');
    await page.waitForSelector('.taxmod-browse-record');
    await page.click('.taxmod-browse-record');
    out.freeMarked = ! (await also.isDisabled());
    await also.click();
    out.event = await page.evaluate(() => window.also || null);
    out.closed = await page.locator('.taxmod-browse').first().isHidden();
    out.notChosen = await page.evaluate(() => !document.querySelector('#a input[name="thing[1]"]:checked') || document.querySelector('#a input[name="thing[1]"]:checked').value === '');

    // without `also` no second button
    await page.click('#b .taxmod-record-clear');
    await page.click('#b .taxmod-record-browse:not(.taxmod-record-browse-create)');
    await page.waitForSelector('.taxmod-browse:not([hidden]) .taxmod-browse-filter');
    out.hiddenWithout = await also.isHidden();
    await page.fill('.taxmod-browse-filter', 'DIP');
    await page.waitForSelector('.taxmod-browse-record');
    await page.click('.taxmod-browse-record');
    await page.click('.taxmod-browse-ok');
    await page.waitForTimeout(100);

    // 2. the word is the link
    out.ref = await page.evaluate(() => {
      const box = document.querySelector('#b .taxmod-ref');
      const word = box.querySelector('.taxmod-record-word');
      const eye = box.querySelector('.taxmod-reference-view');
      return { linked: box.classList.contains('taxmod-ref-linked'), role: word.getAttribute('role'), eye: getComputedStyle(eye).display, title: word.title };
    });
    const [tab] = await Promise.all([context.waitForEvent('page', { timeout: 3000 }).catch(() => null), page.click('#b .taxmod-record-word')]);
    out.tab = tab ? tab.url() : '';
    out.stays = page.url();
  } finally {
    await browser.close();
  }
  fs.writeFileSync(dir + '/out.json', JSON.stringify(out));
})().catch(e => { fs.writeFileSync(dir + '/out.json', JSON.stringify({ fatal: String(e) })); });
JS);

exec('cd ' . escapeshellarg($dir) . ' && NODE_PATH=' . escapeshellarg(trim((string) shell_exec('npm root -g'))) . ' node measure.js ' . escapeshellarg($dir) . ' 2>&1', $lines, $rc);
$out = json_decode((string) @file_get_contents($dir . '/out.json'), true);
array_map('unlink', glob($dir . '/*') ?: []);
@rmdir($dir);

if (! is_array($out) || isset($out['fatal'])) {
    claim('the page ran in a browser', false, is_array($out) ? (string) $out['fatal'] : implode("\n", $lines));
    exit(1);
}

claim('no script error', $out['errors'] === [], implode('; ', $out['errors']));
claim('a chooser with `also` shows the second button with its word', $out['shown'] === true && $out['word'] === 'Duplizieren und anpassen', (string) $out['word']);
claim('… grey until a record is marked, then free', $out['greyFirst'] === true && $out['freeMarked'] === true);
claim('… it reports the marked record on its chooser and closes the dialog', ($out['event']['id'] ?? 0) === 139729 && ($out['event']['from'] ?? '') === 'a' && $out['closed'] === true, json_encode($out['event']));
claim('… and chooses nothing itself', $out['notChosen'] === true);
claim('a chooser without `also` shows no second button', $out['hiddenWithout'] === true);
claim('the chosen word is the link, the eye is not shown', ($out['ref']['linked'] ?? false) && ($out['ref']['role'] ?? '') === 'link' && ($out['ref']['eye'] ?? '') === 'none', json_encode($out['ref']));
claim('a click on the word opens the record in a new tab, the page stays', str_contains((string) $out['tab'], 'material.html?thing=139729') && str_contains((string) $out['stays'], 'page.html'), $out['tab'] . ' / ' . $out['stays']);

echo $failed === 0 ? "browse-also-check: all green\n" : "browse-also-check: {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
