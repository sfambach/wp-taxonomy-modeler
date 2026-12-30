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

    /** The area of the modeller's own pages. */
    public const MODELLER = 'taxmod';

    /**
     * Filter through which each module names the area of its pages (L6): `page or module slug => area`. The area is the module,
     * never one of its pages, so a jump between two pages of one module stays in the tab (L2). A slug no module names is an
     * area of its own.
     */
    public const AREAS = 'taxmod_link_areas';

    /**
     * Filter through which a module answers the area of one address itself, when one page holds several areas (a tab of a page
     * in another menu area): `(string $area, string $page, string $tab, string $module)`. Empty leaves it to {@see self::AREAS}.
     */
    public const AREA = 'taxmod_link_area';

    /** The modeller's own pages: one area. */
    private const MODELLER_PAGES = ['taxmod', 'taxmod-settings', 'taxmod-cleanup', 'taxmod-backup', ChangesScreen::PAGE, \Taxmod\WordPress\Printing\PrintJobsScreen::PAGE, \Taxmod\WordPress\Plugin::INBOX_PAGE];

    /**
     * Grundlast 29.12. (Earth, live data): a material page draws hundreds of links (traceability, lots), each asking both filters,
     * sanitising and parsing the admin address anew — 25–29 ms of the page on Earth, many times that live. The answers are kept
     * per request, as long as the filters hold the same callbacks.
     *
     * @var array<string, string> `page|module|tab` ⇒ area
     */
    private static array $areas = [];

    private static string $areasFor = '';

    private static ?string $adminHost = null;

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
     * {@see self::to()} as an icon square: the word is its tooltip (D-1661), and a link leaving the tab says so in it (L5).
     *
     * @param array<string, string> $data `data-*` attributes (name without the prefix), values unescaped
     */
    public static function icon(string $url, string $icon, string $label, string $class = '', array $data = [], string $current = ''): string
    {
        $target     = $url === '' ? '' : self::target($url, $current === '' ? self::currentArea() : $current);
        $title      = $target === '' ? $label : sprintf(/* translators: %s: what the link does */ __('%s (opens in a new tab)', 'taxmod'), $label);
        $attributes = ['class' => $class] + ($target === '' ? [] : ['target' => $target, 'rel' => 'noopener']);

        foreach ($data as $key => $value) {
            $attributes['data-' . sanitize_key($key)] = $value;
        }

        // The square itself is the renderer's one icon link (D-1661); this block only decides its tab.
        return ListPage::iconLink($icon, $title, $url === '' ? '#' : $url, $attributes);
    }

    /**
     * The tab attributes a button or square of the renderer takes for `$url` (L1: every link, not only those drawn here): none
     * for the same tab, and none for an address that is no page — a download or an act through `admin-post.php` stays where it is.
     *
     * @return array<string, string>
     */
    public static function leaving(string $url, string $current = ''): array
    {
        $host = (string) wp_parse_url($url, PHP_URL_HOST);
        $page = str_contains((string) wp_parse_url($url, PHP_URL_QUERY), 'page=');

        if ($url === '' || str_starts_with($url, '#') || (! $page && ($host === '' || strcasecmp($host, self::adminHost()) === 0))) {
            return [];
        }

        $target = self::target($url, $current === '' ? self::currentArea() : $current);

        return $target === '' ? [] : ['target' => $target, 'rel' => 'noopener'];
    }

    /**
     * The `target` for `$url` seen from a page of `$current`: empty for the same tab, `_blank` for a foreign site, else the
     * name of the target's area, so a second jump there lands in the tab already open (L4).
     */
    public static function target(string $url, string $current): string
    {
        $host = (string) wp_parse_url($url, PHP_URL_HOST);

        if ($host !== '' && strcasecmp($host, self::adminHost()) !== 0) {
            return self::FOREIGN;
        }

        if (str_starts_with($url, '#')) {
            return '';
        }

        $area = self::area($url);

        // Drawn outside any page (a script's request, a check): where it lands is unknown, so it stays in the tab it lands in.
        if ($current === '' && $area !== '') {
            return '';
        }

        // An address of no Taxmod area (the site, a post editor) leaves Taxmod: a new tab, like a foreign site.
        return $area === '' ? self::FOREIGN : ($area === $current ? '' : $area);
    }

    /**
     * The area an admin address belongs to (L6): the module that owns the page (`module=`, else `page=`), as the modules name
     * it through {@see self::AREAS}. An address that names neither belongs to no area.
     */
    public static function area(string $url): string
    {
        parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $query);

        return self::areaOf((string) ($query['page'] ?? ''), (string) ($query['module'] ?? ''), (string) ($query['tab'] ?? ''));
    }

    /** The area of the request being answered. */
    public static function currentArea(): string
    {
        // Reading only, to compare with a link's target; nothing is acted on.
        return self::areaOf(sanitize_key(wp_unslash((string) ($_GET['page'] ?? ''))), sanitize_key(wp_unslash((string) ($_GET['module'] ?? ''))), sanitize_key(wp_unslash((string) ($_GET['tab'] ?? ''))));
    }

    private static function areaOf(string $page, string $module, string $tab = ''): string
    {
        if (($module !== '' ? $module : $page) === '') {
            return '';
        }

        $signature = self::filterSignature();

        if ($signature !== self::$areasFor) {
            self::$areas    = [];
            self::$areasFor = $signature;
        }

        return self::$areas[$page . '|' . $module . '|' . $tab] ??= self::areaAnswered($page, $module, $tab);
    }

    private static function areaAnswered(string $page, string $module, string $tab): string
    {
        $slug = sanitize_key($module !== '' ? $module : $page);

        if ($slug === '') {
            return '';
        }

        $answered = sanitize_key((string) apply_filters(self::AREA, '', sanitize_key($page), sanitize_key($tab), sanitize_key($module)));

        if ($answered !== '') {
            return $answered;
        }

        /** @var array<string, string> $areas */
        $areas = (array) apply_filters(self::AREAS, array_fill_keys(self::MODELLER_PAGES, self::MODELLER));

        return sanitize_key((string) ($areas[$slug] ?? $slug));
    }

    /** The host of the admin address, read once per request. */
    private static function adminHost(): string
    {
        return self::$adminHost ??= (string) wp_parse_url(admin_url(), PHP_URL_HOST);
    }

    /** Which callbacks the two area filters hold now: a module adding one later (a check) makes the kept answers void. */
    private static function filterSignature(): string
    {
        global $wp_filter;

        $parts = [];

        foreach ([self::AREA, self::AREAS] as $hook) {
            $parts[] = isset($wp_filter[$hook]) && $wp_filter[$hook] instanceof \WP_Hook
                ? spl_object_id($wp_filter[$hook]) . ':' . array_sum(array_map('count', $wp_filter[$hook]->callbacks))
                : '-';
        }

        return implode('|', $parts);
    }
}
