<?php declare(strict_types=1);
/**
 * Label kinds belong to the modules (D-1632): the modeller names no kind letter of its own, and no module beside it names
 * the removed `LabelPrefix` — an old module on the new modeller would fail at that class. With a WordPress path it also
 * asks the filter: the stock module registers place, box, material, copy and lot.
 *
 *     php scripts/dev/label-kinds-check.php [path/to/wordpress]
 *
 * @see docs/pakete/etikettenarten/umzug.md
 */

const ROOT = __DIR__ . '/../..';

$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $bad;
    echo ($passed ? '  OK   ' : '  FAIL ') . $what . ($passed || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $passed ? 0 : 1;
}

/** @return list<string> */
function phpFiles(string $dir): array
{
    if (! is_dir($dir)) {
        return [];
    }

    $out = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php') {
            $out[] = $file->getPathname();
        }
    }

    sort($out);

    return $out;
}

function withoutComments(string $code): string
{
    $out = '';

    foreach (token_get_all($code) as $token) {
        $out .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]) : $token;
    }

    return $out;
}

echo "The modeller knows no label kind\n";

$named = [];

foreach (phpFiles(ROOT . '/src') as $file) {
    $code = withoutComments((string) file_get_contents($file));

    if (preg_match('/\bLabelPrefix\b|__\(\s*\'(?:Storage place|Stock lot)\'/', $code) === 1) {
        $named[] = substr($file, strlen(ROOT) + 1);
    }
}

check('no LabelPrefix and no kind word in src/', $named === [], implode(', ', $named));

echo "No module beside it names the removed class\n";

foreach (glob(dirname(realpath(ROOT) ?: ROOT) . '/wp_tax_*', GLOB_ONLYDIR) ?: [] as $dir) {
    $hits = [];

    foreach (phpFiles($dir . '/src') as $file) {
        if (str_contains(withoutComments((string) file_get_contents($file)), 'Core\\Printing\\LabelPrefix')) {
            $hits[] = substr($file, strlen($dir) + 1);
        }
    }

    check(basename($dir), $hits === [], implode(', ', $hits));
}

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '');

if ($wordpress !== '' && is_file($wordpress . '/wp-load.php')) {
    echo "The stock module registers its kinds\n";
    require $wordpress . '/wp-load.php';
    // No check writes into the owner's model — the bracket rolls everything back at the end.
    require __DIR__ . '/lib/no-write.php';
    $kinds = \Taxmod\WordPress\Printing\LabelKinds::all();
    check('O, K, M, E, P registered', array_diff(['O', 'K', 'M', 'E', 'P'], array_keys($kinds)) === [], implode(', ', array_keys($kinds)));
} else {
    echo "(no WordPress given: the filter is not asked)\n";
}

echo $bad === 0 ? "label-kinds-check: OK\n" : "label-kinds-check: $bad FAIL\n";
exit($bad === 0 ? 0 : 1);
