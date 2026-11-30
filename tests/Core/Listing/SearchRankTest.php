<?php declare(strict_types=1);

namespace Taxmod\Tests\Core\Listing;

use PHPUnit\Framework\TestCase;
use Taxmod\Core\Listing\SearchRank;

final class SearchRankTest extends TestCase
{
    public function testWholeWordBeforeWordStartBeforeInside(): void
    {
        $words = [1 => 'OLED 0,96″', 2 => 'Kartenslot', 3 => 'Stiftleisten-Set', 4 => 'Stiftleiste 1×40 · 2,54 mm', 5 => 'Doppelstiftleiste 2×20'];

        self::assertSame([4, 3, 5, 1, 2], SearchRank::ordered([1, 2, 3, 4, 5], $words, ['stiftleiste']));
    }

    public function testShorterFirstAmongEqualsThenAsFound(): void
    {
        $words = [7 => '10 kΩ · ±1 % · 0603 · Dünnfilm', 8 => 'ESP32 Modul 0603er Reihe', 9 => '1 kΩ · ±1 % · 0603', 10 => '2 kΩ · ±1 % · 0603'];

        self::assertSame([9, 10, 7, 8], SearchRank::ordered([8, 7, 9, 10], $words, ['0603']));
    }

    public function testSeveralWordsAddUp(): void
    {
        $words = [1 => 'Sound Blaster 16', 2 => 'ISA Blasters', 3 => 'ISA 8Bit Soundkarte'];

        self::assertSame([2, 1, 3], SearchRank::ordered([1, 2, 3], $words, ['isa', 'blaster']));
    }
}
