<?php declare(strict_types=1);

namespace Taxmod\Core\Service;

use Taxmod\Core\Addon\SubstituteRule;

/**
 * What one position of a bill of materials demands of one key value (D-1642): a rule and, optionally, a value in the field's
 * base unit instead of the guide material's own — «Höhe beliebig», «≥ 16 V».
 *
 * ⚠️ *INFERRED (beim Bau): the value is a decimal in the base unit of the quantity (16 V = «16», 100 µF = «0.0001»); without one
 * the guide material's value counts.*
 *
 * @see docs/NewConcept/90-decision-log.md D-1642
 */
final class Demand
{
    public function __construct(
        public readonly SubstituteRule $rule,
        public readonly ?string $value = null,
    ) {
    }
}
