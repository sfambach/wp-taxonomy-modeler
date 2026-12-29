<?php declare(strict_types=1);

/**
 * The duplicate check before a record is made answers from the live model, through one rule for the MCP and for a module
 * (Idealbild W1-06, item 4): the same identifier whatever its spelling, a similar name, only under the root, never the trash.
 *
 * ```mermaid
 * flowchart LR
 *   S["setup: node + child, identifier and name field, records; one record trashed"] --> A["taxmod/similar-records"]
 *   A --> I["same identifier → reason identifier, first"]
 *   A --> N["similar name → reason name"]
 *   A --> O["outside the root, in the trash, excluded → absent"]
 *   S --> D["ModelDoor and the filter give the same list"]
 *   S --> Q["statements do not grow with the records (CD-7)"]
 * ```
 *
 *     php scripts/dev/similar-records-check.php
 */

define('WP_USE_THEMES', false);

require (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress') . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Taxmod\Core\Model\Branch;
use Taxmod\Core\Model\Type\TextType;
use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Plugin;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;

wp_set_current_user(1);

$failed = 0;

$say = static function (bool $ok, string $what, string $detail = '') use (&$failed): void {
    printf("  %-4s %s%s\n", $ok ? 'ok' : 'FAIL', $what, $ok || $detail === '' ? '' : ' — ' . $detail);

    if (! $ok) {
        ++$failed;
    }
};

$similar = wp_get_ability('taxmod/similar-records');

$say($similar !== null, 'similar-records is registered');

if ($similar === null) {
    exit(1);
}

$say(($similar->get_meta_item('annotations')['readonly'] ?? null) === true, 'it only reads');

$r      = new ReflectionClass(Plugin::class);
$plugin = $r->newInstanceWithoutConstructor();
$r->getProperty('file')->setValue($plugin, dirname(__DIR__, 2) . '/wp-taxonomy-modeler.php');

$fw   = (new ReflectionMethod($plugin, 'frameworkNodes'))->invoke($plugin);
$text = (new WpdbNodeRepository())->byImplementations([TextType::class])[TextType::class] ?? null;

if ($text === null) {
    echo "  FAIL no text type in this model\n";
    exit(1);
}

$apply = static function (array $changes): array {
    $antwort = wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => $changes]);

    if (is_wp_error($antwort)) {
        echo '  FAIL setup refused: ' . $antwort->get_error_message() . "\n";
        exit(1);
    }

    return $antwort['refs'];
};

$refs = $apply([
    ['op' => 'create_node', 'ref' => 'n', 'name' => '__sr Teil', 'parent' => $fw->rootOf(Branch::Model)->id],
    ['op' => 'create_node', 'ref' => 'k', 'name' => '__sr Unterteil', 'parent' => '@n'],
    ['op' => 'create_node', 'ref' => 'o', 'name' => '__sr Anderswo', 'parent' => $fw->rootOf(Branch::Model)->id],
    ['op' => 'add_field', 'ref' => 'id', 'node' => '@n', 'target' => $text->id, 'name' => '__sr Kennung'],
    ['op' => 'add_field', 'ref' => 'nm', 'node' => '@n', 'target' => $text->id, 'name' => '__sr Name'],
    ['op' => 'add_field', 'ref' => 'oid', 'node' => '@o', 'target' => $text->id, 'name' => '__sr Kennung'],
    ['op' => 'create_record', 'ref' => 'a', 'node' => '@n', 'values' => ['@id' => 'LM317T', '@nm' => 'Spannungsregler LM317']],
    ['op' => 'create_record', 'ref' => 'b', 'node' => '@k', 'values' => ['@id' => 'NE555P', '@nm' => 'Größenlehre Stahl']],
    ['op' => 'create_record', 'ref' => 'c', 'node' => '@n', 'values' => ['@nm' => 'Kabelbinder']],
    ['op' => 'create_record', 'ref' => 'x', 'node' => '@o', 'values' => ['@oid' => 'LM317T']],
    ['op' => 'create_record', 'ref' => 't', 'node' => '@n', 'values' => ['@id' => 'LM-317T', '@nm' => 'Im Papierkorb']],
]);
// *A node in the trash keeps its records — the check must not offer them.*
$trashed = $apply([
    ['op' => 'create_node', 'ref' => 'tn', 'name' => '__sr Weg', 'parent' => (int) $refs['n']],
    ['op' => 'create_record', 'ref' => 'tr', 'node' => '@tn', 'values' => [(string) $refs['id'] => 'LM.317T']],
]);
$apply([['op' => 'trash_node', 'node' => (int) $trashed['tn']]]);

$ask = static fn (array $input): array|WP_Error => $similar->execute($input + ['root' => (int) $refs['n'], 'identifier_fields' => [(int) $refs['id']], 'name_fields' => [(int) $refs['nm']]]);

echo "== taxmod/similar-records ==\n";

$gleich = $ask(['values' => [(string) $refs['id'] => ' lm 317-t. ']]);
$ids    = is_array($gleich) ? array_column($gleich['matches'], 'record') : [];
$say(is_array($gleich) && ($gleich['matches'][0]['record'] ?? 0) === (int) $refs['a'] && ($gleich['matches'][0]['reason'] ?? '') === 'identifier', 'the same identifier in another spelling comes first, reason identifier', is_wp_error($gleich) ? $gleich->get_error_message() : wp_json_encode($gleich));
$say(is_array($gleich) && ($gleich['matches'][0]['title'] ?? '') === 'Spannungsregler LM317' && ($gleich['matches'][0]['value'] ?? '') === 'LM317T' && ($gleich['matches'][0]['field'] ?? 0) === (int) $refs['id'], 'it names title, field and the stored value');
$say(! in_array((int) $refs['x'], $ids, true), 'a record outside the root is not offered');

// *A removed record is gone, and the check must not offer it.*
$papierkorb = wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => [['op' => 'remove_record', 'record' => (int) $refs['t']]]]);
$say(! is_wp_error($papierkorb), 'setup: the second LM317T record is removed', is_wp_error($papierkorb) ? $papierkorb->get_error_message() : '');
$weg = $ask(['values' => [(string) $refs['id'] => 'LM317T']]);
$say(is_array($weg) && array_column($weg['matches'], 'record') === [(int) $refs['a']], 'neither a removed record nor one in a trashed node is offered', wp_json_encode($weg));

$unten = $ask(['values' => [(string) $refs['nm'] => 'Groessenlehre, Stahl']]);
$say(is_array($unten) && ($unten['matches'][0]['record'] ?? 0) === (int) $refs['b'] && ($unten['matches'][0]['reason'] ?? '') === 'name' && ($unten['matches'][0]['node'] ?? 0) === (int) $refs['k'], 'a name folded alike is found in a child node, reason name', wp_json_encode($unten));

$ohne = $ask(['values' => [(string) $refs['id'] => 'LM317T'], 'exclude' => [(int) $refs['a']]]);
$say(is_array($ohne) && $ohne['count'] === 0, 'exclude leaves the record being edited out', wp_json_encode($ohne));

$fremd = $ask(['values' => [(string) $refs['nm'] => 'Kondensator 100nF']]);
$say(is_array($fremd) && $fremd['count'] === 0, 'an unlike name finds nothing', wp_json_encode($fremd));

$keine = $similar->execute(['root' => (int) $refs['n'], 'values' => []]);
$say(is_wp_error($keine), 'without identifier or name fields it refuses');

echo "\n== one rule for the module ==\n";

$tuer = ModelDoor::shared()->similarRecords((int) $refs['n'], [(int) $refs['id'] => 'lm317t'], [(int) $refs['id']], [(int) $refs['nm']]);
$say(array_column($tuer, 'record') === [(int) $refs['a']], 'ModelDoor::similarRecords answers the ability\'s list', wp_json_encode($tuer));

$filter = apply_filters(Plugin::SIMILAR_RECORDS_FILTER, [], (int) $refs['n'], [(int) $refs['nm'] => 'Kabelbinder'], [], [(int) $refs['nm']]);
$say(is_array($filter) && array_column($filter, 'record') === [(int) $refs['c']], 'the filter answers the same rule', is_wp_error($filter) ? $filter->get_error_message() : wp_json_encode($filter));

$abgelehnt = apply_filters(Plugin::SIMILAR_RECORDS_FILTER, [], (int) $refs['n'], ['1' => 'x'], [], []);
$say(is_wp_error($abgelehnt), 'a refusal reaches the module as WP_Error, not as «no duplicate»');

echo "\n== CD-7: statements do not grow with the records ==\n";

global $wpdb;

$messen = static function () use ($ask, $refs, $wpdb): int {
    $vorher = $wpdb->num_queries;
    $ask(['values' => [(string) $refs['id'] => 'ZZZ999', (string) $refs['nm'] => 'Nichts dergleichen']]);

    return $wpdb->num_queries - $vorher;
};

$wenige = $messen();
$apply(array_map(static fn (int $i): array => ['op' => 'create_record', 'node' => (int) $refs['k'], 'values' => [(string) $refs['id'] => 'P' . $i, (string) $refs['nm'] => 'Teil ' . $i]], range(1, 15)));
$viele = $messen();
$say($viele === $wenige, 'the same number of statements with 15 records more', "$wenige before, $viele after");

echo $failed === 0 ? "\nAll good.\n" : "\n$failed FAILED\n";

exit($failed === 0 ? 0 : 1);
