<?php declare(strict_types=1);

namespace Taxmod\WordPress\Admin;

use Taxmod\WordPress\Plugin;

/**
 * The four kinds of Taxmod admin page (D-1665): overview, list, record, settings. A module brings the content; the order
 * of the parts is fixed here, so every page reads the same from top to bottom.
 *
 * ```mermaid
 * flowchart TB
 *   F["first card: head Modul › Seite · log line · version"] --> U[overview: tiles]
 *   F --> L[list: bar at the top? · per list: head «What (n)» · bar · table]
 *   F --> S[record: summary · status · bar ← Zurück · tiles · tabs · details · section cards]
 *   F --> E[settings: views · bar 💾 · form]
 * ```
 *
 * @see docs/gestaltung-und-architektur.md
 */
final class Screen
{
    /**
     * An overview: tiles into the parts below it (D-1128, D-1196).
     *
     * @param list<\Taxmod\Core\Tile\Tile> $tiles
     */
    public static function overview(string $screen, array $tiles, string $version = Plugin::VERSION, string $plugin = 'Taxonomy Modeller', string $hint = ''): string
    {
        return ListPage::page($screen, $tiles, [], $version, $plugin, $hint);
    }

    /**
     * A list page: the bar at the top (a process from {@see StatusBar::process()} or views from {@see StatusBar::views()}), the tiles
     * if any, then each list with its head «What (n)» (D-1526), its one bar ({@see Bar::bulk()} or {@see Bar::list()}) and its table
     * ({@see Table::list()}).
     *
     * Stefan 21.12. («gleiche Darstellung = gleicher Baustein»): every module page is one of the page kinds, so a list page also
     * carries what stands beside its lists — a form, a notice, a plain table — as a card of its own: an entry without `kinds` is
     * such a section (`title` plain text, optional; `html` escaped). A list whose page heading already names it and its count
     * (a stage of the Warenausgang, Stefan 20.11.) leaves its own head out with `head` false.
     *
     * @param list<array{kinds: string, count: int, bar: string, table: string, hint?: string, notice?: string, head?: bool}|array{title?: string, html: string}> $lists
     *        `bar`, `table`, `notice` (a message above the head) and `html` escaped HTML
     * @param list<\Taxmod\Core\Tile\Tile> $tiles below the bar at the top (D-1194)
     * @param string $attributes escaped attributes on the page's frame (the model page's data-* words)
     */
    public static function list(string $screen, array $lists, string $statusBar = '', string $version = Plugin::VERSION, string $plugin = 'Taxonomy Modeller', string $hint = '', array $tiles = [], string $attributes = ''): string
    {
        $sections = [];

        foreach ($lists as $list) {
            if (! array_key_exists('kinds', $list)) {
                $sections[] = ['title' => (string) ($list['title'] ?? ''), 'html' => (string) $list['html']];
                continue;
            }

            $head       = ($list['head'] ?? true) ? ListPage::listHead($list['kinds'], $list['count'], $list['hint'] ?? '') : '';
            $sections[] = ['html' => ($list['notice'] ?? '') . $head . $list['bar'] . $list['table']];
        }

        return ListPage::page($screen, $tiles, $sections, $version, $plugin, $hint, $statusBar, $attributes);
    }

    /**
     * The title of a part inside a card — «Tested – put away», «Place types», «History» (Stefan 21.12., «gleiche Darstellung =
     * gleicher Baustein»): one heading for every part a page draws below its head, instead of each module's own `<h2>` (G24).
     * `$class` adds a look the stylesheet already names (`taxmod-tiles-heading`, `taxmod-flush-top`, …); `$id` an anchor; `$after`
     * escaped HTML behind the words inside the heading (a mark such as «overdue»).
     */
    public static function title(string $title, string $class = '', string $id = '', string $after = ''): string
    {
        return '<h2' . ($id === '' ? '' : ' id="' . esc_attr($id) . '"') . ($class === '' ? '' : ' class="' . esc_attr($class) . '"') . '>' . esc_html($title) . $after . '</h2>';
    }

    /**
     * A record page (D-1675 (2), D-1676, D-1677): the head «Modul › Kind – Name» with the log line, then in the first card the
     * record's status ({@see StatusBar::status()}, on top: Konzept 15.11.), its summary (picture, number, path, description, chips), the bar
     * («← Zurück» always first, D-1671, then the module's buttons, {@see Bar::buttons()}), the key-figure tiles, the view tabs
     * ({@see self::recordViews()}) and the details below them. Each section follows as a card of its own — a list in a record
     * reads like every list (D-1675 (4)); a section not open is folded.
     *
     * ```mermaid
     * flowchart TB
     *   H[head: Modul › Kind – Name · log · version] --> P[status] --> K[record head: data · pictures] --> S[summary] --> B["bar: ← Zurück · buttons"] --> T[tiles] --> V[tabs + details]
     *   V --> C[section cards]
     * ```
     *
     * `head` draws the record's head ({@see NodesScreen::recordHead()}): `record` its id, `pictures` the records whose pictures stand in
     * when it has none, `facts` label (plain) and value (escaped HTML) the module computes, `line` (escaped HTML) in place of «No. · path»,
     * `text` (escaped HTML) below the facts. `summary` stays for what is no head (a form, a hidden field).
     *
     * @param array{kind: string, name: string, back: string, backLabel?: string, hint?: string, summary?: string, status?: string,
     *              head?: array{record?: int, pictures?: list<int>, facts?: list<array{0: string, 1: string}>, line?: string, text?: string},
     *              bar?: string, tiles?: list<\Taxmod\Core\Tile\Tile>, views?: string, details: string,
     *              sections?: list<array{title: string, html: string, open?: bool}>} $record HTML parts escaped, `title` plain text
     */
    public static function record(string $screen, array $record, string $version = Plugin::VERSION, string $plugin = 'Taxonomy Modeller'): string
    {
        $name  = $record['name'] === '' ? $record['kind'] : $record['kind'] . ' – ' . $record['name'];
        // D-1377: the way back carries `taxmod-back`, as ListPage::back() does, so a module's check finds it on every record page.
        $back  = $record['back'] === '' ? '' : ListPage::button(($record['backLabel'] ?? '') === '' ? __('Back', 'taxmod') : (string) $record['backLabel'], $record['back'], attributes: ['class' => 'taxmod-back'], icon: 'arrow-left-alt2');
        $bar   = $back . ($record['bar'] ?? '');
        $tiles = $record['tiles'] ?? [];
        $views = $record['views'] ?? '';

        // Konzept 15.11. (D-1186): process steps on top, above the record's head data.
        // Stefan 2026-12-18: every record page opens with its head — the record's main data left, its pictures right.
        $head = isset($record['head']) ? (string) apply_filters(Plugin::RECORD_HEAD_FILTER, '', (int) ($record['head']['record'] ?? 0), $record['head']) : '';
        $top  = ($record['status'] ?? '') . $head . ($record['summary'] ?? '')
            . ($bar === '' ? '' : '<div class="taxmod-record-bar">' . $bar . '</div>')
            . ($tiles === [] ? '' : Tiles::grid($tiles))
            . ($views === '' ? '<div class="taxmod-record-details">' . $record['details'] . '</div>'
                : '<div class="taxmod-record-tabbed">' . $views . '<div class="taxmod-record-panel">' . $record['details'] . '</div></div>');

        $sections = [];

        foreach ($record['sections'] ?? [] as $section) {
            $sections[] = ['html' => ($section['open'] ?? true)
                ? '<h2>' . esc_html($section['title']) . '</h2>' . $section['html']
                : '<details class="taxmod-record-section"><summary>' . esc_html($section['title']) . '</summary>' . $section['html'] . '</details>'];
        }

        return ListPage::page($name, [], $sections, $version, $plugin, $record['hint'] ?? '', '', '', $top);
    }

    /**
     * The view tabs of a record (D-1674 (3), D-1675 (3) T1): index cards, the open one joined to the content below with a blue
     * line on top. Each tab is a link, so every view has its own address.
     *
     * @param list<array{0: string, 1: string}> $tabs slug, label
     * @param callable(string): string $url the address of a tab
     */
    public static function recordViews(array $tabs, string $active, callable $url): string
    {
        $html = '<nav class="taxmod-record-views" aria-label="' . esc_attr__('Views', 'taxmod') . '">';

        foreach ($tabs as $tab) {
            $html .= '<a class="taxmod-record-view' . ($tab[0] === $active ? ' is-active" aria-current="page' : '') . '" href="' . esc_url($url($tab[0])) . '">' . esc_html($tab[1]) . '</a>';
        }

        return $html . '</nav>';
    }

    /**
     * A settings page: its views (tabs, {@see StatusBar::views()}), the bar with 💾 first (D-1308), the form below.
     */
    public static function settings(string $screen, string $views, string $bar, string $form, string $version = Plugin::VERSION, string $plugin = 'Taxonomy Modeller', string $hint = ''): string
    {
        return ListPage::page($screen, [], [['html' => $bar . $form]], $version, $plugin, $hint, $views);
    }

    /**
     * The body of a record (D-1376): status, bar, details, then the sections — those of the current status open, earlier ones
     * folded. One place for {@see self::record()} and {@see ListPage::record()}.
     *
     * @internal
     * @param list<array{title: string, html: string, open?: bool}> $sections `title` plain text, `html` escaped
     */
    public static function block(string $title, string $status, string $bar, string $details, array $sections): string
    {
        $html = '<div class="taxmod-record-page">'
            // An empty title leaves the heading out: a page with ListPage::recordHead names its record once (D-1526).
            . ($title === '' ? '' : '<h2 class="taxmod-record-page-title">' . esc_html($title) . '</h2>')
            . $status . $bar . $details;

        foreach ($sections as $section) {
            $html .= ($section['open'] ?? true)
                ? '<section class="taxmod-record-section"><h3>' . esc_html($section['title']) . '</h3>' . $section['html'] . '</section>'
                : '<details class="taxmod-record-section"><summary>' . esc_html($section['title']) . '</summary>' . $section['html'] . '</details>';
        }

        return $html . '</div>';
    }
}
