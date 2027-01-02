<?php declare(strict_types=1);

/**
 * Picture upload with its texts filled in, and the QR code in the record head that leads to it on the phone.
 *
 *     php scripts/dev/picture-upload-check.php [path/to/wordpress]
 *
 * Stefan 2026-12-28: «abhängig vom Material … die anderen Felder schon mal vorausfüllen»; the QR code «wäre dann was für den
 * Seitenkopf». What the browser does (mask, media library, phone page) is shown by scripts/dev/picture-upload-check.js; this run
 * guards the server's half: the texts an upload carries are stored, an upload without them is left alone, the picture is hung onto
 * the record (title picture first), the head shows the code only where a picture list is, and the scanner reads the code's link.
 * Everything made here carries the prefix `__pu` and `lib/no-write.php` takes it back.
 *
 * ```mermaid
 * flowchart LR
 *   T["texts + nonce in the request"] --> A["add_attachment"] --> S["title · alt · caption · description stored"]
 *   R["__pu Ding with Bilder"] --> H["head: QR → ?page=taxmod-picture&taxmod_open_record=…"]
 *   H --> E["ScanEngine reads the link → the record"]
 *   U["hang(first)"] --> L["media:<id> first in Bilder"]
 * ```
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';
require __DIR__ . '/lib/beispiel.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\Core\Model\Type\MediaType;
use Taxmod\WordPress\Media\PictureUpload;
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

$refs = taxmodBeispiel([
    ['op' => 'create_node', 'ref' => 'thing', 'name' => '__pu Ding', 'parent' => 402],
    ['op' => 'create_node', 'ref' => 'plain', 'name' => '__pu Ohne Bilder', 'parent' => 402],
    ['op' => 'add_field', 'ref' => 'name', 'node' => '@thing', 'target' => $text, 'name' => '__pu Name', 'kind' => 'aggregation'],
    ['op' => 'add_field', 'ref' => 'images', 'node' => '@thing', 'target' => $media->id, 'name' => '__pu Bilder', 'kind' => 'aggregation', 'multiplicity' => '0..*'],
    ['op' => 'add_field', 'ref' => 'plainName', 'node' => '@plain', 'target' => $text, 'name' => '__pu Name 2', 'kind' => 'aggregation'],
    ['op' => 'create_record', 'ref' => 'one', 'node' => '@thing'],
    ['op' => 'set_values', 'record' => '@one', 'values' => ['@name' => '__pu Platine V2.0']],
    ['op' => 'create_record', 'ref' => 'two', 'node' => '@thing'],
    ['op' => 'set_values', 'record' => '@two', 'values' => ['@name' => '__pu Leerplatine V2.0']],
    ['op' => 'create_record', 'ref' => 'three', 'node' => '@thing'],
    ['op' => 'set_values', 'record' => '@three', 'values' => ['@name' => '__pu Fremd']],
    ['op' => 'create_record', 'ref' => 'other', 'node' => '@plain'],
    ['op' => 'set_values', 'record' => '@other', 'values' => ['@plainName' => '__pu Ohne']],
]);

// The head and the phone page find the picture list by the role «images»; this run's field for the run, put back at the end.
$rolesBefore = get_option(\Taxmod\WordPress\Roles::OPTION, null);
$rolesRun    = is_array($rolesBefore) ? $rolesBefore : [];
$rolesRun['fields']['images'] = $refs['images'];
update_option(\Taxmod\WordPress\Roles::OPTION, $rolesRun, true);
$resetRoles = static fn () => (new ReflectionProperty(\Taxmod\WordPress\Roles::class, 'current'))->setValue(null, null);
$resetRoles();

$rc     = new ReflectionClass(Plugin::class);
$plugin = $rc->newInstanceWithoutConstructor();
$rc->getProperty('file')->setValue($plugin, dirname(__DIR__, 2) . '/wp-taxonomy-modeler.php');
$screen = $plugin->screen();

// --- the record's name and the picture list ---
check('the record is named as a search shows it', $screen->recordName((int) $refs['one']) === '__pu Platine V2.0', $screen->recordName((int) $refs['one']));
check('the picture list is the field with the role «images»', $screen->pictureField((int) $refs['one']) === (int) $refs['images']);
check('a record whose node has no picture list has none', $screen->pictureField((int) $refs['other']) === 0);

// --- the head's QR code ---
$head = (string) apply_filters(Plugin::RECORD_HEAD_FILTER, '', $refs['one'], []);
$url  = PictureUpload::pageUrl((int) $refs['one']);
check('the head of a record with a picture list carries the QR code, linked to the phone page', str_contains($head, 'class="taxmod-record-head-code"')
    && str_contains($head, 'href="' . esc_url($url) . '"') && str_contains($head, '<svg class="taxmod-qr"'));
check('the code stands right of the text', strpos($head, 'taxmod-record-head-text') < strpos($head, 'taxmod-record-head-code'));
$plain = (string) apply_filters(Plugin::RECORD_HEAD_FILTER, '', $refs['other'], []);
check('a record without a picture list has no code', $plain !== '' && ! str_contains($plain, 'taxmod-record-head-code'));

$reading = \Taxmod\Core\Scan\ScanEngine::with([])->read($url);
check('the scanner reads the code\'s link as the record (no clash with label codes, D-1206)', $reading->record === (int) $refs['one'], $reading->format);

$someone = wp_insert_user(['user_login' => '__pu_reader_' . wp_generate_password(4, false), 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
wp_set_current_user((int) $someone);
check('who may not upload sees no code', ! str_contains((string) apply_filters(Plugin::RECORD_HEAD_FILTER, '', $refs['one'], []), 'taxmod-record-head-code'));
wp_set_current_user((int) ($admin[0] ?? 1));

// --- the texts an upload carries ---
require_once ABSPATH . 'wp-admin/includes/image.php';

$upload = static function (): int {
    $file = wp_upload_bits('__pu-' . wp_generate_password(6, false) . '.png', null, (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));

    return (int) wp_insert_attachment(['post_mime_type' => 'image/png', 'post_title' => '20261228_181500', 'post_status' => 'inherit'], $file['file']);
};

$texts = [
    'title'       => '__pu Platine V2.0 - Schräg',
    'alt'         => '__pu Platine V2.0, schräge Ansicht',
    'caption'     => '__pu Platine V2.0 - Schräg | Foto: Stefan Fambach, example.org, Lizenz CC BY 4.0',
    'description' => 'Foto: Stefan Fambach, example.org. Lizenz: <a href="https://creativecommons.org/licenses/by/4.0/">CC BY 4.0</a><script>x</script>',
];

$_REQUEST[PictureUpload::TEXTS_FIELD] = wp_slash((string) wp_json_encode($texts));
$_REQUEST[PictureUpload::NONCE_FIELD] = PictureUpload::words()['nonce'];
$with = $upload();
$post = get_post($with);
check('an upload with the mask\'s texts gets its title', $post !== null && $post->post_title === $texts['title'], (string) $post?->post_title);
check('… its caption', $post !== null && $post->post_excerpt === $texts['caption']);
check('… its description with the licence link, without a script', $post !== null && str_contains($post->post_content, '<a href="https://creativecommons.org/licenses/by/4.0/">CC BY 4.0</a>') && ! str_contains($post->post_content, '<script'));
check('… and its alt text', get_post_meta($with, '_wp_attachment_image_alt', true) === $texts['alt']);

$_REQUEST[PictureUpload::NONCE_FIELD] = 'wrong';
$forged = $upload();
check('texts without a valid nonce are not stored', get_the_title($forged) === '20261228_181500' && get_post_meta($forged, '_wp_attachment_image_alt', true) === '');

unset($_REQUEST[PictureUpload::TEXTS_FIELD], $_REQUEST[PictureUpload::NONCE_FIELD]);
$plainUpload = $upload();
check('any other upload is left alone', get_the_title($plainUpload) === '20261228_181500');

// --- hung onto the record ---
$values = static fn (): array => (new \Taxmod\WordPress\ModelDoor())->valuesOf([(int) $refs['one']])[(int) $refs['one']][(int) $refs['images']] ?? [];

PictureUpload::hang((int) $refs['one'], (int) $refs['images'], $plainUpload, false, '0..*');
PictureUpload::hang((int) $refs['one'], (int) $refs['images'], $with, true, '0..*');
check('the title picture goes first, another one last (D-1205)', $values() === ['media:' . $with, 'media:' . $plainUpload], implode(',', $values()));
PictureUpload::hang((int) $refs['one'], (int) $refs['images'], $with, false, '0..*');
check('a picture hung again is not doubled', $values() === ['media:' . $plainUpload, 'media:' . $with], implode(',', $values()));

// Grundlast 30.12. (Earth, a record with 18 pictures): the list read each picture's post and meta alone. Now two statements for all.
$third   = (int) wp_insert_attachment(['post_title' => '__pu drittes', 'post_mime_type' => 'image/jpeg', 'post_status' => 'inherit'], false, 0, true);
PictureUpload::hang((int) $refs['one'], (int) $refs['images'], $third, false, '0..*');
$single = 0;
$listen = static function (string $sql) use (&$single): string {
    global $wpdb;
    $single += preg_match('/FROM ' . preg_quote($wpdb->posts, '/') . ' WHERE ID = |FROM ' . preg_quote($wpdb->postmeta, '/') . ' WHERE post_id IN \(\d+\)/', $sql);

    return $sql;
};
wp_cache_delete($plainUpload, 'posts');
wp_cache_delete($with, 'posts');
wp_cache_delete($third, 'posts');
wp_cache_delete($plainUpload, 'post_meta');
wp_cache_delete($with, 'post_meta');
wp_cache_delete($third, 'post_meta');
add_filter('query', $listen);
$shown = PictureUpload::pictures((int) $refs['one'], (int) $refs['images']);
remove_filter('query', $listen);
check('the record\'s pictures are read together, not one post and one meta read each', $single === 0 && count($shown) === 3, "single reads {$single}, pictures " . count($shown));
PictureUpload::hang((int) $refs['one'], (int) $refs['images'], $third, true, '0..*');
check('… and hung as title picture it still goes first', $values() === ['media:' . $third, 'media:' . $plainUpload, 'media:' . $with], implode(',', $values()));
(new ReflectionMethod(PictureUpload::class, 'unhang'))->invoke(null, (int) $refs['one'], (int) $refs['images'], $third, '0..*');
check('… and taken off again the rest stands as before', $values() === ['media:' . $plainUpload, 'media:' . $with], implode(',', $values()));

// --- Stefan 29.12.: the same title twice gets a counter, the first becomes «… 1» ---
$number = new ReflectionMethod(PictureUpload::class, 'number');
$_POST[PictureUpload::TEXTS_FIELD] = wp_slash((string) wp_json_encode(['title' => $texts['title'], 'caption' => $texts['caption']]));
$renamed = $number->invoke(null, (int) $refs['one'], (int) $refs['images']);
$asked   = json_decode((string) wp_unslash($_POST[PictureUpload::TEXTS_FIELD]), true);
check('a title the record\'s pictures already carry gets the next number', ($asked['title'] ?? '') === $texts['title'] . ' 2' && str_starts_with((string) ($asked['caption'] ?? ''), $texts['title'] . ' 2'), (string) ($asked['title'] ?? ''));
check('… and the one that carried it bare becomes «… 1», caption too', $renamed === $with && get_post_field('post_title', $with, 'raw') === $texts['title'] . ' 1' && str_starts_with((string) get_post_field('post_excerpt', $with, 'raw'), $texts['title'] . ' 1 '));
$_POST[PictureUpload::TEXTS_FIELD] = wp_slash((string) wp_json_encode(['title' => '__pu anders']));
check('a title no picture carries stays as it is', $number->invoke(null, (int) $refs['one'], (int) $refs['images']) === 0 && json_decode((string) wp_unslash($_POST[PictureUpload::TEXTS_FIELD]), true)['title'] === '__pu anders');
unset($_POST[PictureUpload::TEXTS_FIELD]);

// --- Stefan 29.12. «−»: off the record; out of the library only when nothing else uses it ---
$used   = new ReflectionMethod(PictureUpload::class, 'used');
$unhang = new ReflectionMethod(PictureUpload::class, 'unhang');
check('a picture on a record counts as used', $used->invoke(null, $plainUpload) === true);
$unhang->invoke(null, (int) $refs['one'], (int) $refs['images'], $plainUpload, '0..*');
check('«−» takes it off the record and keeps the rest', $values() === ['media:' . $with], implode(',', $values()));
check('… and then nothing uses it', $used->invoke(null, $plainUpload) === false);
$page = wp_insert_post(['post_title' => '__pu Beitrag', 'post_status' => 'draft']);
set_post_thumbnail($page, $plainUpload);
check('a featured image counts as used (it stays in the library)', $used->invoke(null, $plainUpload) === true);
wp_delete_post($page, true);
$named = static fn (string $content): bool => PictureUpload::named($content, 4711);
check('content names a picture by class, block id, block ids or gallery shortcode', $named('<img class="wp-image-4711">') && $named('<!-- wp:image {"id":4711,"sizeSlug":"large"} -->') && $named('<!-- wp:gallery {"ids":[12,4711]} -->') && $named('[gallery ids="3, 4711,9"]'));
check('… but not by a longer or shorter number', ! $named('<img class="wp-image-47110">') && ! $named('{"id":47112}') && ! $named('{"ids":[471,14711]}') && ! $named('[gallery ids="47111"]'));
$icon = get_option('site_icon');
update_option('site_icon', $plainUpload);
check('the site icon counts as used', $used->invoke(null, $plainUpload) === true);
update_option('site_icon', $icon);
PictureUpload::hang((int) $refs['one'], (int) $refs['images'], $plainUpload, false, '0..*');

// --- the own author (mediathek-urheber, Stefan 2026-12-03: «Foto: Stefan Fambach, fambach.net, Lizenz CC BY 4.0») ---
$own       = new ReflectionMethod(PictureUpload::class, 'own');
$names     = [get_user_meta(1, 'first_name', true), get_user_meta(1, 'last_name', true), get_option(PictureUpload::AUTHOR_OPTION, null)];
update_user_meta(1, 'first_name', 'Stefan');
update_user_meta(1, 'last_name', 'Fambach');
delete_option(PictureUpload::AUTHOR_OPTION);
check('without a setting the author is the person\'s first and last name, not the display name', $own->invoke(null)['author'] === 'Stefan Fambach', $own->invoke(null)['author']);
update_option(PictureUpload::AUTHOR_OPTION, '__pu Urheber', false);
check('the setting wins over the name', $own->invoke(null)['author'] === '__pu Urheber');
update_user_meta(1, 'first_name', (string) $names[0]);
update_user_meta(1, 'last_name', (string) $names[1]);
$names[2] === null ? delete_option(PictureUpload::AUTHOR_OPTION) : update_option(PictureUpload::AUTHOR_OPTION, $names[2], false);

// --- related records (Platinen-Regel, Stefan 2026-12-22): only what the module offers is written ---
$offer = static fn (array $also, int $record): array => $record === (int) $refs['one']
    ? [['record' => (int) $refs['two'], 'label' => 'Leer', 'checked' => true], ['record' => (int) $refs['other'], 'label' => 'ohne Bilder'], ['record' => (int) $refs['one'], 'label' => 'selbst']]
    : $also;
add_filter(PictureUpload::ALSO_FILTER, $offer, 10, 2);
$upload = new PictureUpload($plugin->screen(...));
$also   = $upload->also((int) $refs['one']);
check('the mask offers only related records with a picture list, never the record itself', array_column($also, 'record') === [(int) $refs['two']] && $also[0]['checked'] === true, (string) wp_json_encode($also));
$_POST['also'] = [(string) $refs['two'], (string) $refs['three']];
(new ReflectionMethod(PictureUpload::class, 'hangAlso'))->invoke($upload, (int) $refs['one'], [$with], true);
unset($_POST['also']);
$valuesOf = static fn (int $record): array => (new \Taxmod\WordPress\ModelDoor())->valuesOf([$record])[$record][(int) $refs['images']] ?? [];
check('a ticked related record takes the picture, as title picture first', $valuesOf((int) $refs['two']) === ['media:' . $with], implode(',', $valuesOf((int) $refs['two'])));
check('a record the module did not offer stays untouched, even when asked for', $valuesOf((int) $refs['three']) === [], implode(',', $valuesOf((int) $refs['three'])));
remove_filter(PictureUpload::ALSO_FILTER, $offer, 10);

// --- the phone page ---
$_GET[\Taxmod\WordPress\Admin\NodesScreen::openRecordArgument()] = (string) $refs['one'];
$page = (new PictureUpload($plugin->screen(...)))->page();
check('the phone page opens with the record\'s head (G30), without the QR code back to itself', str_contains($page, 'class="taxmod-record-head"') && ! str_contains($page, 'taxmod-record-head-code'));
check('the phone page names the record and carries the mask with record and field', str_contains($page, '__pu Platine V2.0')
    && str_contains($page, 'data-taxmod-picture-record="' . $refs['one'] . '"') && str_contains($page, 'data-taxmod-picture-field="' . $refs['images'] . '"'));
$noUpload = static fn (array $caps): array => ['upload_files' => false] + $caps;
add_filter('user_has_cap', $noUpload);
$refused = (new PictureUpload($plugin->screen(...)))->page();
remove_filter('user_has_cap', $noUpload);
check('without the right to upload files the phone page says so instead of offering a form that would fail (Earth 29.12.)', ! str_contains($refused, 'taxmod-picture-phone') && str_contains($refused, 'taxmod-record-head')
    && str_contains($refused, esc_html__('You may not upload files. An administrator can give you the right to upload files.', 'taxmod')));
$_GET[\Taxmod\WordPress\Admin\NodesScreen::openRecordArgument()] = (string) $refs['other'];
$none = (new PictureUpload($plugin->screen(...)))->page();
check('a record without a picture list gets a hint, no mask', ! str_contains($none, 'taxmod-picture-phone'));

// --- the record form ---
$form = $screen->recordEditor((int) $refs['one'], admin_url('admin.php?page=taxmod'));
check('the record form names its record for the mask and carries the mask\'s dialog once', str_contains($form, 'data-taxmod-picture-record="' . $refs['one'] . '"')
    && substr_count($form, 'id="taxmod-picture-dialog"') === 1 && str_contains($form, 'data-taxmod-picture-go="upload"'));
check('the picture list in the form is marked as one (D-1205)', str_contains($form, 'data-taxmod-pictures="1"'));

foreach ([$with, $forged, $plainUpload] as $id) {
    wp_delete_attachment($id, true);
}

$rolesBefore === null ? delete_option(\Taxmod\WordPress\Roles::OPTION) : update_option(\Taxmod\WordPress\Roles::OPTION, $rolesBefore, true);
$resetRoles();

echo $failed === 0 ? "picture-upload-check: all ok\n" : "picture-upload-check: {$failed} FAILED\n";
exit($failed === 0 ? 0 : 1);
