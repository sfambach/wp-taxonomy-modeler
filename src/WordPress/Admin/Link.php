<?php declare(strict_types=1);

namespace Taxmod\WordPress\Admin;

/**
 * The one link of every Taxmod page (D-1680): a reference is a link (L1); a target in the area the page belongs to opens in the
 * same tab (L2), a target in another area in that area's own named tab (L3, L4), a foreign site always in a new tab (L5). A
 * link leaving the tab carries ↗ with its tooltip (L5). The area is read from the target address, never named by the caller (L6).
 *
 * ```mermaid
 * flowchart LR
 *   U[target address] --> H{same host?}
 *   H -- no --> N[_blank ↗]
 *   H -- yes --> A{same area as this page?}
 *   A -- yes --> S[same tab]
 *   A -- no area --> N
 *   A -- no --> T[tab «taxmod-area» ↗]
 * ```
 *
 * @see docs/NewConcept/90-decision-log.md D-1680
 */
final class Link
{
    /** The tab a foreign site opens in: always a new one (L5). */
    private const FOREIGN = '_blank';

    /**
     * A link to `$url` with the escaped `$label` as its text. `$class` and `$title` go onto the `<a>` as they are given.
     * `$current` is the area of the page that draws it; left empty it is the area of the request being answered.
     */
    public static function to(string $url, string $label, string $class = '', string $title = '', string $current = ''): string
    {
        $target = self::target($url, $current === '' ? self::currentArea() : $current);
        $leaves = $target !== '';

        return '<a' . ($class === '' ? '' : ' class="' . esc_attr($class) . '"') . ' href="' . esc_url($url) . '"'
            . ($title === '' ? '' : ' title="' . esc_attr($title) . '"')
            . ($leaves ? ' target="' . esc_attr($target) . '" rel="noopener"' : '')
            . '>' . esc_html($label)
            . ($leaves ? ' ' . ListPage::icon('external', __('Opens in a new tab', 'taxmod')) : '')
            . '</a>';
    }

    /**
     * The `target` for `$url` seen from a page of `$current`: empty for the same tab, `_blank` for a foreign site, else the
     * name of the target's area, so a second jump there lands in the tab already open (L4).
     */
    public static function target(string $url, string $current): string
    {
        $host = (string) wp_parse_url($url, PHP_URL_HOST);

        if ($host !== '' && strcasecmp($host, (string) wp_parse_url(admin_url(), PHP_URL_HOST)) !== 0) {
            return self::FOREIGN;
        }

        if (str_starts_with($url, '#')) {
            return '';
        }

        $area = self::area($url);

        // An address of no Taxmod area (the site, a post editor) leaves Taxmod: a new tab, like a foreign site.
        return $area === '' ? self::FOREIGN : ($area === $current ? '' : $area);
    }

    /**
     * The area an admin address belongs to (L6): the module a module page names (`module=`), else the page itself (`page=`).
     * An address that names neither belongs to no area.
     */
    public static function area(string $url): string
    {
        parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $query);

        return self::areaOf((string) ($query['page'] ?? ''), (string) ($query['module'] ?? ''));
    }

    /** The area of the request being answered. */
    public static function currentArea(): string
    {
        // Reading only, to compare with a link's target; nothing is acted on.
        return self::areaOf(sanitize_key(wp_unslash((string) ($_GET['page'] ?? ''))), sanitize_key(wp_unslash((string) ($_GET['module'] ?? ''))));
    }

    private static function areaOf(string $page, string $module): string
    {
        return sanitize_key($module !== '' ? $module : $page);
    }
}
