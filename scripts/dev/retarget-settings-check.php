<?php declare(strict_types=1);
/**
 * Ein Feld wechselt sein Ziel, und was an ihm eingestellt ist, wandert mit (D-1647).
 *
 *     php scripts/dev/retarget-settings-check.php [path/to/wordpress]
 *
 * ```mermaid
 * flowchart LR
 *   S["Rechenschritte am alten Ziel"] --> R["retarget_field"]
 *   R --> N["Schritte am neuen Ziel, gerechnet wird weiter"]
 *   L["liegengeblieben"] --> G["retarget auf dasselbe Ziel holt sie nach"]
 * ```
 *
 * @see docs/NewConcept/90-decision-log.md D-1647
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
use Taxmod\Core\Model\Multiplicity;
use Taxmod\Core\Model\RelationKind;
use Taxmod\Core\Model\SimpleType;
use Taxmod\Core\Model\TypedValue;
use Taxmod\WordPress\Persistence\WpdbRecordRepository;
use Taxmod\WordPress\Persistence\WpdbSettingsRepository;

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
$settings  = new WpdbSettingsRepository();

$wertIn = static function (int $satz, int $feld) use ($records): ?TypedValue {
    foreach ($records->valuesOf($satz) as $zeile) {
        if ($zeile->relationId === $feld) {
            return $zeile->value;
        }
    }

    return null;
};

/** @return list<int> die Knoten, an denen Zeilen dieses Feldes stehen */
$knotenDer = static function (int $feld) use ($settings): array {
    $aus = [];

    foreach ($settings->valuesAtRelations([$feld]) as $zeile) {
        if ($zeile->relationId === $feld && $zeile->nodeId !== null) {
            $aus[] = $zeile->nodeId;
        }
    }

    sort($aus);

    return $aus;
};

$dezimal = $typen->nodeId(SimpleType::Decimal);
$text    = $typen->nodeId(SimpleType::Text);
$ganz    = $typen->nodeId(SimpleType::Int);
check('Dezimal, Text und Ganzzahl sind gesät', $dezimal !== null && $text !== null && $ganz !== null);

if ($dezimal === null || $text === null || $ganz === null) {
    echo "\n$ok ok, $bad failed\n";
    exit(1);
}

echo "Wiese\n";

$model    = $framework->rootOf(Branch::Model);
$betrag   = $editor->createNode('__rs Betrag', $model->id);
$wert     = $editor->addField($betrag->id, $dezimal, '__rs wert');
$einheit  = $editor->addField($betrag->id, $text, '__rs einheit');
$element  = $editor->createNode('__rs Einstandspreis', $betrag->id);
$kauf     = $editor->createNode('__rs Kauf', $model->id);
$anzahl   = $editor->addField($kauf->id, $ganz, '__rs Anzahl');
$preis    = $editor->addField($kauf->id, $betrag->id, '__rs Preis gesamt', RelationKind::Composition);
$einstand = $editor->addField($kauf->id, $betrag->id, '__rs Einstandspreis je Stück', RelationKind::Composition);
$editor->setMultiplicity($kauf->id, $einstand->id, Multiplicity::ZeroToOne);

$satz = $daten->create($kauf->id)->id;
$daten->put($satz, $anzahl->id, TypedValue::ofInt(4));
$preisTeil = (int) $wertIn($satz, $preis->id)?->reference;
$daten->put($preisTeil, $wert->id, TypedValue::ofDecimal('8'));
$daten->put($preisTeil, $einheit->id, TypedValue::ofText('EUR'));

$schritt = static fn (string $art, int $feld): array => ['name' => 'calculate', 'fields' => ['operation' => $art, 'field' => (string) $feld]];
$screen->setAddons($betrag->id, [$schritt('plus', $preis->id), $schritt('divided_by', $anzahl->id)], $einstand->id);
$teil = (int) $wertIn($satz, $einstand->id)?->reference;
check('vorher gerechnet: 8 ÷ 4', $teil > 0 && $wertIn($teil, $wert->id)?->decimal === '2', (string) $wertIn($teil, $wert->id)?->decimal);
check('die Schritte stehen am Ziel', $knotenDer($einstand->id) === [$betrag->id, $betrag->id]);

echo "Ziel wechselt\n";

$editor->retargetField($kauf->id, $einstand->id, $element->id, true);
check('die Schritte wandern mit ans neue Ziel', $knotenDer($einstand->id) === [$element->id, $element->id], implode(',', $knotenDer($einstand->id)));

$daten->put($satz, $anzahl->id, TypedValue::ofInt(8));
$teil = (int) $wertIn($satz, $einstand->id)?->reference;
check('danach wird weiter gerechnet: 8 ÷ 8', $teil > 0 && $wertIn($teil, $wert->id)?->decimal === '1', (string) $wertIn($teil, $wert->id)?->decimal);

echo "Liegengeblieben\n";

// *Ein eigener Akt, wie es der Umzug vom 01.12. war — sonst trüge die Ablage die Nummer des nächsten Akts.*
$changelog = (new ReflectionMethod($plugin, 'changelog'))->invoke($plugin);
$changelog->beginAct();
$changelog->record($einstand->id, 'relation', 'probe left behind', null, null, null);

foreach ($settings->valuesAtRelations([$einstand->id]) as $zeile) {
    if ($zeile->relationId === $einstand->id && $zeile->nodeId !== null) {
        $settings->saveValue($zeile->atOtherNode($betrag->id), $zeile->version);
    }
}

$changelog->endAct();

check('liegengeblieben am alten Ziel', $knotenDer($einstand->id) === [$betrag->id, $betrag->id], implode(',', $knotenDer($einstand->id)));

$apply   = function_exists('wp_get_ability') ? wp_get_ability('taxmod/apply') : null;
check('taxmod/apply ist da', $apply !== null);

if ($apply === null) {
    echo "\n$ok ok, $bad failed\n";
    exit(1);
}

$antwort = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'retarget_field', 'node' => $kauf->id, 'field' => $einstand->id, 'target' => $element->id]]]);
$akt     = is_array($antwort) ? (int) ($antwort['act'] ?? 0) : 0;
check('retarget_field auf dasselbe Ziel ist ein Akt', $akt > 0, (string) wp_json_encode($antwort));
check('retarget auf dasselbe Ziel holt sie nach', $knotenDer($einstand->id) === [$element->id, $element->id], implode(',', $knotenDer($einstand->id)));

$daten->put($satz, $anzahl->id, TypedValue::ofInt(2));
$teil = (int) $wertIn($satz, $einstand->id)?->reference;
check('und es wird wieder gerechnet: 8 ÷ 2', $teil > 0 && $wertIn($teil, $wert->id)?->decimal === '4', (string) $wertIn($teil, $wert->id)?->decimal);

$rueck = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'undo_act', 'act' => $akt]]]);
check('undo_act geht durch', is_array($rueck), is_wp_error($rueck) ? $rueck->get_error_message() : '');
check('Undo des Akts: die Zeilen stehen wieder am alten Ziel (D-1611)', $knotenDer($einstand->id) === [$betrag->id, $betrag->id], implode(',', $knotenDer($einstand->id)));
$apply->execute(['dry_run' => false, 'changes' => [['op' => 'retarget_field', 'node' => $kauf->id, 'field' => $einstand->id, 'target' => $element->id]]]);

echo "Eine Einstellung eines anderen Knotens für das Feld\n";

$fremd = $editor->createNode('__rs Anderswo', $model->id);
$settings->addValue(\Taxmod\Core\Model\Setting\SettingsValue::atNode($fremd->id, 'Probe', 'probe', TypedValue::ofText('x'), $einstand->id));
$editor->retargetField($kauf->id, $einstand->id, $element->id, true);
check('eine Zeile an einem Knoten, der weder altes Ziel noch Vorfahr des neuen ist, bleibt stehen', in_array($fremd->id, $knotenDer($einstand->id), true), implode(',', $knotenDer($einstand->id)));
foreach ($settings->valuesAtRelations([$einstand->id]) as $zeile) {
    if ($zeile->nodeId === $fremd->id && $zeile->id !== null) {
        $settings->forgetValue($zeile->id);
    }
}

echo "Am Ziel steht schon eine\n";

$screen->setAddons($element->id, [$schritt('plus', $preis->id)], $einstand->id);
$vorher = $knotenDer($einstand->id);

foreach ($settings->valuesAtRelations([$einstand->id]) as $zeile) {
    if ($zeile->relationId === $einstand->id && $zeile->nodeId !== null) {
        $kopie = \Taxmod\Core\Model\Setting\SettingsValue::objectAtNode($betrag->id, $zeile->klasse, $zeile->attribut, (int) $zeile->valueObjectId, $einstand->id, $zeile->position);
        $settings->addValue($kopie);
        break;
    }
}

$editor->retargetField($kauf->id, $einstand->id, $element->id, true);
check('was das Ziel schon trägt, wird nicht überschrieben', array_values(array_diff($knotenDer($einstand->id), [$betrag->id])) === $vorher, implode(',', $knotenDer($einstand->id)));

echo "Was das Feld dem Renderer seines Ziels sagt (F29)\n";

// *Stefan 17.12.: «Abmessung» zeigte «Wert/Präfix/Einheit» statt Länge/Breite/Höhe — `with_label` = 0 an «laenge» stand im
// Renderer-Objekt des alten Ziels «Einheitenwert», das Datenelement «Länge» hat ein eigenes.*
$masse  = $editor->createNode('__rs Masse', $model->id);
$laenge = $editor->addField($masse->id, $betrag->id, '__rs laenge', RelationKind::Composition);
$aufbau = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'set_setting', 'node' => $betrag->id, 'attribute' => 'renderer', 'value' => 'compact'],
    ['op' => 'set_setting', 'node' => $betrag->id, 'field' => $laenge->id, 'attribute' => 'with_label', 'value' => '0'],
    ['op' => 'create_node', 'ref' => 'lang', 'name' => '__rs Länge', 'parent' => $betrag->id],
    ['op' => 'set_setting', 'node' => '@lang', 'attribute' => 'renderer', 'value' => 'compact'],
]]);
check('Wiese: Renderer compact, with_label am Feld, Datenelement mit eigenem Renderer', is_array($aufbau), is_wp_error($aufbau) ? $aufbau->get_error_message() : '');

$objektVon = static function (int $knoten) use ($settings): ?int {
    foreach ($settings->valuesOfNodes([$knoten])[$knoten] ?? [] as $zeile) {
        if ($zeile->relationId === null && $zeile->attribut === 'renderer' && $zeile->valueObjectId !== null) {
            return $zeile->valueObjectId;
        }
    }

    return null;
};
$objekteDer = static function (int $feld) use ($settings): array {
    $aus = [];

    foreach ($settings->valuesAtRelations([$feld]) as $zeile) {
        if ($zeile->relationId === $feld && $zeile->objectId !== null && $zeile->attribut === 'with_label') {
            $aus[] = $zeile->objectId;
        }
    }

    return $aus;
};

$lang  = is_array($aufbau) ? (int) ($aufbau['refs']['lang'] ?? 0) : 0;
$alt   = $objektVon($betrag->id);
$neuO  = $lang > 0 ? $objektVon($lang) : null;
check('das Datenelement hat ein eigenes Renderer-Objekt', $alt !== null && $neuO !== null && $alt !== $neuO, $alt . ' / ' . $neuO);
check('with_label steht im Objekt des alten Ziels', $objekteDer($laenge->id) === [$alt], implode(',', $objekteDer($laenge->id)));

$um  = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'retarget_field', 'node' => $masse->id, 'field' => $laenge->id, 'target' => $lang]]]);
$akt = is_array($um) ? (int) ($um['act'] ?? 0) : 0;
check('retarget_field ans Datenelement', $akt > 0, (string) wp_json_encode($um));
check('with_label wandert ins Renderer-Objekt des Datenelements', $objekteDer($laenge->id) === [$neuO], implode(',', $objekteDer($laenge->id)));

$apply->execute(['dry_run' => false, 'changes' => [['op' => 'undo_act', 'act' => $akt]]]);
check('Undo: with_label steht wieder im alten Objekt', $objekteDer($laenge->id) === [$alt], implode(',', $objekteDer($laenge->id)));

$apply->execute(['dry_run' => false, 'changes' => [['op' => 'retarget_field', 'node' => $masse->id, 'field' => $laenge->id, 'target' => $lang]]]);
check('retarget auf dasselbe Ziel holt das Liegengebliebene nach', $objekteDer($laenge->id) === [$neuO], implode(',', $objekteDer($laenge->id)));

echo "\n$ok ok, $bad failed\n";
exit($bad === 0 ? 0 : 1);
