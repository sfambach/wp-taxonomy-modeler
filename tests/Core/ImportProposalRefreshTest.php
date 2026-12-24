<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Import\OrderProposal;
use Taxmod\Core\Import\ProposalKind;
use Taxmod\Core\Import\ProposalLine;
use Taxmod\Core\Import\ProposalRefresh;

/** When a new reading of the same mail may replace its open inbox row (2026-12-24). */
final class ImportProposalRefreshTest extends TestCase
{
    private static function receipt(array $lines = [], ?string $total = null, ProposalKind $kind = ProposalKind::Ordered, string $number = 'TX-1'): OrderProposal
    {
        return new OrderProposal('PayPal', $number, $kind, '2026-12-19', 'EUR', $lines, total: $total, source: 'mail', externalId: '<m@paypal>');
    }

    #[Test]
    public function aReadingThatBringsTheMissingItemsOrTotalFillsTheRow(): void
    {
        $items = [new ProposalLine('LiPo 606090', 2.0, '13.99')];

        self::assertTrue(ProposalRefresh::fills(self::receipt(), self::receipt($items, '32.88')));
        self::assertTrue(ProposalRefresh::fills(self::receipt($items), self::receipt($items, '32.88')), 'the total alone');
    }

    #[Test]
    public function aRowThatHasWhatTheReadingBringsKeepsIt(): void
    {
        $items = [new ProposalLine('LiPo 606090', 2.0, '13.99')];

        self::assertFalse(ProposalRefresh::fills(self::receipt($items, '32.88'), self::receipt([new ProposalLine('other', 1.0)], '1.00')));
        self::assertFalse(ProposalRefresh::fills(self::receipt(), self::receipt()), 'nothing new');
    }

    #[Test]
    public function aRowThatNowSaysSomethingElseIsNotTouched(): void
    {
        $fresh = self::receipt([new ProposalLine('LiPo 606090', 2.0)], '32.88', ProposalKind::Paid);

        self::assertFalse(ProposalRefresh::fills(self::receipt([], null, ProposalKind::Surcharge), $fresh), 'kind changed after filing');
        self::assertFalse(ProposalRefresh::fills(self::receipt([], null, ProposalKind::Paid, 'TX-2'), $fresh), 'another order number');
    }
}
