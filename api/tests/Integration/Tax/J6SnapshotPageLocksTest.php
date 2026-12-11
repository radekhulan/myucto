<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\NonprofitTaxSnapshotBatchReader;
use MyInvoice\Tests\Support\SupplierCascadeCleanup;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Stránka zachycení podkladů J6 v current read zamyká storna zápisů fondu po klíči `reversed_by` jen pro zápisy
 * stránky: souběžné storno zápisu z minulého období zápisem stránky musí počkat (jinak by zachycení převzalo
 * zastaralé párování storna), storno mimo stránku zámky stránky nedrží. Storno dvojice už stornovaného zápisu aplikace
 * odmítne (JournalPairCorrectionService), proto ho test nezkouší.
 */
final class J6SnapshotPageLocksTest extends TestCase
{
    private ContainerInterface $container;
    private Connection $db;
    private ?Connection $other = null;
    private ?int $supplier = null;

    protected function setUp(): void
    {
        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class);
        self::assertSame((string) getenv('MYINVOICE_DB_NAME'), (string) $this->db->pdo()->query('SELECT DATABASE()')->fetchColumn());
        if ($this->db->pdo()->inTransaction()) $this->db->pdo()->commit();
    }

    protected function tearDown(): void
    {
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($this->other !== null) {
            if ($this->other->pdo()->inTransaction()) $this->other->pdo()->rollBack();
            $this->other->close();
        }
        $pdo->exec('SET SESSION innodb_lock_wait_timeout=50');
        if ($this->supplier !== null) {
            $pdo->prepare('DELETE FROM journal_entries WHERE supplier_id=?')->execute([$this->supplier]);
            SupplierCascadeCleanup::delete($pdo, $this->supplier);
        }
    }

    public function testCurrentReadWaitsOnlyForReversalsByEntriesOfThePage(): void
    {
        $pdo = $this->db->pdo();
        [$supplier, $prior, $period, $entry] = $this->company();
        $original = $entry($prior, '2024-12-30', 'credit');
        $outside = $entry($prior, '2024-12-30', 'credit');
        $correction = $entry($prior, '2024-12-31', 'debit');
        // Dřívější storno v indexu `reversed_by` mezi oběma klíči: zámek mezery u klíče stránky nesahá ke klíči mimo ni.
        $reversed = $entry($prior, '2024-06-30', 'credit');
        $pdo->prepare('UPDATE journal_entries SET reversed_by=? WHERE supplier_id=? AND id=?')->execute([$entry($prior, '2024-07-01', 'debit'), $supplier, $reversed]);
        $reversal = $entry($period, '2025-01-02', 'debit');
        $writer = $this->writer();

        $pdo->beginTransaction();
        $page = $this->container->get(NonprofitTaxSnapshotBatchReader::class)->page($supplier, $period, null, 500, true);
        self::assertSame(2, $page->scannedCount, 'Stránka obsahuje oba řádky storna.');
        $reverse = $writer->prepare('UPDATE journal_entries SET reversed_by=? WHERE supplier_id=? AND id=?');
        $writer->beginTransaction();
        $error = null;
        try { $reverse->execute([$reversal, $supplier, $original]); }
        catch (\PDOException $e) { $error = (int) $e->errorInfo[1]; }
        self::assertSame(1205, $error, 'Storno zápisu minulého období zápisem stránky čeká na zachycení stránky.');
        $reverse->execute([$correction, $supplier, $outside]);
        self::assertSame(1, $reverse->rowCount(), 'Storno mimo stránku zámky stránky nedrží.');
        $writer->rollBack();
        $pdo->rollBack();
    }

    /** Firma s obdobími 2024 a 2025 a účty fondu; vrací [firma, 2024, 2025, tvorba zápisu zúčtování (období, datum, strana 648)]. */
    private function company(): array
    {
        $pdo = $this->db->pdo();
        $pdo->exec("INSERT INTO supplier(company_name,street,city,zip,email,country_id,default_currency_id,default_vat_rate_id,accounting_mode)
            SELECT 'Syntetický spolek zámky J6','Test 1','Test','10000','j6-locks@example.com',country_id,default_currency_id,default_vat_rate_id,'double_entry'
            FROM supplier ORDER BY id LIMIT 1");
        $this->supplier = $supplier = (int) $pdo->lastInsertId();
        $periods = $this->container->get(AccountingPeriodRepository::class);
        $prior = $periods->create($supplier, 2024, '2024-01-01', '2024-12-31');
        $period = $periods->create($supplier, 2025, '2025-01-01', '2025-12-31');
        $pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id,effective_from,accounting_framework) VALUES(?,'2024-01-01','cz_504')")->execute([$supplier]);
        $account = [];
        foreach (['911' => 'equity', NonprofitTaxSnapshotBatchReader::FUND_RELEASE_ACCOUNT => 'revenue'] as $code => $type) {
            $pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
                ->execute([$supplier, (string) $code, 'Syntetický účet ' . $code, $type]);
            $account[$code] = (int) $pdo->lastInsertId();
        }
        $release = $account[NonprofitTaxSnapshotBatchReader::FUND_RELEASE_ACCOUNT];
        $entry = function (int $periodId, string $date, string $releaseSide) use ($pdo, $supplier, $release, $account): int {
            $pdo->prepare("INSERT INTO journal_entries(supplier_id,period_id,entry_date,source_type,description,posted_at) VALUES(?,?,?,'manual','Syntetický zápis',NOW())")
                ->execute([$supplier, $periodId, $date]);
            $id = (int) $pdo->lastInsertId();
            $pdo->prepare('INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount,pair_no) VALUES(?,?,1,?,?,200,1),(?,?,2,?,?,200,1)')
                ->execute([$supplier, $id, $release, $releaseSide, $supplier, $id, $account['911'], $releaseSide === 'credit' ? 'debit' : 'credit']);
            return $id;
        };
        return [$supplier, $prior, $period, $entry];
    }

    /** Commit dat a druhé spojení s krátkým čekáním na zámek. */
    private function writer(): PDO
    {
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) $pdo->commit();
        $this->other = Connection::withoutSharedTestConnection(static fn (): Connection => Bootstrap::buildContainer()->get(Connection::class));
        $writer = $this->other->pdo();
        self::assertNotSame($pdo->query('SELECT CONNECTION_ID()')->fetchColumn(), $writer->query('SELECT CONNECTION_ID()')->fetchColumn());
        $writer->exec('SET SESSION innodb_lock_wait_timeout=1');

        return $writer;
    }
}
