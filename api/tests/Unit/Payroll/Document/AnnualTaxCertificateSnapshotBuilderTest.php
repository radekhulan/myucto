<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\Document;

use MyInvoice\Service\Payroll\Document\AnnualTaxCertificateSnapshotBuilder;
use MyInvoice\Service\Payroll\Document\PayrollDocumentKind;
use PHPUnit\Framework\TestCase;

final class AnnualTaxCertificateSnapshotBuilderTest extends TestCase
{
    public function testMapsAdvanceAndWithholdingRegimesWithoutMixingThem(): void
    {
        $builder = (new \ReflectionClass(
            AnnualTaxCertificateSnapshotBuilder::class,
        ))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(
            AnnualTaxCertificateSnapshotBuilder::class,
            'monthAmounts',
        );
        $person = self::person();
        $inputPerson = self::inputPerson();

        $advance = $method->invoke(
            $builder,
            $person,
            $inputPerson,
            PayrollDocumentKind::TaxableIncomeAdvanceCertificate,
            2026,
        );
        self::assertSame(10_000_000, $advance['income_minor_units']);
        self::assertSame(1_250_000, $advance['tax_minor_units']);
        self::assertSame(50_000, $advance['tax_bonus_minor_units']);
        self::assertSame(7_000_000, $advance['expected_net_minor_units']);

        $withholding = $method->invoke(
            $builder,
            $person,
            $inputPerson,
            PayrollDocumentKind::TaxableIncomeWithholdingCertificate,
            2026,
        );
        self::assertSame(2_000_000, $withholding['income_minor_units']);
        self::assertSame(300_000, $withholding['tax_minor_units']);
        self::assertSame(0, $withholding['tax_bonus_minor_units']);
    }

    public function testSeparateAdvanceAndRetroactiveDeclarationDoNotDuplicateIncome(): void
    {
        $builder = (new \ReflectionClass(AnnualTaxCertificateSnapshotBuilder::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod($builder, 'monthAmounts');
        $person = self::person();
        $person['statutory']['income_tax']['separate_base_regime'] = 'separate-advance';
        $person['statutory']['income_tax']['separate_base_income_minor_units'] = 2_000_000;
        $income = PayrollDocumentKind::TaxableIncomeAdvanceCertificate;
        $separate = PayrollDocumentKind::TaxableIncomeWithholdingCertificate;
        $input = self::inputPerson();
        $regular = $method->invoke($builder, $person, $input, $income, 2027);
        $other = $method->invoke($builder, $person, $input, $separate, 2027);
        self::assertSame(10_000_000, $regular['income_minor_units']);
        self::assertSame(1_250_000, $regular['tax_minor_units']);
        self::assertSame(2_000_000, $other['income_minor_units']);
        self::assertSame(300_000, $other['tax_minor_units']);
        $linked = ['base_minor_units' => 2_000_000, 'advance_tax_minor_units' => 300_000];
        $input['statutory_evidence']['income_tax']['declaration']['status'] = 'not-signed';
        $regular = $method->invoke($builder, $person, $input, $income, 2027, $linked);
        $other = $method->invoke($builder, $person, $input, $separate, 2027, $linked);
        self::assertSame(12_000_000, $regular['income_minor_units']);
        self::assertSame(1_550_000, $regular['tax_minor_units']);
        self::assertSame('signed', $regular['tax_evidence']['declaration']['status']);
        self::assertSame(0, $other['income_minor_units']);
        self::assertSame(0, $other['tax_minor_units']);
    }

    public function testBothGroupsWithHellersCountActualIncomeOnRetroactiveSignature(): void
    {
        $builder = (new \ReflectionClass(AnnualTaxCertificateSnapshotBuilder::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod($builder, 'monthAmounts');
        $person = self::person();
        $person['statutory']['income_tax']['withholding_base_minor_units'] = 1_000_000;
        $person['statutory']['income_tax']['withholding_tax_minor_units'] = 150_000;
        $person['statutory']['income_tax']['withholding_groups'] = [
            ['group' => 'dpp', 'unrounded_base_minor_units' => 600_050],
            ['group' => 'other', 'unrounded_base_minor_units' => 400_050],
        ];
        $linked = ['base_minor_units' => 1_000_100, 'advance_tax_minor_units' => 150_000];
        $amounts = $method->invoke(
            $builder, $person, self::inputPerson(), PayrollDocumentKind::TaxableIncomeAdvanceCertificate, 2026, $linked,
        );
        self::assertSame(11_000_100, $amounts['income_minor_units']);
        self::assertSame(1_400_000, $amounts['tax_minor_units']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('certificateKinds')]
    public function testMonthlyIncomeMayHaveHellersButTheTaxMayNot(PayrollDocumentKind $kind, int $year, string $incomePath): void
    {
        $builder = (new \ReflectionClass(AnnualTaxCertificateSnapshotBuilder::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod($builder, 'monthAmounts');
        $person = self::person();
        $input = self::inputPerson();
        if ($incomePath === 'advance') {
            $person['statutory']['income_tax']['advance_tax']['taxable_income_minor_units'] = 4_043_050;
        } else {
            $person['statutory']['income_tax']['separate_base_income_minor_units'] = 4_043_050;
            $person['statutory']['income_tax']['separate_base_regime'] = 'separate-advance';
            $person['statutory']['income_tax']['calculation_date'] = "{$year}-01-31";
            $input['statutory_evidence']['income_tax']['declaration']['status'] = 'not-signed';
        }
        self::assertSame(4_043_050, $method->invoke($builder, $person, $input, $kind, $year)['income_minor_units']);

        $person['statutory']['net_pay']['advance_tax_minor_units'] += 50;
        $person['statutory']['net_pay']['withholding_tax_minor_units'] += 50;
        $person['statutory']['income_tax']['withholding_tax_minor_units'] += 50;
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('daň nelze vykázat v celých Kč');
        $method->invoke($builder, $person, $input, $kind, $year);
    }

    public static function certificateKinds(): iterable
    {
        yield '5460' => [PayrollDocumentKind::TaxableIncomeAdvanceCertificate, 2026, 'advance'];
        yield '5460/A za 2027' => [PayrollDocumentKind::TaxableIncomeWithholdingCertificate, 2027, 'separate'];
    }

    public function testSingleProductUsesAppliedAmountAndUnclassifiedPensionCannotBeReportedAsZero(): void
    {
        $method = new \ReflectionMethod(AnnualTaxCertificateSnapshotBuilder::class, 'productDeductions');
        $trace = ['non_taxable' => [
            'claimed_by_kind' => ['long_term_investment' => 6_000_000],
            'retirement_and_care' => ['deducted_minor_units' => 4_800_000],
        ]];
        self::assertSame(4_800_000, $method->invoke(null, $trace)['long_term_investment_product']);
        $trace['non_taxable']['claimed_by_kind'] = ['pension_savings' => 6_000_000];
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('rozpis penzijních produktů');
        $method->invoke(null, $trace);
    }

    public function testNonresidentStudentCanHaveAnAdvanceCertificate(): void
    {
        $builder = (new \ReflectionClass(AnnualTaxCertificateSnapshotBuilder::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod($builder, 'supportedInputEvidence');
        $input = self::inputPerson();
        $input['statutory_evidence']['income_tax']['residence'] = ['residence' => 'non-resident', 'country_code' => 'US'];
        $input['statutory_evidence']['income_tax']['credit_claims'][] = [
            'credit_kind' => 'student-doctoral',
            'evidence_status' => 'verified',
        ];
        $evidence = $method->invoke($builder, $input, PayrollDocumentKind::TaxableIncomeAdvanceCertificate, 2027);
        self::assertSame('student-doctoral', $evidence['credit_claims'][1]['credit_kind']);
    }

    public function testRejectsBackpayThatCannotBeSplitIntoOfficialRows(): void
    {
        $builder = (new \ReflectionClass(
            AnnualTaxCertificateSnapshotBuilder::class,
        ))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(
            AnnualTaxCertificateSnapshotBuilder::class,
            'monthAmounts',
        );
        $input = self::inputPerson();
        $input['employments'][0]['inputs'][0]['component']['component_kind']
            = 'backpay';

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Doplatek');
        $method->invoke(
            $builder,
            self::person(),
            $input,
            PayrollDocumentKind::TaxableIncomeAdvanceCertificate,
            2026,
        );
    }

    /**
     * Druh složky si účetní volí volně, takže příspěvek na doplňkové penzijní
     * spoření nebo DIP může být klidně `other`. Jediné, co ho spolehlivě
     * označí, je zákonný koš § 6 odst. 9 písm. m) zmrazený u vstupu — a přesně
     * ten patří na řádek 10 tiskopisu, který snapshot neumí naplnit.
     */
    public function testRejectsOldAgeSavingsBasketRegardlessOfComponentKind(): void
    {
        $builder = (new \ReflectionClass(
            AnnualTaxCertificateSnapshotBuilder::class,
        ))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(
            AnnualTaxCertificateSnapshotBuilder::class,
            'monthAmounts',
        );
        $input = self::inputPerson();
        $input['employments'][0]['inputs'][0]['component']['component_kind']
            = 'other';
        $input['employments'][0]['inputs'][0]['benefit_basket']
            = 'old_age_savings';

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('řádku 10');
        $method->invoke(
            $builder,
            self::person(),
            $input,
            PayrollDocumentKind::TaxableIncomeAdvanceCertificate,
            2026,
        );
    }

    /**
     * Doplatek za minulý rok (řádky 4 a 7) se nemusí jmenovat `backpay` —
     * pozná se podle období původu, ne podle druhu složky.
     */
    public function testRejectsPriorYearSourcePeriodOnAnyComponentKind(): void
    {
        $builder = (new \ReflectionClass(
            AnnualTaxCertificateSnapshotBuilder::class,
        ))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(
            AnnualTaxCertificateSnapshotBuilder::class,
            'monthAmounts',
        );
        $input = self::inputPerson();
        $input['employments'][0]['inputs'][0]['component']['component_kind']
            = 'bonus';
        $input['employments'][0]['inputs'][0]['source_period_start']
            = '2025-12-01';

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Doplatek');
        $method->invoke(
            $builder,
            self::person(),
            $input,
            PayrollDocumentKind::TaxableIncomeAdvanceCertificate,
            2026,
        );
    }

    /** Doplatek v rámci TÉHOŽ roku na řádek 4 nepatří a potvrzení neblokuje. */
    public function testAcceptsSameYearSourcePeriod(): void
    {
        $builder = (new \ReflectionClass(
            AnnualTaxCertificateSnapshotBuilder::class,
        ))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(
            AnnualTaxCertificateSnapshotBuilder::class,
            'monthAmounts',
        );
        $input = self::inputPerson();
        $input['employments'][0]['inputs'][0]['source_period_start']
            = '2026-03-01';

        $amounts = $method->invoke(
            $builder,
            self::person(),
            $input,
            PayrollDocumentKind::TaxableIncomeAdvanceCertificate,
            2026,
        );

        self::assertSame(10_000_000, $amounts['income_minor_units']);
    }

    public function testRejectsNonCashIncomeWithoutActualReceiptEvidence(): void
    {
        $builder = (new \ReflectionClass(
            AnnualTaxCertificateSnapshotBuilder::class,
        ))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(
            AnnualTaxCertificateSnapshotBuilder::class,
            'monthAmounts',
        );
        $person = self::person();
        $person['statutory']['net_pay']['non_cash_income_minor_units'] = 10_000;

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Nepeněžní');
        $method->invoke(
            $builder,
            $person,
            self::inputPerson(),
            PayrollDocumentKind::TaxableIncomeAdvanceCertificate,
            2026,
        );
    }

    public function testRejectsMissingDeclarationEvidenceForAdvanceCertificate(): void
    {
        $builder = (new \ReflectionClass(
            AnnualTaxCertificateSnapshotBuilder::class,
        ))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(
            AnnualTaxCertificateSnapshotBuilder::class,
            'monthAmounts',
        );
        $input = self::inputPerson();
        unset($input['statutory_evidence']['income_tax']['declaration']);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Prohlášení');
        $method->invoke(
            $builder,
            self::person(),
            $input,
            PayrollDocumentKind::TaxableIncomeAdvanceCertificate,
            2026,
        );
    }

    public function testRejectsUnverifiedDeclarationEvidenceForAdvanceCertificate(): void
    {
        $builder = (new \ReflectionClass(
            AnnualTaxCertificateSnapshotBuilder::class,
        ))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(
            AnnualTaxCertificateSnapshotBuilder::class,
            'monthAmounts',
        );
        $input = self::inputPerson();
        $input['statutory_evidence']['income_tax']['declaration']['status'] =
            'unverified';

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Prohlášení');
        $method->invoke(
            $builder,
            self::person(),
            $input,
            PayrollDocumentKind::TaxableIncomeAdvanceCertificate,
            2026,
        );
    }

    public function testAcceptsDocumentedDisabilityAndChildEvidence(): void
    {
        $builder = (new \ReflectionClass(
            AnnualTaxCertificateSnapshotBuilder::class,
        ))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(
            AnnualTaxCertificateSnapshotBuilder::class,
            'supportedInputEvidence',
        );
        $input = self::inputPerson();
        $input['statutory_evidence']['income_tax']['credit_claims'][] = [
            'credit_kind' => 'disability-extended',
            'evidence_status' => 'verified',
        ];
        $input['statutory_evidence']['income_tax']['child_claims'][] = [
            'child_reference' => 'dependant-7',
            'child_order' => 1,
            'ztp_p' => true,
            'evidence_status' => 'verified',
            'shared_household_confirmed' => true,
            'other_claimant_excluded' => true,
        ];

        $evidence = $method->invoke(
            $builder,
            $input,
            PayrollDocumentKind::TaxableIncomeAdvanceCertificate,
            2026,
        );

        self::assertSame([
            'status' => 'czech-resident',
            'country_code' => 'CZ',
        ], $evidence['residence']);
        self::assertSame(
            ['taxpayer', 'disability-extended'],
            array_column($evidence['credit_claims'], 'credit_kind'),
        );
        self::assertSame('dependant-7', $evidence['child_claims'][0]['child_reference']);
    }

    /**
     * Dítě „N" zvýhodnění u tohoto plátce nezakládá (uplatňuje ho jiná osoba),
     * do řádku 11 potvrzení proto nepatří. Bez opravy ho kontrola doložení
     * odmítla kvůli chybějícímu „nikdo jiný neuplatňuje" a potvrzení nevzniklo.
     */
    public function testChildClaimedByOtherIsNotACertificateChild(): void
    {
        $builder = (new \ReflectionClass(
            AnnualTaxCertificateSnapshotBuilder::class,
        ))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(
            AnnualTaxCertificateSnapshotBuilder::class,
            'supportedInputEvidence',
        );
        $input = self::inputPerson();
        $input['statutory_evidence']['income_tax']['child_claims'] = [
            [
                'child_reference' => 'dependant-7',
                'child_order' => 1,
                'credit_status' => 'claimed_by_other',
                'ztp_p' => false,
                'evidence_status' => 'verified',
                'shared_household_confirmed' => true,
                'other_claimant_excluded' => false,
            ],
            [
                'child_reference' => 'dependant-8',
                'child_order' => 2,
                'ztp_p' => false,
                'evidence_status' => 'verified',
                'shared_household_confirmed' => true,
                'other_claimant_excluded' => true,
            ],
        ];

        $evidence = $method->invoke(
            $builder,
            $input,
            PayrollDocumentKind::TaxableIncomeAdvanceCertificate,
            2026,
        );

        self::assertSame(
            [['child_reference' => 'dependant-8', 'child_order' => 2, 'ztp_p' => false]],
            $evidence['child_claims'],
        );
    }

    public function testAcceptsDocumentedEeaNonresidentWithoutResidentOnlyCredits(): void
    {
        $builder = (new \ReflectionClass(
            AnnualTaxCertificateSnapshotBuilder::class,
        ))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(
            AnnualTaxCertificateSnapshotBuilder::class,
            'supportedInputEvidence',
        );
        $input = self::inputPerson();
        $input['statutory_evidence']['income_tax']['residence'] = [
            'residence' => 'non-resident',
            'country_code' => 'SK',
        ];

        $evidence = $method->invoke(
            $builder,
            $input,
            PayrollDocumentKind::TaxableIncomeWithholdingCertificate,
            2026,
        );

        self::assertSame([
            'status' => 'non-resident',
            'country_code' => 'SK',
        ], $evidence['residence']);
    }

    public function testWithholdingCertificateRejectsNonresidentOutsideEuAndEea(): void
    {
        $builder = (new \ReflectionClass(
            AnnualTaxCertificateSnapshotBuilder::class,
        ))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(
            AnnualTaxCertificateSnapshotBuilder::class,
            'supportedInputEvidence',
        );
        $input = self::inputPerson();
        $input['statutory_evidence']['income_tax']['residence'] = [
            'residence' => 'non-resident',
            'country_code' => 'US',
        ];

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('EU nebo EHP');
        $method->invoke(
            $builder,
            $input,
            PayrollDocumentKind::TaxableIncomeWithholdingCertificate,
            2026,
        );
    }

    /** @return array<string,mixed> */
    private static function person(): array
    {
        return [
            'statutory' => [
                'status' => 'calculated',
                'income_tax' => [
                    'status' => 'calculated',
                    'advance_tax' => [
                        'taxable_income_minor_units' => 10_000_000,
                    ],
                    'withholding_base_minor_units' => 2_000_000,
                    'withholding_tax_minor_units' => 300_000,
                ],
                'net_pay' => [
                    'non_cash_income_minor_units' => 0,
                    'advance_tax_minor_units' => 1_250_000,
                    'withholding_tax_minor_units' => 300_000,
                    'tax_bonus_minor_units' => 50_000,
                ],
            ],
            'payable_after_enforcement_minor' => 7_000_000,
        ];
    }

    /** @return array<string,mixed> */
    private static function inputPerson(): array
    {
        return [
            'statutory_evidence' => [
                'income_tax' => [
                    'declaration' => [
                        'status' => 'signed',
                        'effective_from' => '2026-01-01',
                        'effective_to' => null,
                    ],
                    'residence' => [
                        'residence' => 'czech-resident',
                        'country_code' => 'CZ',
                    ],
                    'credit_claims' => [[
                        'credit_kind' => 'taxpayer',
                        'evidence_status' => 'verified',
                    ]],
                    'child_claims' => [],
                ],
            ],
            'employments' => [[
                'inputs' => [[
                    'amount_minor' => 12_000_000,
                    'source_period_start' => null,
                    // Tvar, který do zmrazeného snapshotu reálně píše
                    // PayrollComponentDefinition::snapshot() — klíč
                    // `component_kind`, ne `kind`, a koš osvobození vedle
                    // složky, ne uvnitř ní.
                    'component' => ['component_kind' => 'base_wage'],
                ]],
            ]],
        ];
    }
}
