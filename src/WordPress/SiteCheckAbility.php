<?php declare(strict_types=1);

namespace Taxmod\WordPress;

use Taxmod\Core\Service\SiteHealthReading;

/**
 * Ability `taxmod/site-check`: after an upload, in one call, whether the site still runs — versions, new fatal errors, pages.
 *
 * ⚠️ **Same host only.** *The pages fetched are the start page and paths of this site; a full address of another host is
 * refused, so the ability cannot be used to reach out.*
 *
 * @see src/Core/Service/SiteHealthReading.php
 */
final class SiteCheckAbility
{
    public const NAME = 'taxmod/site-check';

    /** Seconds one page may take, and all pages together — below the host's limit of about 60 s per request. */
    private const PAGE_TIMEOUT = 8.0;

    private const PAGES_BUDGET = 35.0;

    /** A log not written for this many days is not trusted to catch a fatal error. */
    private const LOG_STALE_DAYS = 7;

    /** How much of the end of the PHP log is read — enough for the last hours on a quiet site, small enough for one request. */
    private const LOG_TAIL_BYTES = 262144;

    private const MAX_PAGES = 5;

    public function register(): void
    {
        wp_register_ability(self::NAME, [
            'label'               => __('Check that the site still runs', 'taxmod'),
            'description'         => __('One call after an upload: plugins (active ones with version; plugins filters by part of the folder name), fatal errors in the PHP log since minutes ago (default 30; count and the last five lines), and the start page plus up to four paths of this site (e.g. "/?p=15919") fetched fresh with ?nc=<random>: status, ms, broken (status 0 or ≥ 500, or WordPress\' own error text); each page at most 8 s, all together 35 s, the rest in not_run. fatals.log: read, stale (log not written for 7 days, with file and last_written) or none. ok is true only when nothing is broken, every page ran, no fatal error is new and the log is read. Reads only.', 'taxmod'),
            'category'            => ModelAbilities::CATEGORY,
            'input_schema'        => [
                'type'       => 'object',
                'properties' => [
                    'plugins' => ['type' => 'string', 'description' => __('Only plugins whose folder contains this text, e.g. "tax".', 'taxmod')],
                    'minutes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1440, 'default' => 30],
                    'paths'   => ['type' => 'array', 'maxItems' => self::MAX_PAGES - 1, 'items' => ['type' => 'string']],
                ],
                'additionalProperties' => false,
            ],
            'execute_callback'    => fn (mixed $input = null): array => $this->check(is_array($input) ? $input : []),
            'permission_callback' => static fn (mixed $input = null): bool => current_user_can(Rights::CONFIGURE),
            'meta'                => ['show_in_rest' => true, 'public' => true, 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function check(array $input): array
    {
        $minutes = max(1, min(1440, (int) ($input['minutes'] ?? 30)));
        $fatals  = SiteHealthReading::fatalsSince($this->logTail(), time() - 60 * $minutes);
        $pages   = [];

        $notRun  = [];
        // Prüftor 02.01.2027: the connector's host ends a request after about 60 s; five pages at 15 s each could pass it.
        $until   = microtime(true) + self::PAGES_BUDGET;

        foreach ($this->urls(is_array($input['paths'] ?? null) ? $input['paths'] : []) as $path => $url) {
            $left = $until - microtime(true);

            if ($left < 1) {
                $notRun[] = $path;
                continue;
            }

            $pages[] = ['path' => $path] + $this->fetch($url, min(self::PAGE_TIMEOUT, $left));
        }

        $broken = array_filter($pages, static fn (array $page): bool => $page['broken'] === true);

        $log = $this->logState();

        // A log nobody writes to finds no fatal, so ok says nothing then: it needs a log written in the last LOG_STALE_DAYS days.
        return [
            'ok'      => $fatals['count'] === 0 && $broken === [] && $notRun === [] && $log['log'] === 'read',
            'plugins' => $this->plugins(trim((string) ($input['plugins'] ?? ''))),
            'fatals'  => $fatals + ['minutes' => $minutes] + $log,
            'pages'   => $pages,
        ] + ($notRun === [] ? [] : ['not_run' => $notRun]);
    }

    /** @return array<string, string> folder → version, active plugins only */
    private function plugins(string $part): array
    {
        if (! function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $active = array_flip((array) get_option('active_plugins', []));
        $out    = [];

        foreach (get_plugins() as $file => $header) {
            $folder = dirname((string) $file) === '.' ? (string) $file : dirname((string) $file);

            if (isset($active[$file]) && ($part === '' || stripos($folder, $part) !== false)) {
                $out[$folder] = (string) ($header['Version'] ?? '');
            }
        }

        ksort($out);

        return $out;
    }

    private function logFile(): string
    {
        $file = defined('WP_DEBUG_LOG') && is_string(WP_DEBUG_LOG) ? WP_DEBUG_LOG : (string) ini_get('error_log');

        if ($file === '' && defined('WP_DEBUG_LOG') && WP_DEBUG_LOG === true) {
            $file = WP_CONTENT_DIR . '/debug.log';
        }

        return $file !== '' && is_readable($file) ? $file : '';
    }

    /** @return array{log: string, file?: string, last_written?: string} log: read, stale (not written for LOG_STALE_DAYS days) or none */
    private function logState(): array
    {
        $file = $this->logFile();

        if ($file === '') {
            return ['log' => 'none'];
        }

        $written = (int) filemtime($file);

        return [
            'log'          => SiteHealthReading::logState($written, time(), self::LOG_STALE_DAYS),
            'file'         => basename($file),
            'last_written' => gmdate('Y-m-d H:i', $written) . ' UTC',
        ];
    }

    private function logTail(): string
    {
        $file = $this->logFile();
        $size = $file === '' ? 0 : (int) filesize($file);

        if ($size === 0) {
            return '';
        }

        $handle = fopen($file, 'rb');

        if ($handle === false) {
            return '';
        }

        fseek($handle, max(0, $size - self::LOG_TAIL_BYTES));
        $tail = (string) stream_get_contents($handle);
        fclose($handle);

        return $tail;
    }

    /**
     * The start page and the asked paths of this site, each made fresh past the page cache.
     *
     * @param list<mixed> $paths
     * @return array<string, string> path → URL
     */
    private function urls(array $paths): array
    {
        $urls = ['/' => home_url('/')];

        foreach (array_slice($paths, 0, self::MAX_PAGES - 1) as $path) {
            $path = trim((string) $path);

            if ($path !== '' && str_starts_with($path, '/') && ! str_starts_with($path, '//')) {
                $urls[$path] = home_url($path);
            }
        }

        return array_map(static fn (string $url): string => add_query_arg('nc', wp_generate_password(8, false), $url), $urls);
    }

    /** @return array{status: int, ms: int, broken: bool} */
    private function fetch(string $url, float $timeout): array
    {
        $start    = microtime(true);
        $response = wp_remote_get($url, ['timeout' => $timeout, 'redirection' => 3, 'sslverify' => true]);
        $status   = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        $body     = is_wp_error($response) ? '' : (string) wp_remote_retrieve_body($response);

        return ['status' => $status, 'ms' => (int) round((microtime(true) - $start) * 1000), 'broken' => SiteHealthReading::pageBroken($status, $body)];
    }
}
