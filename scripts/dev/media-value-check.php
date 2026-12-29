<?php declare(strict_types=1);

/**
 * A media field keeps a link as sent (percent octets and all) and stores a bare library id as `media:<id>`.
 *
 *     php scripts/dev/media-value-check.php [path/to/wordpress]
 *
 * ⚠️ *Found 15.12.2026: a source link sent as `…/ISA%20Ram%20Board%20v1.pdf` was stored as `…/ISARamBoardv1.pdf` without a word under
 * `altered` (record 136464, acts 857732/857735) — `sanitize_text_field` drops every `%xx`. And «Bilder» took `["12042","12041"]`
 * without `media:` (revision 136413), drawn as dead links. A sandbox `__mv`: a single and a multi-valued media field and a text field,
 * written by `taxmod/apply`, read back from the table.*
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';

// ⚠️ **No check writes into the owner's model** — the bracket rolls everything back at the end.
require __DIR__ . '/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\Core\Model\Type\MediaType;
use Taxmod\Core\Model\Type\TextType;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;

wp_set_current_user(1);

if (! function_exists('wp_get_ability')) {
    echo "  SKIP this WordPress has no Abilities API\n";
    exit(0);
}

$apply = wp_get_ability('taxmod/apply');
$types = (new WpdbNodeRepository())->byImplementations([MediaType::class, TextType::class]);
$media = $types[MediaType::class] ?? null;
$text  = $types[TextType::class] ?? null;
$model = (int) get_option('taxmod_branch_model_id', 0);

if ($apply === null || $media === null || $text === null || $model === 0) {
    echo "  FAIL scaffold missing (apply, Media, Text, Model)\n";
    exit(1);
}

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

$link    = 'https://github.com/sfambach/isa8_ram/blob/main/ISA%20Ram%20Board%20v1.pdf';
$geruest = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'n', 'name' => '__mv Quelle', 'parent' => $model],
    ['op' => 'add_field', 'ref' => 'w', 'node' => '@n', 'target' => $media->id, 'name' => '__mv Webseite', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'b', 'node' => '@n', 'target' => $media->id, 'name' => '__mv Bilder', 'multiplicity' => '0..*'],
    ['op' => 'add_field', 'ref' => 't', 'node' => '@n', 'target' => $text->id, 'name' => '__mv Text', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'tt', 'node' => '@n', 'target' => $text->id, 'name' => '__mv Texte', 'multiplicity' => '0..*'],
    ['op' => 'create_record', 'ref' => 'r', 'node' => '@n'],
]]);

if (! is_array($geruest)) {
    printf("  FAIL the sandbox is not built — %s\n", is_wp_error($geruest) ? $geruest->get_error_message() : '?');
    exit(1);
}

global $wpdb;

$ref   = $geruest['refs'];
$liste = static function (int $kante) use ($wpdb, $ref): array {
    return array_map('strval', $wpdb->get_col($wpdb->prepare(
        "SELECT value_text FROM {$wpdb->prefix}taxmod_relation_records WHERE node_record_id = %d AND relation_id = %d ORDER BY position, id",
        (int) $ref['r'],
        $kante
    )));
};

$probe = $apply->execute(['dry_run' => true, 'changes' => [['op' => 'set_values', 'record' => $ref['r'], 'values' => [$ref['w'] => $link, $ref['t'] => 'Rabatt 5%ab, ' . $link]]]]);
$pruefe(is_array($probe) && ($probe['fits'] ?? null) === true && ! isset($probe['altered']), 'the dry run fits and alters nothing — ' . wp_json_encode($probe));

$echt = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_values', 'record' => $ref['r'], 'values' => [$ref['w'] => $link, $ref['t'] => 'Rabatt 5%ab, ' . $link]]]]);
$pruefe(is_array($echt) && ! isset($echt['altered']), 'the real run alters nothing — ' . wp_json_encode($echt));
$pruefe($liste((int) $ref['w']) === [$link], 'the media link keeps its %20 — ' . wp_json_encode($liste((int) $ref['w'])));
$pruefe($liste((int) $ref['t']) === ['Rabatt 5%ab, ' . $link], 'a text keeps its octets too — ' . wp_json_encode($liste((int) $ref['t'])));

$leer = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_values', 'record' => $ref['r'], 'values' => [$ref['w'] => 'https://example.org/a b.pdf', $ref['t'] => "<b>fett</b>\tx"]]]]);
$pruefe(is_array($leer) && $liste((int) $ref['w']) === ['https://example.org/a b.pdf'], 'a real space stays as before');
$pruefe($liste((int) $ref['t']) === ['fett x'], 'tags and tabs still go — ' . wp_json_encode($liste((int) $ref['t'])));

// Stage 2.0 item B16: a field of several texts names the one the store took otherwise, by its place.
$viele = $apply->execute(['dry_run' => true, 'changes' => [['op' => 'set_values', 'record' => $ref['r'], 'values' => [$ref['tt'] => ['values' => ['gut', '<b>fett</b> y']]]]]]);
$pruefe(is_array($viele) && array_map(static fn (array $a): int => (int) ($a['index'] ?? -1), (array) ($viele['altered'] ?? [])) === [1], 'a list of texts names the altered one by its place — ' . wp_json_encode($viele['altered'] ?? null));
$zahlen = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_values', 'record' => $ref['r'], 'values' => [$ref['b'] => ['values' => ['12042', '12041', 'media:7']], $ref['w'] => '12040']]]]);
$pruefe(is_array($zahlen), 'bare numbers go through — ' . (is_wp_error($zahlen) ? $zahlen->get_error_message() : 'ok'));
$pruefe($liste((int) $ref['b']) === ['media:12042', 'media:12041', 'media:7'], 'a list of bare numbers is stored as media:<id> — ' . wp_json_encode($liste((int) $ref['b'])));
$pruefe($liste((int) $ref['w']) === ['media:12040'], 'a single bare number too — ' . wp_json_encode($liste((int) $ref['w'])));
// Stage 2.0 item B16: the multi-valued field is named too, each bare number by its place (media:7 stood as sent).
$benannt = array_map(static fn (array $a): string => $a['field'] . ':' . ($a['index'] ?? '-'), $zahlen['altered'] ?? []);
sort($benannt);
$erwartet = [$ref['b'] . ':0', $ref['b'] . ':1', $ref['w'] . ':-'];
sort($erwartet);
$pruefe(is_array($zahlen) && $benannt === $erwartet, 'the single field and each bare number of the list are named under altered — ' . wp_json_encode($zahlen['altered'] ?? null));

exit($fehler === 0 ? 0 : 1);
