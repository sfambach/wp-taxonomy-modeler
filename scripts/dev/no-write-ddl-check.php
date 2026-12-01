<?php declare(strict_types=1);
/**
 * Die Klammer meldet ein implizites Commit rot, statt still durchzulaufen (Prüftor 2026-12-01).
 *
 *     php scripts/dev/no-write-ddl-check.php [path/to/wordpress]
 *
 * Startet sich selbst dreimal unter `lib/no-write.php`: mit einem `CREATE TABLE` (muss rot enden und es nennen), mit einer
 * temporären Tabelle und mit einem gewöhnlichen Schreiben (beide müssen durchlaufen). Die Probetabelle des ersten Falls
 * ist wirklich angelegt, weil das `CREATE TABLE` sie bestätigt — der Lauf räumt sie danach ab.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$fall      = getenv('TAXMOD_KLAMMER_FALL') ?: '';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';

global $wpdb;
$probe = $wpdb->prefix . 'taxmod_klammer_probe';

if ($fall !== '') {
    require __DIR__ . '/lib/no-write.php';

    match ($fall) {
        'ddl'       => $wpdb->query("CREATE TABLE {$probe} (id INT)"),
        'temporary' => $wpdb->query("CREATE TEMPORARY TABLE {$probe}_tmp (id INT)"),
        default     => $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", '__taxmod_klammer_probe', '1')),
    };

    exit(0);
}

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    echo ($gut ? '  OK   ' : '  FAIL ') . $was . "\n";
    $fehler += $gut ? 0 : 1;
};

$lauf = static function (string $fall) use ($wordpress): array {
    $befehl = 'TAXMOD_KLAMMER_FALL=' . $fall . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($wordpress) . ' 2>&1';
    exec($befehl, $ausgabe, $code);

    return [$code, implode("\n", $ausgabe)];
};

[$code, $text] = $lauf('ddl');
$wpdb->query("DROP TABLE IF EXISTS {$probe}");
$pruefe($code === 1 && str_contains($text, 'ROT') && str_contains($text, 'CREATE TABLE'), "ein CREATE TABLE in der Klammer endet rot und wird genannt (rc {$code})");

[$code, $text] = $lauf('temporary');
$pruefe($code === 0, "eine temporäre Tabelle schliesst nichts und läuft durch (rc {$code}) {$text}");

[$code, $text] = $lauf('write');
$pruefe($code === 0, "gewöhnliches Schreiben läuft durch (rc {$code}) {$text}");
$pruefe($wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", '__taxmod_klammer_probe')) === '0', 'und überlebt den Lauf nicht');

echo $fehler === 0 ? "no-write-ddl-check: grün\n" : "no-write-ddl-check: {$fehler} rot\n";
exit($fehler === 0 ? 0 : 1);
