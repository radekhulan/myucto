<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax\Return;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Middleware\TenantDomainMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Tenant\TenantDomainContext;
use MyInvoice\Service\Validation\XmlSchemaValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Změna účetního roku a vstup do likvidace od seznamu období až po XML přiznání a zpátky. Daně, lhůty a hranice období
 * jsou spočítané ze zákona, ne z výstupu aplikace.
 */
#[Group('integration')]
final class AccountingYearChangeProcessHttpTest extends TestCase
{
    private Connection $db;
    private \Slim\App $app;
    private AccountingPeriodRepository $periods;
    private int $supplierId = 0;
    private int $userId = 0;

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $this->periods = $container->get(AccountingPeriodRepository::class);
        $this->app = \Slim\Factory\AppFactory::create(new ResponseFactory(), $container);
        \MyInvoice\Routes::register($this->app);
        $pdo = $this->db->pdo();
        $this->userId = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $pdo->beginTransaction();
        $pdo->exec('DELETE FROM tax_constants WHERE year BETWEEN 2023 AND 2028');
        $pdo->exec("INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id,
                taxpayer_type, ic, dic, accounting_mode, accounting_enabled, financial_office_code, cz_nace_code, opr_jmeno, opr_prijmeni, opr_postaveni)
            SELECT 'Syntetická firma s.r.o.', 'Zkušební 123/4', 'Vzorov', '10000', (SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1),
                'zmena-roku@example.com', (SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1),
                (SELECT id FROM vat_rates ORDER BY id LIMIT 1), 'po', '12345679', 'CZ12345679', 'double_entry', 1, '451', '62020', 'Jan', 'Novák', 'jednatel'");
        $this->supplierId = (int) $pdo->lastInsertId();
        $container->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->supplierId);
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    /**
     * Zápisy: zisk 400 000 Kč v prvním dni měněného období, 300 000 Kč v posledním dni navazujícího.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function changes(): array
    {
        return [
            'z kalendářního na hospodářský od července' => [
                'before' => [[2025, '2025-01-01', '2025-12-31'], [2026, '2026-01-01', '2026-12-31']],
                'body' => ['kind' => 'year_change', 'ends_on' => '2026-06-30'],
                'after' => [[2025, '2025-01-01', '2025-12-31'], [2026, '2026-01-01', '2026-06-30'], [20262, '2026-07-01', '2027-06-30']],
                'later' => '2026-09-15', 'types' => ['L', 'A'], 'typZo' => ['A', 'B'], 'roles' => ['before_year_change', null], 'deadline' => '2026-10-01', 'xml' => ['01.01.2026', '30.06.2026', '01.07.2026', '30.06.2027'],
            ],
            'z kalendářního na hospodářský delším obdobím' => [
                'before' => [[2025, '2025-01-01', '2025-12-31'], [2026, '2026-01-01', '2026-12-31']],
                'body' => ['kind' => 'year_change', 'ends_on' => '2027-06-30'],
                'after' => [[2025, '2025-01-01', '2025-12-31'], [2026, '2026-01-01', '2027-06-30'], [2027, '2027-07-01', '2028-06-30']],
                'later' => null, 'types' => ['L', 'A'], 'typZo' => ['D', 'B'], 'roles' => ['before_year_change', null], 'deadline' => '2027-10-01', 'xml' => ['01.01.2026', '30.06.2027', '01.07.2027', '30.06.2028'],
            ],
            'první vedené období firmy' => [
                'before' => [[2026, '2026-01-01', '2026-12-31']],
                'body' => ['kind' => 'year_change', 'ends_on' => '2026-03-31'],
                'after' => [[2026, '2026-01-01', '2026-03-31'], [20262, '2026-04-01', '2027-03-31']],
                'later' => '2026-04-01', 'types' => ['L', 'A'], 'typZo' => ['A', 'B'], 'roles' => ['before_year_change', null], 'deadline' => '2026-07-01', 'xml' => ['01.01.2026', '31.03.2026', '01.04.2026', '31.03.2027'],
            ],
            'z hospodářského na kalendářní' => [
                'before' => [[2024, '2024-07-01', '2025-06-30'], [2025, '2025-07-01', '2026-06-30']],
                'body' => ['kind' => 'year_change', 'ends_on' => '2025-12-31'],
                'after' => [[2024, '2024-07-01', '2025-06-30'], [2025, '2025-07-01', '2025-12-31'], [2026, '2026-01-01', '2026-12-31']],
                'later' => '2026-02-10', 'types' => ['L', 'A'], 'typZo' => ['B', 'A'], 'roles' => ['before_year_change', null], 'deadline' => '2026-04-01', 'xml' => ['01.07.2025', '31.12.2025', '01.01.2026', '31.12.2026'],
            ],
            'z hospodářského na jiný hospodářský' => [
                'before' => [[2024, '2024-07-01', '2025-06-30'], [2025, '2025-07-01', '2026-06-30']],
                'body' => ['kind' => 'year_change', 'ends_on' => '2026-03-31'],
                'after' => [[2024, '2024-07-01', '2025-06-30'], [2025, '2025-07-01', '2026-03-31'], [2026, '2026-04-01', '2027-03-31']],
                'later' => '2026-05-10', 'types' => ['L', 'A'], 'typZo' => ['B', 'B'], 'roles' => ['before_year_change', null], 'deadline' => '2026-07-01', 'xml' => ['01.07.2025', '31.03.2026', '01.04.2026', '31.03.2027'],
            ],
            // Navazující rok nese další číslo roku, z označení ani z tvaru období změnu poznat nejde.
            'z hospodářského na jiný hospodářský v prvním vedeném období' => [
                'before' => [[2026, '2026-07-01', '2027-06-30']],
                'body' => ['kind' => 'year_change', 'ends_on' => '2027-01-31'],
                'after' => [[2026, '2026-07-01', '2027-01-31'], [2027, '2027-02-01', '2028-01-31']],
                // Tři měsíce po 31. 1. 2027 končí v sobotu 1. 5., první pracovní den je 3. 5.
                'later' => '2027-04-10', 'types' => ['L', 'A'], 'typZo' => ['B', 'B'], 'roles' => ['before_year_change', null], 'deadline' => '2027-05-03', 'xml' => ['01.07.2026', '31.01.2027', '01.02.2027', '31.01.2028'],
            ],
            // 2. 1. + 30 dnů = 1. 2. 2026, neděle.
            'vstup do likvidace druhý den období' => [
                'before' => [[2025, '2025-01-01', '2025-12-31'], [2026, '2026-01-01', '2026-12-31']],
                'body' => ['kind' => 'liquidation', 'entered_on' => '2026-01-02'],
                'after' => [[2025, '2025-01-01', '2025-12-31'], [2026, '2026-01-01', '2026-01-01'], [20262, '2026-01-02', '2026-12-31']],
                'later' => '2026-01-02', 'types' => ['B', 'C'], 'typZo' => ['A', 'A'], 'roles' => ['before_liquidation', 'liquidation'], 'deadline' => '2026-02-02', 'xml' => ['01.01.2026', '01.01.2026', '02.01.2026', '31.12.2026'],
            ],
            // 31. 12. + 30 dnů = 30. 1. 2027, sobota.
            'vstup do likvidace poslední den období' => [
                'before' => [[2025, '2025-01-01', '2025-12-31'], [2026, '2026-01-01', '2026-12-31']],
                'body' => ['kind' => 'liquidation', 'entered_on' => '2026-12-31'],
                'after' => [[2025, '2025-01-01', '2025-12-31'], [2026, '2026-01-01', '2026-12-30'], [20262, '2026-12-31', '2026-12-31']],
                'later' => '2026-12-31', 'types' => ['B', 'C'], 'typZo' => ['A', 'A'], 'roles' => ['before_liquidation', 'liquidation'], 'deadline' => '2027-02-01', 'xml' => ['01.01.2026', '30.12.2026', '31.12.2026', '31.12.2026'],
            ],
            // 30 dnů ode dne vstupu 15. 4. (§ 240c DŘ) = 15. 5., pátek.
            'vstup do likvidace uprostřed měsíce' => [
                'before' => [[2025, '2025-01-01', '2025-12-31'], [2026, '2026-01-01', '2026-12-31']],
                'body' => ['kind' => 'liquidation', 'entered_on' => '2026-04-15'],
                'after' => [[2025, '2025-01-01', '2025-12-31'], [2026, '2026-01-01', '2026-04-14'], [20262, '2026-04-15', '2026-12-31']],
                'later' => '2026-04-15', 'types' => ['B', 'C'], 'typZo' => ['A', 'A'], 'roles' => ['before_liquidation', 'liquidation'], 'deadline' => '2026-05-15', 'xml' => ['01.01.2026', '14.04.2026', '15.04.2026', '31.12.2026'],
            ],
            // 1. 2. + 30 dnů = 3. 3., úterý.
            'vstup do likvidace v hospodářském roce' => [
                'before' => [[2025, '2025-07-01', '2026-06-30']],
                'body' => ['kind' => 'liquidation', 'entered_on' => '2026-02-01'],
                'after' => [[2025, '2025-07-01', '2026-01-31'], [20252, '2026-02-01', '2026-06-30']],
                'later' => '2026-03-05', 'types' => ['B', 'C'], 'typZo' => ['B', 'B'], 'roles' => ['before_liquidation', 'liquidation'], 'deadline' => '2026-03-03', 'xml' => ['01.07.2025', '31.01.2026', '01.02.2026', '30.06.2026'],
            ],
            // Rok firmy je kalendářní, i když její první období začalo až vznikem. 1. 12. + 30 dnů = 31. 12., čtvrtek.
            'vstup do likvidace v roce vzniku firmy' => [
                'before' => [[2026, '2026-03-10', '2026-12-31']],
                'body' => ['kind' => 'liquidation', 'entered_on' => '2026-12-01'],
                'after' => [[2026, '2026-03-10', '2026-11-30'], [20262, '2026-12-01', '2026-12-31']],
                'later' => '2026-12-05', 'types' => ['B', 'C'], 'typZo' => ['A', 'A'], 'roles' => ['before_liquidation', 'liquidation'], 'deadline' => '2026-12-31', 'xml' => ['10.03.2026', '30.11.2026', '01.12.2026', '31.12.2026'],
            ],
        ];
    }

    /**
     * @param list<array{0:int,1:string,2:string}> $before
     * @param array<string,string> $body
     * @param list<array{0:int,1:string,2:string}> $after
     * @param array{0:string,1:string} $types
     * @param array{0:string,1:string} $typZo písmeno § 21a, do něhož spadal poslední den období
     * @param array{0:string,1:?string} $roles
     * @param array{0:string,1:string,2:string,3:string} $xml
     */
    #[DataProvider('changes')]
    public function testChangeThroughReturnsAndBack(array $before, array $body, array $after, ?string $later, array $types, array $typZo, array $roles, string $deadline, array $xml): void
    {
        $ids = array_map(fn (array $p): int => $this->periods->create($this->supplierId, ...$p), $before);
        $this->db->pdo()->prepare('UPDATE supplier SET fiscal_year_start_month = ? WHERE id = ?')->execute([(int) (new \DateTimeImmutable($before[0][2]))->modify('+1 day')->format('n'), $this->supplierId]);
        $id = end($ids);
        [$key, $starts] = end($before);
        $this->entry($id, $starts, 'manual', 400000);
        if ($later !== null) {
            $this->entry($id, $later, 'manual', 200000);
            $this->entry($id, $later, 'payroll', 100000);
        }

        $listed = $this->listed();
        self::assertTrue($listed[$id]['year_change']['can_liquidate']);
        self::assertTrue($listed[$id]['year_change']['can_change_year']);
        $result = $this->ok($this->request('POST', "/api/accounting/periods/{$id}/year-change", $body + ['row_version' => $listed[$id]['row_version']]));
        self::assertSame($after, $this->bounds());
        self::assertSame($later === null ? 0 : 2, $result['moved_entries']);
        $this->assertEntriesInTheirPeriods();
        [$next] = end($after);
        $nextId = (int) $result['next']['id'];
        $listed = $this->listed();
        self::assertSame($roles, [$listed[$id]['year_change']['role'], $listed[$nextId]['year_change']['role']]);
        self::assertTrue($listed[$id]['year_change']['can_undo']);
        if ($later === null) {
            $this->entry($nextId, end($after)[1], 'manual', 300000);
        }

        // Obě přiznání: vlastní zisk, vlastní typ, 21 % (§ 21 odst. 1 ZDP), do XML skutečné hranice.
        foreach ([[$key, 84000, $types[0], $typZo[0], $xml[0], $xml[1]], [$next, 63000, $types[1], $typZo[1], $xml[2], $xml[3]]] as [$year, $tax, $type, $zo, $from, $to]) {
            $state = $this->ok($this->tax('GET', "po/{$year}"));
            self::assertEquals($tax, $state['computed']['tax'], "Daň {$year}");
            $final = $this->ok($this->tax('POST', "po/{$year}/finalize", ['row_version' => $state['return']['row_version']]));
            self::assertSame('final', $final['return']['status']);
            $dom = $this->xml($year);
            $header = $dom->getElementsByTagName('VetaD')->item(0);
            self::assertNotNull($header);
            self::assertSame([$type, $zo, $from, $to], [$header->getAttribute('typ_dapdpp'), $header->getAttribute('typ_zo'), $header->getAttribute('zdobd_od'), $header->getAttribute('zdobd_do')]);
        }
        $deadlines = new \MyInvoice\Service\Tax\Return\DppoFilingDeadline($this->db);
        self::assertSame($deadline, $deadlines->forPeriodEnd($this->supplierId, $after[count($after) - 2][2]));

        // Přiznání za celé období drží hranice; po jeho vrácení jde úkon vzít zpátky a deník je jako před ním.
        [$code, $refused] = $this->request('DELETE', "/api/accounting/periods/{$id}/year-change", ['row_version' => $listed[$id]['row_version']]);
        self::assertSame(409, $code, json_encode($refused, JSON_UNESCAPED_UNICODE) ?: '');
        self::assertContains($refused['error']['code'], ['period_label_data_exists', 'period_has_dependent_rows']);
        self::assertSame($next, $refused['error']['fiscal_year'], 'Blokuje navazující období, ne to, u kterého se vrací.');
        $this->dropReturns();
        $back = $this->ok($this->request('DELETE', "/api/accounting/periods/{$id}/year-change", ['row_version' => $listed[$id]['row_version']]));
        $this->assertEntriesInTheirPeriods();
        self::assertSame($later === null ? [...$before, [2027, '2027-01-01', '2027-12-31']] : $before, $this->bounds());
        self::assertSame($later === null, $back['next'] !== null);
        $q = $this->db->pdo()->prepare('SELECT tax_entity_status, tax_entity_status_date FROM supplier WHERE id = ?');
        $q->execute([$this->supplierId]);
        self::assertSame(['normal', null], $q->fetch(\PDO::FETCH_NUM));
        self::assertEquals($later === null ? 84000 : 147000, $this->ok($this->tax('GET', "po/{$key}"))['computed']['tax']);
    }

    /** Ztráta z roku 2025 jde odečíst v období před změnou i po ní; přechodné období lhůtu nezkracuje (GFŘ D-59 k § 34 odst. 1). */
    public function testLossIsDeductibleInPeriodBeforeChangeAndDoesNotShortenTheLimit(): void
    {
        $this->periods->create($this->supplierId, 2025, '2025-01-01', '2025-12-31');
        $id = $this->periods->create($this->supplierId, 2026, '2026-01-01', '2026-12-31');
        $this->entry($id, '2026-02-01', 'manual', 400000);
        $this->entry($id, '2026-08-01', 'manual', 300000);
        self::assertSame(200, $this->tax('PUT', 'po/2026/losses/2025', ['amount' => 600000, 'reason' => 'Podané přiznání'])[0]);
        $this->ok($this->request('POST', "/api/accounting/periods/{$id}/year-change", ['kind' => 'year_change', 'ends_on' => '2026-06-30', 'row_version' => 1]));

        $card = $this->ok($this->tax('GET', 'po/2026'));
        $this->ok($this->tax('PUT', 'po/2026/inputs', ['row_version' => $card['return']['row_version'], 'inputs' => ['loss_carryforward' => 400000]]));
        self::assertEquals(0, $this->finalize(2026)['computed']['tax']);
        $second = $this->ok($this->tax('GET', 'po/20262'));
        $this->ok($this->tax('PUT', 'po/20262/inputs', ['row_version' => $second['return']['row_version'], 'inputs' => ['loss_carryforward' => 200000]]));
        // 300 000 − 200 000 = 100 000 × 21 %.
        self::assertEquals(21000, $this->finalize(20262)['computed']['tax']);
        $this->xml(2026);
        $this->xml(20262);
        $q = $this->db->pdo()->prepare('SELECT applied_year, amount FROM tax_loss_applications WHERE supplier_id = ? ORDER BY amount DESC');
        $q->execute([$this->supplierId]);
        self::assertSame([[2026, '400000.00'], [20262, '200000.00']], array_map(static fn (array $r): array => [(int) $r[0], $r[1]], $q->fetchAll(\PDO::FETCH_NUM)));
        // Pět zdaňovacích období po roce 2025: 7/2026, 7/2027, 7/2028, 7/2029, 7/2030.
        $losses = (new \MyInvoice\Service\Tax\Return\TaxLossService($this->db, Bootstrap::buildContainer()->get(\MyInvoice\Repository\TaxConstantsRepository::class)));
        self::assertSame([2030], array_column($losses->card($this->supplierId, 20262, 'po')['losses'], 'expires_year'));
    }

    /** Vstup do likvidace uprostřed měsíce: ztráta části před vstupem jde odečíst v následující části, tabulka E nese skutečné hranice. */
    public function testLossOfPartBeforeLiquidationIsDeductibleInLiquidation(): void
    {
        $this->periods->create($this->supplierId, 2025, '2025-01-01', '2025-12-31');
        $id = $this->periods->create($this->supplierId, 2026, '2026-01-01', '2026-12-31');
        $this->entry($id, '2026-02-01', 'manual', -100000);
        $this->entry($id, '2026-08-01', 'manual', 300000);
        $this->ok($this->request('POST', "/api/accounting/periods/{$id}/year-change", ['kind' => 'liquidation', 'entered_on' => '2026-04-15', 'row_version' => 1]));

        self::assertEquals(0, $this->finalize(2026)['computed']['tax']);
        $second = $this->ok($this->tax('GET', 'po/20262'));
        $this->ok($this->tax('PUT', 'po/20262/inputs', ['row_version' => $second['return']['row_version'], 'inputs' => ['loss_carryforward' => 100000]]));
        // (300 000 − 100 000) × 21 % (§ 21 odst. 1, § 34 odst. 1 ZDP).
        self::assertEquals(42000, $this->finalize(20262)['computed']['tax']);
        $this->xml(2026);
        $row = $this->xml(20262)->getElementsByTagName('VetaV')->item(0);
        self::assertNotNull($row);
        self::assertSame(['01.01.2026', '14.04.2026', '100000'], array_map($row->getAttribute(...), ['pr1e_sl_1_od', 'pr1e_sl_1_do', 'pr1e_sl_4']));
    }

    /** @return array<string,array{0:array<string,mixed>,1:int,2:string}> */
    public static function refusals(): array
    {
        return [
            'neznámý úkon' => [['kind' => 'merge', 'ends_on' => '2026-06-30'], 422, 'validation_failed'],
            'neexistující datum' => [['kind' => 'year_change', 'ends_on' => '2026-06-31'], 422, 'validation_failed'],
            'chybí datum vstupu' => [['kind' => 'liquidation', 'ends_on' => '2026-06-30'], 422, 'validation_failed'],
            'konec uprostřed měsíce' => [['kind' => 'year_change', 'ends_on' => '2026-06-15'], 422, 'year_change_end_invalid'],
            'konec před začátkem' => [['kind' => 'year_change', 'ends_on' => '2025-06-30'], 422, 'year_change_end_invalid'],
            'přes dva roky' => [['kind' => 'year_change', 'ends_on' => '2028-06-30'], 422, 'year_change_end_invalid'],
            'stejný začátek' => [['kind' => 'year_change', 'ends_on' => '2026-12-31'], 422, 'year_change_same_start'],
            'likvidace mimo období' => [['kind' => 'liquidation', 'entered_on' => '2027-01-01'], 422, 'liquidation_date_outside'],
            'stará verze' => [['kind' => 'year_change', 'ends_on' => '2026-06-30', 'row_version' => 9], 409, 'version_conflict'],
            'bez verze' => [['kind' => 'year_change', 'ends_on' => '2026-06-30', 'row_version' => null], 422, 'validation_failed'],
        ];
    }

    /** @param array<string,mixed> $body */
    #[DataProvider('refusals')]
    public function testInvalidChangeIsRefusedAndNothingMoves(array $body, int $status, string $error): void
    {
        $this->periods->create($this->supplierId, 2025, '2025-01-01', '2025-12-31');
        $id = $this->periods->create($this->supplierId, 2026, '2026-01-01', '2026-12-31');
        $before = $this->bounds();
        [$code, $response] = $this->request('POST', "/api/accounting/periods/{$id}/year-change", $body + ['row_version' => 1]);
        self::assertSame([$status, $error], [$code, $response['error']['code'] ?? null], json_encode($response, JSON_UNESCAPED_UNICODE) ?: '');
        self::assertSame($before, $this->bounds());
    }

    public function testChangeIsBlockedByLaterPeriodClosingEntriesAndMissingRights(): void
    {
        $first = $this->periods->create($this->supplierId, 2025, '2025-01-01', '2025-12-31');
        $id = $this->periods->create($this->supplierId, 2026, '2026-01-01', '2026-12-31');
        $body = ['kind' => 'year_change', 'ends_on' => '2026-06-30', 'row_version' => 1];
        $error = fn (int $period, array $b, string $role = 'admin', string $auth = 'session'): array => array_values(array_filter([
            ($r = $this->request('POST', "/api/accounting/periods/{$period}/year-change", $b, $role, $auth))[0], $r[1]['error']['code'] ?? null]));

        self::assertSame([409, 'later_periods_exist'], $error($first, ['ends_on' => '2025-06-30'] + $body));
        self::assertSame(403, $error($id, $body, 'accountant')[0]);
        self::assertSame(403, $error($id, $body, 'admin', 'bearer')[0]);
        self::assertSame([404, 'not_found'], $error($id + 1000000, $body));

        $entry = $this->entry($id, '2026-12-31', 'depreciation', 1000);
        self::assertSame([409, 'closing_entries_exist'], $error($id, $body));
        $this->db->pdo()->prepare('UPDATE journal_entries SET entry_date = ? WHERE id = ?')->execute(['2026-06-30', $entry]);
        self::assertSame([200], $error($id, $body), 'Odpis v části před změnou nevadí.');
        self::assertSame([422, 'period_already_changed'], $error($id, ['row_version' => 2] + $body));
    }

    /** Hospodářské roky vedla firma jinde. Změna nesmí zmizet, když si pak v nastavení přepíše začátek účetního roku. */
    public function testChangeToCalendarYearInFirstPeriodSurvivesCompanySetting(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE supplier SET fiscal_year_start_month = 7 WHERE id = ?')->execute([$this->supplierId]);
        $id = $this->periods->create($this->supplierId, 2025, '2025-07-01', '2026-06-30');
        $result = $this->ok($this->request('POST', "/api/accounting/periods/{$id}/year-change", ['kind' => 'year_change', 'ends_on' => '2025-12-31', 'row_version' => 1]));
        $pdo->prepare('UPDATE supplier SET fiscal_year_start_month = 1 WHERE id = ?')->execute([$this->supplierId]);

        self::assertSame('before_year_change', $this->listed()[$id]['year_change']['role']);
        self::assertSame('L', $this->ok($this->tax('GET', 'po/2025'))['computed']['header']['typ_dapdpp'] ?? $this->xml(2025)->getElementsByTagName('VetaD')->item(0)?->getAttribute('typ_dapdpp'));
        $this->dropReturns();
        $this->ok($this->request('DELETE', "/api/accounting/periods/{$id}/year-change", ['row_version' => $result['period']['row_version']]));
        self::assertSame([[2025, '2025-07-01', '2026-06-30']], $this->bounds());
        self::assertSame(0, (int) $pdo->query("SELECT before_year_change FROM accounting_periods WHERE id = {$id}")->fetchColumn());
        self::assertNull($this->listed()[$id]['year_change']['role']);
    }

    /** § 16b ZDP: zdaňovacím obdobím fyzické osoby je kalendářní rok; do likvidace vstupuje jen právnická osoba. */
    public function testNaturalPersonCanNeitherChangeYearNorEnterLiquidation(): void
    {
        $id = $this->periods->create($this->supplierId, 2026, '2026-01-01', '2026-12-31');
        $this->db->pdo()->prepare("UPDATE supplier SET taxpayer_type = 'fo' WHERE id = ?")->execute([$this->supplierId]);
        $listed = $this->listed()[$id]['year_change'];
        self::assertSame([false, false], [$listed['can_change_year'], $listed['can_liquidate']]);
        foreach (['fiscal_year_not_for_fo' => ['kind' => 'year_change', 'ends_on' => '2026-06-30'], 'liquidation_not_for_fo' => ['kind' => 'liquidation', 'entered_on' => '2026-04-15']] as $error => $body) {
            [$code, $response] = $this->request('POST', "/api/accounting/periods/{$id}/year-change", $body + ['row_version' => 1]);
            self::assertSame([422, $error], [$code, $response['error']['code'] ?? null]);
        }
        self::assertSame([[2026, '2026-01-01', '2026-12-31']], $this->bounds());
    }

    /** Rozhodnutí o vypořádání kurzu patří do období, ve kterém platí, a vrácení změny nesmí blokovat. */
    #[\PHPUnit\Framework\Attributes\TestWith([['kind' => 'year_change', 'ends_on' => '2026-06-30']])]
    #[\PHPUnit\Framework\Attributes\TestWith([['kind' => 'liquidation', 'entered_on' => '2026-07-01']])]
    public function testFxDecisionFollowsItsDay(array $body): void
    {
        $this->periods->create($this->supplierId, 2025, '2025-01-01', '2025-12-31');
        $id = $this->periods->create($this->supplierId, 2026, '2026-01-01', '2026-12-31');
        $account = (int) $this->db->pdo()->query("SELECT id FROM chart_of_accounts WHERE supplier_id = {$this->supplierId} ORDER BY id LIMIT 1")->fetchColumn();
        $insert = $this->db->pdo()->prepare("INSERT INTO fx_settlement_decisions (supplier_id, period_id, effective_from, doc_type, doc_id, account_id, currency_code, decision, reason, proof)
            VALUES (?, ?, ?, 'invoice', ?, ?, 'EUR', 'exclude', 'Zkušební rozhodnutí', '{}')");
        $insert->execute([$this->supplierId, $id, '2026-06-30', 1, $account]);
        $insert->execute([$this->supplierId, $id, '2026-07-01', 2, $account]);
        $periods = fn (): array => array_map('intval', $this->db->pdo()->query("SELECT p.fiscal_year FROM fx_settlement_decisions d
            JOIN accounting_periods p ON p.id = d.period_id WHERE d.supplier_id = {$this->supplierId} ORDER BY d.effective_from")->fetchAll(\PDO::FETCH_COLUMN));

        $result = $this->ok($this->request('POST', "/api/accounting/periods/{$id}/year-change", $body + ['row_version' => 1]));
        self::assertSame([2026, 20262], $periods());
        $this->db->pdo()->prepare("INSERT INTO fx_settlement_decisions (supplier_id, period_id, effective_from, doc_type, doc_id, account_id, currency_code, decision, reason, proof)
            VALUES (?, ?, ?, 'invoice', 3, ?, 'EUR', 'exclude', 'Zkušební rozhodnutí', '{}')")->execute([$this->supplierId, $result['next']['id'], $result['next']['ends_on'], $account]);
        $this->ok($this->request('DELETE', "/api/accounting/periods/{$id}/year-change", ['row_version' => $result['period']['row_version']]));
        self::assertSame($body['kind'] === 'year_change' ? [2026, 2026, 2027] : [2026, 2026, 2026], $periods());
    }

    /**
     * Zálohy z přiznání za rok 2025 se před změnou roku platí do lhůty pro přiznání za období před změnou (tři měsíce po
     * jeho konci), při vstupu do likvidace po celý rok. Opakované uzamčení přiznání je nesmí založit podruhé.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([['kind' => 'year_change', 'ends_on' => '2026-06-30'], '2026-10-01'])]
    #[\PHPUnit\Framework\Attributes\TestWith([['kind' => 'year_change', 'ends_on' => '2027-06-30'], '2027-10-01'])]
    #[\PHPUnit\Framework\Attributes\TestWith([['kind' => 'liquidation', 'entered_on' => '2026-07-01'], '2026-06-30'])]
    public function testAdvancesOfPreviousReturnAreNotDuplicatedAfterChange(array $body, string $until): void
    {
        $previous = $this->periods->create($this->supplierId, 2025, '2025-01-01', '2025-12-31');
        $id = $this->periods->create($this->supplierId, 2026, '2026-01-01', '2026-12-31');
        // 21 % z 1 000 000 = 210 000 Kč, čtvrtletní zálohy po 52 500 Kč (§ 38a odst. 4 ZDP).
        $this->entry($previous, '2025-05-05', 'manual', 1000000);
        $state = $this->finalize(2025);
        $advances = fn (): array => $this->db->pdo()->query("SELECT due_date, period_year, CAST(amount AS UNSIGNED) amount FROM tax_advance_schedules
            WHERE supplier_id = {$this->supplierId} ORDER BY due_date, period_year")->fetchAll(\PDO::FETCH_NUM);
        $before = $advances();
        self::assertSame(['2026-06-15', '2026-09-15', '2026-12-15', '2027-03-15'], array_column($before, 0));

        $changed = $this->ok($this->request('POST', "/api/accounting/periods/{$id}/year-change", $body + ['row_version' => 1]));
        self::assertSame(array_map(static fn (array $a): int => $a[0] <= $until ? 2026 : 20262, $before), array_map(static fn (array $a): int => (int) $a[1], $advances()));
        $back = $this->ok($this->request('DELETE', "/api/accounting/periods/{$id}/year-change", ['row_version' => $changed['period']['row_version']]));
        self::assertSame($before, $advances());
        if ($back['next'] !== null) {
            $this->db->pdo()->exec('DELETE FROM accounting_periods WHERE id = ' . (int) $back['next']['id']);
        }
        $this->ok($this->request('POST', "/api/accounting/periods/{$id}/year-change", $body + ['row_version' => $back['period']['row_version']]));
        $this->ok($this->tax('POST', 'po/2025/reopen', ['row_version' => $state['return']['row_version']]));
        $this->finalize(2025);
        $after = $advances();
        // Osmnáctiměsíční období má splatnosti ve 3., 6., 9. a 12. měsíci (§ 38a odst. 4 ZDP), další až v novém účetním roce.
        self::assertSame(['2026-06-15', '2026-09-15', '2026-12-15', $until === '2027-10-01' ? '2027-09-15' : '2027-03-15'], array_column($after, 0));
        self::assertSame(array_values(array_unique(array_column($after, 0))), array_column($after, 0), 'Splatnost je v evidenci dvakrát: ' . json_encode($after));
        foreach ($after as [$due, $year, $amount]) {
            self::assertSame($due <= $until ? 2026 : 20262, (int) $year, $due);
            self::assertSame(52500, (int) $amount);
        }
    }

    /** Lhůta zadaná v konceptu pro původní konec období se změnou ruší, jinak by zálohy zůstaly u nesprávného období. */
    public function testManualDeadlineOfDraftDoesNotKeepAdvancesInChangedPeriod(): void
    {
        $previous = $this->periods->create($this->supplierId, 2025, '2025-01-01', '2025-12-31');
        $id = $this->periods->create($this->supplierId, 2026, '2026-01-01', '2026-12-31');
        $this->entry($previous, '2025-05-05', 'manual', 1000000);
        $this->finalize(2025);
        $deadline = function (int $year, ?string $set = null): string {
            $draft = $this->ok($this->tax('GET', "po/{$year}"))['return'];
            if ($set !== null) {
                $this->ok($this->tax('PUT', "po/{$year}/inputs", ['row_version' => $draft['row_version'], 'inputs' => ['filing_deadline' => $set] + $draft['inputs']]));
            }
            return (string) ($draft['inputs']['filing_deadline'] ?? '');
        };
        $years = fn (): array => $this->db->pdo()->query("SELECT due_date, period_year FROM tax_advance_schedules
            WHERE supplier_id = {$this->supplierId} ORDER BY due_date")->fetchAll(\PDO::FETCH_KEY_PAIR);
        $before = $years();
        $deadline(2026, '2027-07-01');
        self::assertSame('2027-07-01', $deadline(2026));

        $changed = $this->ok($this->request('POST', "/api/accounting/periods/{$id}/year-change", ['kind' => 'year_change', 'ends_on' => '2026-06-30', 'row_version' => 1]));
        self::assertSame(['2026-06-15' => 2026, '2026-09-15' => 2026, '2026-12-15' => 20262, '2027-03-15' => 20262], array_map('intval', $years()));
        self::assertNotSame('2027-07-01', $deadline(2026));

        $deadline(2026, '2026-10-01');
        $this->ok($this->request('DELETE', "/api/accounting/periods/{$id}/year-change", ['row_version' => $changed['period']['row_version']]));
        self::assertSame($before, $years());
        self::assertNotSame('2026-10-01', $deadline(2026));
    }

    /** Mzdový zápis smí změnit jen období, a to na otevřené, do kterého patří jeho den. */
    public function testPayrollEntryStaysImmutableOutsideOfPeriodMove(): void
    {
        $id = $this->periods->create($this->supplierId, 2026, '2026-01-01', '2026-12-31');
        $other = $this->periods->create($this->supplierId, 2027, '2027-01-01', '2027-12-31');
        $entry = $this->entry($id, '2026-08-31', 'payroll', 1000);
        foreach (['description = "x"', 'entry_date = "2026-08-30"', "period_id = {$other}", 'row_version = row_version + 1', 'document_no = "1"', 'period_id = period_id'] as $set) {
            try {
                $this->db->pdo()->exec("UPDATE journal_entries SET {$set} WHERE id = {$entry}");
                self::fail($set);
            } catch (\PDOException $e) {
                self::assertStringContainsString('immutable', $e->getMessage());
            }
        }
    }

    /** Vrácené období uvolní označení 2026/2, další období pod ním nesmí zdědit rozepsané přiznání ani úpravy. */
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testUndoneChangeLeavesNoDraftForNextPeriodOfSameLabel(bool $locked): void
    {
        $this->periods->create($this->supplierId, 2025, '2025-01-01', '2025-12-31');
        $id = $this->periods->create($this->supplierId, 2026, '2026-01-01', '2026-12-31');
        $this->entry($id, '2026-08-01', 'manual', 300000);
        $version = fn (): int => (int) $this->listed()[$id]['row_version'];
        $this->ok($this->request('POST', "/api/accounting/periods/{$id}/year-change", ['kind' => 'year_change', 'ends_on' => '2026-06-30', 'row_version' => $version()]));
        $state = $this->ok($this->tax('GET', 'po/20262'));
        $state = $this->ok($this->tax('PUT', 'po/20262/inputs', ['row_version' => $state['return']['row_version'], 'inputs' => ['manual_increase_items' => [['text' => 'Zkušební položka', 'amount' => 10000]]] + $state['return']['inputs']]));
        self::assertEquals(65100, $state['computed']['tax'], '(300 000 + 10 000) × 21 %');
        if ($locked) {
            $state = $this->finalize(20262);
            $this->ok($this->tax('POST', 'po/20262/reopen', ['row_version' => $state['return']['row_version']]));
        }
        $this->db->pdo()->prepare("INSERT INTO tax_related_party_adjustments (supplier_id, fiscal_year, amount, reason) VALUES (?, 20262, 5000, 'Zkušební úprava')")->execute([$this->supplierId]);
        $this->ok($this->request('DELETE', "/api/accounting/periods/{$id}/year-change", ['row_version' => $version()]));
        $q = $this->db->pdo()->prepare('SELECT fiscal_year FROM tax_related_party_adjustments WHERE supplier_id = ?');
        $q->execute([$this->supplierId]);
        self::assertSame([2026], array_map('intval', $q->fetchAll(\PDO::FETCH_COLUMN)));

        $this->ok($this->request('POST', "/api/accounting/periods/{$id}/year-change", ['kind' => 'liquidation', 'entered_on' => '2026-04-15', 'row_version' => $version()]));
        $fresh = $this->ok($this->tax('GET', 'po/20262'));
        self::assertEmpty($fresh['return']['inputs']['manual_increase_items'] ?? []);
        self::assertEquals(63000, $fresh['computed']['tax'], '300 000 × 21 %');
    }

    private function dropReturns(): void
    {
        foreach (['tax_submissions', 'tax_advance_schedules', 'income_tax_returns', 'tax_losses'] as $table) {
            $this->db->pdo()->prepare("DELETE FROM {$table} WHERE supplier_id = ?")->execute([$this->supplierId]);
        }
    }

    private function assertEntriesInTheirPeriods(): void
    {
        $q = $this->db->pdo()->prepare('SELECT COUNT(*) FROM journal_entries e JOIN accounting_periods p ON p.id = e.period_id
            WHERE e.supplier_id = ? AND e.entry_date NOT BETWEEN p.starts_on AND p.ends_on');
        $q->execute([$this->supplierId]);
        self::assertSame(0, (int) $q->fetchColumn());
    }

    /** Zisk $amount: náklad 150 000, výnos o zisk vyšší. */
    private function entry(int $period, string $date, string $source, int $amount): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('INSERT INTO journal_entries (supplier_id, period_id, entry_date, posted_at, source_type, source_id) VALUES (?, ?, ?, NOW(), ?, ?)')
            ->execute([$this->supplierId, $period, $date, $source === 'payroll' ? 'manual' : $source, $source === 'manual' ? null : random_int(1, 1000000)]);
        $entry = (int) $pdo->lastInsertId();
        $insert = $pdo->prepare('INSERT INTO journal_entry_lines (entry_id, supplier_id, account_id, side, amount)
            SELECT ?, supplier_id, id, ?, ? FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?');
        foreach ([['311', 'debit', $amount + 150000], ['602', 'credit', $amount + 150000], ['518', 'debit', 150000], ['321', 'credit', 150000]] as [$account, $side, $value]) {
            $insert->execute([$entry, $side, $value, $this->supplierId, $account]);
        }
        if ($source === 'payroll') {
            // Vložit mzdový zápis smí jen mzdová dávka, chování při přesunu na ní nezávisí.
            $pdo->prepare("UPDATE journal_entries SET source_type = 'payroll' WHERE id = ?")->execute([$entry]);
        }
        return $entry;
    }

    /** @return list<array{0:int,1:string,2:string}> */
    private function bounds(): array
    {
        $rows = array_map(static fn (array $p): array => [(int) $p['fiscal_year'], (string) $p['starts_on'], (string) $p['ends_on']], $this->periods->listForTenant($this->supplierId));
        usort($rows, static fn (array $a, array $b): int => strcmp($a[1], $b[1]));
        return $rows;
    }

    /** @return array<int,array<string,mixed>> */
    private function listed(): array
    {
        return array_column($this->ok($this->request('GET', '/api/accounting/periods')), null, 'id');
    }

    /** @return array<string,mixed> */
    private function finalize(int $year): array
    {
        $state = $this->ok($this->tax('GET', "po/{$year}"));

        return $this->ok($this->tax('POST', "po/{$year}/finalize", ['row_version' => $state['return']['row_version']]));
    }

    private function xml(int $year): \DOMDocument
    {
        $response = $this->send('GET', "/api/tax-return/po/{$year}/xml", []);
        $xml = (string) $response->getBody();
        self::assertSame(200, $response->getStatusCode(), $xml);
        $dom = new \DOMDocument();
        self::assertTrue($dom->loadXML($xml));
        $form = $dom->documentElement->firstElementChild->nodeName === 'DPPD10' ? 'dppd10' : 'dppdp9';
        $result = (new XmlSchemaValidator())->validate($xml, $form);
        self::assertSame('passed', $result['status'], json_encode($result, JSON_UNESCAPED_UNICODE) ?: '');

        return $dom;
    }

    /** @param array{0:int,1:array<string,mixed>} $result @return array<array-key,mixed> */
    private function ok(array $result): array
    {
        self::assertSame(200, $result[0], json_encode($result[1], JSON_UNESCAPED_UNICODE) ?: '');

        return $result[1];
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function tax(string $method, string $path, array $body = []): array
    {
        return $this->request($method, "/api/tax-return/{$path}", $body);
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function request(string $method, string $path, array $body = [], string $role = 'admin', string $auth = 'session'): array
    {
        $response = $this->send($method, $path, $body, $role, $auth);

        return [$response->getStatusCode(), (array) json_decode((string) $response->getBody(), true)];
    }

    private function send(string $method, string $path, array $body, string $role = 'admin', string $auth = 'session'): \Psr\Http\Message\ResponseInterface
    {
        $rights = ['accounting' => 2, 'reports' => 2, 'reports.finalize' => 2, 'reports.reopen' => 2, 'reports.export' => 1]
            + ($role === 'admin' ? ['accounting.periods.manage' => 2, 'accounting.periods.close' => 2] : []);

        return $this->app->handle((new ServerRequestFactory())->createServerRequest($method, $path)
            ->withParsedBody($body)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, $auth)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => $role])
            ->withAttribute('auth.effective_role', new EffectiveRole(124, 'Synthetic', 'staff', true, $rights, null))
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(TenantDomainMiddleware::ATTR_CONTEXT, new TenantDomainContext('canonical', 'example.test', 'https://example.test')));
    }
}
