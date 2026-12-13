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
