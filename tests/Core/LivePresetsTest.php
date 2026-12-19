<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Model\LivePresets;
use Taxmod\Core\Model\RelationRecord;
use Taxmod\Core\Model\TypedValue;

/**
 * D-1794: a node's presets read live at its records — rules 2 to 4 of the build brief.
 *
 * @see docs/NewConcept/90-decision-log.md
 */
final class LivePresetsTest extends TestCase
{
    private const ROOT  = 1;
    private const GROUP = 2;
    private const SUB   = 3;

    private const COLOUR = 11;
    private const PINS   = 12;
    private const MAKER  = 13;
    private const PARTS  = 14;

    /** @return array<int, array<int, list<RelationRecord>>> */
    private static function presets(): array
    {
        return [
            self::GROUP => [
                self::COLOUR => [new RelationRecord(900, self::COLOUR, '', TypedValue::ofText('grün'), 5001)],
                self::MAKER  => [new RelationRecord(900, self::MAKER, '', TypedValue::ofText('DAOKAI'), 5002)],
                self::PARTS  => [new RelationRecord(900, self::PARTS, '', TypedValue::ofRecordReference(77), 5003)],
            ],
            self::SUB => [
                self::COLOUR => [new RelationRecord(901, self::COLOUR, '', TypedValue::ofText('schwarz'), 5004)],
            ],
        ];
    }

    #[Test]
    public function the_switch_off_leaves_an_editable_field_alone(): void
    {
        self::assertSame([], LivePresets::at(42, [self::ROOT, self::GROUP], self::presets(), false, []));
    }

    #[Test]
    public function a_read_only_field_lives_whatever_the_switch_says(): void
    {
        $at = LivePresets::at(42, [self::ROOT, self::GROUP], self::presets(), false, [self::MAKER => true]);

        self::assertSame([self::MAKER], array_keys($at));
        self::assertSame(42, $at[self::MAKER][0]->recordId);
        self::assertSame(self::GROUP, $at[self::MAKER][0]->presetFrom);
        self::assertNull($at[self::MAKER][0]->id);

        $own   = [new RelationRecord(42, self::MAKER, '', TypedValue::ofText('alt'), 7001)];
        $shown = LivePresets::shown($own, $at, [self::MAKER => true]);

        self::assertCount(1, $shown);
        self::assertSame('DAOKAI', $shown[0]->value->text);
    }

    #[Test]
    public function the_nearest_node_in_the_path_wins_and_a_record_reference_never_lives(): void
    {
        $at = LivePresets::at(42, [self::ROOT, self::GROUP, self::SUB], self::presets(), true, []);

        self::assertSame('schwarz', $at[self::COLOUR][0]->value->text);
        self::assertSame(self::SUB, $at[self::COLOUR][0]->presetFrom);
        self::assertArrayHasKey(self::MAKER, $at);
        self::assertArrayNotHasKey(self::PARTS, $at);
    }

    #[Test]
    public function an_own_value_is_a_difference_and_stays(): void
    {
        $at    = LivePresets::at(42, [self::ROOT, self::GROUP], self::presets(), true, []);
        $own   = [new RelationRecord(42, self::COLOUR, '', TypedValue::ofText('blau'), 7001), new RelationRecord(42, self::PINS, '', TypedValue::ofInt(40), 7002)];
        $shown = LivePresets::shown($own, $at, []);
        $words = [];

        foreach ($shown as $row) {
            $words[$row->relationId] = [$row->value->text ?? $row->value->int, $row->isPreset()];
        }

        self::assertSame(['blau', false], $words[self::COLOUR]);
        self::assertSame([40, false], $words[self::PINS]);
        self::assertSame(['DAOKAI', true], $words[self::MAKER]);
    }

    #[Test]
    public function a_value_equal_to_the_preset_is_said_already(): void
    {
        $at = LivePresets::at(42, [self::ROOT, self::GROUP], self::presets(), true, []);

        self::assertTrue(LivePresets::says($at[self::COLOUR], TypedValue::ofText('grün')));
        self::assertFalse(LivePresets::says($at[self::COLOUR], TypedValue::ofText('blau')));
        self::assertFalse(LivePresets::says($at[self::COLOUR], TypedValue::ofText('grün'), 'en_US'));
    }
}
