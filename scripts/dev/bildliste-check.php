<?php declare(strict_types=1);

/**
 * One picture list, the first picture is the title picture: the old field merges in front, the list offers the star.
 *
 *     php scripts/dev/bildliste-check.php [path/to/wordpress]
 *
 * ⚠️ **[D-1205](../../docs/NewConcept/90-decision-log.md), his word:** *«verschieben der bilder muss dann mögich sein»*. *A sandbox
 * `__bl`: (1) merge_field with first puts the title picture at place 1, the pictures move back, a picture in both fields stands once;
 * (2) without first it is still refused; (3) the edit list of a media field carries the mark the star hangs on, and the script has
 * the star; (4) the record table shows the first picture before the count.*
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';

// ⚠️ **No check writes into the owner's model** — the bracket rolls everything back at the end.
require __DIR__ . '/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\Core\Model\Type\MediaType;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;

wp_set_current_user(1);

if (! function_exists('wp_get_ability')) {
    echo "  SKIP this WordPress has no Abilities API\n";
    exit(0);
}

$apply = wp_get_ability('taxmod/apply');
$media = (new WpdbNodeRepository())->byImplementations([MediaType::class])[MediaType::class] ?? null;
$model = (int) get_option('taxmod_branch_model_id', 0);

if ($apply === null || $media === null || $model === 0) {
    echo "  FAIL scaffold missing (apply, Media, Model)\n";
    exit(1);
}

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

$geruest = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'n', 'name' => '__bl Ding', 'parent' => $model],
    ['op' => 'add_field', 'ref' => 't', 'node' => '@n', 'target' => $media->id, 'name' => '__bl Titelbild', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'b', 'node' => '@n', 'target' => $media->id, 'name' => '__bl Bilder', 'multiplicity' => '0..*'],
    ['op' => 'create_record', 'ref' => 'r', 'node' => '@n'],
    ['op' => 'set_values', 'record' => '@r', 'values' => ['@t' => 'media:3', '@b' => ['values' => ['media:1', 'media:2', 'media:3']]]],
    ['op' => 'create_record', 'ref' => 's', 'node' => '@n'],
    ['op' => 'set_values', 'record' => '@s', 'values' => ['@t' => 'media:7']],
]]);

if (! is_array($geruest)) {
    printf("  FAIL the sandbox is not built — %s\n", is_wp_error($geruest) ? $geruest->get_error_message() : '?');
    exit(1);
}

global $wpdb;

$ref   = $geruest['refs'];
$liste = static function (int $satz, int $kante) use ($wpdb): array {
    return array_map('strval', $wpdb->get_col($wpdb->prepare(
        "SELECT value_text FROM {$wpdb->prefix}taxmod_relation_records WHERE node_record_id = %d AND relation_id = %d ORDER BY position, id",
        $satz,
        $kante
    )));
};

$trocken = $apply->execute(['dry_run' => true, 'changes' => [['op' => 'merge_field', 'node' => $ref['n'], 'field' => $ref['t'], 'into' => $ref['b'], 'first' => true]]]);
$pruefe(is_array($trocken) && ($trocken['dry_run'][0] ?? null) === ['op' => 'merge_field', 'records' => 2, 'both' => 1, 'duplicates' => 1], 'the dry run counts records, records in both fields and doubled pictures — ' . wp_json_encode($trocken));
$pruefe($liste((int) $ref['r'], (int) $ref['t']) === ['media:3'], 'the dry run wrote nothing');
// ⚠️ Changed visibly (PR-9, Prüftor 21.11. 11:37 «dry_run für alle Ops … für einen grossen Umzug Pflicht»): a dry run of any other op
// was refused; now the whole list runs and is rolled back — the answer says whether it fits and where it would be refused.
$knotenName = static fn (): string => (string) (new \Taxmod\WordPress\Persistence\WpdbNodeRepository())->find((int) $ref['n'])?->name;
$nameVorher = $knotenName();
// D-1561: no module hears a dry run, and its act journals nothing once rolled back.
$gehoert = 0;
\Taxmod\Core\Event\SharedListeners::provider()->listen(\Taxmod\Core\Event\ModelChanged::class, static function () use (&$gehoert): void {
    ++$gehoert;
});
$journal    = static fn (): int => (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . \Taxmod\WordPress\Persistence\Schema::table('changelog'));
$journalVor = $journal();
$probe      = $apply->execute(['dry_run' => true, 'changes' => [['op' => 'rename_node', 'node' => $ref['n'], 'name' => '__probe x'], ['op' => 'create_node', 'ref' => 'neu', 'name' => '__probe neu', 'parent' => $ref['n']]]]);
$pruefe(is_array($probe) && ($probe['fits'] ?? null) === true && ($probe['written'] ?? null) === false && count($probe['applied'] ?? []) === 2 && isset($probe['refs']['neu']) && ($probe['not_asked'] ?? null) === ['module vetoes'], 'a dry run of other ops runs the whole list and says it fits — ' . wp_json_encode($probe));
$pruefe($knotenName() === $nameVorher && (new \Taxmod\WordPress\Persistence\WpdbNodeRepository())->find((int) ($probe['refs']['neu'] ?? 0)) === null, '… and wrote nothing');
$pruefe($gehoert === 0, 'no module heard the dry run (' . $gehoert . ')');
$pruefe($journal() === $journalVor, 'the dry run left no row in the journal (' . $journalVor . ' → ' . $journal() . ')');
$pruefe(! array_key_exists('backup', is_array($probe) ? $probe : []) || $probe['backup'] === null, 'the dry run names and makes no backup');
$abgelehnt = $apply->execute(['dry_run' => true, 'changes' => [['op' => 'rename_node', 'node' => $ref['n'], 'name' => '__probe y'], ['op' => 'rename_node', 'node' => '999999999', 'name' => 'z']]]);
$pruefe(is_array($abgelehnt) && ($abgelehnt['fits'] ?? null) === false && str_contains((string) ($abgelehnt['refused'] ?? ''), 'Change 1'), 'a dry run that would be refused names the change — ' . wp_json_encode($abgelehnt));

$ohne = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'merge_field', 'node' => $ref['n'], 'field' => $ref['t'], 'into' => $ref['b']]]]);
$pruefe(is_wp_error($ohne), 'without first a record holding both fields is still refused (D-941)');

$mit = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'merge_field', 'node' => $ref['n'], 'field' => $ref['t'], 'into' => $ref['b'], 'first' => true]]]);
$pruefe(is_array($mit), 'merge_field with first goes through — ' . (is_wp_error($mit) ? $mit->get_error_message() : 'ok'));
$pruefe($liste((int) $ref['r'], (int) $ref['b']) === ['media:3', 'media:1', 'media:2'], 'the title picture is place 1, the others move back, the one in both stands once');
$pruefe($liste((int) $ref['s'], (int) $ref['b']) === ['media:7'], 'a record with only a title picture gets a list of one');
$pruefe($liste((int) $ref['r'], (int) $ref['t']) === [], 'the old field holds nothing any more');

// ⚠️ *Seit 6c (D-1424) beschreibt der Kern Bildmarke und erstes Bild (`pictures` an der Beschreibung), der Rand-Zeichner zeichnet sie; die
// Prüfung liest deshalb den Rand-Zeichner statt `Rendering.php` (PR-9, benannt).*
$rendering = (string) file_get_contents(__DIR__ . '/../../src/WordPress/Draw/EdgeDrawer.php');
$skript    = (string) file_get_contents(__DIR__ . '/../../assets/admin.js');
$pruefe(str_contains($rendering, "(\$k->pictures ? ' data-taxmod-pictures=\"1\"' : '')"), 'the edit list of a media field carries the picture mark');
$pruefe(preg_match("/function titelSterne\(/", $skript) === 1 && str_contains($skript, "'top'"), 'the script hangs a star on every row of a picture list, it moves the row to place 1');
$pruefe(preg_match('/taxmod-media-count">\'\s*\.\s*\(\$l->pictures === \[\] \? \'\' : self::mediaLink\(\$l->pictures\[0\]\)/', $rendering) === 1, 'the record table shows the first picture before the count');

exit($fehler === 0 ? 0 : 1);
