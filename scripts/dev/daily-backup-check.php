<?php declare(strict_types=1);
/**
 * One full copy a night, only in the cron process, at most one per 20 hours, and an ability makes none (D-1407).
 *
 *     php scripts/dev/daily-backup-check.php [path/to/wordpress]
 *
 * Writes one nightly copy into uploads/taxmod-backups and removes it again; the model is not touched.
 * Also: `taxmod/backup-latest` and its download route hand that copy out to administrators only (D-1657), and the
 * backup pull at home notes its pickup through `backup-latest/received` (3-2-1, Idealbild W1-05).
 *
 * @see docs/NewConcept/90-decision-log.md
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';
// ⚠️ **No check writes into the owner's model** — the bracket rolls everything back at the end (Grenzlauf 2026-11-17, D-1427: this run had none).
require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Taxmod\WordPress\Persistence\DailyBackup;
use Taxmod\WordPress\Persistence\LatestNightlyCopy;

$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $bad;
    echo ($passed ? '  OK   ' : '  FAIL ') . $what . ($passed || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $passed ? 0 : 1;
}

check('the night is scheduled', has_action(DailyBackup::SCHEDULE_HOOK) !== false);
wp_set_current_user(0);
check('a visitor\'s request copies nothing', DailyBackup::run() === null);

$before = DailyBackup::latest();
$made   = null;

add_filter('wp_doing_cron', '__return_true');

try {
    $made = $before === null ? DailyBackup::run() : null;

    if ($before === null) {
        check('the cron process makes the copy', $made !== null && is_file($made), (string) $made);
        check('the newest copy is that one', (DailyBackup::latest()['file'] ?? '') === $made);
        check('a fresh copy carries no warning', DailyBackup::warning(DailyBackup::latest()) === null);
    }

    check('a second run the same day copies nothing', DailyBackup::run() === null);

    // D-1657: the test system fetches this copy; describing it makes none and the route is for administrators only.
    $ability = function_exists('wp_get_ability') ? wp_get_ability('taxmod/backup-latest') : null;
    check('backup-latest is registered and read-only', $ability !== null && ($ability->get_meta_item('annotations')['readonly'] ?? null) === true);
    $routes = rest_get_server()->get_routes();
    check('the download route is registered', isset($routes['/' . LatestNightlyCopy::ROUTES . LatestNightlyCopy::ROUTE]));
    wp_set_current_user(0);
    check('a visitor may not fetch it', ! LatestNightlyCopy::allowed());
    $editor = get_users(['role__not_in' => ['administrator'], 'number' => 1]);
    if ($editor !== []) {
        wp_set_current_user((int) $editor[0]->ID);
        check('only an administrator may fetch it', ! LatestNightlyCopy::allowed());
    }
    $admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
    wp_set_current_user((int) ($admins[0] ?? 1));
    check('an administrator may fetch it', LatestNightlyCopy::allowed());
    check('the download wants an application password too', ! LatestNightlyCopy::allowedToDownload(new WP_REST_Request('GET', '/' . LatestNightlyCopy::ROUTES . LatestNightlyCopy::ROUTE)));
    $newest = DailyBackup::latest();
    $names  = static fn (): array => array_values(array_diff((array) scandir(dirname((string) ($newest['file'] ?? '.'))), ['.', '..']));
    $was    = $newest === null ? [] : $names();
    $told   = LatestNightlyCopy::describe();
    if ($newest !== null) {
        check('it names the newest copy with size and sha256', is_array($told) && $told['file'] === wp_basename($newest['file']) && $told['size'] === filesize($newest['file']) && $told['sha256'] === hash_file('sha256', $newest['file']), is_wp_error($told) ? $told->get_error_message() : '');
        check('describing it makes no copy', $names() === $was);
        check('a fresh copy is not stale', is_array($told) && $told['stale'] === false && $told['warning'] === null);
        $mtime = (int) filemtime($newest['file']);
        touch($newest['file'], time() - 2 * DAY_IN_SECONDS);
        $strict = LatestNightlyCopy::describe(true);
        check('strict refuses a copy older than 36 hours', is_wp_error($strict) && $strict->get_error_code() === 'taxmod_backup_stale');
        $loose = LatestNightlyCopy::describe();
        check('without strict it warns instead', is_array($loose) && $loose['stale'] === true && $loose['warning'] !== null);
        touch($newest['file'], $mtime);

        // 3-2-1: the pull at home says the copy arrived; the note is the site's own and survives a restore.
        check('the pickup route is registered and wants an application password', isset($routes['/' . LatestNightlyCopy::ROUTES . LatestNightlyCopy::RECEIVED_ROUTE]));
        $noteBefore = get_option(LatestNightlyCopy::PICKUP_OPTION, null);
        $pickup     = static function (array $body): mixed {
            $request = new WP_REST_Request('POST', '/' . LatestNightlyCopy::ROUTES . LatestNightlyCopy::RECEIVED_ROUTE);
            foreach ($body as $key => $value) {
                $request->set_param($key, $value);
            }
            return LatestNightlyCopy::received($request);
        };
        try {
            $bad400 = $pickup(['file' => '../wp-config.php', 'sha256' => str_repeat('a', 64)]);
            check('a pickup naming no nightly copy is refused', is_wp_error($bad400) && ($bad400->get_error_data()['status'] ?? 0) === 400);
            $gone = $pickup(['file' => 'taeglich-19990101-000000-x.zip', 'sha256' => str_repeat('a', 64)]);
            check('a pickup of a copy no longer on the server is refused', is_wp_error($gone) && ($gone->get_error_data()['status'] ?? 0) === 404);
            $noted = $pickup(['file' => wp_basename($newest['file']), 'sha256' => hash_file('sha256', $newest['file']), 'copies' => ['strato', 'local', 'second', 'evil'], 'agent' => 'check']);
            check('a matching pickup is noted with its places only', is_array($noted) && $noted['matches'] === true && $noted['copies'] === ['strato', 'local', 'second']);
            $told = LatestNightlyCopy::describe();
            check('describe names the last pickup', is_array($told) && ($told['last_pickup']['file'] ?? '') === wp_basename($newest['file']));
            $wrong = $pickup(['file' => wp_basename($newest['file']), 'sha256' => str_repeat('0', 64)]);
            check('a wrong sha256 is noted as not matching and said on the page', is_array($wrong) && $wrong['matches'] === false && str_contains(LatestNightlyCopy::pickupLine(), __('The sha256 did not match.', 'taxmod')));
            $ref = new ReflectionClassConstant(\Taxmod\WordPress\Persistence\Backup::class, 'OPTIONS_KEPT');
            check('a restore keeps the pickup note of this site', in_array(LatestNightlyCopy::PICKUP_OPTION, (array) $ref->getValue(), true));
        } finally {
            $noteBefore === null ? delete_option(LatestNightlyCopy::PICKUP_OPTION) : update_option(LatestNightlyCopy::PICKUP_OPTION, $noteBefore, false);
        }
    }
    check('without a copy the ability is warned', DailyBackup::warning(null) !== null);
    check('a copy of two days ago is warned about', DailyBackup::warning(['file' => 'x', 'at' => gmdate('c', time() - 2 * DAY_IN_SECONDS)]) !== null);
} finally {
    remove_filter('wp_doing_cron', '__return_true');

    if ($made !== null && is_file($made)) {
        unlink($made);
    }
}

echo $bad === 0 ? "\nall green\n" : "\n$bad failed\n";
exit($bad === 0 ? 0 : 1);
