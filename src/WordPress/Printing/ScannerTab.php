<?php declare(strict_types=1);

namespace Taxmod\WordPress\Printing;

use Taxmod\WordPress\Admin\Screen;
use Taxmod\Core\Printing\ScannedCode;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\NodesScreen;
use Taxmod\WordPress\Admin\SettingsScreen;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;
use Taxmod\WordPress\Persistence\WpdbRecordRepository;
use Taxmod\WordPress\Plugin;

/**
 * The «Scanner» tab of the Configuration (D-1206): a test page with one field. A barcode scanner types the label's code
 * and Enter; the page reads it back ({@see ScannedCode}) and shows the record it names, with the links the modules give
 * for that kind of code (filter {@see self::LINKS_FILTER}).
 *
 * ```mermaid
 * flowchart LR
 *   F["field, focused"] -->|code + Enter| G["GET tab=scanner&code=…"]
 *   G --> C[ScannedCode] --> R["record · node · fields"]
 *   R --> L["module links; the modeller link only where no module answers (D-1666)"]
 * ```
 *
 * A page of its own and not a form of settings: the tab gives `page` instead of `render`/`save`, so the Configuration
 * draws neither the settings form nor its «Save» button around it.
 *
 * @see docs/NewConcept/90-decision-log.md D-1206
 */
final class ScannerTab
{
    public const SLUG = 'scanner';

    /** The page under Logistik › Einstellungen (D-1211), announced through the logistics module's filter. */
    public const LOGISTICS_SLUG = 'taxmod-scanner';

    /**
     * Where a module adds its links for a scanned record: `(array<string, string> $links, string $kind, int $record)`,
     * label → URL; `$kind` is the code's letter as a module registered it ({@see LabelKinds}) or '' for a bare id.
     */
    public const LINKS_FILTER = 'taxmod_scan_links';

    public const FIELD = 'code';

    private const NONCE = '_taxmod_scan_nonce';

    private const ACTION = 'taxmod_scan';

    /** @param \Closure(): NodesScreen $screen */
    public static function boot(\Closure $screen): void
    {
        add_filter(Plugin::CONFIG_TABS_FILTER, static function (array $tabs) use ($screen): array {
            $tabs[self::SLUG] = [
                'title'   => __('Scanner', 'taxmod'),
                'version' => Plugin::VERSION,
                'page'    => static fn (): string => (new self($screen))->page(),
            ];

            return $tabs;
        }, 3);
        // D-1211, his word 2026-11-06: «solle in einstellung zweig des logistik menüs sein» — the same page under Logistik › Einstellungen.
        add_filter(PrintTab::LOGISTICS_FILTER, static function (array $pages) use ($screen): array {
            $pages[] = [
                'slug'   => self::LOGISTICS_SLUG,
                'label'  => __('Scanner', 'taxmod'),
                'area'   => 'settings',
                'render' => static fn (): string => \Taxmod\WordPress\Admin\Screen::list(__('Scanner', 'taxmod'), [['html' => (new self($screen))->page()]]),
            ];

            return $pages;
        });
    }

    /** @param \Closure(): NodesScreen $screen */
    public function __construct(private readonly \Closure $screen)
    {
    }

    public function page(): string
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::CONFIGURE)) {
            return '';
        }

        $typed = isset($_GET[self::FIELD]) ? (string) wp_unslash($_GET[self::FIELD]) : '';
        $asked = $typed !== '' && wp_verify_nonce(sanitize_text_field(wp_unslash((string) ($_GET[self::NONCE] ?? ''))), self::ACTION) !== false;

        return '<p class="description">' . esc_html__('Scan a label, or type its code, and press Enter. The scanner works as a keyboard; the field is ready for the next scan straight away.', 'taxmod') . '</p>'
            . '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" class="taxmod-scan-form">'
            . self::address()
            . '<input type="hidden" name="' . esc_attr(self::NONCE) . '" value="' . esc_attr(wp_create_nonce(self::ACTION)) . '">'
            . '<label class="screen-reader-text" for="taxmod-scan-code">' . esc_html__('Scanned code', 'taxmod') . '</label>'
            // Stefan 18.12. (S1): the camera reads any code here, the page then looks it up as after a hand scan.
            . \Taxmod\WordPress\Draw\ScanButton::around('<input type="text" id="taxmod-scan-code" name="' . esc_attr(self::FIELD) . '" value="" class="regular-text taxmod-scan-code" autocomplete="off" autofocus placeholder="' . esc_attr__('e.g. M-123', 'taxmod') . '">', 'taxmod-scan-code', \Taxmod\Core\Renderer\ScanCode::Text->value, true)
            . ListPage::button(__('Look up', 'taxmod'))
            . '</form>'
            . ($typed === '' ? '' : ($asked ? $this->result($typed) : '<div class="notice notice-error inline"><p>' . esc_html__('The link has expired. Scan again.', 'taxmod') . '</p></div>'));
    }

    /**
     * The page the form returns to: the one it stands on, the Configuration's tab or the page under Logistik (D-1211), so
     * the next scan lands where the field was.
     */
    private static function address(): string
    {
        $html = '';

        foreach (['page' => 'taxmod-settings', 'tab' => self::SLUG, 'module' => ''] as $key => $fallback) {
            $value = isset($_GET['page']) ? sanitize_text_field(wp_unslash((string) ($_GET[$key] ?? ''))) : $fallback;

            if ($value !== '') {
                $html .= '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr($value) . '">';
            }
        }

        return $html;
    }

    /** What the scan names; the raw keystrokes stay visible so a wrong keyboard layout on the scanner shows itself. */
    private function result(string $typed): string
    {
        $shown = sanitize_text_field($typed);
        $html  = Screen::title(__('Last scan', 'taxmod'))
            . '<p class="description">' . esc_html(sprintf(
                /* translators: 1: what the scanner typed, 2: number of characters */
                __('Received: «%1$s» (%2$d characters)', 'taxmod'),
                $shown,
                mb_strlen($typed)
            )) . '</p>';
        $kinds = LabelKinds::all();
        $code  = ScannedCode::read($typed, array_keys($kinds));

        // Scan-Engine (Stefan 2026-12-18): an EAN, a distributor's label or a part number is looked up in the scannable fields.
        if ($code === null || $code->gtin !== '') {
            $reading = ScanLookup::read($typed);
            $found   = $reading->namesARecord() ? [] : ScanLookup::records($reading);

            if (count($found) === 1) {
                return $html . $this->shown($found[0], null, implode(' · ', $reading->identifiers), $kinds, __('Scanned number', 'taxmod'));
            }

            if ($found !== []) {
                return $html . self::many($found);
            }
        }

        if ($code === null) {
            return $html . '<div class="notice notice-error inline"><p>' . esc_html(self::notACode($kinds)) . '</p></div>';
        }

        // D-1703: a manufacturer's EAN names no record; it is said so instead of being looked up as an id.
        if ($code->gtin !== '') {
            return $html . '<div class="notice notice-info inline"><p>' . esc_html(sprintf(
                /* translators: %s: the EAN as scanned */
                __('%s is a manufacturer\'s EAN, not a Taxmod code. Taxmod codes carry a letter (M-123); a bare record id is taken too.', 'taxmod'),
                $code->gtin
            )) . '</p></div>';
        }

        if ((new WpdbRecordRepository())->find($code->record) === null) {
            return $html . '<div class="notice notice-error inline"><p>' . esc_html(sprintf(
                /* translators: 1: code, 2: record id */
                __('%1$s: there is no record %2$d.', 'taxmod'),
                $code->code(),
                $code->record
            )) . '</p></div>';
        }

        return $html . $this->shown($code->record, $code->kind, $code->code(), $kinds);
    }

    /**
     * Several records hold the scanned number (the same EAN at two materials): each is offered, none chosen.
     *
     * @param list<int> $found
     */
    private static function many(array $found): string
    {
        $records = (new WpdbRecordRepository())->byIds($found);
        $items   = '';

        foreach ($found as $id) {
            $items .= '<li><a href="' . esc_url(ScanLookup::home($id)) . '">' . esc_html(isset($records[$id]) ? self::pathOf($records[$id]->nodeId) . ' · ' . sprintf(/* translators: %d: record id */ __('record %d', 'taxmod'), $id) : '#' . $id) . '</a></li>';
        }

        return '<div class="notice notice-warning inline"><p>' . esc_html__('Several records hold this code:', 'taxmod') . '</p><ul>' . $items . '</ul></div>';
    }

    /**
     * The record a scan names, with the links the modules give.
     *
     * @param array<string, string> $kinds
     */
    private function shown(int $id, ?string $kind, string $codeText, array $kinds, string $what = ''): string
    {
        $record = (new WpdbRecordRepository())->find($id);

        if ($record === null) {
            return '';
        }

        $links = [__('Open in the modeller', 'taxmod') => add_query_arg(['page' => 'taxmod', 'taxmod_open_record' => (string) $id], admin_url('admin.php'))];
        $given = apply_filters(self::LINKS_FILTER, [], $kind ?? '', $id);

        foreach (is_array($given) ? $given : [] as $label => $url) {
            if (is_string($label) && is_string($url) && $url !== '') {
                $links[$label] = $url;
            }
        }

        // D-1666, Design-Crawl 09.12.: a module that keeps the record opens it; the modeller only where none does.
        $home = apply_filters(\Taxmod\WordPress\Admin\NodesScreen::RECORD_HOME_FILTER, null, $id, $record->nodeId, $record->nodeId);

        if (count($links) > 1 || is_string($home) && $home !== '') {
            unset($links[__('Open in the modeller', 'taxmod')]);
        }

        if (is_string($home) && $home !== '' && ! in_array($home, $links, true)) {
            $links = [__('Open', 'taxmod') => $home] + $links;
        }

        $buttons = '';

        foreach (array_reverse($links, true) as $label => $url) {
            $buttons .= ListPage::button($label, $url, $buttons === '') . ' ';
        }

        try {
            $body = ($this->screen)()->recordForReaders($id, 0, SettingsScreen::neutralLocale());
        } catch (\InvalidArgumentException $e) {
            $body = '<p class="description">' . esc_html($e->getMessage()) . '</p>';
        }

        return '<table class="taxmod-config taxmod-scan-result"><tbody>'
            . '<tr><th scope="row">' . esc_html__('Code', 'taxmod') . '</th><td>' . esc_html($codeText) . '</td><td>' . esc_html($what !== '' ? $what : ($kind === null ? __('Record id', 'taxmod') : ($kinds[$kind] ?? $kind))) . '</td></tr>'
            . '<tr><th scope="row">' . esc_html__('Node', 'taxmod') . '</th><td>' . esc_html(self::pathOf($record->nodeId)) . '</td><td>' . esc_html(sprintf(/* translators: %d: record id */ __('record %d', 'taxmod'), $id)) . '</td></tr>'
            . '</tbody></table>'
            . '<p class="taxmod-scan-actions">' . trim($buttons) . '</p>'
            . $body;
    }

    /** @param array<string, string> $kinds */
    private static function notACode(array $kinds): string
    {
        $named = [];

        foreach ($kinds as $letter => $word) {
            $named[] = $letter . '-123 (' . $word . ')';
        }

        return $named === []
            ? __('This is not a Taxmod code. No module has registered a kind of label code; a bare record id is taken.', 'taxmod')
            : sprintf(
                /* translators: %s: the registered codes, e.g. «M-123 (Material), K-123 (Box)» */
                __('This is not a Taxmod code. Labels carry %s; a bare record id is taken too.', 'taxmod'),
                implode(', ', $named)
            );
    }

    /** The node's names from below the root down to it, in one read. */
    private static function pathOf(int $node): string
    {
        $nodes = new WpdbNodeRepository();
        $own   = $nodes->find($node);

        if ($own === null) {
            return '#' . $node;
        }

        $ids   = array_map(intval(...), explode('.', $own->path));
        $found = $nodes->byIds($ids);
        $names = [];

        foreach (array_slice($ids, 1) as $id) {
            $names[] = isset($found[$id]) ? $found[$id]->name : '#' . $id;
        }

        return implode(' › ', $names === [] ? [$own->name] : $names);
    }
}
