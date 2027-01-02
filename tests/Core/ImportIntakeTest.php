<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Import\DutyRole;
use Taxmod\Core\Import\DutyTable;
use Taxmod\Core\Import\ExistingLine;
use Taxmod\Core\Import\ExistingOrder;
use Taxmod\Core\Import\Intake;
use Taxmod\Core\Import\IntakeVerdict;
use Taxmod\Core\Import\LooseMatch;
use Taxmod\Core\Import\OrderProposal;
use Taxmod\Core\Import\ProposalGroup;
use Taxmod\Core\Import\ProposalKind;
use Taxmod\Core\Import\ProposalLine;

/**
 * The inbox's decisions: the duty table (D-953 S4), duplicates by platform and order number, the group of one order.
 *
 * @see docs/pakete/import/konzept.md §3.4
 */
final class ImportIntakeTest extends TestCase
{
    private static function order(string $platform, ProposalKind $kind = ProposalKind::Ordered, array $tracking = []): OrderProposal
    {
        return new OrderProposal($platform, 'A-1', $kind, lines: [new ProposalLine('LM317', 2.0, '0.5')], trackingNumbers: $tracking);
    }

    #[Test]
    public function the_responsible_source_brings_orders_the_others_do_not(): void
    {
        $duties = DutyTable::initial();

        self::assertTrue($duties->allows('ebay', 'eBay', DutyRole::Orders, ['ebay', 'mail']));
        self::assertFalse($duties->allows('mail', 'ebay ', DutyRole::Orders, ['ebay', 'mail']));
        self::assertTrue($duties->allows('mail', 'eBay', DutyRole::Status, ['ebay', 'mail']));
        self::assertTrue($duties->allows('mail', 'Reichelt', DutyRole::Orders, ['ebay', 'mail']), 'a platform without a row is open');
    }

    #[Test]
    public function an_inactive_responsible_source_hands_its_role_on(): void
    {
        self::assertTrue(DutyTable::initial()->allows('mail', 'eBay', DutyRole::Orders, ['mail']));
    }

    #[Test]
    public function unknown_roles_and_empty_sources_are_dropped(): void
    {
        $duties = new DutyTable(['X' => ['orders' => ' ', 'bogus' => 'mail', 'status' => 'mail']]);

        self::assertSame(['x' => ['status' => 'mail']], $duties->toArray());
    }

    #[Test]
    public function a_new_order_is_new_only_for_the_responsible_source(): void
    {
        $intake = new Intake(DutyTable::initial(), ['ebay', 'mail']);

        self::assertSame(IntakeVerdict::NewOrder, $intake->decide('ebay', self::order('eBay'), null));
        self::assertSame(IntakeVerdict::NotResponsible, $intake->decide('mail', self::order('eBay'), null));
        self::assertTrue($intake->accepts('mail', self::order('eBay')), 'mail may still bring the status');
    }

    #[Test]
    public function an_aliexpress_shipping_notice_is_taken_by_itself_though_its_sum_differs(): void
    {
        // 2027-01-01, AliExpress 3078631771197970: «versendet» brings the tracking number; its sum is the parcel's, not the order's.
        $existing = new ExistingOrder(141219, [], values: ['platform' => 'AliExpress', 'total' => '17.34 EUR']);
        $notice = new OrderProposal('AliExpress', '3078631771197970', ProposalKind::Shipped, total: '5.14', trackingNumbers: ['LP00123456789012']);
        $intake = new Intake(DutyTable::initial(), ['mail']);

        self::assertSame(IntakeVerdict::Update, $intake->decide('mail', $notice, $existing));
        self::assertTrue(\Taxmod\Core\Import\OrderComparison::hasConflict($notice, $existing), 'the page still shows the differing sum');
        self::assertFalse(\Taxmod\Core\Import\OrderComparison::blocksAutoTake($notice, $existing), 'a notice is taken for its status');

        $confirmation = new OrderProposal('AliExpress', '3078631771197970', ProposalKind::Ordered, total: '5.14');
        self::assertTrue(\Taxmod\Core\Import\OrderComparison::blocksAutoTake($confirmation, $existing), 'a confirmation that differs stays his choice');
    }

    #[Test]
    public function a_mail_of_kind_other_brings_no_order_fields(): void
    {
        // 2027-01-01, AliExpress 3078635632347970: a summary of four orders, dated the day it was sent.
        $existing = new ExistingOrder(136147, [], '2026-12-22', values: ['platform' => 'AliExpress', 'ordered_at' => '2026-12-12', 'total' => '5.14 EUR']);
        $other = new OrderProposal('AliExpress', '3078635632347970', ProposalKind::Other, '2026-12-25', total: '23.80', lines: [new ProposalLine('74ACT00SCX', 5.0, '1.03')]);

        self::assertSame(IntakeVerdict::Nothing, (new Intake(DutyTable::initial(), ['mail']))->decide('mail', $other, $existing));
    }

    #[Test]
    public function an_order_in_the_model_is_an_update_only_when_it_brings_something(): void
    {
        $intake = new Intake(DutyTable::initial(), ['ebay', 'mail']);
        $existing = new ExistingOrder(7, ['T1']);

        self::assertSame(IntakeVerdict::Nothing, $intake->decide('mail', self::order('Reichelt', ProposalKind::Shipped, ['T1']), $existing));
        self::assertSame(IntakeVerdict::Update, $intake->decide('mail', self::order('Reichelt', ProposalKind::Shipped, []), new ExistingOrder(7, [], shippedAt: '')), 'a shipping mail without a tracking number brings the date');
        self::assertSame(IntakeVerdict::Update, $intake->decide('mail', self::order('Reichelt', ProposalKind::Shipped, []), new ExistingOrder(7)), 'a purchase order without the field: news, so the stock hears the event');
        self::assertSame(IntakeVerdict::Nothing, $intake->decide('mail', self::order('Reichelt', ProposalKind::Shipped, []), new ExistingOrder(7, [], shippedAt: '2026-10-01')), 'the date is there: nothing new');
        self::assertSame(IntakeVerdict::Update, $intake->decide('mail', self::order('Reichelt', ProposalKind::Shipped, ['T2']), $existing));
        self::assertSame(IntakeVerdict::Update, $intake->decide('mail', self::order('eBay', ProposalKind::Delivered), $existing));
        self::assertSame(IntakeVerdict::Nothing, $intake->decide('mail', self::order('eBay', ProposalKind::Delivered), new ExistingOrder(7, [], '2026-10-01')));
    }

    #[Test]
    public function a_status_without_an_order_in_the_model_and_without_items_is_nothing(): void
    {
        $intake = new Intake(DutyTable::initial(), ['mail']);

        self::assertSame(IntakeVerdict::Nothing, $intake->decide('mail', new OrderProposal('Reichelt', 'A-1', ProposalKind::Shipped, trackingNumbers: ['T']), null));
    }

    #[Test]
    public function a_group_keeps_the_priced_items_and_adds_up_tracking(): void
    {
        $shipped = new OrderProposal('JLCPCB', 'W1', ProposalKind::Shipped, lines: [new ProposalLine('Board', null)], trackingNumbers: ['T1'], source: 'mail');
        $priced = new OrderProposal('JLCPCB', 'W1', ProposalKind::Ordered, '2026-10-01', 'USD', [new ProposalLine('Board', 5.0, '2.00')], '8.00', source: 'jlcpcb');
        $merged = ProposalGroup::merge([$shipped, $priced]);

        self::assertSame('2.00', $merged->lines[0]->unitPrice);
        self::assertSame('USD', $merged->currency);
        self::assertSame(['T1'], $merged->trackingNumbers);
        self::assertSame('8.00', $merged->shippingCost);
        self::assertSame(ProposalKind::Ordered, $merged->kind);
    }

    public function testOnlyTheResponsibleSourceCompletesAnExistingOrder(): void
    {
        $intake = new Intake(DutyTable::initial(), ['ebay', 'mail']);
        $existing = new ExistingOrder(7);
        $withTotal = new OrderProposal('eBay', '18-1', ProposalKind::Ordered, currency: 'EUR', total: '132');

        self::assertSame(IntakeVerdict::Update, $intake->decide('ebay', $withTotal, $existing), 'the API is the truth for eBay (D-950)');
        self::assertSame(IntakeVerdict::Nothing, $intake->decide('mail', $withTotal, $existing), 'order fields are no news to a status source');
        self::assertSame(IntakeVerdict::Update, $intake->decide('mail', new OrderProposal('eBay', '18-1', ProposalKind::Shipped, total: '132', trackingNumbers: ['T9']), $existing), 'its status part still counts');
        self::assertSame(IntakeVerdict::NotResponsible, (new Intake(DutyTable::initial(), ['ebay', 'mail', 'other']))->decide('other', $withTotal, $existing), 'a source with no duty for the platform is not responsible');
        self::assertSame(IntakeVerdict::Nothing, $intake->decide('ebay', $withTotal, new ExistingOrder(7, values: ['total' => '132 EUR'])));
    }

    public function testTheJlcApiBringsJlcOrdersAndTheMailOnlyTheirStatus(): void
    {
        $duties = DutyTable::initial();

        self::assertSame('jlcpcb', $duties->responsible('JLCPCB', DutyRole::Orders), 'D-965');
        self::assertSame('mail', $duties->responsible('JLCPCB', DutyRole::Status));
        self::assertTrue($duties->allows('mail', 'JLCPCB', DutyRole::Orders, ['mail']), 'without the JLC module the mail brings the orders');
    }

    #[Test]
    public function a_parcel_mail_follows_the_order_with_its_tracking_number_and_never_starts_one(): void
    {
        $intake = new Intake(DutyTable::initial(), ['mail']);
        $parcel = new OrderProposal('AliExpress', 'packstueck:00340434886114242631', ProposalKind::Shipped,
            lines: [new ProposalLine('AT32F415RCT7', 1.0, null)], trackingNumbers: ['00340434886114242631'], numberMissing: true);

        self::assertSame(IntakeVerdict::Nothing, $intake->decide('mail', $parcel, null), 'D-1017');
        self::assertTrue(LooseMatch::matchesOrder($parcel, new ExistingOrder(7, ['00340434886114242631'])));
        self::assertFalse(LooseMatch::matchesOrder($parcel, new ExistingOrder(7, ['LP1'])));
    }

    #[Test]
    public function a_parcel_mail_naming_its_items_finds_the_order_without_tracking_they_belong_to(): void
    {
        $parcel = new OrderProposal('AliExpress', 'packstueck:00340434886114931443', ProposalKind::Shipped, shippedDate: '2026-10-30',
            lines: [new ProposalLine('ESP8266 ESP32 Development Board Test...', 1.0, null), new ProposalLine('WCH LinkE Online Download Debugger S...', 1.0, null)],
            trackingNumbers: ['00340434886114931443'], numberMissing: true);
        $items = [new ExistingLine(11, 'ESP8266 ESP32 Development Board Test Shield'), new ExistingLine(12, 'WCH LinkE Online Download Debugger Support')];
        $order = static fn (array $tracking = [], string $date = '2026-10-20', array $lines = []): ExistingOrder => new ExistingOrder(7, $tracking, null, null, $date, '', [], $lines === [] ? $items : $lines);

        self::assertTrue(LooseMatch::parcelMatches($parcel, $order()), 'D-1067');
        self::assertFalse(LooseMatch::parcelMatches($parcel, $order(['LP1'])), 'an order with tracking has its parcel');
        self::assertFalse(LooseMatch::parcelMatches($parcel, $order([], '2026-07-01')), 'too old');
        self::assertFalse(LooseMatch::parcelMatches($parcel, $order([], '2026-10-20', [$items[0]])), 'every item must be the order\'s');
    }

    #[Test]
    public function an_invoice_the_order_does_not_have_is_news(): void
    {
        $intake = new Intake(DutyTable::initial(), ['mail']);
        $invoice = new OrderProposal('Conrad', '2020147197', ProposalKind::Invoice, invoice: new \Taxmod\Core\Import\InvoiceFacts('9791312484'));

        self::assertSame(IntakeVerdict::Update, $intake->decide('mail', $invoice, new ExistingOrder(7)), 'D-1024');
        self::assertSame(IntakeVerdict::Nothing, $intake->decide('mail', $invoice, new ExistingOrder(7, invoiceNumbers: ['9791312484'])));
    }

    #[Test]
    public function a_payment_updates_an_order_it_finds_and_never_starts_one(): void
    {
        $intake = new Intake(DutyTable::initial(), ['jlcpcb', 'mail']);
        $payment = new OrderProposal('JLCPCB', '1AB23456CD789012E', ProposalKind::Paid, '2026-12-05', 'EUR', total: '300.95', numberMissing: true);

        self::assertSame(IntakeVerdict::Nothing, $intake->decide('mail', $payment, null), 'D-1717: no order from a payment');
        self::assertSame(IntakeVerdict::Update, $intake->decide('mail', $payment, new ExistingOrder(7, values: ['total' => '347.2 USD'])));
        self::assertSame(IntakeVerdict::Nothing, $intake->decide('mail', $payment, new ExistingOrder(7, values: ['total' => '300.95 EUR'])), 'an order in euro has no rate to set');
    }

    #[Test]
    public function a_payment_belongs_to_the_order_of_its_days_and_amount(): void
    {
        $payment = new OrderProposal('JLCPCB', 'X', ProposalKind::Paid, '2026-12-05', 'EUR', total: '300.95', numberMissing: true);
        $order = static fn (string $day): ExistingOrder => new ExistingOrder(7, orderDate: $day);

        self::assertTrue(LooseMatch::paymentMatches($payment, $order('2026-12-06 03:16:00'), 298.0));
        self::assertTrue(LooseMatch::paymentMatches($payment, $order('2026-12-05'), null), 'no euro figure: the day alone');
        self::assertFalse(LooseMatch::paymentMatches($payment, $order('2026-12-05'), 150.0), 'too far from the amount paid');
        self::assertFalse(LooseMatch::paymentMatches($payment, $order('2026-11-28'), 300.95), 'too far from the day');
        self::assertFalse(LooseMatch::paymentMatches(self::order('JLCPCB'), $order('2026-12-05'), 300.95), 'only a payment');
    }

    #[Test]
    public function a_later_payment_belongs_to_an_order_weeks_before_and_adds_to_it(): void
    {
        $payment = new OrderProposal('JLCPCB', 'X', ProposalKind::Paid, '2026-12-23', 'EUR', total: '12.5', numberMissing: true);
        $order = static fn (string $day): ExistingOrder => new ExistingOrder(7, orderDate: $day);

        self::assertTrue(LooseMatch::surchargeMatches($payment, $order('2026-12-05')), 'a JLC order weeks before, Stefan 2026-12-23');
        self::assertFalse(LooseMatch::surchargeMatches($payment, $order('2026-12-21')), 'its own days: the order\'s payment');
        self::assertFalse(LooseMatch::surchargeMatches($payment, $order('2026-09-01')), 'too long ago');
        self::assertFalse(LooseMatch::surchargeMatches(self::order('JLCPCB'), $order('2026-12-05')), 'only a payment');

        $intake = new Intake(DutyTable::initial(), ['jlcpcb', 'mail']);
        $later = new OrderProposal('JLCPCB', 'W2026010100000001', ProposalKind::Surcharge, '2026-12-23', 'EUR', total: '12.5');
        self::assertSame(IntakeVerdict::Update, $intake->decide('mail', $later, new ExistingOrder(7, values: ['total' => '300.95 EUR'])), 'also on an order in euro');
        self::assertSame(IntakeVerdict::Nothing, $intake->decide('mail', $later, null), 'never starts one');
    }

    #[Test]
    public function a_question_and_a_later_payment_stand_alone_in_the_inbox(): void
    {
        $groups = \Taxmod\Core\Import\InboxGrouping::group([
            1 => new OrderProposal('JLCPCB', 'W1', ProposalKind::Shipped, trackingNumbers: ['T1']),
            2 => new OrderProposal('JLCPCB', 'W1', ProposalKind::Other),
            3 => new OrderProposal('JLCPCB', 'W1', ProposalKind::Surcharge, total: '5'),
            4 => new OrderProposal('JLCPCB', 'W1', ProposalKind::Other, lines: [new ProposalLine('PCB', 5.0)]),
            5 => new OrderProposal('JLCPCB', 'W1', ProposalKind::Other, source: 'jlcpcb'),
        ]);

        self::assertContains([1, 4], $groups, 'a mail with items still joins its order');
        self::assertContains([2, 5], $groups, 'F32: the question stays until he discards it; mail and API status are one');
        self::assertContains([3], $groups);
    }
}
