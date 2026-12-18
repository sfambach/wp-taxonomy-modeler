<?php declare(strict_types=1);

namespace Taxmod\Core\Scan;

use Taxmod\Core\Printing\ScannedCode;

/** A manufacturer's EAN/GTIN: 8, 12, 13 or 14 digits with a valid GS1 check digit (D-1703). */
final class GtinReader implements ScanReader
{
    public function read(string $raw): ?ScanReading
    {
        $digits = trim($raw);

        return ScannedCode::isGtin($digits) ? new ScanReading('gtin', identifiers: [$digits]) : null;
    }
}
