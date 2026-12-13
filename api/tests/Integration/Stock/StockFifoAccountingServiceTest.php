<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\StockValuationSnapshotRepository;
use MyInvoice\Service\Accounting\Archive\ArchiveRestoreService;
use MyInvoice\Service\Accounting\Archive\ArchiveService;
use MyInvoice\Service\Accounting\Closing\StockClosingValuation;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockFifoAccountingService;
use MyInvoice\Service\Stock\StockSalesReportService;
use PHPUnit\Framework\Attributes\Group;

#[Group('integration')]
final class StockFifoAccountingServiceTest extends StockTestCase
{
    private const START = '2099-01-01';

    public function testOfficialActivationRevaluesOpenPeriodAndFeedsClosingAndMargin(): void
    {
        $company = $this->createSupplier('double_entry');
        $this->period($company);
        $warehouse = $this->warehouse($company);
        $item = $this->item($company, 'BOOK-FIFO');
        $first = $this->receiveStock($company, $warehouse, $item, '10', 100, '2099-01-10');
        $this->receiveStock($company, $warehouse, $item, '10', 140, '2099-01-11');
        $client = $this->client($company);
        $invoice = $this->invoiceDraft($company, $client, over: ['issue_date' => '2099-01-12']);
        $invoiceItem = $this->invoiceItem($invoice, $item, $warehouse, '12', 200);
        $this->db->pdo()->prepare("UPDATE invoices SET status = 'issued' WHERE id = ?")->execute([$invoice]);
        $issue = $this->move($company, $warehouse, $item, 'issue', '12', '2099-01-12', invoice: $invoice, invoiceItem: $invoiceItem);
        self::assertSame('1440.00', $issue['lines'][0]['value_total']);
        self::assertTrue($this->accounting()->preview($company, self::START)['can_activate']);
        $preview = $this->accounting()->preview($company, self::START);
        self::assertSame('960.00', $preview['valuation_before_czk']);
        self::assertSame('1120.00', $preview['valuation_after_czk']);
        self::assertSame('160.00', $preview['valuation_difference_czk']);
        self::assertSame(1, $preview['affected_lines']);
        self::assertFalse($this->accounting()->preview($company, '2099-01-02')['can_activate']);
        $setting = $this->accounting()->configure($company, self::START, $this->userId);
        self::assertSame(self::START, $setting['stock_fifo_accounting_from']);
        self::assertSame('1280.00', $this->cost($company, $issue));
        self::assertSame(['qtyT' => 8000, 'valueC' => 112000], $this->level($company, $warehouse, $item));
        $closing = $this->container->get(StockClosingValuation::class)->totals($company, self::START, '2099-01-12');
        self::assertSame(1120.0, $closing['closing']['goods']);
        self::assertSame(8.0, $closing['closing_qty']['goods']);
        $report = $this->container->get(StockSalesReportService::class)->report($company, ['invoice_id' => $invoice, 'include_fifo' => true], canReadMargin: true);
        self::assertTrue($report['fifo_available']);
        self::assertSame('1120.00', $report['fifo_summary']['gross_profit_czk']);
        self::assertSame((int) $first['lines'][0]['id'], $report['items'][0]['fifo']['allocations'][0]['stock_document_line_id']);
        $this->accounting()->configure($company, self::START, $this->userId);
        self::assertSame('1280.00', $this->cost($company, $issue));

        $other = $this->createSupplier('double_entry');
        $otherWarehouse = $this->warehouse($other);
        $otherItem = $this->item($other, 'BOOK-FIFO');
        $this->receiveStock($other, $otherWarehouse, $otherItem, '10', 100, '2099-01-10');
        $this->receiveStock($other, $otherWarehouse, $otherItem, '10', 140, '2099-01-11');
        $otherIssue = $this->move($other, $otherWarehouse, $otherItem, 'issue', '12', '2099-01-12');
        self::assertSame('1440.00', $this->cost($other, $otherIssue));
    }

    public function testBackdatedReceiptRepricesTransfersAndLaterReturnsAndRollsBackShortages(): void
    {
        $company = $this->createSupplier('double_entry');
        $this->period($company);
        $this->accounting()->configure($company, self::START, $this->userId);
        $origin = $this->warehouse($company);
        $destination = $this->warehouse($company, 'DALSI', false);
        $item = $this->item($company, 'FIFO-REPLAY');
        $this->receiveStock($company, $origin, $item, '10', 100, '2099-01-10');
        $this->receiveStock($company, $origin, $item, '10', 140, '2099-01-11');
        $transfer = $this->move($company, $origin, $item, 'transfer', '12', '2099-01-13', target: $destination);
        $issue = $this->move($company, $destination, $item, 'issue', '2', '2099-01-14');
        $return = $this->move($company, $destination, $item, 'receipt', '1', '2099-01-15', sourceIssueLine: (int) $issue['lines'][0]['id']);
        self::assertSame('1280.00', $this->cost($company, $transfer));
        self::assertSame('200.00', $this->cost($company, $issue));
        self::assertSame('100.00', $this->cost($company, $return));
        $this->receiveStock($company, $origin, $item, '2', 50, '2099-01-09');
        self::assertSame('1100.00', $this->cost($company, $transfer));
        self::assertSame('100.00', $this->cost($company, $issue));
        self::assertSame('50.00', $this->cost($company, $return));
        self::assertSame(['qtyT' => 11000, 'valueC' => 105000], $this->level($company, $destination, $item));
        $draft = $this->documents->create($company, ['doc_type' => 'issue', 'origin' => 'manual', 'warehouse_id' => $origin,
            'doc_date' => '2099-01-07', 'description' => 'Syntetický předčasný výdej', 'lines' => [['stock_item_id' => $item, 'qty' => '1']]], $this->userId);
        try {
            $this->documents->post($company, (int) $draft['id'], $this->userId);
            self::fail('Pohyb by způsobil záporný historický stav.');
        } catch (StockException $error) {
            self::assertSame('fifo_layer_shortage', $error->errorCode);
        }
        self::assertSame('draft', $this->docsRepo->find($company, (int) $draft['id'])['status']);
        self::assertSame('1100.00', $this->cost($company, $transfer));
    }

    public function testOpeningAtFiscalBoundaryPreservesPriorBookValueAndReversalPairs(): void
    {
        $company = $this->createSupplier('double_entry');
        $this->period($company);
        $warehouse = $this->warehouse($company);
        $item = $this->item($company, 'FIFO-SWITCH');
        $this->receiveStock($company, $warehouse, $item, '10', 100, '2098-12-20');
        $this->receiveStock($company, $warehouse, $item, '10', 140, '2098-12-21');
        $prior = $this->move($company, $warehouse, $item, 'issue', '8', '2098-12-22');
        self::assertSame('1440.00', $this->accounting()->preview($company, self::START)['opening_value_czk']);
        $this->accounting()->configure($company, self::START, $this->userId);
        $pastOpening = $this->container->get(StockClosingValuation::class)->totals($company, '2098-01-01', '2098-12-31');
        self::assertSame(1440.0, $pastOpening['closing']['goods']);
        $this->receiveStock($company, $warehouse, $item, '3', 300, '2099-01-10');
        $issue = $this->move($company, $warehouse, $item, 'issue', '1', '2099-01-11');
        self::assertSame('120.00', $this->cost($company, $issue));
        $snapshots = $this->container->get(StockValuationSnapshotRepository::class);
        $versions = $snapshots->versions($company, [$warehouse]);
        $snapshots->save($company, $warehouse, $item, '2099-01-11', 14000, 222000, $versions[$warehouse]);
        $this->documents->reverse($company, (int) $issue['id'], [], $this->userId);
        self::assertNull($snapshots->latest($company, $warehouse, $item, '2099-01-11'));
        self::assertSame(['qtyT' => 15000, 'valueC' => 234000], $this->level($company, $warehouse, $item));
        self::assertSame('960.00', $this->cost($company, $prior));
    }

    public function testPostedLandedCostChangesLaterFifoAndPreservesLegacyExtraCost(): void
    {
        $company = $this->createSupplier('double_entry');
        $this->period($company);
        $this->accounting()->configure($company, self::START, $this->userId);
        $warehouse = $this->warehouse($company);
        $item = $this->item($company, 'FIFO-FREIGHT');
        $draft = $this->documents->create($company, [
            'doc_type' => 'receipt', 'origin' => 'manual', 'warehouse_id' => $warehouse, 'doc_date' => '2099-01-10',
            'description' => 'Příjemka s původním vedlejším nákladem',
            'lines' => [['stock_item_id' => $item, 'qty' => '10', 'unit_cost' => '100', 'extra_cost' => '30']],
        ], $this->userId);
        $receipt = $this->documents->post($company, (int) $draft['id'], $this->userId);
        $issue = $this->move($company, $warehouse, $item, 'issue', '5', '2099-01-11');
        self::assertSame('515.00', $this->cost($company, $issue));
        self::assertTrue($this->documents->canUpdateBookLandedCosts($company, $receipt));
        $saved = $this->documents->updateBookLandedCosts($company, (int) $receipt['id'], [
            ['amount' => 80, 'description' => 'Dodatečná doprava', 'allocation' => 'by_qty'],
        ], $this->userId, (int) $receipt['landed_costs_revision']);
        self::assertSame((int) $receipt['landed_costs_revision'] + 1, (int) $saved['landed_costs_revision']);
        self::assertSame('555.00', $this->cost($company, $issue));
        try {
            $this->documents->updateBookLandedCosts($company, (int) $receipt['id'], [], $this->userId, (int) $receipt['landed_costs_revision']);
            self::fail('Souběžná úprava musí použít aktuální verzi.');
        } catch (StockException $error) {
            self::assertSame('stock_document_changed', $error->errorCode);
        }
        $this->documents->updateBookLandedCosts($company, (int) $receipt['id'], [], $this->userId, (int) $saved['landed_costs_revision']);
        self::assertSame('515.00', $this->cost($company, $issue));
        self::assertSame(['qtyT' => 5000, 'valueC' => 51500], $this->level($company, $warehouse, $item));
    }

    public function testOfficialAllocationsAndCostMethodSurviveArchiveRestore(): void
    {
        $company = $this->createSupplier('double_entry');
        $this->db->pdo()->prepare('UPDATE supplier SET default_currency_id = ? WHERE id = ?')
            ->execute([$this->currencyIdFor($company), $company]);
        $this->period($company);
        $this->accounting()->configure($company, self::START, $this->userId);
        $warehouse = $this->warehouse($company);
        $item = $this->item($company, 'FIFO-ARCHIVE');
        $receipt = $this->receiveStock($company, $warehouse, $item, '10', 100, '2099-01-10');
        $this->receiveStock($company, $warehouse, $item, '10', 140, '2099-01-11');
        $this->move($company, $warehouse, $item, 'issue', '12', '2099-01-12');
        $archive = $this->container->get(ArchiveService::class);
        $file = $archive->filePath($company, $archive->export($company, $this->userId));
        $restored = null;
        try {
            $report = $this->container->get(ArchiveRestoreService::class)->restore($file);
            $restored = (int) $report['new_supplier_id'];
            $this->supplierIds[] = $restored;
            $pdo = $this->db->pdo();
            $stmt = $pdo->prepare('SELECT stock_fifo_accounting_from FROM supplier WHERE id = ?');
            $stmt->execute([$restored]);
            self::assertSame(self::START, $stmt->fetchColumn());
            $stmt = $pdo->prepare('SELECT a.value_c, a.source_line_id FROM stock_fifo_book_allocations a
                JOIN stock_document_lines source ON source.supplier_id = a.supplier_id AND source.id = a.source_line_id
                WHERE a.supplier_id = ? ORDER BY a.allocation_no');
            $stmt->execute([$restored]);
            $allocations = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            self::assertSame([100000, 28000], array_map('intval', array_column($allocations, 'value_c')));
            self::assertNotSame((int) $receipt['lines'][0]['id'], (int) $allocations[0]['source_line_id']);
            self::assertSame(1120.0, $this->container->get(StockClosingValuation::class)
                ->totals($restored, self::START, '2099-01-12')['closing']['goods']);
        } finally {
            $resetCurrency = $this->db->pdo()->prepare('UPDATE supplier SET default_currency_id = ? WHERE id IN (?, ?)');
            $resetCurrency->execute([$this->currencyId, $company, $restored]);
            @unlink($file);
        }
    }

    public function testLandedCostChangeRollsBackWhenLaterIssueIsInClosedPeriod(): void
    {
        $company = $this->createSupplier('double_entry');
        $this->period($company);
        $periods = $this->container->get(AccountingPeriodRepository::class);
        $nextPeriod = $periods->create($company, 2100, '2100-01-01', '2100-12-31');
        $this->accounting()->configure($company, self::START, $this->userId);
        $warehouse = $this->warehouse($company);
        $item = $this->item($company, 'FIFO-CLOSED');
        $receipt = $this->receiveStock($company, $warehouse, $item, '10', 100, '2099-12-31');
        $issue = $this->move($company, $warehouse, $item, 'issue', '5', '2100-01-02');
        $periods->setStatus($nextPeriod, $company, 'closed');
        try {
            $this->documents->updateBookLandedCosts($company, (int) $receipt['id'], [['amount' => 80]], $this->userId, 0);
            self::fail('Pohyb v uzavřeném období nelze přecenit.');
        } catch (StockException $error) {
            self::assertSame('stock_recompute_locked_period', $error->errorCode);
        }
        self::assertSame('1000.00', $this->cost($company, $receipt));
        self::assertSame('500.00', $this->cost($company, $issue));
        self::assertSame(['qtyT' => 5000, 'valueC' => 50000], $this->level($company, $warehouse, $item));
    }

    private function accounting(): StockFifoAccountingService
    {
        return $this->container->get(StockFifoAccountingService::class);
    }

    private function period(int $company): void
    {
        $this->container->get(AccountingPeriodRepository::class)->create($company, 2099, self::START, '2099-12-31');
    }

    private function cost(int $company, array $document): string
    {
        return $this->docsRepo->lines($company, (int) $document['id'])[0]['value_total'];
    }

    private function move(int $company, int $warehouse, int $item, string $type, string $qty, string $date,
                          ?int $target = null, ?int $invoice = null, ?int $invoiceItem = null, ?int $sourceIssueLine = null): array
    {
        $draft = $this->documents->create($company, [
            'doc_type' => $type, 'origin' => 'manual', 'warehouse_id' => $warehouse, 'warehouse_to_id' => $target,
            'doc_date' => $date, 'description' => 'Test účetního FIFO', 'invoice_id' => $invoice,
            'lines' => [['stock_item_id' => $item, 'qty' => $qty, 'unit_cost' => '300', 'invoice_item_id' => $invoiceItem]],
        ], $this->userId);
        $sources = $sourceIssueLine === null ? [] : [(int) $draft['lines'][0]['id'] => $sourceIssueLine];
        return $this->documents->post($company, (int) $draft['id'], $this->userId, fifoReturnSources: $sources);
    }
}
