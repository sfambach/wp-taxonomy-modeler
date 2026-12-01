# Scheduling

The clock of the scheduled jobs ([D-1623](../../../docs/NewConcept/90-decision-log.md)).

- `CronClock` — records each call of a server cron, removes WordPress's pseudo-cron under «server only», warns when that falls back, stores the choice from the settings.

Depends on WordPress (options, `wp_cron`). The rules — measured beat, «server only» allowed, fall back — are in `Taxmod\Core\Scheduling`.
