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

    /** How much of the end of the PHP log is read — enough for the last hours on a quiet site, small enough for one request. */
    private const LOG_TAIL_BYTES = 262144;

    private const MAX_PAGES = 5;

    public function register(): void
    {
        wp_register_ability(self::NAME, [
            'label'               => __('Check that the site still runs', 'taxmod'),
            'description'         => __('One call after an upload: plugins (active ones with version; plugins filters by part of the folder name), fatal errors in the PHP log since minutes ago (default 30; count and the last five lines), and the start page plus up to four paths of this site (e.g. "/?p=15919") fetched fresh with ?nc=<random>: status, ms, broken (status 0 or ≥ 500, or WordPress\' own error text). ok is true when nothing is broken and no fatal error is new. Reads only.', 'taxmod'),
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

        foreach ($this->urls(is_array($input['paths'] ?? null) ? $input['paths'] : []) as $path => $url) {
            $pages[] = ['path' => $path] + $this->fetch($url);
        }

        $broken = array_filter($pages, static fn (array $page): bool => $page['broken'] === true);

        return [
            'ok'      => $fatals['count'] === 0 && $broken === [],
            'plugins' => $this->plugins(trim((string) ($input['plugins'] ?? ''))),
            'fatals'  => $fatals + ['minutes' => $minutes, 'log' => $this->logFile() === '' ? 'none' : 'read'],
            'pages'   => $pages,
        ];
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
    private function fetch(string $url): array
    {
        $start    = microtime(true);
        $response = wp_remote_get($url, ['timeout' => 15, 'redirection' => 3, 'sslverify' => true]);
        $status   = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        $body     = is_wp_error($response) ? '' : (string) wp_remote_retrieve_body($response);

        return ['status' => $status, 'ms' => (int) round((microtime(true) - $start) * 1000), 'broken' => SiteHealthReading::pageBroken($status, $body)];
    }
}
