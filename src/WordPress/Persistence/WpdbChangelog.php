<?php declare(strict_types=1);

namespace Taxmod\WordPress\Persistence;

use Taxmod\WordPress\Privacy\FieldSeal;
use Taxmod\Core\Model\ActorKind;
use Taxmod\Core\Model\ChangeSummary;
use Taxmod\Core\Model\FrozenState;
use Taxmod\Core\Repository\Changelog;
use Taxmod\Core\Repository\Clock;

/**
 * Frozen history, one row per change, bracketed by act.
 *
 * ⚠️ **A machine change is recorded as the machine** (D-296): when no human is behind the
 * request — cron, WP-CLI, an import — `by_user_id` stays null rather than borrowing whichever
 * administrator was logged in. A wrong name in the history is worse than no name.
 *
 * ⚠️ **And every row says what kind of actor wrote it** (D-1698): `actor_kind` human, ai or process, `actor_via` the way it
 * came — cron hook, CLI command, AI adapter and ability, application password — and `confirmed_by` the person who accepted it,
 * from {@see ChangeActor}. *Stamped per row like `by_user_id`, so a reader never needs a second query to say who.*
 *
 * ⚠️ **The change group is the id of the act's first row** (D-348). No second counter and no
 * extra table: the row that opens an act is stamped with its own number, and every later row of
 * the same act carries it too. A borrowed number would not do — see D-348 for why neither
 * version number can serve.
 *
 * @see docs/NewConcept/10-domain-core.md
 */
final class WpdbChangelog implements Changelog
{
    /**
     * How many brackets are open, and the number the outermost one adopted.
     *
     * ⚠️ *Two fields rather than one, because the number only exists once a row has been written:
     * `$depth` says «an act is running», `$openAct` says «and it is this one». Between `beginAct()`
     * and the act's first `record()` the first is set and the second is not — which is correct rather
     * than a gap.*
     */
    private int $depth = 0;

    private ?int $openAct = null;

    /** The model's state as one number — the newest change; a cache keyed on it is stale once anything was written. */
    public static function stamp(): string
    {
        return (string) Query::value('Stand des Modells lesen', 'SELECT MAX(id) FROM ' . Schema::table('changelog'));
    }

    public function __construct(private readonly Clock $clock)
    {
    }

    public function beginAct(): void
    {
        ++$this->depth;
    }

    public function endAct(): void
    {
        if ($this->depth > 0) {
            --$this->depth;
        }

        if ($this->depth === 0) {
            // ⚠️ *Rows the act wrote after its last journal row, or an act that wrote and journaled nothing: they still get a
            // number, so nothing a tool wrote stands outside every act (D-1410).*
            if (ActStamp::hasPending()) {
                $this->depth = 1;
                $this->record(0, 'installation', 'rows written', null, null, null);
                $this->depth = 0;
            }

            $this->openAct = null;
            ActStamp::close();
            BlockStamps::flush();
        }
    }

    /** The number of the act that is open now, once its first row stands — the number an undo takes (D-1410). */
    public function currentAct(): ?int
    {
        return $this->openAct;
    }

    public function record(
        int $ownerId,
        string $ownerKind,
        string $what,
        ?string $before,
        ?string $after,
        /**
         * Die Version, die diese Änderung **erzeugt** hat — **ohne Vorgabewert**, seit
         * [D-634](../../../docs/NewConcept/90-decision-log.md): ein Melder darf sie nicht mehr
         * weglassen können. Nullbar bleibt sie nur dort, wo es keine Zeilennummer gibt (Labels,
         * Sammelakte) — und `scripts/dev/version-check.php` kennt diese Fälle namentlich.
         *
         * ⚠️ **Sie ist kein Schlüssel zum Zurücksetzen, sondern ein Wächter**
         * ([D-536](../../../docs/NewConcept/90-decision-log.md)): *{@see Restore::previous()} findet
         * den Vorgänger selbst, dafür braucht es sie nicht. **Gebraucht wird sie für die Frage
         * «seither»** — hat jemand anders die Zeile nach dieser Änderung angefasst, dann setzt ein
         * Gruppen-Rückgängig **dessen** Arbeit zurück und nicht die eigene. Genau diese Frage hatte in
         * [OQ-137](../../../docs/NewConcept/91-open-questions.md) keine Antwort.*
         */
        ?int $version,
        ?int $changeGroupId = null,
    ): int {
        global $wpdb;

        // ⚠️ **An open act adopts the row, and an explicit id still wins.** *The thirteen callers that
        // pass a group on purpose keep working exactly as before; the bracket only answers for the
        // ones that passed nothing and therefore each opened an act of their own.*
        $changeGroupId ??= $this->openAct;

        $table = Schema::table('changelog');
        $actor = ChangeActor::now();

        $wpdb->insert(
            $table,
            [
                'change_group_id' => $changeGroupId,
                'owner_id'        => $ownerId,
                'owner_kind'      => $ownerKind,
                'at'              => $this->clock->now()->format('Y-m-d H:i:s'),
                'by_user_id'      => $this->human(),
                'what'            => $what,
                'version'         => $version,
                'actor_kind'      => $actor['kind']->value,
                'actor_via'       => $actor['via'],
                'confirmed_by'    => $actor['confirmed_by'],
                // D-1514: a value of a confidential edge enters the chronicle sealed, as it stands in its row.
                'before_state'    => FieldSeal::sealState($before),
                'after_state'     => FieldSeal::sealState($after),
            ],
            ['%d', '%d', '%s', '%s', '%d', '%s', '%d', '%s', '%s', '%d', '%s', '%s']
        );

        // D-919: the block drawings that read this record's node are drawn again.
        BlockStamps::noteWrite((int) $wpdb->insert_id, $ownerId, $ownerKind, $what);
        ChronicleWindow::noteWritten($ownerKind);

        if ($changeGroupId !== null) {
            ActStamp::settle($changeGroupId, $this->depth > 0);

            return $changeGroupId;
        }

        // The row that opens an act becomes its own group. One extra statement, and only for
        // the first row — every later row of the act is told the number.
        $opened = (int) $wpdb->insert_id;

        $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET change_group_id = %d WHERE id = %d",
            $opened,
            $opened
        ));

        // ⚠️ *And if a bracket is open, this row is the one that gave it its number.*
        if ($this->depth > 0) {
            $this->openAct ??= $opened;
        }

        ActStamp::settle($opened, $this->depth > 0);

        return $opened;
    }


    public function recordMany(array $rows, ?int $changeGroupId = null): int
    {
        global $wpdb;

        if ($rows === []) {
            return $changeGroupId ?? 0;
        }

        // ⚠️ *Same adoption as {@see record()} — a batch written inside a bracket is part of that act
        // and not an act of its own.*
        $changeGroupId ??= $this->openAct;

        $table = Schema::table('changelog');
        $at    = $this->clock->now()->format('Y-m-d H:i:s');
        $by    = $this->human();
        $actor = ChangeActor::now();

        $values       = [];
        $placeholders = [];

        // ⚠️ **A nullable column cannot take `%d`.** `prepare()` casts null to `0`, so the rows
        // would land in group zero and the act would silently fall apart — which is exactly
        // what happened, and what the boundary run caught while the in-memory fake could not.
        // Null is written as a literal instead; the same for `by_user_id`, which is null for a
        // machine change (D-296).
        $group = $changeGroupId === null ? 'NULL' : '%d';
        $user  = $by === null ? 'NULL' : '%d';

        foreach ($rows as $row) {
            // ⚠️ **Die Version stand hier nicht** — der Stapelweg schrieb die Spalte gar nicht erst,
            // und keine Zeile aus `recordMany()` trug je eine. *Sie kann je Zeile fehlen, also
            // dieselbe `NULL`-Behandlung wie bei der Gruppe: `%d` machte aus `null` eine `0`, und
            // «Version 0» wäre eine Zahl, die niemand geschrieben hat.*
            $fassung = $row['version'] ?? null;

            $placeholders[] = "({$group}, %d, %s, %s, {$user}, %s, " . ($fassung === null ? 'NULL' : '%d') . ', %s, %s, %s, '
                . ($actor['via'] === null ? 'NULL' : '%s') . ', ' . ($actor['confirmed_by'] === null ? 'NULL' : '%d') . ')';

            if ($changeGroupId !== null) {
                $values[] = $changeGroupId;
            }

            array_push($values, $row['ownerId'], $row['ownerKind'], $at);

            if ($by !== null) {
                $values[] = $by;
            }

            $values[] = $row['what'];

            if ($fassung !== null) {
                $values[] = $fassung;
            }

            array_push($values, FieldSeal::sealState($row['before']), FieldSeal::sealState($row['after']), $actor['kind']->value);

            if ($actor['via'] !== null) {
                $values[] = $actor['via'];
            }

            if ($actor['confirmed_by'] !== null) {
                $values[] = $actor['confirmed_by'];
            }
        }

        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$table}
             (change_group_id, owner_id, owner_kind, at, by_user_id, what, version, before_state, after_state, actor_kind, actor_via, confirmed_by)
             VALUES " . implode(',', $placeholders),
            $values
        ));

        // D-919: one number for the batch is enough — it lies above every stamp before it.
        foreach ($rows as $row) {
            BlockStamps::noteWrite((int) $wpdb->insert_id, (int) $row['ownerId'], (string) $row['ownerKind'], (string) $row['what']);
            ChronicleWindow::noteWritten((string) $row['ownerKind']);
        }

        if ($changeGroupId !== null) {
            ActStamp::settle($changeGroupId, $this->depth > 0);

            return $changeGroupId;
        }

        // The first row of the batch opens the act; the rest of the batch joins it.
        $opened = (int) $wpdb->insert_id;

        $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET change_group_id = %d WHERE id >= %d AND change_group_id IS NULL",
            $opened,
            $opened
        ));

        if ($this->depth > 0) {
            $this->openAct ??= $opened;
        }

        ActStamp::settle($opened, $this->depth > 0);

        return $opened;
    }

    /*
     * ⚠️ Review 2026-11-17 (DB1): nodes, relations and records count in separate spaces since TASK-004, so an owner id alone may
     * name a relation or a record as well; every caller of these three means a node, and they now say so.
     */

    public function actAround(int $ownerId, string $what): array
    {
        global $wpdb;

        $table = Schema::table('changelog');

        $group = Query::value('Aenderungsgruppe lesen', $wpdb->prepare(
            "SELECT change_group_id FROM {$table}
             WHERE owner_kind = 'node' AND owner_id = %d AND what = %s
             ORDER BY id DESC LIMIT 1",
            $ownerId,
            $what
        ));

        if ($group === null) {
            return [];
        }

        $rows = Query::rows('Eintraege der Aenderungsgruppe lesen', $wpdb->prepare(
            "SELECT owner_id, what, before_state, after_state FROM {$table}
             WHERE change_group_id = %d ORDER BY id ASC",
            (int) $group
        ));

        return array_map(
            static fn (array $r): array => [
                'ownerId' => (int) $r['owner_id'],
                'what'    => (string) $r['what'],
                'before'  => FieldSeal::openState($r['before_state']),
                'after'   => FieldSeal::openState($r['after_state']),
            ],
            $rows ?: []
        );
    }

    public function pathBeforeLastParking(int $ownerId): ?string
    {
        global $wpdb;

        $before = Query::value('Pfad vor dem Parken lesen', $wpdb->prepare(
            'SELECT before_state FROM ' . Schema::table('changelog') . '
             WHERE owner_kind = \'node\' AND owner_id = %d AND what = %s
             ORDER BY id DESC LIMIT 1',
            $ownerId,
            'parked'
        ));

        // ⚠️ **Read through {@see FrozenState} and no longer with a search from the right.** *The old
        // line was `strrpos(' path=')`, and the **same line stood a second time** in the test double —
        // two readers for one format, which is how a format comes to disagree with itself. It also
        // could not have been kept: the node state now writes `path` **before** the name
        // ([D-427](../../../docs/NewConcept/90-decision-log.md)), so «the last `path=`» stopped
        // meaning «the address».*
        //
        // ⚠️ *Both orders parse to the same address, and that is measured rather than argued: the
        // boundary check reads **every** row in the table with both the old rule and this one and
        // asserts they agree — 0 of 10745 rows carry ` path=` twice, which is the only case where they
        // could differ.*
        return FrozenState::parse($before === null ? null : (string) $before)?->field('path');
    }

    private function human(): ?int
    {
        if (wp_doing_cron() || (defined('WP_CLI') && WP_CLI)) {
            return null;
        }

        $id = get_current_user_id();

        return $id > 0 ? $id : null;
    }

    public function summaryOf(int $ownerId): ChangeSummary
    {
        global $wpdb;

        $table = Schema::table('changelog');

        // ⚠️ **Ordered by `id` and not by `at`.** Two acts in the same second are ordinary — a save
        // writes several rows — and a timestamp cannot order them. The id is the sequence.
        $first = Query::row('ersten Eintrag lesen', $wpdb->prepare(
            'SELECT at, by_user_id, what FROM ' . $table . ' WHERE owner_kind = \'node\' AND owner_id = %d ORDER BY id ASC LIMIT 1',
            $ownerId
        ));

        if ($first === null) {
            return new ChangeSummary();
        }

        $last = Query::row('letzten Eintrag lesen', $wpdb->prepare(
            'SELECT at, by_user_id, what FROM ' . $table . ' WHERE owner_kind = \'node\' AND owner_id = %d ORDER BY id DESC LIMIT 1',
            $ownerId
        )) ?? $first;

        // ⚠️ *The first row is only a **creation** where it says so. A node seeded before the
        // changelog existed has a first row that is a rename or a move, and calling that its birthday
        // would be a guess presented as a fact.*
        $created = $first['what'] === 'created';

        // ⚠️ **`(int) null` is `0`, and that undid the whole of [D-296](../../../docs/NewConcept/90-decision-log.md)
        // on the way out.** *The column stores null correctly — measured, **7696 rows** of it against
        // 1262 human ones — and this cast turned every one of them into «user 0» for a reader. The
        // screen then drew `#0`, which is neither a person nor the machine.*
        //
        // ⚠️ *Written as a closure rather than twice, because the second copy is where the next
        // reader's cast will go back in.*
        $who = static fn (?string $id): ?int => $id === null ? null : (int) $id;

        return new ChangeSummary(
            $created ? (string) $first['at'] : null,
            $created ? $who($first['by_user_id']) : null,
            (string) $last['at'],
            $who($last['by_user_id']),
            (string) $last['what']
        );
    }

    /** The value of the actor filter that asks for acts written before the kind was recorded (schema 61). */
    public const ACTOR_UNKNOWN = 'unknown';

    /**
     * The latest acts, newest first: number, first moment, who, how many rows, the verbs, the actor (D-1698), and the act that took
     * it back (D-1410).
     *
     * @param string $actor '' for all, an {@see ActorKind} value, or {@see self::ACTOR_UNKNOWN}
     * @return list<array<string, string|null>>
     */
    public static function latestActs(int $limit, string $actor = '', int $object = 0): array
    {
        global $wpdb;

        $journal = Schema::table('changelog');
        $kind    = ActorKind::tryFrom($actor);
        $where   = $kind !== null ? $wpdb->prepare(' AND actor_kind = %s', $kind->value) : ($actor === self::ACTOR_UNKNOWN ? ' AND actor_kind IS NULL' : '');
        // Abhakliste 24 (2.0): only the acts that touched this record or node — through the owner index, one query.
        $where  .= $object > 0 ? $wpdb->prepare(" AND change_group_id IN (SELECT change_group_id FROM {$journal} WHERE owner_id = %d AND change_group_id IS NOT NULL)", $object) : '';

        $acts = Query::rows('die letzten Akte lesen', $wpdb->prepare(
            "SELECT change_group_id AS act, MIN(at) AS at, MAX(by_user_id) AS by_user, COUNT(*) AS n,
                    GROUP_CONCAT(DISTINCT what ORDER BY what SEPARATOR ', ') AS whats,
                    MAX(actor_kind) AS actor_kind, MAX(actor_via) AS actor_via, MAX(confirmed_by) AS confirmed_by
             FROM {$journal} WHERE change_group_id IS NOT NULL{$where}
             GROUP BY change_group_id ORDER BY change_group_id DESC LIMIT %d",
            $limit
        ));

        if ($acts === []) {
            return [];
        }

        $ids     = array_map(static fn (array $a): int => (int) $a['act'], $acts);
        $plaetze = implode(',', array_fill(0, count($ids), '%d'));
        $durch   = [];

        foreach (Query::rows('Rücknahmen lesen', $wpdb->prepare(
            "SELECT owner_id, change_group_id FROM {$journal} WHERE what = 'act undone' AND owner_id IN ({$plaetze})",
            ...$ids
        )) as $zeile) {
            $durch[(int) $zeile['owner_id']] = (string) $zeile['change_group_id'];
        }

        return array_map(static fn (array $a): array => $a + ['undone_by' => $durch[(int) $a['act']] ?? null], $acts);
    }

    /** How many journal rows {@see self::actsOfRecords()} reads at most for the acts it lists — a bulk act is cut, not read whole. */
    private const ACT_ROWS = 2000;

    /**
     * Stefan 30.12. (Bedarf «Änderungen»): the latest acts that touched any of these records — a record and its parts, e.g. a demand
     * and its positions —, newest first, each with its rows on records and values, so a module can say in its own words what changed
     * and offer «Undo» on the act. Three reads, whatever the number of acts.
     *
     * @param list<int> $records
     * @return list<array{act: int, at: string, by_user: ?int, actor_kind: ?string, undone_by: ?int, entries: list<array{record: int, kind: string, what: string, relation: int, before: ?string, after: ?string}>}>
     */
    public static function actsOfRecords(array $records, int $limit): array
    {
        global $wpdb;

        $records = array_values(array_unique(array_filter(array_map('intval', $records), static fn (int $id): bool => $id > 0)));

        if ($records === [] || $limit <= 0) {
            return [];
        }

        $journal = Schema::table('changelog');
        $places  = implode(',', array_fill(0, count($records), '%d'));
        $acts    = Query::rows('Akte von Saetzen lesen', $wpdb->prepare(
            "SELECT change_group_id AS act, MIN(at) AS at, MAX(by_user_id) AS by_user, MAX(actor_kind) AS actor_kind
             FROM {$journal} WHERE change_group_id IN (SELECT change_group_id FROM {$journal}
                 WHERE owner_id IN ({$places}) AND owner_kind IN ('record', 'record_value') AND change_group_id IS NOT NULL)
             GROUP BY change_group_id ORDER BY change_group_id DESC LIMIT %d",
            ...[...$records, $limit]
        ));

        if ($acts === []) {
            return [];
        }

        $ids     = array_map(static fn (array $a): int => (int) $a['act'], $acts);
        $inActs  = implode(',', array_fill(0, count($ids), '%d'));
        $entries = [];

        foreach (Query::rows('Zeilen der Akte lesen', $wpdb->prepare(
            "SELECT change_group_id, owner_id, owner_kind, what, before_state, after_state FROM {$journal}
             WHERE change_group_id IN ({$inActs}) AND owner_kind IN ('record', 'record_value') ORDER BY id LIMIT %d",
            ...[...$ids, self::ACT_ROWS]
        )) as $row) {
            $before = FrozenState::parse(FieldSeal::openState($row['before_state']));
            $after  = FrozenState::parse(FieldSeal::openState($row['after_state']));

            $entries[(int) $row['change_group_id']][] = [
                'record'   => (int) $row['owner_id'],
                'kind'     => (string) $row['owner_kind'],
                'what'     => (string) $row['what'],
                'relation' => (int) ($after?->field('relation') ?? $before?->field('relation') ?? 0),
                'before'   => $row['owner_kind'] === 'record_value' ? $before?->field('value') : null,
                'after'    => $row['owner_kind'] === 'record_value' ? $after?->field('value') : null,
            ];
        }

        $undone = [];

        foreach (Query::rows('Ruecknahmen der Akte lesen', $wpdb->prepare(
            "SELECT owner_id, change_group_id FROM {$journal} WHERE what = 'act undone' AND owner_id IN ({$inActs})",
            ...$ids
        )) as $row) {
            $undone[(int) $row['owner_id']] = (int) $row['change_group_id'];
        }

        return array_map(static fn (array $a): array => [
            'act'        => (int) $a['act'],
            'at'         => (string) $a['at'],
            'by_user'    => $a['by_user'] === null ? null : (int) $a['by_user'],
            'actor_kind' => $a['actor_kind'] === null ? null : (string) $a['actor_kind'],
            'undone_by'  => $undone[(int) $a['act']] ?? null,
            'entries'    => $entries[(int) $a['act']] ?? [],
        ], $acts);
    }

    /**
     * The act each record was created in (D-1611, D-1701), read for {@see \Taxmod\WordPress\ModelDoor::createdInAct()}: the latest
     * act with a «record created» entry for it. A record without one is left out.
     *
     * @param list<int> $records
     * @return array<int, int> record → act
     */
    public static function createdInActs(array $records): array
    {
        global $wpdb;

        $records = array_values(array_unique(array_filter(array_map('intval', $records), static fn (int $id): bool => $id > 0)));

        if ($records === []) {
            return [];
        }

        $table = Schema::table('changelog');
        $rows  = Query::rows('Anlege-Akt von Saetzen lesen', $wpdb->prepare(
            "SELECT owner_id, MAX(change_group_id) AS act FROM {$table}
             WHERE owner_kind = 'record' AND what = 'record created' AND change_group_id IS NOT NULL
               AND owner_id IN (" . implode(',', array_fill(0, count($records), '%d')) . ')
             GROUP BY owner_id',
            ...$records
        ));
        $out = [];

        foreach ($rows ?: [] as $row) {
            $out[(int) $row['owner_id']] = (int) $row['act'];
        }

        return $out;
    }

    /**
     * Prüftor 29.12. (way back from the changelog, never from a store beside the model): the latest act that set or appended a
     * value of field `$relation` on each record, read for {@see \Taxmod\WordPress\ModelDoor::valueSetInAct()}. `how` says which:
     * `set` replaced the value (`before` is the one replaced, null: the field was empty), `appended` put values beside the ones a
     * list field had (Earth 29.12.: a «Teilenummer» list field logs «value appended», DataEntry) — `values` are all that act
     * wrote into the field, so a way back takes only those away. `after` is the last of them. A record without either is left out.
     *
     * @param list<int> $records
     * @return array<int, array{act: int, at: string, how: 'set'|'appended', before: ?string, after: ?string, values: list<string>, confirmed_by: ?int}> record → its latest setting
     */
    public static function valuesSetInActs(array $records, int $relation): array
    {
        global $wpdb;

        $records = array_values(array_unique(array_filter(array_map('intval', $records), static fn (int $id): bool => $id > 0)));

        if ($records === [] || $relation <= 0) {
            return [];
        }

        $table = Schema::table('changelog');
        $rows  = Query::rows('Wert-Akte von Saetzen lesen', $wpdb->prepare(
            "SELECT owner_id, change_group_id, what, at, before_state, after_state, confirmed_by FROM {$table}
             WHERE owner_kind = 'record_value' AND what IN ('value set', 'value appended') AND change_group_id IS NOT NULL
               AND owner_id IN (" . implode(',', array_fill(0, count($records), '%d')) . ')
             ORDER BY id DESC',
            ...$records
        ));
        $out = [];

        foreach ($rows ?: [] as $row) {
            $record = (int) $row['owner_id'];
            $act    = (int) $row['change_group_id'];
            $after  = FrozenState::parse(FieldSeal::openState($row['after_state']));

            if ($after === null || (int) $after->field('relation') !== $relation) {
                continue;
            }

            if (isset($out[$record])) {
                // Read newest first: the earlier values the same act appended join its list, in the order they were written.
                if ($out[$record]['act'] === $act && $out[$record]['how'] === 'appended' && $row['what'] === 'value appended') {
                    array_unshift($out[$record]['values'], (string) $after->field('value'));
                }

                continue;
            }

            $before       = FrozenState::parse(FieldSeal::openState($row['before_state']));
            $out[$record] = ['act' => $act, 'at' => (string) $row['at'], 'how' => $row['what'] === 'value appended' ? 'appended' : 'set',
                'before' => $before?->field('value'), 'after' => $after->field('value'), 'values' => [(string) $after->field('value')],
                'confirmed_by' => $row['confirmed_by'] === null ? null : (int) $row['confirmed_by']];
        }

        return $out;
    }
}
