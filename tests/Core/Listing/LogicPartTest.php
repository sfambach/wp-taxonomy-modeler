<?php declare(strict_types=1);

namespace Taxmod\Tests\Core\Listing;

use PHPUnit\Framework\TestCase;
use Taxmod\Core\Listing\LogicPart;
use Taxmod\Core\Listing\SearchRank;
use Taxmod\Core\Listing\Wildcard;

/** N26 (Plan 2.0): «74HCT125» finds the same function in every logic family, the exact type first, the others marked. */
final class LogicPartTest extends TestCase
{
    public function testReadsSeriesFamilyAndNumber(): void
    {
        self::assertSame(['series' => '74', 'family' => 'hct', 'number' => '125'], LogicPart::of('74HCT125'));
        self::assertSame(['series' => '74', 'family' => '', 'number' => '125'], LogicPart::of('74125'));
        self::assertSame(['series' => '74', 'family' => 'ls', 'number' => '125'], LogicPart::of('SN74LS125N'));
        self::assertNull(LogicPart::of('LM7805'));
        self::assertNull(LogicPart::of('CD4011'));
        self::assertNull(LogicPart::of('74xyz125'));
        self::assertSame(['series' => '74', 'family' => 'ahct', 'number' => '1g125'], LogicPart::of('74AHCT1G125'));
        self::assertSame(['series' => '74', 'family' => 'hc', 'number' => '4051'], LogicPart::of('74HC4051'));
        self::assertSame(['series' => '74', 'family' => 'lvc', 'number' => '245'], LogicPart::of('74LVC245AN'));
    }

    public function testFindsTheSameFunctionInAnotherFamily(): void
    {
        self::assertTrue(Wildcard::matches('Logik 74125 DIP14', '74HCT125'));
        self::assertTrue(Wildcard::matches('SN74LS125N', '74hct125'));
        self::assertFalse(Wildcard::matches('74HCT126', '74HCT125'));
        self::assertFalse(Wildcard::matches('74LS1250', '74HCT125'));
        self::assertTrue(Wildcard::matches('74LS125', '74125'));
        self::assertFalse(Wildcard::matches('74AHCT1G125', '74HCT125'));
    }

    public function testMarksOnlyAnotherFamily(): void
    {
        self::assertTrue(LogicPart::otherFamily('74LS125 DIP14', '74hct125'));
        self::assertFalse(LogicPart::otherFamily('74HCT125 DIP14', '74hct125'));
        self::assertFalse(LogicPart::otherFamily('NE555', '74hct125'));
        self::assertContains('74ls125', LogicPart::alike('74HCT125'));
        self::assertContains('74125', LogicPart::alike('74HCT125'));
    }

    public function testTheExactTypeRanksFirst(): void
    {
        $words = [1 => '74LS125', 2 => '74HCT125', 3 => '74125'];

        self::assertSame(2, SearchRank::ordered([1, 2, 3], $words, ['74hct125'])[0]);
    }
}
