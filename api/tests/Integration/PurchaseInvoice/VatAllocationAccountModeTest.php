<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\PurchaseInvoice;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\TestCase;

final class VatAllocationAccountModeTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private PurchaseInvoiceRepository $repo;
    private int $supplierId = 0;
    private int $currencyId = 0;
    private int $vatRateId = 0;
    private int $userId = 0;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $this->repo = $container->get(PurchaseInvoiceRepository::class);

        $pdo = $this->db->pdo();
        $source = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->currencyId = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $this->vatRateId = (int) ($pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($source === 0 || $this->currencyId === 0 || $this->vatRateId === 0 || $this->userId === 0) {
            $this->markTestSkipped('Chybí základní data v DB.');
        }

        $pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier($pdo, $source);
        $pdo->prepare('DELETE FROM chart_of_accounts WHERE supplier_id = ?')->execute([$this->supplierId]);
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    public function testTaxEvidenceSplitsLeasingWithoutChartOfAccounts(): void
    {
        $this->mode('tax_evidence');
        $purchaseId = $this->leasingInvoice();

        $this->repo->replaceVatAllocations($purchaseId, $this->supplierId, $this->leasingSplit('518', '395'));

        $rows = $this->repo->vatAllocationsFor($purchaseId, $this->supplierId);
        self::assertCount(2, $rows);
        self::assertSame(['deductible', 'not_expense'], array_column($rows, 'tax_treatment'));
        self::assertNull($this->db->pdo()->query("SELECT MAX(account_code) FROM purchase_invoice_vat_allocations WHERE purchase_invoice_id = {$purchaseId}")->fetchColumn() ?: null);
        self::assertEqualsWithDelta(4868.67, (float) $rows[0]['total_amount'], 0.001);
        self::assertEqualsWithDelta(1217.17, (float) $rows[1]['total_amount'], 0.001);
    }

    public function testTaxEvidenceAcceptsAllocationWithoutAccount(): void
    {
        $this->mode('tax_evidence');
        $purchaseId = $this->leasingInvoice();

        $this->repo->replaceVatAllocations($purchaseId, $this->supplierId, $this->leasingSplit('', ''));

        self::assertCount(2, $this->repo->vatAllocationsFor($purchaseId, $this->supplierId));
    }

    public function testDoubleEntryStillRequiresActiveAccount(): void
    {
        $this->mode('double_entry');
        $purchaseId = $this->leasingInvoice();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('neaktivní nebo neexistující účet');
        $this->repo->replaceVatAllocations($purchaseId, $this->supplierId, $this->leasingSplit('518', '395'));
    }

    private function mode(string $mode): void
    {
        $this->db->pdo()->prepare('UPDATE supplier SET accounting_mode = ? WHERE id = ?')->execute([$mode, $this->supplierId]);
    }

    private function leasingInvoice(): int
    {
        $pdo = $this->db->pdo();
        $czId = (int) $pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn();
        $pdo->prepare(
            'INSERT INTO clients
                (supplier_id, company_name, street, city, zip, country_id, dic, main_email,
                 language, currency_default_id, is_customer, is_vendor)
             VALUES (?, "Leasingová společnost", "Test 1", "Praha", "11000", ?, "CZ12345678", "test@example.com", "cs", ?, 0, 1)'
        )->execute([$this->supplierId, $czId, $this->currencyId]);
        $vendorId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO purchase_invoices
                (supplier_id, vendor_id, vendor_invoice_number, document_kind, issue_date, tax_date,
                 due_date, received_at, currency_id, reverse_charge, vendor_snapshot,
                 total_without_vat, total_vat, total_with_vat, status, vat_classification_code,
                 vat_deduction, created_by)
             VALUES (?, ?, "LEAS-555", "invoice", "2026-01-15", "2026-01-15", "2026-01-15", "2026-01-15", ?, 0, "{}",
                     5029.62, 1056.22, 6085.84, "received", "40", "full", ?)'
        )->execute([$this->supplierId, $vendorId, $this->currencyId, $this->userId]);
        $purchaseId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO purchase_invoice_items
                (purchase_invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id,
                 vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index)
             VALUES (?, 'Operativní leasing', 1, 'ks', 5029.62, ?, 21, 5029.62, 1056.22, 6085.84, 0)"
        )->execute([$purchaseId, $this->vatRateId]);

        return $purchaseId;
    }

    /** @return list<array<string, mixed>> */
    private function leasingSplit(string $businessAccount, string $personalAccount): array
    {
        return [
            [
                'description' => 'Podnikatelská část', 'usage_type' => 'business', 'vat_rate' => 21,
                'base_amount' => 4023.69, 'vat_amount' => 844.98, 'total_amount' => 4868.67,
                'vat_deduction' => 'full', 'tax_treatment' => 'deductible', 'account_code' => $businessAccount,
            ],
            [
                'description' => 'Osobní spotřeba', 'usage_type' => 'personal', 'vat_rate' => 21,
                'base_amount' => 1005.93, 'vat_amount' => 211.24, 'total_amount' => 1217.17,
                'vat_deduction' => 'none', 'tax_treatment' => 'not_expense', 'account_code' => $personalAccount,
            ],
        ];
    }
}
