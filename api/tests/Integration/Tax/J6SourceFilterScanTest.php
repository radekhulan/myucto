<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftContext;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftElectionRows;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFilter;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFilterScan;
use MyInvoice\Service\Tax\Nonprofit\GiftElectionReadMemo;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use PHPUnit\Framework\TestCase;

/**
 * Filtrovaný průchod podklady J6 nad syntetickými chunky: rozpočet chunků na volání a zjištění bez vlastního řádku.
 * Filtr bez stavu rozhodnutí do databáze nesahá.
 */
final class J6SourceFilterScanTest extends TestCase
{
    /** Firma bez účtového rozvrhu: rodina účtu je jen účet sám, syntetické id účtů se nepotkají s reálnými. */
    private const int NO_SUPPLIER = 2147483647;

    private Connection $db;

    protected function setUp(): void
    {
        $this->db = Bootstrap::buildContainer()->get(Connection::class);
    }

    /** Řídký filtr přes víc chunků: s rozpočtem 1 se vrací prázdná stránka s kurzorem a průchod složí totéž. */
    public function testBudgetReturnsEmptyPageWithCursorAndTheWalkEqualsTheUnbudgetedScan(): void
    {
        $chunks = $this->chunks(5, 3, [[1, 2], [3, 0], [4, 1]]);
        $filter = J6SourceFilter::fromQuery(['account_id' => '7'], false);
        $budgeted = new J6SourceFilterScan($this->db, 1);
        $first = $budgeted->scan($this->reader($chunks), $filter, self::NO_SUPPLIER, null, ['after_ordinal' => -1, 'row_offset' => 0], 100);
        self::assertSame([], $first['rows'], 'První chunk nemá žádný řádek filtru.');
        self::assertNotNull($first['next'], 'Rozpočet vyčerpaný před koncem podkladů vrací kurzor.');

        $all = (new J6SourceFilterScan($this->db))->scan($this->reader($chunks), $filter, self::NO_SUPPLIER, null, ['after_ordinal' => -1, 'row_offset' => 0], 100);
        self::assertNull($all['next']);
        self::assertSame(['line:6', 'line:10', 'line:14'], array_column($all['rows'], 'id'));
        foreach ([100, 1] as $limit) {
            [$rows, $calls] = $this->walk($budgeted, $chunks, $filter, $limit);
            self::assertSame($all['rows'], $rows, 'Limit ' . $limit);
            self::assertGreaterThanOrEqual(5, $calls);
        }
    }

    /**
     * Filtr jednoho řádku (`source_id`), který rozsah chunků nenajde (deník řádek nemá), prochází snímek se stejným
     * rozpočtem chunků na volání jako ostatní filtry a pokračuje kurzorem: řádek mimo podklad dá po průchodu prázdný
     * výsledek, řádek posledního chunku se najde i se svým zjištěním.
     */
    public function testSourceIdWithoutRangeHitIsBudgetedAndContinuesByCursor(): void
    {
        $chunks = $this->chunks(5, 3, []);
        $chunks[4]['findings'] = [['line_id' => 14, 'code' => 'synthetic'], ['line_id' => null, 'code' => 'period']];
        $scan = new J6SourceFilterScan($this->db, 2);
        foreach (['line:999' => [], 'line:14' => ['line:14']] as $source => $expected) {
            $filter = J6SourceFilter::fromQuery(['source_id' => $source], false);
            $position = ['after_ordinal' => -1, 'row_offset' => 0];
            $rows = $findings = [];
            $calls = 0;
            do {
                $reads = 0;
                $reader = function (int $after) use ($chunks, &$reads): array { ++$reads; return ($this->reader($chunks))($after); };
                $page = $scan->scan($reader, $filter, self::NO_SUPPLIER, null, $position, 100, 0);
                self::assertLessThanOrEqual(2, $reads, $source . ': čtení chunků na volání.');
                array_push($rows, ...$page['rows']);
                array_push($findings, ...$page['findings']);
                $position = $page['next'];
                self::assertLessThan(10, ++$calls);
            } while ($position !== null);
            self::assertSame($expected, array_column($rows, 'id'), $source);
            self::assertSame($expected === [] ? [] : [['line_id' => 14, 'code' => 'synthetic']], $findings, $source);
            self::assertGreaterThanOrEqual(3, $calls, $source . ': průchod pokračuje kurzorem.');
        }
    }

    /** Zjištění bez vlastního řádku (patří k období) se filtrem neztratí a vrátí se jednou. */
    public function testFindingsWithoutOwnRowSurviveTheFilterExactlyOnce(): void
    {
        $chunks = $this->chunks(3, 3, [[1, 0], [1, 2]]);
        $chunks[1]['findings'] = [['line_id' => null, 'code' => 'period_level'], ['line_id' => 999, 'code' => 'fund_entry_ambiguous'],
            ['line_id' => 4, 'code' => 'missing_activity'], ['line_id' => 6, 'code' => 'missing_tax_regime']];
        $periodFindings = [['line_id' => null, 'code' => 'period_level'], ['line_id' => 999, 'code' => 'fund_entry_ambiguous']];

        $none = J6SourceFilter::fromQuery(['account_id' => '8'], false);
        $page = (new J6SourceFilterScan($this->db))->scan($this->reader($chunks), $none, self::NO_SUPPLIER, null, ['after_ordinal' => -1, 'row_offset' => 0], 100);
        self::assertSame([[], $periodFindings, null], [$page['rows'], $page['findings'], $page['next']]);

        // Řádek filtru na začátku i na konci chunku a limit 1: chunk se čte přes dvě volání, zjištění období jen jednou.
        $filter = J6SourceFilter::fromQuery(['account_id' => '7'], false);
        foreach ([[new J6SourceFilterScan($this->db), 1], [new J6SourceFilterScan($this->db, 1), 1], [new J6SourceFilterScan($this->db), 100]] as [$scan, $limit]) {
            [$rows, , $findings] = $this->walk($scan, $chunks, $filter, $limit);
            self::assertSame(['line:4', 'line:6'], array_column($rows, 'id'));
            self::assertEqualsCanonicalizing([...$periodFindings, ['line_id' => 4, 'code' => 'missing_activity'],
                ['line_id' => 6, 'code' => 'missing_tax_regime']], $findings, 'Limit ' . $limit);
            self::assertCount(4, $findings);
        }
    }

    /** Plná stránka končí hned: další chunky se nečtou a kurzor ukazuje na další nepřečtenou pozici. */
    public function testFullPageStopsReadingChunks(): void
    {
        $chunks = $this->chunks(5, 3, [[0, 0], [3, 1]]);
        $chunks[0]['findings'] = [['line_id' => null, 'code' => 'period_level']];
        $reads = 0;
        $reader = function (int $after) use ($chunks, &$reads): array { ++$reads; return ($this->reader($chunks))($after); };
        $filter = J6SourceFilter::fromQuery(['account_id' => '7'], false);
        $scan = new J6SourceFilterScan($this->db);
        $page = $scan->scan($reader, $filter, self::NO_SUPPLIER, null, ['after_ordinal' => -1, 'row_offset' => 0], 1);
        self::assertSame([['line:1'], 1, ['after_ordinal' => -1, 'row_offset' => 1], []], [array_column($page['rows'], 'id'), $reads, $page['next'], $page['findings']]);
        // Zbytek prvního chunku nemá shodu, za jeho řádky je zjištění období: to je položka stránky a plní limit.
        $reads = 0;
        $page = $scan->scan($reader, $filter, self::NO_SUPPLIER, null, $page['next'], 1);
        self::assertSame([[], 1, ['after_ordinal' => 0, 'row_offset' => 0], [['line_id' => null, 'code' => 'period_level']]],
            [$page['rows'], $reads, $page['next'], $page['findings']]);
        $reads = 0;
        $page = $scan->scan($reader, $filter, self::NO_SUPPLIER, null, $page['next'], 1);
        self::assertSame([['line:11'], 3, ['after_ordinal' => 2, 'row_offset' => 2], []], [array_column($page['rows'], 'id'), $reads, $page['next'], $page['findings']]);
        // Shoda na posledním řádku chunku: kurzor ukazuje na začátek dalšího chunku, poslední chunk vrací null.
        $last = $this->chunks(2, 3, [[0, 2]]);
        $reads = 0;
        $page = $scan->scan(function (int $after) use ($last, &$reads): array { ++$reads; return ($this->reader($last))($after); }, $filter, self::NO_SUPPLIER, null,
            ['after_ordinal' => -1, 'row_offset' => 0], 1);
        self::assertSame([['line:3'], 1, ['after_ordinal' => 0, 'row_offset' => 0]], [array_column($page['rows'], 'id'), $reads, $page['next']]);
        $page = $scan->scan($this->reader($last), $filter, self::NO_SUPPLIER, null, $page['next'], 1);
        self::assertSame([[], null], [$page['rows'], $page['next']]);
    }

    /**
     * Zjištění bez řádku jsou položky stránky: řídký filtr přes víc chunků s mnoha zjištěními období nevrátí
     * stránku větší než limit (řádky + zjištění bez řádku) a průchod vrátí každé právě jednou, v pořadí.
     */
    public function testRowlessFindingsCountTowardsThePageLimit(): void
    {
        $chunks = $this->chunks(4, 3, [[2, 1]]);
        $expected = [];
        foreach ($chunks as $ordinal => &$chunk) {
            for ($n = 0; $n < 5; ++$n) $chunk['findings'][] = $expected[] = ['line_id' => $n % 2 === 0 ? null : 900 + $n, 'code' => 'period_' . $ordinal . '_' . $n];
        }
        unset($chunk);
        $scan = new J6SourceFilterScan($this->db);
        foreach ([['account_id' => '8'], ['account_id' => '7']] as $query) {
            $filter = J6SourceFilter::fromQuery($query, false);
            $position = ['after_ordinal' => -1, 'row_offset' => 0];
            $rows = $findings = [];
            $calls = 0;
            do {
                $page = $scan->scan($this->reader($chunks), $filter, self::NO_SUPPLIER, null, $position, 3);
                self::assertLessThanOrEqual(3, count($page['rows']) + count($page['findings']), json_encode($query));
                array_push($rows, ...$page['rows']);
                array_push($findings, ...$page['findings']);
                $position = $page['next'];
                self::assertLessThan(50, ++$calls);
            } while ($position !== null);
            self::assertSame($expected, $findings, 'Každé zjištění bez řádku právě jednou: ' . json_encode($query));
            self::assertSame($query['account_id'] === '7' ? ['line:8'] : [], array_column($rows, 'id'));
            self::assertGreaterThanOrEqual(7, $calls);
        }
    }

    /**
     * Dotazy po id řádků jdou po dávkách nejvýše 1000 id: hledání 2500 řádků deníku (rowsByLine) i průchod chunkem
     * s 2500 řádky (movedRows) připraví po třech dotazech, žádný s víc než 1000 zástupnými znaky.
     */
    public function testLineQueriesAreBatchedByThousand(): void
    {
        $prepared = fn (): int => (int) $this->db->pdo()->query("SELECT VARIABLE_VALUE FROM information_schema.SESSION_STATUS WHERE VARIABLE_NAME='COM_STMT_PREPARE'")->fetchColumn();
        $measure = static function (callable $action) use ($prepared): int {
            $before = $prepared();
            $action();
            return $prepared() - $before;
        };
        $overhead = $measure(static function (): void {});
        $scan = new J6SourceFilterScan($this->db);
        $single = $this->reader($this->chunks(1, 1, []));
        self::assertSame([], $scan->rowsByLine($single, self::NO_SUPPLIER, 0, range(1, 2500), moved: static fn (): array => []));
        self::assertSame(3, $measure(static fn () => $scan->rowsByLine($single, self::NO_SUPPLIER, 0, range(1, 2500), moved: static fn (): array => [])) - $overhead,
            'Hledání 2500 řádků deníku jsou tři dávky.');
        $large = $this->reader($this->chunks(1, 2500, []));
        self::assertCount(2500, $scan->movedRows($large, self::NO_SUPPLIER), 'Řádky, které deník nemá, průchod vrátí všechny.');
        self::assertSame(3, $measure(static fn () => $scan->movedRows($large, self::NO_SUPPLIER)) - $overhead, 'Chunk s 2500 řádky jsou tři dávky.');
        $this->expectException(\InvalidArgumentException::class);
        new J6SourceFilterScan($this->db, inBatch: 1001);
    }

    /**
     * Nabídka přijetí (J6DraftElectionRows) dohledává řádek, který rozsah chunků nenajde, průchodem snímkem s rozpočtem:
     * s rozpočtem 2 a snímkem o 5 chuncích přečte nejvýš 2 chunky a skončí 409 zastaralých podkladů (řádek, který deník
     * změnil, znamená zastaralý koncept). Snímek v rozpočtu řádek najde; totéž platí pro průchod rowsByLine bez paměti.
     */
    public function testMovedRowLookupOfReceiptOfferIsBudgeted(): void
    {
        $scan = new J6SourceFilterScan($this->db, 2);
        $context = new J6DraftContext(self::NO_SUPPLIER, 1, 1, 1, 1, str_repeat('a', 64));
        $posture = ['profile' => 'narrow_vpp', 'manual' => false, 'asserted' => 'narrow_vpp'];
        $offer = function (array $chunks, int $line) use ($scan, $context, $posture): array {
            $reads = 0;
            $reader = function (int $after) use ($chunks, &$reads): array { ++$reads; return ($this->reader($chunks))($after); };
            $memo = new GiftElectionReadMemo();
            try {
                $found = $memo->run(fn (): array => (new J6DraftElectionRows($this->db, $scan, $memo, $context, 0, $reader, $posture, 0))
                    ->rowsByLine([$line]));
                return [array_keys($found), $reads, null];
            } catch (NonprofitTaxAssessmentException $error) {
                return [null, $reads, [$error->httpStatus, $error->errorCode]];
            }
        };
        [, $reads, $error] = $offer($this->chunks(5, 3, []), 14);
        self::assertSame([409, 'nonprofit_tax_draft_source_stale'], $error);
        self::assertLessThanOrEqual(2, $reads, 'Průchod snímkem přečte nejvýš rozpočet chunků.');
        self::assertSame([[5], 2, null], $offer($this->chunks(2, 3, []), 5), 'Snímek v rozpočtu řádek najde.');

        $reads = 0;
        $chunks = $this->chunks(5, 3, []);
        $reader = function (int $after) use ($chunks, &$reads): array { ++$reads; return ($this->reader($chunks))($after); };
        try {
            $scan->rowsByLine($reader, self::NO_SUPPLIER, 0, [14]);
            self::fail('Průchod bez paměti nad rozpočet skončí zastaralými podklady.');
        } catch (NonprofitTaxAssessmentException $error) {
            self::assertSame('nonprofit_tax_draft_source_stale', $error->errorCode);
        }
        self::assertLessThanOrEqual(2, $reads);
    }

    /** Účet vybírá i své analytiky (rodinu dosadí průchod); bez rodiny jen přesné id. */
    public function testAccountFilterMatchesTheAccountFamily(): void
    {
        $filter = J6SourceFilter::fromQuery(['account_id' => '7'], false);
        self::assertFalse($filter->matches(['account_id' => 8], false));
        self::assertTrue($filter->withAccounts([7, 8])->matches(['account_id' => 8], false));
        self::assertFalse($filter->withAccounts([7, 8])->matches(['account_id' => 9], false));
        $this->expectException(\InvalidArgumentException::class);
        $filter->withAccounts([8]);
    }

    /**
     * @param list<array{0:int,1:int}> $matches [chunk, pozice] řádků na účtu 7; ostatní řádky jsou na účtu 1
     * @return list<array{rows:list<array<string,mixed>>, findings:list<array<string,mixed>>}>
     */
    private function chunks(int $count, int $size, array $matches): array
    {
        $chunks = [];
        $line = 0;
        for ($chunk = 0; $chunk < $count; ++$chunk) {
            $rows = [];
            for ($position = 0; $position < $size; ++$position) {
                ++$line;
                $rows[] = ['id' => 'line:' . $line, 'line_id' => $line, 'entry_id' => $line, 'kind' => 'expense', 'activity_kind_id' => null,
                    'account_id' => in_array([$chunk, $position], $matches, true) ? 7 : 1];
            }
            $chunks[] = ['rows' => $rows, 'findings' => []];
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

    /** @return array{0:list<array<string,mixed>>, 1:int, 2:list<array<string,mixed>>} řádky, počet volání, zjištění */
    private function walk(J6SourceFilterScan $scan, array $chunks, J6SourceFilter $filter, int $limit): array
    {
        $rows = $findings = [];
        $position = ['after_ordinal' => -1, 'row_offset' => 0];
        $calls = 0;
        do {
            $page = $scan->scan($this->reader($chunks), $filter, self::NO_SUPPLIER, null, $position, $limit);
            array_push($rows, ...$page['rows']);
            array_push($findings, ...$page['findings']);
            $position = $page['next'];
            self::assertLessThan(50, ++$calls);
        } while ($position !== null);
        return [$rows, $calls, $findings];
    }
}
