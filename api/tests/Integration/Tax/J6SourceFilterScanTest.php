<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFilter;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFilterScan;
use PHPUnit\Framework\TestCase;

/**
 * Filtrovaný průchod podklady J6 nad syntetickými chunky: rozpočet chunků na volání a zjištění bez vlastního řádku.
 * Filtr bez stavu rozhodnutí do databáze nesahá.
 */
final class J6SourceFilterScanTest extends TestCase
{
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
        $first = $budgeted->scan($this->reader($chunks), $filter, 1, null, ['after_ordinal' => -1, 'row_offset' => 0], 100);
        self::assertSame([], $first['rows'], 'První chunk nemá žádný řádek filtru.');
        self::assertNotNull($first['next'], 'Rozpočet vyčerpaný před koncem podkladů vrací kurzor.');

        $all = (new J6SourceFilterScan($this->db))->scan($this->reader($chunks), $filter, 1, null, ['after_ordinal' => -1, 'row_offset' => 0], 100);
        self::assertNull($all['next']);
        self::assertSame(['line:6', 'line:10', 'line:14'], array_column($all['rows'], 'id'));
        foreach ([100, 1] as $limit) {
            [$rows, $calls] = $this->walk($budgeted, $chunks, $filter, $limit);
            self::assertSame($all['rows'], $rows, 'Limit ' . $limit);
            self::assertGreaterThanOrEqual(5, $calls);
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
        $page = (new J6SourceFilterScan($this->db))->scan($this->reader($chunks), $none, 1, null, ['after_ordinal' => -1, 'row_offset' => 0], 100);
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
            $page = $scan->scan($this->reader($chunks), $filter, 1, null, $position, $limit);
            array_push($rows, ...$page['rows']);
            array_push($findings, ...$page['findings']);
            $position = $page['next'];
            self::assertLessThan(50, ++$calls);
        } while ($position !== null);
        return [$rows, $calls, $findings];
    }
}
