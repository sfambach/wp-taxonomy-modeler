<?php declare(strict_types=1);

/**
 * The snapshots of large nodes ([D-1744](../../docs/NewConcept/90-decision-log.md), Stefan 12.12. 01:27, card «Ja, Tabellen-Cache je Knoten»): a second read takes the file and gives
 * the same rows; the switch, a write of this request and a new chronicle row each send the read to the database.
 *
 *     php scripts/dev/node-snapshots-check.php
 */

define('WP_ADMIN', true);
define('WP_USE_THEMES', false);

require (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress') . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

wp_set_current_user(1);

use Taxmod\WordPress\Persistence\NodeSnapshots;
use Taxmod\WordPress\Persistence\Schema;
use Taxmod\WordPress\Persistence\WpdbRecordRepository;

global $wpdb;

$failed = 0;

$say = static function (bool $ok, string $what) use (&$failed): void {
    printf("  %-4s %s\n", $ok ? 'ok' : 'FAIL', $what);

    if (! $ok) {
        ++$failed;
    }
};

$node = (int) $wpdb->get_var('SELECT node_id FROM ' . Schema::table('node_records') . ' WHERE relation_id = 0 GROUP BY node_id HAVING COUNT(*) >= '
    . NodeSnapshots::MIN_RECORDS . ' ORDER BY COUNT(*) ASC LIMIT 1');

if ($node <= 0) {
    echo "  skip no node with " . NodeSnapshots::MIN_RECORDS . " records\n";
    exit(0);
}

$reads = 0;
$read  = static function () use (&$reads, $node): array {
    ++$reads;

    return (new WpdbRecordRepository())->rawValuesOfNode($node);
};

$first  = NodeSnapshots::remember($node, $read);
$second = NodeSnapshots::remember($node, $read);
$dir    = rtrim((string) wp_upload_dir(null, false)['basedir'], '/') . '/taxmod-cache';
$files  = glob($dir . '/node-' . $node . '-*.php') ?: [];

$say($reads === 1 && $first === $second, 'the second read takes the file and gives the same rows (node ' . $node . ', ' . count($first) . ' records)');
$say(in_array($node, NodeSnapshots::hits(), true), 'the page times can name the node taken from its file');
$say(count($files) === 1 && str_starts_with((string) file_get_contents($files[0]), '<?php exit; ?>'), 'one file, which a browser that calls it cannot read');
$say(is_file($dir . '/.htaccess') && is_file($dir . '/index.php'), 'the folder refuses to be listed or served');

update_option(NodeSnapshots::SWITCH, '0');
NodeSnapshots::remember($node, $read);
$say($reads === 2, 'switched off, the read goes to the database');
delete_option(NodeSnapshots::SWITCH);

$wpdb->query('UPDATE ' . Schema::table('node_records') . ' SET id = id WHERE id = 0');
NodeSnapshots::remember($node, $read);
$say($reads === 3, 'after a write of this request, the read goes to the database');

foreach ($files as $file) {
    @unlink($file);
}

printf("\n%s\n", $failed === 0 ? 'all green' : sprintf('%d FEHLER', $failed));

exit($failed === 0 ? 0 : 1);
