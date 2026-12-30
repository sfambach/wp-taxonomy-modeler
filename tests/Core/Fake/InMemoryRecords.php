<?php declare(strict_types=1);

namespace Taxmod\Tests\Core\Fake;

use Taxmod\Core\Model\NodeRecord;
use Taxmod\Core\Model\RecordType;
use Taxmod\Core\Model\RelationRecord;
use Taxmod\Core\Model\TypedValue;
use Taxmod\Core\Repository\RecordRepository;

/** Records in an array, with their own counter — a separate id space, as D-164 requires. */
final class InMemoryRecords implements RecordRepository
{
    /** @var array<int,NodeRecord> */
    private array $records = [];

    /** @var array<string,RelationRecord> */
    private array $values = [];

    private int $lastId = 0;

    private int $lastValueId = 0;

    /**
     * Die Version je Wertzeile und je Datensatz.
     *
     * ⚠️ *Der Doppelgänger zählt sie mit, weil der echte Speicher es tut
     * ([D-536](../../../docs/NewConcept/90-decision-log.md)) und weil ein Kerntest sonst nicht zeigen
     * könnte, dass eine Wertänderung die **richtige** Version meldet
     * ([D-634](../../../docs/NewConcept/90-decision-log.md)). **Ein Doppelgänger, der die Version
     * erfindet, kann für sie nicht rot werden.**
     *
     * @var array<int,int>
     */
    private array $valueVersions = [];

    /** @var array<int,int> */
    private array $recordVersions = [];

    public function add(NodeRecord $record): int
    {
        $id = ++$this->lastId;

        // ⚠️ **Die Art muss mit, sonst ist jeder Satz hier ein Benutzersatz** (TASK-057). *Der Fake
        // liess sie fallen, und niemand merkte es: solange der Renderer in einer **Spalte** stand,
        // fragte kein Kerntest nach dem `default`-Satz eines Knotens. Die Kantenform tut es.*
        // ⚠️ *Und die Kante mit, aus demselben Grund und seit
        // [D-667](../../../docs/NewConcept/90-decision-log.md): ein Satz, der seine
        // Verwendungsstelle unterwegs verliert, gehört danach dem Knoten — und die Überschreibung
        // wäre still zur Knoteneinstellung geworden.*
        $this->records[$id]        = new NodeRecord($id, $record->nodeId, $record->nodeVersion, $record->createdAt, $record->recordType, $record->relationId);
        $this->recordVersions[$id] = 1;

        return $id;
    }

    public function find(int $id): ?NodeRecord
    {
        return $this->records[$id] ?? null;
    }

    public function byIds(array $ids): array
    {
        return array_intersect_key($this->records, array_flip(array_map(intval(...), $ids)));
    }

    public function countOfNode(int $nodeId): int
    {
        return count($this->ofNode($nodeId));
    }

    public function ofNode(int $nodeId): array
    {
        // ⚠️ *Und nicht die Sätze seiner Verwendungsstellen — dieselbe Bedingung wie im Speicher
        // ({@see \Taxmod\WordPress\Persistence\WpdbRecordRepository::ofNode()}), seit
        // [D-667](../../../docs/NewConcept/90-decision-log.md).*
        return array_values(array_filter(
            $this->records,
            static fn (NodeRecord $r): bool => $r->nodeId === $nodeId && $r->relationId === 0
        ));
    }

    public function defaultsOfNode(int $nodeId): array
    {
        return array_values(array_filter($this->ofNode($nodeId), static fn (NodeRecord $r): bool => $r->recordType === \Taxmod\Core\Model\RecordType::Default));
    }

    /**
     * @param  list<int>              $relationIds
     * @return array<int, NodeRecord>
     */
    public function ofRelations(array $relationIds): array
    {
        $aus = [];

        foreach ($relationIds as $id) {
            $satz = $this->ofRelation((int) $id);

            if ($satz !== null) {
                $aus[(int) $id] = $satz;
            }
        }

        return $aus;
    }

    public function ofRelationAt(int $nodeId, int $relationId): ?NodeRecord
    {
        if ($nodeId === 0 || $relationId === 0) {
            return null;
        }

        foreach ($this->records as $satz) {
            if ($satz->nodeId === $nodeId && $satz->relationId === $relationId) {
                return $satz;
            }
        }

        return null;
    }

    public function ofRelationsAt(array $nodeIds, array $relationIds): array
    {
        $aus = [];

        foreach ($this->records as $satz) {
            if (in_array($satz->nodeId, $nodeIds, true) && in_array($satz->relationId, $relationIds, true)) {
                $aus[$satz->nodeId][$satz->relationId] ??= $satz;
            }
        }

        return $aus;
    }

    public function ofRelation(int $relationId): ?NodeRecord
    {
        if ($relationId === 0) {
            return null;
        }

        foreach ($this->records as $satz) {
            if ($satz->relationId === $relationId) {
                return $satz;
            }
        }

        return null;
    }

    /**
     * @param  list<int>                    $nodeIds
     * @return array<int, list<NodeRecord>>
     */
    public function ofNodes(array $nodeIds): array
    {
        $nachKnoten = [];

        foreach ($nodeIds as $id) {
            $nachKnoten[$id] = $this->ofNode($id);
        }

        return $nachKnoten;
    }

    /** @var array<int, array<int, list<RelationRecord>>> D-1794: record → field → live preset rows, as a test sets them */
    public array $livePresets = [];

    /** @var array<int, true> D-1794: read-only fields */
    public array $liveReadOnly = [];

    public function livePresetsOf(array $recordIds): array
    {
        return array_intersect_key($this->livePresets, array_flip($recordIds));
    }

    /** @var array<int, array<int, list<TypedValue>>> record → field → allowed values (D-1909), set by a test */
    public array $allowedByChoice = [];

    public function allowedByChoiceOf(int $recordId, int $relationId): array
    {
        return $this->allowedByChoice[$recordId][$relationId] ?? [];
    }

    /**
     * @param  list<int>                    $recordIds
     * @return array<int, list<RelationRecord>>
     */
    public function valuesOfMany(array $recordIds): array
    {
        $nachSatz = [];

        foreach ($recordIds as $id) {
            $nachSatz[$id] = $this->valuesOf($id);
        }

        return $nachSatz;
    }

    /**
     * @param  list<int>                    $relationIds
     * @return array<int, list<RelationRecord>>
     */
    public function valuesOfNode(int $nodeId, array $relationIds): array
    {
        $nachSatz = [];

        foreach ($this->ofNode($nodeId) as $satz) {
            $werte = array_values(array_filter($this->valuesOf($satz->id), static fn (RelationRecord $v): bool => in_array($v->relationId, $relationIds, true)));

            if ($werte !== []) {
                $nachSatz[$satz->id] = $werte;
            }
        }

        return $nachSatz;
    }

    public function rawValuesOfNode(int $nodeId): array
    {
        $nachSatz = [];

        foreach ($this->ofNode($nodeId) as $satz) {
            $nachSatz[$satz->id] = [];

            foreach ($this->valuesOf($satz->id) as $wert) {
                $nachSatz[$satz->id][$wert->relationId][] = $wert->value->rawValue();
            }
        }

        return $nachSatz;
    }

    public function valuesOf(int $recordId): array
    {
        $meine = array_filter(
            $this->values,
            static fn (RelationRecord $v): bool => $v->recordId === $recordId
        );

        // ⚠️ *Dieselbe Ordnung wie in SQL — `position`, bei Gleichstand die Id
        // ([D-530](../../../docs/NewConcept/90-decision-log.md)). Ein Doppelgänger, der anders
        // sortiert, lässt einen Reihenfolgetest grün werden, den SQL rot machen würde.*
        uasort(
            $meine,
            static fn (RelationRecord $a, RelationRecord $b): int => [$a->position, $a->id ?? 0] <=> [$b->position, $b->id ?? 0]
        );

        $presets = $this->livePresets[$recordId] ?? [];

        return $presets === [] ? array_values($meine) : \Taxmod\Core\Model\LivePresets::shown(array_values($meine), $presets, $this->liveReadOnly);
    }

    /**
     * ⚠️ *Dieselbe Antwortform wie SQL: je gehaltenen Satz **eine** Zeile, und die erste gewinnt — ein
     * Datensatz kann nicht an zwei Stellen hängen, und wenn doch, wäre das ein Fehler und keine Auswahl.*
     *
     * @param  list<int> $recordIds
     * @return array<int, RelationRecord>
     */
    public function referrersOf(int $recordId): array
    {
        return array_values(array_filter(
            $this->values,
            static fn ($wert): bool => $wert->value->reference === $recordId && $wert->value->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Record
        ));
    }

    public function nodeReferrers(int $nodeId): array
    {
        return array_values(array_filter(
            $this->values,
            static fn ($wert): bool => $wert->value->reference === $nodeId && $wert->value->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Node
        ));
    }

    public function nodeReferrerCounts(array $nodeIds): array
    {
        $aus = [];

        foreach (array_map('intval', $nodeIds) as $id) {
            $anzahl = count($this->nodeReferrers($id));

            if ($anzahl > 0) {
                $aus[$id] = $anzahl;
            }
        }

        return $aus;
    }

    public function referrersOfMany(array $recordIds): array
    {
        $aus = [];

        foreach (array_map('intval', $recordIds) as $id) {
            $zeilen = $this->referrersOf($id);

            if ($zeilen !== []) {
                $aus[$id] = $zeilen;
            }
        }

        return $aus;
    }

    public function holdersOf(array $recordIds): array
    {
        $gesucht = array_fill_keys(array_map('intval', $recordIds), true);
        $aus     = [];

        foreach ($this->values as $wert) {
            $ziel = $wert->value->reference;

            if ($ziel === null || ! isset($gesucht[$ziel]) || isset($aus[$ziel])) {
                continue;
            }

            $aus[$ziel] = $wert;
        }

        return $aus;
    }

    /**
     * ⚠️ *Einfügen oder genau eine Zeile ändern — **nie überschreiben**
     * ([D-530](../../../docs/NewConcept/90-decision-log.md)). Behielte dieser Doppelgänger den alten
     * Schlüssel `(recordId, path, locale)`, könnte kein Kerntest zeigen, dass drei Werte eines Feldes
     * nebeneinander stehen.*
     */
    public function putValue(RelationRecord $value, ?int $nodeId = null): int
    {
        $id = $value->id ?? ++$this->lastValueId;

        $this->values[$id] = $value->id === null ? $value->stored($id) : $value;

        // ⚠️ *Wie im echten Speicher: eine neue Zeile beginnt bei 1, jedes Überschreiben zählt hoch.*
        $this->valueVersions[$id] = $value->id === null ? 1 : 1 + ($this->valueVersions[$id] ?? 1);

        return $this->valueVersions[$id];
    }

    public function forgetValue(int $recordId, int $relationId, string $locale): ?int
    {
        $version = null;

        foreach ($this->values as $id => $stored) {
            if ($stored->recordId === $recordId && $stored->relationId === $relationId && $stored->locale === $locale) {
                $version = max($version ?? 0, $this->valueVersions[$id] ?? 1);

                unset($this->values[$id], $this->valueVersions[$id]);
            }
        }

        return $version;
    }

    public function forgetValueById(int $id): ?int
    {
        $version = array_key_exists($id, $this->values) ? ($this->valueVersions[$id] ?? 1) : null;

        unset($this->values[$id], $this->valueVersions[$id]);

        return $version;
    }

    public function forgetRecord(int $id): ?int
    {
        $version = $this->recordVersions[$id] ?? null;

        foreach ($this->values as $vid => $wert) {
            if ($wert->recordId === $id) {
                unset($this->values[$vid], $this->valueVersions[$vid]);
            }
        }

        unset($this->records[$id], $this->recordVersions[$id]);

        return $version;
    }

    /**
     * ⚠️ *Die Version zaehlt mit, weil der echte Speicher es tut — sonst koennte ein Kerntest nicht
     * zeigen, dass ein Umstellen dieselbe Buchfuehrung bekommt wie jede andere Aenderung.*
     */
    public function versionsOf(array $ids, bool $lock = false): array
    {
        $aus = [];

        foreach ($ids as $id) {
            if (isset($this->records[(int) $id])) {
                $aus[(int) $id] = $this->recordVersions[(int) $id] ?? 1;
            }
        }

        return $aus;
    }

    public function touch(int $id): ?int
    {
        if (! isset($this->records[$id])) {
            return null;
        }

        return $this->recordVersions[$id] = 1 + ($this->recordVersions[$id] ?? 1);
    }

    /** What another person's save does to the stored row — the conflict a test needs. */
    public function writtenElsewhere(int $id): void
    {
        $this->touch($id);
    }

    public function moveRecord(int $id, int $nodeId): ?int
    {
        $satz = $this->records[$id] ?? null;

        if ($satz === null) {
            return null;
        }

        $this->records[$id] = new NodeRecord($satz->id, $nodeId, $satz->nodeVersion, $satz->createdAt, $satz->recordType, $satz->relationId);

        return $this->recordVersions[$id] = 1 + ($this->recordVersions[$id] ?? 1);
    }

    public function retypeRecord(int $id, RecordType $kind): ?int
    {
        $satz = $this->records[$id] ?? null;

        if ($satz === null) {
            return null;
        }

        $this->records[$id] = new NodeRecord(
            $satz->id,
            $satz->nodeId,
            $satz->nodeVersion,
            $satz->createdAt,
            $kind
        );

        return $this->recordVersions[$id] = 1 + ($this->recordVersions[$id] ?? 1);
    }

    public function recordsWithValuesOn(int $relationId): array
    {
        $found = [];

        foreach ($this->values as $stored) {
            if ($stored->relationId === $relationId) {
                $found[] = $stored->recordId;
            }
        }

        return array_values(array_unique($found));
    }

    public function recordsMatching(array $nodeIds, array $conditions, int $limit): array
    {
        $aus = [];

        foreach (array_reverse($this->ofNodesFlat($nodeIds)) as $satz) {
            foreach ($conditions as $bedingung) {
                $treffer = in_array($satz->nodeId, $bedingung['nodes'], true);

                foreach ($this->valuesOf($satz->id) as $wert) {
                    $treffer = $treffer || ($wert->value->text !== null && mb_stripos($wert->value->text, $bedingung['text']) !== false);
                }

                if (! $treffer) {
                    continue 2;
                }
            }

            $aus[] = $satz->id;
        }

        return array_slice($aus, 0, $limit);
    }

    public function recordsWhere(array $nodeIds, array $conditions, int $limit, int $offset): array
    {
        $aus = [];

        foreach ($this->ofNodesFlat($nodeIds) as $satz) {
            foreach ($conditions as $bedingung) {
                $werte = array_values(array_filter(
                    $this->valuesOf($satz->id),
                    static fn ($w): bool => $bedingung['field'] === 0 || $w->relationId === $bedingung['field']
                ));
                $treffer = match ($bedingung['op']) {
                    'empty'     => $werte === [],
                    'not_empty' => $werte !== [],
                    'contains'  => array_filter($werte, static fn ($w): bool => $w->value->text !== null && mb_stripos($w->value->text, $bedingung['values'][0]) !== false) !== [],
                    \Taxmod\Core\Repository\DateBetween::OP => array_filter($werte, static fn ($w): bool => \Taxmod\Core\Repository\DateBetween::of(...$bedingung['values'])->contains((string) $w->value->rawValue())) !== [],
                    default     => array_filter($werte, static fn ($w): bool => in_array($w->value->rawValue(), $bedingung['values'], true)) !== [],
                };

                if (! $treffer) {
                    continue 2;
                }
            }

            $aus[] = $satz->id;
        }

        return ['total' => count($aus), 'ids' => array_slice($aus, $offset, $limit)];
    }

    /** @return list<\Taxmod\Core\Model\NodeRecord> */
    private function ofNodesFlat(array $nodeIds): array
    {
        $aus = [];

        foreach ($nodeIds as $id) {
            foreach ($this->ofNode($id) as $satz) {
                if ($satz->recordType !== \Taxmod\Core\Model\RecordType::Settings) {
                    $aus[] = $satz;
                }
            }
        }

        usort($aus, static fn ($a, $b): int => $a->id <=> $b->id);

        return $aus;
    }

    public function recordRefsHeldAt(int $relationId): array
    {
        $aus = [];

        foreach ($this->values as $stored) {
            if ($stored->relationId === $relationId && $stored->value->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Record && $stored->value->reference !== null) {
                $aus[$stored->value->reference] ??= $stored->recordId;
            }
        }

        return $aus;
    }

    public function parentLinksOf(int|array $nodeId, int $relationId): array
    {
        $aus = [];

        foreach (array_merge(...array_map(fn (int $n): array => $this->ofNode($n), (array) $nodeId)) as $record) {
            if ($record->recordType === RecordType::Settings) {
                continue;
            }

            $aus[$record->id] = null;

            foreach ($this->valuesOf($record->id) as $stored) {
                if ($stored->relationId === $relationId && $stored->value->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Record && $stored->value->reference !== null) {
                    $aus[$record->id] ??= $stored->value->reference;
                }
            }
        }

        return $aus;
    }

    public function recordsHoldingText(array $relationIds, array $texts): array
    {
        $found = [];

        foreach ($this->values as $stored) {
            if (in_array($stored->relationId, $relationIds, true) && $stored->value->text !== null && in_array(trim($stored->value->text), $texts, true)) {
                $found[] = $stored->recordId;
            }
        }

        return array_values(array_unique($found));
    }

    public function findByRelationValue(int $relationId, TypedValue $value): array
    {
        $found = [];

        foreach ($this->values as $stored) {
            if ($stored->relationId === $relationId && $stored->value->equals($value)) {
                $found[] = $stored->recordId;
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * ⚠️ *Der Doppelgänger muss dasselbe leisten wie die SQL-Fassung, sonst kann ein Kerntest für den
     * Mechanismus nicht rot werden — genau der Fehler, den `RecordedChanges` mit der Akt-Klammer
     * einmal gemacht hat.*
     *
     * @param  list<int> $nodeIds
     * @return array{records: int, values: int}
     */
    public function forgetNodes(array $nodeIds): array
    {
        $ids   = array_values(array_unique(array_map(intval(...), $nodeIds)));
        $gone  = ['records' => 0, 'values' => 0];

        foreach ($this->records as $id => $record) {
            if (! in_array($record->nodeId, $ids, true)) {
                continue;
            }

            foreach ($this->values as $key => $stored) {
                if ($stored->recordId === $id) {
                    unset($this->values[$key]);
                    ++$gone['values'];
                }
            }

            unset($this->records[$id]);
            ++$gone['records'];
        }

        return $gone;
    }

}

