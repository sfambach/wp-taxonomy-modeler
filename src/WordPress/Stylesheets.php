<?php declare(strict_types=1);

namespace Taxmod\WordPress;

/**
 * Registers the modeller's stylesheets once, before any page asks for them: the look of a drawn record (display.css), shared by
 * the admin and the record block in a post, and the admin's own (admin.css) on top of it (D-1068, design-guard G7).
 *
 * ⚠️ *Several places enqueue `taxmod-admin` by handle and URL; whoever registers a handle first decides its dependencies, so it
 * is registered here on `init`, before all of them.*
 *
 * @see docs/gestaltung-und-architektur.md S5
 */
final class Stylesheets
{
    public const DISPLAY = 'taxmod-display';
    public const ADMIN   = 'taxmod-admin';

    public static function register(): void
    {
        // Built from the plugin folder, not the real path: the plugin may reach wp-content through a junction (see Plugin::enqueueStyle).
        $base = WP_PLUGIN_DIR . '/' . basename(dirname(__DIR__, 2)) . '/x.php';

        wp_register_style(self::DISPLAY, plugins_url('assets/display.css', $base), [], Plugin::VERSION);
        wp_register_style(self::ADMIN, plugins_url('assets/admin.css', $base), ['dashicons', 'buttons', self::DISPLAY], Plugin::VERSION);
    }
}
