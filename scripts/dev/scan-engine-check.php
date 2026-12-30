<?php declare(strict_types=1);

/**
 * The scan engine against a real WordPress: a label code, an EAN, a Mouser DataMatrix and an LCSC QR find their record through
 * a field marked `scan`; the camera button stands only beside such fields; a search that gets a code naming one record opens it.
 *
 *     php scripts/dev/scan-engine-check.php [path/to/wordpress]
 *
 * ⚠️ *Stefan 2026-12-18: «Scan-Engine, die entscheidet, was für ein Barcode ist, und dann entsprechend sucht»; «erweiterbar auf
 * weitere Barcodes». The readers themselves are guarded in the core run (`ScanEngineTest`).*
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
// ⚠️ **No check writes into the owner's model** — the bracket rolls everything back at the end.
require __DIR__ . '/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\Core\Description\InputKind;
use Taxmod\Core\Description\ValueInput;
use Taxmod\Core\Scan\ScanReader;
use Taxmod\Core\Scan\ScanReading;
use Taxmod\WordPress\Draw\EdgeDrawer;
use Taxmod\WordPress\Printing\LabelKinds;
use Taxmod\WordPress\Printing\ScanLookup;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

global $wpdb;
$p = $wpdb->prefix . 'taxmod_';

// A text field with a value in a record of its own (not a part): its use site is marked scannable here, its value replaced.
$row = $wpdb->get_row("SELECT rr.node_record_id AS record, rr.relation_id AS relation, rel.to_node_id AS target
    FROM {$p}relation_records rr
    JOIN {$p}relations rel ON rel.id = rr.relation_id
    JOIN {$p}nodes n ON n.id = rel.to_node_id
    JOIN {$p}node_records nr ON nr.id = rr.node_record_id AND nr.relation_id = 0
    WHERE rr.value_text IS NOT NULL AND rr.value_text <> '' AND n.klasse = 'Taxmod\\\\Core\\\\Model\\\\Type\\\\TextType'
    ORDER BY rr.id LIMIT 1", ARRAY_A);
$pruefe(is_array($row), 'there is a text field with a value to scan');

if (! is_array($row)) {
    exit(1);
}

$satz  = (int) $row['record'];
$feld  = (int) $row['relation'];
$apply = wp_get_ability('taxmod/apply');
$ean   = '4006381333931';
$teil  = '__se-BC547BTA';
$an    = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_setting', 'node' => (int) $row['target'], 'field' => $feld, 'attribute' => 'scan', 'value' => 'text']]]);
$pruefe(! is_wp_error($an), 'the field is marked scannable at its use site' . (is_wp_error($an) ? ': ' . $an->get_error_message() : ''));

$wpdb->query($wpdb->prepare("UPDATE {$p}relation_records SET value_text = %s WHERE node_record_id = %d AND relation_id = %d", $ean, $satz, $feld));

$arten = static fn (array $kinds): array => $kinds + ['M' => '__se Material'];
add_filter(LabelKinds::FILTER, $arten);

$finde = static fn (string $code): array => ScanLookup::records(ScanLookup::read($code));

$pruefe(ScanLookup::read('M-' . $satz)->format === 'label' && $finde('M-' . $satz) === [$satz], 'a label code (M-…) names its record');
$pruefe(ScanLookup::read($ean)->format === 'gtin' && $finde($ean) === [$satz], 'an EAN finds the record holding it in a scannable field');

$wpdb->query($wpdb->prepare("UPDATE {$p}relation_records SET value_text = %s WHERE node_record_id = %d AND relation_id = %d", $teil, $satz, $feld));
$mouser = "[)>\x1E06\x1DK12345678\x1D1P{$teil}\x1DQ100\x1D4LCN\x1E\x04";
$pruefe(ScanLookup::read($mouser)->format === 'iso15434' && $finde($mouser) === [$satz], 'a Mouser DataMatrix (ISO 15434) finds the record by its manufacturer part');
$pruefe($finde(str_replace(["\x1E", "\x1D", "\x04"], ['|', '|', ''], $mouser)) === [$satz], 'the same from the camera, its separators as «|»');
$lcsc = '{pbn:PICK1,on:SO1,pc:C2040,pm:' . $teil . ',qty:10}';
$pruefe(ScanLookup::read($lcsc)->format === 'lcsc' && $finde($lcsc) === [$satz], 'an LCSC QR finds the record by its manufacturer part');
$pruefe($finde('__se-nothing') === [], 'a code no scannable field holds finds nothing');

// Abnahme L3.2 (22.12.): a part is lifted to the record that holds it through a composition, never along a field that only points
// at it — an order line choosing the material is no owner of it.
$kante = static fn (string $kind): int => (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}relations WHERE kind = %s ORDER BY id LIMIT 1", $kind));
$anderer = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}node_records WHERE id <> %d ORDER BY id LIMIT 1", $satz));
$zeigt   = static function (int $relation, int $from) use ($wpdb, $p, $satz): void {
    $wpdb->insert("{$p}relation_records", ['node_record_id' => $from, 'relation_id' => $relation, 'locale' => '', 'position' => 0, 'value_ref' => $satz, 'value_ref_kind' => 'record']);
};
$pruefe($kante('aggregation') > 0 && $kante('composition') > 0 && $anderer > 0, 'there are an aggregation, a composition and a second record');
$zeigt($kante('aggregation'), $anderer);
$pruefe($finde($lcsc) === [$satz], 'a record another one only points at (aggregation) stays the record found');
$zeigt($kante('composition'), $anderer);
$pruefe($finde($lcsc) === [$anderer], 'a part is lifted to the record that holds it through a composition');
$wpdb->query($wpdb->prepare("DELETE FROM {$p}relation_records WHERE value_ref = %d AND value_ref_kind = 'record' AND node_record_id = %d", $satz, $anderer));

$eigener = new class () implements ScanReader {
    public function read(string $raw): ?ScanReading
    {
        return str_starts_with($raw, '__SE:') ? new ScanReading('__se', identifiers: [substr($raw, 5)]) : null;
    }
};
$leser = static fn (array $readers): array => [...$readers, $eigener];
add_filter(ScanLookup::READERS_FILTER, $leser);
$pruefe(ScanLookup::read('__SE:' . $teil)->format === '__se' && $finde('__SE:' . $teil) === [$satz], 'a module adds a reader through the filter, and its reading is looked up the same way');
remove_filter(ScanLookup::READERS_FILTER, $leser);

$pruefe(ScanLookup::searchTarget('taxmod-anything', $mouser) === ScanLookup::home($satz), 'a search that gets a code naming one record opens that record');
$pruefe(ScanLookup::searchTarget('taxmod-anything', 'resistor 100') === null, 'typed words search as before');
$pruefe(ScanLookup::searchTarget('edit', $mouser) === null, 'only searches on Taxmod pages are taken');
remove_filter(LabelKinds::FILTER, $arten);

$mit   = EdgeDrawer::control(new ValueInput(InputKind::Line, '__se_with', '', scan: 'gtin'));
$ohne  = EdgeDrawer::control(new ValueInput(InputKind::Line, '__se_without', ''));
$pruefe(str_contains($mit, 'taxmod-scan-button') && str_contains($mit, 'data-taxmod-scan="gtin"'), 'a field marked scannable gets the camera button');
$pruefe(! str_contains($ohne, 'taxmod-scan-button'), 'a field without it gets none');

echo $fehler === 0 ? "\nall ok\n" : "\n{$fehler} failed\n";

exit($fehler === 0 ? 0 : 1);
