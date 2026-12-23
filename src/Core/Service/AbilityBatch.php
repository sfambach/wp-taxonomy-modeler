<?php declare(strict_types=1);

namespace Taxmod\Core\Service;

/**
 * Several read-only abilities in one request — one call of the connector instead of one per question.
 *
 * ```mermaid
 * flowchart LR
 *   L["calls: ability + input"] --> C{"known, read-only, not batch?"}
 *   C -- no --> R["refused, named"]
 *   C -- yes --> T{"time left?"}
 *   T -- no --> N["not_run"]
 *   T -- yes --> X["run, answer or error per call"]
 * ```
 *
 * ⚠️ **Only reading.** *A batch never writes: a change list belongs in one act of `apply` or `write-data`, where it is
 * all or nothing. A batch of reads is neither — each call answers for itself, one failing call does not stop the rest
 * unless the caller asks so.*
 *
 * ⚠️ **Time budget, not a cut.** *The host ends a request after about 60 s; calls that would start after the budget are
 * named in `not_run` instead of being lost to a timeout, so the caller repeats only those.*
 */
final class AbilityBatch
{
    public const MAX_CALLS = 20;

    /** Seconds after which no further call starts. */
    public const DEFAULT_BUDGET = 40.0;

    /**
     * @param \Closure(string): ?bool                                   $readOnly null = no such ability, else whether it only reads
     * @param \Closure(string, mixed): array{ok: bool, value: mixed}    $run      runs one ability with its input
     * @param \Closure(): float                                         $clock    seconds, monotonic enough for a budget
     */
    public function __construct(
        private readonly string $self,
        private readonly \Closure $readOnly,
        private readonly \Closure $run,
        private readonly \Closure $clock,
        private readonly float $budget = self::DEFAULT_BUDGET,
    ) {
    }

    /**
     * @param list<mixed> $calls each {ability: string, input?: mixed}
     * @return array{results: list<array<string, mixed>>, not_run: list<int>, ms: int}
     */
    public function run(array $calls, bool $stopOnError = false): array
    {
        if (count($calls) > self::MAX_CALLS) {
            throw new \InvalidArgumentException(sprintf('At most %d calls per batch, %d given.', self::MAX_CALLS, count($calls)));
        }

        $start   = ($this->clock)();
        $results = [];
        $notRun  = [];
        $stopped = false;

        foreach (array_values($calls) as $index => $call) {
            if ($stopped || ($this->clock)() - $start >= $this->budget) {
                $notRun[] = $index;
                continue;
            }

            $name  = is_array($call) ? trim((string) ($call['ability'] ?? '')) : '';
            $entry = ['index' => $index, 'ability' => $name];
            $error = $this->refusal($name);

            if ($error === null) {
                $answer = ($this->run)($name, is_array($call) && array_key_exists('input', $call) ? $call['input'] : null);
                $entry += $answer['ok'] ? ['ok' => true, 'result' => $answer['value']] : ['ok' => false, 'error' => $answer['value']];
            } else {
                $entry += ['ok' => false, 'error' => $error];
            }

            $results[] = $entry;
            $stopped   = $stopOnError && $entry['ok'] === false;
        }

        return ['results' => $results, 'not_run' => $notRun, 'ms' => (int) round((($this->clock)() - $start) * 1000)];
    }

    private function refusal(string $name): ?string
    {
        if ($name === '') {
            return 'Name the ability.';
        }

        if ($name === $this->self) {
            return 'A batch cannot call itself.';
        }

        return match (($this->readOnly)($name)) {
            null    => sprintf('There is no ability %s.', $name),
            false   => sprintf('%s writes; a batch only reads. Call it on its own.', $name),
            default => null,
        };
    }
}
