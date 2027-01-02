<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\WordPress\Draw\DialogMarkup;
use Taxmod\Core\Renderer\SummaryRenderer;

/** D-1163: a single choice is a greyed field with the tree button beside it, both opening the dialog. */
final class PickFieldTest extends TestCase
{
    #[Test]
    public function a_chooser_with_a_tree_word_gets_the_field_and_the_tree_button(): void
    {
        $html = DialogMarkup::of('sw', 'Kiste groß', 'Kiste groß', '<span>tree</span>', '', 'taxmod-record-dialog-open', ok: 'OK', cancel: 'Abbrechen', tree: 'Baum');

        self::assertStringStartsWith('<span class="taxmod-chooser taxmod-pick">', $html);
        self::assertMatchesRegularExpression('~<label class="taxmod-record-dialog-open" for="sw">Kiste groß</label><label class="button taxmod-icon-button taxmod-pick-tree" for="sw" title="Baum" aria-label="Baum">~', $html, 'Live-Check 19: the tree button names itself, its shape is mute');
    }

    #[Test]
    public function a_dialog_without_a_tree_word_stays_as_it_was(): void
    {
        $html = DialogMarkup::of('sw', 'x', 'x', '', '');

        self::assertStringStartsWith('<span class="taxmod-chooser">', $html);
        self::assertStringNotContainsString('taxmod-pick-tree', $html);
    }

    #[Test]
    public function a_module_gets_the_same_record_choice_with_tree_and_new_here(): void
    {
        // D-1182, his word 2026-11-05: «müsste tree chooser sein mehr als eine ebene und man müsste neu eingeben können».
        $baum = [
            ['depth' => 0, 'name' => 'Firmen', 'records' => [], 'node' => 10, 'newWord' => 'New here …', 'createWord' => 'Create'],
            ['depth' => 1, 'name' => 'Lieferant', 'records' => [7 => 'Reichelt'], 'node' => 11, 'newWord' => 'New here …', 'createWord' => 'Create'],
            ['depth' => 1, 'name' => 'Hersteller', 'records' => [8 => 'ASUS'], 'node' => 12, 'newWord' => 'New here …', 'createWord' => 'Create'],
        ];
        $html = (new \Taxmod\WordPress\Draw\EdgeDrawer())->draw(SummaryRenderer::pick('sources[0][firm]', '', $baum, 8, ['tree' => 'Baum', 'ok' => 'OK']));

        self::assertStringContainsString('taxmod-record-pick taxmod-record-taken', $html);
        self::assertStringContainsString('>ASUS</label><label class="button taxmod-icon-button taxmod-pick-tree"', $html);
        self::assertMatchesRegularExpression('~<input type="radio" name="sources\[0\]\[firm\]" value="8" checked>~', $html);
        self::assertStringContainsString('taxmod-record-treetoggle', $html, 'more than one level: the tree');
        self::assertSame(3, substr_count($html, 'class="taxmod-record-new"'));
        self::assertStringContainsString('data-taxmod-search="asus hersteller"', $html);
    }

    #[Test]
    public function a_named_field_titles_its_dialog_and_search_by_the_field_not_the_first_group(): void
    {
        // Gesamttest 2.0 (26.12.): «Neuer Auftrag» › Revision was titled by its first project.
        $baum = [
            ['depth' => 0, 'name' => 'Projekt Alpha', 'records' => []],
            ['depth' => 1, 'name' => 'Platine A', 'records' => [11 => 'Platine A · 1.0']],
            ['depth' => 0, 'name' => 'Projekt Beta', 'records' => []],
            ['depth' => 1, 'name' => 'PicoPOST', 'records' => [21 => 'PicoPOST · 1.3']],
        ];
        $html = (new \Taxmod\WordPress\Draw\EdgeDrawer())->draw(SummaryRenderer::pick('revision', 'f', $baum, null, ['tree' => 'Baum', 'label' => 'Revision'], false));

        self::assertStringContainsString('aria-level="2">Revision</span>', $html);
        self::assertStringContainsString('class="taxmod-record-search" autocomplete="off" aria-label="Revision"', $html);
        self::assertStringContainsString('<span class="screen-reader-text">Revision</span>', $html);
        self::assertStringNotContainsString('aria-label="Projekt Alpha"', $html);
    }

    #[Test]
    public function without_a_label_the_tree_root_still_names_the_dialog(): void
    {
        $html = (new \Taxmod\WordPress\Draw\EdgeDrawer())->draw(SummaryRenderer::pick('firm', '', [['depth' => 0, 'name' => 'Firmen', 'records' => [7 => 'Reichelt']]], null, ['tree' => 'Baum']));

        self::assertStringContainsString('aria-level="2">Firmen</span>', $html);
        self::assertStringContainsString('aria-label="Firmen"', $html);
    }

    #[Test]
    public function the_opener_names_the_field_as_tooltip_and_aria_label(): void
    {
        // Earth-Test 196: the opener of the chooser had neither title nor aria-label.
        $baum  = [['depth' => 0, 'name' => 'Projekt Alpha', 'records' => [11 => 'Platine A · 1.0']]];
        $named = (new \Taxmod\WordPress\Draw\EdgeDrawer())->draw(SummaryRenderer::pick('revision', 'f', $baum, 11, ['tree' => 'Baum', 'label' => 'Revision']));
        $root  = (new \Taxmod\WordPress\Draw\EdgeDrawer())->draw(SummaryRenderer::pick('revision', 'f', $baum, null, ['tree' => 'Baum']));

        $empty = (new \Taxmod\WordPress\Draw\EdgeDrawer())->draw(SummaryRenderer::pick('revision', 'f', $baum, null, ['tree' => 'Baum', 'label' => 'Revision']));

        // WCAG 2.5.3 (Prüftor zu #998): a shown choice stays the name — the field's word only as tooltip.
        self::assertMatchesRegularExpression('~<label class="taxmod-record-dialog-open" for="[^"]+" title="Revision" data-taxmod-name="Revision">Platine A · 1\.0</label>~', $named);
        self::assertMatchesRegularExpression('~<label class="taxmod-record-dialog-open" for="[^"]+" title="Revision" data-taxmod-name="Revision" aria-label="Revision">~', $empty);
        self::assertMatchesRegularExpression('~<label class="taxmod-record-dialog-open" for="[^"]+" title="Projekt Alpha" data-taxmod-name="Projekt Alpha" aria-label="Projekt Alpha">~', $root);
    }
}
