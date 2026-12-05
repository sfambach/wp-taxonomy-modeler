<?php declare(strict_types=1);

namespace Taxmod\Core\Http;

/** Where the calls of a {@see CallLimit} are counted; the edge keeps them in an option, a test in memory. */
interface CallLedger
{
    /** @return array{day?: string, count?: int, last?: float, until?: float} */
    public function state(string $name): array;

    /** @param array{day: string, count: int, last: float, until: float} $state */
    public function keep(string $name, array $state): void;
}
