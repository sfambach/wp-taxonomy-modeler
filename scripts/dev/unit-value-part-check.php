<?php declare(strict_types=1);
/**
 * A unit value written through `set_values` at a lot: a missing part is created, a held part is updated, both undone by
 * `undo_act` — and a calculated unit value is refused by name ([D-1022](../../docs/NewConcept/90-decision-log.md),
 * [D-1627](../../docs/NewConcept/90-decision-log.md)).
 *
 *     php scripts/dev/unit-value-part-check.php [path/to/wordpress]
 *
 * ```mermaid
 * flowchart LR
 *   W["set_values «Wert je Stück» (gerechnet)"] --> R["abgewiesen, nichts geschrieben"]
 *   E["set_values «Wert eingegeben» ohne Teil"] --> N["Teil angelegt → «Wert je Stück» gerechnet"]
 *   E2["… mit Teil"] --> A["derselbe Teil aktualisiert"]
 *   U["undo_act"] --> V["wie vorher"]
 * ```
 *
 * ⚠️ *Anlass 03.12.: die Set-Stückpreise (Loscrew, YIXISI) schrieben «Wert je Stück» am Posten. Das Feld ist gerechnet; der Wert
 * verschwand beim Nachrechnen still oder brach mit «There is no record …» ab. Präfix `__up`.*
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
use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Persistence\UnitScaffold;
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
$model  = (new ReflectionMethod($plugin, 'frameworkNodes'))->invoke($plugin)->rootOf(Branch::Model);
$door   = new ModelDoor();
$apply  = wp_get_ability('taxmod/apply');
[$zahl, $einheit] = $door->unitValueFields();
$units  = (int) get_option(UnitScaffold::NODE_OPTION_PREFIX . 'base_units', 0);

$built = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'eur', 'name' => '__up Euro', 'parent' => $units, 'class' => 'Unit'],
    ['op' => 'create_node', 'ref' => 'ep', 'name' => '__up Einstandspreis', 'parent' => UnitScaffold::unitValueId(), 'class' => 'UnitValue'],
    ['op' => 'create_node', 'ref' => 'wjs', 'name' => '__up Wert je Stück', 'parent' => UnitScaffold::unitValueId(), 'class' => 'UnitValue'],
    ['op' => 'create_node', 'ref' => 'we', 'name' => '__up Wert eingegeben', 'parent' => UnitScaffold::unitValueId(), 'class' => 'UnitValue'],
    ['op' => 'set_list', 'node' => '@ep', 'attribute' => 'erlaubte_einheiten', 'members' => ['@eur']],
    ['op' => 'set_list', 'node' => '@wjs', 'attribute' => 'erlaubte_einheiten', 'members' => ['@eur']],
    ['op' => 'set_list', 'node' => '@we', 'attribute' => 'erlaubte_einheiten', 'members' => ['@eur']],
    ['op' => 'create_node', 'ref' => 'kauf', 'name' => '__up Kauf', 'parent' => $model->id],
    ['op' => 'add_field', 'ref' => 'fep', 'node' => '@kauf', 'target' => '@ep', 'name' => '__up Einstandspreis', 'kind' => 'composition'],
    ['op' => 'create_node', 'ref' => 'posten', 'name' => '__up Posten', 'parent' => $model->id],
    ['op' => 'add_field', 'ref' => 'fk', 'node' => '@posten', 'target' => '@kauf', 'name' => '__up Kauf', 'kind' => 'aggregation'],
    ['op' => 'add_field', 'ref' => 'fwjs', 'node' => '@posten', 'target' => '@wjs', 'name' => '__up Wert je Stück', 'kind' => 'composition'],
    ['op' => 'add_field', 'ref' => 'fwe', 'node' => '@posten', 'target' => '@we', 'name' => '__up Wert eingegeben', 'kind' => 'composition'],
    ['op' => 'create_record', 'ref' => 'a', 'node' => '@posten'],
    ['op' => 'create_record', 'ref' => 'b', 'node' => '@posten'],
]]);

check('the test model is built', is_array($built), is_wp_error($built) ? $built->get_error_message() : '');

if (! is_array($built)) {
    exit(1);
}

$r = $built['refs'];
[$a, $b, $wjs, $we, $eur] = [(int) $r['a'], (int) $r['b'], (int) $r['fwjs'], (int) $r['fwe'], (string) $r['eur']];

$steps = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_addons', 'node' => (int) $r['wjs'], 'field' => $wjs, 'addons' => [
    ['name' => 'calculate', 'fields' => ['operation' => 'plus', 'field' => (string) $r['fep'], 'via' => (string) $r['fk']]],
    ['name' => 'calculate', 'fields' => ['operation' => 'otherwise', 'field' => (string) $we]],
]]]]);
check('«Wert je Stück» is calculated: Einstandspreis over Kauf, otherwise Wert eingegeben', is_array($steps), is_wp_error($steps) ? $steps->get_error_message() : '');

// *The lots start without a part in «Wert eingegeben» — the case of the sets: a created record may hold an empty one, take it out.*
foreach ([$a, $b] as $lot) {
    $held = (int) ($door->valuesOf([$lot])[$lot][$we][0] ?? 0);

    if ($held > 0) {
        $apply->execute(['dry_run' => false, 'changes' => [['op' => 'remove_record', 'record' => $held]]]);
    }
}

$partOf  = static fn (int $lot, int $field): int => (int) ($door->valuesOf([$lot])[$lot][$field][0] ?? 0);
$amount  = static fn (int $lot, int $field): ?float => $door->amountsOf([$lot], [$field])[$lot][$field] ?? null;
$value   = static fn (string $number): array => ['0' => [(string) $zahl => $number, (string) $einheit => $eur]];
$set     = static fn (int $lot, int $field, mixed $values): mixed => $apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_values', 'record' => $lot, 'values' => [(string) $field => $values]]]]);

check('lot a holds no part in «Wert eingegeben»', $partOf($a, $we) === 0, (string) $partOf($a, $we));

echo "\n== 1. The calculated field is refused ==\n";
$before  = $door->valuesOf([$a]);
$refused = $set($a, $wjs, $value('0,0261'));
check('set_values on «Wert je Stück» is refused', is_wp_error($refused));
check('naming the field and that it is calculated', is_wp_error($refused) && str_contains($refused->get_error_message(), '__up Wert je Stück') && str_contains($refused->get_error_message(), 'calculated'), is_wp_error($refused) ? $refused->get_error_message() : json_encode($refused));
check('and nothing is written', $door->valuesOf([$a]) === $before, json_encode([$before, $door->valuesOf([$a])]));
check('a plain number there is refused the same way', is_wp_error($plain = $set($a, $wjs, '0,0261')) && str_contains($plain->get_error_message(), 'calculated'), is_wp_error($plain) ? $plain->get_error_message() : '');

echo "\n== 2. A missing part is created ==\n";
$created = $set($a, $we, $value('0,0444'));
$part    = $partOf($a, $we);
check('set_values with part key "0" on a lot without a part', is_array($created) && (int) ($created['act'] ?? 0) > 0, is_wp_error($created) ? $created->get_error_message() : json_encode($created));
check('creates the part', $part > 0);
check('«Wert eingegeben» is 0.0444', $amount($a, $we) === 0.0444, json_encode($amount($a, $we)));
check('«Wert je Stück» is calculated from it', $amount($a, $wjs) === 0.0444, json_encode($amount($a, $wjs)));

$neu = $set($b, $we, ['neu' => [(string) $zahl => '0,0261', (string) $einheit => $eur]]);
check('a non-numeric part key creates it as well', is_array($neu) && $partOf($b, $we) > 0 && $amount($b, $we) === 0.0261, is_wp_error($neu) ? $neu->get_error_message() : json_encode($amount($b, $we)));

echo "\n== 3. A held part is updated ==\n";
$updated = $set($a, $we, $value('0,05'));
check('set_values with part key "0" again', is_array($updated) && (int) ($updated['act'] ?? 0) > 0, is_wp_error($updated) ? $updated->get_error_message() : json_encode($updated));
check('writes into the same part', $partOf($a, $we) === $part, $partOf($a, $we) . ' ≠ ' . $part);
check('«Wert eingegeben» is 0.05 and «Wert je Stück» follows', $amount($a, $we) === 0.05 && $amount($a, $wjs) === 0.05, json_encode([$amount($a, $we), $amount($a, $wjs)]));

echo "\n== 4. Undo ==\n";
$undo = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'undo_act', 'act' => (int) $updated['act']]]]);
check('undo_act of the update', is_array($undo), is_wp_error($undo) ? $undo->get_error_message() : '');
check('brings back 0.0444 in both', $amount($a, $we) === 0.0444 && $amount($a, $wjs) === 0.0444, json_encode([$amount($a, $we), $amount($a, $wjs)]));

$undo = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'undo_act', 'act' => (int) $created['act']]]]);
check('undo_act of the creation', is_array($undo), is_wp_error($undo) ? $undo->get_error_message() : '');
check('leaves the lot without a part and without a calculated value', $partOf($a, $we) === 0 && $amount($a, $wjs) === null, json_encode([$partOf($a, $we), $amount($a, $wjs)]));

echo $bad === 0 ? "\nAll checks passed.\n" : "\n$bad check(s) FAILED.\n";
exit($bad === 0 ? 0 : 1);
