<?php declare(strict_types=1);
/**
 * Ein gerechnetes Feld über viele Sätze nachrechnen, ohne Kaskade ([D-1633](../../docs/NewConcept/90-decision-log.md)): `set_addons`
 * rechnet 400 Posten nach, je Posten höchstens so viele Anweisungen wie die Decke sagt.
 *
 *     php scripts/dev/calculation-bulk-check.php [path/to/wordpress]
 *
 * ```mermaid
 * flowchart LR
 *   S["set_addons"] --> N["alle Posten nachrechnen"]
 *   N --> W["gerechnetes Schreiben: als Nachlauf, weckt keinen neuen"]
 *   N --> M["Lesen des Modells bleibt gemerkt, solange es hält"]
 * ```
 *
 * @see docs/NewConcept/90-decision-log.md D-1633
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: null;

if ($root === null) {
    $dir = getcwd();
    while ($dir !== '' && ! is_readable($dir . '/wp-load.php')) {
        $up  = dirname($dir);
        $dir = $up === $dir ? '' : $up;
    }
    $root = $dir;
}

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Cannot find wp-load.php. Pass the WordPress folder as the first argument.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';

// ⚠️ **Kein Wächter schreibt in das Modell des Eigentümers** — siehe `lib/no-write.php`.
require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Taxmod\Core\Model\Branch;
use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Persistence\UnitScaffold;

$ok  = 0;
$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $ok, $bad;

    if ($passed) {
        $ok++;
        echo "  OK   $what\n";

        return;
    }

    $bad++;
    echo "  FAIL $what" . ($detail !== '' ? " — $detail" : '') . "\n";
}

$admin = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
wp_set_current_user((int) ($admin[0] ?? 1));

/**
 * Die Decke — **gemessen, nicht gewünscht; sie darf fallen und nie steigen.** Anweisungen je Posten beim Nachrechnen aller Posten
 * durch `set_addons`. Gemessen am 2026-12-01 (D-1627, D-1633), die Hälfte der Posten ohne Wert: vor dem Fix 46,7 je Posten bei 400
 * (bei 3 000: 144 106 Anweisungen, 105 s; live Abbruch nach 60 s), danach 7,1 bei 400 und 8,5 bei 3 000 (17 s).
 */
const CALCULATION_BULK_CEILING = 10.0;

$plugin = (new ReflectionClass(\Taxmod\WordPress\Plugin::class))->newInstanceWithoutConstructor();
(new ReflectionProperty($plugin, 'file'))->setValue($plugin, dirname(__DIR__, 2) . '/wp-taxonomy-modeler.php');
$model = (new ReflectionMethod($plugin, 'frameworkNodes'))->invoke($plugin)->rootOf(Branch::Model);
$door  = new ModelDoor();
[$wert, $einheit] = (new ReflectionMethod($door, 'unitValueFields'))->invoke($door);
$units = (int) get_option(UnitScaffold::NODE_OPTION_PREFIX . 'base_units', 0);
$apply = wp_get_ability('taxmod/apply');
$n     = 400;

echo "Wiese\n";

$r = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'eur', 'name' => '__cb Euro', 'parent' => $units, 'class' => 'Unit'],
    ['op' => 'create_node', 'ref' => 'grp', 'name' => '__cb Beträge', 'parent' => UnitScaffold::unitValueId()],
    ['op' => 'create_node', 'ref' => 'ep', 'name' => '__cb Einstand', 'parent' => '@grp', 'class' => 'UnitValue'],
    ['op' => 'create_node', 'ref' => 'ws', 'name' => '__cb Wert je Stück', 'parent' => '@grp', 'class' => 'UnitValue'],
    ['op' => 'create_node', 'ref' => 'we', 'name' => '__cb Wert eingegeben', 'parent' => '@grp', 'class' => 'UnitValue'],
    ['op' => 'create_node', 'ref' => 'kauf', 'name' => '__cb Kauf', 'parent' => $model->id],
    ['op' => 'add_field', 'ref' => 'fe', 'node' => '@kauf', 'target' => '@ep', 'name' => '__cb Einstandspreis', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'create_node', 'ref' => 'post', 'name' => '__cb Posten', 'parent' => $model->id],
    ['op' => 'add_field', 'ref' => 'fk', 'node' => '@post', 'target' => '@kauf', 'name' => '__cb Kauf', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'fw', 'node' => '@post', 'target' => '@ws', 'name' => '__cb Wert je Stück', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'fi', 'node' => '@post', 'target' => '@we', 'name' => '__cb Wert eingegeben', 'kind' => 'composition', 'multiplicity' => '0..1'],
]]);
check('die Wiese steht', is_array($r), is_wp_error($r) ? $r->get_error_message() : '');

if (! is_array($r)) {
    echo "\n$ok ok, $bad failed\n";
    exit(1);
}

$f = $r['refs'];

for ($start = 0; $start < $n; $start += 100) {
    $ch = [];

    for ($i = $start; $i < min($n, $start + 100); $i++) {
        $ch[] = ['op' => 'create_record', 'ref' => "k$i", 'node' => $f['kauf']];
        $ch[] = ['op' => 'set_values', 'record' => "@k$i", 'values' => [(string) $f['fe'] => ['neu' => [(string) $wert => '1.5', (string) $einheit => (string) $f['eur']]]]];
        $ch[] = ['op' => 'create_record', 'ref' => "p$i", 'node' => $f['post']];
        $werte = [(string) $f['fk'] => "@k$i"];

        // *Die Hälfte trägt den Wert schon — sie wird nicht geschrieben; die andere bekommt einen neuen Teil.*
        if ($i % 2 === 0) {
            $werte[(string) $f['fw']] = ['neu' => [(string) $wert => '1.5', (string) $einheit => (string) $f['eur']]];
        }

        $ch[] = ['op' => 'set_values', 'record' => "@p$i", 'values' => $werte];
    }

    $apply->execute(['dry_run' => false, 'changes' => $ch, 'brief' => true]);
}

echo "Nachrechnen\n";

$anweisungen = 0;
$zaehler     = static function (string $sql) use (&$anweisungen): string {
    $anweisungen++;

    return $sql;
};
add_filter('query', $zaehler);
$t = microtime(true);
$x = $apply->execute(['brief' => true, 'changes' => [
    ['op' => 'set_addons', 'node' => $f['ws'], 'field' => $f['fw'], 'addons' => [
        ['name' => 'calculate', 'fields' => ['operation' => 'plus', 'field' => (string) $f['fe'], 'via' => (string) $f['fk']]],
        ['name' => 'calculate', 'fields' => ['operation' => 'otherwise', 'field' => (string) $f['fi']]],
    ]],
]]);
$dauer = microtime(true) - $t;
remove_filter('query', $zaehler);

$je = $anweisungen / $n;
check('set_addons läuft durch', is_array($x), is_wp_error($x) ? $x->get_error_message() : '');
printf("  gemessen: %.1f je Posten, %d Anweisungen, %.1f s\n", $je, $anweisungen, $dauer);
check(sprintf('höchstens %.1f Anweisungen je Posten beim Nachrechnen', CALCULATION_BULK_CEILING), $je <= CALCULATION_BULK_CEILING, sprintf('%.1f (%d Anweisungen, %.1f s)', $je, $anweisungen, $dauer));

$records = new \Taxmod\WordPress\Persistence\WpdbRecordRepository();
$leer    = 0;

foreach ($records->ofNode((int) $f['post']) as $satz) {
    $teil = null;

    foreach ($records->valuesOf($satz->id) as $zeile) {
        $teil = $zeile->relationId === (int) $f['fw'] ? $zeile->value->reference : $teil;
    }

    $leer += $teil === null ? 1 : 0;
}

check('jeder Posten ist gerechnet', $leer === 0, "$leer leer");

echo "\n$ok ok, $bad failed\n";
exit($bad === 0 ? 0 : 1);
