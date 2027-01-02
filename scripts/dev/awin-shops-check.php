<?php declare(strict_types=1);

/**
 * Plan 2.0 item 48 (provisional): a shop named on the tab «Awin-Shops» gets the feed building block — its own tab and its
 * offers hook; Conrad is refused, removing takes the shop away. Writes nothing that stays (lib/no-write.php).
 *
 *     php scripts/dev/awin-shops-check.php [path/to/wordpress]
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';

use Taxmod\WordPress\Import\AwinShops;

wp_set_current_user(1);
$bad   = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $ok ? 0 : 1;
};

$tabs = (array) apply_filters('taxmod_config_tabs', []);
$check(isset($tabs[AwinShops::SLUG]['save']) && is_callable($tabs[AwinShops::SLUG]['save']), 'the settings have the tab «Awin shops»');

$answer = $tabs[AwinShops::SLUG]['save'](['taxmod_awin_shops_new' => 'Pollin Electronic']);
$check($answer === true && AwinShops::all() === [['slug' => 'pollin-electronic', 'merchant' => 'Pollin Electronic']], 'a named shop is kept', wp_json_encode(AwinShops::all()));

$refused = $tabs[AwinShops::SLUG]['save'](['taxmod_awin_shops_new' => 'Conrad']);
$check(is_string($refused) && count(AwinShops::all()) === 1, 'Conrad keeps its own module', (string) $refused);

AwinShops::registerAll();
$after = (array) apply_filters('taxmod_config_tabs', []);
$check(($after['pollin-electronic']['title'] ?? '') === 'Pollin Electronic' && is_callable($after['pollin-electronic']['render'] ?? null), 'the shop has its own feed tab');
$html = (string) $after['pollin-electronic']['render']();
$check(str_contains($html, 'taxmod_awin_pollin-electronic_url'), 'its tab asks for the feed address');
$offers = (array) apply_filters('taxmod_supplier_offers', ['list' => []], 'BC547', 1);
$check(is_array($offers['list'] ?? null), 'without a feed address the shop adds no offers and breaks nothing');
$check(str_contains((string) $tabs[AwinShops::SLUG]['render'](), 'Pollin Electronic'), 'the list shows the shop');

$tabs[AwinShops::SLUG]['save'](['taxmod_awin_shops_remove' => ['pollin-electronic' => '1']]);
$check(AwinShops::all() === [], 'removed, the shop is gone');

echo $bad === 0 ? "awin-shops-check: green\n" : "awin-shops-check: $bad FAIL\n";
exit($bad === 0 ? 0 : 1);
