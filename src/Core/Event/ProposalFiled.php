<?php declare(strict_types=1);

namespace Taxmod\Core\Event;

/**
 * A source filed a new proposal in the inbox (D-1742, Stefan 2026-12-09 «Ereignis-Meldungen mit Handy-Push»): a new sale, a
 * parcel delivered, an order. The inbox only reports it, once the row is written; what follows — a push to the phone — belongs
 * to the module that listens (wp_tax_notify). Nothing is decided here and nothing waits for a listener.
 *
 * @see docs/pakete/ereignisse/konzept.md
 */
final class ProposalFiled
{
    use EventId;

    public function __construct(
        /** The inbox row. */
        public readonly int $inboxId,
        /** The source's key, e.g. `ebay`, `mail`. */
        public readonly string $source,
        /** {@see \Taxmod\Core\Import\ProposalKind} value: `sold`, `delivered`, `ordered` … */
        public readonly string $kind,
        public readonly string $platform,
        public readonly string $orderNumber,
        public readonly ?string $counterparty = null,
        public readonly ?string $total = null,
        public readonly string $currency = 'EUR',
    ) {
    }
}
