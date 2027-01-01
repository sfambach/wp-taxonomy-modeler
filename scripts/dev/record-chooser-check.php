<?php declare(strict_types=1);

/**
 * A module asks for the records of one node as a tree and gets the node chooser's view: dialog, search field, the same rows.
 *
 *     php scripts/dev/record-chooser-check.php [path/to/wordpress]
 *
 * ⚠️ **[D-1084](../../docs/NewConcept/90-decision-log.md), his word:** *«ja sätze im baum passen»* — storage locations stay records
 * and are shown and chosen in the same tree as in the modeller. *A sandbox `__rc`: a node «Ort» with a name field and a field
 * «Übergeordnet» pointing at its own records; a chain Haus › Keller › Regal › Kiste, an excluded Garage with a child, an orphan
 * whose parent is a record of another node, and a cycle of two.*
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';

// ⚠️ **No check writes into the owner's model** — the bracket rolls everything back at the end.
require __DIR__ . '/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\Core\Model\RelationRecord;
use Taxmod\Core\Model\Type\TextType;
use Taxmod\Core\Model\TypedValue;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;
use Taxmod\WordPress\Persistence\WpdbRecordRepository;
use Taxmod\WordPress\Plugin;

wp_set_current_user(1);

if (! function_exists('wp_get_ability')) {
    echo "  SKIP this WordPress has no Abilities API\n";
    exit(0);
}

$apply = wp_get_ability('taxmod/apply');
$model = (int) get_option('taxmod_branch_model_id', 0);
$text  = (new WpdbNodeRepository())->byImplementations([TextType::class])[TextType::class]->id ?? 0;

if ($apply === null || $model === 0 || $text === 0) {
    echo "  FAIL scaffold missing (apply, Model, Text)\n";
    exit(1);
}

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

$namen = ['haus' => 'Haus', 'keller' => 'Keller', 'regal' => 'Regal', 'kiste' => 'Kiste', 'garage' => 'Garage', 'werkbank' => 'Werkbank', 'waise' => 'Waise', 'kreis1' => 'Kreis Eins', 'kreis2' => 'Kreis Zwei'];
$aenderungen = [
    ['op' => 'create_node', 'ref' => 'ort', 'name' => '__rc Ort', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'anderer', 'name' => '__rc Anderer', 'parent' => $model],
    ['op' => 'add_field', 'ref' => 'name', 'node' => '@ort', 'target' => $text, 'name' => '__rc Name'],
    ['op' => 'add_field', 'ref' => 'ueber', 'node' => '@ort', 'target' => '@ort', 'name' => '__rc Übergeordnet', 'kind' => 'aggregation'],
    ['op' => 'create_record', 'ref' => 'fremd', 'node' => '@anderer'],
    ['op' => 'create_node', 'ref' => 'nutzer', 'name' => '__rc Nutzer', 'parent' => $model],
    ['op' => 'add_field', 'ref' => 'platz', 'node' => '@nutzer', 'target' => '@ort', 'name' => '__rc Platz', 'kind' => 'aggregation'],
    ['op' => 'create_record', 'ref' => 'einer', 'node' => '@nutzer'],
];

foreach ($namen as $ref => $wort) {
    $aenderungen[] = ['op' => 'create_record', 'ref' => $ref, 'node' => '@ort'];
    $aenderungen[] = ['op' => 'set_values', 'record' => '@' . $ref, 'values' => ['@name' => '__rc ' . $wort]];
}

$geruest = $apply->execute(['dry_run' => false, 'changes' => $aenderungen]);

$pruefe(is_array($geruest), 'sandbox' . (is_wp_error($geruest) ? ' — ' . $geruest->get_error_message() : ''));

if (! is_array($geruest)) {
    exit(1);
}

$r       = $geruest['refs'];
$records = new WpdbRecordRepository();
$haenge  = static function (string $kind, string $vater) use ($records, $r): void {
    $records->putValue(new RelationRecord($r[$kind], $r['ueber'], '', TypedValue::ofRecordReference($r[$vater])));
};

$haenge('keller', 'haus');
$haenge('regal', 'keller');
$haenge('kiste', 'regal');
$haenge('werkbank', 'garage');
$haenge('waise', 'fremd');
$haenge('kreis1', 'kreis2');
$haenge('kreis2', 'kreis1');

$frage = static fn (array $args): string => (string) apply_filters(Plugin::RECORD_CHOOSER_FILTER, '', $args + [
    'name'         => 'lager[ort]',
    'node'         => $r['ort'],
    'parent_field' => $r['ueber'],
    'label_field'  => $r['name'],
    'form'         => 'lager-form',
]);

$tiefe = static function (string $html, int $satz): ?int {
    // *Each row carries its depth; the radio of a record sits in its row.*
    // *Since G7 (2026-12-03, D-1068) a row's state is a class beside `taxmod-tree-row`, so the class attribute is read up to its end.*
    foreach (explode('<div class="taxmod-tree-row', $html) as $zeile) {
        if (preg_match('~value="' . $satz . '"~', $zeile) === 1 && preg_match('~^[^"]*" data-depth="(\d+)"~', $zeile, $m) === 1) {
            return (int) $m[1];
        }
    }

    return null;
};

$html = $frage(['exclude' => [$r['garage']], 'preselected' => $r['regal'], 'unpickable' => [$r['haus']]]);

$pruefe(str_contains($html, 'taxmod-dialog'), 'a dialog, as in the node chooser');
$pruefe(str_contains($html, 'taxmod-tree-filter'), 'with the search field at the tree');
$pruefe(preg_match_all('~class="taxmod-tree-row[ "]~', $html) >= 7 && str_contains($html, 'taxmod-chooser-row'), 'the node chooser\'s own rows and cells');
$pruefe([$tiefe($html, $r['keller']), $tiefe($html, $r['regal']), $tiefe($html, $r['kiste'])] === [1, 2, 3], 'arranged by the «Übergeordnet» field: Keller 1, Regal 2, Kiste 3');
$pruefe(str_contains($html, '__rc Kiste') && str_contains($html, '__rc Haus'), 'the word comes from the label field');
$pruefe(! str_contains($html, '__rc Garage') && ! str_contains($html, '__rc Werkbank'), 'an excluded record is left out with its subtree');
$pruefe($tiefe($html, $r['waise']) === 0, 'a record whose parent is not among the records stands at the top level');
$pruefe($tiefe($html, $r['kreis1']) !== null && $tiefe($html, $r['kreis2']) !== null, 'a cycle does not hang and both records can be chosen');
$pruefe(! str_contains($html, 'value="' . $r['haus'] . '"') && str_contains($html, '__rc Haus'), 'an unpickable record is shown, without a radio');
$pruefe((bool) preg_match('~type="radio"[^>]*name="lager\[ort\]"~', $html) || (bool) preg_match('~name="lager\[ort\]"[^>]*type="radio"~', $html), 'the choice goes to the module\'s field name');
$pruefe(str_contains($html, 'form="lager-form"'), 'and to the module\'s form');
$pruefe((bool) preg_match('~value="' . $r['regal'] . '"[^>]*checked|checked[^>]*value="' . $r['regal'] . '"~', $html), 'the preselected record is chosen');

$ohne = (string) apply_filters(Plugin::RECORD_CHOOSER_FILTER, '', ['name' => 'lager[ort]', 'node' => $r['ort'], 'parent_field' => $r['ueber']]);
$pruefe(str_contains($ohne, '__rc Kiste') && $tiefe($ohne, $r['kiste']) === 3, 'without label_field the word the modeller\'s record chooser shows');

$ast = $frage(['root' => $r['keller']]);
$pruefe($tiefe($ast, $r['keller']) === 0 && $tiefe($ast, $r['kiste']) === 2 && ! str_contains($ast, '__rc Haus') && ! str_contains($ast, '__rc Waise'), 'root: only that record and what lies below it');

// ⚠️ *2026-11-18, measured on the stock's «Angekommen» (7 MB for 30 purchases): asked with `shared`, the tree stands once per page —
// each chooser holds a placeholder with its own choice, and the module takes the tree as a template (D-866).*
$stueck = static fn (string $html): string => preg_match('/data-taxmod-body="(b[0-9a-f]{12})"/', $html, $m) === 1 ? $m[1] : '';
$eins   = $frage(['name' => 'lager[a]', 'shared' => true, 'preselected' => $r['kiste']]);
$zwei   = $frage(['name' => 'lager[b]', 'shared' => true, 'preselected' => $r['keller']]);
$pruefe(! str_contains($eins, 'taxmod-tree-row') && str_contains($eins, 'taxmod-record-stub') && str_contains($eins, 'name="lager[a]" value="' . $r['kiste'] . '"'),
    'shared: the chooser holds a placeholder with its choice, not the tree');
$pruefe($stueck($eins) !== '' && $stueck($eins) === $stueck($zwei), 'shared: two choosers with different choices name the same tree');
$vorlagen = (string) apply_filters(Plugin::SHARED_TEMPLATES_FILTER, '');
$pruefe(substr_count($vorlagen, '<template class="taxmod-shared-body"') === 1 && str_contains($vorlagen, 'data-taxmod-body="' . $stueck($eins) . '"')
    && (str_contains($vorlagen, '__rc Kiste') || str_contains($vorlagen, 'data-taxmod-src=')), 'shared: the module gets that tree once, as a template');
$pruefe((string) apply_filters(Plugin::SHARED_TEMPLATES_FILTER, '') === '', 'shared: a template is handed out once');
$pruefe(str_contains($frage(['name' => 'lager[c]', 'shared' => true, 'form' => '']), 'taxmod-tree-row'), 'shared without a form: the tree stays in the piece');
$pruefe(str_contains($frage(['name' => 'lager[d]']), 'taxmod-tree-row') && (string) apply_filters(Plugin::SHARED_TEMPLATES_FILTER, '') === '', 'not asked: the tree stays in the piece, as before');

// ⚠️ *`CD-7`: the number of queries does not grow with the depth — four more levels under the Kiste, the same count.*
// ⚠️ *Since 2026-11-18 the choosers of one request share what they read until something is written
// ({@see \Taxmod\WordPress\Plugin::chooserScreen()}); both counts are therefore taken right after a write, as the deeper one always was.*
global $wpdb;
$wpdb->query('DO 0');
$vorher = $wpdb->num_queries;
$frage([]);
$flach = $wpdb->num_queries - $vorher;

// *And a second chooser over the same records reads them no second time — the stock draws one per purchase row.*
$vorher = $wpdb->num_queries;
$frage(['name' => 'lager[zweiter]']);
$zweiter = $wpdb->num_queries - $vorher;
$pruefe($zweiter < $flach && $zweiter <= 2, "a second chooser in the same request reads the records no second time — {$flach} queries, then {$zweiter}");

$tiefer = $apply->execute(['dry_run' => false, 'changes' => array_merge(...array_map(static fn (int $i): array => [
    ['op' => 'create_record', 'ref' => 'k' . $i, 'node' => $r['ort']],
    ['op' => 'set_values', 'record' => '@k' . $i, 'values' => [(string) $r['name'] => '__rc Ebene ' . $i]],
], range(1, 4)))]);

$vater = $r['kiste'];

foreach (range(1, 4) as $i) {
    $records->putValue(new RelationRecord($tiefer['refs']['k' . $i], $r['ueber'], '', TypedValue::ofRecordReference($vater)));
    $vater = $tiefer['refs']['k' . $i];
}

$vorher = $wpdb->num_queries;
$tief   = $frage([]);
$dann   = $wpdb->num_queries - $vorher;
// *At most the same: since 24.12. a write onto a record of known kind no longer asks for live presets again, so the deeper count,
// taken after such writes, may be one lower.*
$pruefe($tiefe($tief, $vater) === 7 && $dann <= $flach, "no query per level — {$flach} queries at depth 3, {$dann} at depth 7");

// D-1090, his word «links baum rechts detail»: the same tree on the page, a click opens the record, records can be dropped on records.
$fest = $frage(['inline' => true, 'pick_url' => admin_url('admin.php?page=lager&ort={id}'), 'drag' => true, 'preselected' => $r['regal'], 'suffix' => [$r['kiste'] => '(12)']]);
$pruefe(! str_contains($fest, 'taxmod-dialog') && str_contains($fest, 'taxmod-chooser-open') && str_contains($fest, 'taxmod-tree-filter'), 'inline: no dialog, the tree with its search field on the page');
$pruefe(str_contains($fest, 'data-taxmod-pick="') && str_contains($fest, 'ort=__ID__') && str_contains($fest, 'data-taxmod-drag="1"'), 'inline: the address a click opens and the drag switch');
$pruefe(str_contains($fest, '__rc Kiste (12)') && $tiefe($fest, $r['kiste']) === 3, 'inline: the suffix follows the word, the order stays');
$pruefe((bool) preg_match('~value="' . $r['regal'] . '"[^>]*checked|checked[^>]*value="' . $r['regal'] . '"~', $fest), 'inline: the opened record is the chosen one');
$pruefe(wp_script_is('taxmod-admin', 'enqueued'), 'inline: the modeller\'s script comes along');
// His report 2026-11-20 20:28 «ohne den anzuwählen … drücke und ziehe, dann passiert nichts»: a row's label drags its row, and a
// row drawn after the page becomes draggable when the pointer reaches it.
$skript = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/admin.js');
$pruefe(str_contains($skript, "schild.setAttribute( 'draggable', 'true' )") && str_contains($skript, "addEventListener( 'pointerdown', zeileZiehbar, true )"), 'inline: an unchosen row drags at once — its label is draggable, a later row on hover');

// ⚠️ **D-1521, his word 2026-11-20:** *«wenn die Struktur nur 1 tief ist … dann ist es eine Liste. Und wenn es tiefer ist, ist es ein Baum»*
// — the record editor's own field pointing at «Ort» shows the places as a tree by their «Übergeordnet», not as one flat list.
$editor = (string) apply_filters(Plugin::RECORD_EDITOR_FILTER, '', $r['einer'], admin_url('admin.php?page=__rc'));
$ast    = static fn (string $html, string $wort): bool => (bool) preg_match('~<summary[^>]*>(?:(?!</summary>).)*' . preg_quote($wort, '~') . '~s', $html);
$pruefe($ast($editor, '__rc Haus') && $ast($editor, '__rc Keller') && $ast($editor, '__rc Regal'), 'D-1521: the record editor shows records that carry a parent as a tree (Haus › Keller › Regal are branches)');
$pruefe(! $ast($editor, '__rc Werkbank') && str_contains($editor, '__rc Werkbank'), 'D-1521: a record without children is a leaf, not a branch');

// Earth r103: «+ «Wort» anlegen · Gruppe» is a WordPress .button (one line, fixed height) — it must wrap, not be cut.
$css = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/admin.css');
$pruefe((bool) preg_match('~\.wp-core-ui \.button\.taxmod-record-create \{[^}]*height: auto;[^}]*white-space: normal;~', $css), 'Earth r103: the create row of the chooser wraps (white-space normal, height auto) instead of being cut');

wp_set_current_user(0);
$pruefe($frage([]) === '', 'nothing for someone who may not shape the model');

exit($fehler === 0 ? 0 : 1);
