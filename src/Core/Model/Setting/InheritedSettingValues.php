<?php declare(strict_types=1);

namespace Taxmod\Core\Model\Setting;

/**
 * The values of setting edges as they hold at nodes — a node's own, else the nearest ancestor's, as for group properties
 * (D-1259); an empty list says nothing and inherits. A list is taken whole from the one node that says it, never merged: a
 * module that wants the parts of every level asks each node of the path without inheritance and joins them itself.
 *
 * ```mermaid
 * flowchart LR
 *   M["Material: Abschnitte = A, B"] --> H["Hardware (nothing set) → A, B"]
 *   H --> S["Soundkarte: Abschnitte = C → C"]
 * ```
 *
 * Pure: the door reads the paths and the settings records, this class only decides (CD-1).
 *
 * @see docs/NewConcept/90-decision-log.md D-1259
 */
final class InheritedSettingValues
{
    /**
     * @param array<int, list<int>>                    $paths     node id → its path, root first, the node last
     * @param array<int, array<int, list<string>>>     $own       node id → setting relation id → the values the node says itself
     * @param list<int>                                $relations the setting edges asked
     * @return array<int, array<int, list<string>>> every node of `$paths` → every relation asked → the values that hold there
     */
    public static function resolve(array $paths, array $own, array $relations, bool $inherit = true): array
    {
        $out = [];

        foreach ($paths as $node => $path) {
            $chain = $inherit ? array_reverse($path) : [$node];

            foreach ($relations as $relation) {
                $out[$node][$relation] = [];

                foreach ($chain as $holder) {
                    $values = $own[$holder][$relation] ?? [];

                    if ($values !== []) {
                        $out[$node][$relation] = $values;

                        break;
                    }
                }
            }
        }

        return $out;
    }
}
