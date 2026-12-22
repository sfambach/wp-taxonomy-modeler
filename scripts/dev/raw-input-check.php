<?php declare(strict_types=1);

/**
 * D-1501: an input on a Taxmod page is drawn by the form renderer — `ListPage::field`, `ListPage::quantity`, `ListPage::form`,
 * the record editor — never written as `<input>`, `<select>` or `<textarea>` by the page itself. A ratchet (PR-9): it counts
 * those tags (hidden inputs excepted) in each file of `src/` in this repository and every wp_tax_* beside it, the renderer's
 * own drawers excepted, and turns red when a file has more than the list below says — or a file not on the list has any.
 * Moving a field onto the renderer lowers its count; the list is then lowered in the same commit, never raised.
 *
 *     php scripts/dev/raw-input-check.php
 *
 * Needs no WordPress.
 *
 * @see docs/NewConcept/90-decision-log.md D-1501
 */

/** Counted 2026-11-20 on main; only ever lowered. */
const CEILINGS = [
    'wp-taxonomy-modeler/src/Core/Service/Rendering.php' => 4,
    'wp-taxonomy-modeler/src/WordPress/Admin/NodesScreen.php' => 8,
    'wp-taxonomy-modeler/src/WordPress/Import/ImportTab.php' => 0,
    'wp-taxonomy-modeler/src/WordPress/Import/InboxScreen.php' => 2,
    'wp-taxonomy-modeler/src/WordPress/Import/MailReading.php' => 1,
    'wp-taxonomy-modeler/src/WordPress/Plugin.php' => 2,
    'wp-taxonomy-modeler/src/WordPress/Printing/PrintTab.php' => 0,
    'wp-taxonomy-modeler/src/WordPress/Printing/ScannerTab.php' => 1,
    'wp_tax_api_ebay/src/WordPress/ShippingScreen.php' => 1,
    'wp_tax_ebay/src/WordPress/ShippingScreen.php' => 1,
    'wp_tax_label/src/WordPress/LabelButton.php' => 0,
    'wp_tax_manufacturing/src/WordPress/Admin/StagingSection.php' => 1, // «Allow other projects»: a GET switch that must send nothing when off (Fertigung 0.0.259, Earth 22.12.); ToggleMarkup's hidden «0» would go along
    'wp_tax_shipping/src/WordPress/SettingsPage.php' => 0,
    'wp_tax_shipping/src/WordPress/ShippingPage.php' => 0,
    'wp_tax_stock/src/WordPress/Admin/ChoiceListsPage.php' => 0,
    'wp_tax_stock/src/WordPress/Admin/MaterialPicker.php' => 1,
    'wp_tax_stock/src/WordPress/Admin/PurchasePage.php' => 1,
    'wp_tax_stock/src/WordPress/Admin/SettingsPage.php' => 0,
    'wp_tax_stock/src/WordPress/Admin/SettingsTab.php' => 0,
    'wp_tax_stock/src/WordPress/Admin/StockPage.php' => 3,
    'wp_tax_stock/src/WordPress/StockService.php' => 0,
];

/**
 * D-1504 (Prüftor 20.11.): every hand-written checkbox turned into a `Tick` keeps the name and the value it sent before —
 * written down here as they were, checked against the source, so a later edit cannot change what the form sends unseen.
 */
const TICKS = [
    'wp-taxonomy-modeler/src/WordPress/Admin/BackupScreen.php' => [
        '\'taxmod_confirm\', \'1\'',
    ],
    'wp-taxonomy-modeler/src/WordPress/Admin/NodesScreen.php' => [
        '\'use_node_name\', \'1\'',
    ],
    'wp-taxonomy-modeler/src/WordPress/Import/AutoTake.php' => [
        'self::MODULE_FIELD, \'1\'',
    ],
    'wp-taxonomy-modeler/src/WordPress/Import/ImportTab.php' => [
        '\'auto_take\', \'1\'',
    ],
    'wp-taxonomy-modeler/src/WordPress/Import/MailReading.php' => [
        'self::FIELD . \'[on]\', \'1\'',
    ],
    'wp_tax_log_sales/src/WordPress/Admin/SalesPage.php' => [
        '\'same_article\', \'1\'',
    ],
    'wp_tax_manufacturing/src/WordPress/Admin/OrdersPage.php' => [
        '\'build[\' . $a . \'][]\', (string) $row[\'position\']',
        '\'selected[]\', $position',
        '\'boards[]\', (string) $revision',
    ],
    'wp_tax_manufacturing/src/WordPress/Admin/TestSection.php' => [
        '\'selected[]\', (string) $lot',
    ],
    'wp_tax_stock/src/WordPress/Admin/InboundPage.php' => [
        '\'steps[]\', (string) ($n + 1)',
    ],
    'wp_tax_stock/src/WordPress/Admin/PurchasePage.php' => [
        '\'positions[]\', (string) $line',
    ],
    'wp_tax_stock/src/WordPress/Admin/SettingsPage.php' => [
        '\'fullscreen\', \'1\'',
        '\'reset_columns\', \'1\'',
        '\'reset_trees\', \'1\'',
        '\'taxmod_stock_views[\' . $tab . \']\', \'1\'',
        '\'taxmod_stock_single[\' . $tab . \']\', \'1\'',
    ],
    'wp_tax_stock/src/WordPress/Admin/StockPage.php' => [
        '\'quelle[\' . $i . \'][remove]\', \'1\'',
        '\'single\', \'1\'',
        '\'source_empty\', \'1\'',
        '\'movable\', \'1\'',
        '\'reserved\', \'1\'',
        '\'selected[]\', $lot . \':\' . $where . \':\' . $thing',
        '\'movable\', \'1\'',
        '\'reserved\', \'1\'',
        '\'below\', \'1\'',
    ],
];

function rawInputs(string $code): int
{
    preg_match_all('/<(input|select|textarea)\b([^>]*)/i', $code, $hits, PREG_SET_ORDER);
    $count = 0;

    foreach ($hits as $hit) {
        $count += strtolower($hit[1]) === 'input' && preg_match('/type=\\\\?["\']hidden/i', $hit[2]) === 1 ? 0 : 1;
    }

    return $count;
}

$self   = dirname(__DIR__, 2);
$base   = dirname($self);
$repos  = ['wp-taxonomy-modeler' => $self];
$failed = 0;

foreach (glob($base . '/wp_tax_*', GLOB_ONLYDIR) ?: [] as $dir) {
    $repos[basename($dir)] = $dir;
}

foreach ($repos as $name => $dir) {
    if (! is_dir($dir . '/src')) {
        continue;
    }

    $total  = 0;
    $before = $failed;
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir . '/src', FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        $path     = (string) $file;
        $relative = substr($path, strlen($dir) + 1);

        // D-1731: a public page (D-1730) has no ListPage to draw its inputs with.
        if (! str_ends_with($path, '.php') || preg_match('#^src/WordPress/Front/[^/]+\.php$#', $relative) === 1 || ($name === 'wp-taxonomy-modeler' && preg_match('#^src/(WordPress/Draw/|Core/Renderer/|WordPress/Admin/(ListPage|Screen|Bar|StatusBar|Table)\.php$)#', $relative) === 1)) {
            continue;
        }

        $count   = rawInputs((string) file_get_contents($path));
        $ceiling = CEILINGS[$name . '/' . $relative] ?? 0;
        $total  += $count;

        if ($count > $ceiling) {
            $failed++;
            printf("FAIL %s/%s: %d raw inputs, ceiling %d — draw them with ListPage::field / ListPage::quantity\n", $name, $relative, $count, $ceiling);
        } elseif ($count < $ceiling) {
            printf("lower %s/%s: %d raw inputs, ceiling %d — lower the ceiling in this commit\n", $name, $relative, $count, $ceiling);
        }
    }

    printf("%s %s: %d raw inputs\n", $failed === $before ? 'ok  ' : 'FAIL', $name, $total);
}

// ⚠️ *Moved on to the switch (Stefan 21.12. «gleiche Darstellung = gleicher Baustein»): `ToggleMarkup::input` sends a hidden «0» and
// the ticked «1» under the same name, so the page reads the same '1'/'0'. Struck from TICKS 2026-12-22: Etiketten PrintersPage
// (preview switch, 0.0.80). Lager StockPage lost its «Select all» tick (empty name, sent nothing) to the shared table head (0.64.452).*
const TOGGLES = [
    'wp_tax_label/src/WordPress/Admin/PrintersPage.php' => ['LabelButton::PREVIEW_OPTION'],
];

foreach (TOGGLES as $file => $names) {
    [$name, $relative] = explode('/', $file, 2);
    $code = isset($repos[$name]) && is_file($repos[$name] . '/' . $relative) ? (string) file_get_contents($repos[$name] . '/' . $relative) : null;

    foreach ($code === null ? [] : $names as $toggle) {
        if (! str_contains($code, 'ToggleMarkup::input(' . $toggle)) {
            $failed++;
            printf("FAIL %s: the switch «%s» is no longer the shared switch\n", $file, $toggle);
        }
    }
}

// D-1504: each converted checkbox still sends the name and value it sent as hand-written markup.
foreach (TICKS as $file => $calls) {
    [$name, $relative] = explode('/', $file, 2);
    $code = isset($repos[$name]) && is_file($repos[$name] . '/' . $relative) ? (string) file_get_contents($repos[$name] . '/' . $relative) : null;

    if ($code === null) {
        continue;
    }

    foreach (array_count_values($calls) as $call => $times) {
        if (substr_count($code, 'ListPage::field(InputKind::Tick, ' . $call) < $times) {
            $failed++;
            printf("FAIL %s: the checkbox «%s» no longer sends what it sent (D-1504)\n", $file, $call);
        }
    }
}

exit($failed === 0 ? 0 : 1);
