<?php declare(strict_types=1);

namespace Taxmod\Core\Import;

use Taxmod\Core\Exception\WriteRefused;
use Taxmod\Core\Port\ExchangeRates;


/**
 * Turns a reviewed proposal into the change list `taxmod/write-data` takes (D-936): an order record with the picked
 * items as purchase records, all in one act. Where the order's «lines» are a composition (D-1097) the purchases are
 * parts written inside the order's values; where they are an aggregation, records of their own the order names.
 *
 * ```mermaid
 * flowchart LR
 *   O["create order @o"] --> K{"lines a composition?"}
 *   K -- yes --> T["values of @o, lines = {p0: purchase …}"]
 *   K -- no --> P["create purchase @p0 … with its values"]
 *   P --> L["values of @o, lines = [@p0 …]"]
 * ```
 *
 * Shipping and fees are spread over all items of the order by their price, picked or not — leaving an item out does not
 * make the others dearer. Each purchase gets its two shares; the landed price per piece is calculated from them in the
 * model (D-1022), not written here.
 *
 * An amount in a foreign currency carries the ECB rate of the order date beside it (D-064, D-966); the euro figure is
 * derived on display, never stored.
 *
 * @see docs/pakete/import/konzept.md §3.6
 */
final class ChangeListBuilder
{
    private const TITLE_LENGTH = 45;

    public function __construct(private readonly TargetModel $target, private readonly ?ExchangeRates $rates = null)
    {
    }

    /**
     * @param list<int> $pickedLines indexes into $proposal->lines
     * @param string $originNote one sentence on where the data came from
     * @param string|null $receivedDate Y-m-d, when a delivery mail of the same order is taken over with it
     * @return list<array<string, mixed>> `mixed` because values nest by field kind
     */
    public function newOrder(OrderProposal $proposal, array $pickedLines, string $originNote, ?string $receivedDate = null): array
    {
        if ($pickedLines === []) {
            throw WriteRefused::because('no item picked');
        }

        $currency = $this->target->currency($proposal->currency);
        $rate = $this->frozenRate($proposal);
        // D-1739: «Händler» is the seller under its marketplace, created here when it is new; a shop stays the firm.
        [$merchant, $sellerChanges] = $this->target->merchantValue($proposal->platform, $proposal->counterparty);
        $orderValues = $this->onOrder([
            'title'         => $this->orderTitle($proposal, $pickedLines),
            'platform'      => $merchant,
            'order_number'  => $proposal->orderNumber,
            'merchant'      => $proposal->counterparty,
            'ordered_at'    => $proposal->orderDate,
            'origin'        => ['values' => [(string) $this->target->originDocumented]],
            'origin_note'   => $originNote,
            'shipping_cost' => $this->amount('shipping_cost', $proposal->shippingCost, $currency, $rate, true),
            'fees'          => $this->amount('fees', $proposal->fees, $currency, $rate, true),
            'total'         => $this->amount('total', $proposal->total, $currency, $rate, true),
            'tracking'      => $proposal->trackingNumbers === [] ? null : ['values' => $proposal->trackingNumbers],
            'received_at'   => $receivedDate,
            'shipped_at'    => $proposal->shippedDate,
        ]);

        $changes = [...$sellerChanges, ['op' => 'create_record', 'node' => $this->target->ordersNode, 'ref' => 'o']];
        $shares = self::costShares($proposal);
        $landed = $this->sharesKnown() ? [] : self::landedUnitPrices($proposal);
        $asParts = $this->target->linesAreParts();
        $lines = [];

        foreach ($pickedLines as $index) {
            $line = $proposal->lines[$index] ?? throw WriteRefused::because('no item ' . $index);
            $ref = 'p' . $index;
            $values = $this->purchaseValues($line, $currency, $rate, $shares[$index] ?? [], $landed[$index] ?? null, $originNote);

            // ⚠️ *A composition holds its purchases as parts (D-1097): a non-numeric key adds one, written with the order in one
            // set_values. The aggregation names records created beside it — both shapes stay, the model's kind picks.*
            if ($asParts) {
                $lines[$ref] = $values;

                continue;
            }

            $lines[] = '@' . $ref;
            $changes[] = ['op' => 'create_record', 'node' => $this->target->purchasesNode, 'ref' => $ref];
            $changes[] = ['op' => 'set_values', 'record' => '@' . $ref, 'values' => $values];
        }

        $orderValues[(string) $this->target->orderField('lines')] = $asParts ? $lines : ['values' => $lines];
        $changes[] = ['op' => 'set_values', 'record' => '@o', 'values' => $orderValues];

        return $changes;
    }

    /**
     * A record «Rechnung» linked to the order (D-1024): number, date, merchant, amount, paid or open, the PDF.
     *
     * @return list<array<string, mixed>> empty when the target has no invoices or the order has this invoice already
     */
    public function invoice(ExistingOrder $order, OrderProposal $proposal, string $originNote): array
    {
        $invoice = $proposal->invoice;

        if ($invoice === null || ! $this->target->takesInvoices() || in_array($invoice->number, $order->invoiceNumbers, true)) {
            return [];
        }

        $state = $invoice->paid === null ? null : ($this->target->paidStates[$invoice->paid ? 'paid' : 'open'] ?? null);
        $units = Money::toUnits($proposal->total);
        $byRole = [
            'title'          => trim('Rechnung ' . $invoice->number . ' · ' . $proposal->platform . ' ' . $proposal->orderNumber),
            'origin'         => ['values' => [(string) $this->target->originDocumented]],
            'origin_note'    => $originNote,
            'number'         => $invoice->number,
            'date'           => $invoice->date,
            'merchant'       => $proposal->counterparty ?? $proposal->platform,
            'total'          => $units === null ? null : ['0' => [
                (string) $this->target->amountField => Money::format($units),
                (string) $this->target->unitField   => (string) $this->target->currency($proposal->currency),
            ]],
            'status'         => $state === null ? null : (string) $state,
            'payment_method' => $invoice->paymentMethod,
            'document'       => $invoice->document,
            'orders'         => ['values' => [(string) $order->recordId]],
        ];
        $values = [];

        foreach ($byRole as $role => $value) {
            if ($this->target->hasInvoiceField($role)) {
                $values[(string) $this->target->invoiceFields[$role]] = $value;
            }
        }

        return [
            ['op' => 'create_record', 'node' => $this->target->invoicesNode, 'ref' => 'r'],
            ['op' => 'set_values', 'record' => '@r', 'values' => $this->withoutEmpty($values)],
        ];
    }

    /** @return list<array<string, mixed>> */
    public function delivered(ExistingOrder $order, string $date): array
    {
        // A sale has no «received» date — the buyer's delivery is not his to record.
        if (! $this->target->hasOrderField('received_at')) {
            return [];
        }

        return [['op' => 'set_values', 'record' => (string) $order->recordId, 'values' => [
            (string) $this->target->orderField('received_at') => $date,
        ]]];
    }

    /**
     * What a parcel service announces (D-1131): the expected day with its hours, and who handed the parcel over. A later
     * notice replaces the day and the hours, so a delay moves both; a day announced without hours empties the old hours.
     * The shipper is only filled, never replaced. Fields the target does not have are left out.
     *
     * @return list<array<string, mixed>> empty when the message announces nothing or the target has none of the fields
     */
    public function announced(ExistingOrder $order, OrderProposal $notice): array
    {
        $values = [];

        if ($notice->expectedDelivery !== null) {
            $values += $this->roleValue('expected_delivery', $notice->expectedDelivery);
            $values += $this->roleValue('delivery_window', $notice->deliveryWindow ?? '');
        }

        if ($notice->shipper !== null && $this->target->hasOrderField('shipper')
            && trim($order->values['shipper'] ?? '') === '') {
            $values += $this->roleValue('shipper', $notice->shipper);
        }

        return $values === [] ? [] : [['op' => 'set_values', 'record' => (string) $order->recordId, 'values' => $values]];
    }

    /** @return array<string, string> one field => value, or nothing where the target lacks the role */
    private function roleValue(string $role, string $value): array
    {
        return $this->target->hasOrderField($role) ? [(string) $this->target->orderField($role) => $value] : [];
    }

    /** @return list<array<string, mixed>> empty where the target has no «shipped on» — an order has none, a sale has */
    public function shippedOn(ExistingOrder $order, string $date): array
    {
        if (! $this->target->hasOrderField('shipped_at')) {
            return [];
        }

        return [['op' => 'set_values', 'record' => (string) $order->recordId, 'values' => [
            (string) $this->target->orderField('shipped_at') => $date,
        ]]];
    }

    /**
     * @param list<string> $trackingNumbers
     * @return list<array<string, mixed>> empty when every number is already there
     */
    public function shipped(ExistingOrder $order, array $trackingNumbers): array
    {
        $merged = array_values(array_unique([...$order->trackingNumbers, ...$trackingNumbers]));

        if ($merged === $order->trackingNumbers) {
            return [];
        }

        return [['op' => 'set_values', 'record' => (string) $order->recordId, 'values' => [
            (string) $this->target->orderField('tracking') => ['values' => $merged],
        ]]];
    }

    /**
     * The order fields taken from the source (D-964): what the model leaves empty, and the conflicts he picked.
     *
     * @param list<string> $roles from {@see OrderComparison::ROLES}
     * @return list<array<string, mixed>> empty when nothing is taken
     */
    public function completed(ExistingOrder $order, OrderProposal $proposal, array $roles): array
    {
        $differences = OrderComparison::between($proposal, $order);
        $currency = $this->target->currency($proposal->currency);
        $rate = $this->frozenRate($proposal);
        $values = [];
        $sellerChanges = [];

        foreach (array_intersect($roles, array_keys($differences)) as $role) {
            $field = (string) $this->target->orderField($role);

            // D-1739: a seller taken over lands in «Händler» — the same field as the platform — under its marketplace.
            if ($this->target->keepsSellers() && in_array($role, ['platform', 'merchant'], true)) {
                [$merchant, $sellerChanges] = $this->target->merchantValue($proposal->platform, $proposal->counterparty);
                $values[(string) $this->target->orderField('platform')] = $merchant;

                if ($role === 'platform') {
                    continue;
                }
            }

            $values[$field] = match ($role) {
                'platform'      => $this->target->platformValue($proposal->platform),
                'merchant'      => $proposal->counterparty,
                'ordered_at'    => $proposal->orderDate,
                'shipping_cost' => $this->amount($role, $proposal->shippingCost, $currency, $rate, true),
                'fees'          => $this->amount($role, $proposal->fees, $currency, $rate, true),
                'total'         => $this->amount($role, $proposal->total, $currency, $rate, true),
            };
        }

        $values = $this->withoutEmpty($values);
        $changes = $values === [] ? [] : [...$sellerChanges, ['op' => 'set_values', 'record' => (string) $order->recordId, 'values' => $values]];

        return [...$changes, ...$this->linePrices($order, $proposal, $currency, $rate)];
    }

    /** Places of a rate taken from a payment: the ECB writes four, a paid amount needs more to come back to the cent. */
    private const PAID_RATE_PLACES = 6;

    /**
     * A payment in the reference currency fixes the rate of an order in a foreign one (D-1717): rate = the order's total ÷ the
     * amount paid, written beside every amount of the order and its purchases in that currency, the amounts themselves unchanged.
     * The euro figures — and the landed prices calculated from them (D-1022) — then add up to what was really paid. Stefan,
     * 2026-12-05: «aber hier hätte man den bezahlten preis».
     *
     * ```mermaid
     * flowchart LR
     *   P["paid 300.95 EUR"] --> R["rate = 347.20 USD ÷ 300.95"]
     *   R --> O["order amounts: same USD, new rate"]
     *   R --> L["purchase amounts: same USD, new rate"]
     * ```
     *
     * @return list<array<string, mixed>> empty when the order is in the payment's currency, has no total, or the rate is set already
     */
    public function paid(ExistingOrder $order, OrderProposal $payment): array
    {
        [$total, $code] = self::splitAmount($order->values['total'] ?? null);
        $paid = Money::toUnits($payment->total);

        if ($total === null || $paid === null || $paid <= 0 || $this->target->rateField === null
            || strtoupper($code) === strtoupper($payment->currency) || strtoupper($payment->currency) !== TargetModel::REFERENCE_CURRENCY) {
            return [];
        }

        $rate = rtrim(rtrim(number_format((float) $total / ($paid / Money::SCALE), self::PAID_RATE_PLACES, '.', ''), '0'), '.');
        $currency = $this->target->currency($code);
        $orderValues = [];

        foreach (['shipping_cost', 'fees', 'total'] as $role) {
            [$amount, $unit] = self::splitAmount($order->values[$role] ?? null);

            if ($amount !== null && strtoupper($unit) === strtoupper($code)) {
                $orderValues[(string) $this->target->orderField($role)] = $this->amount($role, $amount, $currency, $rate, true);
            }
        }

        $orderValues = $this->withoutEmpty($orderValues);
        $changes = $orderValues === [] ? [] : [['op' => 'set_values', 'record' => (string) $order->recordId, 'values' => $orderValues]];

        foreach ($order->lines as $line) {
            $values = [];

            foreach ($line->amounts as $role => $held) {
                [$amount, $unit] = self::splitAmount($held);

                // ⚠️ *e2e 05.12.: with the cost shares the landed price is calculated (D-1022); a rate written beside it is refused
                // and the whole take fails — its euro figure follows the rates of the amounts it is calculated from.*
                if ($role === 'landed_unit_price' && $this->sharesKnown()) {
                    continue;
                }

                if ($amount !== null && strtoupper($unit) === strtoupper($code) && $this->target->hasPurchaseField($role)) {
                    $values[(string) $this->target->purchaseField($role)] = $this->amount($role, $amount, $currency, $rate);
                }
            }

            $values = $this->withoutEmpty($values);

            if ($values !== []) {
                $changes[] = ['op' => 'set_values', 'record' => (string) $line->recordId, 'values' => $values];
            }
        }

        return $changes;
    }

    /** @return array{0: ?string, 1: string} «22.29 USD» → ['22.29', 'USD'] */
    /**
     * A later payment (JLC asked and charged again) comes on top of the order: its amount is added to the fees and the total, and
     * spread over the purchases' fees shares, from which the landed prices are calculated (D-933, D-1022). The fees keep their own currency where they have one, else take the payment's;
     * a total in another currency gets the payment at the ECB rate of its day, or stays as it is without one. Stefan,
     * 2026-12-23: «kommt on top auf den preis».
     *
     * @return list<array<string, mixed>>
     */
    public function surcharge(ExistingOrder $order, OrderProposal $payment, bool $back = false): array
    {
        $paid = Money::toUnits($payment->total);

        if ($paid === null || $paid <= 0 || $payment->kind !== ProposalKind::Surcharge) {
            return [];
        }

        // The way back (D-1611): the same amount at the same day's rate taken off again.
        $paid = $back ? -$paid : $paid;

        $code = strtoupper($payment->currency);
        $values = [];

        foreach (['fees', 'total'] as $role) {
            if (! $this->target->hasOrderField($role)) {
                continue;
            }

            [$amount, $unit] = self::splitAmount($order->values[$role] ?? null);
            $unit = $amount === null ? $code : $unit;
            $added = $unit === $code ? $paid : $this->converted($paid, $code, $unit, (string) $payment->orderDate);

            if ($added === null) {
                continue;
            }

            $sum = Money::format((Money::toUnits($amount) ?? 0) + $added);
            $rate = $unit === TargetModel::REFERENCE_CURRENCY ? null : $this->frozenRate(new OrderProposal('', '', ProposalKind::Surcharge, $payment->orderDate, $unit));
            $values[(string) $this->target->orderField($role)] = $this->amount($role, $sum, $this->target->currency($unit), $rate, true);
        }

        $values = $this->withoutEmpty($values);
        $changes = $values === [] ? [] : [['op' => 'set_values', 'record' => (string) $order->recordId, 'values' => $values]];

        return [...$changes, ...$this->surchargeShares($order, $paid, $code, (string) $payment->orderDate)];
    }

    /**
     * The later payment spread over the order's purchases by their total price, added to each one's fees share, so the landed
     * price the model calculates from it (D-1022) carries it. Purchases without a total price get none.
     *
     * @return list<array<string, mixed>>
     */
    private function surchargeShares(ExistingOrder $order, int $paid, string $code, string $day): array
    {
        if (! $this->target->hasPurchaseField('fees_share')) {
            return [];
        }

        $weights = [];

        foreach ($order->lines as $line) {
            [$amount, $unit] = self::splitAmount($line->amounts['total_price'] ?? null);
            $units = Money::toUnits($amount);

            if ($units !== null && $units > 0) {
                $weights[$line->recordId] = [$units, $unit, $line];
            }
        }

        $sum = array_sum(array_map(static fn (array $w): int => $w[0], $weights));
        $changes = [];

        foreach ($weights as $recordId => [$units, $unit, $line]) {
            $added = $unit === $code ? $paid : $this->converted($paid, $code, $unit, $day);
            [$held, $heldUnit] = self::splitAmount($line->amounts['fees_share'] ?? null);

            if ($added === null || ($held !== null && $heldUnit !== $unit)) {
                continue;
            }

            $share = (int) round($added * $units / $sum);
            $rate = $unit === TargetModel::REFERENCE_CURRENCY ? null : $this->frozenRate(new OrderProposal('', '', ProposalKind::Surcharge, $day, $unit));
            $value = $this->amount('fees_share', Money::format((Money::toUnits($held) ?? 0) + $share), $this->target->currency($unit), $rate);

            if ($value !== null) {
                $changes[] = ['op' => 'set_values', 'record' => (string) $recordId, 'values' => [(string) $this->target->purchaseField('fees_share') => $value]];
            }
        }

        return $changes;
    }

    /** Units of one currency in another at the ECB quotes of the day (foreign units per euro); null without a quote. */
    private function converted(int $units, string $from, string $to, string $day): ?int
    {
        $quote = fn (string $code): ?float => $code === TargetModel::REFERENCE_CURRENCY ? 1.0
            : (($q = $this->rates?->quoteOn($code, substr($day, 0, 10))) === null || (float) $q <= 0.0 ? null : (float) $q);
        $fromQuote = $quote($from);
        $toQuote = $quote($to);

        return $fromQuote === null || $toQuote === null || $day === '' ? null : (int) round($units / $fromQuote * $toQuote);
    }

    private static function splitAmount(?string $held): array
    {
        if ($held === null || preg_match('/^\s*(-?[\d.]+)\s+([A-Za-z]{3})\s*$/', $held, $match) !== 1) {
            return [null, ''];
        }

        return [$match[1], strtoupper($match[2])];
    }

    /**
     * The empty prices of the order's purchases, from the source (D-986). Not a choice like the order fields: nothing
     * the model holds is overwritten, so there is nothing to decide.
     *
     * @return list<array<string, mixed>>
     */
    private function linePrices(ExistingOrder $order, OrderProposal $proposal, int $currency, ?string $rate): array
    {
        $fills = OrderComparison::lineFills($proposal, $order);

        if ($fills === []) {
            return [];
        }

        $shares = self::costShares($proposal);
        $landed = $this->sharesKnown() ? [] : self::landedUnitPrices($proposal);
        $byId = [];

        foreach ($order->lines as $line) {
            $byId[$line->recordId] = $line;
        }

        $changes = [];

        foreach ($fills as $recordId => $index) {
            $line = $byId[$recordId];
            $source = $proposal->lines[$index];
            $unit = Money::toUnits($source->unitPrice);
            $values = [];

            foreach ([
                'unit_price'        => $source->unitPrice,
                'total_price'       => $unit === null || $source->quantity === null ? null : Money::format((int) round($unit * $source->quantity)),
                'shipping_share'    => $shares[$index]['shipping'] ?? null,
                'fees_share'        => $shares[$index]['fees'] ?? null,
                'landed_unit_price' => $landed[$index] ?? null,
            ] as $role => $amount) {
                if (in_array($role, $line->filled, true) || ! $this->target->hasPurchaseField($role)) {
                    continue;
                }

                // ⚠️ *Shares only beside a price written from the same mail: an older price may already hold the shipping (D-933),
                // and a share beside it would count it twice (D-1022).*
                if (str_ends_with($role, '_share') && in_array('unit_price', $line->filled, true)) {
                    continue;
                }

                $values[$this->target->purchaseField($role)] = $this->amount($role, $amount, $currency, $rate);
            }

            $values = $this->withoutEmpty($values);

            if ($values !== []) {
                $changes[] = ['op' => 'set_values', 'record' => (string) $recordId, 'values' => $values];
            }
        }

        return $changes;
    }

    /**
     * @param  array{shipping?: ?string, fees?: ?string} $share
     * @return array<string, mixed>
     */
    private function purchaseValues(ProposalLine $line, int $currency, ?string $rate, array $share, ?string $landedUnitPrice, string $originNote): array
    {
        $unit = Money::toUnits($line->unitPrice);
        $values = [];

        // ⚠️ *A role the target does not name is left out, not refused: a sold item has no total and no cost shares
        // (D-977). The landed price of a sale would be the selling price plus shipping — not his cost.*
        foreach ([
            'title'             => $line->title,
            'quantity'          => $line->quantity === null ? null : $this->quantityValue(self::quantity($line->quantity)),
            'article_number'    => $line->articleNumber,
            'unit_price'        => $this->amount('unit_price', $line->unitPrice, $currency, $rate),
            'total_price'       => $unit === null || $line->quantity === null ? null : $this->amount('total_price', Money::format((int) round($unit * $line->quantity)), $currency, $rate),
            'shipping_share'    => $this->amount('shipping_share', $share['shipping'] ?? null, $currency, $rate),
            'fees_share'        => $this->amount('fees_share', $share['fees'] ?? null, $currency, $rate),
            'landed_unit_price' => $this->amount('landed_unit_price', $landedUnitPrice, $currency, $rate),
            'origin'            => ['values' => [(string) $this->target->originDocumented]],
            'origin_note'       => $originNote,
            // The source's product picture — the boundary has loaded it into the library by now; a new purchase only (D-1079).
            'images'            => $line->imageUrl === null ? null : ['values' => [$line->imageUrl]],
        ] as $role => $value) {
            if ($this->target->hasPurchaseField($role)) {
                $values[$this->target->purchaseField($role)] = $value;
            }
        }

        return $this->withoutEmpty($values);
    }

    /**
     * Whether the target names the cost shares. Without them the landed price is written as before (D-933); with them the
     * model calculates it (D-1022) and it is not written.
     */
    private function sharesKnown(): bool
    {
        return $this->target->hasPurchaseField('shipping_share') || $this->target->hasPurchaseField('fees_share');
    }

    /**
     * Each line's share of shipping and of fees, spread by item value (D-933, D-1022); a share of nothing is left out,
     * since an empty share counts as zero in the landed price.
     *
     * @return array<int, array{shipping: ?string, fees: ?string}> line index => shares of the whole line
     */
    public static function costShares(OrderProposal $proposal): array
    {
        $lineTotals = [];

        foreach ($proposal->lines as $index => $line) {
            $unit = Money::toUnits($line->unitPrice);

            if ($unit === null || $line->quantity === null || $line->quantity <= 0) {
                return [];
            }

            $lineTotals[$index] = $unit * $line->quantity;
        }

        $sum = array_sum($lineTotals);
        $spread = static function (int $extra, int|float $lineTotal) use ($sum, $lineTotals): ?string {
            $share = (int) round($sum == 0 ? $extra / count($lineTotals) : $extra * $lineTotal / $sum);

            return $share === 0 ? null : Money::format($share);
        };
        $shipping = Money::toUnits($proposal->shippingCost) ?? 0;
        $fees = Money::toUnits($proposal->fees) ?? 0;
        $shares = [];

        foreach ($lineTotals as $index => $lineTotal) {
            $shares[$index] = ['shipping' => $spread($shipping, $lineTotal), 'fees' => $spread($fees, $lineTotal)];
        }

        return $shares;
    }

    /**
     * Price per piece plus its share of shipping and fees, spread by item value (D-933) — what the inbox shows; the model
     * calculates the same from the shares (D-1022).
     *
     * @return array<int, string> line index => landed price per piece
     */
    public static function landedUnitPrices(OrderProposal $proposal): array
    {
        $lineTotals = [];

        foreach ($proposal->lines as $index => $line) {
            $unit = Money::toUnits($line->unitPrice);

            if ($unit === null || $line->quantity === null || $line->quantity <= 0) {
                return [];
            }

            $lineTotals[$index] = $unit * $line->quantity;
        }

        $sum = array_sum($lineTotals);
        $extra = (Money::toUnits($proposal->shippingCost) ?? 0) + (Money::toUnits($proposal->fees) ?? 0);
        $landed = [];

        foreach ($lineTotals as $index => $lineTotal) {
            $share = $sum == 0 ? $extra / count($lineTotals) : $extra * $lineTotal / $sum;
            $landed[$index] = Money::format((int) round(($lineTotal + $share) / $proposal->lines[$index]->quantity));
        }

        return $landed;
    }

    /**
     * A unit value: amount, currency and, in a foreign currency, the frozen rate, always under key «0»: the write fills the part
     * the record holds there and creates one where it holds none.
     *
     * ⚠️ *Prüftor 04.12.: a name («neu») was chosen for fields missing from the configured required parts — a sale holding its
     * «Versandkosten» part with the preset unit refused it («already holds part»). Whether a part is held is known at the write,
     * not here.*
     *
     * @return array<string, array<string, string>>|null
     */
    private function amount(string $role, ?string $amount, int $currency, ?string $rate, bool $onOrder = false): ?array
    {
        $units = Money::toUnits($amount);

        if ($units === null) {
            return null;
        }

        if (! ($onOrder ? $this->target->hasOrderField($role) : $this->target->hasPurchaseField($role))) {
            return null;
        }

        $field = $onOrder ? $this->target->orderField($role) : $this->target->purchaseField($role);

        $part = [
            (string) $this->target->amountField => Money::format($units),
            (string) $this->target->unitField   => (string) $currency,
        ];

        if ($rate !== null && $this->target->rateField !== null) {
            $part[(string) $this->target->rateField] = $rate;
        }

        return ['0' => $part];
    }

    /**
     * The ECB quote of the order date; none in the reference currency (D-067: the rate is 1 and nothing is stored), none
     * without a date, and none when no rate is known — the amount is then written without one rather than refused.
     */
    private function frozenRate(OrderProposal $proposal): ?string
    {
        $isoCode = strtoupper($proposal->currency);
        $date = substr((string) $proposal->orderDate, 0, 10);

        if ($isoCode === TargetModel::REFERENCE_CURRENCY || $this->rates === null || $this->target->rateField === null || $date === '') {
            return null;
        }

        return $this->rates->quoteOn($isoCode, $date);
    }

    /**
     * «Reichelt I-123456 · LM317 Spannungsregler (+2)», as the Python importer named orders.
     *
     * @param list<int> $pickedLines
     */
    private function orderTitle(OrderProposal $proposal, array $pickedLines): string
    {
        $first = self::shorten($proposal->lines[$pickedLines[0]]->title ?? '');
        $more = count($pickedLines) > 1 ? sprintf(' (+%d)', count($pickedLines) - 1) : '';

        return trim($proposal->platform . ' ' . $proposal->orderNumber . ($first === '' ? '' : ' · ' . $first . $more));
    }

    /**
     * The order's values by relation id. Title, platform and number are what the order is found by, so a target without
     * them is refused; any other role the target does not name is left out.
     *
     * @param array<string, mixed> $byRole
     * @return array<string, mixed>
     */
    private function onOrder(array $byRole): array
    {
        $values = [];

        foreach ($byRole as $role => $value) {
            if (in_array($role, ['title', 'platform', 'order_number'], true) || $this->target->hasOrderField($role)) {
                $values[$this->target->orderField($role)] = $value;
            }
        }

        return $this->withoutEmpty($values);
    }

    private static function shorten(string $text): string
    {
        if (mb_strlen($text) <= self::TITLE_LENGTH) {
            return $text;
        }

        $cut = mb_substr($text, 0, self::TITLE_LENGTH);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space === false ? $cut : mb_substr($cut, 0, $space), ' -–,/') . ' …';
    }

    /**
     * D-1669: the quantity as the field takes it — the number while it holds plain numbers, its part («0»: held, else new) with the number and «Stück»
     * once it holds unit values (a source counts pieces). A sale's quantity stays a number: {@see TargetModel::forSales()} names no unit.
     *
     * @return string|array<string, array<string, string>>
     */
    private function quantityValue(string $number): string|array
    {
        return $this->target->quantityUnit === 0 ? $number
            : ['0' => [(string) $this->target->amountField => $number, (string) $this->target->unitField => (string) $this->target->quantityUnit]];
    }

    private static function quantity(float $quantity): string
    {
        return $quantity == floor($quantity) ? (string) (int) $quantity : (string) $quantity;
    }

    /**
     * @param array<int, mixed> $values
     * @return array<string, mixed>
     */
    private function withoutEmpty(array $values): array
    {
        $kept = [];

        foreach ($values as $relation => $value) {
            if ($value !== null && $value !== '') {
                $kept[(string) $relation] = $value;
            }
        }

        return $kept;
    }
}
