<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Payroll;

use MyInvoice\Action\Payroll\PayrollEmploymentAction;
use MyInvoice\Action\Payroll\PayrollPeopleAction;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\Payroll\PayrollEmploymentLifecycleSql;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use MyInvoice\Tests\Support\JmhzFrozenSubmissionFixture;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

#[Group('integration')]
final class PayrollEmploymentLifecycleApiTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private PayrollEmploymentAction $action;
    private PayrollPeopleAction $people;
    private int $supplierId;
    private int $otherSupplierId;
    private int $employeeId;
    private int $otherEmployeeId;
    private int $officeId;
    private int $userId;

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        $container = \MyInvoice\Tests\Support\PayrollTestContainer::build();
        $this->db = $container->get(Connection::class);
        if (!$this->db->hasTable('payroll_employment_terms')) {
            $this->markTestSkipped('Migrace 1195 neproběhla.');
        }
        $this->action = $container->get(PayrollEmploymentAction::class);
        $this->people = $container->get(PayrollPeopleAction::class);

        $pdo = $this->db->pdo();
        $sourceSupplierId = (int) ($pdo->query(
            'SELECT id FROM supplier ORDER BY id LIMIT 1'
        )->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query(
            'SELECT id FROM users ORDER BY id LIMIT 1'
        )->fetchColumn() ?: 0);
        if ($sourceSupplierId === 0 || $this->userId === 0) {
            $this->markTestSkipped('Chybí výchozí firma nebo uživatel.');
        }

        $pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier($pdo, $sourceSupplierId);
        $this->otherSupplierId = $this->createIsolatedSupplier($pdo, $sourceSupplierId);
        $pdo->prepare(
            'UPDATE supplier SET payroll_enabled = 1 WHERE id IN (?, ?)'
        )->execute([$this->supplierId, $this->otherSupplierId]);

        $this->employeeId = $this->employee($this->supplierId, 'Testovací Pracovník');
        $this->otherEmployeeId = $this->employee($this->otherSupplierId, 'Cizí Pracovník');
        $office = $pdo->prepare(
            "INSERT INTO payroll_offices (supplier_id, code, name, is_active)
             VALUES (?, 'MAIN', 'Hlavní účtárna', 1)"
        );
        $office->execute([$this->supplierId]);
        $this->officeId = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->pdo()->rollBack();
            }
            $this->db->close();
        }
    }

    public function testConcurrentRelationshipsHistoryLifecycleChecklistAndTimeline(): void
    {
        $hpp = $this->create($this->employeeId, 'HPP-1', 'employment', true);
        $dpp = $this->create($this->employeeId, 'DPP-1', 'dpp', false);

        self::assertSame('planned', $hpp['status']);
        self::assertTrue($hpp['is_primary']);
        self::assertSame('planned', $dpp['status']);
        self::assertCount(4, $hpp['checklist']);
        // Nástup jde potvrdit rovnou; předregistrace zůstává volbou pro budoucí nástup.
        self::assertSame(['preregistered', 'active', 'no_show'], $hpp['allowed_transitions']);

        $hpp = $this->transition($hpp, 'preregistered', '2026-01-01');
        $hpp = $this->transition($hpp, 'active', '2026-01-02');
        self::assertSame('2026-01-02', $hpp['actual_start_date']);

        $changed = $this->terms($hpp, [
            ...$this->termsPayload(true, '2026-02-01'),
            'weekly_hours' => '30',
            'workload_basis_points' => 7500,
            'work_place' => 'Hlavní město Praha',
            'jmhz_workplace_municipality_code' => '554782',
            'jmhz_workplace_country_code' => 'CZ',
            'jmhz_apz_contribution_status' => 'yes',
            'jmhz_apz_instrument_code' => '2',
            'jmhz_functional_benefits_status' => 'no',
            'jmhz_temporary_assignment_status' => 'yes',
            'activity_code' => '2',
            'change_reason' => 'Změna úvazku',
        ]);
        self::assertSame(4, $changed['row_version']);
        self::assertSame('2026-01-02', $changed['actual_start_date']);
        self::assertCount(2, $changed['terms']);
        self::assertSame('2026-01-31', $changed['terms'][1]['effective_to']);
        self::assertArrayHasKey('weekly_hours', $changed['timeline'][0]['diff']);
        self::assertSame('554782', $changed['terms'][0]['jmhz_workplace_municipality_code']);
        self::assertSame('yes', $changed['terms'][0]['jmhz_apz_contribution_status']);
        self::assertSame('yes', $changed['terms'][0]['jmhz_temporary_assignment_status']);
        self::assertSame('2', $changed['terms'][0]['activity_code']);
        self::assertSame('1', $changed['terms'][1]['jmhz_relationship_detail_code']);
        self::assertSame(
            'unverified',
            $changed['terms'][1]['jmhz_functional_benefits_status'],
        );
        self::assertArrayHasKey(
            'jmhz_workplace_municipality_code',
            $changed['timeline'][0]['diff'],
        );
        self::assertArrayHasKey(
            'activity_code',
            $changed['timeline'][0]['diff'],
        );
        self::assertCount(7, $changed['checklist']);

        $item = $changed['checklist'][0];
        $updated = $this->checklist(
            $changed,
            (string) $item['item_key'],
            (int) $item['row_version'],
            'completed',
        );
        $updatedItem = array_values(array_filter(
            $updated['checklist'],
            static fn (array $candidate): bool => $candidate['item_key'] === $item['item_key'],
        ))[0];
        self::assertSame('completed', $updatedItem['status']);
        self::assertSame(2, $updatedItem['row_version']);

        $ended = $this->transition($updated, 'ended', '2026-12-31');
        self::assertFalse($ended['is_primary']);
        self::assertCount(13, $ended['checklist']);
        $offboardingKeys = array_column(
            array_filter(
                $ended['checklist'],
                static fn (array $item): bool => $item['phase'] === 'offboarding',
            ),
            'item_key',
        );
        // Potvrzení o zdanitelných příjmech se vydává komukoli, kdo o ně
        // požádá, takže položka vzniká vždy — bez termínu, protože deset dnů
        // podle § 38j odst. 3 ZDP běží od žádosti, kterou aplikace neeviduje.
        self::assertContains('taxable_income_confirmation', $offboardingKeys);
        // Evidenční list se u skončení 31. 12. 2026 NEZAKLÁDÁ: od roku 2026
        // ho sestavuje ČSSZ z měsíčního hlášení a zaměstnavatel ho vede jen
        // při skončení účasti před 1. 4. 2026 nebo na výzvu.
        self::assertNotContains('eldp_submission', $offboardingKeys);
        $archived = $this->transition($ended, 'archived', '2027-01-02');
        self::assertSame('archived', $archived['status']);
        self::assertNotNull($archived['archived_at']);

        /*
         * Archiv není slepá ulička: nabídne se JEDINÝ návrat, a to do stavu,
         * ze kterého se archivovalo. Datum konce přitom zůstává — vrácení
         * z archivu je oprava omylu, ne nové ukončení.
         */
        self::assertSame(['ended'], $archived['allowed_transitions']);
        $restored = $this->transition($archived, 'ended', '2027-03-01');
        self::assertSame('ended', $restored['status']);
        self::assertNull($restored['archived_at']);
        self::assertSame('2026-12-31', $restored['end_date']);
        $archivedAgain = $this->transition($restored, 'archived', '2027-03-02');
        self::assertSame('archived', $archivedAgain['status']);
        $archived = $archivedAgain;
        $archivedTerms = $this->action->addTerms(
            $this->request(
                'PUT',
                "/api/payroll/employments/{$archived['id']}/terms",
                ['row_version' => $archived['row_version'], ...$this->termsPayload(false, '2027-02-01')],
            ),
            new Response(),
            ['id' => (string) $archived['id']],
        );
        self::assertSame(409, $archivedTerms->getStatusCode());

        $detail = $this->people->detail(
            $this->request('GET', "/api/payroll/people/{$this->employeeId}"),
            new Response(),
            ['id' => (string) $this->employeeId],
        );
        self::assertSame(200, $detail->getStatusCode());
        self::assertCount(2, $this->json($detail)['person']['employments']);
    }

    public function testNoShowAndOptimisticLockRejectInvalidMutation(): void
    {
        $employment = $this->create($this->employeeId, 'ZMR-1', 'small_scale_employment', true);

        /*
         * Nástup jde z plánovaného potvrdit rovnou a rovnou zapíše skutečné
         * datum nástupu — bez něj vztah vypadne z výplatní listiny.
         */
        $started = $this->transition($employment, 'active', '2026-01-01');
        self::assertSame('active', $started['status']);
        self::assertSame('2026-01-01', $started['actual_start_date']);

        // Zpátky do plánovaného ale nic nevede.
        $reverse = $this->action->transition(
            $this->request(
                'POST',
                "/api/payroll/employments/{$started['id']}/transitions/preregistered",
                ['row_version' => $started['row_version'], 'effective_on' => '2026-01-02'],
            ),
            new Response(),
            ['id' => (string) $started['id'], 'target' => 'preregistered'],
        );
        self::assertSame(409, $reverse->getStatusCode());
        self::assertSame('invalid_transition', $this->json($reverse)['error']['code']);

        $employment = $this->create($this->employeeId, 'ZMR-2', 'small_scale_employment', false);
        $noShow = $this->transition($employment, 'no_show', '2026-01-01');
        self::assertSame('no_show', $noShow['status']);

        $stale = $this->action->transition(
            $this->request(
                'POST',
                "/api/payroll/employments/{$employment['id']}/transitions/archived",
                ['row_version' => 1, 'effective_on' => '2026-01-02'],
            ),
            new Response(),
            ['id' => (string) $employment['id'], 'target' => 'archived'],
        );
        self::assertSame(409, $stale->getStatusCode());
        self::assertSame('row_version_conflict', $this->json($stale)['error']['code']);
    }

    /**
     * Kód se generuje sám a jde přejmenovat.
     *
     * Býval povinný a uživatel ho vymýšlel jako první pole formuláře, přestože
     * ho nepotřebuje žádný zákonný výstup. Po založení byl navíc neměnný — a to
     * u párovacího klíče CSV importu docházky znamenalo založit vztah znovu.
     */
    public function testEmploymentCodeIsGeneratedAndRenamable(): void
    {
        $first = $this->create($this->employeeId, '', 'employment', true);
        $second = $this->create($this->employeeId, '', 'dpp', false);

        self::assertSame('1', $first['code'], 'První vztah osoby dostane pořadové číslo 1.');
        self::assertSame('2', $second['code'], 'Druhý vztah pokračuje v řadě.');

        // Obsazené číslo se přeskočí — u převzatých osob existují vlastní kódy.
        $manual = $this->create($this->employeeId, '3', 'dpc', false);
        self::assertSame('3', $manual['code']);
        self::assertSame('4', $this->create($this->employeeId, '', 'dpc', false)['code']);

        $renamed = $this->action->rename(
            $this->request(
                'PATCH',
                "/api/payroll/employments/{$first['id']}/code",
                ['row_version' => $first['row_version'], 'code' => 'DOCHAZKA-7'],
            ),
            new Response(),
            ['id' => (string) $first['id']],
        );
        self::assertSame(200, $renamed->getStatusCode(), (string) $renamed->getBody());
        self::assertSame('DOCHAZKA-7', $this->json($renamed)['employment']['code']);

        $invalid = $this->action->rename(
            $this->request(
                'PATCH',
                "/api/payroll/employments/{$second['id']}/code",
                ['row_version' => $second['row_version'], 'code' => 'má mezeru'],
            ),
            new Response(),
            ['id' => (string) $second['id']],
        );
        self::assertSame(422, $invalid->getStatusCode());
    }

    public function testRelationTypeCorrectionTurnsEmploymentIntoAgreement(): void
    {
        $employment = $this->create($this->employeeId, 'REG-1', 'small_scale_employment', true);
        self::assertSame('1', $employment['terms'][0]['activity_code']);

        $response = $this->changeRelationType($employment, 'dpp', 'Převzato z registrace omylem jako ZMR.');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $changed = $this->json($response)['employment'];
        self::assertSame('dpp', $changed['relation_type']);
        self::assertSame('T', $changed['terms'][0]['activity_code'], 'Druh činnosti ZMR k dohodě nepatří, nahradí ho kód první DPP.');
        self::assertSame($employment['row_version'] + 1, $changed['row_version']);

        $event = $this->db->pdo()->query(
            "SELECT note, diff_json FROM payroll_employment_events WHERE event_type = 'relation_type_changed'"
            . ' AND employment_id = ' . (int) $employment['id'],
        )->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($event, 'Oprava druhu má vlastní událost na časové ose.');
        self::assertSame('Převzato z registrace omylem jako ZMR.', $event['note']);
        $diff = json_decode((string) $event['diff_json'], true);
        self::assertSame(['from' => 'small_scale_employment', 'to' => 'dpp'], $diff['relation_type']);
        self::assertSame(['from' => '1', 'to' => 'T'], $diff['activity_code']);
        self::assertSame('dpp', $this->db->pdo()->query(
            'SELECT employment_type FROM payroll_employees WHERE id = ' . $this->employeeId,
        )->fetchColumn(), 'Osoba s jediným vztahem dostane i souhrnný druh dohody.');

        $same = $this->changeRelationType($changed, 'dpp');
        self::assertSame(422, $same->getStatusCode());
        $stale = $this->changeRelationType($employment, 'employment');
        self::assertSame(409, $stale->getStatusCode(), 'Zastaralá verze vztahu se odmítne.');
        $unsupported = $this->changeRelationType($changed, 'statutory_body');
        self::assertSame(422, $unsupported->getStatusCode());
    }

    public function testRelationTypeCorrectionIsRefusedAfterApprovedAttendance(): void
    {
        $employment = $this->create($this->employeeId, 'REG-2', 'employment', true);
        $this->db->pdo()->prepare(
            "INSERT INTO payroll_time_months (supplier_id, employment_id, period_start, status, approved_at)
             VALUES (?, ?, '2026-02-01', 'approved', NOW())"
        )->execute([$this->supplierId, $employment['id']]);

        $response = $this->changeRelationType($employment, 'dpp');
        self::assertSame(409, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('payroll_relation_type_has_approved_time', $this->json($response)['error']['code']);
        self::assertSame('employment', $this->db->pdo()->query(
            'SELECT relation_type FROM payroll_employments WHERE id = ' . (int) $employment['id'],
        )->fetchColumn());
    }

    public function testRelationTypeCorrectionCannotReachAnotherTenant(): void
    {
        $foreign = $this->db->pdo()->prepare(
            "INSERT INTO payroll_employments (supplier_id, employee_id, code, relation_type, status, is_primary, row_version)
             VALUES (?, ?, 'CIZI', 'employment', 'planned', 0, 1)"
        );
        $foreign->execute([$this->otherSupplierId, $this->otherEmployeeId]);
        $foreignId = (int) $this->db->pdo()->lastInsertId();

        $response = $this->changeRelationType(['id' => $foreignId, 'row_version' => 1], 'dpp');
        self::assertSame(404, $response->getStatusCode(), (string) $response->getBody());
    }

    /** @param array<string,mixed> $employment */
    private function changeRelationType(array $employment, string $relationType, ?string $note = null): Response
    {
        return $this->action->changeRelationType(
            $this->request(
                'PATCH',
                "/api/payroll/employments/{$employment['id']}/relation-type",
                ['row_version' => $employment['row_version'], 'relation_type' => $relationType, 'note' => $note],
            ),
            new Response(),
            ['id' => (string) $employment['id']],
        );
    }

    public function testMealEntitlementBasisIsExplicitAndEditable(): void
    {
        $employment = $this->create($this->employeeId, 'STRAVNE-1', 'employment', true);
        self::assertSame('shift', $employment['meal_entitlement_basis']);

        $response = $this->action->setMealEntitlementBasis(
            $this->request(
                'PATCH',
                "/api/payroll/employments/{$employment['id']}/meal-entitlement-basis",
                [
                    'row_version' => $employment['row_version'],
                    'meal_entitlement_basis' => 'calendar_day',
                ],
            ),
            new Response(),
            ['id' => (string) $employment['id']],
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(
            'calendar_day',
            $this->json($response)['employment']['meal_entitlement_basis'],
        );

        $missing = $this->action->setMealEntitlementBasis(
            $this->request(
                'PATCH',
                "/api/payroll/employments/{$employment['id']}/meal-entitlement-basis",
                ['row_version' => $employment['row_version'] + 1],
            ),
            new Response(),
            ['id' => (string) $employment['id']],
        );
        self::assertSame(422, $missing->getStatusCode(), (string) $missing->getBody());
        $basis = $this->db->pdo()->prepare(
            'SELECT terms.meal_entitlement_basis, employment.meal_entitlement_basis
               FROM payroll_employments employment
               JOIN payroll_employment_terms terms ON terms.supplier_id = employment.supplier_id AND terms.employment_id = employment.id
              WHERE employment.supplier_id = ? AND employment.id = ?
              ORDER BY terms.effective_from DESC LIMIT 1',
        );
        $basis->execute([$this->supplierId, $employment['id']]);
        self::assertSame(['calendar_day', 'shift'], $basis->fetch(\PDO::FETCH_NUM));

        $invalid = $this->action->setMealEntitlementBasis(
            $this->request(
                'PATCH',
                "/api/payroll/employments/{$employment['id']}/meal-entitlement-basis",
                [
                    'row_version' => $employment['row_version'] + 1,
                    'meal_entitlement_basis' => 'inferred',
                ],
            ),
            new Response(),
            ['id' => (string) $employment['id']],
        );
        self::assertSame(422, $invalid->getStatusCode());
    }

    public function testMealEntitlementBasisPatchCannotReachAnotherTenant(): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_employments
                (supplier_id, employee_id, code, relation_type, status,
                 start_date, actual_start_date, monthly_gross_minor, is_legacy_projection)
             VALUES (?, ?, "CIZI-STRAVNE", "employment", "active",
                     "2026-01-01", "2026-01-01", 4000000, 0)'
        )->execute([$this->otherSupplierId, $this->otherEmployeeId]);
        $foreignEmploymentId = (int) $this->db->pdo()->lastInsertId();

        $response = $this->action->setMealEntitlementBasis(
            $this->request(
                'PATCH',
                "/api/payroll/employments/{$foreignEmploymentId}/meal-entitlement-basis",
                ['row_version' => 1, 'meal_entitlement_basis' => 'calendar_day'],
            ),
            new Response(),
            ['id' => (string) $foreignEmploymentId],
        );

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(
            'shift',
            $this->db->pdo()->query(
                'SELECT meal_entitlement_basis FROM payroll_employments'
                . ' WHERE id = ' . $foreignEmploymentId,
            )->fetchColumn(),
        );
    }

    public function testPrimaryUniquenessTenantBoundarySessionAndPermissionFailClosed(): void
    {
        $this->create($this->employeeId, 'HPP-PRIMARY', 'employment', true);
        $duplicatePrimary = $this->createResponse(
            $this->employeeId,
            'DPC-PRIMARY',
            'dpc',
            true,
        );
        self::assertSame(409, $duplicatePrimary->getStatusCode());

        $foreign = $this->createResponse(
            $this->otherEmployeeId,
            'FOREIGN',
            'dpp',
            false,
        );
        self::assertSame(404, $foreign->getStatusCode());

        $bearer = $this->createResponse(
            $this->employeeId,
            'BEARER',
            'dpp',
            false,
            'accountant',
            'bearer',
        );
        self::assertSame(403, $bearer->getStatusCode());
        self::assertSame('session_required', $this->json($bearer)['error']['code']);

        $client = $this->createResponse(
            $this->employeeId,
            'CLIENT',
            'dpp',
            false,
            'client',
        );
        self::assertSame(403, $client->getStatusCode());
        self::assertSame('forbidden', $this->json($client)['error']['code']);
    }

    public function testBearerCanVersionSalaryButCannotChangeOtherEmploymentTerms(): void
    {
        $employment = $this->create($this->employeeId, 'BEARER-SALARY', 'employment', true);
        $newTerms = $this->action->addTerms(
            $this->request(
                'PUT',
                "/api/payroll/employments/{$employment['id']}/terms",
                [
                    'row_version' => $employment['row_version'],
                    'effective_from' => '2026-02-01',
                    'monthly_gross_minor' => 4_500_000,
                    'change_reason' => 'Navýšení sjednané mzdy',
                ],
                authMethod: 'bearer',
            ),
            new Response(),
            ['id' => (string) $employment['id']],
        );
        self::assertSame(200, $newTerms->getStatusCode(), (string) $newTerms->getBody());
        $employment = $this->json($newTerms)['employment'];
        self::assertSame(4_500_000, $employment['terms'][0]['monthly_gross_minor']);
        self::assertSame(4_000_000, $employment['terms'][1]['monthly_gross_minor']);
        self::assertSame(
            4_000_000,
            $this->effectiveSalary((int) $employment['id'], '2026-01-31'),
            'Budoucí navýšení nesmí přepsat mzdu staršího období.',
        );
        self::assertSame(
            4_500_000,
            $this->effectiveSalary((int) $employment['id'], '2026-02-28'),
        );

        $newTermsAttack = $this->action->addTerms(
            $this->request(
                'PUT',
                "/api/payroll/employments/{$employment['id']}/terms",
                [
                    'row_version' => $employment['row_version'],
                    'effective_from' => '2026-03-01',
                    'monthly_gross_minor' => 4_600_000,
                    'weekly_hours' => '30',
                    'change_reason' => 'Pokus změnit úvazek přes token',
                ],
                authMethod: 'bearer',
            ),
            new Response(),
            ['id' => (string) $employment['id']],
        );
        self::assertSame(422, $newTermsAttack->getStatusCode());

        foreach (['remuneration_type' => 'hourly', 'hourly_rate_minor' => 20000, 'remuneration_basis_kind' => 'wage_statement', 'remuneration_basis' => 'Syntetický výměr'] as $field => $value) {
            $response = $this->action->addTerms(
                $this->request('PUT', "/api/payroll/employments/{$employment['id']}/terms", [
                    'row_version' => $employment['row_version'],
                    'effective_from' => '2026-03-01',
                    'monthly_gross_minor' => 4_600_000,
                    'change_reason' => 'Neoprávněný zápis',
                    $field => $value,
                ], authMethod: 'bearer'),
                new Response(),
                ['id' => (string) $employment['id']],
            );
            self::assertSame(422, $response->getStatusCode(), $field);
        }

        $correctionAttack = $this->action->correctTerms(
            $this->request(
                'PATCH',
                "/api/payroll/employments/{$employment['id']}/terms/current",
                [
                    'row_version' => $employment['row_version'],
                    'tax_regime' => 'withholding',
                    'monthly_gross_minor' => 4_500_000,
                    'change_reason' => 'Pokus změnit daňový režim přes token',
                ],
                authMethod: 'bearer',
            ),
            new Response(),
            ['id' => (string) $employment['id']],
        );
        self::assertSame(422, $correctionAttack->getStatusCode());

        $corrected = $this->action->correctTerms(
            $this->request(
                'PATCH',
                "/api/payroll/employments/{$employment['id']}/terms/current",
                [
                    'row_version' => $employment['row_version'],
                    'monthly_gross_minor' => 4_600_000,
                    'change_reason' => 'Oprava sjednané mzdy',
                ],
                authMethod: 'bearer',
            ),
            new Response(),
            ['id' => (string) $employment['id']],
        );
        self::assertSame(200, $corrected->getStatusCode(), (string) $corrected->getBody());
        self::assertSame(4_600_000, $this->json($corrected)['employment']['monthly_gross_minor']);
        self::assertSame(4_000_000, $this->effectiveSalary((int) $employment['id'], '2026-01-31'));
        self::assertSame(4_600_000, $this->effectiveSalary((int) $employment['id'], '2026-02-28'));
    }

    public function testJmhzEvidenceOptionsComeFromPinnedPackageAndRequireSession(): void
    {
        $response = $this->action->jmhzEvidenceOptions(
            $this->request('GET', '/api/payroll/jmhz/employment-evidence-options'),
            new Response(),
        );
        self::assertSame(200, $response->getStatusCode());
        $options = $this->json($response)['options'];
        self::assertSame(64, strlen((string) $options['manifest_sha256']));
        self::assertCount(44, $options['activity_codes']);
        $activityOptions = array_column($options['activity_codes'], null, 'code');
        self::assertSame('select', $activityOptions['1']['relationship_detail_mode']);
        self::assertSame('forbidden', $activityOptions['A']['relationship_detail_mode']);
        self::assertSame('fixed_none', $activityOptions['S']['relationship_detail_mode']);
        self::assertSame(
            ['1', '2', '3'],
            array_column($options['relationship_detail_codes'], 'code'),
        );
        self::assertSame(['1', '2', '3', '4'], array_column($options['apz_instruments'], 'code'));
        self::assertSame(250, count($options['countries']));
        self::assertSame('2026-12-31', $options['external_codebooks']['verified_through']);

        // REGZEC A1 čerpá ze stejného balíku — malé uzavřené číselníky GFŘ/
        // ČSSZ/ÚP ČR/ČSÚ, vložené přímo v datovém slovníku JMHZ.
        self::assertSame(
            ['D', 'R', 'S', 'J'],
            array_column($options['tax_identifier_types'], 'code'),
        );
        self::assertCount(16, $options['education_levels']);
        self::assertSame(
            ['1', '2', '3', '4'],
            array_column($options['work_mode_codes'], 'code'),
        );
        self::assertSame(
            ['1', '2', '3', '4'],
            array_column($options['workplace_progress_codes'], 'code'),
        );
        self::assertSame(
            ['1', '2', '8', 'A', 'B', 'C'],
            array_column($options['pension_type_codes'], 'code'),
        );
        self::assertSame(
            ['I', 'P', 'O'],
            array_column($options['proof_identity_type_codes'], 'code'),
        );
        self::assertCount(5, $options['health_restriction_type_codes']);
        self::assertCount(21, $options['foreign_worker_free_access_reason_codes']);
        self::assertSame(
            ['1', '2', '3', '4'],
            array_column($options['foreign_worker_permit_type_codes'], 'code'),
        );
        self::assertCount(14, $options['labour_office_codes']);

        $municipalities = $this->action->jmhzMunicipalities(
            $this->request(
                'GET',
                '/api/payroll/jmhz/municipalities?q=Nymburk&limit=20',
            ),
            new Response(),
        );
        self::assertSame(200, $municipalities->getStatusCode());
        self::assertSame(
            [['code' => '537004', 'label' => 'Nymburk']],
            $this->json($municipalities)['items'],
        );

        $bearer = $this->action->jmhzEvidenceOptions(
            $this->request(
                'GET',
                '/api/payroll/jmhz/employment-evidence-options',
                null,
                'accountant',
                'bearer',
            ),
            new Response(),
        );
        self::assertSame(403, $bearer->getStatusCode());
        self::assertSame('session_required', $this->json($bearer)['error']['code']);
    }

    public function testRemunerationOptionsUseRulesetAndRequirePayrollRead(): void
    {
        $reader = new EffectiveRole(42, 'Čtení mezd', 'staff', true, ['payroll' => AccessLevel::READ->value]);
        $request = $this->request('GET', '/api/payroll/employments/remuneration-options')
            ->withAttribute('auth.effective_role', $reader);
        $valid = $this->action->remunerationOptions($request->withQueryParams(['effective_from' => '2026-03-01']), new Response());
        self::assertSame(200, $valid->getStatusCode(), (string) $valid->getBody());
        self::assertSame(13440, $this->json($valid)['minimum_hourly_40h_minor']);
        self::assertNotEmpty($this->json($valid)['ruleset_id']);
        $missing = $this->action->remunerationOptions($request->withQueryParams(['effective_from' => '1900-01-01']), new Response());
        self::assertSame(200, $missing->getStatusCode());
        self::assertNull($this->json($missing)['minimum_hourly_40h_minor']);
        self::assertNull($this->json($missing)['ruleset_id']);
        $invalid = $this->action->remunerationOptions($request->withQueryParams(['effective_from' => '2026-02-30']), new Response());
        self::assertSame(422, $invalid->getStatusCode());
        $denied = $this->action->remunerationOptions($request->withAttribute('auth.effective_role', EffectiveRole::denied())->withQueryParams(['effective_from' => '2026-03-01']), new Response());
        self::assertSame(403, $denied->getStatusCode());
        $bearer = $this->action->remunerationOptions($request->withAttribute(AuthMiddleware::ATTR_METHOD, 'bearer')->withQueryParams(['effective_from' => '2026-03-01']), new Response());
        self::assertSame(403, $bearer->getStatusCode());
    }

    private function effectiveSalary(int $employmentId, string $effectiveOn): ?int
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT ' . PayrollEmploymentLifecycleSql::effectiveMonthlyGrossAtPlaceholder() . '
                    AS monthly_gross_minor
               FROM payroll_employments employment
              WHERE employment.supplier_id = ? AND employment.id = ?'
        );
        $stmt->execute([$effectiveOn, $effectiveOn, $this->supplierId, $employmentId]);
        $value = $stmt->fetchColumn();

        return $value === null || $value === false ? null : (int) $value;
    }

    /** @return array<string,mixed> */
    private function create(
        int $employeeId,
        string $code,
        string $relationType,
        bool $primary,
    ): array {
        $response = $this->createResponse($employeeId, $code, $relationType, $primary);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        return $this->json($response)['employment'];
    }

    private function createResponse(
        int $employeeId,
        string $code,
        string $relationType,
        bool $primary,
        string $role = 'accountant',
        string $authMethod = 'session',
    ): Response {
        return $this->action->create(
            $this->request(
                'POST',
                "/api/payroll/people/{$employeeId}/employments",
                [
                    'code' => $code,
                    'relation_type' => $relationType,
                    'monthly_gross_minor' => 4000000,
                    'terms' => $this->termsPayload(
                        $primary,
                        '2026-01-01',
                        $relationType,
                    ),
                ],
                $role,
                $authMethod,
            ),
            new Response(),
            ['id' => (string) $employeeId],
        );
    }

    /** @param array<string,mixed> $employment
     *  @return array<string,mixed>
     */
    private function transition(array $employment, string $target, string $effectiveOn): array
    {
        $response = $this->action->transition(
            $this->request(
                'POST',
                "/api/payroll/employments/{$employment['id']}/transitions/{$target}",
                [
                    'row_version' => $employment['row_version'],
                    'effective_on' => $effectiveOn,
                ],
            ),
            new Response(),
            ['id' => (string) $employment['id'], 'target' => $target],
        );
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        return $this->json($response)['employment'];
    }

    /**
     * Skutečný nástup dohody šel dřív jen zapsat aktivací a opravit nešel:
     * karta ho ukazovala jen ke čtení a oprava podmínek ho přepsala uloženou
     * hodnotou. Oprava smí jakýkoli den od vzniku dohody a nese ho vztah,
     * první verze podmínek i událost aktivace (z ní se čte stav v čase).
     */
    public function testActualStartCorrectionMovesStartAnywhereFromAgreementOrigin(): void
    {
        $dpp = $this->create($this->employeeId, 'DPP-START', 'dpp', false);
        $dpp = $this->transition($dpp, 'active', '2026-03-10');
        self::assertSame('2026-03-10', $dpp['actual_start_date']);

        $response = $this->correctActualStartResponse($dpp, '2026-01-05');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $corrected = $this->json($response)['employment'];
        self::assertSame('2026-01-05', $corrected['actual_start_date']);
        self::assertSame('2026-01-01', $corrected['start_date']);
        self::assertSame('2026-01-05', $corrected['terms'][count($corrected['terms']) - 1]['actual_start_on']);
        self::assertSame('active', $this->effectiveStatusAt((int) $dpp['id'], '2026-01-06'));
        self::assertSame('planned', $this->effectiveStatusAt((int) $dpp['id'], '2026-01-04'));
        self::assertSame(
            ['from' => '2026-03-10', 'to' => '2026-01-05'],
            $corrected['timeline'][0]['diff']['actual_start_on'] ?? null,
        );

        $later = $this->json($this->correctActualStartResponse($corrected, '2026-02-02'))['employment'];
        self::assertSame('2026-02-02', $later['actual_start_date']);
        self::assertSame('planned', $this->effectiveStatusAt((int) $dpp['id'], '2026-01-06'));
    }

    /** Překlep v roce (2010 místo 2020) se zachytí, ne uloží. */
    public function testActualStartBeforeAgreementOriginIsRejectedEverywhere(): void
    {
        $dpp = $this->create($this->employeeId, 'DPP-TYPO', 'dpp', false);

        $early = $this->action->transition(
            $this->request('POST', "/api/payroll/employments/{$dpp['id']}/transitions/active", [
                'row_version' => $dpp['row_version'],
                'effective_on' => '2016-01-05',
            ]),
            new Response(),
            ['id' => (string) $dpp['id'], 'target' => 'active'],
        );
        self::assertSame(409, $early->getStatusCode(), (string) $early->getBody());
        self::assertStringContainsString('dni vzniku', $this->json($early)['error']['message']);

        $dpp = $this->transition($dpp, 'active', '2026-01-05');
        $typo = $this->correctActualStartResponse($dpp, '2016-01-05');
        self::assertSame(422, $typo->getStatusCode(), (string) $typo->getBody());
        self::assertStringContainsString('1. 1. 2026', $this->json($typo)['error']['message']);
        self::assertSame('2026-01-05', $this->storedActualStart((int) $dpp['id']));

        $origin = $this->action->correctTerms(
            $this->request('PATCH', "/api/payroll/employments/{$dpp['id']}/terms/current", [
                'row_version' => $dpp['row_version'],
                ...$this->termsPayload(false, '2026-01-01', 'dpp'),
                'planned_start_on' => '2026-02-01',
            ]),
            new Response(),
            ['id' => (string) $dpp['id']],
        );
        self::assertSame(422, $origin->getStatusCode(), (string) $origin->getBody());
        self::assertStringContainsString('Opravit skutečný nástup', $this->json($origin)['error']['message']);
    }

    public function testActualStartCorrectionRefusesMonthCoveredByApprovedPayroll(): void
    {
        $dpp = $this->create($this->employeeId, 'DPP-RUN', 'dpp', false);
        $dpp = $this->transition($dpp, 'active', '2026-01-05');
        $this->approvedRunFor((int) $dpp['id'], '2026-02-01');

        $settled = $this->correctActualStartResponse($dpp, '2026-03-02');
        self::assertSame(409, $settled->getStatusCode(), (string) $settled->getBody());
        $error = $this->json($settled)['error'];
        self::assertSame('payroll_actual_start_settled', $error['code']);
        self::assertStringContainsString('2/2026', $error['message']);
        self::assertSame('2026-01-05', $this->storedActualStart((int) $dpp['id']));

        // Měsíc, který žádná schválená mzda nepokrývá, opravit jde.
        $open = $this->correctActualStartResponse($dpp, '2026-01-20');
        self::assertSame(200, $open->getStatusCode(), (string) $open->getBody());
    }

    /** @param array<string,mixed> $employment */
    private function correctActualStartResponse(array $employment, string $actualStart): Response
    {
        return $this->action->correctActualStart(
            $this->request('POST', "/api/payroll/employments/{$employment['id']}/actual-start", [
                'row_version' => $employment['row_version'],
                'actual_start_on' => $actualStart,
                'note' => 'Oprava překlepu',
            ]),
            new Response(),
            ['id' => (string) $employment['id']],
        );
    }

    private function storedActualStart(int $employmentId): ?string
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT actual_start_date FROM payroll_employments WHERE supplier_id = ? AND id = ?'
        );
        $stmt->execute([$this->supplierId, $employmentId]);
        $value = $stmt->fetchColumn();

        return is_string($value) ? $value : null;
    }

    private function approvedRunFor(int $employmentId, string $periodStart): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            "INSERT INTO payroll_runs (supplier_id, period_start, payment_date, status)
             VALUES (?, ?, ?, 'approved')"
        )->execute([$this->supplierId, $periodStart, substr($periodStart, 0, 8) . '15']);
        $runId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO payroll_run_revisions
                (supplier_id, run_id, revision_no, status, schema_version,
                 ruleset_manifest_hash, input_snapshot_hash, input_snapshot_json, idempotency_key_hash)
             VALUES (?, ?, 1, 'approved', 'test', ?, ?, '{}', ?)"
        )->execute([$this->supplierId, $runId, str_repeat('a', 64), str_repeat('b', 64), random_bytes(32)]);
        $revisionId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO payroll_run_employments
                (supplier_id, revision_id, period_start, employee_id, employment_id, input_hash, input_json)
             VALUES (?, ?, ?, ?, ?, ?, '{}')"
        )->execute([$this->supplierId, $revisionId, $periodStart, $this->employeeId, $employmentId, str_repeat('c', 64)]);
    }

    /**
     * Zpětná kompatibilita CZ-ISCO na úrovni API: uložený kód mimo klasifikaci
     * nesmí zablokovat uložení, dokud na něj uživatel nesáhne — ale nová
     * hodnota mimo číselník projít nesmí. Kód, který validátor toleruje, mu
     * dodává zápisová cesta z databáze, ne požadavek klienta.
     */
    public function testCzIscoBlocksNewCodesOutsideClassificationButKeepsStoredLegacyValue(): void
    {
        $employment = $this->create($this->employeeId, 'ISCO-1', 'employment', true);

        // Simulace dat z doby, kdy pole bylo volný text s kontrolou délky.
        $this->db->pdo()->prepare(
            'UPDATE payroll_employment_terms SET cz_isco_code = ?
              WHERE supplier_id = ? AND employment_id = ?'
        )->execute(['99999', $this->supplierId, (int) $employment['id']]);

        $kept = $this->terms($employment, [
            ...$this->termsPayload(true, '2026-03-01'),
            'cz_isco_code' => '99999',
            'weekly_hours' => '30',
            'workload_basis_points' => 7500,
            'change_reason' => 'Změna úvazku, CZ-ISCO beze změny',
        ]);
        self::assertSame('99999', $kept['terms'][0]['cz_isco_code']);

        $rejected = $this->action->addTerms(
            $this->request(
                'PUT',
                "/api/payroll/employments/{$employment['id']}/terms",
                [
                    'row_version' => $kept['row_version'],
                    ...$this->termsPayload(true, '2026-04-01'),
                    'cz_isco_code' => '43110',
                ],
            ),
            new Response(),
            ['id' => (string) $employment['id']],
        );
        self::assertSame(422, $rejected->getStatusCode());
        $message = $this->json($rejected)['error']['message'];
        self::assertStringContainsString('43110', $message, 'Hláška musí kód jmenovat.');
        self::assertStringContainsString('našeptávače', $message, 'Hláška musí poradit.');

        $accepted = $this->terms($kept, [
            ...$this->termsPayload(true, '2026-05-01'),
            'cz_isco_code' => '24111',
            'change_reason' => 'Kód z číselníku',
        ]);
        self::assertSame('24111', $accepted['terms'][0]['cz_isco_code']);
    }

    /**
     * Vyřazený kód CZ-ISCO ČSSZ v registraci nepřijme: nově zadat ho nejde,
     * uložený historický kód uložení podmínek nezablokuje (jen varuje).
     */
    public function testCzIscoRejectsNewlyEnteredRetiredCodeButKeepsStoredOne(): void
    {
        $employment = $this->create($this->employeeId, 'ISCO-2', 'employment', true);
        $rejected = $this->action->addTerms(
            $this->request(
                'PUT',
                "/api/payroll/employments/{$employment['id']}/terms",
                [
                    'row_version' => $employment['row_version'],
                    ...$this->termsPayload(true, '2026-03-01'),
                    'cz_isco_code' => '32114',
                ],
            ),
            new Response(),
            ['id' => (string) $employment['id']],
        );
        self::assertSame(422, $rejected->getStatusCode(), (string) $rejected->getBody());
        self::assertStringContainsString('vyřazený', $this->json($rejected)['error']['message']);

        $this->db->pdo()->prepare(
            'UPDATE payroll_employment_terms SET cz_isco_code = ?
              WHERE supplier_id = ? AND employment_id = ?'
        )->execute(['32114', $this->supplierId, (int) $employment['id']]);
        $kept = $this->terms($employment, [
            ...$this->termsPayload(true, '2026-04-01'),
            'cz_isco_code' => '32114',
            'change_reason' => 'Změna bez CZ-ISCO',
        ]);
        self::assertSame('32114', $kept['terms'][0]['cz_isco_code']);
    }

    /**
     * Zpětně potvrzený nástup nesmí zůstat schovaný pod událostí založení.
     *
     * Vztah převzatý z jiného zpracování se do systému zapisuje až po nástupu:
     * založení nese dnešní datum, nástup se potvrzuje zpětně. Efektivní stav
     * se přitom čte jako poslední událost podle `effective_on`, takže vztah
     * dál vycházel jako `planned` — v seznamu lidí svítil aktivní (ten čte
     * sloupec `status`), ale z rychlých vstupů, docházky i z karet zaměstnanců
     * na přehledu mezd vypadl.
     */
    public function testBackdatedStartMovesCreatedEventSoEmploymentReadsActive(): void
    {
        $response = $this->action->create(
            $this->request(
                'POST',
                "/api/payroll/people/{$this->employeeId}/employments",
                [
                    'code' => 'PREVZATY-1',
                    'relation_type' => 'statutory_body',
                    'monthly_gross_minor' => 4500000,
                    'terms' => [
                        ...$this->termsPayload(true, '2026-08-16', 'statutory_body'),
                        'planned_start_on' => '2025-04-01',
                        'fixed_term_end_on' => null,
                    ],
                ],
            ),
            new Response(),
            ['id' => (string) $this->employeeId],
        );
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $employment = $this->json($response)['employment'];
        $employmentId = (int) $employment['id'];
        self::assertSame('2026-08-16', $this->createdEventDate($employmentId));

        $active = $this->transition($employment, 'active', '2025-04-01');
        self::assertSame('active', $active['status']);
        self::assertSame('2025-04-01', $active['actual_start_date']);
        self::assertSame(
            '2025-04-01',
            $this->createdEventDate($employmentId),
            'Založení musí ustoupit před zpětně datovaný nástup.',
        );
        self::assertSame('active', $this->effectiveStatusAt($employmentId, '2026-08-31'));
        // Před nástupem vztah žádný stav nemá — oprava časové osy nesmí
        // z minulosti udělat aktivní vztah dřív, než podle evidence začal.
        self::assertNull($this->effectiveStatusAt($employmentId, '2025-03-31'));
    }

    /**
     * Předkontace na kartě musí být ta, na kterou se mzda opravdu zaúčtuje.
     *
     * Firmy si účty přenastavují (typicky celou mzdu na jednu analytiku), jenže
     * karta ukazovala obecné defaulty z číselníku — u statutárního orgánu tvrdila
     * „523/366", zatímco běh účtoval podle nastavení zaměstnavatele. Rozdíl se
     * dal zjistit až v deníku po zaúčtování.
     */
    public function testEmploymentCardShowsAccountsTheEmployerActuallyPostsTo(): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_employer_settings
                (supplier_id, default_office_id, statutory_gross_debit_account,
                 statutory_gross_credit_account, employer_insurance_debit_account)
             VALUES (?, ?, "521.100", "331.100", "524.100")'
        )->execute([$this->supplierId, $this->officeId]);

        $employment = $this->create($this->employeeId, 'UCTY-1', 'statutory_body', true);

        self::assertSame(
            ['gross_debit' => '521.100', 'gross_credit' => '331.100'],
            [
                'gross_debit' => $employment['accounting']['gross_debit'],
                'gross_credit' => $employment['accounting']['gross_credit'],
            ],
            'Karta nesmí ukazovat 523/366, když firma účtuje jinam.',
        );
        self::assertSame('524.100', $employment['accounting']['employer_insurance_debit']);
        self::assertArrayNotHasKey('insurance', $employment['accounting']);
    }

    public function testEmploymentCardShowsDeductionsAndEmployerContributionsByInsuranceKind(): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_employer_settings
                (supplier_id, default_office_id, statutory_gross_credit_account, statutory_nonpartner_gross_credit_account,
                 social_insurance_credit_account, health_insurance_credit_account, employee_social_insurance_credit_account,
                 partner_social_insurance_credit_account, employer_health_insurance_debit_account, employer_health_insurance_credit_account)
             VALUES (?, ?, "366.010", "331.020", "336.100", "336.200", "336.110", "336.120", "524.200", "336.230")'
        )->execute([$this->supplierId, $this->officeId]);

        $employment = $this->create($this->employeeId, 'JEDNATEL', 'statutory_body', true);
        $nonpartner = $employment['accounting'];
        self::assertSame('331.020', $nonpartner['gross_credit']);
        self::assertSame([
            'employee_social' => ['debit' => '331.020', 'credit' => '336.110'],
            'employee_health' => ['debit' => '331.020', 'credit' => '336.200'],
            'employer_social' => ['debit' => '524', 'credit' => '336.100'],
            'employer_health' => ['debit' => '524.200', 'credit' => '336.230'],
        ], $nonpartner['insurance']);

        $changed = $this->action->setStatutoryPartner(
            $this->request('PATCH', "/api/payroll/employments/{$employment['id']}/statutory-partner", [
                'statutory_partner' => true,
                'row_version' => $employment['row_version'],
            ]),
            new Response(),
            ['id' => (string) $employment['id']],
        );
        self::assertSame(200, $changed->getStatusCode(), (string) $changed->getBody());
        $partner = $this->json($changed)['employment']['accounting'];
        self::assertSame('366.010', $partner['gross_credit']);
        self::assertSame(['debit' => '366.010', 'credit' => '336.120'], $partner['insurance']['employee_social']);
    }

    /**
     * Mzdová účtárna je u vztahu povinná, ale formulář ji nenabízí. Zápisová
     * cesta ji proto doplní z výchozí účtárny zaměstnavatele — jinak by vztah
     * bez účtárny prošel až ke kontrolním součtům schválení.
     */
    /**
     * OPRAVA platné verze nesmí založit druhou verzi podmínek.
     *
     * Dokud byla jediná cesta k úpravě „nová verze podmínek", zapsal překlep
     * v úvazku do evidence změnu, ke které nikdy nedošlo: dvě verze, dvě
     * období výpočtu a časová osa, která tvrdí něco jiného než smlouva.
     */
    public function testCorrectionRewritesTheEffectiveTermsInsteadOfAddingAVersion(): void
    {
        $employment = $this->create($this->employeeId, 'OPRAVA-1', 'employment', true);
        self::assertCount(1, $employment['terms']);
        $originalTermsId = $employment['terms'][0]['id'];

        $corrected = $this->correctTerms($employment, [
            'weekly_hours' => '37.5',
            'monthly_gross_minor' => 4500000,
        ] + $this->termsPayload(true, '2026-01-01'));

        self::assertCount(1, $corrected['terms'], 'Oprava nesmí přidat verzi podmínek.');
        self::assertSame($originalTermsId, $corrected['terms'][0]['id']);
        self::assertSame('37.50', $corrected['terms'][0]['weekly_hours']);
        // Účinnost drží opravovaná verze — tělo požadavku s ní nesmí hnout.
        self::assertSame('2026-01-01', $corrected['terms'][0]['effective_from']);
        self::assertSame(4500000, $corrected['monthly_gross_minor']);

        $events = array_column($corrected['timeline'], 'event_type');
        self::assertContains('terms_corrected', $events);
        self::assertNotContains('terms_changed', $events);
    }

    /**
     * Účinnost je vlastnost opravované verze. Klient ji neposílá vůbec —
     * a kdyby ji poslal, nesmí se projevit, jinak by z opravy udělal posun
     * období, ke kterému se váže výpočet.
     */
    public function testCorrectionIgnoresAnyEffectiveDateFromTheRequest(): void
    {
        $employment = $this->create($this->employeeId, 'OPRAVA-2', 'employment', true);

        $corrected = $this->correctTerms(
            $employment,
            ['effective_from' => '2026-09-01'] + $this->termsPayload(true, '2026-09-01'),
        );

        self::assertSame('2026-01-01', $corrected['terms'][0]['effective_from']);
    }

    /**
     * Špatně datovaná verze podmínek se dá posunout — ale jen výslovně.
     *
     * Formulář nové verze nabízí jako výchozí účinnost DNEŠEK. Kdo přidal
     * verzi dřív, než si vzpomněl, že zvýšení platí od 1. 7., si tím zapsal
     * špatné datum a neuměl ho vrátit: oprava účinnost mlčky přepisovala,
     * nová verze musí začínat později a verzi nejde smazat.
     */
    public function testEffectiveDateCanBeCorrectedOnRequest(): void
    {
        $employment = $this->create($this->employeeId, 'OPRAVA-DATUM', 'employment', true);
        $employment = $this->terms($employment, $this->termsPayload(true, '2026-09-01'));
        self::assertSame('2026-09-01', $employment['terms'][0]['effective_from']);

        $corrected = $this->correctTerms($employment, [
            'correct_effective_from' => true,
            'effective_from' => '2026-07-01',
        ] + $this->termsPayload(true, '2026-07-01'));

        self::assertSame('2026-07-01', $corrected['terms'][0]['effective_from']);
        // Řada zůstává souvislá: předchozí verze si zkrátila konec.
        self::assertSame('2026-06-30', $corrected['terms'][1]['effective_to']);
    }

    /** Za předchozí verzi se posunout nedá — řekne se to větou, ne mlčením. */
    public function testEffectiveDateCorrectionStopsAtThePreviousVersion(): void
    {
        $employment = $this->create($this->employeeId, 'OPRAVA-DATUM-2', 'employment', true);
        $employment = $this->terms($employment, $this->termsPayload(true, '2026-09-01'));

        $response = $this->action->correctTerms(
            $this->request(
                'PATCH',
                "/api/payroll/employments/{$employment['id']}/terms/current",
                [
                    'row_version' => $employment['row_version'],
                    'correct_effective_from' => true,
                    'effective_from' => '2025-12-01',
                ] + $this->termsPayload(true, '2025-12-01'),
            ),
            new Response(),
            ['id' => (string) $employment['id']],
        );

        self::assertSame(409, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString(
            'předchozí verze podmínek',
            (string) $this->json($response)['error']['message'],
        );
    }

    /**
     * Omylem zapsané ukončení jde vzít zpět.
     *
     * Datum konce se zapisuje jedním tlačítkem a formulář ho nabízí sám;
     * splést se je běžné. Opravit ho ale nešlo — podmínky ukončeného vztahu
     * se editovat nesmí — a jediná cesta ven bylo smazat celý vztah, což
     * u vztahu s navázanou mzdou nejde vůbec.
     */
    public function testWronglyEndedEmploymentCanBeReopened(): void
    {
        $employment = $this->create($this->employeeId, 'NAVRAT', 'employment', true);
        $employment = $this->transition($employment, 'active', '2026-01-01');
        $employment = $this->transition($employment, 'ended', '2026-02-28');
        self::assertSame('2026-02-28', $employment['end_date']);
        self::assertContains('active', $employment['allowed_transitions']);

        $reopened = $this->transition($employment, 'active', '2026-03-01');

        self::assertSame('active', $reopened['status']);
        self::assertNull($reopened['end_date']);
        // A podmínky jde zase opravovat — právě kvůli tomu se návrat dělá.
        $corrected = $this->correctTerms($reopened, $this->termsPayload(true, '2026-01-01'));
        self::assertSame('active', $corrected['status']);
    }

    /**
     * Nová verze zůstává tou správnou cestou pro skutečnou změnu podmínek —
     * obě cesty musí vedle sebe fungovat, jinak by oprava jen přejmenovala
     * problém.
     */
    public function testNewVersionStillAddsASecondTermsRow(): void
    {
        $employment = $this->create($this->employeeId, 'OPRAVA-3', 'employment', true);

        $changed = $this->terms($employment, $this->termsPayload(true, '2026-03-01'));

        self::assertCount(2, $changed['terms']);
        self::assertSame('2026-03-01', $changed['terms'][0]['effective_from']);
        self::assertContains('terms_changed', array_column($changed['timeline'], 'event_type'));
    }

    /**
     * Nová verze od září 2026 (pokrytí CISOB) s místem výkonu „Praha" se uloží
     * a vrátí varování u pole; nový neznámý druh činnosti vrátí 422 s polem.
     * Dřív obojí končilo 422 bez vazby na pole a neshodný název blokoval
     * každou novou verzi podmínek.
     */
    public function testTermsSaveReturnsFieldWarningsAndFieldErrors(): void
    {
        $employment = $this->create($this->employeeId, 'VAROVANI-1', 'employment', true);
        $payload = [
            'jmhz_workplace_municipality_code' => '554782',
            'jmhz_workplace_country_code' => 'CZ',
        ] + $this->termsPayload(true, '2026-09-01');

        $response = $this->action->addTerms(
            $this->request('PUT', "/api/payroll/employments/{$employment['id']}/terms", ['row_version' => $employment['row_version'], ...$payload]),
            new Response(),
            ['id' => (string) $employment['id']],
        );
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $body = $this->json($response);
        self::assertSame(['work_place'], array_column($body['warnings'], 'field'));
        self::assertSame('workplace_name_mismatch', $body['warnings'][0]['code']);
        self::assertSame('Praha', $body['employment']['terms'][0]['work_place']);

        $response = $this->action->correctTerms(
            $this->request('PATCH', "/api/payroll/employments/{$employment['id']}/terms/current", [
                'row_version' => $body['employment']['row_version'],
                'activity_code' => 'ZZ',
            ] + $payload),
            new Response(),
            ['id' => (string) $employment['id']],
        );
        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(['field' => 'activity_code'], $this->json($response)['error']['details']);
    }

    /**
     * Ukončený vztah jde opravit v údajích pro JMHZ (CZ-ISCO, pracoviště),
     * dokud z hlášení za jeho měsíc nevzniklo podání: „Ukončit skončené
     * dohody“ běží často dřív, než je hlášení za poslední měsíc hotové.
     * Jiná změna podmínek (úvazek) patří k vrácení ukončení. Jakmile je
     * hlášení za měsíc vztahu zmrazené, oprava skončí 409 a hláška řekne,
     * za který měsíc a co dál.
     */
    public function testEndedEmploymentIsCorrectableForJmhzUntilSubmissionExists(): void
    {
        $employment = $this->create($this->employeeId, 'OPRAVA-4', 'employment', true);
        $employment = $this->transition($employment, 'active', '2026-01-01');
        $employment = $this->transition($employment, 'ended', '2026-02-28');
        $path = "/api/payroll/employments/{$employment['id']}/terms/current";
        $args = ['id' => (string) $employment['id']];

        $corrected = $this->action->correctTerms(
            $this->request('PATCH', $path, ['row_version' => $employment['row_version'], 'cz_isco_code' => '93291']
                + $this->termsPayload(true, '2026-01-01')),
            new Response(),
            $args,
        );
        self::assertSame(200, $corrected->getStatusCode(), (string) $corrected->getBody());
        $employment = $this->json($corrected)['employment'];
        self::assertSame('ended', $employment['status']);
        self::assertSame('93291', $employment['terms'][0]['cz_isco_code']);

        $contract = $this->action->correctTerms(
            $this->request('PATCH', $path, [
                'row_version' => $employment['row_version'],
                'cz_isco_code' => '93291',
                'weekly_hours' => '20',
                'workload_basis_points' => 5000,
            ] + $this->termsPayload(true, '2026-01-01')),
            new Response(),
            $args,
        );
        self::assertSame(409, $contract->getStatusCode(), (string) $contract->getBody());
        $message = (string) $this->json($contract)['error']['message'];
        self::assertStringContainsString('je ukončený', $message);
        self::assertStringContainsString('po vrácení ukončení', $message);

        $this->freezeJmhzReport((int) $employment['id'], '2026-02-01');
        $reported = $this->action->correctTerms(
            $this->request('PATCH', $path, ['row_version' => $employment['row_version'], 'cz_isco_code' => '43111']
                + $this->termsPayload(true, '2026-01-01')),
            new Response(),
            $args,
        );
        self::assertSame(409, $reported->getStatusCode(), (string) $reported->getBody());
        $message = (string) $this->json($reported)['error']['message'];
        self::assertStringContainsString('hlášení JMHZ za 2/2026', $message);
        self::assertStringContainsString('Vraťte ukončení vztahu', $message);
        self::assertStringContainsString('opravné hlášení JMHZ', $message);
    }

    /**
     * Schválený běh se vztahem a z něj ostré zmrazené podání JMHZ za měsíc
     * (příprava + podání se stejným otiskem, jak ho zakládá „Zmrazit“).
     */
    private function freezeJmhzReport(int $employmentId, string $periodStart): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            "INSERT INTO payroll_runs
                 (supplier_id, period_start, payment_date, status, current_revision_no, row_version)
             VALUES (?, ?, ?, 'approved', 1, 1)",
        )->execute([
            $this->supplierId,
            $periodStart,
            (new \DateTimeImmutable($periodStart))->modify('+1 month +14 days')->format('Y-m-d'),
        ]);
        $runId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO payroll_run_revisions
                 (supplier_id, run_id, revision_no, status, schema_version,
                  ruleset_manifest_hash, input_snapshot_json, input_snapshot_hash,
                  idempotency_key_hash)
             VALUES (?, ?, 1, 'approved', 'test', ?, '{}', ?, ?)",
        )->execute([$this->supplierId, $runId, str_repeat('a', 64), str_repeat('b', 64), random_bytes(32)]);
        $revisionId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO payroll_run_employments
                 (supplier_id, revision_id, employee_id, employment_id, input_json, input_hash)
             VALUES (?, ?, ?, ?, '{}', ?)",
        )->execute([$this->supplierId, $revisionId, $this->employeeId, $employmentId, str_repeat('c', 64)]);
        $fingerprint = hash('sha256', 'snapshot' . $revisionId);
        $pdo->prepare(
            "INSERT INTO payroll_jmhz_preparation_snapshots
                (supplier_id, environment, run_id, source_revision_id, period_start, scenario_key,
                 builder_version, readiness_status, issue_count, source_manifest_json,
                 source_manifest_sha256, readiness_json, readiness_sha256, snapshot_ciphertext,
                 snapshot_fingerprint, request_fingerprint, idempotency_key_hash, created_by)
             VALUES (?, 'production', ?, ?, ?, 'scenario_1', 'jmhz-preparation-source.v1',
                     'source_ready', 0, '{}', ?, '{}', ?, 'enc:v2:synteticky', ?, ?, ?, ?)",
        )->execute([
            $this->supplierId,
            $runId,
            $revisionId,
            $periodStart,
            hash('sha256', 'manifest'),
            hash('sha256', 'readiness'),
            $fingerprint,
            hash('sha256', 'request' . $revisionId),
            hash('sha256', 'idempotency' . $revisionId, true),
            $this->userId,
        ]);
        JmhzFrozenSubmissionFixture::freeze($pdo, $this->supplierId, $periodStart, $fingerprint, $this->userId);
    }

    /**
     * Zrcadlo zákonné evidence osoby na kartě vztahu: prohlášení k dani i
     * zdravotní pojišťovna. Bez nich je účetní na kartě hledala a nenašla,
     * přestože rozhodují o slevě na poplatníka a o tom, komu se odvádí.
     */
    public function testCardMirrorsTaxDeclarationAndHealthInsurerFromPersonEvidence(): void
    {
        $this->db->pdo()->prepare(
            "INSERT INTO payroll_person_health_coverage_history
                (supplier_id, employee_id, jurisdiction, insurer_status, insurer_code,
                 effective_from, effective_to)
             VALUES (?, ?, 'czech_regime_verified', 'verified', '111', '2020-01-01', NULL)"
        )->execute([$this->supplierId, $this->employeeId]);

        $employment = $this->create($this->employeeId, 'ZRCADLO-1', 'employment', true);

        self::assertSame('verified', $employment['health_insurer']['status']);
        self::assertSame('111', $employment['health_insurer']['code']);
        self::assertArrayHasKey('tax_declaration', $employment);
    }

    /**
     * „Přidat pracovní vztah" posílá druh činnosti prázdný. Server ho
     * předvyplní podle druhu a pořadí souběžného vztahu u zaměstnavatele —
     * dřív zůstal prázdný a chyběl až u registrace a měsíčního hlášení.
     */
    public function testNewEmploymentGetsActivityCodeByKindAndOrder(): void
    {
        $withoutCode = function (string $code, string $relationType, bool $primary): array {
            $terms = $this->termsPayload($primary, '2026-01-01', $relationType);
            $terms['activity_code'] = null;
            $terms['jmhz_relationship_detail_code'] = null;
            $response = $this->action->create(
                $this->request(
                    'POST',
                    "/api/payroll/people/{$this->employeeId}/employments",
                    [
                        'code' => $code,
                        'relation_type' => $relationType,
                        'monthly_gross_minor' => 4000000,
                        'terms' => $terms,
                        // Souběžná druhá DPP vedle otevřené jen s výslovným potvrzením.
                        'confirm_new_agreement' => true,
                    ],
                ),
                new Response(),
                ['id' => (string) $this->employeeId],
            );
            self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
            $employment = $this->json($response)['employment'];
            $latest = $employment['terms'][0];

            return [$latest['activity_code'], $latest['jmhz_relationship_detail_code']];
        };

        self::assertSame(['1', '1'], $withoutCode('POR-1', 'employment', true));
        self::assertSame(['2', '1'], $withoutCode('POR-2', 'employment', false));
        self::assertSame(['A', null], $withoutCode('DPC-1', 'dpc', false));
        self::assertSame(['T', null], $withoutCode('DPP-1', 'dpp', false));
        self::assertSame(['U', null], $withoutCode('DPP-2', 'dpp', false));
    }

    public function testEmploymentWithoutOfficeTakesTheEmployerDefault(): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_employer_settings
                (supplier_id, default_office_id, statutory_gross_debit_account,
                 statutory_gross_credit_account, employer_insurance_debit_account)
             VALUES (?, ?, "521.100", "331.100", "524.100")'
        )->execute([$this->supplierId, $this->officeId]);

        $employment = $this->createWithoutOffice('UCT-DEF');

        self::assertSame($this->officeId, $employment['office_id']);
        self::assertSame($this->officeId, $employment['terms'][0]['office_id']);
    }

    /**
     * Když se účtárna nemá odkud vzít, musí to být pojmenovaná překážka při
     * zakládání vztahu — ne mlčení, které se ozve až uzávěrkou.
     */
    public function testEmploymentWithoutAnyOfficeIsRefusedByName(): void
    {
        $response = $this->action->create(
            $this->request(
                'POST',
                "/api/payroll/people/{$this->employeeId}/employments",
                [
                    'code' => 'UCT-NONE',
                    'relation_type' => 'employment',
                    'monthly_gross_minor' => 4000000,
                    'terms' => ['office_id' => null]
                        + $this->termsPayload(true, '2026-01-01'),
                ],
            ),
            new Response(),
            ['id' => (string) $this->employeeId],
        );

        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString(
            'mzdové účtárny',
            (string) $response->getBody(),
        );
    }

    /** @return array<string,mixed> */
    private function createWithoutOffice(string $code): array
    {
        $response = $this->action->create(
            $this->request(
                'POST',
                "/api/payroll/people/{$this->employeeId}/employments",
                [
                    'code' => $code,
                    'relation_type' => 'employment',
                    'monthly_gross_minor' => 4000000,
                    'terms' => ['office_id' => null]
                        + $this->termsPayload(true, '2026-01-01'),
                ],
            ),
            new Response(),
            ['id' => (string) $this->employeeId],
        );
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return $this->json($response)['employment'];
    }

    private function createdEventDate(int $employmentId): string
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT effective_on
               FROM payroll_employment_events
              WHERE supplier_id = ? AND employment_id = ? AND event_type = 'created'"
        );
        $stmt->execute([$this->supplierId, $employmentId]);

        return (string) $stmt->fetchColumn();
    }

    /** Stav se čte TOUTÉŽ cestou jako rychlé vstupy, docházka i karty na přehledu. */
    private function effectiveStatusAt(int $employmentId, string $date): ?string
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT ' . PayrollEmploymentLifecycleSql::effectiveStatusAtPlaceholder() . '
               FROM payroll_employments employment
              WHERE employment.supplier_id = ? AND employment.id = ?'
        );
        $stmt->execute([$date, $this->supplierId, $employmentId]);
        $value = $stmt->fetchColumn();

        return is_string($value) ? $value : null;
    }

    /** @param array<string,mixed> $employment
     *  @param array<string,mixed> $payload
     *  @return array<string,mixed>
     */
    private function terms(array $employment, array $payload): array
    {
        $response = $this->action->addTerms(
            $this->request(
                'PUT',
                "/api/payroll/employments/{$employment['id']}/terms",
                ['row_version' => $employment['row_version'], ...$payload],
            ),
            new Response(),
            ['id' => (string) $employment['id']],
        );
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        return $this->json($response)['employment'];
    }

    /**
     * Oprava platné verze — PATCH, ne PUT. Dvě routy schválně: jeden příznak
     * v těle by se dal splést, dvě cesty ne.
     *
     * @param array<string,mixed> $employment
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function correctTerms(array $employment, array $payload): array
    {
        $response = $this->action->correctTerms(
            $this->request(
                'PATCH',
                "/api/payroll/employments/{$employment['id']}/terms/current",
                ['row_version' => $employment['row_version'], ...$payload],
            ),
            new Response(),
            ['id' => (string) $employment['id']],
        );
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        return $this->json($response)['employment'];
    }

    /** @param array<string,mixed> $employment
     *  @return array<string,mixed>
     */
    private function checklist(
        array $employment,
        string $itemKey,
        int $rowVersion,
        string $status,
    ): array {
        $response = $this->action->checklist(
            $this->request(
                'PUT',
                "/api/payroll/employments/{$employment['id']}/checklist/{$itemKey}",
                ['row_version' => $rowVersion, 'status' => $status],
            ),
            new Response(),
            ['id' => (string) $employment['id'], 'item_key' => $itemKey],
        );
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        return $this->json($response)['employment'];
    }

    /** @return array<string,mixed> */
    private function termsPayload(
        bool $primary,
        string $effectiveFrom,
        string $relationType = 'employment',
    ): array
    {
        [$activityCode, $relationshipDetailCode] = match ($relationType) {
            'dpc' => ['A', null],
            'dpp' => ['T', null],
            'statutory_body' => ['S', '1'],
            default => ['1', '1'],
        };

        return [
            'office_id' => $this->officeId,
            'effective_from' => $effectiveFrom,
            'contract_signed_on' => '2025-12-20',
            'planned_start_on' => '2026-01-01',
            'actual_start_on' => null,
            'fixed_term_end_on' => '2026-12-31',
            'weekly_hours' => '40',
            'workload_basis_points' => 10000,
            'work_place' => 'Praha',
            'regular_workplace' => 'Praha',
            'jmhz_workplace_municipality_code' => null,
            'jmhz_workplace_country_code' => null,
            'jmhz_apz_contribution_status' => 'unverified',
            'jmhz_apz_instrument_code' => null,
            'jmhz_functional_benefits_status' => 'unverified',
            'jmhz_temporary_assignment_status' => 'unverified',
            'cz_isco_code' => '43111',
            'activity_code' => $activityCode,
            'jmhz_relationship_detail_code' => $relationshipDetailCode,
            'social_insurance_participation' => 'automatic',
            'health_insurance_participation' => 'automatic',
            'tax_regime' => 'advance',
            'foreign_legislation_country_code' => null,
            'a1_certificate_until' => null,
            'risky_work' => false,
            'tax_declaration_signed' => true,
            'is_primary' => $primary,
            'change_reason' => 'Testovací podmínky',
        ];
    }

    /** @param array<string,mixed>|null $body */
    private function request(
        string $method,
        string $path,
        ?array $body = null,
        string $role = 'accountant',
        string $authMethod = 'session',
    ): \Psr\Http\Message\ServerRequestInterface {
        $request = (new ServerRequestFactory())
            ->createServerRequest($method, $path)
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => $role])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, $authMethod);
        return $body === null ? $request : $request->withParsedBody($body);
    }

    /** @return array<string,mixed> */
    private function json(Response $response): array
    {
        $response->getBody()->rewind();
        $decoded = json_decode((string) $response->getBody(), true);
        self::assertIsArray($decoded);
        return $decoded;
    }

    private function employee(int $supplierId, string $name): int
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO payroll_employees
                (supplier_id, full_name, taxpayer_type, employment_type,
                 tax_declaration_signed, tax_credit_taxpayer, child_count,
                 monthly_gross, auto_post, is_active)
             VALUES (?, ?, ?, ?, 0, 0, 0, NULL, 0, 1)'
        );
        $stmt->execute([$supplierId, $name, 'employee', 'hpp']);
        return (int) $this->db->pdo()->lastInsertId();
    }
}
