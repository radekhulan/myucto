<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\Submission;

use MyInvoice\Service\Payroll\Ruleset\CzechPayrollRulesets;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzAttributeProjection;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzCancellationRequest;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzCancellationXmlSerializer;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzComponentCancellation;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzComponentCancellationXmlSerializer;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzContentCorrectionForm;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzContentCorrectionPlan;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzControlContext;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzControlEvaluationReport;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzControlFinding;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzControlOutcome;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzMatrixRequirementCheck;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzPreparationSnapshot;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzPreparationSnapshotBuilder;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzPvpojPreview;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzScenario1DocumentResolver;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzScenario1Resolution;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzScenario1XmlValidator;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSpecVersion;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSubmissionEnvelope;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzVerifiedPreparationSnapshot;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzZeroAmendmentXmlSerializer;
use MyInvoice\Service\Payroll\Submission\Jmhz\Xml2027\Jmhz2027DocumentContract;
use MyInvoice\Service\Payroll\Submission\Jmhz\Xml2027\Jmhz2027Schema;
use MyInvoice\Tests\Support\JmhzControlValidatorFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Celoreportová matice datových scénářů pro oba ročníky specifikace.
 *
 * Každý scénář projde stejnou cestou jako ostré podání: resolver nad
 * zmrazenými podklady, serializér ročníku podle vykazovaného období, XSD
 * a CELÝ katalog kontrol téhož ročníku (ne jen kontroly, o které v daném
 * scénáři jde). Navíc se ověří, že formulář nese všechny nepodmíněně
 * povinné položky jádra matice datových scénářů (kontrola 341 se lokálně
 * vykazuje jen validací XSD, která podmíněnou povinnost nezná).
 *
 * Pojistná část se bere ve tvaru, jaký k formuláři sestaví
 * JmhzPvpojPreviewBuilder: bez kladného základu tedy nulové bloky A, B i C.
 */
final class JmhzYearScenarioMatrixTest extends TestCase
{
    /**
     * Kontroly obce a státu místa výkonu nad číselníky, které pro rok 2027
     * zatím nemají připnutou účinnost (fail-closed, viz
     * JmhzScenario1Document2027Test). Jiný nález 2027 matice nepřipouští.
     */
    private const UNPINNED_CODEBOOK_CONTROLS_2027 = [152, 153, 335];

    private const PERIODS = [
        '2026' => ['period' => '2026-07-01', 'checked_on' => '2026-08-14', 'filled_at' => '2026-08-05T09:30:00Z'],
        '2027' => ['period' => '2027-04-01', 'checked_on' => '2027-05-12', 'filled_at' => '2027-05-05T09:30:00Z'],
    ];

    private const SUBMISSION_GUID = '0195E2C4-1A2B-7C3D-8E4F-5A6B7C8D9E0F';
    private const FORM_GUID = '0195E2C4-1A2B-7C3D-8E4F-5A6B7C8D9E10';

    private const FORM_BODY = [
        'scenario_1' => 'bezPriznaku',
        'scenario_5' => 'jinyPrijem',
        'scenario_6' => 'mezinarodniPronajemSily',
        'scenario_8' => 'odlozenyPrijem',
    ];

    /** @return iterable<string, array{string, string}> */
    public static function scenarios(): iterable
    {
        foreach (array_keys(self::PERIODS) as $year) {
            foreach ([
                'participating_employee',
                'deducted_days',
                'monthly_child_credit',
                'employer_part_time_discount',
                'wage_breakdown',
                'uninsured_other_income',
                'uninsured_international_hire',
                'mid_month_start',
                'mid_month_end',
                'maternity_benefit_month',
                'parental_leave_month',
                'foreign_non_resident',
                'maximum_base_reached',
                'maximum_base_carried_over',
                'income_after_employment_end',
            ] as $scenario) {
                yield "{$year} {$scenario}" => [(string) $year, $scenario];
            }
            if ((string) $year === '2027') {
                yield '2027 workplace_abroad' => ['2027', 'workplace_abroad'];
            }
        }
    }

    #[DataProvider('scenarios')]
    public function testScenarioPassesSchemaFullControlReportAndMatrixCore(string $year, string $scenario): void
    {
        $period = self::PERIODS[$year]['period'];
        [$payload, $pvpoj] = $this->scenario($scenario, $period);
        $resolution = $this->resolveForSubmission($payload, $period, $pvpoj);
        self::assertSame([], array_map(
            static fn ($blocker): string => $blocker->code . ' ' . implode(',', $blocker->attributeIds),
            $resolution->blockers,
        ));
        $xml = $this->validator()->dryRun($resolution, $this->envelope($year))['xml'];

        self::assertSame([], $this->stoppers($this->report($xml, $year), $year));

        $matrixKey = $payload['scope']['scenario_set'][0];
        $body = self::FORM_BODY[$matrixKey];
        $emitted = self::emittedLeafPaths($xml, $body, $year);
        self::assertSame(
            [],
            array_diff_key(self::requiredCorePaths($matrixKey, $year), $emitted, self::overriddenByControls($xml, $year)),
            "Formulář {$body} ({$year}) nenese nepodmíněně povinnou položku matice {$matrixKey}.",
        );
    }

    /**
     * Položky, které matice vede jako nepodmíněně povinné, ale nepropustná
     * kontrola katalogu je v dané situaci zakazuje. Kontrola má přednost.
     *
     * @return array<string, string> cesta XSD => kontrola
     */
    private static function overriddenByControls(string $xml, string $year): array
    {
        $overridden = [];
        if ($year === '2026' && str_contains($xml, '<form:mzdaZuctovana>0</form:mzdaZuctovana>')) {
            // Kontrola 267: při 10328 = 0 rozpad mzdy 10329 až 10336 nesmí nabývat hodnot.
            foreach (['tarif', 'odmenyPravidelne', 'odmenyNepravidelne'] as $leaf) {
                $overridden["mzda.mzdaRozpad.{$leaf}"] = '267';
            }
        }
        if (str_contains($xml, '<form:kodObce>' . Jmhz2027DocumentContract::MUNICIPALITY_ABROAD . '</form:kodObce>')) {
            // Kontrola 385: místo výkonu mimo ČR (10229 = 111111) adresu v ČR mít nesmí.
            $overridden['vykonavanaPozice.mistoVykonuPrace.cisloPopisne'] = '385';
            $overridden['vykonavanaPozice.mistoVykonuPrace.psc'] = '385';
        }

        return $overridden;
    }

    /** @return iterable<string, array{string}> */
    public static function years(): iterable
    {
        foreach (array_keys(self::PERIODS) as $year) {
            yield (string) $year => [(string) $year];
        }
    }

    #[DataProvider('years')]
    public function testMatrixRequiresPersonSummaryOnlyOnPrimaryEmployment(string $year): void
    {
        $period = self::PERIODS[$year]['period'];
        [$payload, $pvpoj] = $this->scenario('participating_employee', $period);
        $resolution = $this->resolveForSubmission($payload, $period, $pvpoj);
        $xml = $this->validator()->dryRun($resolution, $this->envelope($year))['xml'];
        $withoutSummary = (string) preg_replace('~<form:souhrnDataZec>.*?</form:souhrnDataZec>~s', '', $xml);
        $flag = $year === '2027' ? 'form:primarniPpv' : 'primarniPpv';
        $matrix = JmhzMatrixRequirementCheck::forVersion(JmhzSpecVersion::from($year));

        [$primary] = $matrix->evaluate(JmhzAttributeProjection::fromXml($withoutSummary));
        self::assertSame(JmhzControlOutcome::Failed, $primary->outcome);
        self::assertStringContainsString('10286', $primary->message);

        foreach (['false', '0'] as $value) {
            $secondary = str_replace("<{$flag}>true</{$flag}>", "<{$flag}>{$value}</{$flag}>", $withoutSummary);
            [$verdict] = $matrix->evaluate(JmhzAttributeProjection::fromXml($secondary));
            self::assertSame(JmhzControlOutcome::Passed, $verdict->outcome, $verdict->message ?? '');

            $withoutEarnings = (string) preg_replace('~<form:vydelekPrumernyHod>[^<]+</form:vydelekPrumernyHod>~', '', $secondary);
            [$missing] = $matrix->evaluate(JmhzAttributeProjection::fromXml($withoutEarnings));
            self::assertSame(JmhzControlOutcome::Failed, $missing->outcome);
            self::assertStringContainsString('10345', $missing->message);
            self::assertStringNotContainsString('10286', $missing->message);
        }

        $withoutFlag = str_replace("<{$flag}>true</{$flag}>", '', $withoutSummary);
        [$unclassified] = $matrix->evaluate(JmhzAttributeProjection::fromXml($withoutFlag));
        self::assertSame(JmhzControlOutcome::Failed, $unclassified->outcome);
        self::assertStringContainsString('10286', $unclassified->message);
    }

    /**
     * Opravné (typ O), nulové opravné a stornovací podání (celé i po
     * součástech) projdou XSD i celým katalogem kontrol svého ročníku.
     */
    #[DataProvider('years')]
    public function testCorrectiveAndCancellationSubmissionsPassFullControlReport(string $year): void
    {
        $period = self::PERIODS[$year]['period'];
        $validator = $this->validator();
        $existing = JmhzSubmissionEnvelope::createForExistingSubmission(
            self::SUBMISSION_GUID,
            [101 => self::FORM_GUID],
            self::PERIODS[$year]['filled_at'],
            'MyÚčto.cz',
            '6.0.0',
        );
        [$payload, $pvpoj] = $this->scenario('participating_employee', $period);
        $submissions = [];
        $submissions['obsahová oprava'] = $validator->dryRunCorrection(
            $this->resolveForSubmission($payload, $period, $pvpoj),
            $existing,
            JmhzContentCorrectionPlan::create([
                JmhzContentCorrectionForm::amendAccepted(101, self::FORM_GUID, affectsSummary: true, affectsPvpoj: true),
            ]),
        )['xml'];

        [$zeroPayload, $zeroPvpoj] = $this->scenario('parental_leave_month', $period);
        $original = $validator->dryRun(
            $this->resolveForSubmission($zeroPayload, $period, $zeroPvpoj),
            $this->envelope($year),
        )['xml'];
        $zero = new JmhzZeroAmendmentXmlSerializer();
        self::assertSame([self::FORM_GUID => null], $zero->assess($original));
        $submissions['nulová oprava'] = $zero->serialize(
            $original,
            [self::FORM_GUID],
            JmhzSubmissionEnvelope::createForExistingSubmission(self::SUBMISSION_GUID, [], self::PERIODS[$year]['filled_at'], 'MyÚčto.cz', '0'),
        );

        // Storno se testuje tvarem, nezávisle na lhůtě (kalendář lhůt 2027 není připnutý).
        $request = \Closure::bind(
            static fn (string $guid, int $year, int $month): JmhzCancellationRequest
                => new JmhzCancellationRequest($guid, '1234567890', $year, $month),
            null,
            JmhzCancellationRequest::class,
        )(self::SUBMISSION_GUID, (int) substr($period, 0, 4), (int) substr($period, 5, 2));
        $cancellationEnvelope = JmhzSubmissionEnvelope::create(self::SUBMISSION_GUID, [], self::PERIODS[$year]['filled_at'], 'MyÚčto.cz', '6.0.0');
        $submissions['storno'] = (new JmhzCancellationXmlSerializer())->serialize($request, $cancellationEnvelope);
        $submissions['storno součásti'] = (new JmhzComponentCancellationXmlSerializer())->serialize(
            $request,
            [JmhzComponentCancellation::create(self::FORM_GUID, '1000000001', '2000000000000000000001')],
            $cancellationEnvelope,
        );

        foreach ($submissions as $kind => $xml) {
            $validator->validateFrozen($xml);
            self::assertSame([], $this->stoppers($this->report($xml, $year), $year), "{$year} {$kind}");
        }
    }

    /** @return list<string> */
    private function stoppers(JmhzControlEvaluationReport $report, string $year): array
    {
        $stoppers = [];
        // Kontrola 341 (povinnost položek podle matice) podání neblokuje, ale
        // poctivě sestavené podání ji splnit musí.
        $matrix = array_filter(
            $report->findings,
            static fn (JmhzControlFinding $finding): bool => $finding->controlId === 341
                && $finding->outcome === JmhzControlOutcome::Failed,
        );
        foreach ([...$report->blocking(), ...$report->coverageGaps(), ...$matrix] as $finding) {
            if ($year === '2027'
                && $finding->outcome === JmhzControlOutcome::Unverifiable
                && in_array($finding->controlId, self::UNPINNED_CODEBOOK_CONTROLS_2027, true)
            ) {
                continue;
            }
            $stoppers[] = self::describe($finding);
        }

        return $stoppers;
    }

    private static function describe(JmhzControlFinding $finding): string
    {
        return "{$finding->controlId} {$finding->outcome->value}: {$finding->message}";
    }

    private function report(string $xml, string $year): JmhzControlEvaluationReport
    {
        return JmhzControlValidatorFactory::create(
            CzechPayrollRulesets::provider(),
            version: $year === '2027' ? JmhzSpecVersion::V2027 : JmhzSpecVersion::V2026,
        )->validate($xml, new JmhzControlContext(self::PERIODS[$year]['checked_on'], schemaValidated: true));
    }

    /**
     * @return array{0: array<string,mixed>, 1: JmhzPvpojPreview}
     */
    private function scenario(string $scenario, string $period): array
    {
        $month = substr($period, 0, 7);
        $last = (new \DateTimeImmutable($period))->format('Y-m-t');
        $payload = $this->completePayload($period);
        $pvpoj = $this->pvpoj($month);
        $employment = &$payload['people'][0]['employments'][0];
        $statutory = &$payload['people'][0]['person_summary']['statutory'];
        switch ($scenario) {
            case 'participating_employee':
                break;
            case 'workplace_abroad':
                // Kód obce 111111 „Mimo ČR" zná až číselník slovníku 1.5.0.4.
                $employment['term']['work_place'] = 'Wien';
                $employment['term']['jmhz_workplace_municipality_code'] = Jmhz2027DocumentContract::MUNICIPALITY_ABROAD;
                $employment['term']['jmhz_workplace_country_code'] = 'AT';
                foreach ([
                    'jmhz_workplace_address_point_code',
                    'jmhz_workplace_street',
                    'jmhz_workplace_house_number',
                    'jmhz_workplace_orientation_number',
                    'jmhz_workplace_postal_code',
                ] as $key) {
                    unset($employment['term'][$key]);
                }
                break;
            case 'deducted_days':
                $days = (int) substr($last, 8, 2);
                $section = &$employment['eldp']['eldp_sections'][0];
                $section['code'] = '1D+';
                $section['insurance_days'] = $days - 7;
                $section['deducted_days_total'] = 7;
                $section['deducted_days'] = ['neplaceneVolno' => 5, 'neomluveneAbsence' => 2];
                unset($section);
                break;
            case 'monthly_child_credit':
                $statutory['income_tax']['advance_tax']['child_credit_minor_units'] = 161_700;
                $statutory['income_tax']['advance_tax']['tax_after_credits_minor_units'] = 0;
                $statutory['income_tax']['applied_child_credit_minor_units'] = 15_000;
                $statutory['income_tax']['advance_tax']['tax_bonus_minor_units'] = 146_700;
                $statutory['net_pay']['net_before_deductions_minor_units'] = 100_000 - 4_500 - 7_100 + 146_700;
                $statutory['net_pay']['net_payable_minor_units'] = 100_000 - 4_500 - 7_100 + 146_700;
                $employment['term']['tax_declaration_signed'] = true;
                $employment['term']['tax_declaration_signed_on'] = '2025-12-15';
                $payload['people'][0]['child_credit_evidence'] = [
                    'other_household_caregiver_status' => 'none',
                    'other_household_caregivers' => [],
                    'children' => [[
                        'reference' => 'dependant-1',
                        // Cizinec bez rodného čísla: dítě se identifikuje datem narození (kontrola 114).
                        'identity' => ['given_name' => 'Jana', 'family_name' => 'Nováková', 'birth_date' => '2015-04-11'],
                        'order' => 1,
                        'ztp_p' => false,
                    ]],
                ];
                break;
            case 'employer_part_time_discount':
                $employment['scenario_resolution'] += ['activity_code' => '1', 'relationship_detail_code' => '1'];
                $employment['insurance'] += [
                    'part_time_employer_discount' => 'verified',
                    'part_time_employer_discount_outcome' => 'applied',
                    'part_time_employer_discount_reason' => 'age_55_plus',
                    'part_time_employer_discount_evidence_reference' => "employment:101:{$month}",
                    'agreed_weekly_working_millihours' => 20_000,
                ];
                $pvpoj = $this->pvpoj($month, discount: true);
                break;
            case 'wage_breakdown':
                $employment['earnings_by_attribute_minor'] = [
                    '10328' => 100_000, '10329' => 80_000, '10330' => 0, '10331' => 0,
                    '10332' => 20_000, '10333' => 12_000, '10334' => 8_000, '10335' => 0, '10336' => 0,
                    '10337' => 50_000, '10338' => 50_000, '10339' => 0, '10340' => 0, '10341' => 0, '10342' => 0,
                    '10343' => 15_000,
                ];
                break;
            case 'uninsured_other_income':
            case 'uninsured_international_hire':
                [$key, $activity] = $scenario === 'uninsured_other_income' ? ['scenario_5', '13'] : ['scenario_6', '12'];
                $payload['scope']['scenario_set'] = [$key];
                $employment['employment']['relation_type'] = 'employment';
                $employment['term']['activity_code'] = $activity;
                $employment['term']['jmhz_relationship_detail_code'] = '1';
                $employment['scenario_resolution'] = [
                    'scenario_key' => $key,
                    'activity_code' => $activity,
                    'relationship_detail_code' => '1',
                ];
                $this->withoutSocialInsurance($statutory, $employment);
                $employment['eldp']['eldp_sections'][0] = $this->codelessSection();
                $pvpoj = $this->pvpoj($month, zero: true);
                break;
            case 'mid_month_start':
            case 'mid_month_end':
                [$from, $to] = $scenario === 'mid_month_start'
                    ? [$month . '-15', $last]
                    : [$period, $month . '-20'];
                $days = (int) substr($to, 8, 2) - (int) substr($from, 8, 2) + 1;
                if ($scenario === 'mid_month_start') {
                    $employment['employment']['start_date'] = $from;
                }
                $employment['eldp']['insurance_interval'] = ['insurance_from' => $from, 'insurance_to' => $to];
                $employment['eldp']['eldp_sections'][0]['valid_from'] = $from;
                $employment['eldp']['eldp_sections'][0]['valid_to'] = $to;
                $employment['eldp']['eldp_sections'][0]['insurance_days'] = $days;
                $employment['work_month']['jmhz_work_summary']['values']['evidence_days'] = $days;
                break;
            case 'maternity_benefit_month':
            case 'parental_leave_month':
                // Celý měsíc PPM nebo rodičovské dovolené: vztah trvá, příjem
                // ani pojistné nejsou. PPM je vyloučená doba ELDP, rodičovská ne.
                $this->withoutIncome($payload, $statutory, $employment);
                $days = (int) substr($last, 8, 2);
                if ($scenario === 'maternity_benefit_month') {
                    $section = &$employment['eldp']['eldp_sections'][0];
                    $section['excluded_days_total'] = $days;
                    $section['excluded_days']['penezitaPomocMaterstvi'] = $days;
                    unset($section);
                }
                $pvpoj = $this->pvpoj($month, zero: true);
                break;
            case 'foreign_non_resident':
                // Daňový nerezident s prohlášením (kontrola 243): základní sleva
                // ano, zvýhodnění na děti ani bonus ne.
                $statutory['income_tax']['tax_residence'] = 'non_resident';
                $statutory['income_tax']['claimed_non_refundable_credits_minor_units'] = 257_000;
                $statutory['income_tax']['applied_non_refundable_credits_minor_units'] = 15_000;
                $statutory['income_tax']['claimed_non_refundable_credit_breakdown'] = ['taxpayer' => 257_000];
                $statutory['income_tax']['advance_tax']['non_refundable_credits_minor_units'] = 15_000;
                $statutory['income_tax']['advance_tax']['tax_after_credits_minor_units'] = 0;
                $statutory['net_pay']['net_before_deductions_minor_units'] = 100_000 - 4_500 - 7_100;
                $statutory['net_pay']['net_payable_minor_units'] = 100_000 - 4_500 - 7_100;
                $employment['term']['tax_declaration_signed'] = true;
                $employment['term']['tax_declaration_signed_on'] = '2025-12-15';
                $employment['identity']['person_external_identifier'] = ['value' => '9000000009'];
                break;
            case 'maximum_base_reached':
                // Strop dosažen v tomto měsíci: pojistné jen ze zbytku do
                // maximálního vyměřovacího základu, ELDP nese celý základ.
                $statutory['social_insurance']['capped_assessment_base_minor_units'] = 40_000;
                $statutory['social_insurance']['employee_contribution_minor_units'] = 2_900;
                $statutory['social_insurance']['employer_contribution_minor_units'] = 10_000;
                $employment['insurance']['capped_assessment_base_minor_units'] = 40_000;
                $statutory['net_pay']['net_before_deductions_minor_units'] = 100_000 - 4_500 - 2_900 - 15_000;
                $statutory['net_pay']['net_payable_minor_units'] = 100_000 - 4_500 - 2_900 - 15_000;
                $pvpoj = $this->pvpoj($month, cappedBase: 400);
                break;
            case 'maximum_base_carried_over':
                // Strop vyčerpán v dřívějších měsících: účast trvá, příjem je,
                // pojistné nulové. PVPOJ bez kladného základu (bloky A, B, C nulou).
                $statutory['social_insurance']['capped_assessment_base_minor_units'] = 0;
                $statutory['social_insurance']['employee_contribution_minor_units'] = 0;
                $statutory['social_insurance']['employer_contribution_minor_units'] = 0;
                $employment['insurance']['capped_assessment_base_minor_units'] = 0;
                $statutory['net_pay']['net_before_deductions_minor_units'] = 100_000 - 4_500 - 15_000;
                $statutory['net_pay']['net_payable_minor_units'] = 100_000 - 4_500 - 15_000;
                $pvpoj = $this->pvpoj($month, zero: true);
                break;
            case 'income_after_employment_end':
                // Doplatek mzdy po skončení vztahu (odložený příjem typu 1) ve
                // tvaru JmhzEldpEvidenceBuilder::buildDeferred(): vztah skončil
                // v předchozím měsíci, kód ELDP s P na druhé pozici, 0 dnů,
                // období je měsíc zúčtování.
                $previous = (new \DateTimeImmutable($period))->modify('-1 month');
                $payload['scope']['scenario_set'] = ['scenario_8'];
                $employment['scenario_resolution'] = ['scenario_key' => 'scenario_8'];
                $employment['employment']['end_date'] = $previous->format('Y-m-t');
                $employment['eldp']['insurance_interval'] = null;
                $employment['eldp']['deferred_income'] = [
                    'type' => '1',
                    'periods' => [['month' => (int) substr($period, 5, 2), 'year' => (int) substr($period, 0, 4)]],
                ];
                $employment['eldp']['eldp_sections'][0] = [
                    'ordinal' => 1,
                    'code' => '1P+',
                    'valid_from' => $period,
                    'valid_to' => $last,
                    'insurance_days' => 0,
                    'assessment_base_czk' => 1_000,
                    'excluded_days' => null,
                    'excluded_days_total' => null,
                    'section18_days' => null,
                    'section18_days_total' => null,
                    'deducted_days_total' => null,
                ];
                break;
            default:
                self::fail("Neznámý scénář {$scenario}.");
        }
        unset($employment, $statutory);

        return [$payload, $pvpoj];
    }

    /**
     * @param array<string,mixed> $statutory
     * @param array<string,mixed> $employment
     */
    private function withoutSocialInsurance(array &$statutory, array &$employment): void
    {
        $statutory['social_insurance'] = [
            'status' => 'calculated',
            'issues' => [],
            'capped_assessment_base_minor_units' => 0,
            'employee_contribution_minor_units' => 0,
            'employer_contribution_minor_units' => 0,
        ];
        $statutory['net_pay']['net_before_deductions_minor_units'] = 100_000 - 4_500 - 15_000;
        $statutory['net_pay']['net_payable_minor_units'] = 100_000 - 4_500 - 15_000;
        $employment['insurance']['participation']['status'] = 'does_not_participate';
        $employment['insurance']['capped_assessment_base_minor_units'] = 0;
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $statutory
     * @param array<string,mixed> $employment
     */
    private function withoutIncome(array &$payload, array &$statutory, array &$employment): void
    {
        $payload['people'][0]['person_summary']['totals']['jmhz_amount_minor'] = 0;
        $statutory['health_insurance']['employee_contribution_minor_units'] = 0;
        $statutory['health_insurance']['employer_contribution_minor_units'] = 0;
        $statutory['social_insurance']['capped_assessment_base_minor_units'] = 0;
        $statutory['social_insurance']['employee_contribution_minor_units'] = 0;
        $statutory['social_insurance']['employer_contribution_minor_units'] = 0;
        $statutory['income_tax']['advance_tax'] = [
            'taxable_income_minor_units' => 0,
            'rounded_tax_base_minor_units' => 0,
            'tax_before_credits_minor_units' => 0,
            'non_refundable_credits_minor_units' => 0,
            'child_credit_minor_units' => 0,
            'tax_after_credits_minor_units' => 0,
            'tax_bonus_minor_units' => 0,
        ];
        $statutory['net_pay']['net_before_deductions_minor_units'] = 0;
        $statutory['net_pay']['net_payable_minor_units'] = 0;
        $employment['earnings_by_attribute_minor'] = ['10328' => 0, '10329' => 0, '10330' => 0, '10331' => 0];
        $employment['insurance']['participation']['participation_income_minor_units'] = 0;
        $employment['insurance']['assessment_base_minor_units'] = 0;
        $employment['insurance']['capped_assessment_base_minor_units'] = 0;
        $employment['eldp']['eldp_sections'][0]['assessment_base_czk'] = 0;
        $employment['work_month']['jmhz_work_summary']['values']['worked_millihours'] = 0;
    }

    /** @return array<string,mixed> */
    private function codelessSection(): array
    {
        return [
            'ordinal' => 1,
            'code' => null,
            'valid_from' => null,
            'valid_to' => null,
            'insurance_days' => 0,
            'assessment_base_czk' => null,
            'excluded_days' => null,
            'deducted_days' => null,
        ];
    }

    /** @return array<string, string> cesta XSD => atribut */
    private static function requiredCorePaths(string $matrixKey, string $year): array
    {
        $dictionary = $year === '2027' ? 'dictionary-1.5.0.4' : 'dictionary-1.4.1.6';
        $manifest = json_decode(
            (string) file_get_contents(
                dirname(__DIR__, 4) . "/resources/payroll/jmhz/{$dictionary}/scenario-requirement-manifest.json",
            ),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($manifest);
        $required = [];
        foreach ($manifest['payload']['matrices'] as $matrix) {
            if (($matrix['matrix_key'] ?? null) !== $matrixKey) {
                continue;
            }
            foreach ($matrix['requirements'] as $requirement) {
                $mapping = $requirement['xsd_mapping_raw'] ?? null;
                if (($requirement['requirement_kind'] ?? null) !== 'required'
                    || ($requirement['translation_raw'] ?? null) !== 'CORE DATA'
                    || !is_string($mapping)
                ) {
                    continue;
                }
                $required[(string) preg_replace('/\s*\(ID \d+\)$/D', '', $mapping)] = (string) $requirement['attribute_id'];
            }
        }
        self::assertNotSame([], $required, "Matice {$matrixKey} ({$year}) nemá nepodmíněně povinné položky.");

        return $required;
    }

    /** @return array<string, true> */
    private static function emittedLeafPaths(string $xml, string $body, string $year): array
    {
        $dom = new \DOMDocument();
        self::assertTrue($dom->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS));
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('n', $year === '2027' ? Jmhz2027Schema::NS_PODANI : 'http://schemas.cssz.cz/JMHZ/podani/1.0');
        $xpath->registerNamespace('form', $year === '2027' ? Jmhz2027Schema::NS_FORM : 'http://schemas.cssz.cz/JMHZ/form/1.0');
        $paths = [];
        foreach (['hlavicka' => '/n:jmhz/n:hlavicka//*[not(*)]', $body => "//form:{$body}//form:*[not(*)]"] as $root => $query) {
            $leaves = $xpath->query($query);
            self::assertInstanceOf(\DOMNodeList::class, $leaves);
            foreach ($leaves as $leaf) {
                self::assertInstanceOf(\DOMElement::class, $leaf);
                $segments = [];
                for ($node = $leaf; $node instanceof \DOMElement && $node->localName !== $root; $node = $node->parentNode) {
                    array_unshift($segments, $node->localName);
                }
                if ($root === 'hlavicka') {
                    array_unshift($segments, 'hlavicka');
                }
                // Matice vede ELDP odloženého příjmu pod obecnou cestou
                // pojisteni.eldpSeznam, formulář ho nese po obdobích.
                $paths[str_replace('pojisteni.eldpObdobi.obdobi.', 'pojisteni.', implode('.', $segments))] = true;
            }
        }

        return $paths;
    }

    private function validator(): JmhzScenario1XmlValidator
    {
        return new JmhzScenario1XmlValidator(buildableGate: static function (JmhzSpecVersion $version): void {});
    }

    private function envelope(string $year): JmhzSubmissionEnvelope
    {
        return JmhzSubmissionEnvelope::create(
            '0195e2c4-1a2b-7c3d-8e4f-5a6b7c8d9e0f',
            [101 => '0195E2C4-1A2B-7C3D-8E4F-5A6B7C8D9E10'],
            self::PERIODS[$year]['filled_at'],
            'MyÚčto.cz',
            '6.0.0',
        );
    }

    /** @param array<string,mixed> $payload */
    private function resolveForSubmission(array $payload, string $periodStart, JmhzPvpojPreview $pvpoj): JmhzScenario1Resolution
    {
        $periodEnd = (new \DateTimeImmutable($periodStart))->format('Y-m-t');
        $payload['scope']['period_start'] = $periodStart;
        $payload['scope']['period_end'] = $periodEnd;

        return (new JmhzScenario1DocumentResolver())->resolveForSubmission(
            new JmhzVerifiedPreparationSnapshot(
                501,
                7,
                'test',
                401,
                301,
                1,
                $periodStart,
                $periodEnd,
                $payload['scope']['scenario_set'][0],
                JmhzPreparationSnapshotBuilder::BUILDER_VERSION,
                str_repeat('1', 64),
                str_repeat('2', 64),
                str_repeat('3', 64),
                [],
                [
                    'schema_reference' => 'payroll-jmhz-preparation-readiness.v1',
                    'status' => 'source_ready',
                    'issue_count' => 0,
                    'issues' => [],
                    'official_submission_supported' => false,
                ],
                $payload,
            ),
            $pvpoj,
        );
    }

    /**
     * Podklady zaměstnance s plnou účastí (1 000 Kč, záloha 150 Kč), místem
     * výkonu mimo ČR (adresa se nevyplňuje) a ročními podklady zaměstnavatele.
     *
     * @return array<string,mixed>
     */
    private function completePayload(string $periodStart): array
    {
        $last = (new \DateTimeImmutable($periodStart))->format('Y-m-t');

        return [
            'schema_reference' => JmhzPreparationSnapshot::CURRENT_SCHEMA_REFERENCE,
            'builder_version' => JmhzPreparationSnapshotBuilder::BUILDER_VERSION,
            'scope' => [
                'supplier_id' => 7,
                'environment' => 'test',
                'run_id' => 401,
                'source_revision_id' => 301,
                'revision_no' => 1,
                'period_start' => $periodStart,
                'scenario_set' => ['scenario_1'],
            ],
            'specification' => [
                'package_key' => 'synthetic-package',
                'spec_manifest_sha256' => str_repeat('a', 64),
                'scenario_catalog_key' => 'synthetic-scenarios',
                'scenario_manifest_sha256' => str_repeat('b', 64),
                'control_catalog_key' => 'synthetic-controls',
                'control_manifest_sha256' => str_repeat('c', 64),
            ],
            'source_revision' => [
                'input_snapshot_hash' => str_repeat('d', 64),
                'result_snapshot_hash' => str_repeat('e', 64),
                'ruleset_manifest_hash' => str_repeat('f', 64),
            ],
            'employer_summary' => [
                'employer' => ['identification_number' => '00000019'],
                'office' => ['social_security_variable_symbol' => '1234567890'],
            ],
            'employer_annual_evidence' => [
                'id' => 71,
                'schema_reference' => 'payroll-jmhz-employer-annual-evidence.v1',
                'report_year' => (int) substr($periodStart, 0, 4),
                'revision_no' => 1,
                'collective_agreement_types' => ['1'],
                'ownership_form' => '1',
                'average_headcount_hundredths' => 100,
                'average_disabled_headcount_hundredths' => 0,
                'disabled_share_hundredths' => 0,
                'ozp_reporting_office_id' => null,
            ],
            'people' => [[
                'employee_id' => 11,
                'person_summary' => [
                    'totals' => ['jmhz_amount_minor' => 100_000],
                    'statutory' => [
                        'status' => 'calculated',
                        'health_insurance' => [
                            'status' => 'calculated',
                            'issues' => [],
                            'employee_contribution_minor_units' => 4_500,
                            'employer_contribution_minor_units' => 9_000,
                        ],
                        'social_insurance' => [
                            'status' => 'calculated',
                            'issues' => [],
                            'capped_assessment_base_minor_units' => 100_000,
                            'employee_contribution_minor_units' => 7_100,
                            'employer_contribution_minor_units' => 24_800,
                        ],
                        'income_tax' => [
                            'status' => 'calculated',
                            'issues' => [],
                            'withholding_tax_minor_units' => 0,
                            'withholding_groups' => [],
                            'claimed_non_refundable_credits_minor_units' => 0,
                            'applied_non_refundable_credits_minor_units' => 0,
                            'claimed_non_refundable_credit_breakdown' => [],
                            'advance_tax' => [
                                'taxable_income_minor_units' => 100_000,
                                'rounded_tax_base_minor_units' => 100_000,
                                'tax_before_credits_minor_units' => 15_000,
                                'non_refundable_credits_minor_units' => 0,
                                'child_credit_minor_units' => 0,
                                'tax_after_credits_minor_units' => 15_000,
                                'tax_bonus_minor_units' => 0,
                            ],
                        ],
                        'net_pay' => [
                            'relationships' => [['relationship_id' => 'employment:101']],
                            'net_before_deductions_minor_units' => 73_400,
                            'deducted_minor_units' => 0,
                            'net_payable_minor_units' => 73_400,
                            'deductions' => [],
                        ],
                    ],
                ],
                'employments' => [[
                    'employment_id' => 101,
                    'identity' => [
                        'person_external_identifier' => ['value' => '1000000001'],
                        'jmhz_employment_external_identifier' => ['value' => '2000000000000000000001'],
                    ],
                    'employment' => ['is_primary' => true],
                    'term' => [
                        'activity_code' => '1',
                        'jmhz_relationship_detail_code' => '1',
                        'tax_declaration_signed' => false,
                        'work_place' => 'Brno',
                        'jmhz_workplace_municipality_code' => '582786',
                        'jmhz_workplace_country_code' => 'CZ',
                        'jmhz_workplace_address_point_code' => null,
                        'jmhz_workplace_street' => 'Náměstí Svobody',
                        'jmhz_workplace_house_number' => '120',
                        'jmhz_workplace_orientation_number' => null,
                        'jmhz_workplace_postal_code' => '60200',
                        'jmhz_apz_contribution_status' => 'no',
                        'jmhz_functional_benefits_status' => 'no',
                        'jmhz_temporary_assignment_status' => 'no',
                    ],
                    'scenario_resolution' => ['scenario_key' => 'scenario_1'],
                    'eldp' => [
                        'confirmation' => ['in03_active' => false, 'in04_active' => false],
                        'insurance_interval' => ['insurance_from' => $periodStart, 'insurance_to' => $last],
                        'eldp_sections' => [[
                            'ordinal' => 1,
                            'code' => '1++',
                            'valid_from' => $periodStart,
                            'valid_to' => $last,
                            'insurance_days' => (int) substr($last, 8, 2),
                            'assessment_base_czk' => 1_000,
                            'excluded_days_total' => 0,
                            'excluded_days' => [
                                'docasNeschopnost' => 0,
                                'penezitaPomocMaterstvi' => 0,
                                'osetrovaniClenaRodiny' => 0,
                                'otcovska' => 0,
                                'vyloucenePar16' => 0,
                            ],
                            'section18_days_total' => 0,
                            'section18_days' => [
                                'omluvenaNepritomnost' => 0,
                                'pracovniNeschopnost' => 0,
                                'vyplaceniDavek' => 0,
                            ],
                            'deducted_days' => null,
                        ]],
                    ],
                    'work_month' => [
                        'jmhz_work_summary' => [
                            'interactions' => ['IN07' => false, 'IN08' => false],
                            'values' => [
                                'standard_fund_millihours' => 160_000,
                                'agreed_fund_millihours' => 160_000,
                                'weekly_work_centihours' => 4_000,
                                'evidence_days' => (int) substr($last, 8, 2),
                                'worked_millihours' => 160_000,
                                'overtime_millihours' => 0,
                                'unworked_total_millihours' => null,
                                'employee_obstacle_paid_millihours' => null,
                                'employer_obstacle_millihours' => null,
                            ],
                        ],
                    ],
                    'average_earning' => ['average_hourly_minor' => 27_550],
                    'earnings_by_attribute_minor' => ['10328' => 100_000, '10329' => 100_000, '10330' => 0, '10331' => 0],
                    'insurance' => [
                        'relationship_id' => 'employment:101',
                        'kind' => 'employment',
                        'participation' => [
                            'relationship_id' => 'employment:101',
                            'status' => 'participates',
                            'participation_income_minor_units' => 100_000,
                        ],
                        'assessment_base_minor_units' => 100_000,
                        'capped_assessment_base_minor_units' => 100_000,
                        'employer_rate_category' => 'ordinary',
                    ],
                ]],
            ]],
            'ordinary_evidence' => [[
                'scope' => ['employee_id' => 11, 'employment_id' => 101],
                'attribute_values' => ['10116' => false, '10546' => false],
            ]],
            'source_versions' => [
                'office_id' => 9,
                'employments' => [],
                'ordinary_evidence' => [[
                    'employment_id' => 101,
                    'id' => 601,
                    'source_manifest_sha256' => str_repeat('4', 64),
                    'snapshot_fingerprint' => str_repeat('5', 64),
                ]],
            ],
            'readiness_issue_codes' => [],
            'readiness_issues' => [],
        ];
    }

    /**
     * Pojistná část ve tvaru JmhzPvpojPreviewBuilder: bez kladného základu
     * všechny tři bloky A, B a C nulou (kontrola 162, DIS 20162).
     */
    private function pvpoj(string $period, bool $zero = false, bool $discount = false, ?int $cappedBase = null): JmhzPvpojPreview
    {
        $base = $zero ? 0 : ($cappedBase ?? 1_000);
        $employer = (int) ceil($base * 0.248);
        $employee = (int) ceil($base * 0.071);
        $contributions = $zero
            ? [
                'zakladZamestnavateleA' => 0,
                'pojistneZamestnavateleA' => 0,
                'zakladZamestnavateleB' => 0,
                'pojistneZamestnavateleB' => 0,
                'zakladZamestnavateleC' => 0,
                'pojistneZamestnavateleC' => 0,
                'pojistneZamestnavateleCelkem' => 0,
                'pojistneZamestnance' => 0,
                'pojistneCelkem' => 0,
            ]
            : [
                'zakladZamestnavateleA' => $base,
                'pojistneZamestnavateleA' => $employer,
                'pojistneZamestnavateleCelkem' => $employer,
                'pojistneZamestnance' => $employee,
                'pojistneCelkem' => $employer + $employee,
            ];
        $values = ['pojistne' => $contributions];
        $due = $employer + $employee;
        if ($discount) {
            $values['slevaZamestnavatele'] = ['pocetZamestnancu' => 1, 'uhrnVymerovacichZakladu' => $base, 'pojistneSleva' => 50];
            $due -= 50;
        }
        $values['pojistneUhrada'] = $due;

        return new JmhzPvpojPreview(
            7,
            401,
            301,
            1,
            $period,
            ['office_id' => 4, 'code' => 'UC4', 'name' => 'Mzdová účtárna 4', 'variable_symbol' => '1234567890'],
            [[
                'office_id' => 4,
                'employee_contribution_minor_units' => $employee * 100,
                'employer_contribution_minor_units' => $employer * 100,
                'amount_minor_units' => $due * 100,
            ]],
            ['revision_input_hash' => str_repeat('d', 64)],
            $values,
            [['employee_id' => 11]],
        );
    }
}
