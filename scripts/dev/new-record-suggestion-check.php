<?php declare(strict_types=1);

/**
 * «New record» under a filter shows the filter's values in the new record's form, as a suggestion (D-1590 point 2).
 *
 *     php scripts/dev/new-record-suggestion-check.php [path/to/wordpress]
 *
 * ```mermaid
 * flowchart LR
 *   F["filter: Bauform = SMD, Name = 10k"] --> N["New record #n"]
 *   N --> V["form of #n: SMD chosen, 10k typed"]
 *   N --> S["nothing stored until Save"]
 *   O["other record, same filter"] --> X["form stays empty"]
 * ```
 *
 * @see docs/NewConcept/90-decision-log.md D-1590
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';

// ⚠️ **Kein Wächter schreibt in das Modell des Eigentümers** — die Klammer dreht am Ende alles zurück.
require __DIR__ . '/lib/no-write.php';
require __DIR__ . '/lib/english.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\Core\Model\Branch;
use Taxmod\Core\Model\RelationKind;
use Taxmod\Core\Model\SimpleType;
use Taxmod\Core\Service\DataEntry;
use Taxmod\Core\Service\ModelEditor;
use Taxmod\WordPress\Persistence\Schema;
use Taxmod\WordPress\Persistence\SeededFrameworkNodes;
use Taxmod\WordPress\Persistence\SeededTypeNodes;
use Taxmod\WordPress\Persistence\WpdbChangelog;
use Taxmod\WordPress\Persistence\WpdbLabelRepository;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;
use Taxmod\WordPress\Persistence\WpdbRecordRepository;
use Taxmod\WordPress\Persistence\WpdbRelationRepository;
use Taxmod\WordPress\Persistence\WpdbSettingsRepository;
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

/** @param array<string, string> $get */
function seite(int $nodeId, array $get): string
{
    $_GET = ['page' => 'taxmod-nodes', 'taxmod_node' => (string) $nodeId] + $get;

    $rc     = new ReflectionClass(Plugin::class);
    $plugin = $rc->newInstanceWithoutConstructor();
    $rc->getProperty('file')->setValue($plugin, __FILE__);

    return $plugin->screen()->render();
}

/**
 * The record's form only: the filter row of the record table below shows the filter's own values, and must not count.
 */
function formular(string $markup): string
{
    $von = strpos($markup, 'id="taxmod-preview-edit"');
    $bis = strpos($markup, 'taxmod-records-block');

    if ($von === false) {
        return '';
    }

    return $bis === false || $bis < $von ? substr($markup, $von) : substr($markup, $von, $bis - $von);
}

/** @param array<int, string> $filter the way the record table writes it (D-768) */
function filterParam(array $filter): string
{
    return rtrim(strtr(base64_encode((string) wp_json_encode($filter)), '+/', '-_'), '=');
}

$log       = new WpdbChangelog(new SystemClock());
$nodes     = new WpdbNodeRepository();
$relations = new WpdbRelationRepository();
$rows      = new WpdbRecordRepository();
$framework = new SeededFrameworkNodes($nodes, $relations, $log);
$editor    = new ModelEditor($nodes, $relations, $framework, $log, new WpdbLabelRepository(), $rows, new WpdbSettingsRepository());
$data      = new DataEntry($rows, $relations, $nodes, $framework, new SystemClock(), $log);
$types     = new SeededTypeNodes($nodes, $framework);

wp_set_current_user(1);

echo "new-record-suggestion — «New record» takes the filter as a suggestion (D-1590)\n";

$formen = $editor->createNode('__ns Bauformen', $framework->rootOf(Branch::Constants)->id);
$smd    = $editor->createNode('__ns SMD', $formen->id);
$editor->createNode('__ns 0603', $smd->id);
$editor->createNode('__ns THT', $formen->id);
$teile  = $editor->createNode('__ns Teile', $framework->rootOf(Branch::Model)->id);
$name   = $editor->addField($teile->id, $types->nodeId(SimpleType::Text), 'name');
$form   = $editor->addField($teile->id, $formen->id, 'bauform', RelationKind::Aggregation);

$neu    = $data->create($teile->id);
$filter = filterParam([$name->id => '__ns 10k', $form->id => (string) $smd->id]);

$voll = seite($teile->id, ['taxmod_preview_record' => (string) $neu->id, 'taxmod_record_filter' => $filter, 'taxmod_suggest_for' => (string) $neu->id]);
$m    = formular($voll);
check('the form of the record is found', $m !== '');
check('the text of the filter stands in the new record', str_contains($m, 'value="__ns 10k"'));
check('the node of the filter stands chosen, a group too (D-1477)', (bool) preg_match('/<option[^>]*value="' . $smd->id . '"[^>]*selected/', $m));
check('the page says the values are a suggestion', str_contains($voll, 'the values of the filter are suggested'));
check('nothing is stored before Save', $data->valuesOf($neu->id) === []);

$alt = $data->create($teile->id);
$m   = formular(seite($teile->id, ['taxmod_preview_record' => (string) $alt->id, 'taxmod_record_filter' => $filter, 'taxmod_suggest_for' => (string) $neu->id]));
check('another record under the same filter is not filled', $m !== '' && ! str_contains($m, 'value="__ns 10k"'));

$m = formular(seite($teile->id, ['taxmod_preview_record' => (string) $neu->id, 'taxmod_record_filter' => $filter]));
check('without «New record» the filter suggests nothing', $m !== '' && ! str_contains($m, 'value="__ns 10k"'));

echo "\n" . ($failed === 0 ? 'all green' : "{$failed} FAILED") . " ({$passed} ok)\n";
exit($failed === 0 ? 0 : 1);
