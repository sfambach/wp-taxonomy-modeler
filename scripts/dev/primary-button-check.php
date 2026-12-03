<?php declare(strict_types=1);
/**
 * D-1683: a position's main function is blue with a white icon and grey while it cannot be done, drawn only by the row button.
 *
 *     php scripts/dev/primary-button-check.php [path/to/wordpress]
 *
 * @see docs/NewConcept/90-decision-log.md D-1683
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

use Taxmod\WordPress\Admin\ListPage;

$bad = 0;

function check(string $what, bool $passed): void
{
    global $bad;
    echo ($passed ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $passed ? 0 : 1;
}

$main     = ListPage::iconButton(ListPage::ICON_STORE, 'Einlagern', name: 'booking', value: 'x', primary: true);
$plain    = ListPage::iconButton(ListPage::ICON_STORE, 'Einlagern', name: 'booking', value: 'x');
$blocked  = ListPage::iconButton(ListPage::ICON_STORE, 'Einlagern', disabled: 'Ohne Lagerort', primary: true);
$linked   = ListPage::iconButton(ListPage::ICON_OPEN, 'Öffnen', url: admin_url('admin.php?page=taxmod'), attributes: ['class' => 'taxmod-x'], primary: true);
$css      = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/admin.css');

check('the main function is blue: button-primary on the square', str_contains($main, 'button button-primary taxmod-square') && str_contains($main, 'title="Einlagern"'));
check('any other row button stays neutral', ! str_contains($plain, 'button-primary'));
check('a main function that cannot be done is disabled, the reason its tooltip', str_contains($blocked, 'button-primary') && str_contains($blocked, ' disabled') && str_contains($blocked, 'title="Ohne Lagerort"'));
check('a main function as link keeps its own class', str_contains($linked, 'button-primary') && str_contains($linked, 'taxmod-x'));
check('the stylesheet draws its icon white', str_contains($css, '.button-primary.taxmod-square .dashicons') && str_contains($css, 'color: #fff'));
check('the stylesheet draws it grey while disabled', str_contains($css, '.button-primary.taxmod-square:disabled') && str_contains($css, 'background: #dcdcde'));

exit($bad === 0 ? 0 : 1);
