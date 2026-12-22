<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\WordPress\Draw\ReportDialog;

/** Stefan 22.12.2026: a bulk action that left rows behind opens its error log by itself; without one, nothing is drawn. */
final class ReportDialogTest extends TestCase
{
    #[Test]
    public function rows_left_behind_open_the_log_with_link_and_reason(): void
    {
        $html = ReportDialog::markup('Put away ticked', '3 of 4 put away.', [['<a href="#p7">PTC set</a>', 'Price <off>']], ['Row', 'Reason'], 'Close');

        self::assertStringContainsString('<input type="checkbox" class="taxmod-dialog-switch" id="' . ReportDialog::SWITCH . '" checked', $html, 'open when the page arrives');
        self::assertStringContainsString('<a href="#p7">PTC set</a>', $html, 'the row as the caller drew it');
        self::assertStringContainsString('Price &lt;off&gt;', $html, 'the reason escaped');
        self::assertStringContainsString('3 of 4 put away.', $html);
        self::assertStringContainsString('taxmod-dialog-ok" for="' . ReportDialog::SWITCH . '">Close</label>', $html, 'closed only by its button or ✕');
    }

    #[Test]
    public function without_a_row_left_behind_nothing_is_drawn(): void
    {
        self::assertSame('', ReportDialog::markup('t', 's', [], ['Row', 'Reason'], 'Close'));
    }
}
