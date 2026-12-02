<?php declare(strict_types=1);

namespace Taxmod\WordPress\Persistence;

use Taxmod\WordPress\Rights;

/**
 * Hands the newest nightly copy (D-1407) to the test system as it lies on disk: described by the ability
 * `taxmod/backup-latest`, fetched through one REST route with an application password (D-1657).
 *
 * ```mermaid
 * flowchart LR
 *   S["setup.sh (Testsystem)"] -->|"Ability: Name, Zeit, Größe, sha256, Warnung"| A["describe()"]
 *   S -->|"GET …/backup-latest/download"| R["stream()"] --> F["uploads/taxmod-backups/taeglich-….zip"]
 * ```
 *
 * ⚠️ *It makes no copy and reads no table: a copy on demand took half a minute on the live site (D-1406), the night has
 * made one already.*
 *
 * @see docs/NewConcept/90-decision-log.md
 */
final class LatestNightlyCopy
{
    public const ROUTES = 'taxmod/v1';

    public const ROUTE = '/backup-latest/download';

    private const CHUNK = 1048576;

    public static function boot(): void
    {
        add_action('rest_api_init', static fn () => register_rest_route(self::ROUTES, self::ROUTE, [
            'methods'             => 'GET',
            'callback'            => self::stream(...),
            'permission_callback' => self::allowedToDownload(...),
            'args'                => ['strict' => ['type' => 'boolean', 'default' => false]],
        ]));
    }

    /** Only an administrator: the copy holds the whole model, contacts included (sealed or not). */
    public static function allowed(mixed $input = null): bool
    {
        return is_user_logged_in() && Rights::isAdministrator(wp_get_current_user());
    }

    /** The route asks for an application password on top: the file is fetched by a script, never by a browser session (D-1657). */
    public static function allowedToDownload(\WP_REST_Request $request): bool
    {
        return self::allowed() && rest_get_authenticated_app_password() !== null;
    }

    /**
     * @return array{file: string, at: string, size: int, sha256: string, stale: bool, warning: string|null, download: string}|\WP_Error
     */
    public static function describe(bool $strict = false): array|\WP_Error
    {
        $latest = DailyBackup::latest();

        if ($latest === null || ! is_readable($latest['file'])) {
            return new \WP_Error('taxmod_no_backup', (string) DailyBackup::warning(null), ['status' => 404]);
        }

        $stale = DailyBackup::isStale($latest);

        if ($strict && $stale) {
            return new \WP_Error('taxmod_backup_stale', (string) DailyBackup::warning($latest), ['status' => 409, 'at' => $latest['at']]);
        }

        return [
            'file'     => wp_basename($latest['file']),
            'at'       => $latest['at'],
            'size'     => (int) filesize($latest['file']),
            'sha256'   => (string) hash_file('sha256', $latest['file']),
            'stale'    => $stale,
            'warning'  => DailyBackup::warning($latest),
            'download' => rest_url(self::ROUTES . self::ROUTE),
        ];
    }

    /**
     * Streams the file and ends the request; WordPress' REST server would otherwise JSON-encode the answer.
     */
    public static function stream(\WP_REST_Request $request): \WP_Error
    {
        $latest = DailyBackup::latest();

        if ($latest === null || ! is_readable($latest['file'])) {
            return new \WP_Error('taxmod_no_backup', (string) DailyBackup::warning(null), ['status' => 404]);
        }

        $stale = DailyBackup::isStale($latest);

        if ((bool) $request->get_param('strict') && $stale) {
            return new \WP_Error('taxmod_backup_stale', (string) DailyBackup::warning($latest), ['status' => 409, 'at' => $latest['at']]);
        }

        $handle = fopen($latest['file'], 'rb');

        if ($handle === false) {
            return new \WP_Error('taxmod_no_backup', __('The nightly backup cannot be read.', 'taxmod'), ['status' => 500]);
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        nocache_headers();
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . wp_basename($latest['file']) . '"');
        header('Content-Length: ' . (string) filesize($latest['file']));
        header('X-Taxmod-Backup-At: ' . $latest['at']);
        header('X-Taxmod-Backup-Stale: ' . ($stale ? '1' : '0'));

        // A file of tens of megabytes is passed through in pieces, never held in memory as a whole (CD-8: the API forces output).
        while (! feof($handle)) {
            echo (string) fread($handle, self::CHUNK); // phpcs:ignore WordPress.Security.EscapeOutput -- binary file
            flush();
        }

        fclose($handle);

        exit;
    }
}
