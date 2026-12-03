<?php declare(strict_types=1);

namespace Taxmod\Core\Service;

use Taxmod\Core\Exception\NotAPossibleTarget;
use Taxmod\Core\Model\ReferenceSpace;
use Taxmod\Core\Model\RelationKind;
use Taxmod\Core\Model\TypedValue;
use Taxmod\Core\Repository\RecordRepository;

/**
 * Turns the plain numbers of a field into unit-value parts with the same number and a unit, and points the field at the unit-value
 * element (D-1656).
 *
 * ```mermaid
 * flowchart LR
 *   N["stored numbers"] --> R["retarget, numbers dropped"]
 *   R --> P["per record a part: number + unit"]
 * ```
 *
 * ⚠️ *A plain retarget refuses while numbers stand (D-1371), and with drop_values they are gone. Here they are read first and written
 * back as parts in the same act, so undo_act brings back the numbers. The unit comes per record from the caller (the module knows the
 * material's unit), else the default.*
 *
 * @see docs/NewConcept/90-decision-log.md D-1656
 */
final class UnitValueConversion
{
    public function __construct(
        private readonly ModelEditor $editor,
        private readonly DataEntry $entries,
        private readonly RecordRepository $records,
    ) {
    }

    /**
     * @param array<int, int> $unitOf   record id → unit node; a record not named gets $defaultUnit
     * @param array<int, int> $prefixOf record id → prefix node, for a number counted in milli-, kilo- … of its unit
     * @return int how many numbers became parts
     */
    public function convert(int $ownerId, int $fieldId, int $targetId, int $numberField, int $unitField, int $defaultUnit, array $unitOf = [], int $prefixField = 0, array $prefixOf = []): int
    {
        if ($numberField === 0 || $unitField === 0 || $defaultUnit === 0) {
            throw new \InvalidArgumentException('convert_to_unit_value needs the unit-value gerüst and a unit.');
        }

        $numbers = $this->numbersOn($fieldId);

        // A unit value is a part the record owns: the field becomes a composition, whatever it was (D-938).
        $moved = $this->editor->retargetField($ownerId, $fieldId, $targetId, false, true);

        if ($moved->kind !== RelationKind::Composition) {
            $this->editor->setKind($ownerId, $fieldId, RelationKind::Composition);
        }

        // ⚠️ *Gemessen 03.12. (live: dry_run über 60 s, 4 950 Zahlen): jedes put weckte den Nachlauf (Zusammenfassung, Rechenfelder)
        // für seinen Teil — rund 97 Anweisungen je Zahl. Die Teile werden als Nachlauf geschrieben, die Halter danach einmal gebündelt
        // nachgezogen (D-1633).*
        $this->entries->asFollowUp(function () use ($numbers, $fieldId, $numberField, $unitField, $unitOf, $defaultUnit, $prefixField, $prefixOf): void {
            foreach ($numbers as $recordId => $values) {
                foreach ($values as $number) {
                    $part = $this->entries->createPart($recordId, $fieldId);
                    $this->entries->put($part->id, $numberField, TypedValue::ofDecimal($number));
                    $this->entries->put($part->id, $unitField, TypedValue::ofReference($unitOf[$recordId] ?? $defaultUnit));

                    if ($prefixField !== 0 && isset($prefixOf[$recordId])) {
                        $this->entries->put($part->id, $prefixField, TypedValue::ofReference($prefixOf[$recordId]));
                    }
                }
            }
        });
        $this->entries->rewriteDerivedOf(array_keys($numbers));

        return array_sum(array_map('count', $numbers));
    }

    /**
     * The plain numbers on the field, per record in their order — one read for the records, one for their values (CD-7). A value
     * that is no number refuses the whole conversion: it is no field of numbers.
     *
     * @return array<int, list<string>> record id → numbers
     */
    private function numbersOn(int $fieldId): array
    {
        $holders = $this->records->recordsWithValuesOn($fieldId);
        $out     = [];

        foreach ($holders === [] ? [] : $this->records->valuesOfMany($holders) as $recordId => $rows) {
            $own = array_values(array_filter($rows, static fn ($row): bool => $row->relationId === $fieldId));
            usort($own, static fn ($a, $b): int => $a->position <=> $b->position);

            foreach ($own as $row) {
                $value = $row->value;

                if ($value->reference !== null && $value->referenceSpace === ReferenceSpace::Record) {
                    throw NotAPossibleTarget::storedValuesWouldNotFit(1);
                }

                $number = $value->decimal ?? ($value->int !== null ? (string) $value->int : null);

                if ($number === null) {
                    throw new \InvalidArgumentException(sprintf('Record %d holds no number on field %d.', $recordId, $fieldId));
                }

                $out[(int) $recordId][] = $number;
            }
        }

        return $out;
    }
}
