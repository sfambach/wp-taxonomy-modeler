<?php declare(strict_types=1);

namespace Taxmod\WordPress\Import;

use Taxmod\Core\Exception\ConcurrentChange;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Persistence\WriteLock;
use Taxmod\WordPress\Plugin;

/**
 * Hooks the import inbox into WordPress: its table, the «Inbox» page, the «Import» tab, the schedule that asks every five
 * minutes which fetching source is due and runs it (D-952, D-953). One run at a time: a run that finds the last one still
 * going leaves (konzept §3.7 «Sperre gegen doppelte Läufe»).
 *
 * @see docs/pakete/import/konzept.md §3.7
 */
final class ImportWiring
{
    public static function boot(string $file): void
    {
        register_activation_hook($file, InboxSchema::upgrade(...));
        register_deactivation_hook($file, static fn () => wp_clear_scheduled_hook(Inbox::SCHEDULE_HOOK));

        add_filter('cron_schedules', FetchInterval::withTick(...));
        add_action('admin_init', InboxSchema::upgrade(...));
        add_action('admin_init', static function (): void {
            // An installation from before the five-minute beat still has the hourly event; it is replaced once.
            if (wp_get_schedule(Inbox::SCHEDULE_HOOK) !== FetchInterval::TICK_SCHEDULE) {
                wp_clear_scheduled_hook(Inbox::SCHEDULE_HOOK);
                wp_schedule_event(time() + FetchInterval::TICK_SECONDS, FetchInterval::TICK_SCHEDULE, Inbox::SCHEDULE_HOOK);
            }
        });
        add_action(Inbox::SCHEDULE_HOOK, static function (): void {
            try {
                WriteLock::around('import_fetch', static function (): void {
                    InboxSchema::upgrade();
                    $inbox = new Inbox();
                    $ran = $inbox->runDue();

                    // The backlog and the automatic take keep their hourly pace; a fetch in between is taken at once.
                    if (! Inbox::hourPassed()) {
                        if ($ran > 0) {
                            AutoTake::run();
                        }

                        return;
                    }

                    // Before the take, so an order the backlog offers is taken in the same run (D-1421).
                    $inbox->sortBacklogs(Inbox::BACKLOG_STRETCH_SECONDS);
                    AutoTake::run();
                }, 0);
            } catch (ConcurrentChange) {
                // The previous run is still fetching; the next beat asks again.
            }
        });

        // F32: a module asks which of its orders have a shop's question waiting in the inbox; without this modeller the answer stays [].
        add_filter('taxmod_inbox_questions', static fn (mixed $answer, mixed $numbers): array => current_user_can(InboxRights::PURCHASE)
            ? (new InboxTable())->openQuestions(array_values((array) $numbers)) : [], 10, 2);

        // Stefan 28.12.2026: the inbox as a page of the logistics, head of «Einkauf & Wareneingang › Eingang».
        add_filter('taxmod_logistics_pages', InboxScreen::registerInLogistics(...));

        // The cockpit's red tile for a shop's question or a later payment waiting in the inbox (Stefan 2026-12-23).
        add_filter('taxmod_logistics_due_tiles', AttentionTile::add(...));

        // Priority 1: the shared «Import» tab stands before the tabs of the modules that feed it.
        add_filter(Plugin::CONFIG_TABS_FILTER, ImportTab::register(...), 1);
        MailReading::boot();
        Documents::boot();
        add_action('admin_menu', static function (): void {
            add_submenu_page('taxmod', __('Inbox', 'taxmod'), __('Inbox', 'taxmod'), InboxRights::PURCHASE, Plugin::INBOX_PAGE, static function (): void {
                // debug.log is off on the live site; a failure shows its text here instead of a white page.
                try {
                    print (new InboxScreen())->render();
                } catch (\Throwable $failure) {
                    print \Taxmod\WordPress\Admin\Screen::list(__('Inbox', 'taxmod'), [['html' => '<div class="notice notice-error"><p>' . esc_html(sprintf('%s: %s (%s:%d)', $failure::class,
                        $failure->getMessage(), basename($failure->getFile()), $failure->getLine())) . '</p></div>']]);
                }
            });
        }, 11);

        if (! Plugin::handlesAdminActions()) {
            return;
        }

        add_action('admin_post_' . InboxScreen::TAKE, static fn () => (new InboxScreen())->handleTake());
        add_action('admin_post_' . InboxScreen::TAKE_BOX, static fn () => (new InboxScreen())->handleTakeBox());
        add_action('admin_post_' . InboxScreen::DISCARD, static fn () => (new InboxScreen())->handleDiscard());
        add_action('admin_post_' . InboxScreen::DISCARD_SELECTED, static fn () => (new InboxScreen())->handleDiscardSelected());
        add_action('admin_post_' . InboxScreen::REOPEN, static fn () => (new InboxScreen())->handleReopen());
        add_action('admin_post_' . InboxScreen::TAKE_SELECTED, static fn () => (new InboxScreen())->handleTakeSelected());
        add_action('admin_post_' . InboxScreen::FETCH, static fn () => (new InboxScreen())->handleFetch());
        add_action('admin_post_' . InboxScreen::FETCH_ALL, static fn () => (new InboxScreen())->handleFetchAll());
        add_action('admin_post_' . InboxScreen::SEARCH, static fn () => (new InboxScreen())->handleSearch());
        add_action('admin_post_' . InboxScreen::BACKLOG, static fn () => (new InboxScreen())->handleBacklog());
        add_action('admin_post_' . InboxScreen::RESTART, static fn () => (new InboxScreen())->handleRestart());
    }
}
