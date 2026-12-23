<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\NonprofitTaxSnapshotBatchReader;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Zachycení podkladů J6 čte deník po stránkách a každá stránka smí číst jen své řádky, ne celé indexy firmy:
 * jinak cena stránky roste s velikostí firmy a celé zachycení kvadraticky (50 000 řádků J6 četlo na každou stránku
 * 50 000 indexových záznamů v řádcích, členění i původu zápisů). Test projde všechny stránky dvou firem se stejnou
 * skladbou deníku (výnosy s členěním, přijetí na fond, ruční zúčtování fondu, storna celých zápisů včetně neutrálního páru výnosu i storna dvojic),
 * které se liší jen velikostí, a porovná záznamy přečtené z indexů (Handler_read_key, _next, _prev, _first, _last)
 * na jeden řádek podkladu v průměru i na nejdražší stránce. Čtení dočasných tabulek (Handler_read_rnd*) se nepočítá:
 * záleží na tom, jak optimalizátor zrovna materializuje výrazy WITH, a při souběžné zátěži databázového serveru
 * kolísalo bez vztahu k velikosti firem. Malou firmu změří ještě jednou po založení velké firmy a jiné firmy s tisíci storen dvojic:
 * dotaz, který čte záznamy všech firem, stojí obě firmy stejně a srovnáním velikostí by prošel. Stránka má víc id,
 * než je `eq_range_index_dive_limit` (200), stejně jako stránka zachycení, a obě firmy mají blok storen zúčtování
 * na konci roku a blok storen zúčtování z minulého období na začátku roku, takže storna fondu hledají přes 200
 * originálů naráz; u storen z minulého období test ověří i spárování s řádkem 648 originálu. Velká firma má tolik
 * zápisů, aby optimalizátor bez pevného plánu volil čtení celého indexu.
 * Členění a řádky deníku čte optimalizátor bez pevného plánu celým indexem jen při některých statistikách tabulek
 * (např. hned po hromadném zápisu); v testovací databázi se to neprojeví, takže je test nehlídá.
 */
final class J6SnapshotPageReadsTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const SMALL = 300;
    private const LARGE = 6000;
    private const PAGE = 500;
    /** Storna zúčtování fondu v jednom bloku: stránka zachycení jich má víc než `eq_range_index_dive_limit`. */
    private const DENSE_REVERSALS = 260;
    /** Storna dvojic jiné firmy: dotaz, který je čte všechna, zdraží stránku i malé firmě. */
    private const FOREIGN_PAIR_REVERSALS = 3000;
    /** Storna celých zápisů další firmy v každém ze dvou let: dotaz na stornované páry nesmí procházet cizí storna. */
    private const FOREIGN_REVERSALS = 1500;

    private ContainerInterface $container;
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->container = Bootstrap::buildContainer();
        $this->pdo = $this->container->get(Connection::class)->pdo();
        self::assertSame((string) getenv('MYINVOICE_DB_NAME'), (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->pdo->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
    }

    public function testPageReadsDoNotGrowWithTheSizeOfTheCompany(): void
    {
        $small = $this->nonprofitWithLedger(self::SMALL);
        [$smallAverage, $smallPage] = $this->readsPerLine(...$small);
        $large = $this->nonprofitWithLedger(self::LARGE);
        $this->pairReversalsOfAnotherCompany(self::FOREIGN_PAIR_REVERSALS);
        $this->reversalsOfAnotherCompany(self::FOREIGN_REVERSALS);
        [$againAverage, $againPage] = $this->readsPerLine(...$small);
        [$largeAverage, $largePage] = $this->readsPerLine(...$large);
        $other = 'Stránka podkladů malé firmy čte na řádek %s %.1f záznamů a po založení dalších firem %.1f: některý dotaz stránky čte záznamy všech firem.';
        self::assertLessThanOrEqual(1.2 * $smallAverage, $againAverage, sprintf($other, 'průměrně', $smallAverage, $againAverage));
        self::assertLessThanOrEqual(1.2 * $smallPage, $againPage, sprintf($other, 'na nejdražší stránce', $smallPage, $againPage));
        $message = 'Stránka podkladů čte na řádek %s %.1f záznamů u firmy s %d zápisy a %.1f u firmy s %d zápisy: některý dotaz stránky čte celý index firmy.';
        self::assertLessThanOrEqual(1.5 * $smallAverage, $largeAverage, sprintf($message, 'průměrně', $smallAverage, self::SMALL, $largeAverage, self::LARGE));
        self::assertLessThanOrEqual(1.5 * $smallPage, $largePage, sprintf($message, 'na nejdražší stránce', $smallPage, self::SMALL, $largePage, self::LARGE));
    }

    /**
     * Projde všechny stránky zachycení (current read jako openCurrent) a ověří spárování storen z minulého období.
     *
     * @param array<int,int> $priorReversals řádek 648 storna z minulého období => řádek 648 stornovaného originálu
     * @param int $revenueRows řádky výnosů 602 v podkladech (stornovaný pár výnosu nevstupuje)
     * @return array{float,float} přečtené záznamy na řádek podkladu v průměru a na nejdražší stránce
     */
    private function readsPerLine(int $supplier, int $period, int $lines, array $priorReversals, int $revenueRows): array
    {
        $paired = [];
        $reader = $this->container->get(NonprofitTaxSnapshotBatchReader::class);
        $total = 0;
        $worst = 0.0;
        $scanned = 0;
        $releases = 0;
        $revenues = 0;
        $cursor = null;
        do {
            $before = $this->handlerReads();
            $page = $reader->page($supplier, $period, $cursor, self::PAGE, true);
            $reads = $this->handlerReads() - $before;
            $total += $reads;
            $worst = max($worst, $reads / max(1, $page->scannedCount));
            $scanned += $page->scannedCount;
            foreach ($page->rows as $row) {
                if ($row['account_code'] === '602') ++$revenues;
                if (!isset($row['fund_release'])) continue;
                ++$releases;
                if ($row['fund_release']['prior_period_reversal'] ?? false) $paired[$row['line_id']] = $row['fund_release']['reversed_line_id'] ?? null;
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);
        self::assertSame($lines, $scanned, 'Zachycení prošlo všechny řádky období.');
        self::assertSame($revenueRows, $revenues, 'Stornovaný pár výnosu do podkladu nevstupuje.');
        self::assertGreaterThanOrEqual(3 * self::DENSE_REVERSALS, $releases, 'Zúčtování fondu i jejich storna jsou vazbou čerpání podkladu.');
        ksort($paired);
        ksort($priorReversals);
        self::assertSame($priorReversals, $paired, 'Storno zúčtování z minulého období převezme řádek 648 stornovaného originálu na stejné pozici.');
        return [$total / $scanned, $worst];
    }

    private function handlerReads(): int
    {
        $sum = 0;
        foreach ($this->pdo->query("SHOW SESSION STATUS LIKE 'Handler_read%'")->fetchAll(PDO::FETCH_NUM) as [$name, $value]) {
            if (in_array($name, ['Handler_read_key', 'Handler_read_next', 'Handler_read_prev', 'Handler_read_first', 'Handler_read_last'], true)) $sum += (int) $value;
        }
        return $sum;
    }

    /**
     * Firma rámce 504 s $revenues výnosovými zápisy (602 s členěním), desetinou přijetí na fond (221/911) a desetinou
     * ručních zúčtování fondu (911/648 s členěním), 2 % z nich stornovanými celým zápisem a 1 % zúčtování stornem dvojice;
     * navíc blok DENSE_REVERSALS zúčtování z prosince stornovaných posledního dne roku a blok DENSE_REVERSALS zúčtování
     * z minulého období stornovaných na začátku roku. V následujícím období je polovina $revenues výnosů, všechny
     * stornované: podklady období nesmějí číst storna let po něm.
     *
     * @return array{int,int,int,array<int,int>,int} firma, období, počet řádků deníku v období, storna z minulého období,
     *         počet řádků výnosů v podkladech
     */
    private function nonprofitWithLedger(int $revenues): array
    {
        $seed = (int) $this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        $supplier = $this->createIsolatedSupplier($this->pdo, $seed);
        $this->pdo->prepare("UPDATE supplier SET accounting_mode='double_entry' WHERE id=?")->execute([$supplier]);
        $prior = $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2024, '2024-01-01', '2024-12-31');
        $period = $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2025, '2025-01-01', '2025-12-31');
        $next = $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2026, '2026-01-01', '2026-12-31');
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id,effective_from,accounting_framework) VALUES(?,'2025-01-01','cz_504')")
            ->execute([$supplier]);
        $axes = $this->container->get(SystemDimensionCatalog::class)->ensureForFramework($supplier, '2025-01-01');
        $this->pdo->prepare("INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES(?,?,'SPORT','Syntetická činnost')")
            ->execute([$axes['activity_kind']['id'], $supplier]);
        $values = [$axes['activity']['id'] => $axes['activity']['values']['main'], $axes['activity_kind']['id'] => (int) $this->pdo->lastInsertId(),
            $axes['tax_regime']['id'] => $axes['tax_regime']['values']['subject']];
        $account = [];
        foreach (['221' => 'asset', '602' => 'revenue', '911' => 'equity', NonprofitTaxSnapshotBatchReader::FUND_RELEASE_ACCOUNT => 'revenue'] as $code => $type) {
            $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
                ->execute([$supplier, (string) $code, 'Syntetický účet ' . $code, $type]);
            $account[$code] = (int) $this->pdo->lastInsertId();
        }
        $release = $account[NonprofitTaxSnapshotBatchReader::FUND_RELEASE_ACCOUNT];
        $date = static fn (int $i): string => (new \DateTimeImmutable('2025-01-01'))->modify('+' . ($i % 340) . ' days')->format('Y-m-d');
        $receiptLines = [[$account['911'], 'credit', '500.00', 1, false], [$account['221'], 'debit', '500.00', 1, false]];
        $releaseLines = [[$release, 'credit', '200.00', 1, true], [$account['911'], 'debit', '200.00', 1, false]];
        $mirror = static fn (array $lines): array => array_map(static fn (array $l): array => [$l[0], $l[1] === 'debit' ? 'credit' : 'debit', $l[2], $l[3], $l[4]], $lines);
        $fund = intdiv($revenues, 10);

        $revenueLines = [[$account['602'], 'credit', '100.00', null, true], [$account['221'], 'debit', '100.00', null, false]];
        $revenueEntries = $this->post($supplier, $period, $values, array_map(static fn (int $i): array => [$date($i), $revenueLines], range(0, $revenues - 1)));
        $receipts = $this->post($supplier, $period, $values, array_map(static fn (int $i): array => [$date($i * 7), $receiptLines], range(0, $fund - 1)));
        $releases = $this->post($supplier, $period, $values, array_map(static fn (int $i): array => [$date($i * 11), $releaseLines], range(0, $fund - 1)));
        // Storna celých zápisů ke dni originálu, aby padla na stránky v průběhu roku (zrcadlo řádků se stejným pořadím,
        // odkaz reversed_by na stornovaný zápis).
        $reversed = [];
        // 2 % výnosů stornovaných celým zápisem: neutrální stornovaný pár (J6ReversedPairs), zrcadlo nese stejné členění.
        foreach ($revenueEntries as $k => $entry) if ($k % 50 === 2) $reversed[$entry] = [$date($k), $revenueLines];
        $revenuePairs = count(array_filter(array_keys($revenueEntries), static fn (int $k): bool => $k % 50 === 2));
        foreach ($receipts as $k => $entry) if ($k % 50 === 0) $reversed[$entry] = [$date($k * 7), $receiptLines];
        foreach ($releases as $k => $entry) if ($k % 50 === 1) $reversed[$entry] = [$date($k * 11), $releaseLines];
        $dense = $this->post($supplier, $period, $values, array_fill(0, self::DENSE_REVERSALS, ['2025-12-30', $releaseLines]));
        foreach ($dense as $entry) $reversed[$entry] = ['2025-12-31', $releaseLines];
        $previous = $this->post($supplier, $prior, $values, array_fill(0, self::DENSE_REVERSALS, ['2024-12-30', $releaseLines]));
        foreach ($previous as $entry) $reversed[$entry] = ['2025-01-02', $releaseLines];
        $reversals = $this->post($supplier, $period, $values, array_map(static fn (array $spec): array => [$spec[0], $mirror($spec[1])], array_values($reversed)));
        $link = $this->pdo->prepare('UPDATE journal_entries SET reversed_by=? WHERE supplier_id=? AND id=?');
        foreach (array_keys($reversed) as $k => $original) $link->execute([$reversals[$k], $supplier, $original]);
        $this->reversedEntries($supplier, $next, $values, 2026, intdiv($revenues, 2), $revenueLines);
        // 2 % výnosů jako jednoduchý zápis stornovaný opravou dvojice: také neutrální, řádky obou zápisů čte J6ReversedPairs.
        $pairLines = array_map(static fn (array $l): array => [$l[0], $l[1], $l[2], 1, $l[4]], $revenueLines);
        $numbered = $this->post($supplier, $period, $values, array_map(static fn (int $i): array => [$date($i * 50), $pairLines], range(0, intdiv($revenues, 50) - 1)));
        $fixes = $this->post($supplier, $period, $values, array_map(static fn (int $i): array => [$date($i * 50), $mirror($pairLines)], range(0, intdiv($revenues, 50) - 1)));
        // Storna dvojic zúčtování (opravný zápis se zrcadlem dvojice 1).
        $pairs = array_filter($releases, static fn (int $k): bool => $k % 100 === 3, ARRAY_FILTER_USE_KEY);
        $corrections = $this->post($supplier, $period, $values, array_map(static fn (int $k): array => [$date($k * 11), $mirror($releaseLines)], array_keys($pairs)));
        $pairs = array_values($pairs);
        $pair = $this->pdo->prepare('INSERT INTO journal_pair_reversals(supplier_id,entry_id,pair_no,reversal_entry_id,reversal_pair_no) VALUES(?,?,1,?,1)');
        foreach ($pairs as $k => $original) $pair->execute([$supplier, $original, $corrections[$k]]);
        foreach ($numbered as $k => $original) $pair->execute([$supplier, $original, $fixes[$k]]);

        $count = $this->pdo->prepare('SELECT COUNT(*) FROM journal_entry_lines l JOIN journal_entries e ON e.supplier_id=l.supplier_id AND e.id=l.entry_id
            WHERE l.supplier_id=? AND e.period_id=?');
        $count->execute([$supplier, $period]);
        $paired = $this->pdo->prepare('SELECT r.id, o.id AS original FROM journal_entries oe
            JOIN journal_entry_lines o ON o.supplier_id=oe.supplier_id AND o.entry_id=oe.id AND o.line_no=1
            JOIN journal_entry_lines r ON r.supplier_id=oe.supplier_id AND r.entry_id=oe.reversed_by AND r.line_no=1
            WHERE oe.supplier_id=? AND oe.period_id=?');
        $paired->execute([$supplier, $prior]);
        $priorReversals = array_map('intval', $paired->fetchAll(PDO::FETCH_KEY_PAIR));
        self::assertCount(self::DENSE_REVERSALS, $priorReversals);
        // Řádky výnosů v podkladech: originály bez stornovaných (pár je neutrální, zrcadla nevstupují).
        return [$supplier, $period, (int) $count->fetchColumn(), $priorReversals, $revenues - $revenuePairs];
    }

    /** Jiná firma s $count výnosy stornovanými celým zápisem v měřeném i následujícím roce. */
    private function reversalsOfAnotherCompany(int $count): void
    {
        $seed = (int) $this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        $supplier = $this->createIsolatedSupplier($this->pdo, $seed);
        $account = [];
        foreach (['221' => 'asset', '602' => 'revenue'] as $code => $type) {
            $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
                ->execute([$supplier, (string) $code, 'Syntetický účet ' . $code, $type]);
            $account[$code] = (int) $this->pdo->lastInsertId();
        }
        foreach ([2025, 2026] as $year) {
            $period = $this->container->get(AccountingPeriodRepository::class)->create($supplier, $year, $year . '-01-01', $year . '-12-31');
            $this->reversedEntries($supplier, $period, [], $year, $count,
                [[$account['602'], 'credit', '100.00', null, false], [$account['221'], 'debit', '100.00', null, false]]);
        }
    }

    /** $count zápisů rozložených do roku, každý stornovaný celým zápisem týž den. */
    private function reversedEntries(int $supplier, int $period, array $values, int $year, int $count, array $lines): void
    {
        $date = static fn (int $i): string => (new \DateTimeImmutable($year . '-01-01'))->modify('+' . ($i % 340) . ' days')->format('Y-m-d');
        $mirror = array_map(static fn (array $l): array => [$l[0], $l[1] === 'debit' ? 'credit' : 'debit', $l[2], $l[3], $l[4]], $lines);
        $originals = $this->post($supplier, $period, $values, array_map(static fn (int $i): array => [$date($i), $lines], range(0, $count - 1)));
        $reversals = $this->post($supplier, $period, $values, array_map(static fn (int $i): array => [$date($i), $mirror], range(0, $count - 1)));
        $link = $this->pdo->prepare('UPDATE journal_entries SET reversed_by=? WHERE supplier_id=? AND id=?');
        foreach ($originals as $k => $original) $link->execute([$reversals[$k], $supplier, $original]);
    }

    /** Jiná firma s $count zúčtováními fondu stornovanými stornem dvojice. */
    private function pairReversalsOfAnotherCompany(int $count): void
    {
        $seed = (int) $this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        $supplier = $this->createIsolatedSupplier($this->pdo, $seed);
        $period = $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2025, '2025-01-01', '2025-12-31');
        $account = [];
        foreach (['911' => 'equity', NonprofitTaxSnapshotBatchReader::FUND_RELEASE_ACCOUNT => 'revenue'] as $code => $type) {
            $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
                ->execute([$supplier, (string) $code, 'Syntetický účet ' . $code, $type]);
            $account[$code] = (int) $this->pdo->lastInsertId();
        }
        $release = $account[NonprofitTaxSnapshotBatchReader::FUND_RELEASE_ACCOUNT];
        $originals = $this->post($supplier, $period, [], array_fill(0, $count, ['2025-06-30',
            [[$release, 'credit', '200.00', 1, false], [$account['911'], 'debit', '200.00', 1, false]]]));
        $corrections = $this->post($supplier, $period, [], array_fill(0, $count, ['2025-07-01',
            [[$release, 'debit', '200.00', 1, false], [$account['911'], 'credit', '200.00', 1, false]]]));
        foreach (array_chunk(array_keys($originals), 1000) as $chunk) {
            $this->pdo->prepare('INSERT INTO journal_pair_reversals(supplier_id,entry_id,pair_no,reversal_entry_id,reversal_pair_no) VALUES '
                . implode(',', array_fill(0, count($chunk), '(?,?,1,?,1)')))
                ->execute(array_merge(...array_map(static fn (int $k): array => [$supplier, $originals[$k], $corrections[$k]], $chunk)));
        }
    }

    /**
     * Zaúčtované ruční zápisy jedním vložením; řádky [účet, strana, částka, dvojice, členění].
     *
     * @param list<array{string,list<array{int,string,string,?int,bool}>}> $entries
     * @return list<int> id zápisů v pořadí $entries
     */
    private function post(int $supplier, int $period, array $values, array $entries): array
    {
        if (count($entries) > 1000) {
            return array_merge(...array_map(fn (array $chunk): array => $this->post($supplier, $period, $values, $chunk), array_chunk($entries, 1000)));
        }
        if ($entries === []) return [];
        $this->pdo->prepare('INSERT INTO journal_entries(supplier_id,period_id,entry_date,source_type,description,posted_at) VALUES '
            . implode(',', array_fill(0, count($entries), "(?,?,?,'manual','Syntetický zápis',NOW())")))
            ->execute(array_merge(...array_map(static fn (array $e): array => [$supplier, $period, $e[0]], $entries)));
        $first = (int) $this->pdo->lastInsertId();
        $rows = [];
        foreach ($entries as $k => [, $lines]) {
            foreach ($lines as $no => [$accountId, $side, $amount, $pairNo]) array_push($rows, $supplier, $first + $k, $no + 1, $accountId, $side, $amount, $pairNo);
        }
        $this->pdo->prepare('INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount,pair_no) VALUES '
            . implode(',', array_fill(0, intdiv(count($rows), 7), '(?,?,?,?,?,?,?)')))->execute($rows);
        $ids = $this->pdo->prepare('SELECT id,entry_id,line_no FROM journal_entry_lines WHERE supplier_id=? AND entry_id BETWEEN ? AND ?');
        $ids->execute([$supplier, $first, $first + count($entries) - 1]);
        $dimensions = [];
        foreach ($ids->fetchAll(PDO::FETCH_ASSOC) as $line) {
            if (!$entries[(int) $line['entry_id'] - $first][1][(int) $line['line_no'] - 1][4]) continue;
            foreach ($values as $type => $value) array_push($dimensions, $supplier, (int) $line['id'], $type, $value);
        }
        foreach (array_chunk($dimensions, 4 * 1000) as $chunk) {
            $this->pdo->prepare("INSERT INTO journal_entry_line_dimensions(supplier_id,line_id,dimension_type_id,dimension_value_id,assignment_origin) VALUES "
                . implode(',', array_fill(0, intdiv(count($chunk), 4), "(?,?,?,?,'explicit')")))->execute($chunk);
        }
        return range($first, $first + count($entries) - 1);
    }
}
