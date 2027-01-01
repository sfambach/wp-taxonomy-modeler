<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Import\ExistingLine;
use Taxmod\Core\Import\ExistingOrder;
use Taxmod\Core\Import\OrderProposal;
use Taxmod\Core\Import\ParcelLines;
use Taxmod\Core\Import\ProposalKind;
use Taxmod\Core\Import\ProposalLine;

/**
 * A delivery message covers the purchases it names: a part of its order, and items of other orders in the same parcel.
 */
final class ImportParcelLinesTest extends TestCase
{
    private static function message(string ...$titles): OrderProposal
    {
        return new OrderProposal('Amazon', '304-1', ProposalKind::Delivered, lines: array_map(static fn (string $t): ProposalLine => new ProposalLine($t, 1.0), $titles));
    }

    /** @param array<int, string> $lines */
    private static function order(int $id, array $lines): ExistingOrder
    {
        return new ExistingOrder($id, [], null, lines: array_map(static fn (int $k, string $t): ExistingLine => new ExistingLine($k, $t), array_keys($lines), $lines));
    }

    #[Test]
    public function aPartOfTheOrderIsNotTheWholeOrder(): void
    {
        $named = self::order(1, [11 => 'Holzschrauben 3,5 x 20 mm, 360 Stück', 12 => 'Holzschraube, 3,5 x 16 mm, 200 Stück']);
        $split = ParcelLines::split(self::message('Holzschraube, 3,5 x 16 mm, 200 Stück'), $named, []);

        self::assertSame([12], $split['own']);
        self::assertFalse($split['whole']);
        self::assertSame([], $split['foreign']);
    }

    #[Test]
    public function allItemsOrNoneKnownMeanTheWholeOrder(): void
    {
        $named = self::order(1, [11 => 'Holzschrauben 3,5 x 20 mm, 360 Stück', 12 => 'Holzschraube, 3,5 x 16 mm, 200 Stück']);

        self::assertTrue(ParcelLines::split(self::message('Holzschrauben 3,5 x 20 ...', 'Holzschraube, 3,5 x 16 mm, 200 Stück'), $named, [])['whole']);
        self::assertTrue(ParcelLines::split(self::message('Something else'), $named, [])['whole']);
        self::assertTrue(ParcelLines::split(new OrderProposal('Amazon', '304-1', ProposalKind::Delivered), $named, [])['whole']);
    }

    #[Test]
    public function anItemOfAnotherOrderInTheSameParcelIsFoundThere(): void
    {
        $named = self::order(1, [11 => 'Zigbee Taster SNZB-01M']);
        $other = self::order(2, [21 => 'Holzschrauben 3,5 x 20 mm, 360 Stück', 22 => 'Holzschraube, 3,5 x 16 mm, 200 Stück']);
        $third = self::order(3, [31 => 'Holzschraube, 3,5 x 12 mm, 200 Stück']);
        $split = ParcelLines::split(self::message('Zigbee Taster SNZB-01M', 'Holzschraube, 3,5 x 16 mm, 200 Stück'), $named, [$other, $third]);

        self::assertSame([11], $split['own']);
        self::assertTrue($split['whole']);
        self::assertSame([2], array_keys($split['foreign']));
        self::assertSame([22], $split['foreign'][2]['lines']);
    }

    #[Test]
    public function anAmbiguousItemCountsNowhere(): void
    {
        $named = self::order(1, [11 => 'Zigbee Taster SNZB-01M']);
        $a = self::order(2, [21 => 'USB-C Kabel 1 m']);
        $b = self::order(3, [31 => 'USB-C Kabel 1 m']);

        self::assertSame([], ParcelLines::split(self::message('Zigbee Taster SNZB-01M', 'USB-C Kabel 1 m'), $named, [$a, $b])['foreign']);
    }

    #[Test]
    public function decomposedUmlautsMatchComposedOnes(): void
    {
        $named = self::order(1, [11 => "Schrauben 360 Stu\u{0308}ck", 12 => 'Kabel']);

        self::assertSame([11], ParcelLines::split(self::message('Schrauben 360 Stück'), $named, [])['own']);
    }

    #[Test]
    public function onlyItemsOfAnotherOrderCoverNoneOfTheNamedOne(): void
    {
        $named = self::order(1, [11 => 'Zigbee Taster SNZB-01M']);
        $other = self::order(2, [21 => 'Holzschraube, 3,5 x 16 mm, 200 Stück']);
        $split = ParcelLines::split(self::message('Holzschraube, 3,5 x 16 mm, 200 Stück'), $named, [$other]);

        self::assertSame([], $split['own']);
        self::assertFalse($split['whole']);
        self::assertSame([21], $split['foreign'][2]['lines']);
    }

    #[Test]
    public function aShortTitleMatchesOnlyItself(): void
    {
        $named = self::order(1, [11 => 'Kabel', 12 => 'Zigbee Taster SNZB-01M']);

        self::assertSame([], ParcelLines::split(self::message('Kabel USB-C 1 m, geflochten'), $named, [])['own']);
        self::assertSame([], ParcelLines::split(self::message('Zigbee...'), $named, [])['own'], 'a cut title shorter than 12 characters names nothing');
        self::assertSame([11], ParcelLines::split(self::message('Kabel'), $named, [])['own']);
        self::assertSame([12], ParcelLines::split(self::message('Zigbee Taster...'), $named, [])['own']);
    }
}
