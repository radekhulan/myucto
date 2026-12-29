<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\Submission;

use MyInvoice\Service\Payroll\IncomeTax\TaxCreditKind;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzPreparationSnapshot;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzPreparationSnapshotBuilder;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzPreparationSnapshotException;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzPvpojPreview;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzScenario1DocumentResolver;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzVerifiedPreparationSnapshot;
use PHPUnit\Framework\TestCase;

final class JmhzScenario1DocumentResolverTest extends TestCase
{
    public function testSourceReadyV4RemainsBlockedByUnfrozenLegalDecisions(): void
    {
        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $this->preparation(),
            $this->pvpoj(),
        );

        self::assertSame('blocked', $resolution->status());
        self::assertNotNull($resolution->candidate);
        self::assertSame(
            [
                'jmhz_attribute_10116_unresolved',
                'jmhz_attribute_10546_unresolved',
                'jmhz_interaction_in13_unresolved',
                'jmhz_interaction_in28_unresolved',
                'jmhz_interaction_in30_unresolved',
            ],
            array_column(
                array_map(
                    static fn ($blocker): array => $blocker->toArray(),
                    $resolution->blockers,
                ),
                'code',
            ),
        );
        self::assertSame(
            ['IN13' => null, 'IN28' => null, 'IN30' => null, 'IN36' => null],
            $resolution->candidate->payload['interactions'],
        );
        self::assertSame(
            ['10328' => 1000, '10329' => 1000, '10330' => 0, '10331' => 0],
            $resolution->candidate->payload['people'][0]['employments'][0]
                ['earnings_by_attribute_czk'],
        );
        self::assertSame(
            $resolution->candidate->sha256(),
            (new JmhzScenario1DocumentResolver())
                ->resolve($this->preparation(), $this->pvpoj())
                ->candidate?->sha256(),
        );
    }

    public function testV5UsesImmutableOrdinaryEvidenceWithoutUnresolvedBlockers(): void
    {
        $preparation = $this->preparation();
        $payload = $preparation->payload;
        $payload['schema_reference'] = JmhzPreparationSnapshot::CURRENT_SCHEMA_REFERENCE;
        $payload['builder_version'] = JmhzPreparationSnapshotBuilder::BUILDER_VERSION;
        unset($payload['scope']['scenario_key']);
        $payload['scope']['scenario_set'] = ['scenario_1'];
        $payload['ordinary_evidence'] = [[
            'scope' => ['employee_id' => 11, 'employment_id' => 101],
            'attribute_values' => ['10116' => false, '10546' => false],
        ]];
        $payload['source_versions']['ordinary_evidence'] = [[
            'employment_id' => 101,
            'id' => 601,
            'source_manifest_sha256' => str_repeat('4', 64),
            'snapshot_fingerprint' => str_repeat('5', 64),
        ]];
        $preparation = new JmhzVerifiedPreparationSnapshot(
            $preparation->id,
            $preparation->supplierId,
            $preparation->environment,
            $preparation->runId,
            $preparation->sourceRevisionId,
            $preparation->revisionNo,
            $preparation->periodStart,
            $preparation->periodEnd,
            $preparation->scenarioKey,
            JmhzPreparationSnapshotBuilder::BUILDER_VERSION,
            $preparation->sourceManifestSha256,
            $preparation->readinessSha256,
            $preparation->snapshotFingerprint,
            $preparation->manifest,
            $preparation->readiness,
            $payload,
        );

        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $preparation,
            $this->pvpoj(),
        );

        self::assertSame('resolved', $resolution->status());
        self::assertSame([], $resolution->blockers);
        self::assertSame(
            'scenario_1',
            $resolution->candidate?->payload['scope']['scenario_key'] ?? null,
        );
        self::assertSame(
            ['IN13' => false, 'IN28' => false, 'IN30' => false, 'IN36' => false],
            $resolution->candidate?->payload['interactions'],
        );
        self::assertFalse(
            $resolution->candidate?->payload['people'][0]['summary']['deductions_recorded'],
        );
        self::assertFalse(
            $resolution->candidate?->payload['people'][0]['summary']
                ['taxpayer_declaration_signed'],
        );
        self::assertSame(
            [
                'base' => 1000,
                'computed' => 150,
                'after_credits' => 150,
                'bonus' => 0,
                'taxable_income' => 1000,
            ],
            $resolution->candidate?->payload['people'][0]['summary']
                ['advance_tax_czk'],
        );
        self::assertSame(
            ['advance_tax_after_credits' => 150, 'tax_bonus' => 0],
            $resolution->candidate?->payload['employer']['summary_totals'],
        );
        self::assertSame(
            [
                'assessment_base_czk' => 1000,
                'reported_income_czk' => 1000,
                'paragraph5_letter' => 'a',
            ],
            $resolution->candidate?->payload['people'][0]['employments'][0]['social_base'],
        );
    }

    /**
     * Jediný vykázaný vztah osoby je ve formuláři primární (10495), i když ho
     * evidence vede jako vedlejší — viz JmhzPrimaryEmployment.
     */
    public function testSoleSecondaryEmploymentIsReportedAsPrimary(): void
    {
        $preparation = $this->preparation();
        $payload = $preparation->payload;
        $payload['schema_reference'] = JmhzPreparationSnapshot::CURRENT_SCHEMA_REFERENCE;
        $payload['builder_version'] = JmhzPreparationSnapshotBuilder::BUILDER_VERSION;
        unset($payload['scope']['scenario_key']);
        $payload['scope']['scenario_set'] = ['scenario_1'];
        $payload['ordinary_evidence'] = [[
            'scope' => ['employee_id' => 11, 'employment_id' => 101],
            'attribute_values' => ['10116' => false, '10546' => false],
        ]];
        $payload['source_versions']['ordinary_evidence'] = [[
            'employment_id' => 101,
            'id' => 601,
            'source_manifest_sha256' => str_repeat('4', 64),
            'snapshot_fingerprint' => str_repeat('5', 64),
        ]];
        self::assertCount(1, $payload['people'][0]['employments']);
        $payload['people'][0]['employments'][0]['employment']['is_primary'] = false;
        $preparation = new JmhzVerifiedPreparationSnapshot(
            $preparation->id,
            $preparation->supplierId,
            $preparation->environment,
            $preparation->runId,
            $preparation->sourceRevisionId,
            $preparation->revisionNo,
            $preparation->periodStart,
            $preparation->periodEnd,
            $preparation->scenarioKey,
            JmhzPreparationSnapshotBuilder::BUILDER_VERSION,
            $preparation->sourceManifestSha256,
            $preparation->readinessSha256,
            $preparation->snapshotFingerprint,
            $preparation->manifest,
            $preparation->readiness,
            $payload,
        );

        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $preparation,
            $this->pvpoj(),
        );

        self::assertSame([], $resolution->blockers);
        self::assertTrue(
            $resolution->candidate?->payload['people'][0]['employments'][0]['primary'],
        );
    }

    /**
     * ČSSZ (potvrzeno v úřední diskuzi k JMHZ): čistý příjem (10344) NIKDY
     * nesmí být záporný, hlásí se jako 0. Šířeji (sdělení ČSSZ výrobcům SW,
     * do 31. 12. 2026) totéž platí pro mzdu a její rozpad (10328–10331) a
     * úhrn příjmů (10286) — přeplatek dovolené nebo doplatek zdravotního
     * pojištění po celoměsíční nemoci nesmí hlášení zablokovat, jen se
     * vykáže nulou. Viz JmhzScenario1DocumentResolver::wholeCzk() a
     * self::NEGATIVE_INCOME_REPORTED_AS_ZERO.
     */
    public function testNegativeIncomeAttributesAreReportedAsZeroInsteadOfBlocking(): void
    {
        $preparation = $this->preparation();
        $payload = $preparation->payload;
        $payload['schema_reference'] = JmhzPreparationSnapshot::CURRENT_SCHEMA_REFERENCE;
        $payload['builder_version'] = JmhzPreparationSnapshotBuilder::BUILDER_VERSION;
        unset($payload['scope']['scenario_key']);
        $payload['scope']['scenario_set'] = ['scenario_1'];
        $payload['ordinary_evidence'] = [[
            'scope' => ['employee_id' => 11, 'employment_id' => 101],
            'attribute_values' => ['10116' => false, '10546' => false],
        ]];
        $payload['source_versions']['ordinary_evidence'] = [[
            'employment_id' => 101,
            'id' => 601,
            'source_manifest_sha256' => str_repeat('4', 64),
            'snapshot_fingerprint' => str_repeat('5', 64),
        ]];
        // Přeplatek dovolené promítnutý do mzdy: rozúčtovaná mzda (10328) i
        // úhrn příjmů (10286) i čistý příjem (10344) vyjdou záporně.
        $payload['people'][0]['person_summary']['totals']['jmhz_amount_minor'] = -50_000;
        $payload['people'][0]['person_summary']['statutory']['net_pay']
            ['net_before_deductions_minor_units'] = -13_500;
        $payload['people'][0]['employments'][0]['earnings_by_attribute_minor']['10328'] = -100_000;
        $preparation = $this->withVersionedPayload(
            $preparation,
            JmhzPreparationSnapshotBuilder::BUILDER_VERSION,
            $payload,
        );

        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $preparation,
            $this->pvpoj(),
        );

        self::assertSame('resolved', $resolution->status());
        self::assertSame([], $resolution->blockers);
        self::assertSame(
            0,
            $resolution->candidate?->payload['people'][0]['summary']['income_total_czk'],
        );
        self::assertSame(
            0,
            $resolution->candidate?->payload['people'][0]['summary']['net_income_czk'],
        );
        self::assertSame(
            0,
            $resolution->candidate?->payload['people'][0]['employments'][0]
                ['earnings_by_attribute_czk']['10328'],
        );
    }

    /**
     * 10344 podle pokynů MPSV: zdaňovaný příjem (i nepeněžní) po pojistném
     * a záloze, BEZ daňového bonusu a bez osvobozeného stravenkového
     * paušálu. Čistá mzda pro srážky (`net_before_deductions`) nese bonus
     * i paušál, ale zdanitelný oběd ne — do hlášení nepatří.
     */
    public function testNetIncomeIsTaxableIncomeAfterContributionsWithoutTaxBonus(): void
    {
        $payload = $this->currentPayload();
        $person = &$payload['people'][0];
        $tax = &$person['person_summary']['statutory']['income_tax'];
        $tax['advance_tax']['taxable_income_minor_units'] = 105_000;
        $tax['advance_tax']['rounded_tax_base_minor_units'] = 105_000;
        $tax['advance_tax']['tax_before_credits_minor_units'] = 15_750;
        $tax['advance_tax']['child_credit_minor_units'] = 20_000;
        $tax['advance_tax']['tax_after_credits_minor_units'] = 0;
        $tax['advance_tax']['tax_bonus_minor_units'] = 4_250;
        unset($tax);
        // Peněžní 100 000 + paušál 3 000 − 7 100 − 4 500 − 0 + bonus 4 250.
        $person['person_summary']['statutory']['net_pay']['net_before_deductions_minor_units'] = 95_650;
        $person['employments'][0]['calculation'] = [
            'employment_id' => 101,
            'inputs' => [
                $this->calculationInput(1, 'MZDA_MESICNI', 100_000, 100_000),
                $this->calculationInput(2, 'STRAVOVANI_ZDANITELNE', 5_000, 5_000),
                $this->calculationInput(3, 'PRISPEVEK_STRAVOVANI', 3_000, 0),
            ],
        ];
        unset($person);

        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $this->withVersionedPayload(
                $this->preparation(),
                JmhzPreparationSnapshotBuilder::BUILDER_VERSION,
                $payload,
            ),
            $this->pvpoj(),
        );

        // 105 000 − 7 100 − 4 500 − 0 = 93 400 haléřů.
        self::assertSame(
            934,
            $resolution->candidate?->payload['people'][0]['summary']['net_income_czk'],
        );
    }

    /**
     * Náhrada mzdy při nemoci je v číselníku složek osvobozená, pokyny
     * MPSV ji ale do 10344 výslovně zahrnují („patří sem i příjmy podle
     * § 192 ZP").
     */
    public function testNetIncomeIncludesExemptSicknessCompensation(): void
    {
        $payload = $this->currentPayload();
        $payload['people'][0]['employments'][0]['calculation'] = [
            'employment_id' => 101,
            'inputs' => [
                $this->calculationInput(1, 'MZDA_MESICNI', 100_000, 100_000),
                $this->calculationInput(2, 'NAHRADA_MZDY_DPN', 20_000, 0),
            ],
        ];

        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $this->withVersionedPayload(
                $this->preparation(),
                JmhzPreparationSnapshotBuilder::BUILDER_VERSION,
                $payload,
            ),
            $this->pvpoj(),
        );

        // 100 000 + 20 000 − 7 100 − 4 500 − 15 000 = 93 400 haléřů.
        self::assertSame(
            934,
            $resolution->candidate?->payload['people'][0]['summary']['net_income_czk'],
        );
    }

    /**
     * Srážková daň u dohody bez prohlášení se odečítá stejně jako záloha;
     * měsíc bez příjmu s doplatkem zdravotního pojištění vyjde záporně
     * a vykáže se nulou.
     */
    public function testNetIncomeDeductsWithholdingTaxAndNeverGoesNegative(): void
    {
        $payload = $this->currentPayload();
        $tax = &$payload['people'][0]['person_summary']['statutory']['income_tax'];
        $tax['advance_tax'] = [
            'taxable_income_minor_units' => 0,
            'rounded_tax_base_minor_units' => 0,
            'tax_before_credits_minor_units' => 0,
            'non_refundable_credits_minor_units' => 0,
            'child_credit_minor_units' => 0,
            'tax_after_credits_minor_units' => 0,
            'tax_bonus_minor_units' => 0,
        ];
        $tax['withholding_base_minor_units'] = 600_000;
        $tax['withholding_tax_minor_units'] = 90_000;
        $tax['withholding_groups'] = [['group' => 'dpp']];
        unset($tax);
        $payload['people'][0]['person_summary']['statutory']['social_insurance']
            ['employee_contribution_minor_units'] = 0;
        $payload['people'][0]['person_summary']['statutory']['health_insurance']
            ['employee_contribution_minor_units'] = 0;
        $payload['people'][0]['employments'][0]['calculation'] = [
            'employment_id' => 101,
            'inputs' => [$this->calculationInput(1, 'ODMENA_DPP', 600_000, 600_000)],
        ];
        $withholding = (new JmhzScenario1DocumentResolver())->resolve(
            $this->withVersionedPayload(
                $this->preparation(),
                JmhzPreparationSnapshotBuilder::BUILDER_VERSION,
                $payload,
            ),
            $this->pvpoj(),
        );
        // 6 000 − 900 Kč.
        self::assertSame(
            5_100,
            $withholding->candidate?->payload['people'][0]['summary']['net_income_czk'],
        );

        $empty = $this->currentPayload();
        $tax = &$empty['people'][0]['person_summary']['statutory']['income_tax'];
        $tax['advance_tax']['taxable_income_minor_units'] = 0;
        $tax['advance_tax']['rounded_tax_base_minor_units'] = 0;
        $tax['advance_tax']['tax_before_credits_minor_units'] = 0;
        $tax['advance_tax']['tax_after_credits_minor_units'] = 0;
        unset($tax);
        $empty['people'][0]['person_summary']['statutory']['social_insurance']
            ['employee_contribution_minor_units'] = 0;
        $empty['people'][0]['person_summary']['statutory']['health_insurance']
            ['employee_contribution_minor_units'] = 302_400;
        $empty['people'][0]['employments'][0]['calculation'] = [
            'employment_id' => 101,
            'inputs' => [],
        ];
        $withoutIncome = (new JmhzScenario1DocumentResolver())->resolve(
            $this->withVersionedPayload(
                $this->preparation(),
                JmhzPreparationSnapshotBuilder::BUILDER_VERSION,
                $empty,
            ),
            $this->pvpoj(),
        );
        self::assertSame(
            0,
            $withoutIncome->candidate?->payload['people'][0]['summary']['net_income_czk'],
        );
    }

    /** @return array<string,mixed> */
    private function calculationInput(int $id, string $code, int $amount, int $taxBase): array
    {
        return [
            'input_id' => $id,
            'component_code' => $code,
            'totals' => [
                'source_amount_minor' => $amount,
                'cash_payable_minor' => $amount,
                'tax_base_minor' => $taxBase,
                'social_base_minor' => $taxBase,
                'health_base_minor' => $taxBase,
                'average_earning_base_minor' => 0,
                'enforcement_base_minor' => $amount,
                'jmhz_amount_minor' => $amount,
            ],
        ];
    }

    /**
     * Payload aktuální verze přípravy s úplnou ordinary evidence.
     *
     * @return array<string,mixed>
     */
    private function currentPayload(): array
    {
        $payload = $this->preparation()->payload;
        $payload['schema_reference'] = JmhzPreparationSnapshot::CURRENT_SCHEMA_REFERENCE;
        $payload['builder_version'] = JmhzPreparationSnapshotBuilder::BUILDER_VERSION;
        unset($payload['scope']['scenario_key']);
        $payload['scope']['scenario_set'] = ['scenario_1'];
        $payload['ordinary_evidence'] = [[
            'scope' => ['employee_id' => 11, 'employment_id' => 101],
            'attribute_values' => ['10116' => false, '10546' => false],
        ]];
        $payload['source_versions']['ordinary_evidence'] = [[
            'employment_id' => 101,
            'id' => 601,
            'source_manifest_sha256' => str_repeat('4', 64),
            'snapshot_fingerprint' => str_repeat('5', 64),
        ]];

        return $payload;
    }

    public function testEmptyScenarioSetExplainsMissingActivityOnlyForSelectedOffice(): void
    {
        $base = $this->multiOfficePreparation();
        $payload = $base->payload;
        $payload['scope']['scenario_set'] = [];
        $payload['readiness_issues'] = [
            ['code' => 'jmhz_scenario_activity_code_missing', 'entity_type' => 'employment', 'entity_id' => 101, 'attribute_ids' => ['10239']],
            ['code' => 'jmhz_scenario_activity_code_missing', 'entity_type' => 'employment', 'entity_id' => 102, 'attribute_ids' => ['10239']],
        ];
        $preparation = $this->withVersionedPayload(
            $base, JmhzPreparationSnapshotBuilder::BUILDER_VERSION, $payload, ['status' => 'blocked'],
        );
        $resolution = (new JmhzScenario1DocumentResolver())->resolve($preparation, null, null, 5);
        self::assertNull($resolution->candidate);
        self::assertSame($base->periodStart, $resolution->blockedPeriodStart);
        self::assertCount(1, $resolution->blockers);
        self::assertSame('jmhz_scenario_activity_code_missing', $resolution->blockers[0]->code);
        self::assertSame(102, $resolution->blockers[0]->entityId);
    }

    public function testV11MixedScenarioPreparationCannotBecomeScenarioOneDocument(): void
    {
        $preparation = $this->preparation();
        $payload = $preparation->payload;
        $payload['schema_reference'] = JmhzPreparationSnapshot::CURRENT_SCHEMA_REFERENCE;
        $payload['builder_version'] = JmhzPreparationSnapshotBuilder::BUILDER_VERSION;
        unset($payload['scope']['scenario_key']);
        $payload['scope']['scenario_set'] = ['scenario_1', 'scenario_2'];
        $preparation = $this->withVersionedPayload(
            $preparation,
            JmhzPreparationSnapshotBuilder::BUILDER_VERSION,
            $payload,
        );

        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $preparation,
            $this->pvpoj(),
        );

        self::assertSame('blocked', $resolution->status());
        self::assertNull($resolution->candidate);
        self::assertSame(
            ['jmhz_scenario1_scope_unsupported'],
            array_map(static fn ($blocker): string => $blocker->code, $resolution->blockers),
        );
    }

    public function testV11OrdinaryAndStatutoryProfilesShareOneRegularDocument(): void
    {
        $preparation = $this->preparation();
        $payload = $preparation->payload;
        $payload['schema_reference'] = JmhzPreparationSnapshot::CURRENT_SCHEMA_REFERENCE;
        $payload['builder_version'] = JmhzPreparationSnapshotBuilder::BUILDER_VERSION;
        unset($payload['scope']['scenario_key']);
        $payload['scope']['scenario_set'] = ['scenario_1', 'scenario_3'];
        $payload['ordinary_evidence'] = [
            [
                'scope' => ['employee_id' => 11, 'employment_id' => 101],
                'attribute_values' => ['10116' => false, '10546' => false],
            ],
            [
                'scope' => ['employee_id' => 12, 'employment_id' => 102],
                'attribute_values' => ['10546' => false],
            ],
        ];
        $payload['source_versions']['ordinary_evidence'] = [
            ['employment_id' => 101],
            ['employment_id' => 102],
        ];
        $statutoryPerson = $payload['people'][0];
        $statutoryPerson['employee_id'] = 12;
        $statutoryEmployment = &$statutoryPerson['employments'][0];
        $statutoryEmployment['employment_id'] = 102;
        $statutoryEmployment['employment']['relation_type'] = 'partner_dependent';
        $statutoryEmployment['term']['activity_code'] = 'S';
        $statutoryEmployment['term']['jmhz_relationship_detail_code'] = '1';
        $statutoryEmployment['scenario_resolution'] = [
            'scenario_key' => 'scenario_3',
            'activity_code' => 'S',
            'relationship_detail_code' => '1',
        ];
        $statutoryEmployment['insurance']['relationship_id'] = 'employment:102';
        $statutoryEmployment['insurance']['participation']['relationship_id'] = 'employment:102';
        $statutoryPerson['person_summary']['statutory']['net_pay']['relationships'] = [
            ['relationship_id' => 'employment:102'],
        ];
        unset($statutoryEmployment);
        $payload['people'][] = $statutoryPerson;
        $preparation = $this->withVersionedPayload(
            $preparation,
            JmhzPreparationSnapshotBuilder::BUILDER_VERSION,
            $payload,
        );

        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $preparation,
            $this->pvpoj(),
        );

        self::assertSame('resolved', $resolution->status());
        self::assertSame([], $resolution->blockers);
        self::assertSame(
            ['scenario_1', 'scenario_3'],
            array_column(
                array_map(
                    static fn (array $person): array => $person['employments'][0]['selector'],
                    $resolution->candidate?->payload['people'] ?? [],
                ),
                'scenario_key',
            ),
        );
    }

    public function testUsesFrozenPayslipAllocationForEmployerSocialContribution(): void
    {
        $preparation = $this->preparation();
        $payload = $preparation->payload;
        unset(
            $payload['people'][0]['person_summary']['statutory']['social_insurance']
                ['employer_contribution_minor_units'],
        );
        $payload['people'][0]['person_summary']['payslip_document'] = [
            'employer_social_minor_units' => 24_800,
        ];

        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $this->withPayload($preparation, $payload),
            $this->pvpoj(),
        );

        self::assertSame(248, $resolution->candidate?->payload['people'][0]
            ['summary']['employer_social_czk']);
        self::assertNotContains(
            'jmhz_scenario1_whole_czk_required',
            array_column(
                array_map(
                    static fn ($blocker): array => $blocker->toArray(),
                    $resolution->blockers,
                ),
                'code',
            ),
        );
    }

    /**
     * Podíl firemního pojistného na osobu nese haléře (firma zaokrouhluje až
     * úhrn), kontrola 315 ČSSZ ale chce na formuláři základ krát sazba nahoru
     * na celé koruny. Haléřový podíl nesmí podání zablokovat.
     */
    public function testEmployerSocialContributionFollowsControl315InsteadOfHalereAllocation(): void
    {
        $preparation = $this->preparation();
        $payload = $preparation->payload;
        unset(
            $payload['people'][0]['person_summary']['statutory']['social_insurance']
                ['employer_contribution_minor_units'],
        );
        $payload['people'][0]['person_summary']['statutory']['social_insurance']
            ['capped_assessment_base_minor_units'] = 100_100;
        $payload['people'][0]['employments'][0]['insurance']['assessment_base_minor_units'] = 100_100;
        $payload['people'][0]['employments'][0]['insurance']['capped_assessment_base_minor_units'] = 100_100;
        $payload['people'][0]['person_summary']['payslip_document'] = [
            'employer_social_minor_units' => 24_823,
        ];

        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $this->withPayload($preparation, $payload),
            $this->pvpoj(),
        );

        // 1 001 Kč × 0,248 = 248,248 Kč → nahoru 249 Kč.
        self::assertSame(249, $resolution->candidate?->payload['people'][0]
            ['summary']['employer_social_czk']);
        self::assertNotContains(
            'jmhz_scenario1_whole_czk_required',
            array_column(
                array_map(
                    static fn ($blocker): array => $blocker->toArray(),
                    $resolution->blockers,
                ),
                'code',
            ),
        );
    }

    /** Písmeno c) § 5a je jiná sazba — podíl ve výplatní pásce ji nenahrazuje. */
    public function testEmployerSocialContributionUsesTheRateOfTheParagraph5Letter(): void
    {
        $preparation = $this->preparation();
        $payload = $preparation->payload;
        $payload['people'][0]['employments'][0]['insurance']['employer_rate_category'] = 'risk_employment';

        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $this->withPayload($preparation, $payload),
            $this->pvpoj(),
        );

        // 1 000 Kč × 0,278 (řádek 5 parametrů kontroly 315) = 278 Kč.
        self::assertSame(278, $resolution->candidate?->payload['people'][0]
            ['summary']['employer_social_czk']);
    }

    public function testHistoricalPreparationIsVerifiedButNotNormalized(): void
    {
        $preparation = $this->preparation();
        $preparation = new JmhzVerifiedPreparationSnapshot(
            $preparation->id,
            $preparation->supplierId,
            $preparation->environment,
            $preparation->runId,
            $preparation->sourceRevisionId,
            $preparation->revisionNo,
            $preparation->periodStart,
            $preparation->periodEnd,
            $preparation->scenarioKey,
            JmhzPreparationSnapshotBuilder::PREVIOUS_BUILDER_VERSION,
            $preparation->sourceManifestSha256,
            $preparation->readinessSha256,
            $preparation->snapshotFingerprint,
            $preparation->manifest,
            $preparation->readiness,
            $preparation->payload,
        );

        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $preparation,
            null,
        );

        self::assertNull($resolution->candidate);
        self::assertSame(
            'jmhz_scenario1_source_version_unsupported',
            $resolution->blockers[0]->code,
        );
    }

    public function testMissingStatutoryBranchesAndPvpojAreExplicitBlockers(): void
    {
        $preparation = $this->preparation();
        $payload = $preparation->payload;
        unset($payload['people'][0]['person_summary']['statutory']['health_insurance']);
        unset($payload['people'][0]['person_summary']['statutory']['income_tax']);
        unset($payload['people'][0]['person_summary']['statutory']['net_pay']);
        $preparation = $this->withPayload($preparation, $payload);

        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $preparation,
            null,
        );
        $codes = array_map(
            static fn ($blocker): string => $blocker->code,
            $resolution->blockers,
        );

        self::assertContains('jmhz_scenario1_health_result_not_calculated', $codes);
        self::assertContains('jmhz_scenario1_income_tax_result_not_calculated', $codes);
        self::assertContains('jmhz_scenario1_net_result_not_calculated', $codes);
        self::assertContains('jmhz_scenario1_pvpoj_unavailable', $codes);
    }

    public function testMissingHealthOrTaxIssuesEvidenceIsNotTreatedAsEmpty(): void
    {
        $preparation = $this->preparation();
        $payload = $preparation->payload;
        unset($payload['people'][0]['person_summary']['statutory']['health_insurance']['issues']);
        unset($payload['people'][0]['person_summary']['statutory']['income_tax']['issues']);

        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $this->withPayload($preparation, $payload),
            $this->pvpoj(),
        );
        $codes = array_map(
            static fn ($blocker): string => $blocker->code,
            $resolution->blockers,
        );

        self::assertContains('jmhz_scenario1_health_result_not_calculated', $codes);
        self::assertContains('jmhz_scenario1_income_tax_result_not_calculated', $codes);
        self::assertNotContains('jmhz_scenario1_net_result_not_calculated', $codes);
    }

    public function testMissingWithholdingOrDeductionKeysNeverBecomeSilentZero(): void
    {
        $preparation = $this->preparation();
        $payload = $preparation->payload;
        unset($payload['people'][0]['person_summary']['statutory']['income_tax']['withholding_tax_minor_units']);
        unset($payload['people'][0]['person_summary']['statutory']['net_pay']['deductions']);

        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $this->withPayload($preparation, $payload),
            $this->pvpoj(),
        );
        $codes = array_map(
            static fn ($blocker): string => $blocker->code,
            $resolution->blockers,
        );

        self::assertContains('jmhz_scenario1_income_tax_result_not_calculated', $codes);
        self::assertContains('jmhz_scenario1_net_result_not_calculated', $codes);
    }

    public function testMissingExplicitZeroAndHalereNeverBecomeSilentZero(): void
    {
        $preparation = $this->preparation();
        $payload = $preparation->payload;
        unset($payload['people'][0]['employments'][0]['earnings_by_attribute_minor']['10330']);
        $payload['people'][0]['employments'][0]['earnings_by_attribute_minor']['10329'] = 100_001;
        $preparation = $this->withPayload($preparation, $payload);

        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $preparation,
            $this->pvpoj(),
        );
        $codes = array_map(
            static fn ($blocker): string => $blocker->code,
            $resolution->blockers,
        );

        self::assertContains('jmhz_scenario1_earnings_vector_incomplete', $codes);
        self::assertContains('jmhz_scenario1_whole_czk_required', $codes);
        self::assertArrayNotHasKey(
            '10329',
            $resolution->candidate?->payload['people'][0]['employments'][0]
                ['earnings_by_attribute_czk'] ?? [],
        );
    }

    /**
     * Příplatek za přesčas (průměr × 25 % × hodiny) běžně vyjde s haléři.
     * XSD 1.4.3.6 i Pokyny k vyplnění 1.4.13 chtějí celé číslo, způsob
     * zaokrouhlení haléřů ale nestanoví. Resolver proto nic nezaokrouhluje
     * ani neořezává a nález nese číslo pole, aby ho šlo účetní pojmenovat.
     */
    public function testHalereInOvertimeSurchargeBlocksWithTheFieldInsteadOfRounding(): void
    {
        $preparation = $this->preparation();
        $payload = $preparation->payload;
        $payload['people'][0]['employments'][0]['earnings_by_attribute_minor']['10333'] = 123_456;

        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $this->withPayload($preparation, $payload),
            $this->pvpoj(),
        );
        $halere = array_values(array_filter(
            $resolution->blockers,
            static fn ($blocker): bool => $blocker->code === 'jmhz_scenario1_whole_czk_required',
        ));

        self::assertSame('blocked', $resolution->status());
        self::assertCount(1, $halere);
        self::assertSame('employment', $halere[0]->entityType);
        self::assertSame(101, $halere[0]->entityId);
        self::assertSame(['10333'], $halere[0]->attributeIds);
        self::assertArrayNotHasKey(
            '10333',
            $resolution->candidate?->payload['people'][0]['employments'][0]
                ['earnings_by_attribute_czk'] ?? [],
        );
    }

    public function testFullyAppliedTaxCreditIsCarriedAsPerKindBreakdown(): void
    {
        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $this->withPayload(
                $this->preparation(),
                $this->payloadWithCredits(257_000, 257_000, [
                    'taxpayer' => 257_000,
                ]),
            ),
            $this->pvpoj(),
        );
        $codes = array_map(
            static fn ($blocker): string => $blocker->code,
            $resolution->blockers,
        );

        self::assertNotContains(
            'jmhz_scenario1_tax_credit_breakdown_unavailable',
            $codes,
        );
        self::assertSame(
            [
                'basic' => 2570,
                'disability_basic' => null,
                'disability_extended' => null,
                'ztp_p' => null,
            ],
            $resolution->candidate?->payload['people'][0]['summary']
                ['tax_credits_czk'],
        );
    }

    /**
     * 10299 nese nárok podle prohlášení, ne částku, která se vešla do zálohy;
     * krácení nese 10305. Tak to vykazují přijatá hlášení jiných systémů.
     */
    public function testPartiallyAppliedSingleTaxCreditIsReportedAsClaim(): void
    {
        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $this->withPayload(
                $this->preparation(),
                $this->payloadWithCredits(257_000, 150_00, [
                    'taxpayer' => 257_000,
                ]),
            ),
            $this->pvpoj(),
        );
        $codes = array_map(
            static fn ($blocker): string => $blocker->code,
            $resolution->blockers,
        );

        self::assertNotContains(
            'jmhz_scenario1_tax_credit_breakdown_unavailable',
            $codes,
        );
        self::assertSame(
            2570,
            $resolution->candidate?->payload['people'][0]['summary']
                ['tax_credits_czk']['basic'],
        );
    }

    /**
     * U víc druhů slev se krácení nerozděluje odhadem, protože každý druh
     * nese svůj nárok a krácení je jen v 10305.
     */
    public function testPartiallyAppliedMultipleTaxCreditsAreReportedAsClaims(): void
    {
        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $this->withPayload(
                $this->preparation(),
                // Klíče rozpadu jsou hodnoty TaxCreditKind, tak jak je zapisuje
                // výpočet daně (MonthlyEmploymentIncomeTaxResult) — s pomlčkou.
                $this->payloadWithCredits(300_000, 150_00, [
                    TaxCreditKind::Taxpayer->value => 257_000,
                    TaxCreditKind::DisabilityBasic->value => 43_000,
                ]),
            ),
            $this->pvpoj(),
        );
        $codes = array_map(
            static fn ($blocker): string => $blocker->code,
            $resolution->blockers,
        );

        self::assertNotContains(
            'jmhz_scenario1_tax_credit_breakdown_unavailable',
            $codes,
        );
        self::assertSame(
            ['basic' => 2570, 'disability_basic' => 430, 'disability_extended' => null, 'ztp_p' => null],
            $resolution->candidate?->payload['people'][0]['summary']
                ['tax_credits_czk'],
        );
    }

    public function testAppliedCreditAboveClaimIsRefused(): void
    {
        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $this->withPayload(
                $this->preparation(),
                $this->payloadWithCredits(257_000, 300_000, [
                    'taxpayer' => 257_000,
                ]),
            ),
            $this->pvpoj(),
        );

        self::assertContains(
            'jmhz_scenario1_tax_credit_breakdown_unavailable',
            array_map(
                static fn ($blocker): string => $blocker->code,
                $resolution->blockers,
            ),
        );
    }

    /**
     * Katalog kontrol MH u kontroly 110: čtvrté a další dítě má pořadí 3,
     * a kolize se hlídá jen u pořadí 1 a 2.
     */
    public function testFourthChildIsReportedWithOrderThree(): void
    {
        $payload = $this->payloadWithChildCredit();
        $children = [];
        foreach ([1, 2, 3, 4] as $order) {
            $children[] = [
                'reference' => 'dependant-' . $order,
                'identity' => [
                    'given_name' => 'Dítě' . ['', 'A', 'B', 'C', 'D'][$order],
                    'family_name' => 'Nováková',
                    'birth_date' => '2015-02-0' . $order,
                ],
                'order' => $order,
                'ztp_p' => false,
            ];
        }
        $payload['people'][0]['child_credit_evidence']['children'] = $children;

        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $this->withPayload($this->preparation(), $payload),
            $this->pvpoj(),
        );

        self::assertNotContains(
            'jmhz_scenario1_child_order_unsupported',
            array_map(
                static fn ($blocker): string => $blocker->code,
                $resolution->blockers,
            ),
        );
        self::assertSame(
            ['1', '2', '3', '3'],
            array_column(
                $resolution->candidate?->payload['people'][0]['summary']
                    ['child_credit']['children'] ?? [],
                'order',
            ),
        );
    }

    public function testBreakdownThatDoesNotSumToTheClaimedTotalIsRefused(): void
    {
        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $this->withPayload(
                $this->preparation(),
                $this->payloadWithCredits(257_000, 257_000, [
                    'taxpayer' => 200_000,
                ]),
            ),
            $this->pvpoj(),
        );

        self::assertContains(
            'jmhz_scenario1_tax_credit_breakdown_unavailable',
            array_map(
                static fn ($blocker): string => $blocker->code,
                $resolution->blockers,
            ),
        );
    }

    /**
     * N-05: zaměstnanec s dětmi a podepsaným prohlášením je běžný případ.
     * Se zmrazenou identitou dítěte a rozhodnutou otázkou 10453 musí projít
     * a nést blok `zvyhodneniDetiMesic`.
     */
    public function testChildCreditWithFrozenIdentityResolvesInsteadOfBlocking(): void
    {
        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $this->withPayload(
                $this->preparation(),
                $this->payloadWithChildCredit(),
            ),
            $this->pvpoj(),
        );

        self::assertSame(
            [],
            array_values(array_filter(
                array_map(
                    static fn ($blocker): string => $blocker->code,
                    $resolution->blockers,
                ),
                static fn (string $code): bool => str_contains($code, 'child'),
            )),
        );
        self::assertNotNull($resolution->candidate);
        $childCredit = $resolution->candidate
            ->payload['people'][0]['summary']['child_credit'];
        self::assertSame(1_617, $childCredit['monthly_credit_czk']);
        self::assertSame(1_500, $childCredit['applied_credit_czk']);
        self::assertFalse($childCredit['other_household_caregiver']);
        self::assertSame(
            [[
                'identity' => ['given_name' => 'Jana', 'family_name' => 'Nováková', 'birth_date' => '2015-02-02'],
                'ztp_p' => false,
                'order' => '1',
            ]],
            $childCredit['children'],
        );
    }

    /**
     * @return iterable<string,array{array<string,mixed>,string}>
     */
    public static function childCreditFailClosedCases(): iterable
    {
        yield 'bez zmrazené evidence dětí' => [
            ['children' => []],
            'jmhz_scenario1_child_credit_source_inconsistent',
        ];
        yield 'nezodpovězená otázka na jinou vyživující osobu' => [
            ['other_household_caregiver_status' => 'unknown'],
            'jmhz_scenario1_child_credit_caregiver_unknown',
        ];
        yield 'rozporné odpovědi u téže domácnosti' => [
            ['other_household_caregiver_status' => 'inconsistent'],
            'jmhz_scenario1_child_credit_caregiver_inconsistent',
        ];
        yield 'jiná osoba bez identity' => [
            ['other_household_caregiver_status' => 'present'],
            'jmhz_scenario1_child_credit_caregiver_identity_missing',
        ];
        yield 'dítě bez rozděleného jména' => [
            ['children' => [[
                'reference' => 'dependant-1',
                'identity' => null,
                'order' => 1,
                'ztp_p' => false,
            ]]],
            'jmhz_scenario1_child_identity_incomplete',
        ];
        yield 'pořadí mimo číselník 10440' => [
            ['children' => [[
                'reference' => 'dependant-1',
                'identity' => ['given_name' => 'Jana', 'family_name' => 'Nováková', 'birth_date' => '2015-02-02'],
                'order' => 0,
                'ztp_p' => false,
            ]]],
            'jmhz_scenario1_child_order_unsupported',
        ];
        yield 'dvě děti s pořadím 2' => [
            ['children' => [
                [
                    'reference' => 'dependant-1',
                    'identity' => ['given_name' => 'Jana', 'family_name' => 'Nováková', 'birth_date' => '2015-02-02'],
                    'order' => 2,
                    'ztp_p' => false,
                ],
                [
                    'reference' => 'dependant-2',
                    'identity' => ['given_name' => 'Petr', 'family_name' => 'Novák', 'birth_date' => '2017-03-03'],
                    'order' => 2,
                    'ztp_p' => false,
                ],
            ]],
            'jmhz_scenario1_child_order_unsupported',
        ];
    }

    /**
     * @param array<string,mixed> $evidenceOverride
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('childCreditFailClosedCases')]
    public function testChildCreditStaysFailClosedWithoutCompleteEvidence(
        array $evidenceOverride,
        string $expectedCode,
    ): void {
        $payload = $this->payloadWithChildCredit();
        $payload['people'][0]['child_credit_evidence'] = $evidenceOverride
            + $payload['people'][0]['child_credit_evidence'];

        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $this->withPayload($this->preparation(), $payload),
            $this->pvpoj(),
        );

        self::assertContains(
            $expectedCode,
            array_map(
                static fn ($blocker): string => $blocker->code,
                $resolution->blockers,
            ),
        );
    }

    /**
     * Pokyny MPSV k 10440: dítě ve společné domácnosti, na které zvýhodnění
     * uplatňuje jiná osoba, se uvádí s kódem „N". Díky němu je dítě s pořadím
     * 2 v podání bez mezery a 10453 musí být ANO se jmenovanou osobou.
     */
    public function testChildClaimedByOtherIsReportedWithOrderN(): void
    {
        $payload = $this->payloadWithChildCredit();
        $payload['people'][0]['child_credit_evidence'] = $this->claimedByOtherEvidence();

        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $this->withPayload($this->preparation(), $payload),
            $this->pvpoj(),
        );

        self::assertSame([], array_values(array_filter(
            array_map(static fn ($blocker): string => $blocker->code, $resolution->blockers),
            static fn (string $code): bool => str_contains($code, 'child'),
        )));
        $childCredit = $resolution->candidate?->payload['people'][0]['summary']['child_credit'];
        self::assertTrue($childCredit['other_household_caregiver']);
        self::assertSame(['N', '2'], array_column($childCredit['children'], 'order'));
    }

    /** Kdo uvádí jen děti „N", zvýhodnění neuplatňuje — blok se nepíše a nic neblokuje. */
    public function testOnlyChildrenClaimedByOtherWriteNoChildBlock(): void
    {
        $payload = $this->preparation()->payload;
        $payload['people'][0]['employments'][0]['term']['tax_declaration_signed'] = true;
        $evidence = $this->claimedByOtherEvidence();
        $evidence['children'] = [$evidence['children'][0]];
        $payload['people'][0]['child_credit_evidence'] = $evidence;

        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $this->withPayload($this->preparation(), $payload),
            $this->pvpoj(),
        );

        self::assertNotContains(
            'jmhz_scenario1_child_credit_source_inconsistent',
            array_map(static fn ($blocker): string => $blocker->code, $resolution->blockers),
        );
        self::assertNull(
            $resolution->candidate?->payload['people'][0]['summary']['child_credit'] ?? null,
        );
    }

    /** Dítě „N" bez jmenované jiné osoby by neprošlo kontrolou 127. */
    public function testChildClaimedByOtherWithoutNamedCaregiverBlocks(): void
    {
        $payload = $this->payloadWithChildCredit();
        $evidence = $this->claimedByOtherEvidence();
        $evidence['other_household_caregiver_status'] = 'none';
        $evidence['other_household_caregivers'] = [];
        $payload['people'][0]['child_credit_evidence'] = $evidence;

        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $this->withPayload($this->preparation(), $payload),
            $this->pvpoj(),
        );

        self::assertContains(
            'jmhz_scenario1_child_credit_caregiver_identity_missing',
            array_map(static fn ($blocker): string => $blocker->code, $resolution->blockers),
        );
    }

    /** @return array<string,mixed> */
    private function claimedByOtherEvidence(): array
    {
        return [
            'other_household_caregiver_status' => 'present',
            'other_household_caregivers' => [[
                'given_name' => 'Petr',
                'family_name' => 'Novák',
                'birth_date' => '1988-06-06',
            ]],
            'children' => [
                [
                    'reference' => 'dependant-1',
                    'identity' => [
                        'given_name' => 'Eva',
                        'family_name' => 'Nováková',
                        'birth_date' => '2013-01-01',
                    ],
                    'order' => 1,
                    'ztp_p' => false,
                    'credit_claimed' => false,
                ],
                [
                    'reference' => 'dependant-2',
                    'identity' => [
                        'given_name' => 'Jana',
                        'family_name' => 'Nováková',
                        'birth_date' => '2015-02-02',
                    ],
                    'order' => 2,
                    'ztp_p' => false,
                ],
            ],
        ];
    }

    public function testChildCreditRequiresValidFrozenBirthDate(): void
    {
        foreach ([null, '', '2015-02-30', 'invalid'] as $date) {
            $payload = $this->payloadWithChildCredit();
            $payload['people'][0]['child_credit_evidence']['children'][0]['identity']['birth_date'] = $date;
            $resolution = (new JmhzScenario1DocumentResolver())->resolve(
                $this->withPayload($this->preparation(), $payload), $this->pvpoj(),
            );

            self::assertContains(
                'jmhz_scenario1_child_identity_incomplete',
                array_map(static fn ($blocker): string => $blocker->code, $resolution->blockers),
            );
        }
    }

    /** @return array<string,mixed> */
    private function payloadWithChildCredit(): array
    {
        $payload = $this->preparation()->payload;
        $tax = &$payload['people'][0]['person_summary']['statutory']['income_tax'];
        $tax['advance_tax']['child_credit_minor_units'] = 161_700;
        $tax['applied_child_credit_minor_units'] = 150_000;
        unset($tax);
        $payload['people'][0]['employments'][0]['term']
            ['tax_declaration_signed'] = true;
        $payload['people'][0]['child_credit_evidence'] = [
            'other_household_caregiver_status' => 'none',
            'other_household_caregivers' => [],
            'children' => [[
                'reference' => 'dependant-1',
                'identity' => [
                    'given_name' => 'Jana',
                    'family_name' => 'Nováková',
                    'birth_date' => '2015-02-02',
                ],
                'order' => 1,
                'ztp_p' => false,
            ]],
        ];

        return $payload;
    }

    /**
     * @param array<string,int> $breakdown
     * @return array<string,mixed>
     */
    private function payloadWithCredits(
        int $claimed,
        int $applied,
        array $breakdown,
    ): array {
        $payload = $this->preparation()->payload;
        $tax = &$payload['people'][0]['person_summary']['statutory']['income_tax'];
        $tax['claimed_non_refundable_credits_minor_units'] = $claimed;
        $tax['applied_non_refundable_credits_minor_units'] = $applied;
        $tax['claimed_non_refundable_credit_breakdown'] = $breakdown;
        $tax['advance_tax']['non_refundable_credits_minor_units'] = $claimed;
        unset($tax);
        $payload['people'][0]['employments'][0]['term']
            ['tax_declaration_signed'] = true;

        return $payload;
    }

    /**
     * DS 1.4.1.6 a Pokyny MH 1.4.14 kap. 3.4 k 10535: „částka základu pro
     * výpočet zálohy na daň nebo částka základu pro výpočet daně podle srážkové
     * daně". Dohoda pod limitem bez prohlášení (11 999 Kč srážkou) vykazuje
     * v 10535 základ srážky, ne nulu — s rozpadem daně po vztazích i bez něj
     * (starší zmrazená revize s jediným vztahem).
     */
    public function testWithholdingRelationshipReportsWithholdingBaseIn10535(): void
    {
        foreach ([true, false] as $withRelationships) {
            $payload = $this->currentPayload();
            $tax = &$payload['people'][0]['person_summary']['statutory']['income_tax'];
            $tax['advance_tax'] = [
                'taxable_income_minor_units' => 0,
                'rounded_tax_base_minor_units' => 0,
                'tax_before_credits_minor_units' => 0,
                'non_refundable_credits_minor_units' => 0,
                'child_credit_minor_units' => 0,
                'tax_after_credits_minor_units' => 0,
                'tax_bonus_minor_units' => 0,
            ];
            $tax['withholding_base_minor_units'] = 1_199_900;
            $tax['withholding_tax_minor_units'] = 179_900;
            $tax['withholding_groups'] = [['group' => 'dpp']];
            if ($withRelationships) {
                $tax['relationships'] = [[
                    'relationship_reference' => 'employment:101',
                    'kind' => 'dpp',
                    'taxable_base_minor_units' => 1_199_900,
                    'regime' => 'withholding',
                    'withholding_group' => 'dpp',
                ]];
            }
            unset($tax);
            $payload['people'][0]['employments'][0]['calculation'] = [
                'employment_id' => 101,
                'inputs' => [$this->calculationInput(1, 'ODMENA_DPP', 1_199_900, 1_199_900)],
            ];

            $resolution = (new JmhzScenario1DocumentResolver())->resolve(
                $this->withVersionedPayload(
                    $this->preparation(),
                    JmhzPreparationSnapshotBuilder::BUILDER_VERSION,
                    $payload,
                ),
                $this->pvpoj(),
            );

            self::assertSame(
                11_999,
                $resolution->candidate?->payload['people'][0]['employments'][0]['taxable_income_czk'],
                $withRelationships ? 's rozpadem po vztazích' : 'bez rozpadu po vztazích',
            );
        }
    }

    /**
     * Kontrola 325 ČSSZ (zamítavá): DPP v úhrnu na hranici 12 000 Kč a ostatní
     * vztahy na hranici ZMR 4 500 Kč, pak srážková daň 10307/10309 nesmí být.
     * Z XML se nedá vyhodnotit (druh činnosti 10239 se nevykazuje), proto ji
     * vynucuje resolver nad druhem činnosti vztahů. Pod hranicí DPP blok projde.
     */
    public function testWithholdingWithBothThresholdsReachedBlocksLikeControl325(): void
    {
        foreach ([1_200_000 => true, 1_199_900 => false] as $dppBase => $blocked) {
            $payload = $this->currentPayload();
            $person = &$payload['people'][0];
            $tax = &$person['person_summary']['statutory']['income_tax'];
            $tax['advance_tax']['taxable_income_minor_units'] = 500_000;
            $tax['withholding_base_minor_units'] = $dppBase;
            $tax['withholding_tax_minor_units'] = intdiv($dppBase * 15, 100);
            $tax['withholding_groups'] = [['group' => 'dpp']];
            $tax['relationships'] = [
                [
                    'relationship_reference' => 'employment:101',
                    'kind' => 'employment',
                    'taxable_base_minor_units' => 500_000,
                    'regime' => 'advance',
                ],
                [
                    'relationship_reference' => 'employment:102',
                    'kind' => 'dpp',
                    'taxable_base_minor_units' => $dppBase,
                    'regime' => 'withholding',
                    'withholding_group' => 'dpp',
                ],
            ];
            unset($tax);
            $agreement = $person['employments'][0];
            $agreement['employment_id'] = 102;
            $agreement['employment'] = ['is_primary' => false];
            $agreement['term']['activity_code'] = 'T';
            $agreement['term']['jmhz_relationship_detail_code'] = null;
            $agreement['scenario_resolution'] = ['scenario_key' => 'scenario_1', 'activity_code' => 'T'];
            $agreement['insurance']['relationship_id'] = 'employment:102';
            $agreement['insurance']['kind'] = 'dpp';
            $person['employments'][0]['scenario_resolution']['activity_code'] = '1';
            $person['employments'][] = $agreement;
            unset($person);

            $resolution = (new JmhzScenario1DocumentResolver())->resolve(
                $this->withVersionedPayload(
                    $this->preparation(),
                    JmhzPreparationSnapshotBuilder::BUILDER_VERSION,
                    $payload,
                ),
                $this->pvpoj(),
            );

            $codes = array_map(static fn ($blocker): string => $blocker->code, $resolution->blockers);
            if ($blocked) {
                self::assertContains('jmhz_scenario1_withholding_above_thresholds', $codes, 'DPP 12 000 Kč a HPP 5 000 Kč');
            } else {
                self::assertNotContains('jmhz_scenario1_withholding_above_thresholds', $codes, 'DPP 11 999 Kč');
            }
        }
    }

    /**
     * Rozpad srážky po vztazích musí složit základ srážkové daně 10307 (úhrn
     * skupiny zaokrouhlený dolů, § 36 odst. 3 ZDP). Nesedí-li, hlášení se
     * zablokuje, místo aby 10535 tvrdil jiné číslo než souhrn.
     */
    public function testWithholdingBreakdownNotMatchingTheWithholdingBaseBlocks(): void
    {
        $payload = $this->currentPayload();
        $tax = &$payload['people'][0]['person_summary']['statutory']['income_tax'];
        $tax['advance_tax']['taxable_income_minor_units'] = 0;
        $tax['advance_tax']['rounded_tax_base_minor_units'] = 0;
        $tax['advance_tax']['tax_before_credits_minor_units'] = 0;
        $tax['advance_tax']['tax_after_credits_minor_units'] = 0;
        $tax['withholding_base_minor_units'] = 1_100_000;
        $tax['withholding_tax_minor_units'] = 165_000;
        $tax['withholding_groups'] = [['group' => 'dpp']];
        $tax['relationships'] = [[
            'relationship_reference' => 'employment:101',
            'kind' => 'dpp',
            'taxable_base_minor_units' => 1_199_900,
            'regime' => 'withholding',
            'withholding_group' => 'dpp',
        ]];
        unset($tax);

        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $this->withVersionedPayload(
                $this->preparation(),
                JmhzPreparationSnapshotBuilder::BUILDER_VERSION,
                $payload,
            ),
            $this->pvpoj(),
        );

        self::assertContains(
            'jmhz_scenario1_income_tax_result_not_calculated',
            array_map(static fn ($blocker): string => $blocker->code, $resolution->blockers),
        );
    }

    /**
     * Pokyny MPSV k 10297: úhrn příjmů „bez zaokrouhlení". Zaokrouhlený základ
     * (23 300) slouží jen k výpočtu 10298 a do hlášení nepatří.
     */
    public function testAdvanceTaxBaseIsReportedWithoutRoundingToHundreds(): void
    {
        $payload = $this->preparation()->payload;
        $advance = &$payload['people'][0]['person_summary']['statutory']
            ['income_tax']['advance_tax'];
        $advance['taxable_income_minor_units'] = 2_325_000;
        $advance['rounded_tax_base_minor_units'] = 2_330_000;
        $advance['tax_before_credits_minor_units'] = 349_500;
        $advance['tax_after_credits_minor_units'] = 349_500;
        unset($advance);

        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $this->withPayload($this->preparation(), $payload),
            $this->pvpoj(),
        );

        self::assertSame(
            [
                'base' => 23_250,
                'computed' => 3_495,
                'after_credits' => 3_495,
                'bonus' => 0,
                'taxable_income' => 23_250,
            ],
            $resolution->candidate?->payload['people'][0]['summary']
                ['advance_tax_czk'],
        );
    }

    public function testMissingAdvanceTaxKeysNeverBecomeSilentZero(): void
    {
        $preparation = $this->preparation();
        $payload = $preparation->payload;
        unset(
            $payload['people'][0]['person_summary']['statutory']['income_tax']
                ['advance_tax']['tax_after_credits_minor_units'],
            $payload['people'][0]['employments'][0]['term']
                ['tax_declaration_signed'],
        );

        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $this->withPayload($preparation, $payload),
            $this->pvpoj(),
        );
        $codes = array_map(
            static fn ($blocker): string => $blocker->code,
            $resolution->blockers,
        );

        self::assertContains('jmhz_scenario1_advance_tax_incomplete', $codes);
        self::assertContains('jmhz_taxpayer_declaration_unresolved', $codes);
        self::assertNull(
            $resolution->candidate?->payload['people'][0]['summary']
                ['advance_tax_czk']['after_credits'],
        );
        self::assertNull(
            $resolution->candidate?->payload['people'][0]['summary']
                ['taxpayer_declaration_signed'],
        );
        self::assertNull(
            $resolution->candidate?->payload['employer']['summary_totals']
                ['advance_tax_after_credits'],
        );
    }

    public function testBlockedCandidateCannotBeUsedAsResolvedDocument(): void
    {
        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $this->preparation(),
            $this->pvpoj(),
        );

        $this->expectException(JmhzPreparationSnapshotException::class);
        try {
            $resolution->requireResolvedDocument();
        } catch (JmhzPreparationSnapshotException $exception) {
            self::assertSame(
                'jmhz_scenario1_resolution_blocked',
                $exception->validationCode,
            );
            throw $exception;
        }
    }

    /**
     * Hlášení se podává za REGISTRACI u OSSZ, takže z revize přes dvě mzdové
     * účtárny musí vzniknout dvě datové věty: každá pod svým variabilním
     * symbolem a jen se svými součástmi. Kdyby jedna věta nesla obě populace,
     * kontrola 12 ČSSZ (pojistné zaměstnanců proti součtu součástí) by nikdy
     * neseděla a lidé by šli pod cizí registraci.
     */
    public function testEachRegistrationGetsItsOwnVariableSymbolAndPeople(): void
    {
        $preparation = $this->multiOfficePreparation();

        $first = (new JmhzScenario1DocumentResolver())->resolve(
            $preparation,
            $this->pvpoj(variableSymbol: '1101234563'),
            null,
            4,
        );
        $second = (new JmhzScenario1DocumentResolver())->resolve(
            $preparation,
            $this->pvpoj(officeId: 5, variableSymbol: '1100001237'),
            null,
            5,
        );

        self::assertSame([], $first->blockers);
        self::assertSame([], $second->blockers);
        self::assertSame(
            '1101234563',
            $first->candidate?->payload['header']['variable_symbol'],
        );
        self::assertSame(
            '1100001237',
            $second->candidate?->payload['header']['variable_symbol'],
        );
        self::assertSame(
            [11],
            array_column($first->candidate?->payload['people'] ?? [], 'employee_id'),
        );
        self::assertSame(
            [12],
            array_column($second->candidate?->payload['people'] ?? [], 'employee_id'),
        );
        self::assertSame(4, $first->candidate?->payload['scope']['office_id']);
        self::assertSame(5, $second->candidate?->payload['scope']['office_id']);
        self::assertNotSame(
            $first->candidate?->sha256(),
            $second->candidate?->sha256(),
        );
    }

    /**
     * Testovací prostředí ČSSZ má vlastní přidělený VS účtárny a obálka ho do
     * testu posílá; hlavička se s ní musí shodovat. Bez testovacího VS dané
     * účtárny (a v produkci vždy) zůstává VS registrace.
     */
    public function testTestEnvironmentHeaderCarriesTheOfficeTestVariableSymbol(): void
    {
        $preparation = $this->multiOfficePreparation();

        $test = (new JmhzScenario1DocumentResolver())->resolve(
            $preparation,
            $this->pvpoj(variableSymbol: '1101234563'),
            null,
            4,
            [4 => '1112223332', 5 => '5556667778'],
        );
        $otherOfficeOnly = (new JmhzScenario1DocumentResolver())->resolve(
            $preparation,
            $this->pvpoj(variableSymbol: '1101234563'),
            null,
            4,
            [5 => '5556667778'],
        );
        $production = (new JmhzScenario1DocumentResolver())->resolve(
            $preparation,
            $this->pvpoj(variableSymbol: '1101234563'),
            null,
            4,
        );

        self::assertSame([], $test->blockers);
        self::assertSame('1112223332', $test->candidate?->payload['header']['variable_symbol']);
        self::assertSame('1101234563', $otherOfficeOnly->candidate?->payload['header']['variable_symbol']);
        self::assertSame('1101234563', $production->candidate?->payload['header']['variable_symbol']);
    }

    /**
     * VS s chybnou kontrolní číslicí ČSSZ odmítne (EDV ID 10221, Luhn + C_COKR);
     * registrace to hlídají přes CsszEmployerVariableSymbol, JMHZ musí stejně.
     * V testovacím prostředí se kontroluje testovací VS, který hlavička ponese.
     */
    public function testInvalidOfficeVariableSymbolBlocksWithRemedyInPayrollSettings(): void
    {
        $preparation = $this->multiOfficePreparation();
        $payload = $preparation->payload;
        $payload['employer_summary']['offices'][0]['social_security_variable_symbol'] = '1101234564';
        $invalidOffice = $this->withVersionedPayload(
            $preparation,
            JmhzPreparationSnapshotBuilder::BUILDER_VERSION,
            $payload,
        );

        $production = (new JmhzScenario1DocumentResolver())->resolve(
            $invalidOffice,
            $this->pvpoj(variableSymbol: '1101234564'),
            null,
            4,
        );
        $invalidTest = (new JmhzScenario1DocumentResolver())->resolve(
            $preparation,
            $this->pvpoj(variableSymbol: '1101234563'),
            null,
            4,
            [4 => '1112223334'],
        );

        foreach ([$production, $invalidTest] as $resolution) {
            self::assertContains(
                'jmhz_office_variable_symbol_invalid',
                array_map(static fn ($blocker): string => $blocker->code, $resolution->blockers),
            );
            try {
                $resolution->requireResolvedDocument();
                self::fail('Dokument s neplatným VS ČSSZ se nesmí sestavit.');
            } catch (JmhzPreparationSnapshotException $exception) {
                self::assertSame('jmhz_scenario1_resolution_blocked', $exception->validationCode);
            }
        }
    }

    public function testSelectedRegistrationIgnoresReadinessIssuesFromAnotherOffice(): void
    {
        $preparation = $this->multiOfficePreparation();
        $payload = $preparation->payload;
        $payload['readiness_issues'] = [
            ['code' => 'office_four_employment', 'entity_type' => 'employment', 'entity_id' => 101, 'attribute_ids' => []],
            ['code' => 'office_five_employment', 'entity_type' => 'employment', 'entity_id' => 102, 'attribute_ids' => []],
            ['code' => 'office_four_person', 'entity_type' => 'person', 'entity_id' => 11, 'attribute_ids' => []],
            ['code' => 'office_five_person', 'entity_type' => 'person', 'entity_id' => 12, 'attribute_ids' => []],
            ['code' => 'office_four_registration', 'entity_type' => 'office', 'entity_id' => 4, 'attribute_ids' => []],
            ['code' => 'office_five_registration', 'entity_type' => 'office', 'entity_id' => 5, 'attribute_ids' => []],
            ['code' => 'whole_revision', 'entity_type' => 'revision', 'entity_id' => 301, 'attribute_ids' => []],
        ];
        $readiness = $preparation->readiness;
        $readiness['status'] = 'blocked';
        $readiness['issue_count'] = count($payload['readiness_issues']);
        $preparation = new JmhzVerifiedPreparationSnapshot(
            $preparation->id,
            $preparation->supplierId,
            $preparation->environment,
            $preparation->runId,
            $preparation->sourceRevisionId,
            $preparation->revisionNo,
            $preparation->periodStart,
            $preparation->periodEnd,
            $preparation->scenarioKey,
            $preparation->builderVersion,
            $preparation->sourceManifestSha256,
            $preparation->readinessSha256,
            $preparation->snapshotFingerprint,
            $preparation->manifest,
            $readiness,
            $payload,
        );

        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $preparation,
            $this->pvpoj(officeId: 5, variableSymbol: '1100001237'),
            null,
            5,
        );
        $codes = array_map(
            static fn ($blocker): string => $blocker->code,
            $resolution->blockers,
        );

        // Souhrn „zdroje nejsou úplné" se vedle konkrétních nálezů nepřidává:
        // je to hlavička, ne úkol, a účetní na něm nemá co udělat.
        self::assertNotContains('jmhz_preparation_not_ready', $codes);
        self::assertContains('office_five_employment', $codes);
        self::assertContains('office_five_person', $codes);
        self::assertContains('office_five_registration', $codes);
        self::assertContains('whole_revision', $codes);
        self::assertNotContains('office_four_employment', $codes);
        self::assertNotContains('office_four_person', $codes);
        self::assertNotContains('office_four_registration', $codes);
    }

    public function testRunWithTwoRegistrationsNeverPicksOneSilently(): void
    {
        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $this->multiOfficePreparation(),
            $this->pvpoj(variableSymbol: '1101234563'),
        );

        self::assertContains(
            'jmhz_social_multiple_offices',
            array_map(
                static fn ($blocker): string => $blocker->code,
                $resolution->blockers,
            ),
        );
        self::assertNull(
            $resolution->candidate?->payload['header']['variable_symbol'],
        );
    }

    public function testPvpojOfAnotherRegistrationIsRefused(): void
    {
        $resolution = (new JmhzScenario1DocumentResolver())->resolve(
            $this->multiOfficePreparation(),
            $this->pvpoj(officeId: 5, variableSymbol: '1100001237'),
            null,
            4,
        );

        self::assertContains(
            'jmhz_scenario1_pvpoj_source_mismatch',
            array_map(
                static fn ($blocker): string => $blocker->code,
                $resolution->blockers,
            ),
        );
    }

    /**
     * Příprava v7 se dvěma registracemi: employee 11 v účtárně 4,
     * employee 12 v účtárně 5 — a s ordinary evidencí za KAŽDÝ vztah.
     */
    private function multiOfficePreparation(): JmhzVerifiedPreparationSnapshot
    {
        $preparation = $this->preparation();
        $payload = $preparation->payload;
        $payload['schema_reference'] = JmhzPreparationSnapshot::CURRENT_SCHEMA_REFERENCE;
        $payload['builder_version'] = JmhzPreparationSnapshotBuilder::BUILDER_VERSION;
        unset($payload['scope']['scenario_key']);
        $payload['scope']['scenario_set'] = ['scenario_1'];
        $payload['ordinary_evidence'] = [
            [
                'scope' => ['employee_id' => 11, 'employment_id' => 101],
                'attribute_values' => ['10116' => false, '10546' => false],
            ],
            [
                'scope' => ['employee_id' => 12, 'employment_id' => 102],
                'attribute_values' => ['10116' => false, '10546' => false],
            ],
        ];
        $payload['source_versions']['ordinary_evidence'] = [
            [
                'employment_id' => 101,
                'id' => 601,
                'source_manifest_sha256' => str_repeat('4', 64),
                'snapshot_fingerprint' => str_repeat('5', 64),
            ],
            [
                'employment_id' => 102,
                'id' => 602,
                'source_manifest_sha256' => str_repeat('6', 64),
                'snapshot_fingerprint' => str_repeat('7', 64),
            ],
        ];
        $payload['employer_summary']['office'] = null;
        $payload['employer_summary']['offices'] = [
            [
                'id' => 4,
                'code' => 'UC4',
                'name' => 'Mzdová účtárna 4',
                'social_security_variable_symbol' => '1101234563',
            ],
            [
                'id' => 5,
                'code' => 'UC5',
                'name' => 'Mzdová účtárna 5',
                'social_security_variable_symbol' => '1100001237',
            ],
        ];
        $payload['people'][0]['employments'][0]['employment']['office_id'] = 4;
        $second = $payload['people'][0];
        $second['employee_id'] = 12;
        $second['employments'][0]['employment_id'] = 102;
        $second['employments'][0]['employment']['office_id'] = 5;
        $second['employments'][0]['insurance']['relationship_id'] = 'employment:102';
        $second['person_summary']['statutory']['net_pay']['relationships']
            = [['relationship_id' => 'employment:102']];
        $payload['people'][] = $second;

        return $this->withVersionedPayload(
            $preparation,
            JmhzPreparationSnapshotBuilder::BUILDER_VERSION,
            $payload,
        );
    }

    /** @param array<string,mixed> $payload */
    private function withVersionedPayload(
        JmhzVerifiedPreparationSnapshot $preparation,
        string $builderVersion,
        array $payload,
        ?array $readiness = null,
    ): JmhzVerifiedPreparationSnapshot {
        return new JmhzVerifiedPreparationSnapshot(
            $preparation->id,
            $preparation->supplierId,
            $preparation->environment,
            $preparation->runId,
            $preparation->sourceRevisionId,
            $preparation->revisionNo,
            $preparation->periodStart,
            $preparation->periodEnd,
            $preparation->scenarioKey,
            $builderVersion,
            $preparation->sourceManifestSha256,
            $preparation->readinessSha256,
            $preparation->snapshotFingerprint,
            $preparation->manifest,
            $readiness ?? $preparation->readiness,
            $payload,
        );
    }

    private function preparation(): JmhzVerifiedPreparationSnapshot
    {
        $payload = [
            'schema_reference' => 'payroll-jmhz-preparation-source.v4',
            'builder_version' => JmhzPreparationSnapshotBuilder::PREVIOUS_V4_BUILDER_VERSION,
            'scope' => [
                'supplier_id' => 7,
                'environment' => 'test',
                'run_id' => 401,
                'source_revision_id' => 301,
                'revision_no' => 1,
                'period_start' => '2026-07-01',
                'period_end' => '2026-07-31',
                'scenario_key' => 'scenario_1',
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
                            'net_before_deductions_minor_units' => 86_500,
                            'deducted_minor_units' => 0,
                            'net_payable_minor_units' => 86_500,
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
                    ],
                    'scenario_resolution' => ['scenario_key' => 'scenario_1'],
                    'eldp' => ['confirmation' => ['in03_active' => false, 'in04_active' => false]],
                    'work_month' => [
                        'jmhz_work_summary' => [
                            'interactions' => ['IN07' => false, 'IN08' => false],
                        ],
                    ],
                    'average_earning' => ['average_hourly_minor' => 27_550],
                    'earnings_by_attribute_minor' => [
                        '10328' => 100_000,
                        '10329' => 100_000,
                        '10330' => 0,
                        '10331' => 0,
                    ],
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
            'source_versions' => ['office_id' => 9, 'employments' => []],
            'readiness_issue_codes' => [],
            'readiness_issues' => [],
        ];
        $readiness = [
            'schema_reference' => 'payroll-jmhz-preparation-readiness.v1',
            'status' => 'source_ready',
            'issue_count' => 0,
            'issues' => [],
            'official_submission_supported' => false,
        ];
        return new JmhzVerifiedPreparationSnapshot(
            501,
            7,
            'test',
            401,
            301,
            1,
            '2026-07-01',
            '2026-07-31',
            'scenario_1',
            JmhzPreparationSnapshotBuilder::PREVIOUS_V4_BUILDER_VERSION,
            str_repeat('1', 64),
            str_repeat('2', 64),
            str_repeat('3', 64),
            [],
            $readiness,
            $payload,
        );
    }

    private function pvpoj(
        int $officeId = 4,
        string $variableSymbol = '1234567890',
    ): JmhzPvpojPreview {
        return new JmhzPvpojPreview(
            7,
            401,
            301,
            1,
            '2026-07',
            [
                'office_id' => $officeId,
                'code' => 'UC' . $officeId,
                'name' => 'Mzdová účtárna ' . $officeId,
                'variable_symbol' => $variableSymbol,
            ],
            [[
                'office_id' => $officeId,
                'employee_contribution_minor_units' => 7_100,
                'employer_contribution_minor_units' => 24_800,
                'amount_minor_units' => 31_900,
            ]],
            ['revision_input_hash' => str_repeat('d', 64)],
            [
                'pojistne' => [
                    'zakladZamestnavateleA' => 1_000,
                    'pojistneZamestnavateleA' => 248,
                    'pojistneZamestnance' => 71,
                ],
                'pojistneUhrada' => 319,
            ],
            [['employee_id' => 11]],
        );
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function withPayload(
        JmhzVerifiedPreparationSnapshot $preparation,
        array $payload,
    ): JmhzVerifiedPreparationSnapshot {
        return new JmhzVerifiedPreparationSnapshot(
            $preparation->id,
            $preparation->supplierId,
            $preparation->environment,
            $preparation->runId,
            $preparation->sourceRevisionId,
            $preparation->revisionNo,
            $preparation->periodStart,
            $preparation->periodEnd,
            $preparation->scenarioKey,
            $preparation->builderVersion,
            $preparation->sourceManifestSha256,
            $preparation->readinessSha256,
            $preparation->snapshotFingerprint,
            $preparation->manifest,
            $preparation->readiness,
            $payload,
        );
    }
}
