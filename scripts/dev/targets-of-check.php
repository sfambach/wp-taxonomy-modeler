<?php declare(strict_types=1);
/**
 * ModelDoor::targetsOf names the node of each field in one query (CD-7, Lager's stale roles of fields): known fields with their
 * target, an unknown id left out, one read for all.
 *
 *     php scripts/dev/targets-of-check.php [path/to/wordpress]
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);

require $root . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Persistence\WpdbRelationRepository;

$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $bad;
    echo ($passed ? '  OK   ' : '  FAIL ') . $what . ($passed || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $passed ? 0 : 1;
}

$known = array_slice((new WpdbRelationRepository())->everyFieldRelation(), 0, 5);
$want  = [];

foreach ($known as $relation) {
    $want[(int) $relation->id] = (int) $relation->toNodeId;
}

ksort($want);
check('the model has fields to look at', count($want) >= 2, (string) count($want));

WpdbRelationRepository::forgetRead();
global $wpdb;
$before = (int) $wpdb->num_queries;
$got    = (new ModelDoor())->targetsOf([...array_keys($want), 999999999, 0]);
$reads  = (int) $wpdb->num_queries - $before;

check('each known field names its target', $got === $want, json_encode($got) . ' / ' . json_encode($want));
check('an unknown id is left out', ! isset($got[999999999]) && ! isset($got[0]));
check('one read for all fields', $reads === 1, (string) $reads);

echo $bad === 0 ? "\nall green\n" : "\n$bad failed\n";
exit($bad === 0 ? 0 : 1);
