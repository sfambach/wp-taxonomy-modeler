<?php declare(strict_types=1);

namespace Taxmod\WordPress\Admin;

use Taxmod\Core\Renderer\SummaryRenderer;

/**
 * The modeller's record choice for a module that draws its own form: greyed field, tree icon, dialog with the tree on the left,
 * the node's records on the right and «New here …» below them (D-1182).
 *
 * @see docs/NewConcept/90-decision-log.md D-1182
 */
final class RecordPick
{
    /** Stefan 30.12.: {@see self::browseButton()} takes a quantity, shown in the dialog's foot and sent with the chosen stock. */
    public const BROWSE_QUANTITY = true;

    private static bool $wordsDrawn = false;

    /**
     * @param list<array{depth: int, name: string, records: array<int, string>, node?: int}> $tree Pre-order rows under the root, each with its own records.
     * @param string $label The field's name («Revision») for the dialog's title and the search's label; '' keeps the tree's root —
     *                      a tree grouped by project named the dialog after its first project (Gesamttest 2.0, 26.12.).
     */
    public static function field(string $name, array $tree, ?int $chosen, string $formId = '', bool $mayBeNothing = true, string $label = ''): string
    {
        $newWord    = __('New here …', 'taxmod');
        $createWord = __('Create «%s»', 'taxmod');

        foreach ($tree as $i => $row) {
            if ((int) ($row['node'] ?? 0) > 0) {
                $tree[$i]['newWord']    = $newWord;
                $tree[$i]['createWord'] = $createWord;
            }
        }

        return (new \Taxmod\WordPress\Draw\EdgeDrawer())->draw(SummaryRenderer::pick($name, $formId, array_values($tree), $chosen, [
            'ok'     => __('OK', 'taxmod'),
            'cancel' => __('Cancel', 'taxmod'),
            'tree'   => __('Show the tree', 'taxmod'),
            'clear'  => __('Remove this choice', 'taxmod'),
            'search' => __('Search', 'taxmod'),
            'label'  => $label,
        ], $mayBeNothing)) . self::words();
    }

    /**
     * The search field with its tree button for a module's records that the module finds itself (D-958, D-1011) — the one chooser
     * for them; a module draws no copy of its own (D-1488). Hits, nodes and branch come from the endpoints on the module's
     * `#taxmod-words`.
     *
     * @param array<string, string> $words search, tree, clear — a module's own words; missing ones are the modeller's
     * @param string                $opens the id of a dialog switch the chosen word opens; '' for a plain word
     * @param list<string>          $chips D-1590 (3): criteria the search and the tree open with, each removable
     * @param array<string, string> $browse D-1619: this use's options for the one tree dialog (search, branch, ok, choose, title)
     */
    public static function remote(string $name, ?int $chosen, string $word, array $words = [], bool $wrap = false, string $opens = '', string $formId = '', array $chips = [], array $browse = []): string
    {
        $words += [
            'search' => __('Search', 'taxmod'),
            'tree'   => __('Show the tree', 'taxmod'),
            'clear'  => __('Remove this choice', 'taxmod'),
        ];

        return (new \Taxmod\WordPress\Draw\EdgeDrawer())->draw(\Taxmod\Core\Description\RecordPicker::bySearch($name, $formId, $chosen, $word, null, $words, $wrap, $opens, 0, $chips, $browse));
    }

    /**
     * D-1619: a button with words that opens the one tree dialog straight away — for a use that chooses only there, such as
     * «Aus Bestand wählen». What is chosen reaches the use as the events `taxmod-record-stock` and `taxmod-browse-ok` on its root.
     *
     * @param list<string>          $chips  the criteria the dialog opens with, each removable
     * @param array<string, string> $browse search, branch, ok, choose, title — as {@see self::remote()}; term: the search word it opens with;
     *                                      quantity, quantity-word, unit: a use that books a quantity shows it prefilled beside its button
     *                                      and gets it with the stock as `detail.quantity` ({@see self::BROWSE_QUANTITY})
     */
    public static function browseButton(string $label, array $chips = [], array $browse = [], string $tooltip = ''): string
    {
        $data = '';

        foreach (array_intersect_key($browse, array_flip(['search', 'branch', 'ok', 'choose', 'title', 'term', 'quantity', 'quantity-word', 'unit'])) as $key => $value) {
            $data .= ' data-' . ($key === 'search' || $key === 'branch' ? 'record-' . $key : 'browse-' . $key) . '="' . esc_attr($value) . '"';
        }

        return '<span class="taxmod-record-pick taxmod-record-browse-only"' . ($chips === [] ? '' : ' data-chips="' . esc_attr((string) wp_json_encode(array_values($chips), JSON_UNESCAPED_UNICODE)) . '"') . $data . '>'
            . ListPage::button($label, attributes: ['type' => 'button', 'class' => 'taxmod-record-browse'] + ($tooltip === '' ? [] : ['title' => $tooltip]), icon: 'networking')
            . '</span>' . self::words();
    }

    /**
     * The modeller's script and stylesheet, and where the script creates a record from the dialog — once per page. Every module
     * form that can draw a record dialog draws this carrier (D-1271): without it «Create» in the dialog did nothing at all.
     */
    public static function words(): string
    {
        if (self::$wordsDrawn) {
            return '';
        }

        self::$wordsDrawn = true;

        $base = WP_PLUGIN_DIR . '/' . basename(dirname(__DIR__, 3)) . '/x.php';
        wp_enqueue_style('taxmod-admin', plugins_url('assets/admin.css', $base), ['dashicons', 'buttons'], \Taxmod\WordPress\Plugin::VERSION);
        wp_enqueue_script('taxmod-admin', plugins_url('assets/admin.js', $base), [], \Taxmod\WordPress\Plugin::VERSION, true);

        // *Kein zweites `#taxmod-words`: ein Modul hat oft schon eines für seine eigene Suche; das Skript nimmt diesen Träger nur, wo keines steht.*
        // D-1587: ein Feld ab 500 Sätzen sucht über die Adressen hier — ohne sie blieb «Material zuordnen» im Verkauf stumm (Stefan 30.11.).
        return '<span hidden class="taxmod-pick-words"' . NodesScreen::wordAttributes() . '></span>';
    }
}
