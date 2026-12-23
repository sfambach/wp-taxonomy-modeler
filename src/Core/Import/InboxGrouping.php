<?php declare(strict_types=1);

namespace Taxmod\Core\Import;

/**
 * Which open proposals the review page shows as one order: same platform and order number; a proposal without a
 * number joins the open order it belongs to (LooseMatch) — one with a number first, else another without one.
 *
 * @see docs/pakete/import/konzept.md §3.8
 */
final class InboxGrouping
{
    /**
     * @param array<int, OrderProposal> $proposals row id => proposal, oldest first
     * @param array<int, string|null> $receivedDays row id => Y-m-d the source received it, for proposals without a date
     * @return list<non-empty-list<int>> row ids per order
     */
    public static function group(array $proposals, array $receivedDays = []): array
    {
        $groups = [];

        foreach ($proposals as $id => $proposal) {
            $number = trim($proposal->orderNumber);
            // A later payment stands alone, like a payment: in the order's group its amount would be lost. A shop's question
            // too: taken with the order's other steps it would close unread (F32).
            $key = match (true) {
                $number === '' || $proposal->kind === ProposalKind::Surcharge => 'row:' . $id,
                // The questions about one order are one: JLC's mail and its API status say the same (D-1815).
                self::standsAlone($proposal) => 'question:' . mb_strtolower(trim($proposal->platform)) . '|' . mb_strtolower($number),
                default => mb_strtolower(trim($proposal->platform)) . '|' . mb_strtolower($number),
            };
            $groups[$key][] = $id;
        }

        $first = static fn (string $key): OrderProposal => $proposals[$groups[$key][0]];
        $keys = array_keys($groups);
        usort($keys, static fn (string $a, string $b): int => [$first($a)->numberMissing, $a] <=> [$first($b)->numberMissing, $b]);

        foreach (array_keys($groups) as $key) {
            // ⚠️ *A payment stays on its own: inside an order's group it would count as a step that writes nothing, and its amount
            // would be lost (D-1717).*
            if (! isset($groups[$key]) || count($groups[$key]) !== 1 || ! $first($key)->numberMissing || $first($key)->kind === ProposalKind::Paid) {
                continue;
            }

            $loose = $first($key);

            foreach ($keys as $otherKey) {
                if ($otherKey === $key || ! isset($groups[$otherKey])) {
                    continue;
                }

                $other = $first($otherKey);

                if (self::standsAlone($other) && ! $other->numberMissing) {
                    continue;
                }

                // A shared tracking number joins across shops: a carrier's mail does not know the shop (D-1020).
                $sameParcel = LooseMatch::sharesTracking($loose->trackingNumbers, $other->trackingNumbers);

                if (! $sameParcel && mb_strtolower($other->platform) !== mb_strtolower($loose->platform)) {
                    continue;
                }

                $titles = implode(' ', array_map(static fn (ProposalLine $line): string => $line->title, $other->lines));
                $date = $other->orderDate ?? ($receivedDays[$groups[$otherKey][0]] ?? null);

                if ($sameParcel || LooseMatch::matches($loose, $other->counterparty, $date, $titles)) {
                    $groups[$otherKey][] = $groups[$key][0];
                    unset($groups[$key]);
                    break;
                }
            }
        }

        return array_values($groups);
    }

    /** A later payment, or a shop's question that names no items. */
    private static function standsAlone(OrderProposal $proposal): bool
    {
        return $proposal->kind === ProposalKind::Surcharge || ($proposal->kind === ProposalKind::Other && $proposal->lines === []);
    }
}
