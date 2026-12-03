<?php declare(strict_types=1);

namespace Taxmod\WordPress\Persistence;

use Taxmod\Core\Exception\ConcurrentChange;
use Taxmod\Core\Model\Setting\SettingsObject;
use Taxmod\Core\Model\Setting\SettingsValue;
use Taxmod\Core\Repository\SettingsRepository;

/**
 * `settings_object` und `settings_value` über `$wpdb` — Fassung 47, Schritt 3 des Bauplans.
 *
 * ⚠️ **Jede Tabelle zählt ihre Ids selbst** (Anforderung 4.2.1): *`AUTO_INCREMENT` je Tabelle, kein
 * gemeinsamer Raum, keine Vergabestelle — sein Wort: «jede tabelle kann ihren eigenen
 * schlüsselzähler haben».* **Und jede Änderung hebt die alte Zeile auf** ({@see Shadow::keepOne()},
 * [D-536](../../../docs/NewConcept/90-decision-log.md)).
 *
 * ⚠️ *Ein Verweis ist eine Spalte je Zieltabelle (4.2.2): `node_id`, `settings_object_id`,
 * `relation_id` als Träger und Zusatz; `wert_knoten_id`, `wert_settings_object_id` als Wert. Die
 * Fremdschlüssel legt {@see Schema::constrainSettingsValues()}.*
 *
 * @see docs/einstellungen-anforderungen.md
 */
final class WpdbSettingsRepository implements SettingsRepository
{
    private const VALUE_COLUMNS = 'id, version, node_id, settings_object_id, relation_id, klasse, attribut, position, aktiv, wert_int, wert_decimal, wert_text, wert_knoten_id, wert_settings_object_id, wert_kante_id';

    public function addObject(SettingsObject $object): SettingsObject
    {
        global $wpdb;

        $wpdb->insert(
            Schema::table('settings_object'),
            ['version' => $object->version, 'klasse' => $object->klasse, 'created_by_group_id' => ActStamp::for('settings_object', 'created_by_group_id')],
            ['%d', '%s', '%d']
        );

        \Taxmod\WordPress\Privacy\FieldSeal::forget();

        return $object->withAssignedId((int) $wpdb->insert_id);
    }

    public function findObject(int $id): ?SettingsObject
    {
        $rows = $this->objectsByIds([$id]);

        return $rows[$id] ?? null;
    }

    public function objectsByIds(array $ids): array
    {
        global $wpdb;

        if ($ids === []) {
            return [];
        }

        $alle = self::rememberedObjects();

        if ($alle !== null) {
            return array_intersect_key($alle, array_flip(array_map(intval(...), $ids)));
        }

        $rows = Query::rows('Einstellungsobjekte lesen', $wpdb->prepare(
            'SELECT id, version, klasse FROM ' . Schema::table('settings_object')
            . ' WHERE id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')',
            ...array_map(intval(...), $ids)
        ));

        $aus = [];

        foreach ($rows as $row) {
            $aus[(int) $row['id']] = SettingsObject::fromStorage((int) $row['id'], (int) $row['version'], (string) $row['klasse']);
        }

        return $aus;
    }

    public function addValue(SettingsValue $value): SettingsValue
    {
        // D-1514: which edges are confidential is a setting; a write may change it.
        \Taxmod\WordPress\Privacy\FieldSeal::forget();

        global $wpdb;

        [$spalten, $formate] = $this->columnsOf($value);

        $wpdb->insert(
            Schema::table('settings_value'),
            [...$spalten, 'created_by_group_id' => ActStamp::for('settings_value', 'created_by_group_id')],
            [...$formate, '%d']
        );

        if ($wpdb->last_error !== '') {
            throw new \RuntimeException('Einstellungszeile schreiben: ' . $wpdb->last_error);
        }

        \Taxmod\WordPress\Privacy\FieldSeal::forget();

        return $value->stored((int) $wpdb->insert_id, $value->version);
    }

    public function saveValue(SettingsValue $value, int $expectedVersion): void
    {
        // D-1514: which edges are confidential is a setting; a write may change it.
        \Taxmod\WordPress\Privacy\FieldSeal::forget();

        global $wpdb;

        $id = $value->id ?? throw new \LogicException('Eine Zeile ohne Id kann nicht neu geschrieben werden.');

        // ⚠️ **Zuerst die alte Zeile in den Schatten, dann schreiben** ([D-536](../../../docs/NewConcept/90-decision-log.md)).
        Shadow::keepOne('settings_value', $id);

        [$spalten, $formate] = $this->columnsOf($value);

        $written = $wpdb->update(
            Schema::table('settings_value'),
            $spalten,
            ['id' => $id, 'version' => $expectedVersion],
            $formate,
            ['%d', '%d']
        );
        \Taxmod\WordPress\Privacy\FieldSeal::forget();

        if ($written === 1) {
            return;
        }

        $current = $this->findValue($id);

        throw ConcurrentChange::on($id, $expectedVersion, $current?->version ?? 0);
    }

    public function findValue(int $id): ?SettingsValue
    {
        global $wpdb;

        $row = Query::row('Einstellungszeile lesen', $wpdb->prepare(
            'SELECT ' . self::VALUE_COLUMNS . ' FROM ' . Schema::table('settings_value') . ' WHERE id = %d',
            $id
        ));

        return $row === null ? null : $this->hydrate($row);
    }

    public function valuesOfNodes(array $nodeIds): array
    {
        return $this->valuesWhere('node_id', $nodeIds);
    }

    public function valuesOfObjects(array $objectIds): array
    {
        return $this->valuesWhere('settings_object_id', $objectIds);
    }

    public function valuesReferring(array $nodeIds): array
    {
        global $wpdb;

        if ($nodeIds === []) {
            return [];
        }

        $rows = Query::rows('Zeilen mit Verweis lesen', $wpdb->prepare(
            'SELECT ' . self::VALUE_COLUMNS . ' FROM ' . Schema::table('settings_value')
            . ' WHERE wert_knoten_id IN (' . implode(',', array_fill(0, count($nodeIds), '%d')) . ') ORDER BY id',
            ...array_map(intval(...), $nodeIds)
        ));

        return array_map($this->hydrate(...), $rows);
    }

    public function valuesAtRelations(array $relationIds): array
    {
        global $wpdb;

        if ($relationIds === []) {
            return [];
        }

        $ids   = array_map(intval(...), $relationIds);
        $slots = implode(',', array_fill(0, count($ids), '%d'));

        $rows = Query::rows('Zeilen an Kanten lesen', $wpdb->prepare(
            'SELECT ' . self::VALUE_COLUMNS . ' FROM ' . Schema::table('settings_value')
            . " WHERE relation_id IN ({$slots}) OR wert_kante_id IN ({$slots}) ORDER BY id",
            ...$ids,
            ...$ids
        ));

        return array_map($this->hydrate(...), $rows);
    }

    public function valuesNamingObjects(array $objectIds): array
    {
        global $wpdb;

        if ($objectIds === []) {
            return [];
        }

        $rows = Query::rows('Zeilen lesen, die ein Objekt als Wert nennen', $wpdb->prepare(
            'SELECT ' . self::VALUE_COLUMNS . ' FROM ' . Schema::table('settings_value')
            . ' WHERE wert_settings_object_id IN (' . implode(',', array_fill(0, count($objectIds), '%d')) . ') ORDER BY id',
            ...array_map(intval(...), $objectIds)
        ));

        return array_map($this->hydrate(...), $rows);
    }

    public function valuesNamed(string $attribut): array
    {
        global $wpdb;

        $rows = Query::rows('Zeilen eines Attributs an allen Knoten lesen', $wpdb->prepare(
            'SELECT ' . self::VALUE_COLUMNS . ' FROM ' . Schema::table('settings_value') . ' WHERE attribut = %s AND node_id IS NOT NULL ORDER BY id',
            $attribut
        ));

        return array_map($this->hydrate(...), $rows);
    }

    /**
     * The settings counted by attribute and carrier — a field (use site) when the row names a relation, else the settings
     * object or the node that carries it; the measure of {@see \Taxmod\Core\Service\SettingsUsage}. Read only.
     *
     * @return list<array{attribute: string, carrier: string, active: bool, count: int}>
     */
    public function usageGroups(): array
    {
        $rows = Query::rows('Einstellungszeilen je Attribut und Träger zählen', 'SELECT attribut, CASE WHEN relation_id IS NOT NULL THEN \'field\' WHEN settings_object_id IS NOT NULL THEN \'object\' ELSE \'node\' END AS carrier, aktiv, COUNT(*) AS n FROM '
            . Schema::table('settings_value') . ' GROUP BY attribut, carrier, aktiv ORDER BY attribut');

        return array_map(static fn (array $row): array => ['attribute' => (string) $row['attribut'], 'carrier' => (string) $row['carrier'], 'active' => (int) $row['aktiv'] === 1, 'count' => (int) $row['n']], $rows);
    }

    /**
     * The rows of one attribute that stand at a field (use site): which field, at which node, with which value.
     *
     * @return list<array{relation: int, node: int, object: int, value: string, active: bool}>
     */
    public function atFieldsNamed(string $attribut, int $limit, int $offset): array
    {
        global $wpdb;

        $rows = Query::rows('Einstellungszeilen eines Attributs an Feldern lesen', $wpdb->prepare(
            'SELECT relation_id, node_id, settings_object_id, aktiv, wert_int, wert_decimal, wert_text, wert_knoten_id, wert_settings_object_id, wert_kante_id FROM '
            . Schema::table('settings_value') . ' WHERE attribut = %s AND relation_id IS NOT NULL ORDER BY relation_id, id LIMIT %d OFFSET %d',
            $attribut,
            $limit,
            $offset
        ));

        return array_map(static fn (array $row): array => ['relation' => (int) $row['relation_id'], 'node' => (int) ($row['node_id'] ?? 0), 'object' => (int) ($row['settings_object_id'] ?? 0), 'value' => self::shownValue($row), 'active' => (int) $row['aktiv'] === 1], $rows);
    }

    /**
     * The plain active settings at every field (use site) and at every node, in one read — what the field list shows as a field's
     * own settings and what the similar-fields search compares (konzept.md §8 M-b, M-c). Rows inside a settings object are left out.
     *
     * @return array{field: array<int, array<string, string>>, node: array<int, array<string, string>>} carrier id => attribute => value; a list setting joins its members with «,»
     */
    public function plainValuesByCarrier(): array
    {
        $rows = Query::rows('Einstellungen an Feldern und Knoten lesen', 'SELECT node_id, relation_id, attribut, wert_int, wert_decimal, wert_text, wert_knoten_id, wert_settings_object_id, wert_kante_id FROM '
            . Schema::table('settings_value') . ' WHERE aktiv = 1 AND settings_object_id IS NULL ORDER BY relation_id, node_id, attribut, position, id');

        $aus = ['field' => [], 'node' => []];

        foreach ($rows as $row) {
            [$traeger, $id] = $row['relation_id'] !== null ? ['field', (int) $row['relation_id']] : ['node', (int) ($row['node_id'] ?? 0)];
            $wert           = self::shownValue($row);
            $vorher         = $aus[$traeger][$id][(string) $row['attribut']] ?? null;

            $aus[$traeger][$id][(string) $row['attribut']] = $vorher === null ? $wert : $vorher . ',' . $wert;
        }

        return $aus;
    }

    /**
     * One stored value as text: a number or text as it is, a reference with its space in front (`knoten:12`, `kante:7`).
     *
     * @param array<string, mixed> $row `mixed`: a database row, its columns null or scalar
     */
    private static function shownValue(array $row): string
    {
        foreach (['wert_text', 'wert_int', 'wert_decimal', 'wert_knoten_id', 'wert_settings_object_id', 'wert_kante_id'] as $column) {
            if ($row[$column] !== null && $column === 'wert_decimal' && str_contains((string) $row[$column], '.')) {
                // decimal(65,30) reads back with thirty places; 2.500… is «2.5».
                return rtrim(rtrim((string) $row[$column], '0'), '.');
            }

            if ($row[$column] !== null) {
                return ($column === 'wert_text' || $column === 'wert_int' || $column === 'wert_decimal' ? '' : substr($column, 5) . ':') . (string) $row[$column];
            }
        }

        return '';
    }

    public function forgetValue(int $id): ?int
    {
        // D-1514: which edges are confidential is a setting; a write may change it.
        \Taxmod\WordPress\Privacy\FieldSeal::forget();

        global $wpdb;

        $version = Query::value('Version der Einstellungszeile vor dem Wandern lesen', $wpdb->prepare(
            'SELECT version FROM ' . Schema::table('settings_value') . ' WHERE id = %d',
            $id
        ));

        if ($version === null) {
            return null;
        }

        Shadow::keepOne('settings_value', $id, true);
        $wpdb->delete(Schema::table('settings_value'), ['id' => $id], ['%d']);
        \Taxmod\WordPress\Privacy\FieldSeal::forget();

        return (int) $version;
    }

    public function forgetObject(int $id): ?int
    {
        global $wpdb;

        $object = $this->findObject($id);

        if ($object === null) {
            return null;
        }

        // ⚠️ *Erst die Zeilen, dann das Objekt — der Fremdschlüssel `settings_object_id` lässt es
        // andersherum nicht zu, und das ist gewollt (4.6.4: ein Objekt wandert mit seinen Zeilen).*
        foreach (Query::column('Zeilen des Objekts lesen', $wpdb->prepare(
            'SELECT id FROM ' . Schema::table('settings_value') . ' WHERE settings_object_id = %d',
            $id
        )) as $valueId) {
            $this->forgetValue((int) $valueId);
        }

        Shadow::keepOne('settings_object', $id, true);
        $wpdb->delete(Schema::table('settings_object'), ['id' => $id], ['%d']);
        \Taxmod\WordPress\Privacy\FieldSeal::forget();

        return $object->version;
    }

    public function countValues(): int
    {
        global $wpdb;

        return (int) Query::value('Einstellungszeilen zählen', 'SELECT COUNT(*) FROM ' . Schema::table('settings_value'));
    }

    public function countObjects(): int
    {
        global $wpdb;

        return (int) Query::value('Einstellungsobjekte zählen', 'SELECT COUNT(*) FROM ' . Schema::table('settings_object'));
    }

    /** @var array{0: list<array<string, mixed>>, 1: array<string, array<int, list<SettingsValue>>>}|null the remembered rows, by node and by object */
    private static ?array $values = null;

    /** @var array{0: list<array<string, mixed>>, 1: array<int, SettingsObject>}|null */
    private static ?array $objects = null;

    /**
     * D-1644 S2: while a page is drawn, every settings row in one read — by node and by object — instead of a wave per
     * preload. Profiled 03.12. live: 30–40 waves of two statements per page at ≈ 0.9 ms each; the table held 2 138 rows
     * (0.27 MB). A write to it is a shape write and makes the memory read anew ({@see Query::forgetAfter()}).
     *
     * @return array<string, array<int, list<SettingsValue>>>|null column → id → its rows, in the order of the single reads
     */
    private function rememberedValues(): ?array
    {
        if (! Query::isRemembering()) {
            return null;
        }

        $rows = Query::rows('Alle Einstellungszeilen lesen', 'SELECT ' . self::VALUE_COLUMNS . ' FROM ' . Schema::table('settings_value') . ' ORDER BY klasse, attribut, position, id');

        // The same array while nothing was written; compared by identity first, so a page pays the hydration once.
        if (self::$values === null || self::$values[0] !== $rows) {
            $by = ['node_id' => [], 'settings_object_id' => []];

            foreach ($rows as $row) {
                $value = $this->hydrate($row);

                foreach (array_keys($by) as $column) {
                    if ($row[$column] !== null) {
                        $by[$column][(int) $row[$column]][] = $value;
                    }
                }
            }

            self::$values = [$rows, $by];
        }

        return self::$values[1];
    }

    /** @return array<int, SettingsObject>|null D-1644 S2: every settings object in one read while a page is drawn */
    private static function rememberedObjects(): ?array
    {
        if (! Query::isRemembering()) {
            return null;
        }

        $rows = Query::rows('Alle Einstellungsobjekte lesen', 'SELECT id, version, klasse FROM ' . Schema::table('settings_object'));

        if (self::$objects === null || self::$objects[0] !== $rows) {
            $all = [];

            foreach ($rows as $row) {
                $all[(int) $row['id']] = SettingsObject::fromStorage((int) $row['id'], (int) $row['version'], (string) $row['klasse']);
            }

            self::$objects = [$rows, $all];
        }

        return self::$objects[1];
    }

    /**
     * @param  list<int> $ids
     * @return array<int, list<SettingsValue>>
     */
    private function valuesWhere(string $column, array $ids): array
    {
        global $wpdb;

        $aus = array_fill_keys(array_map(intval(...), $ids), []);

        if ($ids === []) {
            return $aus;
        }

        $alle = $this->rememberedValues();

        if ($alle !== null) {
            foreach (array_keys($aus) as $id) {
                $aus[$id] = $alle[$column][$id] ?? [];
            }

            return $aus;
        }

        $rows = Query::rows('Einstellungszeilen lesen', $wpdb->prepare(
            'SELECT ' . self::VALUE_COLUMNS . ' FROM ' . Schema::table('settings_value')
            . " WHERE {$column} IN (" . implode(',', array_fill(0, count($ids), '%d')) . ')'
            . ' ORDER BY klasse, attribut, position, id',
            ...array_map(intval(...), $ids)
        ));

        foreach ($rows as $row) {
            $aus[(int) $row[$column]][] = $this->hydrate($row);
        }

        return $aus;
    }

    /**
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private function columnsOf(SettingsValue $value): array
    {
        // ⚠️ *`NULL` muss ein echtes NULL sein — `$wpdb->insert()` schreibt es für `null`, was
        // `prepare('%d', null)` nicht täte. Dieselbe Falle, die `implemented_by` schon hatte.*
        return [[
            'version'                 => $value->version,
            'node_id'                 => $value->nodeId,
            'settings_object_id'      => $value->objectId,
            'relation_id'             => $value->relationId,
            'klasse'                  => $value->klasse,
            'attribut'                => $value->attribut,
            'position'                => $value->position,
            'aktiv'                   => $value->aktiv ? 1 : 0,
            'wert_int'                => $value->value->int,
            'wert_decimal'            => $value->value->decimal,
            'wert_text'               => $value->value->text,
            // ⚠️ *Ein Verweis hat seinen Raum (TASK-005): Knoten in `wert_knoten_id`, Feld in `wert_kante_id` (D-752).*
            'wert_knoten_id'          => $value->value->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Node ? $value->value->reference : null,
            'wert_settings_object_id' => $value->valueObjectId,
            'wert_kante_id'           => $value->value->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Relation ? $value->value->reference : null,
        ], ['%d', '%d', '%d', '%d', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%d', '%d', '%d']];
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): SettingsValue
    {
        return SettingsValue::fromStorage(
            (int) $row['id'],
            (int) $row['version'],
            $row['node_id'] === null ? null : (int) $row['node_id'],
            $row['settings_object_id'] === null ? null : (int) $row['settings_object_id'],
            $row['relation_id'] === null ? null : (int) $row['relation_id'],
            (string) $row['klasse'],
            (string) $row['attribut'],
            (int) $row['position'],
            (bool) (int) $row['aktiv'],
            $row['wert_int'] === null ? null : (int) $row['wert_int'],
            $row['wert_decimal'] === null ? null : rtrim(rtrim((string) $row['wert_decimal'], '0'), '.'),
            $row['wert_text'] === null ? null : (string) $row['wert_text'],
            $row['wert_knoten_id'] === null ? null : (int) $row['wert_knoten_id'],
            $row['wert_settings_object_id'] === null ? null : (int) $row['wert_settings_object_id'],
            $row['wert_kante_id'] === null ? null : (int) $row['wert_kante_id'],
        );
    }
}
