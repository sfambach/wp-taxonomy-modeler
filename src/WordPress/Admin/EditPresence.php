<?php declare(strict_types=1);

namespace Taxmod\WordPress\Admin;

use Taxmod\WordPress\Rights;

/**
 * The courtesy warning of D-089 for records (A22): «also editing: X» over a record's form while somebody else has it open — advisory,
 * never a lock. Each open form holds a lease that the WordPress Heartbeat renews; a closed laptop lets it run out.
 *
 * ```mermaid
 * flowchart LR
 *   F["form drawn"] -->|touch| L[("lease per record: user → time")]
 *   H["heartbeat every ~60 s"] -->|touch + ask| L
 *   L -->|others younger than the lease| N["notice «also editing»"]
 * ```
 *
 * ⚠️ *Nothing is refused here: a save over somebody else's is caught by the record's version (D-1148), not by this notice. The
 * lease lives in a transient per record — two people touching it at the same moment may lose one stamp for one beat, which an
 * advisory notice can afford.*
 *
 * @see docs/NewConcept/90-decision-log.md D-089
 */
final class EditPresence
{
    public const SCRIPT = 'taxmod-presence';

    /** What the heartbeat carries both ways: the records the page has open, and the notice text for each. */
    public const KEY = 'taxmod_editing';

    private const PREFIX = 'taxmod_editing_';

    /** Longer than two heartbeats (60 s in the admin), so one late beat does not drop a person who is still there. */
    private const LEASE_SECONDS = 150;

    /** Wired once at boot: the heartbeat answer and the script. */
    public static function wire(string $pluginFile): void
    {
        add_filter('heartbeat_received', [self::class, 'heartbeat'], 10, 2);
        add_action('admin_enqueue_scripts', static function () use ($pluginFile): void {
            wp_register_script(self::SCRIPT, plugins_url('assets/presence.js', $pluginFile), ['heartbeat'], (string) (@filemtime(dirname($pluginFile) . '/assets/presence.js') ?: '1'), true);
        });
    }

    /**
     * The notice over a record's form; it holds this person's lease from now on. Empty for a record not to be written. Hidden
     * while nobody else is there — the heartbeat shows it when somebody comes.
     */
    public static function notice(int $record): string
    {
        if ($record <= 0 || ! current_user_can(Rights::WRITE_DATA)) {
            return '';
        }

        self::touch($record);
        wp_enqueue_script(self::SCRIPT);
        $text = self::text(self::others($record));

        return '<div class="notice notice-warning inline taxmod-presence" role="status" data-taxmod-presence="' . esc_attr((string) $record) . '"'
            . ($text === '' ? ' hidden' : '') . '><p>' . esc_html($text) . '</p></div>';
    }

    /**
     * The heartbeat: renews this person's lease on each record the page names and answers who else is there.
     *
     * @param array<string, mixed> $response
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function heartbeat(array $response, array $data): array
    {
        if (! is_array($data[self::KEY] ?? null) || ! current_user_can(Rights::WRITE_DATA)) {
            return $response;
        }

        $answer = [];

        foreach (array_slice(array_values(array_unique(array_filter(array_map('absint', $data[self::KEY])))), 0, 20) as $record) {
            self::touch($record);
            $answer[(string) $record] = self::text(self::others($record));
        }

        $response[self::KEY] = $answer;

        return $response;
    }

    /** This person is at this record now. */
    public static function touch(int $record): void
    {
        $leases = self::leases($record);
        $leases[get_current_user_id()] = time();

        set_transient(self::PREFIX . $record, $leases, self::LEASE_SECONDS);
    }

    /**
     * The names of the others whose lease still runs.
     *
     * @return list<string>
     */
    public static function others(int $record): array
    {
        $names = [];

        foreach (self::leases($record) as $user => $at) {
            if ($user === get_current_user_id()) {
                continue;
            }

            $person  = get_userdata($user);
            $names[] = $person instanceof \WP_User ? $person->display_name : '#' . $user;
        }

        return $names;
    }

    /** @param list<string> $names */
    private static function text(array $names): string
    {
        /* translators: %s: the names of the others who have the record open, separated by commas. */
        return $names === [] ? '' : sprintf(__('Also editing this record right now: %s. Your save is checked against theirs.', 'taxmod'), implode(', ', $names));
    }

    /** @return array<int, int> user → when the lease was last renewed; run-out leases left out */
    private static function leases(int $record): array
    {
        $stored = get_transient(self::PREFIX . $record);
        $leases = [];

        foreach (is_array($stored) ? $stored : [] as $user => $at) {
            if ((int) $user > 0 && is_int($at) && $at > time() - self::LEASE_SECONDS) {
                $leases[(int) $user] = $at;
            }
        }

        return $leases;
    }
}
