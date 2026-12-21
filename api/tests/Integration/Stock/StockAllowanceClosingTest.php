<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Closing\ClosingException;
use MyInvoice\Service\Accounting\Closing\ClosingService;
use MyInvoice\Service\Accounting\Closing\StockAccountingReconciliation;
use MyInvoice\Service\Tax\Return\NonDeductibleCostsService;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\Reports\FinancialStatementService;
use MyInvoice\Service\Stock\Tax\StockTaxRegister;

final class StockAllowanceClosingTest extends StockTestCase
{
    public function testSoldOutCardRequiresDocumentedReleaseBeforeClosing(): void
    {
        [$supplier, $warehouse, $item, $period, $creation] = $this->company();
        $issue = $this->issue($supplier, $warehouse, $item, '10', '2098-12-27');
        $closing = $this->container->get(ClosingService::class);
        $periods = $this->container->get(AccountingPeriodRepository::class);
        $version = static fn (): int => (int) $periods->findById($supplier, $period)['row_version'];
        $meta = ['user_id' => $this->userId, 'posted_by' => $this->userId];
        $closing->start($supplier, $period, $version(), $meta);
        try {
            $closing->runStockValuation($supplier, $period, $version(), $meta, 'Prodej posledních kusů.');
            self::fail('Aktivní opravná položka bez zásoby musí blokovat uzavření.');
        } catch (ClosingException $error) {
            self::assertSame('stock_reconciliation_failed', $error->errorCode);
            self::assertStringContainsString('OP-ZASOBY', $error->getMessage());
        }
        $report = $this->report($supplier, '2098-12-31');
        self::assertEquals([0, 700, -700], [$report['gross'], $report['correction'], $report['net']]);
        self::assertEquals(['book' => 700, 'register' => 700, 'difference' => 0], $report['accounts'][196]);
        self::assertSame('release', $report['rows'][0]['status']);
        self::assertEquals(700, $report['rows'][0]['suggested_release']);

        $closing->abort($supplier, $period, $version(), $meta);
        $this->release($supplier, $creation, (int) $issue['id'], '2098-12-27', '700');
        $report = $this->report($supplier, '2098-12-31');
        self::assertEquals([0, 0, 0], [$report['gross'], $report['correction'], $report['net']]);
        self::assertSame([], $report['accounts']);
        $closing->start($supplier, $period, $version(), $meta);
        $stock = $closing->runStockValuation($supplier, $period, $version(), $meta, 'Doložený dohad za původní příjemku.');
        self::assertEquals(['gross' => 0, 'correction' => 0, 'net' => 0], $stock['allowance_totals']);
    }

    public function testPartialSaleReleaseAndReversalReassessCoverageAcrossYears(): void
    {
        [$supplier, $warehouse, $item, , $creation] = $this->company();
        $original = $this->report($supplier, '2098-12-31');
        self::assertEquals([1000, 700, 300], [$original['gross'], $original['correction'], $original['net']]);
        self::assertEquals([1000, 700, 300], $this->balanceSheet($supplier, '2098-12-31'));
        $issue = $this->issue($supplier, $warehouse, $item, '2', '2099-01-10');
        $partial = $this->report($supplier, '2099-01-10');
        self::assertEquals([800, 700, 100], [$partial['gross'], $partial['correction'], $partial['net']]);
        self::assertSame('reassess', $partial['rows'][0]['status']);
        $this->release($supplier, $creation, (int) $issue['id'], '2099-01-10', '140');
        $released = $this->report($supplier, '2099-01-10');
        self::assertEquals([800, 560, 240], [$released['gross'], $released['correction'], $released['net']]);
        self::assertSame('ok', $released['rows'][0]['status']);
        self::assertEquals([800, 560, 240], $this->balanceSheet($supplier, '2099-01-10'));
        $this->documents->reverse($supplier, (int) $issue['id'], [], $this->userId);
        $reversed = $this->report($supplier, '2099-01-10');
        self::assertEquals([1000, 560, 440], [$reversed['gross'], $reversed['correction'], $reversed['net']]);
        self::assertSame('reassess', $reversed['rows'][0]['status']);
        self::assertNotNull($reversed['rows'][0]['reversed_release']);
        self::assertNotSame($released['fingerprint'], $reversed['fingerprint']);
        self::assertSame($original, $this->report($supplier, '2098-12-31'));

        $costs = $this->container->get(NonDeductibleCostsService::class);
        self::assertSame(700.0, $costs->sum($supplier, '2098-01-01', '2098-12-31'));
        self::assertSame(140.0, $costs->provisionReleases($supplier, '2099-01-01', '2099-12-31'));
        $entries = $this->db->pdo()->prepare("SELECT a.account_code, e.entry_date, l.side, l.signed_amount
            FROM journal_entries e JOIN journal_entry_lines l ON l.supplier_id = e.supplier_id AND l.entry_id = e.id
            JOIN chart_of_accounts a ON a.supplier_id = e.supplier_id AND a.id = l.account_id
            WHERE e.supplier_id = ? AND e.source_type = 'stock_tax' AND e.posted_at IS NOT NULL ORDER BY e.entry_date, a.account_code");
        $entries->execute([$supplier]);
        self::assertSame([
            ['196', '2098-12-22', 'credit', '700.00'], ['559Z', '2098-12-22', 'debit', '700.00'],
            ['196', '2099-01-10', 'debit', '140.00'], ['559Z', '2099-01-10', 'credit', '140.00'],
        ], $entries->fetchAll(\PDO::FETCH_NUM));
    }

    public function testManualAllowanceBalanceIsReviewedNotBlocking(): void
    {
        $supplier = $this->createSupplier('double_entry');
        $periods = $this->container->get(AccountingPeriodRepository::class);
        $periods->create($supplier, 2098, '2098-01-01', '2098-12-31');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier, '2098-01-01');
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET accounting_enabled = 1, stock_method = 'A', stock_a_tax = 1 WHERE id = ?")->execute([$supplier]);
        $pdo->prepare("INSERT INTO stock_accounting_methods (supplier_id, starts_on, method) VALUES (?, '2098-01-01', 'A')")->execute([$supplier]);
        $this->receiveStock($supplier, $this->warehouse($supplier), $this->item($supplier, 'OP-RUCNE'), '10', 100, '2098-12-20');
        $this->container->get(PostingService::class)->postDocument($supplier, 'manual', null, [
            ['account_code' => '559', 'side' => 'debit', 'amount' => 700],
            ['account_code' => '196', 'side' => 'credit', 'amount' => 700],
        ], ['entry_date' => '2098-12-31', 'description' => 'Opravná položka převzatá z dřívějšího systému', 'posted_by' => $this->userId]);

        $report = $this->report($supplier, '2098-12-31');
        self::assertSame(0, $report['blocking']);
        self::assertSame(1, $report['review_count']);
        self::assertTrue($report['accounts'][196]['untracked']);
        self::assertNotNull($report['fingerprint']);

        $pdo->prepare('UPDATE supplier SET stock_a_tax = 0 WHERE id = ?')->execute([$supplier]);
        $report = $this->report($supplier, '2098-12-31');
        self::assertSame(0, $report['blocking']);
        self::assertSame(0, $report['review_count']);
    }

    public function testLegacyBalanceBesideRegisteredAllowanceIsReviewed(): void
    {
        [$supplier] = $this->company();
        $this->container->get(PostingService::class)->postDocument($supplier, 'manual', null, [
            ['account_code' => '559', 'side' => 'debit', 'amount' => 700],
            ['account_code' => '196', 'side' => 'credit', 'amount' => 700],
        ], ['entry_date' => '2098-12-31', 'description' => 'Převzatá opravná položka', 'posted_by' => $this->userId]);
        $report = $this->report($supplier, '2098-12-31');
        self::assertSame(0, $report['blocking']);
        self::assertSame(1, $report['review_count']);
        self::assertEquals(['book' => 1400, 'register' => 700, 'difference' => 700, 'untracked' => true], $report['accounts'][196]);
    }

    private function company(): array
    {
        $supplier = $this->createSupplier('double_entry');
        $periods = $this->container->get(AccountingPeriodRepository::class);
        $period = $periods->create($supplier, 2098, '2098-01-01', '2098-12-31');
        $periods->create($supplier, 2099, '2099-01-01', '2099-12-31');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier, '2098-01-01');
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET accounting_enabled = 1, stock_method = 'A', stock_a_tax = 1 WHERE id = ?")->execute([$supplier]);
        $pdo->prepare("INSERT INTO stock_accounting_methods (supplier_id, starts_on, method) VALUES (?, '2098-01-01', 'A')")->execute([$supplier]);
        $warehouse = $this->warehouse($supplier);
        $item = $this->item($supplier, 'OP-ZASOBY');
        $this->receiveStock($supplier, $warehouse, $item, '10', 100, '2098-12-20');
        $this->container->get(PostingService::class)->postDocument($supplier, 'manual', null, [
            ['account_code' => '131', 'side' => 'debit', 'amount' => 1000],
            ['account_code' => '389', 'side' => 'credit', 'amount' => 1000],
        ], ['entry_date' => '2098-12-31', 'description' => 'Doložené pořízení', 'posted_by' => $this->userId]);
        $creation = $this->container->get(StockTaxRegister::class)->postAllowance($supplier, [
            'kind' => 'create', 'entry_date' => '2098-12-22', 'request_key' => '11111111-2222-4333-8444-555555555555',
            'stock_item_id' => $item, 'warehouse_id' => $warehouse, 'estimated_value' => '300',
            'reason' => 'Očekávaná prodejní cena po odečtu nákladů', 'evidence_ref' => 'CEN-01',
        ], $this->userId);
        return [$supplier, $warehouse, $item, $period, $creation];
    }

    private function report(int $supplier, string $date): array
    {
        $period = $this->container->get(AccountingPeriodRepository::class)->findForDate($supplier, $date);
        return $this->container->get(StockAccountingReconciliation::class)->report($supplier, $period, $date)['allowances'];
    }

    private function balanceSheet(int $supplier, string $date): array
    {
        $period = $this->container->get(AccountingPeriodRepository::class)->findForDate($supplier, $date);
        $sheet = $this->container->get(FinancialStatementService::class)->balanceSheet($supplier, (int) $period['id'], $date, 'full');
        $goods = array_column($sheet['assets'], null, 'row_code')['C.I.3.2.'];
        return [$goods['gross'], $goods['correction'], $goods['net']];
    }

    private function issue(int $supplier, int $warehouse, int $item, string $qty, string $date): array
    {
        $draft = $this->documents->create($supplier, [
            'doc_type' => 'issue', 'warehouse_id' => $warehouse, 'doc_date' => $date,
            'accounting_purpose' => 'sale', 'description' => 'Výdej k prodeji',
            'lines' => [['stock_item_id' => $item, 'qty' => $qty]],
        ], $this->userId);
        return $this->documents->post($supplier, (int) $draft['id'], $this->userId);
    }

    private function release(int $supplier, int $creation, int $issue, string $date, string $amount): void
    {
        $this->container->get(StockTaxRegister::class)->postAllowance($supplier, [
            'kind' => 'release', 'entry_date' => $date, 'request_key' => '12222222-2222-4333-8444-555555555555',
            'creation_id' => $creation, 'stock_document_id' => $issue, 'amount' => $amount,
            'reason' => 'Doložená aktualizace po prodeji', 'evidence_ref' => 'CEN-02',
        ], $this->userId);
    }
}
