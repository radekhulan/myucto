<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\{AccountingPeriodRepository, SaldoRepository};
use MyInvoice\Service\Accounting\{ChartOfAccountsSeeder, PostingService};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Zamykající čtení saldokonta jedné firmy nesmí zdržet zápis jiné firmy (issue #656).
 *
 * Test nastaví nulové statistiky, jaké mají tabulky krátce po hromadném vložení. Bez vynucených
 * indexů s nimi optimalizátor zvolí úplné čtení a zamkne řádky všech firem.
 */
final class SaldoCurrentReadLockScopeTest extends TestCase
{
    private Connection $db;
    private ContainerInterface $container;
    private ?ContainerInterface $other = null;
    /** @var array<string,array{supplier:int,client:int,invoice:int,purchase:int,payment:int,entry:int}> */
    private array $firms = [];
    private ?int $statement = null;

    protected function setUp(): void
    {
        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class);
        $this->db->pdo()->beginTransaction();
        foreach (['reader', 'writer'] as $firm) {
            $this->firms[$firm] = $this->firm($firm);
        }
        $this->db->pdo()->commit();
        $this->zeroStatistics();
        $this->other = Connection::withoutSharedTestConnection(static function (): ContainerInterface {
            $container = Bootstrap::buildContainer();
            $container->get(Connection::class)->pdo()->exec('SET SESSION innodb_lock_wait_timeout=1');
            return $container;
        });
    }

    protected function tearDown(): void
    {
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($this->other !== null) {
            $other = $this->other->get(Connection::class);
            if ($other->pdo()->inTransaction()) $other->pdo()->rollBack();
            $other->close();
        }
        if ($this->statement !== null) {
            $pdo->prepare('DELETE FROM invoice_payments WHERE bank_transaction_id IN (SELECT id FROM bank_transactions WHERE statement_id=?)')->execute([$this->statement]);
            $pdo->prepare('DELETE FROM bank_statements WHERE id=?')->execute([$this->statement]);
        }
        foreach ($this->firms as $firm) {
            foreach (['activity_log', 'journal_entries', 'invoice_payments', 'invoices', 'purchase_invoices', 'clients'] as $table) {
                $pdo->prepare('DELETE FROM ' . $table . ' WHERE supplier_id=?')->execute([$firm['supplier']]);
            }
            $pdo->prepare('UPDATE supplier SET default_currency_id=(SELECT id FROM currencies WHERE supplier_id<>supplier.id ORDER BY id LIMIT 1) WHERE id=?')->execute([$firm['supplier']]);
            $pdo->prepare('DELETE FROM currencies WHERE supplier_id=?')->execute([$firm['supplier']]);
            $pdo->prepare('DELETE FROM supplier WHERE id=?')->execute([$firm['supplier']]);
        }
    }

    /** @return iterable<string,array{string}> */
    public static function documentTypes(): iterable
    {
        yield 'vydané' => ['invoice'];
        yield 'přijaté' => ['purchase_invoice'];
    }

    #[DataProvider('documentTypes')]
    public function testCurrentReadDoesNotBlockAnotherCompany(string $type): void
    {
        $reader = $this->firms['reader'];
        $writer = $this->firms['writer'];
        $saldo = $this->container->get(SaldoRepository::class);
        $account = $saldo->resolveAccount($reader['supplier'], $type === 'invoice' ? '311' : '321')['id'];
        $document = $type === 'invoice' ? $reader['invoice'] : $reader['purchase'];

        $this->db->pdo()->beginTransaction();
        $rows = $saldo->settlementComponentsBatch($reader['supplier'], $type, $account, [$document], '2096-12-31', true);
        self::assertSame([$document], array_keys($rows));
        if ($type === 'invoice') {
            self::assertCount(1, iterator_to_array($saldo->iterateOpenInvoiceItems($reader['supplier'], $account, '2096-12-31', [$document], true)));
        }

        $pdo = $this->other->get(Connection::class)->pdo();
        $pdo->beginTransaction();
        $this->invoice($pdo, $writer['supplier'], $writer['client']);
        $this->purchase($pdo, $writer['supplier'], $writer['client']);
        $pdo->prepare("INSERT INTO journal_entries(supplier_id,period_id,entry_date,document_no,description,source_type,posted_at)
            SELECT supplier_id,period_id,entry_date,'SYNTHETIC','Synthetic','manual',posted_at FROM journal_entries WHERE id=?")->execute([$writer['entry']]);
        $entry = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount)
            SELECT supplier_id,?,line_no,account_id,side,amount FROM journal_entry_lines WHERE entry_id=?')->execute([$entry, $writer['entry']]);
        $pdo->prepare('UPDATE invoice_payments SET amount=amount+1 WHERE id=?')->execute([$writer['payment']]);
        $pdo->prepare('UPDATE clients SET city=? WHERE id=?')->execute(['Synthetic', $writer['client']]);
        self::assertTrue($pdo->inTransaction());
    }

    /**
     * Zamykající čtení musí růst s počtem úhrad, ne s počtem úhrad krát počet faktur. Poddotaz
     * o čerpání zálohy odpočtovým řádkem s indexem firmy procházel pro každou úhradu všechny faktury.
     */
    public function testCurrentReadDoesNotScanAllInvoicesForEachPayment(): void
    {
        $reader = $this->firms['reader'];
        $pdo = $this->db->pdo();
        $count = 300;
        $pdo->beginTransaction();
        $pdo->prepare("INSERT INTO bank_statements(supplier_id,file_name,file_hash,account_number,statement_date) VALUES (?,'synthetic',?,'1','2096-02-01')")
            ->execute([$reader['supplier'], hash('sha256', random_bytes(16))]);
        $this->statement = (int) $pdo->lastInsertId();
        $transaction = $pdo->prepare("INSERT INTO bank_transactions(statement_id,posted_at,amount) VALUES (?,'2096-02-01',1000)");
        $payment = $pdo->prepare("INSERT INTO invoice_payments(supplier_id,invoice_id,bank_transaction_id,paid_on,amount,currency,source) VALUES (?,?,?,'2096-02-01',1000,'CZK','bank')");
        $entry = $pdo->prepare("INSERT INTO journal_entries(supplier_id,period_id,entry_date,document_no,description,source_type,source_id,posted_at)
            SELECT supplier_id,period_id,'2096-02-01','SYNTHETIC','Synthetic','bank',?,posted_at FROM journal_entries WHERE id=?");
        $lines = $pdo->prepare('INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount)
            SELECT supplier_id,?,line_no,account_id,IF(side=\'debit\',\'credit\',\'debit\'),1000 FROM journal_entry_lines WHERE entry_id=?');
        $item = $pdo->prepare("INSERT INTO invoice_items(invoice_id,description,quantity,unit_price_without_vat,vat_rate_id,vat_rate_snapshot,total_without_vat,total_vat,total_with_vat,order_index)
            SELECT ?,'Synthetic',1,10000,(SELECT MIN(id) FROM vat_rates),0,10000,0,10000,?");
        for ($i = 0; $i < $count; $i++) {
            $invoice = $this->invoice($pdo, $reader['supplier'], $reader['client']);
            $transaction->execute([$this->statement]);
            $bank = (int) $pdo->lastInsertId();
            $payment->execute([$reader['supplier'], $invoice, $bank]);
            $entry->execute([$bank, $reader['entry']]);
            $lines->execute([(int) $pdo->lastInsertId(), $reader['entry']]);
            for ($line = 0; $line < 5; $line++) {
                $item->execute([$invoice, $line]);
            }
        }
        $pdo->commit();
        $pdo->query('ANALYZE TABLE invoices, invoice_payments, invoice_items, journal_entries, journal_entry_lines')->fetchAll();

        $saldo = $this->container->get(SaldoRepository::class);
        $account = $saldo->resolveAccount($reader['supplier'], '311')['id'];
        $reads = static fn (): int => (int) array_sum(array_column(
            $pdo->query("SHOW SESSION STATUS WHERE Variable_name IN ('Handler_read_next','Handler_read_key','Handler_read_rnd_next')")->fetchAll(\PDO::FETCH_ASSOC),
            'Value',
        ));
        $pdo->beginTransaction();
        $before = $reads();
        self::assertCount(1, iterator_to_array($saldo->iterateOpenInvoiceItems($reader['supplier'], $account, '2096-12-31', [$reader['invoice']], true)));
        self::assertLessThan($count * 100, $reads() - $before);
    }

    private function zeroStatistics(): void
    {
        $pdo = $this->db->pdo();
        $tables = ['invoices', 'invoice_items', 'invoice_payments', 'purchase_invoices', 'payment_matches', 'cash_documents', 'clients',
            'journal_entries', 'journal_entry_lines', 'journal_document_postings', 'journal_entry_document_links',
            'journal_settlement_allocations', 'chart_of_accounts', 'accounting_account_definition_history'];
        try {
            $pdo->exec("UPDATE mysql.innodb_table_stats SET n_rows=0, clustered_index_size=1, sum_of_other_index_sizes=1
                WHERE database_name=DATABASE() AND table_name IN ('" . implode("','", $tables) . "')");
            $pdo->exec('FLUSH TABLES ' . implode(',', $tables));
        } catch (\PDOException $e) {
            self::markTestSkipped('Test potřebuje právo měnit statistiky InnoDB: ' . $e->getMessage());
        }
        self::assertSame(0, (int) $pdo->query("SELECT SUM(n_rows) FROM mysql.innodb_table_stats
            WHERE database_name=DATABASE() AND table_name IN ('" . implode("','", $tables) . "')")->fetchColumn());
    }

    /** @return array{supplier:int,client:int,invoice:int,purchase:int,payment:int,entry:int} */
    private function firm(string $name): array
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO supplier(company_name,street,city,zip,email,country_id,default_currency_id,default_vat_rate_id,accounting_mode)
            SELECT ?,'Test 1','Test','10000','lock-scope@example.com',country_id,default_currency_id,default_vat_rate_id,'double_entry' FROM supplier ORDER BY id LIMIT 1")
            ->execute(['Synthetic ' . $name]);
        $supplier = (int) $pdo->lastInsertId();
        // Měny jsou číselník firmy, společný řádek by zamykal cizí klíč faktury druhé firmy.
        $pdo->prepare("INSERT INTO currencies(supplier_id,code,label,symbol,name_cs,name_en) VALUES (?,'CZK','Synthetic','Kč','Synthetic','Synthetic')")->execute([$supplier]);
        $pdo->prepare('UPDATE supplier SET default_currency_id=? WHERE id=?')->execute([(int) $pdo->lastInsertId(), $supplier]);
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier);
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2096, '2096-01-01', '2096-12-31');
        $pdo->prepare("INSERT INTO clients(supplier_id,company_name,street,city,zip,country_id,main_email,currency_default_id)
            SELECT id,'Synthetic client','Test','Test','10000',country_id,'client@example.com',default_currency_id FROM supplier WHERE id=?")->execute([$supplier]);
        $client = (int) $pdo->lastInsertId();
        $invoice = $this->invoice($pdo, $supplier, $client);
        $purchase = $this->purchase($pdo, $supplier, $client);
        $entry = $this->post($this->container, $supplier, 'invoice', $invoice, '311', '602');
        $this->post($this->container, $supplier, 'purchase_invoice', $purchase, '518', '321');
        $pdo->prepare("INSERT INTO invoice_payments(supplier_id,invoice_id,paid_on,amount,currency,source) VALUES (?,?,'2096-06-30',1000,'CZK','manual')")
            ->execute([$supplier, $invoice]);
        $payment = (int) $pdo->lastInsertId();

        return compact('supplier', 'client', 'invoice', 'purchase', 'payment', 'entry');
    }

    private function invoice(\PDO $pdo, int $supplier, int $client): int
    {
        $pdo->prepare("INSERT INTO invoices(supplier_id,varsymbol,client_id,issue_date,due_date,currency_id,created_by,total_with_vat,status)
            SELECT id,?,?,'2096-01-01','2096-01-31',default_currency_id,(SELECT id FROM users ORDER BY id LIMIT 1),50000,'issued' FROM supplier WHERE id=?")
            ->execute([(string) random_int(1000000000, 1999999999), $client, $supplier]);
        return (int) $pdo->lastInsertId();
    }

    private function purchase(\PDO $pdo, int $supplier, int $vendor): int
    {
        $pdo->prepare("INSERT INTO purchase_invoices(supplier_id,vendor_id,vendor_invoice_number,varsymbol,issue_date,received_at,due_date,currency_id,created_by,total_with_vat,status,vendor_snapshot)
            SELECT id,?,?,?,'2096-01-01','2096-01-01','2096-01-31',default_currency_id,(SELECT id FROM users ORDER BY id LIMIT 1),50000,'received','{}' FROM supplier WHERE id=?")
            ->execute([$vendor, bin2hex(random_bytes(6)), (string) random_int(1000000000, 1999999999), $supplier]);
        return (int) $pdo->lastInsertId();
    }

    private function post(ContainerInterface $container, int $supplier, string $type, int $id, string $debit, string $credit): int
    {
        return $container->get(PostingService::class)->postDocument($supplier, $type, $id, [
            ['account_code' => $debit, 'side' => 'debit', 'amount' => 50000],
            ['account_code' => $credit, 'side' => 'credit', 'amount' => 50000],
        ], ['entry_date' => '2096-01-01', 'posted' => true]);
    }
}
