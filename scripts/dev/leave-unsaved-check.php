<?php declare(strict_types=1);

/**
 * F36 (D-1680 L8, Stefan 03.12.): who leaves a page with unsaved changes in the same tab is asked first — «Speichern /
 * Verwerfen / Abbrechen» in the shared page dialog, never `window.confirm`.
 *
 * In a real browser (save-state.js + confirm-dialog.js on a small page):
 * - an untouched form lets a link go at once;
 * - after typing, a link opens the dialog with three buttons and stays on the page;
 * - «Abbrechen» stays, «Verwerfen» goes to the link, «Speichern» posts the form;
 * - a link into a new tab, a search field and a form that saves itself ask nothing;
 * - the browser's own question (`beforeunload`) is asked only while something is unsaved, not after a submit;
 * - F60 (Stefan 22.12. «keine änderung auf seite trotzdem popup»): opening a dialog, ticking a row, choosing a select's option and
 *   back, or typing a value back to the drawn one asks nothing; a record picked (hidden field) asks;
 * - Prüftor 22.12.: a value row removed and a hidden field written by a script ask; a row drawn later (lazy) asks nothing;
 * - F61 (Stefan 22.12. «auch in Wareneingang speichern führt nicht dazu … dass die Seite verlassen werden kann»): a form saved in
 *   place (live.js sends it and morphs the answer in) holds what it saved — leaving asks nothing, «Speichern» is grey again;
 *   Prüftor 22.12.: a word typed while the save is on its way, and an answer with an error message, still ask.
 *
 *     php scripts/dev/leave-unsaved-check.php
 *
 * Needs no WordPress; needs node with playwright.
 */

$self   = dirname(__DIR__, 2);
$failed = 0;

function claim(string $what, bool $holds, string $detail = ''): void
{
    global $failed;
    echo ($holds ? 'ok   ' : 'FAIL ') . $what . ($holds || $detail === '' ? '' : ' — ' . $detail) . "\n";
    $failed += $holds ? 0 : 1;
}

$plugin = (string) file_get_contents($self . '/src/WordPress/Plugin.php');
claim('the words of the question come with the script', str_contains($plugin, "wp_add_inline_script('taxmod-save-state', 'window.taxmodLeaveWords='"));
claim('the script asks no window.confirm', ! str_contains((string) file_get_contents($self . '/assets/save-state.js'), 'window.confirm('));

$page = <<<'HTML'
<!doctype html><html><head><meta charset="utf-8"><title>leave</title></head><body>
<form id="edit" method="post" action="http://taxmod.test/saved"><input id="name" name="name" value="">
<input type="search" id="find" name="s"><button type="submit" class="button taxmod-save" name="save" value="1">Save</button>
<table><tr><th class="check-column"><input type="checkbox" id="tick" name="purchases[]" value="7"></th>
<td><input type="checkbox" class="taxmod-dialog-switch" id="sw"><label for="sw">open</label><input type="number" id="qty" name="quantity[7]" value="1">
<ul><li id="v1"><input name="vals[]" value="a"></li><li><input id="v2" name="vals[]" value="b"></li></ul>
<select id="place" name="location[7]"><option value="3">A</option><option value="4" selected>B</option></select><input type="hidden" id="thing" name="thing[7]" value=""></td></tr></table></form>
<form id="auto" method="post" action="http://taxmod.test/saved" data-taxmod-autosave="on"><input id="count" name="count" value="1">
<button type="submit" class="button taxmod-save">Save</button></form>
<form id="other" method="post" action="http://taxmod.test/saved"><input id="other-name" name="other" value="">
<button type="submit" class="button taxmod-save">Save</button></form><iframe name="sink"></iframe>
<a id="away" href="http://taxmod.test/away">away</a> <a id="tab" href="http://taxmod.test/away" target="_blank">tab</a>
<script>window.taxmodLeaveWords={title:'Unsaved changes',text:'Not saved yet.',save:'Save',discard:'Discard'};</script>
<script src="confirm-dialog.js"></script><script src="save-state.js"></script></body></html>
HTML;

$dir = sys_get_temp_dir() . '/taxmod-leave-unsaved-' . getmypid();
@mkdir($dir);
copy($self . '/assets/save-state.js', $dir . '/save-state.js');
copy($self . '/assets/confirm-dialog.js', $dir . '/confirm-dialog.js');
file_put_contents($dir . '/page.html', $page);

// F61: the goods in's «Speichern» is a live act (assets/live.js): sent in the background, the answer morphed into `.wrap`.
$live = static fn (string $quantity, string $notice = ''): string => '<!doctype html><html><head><meta charset="utf-8"><title>live</title></head><body><div class="wrap">' . $notice
    . '<form id="we" method="post" action="http://taxmod.test/wp-admin/admin-post.php"><input type="hidden" name="action" value="taxmod_stock">'
    . '<input type="number" id="menge" name="quantity[7]" value="' . $quantity . '">'
    . '<button type="submit" class="button taxmod-save" name="booking" value="zuordnen">Save</button></form>'
    . '<a id="away" href="http://taxmod.test/away">away</a></div>'
    . '<script>window.taxmodLeaveWords={title:\'Unsaved changes\',text:\'Not saved yet.\',save:\'Save\',discard:\'Discard\'};</script>'
    . '<script src="/confirm-dialog.js"></script><script src="/save-state.js"></script><script src="/live.js"></script></body></html>';
@mkdir($dir . '/wp-admin');
copy($self . '/assets/live.js', $dir . '/live.js');
file_put_contents($dir . '/wp-admin/live.html', $live('1'));
file_put_contents($dir . '/wp-admin/admin-post.php', $live('2'));
file_put_contents($dir . '/wp-admin/admin-post-slow.php', $live('2'));
file_put_contents($dir . '/wp-admin/admin-post-error.php', $live('1', '<div class="notice notice-error"><p>Not saved.</p></div>'));
file_put_contents($dir . '/away', 'away');
file_put_contents($dir . '/saved', 'saved');

file_put_contents($dir . '/measure.js', <<<'JS'
const { chromium } = require('playwright');
const fs = require('fs');
const dir = process.argv[2];
(async () => {
  const out = { errors: [], confirms: 0, posts: [] };
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage();
    page.on('pageerror', e => out.errors.push(String(e)));
    page.on('dialog', d => { if (d.type() === 'confirm') out.confirms++; return d.type() === 'beforeunload' ? d.accept() : d.dismiss(); });
    await page.route('http://taxmod.test/**', route => {
      const request = route.request();
      const name = new URL(request.url()).pathname.replace(/^\//, '');
      if (request.method() === 'POST') out.posts.push(name + '?' + (request.postData() || ''));
      if (name.endsWith('-slow.php')) return new Promise(r => setTimeout(r, 800)).then(() => route.fulfill({ contentType: 'text/html', body: fs.readFileSync(dir + '/' + name) }));
      return route.fulfill({ contentType: name.endsWith('.js') ? 'application/javascript' : 'text/html', body: fs.readFileSync(dir + '/' + name) });
    });
    const open = async () => { out.step = (out.step || 0) + 1; await page.goto('http://taxmod.test/page.html'); };
    const asked = () => page.$$eval('.taxmod-confirm .taxmod-dialog-foot button', b => b.map(x => x.textContent));
    const unload = () => page.evaluate(() => { const e = new Event('beforeunload', { cancelable: true }); window.dispatchEvent(e); return e.defaultPrevented; });

    await open();
    out.cleanUnload = await unload();
    await page.click('#away'); await page.waitForURL('**/away'); out.cleanGoes = true;

    await open();
    await page.fill('#find', 'abc');
    out.searchUnload = await unload();
    await page.fill('#count', '2');
    out.autoUnload = await unload();
    await page.click('#away'); await page.waitForURL('**/away'); out.autoGoes = true;

    await open();
    await page.click('label[for="sw"]');
    await page.check('#tick');
    await page.fill('#qty', '2'); await page.fill('#qty', '1');
    await page.selectOption('#place', '3'); await page.selectOption('#place', '4');
    out.f60Unload = await unload();
    await page.click('#away'); await page.waitForTimeout(300);
    out.f60Asked = (await asked()).length;
    out.f60Goes = page.url().endsWith('/away');

    await open();
    await page.evaluate(() => { document.getElementById('v1').remove(); document.getElementById('v2').dispatchEvent(new Event('change', { bubbles: true })); });
    out.rowRemoved = await unload();

    await open();
    await page.evaluate(() => { const t = document.getElementById('thing'); t.value = '0'; t.dispatchEvent(new Event('change', { bubbles: true })); });
    out.hiddenWritten = await unload();

    await open();
    await page.evaluate(() => { const li = document.createElement('li'); li.innerHTML = '<input name="lazy[8]" value="3">'; document.querySelector('#edit ul').appendChild(li); li.firstChild.dispatchEvent(new Event('change', { bubbles: true })); });
    out.lazyRow = await unload();

    await open();
    await page.evaluate(() => { const t = document.getElementById('thing'); t.value = '42'; t.dispatchEvent(new CustomEvent('taxmod-record-picked', { bubbles: true })); });
    out.pickUnload = await unload();

    await open();
    await page.fill('#name', 'typed');
    out.dirtyUnload = await unload();
    const popup = page.context().waitForEvent('page', { timeout: 3000 }).catch(() => null);
    await page.click('#tab');
    out.tabOpened = (await popup) !== null;
    out.tabAsked = (await asked()).length;
    await page.click('#away'); await page.waitForTimeout(300);
    out.buttons = await asked();
    out.stayed = page.url().endsWith('/page.html');
    await page.click('.taxmod-confirm .taxmod-dialog-foot .taxmod-dialog-cancel'); await page.waitForTimeout(200);
    out.cancelStays = page.url().endsWith('/page.html') && (await asked()).length === 0;
    await page.click('#away'); await page.waitForTimeout(200);
    await page.click('.taxmod-confirm .taxmod-dialog-foot button:nth-child(2)');
    await page.waitForURL('**/away'); out.discardGoes = true;

    await open();
    await page.fill('#name', 'kept');
    await page.click('#away'); await page.waitForTimeout(200);
    await page.click('.taxmod-confirm .taxmod-dialog-ok');
    await page.waitForURL('**/saved'); out.saveGoes = true;

    await open();
    await page.fill('#name', 'two');
    await page.fill('#other-name', 'forms');
    await page.click('#away'); await page.waitForTimeout(200);
    out.severalButtons = await asked();
    await page.click('.taxmod-confirm .taxmod-dialog-foot button:nth-child(1)');
    await page.waitForURL('**/away');

    await open();
    await page.fill('#name', 'scripted');
    await page.evaluate(() => { const f = document.getElementById('edit'); f.target = 'sink'; f.submit(); });
    await page.waitForTimeout(200);
    out.scriptedUnload = await unload();

    out.step = 'F61';
    await page.goto('http://taxmod.test/wp-admin/live.html');
    await page.fill('#menge', '2');
    out.liveBefore = await unload();
    const placed = page.evaluate(() => new Promise(done => document.addEventListener('taxmod:replaced', () => done(true), { once: true })));
    await page.click('#we .taxmod-save');
    out.livePlaced = await Promise.race([placed, page.waitForTimeout(3000).then(() => false)]);
    await page.waitForTimeout(100);
    out.liveUrl = page.url();
    out.liveIdle = await page.$eval('#we .taxmod-save', b => b.classList.contains('taxmod-save-idle'));
    out.liveUnload = await unload();
    await page.fill('#menge', '5');
    out.liveAgain = await unload();
    await page.fill('#menge', '2');
    await page.click('#away'); await page.waitForTimeout(300);
    out.liveAsked = (await asked()).length;
    out.liveGoes = page.url().endsWith('/away');

    out.step = 'F61 typed while saving';
    await page.goto('http://taxmod.test/wp-admin/live.html');
    await page.evaluate(() => { document.getElementById('we').action = 'http://taxmod.test/wp-admin/admin-post-slow.php'; });
    await page.fill('#menge', '2');
    const slow = page.evaluate(() => new Promise(done => document.addEventListener('taxmod:replaced', () => done(true), { once: true })));
    await page.click('#we .taxmod-save');
    await page.waitForTimeout(100);
    await page.focus('#menge'); await page.keyboard.type('7');
    out.slowPlaced = await Promise.race([slow, page.waitForTimeout(3000).then(() => false)]);
    await page.waitForTimeout(100);
    out.slowUnload = await unload();
    await page.click('#away'); await page.waitForTimeout(300);
    out.slowAsked = (await asked()).length;

    out.step = 'F61 error answer';
    await page.goto('http://taxmod.test/wp-admin/live.html');
    await page.evaluate(() => { document.getElementById('we').action = 'http://taxmod.test/wp-admin/admin-post-error.php'; });
    await page.fill('#menge', '3');
    const failed = page.evaluate(() => new Promise(done => document.addEventListener('taxmod:replaced', () => done(true), { once: true })));
    await page.click('#we .taxmod-save');
    out.errorPlaced = await Promise.race([failed, page.waitForTimeout(3000).then(() => false)]);
    await page.waitForTimeout(100);
    out.errorUnload = await unload();
    await page.click('#away'); await page.waitForTimeout(300);
    out.errorAsked = (await asked()).length;
  } catch (e) {
    out.error = "step " + out.step + ": " + String(e);
  }
  await browser.close();
  console.log(JSON.stringify(out));
})();
JS);

$raw    = (string) shell_exec('cd ' . escapeshellarg($dir) . ' && node measure.js ' . escapeshellarg($dir) . ' 2>&1');
$answer = json_decode($raw, true);
array_map('unlink', array_filter(array_merge(glob($dir . '/*') ?: [], glob($dir . '/wp-admin/*') ?: []), 'is_file'));
@rmdir($dir . '/wp-admin');
@rmdir($dir);

claim('the browser measured', is_array($answer) && ! isset($answer['error']), is_array($answer) ? (string) ($answer['error'] ?? '') : 'no answer from node/playwright: ' . substr($raw, 0, 300));

if (is_array($answer) && ! isset($answer['error'])) {
    claim('the page throws nothing', $answer['errors'] === [], implode(' | ', $answer['errors']));
    claim('no window.confirm is asked', $answer['confirms'] === 0, 'confirms: ' . $answer['confirms']);
    claim('an untouched page neither asks nor holds the link', $answer['cleanUnload'] === false && ($answer['cleanGoes'] ?? false));
    claim('a search field asks nothing', $answer['searchUnload'] === false);
    claim('F60: a dialog opened, a row ticked, a value typed back and a select chosen back ask nothing', $answer['f60Unload'] === false && $answer['f60Asked'] === 0 && ($answer['f60Goes'] ?? false),
        'unload ' . var_export($answer['f60Unload'], true) . ', dialog buttons ' . $answer['f60Asked']);
    claim('F60: a record picked into a hidden field asks', $answer['pickUnload'] === true);
    claim('Prüftor 22.12.: a value row removed asks', $answer['rowRemoved'] === true);
    claim('Prüftor 22.12.: a hidden field written by a script asks', $answer['hiddenWritten'] === true);
    claim('Prüftor 22.12.: a row drawn later, untouched, asks nothing', $answer['lazyRow'] === false);
    claim('a form that saves itself asks nothing', $answer['autoUnload'] === false && ($answer['autoGoes'] ?? false));
    claim('unsaved words make the browser ask on its own arrows', $answer['dirtyUnload'] === true);
    claim('a link into a new tab asks nothing', ($answer['tabOpened'] ?? false) && $answer['tabAsked'] === 0);
    claim('a link opens «Speichern / Verwerfen / Abbrechen» and stays', $answer['buttons'] === ['Save', 'Discard', 'Cancel'] && $answer['stayed'], json_encode($answer['buttons']));
    claim('«Abbrechen» stays on the page', $answer['cancelStays'] ?? false);
    claim('«Verwerfen» goes to the link', $answer['discardGoes'] ?? false);
    claim('several unsaved forms: only «Verwerfen / Abbrechen», no «Speichern» that saves one of them', ($answer['severalButtons'] ?? null) === ['Discard', 'Cancel'], json_encode($answer['severalButtons'] ?? null));
    claim('a script\'s form.submit() leaves on purpose: the browser does not ask', ($answer['scriptedUnload'] ?? true) === false);
    claim('F61: before saving in place, unsaved words make the browser ask', ($answer['liveBefore'] ?? null) === true);
    claim('F61: «Speichern» saved in place (live act, the answer morphed in)', ($answer['livePlaced'] ?? false) === true && str_ends_with((string) ($answer['liveUrl'] ?? ''), '/admin-post.php'), (string) ($answer['liveUrl'] ?? ''));
    claim('F61: after saving in place leaving asks nothing — no browser question, no dialog, the link goes', ($answer['liveUnload'] ?? null) === false && ($answer['liveAsked'] ?? 1) === 0 && ($answer['liveGoes'] ?? false),
        'unload ' . var_export($answer['liveUnload'] ?? null, true) . ', dialog buttons ' . var_export($answer['liveAsked'] ?? null, true));
    claim('F61: after saving in place, words typed again make the browser ask again', ($answer['liveAgain'] ?? null) === true);
    claim('F61 Prüftor: a word typed while the save was on its way still asks when leaving', ($answer['slowPlaced'] ?? false) === true && ($answer['slowUnload'] ?? null) === true && ($answer['slowAsked'] ?? 0) === 3,
        'unload ' . var_export($answer['slowUnload'] ?? null, true) . ', dialog buttons ' . var_export($answer['slowAsked'] ?? null, true));
    claim('F61 Prüftor: an answer with an error message keeps the form unsaved — leaving asks', ($answer['errorPlaced'] ?? false) === true && ($answer['errorUnload'] ?? null) === true && ($answer['errorAsked'] ?? 0) === 3,
        'unload ' . var_export($answer['errorUnload'] ?? null, true) . ', dialog buttons ' . var_export($answer['errorAsked'] ?? null, true));
    claim('F61: after saving in place «Speichern» is grey again', ($answer['liveIdle'] ?? false) === true);
    claim('«Speichern» posts the form with its save button', ($answer['saveGoes'] ?? false) && array_filter($answer['posts'], static fn (string $post): bool => str_contains($post, 'name=kept') && str_contains($post, 'save=1')) !== [], implode(' | ', $answer['posts']));
}

echo $failed === 0 ? "\nall green\n" : "\n{$failed} failed\n";
exit($failed === 0 ? 0 : 1);
