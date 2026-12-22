<?php declare(strict_types=1);

namespace Taxmod\WordPress\Persistence;

use Taxmod\Core\Model\FrozenState;

/**
 * What the chronicle wrote between two of its stamps, by node — so that a kept snapshot ({@see NodeSnapshots}, {@see ShapeSnapshots})
 * survives an act that wrote only records of other nodes, and follows the few records of its own node that changed.
 *
 * ⚠️ *Live 22.12. (page times, order 138338): every view of the order page came right after an act (reserve, release, pick), and
 * that act's 16–68 chronicle rows made every kept file stale — the page streamed the large Lager nodes again (7–26k rows each),
 * ~490 statements, 2.9–3.1 s. The same page with nothing written in between: ~200 statements.*
 *
 * Rules — in doubt, the window is unknown (null) and every snapshot is read anew, as under the global stamp:
 * - Only rows of the kinds `record` and `record_value`; any other row (a node, a field, a setting, a label, an undo of those) is
 *   a change of the model.
 * - Only user records with `relation_id = 0`: a default record feeds the live presets of other nodes (D-1794), a settings or
 *   example record and a part are read elsewhere.
 * - Every record must be placed: by the node in its chronicle state (created, removed, moved: both nodes), else by its row now.
 * - Only the verbs the door's data entry writes ({@see KNOWN}): there `owner_id` of a `record_value` row is the record. A migration
 *   or repair logs the value's own id under its own verb (Prüftor Modeller 22.12., Schema «limit moved into the bound node»).
 * - At most {@see MAX_ROWS} rows.
 *
 * Writes beside the chronicle are not seen here: they move the generation ({@see ShapeSnapshots::endOfRequest()}).
 */
final class ChronicleWindow
{
    public const MAX_ROWS = 2000;

    /**
     * The verbs of {@see \Taxmod\Core\Service\DataEntry} (an undo repeats them), by kind; any other verb makes the window unknown.
     *
     * @var array<string, list<string>>
     */
    public const KNOWN = [
        'record'       => ['record created', 'record moved', 'record retyped', 'record removed'],
        'record_value' => ['value set', 'own value set', 'value appended', 'setting chosen', 'part linked', 'part moved', 'value cleared', 'value reordered', 'value copied'],
    ];

    /** @var array<string, array{records: array<int, array<int, true>>, counted: array<int, true>}|null> from:to → answer */
    private static array $memo = [];

    /** How many record rows this request wrote to the chronicle. */
    private static int $recordRows = 0;

    /**
     * @return array{records: array<int, array<int, true>>, counted: array<int, true>}|null node → records that changed there, and the
     *         nodes that gained, lost or exchanged a record; null when the window holds anything else
     */
    public static function between(int $from, int $to): ?array
    {
        if ($from >= $to) {
            return $from === $to ? ['records' => [], 'counted' => []] : null;
        }

        $key = $from . ':' . $to;

        if (array_key_exists($key, self::$memo)) {
            return self::$memo[$key];
        }

        return self::$memo[$key] = self::read($from, $to);
    }

    /** Called for every row the chronicle writes in this request. */
    public static function noteWritten(string $kind): void
    {
        if ($kind === 'record' || $kind === 'record_value') {
            self::$recordRows++;
        }
    }

    public static function recordRowsWritten(): int
    {
        return self::$recordRows;
    }

    /** For the checks: as a new request. */
    public static function forgetRequest(): void
    {
        self::$memo       = [];
        self::$recordRows = 0;
    }

    /** @return array{records: array<int, array<int, true>>, counted: array<int, true>}|null */
    private static function read(int $from, int $to): ?array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, owner_id, owner_kind, what,
                    IF(owner_kind = 'record', before_state, NULL) AS b, IF(owner_kind = 'record', after_state, NULL) AS a
             FROM " . Schema::table('changelog') . '
             WHERE id > %d AND id <= %d ORDER BY id ASC LIMIT %d',
            $from,
            $to,
            self::MAX_ROWS + 1
        ), ARRAY_A);

        if (! is_array($rows) || count($rows) > self::MAX_ROWS) {
            return null;
        }

        $placed  = [];
        $counted = [];
        $values  = [];

        foreach ($rows as $row) {
            $owner = (int) $row['owner_id'];

            if ($owner <= 0 || ! in_array((string) $row['what'], self::KNOWN[(string) $row['owner_kind']] ?? [], true)) {
                return null;
            }

            if ($row['owner_kind'] === 'record_value') {
                $values[$owner] = true;

                continue;
            }

            if ($row['owner_kind'] !== 'record') {
                return null;
            }

            $states = array_filter([FrozenState::parse($row['b'] === null ? null : (string) $row['b']), FrozenState::parse($row['a'] === null ? null : (string) $row['a'])]);

            if ($states === []) {
                return null;
            }

            foreach ($states as $state) {
                $node = (int) ($state->field('node') ?? 0);

                if ($node <= 0 || ($state->field('record_type') ?? $state->field('kind')) !== 'user') {
                    return null;
                }

                $placed[$owner][$node] = true;
                $counted[$node]        = true;
            }
        }

        $unplaced = array_values(array_diff(array_keys($values), array_keys($placed)));

        if ($unplaced !== []) {
            $found = $wpdb->get_results($wpdb->prepare(
                'SELECT id, node_id, record_type, relation_id FROM ' . Schema::table('node_records') . ' WHERE id IN (' . implode(',', array_fill(0, count($unplaced), '%d')) . ')',
                ...$unplaced
            ), ARRAY_A);

            foreach (is_array($found) ? $found : [] as $r) {
                if ($r['record_type'] !== 'user' || (int) $r['relation_id'] !== 0 || (int) $r['node_id'] <= 0) {
                    return null;
                }

                $placed[(int) $r['id']][(int) $r['node_id']] = true;
            }

            foreach ($unplaced as $record) {
                if (! isset($placed[$record])) {
                    return null;
                }
            }
        }

        $records = [];

        foreach ($placed as $record => $nodes) {
            foreach ($nodes as $node => $_) {
                $records[$node][$record] = true;
            }
        }

        return ['records' => $records, 'counted' => $counted];
    }
}
