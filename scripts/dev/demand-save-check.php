<?php declare(strict_types=1);
/**
 * The demands of a record choice against a real database ([D-1642](../../docs/NewConcept/90-decision-log.md) step 2): `vorgaben_feld`
 * at the use site names the list of the row that takes the demands; the chips are the key values of the guide record (`composed_of`,
 * D-1540) with their group's rule; the search under chips with a rule finds what fits the guide (fittingKeyValuesOf); one save writes
 * the choice and its demands as one act, its undo takes both back, and a demand dropped with the save goes with it (D-1611).
 *
 *     php scripts/dev/demand-save-check.php [path/to/wordpress]
 *
 * ```mermaid
 * flowchart LR
 *   W["__dk Position: Teil → A, Vorgaben"] --> C["chips of A: Höhe 5 mm · Bauform gerade"]
 *   C --> S["search Höhe any → A, B"]
 *   S --> F["save: Teil B + Vorgabe Höhe any — one act"]
 *   F --> U["undo: Teil A, no Vorgabe"]
 * ```
 *
 * @see docs/NewConcept/90-decision-log.md D-1642
 */

define('WP_ADMIN', true);
define('WP_USE_THEMES', false);
define('DOING_AJAX', true);

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

require $root . '/wp-load.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/lib/no-write.php';

use Taxmod\Core\Model\Branch;
use Taxmod\Core\Model\Type\DecimalType;
use Taxmod\Core\Model\Type\IntType;
use Taxmod\Core\Model\Type\TextType;
use Taxmod\WordPress\Admin\NodesScreen;
use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;
use Taxmod\WordPress\Persistence\WpdbRecordRepository;

final class DemandStop extends RuntimeException
{
}

$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $bad;
    echo ($passed ? '  OK   ' : '  FAIL ') . $what . ($passed || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $passed ? 0 : 1;
}

$admin = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
wp_set_current_user((int) ($admin[0] ?? 1));

$plugin = (new ReflectionClass(\Taxmod\WordPress\Plugin::class))->newInstanceWithoutConstructor();
(new ReflectionProperty($plugin, 'file'))->setValue($plugin, dirname(__DIR__, 2) . '/wp-taxonomy-modeler.php');
$model  = (new ReflectionMethod($plugin, 'frameworkNodes'))->invoke($plugin)->rootOf(Branch::Model);
$typen  = (new WpdbNodeRepository())->byImplementations([TextType::class, IntType::class, DecimalType::class]);
$text   = $typen[TextType::class]?->id ?? 0;
$ganz   = $typen[IntType::class]?->id ?? 0;
$zahl   = $typen[DecimalType::class]?->id ?? 0;
$apply  = static fn (array $changes): mixed => wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => $changes]);

echo "== Wiese ==\n";

$built = $apply([
    ['op' => 'create_node', 'ref' => 'g', 'name' => '__dk Taster', 'parent' => $model->id],
    ['op' => 'add_field', 'ref' => 'name', 'node' => '@g', 'target' => $text, 'name' => '__dk Name', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'hoehe', 'node' => '@g', 'target' => $text, 'name' => '__dk Höhe', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'form', 'node' => '@g', 'target' => $text, 'name' => '__dk Bauform', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'set_list', 'node' => '@g', 'field' => '@name', 'attribute' => 'summary_fields', 'members' => ['@hoehe', '@form']],
    ['op' => 'create_record', 'ref' => 'a', 'node' => '@g', 'values' => ['@hoehe' => '5 mm', '@form' => 'gerade']],
    ['op' => 'create_record', 'ref' => 'b', 'node' => '@g', 'values' => ['@hoehe' => '7 mm', '@form' => 'gerade']],
    ['op' => 'create_record', 'ref' => 'c', 'node' => '@g', 'values' => ['@hoehe' => '5 mm', '@form' => 'abgewinkelt']],
    ['op' => 'create_node', 'ref' => 'd', 'name' => '__dk Vorgabe', 'parent' => $model->id],
    ['op' => 'add_field', 'ref' => 'kennwert', 'node' => '@d', 'target' => $ganz, 'name' => '__dk Kennwert', 'kind' => 'composition', 'multiplicity' => '1..1'],
    ['op' => 'set_setting', 'node' => $ganz, 'field' => '@kennwert', 'attribute' => 'renderer', 'value' => 'field-choice'],
    ['op' => 'add_field', 'ref' => 'regel', 'node' => '@d', 'target' => $text, 'name' => '__dk Regel', 'kind' => 'composition', 'multiplicity' => '1..1'],
    ['op' => 'set_setting', 'node' => $text, 'field' => '@regel', 'attribute' => 'renderer', 'value' => 'substitute-rule-choice'],
    ['op' => 'add_field', 'ref' => 'wert', 'node' => '@d', 'target' => $zahl, 'name' => '__dk Wert', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'create_node', 'ref' => 'p', 'name' => '__dk Position', 'parent' => $model->id],
    // *Ein Feld auf ganz `Model` sucht beim Rand (D-958) — wie «Part» auf die Bauteile ab 500 Sätzen (D-1587); nur dort stehen Chips.*
    ['op' => 'add_field', 'ref' => 'teil', 'node' => '@p', 'target' => $model->id, 'name' => '__dk Teil', 'kind' => 'aggregation', 'multiplicity' => '1..1'],
    ['op' => 'add_field', 'ref' => 'vorgaben', 'node' => '@p', 'target' => '@d', 'name' => '__dk Vorgaben', 'kind' => 'composition', 'multiplicity' => '0..*'],
    ['op' => 'set_list', 'node' => '@p', 'field' => '@teil', 'attribute' => 'vorgaben_feld', 'members' => ['@vorgaben']],
    ['op' => 'create_record', 'ref' => 'p1', 'node' => '@p', 'values' => ['@teil' => '@a']],
]);

check('the test model is built', is_array($built), is_wp_error($built) ? $built->get_error_message() : wp_json_encode($built));

if (! is_array($built)) {
    echo "\ndemand-save-check: {$bad} failed\n";
    exit(1);
}

$r       = $built['refs'];
$screen  = $plugin->screen();
$editor  = $plugin->editor();
$records = new WpdbRecordRepository();

add_filter('wp_die_ajax_handler', static fn (): callable => static function (): never {
    throw new DemandStop('json');
});
add_filter('wp_redirect', static function (): never {
    throw new DemandStop('redirect');
});

$send = static function (string $hook, array $request, bool $get = false): string {
    $_GET     = $get ? $request : [];
    $_POST    = $get ? [] : $request;
    $_REQUEST = $request;
    ob_start();

    try {
        do_action($hook);
    } catch (DemandStop) {
        // The act is through; what it said is in the buffer.
    }

    return (string) ob_get_clean();
};

echo "\n== the demand's fields and the chips ==\n";

$felder = (new ReflectionProperty($screen, 'rendering'))->getValue($screen)->demandFieldsOf(array_values($editor->fieldsOf((int) $r['d'])));
check('a demand\'s key field, rule and value are found by their renderers and type, not by name', $felder === ['field' => (int) $r['kennwert'], 'rule' => (int) $r['regel'], 'value' => (int) $r['wert']], wp_json_encode($felder));

$chips = (new ModelDoor())->demandChipsOf((int) $r['a']);
check('the chips are the key values of the guide, with the group\'s rule', array_map(static fn (array $c): array => [$c['field'], $c['word'], $c['rule']], $chips) === [[(int) $r['hoehe'], '5 mm', 'equal'], [(int) $r['form'], 'gerade', 'equal']], wp_json_encode($chips));

$antwort = json_decode($send('admin_post_' . NodesScreen::RECORD_DEMANDS_ACTION, [
    'action'      => NodesScreen::RECORD_DEMANDS_ACTION,
    '_ajax_nonce' => wp_create_nonce(NodesScreen::RECORD_DEMANDS_ACTION),
    'guide'       => (string) $r['a'],
    'holder'      => (string) $r['p1'],
    'demands'     => (string) $r['vorgaben'],
], true), true);
check('the dialog\'s chips come with their names and the demand\'s fields', ($antwort['data']['chips'][0]['name'] ?? '') === '__dk Höhe' && ($antwort['data']['fields'] ?? null) === $felder, wp_json_encode($antwort));

$ohne = json_decode($send('admin_post_' . NodesScreen::RECORD_DEMANDS_ACTION, [
    'action'  => NodesScreen::RECORD_DEMANDS_ACTION,
    'guide'   => (string) $r['a'],
    'demands' => (string) $r['vorgaben'],
], true), true);
check('without the nonce nothing is said', ($ohne['success'] ?? true) === false, wp_json_encode($ohne));

$gezeichnet = $screen->recordEditor((int) $r['p1'], admin_url('admin.php?page=taxmod'));
check('the chooser carries its list for the demands and its guide', str_contains($gezeichnet, 'data-browse-demands="' . $r['vorgaben'] . '"') && str_contains($gezeichnet, 'data-browse-guide="' . $r['a'] . '"'), substr($gezeichnet, 0, 400));

// Live-Check 02.12.: in the parts list of a revision the position is a row of a table — there the attributes were missing.
$tabelle = $apply([
    ['op' => 'create_node', 'ref' => 'rev', 'name' => '__dk Revision', 'parent' => $model->id],
    ['op' => 'add_field', 'ref' => 'positionen', 'node' => '@rev', 'target' => (int) $r['p'], 'name' => '__dk Positionen', 'kind' => 'composition', 'multiplicity' => '0..*'],
    ['op' => 'create_record', 'ref' => 'r1', 'node' => '@rev'],
]);
$zeile = is_array($tabelle) ? $screen->entries()->createPart((int) $tabelle['refs']['r1'], (int) $tabelle['refs']['positionen']) : null;

if ($zeile !== null) {
    $screen->entries()->put($zeile->id, (int) $r['teil'], \Taxmod\Core\Model\TypedValue::ofRecordReference((int) $r['a']));
}

$inTabelle = $zeile === null ? '' : $screen->recordEditor((int) $tabelle['refs']['r1'], admin_url('admin.php?page=taxmod'));
check('… also in a row of a table (the parts list of a revision)', str_contains($inTabelle, '[' . $zeile?->id . '][' . $r['teil'] . ']') && str_contains($inTabelle, 'data-browse-demands="' . $r['vorgaben'] . '"'), is_wp_error($tabelle) ? $tabelle->get_error_message() : (string) strlen($inTabelle));

echo "\n== the search under chips with a rule ==\n";

$suche = static fn (array $demands): array => array_map(static fn (array $hit): int => (int) $hit['id'], json_decode($send('admin_post_' . NodesScreen::RECORD_SEARCH_ACTION, [
    'action'        => NodesScreen::RECORD_SEARCH_ACTION,
    '_taxmod_nonce' => wp_create_nonce(NodesScreen::RECORD_SEARCH_ACTION),
    '_wp_http_referer' => '/wp-admin/',
    'term'          => '',
    'guide'         => (string) $r['a'],
    'demands'       => $demands,
], true), true)['data'] ?? []);

$alle = $suche([]);
sort($alle);
check('without a demand only the guide fits', $alle === [(int) $r['a']], wp_json_encode($alle));
$hoehe = $suche([(string) $r['hoehe'] => 'ignore']);
sort($hoehe);
check('«Höhe any» finds every height of the same form', $hoehe === [(int) $r['a'], (int) $r['b']], wp_json_encode($hoehe));
$form = $suche([(string) $r['form'] => 'ignore']);
sort($form);
check('«Bauform any» finds every form of the same height', $form === [(int) $r['a'], (int) $r['c']], wp_json_encode($form));

echo "\n== one save, one act ==\n";

global $wpdb;
$p      = $wpdb->prefix . 'taxmod_';
$action = (string) (new ReflectionClass(NodesScreen::class))->getConstant('ACTION');
$values = (string) (new ReflectionClass(NodesScreen::class))->getConstant('VALUE_FIELD');
$teile  = static function () use ($records, $r): array {
    $out = [];

    foreach ($records->valuesOf((int) $r['p1']) as $zeile) {
        if ($zeile->relationId === (int) $r['vorgaben'] && $zeile->value->reference !== null) {
            $out[] = (int) $zeile->value->reference;
        }
    }

    return $out;
};
$teil = static function () use ($records, $r): int {
    foreach ($records->valuesOf((int) $r['p1']) as $zeile) {
        if ($zeile->relationId === (int) $r['teil']) {
            return (int) $zeile->value->reference;
        }
    }

    return 0;
};
$speichern = static fn (array $submitted): string => $send('admin_post_' . $action, [
    'action'         => $action,
    'do'             => 'save_record',
    'id'             => (string) $r['p'],
    'node_record_id' => (string) $r['p1'],
    '_taxmod_nonce'  => wp_create_nonce($action . '_' . $r['p']),
    $values          => [(string) $r['p1'] => $submitted],
]);

$marke = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$p}changelog");
$speichern([(string) $r['teil'] => (string) $r['b'], (string) $r['vorgaben'] => ['neu1' => [(string) $r['kennwert'] => (string) $r['hoehe'], (string) $r['regel'] => 'ignore']]]);
$akte  = array_values(array_unique(array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT change_group_id FROM {$p}changelog WHERE id > %d", $marke)))));
$neue  = $teile();
$werte = $neue === [] ? [] : $records->valuesOf($neue[0]);

check('the save chose the new material', $teil() === (int) $r['b'], (string) $teil());
check('… and wrote its demand «Höhe any»', count($neue) === 1 && in_array((int) $r['hoehe'], array_map(static fn ($z): int => (int) ($z->value->int ?? 0), $werte), true)
    && in_array('ignore', array_map(static fn ($z): string => (string) ($z->value->text ?? ''), $werte), true), wp_json_encode($neue));
check('material and demand are one act', count($akte) === 1, wp_json_encode($akte));

$undo = count($akte) === 1 ? $apply([['op' => 'undo_act', 'act' => $akte[0]]]) : null;
check('its undo takes back both (D-1611)', is_array($undo) && $teil() === (int) $r['a'] && $teile() === [], wp_json_encode([$undo, $teil(), $teile()]));

echo "\n== a dropped demand goes with the save ==\n";

$speichern([(string) $r['vorgaben'] => ['neu1' => [(string) $r['kennwert'] => (string) $r['form'], (string) $r['regel'] => 'ignore']]]);
$stand = $teile();
check('the demand stands', count($stand) === 1, wp_json_encode($stand));
$marke = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$p}changelog");
$speichern([(string) $r['teil'] => (string) $r['a'], (string) $r['vorgaben'] => [(string) ($stand[0] ?? 0) => [NodesScreen::DROP_PART => '1']]]);
check('a chip reset to its group\'s rule leaves no demand', $teile() === [], wp_json_encode($teile()));
check('… in one act', count(array_unique(array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT change_group_id FROM {$p}changelog WHERE id > %d", $marke))))) === 1);

$fremd = $apply([['op' => 'create_record', 'ref' => 'x', 'node' => (int) $r['d']]]);
$speichern([(string) $r['vorgaben'] => [(string) ($fremd['refs']['x'] ?? 0) => [NodesScreen::DROP_PART => '1']]]);
check('a part the row does not hold is not dropped', is_array($fremd) && $records->find((int) $fremd['refs']['x']) !== null);

wp_set_current_user(0);
echo $bad === 0 ? "\ndemand-save-check: all green\n" : "\ndemand-save-check: {$bad} failed\n";
exit($bad === 0 ? 0 : 1);
