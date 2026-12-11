<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Model\Node;
use Taxmod\Core\Model\RecordInTree;
use Taxmod\Core\Model\RecordType;
use Taxmod\Core\Model\NodeRecord;
use Taxmod\Core\Model\RelationRecord;
use Taxmod\Core\Model\TypedValue;
use Taxmod\Core\Renderer\ChooserRenderer;
use Taxmod\Core\Renderer\ShippedRenderers;
use Taxmod\Core\Service\RecordTree;
use Taxmod\Core\Service\Rendering;
use Taxmod\Tests\Core\Fake\FixedFramework;
use Taxmod\Tests\Core\Fake\InMemoryNodes;
use Taxmod\Tests\Core\Fake\InMemoryRecords;
use Taxmod\Tests\Core\Fake\InMemoryRelations;
use Taxmod\Tests\Core\Fake\RememberedTypeNodes;

/**
 * The records of one node as a tree by their «Übergeordnet» field, in the node chooser's view ([D-1084](../../docs/NewConcept/90-decision-log.md)).
 *
 * ⚠️ *His word: «ja sätze im baum passen». Rules the walk keeps because the data cannot: a missing parent puts a record at the top,
 * a cycle does not hang, an excluded record takes its subtree with it.*
 */
final class RecordTreeTest extends TestCase
{
    /** @return list<array{int, int, bool}> id, depth, hasChildren */
    private static function shape(array $rows): array
    {
        return array_map(static fn (array $r): array => [$r['record']->id, $r['depth'], $r['hasChildren']], $rows);
    }

    /** @return list<RecordInTree> Haus(1) › Keller(2) › Regal(3) › Kiste(4); Garage(5) › Werkbank(6) */
    private static function lager(): array
    {
        return [
            new RecordInTree(4, 3, 'Kiste'),
            new RecordInTree(1, null, 'Haus'),
            new RecordInTree(3, 2, 'Regal'),
            new RecordInTree(2, 1, 'Keller'),
            new RecordInTree(5, null, 'Garage'),
            new RecordInTree(6, 5, 'Werkbank'),
        ];
    }

    #[Test]
    public function records_are_nested_by_their_parent_and_siblings_read_in_order(): void
    {
        self::assertSame(
            [[5, 0, true], [6, 1, false], [1, 0, true], [2, 1, true], [3, 2, true], [4, 3, false]],
            self::shape(RecordTree::walk(self::lager()))
        );
    }

    /** D-1095: a sibling with its own rank stands first, by rank; the others follow by word. */
    #[Test]
    public function siblings_with_a_rank_stand_first_in_rank_order(): void
    {
        $rows = RecordTree::walk([
            new RecordInTree(1, null, 'Alpha'),
            new RecordInTree(2, null, 'Beta', 2),
            new RecordInTree(3, null, 'Gamma', 1),
            new RecordInTree(4, null, 'Delta'),
        ]);

        self::assertSame([3, 2, 1, 4], array_map(static fn (array $r): int => $r['record']->id, $rows));
    }

    #[Test]
    public function siblings_sort_naturally(): void
    {
        $rows = RecordTree::walk([new RecordInTree(1, null, 'Fach 10'), new RecordInTree(2, null, 'Fach 2'), new RecordInTree(3, null, 'fach 1')]);

        self::assertSame([3, 2, 1], array_map(static fn (array $r): int => $r['record']->id, $rows));
    }

    #[Test]
    public function a_record_whose_parent_is_missing_stands_at_the_top(): void
    {
        $rows = RecordTree::walk([new RecordInTree(1, 999, 'Waise'), new RecordInTree(2, 1, 'Kind'), new RecordInTree(3, 3, 'Selbst')]);

        self::assertSame([[3, 0, false], [1, 0, true], [2, 1, false]], self::shape($rows), 'Selbst before Waise, by their words');
    }

    #[Test]
    public function a_cycle_does_not_hang_and_every_record_in_it_is_placed_once(): void
    {
        $rows = RecordTree::walk([
            new RecordInTree(7, 9, 'C'),
            new RecordInTree(8, 7, 'A'),
            new RecordInTree(9, 8, 'B'),
            new RecordInTree(1, null, 'Haus'),
        ]);

        self::assertSame([[1, 0, false], [7, 0, true], [8, 1, true], [9, 2, false]], self::shape($rows));
    }

    #[Test]
    public function an_excluded_record_takes_its_subtree_with_it(): void
    {
        $ids = array_map(static fn (array $r): int => $r['record']->id, RecordTree::walk(self::lager(), null, [2, 5]));

        self::assertSame([1], $ids);
    }

    #[Test]
    public function an_excluded_record_hides_what_lies_below_it_even_inside_a_cycle(): void
    {
        $ids = array_map(static fn (array $r): int => $r['record']->id, RecordTree::walk([
            new RecordInTree(1, 3, 'A'),
            new RecordInTree(2, 1, 'B'),
            new RecordInTree(3, 2, 'C'),
        ], null, [2]));

        self::assertSame([], $ids, 'C hangs under the excluded B and A under C — the whole cycle lies below B');
    }

    #[Test]
    public function root_gives_that_record_and_what_lies_below_it(): void
    {
        self::assertSame([[2, 0, true], [3, 1, true], [4, 2, false]], self::shape(RecordTree::walk(self::lager(), 2)));
        self::assertSame([], RecordTree::walk(self::lager(), 99));
        self::assertSame([], RecordTree::walk(self::lager(), 2, [2]));
    }

    #[Test]
    public function the_parent_links_come_from_the_reference_field_and_settings_records_stay_out(): void
    {
        $records = new InMemoryRecords();
        $haus    = $records->add(new NodeRecord(0, 50, 1, '2026-11-02'));
        $keller  = $records->add(new NodeRecord(0, 50, 1, '2026-11-02'));
        $records->add(new NodeRecord(0, 50, 1, '2026-11-02', RecordType::Settings));
        $fremd   = $records->add(new NodeRecord(0, 51, 1, '2026-11-02'));
        $records->putValue(new RelationRecord($keller, 77, '', TypedValue::ofRecordReference($haus)));
        $records->putValue(new RelationRecord($haus, 78, '', TypedValue::ofRecordReference($keller)));

        self::assertSame([$haus => null, $keller => $haus], $records->parentLinksOf(50, 77));
        self::assertArrayNotHasKey($fremd, $records->parentLinksOf(50, 77));
    }

    #[Test]
    public function the_chooser_draws_them_with_the_node_choosers_dialog_rows_and_search_field(): void
    {
        $html = \Taxmod\WordPress\Draw\Markup::of($this->rendering()->recordChooser(
            RecordTree::walk(self::lager(), null, [5]),
            'lager[ort]',
            3,
            [1],
            '',
            formId: 'lager-form',
            settings: ChooserRenderer::asDialog()
        ));

        self::assertStringContainsString('taxmod-dialog', $html);
        self::assertStringContainsString('taxmod-tree-filter', $html);
        self::assertSame(4, preg_match_all('~class="taxmod-tree-row[ "]~', $html));
        self::assertStringNotContainsString('Garage', $html);
        self::assertMatchesRegularExpression('~<input type="radio" name="lager\[ort\]" value="3" checked form="lager-form"~', $html);
        self::assertStringNotContainsString('value="1"', $html, 'Haus is shown but cannot be picked');
        self::assertStringContainsString('taxmod-chooser-fixed', $html);
        self::assertMatchesRegularExpression('~taxmod-tree-row-shut" data-depth="3"~', $html, 'Kiste lies under the chosen, closed Regal');
        self::assertDoesNotMatchRegularExpression('~taxmod-tree-row-shut" data-depth="2"~', $html, 'the way to the chosen record stands open');
        // His report 2026-11-04: «nach auswahl wird platzart nicht angezeigt aber gesetzt wird es» — the opener shows the choice, so the script writes a new one into it.
        self::assertStringContainsString('taxmod-dialog-open ' . ChooserRenderer::SHOWS_CHOICE . '"', $html);
        // D-1163, his word 2026-11-04: «bei einfacher auswahl ein ausgegrautes feld … und recht daneben … das baum symbol das öffnet den dialog».
        self::assertStringContainsString('class="taxmod-chooser taxmod-pick"', $html);
        self::assertMatchesRegularExpression('~<label class="button taxmod-icon-button taxmod-pick-tree" for="[^"]+"[^>]*><span class="[^"]*dashicons-networking~', $html);
        self::assertStringNotContainsString('taxmod-record-quick', $html, 'no stray search field before the dialog');
    }

    #[Test]
    public function a_record_word_is_escaped(): void
    {
        $html = \Taxmod\WordPress\Draw\Markup::of($this->rendering()->recordChooser(RecordTree::walk([new RecordInTree(1, null, '<b>Fach</b> & "1"')]), 'ort'));

        self::assertStringNotContainsString('<b>Fach</b>', $html);
        self::assertStringContainsString('&lt;b&gt;Fach&lt;/b&gt; &amp;', $html);
    }

    #[Test]
    public function preferredRecordsStandOnTopInAnOpenGroupNothingCanPick(): void
    {
        $rows = RecordTree::walk([
            new RecordInTree(1, null, 'Erdgeschoss'),
            new RecordInTree(2, 1, 'Regal'),
            new RecordInTree(3, 2, 'Fach 3'),
            new RecordInTree(4, null, 'Obergeschoss'),
            new RecordInTree(5, 4, 'Fach 3'),
        ]);
        $top = RecordTree::preferredOnTop($rows, [5, 3, 99], 'Preferred');

        self::assertSame(RecordTree::PREFERRED_GROUP, $top[0]['record']->id);
        self::assertSame(['★ Obergeschoss › Fach 3', '★ Erdgeschoss › Regal › Fach 3'], [$top[1]['record']->label(), $top[2]['record']->label()], 'in the order given, each with its way; an id the tree lacks is left out');
        self::assertSame(array_slice($top, 3), $rows, 'the tree below stays whole');
        self::assertSame($rows, RecordTree::preferredOnTop($rows, [], 'Preferred'), 'nothing preferred, nothing changes');

        $html = \Taxmod\WordPress\Draw\Markup::of($this->rendering()->recordChooser($top, 'location', null, [RecordTree::PREFERRED_GROUP]));
        self::assertStringNotContainsString('value="-1"', $html, 'the group cannot be picked');
        self::assertStringContainsString('data-fold="auf"', explode('★', $html)[0], 'and stands open');
        self::assertSame(2, substr_count($html, 'value="5"'), 'a preferred record can be picked on top and in the tree');
    }

    /** Stefan 03.12. «Wählen: Bauteile» on the place chooser of «Umbuchen»: the caller names what is chosen (D-1436). */
    #[Test]
    public function theCallerNamesWhatTheDialogChooses(): void
    {
        $rows = RecordTree::walk([new RecordInTree(1, null, 'Bauteile'), new RecordInTree(2, 1, 'Box Motor')]);
        $dialog = \Taxmod\Core\Renderer\ChooserRenderer::asDialog();

        $named = \Taxmod\WordPress\Draw\Markup::of($this->rendering()->recordChooser($rows, 'location', null, [], '', '', \Taxmod\Core\Renderer\Level::Admin, '', $dialog, 'Ziel-Lagerort'));
        self::assertStringContainsString('Ziel-Lagerort', $named, 'the caller\'s word names the dialog');

        $plain = \Taxmod\WordPress\Draw\Markup::of($this->rendering()->recordChooser($rows, 'location', null, [], '', '', \Taxmod\Core\Renderer\Level::Admin, '', $dialog));
        self::assertStringNotContainsString('Ziel-Lagerort', $plain, 'without a word the first row still names it');
    }

    /**
     * Load time 11.12. (Eingebucht: 100 «Umbuchen» place choosers): a shared tree drawn once more for another field takes the template
     * already shared and draws only what its placeholder reads — the piece is the same as drawing the whole tree again.
     */
    #[Test]
    public function aSharedTreeDrawnAgainGivesTheSamePieceWithoutDrawingTheTree(): void
    {
        $rows   = RecordTree::walk([new RecordInTree(1, null, 'Lager'), new RecordInTree(2, 1, 'Regal'), new RecordInTree(3, 2, 'Box A'), new RecordInTree(4, 2, 'Box B'), new RecordInTree(5, null, 'Werkstatt')]);
        $dialog = ChooserRenderer::asDialog();
        $level  = \Taxmod\Core\Renderer\Level::Admin;
        $draw   = static fn (Rendering $r, string $name, ?int $chosen, string $form): string => (string) preg_replace(
            '/taxmod-dialog-[A-Za-z0-9_-]+/',
            'D',
            \Taxmod\WordPress\Draw\Markup::of($r->recordChooser($rows, $name, $chosen, [1], '', '', $level, $form, $dialog, 'Ziel-Lagerort'))
        );

        foreach ([null, 3] as $chosen) {
            $once  = $this->rendering()->withSharedRecordBodies($kept = new \Taxmod\Core\Renderer\SharedBodies());
            $draw($once, 'relocate[7]', $chosen, 'f7');
            $again = $draw($once, 'relocate[8]', $chosen, 'f8');

            $fresh = $this->rendering()->withSharedRecordBodies($alone = new \Taxmod\Core\Renderer\SharedBodies());
            $whole = $draw($fresh, 'relocate[8]', $chosen, 'f8');

            self::assertSame($whole, $again, 'the placeholder is the same, chosen: ' . var_export($chosen, true));
            self::assertSame(array_keys($alone->bodies()), array_keys($kept->bodies()), 'one template, the same one');
            self::assertStringContainsString('relocate[8]', $again);
        }
    }

    private function rendering(): Rendering
    {
        $relations = new InMemoryRelations();
        $nodes     = new InMemoryNodes($relations);
        $root      = Node::create(1, 'Root', null, null, 0);
        $trash     = Node::create(2, 'Trash', $root->path, 1, 0);
        $nodes->add($root);
        $nodes->add($trash);

        return new Rendering($nodes, new FixedFramework($root, $trash), ShippedRenderers::registry(), new RememberedTypeNodes());
    }
}
