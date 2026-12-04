<?php declare(strict_types=1);
/**
 * Restore test for the test system: compares the rows a restored nightly copy names with the rows the database holds.
 * Run it right after the restore, before a new plugin version migrates anything.
 *
 *     php restore-report.php /path/to/wordpress /path/to/taeglich-….zip
 *
 * Prints «Restore ok · N tables · M rows» and exits 0, or names each table whose count differs and exits 1.
 *
 * @see tools/backup-pull/README.md
 */

function finish(string $line, int $code): never
{
    fwrite($code === 0 ? STDOUT : STDERR, $line . "\n");
    exit($code);
}

$root    = (string) ($argv[1] ?? '');
$zipFile = (string) ($argv[2] ?? '');

if (! is_readable($root . '/wp-load.php')) {
    finish('Pass the WordPress folder as the first argument.', 2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';

global $wpdb;

if ($zipFile === '' || ! is_readable($zipFile)) {
    finish('Pass the restored nightly copy (.zip) as the second argument.', 2);
}

$zip = new ZipArchive();

if ($zip->open($zipFile) !== true) {
    finish('Not a ZIP: ' . $zipFile, 2);
}

$manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
$zip->close();

if (! is_array($manifest) || ! is_array($manifest['tables'] ?? null)) {
    finish('The ZIP holds no manifest of the Taxonomy Modeler.', 2);
}

$differ = [];
$rows   = 0;

foreach ($manifest['tables'] as $table => $expected) {
    if (preg_match('/^[a-z0-9_]+$/', (string) $table) !== 1) {
        $differ[] = 'invalid table name ' . $table;
        continue;
    }

    $name  = $wpdb->prefix . 'taxmod_' . $table;
    $there = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $name));
    $count = (int) $there === 1 ? (int) $wpdb->get_var('SELECT COUNT(*) FROM `' . esc_sql($name) . '`') : -1;
    $rows += $count;

    if ($count !== (int) $expected) {
        $differ[] = sprintf('%s: manifest %d, database %s', $table, (int) $expected, $count < 0 ? 'missing' : (string) $count);
    }
}

if ($differ !== []) {
    finish("Restore differs:\n  " . implode("\n  ", $differ), 1);
}

finish(sprintf('Restore ok · %d tables · %d rows · schema %s', count($manifest['tables']), $rows, (string) ($manifest['schema'] ?? '?')), 0);
