<?php declare(strict_types=1);
/**
 * A variant's name is its parent's name and the words of its own «Je Variante» fields (D-1482) — but a field marked «nicht_im_namen» at
 * its use site stays out (Stefan 30.12.2026: «Herkunft nie im Namen»; the ZIF sockets read «… · abgeleitet · 3M · DIP-24»).
 *
 *     php scripts/dev/variant-name-check.php [path/to/wordpress]
 *
 * ```mermaid
 * flowchart LR
 *   A["parent: name rule"] --> V["variant: Bauform + Herkunft"]
 *   V --> N["name: parent · DIP-24 · abgeleitet"]
 *   N --> S["Herkunft «nicht_im_namen»"] --> M["name: parent · DIP-24"]
 * ```
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: null;

if ($root === null) {
    $dir = getcwd();
    while ($dir !== '' && ! is_readable($dir . '/wp-load.php')) {
        $up  = dirname($dir);
        $dir = $up === $dir ? '' : $up;
    }
    $root = $dir;
}

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Cannot find wp-load.php. Pass the WordPress folder as the first argument.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';

require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Taxmod\Core\Model\Type\TextType;
use Taxmod\Core\Service\SummaryWriter;
use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;

global $wpdb;
$ok  = 0;
$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $ok, $bad;

    if ($passed) {
        $ok++;
        echo "  OK   $what\n";

        return;
    }

    $bad++;
    echo "  FAIL $what" . ($detail !== '' ? " — $detail" : '') . "\n";
}

if (! function_exists('wp_get_ability')) {
    echo "  SKIP this WordPress has no Abilities API\n";
    exit(0);
}

$admin = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
wp_set_current_user((int) ($admin[0] ?? 1));

$apply = static fn (array $changes): mixed => wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => $changes]);
$text  = (new WpdbNodeRepository())->byImplementations([TextType::class])[TextType::class]?->id ?? 0;
$why   = static fn (mixed $answer): string => is_wp_error($answer) ? $answer->get_error_message() : 'accepted';
$name  = static function (int $record, int $field): string {
    $shown = (new ModelDoor())->records((int) get_option('__vn_node'));

    return (string) (($shown[$record][$field] ?? [''])[0] ?? '');
};

echo "Variant name (D-1482) and «nicht_im_namen»\n";

$built = $apply([
    ['op' => 'create_node', 'ref' => 'g', 'name' => '__vn Sockel', 'parent' => 402],
    ['op' => 'add_field', 'ref' => 'name', 'node' => '@g', 'target' => $text, 'name' => '__vn Name', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'art', 'node' => '@g', 'target' => $text, 'name' => '__vn Art', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'form', 'node' => '@g', 'target' => $text, 'name' => '__vn Bauform', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'herkunft', 'node' => '@g', 'target' => $text, 'name' => '__vn Herkunft', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'von', 'node' => '@g', 'target' => '@g', 'name' => '__vn Variante von', 'kind' => 'aggregation'],
    ['op' => 'set_addons', 'node' => $text, 'field' => '@name', 'addons' => [['name' => 'variant']]],
    ['op' => 'set_addons', 'node' => $text, 'field' => '@form', 'addons' => [['name' => 'variant']]],
    ['op' => 'set_addons', 'node' => $text, 'field' => '@herkunft', 'addons' => [['name' => 'variant']]],
    ['op' => 'set_addons', 'node' => '@g', 'field' => '@von', 'addons' => [['name' => 'variant_of']]],
    ['op' => 'set_list', 'node' => '@g', 'field' => '@name', 'attribute' => 'summary_fields', 'members' => ['@art']],
    ['op' => 'create_record', 'ref' => 'p', 'node' => '@g', 'values' => ['@art' => 'Nullkraft']],
    ['op' => 'create_record', 'ref' => 'v', 'node' => '@g', 'values' => ['@von' => '@p', '@form' => 'DIP-24', '@herkunft' => 'abgeleitet']],
]);

check('a parent with a name rule and a variant with Bauform and Herkunft', is_array($built), $why($built));

if (! is_array($built)) {
    echo "\n$ok ok, $bad failed\n";
    exit(1);
}

$r = $built['refs'];
update_option('__vn_node', (int) $r['g'], false);
$rewrite = static fn (): mixed => $apply([['op' => 'set_values', 'record' => (string) $r['v'], 'values' => [(string) $r['name'] => 'x']]]);

$rewrite();
$before = $name((int) $r['v'], (int) $r['name']);
check('without the setting the variant\'s own words come after the parent\'s name', str_contains($before, 'Nullkraft') && str_contains($before, 'DIP-24') && str_contains($before, 'abgeleitet'), $before);

$set = $apply([['op' => 'set_setting', 'node' => $text, 'field' => (string) $r['herkunft'], 'attribute' => SummaryWriter::NOT_IN_NAME, 'value' => 'true']]);
check('the setting «nicht_im_namen» is taken at the field', is_array($set), $why($set));

$rewrite();
$after = $name((int) $r['v'], (int) $r['name']);
check('with it the Herkunft stays out, the Bauform stays in', str_contains($after, 'Nullkraft') && str_contains($after, 'DIP-24') && ! str_contains($after, 'abgeleitet'), $after);

delete_option('__vn_node');
echo "\n$ok ok, $bad failed\n";
exit($bad === 0 ? 0 : 1);
