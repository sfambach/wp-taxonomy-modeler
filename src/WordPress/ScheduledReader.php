<?php declare(strict_types=1);

namespace Taxmod\WordPress;

/**
 * D-1805 (INF-159, Stefan 22.12.2026 «Eigener Leser für nachts»): a scheduled run of a module reads the model without a user —
 * the night's consistency check of the Lager, which before got «model_refused» and showed «Prüfung fehlgeschlagen».
 *
 * The right is given by code only: a module names its cron hook on the filter `taxmod_scheduled_readers` (hook → module), no
 * switch, no WordPress user. Inside {@see self::run()} the read abilities answer yes, and only while all of these hold: WordPress
 * runs cron, nobody is logged in, the hook is the one running and it is on the list. Writes stay refused — no act, no entry in
 * the change log. Each run leaves one line in the error log (hook, duration, reads and records) and its time in an option of numbers
 * only, shown on the settings page.
 *
 * ```mermaid
 * flowchart LR
 *   C[WP-Cron: hook] --> R[ScheduledReader::run] --> W[the module's work] --> D[ModelDoor] -->|read abilities: allows()| A[Abilities]
 *   D -.->|write-data| X[refused]
 * ```
 */
final class ScheduledReader
{
    public const FILTER = 'taxmod_scheduled_readers';
    public const RUNS   = 'taxmod_scheduled_reader_runs';

    /** @var list<string> the hooks of the brackets open now, innermost last (re-entrant) */
    private static array $open = [];

    /** @var array<string, string>|null hook → module, read once per request */
    private static ?array $registered = null;

    private static int $reads = 0;

    private static int $records = 0;

    /**
     * The registered readers, hook → module; only string keys and values count.
     *
     * @return array<string, string>
     */
    public static function registered(): array
    {
        if (self::$registered === null) {
            $given = apply_filters(self::FILTER, []);
            $out   = [];

            foreach (is_array($given) ? $given : [] as $hook => $module) {
                if (is_string($hook) && $hook !== '' && is_string($module)) {
                    $out[$hook] = $module;
                }
            }

            self::$registered = $out;
        }

        return self::$registered;
    }

    /**
     * Runs `$work` as the scheduled reader of `$hook`; the bracket ends with it, also by an exception. A hook not on the list
     * runs as it is, without the bracket.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public static function run(string $hook, \Closure $work): mixed
    {
        if (! isset(self::registered()[$hook])) {
            return $work();
        }

        $start  = microtime(true);
        $before = [self::$reads, self::$records];
        self::$open[] = $hook;

        try {
            return $work();
        } finally {
            array_pop(self::$open);
            $reads   = self::$reads - $before[0];
            $records = self::$records - $before[1];
            $ms      = (int) round((microtime(true) - $start) * 1000);

            // One line per run: an inner bracket of the same run leaves its count to the outer one.
            if (self::$open === [] && self::allowsFor($hook)) {
                error_log(sprintf('Taxmod scheduled reader %s: %d ms, %d reads, %d records read without a user', $hook, $ms, $reads, $records));
                $runs        = get_option(self::RUNS, []);
                $runs        = is_array($runs) ? $runs : [];
                $runs[$hook] = ['at' => time(), 'ms' => $ms, 'reads' => $reads, 'records' => $records];
                update_option(self::RUNS, $runs, false);
            }
        }
    }

    /** Whether a read may go on without a user now: inside a bracket, in cron, nobody logged in, its hook running and listed. */
    public static function allows(): bool
    {
        $hook = self::$open === [] ? '' : self::$open[array_key_last(self::$open)];

        return $hook !== '' && self::allowsFor($hook);
    }

    /** Counts an answer read inside a bracket — one read, and the records it holds — for the run's line in the log. */
    public static function counted(array $answer): void
    {
        if (self::$open !== []) {
            self::$reads++;
            self::$records += isset($answer['records']) && is_array($answer['records']) ? count($answer['records']) : 0;
        }
    }

    /**
     * The last run per reader, for the settings page: hook → [at, ms, reads, records].
     *
     * @return array<string, array{at: int, ms: int, reads: int, records: int}>
     */
    public static function runs(): array
    {
        $runs = get_option(self::RUNS, []);

        return is_array($runs) ? array_filter($runs, 'is_array') : [];
    }

    /** For checks: forget the list read in this request. */
    public static function forget(): void
    {
        self::$registered = null;
    }

    private static function allowsFor(string $hook): bool
    {
        return isset(self::registered()[$hook]) && wp_doing_cron() && get_current_user_id() === 0 && ! is_user_logged_in() && doing_action($hook);
    }
}
