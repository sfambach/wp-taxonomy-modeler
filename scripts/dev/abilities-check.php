<?php declare(strict_types=1);
/**
 * Das Modell über die Abilities lesen und ändern — dieselben Wege wie die Maske, eine Handlung, alles oder nichts (D-911).
 *
 *     php scripts/dev/abilities-check.php [path/to/wordpress]
 *
 * ```mermaid
 * flowchart LR
 *   R["registriert, öffentlich"] --> G["ohne Fähigkeit abgewiesen"]
 *   G --> A["apply: Knoten, Feld, Satz, Wert"] --> L["read-node liest es zurück"]
 *   A --> N["eine Änderungsnummer"]
 *   F["ein Schritt scheitert"] --> X["nichts bleibt"]
 * ```
 *
 * @see docs/NewConcept/90-decision-log.md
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

// ⚠️ **Kein Wächter schreibt in das Modell des Eigentümers** — siehe `lib/no-write.php`.
require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Taxmod\Core\Model\Type\TextType;
use Taxmod\WordPress\Persistence\Schema;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;

global $wpdb;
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

echo "Registriert\n";

$tree  = wp_get_ability('taxmod/read-tree');
$node  = wp_get_ability('taxmod/read-node');
$apply = wp_get_ability('taxmod/apply');

check('read-tree, read-node und apply sind registriert', $tree !== null && $node !== null && $apply !== null);

if ($tree === null || $node === null || $apply === null) {
    exit(1);
}

check('alle drei sind öffentlich (REST/MCP)', $tree->get_meta_item('show_in_rest') && $node->get_meta_item('show_in_rest') && $apply->get_meta_item('show_in_rest'));
check('nur apply schreibt', ($tree->get_meta_item('annotations')['readonly'] ?? null) === true && ($apply->get_meta_item('annotations')['readonly'] ?? null) === false);

echo "Ohne Fähigkeit\n";

wp_set_current_user(0);
check('ein Gast wird abgewiesen', is_wp_error($tree->execute(['depth' => 1])));

$admin = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
wp_set_current_user((int) ($admin[0] ?? 1));

echo "Lesen\n";

$baum = $tree->execute(['depth' => 1]);
check('read-tree liefert die Wurzel als erste Zeile', is_array($baum) && ($baum['rows'][0]['id'] ?? 0) === $baum['root'], is_wp_error($baum) ? $baum->get_error_message() : '');

$trash = (int) get_option('taxmod_trash_id', 0);
check('der Papierkorb steht nicht im Baum', is_array($baum) && ! in_array($trash, array_column($baum['rows'], 'id'), true));
check('read-tree hält die Tiefe ein', is_array($baum) && max(array_column($baum['rows'], 'depth')) <= 1);

echo "Ändern\n";

$text = (new WpdbNodeRepository())->byImplementations([TextType::class])[TextType::class] ?? null;
check('der Typknoten Text ist da', $text !== null);

$vorher = (int) $wpdb->get_var('SELECT MAX(id) FROM ' . Schema::table('changelog'));

$ergebnis = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'i', 'name' => '__ab Initiative', 'parent' => $baum['root']],
    ['op' => 'create_node', 'ref' => 'k', 'name' => '__ab Kind', 'parent' => '@i'],
    ['op' => 'add_field', 'ref' => 'f', 'node' => '@i', 'target' => $text?->id ?? 0, 'name' => '__ab Titel'],
    ['op' => 'create_record', 'ref' => 'r', 'node' => '@i'],
    ['op' => 'set_values', 'record' => '@r', 'values' => ['@f' => 'C:\\Pfad «Hallo» < 120°']],
]]);

check('apply nimmt die Liste an', is_array($ergebnis), is_wp_error($ergebnis) ? $ergebnis->get_error_message() : '');

if (! is_array($ergebnis)) {
    exit(1);
}

check('jede Änderung meldet ihre Id', count($ergebnis['applied']) === 5 && ! in_array(null, array_column($ergebnis['applied'], 'id'), true));

$gelesen = $node->execute(['node' => $ergebnis['refs']['i']]);
$felder  = is_array($gelesen) ? array_column($gelesen['fields'], null, 'relation_id') : [];
$feld    = $felder[$ergebnis['refs']['f']] ?? null;

check('read-node findet das Kind', is_array($gelesen) && in_array($ergebnis['refs']['k'], array_column($gelesen['children'], 'id'), true));
$text_gelesen = $text === null ? null : $node->execute(['node' => $text->id, 'records' => false]);
check('read-node nennt in used_by die Felder, die auf den Knoten zeigen (D-1458)', is_array($text_gelesen) && in_array($ergebnis['refs']['f'], array_column($text_gelesen['used_by'] ?? [], 'relation_id'), true));
$ohne_rueck = $text === null ? null : $node->execute(['node' => $text->id, 'records' => false, 'used_by' => false]);
check('read-node ohne used_by rechnet es nicht (die Tür der Module, gemessen 18.11.: +8 Anweisungen)', is_array($ohne_rueck) && ($ohne_rueck['used_by'] ?? null) === []);
check('read-node findet das Feld mit seinem Typ', ($feld['name'] ?? '') === '__ab Titel' && ($feld['type'] ?? '') === 'text', wp_json_encode($feld));

$satz  = is_array($gelesen) ? array_column($gelesen['records'], null, 'id')[$ergebnis['refs']['r']] ?? null : null;
$werte = array_column($satz['values'] ?? [], 'value', 'relation_id');

check('der Wert steht unverändert im Satz, Schrägstrich und ein einzelnes «<» eingeschlossen', ($werte[$ergebnis['refs']['f']] ?? null) === 'C:\\Pfad «Hallo» < 120°', wp_json_encode($werte));

$gruppen = $wpdb->get_col($wpdb->prepare('SELECT DISTINCT change_group_id FROM ' . Schema::table('changelog') . ' WHERE id > %d', $vorher));
check('die ganze Liste hat eine Änderungsnummer', count($gruppen) === 1 && $gruppen[0] !== null, wp_json_encode($gruppen));

echo "Sparsam lesen (D-1210)\n";

$zweiterSatz = $apply->execute(['brief' => true, 'changes' => [
    ['op' => 'create_record', 'ref' => 'r2', 'node' => $ergebnis['refs']['i']],
    ['op' => 'set_values', 'record' => '@r2', 'values' => [(string) $ergebnis['refs']['f'] => 'zwei']],
]]);
check('apply mit brief antwortet nur mit Zahl und Refs', is_array($zweiterSatz) && ($zweiterSatz['count'] ?? 0) === 2 && ! isset($zweiterSatz['applied']) && isset($zweiterSatz['refs']['r2']), wp_json_encode($zweiterSatz));

$seite = $node->execute(['node' => $ergebnis['refs']['i'], 'limit' => 1, 'offset' => 1]);
check('read-node zählt alle Sätze und liefert eine Seite', is_array($seite) && $seite['total_records'] === 2 && count($seite['records']) === 1 && $seite['records'][0]['id'] === ($zweiterSatz['refs']['r2'] ?? 0), wp_json_encode($seite['records'] ?? null));

$struktur = $node->execute(['node' => $ergebnis['refs']['i'], 'records' => false]);
check('read-node ohne Sätze liefert die Struktur und die Zahl', is_array($struktur) && $struktur['records'] === [] && $struktur['total_records'] === 2 && $struktur['fields'] !== []);

$knapp = $node->execute(['node' => $ergebnis['refs']['i'], 'compact' => true, 'fields' => [$ergebnis['refs']['f']]]);
$knappSatz = is_array($knapp) ? array_column($knapp['records'], null, 'id')[$ergebnis['refs']['r']] ?? null : null;
check('read-node kompakt: Wert unter der Relation-Id, ohne Typ und Benutzer-Satzart', is_array($knappSatz) && ((array) $knappSatz['v'])[(string) $ergebnis['refs']['f']] === 'C:\\Pfad «Hallo» < 120°' && ! isset($knappSatz['record_type']), wp_json_encode($knappSatz));
check('read-node mit fields nennt nur diese Felder', is_array($knapp) && array_column($knapp['fields'], 'relation_id') === [$ergebnis['refs']['f']]);
check('read-node kompakt ist kürzer', is_array($knapp) && strlen((string) wp_json_encode($knapp)) < strlen((string) wp_json_encode($node->execute(['node' => $ergebnis['refs']['i']]))));

$gesucht = $tree->execute(['name' => '__AB KIND', 'compact' => true]);
check('read-tree findet nach Name über alle Ebenen, Spalten einmal', is_array($gesucht) && $gesucht['columns'][0] === 'id' && array_column($gesucht['rows'], 0) === [$ergebnis['refs']['k']], wp_json_encode($gesucht));

$hilfe = wp_get_ability('taxmod/help');
$text1 = $hilfe?->execute(['op' => 'set_values']);
check('help erklärt eine Op, die apply nur noch nennt', is_array($text1) && str_contains((string) ($text1['set_values'] ?? ''), 'record') && ! str_contains((string) $apply->get_description(), '{record, values'), wp_json_encode($text1));

echo "Alles oder nichts\n";

// ⚠️ *Die Namen stehen in den Beschriftungen, nicht in `nodes` — also über read-tree gezählt, wie ein Aufrufer sie sieht.*
$knoten = static function (string $name) use ($tree): int {
    $zeilen = $tree->execute(['depth' => 1]);

    return is_array($zeilen) ? count(array_keys(array_column($zeilen['rows'], 'name'), $name, true)) : -1;
};

$fehler = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'x', 'name' => '__ab Bleibt nicht', 'parent' => $baum['root']],
    ['op' => 'create_node', 'name' => '__ab Ins Leere', 'parent' => 999999999],
]]);

check('ein scheiternder Schritt wird gemeldet', is_wp_error($fehler) && str_contains($fehler->get_error_message(), 'Change 1'), is_wp_error($fehler) ? $fehler->get_error_message() : 'kein Fehler');
check('der Schritt davor ist zurückgerollt', $knoten('__ab Bleibt nicht') === 0);
check('ein unbekannter Verweis wird abgewiesen', is_wp_error($apply->execute(['dry_run' => false, 'changes' => [['op' => 'rename_node', 'node' => '@nichts', 'name' => 'x']]])));
check('die erste Liste steht noch', $knoten('__ab Initiative') === 1);

echo "Werte mit Verweis\n";

$verweis = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_record', 'ref' => 'z', 'node' => $ergebnis['refs']['i']],
    ['op' => 'set_values', 'record' => '@z', 'values' => [(string) $ergebnis['refs']['f'] => '@z']],
]]);
$zweiter = is_array($verweis) ? $node->execute(['node' => $ergebnis['refs']['i']]) : null;
$zWerte  = is_array($zweiter) ? array_column(array_column($zweiter['records'], null, 'id')[$verweis['refs']['z']]['values'] ?? [], 'value', 'relation_id') : [];

check('ein Wert «@ref» wird die Id des Angelegten', ($zWerte[$ergebnis['refs']['f']] ?? null) === (string) ($verweis['refs']['z'] ?? -1), wp_json_encode($zWerte));

echo "Listeneinstellung (D-923)\n";

$liste0 = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'set_list', 'node' => $ergebnis['refs']['i'], 'attribute' => 'summary_fields', 'members' => [$ergebnis['refs']['f']]],
]]);
$gewaehlt = (int) $wpdb->get_var($wpdb->prepare(
    'SELECT COUNT(*) FROM ' . Schema::table('settings_value') . " WHERE node_id = %d AND attribut = 'summary_fields' AND aktiv = 1 AND wert_kante_id = %d",
    $ergebnis['refs']['i'],
    $ergebnis['refs']['f']
));

check('set_list setzt die Feldwahl des Knotens', is_array($liste0) && $gewaehlt === 1, is_wp_error($liste0) ? $liste0->get_error_message() : (string) $gewaehlt);
check('eine unbekannte Einstellung wird abgewiesen', is_wp_error($apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_list', 'node' => $ergebnis['refs']['i'], 'attribute' => 'gibt_es_nicht', 'members' => []]]])));

// D-1391: a summary list set by an agent rewrites the names of the records at once, not only at their next save.
$name1391 = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'add_field', 'ref' => 'n', 'node' => $ergebnis['refs']['i'], 'target' => $text?->id ?? 0, 'name' => '__ab Name'],
    ['op' => 'set_list', 'node' => $ergebnis['refs']['i'], 'field' => '@n', 'attribute' => 'summary_fields', 'members' => ['@n', $ergebnis['refs']['f']]],
]]);
$geschrieben1391 = is_array($name1391) ? (string) $wpdb->get_var($wpdb->prepare(
    'SELECT value_text FROM ' . Schema::table('relation_records') . ' WHERE node_record_id = %d AND relation_id = %d',
    $ergebnis['refs']['r'],
    $name1391['refs']['n']
)) : '';

check('set_list einer Zusammensetzung schreibt die Namen gleich neu (D-1391)', str_contains($geschrieben1391, '__ab Initiative') && str_contains($geschrieben1391, 'Hallo'), is_wp_error($name1391) ? $name1391->get_error_message() : $geschrieben1391);

echo "Feld mit Multiplizität (D-914)\n";

$liste = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'add_field', 'ref' => 'l', 'node' => $ergebnis['refs']['i'], 'target' => $text?->id ?? 0, 'name' => '__ab Liste', 'multiplicity' => '0..*'],
]]);
$dritter = is_array($liste) ? $node->execute(['node' => $ergebnis['refs']['i']]) : null;
$lFeld   = is_array($dritter) ? array_column($dritter['fields'], null, 'relation_id')[$liste['refs']['l']] ?? null : null;

check('add_field setzt die Multiplizität gleich mit', ($lFeld['multiplicity'] ?? '') === '0..*', is_wp_error($liste) ? $liste->get_error_message() : wp_json_encode($lFeld));

echo "Kombifeld, Umbenennen, Entfernen (D-927)\n";

// *Ein Teil lebt nur unter den Kompositionen — dort, wo auch der Einheitenwert steht.*
$kompositionen = (int) $wpdb->get_var($wpdb->prepare(
    'SELECT parent_node_id FROM ' . Schema::table('nodes') . ' WHERE id = %d',
    \Taxmod\WordPress\Persistence\UnitScaffold::unitValueId() ?? 0
));

$kombi = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 't', 'name' => '__ab Teil', 'parent' => $kompositionen],
    ['op' => 'add_field', 'ref' => 'innen', 'node' => '@t', 'target' => $text?->id ?? 0, 'name' => '__ab Innen'],
    ['op' => 'add_field', 'ref' => 'kombi', 'node' => $ergebnis['refs']['i'], 'target' => '@t', 'name' => '__ab Kombi'],
    ['op' => 'set_values', 'record' => $ergebnis['refs']['r'], 'values' => ['@kombi' => ['neu' => ['@innen' => 'im Teil']]]],
    ['op' => 'rename_field', 'node' => $ergebnis['refs']['i'], 'field' => '@kombi', 'name' => '__ab Kombi neu'],
]]);
$teil = is_array($kombi) ? (int) $wpdb->get_var($wpdb->prepare(
    'SELECT v.value_ref FROM ' . Schema::table('relation_records') . ' v WHERE v.node_record_id = %d AND v.relation_id = %d',
    $ergebnis['refs']['r'],
    $kombi['refs']['kombi']
)) : 0;
$innen = $teil === 0 ? null : $wpdb->get_var($wpdb->prepare(
    'SELECT value_text FROM ' . Schema::table('relation_records') . ' WHERE node_record_id = %d AND relation_id = %d',
    $teil,
    $kombi['refs']['innen']
));

check('ein inneres Feld «@ref» füllt den neuen Teil', $innen === 'im Teil', is_wp_error($kombi) ? $kombi->get_error_message() : (string) $innen);

$vierter = is_array($kombi) ? $node->execute(['node' => $ergebnis['refs']['i']]) : null;
$kFeld   = is_array($vierter) ? array_column($vierter['fields'], null, 'relation_id')[$kombi['refs']['kombi']] ?? null : null;
check('rename_field gibt dem Feld den neuen Namen', ($kFeld['name'] ?? '') === '__ab Kombi neu', wp_json_encode($kFeld));

$weg      = is_array($kombi) ? $apply->execute(['dry_run' => false, 'changes' => [['op' => 'remove_field', 'node' => $ergebnis['refs']['i'], 'field' => $kombi['refs']['kombi']]]]) : null;
$fuenfter = is_array($weg) ? $node->execute(['node' => $ergebnis['refs']['i']]) : null;
check('remove_field nimmt das Feld vom Knoten', is_array($fuenfter) && ! in_array($kombi['refs']['kombi'] ?? -1, array_column($fuenfter['fields'], 'relation_id'), true), is_wp_error($weg) ? $weg->get_error_message() : '');

echo "Knoten verschieben, Preis als Einheitenwert (D-928, D-929, D-930, D-931)\n";

// *Eine Währung ist ein Zweig der Einheiten (D-039): unter «Base units» wählt der Einheitenwert sie wie Gramm oder Hertz.*
$basis     = \Taxmod\WordPress\Persistence\UnitScaffold::nodeId(\Taxmod\WordPress\Persistence\UnitScaffold::BASE_UNITS_NAME) ?? 0;
$konstante = (int) $wpdb->get_var($wpdb->prepare('SELECT parent_node_id FROM ' . Schema::table('nodes') . ' WHERE id = %d', $basis));
$einheiten = $node->execute(['node' => \Taxmod\WordPress\Persistence\UnitScaffold::unitValueId() ?? 0]);
$teile     = is_array($einheiten) ? array_column($einheiten['fields'], null, 'name') : [];

$geld = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'geld', 'name' => '__ab Geld', 'parent' => $konstante, 'class' => 'Choice'],
    ['op' => 'create_node', 'ref' => 'taler', 'name' => '__ab Taler', 'parent' => '@geld', 'class' => 'Unit'],
    ['op' => 'move_node', 'node' => '@geld', 'parent' => $basis],
    ['op' => 'add_field', 'ref' => 'preis', 'node' => $ergebnis['refs']['i'], 'target' => \Taxmod\WordPress\Persistence\UnitScaffold::unitValueId() ?? 0, 'name' => '__ab Preis', 'multiplicity' => '0..1'],
    ['op' => 'set_values', 'record' => $ergebnis['refs']['r'], 'values' => ['@preis' => ['p' => [
        (string) ($teile['wert']['relation_id'] ?? 0)    => '29.28',
        (string) ($teile['einheit']['relation_id'] ?? 0) => '@taler',
    ]]]],
]]);
$gezogen = is_array($geld) ? $node->execute(['node' => $geld['refs']['geld']]) : null;
check('move_node hängt den Knoten unter den neuen Vater', ($gezogen['node']['parent'] ?? null) === $basis, is_wp_error($geld) ? $geld->get_error_message() : wp_json_encode($gezogen['node'] ?? null));

$zurueck = is_array($geld) ? $apply->execute(['dry_run' => false, 'changes' => [['op' => 'move_node', 'node' => $geld['refs']['geld'], 'parent' => $geld['refs']['taler']]]]) : null;
check('move_node unter das eigene Kind wird abgewiesen', is_wp_error($zurueck));

echo "Reihenfolge der Kinder (reorder_nodes)\n";

// *A choice list stands in the order its constants were made (DIP-18 behind «radial RM 2 mm», Stefan 2026-12-30).*
$liste = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'wahl', 'name' => '__ab Bauformen', 'parent' => $konstante, 'class' => 'Choice'],
    ['op' => 'create_node', 'ref' => 'd16', 'name' => '__ab DIP-16', 'parent' => '@wahl', 'class' => 'Constant'],
    ['op' => 'create_node', 'ref' => 'rm', 'name' => '__ab radial', 'parent' => '@wahl', 'class' => 'Constant'],
    ['op' => 'create_node', 'ref' => 'd18', 'name' => '__ab DIP-18', 'parent' => '@wahl', 'class' => 'Constant'],
]]);
$kinder = static fn (): array => array_column(($node->execute(['node' => $liste['refs']['wahl'], 'records' => false, 'used_by' => false]))['children'] ?? [], 'name');
$sortiert = is_array($liste) ? $apply->execute(['dry_run' => false, 'changes' => [['op' => 'reorder_nodes', 'node' => $liste['refs']['wahl'], 'members' => [$liste['refs']['d16'], $liste['refs']['d18'], $liste['refs']['rm']]]]]) : null;
check('reorder_nodes stellt die Kinder in die genannte Reihenfolge', is_array($sortiert) && $kinder() === ['__ab DIP-16', '__ab DIP-18', '__ab radial'], is_wp_error($sortiert) ? $sortiert->get_error_message() : wp_json_encode($kinder()));
$halb = is_array($liste) ? $apply->execute(['dry_run' => true, 'changes' => [['op' => 'reorder_nodes', 'node' => $liste['refs']['wahl'], 'members' => [$liste['refs']['d18'], $liste['refs']['d16']]]]]) : null;
check('reorder_nodes ohne alle Kinder wird abgewiesen', is_wp_error($halb) || ! empty($halb['refused']));
$rueck = is_array($sortiert) ? $apply->execute(['dry_run' => false, 'changes' => [['op' => 'undo_act', 'act' => (int) $sortiert['act']]]]) : null;
check('undo_act stellt die alte Reihenfolge wieder her', is_array($rueck) && $kinder() === ['__ab DIP-16', '__ab radial', '__ab DIP-18'], wp_json_encode($kinder()));

echo "Reihenfolge der Felder (reorder_fields)\n";

// Stefan 2027-01-01 (Revision umsortieren): the whole order of a node's fields in one act, the rest behind as it stood.
$felder = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'fo', 'name' => '__ab Feldfolge', 'parent' => $ergebnis['refs']['i']],
    ['op' => 'add_field', 'ref' => 'fa', 'node' => '@fo', 'target' => $text?->id ?? 0, 'name' => '__ab A'],
    ['op' => 'add_field', 'ref' => 'fb', 'node' => '@fo', 'target' => $text?->id ?? 0, 'name' => '__ab B'],
    ['op' => 'add_field', 'ref' => 'fc', 'node' => '@fo', 'target' => $text?->id ?? 0, 'name' => '__ab C'],
]]);
$folge = static fn (): array => array_values(array_filter(array_column(($node->execute(['node' => $felder['refs']['fo'], 'records' => false, 'used_by' => false]))['fields'] ?? [], 'name'), static fn (string $n): bool => str_starts_with($n, '__ab ') && strlen($n) === 6));
$gestellt = is_array($felder) ? $apply->execute(['dry_run' => false, 'changes' => [['op' => 'reorder_fields', 'node' => $felder['refs']['fo'], 'members' => [$felder['refs']['fc'], $felder['refs']['fa']]]]]) : null;
check('reorder_fields stellt die genannten Felder vorn, den Rest dahinter', is_array($gestellt) && $folge() === ['__ab C', '__ab A', '__ab B'], is_wp_error($gestellt) ? $gestellt->get_error_message() : wp_json_encode($folge()));
$fremd = is_array($felder) ? $apply->execute(['dry_run' => true, 'changes' => [['op' => 'reorder_fields', 'node' => $felder['refs']['fo'], 'members' => [$felder['refs']['fc'], $felder['refs']['fc']]]]]) : null;
check('reorder_fields mit doppeltem Feld wird abgewiesen', is_wp_error($fremd) || ! empty($fremd['refused']));
$zurueckF = is_array($gestellt) ? $apply->execute(['dry_run' => false, 'changes' => [['op' => 'undo_act', 'act' => (int) $gestellt['act']]]]) : null;
check('undo_act stellt die alte Feldfolge wieder her', is_array($zurueckF) && $folge() === ['__ab A', '__ab B', '__ab C'], wp_json_encode($folge()));

wp_set_current_user(0);
$preis = is_array($geld) ? wp_strip_all_tags(do_blocks('<!-- wp:taxmod/record {"record":' . $ergebnis['refs']['r'] . ',"field":' . $geld['refs']['preis'] . '} /-->')) : '';
wp_set_current_user((int) ($admin[0] ?? 1));
// ⚠️ *Der Betrag steht in der Schreibweise der Seite: auf einer deutschen «29,28» (Grenzlauf 2026-11-17, D-1427 — vorher nur auf englischen grün).*
check('ein Preis als Einheitenwert zeigt Betrag und Währung', str_contains($preis, number_format_i18n(29.28, 2)) && str_contains($preis, '__ab Taler'), trim($preis));

$nur = is_array($geld) ? $apply->execute(['dry_run' => false, 'changes' => [[
    'op'        => 'set_list',
    'node'      => \Taxmod\WordPress\Persistence\UnitScaffold::unitValueId() ?? 0,
    'field'     => $geld['refs']['preis'],
    'attribute' => 'erlaubte_einheiten',
    'members'   => [$geld['refs']['taler']],
]]]) : null;
$erlaubt = is_array($nur) ? $wpdb->get_col($wpdb->prepare(
    'SELECT wert_knoten_id FROM ' . Schema::table('settings_value') . ' WHERE relation_id = %d AND attribut = %s AND aktiv = 1',
    $geld['refs']['preis'],
    'erlaubte_einheiten'
)) : [];
check('set_list mit Feld setzt die erlaubten Einheiten nur an dieser Verwendungsstelle (D-930)', array_map('intval', $erlaubt) === [$geld['refs']['taler']], is_wp_error($nur) ? $nur->get_error_message() : wp_json_encode($erlaubt));

$leer = is_array($geld) ? $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_record', 'ref' => 'ohne', 'node' => $ergebnis['refs']['i']],
    ['op' => 'set_values', 'record' => '@ohne', 'values' => [(string) $geld['refs']['preis'] => ['n' => [
        (string) ($teile['wert']['relation_id'] ?? 0)    => '',
        (string) ($teile['einheit']['relation_id'] ?? 0) => (string) $geld['refs']['taler'],
    ]]]],
]]) : null;
$ohneTeil = is_array($leer) ? (int) $wpdb->get_var($wpdb->prepare(
    'SELECT COUNT(*) FROM ' . Schema::table('relation_records') . ' WHERE node_record_id = %d AND relation_id = %d',
    $leer['refs']['ohne'],
    $geld['refs']['preis']
)) : -1;
check('ein Preis ohne Betrag legt keinen Teil an, auch wenn die Währung mitkommt (D-931)', $ohneTeil === 0, is_wp_error($leer) ? $leer->get_error_message() : (string) $ohneTeil);

$zwei = is_array($geld) ? $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'kreuzer', 'name' => '__ab Kreuzer', 'parent' => $geld['refs']['geld'], 'class' => 'Unit'],
    ['op' => 'set_list', 'node' => \Taxmod\WordPress\Persistence\UnitScaffold::unitValueId() ?? 0, 'field' => $geld['refs']['preis'], 'attribute' => 'erlaubte_einheiten', 'members' => [$geld['refs']['taler'], '@kreuzer']],
]]) : null;
$_GET['page']               = 'taxmod';
$_GET['taxmod_open_record'] = (string) $ergebnis['refs']['r'];
$plugin                     = (new ReflectionClass(\Taxmod\WordPress\Plugin::class))->newInstanceWithoutConstructor();
(new ReflectionProperty($plugin, 'file'))->setValue($plugin, dirname(__DIR__, 2) . '/wp-taxonomy-modeler.php');
$maske = is_array($zwei) ? $plugin->screen()->render() : '';
unset($_GET['page'], $_GET['taxmod_open_record']);
preg_match('/<select name="taxmod_value\[' . $ergebnis['refs']['r'] . '\]\[' . ($geld['refs']['preis'] ?? 0) . '\][^"]*\[' . ($teile['einheit']['relation_id'] ?? 0) . '\]"[^>]*>(.*?)<\/select>/s', $maske, $waehler);
check('die Pflicht-Einheit eines Preises bietet kein leeres «—» an (D-931)', isset($waehler[1]) && str_contains($waehler[1], '__ab Kreuzer') && ! str_contains($waehler[1], '<option value=""'), is_wp_error($zwei) ? $zwei->get_error_message() : substr($waehler[1] ?? 'kein Wähler', 0, 200));

// *Ein Feld mit mehreren Einheitenwerten nennt im Vergleich jeden mit Einheit — gemessen am 2026-10-17: der Takt eines Mainboards
// stand als «#33615, #33616, #33617» (D-925).*
$takte = is_array($zwei) ? $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'add_field', 'ref' => 'takte', 'node' => $ergebnis['refs']['i'], 'target' => \Taxmod\WordPress\Persistence\UnitScaffold::unitValueId() ?? 0, 'name' => '__ab Takte', 'multiplicity' => '0..*'],
    ['op' => 'set_values', 'record' => $ergebnis['refs']['r'], 'values' => ['@takte' => [
        'a' => [(string) ($teile['wert']['relation_id'] ?? 0) => '50', (string) ($teile['einheit']['relation_id'] ?? 0) => (string) $geld['refs']['taler']],
        'b' => [(string) ($teile['wert']['relation_id'] ?? 0) => '60', (string) ($teile['einheit']['relation_id'] ?? 0) => (string) $geld['refs']['taler']],
    ]]],
]]) : null;
wp_set_current_user(0);
$vergleich = is_array($takte) ? wp_strip_all_tags(do_blocks('<!-- wp:taxmod/record ' . wp_json_encode([
    'display'   => 'comparison',
    'record'    => $ergebnis['refs']['r'],
    'records'   => (string) $ergebnis['refs']['r'],
    'rowFields' => (string) $takte['refs']['takte'],
]) . ' /-->')) : '';
wp_set_current_user((int) ($admin[0] ?? 1));
check('mehrere Einheitenwerte im Vergleich heissen «50 Taler, 60 Taler», nicht ihre Nummern', str_contains($vergleich, '50 __ab Taler, 60 __ab Taler'), is_wp_error($takte) ? $takte->get_error_message() : trim($vergleich));

echo "Satz verschieben (D-1057)\n";

$umzug = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'kind', 'name' => '__ab Kind', 'parent' => $ergebnis['refs']['i']],
    ['op' => 'create_record', 'ref' => 'wandert', 'node' => $ergebnis['refs']['i']],
    ['op' => 'set_values', 'record' => '@wandert', 'values' => [(string) $ergebnis['refs']['f'] => 'wandert mit']],
    ['op' => 'move_record', 'record' => '@wandert', 'node' => '@kind'],
]]);
$imKind = is_array($umzug) ? array_column($node->execute(['node' => $umzug['refs']['kind']])['records'] ?? [], null, 'id') : [];
$gewandert = $imKind[$umzug['refs']['wandert'] ?? 0] ?? null;
check('move_record hängt den Satz ins Kind, der Wert bleibt', $gewandert !== null && in_array('wandert mit', array_column($gewandert['values'], 'value'), true), is_wp_error($umzug) ? $umzug->get_error_message() : wp_json_encode($gewandert));

$fallen = is_array($umzug) ? $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'add_field', 'ref' => 'nurkind', 'node' => $umzug['refs']['kind'], 'target' => $text?->id ?? 0, 'name' => '__ab nur im Kind', 'multiplicity' => '0..1'],
    ['op' => 'set_values', 'record' => $umzug['refs']['wandert'], 'values' => ['@nurkind' => 'fiele weg']],
    ['op' => 'move_record', 'record' => $umzug['refs']['wandert'], 'node' => $ergebnis['refs']['i']],
]]) : null;
check('move_record weist ab, wenn ein Wert fiele', is_wp_error($fallen) && str_contains($fallen->get_error_message(), 'would drop values'), is_wp_error($fallen) ? $fallen->get_error_message() : 'kein Fehler');

echo "Positionen als Komposition (D-1097, D-1098, D-1099)\n";

$kopf = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'kopf', 'name' => '__ab Kopf', 'parent' => $baum['root']],
    ['op' => 'create_node', 'ref' => 'pos', 'name' => '__ab Pos', 'parent' => $baum['root']],
    ['op' => 'add_field', 'ref' => 'pt', 'node' => '@pos', 'target' => $text?->id ?? 0, 'name' => '__ab Pos Text', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'liste', 'node' => '@kopf', 'target' => '@pos', 'name' => '__ab Positionen', 'kind' => 'aggregation', 'multiplicity' => '0..*'],
    ['op' => 'create_node', 'ref' => 'bestand', 'name' => '__ab Bestand', 'parent' => $baum['root']],
    ['op' => 'add_field', 'ref' => 'kauf', 'node' => '@bestand', 'target' => '@pos', 'name' => '__ab Kauf', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'create_record', 'ref' => 'a', 'node' => '@kopf'],
    ['op' => 'create_record', 'ref' => 'b', 'node' => '@kopf'],
    ['op' => 'create_record', 'ref' => 'p1', 'node' => '@pos'],
    ['op' => 'create_record', 'ref' => 'p2', 'node' => '@pos'],
    ['op' => 'set_values', 'record' => '@a', 'values' => ['@liste' => ['values' => ['@p1', '@p2']]]],
    ['op' => 'create_record', 'ref' => 's', 'node' => '@bestand'],
    ['op' => 'set_values', 'record' => '@s', 'values' => ['@kauf' => '@p2']],
]]);
check('die Wiese für Köpfe und Positionen entsteht', is_array($kopf), is_wp_error($kopf) ? $kopf->get_error_message() : '');

$k = is_array($kopf) ? $kopf['refs'] : [];
$liste = static function (int $satz) use ($node, $k): array {
    foreach ($node->execute(['node' => $k['kopf'] ?? 0])['records'] ?? [] as $r) {
        if ($r['id'] === $satz) {
            return array_values(array_map(static fn (array $w): int => (int) $w['value'], array_filter($r['values'], static fn (array $w): bool => $w['relation_id'] === (int) ($k['liste'] ?? 0))));
        }
    }

    return [];
};
$feldArt = static function () use ($node, $k): string {
    foreach ($node->execute(['node' => $k['kopf'] ?? 0])['fields'] ?? [] as $f) {
        if ($f['relation_id'] === (int) ($k['liste'] ?? 0)) {
            return (string) $f['kind'];
        }
    }

    return '';
};
$gibt = static fn (int $satz): bool => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Schema::table('node_records') . ' WHERE id = %d', $satz)) === 1;

$art = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_kind', 'node' => $k['kopf'] ?? 0, 'field' => $k['liste'] ?? 0, 'kind' => 'composition']]]);
check('set_kind stellt das Feld auf Komposition, die Werte bleiben', is_array($art) && $feldArt() === 'composition' && $liste((int) ($k['a'] ?? 0)) === [(int) ($k['p1'] ?? 0), (int) ($k['p2'] ?? 0)], is_wp_error($art) ? $art->get_error_message() : $feldArt());

$keine = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_kind', 'node' => $k['kopf'] ?? 0, 'field' => $k['liste'] ?? 0, 'kind' => 'setting']]]);
check('set_kind nimmt «setting» nicht an', is_wp_error($keine) && $feldArt() === 'composition', is_wp_error($keine) ? '' : 'kein Fehler');

$haengt = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'move_part', 'part' => $k['p1'] ?? 0, 'to' => $k['b'] ?? 0, 'field' => $k['liste'] ?? 0]]]);
check('move_part hängt die Position an den anderen Kopf, die Id bleibt', is_array($haengt) && $liste((int) ($k['a'] ?? 0)) === [(int) ($k['p2'] ?? 0)] && $liste((int) ($k['b'] ?? 0)) === [(int) ($k['p1'] ?? 0)], is_wp_error($haengt) ? $haengt->get_error_message() : wp_json_encode([$liste((int) ($k['a'] ?? 0)), $liste((int) ($k['b'] ?? 0))]));

$verweigert = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'remove_record', 'record' => $k['a'] ?? 0]]]);
check('remove_record verweigert einen Kopf, auf dessen Position ein Bestandsposten zeigt, und nennt ihn', is_wp_error($verweigert) && str_contains($verweigert->get_error_message(), sprintf('record #%d', (int) ($k['s'] ?? 0))) && $gibt((int) ($k['a'] ?? 0)) && $gibt((int) ($k['p2'] ?? 0)), is_wp_error($verweigert) ? $verweigert->get_error_message() : 'kein Fehler');

$weg = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'remove_record', 'record' => $k['b'] ?? 0]]]);
check('remove_record nimmt die Positionen des Kopfes mit', is_array($weg) && ! $gibt((int) ($k['b'] ?? 0)) && ! $gibt((int) ($k['p1'] ?? 0)), is_wp_error($weg) ? $weg->get_error_message() : '');

// D-1110: dieselbe Sperre für die einzelne Position, dieselbe Meldung.
$einzeln = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'remove_record', 'record' => $k['p2'] ?? 0]]]);
check('remove_record verweigert eine einzelne Position, auf die ein Bestandsposten zeigt, und nennt ihn (D-1110)', is_wp_error($einzeln) && str_contains($einzeln->get_error_message(), sprintf('part #%d ← record #%d («__ab Kauf»)', (int) ($k['p2'] ?? 0), (int) ($k['s'] ?? 0))) && $gibt((int) ($k['p2'] ?? 0)) && $liste((int) ($k['a'] ?? 0)) === [(int) ($k['p2'] ?? 0)], is_wp_error($einzeln) ? $einzeln->get_error_message() : 'kein Fehler');

$frei = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'remove_record', 'record' => $k['s'] ?? 0], ['op' => 'remove_record', 'record' => $k['p2'] ?? 0]]]);
check('ohne den Bestandsposten geht die einzelne Position, und ihr Kopf führt sie nicht mehr (D-1110)', is_array($frei) && ! $gibt((int) ($k['p2'] ?? 0)) && $liste((int) ($k['a'] ?? 0)) === [], is_wp_error($frei) ? $frei->get_error_message() : wp_json_encode($liste((int) ($k['a'] ?? 0))));

$zurueck = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_kind', 'node' => $k['kopf'] ?? 0, 'field' => $k['liste'] ?? 0, 'kind' => 'aggregation']]]);
check('set_kind stellt zurück auf Aggregation', is_array($zurueck) && $feldArt() === 'aggregation', is_wp_error($zurueck) ? $zurueck->get_error_message() : $feldArt());

echo "Nur Daten (D-936)\n";

$daten = wp_get_ability('taxmod/write-data');
check('write-data ist registriert und öffentlich', $daten !== null && $daten->get_meta_item('show_in_rest'));

$rolle = get_role(\Taxmod\WordPress\ModelAbilities::DATA_ROLE);
// D-1585: the data writer also sees (reading came with writing before); still nothing of the model.
$rollenRechte = array_keys(array_filter($rolle?->capabilities ?? []));
sort($rollenRechte);
check('die Rolle trägt nur Lesen, Sehen und das Schreiben von Sätzen', $rolle !== null && $rollenRechte === ['read', \Taxmod\WordPress\Rights::VIEW, \Taxmod\WordPress\ModelAbilities::DATA_CAPABILITY], wp_json_encode($rolle?->capabilities));

$importer = wp_insert_user(['user_login' => '__ab_importer', 'user_pass' => wp_generate_password(), 'role' => 'editor']);
$importerId = is_wp_error($importer) ? 0 : (int) $importer;
(new WP_User($importerId))->add_role(\Taxmod\WordPress\ModelAbilities::DATA_ROLE);
wp_set_current_user($importerId);

$neu = $daten?->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_record', 'ref' => 'd', 'node' => $ergebnis['refs']['i']],
    ['op' => 'set_values', 'record' => '@d', 'values' => [(string) $ergebnis['refs']['f'] => 'vom Importer']],
]]);
check('der Importer legt einen Satz an und füllt ihn', is_array($neu) && ($neu['refs']['d'] ?? 0) > 0, is_wp_error($neu) ? $neu->get_error_message() : '');
check('der Importer liest den Knoten', is_array($node->execute(['node' => $ergebnis['refs']['i']])));
check('apply bleibt ihm verschlossen', is_wp_error($apply->execute(['dry_run' => false, 'changes' => [['op' => 'rename_node', 'node' => $ergebnis['refs']['i'], 'name' => '__ab nicht']]])));
check('write-data nimmt keine Modelländerung an', is_wp_error($daten?->execute(['dry_run' => false, 'changes' => [['op' => 'rename_node', 'node' => $ergebnis['refs']['i'], 'name' => '__ab nicht']]])));

$einstellung = (int) $wpdb->get_var("SELECT id FROM " . Schema::table('node_records') . " WHERE record_type <> 'user' LIMIT 1");
$fremd = $daten?->execute(['dry_run' => false, 'changes' => [['op' => 'set_values', 'record' => $einstellung, 'values' => []]]]);
check('ein Einstellungssatz wird über write-data nicht beschrieben', $einstellung > 0 && is_wp_error($fremd) && str_contains($fremd->get_error_message(), 'only user records'), is_wp_error($fremd) ? $fremd->get_error_message() : 'kein Fehler');

$saetzeVorher = count($node->execute(['node' => $ergebnis['refs']['i']])['records'] ?? []);
$abgewiesen   = $daten?->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_record', 'ref' => 'x', 'node' => $ergebnis['refs']['i']],
    ['op' => 'remove_record', 'record' => $einstellung],
]]);
check('nach einem abgewiesenen Schritt bleibt kein Satz stehen', is_wp_error($abgewiesen) && count($node->execute(['node' => $ergebnis['refs']['i']])['records'] ?? []) === $saetzeVorher);

// D-1478/D-1480: the record ops of the variants and the merge pass the input schema of write-data (Prüftor 19.11.: «records» was refused).
foreach ([
    'make_variants' => ['op' => 'make_variants', 'records' => [$einstellung, $einstellung]],
    'add_variant'   => ['op' => 'add_variant', 'record' => $einstellung, 'values' => []],
    'merge_record'  => ['op' => 'merge_record', 'from' => $einstellung, 'into' => $einstellung],
    // Stefan 01.01.2027: Fertigung › Bestückfolge — «order ist keine gültige Eigenschaft».
    'reorder_values' => ['op' => 'reorder_values', 'record' => $einstellung, 'field' => $einstellung, 'order' => [$einstellung]],
] as $op => $change) {
    $antwort = $daten?->execute(['dry_run' => false, 'changes' => [$change]]);
    check("write-data nimmt {$op} an (Schema) und weist nur den Einstellungssatz ab", is_wp_error($antwort) && str_contains($antwort->get_error_message(), 'only user records'), is_wp_error($antwort) ? $antwort->get_error_message() : 'kein Fehler');
}

wp_set_current_user(0);
check('ein Gast darf keine Sätze schreiben', is_wp_error($daten?->execute(['dry_run' => false, 'changes' => [['op' => 'create_record', 'node' => $ergebnis['refs']['i']]]])));
wp_set_current_user((int) ($admin[0] ?? 1));
check('der Administrator darf write-data auch', is_array($daten?->execute(['dry_run' => false, 'changes' => [['op' => 'create_record', 'node' => $ergebnis['refs']['i']]]])));

// D-1135: «Kopieren» im Lager — dieselbe Kopie wie der Knopf am Satz (D-1012), über write-data, mit «ref» für die nächste Änderung.
$kopiert = $daten?->execute(['dry_run' => false, 'changes' => [
    ['op' => 'duplicate_record', 'ref' => 'k', 'record' => $ergebnis['refs']['r']],
    ['op' => 'set_values', 'record' => '@k', 'values' => []],
]]);
$kopie   = is_array($kopiert) ? (int) ($kopiert['refs']['k'] ?? 0) : 0;
$wertVon = static function (int $satz) use ($node, $ergebnis): ?string {
    foreach ($node->execute(['node' => $ergebnis['refs']['i']])['records'] ?? [] as $r) {
        if ((int) $r['id'] === $satz) {
            foreach ($r['values'] as $w) {
                if ((int) $w['relation_id'] === (int) $ergebnis['refs']['f']) {
                    return (string) $w['value'];
                }
            }
        }
    }

    return null;
};
check('duplicate_record legt über write-data eine Kopie mit dem Wert des Originals an (D-1135)', $kopie > 0 && $kopie !== (int) $ergebnis['refs']['r'] && $wertVon($kopie) !== null && $wertVon($kopie) === $wertVon((int) $ergebnis['refs']['r']), is_wp_error($kopiert) ? $kopiert->get_error_message() : wp_json_encode([$kopie, $wertVon($kopie)]));
check('duplicate_record kopiert keinen Einstellungssatz (D-1135)', is_wp_error($daten?->execute(['dry_run' => false, 'changes' => [['op' => 'duplicate_record', 'record' => $einstellung]]])));

echo "Abfragen statt ganzer Knoten (D-1209)\n";

$query = wp_get_ability('taxmod/query');
check('query ist registriert und nur lesend', $query !== null && ($query->get_meta()['annotations']['readonly'] ?? false) === true);

$orte = $query === null ? null : $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'add_field', 'ref' => 'oben', 'node' => $ergebnis['refs']['i'], 'target' => $ergebnis['refs']['i'], 'name' => '__ab Übergeordnet', 'kind' => 'aggregation'],
    ['op' => 'add_field', 'ref' => 'ort', 'node' => $ergebnis['refs']['i'], 'target' => $ergebnis['refs']['i'], 'name' => '__ab Lagerort', 'kind' => 'aggregation'],
    ['op' => 'create_record', 'ref' => 'haus', 'node' => $ergebnis['refs']['i']],
    ['op' => 'set_values', 'record' => '@haus', 'values' => [(string) $ergebnis['refs']['f'] => '__ab Haus']],
    ['op' => 'create_record', 'ref' => 'alex', 'node' => $ergebnis['refs']['i']],
    ['op' => 'set_values', 'record' => '@alex', 'values' => [(string) $ergebnis['refs']['f'] => '__ab Alex', '@oben' => '@haus']],
    ['op' => 'create_record', 'ref' => 'kiste', 'node' => $ergebnis['refs']['k']],
    ['op' => 'set_values', 'record' => '@kiste', 'values' => [(string) $ergebnis['refs']['f'] => '__ab Kiste', '@oben' => '@alex']],
    ['op' => 'create_record', 'ref' => 'ding', 'node' => $ergebnis['refs']['i']],
    ['op' => 'set_values', 'record' => '@ding', 'values' => [(string) $ergebnis['refs']['f'] => '__ab NE555', '@ort' => '@kiste']],
    ['op' => 'create_record', 'ref' => 'anderes', 'node' => $ergebnis['refs']['i']],
    ['op' => 'set_values', 'record' => '@anderes', 'values' => [(string) $ergebnis['refs']['f'] => '__ab LM317', '@ort' => '@haus']],
]]);
check('die Orte für die Abfrage stehen', is_array($orte), is_wp_error($orte) ? $orte->get_error_message() : '');

if (is_array($orte)) {
    $r     = $orte['refs'];
    $unter = $query->execute(['node' => $ergebnis['refs']['i'], 'where' => [['field' => $r['ort'], 'op' => 'within', 'value' => $r['alex'], 'parent_field' => $r['oben']]], 'fields' => ['__ab Lagerort']]);
    check('within findet, was unter dem Ort liegt, auch im Unterort eines Kindknotens', is_array($unter) && $unter['total'] === 1 && ($unter['records'][0]['id'] ?? 0) === $r['ding'], wp_json_encode($unter));
    check('die Antwort nennt nur das gefragte Feld, als Wort', is_array($unter) && ($unter['records'][0]['values'] ?? null) === ['__ab Lagerort' => '__ab Kiste'], wp_json_encode($unter['records'][0] ?? null));
    check('jeder Satz kommt mit seinem Wort', is_array($unter) && ($unter['records'][0]['word'] ?? '') === '__ab NE555', wp_json_encode($unter['records'][0] ?? null));
    check('jeder Satz kommt mit dem Link, auf dem er sich öffnet', is_array($unter) && str_contains((string) ($unter['records'][0]['link'] ?? ''), (string) $r['ding']), wp_json_encode($unter['records'][0] ?? null));
    $ohneLink = $query->execute(['node' => $ergebnis['refs']['i'], 'where' => [['field' => $r['ort'], 'op' => 'within', 'value' => $r['alex'], 'parent_field' => $r['oben']]], 'links' => false]);
    check('links false lässt die Links weg', is_array($ohneLink) && ! isset($ohneLink['records'][0]['link']), wp_json_encode($ohneLink['records'][0] ?? null));

    $alle = $query->execute(['node' => $ergebnis['refs']['i'], 'where' => [['field' => $r['ort'], 'op' => 'within', 'value' => $r['haus'], 'parent_field' => $r['oben']]], 'limit' => 1]);
    check('eine Seite und die Gesamtzahl', is_array($alle) && $alle['total'] === 2 && count($alle['records']) === 1, wp_json_encode($alle));

    $ohneKind = $query->execute(['node' => $ergebnis['refs']['i'], 'subtree' => false, 'where' => [['field' => (int) $ergebnis['refs']['f'], 'op' => 'eq', 'value' => '__ab Kiste']]]);
    check('subtree false lässt die Kindknoten aus', is_array($ohneKind) && $ohneKind['total'] === 0, wp_json_encode($ohneKind));

    $wort = $query->execute(['node' => $ergebnis['refs']['i'], 'search' => '__ab NE5']);
    check('search findet ein Wort in irgendeinem Text', is_array($wort) && in_array($r['ding'], array_column($wort['records'], 'id'), true), wp_json_encode($wort));

    $ref = $query->execute(['node' => $ergebnis['refs']['i'], 'where' => [['field' => $r['ort'], 'op' => 'in', 'values' => [$r['haus'], $r['kiste']]], ['field' => (int) $ergebnis['refs']['f'], 'op' => 'contains', 'value' => 'lm3']]]);
    check('in auf einen Verweis und contains ohne Gross/Klein, zusammen', is_array($ref) && array_column($ref['records'], 'id') === [$r['anderes']], wp_json_encode($ref));

    $leer = $query->execute(['node' => $ergebnis['refs']['i'], 'where' => [['field' => $r['ort'], 'op' => 'empty']], 'fields' => ['gibt es nicht']]);
    check('empty findet Sätze ohne Wert und ein unbekanntes Feld wird genannt', is_array($leer) && $leer['total'] >= 3 && ($leer['unknown_fields'] ?? []) === ['gibt es nicht'], wp_json_encode($leer));

    check('eine falsche Frage wird mit Grund abgewiesen', is_wp_error($query->execute(['node' => $ergebnis['refs']['i'], 'where' => [['field' => $r['ort'], 'op' => 'like', 'value' => 'x']]])));
}

echo "Block im Beitrag (D-912)\n";

check('der Block taxmod/record ist registriert', WP_Block_Type_Registry::get_instance()->is_registered('taxmod/record'));

wp_set_current_user(0);
$block = do_blocks('<!-- wp:taxmod/record {"record":' . $ergebnis['refs']['r'] . ',"field":' . $ergebnis['refs']['f'] . '} /-->');
check('der Block zeigt den Wert des Satzes, maskiert', str_contains($block, esc_html('C:\\Pfad «Hallo» < 120°')) || str_contains($block, 'C:\\Pfad &laquo;Hallo&raquo; &lt; 120°'), substr(wp_strip_all_tags($block), 0, 200));
check('der Block maskiert ein «<» einmal, nicht zweimal', ! str_contains($block, '&amp;lt;'), substr($block, 0, 200));
check('der Block trägt keine Hilfetexte der Maske', ! str_contains($block, 'taxmod-hint'));
check('der Block schickt nichts ab', ! str_contains($block, '<form') && ! str_contains($block, '<input'));
check('ein fehlender Satz zeigt Lesern nichts', trim(do_blocks('<!-- wp:taxmod/record {"record":999999999} /-->')) === '');
wp_set_current_user((int) ($admin[0] ?? 1));

// *Sein Wunsch am 2026-10-19: «386 eingeben und dann werden nur boards mit 386 angezeigt» — der Editor filtert über alle Werte.*
$imEditor = array_column($plugin->screen()->blockEditorNode((int) $ergebnis['refs']['i'])['records'], null, 'id');
check('der Editor bekommt je Satz die Worte aller Felder zum Filtern', str_contains((string) ($imEditor[$ergebnis['refs']['r']]['search'] ?? ''), '< 120°'), wp_json_encode($imEditor[$ergebnis['refs']['r']] ?? null));

echo "Nachtlauf: Lücken, Profil, Namen (02.01.2027)\n";

if (is_array($orte)) {
    $r = $orte['refs'];

    $gezeigt = $query->execute(['node' => $ergebnis['refs']['i'], 'where' => [['field' => $r['ort'], 'op' => 'referenced']]]);
    check('referenced findet, worauf ein Satz über das Feld zeigt (Haus und Kiste)', is_array($gezeigt) && $gezeigt['total'] === 2
        && array_column($gezeigt['records'], 'id') === [$r['haus'], $r['kiste']], wp_json_encode($gezeigt));
    $ohne = $query->execute(['node' => $ergebnis['refs']['i'], 'where' => [['field' => $r['ort'], 'op' => 'not_referenced'], ['field' => $r['ort'], 'op' => 'not_empty']]]);
    check('not_referenced lässt sie weg', is_array($ohne) && array_column($ohne['records'], 'id') === [$r['ding'], $r['anderes']], wp_json_encode($ohne));

    $luecken = $query->execute(['node' => $ergebnis['refs']['i'], 'where' => [['field' => $ergebnis['refs']['f'], 'op' => 'in', 'values' => ['__ab NE555', '__ab Haus']]], 'empty_of' => [$r['ort'], $r['oben']], 'compact' => true]);
    check('empty_of + compact nennt je Satz nur Id und leere Felder', is_array($luecken)
        && $luecken['records'] === [[$r['haus'], [$r['ort'], $r['oben']]], [$r['ding'], [$r['oben']]]], wp_json_encode($luecken));

    $profil = wp_get_ability('taxmod/record-profile');
    check('record-profile ist registriert und liest nur', $profil !== null && ($profil->get_meta()['annotations']['readonly'] ?? false) === true);
    $p = $profil?->execute(['records' => [$r['ding'], $r['haus'], 99999999], 'referrers' => [$r['ort']]]);
    $ding = is_array($p) ? ($p['records'][0] ?? []) : [];
    $haus = is_array($p) ? ($p['records'][1] ?? []) : [];
    check('das Profil nennt Wert, Verweis und leere Felder', (((array) ($ding['v'] ?? []))[$ergebnis['refs']['f']] ?? null) === '__ab NE555'
        && (((array) ($ding['ref'] ?? []))[$r['ort']] ?? null) === $r['kiste']
        && in_array($r['oben'], $ding['empty'] ?? [], true) && ! in_array($r['ort'], $ding['empty'] ?? [], true), wp_json_encode($ding));
    check('das Profil nennt die Felder je Knoten einmal', isset(((array) ($p['shapes'] ?? []))[(string) $ergebnis['refs']['i']]['fields'])
        && in_array($r['ort'], array_column(((array) $p['shapes'])[(string) $ergebnis['refs']['i']]['fields'], 'id'), true), wp_json_encode($p['shapes'] ?? null));
    check('referrers bringt die Sätze, die auf den Satz zeigen, mitprofiliert', array_column($haus['referrers'][(string) $r['ort']] ?? [], 'id') === [$r['anderes']], wp_json_encode($haus));
    check('ein unbekannter Satz steht unter missing', ($p['missing'] ?? null) === [99999999], wp_json_encode($p['missing'] ?? null));
    check('mehr als 20 Sätze werden abgewiesen', is_wp_error($profil?->execute(['records' => range(1, 21)])));

    $namen = wp_get_ability('taxmod/resolve-names');
    check('resolve-names ist registriert und liest nur', $namen !== null && ($namen->get_meta()['annotations']['readonly'] ?? false) === true);
    $n = $namen?->execute(['field' => $r['ort'], 'names' => ['__AB kiste', '__ab gibtsnicht']]);
    check('resolve-names findet den Satz zum Namen und rät sonst nicht', is_array($n) && $n['space'] === 'record'
        && ($n['names'][0]['id'] ?? null) === $r['kiste'] && array_key_exists('id', $n['names'][1] ?? []) && $n['names'][1]['id'] === null, wp_json_encode($n));

    wp_set_current_user(0);
    check('record-profile und resolve-names weisen einen Gast ab', is_wp_error($profil?->execute(['records' => [$r['ding']]])) && is_wp_error($namen?->execute(['field' => $r['ort'], 'names' => ['x']])));
    wp_set_current_user((int) ($admin[0] ?? 1));
}

echo "Mehrere Lesungen in einem Aufruf\n";

$batch = wp_get_ability('taxmod/batch');
check('batch ist registriert und liest nur', $batch !== null && ($batch->get_meta_item('annotations')['readonly'] ?? null) === true);
if ($batch !== null) {
    $gebuendelt = $batch->execute(['calls' => [
        ['ability' => 'taxmod/read-node', 'input' => ['node' => $ergebnis['refs']['i'], 'records' => false]],
        ['ability' => 'taxmod/apply', 'input' => ['changes' => []]],
        ['ability' => 'taxmod/read-tree', 'input' => ['depth' => 1]],
    ]]);
    check('batch liefert je Aufruf eine Antwort, Schreiben abgewiesen', is_array($gebuendelt)
        && ($gebuendelt['results'][0]['ok'] ?? null) === true
        && ($gebuendelt['results'][1]['ok'] ?? null) === false
        && ($gebuendelt['results'][2]['result']['root'] ?? null) === $baum['root'], wp_json_encode($gebuendelt));

    wp_set_current_user(0);
    check('batch weist einen Gast ab', is_wp_error($batch->execute(['calls' => [['ability' => 'taxmod/read-tree']]])));
    wp_set_current_user((int) ($admin[0] ?? 1));
}

echo "Seiten-Check nach dem Einspielen\n";

$site = wp_get_ability('taxmod/site-check');
check('site-check ist registriert und liest nur', $site !== null && ($site->get_meta_item('annotations')['readonly'] ?? null) === true);
if ($site !== null) {
    $stand = $site->execute(['plugins' => 'taxonomy', 'paths' => ['https://example.org/', '/?p=1']]);
    check('site-check nennt den Modeller mit Version, Fehlerlog und Seiten', is_array($stand)
        && array_filter(array_keys($stand['plugins'] ?? []), static fn (string $f): bool => str_contains($f, 'taxonomy')) !== []
        && isset($stand['fatals']['count'], $stand['ok'])
        && in_array($stand['fatals']['log'] ?? '', ['read', 'stale', 'none'], true)
        && ($stand['fatals']['log'] === 'read' || $stand['ok'] === false)
        && array_column($stand['pages'] ?? [], 'path') === ['/', '/?p=1'], wp_json_encode($stand));

    wp_set_current_user(0);
    check('site-check weist einen Gast ab', is_wp_error($site->execute([])));
    wp_set_current_user((int) ($admin[0] ?? 1));
}

echo "\n$ok ok, $bad failed\n";
exit($bad === 0 ? 0 : 1);
