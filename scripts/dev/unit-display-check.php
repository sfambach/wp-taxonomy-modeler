<?php declare(strict_types=1);
/**
 * D-1772 / D-1771: a unit value is shown in the prefix that fits and sorts by its reference value — against the real database.
 *
 *     php scripts/dev/unit-display-check.php [path/to/wordpress]
 *
 * ```mermaid
 * flowchart LR
 *   M["test quantity: Byte (Ki, Mi) · Bit × 0.125 · K · °C + 273.15"] --> W["words of the parts"]
 *   W --> A["262144 bit → 32 KiB · 1048576 Byte → 1 MiB · 512 Byte stays · 1200 °C stays"]
 *   M --> S["sort key = reference value: 262144 bit → 32768"]
 * ```
 *
 * ⚠️ *Only the shown words change: the stored part keeps «262144» and «Bit», and a stored text (Bezeichnung) never uses the shown form.*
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
$screen = $plugin->screen();
/** @var \Taxmod\Core\Service\Rendering $rendering */
$rendering = (new ReflectionProperty($screen, 'rendering'))->getValue($screen);
/** @var \Taxmod\Core\Service\ModelEditor $editor */
$editor = (new ReflectionProperty($screen, 'editor'))->getValue($screen);

$door     = new ModelDoor();
[$wert, $einheit, $praefix] = (new ReflectionMethod($door, 'unitValueFields'))->invoke($door);
$units    = (int) get_option(UnitScaffold::NODE_OPTION_PREFIX . 'base_units', 0);
$prefixes = (int) get_option(UnitScaffold::NODE_OPTION_PREFIX . 'prefixes', 0);

check('the unit-value gerüst is there', $wert > 0 && $einheit > 0 && $praefix > 0 && $units > 0 && $prefixes > 0, "$wert / $einheit / $praefix / $units / $prefixes");

$gebaut = wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'ki', 'name' => '__ud kibi', 'parent' => (string) $prefixes, 'class' => 'Constant'],
    ['op' => 'set_setting', 'node' => '@ki', 'attribute' => 'umrechnung', 'value' => 'conversion'],
    ['op' => 'set_setting', 'node' => '@ki', 'attribute' => 'factor', 'value' => '1024'],
    ['op' => 'set_label', 'node' => '@ki', 'role' => 'symbol', 'text' => 'Ki'],
    ['op' => 'create_node', 'ref' => 'mi', 'name' => '__ud mebi', 'parent' => (string) $prefixes, 'class' => 'Constant'],
    ['op' => 'set_setting', 'node' => '@mi', 'attribute' => 'umrechnung', 'value' => 'conversion'],
    ['op' => 'set_setting', 'node' => '@mi', 'attribute' => 'factor', 'value' => '1048576'],
    ['op' => 'set_label', 'node' => '@mi', 'role' => 'symbol', 'text' => 'Mi'],
    ['op' => 'create_node', 'ref' => 'q', 'name' => '__ud Datenmenge', 'parent' => (string) $units, 'class' => 'Quantity'],
    ['op' => 'create_node', 'ref' => 'byte', 'name' => '__ud Byte', 'parent' => '@q', 'class' => 'Unit'],
    ['op' => 'set_setting', 'node' => '@byte', 'attribute' => 'mit_praefix', 'value' => '1'],
    ['op' => 'set_list', 'node' => '@byte', 'attribute' => 'erlaubte_praefixe', 'members' => ['@ki', '@mi']],
    ['op' => 'set_label', 'node' => '@byte', 'role' => 'symbol', 'text' => 'B'],
    ['op' => 'create_node', 'ref' => 'bit', 'name' => '__ud Bit', 'parent' => '@q', 'class' => 'Unit'],
    ['op' => 'set_setting', 'node' => '@bit', 'attribute' => 'mit_praefix', 'value' => '1'],
    ['op' => 'set_setting', 'node' => '@bit', 'attribute' => 'umrechnung', 'value' => 'conversion'],
    ['op' => 'set_setting', 'node' => '@bit', 'attribute' => 'factor', 'value' => '0.125'],
    ['op' => 'set_label', 'node' => '@bit', 'role' => 'symbol', 'text' => 'bit'],
    ['op' => 'set_setting', 'node' => '@q', 'attribute' => 'bezugseinheit', 'value' => '@byte'],
    ['op' => 'create_node', 'ref' => 't', 'name' => '__ud Temperatur', 'parent' => (string) $units, 'class' => 'Quantity'],
    ['op' => 'create_node', 'ref' => 'k', 'name' => '__ud Kelvin', 'parent' => '@t', 'class' => 'Unit'],
    ['op' => 'set_setting', 'node' => '@k', 'attribute' => 'mit_praefix', 'value' => '1'],
    ['op' => 'set_label', 'node' => '@k', 'role' => 'symbol', 'text' => 'K'],
    ['op' => 'create_node', 'ref' => 'c', 'name' => '__ud Celsius', 'parent' => '@t', 'class' => 'Unit'],
    ['op' => 'set_setting', 'node' => '@c', 'attribute' => 'umrechnung', 'value' => 'conversion'],
    ['op' => 'set_setting', 'node' => '@c', 'attribute' => 'factor', 'value' => '1'],
    ['op' => 'set_setting', 'node' => '@c', 'attribute' => 'offset', 'value' => '273.15'],
    ['op' => 'set_label', 'node' => '@c', 'role' => 'symbol', 'text' => '°C'],
    ['op' => 'set_setting', 'node' => '@t', 'attribute' => 'bezugseinheit', 'value' => '@k'],
    ['op' => 'create_node', 'ref' => 'g', 'name' => '__ud Größe', 'parent' => (string) UnitScaffold::unitValueId(), 'class' => 'UnitValue'],
    ['op' => 'set_list', 'node' => '@g', 'attribute' => 'erlaubte_einheiten', 'members' => ['@byte', '@bit', '@k', '@c']],
    ['op' => 'create_node', 'ref' => 'ic', 'name' => '__ud Baustein', 'parent' => (string) $model->id],
    ['op' => 'add_field', 'ref' => 'f', 'node' => '@ic', 'target' => '@g', 'name' => '__ud Größe', 'kind' => 'composition'],
    ['op' => 'create_record', 'ref' => 'r1', 'node' => '@ic'],
    ['op' => 'create_record', 'ref' => 'r2', 'node' => '@ic'],
    ['op' => 'create_record', 'ref' => 'r3', 'node' => '@ic'],
    ['op' => 'create_record', 'ref' => 'r4', 'node' => '@ic'],
]]);

check('the test model is built', is_array($gebaut), is_wp_error($gebaut) ? $gebaut->get_error_message() : '');

if (! is_array($gebaut)) {
    exit(1);
}

$r = array_map('intval', $gebaut['refs']);
$f = $r['f'];

$teil = static fn (string $zahl, ?int $pr, int $unit): array => ['neu' => array_filter([
    (string) $wert => $zahl, (string) $praefix => $pr === null ? null : (string) $pr, (string) $einheit => (string) $unit,
], static fn (?string $v): bool => $v !== null)];

$door->write([
    ['op' => 'set_values', 'record' => (string) $r['r1'], 'values' => [(string) $f => $teil('262144', null, $r['bit'])]],
    ['op' => 'set_values', 'record' => (string) $r['r2'], 'values' => [(string) $f => $teil('1048576', null, $r['byte'])]],
    ['op' => 'set_values', 'record' => (string) $r['r3'], 'values' => [(string) $f => $teil('512', null, $r['byte'])]],
    ['op' => 'set_values', 'record' => (string) $r['r4'], 'values' => [(string) $f => $teil('1200', null, $r['c'])]],
]);

$werte = $door->valuesOf([$r['r1'], $r['r2'], $r['r3'], $r['r4']]);
$teile = [];

foreach (['r1', 'r2', 'r3', 'r4'] as $satz) {
    $teile[$satz] = (int) ($werte[$r[$satz]][$f][0] ?? 0);
}

check('every record holds its part', ! in_array(0, $teile, true), json_encode($teile));

$relation = $editor->relationById($f);
$worte    = $relation === null ? [] : ($rendering->summaryTextsOf([['relation' => $relation, 'records' => array_values($teile), 'ownWords' => true]])[$f] ?? []);
$wort     = static fn (string $satz): string => str_replace("\u{00A0}", ' ', (string) ($worte[$teile[$satz]] ?? ''));

echo "\n== 1. Shown in the prefix that fits (D-1772) ==\n";
check('262144 bit shows as 32 KiB', $wort('r1') === '32 KiB', $wort('r1'));
check('1048576 Byte shows as 1 MiB', $wort('r2') === '1 MiB', $wort('r2'));
check('512 Byte stays as stored', $wort('r3') === '512 B', $wort('r3'));
check('1200 °C stays in °C (a unit with offset never changes)', $wort('r4') === '1200 °C', $wort('r4'));

$gespeichert = $door->valuesOf([$teile['r1']])[$teile['r1']] ?? [];
check('the stored part keeps 262144 and Bit', (string) ($gespeichert[$wert][0] ?? '') === '262144' && (int) ($gespeichert[$einheit][0] ?? 0) === $r['bit'], json_encode($gespeichert));

$ohneCode = $relation === null ? [] : ($rendering->summaryTextsOf([['relation' => $relation, 'records' => [$teile['r1']], 'ownWords' => true]], false)[$f] ?? []);
check('a stored text keeps the stored form', str_starts_with(str_replace("\u{00A0}", ' ', (string) ($ohneCode[$teile['r1']] ?? '')), '262144'), (string) ($ohneCode[$teile['r1']] ?? ''));

echo "\n== 2. Sorted by the reference value (D-1771) ==\n";
$bezug = (new ReflectionMethod($rendering, 'referenceValuesOf'))->invoke($rendering, array_values($teile));
check('262144 bit sorts as 32768 Byte', ($bezug[$teile['r1']] ?? '') === '32768', json_encode($bezug));
check('1048576 Byte sorts as 1048576', ($bezug[$teile['r2']] ?? '') === '1048576', json_encode($bezug));
check('1200 °C sorts as 1473.15 K', ($bezug[$teile['r4']] ?? '') === '1473.15', json_encode($bezug));

$tabelle = $rendering->recordsAsTable(
    (new \Taxmod\WordPress\Persistence\WpdbNodeRepository())->byId($r['ic']),
    [$relation],
    array_map(static fn (int $id): array => ['id' => $id, 'values' => [$f => \Taxmod\Core\Model\TypedValue::ofRecordReference($teile[array_search($id, $r, true)] ?? 0)], 'lead' => [], 'acts' => [], 'submits' => new \Taxmod\Core\Renderer\Submission(''), 'editable' => false], [$r['r1'], $r['r2']]),
    purpose: \Taxmod\Core\Renderer\Purpose::Display
);
$html = (string) json_encode($tabelle->piece()->toArray(), JSON_UNESCAPED_UNICODE);
check('the record table carries the words and the sort key', str_contains($html, '32 KiB') && str_contains($html, '"sort":"32768"'), substr($html, 0, 400));

$bearbeitet = $rendering->recordsAsTable(
    (new \Taxmod\WordPress\Persistence\WpdbNodeRepository())->byId($r['ic']),
    [$relation],
    array_map(static fn (int $id): array => ['id' => $id, 'values' => [$f => \Taxmod\Core\Model\TypedValue::ofRecordReference($teile[array_search($id, $r, true)] ?? 0)], 'lead' => [], 'acts' => [], 'submits' => new \Taxmod\Core\Renderer\Submission(''), 'editable' => true], [$r['r1'], $r['r2']]),
    'taxmod_value',
    purpose: \Taxmod\Core\Renderer\Purpose::Edit
);
$html = (string) json_encode($bearbeitet->piece()->toArray(), JSON_UNESCAPED_UNICODE);
check('an editable record table shows the cell as words with the sort key too', str_contains($html, '32 KiB') && str_contains($html, '"sort":"32768"'), substr($html, 0, 400));

echo "\n== 3. A factor reads as the converter chosen in the model says (Stefan 16.12.) ==\n";
$katalog = $door->unitCatalogue();
check('without a converter the factor reads as stored', ($katalog['prefixes'][$r['ki']]['factorShown'] ?? '') === '1024', json_encode($katalog['prefixes'][$r['ki']] ?? null));

$gesetzt = wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => [
    ['op' => 'set_setting', 'node' => (string) $prefixes, 'attribute' => 'converter', 'value' => 'scientific'],
    ['op' => 'set_setting', 'node' => (string) $r['q'], 'attribute' => 'converter', 'value' => 'scientific'],
]]);
check('converter scientific is chosen at the prefixes and at a quantity', is_array($gesetzt), is_wp_error($gesetzt) ? $gesetzt->get_error_message() : '');
(new ReflectionMethod($door, 'resolver'))->invoke($door)->forget();
$katalog = $door->unitCatalogue();
check('kibi reads 2¹⁰, its factor stays 1024', ($katalog['prefixes'][$r['ki']]['factorShown'] ?? '') === '2¹⁰' && ($katalog['prefixes'][$r['ki']]['factor'] ?? '') === '1024', json_encode($katalog['prefixes'][$r['ki']] ?? null));
check('Bit takes it from its quantity and reads 0.125 (no power)', ($katalog['quantities'][$r['q']]['units'][$r['bit']]['factorShown'] ?? '') === '0.125', json_encode($katalog['quantities'][$r['q']]['units'][$r['bit']] ?? null));

echo $bad === 0 ? "\nAll checks passed.\n" : "\n$bad check(s) FAILED.\n";
exit($bad === 0 ? 0 : 1);
