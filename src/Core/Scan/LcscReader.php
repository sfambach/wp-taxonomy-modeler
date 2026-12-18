<?php declare(strict_types=1);

namespace Taxmod\Core\Scan;

/**
 * The QR code on an LCSC bag: `{pbn:PICK…,on:SO…,pc:C2040,pm:RP2040,qty:10,mc:…,cc:1,…}` — `pm` the manufacturer part,
 * `pc` LCSC's own part number, `qty` the quantity, `on` the order.
 */
final class LcscReader implements ScanReader
{
    public function read(string $raw): ?ScanReading
    {
        $text = trim($raw);

        if (preg_match('/^\{(.*)\}$/s', $text, $m) !== 1 || ! str_contains($m[1], 'pc:')) {
            return null;
        }

        $fields = [];

        foreach (explode(',', $m[1]) as $pair) {
            [$key, $value] = array_pad(explode(':', $pair, 2), 2, '');
            $fields[trim($key)] = trim($value);
        }

        $identifiers = array_values(array_filter([$fields['pm'] ?? '', $fields['pc'] ?? ''], static fn (string $id): bool => $id !== ''));

        return $identifiers === [] ? null : new ScanReading('lcsc', identifiers: array_values(array_unique($identifiers)), quantity: $fields['qty'] ?? '', order: $fields['on'] ?? '');
    }
}
