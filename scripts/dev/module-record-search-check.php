<?php declare(strict_types=1);

/**
 * A record chooser on a module's form finds its search addresses (D-958, D-1587).
 *
 *     php scripts/dev/module-record-search-check.php [path/to/wordpress]
 *
 * ⚠️ **Stefan 30.11.: «material zuordnung funktioniert nicht»** — since D-1587 a field with 500 records or more searches instead of
 * loading; the script read the addresses only from the model page's `#taxmod-words`, which a module page does not have, so the
 * sales dialog «Material zuordnen» found nothing and its tree did not open. The module carrier now carries them too.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
// ⚠️ **No check writes into the owner's model** — the bracket rolls everything back at the end.
require __DIR__ . '/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\WordPress\Admin\NodesScreen;
use Taxmod\WordPress\Admin\RecordPick;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

$traeger = RecordPick::words();

foreach (['data-record-search', 'data-record-nodes', 'data-record-branch', 'data-record-create'] as $attribut) {
    $pruefe(str_contains($traeger, $attribut . '="http'), "the module carrier has {$attribut}");
}

$pruefe(str_contains($traeger, 'class="taxmod-pick-words"') && ! str_contains($traeger, 'id="taxmod-words"'), 'the module carrier is no second #taxmod-words');
$pruefe(RecordPick::words() === '', 'the carrier is drawn once per page');
$pruefe(str_contains(NodesScreen::wordAttributes(), 'action=' . NodesScreen::RECORD_SEARCH_ACTION), 'model page and module carrier share one source of the addresses');

$skript = (string) file_get_contents(__DIR__ . '/../../assets/admin.js');

$pruefe(substr_count($skript, "getElementById( 'taxmod-words' )") === 1, 'admin.js reads the carrier in one place only (worteTraeger)');
$pruefe(str_contains($skript, ".taxmod-pick-words[data-record-search]"), 'admin.js falls back to the module carrier');

echo $fehler === 0 ? "module-record-search-check: all ok\n" : "module-record-search-check: {$fehler} failed\n";
exit($fehler === 0 ? 0 : 1);
