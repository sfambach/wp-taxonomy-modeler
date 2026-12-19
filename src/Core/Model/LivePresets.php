<?php declare(strict_types=1);

namespace Taxmod\Core\Model;

/**
 * D-1794: a node's presets read live at its records instead of copied into them when they are created.
 *
 * ```mermaid
 * flowchart LR
 *   F["field with a preset in the path"] --> R{"read-only?"}
 *   R -->|yes| N["the node's value, always"]
 *   R -->|no| L{"«Vorbelegung lebend» on?"}
 *   L -->|yes| O["own value, else the node's"]
 *   L -->|no| S["own value only (as before)"]
 * ```
 *
 * The preset of a field is the value the `default` record of a node holds for it (D-654); the nearest node in the record's path
 * that holds one wins. A record keeps only what differs: a value equal to the preset is not stored.
 *
 * ⚠️ *Only plain values and node references live on — a record reference or a part belongs to the `default` record and cannot
 * stand at two records (the rule of D-827).*
 *
 * Pure: the caller reads the rows, the paths and the switches in one go (CD-7) and hands them in.
 */
final class LivePresets
{
    /**
     * The presets that hold at one record: per field the rows of the nearest node in the path that has any.
     *
     * @param list<int>                                    $path    the record's node and its ancestors, root first
     * @param array<int, array<int, list<RelationRecord>>> $presets node → field → the rows of that node's `default` record
     * @param array<int, true>                             $readOnly fields that are read-only
     * @return array<int, list<RelationRecord>> field → rows, rewritten for `$record` and marked with the node they come from;
     *                                          only fields that live (read-only, or the switch on)
     */
    public static function at(int $record, array $path, array $presets, bool $live, array $readOnly): array
    {
        $out = [];

        foreach (array_reverse($path) as $node) {
            foreach ($presets[$node] ?? [] as $field => $rows) {
                if (isset($out[$field]) || (! $live && ! isset($readOnly[$field]))) {
                    continue;
                }

                $kept = [];

                foreach ($rows as $row) {
                    if ($row->value->isNothing() || $row->value->referenceSpace === ReferenceSpace::Record) {
                        continue;
                    }

                    $kept[] = new RelationRecord($record, $field, $row->locale, $row->value, null, $row->position, $node);
                }

                if ($kept !== []) {
                    $out[$field] = $kept;
                }
            }
        }

        return $out;
    }

    /**
     * What a record shows: its own rows, a read-only field always from the preset, another live field from the preset where the
     * record holds nothing on it.
     *
     * @param list<RelationRecord>             $own     the rows the record holds
     * @param array<int, list<RelationRecord>> $presets from {@see self::at()}
     * @param array<int, true>                 $readOnly
     * @return list<RelationRecord>
     */
    public static function shown(array $own, array $presets, array $readOnly): array
    {
        if ($presets === []) {
            return $own;
        }

        $held = [];

        foreach ($own as $row) {
            $held[$row->relationId] = true;
        }

        $out = [];

        foreach ($own as $row) {
            // A read-only field shows the node's value; what the record still holds there is old and hidden.
            if (! (isset($presets[$row->relationId]) && isset($readOnly[$row->relationId]))) {
                $out[] = $row;
            }
        }

        foreach ($presets as $field => $rows) {
            if (isset($readOnly[$field]) || ! isset($held[$field])) {
                array_push($out, ...$rows);
            }
        }

        return $out;
    }

    /**
     * Whether `$value` is what the preset of a field already says — then the record stores nothing there.
     *
     * @param list<RelationRecord> $preset the rows of one field from {@see self::at()}
     */
    public static function says(array $preset, TypedValue $value, string $locale = ''): bool
    {
        foreach ($preset as $row) {
            if ($row->locale === $locale && $row->value->equals($value) && $row->value->referenceSpace === $value->referenceSpace) {
                return true;
            }
        }

        return false;
    }
}
