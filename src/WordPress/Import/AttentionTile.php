<?php declare(strict_types=1);

namespace Taxmod\WordPress\Import;

use Taxmod\Core\Import\ProposalKind;
use Taxmod\WordPress\Plugin;

/**
 * The cockpit tile «Question / later payment open» (Stefan 2026-12-23: «gibt es eine Möglichkeit, dass wir das mitbekommen und
 * auf der Startseite irgendwie highlighten»): red while a shop's question (F32) or a later payment waits in the inbox, with
 * the orders it is about. Drawn by the stock module's cockpit through its filter `taxmod_logistics_due_tiles`.
 */
final class AttentionTile
{
    /** How many waiting items the tile names; the inbox holds them all. */
    private const NAMED = 5;

    /**
     * @param mixed $tiles the tiles other modules added
     * @return list<mixed>
     */
    public static function add(mixed $tiles): array
    {
        $tiles = is_array($tiles) ? array_values($tiles) : [];

        if (! current_user_can(InboxRights::PURCHASE)) {
            return $tiles;
        }

        // One line per order and kind: JLC's mail and its API status ask the same question (D-1815).
        $waiting = [];

        foreach ((new InboxTable())->openAttention() as $item) {
            $waiting[mb_strtolower($item['platform'] . '|' . $item['number'] . '|' . $item['kind'])] ??= $item;
        }

        $waiting = array_values($waiting);

        if ($waiting === []) {
            return $tiles;
        }

        $lines = array_map(static fn (array $item): string => $item['kind'] === ProposalKind::Surcharge->value
            /* translators: 1: shop, 2: order number, 3: amount, 4: currency */
            ? sprintf(__('%1$s %2$s · later payment %3$s %4$s', 'taxmod'), $item['platform'], $item['number'], $item['total'], $item['currency'])
            : ($item['total'] !== ''
                /* translators: 1: shop, 2: order number, 3: day the mail came in, 4: amount asked, 5: currency */
                ? sprintf(__('%1$s %2$s · question of %3$s, asks %4$s %5$s', 'taxmod'), $item['platform'], $item['number'], $item['received'], $item['total'], $item['currency'])
                /* translators: 1: shop, 2: order number, 3: day the mail came in */
                : sprintf(__('%1$s %2$s · question of %3$s', 'taxmod'), $item['platform'], $item['number'], $item['received'])), array_slice($waiting, 0, self::NAMED));

        $tiles[] = [__('Question / later payment open', 'taxmod'), count($waiting), admin_url('admin.php?page=' . Plugin::INBOX_PAGE), $lines, true];

        return $tiles;
    }
}
