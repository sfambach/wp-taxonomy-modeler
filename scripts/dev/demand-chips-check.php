<?php declare(strict_types=1);

/**
 * The demands of a bill-of-materials row as chips in the one tree dialog ([D-1642](../../docs/NewConcept/90-decision-log.md) step 2):
 * a choice with `vorgaben_feld` opens with the key values of its guide record as chips with a rule each; a click turns the rule
 * = → ≥ → ≤ → ≈ → any for a quantity, = ↔ any otherwise, × makes it «any»; the search hears the guide and the rules off their
 * group's; «Übernehmen» puts the choice and the demands into the same form (one save, one act), a chip back at its group's rule
 * drops its demand, and «reset» brings every chip back — so nothing is stored (D-1611).
 *
 *     php scripts/dev/demand-chips-check.php
 *
 * Needs no WordPress; needs node with playwright and `composer install` (the picker is drawn by the real drawer).
 *
 * ```mermaid
 * flowchart LR
 *   O["tree dialog opens"] --> C["chips: Höhe = 5 mm · Bauform = gerade (row: any)"]
 *   C -->|click / ×| R["rules"]
 *   R -->|search| S["guide + demands[field]=rule"]
 *   R -->|Übernehmen| F["form: choice + demand parts (+ _drop)"]
 * ```
 *
 * @see docs/NewConcept/90-decision-log.md D-1642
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

const HOLDER  = 4501;
const FIELD   = 8264;
const DEMANDS = 110713;
const GUIDE   = 75143;

$picker = \Taxmod\WordPress\Draw\Markup::of(\Taxmod\Core\Description\RecordPicker::bySearch(
    'taxmod_value[900][107280][' . HOLDER . '][' . FIELD . ']',
    'record-form',
    GUIDE,
    'Taster 6×6 · 5 mm · abgewinkelt',
    null,
    ['search' => 'Search', 'tree' => 'Show the tree', 'clear' => 'Remove this choice'],
    under: 3634,
    browse: ['demands' => (string) DEMANDS, 'guide' => (string) GUIDE]
));

$dir = sys_get_temp_dir() . '/taxmod-demand-chips-' . getmypid();
@mkdir($dir);
copy($self . '/assets/admin.js', $dir . '/admin.js');
file_put_contents($dir . '/page.html', '<!doctype html><html><head><meta charset="utf-8"><title>chips</title></head><body><div class="wrap">'
    . '<span id="taxmod-words" hidden data-record-search="http://taxmod.test/admin-post.php?action=search" data-record-nodes="http://taxmod.test/admin-post.php?action=nodes&under="'
    . ' data-record-branch="http://taxmod.test/admin-post.php?action=branch" data-record-demands="http://taxmod.test/admin-post.php?action=demands"'
    . ' data-demand-any="beliebig" data-demand-reset="Vorgaben zurücksetzen" data-take="Übernehmen"></span>'
    . '<form method="post" id="record-form" action="http://taxmod.test/admin-post.php"><input type="hidden" name="do" value="save_record"></form>'
    . '<table><tr><td>' . $picker . '</td>'
    // *Die Zeile zeichnet ihre Vorgabe selbst — die Wahl im Dialog gilt, das gezeichnete Feld geht nicht mit.*
    . '<td><input name="taxmod_value[900][107280][' . HOLDER . '][' . DEMANDS . '][55][711]" value="ignore" form="record-form"></td></tr></table>'
    . '</div><script src="admin.js"></script></body></html>');

file_put_contents($dir . '/measure.js', <<<'JS'
const { chromium } = require('playwright');
const fs = require('fs');
const dir = process.argv[2];
(async () => {
  const out = { errors: [], searches: [], demandAsks: [] };
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage();
    page.on('pageerror', e => out.errors.push(String(e)));
    await page.route('http://taxmod.test/**', route => {
      const url = new URL(route.request().url());
      const name = url.pathname.replace(/^\//, '');
      const json = data => route.fulfill({ contentType: 'application/json', body: JSON.stringify({ success: true, data }) });
      if (name === 'admin-post.php') {
        const action = url.searchParams.get('action');
        if (action === 'demands') {
          out.demandAsks.push(url.search);
          return json({
            chips: [
              { field: 441, name: 'Höhe', word: '5 mm', rule: 'equal', base: 'equal', quantity: true, part: 0 },
              { field: 307, name: 'Bauform', word: 'abgewinkelt', rule: 'ignore', base: 'equal', quantity: false, part: 55 },
              { field: 999, name: 'Teilenummer', word: 'TS-665', rule: 'ignore', base: 'ignore', quantity: false, part: 0 },
            ],
            fields: { field: 710, rule: 711, value: 712 },
            loose: [],
          });
        }
        if (action === 'search') {
          out.searches.push(url.search);
          return json([{ id: 94972, word: 'Taster 6×6 · 7 mm · gerade', node: 'Taster', match: false }]);
        }
        if (action === 'nodes') { return json([{ id: 3634, name: 'Bauteile', depth: 0 }]); }
        return json([]);
      }
      return route.fulfill({ contentType: name.endsWith('.js') ? 'application/javascript' : 'text/html', body: fs.readFileSync(dir + '/' + name) });
    });
    await page.goto('http://taxmod.test/page.html');
    const chips = () => page.evaluate(() => Array.from(document.querySelectorAll('.taxmod-browse-chips .taxmod-record-chip')).map(c => ({
      text: (c.querySelector('.taxmod-demand-rule') || c).textContent, rule: c.getAttribute('data-rule'), field: c.getAttribute('data-field'),
    })));
    const ruleOf = async field => (await chips()).find(c => c.field === String(field)).rule;
    const click = async (field, part) => {
      await page.click('.taxmod-browse-chips .taxmod-demand-chip[data-field="' + field + '"] .' + part);
    };

    await page.click('.taxmod-record-clear');
    await page.click('.taxmod-record-browse');
    await page.waitForFunction(() => document.querySelectorAll('.taxmod-browse-chips .taxmod-demand-chip').length === 3);
    out.opened = await chips();

    out.cycleQuantity = [];
    for (let i = 0; i < 5; i++) { await click(441, 'taxmod-demand-rule'); out.cycleQuantity.push(await ruleOf(441)); }
    out.cyclePlain = [];
    for (let i = 0; i < 2; i++) { await click(307, 'taxmod-demand-rule'); out.cyclePlain.push(await ruleOf(307)); }

    await click(441, 'taxmod-demand-any');
    out.afterCross = await ruleOf(441);
    await page.waitForTimeout(400);
    out.lastSearch = out.searches[out.searches.length - 1] || '';

    out.resetShown = await page.$('.taxmod-browse-chips .taxmod-demand-reset') !== null;
    out.resetTitle = await page.getAttribute('.taxmod-browse-chips .taxmod-demand-reset', 'title');
    await page.click('.taxmod-browse-chips .taxmod-demand-reset');
    out.afterReset = (await chips()).map(c => c.rule);
    await page.waitForTimeout(400);
    out.searchAfterReset = out.searches[out.searches.length - 1] || '';

    // Höhe beliebig, Bauform back to its group's rule: the stored «any» of part 55 must go.
    await click(441, 'taxmod-demand-any');
    await page.waitForTimeout(400);
    await page.waitForSelector('.taxmod-browse-record');
    await page.click('.taxmod-browse-record');
    await page.click('.taxmod-browse-ok');
    out.form = await page.evaluate(() => Array.from(new FormData(document.getElementById('record-form')).entries()));
  } finally {
    await browser.close();
  }
  fs.writeFileSync(dir + '/out.json', JSON.stringify(out));
})().catch(e => { fs.writeFileSync(dir + '/out.json', JSON.stringify({ fatal: String(e) })); });
JS);

exec('cd ' . escapeshellarg($dir) . ' && NODE_PATH=' . escapeshellarg(trim((string) shell_exec('npm root -g'))) . ' node measure.js ' . escapeshellarg($dir) . ' 2>&1', $lines, $rc);
$out = json_decode((string) @file_get_contents($dir . '/out.json'), true);

if (! is_array($out) || isset($out['fatal'])) {
    claim('the page ran in a browser', false, is_array($out) ? (string) $out['fatal'] : implode("\n", $lines));
    exit(1);
}

claim('no script error', $out['errors'] === [], implode('; ', $out['errors']));
claim('the chips are asked for the guide, the list and the row', count($out['demandAsks']) === 1
    && str_contains($out['demandAsks'][0], 'guide=' . GUIDE) && str_contains($out['demandAsks'][0], 'demands=' . DEMANDS) && str_contains($out['demandAsks'][0], 'holder=' . HOLDER), implode(' ', $out['demandAsks']));
claim('each key value is a chip with its rule in words', array_column($out['opened'], 'text') === ['Höhe = 5 mm', 'Bauform beliebig', 'Teilenummer beliebig'], json_encode(array_column($out['opened'], 'text'), JSON_UNESCAPED_UNICODE));
claim('a quantity cycles = → ≥ → ≤ → ≈ → any → =', $out['cycleQuantity'] === ['at_least', 'at_most', 'nearest', 'ignore', 'equal'], json_encode($out['cycleQuantity']));
claim('anything else cycles = ↔ any', $out['cyclePlain'] === ['equal', 'ignore'], json_encode($out['cyclePlain']));
claim('× makes the chip «any value»', $out['afterCross'] === 'ignore');
claim('the search hears the guide and only the rules off their group\'s', str_contains($out['lastSearch'], 'guide=' . GUIDE)
    && str_contains(urldecode($out['lastSearch']), 'demands[441]=ignore')
    && str_contains(urldecode($out['lastSearch']), 'demands[307]=ignore') && ! str_contains(urldecode($out['lastSearch']), 'demands[999]'), urldecode($out['lastSearch']));
claim('a changed chip offers «reset» with its words', $out['resetShown'] && $out['resetTitle'] === 'Vorgaben zurücksetzen');
claim('reset brings every chip back to its group\'s rule', $out['afterReset'] === ['equal', 'equal', 'ignore'], json_encode($out['afterReset']));
claim('after reset the search carries no demand', ! str_contains(urldecode($out['searchAfterReset']), 'demands['), urldecode($out['searchAfterReset']));

$form = [];

foreach ($out['form'] ?? [] as [$name, $value]) {
    $form[$name] = $value;
}

$row = 'taxmod_value[900][107280][' . HOLDER . ']';
claim('«Übernehmen» chooses the record in the form', ($form[$row . '[' . FIELD . ']'] ?? '') === '94972', json_encode($form, JSON_UNESCAPED_UNICODE));
claim('… and writes the new demand into the same form', ($form[$row . '[' . DEMANDS . '][neu1][710]'] ?? '') === '441' && ($form[$row . '[' . DEMANDS . '][neu1][711]'] ?? '') === 'ignore', json_encode($form, JSON_UNESCAPED_UNICODE));
claim('a chip back at its group\'s rule drops its stored demand, the drawn field does not go', ($form[$row . '[' . DEMANDS . '][55][_drop]'] ?? '') === '1' && ! isset($form[$row . '[' . DEMANDS . '][55][711]']), json_encode($form, JSON_UNESCAPED_UNICODE));
claim('a chip at its group\'s rule writes nothing', ! array_filter(array_keys($form), static fn (string $n): bool => str_contains($n, '][710]') && ($form[$n] ?? '') === '999'));

echo $failed === 0 ? "demand-chips-check: all green\n" : "demand-chips-check: {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
