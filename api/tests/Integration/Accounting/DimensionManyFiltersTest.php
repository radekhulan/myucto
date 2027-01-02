<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Service\Accounting\Dimension\DimensionFilter;
use MyInvoice\Tests\Support\FundingDimensionFixture;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Hromadné čtení dílů pro mnoho filtrů musí dát na haléř totéž co {@see DimensionFilter::lineSource()} pro každý z nich. */
#[Group('integration')]
final class DimensionManyFiltersTest extends TestCase
{
    use FundingDimensionFixture;

    protected function setUp(): void
    {
        $this->openFixture();
    }

    protected function tearDown(): void
    {
        $this->closeFixture();
    }

    #[TestWith([1])]
    #[TestWith([2])]
    #[TestWith([3])]
    #[TestWith([4])]
    public function testManyFiltersMatchLineSourceOnRandomData(int $seed): void
    {
        mt_srand($seed * 104729);
        $this->pdo->prepare('INSERT INTO supplier_groups(name) VALUES (?)')->execute(['Synthetic group']);
        $group = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('UPDATE supplier SET supplier_group_id = ? WHERE id = ?')->execute([$group, $this->supplier]);
        // Čtyři typy: třetí patří skupině firem, první je středisko s textovými kódy.
        $types = $values = [];
        for ($t = 0; $t < 4; ++$t) {
            [$supplier, $owner] = $t === 2 ? [null, $group] : [$this->supplier, null];
            $this->pdo->prepare('INSERT INTO dimension_types(supplier_id, supplier_group_id, code, name) VALUES (?, ?, ?, ?)')->execute([$supplier, $owner, 'syn_many_' . $t, 'Synthetic ' . $t]);
            $types[$t] = (int) $this->pdo->lastInsertId();
            for ($v = 0; $v < 6; ++$v) {
                $this->pdo->prepare('INSERT INTO dimension_values(type_id, supplier_id, supplier_group_id, parent_id, code, name) VALUES (?, ?, ?, ?, ?, ?)')
                    ->execute([$types[$t], $supplier, $owner, $v >= 2 ? $values[$t][$v % 2] : null, 'M' . $v, 'Synthetic ' . $v]);
                $values[$t][$v] = (int) $this->pdo->lastInsertId();
            }
        }
        $ids = [];
        // Nulový řádek dnes databáze nepustí, vzorec s ním ale počítá (dělení nulou).
        $this->pdo->exec('SET SESSION check_constraint_checks = 0');
        for ($i = 0; $i < 60; ++$i) {
            $lines = [];
            for ($n = mt_rand(1, 3); $n > 0; --$n) $lines[] = ['518', [0, 0.01, 0.05, mt_rand(1, 99999) / 100, 987654321.13][mt_rand(0, 4)], [], mt_rand(0, 5) === 0];
            foreach ($this->post($lines, sprintf('2026-%02d-15', mt_rand(1, 12)))[1] as $line) {
                $ids[] = $line;
                if (mt_rand(0, 2) === 0) $this->pdo->prepare('UPDATE journal_entry_lines SET cost_center = ? WHERE id = ?')->execute(['SYN-M' . mt_rand(0, 5), $line]);
                foreach ($types as $t => $type) {
                    $kind = mt_rand(0, 3);
                    if ($kind === 1 || $kind === 3 && mt_rand(0, 1)) {
                        $this->pdo->prepare("INSERT INTO journal_entry_line_dimensions(supplier_id, line_id, dimension_type_id, dimension_value_id, assignment_origin) VALUES (?, ?, ?, ?, 'explicit')")
                            ->execute([$this->supplier, $line, $type, $values[$t][mt_rand(0, 5)]]);
                    } elseif ($kind >= 2) {
                        $picked = (array) array_rand($values[$t], mt_rand(2, 4));
                        $rest = 1.0;
                        foreach ($picked as $at => $v) {
                            $share = $at === count($picked) - 1 ? $rest : round($rest * mt_rand(1, 9) / 10, 4);
                            $rest -= $share;
                            $this->pdo->prepare("INSERT INTO journal_entry_line_dimension_splits(supplier_id, line_id, dimension_type_id, dimension_value_id, share, assignment_origin) VALUES (?, ?, ?, ?, ?, 'explicit')")
                                ->execute([$this->supplier, $line, $type, $values[$t][$v], sprintf('%.10F', $share)]);
                        }
                    }
                }
            }
        }

        $this->pdo->exec('SET SESSION check_constraint_checks = 1');

        $criterion = static function (int $t, int $v) use ($types, $values): DimensionFilter {
            $branch = $v < 2 ? array_values(array_filter(range(0, 5), static fn(int $x): bool => $x === $v || $x >= 2 && $x % 2 === $v)) : [$v];
            return new DimensionFilter($types[$t], $values[$t][$v], array_map(static fn(int $x): int => $values[$t][$x], $branch), $t === 0 ? array_map(static fn(int $x): string => 'SYN-M' . $x, $branch) : []);
        };
        $filters = [];
        for ($size = 1; $size <= DimensionFilter::MAX_TYPES; ++$size) for ($i = 0; $i < 6; ++$i) {
            $criteria = array_map(static fn(int $t): DimensionFilter => $criterion($t, mt_rand(0, $size > 2 ? 1 : 5)), (array) array_rand($types, $size));
            $filters[] = DimensionFilter::all($criteria);
        }
        $filters[] = $filters[0];
        // Víc hodnot téhož typu v jednom filtru, i s hodnotou, která na žádném řádku není.
        $filters[] = new DimensionFilter($types[1], $values[1][2], [$values[1][2], $values[1][3], $values[1][4], PHP_INT_MAX]);

        foreach ([['2026-01-01', '2026-12-31'], ['2026-04-01', '2026-08-31'], [null, '2026-06-30']] as [$from, $to]) {
            $expected = [];
            foreach ($filters as $key => $filter) {
                foreach ($this->read($filter->lineSource($this->supplier, 'z', $from, $to), (string) $key) as $row) $expected[] = $row;
            }
            sort($expected);
            self::assertNotSame([], $expected);
            $actual = $this->read(DimensionFilter::manyLineSource($filters, $this->supplier, 'z', $from, $to), 'z.k');
            sort($actual);
            self::assertSame($expected, $actual);
            if ($from === '2026-01-01') {
                self::assertCount(count($filters), array_unique(array_map(static fn(string $row): string => strstr($row, '|', true), $expected)), 'Každý filtr musí něco najít.');
                $some = array_values(array_filter($ids, static fn(int $id): bool => $id % 3 !== 0));
                $of = $this->read(DimensionFilter::manyLineSourceOf($filters, $this->supplier, 'z', $some), 'z.k');
                sort($of);
                self::assertSame(array_values(array_filter($expected, static fn(string $row): bool => in_array((int) explode('|', $row)[1], $some, true))), $of);
            }
        }
        $whole = $this->pdo->prepare('SELECT COUNT(*) FROM ' . ($source = DimensionFilter::manyLineSource($filters, $this->supplier, 'z', null, '2026-12-31'))[0] . ' JOIN journal_entry_lines l ON l.id = z.id WHERE NOT z.line_signed_amount <=> l.signed_amount');
        $whole->execute($source[1]);
        self::assertSame(0, (int) $whole->fetchColumn());
    }

    /** @param array{0:string,1:list<int|string>} $source @return list<string> */
    private function read(array $source, string $key): array
    {
        $stmt = $this->pdo->prepare("SELECT CONCAT_WS('|', {$key}, z.id, z.entry_id, z.account_id, z.side, CAST(z.amount AS DECIMAL(20,2)), CAST(z.signed_amount AS DECIMAL(20,2))) FROM {$source[0]}");
        $stmt->execute($source[1]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
}
