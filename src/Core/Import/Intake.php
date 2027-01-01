<?php declare(strict_types=1);

namespace Taxmod\Core\Import;

/**
 * Decides, for one incoming proposal, whether it becomes something to review — by platform and order number against
 * the model (duplicates, D-953) and by the duty table (S4).
 *
 * ```mermaid
 * flowchart LR
 *   P["proposal"] --> E{"order in model?"}
 *   E -->|yes| S{"new tracking / delivery, or other order fields?"}
 *   S -->|yes, may bring status / is the truth| U["Update"]
 *   S -->|no| N["Nothing"]
 *   E -->|no| O{"items, may bring orders?"}
 *   O -->|yes| W["NewOrder"]
 *   O -->|no| N
 * ```
 *
 * @see docs/pakete/import/konzept.md §3.4
 */
final class Intake
{
    /** Kinds that can bring an order the model does not have yet, as the mail import read them. */
    private const ORDER_KINDS = [ProposalKind::Ordered, ProposalKind::Shipped, ProposalKind::Delivered, ProposalKind::Invoice, ProposalKind::Other, ProposalKind::Sold];

    /** @param list<string> $activeSources */
    public function __construct(private readonly DutyTable $duties, private readonly array $activeSources)
    {
    }

    /** Whether the inbox keeps a proposal of this source at all — it may bring orders or status for the platform. */
    public function accepts(string $source, OrderProposal $proposal): bool
    {
        return $this->duties->allows($source, $proposal->platform, DutyRole::Orders, $this->activeSources)
            || $this->duties->allows($source, $proposal->platform, DutyRole::Status, $this->activeSources);
    }

    public function decide(string $source, OrderProposal $proposal, ?ExistingOrder $existing): IntakeVerdict
    {
        // ⚠️ *A payment only sets the rate of the order it belongs to, never starts one and never touches its other fields (D-1717):
        // the order's own source stays the truth (D-964). Any source the platform hears may bring it.*
        if ($proposal->kind === ProposalKind::Paid) {
            return $existing !== null && $this->accepts($source, $proposal) && self::foreignTotal($existing, $proposal->currency)
                ? IntakeVerdict::Update
                : IntakeVerdict::Nothing;
        }

        // A later payment adds to the order it names; it, too, never starts one.
        if ($proposal->kind === ProposalKind::Surcharge) {
            return $existing !== null && $this->accepts($source, $proposal) ? IntakeVerdict::Update : IntakeVerdict::Nothing;
        }

        if ($existing !== null) {
            $status = $this->bringsNews($proposal, $existing);
            // ⚠️ *D-964: the order fields come from the source that is responsible for new orders of the platform — the
            // truth (D-950) — and from nobody else.*
            // ⚠️ *«Other» is about an order but has nothing to write (customer service, a summary of several orders): its date is the
            // mail's and its sum not the order's. Counted as order fields, an AliExpress summary mail of four orders asked for a take
            // that could only write wrong values (2027-01-01).*
            $fields = $proposal->kind !== ProposalKind::Other
                && (OrderComparison::between($proposal, $existing) !== [] || OrderComparison::lineFills($proposal, $existing) !== []);

            if (! $status && ! $fields) {
                return IntakeVerdict::Nothing;
            }

            $statusSource = $this->duties->allows($source, $proposal->platform, DutyRole::Status, $this->activeSources);
            $mayStatus = $status && $statusSource;
            $mayFields = $fields && $this->duties->allows($source, $proposal->platform, DutyRole::Orders, $this->activeSources);

            if ($mayStatus || $mayFields) {
                return IntakeVerdict::Update;
            }

            // ⚠️ *Order fields a status source may not write are not news to it — «another module is responsible» would
            // send him looking for one (2026-10-23, eBay 14-15322-23878).*
            return ! $status && $statusSource ? IntakeVerdict::Nothing : IntakeVerdict::NotResponsible;
        }

        // ⚠️ *A parcel mail without an order number only follows an order; it never starts one (D-1017).*
        if ($proposal->lines === [] || ! in_array($proposal->kind, self::ORDER_KINDS, true)
            || ($proposal->numberMissing && in_array($proposal->kind, [ProposalKind::Shipped, ProposalKind::Delivered], true))) {
            return IntakeVerdict::Nothing;
        }

        return $this->duties->allows($source, $proposal->platform, DutyRole::Orders, $this->activeSources)
            ? IntakeVerdict::NewOrder
            : IntakeVerdict::NotResponsible;
    }

    /** Whether the order's total is in another currency than the payment — only then has the payment a rate to set. */
    private static function foreignTotal(ExistingOrder $existing, string $currency): bool
    {
        return preg_match('/\s([A-Za-z]{3})$/', trim($existing->values['total'] ?? ''), $match) === 1
            && strtoupper($match[1]) !== strtoupper($currency);
    }

    private function bringsNews(OrderProposal $proposal, ExistingOrder $existing): bool
    {
        if (array_diff($proposal->trackingNumbers, $existing->trackingNumbers) !== []) {
            return true;
        }

        // An invoice the order does not have yet is news (D-1024).
        if ($proposal->invoice !== null && ! in_array($proposal->invoice->number, $existing->invoiceNumbers, true)) {
            return true;
        }

        // ⚠️ *A «shipped» mail without a tracking number (Amazon «Versendet») is news while the order has no shipping date — an
        // empty field, or none at all (purchase orders: their status lives in the stock module, which hears the event, D-1038). Before,
        // it counted as nothing new, so neither the date nor the event came (Gesamtkonzept E1, D-1326). A mail whose tracking number is
        // known already brought its event the first time.*
        if ($proposal->kind === ProposalKind::Shipped && $proposal->trackingNumbers === [] && ($existing->shippedAt === null || $existing->shippedAt === '')) {
            return true;
        }

        return $proposal->kind === ProposalKind::Delivered && ($existing->receivedAt === null || $existing->receivedAt === '');
    }
}
