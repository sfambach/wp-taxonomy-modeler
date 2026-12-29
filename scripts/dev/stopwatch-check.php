<?php declare(strict_types=1);
/**
 * A duration field with its stopwatch (D-1612): start → stop adds the stretch and empties the partner, the undo brings both back, a
 * second start keeps the first moment, a typed time is read in the field's units or refused, a field without a partner draws no button, and ▶/⏸ as an event answer
 * the new state without a page.
 *
 *     php scripts/dev/stopwatch-check.php [path/to/wordpress]
 *
 * ⚠️ *Measured at the result, in its own model `__sw`: the values read back through the door, the markup as `ListPage::duration()` draws it.*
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

use Taxmod\Core\Exception\NotADuration;
use Taxmod\Core\Model\Branch;
use Taxmod\Core\Model\Type\DateTimeType;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Persistence\UnitScaffold;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;
use Taxmod\WordPress\Plugin;
use Taxmod\WordPress\StopwatchRest;

$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $bad;
    echo ($passed ? '  OK   ' : '  FAIL ') . $what . ($passed || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $passed ? 0 : 1;
}

$admin = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
wp_set_current_user((int) ($admin[0] ?? 1));

$plugin   = (new ReflectionClass(Plugin::class))->newInstanceWithoutConstructor();
(new ReflectionProperty($plugin, 'file'))->setValue($plugin, dirname(__DIR__, 2) . '/wp-taxonomy-modeler.php');
$model    = (new ReflectionMethod($plugin, 'frameworkNodes'))->invoke($plugin)->rootOf(Branch::Model);
$datetime = (new WpdbNodeRepository())->byImplementations([DateTimeType::class])[DateTimeType::class] ?? null;
$units    = (int) get_option(UnitScaffold::NODE_OPTION_PREFIX . 'base_units', 0);
$door     = new ModelDoor();

$gebaut = wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 's', 'name' => '__sw Sekunde', 'parent' => $units, 'class' => 'Unit'],
    ['op' => 'set_label', 'node' => '@s', 'role' => 'symbol', 'text' => 's'],
    ['op' => 'create_node', 'ref' => 'min', 'name' => '__sw Minute', 'parent' => $units, 'class' => 'Unit'],
    ['op' => 'set_label', 'node' => '@min', 'role' => 'symbol', 'text' => 'min'],
    ['op' => 'set_setting', 'node' => '@min', 'attribute' => 'umrechnung', 'value' => 'conversion'],
    ['op' => 'set_setting', 'node' => '@min', 'attribute' => 'factor', 'value' => '60'],
    ['op' => 'create_node', 'ref' => 'h', 'name' => '__sw Stunde', 'parent' => $units, 'class' => 'Unit'],
    ['op' => 'set_label', 'node' => '@h', 'role' => 'symbol', 'text' => 'h'],
    ['op' => 'set_setting', 'node' => '@h', 'attribute' => 'umrechnung', 'value' => 'conversion'],
    ['op' => 'set_setting', 'node' => '@h', 'attribute' => 'factor', 'value' => '3600'],
    ['op' => 'create_node', 'ref' => 'd', 'name' => '__sw Dauer', 'parent' => UnitScaffold::unitValueId(), 'class' => 'UnitValue'],
    ['op' => 'set_list', 'node' => '@d', 'attribute' => 'erlaubte_einheiten', 'members' => ['@s', '@min', '@h']],
    ['op' => 'create_node', 'ref' => 'a', 'name' => '__sw Auftrag', 'parent' => $model->id],
    ['op' => 'add_field', 'ref' => 'f', 'node' => '@a', 'target' => '@d', 'name' => '__sw Zeit', 'kind' => 'composition'],
    ['op' => 'add_field', 'ref' => 'g', 'node' => '@a', 'target' => '@d', 'name' => '__sw Ohne Uhr', 'kind' => 'composition'],
    ['op' => 'add_field', 'ref' => 'p', 'node' => '@a', 'target' => $datetime?->id ?? 0, 'name' => '__sw läuft seit'],
    ['op' => 'set_setting', 'node' => '@d', 'field' => '@f', 'attribute' => 'stoppuhr_seit', 'value' => '@p'],
    ['op' => 'create_record', 'ref' => 'r', 'node' => '@a'],
    ['op' => 'create_record', 'ref' => 'q', 'node' => '@a'],
]]);

check('the test model is built', is_array($gebaut), is_wp_error($gebaut) ? $gebaut->get_error_message() : '');

if (! is_array($gebaut)) {
    exit(1);
}

$r = $gebaut['refs'];
[$f, $g, $p, $record] = [(int) $r['f'], (int) $r['g'], (int) $r['p'], (int) $r['r']];

echo "\n== 1. Partner at the field ==\n";
check('the field names its partner', $door->stopwatchPartner($f) === $p, var_export($door->stopwatchPartner($f), true));
check('the same data element at another field has none', $door->stopwatchPartner($g) === null);
check('the units come with their factors', $door->durationUnits($f) == ['s' => 1.0, 'min' => 60.0, 'h' => 3600.0], json_encode($door->durationUnits($f)));

echo "\n== 2. Typed ==\n";
$typed = $door->putDuration($record, $f, '1:30');
check('«1:30» is one change', $typed !== null && $typed > 0);
check('… and stands as 5400 s', abs(($door->amountsOf([$record], [$f])[$record][$f] ?? -1) - 5400) < 1e-6, json_encode($door->amountsOf([$record], [$f])));
check('the same time again writes nothing', $door->putDuration($record, $f, '90 min') === null);
$refused = false;

try {
    $door->putDuration($record, $f, 'zwei Stunden');
} catch (NotADuration) {
    $refused = true;
}

check('what it does not understand is refused, never 0', $refused && abs(($door->amountsOf([$record], [$f])[$record][$f] ?? -1) - 5400) < 1e-6);

echo "\n== 3. Start, stop, undo ==\n";
$start = $door->startStopwatch($record, $f, '2026-12-01 08:00:00');
check('start is one change', $start !== null && $start > 0);
check('… and the partner holds the moment', ($door->stopwatchesOf([$record], $f)[$record]['since'] ?? null) === '2026-12-01 08:00:00', json_encode($door->stopwatchesOf([$record], $f)));
check('a second start writes nothing', $door->startStopwatch($record, $f, '2026-12-01 08:05:00') === null);
check('… and keeps the first moment', ($door->stopwatchesOf([$record], $f)[$record]['since'] ?? null) === '2026-12-01 08:00:00');

$stop  = $door->stopStopwatch($record, $f, '2026-12-01 08:45:00');
$state = $door->stopwatchesOf([$record], $f)[$record];
check('stop is one change', $stop !== null && $stop > 0);
check('the stretch is added (1:30 + 0:45 = 8100 s)', abs($state['seconds'] - 8100) < 1e-6, json_encode($state));
check('the partner is empty', $state['since'] === null, json_encode($state));
check('a second stop writes nothing', $door->stopStopwatch($record, $f, '2026-12-01 09:00:00') === null);

$door->undo($stop);
$state = $door->stopwatchesOf([$record], $f)[$record];
check('the undo of the stop brings back both', abs($state['seconds'] - 5400) < 1e-6 && $state['since'] === '2026-12-01 08:00:00', json_encode($state));
$other = (int) $r['q'];
$door->undo((int) $door->startStopwatch($other, $f, '2026-12-01 08:00:00'));
check('the undo of a start empties the partner', $door->stopwatchesOf([$other], $f)[$other]['since'] === null);

echo "\n== 4. Drawn ==\n";
$units = $door->durationUnits($f);
$watch = ['since' => null, 'name' => 'do', 'start' => 'go', 'stop' => 'halt', 'now' => '2026-12-01 08:00:00', 'record' => $record, 'field' => $f];
$with  = ListPage::duration('zeit', 5400.0, $units, $watch);
$runs  = ListPage::duration('zeit', 5400.0, $units, ['since' => '2026-12-01 08:00:00', 'now' => '2026-12-01 08:30:00'] + $watch);
$plain = ListPage::duration('zeit', 5400.0, $units);
check('the box shows a clock h:mm:ss (Stefan 14:53)', str_contains($plain, 'value="1:30:00"'), $plain);
check('with a partner: ▶', str_contains($with, 'value="go"') && ! str_contains($with, 'value="halt"'), $with);
check('stopped: the running time is there, hidden', (bool) preg_match('/taxmod-stopwatch-running"[^>]* hidden>/', $with), $with);
check('running: ⏸ and the running time beside the stored one', str_contains($runs, 'value="halt"') && str_contains($runs, 'data-taxmod-stopwatch="7200"') && str_contains($runs, 'value="1:30:00"') && str_contains($runs, '>2:00:00<'), $runs);
check('the field carries its event address (Stefan 14:54)', str_contains($with, 'data-taxmod-stopwatch-url="') && str_contains($with, 'data-taxmod-stopwatch-record="' . $record . '"') && str_contains($with, 'data-taxmod-stopwatch-field="' . $f . '"'), $with);
check('a field without a partner draws no button and no event', ! str_contains($plain, '<button') && ! str_contains($plain, 'data-taxmod-stopwatch-url'), $plain);
$other = ListPage::duration('zeit', 0.0, $units, ['form' => 'elsewhere'] + $watch, ['form' => 'head']);
check('▶ posts its own form, the box the head', str_contains($other, 'form="elsewhere"') && str_contains($other, 'form="head"'), $other);

echo "\n== 5. The event ==\n";
$event = static function (int $at, bool $start, string $typed = '') use ($f): WP_REST_Response|WP_Error {
    $request = new WP_REST_Request('POST', '/' . StopwatchRest::ROUTES . StopwatchRest::ROUTE);
    $request->set_body_params(['record' => $at, 'field' => $f, 'start' => $start, 'typed' => $typed]);

    $answer = rest_do_request($request);

    return $answer->is_error() ? $answer->as_error() : $answer;
};
$fresh   = (int) $r['q'];
$started = $event($fresh, true, '0:10:00');
$data    = $started instanceof WP_REST_Response ? $started->get_data() : [];
check('▶ with a typed time: saved first, then running', ($data['running'] ?? false) === true && abs(($data['seconds'] ?? -1) - 600) < 1e-6 && count($data['acts'] ?? []) === 2, json_encode($data ?: $started));
$stopped = $event($fresh, false);
$data    = $stopped instanceof WP_REST_Response ? $stopped->get_data() : [];
check('⏸ adds, never empties (Stefan 14:53)', ($data['running'] ?? true) === false && ($data['seconds'] ?? 0) >= 600 && ($data['shown'] ?? '') !== '', json_encode($data ?: $stopped));
$wrong = $event($fresh, true, 'zwei Stunden');
check('a time it does not understand is refused with 400', $wrong instanceof WP_Error && ($wrong->get_error_data()['status'] ?? 0) === 400);
$veto = static fn (): string => 'nicht jetzt';
add_filter(StopwatchRest::ALLOWED_FILTER, $veto);
$refused = $event($fresh, true);
remove_filter(StopwatchRest::ALLOWED_FILTER, $veto);
check('a module\'s veto stops it with its own words', $refused instanceof WP_Error && $refused->get_error_message() === 'nicht jetzt' && $door->stopwatchesOf([$fresh], $f)[$fresh]['since'] === null);
$bare = new WP_REST_Request('POST', '/' . StopwatchRest::ROUTES . StopwatchRest::ROUTE);
$bare->set_body_params(['record' => $fresh, 'field' => $g, 'start' => true]);
$none = rest_do_request($bare);
check('a field without a partner answers 404', $none->get_status() === 404, (string) $none->get_status());

echo $bad === 0 ? "\nAll checks passed.\n" : "\n$bad check(s) FAILED.\n";
exit($bad === 0 ? 0 : 1);
