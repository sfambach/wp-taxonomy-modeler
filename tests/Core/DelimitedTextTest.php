<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Listing\DelimitedText;

/** The file dialog shows a CSV as a table and anything else raw (Stefan 07.12.). */
final class DelimitedTextTest extends TestCase
{
    #[Test]
    public function a_semicolon_file_with_quotes_and_bom_is_a_table(): void
    {
        $read = DelimitedText::read("\xEF\xBB\xBF\"C1234\";\"10\";\"\"\r\n\"C99\";\"2\";\"\"\r\n");

        self::assertTrue($read->isTable());
        self::assertSame(';', $read->separator);
        self::assertSame([['C1234', '10', ''], ['C99', '2', '']], $read->rows);
        self::assertSame(3, $read->width());
    }

    #[Test]
    public function the_separator_is_the_one_the_first_line_holds_most_of_outside_quotes(): void
    {
        $read = DelimitedText::read("Nr,Menge,Bezeichnung\n595-NE555P,4,\"Timer; DIP-8\"\n");

        self::assertSame(',', $read->separator);
        self::assertSame(['595-NE555P', '4', 'Timer; DIP-8'], $read->rows[1]);
    }

    #[Test]
    public function tabs_count_as_separator(): void
    {
        self::assertSame("\t", DelimitedText::read("a\tb\nc\td")->separator);
    }

    #[Test]
    public function a_text_without_separator_is_no_table(): void
    {
        self::assertFalse(DelimitedText::read("C1234 10\nC99 2")->isTable());
        self::assertFalse(DelimitedText::read('')->isTable());
        self::assertSame(0, DelimitedText::read('')->width());
    }

    #[Test]
    public function rows_of_different_length_report_the_widest(): void
    {
        self::assertSame(3, DelimitedText::read("a;b\nc;d;e")->width());
    }
}
