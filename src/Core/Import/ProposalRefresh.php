<?php declare(strict_types=1);

namespace Taxmod\Core\Import;

/**
 * Whether a source's new reading of a mail may replace the open inbox row that holds its first reading: only when it
 * fills what the first reading left out — items or the total — and still says the same kind of thing about the same
 * order. A row whose kind was changed after filing (a payment rewritten to a later payment) or that already has items
 * and a total keeps what it has; so does every handled row (taken or discarded go through D-986 instead).
 *
 * Anlass 2026-12-21/24: mails read before a reader learnt a new layout (AliExpress confirmation without items, PayPal
 * receipt as a table) kept their empty proposal for good — the fetch saw the same Message-ID and skipped it, so the order
 * was never started and every later mail of it waited.
 */
final class ProposalRefresh
{
    public static function fills(OrderProposal $stored, OrderProposal $fresh): bool
    {
        if ($stored->kind !== $fresh->kind || trim($stored->platform) !== trim($fresh->platform)
            || trim($stored->orderNumber) !== trim($fresh->orderNumber)) {
            return false;
        }

        $items = $stored->lines === [] && $fresh->lines !== [];
        $total = ($stored->total === null || $stored->total === '') && $fresh->total !== null && $fresh->total !== '';

        return $items || $total;
    }
}
