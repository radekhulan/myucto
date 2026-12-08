<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting\Bank;

use MyInvoice\Action\Bank\BankStatementAction;
use PHPUnit\Framework\Attributes\Group;

/**
 * Úhrada cizoměnové přijaté zálohy z účtu v jiné měně (issue #530).
 *
 * Záloha nemá předpis, úhrada proto kurzový rozdíl nevytváří: na účet zálohy 314 jde
 * skutečně zaplacená korunová částka a řádek nese cizoměnovou stopu uhrazené části zálohy.
 * Rozdíl proti kurzu konečné faktury vznikne až při čerpání zálohy.
 */
#[Group('integration')]
final class PurchaseAdvanceCrossCurrencyPaymentTest extends BankPostingTestCase
{
    private int $eurId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $id = (int) ($this->db->pdo()->query("SELECT id FROM currencies WHERE code='EUR' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $this->eurId = $id !== 0 ? $id : $this->currencyRow($this->supplierId, 'EUR');
    }

    /** Kroky z issue: záloha 300 EUR kurzem 25, korunová platba 7 350 Kč spárovaná přes API. */
    public function testCzkPaymentOfEurAdvanceMatchedViaApiPostsActualCzkTo314(): void
    {
        $advance = $this->eurAdvance('ZF-EUR-530', 300.00, 25.00);
        $tx = $this->transaction($this->statement(), -7350.00, ['currency' => 'CZK']);

        $res = $this->callAction(
            $this->container->get(BankStatementAction::class), 'manualMatch', 'POST', 'admin',
            ['purchase_invoice_id' => $advance], ['id' => (string) $tx],
        );
        self::assertSame(200, $res['status'], json_encode($res['body']));

        $entry = $this->liveEntry($tx);
        self::assertNotNull($entry, 'Párování korunové platby se zálohou v EUR musí vytvořit zápis.');
        $lines = $this->linesByAccountCode($entry);
        self::assertEqualsWithDelta(7350.00, $lines['314']['debit'], 0.001, '314 MD = skutečně zaplacené koruny.');
        self::assertEqualsWithDelta(7350.00, $lines['221']['credit'], 0.001);
        self::assertArrayNotHasKey('563', $lines, 'Úhrada zálohy kurzový rozdíl nevytváří.');
        self::assertArrayNotHasKey('663', $lines);

        $trace = $this->line314($entry);
        self::assertSame('EUR', $trace['currency_code']);
        self::assertEqualsWithDelta(300.00, (float) $trace['amount_foreign'], 0.001, 'Platba v toleranci uhradila celou zálohu.');
        self::assertEqualsWithDelta(24.50, (float) $trace['fx_rate'], 0.000001);
    }

    public function testPartialCzkPaymentCarriesProportionalEurTrace(): void
    {
        $advance = $this->eurAdvance('ZF-EUR-530-P', 300.00, 25.00);
        $tx = $this->transaction($this->statement(), -2500.00, ['match_status' => 'manual', 'currency' => 'CZK']);
        $this->paymentMatch($tx, $advance, 2500.00);

        $res = $this->service->handleTransaction($tx, $this->userId);

        self::assertSame('posted', $res['action'], json_encode($res));
        $trace = $this->line314((int) $res['entry_id']);
        self::assertEqualsWithDelta(2500.00, (float) $trace['amount'], 0.001);
        self::assertEqualsWithDelta(100.00, (float) $trace['amount_foreign'], 0.001, 'Částečná platba = koruny / kurz zálohy, stejně jako úhrada dokladu.');
    }

    public function testUsdPaymentOfEurAdvancePostsBankValueTo314(): void
    {
        $advance = $this->eurAdvance('ZF-EUR-530-U', 100.00, 25.00);
        $this->db->pdo()->prepare(
            'INSERT INTO exchange_rates (rate_date, currency_code, rate) VALUES (?, "USD", 22.00)
             ON DUPLICATE KEY UPDATE rate = VALUES(rate)'
        )->execute([self::YEAR . '-06-15']);
        $tx = $this->transaction($this->statement(), -110.00, ['match_status' => 'manual', 'currency' => 'USD']);
        $this->paymentMatch($tx, $advance, 110.00);

        $res = $this->service->handleTransaction($tx, $this->userId);

        self::assertSame('posted', $res['action'], json_encode($res));
        $lines = $this->linesByAccountCode((int) $res['entry_id']);
        self::assertEqualsWithDelta(2420.00, $lines['314']['debit'], 0.001, '110 USD × 22.');
        self::assertEqualsWithDelta(2420.00, $lines['221']['credit'], 0.001);
        self::assertSame('EUR', $this->line314((int) $res['entry_id'])['currency_code']);
    }

    /** Rozdělení jedné korunové platby na eurovou fakturu a eurovou zálohu. */
    public function testCzkPaymentSplitAcrossEurInvoiceAndEurAdvancePostsBoth(): void
    {
        $vendor = $this->client('Dodavatel EUR rozdělení');
        $invoice = $this->eurDocument('PF-EUR-530-S', 100.00, 25.00, 'invoice', $vendor);
        $this->postPredpis('purchase_invoice', $invoice, '518', '321', 2500.00);
        $this->db->pdo()->prepare(
            "UPDATE journal_entry_lines l JOIN journal_entries e ON e.id = l.entry_id
                JOIN chart_of_accounts a ON a.id = l.account_id
                SET l.currency_code = 'EUR', l.fx_rate = 25, l.amount_foreign = 100
              WHERE e.source_type = 'purchase_invoice' AND e.source_id = ? AND a.account_code = '321'"
        )->execute([$invoice]);
        $advance = $this->eurDocument('ZF-EUR-530-S', 200.00, 25.00, 'advance', $vendor);
        $tx = $this->transaction($this->statement(), -7400.00, ['match_status' => 'manual', 'currency' => 'CZK']);
        $this->paymentMatch($tx, $invoice, 2450.00);
        $this->paymentMatch($tx, $advance, 4950.00);

        $res = $this->service->handleTransaction($tx, $this->userId);

        self::assertSame('posted', $res['action'], json_encode($res));
        $lines = $this->linesByAccountCode((int) $res['entry_id']);
        self::assertEqualsWithDelta(4950.00, $lines['314']['debit'], 0.001, 'Záloha dostane svou korunovou alokaci.');
        self::assertEqualsWithDelta(2500.00, $lines['321']['debit'], 0.001, 'Faktura se odúčtuje kurzem předpisu.');
        self::assertEqualsWithDelta(7400.00, $lines['221']['credit'], 0.001);
        self::assertEqualsWithDelta(50.00, $lines['663']['credit'] ?? 0.0, 0.001, 'Kurzový zisk jen z faktury.');
        self::assertEqualsWithDelta(200.00, (float) $this->line314((int) $res['entry_id'])['amount_foreign'], 0.001, 'Alokace v kurzové toleranci uhradila celou zálohu.');
    }

    private function eurAdvance(string $number, float $total, float $rate): int
    {
        return $this->eurDocument($number, $total, $rate, 'advance', $this->client('Dodavatel EUR ' . $number));
    }

    private function eurDocument(string $number, float $total, float $rate, string $kind, int $vendor): int
    {
        $issue = self::YEAR . '-06-10';
        $this->db->pdo()->prepare(
            'INSERT INTO purchase_invoices
                (supplier_id, vendor_id, vendor_invoice_number, vendor_snapshot, document_kind, vat_deduction,
                 issue_date, tax_date, due_date, received_at, currency_id, exchange_rate, reverse_charge, is_fixed_asset,
                 total_without_vat, total_vat, total_with_vat, status, created_by)
             VALUES (?, ?, ?, ?, ?, "full", ?, ?, ?, ?, ?, ?, 0, 0, ?, 0, ?, "booked", ?)'
        )->execute([
            $this->supplierId, $vendor, $number, '{"company_name":"Dodavatel EUR"}', $kind, $issue, $issue, $issue, $issue,
            $this->eurId, $rate, $total, $total, $this->userId,
        ]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    private function liveEntry(int $txId): ?int
    {
        $id = $this->db->pdo()->query(
            "SELECT id FROM journal_entries WHERE supplier_id = {$this->supplierId}
              AND source_type = 'bank' AND source_id = {$txId} AND reversed_by IS NULL LIMIT 1"
        )->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /** @return array<string,mixed> */
    private function line314(int $entryId): array
    {
        foreach ($this->journal->find($entryId, $this->supplierId)['lines'] as $line) {
            if (str_starts_with($this->accountCode((int) $line['account_id']), '314')) {
                return $line;
            }
        }
        self::fail('Zápis nemá řádek 314.');
    }
}
