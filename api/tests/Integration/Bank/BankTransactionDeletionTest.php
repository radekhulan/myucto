<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Bank;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Bank\BankTransactionDeletion;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Smazání jednoho pohybu z bankovního API: duplicita bez vazeb zmizí i s propojením
 * importu, pohyb zaúčtovaný, spárovaný, s úhradou nebo z výpisu GPC zůstane.
 */
#[Group('integration')]
final class BankTransactionDeletionTest extends TestCase
{
    private Connection $db;
    private PDO $pdo;
    private int $supplierId = 0;
    /** @var list<int> */
    private array $statements = [];

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        try {
            $this->db = Bootstrap::buildContainer()->get(Connection::class);
            $this->pdo = $this->db->pdo();
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }
        $this->supplierId = (int) ($this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($this->supplierId === 0) $this->markTestSkipped('Testovací DB nemá firmu.');
        $this->pdo->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (!isset($this->pdo)) return;
        if ($this->pdo->inTransaction()) $this->pdo->rollBack();
        $this->db->close();
    }

    public function testDuplicateFromApiIsDeletedWithItsImportLink(): void
    {
        $statement = $this->statement('bank_api');
        $txId = $this->transaction($statement, 'unmatched');
        $this->pdo->prepare('INSERT INTO bank_transaction_imports (statement_id, bank_transaction_id, import_fingerprint, supplier_id, original_statement_id) VALUES (?, ?, ?, ?, ?)')
            ->execute([$statement, $txId, hash('sha256', 'alias-' . $txId), $this->supplierId, $statement]);

        $result = (new BankTransactionDeletion($this->pdo))->delete($this->supplierId, $txId);

        self::assertSame($statement, $result['statement_id']);
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM bank_transactions WHERE id = {$txId}")->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM bank_transaction_imports WHERE bank_transaction_id = {$txId}")->fetchColumn());
    }

    public function testPostedTransactionStays(): void
    {
        $txId = $this->transaction($this->statement('bank_api'), 'unmatched');
        $period = (int) ($this->pdo->query("SELECT id FROM accounting_periods WHERE supplier_id = {$this->supplierId} ORDER BY id DESC LIMIT 1")->fetchColumn() ?: 0);
        if ($period === 0) $this->markTestSkipped('Testovací firma nemá účetní období.');
        $this->pdo->prepare("INSERT INTO journal_entries (supplier_id, period_id, entry_date, document_date, document_no, description, source_type, source_id)
                VALUES (?, ?, '2097-01-15', '2097-01-15', 'SYN-DEL', 'Syntetický zápis', 'bank', ?)")
            ->execute([$this->supplierId, $period, $txId]);

        $this->assertRefused($txId, 'zaúčtovaný');
    }

    public function testMatchedTransactionStays(): void
    {
        $this->assertRefused($this->transaction($this->statement('bank_api'), 'manual'), 'spárovaný');
    }

    public function testTransactionWithPaymentStays(): void
    {
        $txId = $this->transaction($this->statement('bank_api'), 'unmatched');
        $invoice = (int) ($this->pdo->query("SELECT id FROM invoices WHERE supplier_id = {$this->supplierId} ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        if ($invoice === 0) $this->markTestSkipped('Testovací firma nemá fakturu.');
        $this->pdo->prepare("INSERT INTO invoice_payments (supplier_id, invoice_id, paid_on, amount, currency, source, bank_transaction_id) VALUES (?, ?, '2097-01-15', 10.00, 'CZK', 'bank', ?)")
            ->execute([$this->supplierId, $invoice, $txId]);

        $this->assertRefused($txId, 'vazbu');
    }

    public function testTransactionFromBankDocumentStays(): void
    {
        $this->assertRefused($this->transaction($this->statement('gpc'), 'unmatched'), 'bankovního API');
    }

    private function assertRefused(int $txId, string $reason): void
    {
        try {
            (new BankTransactionDeletion($this->pdo))->delete($this->supplierId, $txId);
            self::fail('Pohyb se nesměl smazat.');
        } catch (\DomainException $e) {
            self::assertStringContainsString($reason, $e->getMessage());
            self::assertSame(409, $e->getCode());
        }
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM bank_transactions WHERE id = {$txId}")->fetchColumn());
    }

    private function statement(string $source): int
    {
        $this->pdo->prepare("INSERT INTO bank_statements (source, file_name, file_hash, supplier_id, account_number, bank_code, currency, statement_date, transaction_count)
                VALUES (?, 'synthetic', ?, ?, '1000000005', '2250', 'CZK', '2097-01-31', 1)")
            ->execute([$source, hash('sha256', $source . microtime(true) . random_int(0, PHP_INT_MAX)), $this->supplierId]);
        return $this->statements[] = (int) $this->pdo->lastInsertId();
    }

    private function transaction(int $statement, string $status): int
    {
        $this->pdo->prepare("INSERT INTO bank_transactions (statement_id, posted_at, amount, currency, bank_ref, import_fingerprint, match_status)
                VALUES (?, '2097-01-15', 24911.66, 'CZK', ?, ?, ?)")
            ->execute([$statement, 'SYN-' . $statement, hash('sha256', 'tx-' . $statement . '-' . random_int(0, PHP_INT_MAX)), $status]);
        return (int) $this->pdo->lastInsertId();
    }
}
