<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Closing\ClosingException;
use MyInvoice\Service\Accounting\Closing\StockAccountingReconciliation;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockWarehouseAnalytics;
use PDO;
use PHPUnit\Framework\Attributes\Group;

#[Group('integration')]
final class StockWarehouseAnalyticsTest extends StockTestCase
{
    private const START = '2099-01-01';

    public function testTransferCorrectionReturnAndReversalFollowOriginalWarehouseAccounts(): void
    {
        [$supplier, $source, $target] = $this->fixture();
        $item = $this->item($supplier, 'ANALYTIC');
        $receipt = $this->receiveStock($supplier, $source, $item, '10', 100);
        $movement = $this->move($supplier, $source, 'transfer', '2099-01-11', [
            ['stock_item_id' => $item, 'qty' => '5'],
        ], $target);
        self::assertSame(['132.811:credit' => '500.00', '132.812:debit' => '500.00'], $this->entry($supplier, $movement));
        $issue = $this->move($supplier, $target, 'issue', '2099-01-12', [
            ['stock_item_id' => $item, 'qty' => '3', 'accounting_purpose' => 'sale'],
        ]);
        $return = $this->move($supplier, $target, 'receipt', '2099-01-13', [
            ['stock_item_id' => $item, 'qty' => '1', 'unit_cost' => 999],
        ], returnLine: (int) $issue['lines'][0]['id']);
        self::assertSame(['132.812:debit' => '100.00', '504:credit' => '100.00'], $this->entry($supplier, $return));

        $this->documents->correctReceiptBase($supplier, $receipt['id'], [$receipt['lines'][0]['id'] => '1200.00'], $this->userId);
        self::assertSame(['132.811:credit' => '100.00', '132.812:debit' => '100.00'], $this->entry($supplier, $movement, true));
        self::assertSame(['132.812:credit' => '60.00', '504:debit' => '60.00'], $this->entry($supplier, $issue, true));
        self::assertSame(['132.812:debit' => '20.00', '504:credit' => '20.00'], $this->entry($supplier, $return, true));
        $reverse = $this->documents->reverse($supplier, $return['id'], [], $this->userId)['reversal'];
        self::assertSame(['132.812:credit' => '120.00', '504:debit' => '120.00'], $this->entry($supplier, $reverse));
        self::assertSame(['qtyT' => 2000, 'valueC' => 24000], $this->level($supplier, $target, $item));
    }

    public function testReportFindsCompensatingErrorsFromTheOpeningBalance(): void
    {
        [$supplier, $source, $target, $period] = $this->fixture();
        $card = $this->item($supplier, 'OPENING-ANALYTIC');
        foreach ([$source, $target] as $warehouse) {
            $draft = $this->documents->create($supplier, [
                'doc_type' => 'receipt', 'doc_date' => self::START, 'warehouse_id' => $warehouse, 'description' => 'Počáteční soupis',
                'lines' => [['stock_item_id' => $card, 'qty' => '1', 'unit_cost' => 100]],
            ], $this->userId);
            self::assertNull($this->documents->post($supplier, $draft['id'], $this->userId, openingBalance: true)['journal_entry_id']);
        }

        $posting = $this->container->get(PostingService::class);
        $posting->postDocument($supplier, 'opening', null, [
            ['account_code' => '132.811', 'side' => 'debit', 'amount' => 110],
            ['account_code' => '132.812', 'side' => 'debit', 'amount' => 90],
            ['account_code' => '701', 'side' => 'credit', 'amount' => 200],
        ], ['entry_date' => self::START]);
        $service = $this->container->get(StockAccountingReconciliation::class);
        $report = $service->report($supplier, $period, '2099-01-10');
        self::assertSame(0.0, (float) $report['rows']['goods']['difference']);
        self::assertSame(['132.811' => -10.0, '132.812' => 10.0], array_column($report['analytics'], 'difference', 'account'));
        self::assertFalse($report['ok']);
        try {
            $service->releaseLines($supplier, $period);
            self::fail('Kompenzující rozdíl nesmí projít uzávěrkou.');
        } catch (ClosingException $e) {
            self::assertSame('stock_reconciliation_failed', $e->errorCode);
        }
        $posting->postDocument($supplier, 'manual', null, [
            ['account_code' => '132.812', 'side' => 'debit', 'amount' => 10],
            ['account_code' => '132.811', 'side' => 'credit', 'amount' => 10],
        ], ['entry_date' => '2099-01-10']);
        self::assertTrue($service->report($supplier, $period, '2099-01-10')['ok']);
        self::assertSame([['account_code' => '132.811', 'side' => 'credit', 'amount' => 100.0],
            ['account_code' => '132.812', 'side' => 'credit', 'amount' => 100.0]],
            array_values(array_filter($service->releaseLines($supplier, $period), static fn (array $line): bool => $line['side'] === 'credit')));
    }

    public function testReconciliationExportIncludesEveryUnmatchedEntryBeyondJsonPreview(): void
    {
        [$supplier, , , $period] = $this->fixture();
        $posting = $this->container->get(PostingService::class);
        for ($i = 1; $i <= 104; $i++) {
            $posting->postDocument($supplier, 'manual', null, [
                ['account_code' => '131', 'side' => 'debit', 'amount' => 1],
                ['account_code' => '321', 'side' => 'credit', 'amount' => 1],
            ], ['entry_date' => '2099-01-03', 'description' => 'Nespárovaná položka ' . $i]);
        }
        $report = $this->container->get(StockAccountingReconciliation::class)->report($supplier, $period, '2099-01-31');
        self::assertTrue($report['has_more']);
        self::assertCount(100, $report['items']);
        $csv = (string) $this->container->get(\MyInvoice\Service\Stock\StockReconciliationExport::class)
            ->csv($supplier, $period, '2099-01-31');
        self::assertSame(104, substr_count($csv, 'Pořízení k prověření'));
        self::assertStringContainsString('104,00', $csv);
        self::assertStringContainsString($report['review_fingerprint'], $csv);
        self::assertStringContainsString('Celkem zásoby, vyžaduje kontrolu', $csv);
    }

    public function testASeparateIssueIsRequiredForTaxSensitivePurposes(): void
    {
        [$supplier, $source] = $this->fixture();
        $item = $this->item($supplier, 'SEPARATE');
        $this->receiveStock($supplier, $source, $item, '6', 100);
        $damage = ['stock_item_id' => $item, 'qty' => '1', 'accounting_purpose' => 'damage'];
        try {
            $this->move($supplier, $source, 'issue', '2099-01-11', [
                $damage, ['stock_item_id' => $item, 'qty' => '2', 'accounting_purpose' => 'sale'],
            ]);
            self::fail('Nelze společně posoudit škodu a prodej.');
        } catch (\MyInvoice\Service\Stock\StockException $e) {
            self::assertSame('stock_tax_separate_issue', $e->errorCode);
        }
        self::assertSame(6000, $this->level($supplier, $source, $item)['qtyT']);
        $doc = $this->move($supplier, $source, 'issue', '2099-01-11', [$damage]);
        self::assertSame('damage', $doc['accounting_purpose']);
    }

    public function testMixedPurposesAndDimensionsRemainOnEachCorrectedLine(): void
    {
        [$supplier, $source] = $this->fixture();
        $item = $this->item($supplier, 'MATERIAL-MIX', 'material');
        $receipt = $this->receiveStock($supplier, $source, $item, '6', 100);
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO dimension_types (supplier_id, code, name) VALUES (?, 'AXIS', 'Členění')")->execute([$supplier]);
        $type = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO dimension_values (supplier_id, type_id, code, name) VALUES (?, ?, 'A', 'Alfa')")
            ->execute([$supplier, $type]);
        $a = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO dimension_values (supplier_id, type_id, code, name) VALUES (?, ?, 'B', 'Beta')")
            ->execute([$supplier, $type]);
        $b = (int) $pdo->lastInsertId();

        $issue = $this->move($supplier, $source, 'issue', '2099-01-11', [
            ['stock_item_id' => $item, 'qty' => '1', 'accounting_purpose' => 'sale', 'accounting_dimensions' => [$type => $a]],
            ['stock_item_id' => $item, 'qty' => '2', 'accounting_purpose' => 'consumption', 'accounting_dimensions' => [$type => $b]],
        ]);
        self::assertSame(['112:credit' => '300.00', '501:debit' => '200.00', '542:debit' => '100.00'], $this->entry($supplier, $issue));
        self::assertSame(['sale', 'consumption'], array_column($issue['lines'], 'accounting_purpose'));
        $impact = $this->documents->previewBookLandedCosts($supplier, $receipt['id'], $this->postedFreight($supplier), $this->userId, 0);
        $issueRows = array_filter($impact['rows'], static fn (array $row): bool => $row['document_id'] === $issue['id'] && $row['side'] === 'debit');
        $impactDims = array_column($issueRows, 'dimensions', 'account_code');
        self::assertSame($a, $impactDims[542][0]['value_id']);
        self::assertSame($b, $impactDims[501][0]['value_id']);
        $this->documents->correctReceiptBase($supplier, $receipt['id'], [$receipt['lines'][0]['id'] => '660.00'], $this->userId);
        $dim = $pdo->prepare("SELECT a.account_code, d.dimension_value_id FROM stock_accounting_adjustments j
            JOIN journal_entry_lines l ON l.supplier_id = j.supplier_id AND l.entry_id = j.journal_entry_id
            JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
            JOIN journal_entry_line_dimensions d ON d.supplier_id = l.supplier_id AND d.line_id = l.id
            WHERE j.supplier_id = ? AND j.document_id = ? AND l.side = 'debit' ORDER BY a.account_code DESC");
        $dim->execute([$supplier, $issue['id']]);
        self::assertSame([542 => $a, 501 => $b], $dim->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    public function testBOpeningCanBeCarriedToAAndTheEarlierMovementIsProtected(): void
    {
        [$supplier, $source, $target, $period] = $this->fixture();
        $card = $this->item($supplier, 'BOUNDARY');
        $bReceipt = $this->receiveStock($supplier, $source, $card, '10', 100, '2098-12-30');
        self::assertNull($bReceipt['journal_entry_id']);
        $this->container->get(PostingService::class)->postDocument($supplier, 'opening', null, [
            ['account_code' => '132.811', 'side' => 'debit', 'amount' => 1000],
            ['account_code' => '701', 'side' => 'credit', 'amount' => 1000],
        ], ['entry_date' => self::START]);
        $transfer = $this->move($supplier, $source, 'transfer', self::START, [
            ['stock_item_id' => $card, 'qty' => '3'],
        ], $target);
        self::assertSame(['132.811:credit' => '300.00', '132.812:debit' => '300.00'], $this->entry($supplier, $transfer));
        $check = $this->container->get(StockAccountingReconciliation::class)->report($supplier, $period, self::START);
        self::assertTrue($check['ok']);
        try {
            $this->receiveStock($supplier, $source, $card, '5', 25, '2098-12-31');
            self::fail('Pohyb B nesmí změnit počátek převzatý ve způsobu A.');
        } catch (StockException $e) {
            self::assertSame('stock_analytics_opening_locked', $e->errorCode);
        }
        try {
            $this->container->get(StockWarehouseAnalytics::class)->configure($supplier, self::START, [
                ['warehouse_id' => $source, 'item_type' => 'goods', 'account_code' => '132.812'],
            ], $this->userId);
            self::fail('Použitou analytiku nelze přepsat zpětně.');
        } catch (StockException $e) {
            self::assertSame('stock_analytics_used', $e->errorCode);
        }
    }

    public function testFirstCorrectionOfAZeroIssueCapturesInitiallyAppliedDimensions(): void
    {
        [$supplier, $warehouse] = $this->fixture();
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE supplier SET dimensions_enabled = 1 WHERE id = ?')->execute([$supplier]);
        $card = $this->item($supplier, 'ANALYTIC-ZERO');
        $receipt = $this->receiveStock($supplier, $warehouse, $card, '100', 0.0001);
        $issue = $this->move($supplier, $warehouse, 'issue', '2099-01-11', [
            ['stock_item_id' => $card, 'qty' => '1', 'accounting_purpose' => 'sale'],
        ]);
        self::assertNull($issue['journal_entry_id']);
        $pdo->prepare("INSERT INTO dimension_types (supplier_id, code, name) VALUES (?, 'DEFAULTAXIS', 'Členění opravy')")
            ->execute([$supplier]);
        $type = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO dimension_values (supplier_id, type_id, code, name) VALUES (?, ?, 'A', 'Alfa')")
            ->execute([$supplier, $type]);
        $value = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO dimension_account_rules (supplier_id, dimension_type_id, account_mask, enforcement, default_value_id)
            VALUES (?, ?, '504', 'error', ?)")->execute([$supplier, $type, $value]);
        $this->documents->correctReceiptBase($supplier, $receipt['id'], [$receipt['lines'][0]['id'] => '100.00'], $this->userId);
        $this->documents->correctReceiptBase($supplier, $receipt['id'], [$receipt['lines'][0]['id'] => '120.00'], $this->userId);
        $stmt = $pdo->prepare("SELECT d.dimension_value_id FROM stock_accounting_adjustments a
            JOIN journal_entry_lines l ON l.supplier_id = a.supplier_id AND l.entry_id = a.journal_entry_id AND l.side = 'debit'
            JOIN journal_entry_line_dimensions d ON d.supplier_id = l.supplier_id AND d.line_id = l.id
            WHERE a.supplier_id = ? AND a.document_id = ? ORDER BY a.revision");
        $stmt->execute([$supplier, $issue['id']]);
        self::assertSame([$value, $value], $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testReturningToDefaultAccountsStillChecksHistoricAnalytics(): void
    {
        [$supplier, $source, $target, $period] = $this->fixture();
        $date = '2099-01-02';
        $this->container->get(StockWarehouseAnalytics::class)->configure($supplier, $date, [
            ['warehouse_id' => $source, 'item_type' => 'goods', 'account_code' => null],
            ['warehouse_id' => $target, 'item_type' => 'goods', 'account_code' => null],
        ], $this->userId);
        $this->container->get(PostingService::class)->postDocument($supplier, 'manual', null, [
            ['account_code' => '132.811', 'side' => 'debit', 'amount' => 100],
            ['account_code' => '132.812', 'side' => 'credit', 'amount' => 100],
        ], ['entry_date' => $date]);
        $report = $this->container->get(StockAccountingReconciliation::class)->report($supplier, $period, $date);
        self::assertTrue($report['analytics_enabled']);
        self::assertSame(0.0, (float) $report['rows']['goods']['difference']);
        self::assertSame(['132.811' => -100.0, '132.812' => 100.0], array_column($report['analytics'], 'difference', 'account'));
        self::assertFalse($report['ok']);
    }

    public function testCurrentStockShowsAnalyticErrorsEvenWhenTheBookAndJournalAgree(): void
    {
        [$supplier, $source, $target, $period] = $this->fixture();
        $card = $this->item($supplier, 'ANALYTIC-CURRENT');
        $this->receiveStock($supplier, $source, $card, '1', 100);
        $this->receiveStock($supplier, $target, $card, '1', 100);
        $this->settleAcquisition($supplier, 200);
        $service = $this->container->get(StockAccountingReconciliation::class);
        self::assertTrue($service->report($supplier, $period, '2099-01-11')['ok']);
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE stock_levels SET value_total = value_total + IF(warehouse_id = ?, 0.01, -0.01)
            WHERE supplier_id = ? AND stock_item_id = ?')->execute([$source, $supplier, $card]);
        $report = $service->report($supplier, $period, '2099-01-11');
        self::assertFalse($report['ok']);
        self::assertSame(['132.811' => 0.0, '132.812' => 0.0], array_column($report['analytics'], 'difference', 'account'));
        self::assertSame(['132.811' => 0.01, '132.812' => -0.01], array_column($report['analytics'], 'current_difference', 'account'));
        $historical = $service->report($supplier, $period, self::START);
        self::assertTrue($historical['ok']);
        self::assertSame(['132.811' => null, '132.812' => null], array_column($historical['analytics'], 'current_difference', 'account'));
    }

    public function testFifoLayersRemainTraceableFromBThroughAAndBackToB(): void
    {
        [$supplier, $warehouse, , $period] = $this->fixture();
        $pdo = $this->db->pdo();
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2100, '2100-01-01', '2100-12-31');
        $pdo->prepare("INSERT INTO stock_accounting_methods (supplier_id, starts_on, method) VALUES (?, '2100-01-01', 'B')")
            ->execute([$supplier]);
        $pdo->prepare('UPDATE supplier SET stock_fifo_accounting_from = ? WHERE id = ?')->execute([self::START, $supplier]);
        $item = $this->item($supplier, 'FIFO-MULTI-TRANSITION');
        $first = $this->receiveStock($supplier, $warehouse, $item, '2', 100, '2098-12-31');
        self::assertNull($first['journal_entry_id']);
        $this->container->get(PostingService::class)->postDocument($supplier, 'opening', null, [
            ['account_code' => '132.811', 'side' => 'debit', 'amount' => 200],
            ['account_code' => '701', 'side' => 'credit', 'amount' => 200],
        ], ['entry_date' => self::START]);
        $second = $this->receiveStock($supplier, $warehouse, $item, '2', 200, '2099-01-10');
        $this->settleAcquisition($supplier, 400);
        $issueA = $this->move($supplier, $warehouse, 'issue', '2099-01-11', [
            ['stock_item_id' => $item, 'qty' => '3', 'accounting_purpose' => 'sale'],
        ]);
        self::assertSame(['132.811:credit' => '400.00', '504:debit' => '400.00'], $this->entry($supplier, $issueA));
        $check = $this->container->get(StockAccountingReconciliation::class)->report($supplier, $period, '2099-12-31');
        self::assertTrue($check['ok']);
        self::assertSame(200.0, array_column($check['analytics'], 'book', 'account')['132.811']);

        $third = $this->receiveStock($supplier, $warehouse, $item, '2', 300, '2100-01-10');
        $issueB = $this->move($supplier, $warehouse, 'issue', '2100-01-11', [['stock_item_id' => $item, 'qty' => '2']]);
        self::assertNull($third['journal_entry_id']);
        self::assertNull($issueB['journal_entry_id']);
        self::assertSame('500.00', $issueB['lines'][0]['value_total']);

        $allocations = $pdo->prepare('SELECT basis, source_line_id, quantity_t, value_c FROM stock_fifo_book_allocations
            WHERE supplier_id = ? AND stock_document_line_id = ? ORDER BY allocation_no');
        $allocations->execute([$supplier, $issueA['lines'][0]['id']]);
        self::assertSame([
            ['basis' => 'opening', 'source_line_id' => null, 'quantity_t' => 2000, 'value_c' => 20000],
            ['basis' => 'receipt', 'source_line_id' => $second['lines'][0]['id'], 'quantity_t' => 1000, 'value_c' => 20000],
        ], $allocations->fetchAll(PDO::FETCH_ASSOC));
        $allocations->execute([$supplier, $issueB['lines'][0]['id']]);
        self::assertSame([
            ['basis' => 'receipt', 'source_line_id' => $second['lines'][0]['id'], 'quantity_t' => 1000, 'value_c' => 20000],
            ['basis' => 'receipt', 'source_line_id' => $third['lines'][0]['id'], 'quantity_t' => 1000, 'value_c' => 30000],
        ], $allocations->fetchAll(PDO::FETCH_ASSOC));
        self::assertSame(['qtyT' => 1000, 'valueC' => 30000], $this->level($supplier, $warehouse, $item));
    }

    private function settleAcquisition(int $supplier, int $amount): void
    {
        $this->container->get(PostingService::class)->postDocument($supplier, 'manual', null, [
            ['account_code' => '131', 'side' => 'debit', 'amount' => $amount],
            ['account_code' => '321', 'side' => 'credit', 'amount' => $amount],
        ], ['entry_date' => '2099-01-10']);
    }

    private function fixture(): array
    {
        $supplier = $this->createSupplier('double_entry');
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET accounting_enabled = 1, stock_method = 'A', stock_a_analytics = 1 WHERE id = ?")
            ->execute([$supplier]);
        $pdo->prepare("INSERT INTO stock_accounting_methods (supplier_id, starts_on, method) VALUES (?, ?, 'A')")
            ->execute([$supplier, self::START]);
        $periods = $this->container->get(AccountingPeriodRepository::class);
        $periods->create($supplier, 2099, self::START, '2099-12-31');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier, self::START);
        $accounts = $this->container->get(ChartOfAccountsRepository::class);
        $parent = $accounts->findByCode($supplier, '132', self::START)['id'];
        foreach (['132.811', '132.812'] as $code) {
            $accounts->insert($supplier, ['account_code' => $code, 'name' => 'Syntetický sklad ' . $code,
                'account_type' => 'asset', 'normal_side' => 'debit', 'parent_id' => $parent, 'is_synthetic' => false], self::START);
        }
        $source = $this->warehouse($supplier);
        $target = $this->warehouse($supplier, 'DRUHY', false);
        $analytics = $this->container->get(StockWarehouseAnalytics::class);
        $analytics->configure($supplier, self::START, [
            ['warehouse_id' => $source, 'item_type' => 'goods', 'account_code' => '132.811'],
            ['warehouse_id' => $target, 'item_type' => 'goods', 'account_code' => '132.812'],
        ], $this->userId);
        return [$supplier, $source, $target, $periods->findForDate($supplier, self::START)];
    }

    private function entry(int $supplier, array $doc, bool $adjustment = false): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT CONCAT(a.account_code, ':', l.side), SUM(l.signed_amount)
            FROM journal_entry_lines l JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
            WHERE l.supplier_id = ? AND l.entry_id " . ($adjustment
                ? 'IN (SELECT journal_entry_id FROM stock_accounting_adjustments WHERE supplier_id = ? AND document_id = ?)'
                : '= ?') . ' GROUP BY a.account_code, l.side ORDER BY a.account_code, l.side');
        $stmt->execute($adjustment ? [$supplier, $supplier, $doc['id']] : [$supplier, $doc['journal_entry_id']]);
        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    private function move(int $supplier, int $warehouse, string $type, string $date, array $lines,
                          ?int $target = null, ?int $returnLine = null): array
    {
        $doc = $this->documents->create($supplier, [
            'doc_type' => $type, 'warehouse_id' => $warehouse, 'warehouse_to_id' => $target, 'doc_date' => $date,
            'description' => 'Účtovaný pohyb syntetického skladu', 'lines' => $lines,
        ], $this->userId);
        return $this->documents->post($supplier, $doc['id'], $this->userId,
            fifoReturnSources: $returnLine === null ? [] : [(int) $doc['lines'][0]['id'] => $returnLine]);
    }
}
