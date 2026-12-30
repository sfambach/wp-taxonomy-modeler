<?php declare(strict_types=1);
/**
 * D-1715 in the summary: a money amount reads «1,10 €», not «1,1 €» — the fewest decimals come from the data element
 * (`min_nachkommastellen`), never from a module. Earth r42 (29.12.) showed «1,1 €» in the choice of shipping methods.
 *
 * A part stored at the general unit value follows the target of its field (Earth r44: Kompaktbrief 87121 → part at 4232).
 * The data element's own records too — its preview and its list of records (Earth r43, 29.12.).
 *
 *     php scripts/dev/summary-decimals-check.php [path/to/wordpress]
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
use Taxmod\Core\Model\RelationRecord;
use Taxmod\Core\Model\TypedValue;
use Taxmod\WordPress\Persistence\WpdbRecordRepository;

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
[$wert, $einheit] = $door->unitValueFields();
$units  = (int) get_option(UnitScaffold::NODE_OPTION_PREFIX . 'base_units', 0);

$built = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'eur', 'name' => '€', 'parent' => $units, 'class' => 'Unit'],
    ['op' => 'create_node', 'ref' => 'el', 'name' => '__sd Betrag', 'parent' => UnitScaffold::unitValueId(), 'class' => 'UnitValue'],
    ['op' => 'set_list', 'node' => '@el', 'attribute' => 'erlaubte_einheiten', 'members' => ['@eur']],
    ['op' => 'create_node', 'ref' => 'n', 'name' => '__sd Preis', 'parent' => $model->id],
    ['op' => 'add_field', 'ref' => 'f', 'node' => '@n', 'target' => '@el', 'name' => '__sd Betrag', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'create_record', 'ref' => 'a', 'node' => '@n'],
]]);

check('the test model is built', is_array($built), is_wp_error($built) ? $built->get_error_message() : '');

if (! is_array($built)) {
    exit(1);
}

$r = $built['refs'];
[$field, $a] = [(int) $r['f'], (int) $r['a']];
$put = $door->write([['op' => 'set_values', 'record' => (string) $a, 'values' => [(string) $field => ['neu' => [(string) $wert => '1.1', (string) $einheit => (string) $r['eur']]]]]]);
check('the amount 1.1 € is stored', is_array($put), wp_json_encode($put));

$word = static fn (): string => trim((string) ($door->fieldWords([$a], [$field])[$field][$a] ?? ''));
check('without a setting it reads as stored', str_starts_with($word(), number_format_i18n(1.1, 1)), $word());

$set = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_setting', 'node' => (int) $r['el'], 'attribute' => 'min_nachkommastellen', 'value' => '2']]]);
check('the data element asks for 2 decimals', is_array($set), is_wp_error($set) ? $set->get_error_message() : '');
check('the summary reads «1,10 €»', $word() === number_format_i18n(1.1, 2) . ' €' || $word() === number_format_i18n(1.1, 2) . "\u{00A0}€", $word());

/** The modeller's page of the data element with its record in the preview — the preview and the list of records. */
$seite = static function (int $node, int $record) use ($plugin): string {
    $_GET = ['page' => 'taxmod-nodes', 'taxmod_node' => (string) $node, 'taxmod_preview_record' => (string) $record];

    return (string) $plugin->screen()->render();
};
$html  = $seite((int) $r['el'], $a);
$short = '>' . number_format_i18n(1.1, 1) . '<';
check('the page of the data element shows «' . number_format_i18n(1.1, 2) . '»', str_contains($html, number_format_i18n(1.1, 2)), (string) strlen($html));
check('and nowhere the bare «' . number_format_i18n(1.1, 1) . '»', ! str_contains($html, $short), (string) (strpos($html, $short) === false ? '' : substr($html, max(0, (int) strpos($html, $short) - 200), 300)));

echo "\n== A part at the general unit value, its field pointing at an element below one that asks for 2 ==\n";
$general = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'g', 'name' => '__sd Geld', 'parent' => UnitScaffold::unitValueId(), 'class' => 'UnitValue'],
    ['op' => 'create_node', 'ref' => 'p', 'name' => '__sd Preis', 'parent' => '@g', 'class' => 'UnitValue'],
    ['op' => 'set_setting', 'node' => '@g', 'attribute' => 'min_nachkommastellen', 'value' => '2'],
    ['op' => 'add_field', 'ref' => 'pf', 'node' => (string) $r['n'], 'target' => '@p', 'name' => '__sd Preis', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'create_record', 'ref' => 'part', 'node' => (string) UnitScaffold::unitValueId(), 'values' => [(string) $wert => '1.1', (string) $einheit => (string) $r['eur']]],
    ['op' => 'create_record', 'ref' => 'b', 'node' => (string) $r['n']],
]]);
check('the general part and its owner are built', is_array($general), is_wp_error($general) ? $general->get_error_message() : '');
$g    = is_array($general) ? array_map('intval', (array) $general['refs']) : [];
// The shape on the site: the part lies at the general unit value, the field points below «Geldbetrag». No op links a part like that
// (set_values creates its parts at the target), so the reference is written as the store holds it.
$link = $g === [] ? null : (new WpdbRecordRepository())->putValue(RelationRecord::direct($g['b'], $g['pf'], TypedValue::ofRecordReference($g['part'])));
$held = $g === [] ? [] : ($door->valuesOf([$g['b']])[$g['b']][$g['pf']] ?? []);
check('the owner holds the part stored at the general unit value', in_array((string) ($g['part'] ?? -1), array_map('strval', (array) $held), true), wp_json_encode([$link, $held]));
$gw = $g === [] ? '' : trim((string) ($door->fieldWords([$g['b']], [$g['pf']])[$g['pf']][$g['b']] ?? ''));
check('its word reads «' . number_format_i18n(1.1, 2) . ' €» from the field\'s target', str_starts_with($gw, number_format_i18n(1.1, 2)), $gw);

// Earth r45: the owner's page — the preview of its record and the list of records draw the part by its summary.
$owner = $g === [] ? '' : $seite((int) $r['n'], (int) $g['b']);
$bare  = number_format_i18n(1.1, 1) . "\u{00A0}€";
check('the owner page (preview and list) shows «' . number_format_i18n(1.1, 2) . ' €»', str_contains($owner, number_format_i18n(1.1, 2) . ' €') || str_contains($owner, number_format_i18n(1.1, 2) . "\u{00A0}€"), (string) strlen($owner));
check('and nowhere «' . number_format_i18n(1.1, 1) . ' €»', ! str_contains($owner, '>' . number_format_i18n(1.1, 1) . ' €<') && ! str_contains($owner, '>' . $bare . '<'), (string) (($i = strpos($owner, number_format_i18n(1.1, 1) . ' €<')) === false ? '' : substr($owner, max(0, $i - 300), 360)));

echo $bad === 0 ? "\nsummary-decimals-check: all green\n" : "\nsummary-decimals-check: $bad failed\n";
exit($bad === 0 ? 0 : 1);
