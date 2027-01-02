<?php
declare(strict_types=1);
namespace MyInvoice\Tests\Unit\Nonprofit;

use MyInvoice\Service\Nonprofit\Funding\Work\FundingShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Poměrné rozdělení uznatelné dotace na řádky nákladů (#403), v haléřích. */
final class FundingShareTest extends TestCase
{
    /** 501 (řádky 1 a 2) má limit 18 000, 518 (řádky 3 a 4) je mimo položky. */
    private const array LINES = [1 => ['item' => 0, 'cents' => 1200000], 2 => ['item' => 0, 'cents' => 900000], 3 => ['item' => null, 'cents' => 2000000], 4 => ['item' => null, 'cents' => 900000]];

    #[DataProvider('examples')]
    public function testSharesBudgetItemsBeforeLines(int $cents, array $expected): void
    {
        self::assertSame($expected, FundingShare::lines($cents, [1800000], self::LINES));
        self::assertSame($cents, array_sum($expected));
        self::assertSame($expected, FundingShare::lines($cents, [1800000], array_reverse(self::LINES, true)), 'Na pořadí čtení řádků nezáleží.');
    }

    public static function examples(): array
    {
        return [
            'uznatelné 47 000' => [4700000, [1 => 1028571, 2 => 771429, 3 => 2000000, 4 => 900000]],
            'uznatelné 45 000' => [4500000, [1 => 984802, 2 => 738602, 3 => 1914894, 4 => 861702]],
            'nulová částka' => [0, [1 => 0, 2 => 0, 3 => 0, 4 => 0]],
        ];
    }

    public function testReceivedAmountIsSharedBetweenItems(): void
    {
        $lines = FundingShare::lines(4000000, [1800000], self::LINES);
        self::assertSame([1531915, 2468085], [$lines[1] + $lines[2], $lines[3] + $lines[4]]);
    }

    public function testAmountOverLimitsStops(): void
    {
        self::assertNull(FundingShare::lines(4700001, [1800000], self::LINES));
        self::assertNull(FundingShare::lines(1, [], []));
    }

    /** Dobropis bez vazby snižuje jen svou položku: 501 má po něm 17 000 pod limitem 18 000. Záporná položka nedostane nic. */
    public function testUnlinkedCreditNoteLowersItsItem(): void
    {
        $credit = static fn(?int $item, int $cents): array => [['item' => $item, 'cents' => $cents]];
        self::assertSame([1 => 971429, 2 => 728571, 3 => 2000000, 4 => 900000], FundingShare::lines(4600000, [1800000], self::LINES, $credit(0, -400000)));
        self::assertSame([1 => 0, 2 => 0, 3 => 1793103, 4 => 806897], FundingShare::lines(2600000, [1800000], self::LINES, $credit(0, -2400000)));
        self::assertSame([1 => 1200000, 2 => 900000, 3 => 0, 4 => 0], FundingShare::lines(2100000, [9000000], self::LINES, $credit(null, -3000000)));
        self::assertNull(FundingShare::lines(2900001, [1800000], self::LINES, $credit(0, -2400000)));
    }

    public function testRestOfDocumentStaysOnItsNegativeAccounts(): void
    {
        self::assertSame([501 => -2250, 502 => -750], FundingShare::rest([518 => 1000, 502 => -1000, 501 => -3000]));
        self::assertSame([], FundingShare::rest([518 => 1000, 501 => -400]));
    }

    public function testUnlinkedCreditNoteLowersAllCosts(): void
    {
        self::assertSame([1 => 866667, 2 => 1733333], FundingShare::lines(2600000, [], [1 => ['item' => null, 'cents' => 1000000], 2 => ['item' => null, 'cents' => 2000000]]));
    }

    public function testCreditNoteOnOtherAccountLowersItsDocument(): void
    {
        self::assertSame([518 => 600000], FundingShare::net([518 => 1000000, 501 => -400000]));
        self::assertSame([501 => 2999, 518 => 1000], FundingShare::net([518 => 1000, 502 => -1, 501 => 3000]));
        self::assertSame([], FundingShare::net([518 => 1000, 501 => -4000]));
    }

    public function testTieGoesToEarlierPart(): void
    {
        self::assertSame(['b' => 1, 'a' => 0], FundingShare::split(1, ['b' => 5, 'a' => 5]));
        self::assertSame([7 => 34, 8 => 33, 9 => 33], FundingShare::split(100, [7 => 50, 8 => 50, 9 => 50]));
    }

    /** Součin částek přesahuje rozsah celého čísla. */
    public function testLargeAmountsAreExact(): void
    {
        self::assertSame([333333333333, 666666666667], FundingShare::split(1000000000000, [1000000000000, 2000000000000]));
    }

    public function testRandomSharesFitWeights(): void
    {
        mt_srand(403);
        for ($run = 0; $run < 500; ++$run) {
            $lines = [];
            for ($line = mt_rand(1, 12); $line > 0; --$line) $lines[$line] = ['item' => [null, 0, 1][mt_rand(0, 2)], 'cents' => mt_rand(0, 100000)];
            $limits = [mt_rand(0, 200000), mt_rand(0, 200000)];
            $credits = [];
            foreach ([0, 1, null] as $item) $credits[] = ['item' => $item, 'cents' => -mt_rand(0, 150000)];
            $sums = [0, 0, 0];
            foreach ($lines as $line) $sums[$line['item'] ?? 2] += $line['cents'];
            foreach ($credits as $i => $credit) $sums[$i] += $credit['cents'];
            $fits = max(0, min($limits[0], $sums[0])) + max(0, min($limits[1], $sums[1])) + max(0, $sums[2]);
            $out = FundingShare::lines($cents = mt_rand(0, $fits), $limits, $lines, $credits);
            self::assertSame($cents, array_sum($out));
            foreach ($out as $line => $share) {
                self::assertGreaterThanOrEqual(0, $share);
                self::assertLessThanOrEqual($lines[$line]['cents'], $share);
            }
            self::assertNull(FundingShare::lines($fits + 1, $limits, $lines, $credits));
        }
    }
}
