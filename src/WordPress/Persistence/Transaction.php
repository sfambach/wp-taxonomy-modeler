<?php declare(strict_types=1);

namespace Taxmod\WordPress\Persistence;

/**
 * One act written whole or not at all — the one place that opens, commits and rolls back a transaction (D-1186).
 *
 * ⚠️ *Under the guards' clamp a transaction is already open, and a second `START TRANSACTION` would commit it silently
 * (`scripts/dev/lib/no-write.php`). Hence the savepoint, and the own transaction only where none stands.* The ability
 * `taxmod/apply` and the record save of the model screen had each written this by hand. Since D-1419 it nests: a module's
 * {@see \Taxmod\WordPress\ModelDoor::inAct()} holds several `write-data` calls, each with its own inner savepoint.
 *
 * ```mermaid
 * flowchart LR
 *   S["START (own only)"] --> P[SAVEPOINT] --> A[act]
 *   A -->|ok| R["RELEASE · COMMIT"]
 *   A -->|throws| B["ROLLBACK TO · ROLLBACK"]
 * ```
 *
 * ⚠️ *Two leaks closed (08.12.2026: a dry run of taxmod/apply left two positions at revision 43770 after a refusal and a
 * 60-s timeout). **Inside an act no statement may close the transaction** — DDL, `COMMIT`, a second `START TRANSACTION`,
 * `LOCK TABLES`, `SET autocommit = 1` would confirm everything so far, and the rollback after it takes back only the rest:
 * refused by name, so the act fails whole instead of standing in part. **An act cut off by the time limit, `exit` or a fatal
 * error is rolled back first thing at shutdown** — `finally` does not run then, and the shutdown hooks of WordPress and other
 * plugins (an option written, a table created on first use) would otherwise run inside the open transaction or commit it.*
 *
 * @see docs/gestaltung-und-architektur.md R1
 */
final class Transaction
{
    /** How many are open in this request: only the outermost starts and commits; an inner one is a savepoint of its own (D-1419). */
    private static int $depth = 0;

    /** Whether the outermost act started the transaction itself — only then does a cut-off act roll it back at shutdown. */
    private static bool $ownOpen = false;

    /** The guard and the shutdown rollback are hooked once per request. */
    private static bool $hooked = false;

    /** What closes a transaction in MySQL/MariaDB without being asked (implicit commit); temporary tables close nothing. */
    private const CLOSES = '/^\s*(?:CREATE\s+(?!TEMPORARY\b)|ALTER\s|DROP\s+(?!TEMPORARY\b)|RENAME\s|TRUNCATE\s|COMMIT\b|BEGIN\b|ROLLBACK\b(?!\s+(?:WORK\s+)?TO\b)|START\s+TRANSACTION\b|LOCK\s+TABLES?\b|UNLOCK\s+TABLES?\b|SET\s+(?:SESSION\s+|@@)?autocommit\s*=\s*(?:1|ON)\b)/i';

    /** Whether an act is open in this request. */
    public static function open(): bool
    {
        return self::$depth > 0;
    }

    /**
     * @template T
     * @param callable(): T $act
     * @return T
     */
    public static function whole(string $savepoint, callable $act): mixed
    {
        global $wpdb;

        // A savepoint is a name, not a value — it cannot be prepared, so it is held to a word.
        if (preg_match('/^[a-z_]+$/', $savepoint) !== 1) {
            throw new \InvalidArgumentException('A savepoint is a lower-case word: ' . $savepoint);
        }

        $own       = self::$depth === 0 && ! defined('TAXMOD_NO_WRITE');
        // ⚠️ *A nested act under the same name would replace the outer savepoint, and the outer rollback would then miss it.*
        $savepoint = $savepoint . '_' . self::$depth;

        self::hook();

        if ($own) {
            $wpdb->query('START TRANSACTION');
            self::$ownOpen = true;
        }

        $wpdb->query('SAVEPOINT ' . $savepoint);

        ++self::$depth;

        try {
            $outcome = $act();
        } catch (\Throwable $e) {
            --self::$depth;
            $wpdb->query('ROLLBACK TO SAVEPOINT ' . $savepoint);

            if ($own) {
                self::$ownOpen = false;
                $wpdb->query('ROLLBACK');
            }

            // D-1514: what was read inside the act may name settings the rollback took back.
            \Taxmod\WordPress\Privacy\FieldSeal::forget();

            throw $e;
        }

        --self::$depth;
        $wpdb->query('RELEASE SAVEPOINT ' . $savepoint);

        if ($own) {
            self::$ownOpen = false;
            $wpdb->query('COMMIT');
        }

        return $outcome;
    }

    /**
     * As a `query` filter: a statement that would close the open transaction is refused, naming it — the act then rolls back whole.
     */
    public static function refuseClosing(mixed $sql): mixed
    {
        if (self::$depth > 0 && is_string($sql) && preg_match(self::CLOSES, $sql) === 1) {
            throw new \RuntimeException('Refused inside an act, it would commit the act in part: ' . substr((string) preg_replace('/\s+/', ' ', trim($sql)), 0, 120));
        }

        return $sql;
    }

    /**
     * At shutdown: an act still open was cut off (time limit, `exit`, fatal error) — rolled back before anything else may write or
     * commit. Hooked to the first `shutdown` callback and to PHP's own shutdown, whichever comes first; the second finds nothing.
     */
    public static function abandon(): void
    {
        if (self::$depth === 0) {
            return;
        }

        $own          = self::$ownOpen;
        self::$depth  = 0;
        self::$ownOpen = false;

        if ($own) {
            global $wpdb;
            $wpdb->query('ROLLBACK');
            error_log('taxmod: an act was cut off before its end (time limit, exit or fatal error) and rolled back whole.');
        }
    }

    /** As the filter `wp_php_error_message`: an act still open when PHP dies is rolled back before WordPress answers. */
    public static function abandonOnFatal(mixed $message): mixed
    {
        self::abandon();

        return $message;
    }

    private static function hook(): void
    {
        if (self::$hooked) {
            return;
        }

        self::$hooked = true;
        add_filter('query', [self::class, 'refuseClosing'], PHP_INT_MIN);
        add_action('shutdown', [self::class, 'abandon'], PHP_INT_MIN);
        // ⚠️ *Earth 19.12. (dry_run #45733): on a fatal error WordPress's own handler runs first and, with no output sent yet (a web
        // request), ends in wp_die() — an exit inside a shutdown function, so neither the `shutdown` action nor the function below
        // ever came, and the cut-off act was left to the closing connection. The default error page asks this filter before
        // wp_die() (a drop-in php-error.php does not; there the closing connection still takes it back). Review #868: not
        // `wp_should_handle_php_error`, which WordPress skips for E_ERROR.*
        add_filter('wp_php_error_message', [self::class, 'abandonOnFatal'], PHP_INT_MIN);
        register_shutdown_function([self::class, 'abandon']);
    }
}
