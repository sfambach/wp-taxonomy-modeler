<?php declare(strict_types=1);
/**
 * A field follows the node chosen in another field (D-1909, Polzahl aus der Bauform): the chosen node's `default` record holds the value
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
    ['op' => 'create_node', 'ref' => 'm', 'name' => '__cp Sockel', 'parent' => 402],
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

echo "Form (follower drawn anew, D-1551)\n";

// The follower's part of the record editor: its controls that would post a Polzahl, and its text.
$follower = static function (int $record, int $field) use ($fresh): array {
    $fresh();
    $html = (string) apply_filters(\Taxmod\WordPress\Plugin::RECORD_EDITOR_FILTER, '', $record, admin_url('admin.php?page=taxmod'), []);
    $doc  = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
    libxml_clear_errors();
    $part = $doc->getElementById('taxmod-follows-' . $field);

    if ($part === null) {
        return ['found' => false, 'follows' => '', 'writable' => 0, 'text' => '', 'values' => [], 'options' => []];
    }

    $writable = 0;
    $options  = [];
    $values   = [];

    foreach (['input', 'select', 'textarea'] as $tag) {
        foreach ($part->getElementsByTagName($tag) as $control) {
            $locked = false;

            for ($up = $control->parentNode; $up instanceof DOMElement; $up = $up->parentNode) {
                $locked = $locked || ($up->tagName === 'fieldset' && $up->hasAttribute('disabled'));
            }

            $values[] = $control->getAttribute('value');

            if (! $locked && $control->getAttribute('name') !== '' && $control->getAttribute('type') !== 'hidden' && ! $control->hasAttribute('readonly') && ! $control->hasAttribute('disabled')) {
                $writable++;
            }
        }
    }

    foreach ($part->getElementsByTagName('option') as $option) {
        $options[] = trim($option->textContent);
    }

    foreach ($part->getElementsByTagName('label') as $label) {
        $options[] = trim($label->textContent);
    }

    return ['found' => true, 'follows' => $part->getAttribute('data-taxmod-follows'), 'writable' => $writable, 'text' => trim($part->textContent), 'values' => $values, 'options' => $options];
};

$seen = $follower($ref['a'], $ref['polzahl']);
check('the record editor marks the Polzahl as following the Bauform', $seen['found'] && $seen['follows'] === (string) $ref['bauform'], wp_json_encode($seen));
check('fixed by DIP-18, it shows the value and offers nothing to type', $seen['writable'] === 0 && ($seen['text'] === '19' || in_array('19', $seen['values'], true)), wp_json_encode($seen));

LivePresetReads::chooseUnsaved([$ref['bauform'] => $ref['to220']]);
$seen = $follower($ref['a'], $ref['polzahl']);
check('TO-220 chosen on the screen, not saved: the Polzahl can be typed', $seen['writable'] > 0, wp_json_encode($seen));

LivePresetReads::chooseUnsaved([$ref['bauform'] => 0]);
$seen = $follower($ref['b'], $ref['polzahl']);
check('the Bauform emptied on the screen: the Polzahl is free', $seen['writable'] > 0, wp_json_encode($seen));
LivePresetReads::chooseUnsaved([]);
check('what was chosen on the screen was never stored', (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $wpdb->prefix . 'taxmod_relation_records WHERE node_record_id IN (%d, %d) AND relation_id = %d AND value_ref = %d', $ref['a'], $ref['b'], $ref['bauform'], $ref['to220'])) === 0);

// Several values: only those are offered.
$wide = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'widths', 'name' => '__cp Breiten', 'parent' => (int) get_option('taxmod_branch_constants_id'), 'class' => 'Choice'],
    ['op' => 'create_node', 'ref' => 'narrow', 'name' => '__cp schmal', 'parent' => '@widths', 'class' => 'Constant'],
    ['op' => 'create_node', 'ref' => 'broad', 'name' => '__cp breit', 'parent' => '@widths', 'class' => 'Constant'],
    ['op' => 'create_node', 'ref' => 'middle', 'name' => '__cp mittel', 'parent' => '@widths', 'class' => 'Constant'],
    ['op' => 'add_field', 'ref' => 'formwidths', 'node' => $ref['forms'], 'target' => '@widths', 'name' => '__cp Breiten der Bauform', 'kind' => 'aggregation', 'multiplicity' => '0..*'],
    ['op' => 'add_field', 'ref' => 'width', 'node' => $ref['m'], 'target' => '@widths', 'name' => '__cp Breite', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'set_setting', 'node' => '@widths', 'field' => '@width', 'attribute' => LivePresets::FOLLOWS, 'value' => (string) $ref['bauform']],
    // *The test branch draws node references with «reference»; a choice draws its options.*
    ['op' => 'set_setting', 'node' => '@widths', 'field' => '@width', 'attribute' => 'renderer', 'value' => 'choice'],
]]);
check('a list of widths, two of them at DIP-18', is_array($wide), $why($wide));

if (is_array($wide)) {
    $w      = $wide['refs'];
    $answer = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_values', 'record' => $ref['d18'], 'values' => [(string) $w['formwidths'] => ['values' => [(string) $w['narrow'], (string) $w['broad']]]]]]]);
    check('the widths stand at DIP-18', ! is_wp_error($answer), $why($answer));
    $seen    = $follower($ref['a'], $w['width']);
    $offered = implode(' | ', $seen['options']);
    check('the width offers only what DIP-18 allows', $seen['found'] && str_contains($offered, '__cp schmal') && str_contains($offered, '__cp breit') && ! str_contains($offered, '__cp mittel'), wp_json_encode($seen));

    // Earth r84 (1.9.35): one allowed width is fixed — shown, not offered, not posted; another is refused, naming the value.
    $one = $apply->execute(['dry_run' => false, 'changes' => [
        ['op' => 'create_record', 'ref' => 't', 'node' => $ref['to220'], 'record_type' => 'default', 'values' => [(string) $w['formwidths'] => ['values' => [(string) $w['middle']]]]],
        ['op' => 'create_record', 'ref' => 'c', 'node' => $ref['m'], 'values' => [(string) $ref['bauform'] => (string) $ref['to220']]],
    ]]);
    check('TO-220 allows one width only', is_array($one), $why($one));

    if (is_array($one)) {
        $seen = $follower((int) $one['refs']['c'], $w['width']);
        check('one allowed width is shown, not offered', $seen['found'] && $seen['writable'] === 0 && str_contains($seen['text'] . implode(' ', $seen['options']), '__cp mittel') && ! str_contains(implode(' ', $seen['options']), '__cp breit'), wp_json_encode($seen));
        $answer = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_values', 'record' => $one['refs']['c'], 'values' => [(string) $w['width'] => (string) $w['broad']]]]]);
        check('another width is refused, naming the one allowed', is_wp_error($answer) && str_contains($why($answer), '__cp mittel'), $why($answer));

        // The refusal on the module's page: in German, with the value, at the editor (Earth r84: only in the address, in English).
        switch_to_locale('de_DE');
        $words = sprintf(__('«%1$s» follows the chosen value of another field: only %2$s is possible here. Nothing was saved.', 'taxmod'), '__cp Breite', '«__cp mittel»');
        restore_previous_locale();
        $_GET['taxmod_message'] = rawurlencode($words);
        $_GET['taxmod_message'] = rawurldecode($_GET['taxmod_message']);
        $page = (string) apply_filters(\Taxmod\WordPress\Plugin::RECORD_EDITOR_FILTER, '', (int) $one['refs']['c'], admin_url('admin.php?page=taxmod'), []);
        unset($_GET['taxmod_message']);
        check('the refusal stands on the page, in German, naming the value', str_contains($words, 'Nichts wurde gespeichert') && str_contains($page, 'taxmod-toast-bad') && str_contains($page, '__cp mittel» möglich'), $words);
    }
}

echo "Unit value (the Polzahl of the live model is one)\n";

// The chosen node's value is its own part: shown, never typed into — a posted part key would change the Bauform for every material.
$door = new ModelDoor();
[$uvWert, $uvEinheit] = (new ReflectionMethod($door, 'unitValueFields'))->invoke($door);
$uv = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'pol', 'name' => '__cp polig', 'parent' => (int) get_option(\Taxmod\WordPress\Persistence\UnitScaffold::NODE_OPTION_PREFIX . 'base_units', 0), 'class' => 'Unit'],
    ['op' => 'create_node', 'ref' => 'pz', 'name' => '__cp Polzahl-Wert', 'parent' => \Taxmod\WordPress\Persistence\UnitScaffold::unitValueId(), 'class' => 'UnitValue'],
    ['op' => 'set_list', 'node' => '@pz', 'attribute' => 'erlaubte_einheiten', 'members' => ['@pol']],
    ['op' => 'add_field', 'ref' => 'fpz', 'node' => $ref['forms'], 'target' => '@pz', 'name' => '__cp Polzahl-Wert der Bauform', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'mpz', 'node' => $ref['m'], 'target' => '@pz', 'name' => '__cp Polzahl-Wert', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'set_setting', 'node' => '@pz', 'field' => '@mpz', 'attribute' => LivePresets::FOLLOWS, 'value' => (string) $ref['bauform']],
]]);
check('a unit-value Polzahl at the Bauform and at the material', is_array($uv), $why($uv));

if (is_array($uv)) {
    $u      = $uv['refs'];
    $answer = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_values', 'record' => $ref['d18'], 'values' => [(string) $u['fpz'] => ['neu' => [(string) $uvWert => '18', (string) $uvEinheit => (string) $u['pol']]]]]]]);
    check('DIP-18 holds 18 polig', ! is_wp_error($answer), $why($answer));
    $part = (int) ($fresh()->valuesOf([(int) $ref['d18']])[(int) $ref['d18']][(int) $u['fpz']][0] ?? 0);
    $seen = $follower($ref['a'], (int) $u['mpz']);
    check('the material shows 18 polig and offers nothing to type', $seen['found'] && $seen['writable'] === 0 && str_contains($seen['text'], '18'), wp_json_encode($seen));
    $html = (string) apply_filters(\Taxmod\WordPress\Plugin::RECORD_EDITOR_FILTER, '', $ref['a'], admin_url('admin.php?page=taxmod'), []);
    check('no control of the form names the Bauform\'s own part', $part > 0 && ! str_contains($html, '[' . $u['mpz'] . '][' . $part . ']'), "part $part");
}

echo "\n$ok ok, $bad failed\n";
exit($bad === 0 ? 0 : 1);
