<?php declare(strict_types=1);

namespace Taxmod\WordPress\Persistence;

use Taxmod\Core\Listing\Wildcard;
use Taxmod\Core\Model\NodeRecord;
use Taxmod\Core\Model\ReferenceSpace;
use Taxmod\Core\Model\RecordType;
use Taxmod\Core\Model\RelationRecord;
use Taxmod\Core\Model\TypedValue;
use Taxmod\Core\Repository\RecordRepository;
use Taxmod\WordPress\Privacy\FieldSeal;

/**
 * The data half, in its own two tables and its own id space (D-164).
 *
 * ⚠️ **`AUTO_INCREMENT` serves records** precisely because they do **not** share the model's
 * space. The model's had to be a table of its own so that nodes and relations could draw from one
 * number; here there is no such ambiguity, and a hand-built allocator on the hottest write path
 * in the system would be paid for nothing.
 *
 * @see docs/NewConcept/50-wordpress-persistence.md
 */
final class WpdbRecordRepository implements RecordRepository
{
    public function add(NodeRecord $record): int
    {
        global $wpdb;

        TileCounts::forget(TileCounts::MODEL);

        $wpdb->insert(
            Schema::table('node_records'),
            [
                'node_id'      => $record->nodeId,
                'node_version' => $record->nodeVersion,
                'created_at'   => $record->createdAt,
                // ⚠️ *Die Spalte ist `NOT NULL` mit Vorgabe, also gibt es hier keine Null-Falle —
                // anders als bei `nodes.kind`, wo `$wpdb->prepare('%s', null)` eine leere
                // Zeichenkette schrieb ([D-519](../../../docs/NewConcept/90-decision-log.md)).*
                'record_type'  => $record->recordType->value,
                // ⚠️ *`0` heisst «gehört dem Knoten» — der Normalfall und jeder Satz vor Fassung 37
                // ([D-667](../../../docs/NewConcept/90-decision-log.md)).*
                'relation_id'  => $record->relationId,
                'created_by_group_id' => ActStamp::for('node_records', 'created_by_group_id'),
            ],
            ['%d', '%d', '%s', '%s', '%d', '%d']
        );

        if ($record->recordType === RecordType::Default) {
            LivePresetReads::defaultWritten();
        }

        // *Known from here on: a value written onto it next does not make the presets read again.*
        LivePresetReads::knowRecord((int) $wpdb->insert_id, $record->nodeId, $record->recordType === RecordType::User && $record->relationId === 0);

        return (int) $wpdb->insert_id;
    }

    public function find(int $id): ?NodeRecord
    {
        global $wpdb;

        $row = Query::row('Datensatz lesen', $wpdb->prepare(
            'SELECT id, version, node_id, node_version, created_at, record_type, relation_id FROM ' . Schema::table('node_records')
                . ' WHERE id = %d',
            $id
        ));

        return $row === null ? null : $this->hydrate($row);
    }

    /**
     * Every distinct text value that starts with `$prefix` — e.g. the media library addresses the model points at.
     *
     * @return list<string>
     */
    public function textsStartingWith(string $prefix): array
    {
        global $wpdb;

        return array_map('strval', Query::column('Texte mit Anfang lesen', $wpdb->prepare(
            'SELECT DISTINCT value_text FROM ' . Schema::table('relation_records') . ' WHERE value_text LIKE %s',
            $wpdb->esc_like($prefix) . '%'
        )));
    }

    /**
     * {@see self::textsStartingWith()} for several beginnings in one pass over the value rows.
     *
     * @param  list<string> $prefixes
     * @return list<string>
     */
    public function textsStartingWithAny(array $prefixes): array
    {
        global $wpdb;

        $prefixes = array_values(array_unique(array_filter($prefixes, static fn (string $p): bool => $p !== '')));

        if ($prefixes === []) {
            return [];
        }

        return array_map('strval', Query::column('Texte mit Anfängen lesen', $wpdb->prepare(
            'SELECT DISTINCT value_text FROM ' . Schema::table('relation_records') . ' WHERE ' . implode(' OR ', array_fill(0, count($prefixes), 'value_text LIKE %s')),
            ...array_map(static fn (string $p): string => $wpdb->esc_like($p) . '%', $prefixes)
        )));
    }

    public function byIds(array $ids): array
    {
        global $wpdb;

        $ids = array_values(array_unique(array_map(intval(...), $ids)));

        if ($ids === []) {
            return [];
        }

        $rows = Query::rows('Datensätze lesen', $wpdb->prepare(
            'SELECT id, version, node_id, node_version, created_at, record_type, relation_id FROM ' . Schema::table('node_records')
                . ' WHERE id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')',
            ...$ids
        ));

        $aus = [];

        foreach ($rows as $row) {
            $satz           = $this->hydrate($row);
            $aus[$satz->id] = $satz;
        }

        return $aus;
    }

    public function countOfNode(int $nodeId): int
    {
        BlockStamps::noteRead($nodeId);
        global $wpdb;

        // ⚠️ *Dieselbe Bedingung wie {@see self::ofNode()}.*
        return (int) (Query::column('Datensaetze des Knotens zaehlen', $wpdb->prepare(
            'SELECT COUNT(*) FROM ' . Schema::table('node_records') . ' WHERE node_id = %d AND relation_id = 0',
            $nodeId
        ))[0] ?? 0);
    }

    /**
     * Which of these nodes carry records of their own — one query for all (`CD-7`), the condition of {@see self::countOfNode()}.
     *
     * @param list<int> $nodeIds
     * @return list<int>
     */
    public function nodesWithRecords(array $nodeIds): array
    {
        global $wpdb;

        $nodeIds = array_values(array_unique(array_filter($nodeIds)));

        if ($nodeIds === []) {
            return [];
        }

        return array_map('intval', Query::column('Knoten mit Saetzen', $wpdb->prepare(
            'SELECT DISTINCT node_id FROM ' . Schema::table('node_records') . ' WHERE relation_id = 0 AND node_id IN ('
            . implode(',', array_fill(0, count($nodeIds), '%d')) . ')',
            ...$nodeIds
        )));
    }

    /**
     * ⚠️ **`AND relation_id = 0`, seit Fassung 37** ([D-667](../../../docs/NewConcept/90-decision-log.md)):
     * *die Sätze **des Knotens**, nicht die seiner Verwendungsstellen. Ein Satz einer Kante trägt in
     * `node_id` weiter ihren **Halter** — sonst wüsste niemand, wohin er gehört —, und ohne diese
     * Bedingung läse die Kette des Knotens die Überschreibung **einer** Stelle als seine eigene
     * Angabe. **Gemessen, als sie fehlte: `renderer-choice-check` meldete an sechs Knoten
     * «gespeichert `table`, gezeichnet `plain`».*** Zu ihnen führt {@see self::ofRelation()}.
     */
    public function ofNode(int $nodeId): array
    {
        BlockStamps::noteRead($nodeId);
        global $wpdb;

        $rows = Query::rows('Datensaetze des Knotens lesen', $wpdb->prepare(
            'SELECT id, version, node_id, node_version, created_at, record_type, relation_id FROM ' . Schema::table('node_records') . '
             WHERE node_id = %d AND relation_id = 0 ORDER BY id ASC',
            $nodeId
        ));

        return array_map($this->hydrate(...), $rows ?: []);
    }

    /** @var array<int, array{0: int, 1: list<array<string, mixed>>}> node → the generation of presets it was read at, its default rows */
    private static array $defaultRows = [];

    public function defaultsOfNode(int $nodeId): array
    {
        BlockStamps::noteRead($nodeId);
        global $wpdb;

        // ⚠️ *Slow pages 24.12.2026: every part a booking created read all records of its node to find the preset — tens of thousands
        // of rows for a ledger line, once per line. Kept for the request until a `default` record may have changed
        // ({@see LivePresetReads::generation()}): even over the index, a node of 20 000 records cost 7 ms per created part.*
        $generation = LivePresetReads::generation();

        if (isset(self::$defaultRows[$nodeId]) && self::$defaultRows[$nodeId][0] === $generation) {
            return array_map($this->hydrate(...), self::$defaultRows[$nodeId][1]);
        }

        $rows = Query::rows('Vorgabesaetze des Knotens lesen', $wpdb->prepare(
            'SELECT id, version, node_id, node_version, created_at, record_type, relation_id FROM ' . Schema::table('node_records') . "
             WHERE node_id = %d AND relation_id = 0 AND record_type = 'default' ORDER BY id ASC",
            $nodeId
        )) ?: [];

        self::$defaultRows[$nodeId] = [$generation, $rows];

        return array_map($this->hydrate(...), $rows);
    }

    /**
     * ⚠️ *Eine Abfrage für alle Knoten, sonst kostet jede Stufe der Vorfahrenkette eine eigene
     * (`CD-7`, [D-602](../../../docs/NewConcept/90-decision-log.md)).*
     *
     * @param  list<int>                    $nodeIds
     * @return array<int, list<NodeRecord>>
     */
    public function ofNodes(array $nodeIds): array
    {
        array_map(BlockStamps::noteRead(...), array_map('intval', $nodeIds));
        global $wpdb;

        $ids = array_values(array_unique(array_filter(array_map('intval', $nodeIds))));

        if ($ids === []) {
            return [];
        }

        // ⚠️ *Jede angefragte Id bekommt einen Eintrag, auch die ohne Sätze — sonst müsste jeder
        // Aufrufer denselben `?? []` schreiben, und einer würde ihn vergessen.*
        $nachKnoten  = array_fill_keys($ids, []);
        $platzhalter = implode(',', array_fill(0, count($ids), '%d'));

        $rows = Query::rows('Datensaetze der Knoten lesen', $wpdb->prepare(
            'SELECT id, version, node_id, node_version, created_at, record_type, relation_id FROM ' . Schema::table('node_records') . '
             WHERE node_id IN (' . $platzhalter . ') AND relation_id = 0 ORDER BY id ASC',
            ...$ids
        ));

        foreach ($rows ?: [] as $row) {
            $nachKnoten[(int) $row['node_id']][] = $this->hydrate($row);
        }

        return $nachKnoten;
    }

    /**
     * ⚠️ *Eine Abfrage für alle Sätze, sonst kostet jeder Teil einer Einstellung eine eigene (`CD-7`).
     * Dieselbe Reihenfolge wie {@see self::valuesOf()} — `position`, bei Gleichstand die Id.*
     *
     * @param  list<int>                    $recordIds
     * @return array<int, list<RelationRecord>>
     */
    public function valuesOfMany(array $recordIds): array
    {
        global $wpdb;

        $ids = array_values(array_unique(array_filter(array_map('intval', $recordIds))));

        if ($ids === []) {
            return [];
        }

        // ⚠️ *Jede angefragte Id bekommt einen Eintrag, auch die ohne Werte — sonst müsste jeder
        // Aufrufer denselben `?? []` schreiben, und einer würde ihn vergessen.*
        $nachSatz    = array_fill_keys($ids, []);
        $platzhalter = implode(',', array_fill(0, count($ids), '%d'));

        $rows = Query::rows('Wertzeilen mehrerer Datensaetze lesen', $wpdb->prepare(
            'SELECT id, node_record_id, relation_id, locale, position, value_int, value_decimal, value_text, value_date, value_ref, value_ref_kind, value_precision
             FROM ' . Schema::table('relation_records') . '
             WHERE node_record_id IN (' . $platzhalter . ') ORDER BY node_record_id ASC, position ASC, id ASC',
            ...$ids
        ));

        foreach ($rows ?: [] as $r) {
            $nachSatz[(int) $r['node_record_id']][] = self::wert($r);
        }

        // D-1794: what the nodes preset lives at the record — read here, the one place every read of values passes.
        return LivePresetReads::shownOf($nachSatz);
    }

    /**
     * D-1794: the presets that live at these records — record → field → rows, marked with the node they come from — so a write
     * can tell a value the node already says from a real difference. One read for all (CD-7).
     *
     * @param list<int> $recordIds
     * @return array<int, array<int, list<RelationRecord>>>
     */
    public function livePresetsOf(array $recordIds): array
    {
        return LivePresetReads::forRecords($recordIds);
    }

    public function allowedByChoiceOf(int $recordId, int $relationId): array
    {
        LivePresetReads::forRecords([$recordId]);

        return LivePresetReads::allowedAt($recordId, $relationId);
    }

    /**
     * One row of `relation_records` as the core knows it — for a reader of the same table beside this one.
     *
     * @param array<string, string|null> $r
     */
    public static function rowOf(array $r): RelationRecord
    {
        return self::wert($r);
    }

    /**
     * D-1794: the rows of the `default` records of these nodes, each with its node — for {@see LivePresetReads}. Over the index
     * (node_id, relation_id) of the records; only the nodes of a path.
     *
     * @param list<int> $nodes
     * @return list<array<string, string|null>>
     */
    public static function presetRowsOf(array $nodes): array
    {
        global $wpdb;

        if ($nodes === []) {
            return [];
        }

        return Query::rows('Vorbelegungen der Knoten im Pfad lesen', $wpdb->prepare(
            'SELECT s.node_id, w.id, w.node_record_id, w.relation_id, w.locale, w.position, w.value_int, w.value_decimal, w.value_text, w.value_date, w.value_ref, w.value_ref_kind, w.value_precision
             FROM ' . Schema::table('node_records') . ' s
             JOIN ' . Schema::table('relation_records') . ' w ON w.node_record_id = s.id
             WHERE s.node_id IN (' . implode(',', array_fill(0, count($nodes), '%d')) . ") AND s.relation_id = 0 AND s.record_type = 'default' AND w.relation_id <> 0
             ORDER BY s.id ASC, w.position ASC, w.id ASC",
            ...$nodes
        ));
    }

    /**
     * D-1794 + D-1909: in one short read, whether a node's preset can live (a node with «Vorbelegung lebend» switched on, or a `default`
     * record that presets a read-only field) and whether any field follows a chosen node (the field setting `$follows`).
     *
     * @return array{0: bool, 1: bool}
     */
    public static function whatLives(string $switch, string $follows): array
    {
        global $wpdb;

        // ⚠️ *Starts with SELECT: a statement in brackets would count as a write (Query::watchWrites) and empty the request's memory.*
        $row = Query::rows('Lebende Vorbelegungen und abgeleitete Felder suchen', $wpdb->prepare(
            'SELECT (EXISTS(SELECT 1 FROM ' . Schema::table('settings_value') . ' WHERE attribut = %s AND node_id IS NOT NULL AND relation_id IS NULL AND aktiv = 1 AND wert_int = 1)
             OR EXISTS(SELECT 1 FROM ' . Schema::table('node_records') . ' s
              JOIN ' . Schema::table('relation_records') . ' w ON w.node_record_id = s.id
              JOIN ' . Schema::table('relations') . " r ON r.id = w.relation_id
              WHERE s.record_type = 'default' AND s.relation_id = 0 AND r.read_only = 1)) AS preset,
             EXISTS(SELECT 1 FROM " . Schema::table('settings_value') . ' WHERE attribut = %s AND relation_id IS NOT NULL AND wert_kante_id IS NOT NULL AND aktiv = 1) AS follows',
            $switch,
            $follows
        ))[0] ?? [];

        return [(string) ($row['preset'] ?? '0') === '1', (string) ($row['follows'] ?? '0') === '1'];
    }

    /**
     * D-1909: the rows of these records on these fields, in one read — for the fields a record follows a chosen node through.
     *
     * @param list<int> $records
     * @param list<int> $fields
     * @return array<int, list<RelationRecord>>
     */
    public static function rowsOnFields(array $records, array $fields): array
    {
        global $wpdb;

        if ($records === [] || $fields === []) {
            return [];
        }

        $out = [];

        foreach (Query::rows('Gewaehlte Knoten fuer abgeleitete Felder lesen', $wpdb->prepare(
            'SELECT id, node_record_id, relation_id, locale, position, value_int, value_decimal, value_text, value_date, value_ref, value_ref_kind, value_precision FROM '
            . Schema::table('relation_records') . ' WHERE relation_id IN (' . implode(',', array_fill(0, count($fields), '%d')) . ') AND node_record_id IN ('
            . implode(',', array_fill(0, count($records), '%d')) . ')',
            ...$fields,
            ...$records
        )) as $row) {
            $out[(int) $row['node_record_id']][] = self::wert($row);
        }

        return $out;
    }


    /**
     * Every stored value of these fields, whichever record holds it — for the check that measures which stored values a validator
     * would now refuse (D-1549). One read.
     *
     * @param  list<int> $relationIds
     * @return array<int, list<RelationRecord>> record id => its values in these fields
     */
    public function valuesOnFields(array $relationIds): array
    {
        global $wpdb;

        $felder = array_values(array_unique(array_filter(array_map('intval', $relationIds))));

        if ($felder === []) {
            return [];
        }

        $rows = Query::rows('Wertzeilen benannter Felder lesen', $wpdb->prepare(
            'SELECT id, node_record_id, relation_id, locale, position, value_int, value_decimal, value_text, value_date, value_ref, value_ref_kind, value_precision
             FROM ' . Schema::table('relation_records') . '
             WHERE relation_id IN (' . implode(',', array_fill(0, count($felder), '%d')) . ')
             ORDER BY node_record_id ASC, position ASC, id ASC',
            ...$felder
        ));
        $nachSatz = [];

        foreach ($rows ?: [] as $r) {
            $nachSatz[(int) $r['node_record_id']][] = self::wert($r);
        }

        return $nachSatz;
    }

    public function valuesOfNode(int $nodeId, array $relationIds): array
    {
        BlockStamps::noteRead($nodeId);
        global $wpdb;

        $felder = array_values(array_unique(array_filter(array_map('intval', $relationIds))));

        if ($felder === []) {
            return [];
        }

        // ⚠️ *Die Sätze über die Unterabfrage, nicht über eine Liste ihrer Ids: ein Knoten hat Tausende Sätze, die Feldliste ist
        // kurz ([D-1486](../../../docs/NewConcept/90-decision-log.md)). Dieselbe Bedingung wie {@see self::ofNode()}, dieselbe
        // Reihenfolge wie {@see self::valuesOfMany()}.*
        $rows = Query::rows('Wertzeilen eines Knotens in benannten Feldern lesen', $wpdb->prepare(
            'SELECT id, node_record_id, relation_id, locale, position, value_int, value_decimal, value_text, value_date, value_ref, value_ref_kind, value_precision
             FROM ' . Schema::table('relation_records') . '
             WHERE relation_id IN (' . implode(',', array_fill(0, count($felder), '%d')) . ')
               AND node_record_id IN (SELECT id FROM ' . Schema::table('node_records') . ' WHERE node_id = %d AND relation_id = 0)
             ORDER BY node_record_id ASC, position ASC, id ASC',
            ...[...$felder, $nodeId]
        ));
        $nachSatz = [];

        foreach ($rows ?: [] as $r) {
            $nachSatz[(int) $r['node_record_id']][] = self::wert($r);
        }

        if ($nachSatz === []) {
            return [];
        }

        // D-1794: presets only on the fields asked for, and only where a record holds rows here — a record without any stays out as before.
        $gefragt = array_flip($felder);

        foreach (LivePresetReads::shownOf($nachSatz, array_fill_keys(array_keys($nachSatz), $nodeId)) as $satz => $zeilen) {
            $nachSatz[$satz] = array_values(array_filter($zeilen, static fn (RelationRecord $z): bool => isset($gefragt[$z->relationId])));
        }

        return $nachSatz;
    }

    public function rawValuesOfNode(int $nodeId): array
    {
        return $this->rawValuesOf($nodeId, null);
    }

    /**
     * Load time 22.12. ({@see NodeSnapshots}, {@see ChronicleWindow}): the raw values of these records, as {@see rawValuesOfNode()} gives
     * them — only those that are records of this node now; a record gone or moved elsewhere is not in the answer.
     *
     * @param list<int> $recordIds
     * @return array<int, array<int, list<string>>> record id → relation id → values
     */
    public function rawValuesOfRecords(int $nodeId, array $recordIds): array
    {
        $recordIds = array_values(array_unique(array_filter(array_map('intval', $recordIds))));

        return $recordIds === [] ? [] : $this->rawValuesOf($nodeId, $recordIds);
    }

    /**
     * @param list<int>|null $only these records of the node, or all
     * @return array<int, array<int, list<string>>>
     */
    private function rawValuesOf(int $nodeId, ?array $only): array
    {
        BlockStamps::noteRead($nodeId);
        global $wpdb;

        $nachSatz = [];
        $marken   = $only === null ? '' : implode(',', array_fill(0, count($only), '%d'));
        $nur      = $only === null ? '' : ' AND id IN (' . $marken . ')';
        $nurS     = $only === null ? '' : ' AND s.id IN (' . $marken . ')';
        $werte    = [$nodeId, ...($only ?? [])];

        foreach (Query::column('Satz-Ids eines Knotens lesen', $wpdb->prepare(
            'SELECT id FROM ' . Schema::table('node_records') . ' WHERE node_id = %d AND relation_id = 0' . $nur . ' ORDER BY id ASC',
            $werte
        )) as $id) {
            $nachSatz[(int) $id] = [];
        }

        // ⚠️ *Dieselbe Bedingung und dieselbe Reihenfolge wie {@see self::valuesOfNode()}; was «der Rohwert» einer Zeile ist,
        // sagt {@see TypedValue::rawOf()} — dieselbe Stelle, aus der auch `rawValue()` liest. Kein Objekt je Zeile.*
        // ⚠️ *Die Datenbank ordnet nur nach dem Satz, und das liefert ihr der Index ohne Sortierlauf. Nach `position, id`
        // ordnet diese Methode selbst, je Satz: ein `ORDER BY` über alle drei zwingt die Datenbank, jede Zeile samt
        // ihrem Text in eine Zwischentabelle zu legen und zu sortieren (D-1492).*
        $satz   = 0;
        $zeilen = [];
        $ablegen = static function () use (&$nachSatz, &$satz, &$zeilen): void {
            if (count($zeilen) > 1) {
                usort($zeilen, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
            }

            foreach ($zeilen as [, , $relation, $roh]) {
                $nachSatz[$satz][$relation][] = $roh;
            }

            $zeilen = [];
        };

        // D-1514: key and confidential edges before the stream — inside it no other statement can run.
        FieldSeal::ready();

        Query::each('Rohwerte eines Knotens lesen', $wpdb->prepare(
            'SELECT w.node_record_id, w.relation_id, w.position, w.id, w.value_int, w.value_decimal, w.value_text, w.value_date, w.value_ref, w.value_precision
             FROM ' . Schema::table('node_records') . ' s
             JOIN ' . Schema::table('relation_records') . ' w ON w.node_record_id = s.id
             WHERE s.node_id = %d AND s.relation_id = 0' . $nurS . '
             ORDER BY s.id ASC',
            $werte
        ), static function (array $r) use (&$satz, &$zeilen, $ablegen): void {
            if ((int) $r['node_record_id'] !== $satz) {
                $ablegen();
                $satz = (int) $r['node_record_id'];
            }

            $zeilen[] = [(int) $r['position'], (int) $r['id'], (int) $r['relation_id'], TypedValue::rawOf(
                $r['value_int'] === null ? null : (int) $r['value_int'],
                StoredDecimal::read($r['value_decimal']),
                FieldSeal::openText($r['value_text'] === null ? null : (string) $r['value_text']),
                $r['value_date'],
                $r['value_ref'] === null ? null : (int) $r['value_ref'],
                $r['value_date'] === null ? null : \Taxmod\Core\Model\ValuePrecision::tryFrom((string) ($r['value_precision'] ?? '')),
            )];
        }, '#' . $nodeId);
        $ablegen();

        return self::withRawPresets($nachSatz, $nodeId);
    }

    /**
     * D-1794: the live presets laid over the raw values of one node's records, in the raw shape (record → field → raw values).
     *
     * @param array<int, array<int, list<string>>> $nachSatz
     * @return array<int, array<int, list<string>>>
     */
    private static function withRawPresets(array $nachSatz, int $nodeId): array
    {
        if ($nachSatz === []) {
            return $nachSatz;
        }

        foreach (LivePresetReads::forRecords(array_keys($nachSatz), array_fill_keys(array_keys($nachSatz), $nodeId)) as $satz => $felder) {
            foreach ($felder as $feld => $zeilen) {
                if (LivePresetReads::isReadOnly($feld, $satz) || ! isset($nachSatz[$satz][$feld])) {
                    $nachSatz[$satz][$feld] = array_map(static fn (RelationRecord $z): string => $z->value->rawValue(), $zeilen);
                }
            }
        }

        return $nachSatz;
    }

    /** @param array<string, string|null> $r eine Zeile aus `relation_records` */
    private static function wert(array $r): RelationRecord
    {
        return new RelationRecord(
            (int) $r['node_record_id'],
            (int) $r['relation_id'],
            (string) $r['locale'],
            TypedValue::fromStorage(
                $r['value_int'] === null ? null : (int) $r['value_int'],
                StoredDecimal::read($r['value_decimal']),
                FieldSeal::openText($r['value_text'] === null ? null : (string) $r['value_text']),
                $r['value_date'] === null ? null : (string) $r['value_date'],
                $r['value_ref'] === null ? null : (int) $r['value_ref'],
                ReferenceSpace::tryFrom((string) ($r['value_ref_kind'] ?? '')),
                \Taxmod\Core\Model\ValuePrecision::tryFrom((string) ($r['value_precision'] ?? '')),
            ),
            (int) $r['id'],
            (int) $r['position'],
        );
    }

    public function valuesOf(int $recordId): array
    {
        global $wpdb;

        $rows = Query::rows('Wertzeilen des Datensatzes lesen', $wpdb->prepare(
            // ⚠️ *Nach `position` geordnet und **bei Gleichstand nach der Id**
            // ([D-530](../../../docs/NewConcept/90-decision-log.md)): so hat auch ein Feld, dem
            // niemand eine Reihenfolge gegeben hat, eine stabile — die des Eintragens.*
            'SELECT id, node_record_id, relation_id, locale, position, value_int, value_decimal, value_text, value_date, value_ref, value_ref_kind, value_precision
             FROM ' . Schema::table('relation_records') . '
             WHERE node_record_id = %d ORDER BY position ASC, id ASC',
            $recordId
        ));

        $eigene = array_map(static fn (array $r): RelationRecord => self::wert($r), $rows ?: []);

        return LivePresetReads::shownOf([$recordId => $eigene])[$recordId] ?? $eigene;
    }

    public function referrersOf(int $recordId): array
    {
        global $wpdb;

        $rows = Query::rows('Verweise auf einen Datensatz lesen', $wpdb->prepare(
            'SELECT id, node_record_id, relation_id, locale, position, value_int, value_decimal, value_text, value_date, value_ref, value_ref_kind, value_precision
             FROM ' . Schema::table('relation_records') . '
             WHERE value_ref_kind = \'record\' AND value_ref = %d
             ORDER BY relation_id ASC, node_record_id ASC',
            $recordId
        ));

        return array_map(static fn (array $r): RelationRecord => self::wert($r), $rows);
    }

    public function nodeReferrers(int $nodeId): array
    {
        BlockStamps::noteRead($nodeId);
        global $wpdb;

        $rows = Query::rows('Verweise auf einen Knoten lesen', $wpdb->prepare(
            'SELECT id, node_record_id, relation_id, locale, position, value_int, value_decimal, value_text, value_date, value_ref, value_ref_kind, value_precision
             FROM ' . Schema::table('relation_records') . '
             WHERE value_ref_kind = \'node\' AND value_ref = %d
             ORDER BY relation_id ASC, node_record_id ASC, position ASC',
            $nodeId
        ));

        return array_map(static fn (array $r): RelationRecord => self::wert($r), $rows);
    }

    public function nodeReferrerCounts(array $nodeIds): array
    {
        global $wpdb;

        $ids = array_values(array_unique(array_filter(array_map('intval', $nodeIds))));

        if ($ids === []) {
            return [];
        }

        $platzhalter = implode(',', array_fill(0, count($ids), '%d'));

        // D-1474: a setting that names the node (e.g. a group's preset, D-1379) counts too — deleting would leave it pointing at the trash.
        $rows = Query::rows('Verweise auf mehrere Knoten zaehlen', $wpdb->prepare(
            'SELECT value_ref, COUNT(*) AS anzahl FROM (
                 SELECT value_ref FROM ' . Schema::table('relation_records') . ' WHERE value_ref_kind = \'node\' AND value_ref IN (' . $platzhalter . ')
                 UNION ALL
                 SELECT wert_knoten_id AS value_ref FROM ' . Schema::table('settings_value') . ' WHERE wert_knoten_id IN (' . $platzhalter . ')
             ) verweise
             GROUP BY value_ref',
            ...$ids,
            ...$ids
        ));

        $aus = [];

        foreach ($rows as $r) {
            $aus[(int) $r['value_ref']] = (int) $r['anzahl'];
        }

        return $aus;
    }

    /**
     * How many value rows and how many records each field holds, every field in one read — the «Zahl der Werte» of the field
     * list (konzept.md §8 M-b). Read only.
     *
     * @return array<int, array{values: int, records: int}> relation id => counts; a field without values is missing
     */
    public function valueCountsByField(): array
    {
        $rows = Query::rows('Werte je Feld zaehlen', 'SELECT relation_id, COUNT(*) AS werte, COUNT(DISTINCT node_record_id) AS saetze FROM '
            . Schema::table('relation_records') . ' GROUP BY relation_id');

        $aus = [];

        foreach ($rows as $r) {
            $aus[(int) $r['relation_id']] = ['values' => (int) $r['werte'], 'records' => (int) $r['saetze']];
        }

        return $aus;
    }

    public function referrersOfMany(array $recordIds): array
    {
        global $wpdb;

        $ids = array_values(array_unique(array_filter(array_map('intval', $recordIds))));

        if ($ids === []) {
            return [];
        }

        $platzhalter = implode(',', array_fill(0, count($ids), '%d'));

        $rows = Query::rows('Verweise auf mehrere Datensaetze lesen', $wpdb->prepare(
            'SELECT id, node_record_id, relation_id, locale, position, value_int, value_decimal, value_text, value_date, value_ref, value_ref_kind, value_precision
             FROM ' . Schema::table('relation_records') . '
             WHERE value_ref_kind = \'record\' AND value_ref IN (' . $platzhalter . ')
             ORDER BY relation_id ASC, node_record_id ASC',
            ...$ids
        ));

        $aus = [];

        foreach ($rows as $r) {
            $aus[(int) $r['value_ref']][] = self::wert($r);
        }

        return $aus;
    }

    /**
     * The records whose field `$relation` points at one of these records — ids only, the field asked in the statement
     * (review 2026-11-17, Befund 12: {@see \Taxmod\WordPress\ModelDoor::referrers()} read every reference with its values and
     * filtered the field afterwards).
     *
     * @param list<int> $recordIds
     * @return list<int>
     */
    public function referringRecords(array $recordIds, int $relationId): array
    {
        global $wpdb;

        $ids = array_values(array_unique(array_filter(array_map('intval', $recordIds))));

        if ($ids === []) {
            return [];
        }

        $platzhalter = implode(',', array_fill(0, count($ids), '%d'));

        return array_map('intval', Query::column('Verweisende Datensaetze eines Feldes lesen', $wpdb->prepare(
            'SELECT DISTINCT node_record_id
             FROM ' . Schema::table('relation_records') . '
             WHERE value_ref_kind = \'record\' AND relation_id = %d AND value_ref IN (' . $platzhalter . ')
             ORDER BY node_record_id ASC',
            $relationId,
            ...$ids
        )));
    }

    public function holdersOf(array $recordIds): array
    {
        global $wpdb;

        $ids = array_values(array_unique(array_filter(array_map('intval', $recordIds))));

        if ($ids === []) {
            return [];
        }

        $platzhalter = implode(',', array_fill(0, count($ids), '%d'));

        // ⚠️ *`value_ref` ist der Sprung **zwischen** Datensätzen. Ein Verweis auf einen Knoten steht in
        // derselben Spalte — **seit TASK-005 sagt `value_ref_kind`, welcher von beiden gemeint ist**,
        // und die Abfrage fragt nur noch die Datensatzverweise. Vorher hätte ein Knoten mit der Nummer
        // eines Datensatzes hier mitgeliefert; heute nicht mehr.*
        $rows = Query::rows('Halter der Datensaetze lesen', $wpdb->prepare(
            'SELECT id, node_record_id, relation_id, locale, position, value_int, value_decimal, value_text, value_date, value_ref, value_ref_kind, value_precision
             FROM ' . Schema::table('relation_records') . '
             WHERE value_ref_kind = \'record\' AND value_ref IN (' . $platzhalter . ')
             ORDER BY value_ref ASC, id ASC',
            ...$ids
        ));

        // ⚠️ **«Abfrage kaputt» heisst nicht «nichts gefunden»** — und «keine Teile» ist hier eine
        // Aussage, die auf dem Schirm landet. *Die Unterscheidung stand einmal nur an dieser einen
        // Stelle; sie steht jetzt in {@see Query} und gilt für jede Lesung.*
        $aus = [];

        foreach ($rows as $r) {
            $ziel = (int) $r['value_ref'];

            if (isset($aus[$ziel])) {
                continue;
            }

            $aus[$ziel] = self::wert($r);
        }

        return $aus;
    }

    /**
     * The record each part belongs to: the holder that keeps it through a composition field — never one that only points at it
     * (an order line choosing a material, a post naming its place).
     *
     * ⚠️ *Abnahme L3.2 (Slot 4, 22.12.): a distributor's number scanned led to an order line, not to its material — the material
     * part was lifted on along the order line's «Material» field, the first holder {@see holdersOf()} found.*
     *
     * @param list<int> $recordIds
     * @return array<int, int> part → owner
     */
    public function ownersOfParts(array $recordIds): array
    {
        global $wpdb;

        $ids = array_values(array_unique(array_filter(array_map('intval', $recordIds))));

        if ($ids === []) {
            return [];
        }

        $rows = Query::rows('Eigentuemer der Teile lesen', $wpdb->prepare(
            'SELECT v.value_ref AS part, MIN(v.node_record_id) AS owner
             FROM ' . Schema::table('relation_records') . ' v
             JOIN ' . Schema::table('relations') . " r ON r.id = v.relation_id AND r.kind = 'composition'
             WHERE v.value_ref_kind = 'record' AND v.value_ref IN (" . implode(',', array_fill(0, count($ids), '%d')) . ')
             GROUP BY v.value_ref',
            ...$ids
        ));

        $owners = [];

        foreach ($rows as $r) {
            $owners[(int) $r['part']] = (int) $r['owner'];
        }

        return $owners;
    }

    /**
     * Einen Wert schreiben — **einfügen, wenn er keine Id hat, sonst genau diese Zeile ändern**.
     *
     * ⚠️ **Hier stand `$wpdb->replace()` auf dem Schlüssel `(node_record_id, path, locale)`, und das war
     * der ganze Grund für eine erfundene laufende Nummer** ([D-530](../../../docs/NewConcept/90-decision-log.md)).
     * *Drei Werte eines Feldes teilen sich eine Kante und damit einen Pfad — `replace()` behielt einen
     * davon. **Der Eigentümer sah es sofort:** «warum führen wir jetzt eine neue Zahl ein, wo wir doch
     * die Id des Records haben?»*
     *
     * ⚠️ *`insert()` und `update()` statt `replace()`: `replace` löscht und schreibt neu, **die Zeile
     * bekäme also bei jedem Speichern eine neue Id** — und an der Id hängt jetzt, welcher Wert das ist.*
     */
    public function putValue(RelationRecord $value, ?int $nodeId = null): int
    {
        global $wpdb;

        // D-1578: whether a text is confidential may depend on the record's node; the writer names it, the chronicle reads it here.
        if ($nodeId !== null) {
            FieldSeal::knowRecordNode($value->recordId, $nodeId);
        }

        TileCounts::forget(TileCounts::MODEL);
        LivePresetReads::defaultWritten($value->recordId);

        $spalten = [
            'node_record_id'     => $value->recordId,
            'relation_id'       => $value->relationId,
            'locale'        => $value->locale,
            'position'      => $value->position,
            'value_int'     => $value->value->int,
            'value_decimal' => $value->value->decimal,
            // D-1514: a confidential edge stores its text sealed — here, the one place a value row is written.
            'value_text'    => FieldSeal::sealText($value->relationId, $value->value->text, $nodeId ?? FieldSeal::nodeOfRecord($value->recordId)),
            'value_date'    => $value->value->date,
            'value_ref'     => $value->value->reference,
            // ⚠️ *Der Raum wird **mitgeschrieben**, nicht abgeleitet: sobald jede Tabelle ihren eigenen
            // Id-Raum hat (TASK-004), sagt die Nummer allein nicht mehr, auf welche Tabelle sie zeigt.*
            'value_ref_kind' => $value->value->referenceSpace?->value,
            // ⚠️ *Wie genau ein Datum bekannt ist (D-932) — `null` heisst ganz.*
            'value_precision' => $value->value->precision?->value,
        ];

        $formate = ['%d', '%d', '%s', '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s'];

        if ($value->id === null) {
            $wpdb->insert(
                Schema::table('relation_records'),
                [...$spalten, 'created_by_group_id' => ActStamp::for('relation_records', 'created_by_group_id')],
                [...$formate, '%d']
            );

            // ⚠️ *Die Spalte hat die Vorgabe `1`, also ist das die Version der neuen Zeile — gelesen
            // aus dem Schema und nicht geraten ({@see Schema}).*
            return 1;
        }

        // ⚠️ **Zuerst die alte Zeile in den Schatten, dann schreiben** ([D-536](../../../docs/NewConcept/90-decision-log.md)).
        // *Umgekehrt hielte der Schatten zweimal den neuen Wert.*
        Shadow::keepOne('relation_records', $value->id);

        // ⚠️ *Die Version wird hier gezählt und nicht im Kern: **`RelationRecord` trägt sie nicht**, weil
        // eine Version eine Aussage über die Zeile im Speicher ist und nicht über den Wert. Ohne das
        // Hochzählen träfe jedes Aufheben denselben Schlüssel `(id, 1)` und der Schatten hielte nur
        // den ersten Zustand.*
        $spalten['version'] = 1 + (int) Query::value('Version der Wertzeile lesen', $wpdb->prepare(
            'SELECT version FROM ' . Schema::table('relation_records') . ' WHERE id = %d',
            $value->id
        ));

        $wpdb->update(
            Schema::table('relation_records'),
            $spalten,
            ['id' => $value->id],
            [...$formate, '%d'],
            ['%d']
        );

        return $spalten['version'];
    }

    /**
     * Genau eine Wertzeile entfernen.
     *
     * ⚠️ *Über die Id, weil mehrere Werte eines Feldes denselben Pfad tragen
     * ([D-530](../../../docs/NewConcept/90-decision-log.md)) — über den Pfad träfe es alle.*
     */
    public function forgetValueById(int $id): ?int
    {
        global $wpdb;

        TileCounts::forget(TileCounts::MODEL);
        LivePresetReads::defaultWritten();

        // ⚠️ *Vor dem Löschen gelesen: die Version, die diese Änderung erzeugt hat, ist die, mit der
        // die Zeile in den Schatten geht — das Aufheben zählt sie nicht hoch.*
        $version = $this->versionOfValues('id = %d', [$id]);

        Shadow::keepOne('relation_records', $id, true);

        $wpdb->delete(Schema::table('relation_records'), ['id' => $id], ['%d']);

        return $version;
    }

    /**
     * Die höchste Version, die unter dieser Bedingung in `relation_records` steht — oder `null`.
     *
     * @param list<int|string> $args
     */
    private function versionOfValues(string $where, array $args): ?int
    {
        global $wpdb;

        $wert = Query::value('Version der Wertzeile vor dem Entfernen lesen', $wpdb->prepare(
            'SELECT MAX(version) FROM ' . Schema::table('relation_records') . ' WHERE ' . $where,
            ...$args
        ));

        return $wert === null ? null : (int) $wert;
    }

    /**
     * Einen ganzen Datensatz entfernen -- erst seine Werte, dann ihn selbst.
     *
     * WICHTIG: In dieser Reihenfolge, sonst zeigen die Werte auf nichts mehr und die
     * Schattenzeile haette keinen Datensatz, zu dem sie gehoert.
     */
    public function forgetRecord(int $id): ?int
    {
        global $wpdb;

        TileCounts::forget(TileCounts::MODEL);
        LivePresetReads::recordChanged($id);

        $version = Query::value('Version des Datensatzes vor dem Entfernen lesen', $wpdb->prepare(
            'SELECT version FROM ' . Schema::table('node_records') . ' WHERE id = %d',
            $id
        ));

        Shadow::keep('relation_records', 'node_record_id = %d', [$id], true);
        $wpdb->delete(Schema::table('relation_records'), ['node_record_id' => $id], ['%d']);

        Shadow::keepOne('node_records', $id, true);
        $wpdb->delete(Schema::table('node_records'), ['id' => $id], ['%d']);

        return $version === null ? null : (int) $version;
    }

    /**
     * Die Art eines bestehenden Datensatzes umstellen — mit Version und Schattenzeile.
     *
     * ⚠️ **Erst in den Schatten, dann schreiben** ([D-536](../../../docs/NewConcept/90-decision-log.md)),
     * *dieselbe Reihenfolge wie bei einer Wertzeile: umgekehrt hielte der Schatten zweimal die neue
     * Art, und der Zustand davor waere nirgends.*
     */
    public function retypeRecord(int $id, RecordType $kind): ?int
    {
        global $wpdb;

        TileCounts::forget(TileCounts::MODEL);
        LivePresetReads::recordChanged($id);

        $version = Query::value('Version des Datensatzes vor dem Umstellen lesen', $wpdb->prepare(
            'SELECT version FROM ' . Schema::table('node_records') . ' WHERE id = %d',
            $id
        ));

        if ($version === null) {
            return null;
        }

        Shadow::keepOne('node_records', $id);

        $neu = 1 + (int) $version;

        $wpdb->update(
            Schema::table('node_records'),
            ['record_type' => $kind->value, 'version' => $neu],
            ['id' => $id],
            ['%s', '%d'],
            ['%d']
        );

        return $neu;
    }

    public function versionsOf(array $ids, bool $lock = false): array
    {
        global $wpdb;

        $ids = array_values(array_unique(array_filter(array_map(intval(...), $ids), static fn (int $id): bool => $id > 0)));

        if ($ids === []) {
            return [];
        }

        // ⚠️ *`FOR UPDATE` is the current read and holds the rows to the end of the transaction (D-1148): a second save of the same
        // record waits here until the first has committed, and then sees the version the first one raised — the check and the write
        // cannot interleave. SQLite has no row locks and serialises every write anyway, so there the plain read is the same answer.*
        $sperre = $lock && ! self::onSqlite() ? ' FOR UPDATE' : '';
        $rows   = Query::rows('Versionen der Sätze lesen', $wpdb->prepare(
            'SELECT id, version FROM ' . Schema::table('node_records') . ' WHERE id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')' . $sperre,
            ...$ids
        ));
        $aus    = [];

        foreach ($rows as $row) {
            $aus[(int) $row['id']] = (int) $row['version'];
        }

        return $aus;
    }

    public function touch(int $id): ?int
    {
        global $wpdb;

        $version = Query::value('Version des Datensatzes vor dem Stempeln lesen', $wpdb->prepare(
            'SELECT version FROM ' . Schema::table('node_records') . ' WHERE id = %d' . (self::onSqlite() ? '' : ' FOR UPDATE'),
            $id
        ));

        if ($version === null) {
            return null;
        }

        // ⚠️ *Like every other raise of a version: the state it leaves goes to the shadow first, so `(id, version)` stays a key there.*
        Shadow::keepOne('node_records', $id);

        $neu = 1 + (int) $version;

        $wpdb->update(Schema::table('node_records'), ['version' => $neu], ['id' => $id], ['%d'], ['%d']);

        return $neu;
    }

    /** The cloud VM runs WordPress on the SQLite drop-in; it knows no `FOR UPDATE` and needs none. */
    private static function onSqlite(): bool
    {
        return defined('DB_ENGINE') && DB_ENGINE === 'sqlite';
    }

    public function moveRecord(int $id, int $nodeId): ?int
    {
        global $wpdb;

        TileCounts::forget(TileCounts::MODEL);
        \Taxmod\WordPress\Privacy\FieldSealJob::lookThroughAgain();
        LivePresetReads::recordChanged($id);

        $version = Query::value('Version des Datensatzes vor dem Verschieben lesen', $wpdb->prepare(
            'SELECT version FROM ' . Schema::table('node_records') . ' WHERE id = %d',
            $id
        ));

        if ($version === null) {
            return null;
        }

        Shadow::keepOne('node_records', $id);

        $neu = 1 + (int) $version;

        $wpdb->update(
            Schema::table('node_records'),
            ['node_id' => $nodeId, 'version' => $neu],
            ['id' => $id],
            ['%d', '%d'],
            ['%d']
        );

        return $neu;
    }

    public function forgetValue(int $recordId, int $relationId, string $locale): ?int
    {
        global $wpdb;

        TileCounts::forget(TileCounts::MODEL);
        LivePresetReads::defaultWritten($recordId);

        $version = $this->versionOfValues(
            'node_record_id = %d AND relation_id = %d AND locale = %s',
            [$recordId, $relationId, $locale]
        );

        // ⚠️ **Sie verschwindet aus der lebenden Tabelle und bleibt im Schatten**
        // ([D-536](../../../docs/NewConcept/90-decision-log.md), [D-537](../../../docs/NewConcept/90-decision-log.md)).
        // *Der Eigentümer: «auch wenn es gelöscht ist, nur mit Löschkennzeichen versehen». **In der
        // lebenden Tabelle gibt es kein Kennzeichen** — ein Wert ist da oder er ist nicht da.*
        Shadow::keep('relation_records', 'node_record_id = %d AND relation_id = %d AND locale = %s', [$recordId, $relationId, $locale], true);

        // ⚠️ The row disappears, and the attribute is **unanswered** — which is a third state
        // beside a value and an explicit nothing, and collapsing it would lose it for good.
        $wpdb->delete(
            Schema::table('relation_records'),
            ['node_record_id' => $recordId, 'relation_id' => $relationId, 'locale' => $locale],
            ['%d', '%d', '%s']
        );

        return $version;
    }

    public function findByRelationValue(int $relationId, TypedValue $value): array
    {
        global $wpdb;

        // ⚠️ This is the query D-134 was designed for: the relation is indexed, so *which parts are
        // 4k7* is one lookup rather than a walk through every record.
        [$column, $bound] = match (true) {
            $value->int !== null       => ['value_int', $value->int],
            $value->decimal !== null   => ['value_decimal', $value->decimal],
            $value->date !== null      => ['value_date', $value->date],
            $value->reference !== null => ['value_ref', $value->reference],
            default                    => ['value_text', (string) $value->text],
        };

        // D-1514: a sealed text equals nothing in SQL — it is opened and compared here. D-1578: on the same edge other records
        // may hold it plain (an organisation's name), so both are asked.
        $sealed = $column === 'value_text' && FieldSeal::isConfidential($relationId)
            ? $this->confidentialMatches(null, $relationId, static fn (string $text): bool => $text === (string) $bound)
            : [];

        $ids = Query::column('Datensaetze zu einem Kantenwert lesen', $wpdb->prepare(
            'SELECT DISTINCT node_record_id FROM ' . Schema::table('relation_records') . "
             WHERE relation_id = %d AND {$column} = %s",
            $relationId,
            $bound
        ));

        return array_values(array_unique([...array_map(intval(...), $ids ?: []), ...$sealed]));
    }

    public function recordsHoldingText(array $relationIds, array $texts): array
    {
        global $wpdb;

        $relations = array_values(array_unique(array_filter(array_map(intval(...), $relationIds))));
        $texts     = array_values(array_unique(array_filter(array_map(trim(...), $texts), static fn (string $text): bool => $text !== '')));

        if ($relations === [] || $texts === []) {
            return [];
        }

        $ids = Query::column('Saetze mit gescanntem Text lesen', $wpdb->prepare(
            'SELECT DISTINCT node_record_id FROM ' . Schema::table('relation_records') . '
             WHERE relation_id IN (' . implode(',', array_fill(0, count($relations), '%d')) . ')
             AND value_text IN (' . implode(',', array_fill(0, count($texts), '%s')) . ')',
            ...$relations,
            ...$texts
        ));

        return array_map(intval(...), $ids ?: []);
    }

    public function recordsWithValuesOn(int $relationId): array
    {
        global $wpdb;

        $ids = Query::column('Saetze mit Werten an einer Kante lesen', $wpdb->prepare(
            'SELECT DISTINCT node_record_id FROM ' . Schema::table('relation_records') . ' WHERE relation_id = %d',
            $relationId
        ));

        return array_map(intval(...), $ids ?: []);
    }

    public function recordsMatching(array $nodeIds, array $conditions, int $limit): array
    {
        array_map(BlockStamps::noteRead(...), array_map('intval', $nodeIds));
        global $wpdb;

        $ids = array_values(array_unique(array_filter(array_map('intval', $nodeIds))));

        if ($ids === [] || $conditions === [] || $limit < 1) {
            return [];
        }

        $sql    = 'SELECT r.id FROM ' . Schema::table('node_records') . ' r WHERE r.node_id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')'
            . " AND r.relation_id = 0 AND r.record_type <> 'settings'";
        $params = $ids;

        foreach ($conditions as $bedingung) {
            $knoten = array_values(array_filter(array_map('intval', $bedingung['nodes'])));
            [$woerter, $mehr] = $this->everyWord($ids, null, (string) $bedingung['text']);
            $sql   .= ' AND (' . $woerter;
            $params = [...$params, ...$mehr];

            if ($knoten !== []) {
                $sql   .= ' OR r.node_id IN (' . implode(',', array_fill(0, count($knoten), '%d')) . ')';
                $params = [...$params, ...$knoten];
            }

            $sql .= ')';
        }

        // *Live-Check 64: Sätze unter einem Knoten, dessen Name trifft, zuerst — sonst verdrängten neuere Treffer im Text (Mainboards mit
        // «Stiftleiste» in der Beschreibung) die Stiftleisten selbst aus den gelesenen Kandidaten.*
        $namen = array_values(array_unique(array_filter(array_map('intval', array_merge(...array_map(static fn (array $b): array => $b['nodes'], $conditions))))));

        if ($namen !== []) {
            $sql   .= ' ORDER BY CASE WHEN r.node_id IN (' . implode(',', array_fill(0, count($namen), '%d')) . ') THEN 0 ELSE 1 END, r.id DESC LIMIT %d';
            $params = [...$params, ...$namen];
        } else {
            $sql .= ' ORDER BY r.id DESC LIMIT %d';
        }

        $params[] = $limit;

        return array_map(intval(...), Query::column('Saetze unter Model suchen', $wpdb->prepare($sql, ...$params)) ?: []);
    }

    public function recordsWhere(array $nodeIds, array $conditions, int $limit, int $offset): array
    {
        array_map(BlockStamps::noteRead(...), array_map('intval', $nodeIds));
        global $wpdb;

        $ids = array_values(array_unique(array_filter(array_map('intval', $nodeIds))));

        if ($ids === [] || $limit < 1) {
            return ['total' => 0, 'ids' => []];
        }

        $werte  = Schema::table('relation_records');
        // ⚠️ *Parts count too (a position of a transaction is a part of its head, D-1097): only settings records stay out.*
        $where  = 'r.node_id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ") AND r.record_type <> 'settings'";
        $params = $ids;

        foreach ($conditions as $bedingung) {
            $feld   = (int) $bedingung['field'];
            $values = array_values(array_map('strval', $bedingung['values']));
            $aufFeld = $feld > 0 ? ' AND v.relation_id = %d' : '';
            $exists  = 'EXISTS (SELECT 1 FROM ' . $werte . ' v WHERE v.node_record_id = r.id' . $aufFeld;

            if ($bedingung['op'] === 'empty' || $bedingung['op'] === 'not_empty') {
                $where .= ($bedingung['op'] === 'empty' ? ' AND NOT ' : ' AND ') . $exists . ')';
                $params = [...$params, ...($feld > 0 ? [$feld] : [])];

                continue;
            }

            // Night run 02.01.2027: «materials some stock article points at» without reading the stock — a reference from any record
            // through this field to the record asked.
            if ($bedingung['op'] === 'referenced' || $bedingung['op'] === 'not_referenced') {
                $where .= ($bedingung['op'] === 'not_referenced' ? ' AND NOT ' : ' AND ') . 'EXISTS (SELECT 1 FROM ' . $werte
                    . " v WHERE v.relation_id = %d AND v.value_ref_kind = 'record' AND v.value_ref = r.id)";
                $params = [...$params, $feld];

                continue;
            }

            if ($bedingung['op'] === 'contains') {
                [$woerter, $mehr] = $this->everyWord($ids, $feld > 0 ? $feld : null, (string) ($values[0] ?? ''));
                $where .= ' AND ' . $woerter;
                $params = [...$params, ...$mehr];

                continue;
            }

            if ($bedingung['op'] === \Taxmod\Core\Repository\DateBetween::OP) {
                // Live-Check 53: a date field as a date-time, or a text that starts with a day; both days included.
                $tage   = \Taxmod\Core\Repository\DateBetween::of(...$values);
                $where .= ' AND ' . $exists . ' AND (DATE(v.value_date) BETWEEN %s AND %s OR LEFT(v.value_text, 10) BETWEEN %s AND %s))';
                $params = [...$params, ...($feld > 0 ? [$feld] : []), $tage->from, $tage->to, $tage->from, $tage->to];

                continue;
            }

            // *eq / in: the value as the column it can be stored in — text always, a whole number also as number and reference,
            // a decimal as decimal, a day as date.*
            $zahlen = array_values(array_filter($values, static fn (string $v): bool => preg_match('/^-?\d+$/', $v) === 1));
            $dez    = array_values(array_filter($values, static fn (string $v): bool => is_numeric($v)));
            $tage   = array_values(array_filter($values, static fn (string $v): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1));
            $oder   = ['v.value_text IN (' . implode(',', array_fill(0, count($values), '%s')) . ')'];
            $teil   = $values;

            if ($zahlen !== []) {
                $oder[] = 'v.value_int IN (' . implode(',', array_fill(0, count($zahlen), '%d')) . ')';
                $oder[] = 'v.value_ref IN (' . implode(',', array_fill(0, count($zahlen), '%d')) . ')';
                $teil   = [...$teil, ...$zahlen, ...$zahlen];
            }

            if ($dez !== []) {
                $oder[] = 'v.value_decimal IN (' . implode(',', array_fill(0, count($dez), '%s')) . ')';
                $teil   = [...$teil, ...$dez];
            }

            if ($tage !== []) {
                $oder[] = 'DATE(v.value_date) IN (' . implode(',', array_fill(0, count($tage), '%s')) . ')';
                $teil   = [...$teil, ...$tage];
            }

            [$offen, $mehr] = self::orIdIn($this->confidentialMatches($ids, $feld > 0 ? $feld : null, static fn (string $text): bool => in_array($text, $values, true)));
            $where .= ' AND (' . $exists . ' AND (' . implode(' OR ', $oder) . '))' . $offen . ')';
            $params = [...$params, ...($feld > 0 ? [$feld] : []), ...$teil, ...$mehr];
        }

        $von   = ' FROM ' . Schema::table('node_records') . ' r WHERE ' . $where;
        $total = (int) Query::value('Saetze nach Bedingungen zaehlen', $wpdb->prepare('SELECT COUNT(*)' . $von, ...$params));
        $seite = $total === 0 ? [] : Query::column('Saetze nach Bedingungen lesen', $wpdb->prepare(
            'SELECT r.id' . $von . ' ORDER BY r.id ASC LIMIT %d OFFSET %d',
            ...[...$params, $limit, max(0, $offset)]
        ));

        return ['total' => $total, 'ids' => array_map(intval(...), $seite ?: [])];
    }

    /**
     * Which of these fields hold a value at which of these records — ids only, one statement (night run 02.01.2027: the gaps of
     * 300 materials without reading their values).
     *
     * @param list<int> $recordIds
     * @param list<int> $relationIds
     * @return array<int, list<int>> record id => the relation ids among those asked that hold a value there
     */
    public function filledFields(array $recordIds, array $relationIds): array
    {
        global $wpdb;

        $ids    = array_values(array_unique(array_filter(array_map('intval', $recordIds))));
        $felder = array_values(array_unique(array_filter(array_map('intval', $relationIds))));

        if ($ids === [] || $felder === []) {
            return [];
        }

        $rows = Query::rows('Belegte Felder mehrerer Saetze lesen', $wpdb->prepare(
            'SELECT DISTINCT node_record_id, relation_id FROM ' . Schema::table('relation_records') . '
             WHERE node_record_id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')
               AND relation_id IN (' . implode(',', array_fill(0, count($felder), '%d')) . ')',
            ...[...$ids, ...$felder]
        ));

        $aus = [];

        foreach ($rows as $row) {
            $aus[(int) $row['node_record_id']][] = (int) $row['relation_id'];
        }

        return $aus;
    }

    public function recordRefsHeldAt(int $relationId): array
    {
        global $wpdb;

        $rows = Query::rows('Gehaltene Satzverweise einer Kante lesen', $wpdb->prepare(
            'SELECT value_ref, node_record_id FROM ' . Schema::table('relation_records') . "
             WHERE relation_id = %d AND value_ref_kind = 'record' AND value_ref IS NOT NULL",
            $relationId
        ));

        $aus = [];

        foreach ($rows as $row) {
            $aus[(int) $row['value_ref']] ??= (int) $row['node_record_id'];
        }

        return $aus;
    }

    public function parentLinksOf(int|array $nodeId, int $relationId): array
    {
        global $wpdb;

        $nodes = array_values(array_unique(array_filter(array_map('intval', (array) $nodeId))));

        if ($nodes === []) {
            return [];
        }

        // ⚠️ *Records and links in one statement (`CD-7`, D-1084): a LEFT JOIN, so a record with an empty field is still there.*
        $rows = Query::rows('Saetze eines Knotens mit ihrem Uebergeordneten lesen', $wpdb->prepare(
            'SELECT r.id, v.value_ref FROM ' . Schema::table('node_records') . ' r
             LEFT JOIN ' . Schema::table('relation_records') . " v
               ON v.node_record_id = r.id AND v.relation_id = %d AND v.value_ref_kind = 'record'
             WHERE r.node_id IN (" . implode(',', array_fill(0, count($nodes), '%d')) . ") AND r.relation_id = 0 AND r.record_type <> 'settings'
             ORDER BY r.id ASC, v.position ASC, v.id ASC",
            $relationId,
            ...$nodes
        ));

        $aus = [];

        foreach ($rows as $row) {
            $id = (int) $row['id'];

            if (! array_key_exists($id, $aus) || $aus[$id] === null) {
                $aus[$id] = $row['value_ref'] === null ? null : (int) $row['value_ref'];
            }
        }

        return $aus;
    }

    /** @param array<string,mixed> $row */
    private function hydrate(array $row): NodeRecord
    {
        BlockStamps::noteRead((int) $row['node_id']);

        if (isset($row['record_type'], $row['relation_id'])) {
            LivePresetReads::knowRecord((int) $row['id'], (int) $row['node_id'], (string) $row['record_type'] === 'user' && (int) $row['relation_id'] === 0);
        }

        return new NodeRecord(
            (int) $row['id'],
            (int) $row['node_id'],
            (int) $row['node_version'],
            (string) $row['created_at'],
            // ⚠️ *`?? null` und nicht `$row['record_type']` allein: `hydrate()` bekommt auch Zeilen aus
            // Abfragen, die die Spalte nicht auswaehlen — ein fehlender Schluessel waere eine Warnung
            // und danach stillschweigend die Vorgabe. **So ist es dieselbe Vorgabe, aber ausgesprochen.**
            // *
            RecordType::fromStorage(isset($row['record_type']) ? (string) $row['record_type'] : null),
            // ⚠️ *Aus demselben Grund abgesichert wie die Zeile darüber, und mit derselben Vorgabe:
            // «gehört dem Knoten» ([D-667](../../../docs/NewConcept/90-decision-log.md)).*
            (int) ($row['relation_id'] ?? 0),
            (int) ($row['version'] ?? 1),
        );
    }

    /**
     * Der Satz **dieser Verwendungsstelle** — die Einstellungen, die hier und nur hier gelten.
     *
     * ⚠️ **Einer, nicht mehrere** ([D-667](../../../docs/NewConcept/90-decision-log.md)): *eine Kante
     * ist eine Stelle und keine Sammlung. Wo ein Knoten mehrere Sätze hat — Vorgabe, Beispiel,
     * Eingaben —, hat eine Verwendungsstelle genau die Einstellungen, die an ihr gesetzt sind.*
     */
    public function ofRelation(int $relationId): ?NodeRecord
    {
        global $wpdb;

        if ($relationId === 0) {
            return null;
        }

        $row = Query::row('Satz der Verwendungsstelle lesen', $wpdb->prepare(
            'SELECT id, version, node_id, node_version, created_at, record_type, relation_id FROM '
                . Schema::table('node_records') . ' WHERE relation_id = %d ORDER BY id ASC LIMIT 1',
            $relationId
        ));

        return $row === null ? null : $this->hydrate($row);
    }

    /**
     * @param  list<int>              $relationIds
     * @return array<int, NodeRecord>
     */
    public function ofRelationAt(int $nodeId, int $relationId): ?NodeRecord
    {
        global $wpdb;

        if ($nodeId === 0 || $relationId === 0) {
            return null;
        }

        $row = Query::row('Satz des Erben zur geerbten Kante lesen', $wpdb->prepare(
            'SELECT id, version, node_id, node_version, created_at, record_type, relation_id FROM '
                . Schema::table('node_records') . ' WHERE node_id = %d AND relation_id = %d ORDER BY id ASC LIMIT 1',
            $nodeId,
            $relationId
        ));

        return $row === null ? null : $this->hydrate($row);
    }

    public function ofRelations(array $relationIds): array
    {
        global $wpdb;

        $ids = array_values(array_unique(array_filter(array_map('intval', $relationIds))));

        if ($ids === []) {
            return [];
        }

        $platzhalter = implode(',', array_fill(0, count($ids), '%d'));

        $rows = Query::rows('Saetze der Verwendungsstellen lesen', $wpdb->prepare(
            'SELECT id, version, node_id, node_version, created_at, record_type, relation_id FROM '
                . Schema::table('node_records') . '
             WHERE relation_id IN (' . $platzhalter . ') ORDER BY id ASC',
            ...$ids
        ));

        $nachKante = [];

        foreach ($rows ?: [] as $row) {
            $nachKante[(int) $row['relation_id']] ??= $this->hydrate($row);
        }

        return $nachKante;
    }

    /**
     * ⚠️ **Die Werte zuerst, die Records danach** — sonst findet die zweite Anweisung nicht mehr,
     * welche Records es waren. *Derselbe Reihenfolgefehler, den `clearTrash()` schon einmal gemacht
     * hat: die Kanten vor den Knoten zu löschen nahm den Weg mit, auf dem die Knoten gefunden wurden,
     * und 53 blieben liegen.*
     *
     * ⚠️ *`$wpdb->last_error` wird nach **jeder** Anweisung gelesen: eine kaputte Abfrage antwortet mit
     * einem leeren Ergebnis und sieht aus wie «nichts zu löschen».*
     */
    public function forgetNodes(array $nodeIds): array
    {
        global $wpdb;

        TileCounts::forget(TileCounts::MODEL);

        $ids = array_values(array_unique(array_map(intval(...), $nodeIds)));

        if ($ids === []) {
            return ['records' => 0, 'values' => 0];
        }

        $places  = implode(',', array_fill(0, count($ids), '%d'));
        $records = Schema::table('node_records');
        $values  = Schema::table('relation_records');

        // ⚠️ **Auch die Massenlöschung hebt auf** ([D-535](../../../docs/NewConcept/90-decision-log.md)).
        // *Gemessen am 2026-08-30, bevor es das gab: **8 Datensätze hatten einen Knoten, den es nicht
        // mehr gibt**, und niemand konnte mehr sagen, was sie bedeuteten — genau sein Argument
        // («sonst weiss man ja auch gar nicht, wie dieser Record interpretiert werden soll»).*
        Shadow::keep(
            'relation_records',
            "node_record_id IN (SELECT id FROM {$records} WHERE node_id IN ({$places}))",
            $ids,
            true
        );

        Shadow::keep('node_records', "node_id IN ({$places})", $ids, true);

        $goneValues = (int) $wpdb->query($wpdb->prepare(
            "DELETE v FROM {$values} v
             INNER JOIN {$records} r ON r.id = v.node_record_id
             WHERE r.node_id IN ({$places})",
            ...$ids
        ));

        if ($wpdb->last_error !== '') {
            throw new \RuntimeException('Die Werte der Datensätze liessen sich nicht löschen: ' . $wpdb->last_error);
        }

        $goneRecords = (int) $wpdb->query($wpdb->prepare(
            "DELETE FROM {$records} WHERE node_id IN ({$places})",
            ...$ids
        ));

        if ($wpdb->last_error !== '') {
            throw new \RuntimeException('Die Datensätze liessen sich nicht löschen: ' . $wpdb->last_error);
        }

        return ['records' => $goneRecords, 'values' => $goneValues];
    }

    public function ofRelationsAt(array $nodeIds, array $relationIds): array
    {
        global $wpdb;

        $knoten = array_values(array_unique(array_filter(array_map('intval', $nodeIds))));
        $kanten = array_values(array_unique(array_filter(array_map('intval', $relationIds))));

        if ($knoten === [] || $kanten === []) {
            return [];
        }

        $rows = Query::rows('Saetze an den Adressen Knoten x Kante lesen', $wpdb->prepare(
            'SELECT id, version, node_id, node_version, created_at, record_type, relation_id FROM '
                . Schema::table('node_records') . '
             WHERE node_id IN (' . implode(',', array_fill(0, count($knoten), '%d')) . ')
               AND relation_id IN (' . implode(',', array_fill(0, count($kanten), '%d')) . ')
             ORDER BY id ASC',
            ...$knoten,
            ...$kanten
        ));

        $aus = [];

        foreach ($rows ?: [] as $row) {
            $aus[(int) $row['node_id']][(int) $row['relation_id']] ??= $this->hydrate($row);
        }

        return $aus;
    }

    /**
     * D-1514: the records whose sealed text on a confidential edge passes `$test` — read once for the nodes, opened here,
     * because SQL sees only the sealed form. Few records carry such fields (contacts), so the filter runs in PHP.
     *
     * @param list<int>|null           $nodeIds null: every node
     * @param \Closure(string): bool   $test
     * @return list<int>
     */
    private function confidentialMatches(?array $nodeIds, ?int $relationId, \Closure $test): array
    {
        $treffer = [];

        foreach ($this->confidentialTexts($nodeIds, $relationId) as $record => $texte) {
            foreach ($texte as $text) {
                if ($test($text)) {
                    $treffer[] = $record;

                    break;
                }
            }
        }

        return $treffer;
    }

    /**
     * D-1514: the opened texts of the confidential edges, by record — one read, so several tests (the words of a search) share it.
     *
     * @param list<int>|null $nodeIds null: every node
     * @return array<int, list<string>>
     */
    private function confidentialTexts(?array $nodeIds, ?int $relationId): array
    {
        global $wpdb;

        $kanten = array_keys(FieldSeal::confidentialRelations());

        if ($relationId !== null) {
            $kanten = in_array($relationId, $kanten, true) ? [$relationId] : [];
        }

        if ($kanten === [] || $nodeIds === []) {
            return [];
        }

        $sql    = 'SELECT v.node_record_id, v.value_text FROM ' . Schema::table('relation_records') . ' v';
        $params = $kanten;
        $wo     = ' WHERE v.relation_id IN (' . implode(',', array_fill(0, count($kanten), '%d')) . ') AND v.value_text LIKE %s';
        $params[] = $wpdb->esc_like(\Taxmod\Core\Privacy\FieldCipher::PREFIX) . '%';

        if ($nodeIds !== null) {
            $sql   .= ' JOIN ' . Schema::table('node_records') . ' r ON r.id = v.node_record_id';
            $wo    .= ' AND r.node_id IN (' . implode(',', array_fill(0, count($nodeIds), '%d')) . ')';
            $params = [...$params, ...$nodeIds];
        }

        $texte = [];

        foreach (Query::rows('Vertrauliche Werte zum Suchen lesen', $wpdb->prepare($sql . $wo, ...$params)) ?: [] as $r) {
            $text = FieldSeal::openText((string) $r['value_text']);

            if ($text !== null && $text !== FieldSeal::LOCKED) {
                $texte[(int) $r['node_record_id']][] = $text;
            }
        }

        return $texte;
    }

    /**
     * A «contains» term as SQL: every word of it (Wildcard::typedWords, any order) in some text value of the record — on `$field` only
     * where given — or in an opened confidential value. One EXISTS per word; the confidential values are read once for all words.
     *
     * @param list<int> $ids
     * @return array{0: string, 1: list<int|string>}
     */
    private function everyWord(array $ids, ?int $field, string $term): array
    {
        // *An empty term keeps what it kept before: a record with any text value.*
        $woerter = Wildcard::typedWords($term) ?: [''];

        $texte = $this->confidentialTexts($ids, $field);
        $teile = [];
        $params = [];

        foreach ($woerter as $wort) {
            [$like, $muster] = self::likeAny('v.value_text')($wort);
            $passend = array_keys(array_filter($texte, static fn (array $werte): bool => array_filter($werte, static fn (string $text): bool => Wildcard::matches($text, $wort)) !== []));
            [$oder, $mehr] = self::orIdIn($passend);
            $teile[] = '(EXISTS (SELECT 1 FROM ' . Schema::table('relation_records') . ' v WHERE v.node_record_id = r.id'
                . ($field !== null ? ' AND v.relation_id = %d' : '') . ' AND ' . $like . ')' . $oder . ')';
            $params = [...$params, ...($field !== null ? [$field] : []), ...$muster, ...$mehr];
        }

        return ['(' . implode(' AND ', $teile) . ')', $params];
    }

    /**
     * «OR r.id IN (…)» with its placeholders, empty where nothing matched.
     *
     * @param list<int> $ids
     * @return array{0: string, 1: list<int>}
     */
    private static function orIdIn(array $ids): array
    {
        return $ids === [] ? ['', []] : [' OR r.id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')', $ids];
    }

    /**
     * D-1357, D-1378: a «contains» term as LIKE patterns — each piece escaped, «*» becomes «%», one pattern per way the stored text may
     * spell it (Wildcard::spellings: «10 uf» also as «10 µF»). The patterns go only into prepare(); the caller ORs them.
     *
     * @return list<string>
     */
    private static function likesOf(string $term): array
    {
        global $wpdb;

        $patterns = ['%'];

        foreach (Wildcard::parts($term) as $part) {
            $weiter = [];

            foreach ($patterns as $vorne) {
                foreach (Wildcard::spellings($part) as $spelling) {
                    $weiter[] = $vorne . $wpdb->esc_like($spelling) . '%';
                }
            }

            $patterns = array_slice($weiter, 0, 48);
        }

        // N26 (Plan 2.0): a logic IC type also as the same function in every other family; Wildcard::matches() reads it the same way.
        if (! str_contains($term, '*')) {
            foreach (\Taxmod\Core\Listing\LogicPart::alike($term) as $alike) {
                $patterns[] = '%' . $wpdb->esc_like($alike) . '%';
            }
        }

        return array_values(array_unique($patterns));
    }

    /** D-1378: «column LIKE one of the spellings» with its placeholders, for prepare(). */
    private static function likeAny(string $column): \Closure
    {
        return static function (string $term) use ($column): array {
            $patterns = self::likesOf($term);

            return ['(' . implode(' OR ', array_fill(0, count($patterns), $column . ' LIKE %s')) . ')', $patterns];
        };
    }
}
