<?php declare(strict_types=1);

/**
 * The head of a record page: number and path, the fields `head_fields` names, the pictures — and, without pictures of its own,
 * those of the records it refers to.
 *
 *     php scripts/dev/record-head-check.php [path/to/wordpress]
 *
 * Stefan 2026-12-18: «der soll ja die wichtigsten Daten eines Objekts zeigen. Und das Bild.» — one head for every record page of
 * every module, which fields per kind of record by a setting; his choice on the card the same day: a record without pictures shows
 * those of what it refers to. Everything made here carries the prefix `__rh` and `lib/no-write.php` takes it back.
 *
 * ```mermaid
 * flowchart LR
 *   G["__rh Gruppe: head_fields = Farbe"] --> D["__rh Ding (darunter): Name, Farbe, Notiz, Bilder"]
 *   D --> K["Kopf: Nr · Pfad · Farbe · Bilder"]
 *   O["__rh Ding ohne Bild"] -->|"pictures: Ding"| K2["Kopf mit den Bildern des Dings"]
 * ```
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';
require __DIR__ . '/lib/beispiel.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\Core\Model\Type\MediaType;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;
use Taxmod\WordPress\Plugin;

$failed = 0;

function check(string $what, bool $ok, string $detail = ''): void
{
    global $failed;

    if (! $ok) {
        $failed++;
    }

    echo '  ' . ($ok ? 'ok  ' : 'FAIL') . ' ' . $what . ($detail === '' ? '' : ' — ' . $detail) . "\n";
}

$admin = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
wp_set_current_user((int) ($admin[0] ?? 1));

$text  = taxmodSaatKnoten(\Taxmod\Core\Model\Branch::DataTypes, 'Text');
$media = (new WpdbNodeRepository())->byImplementations([MediaType::class])[MediaType::class] ?? null;
check('the type node «Media» is there', $media !== null);

if ($media === null) {
    exit(1);
}

// Two real pictures, so WordPress answers an image for each.
require_once ABSPATH . 'wp-admin/includes/image.php';
$pictures = [];

foreach ([[400, 200], [200, 400]] as [$wide, $high]) {
    $file = wp_upload_bits('__rh-' . wp_generate_password(6, false) . '.png', null, (static function () use ($wide, $high): string {
        if (! function_exists('imagecreatetruecolor')) {
            return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        }

        ob_start();
        imagepng(imagecreatetruecolor($wide, $high));

        return (string) ob_get_clean();
    })());
    $id = (int) wp_insert_attachment(['post_mime_type' => 'image/png', 'post_title' => '__rh picture', 'post_status' => 'inherit'], $file['file']);
    wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $file['file']));
    $pictures[] = $id;
}

$refs = taxmodBeispiel([
    ['op' => 'create_node', 'ref' => 'group', 'name' => '__rh Gruppe', 'parent' => 402],
    ['op' => 'create_node', 'ref' => 'thing', 'name' => '__rh Ding', 'parent' => '@group'],
    ['op' => 'add_field', 'ref' => 'name', 'node' => '@group', 'target' => $text, 'name' => '__rh Name', 'kind' => 'aggregation'],
    ['op' => 'add_field', 'ref' => 'colour', 'node' => '@group', 'target' => $text, 'name' => '__rh Farbe', 'kind' => 'aggregation'],
    ['op' => 'add_field', 'ref' => 'note', 'node' => '@group', 'target' => $text, 'name' => '__rh Notiz', 'kind' => 'aggregation'],
    ['op' => 'add_field', 'ref' => 'images', 'node' => '@group', 'target' => $media->id, 'name' => '__rh Bilder', 'kind' => 'aggregation', 'multiplicity' => '0..*'],
    // Set at the group, read at the node below it: the nearest owner naming fields wins.
    ['op' => 'set_list', 'node' => '@group', 'attribute' => 'head_fields', 'members' => ['@colour']],
    // AR-2: the path reads the node's name in the shown language, not its internal name (Prüftor 18.12.: «Stock › Platzarten»).
    ['op' => 'set_label', 'node' => '@thing', 'role' => 'name', 'text' => '__rh Sache', 'locale' => 'fr_FR'],
    ['op' => 'create_record', 'ref' => 'one', 'node' => '@thing'],
    ['op' => 'set_values', 'record' => '@one', 'values' => ['@name' => '__rh Eins', '@colour' => '__rh blau', '@note' => '__rh geheim',
        '@images' => ['values' => array_map(static fn (int $id): string => 'media:' . $id, array_reverse($pictures))]]],
    ['op' => 'create_record', 'ref' => 'bare', 'node' => '@thing'],
    ['op' => 'set_values', 'record' => '@bare', 'values' => ['@name' => '__rh Ohne Bild']],
    // Stefan 28.12. (supplier logo): «Organisation» got «Bilder» as a relation of its own, with the role relation's element; another
    // picture field (a schematic, a sheet) of another element never stands in the head.
    ['op' => 'create_node', 'ref' => 'planpic', 'name' => '__rh Schaltplanbild', 'parent' => $media->id],
    ['op' => 'add_field', 'ref' => 'plan', 'node' => '@group', 'target' => '@planpic', 'name' => '__rh Schaltplan', 'kind' => 'aggregation', 'multiplicity' => '0..*'],
    ['op' => 'create_record', 'ref' => 'planonly', 'node' => '@thing'],
    ['op' => 'set_values', 'record' => '@planonly', 'values' => ['@name' => '__rh Nur Plan', '@plan' => ['values' => ['media:' . $pictures[1]]]]],
    ['op' => 'create_node', 'ref' => 'org', 'name' => '__rh Organisation', 'parent' => 402],
    ['op' => 'add_field', 'ref' => 'orgimages', 'node' => '@org', 'target' => $media->id, 'name' => '__rh Bilder', 'kind' => 'composition', 'multiplicity' => '0..*'],
    ['op' => 'create_record', 'ref' => 'firm', 'node' => '@org'],
    ['op' => 'set_values', 'record' => '@firm', 'values' => ['@orgimages' => ['values' => ['media:' . $pictures[0]]]]],
]);

// The head finds the pictures by the role «images», as every module names it. Point the role at this run's field for the run,
// whatever the database holds already (adopt() never overwrites a role set to another field), and put it back at the end.
$rolesBefore = get_option(\Taxmod\WordPress\Roles::OPTION, null);
$rolesRun    = is_array($rolesBefore) ? $rolesBefore : [];
$rolesRun['fields']['images'] = $refs['images'];
update_option(\Taxmod\WordPress\Roles::OPTION, $rolesRun, true);
$resetRoles = static fn () => (new ReflectionProperty(\Taxmod\WordPress\Roles::class, 'current'))->setValue(null, null);
$resetRoles();

// The checks below are about the head's own strip — what it draws without WP Usefull Blocks; the gallery has its own check further down.
global $wp_filter;
$galleryBefore = isset($wp_filter[\Taxmod\WordPress\Admin\NodesScreen::HEAD_GALLERY_FILTER]) ? clone $wp_filter[\Taxmod\WordPress\Admin\NodesScreen::HEAD_GALLERY_FILTER] : null;
remove_all_filters(\Taxmod\WordPress\Admin\NodesScreen::HEAD_GALLERY_FILTER);

$_GET['taxmod_locale'] = 'fr_FR'; // a language other than the neutral one, where the node's own name would show
$head = (string) apply_filters(Plugin::RECORD_HEAD_FILTER, '', $refs['one'], []);

check('the head stands in its box, text left, pictures right', str_contains($head, 'class="taxmod-record-head"')
    && strpos($head, 'class="taxmod-record-head-text"') < strpos($head, 'class="taxmod-record-head-images"'));
echo strip_tags($head),"\n";
check('it names the record\'s number and path, each node by its label in the shown language', str_contains($head, '#' . $refs['one']) === false && preg_match('~' . (string) $refs['one'] . ' · [^<]*__rh Gruppe › __rh Sache~u', $head) === 1, strip_tags($head));
check('it shows the field `head_fields` names at the group above', str_contains($head, '__rh Farbe: <strong>__rh blau</strong>'));
check('it leaves out the fields not named', ! str_contains($head, '__rh geheim'));
check('it shows every picture in the stored order, size «medium», each a link to the picture', substr_count($head, 'class="taxmod-record-head-image"') === 2
    && strpos($head, (string) wp_get_attachment_url($pictures[1])) < strpos($head, (string) wp_get_attachment_url($pictures[0]))
    && str_contains($head, basename((string) (wp_get_attachment_image_src($pictures[0], 'medium')[0] ?? '#'))));

$bare = (string) apply_filters(Plugin::RECORD_HEAD_FILTER, '', $refs['bare'], []);
check('a record without pictures has no picture box', $bare !== '' && ! str_contains($bare, 'taxmod-record-head-images'));

$firmHead = (string) apply_filters(Plugin::RECORD_HEAD_FILTER, '', $refs['firm'], []);
check('an Organisation with its own «Bilder» (same element as the role) shows its logo', substr_count($firmHead, 'class="taxmod-record-head-image"') === 1
    && str_contains($firmHead, (string) wp_get_attachment_url($pictures[0])), strip_tags($firmHead));
$planHead = (string) apply_filters(Plugin::RECORD_HEAD_FILTER, '', $refs['planonly'], []);
check('a material without «Bilder» but with another picture field shows no picture', $planHead !== '' && ! str_contains($planHead, 'taxmod-record-head-images'));

$standIn = (string) apply_filters(Plugin::RECORD_HEAD_FILTER, '', $refs['bare'], ['pictures' => [$refs['one']], 'facts' => [['__rh Menge', '<em>3</em>']]]);
check('without pictures of its own it shows those of what it refers to', substr_count($standIn, 'class="taxmod-record-head-image"') === 2);
check('a module\'s facts stand beside the fields, their value as given', str_contains($standIn, '__rh Menge: <strong><em>3</em></strong>'));

// R9 2.0 (Earth 26.12.): a fact the module computes for a head field (third entry: its relation id) stands in its place, once —
// a finished order said «Status: In Bau» from the stored step while the page said «Fertig».
$taken = (string) apply_filters(Plugin::RECORD_HEAD_FILTER, '', $refs['one'], ['facts' => [['__rh Farbe', '__rh rot', (int) $refs['colour']]]]);
check('a fact naming a head field replaces it: once, with the module\'s value', substr_count($taken, '__rh Farbe:') === 1 && str_contains($taken, '__rh Farbe: <strong>__rh rot</strong>') && ! str_contains($taken, '__rh blau'), strip_tags($taken));

$node = (string) apply_filters(Plugin::RECORD_HEAD_FILTER, '', 0, ['line' => 'Nr. 7 · __rh Liste', 'facts' => [['__rh Werte', '4']]]);
check('a node page gets the head from its line and facts alone', str_contains($node, 'Nr. 7 · __rh Liste') && str_contains($node, '__rh Werte: <strong>4</strong>') && ! str_contains($node, 'taxmod-record-head-images'));

$page = Screen::record('__rh', ['kind' => '__rh Ding', 'name' => '__rh Eins', 'back' => '', 'head' => ['record' => $refs['one']], 'summary' => '<p id="__rh-summary"></p>', 'details' => '']);
check('the record page draws the head above its summary and bar', strpos($page, 'class="taxmod-record-head"') !== false
    && strpos($page, 'class="taxmod-record-head"') < strpos($page, 'id="__rh-summary"'));

// Stefan 2026-12-31: where WP Usefull Blocks answers, its gallery draws the pictures — the same ones, in the same order, opening in a
// new tab; an answer left empty (plugin missing or too old) keeps the strip.
$asked = [];
add_filter(\Taxmod\WordPress\Admin\NodesScreen::HEAD_GALLERY_FILTER, static function (string $html, array $ids, array $options) use (&$asked): string {
    $asked = [$ids, $options];

    return '<div class="__rh-gallery">' . count($ids) . '</div>';
}, 10, 3);
$withGallery = (string) apply_filters(Plugin::RECORD_HEAD_FILTER, '', $refs['one'], []);
check('with WP Usefull Blocks the head shows its gallery in place of the strip, text left', str_contains($withGallery, '<div class="taxmod-record-head-images taxmod-record-head-gallery"><div class="__rh-gallery">2</div></div>')
    && ! str_contains($withGallery, 'class="taxmod-record-head-image"')
    && strpos($withGallery, 'class="taxmod-record-head-text"') < strpos($withGallery, '__rh-gallery'), strip_tags($withGallery));
check('the gallery gets the pictures in the stored order, a click opening the picture in a new tab, «Bild öffnen» on',
    ($asked[0] ?? []) === array_reverse($pictures) && ($asked[1]['link_target'] ?? '') === '_blank' && ($asked[1]['link_to'] ?? '') === 'media' && ! empty($asked[1]['open_button']));
remove_all_filters(\Taxmod\WordPress\Admin\NodesScreen::HEAD_GALLERY_FILTER);
add_filter(\Taxmod\WordPress\Admin\NodesScreen::HEAD_GALLERY_FILTER, static fn (string $html): string => $html, 10, 1);
$emptyAnswer = (string) apply_filters(Plugin::RECORD_HEAD_FILTER, '', $refs['one'], []);
check('an empty answer (plugin too old) keeps the strip', substr_count($emptyAnswer, 'class="taxmod-record-head-image"') === 2 && ! str_contains($emptyAnswer, 'taxmod-record-head-gallery'));
remove_all_filters(\Taxmod\WordPress\Admin\NodesScreen::HEAD_GALLERY_FILTER);

if ($galleryBefore !== null) {
    $wp_filter[\Taxmod\WordPress\Admin\NodesScreen::HEAD_GALLERY_FILTER] = $galleryBefore;
}

array_map(static fn (int $id) => wp_delete_attachment($id, true), $pictures);
$rolesBefore === null ? delete_option(\Taxmod\WordPress\Roles::OPTION) : update_option(\Taxmod\WordPress\Roles::OPTION, $rolesBefore, true);
$resetRoles();

echo $failed === 0 ? "\nalles in Ordnung.\n" : "\n{$failed} Befund(e).\n";

exit($failed > 0 ? 1 : 0);
