<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Service\AbilityBatch;

final class AbilityBatchTest extends TestCase
{
    /** @var list<string> */
    private array $ran = [];

    private float $now = 0.0;

    private function batch(float $budget = 40.0, float $step = 0.0): AbilityBatch
    {
        $known = ['taxmod/query' => true, 'taxmod/read-node' => true, 'taxmod/apply' => false, 'taxmod/batch' => true];

        return new AbilityBatch(
            'taxmod/batch',
            static fn (string $name): ?bool => $known[$name] ?? null,
            function (string $name, mixed $input) use ($step): array {
                $this->ran[] = $name;
                $this->now  += $step;

                return ($input['fail'] ?? false) ? ['ok' => false, 'value' => 'broken'] : ['ok' => true, 'value' => ['echo' => $input]];
            },
            fn (): float => $this->now,
            $budget,
        );
    }

    #[Test]
    public function each_call_answers_for_itself_and_writers_are_refused(): void
    {
        $out = $this->batch()->run([
            ['ability' => 'taxmod/query', 'input' => ['node' => 1]],
            ['ability' => 'taxmod/apply', 'input' => []],
            ['ability' => 'taxmod/batch'],
            ['ability' => 'taxmod/nope'],
            ['ability' => 'taxmod/read-node', 'input' => ['fail' => true]],
            ['ability' => 'taxmod/read-node'],
        ]);

        self::assertSame(['taxmod/query', 'taxmod/read-node', 'taxmod/read-node'], $this->ran);
        self::assertTrue($out['results'][0]['ok']);
        self::assertSame(['echo' => ['node' => 1]], $out['results'][0]['result']);
        self::assertStringContainsString('writes', $out['results'][1]['error']);
        self::assertStringContainsString('itself', $out['results'][2]['error']);
        self::assertStringContainsString('no ability', $out['results'][3]['error']);
        self::assertSame('broken', $out['results'][4]['error']);
        self::assertTrue($out['results'][5]['ok']);
        self::assertNull($out['results'][5]['result']['echo']);
        self::assertSame([], $out['not_run']);
    }

    #[Test]
    public function stop_on_error_leaves_the_rest_not_run(): void
    {
        $out = $this->batch()->run([
            ['ability' => 'taxmod/query', 'input' => ['fail' => true]],
            ['ability' => 'taxmod/query'],
        ], true);

        self::assertCount(1, $out['results']);
        self::assertSame([1], $out['not_run']);
    }

    #[Test]
    public function calls_after_the_time_budget_are_named_not_lost(): void
    {
        $out = $this->batch(10.0, 6.0)->run([
            ['ability' => 'taxmod/query'],
            ['ability' => 'taxmod/query'],
            ['ability' => 'taxmod/query'],
        ]);

        self::assertCount(2, $out['results']);
        self::assertSame([2], $out['not_run']);
        self::assertSame(12000, $out['ms']);
    }

    #[Test]
    public function too_many_calls_are_refused_whole(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->batch()->run(array_fill(0, AbilityBatch::MAX_CALLS + 1, ['ability' => 'taxmod/query']));
    }
}
