<?php declare(strict_types=1);
/**
 * Rechenfelder über Verweis gegen die echte Datenbank ([D-1627](../../docs/NewConcept/90-decision-log.md)): ändert sich der Kauf,
 * wird der Posten, der über «Kauf» liest, im selben Lauf nachgerechnet; ohne Kauf gilt «otherwise»; das Undo des Akts stellt
 * beide wieder her.
 *
 *     php scripts/dev/calculation-via-check.php [path/to/wordpress]
 *
 * ```mermaid
 * flowchart LR
 *   K["Kauf: Einstandspreis"] --> P["Posten mit Kauf: Wert je Stück"]
 *   E["Posten ohne Kauf"] --> O["otherwise: Wert eingegeben"]
 *   U["Undo des Akts"] --> Z["beide wie vorher"]
 * ```
 *
 * @see docs/NewConcept/90-decision-log.md D-1627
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
use Taxmod\Core\Model\RelationKind;
use Taxmod\Core\Model\SimpleType;
use Taxmod\WordPress\ModelDoor;
use Taxmod\Core\Model\TypedValue;
use Taxmod\WordPress\Persistence\WpdbRecordRepository;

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

$plugin = (new ReflectionClass(\Taxmod\WordPress\Plugin::class))->newInstanceWithoutConstructor();
(new ReflectionProperty($plugin, 'file'))->setValue($plugin, dirname(__DIR__, 2) . '/wp-taxonomy-modeler.php');
$framework = (new ReflectionMethod($plugin, 'frameworkNodes'))->invoke($plugin);
$screen    = $plugin->screen();
$editor    = $plugin->editor();
$daten     = $screen->entries();
$typen     = (new ReflectionMethod($plugin, 'typeNodes'))->invoke($plugin);
$records   = new WpdbRecordRepository();

$wertIn = static function (int $satz, int $feld) use ($records): ?TypedValue {
    foreach ($records->valuesOf($satz) as $zeile) {
        if ($zeile->relationId === $feld) {
            return $zeile->value;
        }
    }

    return null;
};

$dezimal = $typen->nodeId(SimpleType::Decimal);
check('Dezimal ist gesät', $dezimal !== null);

if ($dezimal === null) {
    echo "\n$ok ok, $bad failed\n";
    exit(1);
}

echo "Wiese\n";

$model     = $framework->rootOf(Branch::Model);
$kauf      = $editor->createNode('__cv Kauf', $model->id);
$einstand  = $editor->addField($kauf->id, $dezimal, '__cv Einstandspreis');
$posten    = $editor->createNode('__cv Posten', $model->id);
$ausKauf   = $editor->addField($posten->id, $kauf->id, '__cv Kauf', RelationKind::Aggregation);
$eingabe   = $editor->addField($posten->id, $dezimal, '__cv Wert eingegeben');
$stueck    = $editor->addField($posten->id, $dezimal, '__cv Wert je Stück');

$einkauf   = $daten->create($kauf->id)->id;
$mitKauf   = $daten->create($posten->id)->id;
$ohneKauf  = $daten->create($posten->id)->id;
$daten->put($einkauf, $einstand->id, TypedValue::ofDecimal('1.5'));
$daten->put($mitKauf, $ausKauf->id, TypedValue::ofRecordReference($einkauf));
$daten->put($mitKauf, $eingabe->id, TypedValue::ofDecimal('9'));
$daten->put($ohneKauf, $eingabe->id, TypedValue::ofDecimal('0.25'));

echo "Schritte setzen\n";

$screen->setAddons($dezimal, [
    ['name' => 'calculate', 'fields' => ['operation' => 'plus', 'field' => (string) $einstand->id, 'via' => (string) $ausKauf->id]],
    ['name' => 'calculate', 'fields' => ['operation' => 'otherwise', 'field' => (string) $eingabe->id]],
], $stueck->id);

check('mit Kauf: der Einstandspreis des Kaufs', $wertIn($mitKauf, $stueck->id)?->decimal === '1.5', (string) $wertIn($mitKauf, $stueck->id)?->decimal);
check('ohne Kauf: otherwise, der eingegebene Wert', $wertIn($ohneKauf, $stueck->id)?->decimal === '0.25', (string) $wertIn($ohneKauf, $stueck->id)?->decimal);

echo "Kauf ändert sich (D-1627)\n";

$door   = new ModelDoor();
$antwort = $door->write([['op' => 'set_values', 'record' => (string) $einkauf, 'values' => [(string) $einstand->id => '2.75']]]);
$akt    = (int) ($antwort['act'] ?? 0);
check('der Kauf ist geschrieben, mit Akt', $akt > 0, wp_json_encode($antwort));
check('der Posten ist nachgerechnet, ohne eigenes Schreiben', $wertIn($mitKauf, $stueck->id)?->decimal === '2.75', (string) $wertIn($mitKauf, $stueck->id)?->decimal);
check('der Posten ohne Kauf bleibt beim eingegebenen Wert', $wertIn($ohneKauf, $stueck->id)?->decimal === '0.25', (string) $wertIn($ohneKauf, $stueck->id)?->decimal);

echo "Undo\n";

$door->undo($akt);
check('Undo des Akts: der Kauf hat wieder 1.5', $wertIn($einkauf, $einstand->id)?->decimal === '1.5', (string) $wertIn($einkauf, $einstand->id)?->decimal);
check('Undo des Akts: der Posten hat wieder 1.5', $wertIn($mitKauf, $stueck->id)?->decimal === '1.5', (string) $wertIn($mitKauf, $stueck->id)?->decimal);

echo "Aufräumen\n";

$screen->setAddons($dezimal, [], $stueck->id);
check('ohne Schritte ist das Feld wieder frei', $editor->relationById($stueck->id)?->readOnly === false);

echo "\n$ok ok, $bad failed\n";
exit($bad === 0 ? 0 : 1);
