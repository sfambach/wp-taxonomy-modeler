<?php declare(strict_types=1);
/**
 * Every change says who stands behind it — person, AI or process — and settings kept as options are in the same changelog, with
 * their undo ([D-1698](../../../docs/NewConcept/90-decision-log.md), gap-B S3/S4).
 *
 *     WP_ROOT=/path/to/wordpress php scripts/dev/change-actor-check.php
 *
 * @see docs/NewConcept/90-decision-log.md D-1410
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);

require $root . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once ABSPATH . 'wp-admin/includes/template.php';

use Taxmod\Core\Model\Branch;
use Taxmod\WordPress\Admin\ChangesScreen;
use Taxmod\WordPress\Persistence\ChangeActor;
use Taxmod\WordPress\Persistence\Schema;
use Taxmod\WordPress\Persistence\SettingsJournal;
use Taxmod\WordPress\Plugin;

$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $bad;
    echo ($passed ? '  OK   ' : '  FAIL ') . $what . ($passed || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $passed ? 0 : 1;
}

/** @return array<string, string|null> */
function actOf(int $act): array
{
    global $wpdb;

    return (array) $wpdb->get_row($wpdb->prepare(
        'SELECT MAX(actor_kind) AS kind, MAX(actor_via) AS via, MAX(confirmed_by) AS confirmed, COUNT(DISTINCT actor_kind) AS kinds FROM ' . Schema::table('changelog') . ' WHERE change_group_id = %d',
        $act
    ), ARRAY_A);
}

function apply(array $changes): int
{
    $answer = wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => $changes]);

    return is_array($answer) ? (int) $answer['act'] : 0;
}

$admin = (int) (get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID'])[0] ?? 1);
wp_set_current_user($admin);

$plugin = (new ReflectionClass(Plugin::class))->newInstanceWithoutConstructor();
(new ReflectionProperty($plugin, 'file'))->setValue($plugin, dirname(__DIR__, 2) . '/wp-taxonomy-modeler.php');
$model = (new ReflectionMethod($plugin, 'frameworkNodes'))->invoke($plugin)->rootOf(Branch::Model);

echo "Actor\n";
ChangeActor::reset();
$person = apply([['op' => 'create_node', 'name' => '__ca Person', 'parent' => $model->id]]);
$row    = actOf($person);
check('a logged-in person is a person', $row['kind'] === 'human', (string) $row['kind']);
check('…and no way is named outside REST', $row['via'] === null, (string) $row['via']);

$ai = 0;
add_action('rest_api_init', static function () use (&$ai, $model): void {
    register_rest_route('mcp', '/__ca', ['methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => static function () use (&$ai, $model): array {
        $ai = apply([['op' => 'create_node', 'name' => '__ca KI', 'parent' => $model->id]]);

        return ['act' => $ai];
    }]);
});
ChangeActor::reset();
rest_do_request(new WP_REST_Request('POST', '/mcp/__ca'));
$row = actOf($ai);
check('a change through an AI adapter\'s route is AI', $ai > 0 && $row['kind'] === 'ai', (string) $row['kind']);
check('…named by the adapter and the ability', $row['via'] === 'mcp · taxmod/apply', (string) $row['via']);
check('…and one kind per act', (int) $row['kinds'] === 1);

ChangeActor::reset();
$confirmed = ChangeActor::confirming($admin, static fn (): int => apply([['op' => 'create_node', 'name' => '__ca Bestätigt', 'parent' => $model->id]]));
check('a confirmed change names who confirmed it', (int) actOf($confirmed)['confirmed'] === $admin);
check('outside the confirmation nobody is named', ChangeActor::now()['confirmed_by'] === null);

ChangeActor::reset();
do_action('application_password_did_authenticate', get_userdata($admin), ['name' => '__ca Skript']);
check('an application password is a process with its name', ChangeActor::now()['kind']->value === 'process' && ChangeActor::now()['via'] === 'app password: __ca Skript');

ChangeActor::reset();
wp_set_current_user(0);
check('no person and no password: a process', ChangeActor::now()['kind']->value === 'process');
wp_set_current_user($admin);

add_filter('wp_doing_cron', '__return_true');
$GLOBALS['wp_current_filter'] = ['__ca_job'];
check('a cron job is a process named by its hook', ChangeActor::now()['via'] === 'cron: __ca_job' && ChangeActor::now()['kind']->value === 'process');
$GLOBALS['wp_current_filter'] = [];
remove_filter('wp_doing_cron', '__return_true');
ChangeActor::reset();

echo "\nChanges page\n";
$_GET['actor'] = 'ai';
$page = (new ChangesScreen())->render();
check('the filter «AI» lists the AI change', str_contains($page, '<td>' . $ai . '</td>'));
check('…and not the person\'s', ! str_contains($page, '<td>' . $person . '</td>'));
check('the actor column names adapter and missing confirmation', str_contains($page, 'mcp · taxmod/apply') && str_contains($page, esc_html__('not confirmed by a person', 'taxmod')));
$_GET['actor'] = 'human';
$page = (new ChangesScreen())->render();
check('the filter «Person» lists the person\'s change and not the AI\'s', str_contains($page, '<td>' . $person . '</td>') && ! str_contains($page, '<td>' . $ai . '</td>'));
check('the filter offers every actor kind', substr_count($page, 'name="actor"') === 1 && str_contains($page, 'value="process"') && str_contains($page, 'value="unknown"'));
unset($_GET['actor']);

echo "\nSettings\n";
delete_option('taxmod___ca_setting');
update_option('taxmod___ca_setting', 'a');
global $wpdb;
$count = static fn (): int => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Schema::table('changelog') . ' WHERE owner_kind = %s AND owner_id = %d', SettingsJournal::KIND, crc32('taxmod___ca_setting')));
$before = $count();
update_option('taxmod___ca_setting', 'b');
check('an option written outside a settings form is not journaled', $count() === $before);

$GLOBALS['pagenow']         = 'admin-post.php';
$_SERVER['REQUEST_METHOD'] = 'POST';
update_option('taxmod___ca_setting', 'c');
update_option('taxmod___ca_other', 'x');
update_option('blogdescription', get_option('blogdescription') . ' ');
$_SERVER['REQUEST_METHOD'] = 'GET';
$GLOBALS['pagenow']         = '';
$rows = $wpdb->get_results($wpdb->prepare('SELECT change_group_id, before_state, after_state, actor_kind FROM ' . Schema::table('changelog') . ' WHERE owner_kind = %s AND id > %d ORDER BY id', SettingsJournal::KIND, (int) $wpdb->get_var('SELECT MAX(id) FROM ' . Schema::table('changelog')) - 5), ARRAY_A);
check('a settings form journals each taxmod option it changed', $count() === $before + 1 && count($rows) >= 2, (string) count($rows));
$settingAct = (int) ($rows[0]['change_group_id'] ?? 0);
check('…all in one act', count(array_unique(array_column($rows, 'change_group_id'))) === 1);
check('…with before and after', str_contains((string) $rows[0]['before_state'], '"value":"b"') && str_contains((string) $rows[0]['after_state'], '"value":"c"'));
check('…stamped with the person', $rows[0]['actor_kind'] === 'human');
check('an option of WordPress itself is not a taxmod setting', ! str_contains(implode('', array_column($rows, 'after_state')), 'blogdescription'));
update_option('blogdescription', rtrim((string) get_option('blogdescription')));

$undo = wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => [['op' => 'undo_act', 'act' => $settingAct]]]);
check('undo puts the setting back', ! is_wp_error($undo) && get_option('taxmod___ca_setting') === 'b' && get_option('taxmod___ca_other', null) === null, is_wp_error($undo) ? $undo->get_error_message() : (string) get_option('taxmod___ca_setting'));
$redo = wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => [['op' => 'undo_act', 'act' => is_array($undo) ? (int) ($undo['results'][0]['undone_by'] ?? $undo['act']) : 0]]]);
check('…and its undo brings the change again', ! is_wp_error($redo) && get_option('taxmod___ca_setting') === 'c', is_wp_error($redo) ? $redo->get_error_message() : '');

// D-1692 (Earth profile 09.12.): the block stamps are state, not a setting — their write leaves no chronicle row.
$stempelVorher = get_option(\Taxmod\WordPress\Persistence\BlockStamps::OPTION);
$zeilenVorher  = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Schema::table('changelog') . ' WHERE owner_kind = %s AND owner_id = %d', SettingsJournal::KIND, crc32(\Taxmod\WordPress\Persistence\BlockStamps::OPTION)));
SettingsJournal::watching(static fn (): bool => update_option(\Taxmod\WordPress\Persistence\BlockStamps::OPTION, ['model' => 1, 'nodes' => []]));
update_option(\Taxmod\WordPress\Persistence\BlockStamps::OPTION, $stempelVorher);
check('D-1692: writing the block stamps is no setting change', (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Schema::table('changelog') . ' WHERE owner_kind = %s AND owner_id = %d', SettingsJournal::KIND, crc32(\Taxmod\WordPress\Persistence\BlockStamps::OPTION))) === $zeilenVorher);

SettingsJournal::watching(static fn (): bool => update_option('taxmod___ca_token', 'geheim-123'));
$secret = (string) $wpdb->get_var($wpdb->prepare('SELECT after_state FROM ' . Schema::table('changelog') . ' WHERE owner_kind = %s AND owner_id = %d ORDER BY id DESC LIMIT 1', SettingsJournal::KIND, crc32('taxmod___ca_token')));
check('a secret setting is journaled without its value', $secret !== '' && ! str_contains($secret, 'geheim') && str_contains($secret, '"hidden":true'), $secret);
$secretAct = (int) $wpdb->get_var($wpdb->prepare('SELECT change_group_id FROM ' . Schema::table('changelog') . ' WHERE owner_kind = %s AND owner_id = %d ORDER BY id DESC LIMIT 1', SettingsJournal::KIND, crc32('taxmod___ca_token')));
SettingsJournal::watching(static fn (): bool => update_option('taxmod___ca_token', 'geheim-456'));
$secretAct = (int) $wpdb->get_var($wpdb->prepare('SELECT change_group_id FROM ' . Schema::table('changelog') . ' WHERE owner_kind = %s AND owner_id = %d ORDER BY id DESC LIMIT 1', SettingsJournal::KIND, crc32('taxmod___ca_token')));
$refused = wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => [['op' => 'undo_act', 'act' => $secretAct]]]);
check('…and its undo is refused with the reason', is_wp_error($refused) && str_contains($refused->get_error_message(), 'secret'), is_wp_error($refused) ? '' : 'not refused');

// Clean up the check's own traces.
foreach (['taxmod___ca_setting', 'taxmod___ca_other', 'taxmod___ca_token'] as $option) {
    delete_option($option);
}
foreach ([$person, $ai, $confirmed] as $act) {
    $node = (int) $wpdb->get_var($wpdb->prepare('SELECT owner_id FROM ' . Schema::table('changelog') . " WHERE change_group_id = %d AND owner_kind = 'node' AND what = 'created' LIMIT 1", $act));
    if ($node > 0) {
        wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => [['op' => 'park_node', 'node' => $node]]]);
    }
}

echo $bad === 0 ? "\nAll checks passed.\n" : "\n{$bad} failed.\n";
exit($bad === 0 ? 0 : 1);
