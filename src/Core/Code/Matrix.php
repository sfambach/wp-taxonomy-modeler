<?php declare(strict_types=1);

namespace Taxmod\Core\Code;

/**
 * A two-dimensional code as a grid of dark and light modules, row 0 at the top.
 *
 * @see docs/NewConcept/90-decision-log.md D-1032
 */
interface Matrix
{
    public function width(): int;

    public function height(): int;

    public function isDark(int $x, int $y): bool;

    /** The light margin the standard asks for, in modules, on every side. */
    public function quietModules(): int;
}
