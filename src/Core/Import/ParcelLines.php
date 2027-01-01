<?php declare(strict_types=1);

namespace Taxmod\Core\Import;

/**
 * Which purchases a shipping or delivery message speaks of (D-XXXX). A shop can ship the items of one order in several
 * parcels, and put items of several orders into one parcel while the message names only one order number (Amazon,
 * 2026-12-31: the SPAX screws of 305-2505350 came in the parcel of 305-3498654). The message's items are matched to the
 * purchases by title: first within the named order, then within the other open orders of the same shop. Only an
 * unambiguous title counts; an item matching nothing, or more than one purchase, is left out.
 *
 * An answer without any purchase of the named order means: the message covers the whole order, as before.
 *
 * @see docs/pakete/import/konzept.md
 */
final class ParcelLines
{
    /**
     * @param list<ExistingOrder> $others the other open orders of the same shop, the named one left out
     * @return array{own: list<int>, whole: bool, foreign: array<int, array{order: ExistingOrder, lines: list<int>}>}
     *         own: the named order's purchases; whole: true when the message covers all of them (or names no item the
     *         order holds); foreign: order record id → the purchases of another order found in the parcel
     */
    public static function split(OrderProposal $message, ExistingOrder $named, array $others): array
    {
        $own = [];
        $foreign = [];

        foreach ($message->lines as $line) {
            $stem = self::stem($line->title);

            if ($stem === '') {
                continue;
            }

            $mine = self::matching($stem, $named->lines);

            if (count($mine) === 1) {
                $own[$mine[0]] = true;

                continue;
            }

            if ($mine !== []) {
                continue;
            }

            $found = [];

            foreach ($others as $order) {
                foreach (self::matching($stem, $order->lines) as $id) {
                    $found[] = [$order, $id];
                }
            }

            if (count($found) === 1) {
                [$order, $id] = $found[0];
                $foreign[$order->recordId] ??= ['order' => $order, 'lines' => []];
                $foreign[$order->recordId]['lines'][] = $id;
            }
        }

        $own = array_keys($own);
        $all = array_map(static fn (ExistingLine $line): int => $line->recordId, $named->lines);

        return [
            'own'     => $own,
            'whole'   => $own === [] || array_diff($all, $own) === [],
            'foreign' => $foreign,
        ];
    }

    /**
     * @param list<ExistingLine> $lines
     * @return list<int>
     */
    private static function matching(string $stem, array $lines): array
    {
        $ids = [];

        foreach ($lines as $line) {
            $title = self::stem($line->title);

            if ($title !== '' && (str_starts_with($title, $stem) || str_starts_with($stem, $title))) {
                $ids[] = $line->recordId;
            }
        }

        return $ids;
    }

    /** The title as both sides can compare it: small letters, one space, no «...» a shop cuts it with, composed umlauts. */
    private static function stem(string $title): string
    {
        $title = class_exists(\Normalizer::class) ? (string) \Normalizer::normalize($title, \Normalizer::FORM_C) : $title;

        return mb_strtolower(trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', rtrim($title, '.… '))));
    }
}
