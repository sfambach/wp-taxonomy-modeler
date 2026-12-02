<?php declare(strict_types=1);

namespace Taxmod\Core\Converter;

/**
 * The colour code as data (D-219 «the mapping is model data», D-1643): which colour stands for a ring value — a digit 0…9 or the power
 * of ten −2…9 — and which for a tolerance. Read from the master data «Farben», never written in code.
 *
 * @see docs/NewConcept/90-decision-log.md D-1643
 */
final class ColourTable
{
    /**
     * @param array<int, ColourBand>    $byValue     ring value → colour
     * @param array<string, ColourBand> $byTolerance tolerance in the base unit, normalised (`0.01` for ±1 %) → colour
     */
    public function __construct(
        private readonly array $byValue,
        private readonly array $byTolerance,
    ) {
    }

    public function forValue(int $value): ?ColourBand
    {
        return $this->byValue[$value] ?? null;
    }

    public function forTolerance(string $tolerance): ?ColourBand
    {
        return $this->byTolerance[$tolerance] ?? null;
    }
}
