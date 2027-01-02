<?php declare(strict_types=1);

namespace Taxmod\WordPress;

use Taxmod\Core\Exception\DomainError;
use Taxmod\Core\Exception\NotADuration;
use Taxmod\Core\Service\Duration;

/**
 * D-1612, Stefan 2026-12-01 14:54 «sollte das nicht einfach ein Event sein, das geschickt wird»: ▶/⏸ of a duration field are an
 * event sent to the server, not a form and a new page. The server takes the moment and writes it (it counts, never the browser);
 * the answer is the new state, which the page shows without loading again.
 *
 * ```mermaid
 * flowchart LR
 *   B["▶/⏸ clicked"] -->|"record, field, start|stop, typed"| R["POST taxmod/v1/stopwatch"]
 *   R --> V{"module veto<br/>taxmod_stopwatch_allowed"}
 *   V -->|ok| W["typed time saved · start/stop · one act each"]
 *   W --> A["state: seconds, since, shown"] --> P["page updates the field"]
 * ```
 *
 * ⚠️ *A module says when its clock may run (a build order's test time only in «Test») through the filter; without an answer it may.*
 *
 * @see docs/NewConcept/90-decision-log.md D-1612
 */
final class StopwatchRest
{
    public const ROUTES = 'taxmod/v1';
    public const ROUTE  = '/stopwatch';

    /** `apply_filters(ALLOWED_FILTER, true, $record, $field, $start)` → true, or a message why not. */
    public const ALLOWED_FILTER = 'taxmod_stopwatch_allowed';

    public static function url(): string
    {
        return rest_url(self::ROUTES . self::ROUTE);
    }

    public function registerRoutes(): void
    {
        register_rest_route(self::ROUTES, self::ROUTE, [
            'methods'             => \WP_REST_Server::CREATABLE,
            'permission_callback' => static fn (): bool => current_user_can(Rights::WRITE_DATA),
            'args'                => [
                'record' => ['type' => 'integer', 'required' => true, 'sanitize_callback' => 'absint'],
                'field'  => ['type' => 'integer', 'required' => true, 'sanitize_callback' => 'absint'],
                'start'  => ['type' => 'boolean', 'required' => true],
                'typed'  => ['type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field'],
            ],
            'callback'            => $this->answer(...),
        ]);
    }

    private function answer(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $record = absint($request->get_param('record'));
        $field  = absint($request->get_param('field'));
        $start  = (bool) $request->get_param('start');
        $door   = new ModelDoor();

        if ($door->stopwatchPartner($field) === null) {
            return new \WP_Error('taxmod_no_stopwatch', __('This field has no stopwatch.', 'taxmod'), ['status' => 404]);
        }

        $allowed = apply_filters(self::ALLOWED_FILTER, true, $record, $field, $start);

        if ($allowed !== true) {
            return new \WP_Error('taxmod_stopwatch_refused', is_string($allowed) && $allowed !== '' ? $allowed : __('The stopwatch may not run here now.', 'taxmod'), ['status' => 409]);
        }

        $now  = gmdate('Y-m-d H:i:s');
        $acts = [];

        try {
            $acts[] = $door->putDuration($record, $field, (string) $request->get_param('typed'));
            $acts[] = $start ? $door->startStopwatch($record, $field, $now) : $door->stopStopwatch($record, $field, $now);
        } catch (NotADuration) {
            return new \WP_Error('taxmod_not_a_duration', sprintf(__('«%s» is not a time this field understands. Examples: 1:30:00, 013000, 90 min, 1,5 h.', 'taxmod'), (string) $request->get_param('typed')), ['status' => 400]);
        } catch (DomainError $refused) {
            return new \WP_Error('taxmod_stopwatch_refused', $refused->getMessage(), ['status' => 409]);
        }

        $state    = $door->stopwatchesOf([$record], $field)[$record];
        $running  = $state['since'] === null ? 0 : max(0, (int) strtotime($now . ' UTC') - (int) strtotime($state['since'] . ' UTC'));
        $duration = new Duration($door->durationUnits($field));

        return new \WP_REST_Response([
            'running' => $state['since'] !== null,
            'seconds' => $state['seconds'],
            'shown'   => $duration->shown($state['seconds']),
            'total'   => $state['seconds'] + $running,
            'acts'    => array_values(array_filter($acts)),
        ]);
    }
}
