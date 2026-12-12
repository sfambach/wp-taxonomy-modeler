<?php declare(strict_types=1);

/**
 * The snapshots of large nodes ([D-1744](../../docs/NewConcept/90-decision-log.md), Stefan 12.12. 01:27, card «Ja, Tabellen-Cache
 * je Knoten»): on a node of its own, with the threshold lowered — written and read, stale after a record is written, never for a
 * confidential node, off by the switch, and the file gives nothing when called.
 *
 *     php scripts/dev/node-snapshots-check.php
 *
 * ⚠️ *One process in the bracket of `lib/no-write.php`: «the next request» is this one with its count of writes set back, so the
 * snapshot is asked again as a fresh request would ask it.*
 */

define('WP_ADMIN', true);
define('WP_USE_THEMES', false);

require (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress') . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Taxmod\Core\Model\Branch;
use Taxmod\Core\Model\Type\TextType;
use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Persistence\NodeSnapshots;
use Taxmod\WordPress\Persistence\Query;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;
use Taxmod\WordPress\Persistence\WpdbRecordRepository;

wp_set_current_user(1);

$failed = 0;

$say = static function (bool $ok, string $what, string $detail = '') use (&$failed): void {
    printf("  %-4s %s%s\n", $ok ? 'ok' : 'FAIL', $what, $ok || $detail === '' ? '' : ' — ' . $detail);

    if (! $ok) {
        ++$failed;
    }
};

$r      = new ReflectionClass(\Taxmod\WordPress\Plugin::class);
$plugin = $r->newInstanceWithoutConstructor();
$r->getProperty('file')->setValue($plugin, dirname(__DIR__, 2) . '/wp-taxonomy-modeler.php');

$editor = $plugin->editor();
$fw     = (new ReflectionMethod($plugin, 'frameworkNodes'))->invoke($plugin);
$text   = (new WpdbNodeRepository())->byImplementations([TextType::class])[TextType::class] ?? null;
$knoten = $editor->createNode('__ns Knoten', $fw->rootOf(Branch::Model)->id);
$feld   = $editor->addField($knoten->id, (int) $text?->id, '__ns Titel');
$saetze = [];

foreach (range(1, 3) as $i) {
    $saetze[$i] = $plugin->screen()->entries()->create($knoten->id)->id;
}

ModelDoor::shared()->write([['op' => 'set_values', 'record' => $saetze[1], 'values' => [(string) $feld->id => '__ns alt']]]);

// «The next request»: nothing written yet in it.
$neu = static function (): void {
    $p = new ReflectionProperty(Query::class, 'modelWritten');
    $p->setValue(null, 0);
};
$neu();
add_filter(NodeSnapshots::MIN_FILTER, static fn (): int => 2);

$reads = 0;
$read  = static function () use (&$reads, $knoten): array {
    ++$reads;

    return (new WpdbRecordRepository())->rawValuesOfNode($knoten->id);
};
$wert  = static fn (array $rows): string => (string) ($rows[$saetze[1]][$feld->id][0] ?? '');
$dir   = rtrim((string) wp_upload_dir(null, false)['basedir'], '/') . '/taxmod-cache';
$datei = static fn (): array => glob($dir . '/node-' . $knoten->id . '-*.php') ?: [];

echo "== written and read ==\n";
$first  = NodeSnapshots::remember($knoten->id, $read);
$second = NodeSnapshots::remember($knoten->id, $read);
$say($reads === 1 && $first === $second && count($first) === 3, 'the second read takes the file and gives the same rows', 'reads ' . $reads);
$say(count($datei()) === 1 && in_array($knoten->id, NodeSnapshots::hits(), true), 'one file, the node named as taken from it');

echo "\n== stale after a write ==\n";
ModelDoor::shared()->write([['op' => 'set_values', 'record' => $saetze[1], 'values' => [(string) $feld->id => '__ns neu']]]);
$imAkt = NodeSnapshots::remember($knoten->id, $read);
$say($reads === 2 && $wert($imAkt) === '__ns neu', 'in the request that wrote: from the database, with the new value', $wert($imAkt));
$neu();
$danach = NodeSnapshots::remember($knoten->id, $read);
$say($reads === 3 && $wert($danach) === '__ns neu', 'the next request: the old file is stale, the new value shows', $wert($danach));
$nochmal = NodeSnapshots::remember($knoten->id, $read);
$say($reads === 3 && $wert($nochmal) === '__ns neu', 'and its new file is taken after that');

echo "\n== confidential ==\n";
foreach ($datei() as $f) {
    @unlink($f);
}
$plan = new ReflectionProperty(\Taxmod\WordPress\Privacy\FieldSeal::class, 'plan');
$alt  = $plan->getValue();
$plan->setValue(null, new \Taxmod\Core\Privacy\Confidentiality([$feld->id => true], []));
NodeSnapshots::remember($knoten->id, $read);
$say($datei() === [], 'a node with a confidential field is never put in a file');
$plan->setValue(null, $alt);

echo "\n== switch ==\n";
update_option(NodeSnapshots::SWITCH, '0');
$vorher = $reads;
NodeSnapshots::remember($knoten->id, $read);
NodeSnapshots::remember($knoten->id, $read);
$say($reads === $vorher + 2 && $datei() === [], 'switched off: every read from the database, no file');
delete_option(NodeSnapshots::SWITCH);

echo "\n== the file called directly ==\n";
NodeSnapshots::remember($knoten->id, $read);
$files = $datei();
$out   = $files === [] ? null : shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($files[0]) . ' 2>&1');
$say($files !== [] && ($out === null || trim((string) $out) === ''), 'run as a script it stops before its rows', (string) $out);
$say($files !== [] && str_starts_with((string) file_get_contents($files[0]), '<?php exit; ?>'), 'it starts with the stop');
$say(is_file($dir . '/.htaccess') && str_contains((string) file_get_contents($dir . '/.htaccess'), 'denied') && is_file($dir . '/index.php'), 'the folder refuses to be served or listed');

foreach ($datei() as $f) {
    @unlink($f);
}

printf("\n%s\n", $failed === 0 ? 'all green' : sprintf('%d FEHLER', $failed));

exit($failed === 0 ? 0 : 1);
