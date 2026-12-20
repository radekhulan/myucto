<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Closing\ClosingService;
use MyInvoice\Service\Accounting\Closing\ClosingSourceId;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockFifoAccountingService;
use MyInvoice\Service\Stock\StockReportService;
use MyInvoice\Service\Stock\StockReportXlsxExporter;
use MyInvoice\Service\Stock\StockValuationJobService;
use MyInvoice\Service\Stock\StockValueTrendService;
use PDO;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\Group;

/**
 * Epic SKLAD, plán §8.2 scénář 13 (uzávěrkový krok B — 112/501 + 132/504,
 * product karty jen warning) a scénář 14 (tax_evidence firma — žádný
 * deníkový zápis, doc-lock booked_at).
 */
#[Group('integration')]
final class StockClosingTest extends StockTestCase
{
    private const YEAR = 2098;

    public function testMixedReceiptPreservesAccountingPairs(): void
    {
        [, , , , $sid, $wh] = $this->setUpDoubleEntryPeriod();
        $this->method($sid, self::YEAR, 'A');
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO accounting_entry_form_history (supplier_id, valid_from, entry_form) VALUES (?, ?, 'single')")
            ->execute([$sid, self::YEAR . '-01-01']);
        $receipt = $this->documents->create($sid, [
            'warehouse_id' => $wh, 'doc_type' => 'receipt', 'description' => 'Smíšený příjem', 'doc_date' => self::YEAR . '-02-01',
            'lines' => [
                ['stock_item_id' => $this->item($sid, 'SM1', 'material'), 'qty' => '2', 'unit_cost' => '100'],
                ['stock_item_id' => $this->item($sid, 'SM2', 'goods'), 'qty' => '1', 'unit_cost' => '200'],
            ],
        ], $this->userId);
        $posted = $this->documents->post($sid, $receipt['id'], $this->userId);
        $stmt = $pdo->prepare("SELECT GROUP_CONCAT(a.account_code ORDER BY l.side SEPARATOR '/') AS pair_codes
            FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = l.supplier_id
            WHERE l.supplier_id = ? AND l.entry_id = ? AND l.pair_no IS NOT NULL GROUP BY l.pair_no ORDER BY pair_codes");
        $stmt->execute([$sid, $posted['journal_entry_id']]);
        self::assertSame(['112/111', '132/131'], $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testPerpetualReceiptsRequireClearingAndCannotBeReversedInJournal(): void
    {
        [$closing, $periods, $journal, $periodId, $sid, $wh] = $this->setUpDoubleEntryPeriod();
        $this->method($sid, self::YEAR, 'A');
        $item = $this->item($sid, 'A-GOODS');
        $receipt = $this->receiveStock($sid, $wh, $item, '10', 1100, self::YEAR . '-04-01');
        $posting = $this->container->get(\MyInvoice\Service\Accounting\PostingService::class);
        try {
            $posting->reverseManual($sid, (int) $receipt['journal_entry_id'], $this->meta());
            self::fail('Skladový zápis byl stornován mimo sklad.');
        } catch (\MyInvoice\Service\Accounting\PostingException $e) {
            self::assertSame('stock_posting_managed', $e->errorCode);
        }
        $issue = $this->documents->create($sid, [
            'warehouse_id' => $wh, 'doc_type' => 'issue', 'accounting_purpose' => 'sale',
            'description' => 'Výdej', 'doc_date' => self::YEAR . '-04-03',
            'lines' => [['stock_item_id' => $item, 'qty' => '6']],
        ], $this->userId);
        $issue = $this->documents->post($sid, $issue['id'], $this->userId);
        self::assertEquals(6600, $this->linesByAccountCode($sid, $issue['journal_entry_id'])['504']['debit']);
        $period = $periods->findById($sid, $periodId);
        $control = $this->container->get(\MyInvoice\Service\Accounting\Closing\StockAccountingReconciliation::class);
        $report = $control->report($sid, $period, self::YEAR . '-04-03');
        self::assertFalse($report['ok']);
        self::assertEquals(-11000, $report['pending']['131']);
        self::assertEquals(4400, $report['rows']['goods']['book']);
        self::assertEquals(4400, $report['rows']['goods']['stock']);
        self::assertSame($receipt['id'], $report['items'][0]['document_id']);
        try {
            $control->checked($sid, $period);
            self::fail('Nevyrovnané pořízení nebylo zachyceno.');
        } catch (\MyInvoice\Service\Accounting\Closing\ClosingException $e) {
            self::assertSame('stock_reconciliation_failed', $e->errorCode);
        }
        $posting->postDocument($sid, 'manual', null, [
            ['account_code' => '131', 'side' => 'debit', 'amount' => 11000],
            ['account_code' => '389', 'side' => 'credit', 'amount' => 11000],
        ], ['entry_date' => self::YEAR . '-12-31', 'description' => 'Nevyfakturovaná dodávka', 'posted' => true] + $this->meta());
        self::assertTrue($control->checked($sid, $period)['ok']);
        self::assertFalse($closing->stockValuationProjection($sid, $periodId)['applicable']);
        $closing->start($sid, $periodId, $this->rv($periods, $sid, $periodId), $this->meta());
        try {
            $closing->runStockValuation($sid, $periodId, $this->rv($periods, $sid, $periodId), $this->meta());
            self::fail('Položky bez vazby musí projít kontrolou.');
        } catch (\MyInvoice\Service\Accounting\Closing\ClosingException $e) {
            self::assertSame('stock_review_required', $e->errorCode);
        }
        $result = $closing->runStockValuation($sid, $periodId, $this->rv($periods, $sid, $periodId), $this->meta(), 'Dohad k nevyfakturované dodávce');
        self::assertSame('A', $result['method']);
        self::assertSame([], $result['entry_ids']);
        self::assertNull($journal->findBySource($sid, 'closing', ClosingSourceId::stockClosing($periodId)));
    }

    public function testOpeningImportedInAPreservesStockWithoutInventingAnAcquisition(): void
    {
        [, $periods, , $periodId, $sid, $wh] = $this->setUpDoubleEntryPeriod();
        $this->method($sid, self::YEAR, 'A');
        $item = $this->item($sid, 'OPENING');
        $draft = $this->documents->create($sid, [
            'warehouse_id' => $wh, 'doc_type' => 'receipt', 'description' => 'Převod',
            'doc_date' => self::YEAR . '-01-01', 'lines' => [['stock_item_id' => $item, 'qty' => '2', 'unit_cost' => '99.75']],
        ], $this->userId);
        $doc = $this->documents->post($sid, $draft['id'], $this->userId, openingBalance: true);
        self::assertSame('opening', $doc['accounting_purpose']);
        self::assertNull($doc['journal_entry_id']);
        $period = $periods->findById($sid, $periodId);
        $control = $this->container->get(\MyInvoice\Service\Accounting\Closing\StockAccountingReconciliation::class);
        $report = $control->report($sid, $period, self::YEAR . '-12-31');
        self::assertSame([], $report['missing']);
        self::assertSame([], $report['pending']);
        self::assertEquals(199.50, $report['rows']['goods']['difference']);
        self::assertFalse($report['ok']);
    }

    public static function transitions(): array
    {
        return [['A','A'], ['A','B'], ['B','A'], ['B','B']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('transitions')]
    public function testOpeningReleasesOnlyIntoB(string $old, string $next): void
    {
        [$closing, $periods, $journal, $pid, $sid, $wh] = $this->setUpDoubleEntryPeriod();
        $this->method($sid, self::YEAR, $old);
        $item = $this->item($sid, 'RELEASE', 'material');
        $this->receiveStock($sid, $wh, $item, '5', 50, self::YEAR . '-03-01');
        $this->method($sid, self::YEAR + 1, $next);
        $review = $this->container->get(\MyInvoice\Service\Stock\StockOpeningReview::class);
        $nextDate = (self::YEAR + 1) . '-01-01';
        if ($next === 'A') {
            $periods->create($sid, self::YEAR + 1, $nextDate, (self::YEAR + 1) . '-12-31');
            $this->db->pdo()->prepare('UPDATE supplier SET stock_a_settlements = 1 WHERE id = ?')->execute([$sid]);
            $initial = $review->read($sid, $nextDate);
            self::assertTrue($initial['can_save']);
            $draft = ['supplier_id' => $sid, 'version' => 0, 'hash' => $initial['current']['hash'], 'note' => 'Pracovní stav skladu'];
            $version = $review->read($sid, $nextDate, $draft, $this->userId);
            self::assertSame(1, $version['history'][0]['version']);
            try {
                $review->read($sid, $nextDate, $draft, $this->userId);
                self::fail('Přijetí zastaralé verze počátečního stavu.');
            } catch (\MyInvoice\Service\Stock\StockException $e) {
                self::assertSame('stock_opening_changed', $e->errorCode);
            }
        }
        $this->container->get(\MyInvoice\Service\Accounting\PostingService::class)->postDocument($sid, 'manual', null, [
            ['account_code' => $old === 'A' ? '111' : '501', 'side' => 'debit', 'amount' => 250],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 250],
        ], ['entry_date' => self::YEAR . '-04-01', 'description' => 'Pořízení', 'posted' => true] + $this->meta());
        $rv = fn () => $this->rv($periods, $sid, $pid);
        $meta = $this->meta();
        $closing->start($sid, $pid, $rv(), $meta);
        $closing->runStockValuation($sid, $pid, $rv(), $meta, 'Ruční předpis pořízení');
        $items = [];
        foreach ($closing->inventoryPreview($sid, $pid)['rows'] as $r) {
            $items[$r['account_id']] = ['counted_balance' => (float) $r['book_balance'], 'resolution' => 'resolved', 'note' => null];
        }
        $closing->saveInventory($sid, $pid, $rv(), ['complete' => true], $items, $meta);
        $closing->runPrecheck($sid, $pid, $rv(), $meta);
        $closing->confirmStep($sid, $pid, 'depreciation', 'skipped', null, $rv(), $meta);
        $closing->runFxRevaluation($sid, $pid, [], $rv(), $meta);
        foreach (['estimates', 'deferrals', 'provisions', 'income_tax'] as $step) {
            $closing->confirmStep($sid, $pid, $step, 'skipped', null, $rv(), $meta);
        }
        $closing->runStockValuation($sid, $pid, $rv(), $meta, 'Ruční předpis pořízení');
        self::assertSame($old === 'B', $journal->findBySource($sid, 'closing', ClosingSourceId::stockClosing($pid)) !== null);
        $closing->closeBooks($sid, $pid, $rv(), $meta);
        $result = $closing->openNext($sid, $pid, $rv(), $meta);
        self::assertSame($next === 'B', $result['stock_release_entry_id'] !== null);
        if ($next === 'A') {
            $final = $review->read($sid, $nextDate);
            self::assertFalse($final['can_save']);
            self::assertTrue($final['current']['opening']);
            self::assertSame(0, $final['current']['rows'][0]['difference']);
            self::assertSame(250, $final['history'][0]['snapshot']['rows'][0]['stock']);
        }
        if ($next === 'B') {
            $release = $this->linesByAccountCode($sid, $result['stock_release_entry_id']);
            self::assertEquals(250, $release['501']['debit']);
            self::assertEquals(250, $release['112']['credit']);
        }
    }

    private function method(int $sid, int $year, string $method): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE supplier SET accounting_enabled = 1, stock_method = ? WHERE id = ?')->execute([$method, $sid]);
        $pdo->prepare('INSERT INTO stock_accounting_methods (supplier_id, starts_on, method) VALUES (?, ?, ?)')
            ->execute([$sid, $year . '-01-01', $method]);
    }

    public function testStockClosingValuationPostsBalancedMaterialAndGoodsEntries(): void
    {
        [$closing, $periods, $journal, $periodId, $supplierId, $whId] = $this->setUpDoubleEntryPeriod();

        $materialItem = $this->item($supplierId, 'MAT-1', 'material');
        $goodsItem    = $this->item($supplierId, 'GDS-1', 'goods');
        $this->receiveStock($supplierId, $whId, $materialItem, '10.000', 10.0, self::YEAR . '-03-01');
        $this->receiveStock($supplierId, $whId, $goodsItem, '5.000', 20.0, self::YEAR . '-03-02');

        $closing->start($supplierId, $periodId, $this->rv($periods, $supplierId, $periodId), $this->meta());
        $result = $closing->runStockValuation($supplierId, $periodId, $this->rv($periods, $supplierId, $periodId), $this->meta());

        self::assertSame(100.0, $result['totals']['closing']['material']);
        self::assertSame(100.0, $result['totals']['closing']['goods']);
        self::assertArrayHasKey('closing', $result['entry_ids']);

        $entry = $journal->findBySource($supplierId, 'closing', ClosingSourceId::stockClosing($periodId));
        self::assertNotNull($entry);
        self::assertNotNull($entry['posted_at']);

        $byCode = $this->linesByAccountCode($supplierId, (int) $entry['id']);
        self::assertSame(10000, self::cents($byCode['112']['debit'] ?? 0.0), 'MD 112 = konečný stav materiálu.');
        self::assertSame(10000, self::cents($byCode['501']['credit'] ?? 0.0), 'D 501 = konečný stav materiálu.');
        self::assertSame(10000, self::cents($byCode['132']['debit'] ?? 0.0), 'MD 132 = konečný stav zboží.');
        self::assertSame(10000, self::cents($byCode['504']['credit'] ?? 0.0), 'D 504 = konečný stav zboží.');

        $totalDebit = 0;
        $totalCredit = 0;
        foreach ($byCode as $c) {
            $totalDebit += self::cents($c['debit']);
            $totalCredit += self::cents($c['credit']);
        }
        self::assertSame($totalDebit, $totalCredit, 'Σ MD == Σ D uzávěrkového zápisu zásob.');
    }

    public function testStockStepIsSkippedWhereStockModuleIsUnavailable(): void
    {
        self::assertInstanceOf(\DI\Container::class, $this->container);
        $config = $this->container->get(Config::class);
        $this->container->set(Config::class, new Config(array_replace_recursive($config->all(), ['myeet' => ['stock_disabled' => true]])));
        [$closing, $periods, $journal, $periodId, $supplierId, $whId] = $this->setUpDoubleEntryPeriod();
        $goodsItem = $this->item($supplierId, 'GDS-EET', 'goods');
        $this->receiveStock($supplierId, $whId, $goodsItem, '5.000', 20.0, self::YEAR . '-03-02');

        $closing->start($supplierId, $periodId, $this->rv($periods, $supplierId, $periodId), $this->meta());
        $result = $closing->runStockValuation($supplierId, $periodId, $this->rv($periods, $supplierId, $periodId), $this->meta());

        self::assertSame('skipped', $result['status'], 'Bez modulu Sklad krok Zásoby uzávěrku neblokuje.');
        self::assertSame('stock_not_applicable', $result['reason']);
        self::assertNull($journal->findBySource($supplierId, 'closing', ClosingSourceId::stockClosing($periodId)));
    }

    public function testAccountingFifoMatchesThePeriodClosingAndBothHistoricalStockReports(): void
    {
        [$closing, $periods, $journal, $periodId, $supplierId, $whId] = $this->setUpDoubleEntryPeriod();
        $fifoFrom = self::YEAR . '-01-01';
        $saleDate = self::YEAR . '-04-01';
        $assessmentDate = self::YEAR . '-04-30';
        $item = $this->item($supplierId, 'FIFO-CLOSING', 'goods');
        $this->receiveStock($supplierId, $whId, $item, '10', 100.0, self::YEAR . '-03-01');
        $this->receiveStock($supplierId, $whId, $item, '10', 140.0, self::YEAR . '-03-02');
        $draft = $this->documents->create($supplierId, [
            'origin' => 'manual', 'doc_type' => 'issue', 'warehouse_id' => $whId,
            'doc_date' => $saleDate, 'description' => 'Výdej k ověření účetního FIFO',
            'lines' => [['stock_item_id' => $item, 'qty' => '12']],
        ], $this->userId);
        $this->documents->post($supplierId, (int) $draft['id'], $this->userId);

        $reports = $this->container->get(StockReportService::class);
        $jobs = $this->container->get(StockValuationJobService::class);
        $trends = $this->container->get(StockValueTrendService::class);
        $previousTrend = $trends->enqueue($supplierId, [$assessmentDate], null, null, false);
        self::assertSame('completed', $trends->tick($supplierId, 20)['status']);
        $previousValuation = $jobs->enqueue($supplierId, $assessmentDate);
        self::assertSame('completed', $jobs->tick($supplierId, 20)['status']);
        self::assertSame('960.00', $jobs->result($supplierId, (int) $previousValuation['id'])['totals']['value_total']);

        $settings = $this->container->get(StockFifoAccountingService::class);
        self::assertTrue($settings->preview($supplierId, $fifoFrom)['can_activate']);
        $settings->configure($supplierId, $fifoFrom, $this->userId);
        try {
            $jobs->result($supplierId, (int) $previousValuation['id']);
            self::fail('Přechod na FIFO měl zneplatnit dřívější úlohu ocenění.');
        } catch (StockException $error) {
            self::assertSame('stock_valuation_stale', $error->errorCode);
        }

        $result = $reports->valuation($supplierId, $assessmentDate, []);
        self::assertSame('1120.00', $result['totals']['value_total']);
        self::assertSame(['method' => 'fifo', 'fifo_from' => $fifoFrom], $result['valuation_method']);
        $valuation = $jobs->enqueue($supplierId, $assessmentDate);
        self::assertSame('completed', $jobs->tick($supplierId, 20)['status']);
        $jobResult = $jobs->result($supplierId, (int) $valuation['id']);
        self::assertSame('1120.00', $jobResult['totals']['value_total']);
        self::assertSame($result['valuation_method'], $jobResult['valuation_method']);

        $trend = $trends->enqueue($supplierId, [(self::YEAR - 1) . '-12-31', $assessmentDate], null, null, false);
        self::assertSame('completed', $trends->tick($supplierId, 20)['status']);
        $newTrend = $trends->result($supplierId, (int) $trend['id'], false);
        self::assertSame('1120.00', $newTrend['totals'][$assessmentDate]['value_total']);
        self::assertSame(['method' => 'mixed', 'fifo_from' => $fifoFrom], $newTrend['valuation_method']);
        $archived = $trends->result($supplierId, (int) $previousTrend['id'], false);
        self::assertSame('960.00', $archived['totals'][$assessmentDate]['value_total']);
        self::assertArrayNotHasKey('valuation_method', $archived);

        $bookFile = tempnam(sys_get_temp_dir(), 'stock-fifo-period-');
        self::assertIsString($bookFile);
        try {
            $exporter = $this->container->get(StockReportXlsxExporter::class);
            file_put_contents($bookFile, $exporter->valuation($jobResult)['bytes']);
            $sheet = IOFactory::createReader('Xlsx')->load($bookFile)->getActiveSheet();
            self::assertSame('Účetní ocenění: FIFO od 01.01.' . self::YEAR, $sheet->getCell('A2')->getValue());
            self::assertEquals(1120, $sheet->getCell('F4')->getValue());
        } finally {
            unlink($bookFile);
        }

        $closing->start($supplierId, $periodId, $this->rv($periods, $supplierId, $periodId), $this->meta());
        $stock = $closing->runStockValuation($supplierId, $periodId, $this->rv($periods, $supplierId, $periodId), $this->meta());
        self::assertSame(1120.0, $stock['totals']['closing']['goods']);
        self::assertSame($result['valuation_method'], $stock['valuation_method']);
        $entry = $journal->findBySource($supplierId, 'closing', ClosingSourceId::stockClosing($periodId));
        self::assertNotNull($entry);
        $accounts = $this->linesByAccountCode($supplierId, (int) $entry['id']);
        self::assertSame(112_000, self::cents($accounts['132']['debit']));
        self::assertSame(112_000, self::cents($accounts['504']['credit']));
    }

    public function testProductCardOnHandPostsClosingEntry(): void
    {
        [$closing, $periods, $journal, $periodId, $supplierId, $whId] = $this->setUpDoubleEntryPeriod();

        $productItem = $this->item($supplierId, 'PRD-1', 'product');
        $this->receiveStock($supplierId, $whId, $productItem, '3.000', 50.0, self::YEAR . '-03-01');

        $closing->start($supplierId, $periodId, $this->rv($periods, $supplierId, $periodId), $this->meta());
        $result = $closing->runStockValuation($supplierId, $periodId, $this->rv($periods, $supplierId, $periodId), $this->meta());

        self::assertSame(150.0, $result['totals']['closing']['product']);
        $entry = $journal->findBySource($supplierId, 'closing', ClosingSourceId::stockClosing($periodId));
        self::assertNotNull($entry);
        $byCode = $this->linesByAccountCode($supplierId, (int) $entry['id']);
        self::assertSame(15000, self::cents($byCode['123']['debit'] ?? 0.0));
        self::assertSame(15000, self::cents($byCode['583']['credit'] ?? 0.0));
        self::assertSame('stock_unbilled_receipts', $result['warnings'][0]['key']);
    }

    public function testTaxEvidenceStockDocumentsHaveNoJournalEntryAndAreBookLocked(): void
    {
        $supplierId = $this->createSupplier('tax_evidence');
        $whId = $this->warehouse($supplierId);
        $itemId = $this->item($supplierId, 'TE-1');

        $posted = $this->receiveStock($supplierId, $whId, $itemId, '4.000', 25.0);

        self::assertNull($posted['journal_entry_id'], 'tax_evidence: skladové doklady nikdy negenerují deníkový zápis (v1 způsob B).');
        self::assertNotNull($posted['booked_at'], 'post() musí nastavit doc-lock booked_at i bez podvojného účetnictví.');
    }

    // ── pomocníci ────────────────────────────────────────────────────────────

    /** @return array{0:ClosingService,1:AccountingPeriodRepository,2:JournalEntryRepository,3:int,4:int,5:int} */
    private function setUpDoubleEntryPeriod(): array
    {
        /** @var ClosingService $closing */
        $closing = $this->container->get(ClosingService::class);
        /** @var AccountingPeriodRepository $periods */
        $periods = $this->container->get(AccountingPeriodRepository::class);
        /** @var JournalEntryRepository $journal */
        $journal = $this->container->get(JournalEntryRepository::class);
        /** @var ChartOfAccountsSeeder $seeder */
        $seeder = $this->container->get(ChartOfAccountsSeeder::class);

        $supplierId = $this->createSupplier('double_entry');
        $seeder->seedForSupplier($supplierId);
        $whId = $this->warehouse($supplierId);
        $periodId = $periods->create($supplierId, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31');

        return [$closing, $periods, $journal, $periodId, $supplierId, $whId];
    }

    private function rv(AccountingPeriodRepository $periods, int $supplierId, int $periodId): int
    {
        return (int) $periods->findById($supplierId, $periodId)['row_version'];
    }

    /** @return array{user_id:int, posted_by:int} */
    private function meta(): array
    {
        return ['user_id' => $this->userId, 'posted_by' => $this->userId];
    }

    /** @return array<string,array{debit:float,credit:float}> */
    private function linesByAccountCode(int $supplierId, int $entryId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT a.account_code, l.side, l.amount
               FROM journal_entry_lines l
               JOIN chart_of_accounts a ON a.id = l.account_id
              WHERE l.entry_id = ? AND l.supplier_id = ?
              ORDER BY l.line_no, l.id'
        );
        $stmt->execute([$entryId, $supplierId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $code = (string) $r['account_code'];
            $out[$code] ??= ['debit' => 0.0, 'credit' => 0.0];
            $out[$code][(string) $r['side']] += (float) $r['amount'];
        }
        return $out;
    }

    private static function cents(float $amount): int
    {
        return (int) round($amount * 100.0);
    }
}
