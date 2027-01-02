<?php
declare(strict_types=1);
namespace MyInvoice\Tests\Integration\Nonprofit;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\Nonprofit\FundingRepository;
use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\Accounting\ManualJournalEntryService;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Anonymization\DatabaseCloner;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingWorkException;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingWorkLedger;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingWorkService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * R3 (#403): dva uživatelé přiřazují náklady k témuž zdroji současně. Druhý čeká na zámek
 * období; po potvrzení prvního vidí jeho přiřazení i se starším snímkem transakce a dostane
 * 422 se skutečným zůstatkem rozpočtu i kapacity řádku.
 */
#[Group('integration')]
final class FundingWorkConcurrencyTest extends TestCase
{
    use IsolatedSupplierTrait;

    private string $schema;
    private PDO $server;
    /** @var list<Connection> */
    private array $connections = [];

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $config = $container->get(Config::class);
        $source = (string) $container->get(Connection::class)->pdo()->query('SELECT DATABASE()')->fetchColumn();
        self::assertStringEndsWith('_test', $source);
        self::assertTrue(\MyInvoice\Tests\Support\TestDatabaseHost::isAllowed((string) $config->get('db.host')), 'Testovací DB musí být lokální nebo v db.test_allowed_hosts.');
        $this->schema = 'myucto_funding_work_' . bin2hex(random_bytes(5)) . '_test';
        $this->server = new PDO('mysql:host=' . $config->get('db.host') . ';port=' . $config->get('db.port', 3306) . ';charset=utf8mb4',
            $config->get('db.user'), $config->get('db.pass', ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $cloner = new DatabaseCloner($this->server);
        $plan = $cloner->plan($source);
        $cloner->copyTables($plan, $this->schema, static function (): void {});
        $cloner->finalize($plan, $this->schema);
        $data = $config->all();
        $data['db']['name'] = $this->schema;
        for ($i = 0; $i < 2; ++$i) {
            $db = Connection::withoutSharedTestConnection(fn() => new Connection(new Config($data, $config->dataDir())));
            $db->pdo()->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
            $db->pdo()->exec('SET SESSION innodb_snapshot_isolation = 0');
            $db->pdo()->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $this->connections[] = $db;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->connections as $db) {
            if ($db->pdo()->inTransaction()) $db->pdo()->rollBack();
            $db->close();
        }
        self::assertMatchesRegularExpression('/^myucto_funding_work_[a-f0-9]{10}_test$/D', $this->schema);
        DatabaseCloner::dropDatabase($this->server, $this->schema);
    }

    public function testSecondUserWaitsForLockAndThenSeesCommittedAllocation(): void
    {
        [$a, $b] = $this->connections;
        $pdo = $a->pdo();
        $pdo->beginTransaction();
        $supplier = $this->createIsolatedSupplier($pdo, (int) $pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn());
        $actor = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")->execute([$supplier]);
        $period = (new AccountingPeriodRepository($a))->create($supplier, 2026, '2026-01-01', '2026-12-31');
        $accounts = [];
        foreach (['221' => 'asset', '518' => 'expense'] as $code => $type) {
            $pdo->prepare('INSERT INTO chart_of_accounts(supplier_id, account_code, name, account_type) VALUES (?, ?, ?, ?)')->execute([$supplier, (string) $code, 'Synthetic ' . $code, $type]);
            $accounts[(string) $code] = (int) $pdo->lastInsertId();
        }
        $pdo->prepare("INSERT INTO clients(supplier_id, company_name, street, city, zip, country_id, main_email, language, currency_default_id, is_customer, is_vendor) VALUES (?, 'Synthetic provider', 'Test', 'Test', '10000', 203, 'provider@example.test', 'cs', ?, 0, 1)")
            ->execute([$supplier, (int) $pdo->query('SELECT id FROM currencies ORDER BY id LIMIT 1')->fetchColumn()]);
        $provider = (int) $pdo->lastInsertId();
        $lines = [];
        foreach (['600.00', '600.00'] as $amount) {
            $pdo->prepare("INSERT INTO journal_entries(supplier_id, period_id, entry_date, source_type, posted_at) VALUES (?, ?, '2026-05-01', 'manual', NOW())")->execute([$supplier, $period]);
            $entry = (int) $pdo->lastInsertId();
            $pdo->prepare("INSERT INTO journal_entry_lines(supplier_id, entry_id, line_no, account_id, side, amount) VALUES (?, ?, 0, ?, 'debit', ?), (?, ?, 1, ?, 'credit', ?)")
                ->execute([$supplier, $entry, $accounts['518'], $amount, $supplier, $entry, $accounts['221'], $amount]);
            $q = $pdo->prepare("SELECT id FROM journal_entry_lines WHERE entry_id = ? AND side = 'debit'");
            $q->execute([$entry]);
            $lines[] = (int) $q->fetchColumn();
        }
        $workA = self::service($a);
        $workB = self::service($b);
        $input = ['provider_id' => $provider, 'kind' => 'gift', 'title' => 'Synthetic gift', 'contract_ref' => null, 'budget_cents' => 100000,
            'valid_from' => '2026-01-01', 'valid_to' => '2026-12-31', 'activity_kind_ids' => [], 'account_prefixes' => [], 'legacy_source_key' => null];
        $source = $workA->create($supplier, $period, $input, $actor)['source']['id'];
        $other = $workA->create($supplier, $period, ['title' => 'Synthetic second gift'] + $input, $actor)['source']['id'];
        $pdo->commit();

        // Uživatel B si načte stav (snímek transakce) dřív, než A potvrdí.
        $b->pdo()->beginTransaction();
        self::assertSame(100000, $workB->detail($supplier, $period, $source)['totals']['remaining_cents']);

        $pdo->beginTransaction();
        $workA->allocate($supplier, $period, $source, [['line_id' => $lines[0], 'amount_cents' => 60000]], $actor);

        // B čeká na zámek období, který drží nepotvrzený zápis A, i když přiřazuje týž řádek jinému zdroji.
        $b->pdo()->exec('SET SESSION innodb_lock_wait_timeout = 1');
        foreach ([[$source, $lines[1]], [$other, $lines[0]]] as [$target, $line]) {
            try {
                $workB->allocate($supplier, $period, $target, [['line_id' => $line, 'amount_cents' => 100]], $actor);
                self::fail('Souběžný zápis musí čekat na zámek.');
            } catch (\PDOException $e) {
                self::assertTrue(TransactionFailure::lockConflict($e), $e->getMessage());
            }
        }
        // Akce převede zámek na 409 funding_work_busy, ne na chybu serveru.
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST', '/api/accounting/periods/' . $period . '/funding-work/sources/' . $source . '/allocations')
            ->withAttribute(\MyInvoice\Middleware\SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplier)
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_USER, ['id' => $actor, 'role' => 'staff'])
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute('auth.effective_role', new \MyInvoice\Security\EffectiveRole(92, 'Synthetic writer', 'staff', true, ['accounting' => 2]))
            ->withParsedBody(['items' => [['line_id' => $lines[1], 'amount_cents' => 100]]]);
        $response = (new \MyInvoice\Action\Nonprofit\FundingWorkAction($workB))->allocate($request, (new \Slim\Psr7\Factory\ResponseFactory())->createResponse(), ['id' => (string) $period, 'sid' => (string) $source]);
        self::assertSame(409, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('funding_work_busy', json_decode((string) $response->getBody(), true)['error']['code']);
        $pdo->commit();

        // Po potvrzení A: B se starším snímkem vidí přiřazení A (zamykací čtení) a dostane zůstatek.
        try {
            $workB->allocate($supplier, $period, $source, [['line_id' => $lines[1], 'amount_cents' => 50000]], $actor);
            self::fail('Rozpočet zdroje nesmí souběhem přetéct.');
        } catch (FundingWorkException $e) {
            self::assertSame('funding_work_budget_exceeded', $e->errorCode);
            self::assertSame(40000, $e->extra['remaining_cents']);
        }
        try {
            $workB->allocate($supplier, $period, $other, [['line_id' => $lines[0], 'amount_cents' => 1]], $actor);
            self::fail('Kapacita řádku nesmí souběhem přetéct.');
        } catch (FundingWorkException $e) {
            self::assertSame('funding_work_capacity_exceeded', $e->errorCode);
            self::assertSame(0, $e->extra['capacity_cents']);
        }
        $workB->allocate($supplier, $period, $source, [['line_id' => $lines[1], 'amount_cents' => 40000]], $actor);
        $b->pdo()->commit();
        self::assertSame(0, $workA->detail($supplier, $period, $source)['totals']['remaining_cents']);
        $q = $pdo->prepare("SELECT COALESCE(SUM(amount_cents), 0) FROM nonprofit_funding_work_allocations WHERE supplier_id = ? AND source_id = ? AND status = 'active'");
        $q->execute([$supplier, $source]);
        self::assertSame(100000, (int) $q->fetchColumn());

        // Dvojí odeslání formuláře nového zdroje: druhé čeká a pak dostane už založený zdroj.
        $pdo->beginTransaction();
        $twice = $workA->create($supplier, $period, ['title' => 'Synthetic double'] + $input, $actor, 'form-double')['source']['id'];
        try {
            $workB->create($supplier, $period, ['title' => 'Synthetic double'] + $input, $actor, 'form-double');
            self::fail('Souběžné založení musí čekat na zámek.');
        } catch (\PDOException $e) {
            self::assertTrue(TransactionFailure::lockConflict($e), $e->getMessage());
        }
        $pdo->commit();
        self::assertSame($twice, $workB->create($supplier, $period, ['title' => 'Synthetic double'] + $input, $actor, 'form-double')['source']['id']);

        // Souběžné odeslání, které při hledání klíče první zdroj ještě nevidělo: zápis narazí na klíč a vrátí tentýž zdroj, jiné údaje odmítne.
        $b->pdo()->beginTransaction();
        $b->pdo()->query('SELECT COUNT(*) FROM nonprofit_funding_work_sources')->fetchColumn();
        $raced = $workA->create($supplier, $period, ['title' => 'Synthetic raced'] + $input, $actor, 'form-raced')['source']['id'];
        $createdBefore = new \ReflectionMethod($workB, 'createdBefore');
        self::assertNull($createdBefore->invoke($workB, $supplier, 'form-raced', str_repeat('0', 64)), 'Druhé spojení zdroj ve svém snímku nevidí.');
        try {
            $workB->create($supplier, $period, ['title' => 'Synthetic changed'] + $input, $actor, 'form-raced');
            self::fail('Jiné údaje pod týmž klíčem.');
        } catch (FundingWorkException $e) {
            self::assertSame(['funding_work_idempotency_conflict', $raced], [$e->errorCode, $e->extra['source_id']]);
        }
        $b->pdo()->rollBack();

        // Zdroj z dimenzí (#403): B čeká, než A zdroj uloží, a pak vidí, že jeho nárok řádek vyčerpal.
        $pdo->prepare("INSERT INTO dimension_types(supplier_id, code, name) VALUES (?, 'syn_akce', 'Synthetic action')")->execute([$supplier]);
        $type = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO dimension_values(type_id, supplier_id, code, name) VALUES (?, ?, 'A', 'Synthetic A')")->execute([$type, $supplier]);
        $value = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO journal_entries(supplier_id, period_id, entry_date, source_type, posted_at) VALUES (?, ?, '2026-05-01', 'manual', NOW())")->execute([$supplier, $period]);
        $entry = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO journal_entry_lines(supplier_id, entry_id, line_no, account_id, side, amount) VALUES (?, ?, 1, ?, 'credit', 100), (?, ?, 0, ?, 'debit', 100)")->execute([$supplier, $entry, $accounts['221'], $supplier, $entry, $accounts['518']]);
        $q = $pdo->prepare("SELECT id FROM journal_entry_lines WHERE entry_id = ? AND side = 'debit'");
        $q->execute([$entry]);
        $line = (int) $q->fetchColumn();
        $pdo->prepare("INSERT INTO journal_entry_line_dimensions(supplier_id, line_id, dimension_type_id, dimension_value_id, assignment_origin) VALUES (?, ?, ?, ?, 'explicit')")->execute([$supplier, $line, $type, $value]);
        $pdo->beginTransaction();
        $grant = $workA->create($supplier, $period, ['title' => 'Synthetic grant', 'conditions' => ['action' => [['type_id' => $type, 'value_id' => $value]], 'funded' => []]] + $input, $actor)['source']['id'];
        try {
            $workB->allocate($supplier, $period, $other, [['line_id' => $line, 'amount_cents' => 1]], $actor);
            self::fail('Souběžný zápis musí čekat na zámek.');
        } catch (\PDOException $e) {
            self::assertTrue(TransactionFailure::lockConflict($e), $e->getMessage());
        }
        $pdo->commit();
        try {
            $workB->allocate($supplier, $period, $other, [['line_id' => $line, 'amount_cents' => 1]], $actor);
            self::fail('Nárok z dimenzí a ruční vazba nesmí souběhem přetéct.');
        } catch (FundingWorkException $e) {
            self::assertSame(['funding_work_capacity_exceeded', 0, [$grant]], [$e->errorCode, $e->extra['capacity_cents'], $e->extra['source_ids']]);
        }
        // Dvě uložení nad stejným stavem: druhé narazí, i když ruční částka při otevření okna ještě nebyla.
        $seen = ['line_id' => $line, 'reason' => 'Synthetic', 'expected_version' => null, 'seen_net_cents' => 10000, 'seen_claimed_cents' => 10000, 'seen_action_cents' => 10000];
        $workB->saveException($supplier, $period, $grant, ['amount_cents' => 4000] + $seen, $actor);
        try {
            $workA->saveException($supplier, $period, $grant, ['amount_cents' => 5000] + $seen, $actor);
            self::fail('Druhé uložení nad starým stavem musí skončit konfliktem.');
        } catch (FundingWorkException $e) {
            self::assertSame(['funding_work_version_conflict', 4000, 10000], [$e->errorCode, $e->extra['current']['claimed_cents'], $e->extra['current']['action_cents']]);
        }
        self::assertSame(4000, $workA->detail($supplier, $period, $grant)['totals']['dimension']['claimed_cents']);

        // Přehled, náhled nového i měněného zdroje, detail, souhrny a nabídka počítají náklady bez zámků: druhé spojení mezitím zamkne období i firmu,
        // zaúčtuje ruční zápis účtovací službou a uloží týž i jiný zdroj.
        $journalB = self::container($b)->get(ManualJournalEntryService::class);
        $free = 0;
        $probe = new class($pdo, function () use ($b, $workB, $journalB, $supplier, $period, $grant, $other, $seen, $lines, $actor, &$free): void {
            $second = $b->pdo();
            $second->beginTransaction();
            foreach (['accounting_periods' => $period, 'supplier' => $supplier, 'clients' => (int) $second->query("SELECT provider_id FROM nonprofit_funding_work_sources WHERE id = $grant")->fetchColumn()] as $table => $id) $second->query("SELECT id FROM $table WHERE id = $id FOR UPDATE")->fetchAll();
            $posted = $journalB->post($supplier, [['account_code' => '518', 'side' => 'debit', 'amount' => 10.0], ['account_code' => '221', 'side' => 'credit', 'amount' => 10.0]],
                ['entry_date' => '2026-05-02', 'description' => 'Synthetic', 'document_no' => null]);
            self::assertNotFalse($second->query("SELECT posted_at FROM journal_entries WHERE id = $posted AND posted_at IS NOT NULL")->fetchColumn());
            $workB->saveException($supplier, $period, $grant, ['amount_cents' => 3000, 'seen_claimed_cents' => 4000, 'expected_version' => 1] + $seen, $actor);
            $workB->allocate($supplier, $period, $other, [['line_id' => $lines[1], 'amount_cents' => 100]], $actor);
            $second->rollBack();
            ++$free;
        }) extends PDO {
            /** Dotaz, u kterého se ozve druhé spojení. */
            public string $at = 'journal_entry_line_dimensions';

            public function __construct(private readonly PDO $inner, private readonly \Closure $check) {}

            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                if (str_contains($query, $this->at)) ($this->check)();
                return $this->inner->prepare($query, $options);
            }

            public function query(string $query, ?int $fetchMode = null, mixed ...$args): \PDOStatement|false
            {
                return $fetchMode === null ? $this->inner->query($query) : $this->inner->query($query, $fetchMode, ...$args);
            }

            public function exec(string $statement): int|false
            {
                return $this->inner->exec($statement);
            }

            public function inTransaction(): bool
            {
                return $this->inner->inTransaction();
            }

            public function beginTransaction(): bool
            {
                return $this->inner->beginTransaction();
            }

            public function commit(): bool
            {
                return $this->inner->commit();
            }

            public function rollBack(): bool
            {
                return $this->inner->rollBack();
            }

            public function lastInsertId(?string $name = null): string|false
            {
                return $this->inner->lastInsertId($name);
            }
        };
        $property = new \ReflectionProperty(Connection::class, 'pdo');
        $property->setValue($a, $probe);
        try {
            $conditions = ['action' => [['type_id' => $type, 'value_id' => $value]], 'funded' => []];
            $preview = $workA->preview($supplier, $period, null, ['title' => 'Synthetic preview', 'conditions' => $conditions] + $input, null, [], $actor);
            $version = $workA->detail($supplier, $period, $grant, costs: false)['source']['row_version'];
            $reads = [
                'zúžení zdroje' => fn(): array => $workA->preview($supplier, $period, $grant, ['valid_to' => '2026-04-30', 'conditions' => $conditions] + $input, $version, [], $actor),
                'zapnutí podmínek' => fn(): array => $workA->preview($supplier, $period, $source, ['conditions' => $conditions] + $input, 1, [], $actor),
                'detail' => fn(): array => $workA->detail($supplier, $period, $grant),
                'souhrny' => fn(): array => $workA->sourceTotals($supplier, $period, [$grant]),
                'nabídka' => fn(): array => $workA->costCandidates($supplier, $period, $other, '', 1),
            ];
            $checked = [$free];
            $free = 0;
            $probe->at = 'nonprofit_funding_work_allocations';
            $workA->overview($supplier, $period);
            $checked['přehled'] = $free;
            $probe->at = 'journal_entry_line_dimensions';
            foreach ($reads as $name => $read) {
                $free = 0;
                $read();
                $checked[$name] = $free;
            }
        } finally {
            $property->setValue($a, $pdo);
        }
        self::assertSame(10000, $preview['after']['dimension']['claimed_cents']);
        self::assertGreaterThan(0, min($checked), (string) json_encode($checked));
        self::assertFalse($pdo->inTransaction());
    }

    private static function service(Connection $db): FundingWorkService
    {
        return self::container($db)->get(FundingWorkService::class);
    }

    private static function container(Connection $db): ContainerInterface
    {
        $container = Bootstrap::buildContainer();
        $container->set(Connection::class, $db);
        return $container;
    }
}
