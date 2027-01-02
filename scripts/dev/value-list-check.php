<?php declare(strict_types=1);
/**
 * A list sent to a field holding values is written or refused by name, never answered «applied» with nothing written (CD-10).
 *
 *     php scripts/dev/value-list-check.php [path/to/wordpress]
 *
 * ⚠️ *e2e 04.12. (eBay-Angebote): set_values {feld: ["Text4"]} and {feld: {"0": "Text5"}} at a text field answered applied and wrote
 * nothing — writeRecord took every list for parts and skipped what was no part. Measured at the result: a field taking one value takes
 * a list of exactly one, a field taking several takes a list as its rows, anything else is refused naming field, record and form.*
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
use Taxmod\Core\Model\Type\TextType;
use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;
use Taxmod\WordPress\Plugin;

$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $bad;
    echo ($passed ? '  OK   ' : '  FAIL ') . $what . ($passed || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $passed ? 0 : 1;
}

$admin = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
wp_set_current_user((int) ($admin[0] ?? 1));

$plugin = (new ReflectionClass(Plugin::class))->newInstanceWithoutConstructor();
(new ReflectionProperty($plugin, 'file'))->setValue($plugin, dirname(__DIR__, 2) . '/wp-taxonomy-modeler.php');
$model = (new ReflectionMethod($plugin, 'frameworkNodes'))->invoke($plugin)->rootOf(Branch::Model);
$text  = (new WpdbNodeRepository())->byImplementations([TextType::class])[TextType::class] ?? null;
$apply = static fn (array $changes): mixed => wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => $changes]);
$data  = static fn (array $changes): mixed => wp_get_ability('taxmod/write-data')->execute(['dry_run' => false, 'changes' => $changes]);
$door  = new ModelDoor();

$gebaut = $apply([
    ['op' => 'create_node', 'ref' => 'n', 'name' => '__vl Angebot', 'parent' => $model->id],
    ['op' => 'add_field', 'ref' => 'e', 'node' => '@n', 'target' => $text?->id ?? 0, 'name' => '__vl Titel', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'm', 'node' => '@n', 'target' => $text?->id ?? 0, 'name' => '__vl Stichworte', 'multiplicity' => '0..*'],
    ['op' => 'create_record', 'ref' => 'r', 'node' => '@n'],
]);

check('the test model is built', is_array($gebaut), is_wp_error($gebaut) ? $gebaut->get_error_message() : '');

if (! is_array($gebaut)) {
    exit(1);
}

$r      = $gebaut['refs'];
[$e, $m, $record] = [(string) $r['e'], (string) $r['m'], (int) $r['r']];
$werte  = static fn (string $feld): array => array_map('strval', $door->valuesOf([$record])[$record][(int) $feld] ?? []);
$setze  = static fn (array $values): mixed => $apply([['op' => 'set_values', 'record' => (string) $record, 'values' => $values]]);

$setze([$e => 'Text3']);
check('plain text is written', $werte($e) === ['Text3'], json_encode($werte($e)));

$a = $setze([$e => ['Text4']]);
check('a one-value field takes a list of one', ! is_wp_error($a) && $werte($e) === ['Text4'], is_wp_error($a) ? $a->get_error_message() : json_encode($werte($e)));

$a = $setze([$e => ['0' => 'Text5']]);
check('a one-value field takes {"0": value}', ! is_wp_error($a) && $werte($e) === ['Text5'], is_wp_error($a) ? $a->get_error_message() : json_encode($werte($e)));

$a = $data([['op' => 'set_values', 'record' => (string) $record, 'values' => [$e => ['Text6']]]]);
check('write-data does the same', ! is_wp_error($a) && $werte($e) === ['Text6'], is_wp_error($a) ? $a->get_error_message() : json_encode($werte($e)));

$a = $setze([$e => ['eins', 'zwei']]);
check('two values for a one-value field are refused', is_wp_error($a), is_wp_error($a) ? '' : json_encode([$a, $werte($e)]));
check('naming field, record and the form', is_wp_error($a) && str_contains($a->get_error_message(), '__vl Titel') && str_contains($a->get_error_message(), (string) $record), is_wp_error($a) ? $a->get_error_message() : '');
check('and nothing is written', $werte($e) === ['Text6'], json_encode($werte($e)));

$a = $setze([$e => ['neu' => ['x' => 'y']]]);
check('a part shape at a value field is refused', is_wp_error($a) && str_contains($a->get_error_message(), '__vl Titel'), is_wp_error($a) ? $a->get_error_message() : json_encode($a));

$a = $setze([$m => ['rot', 'blau']]);
check('a several-value field takes a list as its rows', ! is_wp_error($a) && $werte($m) === ['rot', 'blau'], is_wp_error($a) ? $a->get_error_message() : json_encode($werte($m)));

$a = $setze([$m => ['values' => ['gruen']]]);
check('the documented {values: [...]} still works', ! is_wp_error($a) && $werte($m) === ['gruen'], is_wp_error($a) ? $a->get_error_message() : json_encode($werte($m)));

// 22.12. (act 890385, a set's content row): inside a part, a list of one at a field taking one was dropped without a word.
$teil = $apply([
    ['op' => 'create_node', 'ref' => 'mn', 'name' => '__vl Material', 'parent' => $model->id],
    ['op' => 'create_record', 'ref' => 'mr', 'node' => '@mn'],
    ['op' => 'create_node', 'ref' => 'pn', 'name' => '__vl Inhaltszeile', 'parent' => $model->id],
    ['op' => 'add_field', 'ref' => 'pm', 'node' => '@pn', 'target' => '@mn', 'name' => '__vl Zeilenmaterial', 'kind' => 'aggregation', 'multiplicity' => '1..1'],
    ['op' => 'add_field', 'ref' => 'in', 'node' => (string) $r['n'], 'target' => '@pn', 'name' => '__vl Inhalt', 'kind' => 'composition', 'multiplicity' => '0..*'],
]);
check('a part node with a material field taking one', is_array($teil), is_wp_error($teil) ? $teil->get_error_message() : '');

if (is_array($teil)) {
    [$in, $pm, $mr] = [(string) $teil['refs']['in'], (string) $teil['refs']['pm'], (string) $teil['refs']['mr']];
    $teile = static fn (): array => array_map('intval', $door->valuesOf([$record])[$record][(int) $in] ?? []);
    $a     = $setze([$in => ['neu' => [$pm => [$mr]]]]);
    $neu   = $teile()[0] ?? 0;
    check('a part takes a list of one at its field taking one', ! is_wp_error($a) && $neu > 0 && array_map('strval', $door->valuesOf([$neu])[$neu][(int) $pm] ?? []) === [$mr],
        is_wp_error($a) ? $a->get_error_message() : json_encode([$neu, $door->valuesOf([$neu])[$neu] ?? null]));

    $a = $setze([$in => ['noch' => [$pm => [$mr, $mr]]]]);
    // 22.12. (1.0.1): duplicate_record on an order item made a record without its order.
    $d = $apply([['op' => 'duplicate_record', 'ref' => 'k', 'record' => (string) $neu]]);
    $k = is_array($d) ? (int) ($d['refs']['k'] ?? 0) : 0;
    check('a duplicated part hangs at the same holder', $k > 0 && $teile() === [$neu, $k], is_wp_error($d) ? $d->get_error_message() : json_encode([$k, $teile()]));

    check('two values there are refused by name', is_wp_error($a) && str_contains($a->get_error_message(), '__vl Zeilenmaterial'), is_wp_error($a) ? $a->get_error_message() : json_encode($a));
}

// 22.12. (act 3a, RXEF025): a unit alone into an empty held part is left out (D-1692) — the answer said «applied» and nothing more.
$z = $apply([
    ['op' => 'create_node', 'ref' => 'zb', 'name' => '__vl Bereich', 'parent' => $model->id],
    ['op' => 'add_field', 'ref' => 'ze', 'node' => '@zb', 'target' => '4030', 'name' => '__vl einheit', 'kind' => 'aggregation', 'multiplicity' => '1..1'],
    ['op' => 'create_node', 'ref' => 'zn', 'name' => '__vl Sicherung', 'parent' => $model->id],
    ['op' => 'add_field', 'ref' => 'zt', 'node' => '@zn', 'target' => '@zb', 'name' => '__vl Toleranz', 'kind' => 'composition', 'multiplicity' => '1..1'],
    ['op' => 'create_record', 'ref' => 'zr', 'node' => '@zn'],
]);
check('a record holding an empty part of a range', is_array($z), is_wp_error($z) ? $z->get_error_message() : '');

if (is_array($z)) {
    [$ze, $zt, $zr] = [(string) $z['refs']['ze'], (string) $z['refs']['zt'], (int) $z['refs']['zr']];
    $held = (int) (($door->valuesOf([$zr])[$zr][(int) $zt] ?? [0])[0] ?? 0);
    $a    = $apply([['op' => 'set_values', 'record' => (string) $zr, 'values' => [$zt => ['0' => [$ze => '4040']]]]]);
    $nw   = is_array($a) ? ($a['not_written'] ?? []) : [];
    check('a unit alone into the empty part is named as not written', $held > 0 && count($nw) === 1 && $nw[0]['part'] === $held && $nw[0]['field'] === (int) $zt, json_encode($a));
    $a = $apply([['op' => 'set_values', 'record' => (string) $held, 'values' => [$ze => '4040']]]);
    check('written at the part itself it stands', ! is_wp_error($a) && ! isset($a['not_written']) && array_map('intval', $door->valuesOf([$held])[$held][(int) $ze] ?? []) === [4040], json_encode([$a, $door->valuesOf([$held])[$held] ?? null]));
}

echo $bad === 0 ? "\nAll checks passed.\n" : "\n$bad check(s) FAILED.\n";
exit($bad === 0 ? 0 : 1);
