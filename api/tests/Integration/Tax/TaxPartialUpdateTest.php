<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Action\Tax\Return\TaxReturnAction;
use MyInvoice\Action\Tax\TaxAction;
use MyInvoice\Action\TaxEvidence\AnnualClosingAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\TaxProfileRepository;
use MyInvoice\Repository\TaxReturnRepository;
use MyInvoice\Service\TaxEvidence\AnnualClosingService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Issue #113 — částečný update daňových endpointů: vynechaný klíč zachová uloženou
 * hodnotu, explicitní null/"" ji smaže. Izolovaný FO supplier, rollback v tearDown.
 */
#[Group('integration')]
final class TaxPartialUpdateTest extends TestCase
{
    private const YEAR = 2048;
    private const PROFILE_YEAR = 2025;

    private Connection $db;
    private TaxReturnAction $returnAction;
    private TaxAction $taxAction;
    private AnnualClosingAction $closingAction;
    private TaxProfileRepository $profiles;
    private TaxReturnRepository $returns;
    private AnnualClosingService $closing;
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
            $this->db = $container->get(Connection::class);
            $this->returnAction = $container->get(TaxReturnAction::class);
            $this->taxAction = $container->get(TaxAction::class);
            $this->closingAction = $container->get(AnnualClosingAction::class);
            $this->profiles = $container->get(TaxProfileRepository::class);
            $this->returns = $container->get(TaxReturnRepository::class);
            $this->closing = $container->get(AnnualClosingService::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $czId = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        $currencyId = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $vatRateId = (int) ($pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($this->userId === 0 || $czId === 0 || $currencyId === 0 || $vatRateId === 0) {
            $this->markTestSkipped('Chybí základní data v DB.');
        }

        $pdo->beginTransaction();
        $this->inTx = true;
        $constants = \MyInvoice\Service\Tax\TaxConstants::forYear(2026);
        $constants['year'] = self::YEAR;
        $pdo->prepare('INSERT INTO tax_constants (year, data) VALUES (?, ?) ON DUPLICATE KEY UPDATE data = VALUES(data)')
            ->execute([self::YEAR, json_encode($constants, JSON_UNESCAPED_UNICODE)]);

        $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id,
                                   taxpayer_type, accounting_mode, ic, dic, financial_office_code, cz_nace_code)
             VALUES (?, "Krátká 12/3", "Praha", "11000", ?, "partial@example.com", ?, ?,
                     "fo", "tax_evidence", "87654321", "CZ7801011234", "451", "62020")'
        )->execute(['Jan Částečný', $czId, $currencyId, $vatRateId]);
        $this->supplierId = (int) $pdo->lastInsertId();

        $snapshot = json_encode(['year' => self::YEAR, 'journal' => ['totals' => [], 'rows' => []]], JSON_THROW_ON_ERROR);
        $pdo->prepare(
            "INSERT INTO tax_evidence_closings
                (supplier_id, year, status, checklist, source_snapshot, source_hash, row_version, finalized_at, finalized_by)
             VALUES (?, ?, 'final', '{}', ?, ?, 1, NOW(), ?)"
        )->execute([$this->supplierId, self::YEAR, $snapshot, hash('sha256', $snapshot), $this->userId]);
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

    /** @return array{0:\Psr\Http\Message\ServerRequestInterface,1:Psr7Response} */
    private function req(string $method, array $body = [], string $role = 'accountant'): array
    {
        $req = (new ServerRequestFactory())
            ->createServerRequest($method, '/api/tax')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => $role])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withParsedBody($body);
        return [$req, new Psr7Response()];
    }

    private function json(ResponseInterface $r): array
    {
        $r->getBody()->rewind();
        $decoded = json_decode((string) $r->getBody(), true);
        return is_array($decoded) ? $decoded : [];
    }

    private function putInputs(array $inputs, int $rowVersion): ResponseInterface
    {
        [$req, $res] = $this->req('PUT', ['row_version' => $rowVersion, 'inputs' => $inputs]);
        return $this->returnAction->putInputs($req, $res, ['type' => 'fo', 'year' => (string) self::YEAR]);
    }

    public function testPutInputsKeepsOmittedKeysAndClearsExplicitNull(): void
    {
        [$req, $res] = $this->req('GET');
        $this->returnAction->get($req, $res, ['type' => 'fo', 'year' => (string) self::YEAR]);

        $r = $this->putInputs([
            's6_employment' => ['income' => 300000, 'withholding' => 12000],
            's9_rental' => ['income' => 100000, 'expenses' => 20000, 'expense_mode' => 'pausal'],
            's7_payroll_gross' => 5000,
            'loss_carryforward' => 7000,
            'manual_increase_items' => [['text' => 'Syntetická položka', 'amount' => 1500]],
            'notes' => 'první',
        ], 1);
        self::assertSame(200, $r->getStatusCode(), (string) $r->getBody());

        $r = $this->putInputs(['notes' => 'druhá'], 2);
        self::assertSame(200, $r->getStatusCode(), (string) $r->getBody());
        $stored = $this->returns->find($this->supplierId, self::YEAR, 'fo')['inputs'];
        self::assertSame('druhá', $stored['notes']);
        self::assertEqualsWithDelta(300000.0, (float) $stored['s6_employment']['income'], 0.001);
        self::assertEqualsWithDelta(12000.0, (float) $stored['s6_employment']['withholding'], 0.001);
        self::assertSame('pausal', $stored['s9_rental']['expense_mode'], 'Vynechaný s9_rental se nesmí vrátit na skutečné výdaje.');
        self::assertEqualsWithDelta(20000.0, (float) $stored['s9_rental']['expenses'], 0.001);
        self::assertEqualsWithDelta(5000.0, (float) $stored['s7_payroll_gross'], 0.001);
        self::assertEqualsWithDelta(7000.0, (float) $stored['loss_carryforward'], 0.001);
        self::assertCount(1, $stored['manual_increase_items']);

        // Vnořený objekt se slučuje po klíčích, explicitní null maže (= převzít ze mezd).
        $r = $this->putInputs(['s9_rental' => ['income' => 90000], 's7_payroll_gross' => null, 'manual_increase_items' => []], 3);
        self::assertSame(200, $r->getStatusCode(), (string) $r->getBody());
        $stored = $this->returns->find($this->supplierId, self::YEAR, 'fo')['inputs'];
        self::assertEqualsWithDelta(90000.0, (float) $stored['s9_rental']['income'], 0.001);
        self::assertEqualsWithDelta(20000.0, (float) $stored['s9_rental']['expenses'], 0.001);
        self::assertSame('pausal', $stored['s9_rental']['expense_mode']);
        self::assertNull($stored['s7_payroll_gross']);
        self::assertSame([], $stored['manual_increase_items']);
        self::assertSame('druhá', $stored['notes']);
    }

    public function testPutInputsLegacySection10AggregateReplacesSection(): void
    {
        $r = $this->putInputs(['s10_items' => [['text' => 'Syntetický příležitostný příjem', 'income' => 10000, 'expenses' => 0]]], 0);
        self::assertSame(200, $r->getStatusCode(), (string) $r->getBody());

        // Starší klient posílá jen souhrn § 10 — opakované PUT ho nesmí přičítat k položkám.
        $r = $this->putInputs(['s10_other' => ['income' => 5000, 'expenses' => 1000]], 1);
        self::assertSame(200, $r->getStatusCode(), (string) $r->getBody());
        $r = $this->putInputs(['s10_other' => ['income' => 5000, 'expenses' => 1000]], 2);
        self::assertSame(200, $r->getStatusCode(), (string) $r->getBody());

        $stored = $this->returns->find($this->supplierId, self::YEAR, 'fo')['inputs'];
        self::assertCount(1, $stored['s10_items'], json_encode($stored['s10_items']));
        self::assertEqualsWithDelta(5000.0, (float) $stored['s10_items'][0]['income'], 0.001);
        self::assertEqualsWithDelta(1000.0, (float) $stored['s10_items'][0]['expenses'], 0.001);

        $r = $this->putInputs(['notes' => 'jen poznámka'], 3);
        self::assertSame(200, $r->getStatusCode(), (string) $r->getBody());
        $stored = $this->returns->find($this->supplierId, self::YEAR, 'fo')['inputs'];
        self::assertCount(1, $stored['s10_items'], 'Vynechaný § 10 zůstává.');
    }

    public function testUpdateAdvanceOverrideKeepsOmittedFields(): void
    {
        $args = ['type' => 'fo', 'year' => (string) self::YEAR];
        [$req, $res] = $this->req('POST', [
            'effective_from' => self::YEAR . '-01-01',
            'effective_to' => self::YEAR . '-12-31',
            'amount' => 12000,
            'periodicity' => 'semiannual',
            'note' => 'Rozhodnutí FÚ',
            'source' => 'manual',
        ]);
        $created = $this->json($this->returnAction->createAdvanceOverride($req, $res, $args));
        $id = (int) ($created['override']['id'] ?? 0);
        self::assertGreaterThan(0, $id, json_encode($created));

        [$req, $res] = $this->req('PUT', ['note' => 'Upravená poznámka']);
        $r = $this->returnAction->updateAdvanceOverride($req, $res, $args + ['overrideId' => (string) $id]);
        self::assertSame(200, $r->getStatusCode(), (string) $r->getBody());
        $saved = $this->json($r)['override'];
        self::assertSame('Upravená poznámka', $saved['note']);
        self::assertSame(self::YEAR . '-01-01', $saved['effective_from']);
        self::assertSame(self::YEAR . '-12-31', $saved['effective_to']);
        self::assertEqualsWithDelta(12000.0, (float) $saved['amount'], 0.001);
        self::assertSame('semiannual', $saved['periodicity']);
        self::assertSame('manual', $saved['source']);

        [$req, $res] = $this->req('PUT', ['effective_to' => null, 'note' => null]);
        $saved = $this->json($this->returnAction->updateAdvanceOverride($req, $res, $args + ['overrideId' => (string) $id]))['override'];
        self::assertNull($saved['effective_to'], 'Explicitní null = otevřený konec.');
        self::assertNull($saved['note']);
        self::assertEqualsWithDelta(12000.0, (float) $saved['amount'], 0.001);
    }

    public function testUpdateAdvanceAmountRequiresAmount(): void
    {
        $args = ['type' => 'fo', 'year' => (string) self::YEAR, 'scheduleId' => '999999999'];
        [$req, $res] = $this->req('POST', []);
        $r = $this->returnAction->updateAdvanceAmount($req, $res, $args);
        self::assertSame(400, $r->getStatusCode(), (string) $r->getBody());
        self::assertSame('validation_failed', $this->json($r)['error']['code'] ?? null);
    }

    public function testTaxProfileKeepsOmittedScalarColumns(): void
    {
        $this->profiles->upsert($this->supplierId, self::PROFILE_YEAR, [
            'activity_rate' => 40,
            'flat_tax_band' => 'band1',
            'mortgage_months' => 6,
            'pension_contrib' => 24000,
            'sickness_insured' => true,
            'sickness_monthly_base' => 8000,
        ]);

        // Tvar požadavku z TaxOptimizer.vue — profil bez sickness_* a s jen částí polí.
        [$req, $res] = $this->req('PUT', ['year' => self::PROFILE_YEAR, 'donations' => 1500]);
        $r = $this->taxAction->updateProfile($req, $res);
        self::assertSame(200, $r->getStatusCode(), (string) $r->getBody());

        $p = $this->profiles->find($this->supplierId, self::PROFILE_YEAR);
        self::assertSame(40, $p['activity_rate']);
        self::assertSame('band1', $p['flat_tax_band']);
        self::assertSame(6, $p['mortgage_months']);
        self::assertEqualsWithDelta(24000.0, $p['pension_contrib'], 0.001);
        self::assertTrue($p['sickness_insured'], 'Uložení z optimalizátoru nesmí vypnout nemocenské pojištění.');
        self::assertSame(8000, $p['sickness_monthly_base']);
        self::assertEqualsWithDelta(1500.0, $p['donations'], 0.001);

        [$req, $res] = $this->req('PUT', ['year' => self::PROFILE_YEAR, 'sickness_monthly_base' => null]);
        $this->taxAction->updateProfile($req, $res);
        $p = $this->profiles->find($this->supplierId, self::PROFILE_YEAR);
        self::assertNull($p['sickness_monthly_base']);
        self::assertTrue($p['sickness_insured']);
    }

    /** Zák. č. 180/2026 Sb.: přirážka (§ 16ab odst. 4) a sleva § 35be platí od roku 2027. */
    public function testEetFieldsAreStoredFrom2027AndRejectedBefore(): void
    {
        $this->profiles->upsert($this->supplierId, 2027, ['eet_surcharge_months' => 5, 'sales_evidence_credit' => true]);
        [$req, $res] = $this->req('PUT', ['year' => 2027, 'donations' => 1500]);
        self::assertSame(200, $this->taxAction->updateProfile($req, $res)->getStatusCode());

        $p = $this->profiles->find($this->supplierId, 2027);
        self::assertSame(5, $p['eet_surcharge_months']);
        self::assertTrue($p['sales_evidence_credit']);

        [$req, $res] = $this->req('PUT', ['year' => self::PROFILE_YEAR, 'eet_surcharge_months' => 2]);
        $r = $this->taxAction->updateProfile($req, $res);
        self::assertSame(422, $r->getStatusCode(), (string) $r->getBody());
        [$req, $res] = $this->req('PUT', ['year' => self::PROFILE_YEAR, 'sales_evidence_credit' => true]);
        self::assertSame(422, $this->taxAction->updateProfile($req, $res)->getStatusCode());
    }

    /** Zák. č. 180/2026 Sb.: sleva na studenta (§ 35bc) a za umístění dítěte (§ 35bd) od roku 2027. */
    public function testStudentAndPreschoolFieldsAreStoredFrom2027AndRejectedBefore(): void
    {
        $this->profiles->upsert($this->supplierId, 2027, [
            'student_months' => 9,
            'children' => [['first_name' => 'Ema', 'last_name' => 'Testová', 'birth_date' => '2023-05-01',
                'preschool_expenses' => 18000.5, 'months' => []]],
        ]);
        [$req, $res] = $this->req('PUT', ['year' => 2027, 'donations' => 1500]);
        self::assertSame(200, $this->taxAction->updateProfile($req, $res)->getStatusCode());

        $p = $this->profiles->find($this->supplierId, 2027);
        self::assertSame(9, $p['student_months']);
        self::assertSame(18000.5, $p['children'][0]['preschool_expenses']);

        [$req, $res] = $this->req('PUT', ['year' => self::PROFILE_YEAR, 'student_months' => 3]);
        self::assertSame(422, $this->taxAction->updateProfile($req, $res)->getStatusCode());
        [$req, $res] = $this->req('PUT', ['year' => self::PROFILE_YEAR, 'children' => [['first_name' => 'Ema', 'last_name' => 'Testová', 'preschool_expenses' => 100, 'months' => []]]]);
        self::assertSame(422, $this->taxAction->updateProfile($req, $res)->getStatusCode());
    }

    /** @return iterable<string,array{0:array<string,mixed>,1:list<string>}> */
    public static function invalidProfiles(): iterable
    {
        $child = ['first_name' => 'Ema', 'last_name' => 'Testová', 'birth_date' => '2020-05-01', 'months' => []];
        $spouse = ['first_name' => 'Eva', 'last_name' => 'Testová', 'birth_date' => '1985-05-01', 'eligible_months' => 12];

        yield 'záporné částky' => [['actual_expenses' => -1, 'donations' => '-0.01', 'pension_contrib' => -5], ['actual_expenses', 'donations', 'pension_contrib']];
        yield 'nečíselné částky' => [['mortgage_interest' => '12 000', 'life_insurance' => [1]], ['mortgage_interest', 'life_insurance']];
        yield 'mimo rozsah sloupce' => [['mortgage_interest' => 10000000000, 'dip_contrib' => 1e13, 'children_count' => 256, 'sickness_monthly_base' => 4294967296], ['mortgage_interest', 'dip_contrib', 'children_count', 'sickness_monthly_base']];
        yield 'měsíce mimo 0 až 12' => [['mortgage_months' => 13, 'disability_12_months' => -1, 'disability_3_months' => 1.5, 'ztpp_months' => 'x'], ['mortgage_months', 'disability_12_months', 'disability_3_months', 'ztpp_months']];
        yield 'činnost' => [['activities' => [['name' => 'A', 'nace_code' => '62020'], ['name' => 'B', 'nace_code' => '62020', 'income' => -100, 'expenses' => 'abc', 'active_months' => 13]]], ['activities.1.income', 'activities.1.expenses', 'activities.1.active_months']];
        yield 'neexistující datum dítěte' => [['children' => [$child, ['birth_date' => '2021-02-31'] + $child]], ['children.1.birth_date']];
        yield 'měsíc a pořadí dítěte' => [['children' => [['months' => [['month' => 13, 'order' => 4, 'claimed' => true]]] + $child]], ['children.0.months.0.month', 'children.0.months.0.order']];
        yield 'dítě bez rodného čísla a data' => [['children' => [['birth_date' => ''] + $child]], ['children.0.birth_number']];
        yield 'manžel' => [['spouse_claim' => ['eligible_months' => 13, 'own_income' => -1, 'birth_date' => '31. 1. 1985'] + $spouse], ['spouse_claim.eligible_months', 'spouse_claim.own_income', 'spouse_claim.birth_date']];
        yield 'manžel bez rodného čísla a data' => [['spouse_claim' => ['birth_date' => null] + $spouse], ['spouse_claim.birth_number']];
        yield 'měsíce OSVČ' => [['osvc_months' => [['month' => 0, 'assessment_base' => -1]]], ['osvc_months.0.month', 'osvc_months.0.assessment_base']];
        yield 'neznámá volba' => [['activity_rate' => 50, 'flat_tax_band' => 'band4'], ['activity_rate', 'flat_tax_band']];
        yield 'neznámá volba činnosti' => [['activities' => [['name' => 'A', 'nace_code' => '62020', 'expense_mode' => 'skutecne', 'expense_rate' => 70]]], ['activities.0.expense_mode', 'activities.0.expense_rate']];
        yield 'měsíc OSVČ bez čísla a s neznámým stavem' => [['osvc_months' => [['month' => 1, 'activity_status' => 'hlavni'], ['activity_status' => 'main']]], ['osvc_months.0.activity_status', 'osvc_months.1.month']];
        yield 'oddíl nebo řádek jiného tvaru' => [['children' => 'x', 'osvc_months' => ['x'], 'spouse_claim' => 'x'], ['children', 'osvc_months.0', 'spouse_claim']];
        yield 'manžel bez měsíců' => [['spouse_claim' => ['eligible_months' => 0] + $spouse], ['spouse_claim.eligible_months']];
        yield 'nečitelné rodné číslo' => [['children' => [['birth_number' => 'nevím'] + $child, ['birth_number' => '200501/12'] + $child], 'spouse_claim' => ['birth_number' => '85 05 01 / 12A4'] + $spouse],
            ['children.0.birth_number', 'children.1.birth_number', 'spouse_claim.birth_number']];
        yield 'dlouhý text' => [['activities' => [['name' => str_repeat('ž', 191), 'nace_code' => '1234567']]], ['activities.0.name', 'activities.0.nace_code']];
    }

    /** @param array<string,mixed> $body @param list<string> $fields */
    #[DataProvider('invalidProfiles')]
    public function testTaxProfileRejectsValuesItCannotStore(array $body, array $fields): void
    {
        $this->profiles->upsert($this->supplierId, self::PROFILE_YEAR, ['donations' => 1500, 'mortgage_months' => 6]);
        $before = $this->profiles->find($this->supplierId, self::PROFILE_YEAR);

        [$req, $res] = $this->req('PUT', ['year' => self::PROFILE_YEAR] + $body);
        $r = $this->taxAction->updateProfile($req, $res);

        self::assertSame(422, $r->getStatusCode(), (string) $r->getBody());
        $error = $this->json($r)['error'];
        self::assertSame('validation_failed', $error['code']);
        self::assertEqualsCanonicalizing($fields, array_keys($error['fields']));
        foreach ($error['fields'] as $messages) {
            self::assertNotSame($messages[0], \MyInvoice\I18n\ErrorCatalog::lookup($messages[0], 'en'), 'Hláška nemá anglický překlad.');
        }
        self::assertSame($before, $this->profiles->find($this->supplierId, self::PROFILE_YEAR));
    }

    public function testTaxProfileBlankValuesAreZero(): void
    {
        $this->profiles->upsert($this->supplierId, self::PROFILE_YEAR, ['donations' => 1500, 'ztpp_months' => 6]);
        [$req, $res] = $this->req('PUT', ['year' => self::PROFILE_YEAR, 'donations' => '', 'ztpp_months' => null, 'mortgage_months' => '',
            'activities' => [['name' => 'A', 'nace_code' => '62020', 'income' => '', 'expenses' => null, 'active_months' => '']],
            'children' => [['first_name' => 'Ema', 'last_name' => 'Testová', 'birth_date' => '2020-05-01', 'preschool_expenses' => '', 'months' => []]]]);
        $r = $this->taxAction->updateProfile($req, $res);
        self::assertSame(200, $r->getStatusCode(), (string) $r->getBody());
        $p = $this->profiles->find($this->supplierId, self::PROFILE_YEAR);
        self::assertSame([0.0, 0, 0], [$p['donations'], $p['ztpp_months'], $p['mortgage_months']]);
        self::assertSame([0.0, 0.0, 0], [$p['activities'][0]['income'], $p['activities'][0]['expenses'], $p['activities'][0]['active_months']]);
    }

    /** Údaj uložený dřív mimo dnešní meze nesmí bránit uložení jiných polí, jeho nová nesmyslná hodnota ano. */
    public function testTaxProfileKeepsEarlierStoredValues(): void
    {
        $this->profiles->upsert($this->supplierId, self::PROFILE_YEAR, ['activities' => [['name' => 'A', 'nace_code' => '62020']]]);
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE tax_profiles SET dip_contrib = 5000000000000, mortgage_months = 14 WHERE supplier_id = ? AND year = ?')
            ->execute([$this->supplierId, self::PROFILE_YEAR]);
        $pdo->prepare('UPDATE tax_profile_activities SET income_amount = 5000000000000 WHERE supplier_id = ? AND year = ?')
            ->execute([$this->supplierId, self::PROFILE_YEAR]);
        $loaded = $this->profiles->find($this->supplierId, self::PROFILE_YEAR);

        [$req, $res] = $this->req('PUT', ['donations' => 1500] + $loaded);
        $r = $this->taxAction->updateProfile($req, $res);
        self::assertSame(200, $r->getStatusCode(), (string) $r->getBody());
        $p = $this->profiles->find($this->supplierId, self::PROFILE_YEAR);
        self::assertSame([1500.0, 5000000000000.0, 5000000000000.0], [$p['donations'], $p['dip_contrib'], $p['activities'][0]['income']]);

        [$req, $res] = $this->req('PUT', ['year' => self::PROFILE_YEAR, 'dip_contrib' => 6000000000000]);
        self::assertSame(422, $this->taxAction->updateProfile($req, $res)->getStatusCode());
    }

    /** Prázdné mapy nové uzávěrky musí být v JSON objekty: do pole `[]` dopsané klíče klient při odeslání ztratí. */
    public function testNewAnnualClosingSerializesEmptyMapsAsObjects(): void
    {
        [$req, $res] = $this->req('GET');
        $body = (string) $this->closingAction->get($req, $res, ['year' => (string) self::PROFILE_YEAR])->getBody();
        $closing = json_decode($body);
        foreach (['checklist', 'opening_balances', 'closing_balances'] as $key) {
            self::assertEquals(new \stdClass(), $closing->{$key}, $body);
        }
        self::assertSame([], $closing->unsupported_cases);
        self::assertSame([], $closing->adjustments);
    }

    /** @return iterable<string,array{0:array<string,mixed>,1:list<string>}> */
    public static function invalidClosings(): iterable
    {
        $item = ['adjustment_on' => '2025-06-30', 'kind' => 'barter', 'direction' => 'increase', 'amount' => 100, 'description' => 'Výměna'];

        yield 'záporné a nečitelné zůstatky' => [['opening_balances' => ['bank' => -500, 'cash' => 100], 'closing_balances' => ['bank' => '12 000', 'cash' => 1e13]],
            ['opening_balances.bank', 'closing_balances.bank', 'closing_balances.cash']];
        yield 'neznámá položka zůstatků' => [['opening_balances' => ['cahs' => 100]], ['opening_balances.cahs']];
        yield 'neznámá a nečitelná kontrola' => [['checklist' => ['neznama' => true, 'non_cash_reviewed' => 'false']], ['checklist.neznama', 'checklist.non_cash_reviewed']];
        yield 'oddíl místo mapy text' => [['closing_balances' => 'x', 'adjustments' => 'x'], ['closing_balances', 'adjustments']];
        yield 'částky úprav' => [['adjustments' => [$item, ['amount' => -100] + $item, ['amount' => 'abc'] + $item]], ['adjustments.1.amount', 'adjustments.2.amount']];
        yield 'druh a směr úpravy' => [['adjustments' => [['kind' => 'bater', 'direction' => 'inc'] + $item]], ['adjustments.0.kind', 'adjustments.0.direction']];
        yield 'datum mimo rok' => [['adjustments' => [['adjustment_on' => '2024-12-31'] + $item, ['adjustment_on' => '2025-02-30'] + $item]], ['adjustments.0.adjustment_on', 'adjustments.1.adjustment_on']];
        yield 'dlouhé texty' => [['unsupported_cases' => [str_repeat('ž', 501)], 'adjustments' => [['description' => str_repeat('ž', 501), 'evidence_ref' => str_repeat('ž', 191)] + $item]],
            ['unsupported_cases.0', 'adjustments.0.description', 'adjustments.0.evidence_ref']];
        yield 'položka není objekt' => [['adjustments' => ['x', $item]], ['adjustments.0']];
    }

    /** @param array<string,mixed> $body @param list<string> $fields */
    #[DataProvider('invalidClosings')]
    public function testAnnualClosingRejectsValuesItCannotStore(array $body, array $fields): void
    {
        $row = $this->closing->get($this->supplierId, self::PROFILE_YEAR);
        $before = $this->closing->save($this->supplierId, self::PROFILE_YEAR, [
            'opening_balances' => ['bank' => 200], 'checklist' => ['cash_journal_reviewed' => true],
            'adjustments' => [['adjustment_on' => '2025-01-31', 'kind' => 'setoff', 'direction' => 'decrease', 'amount' => 50, 'description' => 'Zápočet']],
        ], (int) $row['row_version'], $this->userId);

        [$req, $res] = $this->req('PUT', ['row_version' => $before['row_version']] + $body);
        $r = $this->closingAction->save($req, $res, ['year' => (string) self::PROFILE_YEAR]);

        self::assertSame(422, $r->getStatusCode(), (string) $r->getBody());
        $error = $this->json($r)['error'];
        self::assertSame('tax_evidence_closing_invalid', $error['code']);
        self::assertEqualsCanonicalizing($fields, array_keys($error['fields']));
        foreach ($error['fields'] as $messages) {
            self::assertNotSame($messages[0], \MyInvoice\I18n\ErrorCatalog::lookup($messages[0], 'en'), 'Hláška nemá anglický překlad.');
        }
        self::assertSame($before, $this->closing->get($this->supplierId, self::PROFILE_YEAR));
    }

    /** Prázdná hodnota je nula a načtená uzávěrka se dá beze změny poslat zpět. */
    public function testAnnualClosingAcceptsBlankAndItsOwnResponse(): void
    {
        $row = $this->closing->get($this->supplierId, self::PROFILE_YEAR);
        $row = $this->closing->save($this->supplierId, self::PROFILE_YEAR, [
            'opening_balances' => ['bank' => 200, 'cash' => '15.50'], 'checklist' => ['cash_journal_reviewed' => 1, 'non_cash_reviewed' => null],
            'adjustments' => [['adjustment_on' => '2025-01-31', 'amount' => '', 'description' => '']],
        ], (int) $row['row_version'], $this->userId);
        self::assertSame([200.0, 15.5], [$row['opening_balances']['bank'], $row['opening_balances']['cash']]);
        self::assertSame(['section23_other', 'neutral', 0.0], [$row['adjustments'][0]['kind'], $row['adjustments'][0]['direction'], $row['adjustments'][0]['amount']]);

        [$req, $res] = $this->req('GET');
        $loaded = $this->json($this->closingAction->get($req, $res, ['year' => (string) self::PROFILE_YEAR]));
        [$req, $res] = $this->req('PUT', ['opening_balances' => ['bank' => ''] + $loaded['opening_balances']] + $loaded);
        $r = $this->closingAction->save($req, $res, ['year' => (string) self::PROFILE_YEAR]);
        self::assertSame(200, $r->getStatusCode(), (string) $r->getBody());
        self::assertSame([0.0, 15.5], array_map(floatval(...), [$this->json($r)['opening_balances']['bank'], $this->json($r)['opening_balances']['cash']]));
    }

    /** Hodnotu, kterou nejde převést do JSON, nesmí nahradit prázdný obsah. */
    public function testUnencodableTextDoesNotEmptyStoredData(): void
    {
        $row = $this->closing->get($this->supplierId, self::PROFILE_YEAR);
        $row = $this->closing->save($this->supplierId, self::PROFILE_YEAR, ['unsupported_cases' => ['Syntetický případ']], (int) $row['row_version'], $this->userId);
        try {
            $this->closing->save($this->supplierId, self::PROFILE_YEAR, ['unsupported_cases' => ["Vadn\xE9 k\xF3dov\xE1n\xED"]], (int) $row['row_version'], $this->userId);
            self::fail('Vadné kódování prošlo.');
        } catch (\JsonException) {
            self::assertSame(['Syntetický případ'], $this->closing->get($this->supplierId, self::PROFILE_YEAR)['unsupported_cases']);
        }

        $return = $this->returns->create($this->supplierId, self::YEAR, 'fo', ['notes' => 'Poznámka'], $this->userId);
        try {
            $this->returns->updateInputs($this->supplierId, self::YEAR, 'fo', ['notes' => "Vadn\xE9 k\xF3dov\xE1n\xED"], (int) $return['row_version']);
            self::fail('Vadné kódování prošlo.');
        } catch (\JsonException) {
            self::assertSame('Poznámka', $this->returns->find($this->supplierId, self::YEAR, 'fo')['inputs']['notes']);
        }
    }

    public function testAnnualClosingSaveKeepsOmittedSections(): void
    {
        $row = $this->closing->get($this->supplierId, self::PROFILE_YEAR);
        $row = $this->closing->save($this->supplierId, self::PROFILE_YEAR, [
            'checklist' => ['cash_journal_reviewed' => true, 'non_cash_reviewed' => true],
            'opening_balances' => ['cash' => 100, 'bank' => 200],
            'closing_balances' => ['bank' => 50],
            'unsupported_cases' => ['Syntetický případ'],
        ], (int) $row['row_version'], $this->userId);

        $row = $this->closing->save($this->supplierId, self::PROFILE_YEAR, [], (int) $row['row_version'], $this->userId);
        self::assertTrue($row['checklist']['cash_journal_reviewed']);
        self::assertEqualsWithDelta(100.0, (float) $row['opening_balances']['cash'], 0.001);
        self::assertEqualsWithDelta(50.0, (float) $row['closing_balances']['bank'], 0.001);
        self::assertSame(['Syntetický případ'], $row['unsupported_cases']);

        $row = $this->closing->save($this->supplierId, self::PROFILE_YEAR, [
            'checklist' => ['non_cash_reviewed' => false],
            'opening_balances' => ['bank' => 7],
            'unsupported_cases' => null,
        ], (int) $row['row_version'], $this->userId);
        self::assertTrue($row['checklist']['cash_journal_reviewed'], 'Klíč checklistu mimo tělo zůstává.');
        self::assertFalse($row['checklist']['non_cash_reviewed']);
        self::assertEqualsWithDelta(100.0, (float) $row['opening_balances']['cash'], 0.001);
        self::assertEqualsWithDelta(7.0, (float) $row['opening_balances']['bank'], 0.001);
        self::assertSame([], $row['unsupported_cases'], 'Explicitní null maže.');
    }

    /** @param array<string,mixed> $profile */
    private function putProfile(array $profile): array
    {
        [$req, $res] = $this->req('PUT', ['year' => self::PROFILE_YEAR] + $profile);
        $r = $this->taxAction->updateProfile($req, $res);
        return [$r->getStatusCode(), $this->json($r)];
    }

    /** Zdvojený měsíc narazil až na klíč tabulky a skončil chybou serveru. */
    public function testTaxProfileRefusesRepeatedMonths(): void
    {
        $month = static fn (int $m): array => ['month' => $m, 'order' => 1, 'claimed' => true];
        [$status, $body] = $this->putProfile([
            'osvc_months' => [['month' => 3, 'activity_status' => 'main'], ['month' => '3', 'activity_status' => 'secondary']],
            'children' => [['first_name' => 'Synteta', 'last_name' => 'Zkušební', 'birth_date' => '2015-04-11', 'months' => [$month(1), $month(2), $month(1)]]],
        ]);

        self::assertSame(422, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        self::assertEqualsCanonicalizing(['osvc_months.1.month', 'children.0.months.2.month'], array_keys($body['error']['fields']));

        [$status, $body] = $this->putProfile(['children' => [['first_name' => 'Synteta', 'last_name' => 'Zkušební', 'birth_date' => '2015-04-11',
            'months' => [$month(1), ['month' => 1, 'claimed' => 'false'], $month(2)]]]]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        self::assertSame([1, 2], array_column($body['profile']['children'][0]['months'], 'month'));
    }

    /** Text „false" je ne, nesmyslná hodnota se odmítne. */
    public function testTaxProfileReadsTextFlags(): void
    {
        [$status, $body] = $this->putProfile([
            'spouse_credit' => 'false', 'is_secondary' => 'true', 'sickness_insured' => '0', 'mortgage_pre_2021' => 1,
            'spouse_claim' => ['first_name' => 'Synteta', 'last_name' => 'Zkušební', 'birth_date' => '1985-05-05', 'eligible_months' => 12,
                'ztpp' => 'false', 'income_proved' => true, 'shared_household_proved' => 'true', 'child_under_three_proved' => 'false'],
        ]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $profile = $body['profile'];
        self::assertSame([false, true, false, true], [$profile['spouse_credit'], $profile['is_secondary'], $profile['sickness_insured'], $profile['mortgage_pre_2021']]);
        self::assertSame([false, true, true, false], [$profile['spouse_claim']['ztpp'], $profile['spouse_claim']['income_proved'],
            $profile['spouse_claim']['shared_household_proved'], $profile['spouse_claim']['child_under_three_proved']]);

        [$status, $body] = $this->putProfile(['spouse_credit' => 'možná', 'osvc_months' => [['month' => 1, 'employed' => []]]]);
        self::assertSame(422, $status);
        self::assertSame(['spouse_credit', 'osvc_months.0.employed'], array_keys($body['error']['fields']));
    }
}
