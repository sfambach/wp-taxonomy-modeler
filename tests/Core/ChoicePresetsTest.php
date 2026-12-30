<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Model\LivePresets;
use Taxmod\Core\Model\RelationRecord;
use Taxmod\Core\Model\TypedValue;

/**
 * D-NNNN (Polzahl aus der Bauform): a field follows the node chosen in another field — one value there is fixed, several are the only
 * ones allowed, none leaves the field free. Stefan 30.12.2026, card «Polzahl und Reihenabstand künftig fest aus der Bauform ableiten?»:
 * «Ja, fest an der Bauform».
 */
final class ChoicePresetsTest extends TestCase
{
    private const FORMS  = 100; // «Bauteil-Bauformen»
    private const THT    = 101;
    private const DIP18  = 102;
    private const DIP24  = 103;
    private const TO220  = 104;

    private const BAUFORM     = 21; // the material's choice
    private const PINS        = 22; // the material's «Polzahl»
    private const WIDTH       = 23; // the material's «Sockelbreite»
    private const FORM_PINS   = 31; // «Polzahl» at the Bauformen
    private const FORM_WIDTHS = 32; // «Reihenabstände» at the Bauformen

    private const PIN_ELEMENT   = 500;
    private const WIDTH_ELEMENT = 501;

    private const NARROW = 601;
    private const WIDE   = 602;

    /** @return array<int, int> */
    private static function targets(): array
    {
        return [self::PINS => self::PIN_ELEMENT, self::FORM_PINS => self::PIN_ELEMENT, self::WIDTH => self::WIDTH_ELEMENT, self::FORM_WIDTHS => self::WIDTH_ELEMENT, self::BAUFORM => 999];
    }

    /** @return array<int, array<int, list<RelationRecord>>> */
    private static function presets(): array
    {
        return [
            self::DIP18 => [
                self::FORM_PINS   => [new RelationRecord(900, self::FORM_PINS, '', TypedValue::ofRecordReference(7718), 1)],
                self::FORM_WIDTHS => [new RelationRecord(900, self::FORM_WIDTHS, '', TypedValue::ofReference(self::NARROW), 2)],
            ],
            self::DIP24 => [
                self::FORM_PINS   => [new RelationRecord(901, self::FORM_PINS, '', TypedValue::ofRecordReference(7724), 3)],
                self::FORM_WIDTHS => [
                    new RelationRecord(901, self::FORM_WIDTHS, '', TypedValue::ofReference(self::NARROW), 4),
                    new RelationRecord(901, self::FORM_WIDTHS, '', TypedValue::ofReference(self::WIDE), 5, 1),
                ],
            ],
        ];
    }

    /** @return array<int, list<int>> */
    private static function paths(): array
    {
        return [self::DIP18 => [self::FORMS, self::THT, self::DIP18], self::DIP24 => [self::FORMS, self::THT, self::DIP24], self::TO220 => [self::FORMS, self::THT, self::TO220]];
    }

    /** @return array{fixed: array<int, list<RelationRecord>>, allowed: array<int, list<TypedValue>>} */
    private static function chosen(int $form, array $here = [self::PINS => true, self::WIDTH => true]): array
    {
        $shown = [self::BAUFORM => [new RelationRecord(42, self::BAUFORM, '', TypedValue::ofReference($form), 77)]];

        return LivePresets::fromChoice(42, [self::PINS => self::BAUFORM, self::WIDTH => self::BAUFORM], self::targets(), $here, $shown, self::paths(), self::presets());
    }

    #[Test]
    public function one_value_at_the_chosen_node_is_fixed_at_the_record(): void
    {
        $said = self::chosen(self::DIP18);

        self::assertSame([self::PINS, self::WIDTH], array_keys($said['fixed']));
        self::assertSame(7718, $said['fixed'][self::PINS][0]->value->reference);
        self::assertSame(42, $said['fixed'][self::PINS][0]->recordId);
        self::assertSame(self::DIP18, $said['fixed'][self::PINS][0]->presetFrom);
        self::assertTrue($said['fixed'][self::PINS][0]->fixed);
        self::assertSame(self::NARROW, $said['fixed'][self::WIDTH][0]->value->reference);
        self::assertSame([], $said['allowed']);
    }

    #[Test]
    public function several_values_are_the_only_ones_allowed(): void
    {
        $said = self::chosen(self::DIP24);

        self::assertSame([self::PINS], array_keys($said['fixed']));
        self::assertSame([self::WIDTH], array_keys($said['allowed']));
        self::assertTrue(LivePresets::allows($said['allowed'][self::WIDTH], TypedValue::ofReference(self::WIDE)));
        self::assertFalse(LivePresets::allows($said['allowed'][self::WIDTH], TypedValue::ofReference(603)));
        self::assertTrue(LivePresets::allows($said['allowed'][self::WIDTH], TypedValue::nothing()));
    }

    #[Test]
    public function a_chosen_node_without_a_value_leaves_the_field_free(): void
    {
        self::assertSame(['fixed' => [], 'allowed' => []], self::chosen(self::TO220));
    }

    #[Test]
    public function a_field_the_record_does_not_have_is_not_answered(): void
    {
        $said = self::chosen(self::DIP18, [self::WIDTH => true]);

        self::assertSame([self::WIDTH], array_keys($said['fixed']));
    }

    #[Test]
    public function nothing_chosen_says_nothing(): void
    {
        $said = LivePresets::fromChoice(42, [self::PINS => self::BAUFORM], self::targets(), [self::PINS => true], [], self::paths(), self::presets());

        self::assertSame(['fixed' => [], 'allowed' => []], $said);
    }

    #[Test]
    public function the_nearest_node_in_the_chosen_path_wins(): void
    {
        $presets = self::presets();
        $presets[self::THT] = [self::FORM_WIDTHS => [new RelationRecord(902, self::FORM_WIDTHS, '', TypedValue::ofReference(self::WIDE), 9)]];
        $shown   = [self::BAUFORM => [new RelationRecord(42, self::BAUFORM, '', TypedValue::ofReference(self::TO220), 77)]];

        $said = LivePresets::fromChoice(42, [self::WIDTH => self::BAUFORM], self::targets(), [self::WIDTH => true], $shown, self::paths(), $presets);

        self::assertSame(self::WIDE, $said['fixed'][self::WIDTH][0]->value->reference);

        $said = self::chosen(self::DIP18);
        self::assertSame(self::NARROW, $said['fixed'][self::WIDTH][0]->value->reference);
    }
}
