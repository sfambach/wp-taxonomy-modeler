<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Listing\NameChips;

/** D-1590 (3): the record chooser opens with chips from the chosen record's computed name. */
final class NameChipsTest extends TestCase
{
    #[Test]
    public function a_computed_name_gives_one_chip_per_part(): void
    {
        self::assertSame(['1 kΩ', '±1 %', '0603'], NameChips::of('1 kΩ · ±1 % · 0603'));
        self::assertSame([], NameChips::of('BC327'), 'a name of one part gives no chips');
    }

    #[Test]
    public function a_hit_keeps_a_chip_only_as_a_whole_part(): void
    {
        self::assertTrue(NameChips::keeps('1 kΩ · ±5 % · 0603', ['1 kΩ', '0603']));
        self::assertTrue(NameChips::keeps('1kΩ · ±5 % · 0603', ['1 kΩ']), 'with or without the space');
        self::assertFalse(NameChips::keeps('10 kΩ · ±1 % · 0603', ['1 kΩ']));
        self::assertFalse(NameChips::keeps('1 kΩ · ±1 % · 0805', ['0603']));
        self::assertTrue(NameChips::keeps('10 kΩ · 0805', []), 'no chip keeps everything');
    }

    #[Test]
    public function the_search_chooser_carries_its_chips_and_no_attribute_without_them(): void
    {
        $mit   = \Taxmod\WordPress\Draw\Markup::of(\Taxmod\Core\Description\RecordPicker::bySearch('v[1]', '', 7, '1 kΩ · 0603', null, [], chips: ['1 kΩ', '0603']));
        $ohne  = \Taxmod\WordPress\Draw\Markup::of(\Taxmod\Core\Description\RecordPicker::bySearch('v[1]', '', 7, 'BC327', null, []));
        self::assertStringContainsString('data-chips="[&quot;1 kΩ&quot;,&quot;0603&quot;]"', $mit);
        self::assertStringNotContainsString('data-chips', $ohne);
    }

    #[Test]
    public function a_chooser_taking_demands_names_its_list_and_its_guide(): void
    {
        // D-1642 step 2: the script asks for the chips with a rule from the list for the demands and the chosen record.
        $mit  = \Taxmod\WordPress\Draw\Markup::of(\Taxmod\Core\Description\RecordPicker::bySearch('v[5][8264]', '', 7, 'Taster', null, [], browse: ['demands' => '110713', 'guide' => '7']));
        $ohne = \Taxmod\WordPress\Draw\Markup::of(\Taxmod\Core\Description\RecordPicker::bySearch('v[5][8264]', '', 7, 'Taster', null, []));
        self::assertStringContainsString('data-browse-demands="110713"', $mit);
        self::assertStringContainsString('data-browse-guide="7"', $mit);
        self::assertStringNotContainsString('data-browse-demands', $ohne);
    }

    #[Test]
    public function the_lookup_words_skip_single_signs(): void
    {
        self::assertSame(['kω', '±1', '0603'], NameChips::words(['1 kΩ', '±1 %', '0603']));
    }
}
