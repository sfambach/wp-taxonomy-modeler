<?php declare(strict_types=1);

namespace Taxmod\Core\Renderer;

use Taxmod\Core\Addon\SubstituteRule;
use Taxmod\Core\Description\Choosing;
use Taxmod\Core\Description\ShownValue;
use Taxmod\Core\Description\ValueKind;
use Taxmod\Core\Model\SimpleType;

/**
 * The rule of a position's demand (D-1642), chosen among the substitute rules (D-1626) and stored as the rule's own word. The
 * rules are code, so their words are the software's, handed in from the boundary (AR-2) — short, as a chip shows them: «≥», «beliebig».
 *
 * @see docs/NewConcept/90-decision-log.md D-1642
 */
final class SubstituteRuleChoiceRenderer extends RendererNode
{
    public const NAME = 'substitute-rule-choice';

    public function supports(): array
    {
        return [Purpose::Display, Purpose::Edit];
    }

    public function handles(): array
    {
        return [SimpleType::Text];
    }

    public function fits(Renderable $subject): bool
    {
        return true;
    }

    public function render(Renderable $subject, RenderContext $context): RenderResult
    {
        $offered = $context->surroundings->options;
        $now     = (string) ($context->value->text ?? '');
        // An empty rule is «gleich», as D-1540 compares without one.
        $shown   = SubstituteRule::tryFrom($now)?->value ?? SubstituteRule::Equal->value;

        if ($context->purpose === Purpose::Display || ! $context->editable) {
            return RenderResult::described(new ShownValue((string) ($offered[$shown] ?? $shown), ValueKind::Chosen));
        }

        return RenderResult::described(Choosing::offer(
            $context->fieldName,
            array_key_exists($shown, $offered) ? $offered : [$shown => $shown] + $offered,
            $shown,
            false,
            $context->surroundings->formId,
            editable: $context->editable,
        ));
    }
}
