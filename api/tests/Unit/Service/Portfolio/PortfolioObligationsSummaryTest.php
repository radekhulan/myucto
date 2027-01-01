<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Portfolio;

use MyInvoice\Service\Portfolio\PortfolioObligationsService;
use PHPUnit\Framework\TestCase;

final class PortfolioObligationsSummaryTest extends TestCase
{
    public function testWatchedCompanyReportsEveryMissingPeriodAndPrefersTheMissingOne(): void
    {
        $summary = PortfolioObligationsService::summarize([
            $this->period('2026-09', -60, ['source_status' => 'generated']),
            $this->period('2026-10', -30),
            $this->period('2026-11', 25),
        ], true);

        self::assertSame(['missing', '2026-10-01', 2], [$summary['state'], $summary['period']['start'], $summary['overdue']]);
    }

    public function testGeneratedXmlWithoutConfirmationIsNotMissing(): void
    {
        self::assertSame('unconfirmed', PortfolioObligationsService::summarize([$this->period('2026-10', -5, ['source_status' => 'generated'])], true)['state']);
        self::assertSame('missing', PortfolioObligationsService::summarize([$this->period('2026-10', -5, ['source_status' => 'rejected'])], true)['state']);
    }

    /** Kancelář, která dosud podávala v jiném programu, nesmí vidět stovky falešných restů. */
    public function testCompanyWithoutOwnFilingIsUntrackedUntilTheDateIsSet(): void
    {
        $old = [$this->period('2026-10', -30, ['payment' => $this->payment('unpaid')])];
        $summary = PortfolioObligationsService::summarize($old, false);
        self::assertSame('untracked', $summary['state']);
        self::assertNull($summary['unpaid']);

        $filed = PortfolioObligationsService::summarize([$this->period('2026-09', -60, ['completed' => true, 'source_status' => 'submitted']), ...$old], false);
        self::assertSame(['missing', 1], [$filed['state'], $filed['overdue']]);
        self::assertSame(1000.0, $filed['unpaid']['amount']);
    }

    public function testPeriodsBeforeTheWatchDateAreIgnored(): void
    {
        $summary = PortfolioObligationsService::summarize([
            $this->period('2026-10', -30, ['watched' => false]),
            $this->period('2026-12', 24),
        ], true);
        self::assertSame(['planned', '2026-12-01', 0], [$summary['state'], $summary['period']['start'], $summary['overdue']]);
    }

    public function testNearDeadlineWinsOverTheLastFiledPeriodButADistantOneDoesNot(): void
    {
        $done = $this->period('2026-11', -4, ['completed' => true, 'source_status' => 'accepted']);
        self::assertSame('soon', PortfolioObligationsService::summarize([$done, $this->period('2026-12', 7)], true)['state']);
        self::assertSame('planned', PortfolioObligationsService::summarize([$done, $this->period('2026-12', 24)], true)['state']);
        self::assertSame('done', PortfolioObligationsService::summarize([$done, $this->period('2026-12', 80)], true)['state']);
        self::assertNull(PortfolioObligationsService::summarize([], true));
    }

    private function period(string $month, int $days, array $extra = []): array
    {
        return $extra + [
            'start' => $month . '-01', 'end' => $month . '-28', 'cadence' => 'monthly', 'deadline' => '2027-01-01', 'days_until_deadline' => $days,
            'completed' => false, 'source_status' => null, 'manual_status' => null, 'payment' => null, 'watched' => true,
        ];
    }

    private function payment(string $status): array
    {
        return ['status' => $status, 'amount' => 1500.0, 'paid_amount' => 500.0, 'due_on' => '2026-11-25', 'link' => '/x'];
    }
}
