<?php declare(strict_types=1);
/**
 * A dry run of taxmod/apply that creates a node and moves a record under it writes nothing — and the node made in the list is
 * found by the ops after it (live 19.12.2026, Kabel: a dry run with create_node «Draht und Litze», move_record and set_values of
 * #45733 answered «No node 149000112105» at the next move to «@draht», and #45733 stood moved and renamed afterwards).
 *
 *     php scripts/dev/dry-run-new-node-check.php [path/to/wordpress]
 *
 * ⚠️ *Not under the no-write clamp: the act's own transaction is what is checked, and the clamp would take its place. The model it
 * writes is taken back by undo at the end, as in act-rollback-check.*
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
    return wp_get_ability('taxmod/apply')->execute($input + ['dry_run' => false]);
}

// ---- a run, in its own process: a fresh request, as the connector makes one ------------------------------------------------------
if (($argv[2] ?? '') === 'case') {
    $answer = taxmod_apply(json_decode((string) $argv[3], true));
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
$stamp = '__dn' . wp_generate_password(6, false);

$setup = taxmod_apply(['changes' => [
    ['op' => 'create_node', 'name' => $stamp . ' Kabel', 'parent' => (string) $model, 'ref' => 'kabel'],
    ['op' => 'add_field', 'node' => '@kabel', 'target' => (string) $text, 'name' => 'Bezeichnung', 'ref' => 'feld'],
    ['op' => 'create_record', 'node' => '@kabel', 'ref' => 'satz', 'values' => ['@feld' => 'alt']],
]]);

if (is_wp_error($setup)) {
    fwrite(STDERR, 'Setup refused: ' . $setup->get_error_message() . "\n");
    exit(1);
}

$ids = $setup['refs'];

/** Where the record stands and every value row it has — what a dry run must leave as it found it. */
$state = static function () use ($wpdb, $ids, $stamp): string {
    $knoten = $wpdb->get_var($wpdb->prepare("SELECT node_id FROM {$wpdb->prefix}taxmod_node_records WHERE id = %d", $ids['satz']));
    $werte  = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}taxmod_relation_records WHERE node_record_id = %d ORDER BY id", $ids['satz']), ARRAY_A);
    $neu    = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}taxmod_nodes_named WHERE name = %s", $stamp . ' Draht'));

    return md5((string) json_encode([$knoten, $werte, $neu]));
};
$journal = static fn (): int => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}taxmod_changelog");

$liste = static fn (bool $dry, bool $refuse): array => [
    'dry_run' => $dry,
    'changes' => [
        ['op' => 'create_node', 'name' => $stamp . ' Draht', 'parent' => (string) $ids['kabel'], 'ref' => 'draht'],
        ['op' => 'move_record', 'record' => (string) $ids['satz'], 'node' => '@draht'],
        ['op' => 'set_values', 'record' => (string) $ids['satz'], 'values' => [(string) $ids['feld'] => 'neu']],
        ...($refuse ? [['op' => 'set_values', 'record' => '999999999', 'values' => []]] : []),
    ],
];

$run = static function (array $input) use ($root): array {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($root) . ' case ' . escapeshellarg((string) json_encode($input)) . ' 2>&1';
    $out = trim((string) shell_exec($cmd));
    $last = substr($out, (int) strrpos("\n" . $out, "\n"));

    return (array) (json_decode($last, true) ?? ['raw' => substr($out, 0, 300)]);
};

$vorher = [$state(), $journal()];
$a      = $run($liste(true, false));
check('a dry run finds the node it made for the ops after it (fits)', ($a['fits'] ?? null) === true, substr((string) json_encode($a), 0, 300));
check('… and leaves the record, its values and the nodes as they were, with no change number', [$state(), $journal()] === $vorher, substr((string) json_encode($a), 0, 300));

$b = $run($liste(true, true));
check('a dry run refused at its last change answers fits false', ($b['fits'] ?? null) === false, substr((string) json_encode($b), 0, 300));
check('… and leaves the record, its values and the nodes as they were, with no change number', [$state(), $journal()] === $vorher, substr((string) json_encode($b), 0, 300));

$echt = taxmod_apply($liste(false, false));
check('the real run moves the record under the node it made', ! is_wp_error($echt) && (int) $wpdb->get_var($wpdb->prepare("SELECT node_id FROM {$wpdb->prefix}taxmod_node_records WHERE id = %d", $ids['satz'])) === (int) ($echt['refs']['draht'] ?? -1), is_wp_error($echt) ? $echt->get_error_message() : '');

// Clean up: the real run, then the set-up — and the labels the undo keeps for the undo of the undo (id-space-check, Prüftor 08.12.).
$knoten = array_values(array_filter([(int) $ids['kabel'], (int) (is_wp_error($echt) ? 0 : ($echt['refs']['draht'] ?? 0))]));
$labels = array_map('intval', array_merge(
    $wpdb->get_col("SELECT label_id FROM {$wpdb->prefix}taxmod_nodes WHERE id IN (" . implode(',', $knoten) . ')') ?: [],
    $wpdb->get_col($wpdb->prepare("SELECT label_id FROM {$wpdb->prefix}taxmod_relations WHERE id = %d", $ids['feld'])) ?: []
));
$undone = [];

foreach ([is_wp_error($echt) ? null : ($echt['act'] ?? null), $setup['act'] ?? null] as $act) {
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

echo $bad === 0 ? "dry-run-new-node-check: all green\n" : "dry-run-new-node-check: {$bad} red\n";
exit($bad === 0 ? 0 : 1);
