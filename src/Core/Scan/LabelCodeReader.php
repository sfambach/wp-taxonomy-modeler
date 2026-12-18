<?php declare(strict_types=1);

namespace Taxmod\Core\Scan;

use Taxmod\Core\Printing\ScannedCode;

/**
 * A Taxmod label code — letter, separator, record id (M-123, also «Mß123» from a US-layout scanner) — or a record link
 * (`taxmod_open_record=`), read by {@see ScannedCode} (D-1032, D-1206, D-1703). A bare number is not taken here: in a search it is
 * more often a value (a resistor's 100) than a record id; the scanner page reads it itself.
 */
final class LabelCodeReader implements ScanReader
{
    /** @param list<string> $letters the kind letters the modules registered, upper case */
    public function __construct(private readonly array $letters)
    {
    }

    public function read(string $raw): ?ScanReading
    {
        $typed = trim($raw);

        if (preg_match('/^\d+$/', $typed) === 1) {
            return null;
        }

        $code = ScannedCode::read($typed, $this->letters);

        return $code === null || $code->record < 1 ? null : new ScanReading('label', $code->record, $code->kind);
    }
}
