<?php declare(strict_types=1);

namespace Taxmod\WordPress;

use Taxmod\WordPress\Admin\ListPage;
use Taxmod\Core\Converter\ShippedConverters;
use Taxmod\Core\Addon\ShippedAddons;
use Taxmod\WordPress\Draw\ResidueMarkup;
use Taxmod\Core\Renderer\ShippedRenderers;
use Taxmod\Core\Service\ModelEditor;
use Taxmod\Core\Service\DataEntry;
use Taxmod\Core\Service\Labels;
use Taxmod\Core\Service\Rendering;
use Taxmod\Core\Service\Tree;
use Taxmod\WordPress\Admin\BackupScreen;
use Taxmod\WordPress\Admin\ChangeListImport;
use Taxmod\WordPress\Admin\CleanupScreen;
use Taxmod\WordPress\Admin\NodesScreen;
use Taxmod\WordPress\Admin\SettingsScreen;
use Taxmod\WordPress\Import\ImportWiring;
use Taxmod\WordPress\Persistence\BaseScaffold;
use Taxmod\WordPress\Persistence\CompositionScaffold;
use Taxmod\WordPress\Persistence\Residue;
use Taxmod\WordPress\Persistence\Schema;
use Taxmod\WordPress\Persistence\SeedImage;
use Taxmod\WordPress\Persistence\SeededFrameworkNodes;
use Taxmod\WordPress\Persistence\SeededTypeNodes;
use Taxmod\WordPress\Persistence\TimeEntryScaffold;
use Taxmod\WordPress\Persistence\UnitScaffold;
use Taxmod\WordPress\Persistence\WpdbChangelog;
use Taxmod\WordPress\Persistence\WpdbLabelRepository;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;
use Taxmod\WordPress\Persistence\WpdbSettingsRepository;
use Taxmod\WordPress\Persistence\WpdbRecordRepository;
use Taxmod\WordPress\Persistence\WpdbRelationRepository;

/**
 * The boundary. It wires WordPress to the core and decides nothing (D-170).
 *
 * ```mermaid
 * flowchart LR
 *   H["hooks · admin screens"] -->|call inward| C["Taxmod\\Core"]
 *   C -->|declares what it needs| I["repository interfaces"]
 *   B["this package fulfils them"] --> I
 * ```
 *
 * Every arrow points inward: WordPress is not underneath the core but around it, which is what
 * lets a second boundary be placed beside this one later without the core noticing.
 *
 * @see docs/NewConcept/50-wordpress-persistence.md
 */
final class Plugin
{
    public const VERSION     = '1.9.49';

    /**
     * `apply_filters(UNDO_VETO_FILTER, null, $act, $removed, $restored)`: a module refuses to take back change `$act` — `$removed` the
     * records the undo would remove, `$restored` those it would give their earlier state. Answer a reason (string) to refuse, null to
     * let it through (D-1701: a booking is taken back by cancelling it, never by removing its rows).
     */
    public const UNDO_VETO_FILTER = 'taxmod_undo_veto';

    /** `apply_filters(RECORD_EDITOR_FILTER, '', $recordId, $returnTo, $toolbar, $roots)`: the record's edit form for a module's page (D-1025); `$toolbar` = the module's own button groups (escaped HTML), placed after «Save» in the one toolbar (D-1308); `$roots` = relation id → the roots its choice offers, from the module's structure setting (D-1546). */
    public const RECORD_EDITOR_FILTER = 'taxmod_record_editor';

    /** `apply_filters(RECORD_SOURCES_FILTER, [], $recordId)`: rows a module adds to «Quellen» in the record view, after the own posts — `[['label' => string, 'address' => string, 'category' => int (a node of the source categories, 0 none)], …]` (Stefan 2026-12-30). */
    public const RECORD_SOURCES_FILTER = 'taxmod_record_view_sources';

    /** `apply_filters(RECORD_VIEW_FILTER, '', $recordId, $hostUrl, $part)`: the record as a reader sees it (`$part` 'record'), or which records point at it ('referrers'), for a module's page; a referenced record links to the module that keeps it, else to `$hostUrl` with `taxmod_open_record` (D-1666). */
    public const RECORD_VIEW_FILTER = 'taxmod_record_view';

    /** `apply_filters(RECORD_HEAD_FILTER, '', $recordId, $head)`: the head of a record page (Stefan 2026-12-18), {@see Admin\NodesScreen::recordHead()}; `$head` the `head` of {@see Admin\Screen::record()}. */
    public const RECORD_HEAD_FILTER = 'taxmod_record_head';

    /** `apply_filters(NODE_SCREEN_FILTER, '', $scopeRoot, $hostSlug)`: the node page scoped to one branch, for a module's page `$hostSlug` (a `taxmod-…` admin page) whose links and acts come back to it (D-1574). */
    public const NODE_SCREEN_FILTER = 'taxmod_node_screen';

    /** `apply_filters(NODE_SCREEN_HOSTS_FILTER, [])`: the admin pages a module draws the node page on; only these are taken as `taxmod_host` (D-1574). */
    public const NODE_SCREEN_HOSTS_FILTER = 'taxmod_node_screen_hosts';

    /**
     * `apply_filters(NODE_SCREEN_OPTIONS_FILTER, [], $hostSlug)`: how one host draws the scoped node page (D-1610) —
     * `['acts' => list<'add'|'rename'|'move'|'duplicate'|'order'|'trash'|'hide'>|null, 'big_tree' => bool, 'data_tab' => bool]`.
     * Nothing returned keeps the page as it was, so every host takes it up on its own (his word 2026-12-01: «von Fall zu Fall»).
     */
    public const NODE_SCREEN_OPTIONS_FILTER = 'taxmod_node_screen_options';

    /**
     * `apply_filters(SCOPED_TABS_FILTER, [], $nodeId, $scopeRoot, $backUrl)`: a module's tabs on the scoped node page, each
     * `['key' => …, 'label' => …, 'html' => …, 'count' => ?int]`, before the modeller's own «Properties» (D-1574). `html` is escaped by the module.
     */
    public const SCOPED_TABS_FILTER = 'taxmod_scoped_tabs';

    /** `apply_filters(CLAIMED_FIELDS_FILTER, [], $recordId, $nodeId)`: relation id → ['label' => button text, 'url' => the module's dialog] — fields a module changes only through its own dialog; the record editor shows them read-only with that button — none when 'url' is empty — and its save leaves them alone (D-1334); `'head' => true` the module shows the field in the page's head, so the form does not draw it at all (Stefan 2027-01-01). */
    public const CLAIMED_FIELDS_FILTER = 'taxmod_claimed_fields';

    /**
     * `apply_filters(FIELD_CONTROLS_FILTER, [], $node, $relations, $prefix, $formId, $record, $values, $roots, $required)`: the modeller's
     * controls for some fields (D-1250); `$required` lists the relations whose choice the form demands an answer for.
     */
    public const FIELD_CONTROLS_FILTER = 'taxmod_field_controls';

    /** `apply_filters(TYPED_VALUES_FILTER, [], $node, $submitted)`: what was typed into those controls, as raw values for write-data (D-1250). */
    public const TYPED_VALUES_FILTER = 'taxmod_typed_values';

    /**
     * `apply_filters(NODE_PROPERTIES_FILTER, [])`: the properties modules declare for groups of the model (D-1259), `key => label` for a
     * yes/no or `key => ['label' => …, 'type' => 'id']` for a record or node id. A module adds its own, e.g.
     * `$p['stock_test_after_inbound'] = __('Test after goods-in', 'taxmod-stock')`; read and set them through
     * {@see ModelDoor::propertiesOf()} and {@see ModelDoor::setProperty()}.
     */
    public const NODE_PROPERTIES_FILTER = 'taxmod_node_properties';

    /** The group property that orders bills of materials (D-1341), declared by the modeller itself. */
    public const BOM_RANK = 'bom_rank';

    /** D-1571: a group property — the records of the node show an optional field only once it holds a value; «+» adds one. */
    public const FORM_COMPACT = 'form_compact';

    /** `apply_filters(NODE_CHOOSER_FILTER, '', ['name', 'root', 'exclude' => [], 'unpickable' => [], 'preselected', 'form', 'inline', 'pick_url'])`: the node chooser dialog for a module's page (D-1075); with `inline` the tree stands on the page and a click opens `pick_url`, `{id}` for the node (D-1175). */
    public const NODE_CHOOSER_FILTER = 'taxmod_node_chooser';

    /**
     * `apply_filters(RECORD_CHOOSER_FILTER, '', ['name', 'node', 'parent_field', 'label_field', 'root', 'exclude' => [], 'unpickable' => [], 'preselected', 'form'])`:
     * the records of one node as a tree, in the node chooser's dialog (D-1084). With `inline` the tree stands on the page instead,
     * `pick_url` (with `{id}`) opens a record on click, `drag` lets records be dropped on records, `suffix` (id → text) follows a word (D-1090), `preferred` (record ids) stand on top in a group «Preferred» (D-1360), `title` names what is chosen in the dialog's title (D-1436).
     * `row_actions` (list of `icon`, `label`, `url` with `{id}`) stand as squares behind every row of an inline tree (F50).
     */
    public const RECORD_CHOOSER_FILTER = 'taxmod_record_chooser';

    /**
     * `apply_filters(SHARED_TEMPLATES_FILTER, '')`: the trees of the choosers a module asked for with `'shared' => true` (and a
     * `form`) since its last call, as templates for the end of its piece — each equal tree once, however many rows open it.
     */
    public const SHARED_TEMPLATES_FILTER = 'taxmod_shared_templates';
    public const TEXT_DOMAIN = 'taxmod';

    /**
     * Bridge for the modules until they check their own right (D-1585, step 3): shaping the model, held by the administrator.
     * The modeller itself names its rights from {@see Rights}; the ratchet `rights-check` counts what still uses this.
     */
    public const CAPABILITY = Rights::MODEL;

    /** Action: load the modeller's stylesheet and script on the current admin page. */
    public const STYLE_ACTION = 'taxmod_enqueue_admin_style';

    /** Answers `ModelDoor` which add-ons are chosen at a list of fields (D-1208): relation ids in, relation id → names out. */
    public const FIELD_ADDONS_FILTER = 'taxmod_field_addons';

    /** D-1619 F2: answers `ModelDoor` the substitute rule of key fields — relation id → rule value. */
    public const SUBSTITUTE_RULES_FILTER = 'taxmod_substitute_rules';

    /** D-1291: answers `ModelDoor` the words of fields of records, as the screen shows them (a price with its unit). */
    public const FIELD_WORDS_FILTER = 'taxmod_field_words';

    /** D-1558: the words of rule filters, {@see \Taxmod\Core\Service\Rendering::filterWords()}. */
    public const FILTER_WORDS_FILTER = 'taxmod_filter_words';

    /**
     * `apply_filters(SIMILAR_RECORDS_FILTER, [], $root, $values, $identifierFields, $nameFields, $options = [])`: the records under
     * `$root` that look like the one about to be made, as {@see ModelDoor::similarRecords()} — for a module that does not name the
     * door's class (Idealbild W1-06, item 4). `$options`: `exclude`, `threshold`, `limit`. A refusal answers a `WP_Error`.
     */
    public const SIMILAR_RECORDS_FILTER = 'taxmod_similar_records';

    /** D-1295: answers `ModelDoor` the words of one record for the fields a label names (D-1160, D-1222). */
    public const LABEL_VALUES_FILTER = 'taxmod_label_values';

    /** D-1227: the script handle of the one table head (sort, group, filter) that `Admin\Table::list()` enqueues. */
    public const LIST_HEAD_SCRIPT = 'taxmod-list-head';

    /** D-1612: the shown time of a running stopwatch runs on in the page ({@see Admin\ListPage::duration()}). */
    public const STOPWATCH_SCRIPT = 'taxmod-stopwatch';

    /** The script of `ListPage::sideTree()`: expand and collapse all, and the open branches kept per user. */
    public const SIDE_TREE_SCRIPT = 'taxmod-side-tree';

    /** Which rows of a tree show — the one walk the shared tree and the side tree depend on (Ladezeit S5, D-1418). */
    public const TREE_SHOW_SCRIPT = 'taxmod-tree-show';

    /** The live building block (D-1340): a form marked `data-taxmod-live` swaps one area instead of loading the page. */
    /** The camera scan beside a scannable input (assets/scan.js, Stefan 2026-12-18). */
    public const SCAN_SCRIPT = 'taxmod-scan';

    /** The scan field in the head (assets/head-scan.js, Stefan 2026-12-28). */
    public const HEAD_SCAN_SCRIPT = 'taxmod-head-scan';

    public const LIVE_SCRIPT = 'taxmod-live';

    /** Was die Aktivierung abbrach — eine Option, weil der Hinweis erst im nächsten Aufruf erscheint. */
    public const ACTIVATION_FAILURE = 'taxmod_activation_failure';

    /** The release whose upgrade steps have run here; a restore forgets it, so the next admin request checks again (D-1187). */
    public const UP_TO_DATE_OPTION = 'taxmod_up_to_date';

    /**
     * Hook names and page addresses the boot names on every request; owned here, where they cost nothing, and named by their
     * screens as aliases — naming them through the screens compiled those screens on every page view (D-1187).
     */
    public const CONFIG_TABS_FILTER = 'taxmod_config_tabs';
    public const INBOX_PAGE = 'taxmod-inbox';

    /** Was den letzten Umbau der Tabellen abbrach — `null`, solange keiner scheiterte. */
    private ?string $upgradeFailure = null;

    private function __construct(private readonly string $file)
    {
    }

    /**
     * The rule book's operators in the words a person reads (D-1552) — code, so the software's strings (AR-2).
     *
     * @return array<string, string> operator → word
     */
    public static function operatorWords(): array
    {
        return [
            \Taxmod\Core\Rules\RuleBook::EQUALS     => __('equals', 'taxmod'),
            \Taxmod\Core\Rules\RuleBook::NOT_EQUALS => __('does not equal', 'taxmod'),
            \Taxmod\Core\Rules\RuleBook::GREATER    => __('greater than', 'taxmod'),
            \Taxmod\Core\Rules\RuleBook::LESS       => __('less than', 'taxmod'),
            \Taxmod\Core\Rules\RuleBook::CONTAINS   => __('contains', 'taxmod'),
            \Taxmod\Core\Rules\RuleBook::BELOW      => __('lies below', 'taxmod'),
        ];
    }

    /**
     * The substitute rules in the short words a chip shows (D-1642) — «Höhe beliebig», «Spannungsfestigkeit ≥ 16 V»; code, so the
     * software's strings (AR-2).
     *
     * @return array<string, string> rule → word
     */
    public static function substituteRuleWords(): array
    {
        return [
            \Taxmod\Core\Addon\SubstituteRule::Equal->value   => __('=', 'taxmod'),
            \Taxmod\Core\Addon\SubstituteRule::AtLeast->value => __('≥', 'taxmod'),
            \Taxmod\Core\Addon\SubstituteRule::AtMost->value  => __('≤', 'taxmod'),
            \Taxmod\Core\Addon\SubstituteRule::Nearest->value => __('≈', 'taxmod'),
            \Taxmod\Core\Addon\SubstituteRule::Ignore->value  => __('any value', 'taxmod'),
        ];
    }

    /** D-1498: `do_action(LISTEN_ACTION, ListenerProvider)` — where modules subscribe to the core's events. */
    public const LISTEN_ACTION = 'taxmod_listen';

    public static function boot(string $file): void
    {
        $plugin = new self($file);

        // D-1419: a module's several writes as one act need the one changelog the abilities write to.
        ModelDoor::useChangelog($plugin->changelog(...));

        // D-1498: the listeners of every model change and core event, gathered once before the first event; a module
        // subscribes with `add_action('taxmod_listen', fn (ListenerProvider $listeners) => $listeners->listen(…))`.
        // Before `init` not every module has hooked in yet: such an early change (a migration) goes unheard, as before.
        \Taxmod\Core\Event\SharedListeners::gatherWith(static function (\Taxmod\Core\Event\ListenerProvider $listeners): bool {
            if (did_action('init') === 0) {
                return false;
            }

            do_action(self::LISTEN_ACTION, $listeners);

            return true;
        });

        register_activation_hook($file, $plugin->activate(...));

        // Slot 4 22.12.: the shape of the model is kept between requests; every write is watched from here on (ShapeSnapshots).
        Persistence\ShapeSnapshots::boot();

        // Slot 4 22.12.: the options an admin page read one by one last time, in one statement (OptionPrimer).
        Persistence\OptionPrimer::boot();

        // Every selection list alphabetical unless switched off under Configuration; the locale is known from `init` on.
        add_action('init', static fn () => \Taxmod\WordPress\Draw\SelectMarkup::sortAlphabetically(\Taxmod\WordPress\Admin\SettingsScreen::sortsChoices(), determine_locale()), 0);

        // D-1909: a node chosen on the screen and not saved yet, as `assets/live.js` asks for a follower anew (D-1551) — drawn, never written.
        add_action('init', static fn () => Persistence\LivePresetReads::chooseUnsaved(Admin\ChosenValue::nodesByField()), 0);

        // ⚠️ *Der Eingang der Import-Module (D-952, D-953): Tabelle, Seite «Inbox», Reiter «Import», Takt.*
        ImportWiring::boot($file);
        // D-1623: what wakes the scheduled jobs — page views, a server cron, or both.
        \Taxmod\WordPress\Scheduling\CronClock::boot();

        // D-1296, D-1439: labels are drawn by the labels module only; the modeller keeps the print jobs, the service and the tab.
        \Taxmod\WordPress\Printing\PrintTab::boot();
        \Taxmod\WordPress\Printing\PrintService::boot();
        // D-1307: finished print jobs are removed after the days set under Configuration › Printing.
        \Taxmod\WordPress\Printing\PrintJobRetention::boot($file);
        // D-1407: one full copy of the model a night, instead of one before every AI change.
        \Taxmod\WordPress\Persistence\DailyBackup::boot($file);
        \Taxmod\WordPress\Persistence\LatestNightlyCopy::boot();
        \Taxmod\WordPress\Printing\PrintRest::boot();
        \Taxmod\WordPress\Printing\PrintJobsScreen::boot();
        \Taxmod\WordPress\Admin\ChangesScreen::boot();
        // D-1698: who stands behind a change, and settings kept as options in the same changelog.
        \Taxmod\WordPress\Persistence\ChangeActor::boot();
        \Taxmod\WordPress\Persistence\SettingsJournal::boot(static fn (): WpdbChangelog => $plugin->changelog());
        \Taxmod\WordPress\Admin\RulesPage::boot();
        // D-1206: the scanner's test page, a tab of the Configuration.
        \Taxmod\WordPress\Printing\ScannerTab::boot($plugin->screen(...));
        \Taxmod\WordPress\Printing\ScanLookup::boot();
        // Stefan 2026-12-28: pictures uploaded to a record come with title, alt text, caption and licence filled in.
        \Taxmod\WordPress\Media\PictureUpload::boot($plugin->screen(...), $plugin);
        // Plan 2.0 item 48: further Awin shops by name, each through the feed building block.
        \Taxmod\WordPress\Import\AwinShops::boot();
        // D-1705: the list of number ranges under Logistik › Stammdaten.
        \Taxmod\WordPress\Printing\NumberRangesPage::boot();
        // D-1160: the label reads the fields its layout names from the record itself.
        $labelValues = static fn (int $record, array $fields): array => $plugin->screen()->labelValues($record, $fields);
        // The line «Entries per list page» in the Benutzereinstellungen the stock draws (D-1502).
        add_filter('taxmod_user_settings', \Taxmod\WordPress\Admin\ListPage::userSetting(...));
        // D-1295: the labels module asks the same words through the door (D-1292).
        add_filter(self::LABEL_VALUES_FILTER, static fn (mixed $answer, int $record, array $fields): array => $labelValues($record, array_values(array_map('strval', $fields))), 10, 3);
        // D-1208: a module's door asks which fields are «Variante von» and «Je Variante», from the one resolver.
        add_filter(self::FIELD_ADDONS_FILTER, static fn (array $answer, array $relations): array => $plugin->settingsResolver()->addonNamesAt(
            array_values((new WpdbRelationRepository())->byIds(array_map('intval', $relations)))
        ), 10, 2);
        add_filter(self::SUBSTITUTE_RULES_FILTER, static fn (array $answer, array $relations): array => array_map(
            static fn (array $settings): string => (string) (($settings['rule'] ?? null)?->text ?? ''),
            $plugin->settingsResolver()->addonSettingsAt(array_values((new WpdbRelationRepository())->byIds(array_map('intval', $relations))), \Taxmod\Core\Addon\SubstituteAddon::class)
        ), 10, 2);
        // D-1291: a module's door asks the words of fields, from the one renderer — «0,044 €», never its own number format.
        // D-1341: the rank that orders bills of materials is a group property like a module's, declared here once.
        add_filter(self::NODE_PROPERTIES_FILTER, static fn (mixed $declared): array => (is_array($declared) ? $declared : []) + [self::BOM_RANK => ['label' => __('Rank in bills of materials', 'taxmod'), 'type' => \Taxmod\Core\Model\Setting\NodeProperties::NUMBER],
            // D-1571: the rule form row by row — set as data at a node, never by a node's name in code.
            self::FORM_COMPACT => ['label' => __('Compact form: optional fields only once filled, «+» adds one', 'taxmod'), 'type' => \Taxmod\Core\Model\Setting\NodeProperties::YES_NO],
            // D-1794: the presets of this node and the ones above live at its records instead of being copied; set here, it counts below.
            \Taxmod\WordPress\Persistence\LivePresetReads::SWITCH => ['label' => __('Live presets: records follow the preset of this group while they hold no value of their own', 'taxmod'), 'type' => \Taxmod\Core\Model\Setting\NodeProperties::YES_NO]]);
        add_filter(self::FIELD_WORDS_FILTER, static fn (array $answer, array $records, array $relations): array => $plugin->screen()->fieldTexts(
            array_values(array_map('intval', $records)),
            array_values((new WpdbRelationRepository())->byIds(array_map('intval', $relations)))
        ), 10, 3);
        add_filter(self::SIMILAR_RECORDS_FILTER, self::similarRecords(...), 10, 6);
        add_filter(self::FILTER_WORDS_FILTER, static fn (array $answer, array $filters): array => $plugin->screen()->filterWords($filters), 10, 2);
        add_action('admin_init', \Taxmod\WordPress\Printing\PrintJobSchema::upgrade(...));
        // D-1514: what a field held before it became confidential is sealed in batches; without the data key a warning says how.
        add_action('admin_init', [\Taxmod\WordPress\Privacy\FieldSealJob::class, 'onAdmin'], 20);
        add_action(\Taxmod\WordPress\Privacy\FieldSealJob::HOOK, [\Taxmod\WordPress\Privacy\FieldSealJob::class, 'onCron']);
        add_action('admin_notices', [\Taxmod\WordPress\Admin\FieldSealNotice::class, 'show']);
        add_filter(self::CONFIG_TABS_FILTER, static fn (array $tabs): array => $tabs + [\Taxmod\WordPress\Privacy\DataKeyTab::SLUG => \Taxmod\WordPress\Privacy\DataKeyTab::tab()], 4);


        add_action('admin_menu', $plugin->registerMenu(...));
        // ⚠️ *His word of 2026-10-25: «die Menü-Konfiguration für den Tax-Mod hätte ich gern an unterster Stelle» (D-989) —
        // last of all, after every module has added its pages; Cleanup and Backup go with it (D-1028).*
        add_action('admin_menu', self::maintenanceLast(...), PHP_INT_MAX);
        // ⚠️ *The handlers of admin-post.php and admin-ajax.php only where those answer (D-1187): naming their screens'
        // constants compiled about 1 MB of admin screens on every page view, and fambach.net has no opcode cache.*
        if (self::handlesAdminActions()) {
            self::wireAdminActions($plugin);
        }
        // A page of the modeller drawn in another plugin's frame (Logistik) asks for the stylesheet here: dialogs, list buttons.
        add_action(self::STYLE_ACTION, $plugin->enqueueStyle(...));
        add_action(self::STYLE_ACTION, [ListPage::class, 'pageScripts']);
        // D-1227: the one table head of every list, registered here and enqueued by `Admin\Table::list()` where a list is drawn.
        add_action('admin_enqueue_scripts', $plugin->registerListHead(...));

        // ⚠️ *Ein Satz zum Bearbeiten auf der Seite eines Moduls (D-1025): das Modul fragt den Filter, nicht die Klassen.*
        add_filter(self::RECORD_EDITOR_FILTER, static function (mixed $html, int $recordId = 0, string $returnTo = '', array $toolbar = [], array $roots = []) use ($plugin): string {
            if ($recordId <= 0 || ! current_user_can(Rights::WRITE_DATA)) {
                return is_string($html) ? $html : '';
            }

            $plugin->enqueueStyle();

            // Revisionen-Seite 13.12.: the form asked the labels and help texts of the same nodes 45 times — one read per owner (D-814).
            return Persistence\WpdbLabelRepository::whileDrawing(fn (): string => $plugin->screen()->recordEditor($recordId, $returnTo, array_values(array_filter($toolbar, static fn (mixed $group): bool => is_string($group) || is_array($group))), $roots));
        }, 10, 5);

        // D-1666: a record to look at on a module's page — read-only; changing it stays with the record editor and its right.
        add_filter(self::RECORD_VIEW_FILTER, static function (mixed $html, int $recordId = 0, string $hostUrl = '', string $part = 'record') use ($plugin): string {
            if ($recordId <= 0 || $hostUrl === '' || ! current_user_can(Rights::VIEW)) {
                return is_string($html) ? $html : '';
            }

            $plugin->enqueueStyle();

            try {
                // The same screen as the record's head below it ({@see self::RECORD_HEAD_FILTER}): what the view read, the head need not read again.
                $screen = $plugin->chooserScreen();

                return $part === 'referrers' ? $screen->recordViewReferrers($recordId, $hostUrl) : $screen->recordView($recordId, $hostUrl);
            } catch (\InvalidArgumentException) {
                return is_string($html) ? $html : '';
            }
        }, 10, 4);

        // Stefan 2026-12-18: one head for every record page — number, path, the fields `head_fields` names, the pictures.
        add_filter(self::RECORD_HEAD_FILTER, static function (mixed $html, int $recordId = 0, array $head = []) use ($plugin): string {
            if (! current_user_can(Rights::VIEW)) {
                return is_string($html) ? $html : '';
            }

            $facts = array_values(array_filter(
                is_array($head['facts'] ?? null) ? $head['facts'] : [],
                static fn (mixed $fact): bool => is_array($fact) && is_string($fact[0] ?? null) && is_string($fact[1] ?? null)
            ));

            // One screen for the heads, record views and choosers of a request, until something is written (measured 18.12.: a screen
            // of its own cost the record page eleven more statements).
            return $plugin->chooserScreen()->recordHead(
                $recordId,
                is_array($head['pictures'] ?? null) ? array_values(array_map('intval', $head['pictures'])) : [],
                $facts,
                is_string($head['line'] ?? null) ? $head['line'] : '',
                is_string($head['text'] ?? null) ? $head['text'] : '',
                // D-1860: the phone page itself needs no code that leads to it.
                ($head['code'] ?? true) !== false
            );
        }, 10, 3);

        // D-1574, Live-Check 15: the Materialgruppen live in the module's template — the node page, scoped, drawn on its page.
        add_filter(self::NODE_SCREEN_FILTER, static function (mixed $html, int $scopeRoot = 0, string $host = '') use ($plugin): string {
            if ($scopeRoot <= 0 || $host === '' || ! current_user_can(Rights::MODEL)) {
                return is_string($html) ? $html : '';
            }

            $plugin->enqueueStyle();
            $plugin->enqueueScript();

            return $plugin->screen()->embeddedIn($scopeRoot, $host)->render();
        }, 10, 3);

        // D-1250: a module's form uses the modeller's own field controls and reads them back the same way.
        add_filter(self::FIELD_CONTROLS_FILTER, static function (mixed $controls, int $node = 0, array $relations = [], string $prefix = '', string $formId = '', int $record = 0, array $values = [], array $roots = [], array $required = []) use ($plugin): array {
            if ($node <= 0 || $prefix === '' || ! current_user_can(Rights::WRITE_DATA)) {
                return is_array($controls) ? $controls : [];
            }

            $plugin->enqueueStyle();

            // D-1656: one screen for every form of a request, like the choosers — a unit value draws its part, and a fresh screen
            // per form read the part's units and their names again.
            return $plugin->chooserScreen()->fieldControls($node, array_map('absint', $relations), $prefix, $formId, $record, $values, $roots, array_map('absint', $required));
        }, 10, 9);
        add_filter(self::TYPED_VALUES_FILTER, static fn (mixed $values, int $node = 0, array $submitted = []): array => $node <= 0
            ? (is_array($values) ? $values : [])
            : $plugin->screen()->typedValues($node, $submitted), 10, 3);

        // ⚠️ *Der Knoten-Wähler für Module (D-1075): dieselbe Ansicht wie im Modeller, das Modul fragt den Filter, nicht die Klassen.*
        add_filter(self::NODE_CHOOSER_FILTER, static function (mixed $html, array $args = []) use ($plugin): string {
            if (! current_user_can(Rights::VIEW)) {
                return is_string($html) ? $html : '';
            }

            $ids = static fn (mixed $liste): array => array_values(array_filter(array_map('absint', is_array($liste) ? $liste : []), static fn (int $id): bool => $id > 0));

            $plugin->enqueueStyle();

            // *Ein geteilter Baum wird vom Skript eingesetzt (D-866).*
            if (! empty($args['shared'])) {
                $plugin->enqueueScript();
            }

            return $plugin->chooserScreen()->nodeChooserForModule(
                (string) preg_replace('/[^A-Za-z0-9_\-\[\]]/', '', (string) ($args['name'] ?? 'taxmod_node')),
                absint($args['root'] ?? 0),
                $ids($args['exclude'] ?? []),
                $ids($args['unpickable'] ?? []),
                empty($args['preselected']) ? null : absint($args['preselected']),
                (string) preg_replace('/[^A-Za-z0-9_\-]/', '', (string) ($args['form'] ?? '')),
                ! empty($args['inline']),
                esc_url_raw(str_replace('{id}', '__ID__', (string) ($args['pick_url'] ?? ''))),
                ! empty($args['shared'])
            );
        }, 10, 2);

        // ⚠️ *Der Satz-Wähler für Module (D-1084): dieselbe Ansicht, die Sätze eines Knotens als Baum über ihr «Übergeordnet»-Feld.*
        add_filter(self::RECORD_CHOOSER_FILTER, static function (mixed $html, array $args = []) use ($plugin): string {
            if (! current_user_can(Rights::VIEW)) {
                return is_string($html) ? $html : '';
            }

            $ids = static fn (mixed $liste): array => array_values(array_filter(array_map('absint', is_array($liste) ? $liste : []), static fn (int $id): bool => $id > 0));

            // *Auch der Dialog braucht das Skript: es schreibt die Wahl in den Öffner (sein Befund 2026-11-04 an «Neuer Unterort»).*
            $plugin->enqueueStyle();
            $plugin->enqueueScript();

            return $plugin->chooserScreen()->recordChooserForModule(
                (string) preg_replace('/[^A-Za-z0-9_\-\[\]]/', '', (string) ($args['name'] ?? 'taxmod_record')),
                absint($args['node'] ?? 0),
                absint($args['parent_field'] ?? 0),
                // *D-1150: auch eine Liste von Feldern — ihre Worte nacheinander (Kurzzeichen, dann Bezeichnung).*
                is_array($args['label_field'] ?? null) ? $ids($args['label_field']) : absint($args['label_field'] ?? 0),
                absint($args['root'] ?? 0),
                $ids($args['exclude'] ?? []),
                $ids($args['unpickable'] ?? []),
                empty($args['preselected']) ? null : absint($args['preselected']),
                (string) preg_replace('/[^A-Za-z0-9_\-]/', '', (string) ($args['form'] ?? '')),
                ! empty($args['inline']),
                esc_url_raw(str_replace('{id}', '__ID__', (string) ($args['pick_url'] ?? ''))),
                ! empty($args['drag']),
                array_map(static fn (mixed $text): string => sanitize_text_field((string) $text), array_filter(is_array($args['suffix'] ?? null) ? $args['suffix'] : [], 'is_scalar')),
                $ids($args['preferred'] ?? []),
                // *D-1095: the module's own order of siblings — record → rank; with it a row also takes «before»/«after» drops.*
                array_map('intval', array_filter(is_array($args['rank'] ?? null) ? $args['rank'] : [], 'is_numeric')),
                ! empty($args['rank_drop']),
                ! empty($args['shared']),
                // Stefan 03.12. «Wählen: Bauteile»: what the module's chooser chooses, for the dialog's title (D-1436).
                sanitize_text_field((string) ($args['title'] ?? '')),
                // F50 (Stefan 19.12. «Unterort anlegen und so weiter als Button hinter jedem Knoten»): the module's acts per row.
                array_values(array_filter(array_map(static fn (mixed $act): ?array => is_array($act) && ! empty($act['url']) && trim((string) ($act['label'] ?? '')) !== '' ? [
                    'icon'  => sanitize_key((string) ($act['icon'] ?? '')),
                    'label' => sanitize_text_field((string) $act['label']),
                    'url'   => esc_url_raw(str_replace('{id}', '__ID__', (string) $act['url'])),
                ] : null, is_array($args['row_actions'] ?? null) ? $args['row_actions'] : [])))
            );
        }, 10, 2);

        // ⚠️ *Wähler mit `shared` stehen nur als Platzhalter in der Seite des Moduls; ihre Bäume holt es hier ab — einmal je gleichem
        // Baum (D-866), ein grosser nur als Adresse (D-898) — und setzt sie ans Ende seines Stücks, ausserhalb jedes Formulars.*
        add_filter(self::SHARED_TEMPLATES_FILTER, static fn (mixed $html): string => (is_string($html) ? $html : '')
            . (current_user_can(Rights::VIEW) ? $plugin->chooserScreen()->moduleTemplates() : ''));

        // An upgrade must not depend on somebody remembering to deactivate and activate
        // again (`CD-6`). One option read per request, and the work happens only when
        // the stored version is behind.
        // ⚠️ *D-1629, Prüftor 01.12.: on `init`, not `admin_init` — a REST call, an ability or a page with a block may be the first request
        // after a release, and the shipped nodes must stand before anything is read or buffered (record-block-check: an upgrade between
        // two renders made the second one miss its buffer). After the text domain (priority 1), before the blocks draw.*
        add_action('init', $plugin->ensureUpToDate(...), 5);
        // D-1585: the administrator holds every taxmod right; a filter and not stored capabilities, so a new right needs no migration.
        add_filter('user_has_cap', [Rights::class, 'grant'], 10, 2);
        // D-1632: the roles follow the modeller and the modules; a module's role needs no modeller release. One stored option when nothing changed.
        add_action('admin_init', [Rights::class, 'ensureRoles']);
        // D-1693 (2): a bulk action that changes records needs the right to change many — one check for every module's handler.
        add_action('admin_init', [\Taxmod\WordPress\Admin\Bar::class, 'refuseWithoutRight'], 0);
        // D-1585 step 2: one full-screen frame for every taxmod page, and the taxmod user who never leaves it.
        add_action('admin_menu', [\Taxmod\WordPress\Admin\FullScreen::class, 'capture'], PHP_INT_MAX);
        // G3 (Stefan 21.12.): the full-screen look is a stylesheet in the head, not an inline style tag in the page.
        add_action('admin_enqueue_scripts', static function (): void {
            $css = \Taxmod\WordPress\Admin\FullScreen::style();

            if ($css !== '') {
                wp_register_style('taxmod-fullscreen', false, [], self::VERSION);
                wp_enqueue_style('taxmod-fullscreen');
                wp_add_inline_style('taxmod-fullscreen', $css);
            }
        });
        add_action('in_admin_header', static fn () => print \Taxmod\WordPress\Admin\FullScreen::bar());
        add_action('admin_post_' . \Taxmod\WordPress\Admin\FullScreen::ACTION, [\Taxmod\WordPress\Admin\FullScreen::class, 'toggle']);
        // Stefan 20.12.: an act goes back to its list with the list's search and filters, for every module.
        add_filter('wp_redirect', [\Taxmod\WordPress\Admin\ListQuestion::class, 'keep']);
        add_filter('login_redirect', [\Taxmod\WordPress\Admin\TaxmodUser::class, 'loginRedirect'], 10, 3);
        add_filter('show_admin_bar', [\Taxmod\WordPress\Admin\TaxmodUser::class, 'showAdminBar']);
        // After the pages are known and before WordPress refuses a page the person may not open.
        add_action('admin_menu', [\Taxmod\WordPress\Admin\TaxmodUser::class, 'guard'], PHP_INT_MAX);
        add_action('edit_user_profile', static fn (\WP_User $user) => print \Taxmod\WordPress\Admin\TaxmodUser::field($user));
        add_action('edit_user_profile_update', [\Taxmod\WordPress\Admin\TaxmodUser::class, 'save']);

        // ⚠️ **Seitenvorlagen als Startmuster** ([D-870](../../docs/NewConcept/90-decision-log.md)) — *nur in der Verwaltung und für die
        // REST-Schnittstelle, über die der Block-Editor die Muster holt; der öffentliche Aufruf liest nichts.*
        // ⚠️ *Seit D-1187 erst, wenn der Editor die Muster wirklich abfragt — vorher las jeder Verwaltungsaufruf, jeder
        // Heartbeat und jede REST-Anfrage das Modell dafür.*
        add_filter('rest_pre_dispatch', static function (mixed $result, \WP_REST_Server $server, \WP_REST_Request $request) use ($plugin): mixed {
            if ($plugin->upgradeFailure === null && str_starts_with($request->get_route(), '/wp/v2/block-patterns')) {
                $plugin->starterPatterns()->register();
            }

            return $result;
        }, 10, 3);

        // ⚠️ **Das Modell online pflegen** ([D-911](../../docs/NewConcept/90-decision-log.md)) — *über die Abilities, die der
        // WordPress-Connector als Werkzeuge zeigt. Ohne die Abilities-API (vor WordPress 6.9) feuern die Haken nie.*
        add_action('wp_abilities_api_categories_init', static fn () => $plugin->abilities()->registerCategory());
        add_action('wp_abilities_api_init', static fn () => $plugin->abilities()->register());
        // D-1235: the print jobs as abilities — the print thread reads what CUPS did and prints again.
        add_action('wp_abilities_api_init', static fn () => (new \Taxmod\WordPress\Printing\PrintAbilities())->register());
        // Several read abilities in one request: the connector's host limits requests, not work per request.
        add_action('wp_abilities_api_init', static fn () => (new BatchAbility())->register());
        // One call after an upload: versions, new fatal errors, the start page.
        add_action('wp_abilities_api_init', static fn () => (new SiteCheckAbility())->register());

        // D-1476: what every Taxmod page took, written down after the page is sent.
        Admin\PageTimesLog::register();
        Admin\AnswerBeforeCron::register();

        // D-1488: the chooser's words in German where the site speaks it — the plugin's own translations (AR-2: through the text domain).
        add_action('init', static fn () => load_plugin_textdomain('taxmod', false, dirname(plugin_basename($plugin->file)) . '/languages'), 1);
        // D-1614: the tree's fold arrow is an icon only, so it carries its name as a tooltip.
        add_action('init', static fn () => Draw\EdgeDrawer::foldWords(__('Expand', 'taxmod'), __('Collapse', 'taxmod')), 2);

        // ⚠️ **Ein Satz aus dem Modell im Beitrag** ([D-912](../../docs/NewConcept/90-decision-log.md)).
        add_action('init', [Stylesheets::class, 'register'], 5);
        add_action('init', static fn () => (new RecordBlock($plugin->screen(...), $plugin->file))->register());
        add_action('rest_api_init', static fn () => (new RecordBlock($plugin->screen(...), $plugin->file))->registerRoutes());
        // A22, D-089: «also editing» over a record's form, renewed by the heartbeat (admin pages and admin-ajax alike).
        \Taxmod\WordPress\Admin\EditPresence::wire($plugin->file);
        // D-1612: ▶/⏸ of a duration field are an event to the server, not a new page.
        add_action('rest_api_init', static fn () => (new StopwatchRest())->registerRoutes());
        add_action('rest_api_init', static fn () => (new TimeLogRest())->registerRoutes());
    }

    /**
     * Whether this request can reach an `admin_post_*` or `wp_ajax_*` handler: admin-post.php, admin-ajax.php, or the CLI the
     * boundary checks run in (D-1187). Modules ask the same question before wiring their own handlers.
     */
    public static function handlesAdminActions(): bool
    {
        if (PHP_SAPI === 'cli') {
            return true;
        }

        return is_admin() && in_array($GLOBALS['pagenow'] ?? '', ['admin-post.php', 'admin-ajax.php'], true);
    }

    private static function wireAdminActions(self $plugin): void
    {
        // D-1434: one click acts once — for every admin-post act, before its handler runs.
        add_action('admin_init', [\Taxmod\WordPress\Admin\OnceMark::class, 'guard'], 0);
        add_action('admin_post_taxmod_node', $plugin->handleNodeAction(...));
        add_action('admin_post_' . ListPage::COLUMNS_ACTION, [ListPage::class, 'saveColumns']);
        add_action('wp_ajax_' . ListPage::DETAILS_ACTION, [ListPage::class, 'details']);
        add_action('wp_ajax_' . ListPage::TREE_STATE_ACTION, [ListPage::class, 'saveTreeState']);
        add_action('wp_ajax_' . ListPage::LIST_HEAD_ACTION, [ListPage::class, 'saveListHead']);
        // D-1545 F1: the size chosen on a list is kept for that list and user.
        add_action('wp_ajax_' . ListPage::PER_PAGE_ACTION, [ListPage::class, 'saveChosenSize']);
        // D-1550: a field choice asks for the fields of the node just chosen.
        add_action('wp_ajax_' . \Taxmod\WordPress\Admin\NodesScreen::NODE_FIELDS_ACTION, static fn () => $plugin->screen()->nodeFields());
        add_action('wp_ajax_' . \Taxmod\WordPress\Admin\NodesScreen::FIELD_VALUES_ACTION, static fn () => $plugin->screen()->fieldValues());
        // D-1413: the link dialog's search on taxmod pages finds unpublished posts too, by title, and names their state.
        \Taxmod\WordPress\Admin\LinkSearch::wire();

        // ⚠️ **Der erste Rückweg vom Rand in den Kern** ([D-666](../../docs/NewConcept/90-decision-log.md),
        // [D-627](../../docs/NewConcept/90-decision-log.md)) — *gemessen 0 REST-Routen und 0 AJAX,
        // bevor dies hier stand. Er liefert den Einstellungsbereich **einer** Feldzeile nach, damit
        // eine zugeklappte Zeile gar nicht erst aufgelöst wird. **Über `admin-post.php` und nicht über
        // eine eigene Registratur**: dieselbe Nonce und dieselbe Fähigkeitsprüfung wie jeder andere
        // Akt dieser Seite.*
        add_action(
            'admin_post_' . NodesScreen::FRAGMENT_ACTION,
            static fn () => $plugin->screen()->handleFieldSettings()
        );

        // ⚠️ *Grosse Satzdialog-Körper, beim ersten Öffnen nachgeladen (D-898).*
        add_action(
            'admin_post_' . NodesScreen::SHARED_BODY_ACTION,
            static fn () => $plugin->screen()->handleSharedBody()
        );

        // ⚠️ *Teile der Knotenseite, beim ersten Öffnen geholt: der gemeinsame Auswahlbaum, «Used by» (Ladezeit S1/S4).*
        add_action(
            'admin_post_' . NodesScreen::PAGE_PART_ACTION,
            static fn () => $plugin->screen()->handlePagePart()
        );

        // ⚠️ *Die Treffer für «jeden Satz unter Model» (D-958) — derselbe Rückweg.*
        add_action(
            'admin_post_' . NodesScreen::RECORD_SEARCH_ACTION,
            static fn () => $plugin->screen()->handleRecordSearch()
        );

        // ⚠️ *Der Baum neben dieser Suche: seine Knoten, und die Sätze eines Knotens beim Anklicken (D-1011).*
        add_action(
            'admin_post_' . NodesScreen::RECORD_NODES_ACTION,
            static fn () => $plugin->screen()->handleRecordNodes()
        );
        add_action(
            'admin_post_' . NodesScreen::RECORD_BRANCH_ACTION,
            static fn () => $plugin->screen()->handleRecordBranch()
        );
        // D-1642: die Chips eines Wählers mit Vorgaben.
        add_action(
            'admin_post_' . NodesScreen::RECORD_DEMANDS_ACTION,
            static fn () => $plugin->screen()->handleRecordDemands()
        );
        // ⚠️ *Ein neuer Satz aus dem Satzdialog, mit Namen (D-1171).*
        add_action(
            'admin_post_' . NodesScreen::RECORD_CREATE_ACTION,
            static fn () => $plugin->screen()->handleRecordCreate()
        );

        // D-1755: «+» beside a choice list — a new value in the list.
        add_action(
            'admin_post_' . \Taxmod\WordPress\Draw\EdgeDrawer::CHOICE_ADD_ACTION,
            static fn () => $plugin->screen()->handleChoiceAdd()
        );

        // ⚠️ *Die Zeilen der geerbten Felder, auf Wunsch nachgeladen (D-871) — derselbe Rückweg.*
        add_action(
            'admin_post_' . NodesScreen::INHERITED_ACTION,
            static fn () => $plugin->screen()->handleInheritedFields()
        );

        // ⚠️ **The installation's own screen** (D-397) — three decisions had been deferred to it and
        // each had its own interim: developer mode, the neutral locale, the tree's scale.
        add_action('admin_post_' . SettingsScreen::ACTION, $plugin->handleSettings(...));

        // ⚠️ **The repair surface** (D-247, U24) — decided on 2026-08-23 and never built, while the
        // three sources it names went on collecting.
        add_action('admin_post_' . CleanupScreen::ACTION, $plugin->handleCleanup(...));

        // ⚠️ **Sichern und Einspielen** ([D-908](../../docs/NewConcept/90-decision-log.md)).
        add_action('admin_post_' . BackupScreen::DOWNLOAD_ACTION, static fn () => (new BackupScreen())->handleDownload());
        add_action('admin_post_' . BackupScreen::RESTORE_ACTION, static fn () => (new BackupScreen())->handleRestore());
        add_action('admin_post_' . ChangeListImport::ACTION, static fn () => (new ChangeListImport($plugin->abilities(...)))->handle());
    }

    public function abilities(): ModelAbilities
    {
        return new ModelAbilities(
            $this->screen(...),
            $this->editor(...),
            $this->changelog(...),
            $this->frameworkNodes(...)
        );
    }

    public function starterPatterns(): WpStarterPatterns
    {
        return new WpStarterPatterns($this->editor(), new WpdbRecordRepository());
    }

    /**
     * Bring an installed copy up to date without anybody remembering to deactivate first.
     *
     * ⚠️ **Seeding runs when the schema version moved**, not on every request: a new version
     * may have brought new framework nodes — the branches did — and an installation that only
     * upgraded would otherwise never get them.
     */
    public function ensureUpToDate(): void
    {
        // ⚠️ **Ein Umbau, der scheitert, legt nicht die ganze Verwaltung lahm** ([D-909](../../docs/NewConcept/90-decision-log.md)).
        // *Ohne diesen Fang war ein Fehler hier ein weisser Bildschirm in jedem wp-admin-Aufruf — und auf einer Website ohne
        // Dateizugang kein Rückweg. So bleibt die Verwaltung bedienbar, der Hinweis nennt den Fehler, und die Seite «Backup»
        // kann einen funktionierenden Stand einspielen.*
        $this->upgradeFailure = ((string) get_option(self::ACTIVATION_FAILURE, '')) ?: null;

        // ⚠️ *Once per release and not per request (D-1187): the checks below are cheap, but asking them compiled the schema,
        // the seed and the scaffolds — about 400 KB of PHP — on every admin page and every heartbeat.*
        if ($this->upgradeFailure === null && get_option(self::UP_TO_DATE_OPTION, '') === self::VERSION) {
            return;
        }

        try {
            $this->bringUpToDate();
            $this->upgradeFailure = null;
        } catch (\Throwable $e) {
            $this->upgradeFailure = $e->getMessage();
        }

        // Earth-e2e 18.12. (update to 0.2.414): the activation ran in the PHP process that still held the previous release's classes
        // («Call to undefined method Query::rememberingRun()») and left its failure in the option. The next load had the new code and
        // brought everything up to date, but the option stayed — every ability answered «not ready», the modules fatalled, and only
        // deleting it by hand helped. A clean load with the schema where the code expects it is the proof it is over.
        if ($this->upgradeFailure === null && (int) get_option(Schema::VERSION_OPTION, 0) === Schema::VERSION) {
            delete_option(self::ACTIVATION_FAILURE);
        }

        $this->upgradeFailure ??= ((string) get_option(self::ACTIVATION_FAILURE, '')) ?: null;

        if ($this->upgradeFailure !== null) {
            add_action('admin_notices', $this->reportUpgradeFailure(...));

            return;
        }

        update_option(self::UP_TO_DATE_OPTION, self::VERSION, true);
    }

    public function reportUpgradeFailure(): void
    {
        if (! current_user_can(Rights::CONFIGURE)) {
            return;
        }

        printf(
            '<div class="notice notice-error"><p><strong>%s</strong> %s</p><p><code>%s</code></p></div>',
            esc_html__('Taxonomy Modeller:', 'taxmod'),
            esc_html__('Updating the tables failed. The model may be incomplete until a backup is restored (Taxonomy Modeller → Backup).', 'taxmod'),
            esc_html((string) $this->upgradeFailure)
        );
    }

    private function bringUpToDate(): void
    {
        // Once per release, not on every `init` (D-1187): the default language was put back on its texts once (0.1.37).
        SettingsScreen::repairNeutralLocale();

        $before = (int) get_option(Schema::VERSION_OPTION, 0);

        Schema::ensureCurrent();

        // ⚠️ *Auch hier vor der Saat, aus demselben Grund — und auch hier ohne Wirkung, sobald ein
        // Knoten steht: {@see SeedImage::importOnce()} geht an einem gewachsenen Baum vorbei.*
        (new SeedImage())->importOnce();

        if ($before !== Schema::VERSION) {
            $this->frameworkNodes()->seed();
        }

        // Its own version, because the scaffold is content and the schema is machinery — they
        // move for different reasons and must not drag each other along.
        $this->baseScaffold()->importOnce();
        $this->unitScaffold()->importOnce();
        $this->compositionScaffold()->importOnce();
        if (UnitScaffold::rateFieldId() === null) {
            $this->unitScaffold()->ensureRateField();
        }
        // D-1629: after the units, whose «Sekunde» the duration takes.
        $this->timeEntryScaffold()->importOnce();
    }

    /**
     * ⚠️ **Auch die Aktivierung fängt ihren Fehler** ([D-909](../../docs/NewConcept/90-decision-log.md)). *Gemessen am
     * 2026-10-06 auf fambach.net: ein Rest von 0.0.1 liess `install()` werfen, und WordPress verweigerte die Aktivierung
     * ganz — damit war auch die Seite «Backup» nicht erreichbar, die den Stand reparieren soll. Jetzt bleibt das Plugin
     * aktiv, der Fehler steht in einer Option und als Hinweis, und das Einspielen einer Sicherung räumt beide weg.*
     */
    public function activate(): void
    {
        try {
            $this->installFresh();
            delete_option(self::ACTIVATION_FAILURE);
            delete_option(self::UP_TO_DATE_OPTION);
        } catch (\Throwable $e) {
            update_option(self::ACTIVATION_FAILURE, $e->getMessage(), false);
        }
    }

    private function installFresh(): void
    {
        Schema::install();
        update_option(Schema::VERSION_OPTION, Schema::VERSION, true);

        // ⚠️ **Der Abzug zuerst** ([D-600](../../docs/NewConcept/90-decision-log.md)): *«eine
        // Neuinstallation entsteht künftig aus einem Abbild des gewachsenen Baums».* Er bringt die
        // **Nummern** mit — danach finden die Saat und die vier Gerüste alles vor und legen nichts
        // an. *Auf einem gewachsenen Baum tut er nichts; er ist der Anfangszustand und keine
        // Wanderung.*
        (new SeedImage())->importOnce();

        // ⚠️ **Die Standardsprache wird beim Anlegen **geschrieben**, nicht nur hergeleitet** — und
        // dass sie es nicht wurde, war mein Versäumnis. *Der Eigentümer, am 2026-09-05, auf meinen
        // Befund «die Option ist nicht gesetzt»: «aber das ist doch dein Fehler, dass du sie beim
        // Anlegen nicht gesetzt hast.» **Der Bildschirm zeigte `en_US`, gespeichert war nichts** —
        // die Anzeige fiel auf die Sprache der Website zurück, und «gewählt» war von «hergeleitet»
        // nicht zu unterscheiden.*
        //
        // ⚠️ **Die Folge, die es zu verhindern gilt:** *stellt jemand die Sprache der Website um,
        // wanderte die Standardsprache **stillschweigend mit** — und damit änderte sich, welche
        // Beschriftungen als überall gültig zählen, ohne dass jemand das Modell angefasst hätte
        // ([D-387](../../docs/NewConcept/90-decision-log.md)).*
        //
        // ⚠️ *Nur wenn nichts dasteht: eine getroffene Wahl wird nie überschrieben.*
        if (get_option(SettingsScreen::NEUTRAL_LOCALE, '') === '') {
            $site = get_locale();

            update_option(SettingsScreen::NEUTRAL_LOCALE, $site === '' ? 'en_US' : $site, true);
        }

        $this->frameworkNodes()->seed();
        $this->baseScaffold()->importOnce();
        $this->unitScaffold()->importOnce();
        $this->compositionScaffold()->importOnce();
        if (UnitScaffold::rateFieldId() === null) {
            $this->unitScaffold()->ensureRateField();
        }
        // D-1629: after the units, whose «Sekunde» the duration takes.
        $this->timeEntryScaffold()->importOnce();

        // ⚠️ *Nach der Saat: `install()` lief vor ihr, ohne Wurzel, und der Abzug kennt die Einstellung `hidden` noch nicht
        // ([D-1144](../../docs/NewConcept/90-decision-log.md)). Steht sie, tut der Aufruf nichts.*
        Schema::declareHiddenAtRoot();

        // ⚠️ *Die lesbaren Sichten tragen die Standardsprache in sich und entstanden in `install()` oben, bevor der Abzug sie setzte —
        // auf einer deutschen Website mit `de_DE` statt `en_US`, und jeder Knoten hiess dort leer, bis zur nächsten Fassung (die
        // Knotensuche des Datensatzblocks fand nichts). Gemessen im Grenzlauf 2026-11-17 ([D-1427](../../docs/NewConcept/90-decision-log.md)).*
        Schema::buildTheReadableViews();
    }

    /**
     * The answer of {@see SIMILAR_RECORDS_FILTER}: the door's list, or the refusal as a `WP_Error` (`CD-10`) — an empty list
     * would read as «no duplicate» when the question was never answered.
     *
     * @param mixed                $answer  `mixed`: what an earlier filter answered, replaced
     * @param array<int, string|list<string>> $values
     * @param list<int>            $identifierFields
     * @param list<int>            $nameFields
     * @param array<string, mixed> $options `mixed`: exclude (list<int>), threshold (float), limit (int)
     * @return list<array<string, mixed>>|\WP_Error
     */
    public static function similarRecords(mixed $answer, int $root, array $values, array $identifierFields = [], array $nameFields = [], array $options = []): array|\WP_Error
    {
        try {
            return ModelDoor::shared()->similarRecords(
                $root,
                $values,
                array_values(array_map('intval', $identifierFields)),
                array_values(array_map('intval', $nameFields)),
                array_values(array_map('intval', (array) ($options['exclude'] ?? []))),
                isset($options['threshold']) ? (float) $options['threshold'] : null,
                (int) ($options['limit'] ?? 20)
            );
        } catch (\Taxmod\Core\Exception\ModelDoorRefused $e) {
            return new \WP_Error('taxmod_refused', $e->getMessage());
        }
    }

    /** Moves the maintenance pages — Cleanup, Backup, Configuration — to the foot of the one Taxmod menu, after every module's pages (D-1028). */
    public static function maintenanceLast(): void
    {
        global $submenu;

        if (! isset($submenu['taxmod']) || ! is_array($submenu['taxmod'])) {
            return;
        }

        $maintenance = [CleanupScreen::PAGE, BackupScreen::PAGE, 'taxmod-settings'];
        $last = [];

        foreach ($submenu['taxmod'] as $position => $entry) {
            $at = array_search($entry[2] ?? '', $maintenance, true);

            if ($at !== false) {
                $last[$at] = $entry;
                unset($submenu['taxmod'][$position]);
            }
        }

        ksort($last);
        $submenu['taxmod'] = [...array_values($submenu['taxmod']), ...array_values($last)];
    }

    public function registerMenu(): void
    {
        $hook = add_menu_page(
            __('Taxonomy Modeller', 'taxmod'),
            __('Taxonomy Modeller', 'taxmod'),
            Rights::MODEL,
            'taxmod',
            fn () => print $this->screen()->render(),
            'dashicons-networking',
            30
        );

        // ⚠️ **A sub-page and not a second top-level menu.** It configures the modeller, so it
        // belongs under it — and it is the screen [OQ-039](../../../docs/NewConcept/91-open-questions.md)
        // has been waiting for since Package 4.
        $unterseiten = [];

        $unterseiten[] = add_submenu_page(
            'taxmod',
            // ⚠️ **`Configuration`, nicht `Installation`** ([D-703](../../docs/NewConcept/90-decision-log.md)).
            // *Sein Wort: «ich würd es lieber in configutation umbennen». **Und der zweite Grund ist,
            // dass «Installation» im Modell schon etwas anderes heisst**: die reservierte Identität am
            // Kopf der Auflösungskette ([D-079](../../docs/NewConcept/90-decision-log.md)). Ein Wort
            // für zwei Dinge, und die Seite trug das falsche davon.*
            __('Configuration', 'taxmod'),
            __('Configuration', 'taxmod'),
            Rights::CONFIGURE,
            // ⚠️ *Der Schlüssel bleibt: **er ist eine Adresse, kein Name.** Ein Lesezeichen auf
            //  `page=taxmod-settings` bricht, wenn er sich ändert, und niemand liest ihn.
            //  D-703 nennt das ausdrücklich als Teil der Entscheidung.*
            'taxmod-settings',
            fn () => print (new SettingsScreen())->render()
        );
        // D-1741 (09.12.2026): a module tab that moved to the logistics — its old address leads there.
        add_action('load-' . (string) end($unterseiten), SettingsScreen::leadToMovedTab(...));

        // ⚠️ **`Cleanup` at last** ([D-247](../../docs/NewConcept/90-decision-log.md), decided
        // 2026-08-23): *«nodes that have no connections any more, or settings that broke because
        // something was deleted»*. It is **not a feature but a repair surface**
        // ([U24](../../docs/NewConcept/20-interaction.md)), which is why it is a page of its own and
        // not a button on the modelling screen — nothing here happens in passing.
        $unterseiten[] = add_submenu_page(
            'taxmod',
            __('Cleanup', 'taxmod'),
            __('Cleanup', 'taxmod'),
            Rights::CONFIGURE,
            CleanupScreen::PAGE,
            fn () => print $this->cleanupScreen()->render()
        );

        $unterseiten[] = add_submenu_page(
            'taxmod',
            __('Backup', 'taxmod'),
            __('Backup', 'taxmod'),
            Rights::CONFIGURE,
            BackupScreen::PAGE,
            fn () => print (new BackupScreen())->render((new ChangeListImport($this->abilities(...)))->render())
        );

        // ⚠️ **An den eigenen Haken jeder Seite**, damit das Stilblatt nicht auf jeder Seite in
        // `wp-admin` landet. *`add_menu_page()` und `add_submenu_page()` geben den Haken zurück,
        // weshalb die Verdrahtung hier steht und nicht neben den anderen Haken in `boot()`.*
        //
        // ⚠️ **Hier stand nur `$hook`, und damit bekamen die beiden Unterseiten das Stilblatt nie**
        // ([D-696](../../docs/NewConcept/90-decision-log.md)). *Sein Befund an der
        // Konfigurationsseite: «sehe aber nix» — drei Spalten standen da, aber als gewöhnliche
        // Kästchen ohne Breiten und ohne Schiebeschalter. **Nicht der Zwischenspeicher des Browsers,
        // sondern eine Datei, die nie angefordert wurde.** Und es galt für die Aufräumseite genauso,
        // seit es sie gibt.*
        foreach ([$hook, ...$unterseiten] as $seite) {
            if ($seite !== false) {
                add_action('admin_print_styles-' . $seite, $this->enqueueStyle(...));
            }
        }
    }

    /**
     * The modelling screen's stylesheet — a real file, and only on that screen.
     *
     * ⚠️ **It used to be an inline style block inside the screen class**, and the owner asked the question
     * that settles it: *do you put that in a taxmod css or do you hard-code it?* Hard-coded, and fine
     * while it was three lines for the tree; at forty it was a stylesheet living in a PHP string —
     * every quote escaped, no editor help, re-sent on every page load rather than cached.
     *
     * ⚠️ **Hooked on the screen's own hook rather than on `admin_enqueue_scripts` broadly**, so it is
     * not loaded onto every page in `wp-admin`. *`add_menu_page()` returns that hook, which is why the
     * enqueue is wired here and not beside the other hooks in `boot()`.*
     *
     * ⚠️ **Versioned with the plugin** so a released change actually reaches a browser that has the
     * old file cached. **And `dashicons` is declared a dependency**, because the icon chooser draws
     * glyphs as *characters* in a `<select>` and needs the font present — on an admin page WordPress
     * loads it anyway, and depending on that would be depending on an accident.
     */
    public function enqueueStyle(): void
    {
        // ⚠️ **The URL is built from the *plugin folder*, not from `$this->file`, and that was a real
        // bug that shipped for an hour.** This repository is developed in `…/source/wp-taxonomy-tree`
        // and reaches `wp-content/plugins` through a **junction**, which is not a symlink — so
        // `plugins_url()` cannot relate the real path to the plugins directory and simply concatenates
        // it, producing
        // `…/wp-content/plugins/C:/Devel/Wordpress/source/wp-taxonomy-tree/assets/admin.css`.
        //
        // ⚠️ *The stylesheet therefore never loaded, and I told the owner to reload — twice — because
        // my own check had built a path by hand and so measured the wrong thing. He said the screen
        // still looked wrong and he was right. **A check that constructs what it is verifying verifies
        // nothing.***
        //
        // ⚠️ **The folder name is the one fact that holds on both sides**, because WordPress loads the
        // plugin as `<folder>/<file>` and the junction keeps the folder name — so this asks
        // `plugins_url()` about a path it can actually relate.
        wp_enqueue_style(
            'taxmod-admin',
            plugins_url('assets/admin.css', WP_PLUGIN_DIR . '/' . basename(dirname($this->file)) . '/' . basename($this->file)),
            // ⚠️ **`buttons` is a dependency because this stylesheet overrides it.** `.taxmod-icon-button`
            // and WordPress's `.button` are both a single class, so they have **the same specificity**
            // and the later one wins — and without declaring the dependency, «later» was not ours to
            // decide. *The owner reported the boxes around the icons twice; my first two explanations
            // were about the wrong element entirely.*
            ['dashicons', 'buttons'],
            // ⚠️ **The file's own change time, not the plugin version, while this is being built.**
            // The owner reloaded three times on a stylesheet that was already correct because the
            // browser held the previous one — `VERSION` moves once per release, and during a session
            // like today it moves never. *`filemtime` makes every save a new URL, which is what a
            // person clicking Reload expects. It becomes `self::VERSION` when the screen settles.*
            (string) (@filemtime($this->path('assets/admin.css')) ?: self::VERSION)
        );
        // D-1668, D-1670–D-1677: the look of the page — cards, head with log line, process bar, tiles, tabs, bar, table. A file of
        // its own after admin.css, so it overrides the older look without touching it.
        wp_enqueue_style('taxmod-screen', plugins_url('assets/screen.css', WP_PLUGIN_DIR . '/' . basename(dirname($this->file)) . '/' . basename($this->file)),
            ['taxmod-admin'], (string) (@filemtime($this->path('assets/screen.css')) ?: self::VERSION));

        // D-1269 (D-397, D-495): the icon size he picks reaches every page with this stylesheet, a module's page too, not
        // only the modeller's own wrapper — before, a module page fell back to the file's 17px whatever he had chosen.
        static $sized = false;

        if (! $sized) {
            $sized = true;
            wp_add_inline_style('taxmod-admin', ':root{--taxmod-icon:' . SettingsScreen::defaultIconSize() . 'px}');
        }

        $this->enqueueScript();

        // The shared confirm dialog (D-1186): small, and on every page that has the stylesheet, so no page needs `window.confirm`.
        wp_enqueue_script(
            'taxmod-confirm',
            plugins_url('assets/confirm-dialog.js', WP_PLUGIN_DIR . '/' . basename(dirname($this->file)) . '/' . basename($this->file)),
            [],
            (string) (@filemtime($this->path('assets/confirm-dialog.js')) ?: self::VERSION),
            true
        );
        // The message field beside the heading (D-1203): what just happened, in one place, with the last messages behind it.
        wp_enqueue_script(
            'taxmod-messages',
            plugins_url('assets/messages.js', WP_PLUGIN_DIR . '/' . basename(dirname($this->file)) . '/' . basename($this->file)),
            [],
            (string) (@filemtime($this->path('assets/messages.js')) ?: self::VERSION),
            true
        );
        // Stefan 28.12.2026: a long text field is as high as its words (EdgeDrawer LongText, `data-taxmod-grow`).
        wp_enqueue_script(
            'taxmod-grow',
            plugins_url('assets/grow.js', WP_PLUGIN_DIR . '/' . basename(dirname($this->file)) . '/' . basename($this->file)),
            [],
            (string) (@filemtime($this->path('assets/grow.js')) ?: self::VERSION),
            true
        );
        // Stefan 01.01.2027 (revision «Freigegeben am»): a date and time is picked in one dialog with «OK» once day and time are
        // both chosen, preset with today and now, read as TT.MM.JJJJ HH:MM; a half entry blocks the save (assets/moment-picker.js).
        wp_enqueue_script(
            'taxmod-moment-picker',
            plugins_url('assets/moment-picker.js', WP_PLUGIN_DIR . '/' . basename(dirname($this->file)) . '/' . basename($this->file)),
            [],
            (string) (@filemtime($this->path('assets/moment-picker.js')) ?: self::VERSION),
            true
        );
        wp_add_inline_script('taxmod-moment-picker', 'window.taxmodMomentWords=' . wp_json_encode([
            'choose'        => __('Choose date and time', 'taxmod'),
            'chooseDay'     => __('Choose date', 'taxmod'),
            'time'          => __('Time', 'taxmod'),
            'now'           => __('Now', 'taxmod'),
            'today'         => __('Today', 'taxmod'),
            'clear'         => __('Clear', 'taxmod'),
            'ok'            => __('OK', 'taxmod'),
            'cancel'        => __('Cancel', 'taxmod'),
            'previous'      => __('Previous month', 'taxmod'),
            'next'          => __('Next month', 'taxmod'),
            'incomplete'    => __('Enter date and time completely (DD.MM.YYYY HH:MM).', 'taxmod'),
            'incompleteDay' => __('Enter the date completely (DD.MM.YYYY).', 'taxmod'),
            /* translators: %s: the earliest date allowed */
            'early'         => __('Not before %s.', 'taxmod'),
            /* translators: %s: the latest date allowed */
            'late'          => __('Not after %s.', 'taxmod'),
        ]) . ';', 'before');
        // D-1668 (5), D-1671: «Speichern» is grey until its form changed. Small, and wherever the stylesheet is, as the two above.
        wp_enqueue_script(
            'taxmod-save-state',
            plugins_url('assets/save-state.js', WP_PLUGIN_DIR . '/' . basename(dirname($this->file)) . '/' . basename($this->file)),
            [],
            (string) (@filemtime($this->path('assets/save-state.js')) ?: self::VERSION),
            true
        );
        // F36 (D-1680 L8): the words of the question when a page with unsaved changes is left by a link.
        wp_add_inline_script('taxmod-save-state', 'window.taxmodLeaveWords=' . wp_json_encode([
            'title'   => __('Unsaved changes', 'taxmod'),
            'text'    => __('This page has changes that are not saved yet.', 'taxmod'),
            'save'    => __('Save', 'taxmod'),
            'discard' => __('Discard', 'taxmod'),
            'several' => __('Several forms on this page have changes that are not saved yet. Save each with its own «Save», or discard them.', 'taxmod'),
            // F62: before a status step (`data-taxmod-leaves`).
            'stepText' => __('This page has changes that are not saved yet. Save them before going on?', 'taxmod'),
            'saveGo'   => __('Save and go on', 'taxmod'),
            'goOn'     => __('Go on without saving', 'taxmod'),
        ]) . ';', 'before');
        // The live building block (D-1340): a search answers without loading the page, and what is typed stays.
        wp_enqueue_script(
            self::LIVE_SCRIPT,
            plugins_url('assets/live.js', WP_PLUGIN_DIR . '/' . basename(dirname($this->file)) . '/' . basename($this->file)),
            [],
            (string) (@filemtime($this->path('assets/live.js')) ?: self::VERSION),
            true
        );
        // D-1560: the words of the bar that says the page is working.
        // «Scannbar» (Stefan 2026-12-18): the camera button beside a scannable input. Small; ZXing for browsers without a native
        // BarcodeDetector is loaded by the script only on the first scan, from this plugin.
        $base = WP_PLUGIN_DIR . '/' . basename(dirname($this->file)) . '/' . basename($this->file);
        wp_enqueue_script(self::SCAN_SCRIPT, plugins_url('assets/scan.js', $base), [self::LIVE_SCRIPT, 'taxmod-messages'],
            (string) (@filemtime($this->path('assets/scan.js')) ?: self::VERSION), true);
        wp_add_inline_script(self::SCAN_SCRIPT, 'window.taxmodScan=' . wp_json_encode([
            'fallback' => plugins_url('assets/vendor/barcode-detector/ponyfill.js', $base),
            'wasm'     => plugins_url('assets/vendor/barcode-detector/zxing_reader.wasm', $base),
            'letters'  => array_keys(\Taxmod\WordPress\Printing\LabelKinds::all()),
            'words'    => [
                'title'    => __('Scan with the camera', 'taxmod'),
                'cancel'   => __('Cancel', 'taxmod'),
                'noCamera' => __('The camera could not be started.', 'taxmod'),
                /* translators: %s is the code the camera read. */
                'wrong'    => __('Not a code for this field: %s', 'taxmod'),
            ],
        ]) . ';', 'before');
        // Stefan 2026-12-28: the scan field in the head — hand scanner without a click, process fields first ({@see HeadScan}).
        wp_enqueue_script(self::HEAD_SCAN_SCRIPT, plugins_url('assets/head-scan.js', $base), ['taxmod-messages'],
            (string) (@filemtime($this->path('assets/head-scan.js')) ?: self::VERSION), true);
        wp_add_inline_script(self::HEAD_SCAN_SCRIPT, 'window.taxmodHeadScan=' . wp_json_encode(['words' => \Taxmod\WordPress\Admin\HeadScan::words()]) . ';', 'before');
        wp_add_inline_script(self::LIVE_SCRIPT, 'window.taxmodLiveWords=' . wp_json_encode([
            'loading' => __('Loading …', 'taxmod'),
            'saving'  => __('Saving …', 'taxmod'),
        ]) . ';', 'before');
        wp_add_inline_script('taxmod-messages', 'window.taxmodMessageWords=' . wp_json_encode([
            'none'        => __('No messages yet.', 'taxmod'),
            'recent'      => __('Recent messages', 'taxmod'),
            'error'       => __('Error', 'taxmod'),
            'close'       => __('Close', 'taxmod'),
            'server'      => __('The server answered with an error (HTTP %s). The action was not carried out.', 'taxmod'),
            'refused'     => __('The action failed: %s', 'taxmod'),
            'refusedBare' => __('The action failed without a reason.', 'taxmod'),
            'network'     => __('No answer from the server. The action was not carried out.', 'taxmod'),
            'script'      => __('Error on the page: %s. The action was probably not carried out.', 'taxmod'),
        ]) . ';', 'before');
        wp_add_inline_script('taxmod-confirm', 'window.taxmodConfirmWords=' . wp_json_encode([
            'title'  => __('Please confirm', 'taxmod'),
            'ok'     => __('Confirm', 'taxmod'),
            'cancel' => __('Cancel', 'taxmod'),
        ]) . ';', 'before');
    }

    /**
     * The one script this screen has, and the reason it is one line of work and one decision.
     *
     * ⚠️ **This screen was scriptless on purpose** — `form="…"` submits a panel from outside it, a
     * nameless checkbox opens the chooser dialog, `<details>` holds the fold state. The owner asked
     * three times for the tree to stay where it was, and the scriptless answer — a `#fragment` — can
     * only **place** the selected row, never **preserve** the offset. *Told that plainly, he chose the
     * script* ([D-408](../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ **In the footer, and that is not a detail.** The tree has to exist before the offset can be
     * written to it, and `in_footer` is the version of that which needs no readiness handshake beyond
     * the one the script already makes.
     *
     * ⚠️ *Same junction-safe URL as the stylesheet, for the same reason: `plugins_url()` cannot relate
     * this repository's real path to the plugins directory, so the **folder name** is the one fact that
     * holds on both sides.*
     */
    public function enqueueScript(): void
    {
        // ⚠️ **Der Linkdialog von WordPress** ([D-857](../../docs/NewConcept/90-decision-log.md)) — sein Wort: *«ja bau den wp linkdialog
        // ein»*. Derselbe Dialog wie im Editor: Adresse, Linktext, Suche in den eigenen Inhalten. Er braucht sein Skript, sein Stilblatt und
        // sein Markup im Fuss der Seite.
        wp_enqueue_script('wplink');
        wp_enqueue_style('editor-buttons');
        // ⚠️ *Und die Mediathek (D-858) — sein Wort: «für datei sollte die mediathek geöffnet werden». Sie lädt auch selbst hoch.*
        wp_enqueue_media();

        if (! has_action('admin_footer', [$this, 'printLinkDialog'])) {
            add_action('admin_footer', [$this, 'printLinkDialog']);
        }

        $this->registerTreeShow();
        wp_enqueue_script(
            'taxmod-admin',
            plugins_url('assets/admin.js', WP_PLUGIN_DIR . '/' . basename(dirname($this->file)) . '/' . basename($this->file)),
            [self::TREE_SHOW_SCRIPT],
            (string) (@filemtime($this->path('assets/admin.js')) ?: self::VERSION),
            true
        );
        wp_add_inline_script('taxmod-admin', 'window.taxmodPictureWords=' . wp_json_encode([
            'title' => __('Make title picture', 'taxmod'),
            'is'    => __('Title picture', 'taxmod'),
        ]) . ';', 'before');

        // Stefan 2026-12-28: «+ media library» at a picture list asks view and origin first and fills the picture's texts.
        \Taxmod\WordPress\Media\PictureUpload::enqueue(
            plugins_url('assets/picture-upload.js', WP_PLUGIN_DIR . '/' . basename(dirname($this->file)) . '/' . basename($this->file)),
            (string) (@filemtime($this->path('assets/picture-upload.js')) ?: self::VERSION)
        );

        // Stefan 15.12.2026: an address with its caption in a record's form is a list of links, its fields in a dialog with a search of
        // the posts (assets/link-list.js); the table stays in the form and sends as before.
        wp_enqueue_script(
            'taxmod-link-list',
            plugins_url('assets/link-list.js', WP_PLUGIN_DIR . '/' . basename(dirname($this->file)) . '/' . basename($this->file)),
            ['taxmod-admin'],
            (string) (@filemtime($this->path('assets/link-list.js')) ?: self::VERSION),
            true
        );
        wp_add_inline_script('taxmod-link-list', 'window.taxmodLinkListWords=' . wp_json_encode([
            'add'        => __('Add link', 'taxmod'),
            'edit'       => __('Edit link', 'taxmod'),
            'empty'      => __('New link', 'taxmod'),
            'search'     => __('Find post', 'taxmod'),
            'searchHint' => __('Title of a post or page …', 'taxmod'),
            'none'       => __('Nothing found', 'taxmod'),
            'cancel'     => __('Cancel', 'taxmod'),
            'apply'      => __('Take over', 'taxmod'),
        ]) . ';', 'before');

        // ⚠️ *Der Code-Editor (D-1180) ist der von WordPress — CodeMirror mit Hervorhebung und JSON-Prüfung beim Tippen. Wer die
        // Hervorhebung im Profil abgeschaltet hat, bekommt `false` und behält das schlichte Textfeld.*
        $codeEditor = wp_enqueue_code_editor(['type' => 'application/json']);

        if ($codeEditor !== false) {
            wp_add_inline_script('taxmod-admin', 'window.taxmodCodeEditor = ' . wp_json_encode($codeEditor) . ';', 'before');
        }
    }

    /**
     * Das Markup des Linkdialogs und das verborgene Textfeld, in das er seinen Link schreibt ([D-857](../../docs/NewConcept/90-decision-log.md)).
     * *Der Dialog schreibt `<a href="…">Text</a>` in ein Textfeld; das Skript liest daraus Adresse und Beschriftung.*
     */
    public function printLinkDialog(): void
    {
        if (! class_exists('_WP_Editors', false)) {
            require_once ABSPATH . WPINC . '/class-wp-editor.php';
        }

        echo '<textarea id="taxmod-wplink-target" hidden aria-hidden="true"></textarea>';
        \_WP_Editors::wp_link_dialog();
    }

    /** Registered once by whichever needs it first — admin.js or the side tree (D-1418). */
    private function registerTreeShow(): void
    {
        if (wp_script_is(self::TREE_SHOW_SCRIPT, 'registered')) {
            return;
        }

        wp_register_script(
            self::TREE_SHOW_SCRIPT,
            plugins_url('assets/tree-show.js', WP_PLUGIN_DIR . '/' . basename(dirname($this->file)) . '/' . basename($this->file)),
            [],
            (string) (@filemtime($this->path('assets/tree-show.js')) ?: self::VERSION),
            true
        );
    }

    /** D-1227: sort, group and filter on every list, the script `Admin\Table::list()` asks for; beside it the side tree's (`ListPage::sideTree()`). */
    public function registerListHead(): void
    {
        $this->registerTreeShow();
        wp_register_script(
            self::SIDE_TREE_SCRIPT,
            plugins_url('assets/side-tree.js', WP_PLUGIN_DIR . '/' . basename(dirname($this->file)) . '/' . basename($this->file)),
            [self::TREE_SHOW_SCRIPT],
            (string) (@filemtime($this->path('assets/side-tree.js')) ?: self::VERSION),
            true
        );

        wp_register_script(
            self::STOPWATCH_SCRIPT,
            plugins_url('assets/stopwatch.js', WP_PLUGIN_DIR . '/' . basename(dirname($this->file)) . '/' . basename($this->file)),
            [],
            (string) (@filemtime($this->path('assets/stopwatch.js')) ?: self::VERSION),
            true
        );

        wp_register_script(
            self::LIST_HEAD_SCRIPT,
            plugins_url('assets/list-head.js', WP_PLUGIN_DIR . '/' . basename(dirname($this->file)) . '/' . basename($this->file)),
            [],
            (string) (@filemtime($this->path('assets/list-head.js')) ?: self::VERSION),
            true
        );
        wp_add_inline_script(self::LIST_HEAD_SCRIPT, 'window.taxmodListHeadWords=' . wp_json_encode([
            'search'       => __('Filter the whole table …', 'taxmod'),
            'group'        => __('Group by', 'taxmod'),
            'noGroup'      => __('No grouping', 'taxmod'),
            'empty'        => __('(empty)', 'taxmod'),
            'filterRow'    => __('Filter row', 'taxmod'),
            /* translators: %s: column */
            'filterColumn' => __('Filter %s', 'taxmod'),
            /* translators: 1: rows shown, 2: rows in the list */
            'count'        => __('%1$d of %2$d', 'taxmod'),
            /* translators: 1: rows shown, 2: rows on this page (the list has more pages) */
            'countPage'    => __('%1$d of %2$d on this page', 'taxmod'),
            // Plan 2.0: the column chooser of every list, its choice kept per user.
            'columns'      => __('Columns', 'taxmod'),
            'startingSet'  => __('Starting set', 'taxmod'),
            'csv'          => __('Export CSV', 'taxmod'),
            'user'         => (string) get_current_user_id(),
            // Stefan 23.12.: the heads this user left, kept on the server, the same on every device.
            'heads'        => (object) ListPage::listHeads(),
            'ajax'         => admin_url('admin-ajax.php'),
            'nonce'        => wp_create_nonce(ListPage::LIST_HEAD_ACTION),
        ]) . ';', 'before');
    }

    /** A path inside the plugin folder, from the file `boot()` was given. */
    private function path(string $inside): string
    {
        return dirname($this->file) . '/' . $inside;
    }

    public function handleSettings(): void
    {
        (new SettingsScreen())->handlePost();
    }

    public function handleNodeAction(): void
    {
        // D-1485: a save read every node and relation once per field — 128 statements for a plain record, 59 of them asked
        // before. Every writing statement empties the memory by itself, and a locking read never uses it.
        Persistence\Query::remembering(fn () => $this->screen()->handlePost());
    }

    public function handleCleanup(): void
    {
        $this->cleanupScreen()->handlePost();
    }

    /**
     * The repair surface, wired.
     *
     * ⚠️ **Public for the same reason {@see self::screen()} is**: a boundary check has to be able to
     * render it. *A screen nothing renders in a check is a screen a fatal error reaches before anybody
     * else does, which is what happened on 2026-08-25.*
     *
     * ⚠️ *`Residue` gets **the** changelog and not a new one — the bracket in
     * {@see CleanupScreen::handlePost()} and the rows `Residue` writes have to be the same act
     * ([D-470](../../docs/NewConcept/90-decision-log.md)).*
     */
    public function cleanupScreen(): CleanupScreen
    {
        return new CleanupScreen(
            new Residue(
                $this->frameworkNodes(),
                new WpdbLabelRepository(),
                $this->changelog(),
                // ⚠️ *Die vierte Quelle misst Datensätze, deren Knoten fort ist, und entfernt sie
                // über dieselbe Methode wie `clearTrash()` — nicht über ein eigenes `DELETE`.*
                new WpdbRecordRepository()
            ),
            new ResidueMarkup(),
            $this->changelog()
        );
    }

    public function editor(): ModelEditor
    {
        return new ModelEditor(
            new WpdbNodeRepository(),
            new WpdbRelationRepository(),
            $this->frameworkNodes(),
            $this->changelog(),
            // ⚠️ **Only `duplicate()` reads this** — a copy has to resolve exactly like its
            // original, so its own labels travel with it.
            new WpdbLabelRepository(),
            // ⚠️ **Damit `clearTrash()` die Daten mitnimmt** — [C102](../../docs/NewConcept/10-domain-core.md):
            // *ein Record ohne seinen Knoten ist undenkbar.* Ohne dieses Argument überlebten die Records
            // ihren Knoten, während der Docblock der Methode behauptete, sie gingen mit.
            new WpdbRecordRepository(),
            new WpdbSettingsRepository()
        );
    }

    /**
     * Prefixes and base units, under `Constants`.
     *
     * ⚠️ **Its own version beside the data types', because they are different deliveries.** Raising
     * one must not re-enter the other; that is the same reason the scaffold's version is separate
     * from the schema's.
     */
    public function unitScaffold(): UnitScaffold
    {
        return new UnitScaffold(
            $this->editor(),
            $this->frameworkNodes(),
            // ⚠️ *Mit Changelog und Knoten-Repository, damit eine Labelaenderung in der Geschichte
            // steht ([D-489]) und `owner_kind` nicht geraten wird.*
            new Labels(new WpdbLabelRepository(), SettingsScreen::neutralLocale(), $this->changelog()),
            $this->typeNodes(),
            $this->settingsEditor()
        );
    }

    private ?\Taxmod\Core\Service\SettingsEditor $settingsEditor = null;

    /** Der eine Schreiber in das Einstellungsmodell — für die Maske wie für das Einheitengerüst. */
    private function settingsEditor(): \Taxmod\Core\Service\SettingsEditor
    {
        return $this->settingsEditor ??= new \Taxmod\Core\Service\SettingsEditor(
            new WpdbSettingsRepository(),
            new WpdbNodeRepository(),
            $this->settingsResolver(),
            ShippedRenderers::registry(),
            ShippedConverters::registry(),
            $this->changelog(),
            // ⚠️ *Damit eine gewählte Zusatzfunktion ihren Namen findet (D-845).*
            ShippedAddons::registry(),
            // D-1259: what modules declare for groups is settable at a node like any setting.
            ModelDoor::propertyTypes()
        );
    }

    /**
     * The composed types the concept names as its own test — an address, a dimension, a recipe.
     *
     * ⚠️ **After the unit scaffold, and that ordering is load-bearing.** `Dimension` and `Backrezept`
     * are built out of `Einheitenwert`, which the unit delivery owns; run the other way round and the
     * scaffold refuses rather than creating a second node of that name.
     */
    public function compositionScaffold(): CompositionScaffold
    {
        return new CompositionScaffold(
            $this->editor(),
            $this->frameworkNodes(),
            $this->typeNodes()
        );
    }

    /** D-1629: the shipped «Zeiteintrag», laid through the change list as one act. */
    public function timeEntryScaffold(): TimeEntryScaffold
    {
        return new TimeEntryScaffold($this->abilities(...), $this->frameworkNodes(), $this->typeNodes());
    }

    private function baseScaffold(): BaseScaffold
    {
        return new BaseScaffold(
            $this->editor(),
            $this->frameworkNodes(),
            // ⚠️ **The seed writes down which node each type became** ([D-510](../../docs/NewConcept/90-decision-log.md)),
            // and everything afterwards reads that id instead of a name.
            $this->typeNodes()
        );
    }

    /**
     * ⚠️ **One per request, and the `??=` is the whole point.** *This was a factory that built a new
     * one on every call, and it is called **17 times** — so the store inside
     * {@see SeededFrameworkNodes} was memoising into up to seventeen separate empty caches. Measured
     * on one page: **13 single-node reads, 7 of them the four branch roots**, which is impossible with
     * one instance and inevitable with several.*
     *
     * ⚠️ *Safe for the reason that class already documents: a framework node cannot move
     * ([D-194](../../docs/NewConcept/90-decision-log.md)), and the one thing that creates them —
     * `seed()` — clears the caches itself. **Sharing the instance is what its own comment assumed all
     * along.***
     *
     * ⚠️ *The owner asked for exactly this and nothing more: «we should simply make sure objects are
     * not loaded twice» — not the whole-model store, which stays a thought model
     * ([D-455](../../docs/NewConcept/90-decision-log.md)).*
     */
    /**
     * The one changelog, shared by everything that writes to it.
     *
     * ⚠️ **This had to become one object before an act could have a number.** *`new WpdbChangelog(…)`
     * stood **seven** times in this file — the editor got one, each of the four `Settings` got one,
     * the framework seeder got one, the screen's settings got one. That cost nothing while a group id
     * was handed out per write, and it makes the bracket
     * ([list row 45](../../../docs/NewConcept/97-implementation-plan.md#the-working-list)) impossible:
     * `beginAct()` on the screen's copy would say nothing to the editor's copy, and the act would
     * still fall into as many groups as it had writers.*
     *
     * ⚠️ *Same reason `frameworkNodes()` below is memoised, and the same shape. **A collaborator that
     * holds state has to be one collaborator** — which is a thing worth checking for the next one,
     * because seven copies of a stateless object were merely wasteful and seven copies of this one
     * were wrong.*
     */
    private ?WpdbChangelog $changelog = null;

    private function changelog(): WpdbChangelog
    {
        return $this->changelog ??= new WpdbChangelog(new SystemClock());
    }

    /**
     * The type bindings, one object for the same reason the framework nodes are one.
     *
     * ⚠️ *It caches the eleven option reads for the life of the request
     * ([D-510](../../docs/NewConcept/90-decision-log.md)), and the ancestor walk in
     * {@see Rendering} asks it once per level of every field on the page. **Several copies would
     * mean several empty caches**, which is exactly the fault `frameworkNodes()` was memoised for.*
     */
    private ?SeededTypeNodes $typeNodes = null;

    private function typeNodes(): SeededTypeNodes
    {
        return $this->typeNodes ??= new SeededTypeNodes(new WpdbNodeRepository(), $this->frameworkNodes());
    }

    private ?SeededFrameworkNodes $frameworkNodes = null;

    private function frameworkNodes(): SeededFrameworkNodes
    {
        return $this->frameworkNodes ??= new SeededFrameworkNodes(
            new WpdbNodeRepository(),
            new WpdbRelationRepository(),
            // ⚠️ *Hier standen zwei Argumente mehr, als {@see SeededFrameworkNodes} Parameter hat —
            // PHP nimmt überzählige Argumente wortlos an. Beim Streichen des Id-Vergebers (TASK-004)
            // fielen sie auf und gehen mit.*
            $this->changelog()
        );
    }

    /** @var array{0: int, 1: NodesScreen}|null The screen that draws the choosers and field controls of modules and the state of writing it was built at ({@see self::chooserScreen()}). */
    private ?array $chooserScreen = null;

    /**
     * One screen for every chooser and field control a module asks for in a request — until something is written, then a new one.
     *
     * ⚠️ *Measured 2026-11-18 on the stock's «Angekommen»: a chooser per purchase row, and each built the whole screen anew —
     * 27 statements a row before anything was drawn. One screen lets the rows share what they read
     * ({@see NodesScreen::recordChooserForModule()}). **What it read is only good until the next write**
     * ({@see Persistence\Query::writes()}): a module that writes and then draws a chooser in the same request gets a fresh screen.*
     */
    public function chooserScreen(): NodesScreen
    {
        $now = Persistence\Query::writes();

        if ($this->chooserScreen === null || $this->chooserScreen[0] !== $now) {
            $this->chooserScreen = [$now, $this->screen()];
        }

        return $this->chooserScreen[1];
    }

    /**
     * The modelling screen, wired.
     *
     * ⚠️ **Public so that a boundary check can render it.** A fatal error reached the screen on
     * 2026-08-25 — a control group handed in as a string where a list was expected — and **nothing
     * guarded it**: the boundary runs exercise services, and `render()` was the one thing with no
     * check at all. `PR-9` asks every package to add to the net, so it does.
     */
    public function screen(): NodesScreen
    {
        // ⚠️ *Dasselbe Exemplar des Changelogs wie ueberall ([D-470](../../docs/NewConcept/90-decision-log.md)),
        // damit eine Labelaenderung in derselben Aenderungsgruppe landet wie der Akt, der sie ausloeste.*
        $labels   = new Labels(new WpdbLabelRepository(), SettingsScreen::neutralLocale(), $this->changelog());

        // ⚠️ **Der Zeichenlauf wird zuerst gebaut, weil der Schreibweg ihn braucht**
        // ([D-649](../../docs/NewConcept/90-decision-log.md)): *{@see DataEntry} fragt ihn nach der
        // Vorbelegung eines Feldes ({@see \Taxmod\Core\Port\Presets}) — «beim Anlegen gibt es noch
        // keinen Datensatz, dann muss hier automatisch die Benutzer-Id hinterlegt werden». **Dasselbe
        // Exemplar**, damit nicht zwei Auflösungen nebeneinander stehen.*
        // ⚠️ *Jeder Dialog bekommt «OK» und «Abbrechen» — die Worte kommen von hier, weil der Kern keine macht (D-804, `AR-2`).*
        // ⚠️ *Und ganze Knotenbäume öffnen den einen Auswahlbaum, den diese Seite zeichnet (D-815) — nur hier, weil nur hier einer steht.*
        $rendering = $this->rendering($labels)->withDialogWords(__('OK', 'taxmod'), __('Cancel', 'taxmod'), __('Show the tree', 'taxmod'), __('Choose a file from the media library', 'taxmod'), __('Remove this choice', 'taxmod'), __('Choose a link — also to your own pages and posts', 'taxmod'), __('Search (2+ letters)', 'taxmod'), __('Open the chosen record in a new tab to complete it', 'taxmod'), /* translators: %s: what the dialog chooses, e.g. a field (D-1436) */ __('Choose: %s', 'taxmod'))->withSharedPicker()
            // D-1552: the rule book's operators are code; their words are the software's.
            ->withOperatorWords(self::operatorWords())
            // D-1642: the substitute rules are code; their short words are the software's.
            ->withSubstituteRuleWords(self::substituteRuleWords())
            // ⚠️ *Und gleiche Satzdialoge stehen einmal als Vorlage (D-866) — die Seite gibt sie am Ende aus.*
            ->withSharedRecordBodies(new \Taxmod\Core\Renderer\SharedBodies())
            // ⚠️ *Die Worte der Zusatzfunktionen (D-845) — der Kern kennt nur ihre Schlüssel (`AR-2`).*
            ->withAddonWords([
                'add'                   => __('Add this function', 'taxmod'),
                'inherited'             => __('inherited from the node — adding one here replaces them at this place', 'taxmod'),
                'addon:preset'          => __('Preset', 'taxmod'),
                'addon:pick_rows'       => __('Add several', 'taxmod'),
                // *D-1520: the offer comes from another field of the same record.*
                'addon:choice_from'     => __('Choice from field', 'taxmod'),
                'field:from_field'      => __('only what this record holds in', 'taxmod'),
                // *D-1514: the field's text is stored sealed.*
                'addon:confidential'    => __('Confidential (stored encrypted)', 'taxmod'),
                // *D-1619 F2: how a stand-in may differ in this key value.*
                'addon:substitute'      => __('Substitute rule', 'taxmod'),
                'field:rule'            => __('a stand-in has', 'taxmod'),
                'enum:equal'            => __('the same value', 'taxmod'),
                'enum:at_least'         => __('at least this value', 'taxmod'),
                'enum:at_most'          => __('at most this value', 'taxmod'),
                'enum:nearest'          => __('the nearest value (offered with the deviation)', 'taxmod'),
                'enum:ignore'           => __('any value (not compared)', 'taxmod'),
                'addon:range'           => __('Check range', 'taxmod'),
                'addon:shape'           => __('Check shape', 'taxmod'),
                'field:source_field'    => __('field here', 'taxmod'),
                'field:offered_field'   => __('field on the offered record', 'taxmod'),
                'field:mode'            => __('then', 'taxmod'),
                'field:pick_field'      => __('chosen by', 'taxmod'),
                'addon:calculate'       => __('Calculate', 'taxmod'),
                'field:operation'       => __('step', 'taxmod'),
                'field:field'           => __('with field', 'taxmod'),
                'enum:plus'             => '+',
                'enum:minus'            => '−',
                'enum:times'            => '×',
                'enum:divided_by'       => '÷',
                'enum:times_two_to_the' => '× 2^',
                'enum:otherwise'        => __('otherwise', 'taxmod'),
                'field:via'             => __('on the record chosen in', 'taxmod'),
                'enum:filter'           => __('filter', 'taxmod'),
                'enum:sort'             => __('sort', 'taxmod'),
                // *The key figure as a tile (D-1149).*
                'addon:metric'          => __('Key figure (tile)', 'taxmod'),
                'field:title'           => __('title', 'taxmod'),
                'field:measure'         => __('counts', 'taxmod'),
                'field:value_field'     => __('sum of field', 'taxmod'),
                'field:date_field'      => __('month from field', 'taxmod'),
                'field:filter_field'    => __('only where field', 'taxmod'),
                'field:filter_value'    => __('equals', 'taxmod'),
                'field:months'          => __('months shown', 'taxmod'),
                'enum:count'            => __('records', 'taxmod'),
                'enum:sum'              => __('sum', 'taxmod'),
            ]);

        // ⚠️ *Ein Exemplar, weil der Nachlauf es selbst wieder braucht: geschriebene Zusammenfassungen gehen denselben Weg
        // wie jeder andere Wert ([D-885](../../docs/NewConcept/90-decision-log.md)).*
        $data = new DataEntry(
            new WpdbRecordRepository(),
            new WpdbRelationRepository(),
            new WpdbNodeRepository(),
            $this->frameworkNodes(),
            new SystemClock(),
            $this->changelog(),
            // ⚠️ *Die Vorbelegung eines Feldes, gefragt beim **ersten Schreiben**
            // ([D-609](../../docs/NewConcept/90-decision-log.md), [D-649](../../docs/NewConcept/90-decision-log.md)).
            // Derselbe Zeichenlauf, damit Typ und Kette nicht zweimal aufgelöst werden.*
            $rendering,
            // D-1208: which fields a variant holds itself, from the same resolver.
            $rendering
        );

        // ⚠️ **Die Zusammenfassung wird bei jeder Änderung neu geschrieben** ([D-885](../../docs/NewConcept/90-decision-log.md),
        // sein Wort) — *auch, wenn ein Teil sich ändert: der Nachlauf sucht die Halter.*
        $data->afterWrite(function (array $saetze) use ($data, $rendering): void {
            // ⚠️ *Erst rechnen, dann zusammenfassen: eine Zusammenfassung darf ein gerechnetes Feld nennen ([D-1022](../../docs/NewConcept/90-decision-log.md)).*
            $this->calculationWriter($data)->refresh($saetze);

            (new \Taxmod\Core\Service\SummaryWriter(
                new WpdbRecordRepository(),
                new WpdbRelationRepository(),
                new WpdbNodeRepository(),
                $this->frameworkNodes(),
                $this->typeNodes(),
                $rendering,
                $data
            ))->refresh($saetze);
        });

        return (new NodesScreen(
            $this->editor(),
            new Tree(new WpdbNodeRepository()),
            $labels,
            // ⚠️ *Dasselbe Exemplar des Aenderungsbuchs wie oben, seit auch Wertaenderungen melden
            // ([D-634](../../docs/NewConcept/90-decision-log.md)): sonst faende ein Wert, der in
            // derselben Handlung geschrieben wird wie ein Label, eine andere Aenderungsgruppe vor.*
            $data,
            $this->frameworkNodes(),
            $rendering,
            // ⚠️ *The same object the editor and the settings hold — that is the whole point of it
            // being memoised. A second one would open a bracket nobody writes into.*
            $this->changelog(),
            // ⚠️ *Dasselbe Exemplar wie der Zeichenlauf: die elf Typknoten werden einmal je
            // Anfrage gelesen, und der Feldziel-Dialog braucht daraus nur einen — den Text.*
            $this->typeNodes(),
            // ⚠️ **Schritt 5 des Bauplans** ([D-712](../../docs/NewConcept/90-decision-log.md)): *die
            // Maske schreibt Attribute in `settings_value` — mit derselben Auflösung, die der Zeichner
            // liest, damit «nur Gesetztes» gegen dasselbe Bild geprüft wird.*
            $this->settingsEditor()
        ))->withCalculations($this->calculationWriter($data));
    }

    /** Der Schreiber der gerechneten Felder ([D-1022](../../docs/NewConcept/90-decision-log.md)) — über denselben Schreibweg wie jeder Wert. */
    public function calculationWriter(DataEntry $data): \Taxmod\Core\Service\CalculationWriter
    {
        return new \Taxmod\Core\Service\CalculationWriter(
            new WpdbRecordRepository(),
            new WpdbRelationRepository(),
            new WpdbNodeRepository(),
            $this->frameworkNodes(),
            $this->typeNodes(),
            $this->settingsResolver(),
            $data,
            UnitScaffold::rateFieldId(),
            static fn (): array => \Taxmod\WordPress\Persistence\CalculationViaTargets::nodeIds(),
            static fn (): array => \Taxmod\WordPress\Persistence\CalculationViaTargets::fromEdges(),
            // Stage 2.0 item B17 (D-1770): summands in units of one quantity meet over its reference unit.
            static fn (array $ids): array => (new ModelDoor())->unitConversions($ids)
        );
    }

    private ?\Taxmod\Core\Service\SettingsResolver $settingsResolver = null;

    /**
     * Die Auflösung Kante → Knoten → Vertrag — **eine** je Anfrage, damit Zeichner und Schreiber
     * dasselbe Gehaltene sehen.
     */
    private function settingsResolver(): \Taxmod\Core\Service\SettingsResolver
    {
        return $this->settingsResolver ??= new \Taxmod\Core\Service\SettingsResolver(
            new WpdbSettingsRepository(),
            new WpdbNodeRepository(),
            ShippedRenderers::registry(),
            ShippedConverters::registry(),
            // ⚠️ *Die Zusatzfunktionen und die Kanten: was eine gewählte Vorbelegung an einer Konstante bedingt, hängt am Ziel ihres Feldes (D-845).*
            ShippedAddons::registry(),
            new WpdbRelationRepository()
        );
    }

    /**
     * Der Zeichenlauf, an einer Stelle gebaut.
     *
     * ⚠️ **The renderers are wired in one place.** *Nothing on a surface may construct its own
     * registry — two registries would mean two answers to «what draws an integer», which is the
     * drift R20a warns about, arrived at through the back door.*
     *
     * ⚠️ *Herausgezogen, weil ihn seit [D-649](../../docs/NewConcept/90-decision-log.md) zwei
     * bekommen: der Bildschirm zum Zeichnen und {@see DataEntry} für die Vorbelegung.*
     */
    /** Der Kurs am Einheitenwert und die Euro-Einheit aus den Import-Zielen (D-966); ohne beide wird nichts umgerechnet. */
    private static function referenceCurrency(): ?\Taxmod\Core\Service\ReferenceCurrency
    {
        $rateField = UnitScaffold::rateFieldId();
        $euro = \Taxmod\WordPress\Import\Targets::load()->currencies[\Taxmod\Core\Import\TargetModel::REFERENCE_CURRENCY] ?? null;

        if ($rateField === null || $euro === null) {
            return null;
        }

        // ⚠️ *Readers see one amount in the currency of the page's language (D-992); the admin keeps amount and euro.*
        return new \Taxmod\Core\Service\ReferenceCurrency($rateField, (int) $euro, is_admin() ? null : \Taxmod\WordPress\Currency\ReaderCurrencies::forLocale(determine_locale()));
    }

    /** Das Dezimalzeichen der Website-Sprache (D-1175); ohne intl der Punkt für Englisch, sonst das Komma. */
    public static function siteDecimalSeparator(): string
    {
        $locale = (string) get_locale();

        if (class_exists(\NumberFormatter::class)) {
            $zeichen = (new \NumberFormatter($locale, \NumberFormatter::DECIMAL))->getSymbol(\NumberFormatter::DECIMAL_SEPARATOR_SYMBOL);

            if (is_string($zeichen) && $zeichen !== '') {
                return $zeichen;
            }
        }

        return str_starts_with($locale, 'en') ? '.' : ',';
    }

    private function rendering(Labels $labels): Rendering
    {
        return (new Rendering(
            new WpdbNodeRepository(),
            $this->frameworkNodes(),
            ShippedRenderers::registry(),
            // ⚠️ **Which node is which type, by id** ([D-510](../../docs/NewConcept/90-decision-log.md)).
            // *The same instance as the scaffolds', so the eleven options are read once a request.*
            $this->typeNodes(),
            // ⚠️ Without this a reference has no name to draw, and every constant on the
            // screen falls back to its id (D-105, D-159).
            $labels,
            // ⚠️ **Wired in the same one place, for the same reason.** *Two converter registries
            // would mean two answers to «which mappings may this type be given» — and the
            // `converter` setting drew as a **dead** control until there was one to ask
            // (D-219, list row 7).*
            ShippedConverters::registry(),
            // ⚠️ **Und die Kanten, damit der Abstieg durch die Knoten gehen kann.** *Seine
            // Diagnose: «heisst wohl Renderkette ist unterbrochen». Ohne dies endete der Gang am
            // ersten zusammengesetzten Feld — `Kontakt.Address` zeigte ein Kästchen, `Adresse` hat
            // fünf Felder.*
            relations: new WpdbRelationRepository(),
            // ⚠️ **Die einzige Stelle, an der wegen `user_ref` nach WordPress gefragt wird**
            // ([D-649](../../docs/NewConcept/90-decision-log.md), `CD-1`): *der Name zum Zeichnen und
            // die Id des Angemeldeten zum Anlegen. **Der Kern nimmt beides entgegen und beschafft
            // keines.***
            users: new WpUsers(),
            records: new WpdbRecordRepository(),
            // ⚠️ *Die Mediathek (D-865): der Kern speichert die Id einer Datei, der Rand sagt Adresse, Titel und Vorschaubild.*
            media: new WpMediaLibrary(),
            addons: ShippedAddons::registry(),
            referenceCurrency: self::referenceCurrency(),
            // ⚠️ *Das Dezimalzeichen gerechneter Namen nach der Sprache der Website, nicht des Angemeldeten — der Name wird gespeichert
            // und muss für jeden gleich lauten ([D-1175](../../docs/NewConcept/90-decision-log.md)).*
            decimalSeparator: self::siteDecimalSeparator(),
            // ⚠️ **Schritt 4 des Bauplans** ([D-712](../../docs/NewConcept/90-decision-log.md)): *die
            // Renderer zeichnen aus `settings_value` und dem Vertrag; `ModelValues` bleibt für das,
            // was noch nicht umgezogen ist — die erlaubten Kinder und die Vorgaben der Datensätze.*
            resolver: $this->settingsResolver()
        ))->withOfferWords(self::offerWords(...));
    }

    /**
     * `apply_filters(OFFER_WORDS_FILTER, [], $node, $records)`: a module's words for records a choice offers (Stefan 2026-12-28) —
     * record id → words, shown after the record's own word in the list and the record dialog. Asked once per field and form.
     */
    public const OFFER_WORDS_FILTER = 'taxmod_offer_words';

    /**
     * @param list<int> $records
     * @return array<int, string>
     */
    private static function offerWords(int $node, array $records): array
    {
        if (! has_filter(self::OFFER_WORDS_FILTER)) {
            return [];
        }

        $words = apply_filters(self::OFFER_WORDS_FILTER, [], $node, $records);
        $out   = [];

        foreach (is_array($words) ? $words : [] as $id => $word) {
            if (is_int($id) && is_string($word)) {
                $out[$id] = $word;
            }
        }

        return $out;
    }
}
