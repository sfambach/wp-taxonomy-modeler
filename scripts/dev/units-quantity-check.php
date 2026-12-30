<?php declare(strict_types=1);
/**
 * D-1770: units under their quantity («Größe»), compared through its reference unit — against the real database.
 *
 *     php scripts/dev/units-quantity-check.php [path/to/wordpress] [--strict]
 *
 * ```mermaid
 * flowchart LR
 *   F["test quantity built via taxmod/apply"] --> C["conversions: Bit × 0.125, Byte reference"]
 *   C --> K["8 Bit = 1 Byte, 1 Byte ≠ 1 m"]
 *   K --> A["audit of the live units: reference unit, factors, prefixes"]
 * ```
 *
 * ⚠️ *The audit counts units without a quantity and reports them; it fails on them only with --strict, because the move into
 * quantities is a data act with Stefan's card (D-1770), not something a release does by itself.*
 */

$args   = array_values(array_filter(array_slice($argv, 1), static fn (string $a): bool => $a !== '--strict'));
$strict = in_array('--strict', $argv, true);
$root   = $args[0] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);

require $root . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Taxmod\Core\Model\NodeClass\Quantity;
use Taxmod\Core\Model\NodeClass\Unit;
use Taxmod\Core\Model\RelationRecord;
use Taxmod\Core\Model\TypedValue;
use Taxmod\Core\Service\KeyValues;
use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Persistence\UnitScaffold;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;

$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $bad;
    echo ($passed ? '  OK   ' : '  FAIL ') . $what . ($passed || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $passed ? 0 : 1;
}

$admin = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
wp_set_current_user((int) ($admin[0] ?? 1));

$door        = new ModelDoor();
$conversions = static fn (array $ids): array => (new ReflectionMethod($door, 'conversionsOfNodes'))->invoke($door, $ids);
$units       = (int) get_option(UnitScaffold::NODE_OPTION_PREFIX . 'base_units', 0);
$prefixes    = (int) get_option(UnitScaffold::NODE_OPTION_PREFIX . 'prefixes', 0);

check('the unit gerüst is there', $units > 0 && $prefixes > 0, "$units / $prefixes");

echo "\n== 1. A quantity built through taxmod/apply ==\n";

$gebaut = wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'q', 'name' => '__uq Datenmenge', 'parent' => (string) $units, 'class' => 'Quantity'],
    ['op' => 'create_node', 'ref' => 'byte', 'name' => '__uq Byte', 'parent' => '@q', 'class' => 'Unit'],
    ['op' => 'create_node', 'ref' => 'bit', 'name' => '__uq Bit', 'parent' => '@q', 'class' => 'Unit'],
    ['op' => 'set_setting', 'node' => '@bit', 'attribute' => 'umrechnung', 'value' => 'conversion'],
    ['op' => 'set_setting', 'node' => '@bit', 'attribute' => 'factor', 'value' => '0.125'],
    ['op' => 'set_setting', 'node' => '@q', 'attribute' => 'bezugseinheit', 'value' => '@byte'],
    ['op' => 'create_node', 'ref' => 'l', 'name' => '__uq Länge', 'parent' => (string) $units, 'class' => 'Quantity'],
    ['op' => 'create_node', 'ref' => 'm', 'name' => '__uq Meter', 'parent' => '@l', 'class' => 'Unit'],
    ['op' => 'set_setting', 'node' => '@l', 'attribute' => 'bezugseinheit', 'value' => '@m'],
    ['op' => 'create_node', 'ref' => 'n', 'name' => '__uq Zählgröße', 'parent' => (string) $units, 'class' => 'Quantity'],
    ['op' => 'create_node', 'ref' => 'st', 'name' => '__uq Stück', 'parent' => '@n', 'class' => 'Unit'],
    ['op' => 'create_node', 'ref' => 'ki', 'name' => '__uq kibi', 'parent' => (string) $prefixes, 'class' => 'Constant'],
    ['op' => 'set_setting', 'node' => '@ki', 'attribute' => 'umrechnung', 'value' => 'conversion'],
    ['op' => 'set_setting', 'node' => '@ki', 'attribute' => 'factor', 'value' => '1024'],
]]);

check('apply builds quantities, units, reference units and a binary prefix', is_array($gebaut), is_wp_error($gebaut) ? $gebaut->get_error_message() : '');

if (! is_array($gebaut)) {
    exit(1);
}

$r = array_map('intval', $gebaut['refs']);
$c = $conversions([$r['byte'], $r['bit'], $r['m'], $r['st'], $r['ki']]);

check('the reference unit folds × 1 and is marked as reference', ($c[$r['byte']]['reference'] ?? false) === true && ($c[$r['byte']]['quantity'] ?? 0) === $r['q'], json_encode($c[$r['byte']] ?? null));
check('Bit folds × 0.125 into the same quantity', KeyValues::normal($c[$r['bit']]['factor'] ?? '') === '0.125' && ($c[$r['bit']]['quantity'] ?? 0) === $r['q'], json_encode($c[$r['bit']] ?? null));
check('a quantity without reference unit folds nothing: Stück is compared as itself', ! isset($c[$r['st']]), json_encode($c[$r['st']] ?? null));
check('kibi is a prefix with factor 1024 and no quantity', KeyValues::normal($c[$r['ki']]['factor'] ?? '') === '1024' && ! isset($c[$r['ki']]['quantity']), json_encode($c[$r['ki']] ?? null));

echo "\n== 2. Comparison through the reference unit ==\n";

$part = static fn (int $id, string $zahl, ?int $praefix, int $einheit): array => array_values(array_filter([
    new RelationRecord($id, 1, '', TypedValue::ofDecimal($zahl)),
    $praefix === null ? null : new RelationRecord($id, 2, '', TypedValue::ofReference($praefix)),
    new RelationRecord($id, 3, '', TypedValue::ofReference($einheit)),
]));
$teile = [
    501 => $part(501, '8', null, $r['bit']),
    502 => $part(502, '1', null, $r['byte']),
    503 => $part(503, '1', null, $r['m']),
    504 => $part(504, '8192', null, $r['bit']),
    505 => $part(505, '1', $r['ki'], $r['byte']),
];
$saetze = [];

foreach ([1 => 501, 2 => 502, 3 => 503, 4 => 504, 5 => 505] as $satz => $teil) {
    $saetze[$satz] = [new RelationRecord($satz, 9, '', TypedValue::ofRecordReference($teil))];
}

$alle = $conversions([$r['bit'], $r['byte'], $r['m'], $r['ki']]);
$keys = new KeyValues(array_fill_keys(array_keys($saetze), [9]), $saetze, $teile, $alle);
$gefunden = $keys->matching([1 => [2, 3], 4 => [5, 3]]);

check('8 Bit = 1 Byte', ($gefunden[1] ?? []) === [2], json_encode($gefunden));
check('8192 Bit = 1 KiB, never 1 m', ($gefunden[4] ?? []) === [5], json_encode($gefunden));

echo "\n== 2b. The door of the Logistik page «Einheiten» (D-1771) ==\n";

$door    = \Taxmod\WordPress\ModelDoor::shared();
$katalog = $door->unitCatalogue();
$menge   = $katalog['quantities'][$r['q']] ?? null;
check('unitCatalogue names the quantity with its reference unit', ($menge['reference'] ?? 0) === $r['byte'], json_encode($menge));
check('unitCatalogue gives Bit its factor and kibi among the prefixes', KeyValues::normal($menge['units'][$r['bit']]['factor'] ?? '') === '0.125'
    && KeyValues::normal($katalog['prefixes'][$r['ki']]['factor'] ?? '') === '1024', json_encode([$menge['units'] ?? null, $katalog['prefixes'][$r['ki']] ?? null]));

$act = $door->keepUnits([['op' => 'set_setting', 'node' => $r['bit'], 'attribute' => 'mit_praefix', 'value' => '1']]);
check('keepUnits writes one act on a unit', $act > 0 && ($door->unitCatalogue()['quantities'][$r['q']]['units'][$r['bit']]['prefix'] ?? false) === true, (string) $act);
$door->undoModel($act);

try {
    $door->keepUnits([['op' => 'rename_node', 'node' => $units, 'name' => '__uq nope']]);
    $verweigert = false;
} catch (\Taxmod\Core\Exception\ModelDoorRefused) {
    $verweigert = true;
}

check('keepUnits refuses a node outside quantities, units and prefixes', $verweigert);

echo "\n== 3. Audit of the units in the database ==\n";

$repo      = new WpdbNodeRepository();
$baum = [];

foreach ($repo->subtreeOf($repo->byId($units)) as $knoten) {
    $baum[$knoten->id] = $knoten;
}

$ohne      = [];
$falscherBezug = [];
$ohneFaktor = [];

foreach ($baum as $knoten) {
    if ($knoten->klasse === Quantity::class) {
        $bezug = (new ReflectionMethod($door, 'resolver'))->invoke($door)->referenceAt($knoten, Quantity::BEZUGSEINHEIT);

        if ($bezug !== null && ($baum[$bezug] ?? null)?->parentNodeId !== $knoten->id) {
            $falscherBezug[] = $knoten->name;
        }

        if ($bezug !== null) {
            $kinder = array_filter($baum, static fn ($k): bool => $k->parentNodeId === $knoten->id && $k->klasse === Unit::class && $k->id !== $bezug);
            $da     = $conversions(array_keys($kinder));

            foreach ($kinder as $kind) {
                if (! isset($da[$kind->id])) {
                    $ohneFaktor[] = $knoten->name . ' › ' . $kind->name;
                }
            }
        }
    }

    if ($knoten->klasse === Unit::class && ($baum[(int) $knoten->parentNodeId] ?? null)?->klasse !== Quantity::class) {
        $ohne[] = $knoten->name;
    }
}

check('every reference unit is a unit of its own quantity', $falscherBezug === [], implode(', ', $falscherBezug));
check('every other unit of a quantity with reference unit carries a factor', $ohneFaktor === [], implode(', ', $ohneFaktor));

$praefixe = $repo->childrenOf($repo->byId($prefixes));
$ohnePraefixFaktor = array_values(array_map(static fn ($p): string => $p->name, array_filter($praefixe, static fn ($p): bool => ! isset($conversions([$p->id])[$p->id]))));
check('every prefix carries a factor (its one source, the exponent is gone)', $ohnePraefixFaktor === [], implode(', ', $ohnePraefixFaktor));

echo '  INFO units without a quantity: ' . count($ohne) . ($ohne === [] ? '' : ' (' . implode(', ', array_slice($ohne, 0, 12)) . (count($ohne) > 12 ? ' …' : '') . ')') . "\n";

if ($strict) {
    check('no unit without a quantity (--strict)', $ohne === [], (string) count($ohne));
}

echo $bad === 0 ? "\nAll checks passed.\n" : "\n$bad check(s) FAILED.\n";
exit($bad === 0 ? 0 : 1);
