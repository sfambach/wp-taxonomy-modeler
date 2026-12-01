<?php declare(strict_types=1);

namespace Taxmod\Core\Scheduling;

/**
 * What wakes the scheduled jobs (D-1623): the page views of WordPress, a server cron beside them, or the server cron alone.
 *
 * @see docs/NewConcept/90-decision-log.md
 */
enum CronClockMode: string
{
    case WordPress = 'wordpress';
    case ServerAndWordPress = 'server_wordpress';
    case ServerOnly = 'server';

    /** Without a choice the server cron runs beside the page views, so a missing server cron loses nothing. */
    public static function fromStored(string $stored): self
    {
        return self::tryFrom($stored) ?? self::ServerAndWordPress;
    }

    public function viewsWakeJobs(): bool
    {
        return $this !== self::ServerOnly;
    }
}
