<?php declare(strict_types=1);

/**
 * A list of addresses with captions in a record's form is drawn as a list of links (D-1769, Stefan 2026-12-15: «Eingabe im Dialog,
 * Anzeige als Link, + und Müll»).
 *
 *     php scripts/dev/link-list-check.php [path/to/wordpress]
 *
 * A sandbox `__ll`: a thing holds 0..* parts «Link» (address = media, caption = text, the address names the caption, D-856). (1) The
 * record editor draws the table the script turns into the list: the table straight in the form field, each row's acts carry the
 * media buttons naming address and caption, «+» and the bin. (2) The stylesheet's enqueue brings the script and its words. (3) Saving
 * the form as drawn keeps the rows: the caption changes, the parts stay the same ones.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';

// ⚠️ **No check writes into the owner's model** — the bracket rolls everything back at the end.
require __DIR__ . '/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\Core\Model\Type\MediaType;
use Taxmod\Core\Model\Type\TextType;
use Taxmod\WordPress\Admin\NodesScreen;
use Taxmod\WordPress\Persistence\Schema;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;

wp_set_current_user(1);

final class LinkListStop extends RuntimeException
{
}

$fehler = 0;
$pruefe = static function (bool $gut, string $was, string $detail = '') use (&$fehler): void {
    printf("  %s %s%s\n", $gut ? 'ok  ' : 'FAIL', $was, $gut || $detail === '' ? '' : ' — ' . $detail);
    $fehler += $gut ? 0 : 1;
};

if (! function_exists('wp_get_ability')) {
    echo "  FAIL this WordPress has no Abilities API — the sandbox cannot be built\n";
    exit(1);
}

$apply = wp_get_ability('taxmod/apply');
$typen = (new WpdbNodeRepository())->byImplementations([MediaType::class, TextType::class]);
$media = $typen[MediaType::class] ?? null;
$text  = $typen[TextType::class] ?? null;
$model = (int) get_option('taxmod_branch_model_id', 0);

if ($apply === null || $media === null || $text === null || $model === 0) {
    echo "  FAIL scaffold missing (apply, Media, Text, Model)\n";
    exit(1);
}

$geruest = $apply->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'link', 'name' => '__ll Link', 'parent' => $model],
    ['op' => 'add_field', 'ref' => 'adresse', 'node' => '@link', 'target' => $media->id, 'name' => '__ll Adresse', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'titel', 'node' => '@link', 'target' => $text->id, 'name' => '__ll Beschriftung', 'multiplicity' => '0..1'],
    ['op' => 'create_node', 'ref' => 'ding', 'name' => '__ll Ding', 'parent' => $model],
    ['op' => 'add_field', 'ref' => 'links', 'node' => '@ding', 'target' => '@link', 'name' => '__ll Beiträge', 'kind' => 'composition', 'multiplicity' => '0..*'],
    ['op' => 'set_list', 'node' => $media->id, 'field' => '@adresse', 'attribute' => MediaType::CAPTION_FIELD, 'members' => ['@titel']],
    ['op' => 'create_record', 'ref' => 'satz', 'node' => '@ding'],
]]);

if (! is_array($geruest)) {
    printf("  FAIL the sandbox is not built — %s\n", is_wp_error($geruest) ? $geruest->get_error_message() : '?');
    exit(1);
}

$ref    = $geruest['refs'];
$satz   = (int) $ref['satz'];
$teile  = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_values', 'record' => $satz, 'values' => [(string) $ref['links'] => [
    'a' => [(string) $ref['adresse'] => 'https://www.fambach.net/__ll-eins/', (string) $ref['titel'] => '__ll Eins'],
    'b' => [(string) $ref['adresse'] => 'https://www.fambach.net/__ll-zwei/', (string) $ref['titel'] => ''],
]]]]]);
$pruefe(is_array($teile), 'the record gets two links', is_wp_error($teile) ? $teile->get_error_message() : '');

global $wpdb;

$teilIds = static fn (): array => array_map('intval', $wpdb->get_col($wpdb->prepare(
    'SELECT value_ref FROM ' . Schema::table('relation_records') . ' WHERE node_record_id = %d AND relation_id = %d ORDER BY position, id',
    $satz,
    (int) $ref['links']
)));
$wertVon = static fn (int $teil, int $kante): ?string => $wpdb->get_var($wpdb->prepare(
    'SELECT value_text FROM ' . Schema::table('relation_records') . ' WHERE node_record_id = %d AND relation_id = %d',
    $teil,
    $kante
));
$vorher = $teilIds();
$pruefe(count($vorher) === 2, 'two parts stand on the record', wp_json_encode($vorher));

echo "\n== 1. the record editor draws what the script turns into a list ==\n";

$r      = new ReflectionClass(\Taxmod\WordPress\Plugin::class);
$plugin = $r->newInstanceWithoutConstructor();
$r->getProperty('file')->setValue($plugin, dirname(__DIR__, 2) . '/wp-taxonomy-modeler.php');

$seite = \Taxmod\WordPress\Persistence\WpdbLabelRepository::whileDrawing(fn (): string => $plugin->screen()->recordEditor($satz, admin_url('admin.php?page=__ll')));
$dom   = new DOMDocument();
libxml_use_internal_errors(true);
$dom->loadHTML('<?xml encoding="utf-8"?><div>' . $seite . '</div>');
libxml_clear_errors();
$xp = new DOMXPath($dom);

$hat     = static fn (string $klasse): string => "contains(concat(' ', normalize-space(@class), ' '), ' {$klasse} ')";
$tabelle = $xp->query("//*[{$hat('taxmod-record-editor')}]//*[{$hat('taxmod-form-field')}]/table[{$hat('taxmod-table-horizontal')}]")->item(0);
$pruefe($tabelle instanceof DOMElement, 'the links stand as a table straight in a form field of the record editor (the script\'s selector)');

$zeilen = $tabelle instanceof DOMElement ? $xp->query('./tbody/tr', $tabelle) : new DOMNodeList();
$pruefe($zeilen->length === 2, 'one row per link', (string) $zeilen->length);

$namen = [];

foreach ($zeilen as $zeile) {
    $knopf  = $xp->query(".//td[{$hat('taxmod-table-acts')}]//*[{$hat('taxmod-media-wplink')}][@data-taxmod-caption]", $zeile)->item(0);
    $adress = $knopf instanceof DOMElement ? $knopf->getAttribute('data-taxmod-address') : '';
    $titel  = $knopf instanceof DOMElement ? $knopf->getAttribute('data-taxmod-caption') : '';
    $eingabe = static fn (string $name): bool => $name !== '' && $xp->query('.//input[@name="' . $name . '"]', $zeile)->length === 1;

    $pruefe($knopf instanceof DOMElement, 'the row\'s acts carry the link button naming the caption');
    $pruefe($eingabe($adress) && $eingabe($titel), 'address and caption it names are inputs of the same row', $adress . ' / ' . $titel);
    $pruefe($xp->query(".//td[{$hat('taxmod-table-acts')}]//button[@value='remove_part']", $zeile)->length === 1, 'the row carries its bin');
    $namen[] = $titel;
}

$pruefe($tabelle instanceof DOMElement && $xp->query(".//td[{$hat('taxmod-table-acts')}]//button[@value='insert_part']", $tabelle)->length >= 1, 'the rows carry «+», the last one goes under the list');

echo "\n== 2. the script comes with the stylesheet ==\n";

$plugin->enqueueStyle();
$skript = wp_scripts()->query('taxmod-link-list');
$pruefe(wp_script_is('taxmod-link-list', 'enqueued'), 'link-list.js is enqueued with the record editor\'s stylesheet');
$pruefe($skript !== false && str_contains(implode('', (array) ($skript->extra['before'] ?? [])), 'taxmodLinkListWords'), 'its words come before it');

$datei = (string) file_get_contents(__DIR__ . '/../../assets/link-list.js');
$pruefe(str_contains($datei, "'form table.taxmod-table-horizontal, table.taxmod-table-horizontal[form], .taxmod-form-field table.taxmod-table-horizontal, .taxmod-record-editor .taxmod-complex-block > table.taxmod-table-horizontal'")
    && str_contains($datei, ".taxmod-media-wplink[data-taxmod-caption]")
    && str_contains($datei, 'button[value="remove_part"], button[value="unlink_part"]')
    && str_contains($datei, 'button[value="insert_part"]'), 'the script looks for what the editor draws');

// F28 (Stefan 17.12.: «nach Speichern wieder 3 Felder»): a part brought up to date in place becomes a list again; a post title from
// the search arrives as HTML and is taken as plain text.
$pruefe(str_contains($datei, "document.addEventListener( 'taxmod:replaced', alle );"), 'a part brought up to date in place becomes a list again');
$pruefe(str_contains($datei, 'e.titel.value = klartext( t.title );'), 'a post title from the search is taken as plain text, not as «&#8211;»');

$pruefe(str_contains($datei, "new CustomEvent( 'taxmod:saved', { detail: { form: form } } )") && str_contains($datei, 'var form   = e.adresse ? e.adresse.form : null;'), '«Abbrechen» on an unchanged form makes «Speichern» grey again (the form is read before the fields move)');

// Stefan 25.12.2026 (Karte 21:53): a link done is one line with «Edit»; a row without an address keeps its fields in the table, no
// dialog opens by itself after «+».
$stil = (string) file_get_contents(__DIR__ . '/../../assets/screen.css');
$pruefe(str_contains($datei, "e.zeile.classList.add( 'taxmod-link-list-done' );") && str_contains($datei, "tabelle.classList.toggle( 'taxmod-link-list-has-new', offeneZeilen.length > 0 );")
    && ! str_contains($datei, 'sessionStorage')
    && str_contains($datei, "zeile.querySelectorAll( 'td.taxmod-table-cell .taxmod-media-wplink[data-taxmod-address]' )")
    // Stefan 28.12.2026: the first filled address is the link (Quellen with an empty website and a file); a row is new only when all are empty.
    && str_contains($datei, 'var offeneZeilen = zeilen.filter( istLeer );'), 'a row without an address stays with its fields, the others become lines; no dialog opens by itself; an address without caption (Quellen) counts too, the first filled one is the link');
$pruefe(str_contains($stil, '[data-taxmod-link-list]:not(.taxmod-link-list-has-new)') && str_contains($stil, '> tbody > tr.taxmod-link-list-done')
    && ! str_contains($stil, '.taxmod-record-editor .taxmod-form-field > table.taxmod-table.taxmod-table-horizontal[data-taxmod-link-list]'), 'the stylesheet hides the lines\' rows, not the new row, on every page');

echo "\n== 3. saving the form as drawn keeps the rows ==\n";

$form   = $xp->query('//form')->item(0);
$formId = $form instanceof DOMElement ? $form->getAttribute('id') : '';
$post   = [];

foreach ($xp->query('//input[@name] | //select[@name] | //textarea[@name]') as $f) {
    /** @var DOMElement $f */
    $gehoert = $formId !== '' && ($f->getAttribute('form') === $formId || ($form instanceof DOMElement && $xp->query('ancestor::form[@id="' . $formId . '"]', $f)->length === 1));

    if (! $gehoert || in_array($f->getAttribute('type'), ['submit', 'button'], true)
        || (in_array($f->getAttribute('type'), ['radio', 'checkbox'], true) && ! $f->hasAttribute('checked'))) {
        continue;
    }

    $wert = $f->tagName === 'select'
        ? (string) ($xp->query('.//option[@selected]', $f)->item(0)?->getAttribute('value') ?? '')
        : ($f->tagName === 'textarea' ? $f->textContent : $f->getAttribute('value'));

    parse_str(rawurlencode($f->getAttribute('name')) . '=' . rawurlencode($wert), $eins);
    $post = array_replace_recursive($post, $eins);
}

$pruefe(isset($post['action'], $post['_taxmod_nonce']) && $namen !== [], 'the form names its act', wp_json_encode(array_keys($post)));

parse_str(rawurlencode($namen[1] ?? 'x') . '=' . rawurlencode('__ll Zwei'), $neu);
$post       = array_replace_recursive($post, $neu);
$post['do'] = 'save_record';

add_filter('wp_redirect', static function (): never {
    throw new LinkListStop('redirect');
});

$_POST    = wp_slash($post);
$_REQUEST = $_POST;
ob_start();

try {
    $plugin->screen()->handlePost();
} catch (LinkListStop) {
    // The act is through.
}

ob_end_clean();

$nachher = $teilIds();
$pruefe($nachher === $vorher, 'the same two parts stand on the record', wp_json_encode($vorher) . ' → ' . wp_json_encode($nachher));
$pruefe($wertVon($nachher[1] ?? 0, (int) $ref['titel']) === '__ll Zwei', 'the caption written in the row is stored', (string) $wertVon($nachher[1] ?? 0, (int) $ref['titel']));
$pruefe($wertVon($nachher[0] ?? 0, (int) $ref['adresse']) === 'https://www.fambach.net/__ll-eins/', 'the other row keeps its address');

exit($fehler === 0 ? 0 : 1);
