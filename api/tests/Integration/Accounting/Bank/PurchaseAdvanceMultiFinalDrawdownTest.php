<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting\Bank;

use MyInvoice\Action\PurchaseInvoice\GetPurchaseInvoiceAction;
use MyInvoice\Action\PurchaseInvoice\LinkAdvancePurchaseInvoiceAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Accounting\Reports\SaldoService;
use MyInvoice\Service\Invoice\CreditNoteOffsetService;
use PHPUnit\Framework\Attributes\Group;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Jednu poskytnutou zálohu čerpá víc konečných faktur (issue #531).
 *
 * První faktura zálohu váže hlavičkou, další ji čerpají ze zbytku řádkem čerpání. Každé
 * čerpání se zaúčtuje 321 MD / 314 D: 314 v korunách úhrady zálohy, 321 kurzem konečné
 * faktury a rozdíl na 563/663 (tady kurzový zisk 663, záloha byla levnější). Zbytek zálohy je vidět na záloze, vyčerpaná záloha odmítne
 * další vazbu srozumitelnou chybou místo chyby unikátního klíče.
 */
#[Group('integration')]
final class PurchaseAdvanceMultiFinalDrawdownTest extends BankPostingTestCase
{
    private int $eurId = 0;
    private int $vatRateId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $id = (int) ($this->db->pdo()->query("SELECT id FROM currencies WHERE code='EUR' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $this->eurId = $id !== 0 ? $id : $this->currencyRow($this->supplierId, 'EUR');
        $this->vatRateId = (int) $this->db->pdo()->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn();
    }

    public function testEurAdvancePaidInCzkIsDrawnByTwoFinalsWithExchangeDifferences(): void
    {
        $vendor = $this->client('Dodavatel kreditu EUR');
        $advance = $this->document('ZF-KREDIT-1', $vendor, 300.00, 25.00, 'advance', $this->eurId);
        $tx = $this->transaction($this->statement(), -7350.00, ['match_status' => 'manual', 'currency' => 'CZK']);
        $this->paymentMatch($tx, $advance, 7350.00);
        self::assertSame('posted', $this->service->handleTransaction($tx, $this->userId)['action']);

        $f1 = $this->document('FA-KREDIT-1', $vendor, 100.00, 25.50, 'invoice', $this->eurId);
        self::assertSame(200, $this->link($f1, $advance)['status']);
        $l1 = $this->post($f1);
        self::assertEqualsWithDelta(2450.00, $l1['314']['credit'] ?? 0.0, 0.001, '100 EUR zálohy v korunách úhrady (24,50).');
        self::assertEqualsWithDelta(2550.00 + 2550.00, $l1['321']['debit'] + $l1['321']['credit'], 0.001);
        self::assertEqualsWithDelta(100.00, $l1['663']['credit'] ?? 0.0, 0.001, 'Záloha za 24,50 vyrovnala závazek v kurzu 25,50: kurzový zisk.');

        $f2 = $this->document('FA-KREDIT-2', $vendor, 100.00, 26.00, 'invoice', $this->eurId);
        $second = $this->link($f2, $advance);
        self::assertSame(200, $second['status'], json_encode($second['body']));
        $l2 = $this->post($f2);
        self::assertEqualsWithDelta(2450.00, $l2['314']['credit'] ?? 0.0, 0.001);
        self::assertEqualsWithDelta(2600.00, $l2['321']['debit'] ?? 0.0, 0.001, 'Čerpání odúčtuje závazek kurzem faktury.');
        self::assertEqualsWithDelta(150.00, $l2['663']['credit'] ?? 0.0, 0.001);
        self::assertEqualsWithDelta(0.00, (float) $this->column($f2, 'amount_to_pay'), 0.001, 'Faktura je celá uhrazená zálohou.');

        $balance = $this->find($advance)['advance_balance'];
        self::assertEqualsWithDelta(300.00, $balance['paid'], 0.001);
        self::assertEqualsWithDelta(200.00, $balance['drawn'], 0.001);
        self::assertEqualsWithDelta(100.00, $balance['remaining'], 0.001, 'Zbytek zálohy je vidět na záloze.');
        self::assertCount(2, $this->find($advance)['settled_by_all']);

        // Třetí faktura je vyšší než zbytek: čerpá jen 100 EUR, 50 EUR zůstane k úhradě.
        $f3 = $this->document('FA-KREDIT-3', $vendor, 150.00, 26.00, 'invoice', $this->eurId);
        self::assertSame(200, $this->link($f3, $advance)['status']);
        self::assertEqualsWithDelta(50.00, (float) $this->column($f3, 'amount_to_pay'), 0.001);
        $l3 = $this->post($f3);
        self::assertEqualsWithDelta(2450.00, $l3['314']['credit'] ?? 0.0, 0.001);

        self::assertEqualsWithDelta(0.00, $this->balance314($advance, [$f1, $f2, $f3], $tx), 0.001, 'Záloha je na 314 celá vyčerpaná.');
        self::assertNull($this->saldoItem($advance), 'Saldokonto zálohu uzavře.');

        // Zbylých 50 EUR vyrovná dobropis: na 321 nezbude nic, i když 314 nese zálohu v jiném kurzu.
        $credit = $this->document('DOB-KREDIT-3', $vendor, -50.00, 26.00, 'credit_note', $this->eurId);
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET parent_purchase_invoice_id = ? WHERE id = ?')->execute([$f3, $credit]);
        $this->post($credit);
        self::assertNull($this->container->get(CreditNoteOffsetService::class)->applyForPurchase($this->supplierId, $credit, $this->userId)['reason']);
        foreach ([$f3, $credit] as $id) {
            $document = $this->find($id);
            self::assertSame(['paid', false], [$document['status'], $document['mark_paid_unposted']], (string) $document['vendor_invoice_number']);
        }

        $f4 = $this->document('FA-KREDIT-4', $vendor, 10.00, 26.00, 'invoice', $this->eurId);
        $refused = $this->link($f4, $advance);
        self::assertSame(409, $refused['status']);
        self::assertSame('advance_settled', $refused['body']['error']['code'] ?? null, json_encode($refused['body']));
        self::assertStringNotContainsString('uq_pi_advance_link', json_encode($refused['body']));
        self::assertStringContainsString('čerpaná', (string) ($refused['body']['error']['message'] ?? ''));
    }

    /** Kroky z issue: záloha 300 EUR zaplacená z eurového účtu kurzem 25, faktury kurzem 25,5 a 26. */
    public function testEurAdvancePaidFromEurAccountIsDrawnBySecondFinal(): void
    {
        $vendor = $this->client('Dodavatel kreditu EUR účet');
        $advance = $this->document('ZF-KREDIT-EUR', $vendor, 300.00, 25.00, 'advance', $this->eurId);
        $this->container->get(\MyInvoice\Repository\AccountingSupplierSettingsRepository::class)->setFxRateMode($this->supplierId, 'daily');
        $this->db->pdo()->prepare(
            'INSERT INTO exchange_rates (rate_date, currency_code, rate) VALUES (?, "EUR", 25.00) ON DUPLICATE KEY UPDATE rate = VALUES(rate)'
        )->execute([self::YEAR . '-06-15']);
        $stmt = $this->statement();
        $this->db->pdo()->prepare("UPDATE bank_statements SET currency = 'EUR' WHERE id = ?")->execute([$stmt]);
        $this->db->pdo()->prepare("UPDATE supplier_bank_accounts SET analytic_suffix = NULL WHERE supplier_id = ? AND analytic_suffix = '003'")
            ->execute([$this->supplierId]);
        $this->db->pdo()->prepare(
            "INSERT INTO supplier_bank_accounts
                (supplier_id, label, account_number, bank_code, bank_code_norm, currency,
                 account_canonical, kind, analytic_suffix, source, is_active)
             VALUES (?, 'Test EUR', ?, ?, ?, 'EUR', ?, 'current', '003', 'manual', 1)
             ON DUPLICATE KEY UPDATE analytic_suffix = VALUES(analytic_suffix), is_active = 1"
        )->execute([$this->supplierId, self::ACCOUNT, self::BANK_CODE, self::BANK_CODE, self::ACCOUNT]);
        $tx = $this->transaction($stmt, -300.00, ['match_status' => 'manual', 'currency' => 'EUR']);
        $this->paymentMatch($tx, $advance, 300.00);
        self::assertSame('posted', $this->service->handleTransaction($tx, $this->userId)['action']);

        $f1 = $this->document('FA-KREDIT-EUR-1', $vendor, 100.00, 25.50, 'invoice', $this->eurId);
        self::assertSame(200, $this->link($f1, $advance)['status']);
        $l1 = $this->post($f1);
        self::assertEqualsWithDelta(2500.00, $l1['314']['credit'] ?? 0.0, 0.001);
        self::assertEqualsWithDelta(50.00, $l1['663']['credit'] ?? 0.0, 0.001);

        $f2 = $this->document('FA-KREDIT-EUR-2', $vendor, 100.00, 26.00, 'invoice', $this->eurId);
        $second = $this->link($f2, $advance);
        self::assertSame(200, $second['status'], json_encode($second['body']));
        $l2 = $this->post($f2);
        self::assertEqualsWithDelta(2500.00, $l2['314']['credit'] ?? 0.0, 0.001);
        self::assertEqualsWithDelta(2600.00, $l2['321']['debit'] ?? 0.0, 0.001);
        self::assertEqualsWithDelta(100.00, $l2['663']['credit'] ?? 0.0, 0.001);
        self::assertEqualsWithDelta(100.00, $this->find($advance)['advance_balance']['remaining'], 0.001);
    }

    public function testCzkAdvanceIsDrawnByTwoFinals(): void
    {
        $vendor = $this->client('Dodavatel kreditu Kč');
        $advance = $this->document('ZF-KREDIT-CZK', $vendor, 1000.00, 1.00, 'advance', $this->currencyId);
        $tx = $this->transaction($this->statement(), -1000.00, ['match_status' => 'manual']);
        $this->paymentMatch($tx, $advance, 1000.00);
        self::assertSame('posted', $this->service->handleTransaction($tx, $this->userId)['action']);

        $f1 = $this->document('FA-KREDIT-CZK-1', $vendor, 600.00, 1.00, 'invoice', $this->currencyId);
        self::assertSame(200, $this->link($f1, $advance)['status']);
        self::assertEqualsWithDelta(600.00, $this->post($f1)['314']['credit'] ?? 0.0, 0.001);

        $f2 = $this->document('FA-KREDIT-CZK-2', $vendor, 600.00, 1.00, 'invoice', $this->currencyId);
        $candidates = $this->container->get(PurchaseInvoiceRepository::class)->advanceCandidates($f2, $this->supplierId);
        $offered = array_values(array_filter($candidates, static fn (array $c): bool => $c['id'] === $advance));
        self::assertCount(1, $offered, 'Částečně čerpaná záloha se nabízí k propojení.');
        self::assertEqualsWithDelta(400.00, $offered[0]['remaining'], 0.001);

        self::assertSame(200, $this->link($f2, $advance)['status']);
        self::assertEqualsWithDelta(400.00, (float) $this->column($f2, 'advance_paid_amount'), 0.001);
        $l2 = $this->post($f2);
        self::assertEqualsWithDelta(400.00, $l2['314']['credit'] ?? 0.0, 0.001);
        self::assertArrayNotHasKey('563', $l2);
        self::assertNull($this->saldoItem($advance));
        self::assertEqualsWithDelta(0.00, $this->find($advance)['advance_balance']['remaining'], 0.001);
    }

    /** @return array{status:int, body:array<string,mixed>} */
    private function link(int $finalId, int $advanceId): array
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/purchase-invoices/' . $finalId . '/link-advance')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withParsedBody(['advance_id' => $advanceId]);
        $response = $this->container->get(LinkAdvancePurchaseInvoiceAction::class)($request, new Psr7Response(), ['id' => (string) $finalId]);
        $response->getBody()->rewind();
        return ['status' => $response->getStatusCode(), 'body' => (array) json_decode((string) $response->getBody(), true)];
    }

    /** @return array<string,mixed> */
    private function find(int $id): array
    {
        return (array) $this->container->get(PurchaseInvoiceRepository::class)->find($id, $this->supplierId);
    }

    /** @return array<string,array{debit:float,credit:float}> */
    private function post(int $id): array
    {
        return $this->linesByAccountCode($this->posting->postDocument(
            $this->supplierId,
            'purchase_invoice',
            $id,
            $this->posting->buildFromPurchaseInvoice($this->supplierId, $id),
            ['entry_date' => self::YEAR . '-06-20'],
        ));
    }

    private function column(int $id, string $column): mixed
    {
        return $this->db->pdo()->query("SELECT {$column} FROM purchase_invoices WHERE id = {$id}")->fetchColumn();
    }

    /** @param list<int> $finals */
    private function balance314(int $advance, array $finals, int $txId): float
    {
        $ids = implode(',', $finals);
        return round((float) $this->db->pdo()->query(
            "SELECT COALESCE(SUM(CASE WHEN l.side = 'debit' THEN l.amount ELSE -l.amount END), 0)
               FROM journal_entry_lines l
               JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
               JOIN chart_of_accounts a ON a.id = l.account_id
              WHERE e.supplier_id = {$this->supplierId} AND e.reversed_by IS NULL AND a.account_code LIKE '314%'
                AND ((e.source_type = 'purchase_invoice' AND e.source_id IN ({$ids}))
                     OR (e.source_type = 'bank' AND e.source_id = {$txId}))"
        )->fetchColumn(), 2);
    }

    /** @return array<string,mixed>|null */
    private function saldoItem(int $advance): ?array
    {
        $report = $this->container->get(SaldoService::class)->build($this->supplierId, $this->periodId, self::YEAR . '-12-31', '314');
        foreach ($report['accounts'] as $block) {
            foreach ($block['partners'] as $partner) {
                foreach ($partner['items'] as $item) {
                    if ($item['doc_type'] === 'purchase_invoice' && $item['doc_id'] === $advance) {
                        return $item;
                    }
                }
            }
        }
        return null;
    }

    private function document(string $number, int $vendor, float $total, float $rate, string $kind, int $currencyId): int
    {
        $issue = self::YEAR . '-06-10';
        $this->db->pdo()->prepare(
            'INSERT INTO purchase_invoices
                (supplier_id, vendor_id, vendor_invoice_number, varsymbol, vendor_snapshot, document_kind, vat_deduction,
                 issue_date, tax_date, due_date, received_at, currency_id, exchange_rate, reverse_charge, is_fixed_asset,
                 total_without_vat, total_vat, total_with_vat, status, vat_classification_code, created_by)
             VALUES (?, ?, ?, ?, "{}", ?, "none", ?, ?, ?, ?, ?, ?, 0, 0, ?, 0, ?, "booked", "40", ?)'
        )->execute([
            $this->supplierId, $vendor, $number, $number, $kind, $issue, $issue, $issue, $issue, $currencyId,
            $currencyId === $this->currencyId ? null : $rate, $total, $total, $this->userId,
        ]);
        $id = (int) $this->db->pdo()->lastInsertId();
        $this->db->pdo()->prepare(
            "INSERT INTO purchase_invoice_items
                (purchase_invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id,
                 vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index)
             VALUES (?, 'Kredit služby', 1, 'ks', ?, ?, 0, ?, 0, ?, 0)"
        )->execute([$id, $total, $this->vatRateId, $total, $total]);
        return $id;
    }
}
