<?php declare(strict_types=1);

/**
 * Verschieben warnt vor wegfallenden geerbten Feldern — erst die Bestätigung zieht um (D-155, F47).
 *
 *     php scripts/dev/move-loses-fields-check.php [path/to/wordpress]
 *
 * ⚠️ **F47 (19.12.):** «Motortreiber» ging von «Module» nach «Motoren» ohne ein Wort; neun Felder mit Werten in vier Sätzen
 * waren danach nur noch versteckt. [D-155](../../docs/NewConcept/90-decision-log.md) verlangt die Warnung **vor** dem Umzug,
 * mit Feldnamen und der Zahl der Sätze, die dort einen Wert haben.
 *
 * ```mermaid
 * flowchart LR
 *   M["__lf Module · Feld __lf Typ"] --> T["__lf Treiber · Satz mit Typ"]
 *   T -->|"move nach __lf Motoren"| W["Seite nennt __lf Typ (1 Satz) · nichts zieht"]
 *   W -->|"Bestätigung"| U["Treiber unter Motoren · Wert bleibt gespeichert"]
 * ```
 *
 * @see docs/NewConcept/20-interaction.md
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';

// ⚠️ **Kein Wächter schreibt in das Modell des Eigentümers** — die Klammer dreht am Ende alles zurück.
require __DIR__ . '/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\Core\Model\Branch;
use Taxmod\Core\Model\TypedValue;
use Taxmod\Core\Model\Type\TextType;
use Taxmod\Core\Service\DataEntry;
use Taxmod\Core\Service\ModelEditor;
use Taxmod\WordPress\Persistence\Schema;
use Taxmod\WordPress\Persistence\SeededFrameworkNodes;
use Taxmod\WordPress\Persistence\WpdbChangelog;
use Taxmod\WordPress\Persistence\WpdbLabelRepository;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;
use Taxmod\WordPress\Persistence\WpdbRecordRepository;
use Taxmod\WordPress\Persistence\WpdbRelationRepository;
use Taxmod\WordPress\Plugin;
use Taxmod\WordPress\SystemClock;

register_shutdown_function(static fn (): int => Schema::forgetOrphanLabels());

$passed = 0;
$failed = 0;

function check(string $what, bool $ok, string $detail = ''): void
{
    global $passed, $failed;

    if ($ok) {
        $passed++;
        echo "  ok   {$what}\n";

        return;
    }

    $failed++;
    echo "  FAIL {$what}" . ($detail === '' ? '' : " — {$detail}") . "\n";
}

global $wpdb;

$log       = new WpdbChangelog(new SystemClock());
$nodes     = new WpdbNodeRepository();
$relations = new WpdbRelationRepository();
$rows      = new WpdbRecordRepository();
$framework = new SeededFrameworkNodes($nodes, $relations, $log);
$editor    = new ModelEditor($nodes, $relations, $framework, $log, new WpdbLabelRepository(), $rows);
$data      = new DataEntry($rows, $relations, $nodes, $framework, new SystemClock(), $log);

wp_set_current_user(1);

function seite(int $nodeId, array $umstaende = []): string
{
    $_GET = ['page' => 'taxmod-nodes', 'taxmod_node' => (string) $nodeId, ...$umstaende];

    $rc     = new ReflectionClass(Plugin::class);
    $plugin = $rc->newInstanceWithoutConstructor();
    $rc->getProperty('file')->setValue($plugin, __FILE__);

    $markup = $plugin->screen()->render();
    $_GET   = [];

    return $markup;
}

/** Den Akt abschicken, wie das Seitenformular ihn abschickt — und die Antwort aus der Weiterleitung lesen. */
function abschicken(array $post): array
{
    $_POST    = $post;
    $_REQUEST = $post;
    $GLOBALS['taxmod_letzte_adresse'] = '';

    $fang = static function (string $ort): string {
        $GLOBALS['taxmod_letzte_adresse'] = $ort;

        throw new RuntimeException('redirect');
    };

    add_filter('wp_redirect', $fang, 1);

    $rc     = new ReflectionClass(Plugin::class);
    $plugin = $rc->newInstanceWithoutConstructor();
    $rc->getProperty('file')->setValue($plugin, __FILE__);

    try {
        $plugin->screen()->handlePost();
    } catch (RuntimeException) {
    } finally {
        remove_filter('wp_redirect', $fang, 1);
        $_POST    = [];
        $_REQUEST = [];
    }

    parse_str((string) parse_url((string) $GLOBALS['taxmod_letzte_adresse'], PHP_URL_QUERY), $teile);

    return ['nachricht' => rawurldecode((string) ($teile['taxmod_message'] ?? '')), 'umstaende' => $teile];
}

function verschieben(int $nodeId, int $target, bool $bestaetigt = false): array
{
    return abschicken([
        'do'            => 'move',
        'id'            => (string) $nodeId,
        '_taxmod_nonce' => wp_create_nonce('taxmod_node_' . $nodeId),
        'target'        => (string) $target,
        ...($bestaetigt ? ['taxmod_move_confirm' => '1'] : []),
    ]);
}

$text = $editor->nodeImplementing(TextType::class);

if ($text === null) {
    echo "  FAIL `Text` fehlt im Gerüst\n";

    exit(1);
}


echo "== die Wiese: Module mit Feld, darunter ein Treiber mit Wert; Motoren daneben ==\n";

$modellWurzel = $framework->rootOf(Branch::Model);
$module  = $editor->createNode('__lf Module', $modellWurzel->id);
$typ     = $editor->addField($module->id, $text->id, '__lf Typ');
$treiber = $editor->createNode('__lf Treiber', $module->id);
$motoren = $editor->createNode('__lf Motoren', $modellWurzel->id);
$satz    = $data->create($treiber->id);
$data->put($satz->id, $typ->id, TypedValue::ofText('__lf H-Brücke'));

echo "\n== 1. ohne Bestätigung: nichts zieht, die Seite nennt Feld und Sätze ==\n";

$antwort = verschieben($treiber->id, $motoren->id);
check('die Antwort verlangt die Bestätigung', str_contains($antwort['nachricht'], '1 field') && str_contains($antwort['nachricht'], 'confirm below'), $antwort['nachricht']);
check('der Knoten steht noch unter Module', $editor->find($treiber->id)?->parentNodeId === $module->id);

$umstand = (string) ($antwort['umstaende']['taxmod_move_loses'] ?? '');
check('die Weiterleitung trägt den wartenden Umzug', $umstand === "{$treiber->id}:{$motoren->id}", $umstand);

$markup = seite($treiber->id, ['taxmod_move_loses' => $umstand]);
check('die Seite nennt das Feld mit seinem Satz', str_contains($markup, '__lf Typ (1 record with a value)') || str_contains($markup, '__lf Typ (1 Satz mit Wert)'), substr(strip_tags($markup), 0, 300));
check('und zeigt den Knopf mit Ziel', str_contains($markup, 'name="taxmod_move_confirm_fields"') && str_contains($markup, 'name="target" value="' . $motoren->id . '"'));

echo "\n== 2. mit Bestätigung: der Knoten zieht um, der Wert bleibt gespeichert ==\n";

$antwort = abschicken([
    'do'                         => 'move',
    'id'                         => (string) $treiber->id,
    '_taxmod_nonce'              => wp_create_nonce('taxmod_node_' . $treiber->id),
    'target'                     => (string) $motoren->id,
    'taxmod_move_confirm_fields' => '1',
]);
check('der Umzug ist durch', $editor->find($treiber->id)?->parentNodeId === $motoren->id, $antwort['nachricht']);
check('der Wert steht noch in der Tabelle', (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Schema::table('relation_records') . ' WHERE node_record_id = %d AND relation_id = %d', $satz->id, $typ->id)) === 1);

echo "\n== 3. ein Umzug ohne Verlust fragt nicht ==\n";

$antwort = verschieben($treiber->id, $modellWurzel->id);
check('nach oben unter Model geht sofort', $editor->find($treiber->id)?->parentNodeId === $modellWurzel->id, $antwort['nachricht']);

echo "\n{$passed} ok, {$failed} failed\n";

exit($failed === 0 ? 0 : 1);
