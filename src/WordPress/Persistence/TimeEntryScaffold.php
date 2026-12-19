<?php declare(strict_types=1);

namespace Taxmod\WordPress\Persistence;

use Taxmod\Core\Model\Branch;
use Taxmod\Core\Model\SimpleType;
use Taxmod\Core\Repository\FrameworkNodes;
use Taxmod\Core\Repository\TypeNodes;
use Taxmod\WordPress\ModelAbilities;

/**
 * D-1629, Stefan 2026-12-01 15:30 «ok» to «Zeit am Objekt, Art = Schritt»: the shipped node whose records are time entries — any
 * record of the model can carry them, a module builds none of its own.
 *
 * ```mermaid
 * flowchart LR
 *   E["Zeiteintrag (record)"] -->|"Objekt · aggregation to Model"| R["any record under Model"]
 *   E --> A["Art · the step it ran in"]
 *   E --> D["Start · Ende · Dauer (s) · Person · abgerechnet durch · Info"]
 * ```
 *
 * ⚠️ *Laid once through the change list, so it is one act like any authored change, then ordinary content (D-119): the names are
 * initial names and labels (AR-2), the code finds everything by the ids noted here (D-510).*
 *
 * @see docs/NewConcept/90-decision-log.md D-1629
 */
final class TimeEntryScaffold
{
    public const OPTION = 'taxmod_time_entry_scaffold';

    /** Raise it only to deliver something genuinely new; every raise re-enters every install. */
    public const VERSION = 2;

    public const NODE_OPTION = 'taxmod_time_entry_node';

    /** The fields by their role; each noted as `FIELD_OPTION_PREFIX . role`. */
    public const FIELDS = ['object', 'kind', 'start', 'end', 'duration', 'person', 'settled'];

    /**
     * Stefan 2026-12-18 «vielleicht optionale Info dazu»: fields delivered after the node stood (version 2); the entries work without
     * them until the upgrade has laid them.
     */
    public const LATER_FIELDS = ['info'];

    public const FIELD_OPTION_PREFIX = 'taxmod_time_entry_field_';

    /** @param \Closure(): ModelAbilities $abilities */
    public function __construct(
        private readonly \Closure $abilities,
        private readonly FrameworkNodes $framework,
        private readonly TypeNodes $typeNodes,
    ) {
    }

    public static function nodeId(): ?int
    {
        $id = (int) get_option(self::NODE_OPTION, 0);

        return $id === 0 ? null : $id;
    }

    /** @return array<string, int> role => field id, only the noted ones */
    public static function fieldIds(): array
    {
        $ids = [];

        foreach ([...self::FIELDS, ...self::LATER_FIELDS] as $role) {
            $id = (int) get_option(self::FIELD_OPTION_PREFIX . $role, 0);

            if ($id !== 0) {
                $ids[$role] = $id;
            }
        }

        return $ids;
    }

    /** @return list<string> what was laid, empty when the stored version says it is there */
    public function importOnce(): array
    {
        if ((int) get_option(self::OPTION, 0) >= self::VERSION) {
            return [];
        }

        $laid = $this->import();

        update_option(self::OPTION, self::VERSION, true);

        return $laid;
    }

    /** @return list<string> */
    public function import(): array
    {
        if (self::nodeId() !== null) {
            return $this->layLater();
        }

        $type    = fn (SimpleType $t): int => (int) $this->typeNodes->nodeId($t);
        $second  = UnitScaffold::nodeId('Sekunde');
        $value   = UnitScaffold::unitValueId();
        $model   = $this->framework->rootOf(Branch::Model)->id;

        if ($second === null || $value === null || in_array(0, [$type(SimpleType::Text), $type(SimpleType::DateTime), $type(SimpleType::UserRef), $type(SimpleType::Int)], true)) {
            // The base and unit scaffolds run first; without them there is nothing to point at, and inventing it here would be a second place.
            throw new \RuntimeException('The time entry needs the base types and the unit «Sekunde» first.');
        }

        $answer = ($this->abilities)()->applyChangeList([
            ['op' => 'create_node', 'ref' => 'node', 'name' => 'Zeiteintrag', 'parent' => $model],
            ['op' => 'add_field', 'ref' => 'object', 'node' => '@node', 'target' => $model, 'name' => 'Objekt', 'kind' => 'aggregation'],
            ['op' => 'add_field', 'ref' => 'kind', 'node' => '@node', 'target' => $type(SimpleType::Text), 'name' => 'Art'],
            ['op' => 'add_field', 'ref' => 'start', 'node' => '@node', 'target' => $type(SimpleType::DateTime), 'name' => 'Start'],
            ['op' => 'add_field', 'ref' => 'end', 'node' => '@node', 'target' => $type(SimpleType::DateTime), 'name' => 'Ende'],
            ['op' => 'add_field', 'ref' => 'duration', 'node' => '@node', 'target' => $value, 'name' => 'Dauer', 'kind' => 'composition'],
            ['op' => 'set_list', 'node' => $value, 'field' => '@duration', 'attribute' => 'erlaubte_einheiten', 'members' => [$second]],
            ['op' => 'add_field', 'ref' => 'person', 'node' => '@node', 'target' => $type(SimpleType::UserRef), 'name' => 'Person'],
            ['op' => 'add_field', 'ref' => 'settled', 'node' => '@node', 'target' => $type(SimpleType::Int), 'name' => 'Abgerechnet durch'],
            ['op' => 'add_field', 'ref' => 'info', 'node' => '@node', 'target' => $type(SimpleType::Text), 'name' => 'Info'],
        ], []);

        update_option(self::NODE_OPTION, (int) $answer['refs']['node'], true);

        foreach ([...self::FIELDS, ...self::LATER_FIELDS] as $role) {
            update_option(self::FIELD_OPTION_PREFIX . $role, (int) $answer['refs'][$role], true);
        }

        return ['Zeiteintrag'];
    }

    /** @return list<string> the later fields laid at a node that stood before them, one act; none when all are there */
    private function layLater(): array
    {
        $missing = array_values(array_filter(self::LATER_FIELDS, static fn (string $role): bool => (int) get_option(self::FIELD_OPTION_PREFIX . $role, 0) === 0));

        if ($missing === []) {
            return [];
        }

        $text   = (int) $this->typeNodes->nodeId(SimpleType::Text);
        $names  = ['info' => 'Info'];
        $answer = ($this->abilities)()->applyChangeList(array_map(
            static fn (string $role): array => ['op' => 'add_field', 'ref' => $role, 'node' => (int) self::nodeId(), 'target' => $text, 'name' => $names[$role]],
            $missing,
        ), []);

        foreach ($missing as $role) {
            update_option(self::FIELD_OPTION_PREFIX . $role, (int) $answer['refs'][$role], true);
        }

        return array_map(static fn (string $role): string => 'Zeiteintrag › ' . $names[$role], $missing);
    }
}
