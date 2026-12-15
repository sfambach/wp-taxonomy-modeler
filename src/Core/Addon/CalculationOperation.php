<?php declare(strict_types=1);

namespace Taxmod\Core\Addon;

/**
 * Was ein Rechenschritt mit dem bisherigen Ergebnis und seinem Feld tut ([D-1022](../../../docs/NewConcept/90-decision-log.md)).
 *
 * *Die vier Grundrechenarten aus [D-130](../../../docs/NewConcept/90-decision-log.md) (`+ − × ÷`), dazu `× 2^` (D-1767), sonst nichts.*
 */
enum CalculationOperation: string
{
    case Plus = 'plus';
    case Minus = 'minus';
    case Times = 'times';
    case DividedBy = 'divided_by';

    /**
     * D-1767: «× 2^field» — the size of a memory chip from its address lines and data width (2^Adressleitungen × Datenbreite). The
     * field must hold a whole number from 0 to 62; it scales like `×`, its unit is not the result's.
     */
    case TimesTwoToThe = 'times_two_to_the';

    /** D-1393: the field only where nothing has given a value yet — «empty = the material's» (D-1335). */
    case Otherwise = 'otherwise';

    /** A factor scales the result and never brings its unit — `×`, `÷` and `× 2^` (D-1669, D-1767). */
    public function isFactor(): bool
    {
        return $this === self::Times || $this === self::DividedBy || $this === self::TimesTwoToThe;
    }
}
