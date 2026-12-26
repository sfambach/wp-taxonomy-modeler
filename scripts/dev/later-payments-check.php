<?php declare(strict_types=1);
/**
 * An order's later payments (2.0 item 50a) reach the logistics modules through «taxmod_order_later_payments»: only
 * surcharges he took, of that order number, with day, amount and the payment's code; open ones and other orders stay out.
 *
 *     php scripts/dev/later-payments-check.php [path/to/wordpress]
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

use Taxmod\Core\Import\InboxStatus;
use Taxmod\Core\Import\ProposalKind;
use Taxmod\WordPress\Import\InboxSchema;

$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $bad;
    echo ($passed ? '  OK   ' : '  FAIL ') . $what . ($passed || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $passed ? 0 : 1;
}

global $wpdb;
$row = static function (string $number, ProposalKind $kind, InboxStatus $status, string $code, string $day, string $total) use ($wpdb): void {
    $wpdb->insert(InboxSchema::table(), [
        'source' => 'mail', 'external_id' => $code, 'platform' => 'JLCPCB', 'order_number' => $number, 'kind' => $kind->value,
        'status' => $status->value, 'created_at' => current_time('mysql'), 'received_at' => $day . ' 10:00:00',
        'proposal' => (string) wp_json_encode(['platform' => 'JLCPCB', 'order_number' => $number, 'kind' => $kind->value, 'order_date' => $day,
            'currency' => 'EUR', 'total' => $total, 'external_id' => $code]),
    ]);
};

$number = '__later-' . wp_generate_password(6, false);
$row($number, ProposalKind::Surcharge, InboxStatus::Imported, '1AB23456CD7890123', '2026-12-20', '12.40');
$row($number, ProposalKind::Surcharge, InboxStatus::Open, '9ZZ23456CD7890123', '2026-12-21', '3.00');
$row($number, ProposalKind::Paid, InboxStatus::Imported, '2AB23456CD7890123', '2026-12-01', '80.00');
$row($number . 'x', ProposalKind::Surcharge, InboxStatus::Imported, '3AB23456CD7890123', '2026-12-22', '5.00');

$found = apply_filters('taxmod_order_later_payments', [], $number);
check('one taken surcharge of this order', is_array($found) && count($found) === 1, wp_json_encode($found));
$first = $found[0] ?? [];
check('day, amount, currency and code', array_diff_key($first, ['reopen' => true]) === ['day' => '2026-12-20', 'total' => '12.40', 'currency' => 'EUR', 'code' => '1AB23456CD7890123'], wp_json_encode($found[0] ?? null));
// D-1611 (2026-12-26): each taken later payment carries its way back, a nonce link to the inbox's reopen action.
check('the way back is a nonce link to reopen', str_contains((string) ($first['reopen'] ?? ''), 'action=taxmod_inbox_reopen') && str_contains((string) ($first['reopen'] ?? ''), '_wpnonce='), wp_json_encode($first));
check('no number, no rows', apply_filters('taxmod_order_later_payments', [], '') === []);

echo $bad === 0 ? "later payments: all green\n" : "later payments: $bad red\n";
exit($bad === 0 ? 0 : 1);
