<?php declare(strict_types=1);

namespace Taxmod\WordPress\Persistence;

use Taxmod\Core\Service\DailyBackupRetention;
use Taxmod\WordPress\Rights;

/**
 * Hands the newest nightly copy (D-1407) to the test system as it lies on disk: described by the ability
 * `taxmod/backup-latest`, fetched through one REST route with an application password (D-1657).
 *
 * ```mermaid
 * flowchart LR
 *   S["setup.sh (Testsystem)"] -->|"Ability: Name, Zeit, Größe, sha256, Warnung"| A["describe()"]
 *   S -->|"GET …/backup-latest/download"| R["stream()"] --> F["uploads/taxmod-backups/taeglich-….zip"]
 *   P["backup pull (Earth)"] -->|"POST …/backup-latest/received"| N["received(): pickup note"] --> D["describe() · Backup page"]
 * ```
 *
 * The pickup note says when a copy last left the server and whether its sha256 matched (3-2-1, extends D-1657); a copy that
 * never leaves the server is lost with it.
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

    public const RECEIVED_ROUTE = '/backup-latest/received';

    /** Kept on the site when a copy is restored: an old copy must not bring back an old pickup ({@see Backup}). */
    public const PICKUP_OPTION = 'taxmod_backup_pickup';

    /** Places a copy may be named at, in the order of the 3-2-1 rule. */
    private const PLACES = ['strato', 'local', 'second'];

    private const CHUNK = 1048576;

    private const PICKUP_WARN_AFTER = 36 * HOUR_IN_SECONDS;

    public static function boot(): void
    {
        add_action('rest_api_init', static fn () => register_rest_route(self::ROUTES, self::ROUTE, [
            'methods'             => 'GET',
            'callback'            => self::stream(...),
            'permission_callback' => self::allowedToDownload(...),
            'args'                => ['strict' => ['type' => 'boolean', 'default' => false]],
        ]));
        add_action('rest_api_init', static fn () => register_rest_route(self::ROUTES, self::RECEIVED_ROUTE, [
            'methods'             => 'POST',
            'callback'            => self::received(...),
            'permission_callback' => self::allowedToDownload(...),
            'args'                => [
                'file'   => ['type' => 'string', 'required' => true],
                'sha256' => ['type' => 'string', 'required' => true],
                'copies' => ['type' => 'array', 'items' => ['type' => 'string'], 'default' => []],
                'agent'  => ['type' => 'string', 'default' => ''],
            ],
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
     * @return array{file: string, at: string, size: int, sha256: string, stale: bool, warning: string|null, download: string, last_pickup: array{at: string, file: string, matches: bool, copies: list<string>, agent: string}|null}|\WP_Error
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
            'download'    => rest_url(self::ROUTES . self::ROUTE),
            'last_pickup' => self::lastPickup(),
        ];
    }

    /**
     * The pickup note of the copy that just left: the file must be one of the nightly copies on disk, its sha256 is
     * compared here, and only the note is written — no table, no copy.
     */
    public static function received(\WP_REST_Request $request): array|\WP_Error
    {
        $file = sanitize_file_name((string) $request->get_param('file'));
        $sha  = strtolower(sanitize_text_field((string) $request->get_param('sha256')));

        if (! str_starts_with($file, DailyBackupRetention::PREFIX) || ! str_ends_with($file, '.zip') || preg_match('/^[0-9a-f]{64}$/', $sha) !== 1) {
            return new \WP_Error('taxmod_pickup_invalid', __('The pickup names no nightly backup or no sha256.', 'taxmod'), ['status' => 400]);
        }

        $uploads = wp_upload_dir();
        $path    = trailingslashit($uploads['basedir']) . Backup::SAFETY_DIR . '/' . $file;

        if (! is_readable($path)) {
            return new \WP_Error('taxmod_no_backup', __('This nightly backup is no longer on the server.', 'taxmod'), ['status' => 404]);
        }

        $copies = array_values(array_intersect(self::PLACES, array_map('sanitize_key', (array) $request->get_param('copies'))));
        $note   = [
            'at'      => gmdate('c'),
            'file'    => $file,
            'matches' => hash_equals((string) hash_file('sha256', $path), $sha),
            'copies'  => $copies,
            'agent'   => mb_substr(sanitize_text_field((string) $request->get_param('agent')), 0, 80),
        ];

        update_option(self::PICKUP_OPTION, $note, false);

        return $note;
    }

    /** @return array{at: string, file: string, matches: bool, copies: list<string>, agent: string}|null */
    public static function lastPickup(): ?array
    {
        $note = get_option(self::PICKUP_OPTION, null);

        return is_array($note) && isset($note['at'], $note['file']) ? [
            'at'      => (string) $note['at'],
            'file'    => (string) $note['file'],
            'matches' => (bool) ($note['matches'] ?? false),
            'copies'  => array_values(array_map('strval', (array) ($note['copies'] ?? []))),
            'agent'   => (string) ($note['agent'] ?? ''),
        ] : null;
    }

    /** Shown on the Backup page: when a copy last left the server, or a warning that none did for 36 hours. */
    public static function pickupLine(): string
    {
        $note = self::lastPickup();

        if ($note === null) {
            return __('No nightly backup has been picked up from this server yet. A copy that never leaves the server is lost with it.', 'taxmod');
        }

        $line = sprintf(
            /* translators: 1: date and time, 2: file name, 3: places of the copies */
            __('Last external pickup: %1$s, %2$s, copies: %3$s.', 'taxmod'),
            (string) wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) strtotime($note['at'])),
            $note['file'],
            implode(', ', $note['copies'])
        );

        if (! $note['matches']) {
            $line .= ' ' . __('The sha256 did not match.', 'taxmod');
        }

        return time() - strtotime($note['at']) > self::PICKUP_WARN_AFTER
            ? $line . ' ' . __('Older than 36 hours: check the backup pull at home.', 'taxmod')
            : $line;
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
