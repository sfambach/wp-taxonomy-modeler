<?php declare(strict_types=1);

namespace Taxmod\Core\Service;

/**
 * Reads what an agent checks after every upload: new fatal errors in the PHP log, and whether a page came back broken.
 *
 * ⚠️ **Only reading text.** *The edge fetches the log tail and the pages; this class decides what counts as broken, so the
 * rule can be checked without WordPress (CD-1).*
 *
 * @see src/WordPress/SiteCheckAbility.php
 */
final class SiteHealthReading
{
    /** What a log line must say to count as a fatal error. */
    private const FATAL = ['PHP Fatal error', 'PHP Parse error', 'PHP Compile error', 'Uncaught Error', 'Uncaught TypeError'];

    /**
     * What a page shows when WordPress or PHP itself broke (de_DE and en) — whole sentences, since a post may well talk
     * about a «fatal error».
     */
    private const BROKEN_PAGE = [
        'kritischen Fehler auf deiner Website', 'kritischen Fehler auf Ihrer Website', 'critical error on this website',
        '<b>Fatal error</b>:', '<b>Parse error</b>:',
        'Error establishing a database connection', 'Fehler beim Aufbau einer Datenbankverbindung',
    ];

    /** Longest line handed back; a stack trace belongs in the log, not in the answer. */
    public const LINE_LENGTH = 300;

    /**
     * Fatal lines of the log tail written at or after `$since`, newest last.
     *
     * @param int $since Unix time
     * @return array{count: int, last: list<string>}
     */
    public static function fatalsSince(string $logTail, int $since, int $keep = 5): array
    {
        $found = [];

        foreach (preg_split('/\R/', $logTail) ?: [] as $line) {
            if (preg_match('/^\[([^\]]+)\]\s+(.*)$/', $line, $m) !== 1) {
                continue;
            }

            $at = strtotime(str_replace('-', ' ', $m[1]));

            if ($at === false || $at < $since || ! self::saysAny($m[2], self::FATAL)) {
                continue;
            }

            $found[] = mb_substr($line, 0, self::LINE_LENGTH);
        }

        return ['count' => count($found), 'last' => array_slice($found, -$keep)];
    }

    /** Whether a fetched page is broken: an error status, or WordPress' own error text in the body. */
    public static function pageBroken(int $status, string $body): bool
    {
        return $status === 0 || $status >= 500 || self::saysAny($body, self::BROKEN_PAGE);
    }

    /** @param list<string> $needles */
    private static function saysAny(string $text, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (stripos($text, $needle) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a log can be trusted to catch a fatal error: none without a file, stale when nothing was written to it for
     * $days days (the live debug.log stood still since 21.07.2026 — Prüftor 02.01.2027), else read.
     */
    public static function logState(?int $writtenAt, int $now, int $days = 7): string
    {
        return match (true) {
            $writtenAt === null            => 'none',
            $writtenAt < $now - 86400 * $days => 'stale',
            default                        => 'read',
        };
    }
}
