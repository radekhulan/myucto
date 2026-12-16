<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\Statement504DataRepository;
use MyInvoice\Service\Accounting\Dimension\DimensionException;
use MyInvoice\Service\Accounting\Dimension\DimensionImplicationService;
use MyInvoice\Service\Accounting\Dimension\DimensionRuleService;
use MyInvoice\Service\Accounting\Dimension\DimensionService;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Spolek účtující podle vyhlášky 504 bez systémových dimenzí: založení dimenzí,
 * implikace Středisko → Činnost a zaúčtování přijatého dokladu i mezd. Činnost se
 * doplní s původem `derived` (u rozpadu střediska 50 : 50 ve stejném poměru) a výkaz
 * zisku a ztráty 504 spočítá bez chyby „Zařazení činnosti … chybí". Syntetická data, rok 2025.
 */
#[Group('integration')]
final class NonprofitActivityImplicationTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private PDO $pdo;
    private PostingService $posting;
    private DimensionService $dimensions;
    private DimensionImplicationService $implications;
    private DimensionRuleService $rules;
    private int $supplier;
    private int $actor;
    private int $centerType;
    private int $hc;
    private int $vc;

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $this->pdo = $this->db->pdo();
        self::assertStringEndsWith('_test', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->posting = $container->get(PostingService::class);
        $this->dimensions = $container->get(DimensionService::class);
        $this->implications = $container->get(DimensionImplicationService::class);
        $this->rules = $container->get(DimensionRuleService::class);
        $this->pdo->beginTransaction();
        $seed = (int) $this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        $this->actor = (int) $this->pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $this->supplier = $this->createIsolatedSupplier($this->pdo, $seed);
        $this->pdo->prepare("UPDATE supplier SET accounting_mode='double_entry',taxpayer_type='po',supplier_group_id=NULL WHERE id=?")->execute([$this->supplier]);
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id,effective_from,accounting_framework) VALUES(?,'2025-01-01','cz_504')")
            ->execute([$this->supplier]);
        (new AccountingPeriodRepository($this->db))->create($this->supplier, 2025, '2025-01-01', '2025-12-31');
        foreach (['221' => 'asset', '321' => 'liability', '331' => 'liability', '336' => 'liability', '501' => 'expense', '521' => 'expense', '524' => 'expense', '602' => 'revenue'] as $code => $type) {
            $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
                ->execute([$this->supplier, (string) $code, 'Syntetický účet ' . $code, $type]);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    public function testEnsureImplicationsAndPostingFillActivityForPurchaseAndPayroll(): void
    {
        $status = $this->dimensions->systemStatus($this->supplier);
        self::assertTrue($status['framework_504']);
        self::assertSame(array_keys(SystemDimensionCatalog::DEFINITIONS), $status['missing'], 'Výchozí stav: firma 504 bez systémových dimenzí.');
        $catalog = $this->dimensions->ensureSystemDimensions($this->supplier, $this->actor);
        self::assertSame([], $this->dimensions->systemStatus($this->supplier)['missing']);
        self::assertSame($catalog, $this->dimensions->ensureSystemDimensions($this->supplier, $this->actor), 'Založení je idempotentní.');
        $main = $catalog['activity']['values']['main'];
        $economic = $catalog['activity']['values']['economic'];
        $this->centers();

        // Bez implikace mzdy se střediskem neprojdou: Činnost je u 504 povinná i pro mzdy.
        try {
            $this->payroll(2, ['521' => [$this->centerType => $this->hc]]);
            self::fail('Mzdový řádek bez Činnosti se nesmí zaúčtovat.');
        } catch (PostingException|DimensionException $e) {
            self::assertStringContainsString('Činnost', $e->getMessage());
        }

        self::assertSame(['before' => null, 'after' => $main, 'target_type_id' => $catalog['activity']['id']], $this->implications->set($this->supplier, $this->hc, $main, $this->actor));
        $this->implications->set($this->supplier, $this->vc, $economic, $this->actor);
        self::assertCount(2, $this->implications->list($this->supplier));
        try {
            $this->implications->set($this->supplier, $this->hc, $catalog['tax_regime']['values']['subject'], $this->actor);
            self::fail('Cílem implikace smí být jen hlavní nebo hospodářská činnost.');
        } catch (DimensionException $e) {
            self::assertSame('invalid_dimension', $e->errorCode);
        }

        $single = $this->purchase('PF-1', 1000.0, [$this->centerType => $this->vc]);
        $line = $this->activityOf($single, '501');
        self::assertSame([$economic, 'derived', 'implication:' . $this->vc], [$line['value'], $line['origin'], $line['ref']]);
        self::assertNull($this->activityOf($single, '321')['value'], 'Saldokonto Činnost nedostane.');

        $split = $this->purchase('PF-2', 800.0, [], [$this->centerType => [$this->hc => 0.5, $this->vc => 0.5]]);
        self::assertSame([$main => 0.5, $economic => 0.5], $this->activitySplit($split, '501'));
        self::assertSame(['derived'], $this->splitOrigins($split, $catalog['activity']['id']));

        // Mzdy: řádek s firemní hodnotou střediska i řádek jen s textovým střediskem.
        $payroll = $this->payroll(3, ['521' => [$this->centerType => $this->hc]], ['524' => 'HC']);
        self::assertSame($main, $this->activityOf($payroll, '521')['value']);
        self::assertSame([$main, 'derived'], [$this->activityOf($payroll, '524')['value'], $this->activityOf($payroll, '524')['origin']]);

        $rows = (new Statement504DataRepository($this->db, new \MyInvoice\Repository\LedgerReportRepository($this->db)))
            ->profitLines($this->supplier, '2025-01-01', '2025-12-31');
        self::assertNotEmpty($rows, 'Výkaz 504 spočítá bez chyby chybějící Činnosti.');
    }

    /** Mzdy: hodnota z karty > implikace > výchozí hodnota pravidla podle účtu. */
    public function testPayrollTakesRuleDefaultOnlyWhereCardAndImplicationGiveNothing(): void
    {
        $catalog = $this->dimensions->ensureSystemDimensions($this->supplier, $this->actor);
        $activityType = $catalog['activity']['id'];
        $main = $catalog['activity']['values']['main'];
        $economic = $catalog['activity']['values']['economic'];
        $this->centers();
        $this->implications->set($this->supplier, $this->hc, $main, $this->actor);
        $this->rules->create($this->supplier, [
            'dimension_type_id' => $activityType,
            'account_mask' => '52',
            'enforcement' => 'none',
            'default_value_id' => $economic,
        ]);

        $revision = $this->payrollContext(5);
        $entry = $this->posting->postDocument($this->supplier, 'payroll', $revision, [
            ['account_code' => '521', 'side' => 'debit', 'amount' => 30000.0, 'dimensions' => [$this->centerType => $this->hc]],
            ['account_code' => '524', 'side' => 'debit', 'amount' => 10140.0],
            ['account_code' => '501', 'side' => 'debit', 'amount' => 500.0, 'dimensions' => [$activityType => $main]],
            ['account_code' => '331', 'side' => 'credit', 'amount' => 40640.0],
        ], [
            'entry_date' => '2025-05-28',
            'document_no' => 'MZ-202505-R1',
            'description' => 'Syntetický mzdový předpis',
            'posted' => true,
            'posted_by' => $this->actor,
            'user_id' => $this->actor,
        ]);

        self::assertSame($main, $this->activityOf($entry, '521')['value'], 'Implikace ze střediska má přednost před pravidlem.');
        self::assertSame($economic, $this->activityOf($entry, '524')['value'], 'Řádek bez dimenze dostane výchozí hodnotu pravidla.');
        self::assertSame($main, $this->activityOf($entry, '501')['value'], 'Hodnota z mezd má přednost.');
        self::assertNull($this->activityOf($entry, '331')['value']);

        $insurance = $this->posting->postDocument($this->supplier, 'payroll_accident_insurance', 990001, [
            ['account_code' => '524', 'side' => 'debit', 'amount' => 420.0],
            ['account_code' => '336', 'side' => 'credit', 'amount' => 420.0],
        ], ['entry_date' => '2025-06-30', 'posted' => true, 'posted_by' => $this->actor, 'user_id' => $this->actor]);
        self::assertSame($economic, $this->activityOf($insurance, '524')['value'], 'Zákonné pojištění dostane výchozí hodnotu pravidla.');
    }

    public function testConflictingOrIncompleteImplicationsAreNotApplied(): void
    {
        $catalog = $this->dimensions->ensureSystemDimensions($this->supplier, $this->actor);
        $this->centers();
        $this->implications->set($this->supplier, $this->hc, $catalog['activity']['values']['main'], $this->actor);
        $map = $this->implications->map($this->supplier);

        $line = ['account_code' => '501', 'dimension_splits' => [$this->centerType => [$this->hc => 0.5, $this->vc => 0.5]]];
        self::assertNull(DimensionImplicationService::derive($line, $map), 'Rozpad s hodnotou bez implikace se nepoužije.');
        $balance = ['account_id' => 321, 'dimensions' => [$this->centerType => $this->hc]];
        self::assertSame([$balance], DimensionImplicationService::applyWithCodes([$balance], $map, [321 => '321']), 'Rozvahový účet Činnost nedostane.');
        $explicit = ['account_code' => '501', 'dimensions' => [$this->centerType => $this->hc, $catalog['activity']['id'] => $catalog['activity']['values']['economic']]];
        self::assertNull(DimensionImplicationService::derive($explicit, $map), 'Výslovná Činnost má přednost.');
        $derived = DimensionImplicationService::derive(['account_code' => '501', 'dimensions' => [$this->centerType => $this->hc]], $map);
        self::assertSame($catalog['activity']['values']['main'], $derived['dimensions'][$catalog['activity']['id']]);
    }

    private function centers(): void
    {
        $this->pdo->prepare('UPDATE supplier SET dimensions_enabled=1 WHERE id=?')->execute([$this->supplier]);
        $this->centerType = $this->dimensions->ensureDefaultTypes($this->supplier, ['stredisko'])['cost_center'];
        $this->hc = (int) $this->dimensions->createValue($this->supplier, $this->centerType, ['code' => 'HC', 'name' => 'Hlavní činnost'], $this->actor)['id'];
        $this->vc = (int) $this->dimensions->createValue($this->supplier, $this->centerType, ['code' => 'VC', 'name' => 'Vedlejší činnost'], $this->actor)['id'];
    }

    /**
     * @param array<int,int> $header
     * @param array<int,array<int,float>> $splits
     */
    private function purchase(string $number, float $total, array $header, array $splits = []): int
    {
        $currencyId = (int) $this->pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn();
        $countryId = (int) $this->pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn();
        $this->pdo->prepare(
            'INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, dic, main_email,
                                  language, currency_default_id, is_customer, is_vendor)
             VALUES (?, ?, "Test 1", "Praha", "11000", ?, "CZ12345678", "dodavatel@example.invalid", "cs", ?, 0, 1)'
        )->execute([$this->supplier, 'Dodavatel ' . $number, $countryId, $currencyId]);
        $vendorId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO purchase_invoices
                (supplier_id, vendor_id, vendor_invoice_number, document_kind, issue_date, tax_date, due_date,
                 received_at, currency_id, reverse_charge, vendor_snapshot, total_without_vat, total_vat,
                 total_with_vat, status, created_by)
             VALUES (?, ?, ?, "invoice", "2025-03-01", "2025-03-01", "2025-03-15", "2025-03-01", ?, 0, "{}", ?, 0, ?, "received", ?)'
        )->execute([$this->supplier, $vendorId, $number, $currencyId, $total, $total, $this->actor]);
        $id = (int) $this->pdo->lastInsertId();
        $this->dimensions->saveDocument($this->supplier, 'purchase_invoice', $id, $header, [], false, $splits === [] ? null : [0 => $splits]);
        return $this->posting->postDocument($this->supplier, 'purchase_invoice', $id, [
            ['account_code' => '501', 'side' => 'debit', 'amount' => $total],
            ['account_code' => '321', 'side' => 'credit', 'amount' => $total],
        ], ['entry_date' => '2025-03-01', 'posted_by' => $this->actor]);
    }

    /**
     * Mzdový předpis tak, jak ho PayrollPostingAdapter předává PostingService.
     *
     * @param array<string,array<int,int>> $dims účet => firemní dimenze řádku
     * @param array<string,string> $centers účet => textové středisko řádku
     */
    private function payroll(int $month, array $dims, array $centers = []): int
    {
        $revision = $this->payrollContext($month);
        $lines = [];
        $total = 0.0;
        foreach (['521' => 30000.0, '524' => 10140.0] as $account => $amount) {
            if (!isset($dims[$account]) && !isset($centers[$account])) {
                continue;
            }
            $line = ['account_code' => (string) $account, 'side' => 'debit', 'amount' => $amount];
            if (isset($dims[$account])) {
                $line['dimensions'] = $dims[$account];
            }
            if (isset($centers[$account])) {
                $line['cost_center'] = $centers[$account];
            }
            $lines[] = $line;
            $total += $amount;
        }
        $lines[] = ['account_code' => '331', 'side' => 'credit', 'amount' => $total];
        $date = sprintf('2025-%02d-28', $month);
        return $this->posting->postDocument($this->supplier, 'payroll', $revision, $lines, [
            'entry_date' => $date,
            'document_no' => sprintf('MZ-2025%02d-R1', $month),
            'description' => 'Syntetický mzdový předpis',
            'posted' => true,
            'posted_by' => $this->actor,
            'user_id' => $this->actor,
        ]);
    }

    /** Schválená revize s připravenou dávkou, kterou PostingService u mezd vyžaduje. */
    private function payrollContext(int $month): int
    {
        $start = sprintf('2025-%02d-01', $month);
        $this->pdo->prepare('INSERT INTO payroll_runs (supplier_id, period_start, payment_date, status, current_revision_no, created_by, updated_by)
            VALUES (?, ?, ?, "reviewed", 1, ?, ?)')->execute([$this->supplier, $start, sprintf('2025-%02d-15', $month + 1), $this->actor, $this->actor]);
        $runId = (int) $this->pdo->lastInsertId();
        $json = json_encode(['period_start' => $start], JSON_THROW_ON_ERROR);
        $this->pdo->prepare('INSERT INTO payroll_run_revisions (supplier_id, run_id, revision_no, status, schema_version, ruleset_manifest_hash,
                input_snapshot_json, input_snapshot_hash, result_snapshot_json, result_snapshot_hash, idempotency_key_hash, approved_by, approved_at)
            VALUES (?, ?, 1, "approved", "payroll-run-input.v2", ?, ?, ?, "[]", ?, ?, ?, NOW())')
            ->execute([$this->supplier, $runId, hash('sha256', 'ruleset'), $json, hash('sha256', $json), hash('sha256', '[]'), random_bytes(32), $this->actor]);
        $revision = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO payroll_posting_batches (supplier_id, run_id, revision_id, entry_date, status, target_hash, delta_hash, created_by)
            VALUES (?, ?, ?, ?, "prepared", ?, ?, ?)')
            ->execute([$this->supplier, $runId, $revision, sprintf('2025-%02d-28', $month), hash('sha256', 'target'), hash('sha256', 'delta'), $this->actor]);
        return $revision;
    }

    /** @return array{value:?int, origin:?string, ref:?string} */
    private function activityOf(int $entryId, string $account): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT d.dimension_value_id, d.assignment_origin, d.assignment_origin_ref
               FROM journal_entry_lines l
               JOIN chart_of_accounts a ON a.id = l.account_id
               LEFT JOIN journal_entry_line_dimensions d ON d.line_id = l.id AND d.dimension_type_id =
                    (SELECT id FROM dimension_types WHERE supplier_id = l.supplier_id AND system_key = 'activity')
              WHERE l.entry_id = ? AND l.supplier_id = ? AND a.account_code = ?"
        );
        $stmt->execute([$entryId, $this->supplier, $account]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row, 'Řádek ' . $account);
        return [
            'value' => $row['dimension_value_id'] === null ? null : (int) $row['dimension_value_id'],
            'origin' => $row['assignment_origin'],
            'ref' => $row['assignment_origin_ref'],
        ];
    }

    /** @return array<int,float> */
    private function activitySplit(int $entryId, string $account): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT s.dimension_value_id, s.share
               FROM journal_entry_lines l
               JOIN chart_of_accounts a ON a.id = l.account_id
               JOIN journal_entry_line_dimension_splits s ON s.line_id = l.id AND s.dimension_type_id =
                    (SELECT id FROM dimension_types WHERE supplier_id = l.supplier_id AND system_key = 'activity')
              WHERE l.entry_id = ? AND l.supplier_id = ? AND a.account_code = ?
              ORDER BY s.dimension_value_id"
        );
        $stmt->execute([$entryId, $this->supplier, $account]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['dimension_value_id']] = round((float) $row['share'], 6);
        }
        ksort($out);
        return $out;
    }

    /** @return list<string> */
    private function splitOrigins(int $entryId, int $typeId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT DISTINCT s.assignment_origin FROM journal_entry_line_dimension_splits s
               JOIN journal_entry_lines l ON l.id = s.line_id
              WHERE l.entry_id = ? AND s.supplier_id = ? AND s.dimension_type_id = ?'
        );
        $stmt->execute([$entryId, $this->supplier, $typeId]);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
}
