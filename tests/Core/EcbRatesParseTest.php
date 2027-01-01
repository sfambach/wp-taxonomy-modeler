<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\TestCase;
use Taxmod\Core\Service\ReferenceCurrency;
use Taxmod\WordPress\Currency\EcbRates;

final class EcbRatesParseTest extends TestCase
{
    public function testColumnsAreFoundByTheirHeader(): void
    {
        $csv = "KEY,FREQ,CURRENCY,CURRENCY_DENOM,EXR_TYPE,EXR_SUFFIX,TIME_PERIOD,OBS_VALUE,OBS_STATUS\r\n"
            . "EXR.D.USD.EUR.SP00.A,D,USD,EUR,SP00,A,2026-09-18,1.1634,A\r\n"
            . "EXR.D.USD.EUR.SP00.A,D,USD,EUR,SP00,A,2026-09-21,NaN,M\r\n";

        self::assertSame([['currency' => 'USD', 'day' => '2026-09-18', 'quote' => '1.1634']], EcbRates::parse($csv));
        self::assertSame([], EcbRates::parse("no,header\n1,2"));
    }

    public function testTheReferenceAmountIsTheAmountDividedByTheQuote(): void
    {
        self::assertSame('19.16', ReferenceCurrency::converted('22.29', '1.1634'));
        self::assertNull(ReferenceCurrency::converted('22.29', '0'));
    }

    public function testTheSameDayAnswersWithItsOwnDay(): void
    {
        $row = ['day' => '2027-01-04', 'quote' => '1.045000'];

        self::assertTrue(EcbRates::nearEnough($row, '2027-01-04'));
        self::assertSame(['quote' => '1.045', 'day' => '2027-01-04'], EcbRates::answer($row));
    }

    public function testAWeekendAnswersWithFridaysRateAndDay(): void
    {
        $friday = ['day' => '2027-01-08', 'quote' => '1.0512'];

        self::assertTrue(EcbRates::nearEnough($friday, '2027-01-10'));
        self::assertSame(['quote' => '1.0512', 'day' => '2027-01-08'], EcbRates::answer($friday));
        self::assertFalse(EcbRates::nearEnough(['day' => '2026-10-29', 'quote' => '1.08'], '2027-01-01'), 'an old row asks the ECB again');
    }

    public function testWithoutARateThereIsNoAnswer(): void
    {
        self::assertFalse(EcbRates::nearEnough(null, '2027-01-01'));
        self::assertNull(EcbRates::answer(null));
    }
}
