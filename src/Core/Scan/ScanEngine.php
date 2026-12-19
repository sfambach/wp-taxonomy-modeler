<?php declare(strict_types=1);

namespace Taxmod\Core\Scan;

/**
 * The scan engine (Stefan 2026-12-18: «die entscheidet, was für ein Barcode ist, und dann entsprechend sucht»): every scanned or
 * typed code goes through here — the scanner page, the camera button, a search box, a record picker. It asks its readers in turn;
 * the first that understands the text answers, and a text nobody understands is looked up as it stands.
 *
 * ```mermaid
 * flowchart LR
 *   T[scanned text] --> L{label code / link?} -- yes --> R[record]
 *   L -- no --> G{EAN?} -- no --> M{"module readers (filter)"} -- no --> D{"distributor 2D (ISO 15434, LCSC)?"}
 *   G -- yes --> I[identifiers]
 *   M -- yes --> I
 *   D -- yes --> I
 *   D -- no --> X["text as it stands"] --> I
 * ```
 *
 * Extensible: a module's reader joins through the filter `taxmod_scan_readers` and is asked before the shipped distributor readers
 * («erweiterbar auf weitere Barcodes», 2026-12-18). Pure: nothing is looked up here; {@see \Taxmod\WordPress\Printing\ScanLookup}
 * turns a reading into records.
 */
final class ScanEngine
{
    /** @param list<ScanReader> $readers in the order they are asked */
    public function __construct(private readonly array $readers)
    {
    }

    /**
     * The shipped readers with the modules' ones in between.
     *
     * @param list<string>     $letters the registered label letters
     * @param list<ScanReader> $more    readers of the modules
     */
    public static function with(array $letters, array $more = []): self
    {
        return new self([new LabelCodeReader($letters), new GtinReader(), ...$more, new Iso15434Reader(), new LcscReader()]);
    }

    /** The reading of the first reader that understands `$raw`; a plain text otherwise, empty for nothing. */
    public function read(string $raw): ScanReading
    {
        foreach ($this->readers as $reader) {
            $reading = $reader->read($raw);

            if ($reading !== null) {
                return $reading;
            }
        }

        $text = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $raw));

        return new ScanReading('text', identifiers: $text === '' ? [] : [$text]);
    }
}
