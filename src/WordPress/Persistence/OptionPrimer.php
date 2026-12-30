<?php declare(strict_types=1);

namespace Taxmod\WordPress\Persistence;

/**
 * The options an admin page reads one by one, read together in one statement at the start of the next request.
 *
 * ⚠️ *Slot 4 22.12. (`qprof`) and live page times: a logistics page asked 35–55 statements of the form «one option by name» —
 * settings and transients that are not loaded with the others (autoload off), and options that do not exist. On the hosting
 * server one statement costs 3–5 ms.*
 *
 * Which options a page needs is learned, not listed: a read the options cache could not answer is noted, and the names are kept
 * (a list of at most {@see self::MAX} names, newest kept). WordPress itself fills its cache with them in one statement
 * ({@see wp_prime_option_caches()}), options that do not exist included. Nothing is read differently: the values still come from
 * the database of this request, and a list that names a deleted option only costs its share of that one statement.
 * Only admin requests, ajax included. Switch `taxmod_option_primer` = `0` turns it off.
 */
final class OptionPrimer
{
    public const SWITCH = 'taxmod_option_primer';

    public const NAMES = 'taxmod_primed_options';

    public const MAX = 400;

    private static bool $booted = false;

    /** @var array<string, true> read one by one in this request */
    private static array $missed = [];

    /** While this class primes: its own statement teaches nothing. */
    private static bool $priming = false;

    public static function boot(): void
    {
        if (self::$booted || ! function_exists('add_filter') || ! self::wanted()) {
            return;
        }

        self::$booted = true;

        // The switch comes with the kept names, not in a statement of its own (Earth 1.9.25: read alone on every call).
        self::prime();

        if (get_option(self::SWITCH, '1') === '0') {
            return;
        }

        add_filter('pre_option', [self::class, 'note'], PHP_INT_MAX, 2);
        add_filter('query', [self::class, 'heard'], PHP_INT_MAX);
        add_action('shutdown', [self::class, 'last'], PHP_INT_MAX - 1);
    }

    /**
     * `shutdown`: keeps the names after everything else of the request, so what the last hooks read alone is learned too (Earth
     * 1.9.25: the page-times ring and its switch, read at `shutdown` {@see PHP_INT_MAX}, after the old place of {@see self::keep()}).
     * Added at the end of the last priority, behind every callback already there.
     */
    public static function last(): void
    {
        add_action('shutdown', [self::class, 'keep'], PHP_INT_MAX);
    }

    /** Fills the options cache with the switch and the kept names in one statement. */
    public static function prime(): void
    {
        $names = get_option(self::NAMES, []);
        $names = is_array($names) ? array_values(array_filter($names, 'is_string')) : [];

        if (function_exists('wp_prime_option_caches')) {
            self::$priming = true;

            try {
                wp_prime_option_caches(array_values(array_unique([self::SWITCH, ...$names])));
            } finally {
                self::$priming = false;
            }
        }
    }

    /**
     * `query`: a transient asks WordPress to prime its value and its timeout together ({@see get_transient()}), past `pre_option`,
     * so {@see self::note()} never saw them. Grundlast 29.12. (live page times, Modeller 1.9.24): 42 such statements of the form
     * «options by name» on every material page, at about 1 ms each. The names of such a statement are noted like a missed read.
     */
    public static function heard(string $sql): string
    {
        global $wpdb;

        if (self::$priming || ! isset($wpdb->options) || ! str_starts_with(ltrim($sql), 'SELECT option_name, option_value FROM ' . $wpdb->options . ' WHERE option_name IN (')) {
            return $sql;
        }

        if (preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", $sql, $found) > 0) {
            foreach ($found[1] as $name) {
                $name = stripslashes($name);

                if ($name !== self::NAMES && $name !== '') {
                    self::$missed[$name] = true;
                }
            }
        }

        return $sql;
    }

    /** `pre_option`: notes a name the cache cannot answer — WordPress then reads it alone. Changes nothing. */
    public static function note(mixed $pre, string $option): mixed
    {
        if ($pre !== false || $option === self::NAMES || wp_installing()) {
            return $pre;
        }

        $all = wp_load_alloptions();

        if (isset($all[$option])) {
            return $pre;
        }

        $not = wp_cache_get('notoptions', 'options');

        if ((is_array($not) && isset($not[$option])) || wp_cache_get($option, 'options') !== false) {
            return $pre;
        }

        self::$missed[$option] = true;

        return $pre;
    }

    /** At the end: the names read alone join the list, the newest kept. */
    public static function keep(): void
    {
        if (self::$missed === []) {
            return;
        }

        $names = get_option(self::NAMES, []);
        $names = is_array($names) ? array_values(array_filter($names, 'is_string')) : [];
        $new   = array_values(array_diff(array_keys(self::$missed), $names));

        if ($new === []) {
            return;
        }

        $names = array_slice([...$names, ...$new], -self::MAX);
        update_option(self::NAMES, $names, true);
        self::$missed = [];
    }

    /** @return list<string> the names noted in this request — for the checks */
    public static function missed(): array
    {
        return array_keys(self::$missed);
    }

    private static function wanted(): bool
    {
        return (function_exists('is_admin') && is_admin()) || (function_exists('wp_doing_ajax') && wp_doing_ajax());
    }
}
