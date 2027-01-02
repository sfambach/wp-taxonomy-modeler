<?php declare(strict_types=1);
/**
 * Ein Rechenfeld bildet Text gegen die echte Datenbank ([D-1641](../../docs/NewConcept/90-decision-log.md)): Textschritte an einem
 * Feld (Vorlage + Zuordnung) zeigen beim Lesen und Bearbeiten den gebildeten Text, gesperrt; gespeichert wird er nie, auch nicht nach
 * einem Speichern des Satzes; ein Teil (Einheitenwert) gibt seine Zahl; das Bilden kostet eine feste Zahl von Abfragen (`CD-7`).
 *
 *     php scripts/dev/text-step-check.php [path/to/wordpress]
 *
 * ```mermaid
 * flowchart LR
 *   P["Pole 2 · Stellungen 2"] --> S["Schritte: «P», «T», 2P2T=DPDT"]
 *   S --> Z["gezeichnet: DPDT, gesperrt"]
 *   Z --> N["in der Datenbank: nichts"]
 * ```
 *
 * @see docs/NewConcept/90-decision-log.md D-1641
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
use Taxmod\Core\Model\TypedValue;
use Taxmod\WordPress\ModelDoor;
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

$neuesPlugin = static function (): \Taxmod\WordPress\Plugin {
    $plugin = (new ReflectionClass(\Taxmod\WordPress\Plugin::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty($plugin, 'file'))->setValue($plugin, dirname(__DIR__, 2) . '/wp-taxonomy-modeler.php');

    return $plugin;
};

$plugin    = $neuesPlugin();
$framework = (new ReflectionMethod($plugin, 'frameworkNodes'))->invoke($plugin);
$screen    = $plugin->screen();
$editor    = $plugin->editor();
$daten     = $screen->entries();
$typen     = (new ReflectionMethod($plugin, 'typeNodes'))->invoke($plugin);
$records   = new WpdbRecordRepository();

$zeilenIn = static function (int $satz, int $feld) use ($records): int {
    return count(array_filter($records->valuesOf($satz), static fn ($zeile): bool => $zeile->relationId === $feld));
};

$ganz = $typen->nodeId(SimpleType::Int);
$text = $typen->nodeId(SimpleType::Text);
check('Ganzzahl und Text sind gesät', $ganz !== null && $text !== null);

if ($ganz === null || $text === null) {
    echo "\n$ok ok, $bad failed\n";
    exit(1);
}

echo "Wiese\n";

$model      = $framework->rootOf(Branch::Model);
$knoten     = $editor->createNode('__ts Schalter', $model->id);
$pole       = $editor->addField($knoten->id, $ganz, '__ts Pole');
$stellungen = $editor->addField($knoten->id, $ganz, '__ts Stellungen');
$kurzform   = $editor->addField($knoten->id, $text, '__ts Kurzform');

$saetze = [];

foreach ([[2, 2], [1, 2], [2, 3], [1, null]] as [$p, $s]) {
    $id = $daten->create($knoten->id)->id;
    $daten->put($id, $pole->id, TypedValue::ofInt($p));

    if ($s !== null) {
        $daten->put($id, $stellungen->id, TypedValue::ofInt($s));
    }

    $saetze[] = $id;
}

$gezeichnet = static function (int $satz, bool $bearbeiten = false) use (&$neuesPlugin): string {
    $screen = $neuesPlugin()->screen();

    return $bearbeiten ? $screen->recordEditor($satz, admin_url('admin.php?page=taxmod')) : $screen->recordForReaders($satz, 0, '');
};

global $wpdb;
$vorher = $wpdb->num_queries;
$gezeichnet($saetze[0]);
$ohneSchritte = $wpdb->num_queries - $vorher;

echo "Schritte setzen\n";

check('die Textschritte stehen an der Kante', $screen->setAddons($text, [
    ['name' => 'compose_text', 'fields' => ['field' => (string) $pole->id, 'text' => 'P']],
    ['name' => 'compose_text', 'fields' => ['field' => (string) $stellungen->id, 'text' => 'T']],
    ['name' => 'compose_text', 'fields' => ['mapping' => '1P1T=SPST; 1P2T=SPDT; 2P1T=DPST; 2P2T=DPDT']],
], $kurzform->id));

echo "Gezeichnet\n";

$vorher = $wpdb->num_queries;
$html   = $gezeichnet($saetze[0]);
$mitSchritten = $wpdb->num_queries - $vorher;

check('2 Pole, 2 Stellungen: DPDT', str_contains($html, 'DPDT'), substr(strip_tags($html), 0, 300));
check('1 Pol, 2 Stellungen: SPDT', str_contains($gezeichnet($saetze[1]), 'SPDT'));
check('was die Zuordnung nicht nennt, bleibt wie gebildet: 2P3T', str_contains($gezeichnet($saetze[2]), '2P3T'));
$halb = $gezeichnet($saetze[3]);
check('ohne Stellungen: kein halber Text', ! str_contains($halb, '1P') && ! str_contains($halb, 'SP'));

$maske = $gezeichnet($saetze[0], true);
check('in der Maske steht DPDT', str_contains($maske, 'DPDT'));
// *Gesperrt wie jedes gerechnete Feld: im abgeschalteten Fieldset, das der Browser nicht mitschickt.*
check('in der Maske ist die Kurzform nicht eingebbar', (bool) preg_match('/<fieldset disabled[^>]*>\\s*<input[^>]*name="[^"]*\\[' . $kurzform->id . '\\]"[^>]*value="DPDT"/', $maske));

// ⚠️ *Prüftor-Auflage `CD-7`: das Bilden fragt nicht je Feld oder je Satz nach — höchstens die Schritte der Kanten und die Teile.*
check('feste Abfragezahl: höchstens 2 mehr als ohne Schritte', $mitSchritten - $ohneSchritte <= 2, "$ohneSchritte → $mitSchritten");

echo "Nie gespeichert\n";

check('nach dem Zeichnen steht nichts in der Datenbank', $zeilenIn($saetze[0], $kurzform->id) === 0);

$door    = new ModelDoor();
$antwort = $door->write([['op' => 'set_values', 'record' => (string) $saetze[0], 'values' => [(string) $stellungen->id => '3']]]);
check('ein Speichern des Satzes geht durch', (int) ($antwort['act'] ?? 0) > 0, wp_json_encode($antwort));
check('auch danach steht nichts in der Datenbank', $zeilenIn($saetze[0], $kurzform->id) === 0);
check('und gezeichnet folgt der Text sofort: 2P3T', str_contains($gezeichnet($saetze[0]), '2P3T'));

echo "Ein Teil gibt seine Zahl (Einheitenwert)\n";

// ⚠️ *Am Schalter sind «Pole» und «Stellungen» Datenelemente unter «Anzahl» — Teile mit eigenem Satz (D-1640, D-1553).*
[$wertFeld] = (new ReflectionMethod($door, 'unitValueFields'))->invoke($door);
$gebaut = wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'a', 'name' => '__ts Anzahl', 'parent' => \Taxmod\WordPress\Persistence\UnitScaffold::unitValueId(), 'class' => 'UnitValue'],
    ['op' => 'create_node', 'ref' => 'k', 'name' => '__ts Teilschalter', 'parent' => $model->id],
    ['op' => 'add_field', 'ref' => 'p', 'node' => '@k', 'target' => '@a', 'name' => '__ts Pole', 'kind' => 'composition'],
    ['op' => 'add_field', 'ref' => 's', 'node' => '@k', 'target' => '@a', 'name' => '__ts Stellungen', 'kind' => 'composition'],
    ['op' => 'add_field', 'ref' => 'f', 'node' => '@k', 'target' => $text, 'name' => '__ts Kurzform'],
    ['op' => 'create_record', 'ref' => 'r', 'node' => '@k'],
]]);
check('das Teil-Modell steht', is_array($gebaut), is_wp_error($gebaut) ? $gebaut->get_error_message() : '');
$ref = is_array($gebaut) ? $gebaut['refs'] : [];
$door->write([['op' => 'set_values', 'record' => (string) ($ref['r'] ?? 0), 'values' => [
    (string) ($ref['p'] ?? 0) => ['neu' => [(string) $wertFeld => '1']],
    (string) ($ref['s'] ?? 0) => ['neu' => [(string) $wertFeld => '2']],
]]]);
$screen->setAddons($text, [
    ['name' => 'compose_text', 'fields' => ['field' => (string) ($ref['p'] ?? 0), 'text' => 'P']],
    ['name' => 'compose_text', 'fields' => ['field' => (string) ($ref['s'] ?? 0), 'text' => 'T']],
    ['name' => 'compose_text', 'fields' => ['mapping' => '1P1T=SPST; 1P2T=SPDT; 2P1T=DPST; 2P2T=DPDT']],
], (int) ($ref['f'] ?? 0));
check('1 Pol, 2 Stellungen als Teile: SPDT', str_contains($gezeichnet((int) ($ref['r'] ?? 0)), 'SPDT'));
check('auch hier nichts gespeichert', $zeilenIn((int) ($ref['r'] ?? 0), (int) ($ref['f'] ?? 0)) === 0);

echo "\n$ok ok, $bad failed\n";
exit($bad === 0 ? 0 : 1);
