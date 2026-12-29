<?php declare(strict_types=1);
/**
 * A record write outside an act keeps what was read of the model (D-1692): the second of two writes reads no node singly,
 * and a read after a write sees the written value, never an old one. The days' counts of the page times judge the targets.
 *
 *     php scripts/dev/write-holds-model-check.php [path/to/wordpress]
 *
 * ⚠️ *Measured 03.12. on Earth: one «Umbuchen» read single nodes 349 times (556 with «Quelle leer»), each after a record write
 * had emptied the memory (D-814).*
 *
 * @see docs/NewConcept/90-decision-log.md D-1692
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

use Taxmod\Core\Model\Branch;
use Taxmod\Core\Model\Type\TextType;
use Taxmod\Core\Service\PageTimes;
use Taxmod\Core\Service\PerformanceTargets;
use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;
use Taxmod\WordPress\Plugin;

$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $bad;
    echo ($passed ? '  OK   ' : '  FAIL ') . $what . ($passed || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $passed ? 0 : 1;
}

$admin = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
wp_set_current_user((int) ($admin[0] ?? 1));

$plugin = (new ReflectionClass(Plugin::class))->newInstanceWithoutConstructor();
(new ReflectionProperty($plugin, 'file'))->setValue($plugin, dirname(__DIR__, 2) . '/wp-taxonomy-modeler.php');
$model = (new ReflectionMethod($plugin, 'frameworkNodes'))->invoke($plugin)->rootOf(Branch::Model);
$text  = (new WpdbNodeRepository())->byImplementations([TextType::class])[TextType::class] ?? null;

$built = wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'a', 'name' => '__wh Teile', 'parent' => $model->id],
    ['op' => 'add_field', 'ref' => 'f', 'node' => '@a', 'target' => $text?->id ?? 0, 'name' => '__wh Farbe'],
    ['op' => 'create_record', 'ref' => 'r', 'node' => '@a', 'values' => ['@f' => 'rot']],
    ['op' => 'create_record', 'ref' => 's', 'node' => '@a', 'values' => ['@f' => 'blau']],
]]);

check('the test records are built', is_array($built), is_wp_error($built) ? $built->get_error_message() : '');

if (! is_array($built)) {
    exit(1);
}

$r     = $built['refs'];
$field = (string) $r['f'];
$door  = new ModelDoor();

$singleNodeReads = 0;
add_filter('query', static function (string $sql) use (&$singleNodeReads): string {
    if (preg_match('/^\s*SELECT\b.*\bWHERE n\.id = \d+\s*$/is', $sql) === 1) {
        ++$singleNodeReads;
    }

    return $sql;
});

echo "\n== 1. Two writes outside an act ==\n";

$door->write([['op' => 'set_values', 'record' => $r['r'], 'values' => [$field => 'gelb']]]);
$first           = $singleNodeReads;
$singleNodeReads = 0;
$door->write([['op' => 'set_values', 'record' => $r['s'], 'values' => [$field => 'grün']]]);

check('the second write reads no node singly', $singleNodeReads === 0, "$singleNodeReads (first write: $first)");

echo "\n== 2. Nothing stale ==\n";

ModelDoor::remembering(static function () use ($door, $r, $field): void {
    $before = (string) ($door->valuesOf([$r['r']])[$r['r']][(int) $field][0] ?? '');
    $door->write([['op' => 'set_values', 'record' => $r['r'], 'values' => [$field => 'lila']]]);
    $after = (string) ((new ModelDoor())->valuesOf([$r['r']])[$r['r']][(int) $field][0] ?? '');

    check('a read after the write sees the written value', $before === 'gelb' && $after === 'lila', "$before → $after");
});

echo "\n== 3. The days' counts (D-1692) ==\n";

$days = [];

foreach ([900, 1300, 200] as $ms) {
    $days = PageTimes::withDay($days, '2026-12-04', 'action:__wh', PerformanceTargets::BOOKING, $ms);
}

check('a booking with a median over 500 ms is slow', (PageTimes::slowPages($days)[0]['page'] ?? '') === 'action:__wh');
check('an action that only read has no target', PerformanceTargets::kindOf('action:__wh', '', false) === null);

echo $bad === 0 ? "\nAll checks passed.\n" : "\n$bad check(s) FAILED.\n";
exit($bad === 0 ? 0 : 1);
