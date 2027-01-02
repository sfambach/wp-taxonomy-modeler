<?php declare(strict_types=1);

/**
 * The process arrows (`ListPage::steps()`, D-1197) as a failing check: the stages in their order, the open one marked, and
 * the view over every stage («Alle») at the end of the same row, marked like a stage when it is open (D-1530, changed 2026-12-03).
 *
 *     php scripts/dev/steps-check.php [/path/to/wordpress]
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: null;

if ($root === null) {
    $dir = getcwd();
    while ($dir !== '' && ! is_readable($dir . '/wp-load.php')) {
        $up  = dirname($dir);
        $dir = $up === $dir ? '' : $up;
    }
    $root = $dir;
}

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Cannot find wp-load.php. Pass the WordPress folder as the first argument.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';

// ⚠️ **Kein Wächter schreibt in das Modell des Eigentümers** — siehe `lib/no-write.php`.
require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\StatusBar;

$failed = 0;
$check  = static function (string $claim, bool $holds) use (&$failed): void {
    echo ($holds ? 'ok   ' : 'FAIL ') . $claim . "\n";
    $failed += $holds ? 0 : 1;
};

$url   = static fn (string $slug): string => 'https://example.test/?tab=' . $slug;
$steps = [['a', 'First', 3], ['b', 'Second', 0], ['c', 'Third']];

$plain = ListPage::steps($steps, 'b', $url);
$check('the stages stand as arrows in their order', strpos($plain, 'First') < strpos($plain, 'Second') && strpos($plain, 'Second') < strpos($plain, 'Third') && preg_match_all('/class="taxmod-step[ "]/', $plain) === 3);
$check('the open stage is marked and named as the current step', str_contains($plain, 'taxmod-step is-active is-empty" href="https://example.test/?tab=b" aria-current="step"'));
$check('without a view over all, nothing is drawn under the stages', ! str_contains($plain, 'taxmod-steps-all') && ! str_contains($plain, 'taxmod-steps-process'));

$all = ListPage::steps($steps, 'c', $url, [], ['x', 'All', 8]);
// D-1530, changed 2026-12-03 (Stefan: «"alle" immer ans ende mit graden strich … startet der Balken also mit Projekte und hört
// mit alle auf»): the row starts with the first stage and ends with «Alle» — this check said «first» until then, visibly changed.
$check('D-1530: the row starts with the first stage, not with «Alle»', str_contains($all, '<ol><li><a class="taxmod-step" href="https://example.test/?tab=a">'));
$check('D-1530: «Alle» closes the same row as a tile of its own, with its count', str_ends_with(substr($all, 0, (int) strpos($all, '</ol>') + 5), '<li class="taxmod-steps-total"><a class="taxmod-step" href="https://example.test/?tab=x"><span class="taxmod-step-label">All</span><span class="taxmod-step-count">8</span></a></li></ol>'));
$check('D-1530: no second bar under the stages', ! str_contains($all, 'taxmod-steps-all') && ! str_contains($all, 'taxmod-steps-process'));
$beside = ListPage::steps($steps, 'c', $url, [['y', 'Beside', 1]], ['x', 'All', 8]);
$check('D-1530: tabs beside the process follow after «Alle»', strpos($beside, 'taxmod-steps-total') < strpos($beside, 'taxmod-steps-beside'));
$css = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/admin.css');
$check('D-1530: «Alle» has straight edges and a frame, no arrow', preg_match('/\.taxmod-steps-total \.taxmod-step \{[^}]*border: 1px solid[^}]*clip-path: none;/', $css) === 1);
$lead = StatusBar::process($steps, 'm', $url, [], ['x', 'All', 8], ['m', 'Minimum']);
// Stefan 30.12.2026 «Mindestbestand … als erstes Kästchen ohne Pfeil, so wie alle, nur davor».
$check('Stefan 30.12.: a feeding view stands as a box before the first stage, marked when open', str_contains($lead, '<ol><li class="taxmod-steps-total taxmod-steps-lead"><a class="taxmod-step is-active" href="https://example.test/?tab=m" aria-current="step"><span class="taxmod-step-label">Minimum</span></a></li><li><a class="taxmod-step" href="https://example.test/?tab=a">'));
$check('Stefan 30.12.: without it the row starts with the first stage as before', str_contains(StatusBar::process($steps, 'a', $url), '<ol><li><a class="taxmod-step is-active"'));
$check('Stefan 30.12.: the stage after it starts straight', preg_match('/\.taxmod-steps li\.taxmod-steps-lead \+ li:not\(\.taxmod-steps-ends\) > \.taxmod-step \{[^}]*clip-path: polygon\(0 0, calc\(100% - 16px\) 0, 100% 50%, calc\(100% - 16px\) 100%, 0 100%\);/', $css) === 1);
// Earth r66 (30.12.2026): a long bar wraps instead of being cut off — the last word screen.css says on the bar's row is «wrap».
$screen = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/screen.css');
preg_match_all('/\.taxmod-page \.taxmod-steps ol \{[^}]*flex-wrap: (\w+);/', $screen, $wraps);
$check('Earth r66: on the framed page the bar wraps onto a second row instead of being cut off', end($wraps[1]) === 'wrap' && str_contains($screen, 'padding-right: 6px;'));
// Earth r67 (30.12.2026): a tile with a form («Diese Bestellung abrufen») gets a wider column and lets its form and button wrap.
$check('Earth r67: a tile with a form keeps it inside (wider column, form and button wrap)', str_contains($screen, '.taxmod-tiles:has(.taxmod-tile-actions form)')
    && (bool) preg_match('/\.taxmod-tile-actions > form \{[^}]*flex-wrap: wrap;/', $screen)
    && (bool) preg_match('/\.taxmod-tile-actions \.button\.button:not\(\.taxmod-icon-button\):not\(\.button-link\) \{[^}]*white-space: normal;/', $screen));
// Stefan 30.12.2026 («gequetscht … bei den Halbpfeilen»): the stacked ends get more room than a stage, taken from lead, total and stages.
$check('Stefan 30.12.: the stacked ends are wider than a stage (basis 160 px, at least 150 px)', (bool) preg_match('/ol > li\.taxmod-steps-ends \{[^}]*flex: 1 1 160px;[^}]*min-width: 150px;/', $screen)
    && (bool) preg_match('/\.taxmod-steps-ends:has\(\+ li:not\(\.taxmod-steps-total\)\) \.taxmod-step \{[^}]*padding-right: 30px;/', $screen));
$open = ListPage::steps($steps, 'x', $url, [], ['x', 'All']);
$check('open, it is marked like a stage', str_contains($open, 'taxmod-step is-active" href="https://example.test/?tab=x" aria-current="step"'));
$status = ListPage::steps($steps, 'a', null, [], ['x', 'All', 8]);
$check('as a record\'s status (no links), there is no «Alle»', ! str_contains($status, '>All<'));
$kilo = static fn (int $n): string => (string) preg_replace('/.*<span class="taxmod-step-label">All<\/span>(<span[^>]*>[^<]*<\/span>).*/s', '$1', StatusBar::process($steps, 'a', $url, [], ['x', 'All', $n]));
// Stefan 30.12.2026 «Bei Archiv könnte man es mit 2K abkürzen».
$check('Stefan 30.12.: the thousands sign goes through the text domain (AR-2)', str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/StatusBar.php'), "sprintf(__('%sK', 'taxmod')")
    && (include dirname(__DIR__, 2) . '/languages/taxmod-de_DE.l10n.php')['messages']['%sK'] === '%sK');
$check('Stefan 30.12.: a count from 1000 on stands as thousands, the full number in its tooltip',
    $kilo(2036) === '<span class="taxmod-step-count" title="' . number_format_i18n(2036) . '">2K</span>' && $kilo(1536) === '<span class="taxmod-step-count" title="' . number_format_i18n(1536) . '">' . number_format_i18n(1.5, 1) . 'K</span>'
    && $kilo(20000) === '<span class="taxmod-step-count" title="' . number_format_i18n(20000) . '">20K</span>' && $kilo(999) === '<span class="taxmod-step-count">999</span>');

echo $failed === 0 ? "steps-check: all claims hold\n" : "steps-check: {$failed} FAIL\n";
exit($failed === 0 ? 0 : 1);
