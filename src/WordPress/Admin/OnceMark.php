<?php declare(strict_types=1);

namespace Taxmod\WordPress\Admin;

use Taxmod\WordPress\Persistence\Query;

/**
 * The one-time mark of a form (D-1434): the first act that carries it uses it up, a second request with the same mark acts no more
 * and goes where the first went.
 *
 * ```mermaid
 * flowchart LR
 *   R["request with mark"] --> C{"claim"}
 *   C -->|new| W["act runs"] --> S["settle: where it went"]
 *   C -->|known| E["no act: the first one's way"]
 *   W -->|failed| F["release: a retry may act"]
 *   W -->|download, nothing written| F
 * ```
 *
 * ⚠️ *His word 2026-11-18 07:53: «wenn man dann zweimal Buttons drückt, dass die Aktion zum Beispiel zweimal Platz anlegt».* The page
 * script puts the mark in each form it sends (`assets/live.js`); a request without one acts as before. Checked once for every admin-post
 * request ({@see self::guard()}), not per handler: the node page has its own. The claim is one `INSERT IGNORE`
 * on the option name, so two requests at the same moment cannot both win. Kept two days, longer than a nonce lives.
 *
 * @see docs/NewConcept/90-decision-log.md D-1434
 */
final class OnceMark
{
    public const FIELD = '_taxmod_once';

    private const PREFIX = 'taxmod_once_';

    private const RUNNING = '';

    /** A key's answer that could not be written as JSON: the call ran, a second one books nothing and says so. */
    private const DONE_UNKEPT = 'done';

    private const KEY_PATTERN = '/^[A-Za-z0-9._:-]{8,128}$/';

    /** How long a second request waits for the first one still running, in tenths of a second — as long as a booking waits for the lock ({@see \Taxmod\WordPress\Persistence\WriteLock::WAIT_SECONDS}). */
    private const WAIT_TENTHS = 100;

    private const KEEP_SECONDS = 2 * DAY_IN_SECONDS;

    /** The mark the request carries; null: none, or not one of ours. */
    public static function ofRequest(): ?string
    {
        $mark = sanitize_text_field(wp_unslash((string) ($_POST[self::FIELD] ?? '')));

        return preg_match('/^[A-Za-z0-9-]{8,64}$/', $mark) === 1 ? $mark : null;
    }

    /** The mark this request used up and has not yet settled. */
    private static ?string $current = null;

    /** {@see Query::writes()} when the mark was claimed — a request that ends on the same count wrote nothing. */
    private static int $writesAtStart = 0;

    /**
     * For every admin-post request (`admin_init`): a mark used before ends the request where the first one went; a new one is
     * claimed and settled where this request goes. One place for every act — the node page, the modules, `ListPage::act` alike.
     */
    public static function guard(): void
    {
        if (($GLOBALS['pagenow'] ?? '') !== 'admin-post.php') {
            return;
        }

        $earlier = self::enter();

        if ($earlier !== null) {
            wp_safe_redirect($earlier !== '' ? $earlier : (wp_get_referer() ?: admin_url()));
            exit;
        }

        if (self::$current !== null) {
            add_filter('wp_redirect', [self::class, 'leave'], PHP_INT_MAX);
            register_shutdown_function([self::class, 'atEnd']);
        }
    }

    /** Null: this request may act (with or without a mark). A string: the mark was used — where the first act went (empty: back). */
    public static function enter(): ?string
    {
        $mark = self::ofRequest();

        if ($mark === null) {
            return null;
        }

        $earlier = self::claim($mark);

        if ($earlier === null) {
            self::$current = $mark;
            // *Counted from here: the mark's own row is written, what follows is the act's.*
            self::$writesAtStart = Query::writes();
        }

        return $earlier;
    }

    /** The act goes somewhere: a second request goes there too. As a `wp_redirect` filter it hands the address on unchanged. */
    public static function leave(string $location): string
    {
        if (self::$current !== null) {
            self::settle(self::$current, $location);
            self::$current = null;
        }

        return $location;
    }

    /** The act failed (`ListPage::fail`): nothing happened, so the same form may try again. */
    public static function giveBack(): void
    {
        if (self::$current !== null) {
            self::release(self::$current);
            self::$current = null;
        }
    }

    /** A request that ended without going anywhere: a crash, a refusal or a download that wrote nothing gives the mark back, a page counts as done. */
    public static function atEnd(): void
    {
        $error = error_get_last();

        // *A refusal (`wp_die`, a stale nonce) answers with an error status: nothing happened either.*
        if (($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) || http_response_code() >= 400) {
            self::giveBack();

            return;
        }

        self::endWith(headers_list());
    }

    /**
     * The request ends on an answer of its own. A download that wrote nothing changes nothing a second one would double, and
     * its page stays standing with the same form and the same mark: given back, so the person may ask for the file again.
     * A download that wrote — an export that notes «exported» — stays once, like a page.
     *
     * @param list<string> $headers the answer's header lines
     */
    private static function endWith(array $headers): void
    {
        if (self::isDownload($headers) && Query::writes() === self::$writesAtStart) {
            self::giveBack();

            return;
        }

        self::leave('');
    }

    /**
     * Whether the answer is a file and not a page: it says so (`Content-Disposition`), or its type is a file's (PDF, bytes, an archive).
     *
     * @param list<string> $headers the answer's header lines
     */
    private static function isDownload(array $headers): bool
    {
        foreach ($headers as $header) {
            if (preg_match('/^content-disposition\s*:/i', $header) === 1
                || preg_match('/^content-type\s*:\s*application\/(pdf|octet-stream|zip)\b/i', $header) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Use the mark up. Null: it was new, the act may run. A string: it was used before — where the first act went (empty: back to
     * its page), after waiting for a first act still running.
     */
    private static function claim(string $mark): ?string
    {
        global $wpdb;

        self::prune();

        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            self::name($mark),
            self::value(self::RUNNING)
        ));

        if ($inserted === 1) {
            return null;
        }

        return self::awaitFirst($mark);
    }

    /**
     * The mark is another request's: where that one went, waiting while it still runs. Empty: back to its page — also when the
     * first act failed and gave its mark back while this request waited, since there is nothing to follow and nothing to wait for.
     */
    private static function awaitFirst(string $mark): string
    {
        for ($i = 0; $i < self::WAIT_TENTHS; $i++) {
            $went = self::wentTo($mark);

            if ($went === null) {
                return '';
            }

            if ($went !== self::RUNNING) {
                return $went === 'back' ? '' : $went;
            }

            usleep(100_000);
        }

        return '';
    }

    /** The act ran: a second request goes where this one went. */
    private static function settle(string $mark, string $to): void
    {
        global $wpdb;

        $wpdb->update($wpdb->options, ['option_value' => self::value($to === '' ? 'back' : $to)], ['option_name' => self::name($mark)]);
    }

    private static function release(string $mark): void
    {
        global $wpdb;

        $wpdb->delete($wpdb->options, ['option_name' => self::name($mark)]);
    }

    /** Null: unknown; empty: still running; else where it went ('back': its page). */
    private static function wentTo(string $mark): ?string
    {
        global $wpdb;

        $value = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::name($mark)));

        return is_string($value) ? (string) substr($value, 11) : null;
    }

    /**
     * The request key of a call without a form (A23): a booking asked for over MCP or through a module's filter carries
     * `request_key`; the first call with it runs `$work`, every later one with the same key — a retry after a broken
     * connection, a second click — gets the first one's answer and books nothing. Kept like a form's mark: the same option
     * table, one `INSERT IGNORE`, two days. A refusal gives the key back, so the same call may try again.
     *
     * ```mermaid
     * flowchart LR
     *   K["call with key"] --> C{"claim"}
     *   C -->|new| W["work"] -->|answer| S["keep the answer"]
     *   W -->|WP_Error / throws| F["release: a retry may act"]
     *   C -->|known| A["the first one's answer"]
     * ```
     *
     * @param string $scope what is asked — an ability's or a filter's name; the same key at another one is another call
     * @param callable(): mixed $work
     * @return mixed `mixed`: the work's own answer, or the first call's, read back from JSON
     */
    public static function answerOnce(string $scope, string $key, callable $work): mixed
    {
        global $wpdb;

        $key = trim($key);

        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            return new \WP_Error('taxmod_request_key_invalid', __('The request key must be 8 to 128 letters, digits, dots, colons, underscores or dashes.', 'taxmod'), ['status' => 400]);
        }

        self::prune();

        $name     = self::answerName($scope, $key);
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $name,
            self::value(self::RUNNING)
        ));

        if ($inserted !== 1) {
            return self::earlierAnswer($name);
        }

        try {
            $answer = $work();
        } catch (\Throwable $e) {
            $wpdb->delete($wpdb->options, ['option_name' => $name]);

            throw $e;
        }

        if ($answer instanceof \WP_Error) {
            $wpdb->delete($wpdb->options, ['option_name' => $name]);

            return $answer;
        }

        $kept = wp_json_encode(['answer' => $answer]);
        $wpdb->update($wpdb->options, ['option_value' => self::value(is_string($kept) ? $kept : self::DONE_UNKEPT)], ['option_name' => $name]);

        return $answer;
    }

    /** The answer of the first call with this key, after waiting while it still runs. */
    private static function earlierAnswer(string $name): mixed
    {
        for ($i = 0; $i < self::WAIT_TENTHS; $i++) {
            $went = self::storedUnder($name);

            if ($went === null) {
                // *The first call was refused and gave the key back while this one waited: nothing was booked, nothing to hand on.*
                return new \WP_Error('taxmod_request_key_released', __('The first call with this request key was refused. Nothing was booked; send it again.', 'taxmod'), ['status' => 409]);
            }

            if ($went !== self::RUNNING) {
                $kept = json_decode($went, true);

                return is_array($kept) && array_key_exists('answer', $kept)
                    ? $kept['answer']
                    : new \WP_Error('taxmod_request_key_used', __('This request key was used already; its answer was not kept. Nothing was booked a second time.', 'taxmod'), ['status' => 409]);
            }

            usleep(100_000);
        }

        return new \WP_Error('taxmod_request_key_running', __('A call with this request key is still running. Nothing was booked a second time; ask again shortly.', 'taxmod'), ['status' => 409]);
    }

    /** Null: unknown; empty: still running; else what was kept. */
    private static function storedUnder(string $name): ?string
    {
        global $wpdb;

        $value = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name));

        return is_string($value) ? (string) substr($value, 11) : null;
    }

    /** A key belongs to the person who sent it and to what was asked. */
    private static function answerName(string $scope, string $key): string
    {
        return self::PREFIX . md5('answer|' . get_current_user_id() . '|' . $scope . '|' . $key);
    }

    /** A mark belongs to the person who sent it. */
    private static function name(string $mark): string
    {
        return self::PREFIX . md5(get_current_user_id() . '|' . $mark);
    }

    /** Ten digits of time, a bar, then where the act went — so old marks can be dropped by comparing the text. */
    private static function value(string $to): string
    {
        return sprintf('%010d|%s', time(), $to);
    }

    /** One request in twenty drops the marks older than two days (no query per act). */
    private static function prune(): void
    {
        global $wpdb;

        if (wp_rand(1, 20) !== 1) {
            return;
        }

        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %s",
            $wpdb->esc_like(self::PREFIX) . '%',
            sprintf('%010d|', time() - self::KEEP_SECONDS)
        ));
    }
}
