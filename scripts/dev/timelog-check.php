<?php declare(strict_types=1);
/**
 * Time entries at any record (D-1629): ▶ opens an entry in the step the record's module names, a second ▶ writes nothing, ⏸ closes
 * it with its duration, a typed time is its own entry, totals per kind come from one read for many records, a settlement marks
 * instead of setting to 0, and each of these is one act its undo takes back.
 *
 *     php scripts/dev/timelog-check.php [path/to/wordpress]
 *
 * ⚠️ *Measured at the result, in its own node `__tl`: values read back through `TimeEntries`.*
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);

require $root . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Taxmod\Core\Model\Branch;
use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Persistence\TimeEntryScaffold;
use Taxmod\WordPress\Plugin;
use Taxmod\WordPress\TimeEntries;

$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $bad;
    echo ($passed ? '  OK   ' : '  FAIL ') . $what . ($passed || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $passed ? 0 : 1;
}

$admin = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
$me    = (int) ($admin[0] ?? 1);
wp_set_current_user($me);

$plugin = (new ReflectionClass(Plugin::class))->newInstanceWithoutConstructor();
(new ReflectionProperty($plugin, 'file'))->setValue($plugin, dirname(__DIR__, 2) . '/wp-taxonomy-modeler.php');
$plugin->timeEntryScaffold()->importOnce();
$model = (new ReflectionMethod($plugin, 'frameworkNodes'))->invoke($plugin)->rootOf(Branch::Model);

echo "== 1. The shipped node ==\n";
check('«Zeiteintrag» is laid with its seven fields', TimeEntries::exists(), json_encode(TimeEntryScaffold::fieldIds()));
check('a second run lays nothing', $plugin->timeEntryScaffold()->import() === []);

$built = wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_node', 'ref' => 'a', 'name' => '__tl Auftrag', 'parent' => $model->id],
    ['op' => 'create_record', 'ref' => 'r', 'node' => '@a'],
    ['op' => 'create_record', 'ref' => 'q', 'node' => '@a'],
]]);
check('the test records are built', is_array($built), is_wp_error($built) ? $built->get_error_message() : '');

if (! is_array($built)) {
    exit(1);
}

[$r, $q] = [(int) $built['refs']['r'], (int) $built['refs']['q']];
$step    = 'bau';
add_filter(TimeEntries::STATUS_FILTER, static function (mixed $given, mixed $record) use (&$step, $r, $q): mixed {
    return in_array((int) $record, [$r, $q], true) ? $step : $given;
}, 10, 2);
$times = new TimeEntries();
$door  = new ModelDoor();

echo "\n== 2. Start, stop ==\n";
$start = $times->start($r, $me, '2026-12-01 08:00:00');
check('▶ is one act', $start !== null && $start > 0);
check('a second ▶ writes nothing', $times->start($r, $me, '2026-12-01 08:05:00') === null);
check('running: counted up to now, in the step «bau»', ($times->logsOf([$r])[$r]->totals('2026-12-01 08:30:00')['bau'] ?? 0) === 1800.0, json_encode($times->logsOf([$r])[$r]->totals('2026-12-01 08:30:00')));
$stop = $times->stop($r, $me, '2026-12-01 08:45:00');
check('⏸ is one act', $stop !== null && $stop > 0);
check('… the entry holds 45 min', ($times->logsOf([$r])[$r]->totals('2026-12-01 12:00:00')['bau'] ?? 0) === 2700.0);
check('a second ⏸ writes nothing', $times->stop($r, $me, '2026-12-01 09:00:00') === null);

echo "\n== 3. The step decides the kind ==\n";
$step = 'test';
$times->add($r, $me, 600.0);
$totals = $times->logsOf([$r])[$r]->totals('2026-12-01 12:00:00');
check('a typed 10 min in «test» is test time', ($totals['test'] ?? 0) === 600.0 && ($totals['bau'] ?? 0) === 2700.0 && $totals[''] === 3300.0, json_encode($totals));
check('nothing typed writes nothing', $times->add($r, $me, 0.0) === null);

echo "\n== 4. Many records, one read ==\n";
$times->add($q, $me, 60.0);
$logs = $times->logsOf([$r, $q]);
check('each record has its own log', ($logs[$r]->totals('2026-12-01 12:00:00')[''] ?? 0) === 3300.0 && ($logs[$q]->totals('2026-12-01 12:00:00')[''] ?? 0) === 60.0);

echo "\n== 5. Settle, undo ==\n";
$act = ModelDoor::inAct(static fn () => $times->settle($r, 4711))['act'];
$log = $times->logsOf([$r])[$r];
check('settled: nothing open, all kept', $log->totals('2026-12-01 12:00:00', true)[''] === 0.0 && $log->totals('2026-12-01 12:00:00')[''] === 3300.0);
$door->undo((int) $act);
check('the undo of the settlement opens them again', $times->logsOf([$r])[$r]->totals('2026-12-01 12:00:00', true)[''] === 3300.0);
$door->undo((int) $stop);
check('the undo of ⏸ lets it run again', $times->logsOf([$r])[$r]->runningOf($me) !== null);

echo $bad === 0 ? "\nAll checks passed.\n" : "\n$bad check(s) FAILED.\n";
exit($bad === 0 ? 0 : 1);
