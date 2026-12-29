<?php declare(strict_types=1);
/**
 * A group's preset lives at its records (D-1794): read-only always, editable while «Vorbelegung lebend» is on; only a
 * deviation is stored, and switched off the preset is a copy again (D-654).
 *
 *     php scripts/dev/live-preset-check.php [path/to/wordpress]
 *
 * ```mermaid
 * flowchart LR
 *   A["apply: group, switch, preset"] --> R["records / valuesOf show the preset"]
 *   R --> W["a value equal to the preset stores nothing"]
 *   W --> O["switch off: editable presets no longer live, read-only ones still do"]
 * ```
 *
 * @see /mnt/project-files/taxmod-varianten-gruppe/BAU-BRIEF.md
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

check('the switch «Vorbelegung lebend» is a declared group property', isset(ModelDoor::properties()[LivePresetReads::SWITCH]));

$built = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'm', 'name' => '__lp Material', 'parent' => $baum['root']],
    ['op' => 'add_field', 'ref' => 'name', 'node' => '@m', 'target' => $text?->id ?? 0, 'name' => '__lp Name'],
    ['op' => 'add_field', 'ref' => 'farbe', 'node' => '@m', 'target' => $text?->id ?? 0, 'name' => '__lp Farbe'],
    ['op' => 'add_field', 'ref' => 'norm', 'node' => '@m', 'target' => $text?->id ?? 0, 'name' => '__lp Norm'],
    ['op' => 'create_node', 'ref' => 'g', 'name' => '__lp ZIF-Sockel', 'parent' => '@m'],
    ['op' => 'set_setting', 'node' => '@g', 'attribute' => LivePresetReads::SWITCH, 'value' => '1'],
    ['op' => 'create_record', 'ref' => 'd', 'node' => '@g', 'record_type' => 'default', 'values' => ['@name' => 'ZIF socket', '@farbe' => 'grün', '@norm' => 'DIN']],
    ['op' => 'create_record', 'ref' => 'a', 'node' => '@g'],
    ['op' => 'create_record', 'ref' => 'b', 'node' => '@g', 'values' => ['@farbe' => 'schwarz']],
]]);

check('apply builds a group with the switch, a preset and two materials', is_array($built), $why($built));

if (! is_array($built)) {
    echo "\n$ok ok, $bad failed\n";
    exit(1);
}

$ref = $built['refs'];
// Rule 2 needs a read-only field: «Norm» is one (the column of the field, as the editor sets it).
$wpdb->update($wpdb->prefix . 'taxmod_relations', ['read_only' => 1], ['id' => $ref['norm']]);
LivePresetReads::forget();

echo "Rule 3: switch on\n";

$shown = $fresh()->records($ref['g']);
check('a material without values shows the group\'s preset', ($shown[$ref['a']][$ref['name']] ?? []) === ['ZIF socket'] && ($shown[$ref['a']][$ref['farbe']] ?? []) === ['grün'], wp_json_encode($shown[$ref['a']] ?? null));
check('an own value stays beside the preset', ($shown[$ref['b']][$ref['farbe']] ?? []) === ['schwarz'] && ($shown[$ref['b']][$ref['name']] ?? []) === ['ZIF socket'], wp_json_encode($shown[$ref['b']] ?? null));
check('nothing of the preset is stored at the material', $stored($ref['a'], $ref['name']) === 0 && $stored($ref['a'], $ref['farbe']) === 0);
$values = $fresh()->valuesOf([$ref['a'], $ref['b']]);
check('valuesOf shows the same as records', ($values[$ref['a']][$ref['name']] ?? []) === ['ZIF socket'] && ($values[$ref['b']][$ref['farbe']] ?? []) === ['schwarz'], wp_json_encode($values));

$answer = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_values', 'record' => $ref['a'], 'values' => [(string) $ref['farbe'] => 'grün']]]]);
check('a value equal to the preset is accepted and stores nothing', ! is_wp_error($answer) && $stored($ref['a'], $ref['farbe']) === 0, $why($answer));
$answer = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_values', 'record' => $ref['b'], 'values' => [(string) $ref['farbe'] => 'grün']]]]);
check('an own value set back to the preset\'s is no longer stored', ! is_wp_error($answer) && $stored($ref['b'], $ref['farbe']) === 0, $why($answer));
$apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_values', 'record' => $ref['b'], 'values' => [(string) $ref['farbe'] => 'schwarz']]]]);
$answer = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_values', 'record' => $ref['b'], 'values' => [(string) $ref['farbe'] => '']]]]);
$shown  = $fresh()->records($ref['g']);
check('clearing the own value takes the group value («Gruppenwert übernehmen»)', ! is_wp_error($answer) && ($shown[$ref['b']][$ref['farbe']] ?? []) === ['grün'], $why($answer));

$apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_values', 'record' => $ref['d'], 'values' => [(string) $ref['name'] => 'ZIF socket 2']]]]);
$shown = $fresh()->records($ref['g']);
check('a change of the preset shows at every material at once', ($shown[$ref['a']][$ref['name']] ?? []) === ['ZIF socket 2'] && ($shown[$ref['b']][$ref['name']] ?? []) === ['ZIF socket 2'], wp_json_encode($shown));

echo "Rule 2 and 4: switch off\n";

$apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'set_values', 'record' => $ref['b'], 'values' => [(string) $ref['norm'] => 'own norm']],
    ['op' => 'set_setting', 'node' => $ref['g'], 'attribute' => LivePresetReads::SWITCH, 'value' => '0'],
]]);
$shown = $fresh()->records($ref['g']);
check('switched off, an editable preset no longer lives', ($shown[$ref['a']][$ref['name']] ?? []) === [] && ($shown[$ref['a']][$ref['farbe']] ?? []) === [], wp_json_encode($shown[$ref['a']] ?? null));
check('a read-only preset lives regardless of the switch', ($shown[$ref['a']][$ref['norm']] ?? []) === ['DIN'], wp_json_encode($shown[$ref['a']] ?? null));
check('a read-only preset wins over a stray own value', ($shown[$ref['b']][$ref['norm']] ?? []) === ['DIN'], wp_json_encode($shown[$ref['b']] ?? null));
$made  = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'create_record', 'ref' => 'c', 'node' => $ref['g']]]]);
$c     = is_array($made) ? (int) $made['refs']['c'] : 0;
$shown = $fresh()->records($ref['g']);
check('switched off, a new material shows only what is stored at it (the copy of D-654, nothing living)', $c > 0 && ($shown[$c][$ref['name']] ?? []) === ($stored($c, $ref['name']) === 1 ? ['ZIF socket 2'] : []), $why($made));

echo "Reads (CD-7)\n";

$apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_setting', 'node' => $ref['g'], 'attribute' => LivePresetReads::SWITCH, 'value' => '1']]]);
$fresh()->valuesOf([$ref['a']]);
LivePresetReads::forget();
$before = $wpdb->num_queries;
(new ModelDoor())->valuesOf([$ref['a']]);
$forOne = $wpdb->num_queries - $before;
LivePresetReads::forget();
$before = $wpdb->num_queries;
(new ModelDoor())->valuesOf(array_values(array_filter([$ref['a'], $ref['b'], $c])));
$forThree = $wpdb->num_queries - $before;
check('three materials cost no more reads than one', $forThree <= $forOne, "one: $forOne, three: $forThree");

echo "Groups through write-data (make_group, dissolve_group)\n";

$data   = wp_get_ability('taxmod/write-data');
$made   = $data->execute(['dry_run' => false, 'changes' => [
    ['op' => 'make_group', 'ref' => 'h', 'parent' => $ref['m'], 'name' => '__lp DIP-Sockel', 'presets' => [(string) $ref['name'] => 'DIP socket']],
    ['op' => 'create_record', 'ref' => 'x', 'node' => '@h'],
]]);
$h      = is_array($made) ? (int) $made['refs']['h'] : 0;
$x      = is_array($made) ? (int) $made['refs']['x'] : 0;
$shown  = $fresh()->records($h);
check('make_group: a new node with the switch on and its preset, one act', $h > 0 && ($shown[$x][$ref['name']] ?? []) === ['DIP socket'], $why($made));
$answer = $data->execute(['dry_run' => false, 'changes' => [['op' => 'dissolve_group', 'node' => $h]]]);
check('dissolve_group is refused while the group holds records', is_wp_error($answer) && str_contains($why($answer), 'holds records'), $why($answer));
$answer = $data->execute(['dry_run' => false, 'changes' => [['op' => 'dissolve_group', 'node' => $ref['m']]]]);
check('dissolve_group is refused at a node that is no variant group', is_wp_error($answer) && str_contains($why($answer), 'no variant group'), $why($answer));
$answer = $data->execute(['dry_run' => false, 'changes' => [
    ['op' => 'move_record', 'record' => $x, 'node' => $ref['m']],
    ['op' => 'set_values', 'record' => $x, 'values' => [(string) $ref['name'] => 'DIP socket']],
    ['op' => 'dissolve_group', 'node' => $h],
]]);
$path   = $fresh()->pathsOf([$h])[$h] ?? [];
check('dissolve_group: emptied, the group goes to the trash, the record keeps the value', ! is_wp_error($answer) && ! in_array($ref['m'], $path, true) && $stored($x, $ref['name']) === 1, $why($answer));
$answer = $data->execute(['dry_run' => false, 'changes' => [['op' => 'create_node', 'parent' => $ref['m'], 'name' => '__lp no']]]);
check('write-data still refuses a plain create_node', is_wp_error($answer), $why($answer));

echo "The preset record for a module's editor (presetRecordOf)\n";
check('presetRecordOf finds the group\'s preset record', $fresh()->presetRecordOf($ref['g']) === (int) $ref['d']);
check('presetRecordOf without create gives 0 at a node without one', $fresh()->presetRecordOf($ref['m']) === 0);
$made = $fresh()->presetRecordOf($ref['m'], true);
check('presetRecordOf with create makes one, and finds it again', $made > 0 && $fresh()->presetRecordOf($ref['m']) === $made && $fresh()->userRecordsOf($ref['m']) === array_values(array_diff($fresh()->userRecordsOf($ref['m']), [$made])), (string) $made);

echo "\n$ok ok, $bad failed\n";
exit($bad === 0 ? 0 : 1);
