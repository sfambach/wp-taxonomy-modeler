<?php declare(strict_types=1);
/**
 * A field of plain numbers becomes a unit value and keeps every number (D-1656).
 *
 *     php scripts/dev/convert-unit-value-check.php [path/to/wordpress]
 *
 * ⚠️ *Measured at the result: each number stands as a part with the same number and the unit named for its record, the others with
 * the default unit; the field points at the element as a composition; dry_run writes nothing; undo_act brings back the plain
 * numbers; a field holding parts already is refused.*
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
use Taxmod\Core\Model\Type\DecimalType;
use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Persistence\UnitScaffold;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;
use Taxmod\WordPress\Persistence\WpdbRelationRepository;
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

$plugin  = (new ReflectionClass(Plugin::class))->newInstanceWithoutConstructor();
(new ReflectionProperty($plugin, 'file'))->setValue($plugin, dirname(__DIR__, 2) . '/wp-taxonomy-modeler.php');
$model   = (new ReflectionMethod($plugin, 'frameworkNodes'))->invoke($plugin)->rootOf(Branch::Model);
$decimal = (new WpdbNodeRepository())->byImplementations([DecimalType::class])[DecimalType::class] ?? null;
$door    = new ModelDoor();
$apply   = wp_get_ability('taxmod/apply');
[$wert, $einheit] = $door->unitValueFields();
$units   = (int) get_option(UnitScaffold::NODE_OPTION_PREFIX . 'base_units', 0);

$built = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'st', 'name' => '__cu Stück', 'parent' => $units, 'class' => 'Unit'],
    ['op' => 'create_node', 'ref' => 'm', 'name' => '__cu Meter', 'parent' => $units, 'class' => 'Unit'],
    ['op' => 'create_node', 'ref' => 'el', 'name' => '__cu Menge', 'parent' => UnitScaffold::unitValueId(), 'class' => 'UnitValue'],
    ['op' => 'set_list', 'node' => '@el', 'attribute' => 'erlaubte_einheiten', 'members' => ['@st', '@m']],
    ['op' => 'create_node', 'ref' => 'n', 'name' => '__cu Position', 'parent' => $model->id],
    ['op' => 'add_field', 'ref' => 'f', 'node' => '@n', 'target' => $decimal?->id ?? 0, 'name' => '__cu Menge'],
    ['op' => 'create_record', 'ref' => 'a', 'node' => '@n', 'values' => ['@f' => '5']],
    ['op' => 'create_record', 'ref' => 'b', 'node' => '@n', 'values' => ['@f' => '-2.5']],
    ['op' => 'create_record', 'ref' => 'c', 'node' => '@n'],
]]);

check('the test model is built', is_array($built), is_wp_error($built) ? $built->get_error_message() : '');

if (! is_array($built)) {
    exit(1);
}

$r = $built['refs'];
[$node, $field, $element, $a, $b, $c] = [(int) $r['n'], (int) $r['f'], (int) $r['el'], (int) $r['a'], (int) $r['b'], (int) $r['c']];
$convert = ['op' => 'convert_to_unit_value', 'node' => $node, 'field' => $field, 'target' => $element, 'unit' => (int) $r['st'], 'units' => [(string) $b => (int) $r['m']]];
$plain   = static fn (): array => array_map(static fn (array $values): array => $values[$field] ?? [], $door->valuesOf([$a, $b, $c]));

echo "\n== 1. dry_run ==\n";
$before = $plain();
$dry    = $apply->execute(['dry_run' => false, 'changes' => [$convert], 'dry_run' => true]);
check('dry_run fits', is_array($dry) && ! empty($dry['fits']), json_encode($dry));
check('and writes nothing', $plain() === $before && (new WpdbRelationRepository())->byId($field)?->toNodeId === $decimal?->id, json_encode($plain()));

echo "\n== 2. Convert ==\n";
global $wpdb;
$statements = $wpdb->num_queries;
$done = $apply->execute(['dry_run' => false, 'changes' => [$convert]]);
$statements = $wpdb->num_queries - $statements;
// Measured 03.12.: 97 statements a number while every put woke the follow-up — live 4 950 numbers ran past 60 s. Now about 17.
check('the conversion writes its parts without a follow-up per value (statements for 2 numbers)', $statements < 100, (string) $statements);
check('the conversion is one act', is_array($done) && (int) ($done['act'] ?? 0) > 0, is_wp_error($done) ? $done->get_error_message() : json_encode($done));
$relation = (new WpdbRelationRepository())->byId($field);
check('the field points at the element as a composition', $relation?->toNodeId === $element && $relation->kind->value === 'composition', json_encode([$relation?->toNodeId, $relation?->kind->value]));
check('it is an amount field now', $door->amountFields([$field]) === [$field]);
$amounts = $door->amountsOf([$a, $b, $c], [$field]);
check('5 stays 5, −2.5 stays −2.5, empty stays empty', ($amounts[$a][$field] ?? null) === 5.0 && ($amounts[$b][$field] ?? null) === -2.5 && ! isset($amounts[$c]), json_encode($amounts));
$partOf = static fn (int $record): array => $door->valuesOf([(int) ($door->valuesOf([$record])[$record][$field][0] ?? 0)]) ;
$partA  = array_values($partOf($a))[0] ?? [];
$partB  = array_values($partOf($b))[0] ?? [];
check('the default unit where none is named', (string) ($partA[$einheit][0] ?? '') === (string) $r['st'], json_encode($partA));
check('the named unit for its record', (string) ($partB[$einheit][0] ?? '') === (string) $r['m'], json_encode($partB));

$partIds = [(int) ($door->valuesOf([$a])[$a][$field][0] ?? 0), (int) ($door->valuesOf([$b])[$b][$field][0] ?? 0)];
$held    = $door->unitValueParts($partIds);
check('unitValueParts names number and unit of each part', ($held[$partIds[0]]['number'] ?? '') === '5'
    && ($held[$partIds[1]]['unit'] ?? 0) === (int) $r['m'] && ($held[$partIds[1]]['number'] ?? '') === '-2.5', json_encode($held));

echo "\n== 3. Refused ==\n";
$again = $apply->execute(['dry_run' => false, 'changes' => [$convert]]);
check('a field holding parts is not converted again', is_wp_error($again));

echo "\n== 4. Undo ==\n";
$undone = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'undo_act', 'act' => (int) $done['act']]]]);
check('undo_act takes it back', is_array($undone), is_wp_error($undone) ? $undone->get_error_message() : '');
check('undo brings back the plain numbers', $plain() === $before, json_encode([$plain(), $before]));
check('and the field points at the number again', (new WpdbRelationRepository())->byId($field)?->toNodeId === $decimal?->id);

echo $bad === 0 ? "\nAll checks passed.\n" : "\n$bad check(s) FAILED.\n";
exit($bad === 0 ? 0 : 1);
