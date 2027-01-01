<?php declare(strict_types=1);

/**
 * The rules of the design guard that the whole Taxmod code already keeps, as a failing check (D-1186, PR-9): a page
 * that asks with `window.confirm` instead of the shared dialog turns this red. A rule joins the list once its last
 * finding is fixed (docs/audit-gestaltung-2026-11-06.md).
 *
 *     php scripts/dev/design-guard-check.php   (this repository and every wp_tax_* beside it)
 */

const CLEAN_RULES = ['G1', 'G2', 'G4', 'G5', 'G6', 'G7', 'G9', 'G14', 'G15', 'G16', 'G18', 'G19', 'G20', 'G21', 'G22', 'G23', 'G24', 'G26', 'G27', 'G28', 'G29', 'G30', 'G32', 'G33', 'G34'];

passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/design-guard.php') . ' --fail --only=' . implode(',', CLEAN_RULES), $code);

exit($code);
