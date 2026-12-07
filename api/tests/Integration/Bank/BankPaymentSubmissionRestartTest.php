<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Bank;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\BankConnectionRepository;
use MyInvoice\Repository\BankPaymentOrderSubmissionRepository;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Jistě odmítnutý příkaz bez přijatých plateb lze odeslat znovu ve stejném záznamu.
 * Podmíněný zápis pustí jen jeden restart a nikdy záznam, ze kterého banka něco přijala.
 */
#[Group('integration')]
final class BankPaymentSubmissionRestartTest extends TestCase
{
    private Connection $db;
    private PDO $pdo;
    private BankPaymentOrderSubmissionRepository $repository;
    private int $supplierId = 0;
    private int $currencyId = 0;
    private int $connectionId = 0;
    private int $orderId = 0;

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
        $this->repository = new BankPaymentOrderSubmissionRepository($this->db);
        $this->pdo->prepare("INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, decimals, is_active, is_default,
                account_number, bank_code) VALUES (?, 'XTS', 'XTS', 'X', 'Test', 'Test', 2, 1, 0, '1000000005', '2250')")
            ->execute([$this->supplierId]);
        $this->currencyId = (int) $this->pdo->lastInsertId();
        $this->connectionId = (new BankConnectionRepository($this->db))->ensure($this->supplierId, $this->currencyId, 'creditas');
        $this->pdo->prepare("INSERT INTO payment_orders (supplier_id, currency, payer_currency_id, payer_account_number, payer_bank_code,
                payment_date, total_amount, item_count, mark_paid) VALUES (?, 'CZK', ?, '1000000005', '2250', ?, 300.00, 1, 0)")
            ->execute([$this->supplierId, $this->currencyId, date('Y-m-d')]);
        $this->orderId = (int) $this->pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (!isset($this->pdo)) return;
        $this->pdo->prepare('DELETE FROM bank_payment_order_submissions WHERE supplier_id = ? AND payment_order_id = ?')
            ->execute([$this->supplierId, $this->orderId]);
        $this->pdo->prepare('DELETE FROM payment_orders WHERE supplier_id = ? AND id = ?')->execute([$this->supplierId, $this->orderId]);
        $this->pdo->prepare('DELETE FROM bank_connections WHERE supplier_id = ? AND id = ?')->execute([$this->supplierId, $this->connectionId]);
        $this->pdo->prepare('DELETE FROM currencies WHERE supplier_id = ? AND id = ?')->execute([$this->supplierId, $this->currencyId]);
        $this->db->close();
    }

    public function testRejectedAttemptRestartsOnceAndClearsBankReason(): void
    {
        $id = $this->rejectedAttempt(null);

        $first = $this->repository->restartRejected($this->supplierId, $id, $this->orderId, $this->connectionId, 'creditas', str_repeat('b', 64), null);
        $second = $this->repository->restartRejected($this->supplierId, $id, $this->orderId, $this->connectionId, 'creditas', str_repeat('c', 64), null);

        self::assertTrue($first['created']);
        self::assertSame('unknown', $first['submission']['status']);
        self::assertSame('submission_started', $first['submission']['error_code']);
        self::assertNull($first['submission']['provider_error']);
        self::assertFalse($second['created']);
        self::assertSame(str_repeat('b', 64), $this->pdo->query("SELECT payload_hash FROM bank_payment_order_submissions WHERE id = {$id}")->fetchColumn());
    }

    public function testAttemptWithAcceptedPaymentsIsNeverRestarted(): void
    {
        $id = $this->rejectedAttempt(1);

        $result = $this->repository->restartRejected($this->supplierId, $id, $this->orderId, $this->connectionId, 'creditas', str_repeat('b', 64), null);

        self::assertFalse($result['created']);
        self::assertSame('rejected', $result['submission']['status']);
    }

    private function rejectedAttempt(?int $accepted): int
    {
        $attempt = $this->repository->begin($this->supplierId, $this->orderId, $this->connectionId, 'creditas', str_repeat('a', 64), null);
        $id = (int) $attempt['submission']['id'];
        $this->repository->fail($this->supplierId, $id, 'rejected', 'payment_rejected', $accepted, 1, 404,
            ['code' => 'WSO2_0_UNKNOWN_ERROR', 'scope' => null, 'message' => 'Synthetic gateway error']);
        return $id;
    }
}
