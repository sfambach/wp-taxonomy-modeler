<?php declare(strict_types=1);

/**
 * Der Satz-Block im Vergleich: der Hauptsatz ist markiert und steht an seinem Platz, die Ausgabe ist gepuffert, und jede Änderung am
 * Modell baut sie neu.
 *
 *     php scripts/dev/record-block-check.php [path/to/wordpress]
 *
 * ⚠️ **[D-919](../../docs/NewConcept/90-decision-log.md), [D-920](../../docs/NewConcept/90-decision-log.md), [D-924](../../docs/NewConcept/90-decision-log.md)
 * und [D-925](../../docs/NewConcept/90-decision-log.md).** *Seit D-924 steht ohne Position jede Spalte, wo die Liste sie nennt —
 * «vorn» und «Mitte» bleiben für Blöcke, die vorher geschrieben wurden.* *Gesucht wird die
 * Gestalt, kein Name: drei Sätze eines Knotens mit Werten für die eigenen Felder, und ein Satz, auf den ein anderer Satz zeigt, der
 * selbst auf einen dritten zeigt (der Fall der Messwerte: Testaufbau ← Messwert → Messgrösse).*
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';

// ⚠️ **Kein Wächter schreibt in das Modell des Eigentümers** — die Klammer dreht am Ende alles zurück.
require __DIR__ . '/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\WordPress\Plugin;
use Taxmod\WordPress\RecordBlock;

global $wpdb;
wp_set_current_user(0);

$p = $wpdb->prefix . 'taxmod_';

$rc     = new ReflectionClass(Plugin::class);
$plugin = $rc->newInstanceWithoutConstructor();
$rc->getProperty('file')->setValue($plugin, dirname(__DIR__, 2) . '/wp-taxonomy-modeler.php');

$block = new RecordBlock(static fn () => $plugin->screen(), dirname(__DIR__, 2) . '/wp-taxonomy-modeler.php');

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

// *Die Zahl der Abfragen eines Aufrufs — ein Treffer im Puffer kostet nur den Stand des Modells.*
$abfragen = static function (callable $tun) use ($wpdb): array {
    $vorher = $wpdb->num_queries;
    $aus    = $tun();

    return [$aus, $wpdb->num_queries - $vorher];
};

// ⚠️ *Grenzlauf 2026-11-17 ([D-1427](../../docs/NewConcept/90-decision-log.md)): fehlt eine der Gestalten im Bestand, legt der Wächter sie
// selbst an — drei Sätze mit zwei Textwerten, einem mehrfachen Auswahlfeld und zwei Verweisen auf andere Sätze.*
$fehltGestalt = (int) $wpdb->get_var(
    "SELECT COUNT(*) FROM {$p}relation_records v JOIN {$p}node_records r ON r.id = v.node_record_id AND r.record_type = 'user' AND r.relation_id = 0
      WHERE v.value_ref_kind = 'node' GROUP BY v.node_record_id, v.relation_id HAVING COUNT(*) >= 2 LIMIT 1"
) === 0 || (int) $wpdb->get_var(
    "SELECT COUNT(*) FROM {$p}relation_records v JOIN {$p}relation_records k ON k.node_record_id = v.node_record_id AND k.value_ref_kind = 'record'
        AND k.relation_id <> v.relation_id WHERE v.value_ref_kind = 'record'"
) === 0;

if ($fehltGestalt) {
    require_once __DIR__ . '/lib/beispiel.php';

    $text     = taxmodSaatKnoten(\Taxmod\Core\Model\Branch::DataTypes, 'Text');
    $aenderung = [
        ['op' => 'create_node', 'ref' => 'wahl', 'name' => '__rb Wahl', 'parent' => (int) get_option('taxmod_branch_constants_id'), 'class' => 'Choice'],
        ['op' => 'create_node', 'ref' => 'k1', 'name' => '__rb Erste', 'parent' => '@wahl', 'class' => 'Constant'],
        ['op' => 'create_node', 'ref' => 'k2', 'name' => '__rb Zweite', 'parent' => '@wahl', 'class' => 'Constant'],
        ['op' => 'create_node', 'ref' => 'ziel', 'name' => '__rb Ziel', 'parent' => 402],
        ['op' => 'add_field', 'ref' => 'zielname', 'node' => '@ziel', 'target' => $text, 'name' => '__rb Name', 'kind' => 'aggregation'],
        ['op' => 'create_record', 'ref' => 'z1', 'node' => '@ziel'],
        ['op' => 'set_values', 'record' => '@z1', 'values' => ['@zielname' => '__rb Ziel eins']],
        ['op' => 'create_record', 'ref' => 'z2', 'node' => '@ziel'],
        ['op' => 'set_values', 'record' => '@z2', 'values' => ['@zielname' => '__rb Ziel zwei']],
        ['op' => 'create_node', 'ref' => 'ding', 'name' => '__rb Ding', 'parent' => 402],
        ['op' => 'add_field', 'ref' => 'name', 'node' => '@ding', 'target' => $text, 'name' => '__rb Name', 'kind' => 'aggregation'],
        ['op' => 'add_field', 'ref' => 'notiz', 'node' => '@ding', 'target' => $text, 'name' => '__rb Notiz', 'kind' => 'aggregation'],
        ['op' => 'add_field', 'ref' => 'mehr', 'node' => '@ding', 'target' => '@wahl', 'name' => '__rb Mehr', 'kind' => 'aggregation', 'multiplicity' => '0..*'],
        ['op' => 'add_field', 'ref' => 'erst', 'node' => '@ding', 'target' => '@ziel', 'name' => '__rb Erster', 'kind' => 'aggregation'],
        ['op' => 'add_field', 'ref' => 'zweit', 'node' => '@ding', 'target' => '@ziel', 'name' => '__rb Zweiter', 'kind' => 'aggregation'],
    ];

    foreach ([1, 2, 3] as $n) {
        $aenderung[] = ['op' => 'create_record', 'ref' => "d{$n}", 'node' => '@ding'];
        $aenderung[] = ['op' => 'set_values', 'record' => "@d{$n}", 'values' => [
            '@name'  => "__rb Ding {$n}",
            '@notiz' => "__rb Notiz {$n}",
            '@mehr'  => ['values' => ['@k1', '@k2']],
            '@erst'  => '@z1',
            '@zweit' => '@z2',
        ]];
    }

    taxmodBeispiel($aenderung);
}

$drei = $wpdb->get_col(
    "SELECT r.id FROM {$p}node_records r
      WHERE r.record_type = 'user' AND r.relation_id = 0
        AND r.node_id = (SELECT r2.node_id FROM {$p}node_records r2 WHERE r2.record_type = 'user' AND r2.relation_id = 0
                          GROUP BY r2.node_id HAVING COUNT(*) >= 3 ORDER BY r2.node_id DESC LIMIT 1)
      ORDER BY r.id ASC LIMIT 3"
);

if (count($drei) < 3) {
    $pruefe(false, 'kein Knoten mit drei Sätzen — der Wächter prüft nichts');
    exit(1);
}

[$a, $b, $c] = array_map('intval', $drei);

$mitte = ['display' => RecordBlock::COMPARISON, 'record' => $c, 'records' => "{$a}, {$b}", 'position' => 'middle'];
$html  = $block->render($mitte);

preg_match_all('#<th(?: scope="col")? class="taxmod-comparison-value taxmod-comparison-(main|other)"#', $html, $koepfe);
$pruefe((array_count_values($koepfe[1])["main"] ?? 0) === 1, "genau eine Spalte ist der Hauptsatz #{$c}");
$pruefe($koepfe[1] === ['other', 'main', 'other'], 'in der Mitte: Vergleich, Hauptsatz, Vergleich');

$vorn = $block->render(['position' => 'front'] + $mitte);
preg_match_all('#<th(?: scope="col")? class="taxmod-comparison-value taxmod-comparison-(main|other)"#', $vorn, $koepfe);
$pruefe($koepfe[1] === ['main', 'other', 'other'], 'vorn: der Hauptsatz zuerst');

$liste = $block->render(['display' => RecordBlock::COMPARISON, 'record' => $b, 'records' => "{$c}, {$b}, {$a}"]);
preg_match_all('#<th(?: scope="col")? class="taxmod-comparison-value taxmod-comparison-(main|other)"#', $liste, $koepfe);
$pruefe($koepfe[1] === ['other', 'main', 'other'], 'ohne Position: die Reihenfolge der Liste, der Hauptsatz an seinem Platz (D-924)');

// *Die eigenen Felder, gewählt: genau die Zeilen der gewählten Felder mit einem Wert, und keine Nummer eines Teils in einer Zelle (D-925).*
$felder = $wpdb->get_col($wpdb->prepare(
    "SELECT DISTINCT v.relation_id FROM {$p}relation_records v
      WHERE v.node_record_id IN (%d, %d) AND v.value_ref IS NULL AND COALESCE(v.value_text, v.value_decimal, v.value_int) IS NOT NULL
      ORDER BY v.relation_id LIMIT 2",
    $a,
    $b
));
$eigene = $block->render(['display' => RecordBlock::COMPARISON, 'record' => $a, 'records' => "{$a}, {$b}", 'rowFields' => implode(',', $felder)]);
$pruefe(substr_count($eigene, '<tr') - 1 === count($felder) && count($felder) > 0, 'gewählte Felder: eine Zeile je Feld (' . count($felder) . ')');
$pruefe(preg_match('#<td class="taxmod-comparison-value[^"]*">\#\d+</td>#', $eigene) === 0, 'keine Satznummer statt eines Werts');

// *D-991, sein Wort: «dass man Display von dem trennt … wenn da nichts ausgewählt ist, dann nimmt er das eigentliche Rekord».*
$mitWerten = $wpdb->get_row(
    "SELECT v.node_record_id AS satz, MIN(v.relation_id) AS feld, COUNT(DISTINCT v.relation_id) AS n FROM {$p}relation_records v
       JOIN {$p}node_records r ON r.id = v.node_record_id AND r.relation_id = 0
      WHERE v.value_text IS NOT NULL GROUP BY v.node_record_id HAVING n >= 2 ORDER BY v.node_record_id LIMIT 1"
);

if ($mitWerten === null) {
    $pruefe(false, 'kein Satz mit zwei Textwerten — Form und Tabelle aus D-991 ungeprüft');
} else {
    $tabelle = $block->render(['display' => RecordBlock::TABLE, 'record' => (int) $mitWerten->satz]);
    $eine    = $block->render(['display' => RecordBlock::TABLE, 'record' => (int) $mitWerten->satz, 'rowFields' => (string) $mitWerten->feld]);
    $pruefe(str_contains($tabelle, '<table') && substr_count($tabelle, '<th') > substr_count($eine, '<th') && substr_count($eine, '<th') >= 1, 'Tabelle ohne «Über Feld»: der Satz selbst als eine Zeile; ohne Auswahl alle Spalten, sonst die gewählten');
    $form = $block->render(['display' => 'record', 'record' => (int) $mitWerten->satz, 'rowFields' => (string) $mitWerten->feld]);
    $voll = $block->render(['display' => 'record', 'record' => (int) $mitWerten->satz]);
    $pruefe($form !== '' && strlen(strip_tags($form)) < strlen(strip_tags($voll)), 'Form mit gewählten Feldern zeigt nur diese');

    // *D-1214, sein Wort: «so dass man einschliessen oder ausschliessen wählen kann».*
    $ohne      = $block->render(['display' => 'record', 'record' => (int) $mitWerten->satz, 'rowFields' => (string) $mitWerten->feld, 'excludeFields' => true]);
    $ohneSpalte = $block->render(['display' => RecordBlock::TABLE, 'record' => (int) $mitWerten->satz, 'rowFields' => (string) $mitWerten->feld, 'excludeFields' => true]);
    $pruefe(
        $ohne !== '' && strlen(strip_tags($ohne)) < strlen(strip_tags($voll)) && strip_tags($ohne) !== strip_tags($form),
        'Form mit «ausblenden» zeigt alle Felder ausser den gewählten (D-1214)'
    );
    $pruefe(substr_count($ohneSpalte, '<th') === substr_count($tabelle, '<th') - 1, 'Tabelle mit «ausblenden» hat genau die gewählte Spalte weniger (D-1214)');
}

// *Ein Feld mit mehreren Werten nennt alle — die Zusammenfassung allein nannte nur den ersten.*
$viele = $wpdb->get_row(
    "SELECT v.node_record_id AS satz, v.relation_id AS feld, COUNT(*) AS n FROM {$p}relation_records v
       JOIN {$p}node_records r ON r.id = v.node_record_id AND r.record_type = 'user' AND r.relation_id = 0
      WHERE v.value_ref_kind = 'node' GROUP BY v.node_record_id, v.relation_id HAVING n >= 2 ORDER BY v.node_record_id DESC LIMIT 1"
);

if ($viele === null) {
    $pruefe(false, 'kein Satz mit mehreren Knotenwerten in einem Feld — ungeprüft');
} else {
    $mehrfach = $block->render(['display' => RecordBlock::COMPARISON, 'record' => (int) $viele->satz, 'records' => (string) $viele->satz, 'rowFields' => (string) $viele->feld]);
    preg_match('#<td class="taxmod-comparison-value[^"]*">([^<]*)</td>#', $mehrfach, $zelle);
    $pruefe(count(explode(', ', $zelle[1] ?? '')) === (int) $viele->n, "alle {$viele->n} Werte von #{$viele->feld} in einer Zelle");
}

// *Die Seitenleiste fragt über REST — nur wer Beiträge schreiben darf, bekommt Antwort.*
do_action('rest_api_init');
$frage = static fn (string $pfad): WP_REST_Response => rest_do_request(new WP_REST_Request('GET', $pfad));
$pruefe($frage('/taxmod/v1/block-record-node/' . $a)->get_status() === 401, 'ohne Anmeldung keine Antwort der Seitenleiste');

$admin = (int) $wpdb->get_var("SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = '{$wpdb->prefix}capabilities' AND meta_value LIKE '%administrator%' LIMIT 1");
wp_set_current_user($admin);
$knoten = (int) ($frage('/taxmod/v1/block-record-node/' . $a)->get_data()['node'] ?? 0);
$antwort = $knoten === 0 ? [] : $frage('/taxmod/v1/block-node/' . $knoten)->get_data();
$pruefe(in_array($a, array_column($antwort['records'] ?? [], 'id'), true), "der Knoten #{$knoten} nennt seine Sätze mit Namen");

// Stefan 23.12.: im Block-Editor wählt der Block seine Sätze im einen Baumdialog (D-1747) — dessen Skript und der Träger seiner
// Adressen (Knoten, Suche) müssen dort sein, sonst tut «+» nichts.
do_action('enqueue_block_editor_assets');
ob_start();
do_action('admin_footer');
$fuss = (string) ob_get_clean();
$pruefe(wp_script_is('taxmod-admin', 'enqueued') && str_contains($fuss, 'taxmod-pick-words') && str_contains($fuss, 'data-record-nodes='),
    'Block-Editor: Baumdialog-Skript geladen, Träger mit Knoten- und Suchadresse in der Seite');
$skript = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/record-block.js');
$dialog = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/admin.js');
$pruefe(str_contains($skript, "'taxmod-record-chosen'") && str_contains($skript, "'data-under'") && ! str_contains($skript, "label: __( 'Record', 'taxmod' )")
    && str_contains($dialog, "new CustomEvent( 'taxmod-record-chosen'"),
    'Block: «+» und «Satz wählen» öffnen den Baumdialog am Knoten des Blocks; der Dialog meldet den Satz (kein Combobox-Wähler mehr)');
wp_set_current_user(0);

[, $zweiter] = $abfragen(static fn (): string => $block->render($mitte));
$pruefe($zweiter <= 1, "der zweite Aufruf kommt aus dem Puffer ({$zweiter} Abfrage)");

// D-919 (sein Wort 2026-12-08): eine Änderung an einem Satz eines anderen Knotens lässt den Stempel des Blocks stehen.
$knotenC = (int) $wpdb->get_var($wpdb->prepare("SELECT node_id FROM {$p}node_records WHERE id = %d", $c));
$fremd   = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}node_records WHERE record_type = 'user' AND relation_id = 0 AND node_id <> %d ORDER BY id DESC LIMIT 1", $knotenC));
$hoch    = (int) $wpdb->get_var("SELECT MAX(id) FROM {$p}changelog") + 1000;
$vorher  = \Taxmod\WordPress\Persistence\BlockStamps::stampOf([$knotenC]);
\Taxmod\WordPress\Persistence\BlockStamps::noteWrite($hoch, $fremd, 'record_value', '__record-block-check');
\Taxmod\WordPress\Persistence\BlockStamps::flush();
$pruefe($fremd === 0 || \Taxmod\WordPress\Persistence\BlockStamps::stampOf([$knotenC]) === $vorher, "eine Änderung an Satz #{$fremd} eines anderen Knotens lässt den Stempel von Knoten #{$knotenC} stehen");

// ⚠️ *Eine Änderung an einem Satz des Blocks hebt den Stempel seines Knotens — die Klammer nimmt die Option am Ende zurück.*
\Taxmod\WordPress\Persistence\BlockStamps::noteWrite($hoch + 1, $c, 'record_value', '__record-block-check');
\Taxmod\WordPress\Persistence\BlockStamps::flush();
[$neu, $danach] = $abfragen(static fn (): string => $block->render($mitte));
$pruefe($danach > 1 && $neu === $html, "nach einer Änderung wird neu gebaut ({$danach} Abfragen), gleiches Ergebnis");

// D-1738 (Prüftor 09.12., Bedingung 5): counts that name their nodes stay through a write in another node and are counted
// again after a write in one of theirs — on the stamps of D-1733, not on the generation every record write raises.
$gezaehlt = 0;
$zaehler  = static function () use (&$gezaehlt): array {
    ++$gezaehlt;

    return ['n' => $gezaehlt];
};
$quelle = '__record-block-check.' . $hoch;
\Taxmod\WordPress\Admin\Tiles::cachedCountsOf([$knotenC], $quelle, $zaehler);
\Taxmod\WordPress\Persistence\BlockStamps::noteWrite($hoch + 2, $fremd, 'record_value', '__record-block-check');
\Taxmod\WordPress\Persistence\BlockStamps::flush();
\Taxmod\WordPress\Admin\Tiles::cachedCountsOf([$knotenC], $quelle, $zaehler);
$pruefe($fremd === 0 || $gezaehlt === 1, "D-1738: Zähler über Knoten #{$knotenC} bleiben nach einer Änderung an Satz #{$fremd} eines anderen Knotens ({$gezaehlt} Zählung)");
\Taxmod\WordPress\Persistence\BlockStamps::noteWrite($hoch + 3, $c, 'record_value', '__record-block-check');
\Taxmod\WordPress\Persistence\BlockStamps::flush();
\Taxmod\WordPress\Admin\Tiles::cachedCountsOf([$knotenC], $quelle, $zaehler);
$pruefe($gezaehlt === 2, "D-1738: nach einer Änderung in Knoten #{$knotenC} wird neu gezählt ({$gezaehlt} Zählungen)");
delete_transient('taxmod_tiles_' . md5('nodes:' . $knotenC . '|' . $quelle));

$verweis = $wpdb->get_row(
    "SELECT v.relation_id AS via, v.value_ref AS spalte, k.relation_id AS zeile, k.value_ref AS ziel, w.relation_id AS wert
       FROM {$p}relation_records v
       JOIN {$p}node_records r ON r.id = v.node_record_id AND r.record_type = 'user'
       JOIN {$p}relation_records k ON k.node_record_id = v.node_record_id AND k.value_ref_kind = 'record' AND k.relation_id <> v.relation_id
       -- *Eine Zeile ohne Wert fällt weg (D-922) — also ein Verweisender, der auch einen Wert trägt.*
       JOIN {$p}relation_records w ON w.node_record_id = v.node_record_id AND w.value_ref IS NULL
                                  AND COALESCE(w.value_text, w.value_decimal, w.value_int) IS NOT NULL
      WHERE v.value_ref_kind = 'record' ORDER BY v.id DESC LIMIT 1"
);

if ($verweis === null) {
    $pruefe(false, 'kein Satz, der auf zwei andere zeigt — die Zeilen aus Verweisen sind ungeprüft');
} else {
    $html = $block->render([
        'display' => RecordBlock::COMPARISON,
        'record'  => (int) $verweis->spalte,
        'via'     => (int) $verweis->via,
        'rowKey'  => (int) $verweis->zeile,
        'value'   => (int) $verweis->wert,
    ]);

    $pruefe(substr_count($html, '<tr') >= 2, "Zeilen aus den Sätzen, die über #{$verweis->via} auf #{$verweis->spalte} zeigen");
}

exit($fehler === 0 ? 0 : 1);
