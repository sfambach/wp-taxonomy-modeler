<?php declare(strict_types=1);

/**
 * The clock of the scheduled jobs (D-1623): «server cron + WordPress» without a choice, «server cron only» refused without a
 * measured beat of 5 minutes, the pseudo-cron out of the page views while the beat is there, and back with a notice after
 * more than three silent beats.
 *
 *     php scripts/dev/cron-clock-check.php [path/to/wordpress]
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
// ⚠️ **No check writes into the owner's model** — the bracket rolls everything back at the end.
require __DIR__ . '/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\Core\Scheduling\CronClockMode;
use Taxmod\WordPress\Admin\SettingsScreen;
use Taxmod\WordPress\Scheduling\CronClock;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

$jetzt = time();
delete_option(CronClock::MODE_OPTION);
delete_option(CronClock::BEATS_OPTION);

$pruefe(CronClock::chosen() === CronClockMode::ServerAndWordPress, 'without a choice: server cron + WordPress');
$pruefe(CronClock::effective($jetzt)->viewsWakeJobs(), 'without a choice the page views still wake the jobs');
$pruefe(! CronClock::isServerCall(), 'a request that is not wp-cron.php is no server beat');

$grund = CronClock::save('server');
$pruefe($grund !== '' && CronClock::chosen() === CronClockMode::ServerAndWordPress, '«server cron only» without a measured beat is refused, the choice stays');

CronClock::recordBeat($jetzt - 3600);
CronClock::recordBeat($jetzt - 3590);
$pruefe(CronClock::beats()->moments() === [$jetzt - 3600], 'a call within a minute is the same beat');
CronClock::recordBeat($jetzt);
$pruefe(CronClock::save('server') !== '', 'an hourly server cron does not allow «server cron only»');

update_option(CronClock::BEATS_OPTION, [$jetzt - 600, $jetzt - 300, $jetzt], true);
$pruefe(CronClock::save('server') === '' && CronClock::chosen() === CronClockMode::ServerOnly, 'a beat of 5 minutes allows «server cron only»');
$pruefe(CronClock::save('nonsense') === '' && CronClock::chosen() === CronClockMode::ServerOnly, 'an unknown choice changes nothing');

add_action('init', 'wp_cron');
CronClock::boot();
$pruefe(has_action('init', 'wp_cron') === false, '«server cron only» with its beat takes the pseudo-cron out of the page views');
$pruefe(CronClock::fallbackNotice($jetzt) === '', 'no notice while the beat is there');

// Wächter: more than three beats silent.
$pruefe(! CronClock::fallenBack($jetzt + 900), 'three silent beats are not yet a fall back');
$pruefe(CronClock::fallenBack($jetzt + 901), 'more than three silent beats are a fall back');
update_option(CronClock::BEATS_OPTION, [$jetzt - 1501, $jetzt - 1201, $jetzt - 901], true);
$pruefe(CronClock::effective($jetzt) === CronClockMode::ServerAndWordPress, 'the fall back puts the page views back in force');
add_action('init', 'wp_cron');
CronClock::boot();
$pruefe(has_action('init', 'wp_cron') !== false, 'after the fall back the pseudo-cron stays in the page views');
$hinweis = CronClock::fallbackNotice($jetzt);
$pruefe(str_contains($hinweis, 'notice-warning') && str_contains($hinweis, 'page=taxmod-settings'), 'the fall back shows a notice with the way to the setting (D-1611)');
$pruefe(CronClock::chosen() === CronClockMode::ServerOnly, 'the fall back does not overwrite the choice; the beat coming back ends it');

wp_set_current_user(0);
$pruefe(CronClock::fallbackNotice($jetzt) === '', 'nobody without the capability sees the notice');
wp_set_current_user(1);

$seite = (new SettingsScreen())->render();
$pruefe(str_contains($seite, 'id="taxmod-cron-clock"') && str_contains($seite, 'name="' . CronClock::FIELD . '"') && ! str_contains($seite, '<tr id='), 'the settings show the clock as a choice');
$pruefe(str_contains($seite, esc_html(CronClock::command())), 'the settings show the command for the server cron');

echo $fehler === 0 ? "\nall green\n" : "\n{$fehler} FAILED\n";
exit($fehler === 0 ? 0 : 1);
