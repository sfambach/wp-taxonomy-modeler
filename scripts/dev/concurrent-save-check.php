<?php declare(strict_types=1);

/**
 * Two people, one record — and two pickers, one stock ([D-1148](../../docs/NewConcept/90-decision-log.md)).
 *
 * ⚠️ **Sein Wort:** *«sodass später ein Mehrbenutzerverarbeitung … sich nicht gegenseitig kaputt macht. Auch … mehrere Kommissionierer
 * gleichzeitig … Und das sollte schon geregelt sein.»* This run walks the rule the way the browser does:
 *
 * 1. The open record form carries what it read (`taxmod_record_versions`), the record and its parts.
 * 2. A save with the versions it read writes and raises the record's version once; the same value again raises nothing.
 * 3. A save with an older version is refused, writes nothing, keeps the input, and the page shows the conflict dialog.
 * 4. «Save my input anyway» writes the kept input.
 * 5. A quiet save answers with the new versions, so the next autosave does not collide with itself.
 * 6. `taxmod/write-data` with `expect`: an older version is `taxmod_conflict` and writes nothing; the current one writes and
 *    answers the new versions.
 * 7. The booking lock: while one request holds it, a second connection does not get it; after release it does.
 * 8. On a module's page (A22) a refused save comes back there with its key, and the record editor opens the same dialog.
 * 9. A module's own form: `ModelDoor::stamp()` and `writeExpecting()` refuse a stale write with `ConcurrentChange`.
 * 10. «Also editing» (D-089): hidden alone, naming a second person, answered by the heartbeat, gone when the lease runs out.
 *
 * ⚠️ *One process with the bracket from `lib/no-write.php`; the redirect and `wp_send_json()` are caught as in `quiet-save-check`.
 * The second connection in step 7 is a real one — a lock held by the same connection would be granted again.*
 *
 * Usage: php scripts/dev/concurrent-save-check.php
 */

define('WP_ADMIN', true);
define('WP_USE_THEMES', false);
define('DOING_AJAX', true);

require (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress') . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Taxmod\Core\Model\Branch;
use Taxmod\Core\Model\Type\TextType;
use Taxmod\WordPress\Admin\NodesScreen;
use Taxmod\WordPress\Persistence\Schema;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;
use Taxmod\WordPress\Persistence\WriteLock;

wp_set_current_user(1);

final class ConcurrentSaveStop extends RuntimeException
{
}

$failed = 0;

$say = static function (bool $ok, string $what, string $detail = '') use (&$failed): void {
    printf("  %-4s %s%s\n", $ok ? 'ok' : 'FAIL', $what, $ok || $detail === '' ? '' : ' — ' . $detail);

    if (! $ok) {
        ++$failed;
    }
};

$r      = new ReflectionClass(\Taxmod\WordPress\Plugin::class);
$plugin = $r->newInstanceWithoutConstructor();
$r->getProperty('file')->setValue($plugin, dirname(__DIR__, 2) . '/wp-taxonomy-modeler.php');

$editor = $plugin->editor();
$fw     = (new ReflectionMethod($plugin, 'frameworkNodes'))->invoke($plugin);
$aktion = (string) (new ReflectionClass(NodesScreen::class))->getConstant('ACTION');
$text   = (new WpdbNodeRepository())->byImplementations([TextType::class])[TextType::class] ?? null;
$knoten = $editor->createNode('__cs Knoten', $fw->rootOf(Branch::Model)->id);
$feld   = $editor->addField($knoten->id, (int) $text?->id, '__cs Titel');
$satz   = $plugin->screen()->entries()->create($knoten->id);

add_filter('wp_die_ajax_handler', static fn (): callable => static function (): never {
    throw new ConcurrentSaveStop('json');
});

$umgeleitet = '';

add_filter('wp_redirect', static function (string $location) use (&$umgeleitet): string {
    $umgeleitet = $location;

    throw new ConcurrentSaveStop('redirect');
});

/** @return array{json: ?array<string, mixed>, redirect: string} */
$abschicken = static function (array $post) use ($plugin, $aktion, $knoten, &$umgeleitet): array {
    $post['action']        = $aktion;
    $post['id']            = (string) $knoten->id;
    $post['_taxmod_nonce'] = wp_create_nonce($aktion . '_' . $knoten->id);
    $_POST                 = wp_slash($post);
    $_REQUEST              = $_POST;
    $umgeleitet            = '';

    ob_start();

    try {
        $plugin->screen()->handlePost();
    } catch (ConcurrentSaveStop) {
        // The act is through; what it said is in the buffer or in `$umgeleitet`.
    }

    return ['json' => json_decode((string) ob_get_clean(), true), 'redirect' => $umgeleitet];
};

$version = static fn (int $id): int => (int) $GLOBALS['wpdb']->get_var('SELECT version FROM ' . Schema::table('node_records') . ' WHERE id = ' . $id);
$wert    = static fn (): ?string => $GLOBALS['wpdb']->get_var('SELECT value_text FROM ' . Schema::table('relation_records') . ' WHERE node_record_id = ' . $satz->id . ' AND relation_id = ' . $feld->id);
$speichern = static fn (string $text, string $versions, bool $quiet = false): array => $abschicken(array_filter([
    'do'                         => 'save_record',
    'node_record_id'             => (string) $satz->id,
    NodesScreen::RECORD_VERSIONS => $versions,
    'taxmod_value'               => [(string) $satz->id => [(string) $feld->id => $text]],
    NodesScreen::QUIET           => $quiet ? '1' : null,
], static fn ($w): bool => $w !== null));

echo "\n== 1. the form carries what it read ==\n";

$_GET = ['page' => 'taxmod-nodes', 'taxmod_node' => (string) $knoten->id, 'taxmod_preview_record' => (string) $satz->id];
$seite = $plugin->screen()->render();
$gelesen = $satz->id . ':' . $version($satz->id);
$say(str_contains($seite, 'name="' . NodesScreen::RECORD_VERSIONS . '" value="' . $gelesen . '"'), 'the open record form carries «' . $gelesen . '»');
$_GET = [];

echo "\n== 2. a save with what it read ==\n";

$v0 = $version($satz->id);
$speichern('__cs eins', $satz->id . ':' . $v0);
$v1 = $version($satz->id);
$say($wert() === '__cs eins', 'written', (string) $wert());
$say($v1 === $v0 + 1, 'the record moved on by one', "$v0 → $v1");
$speichern('__cs eins', $satz->id . ':' . $v1);
$say($version($satz->id) === $v1, 'the same value again moves nothing', (string) $version($satz->id));

echo "\n== 3. a save with an older version ==\n";

$antwort = $speichern('__cs veraltet', $satz->id . ':' . $v0);
$say($wert() === '__cs eins', 'refused: nothing of it is written', (string) $wert());
$say($version($satz->id) === $v1, 'and the version stands');
$say(str_contains($antwort['redirect'], 'taxmod_conflict='), 'the page is told there is a conflict', $antwort['redirect']);
parse_str((string) parse_url($antwort['redirect'], PHP_URL_QUERY), $adresse);
$schluessel = (string) ($adresse['taxmod_conflict'] ?? '');
$say($schluessel !== '' && get_transient('taxmod_conflict_1_' . $schluessel) !== false, 'the input is kept');

$_GET = ['page' => 'taxmod-nodes', 'taxmod_node' => (string) $knoten->id, 'taxmod_message' => 'x', 'taxmod_conflict' => $schluessel];
$seite = $plugin->screen()->render();
$say(str_contains($seite, 'id="taxmod-conflict-dialog" checked'), 'the conflict dialog is open when the page arrives');
$say(str_contains($seite, 'value="save_record_anyway"'), 'and offers «Save my input anyway»');
$_GET = [];

echo "\n== 4. save mine anyway ==\n";

$abschicken(['do' => 'save_record_anyway', 'taxmod_conflict' => $schluessel]);
$say($wert() === '__cs veraltet', 'the kept input is written', (string) $wert());
$say(get_transient('taxmod_conflict_1_' . $schluessel) === false, 'and no longer kept');

echo "\n== 5. a quiet save hands back its versions ==\n";

$v2      = $version($satz->id);
$antwort = $speichern('__cs still', $satz->id . ':' . $v2, true);
$say(($antwort['json']['ok'] ?? null) === true, 'ok');
$say(($antwort['json']['versions'] ?? '') === $satz->id . ':' . ($v2 + 1), 'with the new versions', (string) ($antwort['json']['versions'] ?? ''));
$antwort = $speichern('__cs still zwei', (string) ($antwort['json']['versions'] ?? ''), true);
$say(($antwort['json']['ok'] ?? null) === true && $wert() === '__cs still zwei', 'the next autosave with them passes');
$antwort = $speichern('__cs still alt', $satz->id . ':' . $v2, true);
$say(($antwort['json']['ok'] ?? null) === false && is_string($antwort['json']['goto'] ?? null), 'a stale quiet save is refused and sent to the dialog');

echo "\n== 6. write-data with expect ==\n";

$schreiben = function_exists('wp_get_ability') ? wp_get_ability('taxmod/write-data') : null;

if ($schreiben === null) {
    $say(true, 'SKIP this WordPress has no Abilities API');
} else {
    $jetzt   = $version($satz->id);
    $alt     = $schreiben->execute(['dry_run' => false, 'changes' => [['op' => 'set_values', 'record' => $satz->id, 'values' => [(string) $feld->id => '__cs modul alt']]], 'expect' => [['record' => $satz->id, 'version' => $jetzt - 1]]]);
    $say(is_wp_error($alt) && $alt->get_error_code() === 'taxmod_conflict', 'an older version is taxmod_conflict', is_wp_error($alt) ? $alt->get_error_code() : 'written');
    $say($wert() === '__cs still zwei' && $version($satz->id) === $jetzt, 'and writes nothing');
    $neu = $schreiben->execute(['dry_run' => false, 'changes' => [['op' => 'set_values', 'record' => $satz->id, 'values' => [(string) $feld->id => '__cs modul']]], 'expect' => [['record' => $satz->id, 'version' => $jetzt]]]);
    $say(is_array($neu) && $wert() === '__cs modul', 'the current version writes', is_wp_error($neu) ? $neu->get_error_message() : '');
    $say(is_array($neu) && ($neu['versions'][$satz->id] ?? 0) === $jetzt + 1, 'and answers the new version');
}

echo "\n== 7. one booking at a time ==\n";

if (defined('DB_ENGINE') && DB_ENGINE === 'sqlite') {
    $say(true, 'SKIP SQLite serialises every write itself');
} else {
    $zweite = new mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME);
    $name   = WriteLock::name('__cs');
    $frei   = static fn (): string => (string) $zweite->query("SELECT GET_LOCK('" . $zweite->real_escape_string($name) . "', 0)")->fetch_row()[0];

    $waehrend = WriteLock::around('__cs', $frei);
    $say($waehrend === '0', 'while one request holds it, a second connection does not get it', $waehrend);
    $danach = $frei();
    $say($danach === '1', 'after release it does', $danach);
    $zweite->query("SELECT RELEASE_LOCK('" . $zweite->real_escape_string($name) . "')");

    $belegt = new mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME);
    $belegt->query("SELECT GET_LOCK('" . $belegt->real_escape_string($name) . "', 0)");

    try {
        WriteLock::around('__cs', static fn (): bool => true, 1);
        $say(false, 'a booking that waits too long is refused');
    } catch (\Taxmod\Core\Exception\ConcurrentChange $e) {
        $say(true, 'a booking that waits too long is refused, with its reason');
    }

    $belegt->close();
    $zweite->close();
}

echo "\n== 8. a module's page: the record editor shows the same dialog (A22) ==\n";

$hier    = admin_url('admin.php?page=__cs-modul&view=bearbeiten');
$v8      = $version($satz->id);
$antwort = $abschicken([
    'do'                         => 'save_record',
    'node_record_id'             => (string) $satz->id,
    NodesScreen::RECORD_VERSIONS => $satz->id . ':' . ($v8 - 1),
    'taxmod_value'               => [(string) $satz->id => [(string) $feld->id => '__cs modulseite alt']],
    'taxmod_return'              => $hier,
]);
$say(str_starts_with($antwort['redirect'], $hier) && str_contains($antwort['redirect'], 'taxmod_conflict='), 'refused, back to the module\'s page with the conflict', $antwort['redirect']);
parse_str((string) parse_url($antwort['redirect'], PHP_URL_QUERY), $adresse);
$_GET   = ['taxmod_conflict' => (string) ($adresse['taxmod_conflict'] ?? '')];
$editor8 = $plugin->screen()->recordEditor($satz->id, $hier);
$_GET   = [];
$say(str_contains($editor8, 'id="taxmod-conflict-dialog" checked'), 'the module\'s record editor opens the conflict dialog');
$say(str_contains($editor8, 'name="taxmod_return" value="' . esc_attr($hier) . '"'), 'and «anyway» comes back to the module\'s page');
$say($wert() !== '__cs modulseite alt', 'nothing of it was written');

echo "\n== 9. a module's own form: stamp and writeExpecting (A22) ==\n";

if (! function_exists('wp_get_ability')) {
    $say(true, 'SKIP this WordPress has no Abilities API');
} else {
    $stempel = \Taxmod\WordPress\ModelDoor::stamp([$satz->id]);
    $say($stempel === $satz->id . ':' . $version($satz->id), 'the stamp names what is stored now', $stempel);
    \Taxmod\WordPress\ModelDoor::shared()->writeExpecting([['op' => 'set_values', 'record' => $satz->id, 'values' => [(string) $feld->id => '__cs stempel']]], $stempel);
    $say($wert() === '__cs stempel', 'with the current stamp it writes');

    // ⚠️ *The version moves once per request (D-1148), and this run is one request: a second write here would not move it again.
    // Somebody else's save is another request — stood in for by raising the stored version, as their save would.*
    $stempel = \Taxmod\WordPress\ModelDoor::stamp([$satz->id]);
    $GLOBALS['wpdb']->query('UPDATE ' . Schema::table('node_records') . ' SET version = version + 1 WHERE id = ' . $satz->id);

    try {
        \Taxmod\WordPress\ModelDoor::shared()->writeExpecting([['op' => 'set_values', 'record' => $satz->id, 'values' => [(string) $feld->id => '__cs stempel alt']]], $stempel);
        $say(false, 'with the old stamp it is refused');
    } catch (\Taxmod\Core\Exception\ConcurrentChange $e) {
        $say($wert() === '__cs stempel' && isset($e->records[$satz->id]), 'a stamp taken before somebody else\'s save: ConcurrentChange naming the record, nothing written');
    }

    $say(str_contains(\Taxmod\WordPress\ModelDoor::conflictDialog('<form>anyway</form>'), '<form>anyway</form>'), 'the module\'s dialog carries its own «anyway»');
}

echo "\n== 10. «also editing»: advisory, renewed by the heartbeat (D-089, A22) ==\n";

delete_transient('taxmod_editing_' . $satz->id);
$hinweis = \Taxmod\WordPress\Admin\EditPresence::notice($satz->id);
$say(str_contains($hinweis, 'data-taxmod-presence="' . $satz->id . '"') && str_contains($hinweis, ' hidden'), 'alone: the notice stands hidden');
$anderer = get_users(['exclude' => [1], 'number' => 1, 'fields' => 'ID']);
$anderer = $anderer === [] ? wp_insert_user(['user_login' => '__cs_' . wp_generate_password(6, false), 'user_pass' => wp_generate_password(), 'role' => 'administrator']) : (int) $anderer[0];
wp_set_current_user((int) $anderer);
\Taxmod\WordPress\Admin\EditPresence::touch($satz->id);
wp_set_current_user(1);
$hinweis = \Taxmod\WordPress\Admin\EditPresence::notice($satz->id);
$say(! str_contains($hinweis, ' hidden') && str_contains($hinweis, esc_html((string) get_userdata((int) $anderer)?->display_name)), 'a second person: the notice names them', $hinweis);
$schlag = \Taxmod\WordPress\Admin\EditPresence::heartbeat([], ['taxmod_editing' => [(string) $satz->id]]);
$say(($schlag['taxmod_editing'][(string) $satz->id] ?? '') !== '', 'the heartbeat answers the same');
$leases = get_transient('taxmod_editing_' . $satz->id);
$leases[(int) $anderer] = time() - 1000;
set_transient('taxmod_editing_' . $satz->id, $leases, 150);
$schlag = \Taxmod\WordPress\Admin\EditPresence::heartbeat([], ['taxmod_editing' => [(string) $satz->id]]);
$say(($schlag['taxmod_editing'][(string) $satz->id] ?? 'x') === '', 'a run-out lease drops the name — nothing stays locked');
$say(str_contains($plugin->screen()->recordEditor($satz->id, $hier), 'data-taxmod-presence="' . $satz->id . '"'), 'the record editor on a module\'s page carries the notice');
delete_transient('taxmod_editing_' . $satz->id);

echo $failed === 0 ? "\nAll green.\n" : "\n{$failed} red.\n";

exit($failed === 0 ? 0 : 1);
