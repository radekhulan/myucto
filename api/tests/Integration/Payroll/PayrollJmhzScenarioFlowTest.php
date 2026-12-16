<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Payroll;

use MyInvoice\Repository\Payroll\PayrollRegistrationA2EvidenceRepository;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzContentCorrectionSubmissionService;
use MyInvoice\Action\Payroll\PayrollDependantAction;
use MyInvoice\Repository\Payroll\PayrollAttendanceImportRepository;
use MyInvoice\Repository\Payroll\PayrollComponentJmhzMappingRepository;
use MyInvoice\Service\Payroll\Ruleset\CanonicalJson;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzFrozenPayloadReader;
use MyInvoice\Service\Payroll\Time\PayrollTimeImportApprovalService;
use MyInvoice\Tests\Support\PayrollFullFlowTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Response;

/**
 * Scénáře měsíčního hlášení JMHZ od založení zaměstnance po testovací
 * sestavení XML: dovolená, souběh vztahů, neplacené volno, náhradní volno,
 * pracovní neschopnost, mateřská, pracující důchodce, dítě s pořadím N,
 * dohoda se srážkovou daní a dohoda bez stanovené týdenní doby.
 *
 * Každý scénář jde cestou účetní: evidence, absence, docházka, běh,
 * příprava hlášení a dry-run s XSD a kontrolami katalogu. Kde se tok
 * zastaví, test vypíše krok a důvod, tedy místo, kde by se zasekl uživatel.
 * Tvar výsledného XML se ověřuje proti tvarům, které JMHZ přijalo.
 *
 * S proměnnou prostředí MYUCTO_JMHZ_SCENARIO_DUMP (adresář) se XML každého
 * scénáře uloží pro soukromé porovnání mimo repozitář.
 */
#[Group('integration')]
#[Group('payroll-full-flow')]
final class PayrollJmhzScenarioFlowTest extends TestCase
{
    use PayrollFullFlowTrait;

    private const PERIOD = '2026-07';
    private const PERIOD_START = '2026-07-01';
    private const PAYDAY = '2026-08-14';

    private int $officeId;
    private int $baseComponentId;
    private int $sequence = 0;

    protected function setUp(): void
    {
        $this->bootPayrollFullFlow();
        $this->officeId = $this->createOffice('JMHZ', 'Syntetická registrace JMHZ', '1100001237');
        $this->configureSocialInsuranceOutput($this->officeId);
        $this->configureHealthInsuranceOutput();
        $this->baseComponentId = $this->createComponent('MZDA_MESICNI_FLOW', 'base_wage', 'regular');
        $mappings = $this->container->get(PayrollComponentJmhzMappingRepository::class);
        if (!$mappings instanceof PayrollComponentJmhzMappingRepository) {
            throw new \RuntimeException('Mapování mzdových složek JMHZ není dostupné.');
        }
        $mappings->put($this->supplierId, $this->baseComponentId, '10329', null, $this->actors[0]);
    }

    protected function tearDown(): void
    {
        $this->tearDownPayrollFullFlow();
    }

    public function testHourlyVacationUsesCurrentStatutoryAverageFloor(): void
    {
        $person = $this->hire('Syntetická Dovolená', 'female', '1988-04-12');
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE payroll_employment_terms SET remuneration_type = "hourly", monthly_gross_minor = NULL, hourly_rate_minor = 13000, remuneration_basis_kind = "contract", remuneration_basis = "Syntetické podmínky", weekly_hours = 37.5, workload_basis_points = 10000 WHERE supplier_id = ? AND employment_id = ?')->execute([$this->supplierId, $person['employment_id']]);
        $pdo->prepare('UPDATE payroll_average_earning_snapshots SET average_hourly_minor = 13440 WHERE supplier_id = ? AND id = ?')->execute([$this->supplierId, $person['average_id']]);
        $this->createApprovedAbsence($person['employment_id'], 'vacation', '2026-07-20', '2026-07-21', $person['average_id']);
        $stmt = $pdo->prepare('SELECT input.amount_minor, input.source_snapshot_json FROM payroll_inputs input JOIN payroll_component_definitions component ON component.supplier_id = input.supplier_id AND component.id = input.component_id WHERE input.supplier_id = ? AND input.employment_id = ? AND component.code = "NAHRADA_MZDY_DOVOLENA"');
        $stmt->execute([$this->supplierId, $person['employment_id']]);
        $input = $stmt->fetch(\PDO::FETCH_ASSOC);
        self::assertSame(229500, (int) $input['amount_minor']);
        $trace = json_decode((string) $input['source_snapshot_json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(14340, $trace['hourly_average_floor'][0]['average_hourly_minor']);
        self::assertCount(2, $trace['hourly_average_segments']);
    }

    public function testFullTimeEmployeeWithVacation(): void
    {
        $person = $this->hire('Eva Dovolená', 'female', '1988-04-12');
        $vacation = ['2026-07-20', '2026-07-21'];
        $this->createApprovedAbsence(
            $person['employment_id'],
            'vacation',
            $vacation[0],
            $vacation[1],
            $person['average_id'],
        );
        $this->approveMonth($person['employment_id'], self::workdays(self::PERIOD, $vacation));
        $this->pay($person, 4_500_000);

        $xml = $this->submission('vacation');

        self::assertSame(1, substr_count($xml, '</formularOsoby>'));
        // Dovolená jde do 10279 a zároveň do placených neodpracovaných 10276;
        // k ní svátek 6. 7. (pokyny MPSV k 10275/10276), takže 16 + 8 hodin.
        self::assertStringContainsString('<form:hodinyNeodpracCelkem>24.000</form:hodinyNeodpracCelkem>', $xml);
        self::assertStringContainsString('<form:hodinyNeodpracNahrada>24.000</form:hodinyNeodpracNahrada>', $xml);
        self::assertStringContainsString('<form:hodinyNeodpracDovol>16.000</form:hodinyNeodpracDovol>', $xml);
        self::assertStringContainsString('<form:vylouceneDobyCelkem>0</form:vylouceneDobyCelkem>', $xml);
        // 10268 + 10275 = 10260: 160 odpracovaných + 24 neodpracovaných = 184.
        self::assertStringContainsString('<form:sjednanyFond>184.000</form:sjednanyFond>', $xml);
        self::assertStringContainsString('<form:pocet>160.000</form:pocet>', $xml);
    }

    /**
     * Měsíc bez nepřítomnosti se svátkem v jinak pracovní den (6. 7. 2026).
     * Pokyny MPSV: stanovený fond 10259 svátky zahrnuje (23 pracovních dnů
     * = 184 hodin) a jejich neodpracované hodiny patří do 10275 i do 10276,
     * takže platí 10268 + 10275 = 10260. Hromadné i ruční schválení pošle
     * neodpracované hodiny prázdné, svátek doplní souhrn sám.
     */
    public function testHolidayOnWorkdayIsReportedAsPaidUnworkedHours(): void
    {
        $person = $this->hire('Olga Svátek', 'female', '1986-02-14');
        $this->approveMonth($person['employment_id'], self::workdays(self::PERIOD));
        $this->pay($person, 4_000_000);

        $xml = $this->submission('holiday');

        self::assertStringContainsString('<form:stanovenyFond>184.000</form:stanovenyFond>', $xml);
        self::assertStringContainsString('<form:sjednanyFond>184.000</form:sjednanyFond>', $xml);
        self::assertStringContainsString('<form:pocet>176.000</form:pocet>', $xml);
        self::assertStringContainsString(
            '<form:neodpracovaneHodiny><form:hodinyNeodpracCelkem>8.000</form:hodinyNeodpracCelkem>'
                . '<form:hodinyNeodpracNahrada>8.000</form:hodinyNeodpracNahrada></form:neodpracovaneHodiny>',
            $xml,
        );
    }

    #[\PHPUnit\Framework\Attributes\TestWith([4_000_000, 'manual', 28_000, 2_240])]
    #[\PHPUnit\Framework\Attributes\TestWith([3_826_100, 'manual', 28_000, 2_240])]
    #[\PHPUnit\Framework\Attributes\TestWith([3_826_100, 'import', 10_000, 1_076])]
    public function testMonthlyWageHolidayCompensationUsesEffectivePolicyAndReachesJmhz(int $base, string $kind, int $average, int $compensation): void
    {
        $policies = $this->container->get(\MyInvoice\Repository\Payroll\PayrollEmployerPolicyRepository::class);
        $old = $policies->findEffective($this->supplierId, '2026-06-01');
        self::assertIsArray($old);
        $policies->update($this->supplierId, $old['id'], ['valid_to' => '2026-06-30'] + $old, $old['row_version'], $this->actors[0]);
        $policyService = $this->container->get(\MyInvoice\Service\Payroll\Settings\PayrollEmployerPolicyService::class);
        $policyService->save($this->supplierId, null, [
            'valid_from' => '2026-07-01',
            'pay_monthly_holiday_at_average' => true,
        ] + $this->employerPolicy(), 0, $this->actors[0]);

        $person = $this->hire('Syntetická Náhrada', 'female', '1986-02-14');
        $this->db->pdo()->prepare('UPDATE payroll_employment_terms SET monthly_gross_minor = 4000000 WHERE supplier_id = ? AND employment_id = ?')
            ->execute([$this->supplierId, $person['employment_id']]);
        $this->db->pdo()->prepare('UPDATE payroll_average_earning_snapshots SET average_hourly_minor = ? WHERE supplier_id = ? AND id = ?')
            ->execute([$average, $this->supplierId, $person['average_id']]);
        $this->approveMonth($person['employment_id'], self::workdays(self::PERIOD));
        $this->pay($person, $base);
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO payroll_person_addresses
                (supplier_id, employee_id, address_type, street_line, city, postal_code, country_code, effective_from)
             VALUES (?, ?, "residence", "Zkušební 5", "Testov", "10000", "CZ", "2026-01-01")',
        )->execute([$this->supplierId, $person['employee_id']]);
        if ($kind === 'import') {
            $pdo->prepare(
                'INSERT INTO payroll_input_imports (supplier_id, period_start, source_kind, source_name, content_hash, status, row_count, accepted_count)
                 VALUES (?, ?, "csv", "synthetic-base-wage.csv", ?, "accepted", 1, 1)',
            )->execute([$this->supplierId, self::PERIOD_START, hash('sha256', 'synthetic baseline', true)]);
            $importId = (int) $pdo->lastInsertId();
            $pdo->prepare('UPDATE payroll_inputs SET source_kind = ?, import_id = ? WHERE supplier_id = ? AND employment_id = ? AND component_id = ?')
                ->execute([$kind, $importId, $this->supplierId, $person['employment_id'], $this->baseComponentId]);
        }

        $pdo->prepare('INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status) VALUES (?, 2026, "2026-01-01", "2026-12-31", "open")')
            ->execute([$this->supplierId]);
        $this->container->get(\MyInvoice\Service\Accounting\ChartOfAccountsSeeder::class)->seedForSupplier($this->supplierId);
        $this->configureIncomeTaxOutput();
        $pdo->prepare(
            'INSERT INTO payroll_payout_rules
                (supplier_id, employee_id, allocation_reference, destination_kind, allocation_kind, priority_no, is_active)
             VALUES (?, ?, "HOLIDAY-CASH", "cash", "remainder", 100, 1)',
        )->execute([$this->supplierId, $person['employee_id']]);
        $xml = $this->submission('monthly-holiday-compensation');
        self::assertStringContainsString("<form:svatky>{$compensation}</form:svatky>", $xml);
        self::assertStringContainsString('<form:hodinyNeodpracNahrada>8.000</form:hodinyNeodpracNahrada>', $xml);
        $stmt = $this->db->pdo()->prepare(
            'SELECT input_json, result_json FROM payroll_run_employments WHERE supplier_id = ? AND employment_id = ?',
        );
        $stmt->execute([$this->supplierId, $person['employment_id']]);
        $frozen = $stmt->fetch(\PDO::FETCH_ASSOC);
        $result = json_decode($frozen['result_json'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(3_826_100, $result['totals']['average_earning_base_minor']);
        self::assertSame(3_826_100 + 100 * $compensation, $result['totals']['source_amount_minor']);

        $run = $pdo->prepare(
            'SELECT r.id, r.row_version, rev.id AS revision_id, rev.result_snapshot_json
               FROM payroll_runs r JOIN payroll_run_revisions rev
                 ON rev.supplier_id = r.supplier_id AND rev.run_id = r.id AND rev.revision_no = r.current_revision_no
              WHERE r.supplier_id = ? AND r.period_start = ? AND rev.status = "approved"',
        );
        $run->execute([$this->supplierId, self::PERIOD_START]);
        $current = $run->fetch(\PDO::FETCH_ASSOC);
        $revision = json_decode($current['result_snapshot_json'], true, flags: JSON_THROW_ON_ERROR);
        $payslip = $revision['people'][0]['payslip_document'];
        $lines = array_column($payslip['income_lines'], 'amount_minor_units', 'label');
        self::assertSame(100 * $compensation, $lines['Náhrada mzdy za svátek']);
        $derivation = $this->container->get(\MyInvoice\Service\Payroll\Absence\AverageEarningDerivationService::class);
        $suggestion = $derivation->suggest($this->supplierId, $person['employment_id'], 2026, 4);
        $months = array_column($suggestion['months'], null, 'period_start');
        self::assertSame(3_826_100, $months[self::PERIOD_START]['gross_earnings_minor']);
        self::assertSame(10_560, $months[self::PERIOD_START]['worked_minutes']);

        $commands = $this->container->get(\MyInvoice\Service\Payroll\Run\PayrollRunCommandService::class);
        $posted = $commands->post($this->supplierId, (int) $current['id'], (int) $current['row_version'], 'holiday-posting', $this->actors[0]);
        self::assertSame('posted', $posted->run['status']);
        $report = $this->container->get(\MyInvoice\Service\Payroll\Report\PayrollPostingDetailReportService::class)
            ->report($this->supplierId, self::PERIOD);
        $components = array_column(
            array_filter($report['rows'], static fn (array $row): bool => $row['component_code'] !== null),
            'amount_minor',
            'component_code',
        );
        self::assertSame(100 * $compensation, $components['NAHRADA_MZDY_SVATEK']);
        self::assertSame(3_826_100, $components['MZDA_MESICNI_FLOW']);
        $sheet = $this->container->get(\MyInvoice\Service\Payroll\Document\PayrollSheetSnapshotBuilder::class)
            ->build($this->supplierId, $person['employee_id'], 2026, $this->actors[0]);
        self::assertCount(1, $sheet['document']->months);
        self::assertSame(3_826_100 + 100 * $compensation, $sheet['document']->months[0]->grossMinorUnits);

        $pdo->prepare('UPDATE payroll_module_state SET status = "active", activated_by = ?, activated_at = NOW() WHERE supplier_id = ?')
            ->execute([$this->actors[0], $this->supplierId]);
        $payments = $commands->preparePayments(
            $this->supplierId, (int) $current['id'], (int) $posted->run['row_version'], 'holiday-payments', $this->actors[0],
        );
        self::assertSame('payment_ready', $payments->run['status']);
        $liabilities = $pdo->prepare(
            'SELECT liability_kind, amount_minor FROM payroll_payment_liabilities WHERE supplier_id = ? AND revision_id = ?',
        );
        $liabilities->execute([$this->supplierId, $current['revision_id']]);
        $rows = $liabilities->fetchAll(\PDO::FETCH_ASSOC);
        self::assertCount(4, $rows);
        $amounts = array_column($rows, 'amount_minor', 'liability_kind');
        self::assertEqualsCanonicalizing(['advance_tax', 'health_insurance', 'net_wage', 'social_insurance'], array_keys($amounts));
        self::assertSame($payslip['net_minor_units'], (int) $amounts['net_wage']);
        $closed = $commands->close(
            $this->supplierId, (int) $current['id'], (int) $payments->run['row_version'], 'holiday-close', $this->actors[0],
        );
        self::assertSame('closed', $closed->run['status']);
    }

    /**
     * Docházka převzatá z docházkového systému: měsíční součty hodin bez
     * intervalů, hromadně schválené z dávky importu. Běh ani příprava hlášení
     * nesmí tvrdit, že pracovní doba není schválená; nepovinné dny 10267
     * podklady nenesou, a proto v hlášení chybí.
     */
    public function testImportedAttendanceMonthApprovedInBulkReachesSubmission(): void
    {
        $person = $this->hire('Ivo Import', 'male', '1984-11-20');
        $imports = $this->container->get(PayrollAttendanceImportRepository::class);
        $approvals = $this->container->get(PayrollTimeImportApprovalService::class);
        self::assertInstanceOf(PayrollAttendanceImportRepository::class, $imports);
        self::assertInstanceOf(PayrollTimeImportApprovalService::class, $approvals);
        $file = 'dochazka-cervenec.xlsx';
        $importId = $imports->insertBatch(
            $this->supplierId,
            self::PERIOD_START,
            'attendance',
            random_bytes(32),
            [['name' => $file, 'sha256' => hash('sha256', 'syntetická docházka červenec')]],
            [],
            1,
            [
                [
                    'employment_id' => $person['employment_id'],
                    'meaning' => 'worked_hours',
                    'component_code' => '',
                    'quantity_millihours' => 176_000,
                    'amount_minor' => null,
                    'source_ref' => "{$file}!List1!C3",
                ],
                [
                    'employment_id' => $person['employment_id'],
                    'meaning' => 'fund_hours',
                    'component_code' => '',
                    'quantity_millihours' => 176_000,
                    'amount_minor' => null,
                    'source_ref' => "{$file}!List1!D3",
                ],
            ],
            $this->actors[0],
        );
        self::assertNotNull($importId);
        $approval = $approvals->applyBatch($this->supplierId, $importId, true, $this->actors[0]);
        self::assertSame(1, $approval['approved'], 'Zaseknutí: hromadné schválení. ' . CanonicalJson::encode($approval));
        $this->pay($person, 4_500_000);

        $xml = $this->submission('import-summary');

        self::assertSame(0, (int) $this->scalar(
            'SELECT COUNT(*) FROM payroll_run_validations
              WHERE supplier_id = ? AND code IN ("time_month_missing", "time_month_not_approved")',
            [$this->supplierId],
        ));
        self::assertStringContainsString('<form:odpracovaneHodiny><form:pocet>176.000</form:pocet>', $xml);
        self::assertStringNotContainsString('<form:dnyOdpracovanePocet>', $xml);
    }

    public function testConcurrentFullTimeAndAgreementOfOnePerson(): void
    {
        $person = $this->hire('Filip Souběh', 'male', '1979-09-30');
        $agreement = $this->hireAgreement($person, 'dpp');
        $this->approveMonth($person['employment_id'], self::workdays(self::PERIOD));
        $this->approveMonth($agreement['employment_id'], ['2026-07-04', '2026-07-11'], dailyMinutes: 240);
        $this->pay($person, 4_000_000);
        $this->pay($agreement, 800_000);

        $xml = $this->submission('concurrent');

        // Formulář za každý vztah, souhrnná data osoby jen na hlavním.
        self::assertSame(2, substr_count($xml, '</formularOsoby>'));
        self::assertSame(1, substr_count($xml, '<form:souhrnDataZec>'));
        self::assertSame(1, substr_count($xml, '<primarniPpv>true</primarniPpv>'));
        self::assertSame(1, substr_count($xml, '<primarniPpv>false</primarniPpv>'));
    }

    public function testWholeMonthUnpaidLeave(): void
    {
        // Doplatek do minima za neplacené volno hradí zaměstnanec.
        $person = $this->hire('Gita Volno', 'female', '1990-01-15', healthTopUpResponsibility: 'employee');
        $this->createApprovedAbsence($person['employment_id'], 'unpaid_leave', '2026-07-01', '2026-07-31');
        $this->approveMonth($person['employment_id'], []);

        $xml = $this->submission('unpaid-leave');

        self::assertSame(1, substr_count($xml, '</formularOsoby>'));
        // § 11 odst. 2 zák. 155/1995: měsíc bez příjmu mimo dobu pojištění,
        // kód zůstává, dny i základ nula; § 18 odst. 7 vylučuje celý měsíc.
        self::assertStringContainsString('<form:kod>1++</form:kod>', $xml);
        self::assertStringContainsString('<form:pocetDnu>0</form:pocetDnu>', $xml);
        self::assertStringContainsString('<form:omluvenaNepritomnost>31</form:omluvenaNepritomnost>', $xml);
        // Neplacené volno evidenční stav nemění.
        self::assertStringContainsString('<form:dnyEvidencniStav>31</form:dnyEvidencniStav>', $xml);
        // Kontroly 282 a 283: při nulových hodinách a nulovém příjmu se
        // rozpad přesčasu ani osvobozený příjem neuvádějí.
        self::assertStringNotContainsString('<form:rozpad>', $xml);
        self::assertStringNotContainsString('<form:osvobozenoCelkem>', $xml);
        // Doplatek do minima (13,5 % z 22 400 Kč) za neplacené volno hradí zaměstnanec.
        self::assertStringContainsString(
            '<form:zdravPojZamestnavatel><form:zdravotniPojisteni>0</form:zdravotniPojisteni></form:zdravPojZamestnavatel>'
                . '<form:zdravPojZamestnanec><form:zdravotniPojisteni>3024</form:zdravotniPojisteni></form:zdravPojZamestnanec>',
            $xml,
        );
    }

    /**
     * Nástup rodičovské v polovině měsíce u vztahu bez publikovaných směn.
     * Hodiny rodičovské se měří pracovním kalendářem jako krácení mzdy
     * (12 pracovních dnů od 16. 7. = 96 h), svátek 6. 7. v odpracované části
     * je placený. 10268 + 10275 = 10260: 80 + 104 = 184.
     */
    public function testParentalLeaveFromMidMonthWithoutPublishedShifts(): void
    {
        $person = $this->hire('Renata Kalendářová', 'female', '1992-06-06', publishShifts: false);
        $this->createApprovedAbsence($person['employment_id'], 'parental', '2026-07-16', '2026-12-31');
        $worked = array_values(array_filter(
            self::workdays(self::PERIOD),
            static fn (string $date): bool => $date < '2026-07-16',
        ));
        $this->approveMonth($person['employment_id'], $worked);
        $this->pay($person, 2_000_000);

        $xml = $this->submission('parental-calendar');

        self::assertStringContainsString('<form:sjednanyFond>184.000</form:sjednanyFond>', $xml);
        self::assertStringContainsString('<form:pocet>80.000</form:pocet>', $xml);
        self::assertStringContainsString(
            '<form:neodpracovaneHodiny><form:hodinyNeodpracCelkem>104.000</form:hodinyNeodpracCelkem>'
                . '<form:hodinyNeodpracNahrada>8.000</form:hodinyNeodpracNahrada></form:neodpracovaneHodiny>',
            $xml,
        );
    }

    public function testCompensatoryTimeOff(): void
    {
        $person = $this->hire('Hynek Náhradní', 'male', '1985-05-05');
        $this->createApprovedAbsence($person['employment_id'], 'compensatory_time_off', '2026-07-24', '2026-07-24');
        $this->approveMonth($person['employment_id'], self::workdays(self::PERIOD, ['2026-07-24']));
        $this->pay($person, 4_200_000);

        $xml = $this->submission('compensatory');

        self::assertSame(1, substr_count($xml, '</formularOsoby>'));
        // Náhradní volno: jen úhrn 10275, bez placených 10276 (§ 114 odst. 1 ZP),
        // celý den je vyloučeným dnem § 18 odst. 7. Svátek 6. 7. je v obou.
        self::assertStringContainsString('<form:hodinyNeodpracCelkem>16.000</form:hodinyNeodpracCelkem>', $xml);
        self::assertStringContainsString('<form:hodinyNeodpracNahrada>8.000</form:hodinyNeodpracNahrada>', $xml);
        self::assertStringContainsString('<form:omluvenaNepritomnost>1</form:omluvenaNepritomnost>', $xml);
    }

    public function testPaidHolidayTimeOffPassesThroughWorkSummaryRunAndJmhzXml(): void
    {
        $person = $this->hire('Ilona Sváteční', 'female', '1986-05-05');
        $this->seedPaidHolidayTimeOffForReporting($person['employment_id']);
        $response = $this->approveTimeMonth($person['employment_id'], self::PERIOD,
            self::workdays(self::PERIOD, ['2026-07-24']), ['holiday_time_off_hours' => '8']);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $revision = $this->db->pdo()->prepare('SELECT derivation_version, holiday_time_off_millihours, unworked_total_millihours, unworked_paid_millihours FROM payroll_jmhz_work_month_revisions WHERE supplier_id = ? AND employment_id = ?');
        $revision->execute([$this->supplierId, $person['employment_id']]);
        $values = $revision->fetch(\PDO::FETCH_ASSOC);
        self::assertSame('jmhz-work-month.v11', $values['derivation_version']);
        self::assertSame(8000, (int) $values['holiday_time_off_millihours']);
        self::assertSame(16000, (int) $values['unworked_total_millihours']);
        self::assertSame(16000, (int) $values['unworked_paid_millihours']);
        $this->pay($person, 4_200_000);
        $xml = $this->submission('paid-holiday-time-off');
        self::assertStringContainsString('<form:hodinyNeodpracCelkem>16.000</form:hodinyNeodpracCelkem>', $xml);
        self::assertStringContainsString('<form:hodinyNeodpracNahrada>16.000</form:hodinyNeodpracNahrada>', $xml);
        self::assertStringContainsString('<form:vylouceneDobyCelkem>0</form:vylouceneDobyCelkem>', $xml);
        self::assertStringNotContainsString('<form:omluvenaNepritomnost>1</form:omluvenaNepritomnost>', $xml);
        self::assertStringNotContainsString('holiday_time_off', $xml);
    }

    /** Již schválený placený titul; vznik a vypořádání nároku kryjí hodinové integrační testy. */
    private function seedPaidHolidayTimeOffForReporting(int $employmentId): void
    {
        $this->db->pdo()->prepare('INSERT INTO payroll_absences
            (supplier_id, employment_id, absence_type, date_from, date_to, timezone_name, compensation_policy, support_status, status, requested_by)
            VALUES (?, ?, "holiday_compensatory_time_off", "2026-07-24", "2026-07-24", "Europe/Prague", "hourly_claim", "supported", "approved", ?)')
            ->execute([$this->supplierId, $employmentId, $this->actors[0]]);
    }

    public function testManualPaidHolidayTimeOffKeepsUnknownDaysAndPassesJmhzXml(): void
    {
        $person = $this->hire('Jitka Sváteční', 'female', '1987-06-05');
        $this->ensureRegularCalendar($person['employment_id']);
        $this->seedPaidHolidayTimeOffForReporting($person['employment_id']);
        // Ruční souhrn vzniká jen u hodinových podmínek; měsíční mzda k němu
        // přijde pozdější změnou podmínek.
        $terms = $this->db->pdo()->prepare('SELECT remuneration_type, hourly_rate_minor, remuneration_basis_kind, remuneration_basis, monthly_gross_minor FROM payroll_employment_terms WHERE supplier_id = ? AND employment_id = ?');
        $terms->execute([$this->supplierId, $person['employment_id']]);
        $monthlyTerms = $terms->fetch(\PDO::FETCH_ASSOC);
        $updateTerms = $this->db->pdo()->prepare('UPDATE payroll_employment_terms SET remuneration_type = ?, hourly_rate_minor = ?, remuneration_basis_kind = ?, remuneration_basis = ?, monthly_gross_minor = ? WHERE supplier_id = ? AND employment_id = ?');
        $updateTerms->execute(['hourly', 20000, 'wage_statement', 'Syntetický výměr', null, $this->supplierId, $person['employment_id']]);
        $saved = $this->time->saveManualSummary($this->request('POST', '/api/payroll/time/months/2026-07/manual-summary')->withParsedBody([
            'employment_id' => $person['employment_id'], 'row_version' => $this->timeMonthRowVersion($person['employment_id'], self::PERIOD),
            'reason' => 'Syntetický doložený měsíční podklad', 'replace_source' => false,
            'segments' => [['date_from' => '2026-07-01', 'date_to' => '2026-07-31', 'worked_duration_units' => 528000,
                'overtime_duration_units' => 0, 'worked_days' => null]],
        ]), new Response(), ['period' => self::PERIOD]);
        self::assertSame(200, $saved->getStatusCode(), (string) $saved->getBody());
        $updateTerms->execute([...array_values($monthlyTerms), $this->supplierId, $person['employment_id']]);
        $item = $this->timeMonthItem($person['employment_id'], self::PERIOD);
        $preview = $item['jmhz_work_summary']['preview'];
        self::assertSame('jmhz-work-month.v12', $preview['derivation_version']);
        self::assertSame('8', $preview['suggestions']['holiday_time_off_hours']);
        $approval = $this->time->approve($this->request('POST', '/api/payroll/time/months/2026-07/approve')->withParsedBody([
            'employment_id' => $person['employment_id'], 'row_version' => $item['month']['row_version'],
            'jmhz_work_summary' => ['work_obstacles_occurred' => false] + $preview['suggestions']
                + ['source_snapshot_sha256' => $preview['source_snapshot_sha256']],
        ]), new Response(), ['period' => self::PERIOD]);
        self::assertSame(200, $approval->getStatusCode(), (string) $approval->getBody());
        $this->pay($person, 4_200_000);
        $xml = $this->submission('manual-paid-holiday-time-off');
        self::assertStringContainsString('<form:hodinyNeodpracCelkem>8.000</form:hodinyNeodpracCelkem>', $xml);
        self::assertStringContainsString('<form:hodinyNeodpracNahrada>8.000</form:hodinyNeodpracNahrada>', $xml);
        self::assertStringContainsString('<form:odpracovaneDny><form:dnyEvidencniStav>31</form:dnyEvidencniStav></form:odpracovaneDny>', $xml);
    }

    public function testSickLeaveBeyondEmployerCompensationWindow(): void
    {
        $person = $this->hire('Ivan Nemocný', 'male', '1982-11-02');
        $sick = self::dateRange('2026-07-06', '2026-07-31');
        $this->createApprovedAbsence(
            $person['employment_id'],
            'dpn',
            '2026-07-06',
            '2026-07-31',
            $person['average_id'],
            decisionExtra: [
                'first_day_fully_worked' => false,
                'insurance_eligibility_confirmed' => true,
                'conflicting_benefit_excluded' => true,
            ],
        );
        $this->approveMonth($person['employment_id'], self::workdays(self::PERIOD, $sick));
        $this->pay($person, 900_000);

        $xml = $this->submission('sick-leave');

        self::assertSame(1, substr_count($xml, '</formularOsoby>'));
        // Celá DPN je vyloučenou dobou; hodiny se dělí oknem náhrady § 192 ZP.
        self::assertStringContainsString('<form:docasNeschopnost>26</form:docasNeschopnost>', $xml);
        // Vyloučené dny § 18 odst. 7: 14 dnů v okně náhrady mzdy (10474),
        // 12 dnů nemocenského s potvrzeným nárokem (10475).
        self::assertStringContainsString(
            '<form:vyloucenePar18>26</form:vyloucenePar18><form:omluvenaNepritomnost>0</form:omluvenaNepritomnost>'
                . '<form:pracovniNeschopnost>14</form:pracovniNeschopnost><form:vyplaceniDavek>12</form:vyplaceniDavek>',
            $xml,
        );
        self::assertStringContainsString('<form:hodinyNeodpracNeschop>80.000</form:hodinyNeodpracNeschop>', $xml);
        self::assertStringContainsString('<form:hodinyNeodpracBezNahrady>80.000</form:hodinyNeodpracBezNahrady>', $xml);
        // Pokyny MPSV k 10276: hodiny DPN se neuvádějí. Nemoc s náhradou mzdy
        // je překážkou na straně zaměstnance (ZP část osmá, hlava I), 10471.
        self::assertStringNotContainsString('<form:hodinyNeodpracNahrada>', $xml);
        self::assertStringContainsString(
            '<form:prekazkyVPraci><form:prekazkaZamestnanec>80.000</form:prekazkaZamestnanec></form:prekazkyVPraci>',
            $xml,
        );
        // Pracovní souhrn, ze kterého sleva § 7a ZPSZ počítá hodiny s náhradou
        // mzdy, nemoc v okně náhrady dál nese: převod na 10276/10471 je jen
        // v hlášení a výpočet slevy se nemění.
        $stmt = $this->db->pdo()->prepare(
            'SELECT unworked_paid_millihours, dpn_with_employer_compensation_millihours,
                    employee_obstacle_paid_millihours, work_obstacles_occurred
               FROM payroll_jmhz_work_month_revisions
              WHERE supplier_id = ? AND employment_id = ?
              ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([$this->supplierId, $person['employment_id']]);
        self::assertSame(
            [
                'unworked_paid_millihours' => 80_000,
                'dpn_with_employer_compensation_millihours' => 80_000,
                'employee_obstacle_paid_millihours' => null,
                'work_obstacles_occurred' => 0,
            ],
            array_map(
                static fn (mixed $value): ?int => $value === null ? null : (int) $value,
                $stmt->fetch(\PDO::FETCH_ASSOC) ?: [],
            ),
        );
        // § 3 odst. 9 písm. b) zák. 592/1992: minimum se krátí o 26 dnů DPN
        // na 3 613 Kč, základ 9 000 Kč ho převyšuje, takže doplatek nevzniká:
        // 9 % a 4,5 % z 9 000 Kč.
        self::assertStringContainsString(
            '<form:zdravPojZamestnavatel><form:zdravotniPojisteni>810</form:zdravotniPojisteni></form:zdravPojZamestnavatel>'
                . '<form:zdravPojZamestnanec><form:zdravotniPojisteni>405</form:zdravotniPojisteni></form:zdravPojZamestnanec>',
            $xml,
        );
    }

    public function testPreBirthMaternityForTheWholeMonth(): void
    {
        $person = $this->hire('Jana Mateřská', 'female', '1993-03-08');
        $this->createApprovedAbsence(
            $person['employment_id'],
            'ppm',
            '2026-07-01',
            '2026-12-31',
            extra: ['expected_childbirth_date' => '2026-08-20'],
        );
        $this->approveMonth($person['employment_id'], []);

        $xml = $this->submission('maternity');

        self::assertSame(1, substr_count($xml, '</formularOsoby>'));
        // PPM před porodem je omluvný důvod: dobou pojištění zůstává celý
        // měsíc a celý je vyloučenou dobou 10359.
        self::assertStringContainsString('<form:pocetDnu>31</form:pocetDnu>', $xml);
        self::assertStringContainsString('<form:penezitaPomocMaterstvi>31</form:penezitaPomocMaterstvi>', $xml);
        self::assertStringContainsString('<form:vylouceneDobyCelkem>31</form:vylouceneDobyCelkem>', $xml);
        self::assertStringNotContainsString('<form:osvobozenoCelkem>', $xml);
        // Na mateřské není zaměstnankyně v evidenčním stavu (10265 = 0) a bez
        // práce i příjmu jde o řádný formulář s nulovými hodnotami: fond
        // 10259 až 10261 je 0 (Pravidla podání 1.4.6, str. 16-17).
        self::assertStringContainsString('<form:dnyEvidencniStav>0</form:dnyEvidencniStav>', $xml);
        self::assertStringContainsString('<form:stanovenyFond>0.000</form:stanovenyFond>', $xml);
        self::assertStringContainsString('<form:sjednanyFond>0.000</form:sjednanyFond>', $xml);
        self::assertStringContainsString('<form:stanovenaTydenniDoba>0.00</form:stanovenaTydenniDoba>', $xml);
        // Za příjemkyni PPM platí pojistné stát (§ 7 odst. 1 písm. d) zák.
        // 48/1997), minimum se po celý měsíc nepoužije: bez doplatku.
        self::assertStringContainsString(
            '<form:zdravPojZamestnavatel><form:zdravotniPojisteni>0</form:zdravotniPojisteni></form:zdravPojZamestnavatel>'
                . '<form:zdravPojZamestnanec><form:zdravotniPojisteni>0</form:zdravotniPojisteni></form:zdravPojZamestnanec>',
            $xml,
        );
    }

    public function testWorkingPensionerDiscount(): void
    {
        $person = $this->hire('Karel Důchodce', 'male', '1958-06-21', socialDiscountStatus: 'verified');
        $this->approveMonth($person['employment_id'], self::workdays(self::PERIOD));
        $this->pay($person, 3_000_000);

        $xml = $this->submission('pensioner');

        // 6,5 % z 30 000 Kč = 1 950 Kč (§ 7e zák. 589/1992).
        self::assertStringContainsString('<form:slevaZamestnanceEvidovana>true</form:slevaZamestnanceEvidovana>', $xml);
        self::assertStringContainsString('<form:vyseSlevy>1950</form:vyseSlevy>', $xml);
        // Poživatel starobního důchodu: údaje třídy ELDP se nehlásí, jen
        // pojištění od–do a 10356 = 0 (metodika MPSV/ČSSZ). Vyměřovací základ
        // a pojistné zůstávají.
        self::assertStringContainsString(
            '<form:eldpSeznam><form:eldp><form:pocetDnu>0</form:pocetDnu></form:eldp></form:eldpSeznam>',
            $xml,
        );
        self::assertStringNotContainsString('<form:kod>', $xml);
        self::assertStringContainsString('<form:castkaOdvodPojistneho>30000</form:castkaOdvodPojistneho>', $xml);
    }

    /**
     * Pracující důchodce v pracovní neschopnosti: sekce bez kódu ELDP, ale
     * vyloučené dny § 18 odst. 7 nese dál (nemocensky pojištěný zůstává).
     */
    public function testWorkingPensionerOnSickLeaveKeepsSection18Days(): void
    {
        $person = $this->hire('Petr Důchodce', 'male', '1957-03-11', socialDiscountStatus: 'verified');
        $sick = self::dateRange('2026-07-13', '2026-07-24');
        $this->createApprovedAbsence(
            $person['employment_id'],
            'dpn',
            '2026-07-13',
            '2026-07-24',
            $person['average_id'],
            decisionExtra: [
                'first_day_fully_worked' => false,
                'insurance_eligibility_confirmed' => true,
                'conflicting_benefit_excluded' => true,
            ],
        );
        $this->approveMonth($person['employment_id'], self::workdays(self::PERIOD, $sick));
        $this->pay($person, 2_000_000);

        $xml = $this->submission('pensioner-sick');

        self::assertStringContainsString(
            '<form:eldp><form:pocetDnu>0</form:pocetDnu><form:vylouceneDny>'
                . '<form:vyloucenePar18>12</form:vyloucenePar18><form:omluvenaNepritomnost>0</form:omluvenaNepritomnost>'
                . '<form:pracovniNeschopnost>12</form:pracovniNeschopnost><form:vyplaceniDavek>0</form:vyplaceniDavek>'
                . '</form:vylouceneDny></form:eldp>',
            $xml,
        );
        self::assertStringNotContainsString('<form:vylouceneDobyCelkem>', $xml);
    }

    /**
     * Měsíc porodu bez příjmu (PPM od června, porod 15. 7.): tvar přijatý ČSSZ
     * v hlášení jiného systému — celý měsíc je dobou pojištění (10356 = 31),
     * vyloučenou dobou 10357 = 10359 dny před porodem (14) a celý měsíc
     * vyloučenými dny s vyplacenou dávkou (10475 = 31).
     */
    public function testChildbirthMonthWithoutIncome(): void
    {
        $person = $this->hire('Věra Porodní', 'female', '1994-05-05');
        $this->createApprovedAbsence(
            $person['employment_id'],
            'ppm',
            '2026-06-01',
            '2026-12-31',
            extra: ['expected_childbirth_date' => '2026-07-20', 'childbirth_date' => '2026-07-15'],
        );
        $this->approveMonth($person['employment_id'], []);

        $xml = $this->submission('childbirth-month');

        self::assertStringContainsString('<form:kod>1++</form:kod>', $xml);
        self::assertStringContainsString('<form:pocetDnu>31</form:pocetDnu>', $xml);
        self::assertStringContainsString(
            '<form:vylouceneDobyCelkem>14</form:vylouceneDobyCelkem><form:docasNeschopnost>0</form:docasNeschopnost>'
                . '<form:penezitaPomocMaterstvi>14</form:penezitaPomocMaterstvi>',
            $xml,
        );
        self::assertStringContainsString(
            '<form:vyloucenePar18>31</form:vyloucenePar18><form:omluvenaNepritomnost>0</form:omluvenaNepritomnost>'
                . '<form:pracovniNeschopnost>0</form:pracovniNeschopnost><form:vyplaceniDavek>31</form:vyplaceniDavek>',
            $xml,
        );
    }

    public function testChildClaimedByOtherCaregiverAndOwnSecondChild(): void
    {
        $person = $this->hire('Lucie Rodičovská', 'female', '1987-10-10');
        $first = $this->createChild($person['employee_id'], 'Syntetické Dítě Starší', '2016-02-02', 1);
        $this->claimChild($person['employee_id'], $first, 1, [
            'credit_status' => 'claimed_by_other',
            'other_claimant_excluded' => false,
            'other_household_caregiver_status' => 'present',
            'other_caregiver_given_name' => 'Syntetický',
            'other_caregiver_family_name' => 'Poplatník',
            'other_caregiver_birth_date' => '1980-01-01',
        ]);
        $second = $this->createChild($person['employee_id'], 'Syntetické Dítě Mladší', '2020-06-06', 2);
        $this->claimChild($person['employee_id'], $second, 2);
        $this->approveMonth($person['employment_id'], self::workdays(self::PERIOD));
        $this->pay($person, 4_800_000);

        $xml = $this->submission('child-n');

        // Dítě uplatňované jinou osobou má pořadí „N“, vlastní dítě pořadí 2
        // a sazbu druhého dítěte (1 860 Kč v 2026).
        self::assertStringContainsString('<form:vyzivujeJinaOsoba>true</form:vyzivujeJinaOsoba>', $xml);
        self::assertStringContainsString('<form:poradi>N</form:poradi>', $xml);
        self::assertStringContainsString('<form:poradi>2</form:poradi>', $xml);
        self::assertStringContainsString('<form:slevaDite>1860</form:slevaDite>', $xml);
    }

    public function testAgreementWithWithholdingTax(): void
    {
        $person = $this->hire(
            'Marek Srážka',
            'male',
            '2001-12-24',
            employmentType: 'dpp',
            relationType: 'dpp',
            weeklyHours: 10,
            workload: 2_500,
            taxDeclarationSigned: false,
        );
        $this->approveMonth($person['employment_id'], ['2026-07-04', '2026-07-11', '2026-07-18'], dailyMinutes: 240);
        $this->pay($person, 600_000);

        $xml = $this->submission('dpp-withholding');

        // DPP do 11 500 Kč bez prohlášení: srážková daň 15 %, bez účasti na
        // pojištění, týdenní doba „99“ (pokyny MPSV k 10261).
        self::assertStringContainsString(
            '<form:zvlastniSazbaDane><form:zakladDane>6000</form:zakladDane><form:srazenaDan>900</form:srazenaDan></form:zvlastniSazbaDane>',
            $xml,
        );
        self::assertStringContainsString('<form:stanovenaTydenniDoba>99.00</form:stanovenaTydenniDoba>', $xml);
        self::assertStringContainsString('<form:eldp><form:pocetDnu>0</form:pocetDnu></form:eldp>', $xml);
    }

    /**
     * „Jeden zaměstnanec nesmí zablokovat hlášení za ostatní."
     *
     * Tři zaměstnanci, jednomu chybí schválený průměrný výdělek. Účetní ho
     * v testu hlášení odloží, řádné hlášení se dvěma formuláři projde XSD
     * i katalogem kontrol a zmrazí se. Pojistná část je dál za všechny tři;
     * nesoulad se součtem formulářů hlásí jen propustné kontroly. Po doplnění
     * průměru se vztah pošle opravným hlášením jako chybějící formulář.
     */
    public function testBlockedEmployeeIsDeferredAndCompletedByCorrection(): void
    {
        $first = $this->hire('Adam Včasný', 'male', '1980-02-02');
        $second = $this->hire('Běla Včasná', 'female', '1985-03-03');
        $late = $this->hire('Cyril Opožděný', 'male', '1990-04-04', withAverage: false);
        foreach ([$first, $second, $late] as $person) {
            $this->approveMonth($person['employment_id'], self::workdays(self::PERIOD));
            $this->pay($person, 4_000_000);
        }
        $run = $this->runPayrollMonth(self::PERIOD_START, self::PAYDAY, $this->officeId, 'scenario-deferral');
        self::assertSame([], $run['blockers'], 'Zaseknutí: výpočet mzdy. ' . CanonicalJson::encode($run['blockers']));
        self::assertSame([], $run['warnings'], 'Zaseknutí: varování běhu. ' . CanonicalJson::encode($run['warnings']));
        self::assertNotNull($run['approved']);
        $revisionId = (int) $run['approved']->revision['id'];

        $preparation = $this->prepareJmhz($revisionId, 'scenario-deferral');
        self::assertSame(201, $preparation['status'], CanonicalJson::encode($preparation['body']));
        $preparationId = (int) $preparation['body']['id'];
        $blocked = $this->dryRunJmhz($preparationId, $this->officeId);
        self::assertSame(200, $blocked['status'], CanonicalJson::encode($blocked['body']));
        self::assertSame('blocked', $blocked['body']['status']);
        foreach ($blocked['body']['blockers'] as $blocker) {
            self::assertTrue(
                $blocker['deferrable']
                    && (($blocker['entity_type'] === 'employment' && $blocker['entity_id'] === $late['employment_id'])
                        || ($blocker['entity_type'] === 'person' && $blocker['entity_id'] === $late['employee_id'])),
                'Blokovat smí jen vztah bez průměru: ' . CanonicalJson::encode($blocker),
            );
            self::assertNotSame('', $blocker['reason']);
            self::assertNotSame('support', $blocker['remediation']['kind']);
        }
        self::assertContains(
            'jmhz_average_hourly_earning_missing',
            array_column($blocked['body']['blockers'], 'code'),
        );

        $deferred = $this->deferJmhzEmployment(
            $preparationId,
            $late['employment_id'],
            $this->officeId,
            'Průměr doplní mzdová účetní, vztah se pošle opravou.',
        );
        self::assertSame(201, $deferred['status'], CanonicalJson::encode($deferred['body']));
        self::assertSame([$late['employment_id']], $deferred['body']['employment_ids']);
        $replayed = $this->deferJmhzEmployment(
            $preparationId,
            $late['employment_id'],
            $this->officeId,
            'Průměr doplní mzdová účetní, vztah se pošle opravou.',
        );
        self::assertSame(200, $replayed['status'], 'Opakované odložení je idempotentní.');

        $tested = $this->dryRunJmhz($preparationId, $this->officeId);
        self::assertSame(
            'dry_run_valid',
            $tested['body']['status'],
            'Zaseknutí: XSD nebo kontroly. ' . CanonicalJson::encode($tested['body']['controls'] ?? $tested['body']),
        );
        $xml = (string) preg_replace('/>\s+</', '><', (string) $tested['body']['xml']);
        self::assertSame(2, substr_count($xml, '</formularOsoby>'));
        self::assertSame([$late['employment_id']], $tested['body']['deferred']['employment_ids']);
        self::assertContains(12, $tested['body']['deferred']['expected_warning_control_ids']);
        self::assertSame(
            ['jmhz_average_hourly_earning_missing'],
            array_values(array_unique(array_column($tested['body']['deferred']['blockers'], 'code'))),
        );

        $frozen = $this->freezeJmhzSubmission($preparationId, $this->officeId);
        self::assertSame(201, $frozen['status'], CanonicalJson::encode($frozen['body']));
        $regularId = (int) $frozen['body']['submission_id'];
        $listed = $this->listJmhzDeferrals($revisionId);
        self::assertSame(200, $listed['status']);
        self::assertSame('omitted', $listed['body']['deferrals'][0]['state']);
        self::assertSame($regularId, $listed['body']['deferrals'][0]['regular_submission_id']);
        self::assertFalse($listed['body']['deferrals'][0]['can_revoke']);
        self::assertSame(1, $listed['body']['open_count']);

        $this->acceptJmhzSubmission($regularId, 'partially_accepted');
        $listed = $this->listJmhzDeferrals($revisionId);
        self::assertSame('to_complete', $listed['body']['deferrals'][0]['state']);
        self::assertTrue($listed['body']['deferrals'][0]['can_complete']);

        // Náprava: průměr se doplní a běh se opraví, protože průměr je
        // zmrazený ve vstupu revize.
        $this->createApprovedAverage($late['employment_id'], 3);
        $corrected = $this->correctPayrollRun(
            $run['approved']->run,
            'scenario-deferral-fix',
            'Doplněn průměrný výdělek odloženého vztahu.',
        );
        self::assertSame('approved', $corrected->run['status']);
        $completed = $this->completeJmhzDeferral((int) $listed['body']['deferrals'][0]['id']);
        self::assertSame(201, $completed['status'], CanonicalJson::encode($completed['body']));
        self::assertSame('correction', $completed['body']['submission_kind']);
        self::assertSame($regularId, $completed['body']['corrects_submission_id']);
        $frozenReader = $this->container->get(JmhzFrozenPayloadReader::class);
        self::assertInstanceOf(JmhzFrozenPayloadReader::class, $frozenReader);
        $correction = (string) preg_replace(
            '/>\s+</',
            '><',
            $frozenReader->bytes($this->supplierId, 'test', (int) $completed['body']['submission_id']),
        );
        self::assertStringContainsString('<typPodani>O</typPodani>', $correction);
        self::assertSame(1, substr_count($correction, '</formularOsoby>'));
        self::assertStringContainsString('<typFormulare>R</typFormulare>', $correction);
        self::assertStringContainsString(
            '<form:idPpv>' . self::syntheticPpv($late['sequence']) . '</form:idPpv>',
            $correction,
        );
        self::assertStringContainsString('<pvpoj:PVPOJ>', $correction);
        $listed = $this->listJmhzDeferrals($revisionId);
        self::assertSame('completing', $listed['body']['deferrals'][0]['state']);
        self::assertSame(
            (int) $completed['body']['submission_id'],
            $listed['body']['deferrals'][0]['correction_submission_id'],
        );
        // Dokud ČSSZ opravu nepřijme, povinnost trvá.
        self::assertSame(1, $listed['body']['open_count']);
    }

    /**
     * Osoba vyřazená z mzdového běhu: schválená revize ji nemá, příprava JMHZ
     * ji sama odloží s důvodem vyřazení, řádné hlášení za ostatní se zmrazí
     * a po opravné revizi s osobou ji doplní „Doplnit všechny odložené".
     */
    public function testRunExcludedPersonIsDeferredFromRegularAndCompletedAfterCorrection(): void
    {
        $first = $this->hire('Adam Včasný', 'male', '1980-02-02');
        $second = $this->hire('Běla Včasná', 'female', '1985-03-03');
        $excluded = $this->hire('Cyril Vyřazený', 'male', '1990-04-04');
        foreach ([$first, $second, $excluded] as $person) {
            $this->approveMonth($person['employment_id'], self::workdays(self::PERIOD));
            $this->pay($person, 4_000_000);
        }
        $run = $this->runs->createRun($this->supplierId, self::PERIOD_START, self::PAYDAY, $this->officeId, $this->actors[0]);
        $runId = (int) $run['id'];
        $locked = $this->runs->lockInputs($this->supplierId, $runId, (int) $run['row_version'], 'exclusion-lock', $this->actors[0]);
        $out = $this->runs->excludeEmployee($this->supplierId, $runId, (int) $locked->run['row_version'], 'exclusion-exclude', $this->actors[0], $excluded['employee_id'], 'Chybí podklady k nemoci, doplatek opravou.');
        $calculated = $this->runs->calculate($this->supplierId, $runId, (int) $out->run['row_version'], 'exclusion-calc', $this->actors[0]);
        self::assertSame([], $this->blockingValidations((int) $calculated->revision['id']));
        $reviewed = $this->runs->review($this->supplierId, $runId, (int) $calculated->run['row_version'], 'exclusion-review', $this->actors[0]);
        $approved = $this->runs->approve($this->supplierId, $runId, (int) $reviewed->run['row_version'], 'exclusion-approve', $this->actors[0]);
        $revisionId = (int) $approved->revision['id'];

        $preparation = $this->prepareJmhz($revisionId, 'exclusion');
        self::assertSame(201, $preparation['status'], CanonicalJson::encode($preparation['body']));
        $preparationId = (int) $preparation['body']['id'];
        $listed = $this->listJmhzDeferrals($revisionId);
        self::assertSame(200, $listed['status']);
        self::assertCount(1, $listed['body']['deferrals']);
        $deferral = $listed['body']['deferrals'][0];
        self::assertSame($excluded['employment_id'], $deferral['employment_id']);
        self::assertSame('pending', $deferral['state']);
        self::assertSame('Vyřazena z mzdového běhu: Chybí podklady k nemoci, doplatek opravou.', $deferral['reason']);
        self::assertSame(['jmhz_payroll_run_excluded'], $deferral['blocker_codes']);
        $replayed = $this->prepareJmhz($revisionId, 'exclusion-again');
        self::assertContains($replayed['status'], [200, 201]);
        self::assertCount(1, $this->listJmhzDeferrals($revisionId)['body']['deferrals'], 'Opakovaná příprava odložení nezdvojí.');

        $tested = $this->dryRunJmhz($preparationId, $this->officeId);
        self::assertSame('dry_run_valid', $tested['body']['status'], CanonicalJson::encode($tested['body']['controls'] ?? $tested['body']));
        self::assertSame([$excluded['employment_id']], $tested['body']['deferred']['employment_ids']);
        $xml = (string) preg_replace('/>\s+</', '><', (string) $tested['body']['xml']);
        self::assertSame(2, substr_count($xml, '</formularOsoby>'));

        $frozen = $this->freezeJmhzSubmission($preparationId, $this->officeId);
        self::assertSame(201, $frozen['status'], CanonicalJson::encode($frozen['body']));
        $regularId = (int) $frozen['body']['submission_id'];
        $listed = $this->listJmhzDeferrals($revisionId);
        self::assertSame('omitted', $listed['body']['deferrals'][0]['state']);
        self::assertSame($regularId, $listed['body']['deferrals'][0]['regular_submission_id']);
        $this->acceptJmhzSubmission($regularId, 'partially_accepted');

        $corrected = $this->correctPayrollRun($approved->run, 'exclusion-fix', 'Doplatek osoby vyřazené z běhu.');
        self::assertSame('approved', $corrected->run['status']);
        self::assertSame(1, (int) $this->scalar(
            'SELECT COUNT(*) FROM payroll_run_persons WHERE supplier_id = ? AND revision_id = ? AND employee_id = ?',
            [$this->supplierId, (int) $corrected->revision['id'], $excluded['employee_id']],
        ));
        self::assertSame(1, $this->listJmhzDeferrals($revisionId)['body']['completable_count']);

        $completed = $this->completeAllJmhzDeferrals($revisionId);
        self::assertSame(201, $completed['status'], CanonicalJson::encode($completed['body']));
        self::assertSame([$excluded['employment_id']], $completed['body']['completed_employment_ids']);
        $frozenReader = $this->container->get(JmhzFrozenPayloadReader::class);
        self::assertInstanceOf(JmhzFrozenPayloadReader::class, $frozenReader);
        $correction = (string) preg_replace(
            '/>\s+</',
            '><',
            $frozenReader->bytes($this->supplierId, 'test', (int) $completed['body']['submissions'][0]['submission_id']),
        );
        self::assertStringContainsString('<typPodani>O</typPodani>', $correction);
        self::assertSame(1, substr_count($correction, '</formularOsoby>'));
        self::assertStringContainsString('<form:idPpv>' . self::syntheticPpv($excluded['sequence']) . '</form:idPpv>', $correction);
        $newPreparation = $this->prepareJmhz((int) $corrected->revision['id'], 'exclusion-after-fix');
        self::assertContains($newPreparation['status'], [200, 201]);
        self::assertSame(0, (int) $this->scalar(
            'SELECT COUNT(*) FROM payroll_jmhz_deferrals WHERE supplier_id = ? AND source_revision_id = ?',
            [$this->supplierId, (int) $corrected->revision['id']],
        ), 'Opravná revize osobu obsahuje, nová příprava ji neodkládá.');
    }

    /**
     * Audit #2: zmrazení v ostrém provozu zastaví dva vztahy bez průměru.
     * Chyba nabídne odložení všech dotčených; jeden důvod je odloží oba
     * a řádné hlášení za zbytek se zmrazí.
     */
    public function testFreezeBlockerOffersBulkDeferralOfAllAffectedInProduction(): void
    {
        $first = $this->hire('Adam Včasný', 'male', '1980-02-02');
        $late = $this->hire('Cyril Opožděný', 'male', '1990-04-04', withAverage: false);
        $later = $this->hire('Dana Opožděná', 'female', '1991-05-05', withAverage: false);
        foreach ([$first, $late, $later] as $person) {
            $this->approveMonth($person['employment_id'], self::workdays(self::PERIOD));
            $this->pay($person, 4_000_000);
        }
        $run = $this->runPayrollMonth(self::PERIOD_START, self::PAYDAY, $this->officeId, 'bulk-deferral');
        self::assertNotNull($run['approved']);
        $revisionId = (int) $run['approved']->revision['id'];
        $preparation = $this->prepareJmhz($revisionId, 'bulk-deferral', 'production');
        self::assertSame(201, $preparation['status'], CanonicalJson::encode($preparation['body']));
        $preparationId = (int) $preparation['body']['id'];

        $blocked = $this->freezeJmhzSubmission($preparationId, $this->officeId, 'production');
        self::assertSame(409, $blocked['status']);
        $deferral = $blocked['body']['error']['details']['deferral'] ?? null;
        self::assertIsArray($deferral, CanonicalJson::encode($blocked['body']));
        self::assertSame($preparationId, $deferral['preparation_id']);
        self::assertSame('production', $deferral['environment']);
        self::assertSame(2, $deferral['count']);
        self::assertNull($deferral['employment_ids']);

        $deferred = $this->bulkDeferJmhz($preparationId, $this->officeId, 'Průměr doplníme, pošle se opravou.', 'production');
        self::assertSame(201, $deferred['status'], CanonicalJson::encode($deferred['body']));
        self::assertSame(
            [$late['employment_id'], $later['employment_id']],
            $deferred['body']['employment_ids'],
        );
        self::assertCount(2, $deferred['body']['people']);
        $reasons = $this->scalar(
            'SELECT COUNT(DISTINCT reason) FROM payroll_jmhz_deferrals WHERE supplier_id = ? AND source_revision_id = ?',
            [$this->supplierId, $revisionId],
        );
        self::assertSame(1, (int) $reasons);

        $frozen = $this->freezeJmhzSubmission($preparationId, $this->officeId, 'production');
        self::assertSame(201, $frozen['status'], CanonicalJson::encode($frozen['body']));

        $again = $this->bulkDeferJmhz($preparationId, $this->officeId, 'Po zmrazení už nejde.', 'production');
        self::assertSame(422, $again['status']);
        self::assertSame('jmhz_deferral_regular_frozen', $again['body']['error']['code']);
    }

    /**
     * Audit #15: odložení z revize, kterou řádné hlášení nepoužilo, se po
     * opravě běhu převezme do nové revize, pokud vztah dál nese nález. Dvě
     * odložené osoby pak doplní jedno opravné hlášení.
     */
    public function testDeferralCarriesOverToNewRevisionAndAllAreCompletedByOneCorrection(): void
    {
        $first = $this->hire('Adam Včasný', 'male', '1980-02-02');
        $late = $this->hire('Cyril Opožděný', 'male', '1990-04-04', withAverage: false);
        $later = $this->hire('Dana Opožděná', 'female', '1991-05-05', withAverage: false);
        foreach ([$first, $late, $later] as $person) {
            $this->approveMonth($person['employment_id'], self::workdays(self::PERIOD));
            $this->pay($person, 4_000_000);
        }
        $run = $this->runPayrollMonth(self::PERIOD_START, self::PAYDAY, $this->officeId, 'carry-deferral');
        self::assertNotNull($run['approved']);
        $firstRevisionId = (int) $run['approved']->revision['id'];
        $preparation = $this->prepareJmhz($firstRevisionId, 'carry-deferral');
        $deferred = $this->bulkDeferJmhz(
            (int) $preparation['body']['id'],
            $this->officeId,
            'Průměr doplníme, pošle se opravou.',
        );
        self::assertSame(201, $deferred['status'], CanonicalJson::encode($deferred['body']));

        $corrected = $this->correctPayrollRun(
            $run['approved']->run,
            'carry-deferral-fix',
            'Oprava běhu před podáním hlášení.',
        );
        $revisionId = (int) $corrected->revision['id'];
        self::assertNotSame($firstRevisionId, $revisionId);
        $listed = $this->listJmhzDeferrals($revisionId);
        self::assertSame(2, $listed['body']['carry_over_count']);

        $preparation = $this->prepareJmhz($revisionId, 'carry-deferral-2');
        self::assertSame(201, $preparation['status'], CanonicalJson::encode($preparation['body']));
        $preparationId = (int) $preparation['body']['id'];
        $carried = $this->carryOverJmhzDeferrals($preparationId, $this->officeId);
        self::assertSame(201, $carried['status'], CanonicalJson::encode($carried['body']));
        self::assertSame([$late['employment_id'], $later['employment_id']], $carried['body']['employment_ids']);
        $reason = $this->scalar(
            'SELECT reason FROM payroll_jmhz_deferrals WHERE supplier_id = ? AND source_revision_id = ? LIMIT 1',
            [$this->supplierId, $revisionId],
        );
        self::assertStringStartsWith('Převzato z revize', (string) $reason);
        self::assertSame(0, $this->listJmhzDeferrals($revisionId)['body']['carry_over_count']);
        $replayed = $this->carryOverJmhzDeferrals($preparationId, $this->officeId);
        self::assertSame(200, $replayed['status']);
        self::assertFalse($replayed['body']['created']);

        $frozen = $this->freezeJmhzSubmission($preparationId, $this->officeId);
        self::assertSame(201, $frozen['status'], CanonicalJson::encode($frozen['body']));
        $regularId = (int) $frozen['body']['submission_id'];
        $this->acceptJmhzSubmission($regularId, 'partially_accepted');

        $this->createApprovedAverage($late['employment_id'], 3);
        $this->createApprovedAverage($later['employment_id'], 3);
        $fixed = $this->correctPayrollRun(
            $corrected->run,
            'carry-deferral-complete',
            'Doplněny průměrné výdělky odložených vztahů.',
        );
        self::assertSame('approved', $fixed->run['status']);
        self::assertSame(2, $this->listJmhzDeferrals($revisionId)['body']['completable_count']);

        $completed = $this->completeAllJmhzDeferrals($revisionId);
        self::assertSame(201, $completed['status'], CanonicalJson::encode($completed['body']));
        self::assertCount(1, $completed['body']['submissions']);
        self::assertSame([$late['employment_id'], $later['employment_id']], $completed['body']['completed_employment_ids']);
        self::assertSame([], $completed['body']['still_blocked_employment_ids']);
        $frozenReader = $this->container->get(JmhzFrozenPayloadReader::class);
        self::assertInstanceOf(JmhzFrozenPayloadReader::class, $frozenReader);
        $correction = (string) preg_replace(
            '/>\s+</',
            '><',
            $frozenReader->bytes($this->supplierId, 'test', (int) $completed['body']['submissions'][0]['submission_id']),
        );
        self::assertSame(2, substr_count($correction, '</formularOsoby>'));
        $listed = $this->listJmhzDeferrals($revisionId);
        self::assertSame(0, $listed['body']['completable_count']);
    }

    /**
     * Audit #3: odhláška A2 po opravné revizi. Vztah, kterému oprava nic
     * nezměnila, opravné JMHZ nepotřebuje; u změněného se počítá i řádné
     * hlášení podané z opravné revize.
     */
    public function testA2EvidenceSkipsUnchangedRelationAndCountsRegularReportFromCorrection(): void
    {
        $first = $this->hire('Adam Včasný', 'male', '1980-02-02');
        $late = $this->hire('Cyril Opožděný', 'male', '1990-04-04', withAverage: false);
        foreach ([$first, $late] as $person) {
            $this->approveMonth($person['employment_id'], self::workdays(self::PERIOD));
            $this->pay($person, 4_000_000);
        }
        $run = $this->runPayrollMonth(self::PERIOD_START, self::PAYDAY, $this->officeId, 'a2-evidence');
        self::assertNotNull($run['approved']);
        $this->createApprovedAverage($late['employment_id'], 3);
        $corrected = $this->correctPayrollRun($run['approved']->run, 'a2-evidence-fix', 'Doplněn průměr.');
        $revisionId = (int) $corrected->revision['id'];
        $this->db->pdo()->prepare(
            'UPDATE payroll_run_employments SET result_hash = SHA2("zmeneny-vysledek", 256)
              WHERE supplier_id = ? AND revision_id = ? AND employment_id = ?',
        )->execute([$this->supplierId, $revisionId, $late['employment_id']]);
        $evidence = $this->container->get(PayrollRegistrationA2EvidenceRepository::class);
        self::assertInstanceOf(PayrollRegistrationA2EvidenceRepository::class, $evidence);

        self::assertSame(
            [],
            $evidence->correctiveMonths($this->supplierId, 'test', $first['employment_id'], '2026-12-31', 'PPV-FIRST'),
            'Vztah beze změny opravné JMHZ nepotřebuje.',
        );
        $months = $evidence->correctiveMonths($this->supplierId, 'test', $late['employment_id'], '2026-12-31', 'PPV-LATE');
        self::assertCount(1, $months);
        self::assertSame('missing', $months[0]['decision']);

        $preparation = $this->prepareJmhz($revisionId, 'a2-evidence');
        $frozen = $this->freezeJmhzSubmission((int) $preparation['body']['id'], $this->officeId);
        self::assertSame(201, $frozen['status'], CanonicalJson::encode($frozen['body']));
        $months = $evidence->correctiveMonths($this->supplierId, 'test', $late['employment_id'], '2026-12-31', 'PPV-LATE');
        self::assertSame((int) $frozen['body']['submission_id'], $months[0]['submission_id']);
        self::assertSame('pending', $months[0]['decision']);

        $this->acceptJmhzSubmission((int) $frozen['body']['submission_id']);
        $corrections = $this->container->get(JmhzContentCorrectionSubmissionService::class);
        self::assertInstanceOf(JmhzContentCorrectionSubmissionService::class, $corrections);
        $candidates = $corrections->preparationCandidates(
            $this->supplierId,
            'test',
            (int) $frozen['body']['submission_id'],
        );
        self::assertSame($revisionId, $candidates['current_revision_id'], 'Audit #5: prázdný stav ví, z jaké revize připravit.');
    }

    /**
     * Osoba s úplnou evidencí pro JMHZ, zveřejněnými směnami na pracovní dny
     * měsíce a schváleným průměrem za 3. čtvrtletí.
     *
     * @return array{employee_id:int,employment_id:int,name:string,average_id:?int,sequence:int}
     */
    private function hire(
        string $name,
        string $sex,
        string $birthDate,
        string $employmentType = 'hpp',
        string $relationType = 'employment',
        int $weeklyHours = 40,
        int $workload = 10_000,
        bool $taxDeclarationSigned = true,
        string $taxRegime = 'advance',
        string $socialDiscountStatus = 'not_claimed',
        string $healthTopUpResponsibility = 'employer_obstacle_verified',
        bool $withAverage = true,
        bool $publishShifts = true,
    ): array {
        $sequence = ++$this->sequence;
        $person = $this->createEmployment(
            $this->officeId,
            $name,
            $sequence,
            $employmentType,
            $relationType,
            $weeklyHours,
            $workload,
            $taxDeclarationSigned,
            self::PERIOD_START,
            taxRegime: $taxRegime,
            socialDiscountStatus: $socialDiscountStatus,
            healthTopUpResponsibility: $healthTopUpResponsibility,
        );
        [$firstName, $lastName] = explode(' ', $name, 2);
        $this->completeJmhzEmployment($person, identity: [
            'first_name' => $firstName,
            'last_name' => $lastName,
            'birth_date' => $birthDate,
            'sex' => $sex,
            'birth_number' => self::syntheticBirthNumber($birthDate, $sex, $sequence),
        ]);
        $this->assignJmhzIdentity($person, self::syntheticOic($sequence), self::syntheticPpv($sequence));
        if ($publishShifts) {
            $this->publishShifts($person['employment_id'], self::workdays(self::PERIOD));
        }
        $average = $withAverage ? $this->createApprovedAverage($person['employment_id'], 3) : null;

        return $person + [
            'average_id' => $average === null ? null : (int) $average['id'],
            'sequence' => $sequence,
        ];
    }

    /**
     * Další vztah téže osoby (souběh).
     *
     * @param array{employee_id:int,employment_id:int,name:string} $person
     * @return array{employee_id:int,employment_id:int,name:string}
     */
    private function hireAgreement(array $person, string $relationType): array
    {
        $sequence = ++$this->sequence;
        $agreement = $this->createEmployment(
            $this->officeId,
            $person['name'],
            $sequence,
            $relationType,
            $relationType,
            10,
            2_500,
            true,
            self::PERIOD_START,
            existingEmployeeId: $person['employee_id'],
        );
        $this->completeJmhzEmployment($agreement, withIdentity: false);
        $this->assignJmhzIdentity($agreement, null, self::syntheticPpv($sequence));
        $this->createApprovedAverage($agreement['employment_id'], 3);

        return $agreement;
    }

    private static function syntheticPpv(int $sequence): string
    {
        return sprintf('2%020d', $sequence);
    }

    /** @param list<string> $workedDates */
    private function approveMonth(int $employmentId, array $workedDates, int $dailyMinutes = 480): void
    {
        $response = $this->approveTimeMonth($employmentId, self::PERIOD, $workedDates, dailyMinutes: $dailyMinutes);
        self::assertSame(
            200,
            $response->getStatusCode(),
            'Zaseknutí: schválení docházky. ' . (string) $response->getBody(),
        );
    }

    /** @param array{employee_id:int,employment_id:int,name:string} $person */
    private function pay(array $person, int $amountMinor): void
    {
        $this->createApprovedInput(
            $person,
            $this->baseComponentId,
            $amountMinor,
            'base-' . $person['employment_id'],
            self::PERIOD_START,
        );
    }

    /**
     * Běh, příprava a dry-run. Vrací XML; při zastavení selže s krokem a
     * důvodem.
     */
    private function submission(string $scenario): string
    {
        $run = $this->runPayrollMonth(self::PERIOD_START, self::PAYDAY, $this->officeId, "scenario-{$scenario}");
        self::assertSame(
            [],
            $run['blockers'],
            'Zaseknutí: výpočet mzdy. ' . CanonicalJson::encode($run['blockers'])
                . ' Zákonný výpočet: '
                . CanonicalJson::encode($run['calculated']->revision['result_snapshot']['statutory'] ?? null),
        );
        self::assertSame(
            [],
            $run['warnings'],
            'Zaseknutí: varování před schválením běhu. ' . CanonicalJson::encode($run['warnings']),
        );
        self::assertNotNull($run['approved']);
        $revisionId = (int) $run['approved']->revision['id'];

        $preparation = $this->prepareJmhz($revisionId, "scenario-{$scenario}");
        self::assertSame(201, $preparation['status'], 'Zaseknutí: příprava hlášení. ' . CanonicalJson::encode($preparation['body']));
        self::assertSame(
            'source_ready',
            $preparation['body']['readiness_status'],
            'Zaseknutí: příprava hlášení. ' . CanonicalJson::encode($preparation['body']['issues'] ?? []),
        );

        $tested = $this->dryRunJmhz((int) $preparation['body']['id'], $this->officeId);
        self::assertSame(200, $tested['status'], 'Zaseknutí: sestavení XML. ' . CanonicalJson::encode($tested['body']));
        $xml = (string) ($tested['body']['xml'] ?? '');
        $this->dump($scenario, $xml);
        self::assertSame(
            'dry_run_valid',
            $tested['body']['status'],
            'Zaseknutí: XSD nebo kontroly. ' . CanonicalJson::encode($tested['body']['controls'] ?? $tested['body']),
        );
        self::assertTrue(
            $tested['body']['controls']['submittable'],
            'Zaseknutí: kontroly katalogu. ' . CanonicalJson::encode($tested['body']['controls']),
        );

        return (string) preg_replace('/>\s+</', '><', $xml);
    }

    private function dump(string $scenario, string $xml): void
    {
        $directory = getenv('MYUCTO_JMHZ_SCENARIO_DUMP');
        if (!is_string($directory) || $directory === '' || $xml === '') {
            return;
        }
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        file_put_contents($directory . DIRECTORY_SEPARATOR . "{$scenario}.xml", $xml);
    }

    private function createChild(int $employeeId, string $name, string $birthDate, int $sequence): int
    {
        $birthNumber = self::syntheticBirthNumber($birthDate, 'male', 100 + $sequence);
        [$givenName, $familyName] = explode(' ', $name, 2);
        $response = $this->dependants()->create(
            $this->request('POST', "/api/payroll/people/{$employeeId}/dependants")->withParsedBody([
                'relation' => 'child_own',
                'full_name' => $name,
                'given_name' => $givenName,
                'family_name' => $familyName,
                'birth_date' => $birthDate,
                'birth_number' => substr($birthNumber, 0, 6) . '/' . substr($birthNumber, 6),
                'ztp_p' => false,
                'student' => false,
                'existence_from' => $birthDate,
                'existence_to' => null,
                'note' => null,
            ]),
            new Response(),
            ['id' => (string) $employeeId],
        );
        self::assertSame(200, $response->getStatusCode(), 'Zaseknutí: vyživovaná osoba. ' . (string) $response->getBody());
        foreach ($this->json($response)['dependants'] as $dependant) {
            if ($dependant['full_name'] === $name) {
                return (int) $dependant['id'];
            }
        }
        self::fail("Vyživovaná osoba {$name} chybí.");
    }

    /** @param array<string,mixed> $overrides */
    private function claimChild(int $employeeId, int $dependantId, int $order, array $overrides = []): void
    {
        $response = $this->dependants()->createClaim(
            $this->request('POST', "/api/payroll/people/{$employeeId}/dependants/{$dependantId}/claims")
                ->withParsedBody($overrides + [
                    'child_order' => $order,
                    'claim_reason' => 'own_household',
                    'evidence_status' => 'verified',
                    'evidence_reference' => 'document:child-claim',
                    'shared_household_confirmed' => true,
                    'other_claimant_excluded' => true,
                    'ztp_p' => false,
                    'effective_from' => '2026-01-01',
                    'effective_to' => null,
                ]),
            new Response(),
            ['id' => (string) $employeeId, 'dependantId' => (string) $dependantId],
        );
        self::assertSame(200, $response->getStatusCode(), 'Zaseknutí: nárok na dítě. ' . (string) $response->getBody());
    }

    private function dependants(): PayrollDependantAction
    {
        $action = $this->container->get(PayrollDependantAction::class);
        if (!$action instanceof PayrollDependantAction) {
            throw new \RuntimeException('Evidence vyživovaných osob není dostupná.');
        }

        return $action;
    }
}
