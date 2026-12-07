<?php declare(strict_types=1);

namespace Taxmod\Core\Listing;

/**
 * A text file read as a table where it is one (CSV with `;` `,` tab or `|`), for the file dialog
 * ({@see \Taxmod\WordPress\Admin\ListPage::fileDialog()}). Stefan 07.12.: «CSV vielleicht schon als Tabelle … oder umschaltbar
 * auf RAW». The separator is the one the first line holds most of outside quotes; cells follow `str_getcsv`. A text without
 * any separator is no table — the dialog then shows it raw only.
 */
final class DelimitedText
{
    private const SEPARATORS = [';', ',', "\t", '|'];

    /**
     * @param list<list<string>> $rows every line's cells, in order; empty where the text is no table
     */
    private function __construct(public readonly string $separator, public readonly array $rows)
    {
    }

    public static function read(string $text): self
    {
        $text  = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
        $lines = array_values(array_filter(preg_split('/\r\n|\r|\n/', $text) ?: [], static fn (string $line): bool => trim($line) !== ''));

        if ($lines === []) {
            return new self('', []);
        }

        $separator = '';
        $most      = 0;

        foreach (self::SEPARATORS as $candidate) {
            $count = substr_count(self::unquoted($lines[0]), $candidate);

            if ($count > $most) {
                [$separator, $most] = [$candidate, $count];
            }
        }

        if ($separator === '') {
            return new self('', []);
        }

        return new self($separator, array_map(
            static fn (string $line): array => array_map(static fn (?string $cell): string => (string) $cell, str_getcsv($line, $separator, '"', '')),
            $lines,
        ));
    }

    public function isTable(): bool
    {
        return $this->rows !== [];
    }

    /** The widest line's cell count, so every row of the table gets as many cells. */
    public function width(): int
    {
        return $this->rows === [] ? 0 : max(array_map('count', $this->rows));
    }

    /** A separator inside quotes («"a;b"») does not count. */
    private static function unquoted(string $line): string
    {
        return preg_replace('/"(?:[^"]|"")*"/', '""', $line) ?? $line;
    }
}
