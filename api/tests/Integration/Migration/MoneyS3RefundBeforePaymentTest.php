<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Migration;

use MyInvoice\Tests\Fixtures\MoneyS3\SyntheticAgenda;
use PHPUnit\Framework\Attributes\Group;

/**
 * Opakovaný převod přijaté faktury, u které účetní mezitím spárovala vratku: vratka uhrazenou
 * část snižuje, takže chybějící úhrada z Money dostane celou svou částku.
 * FP25007 (6 050 Kč) hradí BV25004 (2 000) a BV25005 (4 050).
 */
#[Group('integration')]
final class MoneyS3RefundBeforePaymentTest extends MoneyS3ImportTestCase
{
    private int $supplierId = 0;
    private int $purchaseId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->supplierId = $this->supplier();
    }

    /** @param list<string> $expected */
    private function convert(array $files, array $expected): void
    {
        SyntheticAgenda::writeLzFiles($this->tmp . '/agenda.lz', $files);
        $protocol = $this->import($this->supplierId);
        self::assertFalse($protocol->hasErrors(), $this->explain($protocol));
        $this->purchaseId = (int) $this->db->pdo()->query(
            "SELECT id FROM purchase_invoices WHERE supplier_id = {$this->supplierId} AND id IN (SELECT purchase_invoice_id FROM payment_matches WHERE supplier_id = {$this->supplierId} AND amount = 4050.00)"
        )->fetchColumn();
        self::assertSame($expected, $this->matched());
    }

    /** Bez párovacích symbolů deníku rozhoduje jen `UDoklad` faktury. */
    public function testBankRefundDoesNotShrinkMissingPayment(): void
    {
        $files = array_map(static fn (string $f): string => str_replace('ParSym', 'XarSym', $f), SyntheticAgenda::filesWithPartialPayments());
        $this->convert($files, ['4050.00']);
        $tx = $this->forget('4050.00');
        $pdo = $this->db->pdo();
        $pdo->prepare(
            "INSERT INTO bank_transactions (statement_id, source, posted_at, amount, currency, match_status)
             SELECT statement_id, 'statement', '2025-06-20', 4000.00, 'CZK', 'manual' FROM bank_transactions WHERE id = ?"
        )->execute([$tx]);
        $refund = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO payment_matches (supplier_id, bank_transaction_id, purchase_invoice_id, amount, match_type) VALUES (?, ?, ?, 4000.00, 'manual')")
            ->execute([$this->supplierId, $refund, $this->purchaseId]);

        $protocol = $this->import($this->supplierId);

        self::assertFalse($protocol->hasErrors(), $this->explain($protocol));
        self::assertSame(1, $this->rowCount('payment_matches', $this->supplierId, "bank_transaction_id = {$tx} AND amount = 4050.00"), json_encode($this->matched()));
    }

    /** Faktura odečtená v hromadném příjmu od dodavatele je z téhle části uhrazená, místo pro další úhradu ubírá. */
    public function testInvoiceNettedInCollectiveReceiptShrinksMissingPayment(): void
    {
        $files = array_map(static fn (string $f): string => str_replace('ParSym', 'XarSym', $f), SyntheticAgenda::filesWithPartialPayments());
        $this->convert($files, ['4050.00']);
        $tx = $this->forget('4050.00');
        $pdo = $this->db->pdo();
        $pdo->prepare(
            "INSERT INTO bank_transactions (statement_id, source, posted_at, amount, currency, match_status)
             SELECT statement_id, 'statement', '2025-06-20', 4000.00, 'CZK', 'manual' FROM bank_transactions WHERE id = ?"
        )->execute([$tx]);
        $receipt = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO purchase_invoices (supplier_id, vendor_id, vendor_invoice_number, document_kind, issue_date, received_at, due_date, currency_id, created_by, total_with_vat, status, vendor_snapshot)
            SELECT supplier_id, vendor_id, 'SYN-DOBROPIS', 'credit_note', issue_date, received_at, due_date, currency_id, created_by, -8050, 'paid', '{}' FROM purchase_invoices WHERE id = ?")
            ->execute([$this->purchaseId]);
        foreach ([(int) $pdo->lastInsertId() => 8050, $this->purchaseId => 4050] as $id => $amount) {
            $pdo->prepare("INSERT INTO payment_matches (supplier_id, bank_transaction_id, purchase_invoice_id, amount, match_type) VALUES (?, ?, ?, ?, 'manual')")
                ->execute([$this->supplierId, $receipt, $id, $amount]);
        }

        $protocol = $this->import($this->supplierId);

        self::assertFalse($protocol->hasErrors(), $this->explain($protocol));
        self::assertSame(['2000.00', '4050.00'], $this->matched());
        self::assertSame(0, $this->rowCount('payment_matches', $this->supplierId, "bank_transaction_id = {$tx} AND amount = 4050.00"));
    }

    public function testCashRefundDoesNotBlockMissingPayment(): void
    {
        $this->convert(SyntheticAgenda::filesWithPartialPayments(), ['2000.00', '4050.00']);
        $tx = $this->forget('2000.00');
        $pdo = $this->db->pdo();
        $register = (int) $pdo->query("SELECT id FROM cash_registers WHERE supplier_id = {$this->supplierId} ORDER BY id LIMIT 1")->fetchColumn();
        $pdo->prepare(
            "INSERT INTO cash_documents (supplier_id, register_id, doc_type, doc_number, issue_date, total_amount, purpose, purchase_invoice_id, status, description)
             VALUES (?, ?, 'in', 'VRATKA-1', '2025-06-20', 2000.00, 'purchase_payment', ?, 'posted', 'Vratka dodavatele')"
        )->execute([$this->supplierId, $register, $this->purchaseId]);

        $protocol = $this->import($this->supplierId);

        self::assertFalse($protocol->hasErrors(), $this->explain($protocol));
        self::assertSame(1, $this->rowCount('payment_matches', $this->supplierId, "bank_transaction_id = {$tx} AND amount = 2000.00"), json_encode($this->matched()));
    }

    /** Stav firmy, u které převod úhradu ještě nespároval. */
    private function forget(string $amount): int
    {
        $pdo = $this->db->pdo();
        $tx = (int) $pdo->query("SELECT bank_transaction_id FROM payment_matches WHERE supplier_id = {$this->supplierId} AND purchase_invoice_id = {$this->purchaseId} AND amount = {$amount}")->fetchColumn();
        $match = (int) $pdo->query("SELECT id FROM payment_matches WHERE bank_transaction_id = {$tx}")->fetchColumn();
        $pdo->exec("DELETE FROM money_s3_import_map WHERE supplier_id = {$this->supplierId} AND kind = 'payment' AND target_id = {$match}");
        $pdo->exec("DELETE FROM payment_matches WHERE id = {$match}");
        $pdo->exec("UPDATE bank_transactions SET match_status = 'ignored', match_reason = 'money_s3_booked' WHERE id = {$tx}");
        return $tx;
    }

    /** @return list<string> */
    private function matched(): array
    {
        return $this->db->pdo()->query("SELECT amount FROM payment_matches WHERE supplier_id = {$this->supplierId} AND purchase_invoice_id = {$this->purchaseId} ORDER BY amount")
            ->fetchAll(\PDO::FETCH_COLUMN);
    }
}
