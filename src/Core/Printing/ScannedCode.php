<?php declare(strict_types=1);

namespace Taxmod\Core\Printing;

/**
 * What a scanner typed, read back into the label code it came from (D-1032): a kind letter and the record id, a bare
 * record id, or a manufacturer's EAN/GTIN. Which letters are kinds the modeller does not know; the modules register them
 * (D-1632), the caller hands them in. A scanner is a keyboard, so the code arrives as keystrokes and may carry the host's
 * keyboard layout.
 *
 * ```mermaid
 * flowchart LR
 *   S["scanner types «M-48284»<br/>or «Mß48284» on a German layout"] --> R["ScannedCode::read(typed, letters)"]
 *   R -->|registered letter| K["kind + record id"]
 *   R -->|"8, 12, 13 or 14 digits, check digit right"| G["EAN / GTIN"]
 *   R -->|other digits| B["record id, kind unknown"]
 *   R -->|anything else| N[null]
 * ```
 *
 * ⚠️ *A scanner set to a US layout on a German host sends the key of «-», which the host reads as «ß»; any single
 * separator between letter and digits is therefore taken, not only the hyphen.*
 *
 * ⚠️ *Digits only are an EAN when their length is one of the GTIN lengths and the last digit is the GS1 check digit of the
 * others (D-1703, ideal: «EAN/GTIN als Scan-Schlüssel»); every other run of digits stays a record id (D-1206). Record ids
 * have six digits today, so no id is read as an EAN; from eight digits on one id in ten would be — the label then carries
 * its letter, and a bare id of that length is typed with it.*
 *
 * @see docs/NewConcept/90-decision-log.md D-1032, D-1206, D-1632
 */
final class ScannedCode
{
    private function __construct(
        public readonly ?string $kind,
        /** 0 for an EAN: it names no record. */
        public readonly int $record,
        /** The EAN/GTIN as scanned, '' for a label code or a record id. */
        public readonly string $gtin = '',
    ) {
    }

    /** @param list<string> $letters the kind letters the modules registered, upper case */
    public static function read(string $typed, array $letters): ?self
    {
        $typed = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $typed));

        if (preg_match('/^(\d{1,18})$/', $typed, $m) === 1) {
            return self::isGtin($m[1]) ? new self(null, 0, $m[1]) : self::of(null, $m[1]);
        }

        if (preg_match('/[?&]taxmod_open_record=(\d{1,18})(?:&|#|$)/', $typed, $m) === 1) {
            return self::of(null, $m[1]);
        }

        if (preg_match('/^([A-Za-z])\s*[^\p{L}\p{N}\s]?\s*(\d{1,18})$/u', $typed, $m) === 1
            || preg_match('/^([A-Za-z])\s*ß\s*(\d{1,18})$/u', $typed, $m) === 1) {
            $kind = strtoupper($m[1]);

            return in_array($kind, $letters, true) ? self::of($kind, $m[2]) : null;
        }

        return null;
    }

    /** The code as the label prints it: letter, dash, id — the bare id when the kind is unknown, the EAN as scanned. */
    public function code(): string
    {
        if ($this->gtin !== '') {
            return $this->gtin;
        }

        return $this->kind === null ? (string) $this->record : $this->kind . '-' . $this->record;
    }

    /** GS1 check digit: from the right, the digits before the check digit weigh 3, 1, 3, … (GTIN-8, -12, -13, -14). */
    public static function isGtin(string $digits): bool
    {
        if (preg_match('/^\d+$/', $digits) !== 1 || ! in_array(strlen($digits), [8, 12, 13, 14], true)) {
            return false;
        }

        $sum  = 0;
        $body = strrev(substr($digits, 0, -1));

        for ($i = 0, $n = strlen($body); $i < $n; $i++) {
            $sum += (int) $body[$i] * ($i % 2 === 0 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10 === (int) substr($digits, -1);
    }

    private static function of(?string $kind, string $digits): ?self
    {
        $id = (int) ltrim($digits, '0');

        return $id > 0 ? new self($kind, $id) : null;
    }
}
