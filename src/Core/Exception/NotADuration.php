<?php declare(strict_types=1);

namespace Taxmod\Core\Exception;

/**
 * A typed time the duration field does not understand, or a unit its field does not allow — refused, never read as 0 (D-1612).
 *
 * @see docs/NewConcept/90-decision-log.md D-1612
 */
final class NotADuration extends DomainError
{
    public static function typed(string $typed): self
    {
        return new self(sprintf('«%s» is not a time this field understands.', $typed));
    }
}
