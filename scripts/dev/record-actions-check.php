<?php declare(strict_types=1);

/**
 * No process button at a record in the model: the modeller no longer asks modules for record actions.
 *
 *     php scripts/dev/record-actions-check.php [path/to/wordpress]
 *
 * ⚠️ **[D-1631](../../docs/NewConcept/90-decision-log.md), his word 01.12.:** *«das ist prozess und hat doch nix zu suchen»* —
 * the buttons D-998 hung at the revision stand on Fertigung's revision page. *A sandbox `__ra`: (1) a module that still hooks the
 * old filter is never asked; (2) nothing it offers stands on the record's page; (3) the source asks no such filter.*
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';

// ⚠️ **No check writes into the owner's model** — the bracket rolls everything back at the end.
require __DIR__ . '/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\Core\Model\Type\TextType;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;
use Taxmod\WordPress\Plugin;

wp_set_current_user(1);

if (! function_exists('wp_get_ability')) {
    echo "  SKIP this WordPress has no Abilities API\n";
    exit(0);
}

$apply = wp_get_ability('taxmod/apply');
$text  = (new WpdbNodeRepository())->byImplementations([TextType::class])[TextType::class] ?? null;
$model = (int) get_option('taxmod_branch_model_id', 0);

if ($apply === null || $text === null || $model === 0) {
    echo "  FAIL scaffold missing (apply, Text, Model)\n";
    exit(1);
}

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

$geruest = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'rev', 'name' => '__ra Revision', 'parent' => $model],
    ['op' => 'add_field', 'ref' => 'ver', 'node' => '@rev', 'target' => $text->id, 'name' => '__ra Version', 'multiplicity' => '0..1'],
    ['op' => 'create_record', 'ref' => 'r1', 'node' => '@rev'],
    ['op' => 'set_values', 'record' => '@r1', 'values' => ['@ver' => '1.0']],
]]);

if (! is_array($geruest)) {
    echo '  FAIL sandbox — ' . (is_wp_error($geruest) ? $geruest->get_error_message() : '') . "\n";
    exit(1);
}

$knoten = (int) $geruest['refs']['rev'];
$satz   = (int) $geruest['refs']['r1'];
$gefragt = [];

add_filter('taxmod_record_actions', static function (array $actions, int $nodeId, int $recordId) use (&$gefragt): array {
    $gefragt = [$nodeId, $recordId];
    $actions[] = ['label' => 'Bei JLC <nachbestellen>', 'url' => 'https://example.org/reorder?r=' . $recordId, 'title' => 'Werte zeigen', 'new_tab' => true];
    $actions[] = ['label' => '__ra ohne Adresse', 'url' => ''];
    $actions[] = ['label' => '__ra gleicher Tab', 'url' => 'https://example.org/same'];

    return $actions;
}, 10, 3);

$_GET['page']                  = 'taxmod-nodes';
$_GET['taxmod_node']           = (string) $knoten;
$_GET['taxmod_preview_record'] = (string) $satz;

$rc     = new ReflectionClass(Plugin::class);
$plugin = $rc->newInstanceWithoutConstructor();
$rc->getProperty('file')->setValue($plugin, __FILE__);
$seite = $plugin->screen()->render();

$pruefe($gefragt === [], 'the old filter is never asked');
$pruefe(! str_contains($seite, 'example.org/reorder') && ! str_contains($seite, '__ra gleicher Tab'), 'no module button stands at the record');

$quelle = '';

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../../src', FilesystemIterator::SKIP_DOTS)) as $datei) {
    $quelle .= (string) file_get_contents((string) $datei);
}

$pruefe(! str_contains($quelle, 'taxmod_record_actions'), 'the source asks no filter for record actions');

exit($fehler === 0 ? 0 : 1);
