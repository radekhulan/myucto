<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Eshop\Sets\ProductAssemblyService;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockFifoAccountingService;
use MyInvoice\Service\Stock\StockIssueService;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

#[Group('integration')]
final class StockAccountingMovementsTest extends StockTestCase
{
    private const START = '2099-01-01';

    public function testPhysicalMovementsUseBookCostAndOnlyAOwnsJournalEntries(): void
    {
        $supplier = $this->company(true);
        $warehouse = $this->warehouse($supplier);
        $goods = $this->item($supplier, 'GOODS');
        $material = $this->item($supplier, 'MAT', 'material');
        $product = $this->item($supplier, 'PROD', 'product');
        $receipt = $this->receiveStock($supplier, $warehouse, $goods, '10', 100);
        $materialReceipt = $this->receiveStock($supplier, $warehouse, $material, '5', 50);
        $productReceipt = $this->receiveStock($supplier, $warehouse, $product, '3', 80);
        self::assertSame(['131:credit' => '1000.00', '132:debit' => '1000.00'], $this->entry($supplier, $receipt));
        self::assertSame(['111:credit' => '250.00', '112:debit' => '250.00'], $this->entry($supplier, $materialReceipt));
        self::assertSame(['123:debit' => '240.00', '583:credit' => '240.00'], $this->entry($supplier, $productReceipt));
        $sale = $this->move($supplier, $warehouse, $material, 'issue', '2', '2099-01-12', 'sale');
        $return = $this->move($supplier, $warehouse, $material, 'receipt', '1', '2099-01-13', source: (int) $sale['lines'][0]['id']);
        $supplierReturn = $this->move($supplier, $warehouse, $goods, 'issue', '2', '2099-01-13', 'supplier_return');
        $shortage = $this->move($supplier, $warehouse, $goods, 'issue', '1', '2099-01-14', origin: 'inventory');
        $surplus = $this->move($supplier, $warehouse, $goods, 'receipt', '1', '2099-01-15', origin: 'inventory');
        self::assertSame(['112:credit' => '100.00', '542:debit' => '100.00'], $this->entry($supplier, $sale));
        self::assertSame(['112:debit' => '50.00', '542:credit' => '50.00'], $this->entry($supplier, $return));
        self::assertSame(['131:debit' => '200.00', '132:credit' => '200.00'], $this->entry($supplier, $supplierReturn));
        self::assertSame(['132:credit' => '100.00', '549:debit' => '100.00'], $this->entry($supplier, $shortage));
        self::assertSame(['132:debit' => '300.00', '648:credit' => '300.00'], $this->entry($supplier, $surplus));
        $repeat = $this->documents->post($supplier, $receipt['id'], $this->userId);
        self::assertSame($receipt['journal_entry_id'], $repeat['journal_entry_id']);
        $b = $this->company(false);
        $bWarehouse = $this->warehouse($b);
        self::assertNull($this->receiveStock($b, $bWarehouse, $this->item($b, 'B'), '1', 42)['journal_entry_id']);
    }

    public function testLandedCostFromLaterPeriodCannotBeBackdatedToEarlierReceipt(): void
    {
        $supplier = $this->company(true);
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2100, '2100-01-01', '2100-12-31');
        $warehouse = $this->warehouse($supplier);
        $receipt = $this->receiveStock($supplier, $warehouse, $this->item($supplier, 'LATE-FREIGHT'), '10', 100, '2099-12-20');
        try {
            $this->documents->updateBookLandedCosts($supplier, $receipt['id'], $this->postedFreight($supplier, '2100-01-15'), $this->userId, 0);
            self::fail('Náklad z dalšího období se zaúčtoval zpětně k příjemce.');
        } catch (StockException $e) {
            self::assertSame('stock_landed_cost_later_period', $e->errorCode);
        }
        $count = $this->db->pdo()->prepare("SELECT COUNT(*) FROM journal_entries WHERE supplier_id = ? AND source_type = 'stock_adjustment'");
        $count->execute([$supplier]);
        self::assertSame(0, (int) $count->fetchColumn());
        $saved = $this->documents->updateBookLandedCosts($supplier, $receipt['id'], $this->postedFreight($supplier, '2099-12-28'), $this->userId, 0);
        self::assertSame('1200.00', $saved['lines'][0]['value_total']);
    }

    public static function valuationMethods(): iterable
    {
        yield 'VAP' => [false, '1560.00', 104000, '120.00'];
        yield 'účetní FIFO' => [true, '1480.00', 112000, '200.00'];
    }

    #[DataProvider('valuationMethods')]
    public function testCorrectionPostsOnlyDeltasAndReversalCancelsCorrectedValue(bool $fifo, string $revised, int $balance, string $delta): void
    {
        $supplier = $this->company(true, $fifo);
        $warehouse = $this->warehouse($supplier);
        $item = $this->item($supplier, 'COST');
        $receipt = $this->receiveStock($supplier, $warehouse, $item, '10', 100);
        $this->receiveStock($supplier, $warehouse, $item, '10', 140, '2099-01-11');
        $issue = $this->move($supplier, $warehouse, $item, 'issue', '12', '2099-01-12', 'sale');
        $costs = $this->postedFreight($supplier);
        $this->documents->updateBookLandedCosts($supplier, $receipt['id'], $costs, $this->userId, 0);
        self::assertSame($revised, $this->docsRepo->lines($supplier, $issue['id'])[0]['value_total']);
        self::assertSame(['qtyT' => 8000, 'valueC' => $balance], $this->level($supplier, $warehouse, $item));
        self::assertSame($delta, $this->correction($supplier, $issue['id']));
        self::assertSame('200.00', $this->correction($supplier, $receipt['id']));
        $this->documents->updateBookLandedCosts($supplier, $receipt['id'], $costs, $this->userId, 1);
        self::assertSame($delta, $this->correction($supplier, $issue['id']));
        $reverse = $this->documents->reverse($supplier, $issue['id'], [], $this->userId);
        self::assertSame(['132:debit' => $revised, '504:credit' => $revised], $this->entry($supplier, $reverse['reversal']));
        try {
            $this->documents->reverse($supplier, $reverse['reversal']['id'], [], $this->userId);
            self::fail('Protidoklad mohl zaúčtovat druhé storno bez skutečného pohybu.');
        } catch (StockException $e) {
            self::assertSame('stock_reversal_already_counter', $e->errorCode);
        }
        self::assertSame(['qtyT' => 20000, 'valueC' => 260000], $this->level($supplier, $warehouse, $item));
    }

    public function testAccountingWebhookRequiresExplicitOptInAndPreservesAdjustmentRevision(): void
    {
        $supplier = $this->company(true);
        $warehouse = $this->warehouse($supplier);
        $item = $this->item($supplier, 'EVENT');
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO webhook_endpoints (supplier_id, name, url, secret_enc, event_types)
            VALUES (?, 'TEST', 'https://receiver.example.test', '', JSON_ARRAY('stock_document.accounting'))")->execute([$supplier]);
        $this->receiveStock($supplier, $warehouse, $item, '1', 105);
        $pdo->prepare('UPDATE supplier SET stock_a_integrations = 1 WHERE id = ?')->execute([$supplier]);
        $receipt = $this->receiveStock($supplier, $warehouse, $item, '10', 100);
        $costs = $this->postedFreight($supplier);
        $this->documents->updateBookLandedCosts($supplier, $receipt['id'], $costs, $this->userId, 0);
        $this->documents->updateBookLandedCosts($supplier, $receipt['id'], $costs, $this->userId, 1);
        $this->documents->reverse($supplier, $receipt['id'], [], $this->userId);
        $events = $pdo->prepare("SELECT body_json FROM webhook_deliveries WHERE supplier_id = ? ORDER BY id");
        $events->execute([$supplier]);
        $payloads = array_map(static fn ($row) => json_decode($row, true), $events->fetchAll(PDO::FETCH_COLUMN));
        self::assertSame(['post', 'adjust', 'reverse'], array_column($payloads, 'accounting_operation'));
        self::assertSame([0, 1, 1], array_column($payloads, 'accounting_revision'));
        self::assertSame([$receipt['id']], array_values(array_unique(array_column($payloads, 'stock_document_id'))));
        self::assertCount(3, array_unique(array_column($payloads, 'journal_entry_id')));
    }

    public function testLinkedFreightUsesTheOriginalExpenseAndCanBeReversed(): void
    {
        $supplier = $this->company(true);
        $warehouse = $this->warehouse($supplier);
        $item = $this->item($supplier, 'FREIGHT');
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE supplier SET dimensions_enabled = 1 WHERE id = ?')->execute([$supplier]);
        $pdo->prepare("INSERT INTO dimension_types (supplier_id, code, name) VALUES (?, 'FREIGHT', 'Doprava')")
            ->execute([$supplier]);
        $dimensionType = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO dimension_values (supplier_id, type_id, code, name) VALUES (?, ?, 'ROAD', 'Silnice')")
            ->execute([$supplier, $dimensionType]);
        $dimensionValue = (int) $pdo->lastInsertId();
        $receipt = $this->receiveStock($supplier, $warehouse, $item, '10', 100);
        $costs = $this->postedFreight($supplier);
        $pdo->prepare("INSERT INTO dimension_account_rules (supplier_id, dimension_type_id, account_mask, enforcement, default_value_id)
            VALUES (?, ?, '518', 'error', ?)")->execute([$supplier, $dimensionType, $dimensionValue]);
        $rule = (int) $pdo->lastInsertId();
        $preview = $this->documents->previewBookLandedCosts($supplier, $receipt['id'], $costs, $this->userId, 0);
        self::assertCount(4, $preview['rows']);
        self::assertSame('1200.00', $preview['rows'][0]['new_amount']);
        self::assertSame($dimensionValue, array_column($preview['rows'], 'dimensions', 'account_code')[518][0]['value_id']);
        self::assertSame(['qtyT' => 10000, 'valueC' => 100000], $this->level($supplier, $warehouse, $item));
        self::assertSame(0, $this->docsRepo->find($supplier, $receipt['id'])['accounting_revision']);
        $revised = $this->documents->updateBookLandedCosts($supplier, $receipt['id'], $costs, $this->userId, 0, $preview['fingerprint']);
        self::assertSame(1, $revised['accounting_revision']);
        $entry = $pdo->prepare("SELECT CONCAT(a.account_code, ':', l.side), SUM(l.amount)
            FROM stock_accounting_adjustments x
            JOIN journal_entry_lines l ON l.supplier_id = x.supplier_id AND l.entry_id = x.journal_entry_id
            JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
            WHERE x.supplier_id = ? AND x.document_id = ? AND x.revision = 1
            GROUP BY a.account_code, l.side ORDER BY a.account_code, l.side");
        $entry->execute([$supplier, $receipt['id']]);
        self::assertSame([
            '131:debit' => '200.00', '131:credit' => '200.00', '132:debit' => '200.00', '518:credit' => '200.00',
        ], $entry->fetchAll(PDO::FETCH_KEY_PAIR));

        $repeat = $this->documents->updateBookLandedCosts($supplier, $receipt['id'], $costs, $this->userId, 1);
        self::assertSame(1, $repeat['accounting_revision']);
        $pdo->prepare('DELETE FROM dimension_account_rules WHERE supplier_id = ? AND id = ?')->execute([$supplier, $rule]);
        $removed = $this->documents->updateBookLandedCosts($supplier, $receipt['id'], [], $this->userId, 2);
        self::assertSame(2, $removed['accounting_revision']);
        $restored = $this->documents->updateBookLandedCosts($supplier, $receipt['id'], $costs, $this->userId, 3);
        self::assertSame(3, $restored['accounting_revision']);
        $reverse = $this->documents->reverse($supplier, $receipt['id'], [], $this->userId)['reversal'];
        self::assertSame([
            '131:debit' => '1200.00', '131:credit' => '200.00', '132:credit' => '1200.00', '518:debit' => '200.00',
        ], $this->entry($supplier, $reverse));
        $dimensions = $pdo->prepare("SELECT d.dimension_value_id FROM journal_entry_line_dimensions d
            JOIN journal_entry_lines l ON l.supplier_id = d.supplier_id AND l.id = d.line_id
            JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
            WHERE l.supplier_id = ? AND l.entry_id = ? AND a.account_code = '518'");
        $dimensions->execute([$supplier, $reverse['journal_entry_id']]);
        self::assertSame($dimensionValue, $dimensions->fetchColumn());
        self::assertSame(['qtyT' => 0, 'valueC' => 0], $this->level($supplier, $warehouse, $item));
    }

    public function testLandedCostsUseWeightFrozenOnPosting(): void
    {
        $supplier = $this->company(true);
        $warehouse = $this->warehouse($supplier);
        $light = $this->item($supplier, 'LIGHT');
        $heavy = $this->item($supplier, 'HEAVY');
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE stock_items SET weight_g = CASE id WHEN ? THEN 1000 ELSE 3000 END WHERE supplier_id = ? AND id IN (?, ?)")
            ->execute([$light, $supplier, $light, $heavy]);
        $draft = $this->documents->create($supplier, [
            'doc_type' => 'receipt', 'warehouse_id' => $warehouse, 'doc_date' => '2099-01-11', 'description' => 'Příjem podle hmotnosti',
            'lines' => [['stock_item_id' => $light, 'qty' => '1', 'unit_cost' => 100], ['stock_item_id' => $heavy, 'qty' => '1', 'unit_cost' => 100]],
        ], $this->userId);
        $this->documents->post($supplier, $draft['id'], $this->userId);
        $costs = $this->postedFreight($supplier);
        $costs[0]['allocation'] = 'by_weight';
        $pdo->prepare('UPDATE stock_items SET weight_g = 9000 WHERE supplier_id = ? AND id = ?')->execute([$supplier, $light]);
        $doc = $this->documents->updateBookLandedCosts($supplier, $draft['id'], $costs, $this->userId, 0);
        self::assertSame(['50.00', '150.00'], array_column($doc['lines'], 'extra_cost'));
        self::assertSame(['150.00', '250.00'], array_column($doc['lines'], 'value_total'));
    }

    public function testVapCascadesThroughWarehousesAndRevaluesCustomerReturn(): void
    {
        $supplier = $this->company(true);
        $first = $this->warehouse($supplier);
        $second = $this->warehouse($supplier, 'DRUHY', false);
        $third = $this->warehouse($supplier, 'TRETI', false);
        $item = $this->item($supplier, 'CHAIN');
        $this->receiveStock($supplier, $first, $item, '10', 100);
        $transfer = $this->move($supplier, $first, $item, 'transfer', '8', '2099-01-11', target: $second);
        $this->move($supplier, $second, $item, 'transfer', '6', '2099-01-12', target: $third);
        $issue = $this->move($supplier, $third, $item, 'issue', '4', '2099-01-13', 'sale');
        $return = $this->move($supplier, $third, $item, 'receipt', '1', '2099-01-14', source: (int) $issue['lines'][0]['id']);
        $this->receiveStock($supplier, $first, $item, '2', 220, '2099-01-09');
        self::assertNull($transfer['journal_entry_id']);
        self::assertSame('960.00', $this->docsRepo->lines($supplier, $transfer['id'])[0]['value_total']);
        self::assertSame('480.00', $this->docsRepo->lines($supplier, $issue['id'])[0]['value_total']);
        self::assertSame('120.00', $this->docsRepo->lines($supplier, $return['id'])[0]['value_total']);
        self::assertSame('80.00', $this->correction($supplier, $issue['id']));
        self::assertSame('20.00', $this->correction($supplier, $return['id']));
        self::assertSame(['qtyT' => 3000, 'valueC' => 36000], $this->level($supplier, $third, $item));
    }

    #[DataProvider('customerReturnValuations')]
    public function testCustomerCreditCanReturnToAnotherWarehouseOnlyUpToIssuedQuantity(bool $fifo): void
    {
        $supplier = $this->company(true, $fifo);
        $source = $this->warehouse($supplier);
        $target = $this->warehouse($supplier, 'VRATKY', false);
        $item = $this->item($supplier, 'CROSS-WAREHOUSE-RETURN');
        $client = $this->client($supplier);
        $this->receiveStock($supplier, $source, $item, '3', 0.033333);
        $this->receiveStock($supplier, $target, $item, '1', 42);
        $invoice = $this->invoiceDraft($supplier, $client, over: ['issue_date' => '2099-01-11']);
        $this->invoiceItem($invoice, $item, $source, '3');
        $stock = $this->container->get(StockIssueService::class);
        $pdo = $this->db->pdo();
        $post = function (array $header) use ($pdo, $stock, $supplier): array {
            $pdo->beginTransaction();
            try {
                $stock->issueForInvoice($supplier, $header, $this->userId);
                $pdo->commit();
            } finally {
                if ($pdo->inTransaction()) $pdo->rollBack();
            }
            return $this->docsRepo->listByInvoice($supplier, $header['id'])[0];
        };
        $post(['id' => $invoice, 'invoice_type' => 'invoice', 'issue_date' => '2099-01-11']);
        $credit = function (int $warehouse, string $quantity, string $date) use ($supplier, $client, $invoice, $item): array {
            $fields = ['parent_invoice_id' => $invoice, 'issue_date' => $date];
            $id = $this->invoiceDraft($supplier, $client, 'credit_note', $fields);
            $this->invoiceItem($id, $item, $warehouse, $quantity);
            return $fields + ['id' => $id, 'invoice_type' => 'credit_note'];
        };
        $first = $post($credit($target, '-1', '2099-01-12'));
        self::assertSame($target, (int) $first['warehouse_id']);
        self::assertSame(['132:debit' => '0.03', '504:credit' => '0.03'], $this->entry($supplier, $first));
        $second = $post($credit($source, '-2', '2099-01-13'));
        self::assertSame(['132:debit' => '0.07', '504:credit' => '0.07'], $this->entry($supplier, $second));
        $excess = $credit($target, '-0.001', '2099-01-14');
        try {
            $post($excess);
            self::fail('Další vratka překročila součet vydaných kusů.');
        } catch (StockException $e) {
            self::assertSame('stock_return_source_missing', $e->errorCode);
        }
        self::assertSame([], $this->docsRepo->listByInvoice($supplier, $excess['id']));
        self::assertSame(['qtyT' => 2000, 'valueC' => 4203], $this->level($supplier, $target, $item));
        self::assertSame(['qtyT' => 2000, 'valueC' => 7], $this->level($supplier, $source, $item));
    }

    public static function customerReturnValuations(): iterable
    {
        yield 'vážený klouzavý průměr' => [false];
        yield 'FIFO' => [true];
    }

    public function testFifoCustomerReturnsUseRemainderFromAnEarlierVapIssue(): void
    {
        $supplier = $this->company(true);
        $warehouse = $this->warehouse($supplier);
        $item = $this->item($supplier, 'FIFO-HISTORICAL-RETURN');
        $this->receiveStock($supplier, $warehouse, $item, '3', 0.033333);
        $issue = $this->move($supplier, $warehouse, $item, 'issue', '3', '2099-01-12', 'sale');
        $source = (int) $issue['lines'][0]['id'];
        $first = $this->move($supplier, $warehouse, $item, 'receipt', '1', '2099-01-13', source: $source);
        self::assertSame(['132:debit' => '0.03', '504:credit' => '0.03'], $this->entry($supplier, $first));

        $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2100, '2100-01-01', '2100-12-31');
        $this->container->get(StockFifoAccountingService::class)->configure($supplier, '2100-01-01', $this->userId);
        $second = $this->move($supplier, $warehouse, $item, 'receipt', '1', '2100-01-02', source: $source);
        $third = $this->move($supplier, $warehouse, $item, 'receipt', '1', '2100-01-03', source: $source);
        self::assertSame(['132:debit' => '0.04', '504:credit' => '0.04'], $this->entry($supplier, $second));
        self::assertSame(['132:debit' => '0.03', '504:credit' => '0.03'], $this->entry($supplier, $third));
        try {
            $this->move($supplier, $warehouse, $item, 'receipt', '0.001', '2100-01-04', source: $source);
            self::fail('Vratka překročila zbývající množství původního výdeje.');
        } catch (StockException $e) {
            self::assertSame('stock_return_source_missing', $e->errorCode);
        }
        self::assertSame(['qtyT' => 3000, 'valueC' => 10], $this->level($supplier, $warehouse, $item));
    }

    public function testOlderFifoEstimateKeepsItsValueButReducesAvailableQuantityForMethodA(): void
    {
        $supplier = $this->company(false, true);
        $warehouse = $this->warehouse($supplier);
        $item = $this->item($supplier, 'FIFO-OLDER-RETURN');
        $this->receiveStock($supplier, $warehouse, $item, '3', 0.033333, '2098-12-29');
        $issue = $this->move($supplier, $warehouse, $item, 'issue', '3', '2098-12-30');
        $source = (int) $issue['lines'][0]['id'];
        $legacy = $this->move($supplier, $warehouse, $item, 'receipt', '1', '2099-01-02', source: $source);

        $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2100, '2100-01-01', '2100-12-31');
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET stock_method = 'A' WHERE id = ?")->execute([$supplier]);
        $pdo->prepare("INSERT INTO stock_accounting_methods (supplier_id, starts_on, method) VALUES (?, '2100-01-01', 'A')")
            ->execute([$supplier]);
        $receipt = $this->move($supplier, $warehouse, $item, 'receipt', '2', '2100-01-02', source: $source);
        self::assertSame(['132:debit' => '0.07', '504:credit' => '0.07'], $this->entry($supplier, $receipt));
        self::assertSame($legacy['lines'][0]['value_total'], $this->docsRepo->lines($supplier, $legacy['id'])[0]['value_total']);
        self::assertNull($this->docsRepo->find($supplier, $legacy['id'])['journal_entry_id']);
        try {
            $this->move($supplier, $warehouse, $item, 'receipt', '0.001', '2100-01-03', source: $source);
            self::fail('Vratka se znovu započetla přes hranici režimů.');
        } catch (StockException $e) {
            self::assertSame('stock_return_source_missing', $e->errorCode);
        }
    }

    public function testPostingFailureKeepsDraftAndStockUnchanged(): void
    {
        $supplier = $this->company(true);
        $warehouse = $this->warehouse($supplier);
        $item = $this->item($supplier, 'ATOMIC');
        $draft = $this->documents->create($supplier, [
            'doc_type' => 'receipt', 'warehouse_id' => $warehouse, 'doc_date' => '2099-01-11', 'description' => 'Test chyby kontace',
            'lines' => [['stock_item_id' => $item, 'qty' => '1', 'unit_cost' => 100]],
        ], $this->userId);
        $this->db->pdo()->prepare("UPDATE chart_of_accounts SET is_active = 0 WHERE supplier_id = ? AND account_code = '132'")
            ->execute([$supplier]);
        try {
            $this->documents->post($supplier, $draft['id'], $this->userId);
            self::fail('Pohyb bez platné kontace byl zaúčtován.');
        } catch (StockException $e) {
            self::assertSame('account_inactive', $e->errorCode);
        }
        self::assertSame('draft', $this->docsRepo->find($supplier, $draft['id'])['status']);
        self::assertSame(['qtyT' => 0, 'valueC' => 0], $this->level($supplier, $warehouse, $item));
    }

    public function testBasePriceCorrectionCascadesThroughAssemblyAndProductSale(): void
    {
        $supplier = $this->company(true);
        $warehouse = $this->warehouse($supplier);
        $material = $this->item($supplier, 'COMPONENT', 'material');
        $product = $this->item($supplier, 'ASSEMBLY', 'product');
        $receipt = $this->receiveStock($supplier, $warehouse, $material, '4', 100);
        $service = $this->container->get(ProductAssemblyService::class);
        try {
            $assembly = $service->create($supplier, [
                'operation_key' => 'stock-a-assembly-test',
                'stock_item_id' => $product,
                'warehouse_id' => $warehouse,
                'doc_date' => '2099-01-11',
                'quantity' => '2',
                'definition' => ['components' => [['item_id' => $material, 'quantity' => '1']]],
            ], $this->userId);
            $sale = $this->move($supplier, $warehouse, $product, 'issue', '1', '2099-01-12', 'sale');
            $input = $this->docsRepo->find($supplier, $assembly['issue_document_id']);
            $output = $this->docsRepo->find($supplier, $assembly['receipt_document_id']);
            self::assertSame(['112:credit' => '200.00', '501:debit' => '200.00'], $this->entry($supplier, $input));
            self::assertSame(['123:debit' => '200.00', '583:credit' => '200.00'], $this->entry($supplier, $output));
            self::assertSame(['123:credit' => '100.00', '583:debit' => '100.00'], $this->entry($supplier, $sale));

            $this->documents->correctReceiptBase($supplier, $receipt['id'], [$receipt['lines'][0]['id'] => '480.00'], $this->userId);
            self::assertSame('240.00', $service->get($supplier, $assembly['id'])['value_total']);
            self::assertSame('40.00', $this->correction($supplier, $input['id']));
            self::assertSame('40.00', $this->correction($supplier, $output['id']));
            self::assertSame('20.00', $this->correction($supplier, $sale['id']));
            self::assertSame(['qtyT' => 1000, 'valueC' => 12000], $this->level($supplier, $warehouse, $product));
        } finally {
            $this->db->pdo()->prepare('DELETE FROM product_assemblies WHERE supplier_id = ?')->execute([$supplier]);
        }
    }

    public function testOpeningImportIsOnlyStockAndClosedPeriodProtectsItsLedger(): void
    {
        $supplier = $this->company(true);
        $warehouse = $this->warehouse($supplier);
        $item = $this->item($supplier, 'OPENING');
        $draft = $this->documents->create($supplier, [
            'doc_type' => 'receipt', 'warehouse_id' => $warehouse, 'doc_date' => self::START, 'description' => 'Počáteční soupis',
            'lines' => [['stock_item_id' => $item, 'qty' => '2', 'unit_cost' => '10']],
        ], $this->userId);
        $opening = $this->documents->post($supplier, $draft['id'], $this->userId, openingBalance: true);
        self::assertSame('opening', $opening['accounting_purpose']);
        self::assertNull($opening['journal_entry_id']);
        self::assertSame(['qtyT' => 2000, 'valueC' => 2000], $this->level($supplier, $warehouse, $item));

        $this->db->pdo()->prepare("UPDATE accounting_periods SET status = 'closed' WHERE supplier_id = ?")->execute([$supplier]);
        try {
            $this->documents->reverse($supplier, $opening['id'], [], $this->userId);
            self::fail('Skladový pohyb lze stornovat v uzavřeném období.');
        } catch (StockException $e) {
            self::assertSame('stock_recompute_locked_period', $e->errorCode);
        }
        self::assertSame('posted', $this->docsRepo->find($supplier, $opening['id'])['status']);
    }

    public function testPostedItemTypeCannotBeChangedByCatalogUpdateOrImport(): void
    {
        $supplier = $this->company(true);
        $warehouse = $this->warehouse($supplier);
        $item = $this->item($supplier, 'ORIGINAL');
        $other = $this->item($supplier, 'UNUSED');
        $this->receiveStock($supplier, $warehouse, $item, '1', 42);
        $data = ['sku' => 'ORIGINAL', 'name' => 'Nový název', 'item_type' => 'material'];
        self::assertFalse($this->itemsRepo->update($supplier, $item, $data));
        $current = $this->itemsRepo->find($supplier, $item);
        self::assertFalse($this->itemsRepo->updateVersioned($supplier, $item, $current['row_version'], $data));
        self::assertSame('goods', $this->itemsRepo->find($supplier, $item)['item_type']);
        self::assertTrue($this->itemsRepo->update($supplier, $item, array_replace($data, ['item_type' => 'goods'])));
        self::assertTrue($this->itemsRepo->update($supplier, $other, array_replace($data, ['sku' => 'UNUSED'])));
    }

    public function testInvoiceHookBooksStockAndLeavesPriceOnlyCreditWithoutMovement(): void
    {
        $supplier = $this->company(true);
        $warehouse = $this->warehouse($supplier);
        $item = $this->item($supplier, 'INVOICE');
        $this->receiveStock($supplier, $warehouse, $item, '4', 11);
        $client = $this->client($supplier);
        $invoiceId = $this->invoiceDraft($supplier, $client, over: ['issue_date' => '2099-01-11']);
        $this->invoiceItem($invoiceId, $item, $warehouse, '2', 42);
        $creditId = $this->invoiceDraft($supplier, $client, 'credit_note', [
            'parent_invoice_id' => $invoiceId, 'issue_date' => '2099-01-12',
        ]);
        $this->invoiceItem($creditId, null, null, '-1', 7);
        $pdo = $this->db->pdo();
        $posted = $pdo->prepare("UPDATE invoices SET status = 'issued' WHERE supplier_id = ? AND id IN (?, ?)");
        $posted->execute([$supplier, $invoiceId, $creditId]);
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $pdo->beginTransaction();
        $this->issue->issueForInvoice($supplier, ['id' => $invoiceId, 'invoice_type' => 'invoice', 'issue_date' => '2099-01-11'], $this->userId);
        $this->issue->issueForInvoice($supplier, ['id' => $creditId, 'invoice_type' => 'credit_note',
            'parent_invoice_id' => $invoiceId, 'issue_date' => '2099-01-12'], $this->userId);
        $pdo->commit();
        $issue = $this->docsRepo->listByInvoice($supplier, $invoiceId)[0];
        self::assertSame(['132:credit' => '22.00', '504:debit' => '22.00'], $this->entry($supplier, $issue));
        self::assertSame([], $this->docsRepo->listByInvoice($supplier, $creditId));
    }

    private function company(bool $a, bool $fifo = false): int
    {
        $supplier = $this->createSupplier('double_entry');
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET accounting_enabled = 1, stock_method = ?, stock_fifo_accounting_from = ? WHERE id = ?")
            ->execute([$a ? 'A' : 'B', $fifo ? self::START : null, $supplier]);
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2099, self::START, '2099-12-31');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier, self::START);
        if ($a) {
            $pdo->prepare("INSERT INTO stock_accounting_methods(supplier_id, starts_on, method) VALUES (?, ?, 'A')")
                ->execute([$supplier, self::START]);
        }
        return $supplier;
    }

    private function move(
        int $supplier, int $warehouse, int $item, string $type, string $qty, string $date,
        ?string $purpose = null, ?int $target = null, ?int $source = null, string $origin = 'manual',
    ): array {
        $draft = $this->documents->create($supplier, [
            'doc_type' => $type, 'origin' => $origin, 'warehouse_id' => $warehouse, 'warehouse_to_id' => $target,
            'doc_date' => $date, 'description' => 'Test účtování pohybu', 'accounting_purpose' => $purpose,
            'lines' => [['stock_item_id' => $item, 'qty' => $qty, 'unit_cost' => '300']],
        ], $this->userId);
        $sources = $source === null ? [] : [(int) $draft['lines'][0]['id'] => $source];
        return $this->documents->post($supplier, $draft['id'], $this->userId, fifoReturnSources: $sources);
    }

    private function entry(int $supplier, array $document): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT CONCAT(a.account_code, ':', l.side), SUM(l.amount)
            FROM journal_entries e JOIN journal_entry_lines l ON l.supplier_id = e.supplier_id AND l.entry_id = e.id
            JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
            WHERE e.supplier_id = ? AND e.id = ? AND e.source_type = 'stock' AND e.source_id = ?
            GROUP BY a.account_code, l.side ORDER BY a.account_code, l.side");
        $stmt->execute([$supplier, $document['journal_entry_id'], $document['id']]);
        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    private function correction(int $supplier, int $documentId): string
    {
        $stmt = $this->db->pdo()->prepare("SELECT SUM(a.new_amount - a.old_amount) FROM stock_accounting_adjustments a
            JOIN journal_entries e ON e.supplier_id = a.supplier_id AND e.id = a.journal_entry_id
            WHERE a.supplier_id = ? AND a.document_id = ? AND e.source_type = 'stock_adjustment'");
        $stmt->execute([$supplier, $documentId]);
        return $stmt->fetchColumn();
    }
}
