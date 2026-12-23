<?php declare(strict_types=1);

namespace Taxmod\Core\Import;

/**
 * What a source says about an order; the kinds the mail import knew, shared by every source (D-953).
 *
 * @see docs/pakete/import/konzept.md §3.2
 */
enum ProposalKind: string
{
    case Ordered = 'ordered';
    case Shipped = 'shipped';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';
    case Refunded = 'refunded';
    case Invoice = 'invoice';
    case Sold = 'sold';
    /**
     * A payment of an order another source brings (PayPal for JLC): the amount really paid, in the payment's currency. It never
     * starts an order; it only sets the frozen rate of the order it belongs to (D-1717, number from the gate).
     */
    case Paid = 'paid';
    /**
     * A later payment for an order the shop already has (JLC asked something and charged again): a payment of a shop with its own
     * module that no order of its days matches. The inbox turns such a «paid» into this once it waited a day; taking it adds the
     * amount on top of the order's fees and total. Never taken by itself. Stefan, 2026-12-23: «kommt on top auf den preis».
     */
    case Surcharge = 'surcharge';
    /** About an order, but nothing to write — customer service, an invoice without order number. Discard only. */
    case Other = 'other';
    /** A shop message without an order in it — advertising, newsletter. */
    case NoReceipt = 'no_receipt';
}
