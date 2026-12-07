<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\WordPress\Draw\FileViewMarkup;

/**
 * The file dialog's body: CSV as table + raw, plain text raw only — and never a block element, because a module may put the
 * dialog into a `<p>` (e2e 07.12., the Lager's cart).
 */
final class FileViewMarkupTest extends TestCase
{
    /** Mouser's cart pattern `{nr},{hnr},{menge}` with its head, as CartFile writes it. */
    private const MOUSER = "Mouser No,Manufacturer Part Number,Quantity\r\n595-NE555P,NE555P,4\r\n,1N4148,10\r\n";

    #[Test]
    public function a_mouser_csv_is_a_table_with_its_head_and_the_raw_text_beside(): void
    {
        $html = FileViewMarkup::body('cart-7', self::MOUSER, true, 'Tabelle', 'RAW');

        self::assertSame(3, substr_count($html, 'class="taxmod-file-dialog-row'));
        self::assertSame(1, substr_count($html, 'taxmod-file-dialog-head'));
        self::assertSame(9, substr_count($html, 'class="taxmod-file-dialog-cell"'));
        self::assertStringContainsString('<span class="taxmod-file-dialog-cell">595-NE555P</span><span class="taxmod-file-dialog-cell">NE555P</span><span class="taxmod-file-dialog-cell">4</span>', $html);
        self::assertStringContainsString('<span class="taxmod-file-dialog-cell"></span><span class="taxmod-file-dialog-cell">1N4148</span>', $html);
        self::assertStringContainsString('id="cart-7-table" checked', $html);
        self::assertStringContainsString('id="cart-7-raw"', $html);
        self::assertStringContainsString('<span class="taxmod-file-dialog-raw">Mouser No,Manufacturer Part Number,Quantity', $html);
    }

    #[Test]
    public function a_reichelt_cart_without_head_has_no_head_row_and_its_quotes_read(): void
    {
        $html = FileViewMarkup::body('c', "\"NE 555 DIP\";\"4\";\"\"\r\n", false, 'Tabelle', 'RAW');

        self::assertStringNotContainsString('taxmod-file-dialog-head', $html);
        self::assertStringContainsString('<span class="taxmod-file-dialog-cell">NE 555 DIP</span><span class="taxmod-file-dialog-cell">4</span>', $html);
        self::assertStringContainsString('&quot;NE 555 DIP&quot;', $html);
    }

    #[Test]
    public function a_quick_order_list_with_spaces_is_raw_only(): void
    {
        $html = FileViewMarkup::body('c', "C1234 10\nC99 2\n", false, 'Tabelle', 'RAW');

        self::assertStringNotContainsString('type="radio"', $html);
        self::assertStringNotContainsString('taxmod-file-dialog-table', $html);
        self::assertStringContainsString("C1234 10\nC99 2", $html);
    }

    #[Test]
    public function the_body_holds_no_block_element_so_it_survives_inside_a_paragraph(): void
    {
        foreach ([self::MOUSER, "a b\n", ''] as $text) {
            self::assertDoesNotMatchRegularExpression('#<(p|div|pre|table|tr|td|th|ul|ol|li|h[1-6]|section)[\s>]#i', FileViewMarkup::body('c', $text, true, 'Tabelle', 'RAW'));
        }
    }

    #[Test]
    public function cell_text_is_escaped(): void
    {
        self::assertStringContainsString('&lt;b&gt;', FileViewMarkup::body('c', "<b>;x\n", false, 'T', 'R'));
    }
}
