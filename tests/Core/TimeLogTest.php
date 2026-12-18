<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\TestCase;
use Taxmod\Core\Service\TimeLog;

final class TimeLogTest extends TestCase
{
    private static function entry(int $id, string $kind, float $seconds, ?string $start = null, ?string $end = null, int $person = 1, int $settled = 0): array
    {
        return ['id' => $id, 'kind' => $kind, 'start' => $start, 'end' => $end, 'seconds' => $seconds, 'person' => $person, 'settled' => $settled];
    }

    public function testTotalsPerKindAndInAll(): void
    {
        $log = new TimeLog([self::entry(1, 'bau', 600), self::entry(2, 'test', 300), self::entry(3, 'bau', 60)]);

        self::assertSame(['' => 960.0, 'bau' => 660.0, 'test' => 300.0], $log->totals('2026-12-01 10:00:00'));
    }

    public function testARunningEntryCountsUpToNow(): void
    {
        $log = new TimeLog([self::entry(1, 'test', 0, '2026-12-01 10:00:00')]);

        self::assertSame(90.0, $log->totals('2026-12-01 10:01:30')['test']);
        self::assertSame(1, $log->runningOf(1)['id']);
        self::assertNull($log->runningOf(2));
    }

    public function testSettledEntriesLeaveWhatIsOpenButStayInAll(): void
    {
        $log = new TimeLog([self::entry(1, 'bau', 600, settled: 77), self::entry(2, 'bau', 60)]);

        self::assertSame(60.0, $log->totals('2026-12-01 10:00:00', true)['']);
        self::assertSame(660.0, $log->totals('2026-12-01 10:00:00')['']);
        self::assertSame([2], $log->unsettled());
        self::assertSame([], $log->unsettled('test'));
    }

    public function testEntriesOfAKindOldestFirstAndTheLastInfo(): void
    {
        $info = static fn (array $e, string $i): array => $e + ['info' => $i];
        $log  = new TimeLog([$info(self::entry(5, 'bau', 60), ''), $info(self::entry(2, 'bau', 600), 'Sockel'), self::entry(3, 'test', 30), $info(self::entry(4, 'bau', 10), 'R4')]);

        self::assertSame([2, 4, 5], array_column($log->entriesOf('bau'), 'id'));
        self::assertSame('R4', $log->lastInfo('bau'));
        self::assertSame('', $log->lastInfo('test'));
        self::assertSame(3, $log->entry(3)['id']);
        self::assertNull($log->entry(9));
    }
}
