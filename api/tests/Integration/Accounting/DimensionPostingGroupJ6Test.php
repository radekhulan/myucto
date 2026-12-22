<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\DimensionAssignmentRepository;
use MyInvoice\Service\Accounting\Dimension\DimensionService;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentGuard;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Dimenze dokladu převzatého skupinou zápisů ({@see DocumentPostingGroup}) v období s potvrzeným
 * posouzením J6: změna se promítne do vlastněného zápisu a posouzení zastará jako u přímého.
 */
#[Group('integration')]
final class DimensionPostingGroupJ6Test extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private PDO $pdo;
    private DimensionService $dimensions;
    private DimensionAssignmentRepository $assignments;
    private NonprofitTaxAssessmentService $service;
    private NonprofitTaxAssessmentGuard $guard;
    private int $supplier;
    private int $period;
    private int $actor;
    private int $client;
    /** @var array<string,mixed> */
    private array $catalog;
    /** @var array<string,int> */
    private array $accounts = [];
    /** @var list<int> */
    private array $kinds = [];

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $this->pdo = $this->db->pdo();
        self::assertStringEndsWith('_test', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->pdo->beginTransaction();
        $seed = (int) $this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        self::assertGreaterThan(0, $seed, 'Synthetic seed required');
        $this->actor = (int) $this->pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $this->supplier = $this->createIsolatedSupplier($this->pdo, $seed);
        $this->pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")->execute([$this->supplier]);
        $this->period = $container->get(AccountingPeriodRepository::class)->create($this->supplier, 2026, '2026-01-01', '2026-12-31');
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks (supplier_id,effective_from,accounting_framework) VALUES (?,'2026-01-01','cz_504')")->execute([$this->supplier]);
        $this->catalog = (new SystemDimensionCatalog($this->db))->ensureForFramework($this->supplier, '2026-01-01');
        foreach (['311' => 'asset', '602' => 'revenue'] as $code => $type) {
            $this->pdo->prepare('INSERT INTO chart_of_accounts (supplier_id,account_code,name,account_type) VALUES (?,?,?,?)')
                ->execute([$this->supplier, (string) $code, 'Synthetic ' . $code, $type]);
            $this->accounts[(string) $code] = (int) $this->pdo->lastInsertId();
        }
        $country = (int) $this->pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn();
        $currency = (int) $this->pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn();
        $this->pdo->prepare(
            'INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email, language, currency_default_id, is_customer, is_vendor)
             VALUES (?, "Odběratel", "Test 1", "Praha", "11000", ?, "customer@example.invalid", "cs", ?, 1, 0)'
        )->execute([$this->supplier, $country, $currency]);
        $this->client = (int) $this->pdo->lastInsertId();
        $this->dimensions = $container->get(DimensionService::class);
        $this->dimensions->setEnabled($this->supplier, true);
        $this->assignments = $container->get(DimensionAssignmentRepository::class);
        $this->service = $container->get(NonprofitTaxAssessmentService::class);
        $this->guard = $container->get(NonprofitTaxAssessmentGuard::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
    }

    /** Výnosový řádek nese jen zápis vlastněný skupinou: J6 čte jeho buňku, doklad ji mění i tam. */
    public function testChangeReachingOwnedEntryMakesAssessmentStale(): void
    {
        $rent = $this->kind('RENT');
        $other = $this->kind('OTHER');
        $invoice = $this->invoice();
        $entry = $this->post($invoice);
        $this->pdo->prepare("UPDATE journal_entries SET source_type = 'manual', source_id = NULL WHERE id = ?")->execute([$entry]);
        (new DocumentPostingGroup($this->db))->attach($this->supplier, 'invoice', $invoice, [$entry]);
        $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, $this->cell($rent), null);
        $this->confirm();
        self::assertTrue($this->guard->closingCheck($this->supplier, $this->period)['complete'], 'Posouzení je potvrzené k aktuálním podkladům.');

        $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, $this->cell($other), null);

        self::assertSame($other, $this->revenueLine($entry)[(int) $this->catalog['activity_kind']['id']] ?? null);
        $check = $this->guard->closingCheck($this->supplier, $this->period);
        self::assertFalse($check['complete']);
        self::assertContains('assessment_stale', array_column($check['findings'], 'code'));
    }

    /** @return array<int,int> */
    private function cell(int $kind): array
    {
        return [
            (int) $this->catalog['activity']['id'] => (int) $this->catalog['activity']['values']['main'],
            (int) $this->catalog['activity_kind']['id'] => $kind,
            (int) $this->catalog['tax_regime']['id'] => (int) $this->catalog['tax_regime']['values']['exempt'],
        ];
    }

    private function kind(string $code): int
    {
        $this->pdo->prepare('INSERT INTO dimension_values (type_id,supplier_id,code,name) VALUES (?,?,?,?)')
            ->execute([$this->catalog['activity_kind']['id'], $this->supplier, $code, 'Syntetický druh ' . $code]);
        return $this->kinds[] = (int) $this->pdo->lastInsertId();
    }

    private function invoice(): int
    {
        $currency = (int) $this->pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn();
        $vat = (int) $this->pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn();
        $this->pdo->prepare(
            'INSERT INTO invoices (supplier_id, varsymbol, invoice_type, client_id, issue_date, tax_date, due_date, currency_id, reverse_charge,
                total_without_vat, total_vat, total_with_vat, paid_total, status, vat_classification_code, created_by)
             VALUES (?, "J6SKUPINA", "invoice", ?, "2026-06-01", "2026-06-01", "2026-06-01", ?, 0, 120, 0, 120, 0, "sent", "1", ?)'
        )->execute([$this->supplier, $this->client, $currency, $this->actor]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO invoice_items (invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id, vat_rate_snapshot,
                total_without_vat, total_vat, total_with_vat, order_index) VALUES (?, "Nájem", 1, "ks", 120, ?, 0, 120, 0, 120, 0)'
        )->execute([$id, $vat]);
        return $id;
    }

    private function post(int $invoice): int
    {
        $this->pdo->prepare("INSERT INTO journal_entries (supplier_id,period_id,entry_date,source_type,source_id) VALUES (?,?,'2026-06-01','invoice',?)")
            ->execute([$this->supplier, $this->period, $invoice]);
        $entry = (int) $this->pdo->lastInsertId();
        foreach ([['311', 'debit'], ['602', 'credit']] as $no => [$account, $side]) {
            $this->pdo->prepare("INSERT INTO journal_entry_lines (supplier_id,entry_id,line_no,account_id,side,amount) VALUES (?,?,?,?,?,'120.00')")
                ->execute([$this->supplier, $entry, $no, $this->accounts[$account], $side]);
        }
        $this->pdo->prepare('UPDATE journal_entries SET posted_at = NOW() WHERE id = ?')->execute([$entry]);
        return $entry;
    }

    private function confirm(): void
    {
        $snapshot = $this->service->read($this->supplier, $this->period)['snapshot'];
        $assessment = ['profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy a posouzení §17a'], 'activities' => [], 'decisions' => [], 'funding' => []];
        foreach ($snapshot['sources'] as $source) {
            $assessment['decisions'][$source['id']] = ['title' => 'rent', 'evidence' => 'Syntetický podklad ' . $source['id'],
                'legal_basis' => 'zdp_24_1', 'deductible_cents' => $source['amount_cents']];
        }
        foreach ($this->kinds as $kind) {
            $assessment['activities'][$kind] = ['evidence' => 'Doložená činnost'];
        }
        $this->service->confirm($this->supplier, $this->period, $assessment, $snapshot['input_hash'], 'Kontrola podkladů', 'confirm', $this->actor);
    }

    /** @return array<int,int> typ => hodnota výnosového řádku */
    private function revenueLine(int $entryId): array
    {
        $stmt = $this->pdo->prepare('SELECT l.id FROM journal_entry_lines l WHERE l.supplier_id = ? AND l.entry_id = ? AND l.account_id = ?');
        $stmt->execute([$this->supplier, $entryId, $this->accounts['602']]);
        $line = (int) $stmt->fetchColumn();
        $dims = $this->assignments->lineDimensions($this->supplier, [$line])[$line] ?? [];
        ksort($dims);
        return $dims;
    }
}
