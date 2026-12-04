<?php declare(strict_types=1);
/**
 * Object numbers (D-1703): one table of kind letters, one way to show a number, and no comparison across id spaces.
 *
 * - No source compares the owner of a resolved setting with anything but 0: the owner is a node, an edge or the
 *   installation, and nodes and edges count their ids apart (D-164, D-579) — «owner = this edge» was the fault of 0.2.334;
 *   `setHere` says it. Modeller and every module beside it.
 * - No module writes a kind letter in front of an id by hand (`'P-' . $id`): the letter comes from the registered kind.
 * - With a WordPress path: `ObjectNumber` shows «letter-id» for a registered letter and the bare id for any other, links by
 *   the one link rule, and the stock module registers the kinds of its objects; the list «Nummernkreise» shows each letter once, fixed.
 *
 *     php scripts/dev/object-number-check.php [path/to/wordpress]
 *
 * @see docs/pakete/nummernkreise/nummernkreise.md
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

/**
 * Lines where `fromOwnerId` is compared with anything but the literal 0 (either side, `??` fallbacks allowed).
 *
 * @return list<string>
 */
function ownerComparisons(string $code): array
{
    $hits = [];

    foreach (explode("\n", $code) as $i => $line) {
        if (! str_contains($line, 'fromOwnerId')) {
            continue;
        }

        $after  = preg_match_all('/fromOwnerId\b(?:\s*\?\?\s*0)?\)?\s*(?:===|!==|==|!=)\s*([^\s);&|?]+)/', $line, $a) > 0 ? $a[1] : [];
        $before = preg_match_all('/([^\s(!&|]+)\s*(?:===|!==|==|!=)\s*[^\s=]*fromOwnerId\b/', $line, $b) > 0 ? $b[1] : [];

        foreach ([...$after, ...$before] as $other) {
            if ($other !== '0') {
                $hits[] = ($i + 1) . ': ' . trim($line);
            }
        }
    }

    return $hits;
}

echo "The guard itself\n";
check('«owner === edge id» is found', ownerComparisons('return $wahl->fromOwnerId === $relation->id;') !== []);
check('«edge id === owner» is found', ownerComparisons('if ($relation->id === $s->fromOwnerId) {') !== []);
check('«owner !== 0» passes', ownerComparisons('$x = $s->fromOwnerId !== 0 ? 1 : 2;') === []);
check('«(owner ?? 0) === 0» passes', ownerComparisons('if ((($settings[\'x\'] ?? null)?->fromOwnerId ?? 0) === 0) {') === []);

echo "No comparison across id spaces\n";

$sources = ['wp-taxonomy-modeler' => ROOT . '/src'];

foreach (glob(dirname(realpath(ROOT) ?: ROOT) . '/wp_tax_*', GLOB_ONLYDIR) ?: [] as $dir) {
    $sources[basename($dir)] = $dir . '/src';
}

foreach ($sources as $name => $dir) {
    $hits = [];

    foreach (phpFiles($dir) as $file) {
        foreach (ownerComparisons(withoutComments((string) file_get_contents($file))) as $hit) {
            $hits[] = basename($file) . ':' . $hit;
        }
    }

    check($name . ': the owner of a setting is compared with 0 only, «here» is setHere', $hits === [], implode(' | ', $hits));
}

echo "No kind letter in front of an id by hand\n";

foreach ($sources as $name => $dir) {
    $hits = [];

    foreach (phpFiles($dir) as $file) {
        foreach (explode("\n", withoutComments((string) file_get_contents($file))) as $i => $line) {
            if (preg_match('/[\'"][A-Z]-[\'"]\s*\.\s*\$|\b__\(\s*\'[^\']*\b[A-Z]-%[sd]/', $line) === 1) {
                $hits[] = basename($file) . ':' . ($i + 1);
            }
        }
    }

    check($name, $hits === [], implode(', ', $hits));
}

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '');

if ($wordpress === '' || ! is_file($wordpress . '/wp-load.php')) {
    echo "(no WordPress given: ObjectNumber and the registered kinds are not asked)\n";
} else {
    require $wordpress . '/wp-load.php';
    // No check writes into the owner's model — the bracket rolls everything back at the end.
    require __DIR__ . '/lib/no-write.php';

    echo "One way to show a number\n";
    $extra = static fn (array $kinds): array => $kinds + ['Y' => 'Probe'];
    add_filter('taxmod_label_kinds', $extra, 99);
    $url  = add_query_arg(['page' => 'taxmod'], admin_url('admin.php'));
    $link = \Taxmod\WordPress\Admin\ObjectNumber::link('Y', 4711, $url);
    check('registered letter: «Y-4711»', \Taxmod\WordPress\Admin\ObjectNumber::text('Y', 4711) === 'Y-4711');
    check('unknown letter: the bare id', \Taxmod\WordPress\Admin\ObjectNumber::text('Q', 4711) === '4711');
    check('a link with the code as its text and the word as tooltip', str_contains($link, '>Y-4711') && str_contains($link, 'title="Probe"') && str_contains($link, 'class="taxmod-object-number"'), $link);
    check('the link follows the one link rule', $link === \Taxmod\WordPress\Admin\Link::to($url, 'Y-4711', 'taxmod-object-number', 'Probe'), $link);
    check('without an address no link', ! str_contains(\Taxmod\WordPress\Admin\ObjectNumber::link('Y', 1, ''), '<a '));
    check('the code scans back to the same record', \Taxmod\Core\Printing\ScannedCode::read('Y-4711', array_keys(\Taxmod\WordPress\Printing\LabelKinds::all()))?->record === 4711);
    remove_filter('taxmod_label_kinds', $extra, 99);

    echo "The modules register the kinds of their objects\n";
    $kinds  = array_keys(\Taxmod\WordPress\Printing\LabelKinds::all());
    $owners = ['TaxmodStock\\WordPress\\Plugin' => ['O', 'K', 'M', 'E', 'P', 'W', 'B'], 'TaxmodManufacturing\\WordPress\\Plugin' => ['F'], 'TaxmodSales\\WordPress\\Plugin' => ['V']];

    foreach ($owners as $class => $letters) {
        if (class_exists($class)) {
            check($class . ': ' . implode(', ', $letters), array_diff($letters, $kinds) === [], implode(', ', $kinds));
        } else {
            echo "  (not active: $class)\n";
        }
    }

    check('one letter, one kind', count($kinds) === count(array_unique($kinds)));

    echo "The list «Nummernkreise» under Stammdaten (D-1705)\n";
    $pages = (array) apply_filters('taxmod_logistics_pages', []);
    $page  = array_values(array_filter($pages, static fn (mixed $p): bool => is_array($p) && ($p['slug'] ?? '') === \Taxmod\WordPress\Printing\NumberRangesPage::SLUG))[0] ?? null;
    check('registered as a page in the area «masterdata»', is_array($page) && ($page['area'] ?? '') === 'masterdata');
    $table = \Taxmod\WordPress\Printing\NumberRangesPage::table();
    $rows  = substr_count($table, '<tr data-taxmod-text');
    check('one row per registered letter', $rows === count($kinds), $rows . ' rows, ' . count($kinds) . ' kinds');
    check('every row fixed, the lock with its tooltip', substr_count($table, 'dashicons-lock') === count($kinds) && str_contains($table, 'title="'), (string) substr_count($table, 'dashicons-lock'));
    if (class_exists('TaxmodStock\\WordPress\\Plugin')) {
        $details = (array) apply_filters(\Taxmod\WordPress\Printing\NumberRangesPage::DETAILS_FILTER, []);
        check('the stock names its module and its printed labels', ($details['M']['printed'] ?? null) === true && ($details['W']['printed'] ?? null) === false && is_string($details['O']['module'] ?? null));
    }
}

echo $bad === 0 ? "object-number-check: OK\n" : "object-number-check: $bad FAIL\n";
exit($bad === 0 ? 0 : 1);
