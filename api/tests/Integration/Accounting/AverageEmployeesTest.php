<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Action\Accounting\Reports\AverageEmployeesAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\AccountingSupplierSettingsRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\Reports\AverageEmployeesService;
use MyInvoice\Service\Accounting\Reports\EntityCategoryService;
use MyInvoice\Service\Accounting\Reports\StatementNotesService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Průměrný přepočtený počet zaměstnanců ze mzdové evidence (§ 1d odst. 6 ZoÚ) jako jediný
 * zdroj pro kategorii účetní jednotky, přílohu závěrky a API nastavení uzávěrky.
 *
 * Syntetická firma: 12 plných pracovních poměrů a jedna DPP celý rok. Vše v jedné
 * transakci, kterou tearDown rollbackne. Soft-skip bez cfg.php.
 */
#[Group('integration')]
final class AverageEmployeesTest extends TestCase
{
    private const YEAR = 2099;

    private Connection $db;
    private EntityCategoryService $categories;
    private AverageEmployeesService $employees;
    private AccountingSupplierSettingsRepository $settings;
    private StatementNotesService $notes;
    private AverageEmployeesAction $action;

    private int $supplierId = 0;
    private int $userId = 0;
    private int $periodId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        try {
            $container = Bootstrap::buildContainer();
            $this->db         = $container->get(Connection::class);
            $this->categories = $container->get(EntityCategoryService::class);
            $this->employees  = $container->get(AverageEmployeesService::class);
            $this->settings   = $container->get(AccountingSupplierSettingsRepository::class);
            $this->notes      = $container->get(StatementNotesService::class);
            $this->action     = $container->get(AverageEmployeesAction::class);
            $posting          = $container->get(PostingService::class);
            $periods          = $container->get(AccountingPeriodRepository::class);
            $seeder           = $container->get(ChartOfAccountsSeeder::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $baseSupplier = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($baseSupplier === 0 || $this->userId === 0) {
            $this->markTestSkipped('Chybí základní data (supplier/user) v DB.');
        }
        if ((int) $pdo->query("SELECT COUNT(*) FROM statement_versions WHERE version_code = 'vyhl500-2002/2024'")->fetchColumn() < 2) {
            $this->markTestSkipped('Seed výkazů 1012 není aplikovaný (statement_versions).');
        }

        $pdo->beginTransaction();
        $this->inTx = true;

        $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id, accounting_mode)
             SELECT ?, "Testovací", "Praha", "11000", country_id, ?, default_currency_id, default_vat_rate_id, "double_entry"
               FROM supplier WHERE id = ?'
        )->execute(['Zaměstnavatel test s.r.o.', 'zamestnavatel@example.com', $baseSupplier]);
        $this->supplierId = (int) $pdo->lastInsertId();
        $seeder->seedForSupplier($this->supplierId);
        $this->periodId = $periods->create($this->supplierId, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31');

        // Obrat nad 22 mil. Kč: s 12 zaměstnanci jsou překročena 2 kritéria mikro jednotky.
        $posting->postDocument($this->supplierId, 'manual', null, [
            ['account_code' => '311', 'side' => 'debit', 'amount' => 30000000.00],
            ['account_code' => '602', 'side' => 'credit', 'amount' => 30000000.00],
        ], ['entry_date' => self::YEAR . '-06-15', 'posted_by' => $this->userId, 'user_id' => $this->userId]);

        for ($i = 1; $i <= 12; $i++) {
            $this->employment('ZAM-' . $i, 'employment');
        }
        $this->employment('DPP-1', 'dpp');
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->inTx) {
            $pdo = $this->db->pdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->db->close();
        }
    }

    public function testCategoryUsesPayrollSuggestionInsteadOfSilentZero(): void
    {
        $this->settings->upsert($this->supplierId, null, null);

        $result = $this->categories->evaluate($this->supplierId, $this->periodId);

        self::assertSame(12.0, $result['criteria']['employees'], 'Bez uloženého údaje se použije návrh ze mezd, DPP se nepočítá.');
        self::assertSame('payroll', $result['employees_source']);
        self::assertIsString($result['employees_warning']);
        self::assertStringContainsString('Použít návrh', $result['employees_warning']);
        self::assertSame('small', $result['raw_current'], 'Obrat i zaměstnanci nad limitem mikro jednotky.');
    }

    public function testStoredPeriodFigureWinsAndDifferenceIsReported(): void
    {
        $this->settings->upsert($this->supplierId, 60, null);
        $this->employees->setForPeriod($this->supplierId, $this->periodId, 3.0);

        $result = $this->categories->evaluate($this->supplierId, $this->periodId);
        self::assertSame(3.0, $result['criteria']['employees'], 'Údaj období má přednost před výchozím údajem firmy i návrhem.');
        self::assertSame('period', $result['employees_source']);
        self::assertStringContainsString('liší od návrhu', (string) $result['employees_warning']);
        self::assertSame('micro', $result['raw_current']);

        $this->employees->setForPeriod($this->supplierId, $this->periodId, null);
        $fallback = $this->categories->evaluate($this->supplierId, $this->periodId);
        self::assertSame(60.0, $fallback['criteria']['employees'], 'Bez údaje období platí výchozí údaj firmy.');
        self::assertSame('supplier', $fallback['employees_source']);
    }

    public function testStatementNotesShowOnlyConfirmedFigure(): void
    {
        $this->settings->upsert($this->supplierId, null, null);
        self::assertNull($this->notesSection(), 'Nepotvrzený návrh se do přílohy nepropisuje.');

        $this->employees->setForPeriod($this->supplierId, $this->periodId, 11.5);
        self::assertStringContainsString('11,5', (string) $this->notesSection());
    }

    public function testApiReturnsBreakdownAndStoresPeriodFigure(): void
    {
        $get = $this->call('get', 'GET', 'readonly');
        self::assertSame(200, $get['status']);
        self::assertSame(12, $get['body']['suggestion']['rounded']);
        self::assertCount(12, $get['body']['suggestion']['monthly']);
        self::assertTrue($get['body']['suggestion']['employments_hidden'], 'Rozpis po vztazích jen s přístupem ke mzdám.');
        self::assertSame([], $get['body']['suggestion']['employments']);

        $payroll = $this->call('get', 'GET', 'admin');
        self::assertFalse($payroll['body']['suggestion']['employments_hidden']);
        self::assertCount(13, $payroll['body']['suggestion']['employments']);

        $denied = $this->call('update', 'PUT', 'readonly', ['avg_employees' => 12]);
        self::assertSame(403, $denied['status']);

        $invalid = $this->call('update', 'PUT', 'admin', ['avg_employees' => 'abc']);
        self::assertSame(422, $invalid['status']);

        $saved = $this->call('update', 'PUT', 'admin', ['avg_employees' => '12,04']);
        self::assertSame(200, $saved['status']);
        self::assertEqualsWithDelta(12.0, $saved['body']['period_value'], 0.0001);
        self::assertSame('period', $saved['body']['source']);
        self::assertFalse($saved['body']['mismatch']);

        $cleared = $this->call('update', 'PUT', 'admin', ['avg_employees' => null]);
        self::assertNull($cleared['body']['period_value']);
    }

    private function employment(string $code, string $relation): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('INSERT INTO payroll_employees (supplier_id, full_name) VALUES (?, ?)')
            ->execute([$this->supplierId, 'Syntetický zaměstnanec ' . $code]);
        $employeeId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO payroll_employments (supplier_id, employee_id, code, relation_type, status, is_primary, start_date, actual_start_date)
             VALUES (?, ?, ?, ?, 'active', 0, '2090-01-01', '2090-01-01')"
        )->execute([$this->supplierId, $employeeId, $code, $relation]);
        $employmentId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO payroll_employment_terms (supplier_id, employment_id, effective_from, planned_start_on, weekly_hours, workload_basis_points)
             VALUES (?, ?, '2090-01-01', '2090-01-01', 40.00, 10000)"
        )->execute([$this->supplierId, $employmentId]);
    }

    private function notesSection(): ?string
    {
        foreach ($this->notes->build($this->supplierId, $this->periodId)['sections'] as $section) {
            if ($section['key'] === 'average_employees') {
                return $section['content'];
            }
        }
        return null;
    }

    /**
     * @param array<string,mixed> $body
     * @return array{status:int, body:array<string,mixed>}
     */
    private function call(string $method, string $httpMethod, string $role, array $body = []): array
    {
        $req = (new ServerRequestFactory())
            ->createServerRequest($httpMethod, '/api/accounting/periods/' . $this->periodId . '/average-employees')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => $role]);
        if ($body !== []) {
            $req = $req->withParsedBody($body);
        }
        $resp = $this->action->{$method}($req, new Psr7Response(), ['id' => (string) $this->periodId]);
        $resp->getBody()->rewind();
        $decoded = json_decode((string) $resp->getBody(), true);
        return ['status' => $resp->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }
}
