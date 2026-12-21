<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Closing\StockAccountingReconciliation;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockReturnMatchingService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;

final class StockReturnMatchingTest extends StockTestCase
{
    use IsolatedSupplierTrait;

    public static function types(): iterable
    {
        yield 'vratka první, rozdíl zboží v MD' => ['goods', '131', '504', '-2', 80, false, '20.00'];
        yield 'dobropis první, rozdíl materiálu v D' => ['material', '111', '501', '2', 120, true, '-20.00'];
        yield 'stejná hodnota bez zápisu' => ['goods', '131', '504', '-2', 100, true, '0.00'];
    }

    #[DataProvider('types')]
    public function testMatchPartialReturnAndCreditThenUndo(
        string $type, string $acquisition, string $expense, string $creditQty, int $price, bool $creditFirst, string $difference,
    ): void {
        [$supplier, $warehouse, $card, $vendor, $posting, $matching] = $this->company($type);
        $purchase = $this->purchaseInvoice($supplier, $vendor, ['issue_date' => '2099-01-08']);
        $purchaseItem = $this->purchaseInvoiceItem($purchase, $card, '10', 100);
        $this->postPurchase($posting, $supplier, $purchase, '2099-01-08');
        $receipt = $this->receivePurchase($supplier, $warehouse, $purchase, $purchaseItem, '10');
        $credit = $this->purchaseInvoice($supplier, $vendor, ['issue_date' => '2099-01-20']);
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET document_kind = 'credit_note', parent_purchase_invoice_id = ? WHERE id = ?")
            ->execute([$purchase, $credit]);
        $item = $this->purchaseInvoiceItem($credit, $card, $creditQty, $price);
        if ($creditFirst) {
            $this->postPurchase($posting, $supplier, $credit, '2099-01-20');
        }
        $draft = $this->documents->create($supplier, ['doc_type' => 'issue', 'warehouse_id' => $warehouse, 'doc_date' => '2099-01-19',
            'description' => 'Vratka dodavateli', 'accounting_purpose' => 'supplier_return', 'lines' => [['stock_item_id' => $card, 'qty' => '2']]], $this->userId);
        $return = $this->documents->post($supplier, (int) $draft['id'], $this->userId);
        if (!$creditFirst) {
            self::assertFalse($matching->detail($supplier, $credit, $return['doc_number'])['enabled']);
            $this->postPurchase($posting, $supplier, $credit, '2099-01-20');
        }
        $line = (int) $return['lines'][0]['id'];
        self::assertSame('2.000', $matching->detail($supplier, $credit, $return['doc_number'])['returns'][0]['remaining_qty']);
        self::assertSame('2.000', $matching->detail($supplier, $credit, '')['items'][0]['remaining_qty']);
        $date = '2099-01-22';
        $period = $this->container->get(AccountingPeriodRepository::class)->findByYear($supplier, 2099);
        $reconciliation = $this->container->get(StockAccountingReconciliation::class);
        self::assertEquals($price === 100 ? [] : [$acquisition => 2 * (float) $difference],
            $reconciliation->report($supplier, $period, $date)['pending']);
        $preview = $matching->preview($supplier, $credit, $item, $line, '1', $date);
        self::assertSame($difference, $preview['difference']);
        $first = $matching->create($supplier, $credit, $item, $line, '1', $date, $preview['preview_hash'], 'first-0001', $this->userId);
        self::assertSame($first, $matching->create($supplier, $credit, $item, $line, '1.000', $date, $preview['preview_hash'], 'first-0001', $this->userId));
        self::assertSame('1.000', $matching->detail($supplier, $credit, $return['doc_number'])['returns'][0]['remaining_qty']);
        try {
            $matching->create($supplier, $credit, $item, $line, '1', $date, $preview['preview_hash'], 'stale-0001', $this->userId);
            self::fail('Další dílčí párování vyžaduje nový náhled z aktuálních zůstatků.');
        } catch (StockException $e) {
            self::assertSame('stock_return_preview_changed', $e->errorCode);
        }
        if ($price === 100) {
            self::assertNull($first['journal_entry_id']);
        } else {
            $accounts = $price < 100
                ? [$acquisition . ':credit' => '20.00', $expense . ':debit' => '20.00']
                : [$acquisition . ':debit' => '20.00', $expense . ':credit' => '20.00'];
            self::assertSame($accounts, $this->entry($supplier, (int) $first['journal_entry_id']));
            try {
                $posting->reverseManual($supplier, (int) $first['journal_entry_id'], ['entry_date' => $date]);
                self::fail('Přímé storno zápisu by ponechalo párování účinné.');
            } catch (PostingException $e) {
                self::assertSame('stock_return_match_managed', $e->errorCode);
            }
        }
        try {
            $posting->reverseDocument($supplier, 'purchase_invoice', $credit);
            self::fail('Přímé storno dobropisu by ponechalo párování účinné.');
        } catch (PostingException $e) {
            self::assertSame('stock_return_match_managed', $e->errorCode);
        }
        try {
            $this->documents->reverse($supplier, $return['id'], [], $this->userId);
            self::fail('Storno výdejky by ponechalo párování účinné.');
        } catch (StockException $e) {
            self::assertSame('stock_return_match_managed', $e->errorCode);
        }
        try {
            $this->documents->correctReceiptBase($supplier, $receipt['id'], [$receipt['lines'][0]['id'] => '1100.00'], $this->userId);
            self::fail('Přehrání ocenění nesmí změnit cenu vypořádané vratky.');
        } catch (StockException $e) {
            self::assertSame('stock_return_match_managed', $e->errorCode);
        }
        self::assertSame('200.00', $this->docsRepo->lines($supplier, $return['id'])[0]['value_total']);
        $this->db->pdo()->prepare("INSERT INTO accounting_supplier_settings (supplier_id, locked_until) VALUES (?, '2099-01-31')
            ON DUPLICATE KEY UPDATE locked_until = VALUES(locked_until)")->execute([$supplier]);
        try {
            $matching->preview($supplier, $credit, $item, $line, '1', $date);
            self::fail('I párování bez rozdílu podléhá zámku období.');
        } catch (StockException $e) {
            self::assertSame('period_not_open', $e->errorCode);
        }
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE accounting_periods SET approved_at = NOW() WHERE supplier_id = ? AND id = ?")
            ->execute([$supplier, $period['id']]);
        try {
            $matching->preview($supplier, $credit, $item, $line, '1', '2099-02-01');
            self::fail('Párování vyžaduje otevřené období bez schválení.');
        } catch (StockException $e) {
            self::assertSame('period_not_open', $e->errorCode);
        }
        $pdo->prepare('UPDATE accounting_periods SET approved_at = NULL WHERE supplier_id = ? AND id = ?')
            ->execute([$supplier, $period['id']]);
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2100, '2100-01-01', '2100-12-31');
        $pdo->prepare("INSERT INTO stock_accounting_methods (supplier_id, starts_on, method) VALUES (?, '2100-01-01', 'B')")
            ->execute([$supplier]);
        try {
            $matching->unlink($supplier, $credit, (int) $first['id'], '2100-01-04', $this->userId);
            self::fail('Storno nesmí změnit období způsobu B.');
        } catch (StockException $e) {
            self::assertSame('stock_return_ineligible', $e->errorCode);
        }
        $date = '2099-02-01';
        $preview = $matching->preview($supplier, $credit, $item, $line, '1', $date);
        $second = $matching->create($supplier, $credit, $item, $line, '1', $date, $preview['preview_hash'], 'second-0001', $this->userId);
        self::assertSame([], $matching->detail($supplier, $credit, $return['doc_number'])['items']);
        self::assertSame([], $matching->detail($supplier, $credit, $return['doc_number'])['returns']);
        $report = $reconciliation->report($supplier, $period, $date);
        self::assertSame([], $report['pending']);
        self::assertSame([], $report['items']);
        self::assertTrue($report['ok'], json_encode($report));
        $matching->unlink($supplier, $credit, (int) $first['id'], '2099-02-02', $this->userId);
        $unlinked = $matching->unlink($supplier, $credit, (int) $second['id'], '2099-02-02', $this->userId);
        self::assertSame($price === 100, $unlinked['reversal_entry_id'] === null);
        self::assertSame('2099-02-02', $unlinked['reversed_on']);
        $report = $reconciliation->report($supplier, $period, $date);
        self::assertSame([], $report['pending']);
        self::assertSame([], $report['items']);
        self::assertTrue($report['ok'], json_encode($report));
        self::assertEquals($price === 100 ? [] : [$acquisition => 2 * (float) $difference],
            $reconciliation->report($supplier, $period, '2099-02-02')['pending']);
    }

    public function testPostedDiscountDoesNotReallocateWhenCreditNoteArrivesBeforeAnotherReceipt(): void
    {
        [$supplier, $warehouse, $card, $vendor, $posting] = $this->company('goods');
        $other = $this->item($supplier, 'DRUHA-POLOZKA');
        $invoice = $this->purchaseInvoice($supplier, $vendor, ['issue_date' => '2099-01-08']);
        $returned = $this->purchaseInvoiceItem($invoice, $card, '1', 100);
        $kept = $this->purchaseInvoiceItem($invoice, $other, '1', 100, 1);
        $discount = $this->purchaseInvoiceItem($invoice, null, '-1', 20, 2);
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE purchase_invoice_items SET description = 'Jiná položka zásoby' WHERE id = ?")->execute([$kept]);
        $pdo->prepare("UPDATE purchase_invoice_items SET description = 'Sleva' WHERE id = ?")->execute([$discount]);
        $this->postPurchase($posting, $supplier, $invoice, '2099-01-08');
        self::assertSame(90.0, $posting->purchaseStockAcquisitionItems($supplier, $invoice)[$kept]['amount']);
        $credit = $this->purchaseInvoice($supplier, $vendor, ['issue_date' => '2099-01-11']);
        $pdo->prepare("UPDATE purchase_invoices SET document_kind = 'credit_note', parent_purchase_invoice_id = ? WHERE id = ?")->execute([$invoice, $credit]);
        $this->purchaseInvoiceItem($credit, $card, '-1', 100);
        $this->postPurchase($posting, $supplier, $credit, '2099-01-11');
        $acquisition = $posting->purchaseStockAcquisitionItems($supplier, $invoice);
        self::assertSame(90.0, $acquisition[$returned]['amount']);
        self::assertSame(90.0, $acquisition[$kept]['amount']);
        $receipt = $this->receivePurchase($supplier, $warehouse, $invoice, $kept, '1');
        self::assertSame('90.00', $receipt['lines'][0]['value_total']);
    }

    public function testAnalyticTransferAndDifferenceAreTwoPairs(): void
    {
        [$supplier, $warehouse, $card, $vendor, $posting, $matching] = $this->company('goods');
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO accounting_entry_form_history (supplier_id, valid_from, entry_form) VALUES (?, '2099-01-01', 'single')")
            ->execute([$supplier]);
        $accounts = $this->container->get(ChartOfAccountsRepository::class);
        $parent = $accounts->findByCode($supplier, '131', '2099-01-01')['id'];
        foreach (['131.811', '131.812'] as $code) {
            $accounts->insert($supplier, ['account_code' => $code, 'name' => 'Analytika ' . $code,
                'account_type' => 'asset', 'normal_side' => 'debit', 'parent_id' => $parent, 'is_synthetic' => false], '2099-01-01', $this->userId);
        }
        $pdo->prepare("INSERT INTO posting_rules (supplier_id, rule_key, description, debit_account_code, credit_account_code, priority, is_active)
            VALUES (?, 'stock.a.supplier_return.goods', 'Vratka s analytikou', '131.812', '132', 10, 1)")->execute([$supplier]);
        $this->receiveStock($supplier, $warehouse, $card, '5', 100);
        $draft = $this->documents->create($supplier, ['doc_type' => 'issue', 'warehouse_id' => $warehouse, 'doc_date' => '2099-01-19',
            'description' => 'Vratka dodavateli', 'accounting_purpose' => 'supplier_return', 'lines' => [['stock_item_id' => $card, 'qty' => '1']]], $this->userId);
        $return = $this->documents->post($supplier, (int) $draft['id'], $this->userId);
        $line = (int) $return['lines'][0]['id'];
        $credit = $this->purchaseInvoice($supplier, $vendor, ['issue_date' => '2099-01-20']);
        $pdo->prepare("UPDATE purchase_invoices SET document_kind = 'credit_note' WHERE id = ?")->execute([$credit]);
        $item = $this->purchaseInvoiceItem($credit, $card, '-1', 80);
        $this->postPurchase($posting, $supplier, $credit, '2099-01-20');
        $preview = $matching->preview($supplier, $credit, $item, $line, '1', '2099-01-20');
        $match = $matching->create($supplier, $credit, $item, $line, '1', '2099-01-20', $preview['preview_hash'], 'analyt-001', $this->userId);
        $stmt = $pdo->prepare("SELECT GROUP_CONCAT(a.account_code ORDER BY l.side SEPARATOR '/') AS pair_codes
            FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = l.supplier_id
            WHERE l.supplier_id = ? AND l.entry_id = ? AND l.pair_no IS NOT NULL GROUP BY l.pair_no ORDER BY pair_codes");
        $stmt->execute([$supplier, $match['journal_entry_id']]);
        self::assertSame(['131/131.812', '504/131.812'], $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    private function company(string $type): array
    {
        $supplier = $this->createSupplier('double_entry');
        $pdo = $this->db->pdo();
        $this->setVatPayerAt($pdo, $supplier, '1900-01-01', true);
        $pdo->prepare("UPDATE supplier SET accounting_enabled = 1, stock_method = 'A', stock_a_settlements = 1 WHERE id = ?")->execute([$supplier]);
        $pdo->prepare("INSERT INTO stock_accounting_methods (supplier_id, starts_on, method) VALUES (?, '2099-01-01', 'A')")->execute([$supplier]);
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier);
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2099, '2099-01-01', '2099-12-31');
        return [$supplier, $this->warehouse($supplier), $this->item($supplier, 'VRATKA', $type), $this->client($supplier),
            $this->container->get(PostingService::class), $this->container->get(StockReturnMatchingService::class)];
    }

    private function postPurchase(PostingService $posting, int $supplier, int $invoice, string $date): void
    {
        $this->db->pdo()->prepare('UPDATE purchase_invoices p JOIN (SELECT purchase_invoice_id,
            SUM(total_without_vat) AS base, SUM(total_vat) AS vat, SUM(total_with_vat) AS total
            FROM purchase_invoice_items WHERE purchase_invoice_id = ? GROUP BY purchase_invoice_id) i ON i.purchase_invoice_id = p.id
            SET p.total_without_vat = i.base, p.total_vat = i.vat, p.total_with_vat = i.total WHERE p.supplier_id = ?')->execute([$invoice, $supplier]);
        $posting->postDocument($supplier, 'purchase_invoice', $invoice, $posting->buildFromPurchaseInvoice($supplier, $invoice),
            ['entry_date' => $date, 'posted_by' => $this->userId]);
    }

    private function receivePurchase(int $supplier, int $warehouse, int $purchase, int $purchaseItem, string $quantity): array
    {
        $receipt = $this->receipts->createReceipt($supplier, $purchase, ['warehouse_id' => $warehouse, 'doc_date' => '2099-01-12',
            'lines' => [['purchase_invoice_item_id' => $purchaseItem, 'quantity' => $quantity]]], $this->userId);
        return $this->documents->post($supplier, (int) $receipt['id'], $this->userId);
    }

    private function entry(int $supplier, int $id): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT CONCAT(a.account_code, ':', l.side), SUM(l.amount)
            FROM journal_entry_lines l JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
            WHERE l.supplier_id = ? AND l.entry_id = ? GROUP BY a.account_code, l.side ORDER BY a.account_code, l.side");
        $stmt->execute([$supplier, $id]);
        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }
}
