<?php declare(strict_types=1);

namespace Taxmod\WordPress\Import;

use Taxmod\Core\Description\InputKind;
use Taxmod\Core\Import\AwinFeed;
use Taxmod\Core\Import\AwinFeedError;
use Taxmod\WordPress\Admin\Link;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Table;
use Taxmod\WordPress\Plugin;

/**
 * A shop module's connection to its Awin product feed, in one place for every such shop (Reichelt, Conrad …): the offers
 * for the purchasing page of Taxmod Stock (filter `taxmod_supplier_offers`, D-1027 E6) and the shop's settings tab with the
 * feed address (sealed, it carries the Awin key), the state of the kept list and a test search. A tab of the same key that
 * another module registered first — Taxmod Mail Readers' mail part — is joined, its reader and guide stay (D-1007).
 * The list is renewed every night (D-1780). The module keeps only its name, its guide and its version.
 */
final class AwinFeedTab
{
    /**
     * @param string                $slug     the tab key and the list's name, e.g. `reichelt`
     * @param string                $merchant the shop's name as the register knows it, e.g. `Reichelt`
     * @param string                $constant the wp-config.php constant that may hold the feed address
     * @param \Closure(): string    $guide    the shop's box «How to connect» (D-963)
     */
    public function __construct(
        private readonly string $slug,
        private readonly string $merchant,
        private readonly string $constant,
        private readonly string $version,
        private readonly \Closure $guide,
    ) {
    }

    /** Hooks the offers and the tab; call it in `plugins_loaded`, after the module's modeller gate. */
    public function register(): void
    {
        add_filter('taxmod_supplier_offers', [$this, 'offers'], 20, 2);
        // After the modules that register the same tab at 30 (Mail Readers), so the feed joins theirs.
        add_filter('taxmod_config_tabs', [$this, 'tab'], 31);
        // D-1780: the list is renewed every night at 04:00 (WordPress cron; on Strato driven by its hourly cron job).
        $hook = self::nightlyHook($this->slug);
        add_action($hook, fn () => $this->client()->nightly());
        add_action('init', static function () use ($hook): void {
            if ((is_admin() || wp_doing_cron()) && ! wp_next_scheduled($hook)) {
                wp_schedule_event(AwinFeedClient::nextNight(), 'daily', $hook);
            }
        });
    }

    /**
     * The cron hook of a shop's nightly renewal. The module clears it on deactivation with the name written out
     * (`taxmod_awin_nightly_<shop>`), as nothing of the modeller is loaded in its plugin file.
     */
    public static function nightlyHook(string $slug): string
    {
        return 'taxmod_awin_nightly_' . $slug;
    }

    /**
     * The shop's offers appended to those of other suppliers; without a feed address there are none, on a failure the
     * reason goes along under `errors` so the page can say it.
     *
     * @param array<string, mixed> $offers `list` of offers plus optional `errors` (merchant => text)
     * @return array<string, mixed>
     */
    public function offers(mixed $offers, string $query): array
    {
        $offers = is_array($offers) ? $offers : [];

        if ($this->address()->values() === null) {
            return $offers;
        }

        try {
            [$found, $failed] = $this->client()->search($query, $this->merchant);
            $offers['list']   = [...(array) ($offers['list'] ?? []), ...$found];

            if ($failed !== null) {
                $offers['errors'][$this->merchant] = $this->message($failed);
            }
        } catch (AwinFeedError $e) {
            $offers['errors'][$this->merchant] = $this->message($e);
        }

        return $offers;
    }

    /**
     * The shop's tab with the feed, joined to one another module registered first: its reader and its guide stay.
     *
     * @param array<string, array<string, mixed>> $tabs
     * @return array<string, array<string, mixed>>
     */
    public function tab(mixed $tabs): array
    {
        $tabs  = is_array($tabs) ? $tabs : [];
        $there = is_array($tabs[$this->slug] ?? null) ? $tabs[$this->slug] : [];
        $mail  = isset($there['guide']) && is_callable($there['guide']) ? $there['guide'] : null;
        $own   = $this->guide;
        $tabs[$this->slug] = [
            ...$there,
            'title'   => $this->merchant,
            'version' => $this->version,
            'guide'   => static fn (): string => (string) $own() . ($mail === null ? '' : (string) $mail()),
            'render'  => fn (): string => $this->render(),
            'save'    => fn (array $post): bool|string => $this->save($post),
        ];

        return $tabs;
    }

    /** The feed address — it carries the Awin key — sealed in the vault (D-951), a constant in wp-config.php first (D-944). */
    public function address(): StoredSecrets
    {
        return new StoredSecrets(new StoredSecret('taxmod_' . $this->slug . '_feed_url', $this->slug, $this->constant));
    }

    public function client(): AwinFeedClient
    {
        return new AwinFeedClient($this->slug, $this->address());
    }

    /** The address (never shown again once stored), the state of the kept list and a test search, which writes nothing. */
    private function render(): string
    {
        $address = $this->address();
        $field   = 'taxmod_awin_' . $this->slug;
        $html    = '<h3>' . esc_html__('Feed', 'taxmod') . '</h3>';

        if ($address->broken()) {
            $html .= '<div class="notice notice-warning inline"><p>' . esc_html__('The stored address no longer opens — the salts in wp-config.php changed. Enter it again.', 'taxmod') . '</p></div>';
        }

        $placeholder = $address->isStored() ? __('stored — leave empty to keep it', 'taxmod') : 'https://productdata.awin.com/datafeed/download/apikey/…';
        $rows        = $address->fromConstant() ? [] : [
            ['label' => __('Feed address', 'taxmod'), 'control' => ListPage::field(InputKind::Secret, $field . '_url', '', ['id' => $field . '_url', 'size' => 60, 'placeholder' => $placeholder]), 'for' => $field . '_url',
                'hint' => sprintf(
                    /* translators: %s: the shop's name */
                    __('From ui.awin.com › Toolbox › Create-a-Feed: the download link of a CSV feed of the %s programme. It holds your Awin key and is stored encrypted.', 'taxmod'),
                    $this->merchant
                )],
            ...($address->isStored() ? [['label' => __('Delete the stored address and the kept list', 'taxmod'), 'control' => ListPage::field(InputKind::Flag, $field . '_forget')]] : []),
        ];
        $html .= $address->fromConstant() ? '<p>' . esc_html(sprintf(
            /* translators: %s: the constant's name */
            __('The feed address comes from %s in wp-config.php.', 'taxmod'),
            $this->constant
        )) . '</p>' : '';
        $client = $this->client();
        $age    = $client->age();
        $state  = $age === null
            ? __('No list kept yet; it is loaded on the first search.', 'taxmod')
            : sprintf(
                /* translators: 1: number of articles, 2: hours since loading */
                __('%1$s articles, loaded %2$s hours ago. It is renewed every night, or on the first search after a day.', 'taxmod'),
                number_format_i18n($client->count()),
                number_format_i18n($age / HOUR_IN_SECONDS, 1)
            );
        $failed = $client->failed();

        if ($failed !== null) {
            $state .= ' ' . sprintf(
                /* translators: 1: date and time, 2: the reason */
                __('The nightly renewal of %1$s failed: %2$s', 'taxmod'),
                wp_date(get_option('date_format') . ' ' . get_option('time_format'), $failed['at']),
                $this->message(AwinFeedError::kept($failed['reason'], $failed['detail']))
            );
        }

        // One settings block for every supplier module (D-1521): name, field, explanation beside it.
        $rows[] = ['label' => __('Kept list', 'taxmod'), 'control' => '<label>' . ListPage::field(InputKind::Flag, $field . '_load') . ' ' . esc_html__('Load the feed again when saving', 'taxmod') . '</label>', 'hint' => $state];
        $html  .= ListPage::settings($rows);

        $query = isset($_GET[$field . '_test']) ? sanitize_text_field(wp_unslash((string) $_GET[$field . '_test'])) : '';
        $html .= '<h3>' . esc_html__('Test search', 'taxmod') . '</h3><p>' . ListPage::field(InputKind::Line, '', $query === '' ? 'BC547C' : $query, ['id' => $field . '_test', 'placeholder' => 'BC547C']) . ' '
            . ListPage::button(__('Search', 'taxmod'), action: 'taxmod-awin-test:' . $field . '_test') . '</p>'
            . '<p class="description">' . esc_html(sprintf(
                /* translators: %d: downloads per day */
                __('A search reads the kept list only; the feed is downloaded at most %d times a day.', 'taxmod'),
                AwinFeedClient::PER_DAY
            )) . '</p>';
        // D-1661: the button's act is the page again with the part number (assets/awin-test-search.js), not the settings form.
        wp_enqueue_script('taxmod-awin-test-search', plugins_url('assets/awin-test-search.js', WP_PLUGIN_DIR . '/' . basename(dirname(__DIR__, 3)) . '/x.php'), [], Plugin::VERSION, true);

        if ($query === '' || $address->values() === null) {
            return $html;
        }

        try {
            [$offers, $failed] = $client->search($query, $this->merchant);
        } catch (AwinFeedError $e) {
            return $html . '<div class="notice notice-error inline"><p>' . esc_html($this->message($e)) . '</p></div>';
        }

        if ($failed !== null) {
            $html .= '<div class="notice notice-warning inline"><p>' . esc_html($this->message($failed)) . '</p></div>';
        }

        $rows = [];

        foreach ($offers as $offer) {
            $rows[] = [$offer['url'] === '' ? esc_html($offer['number']) : Link::to($offer['url'], $offer['number']),
                esc_html(trim($offer['maker'] . ' ' . $offer['maker_number'])), esc_html($offer['description']),
                esc_html(isset($offer['stock']) ? (string) $offer['stock'] : '—'), esc_html($offer['breaks'][0][1] . ' ' . $offer['currency'])];
        }

        return $html . Table::plain([[__('Order no.', 'taxmod')], [__('Maker', 'taxmod')], [__('Description', 'taxmod')],
            [__('In stock', 'taxmod')], [__('Price', 'taxmod')]], $rows, __('Nothing found.', 'taxmod'));
    }

    /**
     * The modeller has checked capability and nonce (D-945); the address is sanitized here.
     *
     * @param array<string, mixed> $post already unslashed
     */
    private function save(array $post): bool|string
    {
        $address = $this->address();
        $field   = 'taxmod_awin_' . $this->slug;

        if (! $address->fromConstant()) {
            if (! empty($post[$field . '_forget'])) {
                $address->forget();
                $this->client()->forget();

                return true;
            }

            $url = is_string($post[$field . '_url'] ?? null) ? trim(esc_url_raw($post[$field . '_url'])) : '';

            $refused = self::refusal($url);

            if ($refused !== null) {
                return $refused; // the settings page says why instead of «Saved.» (Earth e2e 16.12.)
            }

            $address->save([$url]);
        }

        if (! empty($post[$field . '_load']) && $address->values() !== null) {
            try {
                $this->client()->load();
            } catch (AwinFeedError $e) {
                return $this->message($e);
            }
        }

        return $address->values() !== null;
    }

    /**
     * Earth e2e 16.12.: a typed address on the wrong host was dropped under «Saved.» — why it is not taken, or null when it is (an
     * empty field keeps the stored address).
     */
    public static function refusal(string $url): ?string
    {
        return $url === '' || AwinFeed::isFeedUrl($url)
            ? null
            : __('The address is not an Awin feed download (https://productdata.awin.com/datafeed/…); the stored one is kept.', 'taxmod');
    }

    private function message(AwinFeedError $e): string
    {
        return match ($e->reason) {
            /* translators: %s: the shop's name */
            'no_url'      => sprintf(__('No %s feed address stored.', 'taxmod'), $this->merchant),
            'bad_url'     => __('The stored address is not an Awin feed download (https://productdata.awin.com/datafeed/…).', 'taxmod'),
            'empty_query' => __('Nothing to search for.', 'taxmod'),
            'busy'        => __('Too many calls just now; Awin is left alone for a minute.', 'taxmod'),
            /* translators: %s: the downloads allowed per day */
            'day_used'    => sprintf(__('The %s feed downloads of today are used up; the kept list still answers.', 'taxmod'), $e->detail),
            /* translators: %s: what Awin answered */
            'refused'     => sprintf(__('Awin gave no usable feed: %s', 'taxmod'), $e->detail),
            /* translators: %s: the transport error */
            default       => sprintf(__('Awin not reachable: %s', 'taxmod'), $e->detail),
        };
    }
}
