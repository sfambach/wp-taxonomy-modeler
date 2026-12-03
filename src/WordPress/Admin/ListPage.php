<?php declare(strict_types=1);

namespace Taxmod\WordPress\Admin;

use Taxmod\WordPress\Draw\HintMarkup;
use Taxmod\Core\Listing\ListColumn;
use Taxmod\WordPress\Draw\DialogMarkup;
use Taxmod\Core\Listing\ListView;
use Taxmod\Core\Listing\PageSize;
use Taxmod\WordPress\Plugin;

/**
 * One look for every list screen of the modeller and its modules (D-989): a big heading saying where one is, bulk actions
 * above, a WordPress list table, the row's buttons on the right, its details in a full-width row below that opens in
 * place, and «Expand all» above. Returns strings (CD-8); escaping of the parts passed in as HTML is the caller's.
 *
 * ```mermaid
 * flowchart TB
 *   H["heading · where one is · version"] --> N["tabs · search"] --> B["bulk actions · filters · expand all · count"]
 *   B --> T["list table"]
 *   T --> R["row · cells · buttons right"]
 *   R --> D["details row · opens below · drawn when opened"]
 * ```
 *
 * D-1147: a long list waits for a search before it draws a row ({@see self::waitsForSearch()}), and a row's details may be
 * drawn only when they are opened ({@see self::lazyDetails()}): the page asks admin-ajax, the module answers through
 * {@see self::DETAILS_FILTER}.
 *
 * @see docs/NewConcept/90-decision-log.md D-989
 */
final class ListPage
{
    /**
     * The actions column's width where a list names none: as its buttons ask, on one line where there is room (D-1606, his screenshot 2026-11-30 «Aufträge»:
     * 21em for «Abschließen» and a bin left a gap the names lacked). A list may still name a width of its own.
     */
    public const ACTIONS_WIDTH = '';

    /**
     * D-1606 (Stefan 2026-11-30 «9 von 9 … könnte eigentlich umbrechen … da, wo du viel Text hast, die ist genauso schmal»): the
     * width of a column of short values — a count, «9/9», a status, a date. It is as narrow as its values, its head breaks at
     * its syllables, and the room goes to the columns of text, which share it by how much they hold.
     */
    public const FIT = 'fit';

    /** Below this width of its container a list leaves its secondary columns out (Live-Check 7: 706 px beside the navigation). */
    public const NARROW = '800px';

    /** Numbers the lists of one page that leave columns out, for their own id. */
    private static int $ranked = 0;

    /** Whether this page already carries the loader of lazy details. */
    private static bool $loaderSent = false;

    /** The primary «Zurück» of a dialog whose action is risky; admin.js closes the dialog with it as «Abbrechen» does. */
    public const DIALOG_BACK = 'taxmod-dialog-back';

    /** The admin-post action that keeps a user's column choice (D-1054). */
    public const COLUMNS_ACTION = 'taxmod_list_columns';

    /** The admin-ajax action that draws one row's details when it is opened (D-1147). */
    public const DETAILS_ACTION = 'taxmod_list_details';

    /** The filter a module answers to draw the details of its rows: `(null, string $source, array<string, string> $args)` → HTML or null. */
    public const DETAILS_FILTER = 'taxmod_list_details';

    /** The query value that asks a list waiting for a search to show everything, page by page (D-1147). */
    public const SHOW_ALL = 'all';

    /** Entries per list page: the query value of the choice on the page, the user meta of the user setting, the site option. */
    public const PER_PAGE_QUERY  = 'per_page';
    public const PER_PAGE_META   = 'taxmod_list_per_page';
    public const PER_PAGE_OPTION = 'taxmod_list_per_page';

    /** User meta: list id => the size last chosen on that list (D-1545 F1); the admin-ajax action that keeps it. */
    public const PER_PAGE_CHOSEN_META = 'taxmod_list_per_page_chosen';
    public const PER_PAGE_ACTION      = 'taxmod_list_per_page';

    /** The query value of the page a list shows. */
    public const PAGE_QUERY = 'paged';

    /** User meta: list id => the non-fixed column keys the user chose. */
    private const COLUMNS_META = 'taxmod_list_columns';

    /** The admin-ajax action that keeps how a side tree was left: its open branches (his wish 2026-11-09). */
    public const TREE_STATE_ACTION = 'taxmod_tree_state';

    /** User meta: tree id => `chosen` (the branch last opened) and `open` (the branches folded open). */
    private const TREE_STATE_META = 'taxmod_tree_state';

    /**
     * The user's column choice for a list, or null for its starting set.
     *
     * @return list<string>|null
     */
    public static function chosenColumns(string $listId): ?array
    {
        $all = get_user_meta(get_current_user_id(), self::COLUMNS_META, true);

        return is_array($all) && isset($all[$listId]) && is_array($all[$listId]) ? array_values(array_map('strval', $all[$listId])) : null;
    }

    /**
     * A list as the request asks for it: the user's columns, the search `s`, the column filters `f[key]`, `orderby` and `order`.
     *
     * @param list<ListColumn> $columns
     */
    public static function view(string $listId, array $columns, string $defaultOrder = ''): ListView
    {
        $filters = [];

        foreach ((array) ($_GET['f'] ?? []) as $key => $text) {
            if (is_string($text)) {
                $filters[sanitize_key((string) $key)] = sanitize_text_field(wp_unslash($text));
            }
        }

        $orderBy = sanitize_key((string) ($_GET['orderby'] ?? ''));

        return new ListView(
            $columns,
            self::chosenColumns($listId),
            sanitize_text_field(wp_unslash((string) ($_GET['s'] ?? ''))),
            $filters,
            $orderBy === '' ? $defaultOrder : $orderBy,
            sanitize_key((string) ($_GET['order'] ?? '')) === 'desc'
        );
    }

    /**
     * The button «Spalten»: a small form with one box per column that is not fixed, «Apply» and «Starting set». The choice is the
     * user's own and stays for this list (design 7.2, 7.9).
     */
    public static function columnMenu(string $listId, ListView $view, string $returnUrl): string
    {
        $shown = array_map(static fn (ListColumn $c): string => $c->key, $view->visible());
        $boxes = '';

        foreach ($view->columns() as $column) {
            if ($column->fixed) {
                continue;
            }

            $boxes .= '<label style="display:block;white-space:nowrap"><input type="checkbox" name="columns[]" value="' . esc_attr($column->key) . '"'
                . (in_array($column->key, $shown, true) ? ' checked' : '') . '> ' . esc_html($column->label) . '</label>';
        }

        if ($boxes === '') {
            return '';
        }

        return '<details class="taxmod-columns alignleft actions" style="position:relative"><summary class="button">' . esc_html__('Columns', 'taxmod') . '</summary>'
            . '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="position:absolute;z-index:20;background:#fff;border:1px solid #c3c4c7;padding:8px 12px;margin-top:4px;max-height:60vh;overflow:auto;box-shadow:0 2px 6px rgba(0,0,0,.15)">'
            . wp_nonce_field(self::COLUMNS_ACTION, '_wpnonce', true, false)
            . '<input type="hidden" name="action" value="' . esc_attr(self::COLUMNS_ACTION) . '"><input type="hidden" name="list" value="' . esc_attr($listId) . '">'
            . '<input type="hidden" name="return" value="' . esc_attr($returnUrl) . '">' . $boxes
            . '<p style="margin:8px 0 0;white-space:nowrap">' . get_submit_button(__('Apply', 'taxmod'), 'primary small', 'apply', false) . ' '
            . get_submit_button(__('Starting set', 'taxmod'), 'small', 'reset', false) . '</p></form></details>';
    }

    /** Whether the request asks a list waiting for a search to show all of it (D-1147). */
    /**
     * How the user left a side tree: the branch last chosen and the branches open.
     *
     * @return array{chosen: int, open: list<int>}
     */
    public static function treeState(string $tree): array
    {
        $all   = get_user_meta(get_current_user_id(), self::TREE_STATE_META, true);
        $state = is_array($all) && isset($all[$tree]) && is_array($all[$tree]) ? $all[$tree] : [];

        return ['chosen' => absint($state['chosen'] ?? 0), 'open' => array_values(array_filter(array_map('absint', (array) ($state['open'] ?? []))))];
    }

    /**
     * The branch a side tree shows: the one the request names, kept for next time — or, when it names none, the one he
     * left. *His word 2026-11-09: «hier fange ich immer neu an … der zuletzt göffnete ast und das offenen äste gespeichert».*
     */
    public static function treeChosen(string $tree, int $chosen): int
    {
        if ($chosen > 0) {
            self::keepTreeState($tree, ['chosen' => $chosen]);

            return $chosen;
        }

        return self::treeState($tree)['chosen'];
    }

    /**
     * A tree in the left column, the same for every module (architecture thread 2026-11-09, D-1186): the title, the page's
     * own buttons, «Expand all» and «Collapse all», then the tree. The open branches are kept per user and set again when
     * he comes back; `assets/side-tree.js` does both.
     *
     * ```mermaid
     * flowchart LR
     *   L["page load"] --> S["stored open branches"] --> T["tree drawn open as left"]
     *   F["fold, expand all, collapse all"] --> K["kept in user meta"]
     * ```
     *
     * @param string $chooser the tree, escaped HTML — the modeller's node or record chooser drawn inline
     * @param string $buttons escaped HTML beside the title, e.g. «+ New place»
     * @param string $class   a class of the module's own for the box
     */
    public static function sideTree(string $tree, string $title, string $chooser, string $buttons = '', string $class = ''): string
    {
        wp_enqueue_script(Plugin::SIDE_TREE_SCRIPT);

        $tool = static fn (string $act, string $icon, string $word): string => \Taxmod\WordPress\Draw\IconMarkup::lifted('<button type="button" class="button button-small taxmod-icon-button taxmod-side-tree-' . $act . '" title="' . esc_attr($word) . '">'
            . \Taxmod\Core\Renderer\IconMarkup::dashicon($icon, $word) . '</button>');

        return '<div class="taxmod-side-tree' . ($class === '' ? '' : ' ' . esc_attr($class)) . '" data-taxmod-tree="' . esc_attr($tree) . '"'
            . ' data-taxmod-tree-open="' . esc_attr((string) wp_json_encode(self::treeState($tree)['open'])) . '"'
            . ' data-taxmod-tree-save="' . esc_url(add_query_arg(['action' => self::TREE_STATE_ACTION, '_ajax_nonce' => wp_create_nonce(self::TREE_STATE_ACTION)], admin_url('admin-ajax.php'))) . '">'
            . '<div class="taxmod-side-tree-head"><p class="taxmod-shell-title">' . esc_html($title) . '</p>'
            . '<span class="taxmod-side-tree-tools">' . $buttons . $tool('expand', 'arrow-down-alt2', __('Expand all', 'taxmod')) . $tool('collapse', 'arrow-up-alt2', __('Collapse all', 'taxmod')) . '</span></div>'
            . $chooser . '</div>';
    }

    /** admin-ajax: logged in → nonce → validate → sanitize → keep the open branches of one side tree. */
    public static function saveTreeState(): void
    {
        if (! current_user_can('read')) {
            wp_send_json_error(['message' => __('Not allowed.', 'taxmod')], 403);
        }

        check_ajax_referer(self::TREE_STATE_ACTION);

        $tree = sanitize_key((string) wp_unslash($_POST['tree'] ?? ''));

        if ($tree === '') {
            wp_send_json_error(['message' => __('No tree named.', 'taxmod')], 400);
        }

        self::keepTreeState($tree, ['open' => array_values(array_unique(array_filter(array_map('absint', (array) wp_unslash($_POST['open'] ?? [])))))]);
        wp_send_json_success();
    }

    /** Forgets how every side tree was left (Benutzereinstellungen). */
    public static function resetTreeStates(): void
    {
        delete_user_meta(get_current_user_id(), self::TREE_STATE_META);
    }

    /** @param array{chosen?: int, open?: list<int>} $change */
    private static function keepTreeState(string $tree, array $change): void
    {
        $all = get_user_meta(get_current_user_id(), self::TREE_STATE_META, true);
        $all = is_array($all) ? $all : [];

        $all[$tree] = $change + (is_array($all[$tree] ?? null) ? $all[$tree] : []);
        update_user_meta(get_current_user_id(), self::TREE_STATE_META, $all);
    }

    /** Forgets every list's chosen columns of the current user (D-1232, his Benutzereinstellungen). */
    public static function resetColumns(): void
    {
        delete_user_meta(get_current_user_id(), self::COLUMNS_META);
    }

    public static function showsAll(): bool
    {
        return sanitize_key((string) ($_GET[self::SHOW_ALL] ?? '')) === '1';
    }

    /**
     * D-1147: a list that waits for a search draws no row until the user searched, set a column filter, narrowed it with a
     * filter of the page (`$narrowed`) or asked for everything. ⚠️ *His word, 2026-11-04: «umso mehr Materialien wir brauchen,
     * umso länger braucht es das erste Mal, diese Materialliste zu öffnen … dass man einen Suchbegriff eingibt und dass dann nur
     * das Gesuchte kommt, anstatt alles».*
     */
    public static function waitsForSearch(ListView $view, bool $narrowed = false): bool
    {
        return ! $view->narrowed() && ! $narrowed && ! self::showsAll();
    }

    /**
     * The one row a waiting list shows: what to do, and «Show all» for the mass view, which stays paged.
     *
     * @param int      $columns the shown columns, without checkbox and actions
     * @param int|null $total   how many entries «Show all» brings, when that is known without drawing them
     */
    public static function searchPrompt(int $columns, string $allUrl, ?int $total = null): string
    {
        $all = $total === null ? __('Show all', 'taxmod') : sprintf(/* translators: %d: number of entries */ __('Show all (%d)', 'taxmod'), $total);

        return '<tr class="no-items taxmod-list-prompt"><td class="colspanchange" colspan="' . esc_attr((string) ($columns + 2)) . '">'
            . \Taxmod\Core\Renderer\IconMarkup::dashicon('search') . ' '
            . esc_html__('Enter a search term or set a filter: only what matches is loaded.', 'taxmod')
            . ' <a class="button" href="' . esc_url($allUrl) . '">' . esc_html($all) . '</a></td></tr>';
    }

    /**
     * The details of a row, drawn when the row is opened (D-1147), or a folded section of {@see self::record()}, drawn on its first
     * opening: a placeholder the page fills from admin-ajax. The module
     * answers {@see self::DETAILS_FILTER} for `$source`, checks its own capability, and returns the HTML.
     *
     * @param array<string, string|int> $args what the module needs to draw this row's details again
     */
    public static function lazyDetails(string $source, array $args): string
    {
        // A section of a record page may have no list that brings the loader; the loader guards itself against a second copy.
        $loader = self::$loaderSent ? '' : self::detailsScript();
        self::$loaderSent = true;

        return $loader . '<div class="taxmod-list-lazy" data-url="' . esc_url(admin_url('admin-ajax.php')) . '" data-source="' . esc_attr(sanitize_key($source)) . '"'
            . ' data-args="' . esc_attr((string) wp_json_encode(array_map('strval', $args))) . '" data-nonce="' . esc_attr(wp_create_nonce(self::DETAILS_ACTION)) . '">'
            . '<span class="spinner is-active" aria-hidden="true"></span> <span class="description">' . esc_html__('Loading …', 'taxmod') . '</span></div>';
    }

    /** admin-ajax: capability → nonce → validate → sanitize → the module draws → JSON. */
    public static function details(): void
    {
        if (! current_user_can('read')) {
            wp_send_json_error(['message' => __('Not allowed.', 'taxmod')], 403);
        }

        check_ajax_referer(self::DETAILS_ACTION, 'nonce');

        $source  = sanitize_key((string) wp_unslash($_POST['source'] ?? ''));
        $decoded = json_decode((string) wp_unslash($_POST['args'] ?? '{}'), true);
        $args    = [];

        foreach (is_array($decoded) ? $decoded : [] as $key => $value) {
            if (is_scalar($value)) {
                $args[sanitize_key((string) $key)] = sanitize_text_field((string) $value);
            }
        }

        try {
            $html = $source === '' ? null : apply_filters(self::DETAILS_FILTER, null, $source, $args);
        } catch (\Throwable $e) {
            wp_send_json_error(['message' => $e->getMessage()], 500);
        }

        if (! is_string($html)) {
            wp_send_json_error(['message' => __('These details are not available.', 'taxmod')], 404);
        }

        wp_send_json_success(['html' => $html]);
    }

    /** admin-post: capability → nonce → validate → sanitize → keep the choice → back to the list. */
    public static function saveColumns(): void
    {
        if (! current_user_can('read')) {
            wp_die(esc_html__('Not allowed.', 'taxmod'), '', ['response' => 403]);
        }

        check_admin_referer(self::COLUMNS_ACTION);

        $list   = sanitize_key((string) ($_POST['list'] ?? ''));
        $return = wp_validate_redirect(esc_url_raw(wp_unslash((string) ($_POST['return'] ?? ''))), admin_url());
        $all    = get_user_meta(get_current_user_id(), self::COLUMNS_META, true);
        $all    = is_array($all) ? $all : [];

        if ($list !== '') {
            if (isset($_POST['reset'])) {
                unset($all[$list]);
            } else {
                $all[$list] = array_values(array_map('sanitize_key', array_map('strval', (array) wp_unslash($_POST['columns'] ?? []))));
            }

            update_user_meta(get_current_user_id(), self::COLUMNS_META, $all);
        }

        wp_safe_redirect($return);
        exit;
    }

    /**
     * The filter row under the column heads, one «contains» box per shown column, submitting the search form; hidden until
     * «Filter row» opens it, or open while a filter is set (design 7.2).
     */
    public static function filterRow(string $searchFormId, ListView $view): string
    {
        $active = $view->filters();
        $html   = '<tr class="taxmod-filter-row"' . ($active === [] ? ' hidden' : '') . ' style="background:#f6f7f7"><td></td>';

        foreach ($view->visible() as $column) {
            // D-1462: a column with nothing to compare (a picture) has no box; a number column says what it reads.
            if (! $column->filterable) {
                $html .= '<td></td>';

                continue;
            }

            $html .= '<td><input type="search" name="f[' . esc_attr($column->key) . ']" value="' . esc_attr($active[$column->key] ?? '') . '" form="' . esc_attr($searchFormId)
                . '" aria-label="' . esc_attr(sprintf(/* translators: %s: column */ __('Filter %s', 'taxmod'), $column->label)) . '"'
                . ($column->number ? ' data-taxmod-number placeholder="' . esc_attr__('2, >2, <2, 2-10', 'taxmod') . '" title="' . esc_attr__('A number: exactly 2, more than 2, less than 2, or from 2 to 10', 'taxmod') . '"' : '')
                . ' style="width:100%;min-width:4em"></td>';
        }

        // D-1462: a box asks after a pause, Enter at once — the button stays for Enter and the screen reader, unseen.
        return $html . '<td><button type="submit" class="screen-reader-text" form="' . esc_attr($searchFormId) . '">' . esc_html__('Filter', 'taxmod') . '</button></td></tr>';
    }

    /**
     * Page links under a list, WordPress style, and how long the page took to draw (design 20: measured as part of stage 1).
     *
     * @param callable(array<string, string>): string $url the list's address with these query values changed
     */
    public static function pagination(int $total, int $page, int $perPage, callable $url): string
    {
        $pages = (int) ceil(max(1, $total) / max(1, $perPage));
        $page  = ListView::clampPage($page, $total, $perPage);
        $took  = isset($_SERVER['REQUEST_TIME_FLOAT']) ? (int) round((microtime(true) - (float) $_SERVER['REQUEST_TIME_FLOAT']) * 1000) : 0;
        $html  = '<div class="tablenav bottom"><div class="alignleft actions"><span class="description">'
            . esc_html(sprintf(/* translators: %d: milliseconds */ __('Drawn in %d ms', 'taxmod'), $took)) . '</span></div>';

        if ($pages > 1) {
            $link  = static fn (int $to, string $text, string $label): string => $to < 1 || $to > $pages || $to === $page
                ? '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">' . $text . '</span>'
                : '<a class="button" href="' . esc_url($url(['paged' => $to === 1 ? '' : (string) $to])) . '"><span class="screen-reader-text">' . esc_html($label) . '</span><span aria-hidden="true">' . $text . '</span></a>';
            $html .= '<div class="tablenav-pages"><span class="pagination-links">' . $link(1, '«', __('First page', 'taxmod')) . ' ' . $link($page - 1, '‹', __('Previous page', 'taxmod'))
                . ' <span class="paging-input">' . esc_html(sprintf(/* translators: 1: page, 2: pages */ __('%1$d of %2$d', 'taxmod'), $page, $pages)) . '</span> '
                . $link($page + 1, '›', __('Next page', 'taxmod')) . ' ' . $link($pages, '»', __('Last page', 'taxmod')) . '</span></div>';
        }

        return $html . '<br class="clear"></div>';
    }

    /**
     * How many entries one page of the list `$listId` shows (D-1545): the choice on the page — asked now or kept from before —,
     * else the user's setting, else the site's.
     */
    public static function perPage(string $listId): int
    {
        $user   = (int) get_user_meta(get_current_user_id(), self::PER_PAGE_META, true);
        $chosen = self::asked(self::PER_PAGE_QUERY) ?? (self::chosenSizes()[$listId] ?? null);

        return PageSize::resolve($chosen, $user === 0 ? null : $user, self::sitePerPage());
    }

    /** @return array<string, int> list id => size chosen on that list by the current user */
    private static function chosenSizes(): array
    {
        $kept = get_user_meta(get_current_user_id(), self::PER_PAGE_CHOSEN_META, true);

        return is_array($kept) ? array_map('intval', array_filter($kept, 'is_numeric')) : [];
    }

    /** admin-ajax: keeps the size chosen on a list for the current user (D-1545 F1). Capability → nonce → validate → act. */
    public static function saveChosenSize(): void
    {
        if (! current_user_can('read')) {
            wp_send_json_error(['message' => __('Not allowed.', 'taxmod')], 403);
        }

        check_ajax_referer(self::PER_PAGE_ACTION);

        $list = sanitize_key((string) wp_unslash($_POST['list'] ?? ''));
        $size = absint($_POST['size'] ?? 0);

        if ($list === '' || ! PageSize::offered($size)) {
            wp_send_json_error(['message' => __('No list or size named.', 'taxmod')], 400);
        }

        update_user_meta(get_current_user_id(), self::PER_PAGE_CHOSEN_META, [$list => $size] + self::chosenSizes());
        wp_send_json_success();
    }

    /** Forgets the size chosen on every list (Benutzereinstellungen, with the column choice). */
    public static function resetChosenSizes(): void
    {
        delete_user_meta(get_current_user_id(), self::PER_PAGE_CHOSEN_META);
    }

    /** The site's setting for entries per list page (Einstellungen). */
    public static function sitePerPage(): int
    {
        return PageSize::resolve(null, null, (int) get_option(self::PER_PAGE_OPTION, PageSize::DEFAULT));
    }

    /** The page of a list the address asks for, at least 1; {@see ListView::page()} makes it fit the rows. */
    public static function pageAsked(): int
    {
        return max(1, (int) self::asked(self::PAGE_QUERY));
    }

    /**
     * One page of a list's rows, cut after search, filters and order ({@see ListView::apply()}), and the page part of the list's bar
     * for {@see self::bulkBar()} or {@see self::listBar()}: how many entries a page shows and the page links.
     *
     * @template T
     * @param string                                  $listId names the list, so the size chosen on it is kept for it alone
     * @param list<T>                                 $rows   every kept row, in the shown order
     * @param callable(array<string, string>): string $url    the list's address with these query values changed
     * @return array{rows: list<T>, total: int, complete: bool, pages: string}
     */
    public static function paged(string $listId, array $rows, callable $url): array
    {
        $perPage = self::perPage($listId);
        $total   = count($rows);

        return [
            'rows'     => ListView::page($rows, self::pageAsked(), $perPage),
            'total'    => $total,
            'complete' => ListView::onePage($total, $perPage),
            'pages'    => self::pages($listId, $total, self::pageAsked(), $perPage, $url),
        ];
    }

    /**
     * The page part of a list's bar, right beside the count: the choice of entries per page and, with more than one page, the
     * links «« ‹ 2 of 7 › »». Both are links or a choice the list script follows without loading the page (D-1408).
     *
     * @param callable(array<string, string>): string $url the list's address with these query values changed
     */
    public static function pages(string $listId, int $total, int $page, int $perPage, callable $url): string
    {
        $pages   = (int) ceil(max(1, $total) / max(1, $perPage));
        $page    = ListView::clampPage($page, $total, $perPage);
        $options = '';
        // A page link keeps the size chosen on the page; without one the settings speak again.
        $chosen  = (string) (self::asked(self::PER_PAGE_QUERY) ?? '');

        foreach (PageSize::SIZES as $size) {
            $options .= '<option value="' . esc_attr($url([self::PER_PAGE_QUERY => (string) $size, self::PAGE_QUERY => ''])) . '" data-taxmod-size="' . esc_attr((string) $size) . '"' . selected($size, $perPage, false) . '>' . esc_html((string) $size) . '</option>';
        }

        $keep = add_query_arg(['action' => self::PER_PAGE_ACTION, '_ajax_nonce' => wp_create_nonce(self::PER_PAGE_ACTION)], admin_url('admin-ajax.php'));
        $html = '<label class="taxmod-list-per-page">' . esc_html__('Per page', 'taxmod') . ' <select class="taxmod-list-per-page-choice" data-taxmod-list="' . esc_attr(sanitize_key($listId))
            . '" data-taxmod-keep="' . esc_url($keep) . '">' . $options . '</select></label>';

        if ($pages > 1) {
            $link  = static fn (int $to, string $text, string $label): string => $to < 1 || $to > $pages || $to === $page
                ? '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">' . $text . '</span>'
                : '<a class="button" href="' . esc_url($url([self::PAGE_QUERY => $to === 1 ? '' : (string) $to, self::PER_PAGE_QUERY => $chosen])) . '"><span class="screen-reader-text">' . esc_html($label) . '</span><span aria-hidden="true">' . $text . '</span></a>';
            $html .= ' <span class="pagination-links">' . $link(1, '«', __('First page', 'taxmod')) . ' ' . $link($page - 1, '‹', __('Previous page', 'taxmod'))
                . ' <span class="paging-input">' . esc_html(sprintf(/* translators: 1: page, 2: pages */ __('%1$d of %2$d', 'taxmod'), $page, $pages)) . '</span> '
                . $link($page + 1, '›', __('Next page', 'taxmod')) . ' ' . $link($pages, '»', __('Last page', 'taxmod')) . '</span>';
        }

        wp_enqueue_script(Plugin::LIST_HEAD_SCRIPT);

        return $html;
    }

    /**
     * The line «Entries per list page» in Benutzereinstellungen (the filter `taxmod_user_settings`, D-1502): empty follows the
     * site's setting; the choice on a list wins over it.
     *
     * @return list<array{label: string, control: string, save: callable}>
     */
    public static function userSetting(mixed $lines): array
    {
        $lines   = is_array($lines) ? array_values($lines) : [];
        $own     = (int) get_user_meta(get_current_user_id(), self::PER_PAGE_META, true);
        $options = [];

        foreach (PageSize::SIZES as $size) {
            $options[(string) $size] = (string) $size;
        }

        $lines[] = [
            'label'   => __('Entries per list page', 'taxmod'),
            'control' => \Taxmod\WordPress\Draw\SelectMarkup::of(self::PER_PAGE_META, $options, PageSize::offered($own) ? (string) $own : null, true,
                nothingWord: sprintf(/* translators: %d: entries per page of the site's setting */ __('As in the settings (%d)', 'taxmod'), self::sitePerPage()))
                . '<p class="description">' . esc_html__('A size chosen on a list is kept for that list and wins over this; changing this setting forgets those choices.', 'taxmod') . '</p>',
            // The settings page has checked capability and nonce for its own form (CD-5).
            'save'    => static function () use ($own): void {
                $size = absint($_POST[self::PER_PAGE_META] ?? 0);
                $size = PageSize::offered($size) ? $size : 0;

                // A new own setting means every list again: what was chosen on single lists would otherwise still win.
                if ($size !== (PageSize::offered($own) ? $own : 0)) {
                    self::resetChosenSizes();
                }

                update_user_meta(get_current_user_id(), self::PER_PAGE_META, $size === 0 ? '' : $size);
            },
        ];

        return $lines;
    }

    private static function asked(string $key): ?int
    {
        $value = isset($_GET[$key]) ? absint(wp_unslash((string) $_GET[$key])) : 0;

        return $value === 0 ? null : $value;
    }

    /** The button that shows or hides the filter row. */
    public static function filterToggle(): string
    {
        // D-1462: an icon, so the bar keeps one row beside a navigation; the word stays as tooltip and for the screen reader.
        return '<div class="alignleft actions">' . \Taxmod\WordPress\Draw\IconMarkup::lifted('<button type="button" class="button taxmod-square" onclick="'
            . esc_attr("this.closest('.wrap').querySelectorAll('.taxmod-filter-row').forEach(function(r){r.hidden=!r.hidden})") . '">'
            . self::icon('filter', __('Filter row', 'taxmod')) . '</button>') . '</div>';
    }

    /**
     * The heads of the shown columns for {@see self::table()}: each sortable, a set filter marked with a dot.
     *
     * @param callable(array<string, string>): string $url the list's address with these query values changed
     * @return list<array{0: string, 1: string, 2: string, 3: ''|'asc'|'desc', 4: bool}>
     */
    public static function heads(ListView $view, callable $url): array
    {
        $active = $view->filters();
        $heads  = [];

        foreach ($view->visible() as $column) {
            $current = $view->orderBy === $column->key;
            $next    = $current && ! $view->descending ? 'desc' : 'asc';
            $heads[] = [$column->label . (isset($active[$column->key]) ? ' •' : ''), $column->width, $url(['orderby' => $column->key, 'order' => $next === 'desc' ? 'desc' : '']),
                $current ? ($view->descending ? 'desc' : 'asc') : '', $column->secondary && ! $view->chose()];
        }

        return $heads;
    }

    /**
     * The heading: the plugin, then the screen one is on, then the version — the only `<h1>` a Taxmod screen draws (D-989,
     * D-1186). A `$hint` is the screen's explanation behind the question mark (D-661).
     */
    public static function heading(string $screen, string $version = Plugin::VERSION, string $plugin = 'Taxonomy Modeller', string $hint = ''): string
    {
        $title = esc_html($plugin) . ' › ' . esc_html($screen);

        return '<h1 class="wp-heading-inline" style="font-size:1.8em">' . ($hint === '' ? $title : HintMarkup::behind($title, $hint)) . '</h1>'
            . ' <span class="taxmod-version">v' . esc_html($version) . '</span>'
            . self::messages() . '<hr class="wp-header-end">';
    }

    /**
     * The pictures of a list's rows (D-1204): nothing when the Configuration has them off; else each media id as a small
     * thumbnail that loads only when scrolled to. The attachments are read in one go first, so a long list costs one
     * query, not one per row (CD-7).
     *
     * @param array<int, int> $media row key → attachment id (0: none)
     * @return array<int, string> row key → `<img>` or ''
     */
    public static function thumbnails(array $media): array
    {
        if (! SettingsScreen::showsListImages()) {
            return array_map(static fn (): string => '', $media);
        }

        $ids = array_values(array_unique(array_filter($media)));

        if ($ids !== []) {
            _prime_post_caches($ids, false, true);
        }

        return array_map(static fn (int $id): string => $id > 0 ? (string) wp_get_attachment_image($id, [40, 40], false, ['class' => 'taxmod-list-thumb', 'loading' => 'lazy', 'decoding' => 'async', 'alt' => '']) : '', $media);
    }

    /** Whether lists draw a picture column at all (D-1204). */
    public static function showsImages(): bool
    {
        return SettingsScreen::showsListImages();
    }

    /**
     * A form or detail with its facts in a box to the right (D-1220) — from 1100 px wide; narrower, the box stands above.
     * ⚠️ *His word, 2026-11-07: «die erklärbox ginge locker rechts hin».* The one exception to «sections one below the
     * other» (D-1196): the box belongs to the section, it is not a section of its own.
     *
     * @param string $main  the form or detail, already escaped
     * @param string $facts the box's content, already escaped
     */
    public static function beside(string $main, string $facts): string
    {
        return '<div class="taxmod-beside"><div class="taxmod-beside-facts">' . $facts . '</div><div class="taxmod-beside-main">' . $main . '</div></div>';
    }

    /**
     * D-1308: the one bar of buttons above a form or a page — left-aligned, grouped by what the buttons do, a divider between
     * the groups. ⚠️ *His word, 2026-11-11: «im Grunde ist das auf jeder Seite, dass man die Buttons oben wie so eine Toolbar
     * arrangiert. Und nicht mehr unten … ganz lieber oben links», «Jede neue Funktion reiht sich dann praktisch in diese Toolbar
     * ein».* Saving comes first, with the diskette (`Control::saving`).
     *
     * @param list<string|list<string>> $groups escaped HTML; each entry one group (a string or a list of buttons), empty groups fall away
     */
    public static function toolbar(array $groups): string
    {
        $parts = [];

        foreach ($groups as $group) {
            $html = is_array($group) ? implode(' ', array_filter($group, static fn (string $one): bool => trim($one) !== '')) : $group;

            if (trim($html) !== '') {
                $parts[] = '<span class="taxmod-toolbar-group">' . $html . '</span>';
            }
        }

        return $parts === [] ? '' : '<div class="taxmod-toolbar" role="toolbar">' . implode('<span class="taxmod-toolbar-sep" aria-hidden="true"></span>', $parts) . '</div>';
    }

    /**
     * D-1311: a part of a form that shows only while the field `$field` of the same form has the value `$value` — such as the
     * boards of the project chosen above. Hidden, its fields are disabled and not sent; without the script every part shows,
     * so the server still takes only what belongs to the chosen value. One place for dependent fields (D-1186).
     *
     * @param string $html escaped HTML
     */
    public static function shownBy(string $field, string $value, string $html): string
    {
        self::pageScripts();

        return '<div data-taxmod-shown-by="' . esc_attr($field) . '" data-taxmod-shown-for="' . esc_attr($value) . '">' . $html . '</div>';
    }

    /**
     * D-1309, D-1311: the loaders of view dialogs and dependent fields. Also queued with every module page's style (`Plugin::STYLE_ACTION`), because rows
     * that arrive later by ajax queue it where nothing is printed any more.
     */
    public static function pageScripts(): void
    {
        if (! function_exists('wp_enqueue_script')) {
            return;
        }

        // Built from the plugin folder, not the real path: the plugin may reach wp-content through a junction (see RecordPick).
        $base = WP_PLUGIN_DIR . '/' . basename(dirname(__DIR__, 3)) . '/x.php';
        wp_enqueue_style('taxmod-admin', plugins_url('assets/admin.css', $base), ['dashicons', 'buttons'], Plugin::VERSION);
        wp_enqueue_script('taxmod-view-dialog', plugins_url('assets/view-dialog.js', $base), [], Plugin::VERSION, true);
        wp_enqueue_script('taxmod-shown-by', plugins_url('assets/shown-by.js', $base), [], Plugin::VERSION, true);
    }

    /**
     * D-1309: another page shown in a dialog, so the reader looks at a record without leaving the list. The material of a
     * goods receipt is the first one (D-1069). The frame loads only when the dialog opens (`assets/view-dialog.js`), and
     * «Open fully» opens the page in a new tab. One place for every such dialog: a module draws none of its own (D-1186).
     *
     * @param string $opener plain text, or the label of `$icon`
     * @param string $url    the page to show; it is drawn as it is, so it brings its own images and buttons
     * @param bool   $button a text opener drawn as a button instead of a link — among a row's other buttons (his finding 2026-11-18)
     */
    public static function viewDialog(string $switch, string $opener, string $title, string $url, string $icon = '', bool $button = false): string
    {
        self::pageScripts();

        $frame = '<iframe class="taxmod-view-dialog-frame" data-src="' . esc_url($url) . '" title="' . esc_attr($title) . '"></iframe>';

        return '<span class="taxmod-view-dialog">' . DialogMarkup::of(
            $switch,
            $icon === '' ? esc_html($opener) : self::icon($icon, $opener),
            esc_html($title),
            $frame,
            '<a class="button" href="' . esc_url($url) . '" target="_blank" rel="noopener">' . esc_html__('Open fully', 'taxmod') . '</a>',
            // D-1451 (his finding 18.11. 18:24 «verschiedene Größen»): an icon opener in a row of buttons is framed like them.
            match (true) {
                $icon !== '' && $button => 'button taxmod-dialog-open taxmod-view-dialog-open',
                $icon !== ''            => 'button taxmod-icon-button taxmod-dialog-open',
                $button                 => 'button taxmod-dialog-open taxmod-view-dialog-open',
                default                 => 'taxmod-dialog-open taxmod-view-dialog-open',
            },
            '',
            __('Close', 'taxmod'),
            // His finding 18:25: the tooltip of an icon opener stands on the opener itself, not only on its inner glyph.
            openerTitle: $icon === '' ? '' : $opener,
        ) . '</span>';
    }

    /**
     * A form a page draws itself — an act such as «Verbrauch buchen», not a record — in the layout of the modeller's form
     * renderer (`FormRenderer`): label column, field column, the hint as the «?» beside the field, the button below. A record
     * is still edited with `taxmod_record_editor` (D-1025); this is for everything else, so every form looks the same.
     *
     * @param list<array{label: string, control: string, hint?: string, for?: string}> $rows `label` and `hint` plain text,
     *        `control` escaped HTML (CD-8), `for` the id of the control the label names
     * @param string $actions escaped HTML: the submit button and any other button, in the toolbar above the fields (D-1308)
     */
    public static function form(array $rows, string $actions = ''): string
    {
        $out = '';

        foreach ($rows as $row) {
            $out .= self::formRow($row, \Taxmod\Core\Renderer\HintMarkup::icon((string) ($row['hint'] ?? '')));
        }

        // D-1308: the buttons stand above the fields, as the toolbar.
        return '<div class="taxmod-form">' . self::toolbar([$actions]) . $out . '</div>';
    }

    /**
     * D-1521: a settings page in three columns — name, field, and what is expected written out beside it, not below. ⚠️ *His
     * word 2026-11-20: «die Feldbenamsung, das Feld und in der dritten Spalte steht dann die Erklärung dazu … wir haben rechts
     * genügend Platz … wir müssen es nicht drunter machen und die Seite damit höher».* Same rows as `form()`; `hint` is the text.
     *
     * @param list<array{label: string, control: string, hint?: string, for?: string}> $rows
     */
    public static function settings(array $rows, string $actions = ''): string
    {
        $out = '';

        foreach ($rows as $row) {
            $hint = (string) ($row['hint'] ?? '');
            $out .= self::formRow($row, $hint === '' ? '' : '<span class="taxmod-form-explain">' . esc_html($hint) . '</span>');
        }

        return '<div class="taxmod-form taxmod-form-settings">' . ($actions === '' ? '' : self::toolbar([$actions])) . $out . '</div>';
    }

    /** @param array{label: string, control: string, for?: string} $row */
    private static function formRow(array $row, string $third): string
    {
        $for = (string) ($row['for'] ?? '');

        return '<div class="taxmod-form-row">'
            . ($for === ''
                ? '<span class="taxmod-form-label">' . esc_html($row['label']) . '</span>'
                : '<label class="taxmod-form-label" for="' . esc_attr($for) . '">' . esc_html($row['label']) . '</label>')
            . '<span class="taxmod-form-field">' . $row['control'] . '</span>'
            . $third
            . '</div>';
    }

    /**
     * The message field beside the heading (D-1203): one line with the last message, the recent ones open below it —
     * written by `assets/messages.js`, so an act that does not reload the page still says what it did. ⚠️ *His word,
     * 2026-11-06: «oben neben die Überschrift, aber so, dass es nicht verzerrt … dass man die letzten Nachrichten noch sehen kann».*
     */
    public static function messages(): string
    {
        $failed = self::takeFailure();

        return '<span class="taxmod-messages" role="status" aria-live="polite"><button type="button" class="taxmod-messages-last" aria-expanded="false"></button>'
            . '<ol class="taxmod-messages-list" hidden></ol></span>'
            . ($failed === '' ? '' : '<div class="notice notice-error"><p>' . esc_html($failed) . '</p></div>');
    }

    /** Transient prefix: the failure of the last act of this user, shown once on the page it returns to (D-1254). */
    private const FAILURE = 'taxmod_act_failure_';

    /**
     * Run an act of an admin-post or admin-ajax handler so that a failure never ends on an empty page (D-1254): any exception
     * becomes a message in the message field of the page the act came from. `$work` returns where to go on success.
     *
     * ⚠️ *His word, 2026-11-09, at eBay's «Shipped» ending on an empty page: «fehler dürfen auftreten sollten wir aber abfangen
     * fehler meldung erstellen und rücksprung link bieten».*
     *
     * @param callable(): string $work the address to go to afterwards; empty for the page the act came from
     */
    public static function act(callable $work, string $back = ''): never
    {
        try {
            $to = $work();
        } catch (\Throwable $e) {
            // The cause belongs in the log; the person gets the message and the way back.
            error_log('Taxmod act failed: ' . $e::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            self::fail($e->getMessage(), $back);
        }

        wp_safe_redirect($to !== '' ? $to : self::backTo($back));
        exit;
    }

    /**
     * The hook callback of an admin-post handler, run through {@see self::act()}: `add_action('admin_post_x', ListPage::acting($handler))`.
     * A handler that returns nothing goes back to the page it came from (or `$back`); one that returns an address goes there.
     * The one wrapper instead of a copy in each module (D-1409).
     */
    public static function acting(callable $handler, string $back = ''): \Closure
    {
        return static function () use ($handler, $back): void {
            self::act(static function () use ($handler): string {
                $to = $handler();

                return is_string($to) ? $to : '';
            }, $back);
        };
    }

    /**
     * End an act with a message and a way back (D-1254): back to the page it came from, the message in its message field; where
     * a page was already sent, a short error page with a «Back» link instead of an empty one.
     */
    public static function fail(string $message, string $back = ''): never
    {
        $message = $message !== '' ? $message : __('The action could not be completed.', 'taxmod');
        $to      = self::backTo($back);

        // D-1434: a failed act did nothing, so the same form may try again.
        OnceMark::giveBack();

        if (! headers_sent() && get_current_user_id() > 0) {
            set_transient(self::FAILURE . get_current_user_id(), mb_substr($message, 0, 500), 5 * MINUTE_IN_SECONDS);
            wp_safe_redirect($to);
            exit;
        }

        wp_die(esc_html($message), esc_html__('Taxonomy Modeller', 'taxmod'), ['response' => 200, 'link_url' => esc_url($to), 'link_text' => esc_html__('Back', 'taxmod')]);
    }

    /**
     * An admin-ajax handler (D-1254): anything thrown becomes an error answer the page shows in its message field, never «0» or
     * an empty page.
     */
    public static function json(callable $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            error_log('Taxmod ajax act failed: ' . $e::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            self::jsonFailure($e->getMessage(), 500);
        }
    }

    /** The nonce of a form, checked so that a stale page is said, not died on (D-1254). */
    public static function nonce(string $action, string $field = '_wpnonce'): void
    {
        if (wp_verify_nonce(sanitize_text_field(wp_unslash((string) ($_REQUEST[$field] ?? ''))), $action) === false) {
            self::fail(self::stale());
        }
    }

    /** The nonce of an ajax call; a stale page gets an answer it can show, not «-1» (D-1254). */
    public static function ajaxNonce(string $action): void
    {
        $nonce = sanitize_text_field(wp_unslash((string) ($_REQUEST['_ajax_nonce'] ?? $_REQUEST['_wpnonce'] ?? '')));

        if (wp_verify_nonce($nonce, $action) === false) {
            self::jsonFailure(self::stale(), 403);
        }
    }

    private static function jsonFailure(string $message, int $status): never
    {
        wp_send_json_error(['message' => $message, 'html' => '<div class="notice notice-error inline"><p>' . esc_html($message) . '</p></div>'], $status);
    }

    private static function stale(): string
    {
        return __('The page was open too long or the form is no longer valid. Reload it and try again.', 'taxmod');
    }

    /**
     * Where an act goes back to. ⚠️ *A form drawn by an ajax call names that call as its referer (found by the stock module at
     * the receipt positions); then the browser's own referer, the page it stands on, is the way back.*
     */
    private static function backTo(string $back): string
    {
        $named = $back !== '' ? $back : (string) wp_get_referer();

        if ($named !== '' && ! str_contains($named, 'admin-post.php') && ! str_contains($named, 'admin-ajax.php')) {
            return $named;
        }

        $page = esc_url_raw(wp_unslash((string) ($_SERVER['HTTP_REFERER'] ?? '')));

        return $page !== '' && ! str_contains($page, 'admin-ajax.php') && wp_validate_redirect($page, '') !== '' ? $page : admin_url();
    }

    private static function takeFailure(): string
    {
        $user = get_current_user_id();
        $text = $user > 0 ? get_transient(self::FAILURE . $user) : false;

        if (! is_string($text) || $text === '') {
            return '';
        }

        delete_transient(self::FAILURE . $user);

        return $text;
    }

    /**
     * The standard page (D-1194, his word 2026-11-06 «kacheln oben dann untereinander die seiten sections»): the heading, the
     * tabs if any, the tiles, then the sections one below the other — a detail, a list, another list. Each section is drawn by
     * its own building block; this only orders them, so every Taxmod page reads the same from top to bottom.
     *
     * @param list<\Taxmod\Core\Tile\Tile>        $tiles
     * @param list<array{title?: string, html: string}> $sections `html` already escaped (CD-8)
     * @param string $attributes further attributes of the page element, already escaped — the node page carries its script switches there
     */
    public static function page(string $screen, array $tiles, array $sections, string $version = Plugin::VERSION, string $plugin = 'Taxonomy Modeller', string $hint = '', string $tabs = '', string $attributes = ''): string
    {
        $html = '<div class="wrap taxmod-page"' . $attributes . '>' . self::heading($screen, $version, $plugin, $hint) . $tabs . ($tiles === [] ? '' : Tiles::grid($tiles));

        foreach ($sections as $section) {
            $title = (string) ($section['title'] ?? '');
            $html .= '<section class="taxmod-page-section">' . ($title === '' ? '' : '<h2>' . esc_html($title) . '</h2>') . $section['html'] . '</section>';
        }

        return $html . '</div>';
    }

    /**
     * Whether the person may run this action of a bulk bar (D-1586): the right named beside its label, the same list the bar
     * was drawn from. An action without a right is the page's, which its handler checks; an unknown action is refused.
     *
     * @param array<string, string|array{0: string, 1: string}> $actions
     */
    public static function mayAct(array $actions, string $value): bool
    {
        if (! array_key_exists($value, $actions)) {
            return false;
        }

        return ! is_array($actions[$value]) || current_user_can($actions[$value][1]);
    }

    /**
     * Bulk actions on the left, «Expand all» beside them, the count on the right. The form stands alone, because each
     * row's details may hold a form of their own and forms do not nest; each row's checkbox joins it through `form=`.
     *
     * @param array<string, string|array{0: string, 1: string}> $actions action value => label, or => [label, right]: an action
     *                                                     whose right the person lacks is not drawn (D-1586); the handler asks
     *                                                     {@see self::mayAct()} with the same list, so both read one right
     * @param string $filters from {@see self::filters()}, beside the bulk actions
     * @param bool $expandable false for a list whose rows open their own view instead (D-1183): no «Expand all»
     * @param array<string, array{0: string, 1: string, 2?: bool}> $asking dialog switch → choice label, the dialog ({@see self::dialogAction()} joining
     *                                                     `$formId`): chosen and run, the dialog opens for the rows ticked; with `true` third
     *                                                     the dialog opens at once and its own form counts its rows (D-1403)
     * @param string $search from {@see self::searchBox()}: the list's search, on the right of the same row (D-1462)
     * @param string $route  the admin-post handler the bar posts to (D-1558): admin-post routes on «action», so the choice then
     *                       travels as «bulk» and the handler's name stands in «action»; empty keeps the choice in «action»
     */
    public static function bulkBar(string $formId, string $nonceAction, array $actions, string $count, string $filters = '', bool $expandable = true, array $asking = [], string $search = '', string $pages = '', string $route = ''): string
    {
        // His word 2026-11-06: «-- , drucken ... und was wir noch für aktionen haben in das selekt und dann bulk ation asuführen
        // button (nimmt nur selektierte einträge» — every action of the list stands in the one choice (D-1202).
        $options = '<option value="">' . esc_html__('Bulk actions') . '</option>';
        $dialogs = '';

        foreach ($actions as $value => $label) {
            if (! self::mayAct($actions, (string) $value)) {
                continue;
            }

            $options .= '<option value="' . esc_attr((string) $value) . '">' . esc_html(is_array($label) ? $label[0] : $label) . '</option>';
        }

        foreach ($asking as $switch => $ask) {
            [$label, $dialog] = $ask;
            // D-1403: a dialog that submits another form (a receipt form with its own ticks) opens without the bar's count.
            $options .= '<option value="ask:' . esc_attr($switch) . '" data-taxmod-ask="' . esc_attr($switch) . '"' . (($ask[2] ?? false) ? ' data-taxmod-own="1"' : '') . '>' . esc_html($label) . '</option>';
            $dialogs .= $dialog;
        }

        // WordPress's own words, untranslated here, so the bar reads like every other admin list (D-1433 G).
        // D-1462: one row — bulk actions, the page's filters, «Filter row», «Columns», expand and collapse as icons, the search on
        // the right, the count last. Architecture gate 18.11.: «Gefordert sind eine Zeile und das Suchfeld rechts darin.»
        return self::barRow('<form method="post" id="' . esc_attr($formId) . '" action="' . esc_url(admin_url('admin-post.php')) . '" class="alignleft actions bulkactions" onsubmit="' . esc_attr(self::confirmBulk($formId)) . '">'
            . wp_nonce_field($nonceAction, '_wpnonce', true, false)
            . '<label class="screen-reader-text" for="' . esc_attr($formId) . '-action">' . esc_html__('Select bulk action') . '</label>'
            . '<select name="' . ($route === '' ? 'action' : 'bulk') . '" id="' . esc_attr($formId) . '-action">' . $options . '</select> '
            . ($route === '' ? '' : '<input type="hidden" name="action" value="' . esc_attr($route) . '">')
            . get_submit_button(__('Apply'), 'action', '', false) . '</form>'
            . ($dialogs === '' ? '' : '<div class="taxmod-bulk-asks">' . $dialogs . '</div>'), $count, $filters, $expandable, $search, $pages);
    }

    /**
     * D-1500: the bar of a list that has nothing to do with ticked rows — the same one row as {@see self::bulkBar()} (the page's
     * filters, the head's icons, the search on the right, the count last), only without the choice of actions. Every
     * {@see self::table()} stands under one of the two, so no list draws a second kind of head (list-head.js builds its own row
     * only where neither stands).
     *
     * @param string $filters from {@see self::filters()}
     * @param string $search  from {@see self::searchBox()}
     * @param string $buttons the page's own buttons («Neuer Arbeitsplatz»), first in the same row — D-1526: one row, never a
     *                        toolbar above the bar; a list whose count stands in {@see self::listHead()} passes `$count` ''
     */
    public static function listBar(string $count, string $filters = '', string $search = '', bool $expandable = false, string $buttons = '', string $pages = ''): string
    {
        return self::barRow($buttons === '' ? '' : '<div class="alignleft actions taxmod-list-buttons">' . $buttons . '</div>', $count, $filters, $expandable, $search, $pages);
    }

    /** The one row of {@see self::bulkBar()} and {@see self::listBar()}: `$start` first, then filters, fold icons, search, count. */
    private static function barRow(string $start, string $count, string $filters, bool $expandable, string $search, string $pages = ''): string
    {
        return '<div class="tablenav top taxmod-list-bar">' . $start
            . $filters
            . (! $expandable ? '' : '<div class="alignleft actions taxmod-list-fold">'
            . \Taxmod\WordPress\Draw\IconMarkup::lifted('<button type="button" class="button" onclick="' . esc_attr(self::toggleAll(false)) . '">' . self::icon('arrow-down-alt2', __('Expand all', 'taxmod')) . '</button>') . ' '
            . \Taxmod\WordPress\Draw\IconMarkup::lifted('<button type="button" class="button" onclick="' . esc_attr(self::toggleAll(true)) . '">' . self::icon('arrow-up-alt2', __('Collapse all', 'taxmod')) . '</button>') . '</div>')
            . $search
            . ($count === '' && $pages === '' ? '' : '<div class="tablenav-pages taxmod-list-pages' . ($pages === '' || ! str_contains($pages, 'pagination-links') ? ' one-page' : '') . '">'
            . ($count === '' ? '' : '<span class="displaying-num">' . esc_html($count) . '</span>') . ($pages === '' ? '' : ' ' . $pages) . '</div>') . '<br class="clear"></div>';
    }

    /**
     * The stages of a process as arrow tiles that grip into each other, in their order, each with its count (D-1197);
     * views beside the process follow as plain tabs. The view over the whole process («all») closes the row: a tile with a straight
     * end, set apart from the stages, marked like a stage when it is the open one (D-1530, changed by Stefan 2026-12-03).
     *
     * @param list<array{0: string, 1: string, 2?: int|null}|list<array{0: string, 1: string, 2?: int|null}>> $steps slug, label, optional
     *        count — in process order; the last may be a list of steps, the ends a process can take side by side (half-high arrows
     *        stacked, e.g. «done» and «cancelled», D-1346)
     * @param list<array{0: string, 1: string, 2?: int|null}> $beside slug, label, optional count
     * @param (callable(string): string)|null $url the address of a step or tab; null draws the arrows as a display of a
     *        record's status, without links (D-1376)
     * @param array{0: string, 1: string, 2?: int|null}|array{} $all slug, label, optional count of the view over every stage
     */
    public static function steps(array $steps, string $active, ?callable $url, array $beside = [], array $all = []): string
    {
        // D-1530, changed 2026-12-03: «Alle» stays in the same row, but at its end. ⚠️ *His word: «mach mal "alle" immer ans ende
        // mit graden strich bei allen seiten … hier startet der Balken also mit Projekte und hört mit alle auf».*
        $all = $url === null ? [] : $all;

        $html  = '<nav class="taxmod-steps' . ($url === null ? ' is-status' : '') . '" aria-label="' . esc_attr__('Process', 'taxmod') . '"><ol>';
        $arrow = static fn (array $step): string => ($url === null ? '<span' : '<a') . ' class="taxmod-step' . ($step[0] === $active ? ' is-active' : '') . (($step[2] ?? null) === 0 ? ' is-empty' : '') . '"'
            . ($url === null ? '' : ' href="' . esc_url($url($step[0])) . '"')
            . ($step[0] === $active ? ' aria-current="step"' : '') . '><span class="taxmod-step-label">' . esc_html($step[1]) . '</span>'
            . (isset($step[2]) ? '<span class="taxmod-step-count">' . esc_html(number_format_i18n((int) $step[2])) . '</span>' : '') . ($url === null ? '</span>' : '</a>');

        foreach ($steps as $step) {
            $html .= is_array($step[0] ?? null)
                ? '<li class="taxmod-steps-ends">' . implode('', array_map($arrow, $step)) . '</li>'
                : '<li>' . $arrow($step) . '</li>';
        }

        $html .= ($all === [] ? '' : '<li class="taxmod-steps-total">' . $arrow($all) . '</li>') . '</ol>';

        foreach ($url === null ? [] : $beside as $tab) {
            $html .= '<a class="nav-tab taxmod-steps-beside' . ($tab[0] === $active ? ' nav-tab-active' : '') . '" href="' . esc_url($url($tab[0])) . '">' . esc_html($tab[1])
                . (isset($tab[2]) ? ' <span class="count">(' . (int) $tab[2] . ')</span>' : '') . '</a>';
        }

        return $html . '</nav>';
    }

    /**
     * D-1376: the one layout of a single record with a status — Fertigungsauftrag first, then every such page when it is next
     * touched. ⚠️ *His word, 2026-11-15: «Pfeil nach rechts geht's weiter im Prozess und Pfeil nach links geht's zurück … der
     * Button steht immer links».* A module brings only the content; the order is fixed here (D-1186).
     *
     * ```mermaid
     * flowchart TB
     *   T[title] --> S[status arrows, display only] --> B["toolbar: ← back · side actions · forward →"] --> F[master data] --> X[sections]
     * ```
     *
     * @param list<array{0: string, 1: string, 2?: int|null}|list<array{0: string, 1: string, 2?: int|null}>> $steps as for {@see self::steps()}
     * @param string       $back     escaped HTML of the left button, from {@see self::stepButton()}: the previous status, or «← list»
     *                               when there is none — the place is never empty
     * @param string       $forward  escaped HTML of the main button (next status →), or '' at the end of the process
     * @param list<string> $actions  escaped HTML, the side actions between the two
     * @param string       $details  escaped HTML of the master data, e.g. {@see self::form()} or the record editor
     * @param list<array{title: string, html: string, open?: bool}> $sections what belongs to the current status first (open), earlier
     *        ones folded (`open` false); `title` plain text, `html` escaped
     */
    public static function record(string $title, array $steps, string $active, string $back, string $forward, array $actions, string $details, array $sections = []): string
    {
        $html = '<div class="taxmod-record-page">'
            // An empty title leaves the heading out: a page with ListPage::recordHead names its record once (D-1526).
            . ($title === '' ? '' : '<h2 class="taxmod-record-page-title">' . esc_html($title) . '</h2>')
            . self::steps($steps, $active, null)
            . self::toolbar([$back, $actions, $forward === '' ? '' : '<span class="taxmod-record-forward">' . $forward . '</span>'])
            . $details;

        foreach ($sections as $section) {
            $html .= ($section['open'] ?? true)
                ? '<section class="taxmod-record-section"><h3>' . esc_html($section['title']) . '</h3>' . $section['html'] . '</section>'
                : '<details class="taxmod-record-section"><summary>' . esc_html($section['title']) . '</summary>' . $section['html'] . '</details>';
        }

        return $html . '</div>';
    }

    /**
     * D-1376: a step button with its arrow inside — «← label» back, «label →» forward (primary). A link with `$url`, else a submit
     * button that sends `$name` = `$value` (with `$form`, the form it belongs to). A step that needs a question first is a
     * {@see self::dialogAction()} instead, labelled the same way.
     */
    public static function stepButton(string $label, bool $forward, string $url = '', string $name = '', string $value = '', string $form = ''): string
    {
        $text  = $forward ? $label . ' →' : '← ' . $label;
        $class = 'button' . ($forward ? ' button-primary' : '');

        return $url !== ''
            ? '<a class="' . $class . '" href="' . esc_url($url) . '">' . esc_html($text) . '</a>'
            : '<button type="submit" class="' . $class . '" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '"'
                . ($form === '' ? '' : ' form="' . esc_attr($form) . '"') . '>' . esc_html($text) . '</button>';
    }

    /**
     * Tabs with counts, as WordPress draws them.
     *
     * @param list<array{0: string, 1: string, 2?: int|null}> $tabs slug, label, optional count
     * @param callable(string): string $url the address of a tab
     */
    public static function tabs(array $tabs, string $active, callable $url): string
    {
        $html = '<nav class="nav-tab-wrapper">';

        foreach ($tabs as $tab) {
            $html .= '<a class="nav-tab' . ($tab[0] === $active ? ' nav-tab-active' : '') . '" href="' . esc_url($url($tab[0])) . '">' . esc_html($tab[1])
                . (isset($tab[2]) ? ' <span class="count">(' . (int) $tab[2] . ')</span>' : '') . '</a>';
        }

        return $html . '</nav>';
    }

    /**
     * The search box on the right; a GET form of its own that the filters join through `form=`. Given to {@see self::bulkBar()}
     * as `$search` it stands in the bar's row (D-1462).
     *
     * @param array<string, string> $hidden query arguments to keep (page, tab, orderby …)
     */
    public static function searchBox(string $formId, string $value, string $placeholder, array $hidden, string $label = ''): string
    {
        $label = $label === '' ? __('Search', 'taxmod') : $label;
        $html = '<form method="get" id="' . esc_attr($formId) . '" action="' . esc_url(admin_url('admin.php')) . '">';

        foreach ($hidden as $name => $hiddenValue) {
            $html .= '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($hiddenValue) . '">';
        }

        return $html . '<p class="search-box"><label class="screen-reader-text" for="' . esc_attr($formId) . '-s">' . esc_html($label) . '</label>'
            . '<input type="search" id="' . esc_attr($formId) . '-s" name="s" value="' . esc_attr($value) . '" placeholder="' . esc_attr($placeholder) . '">'
            // D-1462: one meaning, no button of its own — typing asks after a pause, Enter at once; the button stays for Enter and the
            // screen reader, unseen.
            . '<button type="submit" class="screen-reader-text" id="' . esc_attr($formId) . '-submit">' . esc_html($label) . '</button></p></form>';
    }

    /**
     * Filter drop-downs for {@see self::bulkBar()}; a change submits the search form (D-1462).
     *
     * @param list<array{0: string, 1: array<string, string>, 2: string, 3?: string}> $filters name, value => text, current, label
     */
    public static function filters(string $searchFormId, array $filters): string
    {
        $html = '<div class="alignleft actions taxmod-list-choices">';

        foreach ($filters as $filter) {
            $id = $searchFormId . '-' . $filter[0];
            $html .= '<label class="screen-reader-text" for="' . esc_attr($id) . '">' . esc_html($filter[3] ?? $filter[0]) . '</label>'
                . '<select name="' . esc_attr($filter[0]) . '" id="' . esc_attr($id) . '" form="' . esc_attr($searchFormId) . '" onchange="' . esc_attr('this.form&&this.form.requestSubmit?this.form.requestSubmit():this.form.submit()') . '">';

            foreach ($filter[1] as $value => $text) {
                $html .= '<option value="' . esc_attr((string) $value) . '"' . ((string) $value === $filter[2] ? ' selected' : '') . '>' . esc_html($text) . '</option>';
            }

            $html .= '</select> ';
        }

        // D-1462: a choice asks at once, like the search — no second button beside «Search».
        return $html . '</div>';
    }

    /**
     * A read-only table — facts, a history, the lines of a form — in the one shape (plan-dubletten row 8); a list with selection
     * and actions is {@see self::table()}.
     *
     * @param list<array{0: string, 1?: string}> $columns label and optionally `GridMarkup::NUMBER`
     * @param list<list<string>>                 $rows    cells as escaped HTML
     */
    public static function grid(array $columns, array $rows, string $empty = '', string $class = ''): string
    {
        return \Taxmod\WordPress\Draw\GridMarkup::table($columns, $rows, $empty, $class);
    }

    /**
     * A number as the reader sees it: the site's decimal sign (D-1175), no trailing zeros; a stored decimal (string) only
     * changes its sign. The one formatter of every module page (review 2026-11-17, R-2).
     *
     * @param int<0, 12> $places for a float, how many decimals at most
     */
    public static function number(float|int|string $value, int $places = 3): string
    {
        $stored = is_string($value) ? $value : \Taxmod\Core\Renderer\DecimalText::stored((float) $value, $places);

        return \Taxmod\Core\Renderer\DecimalText::shown($stored, \Taxmod\WordPress\Plugin::siteDecimalSeparator());
    }

    /**
     * D-1500: a date, or a date with its time, as the site writes it (the WordPress options «Datumsformat» and «Zeitformat», AR-2:
     * nothing written in by hand). Accepts what the modules hold — a timestamp, `Y-m-d`, `Y-m-d H:i[:s]` or ISO 8601; an empty or
     * unreadable value gives ''. A stored `Y-m-d` without a time is a calendar day and is not shifted by the time zone.
     */
    public static function date(int|string|\DateTimeInterface|null $value, bool $withTime = false): string
    {
        $format = (string) get_option('date_format', 'd.m.Y') . ($withTime ? ' ' . (string) get_option('time_format', 'H:i') : '');

        if ($value instanceof \DateTimeInterface) {
            return wp_date($format, $value->getTimestamp()) ?: '';
        }

        if ($value === null || $value === '' || $value === 0) {
            return '';
        }

        if (is_int($value) || ctype_digit($value)) {
            return wp_date($format, (int) $value) ?: '';
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, wp_timezone());

            return $day === false ? '' : (wp_date((string) get_option('date_format', 'd.m.Y'), $day->getTimestamp()) ?: '');
        }

        try {
            $moment = new \DateTimeImmutable($value, wp_timezone());
        } catch (\Exception) {
            return '';
        }

        return wp_date($format, $moment->getTimestamp()) ?: '';
    }

    /**
     * D-1500: {@see self::date()} for a table cell, escaped, carrying its sortable value (`Y-m-d H:i`), so the head sorts by the
     * moment whatever the site's date format reads like.
     */
    public static function dateCell(int|string|\DateTimeInterface|null $value, bool $withTime = false): string
    {
        $shown = self::date($value, $withTime);

        if ($shown === '') {
            return '';
        }

        $moment = match (true) {
            $value instanceof \DateTimeInterface => $value->getTimestamp(),
            is_int($value) || ctype_digit((string) $value) => (int) $value,
            default => (int) strtotime((string) $value),
        };

        return '<span data-taxmod-sort="' . esc_attr(is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1 ? substr($value, 0, 16) : wp_date('Y-m-d H:i', $moment)) . '">' . esc_html($shown) . '</span>';
    }

    /**
     * D-1500: an amount of money in the site's language — «1.234,50 €» on a German site. `$currency` is the ISO 4217 code
     * (EUR, USD, CNY …); where PHP's intl is missing, the number in the site's decimal sign and the code follow.
     */
    public static function money(float|int|string $amount, string $currency = 'EUR'): string
    {
        $currency = strtoupper(trim($currency)) ?: 'EUR';
        $value    = (float) str_replace(',', '.', (string) $amount);

        if (class_exists(\NumberFormatter::class)) {
            $shown = (new \NumberFormatter((string) get_locale(), \NumberFormatter::CURRENCY))->formatCurrency($value, $currency);

            if (is_string($shown) && $shown !== '') {
                return $shown;
            }
        }

        return number_format_i18n($value, 2) . "\u{00A0}" . $currency;
    }

    /**
     * D-1501: one input of a page form, drawn by the form renderer ({@see \Taxmod\WordPress\Draw\EdgeDrawer::control()}) — the
     * thin way in for every page and module, so no page writes its own `<input>`. A `Decimal` value arrives stored (point) and
     * is shown in the site's notation; read it back with {@see \Taxmod\Core\Renderer\DecimalText::typed()}. A quantity
     * takes {@see self::quantity()}, which carries its unit.
     *
     * @param array{form?: string, required?: bool, size?: int|string, pattern?: string, inputMode?: string, min?: int|float|string,
     *              max?: int|float|string, step?: int|float|string, rows?: int|string, columns?: int|string, id?: string,
     *              placeholder?: string, note?: string, checked?: bool, choices?: array<int|string, string>,
     *              locked?: list<int|string>, list?: string, lines?: bool, label?: string} $options
     *
     * D-1504, page forms only: `Tick` sends `$value` when ticked and nothing when not; `Choice` draws `choices` as radio
     * buttons, `$value` the one taken, `locked` greyed; `list` names a datalist that suggests values for a `Line`;
     * `label` is the screen reader's name for a box without a visible label (a table cell).
     */
    public static function field(\Taxmod\Core\Description\InputKind $kind, string $name, string $value = '', array $options = []): string
    {
        $text  = static fn (string $key): ?string => isset($options[$key]) && $options[$key] !== '' ? (string) $options[$key] : null;
        $value = $kind === \Taxmod\Core\Description\InputKind::Decimal && $value !== ''
            ? \Taxmod\Core\Renderer\DecimalText::shown($value, \Taxmod\WordPress\Plugin::siteDecimalSeparator())
            : $value;

        $control = \Taxmod\WordPress\Draw\EdgeDrawer::control(new \Taxmod\Core\Description\ValueInput(
            $kind, $name, $value, (string) ($options['form'] ?? ''), (bool) ($options['required'] ?? false), $text('size'), $text('pattern'),
            $text('inputMode'), $text('min'), $text('max'), $text('step'), $text('rows'), $text('columns'), (string) ($options['note'] ?? ''),
            null, (string) ($options['id'] ?? ''), (string) ($options['placeholder'] ?? ''),
            (bool) ($options['checked'] ?? false), (array) ($options['choices'] ?? []), array_values((array) ($options['locked'] ?? [])),
            (string) ($options['list'] ?? ''), (bool) ($options['lines'] ?? false), (string) ($options['label'] ?? ''),
        ));

        // Prüftor 20.11.: a field of a page that was `required` stays one — the browser's stop is behaviour, not decoration. The
        // renderer for model fields keeps aria-required alone; only this door adds the stop, on the first visible control.
        return empty($options['required']) ? $control : (string) preg_replace('/<(input|select|textarea)\b(?![^>]*type="hidden")/', '<$1 required', $control, 1);
    }

    /**
     * D-1612: the one field for a duration — a box a person types a time into («1:30:00», «90 min», «1,5 h»), shown as a clock
     * «h:mm:ss», and where the field has a stopwatch its ▶/⏸ beside it. ▶/⏸ are an event to the server ({@see
     * \Taxmod\WordPress\StopwatchRest}, Stefan 2026-12-01 «sollte das nicht einfach ein Event sein»): it saves a time typed in
     * the box, takes the moment and answers the new state, and the page shows it without loading again. The server counts, the
     * page only lets the running time tick. Without the script the button posts `$stopwatch['name']` with its start or stop value.
     *
     * @param array<string, float> $units symbol → factor, {@see \Taxmod\WordPress\ModelDoor::durationUnits()}
     * @param array{since: ?string, name: string, start: string, stop: string, now: string, record: int, field: int, form?: string}|null $stopwatch
     *        null: the field has none; `form`: the form ▶/⏸ post without the script, when it is not the box's
     * @param array<string, mixed> $options as {@see self::field()}: id, form, required
     */
    public static function duration(string $name, float $seconds, array $units, ?array $stopwatch = null, array $options = []): string
    {
        $duration = new \Taxmod\Core\Service\Duration($units);
        $running  = $stopwatch !== null && $stopwatch['since'] !== null;
        $shown    = $seconds + ($running ? max(0, (int) strtotime($stopwatch['now'] . ' UTC') - (int) strtotime((string) $stopwatch['since'] . ' UTC')) : 0);
        // The box holds what is stored; a running stretch is shown beside it, else a save while it runs would count it twice.
        $box      = self::field(\Taxmod\Core\Description\InputKind::Line, $name, $duration->shown($seconds), $options + [
            'size' => 8, 'placeholder' => __('1:30:00 or 90 min', 'taxmod'),
        ]);

        if ($stopwatch === null) {
            return '<span class="taxmod-duration">' . $box . '</span>';
        }

        wp_enqueue_script(\Taxmod\WordPress\Plugin::STOPWATCH_SCRIPT);

        $form   = (string) ($stopwatch['form'] ?? $options['form'] ?? '');
        $button = \Taxmod\WordPress\Draw\ControlMarkup::button($running
            ? new \Taxmod\Core\Renderer\Control($stopwatch['name'], $stopwatch['stop'], __('Stop the time', 'taxmod'), __('Stop the time', 'taxmod'), true, false, 'controls-pause', $form)
            : new \Taxmod\Core\Renderer\Control($stopwatch['name'], $stopwatch['start'], __('Start the time', 'taxmod'), __('Start the time', 'taxmod'), true, false, 'controls-play', $form));

        // The running time is always there, hidden while stopped, so the page can show it after an answer without drawing it.
        $clock = ' <span class="taxmod-stopwatch-running" title="' . esc_attr__('Running, counted when stopped', 'taxmod') . '"'
            . ($running ? ' data-taxmod-stopwatch="' . esc_attr((string) round($shown)) . '"' : ' hidden') . '>' . esc_html($duration->shown($shown)) . '</span>';
        $event = ' data-taxmod-stopwatch-url="' . esc_url(\Taxmod\WordPress\StopwatchRest::url()) . '" data-taxmod-stopwatch-nonce="' . esc_attr(wp_create_nonce('wp_rest'))
            . '" data-taxmod-stopwatch-record="' . esc_attr((string) $stopwatch['record']) . '" data-taxmod-stopwatch-field="' . esc_attr((string) $stopwatch['field'])
            . '" data-taxmod-stopwatch-runs="' . ($running ? '1' : '0') . '" data-taxmod-stopwatch-words="' . esc_attr((string) wp_json_encode([
                'start' => __('Start the time', 'taxmod'), 'stop' => __('Stop the time', 'taxmod'), 'startValue' => $stopwatch['start'], 'stopValue' => $stopwatch['stop'],
            ])) . '"';

        return '<span class="taxmod-duration"' . $event . '>' . $box . ' ' . $button . $clock . '<span class="taxmod-duration-error" role="alert"></span></span>';
    }

    /**
     * D-1629, Stefan 2026-12-01 14:57 «je nach Status wird ein Feld freigeschaltet, also Bauzeit, Testzeit, und dann … Gesamtzeit»: the
     * block «Zeiten» of a record — one row per kind with all that was recorded (what a settlement has not taken yet beside it), ▶/⏸ only in the row of the step the record stands in, a
     * typed time adds to that step, the total last. ▶/⏸ and «add» are events (taxmod/v1/timelog); the answer is this block again.
     *
     * @param array<string, string> $kinds step key => its word, in the module's order; kinds found in the log are added by their key
     */
    public static function timeLog(int $record, array $kinds, \Taxmod\Core\Service\TimeLog $log, string $step, int $person, string $now): string
    {
        wp_enqueue_script(\Taxmod\WordPress\Plugin::STOPWATCH_SCRIPT);

        $clock   = new \Taxmod\Core\Service\Duration([\Taxmod\Core\Service\Duration::SECONDS => 1.0]);
        $open    = $log->totals($now, true);
        $all     = $log->totals($now);
        $running = $log->runningOf($person);
        $rows    = '';

        foreach (array_keys($all + $kinds) as $kind) {
            if ($kind === '' || ($kind !== $step && ! isset($kinds[$kind]) && ($all[$kind] ?? 0.0) <= 0.0)) {
                continue;
            }

            // Stefan 01.12. 17:45 «löscht alle Zeiten»: the row shows all that was recorded, a settlement (Abschluss) takes nothing away
            // from it; what a next settlement would still take stands beside it only where the two differ.
            $shown = $clock->shown($all[$kind] ?? 0.0);
            $here  = $kind === $step;
            $runs  = $here && $running !== null;
            $cell  = $runs ? '<span data-taxmod-stopwatch="' . esc_attr((string) round($all[$kind] ?? 0.0)) . '">' . esc_html($shown) . '</span>' : esc_html($shown);
            $cell .= abs(($all[$kind] ?? 0.0) - ($open[$kind] ?? 0.0)) >= 1.0
                /* translators: %s: the time not yet settled, h:mm:ss */
                ? ' <span class="description">' . esc_html(sprintf(__('(open: %s)', 'taxmod'), $clock->shown($open[$kind] ?? 0.0))) . '</span>' : '';
            $button = $here ? ' ' . \Taxmod\WordPress\Draw\ControlMarkup::button($runs
                ? new \Taxmod\Core\Renderer\Control('timelog', 'stop', __('Stop the time', 'taxmod'), __('Stop the time', 'taxmod'), true, false, 'controls-pause')
                : new \Taxmod\Core\Renderer\Control('timelog', 'start', __('Start the time', 'taxmod'), __('Start the time', 'taxmod'), true, false, 'controls-play')) : '';
            $rows .= '<tr' . ($here ? ' class="taxmod-timelog-current"' : '') . '><th scope="row">' . esc_html($kinds[$kind] ?? $kind) . '</th><td>' . $cell . $button . '</td></tr>';
        }

        $add = $step === '' ? '' : '<tr><th scope="row"><label for="taxmod-timelog-' . $record . '">' . esc_html__('Add time', 'taxmod') . '</label></th><td>'
            . '<input type="text" id="taxmod-timelog-' . $record . '" size="8" placeholder="' . esc_attr__('1:30:00 or 90 min', 'taxmod') . '"> '
            . \Taxmod\WordPress\Draw\ControlMarkup::button(new \Taxmod\Core\Renderer\Control('timelog', 'add', __('Add time', 'taxmod'), __('Add time', 'taxmod'), true, false, 'plus-alt2')) . '</td></tr>';

        return '<div class="taxmod-timelog" data-taxmod-timelog-url="' . esc_url(\Taxmod\WordPress\TimeLogRest::url()) . '" data-taxmod-timelog-nonce="' . esc_attr(wp_create_nonce('wp_rest'))
            . '" data-taxmod-timelog-record="' . esc_attr((string) $record) . '"><table class="taxmod-timelog-table"><tbody>' . $rows . $add
            . '<tr class="taxmod-timelog-total"><th scope="row">' . esc_html__('Total time', 'taxmod') . '</th><td>' . esc_html($clock->shown($all[''])) . '</td></tr></tbody></table><span class="taxmod-duration-error" role="alert"></span></div>';
    }

    /**
     * D-1500 (D-1436: «Menge immer als Zahl + Einheit, Einheit auch bei nur Stück»): the one field for a quantity — a decimal box
     * and its unit beside it. The unit is the model's word for it, handed in by the caller; this never guesses one.
     *
     * @param array<string, string> $attributes further attributes of the box, unescaped values (e.g. `form`, `required`, `min`)
     */
    public static function quantity(string $name, string $unit, string $value = '', array $attributes = []): string
    {
        return '<span class="taxmod-quantity"><input type="text" inputmode="decimal" class="taxmod-quantity-value" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '"'
            . self::attributes($attributes) . '><span class="taxmod-quantity-unit">' . esc_html($unit) . '</span></span>';
    }

    /**
     * D-1606 (Stefan 2026-11-30 «der Name für den Bauplan … mach den doch einfach unter Fertigungsauftrag»): a row's name with
     * what it belongs to beneath it, in one cell — the column that would have held the second name gives its room to the first.
     *
     * @param string $name  finished markup of the name (a link, strong)
     * @param string $under plain text, escaped here; empty draws the name alone
     */
    public static function named(string $name, string $under): string
    {
        return $under === '' ? $name : $name . '<span class="taxmod-list-under">' . esc_html($under) . '</span>';
    }

    /**
     * The table: a checkbox column first, the given columns, the actions column last. A column with a sort address is
     * sortable; its state says whether the list is sorted by it now.
     *
     * @param list<array{0: string, 1?: string|null, 2?: string, 3?: ''|'asc'|'desc', 4?: bool}> $columns label, CSS width or {@see self::FIT}, sort address, state, secondary (gives way when narrow)
     * @param string $filterRow from {@see self::filterRow()}, under the heads
     * @param bool   $complete  every row of the answer stands in `$rows` (no further page): the head may narrow and sort them on
     *                          the page without asking the server (D-1462)
     * @param string $actionsWidth CSS width of the actions column; empty: as wide as its buttons (D-1606), so the names get
     *                          the room (his screenshots 2026-11-21 17:14 «boar eh was für ne anzeige» and 2026-11-30).
     */
    public static function table(array $columns, string $rows, string $filterRow = '', bool $complete = false, string $actionsWidth = self::ACTIONS_WIDTH): string
    {
        $head = '<tr><td class="manage-column column-cb check-column"><input type="checkbox" aria-label="' . esc_attr__('Select all', 'taxmod') . '"></td>';

        // D-1606: a head breaks after a slash too («Bestückt/» · «Fertig»), so a narrow column is not held wide by its head.
        $words = static fn (string $label): string => str_replace('/', '/<wbr>', esc_html($label));

        foreach ($columns as $column) {
            $width = match ($column[1] ?? '') {
                ''       => '',
                self::FIT => ' style="width:1%"',
                default  => ' style="width:' . esc_attr((string) $column[1]) . '"',
            };

            if (! isset($column[2]) || $column[2] === '') {
                $head .= '<th scope="col" class="manage-column"' . $width . '>' . $words($column[0]) . '</th>';

                continue;
            }

            $state = $column[3] ?? '';
            $head .= '<th scope="col" class="manage-column ' . ($state === '' ? 'sortable desc' : 'sorted ' . $state) . '"' . $width . '><a href="' . esc_url($column[2]) . '"><span>'
                . $words($column[0]) . '</span><span class="sorting-indicators"><span class="sorting-indicator asc" aria-hidden="true"></span><span class="sorting-indicator desc" aria-hidden="true"></span></span></a></th>';
        }

        $head .= '<th scope="col" class="manage-column" style="' . ($actionsWidth === '' ? '' : 'width:' . esc_attr($actionsWidth) . ';') . 'text-align:right">' . esc_html__('Actions', 'taxmod') . '</th></tr>';

        // Live-Check 7 (21.11.2026): beside the navigation a list has 706 px. A secondary column gives way below NARROW — by its
        // place in the row, so the head, the filter row and every row lose the same cell; the details row spans them all.
        $ranked = '';
        $table  = '';

        $fit    = '';
        $fitHead = '';

        foreach (array_values($columns) as $at => $column) {
            $cell = ':nth-child(' . ($at + 2) . ')';

            if (($column[4] ?? false) === true) {
                $table  = $table === '' ? 'taxmod-list-' . ++self::$ranked : $table;
                $ranked .= ($ranked === '' ? '' : ',') . "#{$table}>thead>tr>{$cell},#{$table}>tbody>tr:not(.taxmod-list-details)>{$cell},#{$table}>tfoot>tr>{$cell}";
            }

            // D-1606: a short value never breaks inside itself — «9/9», a date —, only at its spaces; the head breaks too.
            if (($column[1] ?? '') === self::FIT) {
                $table = $table === '' ? 'taxmod-list-' . ++self::$ranked : $table;
                $fit  .= ($fit === '' ? '' : ',') . "#{$table}>tbody>tr:not(.taxmod-list-details)>td{$cell}";
                $fitHead .= ($fitHead === '' ? '' : ',') . "#{$table}>thead>tr>th{$cell},#{$table}>tfoot>tr>th{$cell}";
            }
        }

        $ranked = ($ranked === '' ? '' : ":has(>#{$table}){container-type:inline-size}@container (max-width:" . self::NARROW . "){{$ranked}{display:none}}")
            // Live-Check 30.11. (2): a value of a short column is not hyphenated («Be-reit-stel-lung», «No-vem-ber»); its head is.
            . ($fit === '' ? '' : "{$fit}{overflow-wrap:normal;hyphens:manual}{$fitHead}{overflow-wrap:normal}");

        // D-1227: every list sorts, groups and filters by the same head, drawn by one script over the rows drawn here.
        wp_enqueue_script(Plugin::LIST_HEAD_SCRIPT);

        return '<style>.taxmod-list-toggle{display:inline-flex;align-items:center;justify-content:center;vertical-align:middle;padding:0}.taxmod-list-toggle .dashicons{width:20px;height:20px;font-size:20px;line-height:1;transition:transform .15s}.taxmod-list-toggle[aria-expanded="true"] .dashicons{transform:rotate(180deg)}'
            // D-1068: one height for every button in a list, his word 2026-11-01 «button höhen us sollten generell definiert werden damit sie übgerall gleich aussehen».
            . '.wp-core-ui .taxmod-list .button{display:inline-flex;align-items:center;justify-content:center;box-sizing:border-box;height:30px;min-height:30px;line-height:1;padding-top:0;padding-bottom:0;vertical-align:middle;font-size:13px}'
            // D-1230: a row opened by its link (#id) stands out, e.g. a lot from the Platzbestand.
            . '.taxmod-list tr:target > *{background:#fff8c5}'
            // Live-Check 7: a long head word («Mindestbestand») breaks at its syllables instead of widening a narrow column.
            . '.taxmod-list > thead th, .taxmod-list > tfoot th{hyphens:auto;overflow-wrap:break-word}'
            // D-1606 (Live-Check 30.11.: «Atar/i/260/0», Projekt 46 px): a name breaks at its syllables, never inside a letter run —
            // `anywhere` (Live-Check 17) let the columns of text shrink to a letter while short values and buttons took the room.
            . '.taxmod-list > tbody > tr > td{hyphens:auto;overflow-wrap:break-word}'
            // D-1606: the widths follow what the columns hold — the browser measures them (inside the Logistik frame since
            // Lager's LogisticsShell, now in every list). The actions stand on one line where there is room and break between
            // their buttons where there is not (Live-Check 30.11.: 395 px of buttons pushed «Alle» 195 px past its box).
            . '.wp-list-table.taxmod-list{table-layout:auto}'
            . '.taxmod-list > tbody > tr:not(.taxmod-list-details):not(.no-items) > td:last-child{white-space:normal}'
            . '.taxmod-list > tbody > tr > td:last-child .button{white-space:nowrap;margin-bottom:2px}'
            . '.taxmod-list-under{display:block;font-weight:400;color:#50575e}'
            . self::detailsStyle() . $ranked . '</style>' . self::detailsScript()
            . '<table' . ($table === '' ? '' : ' id="' . $table . '"') . ' class="wp-list-table widefat fixed striped table-view-list taxmod-list"' . ($complete ? ' data-taxmod-complete' : '') . '><thead>' . $head . $filterRow . '</thead><tbody>' . $rows . '</tbody>'
            // His screenshot 2026-11-19 05:47: on a table with no rows the foot reads as the head twice; it repeats the head only below rows.
            . (trim($rows) === '' || str_contains($rows, 'class="no-items') ? '' : '<tfoot>' . $head . '</tfoot>') . '</table>';
    }

    /**
     * The icons of the recurring acts, one place for all lists ([D-1230](../../../docs/NewConcept/90-decision-log.md)) — his word
     * 2026-11-08: «generell drucken knopf durch icon drucker ersetzten wie löschen durch papierkorb und vielleicht gibts ja auch was
     * für umbuchen zwei gegenläufige pfeile», «dann gleich noch ein icon für ausbuchen». Dashicon keys without their prefix.
     */
    public const ICON_PRINT = 'printer';
    public const ICON_TRANSFER = 'leftright';
    public const ICON_BOOK_OUT = 'migrate';
    public const ICON_DELETE = 'trash';
    /** D-1273: «Kopieren», the same glyph the modeller's own «Duplicate» draws. */
    public const ICON_COPY = 'admin-page';
    /** D-1451: the row acts of the stock's receipt lists — store, edit, not stored, new. */
    public const ICON_STORE = 'archive';
    public const ICON_EDIT = 'edit';
    /** D-1526: opening a row or a chosen record is the eye, everywhere. */
    public const ICON_OPEN = 'visibility';
    public const ICON_NOT_STORED = 'no';
    public const ICON_NEW = 'plus-alt2';
    /** «Zurücknehmen» of a receipt row (Lager, announced with D-1458). */
    public const ICON_UNDO = 'undo';
    /** D-1649: taking a value over, his word 2026-12-02 «so ein Icon mit Dollar- oder Eurozeichen». */
    public const ICON_MONEY = 'money-alt';

    /** An icon in place of a button's word; the word stays for the screen reader and as the tooltip. */
    public static function icon(string $icon, string $label): string
    {
        return '<span title="' . esc_attr($label) . '">' . \Taxmod\Core\Renderer\IconMarkup::dashicon($icon) . '</span>'
            . '<span class="screen-reader-text">' . esc_html($label) . '</span>';
    }

    /** {@see self::icon()} inside an element that carries the tooltip itself (D-1614): only the name for screen readers. */
    public static function untitledIcon(string $icon, string $label): string
    {
        return \Taxmod\Core\Renderer\IconMarkup::dashicon($icon) . '<span class="screen-reader-text">' . esc_html($label) . '</span>';
    }

    /** A button that is a link, drawn as its icon. */
    /**
     * D-1316: the back link of a page — ← as the first group of the toolbar (D-1308), on every page that is not a top list.
     * ⚠️ *His word, 2026-11-12: «Rücksprung sollte natürlich überall vorhanden sein».* The page knows where back is (the list it
     * came from), so it passes the address; the record editor's «return to» is where a save lands, not where back is.
     */
    /**
     * D-1521: the one head of a page — the way back and the title in one white box across the whole width. ⚠️ *His word
     * 2026-11-20: «warum machen wir den Pfeil nicht vor den Workbench-EG … dass wir da diese Zeile, die extra nicht brauchen»,
     * «wenn das Workbench-EG auch in einer weißen Box wäre … von links bis ganz rechts».* The back arrow belongs here, never
     * in the toolbar below.
     */
    public static function head(string $title, string $backUrl = '', string $backLabel = '', string $hint = ''): string
    {
        return '<div class="taxmod-page-head">' . ($backUrl === '' ? '' : self::back($backUrl, $backLabel))
            . '<h2>' . ($hint === '' ? esc_html($title) : HintMarkup::behind(esc_html($title), $hint)) . '</h2></div>';
    }

    /**
     * D-1526: the head of a list — what it lists and how many, «Arbeitsplätze (2)»; the count stands here and nowhere in the bar
     * below. ⚠️ *His word 2026-11-20: «die zwei Arbeitsplätze rechts … könntest du einfach hinter Arbeitsplatz in der Überschrift
     * und dann Klammer auf, 2, Klammer zu machen».* `$hint` is the page's explanation behind the «?».
     */
    public static function listHead(string $kinds, int $count, string $hint = ''): string
    {
        return self::head(sprintf('%s (%s)', $kinds, number_format_i18n($count)), '', '', $hint);
    }

    /**
     * D-1526: the head of one record — the way back, then the kind of thing and its name, «Arbeitsplatz – Workbench UG1».
     * ⚠️ *His word 2026-11-20: «die eigentliche Überschrift fehlt hier … Arbeitsplatz in dem Fall, weil es die Einzelansicht ist».*
     */
    public static function recordHead(string $kind, string $name, string $backUrl, string $backLabel = '', string $hint = ''): string
    {
        return self::head($kind . ' – ' . $name, $backUrl, $backLabel, $hint);
    }

    /** D-1526: the one way to open a row — the eye. ⚠️ *His word 2026-11-20: «das Auge fürs Öffnen … konsistent überall».* */
    public static function openButton(string $url, string $label = ''): string
    {
        return self::iconButton(self::ICON_OPEN, $label === '' ? __('Open', 'taxmod') : $label, $url);
    }

    public static function back(string $url, string $label = ''): string
    {
        return \Taxmod\WordPress\Draw\IconMarkup::lifted('<a class="button taxmod-icon-button taxmod-back" href="' . esc_url($url) . '" title="' . esc_attr($label === '' ? __('Back', 'taxmod') : $label) . '">'
            . self::untitledIcon('arrow-left-alt', $label === '' ? __('Back', 'taxmod') : $label) . '</a>');
    }

    /** @param array<string, string> $attributes further attributes, unescaped values (e.g. `target`, `rel`, D-1661) */
    public static function iconLink(string $icon, string $label, string $url, array $attributes = []): string
    {
        return \Taxmod\WordPress\Draw\IconMarkup::lifted('<a class="button taxmod-square' . self::hook($attributes) . '" href="' . esc_url($url) . '" title="' . esc_attr($label) . '"' . self::attributes($attributes) . '>' . self::untitledIcon($icon, $label) . '</a>');
    }

    /**
     * D-1500: the one text button of every Taxmod page — a link when `$url` is given, else a submit button with `$name`/`$value`
     * (sent with `$form` when it stands outside its form). One height for all of them comes from the stylesheet
     * (`--taxmod-control-height`), so no page sizes its own. A button that acts on one row is an {@see self::iconButton()}.
     *
     * D-1661 (R12 «Ein Knopf»): `$icon` sets a dashicon before the word; `$action` makes it a script button — `type="button"` with
     * `data-taxmod-action`, which `assets/live.js` turns into the event `taxmod:action` and locks against a second click until
     * `taxmod:done`, a failure or 8 s.
     *
     * @param array<string, string> $attributes further attributes, unescaped values (e.g. `formtarget`, `title`, `disabled`); `type` replaces «submit» for a button that only scripts act on; `class` adds a script's hook class
     */
    public static function button(string $label, string $url = '', bool $primary = false, string $name = '', string $value = '', string $form = '', array $attributes = [], string $icon = '', string $action = ''): string
    {
        $class = 'button taxmod-button' . ($primary ? ' button-primary' : '') . self::hook($attributes);
        $type  = (string) ($attributes['type'] ?? ($action === '' ? 'submit' : 'button'));
        $face  = ($icon === '' ? '' : \Taxmod\WordPress\Draw\IconMarkup::dashicon($icon) . ' ') . esc_html($label);
        unset($attributes['type']);

        return $url !== ''
            ? '<a class="' . $class . '" href="' . esc_url($url) . '"' . self::attributes($attributes) . '>' . $face . '</a>'
            : '<button type="' . esc_attr($type) . '" class="' . $class . '"'
                . ($name === '' ? '' : ' name="' . esc_attr($name) . '" value="' . esc_attr($value) . '"')
                . ($form === '' ? '' : ' form="' . esc_attr($form) . '"') . self::action($action) . self::attributes($attributes) . '>' . $face . '</button>';
    }

    /**
     * D-1500: an action as an icon square with its word as tooltip (his word 18.11.: «Buttons einheitliche Größe, Icon-Quadrate
     * mit Tooltip») — a link when `$url` is given, else a submit button with `$name`/`$value`. `$disabled` names why it cannot act
     * now; the reason becomes the tooltip. `$action` makes it a script button (D-1661, see {@see self::button()}).
     *
     * @param array<string, string> $attributes further attributes, unescaped values (e.g. `target` of a link, `data-*` a script reads, D-1661)
     *
     * @throws \InvalidArgumentException without a word, because an icon alone has no tooltip (D-1661, his rule 01.12.)
     */
    public static function iconButton(string $icon, string $label, string $url = '', string $name = '', string $value = '', string $form = '', string $disabled = '', string $formAction = '', string $action = '', array $attributes = []): string
    {
        if (trim($label) === '' && trim($disabled) === '') {
            throw new \InvalidArgumentException('An icon button needs its word as tooltip (D-1661): ' . $icon);
        }

        if ($disabled !== '') {
            return \Taxmod\WordPress\Draw\IconMarkup::lifted('<button type="button" class="button taxmod-square' . self::hook($attributes) . '" disabled title="' . esc_attr($disabled) . '">' . self::icon($icon, $disabled) . '</button>');
        }

        if ($action !== '' && $url === '') {
            return \Taxmod\WordPress\Draw\IconMarkup::lifted('<button type="button" class="button taxmod-square' . self::hook($attributes) . '" title="' . esc_attr($label) . '"'
                . ($form === '' ? '' : ' form="' . esc_attr($form) . '"') . self::action($action) . self::attributes($attributes) . '>' . self::untitledIcon($icon, $label) . '</button>');
        }

        return $url !== ''
            ? self::iconLink($icon, $label, $url, $attributes)
            : \Taxmod\WordPress\Draw\IconMarkup::lifted('<button type="submit" class="button taxmod-square' . self::hook($attributes) . '" title="' . esc_attr($label) . '"'
                . ($name === '' ? '' : ' name="' . esc_attr($name) . '" value="' . esc_attr($value) . '"')
                . ($form === '' ? '' : ' form="' . esc_attr($form) . '"')
                // A row's own button that sends the shared form to another address, e.g. naming its row (Fertigung 0.0.93).
                . ($formAction === '' ? '' : ' formaction="' . esc_url($formAction) . '"') . self::attributes($attributes) . '>' . self::untitledIcon($icon, $label) . '</button>');
    }

    /** D-1661: the event name a script button announces; `assets/live.js` locks it until the act is done. */
    private static function action(string $action): string
    {
        return $action === '' ? '' : ' data-taxmod-action="' . esc_attr($action) . '"';
    }

    /** @param array<string, string> $attributes `class` is the hook a script finds the button by, added to the building block's own classes */
    private static function hook(array $attributes): string
    {
        return ($attributes['class'] ?? '') === '' ? '' : ' ' . esc_attr($attributes['class']);
    }

    /** @param array<string, string> $attributes */
    private static function attributes(array $attributes): string
    {
        $html = '';
        unset($attributes['class']);

        foreach ($attributes as $key => $value) {
            $html .= ' ' . esc_attr($key) . ($value === '' ? '' : '="' . esc_attr($value) . '"');
        }

        return $html;
    }

    /**
     * A row or bar action that asks in a dialog before it is sent: the button opens the dialog, its fields go with the form
     * the dialog sits in (or with `$form`), and only its own confirm button submits. Every list draws its dialog actions here,
     * so they look the same everywhere ([D-1063](../../../docs/NewConcept/90-decision-log.md)). ⚠️ *His word, 2026-11-01:
     * «wir sollten generell dialog aktionen einführen damit die immer gleich aussehen».*
     *
     * @param string $switch the dialog's id, unique on the page
     * @param string $body   the dialog's fields, already escaped
     */
    public static function dialogAction(
        string $switch,
        string $opener,
        string $title,
        string $body,
        string $submitName,
        string $submitValue,
        string $submitLabel,
        string $form = '',
        string $icon = '',
        /** D-1539: wide for a dialog that lists things to choose from — {@see DialogMarkup::WIDE}. */
        bool $wide = false,
        /**
         * Set, the action is one to think twice about: this word («Zurück») is the primary button, first and holding the focus,
         * and closes like «Abbrechen»; the action itself is a plain button. ⚠️ *Prüftor 21.11., live check C1: two buttons both
         * said «Abbrechen», and the one that cancelled the order held the focus.*
         */
        string $back = '',
        /** Stefan 2026-11-30 20:11 «das ist auch kein Tooltip dabei bei den beiden Buttons»: what the action does, on its opener. */
        string $tooltip = '',
    ): string {
        $submit = '<button type="submit" class="button' . ($back === '' ? ' button-primary' : '') . '" name="' . esc_attr($submitName) . '" value="' . esc_attr($submitValue) . '"'
            . ($form === '' ? '' : ' form="' . esc_attr($form) . '"') . '>' . esc_html($submitLabel) . '</button>';

        if ($back !== '') {
            $submit = '<button type="button" class="button button-primary ' . self::DIALOG_BACK . '">' . esc_html($back) . '</button>' . $submit;
        }

        return DialogMarkup::of(
            $switch,
            $icon === '' ? esc_html($opener) : self::untitledIcon($icon, $opener),
            // Live-Check 79 (D-1614): a title on the icon inside would cover the opener's longer one.
            esc_html($title),
            '<span class="taxmod-dialog-body" style="display:block;padding:.75em 1em;white-space:normal;text-align:left">' . $body . '</span>',
            $submit,
            // D-1500: an opener drawn as its icon is an icon square like every other row action.
            $icon === '' ? 'button taxmod-dialog-open' : 'button taxmod-square taxmod-dialog-open',
            '',
            $back === '' ? __('Cancel', 'taxmod') : '',
            openerTitle: $tooltip !== '' ? $tooltip : ($icon === '' ? '' : $opener),
            wide: $wide,
        );
    }

    /**
     * A bulk dialog that sends nothing (his wish 2026-11-09 «platz für alle wählen»): its button writes the value chosen in the
     * dialog into the field `$field[…]` of every ticked row of the page and says how many — the rows are saved with their own
     * form. Its body holds the field `$from` the value is taken from. For {@see self::bulkBar()}'s `$asking`.
     *
     * @param string $body the dialog's fields, already escaped
     */
    public static function fillAction(string $switch, string $title, string $body, string $field, string $from, string $label): string
    {
        $fill = '<label class="button button-primary taxmod-dialog-ok" for="' . esc_attr($switch) . '" data-taxmod-fill="' . esc_attr($field) . '"'
            . ' data-taxmod-fill-from="' . esc_attr($from) . '"'
            /* translators: %d: number of rows the chosen value was written into */
            . ' data-taxmod-fill-done="' . esc_attr__('%d rows set — saved with the form.', 'taxmod') . '"'
            . ' data-taxmod-fill-none="' . esc_attr__('Nothing selected.', 'taxmod') . '">' . esc_html($label) . '</label>';

        return DialogMarkup::of(
            $switch,
            esc_html($title),
            esc_html($title),
            '<span class="taxmod-dialog-body" style="display:block;padding:.75em 1em;white-space:normal;text-align:left">' . $body . '</span>',
            $fill,
            'button taxmod-dialog-open',
            '',
            __('Cancel', 'taxmod')
        );
    }

    /**
     * One row: its checkbox joins the bulk form, the buttons stand on the right after the toggle, the details open below —
     * already open when the module's setting says so («Automatisch aufklappen», his wish of 2026-10-25). `$details` may be
     * {@see self::lazyDetails()}: then they are drawn when opened (D-1147).
     *
     * @param list<string> $cells HTML, escaped by the caller
     * @param list<string> $searched the texts the server's search looked at in this row ({@see ListView::searched()}), so the
     *                               head narrows by the same words (D-1462); empty: the cells as shown
     */
    public static function row(string $formId, string $value, array $cells, string $buttons, string $details, bool $expanded = false, array $searched = []): string
    {
        $html = '<tr' . ($searched === [] ? '' : ' data-taxmod-text="' . esc_attr(implode("\u{001F}", $searched)) . '"') . '><th scope="row" class="check-column"><input type="checkbox" name="selected[]" value="' . esc_attr($value)
            . '" form="' . esc_attr($formId) . '" aria-label="' . esc_attr__('Select', 'taxmod') . '"></th>';

        foreach ($cells as $cell) {
            $html .= '<td>' . $cell . '</td>';
        }

        // His word 2026-11-05: «die aufklapp logik soll es nicht mehr geben sondern man klickt auf das item und bekommt eine
        // teilview des listeneintrags» — a row without details has no toggle; its link opens the entry's own view.
        if ($details === '') {
            return $html . '<td style="text-align:right">' . $buttons . '</td></tr>';
        }

        return $html . '<td style="text-align:right">'
            . '<button type="button" class="button taxmod-square taxmod-list-toggle" aria-expanded="' . ($expanded ? 'true' : 'false') . '" title="' . esc_attr__('Details', 'taxmod') . '" aria-label="' . esc_attr__('Details', 'taxmod') . '" onclick="taxmodListShow(this)">'
            // ⚠️ *His words: 2026-10-25 «als richtigen Button aber ruhig mit diesen Pfeil nach unten», 2026-10-28 «Der Pfeil im Button
            // ist immer noch komisch. Kannst du nicht irgendwie ein Icon nehmen?» — so the button is the icon alone; it turns when open.*
            . \Taxmod\Core\Renderer\IconMarkup::dashicon('arrow-down-alt2') . '</button> ' . $buttons . '</td></tr>'
            . '<tr class="taxmod-list-details"' . ($expanded ? '' : ' hidden') . '><td colspan="' . (count($cells) + 2) . '">'
            . (trim($details) === '' ? '' : '<div class="taxmod-list-panel">' . $details . '</div>') . '</td></tr>';
    }

    /**
     * The attribute that makes a form, button or link ask first in the shared dialog (`assets/confirm-dialog.js`) — the one
     * way a Taxmod page asks before it acts; never `window.confirm` (D-804, D-1063, D-1186).
     */
    public static function confirm(string $message): string
    {
        // A module page that is not the modeller's own still gets the dialog's script and look (as the labels module's button does).
        if (! wp_script_is('taxmod-confirm')) {
            do_action(Plugin::STYLE_ACTION);
        }

        return ' data-taxmod-confirm="' . esc_attr($message) . '"';
    }

    /**
     * Asks before a bulk action, naming how many entries it reaches: a row that stands for several («;» between them)
     * counts each. ⚠️ *His report of 2026-10-25: «Diese Sammelaktion hat nicht nur die selektierten Einträge genommen,
     * sondern alle» — the page now says the number before anything happens.*
     */
    private static function confirmBulk(string $formId): string
    {
        $message = (string) wp_json_encode(__('Apply «%1$s» to %2$d entries?', 'taxmod'));
        $none = (string) wp_json_encode(__('Nothing selected.', 'taxmod'));

        // A dialog's own confirm button has a name and has already asked; only the bar's button asks here.
        return "if(this.dataset.taxmodOk||(event.submitter&&event.submitter.name)){delete this.dataset.taxmodOk;return true}var f=this,n=0;document.querySelectorAll('input[name=\"selected[]\"][form=\"" . esc_js($formId) . "\"]:checked').forEach(function(c){n+=c.value.split(';').length});"
            . "var s=this.querySelector('select');if(!s.value){return false}"
            // A dialog that only fills the ticked rows of a form ({@see self::fillAction()}) counts those rows itself.
            . "var o=s.options[s.selectedIndex];if(o.dataset.taxmodAsk&&(o.dataset.taxmodOwn||document.querySelector('[data-taxmod-fill][for=\"'+o.dataset.taxmodAsk+'\"]'))){var w=document.getElementById(o.dataset.taxmodAsk);w.checked=true;w.dispatchEvent(new Event('change',{bubbles:true}));return false}"
            . 'if(n===0){alert(' . $none . ');return false}'
            . "if(o.dataset.taxmodAsk){var w=document.getElementById(o.dataset.taxmodAsk);w.checked=true;w.dispatchEvent(new Event('change',{bubbles:true}));return false}"
            . 'taxmodConfirm(' . $message . ".replace('%1\$s',s.options[s.selectedIndex].text).replace('%2\$d',n),function(){f.dataset.taxmodOk=1;f.requestSubmit()});return false";
    }

    private static function toggleAll(bool $hidden): string
    {
        return "this.closest('.wrap').querySelectorAll('.taxmod-list-toggle').forEach(function(b){taxmodListShow(b," . ($hidden ? 'false' : 'true') . ')})';
    }

    /**
     * D-1147: the details read as a panel under their row, the open row stands out, and the stripes count a row with its
     * details as one. ⚠️ *His word, 2026-11-04: «meist sieht es nicht so gut aus».* *Measured: with a details row after every
     * row, WordPress' `nth-child(odd)` striped every visible row alike.*
     */
    private static function detailsStyle(): string
    {
        return '.taxmod-list.striped>tbody:has(>tr.taxmod-list-details)>tr{background:transparent}'
            . '.taxmod-list.striped>tbody:has(>tr.taxmod-list-details)>tr:nth-child(4n+1),.taxmod-list.striped>tbody:has(>tr.taxmod-list-details)>tr:nth-child(4n+2){background:#f6f7f7}'
            . '.taxmod-list>tbody>tr.taxmod-list-open>*,.taxmod-list>tbody>tr.taxmod-list-open+tr.taxmod-list-details>td{background:#f0f6fc}'
            . '.taxmod-list>tbody>tr.taxmod-list-open>th{box-shadow:inset 4px 0 0 #2271b1}'
            . '.taxmod-list>tbody>tr.taxmod-list-details>td{padding:0 12px 12px 12px;border-top:0}'
            // Live-Check 65 (780 px): below WordPress' phone break its list rules showed hidden rows — every closed details panel
            // («Lädt …») and the empty filter row. A hidden row stays hidden.
            . '.taxmod-list>thead>tr[hidden],.taxmod-list>tbody>tr[hidden]{display:none!important}'
            . '.taxmod-list-panel{background:#fff;border:1px solid #dcdcde;border-left:4px solid #2271b1;border-radius:4px;padding:12px 16px;box-shadow:0 1px 2px rgba(0,0,0,.05);overflow-x:auto}'
            . '.taxmod-list-panel>:first-child{margin-top:0}.taxmod-list-panel>:last-child{margin-bottom:0}'
            . '.taxmod-list-panel h3,.taxmod-list-panel h4{margin:.8em 0 .4em;font-size:13px;text-transform:uppercase;letter-spacing:.03em;color:#50575e}'
            . '.taxmod-list-lazy{display:flex;align-items:center;gap:6px;min-height:30px}.taxmod-list-lazy .spinner{float:none;margin:0}'
            . '.taxmod-list-lazy[data-state="done"]{display:block;min-height:0}'
            . '.taxmod-list-prompt>td{padding:28px 12px!important;text-align:center;color:#50575e;font-size:14px}.taxmod-list-prompt .dashicons{vertical-align:middle;color:#8c8f94}'
            . '.taxmod-list-prompt .button{margin-left:8px}'
            // D-1462: the bar is one row — nothing floats, nothing wraps; the search takes what is left, on the right.
            // Live-Check 7 (706 px): the choices shrank to 2 px and their selects lay over each other; now each select gives way down
            // to 5.5em and its box never below them, the search down to 9em.
            . '.tablenav.taxmod-list-bar{display:flex;flex-wrap:wrap;row-gap:6px;align-items:center;gap:6px;height:auto;margin:6px 0;padding:0}'
            . '.tablenav.taxmod-list-bar>*,.tablenav.taxmod-list-bar>.actions,.tablenav.taxmod-list-bar>.bulkactions,.tablenav.taxmod-list-bar>.tablenav-pages{float:none;margin:0;padding:0;display:flex;align-items:center;gap:4px;flex:none;overflow:visible}'
            . '.wp-core-ui .tablenav.taxmod-list-bar select{flex:none;width:auto;max-width:10em}.wp-core-ui .tablenav.taxmod-list-bar .bulkactions select{max-width:none}.wp-core-ui .tablenav.taxmod-list-bar .taxmod-list-head-group select{max-width:11.5em}.tablenav.taxmod-list-bar>.tablenav-pages{flex:1 1 4em;white-space:normal;line-height:1.2;min-width:4em;text-align:right;justify-content:flex-end}.taxmod-list-bar>br.clear{display:none}.tablenav.taxmod-list-bar .displaying-num{margin:0}.taxmod-list-bar .taxmod-list-fold .button{padding:0 4px}'
            . '.taxmod-list-bar>form[method="get"]{flex:4 1 5em;min-width:5em;justify-content:flex-end}.taxmod-list-bar .search-box{float:none;margin:0;display:flex;width:100%;max-width:18em;position:static}'
            . '.taxmod-list-bar>p.search-box{flex:4 1 5em;min-width:5em;max-width:none;justify-content:flex-end}.taxmod-list-bar>p.search-box input{max-width:18em}'
            . '.taxmod-list-bar .search-box input[type="search"]{width:100%;min-width:0;margin:0}'
            // Architecture gate 19.11.: a toolbar in the bar keeps the bar's line — no margin of its own; the search keeps 9em (Live-Check 7), its input never spills over its box.
            . '.taxmod-list-bar .taxmod-toolbar{margin:0;flex-wrap:nowrap}.taxmod-list-bar .taxmod-toolbar-group{flex-wrap:nowrap}.taxmod-list-bar>.tablenav-pages{color:#50575e}'
            // D-1227: the bar above every list, and the group rows.
            . '.taxmod-list-head{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin:6px 0}.taxmod-list-head-search{min-width:16em}'
            . '.taxmod-list-head-count:empty{display:none}.taxmod-list-head-count{color:#50575e}.taxmod-list-head-total{margin-left:auto;color:#50575e}'
            . '.taxmod-list-head-actions{display:flex;flex-wrap:wrap;align-items:center;gap:8px}.taxmod-list-head-actions>.actions{float:none;padding:0;margin:0;display:flex;align-items:center;gap:4px;overflow:visible}.taxmod-list-head-group select{vertical-align:middle}'
            . '.taxmod-filter-row-client input{width:100%;min-width:4em}'
            . '.taxmod-list>tbody>tr.taxmod-list-group>td{background:#f0f0f1;padding:4px 10px;border-top:1px solid #dcdcde}'
            . '.taxmod-list-group-toggle{background:none;border:0;padding:2px 0;cursor:pointer;display:inline-flex;align-items:center;gap:4px;font-size:13px}'
            . '.taxmod-list-group-toggle .dashicons{transition:transform .15s}.taxmod-list-group-toggle[aria-expanded="false"] .dashicons{transform:rotate(-90deg)}'
            . '.taxmod-list-group-count{color:#50575e}';
    }

    /**
     * Opening a row, once for the page: a row's details drawn on opening are fetched then, at most four at a time, and their
     * scripts run (D-1147). Rows the page opens on its own («Automatisch aufklappen») load as soon as the page stands.
     */
    private static function detailsScript(): string
    {
        $failed = (string) wp_json_encode(__('The details could not be loaded.', 'taxmod'));
        $retry  = (string) wp_json_encode(__('Try again', 'taxmod'));

        return '<script>window.taxmodListShow||(function(){var queue=[],running=0;'
            . 'function next(){if(running>=4||!queue.length){return}var el=queue.shift();running++;'
            . 'var body=new URLSearchParams({action:' . wp_json_encode(self::DETAILS_ACTION) . ',source:el.dataset.source,args:el.dataset.args,nonce:el.dataset.nonce});'
            . 'fetch(el.dataset.url,{method:"POST",credentials:"same-origin",body:body}).then(function(r){return r.json()}).then(function(j){'
            . 'if(!j||!j.success){throw new Error(j&&j.data&&j.data.message||"")}el.innerHTML=j.data.html;el.dataset.state="done";'
            . 'el.querySelectorAll("script").forEach(function(o){var n=document.createElement("script");n.textContent=o.textContent;o.replaceWith(n)});'
            . 'el.dispatchEvent(new CustomEvent("taxmod:details",{bubbles:true}))}).catch(function(e){el.dataset.state="failed";'
            . 'el.innerHTML="";var p=document.createElement("span");p.className="description";p.textContent=' . $failed . '+(e&&e.message?" ("+e.message+")":"");'
            . 'var b=document.createElement("button");b.type="button";b.className="button button-small";b.textContent=' . $retry . ';'
            . 'b.onclick=function(){delete el.dataset.state;load(el)};el.append(p," ",b)}).finally(function(){running--;next()})}'
            . 'function load(el){if(el.dataset.state){return}el.dataset.state="loading";queue.push(el);next()}'
            . 'window.taxmodListShow=function(b,show){var row=b.closest("tr"),d=row.nextElementSibling;if(!d||!d.classList.contains("taxmod-list-details")){return}'
            . 'if(show===undefined){show=d.hidden}d.hidden=!show;b.setAttribute("aria-expanded",String(show));row.classList.toggle("taxmod-list-open",show);'
            . 'if(show){d.querySelectorAll(".taxmod-list-lazy").forEach(load)}};'
            // A folded section (<details>, ListPage::record) loads what it holds on its first opening; load() marks it, so once only.
            . 'document.addEventListener("toggle",function(e){var t=e.target;if(t instanceof HTMLDetailsElement&&t.open){t.querySelectorAll(".taxmod-list-lazy").forEach(load)}},true);'
            . 'function start(){document.querySelectorAll(".taxmod-list-toggle[aria-expanded=true]").forEach(function(b){taxmodListShow(b,true)});'
            . 'document.querySelectorAll("details[open] .taxmod-list-lazy").forEach(load)}'
            . 'document.readyState==="loading"?document.addEventListener("DOMContentLoaded",start):setTimeout(start)})();</script>';
    }
}
