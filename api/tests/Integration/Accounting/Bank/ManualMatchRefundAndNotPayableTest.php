<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting\Bank;

use MyInvoice\Action\Bank\BankStatementAction;
use MyInvoice\Service\Invoice\InvoiceNotPayableException;
use MyInvoice\Service\Invoice\InvoicePaymentService;
use PHPUnit\Framework\Attributes\Group;

/**
 * Ruční párování bankovního pohybu s dokladem, který platby nepřijímá, a vratka přeplatku
 * přijaté konečné faktury.
 *
 *   - kladný opravný doklad (vrubopis) a daňový doklad k přijaté platbě: 422
 *     `invoice_not_payable` s cestou v UI, nic se nezapíše (dřív obecná výjimka → 500),
 *   - konečná faktura s přeplatkem záloh (záporná částka k úhradě): příchozí vratka
 *     dodavatele se s ní spáruje stejně jako vratka dobropisu.
 */
#[Group('integration')]
final class ManualMatchRefundAndNotPayableTest extends BankPostingTestCase
{
    public function testPositiveCreditNoteIsRejectedWith422AndNothingIsWritten(): void
    {
        $client = $this->client('Odběratel VRUBOPIS');
        $creditNote = $this->saleInvoice('VRB-1', $client, 500.00, 'credit_note');
        $tx = $this->transaction($this->statement(), 500.00);

        $res = $this->callAction($this->container->get(BankStatementAction::class), 'manualMatch', 'POST', 'admin',
            ['invoice_id' => $creditNote], ['id' => (string) $tx]);
        self::assertSame(422, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE) ?: '');
        self::assertSame(InvoiceNotPayableException::CODE, $res['body']['error']['code'] ?? null);
        self::assertStringContainsString('Zaúčtovat', (string) ($res['body']['error']['message'] ?? ''), 'Hláška říká, co má uživatel udělat.');
        self::assertSame('unmatched', $this->db->pdo()->query("SELECT match_status FROM bank_transactions WHERE id = {$tx}")->fetchColumn());
        self::assertSame(0, (int) $this->db->pdo()->query("SELECT COUNT(*) FROM invoice_payments WHERE invoice_id = {$creditNote}")->fetchColumn());
    }

    public function testTaxDocumentPointsToTheAdvanceInvoice(): void
    {
        $client = $this->client('Odběratel DDKP');
        $ddkp = $this->saleInvoice('DD-1', $client, 121.00, 'tax_document');
        $tx = $this->transaction($this->statement(), 121.00);

        $res = $this->callAction($this->container->get(BankStatementAction::class), 'manualMatch', 'POST', 'admin',
            ['invoice_id' => $ddkp], ['id' => (string) $tx]);
        self::assertSame(422, $res['status']);
        self::assertSame(InvoiceNotPayableException::CODE, $res['body']['error']['code'] ?? null);
        self::assertStringContainsString('zálohovou fakturu', (string) ($res['body']['error']['message'] ?? ''));
    }

    public function testRecordPaymentRejectsUnsupportedTypeWithDedicatedException(): void
    {
        $client = $this->client('Odběratel SLUZBA');
        $creditNote = $this->saleInvoice('VRB-2', $client, 300.00, 'credit_note');
        try {
            $this->container->get(InvoicePaymentService::class)->recordPayment($creditNote, 300.00, self::YEAR . '-06-15');
            self::fail('Platbu na opravný doklad nelze zaevidovat.');
        } catch (InvoiceNotPayableException $e) {
            self::assertStringContainsString('VRB-2', $e->getMessage());
        }
    }

    public function testRefundOfOverpaidPurchaseFinalIsMatchedLikeCreditNoteRefund(): void
    {
        $vendor = $this->client('Dodavatel PREPLATEK-BANKA');
        $final = $this->overpaidFinal($vendor, -363.00);
        $action = $this->container->get(BankStatementAction::class);

        $outgoing = $this->transaction($this->statement(), -363.00);
        $refused = $this->callAction($action, 'manualMatch', 'POST', 'admin', ['purchase_invoice_id' => $final], ['id' => (string) $outgoing]);
        self::assertSame(409, $refused['status']);
        self::assertSame('purchase_credit_refund_requires_incoming', $refused['body']['error']['code'] ?? null);

        $incoming = $this->transaction($this->statement(), 363.00);
        $res = $this->callAction($action, 'manualMatch', 'POST', 'admin', ['purchase_invoice_id' => $final], ['id' => (string) $incoming]);
        self::assertSame(200, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE) ?: '');
        $match = $this->db->pdo()->query(
            "SELECT amount FROM payment_matches WHERE bank_transaction_id = {$incoming} AND purchase_invoice_id = {$final}"
        )->fetchColumn();
        self::assertSame('363.00', (string) $match, 'Vratka přeplatku spárovaná s fakturou.');
        self::assertSame('paid', $this->db->pdo()->query("SELECT status FROM purchase_invoices WHERE id = {$final}")->fetchColumn());
    }

    private function overpaidFinal(int $vendor, float $total): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO purchase_invoices
                (supplier_id, vendor_id, vendor_invoice_number, vendor_snapshot, document_kind, vat_deduction,
                 issue_date, tax_date, due_date, received_at, currency_id, reverse_charge, is_fixed_asset,
                 total_without_vat, total_vat, total_with_vat, status, vat_classification_code, created_by)
             VALUES (?, ?, "VYU-PREPLATEK", "{}", "invoice", "full", ?, ?, ?, ?, ?, 0, 0, ?, ?, ?, "booked", "40", ?)'
        )->execute([$this->supplierId, $vendor, self::YEAR . '-06-10', self::YEAR . '-06-10', self::YEAR . '-06-24', self::YEAR . '-06-10',
            $this->currencyId, round($total / 1.21, 2), round($total - $total / 1.21, 2), $total, $this->userId]);
        return (int) $pdo->lastInsertId();
    }
}
