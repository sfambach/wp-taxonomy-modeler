<?php declare(strict_types=1);

namespace Taxmod\Core\Model\NodeClass;

/**
 * **Größe** — what a group of units measures: Länge, Masse, Datenmenge, Temperatur ([D-1770](../../../../docs/NewConcept/90-decision-log.md)).
 *
 * ⚠️ *Restores [D-274](../../../../docs/NewConcept/90-decision-log.md): «a unit carries its factor to the reference unit of its
 * parent» — the parent is the quantity, not a folder «with/without prefix». Stefan 15.12.: «8 Bit oder 1 Byte. Das muss vergleichbar
 * sein».*
 *
 * Its one setting names the reference unit, one of its own units. Every other unit of the quantity carries `factor` (+ `offset`)
 * towards it: reference value = value × factor + offset, a prefix first. Only units of one quantity compare; a quantity without a
 * reference unit (counts such as Stück, polig; currencies) compares the same unit only.
 *
 * @see docs/NewConcept/90-decision-log.md D-1770
 */
final class Quantity implements NodeClass
{
    use NodeAttributes;

    /** The unit every other unit of this quantity converts to; empty: none (only the same unit compares). */
    #[Attribut(refersTo: Unit::class, from: Anchor::Units)]
    public ?int $bezugseinheit = null;

    public const BEZUGSEINHEIT = 'bezugseinheit';

    public static function allowedChildClasses(): array
    {
        return [Unit::class];
    }

    public static function defaultChildClass(): string
    {
        return Unit::class;
    }

    public static function classIcon(): string
    {
        return 'image-filter';
    }

    public static function classKey(): string
    {
        return 'quantity';
    }

    public static function allowedMultiplicities(): array
    {
        return [];
    }
}
