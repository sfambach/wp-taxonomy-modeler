<?php declare(strict_types=1);
/**
 * A field follows the node chosen in another field (D-NNNN, Polzahl aus der Bauform): the chosen node's `default` record holds the value
 * in a field of the same data element; one value is fixed at the record, several are the only ones allowed, none leaves the field free.
 *
 *     php scripts/dev/choice-preset-check.php [path/to/wordpress]
 *
 * ```mermaid
 * flowchart LR
 *   A["apply: Bauformen with Polzahl, material with Bauform + Polzahl following it"] --> R["records show the fixed value"]
 *   R --> W["another value is refused, the same stores nothing"]
 *   W --> F["a Bauform without a value leaves the field free"]
 * ```
 *
 * @see /mnt/project-files/taxmod-polzahl-bauform/vorschlag.md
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

require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Taxmod\Core\Model\LivePresets;
use Taxmod\Core\Model\Type\TextType;
use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Persistence\LivePresetReads;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;

global $wpdb;
$ok  = 0;
$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $ok, $bad;

    if ($passed) {
        $ok++;
        echo "  OK   $what\n";

        return;
    }

    $bad++;
    echo "  FAIL $what" . ($detail !== '' ? " — $detail" : '') . "\n";
}

if (! function_exists('wp_get_ability')) {
    echo "  SKIP this WordPress has no Abilities API\n";
    exit(0);
}

$admin = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
wp_set_current_user((int) ($admin[0] ?? 1));

$apply = wp_get_ability('taxmod/apply');
$tree  = wp_get_ability('taxmod/read-tree');
$text  = (new WpdbNodeRepository())->byImplementations([TextType::class])[TextType::class] ?? null;
$baum  = $tree->execute(['depth' => 1]);
$why   = static fn (mixed $answer): string => is_wp_error($answer) ? $answer->get_error_message() : 'accepted';
$fresh = static function (): ModelDoor {
    LivePresetReads::forget();

    return new ModelDoor();
};
$stored = static fn (int $record, int $field): int => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $wpdb->prefix . 'taxmod_relation_records WHERE node_record_id = %d AND relation_id = %d', $record, $field));

echo "Model\n";

// The Bauform's and the material's «Polzahl» share their target (the data element; a text here).
$built = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'forms', 'name' => '__cp Bauformen', 'parent' => (int) get_option('taxmod_branch_constants_id'), 'class' => 'Choice'],
    ['op' => 'add_field', 'ref' => 'formpins', 'node' => '@forms', 'target' => $text?->id ?? 0, 'name' => '__cp Polzahl der Bauform', 'kind' => 'aggregation'],
    ['op' => 'create_node', 'ref' => 'dip18', 'name' => '__cp DIP-18', 'parent' => '@forms', 'class' => 'Constant'],
    ['op' => 'create_node', 'ref' => 'to220', 'name' => '__cp TO-220', 'parent' => '@forms', 'class' => 'Constant'],
    ['op' => 'create_record', 'ref' => 'd18', 'node' => '@dip18', 'record_type' => 'default', 'values' => ['@formpins' => '18']],
    ['op' => 'create_node', 'ref' => 'm', 'name' => '__cp Sockel', 'parent' => $baum['root']],
    ['op' => 'add_field', 'ref' => 'bauform', 'node' => '@m', 'target' => '@forms', 'name' => '__cp Bauform', 'kind' => 'aggregation'],
    ['op' => 'add_field', 'ref' => 'polzahl', 'node' => '@m', 'target' => $text?->id ?? 0, 'name' => '__cp Polzahl', 'kind' => 'aggregation'],
    ['op' => 'set_setting', 'node' => $text?->id ?? 0, 'field' => '@polzahl', 'attribute' => LivePresets::FOLLOWS, 'value' => '@bauform'],
]]);

check('apply builds Bauformen with a Polzahl, a material and the setting «folgt_auswahl»', is_array($built), $why($built));

if (! is_array($built)) {
    echo "\n$ok ok, $bad failed\n";
    exit(1);
}

$made = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_record', 'ref' => 'a', 'node' => $built['refs']['m'], 'values' => [(string) $built['refs']['bauform'] => (string) $built['refs']['dip18']]],
    ['op' => 'create_record', 'ref' => 'b', 'node' => $built['refs']['m'], 'values' => [(string) $built['refs']['bauform'] => (string) $built['refs']['to220'], (string) $built['refs']['polzahl'] => '3']],
]]);

check('two materials: DIP-18, and TO-220 with an own Polzahl', is_array($made), $why($made));

if (! is_array($made)) {
    echo "\n$ok ok, $bad failed\n";
    exit(1);
}

$built['refs'] += $made['refs'];
$ref = $built['refs'];
check('the setting stands at the field and names the Bauform field', (int) $wpdb->get_var($wpdb->prepare('SELECT wert_kante_id FROM ' . $wpdb->prefix . 'taxmod_settings_value WHERE attribut = %s AND relation_id = %d', LivePresets::FOLLOWS, $ref['polzahl'])) === (int) $ref['bauform']);

echo "Fixed\n";

$shown = $fresh()->records($ref['m']);
check('a material with Bauform DIP-18 shows Polzahl 18', ($shown[$ref['a']][$ref['polzahl']] ?? []) === ['18'], wp_json_encode($shown[$ref['a']] ?? null));
check('nothing of it is stored at the material', $stored($ref['a'], $ref['polzahl']) === 0);
$answer = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_values', 'record' => $ref['a'], 'values' => [(string) $ref['polzahl'] => '18']]]]);
check('the same value is accepted and stores nothing', ! is_wp_error($answer) && $stored($ref['a'], $ref['polzahl']) === 0, $why($answer));
$answer = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_values', 'record' => $ref['a'], 'values' => [(string) $ref['polzahl'] => '20']]]]);
check('another value is refused', is_wp_error($answer) && str_contains($why($answer), '18'), $why($answer));
$apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_values', 'record' => $ref['d18'], 'values' => [(string) $ref['formpins'] => '19']]]]);
$shown = $fresh()->records($ref['m']);
check('a change at the Bauform shows at the material at once', ($shown[$ref['a']][$ref['polzahl']] ?? []) === ['19'], wp_json_encode($shown[$ref['a']] ?? null));

echo "Free\n";

check('a Bauform without a value leaves the own value', ($shown[$ref['b']][$ref['polzahl']] ?? []) === ['3'], wp_json_encode($shown[$ref['b']] ?? null));
$answer = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_values', 'record' => $ref['b'], 'values' => [(string) $ref['polzahl'] => '5']]]]);
check('and the field stays writable', ! is_wp_error($answer) && $stored($ref['b'], $ref['polzahl']) === 1, $why($answer));
$apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_values', 'record' => $ref['b'], 'values' => [(string) $ref['bauform'] => (string) $ref['dip18']]]]]);
$shown = $fresh()->records($ref['m']);
check('switched to DIP-18, the material follows the Bauform and its old value hides', ($shown[$ref['b']][$ref['polzahl']] ?? []) === ['19'], wp_json_encode($shown[$ref['b']] ?? null));

echo "Reads (CD-7)\n";

LivePresetReads::forget();
$before = $wpdb->num_queries;
(new ModelDoor())->valuesOf([$ref['a']]);
$forOne = $wpdb->num_queries - $before;
LivePresetReads::forget();
$before = $wpdb->num_queries;
(new ModelDoor())->valuesOf([$ref['a'], $ref['b']]);
$forTwo = $wpdb->num_queries - $before;
check('two materials cost no more reads than one', $forTwo <= $forOne, "one: $forOne, two: $forTwo");

echo "\n$ok ok, $bad failed\n";
exit($bad === 0 ? 0 : 1);
