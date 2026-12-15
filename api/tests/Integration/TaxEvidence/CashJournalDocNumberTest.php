<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\TaxEvidence;

use PHPUnit\Framework\Attributes\Group;

/**
 * Sloupec Doklad v peněžním deníku nese u přijaté faktury NAŠE interní číslo
 * (`purchase_invoices.varsymbol`), číslo dodavatele je zvlášť ve `vendor_doc_no`.
 * Dřív se ukazovalo číslo dodavatele a u banky variabilní symbol platby.
 */
#[Group('integration')]
final class CashJournalDocNumberTest extends CashJournalTestCase
{
    public function testManualPurchasePaymentShowsInternalNumber(): void
    {
        $invoice = $this->purchaseInvoice($this->supplierId, [
            'without' => 1000.0, 'paid_at' => self::YEAR . '-06-20', 'status' => 'paid',
        ]);
        $this->setNumbers($invoice, 'PF-INT-0001', 'DOD-555');

        $row = $this->row($this->fullYear($this->supplierId, false), 'purchase_invoice', $invoice);
        self::assertSame('PF-INT-0001', $row['doc_no']);
        self::assertSame('DOD-555', $row['vendor_doc_no']);
    }

    public function testInvoiceWithoutInternalNumberFallsBackToVendorNumber(): void
    {
        $invoice = $this->purchaseInvoice($this->supplierId, [
            'without' => 1000.0, 'paid_at' => self::YEAR . '-06-20', 'status' => 'paid',
        ]);
        $this->setNumbers($invoice, null, 'DOD-777');

        $row = $this->row($this->fullYear($this->supplierId, false), 'purchase_invoice', $invoice);
        self::assertSame('DOD-777', $row['doc_no']);
    }

    public function testBankPaymentOfPurchaseShowsInternalNumber(): void
    {
        $invoice = $this->purchaseInvoice($this->supplierId, ['without' => 1210.0, 'status' => 'paid']);
        $this->setNumbers($invoice, 'PF-INT-0002', 'DOD-888');
        $statement = $this->statement($this->supplierId, $this->accountA);
        $tx = $this->bankTx($statement, -1210.0, ['match_status' => 'auto_exact', 'variable_symbol' => '888']);
        $this->paymentMatch($this->supplierId, $tx, $invoice, 1210.0);

        $row = $this->row($this->fullYear($this->supplierId, false), 'bank', $tx);
        self::assertSame('PF-INT-0002', $row['doc_no']);
        self::assertSame('DOD-888', $row['vendor_doc_no']);
    }

    public function testUnmatchedBankPaymentKeepsVariableSymbol(): void
    {
        $statement = $this->statement($this->supplierId, $this->accountA);
        $tx = $this->bankTx($statement, -500.0, ['variable_symbol' => '4455']);

        $row = $this->row($this->fullYear($this->supplierId, false), 'bank', $tx);
        self::assertSame('4455', $row['doc_no']);
        self::assertSame('', $row['vendor_doc_no']);
    }

    private function setNumbers(int $invoice, ?string $internal, string $vendor): void
    {
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET varsymbol = ?, vendor_invoice_number = ? WHERE id = ?')
            ->execute([$internal, $vendor, $invoice]);
    }

    /** @return array<string,mixed> */
    private function row(array $result, string $sourceType, int $sourceId): array
    {
        foreach ($result['rows'] as $row) {
            if ($row['source_type'] === $sourceType && $row['source_id'] === $sourceId) {
                return $row;
            }
        }
        self::fail("Řádek {$sourceType} #{$sourceId} v deníku chybí.");
    }
}
