<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Closing\ClosingService;
use MyInvoice\Service\Accounting\Closing\StockAccountingReconciliation;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Stock\StockAccountingMethodSettings;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockPurchaseMatchingService;
use MyInvoice\Service\Stock\Tax\StockTaxAssessmentService;
use MyInvoice\Service\Tax\Return\DppoReturnCalculator;
use MyInvoice\Service\Tax\Return\DppoReturnDataProvider;
use MyInvoice\Service\Tax\Return\DppoXmlBuilder;
use MyInvoice\Service\Tax\Return\DpfoReturnDataProvider;
use MyInvoice\Service\Tax\Return\NonDeductibleCostsService;
use MyInvoice\Service\Tax\Return\PreFinalizeCheckService;
use MyInvoice\Service\Tax\TaxConstants;
use MyInvoice\Service\Validation\XmlSchemaValidator;
use PHPUnit\Framework\Attributes\DataProvider;

final class StockDppoImpactTest extends StockTestCase
{
    private function assertDppo(int $supplier, int $year, int $profit, int $increase, int $base, int $tax): void
    {
        $data = $this->container->get(DppoReturnDataProvider::class)->gather($supplier, $year);
        self::assertSame((float) $profit, $data['vh']);
        self::assertSame((float) $increase, $data['non_deductible_costs']);
        $calc = (new DppoReturnCalculator())->compute($data, [], TaxConstants::forYear($year));
        $result = (new DppoXmlBuilder())->build([
            'id' => $supplier, 'company_name' => 'Zásoby s.r.o.', 'street' => 'Testovací 123',
            'city' => 'Praha', 'zip' => '100 00', 'country_iso2' => 'CZ', 'ic' => '12345678', 'dic' => 'CZ12345678',
            'taxpayer_type' => 'po', 'financial_office_code' => '451', 'cz_nace_code' => '62020',
            'opr_jmeno' => 'Jan', 'opr_prijmeni' => 'Vzor', 'opr_postaveni' => 'jednatel',
        ], $year, $calc);
        $validation = (new XmlSchemaValidator())->validate($result['xml'], 'dppdp9');
        self::assertSame('passed', $validation['status'], implode(' | ', $validation['errors']));
        $xml = new \SimpleXMLElement($result['xml']);
        foreach (['kc_ii10_10' => $profit, 'kc_ii50_40' => $increase, 'kc_dpp_a12' => $increase,
            'kc_ii200_200' => $base, 'kc_ii260_270' => intdiv($base, 1000) * 1000,
            'kc_ii280_290' => $tax, 'kc_ii_360' => $tax] as $attribute => $expected) {
            $values = $xml->xpath('//@' . $attribute);
            self::assertSame($expected, (int) (string) ($values[0] ?? 0), $attribute);
        }
        foreach ($data['suggestions']['addbacks'] as $suggestion) {
            self::assertTrue($suggestion['already_non_deductible'], 'Opakovaná nabídka do ř. 40 pro ' . $suggestion['account_code'] . ' / ' . $suggestion['amount']);
        }
    }

    private function company(bool $customAccount = false): array
    {
        $supplier = $this->createSupplier('double_entry');
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2025, '2025-01-01', '2025-12-31');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier, '2025-01-01');
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET accounting_enabled=1,stock_method='A',stock_a_tax=1,stock_a_settlements=1 WHERE id=?")->execute([$supplier]);
        $pdo->prepare("INSERT INTO stock_accounting_methods (supplier_id,starts_on,method) VALUES (?,'2025-01-01','A')")->execute([$supplier]);
        if ($customAccount) {
            $accounts = $this->container->get(\MyInvoice\Repository\ChartOfAccountsRepository::class);
            $account = $accounts->findByCode($supplier, '549', '2025-01-01');
            $accounts->setTaxDeductibility($supplier, (int) $account['id'], 'deductible', '2025-01-01');
        }
        $warehouse = $this->warehouse($supplier);
        $item = $this->item($supplier, 'DPPO-STOCK');
        $receipt = $this->receiveStock($supplier, $warehouse, $item, '10', 100, '2025-01-10');
        $draft = $this->documents->create($supplier, [
            'doc_type' => 'issue', 'warehouse_id' => $warehouse, 'doc_date' => '2025-01-12',
            'accounting_purpose' => 'shortage', 'description' => 'Inventura',
            'lines' => [['stock_item_id' => $item, 'qty' => '4']],
        ], $this->userId);
        $issue = $this->documents->post($supplier, (int) $draft['id'], $this->userId);
        $this->revenue($supplier, 2025);
        return [$supplier, $item, $receipt, $issue];
    }

    private function revenue(int $supplier, int $year, int $amount = 100010): int
    {
        return $this->container->get(PostingService::class)->postDocument($supplier, 'manual', null, [
            ['account_code' => '378', 'side' => 'debit', 'amount' => $amount],
            ['account_code' => '648', 'side' => 'credit', 'amount' => $amount],
        ], ['entry_date' => $year . '-01-20', 'posted_by' => $this->userId]);
    }

    public function testUnresolvedShortageCannotBeAddedBackTwice(): void
    {
        [$supplier] = $this->company();
        $this->assertDppo($supplier, 2025, 99610, 400, 100010, 21000);
    }

    public function testAnnualTaxPostingAndOpeningDoNotChangeTheAssessedLossOrReleaseAStock(): void
    {
        [$supplier, , , $issue] = $this->company(true);
        $this->approve($supplier, $issue, null);
        $periods = $this->container->get(AccountingPeriodRepository::class);
        $period = $periods->findByYear($supplier, 2025);
        $id = (int) $period['id'];
        $closing = $this->container->get(ClosingService::class);
        $version = static fn (): int => (int) $periods->findById($supplier, $id)['row_version'];
        $meta = ['user_id' => $this->userId, 'posted_by' => $this->userId];
        $this->container->get(PostingService::class)->postDocument($supplier, 'manual', null, [
            ['account_code' => '131', 'side' => 'debit', 'amount' => 1000],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 1000],
        ], ['entry_date' => '2025-01-10', 'description' => 'Pořízení zboží', 'posted' => true] + $meta);
        $this->assertDppo($supplier, 2025, 99610, 400, 100010, 21000);
        $state = $closing->state($supplier, $id);
        self::assertSame(0, $state['stock_acquisition_precheck']['tax_pending']);
        self::assertSame([], $state['stock_acquisition_precheck']['pending']);
        $closing->start($supplier, $id, $version(), $meta);
        $closing->runPrecheck($supplier, $id, $version(), $meta);
        $closing->confirmStep($supplier, $id, 'depreciation', 'skipped', null, $version(), $meta);
        $closing->runFxRevaluation($supplier, $id, [], $version(), $meta);
        foreach (['estimates', 'deferrals', 'provisions'] as $step) {
            $closing->confirmStep($supplier, $id, $step, 'skipped', null, $version(), $meta);
        }
        $stock = $closing->runStockValuation($supplier, $id, $version(), $meta, 'Ruční předpis pořízení zboží');
        self::assertEquals(600, $stock['rows']['goods']['stock']);
        self::assertSame([], $stock['entry_ids']);
        $tax = $closing->incomeTaxPreview($supplier, $id)['suggested_amount'];
        self::assertEquals(21000, $tax);
        $closing->runIncomeTax($supplier, $id, $tax, $version(), $meta);
        $items = [];
        foreach ($closing->inventoryPreview($supplier, $id)['rows'] as $row) {
            $items[$row['account_id']] = ['counted_balance' => (float) $row['book_balance'], 'resolution' => 'resolved', 'note' => null];
        }
        $closing->saveInventory($supplier, $id, $version(), ['complete' => true], $items, $meta);
        $closing->closeBooks($supplier, $id, $version(), $meta);
        $opening = $closing->openNext($supplier, $id, $version(), $meta);
        self::assertNull($opening['stock_release_entry_id']);
        $next = $periods->findByYear($supplier, 2026);
        $check = $this->container->get(StockAccountingReconciliation::class)->report($supplier, $next, '2026-01-01');
        self::assertTrue($check['ok']);
        self::assertEquals(600, $check['rows']['goods']['book']);
        $this->assertDppo($supplier, 2025, 99610, 400, 100010, 21000);
    }

    public function testWithoutStockTaxModuleOnlyAccountDeductibilityCounts(): void
    {
        [$supplier, $item] = $this->company();
        $this->db->pdo()->prepare('UPDATE supplier SET stock_a_tax = 0 WHERE id = ?')->execute([$supplier]);
        $warehouse = (int) $this->db->pdo()->query('SELECT id FROM warehouses WHERE supplier_id = ' . $supplier)->fetchColumn();
        $draft = $this->documents->create($supplier, [
            'doc_type' => 'issue', 'warehouse_id' => $warehouse, 'doc_date' => '2025-01-13',
            'accounting_purpose' => 'normal_loss', 'description' => 'Přirozený úbytek',
            'lines' => [['stock_item_id' => $item, 'qty' => '2']],
        ], $this->userId);
        $this->documents->post($supplier, (int) $draft['id'], $this->userId);
        $data = $this->container->get(DppoReturnDataProvider::class)->gather($supplier, 2025);
        self::assertSame(400.0, $data['non_deductible_costs']);
    }

    public function testTaxOptionFollowsFiscalPeriodsAndCannotRewriteFiledYear(): void
    {
        [$supplier, $item, $receipt] = $this->company(true);
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE supplier SET stock_a_tax=0 WHERE id=?')->execute([$supplier]);
        $periods = $this->container->get(AccountingPeriodRepository::class);
        $periods->create($supplier, 2026, '2026-07-01', '2027-06-30');
        $periods->create($supplier, 2027, '2027-07-01', '2028-06-30');
        $periods->create($supplier, 2028, '2028-07-01', '2029-06-30');
        $pdo->prepare("INSERT INTO tax_submissions (supplier_id,form_code,period_year,xml_content,xml_size_bytes,xml_sha256,validation_status,status)
            VALUES (?,'dppdp9',2025,'<x/>',4,REPEAT('a',64),'skipped','submitted')")->execute([$supplier]);

        $settings = $this->container->get(StockAccountingMethodSettings::class);
        $initial = $settings->state($supplier);
        $on = array_replace($initial['features'], ['tax' => true]);
        try {
            $settings->configure($supplier, '2025-01-01', 'A', $initial['revision'], $this->userId, $on);
            self::fail('Přepínač nesmí změnit obsah podaného přiznání.');
        } catch (StockException $error) {
            self::assertSame('stock_method_tax_period_locked', $error->errorCode);
        }
        $dppo = $this->container->get(DppoReturnDataProvider::class);
        $dpfo = $this->container->get(DpfoReturnDataProvider::class);
        self::assertSame(0.0, $dppo->gather($supplier, 2025)['non_deductible_costs']);
        self::assertSame(99610.0, $dpfo->gather($supplier, 2025)['s7_base']);

        $state = $settings->configure($supplier, '2026-07-01', 'A', $initial['revision'], $this->userId, $on);
        $state = $settings->configure($supplier, '2027-07-01', 'A', $state['revision'], $this->userId, $initial['features']);
        $state = $settings->configure($supplier, '2028-07-01', 'A', $state['revision'], $this->userId, $on);
        self::assertSame([false, true, false, true], array_column($state['open_periods'], 'tax'));
        $pdo->prepare('UPDATE supplier SET stock_a_tax=1 WHERE id=?')->execute([$supplier]);
        $warehouse = (int) $receipt['warehouse_id'];
        foreach (['2027-01-03', '2027-07-03', '2028-07-03'] as $date) {
            $draft = $this->documents->create($supplier, [
                'doc_type' => 'issue', 'warehouse_id' => $warehouse, 'doc_date' => $date, 'accounting_purpose' => 'shortage',
                'description' => 'Manko v účetním období',
                'lines' => [['stock_item_id' => $item, 'qty' => '1']],
            ], $this->userId);
            $this->documents->post($supplier, (int) $draft['id'], $this->userId);
        }
        foreach ([2025 => [0.0, 400.0], 2026 => [100.0, null], 2027 => [0.0, 100.0], 2028 => [100.0, null]] as $year => [$increase, $suggested]) {
            $data = $dppo->gather($supplier, $year);
            self::assertSame($increase, $data['non_deductible_costs'], (string) $year);
            $rows = array_column($data['suggestions']['addbacks'], 'amount', 'account_code');
            self::assertSame($suggested, $rows['549'] ?? null, (string) $year);
        }
        self::assertSame(99610.0, $dpfo->gather($supplier, 2025)['s7_base']);
        self::assertSame(100.0, $dpfo->gather($supplier, 2027)['s7_expenses']);
        $state = $settings->state($supplier);
        $pdo->prepare("INSERT INTO tax_submissions (supplier_id,form_code,period_year,xml_content,xml_size_bytes,xml_sha256,validation_status,status)
            VALUES (?,'dpfdp7',2027,'<x/>',4,REPEAT('b',64),'skipped','submitted')")->execute([$supplier]);
        try {
            $settings->configure($supplier, '2026-07-01', 'A', $state['revision'], $this->userId, $initial['features']);
            self::fail('Přiznání DPFO za kalendářní rok 2027 zahrnuje i část hospodářského roku začínajícího v roce 2026.');
        } catch (StockException $error) {
            self::assertSame('stock_method_tax_period_locked', $error->errorCode);
        }
    }

    public function testRecoveryUsesLaterPricingOnceAndShrinksAfterPriceReduction(): void
    {
        [$supplier, $item, $receipt, $issue] = $this->company();
        $this->approve($supplier, $issue, null);
        $periods = $this->container->get(AccountingPeriodRepository::class);
        $periods->create($supplier, 2026, '2026-01-01', '2026-12-31');
        $pdo = $this->db->pdo();
        $lookup = $pdo->prepare('SELECT id FROM stock_tax_assessments WHERE supplier_id=? AND stock_document_id=?');
        $lookup->execute([$supplier, $issue['id']]);
        $assessment = (int) $lookup->fetchColumn();
        [$invoice, $match] = $this->adjust($supplier, $item, $receipt, 2026, 120);
        $post = $this->container->get(PostingService::class);
        $tax = $this->container->get(StockTaxAssessmentService::class);
        $approve = function (string $date, int $amount) use ($post, $tax, $supplier, $assessment): int {
            $entry = $post->postDocument($supplier, 'manual', null, [
                ['account_code' => '378', 'side' => 'debit', 'amount' => $amount],
                ['account_code' => '648', 'side' => 'credit', 'amount' => $amount],
            ], ['entry_date' => $date, 'posted_by' => $this->userId]);
            return $tax->approveRecovery($supplier, $assessment, [
                'recovery_on' => $date, 'journal_entry_id' => $entry, 'prior_excluded_amount' => '480', 'evidence_ref' => 'Náklady 400 + 80',
            ], $this->userId);
        };
        $approve('2026-02-02', 450);
        $approve('2026-02-03', 100);
        $costs = $this->container->get(NonDeductibleCostsService::class);
        self::assertSame([450.0, 30.0], array_column($costs->stockRecoveryAdjustments($supplier, '2026-01-01', '2026-12-31'), 'amount'));
        $dppo = $this->container->get(DppoReturnDataProvider::class);
        $calc = (new DppoReturnCalculator())->compute($dppo->gather($supplier, 2026), [], TaxConstants::forYear(2026));
        $lines = array_column($calc['lines'], 'value', 'line');
        self::assertSame(80.0, $lines[40]);
        self::assertSame(480.0, $lines[140]);
        self::assertSame(70.0, $lines[200]);
        $dpfo = $this->container->get(DpfoReturnDataProvider::class)->gather($supplier, 2026);
        self::assertSame(480.0, $dpfo['s7_decrease']);
        self::assertSame(70.0, $dpfo['s7_base']);
        try {
            $approve('2026-02-04', 1);
            self::fail('Tentýž nedaňový náklad nelze uplatnit podruhé.');
        } catch (StockException $error) {
            self::assertSame('stock_tax_recovery_limit_exceeded', $error->errorCode);
        }
        $this->container->get(StockPurchaseMatchingService::class)->unlink($supplier, $invoice, $match, $this->userId, '2026-02-10');
        self::assertSame([400.0], array_column($costs->stockRecoveryAdjustments($supplier, '2026-01-01', '2026-12-31'), 'amount'));
        self::assertSame(400.0, $costs->sum($supplier, '2025-01-01', '2025-12-31'));
        self::assertSame(0.0, $costs->sum($supplier, '2026-01-01', '2026-12-31'));

        $periods->create($supplier, 2027, '2027-01-01', '2027-12-31');
        $this->adjust($supplier, $item, $receipt, 2027, 80);
        self::assertSame([400.0], array_column($costs->stockRecoveryAdjustments($supplier, '2026-01-01', '2026-12-31'), 'amount'));
        self::assertSame(1, $costs->stockRecoveryPriorPeriodConflicts($supplier, '2027-01-01', '2027-12-31'));
    }

    public function testLaterPromotionalGiftRevaluationFlagsOriginalPeriod(): void
    {
        [$supplier, $item, $receipt] = $this->company();
        $draft = $this->documents->create($supplier, [
            'doc_type' => 'issue', 'warehouse_id' => (int) $receipt['warehouse_id'], 'doc_date' => '2025-01-15',
            'accounting_purpose' => 'donation', 'description' => 'Reklamní předmět',
            'lines' => [['stock_item_id' => $item, 'qty' => '1']],
        ], $this->userId);
        $issue = $this->documents->post($supplier, (int) $draft['id'], $this->userId);
        $this->container->get(StockTaxAssessmentService::class)->approve($supplier, (int) $issue['id'], [
            'accounting_revision' => (int) $issue['accounting_revision'], 'income_treatment' => 'promotional_gift',
            'gift_requirements_confirmed' => true, 'reason' => 'Doložený reklamní předmět', 'evidence_ref' => 'RP-01',
            'vat_treatment' => 'not_applicable', 'gift_vat_basis' => 'no_deduction', 'gift_vat_ref' => 'SK-01',
        ], $this->userId);
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2026, '2026-01-01', '2026-12-31');
        $checks = $this->container->get(PreFinalizeCheckService::class);
        $dppo = $this->container->get(DppoReturnDataProvider::class);
        $warning = static function () use ($checks, $dppo, $supplier): ?array {
            $data = $dppo->gather($supplier, 2026);
            $result = $checks->run($supplier, 2026, 'po', [], ['podklady' => $data, 'result' => [], 'warnings' => []]);
            return array_column($result['checks'], null, 'key')['stock_tax_gift_prior_period'] ?? null;
        };
        self::assertNull($warning());
        [$invoice, $match] = $this->adjust($supplier, $item, $receipt, 2026, 620);
        self::assertSame(1, $warning()['value'] ?? null);
        self::assertSame(400.0, $dppo->gather($supplier, 2025)['non_deductible_costs']);
        self::assertSame(2600.0, $dppo->gather($supplier, 2026)['non_deductible_costs']);
        $this->container->get(StockPurchaseMatchingService::class)->unlink($supplier, $invoice, $match, $this->userId, '2026-02-10');
        self::assertNull($warning());
    }

    public function testDatedAdjustmentSuggestsOnlyThePartOutsideStockTaxModule(): void
    {
        [$supplier, $item, $receipt] = $this->company(true);
        $this->db->pdo()->prepare('UPDATE supplier SET stock_a_tax=0 WHERE id=?')->execute([$supplier]);
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2026, '2026-01-01', '2026-12-31');
        $settings = $this->container->get(StockAccountingMethodSettings::class);
        $initial = $settings->state($supplier);
        $settings->configure($supplier, '2026-01-01', 'A', $initial['revision'], $this->userId, array_replace($initial['features'], ['tax' => true]));
        $draft = $this->documents->create($supplier, [
            'doc_type' => 'issue', 'warehouse_id' => (int) $receipt['warehouse_id'], 'doc_date' => '2026-01-13',
            'accounting_purpose' => 'shortage', 'description' => 'Manko se zapnutým posouzením',
            'lines' => [['stock_item_id' => $item, 'qty' => '2']],
        ], $this->userId);
        $this->documents->post($supplier, (int) $draft['id'], $this->userId);
        $this->adjust($supplier, $item, $receipt, 2026, 120);
        $data = $this->container->get(DppoReturnDataProvider::class)->gather($supplier, 2026);
        self::assertSame(240.0, $data['non_deductible_costs']);
        $suggestions = array_column($data['suggestions']['addbacks'], null, 'account_code');
        self::assertSame(80.0, $suggestions['549']['amount'] ?? null);
        self::assertFalse($suggestions['549']['already_non_deductible']);
    }

    public static function vatAccounts(): array
    {
        return [['501.900', false], ['549', true]];
    }

    #[DataProvider('vatAccounts')]
    public function testShortageAndVatCrossThousandBoundary(string $account, bool $custom): void
    {
        [$supplier, $item, , $issue] = $this->company($custom);
        $id = $this->purchaseInvoice($supplier, $this->client($supplier), ['issue_date' => '2025-01-10', 'due_date' => '2025-01-25']);
        $line = $this->purchaseInvoiceItem($id, $item, '10', 100);
        $this->db->pdo()->prepare("UPDATE purchase_invoice_items SET vat_classification_code='40' WHERE id=?")->execute([$line]);
        $this->container->get(StockTaxAssessmentService::class)->approve($supplier, (int) $issue['id'], [
            'accounting_revision' => (int) $issue['accounting_revision'], 'income_treatment' => 'nondeductible',
            'vat_treatment' => 'section77', 'vat_expense_account' => $account,
            'vat_on' => '2025-02-04', 'vat_date_reason' => 'Manko bylo potvrzeno po kontrole druhého skladu.', 'reason' => 'Manko', 'evidence_ref' => 'D-01',
            'vat_sources' => [['purchase_invoice_item_id' => $line, 'invoice_qty' => '4', 'stock_qty' => '4',
                'claimed_vat' => '84', 'deduction_until' => '2027-12-31', 'evidence_ref' => 'PF-01']],
            'protocol' => ['cause' => 'Manko', 'procedure' => 'Přepočet', 'place' => 'Sklad', 'disposition' => 'Vyřazení',
                'responsible_person' => 'Jan Vzor', 'evidence_ref' => 'INV-01', 'performed_on' => '2025-01-12', 'time' => '09:45'],
        ], $this->userId);
        $this->assertDppo($supplier, 2025, 99526, 484, 100010, 21000);
    }

    public static function compensations(): array
    {
        return [
            'náhrada kryje zásobu i DPH' => [484, null, 0.0],
            'náhrada kryje jen zásobu' => [400, false, 84.0],
        ];
    }

    #[DataProvider('compensations')]
    public function testVatOfCompensatedShortageFollowsCompensationCoverage(int $compensation, ?bool $deductible, float $increase): void
    {
        [$supplier, $item, , $issue] = $this->company();
        $id = $this->purchaseInvoice($supplier, $this->client($supplier), ['issue_date' => '2025-01-10', 'due_date' => '2025-01-25']);
        $line = $this->purchaseInvoiceItem($id, $item, '10', 100);
        $this->db->pdo()->prepare("UPDATE purchase_invoice_items SET vat_classification_code='40' WHERE id=?")->execute([$line]);
        $this->container->get(StockTaxAssessmentService::class)->approve($supplier, (int) $issue['id'], [
            'accounting_revision' => (int) $issue['accounting_revision'], 'income_treatment' => 'compensated',
            'compensation_entry_id' => $this->revenue($supplier, 2025, $compensation),
            'vat_treatment' => 'section77', 'vat_expense_account' => '549',
            ...($deductible === null ? [] : ['vat_expense_deductible' => $deductible, 'vat_expense_basis' => 'Náhrada nekryje DPH']),
            'vat_on' => '2025-02-04', 'vat_date_reason' => 'Manko bylo potvrzeno po kontrole druhého skladu.', 'reason' => 'Manko uhrazené odpovědnou osobou', 'evidence_ref' => 'D-02',
            'vat_sources' => [['purchase_invoice_item_id' => $line, 'invoice_qty' => '4', 'stock_qty' => '4',
                'claimed_vat' => '84', 'deduction_until' => '2027-12-31', 'evidence_ref' => 'PF-02']],
            'protocol' => ['cause' => 'Manko', 'procedure' => 'Přepočet', 'place' => 'Sklad', 'disposition' => 'Náhrada',
                'responsible_person' => 'Jan Vzor', 'evidence_ref' => 'INV-02', 'performed_on' => '2025-01-12', 'time' => '09:45'],
        ], $this->userId);
        $data = $this->container->get(DppoReturnDataProvider::class)->gather($supplier, 2025);
        self::assertSame($increase, $data['non_deductible_costs']);
    }

    public function testVatOfPartlyCompensatedShortageNeedsExplicitDecision(): void
    {
        [$supplier, $item, , $issue] = $this->company();
        $id = $this->purchaseInvoice($supplier, $this->client($supplier), ['issue_date' => '2025-01-10', 'due_date' => '2025-01-25']);
        $line = $this->purchaseInvoiceItem($id, $item, '10', 100);
        $this->db->pdo()->prepare("UPDATE purchase_invoice_items SET vat_classification_code='40' WHERE id=?")->execute([$line]);
        try {
            $this->container->get(StockTaxAssessmentService::class)->approve($supplier, (int) $issue['id'], [
                'accounting_revision' => (int) $issue['accounting_revision'], 'income_treatment' => 'compensated',
                'compensation_entry_id' => $this->revenue($supplier, 2025, 400),
                'vat_treatment' => 'section77', 'vat_expense_account' => '549',
                'vat_on' => '2025-02-04', 'vat_date_reason' => 'Manko bylo potvrzeno po kontrole druhého skladu.', 'reason' => 'Manko uhrazené odpovědnou osobou', 'evidence_ref' => 'D-03',
                'vat_sources' => [['purchase_invoice_item_id' => $line, 'invoice_qty' => '4', 'stock_qty' => '4',
                    'claimed_vat' => '84', 'deduction_until' => '2027-12-31', 'evidence_ref' => 'PF-03']],
                'protocol' => ['cause' => 'Manko', 'procedure' => 'Přepočet', 'place' => 'Sklad', 'disposition' => 'Náhrada',
                    'responsible_person' => 'Jan Vzor', 'evidence_ref' => 'INV-03', 'performed_on' => '2025-01-12', 'time' => '09:45'],
            ], $this->userId);
            self::fail('Náhrada bez DPH nesmí sama rozhodnout o uznatelnosti nákladu z vyrovnání DPH.');
        } catch (StockException $error) {
            self::assertSame('stock_tax_vat_expense_decision', $error->errorCode);
        }
    }

    public static function prices(): array
    {
        return [
            'zdražení' => [120, 99880, 130, 100010],
            'sleva pod hodnotu náhrady' => [80, 100040, 0, 100040],
        ];
    }

    #[DataProvider('prices')]
    public function testCompensatedShortageAfterAdjustmentAndReversal(int $price, int $profit, int $increase, int $base): void
    {
        [$supplier, $item, $receipt, $issue] = $this->company();
        $this->approve($supplier, $issue, $this->revenue($supplier, 2025, 350));
        $this->assertDppo($supplier, 2025, 99960, 50, 100010, 21000);
        [$invoice, $match] = $this->adjust($supplier, $item, $receipt, 2025, $price);
        $this->assertDppo($supplier, 2025, $profit, $increase, $base, 21000);
        $this->container->get(StockPurchaseMatchingService::class)->unlink($supplier, $invoice, $match, $this->userId, '2025-02-04');
        $this->assertDppo($supplier, 2025, 99960, 50, 100010, 21000);
    }

    public function testTaxDecisionOverridesDefaultAccountAndSuggestions(): void
    {
        [$supplier, $item, $receipt, $issue] = $this->company(true);
        $this->approve($supplier, $issue, $this->revenue($supplier, 2025, 350));
        $this->adjust($supplier, $item, $receipt, 2025, 120);
        $this->assertDppo($supplier, 2025, 99880, 130, 100010, 21000);
    }

    public function testUnresolvedShortageOnDeductibleAccountIsNotSuggestedAgain(): void
    {
        [$supplier] = $this->company(true);
        $this->assertDppo($supplier, 2025, 99610, 400, 100010, 21000);
    }

    public function testCustomAccountStillOffersUnrelatedManualExpense(): void
    {
        [$supplier] = $this->company(true);
        $this->container->get(PostingService::class)->postDocument($supplier, 'manual', null, [
            ['account_code' => '549', 'side' => 'debit', 'amount' => 27],
            ['account_code' => '379', 'side' => 'credit', 'amount' => 27],
        ], ['entry_date' => '2025-01-15', 'posted_by' => $this->userId]);
        $data = $this->container->get(DppoReturnDataProvider::class)->gather($supplier, 2025);
        self::assertSame(400.0, $data['non_deductible_costs']);
        $suggestions = array_column($data['suggestions']['addbacks'], null, 'account_code');
        self::assertSame(27.0, $suggestions['549']['amount']);
        self::assertFalse($suggestions['549']['already_non_deductible']);
    }

    public function testLaterYearExpenseDoesNotChangeOriginalReturn(): void
    {
        [$supplier, $item, $receipt, $issue] = $this->company();
        $this->approve($supplier, $issue, null);
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2026, '2026-01-01', '2026-12-31');
        $this->revenue($supplier, 2026);
        $this->adjust($supplier, $item, $receipt, 2026, 120);
        $this->assertDppo($supplier, 2025, 99610, 400, 100010, 21000);
        $this->assertDppo($supplier, 2026, 99930, 80, 100010, 21000);
    }

    private function approve(int $supplier, array $issue, ?int $compensation): void
    {
        $this->container->get(StockTaxAssessmentService::class)->approve($supplier, (int) $issue['id'], [
            'accounting_revision' => (int) $issue['accounting_revision'],
            'income_treatment' => $compensation === null ? 'nondeductible' : 'compensated',
            'compensation_entry_id' => $compensation, 'reason' => 'Manko', 'evidence_ref' => 'INV-01', 'vat_treatment' => 'not_applicable',
            'protocol' => ['cause' => 'Manko', 'procedure' => 'Přepočet', 'place' => 'Sklad', 'disposition' => 'Vyřazení',
                'responsible_person' => 'Jan Vzor', 'evidence_ref' => 'INV-01', 'performed_on' => '2025-01-12', 'time' => '09:45'],
        ], $this->userId);
    }

    private function adjust(int $supplier, int $item, array $receipt, int $year, int $price): array
    {
        $date = $year . '-02-01';
        $invoice = $this->purchaseInvoice($supplier, $this->client($supplier), ['issue_date' => $date, 'due_date' => $year . '-02-21']);
        $invoiceItem = $this->purchaseInvoiceItem($invoice, $item, '10', $price);
        $this->db->pdo()->prepare("UPDATE purchase_invoices p JOIN purchase_invoice_items i ON i.purchase_invoice_id=p.id
            SET p.total_without_vat=i.total_without_vat,p.total_vat=i.total_vat,p.total_with_vat=i.total_with_vat WHERE p.supplier_id=? AND p.id=?")->execute([$supplier, $invoice]);
        $post = $this->container->get(PostingService::class);
        $post->postDocument($supplier, 'purchase_invoice', $invoice, $post->buildFromPurchaseInvoice($supplier, $invoice),
            ['entry_date' => $date, 'posted_by' => $this->userId]);
        $matching = $this->container->get(StockPurchaseMatchingService::class);
        $receiptId = (int) $receipt['lines'][0]['id'];
        $key = sprintf('c2613412-12ab-00ef-aaaa-12345678%04d', $year);
        try {
            $matching->create($supplier, $invoice, $invoiceItem, $receiptId, '10', false, $key, $this->userId, correctionDate: $date);
            self::fail('Párování vyžaduje potvrzený dopad.');
        } catch (StockException $error) {
            self::assertSame('stock_match_price_difference', $error->errorCode);
            $match = $matching->create($supplier, $invoice, $invoiceItem, $receiptId, '10', true, $key, $this->userId,
                $error->details['difference'], $error->details['expected_impact'], $date);
            return [$invoice, (int) $match['id']];
        }
    }
}
