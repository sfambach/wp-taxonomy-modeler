<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\TestCase;
use Taxmod\Core\Code\QrCode;
use Taxmod\Core\Code\ReedSolomon;

/**
 * The QR code the record head shows (picture upload, Stefan 2026-12-28) and the labels print — moved from the label module.
 * That it scans is shown in the browser by scripts/dev/picture-upload-check.js with the vendored ZXing decoder.
 */
final class QrCodeTest extends TestCase
{
    public function testAShortCodeIsVersionOne(): void
    {
        $qr = QrCode::encode('M-45704');

        self::assertSame(21, $qr->width());
        self::assertSame(21, $qr->height());
        self::assertSame(4, $qr->quietModules());
    }

    public function testALinkToTheUploadPageFitsAndGrowsTheVersion(): void
    {
        $qr = QrCode::encode('https://www.fambach.net/wp-admin/admin.php?page=taxmod-picture&taxmod_open_record=149000108057');

        self::assertGreaterThan(21, $qr->width());
        self::assertSame(0, ($qr->width() - 17) % 4, 'a QR side is 17 + 4 × version');
    }

    public function testTheFinderPatternsStandInThreeCorners(): void
    {
        $qr   = QrCode::encode('M-1');
        $last = $qr->width() - 1;

        foreach ([[0, 0], [$last - 6, 0], [0, $last - 6]] as [$x, $y]) {
            self::assertTrue($qr->isDark($x, $y), 'outer ring');
            self::assertFalse($qr->isDark($x + 1, $y + 1), 'light ring');
            self::assertTrue($qr->isDark($x + 3, $y + 3), 'centre');
        }
    }

    public function testTheGeneratorOfDegreeSevenIsTheStandardsOne(): void
    {
        // ISO/IEC 18004 Annex A: degree 7 — α^0, α^87, α^229, α^146, α^149, α^238, α^102, α^21 as integers.
        self::assertSame([127, 122, 154, 164, 11, 68, 117], ReedSolomon::generator(7));
    }

    public function testATooLongTextIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        QrCode::encode(str_repeat('x', 400));
    }
}
