<?php declare(strict_types=1);

/**
 * Das Seitenzeit-Protokoll ([D-1476](../../docs/NewConcept/90-decision-log.md)): was es festhält, was nicht, und dass ein Wächterlauf es nicht füllt.
 *
 *     php scripts/dev/page-times-check.php
 *
 * Sein Wort 2026-11-19: «dass du das mal mitloggst, vielleicht für jede Seite. Dann kann ich dir das schicken, dann musst du
 * nicht messen.»
 */

define('WP_ADMIN', true);
define('WP_USE_THEMES', false);

require (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress') . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

wp_set_current_user(1);

use Taxmod\Core\Service\PageTimes;
use Taxmod\WordPress\Admin\PageTimesLog;

$failed = 0;

$say = static function (bool $ok, string $what) use (&$failed): void {
    printf("  %-4s %s\n", $ok ? 'ok' : 'FAIL', $what);

    if (! $ok) {
        ++$failed;
    }
};

echo "Was festgehalten wird\n";

$get = ['page' => 'taxmod-logistik', 'tab' => 'arrived', 's' => 'geheimes Suchwort', 'taxmod_open_record' => '4711', 'order' => '815', 'user' => '1'];

$say(PageTimesLog::subject(true, $get, $get) === 'taxmod-logistik/arrived', 'eine Seite heisst page/tab — Suchwort, Satz-Id und Bestellung bleiben draussen');
$say(PageTimesLog::subject(true, ['page' => 'taxmod'], []) === 'taxmod', 'ohne Reiter nur die Seite');
$carried = ['page' => 'taxmod', 'tab' => 'x', 'taxmod_node' => '149000102677', 's' => 'geheimes Suchwort', 'group' => '77', 'order' => '815', '_wpnonce' => 'abc', '4711' => '1', 'Feld-9' => '1', 'pick' => ['76688', '76697']];
$names   = PageTimesLog::switches($carried);
$say($names === 'group,order,pick,s,taxmod_node', 'die Schalter eines Aufrufs sind die Namen seiner Parameter, sortiert — ohne page, tab und Nonce, ohne Namen mit Ziffern (' . $names . ')');
$say(! str_contains($names, 'geheim') && ! str_contains($names, '149000102677') && ! str_contains($names, '815') && ! str_contains($names, '76688') && ! str_contains($names, '77'), 'kein Wert, keine Id, kein Suchwort steht in den Schaltern');
$say(count(explode(',', PageTimesLog::switches(array_fill_keys(range('a', 'z'), '1')))) === 8, 'höchstens acht Namen');
$say(PageTimesLog::switches(['page' => 'taxmod']) === '', 'ohne Schalter nichts');
$say(PageTimesLog::subject(true, ['page' => 'taxmod-lager-kontakte', 'tab' => '149000102677'], []) === 'taxmod-lager-kontakte' && PageTimesLog::subject(true, ['page' => 'taxmod-x', 'tab' => 'satz-13'], []) === 'taxmod-x', 'ein Reiter mit Ziffern ist eine Satz-Id und bleibt draussen');
$say(PageTimesLog::subject(true, [], ['action' => 'taxmod_fragment', 'record' => '9']) === 'action:taxmod_fragment', 'ein Nachladen oder Formular heisst action:…');
$say(PageTimesLog::subject(true, ['page' => 'taxmod-lager-cockpit', 'area' => 'lager', 'group' => '77'], []) === 'taxmod-lager-cockpit:lager', 'der Bereich des Cockpits unterscheidet als Wort');
$say(PageTimesLog::subject(true, ['page' => 'taxmod-lager-cockpit', 'area' => '4711'], []) === 'taxmod-lager-cockpit', 'ein Bereich mit Ziffern bleibt draussen');
$say(PageTimesLog::subject(true, [], ['action' => 'taxmod_node', 'do' => 'save_page', 'id' => '5']) === 'action:taxmod_node:save_page' && PageTimesLog::subject(true, [], ['action' => 'taxmod_node', 'do' => ['add_field' => '1']]) === 'action:taxmod_node:add_field', 'die Knoten-Aktion nennt ihr Wort, auch als Schlüssel des Knopfs');
$say(PageTimesLog::subject(true, [], ['action' => 'taxmod_node', 'do' => ['42' => '1']]) === 'action:taxmod_node' && PageTimesLog::subject(true, [], ['action' => 'taxmod_node', 'do' => 'x 9']) === 'action:taxmod_node', 'was kein Wort ist, bleibt draussen');
$say(PageTimesLog::subject(true, ['page' => 'plugins'], ['action' => 'heartbeat']) === null, 'eine fremde Seite wird nicht mitgeschrieben');
$say(PageTimesLog::subject(false, $get, $get) === null, 'ausserhalb der Verwaltung wird nichts mitgeschrieben');
$say(PageTimesLog::subject(true, ['page' => ['taxmod']], []) === null, 'ein Feld statt eines Wortes zählt nicht');

echo "\nEin Wächterlauf schreibt nicht mit\n";

$_GET     = ['page' => 'taxmod'];
$_REQUEST = $_GET;
$before   = PageTimesLog::entries();

PageTimesLog::record();
$say(PageTimesLog::entries() === $before, 'record() lässt den Ring in einem Wächterlauf, wie er war');
$say(has_action('shutdown', [PageTimesLog::class, 'record']) !== false, 'das Mitschreiben hängt am Ende der Anfrage');

echo "\nDer Ring\n";

delete_option(PageTimesLog::OPTION);
PageTimesLog::write('taxmod-probe/a');
PageTimesLog::write('taxmod-probe/a');

$entries = PageTimesLog::entries();
$last    = $entries[count($entries) - 1] ?? [];

$say(count($entries) === 2, 'ein Aufruf ist ein Eintrag');
$say(array_keys($last) === ['t', 'p', 'ms', 'q', 'mb', 'o', 'b', 'r', 'h', 'd', 's'], 'ein Eintrag trägt genau t, p, ms, q, mb, o, b, r, h, d, s');
$say(is_int($last['d']) && is_int($last['s']) && $last['d'] >= 0 && $last['d'] <= $last['ms'] && $last['s'] <= $last['ms'], 'd und s sind Millisekunden in der Datenbank und nie mehr als der ganze Aufruf (Nachtrag D-1482)');
$say(array_filter($last, 'is_int') === array_diff_key($last, ['p' => 1]) && $last['p'] === 'taxmod-probe/a', 'alles ausser der Seite ist eine Zahl');
$say(! str_contains((string) wp_json_encode($entries), (string) wp_get_current_user()->user_login), 'kein Benutzername im Ring');

$autoload = (string) $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", PageTimesLog::OPTION));

$say(in_array($autoload, ['no', 'off', 'auto-off'], true), 'die Option wird nicht bei jeder Anfrage mitgeladen (autoload ' . $autoload . ')');

update_option(PageTimesLog::OPTION, array_fill(0, PageTimes::KEEP, $last), false);
PageTimesLog::write('taxmod-probe/b');

$entries = PageTimesLog::entries();

$say(count($entries) === PageTimes::KEEP && $entries[PageTimes::KEEP - 1]['p'] === 'taxmod-probe/b', 'der Ring bleibt bei ' . PageTimes::KEEP . ' und behält den neuesten');
$say(strlen((string) maybe_serialize($entries)) < 38000, 'ein voller Ring bleibt unter 38 KB — drei Zahlen mehr je Eintrag seit D-1482, zwei weitere (d, s) mit dem Nachtrag (' . strlen((string) maybe_serialize($entries)) . ' Bytes)');

$kept = PageTimesLog::entries();
PageTimesLog::write('taxmod-probe/c', 'group,order,pick,s,taxmod_node');
$entries = PageTimesLog::entries();
$with    = $entries[count($entries) - 1] ?? [];
$say(($with['a'] ?? null) === 'group,order,pick,s,taxmod_node' && array_keys($with) === ['t', 'p', 'ms', 'q', 'mb', 'o', 'b', 'r', 'h', 'd', 's', 'a'], 'ein Aufruf mit Schaltern trägt ihre Namen unter a (Nachtrag zu D-1482), einer ohne trägt kein a');
update_option(PageTimesLog::OPTION, array_fill(0, PageTimes::KEEP, ['a' => 'taxmod_collapsed,taxmod_hidden,taxmod_message,taxmod_node,taxmod_open_record,taxmod_root,taxmod_search,term'] + $with), false);
$say(strlen((string) maybe_serialize(PageTimesLog::entries())) < 65000, 'ein voller Ring, jeder Eintrag mit acht langen Namen, bleibt unter 65 KB (' . strlen((string) maybe_serialize(PageTimesLog::entries())) . ' Bytes)');
update_option(PageTimesLog::OPTION, $kept, false);

echo "\nDer Schalter\n";

update_option(PageTimesLog::SWITCH, '0');
$say(get_option(PageTimesLog::SWITCH, '1') === '0', 'abgestellt heisst 0 und nicht gelöscht');
delete_option(PageTimesLog::SWITCH);
$say(get_option(PageTimesLog::SWITCH, '1') !== '0', 'nie gesetzt heisst an');

echo "\nDas Lesen\n";

$ability = wp_get_ability('taxmod/page-times');
$node    = wp_get_ability('taxmod/read-node');

$say($ability !== null, 'taxmod/page-times ist angemeldet');

if ($ability !== null && $node !== null) {
    $meta = $ability->get_meta();

    $say(($meta['annotations']['readonly'] ?? false) === true && ($meta['annotations']['destructive'] ?? true) === false, 'sie liest nur');

    $answer = $ability->execute(['limit' => 1, 'page' => 'taxmod-probe/b']);

    $say(is_array($answer) && array_keys($answer) === ['environment', 'pages', 'calls', 'slow', 'heavy'], 'sie antwortet mit Umgebung, Seiten, Aufrufen, den langsamen Seiten (D-1692) und den schweren Aufrufen (D-1644, S0)');
    $say(is_array($answer) && count($answer['calls']) === 1 && $answer['calls'][0]['page'] === 'taxmod-probe/b', 'limit und page greifen');
    $say(is_array($answer) && isset($answer['pages']['taxmod-probe/a']['median_ms'], $answer['environment']['opcache']), 'je Seite die Mitte, dazu OPcache an oder aus');

    // Live 22.12.: the pages ran with OPcache, the REST request asking did not — the line speaks of the pages.
    $kept = get_option(PageTimesLog::OPTION, []);
    $flip = $kept;
    $flip[array_key_last($flip)]['o'] = PageTimesLog::opcache() ? 0 : 1;
    update_option(PageTimesLog::OPTION, $flip, false);
    $told = $ability->execute(['limit' => 1]);
    $say(is_array($told) && $told['environment']['opcache'] === ! PageTimesLog::opcache() && $told['environment']['opcache_here'] === PageTimesLog::opcache(), 'OPcache wie beim neuesten Seitenaufruf, daneben wie bei dieser Abfrage');
    update_option(PageTimesLog::OPTION, $kept, false);
    $say(is_array($answer) && ($answer['environment']['db_round_trip_us'] ?? 0) > 0 && isset($answer['calls'][0]['loaded_ms'], $answer['calls'][0]['drawn_ms'], $answer['calls'][0]['http_ms'], $answer['calls'][0]['db_ms'], $answer['calls'][0]['stream_ms']), 'wohin die Zeit ging: geladen, gezeichnet, fremde Server, und was eine leere Abfrage kostet');

    wp_set_current_user(0);
    $say($ability->check_permissions(['limit' => 1]) !== true && $node->check_permissions(['id' => 1]) !== true, 'ohne Anmeldung so verschlossen wie read-node');
    wp_set_current_user(1);
}

echo "\nDie Vorschau gemessen (D-1482, Nachtrag 2)\n";

$preview = wp_get_ability('taxmod/preview-times');

$say($preview !== null, 'taxmod/preview-times ist angemeldet');

if ($preview !== null) {
    global $wpdb;

    $meta = $preview->get_meta();
    $say(($meta['annotations']['readonly'] ?? false) === true && ($meta['annotations']['destructive'] ?? true) === false, 'sie liest nur');

    // Any record with a text value: the check needs a record and its node, not a particular one.
    $row = $wpdb->get_row("SELECT r.id AS record, r.node_id AS node, v.value_text AS word FROM {$wpdb->prefix}taxmod_node_records r JOIN {$wpdb->prefix}taxmod_relation_records v ON v.node_record_id = r.id WHERE r.record_type = 'user' AND CHAR_LENGTH(v.value_text) > 5 ORDER BY r.id DESC LIMIT 1", ARRAY_A);

    if (! is_array($row)) {
        $say(true, 'kein Satz mit Textwert in dieser Datenbank — die Messung selbst bleibt ungeprüft');
    } else {
        $answer = $preview->execute(['node' => (int) $row['node'], 'record' => (int) $row['record']]);

        $say(is_array($answer) && array_keys($answer) === ['node', 'record', 'total_ms', 'total_queries', 'mb', 'steps', 'fields'], 'sie antwortet mit Summe, Schritten und Feldern');
        $say(is_array($answer) && $answer['fields'] !== [] && array_slice(array_keys($answer['fields'][0]), 0, 5) === ['relation_id', 'name', 'ms', 'queries', 'kb'], 'je Feld Nummer, Name, ms, Abfragen, KB');
        $counted = is_array($answer) ? array_filter($answer['fields'], static fn (array $one): bool => isset($one['markup'])) : [];
        $say(array_filter($counted, static fn (array $one): bool => $one['kb'] < 100 || array_keys($one['markup']) !== ['tags', 'classes'] || array_filter(array_merge($one['markup']['tags'], $one['markup']['classes']), static fn (mixed $n): bool => ! is_int($n)) !== []) === [], 'ein großes Feld (ab 100 KB) zählt sein Markup aus: Elemente und Klassen, nur Zahlen (Nachtrag 3)');
        $asked = is_array($answer) ? array_filter($answer['fields'], static fn (array $one): bool => isset($one['statements'])) : [];
        $say(array_filter($asked, static fn (array $one): bool => $one['queries'] < 50 || preg_match('/\'|\d/', implode('', array_keys($one['statements']))) === 1) === [], 'ein Feld mit vielen Abfragen (ab 50) nennt deren Formen: kein Text, keine Zahl darin (Nachtrag 3)');
        $shape = (new ReflectionMethod(\Taxmod\WordPress\Admin\NodesScreen::class, 'statementShape'))->invoke(null, "SELECT a FROM t WHERE id IN (12, 13,14) AND name = 'O\\'Neil 7' AND x = 4.5 AND h = 0x1F");
        $say($shape === 'SELECT a FROM t WHERE id IN (?…) AND name = ? AND x = ? AND h = ?', 'die Form einer Anweisung trägt weder Text noch Zahl — ' . $shape);
        $say(is_array($answer) && in_array('admin side, whole', array_column($answer['steps'], 'step'), true), 'und beide Seiten als Ganzes');
        $say(is_array($answer) && ! str_contains((string) wp_json_encode($answer), (string) $row['word']), 'kein Wert des Satzes steht in der Antwort');

        $other = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}taxmod_node_records WHERE node_id <> %d LIMIT 1", (int) $row['node']));
        $say($other === 0 || is_wp_error($preview->execute(['node' => (int) $row['node'], 'record' => $other])), 'ein Satz eines anderen Knotens wird abgewiesen');
    }

    wp_set_current_user(0);
    $say($preview->check_permissions(['node' => 1, 'record' => 1]) !== true, 'ohne Anmeldung verschlossen');
    wp_set_current_user(1);
}

// ⚠️ *`CD-7`, gemessen am 2026-11-21 live an «Variante von»: 565 Abfragen für ein Feld, drei je Knoten unter seinem Ziel
// (D-1482, Nachtrag 3). Ein Wähler über Sätze fragt die Einstellungen aller Knoten in einem Zug — mehr Knoten, gleiche Zahl.*
echo "\nEin Wähler fragt nicht je Knoten (CD-7)\n";

$apply = wp_get_ability('taxmod/apply');
$model = (int) get_option('taxmod_branch_model_id', 0);
$text  = (new \Taxmod\WordPress\Persistence\WpdbNodeRepository())->byImplementations([\Taxmod\Core\Model\Type\TextType::class])[\Taxmod\Core\Model\Type\TextType::class]->id ?? 0;

if ($apply === null || $preview === null || $model === 0 || $text === 0) {
    $say(false, 'Gerüst fehlt (apply, preview-times, Model, Text)');
} else {
    $kinder = static fn (int|string $unter, string $kennung, int $von, int $bis): array => array_merge(...array_map(static fn (int $i): array => [
        ['op' => 'create_node', 'ref' => $kennung . $i, 'name' => '__pt Art ' . $kennung . $i, 'parent' => $unter],
        ['op' => 'create_record', 'ref' => $kennung . 's' . $i, 'node' => '@' . $kennung . $i],
    ], range($von, $bis)));
    $geruest = $apply->execute(['dry_run' => false, 'changes' => [
        ['op' => 'create_node', 'ref' => 'teil', 'name' => '__pt Teil', 'parent' => $model],
        ['op' => 'add_field', 'node' => '@teil', 'name' => '__pt Name', 'target' => $text, 'kind' => 'composition', 'multiplicity' => '0..1'],
        ['op' => 'create_node', 'ref' => 'halter', 'name' => '__pt Halter', 'parent' => $model],
        ['op' => 'add_field', 'ref' => 'wahl', 'node' => '@halter', 'name' => '__pt Wahl', 'target' => '@teil', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
        ['op' => 'create_record', 'ref' => 'satz', 'node' => '@halter'],
        ...$kinder('@teil', 'a', 1, 3),
    ]]);

    if (is_wp_error($geruest)) {
        $say(false, 'Gerüst: ' . $geruest->get_error_message());
    } else {
        $ask   = static function () use ($preview, $geruest): int {
            // Each count starts cold, so a cache filled by the first does not hide the second's reads.
            wp_cache_flush();
            $answer = $preview->execute(['node' => (int) $geruest['refs']['halter'], 'record' => (int) $geruest['refs']['satz']]);

            return is_array($answer) ? (int) $answer['total_queries'] : -1;
        };
        $wenige = $ask();
        $mehr   = $apply->execute(['dry_run' => false, 'changes' => $kinder((int) $geruest['refs']['teil'], 'b', 1, 12)]);
        $viele  = is_wp_error($mehr) ? -2 : $ask();

        // The first count also pays for what the request keeps afterwards (repositories, resolver), so more nodes may cost fewer, never more.
        $say($wenige > 0 && $viele > 0 && $viele <= $wenige, "drei Knoten unter dem Ziel oder fünfzehn: nicht mehr Abfragen — {$wenige}, dann {$viele}");

        // ⚠️ *`CD-7`, gemessen am 2026-11-26 an einer Revision: je Zeile der Stückliste fragte ein Modul den Knoten des gewählten Satzes
        // einzeln nach, um seine Seite zu nennen (D-1483) — 33 Einzelabfragen. Der Filter bekommt den Knoten jetzt mit, wo die Zeichnung
        // den Satz schon gelesen hat.*
        $wahl    = $apply->execute(['dry_run' => false, 'changes' => [['op' => 'set_values', 'record' => (int) $geruest['refs']['satz'], 'values' => [(string) $geruest['refs']['wahl'] => (int) $geruest['refs']['as2']]]]]);
        $gehoert = [];
        $lauscht = static function ($heim, int $satz, int $knoten, int $eigener = -1) use (&$gehoert) {
            $gehoert[$satz][] = [$knoten, $eigener];

            return $heim;
        };
        add_filter(\Taxmod\WordPress\Admin\NodesScreen::RECORD_HOME_FILTER, $lauscht, 10, 4);
        wp_cache_flush();
        $preview->execute(['node' => (int) $geruest['refs']['halter'], 'record' => (int) $geruest['refs']['satz']]);
        remove_filter(\Taxmod\WordPress\Admin\NodesScreen::RECORD_HOME_FILTER, $lauscht, 10);
        $rufe = $gehoert[(int) $geruest['refs']['as2']] ?? [];
        $say(! is_wp_error($wahl) && $rufe !== [] && array_filter($rufe, static fn (array $r): bool => $r !== [(int) $geruest['refs']['teil'], (int) $geruest['refs']['a2']]) === [],
            'die Seite eines gewählten Satzes: der Filter bekommt Zielknoten und eigenen Knoten des Satzes — ' . count($rufe) . ' Rufe');

        // ⚠️ *`CD-7`, gemessen am 2026-11-29 live an «Revisionen» ([D-1587](../../docs/NewConcept/90-decision-log.md)): 307 Abfragen statt 249
        // bei 17 Fernfeldern. Ohne Angebot — beim Fernfeld und beim blossen Zeigen — las jede Zeile einer Stückliste die Worte ihres
        // gewählten Satzes für sich: Felder, Einstellungen und Knoten je Zeile neu. Jede Zeile hier wählt einen Satz eines **anderen**
        // Knotens, sonst verdeckte das Gedächtnis gleicher Abfragen den Fehler. Die Sätze unter dem Ziel liegen über der Schwelle.*
        $schwelle = \Taxmod\Core\Service\Rendering::SUCHEN_AB;
        $liste    = $apply->execute(['dry_run' => false, 'changes' => [
            ['op' => 'create_node', 'ref' => 'zeile', 'name' => '__pt Zeile', 'parent' => $model],
            ['op' => 'add_field', 'ref' => 'zwahl', 'node' => '@zeile', 'name' => '__pt Zeilenwahl', 'target' => (int) $geruest['refs']['teil'], 'kind' => 'aggregation', 'multiplicity' => '0..1'],
            ['op' => 'create_node', 'ref' => 'kopf', 'name' => '__pt Kopf', 'parent' => $model],
            ['op' => 'add_field', 'ref' => 'liste', 'node' => '@kopf', 'name' => '__pt Liste', 'target' => '@zeile', 'kind' => 'composition', 'multiplicity' => '0..*'],
            ['op' => 'create_record', 'ref' => 'kopfsatz', 'node' => '@kopf'],
            ...array_map(static fn (int $i): array => ['op' => 'create_record', 'node' => (int) $geruest['refs']['teil']], range(1, $schwelle - 10)),
        ]]);
        $zeilen   = static fn (array $saetze): array => array_combine(
            array_map(static fn (int $satz): string => 'neu' . $satz, $saetze),
            array_map(static fn (int $satz): array => [(string) $liste['refs']['zwahl'] => $satz], $saetze),
        );
        $setze    = static fn (array $refs): mixed => $apply->execute(['dry_run' => false, 'changes' => [[
            'op'     => 'set_values',
            'record' => (int) $liste['refs']['kopfsatz'],
            'values' => [(string) $liste['refs']['liste'] => $zeilen(array_map(static fn (string $ref): int => (int) $refs[$ref], array_values(array_filter(array_keys($refs), static fn (string $ref): bool => preg_match('/^[ab]s\d+$/', $ref) === 1))))],
        ]]]);
        $fragt    = static function () use ($preview, $liste): array {
            wp_cache_flush();
            $answer = $preview->execute(['node' => (int) $liste['refs']['kopf'], 'record' => (int) $liste['refs']['kopfsatz']]);

            return is_array($answer) ? [(int) $answer['total_queries'], (int) $answer['mb']] : [-1, 0];
        };

        if (is_wp_error($liste)) {
            $say(false, 'Stückliste: ' . $liste->get_error_message());
        } else {
            $erste          = $setze($geruest['refs']);
            [$dreiZeilen]   = $fragt();
            $weitere        = is_wp_error($mehr) ? $mehr : $setze($mehr['refs']);
            [$fuenfzehn]    = is_wp_error($weitere) ? [-2] : $fragt();

            $say(! is_wp_error($erste) && $dreiZeilen > 0 && $fuenfzehn > 0 && $fuenfzehn <= $dreiZeilen,
                "eine Stückliste mit Fernfeld, drei Zeilen oder fünfzehn: nicht mehr Abfragen — {$dreiZeilen}, dann {$fuenfzehn}");
        }
    }
}

// ⚠️ *Live-Check 53, gemessen am 2026-11-29: das Lager-Cockpit las für einen Tag sein ganzes Buch, 214 MB. Ein Fenster aus Tagen liest
// nur die Sätze darin — mehr Sätze im Knoten, gleich viele Abfragen.*
echo "\nSätze eines Zeitfensters (Live-Check 53)\n";

$datum = (new \Taxmod\WordPress\Persistence\WpdbNodeRepository())->byImplementations([\Taxmod\Core\Model\Type\DateTimeType::class])[\Taxmod\Core\Model\Type\DateTimeType::class]->id ?? 0;

if ($apply === null || $model === 0 || $datum === 0) {
    $say(false, 'Gerüst fehlt (apply, Model, Datum)');
} else {
    $tage   = static fn (string $kennung, array $days): array => array_map(static fn (int $i, string $day): array => ['op' => 'create_record', 'ref' => $kennung . $i, 'node' => '@buch', 'values' => ['@tag' => $day]], array_keys($days), $days);
    $fenster = $apply->execute(['dry_run' => false, 'changes' => [
        ['op' => 'create_node', 'ref' => 'buch', 'name' => '__pt Buch', 'parent' => $model],
        ['op' => 'add_field', 'ref' => 'tag', 'node' => '@buch', 'name' => '__pt Tag', 'target' => $datum, 'kind' => 'composition', 'multiplicity' => '0..1'],
        ...$tage('d', ['2026-11-27', '2026-11-28 09:15:00', '2026-11-29']),
    ]]);

    if (is_wp_error($fenster)) {
        $say(false, 'Gerüst: ' . $fenster->get_error_message());
    } else {
        global $wpdb;
        $door  = new \Taxmod\WordPress\ModelDoor();
        $buch  = (int) $fenster['refs']['buch'];
        $feld  = (int) $fenster['refs']['tag'];
        $liest = static function () use ($door, $buch, $feld, $wpdb): array {
            wp_cache_flush();
            $vorher = $wpdb->num_queries;
            $ids    = $door->recordsDated($buch, $feld, '2026-11-28', '2026-11-28');

            return [$ids, $wpdb->num_queries - $vorher];
        };
        [$einer, $wenige] = $liest();
        $mehr             = $apply->execute(['dry_run' => false, 'changes' => array_map(static fn (array $c): array => ['node' => $buch, 'values' => [(string) $feld => $c['values']['@tag']]] + $c, $tage('e', array_fill(0, 12, '2026-10-01')))]);
        [$noch, $viele]   = is_wp_error($mehr) ? [[], -2] : $liest();

        $say($einer === [(int) $fenster['refs']['d1']] && $noch === $einer, 'recordsDated trifft nur den Satz des Tages, auch mit Uhrzeit');
        $say($wenige > 0 && $viele > 0 && $viele <= $wenige, "drei Sätze im Knoten oder fünfzehn: nicht mehr Abfragen — {$wenige}, dann {$viele}");

        try {
            $door->recordsDated($buch, $feld, '2026-11-29', '2026-11-28');
            $say(false, 'ein Fenster rückwärts wird abgewiesen');
        } catch (\Taxmod\Core\Exception\ModelDoorRefused) {
            $say(true, 'ein Fenster rückwärts wird abgewiesen');
        }
    }
}

echo "\nSchwere Aufrufe tragen, wohin Zeit und Speicher gingen (D-1644, S0)\n";

delete_option(PageTimesLog::DETAIL_OPTION);
/** Ein Aufrufer mit Namen, wie ihn eine Seite hat — der Ring nennt den ersten ausserhalb der Lesewege. */
final class SeitenzeitProbe
{
    public function liest(): void
    {
        $knoten = (int) $GLOBALS['wpdb']->get_var('SELECT node_id FROM ' . \Taxmod\WordPress\Persistence\Schema::table('node_records') . ' WHERE relation_id = 0 ORDER BY node_id LIMIT 1');
        \Taxmod\WordPress\ModelDoor::shared()->records($knoten);
    }
}

\Taxmod\WordPress\ModelDoor::remembering(static fn () => (new SeitenzeitProbe())->liest());
$strom = \Taxmod\WordPress\Persistence\Query::streamed();
$say($strom !== [] && array_filter(array_keys($strom), static fn (string $k): bool => preg_match('/^Rohwerte eines Knotens lesen #\d+ ← SeitenzeitProbe::liest$/u', $k) === 1) !== [], 'eine Strom-Lesung steht mit Knoten und Aufrufer (' . implode(' | ', array_keys($strom)) . ')');
$say(array_filter($strom, static fn (array $s): bool => $s['reads'] >= 1 && $s['rows'] >= 0 && $s['ms'] >= 0 && $s['kb'] >= 0) === $strom, 'je Lesung: Lesungen, Zeilen, ms, KB');

for ($i = 0; $i < PageTimesLog::HEAVY_QUERIES; $i++) {
    $GLOBALS['wpdb']->get_var("SELECT 'geheimes Suchwort' FROM DUAL WHERE 1 = " . (4711 + $i));
}

PageTimesLog::write('taxmod-probe/schwer');
$schwer = PageTimesLog::details();
$letzte = $schwer[count($schwer) - 1] ?? [];
$say(($letzte['p'] ?? '') === 'taxmod-probe/schwer' && is_array($letzte['x'] ?? null) && is_array($letzte['f'] ?? null), 'ein schwerer Aufruf schreibt seine Einzelheiten in den eigenen Ring');
$say(($letzte['f']["SELECT ? FROM DUAL WHERE ? = ?"] ?? 0) >= PageTimesLog::HEAVY_QUERIES, 'dieselbe Anweisung je Zeile steht als eine Form mit ihrer Zahl');
$say(count($letzte['f'] ?? []) <= PageTimesLog::DETAIL_TOP && count($letzte['x'] ?? []) <= PageTimesLog::DETAIL_TOP, 'höchstens ' . PageTimesLog::DETAIL_TOP . ' Lesungen und Formen');
$say(! str_contains((string) wp_json_encode($schwer), 'geheim') && ! str_contains((string) wp_json_encode($schwer), '4711'), 'kein Wert in den Einzelheiten');
$say(get_option(PageTimesLog::DETAIL_OPTION) !== false && ! array_key_exists(PageTimesLog::DETAIL_OPTION, wp_load_alloptions()), 'der Ring der Einzelheiten wird nicht mit jeder Seite geladen');
delete_option(PageTimesLog::DETAIL_OPTION);

// 26.12.: the cron's loopback (1 s) does not keep a Taxmod answer waiting — handed over first, or left to the next request.
$getVorher = $_GET;
$_GET      = ['page' => 'taxmod-probe'];
add_action('shutdown', '_wp_cron');
\Taxmod\WordPress\Admin\AnswerBeforeCron::handOver();
$uebergeben = \Taxmod\WordPress\Admin\AnswerBeforeCron::handedOver() !== null;
$say($uebergeben || has_action('shutdown', '_wp_cron') === false, 'eine Taxmod-Seite wartet nicht auf den Cron-Aufruf (' . ($uebergeben ? 'Antwort vorher übergeben' : 'Cron dem nächsten Aufruf überlassen') . ')');
$_GET = $getVorher;

printf("\n%s\n", $failed === 0 ? 'all green' : sprintf('%d FEHLER', $failed));

exit($failed === 0 ? 0 : 1);
