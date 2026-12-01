<?php declare(strict_types=1);

namespace Taxmod\WordPress;

use Taxmod\Core\Exception\ModelDoorRefused;
use Taxmod\Core\Service\TimeLog;
use Taxmod\WordPress\Persistence\TimeEntryScaffold;

/**
 * D-1629, Stefan 2026-12-01 15:25 «ob wir … Cross-Konzept brauchen, dass man das an ein Objekt hängen kann»: time entries hang at
 * any record; the kind is the step the record stands in, which its module names through `taxmod_record_status`. Every write is one
 * act with its undo (D-1611); the totals come from three reads whatever the number of records (CD-7).
 *
 * ```mermaid
 * flowchart LR
 *   S["▶ start(record)"] -->|"kind = status filter"| C["new entry: Objekt, Art, Start, Person"]
 *   P["⏸ stop(record)"] --> U["its running entry: Ende, Dauer"]
 *   H["typed time"] --> N["new entry: Art, Dauer"]
 *   A["settlement (Abschluss)"] --> M["open entries: abgerechnet durch = act"]
 * ```
 *
 * @see docs/NewConcept/90-decision-log.md D-1629
 */
final class TimeEntries
{
    /** `apply_filters(STATUS_FILTER, '', $record)` → the key of the step the record stands in; '' when no module knows it. */
    public const STATUS_FILTER = 'taxmod_record_status';

    public function __construct(private readonly ModelDoor $door = new ModelDoor())
    {
    }

    public static function exists(): bool
    {
        return count(TimeEntryScaffold::fieldIds()) === count(TimeEntryScaffold::FIELDS);
    }

    /** The step a record stands in, as its module says; '' when none does. */
    public static function stepOf(int $record): string
    {
        $step = apply_filters(self::STATUS_FILTER, '', $record);

        return is_string($step) ? sanitize_key($step) : '';
    }

    /**
     * @param list<int> $records
     * @return array<int, TimeLog> record → its log; a record without entries has an empty one
     */
    public function logsOf(array $records): array
    {
        $records = array_values(array_unique(array_map('intval', $records)));
        $fields  = $this->fields();
        $entries = $this->door->referrers($records, $fields['object']);
        $values  = $this->door->storedValuesOf($entries);
        $amounts = $this->door->amountsOf($entries, [$fields['duration']]);
        $by      = array_fill_keys($records, []);

        foreach ($entries as $entry) {
            $row    = $values[$entry] ?? [];
            $object = (int) ($row[$fields['object']][0] ?? 0);

            if (! isset($by[$object])) {
                continue;
            }

            $by[$object][] = [
                'id'      => $entry,
                'kind'    => (string) ($row[$fields['kind']][0] ?? ''),
                'start'   => self::moment($row[$fields['start']][0] ?? ''),
                'end'     => self::moment($row[$fields['end']][0] ?? ''),
                'seconds' => (float) ($amounts[$entry][$fields['duration']] ?? 0.0),
                'person'  => (int) ($row[$fields['person']][0] ?? 0),
                'settled' => (int) ($row[$fields['settled']][0] ?? 0),
            ];
        }

        return array_map(static fn (array $list): TimeLog => new TimeLog($list), $by);
    }

    /** ▶: a new running entry in the record's step; this person running already writes nothing. @return ?int the act */
    public function start(int $record, int $person, string $now): ?int
    {
        if ($this->logsOf([$record])[$record]->runningOf($person) !== null) {
            return null;
        }

        $fields = $this->fields();

        return $this->create($record, [$fields['kind'] => self::stepOf($record), $fields['start'] => $now, $fields['person'] => (string) $person]);
    }

    /** ⏸: the person's running entry ends now with its duration, one act; nothing running writes nothing. @return ?int the act */
    public function stop(int $record, int $person, string $now): ?int
    {
        $running = $this->logsOf([$record])[$record]->runningOf($person);

        if ($running === null) {
            return null;
        }

        $fields = $this->fields();

        return ModelDoor::inAct(function () use ($running, $fields, $now): void {
            $this->door->write([['op' => 'set_values', 'record' => (string) $running['id'], 'values' => [$fields['end'] => $now]]]);
            $this->door->putAmount($running['id'], $fields['duration'], $running['seconds'] + TimeLog::between((string) $running['start'], $now));
        })['act'];
    }

    /** A time typed by hand, in seconds, as its own entry in the record's step. @return ?int the act; null for nothing */
    public function add(int $record, int $person, float $seconds, ?string $kind = null): ?int
    {
        if ($seconds <= 0.0) {
            return null;
        }

        $fields = $this->fields();

        return $this->create($record, [$fields['kind'] => $kind ?? self::stepOf($record), $fields['person'] => (string) $person], $seconds);
    }

    /**
     * A settlement (a module's Abschluss) takes the open entries: each is marked with `$by`, by default the act the settlement runs
     * in, so one undo takes both back; with `$kind` only that kind (a build is settled at its completion, a test at its pass). Nothing is
     * set to 0 and nothing is deleted.
     *
     * @return list<int> the entries taken
     */
    public function settle(int $record, ?int $by = null, ?string $kind = null): array
    {
        $by ??= ModelDoor::actNow() ?? throw ModelDoorRefused::because('A settlement marks with its act; write the settlement first, inside ModelDoor::inAct.');
        $open   = $this->logsOf([$record])[$record]->unsettled($kind);
        $fields = $this->fields();

        if ($open !== []) {
            $this->door->write(array_map(static fn (int $entry): array => ['op' => 'set_values', 'record' => (string) $entry, 'values' => [$fields['settled'] => (string) $by]], $open));
        }

        return $open;
    }

    /** @param array<int, string> $values @return ?int the act */
    private function create(int $record, array $values, ?float $seconds = null): ?int
    {
        $fields = $this->fields();
        $node   = (int) TimeEntryScaffold::nodeId();

        return ModelDoor::inAct(function () use ($record, $values, $seconds, $fields, $node): void {
            $answer = $this->door->write([['op' => 'create_record', 'ref' => 'entry', 'node' => $node, 'values' => [$fields['object'] => (string) $record] + $values]]);

            if ($seconds !== null) {
                $this->door->putAmount((int) ($answer['refs']['entry'] ?? 0), $fields['duration'], $seconds);
            }
        })['act'];
    }

    /** @return array<string, int> */
    private function fields(): array
    {
        if (! self::exists()) {
            throw ModelDoorRefused::because('The time entry is not laid yet (D-1629).');
        }

        return TimeEntryScaffold::fieldIds();
    }

    private static function moment(string $stored): ?string
    {
        $moment = substr($stored, 0, 19);

        return $moment === '' ? null : $moment;
    }
}
