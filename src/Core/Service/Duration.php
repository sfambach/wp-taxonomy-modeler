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
 * @see docs/NewConcept/90-decision-log.md D-1612
 */
final class Duration
{
    public const HOURS   = 'h';
    public const MINUTES = 'min';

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
            return (float) $clock[1] * $this->factor(self::HOURS, $typed) + (float) $clock[2] * $this->factor(self::MINUTES, $typed)
                + (isset($clock[3]) ? (float) $clock[3] * $this->baseOf($typed) : 0.0);
        }

        if (preg_match('/^\d+(?:\.\d+)?$/', $text) === 1) {
            return (float) $text * $this->factor(self::MINUTES, $typed);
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

    /** «1:05 h» where the field knows hours and minutes; otherwise the number in the base unit. */
    public function shown(float $base): string
    {
        if (! isset($this->factors[self::HOURS], $this->factors[self::MINUTES])) {
            return KeyValues::normal(number_format(max(0.0, $base), 2, '.', '')) . ' ' . (array_search(1.0, $this->factors, true) ?: '');
        }

        $minutes = (int) floor(max(0.0, $base) / $this->factors[self::MINUTES]);
        $perHour = (int) round($this->factors[self::HOURS] / $this->factors[self::MINUTES]);

        return sprintf('%d:%02d h', intdiv($minutes, $perHour), $minutes % $perHour);
    }

    private static function bare(string $text): string
    {
        return (string) preg_replace('/\s+/u', '', $text);
    }

    private function factor(string $symbol, string $typed): float
    {
        return $this->factors[$symbol] ?? throw NotADuration::typed($typed);
    }

    private function baseOf(string $typed): float
    {
        return in_array(1.0, $this->factors, true) ? 1.0 : throw NotADuration::typed($typed);
    }
}
