<?php declare(strict_types=1);

namespace Taxmod\WordPress\Import;

/**
 * The right the goods arrival in the modeller asks for (D-952): purchasing, owned and offered by the stock module with its
 * role (D-1632). It stands here and not in the modeller's table, and goes with the goods arrival when it moves to its module.
 *
 * @see docs/pakete/rechte/umzug.md
 */
final class InboxRights
{
    public const PURCHASE = 'taxmod_purchase';
}
