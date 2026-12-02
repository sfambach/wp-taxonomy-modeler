<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Service\PageTimes;

final class PageTimesTest extends TestCase
{
    #[Test]
    public function the_ring_keeps_the_newest_calls_and_forgets_the_oldest(): void
    {
        $entries = [];

        for ($i = 1; $i <= PageTimes::KEEP + 5; $i++) {
            $entries = PageTimes::with($entries, ['p' => 'p', 'ms' => $i]);
        }

        self::assertCount(PageTimes::KEEP, $entries);
        self::assertSame(6, $entries[0]['ms']);
        self::assertSame(PageTimes::KEEP + 5, $entries[PageTimes::KEEP - 1]['ms']);
    }

    #[Test]
    public function the_summary_gives_middle_and_longest_per_page_slowest_first(): void
    {
        $call    = static fn (string $page, int $ms, int $queries, int $at): array => ['p' => $page, 'ms' => $ms, 'q' => $queries, 't' => $at];
        $summary = PageTimes::summary([
            $call('fast', 100, 40, 1000),
            $call('slow', 900, 70, 1060),
            $call('slow', 3000, 72, 1180),
            $call('slow', 1100, 74, 1120),
            $call('fast', 300, 44, 1240),
        ]);

        self::assertSame(['slow', 'fast'], array_keys($summary));
        self::assertSame(['calls' => 3, 'median_ms' => 1100, 'max_ms' => 3000, 'median_queries' => 72, 'last' => 1180], $summary['slow']);
        self::assertSame(200, $summary['fast']['median_ms']);
    }

    #[Test]
    public function no_calls_give_no_summary(): void
    {
        self::assertSame([], PageTimes::summary([]));
    }

    #[Test]
    public function a_shape_keeps_the_wording_and_no_value(): void
    {
        $shape = PageTimes::shapeOf("SELECT * FROM wp_taxmod_relation_records WHERE node_record_id IN (12, 13, 14) AND value_text = 'Geheim'\n  AND id = 0x1F");

        self::assertSame('SELECT * FROM wp_taxmod_relation_records WHERE node_record_id IN (?…) AND value_text = ? AND id = ?', $shape);
        self::assertSame(PageTimes::shapeOf('SELECT 1 FROM t WHERE id = 7'), PageTimes::shapeOf('SELECT 1 FROM t WHERE id = 8'));
        self::assertLessThanOrEqual(PageTimes::SHAPE_LENGTH + 5, strlen(PageTimes::shapeOf('SELECT ' . str_repeat('a, ', 400) . 'b FROM t')));
    }

    #[Test]
    public function the_heaviest_parts_come_first_and_the_rest_stays_out(): void
    {
        $streamed = ['a #1 ← X::y' => ['ms' => 5], 'b #2 ← X::z' => ['ms' => 900], 'c #3 ← Y::y' => ['ms' => 40]];

        self::assertSame(['b #2 ← X::z', 'c #3 ← Y::y'], array_keys(PageTimes::heaviest($streamed, 2, static fn (array $s): int => $s['ms'])));
        self::assertSame(['q' => 9, 'p' => 3], PageTimes::heaviest(['p' => 3, 'q' => 9], 5, static fn (int $n): int => $n));
    }
}
