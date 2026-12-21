<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Action\Accounting\ChartOfAccountsAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Service\Accounting\AccountDefinitionException;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\ChartSyntheticAccountService;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\Reports\FinancialStatementService;
use MyInvoice\Service\Tax\Return\DppoReturnDataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * Vlastní syntetika v účtovém rozvrhu: zařazení do rozvahy a výsledovky, daň z příjmů,
 * kontroly vstupu a omezení API tokenu.
 */
#[Group('integration')]
final class ChartSyntheticAccountTest extends TestCase
{
    private ContainerInterface $c;
    private Connection $db;
    private int $supplierId = 0;
    private int $userId = 0;
    private int $periodId = 0;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        $this->c = Bootstrap::buildContainer();
        $this->db = $this->c->get(Connection::class);
        $pdo = $this->db->pdo();
        $this->userId = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $cz = (int) $pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn();
        $currency = (int) $pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn();
        $vat = (int) $pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn();
        $pdo->beginTransaction();
        $pdo->prepare("INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id,
                accounting_mode, accounting_enabled, taxpayer_type)
            VALUES ('Vlastní syntetika s.r.o.', 'Testovací 1', 'Praha', '11000', ?, ?, ?, ?, 'double_entry', 1, 'po')")
            ->execute([$cz, uniqid('synt', true) . '@example.test', $currency, $vat]);
        $this->supplierId = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO supplier_accounting_modes (supplier_id, effective_from, accounting_mode) VALUES (?, '2026-01-01', 'double_entry')")
            ->execute([$this->supplierId]);
        $this->periodId = $this->c->get(AccountingPeriodRepository::class)->create($this->supplierId, 2026, '2026-01-01', '2026-12-31');
        $this->c->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->supplierId, '2026-01-01');
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    public function testExpenseSyntheticFollowsChosenAccountInIncomeStatementAndTax(): void
    {
        $this->c->get(\MyInvoice\Repository\StatementDefinitionRepository::class)->setFunctionMapping($this->supplierId, '518', 'administration', $this->userId);
        $service = $this->c->get(ChartSyntheticAccountService::class);
        $result = $service->create($this->supplierId, ['account_code' => '519', 'name' => 'Služby skupiny',
            'account_type' => 'expense', 'statement_like' => '518', 'tax_deductibility' => 'non_deductible'], $this->userId);
        self::assertSame('519', $result['account']['account_code']);
        self::assertTrue($result['account']['is_synthetic']);
        self::assertSame('debit', $result['account']['normal_side']);
        self::assertSame('non_deductible', $result['account']['tax_deductibility']);
        self::assertSame('518', $result['mapped_from']);
        self::assertGreaterThan(0, $result['overrides']);

        $this->post('378', '602', 100000);
        $this->post('519', '321', 12000);
        $this->post('518', '321', 3000);

        $statement = $this->c->get(FinancialStatementService::class)->incomeStatement($this->supplierId, $this->periodId, '2026-12-31', 'full');
        self::assertSame([], $statement['checks']['unmapped_accounts']);
        $row = $this->rowWithAccount($statement['rows'], '519');
        self::assertNotNull($row, 'Účet 519 chybí ve výkazu zisku a ztráty.');
        self::assertSame($row['row_code'], $this->rowWithAccount($statement['rows'], '518')['row_code']);
        self::assertEqualsWithDelta(15000.0, $row['amount'], 0.001);

        $byFunction = $this->c->get(FinancialStatementService::class)->incomeStatementByFunction($this->supplierId, $this->periodId, '2026-12-31', 'full');
        self::assertSame([], $byFunction['checks']['unmapped_accounts']);
        self::assertNotNull($this->rowWithAccount($byFunction['rows'], '519'), 'Účet 519 chybí v účelovém členění.');

        $dppo = $this->c->get(DppoReturnDataProvider::class)->gather($this->supplierId, 2026);
        self::assertSame(85000.0, $dppo['vh']);
        self::assertSame(12000.0, $dppo['non_deductible_costs']);

        $balance = $this->c->get(FinancialStatementService::class)->balanceSheet($this->supplierId, $this->periodId, '2026-12-31', 'full');
        self::assertTrue($balance['checks']['balanced']);
        self::assertTrue($balance['checks']['profit_matches']);
    }

    public function testLiabilitySyntheticLandsInBalanceSheet(): void
    {
        $result = $this->c->get(ChartSyntheticAccountService::class)->create($this->supplierId, ['account_code' => '386',
            'name' => 'Závazky z cash poolingu', 'account_type' => 'liability', 'statement_like' => '379'], $this->userId);
        self::assertSame('credit', $result['account']['normal_side']);
        $this->post('221', '386', 40000);
        $this->post('221', '379', 5000);

        $balance = $this->c->get(FinancialStatementService::class)->balanceSheet($this->supplierId, $this->periodId, '2026-12-31', 'full');
        self::assertSame([], $balance['checks']['unmapped_accounts']);
        self::assertTrue($balance['checks']['balanced']);
        $row = $this->rowWithAccount($balance['liabilities'], '386');
        self::assertNotNull($row, 'Účet 386 chybí v pasivech.');
        self::assertSame($row['row_code'], $this->rowWithAccount($balance['liabilities'], '379')['row_code']);
    }

    public function testTemplateCodeKeepsStandardRole(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("DELETE FROM chart_of_accounts WHERE supplier_id = ? AND account_code = '017'")->execute([$this->supplierId]);
        $result = $this->c->get(ChartSyntheticAccountService::class)->create($this->supplierId,
            ['account_code' => '017', 'name' => 'Preferenční limity', 'account_type' => 'liability'], $this->userId);
        self::assertSame('asset', $result['account']['account_type']);
        self::assertNull($result['mapped_from']);
        self::assertSame(0, $result['overrides']);
    }

    public function testYearWithCustomSyntheticsClosesAndOpensNextYear(): void
    {
        $service = $this->c->get(ChartSyntheticAccountService::class);
        $service->create($this->supplierId, ['account_code' => '519', 'name' => 'Služby skupiny', 'account_type' => 'expense', 'statement_like' => '518'], $this->userId);
        $service->create($this->supplierId, ['account_code' => '386', 'name' => 'Cash pooling', 'account_type' => 'liability', 'statement_like' => '379'], $this->userId);
        $this->post('378', '602', 100000);
        $this->post('519', '386', 30000);
        $periods = $this->c->get(AccountingPeriodRepository::class);
        $periods->create($this->supplierId, 2027, '2027-01-01', '2027-12-31');
        $closing = $this->c->get(\MyInvoice\Service\Accounting\Closing\ClosingService::class);
        $rv = fn (): int => (int) $periods->findById($this->supplierId, $this->periodId)['row_version'];
        $meta = ['user_id' => $this->userId, 'posted_by' => $this->userId];
        $closing->start($this->supplierId, $this->periodId, $rv(), $meta);
        $items = [];
        foreach ($closing->inventoryPreview($this->supplierId, $this->periodId)['rows'] as $r) {
            $items[$r['account_id']] = ['counted_balance' => (float) $r['book_balance'], 'resolution' => 'resolved', 'note' => null];
        }
        $closing->saveInventory($this->supplierId, $this->periodId, $rv(), ['complete' => true], $items, $meta);
        $closing->runPrecheck($this->supplierId, $this->periodId, $rv(), $meta);
        foreach ($closing->state($this->supplierId, $this->periodId)['steps'] as $step) {
            if ($step['step_key'] === 'precheck') {
                self::assertNotSame('failed', $step['status']);
                self::assertStringNotContainsString('386', json_encode($step['payload']['unmapped'] ?? [], JSON_UNESCAPED_UNICODE));
            }
        }
        $closing->runFxRevaluation($this->supplierId, $this->periodId, [], $rv(), $meta);
        foreach (['depreciation', 'estimates', 'deferrals', 'provisions', 'income_tax', 'deferred_tax'] as $step) {
            try {
                $closing->confirmStep($this->supplierId, $this->periodId, $step, 'skipped', null, $rv(), $meta);
            } catch (\MyInvoice\Service\Accounting\Closing\ClosingException) {
            }
        }
        $closing->closeBooks($this->supplierId, $this->periodId, $rv(), $meta);
        $closing->openNext($this->supplierId, $this->periodId, $rv(), $meta);

        $stmt = $this->db->pdo()->prepare("SELECT a.account_code, SUM(IF(l.side='debit', l.amount, -l.amount))
            FROM journal_entry_lines l JOIN journal_entries e ON e.id = l.entry_id JOIN chart_of_accounts a ON a.id = l.account_id
            WHERE l.supplier_id = ? AND e.source_type = 'opening' AND a.account_code IN ('386', '431') GROUP BY a.account_code");
        $stmt->execute([$this->supplierId]);
        $opening = array_map('floatval', $stmt->fetchAll(\PDO::FETCH_KEY_PAIR));
        self::assertSame(-30000.0, $opening['386']);
        self::assertSame(-70000.0, $opening['431']);
    }

    /** @return iterable<string,array{array<string,mixed>,string}> */
    public static function invalid(): iterable
    {
        yield 'kód' => [['account_code' => '51', 'name' => 'X', 'account_type' => 'expense', 'statement_like' => '518'], 'synthetic_code_invalid'];
        yield 'existující' => [['account_code' => '518', 'name' => 'X', 'account_type' => 'expense', 'statement_like' => '518'], 'duplicate_account'];
        yield 'třída 7' => [['account_code' => '703', 'name' => 'X', 'account_type' => 'equity'], 'synthetic_class_unsupported'];
        yield 'typ mimo třídu' => [['account_code' => '519', 'name' => 'X', 'account_type' => 'revenue', 'statement_like' => '602'], 'synthetic_type_invalid'];
        yield 'vzor jiné třídy' => [['account_code' => '519', 'name' => 'X', 'account_type' => 'expense', 'statement_like' => '602'], 'synthetic_statement_like_invalid'];
        yield 'bez vzoru' => [['account_code' => '519', 'name' => 'X', 'account_type' => 'expense'], 'synthetic_statement_like_invalid'];
        yield 'daň u aktiva' => [['account_code' => '386', 'name' => 'X', 'account_type' => 'liability', 'statement_like' => '379', 'tax_deductibility' => 'non_deductible'], 'synthetic_tax_invalid'];
    }

    /** @param array<string,mixed> $input */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalid')]
    public function testInvalidInputIsRejectedWithoutPartialWrite(array $input, string $code): void
    {
        try {
            $this->c->get(ChartSyntheticAccountService::class)->create($this->supplierId, $input, $this->userId);
            self::fail('Očekávaná chyba ' . $code);
        } catch (AccountDefinitionException $e) {
            self::assertSame($code, $e->errorCode);
        }
        $count = $this->db->pdo()->prepare("SELECT COUNT(*) FROM chart_of_accounts WHERE supplier_id = ? AND account_code = '519'");
        $count->execute([$this->supplierId]);
        self::assertSame(0, (int) $count->fetchColumn());
        $overrides = $this->db->pdo()->prepare('SELECT COUNT(*) FROM statement_account_overrides WHERE supplier_id = ?');
        $overrides->execute([$this->supplierId]);
        self::assertSame(0, (int) $overrides->fetchColumn());
    }

    public function testFramework504UsesItsGroupRules(): void
    {
        $this->db->pdo()->prepare("INSERT INTO supplier_accounting_frameworks (supplier_id, effective_from, accounting_framework) VALUES (?, '2000-01-01', 'cz_504')")
            ->execute([$this->supplierId]);
        $service = $this->c->get(ChartSyntheticAccountService::class);
        try {
            $service->create($this->supplierId, ['account_code' => '519', 'name' => 'X', 'account_type' => 'revenue'], $this->userId);
            self::fail('Rámec 504 musí odmítnout výnosový typ ve skupině 51.');
        } catch (AccountDefinitionException $e) {
            self::assertSame('synthetic_504_invalid', $e->errorCode);
        }
        $ok = $service->create($this->supplierId, ['account_code' => '519', 'name' => 'Ostatní služby spolku', 'account_type' => 'expense'], $this->userId);
        self::assertSame('expense', $ok['account']['account_type']);
        self::assertSame(0, $ok['overrides']);
    }

    public function testActionCreatesSyntheticForSessionAndRefusesRestrictedToken(): void
    {
        $action = $this->c->get(ChartOfAccountsAction::class);
        $body = ['is_synthetic' => true, 'account_code' => '519', 'name' => 'Služby skupiny', 'account_type' => 'expense', 'statement_like' => '518'];
        $token = $action->create($this->request($body)->withAttribute(AuthMiddleware::ATTR_METHOD, 'bearer')
            ->withAttribute('auth.token_scope', 'read_write'), new Response());
        self::assertSame(403, $token->getStatusCode(), (string) $token->getBody());

        $session = $action->create($this->request($body), new Response());
        self::assertSame(201, $session->getStatusCode(), (string) $session->getBody());
        $created = json_decode((string) $session->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('518', $created['statement_mapped_from']);
        self::assertNotNull($this->c->get(ChartOfAccountsRepository::class)->findByCode($this->supplierId, '519'));
    }

    /** @param array<string,mixed> $body */
    private function request(array $body): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('POST', '/api/accounting/accounts')
            ->withParsedBody($body)
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session');
    }

    private function post(string $debit, string $credit, int $amount): void
    {
        $this->c->get(PostingService::class)->postDocument($this->supplierId, 'manual', null, [
            ['account_code' => $debit, 'side' => 'debit', 'amount' => $amount],
            ['account_code' => $credit, 'side' => 'credit', 'amount' => $amount],
        ], ['entry_date' => '2026-06-15', 'posted_by' => $this->userId, 'description' => 'Syntetický zápis']);
    }

    /** @param list<array<string,mixed>> $rows */
    private function rowWithAccount(array $rows, string $code): ?array
    {
        foreach ($rows as $row) {
            foreach ($row['accounts'] ?? [] as $account) {
                if ((is_array($account) ? (string) ($account['code'] ?? $account['account_code'] ?? '') : (string) $account) === $code) {
                    return $row;
                }
            }
        }
        return null;
    }
}
