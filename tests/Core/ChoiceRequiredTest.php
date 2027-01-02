<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Model\Node;
use Taxmod\Core\Model\TypedValue;
use Taxmod\Core\Renderer\ChoiceRenderer;
use Taxmod\Core\Renderer\Purpose;
use Taxmod\Core\Renderer\RenderContext;
use Taxmod\Core\Renderer\Surroundings;
use Taxmod\WordPress\Draw\Markup;

/** A module's form may demand an answer at a choice the model lets stay empty (ModelDoor::controls `$required`). */
final class ChoiceRequiredTest extends TestCase
{
    private function drawn(bool $required): string
    {
        return Markup::of((new ChoiceRenderer())->render(
            Node::create(1, 'Kind', null),
            new RenderContext(
                purpose: Purpose::Edit,
                value: TypedValue::nothing(),
                fieldName: 'stock[7]',
                surroundings: new Surroundings(options: [3 => 'Sale', 4 => 'Waste'], mayBeNothing: true, required: $required),
            )
        ));
    }

    #[Test]
    public function the_demand_reaches_the_select_and_nothing_is_chosen_in_advance(): void
    {
        $markup = $this->drawn(true);

        self::assertMatchesRegularExpression('/<select[^>]*\brequired\b/', $markup);
        self::assertStringContainsString('<option value="" selected>', $markup);
    }

    #[Test]
    public function without_the_demand_the_select_stays_as_it_was(): void
    {
        self::assertDoesNotMatchRegularExpression('/<select[^>]*\brequired\b/', $this->drawn(false));
    }
}
