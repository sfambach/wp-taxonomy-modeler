<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\TestCase;
use Taxmod\Core\Scan\ScanEngine;
use Taxmod\Core\Scan\ScanReader;
use Taxmod\Core\Scan\ScanReading;

final class ScanEngineTest extends TestCase
{
    private function engine(array $more = []): ScanEngine
    {
        return ScanEngine::with(['M', 'O', 'K'], $more);
    }

    public function testLabelCodeNamesARecord(): void
    {
        $r = $this->engine()->read('M-123');
        self::assertSame('label', $r->format);
        self::assertSame(123, $r->record);
        self::assertTrue($r->namesARecord());
    }

    public function testBareNumberIsText(): void
    {
        $r = $this->engine()->read('100');
        self::assertSame('text', $r->format);
        self::assertSame(['100'], $r->identifiers);
    }

    public function testEan(): void
    {
        $r = $this->engine()->read('4006381333931');
        self::assertSame('gtin', $r->format);
        self::assertSame(['4006381333931'], $r->identifiers);
    }

    public function testMouserDataMatrix(): void
    {
        $raw = "[)>\x1E06\x1DK12345678\x1D14K001\x1D1PBC547BTA\x1DQ100\x1D11K012345\x1D4LCN\x1DE\x1E\x04";
        $r = $this->engine()->read($raw);
        self::assertSame('iso15434', $r->format);
        self::assertSame(['BC547BTA'], $r->identifiers);
        self::assertSame('100', $r->quantity);
        self::assertSame('12345678', $r->order);
    }

    public function testDigiKeyDataMatrixWithPipes(): void
    {
        $r = $this->engine()->read('[)>06|P296-1173-1-ND|1PSN74HC595N|30P296-1173-1-ND|K|1K12345|10K67890|Q25');
        self::assertSame(['SN74HC595N', '296-1173-1-ND'], $r->identifiers);
        self::assertSame('25', $r->quantity);
    }

    public function testDataMatrixFromTheCameraWithPipes(): void
    {
        $r = $this->engine()->read('[)>|06|K12345678|1PBC547BTA|Q100');
        self::assertSame(['BC547BTA'], $r->identifiers);
    }

    public function testLcscQr(): void
    {
        $r = $this->engine()->read('{pbn:PICK2312010001,on:SO2312010001,pc:C2040,pm:RP2040,qty:10,mc:,cc:1,pdi:0,hp:0}');
        self::assertSame('lcsc', $r->format);
        self::assertSame(['RP2040', 'C2040'], $r->identifiers);
        self::assertSame('10', $r->quantity);
        self::assertSame('SO2312010001', $r->order);
    }

    public function testModuleReaderIsAskedBeforeDistributors(): void
    {
        $mine = new class () implements ScanReader {
            public function read(string $raw): ?ScanReading
            {
                return str_starts_with($raw, '[)>') ? new ScanReading('mine', identifiers: ['x']) : null;
            }
        };
        self::assertSame('mine', $this->engine([$mine])->read("[)>\x1E06\x1D1PX")->format);
    }

    public function testUnknownIsTrimmedText(): void
    {
        $r = $this->engine()->read("  NE555P\r\n");
        self::assertSame('text', $r->format);
        self::assertSame(['NE555P'], $r->identifiers);
        self::assertSame([], $this->engine()->read('   ')->identifiers);
    }
}
