<?php declare(strict_types=1);

/**
 * The import inbox files what a source brings, once, and only what the duty table lets it bring.
 *
 *     php scripts/dev/import-inbox-check.php [path/to/wordpress]
 *
 * ⚠️ **[D-953](../../docs/NewConcept/90-decision-log.md), his word:** *«ok zu s3-7»* — one table and one review page for
 * every source, the duty table instead of filters. *A test source registers through `taxmod_import_sources`.*
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: 'C:/Devel/Wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
// ⚠️ **No check writes into the owner's model** — the bracket rolls everything back at the end.
require __DIR__ . '/lib/no-write.php';
require __DIR__ . '/lib/english.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\Core\Import\FetchBatch;
use Taxmod\Core\Import\FetchingSource;
use Taxmod\Core\Import\IncomingProposal;
use Taxmod\Core\Import\OrderProposal;
use Taxmod\Core\Import\ProposalKind;
use Taxmod\Core\Import\ProposalLine;
use Taxmod\WordPress\Admin\SettingsScreen;
use Taxmod\WordPress\Import\AutoTake;
use Taxmod\WordPress\Import\Duties;
use Taxmod\WordPress\Import\Targets;
use Taxmod\WordPress\Import\Inbox;
use Taxmod\WordPress\Import\InboxSchema;
use Taxmod\WordPress\Import\InboxScreen;
use Taxmod\WordPress\Import\InboxTable;
use Taxmod\WordPress\Import\Sources;

wp_set_current_user(1);
InboxSchema::upgrade();

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

$quelle = new class implements FetchingSource {
    public function key(): string { return '__ib'; }
    public function label(): string { return 'Test source'; }
    public function interval(): int { return 0; }
    public function fetch(?string $cursor): FetchBatch
    {
        $line = [new ProposalLine('LM317', 2.0, '0.50')];

        return new FetchBatch([
            new IncomingProposal(new OrderProposal('__Shop', 'A-1', ProposalKind::Ordered, lines: $line, source: '__ib', externalId: 'm1'), ['subject' => 'Ihre Bestellung']),
            new IncomingProposal(new OrderProposal('__Shop', 'A-1', ProposalKind::Shipped, trackingNumbers: ['T1'], source: '__ib', externalId: 'm2')),
            new IncomingProposal(new OrderProposal('__Other', 'B-1', ProposalKind::Ordered, lines: $line, source: '__ib', externalId: 'm3')),
        ], 'cursor-2');
    }
};
add_filter(Sources::FILTER, static fn (array $sources): array => [...$sources, $quelle, 'not a source']);
add_filter(Duties::FILTER, static fn (array $rows): array => $rows + ['__Other' => ['orders' => '__other', 'status' => '__other']]);
// The responsible source must be active for the row to block; register an empty one under that key.
add_filter(Sources::FILTER, static fn (array $sources): array => [...$sources, new class implements \Taxmod\Core\Import\ImportSource {
    public function key(): string { return '__other'; }
    public function label(): string { return 'Other'; }
}]);

$pruefe(array_keys(Sources::all()) === ['__ib', '__other'], 'only import sources are registered, each once');

$inbox = new Inbox();
$pruefe($inbox->run($quelle) === 2, 'two proposals filed, the one another active source is responsible for is not');
$pruefe($inbox->run($quelle) === 0, 'a second run files nothing again');
$pruefe(get_option('taxmod_import_cursor___ib') === 'cursor-2', 'the cursor of the batch is kept');

$gruppen = (new InboxTable())->openGroups();
$eigene = array_values(array_filter($gruppen, static fn (array $rows): bool => $rows[0]['source'] === '__ib'));
$pruefe(count($eigene) === 1 && count($eigene[0]) === 2, 'confirmation and shipping notice of one order are one group');

$seite = (new InboxScreen())->render();
$pruefe(str_contains($seite, '__Shop A-1') && str_contains($seite, 'Test source') && str_contains($seite, 'Ihre Bestellung'), 'the inbox page shows the order once, with its source and evidence');

$zweite = new class implements \Taxmod\Core\Import\SearchingSource, \Taxmod\Core\Import\RestartingSource {
    public bool $neu = false;
    public function key(): string { return '__ib2'; }
    public function label(): string { return 'Second'; }
    public function restart(): void { $this->neu = true; }
    public function search(string $text): FetchBatch
    {
        $kopie = fn (string $id): IncomingProposal => new IncomingProposal(
            new OrderProposal('__Mail', $text, ProposalKind::Ordered, lines: [new ProposalLine('X', 1.0)], source: '__ib2', externalId: $id),
            ['received_at' => '2026-10-21 10:00:00']
        );

        return new FetchBatch([$kopie('orig'), $kopie('forwarded')], null);
    }
};
add_filter(Sources::FILTER, static fn (array $sources): array => [...$sources, $zweite]);
$pruefe($inbox->search($zweite, 'C-9') === 1, 'a forwarded copy (same order, kind and moment, other id) is filed once');
$pruefe($inbox->restart($zweite) === 1 && $zweite->neu, 'a restart forgets the open proposal and lets the source undo its side');

// ⚠️ *Sein Wunsch vom 2026-10-22 (D-970): «das sind alles nachrichten zur gleichen bestellung … wäre schön wenn das nur ein kasten wäre».*
$tisch = new InboxTable();
$spaeter = $tisch->add('__ib', new IncomingProposal(new OrderProposal('__Cart', 'S-2', ProposalKind::Shipped, trackingNumbers: ['T2'], source: '__ib', externalId: 'k2'), ['bundle' => 'cart-1', 'subject' => '__second']), '2026-10-22 10:00:00');
$frueher = $tisch->add('__ib', new IncomingProposal(new OrderProposal('__Cart', 'S-1', ProposalKind::Shipped, trackingNumbers: ['T1'], source: '__ib', externalId: 'k1'), ['bundle' => 'cart-1', 'subject' => '__first']), '2026-10-22 09:00:00');
$seite = (new InboxScreen())->render();
$pruefe(substr_count($seite, '2 orders of one purchase') === 1 && strpos($seite, '__first') < strpos($seite, '__second'), 'sub-orders of one purchase share one box, in the order their mails came');
// ⚠️ *Sein Wunsch vom 2026-10-23 (D-980): «eine box mit allen updates in der reihenfolge … und dann werden alle nacheinander eingespielt».*
$pruefe(substr_count($seite, '__first') === 1 && str_contains($seite, 'S-1 · shipped · tracking T1') && str_contains($seite, 'value="' . InboxScreen::TAKE_BOX . '"') && has_action('admin_post_' . InboxScreen::TAKE_BOX) !== false, 'the box lists every message once, oldest first, and takes them all in order');
$tisch->close($spaeter, \Taxmod\Core\Import\InboxStatus::Discarded);
$tisch->close($frueher, \Taxmod\Core\Import\InboxStatus::Discarded);
// ⚠️ *2026-11-01, Amazon 305-2262414-5307511: a shipping mail without tracking still shows its date in the box.*
$amazon = $tisch->add('__ib', new IncomingProposal(new OrderProposal('__Amz', 'Z-1', ProposalKind::Shipped, shippedDate: '2026-10-30', source: '__ib', externalId: 'z1'), ['subject' => '__versendet']), '2026-10-30 10:00:00');
$seite = (new InboxScreen())->render();
$pruefe(str_contains($seite, 'Shipped on 2026-10-30'), 'a shipping mail without tracking shows when it was shipped');
$tisch->close($amazon, \Taxmod\Core\Import\InboxStatus::Discarded);
// ⚠️ *D-1037: the stock process listens for this name; renaming it silently cuts the order status off.*
$pruefe(InboxScreen::STOCK_EVENT === 'taxmod_stock_event' && str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Import/InboxScreen.php'), 'do_action(self::STOCK_EVENT, ...$event)'), 'a taken shipping or delivery message is reported to the stock process');

// ⚠️ *D-986: ein schon behandelter Vorschlag kann wieder aufgehen, wenn die Quelle Leeres im Modell füllt (sein Wort: «ja bitte preis nachtragen»).*
$pruefe($tisch->closedId('__ib', 'k1') === $frueher && $tisch->closedId('__ib', 'nie') === null, 'the handled row of an external id is found');
$tisch->reopen($frueher, new IncomingProposal(new OrderProposal('__Cart', 'S-1', ProposalKind::Ordered, source: '__ib', externalId: 'k1')));
$pruefe($tisch->openRows([$frueher]) !== [] && $tisch->closedId('__ib', 'k1') === null, 'a reopened row is open again, with what the source says now');
$tisch->close($frueher, \Taxmod\Core\Import\InboxStatus::Discarded);

// ⚠️ *Sein Wunsch vom 2026-10-26 (D-994): «entweder wir übernehmen sie automatisch (status update) aber sie da zu lassen nur
// um sie verwerfen zu können ist irgendwie albern» und «acuh verstehe ich den zweiten eintag nicht».*
add_filter(Duties::FILTER, static fn (array $rows): array => $rows + ['__Lead' => ['orders' => '__other', 'status' => '__ib']]);
$posten = [
    $tisch->add('__ib', new IncomingProposal(new OrderProposal('__Lead', 'L-1', ProposalKind::Shipped, trackingNumbers: ['LT'], source: '__ib', externalId: 'l1'), ['subject' => '__mail']), '2026-10-26 09:00:00'),
    $tisch->add('__other', new IncomingProposal(new OrderProposal('__Lead', 'L-1', ProposalKind::Shipped, trackingNumbers: ['LT'], source: '__other', externalId: 'l2'), []), '2026-10-26 10:00:00'),
];
$zeilen = $tisch->openRows($posten);
$fuehrt = (new ReflectionMethod(InboxScreen::class, 'leadSource'))->invoke(null, $zeilen);
$pruefe($fuehrt === '__other', 'a box speaks with the voice of the source responsible for orders, not of the first mail');
$pruefe(str_contains((new ReflectionMethod(InboxScreen::class, 'timeline'))->invoke(null, $zeilen, false), 'Other · shipped'), 'a message without sender or subject is named by its source');
$tor = new \Taxmod\WordPress\Import\ModelGateway(Targets::load());
(new ReflectionProperty($tor, 'orders'))->setValue($tor, ['__lead|l-1' => new \Taxmod\Core\Import\ExistingOrder(1, ['LT'])]);
$pruefe((new InboxScreen())->settle($zeilen, $tor, new \Taxmod\Core\Import\Intake(Duties::load(), array_keys(Sources::all()))) && $tisch->openRows($posten) === [], 'a box that brings nothing new to a known order closes itself instead of waiting to be discarded');
// D-1405, Amazon 305-3086478-0229130: an Einkauf order without platform is the mail's order only when its merchant is empty or the platform.
$einkauf = new \Taxmod\WordPress\Import\ModelGateway(Targets::load());
(new ReflectionProperty($einkauf, 'orders'))->setValue($einkauf, [
    '|e-1' => new \Taxmod\Core\Import\ExistingOrder(11, counterparty: 'Amazon'),
    '|e-2' => new \Taxmod\Core\Import\ExistingOrder(12, counterparty: 'Reichelt'),
    '|e-3' => new \Taxmod\Core\Import\ExistingOrder(13),
]);
$pruefe($einkauf->findOrder('Amazon', 'E-1')?->recordId === 11 && $einkauf->findOrder('Amazon', 'E-3')?->recordId === 13 && $einkauf->findOrder('Amazon', 'E-2') === null,
    'D-1405: an order without platform is found by its number only when its merchant is empty or the mail\'s platform');
// ⚠️ *D-1065, sein Wort 2026-11-01: «die liegen unbearbeitet in der inbox» — a parcel notice whose tracking number no order brought.*
$alt = wp_date('Y-m-d H:i:s', time() - (InboxScreen::ORPHAN_DAYS_DEFAULT + 1) * DAY_IN_SECONDS);
$neu = wp_date('Y-m-d H:i:s');
$notiz = fn (string $id, string $wann): int => $tisch->add('__ib', new IncomingProposal(new OrderProposal('__Dhl', 'sendung:' . $id, ProposalKind::Shipped, trackingNumbers: [$id], source: '__ib', externalId: $id, numberMissing: true), ['subject' => '__notice']), $wann);
$waise = [$notiz('ZZ-ORPHAN-1', $alt)];
$frisch = [$notiz('ZZ-ORPHAN-2', $neu)];
$intake = new \Taxmod\Core\Import\Intake(Duties::load(), array_keys(Sources::all()));
$pruefe(! (new InboxScreen())->settle($tisch->openRows($frisch), $tor, $intake) && $tisch->openRows($frisch) !== [], 'a fresh parcel notice without its order waits for the order');
$pruefe((new InboxScreen())->settle($tisch->openRows($waise), $tor, $intake) && $tisch->openRows($waise) === [] && $tisch->closedId('__ib', 'ZZ-ORPHAN-1') !== null, 'a parcel notice no order claimed for a week is discarded');
$pruefe(InboxScreen::orphanDays() === 7 && str_contains((string) (SettingsScreen::moduleTabs()['import']['render'])(), 'name="orphan_days" value="7"'), 'the waiting time is a setting in the Import tab, a week unless he changes it');
$tisch->close($frisch[0], \Taxmod\Core\Import\InboxStatus::Discarded);

// ⚠️ *Sein Wunsch vom 2026-10-21: «ein button fetch all wäre auch nett» — every fetching source once, intervals aside.*
$pruefe(str_contains((new InboxScreen())->render(), 'value="' . InboxScreen::FETCH_ALL . '"'), 'the inbox page has a «Fetch all» button');
$laeufe = Inbox::lastRuns();
unset($laeufe['__ib']);
update_option('taxmod_import_last_run', $laeufe, false);
$inbox->runDue();
$pruefe(! isset(Inbox::lastRuns()['__ib']), 'the schedule skips a source without an interval');
$inbox->runAll();
$pruefe(isset(Inbox::lastRuns()['__ib']), '«Fetch all» runs it anyway');

// ⚠️ *Sein Wunsch vom 2026-10-21: «selectierte einträge verwerfen» — one checkbox per group, one button for all of them.*
$seite = (new InboxScreen())->render();
$ids = implode(',', array_map(static fn (array $row): int => (int) $row['id'], $eigene[0]));
$pruefe(str_contains($seite, 'name="selected[]" value="' . $ids . '" form="taxmod-inbox-bulk"') && str_contains($seite, 'value="' . InboxScreen::DISCARD_SELECTED . '"'), 'each group has a checkbox for the bulk actions');
// ⚠️ *Sein Wunsch vom 2026-10-25: «in der inbox soll die darstellung auch wie in ebay shipping sein sammelaktion wie sie in wp überlich sien».*
$pruefe(str_contains($seite, 'class="wp-list-table') && str_contains($seite, 'value="' . InboxScreen::TAKE_SELECTED . '"') && has_action('admin_post_' . InboxScreen::TAKE_SELECTED) !== false, 'the inbox is one list table with «Take» and «Discard» as bulk actions');
// ⚠️ *Sein Wunsch vom 2026-10-25 (D-989): «Die Button möglichst immer rechts, Annehmen in der Tabelle … eine große Überschrift»,
// «unten drunter zum Ausklappen überall … oben noch die Möglichkeit, alle auszuklappen».*
$pruefe(str_contains($seite, 'Taxonomy Modeller › Inbox') && str_contains($seite, 'Expand all') && str_contains($seite, 'class="taxmod-list-details" hidden')
    && preg_match('/<td class="taxmod-right">.*?name="action" value="' . InboxScreen::DISCARD . '" form="taxmod-inbox-group-\d+"/s', $seite) === 1, 'the inbox uses the shared list page: heading, expand all, buttons right in the row, details below');
// ⚠️ *Sein Wunsch vom 2026-10-25 (D-990): «die Felder nebeneinander … Name, last run … Button» und «Start-Over-Buttons … in die Konfiguration».*
$pruefe(str_contains($seite, 'class="taxmod-tiles"') && ! str_contains($seite, 'value="' . InboxScreen::RESTART . '"') && str_contains(InboxScreen::maintenance(Sources::find('__ib')), 'value="' . InboxScreen::RESTART . '"'), 'the inbox shows the sources as the shared tiles (D-1149); «Start over» sits in the configuration');
// D-1462: a choice now asks on change (onchange on the select), so the check allows attributes between form and the options.
$vorlage = \Taxmod\WordPress\Admin\ListPage::tabs([['a', 'A', 3], ['b', 'B']], 'a', static fn (string $t): string => '?tab=' . $t)
    . \Taxmod\WordPress\Admin\ListPage::searchBox('f', 'x', 'p', ['page' => 'p'])
    . \Taxmod\WordPress\Admin\ListPage::filters('f', [['paid', ['' => 'All', '1' => 'Paid'], '1']])
    . \Taxmod\WordPress\Admin\ListPage::table([['Order', '9em', '?orderby=o', 'asc'], ['Buyer', null, '?orderby=b']], '');
$pruefe(str_contains($vorlage, 'nav-tab nav-tab-active') && str_contains($vorlage, '<span class="count">(3)</span>') && str_contains($vorlage, 'class="search-box"')
    && preg_match('/form="f"[^>]*><option value="">All<\/option><option value="1" selected>/', $vorlage) === 1 && str_contains($vorlage, 'class="manage-column sorted asc"') && str_contains($vorlage, 'class="manage-column sortable desc"'), 'the list page has tabs with counts, search, filters and sortable columns');
$pruefe(str_contains($vorlage, '.wp-core-ui .taxmod-list .button{') && str_contains($vorlage, 'height:30px'), 'every button in a list has the one height (D-1068)');
// D-1063: «wir sollten generell dialog aktionen einführen damit die immer gleich aussehen».
$dialog = \Taxmod\WordPress\Admin\ListPage::dialogAction('d1', 'Close', 'Ask', '<input name="why">', 'do', 'close-7', 'Confirm');
$pruefe(str_contains($dialog, 'class="taxmod-dialog-switch" id="d1"') && str_contains($dialog, '<input name="why">') && str_contains($dialog, 'name="do" value="close-7"') && str_contains($dialog, 'taxmod-dialog-cancel'), 'a dialog action is the shared dialog: switch, fields, confirm and cancel');
global $submenu;
// ⚠️ *D-1028: «wieder alles in ein Menü packen, nicht in zwei» — die Module stehen vor der Wartung, Configuration ganz unten.*
$submenu['taxmod'] = [['Modeller', 'x', 'taxmod'], ['Configuration', 'x', 'taxmod-settings'], ['Cleanup', 'x', 'taxmod-cleanup'], ['Backup', 'x', 'taxmod-backup'], ['Inbox', 'x', InboxScreen::PAGE], ['Wareneingang', 'x', 'taxmod-logistik']];
\Taxmod\WordPress\Plugin::maintenanceLast();
$pruefe(array_column($submenu['taxmod'], 2) === ['taxmod', InboxScreen::PAGE, 'taxmod-logistik', 'taxmod-cleanup', 'taxmod-backup', 'taxmod-settings'], 'the modules stand before Cleanup, Backup and Configuration, which is last');
$_POST = $_REQUEST = ['selected' => [$ids], '_wpnonce' => wp_create_nonce(InboxScreen::DISCARD_SELECTED)];
add_filter('wp_redirect', static function (): never { throw new RuntimeException('__redirect'); });
try {
    (new InboxScreen())->handleDiscardSelected();
} catch (RuntimeException $umgeleitet) {
}
$pruefe((new InboxTable())->openRows(array_map('intval', explode(',', $ids))) === [], 'the selected groups are discarded at once');
$_POST = $_REQUEST = [];



$reiter = SettingsScreen::moduleTabs();
// ⚠️ *Seit D-961 steht die Zuständigkeitstabelle im Code; der Reiter trägt nur noch die Ziel-Ids.*
$reiterSeite = isset($reiter['import']) ? ($reiter['import']['render'])() : '';
$pruefe(str_contains($reiterSeite, 'name="targets"') && ! str_contains($reiterSeite, 'duties['), 'the Import tab shows only the targets');
// ⚠️ *Sein Wunsch vom 2026-10-21: «die knoten die benötigt werden als felder … mit eingebbarer auswählbarerm knoten. jason kann genutzt werden um das ganze zu beschleunigen».*
$pruefe(str_contains($reiterSeite, 'name="target[orders_node]"') && str_contains($reiterSeite, 'list="taxmod-import-node"') && str_contains($reiterSeite, 'name="target[order_fields][order_number]"'), 'each target is its own field, nodes picked from a list');
$vorher = get_option(Targets::OPTION, null);
($reiter['import']['save'])(['target' => ['orders_node' => '777'], 'targets' => '']);
$pruefe(Targets::raw()['orders_node'] === 777, 'the fields are saved when no JSON is pasted');
$pruefe(! array_key_exists('required_parts', Targets::raw()) && ! array_key_exists('sale_required_parts', Targets::raw()), 'no required parts are offered any more (D-1708): the import writes key «0»');
$pruefe(! str_contains($reiterSeite, 'required_parts'), 'and the Import tab shows no field for them');
($reiter['import']['save'])(['target' => ['orders_node' => '777'], 'targets' => '{"orders_node": 888}']);
$pruefe(Targets::raw()['orders_node'] === 888, 'pasted JSON wins over the fields');
$vorher === null ? delete_option(Targets::OPTION) : update_option(Targets::OPTION, $vorher, false);

// ⚠️ *D-979: a sale goes to «Verkäufe» through its own targets, and stays in the inbox while they are not set.*
$verkauf = new OrderProposal('eBay', 'S-1', ProposalKind::Sold, '2026-10-23', 'EUR', [new ProposalLine('Platine', 1, '10.00')]);
$tor = new \Taxmod\WordPress\Import\ModelGateway(Targets::load());
$pruefe($tor->side($verkauf)?->target->ordersNode === Targets::raw()['sales_node'] && $tor->side(new OrderProposal('eBay', 'K-1', ProposalKind::Ordered)) === $tor, 'a sale is looked up and written on the sales side, an order on the orders side');
$pruefe(str_contains($reiterSeite, 'name="target[sale_fields][merchant]"') && str_contains($reiterSeite, 'name="target[sold_items_node]"'), 'the Import tab shows the sale targets');
update_option(Targets::OPTION, ['sales_node' => 0], false);
$pruefe((new \Taxmod\WordPress\Import\ModelGateway(Targets::load()))->side($verkauf) === null, 'without sale targets a sale is not taken');
$vorher === null ? delete_option(Targets::OPTION) : update_option(Targets::OPTION, $vorher, false);

// ⚠️ *Sein Wunsch vom 2026-10-21 (D-962): «automatisch übernehmen», aber «mail warte auf eintrag» — off by default, and a
// run without a user acts as the one who switched it on.*
update_option(AutoTake::OPTION, 0, false);
$pruefe(AutoTake::run() === 0, 'automatic taking is off until he switches it on');
($reiter['import']['save'])(['auto_take' => '1', 'targets' => '']);
$pruefe(AutoTake::user() === get_current_user_id() && str_contains(($reiter['import']['render'])(), 'name="auto_take" value="1" checked'), 'the switch remembers who turned it on');
$alsWer = [];
add_action('set_current_user', static function () use (&$alsWer): void { $alsWer[] = get_current_user_id(); });
wp_set_current_user(0);
$alsWer = [];
AutoTake::run();
$pruefe($alsWer === [1, 0], 'a run without a user acts as the one who switched it on, and leaves no user behind');
wp_set_current_user(1);
update_option(AutoTake::OPTION, 0, false);

// ⚠️ *D-1066: «ok wir übernehmen bestellungen automatisch ein flag in den einstellungen der api module default gesetzt».*
delete_option(AutoTake::MODULES_OPTION);
$pruefe(AutoTake::moduleOn('__any') && str_contains(AutoTake::moduleField('__any'), 'value="1" checked'), 'every module takes automatically unless he switches it off');
AutoTake::switchModule('__any', true);
$pruefe(AutoTake::user() === get_current_user_id(), 'switching a module on remembers who the runs act as');
AutoTake::switchModule('__any', false);
$pruefe(! AutoTake::moduleOn('__any') && AutoTake::moduleOn('__other'), 'the flag is per module');
$probe = $tisch->add('__ib', new IncomingProposal(new OrderProposal('__Mail', 'M-1', ProposalKind::Ordered, source: '__ib', externalId: 'mo1'), []), $neu);
$gruppe = $tisch->openRows([$probe]);
$pruefe(InboxScreen::moduleOf($gruppe, ['__any' => ['source' => '__ib', 'reader' => null]]) === '__any' && InboxScreen::moduleOf($gruppe, ['__x' => ['source' => 'zz', 'reader' => null]]) === null, 'a group belongs to the module of its source');
$tisch->close($probe, \Taxmod\Core\Import\InboxStatus::Discarded);
delete_option(AutoTake::MODULES_OPTION);
update_option(AutoTake::OPTION, 0, false);

// F32, Stefan 17.12. «Rückfrage von Mouser … mit Ausrufezeichen bei der Bestellung»: an open mail of kind «other» with an order
// number is a question the order shows; an «ordered» one is not, a discarded one no more.
$frage = $tisch->add('__ib', new IncomingProposal(new OrderProposal('__Shop', 'Q-283436867', ProposalKind::Other, source: '__ib', externalId: 'q1'), []), $neu);
$andere = $tisch->add('__ib', new IncomingProposal(new OrderProposal('__Shop', 'Q-283436867', ProposalKind::Ordered, source: '__ib', externalId: 'q2'), []), $neu);
$offen = (array) apply_filters('taxmod_inbox_questions', [], []);
$pruefe(array_column($offen['Q-283436867'] ?? [], 'id') === [$frage] && ($offen['Q-283436867'][0]['platform'] ?? '') === '__Shop', 'an open «other» mail of an order is its question, an «ordered» one is not');
$pruefe(array_column(((array) apply_filters('taxmod_inbox_questions', [], ['Q-283436867', 'Q-none']))['Q-283436867'] ?? [], 'id') === [$frage] && ! isset($tisch->openQuestions(['Q-none'])['Q-283436867']), 'asked by number, only those numbers answer');
$tisch->close($frage, \Taxmod\Core\Import\InboxStatus::Discarded);
$tisch->close($andere, \Taxmod\Core\Import\InboxStatus::Discarded);
$pruefe(! isset(((array) apply_filters('taxmod_inbox_questions', [], []))['Q-283436867']), 'discarded in the inbox, the question is gone');

// Stefan 2026-12-26: an open later payment marks its order like a question, with its kind.
$nach = $tisch->add('__ib', new IncomingProposal(new OrderProposal('__Shop', 'Q-283436868', ProposalKind::Surcharge, source: '__ib', externalId: 'q3'), []), $neu);
$offen = (array) apply_filters('taxmod_inbox_questions', [], ['Q-283436868']);
$pruefe(array_column($offen['Q-283436868'] ?? [], 'id') === [$nach] && ($offen['Q-283436868'][0]['kind'] ?? '') === 'surcharge', 'an open later payment marks its order, named as such');
$tisch->close($nach, \Taxmod\Core\Import\InboxStatus::Imported);
$pruefe(! isset(((array) apply_filters('taxmod_inbox_questions', [], []))['Q-283436868']), 'taken in the inbox, the later payment no longer marks the order');

// Stefan 2026-12-26: a question stays visible at its order whatever became of its mail; a later shipment makes it out of date.
$pruefe(array_column((array) apply_filters('taxmod_order_questions', [], 'Q-283436867'), 'status') === ['discarded'], 'a discarded question still shows at its order');
$frage2 = $tisch->add('__ib', new IncomingProposal(new OrderProposal('__Shop', 'Q-283436869', ProposalKind::Other, source: '__ib', externalId: 'q4'), []), $neu);
$pruefe(! $tisch->newerStepTaken('Q-283436869', '2000-01-01 00:00:00'), 'no step taken yet: the question is not out of date');
$versandt = $tisch->add('__ib', new IncomingProposal(new OrderProposal('__Shop', 'Q-283436869', ProposalKind::Shipped, source: '__ib', externalId: 'q5'), []), $neu);
$tisch->close($versandt, \Taxmod\Core\Import\InboxStatus::Imported);
$pruefe($tisch->newerStepTaken('Q-283436869', '2000-01-01 00:00:00') && ! $tisch->newerStepTaken('Q-283436869', '2999-01-01 00:00:00'), 'a shipment taken after the question makes it out of date, one before does not');
$tisch->close($frage2, \Taxmod\Core\Import\InboxStatus::Discarded);

// Prüftor 2026-12-26: an unread order of the shop in those weeks keeps a later payment from being taken by itself.
$offeneBestellung = $tisch->add('__ib', new IncomingProposal(new OrderProposal('__Shopx', 'Q-283436870', ProposalKind::Ordered, source: '__ib', externalId: 'q6'), []), $neu);
$pruefe($tisch->hasOpenOrderOf('__shopx', '2000-01-01 00:00:00', '2999-01-01 00:00:00') && ! $tisch->hasOpenOrderOf('__Other', '2000-01-01 00:00:00', '2999-01-01 00:00:00'), 'an open order of the same shop (any case) is found, another shop\'s is not');
$tisch->close($offeneBestellung, \Taxmod\Core\Import\InboxStatus::Discarded);
$pruefe(! $tisch->hasOpenOrderOf('__Shopx', '2000-01-01 00:00:00', '2999-01-01 00:00:00'), 'a handled order no longer holds the payment back');

// D-1611: the way back for what the run did by itself — a handled row stands open again.
$pruefe($tisch->handledRow($offeneBestellung) !== null, 'a discarded row is a handled row');
$tisch->reopenAsIs($offeneBestellung);
$pruefe($tisch->handledRow($offeneBestellung) === null && $tisch->openRows([$offeneBestellung]) !== [], 'reopened, the row is open again in the inbox');
$pruefe(str_contains(InboxScreen::reopenUrl($offeneBestellung), 'action=' . InboxScreen::REOPEN) && str_contains(InboxScreen::reopenUrl($offeneBestellung), '_wpnonce='), 'the way back is a nonce link to the reopen action');
$tisch->close($offeneBestellung, \Taxmod\Core\Import\InboxStatus::Discarded);

// Prüftor 2026-12-26: reopened by hand, a row survives the next run — not discarded again by a newer step, not taken again.
$frage3 = $tisch->add('__ib', new IncomingProposal(new OrderProposal('__Shop', 'Q-283436869', ProposalKind::Other, source: '__ib', externalId: 'q7'), []), $neu);
$tisch->close($frage3, \Taxmod\Core\Import\InboxStatus::Discarded);
$tisch->reopenAsIs($frage3);
$wieder = $tisch->openRows([$frage3]);
$pruefe(InboxTable::byHand($wieder) && ! InboxScreen::takeable($wieder), 'reopened by hand: marked, and the run does not take it');
$pruefe((new InboxScreen($tisch))->settle($wieder, new \Taxmod\WordPress\Import\ModelGateway(\Taxmod\WordPress\Import\Targets::load()), new \Taxmod\Core\Import\Intake(\Taxmod\WordPress\Import\Duties::load(), [])) === false && $tisch->openRows([$frage3]) !== [], 'reopened by hand: the run leaves it open although a newer step was taken');
$tisch->close($frage3, \Taxmod\Core\Import\InboxStatus::Discarded);

// Stefan 30.12.2026 (mailbox «Gehört zu»): the rows a mail was filed as, found by its Message-ID in the evidence.
$mailRow = $tisch->add('__ib', new IncomingProposal(new OrderProposal('__Shop', 'M-30122026', ProposalKind::Other, source: '__ib', externalId: 'm30'), ['message_id' => '<m30@check.example>']), $neu);
$gefunden = $tisch->byEvidence('__ib', 'message_id', ['<m30@check.example>', '<nobody@check.example>']);
$pruefe(($gefunden['<m30@check.example>'] ?? []) === [['platform' => '__Shop', 'number' => 'M-30122026', 'status' => 'open']] && ! isset($gefunden['<nobody@check.example>']) && $tisch->byEvidence('__ib', 'message_id', []) === [],
    'byEvidence: a mail\'s Message-ID finds its row with order and state, an unknown one nothing');
$tisch->close($mailRow, \Taxmod\Core\Import\InboxStatus::Discarded);

echo $fehler === 0 ? "all green\n" : "{$fehler} failed\n";
exit($fehler === 0 ? 0 : 1);
