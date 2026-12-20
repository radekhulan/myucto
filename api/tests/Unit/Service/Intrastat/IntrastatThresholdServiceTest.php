<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Intrastat;

use MyInvoice\Repository\IntrastatDataSource;
use MyInvoice\Service\Intrastat\IntrastatInputException;
use MyInvoice\Service\Intrastat\IntrastatThresholdService;
use PHPUnit\Framework\TestCase;

final class IntrastatThresholdServiceTest extends TestCase
{
    public function testBelowThresholdCreatesNoObligation(): void
    {
        $status = $this->service([
            2027 => [$this->total(3, 4_000_000), $this->total(6, 5_000_000)],
        ])->status(7, 2027, 'dispatch');

        self::assertSame('none', $status['obligation']);
        self::assertNull($status['obligation_from_month']);
        self::assertNull($status['reached_month']);
        self::assertSame(9_000_000, $status['total_czk']);
        self::assertSame(15_000_000, $status['reporting_threshold_czk']);
        self::assertSame(9_000_000, $status['months'][11]['cumulative_czk']);
        self::assertFalse($status['simplified']['possible']);
    }

    public function testObligationStartsInMonthWhenThresholdIsReachedExactly(): void
    {
        $status = $this->service([
            2027 => [$this->total(2, 10_000_000), $this->total(5, 5_000_000), $this->total(9, 1_000_000)],
        ])->status(7, 2027, 'arrival');

        self::assertSame('from_month', $status['obligation']);
        self::assertSame(5, $status['obligation_from_month']);
        self::assertSame(5, $status['reached_month']);
        self::assertTrue($status['simplified']['possible']);
        self::assertSame('2027-05', $status['simplified']['filing_period']);
        self::assertNull($status['simplified']['full_reporting_from_month']);
    }

    public function testThresholdReachedInPreviousYearKeepsObligationForWholeYear(): void
    {
        $status = $this->service([
            2026 => [$this->total(11, 16_000_000)],
            2027 => [$this->total(1, 100_000)],
        ])->status(7, 2027, 'dispatch');

        self::assertSame('whole_year', $status['obligation']);
        self::assertSame(1, $status['obligation_from_month']);
        self::assertSame(11, $status['previous_year']['reached_month']);
        self::assertTrue($status['simplified']['possible']);
        self::assertSame('2027-01', $status['simplified']['filing_period']);
    }

    public function testSimplifiedReportingEndsInMonthWhenLimitIsExceeded(): void
    {
        $status = $this->service([
            2027 => [$this->total(3, 20_000_000), $this->total(8, 10_000_000), $this->total(10, 1)],
        ])->status(7, 2027, 'dispatch');

        self::assertSame(3, $status['obligation_from_month']);
        self::assertTrue($status['simplified']['possible']);
        self::assertSame(10, $status['simplified']['full_reporting_from_month']);

        $overLimitAtStart = $this->service([
            2027 => [$this->total(3, 31_000_000)],
        ])->status(7, 2027, 'dispatch');
        self::assertFalse($overLimitAtStart['simplified']['possible']);
        self::assertSame(['current_year_over_limit'], $overLimitAtStart['simplified']['reasons']);
    }

    public function testPreviousYearOverLimitBlocksSimplifiedReporting(): void
    {
        $status = $this->service([
            2026 => [$this->total(6, 31_000_000)],
        ])->status(7, 2027, 'arrival');

        self::assertSame('whole_year', $status['obligation']);
        self::assertFalse($status['simplified']['possible']);
        self::assertSame(['previous_year_over_limit'], $status['simplified']['reasons']);
    }

    public function testExcludedGoodsFollowTheYearOfTheList(): void
    {
        // 02013010 je v ZJEDVYK až od 1. 1. 2027 (sdělení ČSÚ č. 260/2026 Sb.).
        $in2027 = $this->service([
            2027 => [$this->total(4, 16_000_000, '84137021'), $this->total(4, 1_000, '02013010')],
        ])->status(7, 2027, 'arrival');
        self::assertFalse($in2027['simplified']['possible']);
        self::assertSame(['current_year_excluded_goods'], $in2027['simplified']['reasons']);
        self::assertSame('02013010', $in2027['simplified']['excluded_goods'][0]['code']);

        $in2026 = $this->service([
            2026 => [$this->total(4, 16_000_000, '84137021'), $this->total(4, 1_000, '02013010')],
        ])->status(7, 2026, 'arrival');
        self::assertTrue($in2026['simplified']['possible']);

        $laterInYear = $this->service([
            2027 => [$this->total(4, 16_000_000, '84137021'), $this->total(7, 1_000, '02013010')],
        ])->status(7, 2027, 'arrival');
        self::assertTrue($laterInYear['simplified']['possible']);
        self::assertSame(7, $laterInYear['simplified']['full_reporting_from_month']);
    }

    public function testCountsOnlyIntraEuPartnersAndReportsIncompleteRows(): void
    {
        $status = $this->service([
            2027 => [
                $this->total(2, 14_000_000, country: 'CZ'),
                $this->total(2, 14_000_000, country: 'US'),
                $this->total(2, 500_000, country: 'XI'),
                $this->total(3, 900_000, country: '', lines: 2),
                $this->total(3, 100_000, incomplete: 1),
            ],
        ])->status(7, 2027, 'dispatch');

        self::assertSame(600_000, $status['total_czk']);
        self::assertSame('none', $status['obligation']);
        self::assertSame(3, $status['incomplete_rows']);
        self::assertContains('threshold_incomplete_rows', array_column($status['warnings'], 'code'));
    }

    public function testUnknownYearIsNotGuessed(): void
    {
        $status = $this->service([2028 => [$this->total(1, 20_000_000)]])->status(7, 2028, 'dispatch');

        self::assertSame('unknown', $status['obligation']);
        self::assertNull($status['reporting_threshold_czk']);
        self::assertNull($status['simplified']['possible']);
        self::assertContains('threshold_unknown', array_column($status['warnings'], 'code'));
    }

    public function testRejectsUnknownDirection(): void
    {
        $this->expectException(IntrastatInputException::class);
        $this->service([])->status(7, 2027, 'transit');
    }

    /** @param array<int, list<array<string,mixed>>> $byYear */
    private function service(array $byYear): IntrastatThresholdService
    {
        return new IntrastatThresholdService(new class ($byYear) implements IntrastatDataSource {
            public function __construct(private readonly array $byYear) {}
            public function declarant(int $supplierId): ?array
            {
                return ['vat_id' => 'CZ12345678', 'country_iso2' => 'CZ'];
            }
            public function euCountryCodes(): array
            {
                return ['CZ', 'DE', 'SK'];
            }
            public function movementRows(int $supplierId, string $from, string $toExclusive, string $direction): array
            {
                return [];
            }
            public function monthlyTotals(int $supplierId, string $from, string $toExclusive, string $direction): array
            {
                return $this->byYear[(int) substr($from, 0, 4)] ?? [];
            }
        });
    }

    /** @return array{month:int,cn8_code:?string,partner_country:string,line_count:int,incomplete_count:int,value_czk:int} */
    private function total(
        int $month,
        int $value,
        ?string $cn8 = '84137021',
        string $country = 'SK',
        int $lines = 1,
        int $incomplete = 0,
    ): array {
        return [
            'month' => $month,
            'cn8_code' => $cn8,
            'partner_country' => $country,
            'line_count' => $lines,
            'incomplete_count' => $incomplete,
            'value_czk' => $value,
        ];
    }
}
