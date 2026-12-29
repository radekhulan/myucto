<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\Run;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\Payroll\PayrollStatutoryResultRepository;
use MyInvoice\Service\Payroll\HealthInsurance\HealthCalculationStatus;
use MyInvoice\Service\Payroll\HealthInsurance\HealthInsuranceMonthCalculator;
use MyInvoice\Service\Payroll\HealthInsurance\HealthInsuranceMonthInput;
use MyInvoice\Service\Payroll\HealthInsurance\HealthParticipationStatus;
use MyInvoice\Service\Payroll\IncomeTax\MonthlyEmploymentIncomeTaxCalculator;
use MyInvoice\Service\Payroll\IncomeTax\TaxCalculationStatus;
use MyInvoice\Service\Payroll\IncomeTax\TaxDeclarationStatus;
use MyInvoice\Service\Payroll\IncomeTax\TaxRegime;
use MyInvoice\Service\Payroll\IncomeTax\TaxResidence;
use MyInvoice\Service\Payroll\Ruleset\CzechPayrollRulesets;
use MyInvoice\Service\Payroll\Ruleset\CzechPayrollRulesets2026;
use MyInvoice\Service\Payroll\Ruleset\PayrollRulesetDomain;
use MyInvoice\Service\Payroll\Ruleset\PayrollRulesetProvider;
use MyInvoice\Service\Payroll\RiskySavings\PayrollRiskySavingsRules;
use MyInvoice\Service\Payroll\Run\PayrollRunStatutoryCalculationService;
use MyInvoice\Service\Payroll\Run\PayrollRunStatutoryInputAssembler;
use MyInvoice\Service\Payroll\Run\PayrollRunStatutoryResultPersister;
use MyInvoice\Service\Payroll\Run\PayrollStatutoryPeriodResolver;
use MyInvoice\Service\Payroll\Run\PayrollRunStatutoryInputBundle;
use MyInvoice\Service\Payroll\SocialInsurance\SocialCalculationStatus;
use MyInvoice\Service\Payroll\SocialInsurance\SocialInsuranceMonthCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Výpočet nesmí chtít víc, než chce zákon: chybějící záznam o prohlášení je
 * „nepodepsal", rezidence u nepodepsaného výpočet nezajímá a dohoda pod
 * rozhodným příjmem nepotřebuje zdravotní pojišťovnu, protože pojistné
 * nevzniká.
 */
final class PayrollRunStatutoryLegalDefaultsTest extends TestCase
{
    public function testAgreementBelowThresholdWithoutAnyHealthCoverageIsCalculated(): void
    {
        $snapshot = $this->agreementSnapshot(800_000);
        unset($snapshot['people'][0]['statutory_evidence']['health']['coverage']);

        $bundle = $this->assemble($snapshot);
        self::assertSame([], $bundle->issues);

        $health = $this->health($bundle);
        self::assertSame(HealthCalculationStatus::Calculated, $health->status, implode(',', $health->issues));
        self::assertSame(0, $health->totalContributionMinorUnits);
        self::assertSame([], $health->insurerLiabilities);
        self::assertSame(
            HealthParticipationStatus::DoesNotParticipate,
            $health->people[0]->relationships[0]->participation->status,
        );
    }

    public function testAgreementAboveThresholdWithoutHealthCoverageStopsWithTheCoverageCode(): void
    {
        $snapshot = $this->agreementSnapshot(1_500_000);
        unset($snapshot['people'][0]['statutory_evidence']['health']['coverage']);

        $bundle = $this->assemble($snapshot);
        self::assertSame([], $bundle->issues);

        $health = $this->health($bundle);
        self::assertSame(HealthCalculationStatus::ManualReview, $health->status);
        self::assertSame(['person:employee:42:health_coverage_evidence_missing'], $health->issues);
    }

    public function testEmploymentWithoutHealthCoverageStillBlocksImmediately(): void
    {
        $snapshot = $this->agreementSnapshot(800_000, 'employment');
        unset($snapshot['people'][0]['statutory_evidence']['health']['coverage']);

        $bundle = $this->assemble($snapshot);

        self::assertSame(
            ['health_insurance|health_coverage_evidence_missing|employee:42|'],
            self::issueKeys($bundle),
        );
    }

    /**
     * Osoba zastavená jiným problémem dostane i chybějící pojištění hned,
     * ne až po opravě toho prvního.
     */
    public function testBlockedAgreementReportsMissingHealthCoverageTogether(): void
    {
        $snapshot = $this->agreementSnapshot(800_000);
        unset(
            $snapshot['people'][0]['statutory_evidence']['health']['coverage'],
            $snapshot['people'][0]['statutory_evidence']['social']['jurisdiction'],
        );
        $snapshot['people'][0]['statutory_evidence']['social']['working_pensioner_discount'] = [
            'id' => 7,
            'effective_from' => '2026-01-01',
            'effective_to' => null,
            'row_version' => 1,
            'status' => 'unverified',
            'evidence_reference' => null,
        ];

        $bundle = $this->assemble($snapshot);

        self::assertSame([
            'health_insurance|health_coverage_evidence_missing|employee:42|',
            'social_insurance|social_jurisdiction_evidence_missing|employee:42|',
            'social_insurance|working_pensioner_discount_evidence_unverified|employee:42|',
        ], self::issueKeys($bundle));
    }

    /**
     * Dohoda bez práce v měsíci (0 Kč) i dohoda pod limitem se spočítá bez
     * příslušnosti k sociálnímu pojištění: pojistné nevznikne v žádném režimu.
     */
    public function testZeroIncomeAgreementWithoutAnyStatutoryEvidenceIsCalculated(): void
    {
        $snapshot = $this->agreementSnapshot(0);
        $evidence = &$snapshot['people'][0]['statutory_evidence'];
        unset(
            $evidence['health']['coverage'],
            $evidence['income_tax']['declaration'],
            $evidence['income_tax']['residence'],
            $evidence['social']['jurisdiction'],
        );
        unset($evidence);

        $bundle = $this->assemble($snapshot);
        self::assertSame([], $bundle->issues);
        $social = $this->social($bundle);
        self::assertSame(SocialCalculationStatus::Calculated, $social->status, implode(',', $social->issues));
        self::assertSame(0, $social->employeeContributionMinorUnits);
        self::assertSame(HealthCalculationStatus::Calculated, $this->health($bundle)->status);
        self::assertSame(TaxCalculationStatus::Calculated, $this->tax($bundle)->status);
    }

    public function testAgreementAboveThresholdWithoutSocialJurisdictionStops(): void
    {
        $snapshot = $this->agreementSnapshot(1_500_000);
        unset($snapshot['people'][0]['statutory_evidence']['social']['jurisdiction']);

        $bundle = $this->assemble($snapshot);
        self::assertSame([], $bundle->issues);
        $social = $this->social($bundle);
        self::assertSame(SocialCalculationStatus::ManualReview, $social->status);
        self::assertContains('person:employee:42:social_jurisdiction_evidence_missing', $social->issues);
    }

    public function testEmploymentWithoutSocialJurisdictionStillBlocksImmediately(): void
    {
        $snapshot = $this->agreementSnapshot(800_000, 'employment');
        unset($snapshot['people'][0]['statutory_evidence']['social']['jurisdiction']);

        self::assertSame(
            ['social_insurance|social_jurisdiction_evidence_missing|employee:42|'],
            self::issueKeys($this->assemble($snapshot)),
        );
    }

    public function testMissingDeclarationRecordMeansNotSignedAndWithholdsTax(): void
    {
        $snapshot = $this->agreementSnapshot(800_000);
        unset(
            $snapshot['people'][0]['statutory_evidence']['income_tax']['declaration'],
            $snapshot['people'][0]['statutory_evidence']['income_tax']['residence'],
        );

        $bundle = $this->assemble($snapshot);
        self::assertSame([], $bundle->issues);
        self::assertSame(
            TaxDeclarationStatus::NotSigned,
            $bundle->incomeTax[0]->declarations[0]->status,
        );
        self::assertSame(TaxResidence::Unverified, $bundle->incomeTax[0]->residence->residence);

        $tax = $this->tax($bundle);
        self::assertSame(TaxCalculationStatus::Calculated, $tax->status, implode(',', $tax->issues));
        self::assertSame(TaxRegime::Withholding, $tax->relationships[0]->regime);
        self::assertSame(120_000, $tax->withholdingTaxMinorUnits);
    }

    public function testUnverifiedResidenceOfUnsignedDeclarationDoesNotStopTheTax(): void
    {
        $snapshot = $this->agreementSnapshot(800_000);
        $snapshot['people'][0]['statutory_evidence']['income_tax']['residence']['residence'] = 'unverified';
        $snapshot['people'][0]['statutory_evidence']['income_tax']['residence']['evidence_reference'] = null;

        $bundle = $this->assemble($snapshot);
        self::assertSame([], $bundle->issues);
        $tax = $this->tax($bundle);
        self::assertSame(TaxCalculationStatus::Calculated, $tax->status, implode(',', $tax->issues));
    }

    public function testSignedDeclarationStillNeedsTheResidence(): void
    {
        $snapshot = $this->agreementSnapshot(800_000);
        $snapshot['people'][0]['statutory_evidence']['income_tax']['declaration']['status'] = 'signed';
        $snapshot['people'][0]['statutory_evidence']['income_tax']['declaration']['evidence_reference'] = 'document:tax-declaration';
        unset($snapshot['people'][0]['statutory_evidence']['income_tax']['residence']);

        self::assertSame(
            ['income_tax|tax_residence_evidence_missing|employee:42|'],
            self::issueKeys($this->assemble($snapshot)),
        );
    }

    /** Podmínky vztahu tvrdí podpis: výchozí „nepodepsal" by ho popřel. */
    public function testMissingDeclarationRecordWithSignedTermStillBlocks(): void
    {
        $snapshot = $this->agreementSnapshot(800_000);
        unset($snapshot['people'][0]['statutory_evidence']['income_tax']['declaration']);
        $snapshot['people'][0]['employments'][0]['term']['tax_declaration_signed'] = true;

        self::assertSame(
            ['income_tax|tax_declaration_evidence_missing|employee:42|'],
            self::issueKeys($this->assemble($snapshot)),
        );
        self::assertNull(PayrollRunStatutoryInputAssembler::taxDeclarationIssue(
            $snapshot['people'][0]['statutory_evidence'],
        ));
    }

    public function testMissingOpeningBalancesStopInsuranceForPositiveBaseButNotMonthlyTax(): void
    {
        $unverified = ['status' => 'unverified', 'issue_code' => 'annual_accumulator_missing', 'state' => null];
        $snapshot = $this->agreementSnapshot(6_000_000, 'employment');
        $snapshot['people'][0]['statutory_accumulators']['social_insurance'] = $unverified;
        $snapshot['people'][0]['statutory_accumulators']['income_tax'] = $unverified;

        $bundle = $this->assemble($snapshot);
        self::assertSame([], $bundle->issues);
        self::assertTrue($bundle->socialInsurance?->people[0]->yearToDateUnknown);
        self::assertSame(0, $bundle->incomeTax[0]->annualAccumulator?->completedMonths);
        $social = $this->social($bundle);
        self::assertSame(SocialCalculationStatus::ManualReview, $social->status);
        self::assertContains('person:employee:42:annual_accumulator_missing', $social->issues);
        self::assertSame(TaxCalculationStatus::Calculated, $this->tax($bundle)->status);
    }

    public static function agreementBoundaries(): iterable
    {
        yield 'DPP prosinec, výplata leden' => ['2026-12', 'dpp', 1_199_900, 0, 0, 0, 179_900, 1_020_000];
        yield 'DPČ prosinec, výplata leden' => ['2026-12', 'dpc', 449_900, 0, 0, 0, 67_400, 382_500];
        yield 'DPP pod limitem' => ['2027-01', 'dpp', 1_249_990, 0, 0, 0, 187_500, 1_062_490];
        yield 'DPP na limitu' => ['2027-01', 'dpp', 1_250_000, 88_800, 56_300, 187_500, 0, 917_400];
        yield 'DPP nad limitem' => ['2027-01', 'dpp', 1_250_100, 88_800, 56_300, 189_000, 0, 916_000];
        yield 'DPČ pod limitem' => ['2027-01', 'dpc', 499_990, 0, 0, 0, 75_000, 424_990];
        yield 'DPČ na limitu' => ['2027-01', 'dpc', 500_000, 35_500, 22_500, 75_000, 0, 367_000];
        yield 'DPČ nad limitem' => ['2027-01', 'dpc', 500_100, 35_600, 22_600, 76_500, 0, 365_400];
    }

    #[DataProvider('agreementBoundaries')]
    public function testUnsignedAgreementsWithoutHealthTopUpBeforePaymentRounding(
        string $month,
        string $kind,
        int $gross,
        int $social,
        int $health,
        int $advance,
        int $separate,
        int $net,
    ): void {
        $snapshot = $this->agreementSnapshot($gross, $kind, $month);
        $snapshot['people'][0]['statutory_evidence']['health']['minimum_reductions'][] = [
            'reason' => 'state_insured',
            'effective_from' => $month . '-01',
            'evidence_reference' => 'synthetic-state-insurance',
        ];
        $person = $this->preview($snapshot)['people'][0];
        $tax = $person['income_tax'];
        self::assertSame($month === '2027-01' ? 'separate-advance' : null, $tax['separate_base_regime'] ?? null);
        $pay = $person['net_pay'];
        self::assertSame([$social, $health, $advance, $separate, $net], [
            $pay['employee_social_minor_units'], $pay['employee_health_minor_units'],
            $pay['advance_tax_minor_units'], $pay['withholding_tax_minor_units'], $pay['net_payable_minor_units'],
        ]);
    }

    public function testTwoHundredEmployeesWithParallelEmploymentAndTwoAgreementsOfEachKind(): void
    {
        $snapshot = $this->agreementSnapshot(4_000_000, 'employment', '2027-01');
        $template = $snapshot['people'][0];
        $snapshot['people'] = [];
        for ($id = 1; $id <= 200; $id++) {
            $person = $template;
            $person['employee']['id'] = $person['statutory_evidence']['employee_id'] = $id;
            foreach (['income_tax', 'social_insurance'] as $domain) {
                $person['statutory_accumulators'][$domain]['state']['employee_id'] = $id;
            }
            $signed = $id % 4 >= 2;
            if ($signed) {
                $person['statutory_evidence']['income_tax']['declaration']['status'] = 'signed';
                $person['statutory_evidence']['income_tax']['declaration']['evidence_reference'] = 'synthetic-signed';
            }
            $amounts = [4_000_000, 600_000, $id % 2 ? 650_000 : 649_900, 200_000, $id % 4 >= 2 ? 300_000 : 299_900];
            foreach (['employment', 'dpp', 'dpp', 'dpc', 'dpc'] as $offset => $kind) {
                $row = $template['employments'][0];
                $row['employment']['id'] = $row['inputs'][0]['id'] = $id * 10 + $offset;
                $row['employment']['employee_id'] = $id;
                $row['employment']['relation_type'] = $kind;
                $row['employment']['monthly_gross_minor'] = $row['inputs'][0]['amount_minor'] = $amounts[$offset];
                $row['term']['tax_declaration_signed'] = $signed;
                $row['inputs'][0]['component']['code'] = strtoupper($kind);
                $person['employments'][$offset] = $row;
            }
            $snapshot['people'][] = $person;
        }
        $result = $this->preview($snapshot);
        self::assertCount(200, $result['people']);
        self::assertSame(241_800_000, $result['employer_social_minor_units']);
        $expected = [
            [284_000, 180_000, 675_000, 187_500, 4_423_300],
            [372_800, 236_300, 862_500, 0, 4_278_300],
            [319_500, 202_500, 605_500, 0, 4_622_400],
            [408_300, 258_800, 605_500, 0, 4_477_400],
        ];
        foreach ($result['people'] as $index => $person) {
            self::assertSame('employee:' . ($index + 1), $person['person_reference']);
            self::assertCount(5, $person['income_tax']['relationships']);
            $pay = $person['net_pay'];
            self::assertSame($expected[($index + 1) % 4], [
                $pay['employee_social_minor_units'], $pay['employee_health_minor_units'],
                $pay['advance_tax_minor_units'], $pay['withholding_tax_minor_units'], $pay['net_payable_minor_units'],
            ], $person['person_reference']);
        }
    }

    public function testDeductionCeilingAccountsForPreviousPayrollSystem(): void
    {
        $snapshot = $this->agreementSnapshot(4_000_000, 'employment', '2027-01');
        $snapshot['people'][0]['deduction_agreements'][] = [
            'id' => 17, 'priority_no' => 1, 'requested_minor' => 300_000,
            'total_limit_minor' => 900_000, 'withheld_total_minor' => 200_000,
            'taken_over_withheld_minor' => 600_000,
        ];
        $pay = $this->preview($snapshot, static fn (): array => [42 => 400_000])['people'][0]['net_pay'];
        self::assertSame(100_000, $pay['deducted_minor_units']);
        self::assertSame(2_836_000, $pay['net_payable_minor_units']);
    }

    private function preview(array $snapshot, ?callable $capacity = null): array
    {
        $db = $this->createStub(Connection::class);
        $service = new PayrollRunStatutoryCalculationService(
            CzechPayrollRulesets::provider(),
            new PayrollRunStatutoryInputAssembler(),
            new PayrollRunStatutoryResultPersister(new PayrollStatutoryResultRepository($db), $db),
        );
        $people = [];
        foreach ($snapshot['people'] as $person) {
            $employments = [];
            foreach ($person['employments'] as $row) {
                $amount = $row['inputs'][0]['amount_minor'];
                $employments[] = [
                    'employment_id' => $row['employment']['id'],
                    'totals' => ['cash_payable_minor' => $amount, 'source_amount_minor' => $amount],
                ];
            }
            $people[] = ['employee_id' => $person['employee']['id'], 'employments' => $employments];
        }
        $result = $service->calculateAndPersist(7, 0, null, $snapshot, ['people' => $people], $capacity, persist: false);
        self::assertSame('calculated', $result['status'], json_encode($result['people'][0]['issues'] ?? $result['issues']));

        return $result;
    }

    /** @param array<string,mixed> $snapshot */
    private function assemble(array $snapshot): PayrollRunStatutoryInputBundle
    {
        return (new PayrollRunStatutoryInputAssembler())->assemble($snapshot);
    }

    private function health(PayrollRunStatutoryInputBundle $bundle): \MyInvoice\Service\Payroll\HealthInsurance\HealthInsuranceMonthResult
    {
        self::assertInstanceOf(HealthInsuranceMonthInput::class, $bundle->healthInsurance);

        return (new HealthInsuranceMonthCalculator(new PayrollRulesetProvider([
            CzechPayrollRulesets2026::provider()->forDate(PayrollRulesetDomain::HealthInsurance, '2026-06-30'),
        ])))->calculate($bundle->healthInsurance);
    }

    private function social(PayrollRunStatutoryInputBundle $bundle): \MyInvoice\Service\Payroll\SocialInsurance\SocialInsuranceMonthResult
    {
        self::assertNotNull($bundle->socialInsurance);

        return (new SocialInsuranceMonthCalculator(new PayrollRulesetProvider([
            CzechPayrollRulesets2026::provider()->forDate(PayrollRulesetDomain::SocialInsurance, '2026-06-30'),
        ])))->calculate($bundle->socialInsurance);
    }

    private function tax(PayrollRunStatutoryInputBundle $bundle): \MyInvoice\Service\Payroll\IncomeTax\MonthlyEmploymentIncomeTaxResult
    {
        return (new MonthlyEmploymentIncomeTaxCalculator(new PayrollRulesetProvider([
            CzechPayrollRulesets2026::provider()->forDate(PayrollRulesetDomain::IncomeTax, '2026-06-30'),
        ])))->calculate($bundle->incomeTax[0]);
    }

    /** @return list<string> */
    private static function issueKeys(PayrollRunStatutoryInputBundle $bundle): array
    {
        return array_map(
            static fn ($issue): string => implode('|', [
                $issue->domain,
                $issue->code,
                $issue->personReference,
                $issue->relationshipReference,
            ]),
            $bundle->issues,
        );
    }

    /** @return array<string,mixed> */
    private function agreementSnapshot(int $amountMinor, string $relationType = 'dpp', string $month = '2026-06'): array
    {
        $start = $month . '-01';
        $payday = (new \DateTimeImmutable($start))->modify('+1 month')->format('Y-m-15');
        $period = (new PayrollStatutoryPeriodResolver())->resolve($start, $payday);
        $accumulator = static fn (string $kind, array $totals): array => [
            'status' => 'verified',
            'issue_code' => null,
            'state' => [
                'schema_version' => 'payroll-statutory-accumulator-state.v1',
                'supplier_id' => 7,
                'employee_id' => 42,
                'calculation_kind' => $kind,
                'year' => (int) substr($month, 0, 4),
                'before_period_start' => $start,
                'totals' => $totals,
            ],
        ];

        return [
            'schema_version' => 'payroll-run-input.v2',
            'supplier_id' => 7,
            'period_start' => $start,
            'period_end' => $period->periodEnd,
            'payment_date' => $payday,
            'statutory_period' => $period->toSnapshot(),
            'risky_savings_ruleset' => PayrollRiskySavingsRules::fromProvider(
                CzechPayrollRulesets::provider(),
                $start,
            )->toSnapshot(),
            'people' => [[
                'deduction_agreements' => [],
                'employee' => ['id' => 42, 'full_name' => 'Brigádník Testovací'],
                'statutory_accumulators' => [
                    'schema_version' => 'payroll-person-statutory-accumulators.v1',
                    'social_insurance' => $accumulator('social_insurance', [
                        'assessment_base_minor_units' => 0,
                    ]),
                    'income_tax' => $accumulator('income_tax', [
                        'completed_months' => (int) substr($month, 5, 2) - 1,
                        'advance_base_minor_units' => 0,
                        'withholding_base_minor_units' => 0,
                        'advance_tax_minor_units' => 0,
                        'withholding_tax_minor_units' => 0,
                        'applied_non_refundable_credits_minor_units' => 0,
                        'applied_child_credit_minor_units' => 0,
                        'tax_bonus_minor_units' => 0,
                        'bonus_qualifying_income_minor_units' => 0,
                    ]),
                ],
                'statutory_evidence' => [
                    'schema_version' => 'payroll-person-statutory-evidence.v1',
                    'employee_id' => 42,
                    'effective_on' => $period->periodEnd,
                    'health' => [
                        'coverage' => [
                            'id' => 1,
                            'effective_from' => '2026-01-01',
                            'effective_to' => null,
                            'row_version' => 1,
                            'jurisdiction' => 'czech_regime_verified',
                            'foreign_country_code' => null,
                            'jurisdiction_evidence_reference' => null,
                            'insurer_status' => 'verified',
                            'insurer_code' => '111',
                            'insurer_evidence_reference' => 'document:health-insurer',
                        ],
                        'minimum_reductions' => [],
                        'month_evidence' => null,
                        'other_employer_bases' => [],
                    ],
                    'income_tax' => [
                        'declaration' => [
                            'id' => 3,
                            'effective_from' => '2026-01-01',
                            'effective_to' => null,
                            'row_version' => 1,
                            'status' => 'not-signed',
                            'evidence_reference' => null,
                        ],
                        'residence' => [
                            'id' => 4,
                            'effective_from' => '2026-01-01',
                            'effective_to' => null,
                            'row_version' => 1,
                            'residence' => 'czech-resident',
                            'country_code' => 'CZ',
                            'evidence_reference' => 'document:tax-residence',
                        ],
                        'credit_claims' => [],
                        'child_claims' => [],
                    ],
                    'social' => [
                        'jurisdiction' => [
                            'id' => 6,
                            'effective_from' => '2026-01-01',
                            'effective_to' => null,
                            'row_version' => 1,
                            'jurisdiction' => 'czech_regime_verified',
                            'foreign_country_code' => null,
                            'jurisdiction_evidence_reference' => null,
                            'a1_status' => 'not_applicable',
                            'a1_certificate_reference' => null,
                            'a1_valid_until' => null,
                        ],
                        'working_pensioner_discount' => null,
                    ],
                ],
                'employments' => [[
                    'employment' => [
                        'id' => 84,
                        'employee_id' => 42,
                        'relation_type' => $relationType,
                        'start_date' => '2026-01-01',
                        'actual_start_date' => '2026-01-01',
                        'end_date' => null,
                        'monthly_gross_minor' => $amountMinor,
                    ],
                    'term' => [
                        'id' => 99,
                        'effective_from' => '2026-01-01',
                        'effective_to' => null,
                        'social_insurance_participation' => 'automatic',
                        'health_insurance_participation' => 'automatic',
                        'tax_regime' => 'advance',
                        'tax_declaration_signed' => false,
                    ],
                    'inputs' => [[
                        'id' => 420,
                        'amount_minor' => $amountMinor,
                        'source_period_start' => null,
                        'component' => [
                            'code' => 'ODMENA_DPP',
                            'tax_treatment' => 'included',
                            'social_participation_treatment' => 'included',
                            'social_treatment' => 'included',
                            'health_participation_treatment' => 'included',
                            'health_treatment' => 'included',
                        ],
                    ]],
                ]],
            ]],
        ];
    }
}
