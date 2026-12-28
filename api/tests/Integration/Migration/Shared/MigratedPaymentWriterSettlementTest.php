<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Migration\Shared;

use MyInvoice\Service\Migration\Shared\MigratedDocumentWriter;
use MyInvoice\Service\Migration\Shared\MigratedIssuedDocument;
use MyInvoice\Service\Migration\Shared\MigratedPaymentWriter;
use MyInvoice\Service\Migration\Shared\MigratedPurchaseDocument;
use PHPUnit\Framework\Attributes\Group;

#[Group('integration')]
final class MigratedPaymentWriterSettlementTest extends SharedMigrationDbTestCase
{
    public function testPartialCreditNoteRefundDoesNotSetPaidStateForIssuedOrPurchase(): void
    {
        $supplierId = $this->supplier();
        $supplier = $this->row('SELECT country_id, default_currency_id, default_vat_rate_id
            FROM supplier WHERE id=?', [$supplierId]);
        $pdo = $this->db->pdo();
        $pdo->prepare('INSERT INTO clients
            (supplier_id, company_name, street, city, zip, country_id, main_email,
             currency_default_id, vat_rate_default_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
            $supplierId, 'Synthetic partner', 'Testovací 1', 'Vzorov', '10000', $supplier['country_id'],
            'partner@example.invalid', $supplier['default_currency_id'], $supplier['default_vat_rate_id'],
        ]);
        $clientId = (int) $pdo->lastInsertId();
        $documents = new MigratedDocumentWriter($this->db);
        $issuedId = $documents->insertIssued(new MigratedIssuedDocument(
            $supplierId, 'credit_note', $clientId, 'SYN-CREDIT-1', '2025-03-01', '2025-03-01',
            '2025-03-14', (int) $supplier['default_currency_id'], null, false, false,
            null, null, '{}', -100.0, -21.0, -121.0, 0.0, 'sent', $this->userId,
        ));
        $purchaseId = $documents->insertPurchase(new MigratedPurchaseDocument(
            $supplierId, $clientId, true, 'SYN-PURCHASE-1', 'SYN-VENDOR-1', 'credit_note',
            '2025-03-01', '2025-03-01', '2025-03-14', '2025-03-01', 'import',
            (int) $supplier['default_currency_id'], null, false, false, '{}',
            -100.0, -21.0, -121.0, 0.0, 'booked', 'none', null, null, $this->userId,
        ));
        $pdo->prepare('INSERT INTO invoice_payments
            (supplier_id, invoice_id, paid_on, amount, currency, source, created_by)
            VALUES (?, ?, "2025-03-02", 50, "CZK", "manual", ?)')
            ->execute([$supplierId, $issuedId, $this->userId]);
        $payments = new MigratedPaymentWriter($this->db);
        $registerId = $payments->cashRegister($supplierId, 'Synthetic register');
        $cashId = $payments->insertCash($supplierId, $registerId, 'SYN-CASH-1', '2025-03-02',
            'Partial refund', 50.0, false, $this->userId);
        $payments->attach($supplierId, $this->userId, 'purchase', 'cash', $purchaseId, $cashId, 50.0);

        $payments->refreshBalances($supplierId, [$issuedId], [$purchaseId], []);

        $issued = $this->row('SELECT status, paid_total, paid_at FROM invoices WHERE id=? AND supplier_id=?',
            [$issuedId, $supplierId]);
        self::assertSame('sent', $issued['status']);
        self::assertEquals(50.0, (float) $issued['paid_total']);
        self::assertNull($issued['paid_at']);
        $purchase = $this->row('SELECT status, paid_amount_invoice_ccy, paid_at
            FROM purchase_invoices WHERE id=? AND supplier_id=?', [$purchaseId, $supplierId]);
        self::assertSame('booked', $purchase['status']);
        self::assertEquals(50.0, (float) $purchase['paid_amount_invoice_ccy']);
        self::assertNull($purchase['paid_at']);

        $pdo->prepare("UPDATE invoices SET status = 'cancelled' WHERE id = ? AND supplier_id = ?")
            ->execute([$issuedId, $supplierId]);
        $pdo->prepare("UPDATE purchase_invoices SET status = 'cancelled' WHERE id = ? AND supplier_id = ?")
            ->execute([$purchaseId, $supplierId]);
        $pdo->prepare('UPDATE invoice_payments SET amount = 121 WHERE invoice_id = ? AND supplier_id = ?')
            ->execute([$issuedId, $supplierId]);
        $pdo->prepare('UPDATE cash_documents SET total_amount = 121 WHERE id = ? AND supplier_id = ?')
            ->execute([$cashId, $supplierId]);

        $payments->refreshBalances($supplierId, [$issuedId], [$purchaseId], []);

        self::assertSame('cancelled', $this->row('SELECT status FROM invoices WHERE id=? AND supplier_id=?',
            [$issuedId, $supplierId])['status']);
        self::assertSame('cancelled', $this->row('SELECT status FROM purchase_invoices WHERE id=? AND supplier_id=?',
            [$purchaseId, $supplierId])['status']);

        $roundedId = $documents->insertPurchase(new MigratedPurchaseDocument(
            $supplierId, $clientId, true, 'SYN-ROUNDED', 'SYN-VENDOR-ROUNDED', 'invoice',
            '2025-03-01', '2025-03-01', '2025-03-14', '2025-03-01', 'import',
            (int) $supplier['default_currency_id'], null, false, false, '{}',
            100.0, 21.2, 121.2, -0.2, 'booked', 'none', null, null, $this->userId,
        ));
        $roundedCash = $payments->insertCash($supplierId, $registerId, 'SYN-CASH-ROUNDED',
            '2025-03-02', 'Rounded payment', -121.0, false, $this->userId);
        $payments->attach($supplierId, $this->userId, 'purchase', 'cash', $roundedId, $roundedCash, 121.0);
        $payments->refreshBalances($supplierId, [], [$roundedId], []);
        self::assertSame('paid', $this->row('SELECT status FROM purchase_invoices WHERE id=? AND supplier_id=?',
            [$roundedId, $supplierId])['status']);

        $underpaidId = $documents->insertPurchase(new MigratedPurchaseDocument(
            $supplierId, $clientId, true, 'SYN-ROUND-UP', 'SYN-VENDOR-ROUND-UP', 'invoice',
            '2025-03-01', '2025-03-01', '2025-03-14', '2025-03-01', 'import',
            (int) $supplier['default_currency_id'], null, false, false, '{}',
            100.0, 21.2, 121.2, 0.2, 'booked', 'none', null, null, $this->userId,
        ));
        $underpaidCash = $payments->insertCash($supplierId, $registerId, 'SYN-CASH-ROUND-UP',
            '2025-03-02', 'Underpaid rounded invoice', -121.2, false, $this->userId);
        $payments->attach($supplierId, $this->userId, 'purchase', 'cash', $underpaidId, $underpaidCash, 121.2);
        $payments->refreshBalances($supplierId, [], [$underpaidId], []);
        self::assertSame('booked', $this->row('SELECT status FROM purchase_invoices WHERE id=? AND supplier_id=?',
            [$underpaidId, $supplierId])['status']);
    }

    /** Vratka od dodavatele úhradu snižuje, u dobropisu je naopak úhradou příjem (banka i pokladna). */
    public function testRefundReducesPurchasePaymentAndReceiptSettlesCreditNote(): void
    {
        $supplierId = $this->supplier();
        $pdo = $this->db->pdo();
        $supplier = $this->row('SELECT country_id, default_currency_id, default_vat_rate_id
            FROM supplier WHERE id=?', [$supplierId]);
        $pdo->prepare('INSERT INTO clients
            (supplier_id, company_name, street, city, zip, country_id, main_email,
             currency_default_id, vat_rate_default_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
            $supplierId, 'Synthetic partner', 'Testovací 1', 'Vzorov', '10000', $supplier['country_id'],
            'partner@example.invalid', $supplier['default_currency_id'], $supplier['default_vat_rate_id'],
        ]);
        $clientId = (int) $pdo->lastInsertId();
        $documents = new MigratedDocumentWriter($this->db);
        $purchase = fn (string $number, string $kind, int $sign): int => $documents->insertPurchase(new MigratedPurchaseDocument(
            $supplierId, $clientId, true, $number, $number, $kind,
            '2025-03-01', '2025-03-01', '2025-03-14', '2025-03-01', 'import',
            (int) $supplier['default_currency_id'], null, false, false, '{}',
            $sign * 1000.0, $sign * 210.0, $sign * 1210.0, 0.0, 'booked', 'none', null, null, $this->userId,
        ));
        $payments = new MigratedPaymentWriter($this->db);
        $register = $payments->cashRegister($supplierId, 'Synthetic register');
        $cash = function (int $document, float $signed, string $date) use ($payments, $supplierId, $register): void {
            $id = $payments->insertCash($supplierId, $register, 'SYN-' . $document . '-' . $date, $date, 'Synthetic', $signed, false, $this->userId);
            $payments->attach($supplierId, $this->userId, 'purchase', 'cash', $document, $id, abs($signed));
        };
        $bank = function (int $document, float $signed, string $date) use ($pdo, $payments, $supplierId): void {
            $pdo->prepare('INSERT INTO bank_statements (supplier_id, file_name, file_hash, account_number, currency, statement_date)
                VALUES (?, "synthetic.gpc", ?, "1000000005", "CZK", ?)')->execute([$supplierId, hash('sha256', $document . $date), $date]);
            $pdo->prepare('INSERT INTO bank_transactions (statement_id, posted_at, amount, currency) VALUES (?, ?, ?, "CZK")')
                ->execute([(int) $pdo->lastInsertId(), $date, $signed]);
            $payments->attach($supplierId, $this->userId, 'purchase', 'bank', $document, (int) $pdo->lastInsertId(), abs($signed));
        };
        $expected = [];
        foreach (['cash' => $cash, 'bank' => $bank] as $channel => $pay) {
            $refunded = $purchase("SYN-REFUND-{$channel}", 'invoice', 1);
            $pay($refunded, -1210.0, '2025-03-02');
            $pay($refunded, 605.0, '2025-03-05');
            $expected[$refunded] = ['booked', 605.0];
            $credit = $purchase("SYN-CREDIT-{$channel}", 'credit_note', -1);
            $pay($credit, 1210.0, '2025-03-03');
            $expected[$credit] = ['paid', 1210.0];
        }

        $payments->refreshBalances($supplierId, [], array_keys($expected), []);

        foreach ($expected as $id => [$status, $paid]) {
            $row = $this->row('SELECT vendor_invoice_number, status, paid_amount_invoice_ccy FROM purchase_invoices WHERE id=? AND supplier_id=?', [$id, $supplierId]);
            self::assertSame($status, $row['status'], (string) $row['vendor_invoice_number']);
            self::assertEquals($paid, (float) $row['paid_amount_invoice_ccy'], (string) $row['vendor_invoice_number']);
        }
    }

    /**
     * Vratka odběrateli úhradu snižuje a doklad znovu otevře, dobropis naopak vyplácí výdej.
     * Totéž platí pro přijatou fakturu, kterou vratka od dodavatele otevře až po dřívější úhradě.
     */
    public function testRefundReopensPaidDocumentAndIsNotRecordedAsPayment(): void
    {
        $supplierId = $this->supplier();
        $pdo = $this->db->pdo();
        $supplier = $this->row('SELECT country_id, default_currency_id, default_vat_rate_id
            FROM supplier WHERE id=?', [$supplierId]);
        $pdo->prepare('INSERT INTO clients
            (supplier_id, company_name, street, city, zip, country_id, main_email,
             currency_default_id, vat_rate_default_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
            $supplierId, 'Synthetic partner', 'Testovací 1', 'Vzorov', '10000', $supplier['country_id'],
            'partner@example.invalid', $supplier['default_currency_id'], $supplier['default_vat_rate_id'],
        ]);
        $clientId = (int) $pdo->lastInsertId();
        $documents = new MigratedDocumentWriter($this->db);
        $currency = (int) $supplier['default_currency_id'];
        $issue = fn (string $number, string $kind, int $sign): int => $documents->insertIssued(new MigratedIssuedDocument(
            $supplierId, $kind, $clientId, $number, '2025-03-01', '2025-03-01', '2025-03-14', $currency, null, false, false,
            null, null, '{}', $sign * 1000.0, $sign * 210.0, $sign * 1210.0, 0.0, 'issued', $this->userId,
        ));
        $payments = new MigratedPaymentWriter($this->db);
        $register = $payments->cashRegister($supplierId, 'Synthetic register');
        $pay = function (string $kind, string $channel, int $document, float $signed, string $date) use ($pdo, $payments, $supplierId, $register): int {
            if ($channel === 'cash') {
                $id = $payments->insertCash($supplierId, $register, "SYN-{$kind}-{$document}-{$date}", $date, 'Synthetic', $signed, false, $this->userId);
            } else {
                $pdo->prepare('INSERT INTO bank_statements (supplier_id, file_name, file_hash, account_number, currency, statement_date)
                    VALUES (?, "synthetic.gpc", ?, "1000000005", "CZK", ?)')->execute([$supplierId, hash('sha256', $kind . $document . $date), $date]);
                $pdo->prepare('INSERT INTO bank_transactions (statement_id, posted_at, amount, currency) VALUES (?, ?, ?, "CZK")')
                    ->execute([(int) $pdo->lastInsertId(), $date, $signed]);
                $id = (int) $pdo->lastInsertId();
            }
            $payments->attach($supplierId, $this->userId, $kind, $channel, $document, $id, abs($signed));
            return $id;
        };
        $state = fn (int $id): array => array_values($this->row('SELECT status, CAST(paid_total AS DOUBLE) AS paid, paid_at IS NOT NULL AS dated,
                (SELECT COUNT(*) FROM invoice_payments ip WHERE ip.invoice_id = invoices.id) AS payments
            FROM invoices WHERE id=? AND supplier_id=?', [$id, $supplierId]));
        foreach (['cash', 'bank'] as $channel) {
            $invoice = $issue("SYN-INV-{$channel}", 'invoice', 1);
            $pay('issued', $channel, $invoice, 1210.0, '2025-03-02');
            $payments->refreshBalances($supplierId, [$invoice], [], []);
            self::assertEquals(['paid', 1210.0, 1, 1], $state($invoice), $channel);

            $refund = $pay('issued', $channel, $invoice, -605.0, '2025-04-05');
            $payments->refreshBalances($supplierId, [$invoice], [], []);
            self::assertEquals(['issued', 605.0, 0, 1], $state($invoice), $channel);
            if ($channel === 'bank') {
                self::assertSame($invoice, (int) $this->row('SELECT matched_invoice_id FROM bank_transactions WHERE id=?', [$refund])['matched_invoice_id']);
            }

            $credit = $issue("SYN-CN-{$channel}", 'credit_note', -1);
            $pay('issued', $channel, $credit, -1210.0, '2025-03-03');
            $payments->refreshBalances($supplierId, [$credit], [], []);
            self::assertEquals(['paid', 1210.0, 1, 1], $state($credit), $channel);

            $purchase = $documents->insertPurchase(new MigratedPurchaseDocument(
                $supplierId, $clientId, true, "SYN-PI-{$channel}", "SYN-PI-{$channel}", 'invoice',
                '2025-03-01', '2025-03-01', '2025-03-14', '2025-03-01', 'import', $currency, null, false, false, '{}',
                1000.0, 210.0, 1210.0, 0.0, 'received', 'none', null, null, $this->userId,
            ));
            $pay('purchase', $channel, $purchase, -1210.0, '2025-03-02');
            $payments->refreshBalances($supplierId, [], [$purchase], []);
            $pay('purchase', $channel, $purchase, 605.0, '2025-04-05');
            $payments->refreshBalances($supplierId, [], [$purchase], []);
            $row = $this->row('SELECT status, paid_at, paid_amount_invoice_ccy FROM purchase_invoices WHERE id=? AND supplier_id=?', [$purchase, $supplierId]);
            self::assertSame(['received', null, '605.0000'], array_values($row), $channel);
        }

        // Stav „uhrazeno" převzatý ze zdroje bez jediné vratky se nemění.
        $taken = $issue('SYN-TAKEN', 'invoice', 1);
        $pdo->prepare("UPDATE invoices SET status = 'paid' WHERE id = ?")->execute([$taken]);
        $payments->refreshBalances($supplierId, [$taken], [], []);
        self::assertSame('paid', $state($taken)[0]);
    }

    /** Dobropis odečtený v hromadné platbě faktur je vyrovnaný, i když peníze šly proti jeho směru. */
    public function testCreditNoteNettedInCollectivePaymentIsPaid(): void
    {
        $supplierId = $this->supplier();
        $pdo = $this->db->pdo();
        $supplier = $this->row('SELECT country_id, default_currency_id, default_vat_rate_id
            FROM supplier WHERE id=?', [$supplierId]);
        $pdo->prepare('INSERT INTO clients
            (supplier_id, company_name, street, city, zip, country_id, main_email,
             currency_default_id, vat_rate_default_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
            $supplierId, 'Synthetic partner', 'Testovací 1', 'Vzorov', '10000', $supplier['country_id'],
            'partner@example.invalid', $supplier['default_currency_id'], $supplier['default_vat_rate_id'],
        ]);
        $clientId = (int) $pdo->lastInsertId();
        $documents = new MigratedDocumentWriter($this->db);
        $currency = (int) $supplier['default_currency_id'];
        $document = fn (string $side, string $number, float $total): int => $side === 'issued'
            ? $documents->insertIssued(new MigratedIssuedDocument(
                $supplierId, $total < 0 ? 'credit_note' : 'invoice', $clientId, $number, '2025-03-01', '2025-03-01', '2025-03-14', $currency, null, false, false,
                null, null, '{}', $total, 0.0, $total, 0.0, 'issued', $this->userId,
            ))
            : $documents->insertPurchase(new MigratedPurchaseDocument(
                $supplierId, $clientId, true, $number, $number, $total < 0 ? 'credit_note' : 'invoice',
                '2025-03-01', '2025-03-01', '2025-03-14', '2025-03-01', 'import', $currency, null, false, false, '{}',
                $total, 0.0, $total, 0.0, 'booked', 'none', null, null, $this->userId,
            ));
        $payments = new MigratedPaymentWriter($this->db);
        foreach (['issued', 'purchase'] as $side) {
            foreach ([[1000.0, -200.0], [-200.0, 1000.0]] as $order => $totals) {
                $pdo->prepare('INSERT INTO bank_statements (supplier_id, file_name, file_hash, account_number, currency, statement_date)
                    VALUES (?, "synthetic.gpc", ?, "1000000005", "CZK", "2025-03-05")')->execute([$supplierId, hash('sha256', $side . $order)]);
                $pdo->prepare('INSERT INTO bank_transactions (statement_id, posted_at, amount, currency) VALUES (?, "2025-03-05", ?, "CZK")')
                    ->execute([(int) $pdo->lastInsertId(), $side === 'issued' ? 800.0 : -800.0]);
                $tx = (int) $pdo->lastInsertId();
                $ids = [];
                foreach ($totals as $i => $total) {
                    $ids[] = $id = $document($side, "SYN-NET-{$side}-{$order}-{$i}", $total);
                    $payments->attach($supplierId, $this->userId, $side, 'bank', $id, $tx, abs($total));
                }
                [$plain, $credit] = $totals[0] > 0 ? $ids : array_reverse($ids);
                self::assertSame([$credit], $payments->counterDocuments($supplierId, $side, $tx, $plain));
                foreach ([1, 2] as $run) {
                    $payments->refreshBalances($supplierId, $side === 'issued' ? $ids : [], $side === 'purchase' ? $ids : [], []);
                    foreach ($ids as $i => $id) {
                        $row = $side === 'issued'
                            ? $this->row('SELECT status, paid_total AS paid FROM invoices WHERE id=? AND supplier_id=?', [$id, $supplierId])
                            : $this->row('SELECT status, paid_amount_invoice_ccy AS paid FROM purchase_invoices WHERE id=? AND supplier_id=?', [$id, $supplierId]);
                        self::assertSame(['paid', abs($totals[$i])], [$row['status'], (float) $row['paid']], "{$side} {$order}/{$i}, běh {$run}");
                    }
                }
            }
        }
    }

    public function testCashLinkRejectsPartialAllocation(): void
    {
        $supplierId = $this->supplier();
        $pdo = $this->db->pdo();
        $supplier = $this->row('SELECT country_id, default_currency_id, default_vat_rate_id
            FROM supplier WHERE id=?', [$supplierId]);
        $pdo->prepare('INSERT INTO clients
            (supplier_id, company_name, street, city, zip, country_id, main_email,
             currency_default_id, vat_rate_default_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
            $supplierId, 'Synthetic partner', 'Testovací 1', 'Vzorov', '10000', $supplier['country_id'],
            'partner@example.invalid', $supplier['default_currency_id'], $supplier['default_vat_rate_id'],
        ]);
        $purchaseId = (new MigratedDocumentWriter($this->db))->insertPurchase(new MigratedPurchaseDocument(
            $supplierId, (int) $pdo->lastInsertId(), true, 'SYN-PARTIAL', 'SYN-VENDOR-PARTIAL', 'invoice',
            '2025-03-01', '2025-03-01', '2025-03-14', '2025-03-01', 'import',
            (int) $supplier['default_currency_id'], null, false, false, '{}',
            100.0, 21.0, 121.0, 0.0, 'booked', 'none', null, null, $this->userId,
        ));
        $payments = new MigratedPaymentWriter($this->db);
        $registerId = $payments->cashRegister($supplierId, 'Synthetic register');
        $cashId = $payments->insertCash($supplierId, $registerId, 'SYN-CASH-PARTIAL',
            '2025-03-02', 'Partial allocation', 200.0, false, $this->userId);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('cash_payment_ambiguous');
        $payments->attach($supplierId, $this->userId, 'purchase', 'cash', $purchaseId, $cashId, 60.0);
    }
}
