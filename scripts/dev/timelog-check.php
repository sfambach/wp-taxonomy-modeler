<?php declare(strict_types=1);
/**
 * Time entries at any record (D-1629): ▶ opens an entry in the step the record's module names, a second ▶ writes nothing, ⏸ closes
 * it with its duration, a typed time is its own entry, totals per kind come from one read for many records, a settlement marks
 * instead of setting to 0, and each of these is one act its undo takes back. Stefan 2026-12-18 («Zeit je Prozessschritt»): every
 * step of the module is a row, an info goes with each entry and is offered again, a change of step takes the running clock along,
 * 🗑 takes an open entry away. Stefan 2026-12-30: ✓ sets an entry's duration, a settled one too where the module allows it, and
 * the module hears of it in the act of the change.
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
use Taxmod\WordPress\StopwatchRest;
use Taxmod\WordPress\TimeEntries;
use Taxmod\WordPress\TimeLogRest;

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
check('«Zeiteintrag» is laid with its seven fields and the info', TimeEntries::exists() && isset(TimeEntryScaffold::fieldIds()['info']), json_encode(TimeEntryScaffold::fieldIds()));
check('a second run lays nothing', $plugin->timeEntryScaffold()->import() === []);

// Prüftor 01.12.: after a release the node must stand without anybody opening wp-admin — every request brings the site up to date on
// `init`, before anything reads or buffers. The plugin's own callback is run, as WordPress would on the first request.
$upgrade = null;

foreach ($GLOBALS['wp_filter']['init']->callbacks ?? [] as $callbacks) {
    foreach ($callbacks as ['function' => $callback]) {
        if ($callback instanceof Closure && (new ReflectionFunction($callback))->getName() === 'ensureUpToDate') {
            $upgrade = $callback;
        }
    }
}

check('the upgrade hangs on init', $upgrade !== null);
delete_option(Plugin::UP_TO_DATE_OPTION);
delete_option(TimeEntryScaffold::OPTION);
$upgrade === null ?: $upgrade();
check('the first request after a release runs the upgrade, the time entry scaffold included',
    get_option(Plugin::UP_TO_DATE_OPTION) === Plugin::VERSION && (int) get_option(TimeEntryScaffold::OPTION) >= TimeEntryScaffold::VERSION && TimeEntries::exists(),
    json_encode([get_option(Plugin::UP_TO_DATE_OPTION), get_option(TimeEntryScaffold::OPTION)]));

// Earth-e2e 18.12.: an activation that failed in a process with the old classes left its failure behind; the next clean load takes it
// away — before, every ability answered «not ready» until the option was deleted by hand.
update_option(Plugin::ACTIVATION_FAILURE, 'Call to undefined method Query::rememberingRun()', false);
$upgrade === null ?: $upgrade();
check('a stale activation failure is cleared by the next clean load', get_option(Plugin::ACTIVATION_FAILURE, '') === '' && get_option(Plugin::UP_TO_DATE_OPTION) === Plugin::VERSION,
    json_encode([get_option(Plugin::ACTIVATION_FAILURE, ''), get_option(Plugin::UP_TO_DATE_OPTION)]));
check('… and the abilities answer again', ! is_wp_error(wp_get_ability('taxmod/read-tree')?->execute(['depth' => 1]) ?? null));

$built = wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => [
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

$node   = (int) $built['refs']['a'];
$marked = ModelDoor::inAct(static function () use ($door, $times, $node, $q): array {
    $door->write([['op' => 'create_record', 'node' => $node]]);

    return $times->settle($q);
});
check('a settlement inside an act marks with that act', $marked['act'] !== null && $marked['result'] !== [] && $times->logsOf([$q])[$q]->totals('2026-12-01 12:00:00', true)[''] === 0.0, json_encode($marked));
$door->undo((int) $marked['act']);

echo "\n== 6. The block «Zeiten» and its event ==\n";
$kinds = static fn (mixed $given, mixed $record): mixed => in_array((int) $record, [$r, $q], true) ? ['bau' => 'Bauzeit', 'test' => 'Testzeit'] : $given;
add_filter(TimeLogRest::KINDS_FILTER, $kinds, 10, 2);
$block = TimeLogRest::block($q);
check('a row per kind, the total last', str_contains($block, '>Bauzeit<') && str_contains($block, '>Testzeit<') && str_contains($block, 'taxmod-timelog-total'), $block);
check('▶ only in the row of the current step', substr_count($block, 'name="timelog" value="start"') === 1 && (bool) preg_match('/taxmod-timelog-current"><th scope="row">(?:<[^>]*>)*Testzeit/', $block), $block);
check('the time as a clock', str_contains($block, '0:01:00'), $block);
$event = static function (int $at, string $action, string $typed = ''): WP_REST_Response|WP_Error {
    $request = new WP_REST_Request('POST', '/' . StopwatchRest::ROUTES . TimeLogRest::ROUTE);
    $request->set_body_params(['record' => $at, 'action' => $action, 'typed' => $typed]);
    $answer = rest_do_request($request);

    return $answer->is_error() ? $answer->as_error() : $answer;
};
$started = $event($q, 'start');
check('▶ as an event answers the block with ⏸', $started instanceof WP_REST_Response && str_contains($started->get_data()['html'], 'value="stop"'), json_encode($started instanceof WP_REST_Response ? $started->get_data() : $started));
$stopped = $event($q, 'stop');
check('⏸ as an event answers the block with ▶', $stopped instanceof WP_REST_Response && str_contains($stopped->get_data()['html'], 'value="start"'));
$added = $event($q, 'add', '1:30:00');
check('a typed 1:30:00 adds 5400 s to the step', $added instanceof WP_REST_Response && abs(($times->logsOf([$q])[$q]->totals('2026-12-01 12:00:00')['test'] ?? 0) - 5460) < 120, json_encode($times->logsOf([$q])[$q]->totals('2026-12-01 12:00:00')));
// Stefan 01.12. 17:45 «Zeit hinzufügen löscht alle Zeiten»: after an Abschluss the block showed only what was still open — 0:00:00.
$settled = ModelDoor::inAct(static function () use ($door, $times, $node, $q): array {
    $door->write([['op' => 'create_record', 'node' => $node]]);

    return $times->settle($q);
});
$all   = $times->logsOf([$q])[$q]->totals(gmdate('Y-m-d H:i:s'))['test'] ?? 0.0;
$after = TimeLogRest::block($q);
$clock = (new \Taxmod\Core\Service\Duration([\Taxmod\Core\Service\Duration::SECONDS => 1.0]))->shown($all);
check('after a settlement the row still shows all that was recorded', $all > 0 && str_contains($after, '>' . $clock . '<') && str_contains($after, 'taxmod-timelog-total"><th scope="row">' . esc_html__('Total time', 'taxmod') . '</th><td class="taxmod-timelog-time">' . $clock), $after);
check('… with the part not yet settled beside it', str_contains($after, esc_html(sprintf(__('(open: %s)', 'taxmod'), '0:00:00'))), $after);
$more = $event($q, 'add', '0:10:00');
check('a typed time adds to what is shown', $more instanceof WP_REST_Response && str_contains($more->get_data()['html'], '>' . (new \Taxmod\Core\Service\Duration([\Taxmod\Core\Service\Duration::SECONDS => 1.0]))->shown($all + 600) . '<'), json_encode($more instanceof WP_REST_Response ? $more->get_data() : $more));
$door->undo((int) $settled['act']);
$wrong = $event($q, 'add', 'zwei Stunden');
check('what it does not understand is refused with 400', $wrong instanceof WP_Error && ($wrong->get_error_data()['status'] ?? 0) === 400);
$step = '';
$none = $event($q, 'start');
check('without a step nothing may start (409)', $none instanceof WP_Error && ($none->get_error_data()['status'] ?? 0) === 409);

echo "\n== 7. Steps, info, follow, remove (Stefan 18.12.) ==\n";
$step  = 'bau';
$fresh = wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => [['op' => 'create_record', 'ref' => 'z', 'node' => $node]]]);
$z     = (int) ($fresh['refs']['z'] ?? 0);
add_filter(TimeEntries::STATUS_FILTER, static function (mixed $given, mixed $record) use (&$step, $z): mixed {
    return (int) $record === $z ? $step : $given;
}, 11, 2);
add_filter(TimeLogRest::KINDS_FILTER, static fn (mixed $given, mixed $record): mixed => (int) $record === $z ? ['plan' => 'Planung', 'bau' => 'Bau', 'test' => 'Test'] : $given, 11, 2);
$idle = TimeLogRest::block($z);
check('every step of the module is a row, in its order, one not reached greyed', strpos($idle, '>Planung<') < strpos($idle, '>Bau<') && strpos($idle, '>Bau<') < strpos($idle, '>Test<') && substr_count($idle, 'taxmod-timelog-idle') === 2, $idle);
$times->add($z, $me, 600.0, null, 'IC-Sockel gelötet');
$times->add($z, $me, 300.0, null, '');
$log = $times->logsOf([$z])[$z];
check('two entries of one step are added up in its row', ($log->totals('2026-12-01 12:00:00')['bau'] ?? 0) === 900.0 && count($log->entriesOf('bau')) === 2);
check('the info is kept with its entry, an empty one stays empty', array_column($log->entriesOf('bau'), 'info') === ['IC-Sockel gelötet', ''], json_encode($log->entriesOf('bau')));
$shown = TimeLogRest::block($z);
check('the info of the current step is offered from the last entry that had one', str_contains($shown, 'class="taxmod-timelog-info" maxlength="200" value="IC-Sockel gelötet"'), $shown);
$addRow = (string) strstr($shown, 'taxmod-timelog-add');
check('the info stands in the row «add time»: time, info, + (Stefan 19.12.)', strpos($addRow, 'taxmod-timelog-typed') < strpos($addRow, 'taxmod-timelog-info') && strpos($addRow, 'taxmod-timelog-info') < strpos($addRow, 'value="add"') && strpos($addRow, 'value="add"') < strpos($addRow, '</tr>'), $shown);
check('a step without time stays in its place before the steps with time (Earth-e2e 18.12.)', strpos($shown, '>Planung<') < strpos($shown, '>Bau<'), $shown);
check('▸ lists the entries of a step under its row, with 🗑 each', substr_count($shown, 'data-taxmod-timelog-of="bau"') === 2 && substr_count($shown, 'value="remove"') === 2 && str_contains($shown, 'IC-Sockel gelötet'), $shown);
$times->start($z, $me, '2026-12-01 10:00:00', 'Nacharbeit R4');
$step  = 'test';
$moved = $times->follow($z, '2026-12-01 10:30:00');
$log   = $times->logsOf([$z])[$z];
check('a change of step ends the running entry in the old step …', count($moved) === 1 && ($log->totals('2026-12-01 10:30:00')['bau'] ?? 0) === 2700.0, json_encode($log->totals('2026-12-01 10:30:00')));
check('… and it runs on in the new one, with its info', ($log->runningOf($me)['kind'] ?? '') === 'test' && ($log->runningOf($me)['info'] ?? '') === 'Nacharbeit R4' && ($log->totals('2026-12-01 10:40:00')['test'] ?? 0) === 600.0);
check('following again in the same step writes nothing', $times->follow($z, '2026-12-01 10:45:00') === []);
$times->stop($z, $me, '2026-12-01 11:00:00', 'Test bestanden');
check('an info typed while it ran is the entry\'s at ⏸', ($times->logsOf([$z])[$z]->entriesOf('test')[0]['info'] ?? '') === 'Test bestanden');
$gone  = (int) $times->logsOf([$z])[$z]->entriesOf('bau')[1]['id'];
$event2 = static function (array $body): WP_REST_Response|WP_Error {
    $request = new WP_REST_Request('POST', '/' . StopwatchRest::ROUTES . TimeLogRest::ROUTE);
    $request->set_body_params($body);
    $answer = rest_do_request($request);

    return $answer->is_error() ? $answer->as_error() : $answer;
};
$removed = $event2(['record' => $z, 'action' => 'remove', 'entry' => $gone]);
check('🗑 as an event takes the entry away', $removed instanceof WP_REST_Response && $times->logsOf([$z])[$z]->entry($gone) === null, json_encode($removed instanceof WP_REST_Response ? $removed->get_data()['act'] : $removed));
$door->undo((int) $removed->get_data()['act']);
check('… and its undo brings it back', $times->logsOf([$z])[$z]->entry($gone) !== null);
$foreign = $event2(['record' => $z, 'action' => 'remove', 'entry' => $gone + 999999]);
check('an entry of another record is refused', $foreign instanceof WP_Error);
$withInfo = $event2(['record' => $z, 'action' => 'add', 'typed' => '0:05:00', 'info' => 'Sichtprüfung']);
check('«add» as an event carries the info', $withInfo instanceof WP_REST_Response && in_array('Sichtprüfung', array_column($times->logsOf([$z])[$z]->entriesOf('test'), 'info'), true));
$closed = ModelDoor::inAct(static function () use ($door, $times, $node, $z): array {
    $door->write([['op' => 'create_record', 'node' => $node]]);

    return $times->settle($z);
});
$taken  = $event2(['record' => $z, 'action' => 'remove', 'entry' => $closed['result'][0] ?? 0]);
check('a settled entry is not removed (409)', $taken instanceof WP_Error && ($taken->get_error_data()['status'] ?? 0) === 409);
$door->undo((int) $closed['act']);

echo "\n== 8. Change a duration, settled entries where the module allows (Stefan 30.12.) ==\n";
$step   = 'bau';
$one    = (int) $times->logsOf([$z])[$z]->entriesOf('bau')[0]['id'];
$before = $times->logsOf([$z])[$z]->entry($one)['seconds'];
$typed  = $event2(['record' => $z, 'action' => 'change', 'entry' => $one, 'typed' => '0:03:00']);
check('✓ as an event sets the duration', $typed instanceof WP_REST_Response && $times->logsOf([$z])[$z]->entry($one)['seconds'] === 180.0, json_encode($times->logsOf([$z])[$z]->entry($one)));
check('… the line offers the new duration with ✓', $typed instanceof WP_REST_Response && str_contains($typed->get_data()['html'], 'class="taxmod-timelog-change" size="8" value="0:03:00"') && str_contains($typed->get_data()['html'], 'value="change"'));
$door->undo((int) $typed->get_data()['act']);
check('… and its undo brings the old duration back', $times->logsOf([$z])[$z]->entry($one)['seconds'] === $before);
$times->start($z, $me, '2026-12-01 12:00:00');
$runner  = (int) $times->logsOf([$z])[$z]->runningOf($me)['id'];
$running = $event2(['record' => $z, 'action' => 'change', 'entry' => $runner, 'typed' => '0:01:00']);
check('a running entry is refused (409)', $running instanceof WP_Error && ($running->get_error_data()['status'] ?? 0) === 409);
$times->stop($z, $me, '2026-12-01 12:10:00');
$zero = $times->change($z, $runner, 0.0);
check('0 removes the entry', $times->logsOf([$z])[$z]->entry($runner) === null);
$door->undo($zero);
check('… and its undo brings it back', $times->logsOf([$z])[$z]->entry($runner) !== null);
$closed  = ModelDoor::inAct(static function () use ($door, $times, $node, $z): array {
    $door->write([['op' => 'create_record', 'node' => $node]]);

    return $times->settle($z);
});
$settled = (int) ($closed['result'][0] ?? 0);
$length  = $times->logsOf([$z])[$z]->entry($settled)['seconds'];
$locked  = $event2(['record' => $z, 'action' => 'change', 'entry' => $settled, 'typed' => '0:01:00']);
check('without the filter a settled entry is not changed (409)', $locked instanceof WP_Error && ($locked->get_error_data()['status'] ?? 0) === 409);
check('… and the block offers neither ✓ nor 🗑 at it', ! str_contains(TimeLogRest::block($z), 'data-taxmod-timelog-entry="' . $settled . '"'));
$heard = [];
$allow = static fn (mixed $given, mixed $record): mixed => (int) $record === $z ? true : $given;
$hear  = static function (mixed $record, mixed $kind) use (&$heard): void {
    $heard[] = [(int) $record, (string) $kind, ModelDoor::actNow()];
};
add_filter(TimeEntries::EDITABLE_FILTER, $allow, 10, 2);
add_action(TimeEntries::CHANGED_ACTION, $hear, 10, 2);
check('with the filter the block offers ✓ and 🗑 at it', substr_count(TimeLogRest::block($z), 'data-taxmod-timelog-entry="' . $settled . '"') === 2);
$changed = $times->change($z, $settled, 60.0);
check('… a settled entry is changed', $times->logsOf([$z])[$z]->entry($settled)['seconds'] === 60.0 && $times->logsOf([$z])[$z]->entry($settled)['settled'] !== 0);
check('… the change hook ran once, in the act of the change', count($heard) === 1 && $heard[0][0] === $z && $heard[0][2] === $changed, json_encode([$heard, $changed]));
$door->undo($changed);
check('… its undo brings the old duration back', $times->logsOf([$z])[$z]->entry($settled)['seconds'] === $length);
$heard   = [];
$dropped = $times->remove($z, $settled);
check('… a settled entry is removed, the hook in its act', $times->logsOf([$z])[$z]->entry($settled) === null && count($heard) === 1 && $heard[0][2] === $dropped, json_encode($heard));
$door->undo($dropped);
check('… its undo brings it back, still settled', ($times->logsOf([$z])[$z]->entry($settled)['settled'] ?? 0) !== 0);
$heard = [];
$open  = $times->add($z, $me, 120.0);
$fresh = (int) array_values(array_filter($times->logsOf([$z])[$z]->entriesOf('bau'), static fn (array $e): bool => $e['settled'] === 0))[0]['id'];
$times->change($z, $fresh, 90.0);
check('an open entry changes without the hook', $heard === []);
remove_filter(TimeEntries::EDITABLE_FILTER, $allow, 10);
remove_action(TimeEntries::CHANGED_ACTION, $hear, 10);
$door->undo((int) $closed['act']);

echo $bad === 0 ? "\nAll checks passed.\n" : "\n$bad check(s) FAILED.\n";
exit($bad === 0 ? 0 : 1);
