# Scheduling

What wakes the scheduled jobs and how the server cron's beat is judged ([D-1623](../../../docs/NewConcept/90-decision-log.md)).

- `CronClockMode` — WordPress / server cron + WordPress / server cron only.
- `ServerBeats` — the last calls of a server cron: median interval, «server only» allowed within 5 minutes, fall back after 3 silent beats.

Must not depend on WordPress; the edge is `Taxmod\WordPress\Scheduling\CronClock`.
