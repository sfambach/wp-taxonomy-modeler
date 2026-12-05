<?php declare(strict_types=1);

namespace Taxmod\Core\Http;

/**
 * An HTTP port that keeps a {@see CallLimit}: it waits for the gap, refuses a call once the day is used up, turns the API's
 * «too many» (HTTP 429) into the module's refusal and leaves the API alone for a minute after it (no retry at once), so a loop or a busy button never overruns a supplier.
 *
 * ```mermaid
 * flowchart LR
 *   R["send()"] --> L{"Tag aufgebraucht?"}
 *   L -- ja --> X["Modul-Fehler «day»"]
 *   L -- nein --> W["warten bis Abstand"] --> S["inner->send()"] --> T{"HTTP 429?"}
 *   T -- ja --> Y["1 min Ruhe, Modul-Fehler «busy»"]
 *   T -- nein --> A["Antwort"]
 * ```
 *
 * @see docs/NewConcept/90-decision-log.md D-1713
 */
final class LimitedTransport implements HttpTransport
{
    /** @var \Closure(): float */
    private readonly \Closure $clock;
    /** @var \Closure(float): void */
    private readonly \Closure $sleep;

    /**
     * @param \Closure(string, CallLimit): \Throwable $refused the module's exception, given `day` (used up) or `busy` (HTTP 429 now or a minute ago)
     * @param (\Closure(): float)|null                 $clock   seconds since the epoch; tests fix it
     * @param (\Closure(float): void)|null             $sleep   waits that many seconds; tests record it
     */
    public function __construct(
        private readonly HttpTransport $inner,
        private readonly CallLimit $limit,
        private readonly CallLedger $ledger,
        private readonly \Closure $refused,
        ?\Closure $clock = null,
        ?\Closure $sleep = null,
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
        $this->sleep = $sleep ?? static function (float $seconds): void {
            usleep((int) ceil($seconds * 1_000_000));
        };
    }

    public function send(HttpRequest $request): HttpResponse
    {
        $now  = ($this->clock)();
        $step = $this->limit->next($this->ledger->state($this->limit->name), gmdate('Y-m-d', (int) $now), $now);

        if (! $step['allowed']) {
            throw ($this->refused)($step['why'], $this->limit);
        }

        $this->ledger->keep($this->limit->name, $step['state']);

        if ($step['wait'] > 0.0) {
            ($this->sleep)($step['wait']);
        }

        $response = $this->inner->send($request);

        if ($response->status === 429) {
            $this->ledger->keep($this->limit->name, $this->limit->busy($step['state'], ($this->clock)()));

            throw ($this->refused)('busy', $this->limit);
        }

        return $response;
    }
}
