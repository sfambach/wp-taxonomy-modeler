<?php declare(strict_types=1);

namespace Taxmod\WordPress\Import;

use Taxmod\Core\Import\ExistingLine;
use Taxmod\Core\Import\ExistingOrder;
use Taxmod\Core\Import\LooseMatch;
use Taxmod\Core\Import\OrderComparison;
use Taxmod\Core\Import\OrderProposal;
use Taxmod\Core\Import\PlatformFirms;
use Taxmod\Core\Import\ProposalKind;
use Taxmod\Core\Import\TargetModel;
use Taxmod\WordPress\Currency\EcbRates;
use Taxmod\WordPress\Persistence\WpdbRecordRepository;
use WP_Error;

/**
 * The inbox writes and reads the model only through the abilities, as the logged-in user — the same path and rights
 * an outside importer has (D-936). Orders are read once per request, not per proposal (CD-7).
 *
 * @see docs/pakete/import/konzept.md §3.6
 */
final class ModelGateway
{
    /** @var array<string, ExistingOrder>|null platform|number (lower case) => order */
    private ?array $orders = null;

    /** @var array<string, string> platform|number => platform as written */
    private array $platforms = [];

    /** @var array<string, string> platform|number => order number as written */
    private array $numbers = [];

    private string $surchargeNumber = '';

    /** How many orders {@see self::surchargeOrder()} found in the weeks before the payment, the last time it was asked. */
    private int $surchargeCandidates = 0;

    private ?self $sales = null;

    /** The firms «platform» points at once it is a reference (D-1487); `null` while it is text. Read with the orders. */
    private ?PlatformFirms $firms = null;

    public function __construct(public readonly TargetModel $target)
    {
    }

    /**
     * The gateway a proposal is looked up and written through: a sale goes to «Verkäufe» (D-977), everything else to the
     * orders. `null` for a sale while the sale targets are not set.
     */
    public function side(OrderProposal $proposal): ?self
    {
        if ($proposal->kind !== ProposalKind::Sold) {
            return $this;
        }

        $sales = $this->target->forSales();

        return $sales === null ? null : ($this->sales ??= new self($sales));
    }

    public static function available(): bool
    {
        return function_exists('wp_get_ability') && wp_get_ability('taxmod/write-data') !== null;
    }

    /**
     * @param list<array<string, mixed>> $changes
     * @return array<string, int>|WP_Error ref => record id
     */
    public function write(array $changes): array|WP_Error
    {
        $result = $this->execute('taxmod/write-data', ['changes' => $changes]);

        if ($result instanceof WP_Error) {
            return $result;
        }

        $this->orders = null;

        return array_map('intval', (array) ($result['refs'] ?? []));
    }

    public function findOrder(string $platform, string $orderNumber): ExistingOrder|WP_Error|null
    {
        if ($this->orders === null) {
            $loaded = $this->loadOrders();

            if ($loaded instanceof WP_Error) {
                return $loaded;
            }

            $this->orders = $loaded;
        }

        $canonical = $this->canonical($platform);

        // D-1487: a name that names no firm finds only what D-1405 lets an order without platform be found by.
        if ($canonical === '' && trim($platform) !== '') {
            return $this->orderWithoutPlatform($platform, $orderNumber);
        }

        return $this->orders[self::key($canonical, $orderNumber)] ?? $this->orderWithoutPlatform($platform, $orderNumber);
    }

    /**
     * The targets a change list is built for: with the firms «platform» points at (D-1487), so a new order gets the firm,
     * not text. Reads the orders if they are not read yet.
     */
    public function writingTarget(): TargetModel|WP_Error
    {
        if ($this->orders === null) {
            $loaded = $this->loadOrders();

            if ($loaded instanceof WP_Error) {
                return $loaded;
            }

            $this->orders = $loaded;
        }

        return $this->target->withPlatformFirms($this->firms);
    }

    /** What a platform is compared by: the name while the field is text, the firm's word — or '' — once it is a reference. */
    private function canonical(string $platform): string
    {
        return $this->firms === null ? trim($platform) : $this->firms->canonical($platform);
    }

    /**
     * D-1405: an order made in the Einkauf before the mail came names no platform. It is the same order only when its merchant
     * is empty or is the platform itself — the number alone is not enough. What it lacks is then filled (D-964, D-1250).
     */
    private function orderWithoutPlatform(string $platform, string $orderNumber): ?ExistingOrder
    {
        $order = trim($platform) === '' ? null : ($this->orders[self::key('', $orderNumber)] ?? null);
        $merchant = mb_strtolower(trim((string) ($order?->counterparty ?? '')));

        return $order !== null && ($merchant === '' || $merchant === mb_strtolower(trim($platform))) ? $order : null;
    }

    /**
     * D-1927: the orders of a shop not yet received, whose purchases a parcel of another order may hold.
     *
     * @return list<ExistingOrder>|WP_Error
     */
    public function openOrdersOf(string $platform, int $except): array|WP_Error
    {
        if ($this->orders === null) {
            $loaded = $this->loadOrders();

            if ($loaded instanceof WP_Error) {
                return $loaded;
            }

            $this->orders = $loaded;
        }

        $open = [];

        foreach ($this->orders as $key => $order) {
            if ($order->recordId !== $except && ($order->receivedAt === null || $order->receivedAt === '') && $order->lines !== []
                && mb_strtolower($this->platforms[$key] ?? '') === mb_strtolower($this->canonical($platform))) {
                $open[] = $order;
            }
        }

        return $open;
    }

    /** The order a proposal without a number belongs to, by seller or title within 14 days (LooseMatch). */
    public function findLoose(OrderProposal $proposal): ExistingOrder|WP_Error|null
    {
        if ($this->orders === null) {
            $loaded = $this->loadOrders();

            if ($loaded instanceof WP_Error) {
                return $loaded;
            }

            $this->orders = $loaded;
        }

        // ⚠️ *A tracking number names one parcel whatever shop sent it — a carrier's mail does not know the shop (D-1020).*
        foreach ($this->orders as $order) {
            if (LooseMatch::sharesTracking($proposal->trackingNumbers, $order->trackingNumbers)) {
                return $order;
            }
        }

        if ($proposal->kind === ProposalKind::Paid) {
            return $this->paidOrder($proposal);
        }

        $parcels = [];

        foreach ($this->orders as $key => $order) {
            if (mb_strtolower($this->platforms[$key] ?? '') !== mb_strtolower($this->canonical($proposal->platform))) {
                continue;
            }

            if (LooseMatch::matchesOrder($proposal, $order)) {
                return $order;
            }

            if (LooseMatch::parcelMatches($proposal, $order)) {
                $parcels[] = $order;
            }
        }

        // ⚠️ *Only an unambiguous order gets the parcel (D-1067): two candidates and the box waits for him.*
        return count($parcels) === 1 ? $parcels[0] : null;
    }

    /**
     * The one order of the payment's shop it pays (D-1717), its total brought to euro with the ECB rate of its day; two
     * candidates or none and the payment waits in the inbox for him, as a parcel does (D-1067).
     */
    private function paidOrder(OrderProposal $payment): ?ExistingOrder
    {
        $rates = new EcbRates();
        $found = [];

        foreach ((array) $this->orders as $key => $order) {
            if (mb_strtolower($this->platforms[$key] ?? '') !== mb_strtolower($this->canonical($payment->platform))) {
                continue;
            }

            if (LooseMatch::paymentMatches($payment, $order, self::inEuro($order, $rates))) {
                $found[] = $order;
            }
        }

        return count($found) === 1 ? $found[0] : null;
    }

    /**
     * The order a later payment belongs to (Stefan 2026-12-23): the newest order of its shop placed more than a few days and at
     * most weeks before it ({@see LooseMatch::surchargeMatches()}); null while any order of its days matches it as its payment,
     * or none is near.
     */
    public function surchargeOrder(OrderProposal $payment): ExistingOrder|WP_Error|null
    {
        if ($this->orders === null) {
            $loaded = $this->loadOrders();

            if ($loaded instanceof WP_Error) {
                return $loaded;
            }

            $this->orders = $loaded;
        }

        $rates = new EcbRates();
        $newest = null;
        $newestNumber = '';
        $this->surchargeCandidates = 0;

        foreach ($this->orders as $key => $order) {
            if (mb_strtolower($this->platforms[$key] ?? '') !== mb_strtolower($this->canonical($payment->platform))) {
                continue;
            }

            // A payment of its own days is the order's payment, not a later one (D-1717).
            if (LooseMatch::paymentMatches($payment, $order, self::inEuro($order, $rates))) {
                return null;
            }

            if (LooseMatch::surchargeMatches($payment, $order)) {
                $this->surchargeCandidates++;
            }

            if (LooseMatch::surchargeMatches($payment, $order) && ($newest === null || (string) $order->orderDate > (string) $newest->orderDate)) {
                $newest = $order;
                $newestNumber = $this->numbers[$key] ?? '';
            }
        }

        $this->surchargeNumber = $newestNumber;

        return $newest;
    }

    /**
     * Whether {@see self::surchargeOrder()} found exactly one order in those weeks — then the later payment is unambiguous and
     * is taken without asking (Stefan 2026-12-26 «alles, was eindeutig ist, möchten wir nicht mehr erfragen»).
     */
    public function surchargeUnique(): bool
    {
        return $this->surchargeCandidates === 1;
    }

    /** The order number of the order {@see self::surchargeOrder()} found last. */
    public function surchargeNumber(): string
    {
        return $this->surchargeNumber;
    }

    private static function inEuro(ExistingOrder $order, EcbRates $rates): ?float
    {
        if (preg_match('/^(-?[\d.]+)\s+([A-Z]{3})$/', (string) ($order->values['total'] ?? ''), $match) !== 1) {
            return null;
        }

        if ($match[2] === TargetModel::REFERENCE_CURRENCY) {
            return (float) $match[1];
        }

        $quote = $order->orderDate === null ? null : $rates->quoteOn($match[2], substr($order->orderDate, 0, 10));

        return $quote === null || (float) $quote <= 0.0 ? null : (float) $match[1] / (float) $quote;
    }

    /** @return array<string, ExistingOrder>|WP_Error */
    private function loadOrders(): array|WP_Error
    {
        $node = $this->execute('taxmod/read-node', ['node' => $this->target->ordersNode]);

        if ($node instanceof WP_Error) {
            return $node;
        }

        $platformField = $this->target->orderField('platform');
        $firms = $this->firmsOf($node, $platformField);

        if ($firms instanceof WP_Error) {
            return $firms;
        }

        $this->firms = $firms;
        $numberField = $this->target->orderField('order_number');
        // A role the target does not name (a sale has no «received») matches no relation.
        $trackingField = $this->target->hasOrderField('tracking') ? $this->target->orderField('tracking') : -1;
        $receivedField = $this->target->hasOrderField('received_at') ? $this->target->orderField('received_at') : -2;
        $merchantField = $this->target->orderField('merchant');
        $orderedField = $this->target->orderField('ordered_at');
        $titleField = $this->target->orderField('title');
        $linesField = $this->target->hasOrderField('lines') ? $this->target->orderField('lines') : -3;
        $shipperField = $this->target->hasOrderField('shipper') ? $this->target->orderField('shipper') : -4;
        $shippedField = $this->target->hasOrderField('shipped_at') ? $this->target->orderField('shipped_at') : -5;
        $amountFields = [];

        foreach (array_filter(['shipping_cost', 'fees', 'total'], $this->target->hasOrderField(...)) as $role) {
            $amountFields[$this->target->orderField($role)] = $role;
        }

        $found = [];
        $partIds = [];
        $this->platforms = [];
        $this->numbers = [];

        foreach ((array) ($node['records'] ?? []) as $record) {
            $platform = '';
            $number = '';
            $tracking = [];
            $received = null;
            $merchant = null;
            $seller = null;
            $ordered = null;
            $title = '';
            $parts = [];
            $lines = [];
            $shipper = null;
            // '' where the target has a «shipped on» and it is empty, null where it has none — only the first makes a mail news.
            $shipped = $shippedField > 0 ? '' : null;

            foreach ((array) ($record['values'] ?? []) as $value) {
                if (isset($amountFields[(int) $value['relation_id']])) {
                    $parts[$amountFields[(int) $value['relation_id']]] = (int) $value['value'];
                    $partIds[] = (int) $value['value'];

                    continue;
                }

                match ((int) $value['relation_id']) {
                    $platformField => [$platform, $seller] = $firms === null ? [(string) $value['value'], null] : [(string) $firms->wordOf((int) $value['value']), $firms->sellerName((int) $value['value'])],
                    $numberField   => $number = (string) $value['value'],
                    $trackingField => $tracking[] = (string) $value['value'],
                    $receivedField => $received = (string) $value['value'],
                    $merchantField => $merchant = (string) $value['value'],
                    $orderedField  => $ordered = (string) $value['value'],
                    $titleField    => $title .= ' ' . (string) $value['value'],
                    $linesField    => $lines[] = (int) $value['value'],
                    $shipperField  => $shipper = (string) $value['value'],
                    $shippedField  => $shipped = (string) $value['value'],
                    default        => null,
                };
            }

            // D-1739: the seller «Händler» names is the merchant; the old text only where it names none.
            $merchant = $seller ?? $merchant;

            if ($number !== '') {
                $found[self::key($platform, $number)] = [(int) $record['id'], $tracking, $received, $merchant, $ordered, trim($title), $parts, $lines, $shipper, $shipped];
                $this->platforms[self::key($platform, $number)] = trim($platform);
                $this->numbers[self::key($platform, $number)] = trim($number);
            }
        }

        // ⚠️ *The amounts are parts — records of their own. One read for all of them (`CD-7`), straight from the table,
        // because read-node would hand back every amount record of the installation (D-964).*
        $purchases = $this->purchases(array_merge(...array_column($found, 7)));
        $amounts = $this->amounts([...$partIds, ...array_merge(...array_map(static fn (array $line): array => array_values($line['parts']), array_values($purchases)))]);
        $orders = [];
        $invoices = $this->invoiceNumbers();

        if ($invoices instanceof WP_Error) {
            return $invoices;
        }

        foreach ($found as $key => [$id, $tracking, $received, $merchant, $ordered, $title, $parts, $lineIds, $shipper, $shipped]) {
            $values = ['platform' => $this->platforms[$key] ?? ''] + array_filter([
                'shipper'    => $shipper,
                'merchant'   => $merchant,
                'ordered_at' => $ordered === null ? null : substr($ordered, 0, 10),
            ], static fn (?string $value): bool => $value !== null && $value !== '');

            foreach ($parts as $role => $partId) {
                if (isset($amounts[$partId])) {
                    $values[$role] = $amounts[$partId];
                }
            }

            $existingLines = [];

            foreach ($lineIds as $lineId) {
                if (isset($purchases[$lineId])) {
                    $line = $purchases[$lineId];
                    $held = array_map(static fn (int $part): ?string => $amounts[$part] ?? null, $line['parts']);
                    $existingLines[] = new ExistingLine($lineId, $line['title'], $line['parts'], array_keys(array_filter($held)), array_filter($held));
                }
            }

            $orders[$key] = new ExistingOrder($id, $tracking, $received, $merchant, $ordered, $title, $values, $existingLines, $invoices[$id] ?? [], $shipped, $firms);
        }

        return $orders;
    }

    /**
     * The firms «platform» points at (D-1487): a field read-node marks as choosing records, and its target's records are the
     * firms, each by its own word — one query, paged. `null` while the field is text.
     *
     * @param array<string, mixed> $node the answer of taxmod/read-node; `mixed` because it nests
     */
    private function firmsOf(array $node, int $platformField): PlatformFirms|WP_Error|null
    {
        $field = null;

        foreach ((array) ($node['fields'] ?? []) as $candidate) {
            if ((int) ($candidate['relation_id'] ?? 0) === $platformField) {
                $field = $candidate;
            }
        }

        if ($field === null || empty($field['records'])) {
            return null;
        }

        $words = [];
        $at = [];
        $offset = 0;
        $sellerNode = $this->target->keepsSellers() ? (int) $this->target->sellerFields['node'] : 0;

        do {
            $page = $this->execute('taxmod/query', ['node' => (int) $field['target'], 'limit' => 500, 'offset' => $offset]);

            if ($page instanceof WP_Error) {
                return $page;
            }

            foreach ((array) ($page['records'] ?? []) as $record) {
                // D-1739: a seller is no firm a source names — it is read below, with its marketplace.
                if ($sellerNode > 0 && (int) ($record['node'] ?? 0) === $sellerNode) {
                    continue;
                }

                $words[(int) $record['id']] = (string) ($record['word'] ?? '');
                $at[(int) $record['id']] = (int) ($record['node'] ?? 0);
            }

            $offset += 500;
        } while ($offset < (int) ($page['total'] ?? 0));

        if ($sellerNode === 0) {
            return new PlatformFirms($words);
        }

        $sellers = $this->sellers($sellerNode);

        return $sellers instanceof WP_Error ? $sellers : new PlatformFirms($words, $sellers[0], array_keys(array_intersect($at, [$sellers[1]])));
    }

    /**
     * D-1739: the sellers with their name and marketplace, and the node «Marktplatz» chooses from — read-node pages of 1000, ids
     * as stored.
     *
     * @return array{0: array<int, array{0: string, 1: int}>, 1: int}|WP_Error
     */
    private function sellers(int $node): array|WP_Error
    {
        $name = (int) $this->target->sellerFields['name'];
        $market = (int) $this->target->sellerFields['marketplace'];
        $sellers = [];
        $marketNode = 0;
        $offset = 0;

        do {
            $page = $this->execute('taxmod/read-node', ['node' => $node, 'compact' => true, 'used_by' => false, 'fields' => [$name, $market], 'limit' => 1000, 'offset' => $offset]);

            if ($page instanceof WP_Error) {
                return $page;
            }

            foreach ((array) ($page['fields'] ?? []) as $field) {
                if ((int) ($field['relation_id'] ?? 0) === $market) {
                    $marketNode = (int) ($field['target'] ?? 0);
                }
            }

            foreach ((array) ($page['records'] ?? []) as $record) {
                $v = (array) ($record['v'] ?? []);
                $sellers[(int) $record['id']] = [trim((string) ($v[$name] ?? '')), (int) ($v[$market] ?? 0)];
            }

            $offset += 1000;
        } while ($offset < (int) ($page['total_records'] ?? 0));

        return [$sellers, $marketNode];
    }

    /**
     * The numbers of the invoices each order has (D-1024), in one read of «Rechnungen» (`CD-7`).
     *
     * @return array<int, list<string>>|WP_Error order record id => invoice numbers
     */
    private function invoiceNumbers(): array|WP_Error
    {
        if (! $this->target->takesInvoices()) {
            return [];
        }

        $node = $this->execute('taxmod/read-node', ['node' => $this->target->invoicesNode]);

        if ($node instanceof WP_Error) {
            return $node;
        }

        $numberField = $this->target->invoiceFields['number'];
        $ordersField = $this->target->invoiceFields['orders'];
        $numbers = [];

        foreach ((array) ($node['records'] ?? []) as $record) {
            $number = '';
            $orders = [];

            foreach ((array) ($record['values'] ?? []) as $value) {
                match ((int) $value['relation_id']) {
                    $numberField => $number = (string) $value['value'],
                    $ordersField => $orders[] = (int) $value['value'],
                    default      => null,
                };
            }

            foreach ($number === '' ? [] : $orders as $order) {
                $numbers[$order][] = $number;
            }
        }

        return $numbers;
    }

    /**
     * The purchases under the orders, with their title and price parts — one read for all (`CD-7`, D-986).
     *
     * @param list<int> $ids
     * @return array<int, array{title: string, parts: array<string, int>}>
     */
    private function purchases(array $ids): array
    {
        $roles = [];

        foreach (['unit_price', 'total_price', 'landed_unit_price', 'shipping_share', 'fees_share'] as $role) {
            if ($this->target->hasPurchaseField($role)) {
                $roles[$this->target->purchaseField($role)] = $role;
            }
        }

        $titleField = $this->target->hasPurchaseField('title') ? $this->target->purchaseField('title') : -1;
        $out = [];

        foreach ((new WpdbRecordRepository())->valuesOfMany(array_values(array_unique($ids))) as $id => $values) {
            $line = ['title' => '', 'parts' => []];

            foreach ($values as $value) {
                if ($value->relationId === $titleField) {
                    $line['title'] = (string) $value->value->rawValue();
                } elseif (isset($roles[$value->relationId])) {
                    $line['parts'][$roles[$value->relationId]] = (int) $value->value->rawValue();
                }
            }

            $out[(int) $id] = $line;
        }

        return $out;
    }

    /**
     * @param list<int> $partIds
     * @return array<int, string> part record id => «4.5 EUR»
     */
    private function amounts(array $partIds): array
    {
        $codes = array_flip($this->target->currencies);
        $out = [];

        foreach ((new WpdbRecordRepository())->valuesOfMany(array_values(array_unique($partIds))) as $partId => $values) {
            $amount = null;
            $unit = '';

            foreach ($values as $value) {
                if ($value->relationId === $this->target->amountField) {
                    $amount = $value->value->rawValue();
                } elseif ($value->relationId === $this->target->unitField) {
                    $unit = (string) ($codes[(int) $value->value->rawValue()] ?? $value->value->rawValue());
                }
            }

            $formatted = OrderComparison::amount($amount, $unit);

            if ($formatted !== null) {
                $out[(int) $partId] = $formatted;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    private function execute(string $name, array $input): array|WP_Error
    {
        $ability = function_exists('wp_get_ability') ? wp_get_ability($name) : null;

        if ($ability === null) {
            return new WP_Error('taxmod_no_ability', __('The abilities of the Taxonomy Modeller are not available.', 'taxmod'));
        }

        $result = $ability->execute($input);

        return $result instanceof WP_Error ? $result : (array) $result;
    }

    private static function key(string $platform, string $orderNumber): string
    {
        return mb_strtolower(trim($platform)) . '|' . mb_strtolower(trim($orderNumber));
    }
}
