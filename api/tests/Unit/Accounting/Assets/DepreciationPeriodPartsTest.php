<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Accounting\Assets;

use MyInvoice\Service\Accounting\Assets\DepreciationContext;
use MyInvoice\Service\Accounting\Assets\Strategy\AccountingByTaxStrategy;
use MyInvoice\Service\Accounting\Assets\Strategy\AccountingStraightLineStrategy;
use MyInvoice\Service\Accounting\Assets\Strategy\TaxAcceleratedStrategy;
use MyInvoice\Service\Accounting\Assets\Strategy\TaxStraightLineStrategy;
use MyInvoice\Service\Accounting\FiscalCalendar;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Odpisy majetku 100 000 Kč ve 2. odpisové skupině při změně účetního roku a vstupu do likvidace, spočítané ručně podle
 * § 31 (11 %, 22,25 %), § 32 (koeficienty 5 a 6) a § 26 odst. 6 a 7 ZDP.
 */
final class DepreciationPeriodPartsTest extends TestCase
{
    private const PERIODS = [
        'zkrácené' => [[2024, '2024-01-01', '2024-12-31'], [2025, '2025-01-01', '2025-12-31'], [2026, '2026-01-01', '2026-06-30'], [20262, '2026-07-01', '2027-06-30']],
        '18 měsíců' => [[2024, '2024-01-01', '2024-12-31'], [2025, '2025-01-01', '2025-12-31'], [2026, '2026-01-01', '2027-06-30'], [2027, '2027-07-01', '2028-06-30']],
        'likvidace 2. ledna' => [[2024, '2024-01-01', '2024-12-31'], [2025, '2025-01-01', '2025-12-31'], [2026, '2026-01-01', '2026-01-01'], [20262, '2026-01-02', '2026-12-31']],
        'likvidace' => [[2024, '2024-01-01', '2024-12-31'], [2025, '2025-01-01', '2025-12-31'], [2026, '2026-01-01', '2026-04-14'], [20262, '2026-04-15', '2026-12-31']],
    ];

    /** @param array<int,int> $expected */
    #[TestWith(['zkrácené', [2024 => 11000, 2025 => 22250, 2026 => 11125, 20262 => 22250, 2027 => 22250, 2028 => 11125]])]
    #[TestWith(['18 měsíců', [2024 => 11000, 2025 => 22250, 2026 => 22250, 2027 => 22250, 2028 => 22250]])]
    #[TestWith(['likvidace', [2024 => 11000, 2025 => 22250, 2026 => 11125, 20262 => 11125, 2027 => 22250, 2028 => 22250]])]
    public function testStraightLine(string $history, array $expected): void
    {
        self::assertSame($expected, $this->amounts((new TaxStraightLineStrategy())->plan($this->context($history))));
        self::assertSame($expected, $this->amounts((new AccountingByTaxStrategy(new TaxStraightLineStrategy()))->plan($this->context($history))));
    }

    /**
     * 100 000 / 5 = 20 000; 2 × 80 000 / (6 − 1) = 32 000; celý rok 2026 by byl 2 × 48 000 / (6 − 2) = 24 000.
     *
     * @param array<int,int> $expected
     */
    #[TestWith(['zkrácené', [2024 => 20000, 2025 => 32000, 2026 => 12000, 20262 => 24000, 2027 => 12000]])]
    #[TestWith(['18 měsíců', [2024 => 20000, 2025 => 32000, 2026 => 24000, 2027 => 16000, 2028 => 8000]])]
    #[TestWith(['likvidace', [2024 => 20000, 2025 => 32000, 2026 => 12000, 20262 => 12000, 2027 => 16000, 2028 => 8000]])]
    public function testAccelerated(string $history, array $expected): void
    {
        self::assertSame($expected, $this->amounts((new TaxAcceleratedStrategy())->plan($this->context($history))));
    }

    /**
     * Zařazení v krátkém období před změnou roku: plný odpis prvního roku s poznámkou, pokyn D-59 k tomu nic nestanoví.
     * Zařazení před vstupem do likvidace: majetek je v evidenci až na konci zdaňovacího období, tedy v části po vstupu.
     */
    public function testAssetPutIntoUseInShortenedPeriod(): void
    {
        $change = (new TaxStraightLineStrategy())->plan($this->context('zkrácené', '2026-03-10'));
        self::assertSame([2026 => 11000, 20262 => 22250, 2027 => 22250, 2028 => 22250, 2029 => 22250], $this->amounts($change));
        self::assertSame(TaxStraightLineStrategy::TRANSITIONAL_NOTE, $change[0]['note']);
        self::assertSame([2026 => 20000, 20262 => 32000, 2027 => 24000, 2028 => 16000, 2029 => 8000],
            $this->amounts((new TaxAcceleratedStrategy())->plan($this->context('zkrácené', '2026-03-10'))));

        $liquidation = [2026 => 0, 20262 => 11000, 2027 => 22250, 2028 => 22250, 2029 => 22250, 2030 => 22250];
        self::assertSame($liquidation, $this->amounts((new TaxStraightLineStrategy())->plan($this->context('likvidace', '2026-03-10'))));
        self::assertSame(array_diff_key($liquidation, [2026 => 0]), $this->amounts((new TaxStraightLineStrategy())->plan($this->context('likvidace', '2026-05-10'))));
    }

    /**
     * Polovina ročního odpisu při vyřazení (§ 26 odst. 7 písm. a)) jen jednou za zdaňovací období.
     *
     * @param array<int,int> $expected
     */
    #[TestWith(['likvidace', '2024-05-01', '2026-02-10', [2024 => 11000, 2025 => 22250, 2026 => 11125]])]
    #[TestWith(['likvidace', '2024-05-01', '2026-08-10', [2024 => 11000, 2025 => 22250, 2026 => 11125, 20262 => 0]])]
    #[TestWith(['likvidace', '2026-02-01', '2026-08-10', [2026 => 0, 20262 => 0]])]
    #[TestWith(['zkrácené', '2024-05-01', '2026-02-10', [2024 => 11000, 2025 => 22250, 2026 => 11125]])]
    #[TestWith(['zkrácené', '2024-05-01', '2026-08-10', [2024 => 11000, 2025 => 22250, 2026 => 11125, 20262 => 11125]])]
    public function testDisposal(string $history, string $inUse, string $disposed, array $expected): void
    {
        self::assertSame($expected, $this->amounts((new TaxStraightLineStrategy())->plan($this->context($history, $inUse, $disposed))));
    }

    /** Potvrzený řádek první části roku nezmění odpis druhé. */
    public function testConfirmedFirstPartKeepsTheSecond(): void
    {
        foreach ([[new TaxStraightLineStrategy(), [11000, 22250, 11125], 11125], [new TaxAcceleratedStrategy(), [20000, 32000, 12000], 12000]] as [$strategy, $done, $next]) {
            $confirmed = array_map(static fn (int $year, int $amount): array => ['fiscal_year' => $year, 'kind' => 'tax', 'amount' => (float) $amount,
                'full_amount' => (float) $amount, 'is_paused' => false, 'is_half' => $year === 2026], [2024, 2025, 2026], $done);
            self::assertEquals($next, $strategy->yearRow($this->context('likvidace', confirmed: $confirmed), 20262)['amount'] ?? null);
        }
    }

    /** Účetní měsíční odpis: žádný měsíc nechybí ani není dvakrát, měsíc vstupu do likvidace patří části po vstupu. */
    public function testMonthlyAccountingDepreciationLosesNoMonth(): void
    {
        $plan = fn (string $history): array => $this->amounts((new AccountingStraightLineStrategy())->plan($this->context($history, '2024-12-10', price: 60000.0)));
        self::assertSame([2025 => 12000, 2026 => 3000, 20262 => 9000, 2027 => 12000, 2028 => 12000, 2029 => 12000], $plan('likvidace'));
        self::assertSame([2025 => 12000, 2026 => 6000, 20262 => 12000, 2027 => 12000, 2028 => 12000, 2029 => 6000], $plan('zkrácené'));
        self::assertSame([2025 => 12000, 2026 => 18000, 2027 => 12000, 2028 => 12000, 2029 => 6000], $plan('18 měsíců'));
    }

    /** Po potvrzeném roce plán pokračuje částí po vstupu do likvidace i tehdy, když v první části žádný měsíc nekončí. */
    public function testMonthlyAccountingDepreciationContinuesAfterConfirmedYear(): void
    {
        $confirmed = [['fiscal_year' => 2025, 'kind' => 'accounting', 'amount' => 12000.0, 'full_amount' => 12000.0, 'is_paused' => false, 'is_half' => false]];
        $plan = fn (string $history): array => $this->amounts((new AccountingStraightLineStrategy())->plan($this->context($history, '2024-12-10', price: 60000.0, confirmed: $confirmed)));
        self::assertSame([2025 => 12000, 20262 => 12000, 2027 => 12000, 2028 => 12000, 2029 => 12000], $plan('likvidace 2. ledna'));
        self::assertSame([2025 => 12000, 2026 => 3000, 20262 => 9000, 2027 => 12000, 2028 => 12000, 2029 => 12000], $plan('likvidace'));
        self::assertSame([2025 => 12000, 2026 => 6000, 20262 => 12000, 2027 => 12000, 2028 => 12000, 2029 => 6000], $plan('zkrácené'));
    }

    /** @param list<array<string,mixed>> $rows @return array<int,int> */
    private function amounts(array $rows): array
    {
        return array_map(static fn (float $amount): int => (int) round($amount), array_column($rows, 'amount', 'fiscal_year'));
    }

    /** @param list<array<string,mixed>> $confirmed */
    private function context(string $history, string $inUse = '2024-05-01', ?string $disposed = null, float $price = 100000.0, array $confirmed = []): DepreciationContext
    {
        $periods = array_map(static fn (array $p): array => ['fiscal_year' => $p[0], 'starts_on' => $p[1], 'ends_on' => $p[2]], self::PERIODS[$history]);

        return new DepreciationContext($price, 2, 'none', true, false, false, $inUse, $disposed, 60, 0.0, 0, 0.0, 0, 0.0,
            confirmedEntries: $confirmed, calendar: FiscalCalendar::fromPeriods($periods, static fn (): int => 1));
    }
}
