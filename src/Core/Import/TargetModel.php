<?php declare(strict_types=1);

namespace Taxmod\Core\Import;

use Taxmod\Core\Exception\WriteRefused;

/**
 * Where in the modeller an order goes: node ids and relation ids, never field names (no special-casing by label).
 * Relation ids survive the tree rebuild — move_field keeps them (D-941).
 *
 * @see docs/pakete/import/konzept.md §3.6
 */
final class TargetModel
{
    /** The reference currency of D-067: the ECB publishes its rates against the euro (D-966). */
    public const REFERENCE_CURRENCY = 'EUR';

    /**
     * @param array<string, int> $orderFields role => relation id: title, origin, origin_note, order_number, platform,
     *        merchant, ordered_at, received_at, shipping_cost, fees, total, tracking, lines; expected_delivery,
     *        delivery_window, shipper from parcel mails (D-1131), each optional
     * @param array<string, int> $purchaseFields role => relation id: title, origin, origin_note, quantity,
     *        article_number, unit_price, total_price, landed_unit_price (calculated, D-1022), shipping_share, fees_share,
     *        images (D-1079)
     * @param array<string, int> $currencies ISO code => unit node id
     * @param int|null $rateField the unit value's frozen rate (D-966); `null` freezes nothing
     * @param array<string, int> $saleFields role => relation id on «Verkäufe» (D-934, D-977), the order roles read from
     *        the seller's side: merchant is the buyer, ordered_at the day sold, shipping_cost the shipping the buyer paid;
     *        shipped_at is the sale's own
     * @param array<string, int> $soldItemFields role => relation id on «Verkaufte Artikel»: title, origin, origin_note,
     *        quantity, article_number, unit_price
     * @param int $invoicesNode «Rechnungen» (D-1024); 0 while it is not set
     * @param array<string, int> $invoiceFields role => relation id: title, origin, origin_note, number, date, merchant,
     *        total, status, payment_method, document, orders
     * @param array<string, int> $paidStates 'open' and 'paid' => constant node id of the choice «Zahlstatus»
     * @param list<int> $compositions relation ids among the fields above that are compositions, as the model says at load
     *        time (D-1097) — read, never configured: the kind belongs to the relation
     * @param PlatformFirms|null $platformFirms the firms «platform» points at when it is a reference (D-1487); `null` while it is
     *        text — read from the model like the compositions, never configured
     * @param int $quantityUnit D-1669: the unit a purchase's «quantity» is written with once that field holds unit values («Stück»);
     *        0 while it holds plain numbers — read from the model like the compositions, never configured
     * @param array<string, int> $sellerFields D-1739: where a marketplace's sellers are kept — `node`, its `name` and `marketplace`
     *        fields; while one is 0 «platform» takes the firm and «merchant» the seller's name as text, as before
     */
    public function __construct(
        public readonly int $ordersNode,
        public readonly int $purchasesNode,
        public readonly int $originDocumented,
        public readonly int $amountField,
        public readonly int $unitField,
        public readonly array $orderFields,
        public readonly array $purchaseFields,
        public readonly array $currencies,
        public readonly ?int $rateField = null,
        public readonly int $salesNode = 0,
        public readonly int $soldItemsNode = 0,
        public readonly array $saleFields = [],
        public readonly array $soldItemFields = [],
        public readonly int $invoicesNode = 0,
        public readonly array $invoiceFields = [],
        public readonly array $paidStates = [],
        public readonly array $compositions = [],
        public readonly ?PlatformFirms $platformFirms = null,
        public readonly int $quantityUnit = 0,
        public readonly array $sellerFields = [],
    ) {
    }

    /** The same targets with the firms «platform» points at (D-1487), read where the orders are read. */
    public function withPlatformFirms(?PlatformFirms $firms): self
    {
        return new self(
            $this->ordersNode,
            $this->purchasesNode,
            $this->originDocumented,
            $this->amountField,
            $this->unitField,
            $this->orderFields,
            $this->purchaseFields,
            $this->currencies,
            $this->rateField,
            $this->salesNode,
            $this->soldItemsNode,
            $this->saleFields,
            $this->soldItemFields,
            $this->invoicesNode,
            $this->invoiceFields,
            $this->paidStates,
            $this->compositions,
            $firms,
            $this->quantityUnit,
            $this->sellerFields,
        );
    }

    /** D-1739: whether «platform» (shown as «Händler») names the seller under a marketplace. */
    public function keepsSellers(): bool
    {
        return ($this->sellerFields['node'] ?? 0) > 0 && ($this->sellerFields['name'] ?? 0) > 0 && ($this->sellerFields['marketplace'] ?? 0) > 0;
    }

    /**
     * D-1739: what «platform» — the order's «Händler» — is written as, and the changes that create a seller missing so far. A
     * shop, or a marketplace without a seller named, is the firm itself ({@see self::platformValue()}); a seller under a
     * marketplace is found by name or created beside the order under `@$ref`. A seller named like its marketplace is none.
     *
     * @return array{0: ?string, 1: list<array<string, mixed>>}
     */
    public function merchantValue(string $platform, ?string $seller, string $ref = 'v'): array
    {
        $firm = $this->platformValue($platform);
        $name = trim((string) $seller);

        if (! $this->keepsSellers() || $this->platformFirms === null || $firm === null || $name === '' || ! $this->platformFirms->isMarketplace((int) $firm)
            || mb_strtolower($name) === mb_strtolower((string) $this->platformFirms->wordOf((int) $firm))) {
            return [$firm, []];
        }

        $found = $this->platformFirms->sellerOf((int) $firm, $name);

        if ($found !== null) {
            return [(string) $found, []];
        }

        return ['@' . $ref, [
            ['op' => 'create_record', 'node' => $this->sellerFields['node'], 'ref' => $ref],
            ['op' => 'set_values', 'record' => '@' . $ref, 'values' => [(string) $this->sellerFields['name'] => $name, (string) $this->sellerFields['marketplace'] => $firm]],
        ]];
    }

    /**
     * What «platform» is written as (D-1487): the name while the field is text, the firm's id once it is a reference — and
     * nothing for a name that names no firm, so the field stays empty instead of holding text it cannot hold.
     */
    public function platformValue(string $name): ?string
    {
        if ($this->platformFirms === null) {
            return $name;
        }

        $id = $this->platformFirms->idOf($name);

        return $id === null ? null : (string) $id;
    }

    /**
     * Where a sale goes (D-977): the same shape with «Verkäufe» as the orders and «Verkaufte Artikel» as the purchases,
     * so one builder and one lookup serve both. `null` while the sale targets are not set.
     */
    public function forSales(): ?self
    {
        if ($this->salesNode === 0 || $this->soldItemsNode === 0 || $this->saleFields === [] || $this->soldItemFields === []) {
            return null;
        }

        return new self(
            $this->salesNode,
            $this->soldItemsNode,
            $this->originDocumented,
            $this->amountField,
            $this->unitField,
            $this->saleFields,
            $this->soldItemFields,
            $this->currencies,
            $this->rateField,
            compositions: $this->compositions,
        );
    }

    /** Whether an invoice can be written: the node and the fields it is found by are set (D-1024). */
    public function takesInvoices(): bool
    {
        return $this->invoicesNode > 0 && ($this->invoiceFields['number'] ?? 0) > 0 && ($this->invoiceFields['orders'] ?? 0) > 0;
    }

    public function hasInvoiceField(string $role): bool
    {
        return ($this->invoiceFields[$role] ?? 0) > 0;
    }

    /**
     * Whether the order's «lines» hold its purchases as parts (D-1097) rather than naming records of their own — the
     * builder writes either shape, so an import runs before and after the switch.
     */
    public function linesAreParts(): bool
    {
        return $this->hasOrderField('lines') && in_array($this->orderFields['lines'], $this->compositions, true);
    }

    public function hasOrderField(string $role): bool
    {
        // ⚠️ *0 is «not configured yet», as on the purchase side — the announcement fields start that way (D-1131).*
        return ($this->orderFields[$role] ?? 0) > 0;
    }

    public function hasPurchaseField(string $role): bool
    {
        // ⚠️ *0 is «not configured yet» — the cost shares start that way until their fields exist (D-1022).*
        return ($this->purchaseFields[$role] ?? 0) > 0;
    }

    public function currency(string $isoCode): int
    {
        if (! isset($this->currencies[strtoupper($isoCode)])) {
            throw WriteRefused::because('no unit node for currency ' . $isoCode);
        }

        return $this->currencies[strtoupper($isoCode)];
    }

    public function orderField(string $role): int
    {
        return $this->orderFields[$role] ?? throw WriteRefused::because('order field not configured: ' . $role);
    }

    public function purchaseField(string $role): int
    {
        return $this->purchaseFields[$role] ?? throw WriteRefused::because('purchase field not configured: ' . $role);
    }
}
