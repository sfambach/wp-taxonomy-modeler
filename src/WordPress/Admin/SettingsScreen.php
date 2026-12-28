<?php declare(strict_types=1);

namespace Taxmod\WordPress\Admin;

use Taxmod\Core\Import\FetchingSource;
use Taxmod\Core\Import\Mail\OrderMailParser;
use Taxmod\WordPress\Import\AutoTake;
use Taxmod\WordPress\Import\FetchInterval;
use Taxmod\WordPress\Import\ImportTab;
use Taxmod\WordPress\Import\MailReading;
use Taxmod\WordPress\Import\InboxScreen;
use Taxmod\WordPress\Import\Sources;
use Taxmod\Core\Model\SeededRole;
use Taxmod\WordPress\Draw\ToggleMarkup;
use Taxmod\WordPress\Persistence\Schema;
use Taxmod\WordPress\Persistence\WpdbLabelRepository;
use Taxmod\WordPress\Plugin;
use Taxmod\WordPress\Scheduling\CronClock;

/**
 * The installation's own settings — **the screen three decisions had been waiting for**.
 *
 * The owner: *that would be a setting on the admin page — we should tackle those next, otherwise some
 * information may get lost.* He is right that it was overdue: three things had been deferred to a
 * screen that did not exist, each with its own interim.
 *
 * ```mermaid
 * flowchart LR
 *   I["the installation · one answer for the whole site"] --> S[this screen]
 *   N["a node · one answer per node"] --> C["the settings chain"]
 * ```
 *
 * | What | Where it had been living |
 * |---|---|
 * | **developer mode** | a WordPress option nobody could reach ([D-389](../../../docs/NewConcept/90-decision-log.md)), and before that on the **root node**, where it could differ per branch |
 * | **the neutral locale** | falling back to the site language ([D-387](../../../docs/NewConcept/90-decision-log.md)), because there was nowhere to declare it |
 * | **the tree's scale** | nowhere at all — the owner asked for the icon size and the font *in the settings* and I had no honest place to put them |
 *
 * ⚠️ **This closes [OQ-039](../../../docs/NewConcept/91-open-questions.md)**, open since Package 4:
 * *the installation link is where a posture belongs and it does not appear in the modeller.* It does
 * now, as a screen of its own rather than as a node.
 *
 * ⚠️ **A WordPress option and not a setting on a node, and the reason is not convenience.** A setting
 * resolves along the chain — *installation → model root → ancestors → node → use site* — so anything
 * put there **can differ per node**, and *developer mode, but only under Compositions* is not a thing.
 * **A fact about the installation has to live somewhere that cannot vary** ([D-389](../../../docs/NewConcept/90-decision-log.md)).
 *
 * ⚠️ **`CD-5` in order, every time**: capability → nonce → validate → sanitise → act → escape. *An
 * options screen is exactly where that gets skipped «because only an administrator sees it».*
 *
 * @see docs/NewConcept/20-interaction.md
 */
final class SettingsScreen
{
    public const ACTION = 'taxmod_settings';

    /** Where a module registers its tab ([D-945](../../../docs/NewConcept/90-decision-log.md)). */
    /** The «Test connection» button and the transient that carries its answer to the next page (D-981). */
    public const TEST = 'taxmod_test_connection';
    /** Transient prefix for a module's reason why it did not save (see handlePost). */
    public const REFUSED = 'taxmod_save_refused';
    public const FORGET = 'taxmod_forget_access';

    public const TABS_FILTER = \Taxmod\WordPress\Plugin::CONFIG_TABS_FILTER;

    /**
     * D-1741 (Stefan 09.12.2026: «Sollen die API-Zugangsdaten … nach Logistik › Einstellungen umziehen? → ja»): where a module's
     * tab is shown. `apply_filters(TAB_URL_FILTER, '', $slug)` → the address of the page that draws {@see moduleTab()}; unanswered,
     * the tab stays here. The modeller only keeps the data and draws; which page a module's settings stand on is the logistics' word.
     * Only the address moves: every option stays the module's own, under its old name, so nothing set is lost and going back
     * is uninstalling the answer.
     */
    public const TAB_URL_FILTER = 'taxmod_config_tab_url';

    /**
     * Stefan 28.12.2026 («ein Menü mit Prozesse und darunter … zu jedem Prozess eine Einstellungsseite»): another module adds
     * lines to a tab — the start page of a menu area, a place the stock keeps for manufacturing. The tab's own form draws them
     * under its settings and the same «Save» stores them.
     * `apply_filters(TAB_LINES_FILTER, [], $slug)` → `list<array{label: string, control: string, hint?: string, for?: string, save: callable(array): void}>`.
     */
    public const TAB_LINES_FILTER = 'taxmod_config_tab_lines';

    /** The modeller's own tabs: they stay on Configuration, whatever the filter says. */
    private const OWN_TABS = [ImportTab::SLUG, \Taxmod\WordPress\Printing\PrintTab::SLUG, \Taxmod\WordPress\Printing\ScannerTab::SLUG, \Taxmod\WordPress\Privacy\DataKeyTab::SLUG];

    /** The tab {@see moduleTab()} drew in this request — a module's form outside the tab's form asks {@see shows()}. */
    private static string $shown = '';

    /** Which language stands for *everywhere* — the row stored without a locale. */
    public const NEUTRAL_LOCALE = 'taxmod_neutral_locale';
    public const NEUTRAL_LOCALE_REPAIR = 'taxmod_neutral_locale_repair';

    /** How big the tree's glyphs are, in pixels. */
    public const ICON_SIZE = 'taxmod_icon_size';

    /** How big the tree's text is, in pixels. */
    public const FONT_SIZE = 'taxmod_font_size';

    /**
     * Ob der Papierkorb unter dem Baum steht.
     *
     * ⚠️ **Eine Option und kein Ansichtsschalter** ([D-693](../../../docs/NewConcept/90-decision-log.md)).
     * *`show hidden` und `show the root` reisen in der Adresse mit, weil sie **kurzzeitig** gemeint
     * sind. Einen Papierkorb, den man nicht sehen will, will man dauerhaft nicht sehen.*
     *
     * ⚠️ **Und nicht hinter dem Entwicklermodus:** *der Papierkorb ist ein **Ort**
     * ([D-123](../../../docs/NewConcept/90-decision-log.md): parken, dann endgültig entfernen), keine
     * Diagnose. Der Entwicklermodus zeigt, was sonst niemanden angeht.*
     */
    public const SHOW_TRASH = 'taxmod_show_trash';
    /** D-1204: whether overview lists show each entry's picture — on unless switched off. */
    public const LIST_IMAGES = 'taxmod_list_images';
    /** Whether every selection list shows its options alphabetically — on unless switched off (Stefan 02.12.). */
    public const SORT_CHOICES = 'taxmod_sort_choices';

    /** Wie viele Datensätze die Knotenseite je Seite zeichnet ([D-763](../../../docs/NewConcept/90-decision-log.md)). */
    public const RECORDS_PER_PAGE = 'taxmod_records_per_page';

    /** Ob ein Klick im Baum die Seite stehen lässt oder nach oben springt ([D-807](../../../docs/NewConcept/90-decision-log.md)). */
    public const TREE_CLICK = 'taxmod_tree_click';

    /** Automatisch speichern ([D-854](../../../docs/NewConcept/90-decision-log.md)) — sein Wort: «autosave und ihn anschalten». */
    public const AUTOSAVE = 'taxmod_autosave';

    /**
     * Die wählbaren Seitengrössen — sein Wort: «5,10,20,50» ([D-763](../../../docs/NewConcept/90-decision-log.md)).
     *
     * @var list<int>
     */
    private const PAGE_SIZES = [5, 10, 20, 50];

    /**
     * Die vier Gerüste und ihre Optionen.
     *
     * ⚠️ *Die Namen stehen hier und nicht als `::OPTION` je Klasse abgefragt: **dieser Bildschirm
     * zeigt sie nur an und soll nicht vier Persistenzklassen laden müssen, um eine Zahl zu
     * drucken.** Fällt eines der Gerüste weg, fällt seine Zeile hier auf einen Strich — nicht
     * auf einen Fehler.
     *
     * @var array<string, string>
     */
    private const SCAFFOLDS = [
        'taxmod_base_scaffold'        => 'base',
        'taxmod_unit_scaffold'        => 'units',
        'taxmod_composition_scaffold' => 'compositions',
        'taxmod_rendering_scaffold'   => 'rendering',
    ];

    /**
     * Sizes the owner may pick, and why it is a list rather than a number field.
     *
     * ⚠️ *He walked the numbers himself — «one pixel bigger», «make 20», «25px», then back to 17 —
     * which is what a **list of tried sizes** is for. R28's rule applies to this like anything else: a
     * control offers real choices, and a free number field offers 4px and 400px too.*
     *
     * @var list<int>
     */
    private const SIZES = [13, 15, 17, 20, 25];

    /**
     * What developer mode is, said once.
     *
     * ⚠️ *[D-248](../../../docs/NewConcept/90-decision-log.md) folded test mode into it — **one mode,
     * not two** — so the same switch lifts deletion protection and shows the diagnostics. Two modes
     * that overlap are two things to explain and two ways to be in a surprising state.*
     */
    public function render(): string
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::CONFIGURE)) {
            return '';
        }

        $reiter = self::moduleTabs();
        $tab    = isset($_GET['tab']) ? sanitize_key(wp_unslash((string) $_GET['tab'])) : '';

        if (isset($reiter[$tab])) {
            return Screen::settings(__('Configuration', 'taxmod'), $this->tabBar($reiter, $tab), '', self::moduleTab($tab));
        }

        $html = self::notice()
            . '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . wp_nonce_field(self::ACTION, '_taxmod_nonce', true, false)
            // D-1308: the save on top, as the toolbar.
            . Bar::buttons([\Taxmod\WordPress\Draw\ControlMarkup::button(\Taxmod\Core\Renderer\Control::saving('submit', '1', __('Save', 'taxmod'), __('Save the settings on this page', 'taxmod')))])
            // ⚠️ **Drei Spalten auf sein Wort** ([D-695](../../../docs/NewConcept/90-decision-log.md)):
            // *«tablle links label, schalter/wert, recht erklärung».* **Und nicht `form-table`**,
            // *deren zwei Spalten es gar nicht anders könnten.*
            // ⚠️ **Der Merker steht **vor** der Tabelle und nicht darin**
            // ([D-706](../../../docs/NewConcept/90-decision-log.md)). *Zwischen `</tr>` und `<tr>`
            // gehört kein Element; der Browser holt es dort heraus und stellt es vor die Tabelle —
            // **also stellt man es gleich dorthin, statt sich auf eine Reparatur zu verlassen.***
            . (self::inDeveloperMode() ? '<input type="hidden" name="dev_details" value="1">' : '')
            . '<div class="taxmod-config">'
            . $this->developerRow()
            . $this->developerDetailRows()
            . $this->localeRow()
            . $this->trashRow()
            . $this->listImagesRow()
            . $this->sortChoicesRow()
            . $this->recordsPerPageRow()
            . $this->listPerPageRow()
            . $this->treeClickRow()
            . $this->autosaveRow()
            . $this->cronClockRow()
            . $this->sizeRow(self::ICON_SIZE, __('Icon size', 'taxmod'), self::defaultIconSize(), __('Every icon of Taxmod and its modules: the tree, the buttons, the lists.', 'taxmod'))
            . $this->sizeRow(self::FONT_SIZE, __('Text size', 'taxmod'), self::defaultFontSize(), __('The names in the tree. The owner asked for these two together, because a 17px glyph beside 13px text reads as a mistake.', 'taxmod'))
            . '</div>'
            . '</form>'
            // ⚠️ *Ausserhalb des Formulars, weil nichts davon abgeschickt wird.
            //  Ein Anzeigeblock innerhalb eines Formulars lädt dazu ein, ihn für einstellbar zu halten.*
            . $this->facts()
            . PageTimesLog::table();

        return Screen::settings(__('Configuration', 'taxmod'), $this->tabBar($reiter, ''), '', $html);
    }

    /**
     * One module's tab as HTML, for this screen or for the page the module's settings stand on ({@see TAB_URL_FILTER}): the
     * same form, the same order (D-981, D-1007), the same «Save» — it posts here and comes back to {@see tabUrl()}.
     *
     * @param bool $versionLine the line «DHL, version …» (D-968); a page whose head already names the module's version leaves it out
     */
    public static function moduleTab(string $tab, bool $versionLine = true): string
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::CONFIGURE)) {
            return '';
        }

        $reiter = self::moduleTabs();

        if (! isset($reiter[$tab])) {
            return '';
        }

        self::$shown = $tab;

        if ($reiter[$tab]['page'] !== null) {
            return (string) ($reiter[$tab]['page'])();
        }

        // ⚠️ *Sein Wunsch vom 2026-10-21 (D-963): «bei jedem api modul einen kasten recht … der die ganze prozedure
        // beschreibt wie man an die daten kommt und was man tun muss». The module gives the content, the page the place.*
        $guide = $reiter[$tab]['guide'] === null ? '' : (string) ($reiter[$tab]['guide'])();
        // ⚠️ *Sein Wunsch vom 2026-10-28 (D-1007): «der aufbau der module seiten soll möglicht gleich sein für alle also
        // gleiche breiche». A module's tab shows every part, an empty one with a line saying so.*
        $modul = $reiter[$tab]['source'] !== '' || $reiter[$tab]['reader'] !== null;
        $form  = '<div' . ($guide === '' ? '' : ' class="taxmod-settings-main"') . '><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="tab" value="' . esc_attr($tab) . '">'
            . wp_nonce_field(self::ACTION, '_taxmod_nonce', true, false)
            // D-1308: the save on top, as the toolbar.
            . Bar::buttons([\Taxmod\WordPress\Draw\ControlMarkup::button(\Taxmod\Core\Renderer\Control::saving('submit', '1', __('Save', 'taxmod'), __('Save the settings on this page', 'taxmod')))])
            // ⚠️ *Sein Wunsch vom 2026-10-23 (D-981): «als standard und vielleicht an der gleichen stelle überall … also
            // zugangsdaten, intervalle und ander einstellungen». The page gives the order, the module the content; a part
            // the module does not give is left out with its heading.*
            // ⚠️ *Das Modul gibt fertiges, selbst escaptes HTML zurück (`CD-8`), wie jeder Renderer.*
            // ⚠️ *«kannst du die maileinstellungen in allen api modulen ganz oben hin machen ?» (D-1021).*
            // Live-Check 38: on a module that reads no order mails — the mail module itself — the general line read as if the
            // whole tab had nothing, above the settings it does have; the part says what it lacks.
            . self::section(__('Mail', 'taxmod'), self::mailPart($reiter[$tab]), $modul, __('This module reads no order mails.', 'taxmod'))
            // ⚠️ *Sein Wunsch vom 2026-10-23: «button test connection unter die einlogdaten und die mit einem save button versehen».*
            . self::section(__('Access', 'taxmod'), $reiter[$tab]['credentials'] === null ? '' : (string) ($reiter[$tab]['credentials'])()
                // D-1308: «Save» stands once, in the toolbar on top; the same form, so it saves the access data too.
                . '<p>' . ($reiter[$tab]['test'] === null ? '' : ' ' . ListPage::button(__('Test connection', 'taxmod'), '', false, self::TEST, __('Test connection', 'taxmod')))
                // ⚠️ *«ja ein löschen button aber mit nachfrage wäre eine gute idee».*
                . ($reiter[$tab]['forget'] === null ? '' : ' ' . ListPage::button(__('Delete access data', 'taxmod'), '', false, self::FORGET, __('Delete access data', 'taxmod'), attributes: [
                    'data-taxmod-confirm' => __('Delete the access data of this module? It cannot fetch until they are entered again.', 'taxmod'),
                ])) . '</p>', $modul)
            . self::section(__('Fetching', 'taxmod'), ($quelle = self::fetchingSource($reiter[$tab])) === null ? '' : FetchInterval::field($quelle), $modul)
            // ⚠️ *D-1066: «ein flag in den einstellungen der api module default gesetzt».*
            . self::section($modul || $reiter[$tab]['credentials'] !== null || $quelle !== null ? __('Settings', 'taxmod') : '', ($modul ? AutoTake::moduleField($tab) : '') . (string) ($reiter[$tab]['render'])() . self::addedLines($tab), $modul)
            . '</form>'
            . self::section(__('Maintenance', 'taxmod'), self::maintenance($reiter[$tab], $tab, $reiter), $modul)
            . '</div>';

        return ''
            // ⚠️ *Seine Frage vom 2026-10-21: «warum haben die andern module nicht die version im reiter ?» — one place for it (D-968).*
            // ⚠️ *Nur im Entwicklermodus: «kannst du die version mit in den reiter schreiben (wird mit Tax developer mode eingeschaltet)».*
            . ($reiter[$tab]['version'] === '' || ! $versionLine || ! self::inDeveloperMode() ? '' : '<p class="description">' . esc_html(sprintf(
                /* translators: 1: tab title, 2: version */
                __('%1$s, version %2$s', 'taxmod'),
                $reiter[$tab]['title'],
                $reiter[$tab]['version']
            )) . '</p>')
            . self::notice() . InboxScreen::pendingNotice()
            . ($guide === ''
                ? $form
                // ⚠️ *Das Modul gibt fertiges, selbst escaptes HTML zurück (`CD-8`), auch für den Kasten.*
                // ⚠️ *Sein Wunsch vom 2026-10-23: «schrift in der erklärbox ruhig größer aufteilung bildschirm 60% / 40%».*
                : '<div class="taxmod-settings-beside-guide">' . $form
                    . '<aside class="postbox taxmod-guide taxmod-settings-guide">' . Screen::title(__('How to connect', 'taxmod')) . $guide . '</aside></div>');
    }

    /**
     * The lines other modules add to a tab ({@see TAB_LINES_FILTER}); a line without a save is left out.
     *
     * @return list<array{label: string, control: string, hint: string, for: string, save: callable}>
     */
    public static function tabLines(string $tab): array
    {
        $lines = [];

        foreach ((array) apply_filters(self::TAB_LINES_FILTER, [], $tab) as $line) {
            if (is_array($line) && is_callable($line['save'] ?? null) && isset($line['label'], $line['control'])) {
                $lines[] = ['label' => (string) $line['label'], 'control' => (string) $line['control'], 'hint' => (string) ($line['hint'] ?? ''),
                    'for' => (string) ($line['for'] ?? ''), 'save' => $line['save']];
            }
        }

        return $lines;
    }

    /** The added lines as one settings table, '' when there are none. */
    private static function addedLines(string $tab): string
    {
        $rows = array_map(static fn (array $line): array => array_diff_key($line, ['save' => true]), self::tabLines($tab));

        return $rows === [] ? '' : ListPage::settings($rows);
    }

    /** Whether {@see moduleTab()} drew this tab in this request — for a module's own forms printed after the page. */
    public static function shows(string $tab): bool
    {
        return self::$shown !== '' && self::$shown === $tab;
    }

    /**
     * The address of a tab: the page the filter names ({@see TAB_URL_FILTER}), or this screen's tab.
     *
     * @param array<string, string> $args added to the address, such as `taxmod_saved`
     */
    public static function tabUrl(string $tab, array $args = []): string
    {
        $woanders = self::elsewhere($tab);

        return $woanders !== ''
            ? add_query_arg($args, $woanders)
            : add_query_arg(['page' => 'taxmod-settings', 'tab' => $tab] + $args, admin_url('admin.php'));
    }

    /**
     * The module tabs the logistics may take — every tab but the modeller's own.
     *
     * @return array<string, array{title: string, version: string, process: string}>
     */
    public static function movableTabs(): array
    {
        $reiter = [];

        foreach (self::moduleTabs() as $slug => $tab) {
            if (! in_array($slug, self::OWN_TABS, true)) {
                $reiter[$slug] = ['title' => $tab['title'], 'version' => $tab['version'], 'process' => $tab['process']];
            }
        }

        return $reiter;
    }

    /**
     * load-<Configuration>: the old address of a tab that moved leads to its new page, with everything else the address carried
     * (a bookmark, a «declined» return from eBay, a module's own redirect). Runs after admin_init, so a module that acts on its
     * old address first still does.
     */
    public static function leadToMovedTab(): void
    {
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash((string) $_GET['tab'])) : '';
        $woanders = $tab === '' ? '' : self::elsewhere($tab);

        if ($woanders === '') {
            return;
        }

        $rest = array_diff_key(array_map(static fn ($wert): string => is_string($wert) ? sanitize_text_field(wp_unslash($wert)) : '', $_GET), ['page' => true, 'tab' => true]);
        wp_safe_redirect(add_query_arg(array_map('rawurlencode', array_filter($rest, static fn (string $wert): bool => $wert !== '')), $woanders));

        exit;
    }

    /** The page the filter names for a module's tab; '' for the modeller's own tabs and when nobody answers. */
    private static function elsewhere(string $tab): string
    {
        if ($tab === '' || in_array($tab, self::OWN_TABS, true)) {
            return '';
        }

        $url = apply_filters(self::TAB_URL_FILTER, '', $tab);

        return is_string($url) ? esc_url_raw($url) : '';
    }

    /**
     * The posture, as a switch.
     *
     * ⚠️ **Off by default, because a switch nobody set is off** — and because the diagnostics it shows
     * are for whoever is building, not for whoever is modelling.
     */
    private function developerRow(): string
    {
        return $this->row(
            __('Developer mode', 'taxmod'),
            ToggleMarkup::input('developer', self::inDeveloperMode()),
            __('Shows the diagnostics and lifts the deletion guards. One mode, not two: the same switch that shows which renderer drew what also lets a protected node be parked.', 'taxmod')
        );
    }

    /**
     * Was der Entwicklermodus einzeln zeigt — **fünf Haken unter einem Modus**.
     *
     * ⚠️ **[D-705](../../../docs/NewConcept/90-decision-log.md), und es widerruft
     * [D-248](../../../docs/NewConcept/90-decision-log.md) nicht.** *D-248 verbot einen **zweiten
     * Modus** («two ways to be in a surprising state»); diese sind ein **Sichtfilter** innerhalb
     * des einen Modus und können in keine Lage führen, in die er nicht schon geführt hat.*
     *
     * ⚠️ *Der Haken des Seitenzeit-Protokolls ([D-1476](../../../docs/NewConcept/90-decision-log.md)) steht nur **hier**, wirkt aber
     * auch bei ausgeschaltetem Modus: es schreibt mit, bis es hier abgestellt wird.*
     *
     * ⚠️ *Vorgabe **an**, jede einzeln: der Modus soll beim Einschalten das tun, was er bisher tat.
     * Deshalb wird beim Speichern ausdrücklich `0` geschrieben statt gelöscht — «aus» und «nie
     * gesetzt» sähen sonst gleich aus und bedeuteten das Gegenteil.*
     *
     * @var array<string, string> Option => Feldname im Formular.
     */
    private const DEVELOPER_DETAILS = [
        'taxmod_dev_writes'          => 'dev_writes',
        'taxmod_dev_settings_record' => 'dev_settings_record',
        'taxmod_dev_root_toggle'     => 'dev_root_toggle',
        DrawingTimes::OPTION         => 'dev_timing',
        PageTimesLog::SWITCH         => 'dev_page_times',
    ];

    /** Ob ein einzelner Haken zieht — **und er zieht nur, während der Modus an ist**. */
    public static function developerShows(string $option): bool
    {
        return self::inDeveloperMode() && get_option($option, '1') !== '0';
    }

    /**
     * Die Zeilen — **nur, wenn der Modus an ist**.
     *
     * ⚠️ *Sein Wort: «wenn developer mode aktiv ist». **Haken über einem ausgeschalteten Modus
     * wären Fragen ohne Wirkung.***
     *
     * ⚠️ *Das verborgene Feld ist der Merker: **ohne es könnte das Speichern nicht unterscheiden,
     * ob ein Haken abgewählt wurde oder ob die Zeile gar nicht dastand** — und ein Formular, das die
     * Zeilen nicht trug, würde sie alle löschen.*
     */
    private function developerDetailRows(): string
    {
        if (! self::inDeveloperMode()) {
            return '';
        }

        $was = [
            'taxmod_dev_writes'          => [
                __('· Write counts', 'taxmod'),
                __('The number beside each name in the tree. It counts writes and is not a version: it only says that nobody has changed that row since you read it.', 'taxmod'),
            ],
            'taxmod_dev_settings_record' => [
                __('· The settings record', 'taxmod'),
                __('The record that holds a node’s settings, shown in the record block with its values in words. It is not data anybody entered, which is why it is out of the way by default.', 'taxmod'),
            ],
            'taxmod_dev_root_toggle'     => [
                __('· «Show the root»', 'taxmod'),
                __('The view switch in the tree that reveals the root itself. It is needed to give the root a field that every branch inherits, and it is meant for a moment, not for every day.', 'taxmod'),
            ],
            DrawingTimes::OPTION         => [
                __('· Drawing times', 'taxmod'),
                __('A line under the model page: how long each part took to draw, how many database queries it asked and how big the page is. For measuring load times.', 'taxmod'),
            ],
            PageTimesLog::SWITCH         => [
                __('· Page time log', 'taxmod'),
                __('Writes down what every Taxmod page took on the server: time, database queries, memory. Only the page, its tab and the action are kept, for the last 200 calls. It runs without the developer mode too, until it is turned off here.', 'taxmod'),
            ],
        ];

        $rows = '';

        foreach (self::DEVELOPER_DETAILS as $option => $field) {
            $rows .= $this->row(
                $was[$option][0],
                ToggleMarkup::input($field, get_option($option, '1') !== '0'),
                $was[$option][1]
            );
        }

        return $rows;
    }

    /**
     * Eine Zeile: Name, Schalter oder Wert, Erklärung.
     *
     * ⚠️ **Die Erklärung steht sichtbar und nicht hinter dem Fragezeichen, und das ist eine
     * ausdrückliche Ausnahme von [D-661](../../../docs/NewConcept/90-decision-log.md)**
     * ([D-695](../../../docs/NewConcept/90-decision-log.md)). *Sein Wort: «tablle links label,
     * schalter/wert, recht erklärung». D-661s Grund — «eine Erklärung, die immer sichtbar ist,
     * wird nach dem dritten Mal nicht mehr gelesen und kostet trotzdem jedes Mal Platz» — trägt
     * hier nicht: **diese Seite besucht man selten und jede Zeile ist eine Entscheidung**, und die
     * Spalte ist der Platz, nicht sein Verbrauch.*
     */
    private function row(string $label, string $control, string $why): string
    {
        // Stefan 21.12. «gleiche Darstellung = gleicher Baustein»: the configuration is the settings block every page has (D-1521) —
        // name, field, what it does beside it — not a table of its own.
        return ListPage::settings([['label' => $label, 'control' => $control, 'hint' => $why]]);
    }

    /**
     * Ob der Papierkorb unter dem Baum steht.
     *
     * ⚠️ **Vorgabe an**, weil ein Schalter, den niemand gesetzt hat, nichts wegnehmen darf, was
     * vorher dastand — und weil mit dem Abschnitt auch `Clear` verschwindet
     * ([D-693](../../../docs/NewConcept/90-decision-log.md)).
     */
    private function listImagesRow(): string
    {
        // His word 2026-11-06: «Bildanzeigen oder Bild nicht anzeigen … wenn es zu viel ist, dauert es wahrscheinlich zu lange … Standardmäßig machen wir es mal ein.»
        return $this->row(
            __('Pictures in lists', 'taxmod'),
            ToggleMarkup::input('list_images', self::showsListImages()),
            __('Shows a small picture of each entry in the overview lists of every module, where the entry has one. Switch it off when long lists load too slowly.', 'taxmod')
        );
    }

    /** D-1204: on by default; every list asks here, so one switch holds for all modules. */
    public static function showsListImages(): bool
    {
        return get_option(self::LIST_IMAGES, '1') !== '0';
    }

    private function sortChoicesRow(): string
    {
        return $this->row(
            __('Sort selection lists', 'taxmod'),
            ToggleMarkup::input('sort_choices', self::sortsChoices()),
            __('Shows the options of every selection list alphabetically, in Taxmod and its modules. Switch it off to keep the order set in the model.', 'taxmod')
        );
    }

    /** On by default; the one selection list of the surface asks here. */
    public static function sortsChoices(): bool
    {
        return get_option(self::SORT_CHOICES, '1') !== '0';
    }

    private function trashRow(): string
    {
        return $this->row(
            __('Trash', 'taxmod'),
            ToggleMarkup::input('show_trash', self::showsTrash()),
            __('Shows the trash under the tree. Parked nodes stay parked either way — this only decides whether the list is on the screen. With it off, «Clear» goes with it and the cleanup page is where things are removed for good.', 'taxmod')
        );
    }

    /**
     * Which language is *the* one.
     *
     * ⚠️ **This is what [D-387](../../../docs/NewConcept/90-decision-log.md) was waiting for.** The
     * owner: *neutral is probably too much — we declare `en_US` as neutral in the admin config.* The
     * storage does not change: a label written in this language goes into the row with **no** locale,
     * which is what *valid everywhere* has always meant ([D-317](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Offered from what WordPress has installed plus the site's own language, because that is a
     * boundary fact and the core could not list them (`CD-1`).*
     */
    private function localeRow(): string
    {
        // ⚠️ *`en_US` and the stored value are always offered: WordPress does not list `en_US` as installed, so a select
        // without it fell back to the site's language and every save of this tab moved the default language with it — the
        // owner declared `en_US` (D-387), and on 2026-10-21 all names went blank.*
        $offered = [get_locale() => get_locale(), 'en_US' => 'en_US', self::neutralLocale() => self::neutralLocale()];

        foreach (get_available_languages() as $one) {
            $offered[$one] = $one;
        }

        ksort($offered);

        return $this->row(
            __('Default language', 'taxmod'),
            \Taxmod\WordPress\Draw\SelectMarkup::of('neutral_locale', $offered, self::neutralLocale(), false),
            __('A text written in this language counts as valid everywhere, and is stored without a language of its own. Other languages are stored beside it and win where they exist.', 'taxmod')
        );
    }

    /** How many entries one page of a list shows, for everyone; the user's own setting and the choice on the page beat it. */
    private function listPerPageRow(): string
    {
        $options = [];

        foreach (\Taxmod\Core\Listing\PageSize::SIZES as $size) {
            $options[$size] = (string) $size;
        }

        return $this->row(
            __('Entries per list page', 'taxmod'),
            \Taxmod\WordPress\Draw\SelectMarkup::of(ListPage::PER_PAGE_OPTION, $options, (string) ListPage::sitePerPage(), false),
            __('How many entries a list shows at once; the rest are a page away. Each user may choose otherwise in the user settings, and the choice on the list wins over both.', 'taxmod')
        );
    }

    /** Wie viele Datensätze eine Seite zeigt — eine Liste, kein Zahlenfeld, wie bei den Grössen darunter. */
    private function recordsPerPageRow(): string
    {
        $options = [];

        foreach (self::PAGE_SIZES as $size) {
            $options[(int) $size] = (string) $size;
        }

        return $this->row(
            __('Records per page', 'taxmod'),
            \Taxmod\WordPress\Draw\SelectMarkup::of('records_per_page', $options, (string) self::recordsPerPage(), false),
            __('How many records a node page draws at once. Drawing a record costs time; the rest are a page away.', 'taxmod')
        );
    }

    /** Ein Klick im Baum: stehen bleiben oder nach oben springen ([D-807](../../../docs/NewConcept/90-decision-log.md)). */
    private function treeClickRow(): string
    {
        $jetzt = self::treeClickJumps() ? 'jump' : 'stay';
        $wahl  = ['stay' => __('Stay where the page is', 'taxmod'), 'jump' => __('Jump to the top', 'taxmod')];
        return $this->row(
            __('Clicking a node in the tree', 'taxmod'),
            \Taxmod\WordPress\Draw\SelectMarkup::of('tree_click', $wahl, $jetzt, false),
            __('Whether the node page keeps its scroll position or starts at the top when a node in the tree is chosen. Opening a record always lands at its input.', 'taxmod')
        );
    }

    /**
     * Automatisch speichern ([D-854](../../../docs/NewConcept/90-decision-log.md)) — *sein Wort: «wir sollten dafür einen umschalter in der
     * config machen, autosave und ihn anschalten. es ist aber nicht immer das feld bei checkboxen kann es auch beim verlassen der gruppe
     * sein».*
     */
    private function autosaveRow(): string
    {
        $wahl = ['on' => __('Save on leaving a field', 'taxmod'), 'off' => __('Save only with the save button', 'taxmod')];

        return $this->row(
            __('Saving', 'taxmod'),
            \Taxmod\WordPress\Draw\SelectMarkup::of('autosave', $wahl, self::autosaves() ? 'on' : 'off', false),
            __('With «save on leaving a field» a change is written when the field loses focus — for switches and choices when the group around them is left, so several ticks travel together.', 'taxmod')
        );
    }

    /**
     * Was die geplanten Aufgaben weckt ([D-1623](../../../docs/NewConcept/90-decision-log.md)) — *sein Wort 01.12.: «ok» zum
     * Vorschlag; Strato erlaubt nur stündlich, darum steht «Server + WordPress» vor.*
     */
    private function cronClockRow(): string
    {
        $jetzt = time();

        return $this->row(
            __('Clock of the scheduled jobs', 'taxmod'),
            \Taxmod\WordPress\Draw\SelectMarkup::of(CronClock::FIELD, CronClock::labels(), CronClock::chosen()->value, false, '', ['id' => 'taxmod-cron-clock']),
            CronClock::state($jetzt) . ' '
                . __('A server cron (for instance at the hosting provider) calls this command:', 'taxmod') . ' ' . CronClock::command() . ' '
                . __('«Server cron + WordPress» keeps the page views as a safety net. «Server cron only» needs a call at least every 5 minutes and falls back to the page views when more than three calls are missing.', 'taxmod')
        );
    }

    /** One size, chosen from what has been tried rather than typed. */
    private function sizeRow(string $option, string $label, int $now, string $why): string
    {
        $options = [];

        foreach (self::SIZES as $size) {
            $options[(int) $size] = $size . 'px';
        }

        return $this->row(
            $label,
            \Taxmod\WordPress\Draw\SelectMarkup::of(str_replace('taxmod_', '', $option), $options, (string) $now, false),
            $why
        );
    }

    /**
     * Was der Bildschirm **nur zeigt** — Schemafassung, Gerüste, Rahmen-Ids.
     *
     * ⚠️ **Drei Zeilen aus der Bauanleitung, und keine davon ist einstellbar**
     * ([D-703](../../../docs/NewConcept/90-decision-log.md)). *Sie standen bisher **nur** in
     * WordPress-Optionen: lesbar über die Datenbank, sonst nirgends. `node-binding-check` prüft die
     * Rahmen-Ids seit langem — **ein Mensch konnte sie nicht sehen**.*
     *
     * ⚠️ *Deshalb ein eigener Block unter der Tabelle und nicht in ihr: **was man ändern kann und was
     * man nur wissen kann, sind zwei Sorten**, und eine Tabelle, in der die halben Zeilen nichts
     * tun, lädt zum Klicken ein, wo es nichts zu klicken gibt.*
     */
    private function facts(): string
    {
        return Screen::title(__('What this installation is made of', 'taxmod'))
            . '<div class="taxmod-config">'
            . $this->schemaRow()
            . $this->scaffoldRow()
            . $this->frameworkRow()
            . $this->scheduledReadersRow()
            . '</div>';
    }

    /**
     * D-1805: who reads the model at night without a user — module, hook and last run; given by code only, nothing to switch.
     */
    private function scheduledReadersRow(): string
    {
        $readers = \Taxmod\WordPress\ScheduledReader::registered();
        $runs    = \Taxmod\WordPress\ScheduledReader::runs();
        $lines   = [];

        foreach ($readers as $hook => $module) {
            $run     = $runs[$hook] ?? null;
            $lines[] = esc_html($module) . ' · <code>' . esc_html($hook) . '</code> · ' . esc_html($run === null
                ? __('not run yet', 'taxmod')
                /* translators: 1: date and time of the last run, 2: milliseconds, 3: reads of the model, 4: records read */
                : sprintf(__('last run %1$s, %2$d ms, %3$d reads, %4$d records', 'taxmod'), ListPage::date((int) $run['at'], true), (int) $run['ms'], (int) ($run['reads'] ?? 0), (int) $run['records']));
        }

        return $this->row(
            __('Scheduled readers', 'taxmod'),
            $lines === [] ? esc_html__('none', 'taxmod') : implode('<br>', $lines),
            __('Scheduled runs of the modules that read the model without a user, read only (the night\'s consistency check). Given by the modules\' code, not by a switch; writes stay refused.', 'taxmod')
        );
    }

    /**
     * Welche Schemafassung liegt, und welche der Kode erwartet.
     *
     * ⚠️ **Die Fassung ist der Wächter des Aufstiegs** (`CD-6`): *`Schema::install()` läuft nur,
     * wenn beide Zahlen auseinandergehen. **Gehen sie auseinander und es passiert nichts, ist das
     * genau die Lage, in der niemand nachsieht** — weil man sie nicht sehen konnte.*
     */
    private function schemaRow(): string
    {
        $liegt   = (int) get_option(Schema::VERSION_OPTION, 0);
        $erwartet = Schema::VERSION;

        return $this->row(
            __('Schema version', 'taxmod'),
            '<code>' . (int) $liegt . '</code>'
                . ($liegt === $erwartet
                    ? ''
                    : ' <strong>' . esc_html(sprintf(
                        /* translators: %d: the schema version the code expects. */
                        __('— the code expects %d', 'taxmod'),
                        $erwartet
                    )) . '</strong>'),
            $liegt === $erwartet
                ? __('The database matches the code. An upgrade runs when these two differ.', 'taxmod')
                : __('These two differ, which means an upgrade has not run. Deactivating and activating the plugin runs it.', 'taxmod')
        );
    }

    /**
     * Welche Gerüste liefen, in welcher Fassung.
     *
     * ⚠️ *Nach dem Import ist Gesätes gewöhnlicher Inhalt ([D-119](../../../docs/NewConcept/90-decision-log.md))
     * — diese Zeile sagt also nicht, was im Baum steht, sondern **welcher Lauf ihn einmal angelegt
     * hat**. Das ist der Unterschied zwischen einer Herkunft und einem Besitz.*
     */
    private function scaffoldRow(): string
    {
        $liste = [];

        foreach (self::SCAFFOLDS as $option => $name) {
            $fassung  = (int) get_option($option, 0);
            $liste[] = esc_html($name) . ' <code>' . ($fassung === 0 ? '—' : (int) $fassung) . '</code>';
        }

        return $this->row(
            __('Seeded scaffolds', 'taxmod'),
            implode('<br>', $liste),
            __('Which scaffolding runs have built this tree, and at which version. A dash means the run has never happened here — on an installation seeded from the image that is the normal case, because the image already brought everything.', 'taxmod')
        );
    }

    /**
     * Die Rahmen-Ids, die alles zusammenhalten.
     *
     * ⚠️ **Gebunden wird über die Id und nicht über den Namen**
     * ([D-510](../../../docs/NewConcept/90-decision-log.md)) — *das ist der Grund, warum es diese
     * Optionen gibt, und warum eine Umbenennung im Baum nichts zerbricht.*
     *
     * ⚠️ *Nur lesbar, ausdrücklich: **wer eine davon von Hand verstellt, hängt den Baum aus.** Der
     * Wächter bleibt `node-binding-check`; diese Zeile macht ihn nur sichtbar.*
     */
    private function frameworkRow(): string
    {
        global $wpdb;

        $rows = $wpdb->get_results(
            "SELECT option_name, option_value FROM {$wpdb->options}"
            . " WHERE option_name LIKE 'taxmod\_%\_id' ORDER BY option_name",
            ARRAY_A
        );

        $liste = [];

        foreach ((array) $rows as $eine) {
            $liste[] = '<code>' . esc_html((string) $eine['option_name']) . '</code> '
                . (int) $eine['option_value'];
        }

        return $this->row(
            __('Framework ids', 'taxmod'),
            $liste === []
                ? '<em>' . esc_html__('none', 'taxmod') . '</em>'
                : implode('<br>', $liste),
            __('The nodes everything else is bound to: the root, the trash, the branches and the roles. They are bound by id and not by name, which is why renaming any of them in the tree breaks nothing. Reading only — changing one by hand unhooks the tree.', 'taxmod')
        );
    }

    /**
     * Ob ein Schiebeschalter angehakt zurückkam.
     *
     * ⚠️ **Nach dem Wert und nicht nach dem Dasein**
     * ([D-706](../../../docs/NewConcept/90-decision-log.md)). *Der Schalter schickt eine verborgene
     * `0` vor sich her, damit «aus» **falsch** heisst und nicht «nicht beantwortet»
     * ([D-315](../../../docs/NewConcept/90-decision-log.md), [D-232](../../../docs/NewConcept/90-decision-log.md)).
     * **Damit ist das Feld immer gesetzt**, und ein `isset()` liest jedes Ausschalten als
     * Einschalten. PHP behält bei zwei gleichen Namen den letzten — steht das Kästchen an, kommt
     * `1`, sonst bleibt die `0` stehen.*
     *
     * ⚠️ *Die einzige Stelle, die diese Frage stellt: **eine zweite könnte sie anders stellen**, und
     * genau das war der Fehler — der Umbau auf den Schalter ging durch drei Aufrufe und die Frage
     * wanderte in keinem mit.*
     */
    private static function angehakt(string $field): bool
    {
        return isset($_POST[$field]) && sanitize_text_field(wp_unslash((string) $_POST[$field])) === '1';
    }

    /**
     * Take the form and store it.
     *
     * ⚠️ **`CD-5` in order and no exception for an admin-only screen**: capability, nonce, validate,
     * sanitise, act. *A size arrives as characters and is checked against the offered list rather than
     * cast — `(int) 'huge'` is `0`, and a zero that arrived that way would silently make the tree
     * invisible.*
     */
    public function handlePost(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::CONFIGURE)) {
            ListPage::fail(__('You cannot change these.', 'taxmod'));
        }

        ListPage::nonce(self::ACTION, '_taxmod_nonce');

        $reiter = self::moduleTabs();
        $tab    = isset($_POST['tab']) ? sanitize_key(wp_unslash((string) $_POST['tab'])) : '';

        // ⚠️ *Ein Modul prüft und bereinigt seine eigenen Felder; Berechtigung und Nonce sind oben schon geprüft (D-945).*
        if (isset($reiter[$tab])) {
            if (isset($_POST[self::FORGET]) && $reiter[$tab]['forget'] !== null) {
                ($reiter[$tab]['forget'])();
                set_transient(self::TEST . get_current_user_id(), __('The access data are deleted.', 'taxmod'), 60);
                wp_safe_redirect(self::tabUrl($tab, ['taxmod_saved' => '1']));

                exit;
            }

            $quelle = self::fetchingSource($reiter[$tab]);

            if ($quelle !== null && isset($_POST[FetchInterval::FIELD])) {
                FetchInterval::save($quelle->key(), sanitize_key(wp_unslash((string) $_POST[FetchInterval::FIELD])));
            }

            if (isset($_POST[AutoTake::MODULE_FIELD]) && ($reiter[$tab]['source'] !== '' || $reiter[$tab]['reader'] !== null)) {
                AutoTake::switchModule($tab, (string) wp_unslash($_POST[AutoTake::MODULE_FIELD]) === '1');
            }

            if ($reiter[$tab]['reader'] !== null) {
                MailReading::save($reiter[$tab]['reader'], $reiter[$tab]['source'] !== '', wp_unslash($_POST));
            }

            // A module that refuses what was typed answers with its reason (a string) instead of true/false: the page then says
            // that, not «Saved.» (Earth e2e 16.12.: a Reichelt feed address on the wrong host was dropped under «Saved.»).
            $answer = ($reiter[$tab]['save'])(wp_unslash($_POST));

            if (! is_string($answer) || $answer === '') {
                foreach (self::tabLines($tab) as $line) {
                    ($line['save'])(wp_unslash($_POST));
                }
            }

            if (is_string($answer) && $answer !== '') {
                set_transient(self::REFUSED . get_current_user_id(), $answer, 60);
                wp_safe_redirect(self::tabUrl($tab, ['taxmod_saved' => '0']));

                exit;
            }

            if (isset($_POST[self::TEST]) && $reiter[$tab]['test'] !== null) {
                set_transient(self::TEST . get_current_user_id(), (string) ($reiter[$tab]['test'])(), 60);
            }

            wp_safe_redirect(self::tabUrl($tab, ['taxmod_saved' => '1']));

            exit;
        }

        // ⚠️ **Nach dem *Wert* gefragt und nicht nach dem *Dasein***
        // ([D-706](../../../docs/NewConcept/90-decision-log.md)). *Hier stand `isset()`, und mit dem
        // Schiebeschalter aus [D-695](../../../docs/NewConcept/90-decision-log.md) war das **immer
        // wahr**: der Schalter schickt eine verborgene `0` vor sich her, damit «aus» auch «aus»
        // heisst — also ist das Feld **immer** gesetzt, und `isset()` las jedes Ausschalten als
        // Einschalten.* **Sein Befund:** *«kann write counts zwar ausschalten aber nach save wieder
        // alter wert».*
        //
        // ⚠️ **Es traf alle drei Schalter, nicht nur seinen** — *auch der Entwicklermodus selbst und
        // der Papierkorb liessen sich nicht mehr ausschalten. **Ein Kästchen fragt man nach dem
        // Dasein, einen Schiebeschalter nach dem Wert**, und beim Umbau auf den Schalter ist die
        // Frage nicht mitgewandert.*
        update_option(NodesScreen::DEVELOPER_OPTION, self::angehakt('developer') ? '1' : '0', true);
        update_option(self::SHOW_TRASH, self::angehakt('show_trash') ? '1' : '0', true);
        update_option(self::LIST_IMAGES, self::angehakt('list_images') ? '1' : '0', true);
        update_option(self::SORT_CHOICES, self::angehakt('sort_choices') ? '1' : '0', true);

        // ⚠️ **Nur, wenn das Formular die Zeilen auch trug** ([D-705](../../../docs/NewConcept/90-decision-log.md)).
        // *Sie stehen nur da, während der Modus an ist — **ohne diesen Merker könnte das Speichern
        // nicht unterscheiden, ob ein Haken abgewählt wurde oder ob die Zeile gar nicht dastand**,
        // und ein Formular ohne sie löschte sie alle.*
        if (isset($_POST['dev_details'])) {
            foreach (self::DEVELOPER_DETAILS as $option => $field) {
                update_option($option, self::angehakt($field) ? '1' : '0', true);
            }
        }

        $locale = isset($_POST['neutral_locale'])
            ? sanitize_text_field(wp_unslash($_POST['neutral_locale']))
            : '';

        // ⚠️ Checked against what is installed, not merely sanitised: a locale nobody has would make
        // every label fall through to the node name with no way to see why.
        if ($locale !== '' && in_array($locale, [get_locale(), 'en_US', self::neutralLocale(), ...get_available_languages()], true)) {
            update_option(self::NEUTRAL_LOCALE, $locale, true);
        }

        foreach ([self::ICON_SIZE => 'icon_size', self::FONT_SIZE => 'font_size'] as $option => $field) {
            $asked = isset($_POST[$field]) ? absint($_POST[$field]) : 0;

            if (in_array($asked, self::SIZES, true)) {
                update_option($option, $asked, true);
            }
        }

        $jeSeite = isset($_POST['records_per_page']) ? absint($_POST['records_per_page']) : 0;

        if (in_array($jeSeite, self::PAGE_SIZES, true)) {
            update_option(self::RECORDS_PER_PAGE, $jeSeite, true);
        }

        $proListe = isset($_POST[ListPage::PER_PAGE_OPTION]) ? absint($_POST[ListPage::PER_PAGE_OPTION]) : 0;

        if (\Taxmod\Core\Listing\PageSize::offered($proListe)) {
            update_option(ListPage::PER_PAGE_OPTION, $proListe, true);
        }

        $baumKlick = isset($_POST['tree_click']) ? sanitize_key(wp_unslash((string) $_POST['tree_click'])) : '';

        if (in_array($baumKlick, ['stay', 'jump'], true)) {
            update_option(self::TREE_CLICK, $baumKlick, true);
        }

        $selbst = isset($_POST['autosave']) ? sanitize_key(wp_unslash((string) $_POST['autosave'])) : '';

        if (in_array($selbst, ['on', 'off'], true)) {
            update_option(self::AUTOSAVE, $selbst, true);
        }

        if (isset($_POST[CronClock::FIELD])) {
            $abgelehnt = CronClock::save((string) wp_unslash($_POST[CronClock::FIELD]));

            if ($abgelehnt !== '') {
                set_transient(self::TEST . get_current_user_id(), $abgelehnt, 60);
            }
        }

        wp_safe_redirect(add_query_arg(
            ['page' => 'taxmod-settings', 'taxmod_saved' => '1'],
            admin_url('admin.php')
        ));

        exit;
    }

    /**
     * The tabs the modules register — Stock, Mail, eBay — each with a title, its form and its save.
     *
     * ⚠️ **His choice ([D-945](../../../docs/NewConcept/90-decision-log.md)):** *«Tabs in Configuration»* — one tab
     * «General» plus one per active module, so the WordPress menu does not grow with every module.*
     *
     * ⚠️ *An optional `guide` (callable, returns escaped HTML) is drawn as a box beside the form: how to get the keys and
     * what to do (D-963). An optional `version` (string) is shown under the tab bar in developer mode (D-968). An optional
     * `source` (the key of the module's fetching source) adds the fetch interval, and an optional `credentials` (callable,
     * escaped HTML) the access data; the page draws them in one order for every module: access, fetching, settings (D-981).
     * An optional `test` (callable, returns a plain sentence) puts «Test connection» beside the access data's own Save; it
     * runs after the save, on what was just entered. An optional `forget` (callable) adds «Delete access data», asked
     * before; it deletes and saves nothing else. An optional `reader` (OrderMailParser) fills the part «Mail» (D-1007).
     * A `page` (callable, escaped HTML) instead of `render` and `save` makes the tab a page of its own, without the
     * settings form and its «Save» — a test page such as the scanner's (D-1206).*
     *
     * @return array<string, array{title: string, page: (callable(): string)|null, render: callable(): string, save: callable(array<string, mixed>): void, guide: (callable(): string)|null, version: string, source: string, credentials: (callable(): string)|null, test: (callable(): string)|null, forget: (callable(): void)|null, reader: OrderMailParser|null}>
     */
    public static function moduleTabs(): array
    {
        $gemeldet = apply_filters(self::TABS_FILTER, []);
        $reiter   = [];

        foreach (is_array($gemeldet) ? $gemeldet : [] as $slug => $tab) {
            $slug = sanitize_key((string) $slug);

            // D-1206: a tab with `page` is a page of its own (the scanner test) and needs neither `render` nor `save`.
            $seite = is_array($tab) && is_callable($tab['page'] ?? null) ? $tab['page'] : null;

            if ($slug === '' || $slug === 'general' || ! is_array($tab) || ($seite === null && (! is_callable($tab['render'] ?? null) || ! is_callable($tab['save'] ?? null)))) {
                continue;
            }

            $reiter[$slug] = [
                'title'  => (string) ($tab['title'] ?? $slug),
                'page'   => $seite,
                'render' => $seite === null ? $tab['render'] : static fn (): string => '',
                'save'   => $seite === null ? $tab['save'] : static function (array $post): void {},
                'guide'  => is_callable($tab['guide'] ?? null) ? $tab['guide'] : null,
                'version' => sanitize_text_field((string) ($tab['version'] ?? '')),
                'source' => sanitize_key((string) ($tab['source'] ?? '')),
                'credentials' => is_callable($tab['credentials'] ?? null) ? $tab['credentials'] : null,
                'test'   => is_callable($tab['test'] ?? null) ? $tab['test'] : null,
                'forget' => is_callable($tab['forget'] ?? null) ? $tab['forget'] : null,
                'reader' => ($tab['reader'] ?? null) instanceof OrderMailParser ? $tab['reader'] : null,
                // Stefan 28.12.2026: the process a tab sets (purchasing, inbound, stock, production, sales, shipping); '' for a technical tab.
                'process' => sanitize_key((string) ($tab['process'] ?? '')),
            ];
        }

        return $reiter;
    }

    /**
     * Which mails the module reads, from its reader's own word (D-1007), and his choices for them (D-1008): read or not,
     * how often, and — with an API beside the mails — only updates or the whole truth.
     *
     * @param array{reader: OrderMailParser|null, source: string} $tab
     */
    private static function mailPart(array $tab): string
    {
        $reader = $tab['reader'];

        if ($reader === null) {
            return '';
        }

        // ⚠️ *Sein Wunsch vom 2026-10-28 (D-1016): «pro modul sollten die unterschiedlichen mails aufgelistet sein … alle die
        // nicht supported sind ausgegraut», «der benutzer kann sie abwählen» und «dann werden diese mails in den ordner verworfen
        // gelegt».*
        return MailReading::kindBoxes($reader)
            . MailReading::fields($reader, $tab['source'] !== '');
    }

    /** One part of a module tab under its heading; nothing when the module gives nothing, no heading when there is none. */
    private static function section(string $heading, string $html, bool $always = false, string $empty = ''): string
    {
        if ($html === '' && $always) {
            $html = '<p class="description">' . esc_html($empty !== '' ? $empty : __('Nothing to set here for this module.', 'taxmod')) . '</p>';
        }

        if ($html === '') {
            return '';
        }

        return ($heading === '' ? '' : Screen::title($heading)) . $html;
    }

    /**
     * Below the module's form, outside it, because its buttons are forms of their own: what one rarely needs (D-990). Each
     * module's tab holds its own (D-1007); the «Import» tab only those of sources no tab claims.
     *
     * @param array{source: string} $tab
     * @param array<string, array{source: string}> $tabs
     */
    private static function maintenance(array $tab, string $slug, array $tabs): string
    {
        $vergeben = array_column($tabs, 'source');
        $quellen = $slug === ImportTab::SLUG
            ? array_filter(Sources::all(), static fn ($quelle): bool => ! in_array($quelle->key(), $vergeben, true))
            : array_filter([$tab['source'] === '' ? null : Sources::find($tab['source'])]);
        $html = '';

        foreach ($quellen as $quelle) {
            $html .= ($slug === ImportTab::SLUG ? '<h3>' . esc_html($quelle->label()) . '</h3>' : '') . InboxScreen::maintenance($quelle);
        }

        return $html;
    }

    private static function fetchingSource(array $tab): ?FetchingSource
    {
        $quelle = $tab['source'] === '' ? null : Sources::find($tab['source']);

        return $quelle instanceof FetchingSource ? $quelle : null;
    }

    /** @param array<string, array{title: string, render: callable(): string, save: callable(array<string, mixed>): void}> $reiter */
    private function tabBar(array $reiter, string $aktiv): string
    {
        if ($reiter === []) {
            return '';
        }

        // Stefan 21.12. «gleiche Darstellung = gleicher Baustein»: the tabs are the shared views bar, not a tab row of its own.
        $tabs = [['', __('General', 'taxmod')]];

        foreach ($reiter as $slug => $tab) {
            // D-1741: a tab that moved to the logistics is not offered here; its old address leads there (leadToMovedTab).
            if (self::elsewhere($slug) !== '') {
                continue;
            }

            $tabs[] = [(string) $slug, $tab['title']];
        }

        return StatusBar::views($tabs, $aktiv, static fn (string $slug): string => add_query_arg(
            $slug === '' ? ['page' => 'taxmod-settings'] : ['page' => 'taxmod-settings', 'tab' => $slug],
            admin_url('admin.php')
        ));
    }

    private static function notice(): string
    {
        if (! isset($_GET['taxmod_saved'])) {
            return '';
        }

        $refused = get_transient(self::REFUSED . get_current_user_id());
        delete_transient(self::REFUSED . get_current_user_id());

        if ((string) wp_unslash($_GET['taxmod_saved']) === '0' && is_string($refused) && $refused !== '') {
            return '<div class="notice notice-error is-dismissible"><p>' . esc_html__('Not saved:', 'taxmod') . ' ' . esc_html($refused) . '</p></div>';
        }

        $test = get_transient(self::TEST . get_current_user_id());
        delete_transient(self::TEST . get_current_user_id());

        return '<div class="notice notice-success is-dismissible"><p>'
            . esc_html__('Saved.', 'taxmod') . '</p></div>'
            . (is_string($test) && $test !== '' ? '<div class="notice notice-info is-dismissible"><p>' . esc_html($test) . '</p></div>' : '');
    }

    /**
     * Which language stands for *everywhere*.
     *
     * ⚠️ **The site's own language until somebody declares one**, which is what the interim in
     * `NodesScreen` did — so nothing has to be migrated: an installation that never opens this screen
     * behaves exactly as it did.
     */
    public static function neutralLocale(): string
    {
        $declared = (string) get_option(self::NEUTRAL_LOCALE, '');

        if ($declared !== '') {
            return $declared;
        }

        $site = get_locale();

        return $site === '' ? 'en_US' : $site;
    }

    /**
     * Puts the default language back where the label texts are, once, after a save moved it away (see {@see self::localeRow()}).
     *
     * ⚠️ *Measured, not guessed: only when more texts stand under `en_US` than under the stored language — the language the
     * owner declared (D-387). Anyone can change it again on the settings page.*
     */
    public static function repairNeutralLocale(): void
    {
        if ((int) get_option(self::NEUTRAL_LOCALE_REPAIR, 0) >= 1) {
            return;
        }

        update_option(self::NEUTRAL_LOCALE_REPAIR, 1, true);

        $stored = (string) get_option(self::NEUTRAL_LOCALE, '');

        if ($stored === '' || $stored === 'en_US') {
            return;
        }

        $count = static fn (string $locale): int => WpdbLabelRepository::textsIn($locale);

        if ($count('en_US') > $count($stored)) {
            update_option(self::NEUTRAL_LOCALE, 'en_US', true);
        }
    }

    /**
     * Welche Sprache gerade **gewählt** ist — und die Standardsprache, wo keine gewählt ist.
     *
     * ⚠️ **Ein Umstand und keine Einstellung** ([D-389](../../../docs/NewConcept/90-decision-log.md)):
     * *er reist in der Adresse (`taxmod_locale`), so wie der Faltzustand. Er wird nirgends gespeichert
     * — wer die Seite ohne ihn aufruft, arbeitet in seiner eigenen Sprache (D-1577), ausserhalb des Admin in der
     * Standardsprache.*
     *
     * ⚠️ **An **einer** Stelle gelesen, aus demselben Grund, aus dem
     * {@see self::neutralLocale()} an einer steht** ([D-387](../../../docs/NewConcept/90-decision-log.md)):
     * *zwei Leser desselben Umstands beantworten ihn irgendwann verschieden — und dann liest der
     * Bildschirm eine Sprache und der Speicher schreibt eine andere. Genau das war TASK-061.*
     */
    public static function requestedLocale(): string
    {
        $asked = isset($_GET['taxmod_locale'])
            ? sanitize_text_field(wp_unslash((string) $_GET['taxmod_locale']))
            : '';

        return self::pickLocale($asked, is_admin() ? get_user_locale() : '', self::neutralLocale());
    }

    /**
     * Die gewählte Sprache, sonst im Admin die des Benutzers, sonst die Standardsprache.
     *
     * ⚠️ **[D-1577](../../../docs/NewConcept/90-decision-log.md), ändert D-389 für den Admin.** *INF-146, sein Wort am 2026-11-21:
     * «Ja, bitte in meiner Sprache.» Umbenennen schreibt im Admin in die Benutzersprache. Live-Check 13 sah «Value / Prefix / Unit», obwohl
     * «Wert / Präfix / Einheit» unter de_DE stand: ohne `taxmod_locale` zeichnete der Admin in der Standardsprache en_US.
     * Fehlt ein Text in der Benutzersprache, fällt die Kette weiter auf die Standardsprache (D-645). Ausserhalb des Admin
     * (REST, Fähigkeiten, Cron) bleibt es die Standardsprache, damit Schreiber dort keine Übersetzung anlegen, wo sie den
     * Grundnamen meinen.*
     */
    public static function pickLocale(string $asked, string $userLocale, string $neutral): string
    {
        if ($asked !== '') {
            return $asked;
        }

        return $userLocale === '' ? $neutral : $userLocale;
    }

    public static function inDeveloperMode(): bool
    {
        return (bool) get_option(NodesScreen::DEVELOPER_OPTION, false);
    }

    /**
     * ⚠️ **`'1'` als Vorgabe und nicht `false`** — eine Option, die es noch nie gab, muss
     * *sichtbar* heissen ([D-693](../../../docs/NewConcept/90-decision-log.md)). *Deshalb wird beim
     * Speichern ausdrücklich `'0'` geschrieben statt der Wert gelöscht: «aus» und «nie gesetzt»
     * sähen sonst gleich aus und bedeuteten das Gegenteil.*
     */
    /** Die gewählte Seitengrösse; was keine der vier ist, zählt als fünf (D-763). */
    public static function recordsPerPage(): int
    {
        $size = (int) get_option(self::RECORDS_PER_PAGE, 5);

        return in_array($size, self::PAGE_SIZES, true) ? $size : 5;
    }

    /** Ob beim Verlassen eines Feldes gespeichert wird; Vorgabe ist «ja» ([D-854](../../../docs/NewConcept/90-decision-log.md)). */
    public static function autosaves(): bool
    {
        return get_option(self::AUTOSAVE, 'on') !== 'off';
    }

    /** Ob ein Klick im Baum nach oben springt; Vorgabe ist «bleiben» ([D-807](../../../docs/NewConcept/90-decision-log.md)). */
    public static function treeClickJumps(): bool
    {
        return get_option(self::TREE_CLICK, 'stay') === 'jump';
    }

    public static function showsTrash(): bool
    {
        return get_option(self::SHOW_TRASH, '1') !== '0';
    }

    public static function defaultIconSize(): int
    {
        $size = (int) get_option(self::ICON_SIZE, 17);

        return in_array($size, self::SIZES, true) ? $size : 17;
    }

    public static function defaultFontSize(): int
    {
        $size = (int) get_option(self::FONT_SIZE, 15);

        return in_array($size, self::SIZES, true) ? $size : 15;
    }
}
