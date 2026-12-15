<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Service\ShownPrefix;

/**
 * D-1772: a unit value is shown in the prefix that fits — only out of range, and within the family of its prefixes.
 */
final class ShownPrefixTest extends TestCase
{
    private const KIBI = ['id' => 1, 'factor' => '1024', 'symbol' => 'Ki'];
    private const MEBI = ['id' => 2, 'factor' => '1048576', 'symbol' => 'Mi'];
    private const KILO = ['id' => 3, 'factor' => '1000', 'symbol' => 'k'];
    private const MEGA = ['id' => 4, 'factor' => '1000000', 'symbol' => 'M'];
    private const MIKRO = ['id' => 5, 'factor' => '0.000001', 'symbol' => 'µ'];
    private const NANO = ['id' => 6, 'factor' => '0.000000001', 'symbol' => 'n'];
    private const CENTI = ['id' => 7, 'factor' => '0.01', 'symbol' => 'c'];

    #[Test]
    public function bytesTakeTheBinaryPrefixThatFits(): void
    {
        self::assertSame(['numbers' => ['1'], 'symbol' => 'Mi'], ShownPrefix::of(['1048576'], null, [self::KIBI, self::MEBI], true));
        self::assertSame(['numbers' => ['32'], 'symbol' => 'Ki'], ShownPrefix::of(['32768'], null, [self::KIBI, self::MEBI], true));
    }

    #[Test]
    public function aNumberInRangeStaysAsStored(): void
    {
        self::assertNull(ShownPrefix::of(['25'], self::CENTI, [self::CENTI, self::KILO], true));
        self::assertNull(ShownPrefix::of(['512'], self::KIBI, [self::KIBI, self::MEBI], true));
        self::assertNull(ShownPrefix::of(['0'], null, [self::KILO], false));
    }

    #[Test]
    public function aStoredPrefixKeepsItsFamily(): void
    {
        self::assertSame(['numbers' => ['1.5'], 'symbol' => 'Mi'], ShownPrefix::of(['1536'], self::KIBI, [self::KIBI, self::MEBI, self::KILO, self::MEGA], false));
        self::assertSame(['numbers' => ['1.5'], 'symbol' => 'M'], ShownPrefix::of(['1500'], self::KILO, [self::KIBI, self::MEBI, self::KILO, self::MEGA], false));
    }

    #[Test]
    public function aSmallNumberTakesASmallerStep(): void
    {
        self::assertSame(['numbers' => ['100'], 'symbol' => 'n'], ShownPrefix::of(['0.1'], self::MIKRO, [self::MIKRO, self::NANO], true));
    }

    #[Test]
    public function aRangeScalesBothNumbersByTheLarger(): void
    {
        self::assertSame(['numbers' => ['0.5', '2'], 'symbol' => 'k'], ShownPrefix::of(['500', '2000'], null, [self::KILO], false));
    }

    #[Test]
    public function bitsReadAsBytesInTheReferenceUnit(): void
    {
        $byte = ShownPrefix::inReference('262144', null, '0.125');

        self::assertSame('32768', $byte);
        self::assertFalse(ShownPrefix::fits(['262144'], null, [self::KILO], false));
        self::assertSame(['numbers' => ['32'], 'symbol' => 'Ki'], ShownPrefix::of([$byte], null, [self::KIBI, self::MEBI], true));
    }

    #[Test]
    public function theShownNumberIsRoundedToThreePlaces(): void
    {
        self::assertSame(['numbers' => ['465.661'], 'symbol' => 'Mi'], ShownPrefix::of(['476837'], self::KIBI, [self::KIBI, self::MEBI], true));
    }
}
