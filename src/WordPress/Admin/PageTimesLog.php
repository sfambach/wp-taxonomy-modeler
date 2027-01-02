<?php declare(strict_types=1);

namespace Taxmod\WordPress\Admin;

use Taxmod\Core\Service\PageTimes;
use Taxmod\Core\Service\PerformanceTargets;
use Taxmod\WordPress\Persistence\Query;

/**
 * Writes down what every Taxmod page took, after the page is sent — for the modeller's own pages and every module's, at one place.
 *
 * His word 2026-11-19: «dass du das mal mitloggst, vielleicht für jede Seite. Dann kann ich dir das schicken, dann musst du
 * nicht messen.» The line of {@see DrawingTimes} stands only under the model page and only in the developer mode; this is
 * kept for every page and read without him (`taxmod/page-times`). Always on; the switch in the developer mode turns it off.
 *
 * ```mermaid
 * flowchart LR
 *   P["admin request: page or action taxmod…"] -->|shutdown| R["record(): ms, statements, memory"]
 *   R --> O["option: ring of the last calls"]
 *   O --> A["ability taxmod/page-times"]
 * ```
 *
 * ⚠️ *Only the page, its tab and the action are kept — no search word, no record id, no user: a log is no place for what
 * somebody looked for.*
 *
 * @see docs/pakete/ladezeit/konzept.md
 */
final class PageTimesLog
{
    /** The ring, not autoloaded: only the request that writes or reads it loads it. */
    public const OPTION = 'taxmod_page_times';

    /** The switch: on unless somebody turned it off. Its row stands with the developer details. */
    public const SWITCH = 'taxmod_dev_page_times';

    /** @var array{b: int, r: int} milliseconds since the request began, by station: `b` WordPress and the plugins are loaded, `r` the page is drawn. */
    private static array $at = ['b' => 0, 'r' => 0];

    /** What this request waited for other servers: milliseconds in all, and when the call now running began. */
    private static float $outside = 0.0;

    private static float $calling = 0.0;

    /** @var array<string, int> statement shape → how often this request sent it */
    private static array $shapes = [];

    /** The details of a heavy call, kept apart: a ring of its own, few, and not autoloaded (D-1644, S0). */
    public const DETAIL_OPTION = 'taxmod_page_times_detail';

    /** So many heavy calls keep their details — each carries some KB, and the whole ring is written again with each. */
    public const DETAIL_KEEP = 30;

    /** From this many milliseconds or statements on a call is heavy and keeps where its time and its memory went. */
    public const HEAVY_MS = 1000;

    public const HEAVY_QUERIES = 200;

    /** So many streamed reads and statement shapes a heavy call keeps, heaviest first. */
    public const DETAIL_TOP = 10;

    public static function register(): void
    {
        // Last at shutdown: the page has gone out (WordPress flushes its buffers at 1), and nothing after this writes to it.
        add_action('shutdown', [self::class, 'record'], PHP_INT_MAX);
        // D-1692: whether an action wrote decides whether it is a booking — the count only sees writes after it starts watching.
        Query::modelWrites();

        // D-1482: where the time went. A call of 58 s with 139 statements and 12 MB said that it was slow and not why.
        add_action('admin_init', static function (): void { self::$at['b'] = self::sinceStart(); }, PHP_INT_MIN);
        add_action('in_admin_footer', static function (): void { self::$at['r'] = self::sinceStart(); }, PHP_INT_MAX);
        add_filter('pre_http_request', static function (mixed $answer): mixed {
            // A call after the answer was handed over (the cron's loopback) kept nobody waiting.
            self::$calling = AnswerBeforeCron::handedOver() === null ? microtime(true) : 0.0;

            return $answer;
        }, PHP_INT_MIN);
        // D-1644, S0: which statements a page sent how often, as their wording without values — the N+1 shows as one shape many times.
        add_filter('query', static function (mixed $sql): mixed {
            if (is_string($sql)) {
                $shape                 = PageTimes::shapeOf($sql);
                self::$shapes[$shape] = (self::$shapes[$shape] ?? 0) + 1;
            }

            return $sql;
        }, PHP_INT_MAX);
        add_action('http_api_debug', static function (): void {
            if (self::$calling > 0.0) {
                self::$outside += (microtime(true) - self::$calling) * 1000;
                self::$calling  = 0.0;
            }
        });
    }

    private static function sinceStart(): int
    {
        return isset($_SERVER['REQUEST_TIME_FLOAT']) ? (int) round((microtime(true) - (float) $_SERVER['REQUEST_TIME_FLOAT']) * 1000) : 0;
    }

    /** One entry for this request if it drew a Taxmod page or answered a Taxmod action; nothing otherwise. */
    public static function record(): void
    {
        // A guard run promises to leave nothing behind and counts what a GET writes: the log stays out of both.
        if (defined('TAXMOD_NO_WRITE') || get_option(self::SWITCH, '1') === '0') {
            return;
        }

        $page = self::subject(is_admin(), wp_unslash($_GET), wp_unslash($_REQUEST));

        if ($page !== null) {
            $switches = self::switches(wp_unslash($_GET) + wp_unslash($_POST));

            self::finishResponse();
            self::write($page, $switches);
        }
    }

    /**
     * Load time 11.12. (profile «Angekommen»: 430 ms of a call were the two writes of the details ring): the person does not wait
     * for the log. The answer is complete here, so the server hands it over and closes the connection before the rings are
     * written; where it cannot (no FastCGI or LiteSpeed), the log is written as before.
     */
    private static function finishResponse(): void
    {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        }
    }

    /** Puts one call of `$page` at the end of the ring, with what this request took up to now. */
    public static function write(string $page, string $switches = ''): void
    {
        $started = isset($_SERVER['REQUEST_TIME_FLOAT']) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime(true);
        $before  = get_option(self::OPTION, []);
        // The person's wait ends where the answer was handed over, not after the cron spawned behind it.
        $ended   = AnswerBeforeCron::handedOver() ?? microtime(true);

        update_option(self::OPTION, PageTimes::with(is_array($before) ? array_values($before) : [], [
            't'  => time(),
            'p'  => $page,
            'ms' => (int) round(($ended - $started) * 1000),
            'q'  => Query::asked(),
            'mb' => (int) round(memory_get_peak_usage(true) / 1048576),
            'o'  => self::opcache() ? 1 : 0,
            'b'  => self::$at['b'],
            'r'  => self::$at['r'],
            'h'  => (int) round(self::$outside),
            // Addendum to D-1482: how long the model's own statements took, and its streamed reads — a slow page is
            // slow in the database or in the program, and the two ask for different cures.
            'd'  => Query::waited()[0],
            's'  => Query::waited()[1],
        ] + ($switches === '' ? [] : ['a' => $switches])), false);

        $ms = (int) round(($ended - $started) * 1000);

        self::countDay($page, $switches, $ms - (int) self::$at['b']);

        if ($ms >= self::HEAVY_MS || Query::asked() >= self::HEAVY_QUERIES) {
            self::writeDetail($page, $ms);
        }
    }

    /**
     * Where a heavy call's time and memory went (D-1644, S0): its streamed reads — reading, node, who asked, reads, rows, ms, KB
     * still held — and its most frequent statement shapes. The summary ring said 626 statements, 128 MB, 2.2 s streamed, and not which.
     */
    private static function writeDetail(string $page, int $ms): void
    {
        $before = get_option(self::DETAIL_OPTION, []);
        $entry  = [
            't'  => time(),
            'p'  => $page,
            'ms' => $ms,
            'q'  => Query::asked(),
            'mb' => (int) round(memory_get_peak_usage(true) / 1048576),
            'x'  => PageTimes::heaviest(Query::streamed(), self::DETAIL_TOP, static fn (array $s): int => $s['ms']),
            'f'  => PageTimes::heaviest(self::$shapes, self::DETAIL_TOP, static fn (int $n): int => $n),
        ];
        $kept   = array_slice([...(is_array($before) ? array_values($before) : []), $entry], -self::DETAIL_KEEP);

        update_option(self::DETAIL_OPTION, $kept, false);
    }

    /** D-1692: the counts per day, page and kind that the targets are judged on — seven days, where the ring holds 200 calls. */
    public const DAYS_OPTION = 'taxmod_page_times_days';

    /** One call into the days' counts, under the kind of {@see PerformanceTargets::kindOf()}; an action that only read is not counted. */
    private static function countDay(string $page, string $switches, int $netMs): void
    {
        $kind = PerformanceTargets::kindOf($page, $switches, Query::modelWrites() > 0);

        if ($kind === null) {
            return;
        }

        $before = get_option(self::DAYS_OPTION, []);

        update_option(self::DAYS_OPTION, PageTimes::withDay(is_array($before) ? $before : [], current_time('Y-m-d'), $page, $kind, $netMs), false);
    }

    /**
     * The pages that break their target of D-1692 over the last seven days — for the cockpit tile «Langsame Seiten (7 Tage)».
     *
     * @return list<array{page: string, kind: string, calls: int, median_ms: int, target_ms: int}>
     */
    public static function slowPages(): array
    {
        $days = get_option(self::DAYS_OPTION, []);

        return PageTimes::slowPages(is_array($days) ? $days : []);
    }

    /** @return list<array<string, mixed>> the heavy calls with their details, oldest first; `mixed`: the shape of {@see self::writeDetail()} */
    public static function details(): array
    {
        $details = get_option(self::DETAIL_OPTION, []);

        return is_array($details) ? array_values($details) : [];
    }

    /**
     * Which switches a call carried — the **names** of its parameters, sorted, and never a value (addendum to D-1482): the
     * same page took 0.9 s and 5 s, and the log could not say which view it was. A name is a word of the program
     * (`taxmod_node`, `s`, `group`); what stood in it — an id, a search word — stays out, and so does a name that is no plain word.
     *
     * @param array<array-key, mixed> $parameters `mixed`: what a request carries is not typed
     */
    public static function switches(array $parameters): string
    {
        $names = array_filter(
            array_map('strval', array_keys($parameters)),
            static fn (string $name): bool => preg_match('/^[a-z_]+$/', $name) === 1 && ! in_array($name, self::NAMED_ALREADY, true)
        );
        sort($names);

        return implode(',', array_slice($names, 0, self::SWITCHES));
    }

    /** What the subject says already, and what every form carries. */
    private const NAMED_ALREADY = ['page', 'tab', 'area', 'action', 'do', '_wpnonce', '_ajax_nonce', '_wp_http_referer'];

    private const SWITCHES = 8;

    /** @return list<array<string, int|string>> oldest first */
    public static function entries(): array
    {
        $entries = get_option(self::OPTION, []);

        return is_array($entries) ? array_values($entries) : [];
    }

    public static function opcache(): bool
    {
        return function_exists('opcache_get_status') && filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * OPcache as the pages themselves had it: the newest kept call, else this request.
     *
     * ⚠️ *Live 22.12.: every page call stored OPcache on, while the ability (a REST request, served by the host with other
     * PHP settings) said off — the environment line spoke of the request that asked, not of the pages it reports on.*
     */
    public static function opcacheOfPages(): bool
    {
        $entries = self::entries();
        $last    = $entries === [] ? null : end($entries);

        return is_array($last) && isset($last['o']) ? (int) $last['o'] === 1 : self::opcache();
    }

    /**
     * The summary per page as a table, slowest first — under the settings, while the developer mode shows the drawing times.
     */
    public static function table(): string
    {
        if (! SettingsScreen::developerShows(DrawingTimes::OPTION)) {
            return '';
        }

        $rows = [];

        foreach (PageTimes::summary(self::entries()) as $page => $took) {
            $rows[] = ['<code>' . esc_html((string) $page) . '</code>', (string) (int) $took['calls'], (string) (int) $took['median_ms'], (string) (int) $took['max_ms'],
                (string) (int) $took['median_queries'], esc_html(ListPage::date((int) $took['last'], true))];
        }

        return Screen::title(__('Page times', 'taxmod'))
            . '<p class="description">' . esc_html(sprintf(
                /* translators: 1: how many calls are kept, 2: on or off */
                __('What the last %1$d calls of Taxmod pages took on the server, slowest page first. OPcache: %2$s.', 'taxmod'),
                count(self::entries()),
                self::opcacheOfPages() ? __('on', 'taxmod') : __('off', 'taxmod')
            )) . '</p>'
            // Stefan 21.12. «gleiche Darstellung = gleicher Baustein»: the shared plain grid.
            . Table::plain([[__('Page', 'taxmod')], [__('Calls', 'taxmod'), \Taxmod\WordPress\Draw\GridMarkup::NUMBER], [__('Middle ms', 'taxmod'), \Taxmod\WordPress\Draw\GridMarkup::NUMBER],
                [__('Longest ms', 'taxmod'), \Taxmod\WordPress\Draw\GridMarkup::NUMBER], [__('Middle queries', 'taxmod'), \Taxmod\WordPress\Draw\GridMarkup::NUMBER], [__('Last call', 'taxmod')]],
                $rows, __('Nothing measured yet.', 'taxmod'), 'taxmod-page-times');
    }

    /**
     * `page`, `page/tab` or `page:area` of an admin page, `action:…` or `action:…:do` of a fragment or a form — only where the
     * name begins with taxmod. The variants come from a fixed list of parameters (`tab`, `area`, `do`) and only as words (D-1482).
     *
     * @param array<array-key, mixed> $get     `mixed`: what a request carries is not typed
     * @param array<array-key, mixed> $request
     */
    public static function subject(bool $admin, array $get, array $request): ?string
    {
        if (! $admin) {
            return null;
        }

        // A word and nothing else: what has a digit in it may be a record id (the contacts carry one in `tab`) and is not kept.
        $word = static function (mixed $value): string {
            $value = is_array($value) ? array_key_first($value) : $value;

            return is_string($value) && preg_match('/^[a-z_-]+$/', $value) === 1 ? $value : '';
        };
        $with = static fn (string $name, string $sign, string $part): string => $part === '' ? $name : $name . $sign . $part;
        $page = is_string($get['page'] ?? null) ? sanitize_key($get['page']) : '';

        if (str_starts_with($page, 'taxmod')) {
            return $with($with($page, '/', $word($get['tab'] ?? '')), ':', $word($get['area'] ?? ''));
        }

        $action = is_string($request['action'] ?? null) ? sanitize_key($request['action']) : '';

        // `do` names what a node form was sent for — as a word, or as the key of the button (`do[<word>]`).
        return str_starts_with($action, 'taxmod') ? $with('action:' . $action, ':', $word($request['do'] ?? '')) : null;
    }
}
