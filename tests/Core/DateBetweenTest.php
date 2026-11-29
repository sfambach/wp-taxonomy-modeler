<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Repository\DateBetween;

final class DateBetweenTest extends TestCase
{
    #[Test]
    public function both_days_are_inside_and_the_time_of_day_does_not_matter(): void
    {
        $window = DateBetween::of('2026-11-01', '2026-11-29');

        self::assertTrue($window->contains('2026-11-01'));
        self::assertTrue($window->contains('2026-11-29 23:59:59'));
        self::assertFalse($window->contains('2026-10-31 23:59:59'));
        self::assertFalse($window->contains('2026-11-30'));
        self::assertFalse($window->contains(null));
        self::assertFalse($window->contains('gestern'));
    }

    #[Test]
    public function it_is_a_condition_on_one_field(): void
    {
        self::assertSame(['field' => 7, 'op' => 'between', 'values' => ['2026-11-28', '2026-11-29']], DateBetween::of('2026-11-28', '2026-11-29')->on(7));
    }

    #[Test]
    public function a_wrong_day_or_a_window_backwards_is_refused(): void
    {
        foreach ([['2026-13-01', '2026-12-01'], ['2026-11-29', '2026-11-28'], ['29.11.2026', '2026-11-29']] as [$from, $to]) {
            try {
                DateBetween::of($from, $to);
                self::fail('accepted ' . $from . ' to ' . $to);
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
