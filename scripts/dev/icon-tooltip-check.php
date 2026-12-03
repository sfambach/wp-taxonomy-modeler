<?php declare(strict_types=1);
/**
 * D-1614 (Live-Check 79): every icon-only control carries a tooltip on itself, and no inner title covers it — measured on
 * the markup the shared building blocks draw. D-1661: the script button of the same blocks, and no icon button without its word.
 *
 *     php scripts/dev/icon-tooltip-check.php [path/to/wordpress]
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/lib/icon-tooltips.php';

use Taxmod\Core\Description\TreeLine;
use Taxmod\Core\Description\TreeView;
use Taxmod\Core\Description\Words;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Draw\EdgeDrawer;

$drawn = [
    'Dialog-Öffner mit Symbol und Beschreibung' => ListPage::dialogAction('t1', 'Abbrechen', 'Abbrechen', '', 'do', 'cancel', 'Abbrechen', '', 'trash', tooltip: 'Auftrag abbrechen; nichts wird gelöscht.'),
    'Dialog-Öffner mit Symbol'                 => ListPage::dialogAction('t2', 'Abbrechen', 'Abbrechen', '', 'do', 'cancel', 'Abbrechen', '', 'trash'),
    'Ansicht im Dialog mit Symbol'             => ListPage::viewDialog('t3', 'Ansehen', 'Ansehen', 'https://example.org/', 'visibility'),
    'Symbolknopf'                              => ListPage::iconButton('arrow-left-alt', 'Zurück nach «In Bereitstellung».', name: 'do', value: 'back'),
    'Symbolknopf als Link'                     => ListPage::iconButton('arrow-left-alt', 'Zurück', 'https://example.org/'),
    'Zurück-Link'                              => ListPage::back('https://example.org/'),
    'Skript-Symbolknopf (D-1661)'              => ListPage::iconButton('printer', 'Drucken', action: 'print'),
    'Baum mit Klapppfeilen'                    => (new EdgeDrawer())->draw(new TreeView([new TreeLine(0, new Words('Lager'), '#'), new TreeLine(1, new Words('Bauteile'), '?x=1', true)])),
];
$bad = 0;

foreach ($drawn as $what => $html) {
    $found = iconTooltipFindings($html);
    $bad  += $found === [] ? 0 : 1;
    echo ($found === [] ? '  OK   ' : '  FAIL ') . $what . ($found === [] ? '' : ' — ' . implode('; ', $found)) . "\n";
}

$long = $drawn['Dialog-Öffner mit Symbol und Beschreibung'];
$ok   = str_contains($long, 'title="Auftrag abbrechen; nichts wird gelöscht."');
$bad += $ok ? 0 : 1;
echo ($ok ? '  OK   ' : '  FAIL ') . "der Öffner zeigt die lange Beschreibung\n";

// D-1661 (R12 «Ein Knopf»): a script button announces its act and is no submit; the text button takes an icon before its word.
$script = $drawn['Skript-Symbolknopf (D-1661)'];
$text   = ListPage::button('Drucken', icon: 'printer', action: 'print');
$cases  = [
    'der Skript-Symbolknopf sendet kein Formular'      => str_contains($script, 'type="button"') && str_contains($script, 'data-taxmod-action="print"'),
    'der Textknopf mit Symbol und Aktion'              => str_contains($text, 'type="button"') && str_contains($text, 'data-taxmod-action="print"')
        && str_contains($text, 'dashicons-printer') && str_contains($text, '> Drucken</button>'),
    'ein Textknopf ohne Aktion sendet wie bisher'      => str_contains(ListPage::button('Speichern'), 'type="submit"'),
    'der Symbolknopf trägt weitere Attribute'          => str_contains(ListPage::iconButton('pdf', 'PDF', action: 'pick', attributes: ['data-x' => 'y']), 'data-x="y"')
        && str_contains(ListPage::iconButton('external', 'Shop', 'https://example.org/', attributes: ['target' => '_blank']), 'target="_blank"'),
];

try {
    ListPage::iconButton('trash', '');
    $cases['ein Symbolknopf ohne Wort wird abgelehnt'] = false;
} catch (InvalidArgumentException) {
    $cases['ein Symbolknopf ohne Wort wird abgelehnt'] = true;
}

foreach ($cases as $what => $ok) {
    $bad += $ok ? 0 : 1;
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
}

exit($bad === 0 ? 0 : 1);
