<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\TestCase;
use Taxmod\Core\Exception\NotADuration;
use Taxmod\Core\Service\Duration;

/** D-1612: a duration typed as a person writes it, with the factors of the model's units. */
final class DurationTest extends TestCase
{
    private function duration(): Duration
    {
        return new Duration(['s' => 1.0, 'min' => 60.0, 'h' => 3600.0]);
    }

    public function testTheWaysToTypeOneAndAHalfHours(): void
    {
        foreach (['1:30', '1:30 h', '1:30:00', '90 min', '1,5 h', '1.5h', '90', '1 h 30 min', '5400 s'] as $typed) {
            self::assertSame(5400.0, $this->duration()->parse($typed), $typed);
        }
    }

    /** Stefan 2026-12-23: «02 00 00 sollte 2 Stunden ergeben» — ISO 8601 basic format and the dictated clock. */
    public function testTheClockWithoutColonsIsHoursMinutesSeconds(): void
    {
        foreach (['020000', '0200', '02 00 00', '02, 00, 00', '02.00.00', '2,00,00', '2 00', '02:00', '02:00:00'] as $typed) {
            self::assertSame(7200.0, $this->duration()->parse($typed), $typed);
        }

        self::assertSame(45296.0, $this->duration()->parse('123456'));
        self::assertSame(5400.0, $this->duration()->parse('0130'));
        self::assertSame(72000.0, $this->duration()->parse('1200'), 'four digits without a leading zero stay minutes');
        self::assertSame(5400.0, $this->duration()->parse('90'));
        self::assertSame(90.0, $this->duration()->parse('1,5'), 'one comma is a decimal: minutes');
    }

    public function testAClockWithoutColonsAndAnImpossibleMinuteIsRefused(): void
    {
        foreach (['029900', '0275', '02 75 00', '02.00.75'] as $typed) {
            try {
                $this->duration()->parse($typed);
                self::fail($typed . ' was read');
            } catch (NotADuration) {
                self::assertTrue(true);
            }
        }
    }

    public function testNothingTypedIsNothing(): void
    {
        self::assertNull($this->duration()->parse('  '));
    }

    public function testWhatItDoesNotUnderstandIsRefusedNeverZero(): void
    {
        foreach (['abc', '1:75', '3 Tage', '1 h x', 'h 3'] as $typed) {
            try {
                $this->duration()->parse($typed);
                self::fail($typed . ' was read');
            } catch (NotADuration) {
                self::assertTrue(true);
            }
        }
    }

    public function testAUnitTheFieldLacksIsRefused(): void
    {
        $this->expectException(NotADuration::class);
        (new Duration(['s' => 1.0]))->parse('2 h');
    }

    /** Stefan 2026-12-01: the clock without converting to seconds — also where the model has only the second. */
    public function testTheClockNeedsOnlyTheSecond(): void
    {
        $seconds = new Duration(['s' => 1.0]);

        self::assertSame(5405.0, $seconds->parse('1:30:05'));
        self::assertSame(5400.0, $seconds->parse('1:30'));
        self::assertSame(2700.0, $seconds->parse('45'));
        self::assertSame('1:30:05', $seconds->shown(5405.0));
    }

    public function testWithoutTheSecondThereIsNoClock(): void
    {
        $this->expectException(NotADuration::class);
        (new Duration(['h' => 1.0]))->parse('1:30');
    }

    public function testShownAsAClock(): void
    {
        self::assertSame('1:30:00', $this->duration()->shown(5400.0));
        self::assertSame('0:00:00', $this->duration()->shown(0.0));
        self::assertSame('0:00:00', $this->duration()->shown(-5.0));
        self::assertSame('26:01:09', $this->duration()->shown(93669.4));
        self::assertSame('12.5 h', (new Duration(['h' => 1.0]))->shown(12.5));
    }
}
