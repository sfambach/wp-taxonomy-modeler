<?php declare(strict_types=1);

namespace Taxmod\WordPress;

use Taxmod\WordPress\Admin\NodesScreen;

/**
 * The page a record opens on, for an answer of an ability — so an agent can hand the owner a link without asking again.
 *
 * ```mermaid
 * flowchart LR
 *   R["record → node"] --> A{"taxmod_agent_links: a module names the page?"}
 *   A -- yes --> U["that page"]
 *   A -- no --> H{"taxmod_record_home?"}
 *   H -- yes --> U
 *   H -- no --> M["the modeller, taxmod_open_record"]
 * ```
 *
 * ⚠️ **Asked once for the whole list.** *`apply_filters(FILTER, [], $nodes)` gets every record of the answer at once
 * (record id → node id) and answers record id → URL for those it keeps, so a module reads what it needs once, not per
 * record (CD-7). The home filter of D-1666 answers what a screen of the modeller would open; a module that opens a
 * record differently for an agent than inside the modeller (a material on its stock page) says so here.*
 */
final class AgentLinks
{
    public const FILTER = 'taxmod_agent_links';

    /**
     * @param array<int, int> $nodes record id → node id
     * @return array<int, string> record id → URL
     */
    public static function of(array $nodes): array
    {
        if ($nodes === []) {
            return [];
        }

        $given = apply_filters(self::FILTER, [], $nodes);
        $given = is_array($given) ? $given : [];
        $links = [];

        foreach ($nodes as $record => $node) {
            $url = $given[$record] ?? null;

            if (! is_string($url) || $url === '') {
                $url = apply_filters(NodesScreen::RECORD_HOME_FILTER, null, $record, $node, $node);
            }

            $links[$record] = is_string($url) && $url !== ''
                ? $url
                : add_query_arg(['page' => 'taxmod', 'taxmod_open_record' => (string) $record], admin_url('admin.php'));
        }

        return $links;
    }
}
