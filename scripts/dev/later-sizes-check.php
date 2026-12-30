<?php declare(strict_types=1);

/**
 * A picture uploaded in the logistics gets only its page's size at once; every other size comes after the answer, and none stays
 * missing (Stefan 30.12., card «Später nachrechnen»).
 *
 *     php scripts/dev/later-sizes-check.php [path/to/wordpress]
 *
 * Makes real pictures (GD) with the prefix `__ls` and deletes them with their files at the end; `lib/no-write.php` takes back the
 * rows.
 *
 * ```mermaid
 * flowchart LR
 *   U["upload: medium only, marked"] --> A["after the answer: the rest"]
 *   U --> C["cron catch-up"]
 *   U --> F["becomes a featured image"]
 *   U --> Q["a size is asked for"]
 *   A & C & F & Q --> D["all sizes, mark gone"]
 * ```
 */

$root = $argv[1] ?? (getenv('WP_ROOT') ?: '');

foreach ($root === '' ? [getcwd() ?: '', __DIR__] : [] as $dir) {
    while ($dir !== '' && ! is_readable($dir . '/wp-load.php')) {
        $up  = dirname($dir);
        $dir = $up === $dir ? '' : $up;
    }

    if ($dir !== '') {
        $root = $dir;
        break;
    }
}

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Cannot find wp-load.php. Pass the WordPress folder as the first argument or set WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);

require $root . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';
require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/media.php';

use Taxmod\WordPress\Media\LaterSizes;

wp_set_current_user(1);

$failed = 0;
$check  = static function (bool $ok, string $what, string $detail = '') use (&$failed): void {
    echo '  ' . ($ok ? 'ok  ' : 'FAIL') . ' ' . $what . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
    $failed += $ok ? 0 : 1;
};

$made   = [];
$upload = static function (string $name) use (&$made): int {
    $file  = wp_tempnam($name . '.jpg');
    $image = imagecreatetruecolor(1600, 1200);
    imagefill($image, 0, 0, (int) imagecolorallocate($image, 40, 120, 200));
    imagejpeg($image, $file, 80);
    imagedestroy($image);
    $id = LaterSizes::around(static fn () => media_handle_sideload(['name' => $name . '.jpg', 'tmp_name' => $file], 0));
    $made[] = is_int($id) ? $id : 0;

    return is_int($id) ? $id : 0;
};
$sizes   = static fn (int $id): array => array_keys((array) (wp_get_attachment_metadata($id)['sizes'] ?? []));
$marked  = static fn (int $id): bool => get_post_meta($id, LaterSizes::META, true) !== '';
$missing = static fn (int $id): array => wp_get_missing_image_subsizes($id);

echo "== the upload ==\n";
$one = $upload('__ls eins');
$check($one > 0, 'the picture is uploaded');
$check($sizes($one) === LaterSizes::NOW, 'only the page\'s size is made at once', implode(',', $sizes($one)));
$check($marked($one) && $missing($one) !== [], 'the picture is marked, the other sizes are still to come');
$check(wp_next_scheduled(LaterSizes::HOOK) !== false, 'a catch-up is planned in case the request is cut short');

echo "== after the answer ==\n";
LaterSizes::afterAnswer();
$check(! $marked($one) && $missing($one) === [], 'after the answer every size is there and the mark is gone', implode(',', array_keys($missing($one))));

echo "== cut short: the catch-up ==\n";
$two = $upload('__ls zwei');
$check($marked($two), 'a second picture is marked');
LaterSizes::catchUp();
$check(! $marked($two) && $missing($two) === [], 'the cron event makes its sizes');

echo "== a featured image ==\n";
$three = $upload('__ls drei');
$post  = (int) wp_insert_post(['post_title' => '__ls Beitrag', 'post_status' => 'draft', 'post_type' => 'post']);
set_post_thumbnail($post, $three);
$check(! $marked($three) && $missing($three) === [], 'a marked picture that becomes a featured image has every size first (the theme\'s banner too)');

echo "== a size asked for ==\n";
$four = $upload('__ls vier');
$src  = wp_get_attachment_image_src($four, 'large');
$check(! $marked($four) && $missing($four) === [] && is_array($src) && str_contains((string) $src[0], '-1024x'), 'asked for «large», the picture gets its sizes and WordPress answers with that size', (string) ($src[0] ?? ''));

echo "== the page's own size ==\n";
$five = $upload('__ls fuenf');
wp_get_attachment_image_src($five, 'medium');
$check($marked($five), 'asking for the size made at once leaves the rest for later');

foreach (array_filter($made) as $id) {
    wp_delete_attachment($id, true);
}

if ($post > 0) {
    wp_delete_post($post, true);
}

wp_clear_scheduled_hook(LaterSizes::HOOK);

echo $failed === 0 ? "\nlater-sizes-check: all ok\n" : "\nlater-sizes-check: {$failed} FAIL\n";
exit($failed === 0 ? 0 : 1);
