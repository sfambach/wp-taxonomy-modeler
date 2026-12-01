<?php declare(strict_types=1);

namespace Taxmod\WordPress\Persistence;

use Taxmod\Core\Addon\AddonRegistry;
use Taxmod\Core\Addon\CalculationStep;

/**
 * The target nodes of every edge a calculation step reads through (`via`, D-1393) — what a save asks before it looks for the
 * records that read the saved one (D-1627) — and the edges a backward step sums over (`from`, D-1629).
 *
 * ⚠️ *Kept for the request and dropped only when a statement writes the settings tables (where a calculation step lives) or a
 * transaction is rolled back — not at every write: a save of five fields writes several times and would read it again each time
 * (Prüftor 01.12., save-record-reads-check). Never in an option: an option written inside a rolled-back transaction would stay in
 * WordPress' option cache — the same reason the confidential plan is kept per request only (D-1514).*
 *
 * @see docs/NewConcept/90-decision-log.md D-1627
 */
final class CalculationViaTargets
{
    /** @var array{via: list<int>, from: array<int, int>}|null */
    private static ?array $targets = null;

    private static bool $watching = false;

    /** @return list<int> */
    public static function nodeIds(): array
    {
        return self::read()['via'];
    }

    /**
     * D-1629: the edges a backward step sums over, with the node they start at — a save of a record there reckons the record it points
     * at through the edge. Read in the same statement as {@see self::nodeIds()}.
     *
     * @return array<int, int> edge → its from node
     */
    public static function fromEdges(): array
    {
        return self::read()['from'];
    }

    /** @return array{via: list<int>, from: array<int, int>} */
    private static function read(): array
    {
        self::watchSettingsWrites();

        if (self::$targets !== null) {
            return self::$targets;
        }

        global $wpdb;

        $rows = Query::rows('Kanten der Rechenschritte über Verweis lesen', $wpdb->prepare(
            'SELECT DISTINCT i.attribut, r.id, r.from_node_id, r.to_node_id FROM ' . Schema::table('settings_value') . ' v
             JOIN ' . Schema::table('settings_object') . ' o ON o.id = v.wert_settings_object_id
             JOIN ' . Schema::table('settings_value') . ' i ON i.settings_object_id = o.id AND i.attribut IN (%s, %s)
             JOIN ' . Schema::table('relations') . ' r ON r.id = COALESCE(i.wert_kante_id, i.wert_int)
             WHERE v.attribut = %s AND v.aktiv = 1 AND o.klasse = %s',
            'via',
            'from',
            AddonRegistry::ATTRIBUTE,
            CalculationStep::class
        ));

        $via  = [];
        $from = [];

        foreach ($rows ?: [] as $row) {
            if ($row['attribut'] === 'from') {
                $from[(int) $row['id']] = (int) $row['from_node_id'];
            } else {
                $via[(int) $row['to_node_id']] = true;
            }
        }

        return self::$targets = ['via' => array_keys($via), 'from' => $from];
    }

    /**
     * Drops the targets when a statement writes a settings table — a calculation step set, changed, removed or restored by an
     * undo — or when a transaction is rolled back.
     */
    private static function watchSettingsWrites(): void
    {
        if (self::$watching || ! function_exists('add_filter')) {
            return;
        }

        self::$watching = true;
        $tables         = [Schema::table('settings_value'), Schema::table('settings_object')];

        add_filter('query', static function (string $sql) use ($tables): string {
            if (self::$targets === null || preg_match('/^\s*(SELECT|WITH|SHOW|EXPLAIN|DESCRIBE)\b/i', $sql) === 1) {
                return $sql;
            }

            if (preg_match('/^\s*ROLLBACK\b/i', $sql) === 1 || str_contains($sql, $tables[0]) || str_contains($sql, $tables[1])) {
                self::$targets = null;
            }

            return $sql;
        });
    }
}
