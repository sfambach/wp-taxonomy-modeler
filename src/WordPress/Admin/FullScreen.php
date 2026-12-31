<?php declare(strict_types=1);

namespace Taxmod\WordPress\Admin;

use Taxmod\WordPress\Rights;

/**
 * The full-screen frame of every taxmod page (D-1585, D-1409): the WordPress bars go, a small taxmod bar offers start,
 * own settings, profile, leaving full screen and logout. One switch per person; a taxmod user is always in it.
 *
 * ```mermaid
 * flowchart LR
 *   M["admin_menu: pages under «taxmod»"] --> P{"taxmod page?"}
 *   P -->|yes, switch on or taxmod user| S["style: no WordPress bars"]
 *   S --> B["taxmod bar"]
 * ```
 *
 * @see docs/pakete/rechte/stufe-2.md
 */
final class FullScreen
{
    /** admin-post: switch full screen on or off for oneself. */
    public const ACTION = 'taxmod_fullscreen';

    private const META = 'taxmod_fullscreen';

    /** Where the stock module kept the same switch before (D-1232); read once as the starting value. */
    private const OLD_META = 'taxmod_stock_fullscreen';

    /** `apply_filters(SETTINGS_URL_FILTER, '')`: the page of a person's own settings, from the module that draws them. */
    public const SETTINGS_URL_FILTER = 'taxmod_own_settings_url';

    /**
     * `apply_filters(IN_FRAME_FILTER, false)`: true where a module's own frame draws {@see self::links()} itself (the logistics
     * menu), so the bar above the page stays away (Stefan 31.12.: the bar fixed at the bottom right covered the tables).
     */
    public const IN_FRAME_FILTER = 'taxmod_fullscreen_links_in_frame';

    /** @var array<string, string> page slug => capability of every page under the taxmod menu */
    private static array $pages = [];

    public static function isOn(int $user = 0): bool
    {
        $user = $user ?: get_current_user_id();

        if ($user > 0 && user_can($user, Rights::APP_ONLY)) {
            return true;
        }

        $on = (string) get_user_meta($user, self::META, true);

        return $on === '' ? get_user_meta($user, self::OLD_META, true) === '1' : $on === '1';
    }

    public static function set(bool $on): void
    {
        update_user_meta(get_current_user_id(), self::META, $on ? '1' : '0');
    }

    /** admin-post: capability → nonce → act → back to the page. A taxmod user cannot leave full screen. */
    public static function toggle(): void
    {
        if (! current_user_can(Rights::VIEW) || current_user_can(Rights::APP_ONLY)) {
            ListPage::fail(__('You are not allowed to do this.', 'taxmod'));
        }

        ListPage::nonce(self::ACTION);
        self::set(! self::isOn());
        wp_safe_redirect(wp_validate_redirect(esc_url_raw(wp_unslash((string) ($_POST['return'] ?? ''))), admin_url()));
        exit;
    }

    /** admin_menu, last: every page a module hung under the taxmod menu, kept before a module empties the menu at admin_head. */
    public static function capture(): void
    {
        global $submenu;

        self::$pages = [];

        foreach ((array) ($submenu['taxmod'] ?? []) as $entry) {
            if (is_array($entry) && isset($entry[1], $entry[2])) {
                self::$pages[(string) $entry[2]] = (string) $entry[1];
            }
        }
    }

    /** @return array<string, string> page slug => capability */
    public static function pages(): array
    {
        return self::$pages;
    }

    public static function onTaxmodPage(): bool
    {
        global $pagenow;

        return $pagenow === 'admin.php' && isset(self::$pages[sanitize_key(wp_unslash((string) ($_GET['page'] ?? '')))]);
    }

    /** The full-screen look as CSS on taxmod pages and on the profile of a taxmod user, who has no other screen; '' where it does not apply. Plugin hands it to WordPress as an inline style (G3). */
    public static function style(): string
    {
        global $pagenow;

        $frame = self::onTaxmodPage() || ($pagenow === 'profile.php' && current_user_can(Rights::APP_ONLY));

        if (! $frame || ! self::isOn()) {
            return '';
        }

        return '#wpadminbar,#adminmenumain,#adminmenuback,#adminmenuwrap,#wpfooter,#screen-meta-links{display:none}html.wp-toolbar{padding-top:0}#wpcontent,#wpfooter{margin-left:0}#wpcontent{padding-left:20px}'
            // Stefan 31.12. (tablet): the bar no longer floats over the page — it stands in the flow above it, right-aligned, and wraps.
            . '.taxmod-fullscreen-bar{display:flex;flex-wrap:wrap;justify-content:flex-end;gap:6px 12px;align-items:center;margin:8px 20px 0 0}'
            . '.taxmod-fullscreen-links form{margin:0}';
    }

    /** in_admin_header: the taxmod bar in full screen — the only way out of it besides the switch; '' where a module's frame draws the links. */
    public static function bar(): string
    {
        if (self::style() === '' || (bool) apply_filters(self::IN_FRAME_FILTER, false)) {
            return '';
        }

        $back = esc_url_raw((is_ssl() ? 'https://' : 'http://') . sanitize_text_field(wp_unslash((string) ($_SERVER['HTTP_HOST'] ?? ''))) . wp_unslash((string) ($_SERVER['REQUEST_URI'] ?? '')));

        return '<nav class="taxmod-fullscreen-bar taxmod-fullscreen-links" aria-label="' . esc_attr__('Taxmod', 'taxmod') . '">' . self::links($back) . '</nav>';
    }

    /**
     * Start, own settings, profile, the switch (not for a taxmod user) and logout — for the bar and for a module's own frame,
     * which wraps them itself; `$back` is where the switch returns to.
     */
    public static function links(string $back): string
    {
        $own   = (string) apply_filters(self::SETTINGS_URL_FILTER, '');
        $links = [
            [__('Start', 'taxmod'), TaxmodUser::start()],
            ...($own === '' ? [] : [[__('My settings', 'taxmod'), $own]]),
            [__('Profile', 'taxmod'), admin_url('profile.php')],
        ];
        $html  = '';

        foreach ($links as [$label, $url]) {
            $html .= '<a href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
        }

        if (! current_user_can(Rights::APP_ONLY)) {
            $html .= self::switchForm($back);
        }

        return $html . '<a href="' . esc_url(wp_logout_url()) . '">' . esc_html__('Log out', 'taxmod') . '</a>';
    }

    /** The switch as a button, for the bar and for a module's own navigation (the stock's shell). */
    public static function switchForm(string $back): string
    {
        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . wp_nonce_field(self::ACTION, '_wpnonce', true, false) . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="return" value="' . esc_attr($back) . '">'
            . ListPage::button(self::isOn() ? __('With WordPress bars', 'taxmod') : __('Full screen', 'taxmod')) . '</form>';
    }
}
