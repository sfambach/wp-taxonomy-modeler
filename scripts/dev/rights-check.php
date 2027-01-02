<?php declare(strict_types=1);
/**
 * Rights, roles and what a person sees (D-1585, D-1586, D-1632): the one table of data rights, the roles a module adds, the administrator's rights, the
 * menu and the bulk actions drawn by the right their handler checks — and a ratchet: `manage_options` and the modeller's
 * bridge `Plugin::CAPABILITY` in the modules, per repository, only ever lowered; in the modeller none outside the table.
 *
 *     php scripts/dev/rights-check.php [path/to/wordpress]
 *
 * @see docs/NewConcept/90-decision-log.md D-1585, D-1586, D-1693
 */

const ROOT = __DIR__ . '/../..';

/** Measured 2026-11-23 on main 191ba3d1; a ceiling only falls, as each module checks its own rights (D-1585 step 3). Lager 77 → 0 (step 3). */
const MODULE_CEILINGS = [
    'wp_tax_api_amazon'      => 0,
    'wp_tax_api_dhl'         => 0,
    'wp_tax_api_ebay'        => 0,
    'wp_tax_api_gls'         => 0,
    'wp_tax_api_jlcpcb'      => 0,
    'wp_tax_ebay'            => 0,
    'wp_tax_label'           => 0,
    'wp_tax_log_sales'       => 0,
    'wp_tax_mail'            => 0,
    'wp_tax_manufacturing'   => 0,
    'wp_tax_shipping'        => 0,
    'wp_tax_stock'           => 0,
];

const OLD_RIGHT = '/\'manage_options\'|\bModeller::CAPABILITY\b|\\\\Taxmod\\\\WordPress\\\\Plugin::CAPABILITY/';

$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $bad;
    echo ($passed ? '  OK   ' : '  FAIL ') . $what . ($passed || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $passed ? 0 : 1;
}

/** @return list<string> */
function phpFiles(string $dir): array
{
    $out = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php') {
            $out[] = $file->getPathname();
        }
    }

    sort($out);

    return $out;
}

function withoutComments(string $code): string
{
    $out = '';

    foreach (token_get_all($code) as $token) {
        $out .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]) : $token;
    }

    return $out;
}

echo "The modeller names its rights from the table\n";

$outside = [];
$menus   = [];

foreach (phpFiles(ROOT . '/src') as $file) {
    $code = withoutComments((string) file_get_contents($file));
    $name = substr($file, strlen(ROOT) + 1);

    if (! str_ends_with($file, '/src/WordPress/Rights.php') && str_contains($code, "'manage_options'")) {
        $outside[] = $name . ' (manage_options)';
    }

    // The bridge is defined in Plugin.php and nowhere used by the modeller itself.
    if (preg_match_all('/\b(?:self|Plugin|\\\\Taxmod\\\\WordPress\\\\Plugin)::CAPABILITY\b/', $code) > 0) {
        $outside[] = $name . ' (Plugin::CAPABILITY)';
    }

    preg_match_all('/add_(?:sub)?menu_page\((.*?)\);/s', $code, $calls);

    foreach ($calls[1] as $call) {
        if (! preg_match('/Rights::[A-Z_]+/', $call)) {
            $menus[] = $name;
        }
    }
}

check("no 'manage_options' and no Plugin::CAPABILITY in the modeller outside the table", $outside === [], implode(', ', $outside));
check('every menu entry of the modeller names a right of the table (D-1586)', $menus === [], implode(', ', array_unique($menus)));
$rightsCode = withoutComments((string) file_get_contents(ROOT . '/src/WordPress/Rights.php'));
check('the modeller names no process right and no process role — they belong to their modules (D-1632)', preg_match("/'taxmod_(stock|stock_book|purchase|manufacture|ship|sell|sales)'/", $rightsCode) === 0);

$probe = withoutComments("<?php if (current_user_can('manage_options')) {} // 'manage_options'\n");
check('the count sees a call and not a comment (probe)', preg_match_all(OLD_RIGHT, $probe) === 1);

echo "\nThe modules follow, never back (ratchet)\n";

foreach (MODULE_CEILINGS as $repo => $ceiling) {
    $dir = dirname(realpath(ROOT) ?: ROOT) . '/' . $repo . '/src';

    if (! is_dir($dir)) {
        echo "  --   $repo not beside the modeller, not counted\n";

        continue;
    }

    $count = 0;

    foreach (phpFiles($dir) as $file) {
        $count += preg_match_all(OLD_RIGHT, withoutComments((string) file_get_contents($file)));
    }

    check("$repo: old rights $count ≤ $ceiling", $count <= $ceiling, 'a new check of manage_options; name a right of the table');

    if ($count < $ceiling) {
        echo "  NOTE $repo fell to $count — lower its ceiling\n";
    }
}

echo "\nThe process rights stand in their modules (D-1632)\n";

$named = [];

// wp_tax_ebay is the old name of wp_tax_api_ebay; a clone under it is the same repository at an older state.
foreach (array_diff(array_keys(MODULE_CEILINGS), ['wp_tax_ebay']) as $repo) {
    $dir = dirname(realpath(ROOT) ?: ROOT) . '/' . $repo;

    foreach (['src', 'scripts'] as $part) {
        if (is_dir("$dir/$part")) {
            foreach (phpFiles("$dir/$part") as $file) {
                if (preg_match('/\\bRights::(STOCK_BOOK|PURCHASE|MANUFACTURE|SHIP|SELL)\\b/', withoutComments((string) file_get_contents($file)))) {
                    $named[] = $repo . '/' . substr($file, strlen($dir) + 1);
                }
            }
        }
    }
}

check('no module beside names a process right of the modeller — it would break on this modeller', $named === [], implode(', ', $named));

echo "\nEach process module owns its right to cancel (D-1693 (1))\n";

/** The module, its right to cancel and the kinds of Storno its handler books — Gegenbuchungen, never a status step back. */
const CANCEL_RIGHTS = [
    'wp_tax_stock'         => 'taxmod_stock_cancel',
    'wp_tax_manufacturing' => 'taxmod_manufacture_cancel',
    'wp_tax_log_sales'     => 'taxmod_sell_cancel',
];

foreach (CANCEL_RIGHTS as $repo => $right) {
    $dir = dirname(realpath(ROOT) ?: ROOT) . '/' . $repo . '/src';

    if (! is_dir($dir)) {
        echo "  --   $repo not beside the modeller, not counted\n";

        continue;
    }

    $where = array_values(array_filter(phpFiles($dir), static fn (string $file): bool => str_contains(withoutComments((string) file_get_contents($file)), "'$right'")));
    check("$repo defines $right in its rights, not the modeller", count($where) === 1 && str_ends_with($where[0], 'Rights.php'), implode(', ', $where));
}

check('the modeller names no right to cancel — it belongs to its module', preg_match("/'taxmod_[a-z]+_cancel'/", $rightsCode) === 0);

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "\nPass the WordPress folder as the first argument or WP_ROOT for the run against WordPress.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
define('WP_ADMIN', true);
require $root . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\NodesScreen;
use Taxmod\WordPress\Rights;

echo "\nThe table and the roles\n";

$table = array_keys(Rights::table());
// D-1693 (2): the right to change many records at once is a data right, so it stands in the table.
check('the table holds the data rights of D-1585, mass change (D-1693) and no process right (D-1632)', $table === ['taxmod_view', 'taxmod_write_data', 'taxmod_model', 'taxmod_configure', 'taxmod_bulk', 'taxmod_app_only'], implode(', ', $table));
check('printing is no right of its own', ! in_array('taxmod_print', $table, true));

// A module's role, as the stock or manufacturing adds its own (D-1632), and what is refused.
add_filter(Rights::ROLES_FILTER, static fn (array $roles): array => $roles + [
    'taxmod_probe_role'   => ['name' => 'Probe', 'rights' => [Rights::VIEW, Rights::WRITE_DATA]],
    'taxmod_probe_app'    => ['name' => 'Probe app', 'rights' => [Rights::VIEW, Rights::APP_ONLY]],
    'taxmod_probe_alien'  => ['name' => 'Probe alien', 'rights' => [Rights::VIEW, 'edit_users']],
    'taxmod_read_only'    => ['name' => 'Taken over', 'rights' => [Rights::VIEW, Rights::MODEL]],
    'probe_no_prefix'     => ['name' => 'No prefix', 'rights' => [Rights::VIEW]],
]);
$roles = Rights::roles();
check('a module adds its role through the filter', ($roles['taxmod_probe_role']['rights'] ?? []) === [Rights::VIEW, Rights::WRITE_DATA]);
check('a module role with «only taxmod», a right without the prefix or a slug without the prefix is refused', ! isset($roles['taxmod_probe_app']) && ! isset($roles['taxmod_probe_alien']) && ! isset($roles['probe_no_prefix']));
check('a module cannot take over a role of the modeller', $roles['taxmod_read_only']['rights'] === [Rights::VIEW]);

delete_option(Rights::ROLES_VERSION_OPTION);
// The role may already stand (a run before): give it a stray taxmod right and a foreign capability either way.
add_role('taxmod_probe_role', 'old probe', ['read' => true]);
get_role('taxmod_probe_role')?->add_cap('taxmod_model');
get_role('taxmod_probe_role')?->add_cap('edit_posts');
$editorBefore = get_role('editor')?->capabilities;
Rights::ensureRoles();

foreach (Rights::roles() as $slug => $role) {
    $role_ = get_role($slug);
    $taxmod = $role_ === null ? [] : array_keys(array_filter($role_->capabilities, static fn (mixed $on, string $cap): bool => $on && str_starts_with($cap, 'taxmod_'), ARRAY_FILTER_USE_BOTH));
    sort($taxmod);
    $want = $role['rights'];
    sort($want);
    check("role $slug carries exactly its rights", $taxmod === $want, implode(', ', $taxmod));
}

check('a right the role does not name is removed from an existing role', empty(get_role('taxmod_probe_role')?->capabilities['taxmod_model']));
check('what is not taxmod stays on an existing role', ! empty(get_role('taxmod_probe_role')?->capabilities['edit_posts']));
check('other roles are not touched', get_role('editor')?->capabilities === $editorBefore);
check('no role carries «only taxmod»', array_filter(Rights::roles(), static fn (array $r): bool => in_array(Rights::APP_ONLY, $r['rights'], true)) === []);
$version = get_option(Rights::ROLES_VERSION_OPTION);
Rights::ensureRoles();
check('a second run with the same roles changes nothing', get_option(Rights::ROLES_VERSION_OPTION) === $version && $version !== '');
check('the roles follow on admin_init, so a module role needs no modeller release', has_action('admin_init', [Rights::class, 'ensureRoles']) !== false);

echo "\nWho holds what\n";

$admin = (int) (get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID'])[0] ?? 1);
$reader = wp_insert_user(['user_login' => '__rights_reader', 'user_pass' => wp_generate_password(), 'role' => 'taxmod_read_only']);
$probe  = wp_insert_user(['user_login' => '__rights_probe', 'user_pass' => wp_generate_password(), 'role' => 'taxmod_probe_role']);
check('test users stand', is_int($reader) && is_int($probe), is_wp_error($reader) ? $reader->get_error_message() : '');

$missing = array_filter($table, static fn (string $r): bool => $r !== Rights::APP_ONLY && ! user_can($admin, $r));
check('the administrator holds every right', $missing === [], implode(', ', $missing));
check('the administrator is no taxmod user by itself', ! user_can($admin, Rights::APP_ONLY));
check('read only: sees', user_can($reader, Rights::VIEW));
check('read only: writes nothing, shapes nothing, configures nothing', ! user_can($reader, Rights::WRITE_DATA) && ! user_can($reader, Rights::MODEL) && ! user_can($reader, Rights::CONFIGURE));
check('a module role: sees and writes — and does not shape the model', user_can($probe, Rights::VIEW) && user_can($probe, Rights::WRITE_DATA) && ! user_can($probe, Rights::MODEL));
check('read only: no manage_options', ! user_can($reader, 'manage_options'));

add_filter(Rights::FILTER, static fn (array $rights): array => $rights + ['taxmod_probe_right' => 'Probe']);
(new ReflectionProperty(Rights::class, 'all'))->setValue(null, null);
check('a module adds its right through the filter, and the administrator holds it', isset(Rights::all()['taxmod_probe_right']) && user_can($admin, 'taxmod_probe_right'));
// Slot 4, 23.12. (#961 first form): a module's right may share its slug with its role («taxmod_purchase», «taxmod_manufacture»).
add_filter(Rights::FILTER, static fn (array $rights): array => $rights + ['taxmod_probe_role' => 'Probe role']);
(new ReflectionProperty(Rights::class, 'all'))->setValue(null, null);
check('a right named like its role: the administrator holds it', user_can($admin, 'taxmod_probe_role'));
$missingAll = array_filter(array_keys(Rights::all()), static fn (string $r): bool => $r !== Rights::APP_ONLY && ! user_can($admin, $r));
check('the administrator holds every right of the modules too', $missingAll === [], implode(', ', $missingAll));
check('the modeller\'s own role slugs are no rights of the administrator', ! user_can($admin, Rights::BULK_ROLE) && ! user_can($admin, Rights::DATA_WRITER_ROLE) && ! user_can($admin, 'taxmod_read_only'));
check('a filtered right without the prefix is ignored', ! isset((static function (): array {
    add_filter(Rights::FILTER, static fn (array $r): array => $r + ['edit_users' => 'no']);
    (new ReflectionProperty(Rights::class, 'all'))->setValue(null, null);

    return Rights::all();
})()['edit_users']));

echo "\nWhat a person sees is what the handler allows (D-1586)\n";

check('a record act needs the right to write data', NodesScreen::rightOf('save_record') === Rights::WRITE_DATA && NodesScreen::rightOf('add_part') === Rights::WRITE_DATA);
check('filtering records needs the right to see', NodesScreen::rightOf('filter_records') === Rights::VIEW);
check('every other act of the node page shapes the model', NodesScreen::rightOf('rename') === Rights::MODEL && NodesScreen::rightOf('add_field') === Rights::MODEL);

$abilities = static fn (string $name, array $input = []): bool => (bool) wp_get_ability($name)?->check_permissions($input);
wp_set_current_user($reader);
check('read only: may read the tree, may not write data or apply', $abilities('taxmod/read-tree', ['root' => 1]) && ! $abilities('taxmod/write-data', ['changes' => []]) && ! $abilities('taxmod/apply', ['changes' => []]));

$actions = ['see' => ['See', Rights::VIEW, 'Prints the labels.'], 'keep' => 'Keep', 'shape' => ['Shape', Rights::MODEL]];
$asking  = ['rights-probe-ask' => ['Ask …', '<span id="rights-probe-dialog"></span>'], 'rights-probe-print' => ['Print …', '<span id="rights-probe-print"></span>', false, Rights::VIEW]];
$bar     = ListPage::bulkBar('rights-probe', 'rights_probe', $actions, '', '', true, $asking);
check('read only: of the bulk actions only seeing is drawn — keep is a mass change, shape a right it lacks (D-1693 (2))', str_contains($bar, 'value="see"') && ! str_contains($bar, 'value="keep"') && ! str_contains($bar, 'value="shape"'));
check('read only: no dialog of the bar — but the one that only sees (printing)', ! str_contains($bar, 'rights-probe-dialog') && ! str_contains($bar, 'ask:rights-probe-ask"') && str_contains($bar, 'rights-probe-print'));
check('read only: and its handler refuses with the same list', ListPage::mayAct($actions, 'see') && ! ListPage::mayAct($actions, 'keep') && ! ListPage::mayAct($actions, 'shape') && ! ListPage::mayAct($actions, 'unknown'));
check('the preview carries the module\'s sentence «what happens» (D-1693 (3))', str_contains($bar, 'data-taxmod-what="Prints the labels."') && str_contains($bar, 'taxmodBulkRows('));

// The server refuses a mass change without the right, whatever the form says (D-1693 (2)).
add_filter('wp_die_handler', static fn (): callable => static function (): never {
    throw new RuntimeException('refused');
});
$refused = static function (array $post): bool {
    $_POST = $post;

    try {
        \Taxmod\WordPress\Admin\Bar::refuseWithoutRight();

        return false;
    } catch (RuntimeException) {
        return true;
    } finally {
        $_POST = [];
    }
};
preg_match('/name="taxmod_bulk_seeing" value="([^"]*)".*?name="taxmod_bulk_signed" value="([^"]*)"/', $bar, $signed);
$form = ['taxmod_bulk_form' => '1', 'taxmod_bulk_seeing' => $signed[1] ?? '', 'taxmod_bulk_signed' => $signed[2] ?? ''];
check('the bar sends its seeing actions signed', ($signed[1] ?? '') === 'see,ask:rights-probe-print');
check('read only: the printing dialog passes the server', ! $refused(['bulk' => 'ask:rights-probe-print', 'action' => 'route'] + $form));
check('read only: a seeing action passes the server', ! $refused($form + ['action' => 'see']));
check('read only: a mass change is refused at the server', $refused($form + ['action' => 'keep']));
check('read only: a widened list does not pass — its signature fails', $refused(['taxmod_bulk_seeing' => 'see,keep'] + $form + ['action' => 'keep']));
check('read only: a row\'s own button through the bar\'s form (no choice) passes', ! $refused(['bulk' => '', 'action' => 'row_route'] + $form));
check('a form that is no bulk bar is not asked', ! $refused(['action' => 'keep']));
check('the server check runs on admin_init for every module', has_action('admin_init', [\Taxmod\WordPress\Admin\Bar::class, 'refuseWithoutRight']) !== false);

global $menu, $submenu;
$menu = $submenu = [];
do_action('admin_menu', '');
$entries = array_map(static fn (array $entry): array => [$entry[2], $entry[1]], $submenu['taxmod'] ?? []);
// The inbox asks purchasing, a right of the stock module (D-1632); without that module it is in no table.
$notTable = array_filter($entries, static fn (array $e): bool => ! isset(Rights::all()[$e[1]]) && $e[1] !== \Taxmod\WordPress\Import\InboxRights::PURCHASE);
check('every entry under the taxmod menu names a right, not manage_options', $notTable === [], wp_json_encode(array_values($notTable)));
$seen = array_values(array_map(static fn (array $e): string => $e[0], array_filter($entries, static fn (array $e): bool => current_user_can($e[1]))));
check('read only: of the modeller\'s entries sees print jobs, not the model, configuration, cleanup, backup, changes or the inbox', in_array('taxmod-print-jobs', $seen, true) && array_intersect($seen, ['taxmod', 'taxmod-settings', 'taxmod-cleanup', 'taxmod-backup', 'taxmod-changes', 'taxmod-inbox']) === [], implode(', ', $seen));

$massChanger = wp_insert_user(['user_login' => '__rights_mass', 'user_pass' => wp_generate_password(), 'role' => 'taxmod_read_only']);
(new WP_User((int) $massChanger))->add_role(Rights::BULK_ROLE);
wp_set_current_user((int) $massChanger);
$bar = ListPage::bulkBar('rights-probe', 'rights_probe', $actions, '', '', true, $asking);
check('the special role «mass change» stacks: keep and the dialog drawn, shape still not', str_contains($bar, 'value="keep"') && str_contains($bar, 'rights-probe-dialog') && ! str_contains($bar, 'value="shape"'));
check('the special role carries see and mass change, and nothing else', Rights::roles()[Rights::BULK_ROLE]['rights'] === [Rights::VIEW, Rights::BULK]);
check('no other shipped role carries mass change', array_filter(Rights::roles(), static fn (array $r, string $slug): bool => $slug !== Rights::BULK_ROLE && in_array(Rights::BULK, $r['rights'], true), ARRAY_FILTER_USE_BOTH) === []);
check('the role is not named like the right — WordPress reads a role name as a capability', Rights::BULK_ROLE !== Rights::BULK);

wp_set_current_user($admin);
$bar = ListPage::bulkBar('rights-probe', 'rights_probe', $actions, '');
check('the administrator: every action drawn', str_contains($bar, 'value="see"') && str_contains($bar, 'value="keep"') && str_contains($bar, 'value="shape"'));
check('the administrator: a mass change passes the server', ! $refused(['taxmod_bulk_form' => '1', 'action' => 'keep']));

echo $bad === 0 ? "\nAll green.\n" : "\n$bad failed.\n";
exit($bad === 0 ? 0 : 1);
