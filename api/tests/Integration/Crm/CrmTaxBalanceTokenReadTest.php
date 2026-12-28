<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Crm;

use MyInvoice\Action\Crm\CrmDashboardAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Cache\EntityCache;
use MyInvoice\Infrastructure\Cache\RedisFactory;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Service\Crm\CrmAggregationService;
use MyInvoice\Service\Tax\Return\TaxRepresentationService;
use MyInvoice\Service\Tax\Return\TaxReturnService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Doplatek daně na Přehledu: čtení API tokenem nepáruje zálohy a jeho výsledek z mezipaměti nedostane aplikace. */
#[Group('integration')]
final class CrmTaxBalanceTokenReadTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private PDO $pdo;

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    public function testTokenReadsWithoutMatchingAndSessionStillMatches(): void
    {
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $this->pdo = $this->db->pdo();
        $this->pdo->beginTransaction();
        $supplier = $this->createIsolatedSupplier($this->pdo, (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn());
        $this->pdo->exec("UPDATE supplier SET accounting_mode = 'double_entry', taxpayer_type = 'po', dic = 'CZ12345678' WHERE id = $supplier");
        // Dlaždice čte nejdřív předchozí rok.
        $year = (int) date('Y') - 1;
        $this->pdo->exec("INSERT INTO income_tax_returns (supplier_id, year, taxpayer_type, status, inputs) VALUES ($supplier, $year, 'po', 'draft', '{}')");
        $this->pdo->exec("INSERT INTO tax_advance_schedules (supplier_id, taxpayer_type, advance_kind, period_year, seq_no, amount, due_date, variable_symbol)
            VALUES ($supplier, 'po', 'tax', $year, 1, 20000, '$year-06-15', '12345678')");
        $this->pdo->exec("INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, account_number, bank_code)
            VALUES ($supplier, 'CZK', 'CZK test', 'Kc', 'Koruna', 'Koruna', '1000000005', '0100')");
        $this->pdo->exec("INSERT INTO bank_statements (file_name, file_hash, account_number, bank_code, currency, statement_date, transaction_count)
            VALUES ('test.gpc', '" . hash('sha256', uniqid('balance', true)) . "', '1000000005', '0100', 'CZK', '$year-12-31', 1)");
        $this->pdo->exec('INSERT INTO bank_transactions (statement_id, posted_at, amount, currency, variable_symbol) VALUES (' . (int) $this->pdo->lastInsertId() . ", '$year-06-14', -20000, 'CZK', '12345678')");

        $container->set(CrmAggregationService::class, new CrmAggregationService(
            $this->db,
            $container->get(TaxReturnService::class),
            cache: self::enabledCache(),
            representation: $container->get(TaxRepresentationService::class),
        ));
        $app = AppFactory::create(new ResponseFactory(), $container);
        $app->get('/api/crm/action-items/tax-balance', [CrmDashboardAction::class, 'taxBalanceItem']);
        $read = function (string $method) use ($app, $supplier): void {
            $response = $app->handle((new ServerRequestFactory())->createServerRequest('GET', '/api/crm/action-items/tax-balance')
                ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplier)
                ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => 1, 'role' => 'accountant'])
                ->withAttribute(AuthMiddleware::ATTR_METHOD, $method));
            self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        };
        $state = fn (): array => [
            $this->pdo->query("SELECT * FROM tax_advance_schedules WHERE supplier_id = $supplier")->fetchAll(PDO::FETCH_ASSOC),
            $this->pdo->query("SELECT * FROM income_tax_returns WHERE supplier_id = $supplier")->fetchAll(PDO::FETCH_ASSOC),
        ];
        // Zaplacenou zálohu, kterou koncept ještě nemá předvyplněnou, doplní čtení bez zápisu jen v paměti.
        $this->pdo->exec("UPDATE tax_advance_schedules SET status = 'paid', paid_amount = 20000, paid_on = '$year-06-14', match_confidence = 'exact' WHERE supplier_id = $supplier");
        $paid = $state();
        self::assertSame(-20000.0, $container->get(TaxReturnService::class)->balanceDuePreview($supplier, $year, 'po', false)['balance_due'] ?? null);
        self::assertSame($paid, $state());
        $this->pdo->exec("UPDATE tax_advance_schedules SET status = 'planned', paid_amount = DEFAULT, paid_on = DEFAULT, match_confidence = DEFAULT WHERE supplier_id = $supplier");

        $before = $state();
        self::assertSame('planned', $before[0][0]['status']);

        $read('bearer');
        self::assertSame($before, $state(), 'Čtení tokenem nesmí nic zapsat.');
        $read('session');
        [$schedules, $returns] = $state();
        self::assertSame('paid', $schedules[0]['status'], 'Aplikace páruje i po čtení tokenem.');
        self::assertEquals(20000, json_decode((string) $returns[0]['inputs'], true)['tax_paid_advances'] ?? null);
    }

    /** Mezipaměť je pod PHPUnitem vypnutá, tady ale rozhoduje její klíč. Bez Redisu drží hodnoty v paměti. */
    private static function enabledCache(): EntityCache
    {
        $class = new \ReflectionClass(EntityCache::class);
        $cache = $class->newInstanceWithoutConstructor();
        $config = new Config([]);
        foreach (['redis' => new RedisFactory($config), 'config' => $config, 'enabled' => true, 'ttl' => 300] as $name => $value) {
            $class->getProperty($name)->setValue($cache, $value);
        }
        return $cache;
    }
}
