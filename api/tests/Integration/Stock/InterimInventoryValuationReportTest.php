<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Closing\ClosingService;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\Reports\FinancialStatementService;
use MyInvoice\Service\Accounting\Reports\YearEndTaxEstimateService;
use MyInvoice\Service\Report\MonthlyReportService;
use MyInvoice\Service\Tax\TaxConstants;
use MyInvoice\Service\Stock\OpeningStockImportService;
use PHPUnit\Framework\Attributes\Group;

/**
 * Průběžné ocenění zásob ve výkazech (způsob B): výsledovka a rozvaha k dni „Sestaveno k"
 * ukážou zásoby, jako by k tomu dni proběhl krok uzávěrky Zásoby. Do deníku se nic
 * nezapisuje. Výchozí scénář: počáteční stav zboží 500 Kč rozpuštěný do 504 k 1. 1.,
 * nákup 1 000 Kč do 504, prodej 2 000 Kč, na skladě k 30. 6. 900 Kč.
 */
#[Group('integration')]
final class InterimInventoryValuationReportTest extends StockTestCase
{
    private const YEAR = 2096;
    private const STARTS_ON = self::YEAR . '-01-01';
    private const AS_OF = self::YEAR . '-06-30';

    public function testIncomeStatementShowsProfitHigherByStockValueAndBalanceSheetBalances(): void
    {
        [$supplierId, $periodId] = $this->scenario(openingReversed: true);
        $statements = $this->container->get(FinancialStatementService::class);

        $plain = $statements->incomeStatement($supplierId, $periodId, self::AS_OF, 'full');
        $valued = $statements->incomeStatement($supplierId, $periodId, self::AS_OF, 'full', null, false, true);

        self::assertSame(50000, self::cents($plain['checks']['profit_current']), '2 000 − 500 − 1 000 bez ocenění zásob.');
        self::assertSame(['offered' => true, 'requested' => false, 'applied' => false, 'status' => 'off', 'reason' => null], $plain['inventory_valuation']);
        self::assertTrue($valued['inventory_valuation']['applied']);
        self::assertSame(90000, self::cents($valued['inventory_valuation']['closing']['goods']));
        self::assertSame(90000, self::cents($valued['inventory_valuation']['vh_effect']));
        self::assertSame(140000, self::cents($valued['checks']['profit_current']), 'Výsledek vyšší o zboží na skladě.');
        self::assertTrue($valued['checks']['profit_matches']);

        $bs = $statements->balanceSheet($supplierId, $periodId, self::AS_OF, 'full', null, false, true);
        self::assertTrue($bs['checks']['balanced'], 'Rozvaha s oceněním zásob musí bilancovat.');
        self::assertTrue($bs['checks']['profit_matches']);
        self::assertSame(140000, self::cents($bs['checks']['profit_current']));
        self::assertSame(90000, self::cents($this->assetNet($bs, 'C.I.')), 'Zásoby v rozvaze = stav ze skladové evidence.');

        $view = $statements->accountView($supplierId, $periodId, self::AS_OF, null, null, false, true);
        self::assertSame(140000, self::cents($view['profit_loss']['profit']));
        self::assertTrue($view['checks']['profit_matches']);
        $marked = [];
        foreach ($view['balance']['classes'] as $class) {
            foreach ($class['accounts'] as $account) {
                if (isset($account['spread'])) {
                    $marked[(string) $account['account_code']] = self::cents($account['spread']);
                }
            }
        }
        self::assertSame(['132' => 90000], $marked, 'Upravený účet zásob je v pohledu po účtech označený.');

        self::assertSame(0, (int) $this->db->pdo()->query(
            "SELECT COUNT(*) FROM journal_entries WHERE supplier_id = {$supplierId} AND source_type = 'closing'"
        )->fetchColumn(), 'Do deníku se nic nezapisuje.');
    }

    public function testOpeningStockNotYetReversedIsReleasedTogether(): void
    {
        [$supplierId, $periodId] = $this->scenario(openingReversed: false);
        $statements = $this->container->get(FinancialStatementService::class);

        $plain = $statements->incomeStatement($supplierId, $periodId, self::AS_OF, 'full');
        $valued = $statements->incomeStatement($supplierId, $periodId, self::AS_OF, 'full', null, false, true);

        self::assertSame(100000, self::cents($plain['checks']['profit_current']));
        self::assertSame(50000, self::cents($valued['inventory_valuation']['booked']['goods']), 'Počáteční stav 132 bez rozpuštění.');
        self::assertSame(40000, self::cents($valued['inventory_valuation']['vh_effect']), 'Úprava = konečný stav − zůstatek 132.');
        self::assertSame(140000, self::cents($valued['checks']['profit_current']), 'Stejný výsledek jako s rozpuštěním počátečního stavu.');
        $bs = $statements->balanceSheet($supplierId, $periodId, self::AS_OF, 'full', null, false, true);
        self::assertTrue($bs['checks']['balanced']);
        self::assertSame(90000, self::cents($this->assetNet($bs, 'C.I.')));
    }

    public function testPostedStockStepMeansNoAdjustment(): void
    {
        [$supplierId, $periodId] = $this->scenario(openingReversed: true);
        $closing = $this->container->get(ClosingService::class);
        $periods = $this->container->get(AccountingPeriodRepository::class);
        $meta = ['user_id' => $this->userId, 'posted_by' => $this->userId];
        $closing->start($supplierId, $periodId, (int) $periods->findById($supplierId, $periodId)['row_version'], $meta);
        $closing->runStockValuation($supplierId, $periodId, (int) $periods->findById($supplierId, $periodId)['row_version'], $meta);

        $statements = $this->container->get(FinancialStatementService::class);
        $plain = $statements->incomeStatement($supplierId, $periodId, self::AS_OF, 'full');
        $valued = $statements->incomeStatement($supplierId, $periodId, self::AS_OF, 'full', null, false, true);

        self::assertSame('posted', $valued['inventory_valuation']['status']);
        self::assertFalse($valued['inventory_valuation']['applied']);
        self::assertSame(self::cents($plain['checks']['profit_current']), self::cents($valued['checks']['profit_current']));
    }

    public function testRunningStockImportReportsUnavailableValuation(): void
    {
        [$supplierId, $periodId] = $this->scenario(openingReversed: true);
        $this->db->pdo()->prepare("INSERT INTO catalog_jobs (supplier_id, kind, input_json, status) VALUES (?, ?, '{}', 'running')")
            ->execute([$supplierId, OpeningStockImportService::APPLY_KIND]);

        $valued = $this->container->get(FinancialStatementService::class)
            ->incomeStatement($supplierId, $periodId, self::AS_OF, 'full', null, false, true);

        self::assertSame('unavailable', $valued['inventory_valuation']['status']);
        self::assertSame('stock_import_running', $valued['inventory_valuation']['reason']);
        self::assertSame(50000, self::cents($valued['checks']['profit_current']), 'Bez ocenění výkaz ukazuje deník.');
    }

    public function testMethodANorStocklessCompanyIsNotOffered(): void
    {
        [$supplierId, $periodId] = $this->scenario(openingReversed: true);
        $this->db->pdo()->prepare("UPDATE supplier SET stock_method = 'A' WHERE id = ?")->execute([$supplierId]);

        $valued = $this->container->get(FinancialStatementService::class)
            ->incomeStatement($supplierId, $periodId, self::AS_OF, 'full', null, false, true);

        self::assertArrayNotHasKey('inventory_valuation', $valued, 'Způsob A volbu nenabízí.');
        self::assertSame(50000, self::cents($valued['checks']['profit_current']), 'Volba se u způsobu A neuplatní.');

        $this->db->pdo()->prepare("UPDATE supplier SET stock_method = 'B', stock_enabled = 0 WHERE id = ?")->execute([$supplierId]);
        $view = $this->container->get(FinancialStatementService::class)
            ->accountView($supplierId, $periodId, self::AS_OF, null, null, false, true);
        self::assertArrayNotHasKey('inventory_valuation', $view, 'Firma bez skladu volbu nemá.');
    }

    public function testInventoryShortageIsReclassifiedLikeTheClosingStep(): void
    {
        [$supplierId, $periodId, $whId, $item] = $this->scenario(openingReversed: true);
        $draft = $this->documents->create($supplierId, [
            'origin' => 'inventory', 'doc_type' => 'issue', 'warehouse_id' => $whId,
            'doc_date' => self::YEAR . '-05-15', 'description' => 'Inventurní manko',
            'lines' => [['stock_item_id' => $item, 'qty' => '1']],
        ], $this->userId);
        $this->documents->post($supplierId, (int) $draft['id'], $this->userId);

        $view = $this->container->get(FinancialStatementService::class)
            ->accountView($supplierId, $periodId, self::AS_OF, null, null, false, true);

        self::assertSame(10000, self::cents($view['inventory_valuation']['shortage']));
        self::assertSame(80000, self::cents($view['inventory_valuation']['closing']['goods']));
        $expenses = [];
        foreach ($view['profit_loss']['sections'] as $section) {
            foreach ($section['expenses'] as $account) {
                $expenses[(string) $account['account_code']] = self::cents($account['md']) - self::cents($account['d']);
            }
        }
        self::assertSame(10000, $expenses['549'] ?? 0, 'Manko je na 549.');
        self::assertSame(60000, $expenses['504'] ?? 0, '500 + 1 000 − 800 konečný stav − 100 manko.');
        self::assertSame(130000, self::cents($view['profit_loss']['profit']));
    }

    public function testYearEndEstimateBridgeStartsWithTheValuedProfit(): void
    {
        [$supplierId, $periodId] = $this->scenario(openingReversed: true);
        $this->db->pdo()->prepare("UPDATE supplier SET taxpayer_type = 'po', ic = '12345678', dic = 'CZ12345678' WHERE id = ?")->execute([$supplierId]);
        $pdo = $this->db->pdo();
        $exists = $pdo->prepare('SELECT 1 FROM tax_constants WHERE year = ?');
        $exists->execute([self::YEAR]);
        $inserted = $exists->fetchColumn() === false;
        if ($inserted) {
            $constants = TaxConstants::forYear(2026);
            $constants['year'] = self::YEAR;
            $pdo->prepare('INSERT INTO tax_constants (year, data) VALUES (?, ?)')->execute([self::YEAR, json_encode($constants, JSON_UNESCAPED_UNICODE)]);
        }
        try {
            $estimate = $this->container->get(YearEndTaxEstimateService::class)->estimate($supplierId, $periodId, self::AS_OF, false, true);
        } finally {
            if ($inserted) {
                $pdo->prepare('DELETE FROM tax_constants WHERE year = ?')->execute([self::YEAR]);
            }
        }

        self::assertTrue($estimate['applicable'], (string) ($estimate['reason'] ?? ''));
        $bridge = $estimate['bridge'];
        self::assertIsArray($bridge);
        self::assertSame(90000, self::cents($bridge['inventory_valuation']));
        self::assertNull($bridge['accrual_spread']);
        self::assertSame(140000, self::cents($bridge['vh_as_of']), 'Můstek začíná VH k datu s oceněním zásob, stejně jako tabulka.');
        self::assertSame(50000, self::cents($bridge['vh_as_of_posted']));
        $sum = self::cents($bridge['vh_as_of']);
        foreach ($bridge['groups'] as $group) {
            $sum += self::cents($group['amount']);
        }
        self::assertSame(self::cents($bridge['vh_posted']), $sum, 'Součet můstku zůstává zaúčtovaný VH celého období.');
    }

    public function testMonthlyReportHonoursTheOption(): void
    {
        [$supplierId] = $this->scenario(openingReversed: true, year: 2026);
        $report = $this->container->get(MonthlyReportService::class)->build($supplierId, 2026, 6, null, false, true);

        self::assertTrue($report['income_statement_ytd']['inventory_valuation']['applied']);
        self::assertSame(140000, self::cents($report['income_statement_ytd']['checks']['profit_current']));
        self::assertTrue($report['balance_sheet']['inventory_valuation']['applied']);
        self::assertTrue($report['balance_sheet']['checks']['balanced']);
        self::assertSame(140000, self::cents($report['balance_sheet']['checks']['profit_current']));
    }

    // ── scénář ────────────────────────────────────────────────────────────────

    /**
     * Firma se skladem způsobem B. Počáteční stav zboží 500 Kč (5 ks à 100) je v deníku na 132
     * proti 411 k 1. 1.; s `$openingReversed` ho otevření roku rozpustí do 504. Nákup 10 ks
     * à 100 jde do 504, výdej 6 ks, prodej 2 000 Kč na 604. Na skladě k 30. 6. 9 ks = 900 Kč.
     *
     * @return array{0:int,1:int,2:int,3:int} firma, období, sklad, karta
     */
    private function scenario(bool $openingReversed, int $year = self::YEAR): array
    {
        $supplierId = $this->createSupplier('double_entry');
        $this->db->pdo()->prepare("UPDATE supplier SET accounting_enabled = 1, stock_method = 'B' WHERE id = ?")->execute([$supplierId]);
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplierId);
        $periodId = $this->container->get(AccountingPeriodRepository::class)
            ->create($supplierId, $year, $year . '-01-01', $year . '-12-31');
        $whId = $this->warehouse($supplierId);
        $item = $this->item($supplierId, 'ZBOZI-1', 'goods');

        $this->receiveStock($supplierId, $whId, $item, '5', 100.0, $year . '-01-01');
        $this->receiveStock($supplierId, $whId, $item, '10', 100.0, $year . '-03-01');
        $issue = $this->documents->create($supplierId, [
            'origin' => 'manual', 'doc_type' => 'issue', 'warehouse_id' => $whId,
            'doc_date' => $year . '-04-01', 'description' => 'Výdej prodaného zboží',
            'lines' => [['stock_item_id' => $item, 'qty' => '6']],
        ], $this->userId);
        $this->documents->post($supplierId, (int) $issue['id'], $this->userId);

        $this->post($supplierId, $year . '-01-01', '132', '411', 500.0, 'Počáteční stav zboží');
        if ($openingReversed) {
            $this->post($supplierId, $year . '-01-01', '504', '132', 500.0, 'Otevření roku: počáteční stav zboží do nákladů');
        }
        $this->post($supplierId, $year . '-03-01', '504', '321', 1000.0, 'Nákup zboží');
        $this->post($supplierId, $year . '-04-01', '311', '604', 2000.0, 'Prodej zboží');

        return [$supplierId, $periodId, $whId, $item];
    }

    private function post(int $supplierId, string $date, string $debit, string $credit, float $amount, string $description): void
    {
        $this->container->get(PostingService::class)->postDocument($supplierId, 'manual', null, [
            ['account_code' => $debit, 'side' => 'debit', 'amount' => $amount],
            ['account_code' => $credit, 'side' => 'credit', 'amount' => $amount],
        ], ['entry_date' => $date, 'description' => $description, 'posted' => true, 'posted_by' => $this->userId, 'user_id' => $this->userId]);
    }

    /** @param array<string,mixed> $bs */
    private function assetNet(array $bs, string $rowCode): float
    {
        foreach ($bs['assets'] as $row) {
            if ($row['row_code'] === $rowCode) {
                return (float) $row['net'];
            }
        }
        self::fail('Řádek ' . $rowCode . ' v rozvaze chybí.');
    }

    private static function cents(float|int|string $amount): int
    {
        return (int) round(((float) $amount) * 100.0);
    }
}
