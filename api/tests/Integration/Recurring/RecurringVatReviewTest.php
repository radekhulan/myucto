<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Recurring;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\RecurringTemplateRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Šablona z doby neplátcovství nesmí po registraci k DPH tiše fakturovat bez daně. */
#[Group('integration')]
final class RecurringVatReviewTest extends TestCase
{
    private Connection $db;
    private RecurringTemplateRepository $repo;
    private int $supplierId;
    private int $clientId;
    private int $currencyId;
    private int $userId;
    private int $zeroRate;
    private int $standardRate;

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $this->repo = $container->get(RecurringTemplateRepository::class);
        $pdo = $this->db->pdo();
        $one = static fn (string $sql): int => (int) $pdo->query($sql)->fetchColumn();
        $this->userId = $one('SELECT id FROM users ORDER BY id LIMIT 1');
        $this->zeroRate = $one("SELECT id FROM vat_rates WHERE country = 'CZ' AND rate_percent = 0 AND is_reverse_charge = 0 LIMIT 1");
        $this->standardRate = $one("SELECT id FROM vat_rates WHERE country = 'CZ' AND rate_percent = 21 LIMIT 1");
        $country = $one("SELECT id FROM countries WHERE iso2 = 'CZ'");
        $currency = $one("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1");
        $pdo->beginTransaction();
        $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id, is_vat_payer)
             VALUES ("Nový plátce test s.r.o.", "Testovací 1", "Praha", "11000", ?, "vat-review@example.com", ?, ?, 1)'
        )->execute([$country, $currency, $this->standardRate]);
        $this->supplierId = (int) $pdo->lastInsertId();
        $this->currencyId = $currency;
        $pdo->prepare('DELETE FROM supplier_vat_status_history WHERE supplier_id = ?')->execute([$this->supplierId]);
        $pdo->prepare(
            'INSERT INTO supplier_vat_status_history (supplier_id, effective_from, is_vat_payer) VALUES (?, "2020-01-01", 0), (?, "2027-01-01", 1)'
        )->execute([$this->supplierId, $this->supplierId]);
        $pdo->prepare(
            'INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, currency_default_id, main_email)
             VALUES (?, "Odběratel test", "Testovací 2", "Praha", "11000", ?, ?, "odberatel@example.com")'
        )->execute([$this->supplierId, $country, $currency]);
        $this->clientId = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if ($this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    public function testReportsOnlyZeroRatedTemplatesCarriedOverFromNonPayer(): void
    {
        $reported = $this->template();
        $beforeRegistration = $this->template(nextRun: '2026-12-31');
        $taxDateBefore = $this->template(taxDateMode: 'previous_month_last_day');
        $rated = $this->template(rate: $this->standardRate);
        $confirmedExempt = $this->template(classification: '3');
        $reverseCharge = $this->template(reverseCharge: true);
        $createdAsPayer = $this->template(createdAt: '2027-02-01 10:00:00', nextRun: '2027-03-01');

        self::assertSame([$reported], $this->repo->vatReviewIds($this->supplierId));
        self::assertSame([], $this->repo->vatReviewIds($this->supplierId, [
            $beforeRegistration, $taxDateBefore, $rated, $confirmedExempt, $reverseCharge, $createdAsPayer,
        ]));
        self::assertSame([], $this->repo->vatReviewIds($this->supplierId, []));
    }

    public function testSelectingRateClearsTheReport(): void
    {
        $id = $this->template();
        self::assertSame([$id], $this->repo->vatReviewIds($this->supplierId));
        $this->items($id, $this->standardRate, null);
        self::assertSame([], $this->repo->vatReviewIds($this->supplierId));
    }

    private function template(
        string $nextRun = '2027-01-01',
        string $taxDateMode = 'same_as_issue',
        ?int $rate = null,
        ?string $classification = null,
        bool $reverseCharge = false,
        string $createdAt = '2026-06-01 10:00:00',
    ): int {
        $id = $this->repo->create([
            'supplier_id' => $this->supplierId, 'client_id' => $this->clientId, 'name' => 'Paušál',
            'frequency' => 'monthly', 'end_of_month' => false, 'day_of_month' => 1, 'anchor_date' => $nextRun,
            'next_run_date' => $nextRun, 'invoice_type' => 'invoice', 'currency_id' => $this->currencyId,
            'language' => 'cs', 'payment_method' => 'bank_transfer', 'reverse_charge' => $reverseCharge,
            'payment_due_days' => 14, 'tax_date_mode' => $taxDateMode,
            'increment_month_in_descriptions' => false, 'auto_issue' => false, 'auto_send_email' => false,
        ], $this->userId);
        $this->db->pdo()->prepare('UPDATE recurring_invoice_templates SET created_at = ? WHERE id = ?')->execute([$createdAt, $id]);
        $this->items($id, $rate ?? $this->zeroRate, $classification);
        return $id;
    }

    private function items(int $templateId, int $rate, ?string $classification): void
    {
        $this->repo->replaceItems($templateId, [[
            'description' => 'Paušál', 'quantity' => 1.0, 'unit' => 'měs', 'unit_price_without_vat' => 1000.0,
            'vat_rate_id' => $rate, 'vat_classification_code' => $classification, 'order_index' => 0,
        ]]);
    }
}
