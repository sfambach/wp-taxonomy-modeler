<?php declare(strict_types=1);

/**
 * Options read one by one, read together at the start of the next request (Slot 4 22.12., Stefan card 12:18 «Ja, vor 1.0
 * umbauen»): a name the cache could not answer is noted and kept; the next request reads it with the others in one statement and
 * gets the same value; an option that does not exist costs no statement of its own; the switch turns it off.
 *
 *     php scripts/dev/option-primer-check.php [wordpress-folder]
 *
 * The folder: the argument, else WP_ROOT, else the first folder above the current one or above this script that holds wp-load.php.
 *
 * ⚠️ *One process in the bracket of `lib/no-write.php`: «the next request» is this one with the options cache emptied.*
 */

define('WP_ADMIN', true);
define('WP_USE_THEMES', false);

$root = $argv[1] ?? (getenv('WP_ROOT') ?: '');

foreach ($root === '' ? [getcwd() ?: '', __DIR__] : [] as $dir) {
    while ($dir !== '' && ! is_readable($dir . '/wp-load.php')) {
        $up  = dirname($dir);
        $dir = $up === $dir ? '' : $up;
    }

    if ($dir !== '') {
        $root = $dir;
        break;
    }
}

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Cannot find wp-load.php. Pass the WordPress folder as the first argument or set WP_ROOT.\n");
    exit(2);
}

require $root . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Taxmod\WordPress\Persistence\OptionPrimer;

wp_set_current_user(1);

$failed = 0;

$say = static function (bool $ok, string $what, string $detail = '') use (&$failed): void {
    printf("  %-4s %s%s\n", $ok ? 'ok' : 'FAIL', $what, $ok || $detail === '' ? '' : ' — ' . $detail);

    if (! $ok) {
        ++$failed;
    }
};

global $wpdb;

$next = static function (): void {
    wp_cache_flush();
    wp_load_alloptions();
    OptionPrimer::prime();
};
$statements = static function (callable $work): int {
    global $wpdb;
    $before = $wpdb->num_queries;
    $work();

    return $wpdb->num_queries - $before;
};

add_option('__op_wert', 'eins', '', false);
delete_option('__op_fehlt');
OptionPrimer::boot();

echo "== noted and kept ==\n";
wp_cache_flush();
wp_load_alloptions();
$say(has_filter('pre_option', [OptionPrimer::class, 'note']) !== false, 'an admin request listens');
$one = $statements(static fn () => get_option('__op_wert'));
get_option('__op_fehlt', 'nichts');
$say($one === 1 && in_array('__op_wert', OptionPrimer::missed(), true) && in_array('__op_fehlt', OptionPrimer::missed(), true), 'a read the cache could not answer is noted', "statements {$one}");
OptionPrimer::keep();
$kept = get_option(OptionPrimer::NAMES, []);
$say(is_array($kept) && in_array('__op_wert', $kept, true) && in_array('__op_fehlt', $kept, true), 'the names are kept');

echo "== the next request ==\n";
$next();
$cost = $statements(static function (): void {
    $GLOBALS['__op_a'] = get_option('__op_wert');
    $GLOBALS['__op_b'] = get_option('__op_fehlt', 'nichts');
});
$say($cost === 0, 'both come without a statement of their own', "statements {$cost}");
$say($GLOBALS['__op_a'] === 'eins' && $GLOBALS['__op_b'] === 'nichts', 'with the same value, and the default for the missing one');

echo "== a change in between ==\n";
$wpdb->update($wpdb->options, ['option_value' => 'zwei'], ['option_name' => '__op_wert']);
$next();
$say(get_option('__op_wert') === 'zwei', 'the next request reads the value of its own time');

echo "== a transient ==\n";
// Grundlast 29.12.: get_transient() primes its value and timeout itself, past pre_option; the primer learns them from that statement.
set_transient('__op_kurz', 'warm', HOUR_IN_SECONDS);
$next();
get_transient('__op_kurz');
OptionPrimer::keep();
$kept = get_option(OptionPrimer::NAMES, []);
$say(is_array($kept) && in_array('_transient___op_kurz', $kept, true) && in_array('_transient_timeout___op_kurz', $kept, true), 'a transient read is noted with its timeout');
$next();
$cost = $statements(static function (): void {
    $GLOBALS['__op_t'] = get_transient('__op_kurz');
});
$say($cost === 0 && $GLOBALS['__op_t'] === 'warm', 'the next request reads the transient without a statement of its own', "statements {$cost}");
delete_transient('__op_kurz');

echo "== the switch comes with the names ==\n";
$next();
$cost = $statements(static function (): void {
    get_option(OptionPrimer::SWITCH, '1');
});
$say($cost === 0, 'reading the switch costs no statement of its own', "statements {$cost}");

echo "== kept after the last hooks ==\n";
// Earth 1.9.25: the page-times ring is read at shutdown PHP_INT_MAX; what it reads alone is learned only when keep() runs after it.
$late = static function (): void {};
add_action('shutdown', $late, PHP_INT_MAX);
OptionPrimer::last();
$order = array_keys($GLOBALS['wp_filter']['shutdown']->callbacks[PHP_INT_MAX] ?? []);
$say(end($order) === _wp_filter_build_unique_id('shutdown', [OptionPrimer::class, 'keep'], PHP_INT_MAX), 'keep() runs after every callback of the last priority');
remove_action('shutdown', $late, PHP_INT_MAX);
remove_action('shutdown', [OptionPrimer::class, 'keep'], PHP_INT_MAX);

echo "== the list stays short ==\n";
update_option(OptionPrimer::NAMES, array_map(static fn (int $i): string => '__op_' . $i, range(1, OptionPrimer::MAX)), true);
(new ReflectionProperty(OptionPrimer::class, 'missed'))->setValue(null, ['__op_neu' => true]);
OptionPrimer::keep();
$kept = get_option(OptionPrimer::NAMES, []);
$say(count($kept) === OptionPrimer::MAX && end($kept) === '__op_neu' && ! in_array('__op_1', $kept, true), 'at most ' . OptionPrimer::MAX . ' names, the newest kept');

echo "== the switch ==\n";
update_option(OptionPrimer::SWITCH, '0');
(new ReflectionProperty(OptionPrimer::class, 'booted'))->setValue(null, false);
remove_filter('pre_option', [OptionPrimer::class, 'note'], PHP_INT_MAX);
OptionPrimer::boot();
$say(has_filter('pre_option', [OptionPrimer::class, 'note']) === false, 'off: it does not listen');
delete_option(OptionPrimer::SWITCH);

echo $failed === 0 ? "\nall green\n" : "\n{$failed} FAILED\n";
exit($failed === 0 ? 0 : 1);
