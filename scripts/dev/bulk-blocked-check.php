<?php declare(strict_types=1);

/**
 * Stefan 19.12.: «was gerade nicht umkehrbar ist, erscheint grau, mit dem Hinweis, welcher Status-Rücksprung nötig ist». An
 * action of the bulk bar given `disabled` => why is drawn greyed with that reason, cannot be chosen, and the handler's
 * {@see \Taxmod\WordPress\Admin\ListPage::mayAct()} refuses it; an action without stays as it was.
 *
 *     php scripts/dev/bulk-blocked-check.php [path/to/wordpress]
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\ListPage;

$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $bad;
    echo ($passed ? '  OK   ' : '  FAIL ') . $what . ($passed || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $passed ? 0 : 1;
}

$admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
wp_set_current_user((int) ($admins[0] ?? 1));

$actions = [
    'forward' => 'Weiter →',
    'back'    => ['← Zurück in Bau', 'manage_options', 'Die Fertigstellung wird zurückgenommen.', 'disabled' => 'Erst «← Zurück in Test».'],
];
$html = Bar::bulk('b', 'taxmod-check', $actions, '3 Aufträge');

check('the open action is a choice', str_contains($html, '<option value="forward"'), $html);
check('the blocked action is drawn greyed with its reason', (bool) preg_match('/<option value="" disabled title="Erst «← Zurück in Test».">← Zurück in Bau – Erst «← Zurück in Test».<\/option>/u', $html), $html);
check('the blocked action is no value to send', ! str_contains($html, 'value="back"'), $html);
check('the handler refuses the blocked action', ! ListPage::mayAct($actions, 'back'));
check('the handler runs the open action', ListPage::mayAct($actions, 'forward'));
check('Bar::blocked names the reason', Bar::blocked($actions['back']) === 'Erst «← Zurück in Test».' && Bar::blocked($actions['forward']) === '');

echo $bad === 0 ? "bulk-blocked-check: all passed\n" : "bulk-blocked-check: $bad failed\n";
exit($bad === 0 ? 0 : 1);
