<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Closing\StockAccountingReconciliation;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Stock\StockAcquisitionCostService;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockPurchaseMatchingService;
use MyInvoice\Service\PurchaseInvoice\PurchaseItemReferences;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;

final class StockAPurchaseInvoiceTest extends StockTestCase
{
    use IsolatedSupplierTrait;

    public function testMixedPurchasePostsGoodsMaterialAndServiceWithSharedReceiptAmounts(): void
    {
        $supplier = $this->supplierUsingA();
        $vendor = $this->client($supplier, 'Dodavatel zásob A');
        $goods = $this->item($supplier, 'ZBOZI-A');
        $material = $this->item($supplier, 'MATERIAL-A', 'material');
        $invoice = $this->purchaseInvoice($supplier, $vendor);
        $goodsLine = $this->purchaseInvoiceItem($invoice, $goods, '2.000', 500);
        $materialLine = $this->purchaseInvoiceItem($invoice, $material, '4.000', 50, 1);
        $service = $this->purchaseInvoiceItem($invoice, null, '1.000', 80, 2);
        $discount = $this->purchaseInvoiceItem($invoice, null, '1.000', -120, 3);
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE purchase_invoice_items SET description = 'Sleva' WHERE id = ?")->execute([$discount]);
        $pdo->prepare("UPDATE purchase_invoice_items SET expense_kind = 'service' WHERE id = ?")->execute([$service]);
        $pdo->prepare("UPDATE purchase_invoices SET vat_deduction = 'proportional', vat_deduction_percent = 60 WHERE id = ?")->execute([$invoice]);
        $this->refreshInvoiceTotals($invoice);

        $posting = $this->container->get(PostingService::class);
        $items = $posting->purchaseStockAcquisitionItems($supplier, $invoice);
        $lines = $posting->buildFromPurchaseInvoice($supplier, $invoice);
        $proposal = $this->receipts->proposeForPurchaseInvoice($supplier, $invoice);
        $net = 1160.0;
        $vat = round($net * (float) $this->vatRatePercent / 100, 2);
        $expense = round($net + $vat - round($vat * 0.6, 2), 2);
        $byAccount = array_column($lines, 'amount', 'account_code');
        self::assertSame($goods, $items[$goodsLine]['stock_item_id']);
        self::assertSame('131', $items[$goodsLine]['account_code']);
        self::assertSame('111', $items[$materialLine]['account_code']);
        self::assertSame($items[$goodsLine]['amount'], $byAccount[131]);
        self::assertSame($items[$materialLine]['amount'], $byAccount[111]);
        self::assertSame($expense, round($byAccount[131] + $byAccount[111] + $byAccount[518], 2));
        self::assertEqualsWithDelta($items[$goodsLine]['amount'] / 2, (float) $proposal['lines'][0]['unit_cost'], 0.000001);
        self::assertEqualsWithDelta($items[$materialLine]['amount'] / 4, (float) $proposal['lines'][1]['unit_cost'], 0.000001);
        self::assertSame(round($net + $vat, 2), $byAccount[321]);
    }

    public function testMixedReverseChargeTaxCapitalizesOnlyOnItsOwnStockRow(): void
    {
        $supplier = $this->supplierUsingA();
        $vendor = $this->client($supplier, 'Dodavatel v režimu přenesení');
        $item = $this->item($supplier, 'PRENESENI-DANE');
        $invoice = $this->purchaseInvoice($supplier, $vendor);
        $goods = $this->purchaseInvoiceItem($invoice, $item, '1.000', 1000);
        $service = $this->purchaseInvoiceItem($invoice, null, '1.000', 500, 1);
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE purchase_invoice_items SET vat_rate_snapshot = 21, total_vat = 0, total_with_vat = 1000,
            vat_classification_code = '5' WHERE id = ?")->execute([$goods]);
        $pdo->prepare("UPDATE purchase_invoice_items SET vat_rate_snapshot = 12, total_vat = 60, total_with_vat = 560,
            vat_classification_code = '41', expense_kind = 'service' WHERE id = ?")->execute([$service]);
        $pdo->prepare("UPDATE purchase_invoices SET reverse_charge = 1, vat_deduction = 'none' WHERE id = ?")->execute([$invoice]);
        $this->refreshInvoiceTotals($invoice);

        $posting = $this->container->get(PostingService::class);
        $lines = $posting->buildFromPurchaseInvoice($supplier, $invoice);
        $byAccount = array_column($lines, 'amount', 'account_code');
        self::assertSame(1210.0, $byAccount[131]);
        self::assertSame(560.0, $byAccount[518]);
        self::assertSame(1560.0, $byAccount[321]);
        self::assertSame(210.0, $byAccount['343.200']);
        self::assertSame(1210.0, $posting->purchaseStockAcquisitionItems($supplier, $invoice)[$goods]['amount']);
    }

    public function testLinkedReceiptAmountsUseCumulativeValueAndRejectOverReceipt(): void
    {
        $supplier = $this->supplierUsingA();
        $vendor = $this->client($supplier, 'Dodavatel dílčích příjmů');
        $warehouse = $this->warehouse($supplier);
        $card = $this->item($supplier, 'ZBOZI-DIL');
        $invoice = $this->purchaseInvoice($supplier, $vendor);
        $item = $this->purchaseInvoiceItem($invoice, $card, '3.000', 33.333333);
        $this->refreshInvoiceTotals($invoice);

        $oneReceipt = fn (): array => $this->receipts->createReceipt($supplier, $invoice, [
            'warehouse_id' => $warehouse, 'doc_date' => '2099-06-02',
            'lines' => [['purchase_invoice_item_id' => $item, 'quantity' => '1.000', 'unit_cost' => 99999]],
        ], $this->userId);
        $costs = $this->container->get(StockAcquisitionCostService::class);
        $first = $oneReceipt();
        $second = $oneReceipt();
        $third = $oneReceipt();
        $excess = $oneReceipt();
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $price = [];
            foreach ([$first, $second, $third] as $receipt) {
                $line = $receipt['lines'][0];
                $amount = $costs->linkedReceiptAmounts($supplier, $receipt, [$line])[(int) $line['id']];
                $price[] = $amount;
                $pdo->prepare("UPDATE stock_document_lines SET value_total = ? WHERE id = ?")->execute([$amount, $line['id']]);
                $pdo->prepare("UPDATE stock_documents SET status = 'posted' WHERE id = ?")->execute([$receipt['id']]);
            }
            self::assertSame(['33.33', '33.34', '33.33'], $price);
            $this->expectException(StockException::class);
            $this->expectExceptionMessage('Množství přesahuje');
            $costs->linkedReceiptAmounts($supplier, $excess, $excess['lines']);
        } finally {
            $pdo->rollBack();
        }
    }

    public function testPurchaseOfManufacturedProductCardRequiresGoodsCard(): void
    {
        $supplier = $this->supplierUsingA();
        $invoice = $this->purchaseInvoice($supplier, $this->client($supplier, 'Dodavatel výrobku'));
        $this->purchaseInvoiceItem($invoice, $this->item($supplier, 'VYROBEK', 'product'));
        $this->refreshInvoiceTotals($invoice);
        $this->expectException(PostingException::class);
        $this->expectExceptionMessage('přiřaďte ke kartě zboží');
        $this->container->get(PostingService::class)->buildFromPurchaseInvoice($supplier, $invoice);
    }

    public function testMatchingAllocatesAcrossMultipleInvoicesAndReceiptsWithoutNewStock(): void
    {
        $year = (int) date('Y');
        $date = date('Y-m-d');
        $supplier = $this->supplierUsingA($year . '-01-01');
        $warehouse = $this->warehouse($supplier);
        $vendor = $this->client($supplier, 'Dodavatel postupné fakturace');
        $card = $this->item($supplier, 'DILCI-NAKUP');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier);
        $periods = $this->container->get(AccountingPeriodRepository::class);
        $periodId = $periods->create($supplier, $year, $year . '-01-01', $year . '-12-31');
        $posting = $this->container->get(PostingService::class);
        $meta = ['entry_date' => $date, 'posted_by' => $this->userId];

        $invoiceOne = $this->purchaseInvoice($supplier, $vendor, ['issue_date' => $date]);
        $invoiceTwo = $this->purchaseInvoice($supplier, $vendor, ['issue_date' => $date]);
        $firstItem = $this->purchaseInvoiceItem($invoiceOne, $card, '5.000', 100);
        $secondItem = $this->purchaseInvoiceItem($invoiceTwo, $card, '4.000', 100);
        foreach ([$invoiceOne, $invoiceTwo] as $invoice) {
            $this->refreshInvoiceTotals($invoice);
            $posting->postDocument($supplier, 'purchase_invoice', $invoice, $posting->buildFromPurchaseInvoice($supplier, $invoice), $meta);
        }

        $pdo = $this->db->pdo();
        $receiptOne = $this->receiveStock($supplier, $warehouse, $card, '6.000', 100, $date);
        $receiptTwo = $this->receiveStock($supplier, $warehouse, $card, '3.000', 100, $date);
        self::assertNotNull($receiptOne['journal_entry_id']);
        self::assertNotNull($receiptTwo['journal_entry_id']);
        $firstLine = (int) $receiptOne['lines'][0]['id'];
        $secondLine = (int) $receiptTwo['lines'][0]['id'];
        $service = $this->container->get(StockPurchaseMatchingService::class);
        $keyOne = '23ab3412-12ab-00ef-aaaa-123456789abc';
        $first = $service->create($supplier, $invoiceOne, $firstItem, $firstLine, '5', false, $keyOne, $this->userId);
        self::assertSame($first, $service->create($supplier, $invoiceOne, $firstItem, $firstLine, '5', false, $keyOne, $this->userId));
        $service->create($supplier, $invoiceTwo, $secondItem, $firstLine, '1', false, '23ab3412-12ab-00ef-aaaa-123456789abd', $this->userId);
        $second = $service->create($supplier, $invoiceTwo, $secondItem, $secondLine, '3', false, '23ab3412-12ab-00ef-aaaa-123456789abe', $this->userId);
        self::assertSame('500.00', $first['invoice_amount']);
        self::assertSame('300.00', $second['receipt_amount']);
        self::assertSame([], $service->detail($supplier, $invoiceTwo, $receiptTwo['doc_number'])['receipts']);
        self::assertSame([], $service->detail($supplier, $invoiceTwo)['items']);
        self::assertSame(['qtyT' => 9000, 'valueC' => 90000], $this->level($supplier, $warehouse, $card));
        $period = $periods->findById($supplier, $periodId);
        $report = $this->container->get(StockAccountingReconciliation::class)->report($supplier, $period, $date);
        self::assertSame([], $report['items']);
        self::assertSame([], $report['pending']);
        $protected = (new \MyInvoice\Service\Migration\MoneyS3\DocumentRefresh($this->db))
            ->touched($supplier, false, [$invoiceOne, $invoiceTwo]);
        self::assertArrayHasKey($invoiceOne, $protected);
        self::assertArrayHasKey($invoiceTwo, $protected);

        try {
            PurchaseItemReferences::guardStockAcquisitionCancellation($pdo, $supplier, $invoiceTwo);
            self::fail('Přiřazenou fakturu nelze stornovat.');
        } catch (PostingException $e) {
            self::assertSame('stock_acquisition_in_use', $e->errorCode);
        }
        $service->unlink($supplier, $invoiceTwo, $second['id'], $this->userId);
        self::assertSame('3.000', $service->detail($supplier, $invoiceTwo, $receiptTwo['doc_number'])['receipts'][0]['remaining_qty']);
    }

    public function testMatchCanCorrectAReceivedPartAndUnlinkRestoresItsEstimate(): void
    {
        $year = (int) date('Y');
        $date = date('Y-m-d');
        $supplier = $this->supplierUsingA($year . '-01-01');
        $warehouse = $this->warehouse($supplier);
        $vendor = $this->client($supplier, 'Dodavatel s rozdílem ocenění');
        $card = $this->item($supplier, 'KOREKCE-NAKUPU');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier);
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, $year, $year . '-01-01', $year . '-12-31');

        $invoice = $this->purchaseInvoice($supplier, $vendor, ['issue_date' => $date]);
        $item = $this->purchaseInvoiceItem($invoice, $card, '3.000', 110);
        $this->refreshInvoiceTotals($invoice);
        $posting = $this->container->get(PostingService::class);
        $posting->postDocument($supplier, 'purchase_invoice', $invoice, $posting->buildFromPurchaseInvoice($supplier, $invoice), [
            'entry_date' => $date, 'posted_by' => $this->userId,
        ]);

        $receipt = $this->receiveStock($supplier, $warehouse, $card, '8.000', 100, $date);
        $line = (int) $receipt['lines'][0]['id'];
        $service = $this->container->get(StockPurchaseMatchingService::class);
        $key = '23ab3412-12ab-00ef-aaaa-123456789abf';
        try {
            $service->create($supplier, $invoice, $item, $line, '3.000', false, $key, $this->userId);
            self::fail('Párování vyžaduje potvrzenou opravu ceny.');
        } catch (StockException $e) {
            self::assertSame('stock_match_price_difference', $e->errorCode);
            self::assertSame('30.00', $e->details['difference']);
        }
        self::assertSame(['qtyT' => 8000, 'valueC' => 80000], $this->level($supplier, $warehouse, $card));

        try {
            $service->create($supplier, $invoice, $item, $line, '3.000', true, $key, $this->userId, '29.99');
            self::fail('Změněná cena vyžaduje nové potvrzení.');
        } catch (StockException $e) {
            self::assertSame('stock_match_price_difference', $e->errorCode);
            self::assertSame('30.00', $e->details['difference']);
        }
        $match = $service->create($supplier, $invoice, $item, $line, '3.000', true, $key, $this->userId, '30.00');
        self::assertSame('330.00', $match['invoice_amount']);
        self::assertSame('330.00', $match['receipt_amount']);
        self::assertSame(['qtyT' => 8000, 'valueC' => 83000], $this->level($supplier, $warehouse, $card));
        self::assertSame('500.00', $service->detail($supplier, $invoice, $receipt['doc_number'])['receipts'][0]['remaining_value']);

        $service->unlink($supplier, $invoice, $match['id'], $this->userId);
        self::assertSame(['qtyT' => 8000, 'valueC' => 80000], $this->level($supplier, $warehouse, $card));
        self::assertSame('800.00', $service->detail($supplier, $invoice, $receipt['doc_number'])['receipts'][0]['remaining_value']);
    }

    public function testCustomsDutyReclassifiesItsOwnSourceInvoiceAndKeepsEvidenceAtReceipt(): void
    {
        $year = (int) date('Y');
        $date = date('Y-m-d');
        $supplier = $this->supplierUsingA($year . '-01-01');
        $warehouse = $this->warehouse($supplier);
        $vendor = $this->client($supplier, 'Dodavatel zásob a dopravy');
        $goods = $this->item($supplier, 'DOPRAVA-ZBOZI');
        $material = $this->item($supplier, 'DOPRAVA-MATERIAL', 'material');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier);
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, $year, $year . '-01-01', $year . '-12-31');
        $invoice = $this->purchaseInvoice($supplier, $vendor, ['issue_date' => $date]);
        $freight = $this->purchaseInvoiceItem($invoice, null, '1.000', 100);
        $this->refreshInvoiceTotals($invoice);
        $posting = $this->container->get(PostingService::class);
        $posting->postDocument($supplier, 'purchase_invoice', $invoice, $posting->buildFromPurchaseInvoice($supplier, $invoice), [
            'entry_date' => $date, 'posted_by' => $this->userId,
        ]);

        $body = [
            'doc_type' => 'receipt', 'origin' => 'manual', 'doc_date' => $date, 'warehouse_id' => $warehouse,
            'description' => 'Příjem s dopravou',
            'lines' => [
                ['stock_item_id' => $goods, 'qty' => '1.000', 'unit_cost' => '600.000000'],
                ['stock_item_id' => $material, 'qty' => '1.000', 'unit_cost' => '400.000000'],
            ],
        ];
        $source = [[
            'purchase_invoice_id' => $invoice, 'purchase_invoice_item_id' => $freight,
            'description' => 'Clo', 'amount' => 100, 'customs_document_number' => '  26CZ12345678901234  ',
        ]];
        $created = $this->documents->create($supplier, $body + ['landed_costs' => $source], $this->userId);
        self::assertSame($invoice, $created['landed_costs'][0]['purchase_invoice_id']);
        self::assertSame('60.00', $created['lines'][0]['extra_cost']);
        self::assertSame('26CZ12345678901234', $created['landed_costs'][0]['customs_document_number']);
        try {
            $this->documents->updateDraft($supplier, (int) $created['id'], $body + ['landed_costs' => [
                array_replace($source[0], ['customs_document_number' => str_repeat('X', 97)]),
            ]], $this->userId);
            self::fail('Příliš dlouhé číslo celního dokladu musí být odmítnuté.');
        } catch (StockException $e) {
            self::assertSame('invalid_document', $e->errorCode);
        }
        $this->documents->deleteDraft($supplier, (int) $created['id'], $this->userId);

        $draft = $this->documents->create($supplier, $body, $this->userId);
        $draft = $this->documents->updateDraft($supplier, (int) $draft['id'], $body + ['landed_costs' => $source], $this->userId);
        self::assertSame($freight, $draft['landed_costs'][0]['purchase_invoice_item_id']);
        self::assertSame('26CZ12345678901234', $draft['landed_costs'][0]['customs_document_number']);
        $posted = $this->documents->post($supplier, (int) $draft['id'], $this->userId);
        $stmt = $this->db->pdo()->prepare(
            'SELECT a.account_code, l.side, SUM(l.amount) AS amount
               FROM journal_entry_lines l
               JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
              WHERE l.supplier_id = ? AND l.entry_id = ? GROUP BY a.account_code, l.side'
        );
        $stmt->execute([$supplier, $posted['journal_entry_id']]);
        $actual = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $actual[$row['account_code']][$row['side']] = $row['amount'];
        }
        self::assertSame('100.00', $actual[518]['credit']);
        self::assertSame('60.00', $actual[131]['debit']);
        self::assertSame('40.00', $actual[111]['debit']);
        self::assertSame('660.00', $actual[132]['debit']);
        self::assertSame('440.00', $actual[112]['debit']);
    }

    public function testReceiptARejectsLandedCostWithoutInvoiceLineAndRawAmountAtPosting(): void
    {
        $year = (int) date('Y');
        $date = date('Y-m-d');
        $supplier = $this->supplierUsingA($year . '-01-01');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier);
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, $year, $year . '-01-01', $year . '-12-31');
        $warehouse = $this->warehouse($supplier);
        $card = $this->item($supplier, 'NEDOLOZENY-NAKLAD');
        $invoice = $this->purchaseInvoice($supplier, $this->client($supplier, 'Dodavatel surovin'), ['issue_date' => $date]);
        $body = [
            'doc_type' => 'receipt', 'origin' => 'manual', 'doc_date' => $date, 'warehouse_id' => $warehouse,
            'description' => 'Příjem s nedoloženým nákladem',
            'lines' => [['stock_item_id' => $card, 'qty' => '2.000', 'unit_cost' => '600.000000', 'extra_cost' => '12.00']],
        ];

        try {
            $this->documents->create($supplier, $body + ['landed_costs' => [['purchase_invoice_id' => $invoice, 'amount' => 12]]], $this->userId);
            self::fail('Příjemka musí doložit fakturu i položku.');
        } catch (StockException $e) {
            self::assertSame('stock_landed_cost_source', $e->errorCode);
        }

        $draft = $this->documents->create($supplier, $body, $this->userId);
        try {
            $this->documents->post($supplier, (int) $draft['id'], $this->userId);
            self::fail('Nedoložený náklad nelze zaúčtovat jako vedlejší náklad.');
        } catch (StockException $e) {
            self::assertSame('stock_landed_cost_source', $e->errorCode);
        }
        self::assertSame(['qtyT' => 0, 'valueC' => 0], $this->level($supplier, $warehouse, $card));
        self::assertSame('draft', $this->docsRepo->find($supplier, (int) $draft['id'])['status']);
    }

    public function testStockCreditNoteOffsetsAcquisitionBeforeSupplierReturnSettlesIt(): void
    {
        $supplier = $this->supplierUsingA();
        $invoice = $this->purchaseInvoice($supplier, $this->client($supplier, 'Dodavatel vratky'));
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET document_kind = 'credit_note' WHERE id = ?")->execute([$invoice]);
        $this->purchaseInvoiceItem($invoice, $this->item($supplier, 'ZBOZI-VRACENE'), '1.000', -1000);
        $this->refreshInvoiceTotals($invoice);
        $lines = $this->container->get(PostingService::class)->buildFromPurchaseInvoice($supplier, $invoice);
        $byAccount = array_column($lines, null, 'account_code');
        self::assertSame('credit', $byAccount[131]['side']);
        self::assertSame(1000.0, $byAccount[131]['amount']);
        self::assertSame('debit', $byAccount[321]['side']);
    }

    private function supplierUsingA(string $start = '2099-01-01'): int
    {
        $supplier = $this->createSupplier('double_entry');
        $pdo = $this->db->pdo();
        $this->setVatPayerAt($pdo, $supplier, '1900-01-01', true);
        $pdo->prepare("UPDATE supplier SET stock_method = 'A' WHERE id = ?")->execute([$supplier]);
        $pdo->prepare("INSERT INTO stock_accounting_methods (supplier_id, starts_on, method) VALUES (?, ?, 'A')")->execute([$supplier, $start]);
        return $supplier;
    }

    private function refreshInvoiceTotals(int $invoice): void
    {
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoices p
               JOIN (SELECT purchase_invoice_id, SUM(total_without_vat) AS base, SUM(total_vat) AS vat, SUM(total_with_vat) AS gross
                       FROM purchase_invoice_items WHERE purchase_invoice_id = ? GROUP BY purchase_invoice_id) total
                 ON total.purchase_invoice_id = p.id
                SET p.total_without_vat = total.base, p.total_vat = total.vat, p.total_with_vat = total.gross'
        )->execute([$invoice]);
    }
}
