<?php declare(strict_types=1);

namespace Taxmod\Core\Scan;

/**
 * A distributor's 2D label after ISO/IEC 15434 with ANSI MH10.8.2 data identifiers — the DataMatrix on Mouser, DigiKey, Farnell,
 * TME bags: `[)>` RS `06` GS `1P<manufacturer part>` GS `P<customer/distributor part>` GS `Q<quantity>` GS `K<order>` … RS EOT.
 *
 * ```mermaid
 * flowchart LR
 *   R["[)>␞06␝K123␝1PBC547B␝Q10␞␄"] --> S["split at GS (or «|»)"] --> D["data identifiers"]
 *   D --> I["identifiers: 1P, P, 30P"]
 *   D --> Q["quantity: Q"]
 *   D --> O["order: K"]
 * ```
 *
 * ⚠️ *A keyboard scanner may drop the group separator; the camera script hands it on as «|». Without any separator the fields
 * cannot be told apart, and the reader declines.*
 */
final class Iso15434Reader implements ScanReader
{
    /** Data identifiers that name a part, most specific first: manufacturer part, customer (distributor) part, supplier part. */
    private const PARTS = ['1P', 'P', '30P'];

    public function read(string $raw): ?ScanReading
    {
        $text = (string) preg_replace('/^\s+|[\x04\s]+$/', '', $raw);

        if (preg_match('/^\[\)>[\x1E|]?(\d\d)[\x1D|](.*)$/s', $text, $m) !== 1) {
            return null;
        }

        $fields = [];

        foreach (preg_split('/[\x1D\x1E|]/', $m[2]) ?: [] as $field) {
            // A data identifier: up to three digits and one letter, then the value (MH10.8.2).
            if (preg_match('/^(\d{0,3}[A-Z])(.+)$/', trim($field), $f) === 1 && ! isset($fields[$f[1]])) {
                $fields[$f[1]] = trim($f[2]);
            }
        }

        $identifiers = [];

        foreach (self::PARTS as $id) {
            if (($fields[$id] ?? '') !== '') {
                $identifiers[] = $fields[$id];
            }
        }

        if ($identifiers === [] && ($fields['K'] ?? '') === '') {
            return null;
        }

        return new ScanReading('iso15434', identifiers: array_values(array_unique($identifiers)), quantity: $fields['Q'] ?? '', order: $fields['K'] ?? '');
    }
}
