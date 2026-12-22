<?php declare(strict_types=1);

/**
 * One tree in two sizes and the data view of a node (D-1610, his word 2026-12-01: «eine Ganzseitenbaumansicht», «eine schicke
 * Datenansicht des Knotens»), as a failing check: a host that says nothing keeps the page as it was; a host that asks for the
 * big tree gets it over the whole width while no node is chosen; the acts a host leaves out are missing from the row and refused
 * at the server; the data view comes first, links stay on the host's page and never lead to the modeller's; a search shows the
 * hits with their path; the fold state rides with every link.
 *
 *     WP_ROOT=/path/to/wordpress php scripts/dev/big-tree-check.php
 */

define('WP_ADMIN', true);
define('WP_USE_THEMES', false);

require (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress') . '/wp-load.php';

// ⚠️ **Kein Wächter schreibt in das Modell des Eigentümers** — siehe `lib/no-write.php`.
require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

wp_set_current_user(1);

ob_start();
$finished = false;
register_shutdown_function(static function () use (&$finished): void {
    if (! $finished) {
        echo "\nbig-tree-check: FAIL — abgebrochen, bevor alle Zusagen geprüft waren\n";
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        exit(1);
    }
});

use Taxmod\Core\Model\Branch;
use Taxmod\Core\Service\ModelEditor;
use Taxmod\WordPress\Plugin;
use Taxmod\WordPress\Persistence\{SeededFrameworkNodes, WpdbChangelog, WpdbNodeRepository, WpdbRelationRepository};
use Taxmod\WordPress\SystemClock;

register_shutdown_function(static fn (): int => \Taxmod\WordPress\Persistence\Schema::forgetOrphanLabels());

$nodes     = new WpdbNodeRepository();
$relations = new WpdbRelationRepository();
$log       = new WpdbChangelog(new SystemClock());
$fw        = new SeededFrameworkNodes($nodes, $relations, $log);
$editor    = new ModelEditor($nodes, $relations, $fw, $log);

$failed = 0;
$say    = static function (bool $ok, string $what) use (&$failed): void {
    printf("  %-4s %s\n", $ok ? 'ok' : 'FAIL', $what);
    $failed += $ok ? 0 : 1;
};

$ast   = $editor->createNode('__bt Ast', $fw->rootOf(Branch::Model)->id);
$kind  = $editor->createNode('__bt Kind', $ast->id);
$kind2 = $editor->createNode('__bt Kind 2', $ast->id);
$enkel = $editor->createNode('__bt Enkel', $kind2->id);

$r      = new ReflectionClass(Plugin::class);
$plugin = $r->newInstanceWithoutConstructor();
$r->getProperty('file')->setValue($plugin, dirname(__DIR__, 2) . '/wp-taxonomy-modeler.php');

$host = 'taxmod-__bt-host';
add_filter(Plugin::NODE_SCREEN_HOSTS_FILTER, static fn (array $hosts): array => [...$hosts, $host]);

$row  = static fn (string $html, int $id): bool => str_contains($html, 'id="taxmod-node-' . $id . '"');
$icons = static function (string $html, int $id): array {
    $start = strpos($html, 'id="taxmod-node-' . $id . '"');
    $next  = $start === false ? false : strpos($html, 'id="taxmod-node-', $start + 10);
    preg_match_all('/dashicons-([a-z0-9-]+)/', $start === false ? '' : substr($html, $start, $next === false ? null : $next - $start), $found);

    return array_values(array_unique($found[1]));
};
$draw = static function (array $get) use ($plugin, $ast, $host): string {
    $_GET = $get + ['taxmod_collapsed' => 'none'];

    return $plugin->screen()->embeddedIn($ast->id, $host)->render();
};
// *A link to the modeller's own page — `page=taxmod` followed by the end of the value, not a host named `taxmod-…`.*
$toModeller = static fn (string $html): bool => preg_match('/page=taxmod(&|&amp;|"|\')/', $html) === 1;

echo "== ein Gastgeber, der nichts sagt, behält die Seite ==\n";
$plain = $draw([]);
$say(! str_contains($plain, 'taxmod-tree-big'), 'kein grosser Baum ohne Wunsch');
$say(in_array('move', $icons($plain, $kind->id), true) && in_array('arrow-up-alt2', $icons($plain, $kind->id), true), 'alle Akte stehen in der Zeile');

// Stefan 19.12.: «Verschieben» in a row of the big tree (no node chosen) opens the shared tree — it has to be on the page.
add_filter(Plugin::NODE_SCREEN_OPTIONS_FILTER, $bigMove = static fn (array $o, string $h): array => $h === $host ? ['big_tree' => true] : $o, 10, 2);
$bigWithMove = $draw([]);
$say(str_contains($bigWithMove, 'taxmod-tree-big') && in_array('move', $icons($bigWithMove, $kind->id), true)
    && substr_count($bigWithMove, 'class="taxmod-shared-pick"') === 1, 'grosser Baum mit Verschieben: der gemeinsame Auswahlbaum steht da');
remove_filter(Plugin::NODE_SCREEN_OPTIONS_FILTER, $bigMove, 10);

$options = static fn (array $o, string $h): array => $h === $host ? ['acts' => ['add', 'rename', 'duplicate', 'trash', 'hide'], 'big_tree' => true, 'data_tab' => true] : $o;
add_filter(Plugin::NODE_SCREEN_OPTIONS_FILTER, $options, 10, 2);

echo "\n== ein Baum, zwei Grössen ==\n";
$big = $draw([]);
$say(str_contains($big, 'taxmod-node-layout taxmod-tree-big') && ! str_contains($big, 'taxmod-detail-pane'), 'ohne gewählten Knoten steht der Baum über die ganze Breite, ohne Detailhälfte');
$say($row($big, $kind->id) && $row($big, $enkel->id), 'derselbe Baum mit allen Zeilen');
$GLOBALS['title'] = '__bt Seite';
$chosen = $draw(['taxmod_node' => (string) $kind->id]);
unset($GLOBALS['title']);
// D-1704, Stefan 04.12. (changes this check visibly): «wenn du draufklickst, kriegst du dann die Detailansicht. Und mit zurück kannst du wieder in
// die Mengenansicht» — the chosen node stands alone over the whole width; the narrow tree beside it is gone.
$say(! str_contains($chosen, 'taxmod-tree-big') && ! str_contains($chosen, 'class="taxmod-tree-pane') && str_contains($chosen, 'taxmod-detail-column-full') && str_contains($chosen, 'taxmod-detail-pane'),
    'mit gewähltem Knoten steht der Knoten allein über die ganze Breite, ohne Baum daneben');
$back = preg_match('/class="taxmod-record-bar taxmod-tree-back"><a [^>]*href="([^"]*)"/', $chosen, $hit) === 1 ? html_entity_decode($hit[1]) : '';
$say($back !== '' && str_contains($back, 'page=' . $host) && ! str_contains($back, 'taxmod_node='),
    '«Zurück zum Baum» führt auf derselben Seite in den Baum, ohne gewählten Knoten');
$say(strpos($chosen, 'taxmod-record-head') < strpos($chosen, 'taxmod-tree-back') && preg_match('/class="taxmod-record-bar taxmod-tree-back"><a [^>]*>.*?<div class="taxmod-head-toolbar">/s', $chosen) === 1
    && str_contains($chosen, '__bt Seite – ' . esc_html($kind->name)), 'O1b/O4: Name groß im Seitenkopf, darunter der Kopf, dann «Zurück zum Baum» mit den Akten in einer Leiste');
$say(preg_match('/data-taxmod-carry="[^"]*\btaxmod_collapsed\b/', $big) === 1, 'der Faltzustand reist mit jedem Link');

echo "\n== Akte je Gastgeber ==\n";
$imBaum = $icons($big, $kind->id);
$say(! in_array('move', $imBaum, true) && ! in_array('arrow-up-alt2', $imBaum, true) && ! in_array('arrow-down-alt2', $imBaum, true),
    'Verschieben und Reihenfolge fehlen in der Zeile (' . implode(' ', $imBaum) . ')');
$say(in_array('edit', $imBaum, true) && in_array('plus-alt2', $imBaum, true), 'Umbenennen und Anlegen bleiben');
$say(! str_contains($chosen, 'class="taxmod-pick-submit" hidden name="do" value="move"'), 'auch der Kopf des Knotens bietet kein Verschieben');

final class BigTreeStop extends RuntimeException
{
}

$went = '';
add_filter('wp_redirect', static function (string $to) use (&$went): never {
    $went = $to;
    throw new BigTreeStop();
}, 1);

$aktion = (string) (new ReflectionClass(\Taxmod\WordPress\Admin\NodesScreen::class))->getConstant('ACTION');
$post   = static function (string $do, int $id, int $target = 0) use ($plugin, $aktion, $ast, $host, &$went): string {
    $went     = '';
    $_GET     = [];
    $_POST    = wp_slash(['action' => $aktion, 'id' => (string) $id, 'do' => $do, 'target' => (string) $target, 'taxmod_scope' => (string) $ast->id,
        'taxmod_host' => $host, '_taxmod_nonce' => wp_create_nonce($aktion . '_' . $id)]);
    $_REQUEST = $_POST;
    try {
        $plugin->screen()->handlePost();
    } catch (BigTreeStop) {
    }

    return $went === '' ? '' : \Taxmod\WordPress\Admin\ListPage::messages();
};
$parent = static fn (int $id): ?int => $editor->find($id)?->parentId();
$say(str_contains($post('move', $enkel->id, $kind->id), __('This page does not allow this.', 'taxmod')) && $parent($enkel->id) === $kind2->id,
    'ein Verschieben wird am Server abgelehnt und der Knoten bleibt');
$say(str_contains($post('up', $kind2->id), __('This page does not allow this.', 'taxmod')), 'ebenso die Reihenfolge');
$say(! str_contains($post('rename', $kind->id), __('This page does not allow this.', 'taxmod')), 'ein erlaubter Akt wird nicht abgelehnt');
$_POST = $_REQUEST = [];

echo "\n== Datenansicht ==\n";
$data = $draw(['taxmod_node' => (string) $kind2->id]);
$say(strpos($data, '>' . esc_html__('Data', 'taxmod') . '<') !== false && strpos($data, '>' . esc_html__('Data', 'taxmod') . '<') < strpos($data, '>' . esc_html__('Fields', 'taxmod') . '<'),
    '«Daten» ist der erste Reiter, «Felder» folgt (O3)');
$say(str_contains($data, esc_html__('Used by', 'taxmod')) && str_contains($data, esc_html__('Below it', 'taxmod')), 'sie zeigt Felder, Verwendungen und was darunter liegt');
$say(str_contains($data, 'taxmod_node=' . $enkel->id) && str_contains($data, 'page=' . $host), 'der Knoten darunter ist ein Link auf die Seite des Gastgebers');
$say(! $toModeller($big) && ! $toModeller($data), 'kein Link führt auf die Seite des Modellers');

echo "\n== Suche mit Pfad ==\n";
$hit = $draw(['taxmod_search' => '__bt Enkel']);
$say($row($hit, $enkel->id) && $row($hit, $kind2->id) && $row($hit, $ast->id), 'der Treffer steht mit seinem Weg da');
$say(! $row($hit, $kind->id), 'was nicht passt und nicht auf dem Weg liegt, fehlt');

remove_filter(Plugin::NODE_SCREEN_OPTIONS_FILTER, $options, 10);
$_GET = [];

echo $failed === 0 ? "\nbig-tree-check: ok\n" : "\nbig-tree-check: {$failed} FAIL\n";
$finished = true;
ob_end_flush();
exit($failed === 0 ? 0 : 1);
