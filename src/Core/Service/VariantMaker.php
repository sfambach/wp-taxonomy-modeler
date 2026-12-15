<?php declare(strict_types=1);

namespace Taxmod\Core\Service;

use Taxmod\Core\Exception\NotYetStorable;
use Taxmod\Core\Model\Relation;
use Taxmod\Core\Model\RelationKind;
use Taxmod\Core\Model\RelationRecord;
use Taxmod\Core\Model\SimpleType;
use Taxmod\Core\Repository\FrameworkNodes;
use Taxmod\Core\Repository\NodeRepository;
use Taxmod\Core\Repository\RelationRepository;
use Taxmod\Core\Repository\TypeNodes;

/**
 * Several records of one node become the variants of a new parent (D-1482, D-1208 step 6): the parent takes the values they
 * share, each variant keeps its own «Je Variante» values, its id, its stock and its labels.
 *
 * ```mermaid
 * flowchart LR
 *   R["records of one node"] --> C{"each other field: the same value in all, or empty in all?"}
 *   C -->|no| X["refused: field and records named"]
 *   C -->|yes| P["new parent holds the value"] --> V["value cleared at the variants, «Variante von» set"]
 * ```
 *
 * The caller brackets the call in one act, so undo takes it back as a whole.
 *
 * @see docs/pakete/varianten/plan.md
 */
final class VariantMaker
{
    /** @var array<int, SimpleType|null> field id → its type as drawing reads it, for the fields of the running call */
    private array $fieldTypes = [];

    public function __construct(
        private readonly DataEntry $data,
        private readonly RelationRepository $relations,
        private readonly NodeRepository $nodes,
        private readonly FrameworkNodes $framework,
        private readonly TypeNodes $typeNodes,
        private readonly Rendering $rendering,
    ) {
    }

    /**
     * @param list<int> $recordIds
     * @return int the new parent's id
     */
    public function make(array $recordIds): int
    {
        $recordIds = array_values(array_unique(array_filter(array_map('intval', $recordIds), static fn (int $id): bool => $id > 0)));
        $records   = $this->data->recordsByIds($recordIds);

        if ($recordIds === [] || count($records) !== count($recordIds)) {
            throw NotYetStorable::thatCannotMakeVariants('every record named must exist.');
        }

        $nodeIds = array_unique(array_map(static fn ($record): int => $record->nodeId, $records));

        if (count($nodeIds) !== 1) {
            throw NotYetStorable::thatCannotMakeVariants('the records stand in different groups.');
        }

        $nodeId = (int) reset($nodeIds);
        ['variantOf' => $variantOf, 'own' => $own] = $this->data->variantFieldsOf($nodeId);

        if ($variantOf === 0) {
            throw NotYetStorable::thatCannotMakeVariants('the group has no field «Variante von».');
        }

        $values = $this->data->valuesOfMany($recordIds);
        $this->refuseLinked($recordIds, $values, $variantOf);

        $fields  = $this->sharedFields($nodeId, $variantOf, $own);
        // D-1481: a quantity is a part of its own in each record — the same when it holds the same.
        $compare = new ValueComparison($this->nodes, $fields);
        $compare->load(fn (array $ids): array => $this->data->valuesOfMany($ids), $values);
        $shared  = [];
        $copied  = [];

        foreach ($fields as $field) {
            $shared[$field->id] = $this->sharedRows($field, $recordIds, $values, $compare);
            $copied[$field->id] = $compare->byContent($field);
        }

        $parent = $this->data->create($nodeId)->id;

        foreach ($shared as $fieldId => $rows) {
            if ($copied[$fieldId] && $rows !== []) {
                // A new record may start with an empty part where one is required; the copy takes its place.
                foreach ($this->data->valuesOf($parent) as $row) {
                    if ($row->relationId === $fieldId && $row->value->reference !== null) {
                        $this->data->removeRecord($row->value->reference);
                    }
                }
            }

            foreach ($rows as $index => $row) {
                if ($copied[$fieldId] && $row->value->reference !== null) {
                    $this->data->attachPart($parent, $fieldId, $this->data->copyPart($row->value->reference));

                    continue;
                }

                $index === 0 || $this->isFirstOfLocale($rows, $index)
                    ? $this->data->put($parent, $fieldId, $row->value, $row->locale)
                    : $this->data->appendValue($parent, $fieldId, $row->value, $row->locale);
            }
        }

        $this->bind($recordIds, $shared, $copied, $values, $variantOf, $parent);

        return $parent;
    }

    /**
     * Free records join the variant group of $target (its parent, or the parent of the variant named): the same rule as
     * {@see make()} — every field outside «Je Variante» equal to the parent's, or refused naming field and records; the
     * values are cleared at the joining records, which read them from the parent from then on. A free target makes a new
     * group of all of them.
     *
     * @param list<int> $recordIds
     * @return int the parent's id
     */
    public function join(int $target, array $recordIds): int
    {
        $recordIds = array_values(array_diff(array_unique(array_filter(array_map('intval', $recordIds), static fn (int $id): bool => $id > 0)), [$target]));
        $found     = $this->data->recordsByIds([$target, ...$recordIds]);

        if ($recordIds === [] || count($found) !== count($recordIds) + 1) {
            throw NotYetStorable::thatCannotMakeVariants('every record named must exist.');
        }

        $nodeIds = array_unique(array_map(static fn ($record): int => $record->nodeId, $found));

        if (count($nodeIds) !== 1) {
            throw NotYetStorable::thatCannotMakeVariants('the records stand in different groups.');
        }

        $nodeId = (int) reset($nodeIds);
        ['variantOf' => $variantOf, 'own' => $own] = $this->data->variantFieldsOf($nodeId);

        if ($variantOf === 0) {
            throw NotYetStorable::thatCannotMakeVariants('the group has no field «Variante von».');
        }

        $parent = $this->parentOf($target, $variantOf);

        if ($parent === 0 && ! $this->hasVariants($target, $variantOf)) {
            return $this->make([$target, ...$recordIds]);
        }

        $parent = $parent === 0 ? $target : $parent;
        $values = $this->data->valuesOfMany([$parent, ...$recordIds]);
        $this->refuseLinked($recordIds, $values, $variantOf);

        $fields  = $this->sharedFields($nodeId, $variantOf, $own);
        $compare = new ValueComparison($this->nodes, $fields);
        $compare->load(fn (array $ids): array => $this->data->valuesOfMany($ids), $values);
        $shared  = [];
        $copied  = [];

        foreach ($fields as $field) {
            // The parent's rows lead: a joining record holds the same, or is refused.
            $shared[$field->id] = $this->sharedRows($field, [$parent, ...$recordIds], $values, $compare);
            $copied[$field->id] = $compare->byContent($field);
        }

        $this->bind($recordIds, $shared, $copied, $values, $variantOf, $parent);

        return $parent;
    }

    /**
     * The way back of {@see make()} and {@see join()}: each variant takes its parent's shared values as its own again and
     * stands free; id, stock and labels stay. The parent stays, even when it has no variant left (never delete).
     *
     * @param list<int> $recordIds
     * @return list<int> the parents the variants left
     */
    public function release(array $recordIds): array
    {
        $recordIds = array_values(array_unique(array_filter(array_map('intval', $recordIds), static fn (int $id): bool => $id > 0)));
        $records   = $this->data->recordsByIds($recordIds);

        if ($recordIds === [] || count($records) !== count($recordIds)) {
            throw NotYetStorable::thatCannotMakeVariants('every record named must exist.');
        }

        $parents = [];

        foreach ($records as $record) {
            ['variantOf' => $variantOf, 'own' => $own] = $this->data->variantFieldsOf($record->nodeId);
            $parent = $variantOf === 0 ? 0 : $this->parentOf($record->id, $variantOf);

            if ($parent === 0) {
                throw NotYetStorable::thatCannotMakeVariants(sprintf('#%d is no variant.', $record->id));
            }

            $rows = $this->data->valuesOf($parent);
            $this->data->clear($record->id, $variantOf);

            foreach ($this->sharedFields($record->nodeId, $variantOf, $own) as $field) {
                $mine = array_values(array_filter($rows, static fn (RelationRecord $row): bool => $row->relationId === $field->id));
                $copy = (new ValueComparison($this->nodes, [$field]))->byContent($field);

                foreach ($mine as $index => $row) {
                    if ($copy && $row->value->reference !== null) {
                        $this->data->attachPart($record->id, $field->id, $this->data->copyPart($row->value->reference));

                        continue;
                    }

                    $index === 0 || $this->isFirstOfLocale($mine, $index)
                        ? $this->data->put($record->id, $field->id, $row->value, $row->locale)
                        : $this->data->appendValue($record->id, $field->id, $row->value, $row->locale);
                }
            }

            $parents[$parent] = true;
        }

        // Prüftor 13.12. (never delete): a parent left without variants stays as it is — undo of the act takes the release back.
        return array_keys($parents);
    }

    private function parentOf(int $recordId, int $variantOf): int
    {
        foreach ($this->data->valuesOf($recordId) as $row) {
            if ($row->relationId === $variantOf && $row->value->reference !== null) {
                return $row->value->reference;
            }
        }

        return 0;
    }

    private function hasVariants(int $recordId, int $variantOf): bool
    {
        foreach ($this->data->referrersOf($recordId) as $row) {
            if ($row->relationId === $variantOf) {
                return true;
            }
        }

        return false;
    }

    /**
     * The records become variants of $parent: the shared values cleared (copied parts removed), «Variante von» set.
     *
     * @param list<int>                        $recordIds
     * @param array<int, list<RelationRecord>> $shared
     * @param array<int, bool>                 $copied
     * @param array<int, list<RelationRecord>> $values
     */
    private function bind(array $recordIds, array $shared, array $copied, array $values, int $variantOf, int $parent): void
    {
        foreach ($recordIds as $variant) {
            foreach ($shared as $fieldId => $rows) {
                if ($copied[$fieldId]) {
                    // The variant's own copy goes, and with it the row that held it.
                    foreach ($values[$variant] ?? [] as $row) {
                        if ($row->relationId === $fieldId && $row->value->reference !== null) {
                            $this->data->removeRecord($row->value->reference);
                        }
                    }

                    continue;
                }

                foreach (array_unique(array_map(static fn (RelationRecord $row): string => $row->locale, $rows)) as $locale) {
                    $this->data->clear($variant, $fieldId, $locale);
                }
            }

            $this->data->put($variant, $variantOf, \Taxmod\Core\Model\TypedValue::ofRecordReference($parent));
        }
    }

    /**
     * @param list<int>                               $recordIds
     * @param array<int, list<RelationRecord>>        $values
     */
    private function refuseLinked(array $recordIds, array $values, int $variantOf): void
    {
        foreach ($recordIds as $id) {
            foreach ($values[$id] ?? [] as $row) {
                if ($row->relationId === $variantOf && $row->value->reference !== null) {
                    throw NotYetStorable::thatCannotMakeVariants(sprintf('#%d is already a variant of #%d.', $id, $row->value->reference));
                }
            }
        }

        foreach ($this->data->referrersOfMany($recordIds) as $id => $rows) {
            foreach ($rows as $row) {
                if ($row->relationId === $variantOf) {
                    throw NotYetStorable::thatCannotMakeVariants(sprintf('#%d already has variants.', $id));
                }
            }
        }
    }

    /**
     * The fields the parent takes over: every field but settings, «Variante von», the «Je Variante» ones and what the model
     * derives (a composed name, a summary, a calculation).
     *
     * @param array<int, true> $own
     * @return list<Relation>
     */
    private function sharedFields(int $nodeId, int $variantOf, array $own): array
    {
        $node   = $this->nodes->find($nodeId);
        $fields = $node === null ? [] : $this->relations->fieldRelationsOf($this->framework->inheritanceOwnersOf($node));
        $addons = $this->rendering->addonNamesAt(array_values($fields));
        // A field's type as drawing reads it — also through a node of its own below the type (a «Path» with settings), which
        // the seeded type node alone does not know (GBS-8200, 15.12.: «Path holds parts» refused every real material).
        $this->fieldTypes = $this->rendering->typesFor(array_values($fields));
        $out    = [];

        foreach ($fields as $field) {
            $type = $this->fieldTypes[$field->id] ?? $this->typeNodes->typeOf($field->toNodeId);

            // Drawn, never stored: a summary, a path (D-751), a jump — nothing the parent could take over.
            if ($field->isSetting() || $field->id === $variantOf || isset($own[$field->id])
                || in_array($type, [SimpleType::Summary, SimpleType::Path, SimpleType::Jump], true)
                || $this->rendering->zusammengesetztHier($field, $nodeId)
                || array_intersect(['calculate', \Taxmod\Core\Addon\TextStep::NAME], $addons[$field->id] ?? []) !== []) {
                continue;
            }

            $out[] = $field;
        }

        return $out;
    }

    /**
     * The rows all records agree on; refused where two records hold different values, or where a record holds parts here.
     *
     * @param list<int>                        $recordIds
     * @param array<int, list<RelationRecord>> $values
     * @return list<RelationRecord>
     */
    private function sharedRows(Relation $field, array $recordIds, array $values, ValueComparison $compare): array
    {
        $parts = $field->kind === RelationKind::Composition && ($this->fieldTypes[$field->id] ?? $this->typeNodes->typeOf($field->toNodeId)) === null && ! $compare->byContent($field);
        $seen  = null;
        $from  = 0;
        $empty = 0;

        foreach ($recordIds as $id) {
            $rows = array_values(array_filter($values[$id] ?? [], static fn (RelationRecord $row): bool => $row->relationId === $field->id));

            if ($rows === []) {
                $empty = $empty === 0 ? $id : $empty;

                continue;
            }

            if ($parts) {
                throw NotYetStorable::thatCannotMakeVariants(sprintf('«%s» holds parts at #%d — mark the field «Je Variante» first.', $field->name, $id));
            }

            $key = $compare->keyOf($rows, $field);

            if ($seen !== null && $key !== $compare->keyOf($seen, $field)) {
                throw NotYetStorable::thatCannotMakeVariants(sprintf('«%s» differs between #%d and #%d — make them equal, or mark the field «Je Variante».', $field->name, $from, $id));
            }

            $seen ??= $rows;
            $from = $from === 0 ? $id : $from;
        }

        // Architecture gate 19.11. (PR-4): an empty record would inherit the other's value without anyone saying so — refused.
        if ($seen !== null && $empty > 0) {
            throw NotYetStorable::thatCannotMakeVariants(sprintf('«%s» is filled at #%d and empty at #%d — make them equal first, or mark the field «Je Variante».', $field->name, $from, $empty));
        }

        return $seen ?? [];
    }

    /** @param list<RelationRecord> $rows */
    private function isFirstOfLocale(array $rows, int $index): bool
    {
        for ($before = 0; $before < $index; $before++) {
            if ($rows[$before]->locale === $rows[$index]->locale) {
                return false;
            }
        }

        return true;
    }
}
