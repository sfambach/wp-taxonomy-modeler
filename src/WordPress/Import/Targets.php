<?php declare(strict_types=1);

namespace Taxmod\WordPress\Import;

use Taxmod\Core\Import\TargetModel;
use Taxmod\Core\Model\RelationKind;
use Taxmod\WordPress\Persistence\UnitScaffold;
use Taxmod\WordPress\Persistence\WpdbRelationRepository;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;

/**
 * Where taken proposals go — once for every source (D-953, S5): node and relation ids, never names. Stored in an
 * option and changed in the «Import» tab; the starting values are the ids tax_mail measured on fambach.net with
 * taxmod/read-node on 2026-10-20, and an option tax_mail stored itself is taken over.
 *
 * @see docs/pakete/import/konzept.md §3.6
 */
final class Targets
{
    public const OPTION = 'taxmod_import_targets';
    private const MAIL_OPTION = 'taxmail_targets';

    private const DEFAULTS = [
        'orders_node'       => 149000110051,
        'purchases_node'    => 149000109585,
        'origin_documented' => 149000108192,
        'amount_field'      => 4234,
        'unit_field'        => 4236,
        'order_fields'      => [
            'title'         => 149000103839,
            'origin'        => 149000108187,
            'origin_note'   => 149000108188,
            'order_number'  => 149000110055,
            'platform'      => 149000110056,
            'merchant'      => 149000110057,
            'ordered_at'    => 149000110058,
            'received_at'   => 149000110059,
            'shipping_cost' => 149000110060,
            'fees'          => 149000110061,
            'total'         => 149000110062,
            'tracking'      => 149000110063,
            'lines'         => 149000110064,
            // Parcel announcements (D-1131): created with taxmod/apply on fambach.net, 2026-11-03.
            'expected_delivery' => 149000110263,
            'delivery_window'   => 149000110264,
            'shipper'           => 149000110265,
        ],
        'purchase_fields'   => [
            'title'             => 149000103839,
            'origin'            => 149000108187,
            'origin_note'       => 149000108188,
            'quantity'          => 149000109581,
            'article_number'    => 149000110052,
            'unit_price'        => 149000110048,
            'total_price'       => 149000110049,
            'landed_unit_price' => 149000110065,
            // Cost shares (D-1022): created with taxmod/apply on fambach.net, 2026-10-29.
            'shipping_share'    => 149000110184,
            'fees_share'        => 149000110185,
            // «Bilder», 0..* media (D-1079): measured with taxmod/read-node on fambach.net, 2026-11-01.
            'images'            => 149000108057,
        ],
        // Sales (D-934, D-977): measured with taxmod/read-node on fambach.net, 2026-10-23.
        'sales_node'        => 149000110053,
        'sold_items_node'   => 149000110052,
        'sale_fields'       => [
            'title'         => 149000103839,
            'origin'        => 149000108187,
            'origin_note'   => 149000108188,
            'order_number'  => 149000110072,
            'platform'      => 149000110073,
            'merchant'      => 149000110074,
            'ordered_at'    => 149000110075,
            'shipped_at'    => 149000110076,
            'shipping_cost' => 149000110077,
            'fees'          => 149000110079,
            'total'         => 149000110080,
            'tracking'      => 149000110081,
            'lines'         => 149000110082,
        ],
        'sold_item_fields'  => [
            'title'          => 149000103839,
            'origin'         => 149000108187,
            'origin_note'    => 149000108188,
            'quantity'       => 149000110067,
            'article_number' => 149000110066,
            'unit_price'     => 149000110068,
        ],
        // Invoices (D-1024): created with taxmod/apply on fambach.net, 2026-10-30.
        'invoices_node'     => 149000110203,
        'invoice_fields'    => [
            'title'          => 149000103839,
            'origin'         => 149000108187,
            'origin_note'    => 149000108188,
            'number'         => 149000110186,
            'date'           => 149000110187,
            'merchant'       => 149000110188,
            'total'          => 149000110189,
            'status'         => 149000110190,
            'payment_method' => 149000110191,
            'document'       => 149000110192,
            'orders'         => 149000110193,
        ],
        'invoice_states'    => ['open' => 149000110201, 'paid' => 149000110202],
        // D-1739: the sellers under a marketplace — node «Verkäufer», its «Name» and «Marktplatz»; 0 until the model act made them.
        'seller_fields'     => ['node' => 0, 'name' => 149000102666, 'marketplace' => 0],
        'currencies'        => ['EUR' => 8571, 'USD' => 8573, 'GBP' => 8582, 'AUD' => 149000109994],
    ];

    /** @return array<string, mixed> the stored map over the defaults; `mixed` because it nests */
    public static function raw(): array
    {
        $stored = get_option(self::OPTION, null);

        if (! is_array($stored)) {
            $stored = get_option(self::MAIL_OPTION, []);
        }

        $merged = array_replace_recursive(self::DEFAULTS, is_array($stored) ? $stored : []);

        // D-1708: the import writes every part with key «0» (held, else new); a stored list of required parts no longer counts.
        unset($merged['required_parts'], $merged['sale_required_parts']);

        return $merged;
    }

    public static function load(): TargetModel
    {
        $merged = self::raw();
        $ids = static fn (array $map): array => array_map('intval', $map);
        $orderFields = $ids((array) $merged['order_fields']);
        $saleFields = $ids((array) $merged['sale_fields']);

        return new TargetModel(
            (int) $merged['orders_node'],
            (int) $merged['purchases_node'],
            (int) $merged['origin_documented'],
            (int) $merged['amount_field'],
            (int) $merged['unit_field'],
            $orderFields,
            $ids((array) $merged['purchase_fields']),
            $ids((array) $merged['currencies']),
            // The rate field is structure of the unit value, not a target to choose (D-068, D-966).
            UnitScaffold::rateFieldId(),
            (int) $merged['sales_node'],
            (int) $merged['sold_items_node'],
            $saleFields,
            $ids((array) $merged['sold_item_fields']),
            (int) $merged['invoices_node'],
            $ids((array) $merged['invoice_fields']),
            $ids((array) $merged['invoice_states']),
            self::compositionsAmong([$orderFields['lines'] ?? 0, $saleFields['lines'] ?? 0]),
            null,
            self::quantityUnit((int) ($merged['purchase_fields']['quantity'] ?? 0)),
            $ids((array) $merged['seller_fields']),
        );
    }

    /**
     * D-1669: «Stück» when the purchase's quantity points at a unit value, else 0 — read from the model on every load like the
     * compositions, so the import follows the model act without a change in the «Import» tab. One read for the relation, one for
     * its target.
     */
    private static function quantityUnit(int $field): int
    {
        $relation = $field === 0 ? null : ((new WpdbRelationRepository())->byIds([$field])[$field] ?? null);
        $target   = $relation === null ? null : ((new WpdbNodeRepository())->byIds([$relation->toNodeId])[$relation->toNodeId] ?? null);

        return $target?->klasse === \Taxmod\Core\Model\NodeClass\UnitValue::class ? (int) UnitScaffold::nodeId('Stück') : 0;
    }

    /**
     * Which of these relations are compositions — read from the model on every load, never stored with the targets, so the
     * import follows a switch of the kind (D-1097) without a change in the «Import» tab. One read for all (CD-7).
     *
     * @param list<int> $relationIds
     * @return list<int>
     */
    private static function compositionsAmong(array $relationIds): array
    {
        $composed = [];

        foreach ((new WpdbRelationRepository())->byIds(array_filter($relationIds)) as $relation) {
            if ($relation->kind === RelationKind::Composition) {
                $composed[] = $relation->id;
            }
        }

        return $composed;
    }

    /** @param array<string, mixed> $map decoded from the tab; only known keys, only integers are kept */
    public static function save(array $map): void
    {
        $clean = [];

        foreach (self::DEFAULTS as $key => $default) {
            if (! array_key_exists($key, $map)) {
                continue;
            }

            if (is_array($default)) {
                $clean[$key] = array_map('absint', array_filter((array) $map[$key], 'is_numeric'));
            } elseif (is_numeric($map[$key])) {
                $clean[$key] = absint($map[$key]);
            }
        }

        update_option(self::OPTION, $clean, false);
    }
}
