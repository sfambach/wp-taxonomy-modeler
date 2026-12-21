<?php declare(strict_types=1);

namespace Taxmod\WordPress\Admin;

/**
 * The split layout (Stefan 21.12., «Split Layout … für mehrere Splits, nicht nur für 2»): areas side by side — the model editor's
 * tree | node, the logistics frame's menu | page, or three and more —, drawn as one CSS grid instead of a layout table. Below the
 * narrow width every area takes the whole row, one under the other.
 *
 * ```mermaid
 * flowchart LR
 *   P[panes: html · width · class] --> G["div.taxmod-split (grid, --taxmod-split-columns)"] --> A1[area 1] & A2[area 2] & An[area n]
 * ```
 */
final class Split
{
    /** The width of an area that takes what the others leave. */
    public const REST = 'minmax(0,1fr)';

    /**
     * @param list<array{html: string, width?: string, class?: string, id?: string}> $panes each area: its escaped HTML, its CSS width
     *        (`31%`, `300px`, `2fr`; default {@see self::REST}), a look the stylesheet names, an anchor
     * @param string $class a look of the whole layout the stylesheet names
     */
    public static function layout(array $panes, string $class = ''): string
    {
        $columns = [];
        $areas   = '';

        foreach ($panes as $pane) {
            $width     = (string) ($pane['width'] ?? self::REST);
            $columns[] = preg_match('/^(minmax\(0,\s*\d+(\.\d+)?fr\)|\d+(\.\d+)?(%|px|em|rem|fr))$/', $width) === 1 ? $width : self::REST;
            $areas    .= '<div class="taxmod-split-pane' . (($pane['class'] ?? '') === '' ? '' : ' ' . esc_attr((string) $pane['class'])) . '"'
                . (($pane['id'] ?? '') === '' ? '' : ' id="' . esc_attr((string) $pane['id']) . '"') . '>' . $pane['html'] . '</div>';
        }

        return '<div class="taxmod-split' . ($class === '' ? '' : ' ' . esc_attr($class)) . '" style="--taxmod-split-columns:' . esc_attr(implode(' ', $columns)) . '">'
            . $areas . '</div>';
    }
}
