<?php declare(strict_types=1);
/**
 * Setting-edge values read in one batch and inherited down the tree (D-1259) — `ModelDoor::settingValuesOf()`, which the
 * development module asks for the sections and test steps of a topic.
 *
 *     WP_ROOT=/path/to/wordpress php scripts/dev/setting-values-check.php
 *
 * @see docs/NewConcept/90-decision-log.md D-1259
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
$apply = wp_get_ability('taxmod/apply');
$why   = static fn (mixed $answer): string => is_wp_error($answer) ? $answer->get_error_message() : '';

$built = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'm', 'name' => '__sv Material', 'parent' => $model->id],
    ['op' => 'create_node', 'ref' => 'h', 'name' => '__sv Hardware', 'parent' => '@m'],
    ['op' => 'create_node', 'ref' => 's', 'name' => '__sv Soundkarte', 'parent' => '@h'],
    ['op' => 'create_node', 'ref' => 'k', 'name' => '__sv Kabel', 'parent' => '@m'],
    ['op' => 'add_field', 'ref' => 'sections', 'node' => '@m', 'name' => '__sv Abschnitte', 'target' => $text?->id ?? 0, 'kind' => 'setting', 'multiplicity' => '0..*'],
    ['op' => 'add_field', 'ref' => 'prefix', 'node' => '@m', 'name' => '__sv Präfix', 'target' => $text?->id ?? 0, 'kind' => 'setting', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'plain', 'node' => '@m', 'name' => '__sv Name', 'target' => $text?->id ?? 0, 'kind' => 'composition', 'multiplicity' => '0..1'],
]]);

check('the test nodes and setting edges are built', is_array($built), $why($built));

if (! is_array($built)) {
    exit(1);
}

['m' => $m, 'h' => $h, 's' => $s, 'k' => $k, 'sections' => $sections, 'prefix' => $prefix, 'plain' => $plain] = $built['refs'];
$all  = [$m, $h, $s, $k];
$door = new ModelDoor();

$empty = $door->settingValuesOf($all, [$sections, $prefix]);
check('nothing set: every node and edge asked is answered with an empty list', $empty === array_fill_keys($all, [$sections => [], $prefix => []]), wp_json_encode($empty));

$set = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_record', 'node' => $m, 'record_type' => 'settings', 'values' => [(string) $sections => ['values' => ['A', 'B']], (string) $prefix => 'HW']],
    ['op' => 'create_record', 'node' => $s, 'record_type' => 'settings', 'values' => [(string) $sections => ['values' => ['C']]]],
]]);
check('values are set in the settings records of Material and Soundkarte', is_array($set), $why($set));

$door  = new ModelDoor();
$held  = $door->settingValuesOf($all, [$sections, $prefix]);
check('set at Material, the list holds below', ($held[$h][$sections] ?? null) === ['A', 'B'] && ($held[$k][$sections] ?? null) === ['A', 'B'], wp_json_encode($held));
check('a node below replaces the list, never merges it', ($held[$s][$sections] ?? null) === ['C'], wp_json_encode($held[$s] ?? null));
check('each edge inherits on its own', ($held[$s][$prefix] ?? null) === ['HW'] && ($held[$m][$prefix] ?? null) === ['HW'], wp_json_encode($held));

$own = $door->settingValuesOf($all, [$sections, $prefix], false);
check('without inheritance only the own value', $own === [$m => [$sections => ['A', 'B'], $prefix => ['HW']], $h => [$sections => [], $prefix => []], $s => [$sections => ['C'], $prefix => []], $k => [$sections => [], $prefix => []]], wp_json_encode($own));

$mixed = $door->settingValuesOf([$s, 0, 99999999], [$sections, $plain, 0]);
check('a field that is no setting edge and an unknown node are left out', $mixed === [$s => [$sections => ['C']]], wp_json_encode($mixed));
check('nothing asked, nothing answered', $door->settingValuesOf([], [$sections]) === [] && $door->settingValuesOf($all, []) === []);

$queries = $GLOBALS['wpdb']->num_queries;
(new ModelDoor())->settingValuesOf($all, [$sections, $prefix]);
$four = $GLOBALS['wpdb']->num_queries - $queries;
$more = $apply->execute(['dry_run' => false, 'changes' => array_map(static fn (int $i): array => ['op' => 'create_node', 'ref' => 'c' . $i, 'name' => '__sv Kind ' . $i, 'parent' => $s], range(1, 8))]);
$many = array_merge($all, is_array($more) ? array_map('intval', array_values($more['refs'])) : []);
$queries = $GLOBALS['wpdb']->num_queries;
$deep    = (new ModelDoor())->settingValuesOf($many, [$sections, $prefix]);
$twelve  = $GLOBALS['wpdb']->num_queries - $queries;
check('twelve nodes cost no more reads than four, five at most (CD-7)', is_array($more) && count($deep) === 12 && $twelve <= max($four, 5) && $four <= 5, "$four / $twelve, " . count($deep) . ' nodes');
check('a node made below Soundkarte inherits its list', ($deep[end($many)][$sections] ?? null) === ['C'], wp_json_encode($deep[end($many)] ?? null));

$ancestor = $door->propertiesOf($all, 'np_unknown');
check('group properties beside it are unchanged', $ancestor === array_fill_keys($all, null), wp_json_encode($ancestor));

$gone = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'trash_node', 'node' => $m]]]);
check('the test nodes are put away', is_array($gone), $why($gone));

echo $bad === 0 ? "\nall green\n" : "\n$bad failed\n";
exit($bad === 0 ? 0 : 1);
