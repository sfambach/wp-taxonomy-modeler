<?php declare(strict_types=1);

/**
 * Snapshots that follow the chronicle (load time 22.12.): after an act that wrote only records, a kept node file stays when none
 * of its records changed and reads only its changed records again otherwise; the shape of other nodes stays. After every other
 * kind of write — a field, an inherited field, a node to the trash, a default record (live presets), a write beside the
 * chronicle, an undo of a model change — everything is read anew. Every case asks for the fresh value, not for a hit.
 *
 *     WP_ROOT=/path/to/wordpress php scripts/dev/chronicle-window-check.php
 *
 * ⚠️ *One process in the bracket of `lib/no-write.php`: «the next request» ends this one ({@see ShapeSnapshots::endOfRequest()},
 * which moves the generation where it must) and starts with its counts of writes set back.*
 */

define('WP_ADMIN', true);
define('WP_USE_THEMES', false);

require (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress') . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Taxmod\Core\Model\Branch;
use Taxmod\Core\Model\Type\TextType;
use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Persistence\ChronicleWindow;
use Taxmod\WordPress\Persistence\NodeSnapshots;
use Taxmod\WordPress\Persistence\Query;
use Taxmod\WordPress\Persistence\Schema;
use Taxmod\WordPress\Persistence\ShapeSnapshots;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;
use Taxmod\WordPress\Persistence\WpdbRecordRepository;

wp_set_current_user(1);

$failed = 0;
$say    = static function (bool $ok, string $what, string $detail = '') use (&$failed): void {
    printf("  %-4s %s%s\n", $ok ? 'ok' : 'FAIL', $what, $ok || $detail === '' ? '' : ' — ' . $detail);
    $failed += $ok ? 0 : 1;
};

$r      = new ReflectionClass(\Taxmod\WordPress\Plugin::class);
$plugin = $r->newInstanceWithoutConstructor();
$r->getProperty('file')->setValue($plugin, dirname(__DIR__, 2) . '/wp-taxonomy-modeler.php');
$editor = $plugin->editor();
$fw     = (new ReflectionMethod($plugin, 'frameworkNodes'))->invoke($plugin);
$text   = (int) ((new WpdbNodeRepository())->byImplementations([TextType::class])[TextType::class] ?? null)?->id;
$door   = ModelDoor::shared();
$write  = static fn (array $changes): array => (array) $door->write($changes);

// Group G with A (large, kept) and its child A2; B elsewhere, chosen by A's reference field.
$gruppe = $editor->createNode('__cw Gruppe', $fw->rootOf(Branch::Model)->id);
$a      = $editor->createNode('__cw A', $gruppe->id);
$a2     = $editor->createNode('__cw A2', $a->id);
$b      = $editor->createNode('__cw B', $fw->rootOf(Branch::Model)->id);
$titel  = $editor->addField($gruppe->id, $text, '__cw Titel');
$bName  = $editor->addField($b->id, $text, '__cw Name');
$zuB    = $editor->addField($a->id, $b->id, '__cw zu B', \Taxmod\Core\Model\RelationKind::Aggregation);
$neu    = static fn (int $node, array $values): int => (int) ($write([['op' => 'create_record', 'ref' => 'x', 'node' => (string) $node, 'values' => $values]])['refs']['x'] ?? 0);
$bSatz  = $neu($b->id, [(string) $bName->id => '__cw B eins']);
$saetze = [];

foreach (range(1, 4) as $i) {
    $saetze[$i] = $neu($a->id, [(string) $titel->id => '__cw ' . $i, (string) $zuB->id => (string) $bSatz]);
}

add_filter(NodeSnapshots::MIN_FILTER, static fn (): int => 1);

$next = static function (): void {
    ShapeSnapshots::endOfRequest();

    foreach (['modelWritten', 'recordWritten', 'besideRecordsWritten', 'shapeWritten'] as $count) {
        (new ReflectionProperty(Query::class, $count))->setValue(null, 0);
    }

    Query::forget();
    ShapeSnapshots::forgetRequest();
    (new ReflectionProperty(NodeSnapshots::class, 'hits'))->setValue(null, []);
    (new ReflectionProperty(NodeSnapshots::class, 'patched'))->setValue(null, []);
    wp_cache_delete('alloptions', 'options');
    wp_cache_delete(ShapeSnapshots::GENERATION, 'options');
};

$full  = 0;
$parts = 0;
$read  = static function (int $node) use (&$full, &$parts): array {
    return NodeSnapshots::remember(
        $node,
        static function () use ($node, &$full): array {
            ++$full;

            return (new WpdbRecordRepository())->rawValuesOfNode($node);
        },
        static function (array $records) use ($node, &$parts): array {
            ++$parts;

            return (new WpdbRecordRepository())->rawValuesOfRecords($node, $records);
        },
    );
};
$truth = static fn (int $node): array => (new WpdbRecordRepository())->rawValuesOfNode($node);
// Every case: what the snapshot gives equals the database, and how it got there.
$fresh = static function (string $what, int $node, string ...$how) use ($read, $truth, &$full, &$parts, $say): void {
    [$f, $p] = [$full, $parts];
    $rows    = $read($node);
    $got     = $full > $f ? 'full' : ($parts > $p ? 'patched' : 'kept');
    $say($rows === $truth($node) && in_array($got, $how, true), $what, "got {$got}, wanted " . implode('/', $how) . ($rows === $truth($node) ? '' : ', rows differ from the database'));
};
$ability = wp_get_ability('taxmod/read-node');
$shape   = static fn (int $node): mixed => $ability?->execute(['node' => $node, 'records' => false, 'used_by' => false]);
$shapeIs = static function (string $what, int $node, bool $kept) use ($shape, $say): void {
    $before = ShapeSnapshots::hits();
    $answer = $shape($node);
    $hit    = ShapeSnapshots::hits() > $before;
    update_option(ShapeSnapshots::SWITCH, '0');
    $made = $shape($node);
    delete_option(ShapeSnapshots::SWITCH);
    $say($answer == $made && $hit === $kept, $what, ($hit ? 'from the file' : 'made anew') . ($answer == $made ? '' : ', differs from made anew'));
};

echo "== warm ==\n";
$next();
$read($a->id);
$read($b->id);
$shape($a->id);
$shape($b->id);
$next();
$fresh('A from its file', $a->id, 'kept');
$shapeIs('the shape of A from the file', $a->id, true);

echo "\n== a value in B: A stays, B follows ==\n";
$write([['op' => 'set_values', 'record' => $bSatz, 'values' => [(string) $bName->id => '__cw B umbenannt']]]);
$next();
$fresh('A keeps its file (it holds the reference, not the name)', $a->id, 'kept');
$fresh('B reads its one changed record and shows the new name', $b->id, 'patched');
$shapeIs('the shape of A stays', $a->id, true);
$shapeIs('the shape of B is made anew', $b->id, false);

echo "\n== records of A: value, new, removed, moved, undo ==\n";
$akt = (int) ($write([['op' => 'set_values', 'record' => $saetze[1], 'values' => [(string) $titel->id => '__cw 1 neu']]])['act'] ?? 0);
$next();
$fresh('a value set in A', $a->id, 'patched');
$neu($a->id, [(string) $titel->id => '__cw 5']);
$next();
$fresh('a record created in A', $a->id, 'patched');
$shapeIs('the shape of A (its number of records) is made anew', $a->id, false);
$write([['op' => 'remove_record', 'record' => $saetze[2]]]);
$next();
$fresh('a record removed from A', $a->id, 'patched');
$write([['op' => 'move_record', 'record' => $saetze[3], 'node' => (string) $a2->id]]);
$next();
$fresh('a record moved from A to A2: gone from A', $a->id, 'patched');
$fresh('and in A2', $a2->id, 'full');
$undo = wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => [['op' => 'undo_act', 'act' => $akt]]]);
$next();
$fresh('an undo of a value in A brings the old value back', $a->id, 'patched', 'full');
$say(! is_wp_error($undo), 'the undo was taken', is_wp_error($undo) ? $undo->get_error_message() : '');

echo "\n== options an act writes beside its records (Earth K6, 22.12.) ==\n";
global $wpdb;
$generation = static fn (): string => (string) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", ShapeSnapshots::GENERATION));
$_SERVER['REQUEST_METHOD'] = 'POST';
$read($a->id);
$vorher = $generation();
$write([['op' => 'set_values', 'record' => $saetze[1], 'values' => [(string) $titel->id => '__cw 1 Akt']]]);
foreach (ShapeSnapshots::QUIET_OPTIONS as $quiet) {
    if (str_starts_with($quiet, 'taxmod_block') || str_starts_with($quiet, 'taxmod_tile')) {
        update_option($quiet, array_merge((array) get_option($quiet, []), ['__cw' => time()]));
    }
}
add_option(ShapeSnapshots::QUIET_PREFIXES[0] . '__cw', '1', '', false);
$next();
$say($generation() === $vorher, 'block stamps, tile generation and a once mark leave the generation');
$fresh('and A follows the act through the window', $a->id, 'patched');
$write([['op' => 'set_values', 'record' => $saetze[1], 'values' => [(string) $titel->id => '__cw 1 Akt 2']]]);
update_option('taxmod_cw_unbekannt', (string) time());
$next();
$say($generation() !== $vorher, 'an option not in the list moves the generation');
$fresh('and A is read anew', $a->id, 'full');
$_SERVER['REQUEST_METHOD'] = 'GET';

echo "\n== everything else is read anew ==\n";
$editor->addField($gruppe->id, $text, '__cw geerbt');
$next();
$fresh('a field added at the group (inherited by A)', $a->id, 'full');
$shapeIs('and the shape of A is made anew', $a->id, false);
$editor->rename($b->id, '__cw B neu');
$next();
$fresh('a node renamed', $a->id, 'full');
$c = $editor->createNode('__cw C', $fw->rootOf(Branch::Model)->id);
$next();
$read($a->id);
$editor->moveToTrash($c->id);
$next();
$fresh('a node moved to the trash', $a->id, 'full');
$read($a->id);
$preset = $door->presetRecordOf($gruppe->id, true);
$next();
$fresh('a default record created (live presets of other nodes)', $a->id, 'full');
$gesetzt = wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => [['op' => 'set_values', 'record' => $preset, 'values' => [(string) $titel->id => '__cw Vorgabe']]]]);
$say(! is_wp_error($gesetzt), 'a value written to the default record', is_wp_error($gesetzt) ? $gesetzt->get_error_message() : '');
$next();
$fresh('a value of a default record', $a->id, 'full');
global $wpdb;
$wpdb->query($wpdb->prepare('UPDATE ' . Schema::table('relation_records') . " SET value_text = %s WHERE node_record_id = %d AND relation_id = %d", '__cw daneben', $saetze[4], $titel->id));
$say(! ShapeSnapshots::wroteOnlyChronicledRecords(), 'a record written beside the chronicle moves the generation');
$next();
$fresh('and A is read anew with that value', $a->id, 'full');
$write([['op' => 'set_values', 'record' => $saetze[4], 'values' => [(string) $titel->id => '__cw 4 neu']]]);
$say(ShapeSnapshots::wroteOnlyChronicledRecords(), 'an act through the door wrote only chronicled records');
// Prüftor Modeller 22.12.: a migration logs a value row under the value's own id — read as a record id, it would patch another
// record and leave A stale. A verb the door's data entry does not write makes the window unknown.
$next();
$read($a->id);
$read($b->id);
$next();
$wert = (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM ' . Schema::table('relation_records') . ' WHERE node_record_id = %d AND relation_id = %d', $saetze[4], $titel->id));
$wpdb->delete(Schema::table('relation_records'), ['id' => $wert], ['%d']);
(new \Taxmod\WordPress\Persistence\WpdbChangelog(new \Taxmod\WordPress\SystemClock()))->record((int) $bSatz, 'record_value', 'limit moved into the bound node', '__cw', 'B', 1);
$say(ShapeSnapshots::wroteOnlyChronicledRecords(), 'a migration\'s delete and its row count as record writes (the generation stays)');
$next();
$fresh('a value removed by a migration, logged under another id: A is read anew', $a->id, 'full');

echo "\n== the window ==\n";
$say(ChronicleWindow::between(10, 10) === ['records' => [], 'counted' => []] && ChronicleWindow::between(11, 10) === null, 'an empty window, and one backwards (unknown)');
$say(NodeSnapshots::KEEP_SECONDS <= 900 && ShapeSnapshots::KEEP_SECONDS <= 900, 'a file is made anew at least every 15 minutes');

printf("\n%s\n", $failed === 0 ? 'chronicle-window-check: all green' : sprintf('chronicle-window-check: %d FAILED', $failed));
exit($failed === 0 ? 0 : 1);
