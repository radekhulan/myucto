<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceGroupKey;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceGroupScan;
use PHPUnit\Framework\TestCase;

/**
 * Klíč a průchod skupin podkladu J6 (#402 bod 6) nad syntetickými chunky: větve klíče, výjimky, parita souhrnu se
 * seznamem řádků a kurzor přes hranici chunku, stránky a rozpočtu. Rozhodnutí konceptu tu nejsou (firma bez dat),
 * stav rozhodnutí drží J6SourceGroupsHttpTest.
 */
final class J6SourceGroupScanTest extends TestCase
{
    private const int NO_SUPPLIER = 2147483647;

    private Connection $db;

    protected function setUp(): void
    {
        $this->db = Bootstrap::buildContainer()->get(Connection::class);
    }

    public function testKeyFollowsTheRuleBranchAndTheFixedZero(): void
    {
        $row = ['kind' => 'expense', 'account_id' => 5, 'activity' => 'main', 'activity_kind_id' => 9, 'tax_regime' => 'subject'];
        self::assertSame(['branch' => 'expense', 'account_id' => 5, 'activity' => 'main', 'activity_kind_id' => 9, 'tax_regime' => 'subject'], J6SourceGroupKey::of($row));
        self::assertSame('expense:zero', J6SourceGroupKey::of(['mandatory_non_deductible' => true] + $row)['branch'], 'Povinně neuznatelný náklad je vlastní skupina.');
        self::assertSame('expense:zero', J6SourceGroupKey::of(['svj_owner_facts' => ['legal_basis' => 'x']] + $row)['branch']);
        self::assertSame('revenue', J6SourceGroupKey::of(['kind' => 'revenue'] + $row)['branch']);
        self::assertSame('fund_release', J6SourceGroupKey::of(['kind' => 'revenue', 'fund_release' => ['fund' => 1]] + $row)['branch']);
        self::assertSame('svj_owner', J6SourceGroupKey::of(['kind' => 'revenue', 'svj_owner_facts' => ['legal_basis' => 'x']] + $row)['branch']);
        self::assertSame('receipt', J6SourceGroupKey::of(['kind' => 'receipt'] + $row)['branch']);
        self::assertSame('fund_decrease', J6SourceGroupKey::of(['kind' => 'fund_decrease'] + $row)['branch']);
        self::assertSame('unknown', J6SourceGroupKey::of(['kind' => 'asset'] + $row)['branch']);
        // Neutrální řádek společné alokace bez os má svou skupinu s prázdnými poli.
        $neutral = J6SourceGroupKey::of(['kind' => 'expense', 'account_id' => 5, 'activity' => null, 'activity_kind_id' => null, 'tax_regime' => null]);
        self::assertSame('expense|5|||', J6SourceGroupKey::encode($neutral));
        self::assertSame($neutral, J6SourceGroupKey::decode('expense|5|||'));
        self::assertSame('expense:zero|5|main|9|subject', J6SourceGroupKey::encode(J6SourceGroupKey::of(['mandatory_non_deductible' => true] + $row)));
    }

    public function testExceptionsAreFindingsAndRowOnlyBranches(): void
    {
        $row = ['kind' => 'expense', 'account_id' => 5, 'activity' => 'main', 'activity_kind_id' => 9, 'tax_regime' => 'subject'];
        self::assertNull(J6SourceGroupKey::exception($row, []));
        self::assertNull(J6SourceGroupKey::exception(['mandatory_non_deductible' => true] + $row, []), 'Pevná nula není výjimka.');
        self::assertSame('finding', J6SourceGroupKey::exception($row, ['missing_activity']));
        self::assertSame('fund_release', J6SourceGroupKey::exception(['kind' => 'revenue', 'fund_release' => ['fund' => 1]] + $row, []));
        self::assertSame('svj_owner', J6SourceGroupKey::exception(['kind' => 'revenue', 'svj_owner_facts' => ['legal_basis' => 'x']] + $row, []));
        self::assertSame('receipt', J6SourceGroupKey::exception(['kind' => 'receipt'] + $row, []));
        self::assertSame('fund_decrease', J6SourceGroupKey::exception(['kind' => 'fund_decrease'] + $row, []));
        self::assertSame('unknown', J6SourceGroupKey::exception(['kind' => 'asset'] + $row, []));
        self::assertSame('finding', J6SourceGroupKey::exception(['kind' => 'receipt'] + $row, ['x']), 'Zjištění má přednost.');
    }

    /** @return iterable<string,array{string}> */
    public static function invalidKeys(): iterable
    {
        foreach (['', 'expense', 'expense|5|main|9', 'expense|5|main|9|subject|x', 'asset|5|main|9|subject', 'expense|0|main|9|subject',
            'expense|05|main|9|subject', 'expense|5|main|0|subject', 'expense|5|main|x|subject', 'expense|5|Main|9|subject',
            'expense|5|main|9|sub ject', 'expense|-5|main|9|subject', 'expense|5|main|9|' . str_repeat('a', 120)] as $key) yield '"' . $key . '"' => [$key];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidKeys')]
    public function testInvalidKeyIsRejected(string $key): void
    {
        $this->expectException(\InvalidArgumentException::class);
        J6SourceGroupKey::decode($key);
    }

    /**
     * Součet řádků všech skupin = celý podklad; seznam řádků každé skupiny = počet ze souhrnu, s rozpočtem jednoho chunku
     * na volání i bez něj a se stránkou menší, než má skupina řádků (kurzor uprostřed chunku).
     */
    public function testSummaryAndRowListsAgreeAcrossChunksPagesAndBudget(): void
    {
        $chunks = $this->chunks(5, 7);
        $total = array_sum(array_map(static fn (array $chunk): int => count($chunk['rows']), $chunks));
        foreach ([[1, 3], [40, 500], [2, 1]] as [$budget, $rowLimit]) {
            $scan = new J6SourceGroupScan($this->db, $budget, $rowLimit);
            $groups = $this->summaryWalk($scan, $chunks);
            self::assertSame($total, array_sum(array_column($groups, 'rows')), 'Rozpočet ' . $budget);
            self::assertSame(array_sum(array_map(static fn (array $chunk): int => array_sum(array_column($chunk['rows'], 'amount_cents')), $chunks)),
                array_sum(array_column($groups, 'amount_cents')));
            $seen = [];
            foreach ($groups as $key => $group) {
                $rows = $this->rowsWalk($scan, $chunks, J6SourceGroupKey::decode($key), $rowLimit);
                self::assertCount($group['rows'], $rows, $key);
                self::assertCount($group['writable'], array_filter($rows, static fn (array $row): bool => $row['exception'] === null), $key);
                self::assertSame(array_sum($group['exceptions']), count(array_filter($rows, static fn (array $row): bool => $row['exception'] !== null)), $key);
                foreach ($rows as $row) {
                    self::assertNull($row['decision_hash']);
                    self::assertArrayNotHasKey($row['source_id'], $seen, 'Řádek patří jen do jedné skupiny.');
                    $seen[$row['source_id']] = true;
                }
            }
            self::assertCount($total, $seen);
        }
    }

    public function testSummaryCountsExceptionsByReason(): void
    {
        $groups = $this->summaryWalk(new J6SourceGroupScan($this->db), $this->chunks(5, 7));
        self::assertSame(['finding' => 5], $groups['expense|1|main|9|subject']['exceptions'], 'Zjištění třetího řádku každého chunku.');
        self::assertSame([15, 10], [$groups['expense|1|main|9|subject']['rows'], $groups['expense|1|main|9|subject']['writable']]);
        self::assertSame(['fund_release' => 5], $groups['fund_release|3|main|9|subject']['exceptions']);
        self::assertSame(0, $groups['fund_release|3|main|9|subject']['writable']);
        self::assertSame([], $groups['expense:zero|1|main|9|subject']['exceptions']);
        self::assertSame(5, $groups['expense:zero|1|main|9|subject']['writable']);
    }

    public function testBudgetStopsTheSummaryWithACursor(): void
    {
        $chunks = $this->chunks(5, 7);
        $reads = 0;
        $reader = function (int $after) use ($chunks, &$reads): array { ++$reads; return ($this->reader($chunks))($after); };
        $first = (new J6SourceGroupScan($this->db, 2))->summary($reader, self::NO_SUPPLIER, 0, -1);
        self::assertSame(2, $reads);
        self::assertSame(1, $first['next'], 'Kurzor ukazuje za druhý chunk.');
        $last = (new J6SourceGroupScan($this->db, 2))->summary($this->reader($chunks), self::NO_SUPPLIER, 0, 3);
        self::assertNull($last['next']);
        // Seznam řídké skupiny (jedno zúčtování fondu na chunk) skončí po rozpočtu i s neúplnou stránkou a pokračuje kurzorem.
        $key = J6SourceGroupKey::decode('fund_release|3|main|9|subject');
        $page = (new J6SourceGroupScan($this->db, 2))->rows($this->reader($chunks), self::NO_SUPPLIER, 0, $key, false, ['after_ordinal' => -1, 'row_offset' => 0]);
        self::assertSame([['line:4', 'line:11'], ['after_ordinal' => 1, 'row_offset' => 0]], [array_column($page['rows'], 'source_id'), $page['next']]);
        self::assertSame('fund_release', $page['rows'][0]['exception']);
        $this->expectException(\InvalidArgumentException::class);
        new J6SourceGroupScan($this->db, rowLimit: 501);
    }

    /**
     * Řádky po pořadí: v každém chunku 7 řádků, z toho 2 výnosy 602 (účet 2), 1 zúčtování fondu (účet 3), 1 povinně
     * neuznatelný náklad a 3 náklady (účet 1); každý sedmý řádek od třetího má zjištění.
     *
     * @return list<array{rows:list<array<string,mixed>>, findings:list<array<string,mixed>>}>
     */
    private function chunks(int $count, int $size): array
    {
        $chunks = [];
        $line = 0;
        for ($chunk = 0; $chunk < $count; ++$chunk) {
            $rows = $findings = [];
            for ($position = 0; $position < $size; ++$position) {
                ++$line;
                $row = ['id' => 'line:' . $line, 'line_id' => $line, 'kind' => 'expense', 'account_id' => 1, 'account_code' => '518',
                    'amount_cents' => $line * 10, 'activity' => 'main', 'activity_kind_id' => 9, 'tax_regime' => 'subject', 'mandatory_non_deductible' => false];
                if ($position < 2) $row = ['kind' => 'revenue', 'account_id' => 2, 'account_code' => '602'] + $row;
                elseif ($position === 3) $row = ['kind' => 'revenue', 'account_id' => 3, 'account_code' => '648', 'fund_release' => ['fund' => 1]] + $row;
                elseif ($position === 4) $row = ['mandatory_non_deductible' => true] + $row;
                if ($line % 7 === 3) $findings[] = ['line_id' => $line, 'code' => 'missing_activity_kind'];
                $rows[] = $row;
            }
            $findings[] = ['line_id' => null, 'code' => 'ambiguous_fund'];
            $chunks[] = ['rows' => $rows, 'findings' => $findings];
        }
        return $chunks;
    }

    private function reader(array $chunks): callable
    {
        return static function (int $after) use ($chunks): array {
            $ordinal = $after + 1;
            return $chunks[$ordinal] + ['next_cursor' => $ordinal < count($chunks) - 1 ? $ordinal : null];
        };
    }

    /** @return array<string,array<string,mixed>> sloučené části souhrnu podle klíče (jako klient) */
    private function summaryWalk(J6SourceGroupScan $scan, array $chunks): array
    {
        $groups = [];
        $after = -1;
        $calls = 0;
        do {
            $part = $scan->summary($this->reader($chunks), self::NO_SUPPLIER, 0, $after);
            foreach ($part['groups'] as $group) {
                $sum = $groups[$group['key']] ?? null;
                if ($sum === null) { $groups[$group['key']] = $group; continue; }
                foreach (['rows', 'amount_cents', 'decided', 'writable'] as $field) $sum[$field] += $group[$field];
                foreach ($group['exceptions'] as $reason => $count) $sum['exceptions'][$reason] = ($sum['exceptions'][$reason] ?? 0) + $count;
                $groups[$group['key']] = $sum;
            }
            $after = $part['next'];
            self::assertLessThan(50, ++$calls);
        } while ($after !== null);
        return $groups;
    }

    /** @return list<array{source_id:string, decision_hash:?string, exception:?string}> */
    private function rowsWalk(J6SourceGroupScan $scan, array $chunks, array $key, int $rowLimit): array
    {
        $rows = [];
        $position = ['after_ordinal' => -1, 'row_offset' => 0];
        $calls = 0;
        do {
            $page = $scan->rows($this->reader($chunks), self::NO_SUPPLIER, 0, $key, true, $position);
            self::assertLessThanOrEqual($rowLimit, count($page['rows']));
            array_push($rows, ...$page['rows']);
            $position = $page['next'];
            self::assertLessThan(100, ++$calls);
        } while ($position !== null);
        return $rows;
    }
}
