<?php declare(strict_types=1);

namespace Taxmod\Core\Scan;

/**
 * One way of reading a scanned text — a label code, an EAN, a distributor's DataMatrix … The engine asks the readers in turn; the
 * first that understands the text answers. A module adds its own through the filter `taxmod_scan_readers` (Stefan 2026-12-18:
 * «erweiterbar auf weitere Barcodes»).
 */
interface ScanReader
{
    /** The reading, or null when this reader does not understand the text. `$raw` is as scanned, control characters included. */
    public function read(string $raw): ?ScanReading;
}
