<?php declare(strict_types=1);

namespace Taxmod\WordPress\Import;

use Taxmod\Core\Description\InputKind;
use Taxmod\Core\Import\AwinShopList;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Plugin;

/**
 * Plan 2.0 item 48 «Generisches Awin-Modul» (provisional; Stefan 16.12. «weitere Awin-Shops per eigenem Feed-Link, Key gilt
 * kontoweit»): the settings tab «Awin-Shops» names further shops of the Awin programme; each named shop becomes the same
 * building block Conrad and Reichelt use ({@see AwinFeedTab}) — its own tab with the sealed feed address, the kept list renewed
 * every night and its offers on the purchasing page. No module per shop.
 *
 * ```mermaid
 * flowchart LR
 *   T["Tab «Awin-Shops»: name"] --> O[(taxmod_awin_shops)]
 *   O --> A["AwinFeedTab per shop"] --> S["tab · feed · offers"]
 * ```
 */
final class AwinShops
{
    public const OPTION = 'taxmod_awin_shops';

    public const SLUG = 'awin-shops';

    private const FIELD = 'taxmod_awin_shops';

    public static function boot(): void
    {
        add_action('plugins_loaded', self::registerAll(...), 20);

        add_filter(Plugin::CONFIG_TABS_FILTER, static fn (array $tabs): array => $tabs + [self::SLUG => [
            'title'  => __('Awin shops', 'taxmod'),
            'render' => self::render(...),
            'save'   => static fn (array $post): bool|string => self::save($post, array_keys($tabs)),
        ]], 40);
    }

    /** Each named shop as the feed building block: its tab, its night and its offers. */
    public static function registerAll(): void
    {
        foreach (self::all() as $shop) {
            (new AwinFeedTab($shop['slug'], $shop['merchant'], AwinShopList::constant($shop['slug']), Plugin::VERSION, self::guide(...)))->register();
        }
    }

    /** @return list<array{slug: string, merchant: string}> */
    public static function all(): array
    {
        return AwinShopList::read(get_option(self::OPTION, []));
    }

    private static function guide(): string
    {
        return '<ol><li>' . esc_html__('Join the shop\'s programme in your Awin publisher account; the Awin key holds for every programme.', 'taxmod') . '</li><li>'
            . esc_html__('Create a CSV feed of that programme (ui.awin.com › Toolbox › Create-a-Feed) and enter its download link on this tab.', 'taxmod') . '</li></ol>';
    }

    private static function render(): string
    {
        $shops = self::all();
        $rows  = [['label' => __('New shop', 'taxmod'), 'for' => self::FIELD . '_new', 'control' => ListPage::field(InputKind::Line, self::FIELD . '_new', '', ['id' => self::FIELD . '_new', 'size' => 30, 'placeholder' => 'Pollin']),
            'hint' => __('The shop\'s name as Awin names its programme. After saving it has a tab of its own for the feed address; its offers appear on the purchasing page.', 'taxmod')]];

        foreach ($shops as $shop) {
            $rows[] = ['label' => $shop['merchant'], 'control' => '<label>' . ListPage::field(InputKind::Flag, self::FIELD . '_remove[' . $shop['slug'] . ']') . ' ' . esc_html__('Remove this shop', 'taxmod') . '</label>',
                'hint' => sprintf(/* translators: 1: the shop, 2: the wp-config.php constant */ __('Tab «%1$s»; the feed address may also stand in wp-config.php as %2$s.', 'taxmod'), $shop['merchant'], AwinShopList::constant($shop['slug']))];
        }

        return '<p>' . esc_html__('Further shops of the Awin programme, without a module of their own. Conrad and Reichelt keep their modules.', 'taxmod') . '</p>' . ListPage::settings($rows);
    }

    /**
     * The modeller has checked capability and nonce (D-945). A removed shop loses its stored address, its kept list and its night.
     *
     * @param array<string, mixed> $post already unslashed
     * @param list<string>         $taken
     */
    private static function save(array $post, array $taken): bool|string
    {
        $shops  = self::all();
        $remove = array_map('strval', array_keys(array_filter(is_array($post[self::FIELD . '_remove'] ?? null) ? $post[self::FIELD . '_remove'] : [])));

        foreach (array_filter($shops, static fn (array $shop): bool => in_array($shop['slug'], $remove, true)) as $gone) {
            $tab = new AwinFeedTab($gone['slug'], $gone['merchant'], AwinShopList::constant($gone['slug']), Plugin::VERSION, self::guide(...));
            $tab->address()->forget();
            $tab->client()->forget();
            wp_clear_scheduled_hook(AwinFeedTab::nightlyHook($gone['slug']));
        }

        $shops = AwinShopList::remove($shops, $remove);
        $name  = sanitize_text_field((string) ($post[self::FIELD . '_new'] ?? ''));
        $why   = null;

        if ($name !== '') {
            [$shops, $why] = AwinShopList::add($shops, $name, array_values(array_diff($taken, array_column($shops, 'slug'), [self::SLUG])));
        }

        update_option(self::OPTION, $shops, false);

        return match ($why) {
            null         => true,
            'own_module' => __('This shop has a module or tab of its own; it is not added twice.', 'taxmod'),
            'twice'      => __('This shop is already in the list.', 'taxmod'),
            default      => __('The name holds no letter or digit.', 'taxmod'),
        };
    }
}
