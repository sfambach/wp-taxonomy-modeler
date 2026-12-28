<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Addon\SubstituteRule;
use Taxmod\Core\Model\RelationRecord;
use Taxmod\Core\Model\TypedValue;
use Taxmod\Core\Service\Demand;
use Taxmod\Core\Service\KeyValues;

/**
 * Ersatz nur mit gleichen Kennwerten der Kategorie (D-1540): 100 Ω = 0,1 kΩ, Hersteller zählt nicht.
 *
 * @see docs/NewConcept/90-decision-log.md D-1540
 */
final class KeyValuesTest extends TestCase
{
    private const VALUE   = 11;
    private const PACKAGE = 12;
    private const MAKER   = 13;
    private const NUMBER  = 21;
    private const PREFIX  = 22;
    private const UNIT    = 23;
    private const KILO    = 900;
    private const OHM     = 910;

    /** @param array<int, array{0: ?string, 1: int|null, 2: int}> $parts part → number (none: a unit alone), prefix, unit */
    private static function values(array $parts): array
    {
        $out = [];

        foreach ($parts as $part => [$number, $prefix, $unit]) {
            $out[$part] = array_values(array_filter([
                $number === null ? null : new RelationRecord($part, self::NUMBER, '', TypedValue::ofDecimal($number)),
                $prefix === null ? null : new RelationRecord($part, self::PREFIX, '', TypedValue::ofReference($prefix)),
                new RelationRecord($part, self::UNIT, '', TypedValue::ofReference($unit)),
            ]));
        }

        return $out;
    }

    /** @return list<RelationRecord> */
    private static function record(int $id, int $part, int $package, int $maker): array
    {
        return array_values(array_filter([
            $part === 0 ? null : new RelationRecord($id, self::VALUE, '', TypedValue::ofRecordReference($part)),
            new RelationRecord($id, self::PACKAGE, '', TypedValue::ofReference($package)),
            new RelationRecord($id, self::MAKER, '', TypedValue::ofRecordReference($maker)),
        ]));
    }

    /** @param array<int, SubstituteRule> $rules */
    private static function keys(array $records, array $fields = [self::VALUE, self::PACKAGE], array $rules = [], array $paths = []): KeyValues
    {
        $rows = [];

        foreach ($records as $id => [$part, $package, $maker]) {
            $rows[$id] = self::record($id, $part, $package, $maker);
        }

        $parts = self::values([
            101 => ['100', null, self::OHM],
            102 => ['0.1', self::KILO, self::OHM],
            103 => ['100', self::KILO, self::OHM],
            104 => ['100.000', null, self::OHM],
            105 => ['120', null, self::OHM],
            106 => ['220', null, self::OHM],
            107 => ['82', null, self::OHM],
            108 => [null, null, self::OHM],
        ]);

        return new KeyValues(
            array_fill_keys(array_keys($records), $fields),
            $rows,
            $parts,
            [self::KILO => ['factor' => '1000.000000000000000000000000000000', 'offset' => '0']],
            $rules,
            [],
            $paths,
        );
    }

    // Stefan 20.12. (card «Ja, Kinder erfüllen den Vater»): a bill asking «THT» takes «radial RM 2,5 mm» below it — only downward.

    #[Test]
    public function a_choice_below_the_wanted_one_fulfils_it(): void
    {
        // 5 «THT», 7 «radial RM 2,5 mm» below it, 6 «SMD» beside it.
        $paths = [5 => '1.5', 7 => '1.5.7', 6 => '1.6'];
        $keys  = self::keys([1 => [101, 5, 70], 2 => [101, 7, 71], 3 => [101, 6, 70]], paths: $paths);

        self::assertSame([1 => [2]], $keys->matching([1 => [2, 3]]), '«THT» takes the radial one below it, not the sibling');
    }

    // Stefan 28.12.: a generic material on the bill (no height, no contact kind) is fulfilled by the specific ones in stock.

    #[Test]
    public function a_key_field_the_wanted_material_leaves_empty_takes_any_value(): void
    {
        $keys = self::keys([1 => [0, 5, 70], 2 => [101, 5, 70], 3 => [103, 5, 71], 4 => [101, 6, 70]]);

        self::assertSame([1 => [2, 3]], $keys->matching([1 => [2, 3, 4]]), 'any value fulfils the empty one, the package still counts');
    }

    #[Test]
    public function a_candidate_leaving_empty_what_the_wanted_material_says_still_differs(): void
    {
        $keys = self::keys([1 => [101, 5, 70], 2 => [0, 5, 70]]);

        self::assertSame([], $keys->matching([1 => [2]]), 'only downward: a value unknown at the candidate is no match');
    }

    #[Test]
    public function a_material_saying_no_key_value_at_all_is_not_generic(): void
    {
        $keys = self::keys([1 => [0, 5, 70], 2 => [101, 5, 70]], [self::VALUE]);

        self::assertSame([], $keys->matching([1 => [2]]), 'a bare import record takes nothing by default');
    }

    #[Test]
    public function a_choice_above_the_wanted_one_does_not_fulfil_it(): void
    {
        $paths = [5 => '1.5', 7 => '1.5.7'];
        $keys  = self::keys([1 => [101, 7, 70], 2 => [101, 5, 70]], paths: $paths);

        self::assertSame([], $keys->matching([1 => [2]]), 'a material saying only «THT» does not fulfil «radial RM 2,5 mm»');
    }

    // D-1619 F2, Stefan 01.12. 13:47: the rule of each key value is data at the field — the part number «egal», a voltage «mindestens»,
    // a fuse's current «nächster»; a stand-in with a deviation is offered, the person decides.

    #[Test]
    public function a_field_any_value_may_take_is_not_compared(): void
    {
        $keys = self::keys([1 => [101, 5, 70], 2 => [101, 6, 70]], rules: [self::PACKAGE => SubstituteRule::Ignore]);

        self::assertSame([1 => [2]], $keys->matching([1 => [2]]));
    }

    #[Test]
    public function at_least_takes_the_same_or_more_never_less(): void
    {
        $keys = self::keys([1 => [101, 5, 70], 2 => [105, 5, 70], 3 => [107, 5, 70], 4 => [103, 5, 70]], rules: [self::VALUE => SubstituteRule::AtLeast]);

        self::assertSame([1 => [2, 4]], $keys->matching([1 => [2, 3, 4]]));
    }

    #[Test]
    public function at_most_takes_the_same_or_less(): void
    {
        $keys = self::keys([1 => [101, 5, 70], 2 => [105, 5, 70], 3 => [107, 5, 70]], rules: [self::VALUE => SubstituteRule::AtMost]);

        self::assertSame([1 => [3]], $keys->matching([1 => [2, 3]]));
    }

    #[Test]
    public function nearest_offers_one_deviation_nearest_first_only_where_nothing_matches(): void
    {
        $rules = [self::VALUE => SubstituteRule::Nearest];
        $keys  = self::keys([1 => [101, 5, 70], 2 => [106, 5, 70], 3 => [105, 5, 70], 4 => [107, 6, 70]], rules: $rules);

        self::assertSame([], $keys->matching([1 => [2, 3, 4]]));
        // 120 Ω lies nearer 100 Ω than 220 Ω; 82 Ω differs in the package too — two deviations are no stand-in.
        self::assertSame([1 => [3 => self::VALUE, 2 => self::VALUE]], $keys->near([1 => [2, 3, 4]]));

        $exact = self::keys([1 => [101, 5, 70], 2 => [106, 5, 70], 3 => [102, 5, 70]], rules: $rules);

        self::assertSame([], $exact->near([1 => [2, 3]]), 'a record something matches outright is offered nothing near');
    }

    #[Test]
    public function a_deviation_in_a_field_without_nearest_is_no_stand_in(): void
    {
        $keys = self::keys([1 => [101, 5, 70], 2 => [105, 5, 70]]);

        self::assertSame([], $keys->near([1 => [2]]));
    }

    #[Test]
    public function in_the_box_a_stand_in_may_differ_in_one_choice_after_the_nearest_quantities(): void
    {
        // Stefan 05.12.: the box holds 10 µF «THT allgemein», the bill names «radial RM 2 mm» — found, its deviation shown.
        $keys = self::keys([1 => [101, 5, 70], 2 => [101, 6, 70], 3 => [105, 5, 70], 4 => [106, 6, 70]], rules: [self::VALUE => SubstituteRule::Nearest]);

        self::assertSame([], $keys->near([1 => [2, 4]]), 'without choice a package deviation is no stand-in');
        self::assertSame([1 => [3 => self::VALUE, 2 => self::PACKAGE]], $keys->near([1 => [2, 3, 4]], true), 'nearest quantity first, two deviations never');
    }

    #[Test]
    public function a_choice_deviation_never_loosens_a_quantity(): void
    {
        $keys = self::keys([1 => [101, 5, 70], 2 => [105, 5, 70]]);

        self::assertSame([], $keys->near([1 => [2]], true), 'another value of a quantity with rule «=» is no stand-in');
    }

    #[Test]
    public function a_quantity_known_on_neither_side_is_not_compared(): void
    {
        // D-1718: tolerance «%» without a number at the bill's material, none at the box's — neither says one, so it does not count.
        $keys = self::keys([1 => [108, 5, 70], 2 => [0, 5, 70], 3 => [101, 5, 70]], rules: [self::VALUE => SubstituteRule::AtMost]);

        self::assertSame([1 => [2]], $keys->matching([1 => [2, 3]]), 'a number on one side only still differs');
    }

    #[Test]
    public function a_value_in_another_prefix_is_the_same_value(): void
    {
        $keys = self::keys([1 => [101, 5, 70], 2 => [102, 5, 71], 3 => [103, 5, 70], 4 => [104, 5, 72]]);

        self::assertSame([1 => [2, 4]], $keys->matching([1 => [2, 3, 4]]));
    }

    #[Test]
    public function another_package_is_no_substitute(): void
    {
        $keys = self::keys([1 => [101, 5, 70], 2 => [102, 6, 70]]);

        self::assertSame([], $keys->matching([1 => [2]]));
    }

    #[Test]
    public function a_category_naming_no_key_field_offers_nothing(): void
    {
        $keys = self::keys([1 => [101, 5, 70], 2 => [101, 5, 70]], []);

        self::assertSame([], $keys->matching([1 => [2]]));
    }

    // D-1642, his word 02.12. «1-3 ja»: a position of a bill of materials demands its own rule — and a value — for a key field;
    // the demand goes before the category's rule, and what matches fits the position.

    #[Test]
    public function a_demand_of_the_position_goes_before_the_rule_of_the_category(): void
    {
        $keys = self::keys([1 => [101, 5, 70], 2 => [101, 6, 70]], rules: [self::PACKAGE => SubstituteRule::Equal]);

        self::assertSame([], $keys->matching([1 => [2]]), 'the category wants the same package');
        self::assertSame([1 => [2]], $keys->under([self::PACKAGE => new Demand(SubstituteRule::Ignore)])->matching([1 => [2]]), 'the position says any package');
        self::assertSame([], $keys->matching([1 => [2]]), 'the demand changes no other comparison');
    }

    #[Test]
    public function a_demanded_value_takes_the_place_of_the_guide_materials_value(): void
    {
        // Guide 100 Ω, the position demands at least 110 Ω: 120 Ω and 220 Ω fit, 82 Ω and 100 Ω do not.
        $keys = self::keys([1 => [101, 5, 70], 2 => [105, 5, 70], 3 => [106, 5, 70], 4 => [107, 5, 70], 5 => [104, 5, 70]]);

        self::assertSame([1 => [2, 3]], $keys->under([self::VALUE => new Demand(SubstituteRule::AtLeast, '110')])->matching([1 => [2, 3, 4, 5]]));
        self::assertSame([1 => [2]], $keys->under([self::VALUE => new Demand(SubstituteRule::Equal, '120')])->matching([1 => [2, 3, 4, 5]]));
    }

    #[Test]
    public function a_demand_without_a_value_compares_with_the_guide_material(): void
    {
        $keys = self::keys([1 => [101, 5, 70], 2 => [105, 5, 70], 3 => [107, 5, 70]]);

        self::assertSame([1 => [2]], $keys->under([self::VALUE => new Demand(SubstituteRule::AtLeast)])->matching([1 => [2, 3]]));
    }

    #[Test]
    public function the_chips_of_a_guide_are_its_key_fields_with_their_rule_and_whether_they_are_a_quantity(): void
    {
        // D-1642 step 2: the tree dialog's chips — a quantity cycles = ≥ ≤ ≈ any, anything else = and any.
        $keys = self::keys([1 => [101, 5, 70]], rules: [self::PACKAGE => SubstituteRule::Ignore]);

        self::assertSame([
            ['field' => self::VALUE, 'rule' => SubstituteRule::Equal, 'quantity' => true],
            ['field' => self::PACKAGE, 'rule' => SubstituteRule::Ignore, 'quantity' => false],
        ], $keys->keyFieldsOf(1));
        self::assertSame([], $keys->keyFieldsOf(99), 'a record without key fields has no chips');
    }

    #[Test]
    public function decimals_are_exact(): void
    {
        self::assertSame('100', KeyValues::multiply('0.1', '1000'));
        self::assertSame('0.0047', KeyValues::multiply('4.7', '0.001'));
        self::assertSame('293.15', KeyValues::add('20', '273.15'));
        self::assertSame('-253.15', KeyValues::add('20', '-273.15'));
        self::assertSame('0', KeyValues::add('-1.5', '1.50'));
        self::assertSame('12', KeyValues::normal('012.000'));
    }

    /** D-1770: 8 Bit = 1 Byte through the reference unit of their quantity; another quantity with the same number does not meet. */
    #[Test]
    public function units_of_one_quantity_meet_in_their_reference_unit(): void
    {
        $bit = 920;
        $byte = 921;
        $meter = 930;
        $kibi = 901;
        $parts = self::values([
            201 => ['8', null, $bit],
            202 => ['1', null, $byte],
            203 => ['1', null, $meter],
            204 => ['8192', null, $bit],
            205 => ['1', $kibi, $byte],
        ]);
        $rows = [];

        foreach ([1 => 201, 2 => 202, 3 => 203, 4 => 204, 5 => 205] as $id => $part) {
            $rows[$id] = [new RelationRecord($id, self::VALUE, '', TypedValue::ofRecordReference($part))];
        }

        $keys = new KeyValues(
            array_fill_keys(array_keys($rows), [self::VALUE]),
            $rows,
            $parts,
            [
                $bit   => ['factor' => '0.125', 'offset' => '0', 'quantity' => 77],
                $byte  => ['factor' => '1', 'offset' => '0', 'quantity' => 77],
                $meter => ['factor' => '1', 'offset' => '0', 'quantity' => 78],
                $kibi  => ['factor' => '1024', 'offset' => '0'],
            ],
        );

        self::assertSame([1 => [2], 4 => [5]], $keys->matching([1 => [2, 3], 4 => [5, 3]]));
    }
}
