<?php declare(strict_types=1);

/**
 * The Awin feed building block (AwinFeedClient, AwinFeedTab) without WordPress: a stubbed option store, a fake transport
 * that answers with the fixture (gzip), the address from a constant. Checks that a first search loads the feed once, a
 * second one reads the kept list only, a failed renewal keeps the old list answering, that no other address than Awin's
 * is asked, that the offers go out under the shop's name, and that the tab joins one Mail Readers registered first.
 */

define('ABSPATH', __DIR__ . '/');
define('DAY_IN_SECONDS', 86400);
define('HOUR_IN_SECONDS', 3600);
define('WP_CONTENT_DIR', sys_get_temp_dir() . '/awin-check-' . getmypid());
define('TAXTEST_FEED_URL', 'https://productdata.awin.com/datafeed/download/apikey/x/fid/1/format/csv/compression/gzip/');

$options = [];
function get_option(string $name, mixed $default = false): mixed { global $options; return $options[$name] ?? $default; }
function update_option(string $name, mixed $value, mixed $autoload = null): bool { global $options; $options[$name] = $value; return true; }
function delete_option(string $name): bool { global $options; unset($options[$name]); return true; }
function wp_mkdir_p(string $dir): bool { return is_dir($dir) || mkdir($dir, 0777, true); }
function sanitize_key(string $key): string { return strtolower((string) preg_replace('/[^a-z0-9_\-]/i', '', $key)); }
function wp_salt(string $scheme = 'auth'): string { return 'salt'; }
if (! function_exists('__')) { function __(string $text, string $domain = 'default'): string { return $text; } }
function add_filter(string $hook, callable $callback, int $priority = 10, int $args = 1): bool { return true; }

$root = dirname(__DIR__, 2);
$autoload = is_readable($root . '/vendor/autoload.php') ? $root . '/vendor/autoload.php' : (string) getenv('TAXMOD_AUTOLOAD');
require $autoload;

use Taxmod\Core\Http\HttpRequest;
use Taxmod\Core\Http\HttpResponse;
use Taxmod\Core\Http\HttpTransport;
use Taxmod\Core\Import\AwinFeedError;
use Taxmod\WordPress\Import\AwinFeedClient;
use Taxmod\WordPress\Import\AwinFeedTab;

final class FakeAwin implements HttpTransport
{
    public array $asked = [];
    public bool $fail = false;

    public function send(HttpRequest $request): HttpResponse
    {
        $this->asked[] = $request->url;

        return $this->fail ? new HttpResponse(500, 'oops', '') : new HttpResponse(200, (string) gzencode((string) file_get_contents(dirname(__DIR__, 2) . '/tests/Core/fixtures/awin/feed.csv')), '');
    }
}

$failed = 0;
$check = static function (string $what, bool $ok) use (&$failed): void {
    $failed += $ok ? 0 : 1;
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
};

$tab    = new AwinFeedTab('shop', 'Shop', 'TAXTEST_FEED_URL', '1.0', static fn (): string => '<p>FEED</p>');
$awin   = new FakeAwin();
$client = new AwinFeedClient('shop', $tab->address(), $awin);
[$offers, $why] = $client->search('BC547C', 'Shop');
$check('first search loads the feed once and finds BC 547C under the shop\'s name', count($awin->asked) === 1 && ($offers[0]['number'] ?? '') === 'BC 547C' && ($offers[0]['merchant'] ?? '') === 'Shop' && $why === null);
$check('only Awin was asked', $awin->asked === [TAXTEST_FEED_URL]);
$check('the kept list counts 3 articles', $client->count() === 3 && $client->age() !== null);
$check('the list folder is closed to the web', is_file(WP_CONTENT_DIR . '/taxmod-awin/.htaccess') && is_file(WP_CONTENT_DIR . '/taxmod-awin/shop.tsv'));
$client->search('LM317T', 'Shop');
$check('a second search reads the kept list only', count($awin->asked) === 1);

$options['taxmod_awin_shop']['at'] = time() - 2 * DAY_IN_SECONDS;
$awin->fail = true;
[$offers, $why] = $client->search('1N4148', 'Shop');
$check('a failed renewal keeps the old list answering and says why', ($offers[0]['number'] ?? '') === '1N 4148' && $why instanceof AwinFeedError && $why->reason === 'refused');

// D-1780 nightly renewal: nothing while the list is fresh; a failure is kept, not thrown; a success clears it.
$awin->fail = false;
$options['taxmod_awin_shop']['at'] = time();
$asked = count($awin->asked);
$client->nightly();
$check('nightly leaves a fresh list alone', count($awin->asked) === $asked);
$options['taxmod_awin_shop']['at'] = time() - 2 * DAY_IN_SECONDS;
$awin->fail = true;
$client->nightly();
$check('a failed night is kept for the settings', ($client->failed()['reason'] ?? '') === 'refused' && count($awin->asked) === $asked + 1);
$awin->fail = false;
$client->nightly();
$check('a good night renews the list and clears the failure', $client->failed() === null && $client->age() !== null && $client->age() < 60);
$check('the nightly hook is named for the module\'s deactivation', AwinFeedTab::nightlyHook('reichelt') === 'taxmod_awin_nightly_reichelt');

$client->forget();
$awin->fail = true;
try {
    $client->search('BC547C', 'Shop');
    $check('without a list a failed load is an error', false);
} catch (AwinFeedError $e) {
    $check('without a list a failed load is an error', $e->reason === 'refused');
}

// Taxmod Mail Readers registers a shop's tab first (Earth-e2e 16.12.: the feed field was missing); the feed joins it.
$reader = new stdClass();
$tabs = $tab->tab(['shop' => ['title' => 'Shop', 'version' => '9.9', 'reader' => $reader, 'guide' => static fn (): string => '<p>MAIL</p>', 'render' => static fn (): string => '', 'save' => static fn (): null => null]]);
$check('the tab of Mail Readers keeps its reader and gets the feed', ($tabs['shop']['reader'] ?? null) === $reader && $tabs['shop']['version'] === '1.0'
    && ($tabs['shop']['guide'])() === '<p>FEED</p><p>MAIL</p>');
$alone = $tab->tab([]);
$check('alone the tab is the module\'s', isset($alone['shop']['render']) && ! isset($alone['shop']['reader']));

// Earth e2e 16.12.: a typed address on the wrong host is refused with its reason, which the settings page shows instead of «Saved.»;
// Awin's own address and an empty field (keep the stored one) are taken.
$check('a wrong host gives the reason, Awin\'s address and an empty field none',
    str_contains((string) AwinFeedTab::refusal('https://example.org/datafeed/x.csv'), 'not an Awin feed download')
    && AwinFeedTab::refusal(TAXTEST_FEED_URL) === null && AwinFeedTab::refusal('') === null);

array_map('unlink', array_filter(glob(WP_CONTENT_DIR . '/taxmod-awin/{,.}*', GLOB_BRACE) ?: [], 'is_file'));
@rmdir(WP_CONTENT_DIR . '/taxmod-awin');
@rmdir(WP_CONTENT_DIR);

echo $failed === 0 ? "awin-feed-check: green\n" : "awin-feed-check: {$failed} red\n";
exit($failed === 0 ? 0 : 1);
