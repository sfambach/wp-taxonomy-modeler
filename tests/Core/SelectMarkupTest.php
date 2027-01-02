<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\WordPress\Draw\SelectMarkup;

/**
 * Das eine Auswahlfeld (D-848) nach der Regel aus D-380: «select fields always greyed out when there is no entry or only one entry —
 * empty-if-available counts as an entry».
 */
final class SelectMarkupTest extends TestCase
{
    #[Test]
    public function without_an_entry_it_is_disabled_and_greyed_and_so_is_its_plus(): void
    {
        $markup = SelectMarkup::of('wahl', []);

        self::assertStringContainsString(' disabled', $markup);
        self::assertStringContainsString(SelectMarkup::GREYED, $markup);
        self::assertStringContainsString(' disabled', SelectMarkup::addButton([], 'Feld'));
    }

    #[Test]
    public function one_entry_beside_nothing_is_a_real_choice(): void
    {
        $markup = SelectMarkup::of('wahl', [7 => 'Bauform']);

        self::assertStringNotContainsString(' disabled', $markup);
        self::assertStringNotContainsString(' disabled', SelectMarkup::addButton([7 => 'Bauform'], 'Feld'));
    }

    #[Test]
    public function one_entry_where_nothing_is_no_answer_is_chosen_and_greyed(): void
    {
        $markup = SelectMarkup::of('art', ['composition' => 'composition'], null, false);

        self::assertStringContainsString(' disabled', $markup);
        self::assertStringContainsString('value="composition" selected', $markup);
    }

    #[Test]
    public function every_select_carries_its_name_form_and_classes_in_one_shape(): void
    {
        $markup = SelectMarkup::of('a[b]', ['x' => 'X', 'y' => 'Y'], 'y', false, 'f1', ['class' => 'eigen', 'data-taxmod-name' => 'a[b]']);

        self::assertStringStartsWith('<select name="a[b]" form="f1" class="taxmod-choice eigen" data-taxmod-name="a[b]">', $markup);
        self::assertStringContainsString('value="y" selected', $markup);
    }

    #[Test]
    public function options_stand_alphabetically_unless_switched_off(): void
    {
        $einheiten = [3 => 'Volt', 1 => 'Ampere', 7 => 'Ohm', 9 => 'µm', 4 => '10 Stück', 5 => '2 Stück', 6 => 'ohm2'];

        $order = array_values(SelectMarkup::ordered($einheiten));
        self::assertSame('2 Stück', $order[0]);
        self::assertSame('10 Stück', $order[1]);
        self::assertSame(['Ampere', 'Ohm', 'ohm2', 'Volt'], array_values(array_filter($order, static fn (string $w): bool => in_array($w, ['Ampere', 'Ohm', 'ohm2', 'Volt'], true))));
        self::assertLessThan(strpos(SelectMarkup::of('u', $einheiten), 'Volt'), strpos(SelectMarkup::of('u', $einheiten), 'Ampere'));

        SelectMarkup::sortAlphabetically(false);
        try {
            self::assertSame($einheiten, SelectMarkup::ordered($einheiten));
        } finally {
            SelectMarkup::sortAlphabetically(true);
        }
    }

    #[Test]
    public function a_choice_the_form_demands_keeps_its_empty_entry_and_is_required(): void
    {
        $markup = SelectMarkup::select(\Taxmod\Core\Description\Choosing::offer('kind', [3 => 'Sale', 4 => 'Waste'], required: true));

        self::assertStringContainsString(' required', $markup);
        self::assertStringContainsString('<option value="" selected>', $markup);
        self::assertStringNotContainsString('value="3" selected', $markup);
        self::assertStringNotContainsString(' required', SelectMarkup::select(\Taxmod\Core\Description\Choosing::offer('kind', [3 => 'Sale', 4 => 'Waste'])));
    }

    #[Test]
    public function a_locked_choice_is_never_required(): void
    {
        $markup = SelectMarkup::select(\Taxmod\Core\Description\Choosing::offer('kind', [], required: true));

        self::assertStringContainsString(' disabled', $markup);
        self::assertStringNotContainsString(' required', $markup);
    }
}
