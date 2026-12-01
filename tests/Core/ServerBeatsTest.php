<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Scheduling\CronClockMode;
use Taxmod\Core\Scheduling\ServerBeats;

/**
 * The server cron's beat (D-1623): measured from its calls, «server only» within 5 minutes, the fall back after 3 silent beats.
 *
 * @see docs/NewConcept/90-decision-log.md
 */
final class ServerBeatsTest extends TestCase
{
    #[Test]
    public function without_a_choice_the_server_cron_runs_beside_the_page_views(): void
    {
        self::assertSame(CronClockMode::ServerAndWordPress, CronClockMode::fromStored(''));
        self::assertSame(CronClockMode::ServerAndWordPress, CronClockMode::fromStored('nonsense'));
        self::assertFalse(CronClockMode::ServerOnly->viewsWakeJobs());
        self::assertTrue(CronClockMode::WordPress->viewsWakeJobs());
    }

    #[Test]
    public function the_interval_is_the_median_gap_and_needs_two_calls(): void
    {
        self::assertNull(ServerBeats::of([])->interval());
        self::assertNull(ServerBeats::of([1000])->interval());
        self::assertSame(300, ServerBeats::of([1000, 1300, 1600, 2500])->interval());
    }

    #[Test]
    public function a_call_within_a_minute_is_the_same_beat_and_only_five_are_kept(): void
    {
        $beats = ServerBeats::of([1000])->recorded(1030);
        self::assertSame([1000], $beats->moments());

        for ($moment = 1300; $moment <= 3100; $moment += 300) {
            $beats = $beats->recorded($moment);
        }

        self::assertSame([1900, 2200, 2500, 2800, 3100], $beats->moments());
    }

    #[Test]
    public function stored_rubbish_is_dropped_and_order_restored(): void
    {
        self::assertSame([100, 400], ServerBeats::of(['400', 'x', -5, 100, null])->moments());
    }

    #[Test]
    public function server_only_needs_a_measured_beat_of_five_minutes(): void
    {
        self::assertFalse(ServerBeats::of([1000])->allowsServerOnly());
        self::assertTrue(ServerBeats::of([1000, 1300, 1600])->allowsServerOnly());
        self::assertFalse(ServerBeats::of([3600, 7200, 10800])->allowsServerOnly());
    }

    #[Test]
    public function server_only_falls_back_after_three_silent_beats(): void
    {
        $beats = ServerBeats::of([1000, 1300, 1600]);

        self::assertSame(CronClockMode::ServerOnly, $beats->effective(CronClockMode::ServerOnly, 1600 + 900));
        self::assertSame(CronClockMode::ServerAndWordPress, $beats->effective(CronClockMode::ServerOnly, 1600 + 901));
        self::assertSame(CronClockMode::ServerAndWordPress, ServerBeats::of([])->effective(CronClockMode::ServerOnly, 5000));
        self::assertSame(CronClockMode::WordPress, $beats->effective(CronClockMode::WordPress, 99999));
    }
}
