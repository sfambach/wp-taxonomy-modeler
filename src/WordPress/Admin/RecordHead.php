<?php declare(strict_types=1);

namespace Taxmod\WordPress\Admin;

/**
 * The head of every record page (Stefan 2026-12-18: «dass die Detailansicht jeweils einen Kopf bekommt, so wie es beim Material
 * der Fall ist»): number and path, the description, the chips and key facts on the left; every picture directly right of them,
 * the title picture first, each shown whole (his word 2026-12-12). A module only fills the parts; the look is drawn here once.
 *
 * ```mermaid
 * flowchart LR
 *   T["Text: Nr. · Pfad · Beschreibung · Fakten · Chips"] --> B["Bilder: Titelbild zuerst, eine Reihe"]
 * ```
 */
final class RecordHead
{
    /** How many pictures a head draws at most; the page shows of them as many as fit in one row. */
    public const PICTURES = 12;

    /**
     * @param array{line?: string, text?: string, facts?: list<array{0: string, 1: string}>, chips?: string, pictures?: list<int>, picturesOf?: list<int>} $head
     *        `line` (number · path) and `chips` escaped HTML, `text` plain, facts: label plain and value escaped HTML,
     *        pictures attachment ids, the title picture first ({@see \Taxmod\Core\Model\TitlePicture::all()}); or `picturesOf`,
     *        the records whose pictures to show in that order — an object without pictures of its own names what it refers to
     *        (Stefan 2026-12-18), read through {@see \Taxmod\WordPress\ModelDoor::picturesOf()}
     */
    public static function render(array $head): string
    {
        if (($head['pictures'] ?? []) === [] && ($head['picturesOf'] ?? []) !== []) {
            $head['pictures'] = \Taxmod\WordPress\ModelDoor::shared()->picturesOf($head['picturesOf']);
        }

        $facts = array_map(static fn (array $fact): string => '<span class="taxmod-record-head-fact">' . esc_html($fact[0]) . ': <strong>' . $fact[1] . '</strong></span>', $head['facts'] ?? []);
        $text  = (($head['line'] ?? '') === '' ? '' : '<p class="taxmod-record-head-line">' . $head['line'] . '</p>')
            . (($head['text'] ?? '') === '' ? '' : '<p class="taxmod-record-head-about">' . esc_html($head['text']) . '</p>')
            . ($facts === [] ? '' : '<p class="taxmod-record-head-facts">' . implode(' · ', $facts) . '</p>')
            . (($head['chips'] ?? '') === '' ? '' : '<div class="taxmod-record-head-chips">' . $head['chips'] . '</div>');
        $pictures = self::pictures($head['pictures'] ?? []);

        if ($text === '' && $pictures === '') {
            return '';
        }

        return '<div class="taxmod-record-head"><div class="taxmod-record-head-text">' . $text . '</div>' . $pictures . '</div>';
    }

    /**
     * Asked for a small square, WordPress answers with its size «thumbnail», which it cuts square itself — so the head takes
     * «medium», the whole picture. A click opens the picture itself; no picture, no box.
     *
     * @param list<int> $media
     */
    private static function pictures(array $media): string
    {
        $out = '';

        foreach (array_slice(array_values(array_unique(array_filter($media, static fn (int $id): bool => $id > 0))), 0, self::PICTURES) as $id) {
            $image = (string) wp_get_attachment_image($id, 'medium', false, ['class' => 'taxmod-record-head-image', 'loading' => 'lazy', 'decoding' => 'async']);
            $url   = (string) wp_get_attachment_url($id);

            if ($image === '' || $url === '') {
                continue;
            }

            // Which tab the picture opens in is the one link rule's answer (D-1680): a file is no page of Taxmod, so a new one.
            $tab   = Link::target($url, Link::currentArea());
            $attrs = ['href' => esc_url($url), 'title' => $tab === '' ? __('View image large', 'taxmod') : __('View image large (opens in a new tab)', 'taxmod')]
                + ($tab === '' ? [] : ['target' => $tab, 'rel' => 'noopener']);
            $out  .= '<a' . implode('', array_map(static fn (string $name, string $value): string => ' ' . $name . '="' . esc_attr($value) . '"', array_keys($attrs), $attrs)) . '>' . $image . '</a>';
        }

        return $out === '' ? '' : '<div class="taxmod-record-head-images">' . $out . '</div>';
    }
}
