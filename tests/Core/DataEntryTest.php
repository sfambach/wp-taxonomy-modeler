<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Exception\ConcurrentChange;
use Taxmod\Core\Exception\NotYetStorable;
use Taxmod\Core\Model\RecordType;
use Taxmod\Core\Model\Node;
use Taxmod\Core\Model\Relation;
use Taxmod\Core\Model\RelationRecord;
use Taxmod\Core\Model\TypedValue;
use Taxmod\Core\Service\DataEntry;
use Taxmod\Core\Service\ModelEditor;
use Taxmod\Tests\Core\Fake\CountingIdentities;
use Taxmod\Tests\Core\Fake\FixedClock;
use Taxmod\Tests\Core\Fake\FixedFramework;
use Taxmod\Tests\Core\Fake\InMemoryNodes;
use Taxmod\Tests\Core\Fake\InMemoryRecords;
use Taxmod\Tests\Core\Fake\InMemoryRelations;
use Taxmod\Tests\Core\Fake\InMemorySettings;
use Taxmod\Core\Model\Setting\SettingsValue;
use Taxmod\Tests\Core\Fake\RecordedChanges;

/**
 * Entering something against a model and finding it again.
 *
 * @see docs/NewConcept/10-domain-core.md
 */
final class DataEntryTest extends TestCase
{
    private InMemoryNodes $nodes;
    private InMemoryRelations $relations;
    private InMemoryRecords $records;
    private ModelEditor $editor;
    private DataEntry $data;

    /** Das Änderungsbuch dieses Dienstes — er hatte lange keines ([D-634](../../docs/NewConcept/90-decision-log.md)). */
    private RecordedChanges $buch;
    /** @var array<string,Node> */
    private array $branchRoot = [];
    private Node $part;
    private Node $text;
    private Node $gram;
    private Relation $description;

    protected function setUp(): void
    {
        $this->relations   = new InMemoryRelations();
        $this->nodes   = new InMemoryNodes($this->relations);
        $this->records = new InMemoryRecords();
        $identities    = new CountingIdentities();

        $make = function (string $name, ?Node $parent) use ($identities): Node {
            // ⚠️ *Eine Zeile statt zweier, seit TASK-018* ([D-581](../../../docs/NewConcept/90-decision-log.md)).
            $node = Node::create(
                $identities->next(),
                $name,
                $parent?->path,
                $parent?->id,
                $parent === null ? 0 : $this->nodes->nextPositionUnder($parent->id)
            );
            $this->nodes->add($node);

            return $node;
        };

        $root  = $make('Root', null);
        $trash = $make('Trash', $root);

        $this->branchRoot['model']        = $make('Model', $root);
        $this->branchRoot['compositions'] = $make('Compositions', $root);

        $primitives = $make('Primitives', $root);

        $this->branchRoot['data-types'] = $make('Data Types', $primitives);
        $this->branchRoot['constants']  = $make('Constants', $primitives);

        $framework = new FixedFramework($root, $trash, $this->branchRoot);

        // ⚠️ *Das Record-Repository geht mit hinein, weil `clearTrash()` es braucht, um die Daten
        // mitzunehmen ([C102](../../docs/NewConcept/10-domain-core.md)). **Ohne es überlebte ein
        // Record seinen Knoten** — und der Docblock der Methode behauptete das Gegenteil.*
        $this->editor = new ModelEditor(
            $this->nodes,
            $this->relations,
            $framework,
            new RecordedChanges(),
            records: $this->records
        );
        $this->buch   = new RecordedChanges();
        $this->data   = new DataEntry($this->records, $this->relations, $this->nodes, $framework, new FixedClock(), $this->buch);

        $this->part = $this->editor->createNode('Part', $this->branchRoot['model']->id);
        $this->text = $this->editor->createNode('Text', $this->branchRoot['data-types']->id);
        $this->gram = $this->editor->createNode('Gramm', $this->branchRoot['constants']->id);

        $this->description = $this->editor->addField($this->part->id, $this->text->id, 'description');
    }

    /** D-155, F47: a move names the inherited fields it costs and how many records hold a value; own fields and shared ancestors stay. */
    #[Test]
    public function a_move_names_the_inherited_fields_it_costs(): void
    {
        $module  = $this->editor->createNode('Module', $this->part->id);
        $treiber = $this->editor->createNode('Motortreiber', $module->id);
        $l298    = $this->editor->createNode('L298', $treiber->id);
        $motoren = $this->editor->createNode('Motoren', $this->part->id);
        $typ     = $this->editor->addField($module->id, $this->text->id, 'Typ');
        $gewicht = $this->editor->addField($module->id, $this->text->id, 'Gewicht');
        $eigen   = $this->editor->addField($treiber->id, $this->text->id, 'Kanäle');

        $a = $this->data->create($treiber->id);
        $b = $this->data->create($l298->id);
        $c = $this->data->create($module->id);
        $this->data->put($a->id, $typ->id, TypedValue::ofText('H-Brücke'));
        $this->data->put($b->id, $typ->id, TypedValue::ofText('Dual'));
        $this->data->put($c->id, $typ->id, TypedValue::ofText('fremd'));
        $this->data->put($a->id, $eigen->id, TypedValue::ofText('2'));

        $weg = $this->data->fieldsLostByMove($this->nodes->byId($treiber->id), $this->nodes->byId($motoren->id));

        self::assertSame(['Typ' => 2, 'Gewicht' => 0], array_combine(
            array_map(static fn (array $f): string => $f['relation']->name, $weg),
            array_column($weg, 'records')
        ), 'Module\'s fields go, counted in the branch only; «description» of Part and the own «Kanäle» stay');
        self::assertSame(['Kanäle'], array_map(static fn (array $f): string => $f['relation']->name, $this->data->fieldsLostByMove($this->nodes->byId($l298->id), $this->nodes->byId($module->id))), 'one level up costs only what the old parent declared');
        self::assertSame([], $this->data->fieldsLostByMove($this->nodes->byId($l298->id), $this->nodes->byId($treiber->id)), 'under the same parent nothing is lost');
        self::assertNotContains($gewicht->id, array_map(static fn (array $f): int => $f['relation']->id, $this->data->fieldsLostByMove($this->nodes->byId($treiber->id), $this->nodes->byId($module->id))));

        // His word 19.12. «verschwinden dürfen sie nicht einfach»: after the move the fields with values are the node's own.
        $this->editor->move($treiber->id, $motoren->id);
        $eigeneNeu = $this->editor->takeFieldsAlong($treiber->id, [$typ]);
        self::assertSame($treiber->id, $eigeneNeu[0]->fromNodeId);
        self::assertSame(['H-Brücke'], array_map(static fn (RelationRecord $r): string => $r->value->text, array_values(array_filter($this->records->valuesOf($a->id), static fn (RelationRecord $r): bool => $r->relationId === $eigeneNeu[0]->id))), 'the value moved to the own field');
        self::assertSame(['Dual'], array_map(static fn (RelationRecord $r): string => $r->value->text, array_values(array_filter($this->records->valuesOf($b->id), static fn (RelationRecord $r): bool => $r->relationId === $eigeneNeu[0]->id))), 'the branch below too');
        self::assertSame(['fremd'], array_map(static fn (RelationRecord $r): string => $r->value->text, array_values(array_filter($this->records->valuesOf($c->id), static fn (RelationRecord $r): bool => $r->relationId === $typ->id))), 'the old owner keeps its field and values');
        self::assertSame([], $this->data->fieldsLostByMove($this->nodes->byId($treiber->id), $this->nodes->byId($motoren->id)), 'nothing left to lose');
    }

    /** D-1794: a value the node presets live is no difference — nothing is stored, and an own value equal to it goes. */
    #[Test]
    public function a_value_equal_to_the_live_preset_is_not_stored_and_an_own_one_goes(): void
    {
        $satz   = $this->data->create($this->part->id);
        $preset = [new RelationRecord($satz->id, $this->description->id, '', TypedValue::ofText('grün'), null, 0, $this->part->id)];
        $this->records->livePresets[$satz->id] = [$this->description->id => $preset];

        $this->data->put($satz->id, $this->description->id, TypedValue::ofText('grün'));
        self::assertSame([], array_values(array_filter($this->records->valuesOf($satz->id), static fn (RelationRecord $r): bool => ! $r->isPreset())), 'nothing stored');
        self::assertSame('grün', $this->records->valuesOf($satz->id)[0]->value->text, 'the preset shows');

        $this->data->put($satz->id, $this->description->id, TypedValue::ofText('blau'));
        self::assertSame('blau', $this->records->valuesOf($satz->id)[0]->value->text, 'a difference is stored and shows');

        $this->data->put($satz->id, $this->description->id, TypedValue::ofText('grün'));
        self::assertSame([], array_values(array_filter($this->records->valuesOf($satz->id), static fn (RelationRecord $r): bool => ! $r->isPreset())), 'back to the group value: the own row went');
    }

    /** D-1909 (Polzahl aus der Bauform): a value the chosen node fixes is the only one the field takes; several allowed are the only ones. */
    #[Test]
    public function what_the_chosen_node_fixes_or_allows_is_the_only_value_the_field_takes(): void
    {
        $satz = $this->data->create($this->part->id);
        $this->records->livePresets[$satz->id] = [$this->description->id => [new RelationRecord($satz->id, $this->description->id, '', TypedValue::ofText('18'), null, 0, 4711, true)]];

        $this->data->put($satz->id, $this->description->id, TypedValue::ofText('18'));
        self::assertSame([], array_values(array_filter($this->records->valuesOf($satz->id), static fn (RelationRecord $r): bool => ! $r->isPreset())), 'the fixed value is not stored');

        try {
            $this->data->put($satz->id, $this->description->id, TypedValue::ofText('20'));
            self::fail('another value than the fixed one was taken');
        } catch (NotYetStorable $e) {
            self::assertStringContainsString('18', $e->getMessage());
        }

        $frei = $this->data->create($this->part->id);
        $this->records->allowedByChoice[$frei->id] = [$this->description->id => [TypedValue::ofText('schmal'), TypedValue::ofText('breit')]];
        $this->data->put($frei->id, $this->description->id, TypedValue::ofText('breit'));
        self::assertSame('breit', $this->records->valuesOf($frei->id)[0]->value->text, 'an allowed value is stored');

        $this->expectException(NotYetStorable::class);
        $this->data->put($frei->id, $this->description->id, TypedValue::ofText('mittel'));
    }

    /** D-1794: «Gruppenwert übernehmen» clears the own value; clearing a field that only shows the preset writes nothing. */
    #[Test]
    public function clearing_takes_the_group_value_and_a_preset_alone_is_nothing_to_clear(): void
    {
        $satz = $this->data->create($this->part->id);
        $this->records->livePresets[$satz->id] = [$this->description->id => [new RelationRecord($satz->id, $this->description->id, '', TypedValue::ofText('grün'), null, 0, $this->part->id)]];
        $vorher = count($this->buch->entries);

        $this->data->clear($satz->id, $this->description->id);
        self::assertSame($vorher, count($this->buch->entries), 'no act for a preset alone');

        $this->data->put($satz->id, $this->description->id, TypedValue::ofText('blau'));
        $this->data->clear($satz->id, $this->description->id);
        self::assertSame('grün', $this->records->valuesOf($satz->id)[0]->value->text);
    }

    /** D-1371: a field that now holds parts refuses to keep the plain values of its old target, or drops them when asked. */
    #[Test]
    public function retargeting_a_field_with_values_of_the_old_shape_is_refused_unless_they_are_dropped(): void
    {
        $adern   = $this->editor->addField($this->part->id, $this->text->id, 'adern');
        $wertTyp = $this->editor->createNode('Einheitenwert', $this->branchRoot['compositions']->id);
        $satz    = $this->data->create($this->part->id);
        $this->data->put($satz->id, $adern->id, TypedValue::ofText('40'));

        try {
            $this->editor->retargetField($this->part->id, $adern->id, $wertTyp->id, true);
            self::fail('the retarget left a plain value on a part field');
        } catch (\Taxmod\Core\Exception\NotAPossibleTarget $e) {
            self::assertStringContainsString('1 stored value', $e->getMessage());
        }

        self::assertSame($this->text->id, $this->relations->byId($adern->id)->toNodeId, 'refused means nothing moved');

        $this->editor->retargetField($this->part->id, $adern->id, $wertTyp->id, true, true);

        self::assertSame($wertTyp->id, $this->relations->byId($adern->id)->toNodeId);
        self::assertSame([], array_values(array_filter($this->records->valuesOf($satz->id), fn ($v): bool => $v->relationId === $adern->id)), 'the old number is gone');
        self::assertSame(0, $this->editor->dropUnfitValues($this->part->id, $adern->id), 'nothing left to drop');
    }

    /**
     * ⚠️ *[D-1148](../../docs/NewConcept/90-decision-log.md): two people, one record. The second save carries what it read, and since the
     * first one wrote in between, it is refused and nothing of it is written.*
     */
    #[Test]
    public function a_save_that_read_an_older_version_is_refused_and_writes_nothing(): void
    {
        $satz    = $this->data->create($this->part->id);
        $gelesen = $this->data->stampOf([$satz->id]);
        $andere  = $this->otherPerson();

        $andere->claim($andere->stampOf([$satz->id]));
        $andere->put($satz->id, $this->description->id, TypedValue::ofText('first'));

        try {
            $this->data->claim($gelesen);
            self::fail('the stale save passed');
        } catch (ConcurrentChange $e) {
            self::assertSame([$satz->id], array_keys($e->records), 'the conflict names the record that moved on');
        }

        self::assertSame('first', $this->records->valuesOf($satz->id)[0]->value->text, 'the first save stands');
    }

    /** ⚠️ *A save of many fields is one change to the record: its version moves once, so the form's next autosave matches again.* */
    #[Test]
    public function one_save_raises_the_record_version_once_and_the_fresh_stamp_passes(): void
    {
        $satz   = $this->data->create($this->part->id);
        $vorher = $this->data->stampOf([$satz->id])->versions[$satz->id];
        $menge  = $this->editor->addField($this->part->id, $this->text->id, 'menge');
        $andere = $this->otherPerson();

        $andere->put($satz->id, $this->description->id, TypedValue::ofText('a'));
        $andere->put($satz->id, $menge->id, TypedValue::ofText('b'));

        $nachher = $this->data->stampOf([$satz->id]);

        self::assertSame($vorher + 1, $nachher->versions[$satz->id]);
        $this->data->claim($nachher);
        $this->addToAssertionCount(1);
    }

    /** ⚠️ *A part belongs to its head (composition): the form carries the part's version too, so a change there is a conflict as well.* */
    #[Test]
    public function a_change_to_a_part_is_a_conflict_for_the_form_that_shows_it(): void
    {
        $stueck = $this->editor->createNode('Stueck', $this->branchRoot['compositions']->id);
        $menge  = $this->editor->addField($stueck->id, $this->text->id, 'menge');
        $kante  = $this->editor->addField($this->part->id, $stueck->id, 'stueck');
        $satz   = $this->data->create($this->part->id);
        $teil   = $this->data->createPart($satz->id, $kante->id);
        $form   = $this->data->stampOf([$satz->id, $teil->id]);

        $this->otherPerson()->put($teil->id, $menge->id, TypedValue::ofText('3'));

        $this->expectException(ConcurrentChange::class);
        $this->data->claim($form);
    }

    #[Test]
    public function a_record_removed_meanwhile_is_a_conflict_too(): void
    {
        $satz = $this->data->create($this->part->id);
        $form = $this->data->stampOf([$satz->id]);

        $this->otherPerson()->removeRecord($satz->id);

        try {
            $this->data->claim($form);
            self::fail('a save onto a removed record passed');
        } catch (ConcurrentChange $e) {
            self::assertSame([$satz->id => null], $e->records);
        }
    }

    /** A second request on the same storage — what another person's browser is. */
    private function otherPerson(): DataEntry
    {
        $framework = new FixedFramework($this->nodes->find(1) ?? throw new \LogicException('no root'), $this->nodes->find(2) ?? throw new \LogicException('no trash'), $this->branchRoot);

        return new DataEntry($this->records, $this->relations, $this->nodes, $framework, new FixedClock(), new RecordedChanges());
    }

    #[Test]
    public function a_reference_onto_the_model_root_takes_any_record_under_model(): void
    {
        // ⚠️ *D-958 F3a, live am 2026-10-21 abgewiesen: «Model has no records of its own».*
        $material = $this->editor->createNode('Material', $this->branchRoot['model']->id);
        $bezug    = $this->editor->addField($material->id, $this->branchRoot['model']->id, 'Bezug Ding', \Taxmod\Core\Model\RelationKind::Aggregation);
        $teil     = $this->data->create($this->part->id);
        $satz     = $this->data->create($material->id);

        $this->data->put($satz->id, $bezug->id, TypedValue::ofRecordReference($teil->id));

        self::assertSame($teil->id, $this->records->valuesOf($satz->id)[0]->value->reference);
    }

    /**
     * ⚠️ *[D-1012](../../docs/NewConcept/90-decision-log.md), sein Wort: «record duplizieren fehlt 1% toleranz copieren und 6% draus machen».
     * Die Kopie trägt dieselben Werte; ein Teil wird mitkopiert, nicht doppelt verwiesen; das Original bleibt, wie es war.*
     */
    #[Test]
    public function a_duplicate_carries_the_values_and_its_own_copy_of_each_part(): void
    {
        $stueck = $this->editor->createNode('Stueck', $this->branchRoot['compositions']->id);
        $menge  = $this->editor->addField($stueck->id, $this->text->id, 'menge');
        $kante  = $this->editor->addField($this->part->id, $stueck->id, 'stueck');
        $satz   = $this->data->create($this->part->id);
        $this->data->put($satz->id, $this->description->id, TypedValue::ofText('220 Ohm 1 %'));
        $teil   = $this->data->createPart($satz->id, $kante->id);
        $this->data->put($teil->id, $menge->id, TypedValue::ofText('0,6 W'));

        $kopie = $this->data->duplicate($satz->id);

        $werte = [];

        foreach ($this->records->valuesOf($kopie->id) as $zeile) {
            $werte[$zeile->relationId] = $zeile->value;
        }

        self::assertNotSame($satz->id, $kopie->id);
        self::assertSame($this->part->id, $kopie->nodeId);
        self::assertSame('220 Ohm 1 %', $werte[$this->description->id]->text);
        self::assertNotSame($teil->id, $werte[$kante->id]->reference, 'die Kopie hat ihren eigenen Teil');
        self::assertSame('0,6 W', $this->records->valuesOf((int) $werte[$kante->id]->reference)[0]->value->text, 'mit dessen Werten');
    }

    /** 22.12. (1.0.1): an order item copied stood alone, without its order — a copied part hangs at the same holder. */
    #[Test]
    public function a_duplicated_part_hangs_at_the_same_holder(): void
    {
        $stueck = $this->editor->createNode('Position', $this->branchRoot['compositions']->id);
        $menge  = $this->editor->addField($stueck->id, $this->text->id, 'menge');
        $kante  = $this->editor->setMultiplicity($this->part->id, $this->editor->addField($this->part->id, $stueck->id, 'positionen')->id, \Taxmod\Core\Model\Multiplicity::ZeroToMany);
        $satz   = $this->data->create($this->part->id);
        $teil   = $this->data->createPart($satz->id, $kante->id);
        $this->data->put($teil->id, $menge->id, TypedValue::ofText('3'));

        $kopie = $this->data->duplicate($teil->id);

        $teile = array_map(static fn ($z): ?int => $z->value->reference, array_values(array_filter($this->records->valuesOf($satz->id), static fn ($z): bool => $z->relationId === $kante->id)));

        self::assertSame([$teil->id, $kopie->id], $teile, 'the copy is the next part of the same holder');
        self::assertSame('3', $this->records->valuesOf($kopie->id)[0]->value->text);
    }

    #[Test]
    public function a_record_is_entered_against_a_model_node(): void
    {
        $record = $this->data->create($this->part->id);

        self::assertSame($this->part->id, $record->nodeId);
        self::assertGreaterThan(0, $record->id);
    }

    /** ⚠️ *D-955: die Datenblätter einer Stückliste — einem Weg über Satzverweise folgen, am Ende nach einem Knotenwert filtern.* */
    #[Test]
    public function records_along_a_path_are_collected_once_and_filtered_at_the_end(): void
    {
        $r = static fn (int $satz, int $feld, TypedValue $wert, int $pos = 0): \Taxmod\Core\Model\RelationRecord => \Taxmod\Core\Model\RelationRecord::direct($satz, $feld, $wert, '', $pos);

        $start = $this->records->add(new \Taxmod\Core\Model\NodeRecord(0, $this->part->id, 1, '2026-10-21 10:00:00', \Taxmod\Core\Model\RecordType::User));
        $a     = $this->records->add(new \Taxmod\Core\Model\NodeRecord(0, $this->part->id, 1, '2026-10-21 10:00:00', \Taxmod\Core\Model\RecordType::User));
        $b     = $this->records->add(new \Taxmod\Core\Model\NodeRecord(0, $this->part->id, 1, '2026-10-21 10:00:00', \Taxmod\Core\Model\RecordType::User));
        $blatt = $this->records->add(new \Taxmod\Core\Model\NodeRecord(0, $this->part->id, 1, '2026-10-21 10:00:00', \Taxmod\Core\Model\RecordType::User));
        $web   = $this->records->add(new \Taxmod\Core\Model\NodeRecord(0, $this->part->id, 1, '2026-10-21 10:00:00', \Taxmod\Core\Model\RecordType::User));

        $this->records->putValue($r($start, 11, TypedValue::ofRecordReference($a), 0));
        $this->records->putValue($r($start, 11, TypedValue::ofRecordReference($b), 1));
        $this->records->putValue($r($a, 12, TypedValue::ofRecordReference($blatt), 0));
        $this->records->putValue($r($b, 12, TypedValue::ofRecordReference($blatt), 0));
        $this->records->putValue($r($b, 12, TypedValue::ofRecordReference($web), 1));
        $this->records->putValue($r($blatt, 13, TypedValue::ofReference(900)));
        $this->records->putValue($r($web, 13, TypedValue::ofReference(901)));

        self::assertSame([$blatt, $web], $this->data->recordsAlong($start, [11, 12]), 'jeder Satz einmal');
        self::assertSame([$blatt], $this->data->recordsAlong($start, [11, 12], 13, 900), 'nur die Datenblätter');
        self::assertSame([], $this->data->recordsAlong($start, [99]));
    }

    /** ⚠️ *D-916 «Rückverweise»: die Käufe unter einer Platinen-Revision, nur über das gewählte Feld.* */
    #[Test]
    public function records_pointing_here_through_a_field_are_found_once_in_number_order(): void
    {
        $satz = fn (): int => $this->records->add(new \Taxmod\Core\Model\NodeRecord(0, $this->part->id, 1, '2026-10-22 10:00:00', \Taxmod\Core\Model\RecordType::User));
        $revision = $satz();
        $zweiter  = $satz();
        $erster   = $satz();
        $fremd    = $satz();

        $this->records->putValue(\Taxmod\Core\Model\RelationRecord::direct($erster, 21, TypedValue::ofRecordReference($revision)));
        $this->records->putValue(\Taxmod\Core\Model\RelationRecord::direct($zweiter, 21, TypedValue::ofRecordReference($revision)));
        $this->records->putValue(\Taxmod\Core\Model\RelationRecord::direct($fremd, 22, TypedValue::ofRecordReference($revision)));

        self::assertSame([$zweiter, $erster], $this->data->referrersVia($revision, 21));
        self::assertSame([], $this->data->referrersVia($revision, 99));
    }

    #[Test]
    public function it_keeps_the_model_version_it_was_written_against(): void
    {
        // D-060, D-210: *written against*, not *checked against*. Records at several versions
        // are a normal steady state.
        $before = $this->nodes->byId($this->part->id)->version;
        $record = $this->data->create($this->part->id);

        $this->editor->rename($this->part->id, 'Bauteil');

        self::assertSame($before, $this->data->find($record->id)->nodeVersion);
        self::assertGreaterThan($before, $this->nodes->byId($this->part->id)->version);
    }

    #[Test]
    public function a_data_type_has_no_records_of_its_own(): void
    {
        // D-183: only branches with instances have them. A `Text` node is not a thing somebody
        // owns three of.
        $this->expectException(NotYetStorable::class);

        $this->data->create($this->text->id);
    }

    #[Test]
    public function a_value_goes_in_and_comes_back(): void
    {
        $record = $this->data->create($this->part->id);

        $this->data->put($record->id, $this->description->id, TypedValue::ofText('a resistor'));

        $values = $this->data->valuesOf($record->id);

        self::assertCount(1, $values);
        self::assertSame('a resistor', $values[0]->value->text);
    }

    #[Test]
    public function the_relation_is_the_whole_address(): void
    {
        // ⚠️ D-134, and it is what makes the data searchable: the relation is indexed.
        //
        // ⚠️ *Hier stand daneben noch der Pfad. **Er ist mit Fassung 39 gefallen** (TASK-002,
        // [D-667](../../docs/NewConcept/90-decision-log.md)): gemessen trug jede lebende Zeile darin
        // ihre eigene `relation_id` und sonst nichts.*
        $record = $this->data->create($this->part->id);

        $this->data->put($record->id, $this->description->id, TypedValue::ofText('x'));

        $value = $this->data->valuesOf($record->id)[0];

        self::assertSame($this->description->id, $value->relationId);
    }

    #[Test]
    public function a_constant_is_stored_as_a_reference_to_a_node(): void
    {
        $unit   = $this->editor->addField($this->part->id, $this->gram->id, 'unit');
        $record = $this->data->create($this->part->id);

        $this->data->put($record->id, $unit->id, TypedValue::ofReference($this->gram->id));

        $value = $this->data->valuesOf($record->id)[0];

        self::assertSame($this->gram->id, $value->value->reference);
        self::assertNull($value->value->text);
    }

    #[Test]
    public function a_composed_target_is_refused_rather_than_stored_in_the_wrong_place(): void
    {
        // ⚠️ Unfinished work, said plainly. Storing it inline would look right until somebody
        // tried to share it.
        $line = $this->editor->createNode('Order line', $this->branchRoot['compositions']->id);
        $has  = $this->editor->addField($this->part->id, $line->id, 'lines');

        $record = $this->data->create($this->part->id);

        $this->expectException(NotYetStorable::class);

        $this->data->put($record->id, $has->id, TypedValue::ofInt(1));
    }

    #[Test]
    public function a_value_can_be_written_against_an_inherited_attribute(): void
    {
        // The tree *is* inheritance, so a child's record answers what the parent declared.
        $child  = $this->editor->createNode('Resistor', $this->part->id);
        $record = $this->data->create($child->id);

        $this->data->put($record->id, $this->description->id, TypedValue::ofText('inherited attribute'));

        self::assertSame('inherited attribute', $this->data->valuesOf($record->id)[0]->value->text);
    }

    #[Test]
    public function an_attribute_of_a_different_model_is_refused(): void
    {
        $other = $this->editor->createNode('Supplier', $this->branchRoot['model']->id);
        $alien = $this->editor->addField($other->id, $this->text->id, 'note');

        $record = $this->data->create($this->part->id);

        $this->expectException(NotYetStorable::class);

        $this->data->put($record->id, $alien->id, TypedValue::ofText('nowhere'));
    }

    #[Test]
    public function a_second_write_replaces_the_first(): void
    {
        $record = $this->data->create($this->part->id);

        $this->data->put($record->id, $this->description->id, TypedValue::ofText('first'));
        $this->data->put($record->id, $this->description->id, TypedValue::ofText('second'));

        $values = $this->data->valuesOf($record->id);

        self::assertCount(1, $values);
        self::assertSame('second', $values[0]->value->text);
    }

    #[Test]
    public function clearing_leaves_the_attribute_unanswered(): void
    {
        // ⚠️ A missing row means *not answered*, never *no* — three states at `0..1`, and
        // collapsing the last two loses them for good.
        $record = $this->data->create($this->part->id);

        $this->data->put($record->id, $this->description->id, TypedValue::ofText('something'));
        $this->data->clear($record->id, $this->description->id);

        self::assertSame([], $this->data->valuesOf($record->id));
    }

    #[Test]
    public function the_records_of_a_model_can_be_listed(): void
    {
        $this->data->create($this->part->id);
        $this->data->create($this->part->id);
        $this->data->create($this->editor->createNode('Supplier', $this->branchRoot['model']->id)->id);

        self::assertCount(2, $this->data->recordsOf($this->part->id));
    }

    #[Test]
    public function a_record_is_found_again_by_what_it_holds(): void
    {
        // The owner's own check for this package.
        $wanted = $this->data->create($this->part->id);
        $other  = $this->data->create($this->part->id);

        $this->data->put($wanted->id, $this->description->id, TypedValue::ofText('4k7'));
        $this->data->put($other->id, $this->description->id, TypedValue::ofText('10k'));

        $found = $this->data->findByValue($this->description->id, TypedValue::ofText('4k7'));

        self::assertCount(1, $found);
        self::assertSame($wanted->id, $found[0]->id);
    }

    #[Test]
    public function record_ids_are_their_own_space_and_may_collide_with_node_ids(): void
    {
        // D-164: the two halves do not share a number space, and nothing goes wrong when the
        // numbers happen to be the same — the branch decides what a reference resolves to.
        $record = $this->data->create($this->part->id);

        self::assertNotNull($this->nodes->find($record->id) ?? $this->data->find($record->id));
        self::assertSame($record->id, $this->data->find($record->id)->id);
    }

    /**
     * ⚠️ **[D-232](../../docs/NewConcept/90-decision-log.md): Mehrfachheit spielt für die Speicherung
     * keine Rolle** — fünf Ganzzahlen sind fünf **Zeilen** in einem Datensatz, nicht fünf Datensätze.
     *
     * ⚠️ *Und sie sind **Zeilen**, nicht Adressen ([D-530](../../docs/NewConcept/90-decision-log.md)):
     * alle drei stehen an derselben Kante. **Was sie trennt, ist die Id,
     * die jede Zeile immer schon hatte** — der Eigentümer: «warum führen wir jetzt eine neue Zahl ein,
     * wo wir doch die Id des Records haben?»*
     */
    #[Test]
    public function several_values_of_one_attribute_are_several_rows_in_one_record(): void
    {
        $record = $this->data->create($this->part->id);

        $this->data->appendValue($record->id, $this->description->id, TypedValue::ofText('erster'));
        $this->data->appendValue($record->id, $this->description->id, TypedValue::ofText('zweiter'));

        $werte = $this->data->valuesOf($record->id);

        self::assertCount(2, $werte);
        self::assertCount(1, $this->data->recordsOf($this->part->id), 'und trotzdem nur ein Datensatz');

        self::assertSame(
            $werte[0]->relationId,
            $werte[1]->relationId,
            'beide teilen sich eine Kante'
        );

        self::assertNotSame($werte[0]->id, $werte[1]->id, 'die Zeilen-Id trennt sie');
        self::assertLessThan($werte[1]->position, $werte[0]->position, 'und position ordnet sie');
    }

    /**
     * ⚠️ **«Setze den Wert» kann ein Feld mit mehreren Werten nicht beantworten.**
     * *Vorher verhinderte der eindeutige Schlüssel den Fall; seit [D-530](../../docs/NewConcept/90-decision-log.md)
     * stehen mehrere Zeilen nebeneinander, und eine davon zu raten wäre in der Hälfte der Fälle
     * die falsche.*
     */
    #[Test]
    public function setting_the_value_of_a_field_that_holds_several_is_refused(): void
    {
        $record = $this->data->create($this->part->id);

        $this->data->appendValue($record->id, $this->description->id, TypedValue::ofText('erster'));
        $this->data->appendValue($record->id, $this->description->id, TypedValue::ofText('zweiter'));

        $this->expectException(\Taxmod\Core\Exception\NotYetStorable::class);

        $this->data->put($record->id, $this->description->id, TypedValue::ofText('welcher denn?'));
    }

    // ------------------------------------- ein Record ohne seinen Knoten darf es nicht geben

    /**
     * ⚠️ **[C102](../../docs/NewConcept/10-domain-core.md) durchgesetzt, und der Eigentümer hat die
     * Regel gestellt:** *«solange noch eine Referenz da ist, kann ein Knoten nicht endgültig gelöscht
     * werden. Somit wäre ein Record ohne Knoten undenkbar. Und wenn man ihn löschen will und das Risiko
     * eingeht, dann müssen die Daten mitgelöscht werden … **sonst weiss man ja auch gar nicht, wie
     * dieser Record interpretiert werden soll.**»*
     *
     * ⚠️ *Der Docblock von `clearTrash()` behauptete das seit dem Anfang — «settings, labels, **records**
     * und relations» — und die Methode löschte vier von sechs. **Geschrieben und nicht gebaut.***
     */
    #[Test]
    public function clearing_the_trash_takes_a_nodes_records_with_it(): void
    {
        $record = $this->data->create($this->part->id);

        $this->data->put($record->id, $this->description->id, TypedValue::ofText('4k7'));

        self::assertCount(1, $this->data->recordsOf($this->part->id));
        self::assertCount(1, $this->data->valuesOf($record->id));

        $this->editor->moveToTrash($this->part->id);

        $gone = $this->editor->clearTrash();

        // ⚠️ *Der Akt sagt auch, was ging — eine Oberfläche muss «und 1 Datensatz» nennen können.*
        self::assertSame(1, $gone['records']);
        self::assertSame(1, $gone['values']);

        self::assertSame([], $this->data->recordsOf($this->part->id));
        self::assertSame([], $this->data->valuesOf($record->id));
    }

    #[Test]
    public function a_record_of_an_untouched_node_survives_the_clearing(): void
    {
        // ⚠️ *Die Gegenprobe, ohne die die obige Zusage auch von einem `DELETE FROM records` erfüllt
        // wäre.*
        $other       = $this->editor->createNode('Widerstand', $this->branchRoot['model']->id);
        $otherRecord = $this->data->create($other->id);

        $this->data->create($this->part->id);
        $this->editor->moveToTrash($this->part->id);
        $this->editor->clearTrash();

        self::assertCount(1, $this->data->recordsOf($other->id));
        self::assertNotNull($this->records->find($otherRecord->id));
    }

    /**
     * ⚠️ **Der Akt raeumt auch nur eine Auswahl** (TASK-039). *Der Grund ist gemessener Schaden: ein
     * Waechterlauf leerte den ganzen Papierkorb und nahm mit, was der Eigentuemer selbst geparkt hatte.
     * **Wer nur seinen eigenen Unrat wegraeumen will, muss das sagen koennen.***
     */
    #[Test]
    public function it_clears_only_the_parked_nodes_it_was_given(): void
    {
        $seiner = $this->editor->createNode('Sein Geparktes', $this->branchRoot['model']->id);

        $this->editor->moveToTrash($seiner->id);
        $this->editor->moveToTrash($this->part->id);

        $gone = $this->editor->clearTrash([$this->part->id]);

        self::assertSame(1, $gone['nodes']);
        self::assertNull($this->nodes->find($this->part->id));
        self::assertNotNull($this->nodes->find($seiner->id));
    }

    /**
     * ⚠️ *[D-819](../../docs/NewConcept/90-decision-log.md): eine Einstellungszeile an einem **fremden** Knoten, die an einer Kante
     * des geleerten Unterbaums hängt, geht mit — sonst hält sie die Kante fest. Die eigene Zeile des fremden Knotens bleibt.*
     */
    #[Test]
    public function clearing_the_trash_takes_settings_rows_at_its_fields_on_other_nodes(): void
    {
        $settings = new InMemorySettings();
        $editor   = new ModelEditor(
            $this->nodes,
            $this->relations,
            (new \ReflectionProperty(ModelEditor::class, 'framework'))->getValue($this->editor),
            new RecordedChanges(),
            records: $this->records,
            settings: $settings
        );

        $anDerKante = $settings->addValue(SettingsValue::atNode($this->text->id, 'NodeAttributes', 'renderer', TypedValue::ofText('compact'), $this->description->id));
        $eigene     = $settings->addValue(SettingsValue::atNode($this->text->id, 'NodeAttributes', 'renderer', TypedValue::ofText('plain')));

        $editor->moveToTrash($this->part->id);
        $editor->clearTrash([$this->part->id]);

        self::assertNull($settings->findValue((int) $anDerKante->id));
        self::assertNotNull($settings->findValue((int) $eigene->id));
    }

    // ------------------------------------- ein Wert an einer Verwendungsstelle

    /**
     * ⚠️ **Die Kette wird geprüft, aber nicht aufgeschrieben** (Fassung 39, TASK-002).
     * *Der Speicher konnte seit Paket 1 eine mehrstufige Adresse, und **gemessen am 2026-08-30 trug
     * kein einziger Pfad in `relation_records` einen Punkt**. Die Frage, die sie beantworten sollte,
     * beantwortet seit [D-667](../../docs/NewConcept/90-decision-log.md) der Satz.*
     *
     * ⚠️ **Der Eigentümer hat den Umweg abgeschnitten, den ich bauen wollte:** *«wir haben alle
     * Mittel, einer Kanten-Knoten-Kombination in jeglicher Schachtelung Daten zuzuweisen — **warum
     * brauche ich hier ein zusätzliches Mittel?**» Es ist kein Datensatz an der Kante, sondern ein
     * Wert im Datensatz des Besitzers, adressiert über die Kette.*
     */
    #[Test]
    public function a_value_may_sit_at_a_use_site(): void
    {
        $renderer = $this->editor->addField($this->text->id, $this->gram->id, 'renderer');
        $record   = $this->data->create($this->part->id);

        $this->data->putAt($record->id, [$this->description->id, $renderer->id], TypedValue::ofText('kompakt'));

        $werte = $this->data->valuesAt($record->id, [$this->description->id, $renderer->id]);

        self::assertCount(1, $werte);
        self::assertSame('kompakt', $werte[0]->value->text);

        // ⚠️ *Die **letzte** Stufe steht in `relation_id`, damit «alle Renderer, wo auch immer sie sitzen»
        // ein indizierter Zugriff bleibt (D-134). **Sie ist seit Fassung 39 die ganze Adresse**
        // (TASK-002); die Kette davor wird abgegangen und geprüft, aber nicht aufgeschrieben.*
        self::assertSame($renderer->id, $werte[0]->relationId);
    }

    /**
     * ⚠️ **Der eigentliche Wert der Kette ist die Prüfung, nicht das Zusammensetzen.** *Eine Adresse
     * «Feld A, darin Feld B» ist nur etwas wert, wenn B wirklich ein Feld des Zieles von A ist.
     * **Ohne die Prüfung könnte man an jede erfundene Stelle schreiben**, und es fiele erst auf, wenn
     * jemand dort etwas sucht.*
     */
    #[Test]
    public function an_invented_second_step_is_refused(): void
    {
        $record = $this->data->create($this->part->id);

        $this->expectException(NotYetStorable::class);

        // ⚠️ *Auf die **Begründung** geprüft und nicht nur auf die Ausnahme: eine Gegenprobe zeigte, dass
        // der Test auch grün blieb, als die Kettenprüfung durch eine **andere** Verweigerung ersetzt
        // wurde. **Eine Zusage, die jede Ausnahme annimmt, prüft die Regel nicht.***
        $this->expectExceptionMessage($this->nodes->byId($this->text->id)->name);

        // `description` ist ein Feld von `Part`, aber nicht von `Text`.
        $this->data->putAt($record->id, [$this->description->id, $this->description->id], TypedValue::ofText('nirgends'));
    }

    /**
     * ⚠️ *Der Wert **des Feldes** und der Wert **an der Verwendungsstelle** sind zwei Stellen und
     * überschreiben einander nicht — sie stehen an zwei verschiedenen Kanten.*
     */
    #[Test]
    public function the_field_and_its_use_site_are_two_places(): void
    {
        $renderer = $this->editor->addField($this->text->id, $this->gram->id, 'renderer');
        $record   = $this->data->create($this->part->id);

        $this->data->put($record->id, $this->description->id, TypedValue::ofText('4k7'));
        $this->data->putAt($record->id, [$this->description->id, $renderer->id], TypedValue::ofText('kompakt'));

        self::assertCount(2, $this->data->valuesOf($record->id));
        self::assertSame('4k7', $this->data->valuesAt($record->id, [$this->description->id])[0]->value->text);
        self::assertSame('kompakt', $this->data->valuesAt($record->id, [$this->description->id, $renderer->id])[0]->value->text);

    }

    /**
     * ⚠️ **Der Dienst meldete überhaupt nicht** ([D-634](../../docs/NewConcept/90-decision-log.md)):
     * *4 354 Schattenzeilen bei Datensatzwerten gegen **null** Chronikzeilen. Wer einen Wert änderte,
     * erzeugte keine Chronik.*
     */
    #[Test]
    public function eine_wertaenderung_kommt_ins_aenderungsbuch(): void
    {
        $satz = $this->data->create($this->part->id);

        $this->data->put($satz->id, $this->description->id, TypedValue::ofText('rot'));
        $this->data->put($satz->id, $this->description->id, TypedValue::ofText('blau'));
        $this->data->clear($satz->id, $this->description->id);

        $verben = array_map(static fn (array $z): string => $z[2], $this->buch->entries);

        self::assertContains('record created', $verben, 'das Anlegen meldet');
        self::assertContains('value set', $verben, 'das Schreiben meldet');
        self::assertContains('value cleared', $verben, 'das Leeren meldet');
    }

    /**
     * ⚠️ *Die Version ist Pflicht, und «irgendeine Zahl» genügt nicht: die zweite Schreibung trifft
     * dieselbe Zeile, also muss ihre Version höher sein als die der ersten. **Eine fest verdrahtete 1
     * bestünde die erste Zusage und nicht diese.***
     */
    #[Test]
    public function jede_gemeldete_wertaenderung_traegt_ihre_version(): void
    {
        $satz = $this->data->create($this->part->id);

        $this->data->put($satz->id, $this->description->id, TypedValue::ofText('rot'));
        $this->data->put($satz->id, $this->description->id, TypedValue::ofText('blau'));

        foreach ($this->buch->entries as $zeile) {
            self::assertNotNull($zeile[6], sprintf('«%s» steht ohne Version im Buch', $zeile[2]));
        }

        $gesetzt = array_values(array_filter(
            $this->buch->entries,
            static fn (array $z): bool => $z[2] === 'value set'
        ));

        self::assertCount(2, $gesetzt);
        self::assertGreaterThan($gesetzt[0][6], $gesetzt[1][6], 'die zweite Schreibung zählt die Version hoch');
    }

    /**
     * ⚠️ *Ein Teil und der Verweis, der ihn hält, sind **ein** Akt
     * ([D-348](../../docs/NewConcept/90-decision-log.md)) — sonst stünde der Satz in einer
     * Änderungsgruppe und der Verweis auf ihn in einer anderen.*
     */
    #[Test]
    public function ein_teil_und_sein_verweis_liegen_in_einer_aenderungsgruppe(): void
    {
        $stueck = $this->editor->createNode('Stueck', $this->branchRoot['compositions']->id);
        $kante  = $this->editor->addField($this->part->id, $stueck->id, 'stueck');

        $satz = $this->data->create($this->part->id);

        $this->buch->entries = [];

        $this->data->createPart($satz->id, $kante->id);

        $gruppen = array_unique(array_map(static fn (array $z): int => $z[5], $this->buch->entries));

        self::assertNotSame([], $this->buch->entries, 'der Akt hat gemeldet');
        self::assertCount(1, $gruppen, 'und alles liegt in einer Aenderungsgruppe');
    }

    // ------------------------------------------------- die Art wird umgestellt (D-651, D-653, D-654)

    /**
     * ⚠️ **Sein Wort:** *«default / user / example muss einstellbar sein.»* *Und was umgestellt wird,
     * ist eine **Wirkung** und keine Beschriftung ([D-654](../../docs/NewConcept/90-decision-log.md)):
     * ein `default` belegt jeden kuenftigen Datensatz vor, ein `example` wird nur gezeigt.*
     */
    #[Test]
    public function the_kind_of_an_existing_record_can_be_changed(): void
    {
        $satz = $this->data->create($this->part->id, RecordType::Example);

        $this->data->retypeRecord($satz->id, RecordType::Default);

        self::assertSame(RecordType::Default, $this->records->find($satz->id)?->recordType);
    }

    /** ⚠️ *Mit Chronik wie jede andere Aenderung — sonst waere die alte Art einfach fort.* */
    #[Test]
    public function changing_the_kind_is_written_down(): void
    {
        $satz = $this->data->create($this->part->id, RecordType::User);

        $vorher = count($this->buch->entries);

        $this->data->retypeRecord($satz->id, RecordType::Example);

        $gemeldet = array_slice($this->buch->entries, $vorher);
        $verben   = array_map(static fn (array $z): string => $z[2], $gemeldet);

        self::assertContains('record retyped', $verben);
    }

    /**
     * ⚠️ **Dieselbe Art ist kein Ereignis.** *Ein Formular, das seinen eigenen Zustand
     * zurueckschickt, darf keine Version hochzaehlen — eine Chronik voll unveraenderter Zeilen ist
     * keine Chronik.*
     */
    #[Test]
    public function the_same_kind_again_changes_nothing(): void
    {
        $satz = $this->data->create($this->part->id, RecordType::User);

        $vorher = count($this->buch->entries);

        $this->data->retypeRecord($satz->id, RecordType::User);

        self::assertCount($vorher, $this->buch->entries);
    }

    /** Der Einstellungssatz dieses Knotens — die Adresse, an der eine Einstellung hängt (D-704). */
    private function settingsRecordOf(int $nodeId): int
    {
        foreach ($this->records->ofNode($nodeId) as $satz) {
            if ($satz->recordType === RecordType::Settings) {
                return $satz->id;
            }
        }

        return 0;
    }

    /** ⚠️ *Sein Wort (D-756): «Datensatz in Kindknoten oder Vater verschieben» — nach oben fallen Werte an Feldern, die der Vater nicht hat, mit Ansage.* */
    #[Test]
    public function a_record_moves_up_and_down_and_loses_only_what_the_parent_cannot_hold(): void
    {
        $child  = $this->editor->createNode('Sub', $this->part->id);
        $eigen  = $this->editor->addField($child->id, $this->text->id, 'nur hier');
        $record = $this->data->create($child->id);
        $this->data->put($record->id, $this->description->id, TypedValue::ofText('bleibt'));
        $this->data->put($record->id, $eigen->id, TypedValue::ofText('fällt'));

        self::assertSame(['nur hier'], array_map(static fn ($r) => $r->name, $this->data->lostOnMove($record->id, $this->part->id)), 'die Ansage');

        $oben = $this->data->moveRecord($record->id, $this->part->id);

        self::assertSame($this->part->id, $oben->nodeId);
        self::assertSame($this->part->id, $this->records->find($record->id)?->nodeId);
        $werte = $this->data->valuesOf($record->id);
        self::assertCount(1, $werte, 'der Wert am Feld, das der Vater nicht hat, ist gefallen');
        self::assertSame('bleibt', $werte[0]->value->text);
        self::assertContains('record moved', $this->buch->verbsFor($record->id));

        $unten = $this->data->moveRecord($record->id, $child->id);

        self::assertSame($child->id, $unten->nodeId);
        self::assertSame([], $this->data->lostOnMove($record->id, $child->id), 'nach unten fällt nichts');
    }

    #[Test]
    public function a_record_does_not_move_to_a_node_that_is_neither_parent_nor_child(): void
    {
        $fremd  = $this->editor->createNode('Fremd', $this->branchRoot['model']->id);
        $record = $this->data->create($this->part->id);

        $this->expectException(NotYetStorable::class);

        $this->data->moveRecord($record->id, $fremd->id);
    }

    /** ⚠️ *Sein Wort (D-1073): «wo es abgelegt ist im tax baum das müsste ich ja auch ändern können» — in einem Schritt, im eigenen Ast.* */
    #[Test]
    public function a_record_moves_anywhere_in_its_branch_when_asked_to(): void
    {
        $fremd  = $this->editor->createNode('Fremd', $this->branchRoot['model']->id);
        $record = $this->data->create($this->part->id);

        self::assertSame($fremd->id, $this->data->moveRecord($record->id, $fremd->id, true)->nodeId);
        self::assertSame($fremd->id, $this->records->find($record->id)?->nodeId);
    }

    /** ⚠️ *D-1073: ein fremder Verweis, der den Satz wählen durfte, muss es nach dem Umzug noch dürfen (D-753) — sonst abgewiesen.* */
    #[Test]
    public function a_record_does_not_move_out_of_reach_of_a_field_that_chose_it(): void
    {
        $fremd      = $this->editor->createNode('Fremd', $this->branchRoot['model']->id);
        $halter     = $this->editor->createNode('Halter', $this->branchRoot['model']->id);
        $verweis    = $this->editor->addField($halter->id, $this->part->id, 'Teil', \Taxmod\Core\Model\RelationKind::Aggregation);
        $record     = $this->data->create($this->part->id);
        $halterSatz = $this->data->create($halter->id);
        $this->data->put($halterSatz->id, $verweis->id, TypedValue::ofRecordReference($record->id));

        self::assertSame(['Teil'], array_map(static fn ($r) => $r->name, $this->data->strandedOnMove($record->id, $fremd->id)));

        $this->expectException(NotYetStorable::class);

        $this->data->moveRecord($record->id, $fremd->id, true);
    }

    /** ⚠️ *D-1073: nach unten bleibt der Satz in der Auswahl des Verweises — der Umzug geht.* */
    #[Test]
    public function a_record_moves_into_a_child_while_a_field_still_reaches_it(): void
    {
        $child      = $this->editor->createNode('Sub', $this->part->id);
        $halter     = $this->editor->createNode('Halter', $this->branchRoot['model']->id);
        $verweis    = $this->editor->addField($halter->id, $this->part->id, 'Teil', \Taxmod\Core\Model\RelationKind::Aggregation);
        $record     = $this->data->create($this->part->id);
        $halterSatz = $this->data->create($halter->id);
        $this->data->put($halterSatz->id, $verweis->id, TypedValue::ofRecordReference($record->id));

        self::assertSame($child->id, $this->data->moveRecord($record->id, $child->id)->nodeId);
    }

    /** ⚠️ *D-1073: der Umzug läuft durch den Nachlauf — Rechen- und Zusammenfassungsfelder des neuen Knotens werden geschrieben.* */
    #[Test]
    public function a_moved_record_runs_the_after_write_hook(): void
    {
        $child  = $this->editor->createNode('Sub', $this->part->id);
        $record = $this->data->create($this->part->id);
        $gerufen = [];
        $this->data->afterWrite(static function (array $saetze) use (&$gerufen): void {
            $gerufen = [...$gerufen, ...$saetze];
        });

        $this->data->moveRecord($record->id, $child->id);
        $this->data->afterWrite(null);

        self::assertContains($record->id, $gerufen);
    }

    /**
     * D-1692 (Stefan 09.12. «speichern kopf von bestellung braucht ewigkeiten»): the record editor sends the whole form; a field that
     * keeps its value and an empty field left empty write nothing — no version, no after-write run.
     */
    #[Test]
    public function an_unchanged_or_still_empty_field_writes_nothing(): void
    {
        $satz  = $this->data->create($this->part->id);
        $menge = $this->editor->addField($this->part->id, $this->text->id, 'menge');
        $this->data->put($satz->id, $this->description->id, TypedValue::ofText('a'));
        $vorher = $this->data->stampOf([$satz->id])->versions[$satz->id];
        $rufe   = [];
        $this->data->afterWrite(static function (array $saetze) use (&$rufe): void {
            $rufe[] = $saetze;
        });

        $this->data->put($satz->id, $this->description->id, TypedValue::ofText('a'));
        $this->data->clear($satz->id, $menge->id);
        $this->data->afterWrite(null);

        self::assertSame([], $rufe);
        self::assertSame($vorher, $this->data->stampOf([$satz->id])->versions[$satz->id]);
        self::assertSame('a', $this->data->valuesOf($satz->id)[0]->value->text);
    }

    /** D-1391: a settings change rewrites the derived fields of the records it names, once for all, each record once. */
    #[Test]
    public function rewriting_derived_fields_runs_the_hook_once_for_all(): void
    {
        $a = $this->data->create($this->part->id);
        $b = $this->data->create($this->part->id);
        $rufe = [];
        $this->data->afterWrite(static function (array $saetze) use (&$rufe): void {
            $rufe[] = $saetze;
        });

        $this->data->rewriteDerivedOf([$a->id, $b->id, $a->id, 0]);
        $this->data->rewriteDerivedOf([]);
        $this->data->afterWrite(null);

        self::assertSame([[$a->id, $b->id]], $rufe);
    }

    #[Test]
    public function a_record_does_not_move_into_another_branch(): void
    {
        $fremd  = $this->editor->createNode('Fremd', $this->branchRoot['compositions']->id);
        $record = $this->data->create($this->part->id);

        $this->expectException(NotYetStorable::class);

        $this->data->moveRecord($record->id, $fremd->id, true);
    }

    // ------------------------------------------------- Verweislisten als Tabelle (D-937, nach D-758 und D-498)

    /** ⚠️ *«Add row» an einer Verweisliste: ein eigener Satz am Ziel, in der Art des Besitzers, und ein Verweis darauf — ein Akt.* */
    #[Test]
    public function a_new_row_in_a_list_of_references_is_a_record_of_its_own_that_the_holder_points_at(): void
    {
        $kaeufe     = $this->editor->createNode('Käufe', $this->branchRoot['model']->id);
        $this->editor->addField($kaeufe->id, $this->text->id, 'Artikel');
        $positionen = $this->editor->addField($this->part->id, $kaeufe->id, 'Positionen', \Taxmod\Core\Model\RelationKind::Aggregation);
        $satz       = $this->data->create($this->part->id, RecordType::Example);

        $this->buch->entries = [];
        $neu = $this->data->createReferencedRecord($satz->id, $positionen->id);

        self::assertSame($kaeufe->id, $neu->nodeId, 'ein Satz des Ziels');
        self::assertSame(RecordType::Example, $neu->recordType, 'in der Art des Besitzers (INFERRED)');
        self::assertSame([$neu->id], array_values(array_map(
            static fn (RelationRecord $z): ?int => $z->value->reference,
            array_filter($this->records->valuesOf($satz->id), static fn (RelationRecord $z): bool => $z->relationId === $positionen->id)
        )));
        self::assertCount(1, array_unique(array_map(static fn (array $z): int => $z[5], $this->buch->entries)), 'eine Änderungsgruppe');
    }

    /** ⚠️ *Aus der Liste nehmen heisst: nur der Verweis geht. Eine Aggregation besitzt nicht (D-498).* */
    #[Test]
    public function unlinking_removes_only_the_reference_and_keeps_the_record(): void
    {
        $kaeufe     = $this->editor->createNode('Käufe', $this->branchRoot['model']->id);
        $this->editor->addField($kaeufe->id, $this->text->id, 'Artikel');
        $positionen = $this->editor->addField($this->part->id, $kaeufe->id, 'Positionen', \Taxmod\Core\Model\RelationKind::Aggregation);
        $satz       = $this->data->create($this->part->id);
        $erster     = $this->data->createReferencedRecord($satz->id, $positionen->id);
        $zweiter    = $this->data->createReferencedRecord($satz->id, $positionen->id);

        $this->data->unlinkReferencedRecord($satz->id, $positionen->id, $erster->id);

        $verweise = array_values(array_map(
            static fn (RelationRecord $z): ?int => $z->value->reference,
            array_filter($this->records->valuesOf($satz->id), static fn (RelationRecord $z): bool => $z->relationId === $positionen->id)
        ));

        self::assertSame([$zweiter->id], $verweise, 'genau dieser Verweis ist fort');
        self::assertNotNull($this->data->find($erster->id), 'der Satz selbst bleibt');
    }

    /** ⚠️ *Eine Komposition hat Teile, keine Verweise — ihr «Add row» bleibt {@see DataEntry::createPart()}.* */
    #[Test]
    public function a_composition_gets_no_referenced_record(): void
    {
        $stueck = $this->editor->createNode('Stueck', $this->branchRoot['compositions']->id);
        $this->editor->addField($stueck->id, $this->text->id, 'name');
        $kante  = $this->editor->addField($this->part->id, $stueck->id, 'stueck');
        $satz   = $this->data->create($this->part->id);

        $this->expectException(NotYetStorable::class);

        $this->data->createReferencedRecord($satz->id, $kante->id);
    }
    /**
     * Ein Kopf mit zwei Positionen, die erste mit einem eigenen Teil — Komposition unter `Model` ([D-938](../../docs/NewConcept/90-decision-log.md)).
     *
     * @return array{kopf: int, erste: int, zweite: int, unterteil: int, positionen: Relation, betrag: Relation, pos: Node}
     */
    private function kopfMitPositionen(): array
    {
        $pos     = $this->editor->createNode('Pos', $this->branchRoot['model']->id);
        $preis   = $this->editor->createNode('Preis', $this->branchRoot['model']->id);
        $this->editor->addField($preis->id, $this->text->id, 'betrag');
        $betrag  = $this->editor->addField($pos->id, $preis->id, 'preis', \Taxmod\Core\Model\RelationKind::Composition);
        $positionen = $this->editor->addField($this->part->id, $pos->id, 'Positionen', \Taxmod\Core\Model\RelationKind::Composition);
        $this->editor->setMultiplicity($this->part->id, $positionen->id, \Taxmod\Core\Model\Multiplicity::from('0..*'));

        $kopf      = $this->data->create($this->part->id);
        $erste     = $this->data->createPart($kopf->id, $positionen->id);
        $zweite    = $this->data->createPart($kopf->id, $positionen->id);
        $unterteil = $this->data->createPart($erste->id, $betrag->id);

        return ['kopf' => $kopf->id, 'erste' => $erste->id, 'zweite' => $zweite->id, 'unterteil' => $unterteil->id, 'positionen' => $positionen, 'betrag' => $betrag, 'pos' => $pos];
    }

    /**
     * ⚠️ *[D-535](../../docs/NewConcept/90-decision-log.md) «Löschen nimmt Werte und eigene Teile mit», [D-1097](../../docs/NewConcept/90-decision-log.md)
     * «wird der kopf gelöscht stirbt auch dei postion» — auch der Teil eines Teils, und alles in einem Akt.*
     */
    #[Test]
    public function deleting_a_head_takes_its_parts_and_their_parts_in_one_act(): void
    {
        $f = $this->kopfMitPositionen();
        $vorher = count($this->buch->entries);
        // *Auch die Pflichtteile, die beim Anlegen einer Position von selbst entstehen (Preis ist `1..1`).*
        $alle = [];

        foreach ($this->records->ofNodes([$this->part->id, $f['pos']->id, $f['betrag']->toNodeId]) as $saetze) {
            foreach ($saetze as $satz) {
                $alle[] = $satz->id;
            }
        }

        $this->data->removeRecord($f['kopf']);

        foreach (['kopf', 'erste', 'zweite', 'unterteil'] as $wer) {
            self::assertNull($this->records->find($f[$wer]), "{$wer} ist fort");
            self::assertSame([], $this->records->valuesOf($f[$wer]), "{$wer} hat keine Wertzeilen mehr");
        }

        $neu     = array_slice($this->buch->entries, $vorher);
        $entfernt = array_map(static fn (array $e): int => $e[0], array_filter($neu, static fn (array $e): bool => $e[2] === 'record removed'));
        sort($entfernt);
        $erwartet = $alle;
        sort($erwartet);

        self::assertGreaterThanOrEqual(4, count($erwartet));

        self::assertSame($erwartet, $entfernt, 'jeder Satz mit seiner Journalzeile');
        self::assertCount(1, array_unique(array_map(static fn (array $e): int => $e[5], $neu)), 'eine Änderungsgruppe');
        self::assertNotContains(null, array_map(static fn (array $e): ?int => $e[6], $neu), 'jede Zeile mit Version, also zurückholbar');
    }

    /** ⚠️ *[D-1099](../../docs/NewConcept/90-decision-log.md), sein Wort «f3 verweigern»: ein fremder Verweis auf eine Position hält den Kopf — und die Meldung nennt ihn.* */
    #[Test]
    public function a_head_whose_part_is_referenced_from_outside_is_not_deleted(): void
    {
        $f        = $this->kopfMitPositionen();
        $bestand  = $this->editor->createNode('Bestand', $this->branchRoot['model']->id);
        $kauf     = $this->editor->addField($bestand->id, $f['pos']->id, 'Kauf', \Taxmod\Core\Model\RelationKind::Aggregation);
        $posten   = $this->data->create($bestand->id);
        $this->data->put($posten->id, $kauf->id, TypedValue::ofRecordReference($f['zweite']));
        $vorher   = count($this->buch->entries);

        try {
            $this->data->removeRecord($f['kopf']);
            self::fail('das Löschen hätte verweigert werden müssen');
        } catch (NotYetStorable $e) {
            self::assertStringContainsString(sprintf('part #%d', $f['zweite']), $e->getMessage());
            self::assertStringContainsString(sprintf('record #%d', $posten->id), $e->getMessage());
            self::assertStringContainsString('Kauf', $e->getMessage());
        }

        foreach (['kopf', 'erste', 'zweite', 'unterteil'] as $wer) {
            self::assertNotNull($this->records->find($f[$wer]), "{$wer} steht noch");
        }

        self::assertCount($vorher, $this->buch->entries, 'nichts geschrieben');
    }

    /** ⚠️ *Verweise innerhalb des Kopfes hindern nicht (D-1099, seine Form INFERRED dort): Position zwei zeigt auf Position eins.* */
    #[Test]
    public function references_between_the_parts_of_one_head_do_not_hold_it(): void
    {
        $f     = $this->kopfMitPositionen();
        $storno = $this->editor->addField($f['pos']->id, $f['pos']->id, 'Storno von', \Taxmod\Core\Model\RelationKind::Aggregation);
        $this->data->put($f['zweite'], $storno->id, TypedValue::ofRecordReference($f['erste']));

        $this->data->removeRecord($f['kopf']);

        self::assertNull($this->records->find($f['erste']));
        self::assertNull($this->records->find($f['zweite']));
    }

    /** ⚠️ *[D-1110](../../docs/NewConcept/90-decision-log.md), sein Wort «1-4»: auch die einzelne Position, auf die ein fremder Satz zeigt, bleibt — die Meldung wie bei D-1099.* */
    #[Test]
    public function a_part_referenced_from_outside_is_not_deleted_on_its_own(): void
    {
        $f       = $this->kopfMitPositionen();
        $bestand = $this->editor->createNode('Bestand', $this->branchRoot['model']->id);
        $kauf    = $this->editor->addField($bestand->id, $f['pos']->id, 'Kauf', \Taxmod\Core\Model\RelationKind::Aggregation);
        $posten  = $this->data->create($bestand->id);
        $this->data->put($posten->id, $kauf->id, TypedValue::ofRecordReference($f['zweite']));
        $vorher  = count($this->buch->entries);

        try {
            $this->data->removeRecord($f['zweite']);
            self::fail('das Löschen hätte verweigert werden müssen');
        } catch (NotYetStorable $e) {
            self::assertStringContainsString(sprintf('Record %d cannot be deleted: its parts are still referenced', $f['zweite']), $e->getMessage());
            self::assertStringContainsString(sprintf('part #%d ← record #%d («Kauf»)', $f['zweite'], $posten->id), $e->getMessage());
        }

        self::assertNotNull($this->records->find($f['zweite']), 'die Position steht noch');
        self::assertCount($vorher, $this->buch->entries, 'nichts geschrieben');
    }

    /** ⚠️ *D-1110 auch eine Ebene tiefer: der Teil eines Teils, auf den ein fremder Satz zeigt, bleibt.* */
    #[Test]
    public function a_part_of_a_part_referenced_from_outside_is_not_deleted_on_its_own(): void
    {
        $f       = $this->kopfMitPositionen();
        $fremder = $this->editor->createNode('Fremder', $this->branchRoot['model']->id);
        $zeigt   = $this->editor->addField($fremder->id, $f['betrag']->toNodeId, 'Preisblick', \Taxmod\Core\Model\RelationKind::Aggregation);
        $satz    = $this->data->create($fremder->id);
        $this->data->put($satz->id, $zeigt->id, TypedValue::ofRecordReference($f['unterteil']));

        $this->expectException(NotYetStorable::class);

        $this->data->removeRecord($f['unterteil']);
    }

    /** ⚠️ *D-1110, seine Form (INFERRED dort): ein Verweis vom eigenen Kopf oder von einer Geschwister-Position hindert nicht.* */
    #[Test]
    public function references_from_its_own_head_or_a_sibling_part_do_not_hold_a_part(): void
    {
        $f      = $this->kopfMitPositionen();
        $storno = $this->editor->addField($f['pos']->id, $f['pos']->id, 'Storno von', \Taxmod\Core\Model\RelationKind::Aggregation);
        $haupt  = $this->editor->addField($this->part->id, $f['pos']->id, 'Hauptposition', \Taxmod\Core\Model\RelationKind::Aggregation);
        $this->data->put($f['zweite'], $storno->id, TypedValue::ofRecordReference($f['erste']));
        $this->data->put($f['kopf'], $haupt->id, TypedValue::ofRecordReference($f['erste']));

        $this->data->removeRecord($f['erste']);

        self::assertNull($this->records->find($f['erste']));
        self::assertNull($this->records->find($f['unterteil']), 'sein eigener Teil geht mit');
        self::assertNotNull($this->records->find($f['kopf']));
        self::assertNotNull($this->records->find($f['zweite']));
    }

    /** ⚠️ *Ein Satz, der kein Teil ist, wird weiterhin gelöscht, auch wenn auf ihn verwiesen wird (D-1110 gilt für Teile, D-604).* */
    #[Test]
    public function a_referenced_record_that_is_no_part_is_still_deleted(): void
    {
        $f       = $this->kopfMitPositionen();
        $bestand = $this->editor->createNode('Bestand', $this->branchRoot['model']->id);
        $blick   = $this->editor->addField($bestand->id, $this->part->id, 'Kopfblick', \Taxmod\Core\Model\RelationKind::Aggregation);
        $posten  = $this->data->create($bestand->id);
        $this->data->put($posten->id, $blick->id, TypedValue::ofRecordReference($f['kopf']));

        $this->data->removeRecord($f['kopf']);

        self::assertNull($this->records->find($f['kopf']));
    }

    /** ⚠️ *Eine Aggregation besitzt nicht: was nur verwiesen wird, überlebt das Löschen ([D-1097](../../docs/NewConcept/90-decision-log.md), Umkehrung).* */
    #[Test]
    public function a_referenced_record_survives_its_referrer(): void
    {
        $kaeufe = $this->editor->createNode('Kaeufe', $this->branchRoot['model']->id);
        $liste  = $this->editor->addField($this->part->id, $kaeufe->id, 'Liste', \Taxmod\Core\Model\RelationKind::Aggregation);
        $satz   = $this->data->create($this->part->id);
        $kauf   = $this->data->createReferencedRecord($satz->id, $liste->id);

        $this->data->removeRecord($satz->id);

        self::assertNotNull($this->records->find($kauf->id));
    }

    /**
     * ⚠️ *[D-1098](../../docs/NewConcept/90-decision-log.md), sein Wort «f2 wecheln erlauben»: der Teil wird umgehängt, nicht neu angelegt — seine
     * Id und seine Werte bleiben, er steht hinten in der Liste des neuen Kopfes, und ein Akt.*
     */
    #[Test]
    public function a_part_changes_its_head_and_keeps_its_id(): void
    {
        $f      = $this->kopfMitPositionen();
        $andere = $this->data->create($this->part->id);
        $schon  = $this->data->createPart($andere->id, $f['positionen']->id);
        $vorher = count($this->buch->entries);

        $this->data->movePart($f['erste'], $andere->id, $f['positionen']->id);

        $liste = static fn (array $zeilen, int $kante): array => array_values(array_map(
            static fn (RelationRecord $z): ?int => $z->value->reference,
            array_filter($zeilen, static fn (RelationRecord $z): bool => $z->relationId === $kante)
        ));

        self::assertSame([$f['zweite']], $liste($this->records->valuesOf($f['kopf']), $f['positionen']->id), 'beim alten Kopf fort');
        self::assertSame([$schon->id, $f['erste']], $liste($this->records->valuesOf($andere->id), $f['positionen']->id), 'beim neuen hinten');
        self::assertSame($andere->id, $this->records->holdersOf([$f['erste']])[$f['erste']]->recordId);
        self::assertNotNull($this->records->find($f['unterteil']), 'sein eigener Teil geht mit ihm');
        self::assertCount(1, array_unique(array_map(static fn (array $e): int => $e[5], array_slice($this->buch->entries, $vorher))), 'ein Akt');
    }

    #[Test]
    public function a_part_moves_only_within_its_own_field(): void
    {
        $f      = $this->kopfMitPositionen();
        $andere = $this->data->create($this->part->id);

        $this->expectException(NotYetStorable::class);
        $this->expectExceptionMessage('is not a part held through «Positionen»');

        // *Der Unterteil hängt an «preis», nicht an «Positionen».*
        $this->data->movePart($f['unterteil'], $andere->id, $f['positionen']->id);
    }

    #[Test]
    public function a_field_with_one_value_takes_no_second_part(): void
    {
        $f      = $this->kopfMitPositionen();
        $andere = $this->data->create($f['pos']->id);

        if ($this->records->valuesOf($andere->id) === []) {
            $this->data->createPart($andere->id, $f['betrag']->id);
        }

        $this->expectException(NotYetStorable::class);
        $this->expectExceptionMessage('takes one part and already holds it');

        $this->data->movePart($f['unterteil'], $andere->id, $f['betrag']->id);
    }

    /** D-1404: the parts of a field stored in a new order; ids, holders and own parts stay, one act; a wrong list is refused. */
    #[Test]
    public function parts_are_stored_in_a_new_order(): void
    {
        $f      = $this->kopfMitPositionen();
        $dritte = $this->data->createPart($f['kopf'], $f['positionen']->id);
        $vorher = count($this->buch->entries);

        $this->data->reorderValues($f['kopf'], $f['positionen']->id, [$dritte->id, $f['erste'], $f['zweite']]);

        $liste = array_values(array_map(
            static fn (RelationRecord $z): ?int => $z->value->reference,
            array_filter($this->records->valuesOf($f['kopf']), static fn (RelationRecord $z): bool => $z->relationId === $f['positionen']->id)
        ));

        self::assertSame([$dritte->id, $f['erste'], $f['zweite']], $liste);
        self::assertSame($f['kopf'], $this->records->holdersOf([$f['erste']])[$f['erste']]->recordId);
        self::assertNotNull($this->records->find($f['unterteil']), 'its own part stays');
        self::assertCount(1, array_unique(array_map(static fn (array $e): int => $e[5], array_slice($this->buch->entries, $vorher))), 'one act');

        $this->expectException(NotYetStorable::class);
        $this->data->reorderValues($f['kopf'], $f['positionen']->id, [$f['erste'], $f['zweite']]);
    }
}
