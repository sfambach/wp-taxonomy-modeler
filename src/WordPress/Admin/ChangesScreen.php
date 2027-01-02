<?php declare(strict_types=1);

namespace Taxmod\WordPress\Admin;

use Taxmod\Core\Model\ActorKind;
use Taxmod\WordPress\Persistence\WpdbChangelog;
use Taxmod\WordPress\Plugin;

/**
 * The list of the latest changes, one row per change number, with «Undo» in the bulk bar and on each row (D-1410, step E).
 *
 * ⚠️ *The undo is the op `undo_act` of `taxmod/apply` — the same way, the same guard, the same answer as for an agent. A change
 * written over since is refused with the later change named; the message field says so (D-1254).*
 *
 * @see docs/NewConcept/90-decision-log.md D-1410
 */
final class ChangesScreen
{
    public const PAGE = 'taxmod-changes';

    public const ACTION = 'taxmod_undo_act';

    private const FORM = 'taxmod-changes-bulk';

    private const LIMIT = 200;

    /** The GET form the actor filter submits (D-1462: a choice asks at once). */
    private const FILTER_FORM = 'taxmod-changes-filter';

    private const ACTOR_PARAM = 'actor';

    /** Abhakliste 24 (2.0): the record or node whose acts the list shows. */
    private const OBJECT_PARAM = 'object';

    public static function boot(): void
    {
        add_action('admin_menu', static function (): void {
            add_submenu_page('taxmod', __('Changes', 'taxmod'), __('Changes', 'taxmod'), \Taxmod\WordPress\Rights::CONFIGURE, self::PAGE, static function (): void {
                echo (new self())->render(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() escapes its parts.
            });
        }, 21);
        add_action('admin_post_' . self::ACTION, static fn () => (new self())->handle());
    }

    public static function url(): string
    {
        return admin_url('admin.php?page=' . self::PAGE);
    }

    public function render(): string
    {
        $rows  = '';
        $actor  = self::actorAsked();
        $object = absint(wp_unslash((string) ($_GET[self::OBJECT_PARAM] ?? '')));

        foreach ($this->latest($actor, $object) as $act) {
            $rows .= $this->row($act);
        }

        if ($rows === '') {
            $rows = '<tr><td colspan="8">' . esc_html__('No changes yet.', 'taxmod') . '</td></tr>';
        }

        return Screen::list(__('Changes', 'taxmod'), [['html' => self::notice()
            . '<p class="description">' . esc_html__('Every change made through the modeller, its modules and agents has a number. «Undo» takes it back as a new change, which can itself be undone. A change that another one wrote over since is refused; take the later one back first.', 'taxmod') . '</p>'
            . '<form method="get" id="' . esc_attr(self::FILTER_FORM) . '" action="' . esc_url(admin_url('admin.php')) . '">'
            . '<input type="hidden" name="page" value="' . esc_attr(self::PAGE) . '"></form>'
            . Bar::bulk(self::FORM, self::ACTION, [self::ACTION => __('Undo', 'taxmod')], sprintf(/* translators: %d: number of changes */ _n('the latest %d change', 'the latest %d changes', self::LIMIT, 'taxmod'), self::LIMIT),
                ListPage::filters(self::FILTER_FORM, [[self::ACTOR_PARAM, self::actorChoices(), $actor, __('Actor', 'taxmod')]])
                . '<div class="alignleft actions"><label class="screen-reader-text" for="' . esc_attr(self::FILTER_FORM . '-object') . '">' . esc_html__('Record or node number', 'taxmod') . '</label>'
                . ListPage::field(\Taxmod\Core\Description\InputKind::Number, self::OBJECT_PARAM, $object > 0 ? (string) $object : '', ['form' => self::FILTER_FORM, 'id' => self::FILTER_FORM . '-object', 'min' => '1', 'placeholder' => __('Record or node no.', 'taxmod')]) . ' '
                . ListPage::button(__('Show its changes', 'taxmod'), '', false, '', '', self::FILTER_FORM) . '</div>', false)
            . Table::list([
                [__('No.', 'taxmod'), '6em'],
                [__('When', 'taxmod'), '11em'],
                [__('Who', 'taxmod'), '10em'],
                [__('Actor', 'taxmod'), '14em'],
                [__('What', 'taxmod')],
                [__('Rows', 'taxmod'), '5em'],
                [__('Status', 'taxmod'), '12em'],
            ], $rows)]]);
    }

    /** admin-post: undo the ticked changes, newest first, or one row's button on `act`. */
    public function handle(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::CONFIGURE)) {
            ListPage::fail(__('You cannot undo changes.', 'taxmod'));
        }

        ListPage::nonce(self::ACTION);

        $acts = isset($_REQUEST['act'])
            ? [absint(wp_unslash((string) $_REQUEST['act']))]
            : array_map('absint', (array) wp_unslash($_POST['selected'] ?? []));
        $acts = array_values(array_filter(array_unique($acts)));
        rsort($acts);

        ListPage::act(static function () use ($acts): string {
            $undone = [];

            // *Newest first: an older change is only free once the newer ones on the same rows are taken back.*
            foreach ($acts as $act) {
                $answer = wp_get_ability('taxmod/apply')?->execute(['changes' => [['op' => 'undo_act', 'act' => $act]], 'brief' => true]);

                if (is_wp_error($answer)) {
                    throw new \RuntimeException($answer->get_error_message());
                }

                $undone[] = $act;
            }

            return add_query_arg(['taxmod_undone' => implode(',', $undone)], wp_get_referer() ?: self::url());
        });
    }

    /** @return list<array<string, string|null>> */
    private function latest(string $actor, int $object): array
    {
        return WpdbChangelog::latestActs(self::LIMIT, $actor, $object);
    }

    /** The actor filter's value from the address, only one the list knows. */
    private static function actorAsked(): string
    {
        $asked = sanitize_key(wp_unslash((string) ($_GET[self::ACTOR_PARAM] ?? '')));

        return array_key_exists($asked, self::actorChoices()) ? $asked : '';
    }

    /** @return array<string, string> */
    private static function actorChoices(): array
    {
        // D-1658 (Design-Crawl 09.12.): alphabetically, «All» stays on top.
        return ['' => __('All actors', 'taxmod')] + \Taxmod\WordPress\Draw\SelectMarkup::ordered([
            ActorKind::Human->value           => __('Person', 'taxmod'),
            ActorKind::Ai->value              => __('AI', 'taxmod'),
            ActorKind::Process->value         => __('Process', 'taxmod'),
            WpdbChangelog::ACTOR_UNKNOWN      => __('Not recorded', 'taxmod'),
        ]);
    }

    /**
     * The actor of an act in words: the kind, the way it came and who confirmed it (D-1698).
     *
     * @param array<string, string|null> $act
     */
    private static function actor(array $act): string
    {
        $kind = ActorKind::tryFrom((string) $act['actor_kind']);

        // *Written before schema 61: no kind was recorded, and none is guessed now (D-296).*
        if ($kind === null) {
            return esc_html__('Not recorded', 'taxmod');
        }

        $html = esc_html(self::actorChoices()[$kind->value]);

        if ($act['actor_via'] !== null && $act['actor_via'] !== '') {
            $html .= '<br><span class="description">' . esc_html((string) $act['actor_via']) . '</span>';
        }

        if ($act['confirmed_by'] !== null) {
            $user  = get_userdata((int) $act['confirmed_by']);
            $html .= '<br><span class="description">' . esc_html(sprintf(/* translators: %s: name of a person */ __('confirmed by %s', 'taxmod'), $user === false ? '#' . $act['confirmed_by'] : $user->display_name)) . '</span>';
        } elseif ($kind === ActorKind::Ai) {
            $html .= '<br><span class="description">' . esc_html__('not confirmed by a person', 'taxmod') . '</span>';
        }

        return $html;
    }

    /** @param array<string, string|null> $act */
    private function row(array $act): string
    {
        $user   = $act['by_user'] === null ? false : get_userdata((int) $act['by_user']);
        $who    = $act['by_user'] === null ? __('the machine', 'taxmod') : ($user === false ? '#' . $act['by_user'] : $user->display_name);
        $status = $act['undone_by'] !== null
            ? sprintf(/* translators: %s: change number */ __('taken back by %s', 'taxmod'), $act['undone_by'])
            : '';
        // *A plain POST form (D-1408 updates the page in place); taken back already, the row offers nothing — its undo is the newer row.*
        $button = $act['undone_by'] !== null ? '' : self::undoButton((int) $act['act']);

        return ListPage::row(self::FORM, (string) $act['act'], [
            esc_html((string) $act['act']),
            esc_html((string) $act['at']),
            esc_html($who),
            self::actor($act),
            esc_html((string) $act['whats']),
            esc_html((string) $act['n']),
            esc_html($status),
        ], $button, '');
    }

    /**
     * Stefan 30.12. (Bedarf «Änderungen»): «Undo» for one act as a module's change list draws it — the same POST, guard and answer as
     * this page's rows, back to the page it was pressed on. '' for whoever may not undo.
     */
    public static function undoButton(int $act): string
    {
        if ($act <= 0 || ! current_user_can(\Taxmod\WordPress\Rights::CONFIGURE)) {
            return '';
        }

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="act" value="' . esc_attr((string) $act) . '">'
            . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . ListPage::button(__('Undo', 'taxmod'), icon: 'undo') . '</form>';
    }

    /** The message after «Undo» — public, so a module's change list shows it on its own page too (Stefan 30.12.). */
    public static function notice(): string
    {
        $undone = sanitize_text_field(wp_unslash((string) ($_GET['taxmod_undone'] ?? '')));

        if ($undone === '') {
            return '';
        }

        return '<div class="notice notice-success is-dismissible"><p>' . esc_html(sprintf(/* translators: %s: change numbers */ __('Taken back: %s. Each undo is a change of its own and can be undone in turn.', 'taxmod'), $undone)) . '</p></div>';
    }
}
