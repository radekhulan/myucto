<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Action\Accounting\AccountingPeriodAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\DepreciationEntryRepository;
use MyInvoice\Service\Accounting\AccountingPeriodProvisioner;
use MyInvoice\Service\Accounting\Assets\AssetService;
use MyInvoice\Service\Accounting\Assets\DepreciationPostingService;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Closing\ClosingService;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Tax\Return\DppoReturnDataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Prodloužené první účetní období (§ 3 odst. 2 ZoÚ): firma vzniklá 10. 11. 2096 smí vést
 * první období do 31. 12. 2097. Label je rok konce (2097) — za ten se podává DPPO
 * (§ 21a písm. d) ZDP) a jediný roční daňový odpis.
 *
 * Izolovaný supplier, transakce s rollbackem v tearDown, soft-skip bez cfg.php.
 */
#[Group('integration')]
final class ProlongedFirstPeriodTest extends TestCase
{
    private const FOUNDED = '2096-11-10';
    private const PROLONGED_END = '2097-12-31';

    private Connection $db;
    private AccountingPeriodAction $action;
    private AccountingPeriodRepository $periods;
    private PostingService $posting;
    private AccountingPeriodProvisioner $provisioner;
    private AssetService $assets;
    private DepreciationPostingService $depPosting;
    private DepreciationEntryRepository $depEntries;
    private DppoReturnDataProvider $dppo;
    private ClosingService $closing;

    private int $supplierId = 0;
    private int $userId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        try {
            $container = Bootstrap::buildContainer();
            $this->db          = $container->get(Connection::class);
            $this->action      = $container->get(AccountingPeriodAction::class);
            $this->periods     = $container->get(AccountingPeriodRepository::class);
            $this->posting     = $container->get(PostingService::class);
            $this->provisioner = $container->get(AccountingPeriodProvisioner::class);
            $this->assets      = $container->get(AssetService::class);
            $this->depPosting  = $container->get(DepreciationPostingService::class);
            $this->depEntries  = $container->get(DepreciationEntryRepository::class);
            $this->dppo        = $container->get(DppoReturnDataProvider::class);
            $this->closing     = $container->get(ClosingService::class);
            $seeder            = $container->get(ChartOfAccountsSeeder::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $currencyId   = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $vatRateId    = (int) ($pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $czId         = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        if ($this->userId === 0 || $currencyId === 0 || $vatRateId === 0 || $czId === 0) {
            $this->markTestSkipped('Chybí základní data (user/currency/vat_rate/country) v DB.');
        }

        $pdo->beginTransaction();
        $this->inTx = true;

        $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id, accounting_mode, accounting_enabled)
             VALUES (?, "Testovací 1", "Praha", "11000", ?, "prolonged-period@example.com", ?, ?, "double_entry", 1)'
        )->execute(['Vznik v listopadu s.r.o.', $czId, $currencyId, $vatRateId]);
        $this->supplierId = (int) $pdo->lastInsertId();
        $seeder->seedForSupplier($this->supplierId);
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

    public function testFirstPeriodIsProlongedToEndOfNextYear(): void
    {
        $id = $this->autoCreatedYear();

        $res = $this->patch($id, ['starts_on' => self::FOUNDED, 'ends_on' => self::PROLONGED_END]);

        self::assertSame(200, $res['status'], json_encode($res['body']));
        $period = $this->periods->findById($this->supplierId, $id);
        self::assertSame([2097, self::FOUNDED, self::PROLONGED_END],
            [(int) $period['fiscal_year'], $period['starts_on'], $period['ends_on']]);
        $startsOn = $this->db->pdo()->prepare('SELECT accounting_starts_on FROM supplier WHERE id = ?');
        $startsOn->execute([$this->supplierId]);
        self::assertSame(self::FOUNDED, $startsOn->fetchColumn());

        $log = $this->db->pdo()->prepare(
            "SELECT payload FROM activity_log WHERE supplier_id = ? AND action = 'accounting.period_bounds_changed' AND entity_id = ?"
        );
        $log->execute([$this->supplierId, $id]);
        $payload = json_decode((string) $log->fetchColumn(), true);
        self::assertSame(['fiscal_year' => 2096, 'starts_on' => '2096-01-01', 'ends_on' => '2096-12-31'], $payload['from']);
        self::assertSame(['fiscal_year' => 2097, 'starts_on' => self::FOUNDED, 'ends_on' => self::PROLONGED_END], $payload['to']);

        // Zpět na řádný konec roku vzniku: label se vrátí na 2096.
        $res = $this->patch($id, ['ends_on' => '2096-12-31']);
        self::assertSame(200, $res['status'], json_encode($res['body']));
        self::assertSame(2096, (int) $this->periods->findById($this->supplierId, $id)['fiscal_year']);
    }

    public function testListOffersAllowedEndsOfFirstOpenPeriod(): void
    {
        $id = $this->autoCreatedYear();
        self::assertSame(200, $this->patch($id, ['starts_on' => self::FOUNDED])['status']);

        $req = (new ServerRequestFactory())
            ->createServerRequest('GET', '/api/accounting/periods')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin']);
        $resp = $this->action->list($req, new Psr7Response());
        $resp->getBody()->rewind();
        $rows = json_decode((string) $resp->getBody(), true);
        $first = array_values(array_filter($rows, static fn (array $p): bool => (int) $p['id'] === $id))[0] ?? null;

        self::assertNotNull($first, json_encode($rows));
        self::assertSame(1, $first['bounds_options']['fiscal_start_month']);
        self::assertSame([
            ['ends_on' => '2096-12-31', 'fiscal_year' => 2096, 'prolonged' => false],
            ['ends_on' => self::PROLONGED_END, 'fiscal_year' => 2097, 'prolonged' => true],
        ], $first['bounds_options']['ends']);
    }

    public function testForbiddenEndsAreRejected(): void
    {
        $id = $this->autoCreatedYear();

        // Vznik před posledními třemi měsíci roku: prodloužit nelze.
        $res = $this->patch($id, ['starts_on' => '2096-09-30', 'ends_on' => self::PROLONGED_END]);
        self::assertSame(422, $res['status']);
        self::assertSame('period_end_not_allowed', $res['body']['error']['code']);
        self::assertStringContainsString('§ 3 odst. 2', $res['body']['error']['message']);

        // Konec mimo konec účetního roku.
        $res = $this->patch($id, ['starts_on' => self::FOUNDED, 'ends_on' => '2097-06-30']);
        self::assertSame('period_end_not_allowed', $res['body']['error']['code']);
        $res = $this->patch($id, ['starts_on' => self::FOUNDED, 'ends_on' => '2098-12-31']);
        self::assertSame('period_end_not_allowed', $res['body']['error']['code']);

        $period = $this->periods->findById($this->supplierId, $id);
        self::assertSame(['2096-01-01', '2096-12-31', 2096], [$period['starts_on'], $period['ends_on'], (int) $period['fiscal_year']]);
    }

    public function testExistingNextYearBlocksProlongation(): void
    {
        $id = $this->autoCreatedYear();
        $this->periods->create($this->supplierId, 2097, '2097-01-01', '2097-12-31', 'posting');

        $res = $this->patch($id, ['starts_on' => self::FOUNDED, 'ends_on' => self::PROLONGED_END]);

        self::assertSame(409, $res['status']);
        self::assertSame('duplicate_period', $res['body']['error']['code']);
    }

    public function testOverlapWithOtherPeriodIsRejected(): void
    {
        $id = $this->autoCreatedYear();
        // Atypické navazující období s jiným labelem, které do prodloužení zasahuje.
        $this->periods->create($this->supplierId, 2098, '2097-12-01', '2098-12-31', 'import');

        $res = $this->patch($id, ['starts_on' => self::FOUNDED, 'ends_on' => self::PROLONGED_END]);

        self::assertSame(422, $res['status']);
        self::assertSame('period_overlap', $res['body']['error']['code']);
    }

    public function testEntriesOutsideNewBoundsBlockChange(): void
    {
        $id = $this->autoCreatedYear();
        $this->post('2096-03-01', 1000.00);

        $res = $this->patch($id, ['starts_on' => self::FOUNDED, 'ends_on' => self::PROLONGED_END]);
        self::assertSame(409, $res['status']);
        self::assertSame('entries_before_start', $res['body']['error']['code']);

        $this->db->pdo()->prepare('DELETE FROM journal_entries WHERE supplier_id = ?')->execute([$this->supplierId]);
        self::assertSame(200, $this->patch($id, ['starts_on' => self::FOUNDED, 'ends_on' => self::PROLONGED_END])['status']);
        $this->post('2097-06-15', 1000.00);

        $res = $this->patch($id, ['ends_on' => '2096-12-31']);
        self::assertSame(409, $res['status']);
        self::assertSame('entries_after_end', $res['body']['error']['code']);
        self::assertSame('2097-06-15', $res['body']['error']['last_entry_date']);
        self::assertSame(self::PROLONGED_END, $this->periods->findById($this->supplierId, $id)['ends_on']);
    }

    public function testLabelBoundDataBlocksRelabel(): void
    {
        $id = $this->autoCreatedYear();
        $this->db->pdo()->prepare(
            "INSERT INTO statement_notes (supplier_id, fiscal_year, section_key, content) VALUES (?, 2096, 'accounting_methods', 'Text')"
        )->execute([$this->supplierId]);

        $res = $this->patch($id, ['starts_on' => self::FOUNDED, 'ends_on' => self::PROLONGED_END]);

        self::assertSame(409, $res['status']);
        self::assertSame('period_label_data_exists', $res['body']['error']['code']);
        self::assertSame(['příloha v účetní závěrce'], $res['body']['error']['data']);
    }

    public function testClosedOrRunningActivationIsRejected(): void
    {
        $id = $this->autoCreatedYear();
        $this->db->pdo()->prepare("UPDATE supplier SET accounting_activation_status = 'running' WHERE id = ?")->execute([$this->supplierId]);
        $res = $this->patch($id, ['starts_on' => self::FOUNDED, 'ends_on' => self::PROLONGED_END]);
        self::assertSame(409, $res['status']);
        self::assertSame('activation_running', $res['body']['error']['code']);

        $this->db->pdo()->prepare("UPDATE supplier SET accounting_activation_status = 'completed' WHERE id = ?")->execute([$this->supplierId]);
        $this->db->pdo()->prepare("UPDATE accounting_periods SET status = 'closed' WHERE id = ?")->execute([$id]);
        $res = $this->patch($id, ['starts_on' => self::FOUNDED, 'ends_on' => self::PROLONGED_END]);
        self::assertSame(422, $res['status']);
        self::assertSame('period_not_open', $res['body']['error']['code']);
    }

    /** Řádek upravený podporou ručně (bez API) se chová stejně a jde jen posunout začátek. */
    public function testStartOnlyChangeOfProlongedPeriodKeepsLabel(): void
    {
        $id = $this->periods->create($this->supplierId, 2097, self::FOUNDED, self::PROLONGED_END, 'setup');

        $res = $this->patch($id, ['starts_on' => '2096-10-05']);

        self::assertSame(200, $res['status'], json_encode($res['body']));
        $period = $this->periods->findById($this->supplierId, $id);
        self::assertSame(['2096-10-05', self::PROLONGED_END, 2097], [$period['starts_on'], $period['ends_on'], (int) $period['fiscal_year']]);
        self::assertSame('period_end_not_allowed', $this->patch($id, ['starts_on' => '2096-09-01'])['body']['error']['code']);
    }

    public function testCreateAcceptsProlongedFirstPeriodOnly(): void
    {
        $res = $this->create(2096, self::FOUNDED, self::PROLONGED_END);
        self::assertSame(422, $res['status']);
        self::assertSame('validation_failed', $res['body']['error']['code']);

        $res = $this->create(2097, '2096-09-01', self::PROLONGED_END);
        self::assertSame('period_end_not_allowed', $res['body']['error']['code']);

        $res = $this->create(2097, self::FOUNDED, self::PROLONGED_END);
        self::assertSame(201, $res['status'], json_encode($res['body']));

        // Další období delší než rok už první není.
        $res = $this->create(2099, '2098-01-01', '2099-12-31');
        self::assertSame('period_end_not_allowed', $res['body']['error']['code']);
    }

    /**
     * Konec do konce: zápisy v listopadu 2096 i červnu 2097 patří do jednoho období 2097,
     * majetek zařazený 20. 11. 2096 má za celé období jediný roční daňový odpis, DPPO
     * podklady nesou skutečné hranice a uzávěrka otevře 1. 1. – 31. 12. 2098.
     */
    public function testProlongedPeriodEndToEnd(): void
    {
        $id = $this->autoCreatedYear();
        self::assertSame(200, $this->patch($id, ['starts_on' => self::FOUNDED, 'ends_on' => self::PROLONGED_END])['status']);

        $nov = $this->post('2096-11-20', 1000.00);
        $jun = $this->post('2097-06-15', 2000.00);
        self::assertSame([$id, $id], [$this->periodOfEntry($nov), $this->periodOfEntry($jun)]);
        $this->post('2096-12-31', 500.00);
        self::assertCount(1, $this->periods->listForTenant($this->supplierId), 'Žádné duplicitní období 2096 ani 2097.');
        $retention = new \MyInvoice\Service\Accounting\RetentionGuard($this->db, new \MyInvoice\Repository\RetentionHoldRepository($this->db));
        self::assertSame(2097, $retention->periodYearOfDate($this->supplierId, '2096-11-20'));
        self::assertSame(2096, $retention->periodYearOfDate($this->supplierId, '2096-03-01'));

        $calendar = $this->periods->fiscalCalendar($this->supplierId);
        self::assertTrue($calendar->isCalendar());
        self::assertSame(2097, $calendar->fiscalYearOfDate('2096-12-01'));
        self::assertSame(['fiscal_year' => 2098, 'starts_on' => '2098-01-01', 'ends_on' => '2098-12-31'],
            $this->provisioner->boundsForDate($this->supplierId, '2098-02-01'));
        self::assertSame(['fiscal_year' => 2097, 'starts_on' => self::FOUNDED, 'ends_on' => self::PROLONGED_END],
            $this->provisioner->boundsForDate($this->supplierId, '2096-12-15'));

        $created = $this->assets->create($this->supplierId, [
            'inventory_number' => 'M-PRO-001',
            'name' => 'Stroj zařazený po vzniku',
            'input_price' => 100000.00,
            'acquisition_date' => '2096-11-20',
            'put_into_use_date' => '2096-11-20',
            'status' => 'in_use',
            'tax_method' => 'straight',
            'tax_group' => 1,
            'acc_useful_life_months' => 36,
        ], ['user_id' => $this->userId]);
        $assetId = (int) $created['asset']['id'];
        $plan = $this->assets->plan($this->supplierId, $assetId);
        self::assertSame([2097, 2098, 2099], array_slice(array_column($plan['tax'], 'fiscal_year'), 0, 3));
        self::assertSame(2097, $plan['accounting'][0]['fiscal_year']);
        self::assertSame(13, $plan['accounting'][0]['months_count']);

        $this->depPosting->bookYear($this->supplierId, 2097, ['posted_by' => $this->userId]);
        self::assertNull($this->depEntries->findYear($assetId, 'tax', 2096));
        $tax = $this->depEntries->findYear($assetId, 'tax', 2097);
        self::assertSame(20000.0, (float) $tax['amount']);
        $accounting = $this->depEntries->findYear($assetId, 'accounting', 2097);
        self::assertNotNull($accounting);
        self::assertSame(13, (int) $accounting['months_count']);

        $data = $this->dppo->gather($this->supplierId, 2097);
        self::assertSame(['id' => $id, 'starts_on' => self::FOUNDED, 'ends_on' => self::PROLONGED_END, 'is_first' => true], $data['period']);
        self::assertEqualsWithDelta(3500.00 - (float) $accounting['amount'], $data['vh'], 0.001);
        self::assertSame(20000.0, (float) $data['depreciation']['tax']);

        $this->driveClose($id);
        $this->closing->closeBooks($this->supplierId, $id, $this->rv($id), $this->meta());
        $open = $this->closing->openNext($this->supplierId, $id, $this->rv($id), $this->meta());
        self::assertNotEmpty($open);
        $next = $this->periods->findByYear($this->supplierId, 2098);
        self::assertNotNull($next);
        self::assertSame(['2098-01-01', '2098-12-31'], [$next['starts_on'], $next['ends_on']]);
        self::assertCount(2, $this->periods->listForTenant($this->supplierId));

        // Počáteční stav 311 v roce 2098 = obě pohledávky prodlouženého období.
        $stmt = $this->db->pdo()->prepare(
            "SELECT COALESCE(SUM(CASE WHEN l.side = 'debit' THEN l.amount ELSE -l.amount END), 0)
               FROM journal_entry_lines l
               JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
               JOIN chart_of_accounts a ON a.id = l.account_id
              WHERE l.supplier_id = ? AND e.period_id = ? AND a.account_code LIKE '311%'"
        );
        $stmt->execute([$this->supplierId, (int) $next['id']]);
        self::assertEqualsWithDelta(3500.00, (float) $stmt->fetchColumn(), 0.001);
    }

    private function autoCreatedYear(): int
    {
        $id = $this->periods->create($this->supplierId, 2096, '2096-01-01', '2096-12-31', 'setup');
        $this->db->pdo()->prepare('UPDATE supplier SET accounting_starts_on = ? WHERE id = ?')->execute(['2096-01-01', $this->supplierId]);
        return $id;
    }

    private function post(string $date, float $amount): int
    {
        $result = $this->posting->postDocument($this->supplierId, 'manual', null, [
            ['account_code' => '311', 'side' => 'debit', 'amount' => $amount],
            ['account_code' => '602', 'side' => 'credit', 'amount' => $amount],
        ], ['entry_date' => $date, 'posted_by' => $this->userId]);
        return is_array($result) ? (int) ($result['id'] ?? $result['entry_id'] ?? 0) : (int) $result;
    }

    private function periodOfEntry(int $entryId): int
    {
        $stmt = $this->db->pdo()->prepare('SELECT period_id FROM journal_entries WHERE id = ? AND supplier_id = ?');
        $stmt->execute([$entryId, $this->supplierId]);
        return (int) $stmt->fetchColumn();
    }

    private function driveClose(int $pid): void
    {
        $sid = $this->supplierId;
        $this->closing->start($sid, $pid, $this->rv($pid), $this->meta());
        $this->closing->runPrecheck($sid, $pid, $this->rv($pid), $this->meta());
        $this->closing->confirmStep($sid, $pid, 'depreciation', 'skipped', null, $this->rv($pid), $this->meta());
        $this->closing->runFxRevaluation($sid, $pid, [], $this->rv($pid), $this->meta());
        $this->closing->confirmStep($sid, $pid, 'estimates', 'skipped', null, $this->rv($pid), $this->meta());
        $this->closing->confirmStep($sid, $pid, 'deferrals', 'skipped', null, $this->rv($pid), $this->meta());
        $this->closing->confirmStep($sid, $pid, 'provisions', 'skipped', null, $this->rv($pid), $this->meta());
        $this->closing->confirmStep($sid, $pid, 'income_tax', 'skipped', null, $this->rv($pid), $this->meta());
        $items = [];
        foreach ($this->closing->inventoryPreview($sid, $pid)['rows'] as $r) {
            $items[(int) $r['account_id']] = ['counted_balance' => (float) $r['book_balance'], 'resolution' => 'resolved', 'note' => null];
        }
        $this->closing->saveInventory($sid, $pid, $this->rv($pid), ['complete' => true], $items, ['user_id' => $this->userId]);
    }

    private function rv(int $id): int
    {
        return (int) $this->periods->findById($this->supplierId, $id)['row_version'];
    }

    /** @return array{user_id:int, posted_by:int} */
    private function meta(): array
    {
        return ['user_id' => $this->userId, 'posted_by' => $this->userId];
    }

    /**
     * @param array<string,string> $bounds
     * @return array{status:int, body:array<string,mixed>}
     */
    private function patch(int $id, array $bounds): array
    {
        $req = (new ServerRequestFactory())
            ->createServerRequest('PATCH', '/api/accounting/periods/' . $id)
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withParsedBody($bounds + ['row_version' => $this->rv($id)]);
        return $this->decode($this->action->updateStart($req, new Psr7Response(), ['id' => (string) $id]));
    }

    /** @return array{status:int, body:array<string,mixed>} */
    private function create(int $year, string $startsOn, string $endsOn): array
    {
        $req = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/accounting/periods')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withParsedBody(['fiscal_year' => $year, 'starts_on' => $startsOn, 'ends_on' => $endsOn]);
        return $this->decode($this->action->create($req, new Psr7Response()));
    }

    /** @return array{status:int, body:array<string,mixed>} */
    private function decode(\Psr\Http\Message\ResponseInterface $resp): array
    {
        $resp->getBody()->rewind();
        $decoded = json_decode((string) $resp->getBody(), true);
        return ['status' => $resp->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }
}
