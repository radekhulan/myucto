<?php
declare(strict_types=1);
namespace MyInvoice\Tests\Unit\Nonprofit;

use MyInvoice\Service\Nonprofit\Funding\Work\FundingClaimFlow;
use PHPUnit\Framework\TestCase;

/** Nároky zdrojů a vazby proti dílům řádků (#403): očekávání dává úplné vyzkoušení skupin zdrojů. */
final class FundingClaimFlowTest extends TestCase
{
    /** Ohlásí se právě zdroje nejmenší nejvíc přečerpané skupiny a volný zbytek řádku je přesný, i když se jinde něco nevejde. */
    public function testMatchesEveryGroupOfSources(): void
    {
        mt_srand(403);
        $seen = [0, 0];
        for ($round = 0; $round < 1000; ++$round) {
            $count = mt_rand(1, 6);
            $lines = $claims = [];
            foreach (range(1, mt_rand(1, 6)) as $line) {
                $parts = [];
                foreach (range(1, mt_rand(1, 2)) as $_) {
                    $part = implode(',', array_filter(range(1, $count), static fn(): bool => mt_rand(0, 1) === 1));
                    $parts[$part] = ($parts[$part] ?? 0) + mt_rand(1, 6);
                }
                $cents = array_sum($parts);
                $lines[$line] = ['parts' => $parts, 'cents' => $cents, 'link' => mt_rand(0, 2) === 0 ? mt_rand(1, $cents) : 0];
            }
            foreach (range(1, $count) as $id) {
                $own = array_sum(array_map(static fn(array $line): int => self::share($line, [$id]), $lines));
                if ($own > 0) $claims[$id] = mt_rand(1, $own);
            }
            ['over' => $over, 'free' => $free] = FundingClaimFlow::solve($claims, $lines, [], true);
            $case = json_encode([$claims, $lines]);

            [$worst, $names] = self::worst($claims, $lines);
            ++$seen[(int) ($worst === 0)];
            self::assertSame($names, array_intersect_key($claims, $over) === [] ? [] : array_keys(array_intersect_key($claims, $over)), $case);
            foreach ($lines as $line => $row) {
                $others = $with = $lines;
                $others[$line]['link'] = 0;
                // Volno = největší vazba, po které není celkem přečerpáno víc než bez ní.
                $room = $row['cents'];
                for (; $room > 0; --$room) {
                    $with[$line]['link'] = $room;
                    if (self::worst($claims, $with)[0] === self::worst($claims, $others)[0]) break;
                }
                self::assertSame($room - $row['link'], $free[$line], "$line $case");
            }
        }
        self::assertGreaterThan(100, min($seen));
    }

    /** Pět zdrojů do kruhu: žádné čtyři přečerpané nejsou, všech pět ano. */
    public function testRingOfFiveSources(): void
    {
        $lines = [9 => ['parts' => ['' => 1000], 'cents' => 1000, 'link' => 0]];
        foreach ([[1, 5], [1, 2], [2, 3], [3, 4], [4, 5]] as $i => $ids) $lines[$i] = ['parts' => [implode(',', $ids) => 100], 'cents' => 100, 'link' => 0];
        $solve = static fn(int $last): array => FundingClaimFlow::solve([1 => 150, 60, 150, 60, $last], $lines, [], true);
        self::assertSame([1 => 10, 10, 10, 10, 10], $solve(90)['over']);
        self::assertSame([], $solve(80)['over']);
        self::assertSame([9 => 1000] + array_fill(0, 5, 0), $solve(80)['free']);
    }

    /** Ruční částka nad vlastní díly zdroje se sama nehlásí, jen s druhým zdrojem, se kterým se potká. */
    public function testClaimBeyondOwnPartsNeedsAnotherSource(): void
    {
        $lines = [['parts' => ['1' => 300, '1,2' => 200], 'cents' => 500, 'link' => 0], ['parts' => ['2' => 1000], 'cents' => 1000, 'link' => 0], ['parts' => ['' => 400], 'cents' => 400, 'link' => 0]];
        self::assertSame([], FundingClaimFlow::solve([1 => 900], $lines, [], false)['over']);
        self::assertSame([], FundingClaimFlow::solve([1 => 900, 2 => 600], $lines, [], false)['over']);
        self::assertSame([1 => 100, 2 => 100], FundingClaimFlow::solve([1 => 900, 2 => 700], $lines, [], false)['over']);
    }

    /** Záporný díl ubere nejdřív dílu týchž zdrojů, potom nejbližšímu; neoznačený neubere zdrojům nic. */
    public function testNegativePartsLowerTheNearestPart(): void
    {
        $line = static fn(string $part, int $cents): array => ['parts' => [$part => $cents], 'cents' => $cents, 'link' => 0];
        self::assertSame([1 => 300, 2 => 300], FundingClaimFlow::solve([1 => 700, 2 => 300], [$line('1,2', 1000), $line('1', -300)], [], false)['over']);
        // Dva záporné díly, každý u jiného zdroje, společný díl vyčerpají celý: zbylých 100 a 100 jsou tytéž náklady.
        self::assertSame([1 => 100, 2 => 100], FundingClaimFlow::solve([1 => 100, 2 => 100], [$line('1,2', 1000), $line('1', -900), $line('2', -900), $line('', 1000)], [], false)['over']);
        self::assertSame([], FundingClaimFlow::solve([1 => 700, 2 => 300], [$line('1,2', 1000), $line('', -300)], [], false)['over']);
        self::assertSame([2 => 1000, 3 => 200], FundingClaimFlow::solve([3 => 100], [2 => $line('', 1000), $line('3', 500), $line('3', -200)], [], true)['free']);
    }

    /** Tolerance patří jen zdrojům, jejichž díly se zaokrouhlily. */
    public function testRoundingBelongsToItsSources(): void
    {
        $lines = [['parts' => ['1' => 50, '2' => 50], 'cents' => 100, 'link' => 0], ['parts' => ['3,4' => 1000], 'cents' => 1000, 'link' => 0]];
        self::assertSame([3 => 30, 4 => 30], FundingClaimFlow::solve([1 => 50, 2 => 50, 3 => 1000, 4 => 30], $lines, [1 => 40, 2 => 40], false)['over']);
        self::assertSame([], FundingClaimFlow::solve([3 => 1000, 4 => 30], $lines, [3 => 40, 4 => 20], false)['over']);
        self::assertSame([3 => 31, 4 => 31], FundingClaimFlow::solve([3 => 1000, 4 => 31], $lines, [3 => 40, 4 => 20], false)['over']);
    }

    /** Kolik z řádku dosáhne aspoň jeden ze zdrojů. @param list<int> $ids */
    private static function share(array $line, array $ids): int
    {
        return array_sum(array_filter($line['parts'], static fn(int|string $part): bool => array_intersect(explode(',', (string) $part), $ids) !== [], ARRAY_FILTER_USE_KEY));
    }

    /** @return array{0:int,1:list<int>} největší přečerpání a nejmenší skupina zdrojů, která ho dá */
    private static function worst(array $claims, array $lines): array
    {
        $ids = array_keys($claims);
        $worst = 0;
        $names = [];
        for ($mask = 1; $mask < 1 << count($ids); ++$mask) {
            $group = array_values(array_filter($ids, static fn(int $i): bool => ($mask >> $i & 1) === 1, ARRAY_FILTER_USE_KEY));
            $over = array_sum(array_intersect_key($claims, array_flip($group)));
            foreach ($lines as $line) $over += max(0, $line['link'] - $line['cents'] + self::share($line, $group)) - self::share($line, $group);
            if ($over > $worst || $over === $worst && $over > 0 && count($group) < count($names)) [$worst, $names] = [$over, $group];
        }
        return [$worst, $names];
    }

    /**
     * Známá mez: záporný díl, který se nemá s čím vyrušit u týchž zdrojů, ubere nejbližšímu dílu. U čtyř a víc zdrojů tak může přesah
     * zůstat bez hlášení (zdroje 1, 2 a 3 chtějí 6 a dosáhnou na 5), částky se tím nemění. Ohlásí-li ho přesnější výpočet, test se změní.
     */
    public function testNegativePartOfFourSourcesIsAnApproximation(): void
    {
        $line = static fn(string $part, int $cents): array => ['parts' => [$part => $cents], 'cents' => $cents, 'link' => 0];
        $lines = [$line('1,2,3', 5), $line('1,2', -5), $line('1,2,4', 5), $line('4', 4)];
        self::assertSame([], FundingClaimFlow::solve([1 => 4, 2 => 1, 3 => 1, 4 => 2], $lines, [], false)['over']);
        self::assertSame([1 => 3, 3 => 3], FundingClaimFlow::solve([1 => 5, 3 => 3], $lines, [], false)['over'], 'Dvojice se pozná vždy.');
    }
}
