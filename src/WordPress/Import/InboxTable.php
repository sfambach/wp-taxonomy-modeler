<?php declare(strict_types=1);

namespace Taxmod\WordPress\Import;

use Taxmod\Core\Import\InboxGrouping;
use Taxmod\Core\Import\IncomingProposal;
use Taxmod\Core\Import\InboxStatus;
use Taxmod\Core\Import\OrderProposal;

/**
 * Reads and writes the inbox rows. Every query is prepared (CD-6).
 *
 * @see docs/pakete/import/konzept.md §3.3
 */
final class InboxTable
{
    /** True when this source already handed in this external id — a second run brings it again. */
    public function has(string $source, string $externalId): bool
    {
        global $wpdb;

        return $externalId !== '' && (bool) $wpdb->get_var($wpdb->prepare(
            'SELECT 1 FROM ' . InboxSchema::table() . ' WHERE source = %s AND external_id = %s LIMIT 1',
            $source,
            mb_substr($externalId, 0, 191)
        ));
    }

    /** The handled row (taken or discarded) of an external id, if any — what a later fetch may open again (D-986). */
    public function closedId(string $source, string $externalId): ?int
    {
        global $wpdb;

        $id = $externalId === '' ? null : $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM ' . InboxSchema::table() . ' WHERE source = %s AND external_id = %s AND status <> %s ORDER BY id DESC LIMIT 1',
            $source,
            mb_substr($externalId, 0, 191),
            InboxStatus::Open->value
        ));

        return $id === null ? null : (int) $id;
    }

    /**
     * The open row of an external id with its proposal, if any — what a new reading of the same mail may fill.
     *
     * @return array{id: int, proposal: OrderProposal}|null
     */
    public function openRow(string $source, string $externalId): ?array
    {
        global $wpdb;

        $row = $externalId === '' ? null : $wpdb->get_row($wpdb->prepare(
            'SELECT id, proposal FROM ' . InboxSchema::table() . ' WHERE source = %s AND external_id = %s AND status = %s ORDER BY id DESC LIMIT 1',
            $source,
            mb_substr($externalId, 0, 191),
            InboxStatus::Open->value
        ), ARRAY_A);

        return is_array($row) ? ['id' => (int) $row['id'], 'proposal' => OrderProposal::fromArray((array) json_decode((string) $row['proposal'], true))] : null;
    }

    /**
     * Whether an order of this shop still waits unread in the inbox from the weeks before a later payment — then the payment
     * may be that order's, and it is not taken by itself (Prüftor 2026-12-26).
     */
    public function hasOpenOrderOf(string $platform, string $since, string $until): bool
    {
        global $wpdb;

        return (bool) $wpdb->get_var($wpdb->prepare(
            'SELECT 1 FROM ' . InboxSchema::table() . ' WHERE status = %s AND kind = %s AND LOWER(platform) = LOWER(%s) AND COALESCE(received_at, created_at) BETWEEN %s AND %s LIMIT 1',
            InboxStatus::Open->value,
            \Taxmod\Core\Import\ProposalKind::Ordered->value,
            trim($platform),
            $since,
            $until
        ));
    }

    /** @return array<string, mixed>|null a row taken or discarded, or null while it is open or gone */
    public function handledRow(int $id): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . InboxSchema::table() . ' WHERE id = %d AND status <> %s', $id, InboxStatus::Open->value), ARRAY_A);

        return is_array($row) ? $row : null;
    }

    /** The proposal key that marks a row he opened again by hand: the run leaves it for his click. */
    public const BY_HAND = 'reopened_by_hand';

    /**
     * Opens a handled row again as it was (the way back, D-1611), marked {@see self::BY_HAND} so the next run neither takes nor
     * discards it again (Prüftor 2026-12-26).
     */
    public function reopenAsIs(int $id): void
    {
        global $wpdb;

        $proposal = (array) json_decode((string) $wpdb->get_var($wpdb->prepare('SELECT proposal FROM ' . InboxSchema::table() . ' WHERE id = %d', $id)), true);
        $proposal[self::BY_HAND] = true;
        $wpdb->update(InboxSchema::table(), ['status' => InboxStatus::Open->value, 'written' => null, 'handled_at' => null, 'proposal' => (string) wp_json_encode($proposal)], ['id' => $id]);
    }

    /** @param list<array<string, mixed>> $rows whether he opened any of these rows again by hand */
    public static function byHand(array $rows): bool
    {
        foreach ($rows as $row) {
            if (! empty(((array) json_decode((string) ($row['proposal'] ?? ''), true))[self::BY_HAND])) {
                return true;
            }
        }

        return false;
    }

    /** Opens a handled row again with what the source says now. */
    public function reopen(int $id, IncomingProposal $incoming): void
    {
        global $wpdb;

        $wpdb->update(InboxSchema::table(), [
            'status'     => InboxStatus::Open->value,
            'proposal'   => (string) wp_json_encode($incoming->proposal->toArray()),
            'evidence'   => $incoming->evidence === [] ? null : wp_json_encode($incoming->evidence),
            'written'    => null,
            'handled_at' => null,
        ], ['id' => $id]);
    }

    /** The same message under another id — a forwarded copy: same platform, order number, kind and moment received. */
    public function hasSame(OrderProposal $proposal, string $receivedAt): bool
    {
        global $wpdb;

        return trim($proposal->orderNumber) !== '' && (bool) $wpdb->get_var($wpdb->prepare(
            'SELECT 1 FROM ' . InboxSchema::table() . ' WHERE platform = %s AND order_number = %s AND kind = %s AND received_at = %s LIMIT 1',
            mb_substr($proposal->platform, 0, 64),
            mb_substr($proposal->orderNumber, 0, 64),
            $proposal->kind->value,
            $receivedAt
        ));
    }

    /** Forgets every open proposal of a source; returns how many went. */
    public function forgetOpen(string $source): int
    {
        global $wpdb;

        return (int) $wpdb->query($wpdb->prepare(
            'DELETE FROM ' . InboxSchema::table() . ' WHERE source = %s AND status = %s',
            $source,
            InboxStatus::Open->value
        ));
    }

    public function add(string $source, IncomingProposal $incoming, ?string $receivedAt = null): int
    {
        global $wpdb;
        $proposal = $incoming->proposal;

        $wpdb->insert(InboxSchema::table(), [
            'source'       => $source,
            'external_id'  => mb_substr((string) $proposal->externalId, 0, 191),
            'platform'     => mb_substr($proposal->platform, 0, 64),
            'order_number' => mb_substr($proposal->orderNumber, 0, 64),
            'kind'         => $proposal->kind->value,
            'status'       => InboxStatus::Open->value,
            'proposal'     => (string) wp_json_encode($proposal->toArray()),
            'evidence'     => $incoming->evidence === [] ? null : wp_json_encode($incoming->evidence),
            'received_at'  => $receivedAt,
            'created_at'   => current_time('mysql'),
        ]);

        return (int) $wpdb->insert_id;
    }

    public function replaceProposal(int $id, OrderProposal $proposal): void
    {
        global $wpdb;

        $wpdb->update(InboxSchema::table(), ['proposal' => (string) wp_json_encode($proposal->toArray())], ['id' => $id]);
    }

    /** The row now says something else about the order (a payment found to be a later one): kind, number and proposal anew. */
    public function rewrite(int $id, OrderProposal $proposal): void
    {
        global $wpdb;

        $wpdb->update(InboxSchema::table(), [
            'kind'         => $proposal->kind->value,
            'order_number' => $proposal->orderNumber,
            'proposal'     => (string) wp_json_encode($proposal->toArray()),
        ], ['id' => $id]);
    }

    /**
     * What waits for him in the inbox about an order he has (Stefan 2026-12-23, «auf der Startseite highlighten»): a shop's
     * question (kind «other» with an order number, F32) and a later payment (kind «surcharge»), oldest first.
     *
     * @return list<array{id: int, kind: string, platform: string, number: string, received: string, total: string, currency: string}>
     */
    public function openAttention(): array
    {
        global $wpdb;
        $out = [];

        foreach ($wpdb->get_results($wpdb->prepare(
            'SELECT id, kind, platform, order_number, received_at, proposal FROM ' . InboxSchema::table()
                . " WHERE status = %s AND ((kind = %s AND order_number <> '') OR kind = %s) ORDER BY id ASC",
            InboxStatus::Open->value,
            \Taxmod\Core\Import\ProposalKind::Other->value,
            \Taxmod\Core\Import\ProposalKind::Surcharge->value
        ), ARRAY_A) ?: [] as $row) {
            $proposal = (array) json_decode((string) $row['proposal'], true);
            $out[] = ['id' => (int) $row['id'], 'kind' => (string) $row['kind'], 'platform' => (string) $row['platform'], 'number' => (string) $row['order_number'],
                'received' => substr((string) ($row['received_at'] ?? ''), 0, 10), 'total' => (string) ($proposal['total'] ?? ''), 'currency' => (string) ($proposal['currency'] ?? '')];
        }

        return $out;
    }

    /**
     * The later payments taken onto an order (2.0 item 50a): rows of kind «surcharge» he took, with the day paid, the amount and
     * the payment's own code (PayPal's transaction code). Display only; the amount itself already sits in the order's fees.
     *
     * @return list<array{day: string, total: string, currency: string, code: string, reopen: string}>
     */
    public function laterPayments(string $orderNumber): array
    {
        global $wpdb;

        if (trim($orderNumber) === '') {
            return [];
        }

        $out = [];

        foreach ($wpdb->get_results($wpdb->prepare(
            'SELECT id, external_id, received_at, proposal FROM ' . InboxSchema::table() . ' WHERE status = %s AND kind = %s AND order_number = %s ORDER BY id ASC',
            InboxStatus::Imported->value,
            \Taxmod\Core\Import\ProposalKind::Surcharge->value,
            trim($orderNumber)
        ), ARRAY_A) ?: [] as $row) {
            $proposal = (array) json_decode((string) $row['proposal'], true);
            $day = (string) ($proposal['order_date'] ?? '');
            $out[] = [
                'day'      => substr($day !== '' ? $day : (string) ($row['received_at'] ?? ''), 0, 10),
                'total'    => (string) ($proposal['total'] ?? ''),
                'currency' => (string) ($proposal['currency'] ?? ''),
                'code'     => (string) ($proposal['external_id'] ?? $row['external_id'] ?? ''),
                'reopen'   => InboxScreen::reopenUrl((int) $row['id']),
            ];
        }

        return $out;
    }

    /**
     * Stefan 30.12.2026 (the mailbox's column «Gehört zu»): the rows a source filed with one of these values under an evidence key —
     * the mail source's Message-IDs — each with its order and how far it got. Read only.
     *
     * @param list<string> $values
     * @return array<string, list<array{platform: string, number: string, status: string}>> value → its rows, in the order filed
     */
    public function byEvidence(string $source, string $key, array $values): array
    {
        global $wpdb;

        $values = array_values(array_unique(array_filter(array_map('strval', $values))));

        if ($values === []) {
            return [];
        }

        $likes = implode(' OR ', array_fill(0, count($values), 'evidence LIKE %s'));
        $args  = array_map(static fn (string $value): string => '%' . $wpdb->esc_like(trim((string) wp_json_encode($value), '"')) . '%', $values);
        $found = [];

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only placeholders are joined in; every value is prepared.
        foreach ($wpdb->get_results($wpdb->prepare('SELECT platform, order_number, status, evidence FROM ' . InboxSchema::table() . " WHERE source = %s AND ({$likes}) ORDER BY id ASC", $source, ...$args), ARRAY_A) ?: [] as $row) {
            $value = (string) (((array) json_decode((string) ($row['evidence'] ?? ''), true))[$key] ?? '');

            if (in_array($value, $values, true)) {
                $found[$value][] = ['platform' => (string) $row['platform'], 'number' => (string) $row['order_number'], 'status' => (string) $row['status']];
            }
        }

        return $found;
    }

    /**
     * Open rows grouped by order (InboxGrouping), so the review page shows one order once.
     *
     * @return list<non-empty-list<array<string, mixed>>> `mixed` because these are database rows
     */
    public function openGroups(): array
    {
        global $wpdb;
        $rows = [];

        foreach ($wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . InboxSchema::table() . ' WHERE status = %s ORDER BY id ASC',
            InboxStatus::Open->value
        ), ARRAY_A) ?: [] as $row) {
            $rows[(int) $row['id']] = $row;
        }

        $proposals = array_map(static fn (array $row): OrderProposal => OrderProposal::fromArray((array) json_decode((string) $row['proposal'], true)), $rows);
        $days = array_map(static fn (array $row): ?string => $row['received_at'] === null ? null : substr((string) $row['received_at'], 0, 10), $rows);

        return array_map(
            static fn (array $ids): array => array_map(static fn (int $id): array => $rows[$id], $ids),
            InboxGrouping::group($proposals, $days)
        );
    }

    /**
     * @param list<int> $ids
     * @return list<array<string, mixed>> the open rows among $ids
     */
    public function openRows(array $ids): array
    {
        global $wpdb;

        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '%d'));

        return $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . InboxSchema::table() . " WHERE status = %s AND id IN ($placeholders) ORDER BY id ASC",
            InboxStatus::Open->value,
            ...$ids
        ), ARRAY_A) ?: [];
    }

    /**
     * F32, Stefan 17.12. «Rückfrage von Mouser … mit Ausrufezeichen bei der Bestellung»: the open mails of these orders that
     * write nothing — a shop's customer service asking (kind «other») — so a module can mark the order until he discards them.
     * Stefan 2026-12-26 «die ist ja gar nicht versendet worden, weil da 'ne Nachzahlung nötig war … deswegen sollte das da auch
     * auftauchen»: an open later payment (kind «surcharge») marks its order the same way until he takes it.
     *
     * @param list<string> $numbers order numbers; none: every open question (they are few — a page asks once, not per order)
     * @return array<string, list<array{id: int, platform: string, received: string, kind: string}>> order number → the open questions
     */
    public function openQuestions(array $numbers = []): array
    {
        global $wpdb;
        $numbers = array_values(array_unique(array_filter(array_map(static fn (mixed $n): string => trim((string) $n), $numbers), static fn (string $n): bool => $n !== '')));
        $among   = $numbers === [] ? " AND order_number <> ''" : ' AND order_number IN (' . implode(',', array_fill(0, count($numbers), '%s')) . ')';
        $out     = [];

        foreach ($wpdb->get_results($wpdb->prepare(
            'SELECT id, kind, platform, order_number, received_at FROM ' . InboxSchema::table() . ' WHERE status = %s AND kind IN (%s, %s)' . $among . ' ORDER BY id ASC',
            InboxStatus::Open->value,
            \Taxmod\Core\Import\ProposalKind::Other->value,
            \Taxmod\Core\Import\ProposalKind::Surcharge->value,
            ...$numbers
        ), ARRAY_A) ?: [] as $row) {
            $out[(string) $row['order_number']][] = ['id' => (int) $row['id'], 'platform' => (string) $row['platform'], 'received' => substr((string) ($row['received_at'] ?? ''), 0, 10), 'kind' => (string) $row['kind']];
        }

        return $out;
    }

    /**
     * Every question a shop sent about this order (kind «other»), open, discarded or filed, newest last — so a request for money
     * stays visible at the order even after its mail moved on (Stefan 2026-12-26 «dass der Request dafür irgendwo erscheint … die
     * gar nicht erkannt wurden, weil die gleich verschoben wurden»).
     *
     * @return list<array{day: string, total: string, currency: string, status: string, reopen: string}>
     */
    public function questionsOf(string $orderNumber): array
    {
        global $wpdb;

        if (trim($orderNumber) === '') {
            return [];
        }

        $out = [];

        foreach ($wpdb->get_results($wpdb->prepare(
            'SELECT id, status, received_at, created_at, proposal FROM ' . InboxSchema::table() . ' WHERE kind = %s AND order_number = %s ORDER BY id ASC',
            \Taxmod\Core\Import\ProposalKind::Other->value,
            trim($orderNumber)
        ), ARRAY_A) ?: [] as $row) {
            $proposal = (array) json_decode((string) $row['proposal'], true);
            $out[] = [
                'day'      => substr((string) (($row['received_at'] ?? '') !== '' && $row['received_at'] !== null ? $row['received_at'] : $row['created_at']), 0, 10),
                'total'    => (string) ($proposal['total'] ?? ''),
                'currency' => (string) ($proposal['currency'] ?? ''),
                'status'   => (string) $row['status'],
                'reopen'   => (string) $row['status'] === InboxStatus::Open->value ? '' : InboxScreen::reopenUrl((int) $row['id']),
            ];
        }

        return $out;
    }

    /**
     * Whether the order moved on after $after — shipped, delivered, cancelled or refunded, taken in the inbox: the question before it
     * is out of date (Stefan 2026-12-26). An order merely confirmed again keeps its question, which may still ask for money.
     */
    public function newerStepTaken(string $orderNumber, string $after): bool
    {
        global $wpdb;

        if (trim($orderNumber) === '' || $after === '') {
            return false;
        }

        return (bool) $wpdb->get_var($wpdb->prepare(
            'SELECT 1 FROM ' . InboxSchema::table() . " WHERE order_number = %s AND status = %s AND kind IN (%s, %s, %s, %s) AND COALESCE(received_at, created_at) > %s LIMIT 1",
            trim($orderNumber),
            InboxStatus::Imported->value,
            \Taxmod\Core\Import\ProposalKind::Shipped->value,
            \Taxmod\Core\Import\ProposalKind::Delivered->value,
            \Taxmod\Core\Import\ProposalKind::Cancelled->value,
            \Taxmod\Core\Import\ProposalKind::Refunded->value,
            $after
        ));
    }

    /** @param array<string, int> $written ref => record id, as write-data answered */
    public function close(int $id, InboxStatus $status, array $written = []): void
    {
        global $wpdb;

        $wpdb->update(InboxSchema::table(), [
            'status'     => $status->value,
            'written'    => $written === [] ? null : wp_json_encode($written),
            'handled_at' => current_time('mysql'),
        ], ['id' => $id]);
    }

    /** @return array<string, int> status => count */
    public function counts(): array
    {
        global $wpdb;
        $counts = [];

        foreach ($wpdb->get_results('SELECT status, COUNT(*) AS n FROM ' . InboxSchema::table() . ' GROUP BY status', ARRAY_A) ?: [] as $row) {
            $counts[(string) $row['status']] = (int) $row['n'];
        }

        return $counts;
    }
}
