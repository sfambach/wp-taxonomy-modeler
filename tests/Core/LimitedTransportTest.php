<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Http\CallLedger;
use Taxmod\Core\Http\CallLimit;
use Taxmod\Core\Http\HttpRequest;
use Taxmod\Core\Http\HttpResponse;
use Taxmod\Core\Http\HttpTransport;
use Taxmod\Core\Http\LimitedTransport;

/** The API limits of every module (D-1713): gap, day cap, HTTP 429. */
final class LimitedTransportTest extends TestCase
{
    #[Test]
    public function the_rule_spaces_calls_and_counts_the_day(): void
    {
        $limit  = CallLimit::perSecond('farnell', 2, 1000);
        $first  = $limit->next([], '2026-12-05', 100.0);
        $second = $limit->next($first['state'], '2026-12-05', 100.1);

        $this->assertSame([true, 0.0, 1], [$first['allowed'], $first['wait'], $first['state']['count']]);
        $this->assertEqualsWithDelta(0.4, $second['wait'], 1e-9);
        $this->assertEqualsWithDelta(100.5, $second['state']['last'], 1e-9);
        $this->assertFalse($limit->next(['day' => '2026-12-05', 'count' => 1000], '2026-12-05', 1.0)['allowed']);
        $this->assertSame(1, $limit->next(['day' => '2026-12-05', 'count' => 1000], '2026-12-06', 1.0)['state']['count']);
        $this->assertTrue((new CallLimit('x'))->next(['day' => 'd', 'count' => 99], 'd', 1.0)['allowed']);
    }

    #[Test]
    public function the_port_waits_refuses_a_used_day_and_turns_429_into_the_modules_refusal(): void
    {
        $ledger = new class implements CallLedger {
            /** @var array<string, array<string, mixed>> */
            public array $states = [];

            public function state(string $name): array
            {
                return $this->states[$name] ?? [];
            }

            public function keep(string $name, array $state): void
            {
                $this->states[$name] = $state;
            }
        };
        $statuses = [200, 200, 429];
        $inner    = new class ($statuses) implements HttpTransport {
            /** @param list<int> $statuses */
            public function __construct(private array $statuses)
            {
            }

            public function send(HttpRequest $request): HttpResponse
            {
                return new HttpResponse((int) array_shift($this->statuses), '{}');
            }
        };
        $waited = [];
        $port   = new LimitedTransport($inner, new CallLimit('t', 0.5, 3), $ledger,
            static fn (string $why, CallLimit $l): \Throwable => new \RuntimeException($why . ':' . $l->name),
            static fn (): float => 1000.0, static function (float $s) use (&$waited): void {
                $waited[] = $s;
            });

        $this->assertSame(200, $port->send(new HttpRequest('GET', 'https://x'))->status);
        $this->assertSame(200, $port->send(new HttpRequest('GET', 'https://x'))->status);
        $this->assertSame([0.5], $waited);

        try {
            $port->send(new HttpRequest('GET', 'https://x'));
            $this->fail('429 must refuse');
        } catch (\RuntimeException $e) {
            $this->assertSame('busy:t', $e->getMessage());
        }

        // A minute of rest after «too many», then the day is used up (3 of 3).
        try {
            $port->send(new HttpRequest('GET', 'https://x'));
            $this->fail('a busy API is left alone');
        } catch (\RuntimeException $e) {
            $this->assertSame('busy:t', $e->getMessage());
        }

        $ledger->states['t']['until'] = 0.0;
        $this->expectExceptionMessage('day:t');
        $port->send(new HttpRequest('GET', 'https://x'));
    }
}
