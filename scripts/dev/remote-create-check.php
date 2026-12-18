<?php declare(strict_types=1);

/**
 * F26b: a chooser that searches (500 records or more, D-1587) creates a record in its tree dialog, like the one in the page (D-1171).
 *
 *     php scripts/dev/remote-create-check.php [path/to/wordpress]
 *
 * ⚠️ **Stefan 18.12.: «wir müssen Materialien anlegen können, was wir aktuell nicht können»** — material fields live have far more
 * than 500 records; their tree dialog offered no way to create one, only the static dialog did.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\Core\Description\RecordPicker;
use Taxmod\WordPress\Admin\NodesScreen;
use Taxmod\WordPress\Draw\EdgeDrawer;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

$worte = ['search' => 'Search', 'tree' => 'Show the tree', 'clear' => 'Remove'];
$mit   = (new EdgeDrawer())->draw(RecordPicker::bySearch('f', '', null, '', null, $worte, browse: ['create' => 'Create «%s»', 'new' => 'Create new']));
$ohne  = (new EdgeDrawer())->draw(RecordPicker::bySearch('f', '', null, '', null, $worte));
$voll  = (new EdgeDrawer())->draw(RecordPicker::bySearch('f', '', 7, 'Seven', null, $worte, browse: ['create' => 'Create «%s»', 'new' => 'Create new']));

$pruefe(str_contains($mit, 'taxmod-record-browse-create') && str_contains($mit, 'data-browse-create="Create «%s»"'), 'a chooser that may create shows the «+» beside the tree and carries the word');
$pruefe(! str_contains($ohne, 'taxmod-record-browse-create') && ! str_contains($ohne, 'data-browse-create'), 'a chooser that may not create (e.g. a module\'s stock choice) has no «+»');
$pruefe((bool) preg_match('/taxmod-record-browse-create" hidden/', $voll), 'with a record chosen the «+» hides like the tree button');
$pruefe(str_contains(NodesScreen::wordAttributes(), 'data-create-where="'), 'the carrier says where the record goes when no group is chosen');

$skript = (string) file_get_contents(__DIR__ . '/../../assets/admin.js');

$pruefe(str_contains($skript, 'function fernAnlegen( dialog )'), 'admin.js creates in the tree dialog of a chooser that searches');
$pruefe(substr_count($skript, 'fernAnlegen( dialog );') >= 3, 'the create button follows the search, the node click and the «+»');
$pruefe(str_contains($skript, "wahl.getAttribute( 'data-browse-choose' ) === 'stock'"), 'no create where a stock place is chosen');

echo $fehler === 0 ? "remote-create-check: all ok\n" : "remote-create-check: {$fehler} failed\n";
exit($fehler === 0 ? 0 : 1);
