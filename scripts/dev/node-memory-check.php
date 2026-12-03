<?php declare(strict_types=1);

/**
 * Knoten aus dem einen Lesen eines Zeichenlaufs ([D-1644](../../docs/NewConcept/90-decision-log.md), S2): byIds, Kinder,
 * sichtbare Kinder und Teilbaum antworten im Gedächtnis dasselbe wie ausserhalb — in derselben Reihenfolge — und ohne eine
 * weitere Anweisung, sobald alle Knoten einmal gelesen sind.
 *
 *     php scripts/dev/node-memory-check.php
 */

define('WP_ADMIN', true);
define('WP_USE_THEMES', false);

require (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress') . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

wp_set_current_user(1);

use Taxmod\WordPress\Persistence\Query;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;

$failed = 0;
$say    = static function (bool $ok, string $what) use (&$failed): void {
    printf("  %-4s %s\n", $ok ? 'ok' : 'FAIL', $what);
    $failed += $ok ? 0 : 1;
};

$model = (int) get_option('taxmod_branch_model_id', 0);
$repo  = new WpdbNodeRepository();
$root  = $model > 0 ? $repo->find($model) : null;

if ($root === null) {
    $say(false, 'Gerüst fehlt (Model)');
    exit(1);
}

$shape = static fn (array $nodes): array => array_map(static fn ($n): array => [$n->id, $n->name, $n->path, $n->parentNodeId, $n->hide], $nodes);
$ask   = static function (WpdbNodeRepository $r) use ($root, $shape): array {
    $children = $r->childrenOf($root);
    $ids      = array_map(static fn ($n): int => $n->id, $children);

    return [
        'Kinder'          => $shape($children),
        'sichtbare Kinder' => array_map($shape, $r->visibleChildrenOf([$root->id, ...$ids])),
        'Teilbaum'        => $shape($r->subtreeOf($root)),
        'nach Ids'        => $shape(array_values(array_filter(array_map(static fn (int $id) => $r->byIds([$id, $root->id])[$id] ?? null, $ids)))),
    ];
};

echo "Knoten im Gedächtnis\n";

$aussen = $ask(new WpdbNodeRepository());
[$innen, $weitere] = Query::remembering(static function () use ($ask): array {
    $r = new WpdbNodeRepository();
    $r->find(1);
    $vorher = $GLOBALS['wpdb']->num_queries;
    $antwort = $ask($r);

    return [$antwort, $GLOBALS['wpdb']->num_queries - $vorher];
});

foreach ($aussen as $was => $erwartet) {
    $say($innen[$was] === $erwartet, $was . ': im Gedächtnis dieselbe Antwort in derselben Reihenfolge (' . count($erwartet) . ')');
}

$say($weitere === 0, 'nach dem einen Lesen aller Knoten keine weitere Anweisung (' . $weitere . ')');

// D-1644 S2: settings rows and objects from one read each while a page is drawn — the same answer, no wave per preload.
echo "\nEinstellungen im Gedächtnis\n";

$settings = new \Taxmod\WordPress\Persistence\WpdbSettingsRepository();
$knoten   = array_map(static fn ($n): int => $n->id, array_slice($repo->subtreeOf($root), 0, 60));
$frage    = static function (\Taxmod\WordPress\Persistence\WpdbSettingsRepository $s) use ($knoten): array {
    $zeilen  = $s->valuesOfNodes($knoten);
    $objekte = array_values(array_unique(array_filter(array_map(static fn ($v): ?int => $v->valueObjectId, array_merge([], ...array_values($zeilen))))));
    $form    = static fn (array $by): array => array_map(static fn (array $rows): array => array_map(static fn ($v): array => [$v->id, $v->klasse, $v->attribut, $v->position, $v->valueObjectId], $rows), $by);

    return [$form($zeilen), $form($s->valuesOfObjects($objekte)), (static function (array $o): array {
        ksort($o); // the objects come keyed by id; neither read promises an order

        return array_map(static fn ($x): array => [$x->id, $x->klasse], $o);
    })($s->objectsByIds($objekte))];
};
$draussen = $frage($settings);
[$drinnen, $mehr] = Query::remembering(static function () use ($frage, $settings, $knoten): array {
    $erste  = $frage($settings);
    $vorher = $GLOBALS['wpdb']->num_queries;
    $settings->valuesOfNodes(array_reverse($knoten));
    $frage(new \Taxmod\WordPress\Persistence\WpdbSettingsRepository());

    return [$erste, $GLOBALS['wpdb']->num_queries - $vorher];
});
$say($drinnen === $draussen && $draussen[0] !== [], 'Zeilen je Knoten, je Objekt und die Objekte: im Gedächtnis dieselbe Antwort in derselben Reihenfolge');
$say($mehr === 0, 'weitere Fragen nach Einstellungen lesen nichts mehr (' . $mehr . ' Anweisungen)');

exit($failed > 0 ? 1 : 0);
