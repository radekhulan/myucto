<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Payroll;

use MyInvoice\Action\Payroll\PayrollEmployerSettingsAction;
use MyInvoice\Action\Payroll\PayrollOfficeRegistrationAction;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\Payroll\PayrollEmployerSettingsRepository;
use MyInvoice\Service\Accounting\ChartAccountUsage;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Payroll\Calculation\PayrollWageRounding;
use MyInvoice\Service\Payroll\Calculation\PayrollWageRoundingPolicy;
use MyInvoice\Service\Payroll\PayrollAccountingDefaults;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

#[Group('integration')]
final class PayrollEmployerSettingsApiTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private PayrollEmployerSettingsAction $action;
    private PayrollOfficeRegistrationAction $registrationAction;
    private PayrollEmployerSettingsRepository $repository;
    private int $userId;
    private int $supplierId;
    private int $otherSupplierId;
    private bool $inTx = false;

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }

        try {
            $container = \MyInvoice\Tests\Support\PayrollTestContainer::build();
            $this->db = $container->get(Connection::class);
            $this->action = $container->get(PayrollEmployerSettingsAction::class);
            $this->registrationAction = $container->get(PayrollOfficeRegistrationAction::class);
            $this->repository = $container->get(PayrollEmployerSettingsRepository::class);
            $seeder = $container->get(ChartOfAccountsSeeder::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }

        if (!$this->db->hasTable('payroll_employer_settings')
            || !$this->db->hasTable('payroll_offices')) {
            $this->markTestSkipped('Migrace 1189 neproběhla.');
        }

        $pdo = $this->db->pdo();
        $sourceSupplierId = (int) ($pdo->query(
            'SELECT id FROM supplier ORDER BY id LIMIT 1'
        )->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query(
            'SELECT id FROM users ORDER BY id LIMIT 1'
        )->fetchColumn() ?: 0);
        if ($sourceSupplierId === 0 || $this->userId === 0) {
            $this->markTestSkipped('Chybí supplier nebo uživatel.');
        }

        $pdo->beginTransaction();
        $this->inTx = true;
        $this->supplierId = $this->createIsolatedSupplier($pdo, $sourceSupplierId);
        $this->otherSupplierId = $this->createIsolatedSupplier($pdo, $sourceSupplierId);
        $pdo->prepare(
            "UPDATE supplier
                SET payroll_enabled = 1, accounting_mode = 'double_entry'
              WHERE id IN (?, ?)"
        )->execute([$this->supplierId, $this->otherSupplierId]);
        $seeder->seedForSupplier($this->supplierId);
        $seeder->seedForSupplier($this->otherSupplierId);
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->inTx) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->pdo()->rollBack();
            }
            $this->db->close();
        }
    }

    public function testDefaultsIncludeEmployeesPartnerStatutoryAndInstitutionAccounts(): void
    {
        $response = $this->action->get(
            $this->request('GET', $this->supplierId),
            new Response(),
        );

        self::assertSame(200, $response->getStatusCode());
        $settings = $this->json($response)['settings'];
        self::assertSame(0, $settings['row_version']);
        self::assertSame([], $settings['offices']);
        self::assertSame([
            'employment_gross_debit' => '521',
            'employment_gross_credit' => '331',
            'partner_gross_debit' => '522',
            'partner_gross_credit' => '366',
            'statutory_gross_debit' => '523',
            'statutory_gross_credit' => '366',
            'employer_insurance_debit' => '524',
            'social_insurance_credit' => '336.100',
            'health_insurance_credit' => '336.200',
            'income_tax_credit' => '342.100',
            'withholding_tax_credit' => '342.200',
            'other_deductions_credit' => '379.100',
            'enforcement_deductions_credit' => '379.200',
            // Výnos z paušálu plátce mzdy — osnova firmy 648 má.
            'enforcement_fee_revenue_credit' => '648',
            'partner_settlement_credit' => '365',
            'risky_savings_debit' => '527',
            'risky_savings_credit' => '379.300',
            'employee_receivable_debit' => '335',
            'non_deductible_benefit_debit' => '528',
            'travel_expense_debit' => '512',
            'accident_insurance_debit' => '548',
            'accident_insurance_credit' => '379.400',
            // Nově zakládané firmě se nabídne 523/331 u jednatele bez podílu.
            'statutory_nonpartner_gross_credit' => '331',
            'employee_social_insurance_credit' => '',
            'employee_health_insurance_credit' => '',
            'partner_social_insurance_credit' => '',
            'partner_health_insurance_credit' => '',
            'employer_social_insurance_credit' => '',
            'employer_health_insurance_credit' => '',
            'employer_social_insurance_debit' => '',
            'employer_health_insurance_debit' => '',
        ], $settings['accounts']);
    }

    public function testInsuranceDetailsAreOptInPreservedByOlderClientsAndClearable(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            "INSERT INTO chart_of_accounts
                (supplier_id, account_code, name, account_type, normal_side, is_synthetic, parent_id, is_active, tax_deductibility)
             SELECT supplier_id, CONCAT(account_code, '.987'), 'Pojistné', account_type, normal_side, 0, id, 1, tax_deductibility
               FROM chart_of_accounts WHERE supplier_id = ? AND account_code IN ('336', '524')"
        )->execute([$this->supplierId]);
        $details = [
            'employee_social_insurance_credit' => '336.100',
            'employee_health_insurance_credit' => '336.200',
            'partner_social_insurance_credit' => '336.100',
            'partner_health_insurance_credit' => '336.987',
            'employer_social_insurance_credit' => '336.100',
            'employer_health_insurance_credit' => '336.200',
            'employer_social_insurance_debit' => '524.987',
            'employer_health_insurance_debit' => '524',
        ];
        $payload = $this->payload('MAIN', 'Mzdová účtárna');
        self::assertSame([], array_intersect_key($payload['accounts'], $details));
        $payload['accounts'] += $details;
        $first = $this->json($this->put($this->supplierId, $payload))['settings'];
        self::assertSame($details, array_intersect_key($first['accounts'], $details));
        $usage = new ChartAccountUsage($this->db);
        $find = $pdo->prepare('SELECT id FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?');
        $find->execute([$this->supplierId, '336.987']);
        $id = (int) $find->fetchColumn();
        self::assertContains('mzdy', $usage->usages($this->supplierId, $id, '336.987'));
        self::assertNotContains('mzdy', $usage->usages($this->otherSupplierId, $id, '336.987'));

        $payload['row_version'] = $first['row_version'];
        $payload['accounts'] = PayrollAccountingDefaults::codes();
        $second = $this->json($this->put($this->supplierId, $payload))['settings'];
        self::assertSame($details, array_intersect_key($second['accounts'], $details));

        $payload['row_version'] = $second['row_version'];
        $payload['accounts']['partner_health_insurance_credit'] = ' ';
        $third = $this->json($this->put($this->supplierId, $payload))['settings'];
        $details['partner_health_insurance_credit'] = '';
        self::assertSame($details, array_intersect_key($third['accounts'], $details));
        self::assertNotContains('mzdy', $usage->usages($this->supplierId, $id, '336.987'));
    }

    public function testInsuranceDetailsRejectUnrelatedOrInactiveAccounts(): void
    {
        $payload = $this->payload('MAIN', 'Mzdová účtárna');
        $this->db->pdo()->prepare(
            "UPDATE chart_of_accounts SET is_active = 0 WHERE supplier_id = ? AND account_code = '336.200'"
        )->execute([$this->supplierId]);
        $payload['accounts']['health_insurance_credit'] = '336';
        foreach ([
            'employee_health_insurance_credit' => '336.200',
            'partner_social_insurance_credit' => '331',
            'employer_health_insurance_debit' => '521',
            'employer_social_insurance_credit' => '336.999',
        ] as $key => $code) {
            $payload['accounts'][$key] = $code;
            $rejected = $this->put($this->supplierId, $payload);
            self::assertSame(422, $rejected->getStatusCode(), $key);
            self::assertStringContainsString($code, $this->json($rejected)['error']['message']);
            unset($payload['accounts'][$key]);
        }
    }

    public function testNonprofitDefaultsFollowItsOwnChart(): void
    {
        $frameworks = new \MyInvoice\Service\Accounting\AccountingFrameworkService(
            $this->db, new \MyInvoice\Repository\AccountingFrameworkRepository($this->db),
        );
        self::assertTrue($frameworks->adoptCz504BaselineForNewSupplier($this->supplierId));

        $response = $this->action->get($this->request('GET', $this->supplierId), new Response());
        self::assertSame(200, $response->getStatusCode());
        $accounts = $this->json($response)['settings']['accounts'];
        foreach ([
            'accident_insurance_debit' => '525',
            'accident_insurance_credit' => '379.400',
            'enforcement_fee_revenue_credit' => '649',
            'social_insurance_credit' => '336.100',
            'health_insurance_credit' => '336.200',
            'income_tax_credit' => '342.100',
            'withholding_tax_credit' => '342.200',
        ] as $key => $account) {
            self::assertSame($account, $accounts[$key], $key);
        }
    }

    public function testAccountantCanReadOnlyOnboardingDefaultsForCurrentFirm(): void
    {
        $saved = $this->put($this->supplierId, $this->payload('VZOR', 'Vzorová účtárna'));
        self::assertSame(200, $saved->getStatusCode());
        $office = $this->json($saved)['settings']['offices'][0];

        $request = $this->request('GET', $this->supplierId, 'accountant');
        self::assertSame(403, $this->action->get($request, new Response())->getStatusCode());
        $defaults = $this->action->onboardingDefaults($request, new Response());
        self::assertSame(200, $defaults->getStatusCode());
        self::assertSame([
            'default_office_id' => $office['id'],
            'default_health_insurer_code' => '111',
            'offices' => [['id' => $office['id'], 'code' => 'VZOR', 'name' => 'Vzorová účtárna']],
        ], $this->json($defaults));

        $otherFirm = $this->action->onboardingDefaults(
            $this->request('GET', $this->otherSupplierId, 'accountant'), new Response(),
        );
        self::assertSame(200, $otherFirm->getStatusCode());
        self::assertSame([
            'default_office_id' => null,
            'default_health_insurer_code' => null,
            'offices' => [],
        ], $this->json($otherFirm));
    }

    /**
     * Odměna jednatele bez podílu (523/331) se zapíná jen výslovně: klient, který
     * předkontaci neposlal (import, převod, starší klient), ji stávající firmě
     * nezapne a zápis odměny jednatele zůstane 523/366.
     */
    public function testStatutoryNonPartnerAccountIsOnlySwitchedOnExplicitly(): void
    {
        $payload = $this->payload('VZOROV', 'Vzorová účtárna');
        unset($payload['accounts']['statutory_nonpartner_gross_credit']);
        $first = $this->json($this->put($this->supplierId, $payload))['settings'];
        self::assertSame('', $first['accounts']['statutory_nonpartner_gross_credit']);

        $payload['row_version'] = 1;
        $payload['accounts']['statutory_nonpartner_gross_credit'] = '331';
        $second = $this->json($this->put($this->supplierId, $payload))['settings'];
        self::assertSame('331', $second['accounts']['statutory_nonpartner_gross_credit']);

        $payload['row_version'] = 2;
        unset($payload['accounts']['statutory_nonpartner_gross_credit']);
        $third = $this->json($this->put($this->supplierId, $payload))['settings'];
        self::assertSame('', $third['accounts']['statutory_nonpartner_gross_credit'], 'Klient, který klíč nezná, ho vypne jako dřív nenastavený.');
    }

    /**
     * Firma, která výnosový účet 648 v osnově nemá, nesmí kvůli nové
     * předkontaci přijít o možnost uložit nastavení mezd: paušál plátce mzdy
     * zůstane nenastavený a účtuje se jako dřív.
     */
    public function testFeeRevenueAccountStaysEmptyWithoutRevenueAccountInChart(): void
    {
        $this->db->pdo()->prepare(
            "UPDATE chart_of_accounts SET is_active = 0
              WHERE supplier_id = ? AND account_code = '648'"
        )->execute([$this->supplierId]);

        $response = $this->action->get(
            $this->request('GET', $this->supplierId),
            new Response(),
        );

        self::assertSame('', $this->json($response)['settings']['accounts']['enforcement_fee_revenue_credit']);
    }

    public function testTaxEvidenceSavesEmployerWithoutChartAndSkipsPostingChanges(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET accounting_mode = 'tax_evidence' WHERE id = ?")
            ->execute([$this->supplierId]);
        $pdo->prepare('DELETE FROM chart_of_accounts WHERE supplier_id = ?')->execute([$this->supplierId]);

        $settings = $this->json($this->action->get($this->request('GET', $this->supplierId), new Response()))['settings'];
        self::assertFalse($settings['posting_accounts_required']);
        $payload = $this->payload('MAIN', 'Mzdová účtárna');
        unset($payload['accounts']);
        $saved = $this->put($this->supplierId, $payload);
        self::assertSame(200, $saved->getStatusCode(), (string) $saved->getBody());
        $first = $this->json($saved)['settings'];
        self::assertFalse($first['posting_accounts_required']);
        self::assertSame('MAIN', $first['default_office_code']);
        self::assertSame(1, $first['row_version']);

        $payload['row_version'] = 1;
        $payload['payroll_contact_name'] = 'Nový kontakt';
        $payload['accounts'] = ['employment_gross_debit' => 'neplatný účet'];
        $payload['posting_granularity'] = 'employee';
        $saved = $this->put($this->supplierId, $payload);
        self::assertSame(200, $saved->getStatusCode(), (string) $saved->getBody());
        $second = $this->json($saved)['settings'];
        self::assertSame('Nový kontakt', $second['payroll_contact_name']);
        self::assertSame($first['accounts'], $second['accounts']);
        self::assertSame($first['posting_granularity'], $second['posting_granularity']);
        self::assertSame(2, $second['row_version']);

        $payload = $this->payload('MAIN', 'Mzdová účtárna');
        unset($payload['accounts']);
        $rejected = $this->put($this->otherSupplierId, $payload + ['posting_accounts_required' => false]);
        self::assertSame(422, $rejected->getStatusCode());
    }

    public function testSettingsAreSavedAndTenantIsolated(): void
    {
        $first = $this->put($this->supplierId, $this->payload('VZOROV', 'Vzorová účtárna'));
        self::assertSame(200, $first->getStatusCode());
        $saved = $this->json($first)['settings'];
        self::assertSame(1, $saved['row_version']);
        self::assertSame('VZOROV', $saved['default_office_code']);
        self::assertSame('P12345678', $saved['employer_registration_number']);
        self::assertArrayNotHasKey('health_insurance_payer_number', $saved);
        self::assertCount(1, $saved['offices']);

        $updatedPayload = $this->payload('BRNO', 'Brněnská účtárna');
        $updatedPayload['row_version'] = 1;
        $updatedPayload['offices'][] = [
            'code' => 'VZOROV',
            'name' => 'Vzorová účtárna',
            'is_active' => false,
        ];
        $updated = $this->put($this->supplierId, $updatedPayload);
        self::assertSame(200, $updated->getStatusCode());
        $updatedSettings = $this->json($updated)['settings'];
        self::assertSame(2, $updatedSettings['row_version']);
        self::assertSame('BRNO', $updatedSettings['default_office_code']);
        self::assertFalse(array_column($updatedSettings['offices'], null, 'code')['VZOROV']['is_active']);

        $other = $this->action->get(
            $this->request('GET', $this->otherSupplierId),
            new Response(),
        );
        self::assertSame(200, $other->getStatusCode());
        $otherSettings = $this->json($other)['settings'];
        self::assertSame(0, $otherSettings['row_version']);
        self::assertSame([], $otherSettings['offices']);

        $count = $this->db->pdo()->prepare(
            'SELECT COUNT(*) FROM payroll_offices WHERE supplier_id = ?'
        );
        $count->execute([$this->otherSupplierId]);
        self::assertSame(0, (int) $count->fetchColumn());
    }

    public function testWageRoundingIsSavedKeptWhenOmittedAndValidated(): void
    {
        $payload = $this->payload('VZOROV', 'Vzorová účtárna');
        $first = $this->json($this->put($this->supplierId, $payload))['settings'];
        self::assertSame('ceil', $first['wage_rounding']);
        self::assertSame(
            PayrollWageRounding::Ceil,
            PayrollWageRoundingPolicy::forSupplier($this->db, $this->supplierId),
        );

        $payload['row_version'] = 1;
        $payload['wage_rounding'] = 'half_up';
        $second = $this->json($this->put($this->supplierId, $payload))['settings'];
        self::assertSame('half_up', $second['wage_rounding']);
        self::assertSame(
            PayrollWageRounding::HalfUp,
            PayrollWageRoundingPolicy::forSupplier($this->db, $this->supplierId),
        );

        // Klient, který volbu nezná, ji uložením jiných údajů nepřepíše.
        unset($payload['wage_rounding']);
        $payload['row_version'] = 2;
        self::assertSame('half_up', $this->json($this->put($this->supplierId, $payload))['settings']['wage_rounding']);

        $payload['row_version'] = 3;
        $payload['wage_rounding'] = 'down';
        self::assertSame(422, $this->put($this->supplierId, $payload)->getStatusCode());
    }

    public function testCompanyMealThresholdCanBeSavedInheritedAndCleared(): void
    {
        $payload = $this->payload('VZOROV', 'Syntetická účtárna');
        $payload['meal_minimum_work_minutes'] = 240;
        $first = $this->json($this->put($this->supplierId, $payload))['settings'];
        self::assertSame(240, $first['meal_minimum_work_minutes']);

        unset($payload['meal_minimum_work_minutes']);
        $payload['row_version'] = $first['row_version'];
        $updated = $this->json($this->put($this->supplierId, $payload))['settings'];
        self::assertSame(240, $updated['meal_minimum_work_minutes']);

        $payload['row_version'] = $updated['row_version'];
        $payload['meal_minimum_work_minutes'] = null;
        self::assertNull($this->json($this->put($this->supplierId, $payload))['settings']['meal_minimum_work_minutes']);
    }

    public function testPostingGranularityIsSavedKeptWhenOmittedAndValidated(): void
    {
        $payload = $this->payload('VZOROV', 'Vzorová účtárna');
        $first = $this->json($this->put($this->supplierId, $payload))['settings'];
        self::assertSame('summary', $first['posting_granularity']);

        $payload['row_version'] = 1;
        $payload['posting_granularity'] = 'employee';
        self::assertSame(
            'employee',
            $this->json($this->put($this->supplierId, $payload))['settings']['posting_granularity'],
        );

        // Klient, který volbu nezná, ji uložením jiných údajů nepřepíše.
        unset($payload['posting_granularity']);
        $payload['row_version'] = 2;
        self::assertSame(
            'employee',
            $this->json($this->put($this->supplierId, $payload))['settings']['posting_granularity'],
        );

        $payload['row_version'] = 3;
        $payload['posting_granularity'] = 'person';
        self::assertSame(422, $this->put($this->supplierId, $payload)->getStatusCode());
    }

    public function testLegacyOfficeVariableSymbolCannotBeOverwrittenByBulkSettings(): void
    {
        $created = $this->put($this->supplierId, $this->payload('MAIN', 'Mzdová účtárna'));
        self::assertSame(200, $created->getStatusCode());
        $this->db->pdo()->prepare(
            'UPDATE payroll_offices SET social_security_variable_symbol = ? WHERE supplier_id = ? AND code = ?'
        )->execute(['0012345678', $this->supplierId, 'MAIN']);

        $withoutNewField = $this->payload('MAIN', 'Přejmenovaná účtárna');
        $withoutNewField['row_version'] = 1;
        $updated = $this->put($this->supplierId, $withoutNewField);
        self::assertSame(200, $updated->getStatusCode());
        $office = $this->json($updated)['settings']['offices'][0];
        self::assertSame('0012345678', $office['social_security_variable_symbol']);

        $overwrite = $this->payload('MAIN', 'Mzdová účtárna');
        $overwrite['row_version'] = 2;
        $overwrite['offices'][0]['social_security_variable_symbol'] = '0099999999';
        $rejected = $this->put($this->supplierId, $overwrite);
        self::assertSame(422, $rejected->getStatusCode());
        self::assertSame('validation_failed', $this->json($rejected)['error']['code']);
        $stored = $this->db->pdo()->prepare(
            'SELECT social_security_variable_symbol FROM payroll_offices WHERE supplier_id = ? AND code = ?'
        );
        $stored->execute([$this->supplierId, 'MAIN']);
        self::assertSame('0012345678', $stored->fetchColumn());
    }

    /**
     * N-2: na rozdíl od ostrého VS (viz test výše) je testovací VS ČSSZ přímo
     * zapisovatelný přes hromadné uložení nastavení — nemá účinnou historii.
     */
    public function testTestVariableSymbolIsSavedThroughBulkSettings(): void
    {
        $created = $this->put($this->supplierId, $this->payload('MAIN', 'Mzdová účtárna'));
        self::assertSame(200, $created->getStatusCode());

        $withTestVs = $this->payload('MAIN', 'Mzdová účtárna');
        $withTestVs['row_version'] = 1;
        $withTestVs['offices'][0]['test_social_security_variable_symbol'] = '1112223332';
        $updated = $this->put($this->supplierId, $withTestVs);
        self::assertSame(200, $updated->getStatusCode());
        $office = $this->json($updated)['settings']['offices'][0];
        self::assertSame('1112223332', $office['test_social_security_variable_symbol']);

        $stored = $this->db->pdo()->prepare(
            'SELECT test_social_security_variable_symbol FROM payroll_offices WHERE supplier_id = ? AND code = ?'
        );
        $stored->execute([$this->supplierId, 'MAIN']);
        self::assertSame('1112223332', $stored->fetchColumn());
    }

    public function testEffectiveOfficeRegistrationAcceptsEvidencedPastAndIsSessionTenantScoped(): void
    {
        if (!$this->db->hasTable('payroll_office_registration_versions')) {
            self::markTestSkipped('Migrace 1595 neproběhla.');
        }
        $created = $this->put($this->supplierId, $this->payload('MAIN', 'Mzdová účtárna'));
        self::assertSame(200, $created->getStatusCode());
        $officeId = (int) $this->json($created)['settings']['offices'][0]['id'];
        $body = [
            'effective_from' => '2026-01-01',
            'social_security_variable_symbol' => '1101234563',
            'source_reference' => 'synthetic:cssz-confirmation',
        ];

        $saved = $this->registrationAction->create(
            $this->request('POST', $this->supplierId)->withParsedBody($body),
            new Response(),
            ['officeId' => (string) $officeId],
        );
        self::assertSame(201, $saved->getStatusCode());
        self::assertSame('2026-01-01', $this->json($saved)['registration']['effective_from']);

        $foreign = $this->registrationAction->list(
            $this->request('GET', $this->otherSupplierId),
            new Response(),
            ['officeId' => (string) $officeId],
        );
        self::assertSame([], $this->json($foreign)['registrations']);

        $bearer = $this->registrationAction->list(
            $this->request('GET', $this->supplierId, 'admin', 'bearer'),
            new Response(),
            ['officeId' => (string) $officeId],
        );
        self::assertSame(403, $bearer->getStatusCode());
        self::assertSame('session_required', $this->json($bearer)['error']['code']);
    }

    /**
     * Zdroj registrace (odkaz na výměr) je poznámka do naší evidence, ne
     * požadavek ČSSZ — a přesto kvůli němu nešel uložit variabilní symbol
     * opsaný z papíru. Povinný zůstává jen VS: přiděluje ho ČSSZ jako
     * identifikátor plátce pojistného a jde na každý platební příkaz i do
     * podání.
     */
    public function testOfficeRegistrationSavesWithoutSourceButNeedsVariableSymbol(): void
    {
        if (!$this->db->hasTable('payroll_office_registration_versions')) {
            self::markTestSkipped('Migrace 1595 neproběhla.');
        }
        $created = $this->put($this->supplierId, $this->payload('MAIN', 'Mzdová účtárna'));
        self::assertSame(200, $created->getStatusCode());
        $officeId = (int) $this->json($created)['settings']['offices'][0]['id'];

        $withoutSource = $this->registrationAction->create(
            $this->request('POST', $this->supplierId)->withParsedBody([
                'effective_from' => '2026-01-01',
                'social_security_variable_symbol' => '1101234563',
            ]),
            new Response(),
            ['officeId' => (string) $officeId],
        );
        self::assertSame(201, $withoutSource->getStatusCode());
        self::assertSame(
            '1101234563',
            $this->json($withoutSource)['registration']['social_security_variable_symbol'],
        );
        self::assertSame('', $this->json($withoutSource)['registration']['source_reference']);

        $withoutSymbol = $this->registrationAction->create(
            $this->request('POST', $this->supplierId)->withParsedBody([
                'effective_from' => '2027-01-01',
                'social_security_variable_symbol' => '12345',
                'source_reference' => 'synthetic:cssz-confirmation',
            ]),
            new Response(),
            ['officeId' => (string) $officeId],
        );
        self::assertSame(422, $withoutSymbol->getStatusCode());
        self::assertSame('validation_failed', $this->json($withoutSymbol)['error']['code']);
    }

    /**
     * Kontrolní číslici a kód okresu VS ČSSZ dřív hlídala až příprava podání.
     * Uložení nového nebo změněného testovacího VS ji musí hlídat taky, ale
     * zástupný symbol, který už v databázi je, nesmí zablokovat uložení jiného
     * pole účtárny.
     */
    public function testChangedTestVariableSymbolMustPassCsszCheck(): void
    {
        $created = $this->put($this->supplierId, $this->payload('MAIN', 'Mzdová účtárna'));
        self::assertSame(200, $created->getStatusCode());

        $invalid = $this->payload('MAIN', 'Mzdová účtárna');
        $invalid['row_version'] = 1;
        $invalid['offices'][0]['test_social_security_variable_symbol'] = '1112223334';
        $rejected = $this->put($this->supplierId, $invalid);
        self::assertSame(422, $rejected->getStatusCode());
        $error = $this->json($rejected)['error'];
        self::assertSame('payroll_office_variable_symbol_invalid', $error['code']);
        self::assertSame('MAIN', $error['office_code']);
        self::assertSame('test_social_security_variable_symbol', $error['field']);
        self::assertStringContainsString('kontrolní číslice', $error['message']);

        $valid = $invalid;
        $valid['offices'][0]['test_social_security_variable_symbol'] = '1112223332';
        self::assertSame(200, $this->put($this->supplierId, $valid)->getStatusCode());

        $this->db->pdo()->prepare(
            'UPDATE payroll_offices SET test_social_security_variable_symbol = ? WHERE supplier_id = ? AND code = ?'
        )->execute(['1112223334', $this->supplierId, 'MAIN']);
        $renamed = $this->payload('MAIN', 'Přejmenovaná účtárna');
        $renamed['row_version'] = 2;
        $renamed['offices'][0]['test_social_security_variable_symbol'] = '1112223334';
        $kept = $this->put($this->supplierId, $renamed);
        self::assertSame(200, $kept->getStatusCode());
        self::assertSame('Přejmenovaná účtárna', $this->json($kept)['settings']['offices'][0]['name']);
    }

    public function testNewOfficeRegistrationVariableSymbolMustPassCsszCheck(): void
    {
        if (!$this->db->hasTable('payroll_office_registration_versions')) {
            self::markTestSkipped('Migrace 1595 neproběhla.');
        }
        $created = $this->put($this->supplierId, $this->payload('MAIN', 'Mzdová účtárna'));
        self::assertSame(200, $created->getStatusCode());
        $officeId = (int) $this->json($created)['settings']['offices'][0]['id'];
        $register = fn (string $date, string $symbol): Response => $this->registrationAction->create(
            $this->request('POST', $this->supplierId)->withParsedBody([
                'effective_from' => $date,
                'social_security_variable_symbol' => $symbol,
            ]),
            new Response(),
            ['officeId' => (string) $officeId],
        );

        // Zástupný symbol starší instalace, uložený dřív, než kontrola existovala.
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_office_registration_versions
                (supplier_id, office_id, effective_from, social_security_variable_symbol, source_reference)
             VALUES (?, ?, "2025-01-01", "1101234564", "synthetic:placeholder")'
        )->execute([$this->supplierId, $officeId]);

        $typo = $register('2026-01-01', '1101234560');
        self::assertSame(422, $typo->getStatusCode());
        $error = $this->json($typo)['error'];
        self::assertSame('payroll_office_variable_symbol_invalid', $error['code']);
        self::assertSame('social_security_variable_symbol', $error['field']);
        self::assertStringContainsString('kontrolní číslice', $error['message']);

        $foreignDistrict = $register('2026-01-01', '0012345674');
        self::assertSame(422, $foreignDistrict->getStatusCode());
        self::assertStringContainsString('okresní správy', $this->json($foreignDistrict)['error']['message']);

        // Nová verze se stejným VS jako dosud nic nemění, kontrola ji nesmí blokovat.
        self::assertSame(201, $register('2026-01-01', '1101234564')->getStatusCode());
        self::assertSame(201, $register('2026-02-01', '1101234563')->getStatusCode());
    }

    public function testCompositeForeignKeyRejectsOfficeFromAnotherTenant(): void
    {
        self::assertSame(
            200,
            $this->put($this->supplierId, $this->payload('MAIN', 'První účtárna'))->getStatusCode(),
        );
        self::assertSame(
            200,
            $this->put($this->otherSupplierId, $this->payload('OTHER', 'Druhá účtárna'))->getStatusCode(),
        );
        $foreignOffice = $this->db->pdo()->prepare(
            'SELECT id FROM payroll_offices WHERE supplier_id = ? AND code = ?'
        );
        $foreignOffice->execute([$this->otherSupplierId, 'OTHER']);
        $foreignOfficeId = (int) $foreignOffice->fetchColumn();

        $this->expectException(\PDOException::class);
        $this->db->pdo()->prepare(
            'UPDATE payroll_employer_settings
                SET default_office_id = ?
              WHERE supplier_id = ?'
        )->execute([$foreignOfficeId, $this->supplierId]);
    }

    public function testStaleVersionReturns409AndPreservesFirstWrite(): void
    {
        self::assertSame(
            200,
            $this->put($this->supplierId, $this->payload('MAIN', 'Původní účtárna'))->getStatusCode(),
        );

        $stale = $this->put(
            $this->supplierId,
            $this->payload('NEW', 'Přepsaná účtárna'),
        );
        self::assertSame(409, $stale->getStatusCode());
        $error = $this->json($stale)['error'];
        self::assertSame('row_version_conflict', $error['code']);
        self::assertSame(1, $error['current_row_version']);

        $current = $this->action->get(
            $this->request('GET', $this->supplierId),
            new Response(),
        );
        self::assertSame('MAIN', $this->json($current)['settings']['default_office_code']);
    }

    public function testMissingTenantIsLockedAndRejectedBeforeAggregateWrite(): void
    {
        $missingSupplierId = (int) $this->db->pdo()
            ->query('SELECT COALESCE(MAX(id), 0) + 1 FROM supplier')
            ->fetchColumn();
        $normalized = $this->payload('MAIN', 'Mzdová účtárna');
        unset($normalized['row_version']);

        try {
            $this->repository->save($missingSupplierId, $normalized, 0);
            self::fail('Neexistující tenant nesmí založit mzdové nastavení.');
        } catch (\RuntimeException $e) {
            self::assertSame('Firma pro nastavení mezd neexistuje.', $e->getMessage());
        }

        $officeCount = $this->db->pdo()->prepare(
            'SELECT COUNT(*) FROM payroll_offices WHERE supplier_id = ?'
        );
        $officeCount->execute([$missingSupplierId]);
        self::assertSame(0, (int) $officeCount->fetchColumn());

        $settingsCount = $this->db->pdo()->prepare(
            'SELECT COUNT(*) FROM payroll_employer_settings WHERE supplier_id = ?'
        );
        $settingsCount->execute([$missingSupplierId]);
        self::assertSame(0, (int) $settingsCount->fetchColumn());
    }

    public function testBearerAndDisabledPayrollAreRejected(): void
    {
        $bearer = $this->action->get(
            $this->request('GET', $this->supplierId, 'admin', 'bearer'),
            new Response(),
        );
        self::assertSame(403, $bearer->getStatusCode());
        self::assertSame('session_required', $this->json($bearer)['error']['code']);

        $accountant = $this->action->put(
            $this->request('PUT', $this->supplierId, 'accountant')
                ->withParsedBody($this->payload('MAIN', 'Mzdová účtárna')),
            new Response(),
        );
        self::assertSame(403, $accountant->getStatusCode());
        self::assertSame('forbidden', $this->json($accountant)['error']['code']);

        $this->db->pdo()->prepare(
            'UPDATE supplier SET payroll_enabled = 0 WHERE id = ?'
        )->execute([$this->supplierId]);
        $disabled = $this->action->get(
            $this->request('GET', $this->supplierId),
            new Response(),
        );
        self::assertSame(403, $disabled->getStatusCode());
        self::assertSame('payroll_disabled', $this->json($disabled)['error']['code']);
    }

    public function testInactiveOrWrongTypeAccountIsRejected(): void
    {
        $this->db->pdo()->prepare(
            'UPDATE chart_of_accounts
                SET is_active = 0
              WHERE supplier_id = ? AND account_code = ?'
        )->execute([$this->supplierId, '523']);
        $inactive = $this->put(
            $this->supplierId,
            $this->payload('MAIN', 'Mzdová účtárna'),
        );
        self::assertSame(422, $inactive->getStatusCode());
        self::assertSame('validation_failed', $this->json($inactive)['error']['code']);

        $this->db->pdo()->prepare(
            'UPDATE chart_of_accounts
                SET is_active = 1
              WHERE supplier_id = ? AND account_code = ?'
        )->execute([$this->supplierId, '523']);
        $payload = $this->payload('MAIN', 'Mzdová účtárna');
        $payload['accounts']['statutory_gross_debit'] = '331';
        $wrongType = $this->put($this->supplierId, $payload);
        self::assertSame(422, $wrongType->getStatusCode());
        self::assertSame('validation_failed', $this->json($wrongType)['error']['code']);
    }

    /** @return array<string,mixed> */
    private function payload(string $officeCode, string $officeName): array
    {
        return [
            'row_version' => 0,
            'default_office_code' => $officeCode,
            'employer_registration_number' => 'P12345678',
            'social_security_office_code' => '110',
            'default_health_insurer_code' => '111',
            'payroll_contact_name' => 'Testovací účetní',
            'payroll_contact_email' => 'mzdy@example.invalid',
            'payroll_contact_phone' => '+420 777 000 000',
            'accounts' => PayrollAccountingDefaults::codes(),
            'offices' => [[
                'code' => $officeCode,
                'name' => $officeName,
                'is_active' => true,
            ]],
        ];
    }

    /**
     * Firma, která Mzdy zapnula dřív, než měla nastavení zaměstnavatele, má VS ČSSZ
     * a kód OSSZ dál v Nastavení firmy. První uložení nastavení zaměstnavatele je
     * převezme do prázdných míst; co účetní vyplnila, zůstává.
     */
    public function testFirstSaveTakesOverIdentifiersFromCompanySettings(): void
    {
        $this->db->pdo()->prepare(
            "UPDATE supplier
                SET taxpayer_type = 'po', cssz_vsdp = '0012345678', cssz_ossz_code = '332'
              WHERE id = ?"
        )->execute([$this->supplierId]);
        $payload = $this->payload('VZOROV', 'Vzorová účtárna');
        $payload['social_security_office_code'] = null;

        $response = $this->put($this->supplierId, $payload);

        self::assertSame(200, $response->getStatusCode());
        $settings = $this->json($response)['settings'];
        self::assertSame('332', $settings['social_security_office_code']);
        self::assertSame('0012345678', $settings['offices'][0]['social_security_variable_symbol']);
        self::assertSame(2, $settings['row_version'], 'Odpověď nese verzi po převzetí, jinak by další uložení spadlo na konflikt.');
        $legacy = $this->db->pdo()->prepare('SELECT cssz_vsdp, cssz_ossz_code FROM supplier WHERE id = ?');
        $legacy->execute([$this->supplierId]);
        self::assertSame(['cssz_vsdp' => null, 'cssz_ossz_code' => null], $legacy->fetch(\PDO::FETCH_ASSOC));
    }

    /** @param array<string,mixed> $payload */
    private function put(int $supplierId, array $payload): Response
    {
        return $this->action->put(
            $this->request('PUT', $supplierId)->withParsedBody($payload),
            new Response(),
        );
    }

    private function request(
        string $method,
        int $supplierId,
        string $role = 'admin',
        string $authMethod = 'session',
    ): \Psr\Http\Message\ServerRequestInterface {
        return (new ServerRequestFactory())
            ->createServerRequest($method, '/api/payroll/settings/employer')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => $role])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, $authMethod);
    }

    /** @return array<string,mixed> */
    private function json(Response $response): array
    {
        $response->getBody()->rewind();
        $decoded = json_decode((string) $response->getBody(), true);
        self::assertIsArray($decoded);
        return $decoded;
    }
}
