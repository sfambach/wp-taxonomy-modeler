<?php declare(strict_types=1);

/**
 * Stefan 2026-12-28 «Scan-Modul zentral in den Kopf»: the head of a Taxmod page carries the scan field once a module offers a find
 * page, and none without; a process field is marked as the scan's target with the codes it takes.
 *
 *     php scripts/dev/head-scan-check.php [path/to/wordpress]
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
// ⚠️ No check writes into the owner's model — the bracket rolls everything back at the end.
require __DIR__ . '/lib/no-write.php';
require __DIR__ . '/lib/english.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\WordPress\Admin\HeadScan;
use Taxmod\WordPress\Admin\ListPage;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

remove_all_filters(HeadScan::URL_FILTER);
$ohne = ListPage::heading('Bestand');
$pruefe(! str_contains($ohne, 'taxmod-head-scan'), 'without a module offering a find page the head has no scan field');

add_filter(HeadScan::URL_FILTER, static fn (): string => add_query_arg(['page' => 'taxmod-cockpit', 'scannen' => '1'], admin_url('admin.php')));
$mit = ListPage::heading('Bestand');
$pruefe(str_contains($mit, '<form method="get" class="taxmod-head-scan"'), 'with a find page the head draws the scan form');
$pruefe(str_contains($mit, 'name="' . HeadScan::FIELD . '"') && str_contains($mit, 'id="' . HeadScan::INPUT_ID . '"'), 'the field sends the code as ' . HeadScan::FIELD);
$pruefe(str_contains($mit, 'name="page" value="taxmod-cockpit"') && str_contains($mit, 'name="scannen" value="1"'), 'the find page\'s query rides along hidden');
$pruefe(str_contains($mit, 'taxmod-scan-button') && str_contains($mit, 'data-taxmod-scan-submit'), 'the camera button sends the form like Enter');
$pruefe(strpos($mit, 'taxmod-messages') < strpos($mit, 'taxmod-head-scan') && strpos($mit, 'taxmod-head-scan') < strpos($mit, 'taxmod-version'), 'order: log line, scan field, version');

$ziel = HeadScan::target('<input type="text" name="place">', ['O', 'K', ' ']);
$pruefe(str_contains($ziel, HeadScan::TARGET_ATTRIBUTE . '="O K"') && str_contains($ziel, 'name="place"'), 'a process field is marked with the codes it takes');
$pruefe(HeadScan::target('<input>', []) === '<input>', 'a field that takes nothing stays as it is');

echo $fehler === 0 ? "head-scan-check: green\n" : "head-scan-check: red ({$fehler})\n";
exit($fehler === 0 ? 0 : 1);
