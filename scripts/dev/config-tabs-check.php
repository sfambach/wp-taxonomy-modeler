<?php declare(strict_types=1);

/**
 * A module shows up as its own tab on the Configuration page.
 *
 *     php scripts/dev/config-tabs-check.php [path/to/wordpress]
 *
 * ⚠️ **[D-945](../../docs/NewConcept/90-decision-log.md), his choice:** *«Tabs in Configuration»*. *A test module registers
 * through `taxmod_config_tabs`; an entry without a save callable is left out.*
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
// ⚠️ **No check writes into the owner's model** — the bracket rolls everything back at the end.
require __DIR__ . '/lib/no-write.php';
require __DIR__ . '/lib/english.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\WordPress\Admin\SettingsScreen;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

// ⚠️ *Grenzlauf 2026-11-17 (D-1427): ist das Lager-Modul aktiv, meldet es selbst «stock» an — der Prüfreiter tritt an seine Stelle,
// sonst prüfte der Wächter das echte Modul statt seiner Attrappe.*
add_filter(SettingsScreen::TABS_FILTER, static fn (array $tabs): array => array_diff_key($tabs, ['stock' => true]) + [
    'stock'   => ['title' => 'Stock', 'render' => static fn (): string => '<p id="__ct-stock">stock settings</p>', 'save' => static function (array $post): void {}, 'guide' => static fn (): string => '<ol id="__ct-guide"><li>get a key</li></ol>', 'version' => '9.8.7'],
    'kaputt'  => ['title' => 'Broken', 'render' => static fn (): string => ''],
    'general' => ['title' => 'Clash', 'render' => static fn (): string => '', 'save' => static function (array $post): void {}],
]);

// D-1741: the modeller alone — an active logistics module would move the test tabs (its own check guards that).
remove_all_filters(SettingsScreen::TAB_URL_FILTER);
$reiter = SettingsScreen::moduleTabs();
$pruefe(array_key_first(SettingsScreen::moduleTabs()) === 'import', 'the Import tab stands before the module tabs');
// ⚠️ *Seit dem Eingang der Import-Module meldet der Modeller selbst den Reiter «import» an (D-953); er steht vor dem Testmodul.*
// ⚠️ *Seit dem 2026-11-02 meldet der Modeller auch «printing» an (D-1032, D-1096); er steht nach «import».*
// ⚠️ *Seit D-1206 meldet der Modeller auch «scanner» an, eine eigene Seite ohne `render`/`save`; sie steht nach «printing».*
// ⚠️ *Seit D-1514 meldet der Modeller auch «data-key» an (der Datenschlüssel der vertraulichen Felder); er steht nach «scanner».*
// ⚠️ *Tabs of other active modules (Fertigung's «production») are not this check's business: it looks at the modeller's own
// tabs, its test tab and the two broken ones. Counting every tab made the check red wherever another module is active.*
$eigene = array_values(array_intersect(array_keys($reiter), ['import', 'printing', 'scanner', 'data-key', 'stock', 'kaputt', 'general']));
$pruefe($eigene === ['import', 'printing', 'scanner', 'data-key', 'stock'], 'only a complete tab with its own slug is taken');

$_GET['tab'] = 'stock';
$seite = (new SettingsScreen())->render();
$pruefe(str_contains($seite, 'nav-tab-active') && str_contains($seite, '__ct-stock') && str_contains($seite, 'name="tab" value="stock"'), 'the module tab renders its form with the tab marker');
// ⚠️ *D-963: der Kasten rechts, «wie man an die daten kommt und was man tun muss».*
// ⚠️ *D-968: «warum haben die andern module nicht die version im reiter ?»*
$entwickler = get_option(\Taxmod\WordPress\Admin\NodesScreen::DEVELOPER_OPTION, false);
update_option(\Taxmod\WordPress\Admin\NodesScreen::DEVELOPER_OPTION, '0', true);
$pruefe(! str_contains((new SettingsScreen())->render(), 'Stock, version 9.8.7'), 'without developer mode no version is shown');
update_option(\Taxmod\WordPress\Admin\NodesScreen::DEVELOPER_OPTION, '1', true);
$pruefe(str_contains((new SettingsScreen())->render(), 'Stock, version 9.8.7'), 'in developer mode the module version stands under the tab bar');
update_option(\Taxmod\WordPress\Admin\NodesScreen::DEVELOPER_OPTION, $entwickler, true);
// G7 (2026-12-03, D-1068): the box is told apart by its class, further classes may follow (PR-9, named).
$pruefe(str_contains($seite, '<aside class="postbox taxmod-guide') && str_contains($seite, '__ct-guide') && strpos($seite, '__ct-stock') < strpos($seite, '__ct-guide'), 'a module guide stands as a box beside the form');

// ⚠️ *D-981: «als standard und vielleicht an der gleichen stelle überall … also zugangsdaten, intervalle und ander einstellungen».*
$abruf = new class implements \Taxmod\Core\Import\FetchingSource {
    public function key(): string { return '__ct_src'; }
    public function label(): string { return 'CT'; }
    public function interval(): int { return 6 * HOUR_IN_SECONDS; }
    public function fetch(?string $cursor): \Taxmod\Core\Import\FetchBatch { return new \Taxmod\Core\Import\FetchBatch([], null); }
};
add_filter(\Taxmod\WordPress\Import\Sources::FILTER, static fn (array $sources): array => [...$sources, $abruf]);
add_filter(SettingsScreen::TABS_FILTER, static fn (array $tabs): array => $tabs + [
    'ctsrc' => ['title' => 'CT', 'source' => '__ct_src', 'credentials' => static fn (): string => '<p id="__ct-keys">keys</p>', 'test' => static fn (): string => 'connected', 'forget' => static function (): void {}, 'render' => static fn (): string => '<p id="__ct-rest">rest</p>', 'save' => static function (array $post): void {}],
]);
$_GET['tab'] = 'ctsrc';
$seite = (new SettingsScreen())->render();
$pruefe(strpos($seite, '__ct-keys') < strpos($seite, 'name="' . \Taxmod\WordPress\Import\FetchInterval::FIELD . '"') && strpos($seite, 'name="' . \Taxmod\WordPress\Import\FetchInterval::FIELD . '"') < strpos($seite, '__ct-rest'), 'a module tab shows access, fetch interval and settings in that order');
// ⚠️ *«button test connection unter die einlogdaten und die mit einem save button versehen».*
$feld = strpos($seite, 'name="' . \Taxmod\WordPress\Import\FetchInterval::FIELD . '"');
// ⚠️ *Nachgezogen mit [D-1308](../../docs/NewConcept/90-decision-log.md), sichtbar nach `PR-9` (Grenzlauf 2026-11-17, D-1427): «Save» steht seither
// einmal oben in der Werkzeugleiste und speichert dasselbe Formular, die Zugangsdaten mit. Verlangt waren drei Knöpfe vor dem Intervall.*
$leiste = strpos($seite, 'class="taxmod-toolbar"');
$pruefe($leiste !== false && $leiste < strpos($seite, '__ct-keys') && str_contains(substr($seite, $leiste, 600), \Taxmod\Core\Renderer\Control::SAVE_GLYPH)
    && strpos($seite, 'name="' . SettingsScreen::TEST . '"') > strpos($seite, '__ct-keys') && strpos($seite, 'name="' . SettingsScreen::TEST . '"') < $feld, 'the access data are saved by the one Save on top (D-1308), «Test connection» right below them');
// *Gefragt wird im einen Dialog aller Taxmod-Seiten (`data-taxmod-confirm`, assets/confirm-dialog.js) statt mit `confirm()` (Grenzlauf 2026-11-17, D-1427).*
$pruefe(preg_match('/name="' . preg_quote(SettingsScreen::FORGET, '/') . '"[^>]*data-taxmod-confirm="[^"]+"/', $seite) === 1, '«Delete access data» asks before it deletes');
$vorherTakt = get_option(\Taxmod\WordPress\Import\FetchInterval::OPTION, null);
\Taxmod\WordPress\Import\FetchInterval::save('__ct_src', 'daily');
$pruefe(\Taxmod\WordPress\Import\FetchInterval::of($abruf) === DAY_IN_SECONDS, 'the chosen interval wins over the module\'s own');
\Taxmod\WordPress\Import\FetchInterval::save('__ct_src', 'fiveminutes');
$pruefe(\Taxmod\WordPress\Import\FetchInterval::of($abruf) === 5 * MINUTE_IN_SECONDS && str_contains(\Taxmod\WordPress\Import\FetchInterval::field($abruf), 'value="fiveminutes" selected'), 'every 5 minutes can be chosen and is drawn as chosen');
$takt = wp_get_schedules()[\Taxmod\WordPress\Import\FetchInterval::TICK_SCHEDULE] ?? [];
$pruefe(($takt['interval'] ?? 0) === 5 * MINUTE_IN_SECONDS, 'the schedule beats every five minutes, so a five-minute source is asked in time');
\Taxmod\WordPress\Import\FetchInterval::save('__ct_src', '');
$pruefe(\Taxmod\WordPress\Import\FetchInterval::of($abruf) === 6 * HOUR_IN_SECONDS, 'without a choice the module\'s own interval counts');
$vorherTakt === null ? delete_option(\Taxmod\WordPress\Import\FetchInterval::OPTION) : update_option(\Taxmod\WordPress\Import\FetchInterval::OPTION, $vorherTakt, false);
// ⚠️ *D-1007: «das müsste man dann auch auf die die module verteieln» — «Start over» of a module stands only in its own tab.*
$pruefe(str_contains($seite, 'value="__ct_src"'), 'a module tab shows the maintenance of its own source');
add_filter(SettingsScreen::TABS_FILTER, static fn (array $tabs): array => $tabs + [
    'ctbare' => ['title' => 'Bare', 'source' => '__ct_bare', 'render' => static fn (): string => '', 'save' => static function (array $post): void {}],
]);
$_GET['tab'] = 'ctbare';
$karg = (new SettingsScreen())->render();
$pruefe(preg_match('#<h2>Mail</h2>.*<h2>Access</h2>.*<h2>Fetching</h2>.*<h2>Settings</h2>.*<h2>Maintenance</h2>#s', $karg) === 1 && substr_count($karg, 'Nothing to set here for this module.') === 3 && preg_match('#<h2>Mail</h2><p class="description">This module reads no order mails\.</p>#', $karg) === 1 && str_contains($karg, 'name="' . \Taxmod\WordPress\Import\AutoTake::MODULE_FIELD . '" value="1" checked'), 'every module tab has the same five parts, Mail first (D-1021), an empty one says so — «Mail» that the module reads no order mails (Live-Check 38); «Settings» always carries the automatic-taking flag (D-1066)');
// ⚠️ *D-1007: «Mail modul implementation (vielleicht noch welche mails )» — the part «Mail» names what the module's reader reads.*
$leser = new class implements \Taxmod\Core\Import\Mail\OrderMailParser {
    public function key(): string { return '__ct_shop'; }
    public function shopName(): string { return 'Shop'; }
    public function recognises(\Taxmod\Core\Import\Mail\MailMessage $mail): bool { return false; }
    public function parse(\Taxmod\Core\Import\Mail\MailMessage $mail): \Taxmod\Core\Import\OrderProposal { throw new \Taxmod\Core\Import\Mail\ParserException('never'); }
    public function kinds(): array { return [\Taxmod\Core\Import\ProposalKind::Ordered, \Taxmod\Core\Import\ProposalKind::Shipped]; }
    public function version(): string { return '1.0.0'; }
};
add_filter(SettingsScreen::TABS_FILTER, static fn (array $tabs): array => $tabs + [
    'ctshop' => ['title' => 'Shop', 'reader' => $leser, 'render' => static fn (): string => '', 'save' => static function (array $post): void {}],
]);
$_GET['tab'] = 'ctshop';
$laden = (new SettingsScreen())->render();
$pruefe(str_contains($laden, 'name="' . \Taxmod\WordPress\Import\MailReading::FIELD . '[kinds][ordered]" value="1" checked') && preg_match('#\[kinds\]\[delivered\]" value="1" disabled#', $laden) === 1 && substr_count($laden, 'Nothing to set here for this module.') === 3, 'a shop module without a source still has all parts, and «Mail» lists every kind of mail as a box, the unsupported ones greyed');
// ⚠️ *D-1008: «bei mail sollten wir noch aktivieren, wie oft und wahrheit, nur update wahrheit aus api oder mail ganze wahrheit
// (natürlich nur wenn api verfügbar ist)».*
$pruefe(str_contains($laden, 'name="' . \Taxmod\WordPress\Import\MailReading::FIELD . '[on]"') && ! str_contains($laden, '[truth]'), 'a mail-only module can switch its mails off, and has no choice of truth');
add_filter(SettingsScreen::TABS_FILTER, static fn (array $tabs): array => $tabs + [
    'ctapi' => ['title' => 'Api', 'source' => '__ct_src', 'reader' => $leser, 'render' => static fn (): string => '', 'save' => static function (array $post): void {}],
]);
$_GET['tab'] = 'ctapi';
$pruefe(str_contains((new SettingsScreen())->render(), 'value="' . \Taxmod\WordPress\Import\MailReading::TRUTH_ALL . '"'), 'a module with an API offers «only updates» or «the whole truth»');
$vorherLesen = get_option(\Taxmod\WordPress\Import\MailReading::OPTION, null);
\Taxmod\WordPress\Import\MailReading::save($leser, true, [\Taxmod\WordPress\Import\MailReading::FIELD => ['on' => '1', 'truth' => 'all']]);
$pruefe(\Taxmod\WordPress\Import\Duties::load()->responsible('Shop', \Taxmod\Core\Import\DutyRole::Orders) === 'mail', '«the whole truth» makes the mail responsible for new orders');
\Taxmod\WordPress\Import\MailReading::save($leser, false, [\Taxmod\WordPress\Import\MailReading::FIELD => ['on' => '0', 'truth' => 'all']]);
\Taxmod\WordPress\Import\MailReading::save($leser, false, [\Taxmod\WordPress\Import\MailReading::FIELD => ['on' => '1', 'kinds' => ['ordered' => '1']]]);
$gefiltert = apply_filters('taxmail_parsers', [$leser]);
$pruefe(\Taxmod\WordPress\Import\MailReading::unwanted('__ct_shop') === [\Taxmod\Core\Import\ProposalKind::Shipped] && ($gefiltert[0] ?? null) instanceof \Taxmod\Core\Import\Mail\KindFilter, 'an unticked kind is filtered out of the reader handed to the Mail module');
\Taxmod\WordPress\Import\MailReading::save($leser, false, [\Taxmod\WordPress\Import\MailReading::FIELD => ['on' => '0', 'truth' => 'all']]);
$pruefe(apply_filters('taxmail_parsers', [$leser]) === [] && \Taxmod\WordPress\Import\MailReading::truth('__ct_shop') === \Taxmod\WordPress\Import\MailReading::TRUTH_UPDATES, 'a switched-off reader is not handed to the Mail module; without an API there is no «whole truth» to choose');
$vorherLesen === null ? delete_option(\Taxmod\WordPress\Import\MailReading::OPTION) : update_option(\Taxmod\WordPress\Import\MailReading::OPTION, $vorherLesen, false);
$_GET['tab'] = \Taxmod\WordPress\Import\ImportTab::SLUG;
$pruefe(! str_contains((new SettingsScreen())->render(), 'value="__ct_src"'), 'the Import tab leaves a claimed source to its module');

unset($_GET['tab']);
$seite = (new SettingsScreen())->render();
$pruefe(str_contains($seite, 'nav-tab') && ! str_contains($seite, '__ct-stock') && str_contains($seite, 'neutral_locale'), 'General still shows the installation settings');

// Earth e2e 16.12.2026: Reichelt dropped a feed address on the wrong host under «Saved.». A module that refuses what was typed
// answers save() with its reason (a string); the page comes back with taxmod_saved=0 and says «Not saved: …», not «Saved.».
add_filter(SettingsScreen::TABS_FILTER, static fn (array $tabs): array => $tabs + [
    '__ctno' => ['title' => 'Refuse', 'render' => static fn (): string => '<p id="__ct-no">refuse</p>', 'save' => static fn (array $post): string => '__ct wrong host'],
]);
$_POST    = ['tab' => '__ctno', '_taxmod_nonce' => wp_create_nonce(SettingsScreen::ACTION)];
$_REQUEST = $_POST;
$wohin    = '';
$halt     = static function (string $url) use (&$wohin): string {
    $wohin = $url;

    throw new \RuntimeException('__ct redirect'); // handlePost() exits after its redirect; the check stops it here
};
add_filter('wp_redirect', $halt, 1);

try {
    (new SettingsScreen())->handlePost();
} catch (\RuntimeException) {
}

remove_filter('wp_redirect', $halt, 1);
$pruefe(str_contains($wohin, 'tab=__ctno') && str_contains($wohin, 'taxmod_saved=0'), 'a module that refuses comes back with taxmod_saved=0');
$_GET  = ['tab' => '__ctno', 'taxmod_saved' => '0'];
$seite = (new SettingsScreen())->render();
$pruefe(str_contains($seite, 'notice-error') && str_contains($seite, '__ct wrong host') && ! str_contains($seite, 'notice-success'), 'the page says why it did not save, not «Saved.»');
$pruefe(get_transient(SettingsScreen::REFUSED . get_current_user_id()) === false, 'the reason is shown once');
$_POST = $_REQUEST = $_GET = [];

// ⚠️ *D-1741 (Stefan 09.12.2026): «Sollen die API-Zugangsdaten … nach Logistik › Einstellungen umziehen? → ja». A module tab whose
// address the logistics names leaves the tab bar; the form stays the same, posts here and comes back there; the modeller's own tabs stay.*
$woanders = static fn (string $url, string $slug): string => $slug === 'stock' || $slug === 'printing' ? 'http://example.org/wp-admin/admin.php?page=taxmod-lager-modul&module=__ct-' . $slug : $url;
add_filter(SettingsScreen::TAB_URL_FILTER, $woanders, 10, 2);
$pruefe(str_contains(SettingsScreen::tabUrl('stock', ['taxmod_saved' => '1']), 'page=taxmod-lager-modul') && str_contains(SettingsScreen::tabUrl('stock', ['taxmod_saved' => '1']), 'taxmod_saved=1'), 'a moved tab has the address the logistics names, with what the redirect adds');
$pruefe(str_contains(SettingsScreen::tabUrl('printing'), 'page=taxmod-settings') && ! isset(SettingsScreen::movableTabs()['printing']) && isset(SettingsScreen::movableTabs()['stock']), 'the modeller\'s own tabs stay on Configuration and are not offered to move');
$seite = (new SettingsScreen())->render();
$pruefe(! str_contains($seite, 'tab=stock') && str_contains($seite, 'tab=printing'), 'a moved tab leaves the tab bar of Configuration');
$pruefe(! SettingsScreen::shows('stock'), 'a tab not drawn last does not count as shown');
$umgezogen = SettingsScreen::moduleTab('stock');
$pruefe(str_contains($umgezogen, '__ct-stock') && str_contains($umgezogen, 'name="tab" value="stock"') && str_contains($umgezogen, 'name="action" value="' . SettingsScreen::ACTION . '"') && ! str_contains($umgezogen, 'nav-tab'), 'on its new page the tab is the same form, posting to the same save, without the tab bar');
$pruefe(SettingsScreen::shows('stock') && ! SettingsScreen::shows('ctsrc'), 'a module\'s forms after the page know which tab was drawn');
$pruefe(SettingsScreen::moduleTab('__nicht_da') === '', 'an unknown tab draws nothing');

// Stefan 28.12.2026: a tab names its process; another module adds lines to it, drawn in the tab's form and saved with it.
add_filter(SettingsScreen::TABS_FILTER, static fn (array $tabs): array => $tabs + ['ctproc' => ['title' => 'Proc', 'process' => 'Production', 'render' => static fn (): string => '<p id="__ct-proc"></p>', 'save' => static function (array $post): void {}]]);
$pruefe((SettingsScreen::movableTabs()['ctproc']['process'] ?? '') === 'production' && (SettingsScreen::movableTabs()['stock']['process'] ?? null) === '', 'a tab names its process (sanitized), a technical tab none');
$gespeichert = null;
$zeilen = static function (array $lines, string $tab) use (&$gespeichert): array { return $tab === 'ctproc' ? [...$lines, ['label' => 'Start page', 'control' => '<select id="__ct-line"></select>', 'save' => static function (array $post) use (&$gespeichert): void { $gespeichert = $post; }], ['label' => 'No save', 'control' => '<i id="__ct-nosave"></i>']] : $lines; };
add_filter(SettingsScreen::TAB_LINES_FILTER, $zeilen, 10, 2);
$prozess = SettingsScreen::moduleTab('ctproc');
$pruefe(str_contains($prozess, '__ct-line') && ! str_contains($prozess, '__ct-nosave') && strpos($prozess, '__ct-line') < strpos($prozess, '</form>') && strpos($prozess, '__ct-proc') < strpos($prozess, '__ct-line'), 'added lines stand under the tab\'s settings, inside its form; a line without save is left out');
$pruefe(count(SettingsScreen::tabLines('ctproc')) === 1 && SettingsScreen::tabLines('stock') === [], 'added lines belong to their tab only');
(SettingsScreen::tabLines('ctproc')[0]['save'])(['x' => '1']);
$pruefe($gespeichert === ['x' => '1'], 'an added line saves what was posted');
remove_filter(SettingsScreen::TAB_LINES_FILTER, $zeilen, 10);
remove_filter(SettingsScreen::TAB_URL_FILTER, $woanders, 10);
$pruefe(str_contains(SettingsScreen::tabUrl('stock'), 'page=taxmod-settings&tab=stock'), 'unanswered, a tab stays on Configuration — the way back is the answer leaving');

// Stefan 18.12. (TME settings): beside the guide a row's explanation stands under its field, not in a sliver beside it.
$form = \Taxmod\WordPress\Admin\ListPage::settings([['label' => 'Key', 'control' => '<input type="password" id="__ct-key">', 'for' => '__ct-key', 'hint' => 'Stored encrypted.']]);
$pruefe(str_contains($form, '<span class="taxmod-form-explain">Stored encrypted.</span>'), 'a settings row carries its explanation');
// The stock test tab has a guide; drawn on its own page above ($umgezogen), its form stands in the class the rule below names.
$pruefe(str_contains($umgezogen, 'class="taxmod-settings-main"') && str_contains($umgezogen, '__ct-guide'), 'the form beside a guide has its own class');
$pruefe(preg_match('/\.taxmod-settings-main \.taxmod-form-row > \.taxmod-form-explain\s*\{[^}]*grid-column:\s*2;[^}]*grid-row:\s*2;/', (string) file_get_contents(__DIR__ . '/../../assets/admin.css')) === 1, 'beside a guide the explanation stands under its field (admin.css)');

// Stefan 18.12.: a supplier's price breaks one per line in the site's notation, «—» when none (ListPage::breaks).
$trenner = \Taxmod\WordPress\Plugin::siteDecimalSeparator();
$staffel = \Taxmod\WordPress\Admin\ListPage::breaks([[1, 0.14], [10, '0.094'], [1000, 0.0313]], 'EUR');
$zeilen  = explode('<br>', $staffel);
$pruefe(count($zeilen) === 3 && str_contains($zeilen[0], '1: 0' . $trenner . '14 EUR') && str_contains($zeilen[1], '10: 0' . $trenner . '094 EUR')
    && str_contains($zeilen[2], number_format_i18n(1000) . ': 0' . $trenner . '0313 EUR'), 'price breaks: one line each, quantity grouped, price in the site\'s decimal sign: ' . $staffel);
$pruefe(\Taxmod\WordPress\Admin\ListPage::breaks([], 'EUR') === '—', 'no price breaks read «—»');
$pruefe(! str_contains(\Taxmod\WordPress\Admin\ListPage::breaks([[1, 2]], '<b>'), '<b>'), 'the price breaks are escaped');

exit($fehler === 0 ? 0 : 1);
