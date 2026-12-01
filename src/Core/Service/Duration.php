<?php declare(strict_types=1);

namespace Taxmod\Core\Service;

use Taxmod\Core\Exception\NotADuration;

/**
 * A time typed or shown as a person reads it — «1:30», «90 min», «1,5 h» — turned into the base unit and back (D-1612). The
 * factors come from the model's own units (their conversion to the base unit), never from here.
 *
 * ```mermaid
 * flowchart LR
 *   T["«1:30» · «90 min» · «1,5 h» · «45»"] -->|"unit factors of the field"| S["seconds (base unit)"]
 *   S --> C["«1:30 h»"]
 * ```
 *
 * ⚠️ *A bare number is minutes, as the completion of a build order already reads it («Minuten, z. B. 12 oder 7,5»).*
 *
 * ⚠️ *The clock «1:30:05» is a notation of seconds, not a unit (Stefan 2026-12-01 14:53: «wie ne Uhr … stunden minuten sekunden,
 * … schwer für den Benutzer, das immer in Sekunden umrechnen zu müssen»): it is read and shown wherever the base unit is the second,
 * whether or not the model has units for minutes and hours. «90 min», «1,5 h» still go through those units.*
 *
 * @see docs/NewConcept/90-decision-log.md D-1612
 */
final class Duration
{
    public const HOURS   = 'h';
    public const MINUTES = 'min';
    public const SECONDS = 's';

    /** Seconds in a minute and an hour — the clock's notation, not a unit conversion. */
    private const MINUTE = 60.0;
    private const HOUR   = 3600.0;

    /** @param array<string, float> $factors unit symbol → factor to the base unit, e.g. ['s' => 1, 'min' => 60, 'h' => 3600] */
    public function __construct(private readonly array $factors)
    {
    }

    /** @return float in the base unit; empty text is null (nothing typed) */
    public function parse(string $typed): ?float
    {
        $text = trim(str_replace(',', '.', $typed));

        if ($text === '') {
            return null;
        }

        if (preg_match('/^(\d+):([0-5]?\d)(?::([0-5]?\d))?(?:\s*h)?$/u', $text, $clock) === 1) {
            return ((float) $clock[1] * self::HOUR + (float) $clock[2] * self::MINUTE + (float) ($clock[3] ?? 0)) * $this->second($typed);
        }

        if (preg_match('/^\d+(?:\.\d+)?$/', $text) === 1) {
            return (float) $text * self::MINUTE * $this->second($typed);
        }

        if (preg_match_all('/(\d+(?:\.\d+)?)\s*([^\d\s.]+)/u', $text, $terms, PREG_SET_ORDER) === 0
            || self::bare(implode('', array_column($terms, 0))) !== self::bare($text)) {
            throw NotADuration::typed($typed);
        }

        $total = 0.0;

        foreach ($terms as [, $number, $symbol]) {
            $total += (float) $number * $this->factor($symbol, $typed);
        }

        return $total;
    }

    /** «1:05:30» — hours, minutes, seconds; where the field has no second, the number in its base unit. */
    public function shown(float $base): string
    {
        if (! $this->hasSecond()) {
            return KeyValues::normal(number_format(max(0.0, $base), 2, '.', '')) . ' ' . (array_search(1.0, $this->factors, true) ?: '');
        }

        $seconds = (int) floor(max(0.0, $base));

        return sprintf('%d:%02d:%02d', intdiv($seconds, (int) self::HOUR), intdiv($seconds % (int) self::HOUR, (int) self::MINUTE), $seconds % (int) self::MINUTE);
    }

    private static function bare(string $text): string
    {
        return (string) preg_replace('/\s+/u', '', $text);
    }

    private function factor(string $symbol, string $typed): float
    {
        return $this->factors[$symbol] ?? throw NotADuration::typed($typed);
    }

    /** The base unit is the second: the clock is its notation. */
    private function hasSecond(): bool
    {
        return ($this->factors[self::SECONDS] ?? null) === 1.0;
    }

    private function second(string $typed): float
    {
        return $this->hasSecond() ? 1.0 : throw NotADuration::typed($typed);
    }
}
