<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Eshop\Sets\ProductAssemblyService;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockPurchaseMatchingService;
use MyInvoice\Service\Stock\StockValuationJobService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\DataProvider;

final class StockDatedCostLineageTest extends StockTestCase
{
    use IsolatedSupplierTrait;

    private const CORRECTION_DATE = '2099-02-01';

    public static function methods(): iterable
    {
        yield 'VAP' => [false];
        yield 'FIFO' => [true];
    }

    #[DataProvider('methods')]
    public function testLateMaterialPriceBelongsToFinishedGoodsStillInStock(bool $fifo): void
    {
        [$supplier, $warehouse, $material, $receipt] = $this->scenario($fifo);
        $product = $this->item($supplier, 'OUTPUT', 'product');
        $assemblies = $this->container->get(ProductAssemblyService::class);
        try {
            $assembly = $assemblies->create($supplier, [
                'operation_key' => 'audit-locked-receipt-assembly',
                'stock_item_id' => $product,
                'warehouse_id' => $warehouse,
                'doc_date' => '2099-01-11',
                'quantity' => '4',
                'definition' => ['components' => [['item_id' => $material, 'quantity' => '1']]],
            ], $this->userId);
            self::assertSame('400.00', $assembly['value_total']);
            [$preview, $journal] = $this->settle($supplier, $material, $receipt);
            self::assertSame(['qtyT' => 6000, 'valueC' => 72000], $this->level($supplier, $warehouse, $material));
            $actual = ['preview' => [$preview['stock_value'], $preview['expense_value']],
                'finished_goods' => $this->level($supplier, $warehouse, $product)['valueC'], 'journal' => $journal,
                'reconciled' => $this->reconciled($supplier, self::CORRECTION_DATE)];
            self::assertSame(['200.00', '0.00'], $actual['preview'], json_encode($actual));
            self::assertSame(48000, $actual['finished_goods'], json_encode($actual));
            self::assertSame([111 => '-200.00', 112 => '120.00', 123 => '80.00'], $journal);
            self::assertTrue($actual['reconciled']);
            $parts = $this->recordedParts($supplier);
            self::assertSame(['stock', 'assembly'], array_column($parts, 'kind'));
            self::assertSame(['6.000000000000', '4.000000000000'], array_column($parts, 'quantity'));
            self::assertSame(['120.00', '80.00'], array_column($parts, 'amount'));
            self::assertSame($assembly['receipt_document_id'], $parts[1]['target_document_id']);
        } finally {
            $this->db->pdo()->prepare('DELETE FROM product_assemblies WHERE supplier_id = ?')->execute([$supplier]);
        }
    }

    #[DataProvider('methods')]
    public function testLatePriceOfMaterialSoldUsesTheActualExpenseAccount(bool $fifo): void
    {
        [$supplier, $warehouse, $material, $receipt] = $this->scenario($fifo);
        $issue = $this->issue($supplier, $warehouse, $material, 'sale');
        self::assertSame([112 => '-400.00', 542 => '400.00'], $this->journal($supplier, (int) $issue['journal_entry_id']));
        [$preview, $journal] = $this->settle($supplier, $material, $receipt);
        self::assertSame(['120.00', '80.00'], [$preview['stock_value'], $preview['expense_value']]);
        self::assertSame(['qtyT' => 6000, 'valueC' => 72000], $this->level($supplier, $warehouse, $material));
        self::assertSame([111 => '-200.00', 112 => '120.00', 542 => '80.00'], $journal);
    }

    #[DataProvider('methods')]
    public function testLatePriceRecognizesTheEntireReceiptAfterIssueReversal(bool $fifo): void
    {
        [$supplier, $warehouse, $material, $receipt] = $this->scenario($fifo);
        $this->receiveStock($supplier, $warehouse, $material, '10.000', 200, '2099-01-11');
        $issue = $this->issue($supplier, $warehouse, $material, 'consumption');
        $this->documents->reverse($supplier, (int) $issue['id'], [], $this->userId);
        [$preview, $journal] = $this->settle($supplier, $material, $receipt);
        self::assertSame(['200.00', '0.00'], [$preview['stock_value'], $preview['expense_value']]);
        self::assertSame(['qtyT' => 20000, 'valueC' => 320000], $this->level($supplier, $warehouse, $material));
        self::assertSame([111 => '-200.00', 112 => '200.00'], $journal);
    }

    #[DataProvider('methods')]
    public function testCustomerReturnRestoresTheLateCostShareOfTheOriginalIssue(bool $fifo): void
    {
        [$supplier, $warehouse, $goods, $receipt] = $this->scenario($fifo, 'goods');
        $customer = $this->client($supplier);
        $sale = $this->invoiceDraft($supplier, $customer, over: ['issue_date' => '2099-01-12']);
        $this->invoiceItem($sale, $goods, $warehouse, '4');
        $this->postInvoiceStock($supplier, $sale, 'invoice', '2099-01-12');
        [$preview, $journal] = $this->settle($supplier, $goods, $receipt);
        self::assertSame(['120.00', '80.00'], [$preview['stock_value'], $preview['expense_value']]);
        self::assertSame([131 => '-200.00', 132 => '120.00', 504 => '80.00'], $journal);

        foreach (['2099-02-02' => 96000, '2099-02-03' => 120000] as $date => $remaining) {
            $credit = $this->invoiceDraft($supplier, $customer, 'credit_note', [
                'parent_invoice_id' => $sale, 'issue_date' => $date,
            ]);
            $this->invoiceItem($credit, $goods, $warehouse, '-2');
            $this->postInvoiceStock($supplier, $credit, 'credit_note', $date);
            $return = $this->docsRepo->listByInvoice($supplier, $credit)[0];
            self::assertSame($remaining, $this->level($supplier, $warehouse, $goods)['valueC']);
            self::assertSame([132 => '240.00', 504 => '-240.00'], $this->journal($supplier, (int) $return['journal_entry_id']));
            self::assertTrue($this->reconciled($supplier, $date));
        }
    }

    #[DataProvider('methods')]
    public function testSecondCorrectionAndReversalFollowReturnsAndNewIssues(bool $fifo): void
    {
        [$supplier, $warehouse, $goods, $receipt] = $this->scenario($fifo, 'goods');
        $customer = $this->client($supplier);
        $sale = $this->invoiceDraft($supplier, $customer, over: ['issue_date' => '2099-01-12']);
        $this->invoiceItem($sale, $goods, $warehouse, '4');
        $this->postInvoiceStock($supplier, $sale, 'invoice', '2099-01-12');
        [, , $purchase, $match] = $this->settle($supplier, $goods, $receipt);
        $credit = $this->invoiceDraft($supplier, $customer, 'credit_note', [
            'parent_invoice_id' => $sale, 'issue_date' => '2099-02-02',
        ]);
        $this->invoiceItem($credit, $goods, $warehouse, '-2');
        $this->postInvoiceStock($supplier, $credit, 'credit_note', '2099-02-02');
        $this->adjust($supplier, $receipt, '2099-02-03', -10000);
        self::assertSame(['qtyT' => 8000, 'valueC' => 88000], $this->level($supplier, $warehouse, $goods));
        $issue = $this->issue($supplier, $warehouse, $goods, 'donation', '2099-02-04', '2');
        self::assertSame('220.00', $issue['lines'][0]['value_total']);
        $this->container->get(StockPurchaseMatchingService::class)
            ->unlink($supplier, $purchase, $match, $this->userId, '2099-02-05');
        self::assertSame(['qtyT' => 6000, 'valueC' => 54000], $this->level($supplier, $warehouse, $goods));
        $parts = array_values(array_filter($this->recordedParts($supplier), static fn (array $row): bool => $row['entry_date'] === '2099-02-05'));
        self::assertSame(['-120.00', '-40.00', '-40.00'], array_column($parts, 'amount'));
        self::assertSame(['132', '504', '543'], array_column($parts, 'account_code'));
        $rest = $this->invoiceDraft($supplier, $customer, 'credit_note', [
            'parent_invoice_id' => $sale, 'issue_date' => '2099-02-06',
        ]);
        $this->invoiceItem($rest, $goods, $warehouse, '-2');
        $this->postInvoiceStock($supplier, $rest, 'credit_note', '2099-02-06');
        self::assertSame(['qtyT' => 8000, 'valueC' => 72000], $this->level($supplier, $warehouse, $goods));
    }

    #[DataProvider('methods')]
    public function testNegativeCostThroughTwoAssembliesAndWarehouseTransfer(bool $fifo): void
    {
        [$supplier, $warehouse, $material, $receipt] = $this->scenario($fifo);
        $other = $this->warehouse($supplier, 'DRUHY', false);
        $intermediate = $this->item($supplier, 'SEMI', 'product');
        $product = $this->item($supplier, 'FINAL', 'product');
        $assemblies = $this->container->get(ProductAssemblyService::class);
        try {
            foreach ([[$intermediate, $material, '2099-01-11'], [$product, $intermediate, '2099-01-12']] as [$output, $input, $date]) {
                $assemblies->create($supplier, [
                    'operation_key' => 'locked-receipt-assembly-' . $output, 'stock_item_id' => $output, 'warehouse_id' => $warehouse,
                    'doc_date' => $date, 'quantity' => '4', 'definition' => ['components' => [['item_id' => $input, 'quantity' => '1']]],
                ], $this->userId);
            }
            $transfer = $this->documents->create($supplier, [
                'doc_type' => 'transfer', 'warehouse_id' => $warehouse, 'warehouse_to_id' => $other, 'doc_date' => '2099-01-13',
                'description' => 'Převod výrobku', 'lines' => [['stock_item_id' => $product, 'qty' => '3']],
            ], $this->userId);
            $this->documents->post($supplier, (int) $transfer['id'], $this->userId);
            $firstSale = $this->issue($supplier, $other, $product, 'sale', '2099-01-14', '2');
            $jobs = $this->container->get(StockValuationJobService::class);
            $jobs->enqueue($supplier, '2099-01-31');
            self::assertSame('completed', $jobs->tick($supplier)['status']);
            $origin = $this->adjust($supplier, $receipt, '2099-02-01', -10000);
            self::assertSame(['qtyT' => 6000, 'valueC' => 54000], $this->level($supplier, $warehouse, $material));
            self::assertSame(['qtyT' => 1000, 'valueC' => 9000], $this->level($supplier, $warehouse, $product));
            self::assertSame(['qtyT' => 1000, 'valueC' => 9000], $this->level($supplier, $other, $product));
            $job = $jobs->enqueue($supplier, '2099-02-01');
            self::assertSame('completed', $jobs->tick($supplier)['status']);
            $valuation = $jobs->result($supplier, $job['id']);
            self::assertSame('720.00', $valuation['totals']['value_total']);
            $transferredProduct = array_values(array_filter($valuation['items'], static fn (array $row): bool => $row['stock_item_id'] === $product));
            self::assertSame([$warehouse, $other], array_column($transferredProduct, 'warehouse_id'));
            self::assertSame(['1.000', '1.000'], array_column($transferredProduct, 'qty'));
            self::assertSame(['90.00', '90.00'], array_column($transferredProduct, 'value_total'));
            $parts = $this->recordedParts($supplier);
            $expense = array_values(array_filter($parts, static fn (array $part): bool => $part['kind'] === 'expense'));
            $transferred = array_values(array_filter($parts, static fn (array $part): bool => $part['kind'] === 'assembly' && $part['warehouse_id'] === $other));
            self::assertSame([(int) $transfer['id']], array_column($transferred, 'target_document_id'));
            self::assertSame([(int) $firstSale['id']], array_column($expense, 'target_document_id'));
            self::assertSame(['583'], array_column($expense, 'account_code'));
            $secondSale = $this->issue($supplier, $warehouse, $product, 'sale', '2099-02-02', '1');
            self::assertSame('90.00', $secondSale['lines'][0]['value_total']);
            $this->adjust($supplier, $receipt, '2099-02-03', 10000, ['adjustment_id' => $origin, 'correction_date' => '2099-02-01']);
            self::assertSame(['qtyT' => 6000, 'valueC' => 60000], $this->level($supplier, $warehouse, $material));
            self::assertSame(['qtyT' => 0, 'valueC' => 0], $this->level($supplier, $warehouse, $product));
            self::assertSame(['qtyT' => 1000, 'valueC' => 10000], $this->level($supplier, $other, $product));
        } finally {
            $this->db->pdo()->prepare('DELETE FROM product_assemblies WHERE supplier_id = ?')->execute([$supplier]);
        }
    }

    #[DataProvider('methods')]
    public function testQuoteRejectsNegativeStockBeforeWritingAnyCorrection(bool $fifo): void
    {
        [$supplier, , , $receipt] = $this->scenario($fifo);
        try {
            $this->adjust($supplier, $receipt, '2099-02-01', -100001);
            self::fail('Příliš velká sleva musí být odmítnuta už při náhledu.');
        } catch (StockException $error) {
            self::assertSame('stock_negative_value', $error->errorCode);
            self::assertSame([], $this->recordedParts($supplier));
        }
    }

    #[DataProvider('methods')]
    public function testLateCostRejectsNegativeQuantityInHistoricalLedger(bool $fifo): void
    {
        [$supplier, $warehouse, $material, $receipt] = $this->scenario($fifo);
        $issue = $this->issue($supplier, $warehouse, $material, 'consumption', '2099-01-12', '10');
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE stock_document_lines SET qty = 11 WHERE supplier_id = ? AND id = ?')
            ->execute([$supplier, $issue['lines'][0]['id']]);

        try {
            $this->adjust($supplier, $receipt, '2099-02-01', 10000);
            self::fail('Při záporném historickém množství nelze zaúčtovat dodatečné ocenění.');
        } catch (StockException $error) {
            self::assertSame($fifo ? 'fifo_layer_shortage' : 'stock_dated_cost_lineage', $error->errorCode);
        }
        self::assertSame([], $this->recordedParts($supplier));
        self::assertSame(['qtyT' => 0, 'valueC' => 0], $this->level($supplier, $warehouse, $material));
    }

    #[DataProvider('methods')]
    public function testLateCostRespectsMixingInAverageAndLayersInFifo(bool $fifo): void
    {
        [$supplier, $warehouse, $goods, $receipt] = $this->scenario($fifo, 'goods');
        $this->receiveStock($supplier, $warehouse, $goods, '10', 200, '2099-01-11');
        $issue = $this->issue($supplier, $warehouse, $goods, 'sale', '2099-01-12', '4');
        $this->settle($supplier, $goods, $receipt);
        self::assertSame(['qtyT' => 16000, 'valueC' => $fifo ? 272000 : 256000], $this->level($supplier, $warehouse, $goods));
        $parts = $this->recordedParts($supplier);
        self::assertSame($fifo ? ['6.000000000000', '4.000000000000'] : ['8.000000000000', '2.000000000000'],
            array_column($parts, 'quantity'));
        self::assertSame((int) $issue['id'], $parts[1]['target_document_id']);
    }

    #[DataProvider('methods')]
    public function testCustomerReturnAcrossTransitionToFifoRetainsLatePrice(bool $correctBeforeTransition): void
    {
        [$supplier, $warehouse, $goods, $receipt] = $this->scenario(false, 'goods');
        $customer = $this->client($supplier);
        $sale = $this->invoiceDraft($supplier, $customer, over: ['issue_date' => '2099-01-12']);
        $this->invoiceItem($sale, $goods, $warehouse, '4');
        $this->postInvoiceStock($supplier, $sale, 'invoice', '2099-01-12');
        $start = $correctBeforeTransition ? '2099-02-02' : '2099-02-01';
        if (!$correctBeforeTransition) {
            $this->db->pdo()->prepare('UPDATE supplier SET stock_fifo_accounting_from = ? WHERE id = ?')->execute([$start, $supplier]);
        }
        [, , $purchase, $match] = $this->settle($supplier, $goods, $receipt);
        if ($correctBeforeTransition) {
            $this->db->pdo()->prepare('UPDATE supplier SET stock_fifo_accounting_from = ? WHERE id = ?')->execute([$start, $supplier]);
        }
        $credit = $this->invoiceDraft($supplier, $customer, 'credit_note', [
            'parent_invoice_id' => $sale, 'issue_date' => '2099-02-03',
        ]);
        $this->invoiceItem($credit, $goods, $warehouse, '-2');
        $this->postInvoiceStock($supplier, $credit, 'credit_note', '2099-02-03');
        self::assertSame(['qtyT' => 8000, 'valueC' => 96000], $this->level($supplier, $warehouse, $goods));
        $this->container->get(StockPurchaseMatchingService::class)
            ->unlink($supplier, $purchase, $match, $this->userId, '2099-02-04');
        self::assertSame(['qtyT' => 8000, 'valueC' => 80000], $this->level($supplier, $warehouse, $goods));
    }

    #[DataProvider('methods')]
    public function testSupplierReturnKeepsDocumentedAdjustmentWhenBothSidesUseAcquisition(bool $fifo): void
    {
        [$supplier, $warehouse, $goods, $receipt] = $this->scenario($fifo, 'goods');
        $issue = $this->issue($supplier, $warehouse, $goods, 'supplier_return', '2099-01-12', '10');
        $id = $this->adjust($supplier, $receipt, '2099-02-01', 20000);
        $stmt = $this->db->pdo()->prepare('SELECT journal_entry_id, journal_required FROM stock_dated_cost_adjustments
            WHERE supplier_id = ? AND id = ?');
        $stmt->execute([$supplier, $id]);
        self::assertSame(['journal_entry_id' => null, 'journal_required' => 0], $stmt->fetch(\PDO::FETCH_ASSOC));
        $parts = $this->recordedParts($supplier);
        self::assertSame([(int) $issue['id']], array_column($parts, 'target_document_id'));
        self::assertSame(['131'], array_column($parts, 'account_code'));
        self::assertSame(['131'], array_column($parts, 'counter_account_code'));
        $period = $this->container->get(AccountingPeriodRepository::class)->findByYear($supplier, 2099);
        $report = $this->container->get(\MyInvoice\Service\Accounting\Closing\StockAccountingReconciliation::class)
            ->report($supplier, $period, '2099-02-01');
        self::assertSame([], $report['missing']);
        $this->adjust($supplier, $receipt, '2099-02-02', -20000, ['adjustment_id' => $id, 'correction_date' => '2099-02-01']);
        self::assertSame(['200.00', '-200.00'], array_column($this->recordedParts($supplier), 'amount'));
    }

    #[DataProvider('methods')]
    public function testSecondAccountantCannotConfirmValuationAgainstAnUncommittedIssue(bool $fifo): void
    {
        [$supplier, $warehouse, $goods, $receipt] = $this->scenario($fifo, 'goods');
        [$invoice, $item, $source] = $this->prepareSettlement($supplier, $goods, $receipt);
        $service = $this->container->get(StockPurchaseMatchingService::class);
        $key = '23ab3412-12ab-00ef-aaaa-123456789ac0';
        try {
            $service->create($supplier, $invoice, $item, $source, '10', false, $key, $this->userId, correctionDate: self::CORRECTION_DATE);
            self::fail('Před potvrzením musí být náhled připraven.');
        } catch (StockException $error) {
            self::assertSame('stock_match_price_difference', $error->errorCode);
            self::assertSame('200.00', $error->details['stock_value']);
            $originalImpact = $error->details['expected_impact'];
        }
        $other = \MyInvoice\Infrastructure\Database\Connection::withoutSharedTestConnection(static function () {
            $container = \MyInvoice\Bootstrap::buildContainer();
            $container->get(\MyInvoice\Infrastructure\Database\Connection::class)->pdo()->exec('SET SESSION innodb_lock_wait_timeout = 1');
            return $container->get(StockPurchaseMatchingService::class);
        });
        $confirm = fn (string $impact): array => $other->create($supplier, $invoice, $item, $source, '10', true, $key,
            $this->userId, '200.00', $impact, self::CORRECTION_DATE);
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $issue = $this->issue($supplier, $warehouse, $goods, 'sale', self::CORRECTION_DATE);
            try {
                $confirm($originalImpact);
                self::fail('Dokud se výdej nepotvrdí, druhé spojení musí čekat.');
            } catch (\PDOException $error) {
                self::assertSame(1205, (int) $error->errorInfo[1]);
            }
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
        try {
            $confirm($originalImpact);
            self::fail('Starý náhled po zaúčtování výdeje nesmí projít.');
        } catch (StockException $error) {
            self::assertSame('stock_match_price_difference', $error->errorCode);
            self::assertSame(['120.00', '80.00'], [$error->details['stock_value'], $error->details['expense_value']]);
            self::assertNotSame($originalImpact, $error->details['expected_impact']);
            $newImpact = $error->details['expected_impact'];
        }
        self::assertSame([], $this->recordedParts($supplier));
        $posted = $confirm($newImpact);
        self::assertSame($posted, $confirm($newImpact));
        $parts = $this->recordedParts($supplier);
        self::assertCount(2, $parts);
        self::assertSame((int) $issue['id'], $parts[1]['target_document_id']);
        self::assertSame(['qtyT' => 6000, 'valueC' => 72000], $this->level($supplier, $warehouse, $goods));
    }

    private function adjust(int $supplier, array $receipt, string $date, int $amount, ?array $reverse = null): int
    {
        $service = $this->container->get(\MyInvoice\Service\Stock\StockDatedCostAdjustment::class);
        $line = $receipt['lines'][0];
        $component = ['line_id' => (int) $line['id'], 'line' => $line, 'amount' => $amount,
            'acquisition_account' => $line['item_type'] === 'material' ? '111' : '131', 'source_account' => null];
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $plan = $service->plan($supplier, $receipt, $date, [$component], $reverse);
            $id = $service->apply($supplier, $receipt, $plan, $this->userId);
            $pdo->commit();
            return $id;
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    private function recordedParts(int $supplier): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM stock_dated_cost_breakdown WHERE supplier_id = ? ORDER BY id');
        $stmt->execute([$supplier]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function postInvoiceStock(int $supplier, int $invoice, string $kind, string $date): void
    {
        $stock = $this->container->get(\MyInvoice\Service\Stock\StockIssueService::class);
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $stock->issueForInvoice($supplier, ['id' => $invoice, 'invoice_type' => $kind, 'issue_date' => $date], $this->userId);
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
    }

    private function scenario(bool $fifo, string $type = 'material'): array
    {
        $supplier = $this->createSupplier('double_entry');
        $pdo = $this->db->pdo();
        $this->setVatPayerAt($pdo, $supplier, '1900-01-01', true);
        $pdo->prepare("UPDATE supplier SET stock_method = 'A', stock_a_settlements = 1,
            accounting_enabled = 1, stock_fifo_accounting_from = ? WHERE id = ?")
            ->execute([$fifo ? '2099-01-01' : null, $supplier]);
        $pdo->prepare("INSERT INTO stock_accounting_methods (supplier_id, starts_on, method) VALUES (?, '2099-01-01', 'A')")
            ->execute([$supplier]);
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier);
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2099, '2099-01-01', '2099-12-31');
        $warehouse = $this->warehouse($supplier);
        $material = $this->item($supplier, 'TEST-ITEM', $type);
        return [$supplier, $warehouse, $material,
            $this->receiveStock($supplier, $warehouse, $material, '10.000', 100, '2099-01-10')];
    }

    private function issue(int $supplier, int $warehouse, int $item, string $purpose,
                           string $date = '2099-01-12', string $quantity = '4.000'): array
    {
        $draft = $this->documents->create($supplier, [
            'doc_type' => 'issue', 'warehouse_id' => $warehouse, 'doc_date' => $date,
            'description' => 'Výdej pro test vypořádání ceny',
            'accounting_purpose' => $purpose, 'lines' => [['stock_item_id' => $item, 'qty' => $quantity]],
        ], $this->userId);
        return $this->documents->post($supplier, (int) $draft['id'], $this->userId);
    }

    private function prepareSettlement(int $supplier, int $item, array $receipt): array
    {
        $pdo = $this->db->pdo();
        $date = self::CORRECTION_DATE;
        $invoice = $this->purchaseInvoice($supplier, $this->client($supplier), ['issue_date' => $date]);
        $invoiceLine = $this->purchaseInvoiceItem($invoice, $item, '10.000', 120);
        $pdo->prepare('UPDATE purchase_invoices p JOIN purchase_invoice_items i ON i.purchase_invoice_id = p.id
                       SET p.total_without_vat = i.total_without_vat, p.total_vat = i.total_vat, p.total_with_vat = i.total_with_vat
                       WHERE p.id = ?')->execute([$invoice]);
        $posting = $this->container->get(PostingService::class);
        $posting->postDocument($supplier, 'purchase_invoice', $invoice, $posting->buildFromPurchaseInvoice($supplier, $invoice), [
            'entry_date' => $date, 'posted_by' => $this->userId,
        ]);
        $pdo->prepare("INSERT INTO accounting_supplier_settings (supplier_id, locked_until) VALUES (?, '2099-01-31')
            ON DUPLICATE KEY UPDATE locked_until = VALUES(locked_until)")->execute([$supplier]);
        return [$invoice, $invoiceLine, (int) $receipt['lines'][0]['id']];
    }

    private function settle(int $supplier, int $item, array $receipt): array
    {
        [$invoice, $invoiceLine, $source] = $this->prepareSettlement($supplier, $item, $receipt);
        $pdo = $this->db->pdo();
        $date = self::CORRECTION_DATE;
        $matches = $this->container->get(StockPurchaseMatchingService::class);
        $key = '23ab3412-12ab-00ef-aaaa-123456789ac0';
        try {
            $matches->create($supplier, $invoice, $invoiceLine, $source, '10.000', false, $key, $this->userId, correctionDate: $date);
            self::fail('Náhled dopadu musí vyžadovat potvrzení.');
        } catch (StockException $error) {
            self::assertSame('stock_match_price_difference', $error->errorCode);
            $preview = $error->details;
        }
        $match = $matches->create($supplier, $invoice, $invoiceLine, $source, '10.000', true, $key, $this->userId,
            '200.00', $preview['expected_impact'], $date);
        $lookup = $pdo->prepare('SELECT journal_entry_id FROM stock_dated_cost_adjustments WHERE supplier_id = ? AND match_id = ?');
        $lookup->execute([$supplier, $match['id']]);
        return [$preview, $this->journal($supplier, (int) $lookup->fetchColumn()), $invoice, $match['id']];
    }

    private function reconciled(int $supplier, string $date): bool
    {
        $period = $this->container->get(AccountingPeriodRepository::class)->findByYear($supplier, 2099);
        $reconciliation = $this->container->get(\MyInvoice\Service\Accounting\Closing\StockAccountingReconciliation::class);
        return $reconciliation->report($supplier, $period, $date)['ok'];
    }

    private function journal(int $supplier, int $entry): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT a.account_code, SUM(IF(l.side = 'debit', l.signed_amount, -l.signed_amount))
            FROM journal_entry_lines l JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
            WHERE l.supplier_id = ? AND l.entry_id = ? GROUP BY a.account_code ORDER BY a.account_code");
        $stmt->execute([$supplier, $entry]);
        return $stmt->fetchAll(\PDO::FETCH_KEY_PAIR);
    }
}
