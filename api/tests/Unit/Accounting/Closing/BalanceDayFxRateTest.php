<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Accounting\Closing;

use MyInvoice\Service\Accounting\Closing\BalanceDayFxRate;
use MyInvoice\Service\Accounting\Closing\ClosingException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Kurz ČNB k rozvahovému dni (§ 24 odst. 6 písm. b) ZoÚ): kurz z předchozího
 * pracovního dne platí jen přes víkend a svátky, jinak je zastaralý.
 */
final class BalanceDayFxRateTest extends TestCase
{
    /** @return iterable<string,array{string,string}> */
    public static function expectedDates(): iterable
    {
        yield 'pracovní den' => ['2098-12-31', '2098-12-31'];
        yield 'sobota' => ['2022-12-31', '2022-12-30'];
        yield 'neděle' => ['2023-12-31', '2023-12-29'];
        yield 'Velikonoční pondělí po Velkém pátku' => ['2026-04-06', '2026-04-02'];
        yield 'vánoční svátky' => ['2027-12-26', '2027-12-23'];
    }

    #[DataProvider('expectedDates')]
    public function testExpectedRateDateIsLastCnbWorkingDay(string $asOf, string $expected): void
    {
        self::assertSame($expected, BalanceDayFxRate::expectedRateDate($asOf));
    }

    public function testRateFromLastWorkingDayBeforeWeekendIsNotStale(): void
    {
        self::assertFalse(BalanceDayFxRate::isStale('2022-12-30', '2022-12-31'));
    }

    public function testLastKnownRateBeforeBalanceDayIsStale(): void
    {
        self::assertTrue(BalanceDayFxRate::isStale('2026-12-07', '2026-12-31'));
        self::assertTrue(BalanceDayFxRate::isStale('2098-12-30', '2098-12-31'));
    }

    public function testAnnotateMarksOnlyStaleRates(): void
    {
        $info = BalanceDayFxRate::annotate([
            ['currency' => 'EUR', 'rate' => 25.0, 'rate_date' => '2098-12-31', 'fallback_used' => false],
            ['currency' => 'USD', 'rate' => 21.0, 'rate_date' => '2098-12-15', 'fallback_used' => true],
        ], '2098-12-31');

        self::assertFalse($info[0]['stale']);
        self::assertTrue($info[1]['stale']);
        self::assertSame('2098-12-31', $info[1]['expected_rate_date']);
    }

    public function testRunWithStaleRateRequiresReason(): void
    {
        try {
            BalanceDayFxRate::confirmation([['currency' => 'EUR', 'rate' => 25.0, 'rate_date' => '2026-12-07']], '2026-12-31', null);
            self::fail('Zastaralý kurz bez potvrzení musí být odmítnut.');
        } catch (ClosingException $e) {
            self::assertSame(BalanceDayFxRate::ERROR_CODE, $e->errorCode);
            self::assertSame(422, $e->httpStatus);
            self::assertSame([['currency' => 'EUR', 'rate_date' => '2026-12-07', 'expected_rate_date' => '2026-12-31']], $e->details['rates']);
            self::assertStringContainsString('31. 12. 2026', $e->getMessage());
        }

        $this->expectException(ClosingException::class);
        BalanceDayFxRate::confirmation([['currency' => 'EUR', 'rate' => 25.0, 'rate_date' => '2026-12-07']], '2026-12-31', ' krátké ');
    }

    public function testConfirmedReasonIsReturnedForAudit(): void
    {
        $record = BalanceDayFxRate::confirmation(
            [['currency' => 'EUR', 'rate' => 25.0, 'rate_date' => '2026-12-07']],
            '2026-12-31',
            '  Předběžná uzávěrka pro banku, přecení se znovu po 31. 12.  ',
        );

        self::assertSame('Předběžná uzávěrka pro banku, přecení se znovu po 31. 12.', $record['reason']);
        self::assertSame('2026-12-31', $record['as_of']);
        self::assertSame('EUR', $record['rates'][0]['currency']);
    }

    public function testRateForBalanceDayNeedsNoConfirmation(): void
    {
        self::assertNull(BalanceDayFxRate::confirmation([['currency' => 'EUR', 'rate' => 25.0, 'rate_date' => '2022-12-30']], '2022-12-31', null));
    }
}
