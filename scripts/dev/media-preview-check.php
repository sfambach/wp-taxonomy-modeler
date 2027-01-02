<?php declare(strict_types=1);

/**
 * The picture of a media field shows whole: never the square crop of «thumbnail».
 *
 *     php scripts/dev/media-preview-check.php [path/to/wordpress]
 *
 * ⚠️ *Report 2026-12-15 (Beitrag 15919, Platinenfotos halb abgeschnitten): the preview came from the size «thumbnail»
 * (200×200, hard cropped). A wide real attachment: (1) its preview is the size «medium», never «thumbnail»; (2) that size keeps
 * the proportion of the picture; (3) `record-block.css` fits the picture by width in a post.*
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';

require __DIR__ . '/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';
require_once ABSPATH . 'wp-admin/includes/image.php';

use Taxmod\WordPress\WpMediaLibrary;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

// A real picture, 1200×400 — as wide as a board.
$hochladen = wp_upload_dir();
$datei     = trailingslashit($hochladen['path']) . '__mp-platine-' . getmypid() . '.png';
$bild      = imagecreatetruecolor(1200, 400);
imagefill($bild, 0, 0, imagecolorallocate($bild, 0, 120, 60));
imagepng($bild, $datei);
imagedestroy($bild);

$id = wp_insert_attachment(['post_mime_type' => 'image/png', 'post_title' => '__mp Platine', 'post_status' => 'inherit'], $datei);
$pruefe(is_int($id) && $id > 0, 'a real attachment stands');
wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $datei));

$aufraeumen = static function () use ($id, $datei): void {
    foreach ((array) (wp_get_attachment_metadata($id)['sizes'] ?? []) as $groesse) {
        @unlink(dirname($datei) . '/' . $groesse['file']);
    }
    @unlink($datei);
};
register_shutdown_function($aufraeumen);

$vorschau = (new WpMediaLibrary())->filesFor([$id])[$id] ?? null;
$medium   = (string) wp_get_attachment_image_url($id, 'medium');
$daumen   = (string) wp_get_attachment_image_url($id, 'thumbnail');

$pruefe($vorschau !== null && $vorschau->thumbnail !== '', 'the attachment has a preview');
$pruefe($vorschau !== null && $vorschau->thumbnail === $medium, 'the preview is the size «medium»');
$pruefe($vorschau !== null && ($daumen === $medium || $vorschau->thumbnail !== $daumen), 'the preview is not the cropped «thumbnail»');

$abmessung = image_get_intermediate_size($id, 'medium');
$pruefe(! is_array($abmessung) || abs($abmessung['width'] / max(1, $abmessung['height']) - 3.0) < 0.05, 'the preview keeps the proportion of the picture');

// Grundlast 29.12.: a page asking a few pictures reads those, not every media value of the model (a scan over all value rows);
// only a page asking more than SINGLE_READS times reads them all at once.
$scans = 0;
$zaehle = static function (string $sql) use (&$scans): string {
    if (str_contains($sql, 'DISTINCT value_text') && str_contains($sql, 'media:')) {
        $scans++;
    }

    return $sql;
};
add_filter('query', $zaehle);
$bibliothek = new WpMediaLibrary();
$einzeln    = $bibliothek->filesFor([$id])[$id] ?? null;
$pruefe($einzeln !== null && $scans === 0, 'a few pictures are read alone, without a scan of all media values');

// The first question above was one of them.
for ($i = 1; $i < WpMediaLibrary::SINGLE_READS; $i++) {
    $bibliothek->filesFor([PHP_INT_MAX - $i]);
}

// Earth r68: the pictures of a list asked together, after SINGLE_READS single questions, are read as asked, without the scan.
$bibliothek->filesFor([PHP_INT_MAX - 100, PHP_INT_MAX - 101, PHP_INT_MAX - 102]);
$pruefe($scans === 0, 'a question for several pictures together reads those, even after SINGLE_READS single ones');

for ($i = 1; $i <= 2; $i++) {
    $bibliothek->filesFor([PHP_INT_MAX - 200 - $i]);
}

$pruefe($scans === 1, 'past SINGLE_READS single asks every media id is read once, all at once');
$pruefe(($bibliothek->filesFor([$id])[$id] ?? null)?->url === $einzeln?->url, 'a known picture still answers after that');
remove_filter('query', $zaehle);

// Grundlast 29.12. (Earth 39279): the state word of an own post is read for the address asked, not by four scans of every value row.
wp_set_current_user(1);
$entwurf = wp_insert_post(['post_title' => '__mp Entwurf', 'post_status' => 'draft', 'post_type' => 'post']);
$adressen = 0;
$zaehleAdressen = static function (string $sql) use (&$adressen): string {
    if (str_contains($sql, 'DISTINCT value_text') && str_contains($sql, 'http')) {
        $adressen++;
    }

    return $sql;
};
add_filter('query', $zaehleAdressen);
$zustaende = new WpMediaLibrary();
$wort      = $zustaende->postStateOf(home_url('/?p=' . $entwurf));
$pruefe($wort !== '' && $adressen === 0, 'a draft says its state, read without a scan of all own addresses');

for ($i = 1; $i <= WpMediaLibrary::SINGLE_READS + 2; $i++) {
    $zustaende->postStateOf(home_url('/?p=' . (PHP_INT_MAX - $i)));
}

$pruefe($adressen === 1, 'past SINGLE_READS asks all own addresses are read in one pass');
remove_filter('query', $zaehleAdressen);
wp_delete_post($entwurf, true);

$css = (string) file_get_contents(__DIR__ . '/../../assets/record-block.css');
$pruefe(preg_match('/\.taxmod-record-block \.taxmod-media-thumb\s*\{[^}]*max-width:\s*100%;[^}]*height:\s*auto;/', $css) === 1, 'record-block.css fits a media picture by width');

exit($fehler === 0 ? 0 : 1);
