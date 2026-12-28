<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Action\Accounting\AccountingPeriodAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\AssetRepository;
use MyInvoice\Service\Accounting\AccountingPeriodDeletion;
use MyInvoice\Service\Accounting\AccountingPeriodProvisioner;
use MyInvoice\Service\Accounting\Assets\AssetService;
use MyInvoice\Service\Accounting\Assets\DepreciationPostingService;
use MyInvoice\Service\Accounting\Assets\ImportedPlanRevisionService;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Closing\ClosingException;
use MyInvoice\Service\Accounting\Closing\ClosingService;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Tax\Return\DppoFilingDeadline;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;
use Symfony\Component\Clock\MockClock;

/**
 * Návrat z hospodářského roku na kalendářní (§ 3 odst. 2 ZoÚ): po roce 1. 7. 2096 - 30. 6. 2097
 * následuje přechodné období 1. 7. - 31. 12. 2097 a dál kalendářní roky, i když v nastavení
 * firmy zůstal začátek účetního roku v červenci.
 *
 * Izolovaný supplier, transakce s rollbackem v tearDown, soft-skip bez cfg.php.
 */
#[Group('integration')]
final class FiscalYearReturnToCalendarTest extends TestCase
{
    private Connection $db;
    private AccountingPeriodAction $action;
    private AccountingPeriodRepository $periods;
    private AssetService $assets;
    private ClosingService $closing;
    private \Psr\Container\ContainerInterface $container;

    private int $supplierId = 0;
    private int $userId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        try {
            $this->container = Bootstrap::buildContainer();
            $this->db = $this->container->get(Connection::class);
            $this->action = $this->container->get(AccountingPeriodAction::class);
            $this->periods = $this->container->get(AccountingPeriodRepository::class);
            $this->assets = $this->container->get(AssetService::class);
            $this->closing = $this->container->get(ClosingService::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $currencyId = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $vatRateId = (int) ($pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $czId = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        if ($this->userId === 0 || $currencyId === 0 || $vatRateId === 0 || $czId === 0) {
            $this->markTestSkipped('Chybí základní data (user/currency/vat_rate/country) v DB.');
        }

        $pdo->beginTransaction();
        $this->inTx = true;
        $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id,
                                   accounting_mode, accounting_enabled, fiscal_year_start_month)
             VALUES (?, "Testovací 1", "Praha", "11000", ?, "fiscal-return@example.com", ?, ?, "double_entry", 1, 7)'
        )->execute(['Návrat na kalendář s.r.o.', $czId, $currencyId, $vatRateId]);
        $this->supplierId = (int) $pdo->lastInsertId();
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->supplierId);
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

    public function testCalendarYearFollowsTransitionalPeriod(): void
    {
        $this->periods->create($this->supplierId, 2096, '2096-07-01', '2097-06-30');
        self::assertSame(201, $this->create(2097, '2097-07-01', '2097-12-31')['status']);

        self::assertSame(
            ['fiscal_year' => 2098, 'starts_on' => '2098-01-01', 'ends_on' => '2098-12-31'],
            $this->container->get(AccountingPeriodProvisioner::class)->boundsForDate($this->supplierId, '2098-02-01'),
        );
        $res = $this->create(2098, '2098-01-01', '2098-12-31');
        self::assertSame(201, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE));

        $calendar = $this->periods->fiscalCalendar($this->supplierId);
        self::assertTrue($calendar->isCalendar());
        self::assertSame(
            [2095, 2096, 2096, 2097, 2097, 2098, 2099],
            array_map($calendar->fiscalYearOfDate(...), ['2096-06-30', '2096-07-01', '2097-06-30', '2097-07-01', '2097-12-31', '2098-01-01', '2099-05-05']),
        );
    }

    public function testReturnForTransitionalPeriodIsDueInThreeMonths(): void
    {
        $this->create(2096, '2096-07-01', '2097-06-30');
        $this->create(2097, '2097-07-01', '2097-12-31');
        $this->create(2098, '2098-01-01', '2098-12-31');
        $deadline = new DppoFilingDeadline($this->db);
        $this->db->pdo()->prepare('INSERT INTO accounting_supplier_settings (supplier_id, statutory_audit) VALUES (?, 1)
            ON DUPLICATE KEY UPDATE statutory_audit = 1')->execute([$this->supplierId]);

        self::assertSame('2098-04-01', $deadline->forPeriodEnd($this->supplierId, '2097-12-31'), '§ 38ma odst. 2 ZDP, audit lhůtu neprodlužuje');
        self::assertSame('2098-01-02', $deadline->forPeriodEnd($this->supplierId, '2097-06-30'));
        self::assertSame('2099-07-01', $deadline->forPeriodEnd($this->supplierId, '2098-12-31'));
    }

    public function testMistakenTransitionalPeriodCanBeDeleted(): void
    {
        $this->periods->create($this->supplierId, 2096, '2096-07-01', '2097-06-30');
        $this->db->pdo()->prepare('UPDATE supplier SET fiscal_year_start_month = 1 WHERE id = ?')->execute([$this->supplierId]);
        $id = (int) $this->create(2097, '2097-07-01', '2097-12-31')['body']['id'];

        $this->container->get(AccountingPeriodDeletion::class)
            ->delete($this->supplierId, $id, (int) $this->periods->findById($this->supplierId, $id)['row_version']);

        self::assertSame(7, $this->periods->fiscalCalendar($this->supplierId)->startMonth());
    }

    /** § 26 odst. 7 písm. a) bod 3 ZDP: ke dni před změnou účetního období jen polovina ročního odpisu. */
    public function testTransitionalPeriodTakesHalfOfTaxDepreciationAndItsOwnMonths(): void
    {
        $this->periods->create($this->supplierId, 2096, '2096-07-01', '2097-06-30');
        $this->periods->create($this->supplierId, 2097, '2097-07-01', '2097-12-31');
        $this->periods->create($this->supplierId, 2098, '2098-01-01', '2098-12-31');

        $straight = $this->asset('straight', '2096-08-10');
        $plan = $this->assets->plan($this->supplierId, $straight);
        self::assertSame(
            [[2096, 11000.0, false], [2097, 11125.0, true], [2098, 22250.0, false]],
            $this->taxHead($plan),
        );
        self::assertSame(
            [2096 => 10, 2097 => 6, 2098 => 12],
            array_slice(array_column($plan['accounting'], 'months_count', 'fiscal_year'), 0, 3, true),
        );

        // Zrychleně: 2 * 80 000 / (6 - 1) / 2 = 16 000, další rok 2 * 64 000 / (6 - 2) = 32 000.
        self::assertSame(
            [[2096, 20000.0, false], [2097, 16000.0, true], [2098, 32000.0, false]],
            $this->taxHead($this->assets->plan($this->supplierId, $this->asset('accelerated', '2096-08-10'))),
        );

        $acquired = $this->assets->plan($this->supplierId, $this->asset('straight', '2097-08-10'))['tax'][0];
        self::assertSame([2097, 11000.0], [$acquired['fiscal_year'], (float) $acquired['amount']]);
        self::assertStringContainsString('§ 26 odst. 6 a 7', (string) $acquired['note']);

        foreach ([2096, 2097] as $year) {
            $this->container->get(DepreciationPostingService::class)->bookYear($this->supplierId, $year, ['posted_by' => $this->userId]);
        }
        $booked = $this->db->pdo()->prepare(
            "SELECT amount, is_half FROM depreciation_entries WHERE asset_id = ? AND kind = 'tax' AND fiscal_year = 2097"
        );
        $booked->execute([$straight]);
        self::assertSame(['11125.00', 1], array_values($booked->fetch(\PDO::FETCH_ASSOC)));
    }

    /** Převzatý plán je členěný podle roku, který platil při převodu; návrat na kalendářní rok ho nesmí zneplatnit. */
    public function testImportedPlanSurvivesReturnToCalendarYear(): void
    {
        $this->periods->create($this->supplierId, 2096, '2096-07-01', '2097-06-30');
        $months = [];
        for ($i = 0; $i < 24; $i++) {
            $months[] = ['month' => sprintf('%04d-%02d', intdiv(2096 * 12 + 6 + $i, 12), (6 + $i) % 12 + 1), 'amount_cents' => 100000];
        }
        $id = (int) $this->assets->createImported($this->supplierId, [
            'inventory_number' => 'SYN-RETURN', 'name' => 'Syntetický software', 'kind' => 'intangible',
            'asset_account_code' => '013', 'accumulated_account_code' => '073', 'acquisition_account_code' => '041',
            'input_price' => 24000.0, 'acquisition_date' => '2096-06-03', 'put_into_use_date' => '2096-06-05', 'status' => 'in_use',
            'tax_method' => 'by_accounting', 'acc_method' => 'straight_line', 'acc_useful_life_months' => 24,
            'opening_acc_months' => 0, 'opening_acc_amount' => 0.0, 'opening_tax_years' => 0, 'opening_tax_amount' => 0.0,
        ], ['version' => 1, 'source_program' => 'Synthetic', 'source_tax_method' => 'tax', 'source_accounting_method' => 'acc',
            'accounting' => $months,
            'tax' => [['fiscal_year' => 2096, 'amount_cents' => 1200000], ['fiscal_year' => 2097, 'amount_cents' => 1200000]]])['asset']['id'];
        $revisions = new ImportedPlanRevisionService($this->db, $this->container->get(AssetRepository::class), $this->assets,
            $this->periods, new MockClock('2096-07-15'), $this->container->get(ActivityLogger::class));
        $input = ['effective_from' => '2097-05', 'remaining_months' => 14, 'reason' => 'Nový odhad využití', 'expected_revision' => 0];
        $preview = $revisions->preview($this->supplierId, $id, $input, $this->userId);
        $revisions->revise($this->supplierId, $id, $input + [
            'expected_calendar_start_month' => $preview['calendar_start_month'],
            'expected_calendar_fingerprint' => $preview['calendar_fingerprint'],
        ], $this->userId);

        self::assertSame(201, $this->create(2097, '2097-07-01', '2097-12-31')['status']);

        $plan = $this->assets->plan($this->supplierId, $id);
        self::assertSame([2096 => 12000.0, 2097 => 6000.0, 2098 => 6000.0], array_column($plan['tax'], 'amount', 'fiscal_year'));
        self::assertSame([2096 => 12, 2097 => 6, 2098 => 6], array_column($plan['accounting'], 'months_count', 'fiscal_year'));
    }

    /** Nabídka konců prvního období patří k hospodářskému roku, ve kterém začalo, i když se firma mezitím vrátila na kalendářní. */
    public function testFirstOpenPeriodKeepsItsFiscalYearBounds(): void
    {
        $this->periods->create($this->supplierId, 2096, '2096-07-01', '2097-06-30');
        $this->periods->create($this->supplierId, 2097, '2097-07-01', '2097-12-31');
        $req = (new ServerRequestFactory())->createServerRequest('GET', '/api/accounting/periods')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin']);
        $resp = $this->action->list($req, new Psr7Response());
        $resp->getBody()->rewind();
        $first = array_values(array_filter(json_decode((string) $resp->getBody(), true), static fn (array $p): bool => (int) $p['fiscal_year'] === 2096))[0];

        self::assertSame(7, $first['bounds_options']['fiscal_start_month']);
        self::assertSame(['2097-06-30'], array_column($first['bounds_options']['ends'], 'ends_on'));
    }

    /** Proklik z chyby zaúčtování předvyplní založení období rokem firmy, ne rokem data. */
    public function testMissingPeriodErrorPointsToFiscalYearOfCompany(): void
    {
        $this->db->pdo()->prepare('UPDATE supplier SET accounting_enabled = 0 WHERE id = ?')->execute([$this->supplierId]);
        try {
            $this->container->get(PostingService::class)->postDocument($this->supplierId, 'manual', null, [
                ['account_code' => '311', 'side' => 'debit', 'amount' => 10.0],
                ['account_code' => '602', 'side' => 'credit', 'amount' => 10.0],
            ], ['entry_date' => '2097-03-01', 'posted_by' => $this->userId]);
            self::fail('Bez období se účtovat nemělo.');
        } catch (PostingException $e) {
            self::assertSame(['no_accounting_period', 2096], [$e->errorCode, $e->context['fiscal_year'] ?? null]);
        }
    }

    /** Druhé období začínající v témže roce dostane označení s pořadím; uzávěrka nesmí otevřít sama sebe. */
    public function testClosingNeverOpensThePeriodItIsClosing(): void
    {
        $this->db->pdo()->prepare('UPDATE supplier SET fiscal_year_start_month = 1 WHERE id = ?')->execute([$this->supplierId]);
        $id = $this->periods->create($this->supplierId, 2097, '2097-01-01', '2097-06-30');
        $this->container->get(PostingService::class)->postDocument($this->supplierId, 'manual', null, [
            ['account_code' => '311', 'side' => 'debit', 'amount' => 1000.0],
            ['account_code' => '602', 'side' => 'credit', 'amount' => 1000.0],
        ], ['entry_date' => '2097-03-01', 'posted_by' => $this->userId]);
        $this->driveClose($id);
        $this->closing->closeBooks($this->supplierId, $id, $this->rv($id), $this->meta());

        $this->closing->openNext($this->supplierId, $id, $this->rv($id), $this->meta());
        self::assertSame([[2097, '2097-01-01', '2097-06-30'], [20972, '2097-07-01', '2098-06-30']], $this->bounds());
        self::assertTrue($this->periods->fiscalCalendar($this->supplierId)->isTransitional(2097));
    }

    public function testSecondPeriodOfSameYearGetsLabelWithPart(): void
    {
        $this->db->pdo()->prepare('UPDATE supplier SET fiscal_year_start_month = 1 WHERE id = ?')->execute([$this->supplierId]);
        $this->periods->create($this->supplierId, 2097, '2097-01-01', '2097-06-30');

        $next = $this->create(2097, '2097-07-01', '2098-06-30');
        self::assertSame([201, 20972], [$next['status'], $next['body']['fiscal_year'] ?? $next['body']]);

        $same = $this->create(2097, '2097-01-01', '2097-12-31');
        self::assertSame([409, 'duplicate_period'], [$same['status'], $same['body']['error']['code']]);
    }

    /** @return list<array{0:int,1:string,2:string}> */
    private function bounds(): array
    {
        $rows = array_map(static fn (array $p): array => [(int) $p['fiscal_year'], (string) $p['starts_on'], (string) $p['ends_on']], $this->periods->listForTenant($this->supplierId));
        usort($rows, static fn (array $a, array $b): int => strcmp($a[1], $b[1]));
        return $rows;
    }

    private function asset(string $method, string $inUse): int
    {
        return (int) $this->assets->create($this->supplierId, [
            'inventory_number' => 'M-' . $method . $inUse,
            'name' => 'Stroj',
            'input_price' => 100000.00,
            'acquisition_date' => $inUse,
            'put_into_use_date' => $inUse,
            'status' => 'in_use',
            'tax_method' => $method,
            'tax_group' => 2,
            'acc_useful_life_months' => 60,
        ], ['user_id' => $this->userId])['asset']['id'];
    }

    /** @return list<array{0:int,1:float,2:bool}> */
    private function taxHead(array $plan): array
    {
        return array_map(
            static fn (array $r): array => [(int) $r['fiscal_year'], (float) $r['amount'], (bool) $r['is_half']],
            array_slice($plan['tax'], 0, 3),
        );
    }

    private function driveClose(int $pid): void
    {
        $sid = $this->supplierId;
        $this->closing->start($sid, $pid, $this->rv($pid), $this->meta());
        $this->closing->runPrecheck($sid, $pid, $this->rv($pid), $this->meta());
        $this->closing->confirmStep($sid, $pid, 'depreciation', 'skipped', null, $this->rv($pid), $this->meta());
        $this->closing->runFxRevaluation($sid, $pid, [], $this->rv($pid), $this->meta());
        foreach (['estimates', 'deferrals', 'provisions', 'income_tax'] as $step) {
            $this->closing->confirmStep($sid, $pid, $step, 'skipped', null, $this->rv($pid), $this->meta());
        }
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

    /** @return array{status:int, body:array<string,mixed>} */
    private function create(int $year, string $startsOn, string $endsOn): array
    {
        $req = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/accounting/periods')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withParsedBody(['fiscal_year' => $year, 'starts_on' => $startsOn, 'ends_on' => $endsOn]);
        $resp = $this->action->create($req, new Psr7Response());
        $resp->getBody()->rewind();
        return ['status' => $resp->getStatusCode(), 'body' => (array) json_decode((string) $resp->getBody(), true)];
    }
}
