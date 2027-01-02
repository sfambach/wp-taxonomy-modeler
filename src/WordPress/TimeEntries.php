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
 *   W["the step changes"] --> F["follow: running entries end in the old step, go on in the new one"]
 *   D["🗑 an entry"] --> X["removed, one act"]
 * ```
 *
 * Stefan 2026-12-18 «pro Schritt die Zeit … gleicher Schritt Zeit wird addiert» / «mit Schritt meinte ich die Prozessschritte … über
 * aktuellen Schritt … bestimmt» / «optionale Info dazu, vorbelegt aus vorangegangenen»: the kind stays the step, every entry may
 * carry an info.
 *
 * @see docs/NewConcept/90-decision-log.md D-1629
 */
final class TimeEntries
{
    /** `apply_filters(STATUS_FILTER, '', $record)` → the key of the step the record stands in; '' when no module knows it. */
    public const STATUS_FILTER = 'taxmod_record_status';

    /**
     * Stefan 2026-12-30 «mit der option sie zu löschen oder zu reduzieren wenn der preis zu hoch ist»: `apply_filters(EDITABLE_FILTER,
     * false, $record, $entry)` → true where the module lets a settled entry still be removed or changed (its pieces not sold yet).
     */
    public const EDITABLE_FILTER = 'taxmod_time_entry_editable';

    /** `do_action(CHANGED_ACTION, $record, $kind)`: a settled entry was removed or changed, in the act of that change — the module prices again. */
    public const CHANGED_ACTION = 'taxmod_time_entry_changed';

    public function __construct(private readonly ModelDoor $door = new ModelDoor())
    {
    }

    public static function exists(): bool
    {
        // The fields delivered later (the info) are not asked: without them the entries work as before.
        return array_diff(TimeEntryScaffold::FIELDS, array_keys(TimeEntryScaffold::fieldIds())) === [];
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
                'info'    => isset($fields['info']) ? (string) ($row[$fields['info']][0] ?? '') : '',
            ];
        }

        return array_map(static fn (array $list): TimeLog => new TimeLog($list), $by);
    }

    /**
     * ▶: a new running entry in the record's step; this person running already writes nothing. The info, when given, goes with it.
     *
     * @return ?int the act
     */
    public function start(int $record, int $person, string $now, ?string $info = null): ?int
    {
        if ($this->logsOf([$record])[$record]->runningOf($person) !== null) {
            return null;
        }

        $fields = $this->fields();

        return $this->create($record, [$fields['kind'] => self::stepOf($record), $fields['start'] => $now, $fields['person'] => (string) $person] + $this->info($info));
    }

    /**
     * ⏸: the person's running entry ends now with its duration, one act; nothing running writes nothing. An info given here is the
     * entry's info from now on (typed while the clock ran).
     *
     * @return ?int the act
     */
    public function stop(int $record, int $person, string $now, ?string $info = null): ?int
    {
        $running = $this->logsOf([$record])[$record]->runningOf($person);

        if ($running === null) {
            return null;
        }

        $fields = $this->fields();

        return ModelDoor::inAct(function () use ($running, $fields, $now, $info): void {
            $this->door->write([['op' => 'set_values', 'record' => (string) $running['id'], 'values' => [$fields['end'] => $now] + $this->info($info, true)]]);
            $this->door->putAmount($running['id'], $fields['duration'], $running['seconds'] + TimeLog::between((string) $running['start'], $now));
        })['act'];
    }

    /** A time typed by hand, in seconds, as its own entry in the record's step. @return ?int the act; null for nothing */
    public function add(int $record, int $person, float $seconds, ?string $kind = null, ?string $info = null): ?int
    {
        if ($seconds <= 0.0) {
            return null;
        }

        $fields = $this->fields();

        return $this->create($record, [$fields['kind'] => $kind ?? self::stepOf($record), $fields['person'] => (string) $person] + $this->info($info), $seconds);
    }

    /**
     * Stefan 2026-12-18 «Schrittwechsel nimmt die laufende Uhr mit»: the module calls this right after the record has gone into
     * another step. Every entry running in a step the record has left ends now and goes on as a new entry in the step it stands in,
     * with the same person and info — in the act the module runs in, so one undo takes the step and the clocks back. A record in no
     * step any more (the module names none) only ends them.
     *
     * @return list<int> the entries ended
     */
    public function follow(int $record, string $now): array
    {
        $step   = self::stepOf($record);
        $fields = $this->fields();
        $node   = (int) TimeEntryScaffold::nodeId();
        $left   = array_values(array_filter($this->logsOf([$record])[$record]->running(), static fn (array $e): bool => $e['kind'] !== $step));

        if ($left === []) {
            return [];
        }

        // Nested in the module's act when it runs one, so it is that act; on its own it is one act of its own.
        ModelDoor::inAct(function () use ($left, $fields, $node, $record, $step, $now): void {
            foreach ($left as $entry) {
                $this->door->write([['op' => 'set_values', 'record' => (string) $entry['id'], 'values' => [$fields['end'] => $now]]]);
                $this->door->putAmount($entry['id'], $fields['duration'], $entry['seconds'] + TimeLog::between((string) $entry['start'], $now));

                if ($step !== '') {
                    $this->door->write([['op' => 'create_record', 'node' => $node, 'values' => [
                        $fields['object'] => (string) $record, $fields['kind'] => $step, $fields['start'] => $now, $fields['person'] => (string) $entry['person'],
                    ] + $this->info($entry['info'] ?? '')]]);
                }
            }
        });

        return array_column($left, 'id');
    }

    /**
     * 🗑 at an entry's line (Rückweg an der Zeile): the entry goes, one act its undo takes back. One a settlement has taken stays — its
     * time is booked on what the settlement made; the settlement's storno opens it first.
     *
     * @return int the act
     */
    public function remove(int $record, int $entry): int
    {
        $found = $this->editable($record, $entry);

        return (int) ModelDoor::inAct(function () use ($record, $entry, $found): void {
            $this->door->write([['op' => 'remove_record', 'record' => (string) $entry]]);
            $this->changed($record, $found);
        })['act'];
    }

    /**
     * ✓ at an entry's line (Stefan 2026-12-30 «reduzieren»): its duration becomes `$seconds`, one act. A running entry is refused;
     * 0 is 🗑.
     *
     * @return int the act
     */
    public function change(int $record, int $entry, float $seconds): int
    {
        $found = $this->editable($record, $entry);

        if ($found['start'] !== null && $found['end'] === null) {
            throw ModelDoorRefused::because(__('This time is running; stop it first.', 'taxmod'));
        }

        if ($seconds <= 0.0) {
            return $this->remove($record, $entry);
        }

        $fields = $this->fields();

        return (int) ModelDoor::inAct(function () use ($record, $entry, $found, $seconds, $fields): void {
            $this->door->putAmount($entry, $fields['duration'], $seconds);
            $this->changed($record, $found);
        })['act'];
    }

    /** Whether 🗑/✓ are offered at an entry: an open one always, a settled one where its module allows it. @param array<string, mixed> $entry */
    public static function mayEdit(int $record, array $entry): bool
    {
        return (int) $entry['settled'] === 0 || apply_filters(self::EDITABLE_FILTER, false, $record, (int) $entry['id']) === true;
    }

    /** @return array<string, mixed> the entry, when this record's and editable */
    private function editable(int $record, int $entry): array
    {
        $found = $this->logsOf([$record])[$record]->entry($entry) ?? throw ModelDoorRefused::because('This entry is not one of this record.');

        if (! self::mayEdit($record, $found)) {
            throw ModelDoorRefused::because(__('This time is settled; it can only go with the storno of its settlement.', 'taxmod'));
        }

        return $found;
    }

    /** @param array<string, mixed> $entry */
    private function changed(int $record, array $entry): void
    {
        if ((int) $entry['settled'] !== 0) {
            do_action(self::CHANGED_ACTION, $record, (string) ($entry['kind'] ?? ''));
        }
    }

    /**
     * @param bool $clearing an existing entry: an empty info empties it; a new one simply has none
     * @return array<int, string> the info as a value to write; nothing when none was given or the field is not laid yet
     */
    private function info(?string $info, bool $clearing = false): array
    {
        $fields = TimeEntryScaffold::fieldIds();
        $info   = $info === null ? null : trim($info);

        return $info === null || ! isset($fields['info']) || ($info === '' && ! $clearing) ? [] : [$fields['info'] => $info];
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
