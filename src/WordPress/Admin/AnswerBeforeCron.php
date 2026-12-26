<?php declare(strict_types=1);

namespace Taxmod\WordPress\Admin;

/**
 * Measured 26.12. live (page times, http 1008/1012 ms on «reserve» and an order page): WordPress spawns its cron at shutdown
 * with a loopback of timeout 0.01 s, which cURL rounds up to 1 s — and the person waits for it, since the answer is only
 * complete when the script ends. For a Taxmod page or action the answer is handed over first (FastCGI/LiteSpeed), then the
 * cron is spawned as before; where the server cannot hand it over, this request leaves the cron to the next one.
 */
final class AnswerBeforeCron
{
    /** After WordPress flushed its buffers (1), before it spawns the cron (10). */
    public const PRIORITY = 9;

    private static ?float $handedOver = null;

    public static function register(): void
    {
        add_action('shutdown', [self::class, 'handOver'], self::PRIORITY);
    }

    public static function handOver(): void
    {
        if (self::$handedOver !== null || PageTimesLog::subject(is_admin(), wp_unslash($_GET), wp_unslash($_REQUEST)) === null) {
            return;
        }

        if (function_exists('fastcgi_finish_request') && fastcgi_finish_request()) {
            self::$handedOver = microtime(true);
        } elseif (function_exists('litespeed_finish_request') && litespeed_finish_request()) {
            self::$handedOver = microtime(true);
        } else {
            remove_action('shutdown', 'wp_cron');
            remove_action('shutdown', '_wp_cron');
        }
    }

    /** When the person had the whole answer; null while it was not handed over early. */
    public static function handedOver(): ?float
    {
        return self::$handedOver;
    }
}
