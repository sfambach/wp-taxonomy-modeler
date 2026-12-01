<?php declare(strict_types=1);

namespace Taxmod\WordPress\Persistence;

use Taxmod\Core\Addon\AddonRegistry;
use Taxmod\Core\Addon\CalculationStep;

/**
 * The target nodes of every edge a calculation step reads through (`via`, D-1393) — what a save asks before it looks for the
 * records that read the saved one (D-1627).
 *
 * ⚠️ *Kept within the request until the next write ({@see Query::writes()}), never in an option: an option written inside a
 * rolled-back transaction would stay in WordPress' option cache — the same reason the confidential plan is kept per request only
 * (D-1514). A step set in this request is seen by the next save.*
 *
 * @see docs/NewConcept/90-decision-log.md D-1627
 */
final class CalculationViaTargets
{
    /** @var array{0: int, 1: list<int>}|null the write stamp the targets were read at, and the targets */
    private static ?array $targets = null;

    /** @return list<int> */
    public static function nodeIds(): array
    {
        if (self::$targets !== null && self::$targets[0] === Query::writes()) {
            return self::$targets[1];
        }

        global $wpdb;

        $rows = Query::rows('Ziele der Rechenschritte über Verweis lesen', $wpdb->prepare(
            'SELECT DISTINCT r.to_node_id FROM ' . Schema::table('settings_value') . ' v
             JOIN ' . Schema::table('settings_object') . ' o ON o.id = v.wert_settings_object_id
             JOIN ' . Schema::table('settings_value') . ' i ON i.settings_object_id = o.id AND i.attribut = %s
             JOIN ' . Schema::table('relations') . ' r ON r.id = COALESCE(i.wert_kante_id, i.wert_int)
             WHERE v.attribut = %s AND v.aktiv = 1 AND o.klasse = %s',
            'via',
            AddonRegistry::ATTRIBUTE,
            CalculationStep::class
        ));

        $targets       = array_map(static fn (array $row): int => (int) $row['to_node_id'], $rows ?: []);
        self::$targets = [Query::writes(), $targets];

        return $targets;
    }
}
