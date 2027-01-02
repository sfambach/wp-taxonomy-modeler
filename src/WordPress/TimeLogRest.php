<?php declare(strict_types=1);

namespace Taxmod\WordPress;

use Taxmod\Core\Exception\DomainError;
use Taxmod\Core\Exception\NotADuration;
use Taxmod\Core\Service\Duration;
use Taxmod\WordPress\Admin\ListPage;

/**
 * D-1629: ▶, ⏸ and «add» of the block «Zeiten» as one event each, like the stopwatch of a duration field (D-1628). The kind is the
 * step the record stands in, which only its module knows; without one nothing may start. The answer is the block drawn again.
 *
 * ```mermaid
 * flowchart LR
 *   B["▶ / ⏸ / add"] -->|"record, action, typed"| R["POST taxmod/v1/timelog"]
 *   R --> S{"step known?"}
 *   S -->|yes| W["TimeEntries: one act"] --> H["ListPage::timeLog again"]
 *   S -->|no| N["409"]
 *   D["🗑 entry"] --> X["TimeEntries::remove: one act"] --> H
 * ```
 *
 * Stefan 2026-12-18: every event may carry the entry's info («optionale Info dazu»); 🗑 at an entry's line takes it away.
 * Stefan 2026-12-30: ✓ at an entry's line sets its duration («reduzieren»), settled ones too where the module allows it.
 *
 * @see docs/NewConcept/90-decision-log.md D-1629
 */
final class TimeLogRest
{
    public const ROUTE = '/timelog';

    /** `apply_filters(KINDS_FILTER, [], $record)` → step key => word, in the module's order, for the rows of the block. */
    public const KINDS_FILTER = 'taxmod_time_kinds';

    /** The second and its everyday multiples: a notation of the stored seconds, not units of the model. */
    private const NOTATION = [Duration::SECONDS => 1.0, 'min' => 60.0, 'h' => 3600.0];

    public static function url(): string
    {
        return rest_url(StopwatchRest::ROUTES . self::ROUTE);
    }

    /** The block «Zeiten» of a record as it stands for the current user. */
    public static function block(int $record): string
    {
        $times = new TimeEntries();
        $kinds = apply_filters(self::KINDS_FILTER, [], $record);

        return ListPage::timeLog($record, is_array($kinds) ? array_map('strval', $kinds) : [], $times->logsOf([$record])[$record], TimeEntries::stepOf($record), get_current_user_id(), gmdate('Y-m-d H:i:s'));
    }

    public function registerRoutes(): void
    {
        register_rest_route(StopwatchRest::ROUTES, self::ROUTE, [
            'methods'             => \WP_REST_Server::CREATABLE,
            'permission_callback' => static fn (): bool => current_user_can(Rights::WRITE_DATA),
            'args'                => [
                'record' => ['type' => 'integer', 'required' => true, 'sanitize_callback' => 'absint'],
                'action' => ['type' => 'string', 'required' => true, 'enum' => ['start', 'stop', 'add', 'remove', 'change']],
                'typed'  => ['type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field'],
                'info'   => ['type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field'],
                'entry'  => ['type' => 'integer', 'default' => 0, 'sanitize_callback' => 'absint'],
            ],
            'callback'            => $this->answer(...),
        ]);
    }

    private function answer(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $record = absint($request->get_param('record'));
        $action = (string) $request->get_param('action');
        $typed  = (string) $request->get_param('typed');
        $info   = (string) $request->get_param('info');
        $person = get_current_user_id();
        $now    = gmdate('Y-m-d H:i:s');

        if (! TimeEntries::exists()) {
            return new \WP_Error('taxmod_no_timelog', __('This site has no time entries yet.', 'taxmod'), ['status' => 404]);
        }

        if (in_array($action, ['start', 'add'], true) && TimeEntries::stepOf($record) === '') {
            return new \WP_Error('taxmod_timelog_refused', __('The time may not run here now.', 'taxmod'), ['status' => 409]);
        }

        $times = new TimeEntries();

        try {
            $act = match ($action) {
                'start'  => $times->start($record, $person, $now, $info),
                'stop'   => $times->stop($record, $person, $now, $info),
                'remove' => $times->remove($record, absint($request->get_param('entry'))),
                'change' => $times->change($record, absint($request->get_param('entry')), (float) (new Duration(self::NOTATION))->parse($typed)),
                default  => $times->add($record, $person, (float) (new Duration(self::NOTATION))->parse($typed), null, $info),
            };
        } catch (NotADuration) {
            /* translators: %s: what was typed */
            return new \WP_Error('taxmod_not_a_duration', sprintf(__('«%s» is not a time this field understands. Examples: 1:30:00, 013000, 90 min, 1,5 h.', 'taxmod'), $typed), ['status' => 400]);
        } catch (DomainError $refused) {
            return new \WP_Error('taxmod_timelog_refused', $refused->getMessage(), ['status' => 409]);
        }

        return new \WP_REST_Response(['act' => $act, 'html' => self::block($record)]);
    }
}
