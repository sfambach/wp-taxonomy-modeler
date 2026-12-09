<?php declare(strict_types=1);

namespace Taxmod\WordPress\Persistence;

use Taxmod\Core\Exception\CannotUndoAct;
use Taxmod\Core\Repository\Changelog;

/**
 * Settings kept as WordPress options enter the changelog with before and after, from one place for the modeller and every module
 * ([D-1698](../../../docs/NewConcept/90-decision-log.md), gap-B S3) — and an act of them can be taken back like any other (D-1410, D-1611).
 *
 * ```mermaid
 * flowchart LR
 *   S["settings form posts (admin-post / options.php)"] --> O["update_option of a taxmod option"]
 *   O --> J["one row per option, owner_kind «option», one act per request"]
 *   J --> U["undo_act: the old value back, as a new act"]
 * ```
 *
 * ⚠️ **Listening at the options, not at the 130 places that write them.** *Every module saves its settings through `update_option`;
 * WordPress says each change with `updated_option`, `added_option` and `delete_option`. The journal hears them only while a person
 * posts a form — the same options written by a cron job or a page view are state, not a setting someone chose.*
 *
 * ⚠️ *A secret (password, token, key) is never written into the history: the row says that it changed and hides the value, and its
 * undo is refused with that reason rather than restoring half a setting.*
 *
 * ⚠️ *The owner of an option row is the CRC32 of the option's name, so «was it changed since?» is the same indexed question as for a
 * node; the name itself stands in the state.*
 *
 * @see docs/NewConcept/90-decision-log.md D-1410
 */
final class SettingsJournal
{
    public const KIND = 'option';

    public const VERB = 'setting changed';

    /** `apply_filters(PREFIXES_FILTER, [...])`: option name prefixes whose changes are settings. */
    public const PREFIXES_FILTER = 'taxmod_settings_journal_prefixes';

    /** `apply_filters(SKIP_FILTER, [...])`: option names under those prefixes that are state, not settings. */
    public const SKIP_FILTER = 'taxmod_settings_journal_skip';

    private const PREFIXES = ['taxmod_', 'taxmail_', 'taxebay_', 'taxship_'];

    private const SECRET = '/pass|secret|token|key|credential|auth|cookie|session/i';

    private const FORM_PAGES = ['admin-post.php', 'options.php'];

    /** @var (\Closure(): Changelog)|null */
    private static ?\Closure $changelog = null;

    private static bool $watching = false;

    private static bool $suspended = false;

    private static ?int $act = null;

    /** @param \Closure(): Changelog $changelog */
    public static function boot(\Closure $changelog): void
    {
        self::$changelog = $changelog;

        // *`mixed`: an option holds whatever its owner stored.*
        add_action('updated_option', static function (string $name, mixed $old, mixed $new): void {
            self::heard($name, ['value' => $old], ['value' => $new]);
        }, 10, 3);
        add_action('added_option', static function (string $name, mixed $value): void {
            self::heard($name, ['absent' => true], ['value' => $value]);
        }, 10, 2);
        add_action('delete_option', static function (string $name): void {
            $old = get_option($name, null);

            if ($old !== null) {
                self::heard($name, ['value' => $old], ['absent' => true]);
            }
        }, 10, 1);
    }

    /**
     * Journal the settings `$work` writes although no form is being posted — a settings ability, a check.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function watching(callable $work): mixed
    {
        $before         = self::$watching;
        self::$watching = true;

        try {
            return $work();
        } finally {
            self::$watching = $before;
            self::$act      = $before ? self::$act : null;
        }
    }

    /**
     * The options the act changed, each with its value before the act; later acts on the same option go into `$later`.
     *
     * @param list<int> $later
     * @return list<array{option: string, owner: int, before: string, after: string}>
     * @throws CannotUndoAct when a changed value is secret and was not recorded
     */
    public static function plan(int $act, array &$later): array
    {
        global $wpdb;

        $journal = Schema::table('changelog');
        $plan    = [];

        foreach (Query::rows('Einstellungen des Akts lesen', $wpdb->prepare(
            "SELECT id, owner_id, before_state, after_state FROM {$journal} WHERE change_group_id = %d AND owner_kind = %s ORDER BY id ASC",
            $act,
            self::KIND
        )) as $row) {
            $owner = (int) $row['owner_id'];

            if (! isset($plan[$owner])) {
                $plan[$owner] = ['owner' => $owner, 'before' => (string) $row['before_state'], 'from' => (int) $row['id']];
            }

            $plan[$owner]['after'] = (string) $row['after_state'];
        }

        foreach ($plan as $owner => $entry) {
            $state = self::read($entry['before']);

            if (! empty($state['hidden'])) {
                throw CannotUndoAct::hiddenSetting($act, (string) ($state['option'] ?? ''));
            }

            $plan[$owner]['option'] = (string) ($state['option'] ?? '');

            foreach (Query::column('spätere Einstellungsänderungen suchen', $wpdb->prepare(
                "SELECT change_group_id FROM {$journal} WHERE owner_id = %d AND owner_kind = %s AND id > %d AND change_group_id <> %d",
                $owner,
                self::KIND,
                $entry['from'],
                $act
            )) as $other) {
                $later[] = (int) $other;
            }
        }

        return array_values(array_map(static function (array $entry): array {
            unset($entry['from']);

            return $entry;
        }, array_filter($plan, static fn (array $entry): bool => $entry['option'] !== '')));
    }

    /**
     * Put each option back as it stood before the act, and write that into the running act, reversed, so its undo finds it again.
     *
     * @param list<array{option: string, owner: int, before: string, after: string}> $plan
     */
    public static function restore(array $plan, Changelog $changelog): int
    {
        self::$suspended = true;

        try {
            foreach ($plan as $entry) {
                $state = self::read($entry['before']);

                ! empty($state['absent']) ? delete_option($entry['option']) : update_option($entry['option'], $state['value'] ?? null);
                $changelog->record($entry['owner'], self::KIND, self::VERB, $entry['after'], $entry['before'], null);
            }
        } finally {
            self::$suspended = false;
        }

        return count($plan);
    }

    /** The option a row names, for a reader of the changelog. */
    public static function optionOf(?string $state): string
    {
        return (string) (self::read($state)['option'] ?? '');
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private static function heard(string $name, array $before, array $after): void
    {
        if (self::$suspended || self::$changelog === null || ! self::isSetting($name) || ! self::listening()) {
            return;
        }

        $secret = preg_match(self::SECRET, $name) === 1 || self::holdsSecret($before['value'] ?? null) || self::holdsSecret($after['value'] ?? null);

        if ($secret) {
            $before = isset($before['absent']) ? $before : ['hidden' => true];
            $after  = isset($after['absent']) ? $after : ['hidden' => true];
        }

        $changelog = (self::$changelog)();
        $group     = $changelog->currentAct() ?? self::$act;
        $written   = $changelog->record(
            (int) crc32($name),
            self::KIND,
            self::VERB,
            (string) wp_json_encode(['option' => $name] + $before),
            (string) wp_json_encode(['option' => $name] + $after),
            null,
            $group
        );

        self::$act ??= $written;
    }

    private static function listening(): bool
    {
        if (self::$watching) {
            return true;
        }

        return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
            && in_array($GLOBALS['pagenow'] ?? '', self::FORM_PAGES, true)
            && get_current_user_id() > 0;
    }

    private static function isSetting(string $name): bool
    {
        // D-1692 (Earth profile 09.12.): the tile generation, the block stamps and the page times are state the request keeps,
        // not settings — 7 chronicle rows on one save of an order head.
        $skip = apply_filters(self::SKIP_FILTER, [
            Schema::VERSION_OPTION,
            TileCounts::GENERATION,
            BlockStamps::OPTION,
            \Taxmod\WordPress\Admin\PageTimesLog::OPTION,
            \Taxmod\WordPress\Admin\PageTimesLog::DETAIL_OPTION,
            \Taxmod\WordPress\Admin\PageTimesLog::DAYS_OPTION,
        ]);

        if (is_array($skip) && in_array($name, $skip, true)) {
            return false;
        }

        $prefixes = apply_filters(self::PREFIXES_FILTER, self::PREFIXES);

        foreach (is_array($prefixes) ? $prefixes : [] as $prefix) {
            if (is_string($prefix) && $prefix !== '' && str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** *`mixed`: a nested option value of any shape.* */
    private static function holdsSecret(mixed $value): bool
    {
        if (! is_array($value) && ! is_object($value)) {
            return false;
        }

        foreach ((array) $value as $key => $inner) {
            if ((is_string($key) && preg_match(self::SECRET, $key) === 1) || self::holdsSecret($inner)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private static function read(?string $state): array
    {
        $decoded = $state === null ? null : json_decode($state, true);

        return is_array($decoded) ? $decoded : [];
    }
}
