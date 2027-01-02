<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;
use Taxmod\Core\Renderer\Level;
use Taxmod\Core\Renderer\SummaryRenderer;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Model\IdentitySpace;
use Taxmod\Core\Model\Label;
use Taxmod\Core\Model\SeededRole;
use Taxmod\Core\Model\Node;
use Taxmod\Core\Model\NodeRecord;
use Taxmod\Core\Model\RecordType;
use Taxmod\Core\Model\RelationRecord;
use Taxmod\Core\Model\Relation;
use Taxmod\Core\Model\RelationKind;
use Taxmod\Core\Model\SettingKey;
use Taxmod\Core\Model\SimpleType;
use Taxmod\Core\Model\TypedValue;
use Taxmod\Core\Renderer\ChoiceRenderer;
use Taxmod\Core\Renderer\CompactRenderer;
use Taxmod\Core\Renderer\Control;
use Taxmod\Core\Renderer\RenderContext;
use Taxmod\Core\Renderer\Surroundings;
use Taxmod\Core\Renderer\FieldRenderer;
use Taxmod\Core\Renderer\Submission;
use Taxmod\Core\Renderer\FormRenderer;
use Taxmod\Core\Renderer\ComplexRenderer;
use Taxmod\Core\Renderer\PageSlot;
use Taxmod\Core\Renderer\PlainRenderer;
use Taxmod\Core\Renderer\Section;
use Taxmod\Core\Renderer\Purpose;
use Taxmod\Core\Renderer\TableRenderer;
use Taxmod\Core\Renderer\ReferenceRenderer;
use Taxmod\Core\Converter\CapacitorCodeConverter;
use Taxmod\Core\Converter\ShippedConverters;
use Taxmod\Core\Renderer\ShippedRenderers;
use Taxmod\Core\Renderer\SpinnerRenderer;
use Taxmod\Core\Renderer\TreeNodeRenderer;
use Taxmod\Core\Renderer\CheckboxRenderer;
use Taxmod\Core\Renderer\ToggleRenderer;
use Taxmod\Core\Service\Labels;
use Taxmod\Core\Service\ModelEditor;
use Taxmod\Core\Service\Rendering;
use Taxmod\Core\Exception\SettingDoesNotApply;
use Taxmod\Core\Service\SettingsEditor;
use Taxmod\Core\Service\SettingsResolver;
use Taxmod\Core\Model\Type\SpecialisedTypes;
use Taxmod\Core\Model\Type\UserRefType;
use Taxmod\Core\Renderer\UserRefRenderer;
use Taxmod\Core\Service\DataEntry;
use Taxmod\Tests\Core\Fake\CountingIdentities;
use Taxmod\Tests\Core\Fake\FixedClock;
use Taxmod\Tests\Core\Fake\FixedUsers;
use Taxmod\Tests\Core\Fake\FixedFramework;
use Taxmod\Tests\Core\Fake\InMemoryLabels;
use Taxmod\Tests\Core\Fake\InMemoryNodes;
use Taxmod\Tests\Core\Fake\InMemorySettings;
use Taxmod\Tests\Core\Fake\InMemoryRelations;
use Taxmod\Tests\Core\Fake\InMemoryRecords;
use Taxmod\Tests\Core\Fake\RecordedChanges;
use Taxmod\Tests\Core\Fake\RememberedTypeNodes;

/**
 * The descent: attribute → target → simple type → renderer → markup.
 *
 * @see docs/NewConcept/30-renderer.md
 */
final class RenderingTest extends TestCase
{
    private const INSTALLATION = 999000;

    private InMemoryNodes $nodes;
    private InMemoryRelations $relations;
    private InMemoryRecords $records;
    private CountingIdentities $zaehler;
    private FixedFramework $framework;

    /** Die Wurzel — hier werden die Einstellungen erklärt, die für alles gelten. */
    private Node $wurzel;
    private ModelEditor $editor;
    private Rendering $rendering;
    private RememberedTypeNodes $typeNodes;
    private InMemoryLabels $labelStore;
    private InMemorySettings $settings;
    private SettingsResolver $resolver;
    /** @var array<string,Node> */
    private array $branchRoot = [];

    /**
     * ⚠️ **Distinct ids per role, because the double used to answer `0` for every one of them** —
     * so `form` and `symbol` were the same role and a test of *which* label was drawn could not
     * fail. That is a test double hiding the thing under test.
     *
     * @var array<string,int>
     */
    private const ROLE_IDS = ['form' => 901, 'table' => 902, 'select' => 903, 'symbol' => 904, 'help' => 905];

    protected function setUp(): void
    {
        $this->relations  = new InMemoryRelations();
        $this->nodes  = new InMemoryNodes($this->relations);
        $this->records = new InMemoryRecords();
        $identities    = new CountingIdentities();
        $this->zaehler = $identities;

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
        $this->wurzel = $root;
        $trash = $make('Trash', $root);

        $this->branchRoot['model']        = $make('Model', $root);
        $this->branchRoot['compositions'] = $make('Compositions', $root);

        $primitives = $make('Primitives', $root);

        $this->branchRoot['data-types'] = $make('Data Types', $primitives);
        $this->branchRoot['constants']  = $make('Constants', $primitives);

        $framework = new FixedFramework($root, $trash, $this->branchRoot, self::INSTALLATION, self::ROLE_IDS);

        $this->labelStore = new InMemoryLabels();
        $this->settings   = new InMemorySettings();

        $this->editor    = new ModelEditor($this->nodes, $this->relations, $framework, new RecordedChanges());
        $this->typeNodes = new RememberedTypeNodes();
        $this->framework = $framework;
        $this->neuZeichnen();
    }

    /**
     * Den Zeichner mit einem frischen {@see ModelValues} bauen.
     *
     * ⚠️ **Frisch, und das ist kein Ritual:** *{@see ModelValues} merkt sich die Saetze eines
     * Knotens beim ersten Lesen ({@see ModelValues::saetzeVon()}). Ein Test, der erst zeichnet,
     * dann eine Angabe setzt und wieder zeichnet, saehe sonst den alten Stand — **und das ist
     * genau die Form, in der die Tests hier geschrieben sind.***
     */
    private function neuZeichnen(): void
    {
        $this->rendering = new Rendering(
            $this->nodes,
            $this->framework,
            ShippedRenderers::registry(),
            $this->typeNodes,
            new Labels($this->labelStore, 'en_US'),
            ShippedConverters::registry(),
            resolver: $this->resolver = new SettingsResolver($this->settings, $this->nodes, ShippedRenderers::registry(), ShippedConverters::registry(), \Taxmod\Core\Addon\ShippedAddons::registry(), relations: $this->relations),
            relations: $this->relations,
            records: $this->records,
            addons: \Taxmod\Core\Addon\ShippedAddons::registry()
        );
    }

    /**
     * Eine Einstellung setzen — seit Schritt 7 des Bauplans (2026-09-11) über den Vertrag in
     * `settings_value` ([D-712](../../docs/NewConcept/90-decision-log.md)), nicht mehr über eine
     * Einstellungskante mit Satz. An einer Kante: die Zeile am Zielknoten, die die Kante nennt.
     */
    private function einstellung(Node|Relation $wer, string $key, TypedValue $wert): void
    {
        $node = $wer instanceof Node ? $wer : $this->nodes->byId($wer->toNodeId);
        (new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry()))
            ->put($node, $key, (string) $wert->rawValue(), $wer instanceof Relation ? $wer : null);
        $this->neuZeichnen();
    }

    /** Was ein Knoten einstellen kann, erklärt seine Klasse — hier gibt es nichts mehr zu erklären. */
    private function erklaert(Node $wer, string $key): void
    {
        $this->neuZeichnen();
    }
    private function type(string $name, ?Node $under = null): Node
    {
        $type = SimpleType::fromNodeName($name);

        // ⚠️ *Ein Typknoten ist seine eigene Klasse ([D-719], K3) — wie im Bestand, wo sie als
        // `implemented_by` schon dasteht. Ohne sie wäre ein `bool` hier eine Kategorie und dürfte
        // jede Multiplizität ([D-713]).*
        $node = $this->editor->createNode(
            $name,
            ($under ?? $this->branchRoot['data-types'])->id,
            $type === null ? null : \Taxmod\Core\Model\Type\SpecialisedTypes::for($type)::class
        );

        if ($type !== null && $under === null) {
            $this->typeNodes->remember($type, $node->id);
        }

        return $node;
    }

    /** A node in `Data Types` that merely **bears** a type's name — nobody seeded it. */
    private function lookalike(string $name, ?Node $under = null): Node
    {
        return $this->editor->createNode($name, ($under ?? $this->branchRoot['data-types'])->id);
    }

    private function thing(string $name): Node
    {
        return $this->editor->createNode($name, $this->branchRoot['model']->id);
    }

    // --------------------------------------------------------- finding the type

    #[Test]
    public function an_attribute_is_drawn_by_the_default_of_the_type_it_points_at(): void
    {
        $part = $this->thing('Part');
        $relation = $this->editor->addField($part->id, $this->type('bool')->id, 'in stock');

        $fields = $this->rendering->fieldsFor([$relation], [], Purpose::Edit, 'v');

        self::assertCount(1, $fields);
        self::assertSame(SimpleType::Bool, $fields[0]->type);
        // ⚠️ The **toggle** — *bools always with a slider.* The checkbox stays offered beside it.
        self::assertSame(ToggleRenderer::NAME, $fields[0]->rendererName);
        self::assertFalse($fields[0]->hasNoRenderer());
    }

    #[Test]
    public function the_media_files_of_the_fields_are_asked_in_one_call(): void
    {
        // Grundlast 29.12. (Prüftor): one call for the pictures of a record, not one read per picture.
        $calls = [];
        $bibliothek = new class ($calls) implements \Taxmod\Core\Port\MediaLibrary {
            /** @param list<list<int>> $calls */
            public function __construct(public array &$calls)
            {
            }

            public function filesFor(array $ids): array
            {
                $this->calls[] = array_values($ids);

                return [];
            }

            public function document(string $key): ?\Taxmod\Core\Port\MediaFile
            {
                return null;
            }

            public function postStateOf(string $address): string
            {
                return '';
            }
        };
        $rendering = new Rendering(
            $this->nodes,
            $this->framework,
            ShippedRenderers::registry(),
            $this->typeNodes,
            new Labels($this->labelStore, 'en_US'),
            ShippedConverters::registry(),
            resolver: $this->resolver,
            relations: $this->relations,
            records: $this->records,
            addons: \Taxmod\Core\Addon\ShippedAddons::registry(),
            media: $bibliothek,
        );
        $part  = $this->thing('Part');
        $front = $this->editor->addField($part->id, $this->type('text')->id, 'front');
        $back  = $this->editor->addField($part->id, $this->type('text')->id, 'back');

        $rendering->fieldsFor([$front, $back], [$front->id => TypedValue::ofText('media:11'), $back->id => TypedValue::ofText('media:12')], Purpose::Display, 'v');

        self::assertSame([11, 12], $calls[0] ?? null);
    }

    #[Test]
    public function the_pictures_of_a_list_field_are_asked_in_one_call(): void
    {
        // Grundlast 30.12. (Earth, material 46750 with 13 pictures): asked one by one, the library passed its SINGLE_READS and read
        // every media id of the model. The list asks its pictures together, before it draws them.
        $calls = [];
        $bibliothek = new class ($calls) implements \Taxmod\Core\Port\MediaLibrary {
            /** @param list<list<int>> $calls */
            public function __construct(public array &$calls)
            {
            }

            public function filesFor(array $ids): array
            {
                $this->calls[] = array_values(array_map('intval', $ids));

                return [];
            }

            public function document(string $key): ?\Taxmod\Core\Port\MediaFile
            {
                return null;
            }

            public function postStateOf(string $address): string
            {
                return '';
            }
        };
        $rendering = new Rendering(
            $this->nodes,
            $this->framework,
            ShippedRenderers::registry(),
            $this->typeNodes,
            new Labels($this->labelStore, 'en_US'),
            ShippedConverters::registry(),
            resolver: $this->resolver,
            relations: $this->relations,
            records: $this->records,
            addons: \Taxmod\Core\Addon\ShippedAddons::registry(),
            media: $bibliothek,
        );
        $part    = $this->thing('Part');
        $bilder  = $this->editor->addField($part->id, $this->type('media')->id, 'pictures');
        $this->editor->setMultiplicity($part->id, $bilder->id, \Taxmod\Core\Model\Multiplicity::ZeroToMany);
        $bilder  = $this->relations->byId($bilder->id) ?? $bilder;
        $satz    = $this->records->add(new NodeRecord(0, $part->id, 1, '2026-12-30 12:00:00', RecordType::User));

        foreach ([31, 32, 33] as $position => $id) {
            $this->records->putValue(RelationRecord::direct($satz, $bilder->id, TypedValue::ofText('media:' . $id), '', $position));
        }

        $rendering->fieldsFor([$bilder], [], Purpose::Display, 'v', recordId: $satz);

        // The first question holds them all; the single ones after it are answered from the library's memory.
        self::assertSame([31, 32, 33], $calls[0] ?? null, 'calls: ' . json_encode($calls));
    }

    #[Test]
    public function a_subtype_of_a_type_is_still_that_type(): void
    {
        // ⚠️ A node `Description` under `text` has no `SimpleType` of its own name and stores
        // exactly what a text stores. Walking up to the nearest ancestor that **is** one is what
        // stops every authored subtype from arriving as *no renderer*.
        $text        = $this->type('text');
        $description = $this->type('Description', $text);

        $part = $this->thing('Part');
        $relation = $this->editor->addField($part->id, $description->id, 'notes');

        $fields = $this->rendering->fieldsFor([$relation], [], Purpose::Edit, 'v');

        self::assertSame(SimpleType::Text, $fields[0]->type);
        self::assertSame(FieldRenderer::NAME, $fields[0]->rendererName);
    }

    #[Test]
    public function a_node_that_merely_shares_a_words_name_is_not_a_type(): void
    {
        // ⚠️ Reading a type off a name found anywhere would be the special-casing-by-name the
        // code standard forbids — a supplier called `text` under `Model` is somebody's thing.
        $impostor = $this->editor->createNode('text', $this->branchRoot['model']->id);

        $part = $this->thing('Part');
        $relation = $this->editor->addField($part->id, $impostor->id, 'supplier', \Taxmod\Core\Model\RelationKind::Aggregation);

        $fields = $this->rendering->fieldsFor([$relation], [], Purpose::Display, 'v');

        self::assertNull($fields[0]->type);
        // ⚠️ *Kein Typ — und seit D-753 (berichtigt) heisst das an einer Aggregation: die Zusammenfassung des Satzes, kein Auffang.*
        self::assertSame(SummaryRenderer::NAME, $fields[0]->rendererName);
    }

    /**
     * ⚠️ *[D-958](../../docs/NewConcept/90-decision-log.md), F3a: ein Verweis auf «jeden Satz unter Model» lädt kein Angebot — der Wähler
     * sucht beim Rand. Ein Satz irgendwo im Modell darf darum nicht in der Seite stehen.*
     */
    #[Test]
    public function a_reference_onto_model_searches_remotely_and_loads_no_records(): void
    {
        $model    = $this->branchRoot['model'];
        $teil     = $this->thing('Transistor');
        $name     = $this->editor->addField($teil->id, $this->type('Text')->id, 'name');
        $satz     = $this->records->add(new NodeRecord(0, $teil->id, 1, '2026-10-21 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($satz, $name->id, TypedValue::ofText('BC547')));

        $material = $this->thing('Material');
        $ding     = $this->editor->addField($material->id, $model->id, 'Bezug Ding', RelationKind::Aggregation);
        $this->neuZeichnen();

        $leer = $this->rendering->fieldsFor([$ding], [], Purpose::Edit, 'v');
        self::assertStringContainsString('taxmod-record-remote', \Taxmod\WordPress\Draw\Markup::of($leer[0]->result));
        self::assertStringNotContainsString('BC547', \Taxmod\WordPress\Draw\Markup::of($leer[0]->result), 'nichts unter Model wird vorab geladen');

        $gewaehlt = $this->rendering->fieldsFor([$ding], [$ding->id => TypedValue::ofRecordReference($satz)], Purpose::Edit, 'v');
        self::assertStringContainsString('BC547', \Taxmod\WordPress\Draw\Markup::of($gewaehlt[0]->result), 'der gewählte Satz steht mit seinem Wort da');
    }

    /**
     * ⚠️ *[D-1587](../../docs/NewConcept/90-decision-log.md), sein Wort «Alle ja» am 2026-11-26: ab 500 Sätzen unter dem Ziel sucht der Wähler,
     * statt das Angebot zu laden — unter dem Ziel, nicht unter ganz Model. Darunter bleibt das Angebot in der Seite.*
     */
    #[Test]
    public function from_the_threshold_a_choice_searches_under_its_target_instead_of_loading_the_offer(): void
    {
        $teil  = $this->thing('Widerstand');
        $name  = $this->editor->addField($teil->id, $this->type('Text')->id, 'name');
        $erster = 0;

        for ($i = 1; $i < Rendering::SUCHEN_AB; $i++) {
            $satz   = $this->records->add(new NodeRecord(0, $teil->id, 1, '2026-11-26 06:00:00', RecordType::User));
            $erster = $erster === 0 ? $satz : $erster;
        }

        $this->records->putValue(RelationRecord::direct($erster, $name->id, TypedValue::ofText('R4K7QX')));

        $liste = $this->thing('Stückliste');
        $wahl  = $this->editor->addField($liste->id, $teil->id, 'Teil', RelationKind::Aggregation);
        $this->neuZeichnen();

        $darunter = \Taxmod\WordPress\Draw\Markup::of($this->rendering->fieldsFor([$wahl], [], Purpose::Edit, 'v')[0]->result);
        self::assertStringNotContainsString('taxmod-record-remote', $darunter, 'unter der Schwelle wie bisher');
        self::assertStringContainsString('R4K7QX', $darunter, 'das Angebot steht in der Seite');

        $this->records->add(new NodeRecord(0, $teil->id, 1, '2026-11-26 06:00:00', RecordType::User));
        $this->neuZeichnen();

        $ab = \Taxmod\WordPress\Draw\Markup::of($this->rendering->fieldsFor([$wahl], [], Purpose::Edit, 'v')[0]->result);
        self::assertStringContainsString('taxmod-record-remote" data-under="' . $teil->id . '"', $ab, 'ab der Schwelle die Suche, mit dem Ziel als Wurzel');
        self::assertStringNotContainsString('R4K7QX', $ab, 'kein Satz des Angebots wird vorab geladen');

        $gewaehlt = \Taxmod\WordPress\Draw\Markup::of($this->rendering->fieldsFor([$wahl], [$wahl->id => TypedValue::ofRecordReference($erster)], Purpose::Edit, 'v')[0]->result);
        self::assertStringContainsString('R4K7QX', $gewaehlt, 'der gewählte Satz behält sein Wort');
    }

    /** `CD-7`: the link of a chosen record is asked with the record's own node, which the drawing has read for its word — so the edge need not ask per record. */
    #[Test]
    public function the_record_link_is_asked_with_the_records_own_node(): void
    {
        $teil  = $this->thing('Kondensator');
        $unter = $this->editor->createNode('Elko', $teil->id);
        $satz  = $this->records->add(new NodeRecord(0, $unter->id, 1, '2026-11-26 06:00:00', RecordType::User));
        $liste = $this->thing('Platine');
        $wahl  = $this->editor->addField($liste->id, $teil->id, 'Teil', RelationKind::Aggregation);
        $this->neuZeichnen();

        $gefragt = [];
        $zeichner = $this->rendering->withRecordLinks(static function (int $record, int $target, int $own) use (&$gefragt): string {
            $gefragt[] = [$record, $target, $own];

            return 'https://x.test/' . $record;
        });
        $zeichner->fieldsFor([$wahl], [$wahl->id => TypedValue::ofRecordReference($satz)], Purpose::Edit, 'v');

        self::assertNotSame([], $gefragt);
        self::assertSame([[$satz, $teil->id, $unter->id]], array_values(array_unique($gefragt, SORT_REGULAR)));
    }

    /** D-1259: a property a module declares is set at a group, inherited below, overridden further down and dropped again. */
    #[Test]
    public function a_group_property_is_inherited_until_a_node_below_says_otherwise(): void
    {
        $material = $this->thing('Material');
        $bauteile = $this->editor->createNode('Bauteile', $material->id);
        $kabel    = $this->editor->createNode('Kabel', $bauteile->id);
        $lose     = $this->editor->createNode('Lose', $this->branchRoot['model']->id);

        $eigenschaften = new \Taxmod\Core\Model\Setting\NodeProperties(['test_after_inbound' => 'bool', 'default_place' => 'id', 'Bad Key' => 'bool']);
        $editor        = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry(), properties: $eigenschaften);
        $gilt          = fn (string $key): array => $eigenschaften->inherited(
            [$this->nodes->find($material->id), $this->nodes->find($bauteile->id), $this->nodes->find($kabel->id), $this->nodes->find($lose->id)],
            $this->settings->valuesNamed($key),
            $key
        );

        $editor->put($material, 'test_after_inbound', '1');
        $editor->put($kabel, 'test_after_inbound', '0');
        $editor->put($bauteile, 'default_place', '4711');

        self::assertSame([$material->id => true, $bauteile->id => true, $kabel->id => false, $lose->id => null], $gilt('test_after_inbound'));
        self::assertSame([$material->id => null, $bauteile->id => 4711, $kabel->id => 4711, $lose->id => null], $gilt('default_place'));
        self::assertSame([$material->id => true, $kabel->id => false], $eigenschaften->own($this->settings->valuesNamed('test_after_inbound'), 'test_after_inbound'), 'own values, apart from inherited ones');

        $editor->put($kabel, 'test_after_inbound', '');
        self::assertTrue($gilt('test_after_inbound')[$kabel->id], 'empty drops the own value, the group holds again');

        self::assertFalse($eigenschaften->declares('Bad Key'));
        $this->expectException(\Taxmod\Core\Exception\SettingDoesNotApply::class);
        $editor->put($material, 'undeclared_property', '1');
    }

    /** D-1255: a chosen record in a form opens in a new tab to complete it; nothing without a choice. */
    #[Test]
    public function a_chosen_record_in_a_form_opens_in_a_new_tab(): void
    {
        $teil = $this->thing('Hersteller');
        $name = $this->editor->addField($teil->id, $this->type('Text')->id, 'name');
        $satz = $this->records->add(new NodeRecord(0, $teil->id, 1, '2026-11-09 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($satz, $name->id, TypedValue::ofText('Quick Maker')));

        $material = $this->thing('Material');
        $ding     = $this->editor->addField($material->id, $teil->id, 'Hersteller', RelationKind::Aggregation);
        $this->neuZeichnen();

        $offen = $this->rendering->withDialogWords('OK', 'Cancel', open: 'Open')->withRecordLinks(static fn (int $id): string => 'https://x.test/r/' . $id);

        $gewaehlt = \Taxmod\WordPress\Draw\Markup::of($offen->fieldsFor([$ding], [$ding->id => TypedValue::ofRecordReference($satz)], Purpose::Edit, 'v')[0]->result);
        self::assertStringContainsString('href="https://x.test/r/' . $satz . '" target="_blank"', $gewaehlt);

        $leer = \Taxmod\WordPress\Draw\Markup::of($offen->fieldsFor([$ding], [], Purpose::Edit, 'v')[0]->result);
        self::assertStringNotContainsString('taxmod-record-open', $leer);
    }

    /**
     * ⚠️ *[D-1011](../../docs/NewConcept/90-decision-log.md), sein Wort: «Erst Text, dann Baum». Neben der Suche steht ein Knopf für den Baum —
     * aber der Baum selbst steht nicht in der Seite, auch kein Knoten; das Skript holt ihn erst beim Öffnen.*
     */
    #[Test]
    public function a_reference_onto_model_offers_a_tree_button_and_still_loads_nothing(): void
    {
        $model    = $this->branchRoot['model'];
        $teil     = $this->thing('Transistorkiste');
        $material = $this->thing('Material');
        $ding     = $this->editor->addField($material->id, $model->id, 'Bezug Ding', RelationKind::Aggregation);
        $this->neuZeichnen();

        $markup = \Taxmod\WordPress\Draw\Markup::of($this->rendering->withDialogWords('OK', 'Cancel', 'Show the tree')->fieldsFor([$ding], [], Purpose::Edit, 'v')[0]->result);
        self::assertStringContainsString('taxmod-record-browse', $markup);
        self::assertStringNotContainsString($teil->name, $markup, 'kein Knoten des Baums steht vorab in der Seite');

        $ohneWort = \Taxmod\WordPress\Draw\Markup::of($this->rendering->fieldsFor([$ding], [], Purpose::Edit, 'v')[0]->result);
        self::assertStringNotContainsString('taxmod-record-browse', $ohneWort, 'ohne Wort vom Rand kein Knopf');
    }

    /**
     * ⚠️ *Sein Bild am 2026-09-22, BerryBase: unter «Nachfolge» stand «übernommen durch» ohne Auswahl — «fehlt da nicht was».
     * Das Ziel `Organisation` liegt unter `Kontakt`, einem Hauptast ohne Namen; die Frage «hält der Ast Daten» antwortete dort
     * mit nein. Seit [D-890](../../docs/NewConcept/90-decision-log.md) gibt es keinen benannten Ast mehr als Bedingung.*
     */
    #[Test]
    public function an_empty_reference_into_a_node_in_no_branch_offers_its_records(): void
    {
        $kontakt  = $this->editor->createNode('Kontakt', $this->wurzel->id);
        $firma    = $this->editor->createNode('Organisation', $kontakt->id);
        $haendler = $this->editor->createNode('Lieferant', $firma->id);
        $name     = $this->editor->addField($firma->id, $this->type('Text')->id, 'name');
        $satz     = $this->records->add(new NodeRecord(0, $haendler->id, 1, '2026-09-22 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($satz, $name->id, TypedValue::ofText('RS Components')));

        $nachfolge = $this->thing('Nachfolge');
        $durch     = $this->editor->addField($nachfolge->id, $firma->id, 'übernommen durch', RelationKind::Aggregation);
        $this->neuZeichnen();

        $fields = $this->rendering->fieldsFor([$durch], [], Purpose::Edit, 'v');

        self::assertSame(SummaryRenderer::NAME, $fields[0]->rendererName, 'die Satzauswahl, nicht die Anzeige eines Knotenverweises');
        self::assertStringContainsString('RS Components', \Taxmod\WordPress\Draw\Markup::of($fields[0]->result), 'der Satz steht im Angebot');
    }

    /**
     * ⚠️ *Prüftor #568: Knoten und Kanten zählen ihre Ids je für sich. Bekam das Feld «Wahl» dieselbe Id wie sein Ziel «Lager», las der
     * Zeichner den Renderer des Knotens als Wahl der Stelle — das Verweisfeld wurde eine Knotenauswahl ohne Satzdialog.*
     */
    #[Test]
    public function a_reference_whose_id_equals_its_targets_id_still_offers_records(): void
    {
        $lager = $this->thing('Lager');
        $regal = $this->editor->createNode('Regal', $lager->id);
        $name  = $this->editor->addField($lager->id, $this->type('Text')->id, 'Lagername');
        $satz  = $this->records->add(new NodeRecord(0, $regal->id, 1, '2026-12-04 06:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($satz, $name->id, TypedValue::ofText('Fach QX77')));
        $this->einstellung($lager, 'renderer', TypedValue::ofText(\Taxmod\Core\Renderer\ComplexRenderer::NAME));

        $halter = $this->thing('Halter');
        $wahl   = $this->relations->add(Relation::attribute($lager->id, $halter->id, $lager->id, RelationKind::Aggregation, 'Wahl', 0, \Taxmod\Core\Model\Multiplicity::ZeroToOne));
        $this->neuZeichnen();

        $fields = $this->rendering->fieldsFor([$wahl], [], Purpose::Edit, 'v');

        self::assertSame($lager->id, $wahl->id, 'die Ids überschneiden sich wirklich');
        self::assertSame(SummaryRenderer::NAME, $fields[0]->rendererName, 'die Satzauswahl, nicht die Knotenauswahl');
        self::assertStringContainsString('Fach QX77', \Taxmod\WordPress\Draw\Markup::of($fields[0]->result), 'der Satz steht im Angebot');
    }

    // --------------------------------------------- the binding is the id (D-510)

    #[Test]
    public function a_type_node_that_is_renamed_is_still_that_type(): void
    {
        // ⚠️ **This is the fault D-510 was written for, made small.** *A check looked for a node
        // called `int`; it is called `Integer` since D-428, so the check never ran and preserved a
        // contradiction for three days. A name is a beschriftung and may change — and D-022 makes
        // node names deliberately non-unique, so a name could never have been a key.*
        $int  = $this->type('int');
        $part = $this->thing('Part');
        $relation = $this->editor->addField($part->id, $int->id, 'count');

        $this->editor->rename($int->id, 'Ganzzahl');

        $fields = $this->rendering->fieldsFor([$relation], [], Purpose::Edit, 'v');

        self::assertSame(SimpleType::Int, $fields[0]->type);
        self::assertFalse($fields[0]->hasNoRenderer());
    }

    #[Test]
    public function a_subtype_keeps_its_type_when_the_type_above_it_is_renamed(): void
    {
        // ⚠️ *The walk upwards used to compare **ancestor names**; it compares ids now, so a rename
        // one level up no longer silently turns every authored subtype into «no renderer».*
        $text        = $this->type('text');
        $description = $this->type('Description', $text);

        $this->editor->rename($text->id, 'Freitext');

        $part = $this->thing('Part');
        $relation = $this->editor->addField($part->id, $description->id, 'notes');

        $fields = $this->rendering->fieldsFor([$relation], [], Purpose::Edit, 'v');

        self::assertSame(SimpleType::Text, $fields[0]->type);
        self::assertSame(FieldRenderer::NAME, $fields[0]->rendererName);
    }

    #[Test]
    public function a_node_that_merely_bears_a_types_name_inside_data_types_is_not_that_type(): void
    {
        // ⚠️ **The other half of the same decision, and the sharper half.** *The existing test above
        // puts the impostor under `Model`, where the **branch** already refuses it. This one is
        // inside `Data Types` — the branch says yes and only the id says no. Under a name binding
        // this node answered `text`, which is D-022 walking straight through the front door.*
        $seeded   = $this->type('text');
        $impostor = $this->lookalike('text');

        self::assertSame(SimpleType::Text, $this->rendering->typeOfNode($seeded));
        self::assertNull($this->rendering->typeOfNode($impostor));

        $part = $this->thing('Part');
        $relation = $this->editor->addField($part->id, $impostor->id, 'supplier');

        $fields = $this->rendering->fieldsFor([$relation], [], Purpose::Display, 'v');

        self::assertNull($fields[0]->type);
        self::assertTrue($fields[0]->hasNoRenderer());
    }

    // ------------------------------------------------------------- the choosing

    #[Test]
    public function the_use_site_overrides_the_types_default(): void
    {
        // D-032 / R14a: *I give the whole thing a new look by using it.* The chain already does
        // this; nothing separate is walked for the renderer.
        $part = $this->thing('Part');
        $relation = $this->editor->addField($part->id, $this->type('int')->id, 'count');

        $this->einstellung($relation, 'renderer', TypedValue::ofText(SpinnerRenderer::NAME));

        $fields = $this->rendering->fieldsFor([$relation], [], Purpose::Edit, 'v');

        self::assertSame(SpinnerRenderer::NAME, $fields[0]->rendererName);
    }

    #[Test]
    public function a_choice_made_at_the_type_reaches_every_use_of_it(): void
    {
        // ⚠️ **Wieder eine echte Zusage seit [D-602](../../docs/NewConcept/90-decision-log.md).**
        // *Sie hing an der Auflösungskette der `settings`-Tabelle und stand seit deren Streichung
        // ([D-579](../../docs/NewConcept/90-decision-log.md)) als `INF-010` offen — nicht gelöscht
        // und nicht abgeschwächt. Getragen wird sie jetzt von Stufe 2 der Kette über die Datensätze:
        // die Kante sagt nichts, also antwortet der **Zielknoten**.*

        $int  = $this->type('int');
        $part = $this->thing('Part');
        $one  = $this->editor->addField($part->id, $int->id, 'count');
        $two  = $this->editor->addField($part->id, $int->id, 'spare count');

        $this->einstellung($int, 'renderer', TypedValue::ofText(SpinnerRenderer::NAME));

        $fields = $this->rendering->fieldsFor([$one, $two], [], Purpose::Edit, 'v');

        self::assertSame(SpinnerRenderer::NAME, $fields[0]->rendererName);
        self::assertSame(SpinnerRenderer::NAME, $fields[1]->rendererName);
    }

    // --------------------------------------------------------------- the policy

    #[Test]
    public function a_value_never_disappears_but_an_unanswerable_filter_never_appears(): void
    {
        // ⚠️ The two halves of one policy, and they differ deliberately. No typed renderer
        // answers for search yet (D-217's mechanism), so the same attribute is drawn for display
        // and left out entirely for search.
        $part = $this->thing('Part');
        $relation = $this->editor->addField($part->id, $this->type('bool')->id, 'in stock');

        self::assertCount(1, $this->rendering->fieldsFor([$relation], [], Purpose::Display, 'v'));
        self::assertCount(0, $this->rendering->fieldsFor([$relation], [], Purpose::Search, 'v'));
    }

    #[Test]
    public function the_form_field_is_keyed_by_the_relation_and_never_by_position(): void
    {
        // ⚠️ A checkbox does not submit when unticked. Positional names would shift every later
        // value onto the wrong attribute — silently, and only for the rows somebody unticked.
        $part = $this->thing('Part');
        $flag = $this->editor->addField($part->id, $this->type('bool')->id, 'in stock');
        $name = $this->editor->addField($part->id, $this->type('text')->id, 'label');

        $fields = $this->rendering->fieldsFor([$flag, $name], [], Purpose::Edit, 'taxmod_value');

        self::assertStringContainsString('name="taxmod_value[' . $flag->id . ']"', \Taxmod\WordPress\Draw\Markup::of($fields[0]->result));
        self::assertStringContainsString('name="taxmod_value[' . $name->id . ']"', \Taxmod\WordPress\Draw\Markup::of($fields[1]->result));
    }

    #[Test]
    public function what_a_record_holds_is_drawn_and_what_it_does_not_is_left_empty(): void
    {
        $part   = $this->thing('Part');
        $filled = $this->editor->addField($part->id, $this->type('text')->id, 'label');
        $empty  = $this->editor->addField($part->id, $this->type('text')->id, 'notes');

        $fields = $this->rendering->fieldsFor(
            [$filled, $empty],
            [$filled->id => TypedValue::ofText('4k7')],
            Purpose::Display,
            'v'
        );

        self::assertStringContainsString('4k7', \Taxmod\WordPress\Draw\Markup::of($fields[0]->result));
        self::assertStringNotContainsString('4k7', \Taxmod\WordPress\Draw\Markup::of($fields[1]->result));
    }

    #[Test]
    public function the_rendering_says_which_relation_it_used(): void
    {
        // D-021: metadata a caller cannot recover from the markup afterwards.
        $part = $this->thing('Part');
        $relation = $this->editor->addField($part->id, $this->type('text')->id, 'label');

        $fields = $this->rendering->fieldsFor([$relation], [], Purpose::Display, 'v');

        self::assertSame([$relation->id], $fields[0]->result->usedRelations);
    }

    #[Test]
    public function a_hidden_field_is_not_enumerated_at_all(): void
    {
        // ⚠️ **This test asserted the opposite until 2026-08-28, and the reversal is the decision.**
        // *It said «it stays in the list so the caller can tell hidden from not-an-attribute; the markup
        // is what is empty». Under D-450 and D-452 `hide` is an **abort**: the walk stops **before**
        // drawing and **before** looking for children.*
        //
        // ⚠️ *An empty markup meant the renderer had already been asked — and for a composed value its
        // members had already been drawn and thrown away. «Does not look at the children» is the owner's
        // own wording, and a list entry with empty markup does not honour it.*
        $part = $this->thing('Part');
        $relation = $this->editor->addField($part->id, $this->type('text')->id, 'internal');

        self::assertCount(1, $this->rendering->fieldsFor([$relation], [], Purpose::Display, 'v'));

        // The column, not a setting — D-457. Hiding is a property of the placement.
        $this->relations->save($relation->withHide(true), $relation->version);

        $fresh = $this->relations->fieldRelationsOf([$part->id]);

        self::assertSame([], $this->rendering->fieldsFor($fresh, [], Purpose::Display, 'v'));
    }

    #[Test]
    public function what_may_be_chosen_at_a_type_is_the_set_that_can_draw_it(): void
    {
        // ⚠️ The owner: *of course the renderer should be picked — there are only certain ones for
        // the current purpose, and how would the user know the name?* (D-358). So the set is the
        // control, and a name never has to be known.
        $names = array_map(
            static fn ($renderer): string => $renderer->name(),
            $this->rendering->choicesForNode($this->type('int'))
        );

        sort($names);

        // D-1541: the field choice of a rule filter is offered at a number too.
        self::assertSame([FieldRenderer::NAME, 'field-choice', 'slider', SpinnerRenderer::NAME], $names);
    }

    #[Test]
    public function what_is_offered_and_what_is_allowed_are_two_questions(): void
    {
        // ⚠️ The owner drew this line: *you cannot turn a text into a binary number — well, you
        // can, it just makes no sense, unless you have a special use case* (D-360). R14 puts the
        // type declaration behind the **offer**; reading it as a prohibition forecloses the
        // special case for everybody to prevent a mistake nobody has made.
        $text = $this->type('text');

        $offered = array_map(
            static fn ($renderer): string => $renderer->name(),
            $this->rendering->choicesForNode($text)
        );

        self::assertNotContains(CheckboxRenderer::NAME, $offered);

        // Not offered — and not forbidden either.
        self::assertTrue($this->rendering->knowsRenderer(CheckboxRenderer::NAME));

        // What is genuinely broken is a name nothing answers to.
        self::assertFalse($this->rendering->knowsRenderer('a renderer from a plugin that is gone'));
    }

    #[Test]
    public function the_fallback_is_not_something_anybody_can_choose(): void
    {
        // ⚠️ Reaching it means nobody chose and the type has no default (R14b). Naming it would
        // make *no renderer* a decision, which is the one thing it must never look like.
        self::assertFalse($this->rendering->knowsRenderer(PlainRenderer::NAME));
    }

    #[Test]
    public function a_thing_under_model_is_offered_structural_renderers_and_not_typed_ones(): void
    {
        // ⚠️ **This used to assert *nothing at all*.** A supplier has no simple type, so what fits
        // it is a **structural** renderer — and there was none until the form renderer arrived.
        // Offering a spinner for a supplier is still the mistake it was.
        $names = array_map(
            static fn ($renderer): string => $renderer->name(),
            $this->rendering->choicesForNode($this->thing('Supplier'))
        );

        // ⚠️ All three structural renderers, and all three legitimate for a thing: `form` stacks its
        // attributes (D-098), `compact` puts them on one line or in one column (D-471), `node` draws
        // it as a whole page (D-256). A typed one is still refused.
        sort($names);
        // ⚠️ *`table` ist seit [D-542](../../docs/NewConcept/90-decision-log.md) dabei — ein Behälter
        // ohne Typ, wie `form` und `compact`. **Diese Zusage hat den neuen Renderer gemeldet**, und
        // das ist ihre Aufgabe: sie haelt fest, was einem Knoten angeboten wird.*
        //
        // ⚠️ **`page` ist seit [D-670](../../docs/NewConcept/90-decision-log.md) **nicht** mehr dabei**
        // — *sein Wort: «keiner unserer Knoten-Renderer, sondern der der Seite … sollte nicht Teil der
        // Renderer sein, die der Benutzer auswählen kann». Er heisst seitdem `page` statt `node` und
        // wird wie die Baumzelle nur von der Oberfläche gerufen.*
        //
        // ⚠️ **`complex` (zuerst `node`) ist seit [D-758](../../docs/NewConcept/90-decision-log.md) dabei** — *        // Namen, und diesmal meint er, was er sagt: sein Wort «ein echter Knoten-Renderer, der auch in der Auswahl wie
        // form und table auftaucht».*
        self::assertSame(
            [CompactRenderer::NAME, ComplexRenderer::NAME, FormRenderer::NAME, TableRenderer::NAME],
            $names
        );
    }

    #[Test]
    public function an_authored_subtype_may_be_given_what_its_type_may_be_given(): void
    {
        $description = $this->type('Description', $this->type('text'));

        $names = array_map(
            static fn ($renderer): string => $renderer->name(),
            $this->rendering->choicesForNode($description)
        );

        self::assertContains(FieldRenderer::NAME, $names);
        self::assertNotContains(SpinnerRenderer::NAME, $names);
    }

    #[Test]
    public function a_reference_is_drawn_as_the_targets_name_and_not_as_its_id(): void
    {
        // ⚠️ D-105, and the label arrives **in** the context: a renderer fetches nothing (D-159),
        // so the descent resolves every referenced node's name in one query beforehand.
        $gram = $this->editor->createNode('Gramm', $this->branchRoot['constants']->id);
        $part = $this->thing('Part');
        $unit = $this->editor->addField($part->id, $gram->id, 'unit');

        $field = $this->rendering->fieldsFor(
            [$unit],
            [$unit->id => TypedValue::ofReference($gram->id)],
            Purpose::Display,
            ''
        )[0];

        self::assertSame(ReferenceRenderer::NAME, $field->rendererName);
        self::assertStringContainsString('Gramm', \Taxmod\WordPress\Draw\Markup::of($field->result));
        self::assertStringNotContainsString((string) $gram->id, \Taxmod\WordPress\Draw\Markup::of($field->result));
    }

    #[Test]
    public function an_attribute_says_which_label_of_its_target_to_show(): void
    {
        // ⚠️ **This is D-049's promised setting, and `2k7` is the case that needs it.** The owner:
        // *I type `2k7` and it lands in two different fields, the `2.7` and the `k`* (D-220) — where
        // `k` is not stored at all: what a record holds is a **reference to `kilo`** (D-039's
        // value + prefix + unit, one row per member by path, D-134), and `k` is that node's
        // `symbol` label resolved at render time (D-049, D-260).
        //
        // ⚠️ **Two relations at one target, because that is what could not work before.** The role was
        // nailed to `form` in the descent, so a prefix could only ever read `kilo`. Keying the
        // resolved names by **target** would have been the same bug one level up: whichever relation
        // was resolved second would have won for both.
        $kilo = $this->editor->createNode('kilo', $this->branchRoot['constants']->id);

        $this->labelStore->put(new Label(
            $kilo->id,
            IdentitySpace::Node,
            SeededRole::Symbol,
            Label::BASE_NUMBER,
            'en_US',
            'k'
        ));

        $resistor = $this->thing('Widerstandswert');
        $short    = $this->editor->addField($resistor->id, $kilo->id, 'prefix');
        $spelled  = $this->editor->addField($resistor->id, $kilo->id, 'prefix in full');
        // ⚠️ *`label_role` erklärt der Verweis-Renderer, und der Wert ist ein Knoten der Klasse Konstante — die Rolle.*
        $this->editor->createNode('symbol', $this->branchRoot['constants']->id, \Taxmod\Core\Model\NodeClass\Constant::class);
        $this->einstellung($short, 'renderer', TypedValue::ofText(\Taxmod\Core\Renderer\ReferenceRenderer::NAME));

        // The setting rides on the **relation** — the use site, which is what makes the two differ.
        $this->einstellung($short, Rendering::LABEL_ROLE, TypedValue::ofText(SeededRole::Symbol->value));

        $fields = $this->rendering->fieldsFor(
            [$short, $spelled],
            [
                $short->id   => TypedValue::ofReference($kilo->id),
                $spelled->id => TypedValue::ofReference($kilo->id),
            ],
            Purpose::Display,
            ''
        );

        self::assertStringContainsString('k</', \Taxmod\WordPress\Draw\Markup::of($fields[0]->result), 'the symbol role was not used');
        self::assertStringNotContainsString('kilo', \Taxmod\WordPress\Draw\Markup::of($fields[0]->result));

        // The other relation said nothing, so it keeps the ordinary role — same node, other text.
        self::assertStringContainsString('kilo', \Taxmod\WordPress\Draw\Markup::of($fields[1]->result));
    }

    #[Test]
    public function an_unknown_label_role_falls_back_instead_of_breaking_the_form(): void
    {
        // ⚠️ A typo, an import or a data pack can name a role outside the seeded set (D-196).
        // Refusing to draw the whole form over one misspelt setting would be the wrong trade — and
        // it stays visible as wrong, because the text shown is the ordinary one.
        $kilo = $this->editor->createNode('kilo', $this->branchRoot['constants']->id);
        $part = $this->thing('Part');
        $relation = $this->editor->addField($part->id, $kilo->id, 'prefix');

        $this->einstellung($relation, 'renderer', TypedValue::ofText(\Taxmod\Core\Renderer\ReferenceRenderer::NAME));
        // ⚠️ *Seit Schritt 7 des Bauplans (2026-09-11) weist der Schreiber den Namen ab, statt ihn zu speichern
        // ([D-360](../../docs/NewConcept/90-decision-log.md), [D-712](../../docs/NewConcept/90-decision-log.md)): eine Rolle, die es nicht gibt, wird nicht zur Zeile.*
        try {
            $this->einstellung($relation, Rendering::LABEL_ROLE, TypedValue::ofText('symbool'));
            self::fail('der Name hätte abgewiesen werden müssen');
        } catch (SettingDoesNotApply) {
        }

        $field = $this->rendering->fieldsFor(
            [$relation],
            [$relation->id => TypedValue::ofReference($kilo->id)],
            Purpose::Display,
            ''
        )[0];

        self::assertStringContainsString('kilo', \Taxmod\WordPress\Draw\Markup::of($field->result));
    }

    /**
     * ⚠️ **[D-540](../../docs/NewConcept/90-decision-log.md), und die Regel ist seine:** *ein Feld ist
     * eine **Auswahl**, wenn sein Ziel sichtbare, unmarkierte Kinder hat — sonst eine Eingabe. Und der
     * Zweig entscheidet das nicht.*
     */
    #[Test]
    public function a_target_with_children_becomes_a_choice_of_those_children(): void
    {
        $rollen = $this->editor->createNode('Label roles', $this->branchRoot['compositions']->id);
        $this->editor->createNode('form', $rollen->id);
        $this->editor->createNode('table', $rollen->id);

        $part = $this->thing('Part');
        $relation = $this->editor->addField($part->id, $rollen->id, 'label_role');

        $field = $this->rendering->fieldsFor([$relation], [], Purpose::Edit, 'v')[0];

        self::assertSame(ChoiceRenderer::NAME, $field->rendererName);
        self::assertStringContainsString('>form<', \Taxmod\WordPress\Draw\Markup::of($field->result));
        self::assertStringContainsString('>table<', \Taxmod\WordPress\Draw\Markup::of($field->result));
        self::assertStringNotContainsString('taxmod-unsatisfiable', \Taxmod\WordPress\Draw\Markup::of($field->result));
    }

    /**
     * ⚠️ **Der Gegenfall, und er trägt die ganze Reihenfolge.** *Gemessen an den echten Daten: `Boolean`
     * **hat** ein Kind. Fragte der Abstieg zuerst nach Kindern, würde jede Boolean-Einstellung zur
     * Auswahl zwischen einem einzigen Eintrag statt zum Schalter, der sie ist. **Erst der Typ, dann die
     * Kinder** — ohne diesen Test ist das eine Reihenfolge, die niemand festhält.*
     */
    #[Test]
    public function a_target_with_its_own_type_keeps_its_control_even_with_children(): void
    {
        $bool = $this->type('Boolean');
        $this->editor->createNode('read_only', $bool->id);

        $part = $this->thing('Part');
        $relation = $this->editor->addField($part->id, $bool->id, 'with_label');

        $field = $this->rendering->fieldsFor([$relation], [], Purpose::Edit, 'v')[0];

        self::assertNotSame(ChoiceRenderer::NAME, $field->rendererName);
        self::assertSame(SimpleType::Bool, $field->type);
    }

    /**
     * ⚠️ *Eine gesetzte Einstellung ist die Aussage einer Person und schlägt eine Regel — sonst wäre
     * die Renderer-Wahl eine Anzeige ohne Wirkung.*
     */
    #[Test]
    public function a_named_renderer_beats_the_choice_rule(): void
    {
        $rollen = $this->editor->createNode('Label roles', $this->branchRoot['compositions']->id);
        $this->editor->createNode('form', $rollen->id);

        $part = $this->thing('Part');
        $relation = $this->editor->addField($part->id, $rollen->id, 'label_role');

        $this->einstellung($relation, 'renderer', TypedValue::ofText(PlainRenderer::NAME));

        $field = $this->rendering->fieldsFor([$relation], [], Purpose::Edit, 'v')[0];

        self::assertSame(PlainRenderer::NAME, $field->rendererName);
    }

    /**
     * ⚠️ **Diese Zusage hiess «der Wähler fehlt, und die Lücke bleibt sichtbar» — den Wähler gibt es.**
     *
     * *Der Eigentümer: «`ChoiceRenderer` war genau das, was ich mit Select-Renderer meinte, also gibt es
     * ihn schon.» Damit ist [D-244](../../docs/NewConcept/90-decision-log.md)s Lücke geschlossen, und ein
     * Verweis beim Bearbeiten ist das, was er immer war: eine **Auswahl**.*
     *
     * ⚠️ **Die Absicht der Zusage bleibt und ist strenger geworden:** *der gespeicherte Wert muss zu
     * **sehen** sein, und das Bedienelement darf nicht aussehen, als könne man frei hineinschreiben.
     * `Gramm` hat keine Kinder, also gibt es genau **einen** Ausgang — den gespeicherten
     * ([D-360](../../docs/NewConcept/90-decision-log.md)) —, und [R30](../../docs/NewConcept/30-renderer.md#r28r32--the-rule-complete)
     * sagt: vorausgewählt und ausgegraut.*
     */
    #[Test]
    public function a_stored_reference_is_a_greyed_choice_and_never_disappears(): void
    {
        $gram = $this->editor->createNode('Gramm', $this->branchRoot['constants']->id);
        $part = $this->thing('Part');
        $unit = $this->editor->addField($part->id, $gram->id, 'unit');

        $field = $this->rendering->fieldsFor(
            [$unit],
            [$unit->id => TypedValue::ofReference($gram->id)],
            Purpose::Edit,
            'v'
        )[0];

        self::assertFalse($field->hasNoRenderer());
        self::assertStringContainsString('taxmod-choice', \Taxmod\WordPress\Draw\Markup::of($field->result));

        // ⚠️ **Der Wert ist zu sehen — das ist der Kern der alten Zusage.** *Eine leere gesperrte Auswahl
        // hätte ihn verschwinden lassen, und das nächste Speichern hätte «nichts» geschrieben.*
        self::assertStringContainsString('Gramm', \Taxmod\WordPress\Draw\Markup::of($field->result));

        // ⚠️ *Und sie sieht nicht bedienbar aus: ein Ausgang ist keine Entscheidung (`R30`).*
        self::assertStringContainsString('disabled', \Taxmod\WordPress\Draw\Markup::of($field->result));
    }

    #[Test]
    public function a_reference_to_a_record_says_the_summary_renderer_is_missing_and_not_that_one_is_mis_set(): void
    {
        // Working list row 2: `→ 285` was a **bare record id on screen**, which D-363 forbids. The id
        // is gone, but measuring 2026-08-27 showed the marker then blamed *«the one set for this
        // cannot draw a reference»* — and for a record that is false: nothing is mis-set, the
        // summary renderer (D-106) is not built. A fault naming the wrong cause sends a person to a
        // control with nothing to fix.
        $composed = $this->editor->createNode('Einheitenwert', $this->branchRoot['compositions']->id);
        $part     = $this->thing('Resistor');
        $relation     = $this->editor->addField($part->id, $composed->id, 'resistance');

        $field = $this->rendering->fieldsFor(
            [$relation],
            // A record id, not a node id — which is exactly why no simple type comes back for it.
            [$relation->id => TypedValue::ofReference(999_001)],
            Purpose::Display
        )[0];

        self::assertTrue($field->hasNoRenderer(), 'it is still a marked fault, not a value');
        self::assertStringNotContainsString('999001', \Taxmod\WordPress\Draw\Markup::of($field->result), 'and never the bare id');
        self::assertStringContainsString('summary renderer', \Taxmod\WordPress\Draw\Markup::of($field->result));
        self::assertStringNotContainsString('the one set for this cannot draw', \Taxmod\WordPress\Draw\Markup::of($field->result));
    }

    // ------------------------------------------------ the converter in effect · D-219

    #[Test]
    public function the_converter_in_effect_decides_the_characters_and_no_renderer_knows_it_exists(): void
    {
        // Working list row 7: the `converter` key existed and drew as a **dead** control, because
        // nothing was registered. D-219 decided converters; this is the descent running one.
        $part = $this->thing('Part');
        $relation = $this->editor->addField($part->id, $this->type('int')->id, 'count');

        $before = $this->rendering->fieldsFor([$relation], [$relation->id => TypedValue::ofInt(12)], Purpose::Display)[0];

        self::assertStringContainsString('12', \Taxmod\WordPress\Draw\Markup::of($before->result), 'no converter means shown as stored');

        $this->einstellung($relation, 'converter', TypedValue::ofText('roman'));

        $after = $this->rendering->fieldsFor([$relation], [$relation->id => TypedValue::ofInt(12)], Purpose::Display)[0];

        self::assertStringContainsString('XII', \Taxmod\WordPress\Draw\Markup::of($after->result));
        // ⚠️ *The same renderer as before* — the mapping changed, the form did not. That is D-219's
        // split: the converter is the mapping, the renderer is the form.
        self::assertSame($before->rendererName, $after->rendererName);
    }

    #[Test]
    public function nothing_stays_nothing_whatever_converter_is_in_effect(): void
    {
        // ⚠️ A mapping of a value that is not there would be a reading of an unanswered question
        // (D-232) — and `roman` would have drawn its out-of-range marker over an empty field.
        $part = $this->thing('Part');
        $relation = $this->editor->addField($part->id, $this->type('int')->id, 'count');

        $this->einstellung($relation, 'converter', TypedValue::ofText('roman'));

        $field = $this->rendering->fieldsFor([$relation], [], Purpose::Display)[0];

        self::assertStringNotContainsString('—', \Taxmod\WordPress\Draw\Markup::of($field->result));
    }

    #[Test]
    public function a_converter_that_cannot_map_this_type_is_left_out_rather_than_run(): void
    {
        // ⚠️ **A type can change under a stored setting** — an attribute repointed from `int` to
        // `text` — and running an integer mapping over characters would invent a reading. So
        // eligibility is checked at the drawing too, not only where the name was chosen.
        $part = $this->thing('Part');
        $relation = $this->editor->addField($part->id, $this->type('text')->id, 'notes');

        $this->einstellung($relation, 'converter', TypedValue::ofText('roman'));

        $field = $this->rendering->fieldsFor([$relation], [$relation->id => TypedValue::ofText('12')], Purpose::Display)[0];

        self::assertStringContainsString('12', \Taxmod\WordPress\Draw\Markup::of($field->result));
    }

    #[Test]
    public function a_converter_name_nobody_registered_shows_the_stored_value_rather_than_taking_the_form_down(): void
    {
        // ⚠️ **The value is still true, it just is not mapped.** A data pack that removed a converter
        // would otherwise throw on every form that named it — so the honest failure here is to show
        // the value stored, and refusing belongs at the **write** where the name is chosen (D-360).
        $part = $this->thing('Part');
        $relation = $this->editor->addField($part->id, $this->type('int')->id, 'count');

        // ⚠️ *Seit Schritt 7 des Bauplans (2026-09-11) weist der Schreiber den Namen ab, statt ihn zu speichern
        // ([D-360](../../docs/NewConcept/90-decision-log.md), [D-712](../../docs/NewConcept/90-decision-log.md)): ein Konverter, auf den nichts antwortet, wird nicht zur Zeile — und der Wert steht weiter da.*
        try {
            $this->einstellung($relation, 'converter', TypedValue::ofText('ein-konverter-den-es-nicht-gibt'));
            self::fail('der Name hätte abgewiesen werden müssen');
        } catch (SettingDoesNotApply) {
        }

        $field = $this->rendering->fieldsFor([$relation], [$relation->id => TypedValue::ofInt(12)], Purpose::Display)[0];

        self::assertStringContainsString('12', \Taxmod\WordPress\Draw\Markup::of($field->result));
    }

    // --------------------------------------------------------- the tree's cell

    #[Test]
    public function a_node_without_an_icon_gets_the_icon_of_its_class(): void
    {
        // ⚠️ **Bis zum 2026-09-11 hiess diese Zusage «kein leeres Icon-Element»** — seit
        // [D-723](../../docs/NewConcept/90-decision-log.md) zeichnet der Baum das Icon der Klasse,
        // wo der Knoten keines trägt: *«jede klasse nennt im vertrag ein icon, der baum zeichnet es;
        // ein label-icon am knoten geht vor.»* Ein Ding ohne Funktion ist eine Kategorie.
        $part = $this->thing('Part');

        self::assertStringContainsString(
            'dashicons-' . \Taxmod\Core\Model\NodeClass\Contracts::of(\Taxmod\Core\Model\NodeClass\Category::class)->icon,
            \Taxmod\WordPress\Draw\Markup::of($this->rendering->cellsFor([$part])[$part->id])
        );
    }

    #[Test]
    public function a_cell_without_a_label_still_reads_as_something(): void
    {
        // ⚠️ The chain ends on the node's own name and never on nothing (D-020, D-022), so an empty
        // cell where a name belongs is impossible by construction rather than by care.
        $part = $this->thing('Supplier');

        self::assertStringContainsString('Supplier', \Taxmod\WordPress\Draw\Markup::of($this->rendering->cellsFor([$part])[$part->id]));
    }

    #[Test]
    public function the_whole_row_is_the_cells_including_buttons_link_and_write_count(): void
    {
        // ⚠️ The owner: *the node renderer should render a node — a row — in the tree, and that
        // includes **everything that makes up the row**.* So the cell draws the link around icon and
        // name, places the controls after it, and shows the write count. What it does **not** know
        // is where the row sits: indent and collapse are the walker's (D-367).
        $part = $this->thing('Part');

        $markup = \Taxmod\WordPress\Draw\Markup::of($this->rendering->cellsFor(
            [$part],
            [$part->id => [new Control('do', 'up', '↑', 'Move up')]],
            [$part->id => 'https://example.test/?taxmod_node=' . $part->id],
            [$part->id => new Submission('https://example.test/post', ['_nonce' => 'abc123'])]
        )[$part->id]);

        // ⚠️ **The button is built here, from what the boundary described.** The owner corrected the
        // claim that a renderer cannot: what it cannot do is invent the URL, the nonce and the
        // words — composing the element out of given values is what a renderer does.
        self::assertStringContainsString('name="do" value="up" title="Move up"', $markup);
        self::assertStringContainsString('>↑</button>', $markup);
        self::assertStringContainsString('action="https://example.test/post"', $markup);
        self::assertStringContainsString('name="_nonce" value="abc123"', $markup);

        self::assertStringContainsString('href="https://example.test/?taxmod_node=' . $part->id . '"', $markup);

        // ⚠️ The link wraps the name and **not** the buttons: a button inside a link does not work.
        self::assertLessThan(strpos($markup, '<button'), strpos($markup, '</a>'));
    }

    #[Test]
    public function an_ordinary_act_reads_black_and_one_that_takes_something_away_reads_red(): void
    {
        // ⚠️ The meaning arrives as a **fact** — `destroys` — and the renderer picks the colour.
        // Otherwise every surface would choose its own red, and the one control that must not be
        // clicked by accident would look different in each of them.
        $part = $this->thing('Part');

        $markup = \Taxmod\WordPress\Draw\Markup::of($this->rendering->cellsFor(
            [$part],
            [$part->id => [
                new Control('do', 'up', '↑', 'Move up'),
                new Control('do', 'trash_node', '🗑', 'Park it', true, destroys: true),
            ]],
            submits: [$part->id => new Submission('https://example.test/post')]
        )[$part->id]);

        self::assertStringContainsString('class="button taxmod-ink" name="do" value="up" title="Move up"', $markup);
        self::assertStringContainsString('class="button taxmod-ink-danger" name="do" value="trash_node" title="Park it"', $markup);
    }

    #[Test]
    public function the_write_count_shows_only_in_developer_mode_and_is_off_by_default(): void
    {
        // ⚠️ The owner asked for it off by default, and D-248 says there is **one** mode for that
        // rather than a switch per diagnostic. It is a **write count** and never a version (D-349).
        $part = $this->thing('Part');

        self::assertStringNotContainsString(
            'taxmod-tree-writes',
            \Taxmod\WordPress\Draw\Markup::of($this->rendering->cellsFor([$part])[$part->id]),
            'off unless somebody said otherwise'
        );

        // ⚠️ **It arrives as a circumstance and no longer as a setting** (D-389). The owner:
        // *develop is not a setting on the node but a setting in the WordPress admin settings menu* —
        // so nothing is written to the chain here, the caller simply says so. *That is also the whole
        // argument: on the chain it could differ per branch, and «developer mode, but only under
        // Compositions» is not a thing.*
        self::assertStringContainsString(
            'taxmod-tree-writes',
            \Taxmod\WordPress\Draw\Markup::of($this->rendering->cellsFor([$part], developerMode: true)[$part->id])
        );
    }

    #[Test]
    public function without_a_url_the_row_is_drawn_and_simply_not_clickable(): void
    {
        // A URL is a boundary fact (`CD-1`); a surface that has nowhere to go hands none in.
        $part = $this->thing('Part');

        self::assertStringNotContainsString('<a ', \Taxmod\WordPress\Draw\Markup::of($this->rendering->cellsFor([$part])[$part->id]));
    }

    #[Test]
    public function the_cell_is_registered_but_never_offered_as_a_choice(): void
    {
        // ⚠️ D-367: *which* cell a tree draws is the surface's decision, not the author's — the
        // chooser and the trash want another. Offering it would let somebody turn the detail view
        // into a tree row. R12 still holds: it is in the registry.
        $registry = ShippedRenderers::registry();

        self::assertSame(TreeNodeRenderer::NAME, $registry->byName(TreeNodeRenderer::NAME)->name());
        self::assertNotContains(
            TreeNodeRenderer::NAME,
            array_map(
                static fn ($renderer): string => $renderer->name(),
                $this->rendering->choicesForNode($this->thing('Part'))
            )
        );
    }

    // ------------------------------------------------------------ the node page

    #[Test]
    public function the_page_puts_its_blocks_in_the_order_r20a_decided(): void
    {
        // ⚠️ **The caller says what, never where.** R20a: *what acts · what cannot be changed · the
        // name, because that is what you change first · display · the attributes · the preview ·
        // and last the relations, collapsed* — written down *so a rebuild does not reshuffle it for
        // looks*. Handed in deliberately jumbled, so the order can only come from the enum.
        $part = $this->thing('Part');

        $markup = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsPage($part, [
            PageSlot::Attributes->value => new Section('ATTRS', '<p>a</p>'),
            PageSlot::Name->value       => new Section('NAME', '<p>n</p>'),
            PageSlot::Acts->value       => new Section('ACTS', '<p>b</p>'),
            PageSlot::Display->value    => new Section('DISPLAY', '<p>d</p>'),
            PageSlot::Fixed->value      => new Section('FIXED', '<p>f</p>'),
        ]));

        $at = static fn (string $title): int => (int) strpos($markup, $title);

        self::assertLessThan($at('FIXED'), $at('ACTS'));
        self::assertLessThan($at('NAME'), $at('FIXED'));
        self::assertLessThan($at('DISPLAY'), $at('NAME'));
        self::assertLessThan($at('ATTRS'), $at('DISPLAY'));
    }

    #[Test]
    public function the_page_has_one_frame_around_everything(): void
    {
        $part = $this->thing('Part');

        $markup = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsPage($part, [
            PageSlot::Name->value => new Section('Name', '<p>n</p>'),
        ]));

        self::assertStringContainsString('class="taxmod-page"', $markup);
        self::assertSame(1, substr_count($markup, 'class="taxmod-page"'));
    }

    #[Test]
    public function a_slot_nobody_filled_is_not_drawn(): void
    {
        // ⚠️ The preview and the relations are not built, and an empty titled box would claim they
        // were. Absence says the truth; the frame need not be complete to be right.
        $part = $this->thing('Part');

        $markup = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsPage($part, [
            PageSlot::Name->value    => new Section('Name', '<p>n</p>'),
            PageSlot::Preview->value => new Section('Preview', ''),
        ]));

        self::assertStringNotContainsString('Preview', $markup);
    }

    #[Test]
    public function the_relations_block_starts_shut_because_r20a_says_so(): void
    {
        // *and last the relations, collapsed* — a `<details>` does that in plain HTML, which is why
        // no other block needs one.
        $part = $this->thing('Part');

        $markup = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsPage($part, [
            PageSlot::Name->value      => new Section('Name', '<p>n</p>'),
            PageSlot::Relations->value => new Section('Relations', '<p>r</p>', collapsed: true),
        ]));

        // Exactly one block starts shut, and it is not the name.
        self::assertSame(1, substr_count($markup, '<details'));
        self::assertLessThan((int) strpos($markup, '<details'), (int) strpos($markup, 'Name'));
    }

    #[Test]
    public function a_page_with_nothing_in_it_draws_nothing(): void
    {
        self::assertSame('', \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsPage($this->thing('Part'), [])));
    }

    // --------------------------------------------------------- the tree's walker

    #[Test]
    public function the_walker_nests_and_the_cell_draws(): void
    {
        // ⚠️ D-367's split: the tree renderer walks and builds the hierarchy, the node renderer
        // draws the node. Depth lives with the walker; the cell never sees it.
        $part  = $this->thing('Part');
        $child = $this->editor->createNode('Resistor', $part->id);

        $tree = $this->rendering->treeFor([
            ['node' => $part,  'depth' => 0, 'hasChildren' => true,  'collapsed' => false, 'isFirst' => true, 'isLast' => true],
            ['node' => $child, 'depth' => 1, 'hasChildren' => false, 'collapsed' => false, 'isFirst' => true, 'isLast' => true],
        ]);

        self::assertStringContainsString('taxmod-tree-row', \Taxmod\WordPress\Draw\Markup::of($tree));
        self::assertStringContainsString('Part', \Taxmod\WordPress\Draw\Markup::of($tree));
        self::assertStringContainsString('Resistor', \Taxmod\WordPress\Draw\Markup::of($tree));

        // The child is indented and the parent is not.
        // G7 (Sichtprüfung 03.12.): the indent of a usual depth comes from data-depth in admin.css, no style attribute per line.
        self::assertStringContainsString('data-depth="1"><span class="taxmod-tree-indent"></span>', \Taxmod\WordPress\Draw\Markup::of($tree));
        self::assertStringNotContainsString('--taxmod-indent', \Taxmod\WordPress\Draw\Markup::of($tree));

        // ⚠️ Not a table: a tree is one column at varying depth, and a table forces every row to
        // the height of its tallest cell.
        self::assertStringNotContainsString('<table', \Taxmod\WordPress\Draw\Markup::of($tree));
    }

    #[Test]
    public function the_fold_control_is_the_walkers_and_a_leaf_keeps_its_space(): void
    {
        // ⚠️ *Collapsing is a question about the tree* (D-345) — so the triangle is the walker's,
        // and a cell that knew whether it was folded would know where it sits.
        $part = $this->thing('Part');
        $leaf = $this->thing('Supplier');

        $tree = $this->rendering->treeFor(
            [
                ['node' => $part, 'depth' => 0, 'hasChildren' => true,  'collapsed' => true,  'isFirst' => true, 'isLast' => false],
                ['node' => $leaf, 'depth' => 0, 'hasChildren' => false, 'collapsed' => false, 'isFirst' => false, 'isLast' => true],
            ],
            toggles: [$part->id => 'https://example.test/fold']
        );

        self::assertStringContainsString('href="https://example.test/fold"', \Taxmod\WordPress\Draw\Markup::of($tree));
        self::assertStringContainsString('&#9656;', \Taxmod\WordPress\Draw\Markup::of($tree), 'collapsed shows the closed triangle');

        // A leaf keeps the space, or depth stops being readable.
        // ⚠️ *Geändert am 2026-09-15 mit D-816, sichtbar: die Breite steht seither in der Klasse und nicht mehr inline.*
        self::assertSame(2, substr_count(\Taxmod\WordPress\Draw\Markup::of($tree), 'taxmod-tree-fold-box'));
    }

    #[Test]
    public function the_selected_row_is_marked_by_the_walker(): void
    {
        $part  = $this->thing('Part');
        $other = $this->thing('Supplier');

        $tree = $this->rendering->treeFor(
            [
                ['node' => $part,  'depth' => 0, 'hasChildren' => false, 'collapsed' => false, 'isFirst' => true, 'isLast' => false],
                ['node' => $other, 'depth' => 0, 'hasChildren' => false, 'collapsed' => false, 'isFirst' => false, 'isLast' => true],
            ],
            highlight: $part->id
        );

        self::assertSame(1, substr_count(\Taxmod\WordPress\Draw\Markup::of($tree), 'taxmod-tree-row-highlighted'));
    }

    #[Test]
    public function an_empty_tree_draws_nothing(): void
    {
        self::assertSame('', \Taxmod\WordPress\Draw\Markup::of($this->rendering->treeFor([])));
    }

    /**
     * ⚠️ **Sein Befund** ([D-694](../../docs/NewConcept/90-decision-log.md)): *«wenn ich eine suche
     * eingebe und der baum nichts findet verschwindet auch das suchfeld, das ist falsch.»* **Ohne
     * Feld ist die Seite eine Sackgasse** — der Suchbegriff steht in der Adresse, und ohne Feld
     * kann ihn niemand ändern oder löschen.
     */
    #[Test]
    public function an_empty_tree_still_draws_the_search_field(): void
    {
        $markup = \Taxmod\WordPress\Draw\Markup::of($this->rendering->treeFor(
            [],
            filterName: 'taxmod_search',
            filterValue: 'nichts davon',
            leer: $this->thing('Part')
        ));

        self::assertStringContainsString('taxmod-tree-filter', $markup);
        self::assertStringContainsString('nichts davon', $markup);
        // ⚠️ *Und keine Zeile dazu erfunden: das durchgereichte Subjekt wird nie gezeichnet.*
        self::assertStringNotContainsString('taxmod-tree-row', $markup);
    }

    // ---------------------------------------------------- the container renderer

    #[Test]
    public function a_form_lays_out_the_members_the_descent_drew(): void
    {
        // ⚠️ R46's recursion, arranged so D-159 still holds: the **descent** goes back to the
        // registry per cell, the container regroups the finished parts.
        $part  = $this->thing('Part');
        $label = $this->editor->addField($part->id, $this->type('text')->id, 'label');

        $form = $this->rendering->nodeAsForm(
            $part,
            [$label],
            [$label->id => TypedValue::ofText('4k7')],
            Purpose::Display
        );

        self::assertStringContainsString('taxmod-form', \Taxmod\WordPress\Draw\Markup::of($form));
        self::assertStringContainsString('label', \Taxmod\WordPress\Draw\Markup::of($form));
        self::assertStringContainsString('4k7', \Taxmod\WordPress\Draw\Markup::of($form));
        self::assertSame([$label->id], $form->usedRelations);
    }

    #[Test]
    public function the_form_puts_read_only_first_booleans_last_and_keeps_the_authors_order(): void
    {
        // R75 / D-118: read-only values, ordinary fields, booleans collected, multi-valued last —
        // and D-082's `position` orders **within** a group, so a careful author is not rearranged.
        $part  = $this->thing('Part');
        $text  = $this->type('text');
        $bool  = $this->type('bool');

        $first  = $this->editor->addField($part->id, $text->id, 'aaa ordinary');
        $flag   = $this->editor->addField($part->id, $bool->id, 'bbb boolean');
        $second = $this->editor->addField($part->id, $text->id, 'ccc ordinary');
        $fixed  = $this->editor->addField($part->id, $text->id, 'ddd read only');

        $fixed = $this->editor->setReadOnly($part->id, $fixed->id, true);

        $markup = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($part, [$first, $flag, $second, $fixed], [], Purpose::Display));

        $order = [];

        foreach (['aaa ordinary', 'bbb boolean', 'ccc ordinary', 'ddd read only'] as $name) {
            $order[$name] = strpos($markup, $name);
        }

        self::assertLessThan($order['aaa ordinary'], $order['ddd read only'], 'read-only comes first');
        self::assertLessThan($order['ccc ordinary'], $order['aaa ordinary'], 'position orders within the group');
        self::assertGreaterThan($order['ccc ordinary'], $order['bbb boolean'], 'booleans are collected after the fields');
    }

    #[Test]
    public function a_hidden_member_takes_no_row_in_the_form(): void
    {
        // R11, and R75's level dependency: `hide` overrides the layout wherever it matters.
        //
        // ⚠️ *The mechanism changed on 2026-08-28 and the outcome did not: `hide` is a **column** on
        // the placement (D-457), not a setting on its chain. The form is empty because the field was
        // never enumerated, rather than because its markup came back empty.*
        $part   = $this->thing('Part');
        $secret = $this->editor->addField($part->id, $this->type('text')->id, 'internal');

        $this->relations->save($secret->withHide(true), $secret->version);

        $fresh = $this->relations->fieldRelationsOf([$part->id]);

        self::assertSame('', \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($part, $fresh, [], Purpose::Display)));
    }

    // ------------------------------------------------------- the settings side

    #[Test]
    public function a_type_shows_the_settings_that_belong_to_it_even_when_nobody_wrote_one(): void
    {
        // ⚠️ The owner, looking at an `int` node whose chain was empty: *the settings that belong
        // firmly to the data type — min, max, step — should be shown as such.* A panel listing only
        // what somebody wrote cannot say what could be written, and R33c wants the opposite.
        //
        // ⚠️ **Was sich am 2026-09-06 geändert hat, ist woher «gehört dazu» kommt** — *nicht mehr
        // aus einer Aufzählung im Kode, sondern aus den **Einstellungskanten** der Kette
        // ([D-529](../../docs/NewConcept/90-decision-log.md)). Sein Befund war der Anlass: «auch
        // scheinen es einfach alle Einstellungen zu sein, nicht nur die vom Typ Text.» **Die Zusage
        // bleibt dieselbe** — erklärt und ungeschrieben ist eine Zeile, nicht ein Nichts —, nur
        // steht «erklärt» jetzt im Modell und nicht im Kode.*
        $int = $this->type('int');

        foreach (['min', 'max', 'step'] as $key) {
            $this->erklaert($int, $key);
        }

        $rows = $this->drawnSettings($int);

        // ⚠️ `mandatory` was in this list until [D-405]: the multiplicity says it, so the key is gone.
        // ⚠️ *`hide` verliess diese Liste 2026-08-28 — es ist eine Spalte und kein Setting mehr
        // ([D-457]). `read_only` folgte ihm am 2026-09-11 ([D-714]): eine Spalte der Kante, kein
        // Setting am Knoten mehr.*
        foreach (['min', 'max', 'step'] as $key) {
            self::assertArrayHasKey($key, $rows, $key);
            self::assertTrue($rows[$key]->wasDrawn(), $key);
        }

        self::assertArrayNotHasKey('read_only', $rows, 'kein read_only am Knoten (D-714)');

        // ⚠️ And an unwritten one says so — *nobody has said* is a third state beside *set here*
        // and *inherited* (D-266), and it is the reason the row exists at all.
        self::assertSame(0, $rows['min']->setting->fromOwnerId);
        self::assertFalse($rows['min']->setting->setHere);
        self::assertTrue($rows['min']->setting->value->isNothing());
    }

    #[Test]
    public function multiplicity_is_not_offered_on_a_node(): void
    {
        // D-351: a node describes a thing, and a thing has no multiplicity.
        self::assertArrayNotHasKey('multiplicity', $this->drawnSettings($this->type('int')));
    }

    #[Test]
    public function a_thing_is_not_shown_the_settings_of_a_number(): void
    {
        // ⚠️ A supplier has no type to borrow, so `range_min` has no shape to be drawn in — it is
        // left out rather than offered as an empty box that could never be filled sensibly.
        $lieferant = $this->thing('Supplier');

        // ⚠️ *`min` steht an `int` und nicht an der Wurzel — ein Lieferant ist kein Nachfahr von
        // `int`, also erreicht ihn die Kante nicht.*
        $this->erklaert($this->type('int'), 'min');

        // ⚠️ *Und eine Modellkante, die wie eine Spalte der Kante heisst, wird übergangen — sie wäre
        // die zweite Heimat derselben Tatsache ([D-714]).*
        $this->erklaert($this->wurzel, 'read_only');

        $rows = $this->drawnSettings($lieferant);

        self::assertArrayNotHasKey('min', $rows);
        self::assertArrayNotHasKey('read_only', $rows, 'read_only ist eine Spalte der Kante, kein Setting am Knoten (D-714)');
    }

    #[Test]
    public function a_field_row_draws_read_only_from_the_column_as_a_toggle(): void
    {
        // ⚠️ **Seit Schritt 2 des Bauplans** ([D-714]): *`read_only` ist eine Spalte der Kante. Die
        // Feldzeile zeichnet sie als Schiebeschalter, unter dem Namen der Spalte, aus der Spalte.*
        $part = $this->thing('Part');
        $feld = $this->editor->addField($part->id, $this->type('int')->id, 'count');
        $feld = $this->editor->setReadOnly($part->id, $feld->id, true);

        $rows = [];

        foreach ($this->rendering->settingsFor($feld, $this->rendering->settingsForUseSites([$feld])[$feld->id], Purpose::Edit) as $row) {
            $rows[$row->key] = $row;
        }

        self::assertArrayHasKey('read_only', $rows);
        self::assertTrue($rows['read_only']->wasDrawn());
        self::assertTrue($rows['read_only']->setting->value->asBool());
        self::assertStringContainsString('taxmod-toggle-track', \Taxmod\WordPress\Draw\Markup::of($rows['read_only']->result));
        self::assertSame(ToggleRenderer::NAME, $rows['read_only']->rendererName);
        self::assertArrayHasKey('multiplicity', $rows, 'die zweite Spalte der Kante steht daneben');
    }

    #[Test]
    public function a_bool_target_is_offered_only_exactly_one(): void
    {
        // ⚠️ **Sein Wort** ([D-713]): *«bool = 1..1, an knotenklasse bool.»* Die Zielklasse
        // schränkt ein, der Wähler bietet nur, was sie erlaubt — und der Kern weist den Rest ab.
        $part = $this->thing('Part');
        $bool = $this->editor->createNode('Boolean', $this->branchRoot['data-types']->id, \Taxmod\Core\Model\Type\BoolType::class);
        $feld = $this->editor->addField($part->id, $bool->id, 'flag');

        $markup = $this->multiplicityMarkup($feld);

        self::assertStringContainsString('value="1..1"', $markup);
        self::assertStringNotContainsString('value="0..1"', $markup);
        self::assertStringNotContainsString('value="0..*"', $markup);

        $this->expectException(\Taxmod\Core\Exception\MultiplicityNotAllowed::class);

        $this->editor->setMultiplicity($part->id, $feld->id, \Taxmod\Core\Model\Multiplicity::ZeroToMany);
    }

    #[Test]
    public function a_setting_is_drawn_by_the_renderer_its_key_asks_for(): void
    {
        // ⚠️ R20a: *the settings side is a series of attributes rendered under the edit purpose.*
        // It printed text until SettingKey::typeFor() said what type a setting's value has.
        $int = $this->type('int');

        // ⚠️ *`read_only` stand hier als Schalter am Knoten — seit [D-714] ist es eine Spalte der
        // Kante; der Schalter der Feldzeile hat seinen eigenen Test oben.*
        $this->einstellung($int, 'min', TypedValue::ofInt(3));

        $rows = $this->drawnSettings($int);

        self::assertSame(SimpleType::Int, $rows['min']->type);
        self::assertStringContainsString('3', \Taxmod\WordPress\Draw\Markup::of($rows['min']->result));
    }

    #[Test]
    public function a_borrowing_key_takes_the_type_of_the_node_it_sits_on(): void
    {
        // ⚠️ The same key, two nodes, two types — which is why the type cannot live on the key.
        $decimal = $this->type('decimal');
        $text    = $this->type('text');

        $this->einstellung($decimal, 'min', TypedValue::ofDecimal('2.50'));
        $this->einstellung($text, 'display_size', TypedValue::ofInt(12));

        self::assertSame(
            SimpleType::Decimal,
            $this->drawnSettings($decimal)['min']->type
        );
        self::assertSame(
            SimpleType::Int,
            $this->drawnSettings($text)['display_size']->type,
            'display_size ist eine ganze Zahl, was auch immer der Knoten ist'
        );
    }

    #[Test]
    public function a_choice_is_drawn_as_a_set_and_not_as_a_text_box(): void
    {
        // ⚠️ **This test used to assert the opposite**, and the old reason was honest at the time:
        // a choice wants a chooser and none was built, so a text box in its place would have been
        // the second way to draw a field (R20a). **The chooser exists**, so the reason is gone —
        // and the assertion is rewritten rather than loosened, because a test that no longer
        // matches the decision is worse than no test.
        $int = $this->type('int');

        $this->einstellung($int, 'renderer', TypedValue::ofText(SpinnerRenderer::NAME));

        $row = $this->drawnSettings($int, Purpose::Edit)['renderer'];

        self::assertTrue($row->wasDrawn());
        self::assertTrue($row->shape->isAChoice());
        self::assertSame(ChoiceRenderer::NAME, $row->rendererName);

        // The eligible renderers are the set, so the one that is set is in it and the plain field is
        // there beside it — a real control, because there is more than one outcome.
        self::assertStringContainsString('<select', \Taxmod\WordPress\Draw\Markup::of($row->result));
        self::assertStringContainsString(SpinnerRenderer::NAME, \Taxmod\WordPress\Draw\Markup::of($row->result));
        self::assertStringNotContainsString('disabled', \Taxmod\WordPress\Draw\Markup::of($row->result));
    }

    #[Test]
    public function a_choice_with_nothing_to_choose_is_disabled_rather_than_an_empty_box(): void
    {
        // ⚠️ **R31**: with no available entry there is nothing to choose and the control is
        // disabled — a dead control instead of a box that looks fillable.
        //
        // ⚠️ **This test used to use `converter` as its live case, and row 7 took that away.** *«None
        // is built» was true until 2026-08-27; two are now registered, so `converter` draws a real
        // control on an `int`. The rule did not change — its example had to.* **`text` is the honest
        // one now**: neither shipped converter maps characters, so an attribute of that type has an
        // empty set and the row is dead for the reason R31 describes.
        // ⚠️ **Hier erklärt, damit die Regel prüfbar bleibt — nicht als Aussage darüber, wo ein
        // Konverter hängt.** *Das sagt [D-585](../../docs/NewConcept/90-decision-log.md): am
        // Basisknoten `Renderer`, an jeden Renderer vererbt. Geprüft wird an dieser Stelle aber
        // `R31` — eine Auswahl ohne Auswahl ist tot —, und die Regel gilt für jeden Schlüssel, der
        // eine Auswahl ist. Seit dem 2026-09-06 muss ein Schlüssel dafür **erklärt** sein.*
        $text = $this->type('text');
        $this->erklaert($text, 'converter');

        $row = $this->drawnSettings($text, Purpose::Edit)['converter'];

        self::assertTrue($row->wasDrawn());
        self::assertStringContainsString('disabled', \Taxmod\WordPress\Draw\Markup::of($row->result));
    }

    #[Test]
    public function the_converter_control_comes_alive_where_a_converter_is_eligible(): void
    {
        // The other half of the rule above, and the point of list row 7: a set that is **not** empty
        // draws a live control offering exactly the eligible names.
        // ⚠️ *Erklärt wie in der Gegenprobe darüber, und aus demselben Grund.*
        $int = $this->type('int');
        $this->erklaert($int, 'converter');

        $row = $this->drawnSettings($int, Purpose::Edit)['converter'];

        self::assertStringNotContainsString('disabled', \Taxmod\WordPress\Draw\Markup::of($row->result));

        // ⚠️ **All four, because R34 named all four** — *binary, hexadecimal, octal or in Roman
        // numerals* ([D-523](../../docs/NewConcept/90-decision-log.md)). *A converter that is
        // registered but never offered is one nobody can choose, and nothing else would notice.*
        foreach (['binary', 'hexadecimal', 'octal', 'roman'] as $name) {
            self::assertStringContainsString($name, \Taxmod\WordPress\Draw\Markup::of($row->result));
        }

        // ⚠️ **And *nothing* stays an outcome, unlike the renderer choice** (R33b): no converter means
        // the value is shown as it is stored, so there is no default to force.
        self::assertStringContainsString('<option value="" selected>', \Taxmod\WordPress\Draw\Markup::of($row->result));
    }

    #[Test]
    public function one_entry_that_may_also_be_left_empty_stays_a_live_control(): void
    {
        // ⚠️ **R31b, and the case the rule must not be over-applied to.** *The test is never how
        // many rows are in the list but how many outcomes this control can produce.* One entry plus
        // *nothing* is two outcomes, so greying it out would remove a decision the user really has.
        $renderer = ShippedRenderers::registry()->byName(ChoiceRenderer::NAME);

        $live = $renderer->render(
            $this->thing('Part'),
            new RenderContext(
                purpose: Purpose::Edit,
                value: TypedValue::nothing(),
                surroundings: new Surroundings(options: ['only' => 'the only one'], mayBeNothing: true)
            )
        );

        self::assertStringNotContainsString('disabled', \Taxmod\WordPress\Draw\Markup::of($live));

        // The same single entry where nothing is **not** an answer is genuinely decided — R30 —
        // so it is preselected and greyed rather than merely offered.
        $decided = $renderer->render(
            $this->thing('Other'),
            new RenderContext(
                purpose: Purpose::Edit,
                value: TypedValue::nothing(),
                surroundings: new Surroundings(options: ['only' => 'the only one'], mayBeNothing: false)
            )
        );

        self::assertStringContainsString('disabled', \Taxmod\WordPress\Draw\Markup::of($decided));
        self::assertStringContainsString('selected', \Taxmod\WordPress\Draw\Markup::of($decided));
    }

    /** Das gezeichnete Multiplizitäts-Steuerelement einer Feldkante. */
    private function multiplicityMarkup(\Taxmod\Core\Model\Relation $relation): string
    {
        $drawn = $this->rendering->settingsFor(
            $relation,
            $this->rendering->settingsForUseSites([$relation])[$relation->id] ?? [],
            Purpose::Edit
        );

        foreach ($drawn as $row) {
            if ($row->key === \Taxmod\Core\Model\EdgeColumn::MULTIPLICITY) {
                return \Taxmod\WordPress\Draw\Markup::of($row->result ?? null);
            }
        }

        self::fail('Die Multiplizitaet wurde fuer diese Kante gar nicht gezeichnet.');
    }

    /** @return array<string, \Taxmod\Core\Renderer\RenderedSetting> */
    private function drawnSettings(Node $node, Purpose $purpose = Purpose::Display): array
    {
        $rows = [];

        $drawn = $this->rendering->settingsFor(
            $node,
            $this->resolver->forNode($node),
            $purpose
        );

        foreach ($drawn as $row) {
            $rows[$row->key] = $row;
        }

        return $rows;
    }

    #[Test]
    public function what_may_be_chosen_at_a_use_site_is_narrowed_by_the_type(): void
    {
        $part    = $this->thing('Part');
        $number  = $this->editor->addField($part->id, $this->type('int')->id, 'count');
        $written = $this->editor->addField($part->id, $this->type('text')->id, 'label');

        $forNumber = array_map(
            static fn ($renderer): string => $renderer->name(),
            $this->rendering->choicesFor($number)
        );

        $forText = array_map(
            static fn ($renderer): string => $renderer->name(),
            $this->rendering->choicesFor($written)
        );

        self::assertContains(SpinnerRenderer::NAME, $forNumber);
        self::assertNotContains(SpinnerRenderer::NAME, $forText);
        self::assertNotContains(CheckboxRenderer::NAME, $forNumber);
    }

    // ------------------------------------------------- the row points at its target

    /**
     * ⚠️ **Nothing exercised `fieldRowsFor()` at all** before this, which is why an eleven-parameter
     * method could gain a twelfth without a single test noticing. *The two cases below are the whole
     * contract of the new one: an address handed in becomes a link, no address stays text.*
     */
    #[Test]
    public function an_attributes_target_becomes_a_link_when_the_surface_says_where_it_is(): void
    {
        $part     = $this->thing('Part');
        $position = $this->thing('BOM Position');
        $relation     = $this->editor->addField($part->id, $position->id, 'position');

        $rows = $this->rendering->fieldRowsFor(
            [$relation],
            $part->id,
            [],
            [],
            '',
            '',
            '',
            \Taxmod\Core\Renderer\Level::Admin,
            [$position->id => '/wp-admin/admin.php?page=taxmod&taxmod_node=' . $position->id]
        );

        self::assertCount(1, $rows);

        $markup = \Taxmod\WordPress\Draw\Markup::of($rows[0]->result);

        self::assertStringContainsString('taxmod_node=' . $position->id, $markup);
        self::assertStringContainsString('class="taxmod-field-target-link taxmod-chosen taxmod-fill-min-8em"', $markup);
        // ⚠️ *The `&` of the query string has to arrive escaped — `htmlTag()` does that, and this is
        // the assertion that would fail if the cell were ever handed the URL as trusted markup.*
        self::assertStringContainsString('&amp;taxmod_node=', $markup);
    }

    #[Test]
    public function a_target_with_no_address_stays_plain_text(): void
    {
        $part     = $this->thing('Part');
        $position = $this->thing('BOM Position');
        $relation     = $this->editor->addField($part->id, $position->id, 'position');

        $rows = $this->rendering->fieldRowsFor([$relation], $part->id);

        $markup = \Taxmod\WordPress\Draw\Markup::of($rows[0]->result);

        self::assertStringNotContainsString('taxmod-field-target-link', $markup);
        self::assertStringNotContainsString('<a ', $markup);
    }

    // ------------------------------------------- which container lays out a node

    /**
     * ⚠️ **`nodeAsForm()`'s own docblock said this and the code did not do it.** *«The container is
     * chosen the same way a field's renderer is — the chain, then the structural default», while the
     * line beneath read `byName(FormRenderer::NAME)` and asked nothing. **`form` worked only because
     * it was the only one**, and the owner found it the moment a second container existed: «ich kann
     * irgendwie hier noch nichts richtig aufsetzen».*
     */
    #[Test]
    public function a_node_is_laid_out_by_the_container_its_chain_names(): void
    {
        $part = $this->thing('Posten');
        $one  = $this->editor->addField($part->id, $this->type('int')->id, 'menge');

        $before = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($part, [$one], [], Purpose::Edit, 'v'));

        self::assertStringContainsString('taxmod-form', $before);

        $this->einstellung($part, 'renderer', TypedValue::ofText(CompactRenderer::NAME));

        $after = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($part, [$one], [], Purpose::Edit, 'v'));

        self::assertStringContainsString('taxmod-compact', $after);
        // ⚠️ *Und die Gegenprobe zum Namen: es ist wirklich ein anderer Aufbau und nicht dieselbe
        // Zeichenkette mit einer zusätzlichen Klasse.*
        self::assertNotSame($before, $after);
    }

    /**
     * Der ganze Weg für [D-662](../../docs/NewConcept/90-decision-log.md): eine `help`-Beschriftung
     * steht am Ziel eines Feldes — und im Formular steht hinter dem Feld ein Fragezeichen.
     *
     * ⚠️ **Sein Wort:** *«überall dort, wo help label ist, sollte auch ein kleines Fragezeichen
     * hinter dem Feld stehen.»* *Die Gegenprobe steht mit im selben Formular: das zweite Feld trägt
     * keine Hilfe und bekommt kein Zeichen — **eine Zusage, die nur die eine Hälfte prüft, wäre auch
     * grün, wenn jedes Feld ein Zeichen bekäme.***
     */
    #[Test]
    public function a_field_whose_target_carries_a_help_label_shows_the_mark_and_the_others_do_not(): void
    {
        $ding = $this->thing('Bauteil');
        $text = $this->type('text');
        $zahl = $this->type('int');

        $this->labelStore->put(new Label(
            $text->id,
            IdentitySpace::Node,
            SeededRole::Help,
            Label::BASE_NUMBER,
            'en_US',
            'free text of any length'
        ));

        $mit  = $this->editor->addField($ding->id, $text->id, 'Bezeichnung');
        $ohne = $this->editor->addField($ding->id, $zahl->id, 'Menge');

        $markup = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($ding, [$mit, $ohne], [], Purpose::Edit, 'v'));

        self::assertSame(1, substr_count($markup, 'taxmod-hint-icon'));
        // ⚠️ **Der Satz steht im Markup und nicht bloss im `title`**
        // ([D-661](../../docs/NewConcept/90-decision-log.md)) — sonst wäre er für jeden fort, der
        // nicht mit der Maus zeigt.
        self::assertStringContainsString('<span class="taxmod-hint-text">free text of any length</span>', $markup);
    }

    /** Eine Einstellungskante von Hand — den Weg, den {@see einstellung()} sonst mitgeht. */
    private function settingRelation(int $traegerId, int $zielId, string $name): Relation
    {
        $kante = Relation::attribute(
            $this->zaehler->next(),
            $traegerId,
            $zielId,
            RelationKind::Setting,
            $name,
            $this->relations->nextFieldPositionUnder($traegerId)
        );

        $this->relations->add($kante);

        return $kante;
    }

    #[Test]
    public function a_container_name_that_cannot_be_offered_falls_back_to_the_form(): void
    {
        $part = $this->thing('Posten');
        $one  = $this->editor->addField($part->id, $this->type('int')->id, 'menge');

        // ⚠️ *Seit Schritt 7 des Bauplans (2026-09-11) weist der Schreiber den Namen ab, statt ihn zu speichern
        // ([D-360](../../docs/NewConcept/90-decision-log.md), [D-712](../../docs/NewConcept/90-decision-log.md)): ein Behälter, den es nicht gibt, wird nicht zur Zeile — das Formular bleibt.*
        try {
            $this->einstellung($part, 'renderer', TypedValue::ofText('gibtsnicht'));
            self::fail('der Name hätte abgewiesen werden müssen');
        } catch (SettingDoesNotApply) {
        }

        // ⚠️ **Das Formular und nicht der Auffang der Registry.** *Ein Container, der seine Teile
        // nicht auslegen kann, verliert sie — und die Felder eines Menschen zu verlieren ist
        // schlimmer, als sie schlicht auszulegen. [R14b](../../docs/NewConcept/30-renderer.md)s «der
        // Auffang meldet sich selbst» handelt von einem **Wert**, nicht von einem Rahmen.*
        $markup = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($part, [$one], [], Purpose::Edit, 'v'));

        self::assertStringContainsString('taxmod-form', $markup);
        self::assertStringContainsString('menge', $markup);
    }

    /**
     * Die mittlere Sprosse der entschiedenen Reihenfolge — [D-028](../../docs/NewConcept/90-decision-log.md).
     *
     * ⚠️ *Vor Schema 13 gab es die Spalte nicht, also nahm die Vorschau `records[0]`. Damit schlug
     * eine als Testdaten markierte Zeile echte Daten allein deshalb, weil sie die kleinere Id
     * hatte — und keiner der 382 Tests hätte das bemerkt.*
     */
    #[Test]
    public function real_data_outranks_a_row_marked_as_test_data(): void
    {
        $marked = new NodeRecord(1, 7, 1, '2026-08-29 10:00:00', RecordType::Example);
        $real   = new NodeRecord(2, 7, 1, '2026-08-29 10:01:00', RecordType::User);

        // Die markierte Zeile steht **vorn**, also entscheidet die Regel und nicht die Reihenfolge.
        self::assertSame($real, $this->rendering->previewRecordAmong([$marked, $real]));
    }

    #[Test]
    public function a_row_marked_as_test_data_draws_where_there_is_no_real_one(): void
    {
        $first  = new NodeRecord(1, 7, 1, '2026-08-29 10:00:00', RecordType::Example);
        $second = new NodeRecord(2, 7, 1, '2026-08-29 10:01:00', RecordType::Example);

        // ⚠️ *Testdaten sind besser als gar nichts: die dritte Sprosse sind die Vorgaben, nicht
        // die zweite.*
        self::assertSame($first, $this->rendering->previewRecordAmong([$first, $second]));
    }

    /**
     * ⚠️ **[D-653](../../docs/NewConcept/90-decision-log.md):** *«Wenn es ein default gibt und der
     * gefuellt ist, soll er den zum Rendern verwenden, ansonsten einen example-Satz.»*
     *
     * ⚠️ **Der Anlass steht auf seinem Bildschirm:** *die Vorschau sagte «Filled from record #4756»
     * und zog aus dem `default` — **ein leerer Satz gewann gegen ein gefuelltes Beispiel und zeigte
     * nichts.** Gemessen waren 390 von 454 `default`-Saetzen leer.*
     */
    #[Test]
    public function an_empty_default_does_not_count_as_present(): void
    {
        $leer   = new NodeRecord(1, 7, 1, '2026-09-06 10:00:00', RecordType::Default);
        $muster = new NodeRecord(2, 7, 1, '2026-09-06 10:01:00', RecordType::Example);

        // Der leere `default` steht **vorn** — es entscheidet die Regel und nicht die Reihenfolge.
        self::assertSame($muster, $this->rendering->previewRecordAmong([$leer, $muster], []));

        // ⚠️ *Und die Gegenprobe: traegt er etwas, gewinnt er wieder. Ohne sie waere die Zusage auch
        // von einem Leser zu erfuellen, der `default` gar nicht mehr kennt.*
        self::assertSame($leer, $this->rendering->previewRecordAmong([$leer, $muster], [$leer->id]));
    }

    /**
     * ⚠️ *Ein leerer **`user`**-Satz ist eine Eingabe, die noch leer ist, und wird gezeichnet — nur
     * die **Vorgabe**, die nichts vorgibt, faellt weg ([D-654](../../docs/NewConcept/90-decision-log.md)).*
     */
    #[Test]
    public function an_empty_entry_is_still_an_entry(): void
    {
        $leer   = new NodeRecord(1, 7, 1, '2026-09-06 10:00:00', RecordType::User);
        $muster = new NodeRecord(2, 7, 1, '2026-09-06 10:01:00', RecordType::Example);

        self::assertSame($leer, $this->rendering->previewRecordAmong([$leer, $muster], []));
    }

    // ================================================================================
    // `user_ref` — D-649 und D-650
    // ================================================================================

    /** Derselbe Zeichenlauf, nur mit einem Rand, der über Benutzer Auskunft gibt. */
    private function mitBenutzern(FixedUsers $users): Rendering
    {
        return new Rendering(
            $this->nodes,
            $this->framework,
            ShippedRenderers::registry(),
            $this->typeNodes,
            new Labels($this->labelStore, 'en_US'),
            ShippedConverters::registry(),
            resolver: $this->resolver,
            relations: $this->relations,
            records: $this->records,
            addons: \Taxmod\Core\Addon\ShippedAddons::registry(),
            users: $users
        );
    }

    /**
     * Ein Träger mit einem gesperrten Benutzerverweis — die Lage, für die es
     * [D-649](../../docs/NewConcept/90-decision-log.md) gibt.
     *
     * @return array{0: Node, 1: Relation}
     */
    private function benutzerfeld(bool $readOnly): array
    {
        $traeger = $this->thing('Ticket');
        $user    = $this->type('User reference');
        $feld    = $this->editor->addField($traeger->id, $user->id, 'angelegt von');

        if ($readOnly) {
            $feld = $this->editor->setReadOnly($traeger->id, $feld->id, true);
        }

        return [$traeger, $feld];
    }

    #[Test]
    public function a_locked_user_field_is_preset_with_the_id_the_boundary_handed_in(): void
    {
        // ⚠️ **Sein Wort** ([D-649](../../docs/NewConcept/90-decision-log.md)): *«bei Anlegen gibt es
        // noch keinen Datensatz — dann muss hier automatisch die Benutzer-Id hinterlegt werden, damit
        // sie beim Speichern in den Datensatz kommt.»*
        [, $feld] = $this->benutzerfeld(readOnly: true);

        $presets = $this->mitBenutzern(new FixedUsers('17'))->presetsFor([$feld]);

        // ⚠️ *Text und nicht Zahl — der Kern weiss nicht, dass WordPress ganzzahlige Ids hat
        // ([D-171](../../docs/NewConcept/90-decision-log.md), `P4d`).*
        self::assertSame('17', $presets[$feld->id]->text);
        self::assertNull($presets[$feld->id]->int, 'die Id ist Text, kein Zahlenwert');
    }

    #[Test]
    public function the_preset_stands_in_the_record_after_the_first_write(): void
    {
        // ⚠️ **Der ganze Weg, denn nur er ist die Zusage:** *der Datensatz entsteht beim ersten
        // Schreiben ([D-609](../../docs/NewConcept/90-decision-log.md)), und **dabei** muss die Id
        // hineinkommen — ein gesperrtes Feld schickt beim Speichern nichts.*
        [$traeger, $feld] = $this->benutzerfeld(readOnly: true);

        $data = new DataEntry(
            $this->records,
            $this->relations,
            $this->nodes,
            $this->framework,
            new FixedClock(),
            null,
            $this->mitBenutzern(new FixedUsers('17'))
        );

        $satz = $data->create($traeger->id);

        $geschrieben = null;

        foreach ($data->valuesOf($satz->id) as $zeile) {
            if ($zeile->relationId === $feld->id) {
                $geschrieben = $zeile->value->text;
            }
        }

        self::assertSame('17', $geschrieben);
    }

    #[Test]
    public function the_core_needs_no_wordpress_call_for_any_of_it(): void
    {
        // ⚠️ **Die Zusage, die dieser ganze Lauf schon ist** (`CD-1`, [D-649](../../docs/NewConcept/90-decision-log.md)):
        // *er lädt kein WordPress, und die Vorbelegung kam trotzdem an — **weil sie gereicht wurde**.
        // Der Rest ist die Gegenprobe am Quelltext, damit niemand den kurzen Weg nachträglich einbaut.*
        self::assertFalse(function_exists('get_userdata'), 'dieser Lauf hat kein WordPress');

        $kern = [
            'src/Core/Model/Type/UserRefType.php',
            'src/Core/Renderer/UserRefRenderer.php',
            'src/Core/Service/Rendering.php',
            'src/Core/Service/DataEntry.php',
            'src/Core/Port/Users.php',
        ];

        foreach ($kern as $datei) {
            // ⚠️ **Ohne die Kommentare gelesen, und das ist kein Nachlassen:** *die Regel wird in
            // diesen Dateien gerade **erklärt** — «dieser Renderer ruft `get_userdata()` nicht».
            // Ein Wächter, der den erklärenden Satz mit dem Aufruf verwechselt, zwingt dazu, die
            // Erklärung wegzulassen.*
            $kode = '';

            foreach (token_get_all((string) file_get_contents(dirname(__DIR__, 2) . '/' . $datei)) as $token) {
                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }

                $kode .= is_array($token) ? $token[1] : $token;
            }

            foreach (['get_userdata', 'get_current_user_id', 'wp_get_current_user', 'get_user_by'] as $ruf) {
                self::assertStringNotContainsString($ruf, $kode, $datei . ' ruft ' . $ruf);
            }
        }
    }

    #[Test]
    public function an_operable_user_field_gets_no_preset_because_it_is_picked(): void
    {
        // ⚠️ **[D-650](../../docs/NewConcept/90-decision-log.md):** *gesperrt heisst «der angemeldete
        // Benutzer», bedienbar heisst «aus einer Liste wählen». **Eine stille Vorbelegung wäre dort
        // eine Antwort, die niemand gegeben hat.***
        [, $feld] = $this->benutzerfeld(readOnly: false);

        self::assertSame([], $this->mitBenutzern(new FixedUsers('17'))->presetsFor([$feld]));
    }

    #[Test]
    public function the_rule_lives_in_the_type_and_nowhere_else(): void
    {
        // ⚠️ **Seine Frage** ([D-650](../../docs/NewConcept/90-decision-log.md)): *«soll nur an
        // `user_ref` so sein, müsste ja auch eine eigene Klasse sein, stimmts?»* — *und die Zusage
        // hält beides: die Regel antwortet dort, und **kein anderer Typ erfährt davon**.*
        $user = new UserRefType();

        self::assertTrue($user->takesTheSignedInUser(true));
        self::assertFalse($user->isPickedFromAList(true));
        self::assertFalse($user->takesTheSignedInUser(false));
        self::assertTrue($user->isPickedFromAList(false));

        foreach (SpecialisedTypes::all() as $typ) {
            if ($typ instanceof UserRefType) {
                continue;
            }

            self::assertNull($typ->presetFor(true, '17'), $typ->type()->value);
            self::assertNull($typ->presetFor(false, '17'), $typ->type()->value);
        }
    }

    #[Test]
    public function a_user_field_draws_the_name_the_boundary_resolved(): void
    {
        // ⚠️ **[D-649](../../docs/NewConcept/90-decision-log.md):** *im Datensatz die Id, gezeichnet
        // der Name — aufgelöst am Rand.*
        [, $feld] = $this->benutzerfeld(readOnly: true);

        $gezeichnet = $this->mitBenutzern(new FixedUsers('17', ['17' => 'Stefan F.']))->fieldsFor(
            [$feld],
            [$feld->id => TypedValue::ofText('17')],
            Purpose::Display
        )[0];

        self::assertSame(UserRefRenderer::NAME, $gezeichnet->rendererName);
        self::assertStringContainsString('Stefan F.', \Taxmod\WordPress\Draw\Markup::of($gezeichnet->result));
        self::assertStringNotContainsString('>17<', \Taxmod\WordPress\Draw\Markup::of($gezeichnet->result), 'die rohe Id gehört nicht auf den Schirm');
    }

    #[Test]
    public function a_user_id_with_no_name_shows_as_unresolved_and_never_as_a_bare_number(): void
    {
        // ⚠️ *Dieselbe Entscheidung wie beim hängenden Knotenverweis
        // ([D-363](../../docs/NewConcept/90-decision-log.md)): **ein roher Schlüssel auf dem Schirm ist
        // das, was jemand für eine Bedeutung hält.***
        [, $feld] = $this->benutzerfeld(readOnly: true);

        $gezeichnet = $this->mitBenutzern(new FixedUsers('17'))->fieldsFor(
            [$feld],
            [$feld->id => TypedValue::ofText('99')],
            Purpose::Display
        )[0];

        self::assertStringContainsString('taxmod-dangling', \Taxmod\WordPress\Draw\Markup::of($gezeichnet->result));
    }

    #[Test]
    public function the_half_that_would_pick_from_a_list_is_visibly_locked_with_a_reason(): void
    {
        // ⚠️ **Sein eigener Vorbehalt** ([D-650](../../docs/NewConcept/90-decision-log.md)): *«die
        // Liste müsste aber auch aus dem Frontend kommen»* — *also wird sie nicht erfunden, sondern
        // gesperrt gezeigt. Und [D-608](../../docs/NewConcept/90-decision-log.md) verlangt beides:
        // «‹gesperrt› muss sichtbar sein» **und** «muss ne Tooltip-Begründung da sein».*
        [, $feld] = $this->benutzerfeld(readOnly: false);

        $gezeichnet = $this->mitBenutzern(new FixedUsers('17', ['17' => 'Stefan F.']))->fieldsFor(
            [$feld],
            [$feld->id => TypedValue::ofText('17')],
            Purpose::Edit,
            'taxmod_value'
        )[0];

        self::assertStringContainsString('disabled', \Taxmod\WordPress\Draw\Markup::of($gezeichnet->result));
        self::assertStringContainsString('taxmod-locked', \Taxmod\WordPress\Draw\Markup::of($gezeichnet->result));
        self::assertStringContainsString('user-ref-picker-missing', \Taxmod\WordPress\Draw\Markup::of($gezeichnet->result));

        // ⚠️ *Und der gespeicherte Wert geht nicht verloren, weil das Steuerelement nichts schickt —
        // derselbe Verlust, den {@see \Taxmod\Core\Renderer\ColorRenderer} für den Farbwähler beschreibt.*
        self::assertStringContainsString('type="hidden"', \Taxmod\WordPress\Draw\Markup::of($gezeichnet->result));
        self::assertStringContainsString('value="17"', \Taxmod\WordPress\Draw\Markup::of($gezeichnet->result));
    }
    /**
     * ⚠️ **Hier stand «ein Renderer, den niemand registriert hat, ist ein sichtbarer Fehler»** — mit
     * einer gespeicherten Zeichenkette. *Seit Schritt 7 des Bauplans (2026-09-11) weist der Schreiber einen
     * Namen, auf den nichts antwortet, ab ([D-360](../../docs/NewConcept/90-decision-log.md)); was bleiben
     * kann, ist ein Einstellungsobjekt, dessen Klasse mit einem Plugin verschwand.* `INFERRED`: *ein
     * solches Objekt zeichnet nichts Eigenes — der Typstandard gilt, und nichts fällt auf den Rückfall.*
     */
    #[Test]
    public function a_renderer_whose_class_is_gone_draws_with_the_type_default(): void
    {
        $part     = $this->thing('Part');
        $int      = $this->type('int');
        $relation = $this->editor->addField($part->id, $int->id, 'count');
        $objekt   = $this->settings->addObject(\Taxmod\Core\Model\Setting\SettingsObject::create('Gone\\Plugin\\Renderer'));
        $this->settings->addValue(\Taxmod\Core\Model\Setting\SettingsValue::objectAtNode($int->id, \Taxmod\Core\Model\NodeClass\NodeAttributes::class, 'renderer', $objekt->id));
        $this->neuZeichnen();

        $fields = $this->rendering->fieldsFor([$relation], [], Purpose::Display, 'v');

        self::assertNotSame(PlainRenderer::NAME, $fields[0]->rendererName);
        self::assertStringNotContainsString('taxmod-no-renderer', \Taxmod\WordPress\Draw\Markup::of($fields[0]->result));
    }

    /** ⚠️ *Seine Form (D-751): am Vater erklärt, am Kind die Kette «Vater → Kat 1 → …», ohne das Kind — mit Schalter auch mit ihm.* */
    #[Test]
    public function a_path_field_shows_the_chain_from_the_declaring_node_down_and_is_read_only(): void
    {
        $software = $this->thing('Software');
        $os       = $this->editor->createNode('OS', $software->id);
        $dos      = $this->editor->createNode('DOS', $os->id);
        $weg      = $this->editor->addField($software->id, $this->type('Path')->id, 'weg');

        $amKind = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($dos, [$weg], [], Purpose::Edit, 'v'));

        self::assertStringContainsString('Software → OS', $amKind);
        self::assertStringNotContainsString('Software → OS → DOS', $amKind, 'das Kind selbst steht nicht in der Kette');
        self::assertStringContainsString('taxmod-read-only', $amKind, 'nie eingebbar');

        $amVater = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($software, [$weg], [], Purpose::Display));

        self::assertStringNotContainsString('→', $amVater, 'am erklärenden Knoten ist der Weg leer');
    }

    /** ⚠️ *D-999: «Webseite» und «Datei» sagen, was sie sind — der Feldname ist der Linktext, die Art wird nicht getippt.* */
    #[Test]
    public function a_media_field_may_show_its_own_name_as_link_text(): void
    {
        $quelle   = $this->thing('Quelle');
        $medium   = $this->type('Media');
        $webseite = $this->editor->addField($quelle->id, $medium->id, 'Webseite');
        $datei    = $this->editor->addField($quelle->id, $medium->id, 'Datei');
        $werte    = [$webseite->id => TypedValue::ofText('https://example.com/gerber.zip'), $datei->id => TypedValue::ofText('https://example.org/kopie.zip')];

        $vorher = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($quelle, [$webseite, $datei], $werte, Purpose::Display));

        self::assertStringContainsString('>gerber (ZIP)<', $vorher, 'ohne Einstellung die aus der Adresse gerechnete Beschreibung');

        $this->einstellung($webseite, \Taxmod\Core\Model\Type\MediaType::NAME_AS_LINK_TEXT, TypedValue::ofBool(true));

        $nachher = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($quelle, [$webseite, $datei], $werte, Purpose::Display));

        self::assertMatchesRegularExpression('~href="https://example\.com/gerber\.zip"[^>]*>Webseite</a>~', $nachher, 'der Feldname ist der Linktext');
        self::assertStringContainsString('>kopie (ZIP)<', $nachher, 'an der Verwendungsstelle eingestellt: das andere Feld bleibt, wie es war');

        $this->einstellung($datei, \Taxmod\Core\Model\Type\MediaType::NAME_AS_LINK_TEXT, TypedValue::ofBool(true));

        self::assertMatchesRegularExpression('~href="https://example\.org/kopie\.zip"[^>]*>Datei</a>~', \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($quelle, [$webseite, $datei], $werte, Purpose::Display)));
    }

    #[Test]
    public function with_node_appends_the_node_itself_to_the_path(): void
    {
        $software = $this->thing('Software');
        $os       = $this->editor->createNode('OS', $software->id);
        $dos      = $this->editor->createNode('DOS', $os->id);
        $weg      = $this->editor->addField($software->id, $this->type('Path')->id, 'weg');

        $this->einstellung($weg, \Taxmod\Core\Model\Type\PathType::WITH_NODE, TypedValue::ofBool(true));

        $amKind = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($dos, [$weg], [], Purpose::Display));

        self::assertStringContainsString('Software → OS → DOS', $amKind);
    }

    /** ⚠️ *D-753: Hersteller und Nachfolger waren gespeichert und nicht zu sehen. Die Zusammenfassung nimmt die gewählten Felder des Ziels.* */
    #[Test]
    public function a_summary_shows_the_chosen_fields_of_the_referenced_record_and_the_edge_may_override(): void
    {
        $hersteller = $this->thing('Hersteller');
        $name       = $this->editor->addField($hersteller->id, $this->type('Text')->id, 'name');
        $land       = $this->editor->addField($hersteller->id, $this->type('Text')->id, 'land');
        $os         = $this->thing('OS');
        $wer        = $this->editor->addField($os->id, $hersteller->id, 'wer', RelationKind::Aggregation);

        $satzId = $this->records->add(new NodeRecord(0, $hersteller->id, 1, '2026-09-12 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($satzId, $name->id, TypedValue::ofText('Microsoft')));
        $this->records->putValue(RelationRecord::direct($satzId, $land->id, TypedValue::ofText('USA')));

        // ⚠️ *Keine Wahl an der Kante: ein Satzverweis zeigt seine Zusammenfassung von selbst (D-753, berichtigt).*
        $editor = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry());
        $editor->setMembers($hersteller, SummaryRenderer::FIELDS, [$name->id, $land->id]);
        $this->neuZeichnen();

        $gezeigt = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($os, [$wer], [$wer->id => TypedValue::ofRecordReference($satzId)], Purpose::Display));

        self::assertStringContainsString('Microsoft · USA', $gezeigt, 'die Felder des Knotens, in ihrer Reihenfolge');

        // ⚠️ *Neu gewählt in anderer Reihenfolge: die Wahl ordnet die Liste (D-1194).*
        $editor->setMembers($hersteller, SummaryRenderer::FIELDS, [$land->id, $name->id]);
        $this->neuZeichnen();

        self::assertStringContainsString('USA · Microsoft', \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($os, [$wer], [$wer->id => TypedValue::ofRecordReference($satzId)], Purpose::Display)), 'die Reihenfolge der Wahl');
        $editor->setMembers($hersteller, SummaryRenderer::FIELDS, [$name->id, $land->id]);
        $this->neuZeichnen();

        // ⚠️ *An der Kante überschrieben: nur das Land.*
        $editor->setMembers($hersteller, SummaryRenderer::FIELDS, [$land->id], $wer);
        $this->neuZeichnen();

        $anDerKante = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($os, [$wer], [$wer->id => TypedValue::ofRecordReference($satzId)], Purpose::Display));

        self::assertStringContainsString('>USA<', $anDerKante);
        self::assertStringNotContainsString('Microsoft', $anDerKante);

        $bearbeiten = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($os, [$wer], [$wer->id => TypedValue::ofRecordReference($satzId)], Purpose::Edit, 'v'));

        // ⚠️ *Seit D-791 ein Dialog mit Baum und Auswahlknöpfen statt eines Auswahlfelds — geprüft wird derselbe gewählte Satz.*
        self::assertStringContainsString('<input type="radio" name="v[' . $wer->id . ']"', $bearbeiten, 'beim Bearbeiten eine Auswahl über die Sätze des Ziels');
        self::assertMatchesRegularExpression('/value="' . $satzId . '" checked[^>]*> USA</', $bearbeiten);
    }

    /** ⚠️ *D-954 Regel 4: ein Bauteil ohne eindeutigen Namen nennt seine Art — das zusammengesetzte Feld in seiner eigenen Feldwahl steht für den Namen des Knotens.* */
    #[Test]
    public function a_composed_field_naming_itself_shows_the_name_of_the_node(): void
    {
        // *Der Schreiber fragt erst, ob es den Typ «Zusammenfassung» gibt.*
        $this->typeNodes->remember(\Taxmod\Core\Model\SimpleType::Summary, $this->lookalike('Summary')->id);
        $sockel      = $this->thing('IC-Sockel');
        $text        = $this->type('Text');
        $bezeichnung = $this->editor->addField($sockel->id, $text->id, 'Bezeichnung');
        $bauform     = $this->editor->addField($sockel->id, $text->id, 'Bauform');

        $satzId = $this->records->add(new NodeRecord(0, $sockel->id, 1, '2026-10-21 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($satzId, $bauform->id, TypedValue::ofText('DIP-14')));

        $editor = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry());
        $editor->setMembers($sockel, SummaryRenderer::FIELDS, [$bezeichnung->id, $bauform->id], $bezeichnung);
        $this->neuZeichnen();

        $daten   = new DataEntry($this->records, $this->relations, $this->nodes, $this->framework, new \Taxmod\Tests\Core\Fake\FixedClock(), new \Taxmod\Tests\Core\Fake\RecordedChanges());
        $schreib = new \Taxmod\Core\Service\SummaryWriter($this->records, $this->relations, $this->nodes, $this->framework, $this->typeNodes, $this->rendering, $daten);

        self::assertSame([$bezeichnung->id, $bauform->id], $this->rendering->zusammensetzungAn($bezeichnung, $sockel->id), 'die Feldwahl am Feld');
        self::assertSame(1, $schreib->refresh([$satzId]));

        $steht = '';

        foreach ($this->records->valuesOf($satzId) as $zeile) {
            if ($zeile->relationId === $bezeichnung->id) {
                $steht = (string) $zeile->value->text;
            }
        }

        self::assertSame('IC-Sockel · DIP-14', $steht);
    }

    /** D-1478: a variant is named after its parent plus the words of its own «Je Variante» fields; a parent's change renames it. */
    #[Test]
    public function a_variant_is_named_after_its_parent_and_its_own_values(): void
    {
        $this->typeNodes->remember(\Taxmod\Core\Model\SimpleType::Summary, $this->lookalike('Summary')->id);
        $display     = $this->thing('Display');
        $text        = $this->type('Text');
        $bezeichnung = $this->editor->addField($display->id, $text->id, 'Bezeichnung');
        $controller  = $this->editor->addField($display->id, $text->id, 'Controller');
        $farbe       = $this->editor->addField($display->id, $text->id, 'Farbe');
        $vonFeld     = $this->editor->addField($display->id, $display->id, 'Variante von', RelationKind::Aggregation);

        $vater   = $this->records->add(new NodeRecord(0, $display->id, 1, '2026-11-19 08:00:00', RecordType::User));
        $weiss   = $this->records->add(new NodeRecord(0, $display->id, 1, '2026-11-19 08:00:00', RecordType::User));
        $einfach = $this->records->add(new NodeRecord(0, $display->id, 1, '2026-11-19 08:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($vater, $controller->id, TypedValue::ofText('SSD1306')));
        $this->records->putValue(RelationRecord::direct($weiss, $farbe->id, TypedValue::ofText('weiß')));
        $this->records->putValue(RelationRecord::direct($weiss, $vonFeld->id, TypedValue::ofRecordReference($vater)));
        $this->records->putValue(RelationRecord::direct($einfach, $vonFeld->id, TypedValue::ofRecordReference($vater)));

        $editor = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry());
        $editor->setMembers($display, SummaryRenderer::FIELDS, [$controller->id], $bezeichnung);
        $this->neuZeichnen();

        $addons = new class ([$vonFeld->id => ['variant_of'], $farbe->id => ['variant']]) implements \Taxmod\Core\Port\FieldAddons {
            /** @param array<int, list<string>> $names */
            public function __construct(private readonly array $names)
            {
            }

            public function addonNamesAt(array $relations): array
            {
                return array_intersect_key($this->names, array_flip(array_map(static fn ($r): int => $r->id, $relations)));
            }
        };
        $daten   = new DataEntry($this->records, $this->relations, $this->nodes, $this->framework, new \Taxmod\Tests\Core\Fake\FixedClock(), new \Taxmod\Tests\Core\Fake\RecordedChanges(), null, $addons);
        $schreib = new \Taxmod\Core\Service\SummaryWriter($this->records, $this->relations, $this->nodes, $this->framework, $this->typeNodes, $this->rendering, $daten);
        $name    = function (int $satz) use ($bezeichnung): string {
            foreach ($this->records->valuesOf($satz) as $zeile) {
                if ($zeile->relationId === $bezeichnung->id) {
                    return (string) $zeile->value->text;
                }
            }

            return '';
        };

        $schreib->refresh([$vater]);

        self::assertSame('SSD1306', $name($vater));
        self::assertSame('SSD1306 · weiß', $name($weiss), 'parent name plus its own colour');
        self::assertSame('SSD1306', $name($einfach), 'a variant without own words carries the parent name');
    }

    /**
     * Live 23.12.2026: a node whose name rule composes «Bezeichnung» is named by it in every picker — its own word list does not
     * name the maker twice or drop the version.
     */
    #[Test]
    public function a_composed_name_is_the_word_of_its_records(): void
    {
        $cpu         = $this->thing('CPU');
        $text        = $this->type('Text');
        $bezeichnung = $this->editor->addField($cpu->id, $text->id, 'Bezeichnung');
        $hersteller  = $this->editor->addField($cpu->id, $text->id, 'Hersteller');
        $typ         = $this->editor->addField($cpu->id, $text->id, 'Typ');
        $version     = $this->editor->addField($cpu->id, $text->id, 'Version');

        $satz = $this->records->add(new NodeRecord(0, $cpu->id, 1, '2026-12-23 15:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($satz, $bezeichnung->id, TypedValue::ofText('Intel 80386 · V1.3')));
        $this->records->putValue(RelationRecord::direct($satz, $hersteller->id, TypedValue::ofText('Intel')));
        $this->records->putValue(RelationRecord::direct($satz, $typ->id, TypedValue::ofText('80386')));
        $this->records->putValue(RelationRecord::direct($satz, $version->id, TypedValue::ofText('V1.3')));

        $editor = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry());
        $editor->setMembers($cpu, SummaryRenderer::FIELDS, [$hersteller->id, $typ->id, $version->id], $bezeichnung);
        $editor->setMembers($cpu, SummaryRenderer::FIELDS, [$hersteller->id, $bezeichnung->id]);
        $this->neuZeichnen();

        $feld  = \Taxmod\Core\Model\Relation::attribute(99, $cpu->id, $cpu->id, RelationKind::Aggregation, 'search', 0);
        $texte = $this->rendering->summaryTextsOf([['relation' => $feld, 'records' => [$satz]]])[99] ?? [];

        self::assertSame('Intel 80386 · V1.3', $texte[$satz] ?? null, 'the stored name, not maker twice or without its version');

        $gewaehlt = $this->rendering->summaryTextsOf([['relation' => $feld, 'records' => [$satz], 'fields' => [$typ->id]]])[99] ?? [];
        self::assertSame('80386', $gewaehlt[$satz] ?? null, 'a choice of fields at the edge still holds');
    }

    /** D-1478: «Als Varianten zusammenfassen» — a new parent takes the shared values, a difference outside «Je Variante» refuses. */
    #[Test]
    public function records_become_variants_of_a_new_parent_with_their_shared_values(): void
    {
        $this->typeNodes->remember(\Taxmod\Core\Model\SimpleType::Summary, $this->lookalike('Summary')->id);
        $display     = $this->thing('Display');
        $text        = $this->type('Text');
        $bezeichnung = $this->editor->addField($display->id, $text->id, 'Bezeichnung');
        $controller  = $this->editor->addField($display->id, $text->id, 'Controller');
        $farbe       = $this->editor->addField($display->id, $text->id, 'Farbe');
        $vonFeld     = $this->editor->addField($display->id, $display->id, 'Variante von', RelationKind::Aggregation);
        $satz        = function (array $werte) use ($display): int {
            $id = $this->records->add(new NodeRecord(0, $display->id, 1, '2026-11-19 08:00:00', RecordType::User));

            foreach ($werte as $feld => $wert) {
                $this->records->putValue(RelationRecord::direct($id, $feld, TypedValue::ofText($wert)));
            }

            return $id;
        };
        $blau  = $satz([$controller->id => 'SSD1306', $farbe->id => 'blau', $bezeichnung->id => 'SSD1306 blau']);
        $weiss = $satz([$controller->id => 'SSD1306', $farbe->id => 'weiß', $bezeichnung->id => 'SSD1306 weiß']);
        $leer  = $satz([$controller->id => 'SSD1306', $farbe->id => 'gelb']);
        $ohne  = $satz([$farbe->id => 'grün']);
        $fremd = $satz([$controller->id => 'SH1106']);

        $editor = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry());
        $editor->setMembers($display, SummaryRenderer::FIELDS, [$controller->id], $bezeichnung);
        $this->neuZeichnen();

        $addons = new class ([$vonFeld->id => ['variant_of'], $farbe->id => ['variant']]) implements \Taxmod\Core\Port\FieldAddons {
            /** @param array<int, list<string>> $names */
            public function __construct(private readonly array $names)
            {
            }

            public function addonNamesAt(array $relations): array
            {
                return array_intersect_key($this->names, array_flip(array_map(static fn ($r): int => $r->id, $relations)));
            }
        };
        $daten = new DataEntry($this->records, $this->relations, $this->nodes, $this->framework, new \Taxmod\Tests\Core\Fake\FixedClock(), new \Taxmod\Tests\Core\Fake\RecordedChanges(), null, $addons);
        $macher = new \Taxmod\Core\Service\VariantMaker($daten, $this->relations, $this->nodes, $this->framework, $this->typeNodes, $this->rendering);
        $wert   = function (int $id, int $feld): ?string {
            foreach ($this->records->valuesOf($id) as $zeile) {
                if ($zeile->relationId === $feld) {
                    return (string) ($zeile->value->text ?? $zeile->value->reference);
                }
            }

            return null;
        };

        try {
            $macher->make([$blau, $fremd]);
            self::fail('a different controller is refused');
        } catch (\Taxmod\Core\Exception\NotYetStorable $e) {
            self::assertStringContainsString('«Controller» differs between #' . $blau . ' and #' . $fremd, $e->getMessage());
        }

        try {
            $macher->make([$blau, $ohne]);
            self::fail('an empty controller beside a filled one is refused, not inherited');
        } catch (\Taxmod\Core\Exception\NotYetStorable $e) {
            self::assertStringContainsString('«Controller» is filled at #' . $blau . ' and empty at #' . $ohne, $e->getMessage());
        }

        $vater = $macher->make([$blau, $weiss, $leer]);

        self::assertSame('SSD1306', $wert($vater, $controller->id), 'the parent takes the shared value');
        self::assertNull($wert($vater, $farbe->id), 'a «Je Variante» value stays with the variant');
        self::assertNull($wert($blau, $controller->id), 'cleared at the variant, it is read from the parent');
        self::assertSame('blau', $wert($blau, $farbe->id));
        self::assertSame((string) $vater, $wert($leer, $vonFeld->id));

        $this->expectException(\Taxmod\Core\Exception\NotYetStorable::class);
        $macher->make([$blau]);
    }

    /** D-1481: a quantity is a part of its own in each record — the same content is shared, a different one differs. */
    #[Test]
    public function quantities_with_the_same_content_are_shared_by_the_parent(): void
    {
        $this->typeNodes->remember(\Taxmod\Core\Model\SimpleType::Summary, $this->lookalike('Summary')->id);
        $decimal   = $this->type('Decimal');
        $text      = $this->type('Text');
        $laenge    = $this->editor->createNode('Länge', $this->branchRoot['compositions']->id, \Taxmod\Core\Model\NodeClass\UnitValue::class);
        $zahl      = $this->editor->addField($laenge->id, $decimal->id, 'zahl');
        $display   = $this->thing('Display');
        $diagonale = $this->editor->addField($display->id, $laenge->id, 'Diagonale');
        $farbe     = $this->editor->addField($display->id, $text->id, 'Farbe');
        $vonFeld   = $this->editor->addField($display->id, $display->id, 'Variante von', RelationKind::Aggregation);
        $satz      = function (string $zoll, string $f) use ($display, $laenge, $zahl, $diagonale, $farbe): int {
            $id   = $this->records->add(new NodeRecord(0, $display->id, 1, '2026-11-19 08:00:00', RecordType::User));
            $teil = $this->records->add(new NodeRecord(0, $laenge->id, 1, '2026-11-19 08:00:00', RecordType::User));
            $this->records->putValue(RelationRecord::direct($teil, $zahl->id, TypedValue::ofText($zoll)));
            $this->records->putValue(RelationRecord::direct($id, $diagonale->id, TypedValue::ofRecordReference($teil)));
            $this->records->putValue(RelationRecord::direct($id, $farbe->id, TypedValue::ofText($f)));

            return $id;
        };
        $blau   = $satz('0,91', 'blau');
        $weiss  = $satz('0,91', 'weiß');
        $gross  = $satz('0,96', 'blau');
        $addons = new class ([$vonFeld->id => ['variant_of'], $farbe->id => ['variant']]) implements \Taxmod\Core\Port\FieldAddons {
            /** @param array<int, list<string>> $names */
            public function __construct(private readonly array $names)
            {
            }

            public function addonNamesAt(array $relations): array
            {
                return array_intersect_key($this->names, array_flip(array_map(static fn ($r): int => $r->id, $relations)));
            }
        };
        $daten  = new DataEntry($this->records, $this->relations, $this->nodes, $this->framework, new \Taxmod\Tests\Core\Fake\FixedClock(), new \Taxmod\Tests\Core\Fake\RecordedChanges(), null, $addons);
        $macher = new \Taxmod\Core\Service\VariantMaker($daten, $this->relations, $this->nodes, $this->framework, $this->typeNodes, $this->rendering);
        $teilAn = function (int $id) use ($diagonale): ?int {
            foreach ($this->records->valuesOf($id) as $zeile) {
                if ($zeile->relationId === $diagonale->id) {
                    return $zeile->value->reference;
                }
            }

            return null;
        };

        try {
            $macher->make([$blau, $gross]);
            self::fail('a different diagonal is refused');
        } catch (\Taxmod\Core\Exception\NotYetStorable $e) {
            self::assertStringContainsString('«Diagonale» differs', $e->getMessage());
        }

        $altBlau = $teilAn($blau);
        $vater   = $macher->make([$blau, $weiss]);
        $neu     = $teilAn($vater);

        self::assertNotNull($neu, 'the parent holds a diagonal of its own');
        self::assertNotSame($altBlau, $neu, 'a copy, not the variant\'s part');
        self::assertSame(['"0,91"'], array_map(static fn ($z): string => (string) json_encode($z->value->rawValue()), $this->records->valuesOf((int) $neu)));
        self::assertNull($teilAn($blau), 'the variant\'s own copy went');
        self::assertNull($this->records->find((int) $altBlau), 'and its part with it');
    }

    /** D-1480: a doubled record merged — pointers repointed, a module's own record to the trash, nothing of from's own lost silently. */
    #[Test]
    public function a_doubled_record_is_merged_and_nothing_of_its_own_is_lost(): void
    {
        $this->typeNodes->remember(\Taxmod\Core\Model\SimpleType::Summary, $this->lookalike('Summary')->id);
        $display    = $this->thing('Display');
        $text       = $this->type('Text');
        $controller = $this->editor->addField($display->id, $text->id, 'Controller');
        $farbe      = $this->editor->addField($display->id, $text->id, 'Farbe');
        $kauf       = $this->thing('Kauf');
        $wovon      = $this->editor->addField($kauf->id, $display->id, 'Material', RelationKind::Aggregation);
        $lager      = $this->thing('Lager');
        $furWas     = $this->editor->addField($lager->id, $display->id, 'Material', RelationKind::Aggregation);
        $satz       = function (int $node, array $werte) {
            $id = $this->records->add(new NodeRecord(0, $node, 1, '2026-11-19 08:00:00', RecordType::User));

            foreach ($werte as $feld => $wert) {
                $this->records->putValue(RelationRecord::direct($id, $feld, is_int($wert) ? TypedValue::ofRecordReference($wert) : TypedValue::ofText($wert)));
            }

            return $id;
        };
        $bleibt  = $satz($display->id, [$controller->id => 'PCD8544']);
        $doppelt = $satz($display->id, [$controller->id => 'PCD8544']);
        $rot     = $satz($display->id, [$farbe->id => 'rot']);
        $k1      = $satz($kauf->id, [$wovon->id => $doppelt]);
        $lBleibt = $satz($lager->id, [$furWas->id => $bleibt]);
        $lWeg    = $satz($lager->id, [$furWas->id => $doppelt]);
        $this->neuZeichnen();

        $modul = new class ($lWeg) implements \Taxmod\Core\Port\RecordMergeParticipant {
            public string $veto = '';

            public function __construct(private readonly int $weg)
            {
            }

            public function onMerge(int $from, int $into): array
            {
                return $this->veto !== '' ? ['veto' => $this->veto] : ['trash' => [$this->weg]];
            }
        };
        $buch   = new \Taxmod\Tests\Core\Fake\RecordedChanges();
        $daten  = new DataEntry($this->records, $this->relations, $this->nodes, $this->framework, new \Taxmod\Tests\Core\Fake\FixedClock(), $buch);
        $merger = new \Taxmod\Core\Service\RecordMerger($this->records, $daten, $this->relations, $this->nodes, $this->framework, $this->typeNodes, $this->rendering, $buch, [$modul]);

        try {
            $merger->merge($rot, $bleibt);
            self::fail('a colour #bleibt lacks is refused');
        } catch (\Taxmod\Core\Exception\NotYetStorable $e) {
            self::assertStringContainsString('«Farbe»', $e->getMessage());
        }

        $modul->veto = 'Mindestbestand differs';

        try {
            $merger->merge($doppelt, $bleibt);
            self::fail('a module veto refuses');
        } catch (\Taxmod\Core\Exception\NotYetStorable $e) {
            self::assertStringContainsString('Mindestbestand differs', $e->getMessage());
        }

        $modul->veto = '';
        $antwort     = $merger->merge($doppelt, $bleibt);
        $zeigt       = function (int $id, int $feld): ?int {
            foreach ($this->records->valuesOf($id) as $zeile) {
                if ($zeile->relationId === $feld) {
                    return $zeile->value->reference;
                }
            }

            return null;
        };

        self::assertSame($bleibt, $zeigt($k1, $wovon->id), 'the purchase points at the record that stays');
        self::assertSame([$wovon->id => 1], $antwort['moved']);
        self::assertSame([$lWeg, $doppelt], $antwort['trashed']);
        self::assertNull($this->records->find($doppelt), 'the double went to the trash');
        self::assertNull($this->records->find($lWeg), 'its stock record went with it');
        self::assertSame($bleibt, $zeigt($lBleibt, $furWas->id));
    }

    /** ⚠️ *D-999: die Feldwahl eines Wählers an einer Aggregation setzt nichts zusammen — sonst stand «Gerber» als Text in den Quellen einer Quelle.* */
    #[Test]
    public function a_field_choice_at_an_aggregation_is_a_chooser_not_a_composition(): void
    {
        $this->typeNodes->remember(\Taxmod\Core\Model\SimpleType::Summary, $this->lookalike('Summary')->id);
        $quelle    = $this->thing('Quelle');
        $kategorie = $this->editor->addField($quelle->id, $this->type('Text')->id, 'Kategorie');
        $quellen   = $this->editor->addField($quelle->id, $quelle->id, 'Quellen', RelationKind::Aggregation);

        $satzId = $this->records->add(new NodeRecord(0, $quelle->id, 1, '2026-10-28 14:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($satzId, $kategorie->id, TypedValue::ofText('Gerber')));

        $editor = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry());
        $editor->setMembers($quelle, SummaryRenderer::FIELDS, [$kategorie->id], $quellen);
        $this->neuZeichnen();

        $daten   = new DataEntry($this->records, $this->relations, $this->nodes, $this->framework, new \Taxmod\Tests\Core\Fake\FixedClock(), new \Taxmod\Tests\Core\Fake\RecordedChanges());
        $schreib = new \Taxmod\Core\Service\SummaryWriter($this->records, $this->relations, $this->nodes, $this->framework, $this->typeNodes, $this->rendering, $daten);

        self::assertSame([], $this->rendering->zusammensetzungAn($quellen, $quelle->id));
        self::assertSame(0, $schreib->refresh([$satzId]), 'nothing written into the list of sources');
    }

    /** ⚠️ *D-1078: «quellen sind nicht wirklich auswählbar da wird nur die beitragsnummer gezeigt suchen geht auch nicht».* */
    #[Test]
    public function a_list_of_sources_offers_names_and_a_searchable_dialog(): void
    {
        $text        = $this->type('Text');
        $quelle      = $this->thing('Quelle');
        $bezeichnung = $this->editor->addField($quelle->id, $text->id, 'Bezeichnung');
        $kategorie   = $this->editor->addField($quelle->id, $text->id, 'Kategorie');
        $material    = $this->thing('Material');
        $quellen     = $this->editor->addField($material->id, $quelle->id, 'Quellen', RelationKind::Aggregation);
        $quellen     = $this->editor->setMultiplicity($material->id, $quellen->id, \Taxmod\Core\Model\Multiplicity::ZeroToMany);

        $ohne  = $this->records->add(new NodeRecord(0, $quelle->id, 1, '2026-11-01 10:00:00', RecordType::User));
        $blatt = $this->records->add(new NodeRecord(0, $quelle->id, 1, '2026-11-01 10:00:00', RecordType::User));
        $noch  = $this->records->add(new NodeRecord(0, $quelle->id, 1, '2026-11-01 10:00:00', RecordType::User));
        $gerb  = $this->records->add(new NodeRecord(0, $quelle->id, 1, '2026-11-01 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($ohne, $bezeichnung->id, TypedValue::ofText('github.com: v1.1')));
        $this->records->putValue(RelationRecord::direct($blatt, $bezeichnung->id, TypedValue::ofText('LM7805 datasheet')));
        $this->records->putValue(RelationRecord::direct($blatt, $kategorie->id, TypedValue::ofText('Datenblatt')));
        $this->records->putValue(RelationRecord::direct($noch, $bezeichnung->id, TypedValue::ofText('NE555 datasheet')));
        $this->records->putValue(RelationRecord::direct($noch, $kategorie->id, TypedValue::ofText('Datenblatt')));
        $this->records->putValue(RelationRecord::direct($gerb, $bezeichnung->id, TypedValue::ofText('voltage-blaster-gerber')));
        $this->records->putValue(RelationRecord::direct($gerb, $kategorie->id, TypedValue::ofText('Gerber')));

        $editor = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry());
        $editor->setMembers($quelle, SummaryRenderer::FIELDS, [$kategorie->id], $quellen);
        $this->neuZeichnen();

        $satz = $this->records->add(new NodeRecord(0, $material->id, 1, '2026-11-01 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($satz, $quellen->id, TypedValue::ofRecordReference($ohne), '', 0));

        $rendering = $this->rendering->withPartActs('Add row', 'Remove this row')->withDialogWords('OK', 'Cancel', 'Tree', search: 'Search');
        $html      = \Taxmod\WordPress\Draw\Markup::of($rendering->nodeAsForm($material, [$quellen], [], Purpose::Edit, 'v[' . $satz . ']', recordParts: $rendering->partsOfRecord($satz, [$quellen]), recordId: $satz));

        self::assertStringContainsString('taxmod-ref-rows', $html);
        self::assertStringContainsString('>github.com: v1.1</option>', $html, 'ohne Kategorie der Name statt «#' . $ohne . '»');
        self::assertStringContainsString('>LM7805 datasheet · Datenblatt</option>', $html, 'gleiche Kategorie: Name vorn');
        self::assertStringContainsString('>Gerber</option>', $html, 'ein eindeutiges Wort bleibt');
        self::assertStringNotContainsString('>#' . $ohne . '<', $html);
        self::assertStringContainsString('taxmod-ref-take', $html, 'der Satzdialog an der Liste');
        self::assertStringContainsString('class="taxmod-record-search"', $html, 'mit Suchfeld');
        self::assertMatchesRegularExpression('/data-taxmod-search="[^"]*ne555[^"]*"><input type="checkbox" class="taxmod-ref-check" value="' . $noch . '">/', $html, 'gesucht wird auch im Namen');
        self::assertDoesNotMatchRegularExpression('/class="taxmod-ref-check"[^>]*name=/', $html, 'Haken werden nicht geschickt');
    }

    /** Stefan 28.12. («Großbrief vom Maxi nicht unterscheiden»): a module's words follow each offered record and each one chosen. */
    #[Test]
    public function a_module_adds_words_to_the_records_a_choice_offers(): void
    {
        $text        = $this->type('Text');
        $versandart  = $this->thing('Versandart');
        $bezeichnung = $this->editor->addField($versandart->id, $text->id, 'Bezeichnung');
        $angebot     = $this->thing('Angebot');
        $arten       = $this->editor->addField($angebot->id, $versandart->id, 'Versandarten', RelationKind::Aggregation);
        $arten       = $this->editor->setMultiplicity($angebot->id, $arten->id, \Taxmod\Core\Model\Multiplicity::ZeroToMany);
        $gross       = $this->records->add(new NodeRecord(0, $versandart->id, 1, '2026-12-28 20:00:00', RecordType::User));
        $maxi        = $this->records->add(new NodeRecord(0, $versandart->id, 1, '2026-12-28 20:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($gross, $bezeichnung->id, TypedValue::ofText('Brief Groß')));
        $this->records->putValue(RelationRecord::direct($maxi, $bezeichnung->id, TypedValue::ofText('Brief Maxi')));
        $this->neuZeichnen();

        $satz = $this->records->add(new NodeRecord(0, $angebot->id, 1, '2026-12-28 20:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($satz, $arten->id, TypedValue::ofRecordReference($gross), '', 0));

        $gefragt   = [];
        $rendering = $this->rendering->withPartActs('Add row', 'Remove this row')->withDialogWords('OK', 'Cancel', 'Tree', search: 'Search')
            ->withOfferWords(static function (int $knoten, array $saetze) use (&$gefragt, $versandart, $gross): array {
                $gefragt[] = $knoten;

                return $knoten === $versandart->id ? [$gross => '1,80 € · bis 35,3 × 25 × 2 cm, 500 g'] : [];
            });
        $html      = \Taxmod\WordPress\Draw\Markup::of($rendering->nodeAsForm($angebot, [$arten], [], Purpose::Edit, 'v[' . $satz . ']', recordParts: $rendering->partsOfRecord($satz, [$arten]), recordId: $satz));

        self::assertStringContainsString('>Brief Groß · 1,80 € · bis 35,3 × 25 × 2 cm, 500 g</option>', $html);
        self::assertStringContainsString('>Brief Maxi</option>', $html, 'without words the record keeps its own');
        self::assertContains($versandart->id, $gefragt, 'asked with the target node');
    }

    /** Stefan 22.12. («versandart + macht nix»): a list of record references whose target is still empty stays a record chooser. */
    #[Test]
    public function a_list_of_references_to_an_empty_node_stays_a_record_chooser(): void
    {
        $versandart = $this->thing('Versandart');
        $this->editor->addField($versandart->id, $this->type('Text')->id, 'Bezeichnung');
        $angebot    = $this->thing('Angebot');
        $arten      = $this->editor->addField($angebot->id, $versandart->id, 'Versandarten', RelationKind::Aggregation);
        $arten      = $this->editor->setMultiplicity($angebot->id, $arten->id, \Taxmod\Core\Model\Multiplicity::ZeroToMany);
        $satz       = $this->records->add(new NodeRecord(0, $angebot->id, 1, '2026-12-22 11:00:00', RecordType::User));

        $rendering = $this->rendering->withPartActs('Add row', 'Remove this row')->withDialogWords('OK', 'Cancel', 'Tree', search: 'Search')
            ->withRecordCreation(static fn (int $knoten): string => 'https://example.test/create?node=' . $knoten, 'Add a new record here', 'New here …', 'Create «%s»');
        $html      = \Taxmod\WordPress\Draw\Markup::of($rendering->nodeAsForm($angebot, [$arten], [], Purpose::Edit, 'v[' . $satz . ']', recordParts: $rendering->partsOfRecord($satz, [$arten]), recordId: $satz));

        self::assertStringContainsString('taxmod-ref-rows', $html, 'the rows of a reference list, not a free text field');
        self::assertStringNotContainsString('taxmod-value-new', $html);
        self::assertStringContainsString('https://example.test/create?node=' . $versandart->id, $html, 'the «+» leads to where a record of the target is made');
    }

    /** Stefan 22.12. («Ich kann keine Versandart wählen», «Plus legt nur eine neue Zeile an»): nothing to choose → say so, «+» creates. */
    #[Test]
    public function a_list_of_references_to_an_empty_node_says_there_is_nothing_yet(): void
    {
        $versandart = $this->thing('Versandart');
        $this->editor->addField($versandart->id, $this->type('Text')->id, 'Bezeichnung');
        $angebot    = $this->thing('Angebot');
        $arten      = $this->editor->addField($angebot->id, $versandart->id, 'Versandarten', RelationKind::Aggregation);
        $arten      = $this->editor->setMultiplicity($angebot->id, $arten->id, \Taxmod\Core\Model\Multiplicity::ZeroToMany);
        $satz       = $this->records->add(new NodeRecord(0, $angebot->id, 1, '2026-12-22 11:00:00', RecordType::User));

        $rendering = $this->rendering->withPartActs('Add row', 'Remove this row')->withDialogWords('OK', 'Cancel', 'Tree', search: 'Search')
            ->withRecordCreation(static fn (int $knoten): string => 'https://example.test/create?node=' . $knoten, 'Add a new record here', 'New here …', 'Create «%s»', '', 'No «%s» yet to choose from.');
        $html      = \Taxmod\WordPress\Draw\Markup::of($rendering->nodeAsForm($angebot, [$arten], [], Purpose::Edit, 'v[' . $satz . ']', recordParts: $rendering->partsOfRecord($satz, [$arten]), recordId: $satz));

        self::assertStringContainsString('No «Versandarten» yet to choose from.', $html);
        self::assertStringContainsString('taxmod-ref-none', $html);
        self::assertStringNotContainsString('taxmod-ref-row"', $html, 'no grey empty line whose «+» only adds another');
        self::assertStringContainsString('href="https://example.test/create?node=' . $versandart->id . '"', $html, 'the «+» leads to where one is made');
        self::assertStringContainsString('name="v[' . $satz . '][' . $arten->id . '][values][]" value=""', $html, 'the field is still sent, empty');
    }

    /** ⚠️ *D-966: «dann müsste man mit dem tageskurs den euro betrag errechnen».* */
    #[Test]
    public function an_amount_in_a_foreign_currency_shows_the_euro_amount_from_its_frozen_rate(): void
    {
        $einheiten = $this->editor->createNode('Base units', $this->branchRoot['constants']->id);
        $dollar    = $this->editor->createNode('Dollar', $einheiten->id);
        $euro      = $this->editor->createNode('Euro', $einheiten->id);
        $wertTyp   = $this->editor->createNode('Einheitenwert', $this->branchRoot['compositions']->id);
        $dezimal   = $this->type('Decimal');
        $wert      = $this->editor->addField($wertTyp->id, $dezimal->id, 'wert');
        $einheit   = $this->editor->addField($wertTyp->id, $einheiten->id, 'einheit', RelationKind::Aggregation);
        $kurs      = $this->editor->addField($wertTyp->id, $dezimal->id, 'kurs');
        $kurs      = $this->editor->hideField($wertTyp->id, $kurs->id, true);
        $kauf      = $this->thing('Kauf');
        $preis     = $this->editor->addField($kauf->id, $wertTyp->id, 'preis');
        $liste     = $this->thing('Liste');
        $zeilen    = $this->editor->addField($liste->id, $kauf->id, 'zeilen', RelationKind::Composition);
        $zeilen    = $this->editor->setMultiplicity($liste->id, $zeilen->id, \Taxmod\Core\Model\Multiplicity::ZeroToMany);

        $teil = $this->records->add(new NodeRecord(0, $wertTyp->id, 1, '2026-10-21 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($teil, $wert->id, TypedValue::ofDecimal('22.29')));
        $this->records->putValue(RelationRecord::direct($teil, $einheit->id, TypedValue::ofReference($dollar->id)));
        $this->records->putValue(RelationRecord::direct($teil, $kurs->id, TypedValue::ofDecimal('1.1634')));
        $k = $this->records->add(new NodeRecord(0, $kauf->id, 1, '2026-10-21 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($k, $preis->id, TypedValue::ofRecordReference($teil)));
        $satz = $this->records->add(new NodeRecord(0, $liste->id, 1, '2026-10-21 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($satz, $zeilen->id, TypedValue::ofRecordReference($k), '', 0));

        $zeichnen = function (?\Taxmod\Core\Service\ReferenceCurrency $bezug, Level $level = Level::Admin) use ($einheiten, $liste, $zeilen, $satz): string {
            $rendering = new Rendering(
                $this->nodes,
                new FixedFramework($this->wurzel, $this->nodes->byId($this->wurzel->id + 1), $this->branchRoot, self::INSTALLATION, self::ROLE_IDS, ['units' => $einheiten]),
                ShippedRenderers::registry(),
                $this->typeNodes,
                new Labels($this->labelStore, 'en_US'),
                ShippedConverters::registry(),
                resolver: $this->resolver,
                relations: $this->relations,
                records: $this->records,
                addons: \Taxmod\Core\Addon\ShippedAddons::registry(),
                referenceCurrency: $bezug,
            );

            return \Taxmod\WordPress\Draw\Markup::of($rendering->nodeAsForm($liste, [$zeilen], [], Purpose::Display, '', '', $level, recordParts: $rendering->partsOfRecord($satz, [$zeilen]), recordId: $satz));
        };

        // ⚠️ *D-992, his word: «wenn jemand aus UK das liest, dass er das in Pfund liest zum Beispiel. Und bei US dann Dollar».*
        $leser = static fn (\Taxmod\Core\Service\ReaderCurrency $r) => new \Taxmod\Core\Service\ReferenceCurrency($kurs->id, $euro->id, $r);
        $deutsch = $zeichnen($leser(new \Taxmod\Core\Service\ReaderCurrency('EUR', '€', $euro->id, null)), Level::FrontEnd);
        $britisch = $zeichnen($leser(new \Taxmod\Core\Service\ReaderCurrency('GBP', '£', null, '0.85')), Level::FrontEnd);
        $amerikanisch = $zeichnen($leser(new \Taxmod\Core\Service\ReaderCurrency('USD', '$', $dollar->id, '1.08')), Level::FrontEnd);
        self::assertStringContainsString('€ 19.16', $deutsch, 'deutscher Leser: der Betrag in Euro');
        self::assertStringNotContainsString('22.29', $deutsch, 'deutscher Leser: der Dollarbetrag steht nicht daneben');
        self::assertStringContainsString('£ 16.29', $britisch, 'britischer Leser: Euro zum heutigen Kurs in Pfund');
        self::assertStringContainsString('$ 22.29', $amerikanisch, 'amerikanischer Leser: der ursprüngliche Dollarbetrag');
        self::assertStringContainsString('22.29', $zeichnen($leser(new \Taxmod\Core\Service\ReaderCurrency('GBP', '£', null, '0.85'))), 'in der Verwaltung bleiben Betrag und Euro stehen');

        $mit = $zeichnen(new \Taxmod\Core\Service\ReferenceCurrency($kurs->id, $euro->id));

        self::assertMatchesRegularExpression('/>Euro<.*>· Euro 19\.16</s', $mit, 'der Euro-Betrag als eigene Zeile, mit dem Zeichen der Bezugswährung, auch am Wert selbst (eine Zeile ohne Beschriftung)');
        self::assertStringNotContainsString('1.1634', $mit, 'der Kurs selbst bleibt versteckt');
        self::assertStringNotContainsString('Euro', $zeichnen(null), 'ohne Bezugswährung nur der Betrag');
    }

    #[Test]
    public function without_chosen_fields_a_summary_takes_the_first_text_field(): void
    {
        $hersteller = $this->thing('Hersteller');
        $zahl       = $this->editor->addField($hersteller->id, $this->type('Integer')->id, 'nummer');
        $name       = $this->editor->addField($hersteller->id, $this->type('Text')->id, 'name');
        $os         = $this->thing('OS');
        $wer        = $this->editor->addField($os->id, $hersteller->id, 'wer', RelationKind::Aggregation);

        $satzId = $this->records->add(new NodeRecord(0, $hersteller->id, 1, '2026-09-12 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($satzId, $zahl->id, TypedValue::ofInt(7)));
        $this->records->putValue(RelationRecord::direct($satzId, $name->id, TypedValue::ofText('IBM')));

        // ⚠️ *Keine Wahl an der Kante: ein Satzverweis zeigt seine Zusammenfassung von selbst (D-753, berichtigt).*

        $gezeigt = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($os, [$wer], [$wer->id => TypedValue::ofRecordReference($satzId)], Purpose::Display));

        self::assertStringContainsString('>IBM<', $gezeigt);
    }

    /** ⚠️ *D-791 Schritt 3: «smd/tht oder hauptsächlich smd … sollen die entsprechenden werte mit der bauform oben stehen».* */
    #[Test]
    public function a_preset_from_the_record_puts_matching_records_first_or_filters_the_rest(): void
    {
        $formen = $this->thing('Formen');
        $smd    = $this->editor->createNode('SMD', $formen->id);
        $klein  = $this->editor->createNode('0603', $smd->id);
        $tht    = $this->editor->createNode('THT', $formen->id);
        $gross  = $this->editor->createNode('0207', $tht->id);
        $teil   = $this->thing('Teil');
        $name   = $this->editor->addField($teil->id, $this->type('Text')->id, 'name');
        $form   = $this->editor->addField($teil->id, $formen->id, 'form', RelationKind::Aggregation);
        $platte = $this->thing('Platte');
        $art    = $this->editor->addField($platte->id, $formen->id, 'bestueckung', RelationKind::Aggregation);
        $wahl   = $this->editor->addField($platte->id, $teil->id, 'wahl', RelationKind::Aggregation);

        foreach ([['Winzling', $klein], ['Brocken', $gross]] as [$wort, $knoten]) {
            $satz = $this->records->add(new NodeRecord(0, $teil->id, 1, '2026-09-13 10:00:00', RecordType::User));
            $this->records->putValue(RelationRecord::direct($satz, $name->id, TypedValue::ofText($wort)));
            $this->records->putValue(RelationRecord::direct($satz, $form->id, TypedValue::ofReference($knoten->id)));
        }

        // ⚠️ *Seit D-844/D-845 ein Vergleichspaar als Zusatzfunktion an der Kante: «bestueckung» hier ↔ «form» am angebotenen Satz.*
        $einsteller = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry(), addons: \Taxmod\Core\Addon\ShippedAddons::registry());
        $paar       = static fn (string $modus): array => [['name' => 'preset', 'fields' => ['source_field' => (string) $art->id, 'offered_field' => (string) $form->id, 'mode' => $modus]]];
        $einsteller->putAddons($teil, $paar('sort'), $wahl);
        $this->neuZeichnen();

        $zuerst = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($platte, [$wahl], [$art->id => TypedValue::ofReference($smd->id)], Purpose::Edit, 'v'));

        self::assertStringContainsString('taxmod-record-match', $zuerst, 'der Treffer unter SMD ist gekennzeichnet');
        self::assertStringContainsString('> Brocken<', $zuerst, '«sort» lässt die übrigen wählbar');
        self::assertLessThan(strpos($zuerst, '> Brocken<'), strpos($zuerst, '> Winzling<'), '«sort» stellt den Treffer nach vorn');

        $einsteller->putAddons($teil, $paar('filter'), $wahl);
        $this->neuZeichnen();

        $gefiltert = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($platte, [$wahl], [$art->id => TypedValue::ofReference($smd->id)], Purpose::Edit, 'v'));

        self::assertStringContainsString('> Winzling<', $gefiltert);
        self::assertStringNotContainsString('> Brocken<', $gefiltert, '«filter» nimmt die THT-Form heraus');

        $ohneWert = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($platte, [$wahl], [], Purpose::Edit, 'v'));

        self::assertStringContainsString('> Brocken<', $ohneWert, 'ohne Wert keine Vorbelegung');
    }

    /**
     * ⚠️ *D-845, sein Wort: «an den konstanten sagen ist filter oder ist sort smd filter, tht filter, almost .. sort». Das Paar sortiert;
     * am gesuchten Wert steht, dass hier gefiltert wird — und das Feld dafür erscheint nur unter dem Ziel des verglichenen Feldes.*
     */
    #[Test]
    public function what_the_searched_value_says_beats_the_mode_of_the_pair_and_is_offered_only_where_the_pair_points(): void
    {
        $formen = $this->thing('Formen');
        $smd    = $this->editor->createNode('SMD', $formen->id);
        $klein  = $this->editor->createNode('0603', $smd->id);
        $tht    = $this->editor->createNode('THT', $formen->id);
        $gross  = $this->editor->createNode('0207', $tht->id);
        $fremd  = $this->thing('Fremd');
        $teil   = $this->thing('Teil');
        $name   = $this->editor->addField($teil->id, $this->type('Text')->id, 'name');
        $form   = $this->editor->addField($teil->id, $formen->id, 'form', RelationKind::Aggregation);
        $platte = $this->thing('Platte');
        $art    = $this->editor->addField($platte->id, $formen->id, 'bestueckung', RelationKind::Aggregation);
        $wahl   = $this->editor->addField($platte->id, $teil->id, 'wahl', RelationKind::Aggregation);

        foreach ([['Winzling', $klein], ['Brocken', $gross]] as [$wort, $knoten]) {
            $satz = $this->records->add(new NodeRecord(0, $teil->id, 1, '2026-09-17 10:00:00', RecordType::User));
            $this->records->putValue(RelationRecord::direct($satz, $name->id, TypedValue::ofText($wort)));
            $this->records->putValue(RelationRecord::direct($satz, $form->id, TypedValue::ofReference($knoten->id)));
        }

        $einsteller = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry(), addons: \Taxmod\Core\Addon\ShippedAddons::registry());
        $einsteller->putAddons($teil, [['name' => 'preset', 'fields' => ['source_field' => (string) $art->id, 'offered_field' => (string) $form->id, 'mode' => 'sort']]], $wahl);

        self::assertTrue($einsteller->knows($this->nodes->byId($smd->id), \Taxmod\Core\Addon\PresetAddon::BEHAVIOUR), 'unter dem Ziel des verglichenen Feldes');
        self::assertFalse($einsteller->knows($this->nodes->byId($fremd->id), \Taxmod\Core\Addon\PresetAddon::BEHAVIOUR), 'anderswo nicht');

        $einsteller->put($this->nodes->byId($smd->id), \Taxmod\Core\Addon\PresetAddon::BEHAVIOUR, 'filter');
        $this->neuZeichnen();

        $gefiltert = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($platte, [$wahl], [$art->id => TypedValue::ofReference($smd->id)], Purpose::Edit, 'v'));

        self::assertStringContainsString('> Winzling<', $gefiltert);
        self::assertStringNotContainsString('> Brocken<', $gefiltert, 'SMD sagt «filter», das gilt über dem «sort» des Paars');

        $sortiert = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($platte, [$wahl], [$art->id => TypedValue::ofReference($tht->id)], Purpose::Edit, 'v'));

        self::assertStringContainsString('> Winzling<', $sortiert, 'THT sagt nichts — das Paar sortiert');
    }

    /** ⚠️ *D-955: neben «Part» die Datenblätter des Bauteils — eine Spalte aus dem verwiesenen Satz, und eine Quelle mit Adresse ist ein Link.* */
    #[Test]
    public function a_table_shows_chosen_fields_of_the_referenced_record_and_a_source_is_a_symbol_linking_to_its_address(): void
    {
        $quelle   = $this->thing('Quelle');
        $name     = $this->editor->addField($quelle->id, $this->type('Text')->id, 'name');
        $adresse  = $this->editor->addField($quelle->id, $this->type('Media')->id, 'adresse');
        $bauteil  = $this->thing('Bauteil');
        $typ      = $this->editor->addField($bauteil->id, $this->type('Text')->id, 'typ');
        $quellen  = $this->editor->addField($bauteil->id, $quelle->id, 'Quellen', RelationKind::Aggregation);
        $quellen  = $this->editor->setMultiplicity($bauteil->id, $quellen->id, \Taxmod\Core\Model\Multiplicity::ZeroToMany);
        $position = $this->thing('Position');
        $welches  = $this->editor->addField($position->id, $bauteil->id, 'Part', RelationKind::Aggregation);
        $anzahl   = $this->editor->addField($position->id, $this->type('Integer')->id, 'Anzahl');
        $liste    = $this->thing('Liste');
        $zeilen   = $this->editor->addField($liste->id, $position->id, 'zeilen', RelationKind::Composition);
        $zeilen   = $this->editor->setMultiplicity($liste->id, $zeilen->id, \Taxmod\Core\Model\Multiplicity::ZeroToMany);

        $blatt = $this->records->add(new NodeRecord(0, $quelle->id, 1, '2026-10-21 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($blatt, $name->id, TypedValue::ofText('Datenblatt LM7905')));
        $this->records->putValue(RelationRecord::direct($blatt, $adresse->id, TypedValue::ofText('https://example.com/lm79.pdf')));
        $teil = $this->records->add(new NodeRecord(0, $bauteil->id, 1, '2026-10-21 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($teil, $typ->id, TypedValue::ofText('LM7905')));
        $this->records->putValue(RelationRecord::direct($teil, $quellen->id, TypedValue::ofRecordReference($blatt), '', 0));
        $pos = $this->records->add(new NodeRecord(0, $position->id, 1, '2026-10-21 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($pos, $welches->id, TypedValue::ofRecordReference($teil)));
        $this->records->putValue(RelationRecord::direct($pos, $anzahl->id, TypedValue::ofInt(1)));
        $satz = $this->records->add(new NodeRecord(0, $liste->id, 1, '2026-10-21 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($satz, $zeilen->id, TypedValue::ofRecordReference($pos), '', 0));

        $editor = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry());
        $editor->setMembers($bauteil, SummaryRenderer::FIELDS, [$typ->id]);
        $editor->setMembers($quelle, SummaryRenderer::FIELDS, [$name->id]);
        $editor->setMembers($bauteil, \Taxmod\Core\Renderer\TableRenderer::TARGET_COLUMNS, [$quellen->id], $welches);
        $this->neuZeichnen();

        $gezeigt = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($liste, [$zeilen], [], Purpose::Display, '', recordParts: $this->rendering->partsOfRecord($satz, [$zeilen]), recordId: $satz));

        self::assertStringContainsString('LM7905', $gezeigt, 'der Verweis selbst');
        self::assertStringContainsString('>Quellen<', $gezeigt, 'eine Spalte mit dem Namen des Feldes');
        self::assertMatchesRegularExpression('/>Part<.*>Anzahl<.*>Quellen</s', $gezeigt, 'am Ende der Zeile');
        self::assertMatchesRegularExpression('/<a class="taxmod-media taxmod-media-symbol" href="https:\/\/example\.com\/lm79\.pdf" title="Datenblatt LM7905" aria-label="Datenblatt LM7905"/', $gezeigt, 'D-1890: die Quelle ist ein Symbol mit ihrem Namen als Titel und führt zu ihrer Adresse');
        self::assertStringNotContainsString('>Datenblatt LM7905<', $gezeigt, 'D-1890: der Name steht nicht als Text in der Zeile');
    }

    /** ⚠️ *D-955: die Sammeltabelle für Leser — Sätze ohne Akte zeigen keine leeren Formulare und keine Aktspalte.* */
    #[Test]
    public function a_displayed_table_without_acts_has_no_forms(): void
    {
        $quelle = $this->thing('Quelle');
        $name   = $this->editor->addField($quelle->id, $this->type('Text')->id, 'name');
        $satz   = $this->records->add(new NodeRecord(0, $quelle->id, 1, '2026-10-21 10:00:00', RecordType::User));

        $tabelle = \Taxmod\WordPress\Draw\Markup::of($this->rendering->recordsAsTable($quelle, [$name], [
            ['id' => $satz, 'values' => [$name->id => TypedValue::ofText('Datenblatt LM7905')], 'lead' => [], 'acts' => [], 'submits' => new \Taxmod\Core\Renderer\Submission(''), 'editable' => false],
        ], '', '', false, Purpose::Display, '', \Taxmod\Core\Renderer\Level::FrontEnd));

        self::assertStringContainsString('Datenblatt LM7905', $tabelle);
        self::assertStringNotContainsString('<form', $tabelle);
        self::assertStringNotContainsString('<strong></strong>', $tabelle, 'ohne Titel keine leere Kopfzeile');
    }

    /** ⚠️ *D-845: «Mehrere hinzufügen» ist eine Zusatzfunktion der mehrfachen Kante; ihr Feld sagt, worüber gewählt wird.* */
    #[Test]
    public function add_several_is_an_addon_of_the_many_edge(): void
    {
        $teil     = $this->thing('Teil');
        $position = $this->thing('Position');
        $welches  = $this->editor->addField($position->id, $teil->id, 'teil', RelationKind::Aggregation);
        $liste    = $this->thing('Liste');
        $zeilen   = $this->editor->addField($liste->id, $position->id, 'zeilen', RelationKind::Composition);
        $zeilen   = $this->editor->setMultiplicity($liste->id, $zeilen->id, \Taxmod\Core\Model\Multiplicity::ZeroToMany);

        self::assertNull($this->rendering->pickFieldOf($zeilen), 'ohne Wahl kein Knopf');

        $einsteller = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry(), addons: \Taxmod\Core\Addon\ShippedAddons::registry());
        $einsteller->putAddons($position, [['name' => 'pick_rows', 'fields' => ['pick_field' => (string) $welches->id]]], $zeilen);
        $this->neuZeichnen();

        self::assertSame($welches->id, $this->rendering->pickFieldOf($zeilen)?->id);
        self::assertFalse($einsteller->putAddons($position, [['name' => 'pick_rows', 'fields' => ['pick_field' => (string) $welches->id]]], $zeilen), 'dasselbe noch einmal schreibt nichts');
    }

    /** ⚠️ *D-755: «ob es Hardware oder Software ist … über den Ast bestimmen» — nur das erste Glied unter dem erklärenden Knoten.* */
    #[Test]
    public function only_direct_child_shows_the_branch_under_the_declaring_node(): void
    {
        $pc       = $this->thing('PC');
        $hardware = $this->editor->createNode('Hardware', $pc->id);
        $internal = $this->editor->createNode('Internal', $hardware->id);
        $ast      = $this->editor->addField($pc->id, $this->type('Path')->id, 'ast');

        $this->einstellung($ast, \Taxmod\Core\Model\Type\PathType::ONLY_DIRECT_CHILD, TypedValue::ofBool(true));

        self::assertStringContainsString('>Hardware<', \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($internal, [$ast], [], Purpose::Display)), 'tief unten: der Ast');
        self::assertStringContainsString('>Hardware<', \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($hardware, [$ast], [], Purpose::Display)), 'am direkten Kind: es selbst');
        self::assertStringNotContainsString('Hardware', \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($pc, [$ast], [], Purpose::Display)), 'am erklärenden Knoten: nichts');
        self::assertSame('Hardware', $this->rendering->pathTextFor($ast, $internal->id)->text, 'derselbe Wert für den Satz');
    }

    /** ⚠️ *Sein Befund: «warum sieht das anders aus als summary bei Hersteller» — das Ziel hatte keine Felder, der Satz schon.* */
    #[Test]
    public function without_chosen_fields_the_fallback_looks_at_the_node_of_the_record_not_at_the_target(): void
    {
        $software = $this->thing('Software');
        $os       = $this->editor->createNode('OS', $software->id);
        $version  = $this->editor->addField($os->id, $this->type('Text')->id, 'version');
        $dos      = $this->editor->createNode('DOS', $os->id);
        $eintrag  = $this->thing('Eintrag');
        $folger   = $this->editor->addField($eintrag->id, $software->id, 'nachfolger', RelationKind::Aggregation);

        $satzId = $this->records->add(new NodeRecord(0, $dos->id, 1, '2026-09-12 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($satzId, $version->id, TypedValue::ofText('6.22')));

        $gezeigt = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($eintrag, [$folger], [$folger->id => TypedValue::ofRecordReference($satzId)], Purpose::Display));

        self::assertStringContainsString('>6.22<', $gezeigt, 'das Textfeld des Satzknotens, geerbt von OS');
        self::assertStringNotContainsString('#' . $satzId, $gezeigt);

        // ⚠️ *Und beim Bearbeiten steht der Satz unter dem Ziel im Angebot — sein Befund: «angezeigt wird die Id».*
        $bearbeiten = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($eintrag, [$folger], [$folger->id => TypedValue::ofRecordReference($satzId)], Purpose::Edit, 'v'));

        self::assertMatchesRegularExpression('/value="' . $satzId . '" checked[^>]*> 6\.22</', $bearbeiten);
    }

    /** ⚠️ *Gemessen am Mainboard: das geerbte Textfeld oben war leer, die Revision zeigte «#29946» statt ihrer Bezeichnung.* */
    #[Test]
    public function without_chosen_fields_the_fallback_skips_an_empty_inherited_text_field(): void
    {
        $text        = $this->type('Text')->id;
        $modelle     = $this->thing('Modelle');
        $pfad        = $this->editor->addField($modelle->id, $text, 'pfad');
        $bezeichnung = $this->editor->addField($modelle->id, $text, 'bezeichnung');
        $revisionen  = $this->editor->createNode('Revisionen', $modelle->id);
        $hinweis     = $this->editor->addField($revisionen->id, $text, 'hinweis');
        $reihe       = $this->thing('Reihe');
        $hat         = $this->editor->addField($reihe->id, $modelle->id, 'revisionen', RelationKind::Aggregation);

        $satzId = $this->records->add(new NodeRecord(0, $revisionen->id, 1, '2026-09-18 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($satzId, $bezeichnung->id, TypedValue::ofText('Rev 1.2')));
        $this->records->putValue(RelationRecord::direct($satzId, $hinweis->id, TypedValue::ofText('ein langer Hinweis')));

        $gezeigt = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($reihe, [$hat], [$hat->id => TypedValue::ofRecordReference($satzId)], Purpose::Display));

        self::assertStringContainsString('>Rev 1.2<', $gezeigt, 'das erste Textfeld mit Wert in Erbfolge — nicht das leere «' . $pfad->name . '» davor, nicht der eigene Hinweis danach');
        self::assertStringNotContainsString('#' . $satzId, $gezeigt);
    }

    /** ⚠️ *Sein Wort: «ist doch ein Verweis auf den Datensatz, eigentlich sollte da Microsoft Corp. DOS 4.0 stehen» — eine Stufe tief.* */
    #[Test]
    public function a_reference_inside_a_summary_gets_its_own_word_one_level_deep(): void
    {
        // ⚠️ *Der Typ einmal — die Bindung ist die Id (D-510), ein zweiter «Text»-Knoten löst den ersten.*
        $text       = $this->type('Text');
        $hersteller = $this->thing('Hersteller');
        $hName      = $this->editor->addField($hersteller->id, $text->id, 'name');
        $software   = $this->thing('Software');
        $wer        = $this->editor->addField($software->id, $hersteller->id, 'hersteller', RelationKind::Aggregation);
        $kategorie  = $this->editor->addField($software->id, $this->type('Node reference')->id, 'kategorie');
        $version    = $this->editor->addField($software->id, $text->id, 'version');
        $dos        = $this->editor->createNode('DOS', $software->id);
        $eintrag    = $this->thing('Eintrag');
        $folger     = $this->editor->addField($eintrag->id, $software->id, 'nachfolger', RelationKind::Aggregation);

        $ms = $this->records->add(new NodeRecord(0, $hersteller->id, 1, '2026-09-12 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($ms, $hName->id, TypedValue::ofText('Microsoft Corp.')));
        $satz = $this->records->add(new NodeRecord(0, $dos->id, 1, '2026-09-12 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($satz, $wer->id, TypedValue::ofRecordReference($ms)));
        $this->records->putValue(RelationRecord::direct($satz, $kategorie->id, TypedValue::ofReference($dos->id)));
        $this->records->putValue(RelationRecord::direct($satz, $version->id, TypedValue::ofText('4.0')));

        $editor = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry());
        $editor->setMembers($software, SummaryRenderer::FIELDS, [$wer->id, $kategorie->id, $version->id]);
        $this->neuZeichnen();

        $gezeigt = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($eintrag, [$folger], [$folger->id => TypedValue::ofRecordReference($satz)], Purpose::Display));

        self::assertStringContainsString('Microsoft Corp. · DOS · 4.0', $gezeigt);
    }

    /**
     * ⚠️ *Gemessen am 2026-10-18 im Vergleich der PC-Konfigurationen: die Zeile «CPU» fehlte bei jedem Satz. Die Feldwahl an «CPUs»
     * bestand nur aus Satzverweisen, die eine Stufe tief wegfallen — also stand «#29802» statt «Am386DX-40» (D-925).
     * Seit D-935 nennt das Board daneben seinen Hersteller — zwei Stufen tief, nicht drei.*
     */
    #[Test]
    public function an_inner_record_whose_chosen_fields_give_no_word_falls_back_to_its_first_filled_text_field(): void
    {
        $text        = $this->type('Text');
        $hersteller  = $this->thing('Hersteller');
        $hName       = $this->editor->addField($hersteller->id, $text->id, 'name');
        $cpus        = $this->thing('CPUs');
        $wer         = $this->editor->addField($cpus->id, $hersteller->id, 'hersteller', RelationKind::Aggregation);
        $bezeichnung = $this->editor->addField($cpus->id, $text->id, 'bezeichnung');
        $boards      = $this->thing('Mainboards');
        $boardVon    = $this->editor->addField($boards->id, $hersteller->id, 'hersteller', RelationKind::Aggregation);
        $boardName   = $this->editor->addField($boards->id, $text->id, 'bezeichnung');
        $pcs         = $this->thing('PC-Konfigurationen');
        $cpu         = $this->editor->addField($pcs->id, $cpus->id, 'cpu', RelationKind::Aggregation);
        $board       = $this->editor->addField($pcs->id, $boards->id, 'mainboard', RelationKind::Aggregation);

        $mutter      = $this->editor->addField($hersteller->id, $hersteller->id, 'mutter', RelationKind::Aggregation);

        $konzern = $this->records->add(new NodeRecord(0, $hersteller->id, 1, '2026-10-18 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($konzern, $hName->id, TypedValue::ofText('Konzern')));
        $amd = $this->records->add(new NodeRecord(0, $hersteller->id, 1, '2026-10-18 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($amd, $hName->id, TypedValue::ofText('FIC')));
        $this->records->putValue(RelationRecord::direct($amd, $mutter->id, TypedValue::ofRecordReference($konzern)));
        // *Die CPU ohne Hersteller: ihre Wahl gibt kein Wort — der Fall von 0.1.18.*
        $am386 = $this->records->add(new NodeRecord(0, $cpus->id, 1, '2026-10-18 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($am386, $bezeichnung->id, TypedValue::ofText('Am386DX-40')));
        $sc = $this->records->add(new NodeRecord(0, $boards->id, 1, '2026-10-18 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($sc, $boardVon->id, TypedValue::ofRecordReference($amd)));
        $this->records->putValue(RelationRecord::direct($sc, $boardName->id, TypedValue::ofText('386-SC-HG')));
        $pc = $this->records->add(new NodeRecord(0, $pcs->id, 1, '2026-10-18 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($pc, $cpu->id, TypedValue::ofRecordReference($am386)));
        $this->records->putValue(RelationRecord::direct($pc, $board->id, TypedValue::ofRecordReference($sc)));

        $editor = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry());
        $editor->setMembers($cpus, SummaryRenderer::FIELDS, [$wer->id]);
        $editor->setMembers($boards, SummaryRenderer::FIELDS, [$boardVon->id, $boardName->id]);
        $editor->setMembers($hersteller, SummaryRenderer::FIELDS, [$mutter->id, $hName->id]);
        $this->neuZeichnen();

        $texte = $this->rendering->summaryTextsOf([
            ['relation' => $cpu, 'records' => [$pc], 'fields' => [$cpu->id]],
            ['relation' => $board, 'records' => [$pc], 'fields' => [$board->id]],
        ]);

        self::assertSame('Am386DX-40', $texte[$cpu->id][$pc] ?? null, 'die Wahl gibt eine Stufe tief kein Wort — das erste Textfeld mit Wert, nicht «#' . $am386 . '»');
        // ⚠️ *D-935, sein Wort «gleiche regel fürs mainboard»: der Hersteller des Boards ist eine zweite Stufe und wird genannt; dessen
        // eigener Verweis («mutter») wäre die dritte und fällt weg.*
        self::assertSame('FIC' . SummaryRenderer::SEPARATOR . '386-SC-HG', $texte[$board->id][$pc] ?? null, 'die Wahl des Boards samt seinem Hersteller, zwei Stufen tief');
    }

    /** D-1558, live check 21.11. B2: a filter on a field that chooses records names the record, not its number. */
    #[Test]
    public function a_filter_on_a_record_field_names_the_record(): void
    {
        $text    = $this->type('Text');
        $art     = $this->thing('Platzarten');
        $artName = $this->editor->addField($art->id, $text->id, 'name');
        $platz   = $this->thing('Lagerorte');
        $welche  = $this->editor->addField($platz->id, $art->id, 'Platzart', RelationKind::Aggregation);

        $box = $this->records->add(new NodeRecord(0, $art->id, 1, '2026-11-21 13:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($box, $artName->id, TypedValue::ofText('Gridfinity Box')));
        $this->neuZeichnen();

        $words = $this->rendering->filterWords([
            ['field' => $welche->id, 'value' => (string) $box],
            ['field' => $welche->id, 'value' => '999999'],
            ['field' => $artName->id, 'value' => 'frei'],
        ]);

        self::assertSame(['Platzart', 'Gridfinity Box'], $words[0], 'the record by its word');
        self::assertSame(['Platzart', '999999'], $words[1], 'a record that is gone keeps its number');
        self::assertSame(['name', 'frei'], $words[2], 'a text stays as it is');
    }

    /** D-1365: a cable's two ends both speak in its name, joined by « / », the same end once. */
    #[Test]
    public function every_record_a_field_holds_speaks_in_a_derived_name(): void
    {
        $text    = $this->type('Text');
        $ende    = $this->thing('Steckseite');
        $typ     = $this->editor->addField($ende->id, $text->id, 'steckertyp');
        $kabel   = $this->thing('Kabel');
        $enden   = $this->editor->addField($kabel->id, $ende->id, 'kabelenden', RelationKind::Composition);
        $laenge  = $this->editor->addField($kabel->id, $text->id, 'laenge');

        $teil = function (string $was) use ($ende, $typ): int {
            $id = $this->records->add(new NodeRecord(0, $ende->id, 1, '2026-11-14 13:00:00', RecordType::User));
            $this->records->putValue(RelationRecord::direct($id, $typ->id, TypedValue::ofText($was)));

            return $id;
        };
        $satz = function (array $teile) use ($kabel, $enden, $laenge): int {
            $id = $this->records->add(new NodeRecord(0, $kabel->id, 1, '2026-11-14 13:00:00', RecordType::User));

            foreach ($teile as $stelle => $t) {
                $this->records->putValue(RelationRecord::direct($id, $enden->id, TypedValue::ofRecordReference($t), '', $stelle));
            }

            $this->records->putValue(RelationRecord::direct($id, $laenge->id, TypedValue::ofText('1 m')));

            return $id;
        };
        $usb   = $satz([$teil('USB-A'), $teil('Micro-USB')]);
        $gleich = $satz([$teil('KF2510'), $teil('KF2510')]);

        $editor = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry());
        $editor->setMembers($kabel, SummaryRenderer::FIELDS, [$enden->id, $laenge->id]);
        $this->neuZeichnen();

        $feld  = \Taxmod\Core\Model\Relation::attribute(99, $kabel->id, $kabel->id, RelationKind::Aggregation, 'name', 0);
        $texte = $this->rendering->summaryTextsOf([['relation' => $feld, 'records' => [$usb, $gleich]]])[99] ?? [];

        self::assertSame('USB-A / Micro-USB' . SummaryRenderer::SEPARATOR . '1 m', $texte[$usb] ?? null, 'both ends, in their order');
        self::assertSame('KF2510' . SummaryRenderer::SEPARATOR . '1 m', $texte[$gleich] ?? null, 'the same end once');
    }

    /**
     * D-541: «hat es eigene Felder, braucht er einen Teil; hat es nur Kinder, wählt man eines aus.» His finding 21.11. 17:08: since
     * «Einheitenwert» has child data elements (D-1559), «Polzahl» was a choice among «Frequenz, Länge …».
     */
    #[Test]
    public function a_part_with_fields_of_its_own_stays_a_part_when_it_gets_children(): void
    {
        $ende     = $this->thing('Steckseite');
        $wertTyp  = $this->editor->createNode('Einheitenwert', $this->branchRoot['compositions']->id);
        $this->editor->addField($wertTyp->id, $this->type('Decimal')->id, 'wert');
        $this->editor->createNode('Frequenz', $wertTyp->id);
        $pole     = $this->editor->addField($ende->id, $wertTyp->id, 'polzahl', RelationKind::Composition);
        // *A child data element declares no fields of its own; it inherits them (D-1559) — «Polzahl» with its child «Pins gesamt».*
        $polElement = $this->editor->createNode('Polzahl', $wertTyp->id);
        $this->editor->createNode('Pins gesamt', $polElement->id);
        $dip      = $this->editor->addField($ende->id, $polElement->id, 'pins', RelationKind::Composition);
        $arten    = $this->thing('Steckertypen');
        $this->editor->createNode('D-Sub', $arten->id);
        $typ      = $this->editor->addField($ende->id, $arten->id, 'steckertyp', RelationKind::Aggregation);
        $this->neuZeichnen();

        self::assertNotSame(SimpleType::NodeRef, $this->rendering->typeAt($pole), 'a composition onto a node with fields of its own is a part');
        self::assertNotSame(SimpleType::NodeRef, $this->rendering->typeAt($dip), 'a child data element with children of its own inherits its fields and stays a part');
        self::assertSame(SimpleType::NodeRef, $this->rendering->typeAt($typ), 'a choice list stays a choice');
    }

    /**
     * D-1559: a child data element declares no fields; it draws those of its unit-value ancestors. Live check 7 (21.11.): «Stärke»
     * was missing from the edit form.
     */
    #[Test]
    public function a_child_data_element_draws_the_fields_it_inherits(): void
    {
        $platine = $this->thing('Platine');
        $wertTyp = $this->editor->createNode('Einheitenwert', $this->branchRoot['compositions']->id, \Taxmod\Core\Model\NodeClass\UnitValue::class);
        $wert    = $this->editor->addField($wertTyp->id, $this->type('Decimal')->id, 'wert');
        $laenge  = $this->editor->createNode('Länge', $wertTyp->id, \Taxmod\Core\Model\NodeClass\UnitValue::class);
        $staerke = $this->editor->createNode('Stärke', $laenge->id, \Taxmod\Core\Model\NodeClass\UnitValue::class);
        $feld    = $this->editor->addField($platine->id, $staerke->id, 'staerke', RelationKind::Composition);
        $this->neuZeichnen();

        $markup = \Taxmod\WordPress\Draw\Markup::of($this->rendering->fieldsFor([$feld], [], Purpose::Edit, 'v')[0]->result);

        self::assertStringContainsString('[' . $wert->id . ']', $markup, 'the inherited «wert» is an input of the part');

        // *Live-Check 9: an empty part showed «wert prefix einheit» when displayed. Empty stays empty.*
        $gezeigt = \Taxmod\WordPress\Draw\Markup::of($this->rendering->fieldsFor([$feld], [], Purpose::Display, '')[0]->result);
        self::assertStringNotContainsString('wert', $gezeigt, 'an empty part shows no field names');
    }

    /** Live-Check 10: a stored part of the parent element under a retargeted field draws no settings as inputs. */
    #[Test]
    public function a_stored_part_of_the_parent_element_draws_no_settings(): void
    {
        $platine    = $this->thing('Platine');
        $wertTyp    = $this->editor->createNode('Einheitenwert', $this->branchRoot['compositions']->id, \Taxmod\Core\Model\NodeClass\UnitValue::class);
        $wert       = $this->editor->addField($wertTyp->id, $this->type('Decimal')->id, 'wert');
        $einstellung = $this->settingRelation($wertTyp->id, $this->type('Integer')->id, 'position');
        $staerke    = $this->editor->createNode('Stärke', $wertTyp->id, \Taxmod\Core\Model\NodeClass\UnitValue::class);
        $feld       = $this->editor->addField($platine->id, $staerke->id, 'staerke', RelationKind::Composition);
        $teil = $this->records->add(new NodeRecord(0, $wertTyp->id, 1, '2026-11-21 19:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($teil, $wert->id, TypedValue::ofDecimal('1.6')));
        $satz = $this->records->add(new NodeRecord(0, $platine->id, 1, '2026-11-21 19:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($satz, $feld->id, TypedValue::ofRecordReference($teil)));
        $this->neuZeichnen();

        $felder = $this->editor->fieldsOf($platine->id);
        $werte  = [$feld->id => TypedValue::ofRecordReference($teil)];
        $markup = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($platine, $felder, $werte, Purpose::Edit, 'v', '', \Taxmod\Core\Renderer\Level::Admin, true, '', $this->rendering->partsOfRecord($satz, $felder), recordId: $satz));

        self::assertStringContainsString('[' . $wert->id . ']', $markup, 'the part keeps its real field');
        self::assertStringNotContainsString('[' . $einstellung->id . ']', $markup, 'a setting is no input of the part');
    }

    /** D-1678, e2e 03.12.: a part still stored under the parent element (empty price of a purchase) draws no prefix choice either. */
    #[Test]
    public function a_stored_part_of_the_parent_element_draws_no_prefix_where_no_unit_takes_one(): void
    {
        $einheiten = $this->editor->createNode('Base units', $this->branchRoot['constants']->id);
        $euro      = $this->editor->createNode('Euro', $einheiten->id, \Taxmod\Core\Model\NodeClass\Unit::class);
        $dollar    = $this->editor->createNode('US Dollar', $einheiten->id, \Taxmod\Core\Model\NodeClass\Unit::class);
        $praefixe  = $this->editor->createNode('Prefixes', $this->branchRoot['constants']->id);
        $this->editor->createNode('centi', $praefixe->id, \Taxmod\Core\Model\NodeClass\Constant::class);
        $wertTyp   = $this->editor->createNode('Einheitenwert', $this->branchRoot['compositions']->id, \Taxmod\Core\Model\NodeClass\UnitValue::class);
        $wert      = $this->editor->addField($wertTyp->id, $this->type('Decimal')->id, 'wert');
        $praefix   = $this->editor->addField($wertTyp->id, $praefixe->id, 'praefix', RelationKind::Aggregation);
        $this->editor->addField($wertTyp->id, $einheiten->id, 'einheit', RelationKind::Aggregation);
        $preis     = $this->editor->createNode('Preis je Stück', $wertTyp->id, \Taxmod\Core\Model\NodeClass\UnitValue::class);
        $kauf      = $this->thing('Käufe');
        $feld      = $this->editor->addField($kauf->id, $preis->id, 'preis', RelationKind::Composition);
        $einstellungen = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry());
        $einstellungen->setMembers($preis, \Taxmod\Core\Model\NodeClass\UnitValue::ERLAUBTE_EINHEITEN, [$euro->id, $dollar->id], $feld);
        $teil = $this->records->add(new NodeRecord(0, $wertTyp->id, 1, '2026-12-03 19:00:00', RecordType::User));
        $satz = $this->records->add(new NodeRecord(0, $kauf->id, 1, '2026-12-03 19:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($satz, $feld->id, TypedValue::ofRecordReference($teil)));
        $this->resolver->forget();
        $rendering = new Rendering(
            $this->nodes,
            new FixedFramework($this->wurzel, $this->nodes->byId($this->wurzel->id + 1), $this->branchRoot, self::INSTALLATION, self::ROLE_IDS, ['units' => $einheiten, 'prefixes' => $praefixe]),
            ShippedRenderers::registry(),
            $this->typeNodes,
            new Labels($this->labelStore, 'en_US'),
            ShippedConverters::registry(),
            resolver: $this->resolver,
            relations: $this->relations,
            records: $this->records,
        );

        $felder = $this->editor->fieldsOf($kauf->id);
        $werte  = [$feld->id => TypedValue::ofRecordReference($teil)];
        $markup = \Taxmod\WordPress\Draw\Markup::of($rendering->nodeAsForm($kauf, $felder, $werte, Purpose::Edit, 'v', '', \Taxmod\Core\Renderer\Level::Admin, true, '', $rendering->partsOfRecord($satz, $felder), recordId: $satz));

        self::assertStringContainsString('[' . $wert->id . ']', $markup, 'the amount stays');
        self::assertStringNotContainsString('[' . $praefix->id . ']', $markup, 'no prefix choice beside a currency');
    }

    /** Live-Check 48255: a unit value inside a part is shown as its name, not as its fields joined by a comma. */
    #[Test]
    public function a_unit_value_inside_a_part_is_shown_as_its_name(): void
    {
        $einheiten = $this->editor->createNode('Base units', $this->branchRoot['constants']->id);
        $polig     = $this->editor->createNode('polig', $einheiten->id, \Taxmod\Core\Model\NodeClass\Unit::class);
        $wertTyp   = $this->editor->createNode('Einheitenwert', $this->branchRoot['compositions']->id, \Taxmod\Core\Model\NodeClass\UnitValue::class);
        $wert      = $this->editor->addField($wertTyp->id, $this->type('Decimal')->id, 'wert');
        $einheit   = $this->editor->addField($wertTyp->id, $einheiten->id, 'einheit', RelationKind::Aggregation);
        $polzahl   = $this->editor->createNode('Polzahl', $wertTyp->id, \Taxmod\Core\Model\NodeClass\UnitValue::class);
        $ende      = $this->thing('Steckseite');
        $pole      = $this->editor->addField($ende->id, $polzahl->id, 'polzahl', RelationKind::Composition);
        $revision  = $this->thing('Revision');
        $anschluss = $this->editor->addField($revision->id, $ende->id, 'anschluss', RelationKind::Composition);

        $zahl = $this->records->add(new NodeRecord(0, $polzahl->id, 1, '2026-11-21 23:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($zahl, $wert->id, TypedValue::ofDecimal('15')));
        $this->records->putValue(RelationRecord::direct($zahl, $einheit->id, TypedValue::ofReference($polig->id)));
        $teil = $this->records->add(new NodeRecord(0, $ende->id, 1, '2026-11-21 23:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($teil, $pole->id, TypedValue::ofRecordReference($zahl)));
        $satz = $this->records->add(new NodeRecord(0, $revision->id, 1, '2026-11-21 23:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($satz, $anschluss->id, TypedValue::ofRecordReference($teil)));
        $this->neuZeichnen();

        $felder = $this->editor->fieldsOf($revision->id);
        $werte  = [$anschluss->id => TypedValue::ofRecordReference($teil)];
        $html   = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($revision, $felder, $werte, Purpose::Display, '', '', \Taxmod\Core\Renderer\Level::FrontEnd, false, '', $this->rendering->partsOfRecord($satz, $felder), recordId: $satz));

        self::assertStringNotContainsString('>wert<', $html, 'the unit value is not drawn as its fields');
        self::assertStringNotContainsString('15, ', $html, 'nor joined by a comma');
    }

    /** D-1366: a composed field (D-888) speaks its parts in their own words, as the chooser does. */
    #[Test]
    public function a_composed_field_names_its_parts_by_their_own_choice(): void
    {
        $text   = $this->type('Text');
        $ende   = $this->thing('Steckseite');
        $arten  = $this->thing('Steckertypen');
        $kf     = $this->editor->createNode('KF2510', $arten->id);
        $typ    = $this->editor->addField($ende->id, $arten->id, 'steckertyp', RelationKind::Aggregation);
        $einheiten = $this->editor->createNode('Base units', $this->branchRoot['constants']->id);
        $polig     = $this->editor->createNode('polig', $einheiten->id, \Taxmod\Core\Model\NodeClass\Unit::class);
        $wertTyp   = $this->editor->createNode('Einheitenwert', $this->branchRoot['compositions']->id);
        $wert      = $this->editor->addField($wertTyp->id, $this->type('Decimal')->id, 'wert');
        $einheit   = $this->editor->addField($wertTyp->id, $einheiten->id, 'einheit', RelationKind::Aggregation);
        $pole   = $this->editor->addField($ende->id, $wertTyp->id, 'polzahl');
        $kabel  = $this->thing('Kabel');
        $name   = $this->editor->addField($kabel->id, $text->id, 'bezeichnung');
        $enden  = $this->editor->addField($kabel->id, $ende->id, 'kabelenden', RelationKind::Composition);
        $laenge = $this->editor->addField($kabel->id, $text->id, 'laenge');

        $teil = $this->records->add(new NodeRecord(0, $ende->id, 1, '2026-11-14 15:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($teil, $typ->id, TypedValue::ofReference($kf->id)));
        $zahl = $this->records->add(new NodeRecord(0, $wertTyp->id, 1, '2026-11-14 15:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($zahl, $wert->id, TypedValue::ofDecimal('2')));
        $this->records->putValue(RelationRecord::direct($zahl, $einheit->id, TypedValue::ofReference($polig->id)));
        $this->records->putValue(RelationRecord::direct($teil, $pole->id, TypedValue::ofRecordReference($zahl)));
        $satz = $this->records->add(new NodeRecord(0, $kabel->id, 1, '2026-11-14 15:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($satz, $enden->id, TypedValue::ofRecordReference($teil)));
        $this->records->putValue(RelationRecord::direct($satz, $laenge->id, TypedValue::ofText('0,1 m')));

        $editor = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry());
        $editor->setMembers($ende, SummaryRenderer::FIELDS, [$typ->id, $pole->id]);
        $this->neuZeichnen();

        $texte = $this->rendering->summaryTextsOf([['relation' => $name, 'records' => [$satz], 'fields' => [Rendering::KNOTENNAME, $enden->id, $laenge->id]]])[$name->id] ?? [];

        self::assertSame('Kabel' . SummaryRenderer::SEPARATOR . 'KF2510' . SummaryRenderer::SEPARATOR . '2 polig' . SummaryRenderer::SEPARATOR . '0,1 m', $texte[$satz] ?? null);
    }

    /** Live-Check 21: a caller bringing its own fields gets their words alone; the holder (D-903) stays with the record's name. */
    #[Test]
    public function the_words_of_chosen_fields_do_not_carry_the_holder(): void
    {
        $text     = $this->type('Text');
        $platine  = $this->thing('Platine');
        $revision = $this->thing('Revision');
        $titel    = $this->editor->addField($platine->id, $text->id, 'titel');
        $hat      = $this->editor->addField($platine->id, $revision->id, 'revision', RelationKind::Aggregation);
        $version  = $this->editor->addField($revision->id, $text->id, 'version');
        $staerke  = $this->editor->addField($revision->id, $text->id, 'staerke');
        $this->editor->setUnique($platine->id, $hat->id, true);

        $rev = $this->records->add(new NodeRecord(0, $revision->id, 1, '2026-11-21 23:30:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($rev, $version->id, TypedValue::ofText('0.1')));
        $this->records->putValue(RelationRecord::direct($rev, $staerke->id, TypedValue::ofText('1,6 mm')));
        $board = $this->records->add(new NodeRecord(0, $platine->id, 1, '2026-11-21 23:30:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($board, $titel->id, TypedValue::ofText('MCEBlaster')));
        $this->records->putValue(RelationRecord::direct($board, $hat->id, TypedValue::ofRecordReference($rev)));
        $this->neuZeichnen();

        $feld = $this->rendering->summaryTextsOf([['relation' => $staerke, 'records' => [$rev], 'fields' => [$staerke->id]]])[$staerke->id] ?? [];
        $name = $this->rendering->summaryTextsOf([['relation' => $version, 'records' => [$rev], 'ownWords' => true]])[$version->id] ?? [];

        self::assertSame('1,6 mm', $feld[$rev] ?? null, 'the field alone');
        self::assertStringStartsWith('MCEBlaster', $name[$rev] ?? '', 'the record keeps its holder');
    }

    /** D-1390: a node naming two grid fields (rows, total) reads the total as «rows×(total/rows)»; without rows «1×total». */
    #[Test]
    public function a_grid_pair_names_the_total_as_rows_times_per_row(): void
    {
        $einheiten = $this->editor->createNode('Base units', $this->branchRoot['constants']->id);
        $polig     = $this->editor->createNode('polig', $einheiten->id, \Taxmod\Core\Model\NodeClass\Unit::class);
        $wertTyp   = $this->editor->createNode('Einheitenwert', $this->branchRoot['compositions']->id);
        $wert      = $this->editor->addField($wertTyp->id, $this->type('Decimal')->id, 'wert');
        $einheit   = $this->editor->addField($wertTyp->id, $einheiten->id, 'einheit', RelationKind::Aggregation);
        $verbinder = $this->thing('Verbinder');
        $leiste    = $this->editor->createNode('Stiftleiste', $verbinder->id);
        $name      = $this->editor->addField($verbinder->id, $this->type('Text')->id, 'bezeichnung');
        $pole      = $this->editor->addField($verbinder->id, $wertTyp->id, 'polzahl');
        $reihen    = $this->editor->addField($verbinder->id, $wertTyp->id, 'reihen');

        $zahl = function (string $n, bool $mitEinheit) use ($wertTyp, $wert, $einheit, $polig): int {
            $id = $this->records->add(new NodeRecord(0, $wertTyp->id, 1, '2026-11-15 22:00:00', RecordType::User));
            $this->records->putValue(RelationRecord::direct($id, $wert->id, TypedValue::ofDecimal($n)));

            if ($mitEinheit) {
                $this->records->putValue(RelationRecord::direct($id, $einheit->id, TypedValue::ofReference($polig->id)));
            }

            return $id;
        };
        $satz = function (string $gesamt, ?string $zeilen) use ($leiste, $pole, $reihen, $zahl): int {
            $id = $this->records->add(new NodeRecord(0, $leiste->id, 1, '2026-11-15 22:00:00', RecordType::User));
            $this->records->putValue(RelationRecord::direct($id, $pole->id, TypedValue::ofRecordReference($zahl($gesamt, true))));

            if ($zeilen !== null) {
                $this->records->putValue(RelationRecord::direct($id, $reihen->id, TypedValue::ofRecordReference($zahl($zeilen, false))));
            }

            return $id;
        };
        $zwei   = $satz('40', '2');
        $ohne   = $satz('40', null);
        $schief = $satz('7', '2');

        $editor = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry());
        $editor->setMembers($verbinder, \Taxmod\Core\Model\NodeClass\Category::RASTER_FELDER, [$reihen->id, $pole->id]);
        $this->neuZeichnen();

        $texte = $this->rendering->summaryTextsOf([['relation' => $name, 'records' => [$zwei, $ohne, $schief], 'fields' => [Rendering::KNOTENNAME, $pole->id]]])[$name->id] ?? [];

        self::assertSame('Stiftleiste' . SummaryRenderer::SEPARATOR . '2×20 polig', $texte[$zwei] ?? null, 'two rows');
        self::assertSame('Stiftleiste' . SummaryRenderer::SEPARATOR . '1×40 polig', $texte[$ohne] ?? null, 'no rows = one row');
        self::assertSame('Stiftleiste' . SummaryRenderer::SEPARATOR . '7 polig', $texte[$schief] ?? null, 'an uneven split keeps the total');
    }

    /** D-1399: measure fields read as one word «6 × 6 × 13 mm»; an empty one drops out, a different unit keeps its own word. */
    #[Test]
    public function measure_fields_join_their_numbers_and_write_the_unit_once(): void
    {
        $einheiten = $this->editor->createNode('Base units', $this->branchRoot['constants']->id);
        $mm        = $this->editor->createNode('mm', $einheiten->id, \Taxmod\Core\Model\NodeClass\Unit::class);
        $cm        = $this->editor->createNode('cm', $einheiten->id, \Taxmod\Core\Model\NodeClass\Unit::class);
        $wertTyp   = $this->editor->createNode('Einheitenwert', $this->branchRoot['compositions']->id);
        $wert      = $this->editor->addField($wertTyp->id, $this->type('Decimal')->id, 'wert');
        $einheit   = $this->editor->addField($wertTyp->id, $einheiten->id, 'einheit', RelationKind::Aggregation);
        $schalter  = $this->thing('Schalter');
        $taster    = $this->editor->createNode('Taster', $schalter->id);
        $name      = $this->editor->addField($schalter->id, $this->type('Text')->id, 'bezeichnung');
        $laenge    = $this->editor->addField($schalter->id, $wertTyp->id, 'laenge');
        $breite    = $this->editor->addField($schalter->id, $wertTyp->id, 'breite');
        $hoehe     = $this->editor->addField($schalter->id, $wertTyp->id, 'hoehe');

        $zahl = function (string $n, Node $unit) use ($wertTyp, $wert, $einheit): int {
            $id = $this->records->add(new NodeRecord(0, $wertTyp->id, 1, '2026-11-16 11:00:00', RecordType::User));
            $this->records->putValue(RelationRecord::direct($id, $wert->id, TypedValue::ofDecimal($n)));
            $this->records->putValue(RelationRecord::direct($id, $einheit->id, TypedValue::ofReference($unit->id)));

            return $id;
        };
        $satz = function (array $masse) use ($taster, $zahl): int {
            $id = $this->records->add(new NodeRecord(0, $taster->id, 1, '2026-11-16 11:00:00', RecordType::User));

            foreach ($masse as [$feld, $n, $unit]) {
                $this->records->putValue(RelationRecord::direct($id, $feld->id, TypedValue::ofRecordReference($zahl($n, $unit))));
            }

            return $id;
        };
        $drei    = $satz([[$laenge, '6', $mm], [$breite, '6', $mm], [$hoehe, '4.3', $mm]]);
        $zwei    = $satz([[$laenge, '6', $mm], [$breite, '6', $mm]]);
        $gemischt = $satz([[$laenge, '6', $mm], [$hoehe, '1', $cm]]);

        $editor = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry());
        $editor->setMembers($schalter, \Taxmod\Core\Model\NodeClass\Category::MASS_FELDER, [$laenge->id, $breite->id, $hoehe->id]);
        $this->neuZeichnen();

        $texte = $this->rendering->summaryTextsOf([['relation' => $name, 'records' => [$drei, $zwei, $gemischt], 'fields' => [Rendering::KNOTENNAME, $laenge->id, $breite->id, $hoehe->id]]])[$name->id] ?? [];

        self::assertSame('Taster' . SummaryRenderer::SEPARATOR . '6 × 6 × 4.3 mm', $texte[$drei] ?? null, 'three measures, one unit');
        self::assertSame('Taster' . SummaryRenderer::SEPARATOR . '6 × 6 mm', $texte[$zwei] ?? null, 'an empty measure drops out');
        self::assertSame('Taster' . SummaryRenderer::SEPARATOR . '6 mm × 1 cm', $texte[$gemischt] ?? null, 'different units keep their own word');
    }

    /** D-1402: a part inside a name speaks with the choice made at the edge it is reached through; without one, its own word. */
    #[Test]
    public function a_part_inside_a_name_takes_the_choice_of_its_edge(): void
    {
        $text      = $this->type('Text');
        $reihe     = $this->thing('Pinbelegung');
        $pin       = $this->editor->addField($reihe->id, $text->id, 'pin');
        $signal    = $this->editor->addField($reihe->id, $text->id, 'signal');
        $display   = $this->thing('Display');
        $name      = $this->editor->addField($display->id, $text->id, 'bezeichnung');
        $belegung  = $this->editor->addField($display->id, $reihe->id, 'pinbelegung', RelationKind::Composition);
        $stecker   = $this->thing('Stecker');
        $sName     = $this->editor->addField($stecker->id, $text->id, 'bezeichnung');
        $sBelegung = $this->editor->addField($stecker->id, $reihe->id, 'pinbelegung', RelationKind::Composition);

        $satz = function (Node $an, $feld) use ($reihe, $pin, $signal): int {
            $id = $this->records->add(new NodeRecord(0, $an->id, 1, '2026-11-16 16:00:00', RecordType::User));

            foreach ([['1', 'GND'], ['2', 'VCC']] as [$p, $s]) {
                $teil = $this->records->add(new NodeRecord(0, $reihe->id, 1, '2026-11-16 16:00:00', RecordType::User));
                $this->records->putValue(RelationRecord::direct($teil, $pin->id, TypedValue::ofText($p)));
                $this->records->putValue(RelationRecord::direct($teil, $signal->id, TypedValue::ofText($s)));
                $this->records->putValue(RelationRecord::direct($id, $feld->id, TypedValue::ofRecordReference($teil)));
            }

            return $id;
        };
        $oled = $satz($display, $belegung);
        $atx  = $satz($stecker, $sBelegung);

        $editor = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry());
        $editor->setMembers($reihe, SummaryRenderer::FIELDS, [$signal->id], $belegung);
        $this->neuZeichnen();

        $texte = $this->rendering->summaryTextsOf([['relation' => $name, 'records' => [$oled], 'fields' => [$belegung->id]]])[$name->id] ?? [];
        self::assertSame('GND' . Rendering::LIST_JOINER . 'VCC', $texte[$oled] ?? null, 'the edge chooses the signal');

        $texte = $this->rendering->summaryTextsOf([['relation' => $sName, 'records' => [$atx], 'fields' => [$sBelegung->id]]])[$sName->id] ?? [];
        self::assertSame('1' . Rendering::LIST_JOINER . '2', $texte[$atx] ?? null, 'another edge keeps the own word');
    }

    /** D-1369: a member that already stands in the node's own list is still written at the edge when it is chosen there. */
    #[Test]
    public function choosing_at_an_edge_what_the_node_list_already_holds_composes_it(): void
    {
        $text   = $this->type('Text');
        $ende   = $this->thing('Steckseite');
        $kabel  = $this->thing('Kabel');
        $name   = $this->editor->addField($kabel->id, $text->id, 'bezeichnung');
        $enden  = $this->editor->addField($kabel->id, $ende->id, 'kabelenden', RelationKind::Composition);
        $laenge = $this->editor->addField($kabel->id, $text->id, 'laenge');

        $editor = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry());
        $editor->setMembers($kabel, SummaryRenderer::FIELDS, [$name->id, $enden->id, $laenge->id]);
        $editor->setMembers($kabel, SummaryRenderer::FIELDS, [$name->id, $laenge->id], $name);
        $this->neuZeichnen();
        self::assertSame([$name->id, $laenge->id], $this->rendering->zusammensetzungAn($name, $kabel->id));

        $editor->setMembers($kabel, SummaryRenderer::FIELDS, [$name->id, $enden->id, $laenge->id], $name);
        $this->neuZeichnen();
        self::assertSame([$name->id, $enden->id, $laenge->id], $this->rendering->zusammensetzungAn($name, $kabel->id), 'the ends join the composition');
    }

    /** D-1367: a node's own field choice beats its ancestor's at the target; only a choice at the edge speaks for all. */
    #[Test]
    public function a_records_own_node_chooses_its_words_before_the_target_does(): void
    {
        $text   = $this->type('Text');
        $ende   = $this->thing('Steckseite');
        $typ    = $this->editor->addField($ende->id, $text->id, 'steckertyp');
        $kabel  = $this->thing('Kabel');
        $usb    = $this->editor->createNode('USB-Kabel', $kabel->id);
        $enden  = $this->editor->addField($kabel->id, $ende->id, 'kabelenden', RelationKind::Composition);
        $laenge = $this->editor->addField($kabel->id, $text->id, 'laenge');
        $lager  = $this->thing('Lager');
        $bezug  = $this->editor->addField($lager->id, $kabel->id, 'material', RelationKind::Aggregation);

        $satz = function (Node $unter) use ($ende, $typ, $enden, $laenge): int {
            $teil = $this->records->add(new NodeRecord(0, $ende->id, 1, '2026-11-14 15:00:00', RecordType::User));
            $this->records->putValue(RelationRecord::direct($teil, $typ->id, TypedValue::ofText('USB-A')));
            $id = $this->records->add(new NodeRecord(0, $unter->id, 1, '2026-11-14 15:00:00', RecordType::User));
            $this->records->putValue(RelationRecord::direct($id, $enden->id, TypedValue::ofRecordReference($teil)));
            $this->records->putValue(RelationRecord::direct($id, $laenge->id, TypedValue::ofText('1 m')));

            return $id;
        };
        $amKabel = $satz($kabel);
        $amUsb   = $satz($usb);

        $editor = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry());
        $editor->setMembers($kabel, SummaryRenderer::FIELDS, [$laenge->id]);
        $editor->setMembers($usb, SummaryRenderer::FIELDS, [$enden->id, $laenge->id]);
        $this->neuZeichnen();

        $texte = $this->rendering->summaryTextsOf([['relation' => $bezug, 'records' => [$amKabel, $amUsb]]])[$bezug->id] ?? [];

        self::assertSame('1 m', $texte[$amKabel] ?? null, 'the target\'s own record takes the target\'s choice');
        self::assertSame('USB-A' . SummaryRenderer::SEPARATOR . '1 m', $texte[$amUsb] ?? null, 'the child\'s own choice wins over its ancestor\'s');

        $editor->setMembers($kabel, SummaryRenderer::FIELDS, [$enden->id], $bezug);
        $this->neuZeichnen();

        $texte = $this->rendering->summaryTextsOf([['relation' => $bezug, 'records' => [$amUsb]]])[$bezug->id] ?? [];

        self::assertSame('USB-A', $texte[$amUsb] ?? null, 'a choice at the edge speaks for every record');
    }

    /** ⚠️ *D-1175: «0.91 ″» im gerechneten Namen eines Displays — das Dezimalzeichen sagt der Rand, die Einheit ihren Abstand.* */
    #[Test]
    public function a_derived_name_writes_the_decimal_separator_the_boundary_gives(): void
    {
        $einheiten = $this->editor->createNode('Base units', $this->branchRoot['constants']->id);
        $zoll      = $this->editor->createNode('Zoll', $einheiten->id, \Taxmod\Core\Model\NodeClass\Unit::class);
        $wertTyp   = $this->editor->createNode('Einheitenwert', $this->branchRoot['compositions']->id);
        $wert      = $this->editor->addField($wertTyp->id, $this->type('Decimal')->id, 'wert');
        $einheit   = $this->editor->addField($wertTyp->id, $einheiten->id, 'einheit', RelationKind::Aggregation);
        $display   = $this->thing('Display');
        $diagonale = $this->editor->addField($display->id, $wertTyp->id, 'diagonale');

        $teil = $this->records->add(new NodeRecord(0, $wertTyp->id, 1, '2026-11-05 07:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($teil, $wert->id, TypedValue::ofDecimal('0.910')));
        $this->records->putValue(RelationRecord::direct($teil, $einheit->id, TypedValue::ofReference($zoll->id)));
        $satz = $this->records->add(new NodeRecord(0, $display->id, 1, '2026-11-05 07:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($satz, $diagonale->id, TypedValue::ofRecordReference($teil)));

        $name = function (string $dezimal) use ($einheiten, $diagonale, $satz): ?string {
            $rendering = new Rendering(
                $this->nodes,
                new FixedFramework($this->wurzel, $this->nodes->byId($this->wurzel->id + 1), $this->branchRoot, self::INSTALLATION, self::ROLE_IDS, ['units' => $einheiten]),
                ShippedRenderers::registry(),
                $this->typeNodes,
                new Labels($this->labelStore, 'en_US'),
                ShippedConverters::registry(),
                resolver: $this->resolver,
                relations: $this->relations,
                records: $this->records,
                addons: \Taxmod\Core\Addon\ShippedAddons::registry(),
                decimalSeparator: $dezimal,
            );

            return $rendering->summaryTextsOf([['relation' => $diagonale, 'records' => [$satz], 'fields' => [$diagonale->id]]])[$diagonale->id][$satz] ?? null;
        };

        self::assertSame('0.91 Zoll', $name('.'), 'ohne Angabe des Randes bleibt der Punkt, die Nullen am Ende fallen');
        self::assertSame('0,91 Zoll', $name(','), 'mit dem Komma der deutschen Website');

        // *Die Einheit sagt selbst, dass ihr Zeichen ohne Abstand an der Zahl steht — keine Einheit wird mit Namen erkannt.*
        (new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry()))->put($zoll, Rendering::DIREKT_AN_ZAHL, '1');
        $this->resolver->forget();

        self::assertSame('0,91Zoll', $name(','), 'mit «direkt_an_zahl» an der Einheit');
    }

    /**
     * D-150: the converter chosen at a unit value's node adds its code to the value's word — «100 nF (104)», «0.1 µF» the same code —
     * and a text that is stored (a calculated name) never carries it.
     */
    #[Test]
    public function a_unit_value_shows_the_code_of_the_converter_its_node_chose(): void
    {
        $einheiten = $this->editor->createNode('Base units', $this->branchRoot['constants']->id);
        $farad     = $this->editor->createNode('F', $einheiten->id, \Taxmod\Core\Model\NodeClass\Unit::class);
        $praefixe  = $this->editor->createNode('Prefixes', $this->branchRoot['constants']->id);
        $nano      = $this->editor->createNode('nano', $praefixe->id, \Taxmod\Core\Model\NodeClass\Constant::class);
        $mikro     = $this->editor->createNode('micro', $praefixe->id, \Taxmod\Core\Model\NodeClass\Constant::class);
        // ⚠️ *Wie live (gemessen 02.12.): die Teile liegen am allgemeinen Einheitenwert, das Feld zeigt auf sein Kind «Kapazität».*
        $allgemein  = $this->editor->createNode('Einheitenwert', $this->branchRoot['compositions']->id, \Taxmod\Core\Model\NodeClass\UnitValue::class);
        $zahl      = $this->editor->addField($allgemein->id, $this->type('Decimal')->id, 'zahl');
        $praefix   = $this->editor->addField($allgemein->id, $praefixe->id, 'praefix', RelationKind::Aggregation);
        $einheit   = $this->editor->addField($allgemein->id, $einheiten->id, 'einheit', RelationKind::Aggregation);
        $kapazitaet = $this->editor->createNode('Kapazität', $allgemein->id, \Taxmod\Core\Model\NodeClass\UnitValue::class);
        $bauteil   = $this->thing('Kondensatoren');
        $feld      = $this->editor->addField($bauteil->id, $kapazitaet->id, 'kapazitaet');
        $settings  = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry());

        foreach ([[$nano, '0.000000001'], [$mikro, '0.000001']] as [$knoten, $faktor]) {
            $settings->put($knoten, 'umrechnung', 'conversion');
            $settings->put($knoten, 'factor', $faktor);
        }

        $teil = function (string $wert, Node $vorsatz) use ($allgemein, $zahl, $praefix, $einheit, $farad, $bauteil, $feld): int {
            $id = $this->records->add(new NodeRecord(0, $allgemein->id, 1, '2026-12-02 15:00:00', RecordType::User));
            $this->records->putValue(RelationRecord::direct($id, $zahl->id, TypedValue::ofDecimal($wert)));
            $this->records->putValue(RelationRecord::direct($id, $praefix->id, TypedValue::ofReference($vorsatz->id)));
            $this->records->putValue(RelationRecord::direct($id, $einheit->id, TypedValue::ofReference($farad->id)));
            $satz = $this->records->add(new NodeRecord(0, $bauteil->id, 1, '2026-12-02 15:00:00', RecordType::User));
            $this->records->putValue(RelationRecord::direct($satz, $feld->id, TypedValue::ofRecordReference($id)));

            return $satz;
        };
        $hundertNano = $teil('100', $nano);
        $nullEinsMikro = $teil('0.1', $mikro);
        $krumm = $teil('1.05', $nano);

        $worte = function (bool $codes) use ($einheiten, $praefixe, $feld, $hundertNano, $nullEinsMikro, $krumm): array {
            $this->resolver->forget();
            $rendering = new Rendering(
                $this->nodes,
                new FixedFramework($this->wurzel, $this->nodes->byId($this->wurzel->id + 1), $this->branchRoot, self::INSTALLATION, self::ROLE_IDS, ['units' => $einheiten, 'prefixes' => $praefixe]),
                ShippedRenderers::registry(),
                $this->typeNodes,
                new Labels($this->labelStore, 'en_US'),
                ShippedConverters::registry(),
                resolver: $this->resolver,
                relations: $this->relations,
                records: $this->records,
            );

            // *Der Weg der Spalten und der Abfrage: die Sätze der Kondensatoren, mit genau diesem Feld.*
            return $rendering->summaryTextsOf([['relation' => $feld, 'records' => [$hundertNano, $nullEinsMikro, $krumm], 'fields' => [$feld->id]]], $codes)[$feld->id] ?? [];
        };

        $ohne = $worte(true);
        self::assertStringNotContainsString('(', $ohne[$hundertNano] ?? '', 'no converter chosen, no code');

        $settings->put($kapazitaet, 'converter', CapacitorCodeConverter::NAME);
        $mit = $worte(true);

        self::assertStringEndsWith('(104)', $mit[$hundertNano] ?? '', '100 nF');
        self::assertStringStartsWith('100 ', $mit[$hundertNano] ?? '');
        self::assertStringEndsWith('(104)', $mit[$nullEinsMikro] ?? '', '0.1 µF is the same capacitor');
        self::assertStringNotContainsString('(', $mit[$krumm] ?? '', '1.05 nF has no code and is not rounded into one');
        self::assertSame($ohne[$hundertNano] ?? null, $worte(false)[$hundertNano] ?? null, 'a stored text never carries the code');
    }

    /**
     * D-1643, Stefan 02.12. «1-4 ja»: a resistor shows its colour rings — value and tolerance of the record, the colours from the master
     * data «Farben» through the fields the settings name, never by a name in code.
     */
    #[Test]
    public function a_resistor_shows_its_rings_from_the_colour_table(): void
    {
        $einheiten = $this->editor->createNode('Base units', $this->branchRoot['constants']->id);
        $ohm       = $this->editor->createNode('Ohm', $einheiten->id, \Taxmod\Core\Model\NodeClass\Unit::class);
        $prozent   = $this->editor->createNode('Prozent', $einheiten->id, \Taxmod\Core\Model\NodeClass\Unit::class);
        $praefixe  = $this->editor->createNode('Prefixes', $this->branchRoot['constants']->id);
        $kilo      = $this->editor->createNode('kilo', $praefixe->id, \Taxmod\Core\Model\NodeClass\Constant::class);
        $settings  = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry());
        $settings->put($kilo, 'umrechnung', 'conversion');
        $settings->put($kilo, 'factor', '1000');

        $bereich = $this->editor->createNode('Bereich', $this->branchRoot['compositions']->id, \Taxmod\Core\Model\NodeClass\UnitValue::class);
        $von     = $this->editor->addField($bereich->id, $this->type('Decimal')->id, 'von');
        $bis     = $this->editor->addField($bereich->id, $this->type('Decimal')->id, 'bis');
        $bEinheit = $this->editor->addField($bereich->id, $einheiten->id, 'einheit', RelationKind::Aggregation);
        // *Wie live: die Teile liegen am allgemeinen Einheitenwert, das Feld zeigt auf sein Kind «Widerstand».*
        $allgemein  = $this->editor->createNode('Einheitenwert', $this->branchRoot['compositions']->id, \Taxmod\Core\Model\NodeClass\UnitValue::class);
        $zahl    = $this->editor->addField($allgemein->id, $this->type('Decimal')->id, 'zahl');
        $praefix = $this->editor->addField($allgemein->id, $praefixe->id, 'praefix', RelationKind::Aggregation);
        $einheit = $this->editor->addField($allgemein->id, $einheiten->id, 'einheit', RelationKind::Aggregation);
        $widerstand = $this->editor->createNode('Widerstand', $allgemein->id, \Taxmod\Core\Model\NodeClass\UnitValue::class);

        $farben   = $this->thing('Farben');
        $fName    = $this->editor->addField($farben->id, $this->type('Text')->id, 'bezeichnung');
        $fWert    = $this->editor->addField($farben->id, $this->type('Integer')->id, 'farbcode_wert');
        $fTol     = $this->editor->addField($farben->id, $bereich->id, 'farbcode_toleranz');
        $fFarbe   = $this->editor->addField($farben->id, $this->type('color')->id, 'farbwert');

        $bauteile = $this->thing('Widerstände');
        $wertFeld = $this->editor->addField($bauteile->id, $widerstand->id, 'widerstandswert');
        $tolFeld  = $this->editor->addField($bauteile->id, $bereich->id, 'toleranz');

        $spanne = function (string $weite) use ($bereich, $von, $bis, $bEinheit, $prozent): int {
            $id = $this->records->add(new NodeRecord(0, $bereich->id, 1, '2026-12-02 15:00:00', RecordType::User));
            $this->records->putValue(RelationRecord::direct($id, $von->id, TypedValue::ofDecimal('-' . $weite)));
            $this->records->putValue(RelationRecord::direct($id, $bis->id, TypedValue::ofDecimal($weite)));
            $this->records->putValue(RelationRecord::direct($id, $bEinheit->id, TypedValue::ofReference($prozent->id)));

            return $id;
        };

        foreach ([['gelb', 4, '#ffff00', null], ['violett', 7, '#800080', null], ['rot', 2, '#ff0000', null], ['gold', -1, '#d4af37', '5']] as [$name, $wert, $hex, $tol]) {
            $id = $this->records->add(new NodeRecord(0, $farben->id, 1, '2026-12-02 15:00:00', RecordType::User));
            $this->records->putValue(RelationRecord::direct($id, $fName->id, TypedValue::ofText($name)));
            $this->records->putValue(RelationRecord::direct($id, $fWert->id, TypedValue::ofInt($wert)));
            $this->records->putValue(RelationRecord::direct($id, $fFarbe->id, TypedValue::ofText($hex)));

            if ($tol !== null) {
                $this->records->putValue(RelationRecord::direct($id, $fTol->id, TypedValue::ofRecordReference($spanne($tol))));
            }
        }

        $teil = $this->records->add(new NodeRecord(0, $allgemein->id, 1, '2026-12-02 15:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($teil, $zahl->id, TypedValue::ofDecimal('4.7')));
        $this->records->putValue(RelationRecord::direct($teil, $praefix->id, TypedValue::ofReference($kilo->id)));
        $this->records->putValue(RelationRecord::direct($teil, $einheit->id, TypedValue::ofReference($ohm->id)));
        $satz = $this->records->add(new NodeRecord(0, $bauteile->id, 1, '2026-12-02 15:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($satz, $wertFeld->id, TypedValue::ofRecordReference($teil)));
        $this->records->putValue(RelationRecord::direct($satz, $tolFeld->id, TypedValue::ofRecordReference($spanne('5'))));

        $gezeigt = function () use ($einheiten, $praefixe, $bauteile, $wertFeld, $tolFeld, $satz): string {
            $this->resolver->forget();
            $rendering = new Rendering(
                $this->nodes,
                new FixedFramework($this->wurzel, $this->nodes->byId($this->wurzel->id + 1), $this->branchRoot, self::INSTALLATION, self::ROLE_IDS, ['units' => $einheiten, 'prefixes' => $praefixe]),
                ShippedRenderers::registry(),
                $this->typeNodes,
                new Labels($this->labelStore, 'en_US'),
                ShippedConverters::registry(),
                resolver: $this->resolver,
                relations: $this->relations,
                records: $this->records,
            );

            $werte = [];

            foreach ($this->records->valuesOf($satz) as $zeile) {
                $werte[$zeile->relationId] = $zeile->value;
            }

            return implode('', array_map(static fn ($f): string => \Taxmod\WordPress\Draw\Markup::of($f->result), $rendering->fieldsFor([$wertFeld, $tolFeld], $werte, Purpose::Display, recordId: $satz)));
        };

        self::assertStringNotContainsString('taxmod-bands', $gezeigt(), 'no converter chosen, no rings');

        $settings->put($widerstand, 'converter', \Taxmod\Core\Converter\ResistorColourCodeConverter::NAME);
        $settings->put($widerstand, \Taxmod\Core\Model\NodeClass\UnitValue::FARBCODE_WERT, (string) $fWert->id);
        $settings->put($widerstand, \Taxmod\Core\Model\NodeClass\UnitValue::FARBCODE_TOLERANZ, (string) $fTol->id);
        $ohneToleranz = $gezeigt();

        self::assertMatchesRegularExpression('/title="gelb · violett · rot"/', $ohneToleranz, 'without the use site naming the tolerance: three rings');

        $settings->put($widerstand, \Taxmod\Core\Model\NodeClass\UnitValue::TOLERANZ_FELD, (string) $tolFeld->id, $wertFeld);
        $html = $gezeigt();

        self::assertMatchesRegularExpression('/title="gelb · violett · rot · gold"/', $html, '4.7 kΩ ±5 %');
        self::assertStringContainsString('--taxmod-band:#ffff00', $html, 'the colour comes from the table');
        self::assertSame(4, substr_count($html, 'class="taxmod-band"'));
    }

    /** D-1389, his word 2026-11-15: «raster mass sollte default bei präfix milli haben also mm». */
    #[Test]
    public function an_empty_unit_value_shows_the_prefix_its_field_presets(): void
    {
        $einheiten = $this->editor->createNode('Base units', $this->branchRoot['constants']->id);
        $meter     = $this->editor->createNode('m', $einheiten->id, \Taxmod\Core\Model\NodeClass\Unit::class);
        $praefixe  = $this->editor->createNode('Prefixes', $this->branchRoot['constants']->id);
        $milli     = $this->editor->createNode('milli', $praefixe->id, \Taxmod\Core\Model\NodeClass\Constant::class);
        $this->editor->createNode('kilo', $praefixe->id, \Taxmod\Core\Model\NodeClass\Constant::class);
        $laenge    = $this->editor->createNode('Länge', $this->branchRoot['compositions']->id, \Taxmod\Core\Model\NodeClass\UnitValue::class);
        $this->editor->addField($laenge->id, $this->type('Decimal')->id, 'zahl');
        $this->editor->addField($laenge->id, $praefixe->id, 'praefix', RelationKind::Aggregation);
        $this->editor->addField($laenge->id, $einheiten->id, 'einheit', RelationKind::Aggregation);
        $display   = $this->thing('Display');
        $feld      = $this->editor->addField($display->id, $laenge->id, 'raster');
        $settings  = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry());
        $settings->put($meter, 'mit_praefix', '1');
        $settings->put($laenge, \Taxmod\Core\Model\NodeClass\UnitValue::ERLAUBTE_EINHEITEN, (string) $meter->id, $feld);

        $markup = function () use ($einheiten, $praefixe, $feld): string {
            $this->resolver->forget();
            $rendering = new Rendering(
                $this->nodes,
                new FixedFramework($this->wurzel, $this->nodes->byId($this->wurzel->id + 1), $this->branchRoot, self::INSTALLATION, self::ROLE_IDS, ['units' => $einheiten, 'prefixes' => $praefixe]),
                ShippedRenderers::registry(),
                $this->typeNodes,
                new Labels($this->labelStore, 'en_US'),
                ShippedConverters::registry(),
                resolver: $this->resolver,
                relations: $this->relations,
                records: $this->records,
            );

            return \Taxmod\WordPress\Draw\Markup::of($rendering->fieldsFor([$feld], [], Purpose::Edit, 'v')[0]->result);
        };

        $selected = static fn (string $html, int $id): bool => (bool) preg_match('/<option[^>]*value="' . $id . '"[^>]*selected/', $html);

        self::assertFalse($selected($markup(), $milli->id), 'without a preset no prefix is chosen');

        $settings->put($laenge, \Taxmod\Core\Model\NodeClass\UnitValue::VORGABE_PRAEFIX, (string) $milli->id, $feld);

        self::assertTrue($selected($markup(), $milli->id), 'the field presets «milli», the empty part shows it');
    }

    /** D-1678, his word 2026-12-03: «wärung hat kein präfix» — a money field offers no prefix choice. */
    #[Test]
    public function a_unit_value_whose_allowed_units_take_no_prefix_draws_no_prefix_choice(): void
    {
        $einheiten = $this->editor->createNode('Base units', $this->branchRoot['constants']->id);
        $euro      = $this->editor->createNode('Euro', $einheiten->id, \Taxmod\Core\Model\NodeClass\Unit::class);
        $dollar    = $this->editor->createNode('US Dollar', $einheiten->id, \Taxmod\Core\Model\NodeClass\Unit::class);
        $praefixe  = $this->editor->createNode('Prefixes', $this->branchRoot['constants']->id);
        $this->editor->createNode('kilo', $praefixe->id, \Taxmod\Core\Model\NodeClass\Constant::class);
        $preis     = $this->editor->createNode('Preis', $this->branchRoot['compositions']->id, \Taxmod\Core\Model\NodeClass\UnitValue::class);
        $this->editor->addField($preis->id, $this->type('Decimal')->id, 'betrag');
        $praefix   = $this->editor->addField($preis->id, $praefixe->id, 'praefix', RelationKind::Aggregation);
        $this->editor->addField($preis->id, $einheiten->id, 'einheit', RelationKind::Aggregation);
        $kauf      = $this->thing('Kauf');
        $feld      = $this->editor->addField($kauf->id, $preis->id, 'preis');
        $settings  = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry());

        $markup = function (Purpose $purpose = Purpose::Edit) use ($einheiten, $praefixe, $feld): string {
            $this->resolver->forget();
            $rendering = new Rendering(
                $this->nodes,
                new FixedFramework($this->wurzel, $this->nodes->byId($this->wurzel->id + 1), $this->branchRoot, self::INSTALLATION, self::ROLE_IDS, ['units' => $einheiten, 'prefixes' => $praefixe]),
                ShippedRenderers::registry(),
                $this->typeNodes,
                new Labels($this->labelStore, 'en_US'),
                ShippedConverters::registry(),
                resolver: $this->resolver,
                relations: $this->relations,
                records: $this->records,
            );

            return \Taxmod\WordPress\Draw\Markup::of($rendering->fieldsFor([$feld], [], $purpose, 'v')[0]->result);
        };

        $praefixFeld = '[' . $praefix->id . ']';

        self::assertStringContainsString($praefixFeld, $markup(), 'nothing named: every unit, and some take a prefix');

        $settings->setMembers($preis, \Taxmod\Core\Model\NodeClass\UnitValue::ERLAUBTE_EINHEITEN, [$euro->id, $dollar->id], $feld);

        self::assertStringNotContainsString($praefixFeld, $markup(), 'only currencies allowed: no prefix choice');

        $settings->put($dollar, 'mit_praefix', '1');

        self::assertStringContainsString($praefixFeld, $markup(), 'one allowed unit takes a prefix: the choice stays');
    }

    /** D-1667, his word 2026-12-03: «aber stück sollte vorbeleter standard sein» — the data element presets its unit. */
    #[Test]
    public function an_empty_unit_value_shows_the_unit_its_element_presets(): void
    {
        $einheiten = $this->editor->createNode('Base units', $this->branchRoot['constants']->id);
        $meter     = $this->editor->createNode('m', $einheiten->id, \Taxmod\Core\Model\NodeClass\Unit::class);
        $stueck    = $this->editor->createNode('Stk', $einheiten->id, \Taxmod\Core\Model\NodeClass\Unit::class);
        $praefixe  = $this->editor->createNode('Prefixes', $this->branchRoot['constants']->id);
        $menge     = $this->editor->createNode('Menge', $this->branchRoot['compositions']->id, \Taxmod\Core\Model\NodeClass\UnitValue::class);
        $this->editor->addField($menge->id, $this->type('Decimal')->id, 'zahl');
        $this->editor->addField($menge->id, $praefixe->id, 'praefix', RelationKind::Aggregation);
        $this->editor->addField($menge->id, $einheiten->id, 'einheit', RelationKind::Aggregation);
        $feld      = $this->editor->addField($this->thing('Display')->id, $menge->id, 'anzahl');
        $settings  = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry());

        $markup = function () use ($einheiten, $praefixe, $feld): string {
            $this->resolver->forget();
            $rendering = new Rendering(
                $this->nodes,
                new FixedFramework($this->wurzel, $this->nodes->byId($this->wurzel->id + 1), $this->branchRoot, self::INSTALLATION, self::ROLE_IDS, ['units' => $einheiten, 'prefixes' => $praefixe]),
                ShippedRenderers::registry(),
                $this->typeNodes,
                new Labels($this->labelStore, 'en_US'),
                ShippedConverters::registry(),
                resolver: $this->resolver,
                relations: $this->relations,
                records: $this->records,
            );

            return \Taxmod\WordPress\Draw\Markup::of($rendering->fieldsFor([$feld], [], Purpose::Edit, 'v')[0]->result);
        };

        $selected = static fn (string $html, int $id): bool => (bool) preg_match('/<option[^>]*value="' . $id . '"[^>]*selected/', $html);

        self::assertFalse($selected($markup(), $stueck->id), 'without a preset «Stk» is not chosen');

        $settings->put($menge, \Taxmod\Core\Model\NodeClass\UnitValue::VORGABE_EINHEIT, (string) $stueck->id);

        self::assertTrue($selected($markup(), $stueck->id), 'the element presets «Stk», the empty part shows it');
        self::assertFalse($selected($markup(), $meter->id));
    }

    /** F55, his word 2026-12-19: «bei Stück gibt's eigentlich kein Präfix» — the preset unit decides the prefix choice of an empty part. */
    #[Test]
    public function an_empty_unit_value_whose_preset_unit_takes_no_prefix_draws_no_prefix_choice(): void
    {
        $einheiten = $this->editor->createNode('Base units', $this->branchRoot['constants']->id);
        $meter     = $this->editor->createNode('m', $einheiten->id, \Taxmod\Core\Model\NodeClass\Unit::class);
        $stueck    = $this->editor->createNode('Stk', $einheiten->id, \Taxmod\Core\Model\NodeClass\Unit::class);
        $praefixe  = $this->editor->createNode('Prefixes', $this->branchRoot['constants']->id);
        $this->editor->createNode('kilo', $praefixe->id, \Taxmod\Core\Model\NodeClass\Constant::class);
        $menge     = $this->editor->createNode('Menge', $this->branchRoot['compositions']->id, \Taxmod\Core\Model\NodeClass\UnitValue::class);
        $this->editor->addField($menge->id, $this->type('Decimal')->id, 'zahl');
        $praefix   = $this->editor->addField($menge->id, $praefixe->id, 'praefix', RelationKind::Aggregation);
        $this->editor->addField($menge->id, $einheiten->id, 'einheit', RelationKind::Aggregation);
        $feld      = $this->editor->addField($this->thing('Display')->id, $menge->id, 'anzahl');
        $settings  = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry());
        $settings->put($meter, 'mit_praefix', '1');

        $markup = function () use ($einheiten, $praefixe, $feld): string {
            $this->resolver->forget();
            $rendering = new Rendering(
                $this->nodes,
                new FixedFramework($this->wurzel, $this->nodes->byId($this->wurzel->id + 1), $this->branchRoot, self::INSTALLATION, self::ROLE_IDS, ['units' => $einheiten, 'prefixes' => $praefixe]),
                ShippedRenderers::registry(),
                $this->typeNodes,
                new Labels($this->labelStore, 'en_US'),
                ShippedConverters::registry(),
                resolver: $this->resolver,
                relations: $this->relations,
                records: $this->records,
            );

            return \Taxmod\WordPress\Draw\Markup::of($rendering->fieldsFor([$feld], [], Purpose::Edit, 'v')[0]->result);
        };

        $praefixFeld = '[' . $praefix->id . ']';

        self::assertStringContainsString($praefixFeld, $markup(), 'no unit chosen or preset: the prefix choice stays');

        $settings->put($menge, \Taxmod\Core\Model\NodeClass\UnitValue::VORGABE_EINHEIT, (string) $stueck->id);

        self::assertStringNotContainsString($praefixFeld, $markup(), 'preset «Stk» takes no prefix: no prefix choice');

        $settings->put($menge, \Taxmod\Core\Model\NodeClass\UnitValue::VORGABE_EINHEIT, (string) $meter->id);

        self::assertStringContainsString($praefixFeld, $markup(), 'preset «m» takes prefixes: the choice stays');
    }

    /** F55: with named units the prefix choice follows the unit on the page — the unit select carries what each unit allows. */
    #[Test]
    public function a_unit_value_with_named_units_lets_the_prefix_follow_the_unit(): void
    {
        $einheiten = $this->editor->createNode('Base units', $this->branchRoot['constants']->id);
        $meter     = $this->editor->createNode('m', $einheiten->id, \Taxmod\Core\Model\NodeClass\Unit::class);
        $stueck    = $this->editor->createNode('Stk', $einheiten->id, \Taxmod\Core\Model\NodeClass\Unit::class);
        $praefixe  = $this->editor->createNode('Prefixes', $this->branchRoot['constants']->id);
        $kilo      = $this->editor->createNode('kilo', $praefixe->id, \Taxmod\Core\Model\NodeClass\Constant::class);
        $menge     = $this->editor->createNode('Menge', $this->branchRoot['compositions']->id, \Taxmod\Core\Model\NodeClass\UnitValue::class);
        $this->editor->addField($menge->id, $this->type('Decimal')->id, 'zahl');
        $praefix   = $this->editor->addField($menge->id, $praefixe->id, 'praefix', RelationKind::Aggregation);
        $this->editor->addField($menge->id, $einheiten->id, 'einheit', RelationKind::Aggregation);
        $feld      = $this->editor->addField($this->thing('Display')->id, $menge->id, 'anzahl');
        $settings  = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry());
        $settings->put($meter, 'mit_praefix', '1');
        $settings->setMembers($menge, \Taxmod\Core\Model\NodeClass\UnitValue::ERLAUBTE_EINHEITEN, [$meter->id, $stueck->id], $feld);
        $settings->put($menge, \Taxmod\Core\Model\NodeClass\UnitValue::VORGABE_EINHEIT, (string) $stueck->id);

        $this->resolver->forget();
        $rendering = new Rendering(
            $this->nodes,
            new FixedFramework($this->wurzel, $this->nodes->byId($this->wurzel->id + 1), $this->branchRoot, self::INSTALLATION, self::ROLE_IDS, ['units' => $einheiten, 'prefixes' => $praefixe]),
            ShippedRenderers::registry(),
            $this->typeNodes,
            new Labels($this->labelStore, 'en_US'),
            ShippedConverters::registry(),
            resolver: $this->resolver,
            relations: $this->relations,
            records: $this->records,
        );
        $html = \Taxmod\WordPress\Draw\Markup::of($rendering->fieldsFor([$feld], [], Purpose::Edit, 'v')[0]->result);

        self::assertMatchesRegularExpression('/<span class="taxmod-unit-prefix" hidden><select name="[^"]*\[' . $praefix->id . '\]"/', $html, 'preset «Stk»: the prefix is there, hidden');
        self::assertStringContainsString('<option value="' . $kilo->id . '">', $html, 'it offers what «m» allows');
        self::assertStringContainsString('data-taxmod-prefix-field="' . $praefix->id . '"', $html);
        self::assertStringContainsString('data-taxmod-unit-prefixes="{&quot;' . $meter->id . '&quot;:[' . $kilo->id . '],&quot;' . $stueck->id . '&quot;:[]}"', $html, 'the unit select says what each unit allows');
    }

    /** D-1379: a group narrows a choice to its branches and presets one; a group without a word offers everything. */
    #[Test]
    public function a_group_offers_only_its_branches_of_a_choice_and_presets_one(): void
    {
        $formen  = $this->editor->createNode('Bauformen', $this->branchRoot['constants']->id, \Taxmod\Core\Model\NodeClass\Choice::class);
        $smd     = $this->editor->createNode('SMD', $formen->id, \Taxmod\Core\Model\NodeClass\Choice::class);
        $tht     = $this->editor->createNode('THT', $formen->id, \Taxmod\Core\Model\NodeClass\Choice::class);
        $o0603   = $this->editor->createNode('0603', $smd->id, \Taxmod\Core\Model\NodeClass\Constant::class);
        $allg    = $this->editor->createNode('THT allgemein', $tht->id, \Taxmod\Core\Model\NodeClass\Constant::class);
        $axial   = $this->editor->createNode('axial', $tht->id, \Taxmod\Core\Model\NodeClass\Constant::class);
        $bauteil = $this->thing('Widerstände');
        $feld    = $this->editor->addField($bauteil->id, $formen->id, 'Bauform', RelationKind::Aggregation);
        $gruppe  = $this->editor->createNode('THT-Widerstände', $bauteil->id);
        $settings = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry());

        $markup = function (int $knoten) use ($feld): string {
            $this->resolver->forget();
            $rendering = new Rendering(
                $this->nodes,
                $this->framework,
                ShippedRenderers::registry(),
                $this->typeNodes,
                new Labels($this->labelStore, 'en_US'),
                ShippedConverters::registry(),
                resolver: $this->resolver,
                relations: $this->relations,
                records: $this->records,
            );

            return \Taxmod\WordPress\Draw\Markup::of($rendering->fieldsFor([$feld], [], Purpose::Edit, 'v', forNode: $knoten)[0]->result);
        };
        $bietet   = static fn (string $html, int $id): bool => (bool) preg_match('/<option[^>]*value="' . $id . '"/', $html);
        $gewaehlt = static fn (string $html, int $id): bool => (bool) preg_match('/<option[^>]*value="' . $id . '"[^>]*selected/', $html);

        $settings->setMembers($bauteil, \Taxmod\Core\Model\NodeClass\Category::WAHL_UNTER, [$tht->id], $feld);
        $settings->setMembers($bauteil, \Taxmod\Core\Model\NodeClass\Category::WAHL_VORGABE, [$allg->id], $feld);

        $html = $markup($gruppe->id);
        self::assertTrue($bietet($html, $axial->id), 'a THT package is offered below the group');
        self::assertFalse($bietet($html, $o0603->id), 'an SMD package is not');
        self::assertTrue($gewaehlt($html, $allg->id), 'the preset stands chosen while the record holds none');
    }

    /** ⚠️ *D-1189, sein Wort: «20 Zeichen · 4 Zeichen sind 4 zeilen a 20 zeichen 4x20 würde mir reichen».* */
    #[Test]
    public function a_grid_joins_its_two_numbers_with_the_sign_its_node_names(): void
    {
        $einheiten = $this->editor->createNode('Base units', $this->branchRoot['constants']->id);
        $zeichen   = $this->editor->createNode('Zeichen', $einheiten->id, \Taxmod\Core\Model\NodeClass\Unit::class);
        $raster    = $this->editor->createNode('Raster', $this->branchRoot['compositions']->id, \Taxmod\Core\Model\NodeClass\UnitValue::class);
        $zeilen    = $this->editor->addField($raster->id, $this->type('Decimal')->id, 'zeilen');
        $spalten   = $this->editor->addField($raster->id, $this->type('Decimal')->id, 'spalten');
        $einheit   = $this->editor->addField($raster->id, $einheiten->id, 'einheit', RelationKind::Aggregation);
        $display   = $this->thing('Display');
        $feld      = $this->editor->addField($display->id, $raster->id, 'raster');

        $teil = $this->records->add(new NodeRecord(0, $raster->id, 1, '2026-11-06 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($teil, $zeilen->id, TypedValue::ofDecimal('4')));
        $this->records->putValue(RelationRecord::direct($teil, $spalten->id, TypedValue::ofDecimal('20')));
        $this->records->putValue(RelationRecord::direct($teil, $einheit->id, TypedValue::ofReference($zeichen->id)));
        $satz = $this->records->add(new NodeRecord(0, $display->id, 1, '2026-11-06 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($satz, $feld->id, TypedValue::ofRecordReference($teil)));

        $name = function () use ($einheiten, $feld, $satz): ?string {
            $this->resolver->forget();
            $rendering = new Rendering(
                $this->nodes,
                new FixedFramework($this->wurzel, $this->nodes->byId($this->wurzel->id + 1), $this->branchRoot, self::INSTALLATION, self::ROLE_IDS, ['units' => $einheiten]),
                ShippedRenderers::registry(),
                $this->typeNodes,
                new Labels($this->labelStore, 'en_US'),
                ShippedConverters::registry(),
                resolver: $this->resolver,
                relations: $this->relations,
                records: $this->records,
                addons: \Taxmod\Core\Addon\ShippedAddons::registry(),
            );

            return $rendering->summaryTextsOf([['relation' => $feld, 'records' => [$satz], 'fields' => [$feld->id]]])[$feld->id][$satz] ?? null;
        };

        self::assertSame('4 … 20 Zeichen', $name(), 'ohne Verbinder sind zwei Zahlen ein Bereich');
        (new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry()))->put($raster, Rendering::ZAHLEN_VERBINDER, '×');
        self::assertSame('4 × 20 Zeichen', $name(), 'der Knoten «Raster» sagt «×», gesetzt wie ein Malzeichen (D-1194)');
    }

    /** D-1715 in the summary too: Earth r42 showed «1,1 €» in the choice of shipping methods, where the data element asks for 2. */
    #[Test]
    public function a_summary_shows_the_decimals_its_data_element_asks_for(): void
    {
        $einheiten = $this->editor->createNode('Base units', $this->branchRoot['constants']->id);
        $euro      = $this->editor->createNode('€', $einheiten->id, \Taxmod\Core\Model\NodeClass\Unit::class);
        $geld      = $this->editor->createNode('Geldbetrag', $this->branchRoot['compositions']->id, \Taxmod\Core\Model\NodeClass\UnitValue::class);
        $betrag    = $this->editor->addField($geld->id, $this->type('Decimal')->id, 'wert');
        $einheit   = $this->editor->addField($geld->id, $einheiten->id, 'einheit', RelationKind::Aggregation);
        $preis     = $this->thing('Preis');
        $feld      = $this->editor->addField($preis->id, $geld->id, 'betrag');

        $teil = $this->records->add(new NodeRecord(0, $geld->id, 1, '2026-12-29 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($teil, $betrag->id, TypedValue::ofDecimal('1.1')));
        $this->records->putValue(RelationRecord::direct($teil, $einheit->id, TypedValue::ofReference($euro->id)));
        $satz = $this->records->add(new NodeRecord(0, $preis->id, 1, '2026-12-29 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($satz, $feld->id, TypedValue::ofRecordReference($teil)));

        $wort = function () use ($einheiten, $feld, $satz): ?string {
            $this->resolver->forget();
            $rendering = new Rendering(
                $this->nodes,
                new FixedFramework($this->wurzel, $this->nodes->byId($this->wurzel->id + 1), $this->branchRoot, self::INSTALLATION, self::ROLE_IDS, ['units' => $einheiten]),
                ShippedRenderers::registry(),
                $this->typeNodes,
                new Labels($this->labelStore, 'en_US'),
                ShippedConverters::registry(),
                resolver: $this->resolver,
                relations: $this->relations,
                records: $this->records,
                addons: \Taxmod\Core\Addon\ShippedAddons::registry(),
            );

            return $rendering->summaryTextsOf([['relation' => $feld, 'records' => [$satz], 'fields' => [$feld->id]]])[$feld->id][$satz] ?? null;
        };

        self::assertSame('1.1 €', $wort(), 'as stored while the data element asks for nothing');
        (new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry()))->put($geld, \Taxmod\Core\Model\NodeClass\UnitValue::MIN_NACHKOMMASTELLEN, '2');
        self::assertSame('1.10 €', $wort(), '«Geldbetrag» asks for 2 decimals, the summary shows them');
    }

    /** D-1715 at the field's target: Earth r44 — the Kompaktbrief's price part lies at the general unit value, its field points at «Preis». */
    #[Test]
    public function a_part_at_the_general_unit_value_shows_the_decimals_of_its_fields_target(): void
    {
        $einheiten = $this->editor->createNode('Base units', $this->branchRoot['constants']->id);
        $euro      = $this->editor->createNode('€', $einheiten->id, \Taxmod\Core\Model\NodeClass\Unit::class);
        $allgemein = $this->editor->createNode('Einheitenwert', $this->branchRoot['compositions']->id, \Taxmod\Core\Model\NodeClass\UnitValue::class);
        $betrag    = $this->editor->addField($allgemein->id, $this->type('Decimal')->id, 'wert');
        $einheit   = $this->editor->addField($allgemein->id, $einheiten->id, 'einheit', RelationKind::Aggregation);
        $geld      = $this->editor->createNode('Geldbetrag', $allgemein->id, \Taxmod\Core\Model\NodeClass\UnitValue::class);
        $preisWert = $this->editor->createNode('Preis', $geld->id, \Taxmod\Core\Model\NodeClass\UnitValue::class);
        $brief     = $this->thing('Briefprodukt');
        $feld      = $this->editor->addField($brief->id, $preisWert->id, 'Preis');

        $teil = $this->records->add(new NodeRecord(0, $allgemein->id, 1, '2026-12-29 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($teil, $betrag->id, TypedValue::ofDecimal('1.1')));
        $this->records->putValue(RelationRecord::direct($teil, $einheit->id, TypedValue::ofReference($euro->id)));
        $satz = $this->records->add(new NodeRecord(0, $brief->id, 1, '2026-12-29 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($satz, $feld->id, TypedValue::ofRecordReference($teil)));

        $wort = function () use ($einheiten, $feld, $satz): ?string {
            $this->resolver->forget();
            $rendering = new Rendering($this->nodes, new FixedFramework($this->wurzel, $this->nodes->byId($this->wurzel->id + 1), $this->branchRoot, self::INSTALLATION, self::ROLE_IDS, ['units' => $einheiten]), ShippedRenderers::registry(), $this->typeNodes, new Labels($this->labelStore, 'en_US'), ShippedConverters::registry(), resolver: $this->resolver, relations: $this->relations, records: $this->records, addons: \Taxmod\Core\Addon\ShippedAddons::registry());

            return $rendering->summaryTextsOf([['relation' => $feld, 'records' => [$satz], 'fields' => [$feld->id]]])[$feld->id][$satz] ?? null;
        };

        self::assertSame('1.1 €', $wort(), 'as stored while nothing asks for more');
        (new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry()))->put($geld, \Taxmod\Core\Model\NodeClass\UnitValue::MIN_NACHKOMMASTELLEN, '2');
        self::assertSame('1.10 €', $wort(), 'the field points at «Preis» below «Geldbetrag» 2 — the part at the general unit value follows it');

        // Earth r45: the owner's page — its preview draws the unit value part by its summary, asked of the part alone.
        $this->resolver->forget();
        $rendering = new Rendering($this->nodes, new FixedFramework($this->wurzel, $this->nodes->byId($this->wurzel->id + 1), $this->branchRoot, self::INSTALLATION, self::ROLE_IDS, ['units' => $einheiten]), ShippedRenderers::registry(), $this->typeNodes, new Labels($this->labelStore, 'en_US'), ShippedConverters::registry(), resolver: $this->resolver, relations: $this->relations, records: $this->records, addons: \Taxmod\Core\Addon\ShippedAddons::registry());
        $felder = $this->editor->fieldsOf($brief->id);
        $html   = \Taxmod\WordPress\Draw\Markup::of($rendering->nodeAsForm($brief, $felder, [$feld->id => TypedValue::ofRecordReference($teil)], Purpose::Display, '', '', \Taxmod\Core\Renderer\Level::Admin, false, '', $rendering->partsOfRecord($satz, $felder), recordId: $satz));
        self::assertStringContainsString('1.10', $html, 'the preview of the owner shows the part as its field\'s target asks');
    }

    /** D-1715 at the data element's own records too: Earth r43 still read «1,1 €» in the preview and the list of records. */
    #[Test]
    public function a_data_elements_own_record_shows_the_decimals_it_asks_for(): void
    {
        $einheiten = $this->editor->createNode('Base units', $this->branchRoot['constants']->id);
        $euro      = $this->editor->createNode('€', $einheiten->id, \Taxmod\Core\Model\NodeClass\Unit::class);
        $geld      = $this->editor->createNode('Geldbetrag', $this->branchRoot['compositions']->id, \Taxmod\Core\Model\NodeClass\UnitValue::class);
        $betrag    = $this->editor->addField($geld->id, $this->type('Decimal')->id, 'wert');
        $einheit   = $this->editor->addField($geld->id, $einheiten->id, 'einheit', RelationKind::Aggregation);
        $teil      = $this->records->add(new NodeRecord(0, $geld->id, 1, '2026-12-29 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($teil, $betrag->id, TypedValue::ofDecimal('1.1')));
        $this->records->putValue(RelationRecord::direct($teil, $einheit->id, TypedValue::ofReference($euro->id)));

        $html = function () use ($einheiten, $geld, $betrag, $einheit, $euro, $teil): string {
            $this->resolver->forget();
            $rendering = new Rendering($this->nodes, new FixedFramework($this->wurzel, $this->nodes->byId($this->wurzel->id + 1), $this->branchRoot, self::INSTALLATION, self::ROLE_IDS, ['units' => $einheiten]), ShippedRenderers::registry(), $this->typeNodes, new Labels($this->labelStore, 'en_US'), ShippedConverters::registry(), resolver: $this->resolver, relations: $this->relations, records: $this->records, addons: \Taxmod\Core\Addon\ShippedAddons::registry());
            $felder = $this->editor->fieldsOf($geld->id);
            $werte  = [$betrag->id => TypedValue::ofDecimal('1.1'), $einheit->id => TypedValue::ofReference($euro->id)];

            return \Taxmod\WordPress\Draw\Markup::of($rendering->nodeAsForm($geld, $felder, $werte, Purpose::Display, '', '', \Taxmod\Core\Renderer\Level::Admin, false, '', [], recordId: $teil));
        };

        self::assertStringNotContainsString('1.10', $html(), 'as stored while the data element asks for nothing');
        (new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry()))->put($geld, \Taxmod\Core\Model\NodeClass\UnitValue::MIN_NACHKOMMASTELLEN, '2');
        self::assertStringContainsString('1.10', $html(), '«Geldbetrag» asks for 2 decimals, its own record shows them');
    }

    /** ⚠️ *D-1215, sein Wort: «bei der versogungspannung ist nur 3.3 5v zu sehen das ist unschön», und «... ist auch ok».* */
    #[Test]
    public function a_unit_value_shown_to_readers_is_its_name_not_its_bare_parts(): void
    {
        $einheiten = $this->editor->createNode('Base units', $this->branchRoot['constants']->id);
        $volt      = $this->editor->createNode('V', $einheiten->id, \Taxmod\Core\Model\NodeClass\Unit::class);
        $raster    = $this->editor->createNode('Bereich', $this->branchRoot['compositions']->id, \Taxmod\Core\Model\NodeClass\UnitValue::class);
        $von       = $this->editor->addField($raster->id, $this->type('Decimal')->id, 'von');
        $bis       = $this->editor->addField($raster->id, $this->type('Decimal')->id, 'bis');
        $einheit   = $this->editor->addField($raster->id, $einheiten->id, 'einheit', RelationKind::Aggregation);
        $display   = $this->thing('Display');
        $feld      = $this->editor->addField($display->id, $raster->id, 'Versorgungsspannung');
        $teil = $this->records->add(new NodeRecord(0, $raster->id, 1, '2026-11-06 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($teil, $von->id, TypedValue::ofDecimal('3.3')));
        $this->records->putValue(RelationRecord::direct($teil, $bis->id, TypedValue::ofDecimal('5')));
        $this->records->putValue(RelationRecord::direct($teil, $einheit->id, TypedValue::ofReference($volt->id)));
        $satz = $this->records->add(new NodeRecord(0, $display->id, 1, '2026-11-06 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($satz, $feld->id, TypedValue::ofRecordReference($teil)));
        $this->einstellung($raster, 'renderer', TypedValue::ofText(CompactRenderer::NAME));
        $this->einstellung($raster, CompactRenderer::LABEL, TypedValue::ofText('0'));
        $this->resolver->forget();
        $rendering = new Rendering($this->nodes, new FixedFramework($this->wurzel, $this->nodes->byId($this->wurzel->id + 1), $this->branchRoot, self::INSTALLATION, self::ROLE_IDS, ['units' => $einheiten]), ShippedRenderers::registry(), $this->typeNodes, new Labels($this->labelStore, 'en_US'), ShippedConverters::registry(), resolver: $this->resolver, relations: $this->relations, records: $this->records, addons: \Taxmod\Core\Addon\ShippedAddons::registry());
        $felder = $this->editor->fieldsOf($display->id);
        $werte  = [$feld->id => TypedValue::ofRecordReference($teil)];
        $html   = \Taxmod\WordPress\Draw\Markup::of($rendering->nodeAsForm($display, $felder, $werte, Purpose::Display, '', '', \Taxmod\Core\Renderer\Level::FrontEnd, false, '', $rendering->partsOfRecord($satz, $felder), recordId: $satz));

        self::assertStringContainsString('3.3 … 5 V', $html, 'der Bereich mit Verbinder und Einheit, wie sein Name');
        self::assertStringNotContainsString('taxmod-compact', $html, 'nicht die drei nackten Teile nebeneinander');

        $bearbeitet = \Taxmod\WordPress\Draw\Markup::of($rendering->nodeAsForm($display, $felder, $werte, Purpose::Edit, 'v', '', \Taxmod\Core\Renderer\Level::Admin, true, '', $rendering->partsOfRecord($satz, $felder), recordId: $satz));
        self::assertStringContainsString('taxmod-compact', $bearbeitet, 'beim Bearbeiten bleiben die Teile eingebbar');
    }

    /** ⚠️ *Zeile 8 (D-760): der Validator der Stelle sieht den Wert, bevor er gespeichert wird.* */
    #[Test]
    public function the_validators_of_a_use_site_complain_about_a_value_outside_its_bounds(): void
    {
        $int    = $this->type('Integer');
        $posten = $this->thing('Posten');
        $menge  = $this->editor->addField($posten->id, $int->id, 'menge');

        $editor = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry(), addons: \Taxmod\Core\Addon\ShippedAddons::registry());
        // ⚠️ *Seit D-845 eine Zusatzfunktion «beim Speichern prüfen», gewählt in der Liste der Stelle.*
        $editor->putAddons($int, [['name' => 'range']]);
        $editor->put($int, 'min', '3', $menge);
        $this->neuZeichnen();

        self::assertSame([], $this->rendering->complaintsFor($menge, TypedValue::ofInt(5)));

        $beschwerden = $this->rendering->complaintsFor($menge, TypedValue::ofInt(1));

        self::assertCount(1, $beschwerden);
        self::assertSame('below_min', $beschwerden[0]->key);
        self::assertSame('3', $beschwerden[0]->values['min']);
        // *Die Beschwerde nennt ihre Stelle — Knoten und Kante (Plan Schritt 1, D-1424).*
        self::assertSame('node=' . $menge->fromNodeId . ';edge=' . $menge->id, $beschwerden[0]->address?->token());
    }

    #[Test]
    public function without_a_chosen_validator_nothing_complains(): void
    {
        $int    = $this->type('Integer');
        $posten = $this->thing('Posten');
        $menge  = $this->editor->addField($posten->id, $int->id, 'menge');

        $this->einstellung($menge, 'min', TypedValue::ofInt(3));

        self::assertSame([], $this->rendering->complaintsFor($menge, TypedValue::ofInt(1)));
    }

    /**
     * Eine Verweisliste unter dem Komplex-Renderer ist eine Tabelle ihrer Sätze ([D-937](../../docs/NewConcept/90-decision-log.md), nach D-758).
     *
     * @return array{0: Node, 1: Relation, 2: Relation, 3: int, 4: list<int>}
     */
    private function bestellungMitPositionen(): array
    {
        $kaeufe     = $this->thing('Käufe');
        $artikel    = $this->editor->addField($kaeufe->id, $this->type('Text')->id, 'Artikel');
        $bestellung = $this->thing('Bestellungen');
        $positionen = $this->editor->addField($bestellung->id, $kaeufe->id, 'Positionen', RelationKind::Aggregation);
        $positionen = $this->editor->setMultiplicity($bestellung->id, $positionen->id, \Taxmod\Core\Model\Multiplicity::ZeroToMany);

        $satz  = $this->records->add(new NodeRecord(0, $bestellung->id, 1, '2026-10-18 10:00:00', RecordType::User));
        $kauf1 = $this->records->add(new NodeRecord(0, $kaeufe->id, 1, '2026-10-18 10:00:00', RecordType::User));
        $kauf2 = $this->records->add(new NodeRecord(0, $kaeufe->id, 1, '2026-10-18 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($kauf1, $artikel->id, TypedValue::ofText('Widerstand')));
        $this->records->putValue(RelationRecord::direct($kauf2, $artikel->id, TypedValue::ofText('Kondensator')));
        $this->records->putValue(RelationRecord::direct($satz, $positionen->id, TypedValue::ofRecordReference($kauf1), '', 0));
        $this->records->putValue(RelationRecord::direct($satz, $positionen->id, TypedValue::ofRecordReference($kauf2), '', 1));

        return [$bestellung, $positionen, $artikel, $satz, [$kauf1, $kauf2]];
    }

    #[Test]
    public function an_empty_list_of_record_references_shows_nothing_and_never_the_record_itself(): void
    {
        [$bestellung, $positionen, $artikel] = $this->bestellungMitPositionen();
        $this->einstellung($bestellung, 'renderer', TypedValue::ofText(ComplexRenderer::NAME));

        // D-1026: the inner field shares its edge with one of the record's own (inherited fields do), so an empty row read the record.
        $leer      = $this->records->add(new NodeRecord(0, $bestellung->id, 1, '2026-10-30 10:00:00', RecordType::User));
        $rendering = $this->rendering->withPartActs('Add row', 'Remove this row', 'Add several', 'Insert', 'Unlink');
        $werte     = [$artikel->id => TypedValue::ofText('Der Satz selbst')];
        $teile     = $rendering->partsOfRecord($leer, [$positionen]);

        $angezeigt  = \Taxmod\WordPress\Draw\Markup::of($rendering->nodeAsForm($bestellung, [$positionen], $werte, Purpose::Display, '', recordParts: $teile, recordId: $leer));
        $bearbeitet = \Taxmod\WordPress\Draw\Markup::of($rendering->nodeAsForm($bestellung, [$positionen], $werte, Purpose::Edit, 'v[' . $leer . ']', recordParts: $teile, recordId: $leer));

        self::assertStringNotContainsString('Der Satz selbst', $angezeigt, 'nichts vom Satz unter der leeren Liste');
        self::assertStringNotContainsString('taxmod-table-row', $angezeigt, 'keine Zeile beim Anzeigen');
        self::assertStringNotContainsString('Der Satz selbst', $bearbeitet, 'die leere Zeile beim Bearbeiten ist leer');
    }

    #[Test]
    public function under_the_complex_renderer_a_list_of_record_references_is_a_table_of_those_records(): void
    {
        [$bestellung, $positionen, $artikel, $satz, [$kauf1, $kauf2]] = $this->bestellungMitPositionen();
        $this->einstellung($bestellung, 'renderer', TypedValue::ofText(ComplexRenderer::NAME));

        $rendering = $this->rendering->withPartActs('Add row', 'Remove this row', 'Add several', 'Insert', 'Unlink');
        $teile     = $rendering->partsOfRecord($satz, [$positionen]);
        $bearbeitet = \Taxmod\WordPress\Draw\Markup::of($rendering->nodeAsForm($bestellung, [$positionen], [], Purpose::Edit, 'v[' . $satz . ']', recordParts: $teile, recordId: $satz));

        self::assertStringContainsString('<h4 class="taxmod-complex-heading">Positionen', $bearbeitet, 'eine Überschrift');
        self::assertSame(2, substr_count($bearbeitet, '<tr class="taxmod-table-row">'), 'je verwiesenem Satz eine Zeile');
        self::assertMatchesRegularExpression('/name="v\[' . $satz . '\]\[' . $positionen->id . '\]\[' . $kauf1 . '\]\[' . $artikel->id . '\]"[^>]*value="Widerstand"/', $bearbeitet, 'die Felder des Ziels, bearbeitbar, unter der Satz-Id');
        self::assertStringContainsString('name="do[' . $satz . '-' . $positionen->id . '-' . $kauf2 . ']" value="unlink_part"', $bearbeitet, 'der Mülleimer nimmt nur den Verweis');
        self::assertStringNotContainsString('value="remove_part"', $bearbeitet, 'nichts wird gelöscht');
        self::assertStringNotContainsString('value="insert_part"', $bearbeitet, 'kein Einfügen eines Teils');
        self::assertStringContainsString('name="do[' . $satz . '-' . $positionen->id . ']" value="add_part"', $bearbeitet, '«Add row» unter der Tabelle');
        self::assertStringNotContainsString('taxmod-ref-rows', $bearbeitet, 'nicht mehr die Auswahlzeilen aus D-859');

        $gezeigt = \Taxmod\WordPress\Draw\Markup::of($rendering->nodeAsForm($bestellung, [$positionen], [], Purpose::Display, '', recordParts: $teile, recordId: $satz));

        self::assertSame(2, substr_count($gezeigt, '<tr class="taxmod-table-row">'), 'angezeigt dieselbe Tabelle');
        self::assertStringContainsString('Kondensator', $gezeigt);
        self::assertStringNotContainsString('<input', $gezeigt, 'nur lesend');
    }

    #[Test]
    public function in_a_post_the_complex_heading_sits_one_level_below_the_heading_around_the_block(): void
    {
        // Stefan 05.12.2026 (Beitrag 20975): «Pinbelegung» stand als h4 direkt unter dem h2 «Fakten» — eine Ebene zu tief.
        [$bestellung, $positionen, , $satz] = $this->bestellungMitPositionen();
        $this->einstellung($bestellung, 'renderer', TypedValue::ofText(ComplexRenderer::NAME));

        $teile  = $this->rendering->partsOfRecord($satz, [$positionen]);
        $zeigen = fn (): string => \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($bestellung, [$positionen], [], Purpose::Display, '', recordParts: $teile, recordId: $satz));

        self::assertStringContainsString('<h3 class="taxmod-complex-heading">Positionen</h3>', \Taxmod\WordPress\Draw\EdgeDrawer::withHeadingLevel(3, $zeigen), 'unter einem h2');
        self::assertStringContainsString('<h5 class="taxmod-complex-heading">Positionen</h5>', \Taxmod\WordPress\Draw\EdgeDrawer::withHeadingLevel(5, $zeigen), 'unter einem h4');
        self::assertStringContainsString('<h4 class="taxmod-complex-heading">Positionen</h4>', $zeigen(), 'ohne Beitrag bleibt h4');
    }

    #[Test]
    public function set_at_the_field_a_list_of_record_references_stands_one_record_below_the_other(): void
    {
        // D-1594: «A reference list under the complex renderer can be set, as a setting at the field, to show its records one below
        // the other instead of as a table … Without the setting the table of D-937 stays.»
        [$bestellung, $positionen, $artikel, $satz, [$kauf1, $kauf2]] = $this->bestellungMitPositionen();
        $this->einstellung($bestellung, 'renderer', TypedValue::ofText(ComplexRenderer::NAME));
        $this->einstellung($positionen, 'renderer', TypedValue::ofText(ComplexRenderer::NAME));

        $rendering  = $this->rendering->withPartActs('Add row', 'Remove this row', 'Add several', 'Insert', 'Unlink');
        $teile      = $rendering->partsOfRecord($satz, [$positionen]);
        $bearbeitet = \Taxmod\WordPress\Draw\Markup::of($rendering->nodeAsForm($bestellung, [$positionen], [], Purpose::Edit, 'v[' . $satz . ']', recordParts: $teile, recordId: $satz));

        self::assertStringContainsString('<h4 class="taxmod-complex-heading">Positionen', $bearbeitet, 'dieselbe Überschrift');
        self::assertSame(2, substr_count($bearbeitet, '<div class="taxmod-list-record">'), 'je verwiesenem Satz ein Block');
        self::assertStringNotContainsString('<tr class="taxmod-table-row">', $bearbeitet, 'keine Tabellenzeile');
        self::assertMatchesRegularExpression('/name="v\[' . $satz . '\]\[' . $positionen->id . '\]\[' . $kauf1 . '\]\[' . $artikel->id . '\]"[^>]*value="Widerstand"/', $bearbeitet, 'dieselben Feldnamen wie in der Tabelle');
        self::assertStringContainsString('name="do[' . $satz . '-' . $positionen->id . '-' . $kauf2 . ']" value="unlink_part"', $bearbeitet, 'der Mülleimer am Block');
        self::assertStringContainsString('name="do[' . $satz . '-' . $positionen->id . ']" value="add_part"', $bearbeitet, '«Add row» unter den Blöcken');

        $gezeigt = \Taxmod\WordPress\Draw\Markup::of($rendering->nodeAsForm($bestellung, [$positionen], [], Purpose::Display, '', recordParts: $teile, recordId: $satz));

        self::assertSame(2, substr_count($gezeigt, '<div class="taxmod-list-record">'), 'angezeigt dieselben Blöcke');
        self::assertStringContainsString('Kondensator', $gezeigt);
        self::assertStringNotContainsString('<input', $gezeigt, 'nur lesend');
    }

    #[Test]
    public function a_list_whose_target_is_drawn_complex_itself_stands_below_each_other_once_the_field_holds_that_choice(): void
    {
        // Measured live 2026-11-29 at «Revisionen»: the target had the complex renderer already, so the act wrote an edge row naming the
        // node's object (D-798: «dasselbe Objekt, kein neues») — and the table stayed, because that row resolves as the node's member.
        [$bestellung, $positionen, , $satz] = $this->bestellungMitPositionen();
        $kaeufe = $this->nodes->byId($positionen->toNodeId);
        $this->einstellung($bestellung, 'renderer', TypedValue::ofText(ComplexRenderer::NAME));
        $this->einstellung($kaeufe, 'renderer', TypedValue::ofText(ComplexRenderer::NAME));

        $zeichne = function () use ($bestellung, $positionen, $satz): string {
            $rendering = $this->rendering->withPartActs('Add row', 'Remove this row', 'Add several', 'Insert', 'Unlink');

            return \Taxmod\WordPress\Draw\Markup::of($rendering->nodeAsForm($bestellung, [$positionen], [], Purpose::Edit, 'v[' . $satz . ']', recordParts: $rendering->partsOfRecord($satz, [$positionen]), recordId: $satz));
        };

        self::assertSame(2, substr_count($zeichne(), '<tr class="taxmod-table-row">'), 'der Renderer des Ziels allein macht keine Blöcke: ohne Wahl am Feld die Tabelle (D-937)');

        (new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry()))
            ->put($kaeufe, 'renderer', ComplexRenderer::NAME, $positionen, true);
        $this->neuZeichnen();

        $gehalten = $zeichne();

        self::assertSame(2, substr_count($gehalten, '<div class="taxmod-list-record">'), 'am Feld festgehalten: je Satz ein Block');
        self::assertStringNotContainsString('<tr class="taxmod-table-row">', $gehalten);
    }

    #[Test]
    public function without_the_complex_renderer_or_with_a_choice_at_the_edge_a_list_of_references_stays_a_chooser(): void
    {
        [$bestellung, $positionen, , $satz] = $this->bestellungMitPositionen();
        $rendering = $this->rendering->withPartActs('Add row', 'Remove this row');

        $alsFormular = \Taxmod\WordPress\Draw\Markup::of($rendering->nodeAsForm($bestellung, [$positionen], [], Purpose::Edit, 'v[' . $satz . ']', recordParts: $rendering->partsOfRecord($satz, [$positionen]), recordId: $satz));

        self::assertStringContainsString('taxmod-ref-rows', $alsFormular, 'unter form bleiben es die Auswahlzeilen (D-859)');
        self::assertStringNotContainsString('unlink_part', $alsFormular);

        // ⚠️ *Eine Wahl an der Kante gilt (D-106) — auch `summary`.*
        $this->einstellung($bestellung, 'renderer', TypedValue::ofText(ComplexRenderer::NAME));
        $this->einstellung($positionen, 'renderer', TypedValue::ofText(SummaryRenderer::NAME));
        $rendering = $this->rendering->withPartActs('Add row', 'Remove this row');

        $mitWahl = \Taxmod\WordPress\Draw\Markup::of($rendering->nodeAsForm($bestellung, [$positionen], [], Purpose::Edit, 'v[' . $satz . ']', recordParts: $rendering->partsOfRecord($satz, [$positionen]), recordId: $satz));

        self::assertStringNotContainsString('unlink_part', $mitWahl);
    }

    #[Test]
    public function a_list_whose_target_other_fields_point_at_too_stays_a_chooser_under_the_complex_renderer(): void
    {
        // Stefan 12.12.: «wir haben schon für Schnittstellen einen Datensatz … das ist ein Designfehler» — master data is chosen, not edited inline.
        [$bestellung, $positionen, , $satz] = $this->bestellungMitPositionen();
        $rechnung = $this->thing('Rechnungen');
        $this->editor->addField($rechnung->id, $positionen->toNodeId, 'Posten', RelationKind::Aggregation);
        $this->einstellung($bestellung, 'renderer', TypedValue::ofText(ComplexRenderer::NAME));
        $rendering = $this->rendering->withPartActs('Add row', 'Remove this row', 'Add several', 'Insert', 'Unlink');

        $felder = $rendering->fieldsFor([$positionen], [], Purpose::Edit, 'v[' . $satz . ']', recordId: $satz, recordListsAsTables: true);

        self::assertSame([], $felder[0]->rows, 'ein Ziel mehrerer Felder: keine Tabelle seiner Sätze');

        $this->einstellung($positionen, 'renderer', TypedValue::ofText(ComplexRenderer::NAME));
        $rendering = $this->rendering->withPartActs('Add row', 'Remove this row', 'Add several', 'Insert', 'Unlink');
        $gewaehlt  = \Taxmod\WordPress\Draw\Markup::of($rendering->nodeAsForm($bestellung, [$positionen], [], Purpose::Edit, 'v[' . $satz . ']', recordParts: $rendering->partsOfRecord($satz, [$positionen]), recordId: $satz));

        self::assertStringContainsString('unlink_part', $gewaehlt, 'eine Wahl am Feld gilt weiter');
    }

    #[Test]
    public function a_single_reference_and_a_list_of_constants_stay_choosers_under_the_complex_renderer(): void
    {
        [$bestellung, $positionen, , $satz] = $this->bestellungMitPositionen();
        $herkunft = $this->editor->createNode('Herkunft', $this->branchRoot['constants']->id, \Taxmod\Core\Model\NodeClass\Choice::class);
        $this->editor->createNode('Vermutung', $herkunft->id);
        $feld = $this->editor->addField($bestellung->id, $herkunft->id, 'Herkunft', RelationKind::Aggregation);
        $feld = $this->editor->setMultiplicity($bestellung->id, $feld->id, \Taxmod\Core\Model\Multiplicity::ZeroToMany);
        $haendler = $this->editor->addField($bestellung->id, $this->nodes->byId($positionen->toNodeId)->id, 'Ein Kauf', RelationKind::Aggregation);
        $this->einstellung($bestellung, 'renderer', TypedValue::ofText(ComplexRenderer::NAME));
        $rendering = $this->rendering->withPartActs('Add row', 'Remove this row');

        $felder = $rendering->fieldsFor([$feld, $haendler], [], Purpose::Edit, 'v[' . $satz . ']', recordId: $satz, recordListsAsTables: true);

        self::assertSame([], $felder[0]->rows, 'mehrere Konstanten: keine Tabelle');
        self::assertSame([], $felder[1]->rows, 'ein einzelner Verweis: keine Tabelle');
    }

    // --------------------------------------------------------- gerechnete Felder (D-1022)

    /**
     * Ein Rechenwerk am Kauf: Felder, Schreiber und Einsteller über denselben Speicher.
     *
     * @return array{0: \Taxmod\Core\Service\CalculationWriter, 1: DataEntry, 2: \Taxmod\Core\Service\SettingsEditor}
     */
    private function rechenwerk(): array
    {
        $daten = new DataEntry($this->records, $this->relations, $this->nodes, $this->framework, new \Taxmod\Tests\Core\Fake\FixedClock(), new \Taxmod\Tests\Core\Fake\RecordedChanges());
        $einsteller = new SettingsEditor($this->settings, $this->nodes, $this->resolver, ShippedRenderers::registry(), ShippedConverters::registry(), addons: \Taxmod\Core\Addon\ShippedAddons::registry());

        return [new \Taxmod\Core\Service\CalculationWriter($this->records, $this->relations, $this->nodes, $this->framework, $this->typeNodes, $this->resolver, $daten), $daten, $einsteller];
    }

    /** @param list<array{0: string, 1: int}> $schritte */
    private function formel(\Taxmod\Core\Service\SettingsEditor $einsteller, Relation $feld, array $schritte): void
    {
        $einsteller->putAddons(
            $this->nodes->byId($feld->toNodeId),
            array_map(static fn (array $s): array => ['name' => 'calculate', 'fields' => ['operation' => $s[0], 'field' => (string) $s[1]]], $schritte),
            $feld
        );
    }

    private function wertIn(int $satzId, int $feld): ?TypedValue
    {
        foreach ($this->records->valuesOf($satzId) as $zeile) {
            if ($zeile->relationId === $feld) {
                return $zeile->value;
            }
        }

        return null;
    }

    /** ⚠️ *D-1022, sein Wort: «Lieferkosten und Steuern anteilig als Feld … und daraus dann den Einstandspreis berechnest», und «0 plus irgendwas ergibt ja irgendwas».* */
    #[Test]
    public function a_calculated_field_follows_its_steps_and_an_empty_share_counts_zero(): void
    {
        $kauf     = $this->thing('Kauf');
        $anzahl   = $this->editor->addField($kauf->id, $this->type('Integer')->id, 'Anzahl');
        $dezimal  = $this->type('Decimal');
        $gesamt   = $this->editor->addField($kauf->id, $dezimal->id, 'Preis gesamt');
        $versand  = $this->editor->addField($kauf->id, $dezimal->id, 'Versand anteilig');
        $einstand = $this->editor->addField($kauf->id, $dezimal->id, 'Einstandspreis je Stück');
        [$rechner, $daten, $einsteller] = $this->rechenwerk();

        $this->formel($einsteller, $einstand, [['plus', $gesamt->id], ['plus', $versand->id], ['divided_by', $anzahl->id]]);
        self::assertCount(3, $rechner->stepsOf($einstand));
        self::assertSame([], $rechner->stepsOf($gesamt), 'ein Feld ohne Schritte wird eingegeben');

        $satz = $daten->create($kauf->id)->id;
        $daten->put($satz, $anzahl->id, TypedValue::ofInt(4));
        $daten->put($satz, $gesamt->id, TypedValue::ofDecimal('27.96'));

        self::assertSame(1, $rechner->refresh([$satz]));
        self::assertSame('6.99', $this->wertIn($satz, $einstand->id)?->decimal, 'ohne Versand: Anteil null');
        self::assertSame(0, $rechner->refresh([$satz]), 'unverändert wird nichts geschrieben');

        $daten->put($satz, $versand->id, TypedValue::ofDecimal('2'));
        $rechner->refresh([$satz]);
        self::assertSame('7.49', $this->wertIn($satz, $einstand->id)?->decimal);

        // *Gemessen auf fambach.net: 84 Käufe tragen ein einwertiges Feld doppelt — es gilt der zuletzt geschriebene Wert.*
        $this->records->putValue(new \Taxmod\Core\Model\RelationRecord($satz, $gesamt->id, '', TypedValue::ofDecimal('31.96')));
        $rechner->refresh([$satz]);
        self::assertSame('8.49', $this->wertIn($satz, $einstand->id)?->decimal);

        // *Ohne Anzahl kein Teiler: das Feld wird leer, nie bleibt die alte Zahl stehen.*
        $daten->clear($satz, $anzahl->id);
        $rechner->refresh([$satz]);
        self::assertNull($this->wertIn($satz, $einstand->id));
    }

    /** ⚠️ *D-1022: ein Betrag mit Einheit rechnet mit seiner Zahl, das Ergebnis trägt seine Einheit; zwei Einheiten sind nicht rechenbar.* */
    #[Test]
    public function an_amount_is_calculated_into_a_part_of_the_same_kind_and_two_units_do_not_mix(): void
    {
        $betrag  = $this->thing('Einheitenwert');
        $wert    = $this->editor->addField($betrag->id, $this->type('Decimal')->id, 'wert');
        $einheit = $this->editor->addField($betrag->id, $this->type('Text')->id, 'einheit');
        $kauf    = $this->thing('Kauf');
        $anzahl  = $this->editor->addField($kauf->id, $this->type('Integer')->id, 'Anzahl');
        $gesamt  = $this->editor->addField($kauf->id, $betrag->id, 'Preis gesamt', RelationKind::Composition);
        $zoll    = $this->editor->addField($kauf->id, $betrag->id, 'Zoll anteilig', RelationKind::Composition);
        $einstand = $this->editor->addField($kauf->id, $betrag->id, 'Einstandspreis je Stück', RelationKind::Composition);
        [$rechner, $daten, $einsteller] = $this->rechenwerk();

        $this->formel($einsteller, $einstand, [['plus', $gesamt->id], ['plus', $zoll->id], ['divided_by', $anzahl->id]]);

        $satz = $daten->create($kauf->id)->id;
        $daten->put($satz, $anzahl->id, TypedValue::ofInt(3));
        // *Pflichtteile stehen leer da, sobald der Satz entsteht — ein leerer Zoll-Teil zählt null.*
        $teil = (int) $this->wertIn($satz, $gesamt->id)?->reference;
        $daten->put($teil, $wert->id, TypedValue::ofDecimal('10'));
        $daten->put($teil, $einheit->id, TypedValue::ofText('USD'));

        $rechner->refresh([$teil]);
        $ergebnis = $this->wertIn($satz, $einstand->id);
        self::assertNotNull($ergebnis?->reference, 'der Teil meldet seinen Satz, und dort entsteht ein Teil');
        self::assertSame('3.3333', $this->wertIn($ergebnis->reference, $wert->id)?->decimal);
        self::assertSame('USD', $this->wertIn($ergebnis->reference, $einheit->id)?->text, 'die Einheit des Betrags');

        $andere = (int) $this->wertIn($satz, $zoll->id)?->reference;
        $daten->put($andere, $wert->id, TypedValue::ofDecimal('1'));
        $daten->put($andere, $einheit->id, TypedValue::ofText('EUR'));
        $rechner->refresh([$satz]);
        self::assertNull($this->wertIn((int) $this->wertIn($satz, $einstand->id)?->reference, $wert->id), 'USD und EUR: nicht rechenbar — der Pflichtteil bleibt, seine Zahl geht');

        $daten->put($andere, $einheit->id, TypedValue::ofText('USD'));
        $rechner->refresh([$satz]);
        $ergebnis = $this->wertIn($satz, $einstand->id);
        self::assertSame('3.6667', $this->wertIn((int) $ergebnis?->reference, $wert->id)?->decimal);

        // *Gemessen auf fambach.net: ohne einen Betrag, nur mit Anzahl, ist der Einheitenwert nicht rechenbar — kein Abbruch.*
        $leer = $daten->create($kauf->id)->id;
        $daten->put($leer, $anzahl->id, TypedValue::ofInt(2));
        $rechner->refresh([$leer]);
        self::assertNull($this->wertIn((int) $this->wertIn($leer, $einstand->id)?->reference, $wert->id));
    }

    /** D-1393 (for D-1335): a step reads a field of the record a reference points at, and «otherwise» fills in only while nothing came. */
    #[Test]
    public function a_step_reads_through_a_reference_and_otherwise_fills_the_gap(): void
    {
        $betrag  = $this->thing('Einheitenwert');
        $wert    = $this->editor->addField($betrag->id, $this->type('Decimal')->id, 'wert');
        $einheit = $this->editor->addField($betrag->id, $this->type('Text')->id, 'einheit');
        $leiste  = $this->thing('Stiftleiste');
        $pole    = $this->editor->addField($leiste->id, $betrag->id, 'Polzahl', RelationKind::Composition);
        $zeile   = $this->thing('Stücklistenzeile');
        $teil    = $this->editor->addField($zeile->id, $leiste->id, 'Part', RelationKind::Aggregation);
        $anzahl  = $this->editor->addField($zeile->id, $this->type('Integer')->id, 'Anzahl');
        $stueck  = $this->editor->addField($zeile->id, $betrag->id, 'Polzahl', RelationKind::Composition);
        $gesamt  = $this->editor->addField($zeile->id, $betrag->id, 'Pins gesamt', RelationKind::Composition);
        [$rechner, $daten, $einsteller] = $this->rechenwerk();

        $einsteller->putAddons($this->nodes->byId($gesamt->toNodeId), [
            ['name' => 'calculate', 'fields' => ['operation' => 'plus', 'field' => (string) $stueck->id]],
            ['name' => 'calculate', 'fields' => ['operation' => 'otherwise', 'field' => (string) $pole->id, 'via' => (string) $teil->id]],
            ['name' => 'calculate', 'fields' => ['operation' => 'times', 'field' => (string) $anzahl->id]],
        ], $gesamt);

        $material = $daten->create($leiste->id)->id;
        $mPole    = (int) $this->wertIn($material, $pole->id)?->reference;
        $daten->put($mPole, $wert->id, TypedValue::ofDecimal('40'));
        $daten->put($mPole, $einheit->id, TypedValue::ofText('polig'));

        $satz = $daten->create($zeile->id)->id;
        $daten->put($satz, $teil->id, TypedValue::ofRecordReference($material));
        $daten->put($satz, $anzahl->id, TypedValue::ofInt(2));
        $rechner->refresh([$satz]);
        self::assertSame('80', $this->wertIn((int) $this->wertIn($satz, $gesamt->id)?->reference, $wert->id)?->decimal, 'empty at the line: the material\'s 40 pins');

        $sPole = (int) $this->wertIn($satz, $stueck->id)?->reference;
        $daten->put($sPole, $wert->id, TypedValue::ofDecimal('2'));
        $daten->put($sPole, $einheit->id, TypedValue::ofText('polig'));
        $rechner->refresh([$satz]);
        self::assertSame('4', $this->wertIn((int) $this->wertIn($satz, $gesamt->id)?->reference, $wert->id)?->decimal, 'a piece of 2 at the line wins');
    }

    /** D-1627: a change at the referenced record rewrites the records whose step reads through the reference (Kauf → Posten). */
    #[Test]
    public function a_change_at_the_referenced_record_reaches_the_referrers(): void
    {
        $betrag  = $this->thing('Einheitenwert');
        $wert    = $this->editor->addField($betrag->id, $this->type('Decimal')->id, 'wert');
        $einheit = $this->editor->addField($betrag->id, $this->type('Text')->id, 'einheit');
        $kauf    = $this->thing('Kauf');
        $preis   = $this->editor->addField($kauf->id, $betrag->id, 'Preis je Stück', RelationKind::Composition);
        $posten  = $this->thing('Posten');
        $ausKauf = $this->editor->addField($posten->id, $kauf->id, 'Kauf', RelationKind::Aggregation);
        $stueck  = $this->editor->addField($posten->id, $betrag->id, 'Wert je Stück', RelationKind::Composition);
        $fremd   = $this->editor->addField($posten->id, $kauf->id, 'Anderer Kauf', RelationKind::Aggregation);
        [$rechner, $daten, $einsteller] = $this->rechenwerk();

        $einsteller->putAddons($this->nodes->byId($stueck->toNodeId), [
            ['name' => 'calculate', 'fields' => ['operation' => 'plus', 'field' => (string) $preis->id, 'via' => (string) $ausKauf->id]],
        ], $stueck);

        $einkauf = $daten->create($kauf->id)->id;
        $satz    = $daten->create($posten->id)->id;
        $daneben = $daten->create($posten->id)->id;
        $daten->put($satz, $ausKauf->id, TypedValue::ofRecordReference($einkauf));
        $daten->put($daneben, $fremd->id, TypedValue::ofRecordReference($einkauf));
        $rechner->refresh([$satz, $daneben]);
        self::assertNull($this->wertIn((int) $this->wertIn($satz, $stueck->id)?->reference, $wert->id), 'no price at the purchase yet');

        $teil = (int) $this->wertIn($einkauf, $preis->id)?->reference;
        $daten->put($teil, $wert->id, TypedValue::ofDecimal('1.5'));
        $daten->put($teil, $einheit->id, TypedValue::ofText('EUR'));
        $rechner->refresh([$teil]);
        self::assertSame('1.5', $this->wertIn((int) $this->wertIn($satz, $stueck->id)?->reference, $wert->id)?->decimal, 'the price written later reaches the lot');
        self::assertNull($this->wertIn((int) $this->wertIn($daneben, $stueck->id)?->reference, $wert->id), 'a reference no step reads through changes nothing');
    }

    /**
     * Material 141433 (Stefan 30.12.): the purchase's calculated «Einstandspreis» and its lot reading it through «Kauf» are reckoned in
     * one run (a receipt converting packs) — the lot follows the new Einstandspreis, not the one it read before the run wrote it.
     */
    #[Test]
    public function a_referrer_reckoned_with_its_purchase_in_one_run_follows_the_new_value(): void
    {
        $betrag   = $this->thing('Einheitenwert');
        $wert     = $this->editor->addField($betrag->id, $this->type('Decimal')->id, 'wert');
        $einheit  = $this->editor->addField($betrag->id, $this->type('Text')->id, 'einheit');
        $eStueck  = $this->editor->createNode('Preis je Stück', $betrag->id);
        $eLanded  = $this->editor->createNode('Einstandspreis', $betrag->id);
        $eWert    = $this->editor->createNode('Wert je Stück', $betrag->id);
        $kauf     = $this->thing('Kauf');
        $preis    = $this->editor->addField($kauf->id, $eStueck->id, 'Preis je Stück', RelationKind::Composition);
        $landed   = $this->editor->addField($kauf->id, $eLanded->id, 'Einstandspreis', RelationKind::Composition);
        $posten   = $this->thing('Posten');
        $ausKauf  = $this->editor->addField($posten->id, $kauf->id, 'Kauf', RelationKind::Aggregation);
        $stueck   = $this->editor->addField($posten->id, $eWert->id, 'Wert je Stück', RelationKind::Composition);
        [$rechner, $daten, $einsteller] = $this->rechenwerk();

        $einsteller->putAddons($this->nodes->byId($eLanded->id), [
            ['name' => 'calculate', 'fields' => ['operation' => 'plus', 'field' => (string) $preis->id]],
        ], $landed);
        $einsteller->putAddons($this->nodes->byId($eWert->id), [
            ['name' => 'calculate', 'fields' => ['operation' => 'plus', 'field' => (string) $landed->id, 'via' => (string) $ausKauf->id]],
        ], $stueck);

        $einkauf = $daten->create($kauf->id)->id;
        $teil    = (int) $this->wertIn($einkauf, $preis->id)?->reference;
        $daten->put($teil, $wert->id, TypedValue::ofDecimal('2.35'));
        $daten->put($teil, $einheit->id, TypedValue::ofText('EUR'));
        $rechner->refresh([$teil]);
        $satz = $daten->create($posten->id)->id;
        $daten->put($satz, $ausKauf->id, TypedValue::ofRecordReference($einkauf));
        $rechner->refresh([$satz]);
        self::assertSame('2.35', $this->wertIn((int) $this->wertIn($satz, $stueck->id)?->reference, $wert->id)?->decimal, 'the pack price before');

        $daten->put($teil, $wert->id, TypedValue::ofDecimal('0.235'));
        $rechner->refresh([$teil, $einkauf, $satz]);

        self::assertSame('0.235', $this->wertIn((int) $this->wertIn($einkauf, $landed->id)?->reference, $wert->id)?->decimal, 'the purchase reckoned anew');
        self::assertSame('0.235', $this->wertIn((int) $this->wertIn($satz, $stueck->id)?->reference, $wert->id)?->decimal, 'the lot follows in the same run');
    }

    /** D-1629: a backward step sums the records pointing here — per kind with `where`/`equals`, all without — and follows a changed entry. */
    #[Test]
    public function a_backward_step_sums_the_pointing_records_and_follows_their_change(): void
    {
        $dezimal  = $this->type('Decimal');
        $auftrag  = $this->thing('Auftrag');
        $bauzeit  = $this->editor->addField($auftrag->id, $dezimal->id, 'Bauzeit');
        $gesamt   = $this->editor->addField($auftrag->id, $dezimal->id, 'Gesamtzeit');
        $eintrag  = $this->thing('Zeiteintrag');
        $objekt   = $this->editor->addField($eintrag->id, $auftrag->id, 'Objekt', RelationKind::Aggregation);
        $art      = $this->editor->addField($eintrag->id, $this->type('Text')->id, 'Art');
        $dauer    = $this->editor->addField($eintrag->id, $dezimal->id, 'Dauer');
        [$rechner, $daten, $einsteller] = $this->rechenwerk();

        $einsteller->putAddons($this->nodes->byId($bauzeit->toNodeId), [
            ['name' => 'calculate', 'fields' => ['operation' => 'plus', 'field' => (string) $dauer->id, 'from' => (string) $objekt->id, 'where' => (string) $art->id, 'equals' => 'build']],
        ], $bauzeit);
        $einsteller->putAddons($this->nodes->byId($gesamt->toNodeId), [
            ['name' => 'calculate', 'fields' => ['operation' => 'plus', 'field' => (string) $dauer->id, 'from' => (string) $objekt->id]],
        ], $gesamt);

        $order = $daten->create($auftrag->id)->id;
        $eintraege = [];

        foreach ([['build', '60'], ['test', '30'], ['build', '15']] as [$wasArt, $wieLang]) {
            $id = $daten->create($eintrag->id)->id;
            $daten->put($id, $objekt->id, TypedValue::ofRecordReference($order));
            $daten->put($id, $art->id, TypedValue::ofText($wasArt));
            $daten->put($id, $dauer->id, TypedValue::ofDecimal($wieLang));
            $eintraege[] = $id;
        }

        $rechner->refresh([$order]);
        self::assertSame('75', $this->wertIn($order, $bauzeit->id)?->decimal, 'only the entries of kind build');
        self::assertSame('105', $this->wertIn($order, $gesamt->id)?->decimal, 'all entries');

        $daten->put($eintraege[1], $dauer->id, TypedValue::ofDecimal('45'));
        $rechner->refresh([$eintraege[1]]);
        self::assertSame('120', $this->wertIn($order, $gesamt->id)?->decimal, 'a changed entry reckons its target again');
        self::assertSame('75', $this->wertIn($order, $bauzeit->id)?->decimal);
    }

    /**
     * D-1627 / D-1621: since the field catalogue every amount field has its own element below the unit value — a step from the
     * purchase's «Einstandspreis» (its element) into the lot's «Wert je Stück» (another element) is still one kind of amount.
     */
    #[Test]
    public function an_amount_goes_into_a_sibling_element_of_the_same_unit_value(): void
    {
        $betrag   = $this->thing('Einheitenwert');
        $wert     = $this->editor->addField($betrag->id, $this->type('Decimal')->id, 'wert');
        $einheit  = $this->editor->addField($betrag->id, $this->type('Text')->id, 'einheit');
        $ePreis   = $this->editor->createNode('Einstandspreis', $betrag->id);
        $eWert    = $this->editor->createNode('Wert je Stück', $betrag->id);
        $kauf     = $this->thing('Kauf');
        $preis    = $this->editor->addField($kauf->id, $ePreis->id, 'Einstandspreis', RelationKind::Composition);
        $posten   = $this->thing('Posten');
        $ausKauf  = $this->editor->addField($posten->id, $kauf->id, 'Kauf', RelationKind::Aggregation);
        $stueck   = $this->editor->addField($posten->id, $eWert->id, 'Wert je Stück', RelationKind::Composition);
        [$rechner, $daten, $einsteller] = $this->rechenwerk();

        $einsteller->putAddons($this->nodes->byId($eWert->id), [
            ['name' => 'calculate', 'fields' => ['operation' => 'plus', 'field' => (string) $preis->id, 'via' => (string) $ausKauf->id]],
        ], $stueck);

        $einkauf = $daten->create($kauf->id)->id;
        $teil    = (int) $this->wertIn($einkauf, $preis->id)?->reference;
        $daten->put($teil, $wert->id, TypedValue::ofDecimal('1.5'));
        $daten->put($teil, $einheit->id, TypedValue::ofText('EUR'));
        $satz = $daten->create($posten->id)->id;
        $daten->put($satz, $ausKauf->id, TypedValue::ofRecordReference($einkauf));
        $rechner->refresh([$satz]);

        self::assertSame('1.5', $this->wertIn((int) $this->wertIn($satz, $stueck->id)?->reference, $wert->id)?->decimal, 'a sibling element holds the same amount');
    }

    #[Test]
    public function the_arithmetic_is_in_ten_thousandths_and_refuses_what_it_cannot_say(): void
    {
        self::assertSame(69900, \Taxmod\Core\Service\CalculationWriter::units('6.99000'));
        self::assertSame(5838, \Taxmod\Core\Service\CalculationWriter::units('0.58375'));
        self::assertSame(-15000, \Taxmod\Core\Service\CalculationWriter::units('-1.5'));
        self::assertNull(\Taxmod\Core\Service\CalculationWriter::units('1,5'));
        self::assertSame('0.5837', \Taxmod\Core\Service\CalculationWriter::format(5837));
        self::assertSame('-3', \Taxmod\Core\Service\CalculationWriter::format(-30000));

        [$rechner] = $this->rechenwerk();
        $plus  = \Taxmod\Core\Addon\CalculationOperation::Plus;
        $mal   = \Taxmod\Core\Addon\CalculationOperation::Times;
        $durch = \Taxmod\Core\Addon\CalculationOperation::DividedBy;

        self::assertSame(['units' => 75000, 'shape' => null], $rechner->rechnen([[$plus, 1], [$mal, 2]], [1 => TypedValue::ofDecimal('2.5'), 2 => TypedValue::ofInt(3)], []));
        self::assertNull($rechner->rechnen([[$plus, 1], [$durch, 2]], [1 => TypedValue::ofInt(1), 2 => TypedValue::ofInt(0)], []), 'durch null');
        self::assertNull($rechner->rechnen([[$plus, 1]], [], []), 'ohne einen Wert nichts');

        // D-1767: «× 2^Adressleitungen» — 62256 = 15 lines × 8 bit = 262144 bit; a fraction or a negative power is not reckonable.
        $hoch = \Taxmod\Core\Addon\CalculationOperation::TimesTwoToThe;
        self::assertSame(['units' => 2621440000, 'shape' => null], $rechner->rechnen([[$plus, 1], [$hoch, 2]], [1 => TypedValue::ofInt(8), 2 => TypedValue::ofInt(15)], []));
        self::assertNull($rechner->rechnen([[$plus, 1], [$hoch, 2]], [1 => TypedValue::ofInt(8), 2 => TypedValue::ofDecimal('1.5')], []), 'kein Bruch');
        self::assertNull($rechner->rechnen([[$plus, 1], [$hoch, 2]], [1 => TypedValue::ofInt(8), 2 => TypedValue::ofInt(-1)], []), 'nicht negativ');
        self::assertNull($rechner->rechnen([[$plus, 1], [$hoch, 2]], [1 => TypedValue::ofInt(8)], []), 'ohne Adressleitungen nichts');
        self::assertNull($rechner->rechnen([[$plus, 1]], [1 => TypedValue::ofText('drei')], []), 'ein Text ist keine Zahl');

        // D-1669: «÷ Anzahl» in Stück divides euros into euros — a factor's unit is not compared; two summand units still refuse.
        $teil  = static fn (int $id, string $zahl, int $einheit): array => [
            new \Taxmod\Core\Model\RelationRecord($id, 4234, '', TypedValue::ofDecimal($zahl)),
            new \Taxmod\Core\Model\RelationRecord($id, 4236, '', TypedValue::ofReference($einheit)),
        ];
        $teile = [901 => $teil(901, '6', 8571), 902 => $teil(902, '3', 4062), 903 => $teil(903, '1', 8571), 904 => $teil(904, '2', 4038)];
        $wert  = static fn (int $teilId): TypedValue => TypedValue::ofRecordReference($teilId);

        self::assertSame(['units' => 30000, 'shape' => 901], $rechner->rechnen([[$plus, 1], [$durch, 2], [$plus, 3]], [1 => $wert(901), 2 => $wert(902), 3 => $wert(903)], $teile));
        self::assertNull($rechner->rechnen([[$plus, 1], [$plus, 4]], [1 => $wert(901), 4 => $wert(904)], $teile), 'zwei Summanden, zwei Einheiten');
        self::assertSame(['units' => 60000, 'shape' => 902], $rechner->rechnen([[$plus, 1], [$mal, 2]], [1 => TypedValue::ofInt(2), 2 => $wert(902)], $teile), 'ohne Summanden-Einheit die des Faktors');
    }

    /** Stage 2.0 item B17 (D-1770): summands in units of one quantity meet over its reference unit; other quantities stay apart. */
    #[Test]
    public function summands_of_one_quantity_meet_over_its_reference_unit(): void
    {
        [, $daten] = $this->rechenwerk();
        $umrechnung = static fn (array $ids): array => array_intersect_key([
            8571 => ['factor' => '0.001', 'offset' => '0', 'quantity' => 77],
            4038 => ['factor' => '1', 'offset' => '0', 'quantity' => 77, 'reference' => true],
            4062 => ['factor' => '1', 'offset' => '273.15', 'quantity' => 78],
        ], array_flip($ids));
        $rechner = new \Taxmod\Core\Service\CalculationWriter($this->records, $this->relations, $this->nodes, $this->framework, $this->typeNodes, $this->resolver, $daten, conversions: $umrechnung);
        $plus  = \Taxmod\Core\Addon\CalculationOperation::Plus;
        $teil  = static fn (int $id, string $zahl, int $einheit): array => [
            new \Taxmod\Core\Model\RelationRecord($id, 4234, '', TypedValue::ofDecimal($zahl)),
            new \Taxmod\Core\Model\RelationRecord($id, 4236, '', TypedValue::ofReference($einheit)),
        ];
        $teile = [901 => $teil(901, '6', 8571), 904 => $teil(904, '2', 4038), 905 => $teil(905, '20', 4062)];
        $wert  = static fn (int $teilId): TypedValue => TypedValue::ofRecordReference($teilId);

        self::assertSame(['units' => 20060000, 'shape' => 901], $rechner->rechnen([[$plus, 1], [$plus, 4]], [1 => $wert(901), 4 => $wert(904)], $teile), '6 mm + 2 m = 2006 mm');
        self::assertSame(['units' => 20060, 'shape' => 904], $rechner->rechnen([[$plus, 4], [$plus, 1]], [1 => $wert(901), 4 => $wert(904)], $teile), '2 m + 6 mm = 2,006 m');
        self::assertNull($rechner->rechnen([[$plus, 1], [$plus, 5]], [1 => $wert(901), 5 => $wert(905)], $teile), 'Länge und Temperatur bleiben getrennt');
    }

    /** D-1477: a field choosing a constant offers its target («all») and every level below, with the way from the target. */
    #[Test]
    public function a_constant_chooser_offers_the_target_and_every_level_below(): void
    {
        $systeme = $this->editor->createNode('Computer-Systeme', $this->branchRoot['constants']->id);
        $pc      = $this->editor->createNode('PC', $systeme->id);
        $xt      = $this->editor->createNode('XT', $pc->id);
        $at      = $this->editor->createNode('AT', $pc->id);
        $amiga   = $this->editor->createNode('Amiga', $systeme->id);
        $a500    = $this->editor->createNode('500', $amiga->id);
        $feld    = $this->editor->addField($this->thing('Hardware')->id, $systeme->id, 'systeme', RelationKind::Aggregation);
        $this->neuZeichnen();

        self::assertSame(
            [$systeme->id => 'Computer-Systeme', $pc->id => 'PC', $xt->id => 'PC › XT', $at->id => 'PC › AT', $amiga->id => 'Amiga', $a500->id => 'Amiga › 500'],
            $this->rendering->offeredFor($feld)
        );
    }

    /** D-540 stays where D-1477 does not reach: a target outside the constants offers its direct children only. */
    #[Test]
    public function a_chooser_outside_the_constants_offers_the_direct_children_only(): void
    {
        $arten = $this->thing('Bauformen');
        $smd   = $this->editor->createNode('SMD', $arten->id);
        $this->editor->createNode('0603', $smd->id);
        $feld  = $this->editor->addField($this->thing('Teil')->id, $arten->id, 'bauform', RelationKind::Aggregation);
        $this->neuZeichnen();

        self::assertSame([$smd->id => 'SMD'], $this->rendering->offeredFor($feld));
    }

    /** D-1436, live 29.11.: the dialog of a node choice is titled with the field, not with the first node it offers («Wählen: SMD»). */
    #[Test]
    public function a_node_choice_dialog_is_titled_with_its_field(): void
    {
        $formen = $this->editor->createNode('Bauteil-Bauformen', $this->branchRoot['constants']->id);
        $smd    = $this->editor->createNode('SMD', $formen->id);
        $this->editor->createNode('0603', $smd->id);
        $tht    = $this->editor->createNode('THT', $formen->id);
        $this->editor->createNode('0204', $tht->id);
        $feld   = $this->editor->addField($this->thing('Widerstand')->id, $formen->id, 'Bauform', RelationKind::Aggregation);
        $this->einstellung($feld, 'renderer', TypedValue::ofText(\Taxmod\Core\Renderer\ChooserRenderer::NAME));
        $this->einstellung($feld, \Taxmod\Core\Renderer\ChooserRenderer::DIALOG, TypedValue::ofBool(true));

        $markup = \Taxmod\WordPress\Draw\Markup::of($this->rendering->withDialogWords('OK', 'Cancel', 'Tree', choose: 'Choose: %s')->fieldsFor([$feld], [], Purpose::Edit, 'v')[0]->result);

        self::assertStringContainsString('Choose: Bauform', $markup);
        self::assertStringNotContainsString('Choose: SMD', $markup);
        self::assertStringContainsString('<span class="screen-reader-text">Bauform</span>', $markup, 'the empty choice names the field for a reader');
    }

    /** D-1755 (Stefan 12.12. «ein Plus an erweiterbaren Listen»): a flat choice list under «Konstanten» gets «+» beside its select. */
    #[Test]
    public function a_flat_choice_list_of_the_constants_takes_new_values_beside_its_select(): void
    {
        $liste = $this->editor->createNode('Verdrahtungen', $this->branchRoot['constants']->id, \Taxmod\Core\Model\NodeClass\Choice::class);
        $this->editor->createNode('1:1 (Patch)', $liste->id);
        $this->editor->createNode('Nullmodem', $liste->id);
        $feld  = $this->editor->addField($this->thing('Kabel')->id, $liste->id, 'Verdrahtung', RelationKind::Aggregation);
        $this->neuZeichnen();

        $wahl = $this->rendering->fieldsFor([$feld], [], Purpose::Edit, 'v')[0]->result->piece;

        self::assertInstanceOf(\Taxmod\Core\Description\Choosing::class, $wahl);
        self::assertSame($liste->id, $wahl->growsUnder);
        self::assertTrue($this->rendering->takesNewValues($liste->id));
        self::assertSame(0, $this->rendering->fieldsFor([$feld], [], Purpose::Display, 'v')[0]->result->piece?->growsUnder ?? 0, 'shown, not typed: no «+»');
    }

    /** D-1755: a list whose values the code knows is switched off at the list — no «+», and the server refuses. */
    #[Test]
    public function a_choice_list_switched_off_takes_no_new_values(): void
    {
        $liste = $this->editor->createNode('Bestellstatus', $this->branchRoot['constants']->id, \Taxmod\Core\Model\NodeClass\Choice::class);
        $this->editor->createNode('offen', $liste->id);
        $this->editor->createNode('bestellt', $liste->id);
        $feld  = $this->editor->addField($this->thing('Bestellung')->id, $liste->id, 'Status', RelationKind::Aggregation);
        $this->einstellung($liste, \Taxmod\Core\Model\NodeClass\Choice::EXTENDABLE, TypedValue::ofBool(false));

        self::assertSame(0, $this->rendering->fieldsFor([$feld], [], Purpose::Edit, 'v')[0]->result->piece->growsUnder);
        self::assertFalse($this->rendering->takesNewValues($liste->id));

        // Like every setting: the list presets, the field decides — form and server answer alike.
        $this->einstellung($feld, \Taxmod\Core\Model\NodeClass\Choice::EXTENDABLE, TypedValue::ofBool(true));

        self::assertSame($liste->id, $this->rendering->fieldsFor([$feld], [], Purpose::Edit, 'v')[0]->result->piece->growsUnder);
        self::assertSame($feld->id, $this->rendering->fieldsFor([$feld], [], Purpose::Edit, 'v')[0]->result->piece->growsField);
        self::assertTrue($this->rendering->takesNewValues($liste->id, $feld->id));
        self::assertFalse($this->rendering->takesNewValues($liste->id));
    }

    /** D-1755: a list with levels (and a list outside the constants) keeps its select alone — «+» would not know where the value goes. */
    #[Test]
    public function a_choice_list_with_levels_or_outside_the_constants_takes_no_new_values(): void
    {
        $systeme = $this->editor->createNode('Computer-Systeme', $this->branchRoot['constants']->id, \Taxmod\Core\Model\NodeClass\Choice::class);
        $pc      = $this->editor->createNode('PC', $systeme->id, \Taxmod\Core\Model\NodeClass\Choice::class);
        $this->editor->createNode('XT', $pc->id);
        $draussen = $this->editor->createNode('Formen', $this->thing('Teil')->id, \Taxmod\Core\Model\NodeClass\Choice::class);
        $this->editor->createNode('rund', $draussen->id);
        $this->editor->createNode('eckig', $draussen->id);
        $this->neuZeichnen();

        self::assertFalse($this->rendering->takesNewValues($systeme->id));
        self::assertFalse($this->rendering->takesNewValues($draussen->id));
        self::assertFalse($this->rendering->takesNewValues(0));
    }

    /** D-1755, e2e 12.12. («Verdrahtung» ohne «+»): a list with a renderer at its node is drawn by the chooser — the «+» comes along. */
    #[Test]
    public function a_flat_list_with_a_renderer_at_its_node_keeps_its_plus(): void
    {
        foreach ([\Taxmod\Core\Renderer\ChoiceRenderer::NAME, \Taxmod\Core\Renderer\ComplexRenderer::NAME, \Taxmod\Core\Renderer\ChooserRenderer::NAME] as $renderer) {
            $liste = $this->editor->createNode('Verdrahtungen ' . $renderer, $this->branchRoot['constants']->id, \Taxmod\Core\Model\NodeClass\Choice::class);
            $this->editor->createNode('1:1 (Patch)', $liste->id);
            $this->editor->createNode('Nullmodem', $liste->id);
            $feld  = $this->editor->addField($this->thing('Kabel')->id, $liste->id, 'Verdrahtung ' . $renderer, RelationKind::Aggregation);
            $this->einstellung($liste, 'renderer', TypedValue::ofText($renderer));

            $wahl = $this->rendering->fieldsFor([$feld], [], Purpose::Edit, 'v')[0]->result->piece;

            self::assertInstanceOf(\Taxmod\Core\Description\Choosing::class, $wahl, $renderer);
            self::assertSame($liste->id, $wahl->growsUnder, $renderer);
            self::assertSame($feld->id, $wahl->growsField, $renderer);
        }
    }

    /** D-1477 for lists with levels only — e2e 12.12.: «Beziehung» offered «Bezeichnungsbeziehungen» itself as a value. */
    #[Test]
    public function a_flat_constant_list_does_not_offer_itself(): void
    {
        $liste = $this->editor->createNode('Bezeichnungsbeziehungen', $this->branchRoot['constants']->id, \Taxmod\Core\Model\NodeClass\Choice::class);
        $syn   = $this->editor->createNode('Synonym', $liste->id);
        $alt   = $this->editor->createNode('Altname', $liste->id);
        $feld  = $this->editor->addField($this->thing('Bezeichnung')->id, $liste->id, 'Beziehung', RelationKind::Aggregation);
        $this->neuZeichnen();

        self::assertSame([$syn->id => 'Synonym', $alt->id => 'Altname'], $this->rendering->offeredFor($feld));
        self::assertArrayNotHasKey($liste->id, $this->rendering->fieldsFor([$feld], [], Purpose::Edit, 'v')[0]->result->piece->options);
    }

    /** Stefan 2026-12-30 (revision #48255): «es ist im Prinzip auch eine Quelle und ist dann Typ Beitrag … die Überschrift Beiträge fällt weg». */
    #[Test]
    public function a_readers_view_draws_the_own_posts_as_the_first_rows_of_the_sources(): void
    {
        $text        = $this->type('Text');
        $kategorien  = $this->editor->createNode('Kategorien', $this->branchRoot['constants']->id);
        $eigener     = $this->editor->createNode('Eigener Beitrag', $kategorien->id, \Taxmod\Core\Model\NodeClass\Constant::class);
        $this->editor->createNode('Gerber', $kategorien->id, \Taxmod\Core\Model\NodeClass\Constant::class);
        $quelle      = $this->thing('Quellenverzeichnis');
        $bezeichnung = $this->editor->addField($quelle->id, $text->id, 'Bezeichnung');
        $webseite    = $this->editor->addField($quelle->id, $text->id, 'Webseite');
        $kategorie   = $this->editor->addField($quelle->id, $kategorien->id, 'Kategorie', RelationKind::Aggregation);
        $medium      = $this->thing('Medium');
        $adresse     = $this->editor->addField($medium->id, $text->id, 'Adresse');
        $beschrift   = $this->editor->addField($medium->id, $text->id, 'Beschriftung');
        $revision    = $this->thing('Revision');
        $quellen     = $this->editor->addField($revision->id, $quelle->id, 'Quellen', RelationKind::Aggregation);
        $quellen     = $this->editor->setMultiplicity($revision->id, $quellen->id, \Taxmod\Core\Model\Multiplicity::ZeroToMany);
        $beitraege   = $this->editor->addField($revision->id, $medium->id, 'Beiträge');
        $beitraege   = $this->editor->setMultiplicity($revision->id, $beitraege->id, \Taxmod\Core\Model\Multiplicity::ZeroToMany);
        $this->einstellung($revision, 'renderer', TypedValue::ofText(ComplexRenderer::NAME));

        $gerber = $this->records->add(new NodeRecord(0, $quelle->id, 1, '2026-12-30 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($gerber, $bezeichnung->id, TypedValue::ofText('Gerberdateien rev0.1')));
        $this->records->putValue(RelationRecord::direct($gerber, $webseite->id, TypedValue::ofText('https://example.org/gerber.zip')));
        $satz = $this->records->add(new NodeRecord(0, $revision->id, 1, '2026-12-30 10:00:00', RecordType::User));
        $teil = $this->records->add(new NodeRecord(0, $medium->id, 1, '2026-12-30 10:00:00', RecordType::User));
        $this->records->putValue(RelationRecord::direct($teil, $adresse->id, TypedValue::ofText('https://example.org/?p=13506')));
        $this->records->putValue(RelationRecord::direct($teil, $beschrift->id, TypedValue::ofText('MCE-Blaster')));
        $this->records->putValue(RelationRecord::direct($satz, $beitraege->id, TypedValue::ofRecordReference($teil), '', 0));

        $merge = \Taxmod\Core\Service\PostsAmongSources::fromRoles(\Taxmod\Core\Role\RoleMap::fromArray([
            'fields' => ['sources' => $quellen->id, 'posts' => $beitraege->id, 'medium_address' => $adresse->id, 'medium_caption' => $beschrift->id,
                'label' => $bezeichnung->id, 'source_website' => $webseite->id, 'source_category' => $kategorie->id],
            'values' => ['category_own_post' => $eigener->id],
        ]));
        self::assertNotNull($merge);

        $zeichne = function (bool $mitQuelle) use ($merge, $revision, $quellen, $beitraege, $satz, $gerber): string {
            if ($mitQuelle) {
                $this->records->putValue(RelationRecord::direct($satz, $quellen->id, TypedValue::ofRecordReference($gerber), '', 0));
            }

            [$felder, $teile] = $merge->merge([$quellen, $beitraege], $this->rendering->partsOfRecord($satz, [$quellen, $beitraege]));

            return \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($revision, $felder, [], Purpose::Display, '', recordParts: $teile, recordId: $satz));
        };

        $nurBeitrag = $zeichne(false);
        self::assertStringContainsString('<h4 class="taxmod-complex-heading">Quellen', $nurBeitrag, 'ohne eigene Quelle steht der Beitrag unter «Quellen»');
        self::assertStringNotContainsString('Beiträge', $nurBeitrag, 'kein eigener Abschnitt «Beiträge»');
        self::assertStringContainsString('Eigener Beitrag', $nurBeitrag, 'Typ Beitrag');

        $beides = $zeichne(true);
        self::assertSame(2, substr_count($beides, '<tr class="taxmod-table-row">'), 'eine Tabelle, Beitrag und Quelle');
        self::assertLessThan(strpos($beides, 'Gerberdateien rev0.1'), strpos($beides, 'MCE-Blaster'), 'der Beitrag zuerst');
        self::assertStringContainsString('https://example.org/?p=13506', $beides, 'die Adresse des Beitrags ist der Link');
        self::assertStringNotContainsString('Beiträge', $beides);
        self::assertSame([[$quellen], []], $merge->merge([$quellen, $beitraege], []), 'ohne Beiträge fällt nur der leere Abschnitt weg');

        // Stefan 2026-12-30: a module adds the project's original page and repository after the posts.
        [$felder, $teile] = $merge->merge([$quellen, $beitraege], $this->rendering->partsOfRecord($satz, [$quellen, $beitraege]), [
            ['label' => 'sfambach/mceblaster @ v0.1', 'address' => 'https://github.com/sfambach/mceblaster/tree/v0.1', 'category' => 0],
            ['label' => 'ohne Adresse', 'address' => '', 'category' => 0],
        ]);
        $mehr = \Taxmod\WordPress\Draw\Markup::of($this->rendering->nodeAsForm($revision, $felder, [], Purpose::Display, '', recordParts: $teile, recordId: $satz));

        self::assertSame(3, substr_count($mehr, '<tr class="taxmod-table-row">'), 'Beitrag, Repo, Quelle — die Zeile ohne Adresse fällt weg');
        self::assertLessThan(strpos($mehr, 'Gerberdateien rev0.1'), strpos($mehr, 'sfambach/mceblaster @ v0.1'), 'nach dem Beitrag, vor den eigenen Quellen');
        self::assertLessThan(strpos($mehr, 'sfambach/mceblaster @ v0.1'), strpos($mehr, 'MCE-Blaster'), 'der Beitrag zuerst');
    }
}
