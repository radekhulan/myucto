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

    #[\PHPUnit\Framework\Attributes\DataProvider('datedCostValuations')]
    public function testLockedReceiptDifferenceFollowsShelfAndFurtherIssues(bool $fifo, bool $fullyIssued, bool $taxAssessment = false): void
    {
        $year = 2099;
        $receiptDate = '2099-01-10';
        $firstIssueDate = '2099-01-11';
        $matchingDate = '2099-02-01';
        $futureIssueDate = '2099-02-02';
        $unlinkDate = '2099-02-03';
        $supplier = $this->supplierUsingA('2099-01-01');
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE supplier SET stock_a_settlements = 1, accounting_enabled = 1, stock_fifo_accounting_from = ? WHERE id = ?')
            ->execute([$fifo ? '2099-01-01' : null, $supplier]);
        $warehouse = $this->warehouse($supplier);
        $card = $this->item($supplier, 'DATOVANA-KOREKCE');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier);
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, $year, '2099-01-01', '2099-12-31');
        $receipt = $this->receiveStock($supplier, $warehouse, $card, '10.000', 100, $receiptDate);
        $line = (int) $receipt['lines'][0]['id'];
        $issue = $this->postDatedCostTestIssue($supplier, $warehouse, $card, $fullyIssued ? '10.000' : '4.000', $firstIssueDate,
            $taxAssessment ? 'shortage' : 'consumption');
        if ($taxAssessment) {
            $pdo->prepare('UPDATE supplier SET stock_a_tax = 1 WHERE id = ?')->execute([$supplier]);
            $assessment = $this->container->get(\MyInvoice\Service\Stock\Tax\StockTaxAssessmentService::class);
            $assessment->approve($supplier, (int) $issue['id'], [
                'accounting_revision' => (int) $issue['accounting_revision'], 'income_treatment' => 'nondeductible',
                'reason' => 'Zjištění při kontrole', 'evidence_ref' => 'A-2099', 'vat_treatment' => 'not_applicable',
                'protocol' => ['cause' => 'Manko', 'procedure' => 'Přepočet', 'place' => 'Sklad', 'disposition' => 'Vyřazení',
                    'responsible_person' => 'Jan Vzor', 'evidence_ref' => 'A-2099', 'performed_on' => $firstIssueDate, 'time' => '09:45'],
            ], $this->userId);
        }


        $invoice = $this->purchaseInvoice($supplier, $this->client($supplier), ['issue_date' => $matchingDate]);
        $item = $this->purchaseInvoiceItem($invoice, $card, '10.000', 120);
        $this->refreshInvoiceTotals($invoice);
        $posting = $this->container->get(PostingService::class);
        $posting->postDocument($supplier, 'purchase_invoice', $invoice, $posting->buildFromPurchaseInvoice($supplier, $invoice), [
            'entry_date' => $matchingDate, 'posted_by' => $this->userId,
        ]);
        if (!$taxAssessment) {
            $pdo->prepare("INSERT INTO accounting_supplier_settings (supplier_id, locked_until) VALUES (?, '2099-01-31')
                ON DUPLICATE KEY UPDATE locked_until = VALUES(locked_until)")->execute([$supplier]);
        }

        $service = $this->container->get(StockPurchaseMatchingService::class);
        $key = '23ab3412-12ab-00ef-aaaa-123456789ac0';
        try {
            $service->create($supplier, $invoice, $item, $line, '10.000', false, $key, $this->userId, correctionDate: $taxAssessment ? null : $matchingDate);
            self::fail('Párování vyžaduje souhlas s dopadem dodatečného zaúčtování.');
        } catch (StockException $error) {
            self::assertSame('stock_match_price_difference', $error->errorCode);
            self::assertSame($fullyIssued ? '0.00' : '120.00', $error->details['stock_value']);
            self::assertSame($fullyIssued ? '200.00' : '80.00', $error->details['expense_value']);
            $impact = $error->details['expected_impact'];
        }
        try {
            $service->create($supplier, $invoice, $item, $line, '10.000', true, $key, $this->userId, '200.00', str_repeat('0', 64), $matchingDate);
            self::fail('Změněný dopad vyžaduje nový souhlas.');
        } catch (StockException $error) {
            self::assertSame('stock_match_price_difference', $error->errorCode);
        }
        $match = $service->create($supplier, $invoice, $item, $line, '10.000', true, $key, $this->userId, '200.00', $impact, $matchingDate);
        self::assertSame('1000.00', $match['receipt_amount']);
        self::assertSame('1200.00', $match['invoice_amount']);
        self::assertSame($match, $service->create($supplier, $invoice, $item, $line, '10.000', true, $key, $this->userId, '200.00', $impact, $matchingDate));
        self::assertSame(['qtyT' => $fullyIssued ? 0 : 6000, 'valueC' => $fullyIssued ? 0 : 72000], $this->level($supplier, $warehouse, $card));
        self::assertSame('1000.00', $this->docsRepo->lines($supplier, (int) $receipt['id'])[0]['value_total']);
        self::assertSame($fullyIssued ? '1000.00' : '400.00', $this->docsRepo->lines($supplier, (int) $issue['id'])[0]['value_total']);
        if ($taxAssessment) {
            $snapshot = $assessment->document($supplier, (int) $issue['id']);
            self::assertSame('400.00', $snapshot['history'][0]['book_cost']);
            self::assertSame('400.00', $snapshot['history'][0]['nondeductible']);
            self::assertSame($issue['journal_entry_id'], $this->docsRepo->find($supplier, (int) $issue['id'])['journal_entry_id']);
        }
        $balances = $this->container->get(\MyInvoice\Service\Stock\StockWarehouseAnalytics::class);
        self::assertSame($fullyIssued ? 0 : 60000, $balances->balances($supplier, $firstIssueDate)[$warehouse]['goods']);
        self::assertSame($fullyIssued ? 0 : 72000, $balances->balances($supplier, $matchingDate)[$warehouse]['goods']);

        $ledger = $this->container->get(\MyInvoice\Service\Stock\StockLedgerReader::class);
        $period = $this->container->get(AccountingPeriodRepository::class)->findByYear($supplier, $year);
        $reconciliation = $this->container->get(StockAccountingReconciliation::class);
        $report = $reconciliation->report($supplier, $period, $matchingDate);
        self::assertSame([], $report['pending']);
        self::assertSame([], $report['items']);
        self::assertTrue($report['ok'], json_encode($report));
        $ledgerRows = $ledger->page($supplier, $warehouse, $card, $matchingDate);
        self::assertCount($fullyIssued ? 2 : 3, $ledgerRows);
        if (!$fullyIssued) {
            self::assertSame('120.00', $ledgerRows[2]['value_total']);
            $later = $this->postDatedCostTestIssue($supplier, $warehouse, $card, '2.000', $futureIssueDate);
            self::assertSame('240.00', $later['lines'][0]['value_total']);
        }
        $service->unlink($supplier, $invoice, $match['id'], $this->userId, $unlinkDate);
        self::assertSame([], $reconciliation->report($supplier, $period, $matchingDate)['items']);
        self::assertCount(2, $reconciliation->report($supplier, $period, $unlinkDate)['items']);
        self::assertSame(['qtyT' => $fullyIssued ? 0 : 4000, 'valueC' => $fullyIssued ? 0 : 40000], $this->level($supplier, $warehouse, $card));
        $statement = $pdo->prepare('SELECT a.account_code, e.entry_date, SUM(IF(l.side = "debit", l.signed_amount, -l.signed_amount)) AS amount
            FROM stock_dated_cost_adjustments j JOIN journal_entries e ON e.supplier_id = j.supplier_id AND e.id = j.journal_entry_id
            JOIN journal_entry_lines l ON l.supplier_id = e.supplier_id AND l.entry_id = e.id
            JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
            WHERE j.supplier_id = ? AND j.match_id = ? GROUP BY a.account_code, e.entry_date');
        $statement->execute([$supplier, $match['id']]);
        $actual = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $actual[$row['entry_date']][$row['account_code']] = $row['amount'];
        }
        $firstExpense = $taxAssessment ? 549 : 501;
        self::assertSame('-200.00', $actual[$matchingDate][131]);
        self::assertSame($fullyIssued ? '200.00' : '80.00', $actual[$matchingDate][$firstExpense]);
        self::assertSame('200.00', $actual[$unlinkDate][131]);
        self::assertSame($fullyIssued ? '-200.00' : ($taxAssessment ? '-80.00' : '-120.00'), $actual[$unlinkDate][$firstExpense]);
        if ($taxAssessment) {
            self::assertSame('-40.00', $actual[$unlinkDate][501]);
        }
    }

    public static function datedCostValuations(): iterable
    {
        yield 'vážený průměr' => [false, false];
        yield 'FIFO' => [true, false];
        yield 'plně vydané' => [true, true];
        yield 'schválené daňové posouzení výdeje' => [false, false, true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('datedCostRounding')]
    public function testDatedCostReversalFollowsSameDayTransferAndUsesActualRemainingCent(string $unitPrice, string $difference,
                                                                                          string $transferValue, int $beforeReversal): void
    {
        $date = '2099-02-01';
        $supplier = $this->supplierUsingA('2099-01-01');
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET stock_a_settlements = 1, stock_a_analytics = 1, stock_fifo_accounting_from = '2099-01-01' WHERE id = ?")
            ->execute([$supplier]);
        $source = $this->warehouse($supplier);
        $target = $this->warehouse($supplier, 'DRUHY', false);
        $card = $this->item($supplier, 'DATOVANY-HALEŘ');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier);
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2099, '2099-01-01', '2099-12-31');
        $accounts = $this->container->get(\MyInvoice\Repository\ChartOfAccountsRepository::class);
        $parent = $accounts->findByCode($supplier, '132', '2099-01-01')['id'];
        foreach (['132.811', '132.812'] as $code) {
            $accounts->insert($supplier, ['account_code' => $code, 'name' => 'Sklad ' . $code,
                'account_type' => 'asset', 'normal_side' => 'debit', 'parent_id' => $parent, 'is_synthetic' => false], '2099-01-01');
        }
        $this->container->get(\MyInvoice\Service\Stock\StockWarehouseAnalytics::class)->configure($supplier, '2099-01-01', [
            ['warehouse_id' => $source, 'item_type' => 'goods', 'account_code' => '132.811'],
            ['warehouse_id' => $target, 'item_type' => 'goods', 'account_code' => '132.812'],
        ], $this->userId);
        $receipt = $this->receiveStock($supplier, $source, $card, '2.000', 100, '2099-01-10');
        $invoice = $this->purchaseInvoice($supplier, $this->client($supplier), ['issue_date' => $date]);
        $item = $this->purchaseInvoiceItem($invoice, $card, '2.000', (float) $unitPrice);
        $this->refreshInvoiceTotals($invoice);
        $posting = $this->container->get(PostingService::class);
        $posting->postDocument($supplier, 'purchase_invoice', $invoice, $posting->buildFromPurchaseInvoice($supplier, $invoice), [
            'entry_date' => $date, 'posted_by' => $this->userId,
        ]);

        $service = $this->container->get(StockPurchaseMatchingService::class);
        $line = (int) $receipt['lines'][0]['id'];
        $key = '23ab3412-12ab-00ef-aaaa-123456789ac1';
        try {
            $service->create($supplier, $invoice, $item, $line, '2.000', false, $key, $this->userId, correctionDate: $date);
            self::fail('Párování vyžaduje souhlas s dopadem dodatečného zaúčtování.');
        } catch (StockException $error) {
            self::assertSame('stock_match_price_difference', $error->errorCode);
            self::assertSame($difference, $error->details['stock_value']);
            $impact = $error->details['expected_impact'];
        }
        $match = $service->create($supplier, $invoice, $item, $line, '2.000', true, $key, $this->userId, $difference, $impact, $date);
        $stmt = $pdo->prepare("SELECT a.account_code FROM stock_dated_cost_adjustments j
            JOIN journal_entry_lines l ON l.supplier_id = j.supplier_id AND l.entry_id = j.journal_entry_id
            JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
            WHERE j.supplier_id = ? AND j.match_id = ? ORDER BY a.account_code");
        $stmt->execute([$supplier, $match['id']]);
        self::assertSame(['131', '132.811'], $stmt->fetchAll(\PDO::FETCH_COLUMN));

        $draft = $this->documents->create($supplier, [
            'doc_type' => 'transfer', 'warehouse_id' => $source, 'warehouse_to_id' => $target,
            'doc_date' => $date, 'description' => 'Převod po spárování',
            'lines' => [['stock_item_id' => $card, 'qty' => '1.000']],
        ], $this->userId);
        $transfer = $this->documents->post($supplier, (int) $draft['id'], $this->userId);
        self::assertSame($transferValue, $transfer['lines'][0]['value_total']);
        $issued = $this->postDatedCostTestIssue($supplier, $target, $card, '1.000', $date);
        self::assertSame($transferValue, $issued['lines'][0]['value_total']);
        self::assertSame(['qtyT' => 1000, 'valueC' => $beforeReversal], $this->level($supplier, $source, $card));

        $service->unlink($supplier, $invoice, $match['id'], $this->userId, $date);
        self::assertSame(['qtyT' => 1000, 'valueC' => 10000], $this->level($supplier, $source, $card));
        self::assertSame(['qtyT' => 0, 'valueC' => 0], $this->level($supplier, $target, $card));
        self::assertSame($transferValue, $this->docsRepo->lines($supplier, (int) $transfer['id'])[0]['value_total']);

        $reader = $this->container->get(\MyInvoice\Service\Stock\StockLedgerReader::class);
        $cursor = null;
        $types = [];
        while (($page = $reader->page($supplier, $source, $card, $date, cursor: $cursor, limit: 1)) !== []) {
            $types[] = $page[0]['doc_type'];
            $cursor = $reader::cursor($page[0]);
        }
        self::assertSame($beforeReversal === 10000
            ? ['receipt', 'valuation_adjustment', 'transfer']
            : ['receipt', 'valuation_adjustment', 'transfer', 'valuation_adjustment'], $types);
    }

    public static function datedCostRounding(): iterable
    {
        yield 'navýšení ceny' => ['100.005', '0.01', '100.01', 10000];
        yield 'snížení ceny' => ['99.995', '-0.01', '100.00', 9999];
    }

    public function testLaterLandedCostsAdjustAssetsAndConsumptionWithoutEditingReceipt(): void
    {
        $supplier = $this->supplierUsingA('2098-01-01');
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE supplier SET stock_a_settlements = 1, accounting_enabled = 1 WHERE id = ?')->execute([$supplier]);
        $warehouse = $this->warehouse($supplier);
        $card = $this->item($supplier, 'DATOVANA-DOPRAVA', 'material');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier);
        $periods = $this->container->get(AccountingPeriodRepository::class);
        $periods->create($supplier, 2098, '2098-01-01', '2098-12-31');
        $periods->create($supplier, 2099, '2099-01-01', '2099-12-31');
        $receipt = $this->receiveStock($supplier, $warehouse, $card, '4.000', 100, '2098-12-20');
        $this->postDatedCostTestIssue($supplier, $warehouse, $card, '1.000', '2098-12-22');
        $costs = $this->postedFreight($supplier, '2099-01-10');
        $pdo->prepare("INSERT INTO accounting_supplier_settings (supplier_id, locked_until) VALUES (?, '2098-12-31')
            ON DUPLICATE KEY UPDATE locked_until = VALUES(locked_until)")->execute([$supplier]);
        $id = (int) $receipt['id'];
        $preview = $this->documents->previewBookLandedCosts($supplier, $id, $costs, $this->userId, 0, '2099-01-11');
        self::assertSame('150.00', $preview['stock_value']);
        self::assertSame('50.00', $preview['expense_value']);
        $this->documents->updateBookLandedCosts($supplier, $id, $costs, $this->userId, 0, $preview['fingerprint'], correctionDate: '2099-01-11');
        self::assertSame(['qtyT' => 3000, 'valueC' => 45000], $this->level($supplier, $warehouse, $card));
        self::assertSame('400.00', $this->docsRepo->lines($supplier, $id)[0]['value_total']);
        self::assertSame('0.00', $this->docsRepo->lines($supplier, $id)[0]['extra_cost']);
        $previewRemoval = $this->documents->previewBookLandedCosts($supplier, $id, [], $this->userId, 1, '2099-01-12');
        self::assertSame('-150.00', $previewRemoval['stock_value']);
        $this->documents->updateBookLandedCosts($supplier, $id, [], $this->userId, 1, $previewRemoval['fingerprint'], correctionDate: '2099-01-12');
        self::assertSame(['qtyT' => 3000, 'valueC' => 30000], $this->level($supplier, $warehouse, $card));
    }

    private function postDatedCostTestIssue(int $supplier, int $warehouse, int $card, string $quantity, string $date, string $purpose = 'consumption'): array
    {
        $draft = $this->documents->create($supplier, [
            'doc_type' => 'issue', 'origin' => 'manual', 'warehouse_id' => $warehouse, 'doc_date' => $date,
            'description' => 'Test datované úpravy', 'accounting_purpose' => $purpose,
            'lines' => [['stock_item_id' => $card, 'qty' => $quantity]],
        ], $this->userId);
        return $this->documents->post($supplier, (int) $draft['id'], $this->userId);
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
