<?php declare(strict_types=1);

namespace Taxmod\WordPress\Import;

use Taxmod\WordPress\Admin\Table;
use Taxmod\WordPress\Admin\Bar;
use Taxmod\Core\Exception\ConcurrentChange;
use Taxmod\Core\Exception\DomainError;
use Taxmod\Core\Import\BacklogSource;
use Taxmod\Core\Import\ChangeListBuilder;
use Taxmod\Core\Import\DutyRole;
use Taxmod\Core\Import\ExistingLine;
use Taxmod\Core\Import\ExistingOrder;
use Taxmod\Core\Import\FetchingSource;
use Taxmod\Core\Import\ImportSource;
use Taxmod\Core\Import\InboxBundles;
use Taxmod\Core\Import\InboxStatus;
use Taxmod\Core\Import\Intake;
use Taxmod\Core\Import\IntakeVerdict;
use Taxmod\Core\Import\Money;
use Taxmod\Core\Import\OrderComparison;
use Taxmod\Core\Import\OrderProposal;
use Taxmod\Core\Import\ParcelLines;
use Taxmod\Core\Import\ProposalGroup;
use Taxmod\Core\Import\ProposalKind;
use Taxmod\Core\Import\ResolvingSource;
use Taxmod\Core\Import\SearchingSource;
use Taxmod\Core\Import\StatusDate;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Currency\EcbRates;
use Taxmod\WordPress\Persistence\WriteLock;
use Taxmod\WordPress\Plugin;
use WP_Error;

/**
 * «Inbox»: every open proposal of every source, one order once, its items ticked or not; only «Take» writes, through
 * `taxmod/write-data` (D-936, D-953 S3). Returns its HTML (CD-8); the handlers check capability and nonce first (CD-5).
 *
 * @see docs/pakete/import/konzept.md §3.5
 */
final class InboxScreen
{
    /** The event the stock process listens for (D-1037): order record id, shipped|delivered, Y-m-d, mail|api, reference. */
    public const STOCK_EVENT = 'taxmod_stock_event';
    /** Days a parcel notice waits for an order with its tracking number before it is discarded (D-1065); set in the Import tab. */
    public const ORPHAN_DAYS_OPTION = 'taxmod_import_orphan_days';
    public const ORPHAN_DAYS_DEFAULT = 7;
    public const PAGE = \Taxmod\WordPress\Plugin::INBOX_PAGE;

    /**
     * Stefan 28.12.2026 (card «Ja, wie im Bild»): the inbox inside the logistics frame, the page a click on «Einkauf & Wareneingang
     * › Eingang» opens. Its own slug: the stock never takes the modeller's own pages (taxmod-inbox) as module pages.
     */
    public const LOGISTICS_SLUG = 'taxmod-posteingang';
    public const TAKE = 'taxmod_inbox_take';
    public const TAKE_BOX = 'taxmod_inbox_take_box';
    public const DISCARD = 'taxmod_inbox_discard';
    public const DISCARD_SELECTED = 'taxmod_inbox_discard_selected';

    /** The way back for a row the run took or discarded by itself (D-1611, Stefan 2026-12-26): it stands open again. */
    public const REOPEN = 'taxmod_inbox_reopen';
    public const TAKE_SELECTED = 'taxmod_inbox_take_selected';
    private const BULK_FORM = 'taxmod-inbox-bulk';
    public const FETCH = 'taxmod_inbox_fetch';
    public const FETCH_ALL = 'taxmod_inbox_fetch_all';
    public const SEARCH = 'taxmod_inbox_search';
    public const BACKLOG = 'taxmod_inbox_backlog';
    public const RESTART = 'taxmod_inbox_restart';
    private const BACKLOG_BUDGET = 20;
    private const NOTICE = 'taxmod_inbox_notice';

    public function __construct(private readonly InboxTable $table = new InboxTable())
    {
    }

    public function render(): string
    {
        if (! current_user_can(InboxRights::PURCHASE)) {
            return '';
        }

        return \Taxmod\WordPress\Admin\Screen::list(__('Inbox', 'taxmod'), [['html' => $this->content()]]);
    }

    /**
     * The logistics pages (filter taxmod_logistics_pages of the stock): the inbox heads the group «Eingang» of «Einkauf & Wareneingang».
     *
     * @param mixed $pages what the filter holds so far; a list of pages
     * @return list<array<string, mixed>>
     */
    public static function registerInLogistics(mixed $pages): array
    {
        $pages   = is_array($pages) ? $pages : [];
        $pages[] = [
            'slug'       => self::LOGISTICS_SLUG,
            'label'      => __('Inbox', 'taxmod'),
            'area'       => 'purchasing',
            'path'       => [__('Inbox', 'taxmod')],
            'head'       => true,
            'position'   => 10,
            'capability' => InboxRights::PURCHASE,
            'render'     => static fn (): string => (new self())->render(),
        ];

        return $pages;
    }

    /**
     * The page the inbox is drawn on now — its own, or the logistics frame's — so a page link stays there.
     *
     * @return array<string, string>
     */
    private static function here(): array
    {
        $module = sanitize_text_field(wp_unslash((string) ($_GET['module'] ?? '')));

        return $module === self::LOGISTICS_SLUG ? ['page' => sanitize_key((string) ($_GET['page'] ?? '')), 'module' => $module] : ['page' => self::PAGE];
    }

    /** What the page shows below its heading: the sources, then the orders waiting. */
    private function content(): string
    {
        $html = $this->notice() . $this->sourcesBlock();
        $groups = $this->table->openGroups();

        if ($groups === []) {
            return $html . '<p>' . esc_html__('Nothing to review.', 'taxmod') . '</p>';
        }

        $model = ModelGateway::available() ? new ModelGateway(Targets::load()) : null;

        if ($model === null) {
            $html .= '<div class="notice notice-warning"><p>' . esc_html__('The abilities of the Taxonomy Modeller are not available — nothing can be taken over.', 'taxmod') . '</p></div>';
        }

        $intake = new Intake(Duties::load(), array_keys(Sources::all()));

        // ⚠️ *Sein Befund vom 2026-10-26 (D-994): «sie da zu lassen nur um sie verwerfen zu können ist irgendwie albern».*
        if ($model !== null) {
            $groups = array_values(array_filter($groups, fn (array $rows): bool => ! $this->settle($rows, $model, $intake)));

            if ($groups === []) {
                return $html . '<p>' . esc_html__('Nothing to review.', 'taxmod') . '</p>';
            }
        }

        // ⚠️ *Sein Wunsch vom 2026-10-21: «ne massen änderung wäre noch schön selectierte einträge verwerfen», and on 2026-10-25:
        // «in der inbox soll die darstellung auch wie in ebay shipping sein sammelaktion wie sie in wp überlich sien» — one
        // WordPress list table, a row per order, bulk actions above it. The bulk form stands alone, because each row's details
        // hold a form of their own and forms do not nest; each row's checkbox joins it through `form=`.*
        $count = sprintf(
            /* translators: %d: number of orders */
            _n('%d order', '%d orders', count($groups), 'taxmod'),
            count($groups)
        );
        $body = '';

        // ⚠️ *Sein Wunsch vom 2026-10-22: «das sind alles nachrichten zur gleichen bestellung hier ist die reihenfolge wichtig
        // und wäre schön wenn das nur ein kasten wäre» (D-970).*
        $groups = array_values(array_map(static function (array $rows): array {
            usort($rows, static fn (array $a, array $b): int => [self::when($a), (int) $a['id']] <=> [self::when($b), (int) $b['id']]);

            return $rows;
        }, $groups));
        $described = [];
        $verdicts = [];
        $missing = [];

        foreach ($groups as $index => $rows) {
            $proposal = self::merged($rows);
            $existing = $model === null ? null : self::existing($model, $proposal);
            $bundle = '';

            foreach ($rows as $row) {
                $bundle = $bundle !== '' ? $bundle : (string) (((array) json_decode((string) ($row['evidence'] ?? ''), true))['bundle'] ?? '');
            }

            $described[$index] = [
                'platform'  => $proposal->platform,
                'bundle'    => $bundle === '' ? null : $bundle,
                'orderDate' => $existing instanceof ExistingOrder ? $existing->orderDate : null,
                'first'     => self::when($rows[0]),
            ];
            $verdicts[$index] = $intake->decide(self::leadSource($rows), $proposal, $existing instanceof ExistingOrder ? $existing : null);
            // ⚠️ *A message naming an order the model does not have may mean the order is missing: it stays and says so (2027-01-01).*
            $missing[$index] = $existing === null && $model !== null && ! $proposal->numberMissing && trim($proposal->orderNumber) !== ''
                && $verdicts[$index] === IntakeVerdict::Nothing;
        }

        // D-1545: only one page of boxes is drawn; drawing a box is what costs.
        $paged = ListPage::paged('inbox', InboxBundles::of($described), static fn (array $change): string => add_query_arg(array_filter($change + self::here(), static fn (string $value): bool => $value !== ''), admin_url('admin.php')));
        $html .= Bar::bulk(self::BULK_FORM, self::DISCARD_SELECTED, [self::TAKE_SELECTED => __('Take', 'taxmod'), self::DISCARD_SELECTED => __('Discard', 'taxmod')], $count,
            pages: $paged['pages']);

        foreach ($paged['rows'] as $box) {
            if (count($box) === 1) {
                $rows = $groups[$box[0]];
                [$details, $buttons] = $this->group($rows, $model, $intake, true);
                $body .= $this->row(implode(',', self::ids($rows)), $rows, $verdicts[$box[0]], $details, $buttons, $missing[$box[0]]);

                continue;
            }

            $head = $described[$box[0]];
            $boxRows = array_merge(...array_map(static fn (int $index): array => $groups[$index], $box));
            $boxIds = self::ids($boxRows);
            $details = '<h3>' . esc_html(sprintf(
                /* translators: 1: platform, 2: number of orders, 3: order date */
                __('%1$s · %2$d orders of one purchase%3$s', 'taxmod'),
                $head['platform'],
                count($box),
                $head['orderDate'] === null ? '' : ' · ' . substr($head['orderDate'], 0, 10)
            )) . '</h3>' . self::timeline($boxRows, true);

            $buttons = '';

            if ($model !== null) {
                $boxForm = 'taxmod-inbox-box-' . $boxIds[0];
                $details .= '<form method="post" id="' . esc_attr($boxForm) . '" action="' . esc_url(admin_url('admin-post.php')) . '">'
                    . '<input type="hidden" name="proposals" value="' . esc_attr(implode(',', $boxIds)) . '">'
                    . '<input type="hidden" name="groups" value="' . esc_attr(implode(';', array_map(static fn (int $index): string => implode(',', self::ids($groups[$index])), $box))) . '">'
                    . wp_nonce_field(self::nonceAction($boxIds), '_wpnonce', true, false) . '</form>';
                $buttons = ListPage::button(__('Take all in order', 'taxmod'), '', true, 'action', self::TAKE_BOX, $boxForm);
            }

            foreach ($box as $index) {
                [$groupDetails, $groupButtons] = $this->group($groups[$index], $model, $intake, true);
                $details .= $groupDetails . '<p class="taxmod-right">' . $groupButtons . '</p>';
            }

            // ⚠️ *A box is taken in order of its messages (D-980): its checkbox carries each order's ids apart, «;» between orders.*
            $body .= $this->row(
                implode(';', array_map(static fn (int $index): string => implode(',', self::ids($groups[$index])), $box)),
                $boxRows,
                $verdicts[$box[0]],
                $details,
                $buttons,
                $missing[$box[0]]
            );
        }

        return $html . Table::list([[__('Order', 'taxmod'), '16em'], [__('Received', 'taxmod'), '9em'], [__('Result', 'taxmod')]], $body, '', $paged['complete']);
    }

    /**
     * One order (or one box of orders) as a list-table row (D-989): its buttons on the right, its details below.
     *
     * @param non-empty-list<array<string, mixed>> $rows
     */
    private function row(string $selected, array $rows, IntakeVerdict $verdict, string $details, string $buttons, bool $orderMissing = false): string
    {
        $proposal = self::merged($rows);
        $sources = Sources::all();
        $labels = array_unique(array_map(static fn (array $row): string => isset($sources[$row['source']]) ? $sources[$row['source']]->label() : (string) $row['source'], $rows));

        $orders = count(explode(';', $selected));

        return ListPage::row(self::BULK_FORM, $selected, [
            '<strong>' . esc_html(trim($proposal->platform . ' ' . $proposal->orderNumber)) . '</strong>'
            // ⚠️ *A box is one row for several orders (D-970); the checkbox reaches all of them, so the row says how many.*
            . ($orders > 1 ? ' <span class="count">(' . esc_html(sprintf(
                /* translators: %d: number of orders */
                _n('%d order', '%d orders', $orders, 'taxmod'),
                $orders
            )) . ')</span>' : '') . '<br><small>' . esc_html(implode(', ', $labels) . ' · ' . self::kindLabel($proposal->kind)) . '</small>',
            esc_html(substr(self::when($rows[0]), 0, 16)),
            esc_html($orderMissing ? self::orderMissingLabel() : self::verdictLabel($verdict, $proposal->kind)),
        ], $buttons, $details);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<int>
     */
    private static function ids(array $rows): array
    {
        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    /**
     * The sources as tiles side by side (D-990): «All» first with the counts and «Fetch all», then each module with its
     * last run and «Fetch now». Starting over and the backlog moved to the module's configuration tab.
     */
    private function sourcesBlock(): string
    {
        $sources = Sources::all();

        if ($sources === []) {
            return '<p>' . esc_html__('No import module is active.', 'taxmod') . '</p>';
        }

        $counts = $this->table->counts();
        $runs = Inbox::lastRuns();
        $latest = array_reduce(array_keys($sources), static fn (?array $carry, string $key): ?array => isset($runs[$key]) && ($carry === null || (int) $runs[$key]['at'] > (int) $carry['at']) ? $runs[$key] : $carry);
        $tiles = [new \Taxmod\Core\Tile\Tile(
            __('All', 'taxmod'),
            '',
            null,
            [
                __('Last run', 'taxmod') . ': ' . ($latest === null ? '–' : \Taxmod\WordPress\Admin\ListPage::date((int) $latest['at'], true)),
                sprintf(
                    /* translators: 1: open, 2: taken, 3: discarded */
                    __('Open %1$d · taken %2$d · discarded %3$d', 'taxmod'),
                    $counts[InboxStatus::Open->value] ?? 0,
                    $counts[InboxStatus::Imported->value] ?? 0,
                    $counts[InboxStatus::Discarded->value] ?? 0
                ),
            ],
            actions: self::button(self::FETCH_ALL, 'all', __('Fetch all', 'taxmod'))
        )];

        foreach ($sources as $key => $source) {
            $run = $runs[$key] ?? null;
            $last = $run === null ? '–' : sprintf(
                /* translators: 1: date and time, 2: number of proposals */
                __('%1$s, %2$d new', 'taxmod'),
                \Taxmod\WordPress\Admin\ListPage::date((int) $run['at'], true),
                (int) $run['filed']
            );
            $failed = $run !== null && $run['error'] !== null;
            // ⚠️ *«Fetch order» was his open question of 2026-10-25 («was dieses Fetch-Order genauer ist»): it looks for one
            // order by its number, also from before the starting point (D-948) — so it says so now.*
            // *The shared tile since D-1149: a failed run is the red tile with its message as a line.*
            $tiles[] = new \Taxmod\Core\Tile\Tile(
                $source->label(),
                '',
                null,
                array_values(array_filter([__('Last run', 'taxmod') . ': ' . $last, $failed ? (string) $run['error'] : ''])),
                $failed ? \Taxmod\Core\Tile\TileTone::Alert : \Taxmod\Core\Tile\TileTone::Normal,
                actions: ($source instanceof FetchingSource ? self::button(self::FETCH, $key, __('Fetch now', 'taxmod')) : '')
                    . ($source instanceof SearchingSource ? self::button(self::SEARCH, $key, __('Fetch this order', 'taxmod'),
                        ListPage::field(\Taxmod\Core\Description\InputKind::Line, 'text', '', ['size' => 12, 'placeholder' => __('Order number', 'taxmod')]) . ' ') : '')
            );
        }

        return \Taxmod\WordPress\Admin\Tiles::grid($tiles);
    }

    /**
     * What one rarely needs, for the module's configuration tab (D-990): sorting the backlog and starting over. His word:
     * «diese Start-Over-Buttons … ist jetzt eher für die Entwicklung. Vielleicht könnten wir das einfach in die Konfiguration … mit reinstecken».
     */
    public static function maintenance(ImportSource $source): string
    {
        $key = $source->key();
        $html = '';

        if ($source instanceof BacklogSource) {
            $html .= '<p>' . self::button(self::BACKLOG, $key, __('Sort the backlog', 'taxmod')) . '<br><span class="description">'
                . esc_html__('Reads the messages from before the starting point: orders already in the model are put away, readable ones become proposals, the rest stays.', 'taxmod') . '</span>';
            $error = Inbox::backlogError($key);

            if ($error !== null) {
                /* translators: %s: time and message of the failure */
                $html .= '<br><span class="description">' . esc_html(sprintf(__('The hourly run could not sort the backlog: %s', 'taxmod'), $error)) . '</span>';
            }

            $html .= '</p>';
        }

        return $html . '<p>' . self::button(self::RESTART, $key, __('Start over from now', 'taxmod'), '', __('Forget the open proposals of this module and start over?', 'taxmod'))
            . '<br><span class="description">' . esc_html__('Forgets the open proposals of this module and fetches only what comes after now.', 'taxmod') . '</span></p>';
    }

    /** The message of the last inbox action, once; the configuration tab shows it too when the action started there. */
    public static function pendingNotice(): string
    {
        $message = get_transient(self::NOTICE . get_current_user_id());

        if (! is_string($message) || $message === '') {
            return '';
        }

        delete_transient(self::NOTICE . get_current_user_id());

        return '<div class="notice notice-info is-dismissible"><p>' . esc_html($message) . '</p></div>';
    }

    private static function button(string $action, string $source, string $label, string $before = '', string $confirm = ''): string
    {
        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inbox-button-form"'
            . ($confirm === '' ? '' : \Taxmod\WordPress\Admin\ListPage::confirm($confirm)) . '>'
            . '<input type="hidden" name="action" value="' . esc_attr($action) . '"><input type="hidden" name="source" value="' . esc_attr($source) . '">'
            . wp_nonce_field($action, '_wpnonce', true, false) . $before
            . \Taxmod\WordPress\Admin\ListPage::button($label, '', false, 'submit', $label) . '</form>';
    }

    /**
     * @param non-empty-list<array<string, mixed>> $rows
     * @return array{0: string, 1: string} the details, and the buttons that submit them from wherever they stand (D-989)
     */
    private function group(array $rows, ?ModelGateway $model, Intake $intake, bool $inBox = false): array
    {
        $proposal = self::merged($rows);
        $existing = $model === null ? null : self::existing($model, $proposal);
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $sources = Sources::all();
        $labels = array_unique(array_map(static fn (array $row): string => isset($sources[$row['source']]) ? $sources[$row['source']]->label() : (string) $row['source'], $rows));

        $html = '<div class="taxmod-inbox-group"><h4 class="taxmod-inbox-group-title">' . esc_html(trim($proposal->platform . ' ' . $proposal->orderNumber))
            . ' <small>· ' . esc_html(implode(', ', $labels)) . ' · ' . esc_html(self::kindLabel($proposal->kind)) . '</small></h4>'
            . ($inBox && count($rows) === 1 ? '' : self::timeline($rows, false));

        if ($existing instanceof WP_Error) {
            $html .= '<p class="notice notice-error inline">' . esc_html($existing->get_error_message()) . '</p>';
            $existing = null;
        } elseif ($existing instanceof ExistingOrder) {
            /* translators: %d: record id */
            $html .= '<p><strong>' . esc_html(sprintf(__('Already in the model: record %d.', 'taxmod'), $existing->recordId)) . '</strong></p>';
        }

        $verdict = $intake->decide(self::leadSource($rows), $proposal, $existing);
        $canTake = $model?->side($proposal) !== null && in_array($verdict, [IntakeVerdict::Update, IntakeVerdict::NewOrder], true);

        $form = 'taxmod-inbox-group-' . $ids[0];
        $html .= '<form method="post" id="' . esc_attr($form) . '" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="proposals" value="' . esc_attr(implode(',', $ids)) . '">'
            . wp_nonce_field(self::nonceAction($ids), '_wpnonce', true, false);

        if ($verdict === IntakeVerdict::NewOrder) {
            $html .= $this->lines($proposal, $canTake) . '<p>' . esc_html(sprintf(
                /* translators: 1: shipping, 2: total, 3: currency */
                __('Shipping %1$s · total %2$s %3$s', 'taxmod'),
                $proposal->shippingCost ?? '–',
                $proposal->total ?? '–',
                $proposal->currency
            )) . '</p>';

            if ($model !== null && $model->side($proposal) === null) {
                $html .= '<p>' . esc_html__('Sales cannot be taken over — set the sale targets in the «Import» tab.', 'taxmod') . '</p>';
            }
        } else {
            $html .= '<p>' . esc_html(self::verdictLabel($verdict, $proposal->kind)) . '</p>';

            // A payment compares no fields: its euro total beside the order's dollars would read as a conflict (D-1717).
            if ($verdict === IntakeVerdict::Update && $existing instanceof ExistingOrder && ! in_array($proposal->kind, [ProposalKind::Paid, ProposalKind::Surcharge], true)) {
                $html .= $this->differences($proposal, $existing, $canTake);
            }
        }

        if ($proposal->shippedDate !== null) {
            /* translators: %s: date the parcel was shipped */
            $html .= '<p>' . esc_html(sprintf(__('Shipped on %s', 'taxmod'), $proposal->shippedDate)) . '</p>';
        }

        if ($proposal->expectedDelivery !== null) {
            /* translators: 1: expected day, 2: hours of that day or nothing */
            $html .= '<p>' . esc_html(trim(sprintf(__('Expected on %1$s %2$s', 'taxmod'), $proposal->expectedDelivery, (string) $proposal->deliveryWindow))) . '</p>';
        }

        if ($proposal->shipper !== null) {
            /* translators: %s: who handed the parcel to the parcel service */
            $html .= '<p>' . esc_html(sprintf(__('Shipper: %s', 'taxmod'), $proposal->shipper)) . '</p>';
        }

        if ($proposal->trackingNumbers !== []) {
            /* translators: %s: tracking numbers */
            $html .= '<p>' . esc_html(sprintf(__('Tracking: %s', 'taxmod'), implode(', ', $proposal->trackingNumbers))) . '</p>';
        }

        if ($proposal->invoice !== null) {
            $paid = match ($proposal->invoice->paid) {
                true    => __('paid', 'taxmod'),
                false   => __('open', 'taxmod'),
                default => __('payment not stated', 'taxmod'),
            };
            /* translators: 1: invoice number, 2: paid / open, 3: how it was paid */
            $html .= '<p>' . esc_html(sprintf(__('Invoice %1$s: %2$s %3$s', 'taxmod'), $proposal->invoice->number, $paid, (string) $proposal->invoice->paymentMethod))
                . ($proposal->invoice->document === null ? '' : ' · ' . esc_html__('PDF in the document store', 'taxmod')) . '</p>';
        }

        // ⚠️ *His word of 2026-10-25: «Die Button möglichst immer rechts, Annehmen in der Tabelle» — the buttons stand in the
        // row and reach this form through `form=`, so the ticks in the details still go with them.*
        $buttons = ($canTake ? ListPage::button(__('Take', 'taxmod'), '', true, 'action', self::TAKE, $form) . ' ' : '')
            . ListPage::button(__('Discard', 'taxmod'), '', false, 'action', self::DISCARD, $form);

        return [$html . '</form></div>', $buttons];
    }

    /**
     * Model against source, field by field (D-964): an empty field is ticked, a conflict waits for his tick.
     */
    private function differences(OrderProposal $proposal, ExistingOrder $existing, bool $enabled): string
    {
        $differences = OrderComparison::between($proposal, $existing);
        // ⚠️ *Every item the source names, with what it knows of it — his wish of 2026-10-25: «im Grunde ist mir wichtig zu sehen,
        // welche Informationen für die Position zur Verfügung stehen». Empty item prices are filled, never chosen (D-986).*
        $fills = OrderComparison::lineFills($proposal, $existing);
        $titles = array_column(array_map(static fn (ExistingLine $line): array => [$line->recordId, $line->title], $existing->lines), 1, 0);
        $matched = [];

        foreach ($fills as $recordId => $index) {
            $matched[$index] = $titles[$recordId] ?? (string) $recordId;
        }

        $note = $proposal->lines === [] ? '' : $this->positions($proposal, $matched);

        if ($differences === []) {
            return $note;
        }

        // Stefan 21.12. «gleiche Darstellung = gleicher Baustein»: the shared plain grid.
        $rows = [];

        foreach ($differences as $role => $side) {
            $rows[] = ['<input type="checkbox" name="fields[]" value="' . esc_attr($role) . '"' . checked(! $side['conflict'], true, false) . disabled($enabled, false, false)
                . ' aria-label="' . esc_attr(self::fieldLabel($role)) . '">', esc_html(self::fieldLabel($role)) . ($side['conflict'] ? ' <strong>≠</strong>' : ''),
                esc_html($side['model'] ?? '–'), esc_html($side['source'])];
        }

        return \Taxmod\WordPress\Admin\Table::plain([[__('Take', 'taxmod')], [__('Field', 'taxmod')], [__('Model', 'taxmod')], [__('Source', 'taxmod')]], $rows, '', 'taxmod-space-below-half') . $note;
    }

    /**
     * The source's items as a table: price each, line total and the landed price with shipping and fees spread over the
     * items (D-933), each and in total. `$matched` names the purchase in the model whose empty prices an item fills.
     *
     * @param array<int, string> $matched line index => purchase title in the model
     */
    private function positions(OrderProposal $proposal, array $matched, ?bool $pick = null): string
    {
        $landed = ChangeListBuilder::landedUnitPrices($proposal);
        $currency = ' ' . $proposal->currency;
        $amount = static fn (?string $value): string => $value === null ? '–' : $value . $currency;
        $times = static function (?string $each, ?float $quantity): ?string {
            $units = Money::toUnits($each);

            return $units === null || $quantity === null ? null : Money::format((int) round($units * $quantity));
        };

        // Stefan 21.12. «gleiche Darstellung = gleicher Baustein»: the shared plain grid.
        $number  = \Taxmod\WordPress\Draw\GridMarkup::NUMBER;
        $columns = [...($pick === null ? [] : [[__('Take', 'taxmod')]]), [__('Item', 'taxmod')], ...($matched === [] ? [] : [[__('Fills in the model', 'taxmod')]]),
            [__('Quantity', 'taxmod'), $number], [__('Price each', 'taxmod'), $number], [__('Line total', 'taxmod'), $number],
            [__('Landed each (with shipping and fees)', 'taxmod'), $number], [__('Landed total', 'taxmod'), $number], [__('Article no.', 'taxmod')]];
        $rows    = [];

        foreach ($proposal->lines as $index => $line) {
            $rows[] = [
                ...($pick === null ? [] : ['<input type="checkbox" name="lines[]" value="' . esc_attr((string) $index) . '" checked' . disabled($pick, false, false) . ' aria-label="' . esc_attr($line->title) . '">']),
                esc_html($line->title),
                ...($matched === [] ? [] : [esc_html($matched[$index] ?? '–')]),
                esc_html($line->quantity === null ? '–' : (string) $line->quantity),
                esc_html($amount($line->unitPrice)),
                esc_html($amount($times($line->unitPrice, $line->quantity))),
                esc_html($amount($landed[$index] ?? null)),
                esc_html($amount($times($landed[$index] ?? null, $line->quantity))),
                esc_html((string) $line->articleNumber),
            ];
        }

        return \Taxmod\WordPress\Admin\Table::plain($columns, $rows, '', 'taxmod-space-y-half');
    }

    /** When a message came: as the source received it, else when the inbox filed it. */
    /**
     * Every message, oldest first, as one numbered list: when, order, what it says (D-970, D-980).
     *
     * @param list<array<string, mixed>> $rows
     */
    private static function timeline(array $rows, bool $withOrder): string
    {
        usort($rows, static fn (array $a, array $b): int => [self::when($a), (int) $a['id']] <=> [self::when($b), (int) $b['id']]);
        $items = '';

        foreach ($rows as $row) {
            $evidence = (array) json_decode((string) ($row['evidence'] ?? ''), true);
            $step = OrderProposal::fromArray((array) json_decode((string) $row['proposal'], true));
            $parts = [substr(self::when($row), 0, 16), Sources::find((string) $row['source'])?->label() ?? (string) $row['source']];

            if ($withOrder) {
                $parts[] = $step->orderNumber;
            }

            $parts[] = self::kindLabel($step->kind);

            // ⚠️ *A shipping mail without a tracking number (Amazon) still says when; without it the box read «ordered» only.*
            if ($step->kind === ProposalKind::Shipped && $step->shippedDate !== null) {
                /* translators: %s: date the parcel was shipped */
                $parts[] = sprintf(__('on %s', 'taxmod'), $step->shippedDate);
            }

            if ($step->trackingNumbers !== []) {
                /* translators: %s: tracking numbers */
                $parts[] = sprintf(__('tracking %s', 'taxmod'), implode(', ', $step->trackingNumbers));
            }

            $parts = [...$parts, ...array_filter(array_map('strval', array_intersect_key($evidence, array_flip(['subject', 'sender']))))];
            $items .= '<li><small>' . esc_html(implode(' · ', array_filter($parts, static fn (string $part): bool => $part !== ''))) . '</small></li>';
        }

        return '<ol class="taxmod-inbox-timeline">' . $items . '</ol>';
    }

    /** An invoice without an amount of its own takes the order total the group read (D-1024). */
    private static function withTotal(OrderProposal $step, OrderProposal $group): OrderProposal
    {
        return $step->total !== null ? $step : OrderProposal::fromArray(['total' => $group->total] + $step->toArray());
    }

    /** The proposal as the order it creates: tracking and delivery follow as steps of their own (D-980). */
    private static function withoutStatus(OrderProposal $proposal): OrderProposal
    {
        return OrderProposal::fromArray(['tracking' => []] + $proposal->toArray());
    }

    private static function when(array $row): string
    {
        return (string) (($row['received_at'] ?? '') !== '' && $row['received_at'] !== null ? $row['received_at'] : $row['created_at']);
    }

    /**
     * The day a status step of this message happened, or null: an order export filed today did not ship or arrive today
     * (D-1250/A8, D-1350).
     *
     * @param array<string, mixed> $row `mixed`: a row of the inbox table
     */
    private static function dated(array $row, ?string $named): ?string
    {
        $evidence = (array) json_decode((string) ($row['evidence'] ?? ''), true);

        return StatusDate::of($named, isset($row['received_at']) ? (string) $row['received_at'] : null, (string) $row['created_at'],
            ! empty($evidence[StatusDate::ARCHIVE]));
    }

    private static function fieldLabel(string $role): string
    {
        return match ($role) {
            'platform'      => __('Platform', 'taxmod'),
            'merchant'      => __('Merchant', 'taxmod'),
            'ordered_at'    => __('Ordered on', 'taxmod'),
            'shipping_cost' => __('Shipping', 'taxmod'),
            'fees'          => __('Fees', 'taxmod'),
            'total'         => __('Total', 'taxmod'),
            default         => $role,
        };
    }

    private function lines(OrderProposal $proposal, bool $enabled): string
    {
        return $this->positions($proposal, [], $enabled);
    }

    public function handleFetch(): void
    {
        $source = $this->postedSource(self::FETCH);

        if (! $source instanceof FetchingSource) {
            $this->finish(__('This source cannot fetch.', 'taxmod'));
        }

        try {
            /* translators: %d: number of proposals */
            $this->finish(sprintf(__('%d new proposals.', 'taxmod'), (new Inbox($this->table))->run($source)));
        } catch (\Throwable $failure) {
            $this->finish($failure->getMessage());
        }
    }

    public function handleFetchAll(): void
    {
        if (! current_user_can(InboxRights::PURCHASE)) {
            ListPage::fail(__('You cannot do this.', 'taxmod'));
        }

        ListPage::nonce(self::FETCH_ALL);

        /* translators: %d: number of proposals */
        $this->finish(sprintf(__('%d new proposals.', 'taxmod'), (new Inbox($this->table))->runAll()));
    }

    public function handleSearch(): void
    {
        $source = $this->postedSource(self::SEARCH);
        $text = isset($_POST['text']) ? sanitize_text_field(wp_unslash((string) $_POST['text'])) : '';

        if (! $source instanceof SearchingSource || $text === '') {
            $this->finish(__('Nothing to look for.', 'taxmod'));
        }

        try {
            /* translators: %d: number of proposals */
            $this->finish(sprintf(__('%d new proposals.', 'taxmod'), (new Inbox($this->table))->search($source, $text)));
        } catch (\Throwable $failure) {
            $this->finish($failure->getMessage());
        }
    }

    public function handleBacklog(): void
    {
        $source = $this->postedSource(self::BACKLOG);

        if (! $source instanceof BacklogSource || ! ModelGateway::available()) {
            $this->finish(__('This module has no backlog to sort.', 'taxmod'));
        }

        try {
            $result = (new Inbox($this->table))->runBacklog($source, new GatewayLookup(new ModelGateway(Targets::load())), self::BACKLOG_BUDGET);
            $this->finish(sprintf(
                /* translators: %d: number of proposals */
                __('Backlog: %d new proposals.', 'taxmod'),
                $result['filed']
            ) . ' ' . ($result['done'] ? __('The backlog is done.', 'taxmod') : __('More to sort — press the button again.', 'taxmod')));
        } catch (\Throwable $failure) {
            $this->finish($failure->getMessage());
        }
    }

    public function handleRestart(): void
    {
        $source = $this->postedSource(self::RESTART);

        if ($source === null) {
            $this->finish(__('No such module.', 'taxmod'));
        }

        try {
            /* translators: %d: number of proposals */
            $this->finish(sprintf(__('Started over; %d open proposals forgotten.', 'taxmod'), (new Inbox($this->table))->restart($source)));
        } catch (\Throwable $failure) {
            $this->finish($failure->getMessage());
        }
    }

    private function postedSource(string $action): ?ImportSource
    {
        if (! current_user_can(InboxRights::PURCHASE)) {
            ListPage::fail(__('You cannot do this.', 'taxmod'));
        }

        ListPage::nonce($action);

        return Sources::find(isset($_POST['source']) ? sanitize_key(wp_unslash((string) $_POST['source'])) : '');
    }

    public function handleDiscard(): void
    {
        $rows = $this->postedRows();

        foreach ($rows as $row) {
            $this->table->close((int) $row['id'], InboxStatus::Discarded);
            self::tellSource($row, InboxStatus::Discarded);
        }

        $this->finish(__('Discarded.', 'taxmod'));
    }

    /** The link that opens a handled row again — for the inbox and for a module's order page. */
    public static function reopenUrl(int $id): string
    {
        return wp_nonce_url(add_query_arg(['action' => self::REOPEN, 'row' => $id], admin_url('admin-post.php')), self::REOPEN . '-' . $id);
    }

    /**
     * The way back (D-1611) for what the run did without asking (Stefan 2026-12-26 «alles, was eindeutig ist … nicht mehr
     * erfragen»): a taken later payment is taken off the order again (same amount, same day's rate), a discarded or filed
     * question stands open again. The mail stays where the mailbox put it; the row is what counts.
     */
    public function handleReopen(): void
    {
        if (! current_user_can(InboxRights::PURCHASE)) {
            ListPage::fail(__('You cannot do this.', 'taxmod'));
        }

        $id = absint($_REQUEST['row'] ?? 0);
        ListPage::nonce(self::REOPEN . '-' . $id);
        $row = $this->table->handledRow($id);

        if ($row === null) {
            $this->finish(__('This row is open already or gone.', 'taxmod'));
        }

        $proposal = OrderProposal::fromArray((array) json_decode((string) $row['proposal'], true));

        if ($proposal->kind === ProposalKind::Surcharge && (string) $row['status'] === InboxStatus::Imported->value) {
            $root = new ModelGateway(Targets::load());
            $model = $root->side($proposal);
            $existing = self::existing($root, $proposal);
            $targets = $model?->writingTarget();

            if (! $existing instanceof ExistingOrder || $model === null || ! $targets instanceof \Taxmod\Core\Import\TargetModel) {
                $this->finish(__('The order of this later payment is not found; nothing was changed.', 'taxmod'));
            }

            $back = (new ChangeListBuilder($targets, new EcbRates()))->surcharge($existing, $proposal, true);
            $result = $back === [] ? [] : $model->write($back);

            if ($result instanceof WP_Error) {
                $this->finish($result->get_error_message());
            }
        }

        $this->table->reopenAsIs($id);
        $this->finish(__('Open again in the inbox.', 'taxmod'));
    }

    public function handleDiscardSelected(): void
    {
        if (! current_user_can(InboxRights::PURCHASE)) {
            ListPage::fail(__('You cannot do this.', 'taxmod'));
        }

        ListPage::nonce(self::DISCARD_SELECTED);
        $ids = [];

        foreach ((array) ($_POST['selected'] ?? []) as $group) {
            foreach (explode(',', sanitize_text_field(wp_unslash((string) $group))) as $id) {
                $ids[] = absint($id);
            }
        }

        $rows = $this->table->openRows(array_values(array_unique(array_filter($ids))));

        foreach ($rows as $row) {
            $this->table->close((int) $row['id'], InboxStatus::Discarded);
            self::tellSource($row, InboxStatus::Discarded);
        }

        /* translators: %d: number of proposals */
        $this->finish(sprintf(__('%d discarded.', 'taxmod'), count($rows)));
    }

    /**
     * Takes the selected orders, each with every line and only what the model leaves empty — as {@see AutoTake} does. A
     * box («;» between its orders) is taken in the order of its messages (D-980).
     */
    public function handleTakeSelected(): void
    {
        if (! current_user_can(InboxRights::PURCHASE)) {
            ListPage::fail(__('You cannot do this.', 'taxmod'));
        }

        ListPage::nonce(self::DISCARD_SELECTED);
        $taken = 0;
        $failed = [];

        foreach ((array) ($_POST['selected'] ?? []) as $selected) {
            foreach (explode(';', sanitize_text_field(wp_unslash((string) $selected))) as $group) {
                $rows = $this->table->openRows(array_values(array_unique(array_filter(array_map('absint', explode(',', $group))))));

                if ($rows === []) {
                    continue;
                }

                $result = $this->take($rows, null);
                $result === true ? $taken++ : $failed[] = $result;
            }
        }

        /* translators: %d: number of orders */
        $this->finish(trim(sprintf(__('%d taken.', 'taxmod'), $taken) . ' ' . implode(' ', array_unique($failed))));
    }

    public function handleTake(): void
    {
        $rows = $this->postedRows();
        $fields = array_values(array_intersect(array_map('sanitize_key', (array) ($_POST['fields'] ?? [])), OrderComparison::ROLES));
        $result = $this->take($rows, array_map('absint', (array) ($_POST['lines'] ?? [])), $fields);

        $this->finish($result === true ? __('Taken into the model.', 'taxmod') : $result);
    }

    /** Takes every order of one box, in the order their first messages came, every line of each (D-980). */
    public function handleTakeBox(): void
    {
        $rows = $this->postedRows();
        $byId = array_column($rows, null, 'id');
        $failed = [];

        foreach (explode(';', isset($_POST['groups']) ? sanitize_text_field(wp_unslash((string) $_POST['groups'])) : '') as $group) {
            $groupRows = array_values(array_filter(array_map(static fn (string $id): ?array => $byId[absint($id)] ?? null, explode(',', $group))));

            if ($groupRows === []) {
                continue;
            }

            $result = $this->take($groupRows, null);

            if ($result !== true) {
                $failed[] = $result;
            }
        }

        $this->finish($failed === [] ? __('Taken into the model.', 'taxmod') : implode(' ', array_unique($failed)));
    }

    /**
     * Takes one group into the model — by hand from the page, or by {@see AutoTake} with every line.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<int>|null $picked line indexes; `null` takes every line
     * @param list<string>|null $fields order fields taken from the source (D-964); `null` takes only what the model leaves empty
     * @return true|string true when written, otherwise why not
     */
    public function take(array $rows, ?array $picked, ?array $fields = null): true|string
    {
        // ⚠️ *D-1148: two people — or a person and AutoTake — taking the same message would both find no order and both create one.
        // So one take at a time, and inside it the rows are read again: what somebody else took in the meantime is no longer open.*
        try {
            return WriteLock::around('inbox', function () use ($rows, $picked, $fields): true|string {
                $ids  = array_map(static fn (array $row): int => (int) ($row['id'] ?? 0), $rows);
                $open = $ids === [] ? [] : $this->table->openRows($ids);

                if (count($open) < count(array_unique($ids))) {
                    return __('Somebody else took or discarded this message in the meantime. Nothing was written.', 'taxmod');
                }

                return $this->takeOpen($open, $picked, $fields);
            });
        } catch (ConcurrentChange $busy) {
            return $busy->getMessage();
        }
    }

    /**
     * @param list<array<string, mixed>> $rows still open, read inside the lock
     * @param list<int>|null $picked
     * @param list<string>|null $fields
     */
    private function takeOpen(array $rows, ?array $picked, ?array $fields): true|string
    {
        if ($rows === [] || ! ModelGateway::available()) {
            return __('Nothing taken.', 'taxmod');
        }

        $proposal = self::merged($rows);
        $root = new ModelGateway(Targets::load());
        $model = $root->side($proposal);

        if ($model === null) {
            return __('Sales cannot be taken over — set the sale targets in the «Import» tab.', 'taxmod');
        }

        $existing = self::existing($root, $proposal);

        if ($existing instanceof WP_Error) {
            return $existing->get_error_message();
        }

        $targets = $model->writingTarget();

        if ($targets instanceof WP_Error) {
            return $targets->get_error_message();
        }

        $verdict = (new Intake(Duties::load(), array_keys(Sources::all())))->decide(self::leadSource($rows), $proposal, $existing);
        $builder = new ChangeListBuilder($targets, new EcbRates());
        $label = Sources::find(self::leadSource($rows))?->label() ?? self::leadSource($rows);
        $origins = array_filter(array_map(static fn (array $row): string => (string) (((array) json_decode((string) ($row['evidence'] ?? ''), true))['origin'] ?? ''), $rows));
        /* translators: 1: source, 2: date */
        $originNote = $origins !== [] ? implode(' ', array_unique($origins)) : sprintf(__('Taken from the inbox (%1$s) on %2$s.', 'taxmod'), $label, \Taxmod\WordPress\Admin\ListPage::date(time()));
        // ⚠️ *Sein Wunsch vom 2026-10-23: «eine box mit allen updates in der reihenfolge wie sie aufgetreten sind … und dann
        // werden alle nacheinander eingespielt um das tracking zu haben» (D-980). The order itself comes from the merged
        // proposal; every status message after it is its own write, in the order it arrived, so the record's history shows
        // each step.*
        usort($rows, static fn (array $a, array $b): int => [self::when($a), (int) $a['id']] <=> [self::when($b), (int) $b['id']]);
        $written = [];
        $events = [];

        try {
            if ($verdict === IntakeVerdict::NewOrder) {
                $lines = $picked === null ? array_keys($proposal->lines) : array_values(array_intersect($picked, array_keys($proposal->lines)));
                $created = $model->write($builder->newOrder(SourcePictures::intoLibrary(self::withoutStatus($proposal)), $lines, $originNote));

                if ($created instanceof WP_Error) {
                    return $created->get_error_message();
                }

                $written = $created;
                $existing = new ExistingOrder((int) ($created['o'] ?? 0));
            } elseif ($verdict === IntakeVerdict::Update && $existing instanceof ExistingOrder && $proposal->kind === ProposalKind::Surcharge) {
                // Stefan 2026-12-23 «kommt on top auf den preis»: the later payment adds to the order's fees and total.
                $added = $builder->surcharge($existing, $proposal);
                $result = $added === [] ? [] : $model->write($added);

                if ($result instanceof WP_Error) {
                    return $result->get_error_message();
                }

                foreach ($rows as $row) {
                    $this->table->close((int) $row['id'], InboxStatus::Imported, []);
                    self::tellSource($row, InboxStatus::Imported);
                }

                return true;
            } elseif ($verdict === IntakeVerdict::Update && $existing instanceof ExistingOrder && $proposal->kind === ProposalKind::Paid) {
                // D-1717: the payment only sets the rate; its rows close as taken, nothing else of them is written.
                $paid = $builder->paid($existing, $proposal);
                $result = $paid === [] ? [] : $model->write($paid);

                if ($result instanceof WP_Error) {
                    return $result->get_error_message();
                }

                foreach ($rows as $row) {
                    $this->table->close((int) $row['id'], InboxStatus::Imported, []);
                    self::tellSource($row, InboxStatus::Imported);
                }

                return true;
            } elseif ($verdict === IntakeVerdict::Update && $existing instanceof ExistingOrder) {
                if (Duties::load()->allows(self::leadSource($rows), $proposal->platform, DutyRole::Orders, array_keys(Sources::all()))) {
                    $completed = $builder->completed($existing, $proposal, $fields ?? OrderComparison::fills($proposal, $existing));
                    $result = $completed === [] ? [] : $model->write($completed);

                    if ($result instanceof WP_Error) {
                        return $result->get_error_message();
                    }
                }
            } else {
                return self::verdictLabel($verdict);
            }

            $shippedDone = $verdict === IntakeVerdict::NewOrder && $proposal->shippedDate !== null;

            foreach ($rows as $row) {
                $step = OrderProposal::fromArray((array) json_decode((string) $row['proposal'], true));
                $changes = $builder->shipped($existing, $step->trackingNumbers);
                // D-1927: a message that names only some of the order's items, or items of another order in its parcel.
                $parcel = self::parcel($model, $step, $existing);
                $noneOfThis = $parcel !== null && ! $parcel['whole'] && $parcel['own'] === [];

                // The date the message names, else the day it came (his word: «datum wird aus der nachricht genommen»).
                if (! $shippedDone && ! $noneOfThis && $step->kind === ProposalKind::Shipped) {
                    $shippedOn = self::dated($row, $step->shippedDate);
                    $changes = $shippedOn === null ? $changes : [...$changes, ...$builder->shippedOn($existing, $shippedOn)];
                    $shippedDone = true;
                }

                $deliveredOn = $step->kind === ProposalKind::Delivered && ($existing->receivedAt === null || $existing->receivedAt === '')
                    && ($parcel === null || $parcel['whole'])
                    ? self::dated($row, null)
                    : null;

                if ($deliveredOn !== null) {
                    $changes = [...$changes, ...$builder->delivered($existing, $deliveredOn)];
                }

                // The announced day, its hours and the shipper (D-1131); the rows run oldest first, so a delay overwrites.
                if ($step->kind === ProposalKind::Shipped) {
                    $changes = [...$changes, ...$builder->announced($existing, $step)];
                }

                // ⚠️ *The order's status belongs to the stock process (D-1037, D-1038): the inbox only reports the event,
                // once everything is written. Without a listener nothing happens.*
                if (in_array($step->kind, [ProposalKind::Shipped, ProposalKind::Delivered], true) && $existing->recordId > 0) {
                    $kind = $step->kind === ProposalKind::Shipped ? 'shipped' : 'delivered';
                    // The stock process moves the status on and reads no date from it; an archive message has none (D-1350).
                    $on = self::dated($row, $step->kind === ProposalKind::Shipped ? $step->shippedDate : null) ?? '';
                    $channel = (string) ($row['source'] ?? '') === 'mail' ? 'mail' : 'api';
                    $reference = (string) ($step->externalId ?? $row['id']);
                    // A parcel holding only items of other orders says nothing about this one.
                    if (! $noneOfThis) {
                        $events[] = [$existing->recordId, $kind, $on, $channel, $reference, $parcel === null || $parcel['whole'] ? [] : $parcel['own']];
                    }

                    // D-1927: the purchases of other orders that came in this parcel; only these, never their whole order.
                    foreach ($parcel['foreign'] ?? [] as $other) {
                        $events[] = [$other['order']->recordId, $kind, $on, $channel, $reference, $other['lines']];
                    }
                }

                // An invoice is a record of its own, linked to the order (D-1024); its own write, it creates a record.
                $invoice = $builder->invoice($existing, $step->invoice === null ? $step : self::withTotal($step, $proposal), $originNote);

                if ($invoice !== []) {
                    $result = $model->write($invoice);

                    if ($result instanceof WP_Error) {
                        return $result->get_error_message();
                    }
                }

                if ($changes === [] && $invoice === []) {
                    continue;
                }

                $result = $changes === [] ? [] : $model->write($changes);

                if ($result instanceof WP_Error) {
                    return $result->get_error_message();
                }

                $existing = new ExistingOrder(
                    $existing->recordId,
                    array_values(array_unique([...$existing->trackingNumbers, ...$step->trackingNumbers])),
                    $deliveredOn ?? $existing->receivedAt,
                    $existing->counterparty,
                    $existing->orderDate,
                    $existing->title,
                    ($existing->values['shipper'] ?? '') === '' && $step->shipper !== null
                        ? ['shipper' => $step->shipper] + $existing->values
                        : $existing->values,
                    $existing->lines,
                    $step->invoice === null ? $existing->invoiceNumbers : [...$existing->invoiceNumbers, $step->invoice->number],
                );
            }
        } catch (DomainError $refused) {
            return $refused->getMessage();
        }

        foreach ($events as $event) {
            // D-1499: the core event; a listener throwing fails the take visibly, like any other refusal.
            \Taxmod\Core\Event\SharedListeners::dispatcher()->dispatch(new \Taxmod\Core\Event\OrderReported(...$event));
            // event bridge (D-1499): the action stays until every module listens to `OrderReported` and is live.
            do_action(self::STOCK_EVENT, ...$event);
        }

        foreach ($rows as $row) {
            $this->table->close((int) $row['id'], InboxStatus::Imported, $written);
            self::tellSource($row, InboxStatus::Imported);
        }

        return true;
    }

    /**
     * The module tab a group belongs to (D-1066): the tab of its lead source, or — for mails, which all come through one
     * source — the tab whose reader names the group's shop.
     *
     * @param non-empty-list<array<string, mixed>> $rows
     * @param array<string, array{source: string, reader: \Taxmod\Core\Import\Mail\OrderMailParser|null}> $tabs
     */
    public static function moduleOf(array $rows, array $tabs): ?string
    {
        $lead = self::leadSource($rows);
        $platform = mb_strtolower(self::merged($rows)->platform);

        foreach ($tabs as $key => $tab) {
            if ($tab['reader'] !== null && mb_strtolower($tab['reader']->shopName()) === $platform) {
                return $key;
            }
        }

        foreach ($tabs as $key => $tab) {
            if ($tab['source'] !== '' && $tab['source'] === $lead) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Whether a group would be taken as it stands — what {@see AutoTake} asks before it takes.
     *
     * @param list<array<string, mixed>> $rows
     */
    public static function takeable(array $rows): bool
    {
        if ($rows === [] || ! ModelGateway::available()) {
            return false;
        }

        $proposal = self::merged($rows);

        // D-1611: a row he opened again by hand is not taken by the run.
        if (InboxTable::byHand($rows)) {
            return false;
        }

        $root = new ModelGateway(Targets::load());

        // ⚠️ *A later payment is found by shop and weeks alone. Stefan 2026-12-26 «alles, was eindeutig ist, möchten wir nicht mehr
        // erfragen»: taken by itself only while exactly one order of its shop lies in those weeks and it is the row's order;
        // otherwise it waits for his click, the cockpit and the goods-in «!» show it.*
        if ($proposal->kind === ProposalKind::Surcharge) {
            $paid = OrderProposal::fromArray(['kind' => ProposalKind::Paid->value] + $proposal->toArray());

            $day = substr((string) $proposal->orderDate, 0, 10);
            $since = $day === '' ? '' : wp_date('Y-m-d 00:00:00', (int) strtotime($day . ' -' . \Taxmod\Core\Import\LooseMatch::SURCHARGE_DAYS . ' days'));

            if (! $root->surchargeOrder($paid) instanceof ExistingOrder || ! $root->surchargeUnique() || $root->surchargeNumber() !== $proposal->orderNumber
                || $day === '' || (new InboxTable())->hasOpenOrderOf($proposal->platform, $since, $day . ' 23:59:59')) {
                return false;
            }
        }
        $model = $root->side($proposal);
        $existing = $model === null ? null : self::existing($root, $proposal);

        if ($model === null || $existing instanceof WP_Error) {
            return false;
        }

        $verdict = (new Intake(Duties::load(), array_keys(Sources::all())))->decide(self::leadSource($rows), $proposal, $existing);

        // ⚠️ *A conflict is his choice (D-964); the run leaves that group for the page.*
        if ($verdict === IntakeVerdict::Update && $existing instanceof ExistingOrder && OrderComparison::blocksAutoTake($proposal, $existing)) {
            return false;
        }

        return in_array($verdict, [IntakeVerdict::Update, IntakeVerdict::NewOrder], true);
    }

    /** @return list<array<string, mixed>> */
    private function postedRows(): array
    {
        if (! current_user_can(InboxRights::PURCHASE)) {
            ListPage::fail(__('You cannot do this.', 'taxmod'));
        }

        $ids = array_values(array_filter(array_map('absint', explode(',', isset($_POST['proposals']) ? sanitize_text_field(wp_unslash((string) $_POST['proposals'])) : ''))));
        ListPage::nonce(self::nonceAction($ids));

        return $this->table->openRows($ids);
    }

    /** @param array<string, mixed> $row */
    private static function tellSource(array $row, InboxStatus $status): void
    {
        $source = Sources::find((string) $row['source']);

        if ($source instanceof ResolvingSource) {
            $source->resolved((array) json_decode((string) ($row['evidence'] ?? ''), true), $status);
        }
    }

    /**
     * D-1927: which purchases a shipping or delivery message covers — null where it cannot tell (no items, no number, a
     * new order), and the whole order is meant as before.
     *
     * @return array{own: list<int>, whole: bool, foreign: array<int, array{order: ExistingOrder, lines: list<int>}>}|null
     */
    private static function parcel(ModelGateway $model, OrderProposal $step, ExistingOrder $existing): ?array
    {
        if (! in_array($step->kind, [ProposalKind::Shipped, ProposalKind::Delivered], true) || $step->lines === [] || $step->numberMissing
            || $existing->recordId <= 0 || $existing->lines === []) {
            return null;
        }

        $others = $model->openOrdersOf($step->platform, $existing->recordId);

        return ParcelLines::split($step, $existing, $others instanceof WP_Error ? [] : $others);
    }

    /** @param ModelGateway $model the gateway of the orders; a sale is looked up on its own side */
    private static function existing(ModelGateway $model, OrderProposal $proposal): ExistingOrder|WP_Error|null
    {
        $side = $model->side($proposal);

        if ($side === null) {
            return null;
        }

        return $proposal->numberMissing ? $side->findLoose($proposal) : $side->findOrder($proposal->platform, $proposal->orderNumber);
    }

    /** @param non-empty-list<array<string, mixed>> $rows */
    private static function merged(array $rows): OrderProposal
    {
        $proposal = static fn (array $row): OrderProposal => OrderProposal::fromArray((array) json_decode((string) $row['proposal'], true));
        $lead = self::leadSource($rows);
        $leading = array_values(array_filter($rows, static fn (array $row): bool => (string) $row['source'] === $lead));
        $all = ProposalGroup::merge(array_map($proposal, $rows));

        // ⚠️ *D-994: the order's data come from the source responsible for orders (the API is the truth, D-950); the others
        // add their tracking numbers, and their messages still count one by one as steps (D-980).*
        if (count($leading) === count($rows) || ! Duties::load()->allows($lead, $all->platform, DutyRole::Orders, array_keys(Sources::all()))) {
            return $all;
        }

        return OrderProposal::fromArray(['tracking' => $all->trackingNumbers] + ProposalGroup::merge(array_map($proposal, $leading))->toArray());
    }

    /**
     * Whose word decides for a group of several sources (D-994): the one responsible for new orders of the platform,
     * else the one for its status, else the first.
     *
     * @param non-empty-list<array<string, mixed>> $rows
     */
    private static function leadSource(array $rows): string
    {
        $sources = array_values(array_unique(array_map(static fn (array $row): string => (string) $row['source'], $rows)));

        if (count($sources) === 1) {
            return $sources[0];
        }

        $platform = OrderProposal::fromArray((array) json_decode((string) $rows[0]['proposal'], true))->platform;
        $duties = Duties::load();
        $active = array_keys(Sources::all());

        foreach ([DutyRole::Orders, DutyRole::Status] as $role) {
            foreach ($sources as $source) {
                if ($duties->allows($source, $platform, $role, $active)) {
                    return $source;
                }
            }
        }

        return $sources[0];
    }

    /**
     * Closes a group that can only be discarded (D-994): its order is in the model and it brings nothing that source may
     * write. The source learns it as taken, so the mail module moves the mail on.
     *
     * @param non-empty-list<array<string, mixed>> $rows
     */
    public function settle(array $rows, ModelGateway $model, Intake $intake): bool
    {
        // D-1611: a row he opened again by hand waits for his click; the run neither closes nor discards it again.
        if (InboxTable::byHand($rows)) {
            return false;
        }

        $proposal = self::merged($rows);
        $existing = self::existing($model, $proposal);

        // ⚠️ *A shop's question writes nothing, yet it must stay until he discards it — closing it as «nothing new» took the «!»
        // and the mail with it (F32; JLC's question of 2026-12, Stefan 2026-12-23 «ist gar nicht in unser Tax reingekommen»).*
        if ($proposal->kind === ProposalKind::Other && ! $proposal->numberMissing && $existing instanceof ExistingOrder) {
            // Stefan 2026-12-26 «verschiedene, die vielleicht schon verfallen sind, weil der Status … schon aktueller ist, dann sollen
            // die auch verworfen werden»: a newer step of the same order already taken answers the question; it is discarded.
            // An order already received has no open question left either (2027-01-01: AliExpress mails of delivered orders stayed).
            if (($existing->receivedAt === null || trim($existing->receivedAt) === '') && ! $this->table->newerStepTaken($proposal->orderNumber, self::when($rows[0]))) {
                return false;
            }

            foreach ($rows as $row) {
                $this->table->close((int) $row['id'], InboxStatus::Discarded);
                self::tellSource($row, InboxStatus::Discarded);
            }

            return true;
        }

        if ($existing === null && $this->laterPayment($rows, $model, $proposal)) {
            return true;
        }

        if ($existing === null && self::orphanedNotices($rows)) {
            foreach ($rows as $row) {
                $this->table->close((int) $row['id'], InboxStatus::Discarded);
                self::tellSource($row, InboxStatus::Discarded);
            }

            return true;
        }

        if (! $existing instanceof ExistingOrder || ! in_array($intake->decide(self::leadSource($rows), $proposal, $existing), [IntakeVerdict::Nothing, IntakeVerdict::NotResponsible], true)) {
            return false;
        }

        foreach ($rows as $row) {
            $this->table->close((int) $row['id'], InboxStatus::Imported, []);
            self::tellSource($row, InboxStatus::Imported);
        }

        return true;
    }

    /** How long a payment waits for its order before it counts as a later payment for an older one: an API brings orders every few hours. */
    private const LATER_PAYMENT_HOURS = 24;

    /**
     * A payment no order of its days matches, once it waited {@see self::LATER_PAYMENT_HOURS} hours, becomes a later payment
     * for the newest order of its shop placed weeks before (JLC asked and charged again, Stefan 2026-12-23): the row is
     * rewritten to kind «surcharge» with that order's number, stays open for his click and shows in the cockpit.
     *
     * @param non-empty-list<array<string, mixed>> $rows
     */
    private function laterPayment(array $rows, ModelGateway $model, OrderProposal $proposal): bool
    {
        if (count($rows) !== 1 || $proposal->kind !== ProposalKind::Paid
            || self::when($rows[0]) > wp_date('Y-m-d H:i:s', time() - self::LATER_PAYMENT_HOURS * HOUR_IN_SECONDS)) {
            return false;
        }

        $order = $model->surchargeOrder($proposal);
        $number = $model->surchargeNumber();

        if (! $order instanceof ExistingOrder || $number === '') {
            return false;
        }

        $this->table->rewrite((int) $rows[0]['id'], OrderProposal::fromArray(['kind' => ProposalKind::Surcharge->value, 'order_number' => $number, 'number_missing' => false] + $proposal->toArray()));

        return true;
    }

    /**
     * ⚠️ *A parcel notice names only a tracking number (D-1017); when no order has brought that number within
     * {@see self::orphanDays()} days, none will, and the box would wait forever with «Nothing to take». Stefan, 2026-11-01:
     * «die liegen unbearbeitet in der inbox», then «7 tage einstellbar wäre richtig» (D-1065). A payment whose order never
     * came (eBay, AliExpress …) goes the same way (D-1717).*
     *
     * @param list<array<string, mixed>> $rows
     */
    private static function orphanedNotices(array $rows): bool
    {
        $before = wp_date('Y-m-d H:i:s', time() - self::orphanDays() * DAY_IN_SECONDS);

        foreach ($rows as $row) {
            $step = OrderProposal::fromArray((array) json_decode((string) $row['proposal'], true));

            if (! $step->numberMissing || ! in_array($step->kind, [ProposalKind::Shipped, ProposalKind::Delivered, ProposalKind::Paid], true) || self::when($row) > $before) {
                return false;
            }
        }

        return $rows !== [];
    }

    public static function orphanDays(): int
    {
        return max(1, (int) get_option(self::ORPHAN_DAYS_OPTION, self::ORPHAN_DAYS_DEFAULT));
    }

    /** @param list<int> $ids */
    private static function nonceAction(array $ids): string
    {
        sort($ids);

        return 'taxmod_inbox_' . implode('-', $ids);
    }

    private function finish(string $message): never
    {
        set_transient(self::NOTICE . get_current_user_id(), $message, 60);
        // ⚠️ *Back to where the button stood: the inbox, or the module's configuration tab (D-990).*
        wp_safe_redirect(wp_get_referer() ?: add_query_arg(['page' => self::PAGE], admin_url('admin.php')));
        exit;
    }

    private function notice(): string
    {
        return self::pendingNotice();
    }

    private static function orderMissingLabel(): string
    {
        return __('Order missing: the model has no order with this number yet.', 'taxmod');
    }

    private static function verdictLabel(IntakeVerdict $verdict, ?ProposalKind $kind = null): string
    {
        if ($verdict === IntakeVerdict::Update && $kind === ProposalKind::Surcharge) {
            return __('A later payment: its amount is added on top of the order\'s fees and total.', 'taxmod');
        }

        if ($verdict === IntakeVerdict::Update && $kind === ProposalKind::Paid) {
            return __('Sets the exchange rate of the order from the amount paid; the amounts stay as they are.', 'taxmod');
        }

        return match ($verdict) {
            IntakeVerdict::NewOrder       => __('A new order.', 'taxmod'),
            IntakeVerdict::Update         => __('Updates the order in the model: tracking or delivery.', 'taxmod'),
            IntakeVerdict::Nothing        => __('Nothing to take: the order is in the model already, or there is no order to add this to.', 'taxmod'),
            IntakeVerdict::NotResponsible => __('Another module is responsible for this platform (see the duty table in the Import tab).', 'taxmod'),
        };
    }

    public static function kindLabel(ProposalKind $kind): string
    {
        return match ($kind) {
            ProposalKind::Ordered   => __('order', 'taxmod'),
            ProposalKind::Shipped   => __('shipped', 'taxmod'),
            ProposalKind::Delivered => __('delivered', 'taxmod'),
            ProposalKind::Cancelled => __('cancelled', 'taxmod'),
            ProposalKind::Refunded  => __('refunded', 'taxmod'),
            ProposalKind::Invoice   => __('invoice', 'taxmod'),
            ProposalKind::Sold      => __('sold', 'taxmod'),
            ProposalKind::Paid      => __('paid', 'taxmod'),
            ProposalKind::Surcharge => __('later payment', 'taxmod'),
            ProposalKind::NoReceipt => __('no receipt', 'taxmod'),
            ProposalKind::Other     => __('other', 'taxmod'),
        };
    }
}
