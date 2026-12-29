<?php declare(strict_types=1);

/**
 * The record as a reader sees it, for a module's page (D-1666), as a failing check: the filter draws the record read-only, a
 * referenced record links back to the host's page with the record named — never to the modeller's — and «Referred to by» comes
 * only when asked for as its own part, linked the same way.
 *
 *     WP_ROOT=/path/to/wordpress php scripts/dev/record-view-check.php
 */

define('WP_ADMIN', true);
define('WP_USE_THEMES', false);

require (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress') . '/wp-load.php';

// ⚠️ **Kein Wächter schreibt in das Modell des Eigentümers** — siehe `lib/no-write.php`.
require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Taxmod\WordPress\Admin\NodesScreen;
use Taxmod\WordPress\Plugin;

wp_set_current_user(1);

$failed = 0;
$say    = static function (bool $ok, string $what) use (&$failed): void {
    printf("  %-4s %s\n", $ok ? 'ok' : 'FAIL', $what);
    $failed += $ok ? 0 : 1;
};

$bau = (array) wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'ast', 'name' => '__rv Ast', 'parent' => 402],
    ['op' => 'create_node', 'ref' => 'h', 'name' => '__rv Hersteller', 'parent' => '@ast'],
    ['op' => 'add_field', 'ref' => 'hn', 'node' => '@h', 'name' => '__rv Name', 'target' => 1175, 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'create_node', 'ref' => 't', 'name' => '__rv Teil', 'parent' => '@ast'],
    ['op' => 'add_field', 'ref' => 'tn', 'node' => '@t', 'name' => '__rv Name', 'target' => 1175, 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'von', 'node' => '@t', 'name' => '__rv Hersteller', 'target' => '@h', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'create_record', 'ref' => 'ti', 'node' => '@h'],
    ['op' => 'set_values', 'record' => '@ti', 'values' => ['@hn' => '__rv TI']],
    ['op' => 'create_record', 'ref' => 'chip', 'node' => '@t'],
]]);
$ref = static fn (string $name): int => (int) ($bau['refs'][$name] ?? 0);
wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => [
    ['op' => 'set_values', 'record' => (string) $ref('chip'), 'values' => [(string) $ref('tn') => '__rv NE555', (string) $ref('von') => (string) $ref('ti')]],
]]);

$host       = admin_url('admin.php?page=taxmod-__rv-host');
$open       = NodesScreen::openRecordArgument();
$toModeller = static fn (string $html): bool => preg_match('/page=taxmod(&|&amp;|"|\')/', $html) === 1;

echo "== der Satz für die Seite eines Moduls ==\n";
$view = (string) apply_filters(Plugin::RECORD_VIEW_FILTER, '', $ref('chip'), $host, 'record');
$say(str_contains($view, '__rv NE555') && str_contains($view, '__rv TI'), 'er zeigt die Werte, auch den gewählten Satz');
$say(str_contains($view, 'page=taxmod-__rv-host') && str_contains($view, $open . '=' . $ref('ti')), 'der gewählte Satz ist ein Link auf die Seite des Gastgebers');
$say(! $toModeller($view), 'kein Link führt auf die Seite des Modellers');
$say(! str_contains($view, esc_html__('Referred to by', 'taxmod')), '«Verwiesen von» kommt nicht mit');

echo "\n== Verwiesen von, als eigener Teil ==\n";
$back = (string) apply_filters(Plugin::RECORD_VIEW_FILTER, '', $ref('ti'), $host, 'referrers');
$say(str_contains($back, $open . '=' . $ref('chip')) && ! $toModeller($back), 'der Hersteller nennt das Teil als Link zum Gastgeber');

echo "\n== ohne Recht nichts ==\n";
wp_set_current_user(0);
$say((string) apply_filters(Plugin::RECORD_VIEW_FILTER, '', $ref('chip'), $host, 'record') === '', 'ohne das Recht, Daten zu sehen, bleibt der Filter leer');
wp_set_current_user(1);
$say((string) apply_filters(Plugin::RECORD_VIEW_FILTER, '', 2147483646, $host, 'record') === '', 'einen Satz, den es nicht gibt, zeichnet er nicht');

echo $failed === 0 ? "\nrecord-view-check: ok\n" : "\nrecord-view-check: {$failed} FAIL\n";
exit($failed === 0 ? 0 : 1);
