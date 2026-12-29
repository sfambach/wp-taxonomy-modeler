<?php declare(strict_types=1);

/**
 * The shape of the model kept between requests (Slot 4 22.12., Stefan card 12:18 «Ja, vor 1.0 umbauen»): for every node the
 * kept answer of `read-node` without records equals the one made anew; the next request takes it from the file with fewer
 * statements; a field written through the act, a label written beside the chronicle and the switch each make it be made anew.
 *
 *     php scripts/dev/shape-snapshots-check.php
 *
 * ⚠️ *One process in the bracket of `lib/no-write.php`: «the next request» is this one with its count of writes set back and
 * its memory of the file forgotten, as a fresh request would start.*
 */

define('WP_ADMIN', true);
define('WP_USE_THEMES', false);

require (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress') . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Taxmod\Core\Model\Branch;
use Taxmod\Core\Model\Type\TextType;
use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Persistence\Query;
use Taxmod\WordPress\Persistence\ShapeSnapshots;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;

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
$knoten = $editor->createNode('__ss Knoten', $fw->rootOf(Branch::Model)->id);
$feld   = $editor->addField($knoten->id, (int) $text?->id, '__ss Titel');
$plugin->screen()->entries()->create($knoten->id);

$ability = wp_get_ability('taxmod/read-node');
$ask     = static fn (int $node): mixed => $ability?->execute(['node' => $node, 'records' => false, 'used_by' => false]);

// «The next request»: nothing written in it yet, nothing of the file known yet.
$next = static function (): void {
    ShapeSnapshots::endOfRequest();
    (new ReflectionProperty(Query::class, 'modelWritten'))->setValue(null, 0);
    ShapeSnapshots::forgetRequest();
    ModelDoor::shared();
    wp_cache_delete('alloptions', 'options');
};
$statements = static function (callable $work): int {
    global $wpdb;
    $before = $wpdb->num_queries;
    $work();

    return $wpdb->num_queries - $before;
};

global $wpdb;
echo "== every node: kept equals made anew ==\n";
$next();
$nodes = [];

foreach ($wpdb->get_col('SELECT id FROM ' . \Taxmod\WordPress\Persistence\Schema::table('nodes') . ' ORDER BY id') as $id) {
    $nodes[] = (int) $id;
}

$fresh = [];
update_option(ShapeSnapshots::SWITCH, '0');

foreach ($nodes as $id) {
    try {
        $fresh[$id] = $ask($id);
    } catch (\Throwable) {
        // A node read-node refuses (trash, framework) is refused alike either way.
    }
}

update_option(ShapeSnapshots::SWITCH, '1');
$next();

foreach (array_keys($fresh) as $id) {
    $ask($id);
}

$next();
$same  = 0;
$other = [];

foreach ($fresh as $id => $answer) {
    $kept = $ask($id);
    $kept === $answer ? ++$same : $other[] = $id;
}

$say($fresh !== [] && $other === [], 'all ' . count($fresh) . ' nodes answer the same from the file', 'differ: ' . implode(',', array_slice($other, 0, 10)));
$say(ShapeSnapshots::hits() >= count($fresh), 'the second request took them from the file', 'hits ' . ShapeSnapshots::hits());

echo "== fewer statements ==\n";
update_option(ShapeSnapshots::SWITCH, '0');
$next();
$off = $statements(static fn () => $ask($knoten->id));
update_option(ShapeSnapshots::SWITCH, '1');
$next();
$ask($knoten->id);
$next();
$on = $statements(static fn () => $ask($knoten->id));
$say($on < $off && $on <= 2, 'a kept node costs at most the stamp', "anew {$off}, kept {$on}");

echo "== a field written through the act ==\n";
$applied = wp_get_ability('taxmod/apply')?->execute(['dry_run' => false, 'changes' => [['op' => 'rename_field', 'node' => (string) $knoten->id, 'field' => (string) $feld->id, 'name' => '__ss Titel neu']]]);
$say(is_array($applied) && isset($applied['act']), 'the act renamed the field', is_wp_error($applied) ? $applied->get_error_message() : '');
$say(Query::modelWrites() > 0, 'the request knows it wrote');
$names = static fn (mixed $a): array => array_column(is_array($a) ? $a['fields'] : [], 'name');
$say(in_array('__ss Titel neu', $names($ask($knoten->id)), true), 'in the request that wrote, the new name');
$next();
$say(in_array('__ss Titel neu', $names($ask($knoten->id)), true), 'in the next request, the new name');

echo "== a label written beside the chronicle ==\n";
$ask($knoten->id);
$next();
$gen0 = (string) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", ShapeSnapshots::GENERATION));
Query::run('check', $wpdb->prepare(
    'UPDATE ' . \Taxmod\WordPress\Persistence\Schema::table('label_texts') . ' t JOIN ' . \Taxmod\WordPress\Persistence\Schema::table('relations')
    . ' r ON r.label_id = t.label_id SET t.text_name = %s WHERE r.id = %d',
    '__ss Titel beiseite',
    $feld->id
));
$next();
$gen1 = (string) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", ShapeSnapshots::GENERATION));
$say($gen1 !== $gen0, 'the generation moved', "{$gen0} → {$gen1}");
$say(in_array('__ss Titel beiseite', $names($ask($knoten->id)), true), 'the next request reads the label anew');

echo "== every kind of write makes it stale (Prüftor D-1807) ==\n";
$apply = static function (array $change) use ($say): void {
    $done = wp_get_ability('taxmod/apply')?->execute(['dry_run' => false, 'changes' => [$change]]);
    $say(is_array($done) && isset($done['act']), '  the act ' . $change['op'] . ' ran', is_wp_error($done) ? $done->get_error_message() : '');
};
$anew = static function () use ($ask, $knoten, $next): mixed {
    update_option(ShapeSnapshots::SWITCH, '0');
    $next();
    $answer = $ask($knoten->id);
    update_option(ShapeSnapshots::SWITCH, '1');

    return $answer;
};
$stale = static function (string $what, callable $write) use ($ask, $knoten, $next, $anew, $say): void {
    $ask($knoten->id);
    $next();
    $ask($knoten->id);
    $warm = ShapeSnapshots::hits() > 0;
    $write();
    $next();
    $kept = $ask($knoten->id);
    $hits = ShapeSnapshots::hits();
    $say($warm && $hits === 0 && $kept === $anew(), $what . ': the next request makes the answer anew, and it is the fresh one', "warm {$warm}, hits {$hits}");
};
$stale('a field hidden (hide/order)', static fn () => $apply(['op' => 'hide_field', 'node' => (string) $knoten->id, 'field' => (string) $feld->id, 'hidden' => true]));
$stale('a settings row written beside the chronicle', static function (): void {
    Query::run('check', 'UPDATE ' . \Taxmod\WordPress\Persistence\Schema::table('settings_value') . ' SET aktiv = aktiv WHERE id = (SELECT id FROM (SELECT MIN(id) AS id FROM ' . \Taxmod\WordPress\Persistence\Schema::table('settings_value') . ') s)');
});
$stale('a record created (total_records)', static fn () => $apply(['op' => 'create_record', 'node' => (string) $knoten->id, 'ref' => 'neu']));
$stale('a module option saved by a form (an add-on fed outside the chronicle)', static function (): void {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    update_option('taxmod_check_shape_option', (string) microtime(true));
    $_SERVER['REQUEST_METHOD'] = 'GET';
});
$ask($knoten->id);
$next();
update_option('taxmod_check_shape_option', (string) microtime(true));
$next();
$ask($knoten->id);
$say(ShapeSnapshots::hits() > 0, 'an option written by a plain page view (page times, the cron clock) keeps the file');

// Live 22.12. (WE acts): a module's process option, named through the filter, says nothing about the model; an unnamed one still does.
$quiet = static fn (array $names): array => [...$names, 'taxmod_check_process_option'];
add_filter(ShapeSnapshots::QUIET_FILTER, $quiet);
$ask($knoten->id);
$next();
$ask($knoten->id);
$warm = ShapeSnapshots::hits() > 0;
$_SERVER['REQUEST_METHOD'] = 'POST';
update_option('taxmod_check_process_option', (string) microtime(true));
$_SERVER['REQUEST_METHOD'] = 'GET';
$next();
$ask($knoten->id);
$say($warm && ShapeSnapshots::hits() > 0, 'a process option a module names as quiet, saved by a form, keeps the file');
$stale('a module option not named as quiet, saved beside a quiet one', static function (): void {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    update_option('taxmod_check_process_option', (string) microtime(true));
    update_option('taxmod_check_shape_option', (string) microtime(true));
    $_SERVER['REQUEST_METHOD'] = 'GET';
});
remove_filter(ShapeSnapshots::QUIET_FILTER, $quiet);
$stale('the same process option once no module names it', static function (): void {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    update_option('taxmod_check_process_option', (string) microtime(true));
    $_SERVER['REQUEST_METHOD'] = 'GET';
});
delete_option('taxmod_check_process_option');

echo "== another kind of user (Prüftor D-1807) ==\n";
$ask($knoten->id);
$next();
$viewer = wp_insert_user(['user_login' => '__ss_view', 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
$say(is_int($viewer), 'a user with only the view right');
if (is_int($viewer)) {
    (new WP_User($viewer))->add_cap(\Taxmod\WordPress\Rights::VIEW);
    wp_set_current_user($viewer);
    (new ReflectionProperty(Query::class, 'modelWritten'))->setValue(null, 0);
    ShapeSnapshots::forgetRequest();
    $theirs = $ask($knoten->id);
    $say(ShapeSnapshots::hits() === 0, 'takes nothing from the administrator\'s file');
    $next();
    $ask($knoten->id);
    $say(ShapeSnapshots::hits() > 0 && is_array($theirs), 'and gets a file of its own');
    wp_set_current_user(1);
    (new ReflectionProperty(Query::class, 'modelWritten'))->setValue(null, 0);
}

echo "== the switch ==\n";
update_option(ShapeSnapshots::SWITCH, '0');
$next();
$ask($knoten->id);
$say(ShapeSnapshots::hits() === 0, 'off: nothing from the file');
update_option(ShapeSnapshots::SWITCH, '1');

echo "== the file ==\n";
$dir   = rtrim((string) wp_upload_dir(null, false)['basedir'], '/') . '/taxmod-cache';
$files = glob($dir . '/shape-*.php') ?: [];
$say($files !== [] && str_starts_with((string) file_get_contents($files[0]), '<?php exit; ?>'), 'the file gives nothing when called');

echo $failed === 0 ? "\nall green\n" : "\n{$failed} FAILED\n";
exit($failed === 0 ? 0 : 1);
