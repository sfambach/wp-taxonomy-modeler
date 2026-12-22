<?php declare(strict_types=1);
/**
 * D-1805: a scheduled run of a module reads the model without a user — inside its bracket only, read only, and only while its
 * own cron hook runs with nobody logged in.
 *
 *     php scripts/dev/scheduled-reader-check.php [path/to/wordpress]
 *
 * ```mermaid
 * flowchart LR
 *   C["cron, no user: hook"] --> B["ModelDoor::asScheduledReader"] --> R["read-tree: answers"]
 *   B --> W["write-data, apply: refused"]
 *   O["outside, foreign hook, logged in, not cron"] --> X["read: refused"]
 * ```
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: null;

if ($root === null) {
    $dir = getcwd();
    while ($dir !== '' && ! is_readable($dir . '/wp-load.php')) {
        $up  = dirname($dir);
        $dir = $up === $dir ? '' : $up;
    }
    $root = $dir;
}

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Cannot find wp-load.php. Pass the WordPress folder as the first argument.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';

require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\ScheduledReader;

$ok  = 0;
$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $ok, $bad;

    if ($passed) {
        $ok++;
        echo "  OK   $what\n";

        return;
    }

    $bad++;
    echo "  FAIL $what" . ($detail !== '' ? " — $detail" : '') . "\n";
}

if (! function_exists('wp_get_ability')) {
    echo "  SKIP this WordPress has no Abilities API\n";
    exit(0);
}

const NIGHT   = 'taxmod_scheduled_reader_check_night';
const FOREIGN = 'taxmod_scheduled_reader_check_foreign';

add_filter(ScheduledReader::FILTER, static fn (array $readers): array => $readers + [NIGHT => 'Check', 7 => 'not a hook', 'bad' => 3]);
ScheduledReader::forget();

$cron = false;
add_filter('wp_doing_cron', static function () use (&$cron): bool {
    return $cron;
});

$tree  = wp_get_ability('taxmod/read-tree');
$write = wp_get_ability('taxmod/write-data');
$apply = wp_get_ability('taxmod/apply');

/** @return array{read: bool, write: bool, apply: bool, allows: bool, records: int} */
$probe = static function () use ($tree, $write, $apply): array {
    $answer = $tree->execute(['depth' => 1]);

    if (is_array($answer)) {
        ScheduledReader::counted(['records' => [1, 2]]);
    }

    return [
        'read'   => ! is_wp_error($answer) && $tree->check_permissions(['depth' => 1]) === true,
        'write'  => $write->check_permissions(['records' => []]) === true,
        'apply'  => $apply->check_permissions(['operations' => []]) === true,
        'allows' => ScheduledReader::allows(),
    ];
};

/** Runs `$work` as WP-Cron runs `$hook`. */
$asCron = static function (string $hook, \Closure $work): mixed {
    $seen = null;
    $run  = static function () use (&$seen, $work): void {
        $seen = $work();
    };
    add_action($hook, $run);
    do_action($hook);
    remove_action($hook, $run);

    return $seen;
};

wp_set_current_user(0);
$cron = true;

check('the list is read from the filter and keeps only hook → module strings', (ScheduledReader::registered()[NIGHT] ?? '') === 'Check' && ! isset(ScheduledReader::registered()[7]) && ! isset(ScheduledReader::registered()['bad']));

$inside = $asCron(NIGHT, static fn (): array => ModelDoor::asScheduledReader(NIGHT, $probe));
check('cron without a user, inside its bracket: the read gets an answer', $inside['read'] ?? false, json_encode($inside));
check('inside the bracket a write-data is refused', ($inside['write'] ?? true) === false);
check('inside the bracket an apply is refused', ($inside['apply'] ?? true) === false);

$outside = $asCron(NIGHT, $probe);
check('cron without a user, outside the bracket: the read is refused', ($outside['read'] ?? true) === false && $outside['allows'] === false);

$foreign = $asCron(FOREIGN, static fn (): array => ModelDoor::asScheduledReader(FOREIGN, $probe));
check('a hook not on the list gets no bracket: the read is refused', ($foreign['read'] ?? true) === false);

$wrongHook = $asCron(FOREIGN, static fn (): array => ModelDoor::asScheduledReader(NIGHT, $probe));
check('the bracket of a listed hook while another hook runs: the read is refused', ($wrongHook['read'] ?? true) === false);

$direct = ModelDoor::asScheduledReader(NIGHT, $probe);
check('the bracket outside a running hook: the read is refused', $direct['read'] === false);

$cron  = false;
$noCron = $asCron(NIGHT, static fn (): array => ModelDoor::asScheduledReader(NIGHT, $probe));
check('not in cron: the read is refused', ($noCron['read'] ?? true) === false);
$cron = true;

$subscriber = wp_insert_user(['user_login' => 'taxmod_sr_check_' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
wp_set_current_user((int) $subscriber);
$loggedIn = $asCron(NIGHT, static fn (): array => ModelDoor::asScheduledReader(NIGHT, $probe));
check('a logged-in user without the right triggers the hook: no bracket, the read is refused', ($loggedIn['read'] ?? true) === false && $loggedIn['allows'] === false);
wp_set_current_user(0);

$nested = $asCron(NIGHT, static fn (): array => ModelDoor::asScheduledReader(NIGHT, static function () use ($probe): array {
    $inner = ModelDoor::asScheduledReader(NIGHT, $probe);

    return ['inner' => $inner['allows'], 'after' => ScheduledReader::allows()];
}));
check('re-entrant: the outer bracket still holds after an inner one ended', ($nested['inner'] ?? false) && ($nested['after'] ?? false));

$thrown = $asCron(NIGHT, static function (): bool {
    try {
        ModelDoor::asScheduledReader(NIGHT, static function (): never {
            throw new \RuntimeException('boom');
        });
    } catch (\RuntimeException) {
    }

    return ScheduledReader::allows();
});
check('an exception inside ends the bracket', $thrown === false);
check('after all runs no bracket is left open', ScheduledReader::allows() === false);

$runs = ScheduledReader::runs();
$run  = $runs[NIGHT] ?? [];
check('the last run is kept per hook', isset($run['at'], $run['ms'], $run['reads'], $run['records']), json_encode($runs));
check('the kept run holds numbers only', $run !== [] && array_filter($run, 'is_int') === $run && array_keys($run) === ['at', 'ms', 'reads', 'records']);
check('runs that got no bracket are not kept', ! isset($runs[FOREIGN]));

$cron = false;
$admin = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
wp_set_current_user((int) ($admin[0] ?? 1));
check('a user with the right reads as before', $tree->check_permissions(['depth' => 1]) === true);

echo "\n" . ($bad === 0 ? 'ok' : 'FAIL') . " scheduled reader: $ok passed, $bad failed\n";
exit($bad === 0 ? 0 : 1);
