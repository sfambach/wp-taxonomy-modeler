<?php declare(strict_types=1);
/**
 * An act of taxmod/apply stands whole or not at all — also when it is refused, cut off by the time limit, or when something inside
 * it would commit (08.12.2026: dry runs left two positions at revision 43770 after a refusal and a 60-s timeout).
 *
 *     php scripts/dev/act-rollback-check.php [path/to/wordpress]
 *
 * ⚠️ *Not under the no-write clamp: it is the act's own transaction that is checked, and the clamp would take its place. Each case
 * runs in a process of its own (a cut-off act ends its process); the model it writes on is one act and is taken back at the end.*
 *
 * @see src/WordPress/Persistence/Transaction.php
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

// ⚠️ *Earth 19.12.: in a web request WordPress's fatal handler — the first shutdown function — shows its error page and ends in
// wp_die(), and no later shutdown function runs. In this CLI child it shows none, so the case «timeout-page» puts a stand-in for
// it in first place: the default page's filter, then exit, as display_default_error_template() does (Review #868).*
if (($argv[2] ?? '') === 'case' && ($argv[3] ?? '') === 'timeout-page') {
    register_shutdown_function(static function (): void {
        $error = error_get_last();

        if (is_array($error) && $error['type'] === E_ERROR && function_exists('apply_filters')) {
            apply_filters('wp_php_error_message', '<p>There has been a critical error on this website.</p>', $error);
            exit;
        }
    });
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

$admin = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
wp_set_current_user((int) ($admin[0] ?? 1));

/** @param array<string, mixed> $input */
function taxmod_apply(array $input): mixed
{
    return wp_get_ability('taxmod/apply')->execute($input + ['dry_run' => false]);
}

/** @param array<string, int> $ids */
function parts_list(array $ids, int $n, bool $dry, bool $refuseAtEnd): array
{
    $teile = [];

    for ($i = 1; $i <= $n; $i++) {
        $teile['p' . $i] = [(string) $ids['menge_feld'] => ['0' => [(string) $ids['zahl_feld'] => 'x' . $i]]];
    }

    $changes = [['op' => 'set_values', 'record' => (string) $ids['halter_satz'], 'values' => [(string) $ids['teile_feld'] => $teile]]];

    if ($refuseAtEnd) {
        $changes[] = ['op' => 'set_values', 'record' => '999999999', 'values' => []];
    }

    return ['changes' => $changes, 'dry_run' => $dry];
}

// ---- a case, in its own process -----------------------------------------------------------------------------------------------
if (($argv[2] ?? '') === 'case') {
    global $wpdb;
    $case = (string) $argv[3];
    $ids  = json_decode((string) $argv[4], true);
    $seen = 0;

    // Cut off after the second new part: the time limit strikes inside the act, as live on Strato.
    if (str_starts_with($case, 'timeout')) {
        // As a web request (Earth 19.12.): nothing printed before the fatal, so WordPress's handler shows its page and ends in
        // wp_die() — the error goes to the log (stderr here), not to the output.
        ini_set('display_errors', '0');
        ini_set('log_errors', '1');
        add_filter('query', static function (mixed $sql) use (&$seen): mixed {
            if (is_string($sql) && str_contains($sql, 'INSERT INTO `' . $GLOBALS['wpdb']->prefix . 'taxmod_node_records`') && ++$seen === 2) {
                set_time_limit(1);
                for ($x = 0; ; $x++) {
                    // busy until «Maximum execution time exceeded»
                }
            }

            return $sql;
        });
        // Another plugin's shutdown work that commits (a table made on first use) — it must find nothing open.
        add_action('shutdown', static function (): void {
            $GLOBALS['wpdb']->query('CREATE TABLE IF NOT EXISTS ' . $GLOBALS['wpdb']->prefix . 'taxmod_rollback_probe (id int)');
            $GLOBALS['wpdb']->query('DROP TABLE IF EXISTS ' . $GLOBALS['wpdb']->prefix . 'taxmod_rollback_probe');
        });
    }

    // Something inside the act that would commit it in part (DDL on first use).
    if ($case === 'ddl') {
        add_filter('query', static function (mixed $sql) use (&$seen): mixed {
            if (is_string($sql) && str_contains($sql, 'INSERT INTO `' . $GLOBALS['wpdb']->prefix . 'taxmod_node_records`') && ++$seen === 1) {
                $GLOBALS['wpdb']->query('CREATE TABLE IF NOT EXISTS ' . $GLOBALS['wpdb']->prefix . 'taxmod_rollback_probe (id int)');
            }

            return $sql;
        });
    }

    $answer = taxmod_apply(parts_list($ids, 5, in_array($case, ['refuse', 'timeout-dry', 'timeout-page'], true), str_starts_with($case, 'refuse')));
    $wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'taxmod_rollback_probe');
    echo json_encode(is_wp_error($answer) ? ['error' => $answer->get_error_message()] : $answer), "\n";
    exit(0);
}

// ---- the run --------------------------------------------------------------------------------------------------------------------
global $wpdb;
$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $bad;
    echo ($passed ? '  OK   ' : '  FAIL ') . $what . ($passed || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $passed ? 0 : 1;
}

$model = (int) $wpdb->get_var($wpdb->prepare(
    "SELECT n.id FROM {$wpdb->prefix}taxmod_nodes_named n WHERE n.name = %s AND n.parent_node_id = 1",
    'Model'
));
$text  = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}taxmod_nodes_named WHERE name = %s AND parent_node_id = 408", 'Text'));
$stamp = '__rb' . wp_generate_password(6, false);

$setup = taxmod_apply(['changes' => [
    ['op' => 'create_node', 'name' => $stamp . ' Halter', 'parent' => $model, 'ref' => 'halter'],
    ['op' => 'create_node', 'name' => $stamp . ' Teil', 'parent' => $model, 'ref' => 'teil'],
    ['op' => 'create_node', 'name' => $stamp . ' Menge', 'parent' => $model, 'ref' => 'menge'],
    ['op' => 'add_field', 'node' => '@halter', 'target' => '@teil', 'name' => 'Teile', 'kind' => 'composition', 'multiplicity' => '0..*', 'ref' => 'teile_feld'],
    ['op' => 'add_field', 'node' => '@teil', 'target' => '@menge', 'name' => 'Menge', 'kind' => 'composition', 'multiplicity' => '0..1', 'ref' => 'menge_feld'],
    ['op' => 'add_field', 'node' => '@menge', 'target' => $text, 'name' => 'Zahl', 'ref' => 'zahl_feld'],
    ['op' => 'create_record', 'node' => '@halter', 'ref' => 'halter_satz'],
]]);

if (is_wp_error($setup)) {
    fwrite(STDERR, 'Setup refused: ' . $setup->get_error_message() . "\n");
    exit(1);
}

$ids   = $setup['refs'];
$count = static fn (): int => (int) $wpdb->get_var($wpdb->prepare(
    "SELECT COUNT(*) FROM {$wpdb->prefix}taxmod_node_records WHERE node_id IN (%d, %d)",
    $ids['teil'],
    $ids['menge']
));
$journal = static fn (): int => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}taxmod_changelog");

$run = static function (string $case) use ($root, $ids): string {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($root) . ' case ' . escapeshellarg($case) . ' ' . escapeshellarg((string) json_encode($ids)) . ' 2>&1';

    return (string) shell_exec($cmd);
};

$cases = [
    'refuse'       => 'a dry run refused at its last change leaves no part and no change number',
    'refuse-real'  => 'a real run refused at its last change leaves no part and no change number',
    'timeout-dry'  => 'a dry run cut off by the time limit leaves no part, even when a shutdown hook commits',
    'timeout-page' => 'a dry run cut off while WordPress shows its error page and exits leaves no part',
    'timeout-real' => 'a real run cut off by the time limit leaves no part and no change number (all or nothing)',
    'ddl'          => 'a statement inside the act that would commit is refused, and the act leaves no part and no change number',
];

foreach ($cases as $case => $what) {
    $before  = [$count(), $journal()];
    $out     = $run($case);
    $after   = [$count(), $journal()];
    $detail  = sprintf('parts %d → %d, journal %d → %d; %s', $before[0], $after[0], $before[1], $after[1], substr(trim($out), 0, 300));
    check($what, $before === $after, $detail);

    if ($case === 'ddl') {
        check('… and the refusal names the statement', str_contains($out, 'would commit the act in part'), substr(trim($out), 0, 300));
    }

    if ($case === 'timeout-page') {
        check('… and the act itself rolled back before the error page ended the process', str_contains($out, 'rolled back whole'), substr(trim($out), 0, 300));
    }

    if ($case === 'timeout-dry') {
        check('… and the process really was cut off', str_contains($out, 'Maximum execution time'), substr(trim($out), 0, 300));
        // Earth 19.12.: WordPress's fatal handler ends with wp_die() in a shutdown function, before the shutdown action.
        check('… and the act itself rolled back (not only the closing connection)', str_contains($out, 'rolled back whole'), substr(trim($out), 0, 300));
    }
}

// A dry run that fits still says so and still writes nothing; a real run still writes.
$before = $count();
$fits   = taxmod_apply(parts_list($ids, 3, true, false));
check('a fitting dry run answers fits and writes nothing', ! is_wp_error($fits) && ($fits['fits'] ?? null) === true && $count() === $before);
$real = taxmod_apply(parts_list($ids, 3, false, false));
check('a real run writes its parts (3 parts, 3 quantities)', ! is_wp_error($real) && $count() === $before + 6, is_wp_error($real) ? $real->get_error_message() : '');

// Clean up: the real run, then the model — and the labels of its nodes and fields, which an undo keeps for the undo of the undo
// (id-space-check counts them as orphans otherwise; Prüftor 08.12.).
$labels = array_map('intval', array_merge(
    $wpdb->get_col($wpdb->prepare("SELECT label_id FROM {$wpdb->prefix}taxmod_nodes WHERE id IN (%d, %d, %d)", $ids['halter'], $ids['teil'], $ids['menge'])) ?: [],
    $wpdb->get_col($wpdb->prepare("SELECT label_id FROM {$wpdb->prefix}taxmod_relations WHERE id IN (%d, %d, %d)", $ids['teile_feld'], $ids['menge_feld'], $ids['zahl_feld'])) ?: []
));

foreach ([$real['act'] ?? null, $setup['act'] ?? null] as $act) {
    if ($act !== null) {
        $undo = taxmod_apply(['changes' => [['op' => 'undo_act', 'act' => (int) $act]]]);
        check('clean-up: act ' . $act . ' taken back', ! is_wp_error($undo), is_wp_error($undo) ? $undo->get_error_message() : '');
    }
}

// The undo notes «act undone» in the change book, without a version: left there, version-check names it as unexplained
// whenever it runs after this check (Grenzlauf order, PR #849). Not under the clamp, so the check takes its notes back itself.
$undone = array_values(array_filter([(int) ($real['act'] ?? 0), (int) ($setup['act'] ?? 0)]));

if ($undone !== []) {
    $wpdb->query($wpdb->prepare(
        "DELETE FROM {$wpdb->prefix}taxmod_changelog WHERE what = 'act undone' AND owner_kind = 'installation' AND owner_id IN (" . implode(',', array_fill(0, count($undone), '%d')) . ')',
        ...$undone
    ));
    check('clean-up: no «act undone» note of this run is left', (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}taxmod_changelog WHERE what = 'act undone' AND owner_id IN (" . implode(',', array_fill(0, count($undone), '%d')) . ')',
        ...$undone
    )) === 0);
}

$labels = array_values(array_filter($labels, static fn (int $id): bool => $id > 0));

if ($labels !== []) {
    $slots   = implode(',', array_fill(0, count($labels), '%d'));
    $verwaist = array_map('intval', $wpdb->get_col($wpdb->prepare(
        "SELECT l.id FROM {$wpdb->prefix}taxmod_labels l WHERE l.id IN ({$slots})
           AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}taxmod_nodes n WHERE n.label_id = l.id)
           AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}taxmod_relations r WHERE r.label_id = l.id)",
        ...$labels
    )) ?: []);

    if ($verwaist !== []) {
        $slots = implode(',', array_fill(0, count($verwaist), '%d'));
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}taxmod_label_texts WHERE label_id IN ({$slots})", ...$verwaist));
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}taxmod_labels WHERE id IN ({$slots})", ...$verwaist));
    }

    check('clean-up: the labels of the model are gone', count($verwaist) === count($labels), count($verwaist) . ' of ' . count($labels));
}

echo $bad === 0 ? "act-rollback-check: all green\n" : "act-rollback-check: {$bad} red\n";
exit($bad === 0 ? 0 : 1);
