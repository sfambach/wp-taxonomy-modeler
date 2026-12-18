<?php declare(strict_types=1);

namespace Taxmod\Core\Scan;

/**
 * What one scan says, as a reader understood it (Stefan 2026-12-18, «Scan-Engine»): either a record named by its label code, or
 * identifiers to look up — a manufacturer's or a distributor's part number, an EAN — with what else the label carries.
 */
final class ScanReading
{
    /**
     * @param string       $format      which reader understood it: label, gtin, iso15434, lcsc, text, or a module's own name
     * @param list<string> $identifiers what to look up, most specific first (manufacturer part number before the distributor's)
     */
    public function __construct(
        public readonly string $format,
        public readonly int $record = 0,
        public readonly ?string $kind = null,
        public readonly array $identifiers = [],
        public readonly string $quantity = '',
        public readonly string $order = '',
    ) {
    }

    /** A label code or a record link: it names one record, nothing is looked up. */
    public function namesARecord(): bool
    {
        return $this->record > 0;
    }
}
