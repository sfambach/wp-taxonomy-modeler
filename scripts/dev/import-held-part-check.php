<?php declare(strict_types=1);
/**
 * An amount the import writes lands in the part the record already holds, and in a new one where it holds none — never refused
 * with «already holds part» because the field was missing from the configured required parts (CD-10).
 *
 *     php scripts/dev/import-held-part-check.php [path/to/wordpress]
 *
 * ⚠️ *Prüftor 04.12.: the import wrote «Versandkosten» of a sale (not in sale_required_parts) with key «neu»; the sale already held
 * the part with its unit, and the write was refused. Key «0» is the held part, else a new one (unit-value-part-check §2).*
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

use Taxmod\Core\Import\ChangeListBuilder;
use Taxmod\Core\Import\ExistingOrder;
use Taxmod\Core\Import\OrderProposal;
use Taxmod\Core\Import\ProposalKind;
use Taxmod\Core\Import\TargetModel;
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
    ['op' => 'create_node', 'ref' => 'eur', 'name' => '__ih Euro', 'parent' => $units, 'class' => 'Unit'],
    ['op' => 'create_node', 'ref' => 'vk', 'name' => '__ih Versandkosten', 'parent' => UnitScaffold::unitValueId(), 'class' => 'UnitValue'],
    ['op' => 'set_list', 'node' => '@vk', 'attribute' => 'erlaubte_einheiten', 'members' => ['@eur']],
    ['op' => 'create_node', 'ref' => 'pflicht', 'name' => '__ih Verkauf', 'parent' => $model->id],
    ['op' => 'add_field', 'ref' => 'fp', 'node' => '@pflicht', 'target' => '@vk', 'name' => '__ih Versandkosten', 'kind' => 'composition', 'multiplicity' => '1..1'],
    ['op' => 'create_node', 'ref' => 'frei', 'name' => '__ih Bestellung', 'parent' => $model->id],
    ['op' => 'add_field', 'ref' => 'ff', 'node' => '@frei', 'target' => '@vk', 'name' => '__ih Versandkosten', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'create_record', 'ref' => 'a', 'node' => '@pflicht'],
    ['op' => 'create_record', 'ref' => 'b', 'node' => '@frei'],
]]);

check('the test model is built', is_array($built), is_wp_error($built) ? $built->get_error_message() : '');

if (! is_array($built)) {
    exit(1);
}

$r = $built['refs'];
[$a, $b, $fp, $ff, $eur] = [(int) $r['a'], (int) $r['b'], (int) $r['fp'], (int) $r['ff'], (int) $r['eur']];
$partOf = static fn (int $record, int $field): int => (int) ($door->valuesOf([$record])[$record][$field] ?? [0])[0];
$amount = static fn (int $record, int $field): ?float => $door->amountsOf([$record], [$field])[$record][$field] ?? null;

// *The sale holds its part with the unit only — no amount yet, so the comparison reads nothing there (as live: the preset unit).*
$apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_values', 'record' => $a, 'values' => [(string) $fp => ['0' => [(string) $einheit => (string) $eur]]]]]]);
$held = $partOf($a, $fp);
check('the sale holds its part with a unit and no amount', $held > 0 && $amount($a, $fp) === null, json_encode($door->valuesOf([$a])));
check('the order holds none', $partOf($b, $ff) === 0, (string) $partOf($b, $ff));

$proposal = new OrderProposal('eBay', '__ih-1', ProposalKind::Ordered, currency: 'EUR', shippingCost: '4.5');
$builder  = static fn (int $field): ChangeListBuilder => new ChangeListBuilder(new TargetModel(0, 0, 0, $zahl, $einheit, ['shipping_cost' => $field], [], ['EUR' => $eur]));

$auf = static fn (int $record, int $field): mixed => $apply->execute(['dry_run' => false, 'changes' => $builder($field)->completed(new ExistingOrder($record), $proposal, ['shipping_cost'])]);

echo "\n== 1. A held part not named as required ==\n";
$x = $auf($a, $fp);
check('the import\'s change is applied', is_array($x), is_wp_error($x) ? $x->get_error_message() : '');
check('into the part the sale holds', $partOf($a, $fp) === $held, $partOf($a, $fp) . ' ≠ ' . $held);
check('with the amount 4.5', $amount($a, $fp) === 4.5, json_encode($amount($a, $fp)));

echo "\n== 2. No part held ==\n";
$x = $auf($b, $ff);
check('the import\'s change is applied', is_array($x), is_wp_error($x) ? $x->get_error_message() : '');
check('a new part with the amount 4.5', $partOf($b, $ff) > 0 && $amount($b, $ff) === 4.5, json_encode($door->valuesOf([$b])));

echo $bad === 0 ? "\nAll checks passed.\n" : "\n$bad check(s) FAILED.\n";
exit($bad === 0 ? 0 : 1);
