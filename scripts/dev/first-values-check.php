<?php declare(strict_types=1);

/**
 * The first values of many records kept between requests (load time 22.12.: the Lager named its ~2700 materials on every list
 * page). The kept answer must always be the one {@see \Taxmod\WordPress\ModelDoor::valuesOf()} gives now — a «Bezeichnung» a
 * naming rule composes (D-888) from a referenced record and a length, a description a group presets (D-1794) — and it must be
 * made anew when the rule, the group's preset, the referenced record or the language changes.
 *
 *     php scripts/dev/first-values-check.php
 *
 * ⚠️ *One process in the bracket of `lib/no-write.php`: «the next request» is this one with its count of writes set back and
 * its memory of the file forgotten, as in shape-snapshots-check.*
 */

define('WP_ADMIN', true);
define('WP_USE_THEMES', false);

require (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress') . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Taxmod\Core\Model\Type\TextType;
use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Persistence\LivePresetReads;
use Taxmod\WordPress\Persistence\Query;
use Taxmod\WordPress\Persistence\ShapeSnapshots;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;

wp_set_current_user(1);

$failed = 0;
$say    = static function (bool $ok, string $what, string $detail = '') use (&$failed): void {
    printf("  %-4s %s%s\n", $ok ? 'ok' : 'FAIL', $what, $ok || $detail === '' ? '' : ' — ' . $detail);
    $failed += $ok ? 0 : 1;
};
$next = static function (): void {
    ShapeSnapshots::endOfRequest();
    (new ReflectionProperty(Query::class, 'modelWritten'))->setValue(null, 0);
    ShapeSnapshots::forgetRequest();
    LivePresetReads::forget();
    wp_cache_delete('alloptions', 'options');
};

$apply = wp_get_ability('taxmod/apply');
$text  = (int) ((new WpdbNodeRepository())->byImplementations([TextType::class])[TextType::class]->id ?? 0);
$root  = (int) (wp_get_ability('taxmod/read-tree')->execute(['depth' => 1])['root'] ?? 0);
$why   = static fn (mixed $a): string => is_wp_error($a) ? $a->get_error_message() : 'accepted';
$many  = ModelDoor::KEPT_FROM + 10;
$built = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'e', 'name' => '__fv Kabelenden', 'parent' => $root],
    ['op' => 'add_field', 'ref' => 'ename', 'node' => '@e', 'target' => $text, 'name' => '__fv Ende', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'set_list', 'node' => '@e', 'attribute' => 'summary_fields', 'members' => ['@ename']],
    ['op' => 'create_record', 'ref' => 'e1', 'node' => '@e', 'values' => ['@ename' => 'Stecker']],
    ['op' => 'create_node', 'ref' => 'm', 'name' => '__fv Kabel', 'parent' => $root],
    ['op' => 'add_field', 'ref' => 'name', 'node' => '@m', 'target' => $text, 'name' => '__fv Bezeichnung', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'about', 'node' => '@m', 'target' => $text, 'name' => '__fv Beschreibung', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'len', 'node' => '@m', 'target' => $text, 'name' => '__fv Länge', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'end', 'node' => '@m', 'target' => '@e', 'name' => '__fv Kabelende', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'create_node', 'ref' => 'g', 'name' => '__fv Kabelgruppe', 'parent' => '@m'],
    ['op' => 'set_list', 'node' => '@g', 'field' => '@name', 'attribute' => 'summary_fields', 'members' => ['@end', '@len']],
    ['op' => 'set_setting', 'node' => '@g', 'attribute' => LivePresetReads::SWITCH, 'value' => '1'],
    ['op' => 'create_record', 'ref' => 'd', 'node' => '@g', 'record_type' => 'default', 'values' => ['@about' => 'Vorbelegt']],
]]);
$say(is_array($built), 'a group whose «Bezeichnung» is composed of a referenced end and a length, with a preset description', $why($built));

if (! is_array($built)) {
    exit(1);
}

$ref     = $built['refs'];
$records = [];
$changes = [];

foreach (range(1, $many) as $n) {
    $changes[] = ['op' => 'create_record', 'ref' => 'r' . $n, 'node' => (string) $ref['g'], 'values' => [(string) $ref['len'] => $n . ' cm', (string) $ref['end'] => (string) $ref['e1']]];
}

$rows = $apply->execute(['dry_run' => false, 'changes' => $changes]);
$say(is_array($rows), "{$many} cables", $why($rows));
$records = array_values(array_map('intval', array_filter($rows['refs'] ?? [], static fn (string $k): bool => str_starts_with($k, 'r'), ARRAY_FILTER_USE_KEY)));
$fields  = [(int) $ref['name'], (int) $ref['about']];
$fresh   = static function () use ($records, $fields): array {
    $out = [];

    foreach ((new ModelDoor())->valuesOf($records) as $record => $values) {
        foreach ($fields as $field) {
            if (isset($values[$field][0])) {
                $out[(int) $record][$field] = (string) $values[$field][0];
            }
        }
    }

    ksort($out);

    return $out;
};
$kept = static function () use ($records, $fields): array {
    $out = ModelDoor::shared()->firstValuesOf($records, $fields);
    ksort($out);

    return $out;
};
$one = static fn (array $answer, int $field): string => (string) ($answer[$records[0]][$field] ?? '');

echo "== kept equals made anew ==\n";
$next();
$first = $kept();
$next();
$again = $kept();
$now   = $fresh();
$say(ShapeSnapshots::hits() > 0, 'the next request takes the names from the file', 'hits ' . ShapeSnapshots::hits());
$say($again === $now && $first === $now && count($now) === $many, 'and they are the ones valuesOf gives (' . count($now) . ' records)');
$say(str_contains($one($now, (int) $ref['name']), 'Stecker') && str_contains($one($now, (int) $ref['name']), '1 cm'), 'the name is the composed one: «' . $one($now, (int) $ref['name']) . '»');
$say($one($now, (int) $ref['about']) === 'Vorbelegt', 'the description is the group\'s preset: «' . $one($now, (int) $ref['about']) . '»');

$case = static function (string $what, callable $change, callable $expect) use ($next, $kept, $fresh, $say, $one, $ref): void {
    // A request that wrote keeps nothing; the two after it make the file and take from it.
    $next();
    $kept();
    $next();
    $kept();
    $warm = ShapeSnapshots::hits() > 0;
    $change();
    $next();
    $answer = $kept();
    $now    = $fresh();
    $say($warm && $answer === $now && $expect($now), $what . ': the next request has the fresh names («' . $one($answer, (int) $ref['name']) . '», «' . $one($answer, (int) $ref['about']) . '»)', 'warm ' . var_export($warm, true) . ', same ' . var_export($answer === $now, true));
};
$act = static function (array $change) use ($apply, $say, $why): void {
    $done = $apply->execute(['dry_run' => false, 'changes' => [$change]]);
    $say(is_array($done), '  the act ' . $change['op'] . ' ran', $why($done));
};

echo "== what makes them anew ==\n";
$case('the naming rule changes (length only)', static fn () => $act(['op' => 'set_list', 'node' => (string) $ref['g'], 'field' => (string) $ref['name'], 'attribute' => 'summary_fields', 'members' => [(string) $ref['len']]]),
    static fn (array $now): bool => ! str_contains($one($now, (int) $ref['name']), 'Stecker'));
$act(['op' => 'set_list', 'node' => (string) $ref['g'], 'field' => (string) $ref['name'], 'attribute' => 'summary_fields', 'members' => [(string) $ref['end'], (string) $ref['len']]]);
$case('the group\'s preset changes', static fn () => $act(['op' => 'set_values', 'record' => (string) $ref['d'], 'values' => [(string) $ref['about'] => 'Neu vorbelegt']]),
    static fn (array $now): bool => $one($now, (int) $ref['about']) === 'Neu vorbelegt');
$case('the referenced record changes', static fn () => $act(['op' => 'set_values', 'record' => (string) $ref['e1'], 'values' => [(string) $ref['ename'] => 'Buchse']]),
    static fn (array $now): bool => str_contains($one($now, (int) $ref['name']), 'Buchse'));

echo "== another language ==\n";
$kept();
$next();
switch_to_locale('en_US');
$answer = $kept();
$say(ShapeSnapshots::hits() === 0 && $answer === $fresh(), 'English takes nothing from the German file and reads the fresh names', 'hits ' . ShapeSnapshots::hits());
restore_previous_locale();

echo "== the quantities' parts (unit values) ==\n";
[$zahl, $einheit] = (new ModelDoor())->unitValueFields();
$units = (int) get_option(\Taxmod\WordPress\Persistence\UnitScaffold::NODE_OPTION_PREFIX . 'base_units', 0);
$geld  = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'eur', 'name' => '__fv Euro', 'parent' => $units, 'class' => 'Unit'],
    ['op' => 'create_node', 'ref' => 'wert', 'name' => '__fv Wert', 'parent' => \Taxmod\WordPress\Persistence\UnitScaffold::unitValueId(), 'class' => 'UnitValue'],
    ['op' => 'set_list', 'node' => '@wert', 'attribute' => 'erlaubte_einheiten', 'members' => ['@eur']],
    ['op' => 'add_field', 'ref' => 'preis', 'node' => (string) $ref['m'], 'target' => '@wert', 'name' => '__fv Preis', 'kind' => 'composition'],
]]);
$say(is_array($geld), 'a price as unit value at the cables', $why($geld));
$preis   = (int) ($geld['refs']['preis'] ?? 0);
$eur     = (string) ($geld['refs']['eur'] ?? '');
$changes = [];

foreach ($records as $n => $record) {
    $changes[] = ['op' => 'set_values', 'record' => (string) $record, 'values' => [(string) $preis => ['0' => [(string) $zahl => (string) ($n + 1) . ',5', (string) $einheit => $eur]]]];
}

$say(is_array($priced = $apply->execute(['dry_run' => false, 'changes' => $changes])), count($records) . ' prices', $why($priced));
$partsOf = static function () use ($records, $preis): array {
    $out = [];

    foreach ((new ModelDoor())->valuesOf($records) as $values) {
        $out[] = (int) ($values[$preis][0] ?? 0);
    }

    return array_values(array_filter($out));
};
$parts = $partsOf();
$held  = static fn (): array => (new ModelDoor())->unitValueParts($parts);
$next();
$held();
$next();
$kept = $held();
$say(ShapeSnapshots::hits() > 0 && count($kept) === count($records), 'the next request takes the ' . count($kept) . ' parts from the file', 'hits ' . ShapeSnapshots::hits());
update_option(ShapeSnapshots::SWITCH, '0');
$next();
$anew = $held();
update_option(ShapeSnapshots::SWITCH, '1');
$say($kept === $anew && ($kept[$parts[0]]['number'] ?? '') === '1.5', 'and they are the ones read anew (first: ' . ($kept[$parts[0]]['number'] ?? '?') . ')');
$next();
$held();
$apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_values', 'record' => (string) $records[0], 'values' => [(string) $preis => ['0' => [(string) $zahl => '99', (string) $einheit => $eur]]]]]]);
$next();
$after = $held();
$say(($after[$parts[0]]['number'] ?? '') === '99', 'a price changed: the next request reads the new number (' . ($after[$parts[0]]['number'] ?? '?') . ')');

echo "== a few records are not kept ==\n";
// The presets under those records are kept on their own (LivePresetReads): the plain read of the same three is the measure.
$next();
ModelDoor::shared()->valuesOf(array_slice($records, 0, 3));
$next();
ModelDoor::shared()->valuesOf(array_slice($records, 0, 3));
$plain = ShapeSnapshots::hits();
$say($plain > 0, 'the live presets under them come from the file (preset rows kept)');
$next();
ModelDoor::shared()->firstValuesOf(array_slice($records, 0, 3), $fields);
$next();
ModelDoor::shared()->firstValuesOf(array_slice($records, 0, 3), $fields);
$say(ShapeSnapshots::hits() === $plain, 'three records are read as before, nothing kept for them');

echo $failed === 0 ? "first-values-check: all green\n" : "first-values-check: {$failed} FAILED\n";
exit($failed === 0 ? 0 : 1);
