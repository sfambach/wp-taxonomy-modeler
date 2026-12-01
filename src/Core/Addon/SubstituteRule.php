<?php declare(strict_types=1);

namespace Taxmod\Core\Addon;

/**
 * How a stand-in may differ in one key value of its category (D-1619 F2): the same value, at least or at most it, the nearest
 * one, or any. Without a rule a key value must be the same, as D-1540 compares.
 *
 * @see docs/NewConcept/90-decision-log.md D-1540
 */
enum SubstituteRule: string
{
    case Equal = 'equal';
    case AtLeast = 'at_least';
    case AtMost = 'at_most';
    case Nearest = 'nearest';
    case Ignore = 'ignore';
}
