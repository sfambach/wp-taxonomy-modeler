<?php declare(strict_types=1);
/**
 * N27 (2.0): a name rule with its own separators — «Serie · Familie · Nummer · Bauform» with the setting «||_·_» reads
 * «74HCT125 · DIP-14»; without the setting « · » everywhere; an empty part takes the gap before the next one. Against real
 * WordPress, everything written is rolled back.
 *
 *     php scripts/dev/name-separators-check.php [path/to/wordpress]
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

$text  = taxmodSaatKnoten(\Taxmod\Core\Model\Branch::DataTypes, 'Text');
$ic    = static function (string $k) use ($text): array {
    $field = static fn (string $ref, string $name): array => ['op' => 'add_field', 'ref' => $k . $ref, 'node' => '@' . $k, 'target' => $text, 'name' => '__ns ' . $name, 'kind' => 'aggregation'];

    return [
        ['op' => 'create_node', 'ref' => $k, 'name' => '__ns Logik-IC ' . $k, 'parent' => 402],
        $field('serie', 'Serie'), $field('fam', 'Familie'), $field('nr', 'Nummer'), $field('bau', 'Bauform'),
        ['op' => 'set_list', 'node' => '@' . $k, 'attribute' => 'summary_fields', 'members' => ['@' . $k . 'serie', '@' . $k . 'fam', '@' . $k . 'nr', '@' . $k . 'bau']],
        ['op' => 'add_field', 'ref' => $k . 'teil', 'node' => '@plan', 'target' => '@' . $k, 'name' => '__ns Teil ' . $k, 'kind' => 'aggregation'],
        ['op' => 'create_record', 'ref' => $k . 'a', 'node' => '@' . $k, 'values' => ['@' . $k . 'serie' => '74', '@' . $k . 'fam' => 'HCT', '@' . $k . 'nr' => '125', '@' . $k . 'bau' => 'DIP-14']],
        ['op' => 'create_record', 'ref' => $k . 'b', 'node' => '@' . $k, 'values' => ['@' . $k . 'serie' => '74', '@' . $k . 'nr' => '125', '@' . $k . 'bau' => 'DIP-14']],
    ];
};
$refs = taxmodBeispiel([
    ['op' => 'create_node', 'ref' => 'plan', 'name' => '__ns Stückliste', 'parent' => 402],
    ...$ic('plain'),
    ...$ic('joined'),
    ['op' => 'set_setting', 'node' => '@joined', 'attribute' => 'namens_trenner', 'value' => '||_·_'],
]);

$name = static function (string $k, string $record) use ($rendering, $editor, $refs): string {
    $relation = $editor->relationById($refs[$k . 'teil']);
    $id       = $refs[$k . $record];

    return $relation === null ? '' : (string) ($rendering->summaryTextsOf([['relation' => $relation, 'records' => [$id], 'ownWords' => true]])[$refs[$k . 'teil']][$id] ?? '');
};
$check = static function (string $what, string $got, string $want) use (&$bad): void {
    printf("  %s %s: «%s»%s\n", $got === $want ? 'ok  ' : 'FAIL', $what, $got, $got === $want ? '' : " (want «{$want}»)");
    $bad += $got === $want ? 0 : 1;
};

$check('without separators', $name('plain', 'a'), '74 · HCT · 125 · DIP-14');
$check('with «||_·_»', $name('joined', 'a'), '74HCT125 · DIP-14');
$check('with «||_·_», without family', $name('joined', 'b'), '74125 · DIP-14');

exit($bad === 0 ? 0 : 1);
