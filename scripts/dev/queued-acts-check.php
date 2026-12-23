<?php declare(strict_types=1);

/**
 * Stefan 23.12.: «mehrfach hintereinander reservieren während gespeichert wird scheint nicht zu funktionieren».
 *
 * A live form (D-1408) with one button per row: while the act of one row is on its way, a click on another row's button
 * was dropped without a word (D-1434 lock). Now it waits and is sent once the act before it is answered:
 *
 * - two different row buttons clicked one after the other give two posts, in click order, the second after the first answer;
 * - each carries its own row, its own one-time mark, and the quantity typed before the first answer redrew the row;
 * - fields the person did not change are read again when the waiting act goes, so it does not send back what the act
 *   before it changed (Prüftor review of #971);
 * - the same button twice is still one act (D-1434);
 * - the waiting button is marked as waiting until it is sent.
 *
 *     php scripts/dev/queued-acts-check.php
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

$row  = static fn (string $key): string => '<tr id="r-' . $key . '"><td><input name="quantity[' . $key . ']" form="pick" value="1" id="q-' . $key . '"></td>'
    . '<td><button type="submit" id="b-' . $key . '" form="pick" name="action" value="reserve" formaction="http://taxmod.test/wp-admin/admin-post.php?row=' . $key . '">Reserve</button></td></tr>';
$page = static fn (string $note): string => '<!doctype html><html><head><meta charset="utf-8"><title>queue</title></head><body><div id="wpbody-content"><div class="wrap">'
    . '<form id="pick" method="post" action="http://taxmod.test/wp-admin/admin-post.php"><input type="hidden" name="_wp_http_referer" value="/x"></form>'
    . '<input name="note" form="pick" value="' . $note . '">'
    . '<table>' . $row('a') . $row('b') . $row('c') . '</table></div></div><script src="live.js"></script></body></html>';

$dir = sys_get_temp_dir() . '/taxmod-queued-acts-' . getmypid();
@mkdir($dir);
copy($self . '/assets/live.js', $dir . '/live.js');
file_put_contents($dir . '/page.html', $page('first'));
file_put_contents($dir . '/answer.html', $page('changed by the first act'));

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
    let open = 0;
    await page.route('http://taxmod.test/**', async route => {
      const request = route.request();
      const url = new URL(request.url());
      if (request.method() === 'POST') {
        const body = request.postData() || '';
        const field = name => { const m = body.match(new RegExp('name="' + name.replace(/[\[\]]/g, '\\$&') + '"\\r\\n\\r\\n([^\\r]*)')); return m ? m[1] : ''; };
        out.posts.push({ row: url.searchParams.get('row'), once: field('_taxmod_once'), qb: field('quantity[b]'), note: field('note'), action: field('action'), overlap: open > 0 });
        open++;
        await new Promise(r => setTimeout(r, 600));
        open--;
        return route.fulfill({ contentType: 'text/html', body: fs.readFileSync(dir + '/answer.html') });
      }
      const name = url.pathname.replace(/^\//, '');
      return route.fulfill({ contentType: name.endsWith('.js') ? 'application/javascript' : 'text/html', body: fs.readFileSync(dir + '/' + name) });
    });
    await page.goto('http://taxmod.test/page.html');
    await page.fill('#q-b', '7');
    await page.click('#b-a');
    await page.waitForTimeout(100);
    await page.click('#b-b');
    await page.waitForTimeout(50);
    out.waitingMarked = await page.evaluate(() => document.getElementById('b-b').hasAttribute('data-taxmod-queued') && document.getElementById('b-b').disabled);
    // the same button again, while it waits and while the first is on its way: no further act
    await page.evaluate(() => { const f = document.getElementById('pick'); f.requestSubmit(document.getElementById('b-a')); });
    await page.waitForTimeout(2000);
    out.freedAfter = await page.evaluate(() => ['a', 'b'].every(k => ! document.getElementById('b-' + k).disabled && ! document.getElementById('b-' + k).hasAttribute('data-taxmod-queued')));
    out.formFree = await page.evaluate(() => document.getElementById('pick').getAttribute('aria-busy') !== 'true');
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
    $posts = $answer['posts'];
    claim('the page throws nothing', $answer['errors'] === [], implode(' | ', $answer['errors']));
    claim('two rows clicked give two posts, the same button again none', count($posts) === 2, json_encode($posts));
    claim('they go in click order', array_column($posts, 'row') === ['a', 'b'], json_encode(array_column($posts, 'row')));
    claim('the second goes after the first is answered', count($posts) === 2 && ! $posts[1]['overlap'], json_encode($posts));
    claim('each carries the button and its own one-time mark', count($posts) === 2 && $posts[0]['action'] === 'reserve' && $posts[1]['action'] === 'reserve'
        && $posts[0]['once'] !== '' && $posts[1]['once'] !== '' && $posts[0]['once'] !== $posts[1]['once'], json_encode($posts));
    claim('the waiting act sends what was typed before the first answer redrew the row', ($posts[1]['qb'] ?? '') === '7', json_encode($posts));
    claim('a field nobody changed goes as the first answer left it, not as it was at the click', ($posts[0]['note'] ?? '') === 'first' && ($posts[1]['note'] ?? '') === 'changed by the first act', json_encode($posts));
    claim('the waiting button is marked while it waits', $answer['waitingMarked'] === true);
    claim('afterwards the buttons and the form are free', $answer['freedAfter'] === true && $answer['formFree'] === true);
}

echo $failed === 0 ? "\nall green\n" : "\n{$failed} failed\n";
exit($failed === 0 ? 0 : 1);
