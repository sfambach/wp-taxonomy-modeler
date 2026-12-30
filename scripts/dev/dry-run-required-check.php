<?php declare(strict_types=1);
/**
 * D-1884: a change list that removes or folds data must say dry_run — true or false. Live 29.12.2026 a probe of two merge_record
 * without dry_run merged 88150 into 88212 for real, because a missing dry_run meant «write». And taxmod/write-data dropped a dry_run
 * it was sent, so a probe there wrote too. Checked here: both refuse a merge_record without dry_run and write nothing, both run a
 * dry run whole and roll it back, and dry_run false merges.
 *
 *     php scripts/dev/dry-run-required-check.php [path/to/wordpress]
 *
 * ⚠️ *Each run in its own process, a fresh request as the connector makes one; the model it writes is taken back by undo.*
 *
 * @see src/WordPress/ModelAbilities.php
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

$admin = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
wp_set_current_user((int) ($admin[0] ?? 1));

/** @param array<string, mixed> $input */
function taxmod_apply(array $input): mixed
{
    return wp_get_ability('taxmod/apply')->execute($input);
}

// ---- a run, in its own process: a fresh request, as the connector makes one ------------------------------------------------------
if (($argv[2] ?? '') === 'case') {
    $answer = wp_get_ability((string) $argv[3])->execute(json_decode((string) $argv[4], true));
    echo json_encode(is_wp_error($answer) ? ['error' => $answer->get_error_message()] : $answer), "\n";
    exit(0);
}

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
$stamp = '__dr' . wp_generate_password(6, false);

$setup = taxmod_apply(['changes' => [
    ['op' => 'create_node', 'name' => $stamp . ' Dublette', 'parent' => (string) $model, 'ref' => 'knoten'],
    ['op' => 'add_field', 'node' => '@knoten', 'target' => (string) $text, 'name' => 'Bezeichnung', 'ref' => 'feld'],
    ['op' => 'create_record', 'node' => '@knoten', 'ref' => 'into', 'values' => ['@feld' => 'gleich']],
    ['op' => 'create_record', 'node' => '@knoten', 'ref' => 'from', 'values' => ['@feld' => 'gleich']],
]]);

if (is_wp_error($setup)) {
    fwrite(STDERR, 'Setup refused: ' . $setup->get_error_message() . "\n");
    exit(1);
}

$ids = $setup['refs'];

/** Both records, their rows and the journal — what a refused call and a dry run must leave as they found them. */
$state = static function () use ($wpdb, $ids): string {
    $saetze = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}taxmod_node_records WHERE id IN (%d, %d) ORDER BY id", $ids['into'], $ids['from']), ARRAY_A);
    $werte  = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}taxmod_relation_records WHERE node_record_id IN (%d, %d) ORDER BY id", $ids['into'], $ids['from']), ARRAY_A);
    $akte   = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}taxmod_changelog");

    return md5((string) json_encode([$saetze, $werte, $akte]));
};

$run = static function (string $ability, array $input) use ($root): array {
    $cmd  = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($root) . ' case ' . escapeshellarg($ability) . ' ' . escapeshellarg((string) json_encode($input)) . ' 2>&1';
    $out  = trim((string) shell_exec($cmd));
    $last = substr($out, (int) strrpos("\n" . $out, "\n"));

    return (array) (json_decode($last, true) ?? ['raw' => substr($out, 0, 300)]);
};

$merge  = [['op' => 'merge_record', 'from' => (string) $ids['from'], 'into' => (string) $ids['into']]];
$vorher = $state();

foreach (['taxmod/apply', 'taxmod/write-data'] as $ability) {
    $ohne = $run($ability, ['changes' => $merge]);
    check($ability . ': merge_record without dry_run is refused', str_contains((string) ($ohne['error'] ?? ''), 'dry_run must be stated'), substr((string) json_encode($ohne), 0, 300));
    check('… and writes nothing', $state() === $vorher, substr((string) json_encode($ohne), 0, 300));

    $probe = $run($ability, ['changes' => $merge, 'dry_run' => true]);
    check($ability . ': a dry run of merge_record fits and says written false', ($probe['fits'] ?? null) === true && ($probe['written'] ?? null) === false, substr((string) json_encode($probe), 0, 300));
    check('… and leaves both records, their values and the journal as they were', $state() === $vorher, substr((string) json_encode($probe), 0, 300));
}

$ohneHart = $run('taxmod/write-data', ['changes' => [['op' => 'set_values', 'record' => (string) $ids['into'], 'values' => [(string) $ids['feld'] => 'gleich']]]]);
check('a list without a hard op still needs no dry_run', ! isset($ohneHart['error']), substr((string) json_encode($ohneHart), 0, 300));

$echt = $run('taxmod/write-data', ['changes' => $merge, 'dry_run' => false]);
check('dry_run false merges for real (one change number)', ! isset($echt['error']) && (int) ($echt['act'] ?? 0) > 0, substr((string) json_encode($echt), 0, 300));

// Clean up: the merge, then the set-up — and the labels the undo keeps for the undo of the undo (id-space-check, Prüftor 08.12.).
$labels = array_map('intval', array_merge(
    $wpdb->get_col($wpdb->prepare("SELECT label_id FROM {$wpdb->prefix}taxmod_nodes WHERE id = %d", $ids['knoten'])) ?: [],
    $wpdb->get_col($wpdb->prepare("SELECT label_id FROM {$wpdb->prefix}taxmod_relations WHERE id = %d", $ids['feld'])) ?: []
));
$undone = [];

foreach ([(int) ($echt['act'] ?? 0) ?: null, (int) ($ohneHart['act'] ?? 0) ?: null, $setup['act'] ?? null] as $act) {
    if ($act !== null) {
        $undo = taxmod_apply(['changes' => [['op' => 'undo_act', 'act' => (int) $act]]]);
        check('clean-up: act ' . $act . ' taken back', ! is_wp_error($undo), is_wp_error($undo) ? $undo->get_error_message() : '');
        $undone[] = (int) $act;
    }
}

// The undo notes «act undone» without a version; version-check would name it when it runs after this check (PR #849).
if ($undone !== []) {
    $slots = implode(',', array_fill(0, count($undone), '%d'));
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}taxmod_changelog WHERE what = 'act undone' AND owner_kind = 'installation' AND owner_id IN ({$slots})", ...$undone));
}

$labels = array_values(array_filter($labels, static fn (int $id): bool => $id > 0));

if ($labels !== []) {
    $slots    = implode(',', array_fill(0, count($labels), '%d'));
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
}

echo $bad === 0 ? "dry-run-required-check: all green\n" : "dry-run-required-check: {$bad} red\n";
exit($bad === 0 ? 0 : 1);
