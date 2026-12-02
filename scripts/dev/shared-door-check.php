<?php declare(strict_types=1);

/**
 * Die eine Tür des Aufrufs ([D-1644](../../docs/NewConcept/90-decision-log.md), S1): ein Knoten wird einmal gelesen, gleich welches
 * Modul fragt, und nach einem Schreiben — auf welchem Weg auch immer — liest niemand einen alten Stand.
 *
 *     php scripts/dev/shared-door-check.php
 *
 * Auflage Prüftor 02.12. (3): «Der Schreibzähler macht das Gemerkte ungültig; ein Test zeigt, dass im selben Aufruf nach dem
 * Schreiben nichts Veraltetes gelesen wird.» Und (1): kein Modul baut sich eine eigene Tür; gezählt je Datei, nur je gesenkt.
 */

define('WP_ADMIN', true);
define('WP_USE_THEMES', false);

require (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress') . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

wp_set_current_user(1);

use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Persistence\Query;

$failed = 0;

$say = static function (bool $ok, string $what) use (&$failed): void {
    printf("  %-4s %s\n", $ok ? 'ok' : 'FAIL', $what);

    if (! $ok) {
        ++$failed;
    }
};

echo "Eine Tür je Aufruf\n";

$say(ModelDoor::shared() === ModelDoor::shared(), 'shared() gibt immer dieselbe Tür');

$apply = wp_get_ability('taxmod/apply');
$model = (int) get_option('taxmod_branch_model_id', 0);
$text  = (new \Taxmod\WordPress\Persistence\WpdbNodeRepository())->byImplementations([\Taxmod\Core\Model\Type\TextType::class])[\Taxmod\Core\Model\Type\TextType::class]->id ?? 0;

if ($apply === null || $model === 0 || $text === 0) {
    $say(false, 'Gerüst fehlt (apply, Model, Text)');
} else {
    $geruest = $apply->execute(['changes' => [
        ['op' => 'create_node', 'ref' => 'k', 'name' => '__sd Knoten', 'parent' => $model],
        ['op' => 'add_field', 'ref' => 'f', 'node' => '@k', 'name' => '__sd Name', 'target' => $text, 'kind' => 'composition', 'multiplicity' => '0..1'],
        ['op' => 'create_record', 'ref' => 's', 'node' => '@k', 'values' => ['@f' => 'vorher']],
    ]]);

    if (is_wp_error($geruest)) {
        $say(false, 'Gerüst: ' . $geruest->get_error_message());
    } else {
        $knoten = (int) $geruest['refs']['k'];
        $feld   = (int) $geruest['refs']['f'];
        $satz   = (int) $geruest['refs']['s'];
        $door   = ModelDoor::shared();
        $lesungen = static fn (): int => array_sum(array_map(static fn (array $s): int => $s['reads'], array_filter(Query::streamed(), static fn (string $k): bool => str_contains($k, '#' . $knoten . ' '), ARRAY_FILTER_USE_KEY)));

        $vorher = $lesungen();
        $erste  = $door->table($knoten);
        $zweite = ModelDoor::shared()->table($knoten);
        $say($erste->first($satz, $feld) === 'vorher' && $zweite->first($satz, $feld) === 'vorher', 'table() zeigt den Satz mit seinem Wert');
        $say($lesungen() - $vorher === 1, 'zweimal gefragt, einmal gelesen (' . ($lesungen() - $vorher) . ')');

        update_option('__sd_nebenbei', (string) microtime(true), false);
        ModelDoor::shared()->table($knoten);
        $say($lesungen() - $vorher === 1, 'eine Option nebenbei geschrieben: die Tür liest nicht neu — nur ein Schreiben in eine Taxmod-Tabelle zählt');
        delete_option('__sd_nebenbei');

        $stand       = ModelDoor::writes();
        $geschrieben = wp_get_ability('taxmod/write-data')?->execute(['changes' => [['op' => 'set_values', 'record' => $satz, 'values' => [(string) $feld => 'nachher']]]]);
        $say(! is_wp_error($geschrieben) && ModelDoor::shared()->table($knoten)->first($satz, $feld) === 'nachher', 'nach einem Schreiben über eine andere Tür liest die geteilte den neuen Wert');
        $say(ModelDoor::writes() > $stand, 'ModelDoor::writes() zählt das Schreiben mit — Module vergleichen ihn statt eigener Zähler');

        $GLOBALS['wpdb']->query($GLOBALS['wpdb']->prepare('UPDATE ' . \Taxmod\WordPress\Persistence\Schema::table('relation_records') . " SET value_text = %s WHERE node_record_id = %d AND relation_id = %d", 'roh', $satz, $feld));
        $say(ModelDoor::shared()->table($knoten)->first($satz, $feld) === 'roh', 'auch nach einer Anweisung an allen Türen vorbei kein alter Stand');
        $say(ModelDoor::shared()->tableOf([$satz])->first($satz, $feld) === 'roh' && ModelDoor::shared()->tableOf([])->ids() === [], 'tableOf() liest nur die genannten Sätze, ohne Sätze nichts');
    }
}

echo "\nKein Modul baut sich eine eigene Tür (Auflage 1)\n";

// Gezählt je Datei: `new ModelDoor` und eigene Gateway-Klassen. Die Liste wird nur je gesenkt — leer ist das Ziel.
$erlaubt = [
    'wp_tax_api_jlcpcb/src/WordPress/ReorderPage.php'     => 1,
    'wp_tax_label/src/WordPress/LabelButton.php'          => 1,
    'wp_tax_label/src/WordPress/LabelRender.php'          => 1,
    'wp_tax_label/src/WordPress/LabelService.php'         => 1,
    'wp_tax_label/src/WordPress/PostagePrint.php'         => 1,
    'wp_tax_label/src/WordPress/RecordHome.php'           => 1,
    'wp_tax_log_sales/src/WordPress/ModelGateway.php'     => 2,
    'wp_tax_shipping/src/WordPress/Contacts.php'          => 2,
    'wp_tax_shipping/src/WordPress/Countries.php'         => 2,
    'wp_tax_shipping/src/WordPress/LetterPrices.php'      => 1,
    'wp_tax_shipping/src/WordPress/PackagingStore.php'    => 1,
    'wp_tax_shipping/src/WordPress/ParcelControls.php'    => 2,
    'wp_tax_shipping/src/WordPress/ShipmentStore.php'     => 1,
    'wp_tax_shipping/src/WordPress/ShippingPage.php'      => 1,
    'wp_tax_stock/src/WordPress/ModelGateway.php'         => 2,
];
$wurzel  = dirname(__DIR__, 3);
$gefunden = [];

foreach (glob($wurzel . '/wp_tax_*/src', GLOB_ONLYDIR) ?: [] as $src) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS)) as $datei) {
        if ($datei->getExtension() !== 'php') {
            continue;
        }

        $code = (string) file_get_contents($datei->getPathname());
        $zahl = preg_match_all('/new\s+\\\\?(?:Taxmod\\\\WordPress\\\\)?ModelDoor\b|\bclass\s+\w*ModelGateway\b/', $code);

        if ($zahl > 0) {
            $gefunden[substr($datei->getPathname(), strlen($wurzel) + 1)] = $zahl;
        }
    }
}

if (glob($wurzel . '/wp_tax_*', GLOB_ONLYDIR) === []) {
    $say(true, 'keine Module neben dem Modeller ausgecheckt — nichts zu zählen');
} else {
    $zuviel = array_filter($gefunden, static fn (int $zahl, string $datei): bool => $zahl > ($erlaubt[$datei] ?? 0), ARRAY_FILTER_USE_BOTH);
    $say($zuviel === [], 'keine Datei baut mehr eigene Türen als erlaubt' . ($zuviel === [] ? '' : ': ' . implode(', ', array_map(static fn (string $d, int $z): string => "$d ($z)", array_keys($zuviel), $zuviel))));
    $gesenkt = array_filter($erlaubt, static fn (int $zahl, string $datei): bool => ($gefunden[$datei] ?? 0) < $zahl, ARRAY_FILTER_USE_BOTH);
    $say($gesenkt === [], 'die Liste steht auf dem Stand — gesenkt werden muss: ' . ($gesenkt === [] ? 'nichts' : implode(', ', array_keys($gesenkt))));
}

printf("\n%s\n", $failed === 0 ? 'all green' : sprintf('%d FEHLER', $failed));

exit($failed === 0 ? 0 : 1);
