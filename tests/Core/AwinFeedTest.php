<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\TestCase;
use Taxmod\Core\Import\AwinFeed;
use Taxmod\Core\Import\AwinFeedError;

/** The fixture follows Awin's standard feed columns (synthetic, shaped like Reichelt's; a real feed may name fewer or more). */
final class AwinFeedTest extends TestCase
{
    /** @return resource the slim list of the fixture */
    private static function slim(string $file = 'feed.csv', ?int &$count = null)
    {
        $in  = gzopen(__DIR__ . '/fixtures/awin/' . $file, 'rb');
        $out = fopen('php://memory', 'w+b');
        self::assertNotFalse($in);
        self::assertNotFalse($out);
        $count = AwinFeed::slim($in, $out);
        rewind($out);

        return $out;
    }

    public function testOnlyAwinsFeedDownloadIsAccepted(): void
    {
        self::assertTrue(AwinFeed::isFeedUrl('https://productdata.awin.com/datafeed/download/apikey/abc/language/de/fid/123/format/csv/compression/gzip/'));
        self::assertFalse(AwinFeed::isFeedUrl('http://productdata.awin.com/datafeed/download/apikey/abc/'));
        self::assertFalse(AwinFeed::isFeedUrl('https://www.reichelt.de/datafeed/x'));
        self::assertFalse(AwinFeed::isFeedUrl('https://productdata.awin.com.evil.example/datafeed/'));
        self::assertFalse(AwinFeed::isFeedUrl(''));
    }

    public function testTheSlimListKeepsArticlesWithNumberAndPriceOnly(): void
    {
        $slim  = self::slim(count: $count);
        $lines = array_filter(explode("\n", (string) stream_get_contents($slim)));

        self::assertSame(3, $count);
        self::assertCount(3, $lines);
        self::assertSame("BC 547C\tBC547C\t4016138015117\tDIOTEC\tBipolartransistor, NPN, 45V, 0,1A, 0,5W, TO-92\t0.05\tEUR\t12500\t1\thttps://www.reichelt.de/bc-547c-p5003.html", array_values($lines)[0]);
    }

    public function testTheSlimListReadsGzipAndSemicolons(): void
    {
        $semi  = "merchant_product_id;product_name;search_price;currency\nBC 547C;Transistor NPN;\"0,05\";EUR\n";
        $file  = tempnam(sys_get_temp_dir(), 'awin');
        file_put_contents($file, gzencode($semi));
        $in  = gzopen($file, 'rb');
        $out = fopen('php://memory', 'w+b');

        self::assertSame(1, AwinFeed::slim($in, $out));
        rewind($out);
        self::assertSame(0.05, AwinFeed::search($out, 'BC547C', 'Reichelt')[0]['breaks'][0][1]);
        unlink($file);
    }

    public function testAFeedWithoutPriceIsRefused(): void
    {
        $in  = fopen('php://memory', 'w+b');
        $out = fopen('php://memory', 'w+b');
        fwrite($in, "merchant_product_id,product_name\nA,B\n");
        rewind($in);

        $this->expectException(AwinFeedError::class);
        $this->expectExceptionMessage('search_price');
        AwinFeed::slim($in, $out);
    }

    public function testTheExactNumberComesFirstWhetherReicheltsMakersOrTheEan(): void
    {
        foreach (['BC547C', 'bc 547c', 'BC-547C', '4016138015117'] as $query) {
            $offers = AwinFeed::search(self::slim(), $query, 'Reichelt');
            self::assertSame('BC 547C', $offers[0]['number'], $query);
        }

        $offer = AwinFeed::search(self::slim(), 'BC547C', 'Reichelt')[0];
        self::assertSame(['Reichelt', 'DIOTEC', 'BC547C', 12500, [[1, 0.05]], 'EUR', 1, 1, 'Awin', 'https://www.reichelt.de/bc-547c-p5003.html'],
            [$offer['merchant'], $offer['maker'], $offer['maker_number'], $offer['stock'], $offer['breaks'], $offer['currency'], $offer['min'], $offer['mult'], $offer['via'], $offer['url']]);
    }

    public function testNameWordsFindLooseHitsAfterTheExactOnes(): void
    {
        self::assertSame(['LM 317 T'], array_column(AwinFeed::search(self::slim(), 'spannungsregler to-220', 'Reichelt'), 'number'));
        self::assertSame([], AwinFeed::search(self::slim(), 'NE555', 'Reichelt'));
    }

    public function testStockOnlyWhenTheFeedKnowsIt(): void
    {
        self::assertSame(0, AwinFeed::search(self::slim(), 'LM317T', 'Reichelt')[0]['stock']);
        self::assertArrayNotHasKey('stock', AwinFeed::search(self::slim(), '1N4148', 'Reichelt')[0]);
    }

    public function testTheOffersGoOutUnderTheShopsName(): void
    {
        self::assertSame('Conrad', AwinFeed::search(self::slim(), 'BC547C', 'Conrad')[0]['merchant']);
    }

    public function testAnEmptyQueryIsRefused(): void
    {
        $this->expectException(AwinFeedError::class);
        AwinFeed::search(self::slim(), '  ', 'Reichelt');
    }
}
