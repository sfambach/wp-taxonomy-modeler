<?php declare(strict_types=1);

namespace Taxmod\WordPress\Scheduling;

use Taxmod\Core\Scheduling\CronClockMode;
use Taxmod\Core\Scheduling\ServerBeats;

/**
 * The clock of the scheduled jobs at the WordPress edge (D-1623): remembers each call of a server cron, takes the
 * pseudo-cron out of the page views under «server only», and warns while that has fallen back.
 *
 * ```mermaid
 * flowchart LR
 *   S["server cron · wp-cron.php"] --> B["boot(): a beat is recorded"]
 *   V["page view"] --> E{"effective mode"}
 *   E -- "server only, beat present" --> X["wp_cron removed"]
 *   E -- otherwise --> W["WordPress pseudo-cron as before"]
 *   E -- "server only, beat missing" --> N["admin notice"]
 * ```
 *
 * @see docs/NewConcept/90-decision-log.md
 */
final class CronClock
{
    public const MODE_OPTION = 'taxmod_cron_clock';
    public const BEATS_OPTION = 'taxmod_cron_server_beats';
    public const FIELD = 'cron_clock';

    public static function boot(): void
    {
        if (self::isServerCall()) {
            self::recordBeat(time());
        }

        if (! self::effective(time())->viewsWakeJobs()) {
            // WordPress hooks wp_cron at init; it then queues _wp_cron at shutdown, or at wp_loaded with ALTERNATE_WP_CRON.
            remove_action('init', 'wp_cron');
            remove_action('shutdown', '_wp_cron');
            remove_action('wp_loaded', '_wp_cron', 20);
        }

        add_action('admin_notices', [self::class, 'showFallback']);
    }

    /**
     * A call of wp-cron.php that WordPress did not spawn itself: WordPress always sends its lock value in
     * `doing_wp_cron`, a server cron sends it empty or not at all, and php-cli has no request.
     *
     * ⚠️ *No capability and no nonce: nothing is acted on for the caller, only the moment of the call is kept.*
     */
    public static function isServerCall(): bool
    {
        if (! wp_doing_cron()) {
            return false;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read for emptiness only, see above
        return PHP_SAPI === 'cli' || ! isset($_GET['doing_wp_cron']) || sanitize_text_field(wp_unslash((string) $_GET['doing_wp_cron'])) === '';
    }

    public static function recordBeat(int $now): void
    {
        $before = self::beats();
        $after = $before->recorded($now);

        if ($after->moments() !== $before->moments()) {
            update_option(self::BEATS_OPTION, $after->moments(), true);
        }
    }

    public static function beats(): ServerBeats
    {
        return ServerBeats::of((array) get_option(self::BEATS_OPTION, []));
    }

    public static function chosen(): CronClockMode
    {
        return CronClockMode::fromStored((string) get_option(self::MODE_OPTION, ''));
    }

    public static function effective(int $now): CronClockMode
    {
        return self::beats()->effective(self::chosen(), $now);
    }

    public static function fallenBack(int $now): bool
    {
        return self::chosen() === CronClockMode::ServerOnly && self::effective($now) !== CronClockMode::ServerOnly;
    }

    /**
     * Stores the choice; «server only» without a measured beat of 5 minutes is refused, the old choice stays.
     *
     * @return string Empty when stored, otherwise the reason it was not.
     */
    public static function save(string $asked): string
    {
        $mode = CronClockMode::tryFrom(sanitize_key($asked));

        if ($mode === null) {
            return '';
        }

        if ($mode === CronClockMode::ServerOnly && ! self::beats()->allowsServerOnly()) {
            return __('«Server cron only» needs a server cron that calls at least every 5 minutes. The clock was not changed.', 'taxmod');
        }

        update_option(self::MODE_OPTION, $mode->value, true);

        return '';
    }

    /** @return array<string, string> */
    public static function labels(): array
    {
        return [
            CronClockMode::WordPress->value          => __('WordPress (page views)', 'taxmod'),
            CronClockMode::ServerAndWordPress->value => __('Server cron + WordPress', 'taxmod'),
            CronClockMode::ServerOnly->value         => __('Server cron only', 'taxmod'),
        ];
    }

    /** The command a server cron runs, for this site. */
    public static function command(): string
    {
        return 'wget -q -O /dev/null "' . site_url('wp-cron.php') . '?doing_wp_cron"';
    }

    /** Last server beat and measured interval, as one plain sentence. */
    public static function state(int $now): string
    {
        $beats = self::beats();
        $last = $beats->last();

        if ($last === null) {
            return __('No server cron has called yet.', 'taxmod');
        }

        $interval = $beats->interval();

        return sprintf(
            /* translators: 1: time since the last call, 2: measured interval or a dash */
            __('Last server beat: %1$s ago · measured interval: %2$s.', 'taxmod'),
            human_time_diff($last, $now),
            $interval === null ? '–' : human_time_diff(0, $interval)
        );
    }

    public static function showFallback(): void
    {
        echo self::fallbackNotice(time()); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in fallbackNotice()
    }

    /** D-1611: the way back is the setting itself, one click away. */
    public static function fallbackNotice(int $now): string
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::CONFIGURE) || ! self::fallenBack($now)) {
            return '';
        }

        return sprintf(
            '<div class="notice notice-warning"><p><strong>%s</strong> %s %s <a class="button" href="%s">%s</a></p></div>',
            esc_html__('Taxonomy Modeller:', 'taxmod'),
            esc_html__('The server cron has missed more than three beats, so WordPress runs the scheduled jobs on page views again.', 'taxmod'),
            esc_html(self::state($now)),
            esc_url(add_query_arg(['page' => 'taxmod-settings'], admin_url('admin.php')) . '#taxmod-cron-clock'),
            esc_html__('Change the clock', 'taxmod')
        );
    }
}
