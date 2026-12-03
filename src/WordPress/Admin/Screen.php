<?php declare(strict_types=1);

namespace Taxmod\WordPress\Admin;

use Taxmod\WordPress\Plugin;

/**
 * The four kinds of Taxmod admin page (D-1665): overview, list, record, settings. A module brings the content; the order
 * of the parts is fixed here, so every page reads the same from top to bottom.
 *
 * ```mermaid
 * flowchart TB
 *   F[frame: heading · messages] --> U[overview: tiles]
 *   F --> L[list: bar at the top? · per list: head «What (n)» · bar · table]
 *   F --> S[record: head ← Kind – Name · status · bar · details · sections]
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
     * A list page: the bar at the top (a process from {@see StatusBar::process()} or views from {@see StatusBar::views()}), then each
     * list with its head «What (n)» (D-1526), its one bar ({@see Bar::bulk()} or {@see Bar::list()}) and its table ({@see Table::list()}).
     *
     * @param list<array{kinds: string, count: int, bar: string, table: string, hint?: string, notice?: string}> $lists `bar`, `table` and
     *        `notice` (a message above the head) escaped HTML
     */
    public static function list(string $screen, array $lists, string $statusBar = '', string $version = Plugin::VERSION, string $plugin = 'Taxonomy Modeller', string $hint = ''): string
    {
        $sections = [];

        foreach ($lists as $list) {
            $sections[] = ['html' => ($list['notice'] ?? '') . ListPage::listHead($list['kinds'], $list['count'], $list['hint'] ?? '') . $list['bar'] . $list['table']];
        }

        return ListPage::page($screen, [], $sections, $version, $plugin, $hint, $statusBar);
    }

    /**
     * A record page: the head «← Kind – Name» (D-1526), the record's status ({@see StatusBar::status()}), its bar
     * ({@see Bar::buttons()}: ← back, 💾, the acts, forward →; D-1308, D-1376), its details, then its sections.
     *
     * @param array{kind: string, name: string, back: string, backLabel?: string, hint?: string, status?: string, bar?: string, details: string,
     *              sections?: list<array{title: string, html: string, open?: bool}>} $record HTML parts escaped, `title` plain text
     */
    public static function record(string $screen, array $record, string $version = Plugin::VERSION, string $plugin = 'Taxonomy Modeller'): string
    {
        $html = ListPage::recordHead($record['kind'], $record['name'], $record['back'], $record['backLabel'] ?? '', $record['hint'] ?? '')
            . self::block('', $record['status'] ?? '', $record['bar'] ?? '', $record['details'], $record['sections'] ?? []);

        return ListPage::page($screen, [], [['html' => $html]], $version, $plugin);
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
