<?php declare(strict_types=1);

/**
 * A shipping or delivery message covers the purchases it names (D-XXXX): a part of its order, and items of another open
 * order of the same shop that came in the same parcel. Two orders in a real model, a delivery mail taken from the inbox.
 *
 *     php scripts/dev/import-parcel-lines-check.php [path/to/wordpress]
 *
 * Amazon, 2026-12-31: the screws of one order came in the parcel of another, whose mail named only its own number.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
// ⚠️ **No check writes into the owner's model** — the bracket rolls everything back at the end.
require __DIR__ . '/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\Core\Import\ImportSource;
use Taxmod\Core\Import\IncomingProposal;
use Taxmod\Core\Import\OrderProposal;
use Taxmod\Core\Import\ProposalKind;
use Taxmod\Core\Import\ProposalLine;
use Taxmod\WordPress\Import\InboxSchema;
use Taxmod\WordPress\Import\InboxScreen;
use Taxmod\WordPress\Import\InboxTable;
use Taxmod\WordPress\Import\Sources;
use Taxmod\WordPress\Import\Targets;

wp_set_current_user(1);
InboxSchema::upgrade();

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

[$text, $date] = [1175, 1183];
$field = static fn (string $ref, string $node, string $name, int|string $target, string $kind, string $mult): array
    => ['op' => 'add_field', 'ref' => $ref, 'node' => $node, 'name' => $name, 'target' => $target, 'kind' => $kind, 'multiplicity' => $mult];
$purchase = static fn (string $ref, string $title): array => [
    ['op' => 'create_record', 'ref' => $ref, 'node' => '@buy'],
    ['op' => 'set_values', 'record' => '@' . $ref, 'values' => ['@b_title' => $title]],
];
$order = static fn (string $ref, string $number, array $lines): array => [
    ['op' => 'create_record', 'ref' => $ref, 'node' => '@ord'],
    ['op' => 'set_values', 'record' => '@' . $ref, 'values' => ['@o_title' => 'Amazon ' . $number, '@o_nr' => $number, '@o_plat' => '__Parcelshop',
        '@o_lines' => ['values' => array_map(static fn (string $line): string => '@' . $line, $lines)]]],
];

$aufbau = wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_node', 'ref' => 'ord', 'name' => '__ParcelOrders', 'parent' => 402],
    ['op' => 'create_node', 'ref' => 'buy', 'name' => '__ParcelPurchases', 'parent' => 402],
    $field('o_title', '@ord', 'Titel', $text, 'composition', '0..1'),
    $field('o_nr', '@ord', 'Bestellnummer', $text, 'composition', '0..1'),
    $field('o_plat', '@ord', 'Plattform', $text, 'composition', '0..1'),
    $field('o_ein', '@ord', 'Eingegangen am', $date, 'composition', '0..1'),
    $field('o_lines', '@ord', 'Positionen', '@buy', 'aggregation', '0..*'),
    $field('b_title', '@buy', 'Titel', $text, 'composition', '0..1'),
    ...$purchase('a20', 'Holzschrauben 3,5 x 20 mm, 360 Stück'),
    ...$purchase('a16', 'Holzschraube, 3,5 x 16 mm, 200 Stück'),
    ...$purchase('b1', 'Zigbee Taster SNZB-01M'),
    ...$order('oa', 'PA-1', ['a20', 'a16']),
    ...$order('ob', 'PB-1', ['b1']),
]]);

if (! is_array($aufbau) || ! isset($aufbau['refs'])) {
    echo 'model not built: ' . (is_wp_error($aufbau) ? $aufbau->get_error_message() : wp_json_encode($aufbau)) . "\n";
    exit(1);
}

$r = $aufbau['refs'];
update_option(Targets::OPTION, [
    'orders_node'     => $r['ord'],
    'purchases_node'  => $r['buy'],
    'order_fields'    => ['title' => $r['o_title'], 'order_number' => $r['o_nr'], 'platform' => $r['o_plat'], 'received_at' => $r['o_ein'], 'lines' => $r['o_lines']],
    'purchase_fields' => ['title' => $r['b_title']],
    'invoices_node'   => 0,
    'sales_node'      => 0,
], false);

add_filter(Sources::FILTER, static fn (array $sources): array => [...$sources, new class implements ImportSource {
    public function key(): string { return '__parcel'; }
    public function label(): string { return 'Parcel test'; }
}]);

$gemeldet = [];
add_action(InboxScreen::STOCK_EVENT, static function (...$event) use (&$gemeldet): void { $gemeldet[] = $event; }, 10, 6);
$tisch = new InboxTable();
$nimm = static function (OrderProposal $mail, string $id) use ($tisch, &$gemeldet): true|string {
    $gemeldet = [];
    $row = $tisch->add('__parcel', new IncomingProposal($mail), '2026-12-31 11:00:00');

    return (new InboxScreen($tisch))->take($tisch->openRows([$row]), null);
};
$eingang = static function (int $order) use ($r): string {
    $node = wp_get_ability('taxmod/read-node')->execute(['node' => $r['ord'], 'compact' => true, 'fields' => [$r['o_ein']], 'used_by' => false]);

    foreach ((array) ($node['records'] ?? []) as $record) {
        if ((int) $record['id'] === $order) {
            return (string) (((array) ($record['v'] ?? []))[$r['o_ein']] ?? '');
        }
    }

    return '';
};
$linie = static fn (string $title): ProposalLine => new ProposalLine($title, 1.0);

// The parcel of PB-1 holds its own button and one screw box of PA-1; the mail names only PB-1.
$antwort = $nimm(new OrderProposal('__Parcelshop', 'PB-1', ProposalKind::Delivered, lines: [$linie('Zigbee Taster SNZB-01M'), $linie('Holzschraube, 3,5 x 16 mm, 200 Stück')], source: '__parcel', externalId: 'pb-zu'), 'pb-zu');
$fuer = static function (int $order) use (&$gemeldet): array {
    return array_values(array_filter($gemeldet, static fn (array $event): bool => (int) $event[0] === $order));
};
$pruefe($antwort === true, 'the delivery mail of PB-1 is taken (' . var_export($antwort, true) . ')');
$pruefe(count($fuer($r['ob'])) === 1 && $fuer($r['ob'])[0][1] === 'delivered' && $fuer($r['ob'])[0][5] === [], 'PB-1 is reported delivered as a whole order');
$pruefe(count($fuer($r['oa'])) === 1 && $fuer($r['oa'])[0][1] === 'delivered' && $fuer($r['oa'])[0][5] === [$r['a16']], 'PA-1 is reported with only the screw box that came in that parcel');
$pruefe($eingang($r['ob']) !== '' && $eingang($r['oa']) === '',  '«Eingegangen am» only on PB-1, not on PA-1 of which one box is still on its way');

// Later the rest of PA-1 comes with its own mail: now the whole order.
$antwort = $nimm(new OrderProposal('__Parcelshop', 'PA-1', ProposalKind::Delivered, lines: [$linie('Holzschrauben 3,5 x 20 ...')], source: '__parcel', externalId: 'pa-zu'), 'pa-zu');
$pruefe($antwort === true && count($fuer($r['oa'])) === 1 && $fuer($r['oa'])[0][5] === [$r['a20']],  'the second parcel of PA-1 is reported with its other box');
$pruefe($eingang($r['oa']) === '', 'a part again — «Eingegangen am» stays empty; the stock module tells when all are in');

echo $fehler === 0 ? "all green\n" : "{$fehler} FAILED\n";
exit($fehler === 0 ? 0 : 1);
