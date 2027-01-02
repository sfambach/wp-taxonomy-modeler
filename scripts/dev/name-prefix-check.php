<?php declare(strict_types=1);
/**
 * A record named after its holder (D-903) with the setting «namens_vorsatz» «Rev_» at its node: «__np Board · Rev 1»; a word that
 * already begins with it stays («Rev 5»); without the setting as before; a revision without a version is named by its holder alone. Against real WordPress, everything written is rolled back.
 *
 *     php scripts/dev/name-prefix-check.php [path/to/wordpress]
 */
$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '');

if ($wordpress === '' || ! is_readable(rtrim($wordpress, '/') . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require rtrim($wordpress, '/') . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/lib/beispiel.php';

use Taxmod\WordPress\Plugin;

wp_set_current_user(1);
$bad = 0;

$rc     = new ReflectionClass(Plugin::class);
$plugin = $rc->newInstanceWithoutConstructor();
$rc->getProperty('file')->setValue($plugin, dirname(__DIR__, 2) . '/wp-taxonomy-modeler.php');
$screen = $plugin->screen();
/** @var \Taxmod\Core\Service\Rendering $rendering */
$rendering = (new ReflectionProperty($screen, 'rendering'))->getValue($screen);
/** @var \Taxmod\Core\Service\ModelEditor $editor */
$editor = (new ReflectionProperty($screen, 'editor'))->getValue($screen);

$text = taxmodSaatKnoten(\Taxmod\Core\Model\Branch::DataTypes, 'Text');
$shape = static function (string $k) use ($text): array {
    return [
        ['op' => 'create_node', 'ref' => $k . 'rev', 'name' => '__np Revision ' . $k, 'parent' => 402],
        ['op' => 'add_field', 'ref' => $k . 'ver', 'node' => '@' . $k . 'rev', 'target' => $text, 'name' => '__np Version', 'kind' => 'aggregation'],
        ['op' => 'create_node', 'ref' => $k . 'board', 'name' => '__np Board ' . $k, 'parent' => 402],
        ['op' => 'add_field', 'ref' => $k . 'name', 'node' => '@' . $k . 'board', 'target' => $text, 'name' => '__np Name', 'kind' => 'aggregation'],
        ['op' => 'add_field', 'ref' => $k . 'halt', 'node' => '@' . $k . 'board', 'target' => '@' . $k . 'rev', 'name' => '__np Rev', 'kind' => 'aggregation'],
        ['op' => 'create_node', 'ref' => $k . 'pcb', 'name' => '__np Platine ' . $k, 'parent' => 402],
        ['op' => 'add_field', 'ref' => $k . 'fuer', 'node' => '@' . $k . 'pcb', 'target' => '@' . $k . 'rev', 'name' => '__np für Revision', 'kind' => 'aggregation'],
        ['op' => 'create_record', 'ref' => $k . 'r1', 'node' => '@' . $k . 'rev', 'values' => ['@' . $k . 'ver' => '1']],
        ['op' => 'create_record', 'ref' => $k . 'r5', 'node' => '@' . $k . 'rev', 'values' => ['@' . $k . 'ver' => 'Rev 5']],
        ['op' => 'create_record', 'ref' => $k . 'b1', 'node' => '@' . $k . 'board', 'values' => ['@' . $k . 'name' => '__np ESP ' . $k, '@' . $k . 'halt' => '@' . $k . 'r1']],
        ['op' => 'create_record', 'ref' => $k . 'b5', 'node' => '@' . $k . 'board', 'values' => ['@' . $k . 'name' => '__np Cart ' . $k, '@' . $k . 'halt' => '@' . $k . 'r5']],
        // A revision without a version yet: named by its holder alone, never «Rev #id».
        ['op' => 'create_record', 'ref' => $k . 'r0', 'node' => '@' . $k . 'rev'],
        ['op' => 'create_record', 'ref' => $k . 'b0', 'node' => '@' . $k . 'board', 'values' => ['@' . $k . 'name' => '__np A500 ' . $k, '@' . $k . 'halt' => '@' . $k . 'r0']],
    ];
};
$refs = taxmodBeispiel([
    ...$shape('plain'),
    ...$shape('rev'),
    ['op' => 'set_setting', 'node' => '@revrev', 'attribute' => 'namens_vorsatz', 'value' => 'Rev_'],
]);

foreach (['plain', 'rev'] as $k) {
    $editor->setUnique($refs[$k . 'board'], $refs[$k . 'halt'], true);
}

$word = static function (string $k, string $record) use ($rendering, $editor, $refs): string {
    $relation = $editor->relationById($refs[$k . 'fuer']);
    $id       = $refs[$k . $record];

    return $relation === null ? '' : (string) ($rendering->summaryTextsOf([['relation' => $relation, 'records' => [$id], 'ownWords' => true]])[$refs[$k . 'fuer']][$id] ?? '');
};
$check = static function (string $what, string $got, string $want) use (&$bad): void {
    printf("  %s %s: «%s»%s\n", $got === $want ? 'ok  ' : 'FAIL', $what, $got, $got === $want ? '' : " (want «{$want}»)");
    $bad += $got === $want ? 0 : 1;
};

$check('without prefix', $word('plain', 'r1'), '__np ESP plain · 1');
$check('with «Rev_»', $word('rev', 'r1'), '__np ESP rev · Rev 1');
$check('with «Rev_», word begins with it', $word('rev', 'r5'), '__np Cart rev · Rev 5');
$check('without version, with «Rev_»', $word('rev', 'r0'), '__np A500 rev');
$check('without version, without prefix', $word('plain', 'r0'), '__np A500 plain');

exit($bad === 0 ? 0 : 1);
