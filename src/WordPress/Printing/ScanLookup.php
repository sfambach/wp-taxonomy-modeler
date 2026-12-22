<?php declare(strict_types=1);

namespace Taxmod\WordPress\Printing;

use Taxmod\Core\Renderer\ScanCode;
use Taxmod\Core\Scan\ScanEngine;
use Taxmod\Core\Scan\ScanReader;
use Taxmod\Core\Scan\ScanReading;
use Taxmod\WordPress\Admin\NodesScreen;
use Taxmod\WordPress\Persistence\WpdbRecordRepository;
use Taxmod\WordPress\Persistence\WpdbRelationRepository;
use Taxmod\WordPress\Persistence\WpdbSettingsRepository;

/**
 * The scan engine's lookup (Stefan 2026-12-18: «die entscheidet, was für ein Barcode ist, und dann entsprechend sucht»): a
 * reading of {@see ScanEngine} becomes records. A label code names its record; an EAN, a manufacturer's or a distributor's part
 * number is looked up exactly in the fields marked `scan` in the field catalogue — in one read for all of them — and a part
 * record (a source of supply) is lifted to the record that owns it through a composition (the material), never along a field that
 * only points at it.
 *
 * ```mermaid
 * flowchart LR
 *   T[scanned text] --> E[ScanEngine] --> R{reading}
 *   R -- label --> S[record]
 *   R -- identifiers --> F["fields with scan ≠ off"] --> Q["one read for all fields and numbers"] --> H["owner of a part record"] --> S
 * ```
 *
 * Used by the scanner page, the record picker, the search boxes and the modules' pickers — one building block.
 */
final class ScanLookup
{
    /** Modules add their {@see ScanReader}s here («erweiterbar auf weitere Barcodes»). */
    public const READERS_FILTER = 'taxmod_scan_readers';

    /** A part record is lifted at most this far — a source of supply sits one level under its material. */
    private const LEVELS = 4;

    /** @var list<int>|null the fields marked scannable, once per request */
    private static ?array $fields = null;

    /**
     * A search box (`s`) on a Taxmod page that gets a code — a label code, an EAN, a distributor's label — naming exactly one record
     * opens that record instead of filtering the list (Stefan 2026-12-18, S5/S6). Typed words search as before.
     */
    public static function boot(): void
    {
        add_action('admin_init', static function (): void {
            $page = isset($_GET['page']) ? sanitize_key(wp_unslash((string) $_GET['page'])) : '';
            $term = isset($_GET['s']) ? sanitize_text_field(wp_unslash((string) $_GET['s'])) : '';
            $to   = ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || wp_doing_ajax() ? null : self::searchTarget($page, $term);

            if ($to !== null) {
                wp_safe_redirect($to);
                exit;
            }
        });
    }

    /** Where a search on a Taxmod page goes instead of filtering: the one record a scanned code names; null for typed words. */
    public static function searchTarget(string $page, string $term): ?string
    {
        $term = trim($term);

        if ($term === '' || ! str_starts_with($page, 'taxmod')) {
            return null;
        }

        $reading = self::read($term);

        if ($reading->format === 'text') {
            return null;
        }

        $found = self::records($reading);

        return count($found) === 1 ? self::home($found[0]) : null;
    }

    public static function engine(): ScanEngine
    {
        $more = apply_filters(self::READERS_FILTER, []);

        return ScanEngine::with(array_map(strval(...), array_keys(LabelKinds::all())), array_values(array_filter(is_array($more) ? $more : [], static fn (mixed $reader): bool => $reader instanceof ScanReader)));
    }

    public static function read(string $raw): ScanReading
    {
        return self::engine()->read($raw);
    }

    /**
     * The records a scan names, owners first-found; empty when nothing fits.
     *
     * @return list<int>
     */
    public static function records(ScanReading $reading): array
    {
        $records = new WpdbRecordRepository();

        if ($reading->namesARecord()) {
            return $records->find($reading->record) === null ? [] : [$reading->record];
        }

        $found = self::holding($records, $reading->identifiers);

        return $found === [] && $reading->order !== '' ? self::holding($records, [$reading->order]) : $found;
    }

    /**
     * The records a scan names that stand at one of these nodes — what a picker or a search over those nodes may show.
     *
     * @param  list<int> $nodeIds
     * @return list<int>
     */
    public static function recordsAt(string $raw, array $nodeIds): array
    {
        $ids = self::records(self::read($raw));

        if ($ids === [] || $nodeIds === []) {
            return $ids;
        }

        $wanted = array_fill_keys(array_map(intval(...), $nodeIds), true);
        $held   = (new WpdbRecordRepository())->byIds($ids);

        return array_values(array_filter($ids, static fn (int $id): bool => isset($held[$id]) && isset($wanted[$held[$id]->nodeId])));
    }

    /** Where a found record opens: the module that keeps it, else the modeller (D-1666). */
    public static function home(int $record): string
    {
        $found = (new WpdbRecordRepository())->find($record);
        $home  = $found === null ? null : apply_filters(NodesScreen::RECORD_HOME_FILTER, null, $record, $found->nodeId, $found->nodeId);

        return is_string($home) && $home !== '' ? $home : add_query_arg(['page' => 'taxmod', 'taxmod_open_record' => (string) $record], admin_url('admin.php'));
    }

    /**
     * Records holding one of the identifiers in a scannable field, a part record replaced by its owner.
     *
     * @param  list<string> $identifiers
     * @return list<int>
     */
    private static function holding(WpdbRecordRepository $records, array $identifiers): array
    {
        $fields = self::fields();

        if ($fields === [] || $identifiers === []) {
            return [];
        }

        $found = $records->recordsHoldingText($fields, $identifiers);
        $out   = [];

        for ($level = 0; $found !== [] && $level < self::LEVELS; $level++) {
            // Only along a composition: a record that merely points at the material (an order line) is not its owner.
            $owners = $records->ownersOfParts($found);
            $next   = [];

            foreach ($found as $id) {
                if (isset($owners[$id])) {
                    $next[] = $owners[$id];
                } else {
                    $out[] = $id;
                }
            }

            $found = array_values(array_unique($next));
        }

        return array_values(array_unique([...$out, ...$found]));
    }

    /**
     * The fields marked scannable: those whose data element says `scan`, less the ones whose own row turns it off, plus fields that
     * turn it on themselves (edge → node, D-712).
     *
     * @return list<int> relation ids
     */
    private static function fields(): array
    {
        if (self::$fields !== null) {
            return self::$fields;
        }

        $settings = new WpdbSettingsRepository();
        $nodes    = [];

        foreach ($settings->valuesNamed(ScanCode::KEY) as $row) {
            if ($row->aktiv && $row->nodeId !== null && self::isOn((string) ($row->value->text ?? ''))) {
                $nodes[] = $row->nodeId;
            }
        }

        $on = [];

        foreach ((new WpdbRelationRepository())->fieldRelationsTo($nodes) as $relation) {
            $on[$relation->id] = true;
        }

        foreach ($settings->atFieldsNamed(ScanCode::KEY, 5000, 0) as $row) {
            if ($row['active'] && $row['object'] === 0) {
                if (self::isOn($row['value'])) {
                    $on[$row['relation']] = true;
                } else {
                    unset($on[$row['relation']]);
                }
            }
        }

        return self::$fields = array_map(intval(...), array_keys($on));
    }

    private static function isOn(string $value): bool
    {
        return (ScanCode::tryFrom($value) ?? ScanCode::Off)->isOn();
    }
}
