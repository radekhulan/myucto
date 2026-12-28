<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\TaxEvidence;

use PHPUnit\Framework\Attributes\Group;

/**
 * Vratka k dobropisu plátce DPH snižuje daňový příjem jen o základ, DPH z dobropisu je
 * nedaňová. Dobropis má součty záporné; dřív prorata v peněžním deníku pro záporné brutto
 * DPH nevyloučila a příjem klesl o celé brutto (TaxProfileRepository to počítá správně,
 * viz CashJournalTaxProjectionIncomeTest::testPaidCreditNoteExcludesItsVatFromTaxProfileIncomeAndExpense).
 */
#[Group('integration')]
final class CashJournalCreditNoteVatTest extends CashJournalTestCase
{
    public function testBankRefundOfCreditNoteReducesIncomeByBaseOnly(): void
    {
        $creditNote = $this->saleInvoice($this->supplierId, [
            'type' => 'credit_note', 'without' => -1000.0, 'with' => -1210.0, 'status' => 'paid',
            'paid_at' => self::YEAR . '-06-15',
        ]);
        $statement = $this->statement($this->supplierId, $this->accountA);
        $refund = $this->bankTx($statement, -1210.0, ['matched_invoice_id' => $creditNote, 'match_status' => 'manual']);

        $result = $this->fullYear($this->supplierId, true);

        $row = $this->row($result, 'bank', $refund);
        self::assertSame('income_taxable', $row['bucket']);
        self::assertEqualsWithDelta(-1000.0, $row['base'], 0.001);
        self::assertEqualsWithDelta(-210.0, $row['vat'], 0.001);
        self::assertEqualsWithDelta(-1000.0, $result['totals']['prijem_danovy'], 0.001);
        self::assertEqualsWithDelta(-210.0, $result['totals']['prijem_nedanovy'], 0.001);
    }

    public function testCashRefundOfCreditNoteReducesIncomeByBaseOnly(): void
    {
        $creditNote = $this->saleInvoice($this->supplierId, [
            'type' => 'credit_note', 'without' => -100.0, 'with' => -121.0, 'status' => 'paid',
            'paid_at' => self::YEAR . '-06-15',
        ]);
        $cash = $this->cashDoc('out', 'invoice_payment', 121.0, ['invoice_id' => $creditNote]);

        $result = $this->fullYear($this->supplierId, true);

        $row = $this->row($result, 'cash', $cash);
        self::assertEqualsWithDelta(-100.0, $row['base'], 0.001);
        self::assertEqualsWithDelta(-21.0, $row['vat'], 0.001);
        self::assertEqualsWithDelta(-100.0, $result['totals']['prijem_danovy'], 0.001);
    }

    /** Převod zapisuje výplatu dobropisu jako kladnou úhradu; DPH z ní patří mimo příjem. */
    public function testMigratedCreditNotePaymentReducesIncomeByBaseOnly(): void
    {
        $creditNote = $this->saleInvoice($this->supplierId, [
            'type' => 'credit_note', 'without' => -1000.0, 'with' => -1210.0, 'status' => 'paid',
            'paid_at' => self::YEAR . '-06-15',
        ]);
        $refund = $this->bankTx($this->statement($this->supplierId, $this->accountA), -1210.0, ['match_status' => 'manual']);
        $this->invoicePayment($this->supplierId, $creditNote, 1210.0, 'bank', $refund);

        $result = $this->fullYear($this->supplierId, true);

        self::assertEqualsWithDelta(-1000.0, $this->row($result, 'bank', $refund)['base'], 0.001);
        self::assertEqualsWithDelta(-1000.0, $result['totals']['prijem_danovy'], 0.001);
        self::assertEqualsWithDelta(-210.0, $result['totals']['prijem_nedanovy'], 0.001);
    }

    /** Vratka uhrazené faktury vezme zpět základ i DPH, ať ji drží vazba pohybu, nebo starší úhrada z převodu. */
    public function testRefundOfPaidInvoiceTakesBackBaseAndVat(): void
    {
        $statement = $this->statement($this->supplierId, $this->accountA);
        foreach (['matched', 'legacy payment'] as $variant) {
            $invoice = $this->saleInvoice($this->supplierId, ['without' => 1000.0, 'with' => 1210.0]);
            $this->invoicePayment($this->supplierId, $invoice, 1210.0, 'manual', null, self::YEAR . '-06-01');
            $refund = $this->bankTx($statement, -1210.0, $variant === 'matched'
                ? ['matched_invoice_id' => $invoice, 'match_status' => 'manual'] : ['match_status' => 'manual']);
            if ($variant !== 'matched') {
                $this->invoicePayment($this->supplierId, $invoice, 1210.0, 'bank', $refund);
            }

            $row = $this->row($this->fullYear($this->supplierId, true), 'bank', $refund);
            self::assertEqualsWithDelta(-1000.0, $row['base'], 0.001, $variant);
            self::assertEqualsWithDelta(-210.0, $row['vat'], 0.001, $variant);
        }
        self::assertEqualsWithDelta(0.0, $this->fullYear($this->supplierId, true)['totals']['prijem_danovy'], 0.001);
    }

    /** Dobropis odečtený v hromadné platbě: hromadná platba dál nese DPH faktury i dobropisu. */
    public function testCreditNoteNettedInCollectivePaymentStaysCovered(): void
    {
        $invoice = $this->saleInvoice($this->supplierId, ['without' => 1000.0, 'with' => 1210.0]);
        $creditNote = $this->saleInvoice($this->supplierId, ['type' => 'credit_note', 'without' => -100.0, 'with' => -121.0]);
        $payment = $this->bankTx($this->statement($this->supplierId, $this->accountA), 1089.0, ['match_status' => 'manual']);
        foreach ([$invoice => 1210.0, $creditNote => 121.0] as $id => $amount) {
            $this->db->pdo()->prepare("INSERT INTO payment_matches (supplier_id, bank_transaction_id, invoice_id, amount, match_type) VALUES (?, ?, ?, ?, 'manual')")
                ->execute([$this->supplierId, $payment, $id, $amount]);
            $this->invoicePayment($this->supplierId, $id, $amount, 'bank', $payment);
        }

        $row = $this->row($this->fullYear($this->supplierId, true), 'bank', $payment);

        self::assertEqualsWithDelta(900.0, $row['base'], 0.001);
        self::assertEqualsWithDelta(189.0, $row['vat'], 0.001);
    }

    /** @return array<string,mixed> */
    private function row(array $result, string $sourceType, int $sourceId): array
    {
        foreach ($result['rows'] as $row) {
            if ($row['source_type'] === $sourceType && $row['source_id'] === $sourceId) {
                return $row;
            }
        }
        self::fail("Řádek {$sourceType}#{$sourceId} v deníku chybí.");
    }
}
