<?php declare(strict_types=1);

/**
 * Stefan 2026-12-20: after «Buchen» the list keeps its search and filters (`ListQuestion`, D-1462). An act sent from a narrowed list
 * goes back to the same view with that question; a failure message the handler left (`ListPage::fail`) is still read there.
 *
 * Gegenprobe: another module, or a redirect that asks a question of its own, stays as the handler said.
 *
 * Usage: php scripts/dev/list-question-check.php
 */

define('WP_ADMIN', true);
define('WP_USE_THEMES', false);

require (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress') . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Taxmod\WordPress\Admin\ListPage;

wp_set_current_user(1);

$failed = 0;
$say    = static function (bool $ok, string $what, string $detail = '') use (&$failed): void {
    printf("  %-4s %s%s\n", $ok ? 'ok' : 'FAIL', $what, $ok || $detail === '' ? '' : ' — ' . $detail);
    $failed += $ok ? 0 : 1;
};

$list = admin_url('admin.php?page=taxmod-lager-modul&module=verkauf&tab=book&s=' . rawurlencode('Buchse 2x20') . '&f%5B3%5D=eBay&orderby=date&order=desc');
$back = admin_url('admin.php?page=taxmod-lager-modul&module=verkauf&tab=book&msg=booked&n=1');

// A POST to admin-post.php, sent from the narrowed list (live.js names it as the referer).
$_SERVER['REQUEST_METHOD'] = 'POST';
$_REQUEST['_wp_http_referer'] = wp_parse_url($list, PHP_URL_PATH) . '?' . wp_parse_url($list, PHP_URL_QUERY);
$went  = (string) apply_filters('wp_redirect', $back, 302);
parse_str((string) wp_parse_url($went, PHP_URL_QUERY), $query);

echo "== zurück zur Liste ==\n";
$say(($query['s'] ?? '') === 'Buchse 2x20', 'the search stays', $went);
$say(($query['f'][3] ?? '') === 'eBay', 'the column filter stays', $went);
$say(($query['orderby'] ?? '') === 'date' && ($query['order'] ?? '') === 'desc', 'the order stays', $went);
$say(($query['msg'] ?? '') === 'booked' && ($query['tab'] ?? '') === 'book', 'the handler\'s own message and tab stay', $went);

echo "\n== Fehlerfall ==\n";
$key = (string) (new ReflectionClassConstant(ListPage::class, 'FAILURE'))->getValue() . get_current_user_id();
set_transient($key, '__lq refused: no stock', 300);
$went = (string) apply_filters('wp_redirect', $back, 302);
$say(str_contains($went, 's=Buchse'), 'a failed act goes back narrowed too', $went);
$say(get_transient($key) === '__lq refused: no stock', 'its message waits for the list it goes to (one request, nothing read it)');
delete_transient($key);

echo "\n== Gegenprobe ==\n";
$other = admin_url('admin.php?page=taxmod-lager-modul&module=lager&msg=x');
$say(apply_filters('wp_redirect', $other, 302) === $other, 'another module keeps its own address');
$own = admin_url('admin.php?page=taxmod-lager-modul&module=verkauf&s=V-1');
$say(apply_filters('wp_redirect', $own, 302) === $own, 'a redirect with a search of its own keeps it');
$_SERVER['REQUEST_METHOD'] = 'GET';
$say(apply_filters('wp_redirect', $back, 302) === $back, 'a GET is left alone');

echo $failed === 0 ? "\nall green\n" : "\n$failed failed\n";
exit($failed === 0 ? 0 : 1);
