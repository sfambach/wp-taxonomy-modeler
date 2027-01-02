<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\TestCase;
use Taxmod\Core\Import\InvoiceFacts;
use Taxmod\Core\Import\OrderProposal;
use Taxmod\Core\Import\ProposalKind;
use Taxmod\Core\Import\ProposalLine;
use Taxmod\Core\Import\ChangeListBuilder;
use Taxmod\Core\Import\ExistingLine;
use Taxmod\Core\Import\ExistingOrder;
use Taxmod\Core\Import\Money;
use Taxmod\Core\Import\OrderComparison;
use Taxmod\Core\Import\TargetModel;
use Taxmod\Core\Exception\WriteRefused;
use Taxmod\Core\Port\ExchangeRates;

final class ImportChangeListTest extends TestCase
{
    public function testPickedItemsOnlyAndLandedPriceOverAllItems(): void
    {
        $proposal = new OrderProposal('Reichelt', 'I-123456', ProposalKind::Ordered, '2026-10-20', 'EUR', [
            new ProposalLine('LM317', 10, '0.50', 'LM 317'),
            new ProposalLine('Lochraster', 1, '5.00', 'H25PR'),
        ], shippingCost: '5.95', total: '16.95', counterparty: 'reichelt elektronik');

        $builder = new ChangeListBuilder(self::target());
        $changes = $builder->newOrder($proposal, [0], 'Aus Mail.');

        self::assertCount(4, $changes);
        self::assertSame(['op' => 'create_record', 'node' => 10, 'ref' => 'o'], $changes[0]);
        self::assertSame(['op' => 'create_record', 'node' => 20, 'ref' => 'p0'], $changes[1]);

        $purchase = $changes[2]['values'];
        self::assertSame('LM317', $purchase['201']);
        self::assertSame('10', $purchase['203']);
        self::assertSame(['0' => ['4234' => '0.5', '4236' => '8571']], $purchase['205']);
        self::assertSame(['0' => ['4234' => '5', '4236' => '8571']], $purchase['206']);
        // 5.95 shipping, half of the goods value is this item: its share 2.975; optional part, so a new one. The landed
        // price (5.00 + 2.975) / 10 is calculated in the model (D-1022), not written; no fees, no fee share.
        self::assertSame(['0' => ['4234' => '2.975', '4236' => '8571']], $purchase['209']);
        self::assertArrayNotHasKey('207', $purchase);
        self::assertArrayNotHasKey('210', $purchase);

        $order = $changes[3]['values'];
        self::assertSame('@o', $changes[3]['record']);
        self::assertSame('Reichelt I-123456 · LM317', $order['101']);
        self::assertSame('Reichelt I-123456 · LM317 (+1)', $builder->newOrder($proposal, [0, 1], '')[5]['values']['101']);
        self::assertSame(['values' => ['@p0']], $order['113']);
        self::assertSame(['values' => ['99']], $order['102']);
        self::assertSame(['0' => ['4234' => '16.95', '4236' => '8571']], $order['111']);
        self::assertFalse(isset($order['110']));
    }

    public function testAComposedListWritesThePurchasesAsPartsOfTheOrder(): void
    {
        $proposal = new OrderProposal('Reichelt', 'I-123456', ProposalKind::Ordered, '2026-10-20', 'EUR', [
            new ProposalLine('LM317', 10, '0.50', 'LM 317'),
            new ProposalLine('Lochraster', 1, '5.00', 'H25PR'),
        ], shippingCost: '5.95', total: '16.95', counterparty: 'reichelt elektronik');
        $aggregated = (new ChangeListBuilder(self::target()))->newOrder($proposal, [0, 1], 'Aus Mail.');
        $changes = (new ChangeListBuilder(self::composedTarget(self::target())))->newOrder($proposal, [0, 1], 'Aus Mail.');

        self::assertSame([['op' => 'create_record', 'node' => 10, 'ref' => 'o'], 'set_values'], [$changes[0], $changes[1]['op']], 'D-1097: no purchase record of its own');
        self::assertCount(2, $changes);
        self::assertSame('@o', $changes[1]['record']);

        $parts = $changes[1]['values']['113'];
        self::assertSame(['p0', 'p1'], array_keys($parts), 'non-numeric keys: each a new part');
        self::assertSame($aggregated[2]['values'], $parts['p0'], 'a part carries what the purchase record carried');
        self::assertSame($aggregated[4]['values'], $parts['p1']);
        self::assertSame(['0' => ['4234' => '0.5', '4236' => '8571']], $parts['p0']['205'], 'the required price is the part the new purchase holds');

        $order = $changes[1]['values'];
        unset($order['113']);
        $before = $aggregated[5]['values'];
        unset($before['113']);
        self::assertSame($before, $order, 'the order\'s own values do not change with the kind');
        self::assertSame(['values' => ['@p0', '@p1']], $aggregated[5]['values']['113'], 'an aggregation still names records');
    }

    public function testASaleWithComposedLinesWritesItsSoldItemsAsParts(): void
    {
        $proposal = new OrderProposal('eBay', '02-13629-54922', ProposalKind::Sold, '2025-09-24', 'EUR', [
            new ProposalLine('greaseweazle 4.1', 2, '25.00', '12345'),
        ], shippingCost: '4.50', total: '54.50', counterparty: 'ph_67684');

        self::assertFalse(self::composedTarget(self::salesTarget(), [113])->forSales()->linesAreParts(), 'the order\'s kind is not the sale\'s');

        $sales = self::composedTarget(self::salesTarget(), [313])->forSales();
        $changes = (new ChangeListBuilder($sales))->newOrder($proposal, [0], 'Aus eBay.');

        self::assertSame(['op' => 'create_record', 'node' => 30, 'ref' => 'o'], $changes[0]);
        self::assertCount(2, $changes);
        self::assertSame(['p0'], array_keys($changes[1]['values']['313']));
        self::assertSame('greaseweazle 4.1', $changes[1]['values']['313']['p0']['201']);
    }

    /** @param list<int> $compositions */
    private static function composedTarget(TargetModel $base, array $compositions = [113]): TargetModel
    {
        return new TargetModel(
            $base->ordersNode, $base->purchasesNode, $base->originDocumented, $base->amountField, $base->unitField, $base->orderFields,
            $base->purchaseFields, $base->currencies, $base->rateField, $base->salesNode, $base->soldItemsNode,
            $base->saleFields, $base->soldItemFields, compositions: $compositions,
        );
    }

    public function testAQuantityHoldingUnitValuesIsWrittenAsANewPartInPieces(): void
    {
        $base     = self::target();
        $target   = new TargetModel(
            $base->ordersNode, $base->purchasesNode, $base->originDocumented, $base->amountField, $base->unitField, $base->orderFields,
            $base->purchaseFields, $base->currencies, $base->rateField, quantityUnit: 4062,
        );
        $proposal = new OrderProposal('Reichelt', 'I-1', ProposalKind::Ordered, '2026-12-03', 'EUR', [new ProposalLine('Kabel', 2.5, '1.00')]);
        $changes  = (new ChangeListBuilder($target))->newOrder($proposal, [0], '');

        self::assertSame(['0' => ['4234' => '2.5', '4236' => '4062']], $changes[2]['values']['203'], 'D-1669');
        self::assertSame('2.5', (new ChangeListBuilder($base))->newOrder($proposal, [0], '')[2]['values']['203'], 'plain before the act');
        self::assertSame(4062, $target->withPlatformFirms(null)->quantityUnit);
    }

    public function testTheSourcesPictureGoesToTheNewPurchase(): void
    {
        $url = 'https://ae-pic-a1.aliexpress-media.com/kf/S0.jpg';
        $proposal = new OrderProposal('AliExpress', '3077504275717970', ProposalKind::Ordered, '2026-10-31', 'EUR', [
            new ProposalLine('100Pcs JST XH2.54', 1, '2.20', null, $url),
            new ProposalLine('USB-C Kabel', 1, '1.00'),
        ]);
        $changes = (new ChangeListBuilder(self::target()))->newOrder($proposal, [0, 1], '');

        self::assertSame(['values' => [$url]], $changes[2]['values']['211'], 'D-1079');
        self::assertArrayNotHasKey('211', $changes[4]['values'], 'no picture, no value');
        self::assertSame($url, ProposalLine::fromArray($proposal->lines[0]->toArray())->imageUrl);
        self::assertArrayNotHasKey('image_url', $proposal->lines[1]->toArray());
    }

    public function testAForeignAmountCarriesTheRateOfTheOrderDate(): void
    {
        $rates = new class implements ExchangeRates {
            /** @var list<string> */
            public array $asked = [];

            public function quoteOn(string $isoCode, string $date): ?string
            {
                $this->asked[] = $isoCode . ' ' . $date;

                return '1.1634';
            }
        };
        $proposal = new OrderProposal('JLCPCB', 'W1', ProposalKind::Ordered, '2026-09-21 01:02', 'USD', [
            new ProposalLine('PCB', 5, '2.00'),
        ], total: '22.29');

        $changes = (new ChangeListBuilder(self::target(300), $rates))->newOrder($proposal, [0], '');

        self::assertSame(['USD 2026-09-21'], $rates->asked, 'one rate per order, the order day');
        self::assertSame(['0' => ['4234' => '2', '4236' => '8573', '300' => '1.1634']], $changes[2]['values']['205']);
        self::assertSame(['0' => ['4234' => '22.29', '4236' => '8573', '300' => '1.1634']], $changes[3]['values']['111']);
    }

    public function testNoRateInTheReferenceCurrencyOrWhenNoneIsKnown(): void
    {
        $none = new class implements ExchangeRates {
            public function quoteOn(string $isoCode, string $date): ?string
            {
                return null;
            }
        };
        $euro = new OrderProposal('Reichelt', '1', ProposalKind::Ordered, '2026-10-20', 'EUR', [new ProposalLine('LM317', 1, '0.50')]);
        $dollar = new OrderProposal('JLCPCB', 'W1', ProposalKind::Ordered, '2026-10-20', 'USD', [new ProposalLine('PCB', 1, '2.00')]);

        self::assertSame(['0' => ['4234' => '0.5', '4236' => '8571']], (new ChangeListBuilder(self::target(300), $none))->newOrder($euro, [0], '')[2]['values']['205']);
        self::assertSame(['0' => ['4234' => '2', '4236' => '8573']], (new ChangeListBuilder(self::target(300), $none))->newOrder($dollar, [0], '')[2]['values']['205']);
    }

    public function testNothingPickedIsRefused(): void
    {
        $this->expectException(WriteRefused::class);
        (new ChangeListBuilder(self::target()))->newOrder(new OrderProposal('X', '1', ProposalKind::Ordered), [], '');
    }

    public function testShippedAddsOnlyNewTrackingNumbers(): void
    {
        $builder = new ChangeListBuilder(self::target());

        self::assertSame([], $builder->shipped(new ExistingOrder(5, ['A1']), ['A1']));
        self::assertSame(
            [['op' => 'set_values', 'record' => '5', 'values' => ['112' => ['values' => ['A1', 'B2']]]]],
            $builder->shipped(new ExistingOrder(5, ['A1']), ['B2'])
        );
    }

    public function testAnAnnouncementWritesTheDayItsHoursAndAnEmptyShipper(): void
    {
        $target = self::announcingTarget();
        $notice = new OrderProposal('Hermes', 'sendung:H1', ProposalKind::Shipped, trackingNumbers: ['H1'], numberMissing: true,
            expectedDelivery: '2025-04-01', deliveryWindow: '09:45–11:45', shipper: 'Cainiao');

        self::assertSame(
            [['op' => 'set_values', 'record' => '5', 'values' => ['114' => '2025-04-01', '115' => '09:45–11:45', '116' => 'Cainiao']]],
            (new ChangeListBuilder($target))->announced(new ExistingOrder(5, ['H1']), $notice)
        );
        self::assertSame(
            [['op' => 'set_values', 'record' => '5', 'values' => ['114' => '2025-04-01', '115' => '09:45–11:45']]],
            (new ChangeListBuilder($target))->announced(new ExistingOrder(5, ['H1'], values: ['shipper' => 'AliExpress']), $notice),
            'a shipper the order has stays'
        );
    }

    public function testADelayWithoutHoursEmptiesTheOldHours(): void
    {
        $delay = new OrderProposal('Hermes', 'sendung:H1', ProposalKind::Shipped, expectedDelivery: '2021-12-22');

        self::assertSame(
            [['op' => 'set_values', 'record' => '5', 'values' => ['114' => '2021-12-22', '115' => '']]],
            (new ChangeListBuilder(self::announcingTarget()))->announced(new ExistingOrder(5), $delay)
        );
    }

    public function testNothingAnnouncedOrNoFieldsForItWritesNothing(): void
    {
        $notice = new OrderProposal('Hermes', 'sendung:H1', ProposalKind::Shipped, expectedDelivery: '2025-04-01', shipper: 'Cainiao');

        self::assertSame([], (new ChangeListBuilder(self::target()))->announced(new ExistingOrder(5), $notice), 'fields not configured');
        self::assertSame([], (new ChangeListBuilder(self::announcingTarget()))->announced(
            new ExistingOrder(5),
            new OrderProposal('Hermes', 'sendung:H1', ProposalKind::Shipped)
        ));
    }

    public function testTheAnnouncementSurvivesTheInbox(): void
    {
        $notice = new OrderProposal('Hermes', 'sendung:H1', ProposalKind::Shipped, expectedDelivery: '2025-04-01', deliveryWindow: '09:45–11:45', shipper: 'Cainiao');
        $back = OrderProposal::fromArray(json_decode((string) json_encode($notice->toArray()), true));

        self::assertSame(['2025-04-01', '09:45–11:45', 'Cainiao'], [$back->expectedDelivery, $back->deliveryWindow, $back->shipper]);
    }

    private static function announcingTarget(): TargetModel
    {
        $base = self::target();

        return new TargetModel(10, 20, 99, 4234, 4236, $base->orderFields + ['expected_delivery' => 114, 'delivery_window' => 115, 'shipper' => 116],
            $base->purchaseFields, $base->currencies);
    }

    public function testMoneyRoundTrip(): void
    {
        self::assertSame(123_400_000_000, Money::toUnits('12.34'));
        self::assertSame(1_234_500_000, Money::toUnits('0.12345'));
        self::assertSame('12.3', Money::format(Money::toUnits('12.30')));
        self::assertSame('-0.05', Money::format(-500_000_000));
        self::assertSame('3', Money::format(30_000_000_000));
    }

    public function testAModelAmountWithMorePlacesStaysAsWrittenInsteadOfRefusing(): void
    {
        // Found 2026-12-02: two purchases held a price each of «0.219667» and the whole inbox page broke off.
        self::assertSame('0.219667 EUR', OrderComparison::amount('0.219667', 'eur'));
        self::assertSame('0.2197 EUR', OrderComparison::amount('0.2197', 'EUR'));

        $existing = new ExistingOrder(7, values: ['ordered_at' => '2026-09-28', 'total' => '0.219667 EUR']);
        $proposal = new OrderProposal('eBay', '18-1', ProposalKind::Ordered, '2026-09-28 10:00:00', 'EUR', total: '0.2197');

        self::assertSame(['model' => '0.219667 EUR', 'source' => '0.2197 EUR', 'conflict' => true], OrderComparison::between($proposal, $existing)['total']);
    }

    public function testAnAmountIsReadWithAnyNumberOfPlaces(): void
    {
        // D-1663: the price each of purchases 49857/79644 that broke the inbox on 2026-12-02.
        self::assertSame('0.219667', Money::format(Money::toUnits('0.219667')));
        self::assertSame('0.123456789', Money::format(Money::toUnits('0.1234567890000')));
        self::assertSame('0.0000000001', Money::format(Money::toUnits('0.00000000005')), 'beyond the ten stored places is rounded, never refused');
        self::assertSame('-1.5', Money::format(Money::toUnits('-1.50')));
        self::assertSame('0.219667 EUR', OrderComparison::amount('0.219667', 'eur'));

        $proposal = new OrderProposal('eBay', '18-1', ProposalKind::Ordered, '2026-09-28 10:00:00', 'EUR', shippingCost: '1',
            lines: [new ProposalLine('A', 3, '0.219667'), new ProposalLine('B', 1, '0.340999')]);
        self::assertSame(['0.439334', '0.681998'], ChangeListBuilder::landedUnitPrices($proposal), 'compared and calculated at full precision');
    }

    public function testCompletionFillsEmptyFieldsAndOnlyPickedConflicts(): void
    {
        // The eBay case of 2026-10-21: no shipping and total in the model, a merchant that differs.
        $existing = new ExistingOrder(7, values: ['merchant' => 'gxjs014', 'ordered_at' => '2026-09-28', 'fees' => '1 EUR']);
        $proposal = new OrderProposal('eBay', '18-1', ProposalKind::Ordered, '2026-09-28 10:00:00', 'EUR', shippingCost: '4.50', total: '132.00', counterparty: 'gxjs014-de', fees: '1.00');

        self::assertSame(['merchant', 'shipping_cost', 'total'], array_keys(OrderComparison::between($proposal, $existing)));
        self::assertTrue(OrderComparison::between($proposal, $existing)['merchant']['conflict']);
        self::assertSame(['shipping_cost', 'total'], OrderComparison::fills($proposal, $existing));

        $builder = new ChangeListBuilder(self::target());
        $filled = $builder->completed($existing, $proposal, OrderComparison::fills($proposal, $existing));
        self::assertSame([['op' => 'set_values', 'record' => '7', 'values' => [
            '109' => ['0' => ['4234' => '4.5', '4236' => '8571']],
            '111' => ['0' => ['4234' => '132', '4236' => '8571']],
        ]]], $filled);

        $picked = $builder->completed($existing, $proposal, ['merchant']);
        self::assertSame(['106' => 'gxjs014-de'], $picked[0]['values']);
        self::assertSame([], $builder->completed($existing, $proposal, ['fees']), 'an equal field is not written');
    }

    public function testAnEinkaufOrderWithoutPlatformGetsThePlatformAndKeepsItsMerchant(): void
    {
        // D-1405, Amazon 305-3086478-0229130: the Einkauf order names «Amazon» as merchant and no platform; the mail names
        // the seller. The platform is filled, the merchant stays and is his choice.
        $existing = new ExistingOrder(85066, values: ['platform' => '', 'merchant' => 'Amazon']);
        $proposal = new OrderProposal('Amazon', '305-3086478-0229130', ProposalKind::Ordered, counterparty: 'wanruixiaodian');

        self::assertSame(['platform'], OrderComparison::fills($proposal, $existing));
        self::assertTrue(OrderComparison::hasConflict($proposal, $existing));
        self::assertNotContains('platform', OrderComparison::fills($proposal, new ExistingOrder(1, values: ['platform' => 'amazon'])), 'the same shop in other case is no news');
    }

    public function testACompletedForeignAmountCarriesTheRateToo(): void
    {
        $rates = new class implements ExchangeRates {
            public function quoteOn(string $isoCode, string $date): ?string
            {
                return $isoCode === 'USD' && $date === '2026-09-21' ? '1.1634' : null;
            }
        };
        $proposal = new OrderProposal('JLCPCB', 'W1', ProposalKind::Ordered, '2026-09-21', 'USD', total: '22.29');

        self::assertSame(['0' => ['4234' => '22.29', '4236' => '8573', '300' => '1.1634']], (new ChangeListBuilder(self::target(300), $rates))->completed(new ExistingOrder(7), $proposal, ['total'])[0]['values']['111']);
    }

    public function testAConflictingAmountOverwritesThePartItHas(): void
    {
        $existing = new ExistingOrder(7, values: ['total' => '176 EUR']);
        $proposal = new OrderProposal('eBay', '18-1', ProposalKind::Ordered, currency: 'EUR', total: '132');

        self::assertSame(['0' => ['4234' => '132', '4236' => '8571']], (new ChangeListBuilder(self::target()))->completed($existing, $proposal, ['total'])[0]['values']['111']);
    }

    /** D-986: a purchase without prices gets the source's, matched by title; a price it holds stays. */
    public function testEmptyItemPricesAreFilledFromTheSource(): void
    {
        $proposal = new OrderProposal('JLCPCB', 'W2', ProposalKind::Ordered, '2025-12-16', 'EUR', [
            new ProposalLine('Board A', 10, '0.50'),
            new ProposalLine('Board B', 5, '1.00'),
        ], shippingCost: '2.00');
        $existing = new ExistingOrder(7, lines: [
            new ExistingLine(41, 'board a', ['unit_price' => 410, 'total_price' => 411]),
            new ExistingLine(42, 'Board B', ['unit_price' => 420], ['unit_price']),
            new ExistingLine(43, 'Board C'),
        ]);

        self::assertSame([41 => 0], OrderComparison::lineFills($proposal, $existing), 'B has a price, C is no source item');

        $changes = (new ChangeListBuilder(self::target()))->completed($existing, $proposal, []);

        self::assertCount(1, $changes);
        self::assertSame('41', $changes[0]['record']);
        self::assertSame(['0' => ['4234' => '0.5', '4236' => '8571']], $changes[0]['values']['205'], 'the empty part it holds is filled');
        self::assertSame(['0' => ['4234' => '5', '4236' => '8571']], $changes[0]['values']['206']);
        // shipping 2.00 over 10.00 of goods, half of it this item: a share of 1 beside the price written from the same mail
        self::assertSame(['0' => ['4234' => '1', '4236' => '8571']], $changes[0]['values']['209'], 'a part it lacks is created');
        self::assertArrayNotHasKey('207', $changes[0]['values'], 'the landed price is calculated (D-1022)');
    }

    /** D-1022: without share fields the landed price is written as before. */
    public function testWithoutShareFieldsTheLandedPriceIsWrittenAsBefore(): void
    {
        $proposal = new OrderProposal('Reichelt', 'I-1', ProposalKind::Ordered, '2026-10-20', 'EUR', [
            new ProposalLine('LM317', 10, '0.50'),
            new ProposalLine('Lochraster', 1, '5.00'),
        ], shippingCost: '5.95');

        $purchase = (new ChangeListBuilder(self::target(sharesAt: 0)))->newOrder($proposal, [0], '')[2]['values'];

        self::assertSame(['0' => ['4234' => '0.7975', '4236' => '8571']], $purchase['207']);
        self::assertArrayNotHasKey('209', $purchase);
    }

    /** D-1022: an older price may already hold the shipping (D-933) — no share beside it. */
    public function testNoShareBesideAPriceTheRecordAlreadyHolds(): void
    {
        $proposal = new OrderProposal('JLCPCB', 'W2', ProposalKind::Ordered, '2025-12-16', 'EUR', [new ProposalLine('Board A', 10, '0.50')], shippingCost: '2.00');
        $existing = new ExistingOrder(7, lines: [new ExistingLine(41, 'board a', ['unit_price' => 410], ['unit_price'])]);

        $changes = (new ChangeListBuilder(self::target()))->completed($existing, $proposal, []);

        self::assertSame([], $changes, 'a line with a price is no line to fill, so it gets no share either');
    }

    public function testTheOnlyItemOfAnOrderIsTheSourcesOnlyItemWhateverItsName(): void
    {
        $proposal = new OrderProposal('JLCPCB', 'W3', ProposalKind::Ordered, '2025-12-16', 'EUR', [new ProposalLine('1541II_PowerAdapter', 10, '0.20')]);
        $existing = new ExistingOrder(7, lines: [new ExistingLine(41984, 'Leiterplatte 1541II_PowerAdapter (1)')]);

        self::assertSame([41984 => 0], OrderComparison::lineFills($proposal, $existing));
        self::assertSame([5 => 1], OrderComparison::lineFills(
            new OrderProposal('JLCPCB', 'W3', ProposalKind::Ordered, '2025-12-16', 'EUR', [new ProposalLine('Leiterplatte A', 5, '1'), new ProposalLine('Leiterplatte 1541II_PowerAdapter', 10, '0.20')]),
            new ExistingOrder(7, lines: [new ExistingLine(5, 'Leiterplatte 1541II_PowerAdapter (1)'), new ExistingLine(6, 'Leiterplatte B (2)')])
        ), 'the number the mail import appended does not count');
        self::assertSame([], OrderComparison::lineFills(
            new OrderProposal('JLCPCB', 'W3', ProposalKind::Ordered, '2025-12-16', 'EUR', [new ProposalLine('X', 1, '1'), new ProposalLine('Y', 1, '1')]),
            $existing
        ), 'two source items and no title match: not guessed');
    }

    public function testASaleGoesToTheSalesNodeWithoutTotalOrLandedPrice(): void
    {
        $proposal = new OrderProposal('eBay', '02-13629-54922', ProposalKind::Sold, '2025-09-24', 'EUR', [
            new ProposalLine('greaseweazle 4.1', 2, '25.00', '12345'),
        ], shippingCost: '4.50', total: '54.50', counterparty: 'ph_67684', fees: '0', shippedDate: '2025-09-25');

        self::assertNull(self::target()->forSales(), 'no sale targets, no sales');

        $changes = (new ChangeListBuilder(self::salesTarget()->forSales()))->newOrder($proposal, [0], 'Aus eBay.');

        self::assertSame(['op' => 'create_record', 'node' => 30, 'ref' => 'o'], $changes[0]);
        self::assertSame(['op' => 'create_record', 'node' => 40, 'ref' => 'p0'], $changes[1]);
        self::assertSame([
            '201' => 'greaseweazle 4.1',
            '403' => '2',
            '404' => '12345',
            '405' => ['0' => ['4234' => '25', '4236' => '8571']],
            '202' => ['values' => ['99']],
            '208' => 'Aus eBay.',
        ], $changes[2]['values'], 'a sold item has no total and no landed price; its price is a required part');

        $sale = $changes[3]['values'];
        self::assertSame('ph_67684', $sale['306']);
        self::assertSame('2025-09-25', $sale['314']);
        self::assertSame(['0' => ['4234' => '4.5', '4236' => '8571']], $sale['309']);
        self::assertSame(['values' => ['@p0']], $sale['313']);
        self::assertSame([], (new ChangeListBuilder(self::salesTarget()->forSales()))->delivered(new ExistingOrder(7), '2025-09-30'), 'a sale has no received date');
    }

    private static function salesTarget(): TargetModel
    {
        $orders = self::target();

        return new TargetModel(10, 20, 99, 4234, 4236, $orders->orderFields, $orders->purchaseFields, $orders->currencies, null, 30, 40, [
            'title' => 101, 'origin' => 202, 'origin_note' => 208, 'order_number' => 304, 'platform' => 305,
            'merchant' => 306, 'ordered_at' => 307, 'shipped_at' => 314, 'shipping_cost' => 309, 'fees' => 310,
            'total' => 311, 'tracking' => 312, 'lines' => 313,
        ], [
            'title' => 201, 'origin' => 202, 'origin_note' => 208, 'quantity' => 403, 'article_number' => 404, 'unit_price' => 405,
        ]);
    }

    public function testAnInvoiceBecomesItsOwnRecordLinkedToTheOrder(): void
    {
        $base = self::target();
        $target = new TargetModel(10, 20, 99, 4234, 4236, $base->orderFields, $base->purchaseFields, $base->currencies, null,
            invoicesNode: 50, invoiceFields: ['title' => 101, 'number' => 501, 'date' => 502, 'merchant' => 503, 'total' => 504, 'status' => 505,
                'payment_method' => 506, 'document' => 507, 'orders' => 508], paidStates: ['open' => 60, 'paid' => 61]);
        $proposal = new OrderProposal('Conrad', '2020147197', ProposalKind::Invoice, total: '61.17',
            invoice: new InvoiceFacts('9791312484', '2026-10-27', true, 'PayPal', 'vault:' . str_repeat('a', 32)));
        $changes = (new ChangeListBuilder($target))->invoice(new ExistingOrder(777), $proposal, 'From mail.');

        self::assertSame(['op' => 'create_record', 'node' => 50, 'ref' => 'r'], $changes[0], 'D-1024');
        self::assertSame([
            '101' => 'Rechnung 9791312484 · Conrad 2020147197', '501' => '9791312484', '502' => '2026-10-27', '503' => 'Conrad',
            '504' => ['0' => ['4234' => '61.17', '4236' => '8571']], '505' => '61', '506' => 'PayPal', '507' => 'vault:' . str_repeat('a', 32),
            '508' => ['values' => ['777']],
        ], $changes[1]['values']);
        self::assertSame([], (new ChangeListBuilder($target))->invoice(new ExistingOrder(777, invoiceNumbers: ['9791312484']), $proposal, ''), 'once');
        self::assertSame([], (new ChangeListBuilder($base))->invoice(new ExistingOrder(777), $proposal, ''), 'without targets nothing');
    }

    public function testAPaymentInEuroSetsTheRateOfAForeignOrderAndKeepsItsAmounts(): void
    {
        // JLC W2026120602164027: the API says dollars, PayPal says 300.95 EUR were paid (D-1717).
        $order = new ExistingOrder(500, values: ['total' => '347.2 USD', 'shipping_cost' => '57.7 USD', 'fees' => '3 EUR'], lines: [
            new ExistingLine(501, 'PCB', ['unit_price' => 9001, 'total_price' => 9002, 'landed_unit_price' => 9004], ['unit_price', 'total_price', 'landed_unit_price'], ['unit_price' => '5.792 USD', 'total_price' => '289.6 USD', 'landed_unit_price' => '6.944 USD']),
            new ExistingLine(502, 'Leer', ['unit_price' => 9003], [], []),
        ]);
        $payment = new OrderProposal('JLCPCB', '1AB23456CD789012E', ProposalKind::Paid, '2026-12-05', 'EUR', total: '300.95', numberMissing: true);

        $changes = (new ChangeListBuilder(self::target(4240)))->paid($order, $payment);

        self::assertCount(2, $changes);
        self::assertSame('500', $changes[0]['record']);
        self::assertSame(['0' => ['4234' => '347.2', '4236' => '8573', '4240' => '1.15368']], $changes[0]['values']['111']);
        self::assertSame(['0' => ['4234' => '57.7', '4236' => '8573', '4240' => '1.15368']], $changes[0]['values']['109']);
        self::assertArrayNotHasKey('110', $changes[0]['values'], 'an amount in euro keeps no rate (D-067)');
        self::assertSame('501', $changes[1]['record']);
        self::assertSame(['0' => ['4234' => '5.792', '4236' => '8573', '4240' => '1.15368']], $changes[1]['values']['205']);
        self::assertArrayNotHasKey('207', $changes[1]['values'], 'the landed price is calculated beside the shares (D-1022): no rate written');
        self::assertEqualsWithDelta(300.95, 347.2 / 1.15368, 0.01, 'the euro figure comes back to the cent');
    }

    public function testAPaymentChangesNothingOnAnOrderInEuroOrWithoutTotalOrRateField(): void
    {
        $payment = new OrderProposal('JLCPCB', 'X', ProposalKind::Paid, '2026-12-05', 'EUR', total: '300.95', numberMissing: true);

        self::assertSame([], (new ChangeListBuilder(self::target(4240)))->paid(new ExistingOrder(1, values: ['total' => '300.95 EUR']), $payment));
        self::assertSame([], (new ChangeListBuilder(self::target(4240)))->paid(new ExistingOrder(1), $payment));
        self::assertSame([], (new ChangeListBuilder(self::target()))->paid(new ExistingOrder(1, values: ['total' => '347.2 USD']), $payment));
    }

    public function testALaterPaymentComesOnTopOfTheFeesAndTheTotal(): void
    {
        // A JLC order paid in euro, then a later payment after JLC's question (Stefan 2026-12-23).
        $later = new OrderProposal('JLCPCB', 'W2026010100000001', ProposalKind::Surcharge, '2026-12-23', 'EUR', total: '12.5');
        $changes = (new ChangeListBuilder(self::target(4240)))->surcharge(new ExistingOrder(500, values: ['total' => '300.95 EUR', 'fees' => '3 EUR']), $later);

        self::assertSame([['op' => 'set_values', 'record' => '500', 'values' => [
            '110' => ['0' => ['4234' => '15.5', '4236' => '8571']],
            '111' => ['0' => ['4234' => '313.45', '4236' => '8571']],
        ]]], $changes);

        $empty = (new ChangeListBuilder(self::target(4240)))->surcharge(new ExistingOrder(500, values: ['total' => '300.95 EUR']), $later);
        self::assertSame(['0' => ['4234' => '12.5', '4236' => '8571']], $empty[0]['values']['110'], 'no fees yet: the payment is the fees');
    }

    public function testTheWayBackTakesTheLaterPaymentOffAgain(): void
    {
        // D-1611: reopening a later payment the run took by itself (Stefan 2026-12-26).
        $later = new OrderProposal('JLCPCB', 'W2026010100000001', ProposalKind::Surcharge, '2026-12-23', 'EUR', total: '12.5');
        $changes = (new ChangeListBuilder(self::target(4240)))->surcharge(new ExistingOrder(500, values: ['total' => '313.45 EUR', 'fees' => '15.5 EUR']), $later, true);

        self::assertSame([['op' => 'set_values', 'record' => '500', 'values' => [
            '110' => ['0' => ['4234' => '3', '4236' => '8571']],
            '111' => ['0' => ['4234' => '300.95', '4236' => '8571']],
        ]]], $changes);
    }

    public function testALaterPaymentOnADollarOrderTakesTheEcbRateOrLeavesTheTotal(): void
    {
        $later = new OrderProposal('JLCPCB', 'W1', ProposalKind::Surcharge, '2026-12-23', 'EUR', total: '10');
        $order = new ExistingOrder(500, values: ['total' => '88.49 USD']);
        $rates = new class implements \Taxmod\Core\Port\ExchangeRates {
            public function quoteOn(string $isoCode, string $date): ?string
            {
                return $isoCode === 'USD' ? '1.2' : null;
            }
        };

        $changes = (new ChangeListBuilder(self::target(4240), $rates))->surcharge($order, $later);
        self::assertSame(['0' => ['4234' => '10', '4236' => '8571']], $changes[0]['values']['110']);
        self::assertSame(['0' => ['4234' => '100.49', '4236' => '8573', '4240' => '1.2']], $changes[0]['values']['111']);

        $without = (new ChangeListBuilder(self::target(4240)))->surcharge($order, $later);
        self::assertArrayNotHasKey('111', $without[0]['values'], 'no rate: the dollar total stays');
        self::assertSame([], (new ChangeListBuilder(self::target(4240)))->surcharge($order, new OrderProposal('JLCPCB', 'W1', ProposalKind::Paid, total: '10')), 'only a later payment');
    }

    public function testALaterPaymentIsSpreadOverTheFeesSharesOfThePurchases(): void
    {
        $later = new OrderProposal('JLCPCB', 'W1', ProposalKind::Surcharge, '2026-12-23', 'EUR', total: '10');
        $order = new ExistingOrder(500, values: ['total' => '300 EUR'], lines: [
            new ExistingLine(501, 'PCB', [], [], ['total_price' => '30 EUR', 'fees_share' => '1 EUR']),
            new ExistingLine(502, 'SMT', [], [], ['total_price' => '10 EUR']),
            new ExistingLine(503, 'Ohne Preis', [], [], []),
        ]);

        $changes = (new ChangeListBuilder(self::target(4240)))->surcharge($order, $later);

        self::assertCount(3, $changes, 'the order and the two purchases with a price');
        self::assertSame(['op' => 'set_values', 'record' => '501', 'values' => ['210' => ['0' => ['4234' => '8.5', '4236' => '8571']]]], $changes[1]);
        self::assertSame(['0' => ['4234' => '2.5', '4236' => '8571']], $changes[2]['values']['210']);
    }

    private static function target(?int $rateField = null, int $sharesAt = 209): TargetModel
    {
        return new TargetModel(10, 20, 99, 4234, 4236, [
            'title' => 101, 'origin' => 102, 'origin_note' => 103, 'order_number' => 104, 'platform' => 105,
            'merchant' => 106, 'ordered_at' => 107, 'received_at' => 108, 'shipping_cost' => 109, 'fees' => 110,
            'total' => 111, 'tracking' => 112, 'lines' => 113,
        ], [
            'title' => 201, 'origin' => 202, 'quantity' => 203, 'article_number' => 204, 'unit_price' => 205,
            'total_price' => 206, 'landed_unit_price' => 207, 'origin_note' => 208, 'shipping_share' => $sharesAt, 'fees_share' => $sharesAt === 0 ? 0 : $sharesAt + 1,
            'images' => 211,
        ], ['EUR' => 8571, 'USD' => 8573], $rateField);
    }
}
