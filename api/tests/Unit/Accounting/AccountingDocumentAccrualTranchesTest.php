<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Accounting;

use MyInvoice\Service\Accounting\AccountingDocument\DocumentAccruals;
use PHPUnit\Framework\TestCase;

/**
 * Rozpad základu časového rozlišení po účetních obdobích na straně „Účetní doklad":
 * tranše se sečtou přesně na základ, první nese i dny před datem dokladu a za posledním
 * založeným obdobím se pokračuje ročními obdobími.
 */
final class AccountingDocumentAccrualTranchesTest extends TestCase
{
    private const PERIODS = [
        ['id' => 7, 'starts_on' => '2099-07-01', 'ends_on' => '2100-06-30'],
        ['id' => 8, 'starts_on' => '2100-07-01', 'ends_on' => '2101-06-30'],
    ];

    public function testFollowsBusinessYearsAndContinuesPastLastPeriod(): void
    {
        $origin = DocumentAccruals::periodOf(self::PERIODS, '2099-08-15');
        self::assertSame(7, $origin['id']);

        $t = DocumentAccruals::tranches(1000.0, '2100-01-01', '2101-12-31', self::PERIODS, $origin);

        self::assertSame(['2099-07-01', '2100-07-01', '2101-07-01'], array_column($t, 'starts_on'));
        self::assertSame([7, 8, null], array_column($t, 'period_id'));
        self::assertSame([null, 7, 8], array_column($t, 'prior_period_id'));
        self::assertSame('2102-06-30', $t[2]['ends_on']);
        self::assertSame(1000.0, round(array_sum(array_column($t, 'amount')), 2));
        // 1. 1.–30. 6. 2100 = 181 dnů z 730.
        self::assertSame(247.95, $t[0]['amount']);
    }

    public function testDaysBeforeDocumentDateFallIntoOriginPeriod(): void
    {
        $origin = DocumentAccruals::periodOf([], '2099-10-06');
        self::assertSame(['id' => null, 'starts_on' => '2099-01-01', 'ends_on' => '2099-12-31'], $origin);

        $t = DocumentAccruals::tranches(310.0, '2099-08-01', '2099-12-31', [], $origin);
        self::assertSame(
            [['amount' => 310.0, 'origin' => true]],
            array_map(static fn (array $r): array => ['amount' => $r['amount'], 'origin' => $r['origin']], $t),
        );
    }

    /** Řádek z více účtů se rozpadá po účtech a sčítá, jako je uzávěrka odkládá a zaokrouhluje. */
    public function testPartsAreRoundedPerAccountLikeClosing(): void
    {
        $origin = DocumentAccruals::periodOf([], '2091-07-01');
        // 1. 7.–31. 12. 2091 = 184 dnů z 366: 2,00 Kč ze součtu dá 1,01, po účtech 0,50 + 0,50.
        self::assertSame(1.01, DocumentAccruals::tranches(2.0, '2091-07-01', '2092-06-30', [], $origin)[0]['amount']);
        $t = DocumentAccruals::trancheSum([1.0, 1.0], '2091-07-01', '2092-06-30', [], $origin);
        self::assertSame([1.0, 1.0], array_column($t, 'amount'));
        self::assertSame([true, false], array_column($t, 'origin'));
        self::assertSame(['2091-01-01', '2092-01-01'], array_column($t, 'starts_on'));
    }
}
