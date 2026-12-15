<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\Submission;

use DOMDocument;
use MyInvoice\Service\Payroll\Ruleset\CzechPayrollRulesets2026;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzDeadlinePolicy;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzControlContext;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzControlEvaluationReport;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzControlFinding;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzControlOutcome;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzControlPassability;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzControlSourceCatalog;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzScenario1ControlEvaluator;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSchemaCatalog;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSubmissionBridgeService;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzXmlException;
use MyInvoice\Tests\Support\JmhzControlValidatorFactory;
use MyInvoice\Tests\Support\JmhzRejects;
use PHPUnit\Framework\TestCase;

final class JmhzScenario1ControlValidatorTest extends TestCase
{
    public function testBaselineControlReport(): void
    {
        $report = $this->validate(JmhzXmlSample::minimal());

        $this->assertCleanSubmissionHasNoFailedControl($report);
        $this->assertUnimplementedBlockingControlKeepsSubmissionUnready($report);
        $this->assertControl333IsEvaluatedByItsRule($report);
        $this->assertFullMonthOfInsuranceDaysPassesDespiteLiteralFormula($report);
        $this->assertGovTalkVariableSymbolIsNotEvaluatedWithoutEnvelope($report);
        $this->assertRegistryControlsAreReportedAsNotEvaluable($report);
        $this->assertControlWithoutAnyPresentAttributeIsNotApplicable($report);
        $this->assertEveryCatalogControlGetsExactlyOneDisposition($report);
        $this->assertCatalogPinIsCarriedIntoTheReport($report);
        $this->assertZeroTaxBonusWithoutDeclarationIsAccepted($report);
        $this->assertControlThatReadsNothingIsNotReportedAsPassed($report);
        $this->assertControlStandingOnAnUnmappedAttributeIsNotEvaluable($report);
    }

    private function assertCleanSubmissionHasNoFailedControl(JmhzControlEvaluationReport $report): void
    {
        self::assertSame([], array_map(
            static fn (JmhzControlFinding $finding): int => $finding->controlId,
            $report->blocking(),
        ));
        self::assertSame([], $report->warnings());
        self::assertGreaterThan(30, $report->counts()[JmhzControlOutcome::Passed->value]);
    }

    /**
     * Nejdůležitější vlastnost celé vrstvy: nedodělané pokrytí katalogu se
     * nesmí tvářit jako zelený výsledek. Dokud zbývá nepropustná kontrola,
     * kterou na podání umíme vztáhnout a neumíme vyhodnotit, podání není
     * připravené k odeslání.
     */
    private function assertUnimplementedBlockingControlKeepsSubmissionUnready(JmhzControlEvaluationReport $report): void
    {
        if ($report->coverageGaps() === []) {
            self::assertTrue($report->submittable());

            return;
        }
        self::assertFalse($report->submittable());
        foreach ($report->coverageGaps() as $gap) {
            self::assertContains(
                $gap->outcome,
                [JmhzControlOutcome::Unimplemented, JmhzControlOutcome::Unverifiable],
            );
            self::assertSame(JmhzControlPassability::Blocking, $gap->passability);
        }
    }

    /**
     * Katalog 1.4.2.11 sjednotil atributy kontroly 333 s pravidlem, takže se
     * vyhodnocuje lokálně a nad bezvadným podáním projde.
     */
    private function assertControl333IsEvaluatedByItsRule(JmhzControlEvaluationReport $report): void
    {
        self::assertSame(JmhzControlOutcome::Passed, $this->finding($report, 333)->outcome);
        self::assertSame(JmhzControlOutcome::Passed, $this->finding($report, 368)->outcome);
        self::assertSame(JmhzControlOutcome::Passed, $this->finding($report, 369)->outcome);
    }

    /**
     * Sazba se bere z parametrických konstant katalogu, ne z kódu. Pojistné
     * za zaměstnavatele je 24,8 % základu zaokrouhlených nahoru — 248 Kč
     * z 1 000 Kč projde, 247 Kč ne.
     */
    #[JmhzRejects([8])]
    public function testEmployerInsuranceRateIsCheckedAgainstCatalogParameter(): void
    {
        $report = $this->validate(JmhzXmlSample::withPvpoj(<<<'XML'
                <pvpoj:pojistne>
                  <pvpoj:zakladZamestnavateleA>1000</pvpoj:zakladZamestnavateleA>
                  <pvpoj:pojistneZamestnavateleA>247</pvpoj:pojistneZamestnavateleA>
                  <pvpoj:pojistneZamestnavateleCelkem>247</pvpoj:pojistneZamestnavateleCelkem>
                  <pvpoj:pojistneZamestnance>71</pvpoj:pojistneZamestnance>
                  <pvpoj:pojistneCelkem>318</pvpoj:pojistneCelkem>
                </pvpoj:pojistne>
                <pvpoj:pojistneUhrada>318</pvpoj:pojistneUhrada>
            XML));

        self::assertContains(8, $this->blockingIds($report));
        self::assertFalse($report->submittable());
    }

    #[JmhzRejects([11])]
    public function testEmployerInsuranceTotalMustMatchTheSumOfRates(): void
    {
        $report = $this->validate(JmhzXmlSample::withPvpoj(<<<'XML'
                <pvpoj:pojistne>
                  <pvpoj:zakladZamestnavateleA>1000</pvpoj:zakladZamestnavateleA>
                  <pvpoj:pojistneZamestnavateleA>248</pvpoj:pojistneZamestnavateleA>
                  <pvpoj:pojistneZamestnavateleCelkem>300</pvpoj:pojistneZamestnavateleCelkem>
                  <pvpoj:pojistneZamestnance>71</pvpoj:pojistneZamestnance>
                  <pvpoj:pojistneCelkem>371</pvpoj:pojistneCelkem>
                </pvpoj:pojistne>
                <pvpoj:pojistneUhrada>371</pvpoj:pojistneUhrada>
            XML));

        self::assertContains(11, $this->blockingIds($report));
    }

    #[JmhzRejects([4])]
    public function testInsurancePayableMustMatchTotalAfterDiscounts(): void
    {
        $report = $this->validate(JmhzXmlSample::withPvpoj(<<<'XML'
                <pvpoj:pojistne>
                  <pvpoj:zakladZamestnavateleA>1000</pvpoj:zakladZamestnavateleA>
                  <pvpoj:pojistneZamestnavateleA>248</pvpoj:pojistneZamestnavateleA>
                  <pvpoj:pojistneZamestnavateleCelkem>248</pvpoj:pojistneZamestnavateleCelkem>
                  <pvpoj:pojistneZamestnance>71</pvpoj:pojistneZamestnance>
                  <pvpoj:pojistneCelkem>319</pvpoj:pojistneCelkem>
                </pvpoj:pojistne>
                <pvpoj:pojistneUhrada>300</pvpoj:pojistneUhrada>
            XML));

        self::assertContains(4, $this->blockingIds($report));
    }

    #[JmhzRejects([29])]
    public function testSurchargeTotalCannotBeBelowNamedSurcharges(): void
    {
        $xml = str_replace(
            '<form:tarif>1000</form:tarif>',
            '<form:tarif>1000</form:tarif>'
                . '<form:priplatky><form:celkem>200</form:celkem>'
                . '<form:nocni>80</form:nocni>'
                . '<form:sobotaNedele>90</form:sobotaNedele>'
                . '<form:svatek>40</form:svatek></form:priplatky>',
            JmhzXmlSample::minimal(),
        );

        self::assertContains(29, $this->failedIds($this->validate($xml)));

        $equal = str_replace(
            '<form:celkem>200</form:celkem>',
            '<form:celkem>210</form:celkem>',
            $xml,
        );
        self::assertSame(JmhzControlOutcome::Passed, $this->finding($this->validate($equal), 29)->outcome);
    }

    public function testCompleteMonthlyChildCreditPassesItsControls(): void
    {
        $report = $this->validate($this->monthlyChildCreditXml());

        foreach ([110, 114, 127, 128, 215, 229, 265] as $controlId) {
            self::assertSame(
                JmhzControlOutcome::Passed,
                $this->finding($report, $controlId)->outcome,
                "Kontrola {$controlId} neprošla nad úplným měsíčním blokem dětí.",
            );
        }
    }

    #[JmhzRejects([110, 229])]
    public function testMonthlyChildOrderMustBeContinuousAndUnique(): void
    {
        $gap = $this->validate($this->monthlyChildCreditXml([
            $this->monthlyChild('Jana', 'Nováková', '2015-04-11', '2'),
        ]));
        self::assertContains(110, $this->failedIds($gap));

        $collision = $this->validate($this->monthlyChildCreditXml([
            $this->monthlyChild('Jana', 'Nováková', '2015-04-11', '1'),
            $this->monthlyChild('Petr', 'Novák', '2017-06-03', '1'),
        ]));
        self::assertContains(229, $this->failedIds($collision));
    }

    #[JmhzRejects([265])]
    public function testMonthlyChildOrderMustComeFromTheCatalog(): void
    {
        $report = $this->validate($this->monthlyChildCreditXml([
            $this->monthlyChild('Jana', 'Nováková', '2015-04-11', '4'),
        ], schemaValid: false));

        self::assertContains(265, $this->failedIds($report));
    }

    public function testUnclaimedChildrenCanSupplyLowerPositionsInTheSequence(): void
    {
        $second = $this->validate($this->monthlyChildCreditXml([
            $this->monthlyChild('Jana', 'Nováková', '2015-04-11', 'N'),
            $this->monthlyChild('Petr', 'Novák', '2017-06-03', '2'),
        ]));
        self::assertSame(JmhzControlOutcome::Passed, $this->finding($second, 110)->outcome);

        $third = $this->validate($this->monthlyChildCreditXml([
            $this->monthlyChild('Jana', 'Nováková', '2015-04-11', 'N'),
            $this->monthlyChild('Petr', 'Novák', '2017-06-03', 'N'),
            $this->monthlyChild('Eva', 'Nováková', '2019-08-05', '3'),
        ]));
        self::assertSame(JmhzControlOutcome::Passed, $this->finding($third, 110)->outcome);
    }

    public function testRepeatedThirdChildOrderAndUnclaimedChildAreAllowed(): void
    {
        $report = $this->validate($this->monthlyChildCreditXml([
            $this->monthlyChild('Jana', 'Nováková', '2015-04-11', '1'),
            $this->monthlyChild('Petr', 'Novák', '2017-06-03', '2'),
            $this->monthlyChild('Eva', 'Nováková', '2019-08-05', '3'),
            $this->monthlyChild('Jan', 'Novák', '2021-10-07', '3'),
            $this->monthlyChild('Marie', 'Nováková', '1990-01-01', 'N'),
        ]));

        foreach ([110, 215, 229, 265] as $controlId) {
            self::assertSame(JmhzControlOutcome::Passed, $this->finding($report, $controlId)->outcome);
        }
    }

    public function testMonthlyChildBirthNumberCanSupplyBirthDate(): void
    {
        $child = '<form:vyzivovaneDite><form:dite>'
            . '<form:jmeno>Jana</form:jmeno><form:prijmeni>Nováková</form:prijmeni>'
            . '<form:rodneCislo>1504110003</form:rodneCislo>'
            . '</form:dite><form:prukazZtpp>false</form:prukazZtpp>'
            . '<form:poradi>1</form:poradi></form:vyzivovaneDite>';
        $report = $this->validate($this->monthlyChildCreditXml([$child]));

        foreach ([114, 128, 215] as $controlId) {
            self::assertSame(JmhzControlOutcome::Passed, $this->finding($report, $controlId)->outcome);
        }
    }

    #[JmhzRejects([114, 128])]
    public function testMonthlyChildCreditRequiresCompleteChildIdentity(): void
    {
        $child = '<form:vyzivovaneDite><form:dite>'
            . '<form:jmeno>Jana</form:jmeno><form:prijmeni>Nováková</form:prijmeni>'
            . '</form:dite><form:prukazZtpp>false</form:prukazZtpp>'
            . '<form:poradi>1</form:poradi></form:vyzivovaneDite>';
        $report = $this->validate($this->monthlyChildCreditXml([$child]));

        self::assertContains(114, $this->failedIds($report));
        self::assertContains(128, $this->failedIds($report));
    }

    #[JmhzRejects([127])]
    public function testOtherHouseholdCaregiverRequiresCompleteIdentity(): void
    {
        $report = $this->validate($this->monthlyChildCreditXml(
            otherCaregiver: true,
            caregiverXml: '<form:jineOsoby><form:jinaOsoba>'
                . '<form:jmeno>Petr</form:jmeno><form:prijmeni>Novák</form:prijmeni>'
                . '</form:jinaOsoba></form:jineOsoby>',
        ));

        self::assertContains(127, $this->failedIds($report));
    }

    public function testCompleteOtherHouseholdCaregiverPasses(): void
    {
        $report = $this->validate($this->monthlyChildCreditXml(
            otherCaregiver: true,
            caregiverXml: '<form:jineOsoby><form:jinaOsoba>'
                . '<form:jmeno>Petr</form:jmeno><form:prijmeni>Novák</form:prijmeni>'
                . '<form:datumNarozeni>1985-03-07</form:datumNarozeni>'
                . '</form:jinaOsoba></form:jineOsoby>',
        ));

        self::assertSame(JmhzControlOutcome::Passed, $this->finding($report, 127)->outcome);
    }

    #[JmhzRejects([215])]
    public function testChildAgedTwentySixOnFirstDayOfMonthCannotBeClaimed(): void
    {
        $report = $this->validate($this->monthlyChildCreditXml([
            $this->monthlyChild('Jana', 'Nováková', '2000-07-01', '1'),
        ]));

        self::assertContains(215, $this->failedIds($report));
    }

    public function testChildTurningTwentySixAfterFirstDayOfMonthCanBeClaimed(): void
    {
        $report = $this->validate($this->monthlyChildCreditXml([
            $this->monthlyChild('Jana', 'Nováková', '2000-07-02', '1'),
        ]));

        self::assertSame(JmhzControlOutcome::Passed, $this->finding($report, 215)->outcome);
    }

    /**
     * Kontroly 126, 214, 230 a 312 — roční obdoby měsíčních kontrol dětí nad
     * výsledkem ročního zúčtování. Neměly implementaci, takže každé podání
     * s ročním zvýhodněním na dítě skončilo na mezeře v pokrytí.
     */
    public function testCompleteAnnualChildCreditPassesItsControls(): void
    {
        $report = $this->validate($this->annualChildCreditXml([
            $this->annualChild('Jana', 'Nováková', '2015-04-11', '111111111111'),
            $this->annualChild('Petr', 'Novák', '2017-06-03', 'NN2222222222'),
            $this->annualChild('Eva', 'Nováková', '2019-08-05', 'NNNNNNNNNNNN'),
        ]));

        foreach ([126, 214, 230, 312] as $controlId) {
            self::assertSame(
                JmhzControlOutcome::Passed,
                $this->finding($report, $controlId)->outcome,
                "Kontrola {$controlId} neprošla nad úplným ročním blokem dětí.",
            );
        }
    }

    #[JmhzRejects([312])]
    public function testAnnualChildOrderMustFormASequenceInEveryMonth(): void
    {
        $gap = $this->validate($this->annualChildCreditXml([
            $this->annualChild('Jana', 'Nováková', '2015-04-11', '111111222222'),
        ]));
        self::assertContains(312, $this->failedIds($gap));
        self::assertStringContainsString('7. měsíci', $this->finding($gap, 312)->message);

        $unclaimed = $this->validate($this->annualChildCreditXml([
            $this->annualChild('Jana', 'Nováková', '2015-04-11', '111111NNNNNN'),
            $this->annualChild('Petr', 'Novák', '2017-06-03', '222222222222'),
        ]));
        self::assertSame(JmhzControlOutcome::Passed, $this->finding($unclaimed, 312)->outcome);
    }

    #[JmhzRejects([230])]
    public function testAnnualChildOrderCollisionInOneMonthIsReported(): void
    {
        $report = $this->validate($this->annualChildCreditXml([
            $this->annualChild('Jana', 'Nováková', '2015-04-11', '111111111111'),
            $this->annualChild('Petr', 'Novák', '2017-06-03', 'NNNNNNNNNNN1'),
        ]));

        self::assertContains(230, $this->failedIds($report));
        self::assertStringContainsString('12. měsíci', $this->finding($report, 230)->message);
        self::assertSame(JmhzControlPassability::Passable, $this->finding($report, 230)->passability);
    }

    /**
     * Rok zúčtování je rok před únorovým hlášením (2025). Dítě narozené
     * 1. 3. 1999 má 26. narozeniny 1. 3. 2025, takže za březen už uplatnit
     * nejde, za únor ještě ano.
     */
    #[JmhzRejects([214])]
    public function testAnnualChildAgedTwentySixOnFirstDayOfClaimedMonthIsRefused(): void
    {
        $february = $this->validate($this->annualChildCreditXml([
            $this->annualChild('Jana', 'Nováková', '1999-03-01', '11NNNNNNNNNN'),
        ]));
        self::assertSame(JmhzControlOutcome::Passed, $this->finding($february, 214)->outcome);

        $march = $this->validate($this->annualChildCreditXml([
            $this->annualChild('Jana', 'Nováková', '1999-03-01', '111NNNNNNNNN'),
        ]));
        self::assertContains(214, $this->failedIds($march));
        self::assertStringContainsString('3. měsíce', $this->finding($march, 214)->message);
    }

    #[JmhzRejects([126])]
    public function testAnnualOtherHouseholdCaregiverRequiresCompleteIdentity(): void
    {
        $caregiver = static fn (string $birth): string => '<form:jineOsoby><form:jinaOsoba>'
            . '<form:osoba><form:jmeno>Petr</form:jmeno><form:prijmeni>Novák</form:prijmeni>'
            . $birth . '</form:osoba>'
            . '<form:mesiceVyzivovani>AAAAAAAAAAAA</form:mesiceVyzivovani>'
            . '</form:jinaOsoba></form:jineOsoby>';

        $incomplete = $this->validate($this->annualChildCreditXml(
            otherCaregiver: true,
            caregiverXml: $caregiver(''),
        ));
        self::assertContains(126, $this->failedIds($incomplete));

        $complete = $this->validate($this->annualChildCreditXml(
            otherCaregiver: true,
            caregiverXml: $caregiver('<form:datumNarozeni>1985-03-07</form:datumNarozeni>'),
        ));
        self::assertSame(JmhzControlOutcome::Passed, $this->finding($complete, 126)->outcome);
    }

    /**
     * Kontrola 7 — 10023 je součet 10478 (u `cinnostKS` a pěstouna 10477)
     * přes součásti. Propustná (cJMHZ), takže nesoulad je varování.
     */
    #[JmhzRejects([7])]
    public function testEmployerBaseMustMatchTheSumOfAffectedForms(): void
    {
        self::assertSame(
            JmhzControlOutcome::Passed,
            $this->finding($this->validate(JmhzXmlSample::minimal()), 7)->outcome,
        );

        $twoForms = $this->validate(JmhzXmlSample::twoForms());
        self::assertContains(7, $this->failedIds($twoForms));
        self::assertSame(JmhzControlPassability::Passable, $this->finding($twoForms, 7)->passability);

        $statutory = str_replace(
            ['<form:bezPriznaku>', '</form:bezPriznaku>'],
            ['<form:cinnostKS>', '</form:cinnostKS>'],
            preg_replace(
                '~\s*<form:vymerovaciZakladParagraf5>.*?</form:vymerovaciZakladParagraf5>~s',
                '',
                JmhzXmlSample::minimal(),
            ) ?? '',
        );
        self::assertSame(
            JmhzControlOutcome::Passed,
            $this->finding($this->validate($statutory), 7)->outcome,
        );
    }

    /**
     * Kontrola 59 — vyměřovací základ ELDP podle kódu a dob. Dřív stála mezi
     * nevyhodnotitelnými s odůvodněním, že první profil nevykazuje vyloučené
     * doby, přestože je serializér vykazuje.
     */
    #[JmhzRejects([59])]
    public function testEldpAssessmentBaseFollowsTheCodeAndDays(): void
    {
        $section = static fn (
            string $code,
            string $from,
            string $to,
            int $days,
            ?int $base,
            string $tail = '',
        ): string => '<form:eldp><form:kod>' . $code . '</form:kod>'
            . '<form:platnostOd>' . $from . '</form:platnostOd>'
            . '<form:platnostDo>' . $to . '</form:platnostDo>'
            . '<form:pocetDnu>' . $days . '</form:pocetDnu>'
            . ($base === null ? '' : '<form:vymerovaciZaklad>' . $base . '</form:vymerovaciZaklad>')
            . $tail . '</form:eldp>';
        $report = fn (string $sections): JmhzControlEvaluationReport => $this->validate(
            JmhzXmlSample::document(JmhzXmlSample::form(
                '1000000001',
                '2000000000000000000001',
                eldp: $sections,
            )),
        );

        self::assertSame(
            JmhzControlOutcome::Passed,
            $this->finding($report($section('1++', '2026-07-01', '2026-07-31', 31, 1000)), 59)->outcome,
        );

        $withoutBase = $report($section('1P+', '2026-07-01', '2026-07-31', 0, null));
        self::assertContains(59, $this->failedIds($withoutBase));
        self::assertStringContainsString('1. část', $this->finding($withoutBase, 59)->message);

        $wholeMonthExcluded = $report($section(
            '1++',
            '2026-07-01',
            '2026-07-31',
            31,
            1000,
            '<form:vylouceneDny><form:vylouceneDobyCelkem>31</form:vylouceneDobyCelkem>'
                . '<form:docasNeschopnost>31</form:docasNeschopnost></form:vylouceneDny>',
        ));
        self::assertStringContainsString('2. část', $this->finding($wholeMonthExcluded, 59)->message);

        $zeroDays = $report($section('1++', '2026-07-01', '2026-07-31', 0, 500));
        self::assertStringContainsString('5. část', $this->finding($zeroDays, 59)->message);

        $pensionAge = static fn (int $before, int $after): string
            => $section('1++', '2026-07-01', '2026-07-15', 15, $before)
                . $section('1D+', '2026-07-16', '2026-07-31', 16, $after);
        $split = $report($pensionAge(500, 500));
        self::assertStringContainsString('3. část', $this->finding($split, 59)->message);
        self::assertSame(
            JmhzControlOutcome::Passed,
            $this->finding($report($pensionAge(0, 1000)), 59)->outcome,
        );
    }

    #[JmhzRejects([37])]
    public function testPersonIdentifierChecksumIsEnforced(): void
    {
        $report = $this->validate(str_replace(
            '<form:ikMpsv>1000000001</form:ikMpsv>',
            '<form:ikMpsv>1000000002</form:ikMpsv>',
            JmhzXmlSample::minimal(),
        ));

        self::assertContains(37, $this->blockingIds($report));
    }

    #[JmhzRejects([251, 253])]
    public function testDuplicateEmploymentIdentifierIsReported(): void
    {
        $report = $this->validate(JmhzXmlSample::document(
            JmhzXmlSample::form('1000000001', '2000000000000000000001')
                . JmhzXmlSample::form('1000000012', '2000000000000000000001', primary: false),
            formCount: 4,
        ));

        self::assertContains(253, $this->blockingIds($report));
        self::assertContains(251, $this->failedIds($report));
    }

    /**
     * Nejvýš jedno primární PPV na osobu. Kontrola je v katalogu vedená jako
     * nevykonávaná vzdáleně, takže nesmí blokovat — musí ale být vidět.
     */
    #[JmhzRejects([260])]
    public function testTwoPrimaryEmploymentsForOnePersonWarn(): void
    {
        $report = $this->validate(JmhzXmlSample::document(
            JmhzXmlSample::form('1000000001', '2000000000000000000001')
                . JmhzXmlSample::form('1000000001', '2000000000000000000002'),
            formCount: 4,
        ));

        self::assertContains(260, array_map(
            static fn (JmhzControlFinding $finding): int => $finding->controlId,
            $report->warnings(),
        ));
        self::assertNotContains(260, $this->blockingIds($report));
    }

    #[JmhzRejects([100])]
    public function testEldpValidityOrderingIsEnforced(): void
    {
        $report = $this->validate(str_replace(
            '<form:platnostDo>2026-07-31</form:platnostDo>',
            '<form:platnostDo>2026-06-30</form:platnostDo>',
            JmhzXmlSample::minimal(),
        ));

        self::assertContains(100, $this->blockingIds($report));
    }

    /**
     * Katalog píše `10356 <= 10355 - 10354`, tedy rozdíl dat. Celý červenec má
     * ale 31 dnů pojištění, ne 30 — doslovné znění by neprošlo ani bezvadné
     * hlášení za celý měsíc, takže se interval počítá včetně krajních dnů.
     */
    private function assertFullMonthOfInsuranceDaysPassesDespiteLiteralFormula(JmhzControlEvaluationReport $report): void
    {
        self::assertNotContains(134, $this->blockingIds($report));
    }

    #[JmhzRejects([134])]
    public function testInsuranceDaysBeyondIntervalFail(): void
    {
        $report = $this->validate(str_replace(
            '<form:pocetDnu>31</form:pocetDnu>',
            '<form:pocetDnu>45</form:pocetDnu>',
            JmhzXmlSample::minimal(),
        ));

        self::assertContains(134, $this->blockingIds($report));
    }

    #[JmhzRejects([299])]
    public function testInsuranceIntervalOutsideReportedMonthFails(): void
    {
        $report = $this->validate(str_replace(
            '<form:pojisteniOd>2026-07-01</form:pojisteniOd>',
            '<form:pojisteniOd>2026-06-01</form:pojisteniOd>',
            JmhzXmlSample::minimal(),
        ));

        self::assertContains(299, $this->blockingIds($report));
    }

    #[JmhzRejects([31, 131])]
    public function testPeriodBeforeStartOfSchemeFails(): void
    {
        $report = $this->validate(JmhzXmlSample::document(
            JmhzXmlSample::form('1000000001', '2000000000000000000001'),
            month: '12',
            year: '2025',
        ));

        self::assertContains(31, $this->blockingIds($report));
        self::assertContains(131, $this->blockingIds($report));
    }

    /**
     * Podat lze až za uplynulý měsíc. Rozhoduje den vyhodnocení, který se
     * dodává zvenčí — kontrola nesmí sahat na systémové hodiny sama.
     */
    #[JmhzRejects([90])]
    public function testUnfinishedPeriodIsRefused(): void
    {
        $report = $this->validate(
            JmhzXmlSample::minimal(),
            new JmhzControlContext('2026-07-15'),
        );

        self::assertContains(90, $this->blockingIds($report));
    }

    private function assertGovTalkVariableSymbolIsNotEvaluatedWithoutEnvelope(JmhzControlEvaluationReport $report): void
    {
        $finding = $this->finding($report, 355);

        self::assertSame(JmhzControlOutcome::NotEvaluable, $finding->outcome);
    }

    #[JmhzRejects([355])]
    public function testGovTalkVariableSymbolMismatchFails(): void
    {
        $report = $this->validate(
            JmhzXmlSample::minimal(),
            new JmhzControlContext('2026-08-14', '9999999999'),
        );

        self::assertContains(355, $this->blockingIds($report));
    }

    public function testGovTalkVariableSymbolMatchPasses(): void
    {
        $report = $this->validate(
            JmhzXmlSample::minimal(),
            new JmhzControlContext('2026-08-14', '1234567890'),
        );

        self::assertSame(JmhzControlOutcome::Passed, $this->finding($report, 355)->outcome);
    }

    /**
     * Kontroly proti registru ČSSZ se nesmí vydávat za splněné. Pro uživatele
     * je rozdíl mezi „ověřeno" a „ověří až ČSSZ" podstatný.
     */
    private function assertRegistryControlsAreReportedAsNotEvaluable(JmhzControlEvaluationReport $report): void
    {
        foreach ([143, 261, 262, 263, 264, 326] as $controlId) {
            self::assertSame(
                JmhzControlOutcome::NotEvaluable,
                $this->finding($report, $controlId)->outcome,
                "Kontrola {$controlId} má být vedená jako lokálně neověřitelná.",
            );
        }
    }

    private function assertControlWithoutAnyPresentAttributeIsNotApplicable(JmhzControlEvaluationReport $report): void
    {
        $projection = \MyInvoice\Service\Payroll\Submission\Jmhz\JmhzAttributeProjection
            ::fromXml(JmhzXmlSample::minimal());
        // Vlastní implementace smí prohlásit kontrolu za nedopadající i z jiného
        // důvodu (kontrola 132 se týká jen opravného hlášení), proto se testuje
        // jen odvození z přítomnosti atributů.
        $evaluator = new JmhzScenario1ControlEvaluator(
            JmhzControlSourceCatalog::load()->parameters(),
            new JmhzDeadlinePolicy(CzechPayrollRulesets2026::provider()),
        );
        $notApplicable = array_values(array_filter(
            $report->findings,
            static fn (JmhzControlFinding $finding): bool
                => $finding->outcome === JmhzControlOutcome::NotApplicable
                && !$evaluator->handles($finding->controlId),
        ));

        // Každá kontrola katalogu už má vědomé rozhodnutí (viz
        // JmhzControlCatalogCoverageTest), takže odvození z přítomnosti
        // atributů zůstává jen jako pojistka pro případnou novou kontrolu.
        foreach ($notApplicable as $finding) {
            foreach ($finding->attributeIds as $attributeId) {
                self::assertFalse(
                    $projection->has($attributeId),
                    "Kontrola {$finding->controlId} je vedená jako nedopadající,"
                        . " ale atribut {$attributeId} v podání je.",
                );
            }
        }
    }

    private function assertEveryCatalogControlGetsExactlyOneDisposition(JmhzControlEvaluationReport $report): void
    {
        $catalog = JmhzControlSourceCatalog::load();
        $seen = [];
        foreach ($report->findings as $finding) {
            $seen[$finding->controlId] = true;
        }

        self::assertSame(
            array_keys($catalog->definitions()),
            array_keys($seen),
        );
    }

    /**
     * Guard proti tichému přesunu sazby mezi kontrolami: každá parametrická
     * konstanta, kterou katalog přiřadil implementované kontrole, musí být
     * v implementaci vědomě uvedená.
     */
    public function testImplementedControlsDeclareEveryParameterTheCatalogAssignsThem(): void
    {
        $catalog = JmhzControlSourceCatalog::load();
        $parameters = $catalog->parameters();
        $evaluator = new JmhzScenario1ControlEvaluator(
            $parameters,
            new JmhzDeadlinePolicy(CzechPayrollRulesets2026::provider()),
        );
        $declared = $evaluator->declaredParameterKeys();

        $unenforced = $evaluator->unenforcedParameterKeys();

        foreach ($evaluator->implementedControlIds() as $controlId) {
            $assigned = $parameters->keysForControl($controlId);
            foreach ($assigned as $key) {
                self::assertContains(
                    $key,
                    array_merge($declared[$controlId] ?? [], $unenforced[$controlId] ?? []),
                    "Kontrola {$controlId} neuvádí parametr {$key} z katalogu.",
                );
            }
        }
    }

    /**
     * Deklarovat sazbu a nepoužít ji je horší než ji nedeklarovat: guard nad
     * katalogem je pak spokojený, přestože kontrola z parametru nic nečte.
     * Vědomé neuplatnění proto musí být přiznané zvlášť a doložené odchylkou.
     */
    public function testDeclaredParametersAreActuallyReadByTheEvaluator(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 4)
                . '/src/Service/Payroll/Submission/Jmhz/JmhzScenario1ControlEvaluator.php',
        );
        $evaluator = new JmhzScenario1ControlEvaluator(
            JmhzControlSourceCatalog::load()->parameters(),
            new JmhzDeadlinePolicy(CzechPayrollRulesets2026::provider()),
        );

        foreach ($evaluator->declaredParameterKeys() as $controlId => $keys) {
            foreach ($keys as $key) {
                self::assertStringContainsString(
                    "'{$key}'",
                    $source,
                    "Kontrola {$controlId} deklaruje parametr {$key}, ale nikde ho nečte.",
                );
            }
        }
        foreach ($evaluator->unenforcedParameterKeys() as $controlId => $keys) {
            self::assertArrayHasKey(
                $controlId,
                $evaluator->documentedDeviations(),
                "Neuplatněný parametr u kontroly {$controlId} musí být přiznaný jako odchylka.",
            );
            self::assertNotSame([], $keys);
        }
    }

    private function assertCatalogPinIsCarriedIntoTheReport(JmhzControlEvaluationReport $report): void
    {
        self::assertSame(JmhzControlSourceCatalog::CATALOG_KEY, $report->catalogKey);
        self::assertSame(
            JmhzControlSourceCatalog::MANIFEST_SHA256,
            $report->catalogManifestSha256,
        );
    }

    /**
     * Jediná kontrola, která spojí souhrn za zaměstnavatele s individualizovanými
     * součástmi. Bez ní projde podání, kde se odvod a jeho rozpad rozcházejí.
     */
    #[JmhzRejects([12])]
    public function testEmployeeInsuranceMustMatchTheSumOfForms(): void
    {
        $report = $this->validate(str_replace(
            '<form:socialniPojisteni>71</form:socialniPojisteni>',
            '<form:socialniPojisteni>60</form:socialniPojisteni>',
            JmhzXmlSample::minimal(),
        ));

        self::assertContains(12, $this->failedIds($report));
    }

    /**
     * Regrese na skutečné odmítnutí z testovacího prostředí ČSSZ: podání bez
     * vyměřovacího základu (10477) tam skončilo chybou 20315. Vykázané
     * pojistné se porovnává se základem a chybějící základ se bere jako nula.
     */
    #[JmhzRejects([118])]
    public function testInsuranceWithoutAssessmentBaseIsRefusedLikeCsszDoes(): void
    {
        $sample = JmhzXmlSample::minimal();
        $stripped = preg_replace(
            '~\s*<form:vymerovaciZaklad>\s*<form:castkaOdvodPojistneho>'
                . '.*?</form:vymerovaciZaklad>~s',
            '',
            $sample,
        );
        self::assertNotSame($sample, $stripped);

        self::assertContains(118, $this->failedIds($this->validate((string) $stripped)));
    }

    /**
     * Druhá půlka téhož odmítnutí. Po doplnění základu vrátila ČSSZ 20216
     * a 20284: ve větvi `bezPriznaku` vede matice datových scénářů dílčí
     * základy podle § 5a jako povinné, jakmile je základ nenulový.
     *
     * Tohle je přesně místo, kde byla brána děravá — obě kontroly se
     * podmiňovaly druhem činnosti (10239), který se v tomhle scénáři
     * nevyplňuje, takže se nespustily nikdy.
     */
    #[JmhzRejects([216, 284])]
    public function testAssessmentBaseWithoutParagraph5SplitIsRefused(): void
    {
        $sample = JmhzXmlSample::minimal();
        $stripped = preg_replace(
            '~\s*<form:vymerovaciZakladParagraf5>.*?</form:vymerovaciZakladParagraf5>~s',
            '',
            $sample,
        );
        self::assertNotSame($sample, $stripped);

        $failed = $this->failedIds($this->validate((string) $stripped));
        self::assertContains(216, $failed);
        self::assertContains(284, $failed);
    }

    /**
     * Sazba se bere z katalogu k prvnímu dni období, ne z literálu — a rozdíl
     * o korunu je vada, ne zaokrouhlení. Rozejde se přitom i součet dílčích
     * základů, takže padne i kontrola 216.
     */
    #[JmhzRejects([118, 216])]
    public function testInsuranceThatDoesNotMatchTheRateIsRefused(): void
    {
        $report = $this->validate(str_replace(
            '<form:castkaOdvodPojistneho>1000</form:castkaOdvodPojistneho>',
            '<form:castkaOdvodPojistneho>1001</form:castkaOdvodPojistneho>',
            JmhzXmlSample::minimal(),
        ));

        $failed = $this->failedIds($report);
        self::assertContains(118, $failed);
        self::assertContains(216, $failed);
    }

    /**
     * Ve větvi `cinnostKS` jsou dílčí základy podle § 5a mimo datový scénář —
     * doloženo maticí scénářů i tím, že skutečná přijatá hlášení je nemají.
     * Kdyby se kontrola pouštěla i tam, brána by blokovala správná podání.
     */
    public function testParagraph5IsNotRequiredOutsideItsScenario(): void
    {
        $sample = str_replace(
            ['<form:bezPriznaku>', '</form:bezPriznaku>'],
            ['<form:cinnostKS>', '</form:cinnostKS>'],
            preg_replace(
                '~\s*<form:vymerovaciZakladParagraf5>.*?</form:vymerovaciZakladParagraf5>~s',
                '',
                JmhzXmlSample::minimal(),
            ) ?? '',
        );

        $failed = $this->failedIds($this->validate($sample));
        self::assertNotContains(216, $failed);
        self::assertNotContains(284, $failed);
    }

    #[JmhzRejects([244])]
    public function testCreditsWithoutSignedDeclarationAreRefused(): void
    {
        $report = $this->validate(str_replace(
            '<form:prohlaseniPoplatnika>false</form:prohlaseniPoplatnika>',
            '<form:prohlaseniPoplatnika>false</form:prohlaseniPoplatnika>'
                . "\n<form:prohlaseniPoplatnikaDane><form:zakladniSleva>2570</form:zakladniSleva>"
                . '</form:prohlaseniPoplatnikaDane>',
            JmhzXmlSample::minimal(),
        ));

        self::assertContains(244, $this->failedIds($report));
    }

    /**
     * Vykázaná nula slevu neuplatňuje. Katalog zakazuje „nabývat hodnot",
     * ne uvést nulu — jinak by neprošel ani zaměstnanec bez prohlášení.
     */
    private function assertZeroTaxBonusWithoutDeclarationIsAccepted(JmhzControlEvaluationReport $report): void
    {
        self::assertNotContains(244, $this->failedIds($report));
    }

    #[JmhzRejects([248])]
    public function testSummaryDataOnNonPrimaryEmploymentIsRefused(): void
    {
        $report = $this->validate(JmhzXmlSample::document(
            JmhzXmlSample::form('1000000001', '2000000000000000000001')
                . JmhzXmlSample::form('1000000012', '2000000000000000000002', primary: false),
            formCount: 4,
        ));

        self::assertContains(248, $this->failedIds($report));
    }

    /** @return iterable<string,array{string}> */
    public static function nonPrimaryFormTypes(): iterable
    {
        yield 'činnost KS' => ['cinnostKS'];
        yield 'odložený příjem' => ['odlozenyPrijem'];
    }

    /**
     * IN37 (10495 = NE) odebírá souhrnná data zaměstnance i z formulářů
     * činnosti KS a odloženého příjmu: kontrola 248 je u druhého vztahu
     * téže osoby odmítne, u primárního vztahu je ponechá.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('nonPrimaryFormTypes')]
    #[JmhzRejects([248])]
    public function testSummaryDataOnNonPrimaryEmploymentIsRefusedOnOtherForms(string $formType): void
    {
        $secondary = str_replace(
            ['<form:bezPriznaku>', '</form:bezPriznaku>'],
            ["<form:{$formType}>", "</form:{$formType}>"],
            JmhzXmlSample::form('1000000012', '2000000000000000000002', primary: false),
        );
        $report = $this->validate(JmhzXmlSample::document(
            JmhzXmlSample::form('1000000001', '2000000000000000000001') . $secondary,
            formCount: 4,
        ));
        self::assertContains(248, $this->failedIds($report));

        $primary = str_replace('<primarniPpv>false</primarniPpv>', '<primarniPpv>true</primarniPpv>', $secondary);
        $report = $this->validate(JmhzXmlSample::document($primary, formCount: 2));
        self::assertNotContains(248, $this->failedIds($report));
    }

    #[JmhzRejects([227, 235])]
    public function testDeclaredFormCountMustMatchReality(): void
    {
        $report = $this->validate(JmhzXmlSample::document(
            JmhzXmlSample::form('1000000001', '2000000000000000000001'),
            formCount: 9,
        ));

        self::assertContains(235, $this->failedIds($report));
        self::assertContains(227, $this->failedIds($report));
    }

    #[JmhzRejects([84])]
    public function testPackageOrdinalBeyondPackageCountFails(): void
    {
        $report = $this->validate(str_replace(
            '<balikPoradi>1</balikPoradi>',
            '<balikPoradi>3</balikPoradi>',
            JmhzXmlSample::minimal(),
        ));

        self::assertContains(84, $this->failedIds($report));
    }

    #[JmhzRejects([157])]
    public function testEldpCodeMustComeFromThePinnedCodebook(): void
    {
        $report = $this->validate(str_replace(
            '<form:kod>1++</form:kod>',
            '<form:kod>9ZZ</form:kod>',
            JmhzXmlSample::minimal(),
        ));

        self::assertContains(157, $this->failedIds($report));
    }

    /**
     * Kód ELDP je tří- až čtyřznakový a první pozice je druh činnosti o jednom
     * nebo dvou znacích. Pozice se proto počítají od konce, ne od začátku.
     */
    public function testFourCharacterEldpCodePositionsAreReadFromTheEnd(): void
    {
        $report = $this->validate(str_replace(
            '<form:kod>1++</form:kod>',
            '<form:kod>ZCV+</form:kod>',
            JmhzXmlSample::minimal(),
        ));

        self::assertNotContains(157, $this->failedIds($report));
        // Druhá pozice V omezuje započtené dny délkou intervalu, ne nulou.
        self::assertNotContains(135, $this->failedIds($report));
    }

    #[JmhzRejects([267])]
    public function testWageBreakdownWithZeroWageIsRefused(): void
    {
        $report = $this->validate(str_replace(
            '<form:mzdaZuctovana>1000</form:mzdaZuctovana>',
            '<form:mzdaZuctovana>0</form:mzdaZuctovana>',
            JmhzXmlSample::minimal(),
        ));

        self::assertContains(267, $this->failedIds($report));
    }

    #[JmhzRejects([306, 354])]
    public function testFormGuidMustBeUniqueWithinSubmission(): void
    {
        $report = $this->validate(JmhzXmlSample::document(
            JmhzXmlSample::form('1000000001', '2000000000000000000001')
                . JmhzXmlSample::form('1000000012', '2000000000000000000002', primary: false),
            formCount: 4,
        ));

        self::assertContains(306, $this->failedIds($report));
        self::assertContains(354, $this->failedIds($report));
    }

    #[JmhzRejects([232])]
    public function testMissingSummaryLayerBreaksRegularStructure(): void
    {
        $xml = (string) preg_replace(
            '~<so:souhrn>.*?</so:souhrn>~s',
            '',
            JmhzXmlSample::minimal(),
        );
        $report = $this->validate($xml);

        self::assertContains(232, $this->failedIds($report));
    }

    public function testContentCorrectionIsAllowedAfterTheStornoWindow(): void
    {
        $report = $this->validate(
            $this->amendmentXml(),
            new JmhzControlContext('2026-08-21', schemaValidated: true),
        );

        self::assertSame(JmhzControlOutcome::NotApplicable, $this->finding($report, 204)->outcome);
        self::assertNotContains(204, $this->failedIds($report));
    }

    #[JmhzRejects([204])]
    public function testComponentCancellationAfterTheWindowFailsControl204(): void
    {
        $report = $this->validate(
            $this->amendmentXml('S', keepBody: false),
            new JmhzControlContext('2026-08-21', schemaValidated: true),
        );

        self::assertContains(204, $this->failedIds($report));
    }

    #[JmhzRejects([237])]
    public function testCancellationFormWithDataFailsControl237(): void
    {
        $report = $this->validate(
            $this->amendmentXml('S'),
            new JmhzControlContext('2026-08-14', schemaValidated: true),
        );

        self::assertContains(237, $this->failedIds($report));
    }

    #[JmhzRejects([233])]
    public function testEmptyAmendmentFailsControl233(): void
    {
        $xml = (string) preg_replace(
            '~\s*<so:souhrn>.*?</formulareOsob>~s',
            '',
            $this->amendmentXml(),
        );

        self::assertContains(233, $this->failedIds($this->validate($xml)));
    }

    #[JmhzRejects([132])]
    public function testContentCorrectionAfterTenYearMaximumFailsControl132(): void
    {
        $report = $this->validate(
            $this->amendmentXml(),
            new JmhzControlContext('2037-01-01', schemaValidated: true),
        );

        self::assertContains(132, $this->failedIds($report));
    }

    #[JmhzRejects([132])]
    public function testDecemberCorrectionUsesFollowingJanuaryDueYearForControl132(): void
    {
        $xml = str_replace(
            '<mesic>7</mesic>',
            '<mesic>12</mesic>',
            $this->amendmentXml(),
        );

        self::assertNotContains(132, $this->failedIds($this->validate(
            $xml,
            new JmhzControlContext('2037-12-31', schemaValidated: true),
        )));
        self::assertContains(132, $this->failedIds($this->validate(
            $xml,
            new JmhzControlContext('2038-01-01', schemaValidated: true),
        )));
    }

    /**
     * Kontroly mimo profil se nesmí vypnout natvrdo. Jakmile se rozhodný
     * atribut v podání objeví, musí se z nich stát viditelná mezera v pokrytí,
     * ne tichá výjimka.
     */
    public function testOutOfProfileControlBecomesACoverageGapWhenItsTriggerAppears(): void
    {
        $clean = $this->validate(JmhzXmlSample::minimal());
        self::assertSame(
            JmhzControlOutcome::NotApplicable,
            $this->finding($clean, 293)->outcome,
        );

        $withStudy = $this->validate(str_replace(
            '</form:mzda>',
            '</form:mzda>'
                . "\n<form:teoretickaPraktickaPriprava><form:obdobi>"
                . '<form:datumOd>2026-07-01</form:datumOd>'
                . '</form:obdobi></form:teoretickaPraktickaPriprava>',
            JmhzXmlSample::minimal(),
        ));

        self::assertSame(
            JmhzControlOutcome::Unimplemented,
            $this->finding($withStudy, 293)->outcome,
        );
    }

    /**
     * Kontroly 61 a 62 nedělají nic jiného než validaci proti XSD. Vykázat je
     * jako splněné smí jen ten, kdo ji opravdu provedl.
     */
    public function testSchemaControlsNeedProofThatSchemaValidationRan(): void
    {
        // Chybějící důkaz o validaci není rozhodnutí ČSSZ, ale mezera na naší
        // straně — musí proto blokovat odeslání, ne se jen tiše zaznamenat.
        $without = $this->validate(JmhzXmlSample::minimal());
        self::assertSame(
            JmhzControlOutcome::Unverifiable,
            $this->finding($without, 61)->outcome,
        );
        self::assertNotSame([], $without->coverageGaps());
        self::assertFalse($without->submittable());

        $with = $this->validate(
            JmhzXmlSample::minimal(),
            new JmhzControlContext('2026-08-14', null, true),
        );
        self::assertSame(JmhzControlOutcome::Passed, $this->finding($with, 61)->outcome);
    }

    public function testCleanSubmissionIsSubmittableOnceSchemaValidationIsProven(): void
    {
        $report = $this->validate(
            JmhzXmlSample::minimal(),
            new JmhzControlContext('2026-08-14', null, true),
        );

        self::assertSame([], $report->blocking());
        self::assertSame([], $report->coverageGaps());
        self::assertTrue($report->submittable());
    }

    /**
     * ELDP sekce se skládá ze dvou úrovní: kód a počet dnů leží přímo v `eldp`,
     * odečítané doby o úroveň hlouběji. Seskupení podle přímého rodiče proto
     * jednu sekci rozpadlo na dvě skupiny — kontrola 309 pak nikdy neměla obě
     * hodnoty pohromadě a tiše procházela i tam, kde počet dnů neseděl.
     */
    #[JmhzRejects([309])]
    public function testInsuranceDaysAgainstDeductedTimeSeesTheWholeEldpSection(): void
    {
        $report = $this->validate(str_replace(
            '<form:vymerovaciZaklad>1000</form:vymerovaciZaklad>',
            '<form:vymerovaciZaklad>1000</form:vymerovaciZaklad>'
                . "\n<form:odecitaneDny><form:odecitaneDobyCelkem>5</form:odecitaneDobyCelkem>"
                . '</form:odecitaneDny>',
            str_replace('<form:kod>1++</form:kod>', '<form:kod>TZ+</form:kod>', JmhzXmlSample::minimal()),
        ));

        self::assertContains(309, $this->failedIds($report));
    }

    /**
     * Druhá strana téhož rozpadu: kontrola 307 naopak falešně selhávala,
     * protože skupina s odečítanými dobami nikdy neobsahovala kód ELDP,
     * který přitom v téže sekci byl.
     */
    public function testEldpDetailIsNotReportedAsOrphanedWhenTheCodeIsPresent(): void
    {
        $report = $this->validate(str_replace(
            '<form:vymerovaciZaklad>1000</form:vymerovaciZaklad>',
            '<form:vymerovaciZaklad>1000</form:vymerovaciZaklad>'
                . "\n<form:vylouceneDny><form:vylouceneDobyCelkem>3</form:vylouceneDobyCelkem>"
                . '</form:vylouceneDny>',
            JmhzXmlSample::minimal(),
        ));

        self::assertNotContains(307, $this->failedIds($report));
    }

    /**
     * Brána u kontroly 103 stála na nepřítomnosti identifikace, tedy přesně na
     * tom porušení, které měla chytat. Evidované dočasné přidělení bez
     * identifikace uživatele tak procházelo jako „kontrola nedopadá".
     */
    #[JmhzRejects([103])]
    public function testTemporaryAssignmentWithoutIdentificationIsRefused(): void
    {
        $report = $this->validate(str_replace(
            '<form:docasnePrideleniEvidovano>false</form:docasnePrideleniEvidovano>',
            '<form:docasnePrideleniEvidovano>true</form:docasnePrideleniEvidovano>',
            JmhzXmlSample::minimal(),
        ));

        self::assertContains(103, $this->failedIds($report));
    }

    /**
     * Kontroly 103 a 81 — uživatel dočasného přidělení identifikovaný rodným
     * číslem (10457) je třetí přípustná identifikace a rodné číslo musí
     * splnit modulo. Kontrola 81 dřív implementaci neměla.
     */
    #[JmhzRejects([81])]
    public function testTemporaryAssignmentUserBirthNumberMustSatisfyModulo(): void
    {
        $xml = static fn (string $birthNumber): string => str_replace(
            '<form:docasnePrideleniEvidovano>false</form:docasnePrideleniEvidovano>',
            '<form:docasnePrideleniEvidovano>true</form:docasnePrideleniEvidovano>'
                . '<form:docasnePrideleni><form:uzivatel><form:rodneCislo>' . $birthNumber
                . '</form:rodneCislo></form:uzivatel></form:docasnePrideleni>',
            JmhzXmlSample::minimal(),
        );

        $valid = $this->validate($xml('1504110003'));
        self::assertSame(JmhzControlOutcome::Passed, $this->finding($valid, 81)->outcome);
        self::assertSame(JmhzControlOutcome::Passed, $this->finding($valid, 103)->outcome);

        $invalid = $this->validate($xml('1504110004'));
        self::assertContains(81, $this->failedIds($invalid));
        self::assertStringNotContainsString('1504110004', $this->finding($invalid, 81)->message);
    }

    /**
     * Kontrola, jejíž vstupy v podání nejsou, se nesmí hlásit jako splněná.
     * „Prošlo" a „nebylo co číst" jsou dvě různé odpovědi.
     */
    private function assertControlThatReadsNothingIsNotReportedAsPassed(JmhzControlEvaluationReport $report): void
    {
        // 23 porovnává neodpracované hodiny s dovolenou; první profil ani
        // jedno nevykazuje, takže kontrola nemá co číst.
        self::assertSame(
            JmhzControlOutcome::NotApplicable,
            $this->finding($report, 23)->outcome,
        );
    }

    /**
     * Zaměstnání malého rozsahu nemá ve slovníku 1.4.1.6 mapování na XSD,
     * takže se z podání nedá přečíst. Kontrola 133 se proto nesmí tvářit,
     * že něco ověřila.
     */
    private function assertControlStandingOnAnUnmappedAttributeIsNotEvaluable(JmhzControlEvaluationReport $report): void
    {
        self::assertSame(
            JmhzControlOutcome::NotEvaluable,
            $this->finding($report, 133)->outcome,
        );
    }

    /**
     * Chybějící protějšek není nula. Vykázané pojistné k úhradě bez pojistného
     * celkem se nesmí odbýt jako „kontrola nedopadá" — je to přesně ten rozpor,
     * kvůli kterému kontrola existuje.
     */
    #[JmhzRejects([4, 13])]
    public function testHalfOfAPairIsAFindingNotAnExcuse(): void
    {
        $report = $this->validate(JmhzXmlSample::withPvpoj(<<<'XML'
                <pvpoj:pojistne>
                  <pvpoj:zakladZamestnavateleA>1000</pvpoj:zakladZamestnavateleA>
                  <pvpoj:pojistneZamestnavateleA>248</pvpoj:pojistneZamestnavateleA>
                  <pvpoj:pojistneZamestnavateleCelkem>248</pvpoj:pojistneZamestnavateleCelkem>
                  <pvpoj:pojistneZamestnance>71</pvpoj:pojistneZamestnance>
                </pvpoj:pojistne>
                <pvpoj:pojistneUhrada>319</pvpoj:pojistneUhrada>
            XML));

        self::assertContains(4, $this->failedIds($report));
        self::assertContains(13, $this->failedIds($report));
    }

    /**
     * Odvod, který nedokládá žádná součást, je rozpor mezi pojistnou částí
     * a individualizovanou — a to je jediná kontrola, která je spojuje.
     */
    #[JmhzRejects([12])]
    public function testEmployeeInsuranceWithoutAnySupportingFormFails(): void
    {
        $xml = (string) preg_replace(
            '~\s*<form:pojisteniZamestnanec>.*?</form:pojisteniZamestnanec>~s',
            '',
            JmhzXmlSample::minimal(),
        );

        self::assertContains(12, $this->failedIds($this->validate($xml)));
    }

    /**
     * Třetí pravidlo kontroly 135: mimo pozice P a V, s třetí pozicí „T"
     * a uvedenými odečtenými dobami je počet započtených dnů dán přesně.
     */
    #[JmhzRejects([135])]
    public function testInsuranceDaysMustMatchTheIntervalReducedByDeductedTime(): void
    {
        $report = $this->validate(str_replace(
            '<form:vymerovaciZaklad>1000</form:vymerovaciZaklad>',
            '<form:vymerovaciZaklad>1000</form:vymerovaciZaklad>'
                . "\n<form:odecitaneDny><form:odecitaneDobyCelkem>5</form:odecitaneDobyCelkem>"
                . '</form:odecitaneDny>',
            str_replace('<form:kod>1++</form:kod>', '<form:kod>1DT</form:kod>', JmhzXmlSample::minimal()),
        ));

        self::assertContains(135, $this->failedIds($report));
    }

    /**
     * Ověřeno proti oficiálním příkladům ČSSZ: u nulového vyměřovacího základu
     * se odpovídající pojistné neuvádí vůbec. Trvat na dvojici by odmítalo
     * podání, která ČSSZ sama rozesílá jako vzor.
     */
    public function testZeroBaseMayOmitTheMatchingInsuranceAmount(): void
    {
        $report = $this->validate(JmhzXmlSample::withPvpoj(<<<'XML'
                <pvpoj:pojistne>
                  <pvpoj:zakladZamestnavateleA>1000</pvpoj:zakladZamestnavateleA>
                  <pvpoj:pojistneZamestnavateleA>248</pvpoj:pojistneZamestnavateleA>
                  <pvpoj:zakladZamestnavateleB>0</pvpoj:zakladZamestnavateleB>
                  <pvpoj:zakladZamestnavateleC>0</pvpoj:zakladZamestnavateleC>
                  <pvpoj:pojistneZamestnavateleCelkem>248</pvpoj:pojistneZamestnavateleCelkem>
                  <pvpoj:pojistneZamestnance>71</pvpoj:pojistneZamestnance>
                  <pvpoj:pojistneCelkem>319</pvpoj:pojistneCelkem>
                </pvpoj:pojistne>
                <pvpoj:pojistneUhrada>319</pvpoj:pojistneUhrada>
            XML));

        self::assertNotContains(10, $this->failedIds($report));
        self::assertNotContains(167, $this->failedIds($report));
    }

    /**
     * Nenulový základ bez pojistného je naopak vada — dopočítat ho nulou by
     * zakrylo neodvedené pojistné.
     */
    #[JmhzRejects([10])]
    public function testNonZeroBaseWithoutInsuranceStillFails(): void
    {
        $report = $this->validate(JmhzXmlSample::withPvpoj(<<<'XML'
                <pvpoj:pojistne>
                  <pvpoj:zakladZamestnavateleA>1000</pvpoj:zakladZamestnavateleA>
                  <pvpoj:pojistneZamestnavateleA>248</pvpoj:pojistneZamestnavateleA>
                  <pvpoj:zakladZamestnavateleB>5000</pvpoj:zakladZamestnavateleB>
                  <pvpoj:pojistneZamestnavateleCelkem>248</pvpoj:pojistneZamestnavateleCelkem>
                  <pvpoj:pojistneZamestnance>71</pvpoj:pojistneZamestnance>
                  <pvpoj:pojistneCelkem>319</pvpoj:pojistneCelkem>
                </pvpoj:pojistne>
                <pvpoj:pojistneUhrada>319</pvpoj:pojistneUhrada>
            XML));

        self::assertContains(10, $this->failedIds($report));
    }

    /**
     * Katalog žádá, aby hodnota byla z číselníku CISOB, ne aby se název shodoval
     * na bajt: ČSSZ ve vlastním příkladu píše u kódu 554782 „Praha", zatímco
     * číselník má „Hlavní město Praha".
     */
    public function testMunicipalityIsCheckedByCodeNotByLiteralName(): void
    {
        $report = $this->validate(str_replace(
            ['<form:obec>Brno</form:obec>', '<form:kodObce>582786</form:kodObce>'],
            ['<form:obec>Praha</form:obec>', '<form:kodObce>554782</form:kodObce>'],
            JmhzXmlSample::minimal(),
        ));

        self::assertNotContains(152, $this->failedIds($report));
        self::assertNotContains(335, $this->failedIds($report));
    }

    #[JmhzRejects([152, 335])]
    public function testUnknownMunicipalityCodeStillFails(): void
    {
        $report = $this->validate(str_replace(
            '<form:kodObce>582786</form:kodObce>',
            '<form:kodObce>999999</form:kodObce>',
            JmhzXmlSample::minimal(),
        ));

        self::assertContains(152, $this->failedIds($report));
        self::assertContains(335, $this->failedIds($report));
    }

    /**
     * Prázdný kontejner není hodnota. Bez tohohle rozlišení shodil
     * `<form:zalohaNaDan/>` celé promítnutí — a přitom se v oficiálních
     * příkladech ČSSZ běžně vyskytuje.
     */
    public function testEmptyContainerDoesNotBreakTheProjection(): void
    {
        $report = $this->validate(str_replace(
            '<form:odpracovaneDny>',
            '<form:odpracovaneHodiny/><form:odpracovaneDny>',
            JmhzXmlSample::minimal(),
        ));

        self::assertNotSame([], $report->findings);
    }

    /**
     * Přetečené datum se nesmí tiše posunout. `createFromFormat` z „2026-02-30"
     * udělá 2. březen, takže by se interval počítal z data, které v podání není.
     */
    public function testOverflowedDateDoesNotSilentlyShift(): void
    {
        $report = $this->validate(str_replace(
            '<form:pojisteniDo>2026-07-31</form:pojisteniDo>',
            '<form:pojisteniDo>2026-07-32</form:pojisteniDo>',
            JmhzXmlSample::minimal(),
        ));

        // Tvar data hlídá XSD, sem se takové datum v ostrém běhu nedostane.
        // Podstatné je, že se z něj nespočítá délka intervalu — kontrola 134
        // by jinak porovnávala počet dnů proti smyšlenému rozsahu.
        self::assertNotContains(134, $this->failedIds($report));
    }

    /**
     * Den vyhodnocení se bere v českém čase. V UTC by mezi půlnocí a druhou
     * hodinou letního času prvního dne měsíce vycházel ještě měsíc předchozí
     * a hlášení za právě skončený měsíc by se odmítlo jako nedokončené.
     */
    public function testEvaluationDayFollowsTheCzechCalendar(): void
    {
        $context = JmhzControlContext::today();
        $czechToday = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Prague')))
            ->format('Y-m-d');

        self::assertSame($czechToday, $context->evaluatedOn);
    }

    /**
     * Sleva podle § 7a se vykazuje třemi položkami u součásti (10372, 10373,
     * 10374) a úhrnem v pojistné části. Když sedí, nesmí na ní uvíznout žádná
     * kontrola — dokud rozpad neexistoval, blokovalo podání už jen to, že se
     * sleva uplatnila.
     */
    public function testAppliedEmployerDiscountPassesEveryControl(): void
    {
        $report = $this->validate(JmhzXmlSample::withEmployerDiscount());

        self::assertSame([], $this->failedIds($report));
        self::assertSame([], $this->blockingIds($report));
        foreach ([1, 45, 137, 138, 158, 188, 207] as $controlId) {
            self::assertSame(
                JmhzControlOutcome::Passed,
                $this->finding($report, $controlId)->outcome,
                "Kontrola {$controlId} neproběhla nad uplatněnou slevou.",
            );
        }
    }

    /**
     * § 7a odst. 1 písm. g): zaměstnanci mladšímu 21 let sleva náleží i při
     * plném úvazku, takže rozsah kratší doby se u něj uvést nesmí.
     */
    public function testUnder21DiscountWithoutShorterWorkingTimePasses(): void
    {
        $report = $this->validate(JmhzXmlSample::withEmployerDiscount('G', null));

        self::assertSame([], $this->failedIds($report));
        self::assertSame(
            JmhzControlOutcome::Passed,
            $this->finding($report, 138)->outcome,
        );
    }

    /**
     * Regrese proti skutečnému protokolu ČSSZ: hlášení za 08/2026
     * (VS 4442070407) neslo u zaměstnance bez prohlášení `form:danBonus` = 0
     * a ČSSZ formulář odmítla nepropustnou chybou 40244 s odkazem na atribut
     * 10306. „Vyplněný" atribut je tedy přítomnost elementu, ne až nenulová
     * částka — dokud se nula tolerovala, svítila kontrola 244 zeleně a podání
     * odešlo do odmítnutí.
     */
    #[JmhzRejects([244])]
    public function testZeroTaxBonusWithoutDeclarationIsRefused(): void
    {
        $xml = str_replace(
            '<form:danZalohaPoSleve>150</form:danZalohaPoSleve>',
            '<form:danZalohaPoSleve>150</form:danZalohaPoSleve>'
                . "\n                        <form:danBonus>0</form:danBonus>",
            JmhzXmlSample::minimal(),
        );
        self::assertStringContainsString('<form:danBonus>0</form:danBonus>', $xml);
        self::assertStringContainsString(
            '<form:prohlaseniPoplatnika>false</form:prohlaseniPoplatnika>',
            $xml,
        );

        $report = $this->validate($xml);

        self::assertContains(244, $this->failedIds($report));
        self::assertFalse($report->submittable());
    }

    #[JmhzRejects([45])]
    public function testShorterWorkingTimeAboveThirtyHoursIsRefused(): void
    {
        $report = $this->validate(JmhzXmlSample::withEmployerDiscount('A', '30.01'));

        self::assertContains(45, $this->failedIds($report));
        self::assertFalse($report->submittable());
    }

    #[JmhzRejects([138])]
    public function testShorterWorkingTimeIsRequiredForReasonsAtoF(): void
    {
        $report = $this->validate(JmhzXmlSample::withEmployerDiscount('A', null));

        self::assertContains(138, $this->failedIds($report));
        self::assertFalse($report->submittable());
    }

    #[JmhzRejects([138])]
    public function testShorterWorkingTimeIsForbiddenForReasonG(): void
    {
        $report = $this->validate(JmhzXmlSample::withEmployerDiscount('G', '20.00'));

        self::assertContains(138, $this->failedIds($report));
    }

    #[JmhzRejects([158])]
    public function testDiscountReasonMustComeFromTheCodebook(): void
    {
        $report = $this->validate(JmhzXmlSample::withEmployerDiscount('H', '20.00'));

        self::assertContains(158, $this->failedIds($report));
        self::assertFalse($report->submittable());
    }

    /**
     * Kontrola 207 — pojistná část vykazuje úhrn základů zaměstnanců se
     * slevou. Když neodpovídá součtu za součásti, počítá se sleva z jiného
     * čísla, než jaké podání dokládá.
     */
    #[JmhzRejects([207])]
    public function testDiscountBaseMustMatchTheSumOfClaimingForms(): void
    {
        $report = $this->validate(JmhzXmlSample::document(
            JmhzXmlSample::form(
                '1000000001',
                '2000000000000000000001',
                discount: JmhzXmlSample::discountBlock(),
            ),
            pvpoj: JmhzXmlSample::discountPvpoj(base: 900, discount: 45),
        ));

        self::assertContains(207, $this->failedIds($report));
    }

    /**
     * Kontrola 188 — vykonává-li zaměstnanec u téhož zaměstnavatele víc
     * pracovních poměrů, sleva náleží jen z jednoho z nich.
     */
    #[JmhzRejects([188])]
    public function testDiscountOnTwoEmploymentsOfOnePersonIsRefused(): void
    {
        $report = $this->validate(JmhzXmlSample::document(
            JmhzXmlSample::form(
                '1000000001',
                '2000000000000000000001',
                discount: JmhzXmlSample::discountBlock(),
            )
                . JmhzXmlSample::form(
                    '1000000001',
                    '2000000000000000000002',
                    primary: false,
                    discount: JmhzXmlSample::discountBlock(),
                ),
            formCount: 4,
            pvpoj: JmhzXmlSample::discountPvpoj(headcount: 2, base: 2_000, discount: 100),
        ));

        self::assertContains(188, $this->failedIds($report));
    }

    /**
     * Okruh podle § 7a odst. 1 (kontrola 42) i platnost oznámeného záměru
     * podle § 7a odst. 5 (kontrola 291) se z hotového XML přečíst nedají —
     * druh činnosti ani evidenci OZUSPOJ podání nenese. Nesmí se proto
     * vydávat za splněné.
     */
    public function testDiscountScopeAndIntentControlsAreReportedAsNotEvaluable(): void
    {
        $report = $this->validate(JmhzXmlSample::withEmployerDiscount());

        foreach ([42, 291] as $controlId) {
            self::assertSame(
                JmhzControlOutcome::NotEvaluable,
                $this->finding($report, $controlId)->outcome,
            );
        }
    }

    /**
     * Kontrola 22 (katalog 1.4.2.10) je nepropustná DIS kontrola bez
     * atributu, který by v podání chyběl, takže dopadá na KAŽDÉ podání. Bez
     * vědomého zařazení mezi lokálně neověřitelné by skončila jako nepokrytá
     * a zablokovala by odeslání všeho.
     */
    /**
     * Kontrola 368 (katalog 1.4.2.11): dny pojištění ELDP sekce nesmí
     * přesáhnout platnost jejího kódu. Interval se počítá včetně krajních
     * dnů jako ve vzoru Pokynů 1.4.14, Příloha A (1. 2. až 28. 2. = 28 dnů),
     * takže 15 dnů za 1. až 15. 7. projde a 16 dnů ne. Je to jediné čtení
     * katalogu, se kterým projdou vzory, proto není mezi odchylkami.
     */
    #[JmhzRejects([368])]
    public function testEldpDaysMustFitTheCodeValidityIncludingBothEnds(): void
    {
        $sections = static fn (int $days): string => <<<XML
                              <form:eldp>
                                <form:kod>1++</form:kod>
                                <form:platnostOd>2026-07-01</form:platnostOd>
                                <form:platnostDo>2026-07-15</form:platnostDo>
                                <form:pocetDnu>{$days}</form:pocetDnu>
                                <form:vymerovaciZaklad>1000</form:vymerovaciZaklad>
                              </form:eldp>
            XML;
        $xml = static fn (int $days): string => JmhzXmlSample::document(
            JmhzXmlSample::form('1000000001', '2000000000000000000001', eldp: $sections($days)),
            formCount: 1,
        );

        $exact = $this->finding($this->validate($xml(15)), 368);
        self::assertSame(JmhzControlOutcome::Passed, $exact->outcome);

        $report = $this->validate($xml(16));
        $finding = $this->finding($report, 368);
        self::assertSame(JmhzControlOutcome::Failed, $finding->outcome);
        self::assertSame(JmhzControlPassability::Blocking, $finding->passability);
        self::assertSame(20368, $finding->errorCode);
        self::assertStringContainsString('2026-07-01 až 2026-07-15 (15 dnů)', $finding->message);
        self::assertContains(368, $this->blockingIds($report));
        $evaluator = new JmhzScenario1ControlEvaluator(
            JmhzControlSourceCatalog::load()->parameters(),
            new JmhzDeadlinePolicy(CzechPayrollRulesets2026::provider()),
        );
        self::assertArrayNotHasKey(368, $evaluator->documentedDeviations());
        self::assertArrayNotHasKey(134, $evaluator->documentedDeviations());
    }

    /**
     * Kontrola 82 (katalog 1.4.2.11): při jakékoli specifické právní
     * skutečnosti (10408) musí mít výplatní termín (10410) každá součást.
     * Aplikace IN13 nevykazuje; kontrola je pojistka pro budoucí implementaci.
     */
    #[JmhzRejects([82])]
    public function testPayoutDateRequiredForAnySpecificLegalFact(): void
    {
        $xml = static function (?string $fact, bool $payoutDate): string {
            $document = JmhzXmlSample::minimal();
            if ($fact !== null) {
                $document = str_replace(
                    '</so:souhrn>',
                    "<so:specifickaSkutecnost><so:typ>{$fact}</so:typ><so:datum>2026-07-20</so:datum></so:specifickaSkutecnost></so:souhrn>",
                    $document,
                );
            }
            if ($payoutDate) {
                $document = str_replace(
                    '</form:dan>',
                    '</form:dan><form:specifickaSkutecnost><form:vyplatniTermin>2026-07-15</form:vyplatniTermin></form:specifickaSkutecnost>',
                    $document,
                );
            }

            return $document;
        };

        self::assertSame(JmhzControlOutcome::NotApplicable, $this->finding($this->validate($xml(null, false)), 82)->outcome);
        self::assertSame(JmhzControlOutcome::Passed, $this->finding($this->validate($xml('1', true)), 82)->outcome);
        $missing = $this->finding($this->validate($xml('1', false)), 82);
        self::assertSame(JmhzControlOutcome::Failed, $missing->outcome);
        self::assertSame('Výplatní termín musí být uveden.', $missing->message);
    }

    /**
     * Kontrola 369 (katalog 1.4.2.11): sekce s kódem ELDP musí mít platnost
     * od i do. Chybějící konec platnosti podání zablokuje.
     */
    #[JmhzRejects([369])]
    public function testEldpCodeRequiresBothValidityDates(): void
    {
        $section = <<<'XML'
                              <form:eldp>
                                <form:kod>1++</form:kod>
                                <form:platnostOd>2026-07-01</form:platnostOd>
                                <form:pocetDnu>31</form:pocetDnu>
                                <form:vymerovaciZaklad>1000</form:vymerovaciZaklad>
                              </form:eldp>
            XML;
        $report = $this->validate(JmhzXmlSample::document(
            JmhzXmlSample::form('1000000001', '2000000000000000000001', eldp: $section),
            formCount: 1,
        ));
        $finding = $this->finding($report, 369);

        self::assertSame(JmhzControlOutcome::Failed, $finding->outcome);
        self::assertSame(20369, $finding->errorCode);
        self::assertStringContainsString('10242', $finding->message);
        self::assertContains(369, $this->blockingIds($report));
    }

    /**
     * Kontrola 333 má od katalogu 1.4.2.11 atributy 10495 a 10016 a pravidlo
     * kontroly 332: chybějící příznak primárního vztahu u řádného formuláře
     * je chyba (cJMHZ 40333), u stornujícího formuláře ne.
     */
    #[JmhzRejects([332, 333])]
    public function testControl333RequiresThePrimaryEmploymentFlag(): void
    {
        $withoutFlag = str_replace(
            '<primarniPpv>true</primarniPpv>',
            '',
            JmhzXmlSample::minimal(),
        );
        $report = $this->validate($withoutFlag);
        $finding = $this->finding($report, 333);

        self::assertSame(JmhzControlOutcome::Failed, $finding->outcome);
        self::assertSame(40333, $finding->errorCode);
        self::assertContains(333, $this->blockingIds($report));
        self::assertContains(332, $this->failedIds($report));

        $cancelled = str_replace(
            '<typFormulare>R</typFormulare>',
            '<typFormulare>S</typFormulare>',
            $withoutFlag,
        );
        self::assertNotContains(333, $this->failedIds($this->validate($cancelled)));
    }

    /**
     * Kontrola 371 (katalog 1.4.2.11) je informativní výzva cJMHZ nad
     * registrem zaměstnanců. Lokálně ji vyhodnotit nejde a podání nesmí
     * blokovat ani hlásit jako varování.
     */
    public function testForeignWorkerRegistryNoticeIsLeftToTheCssz(): void
    {
        $report = $this->validate(JmhzXmlSample::minimal());
        $finding = $this->finding($report, 371);

        self::assertSame(JmhzControlOutcome::NotEvaluable, $finding->outcome);
        self::assertSame(JmhzControlPassability::Passable, $finding->passability);
        self::assertSame(40371, $finding->errorCode);
        self::assertNotContains($finding, $report->coverageGaps());
        self::assertNotContains($finding, $report->warnings());
        self::assertStringContainsString('REGZEC A3', $finding->message);
    }

    public function testDuplicateSubmissionGuidControlIsLeftToTheCsszRegistry(): void
    {
        $report = $this->validate(
            JmhzXmlSample::minimal(),
            new JmhzControlContext('2026-08-14', schemaValidated: true),
        );
        $finding = $this->finding($report, 22);

        self::assertSame(JmhzControlOutcome::NotEvaluable, $finding->outcome);
        self::assertSame(JmhzControlPassability::Blocking, $finding->passability);
        self::assertSame(20022, $finding->errorCode);
        self::assertNotContains($finding, $report->coverageGaps());
        self::assertTrue($report->submittable());
    }

    /**
     * Kontrola 290 (katalog 1.4.2.10) dopadá na jakékoli hlášení po splatnosti
     * pojistného. V lhůtě projde, po ní se sleva hlásí jako varování, které
     * podání neblokuje, ale před zmrazením se musí potvrdit.
     */
    #[JmhzRejects([290])]
    public function testLateSubmissionWithEmployerDiscountWarnsAboutControl290(): void
    {
        $inTime = $this->validate(
            JmhzXmlSample::withEmployerDiscount(),
            new JmhzControlContext('2026-08-14'),
        );
        self::assertSame(JmhzControlOutcome::Passed, $this->finding($inTime, 290)->outcome);

        $late = $this->validate(
            JmhzXmlSample::withEmployerDiscount(),
            new JmhzControlContext('2026-09-25'),
        );
        $finding = $this->finding($late, 290);
        self::assertSame(JmhzControlOutcome::Failed, $finding->outcome);
        self::assertTrue($finding->warnsOnly());
        self::assertContains($finding, $late->warnings());
        self::assertStringContainsString('po lhůtě', $finding->message);
        self::assertNotContains(290, $this->blockingIds($late));
    }

    /**
     * Varování 290 se nesmí zmrazit mlčky: zmrazení bez výslovného potvrzení
     * skončí kódem, podle kterého obrazovka nabídne potvrzení, s potvrzením
     * projde. Hlášení v lhůtě ani bez slevy se na nic neptá.
     */
    #[JmhzRejects([290])]
    public function testFreezingLateDiscountRequiresExplicitConfirmation(): void
    {
        $late = $this->validate(
            JmhzXmlSample::withEmployerDiscount(),
            new JmhzControlContext('2026-09-25', schemaValidated: true),
        );
        try {
            JmhzSubmissionBridgeService::assertLateDiscountConfirmed($late, false);
            self::fail('Sleva po lhůtě se nesmí zmrazit bez potvrzení.');
        } catch (JmhzXmlException $exception) {
            self::assertSame(
                JmhzSubmissionBridgeService::LATE_DISCOUNT_CONFIRMATION_CODE,
                $exception->validationCode,
            );
            self::assertStringContainsString('po lhůtě', $exception->getMessage());
        }
        JmhzSubmissionBridgeService::assertLateDiscountConfirmed($late, true);

        $inTime = $this->validate(
            JmhzXmlSample::withEmployerDiscount(),
            new JmhzControlContext('2026-08-14', schemaValidated: true),
        );
        JmhzSubmissionBridgeService::assertLateDiscountConfirmed($inTime, false);
        self::assertTrue($inTime->submittable());
    }

    public function testLateSubmissionWithoutEmployerDiscountDoesNotWarn(): void
    {
        $report = $this->validate(
            JmhzXmlSample::minimal(),
            new JmhzControlContext('2026-09-25'),
        );

        self::assertNotSame(JmhzControlOutcome::Failed, $this->finding($report, 290)->outcome);
        self::assertNotContains(290, $this->failedIds($report));
    }

    /**
     * Sleva pracujícího důchodce (§ 7d a § 7e ZPSZ) se vykazuje příznakem
     * 10490 a výší 10491 u součásti a úhrny 10485 až 10487 v pojistné části.
     * Když sedí, projdou všechny kontroly, které se na ni vážou.
     */
    public function testWorkingPensionerDiscountPassesEveryControl(): void
    {
        $report = $this->validate(JmhzXmlSample::withEmployeeDiscount());

        self::assertSame([], $this->failedIds($report));
        foreach ([4, 12, 170, 208, 209, 213, 275, 297] as $controlId) {
            self::assertSame(
                JmhzControlOutcome::Passed,
                $this->finding($report, $controlId)->outcome,
                "Kontrola {$controlId} neproběhla nad slevou pracujícího důchodce.",
            );
        }
    }

    /**
     * Kontrola 209 — úhrn slev 10487 je součet slev 10491 za součásti. Sleva
     * o korunu jinde projde tolerancí kontroly 170, ale ne touhle.
     */
    #[JmhzRejects([209])]
    public function testEmployeeDiscountTotalMustMatchTheSumOfForms(): void
    {
        $report = $this->validate(JmhzXmlSample::document(
            JmhzXmlSample::form(
                '1000000001',
                '2000000000000000000001',
                employeeDiscount: JmhzXmlSample::employeeDiscountBlock(66),
            ),
            pvpoj: JmhzXmlSample::employeeDiscountPvpoj(),
        ));

        self::assertContains(209, $this->failedIds($report));
        self::assertNotContains(170, $this->failedIds($report));
    }

    /**
     * Kontrola 213 — úhrn vyměřovacích základů zaměstnanců se slevou 10486
     * je součet 10477 součástí s 10490 = ANO.
     */
    #[JmhzRejects([213])]
    public function testEmployeeDiscountBaseMustMatchTheSumOfClaimingForms(): void
    {
        $report = $this->validate(JmhzXmlSample::document(
            JmhzXmlSample::form(
                '1000000001',
                '2000000000000000000001',
                employeeDiscount: JmhzXmlSample::employeeDiscountBlock(),
            ),
            pvpoj: JmhzXmlSample::employeeDiscountPvpoj(base: 900),
        ));

        self::assertContains(213, $this->failedIds($report));
    }

    /**
     * Kontrola 297 — počet zaměstnanců se slevou 10485 nesmí převýšit počet
     * součástí, které slevu uplatňují.
     */
    #[JmhzRejects([297])]
    public function testEmployeeDiscountHeadcountCannotExceedClaimingForms(): void
    {
        $report = $this->validate(JmhzXmlSample::document(
            JmhzXmlSample::form(
                '1000000001',
                '2000000000000000000001',
                employeeDiscount: JmhzXmlSample::employeeDiscountBlock(),
            ),
            pvpoj: JmhzXmlSample::employeeDiscountPvpoj(headcount: 2),
        ));

        self::assertContains(297, $this->failedIds($report));
    }

    /**
     * Příznak slevy v ovocnářství (10546) vykazujeme u každé součásti, i když
     * jako NE. Kontroly 269 a 298, které se jím spouštějí, proto nesmí končit
     * jako mezera v pokrytí, ale jako nevyhodnocené pro nepřítomnou slevu.
     */
    public function testOrchardDiscountControlsAreEvaluatedWhenTheFlagIsNo(): void
    {
        $report = $this->validate(JmhzXmlSample::withEmployeeDiscount());

        foreach ([269, 298] as $controlId) {
            self::assertSame(
                JmhzControlOutcome::NotApplicable,
                $this->finding($report, $controlId)->outcome,
                "Kontrola {$controlId} se nevyhodnotila.",
            );
        }
    }

    /**
     * Kontroly 269 a 298 — úhrn vyměřovacích základů 10544 je součet 10477
     * součástí s 10546 = ANO a počet zaměstnanců 10543 nesmí převýšit počet
     * těch součástí.
     */
    #[JmhzRejects([269, 298])]
    public function testOrchardDiscountTotalsMustMatchClaimingForms(): void
    {
        $pvpoj = static fn (int $headcount, int $base): string => str_replace(
            '<pvpoj:pojistneUhrada>',
            "<pvpoj:slevyZamestnancuOvoZel>\n"
                . "<pvpoj:pocetZamestnancu>{$headcount}</pvpoj:pocetZamestnancu>\n"
                . "<pvpoj:uhrnVymerovacichZakladu>{$base}</pvpoj:uhrnVymerovacichZakladu>\n"
                . "<pvpoj:pojistneSleva>71</pvpoj:pojistneSleva>\n"
                . "</pvpoj:slevyZamestnancuOvoZel>\n<pvpoj:pojistneUhrada>",
            JmhzXmlSample::defaultPvpoj(),
        );
        $form = JmhzXmlSample::form(
            '1000000001',
            '2000000000000000000001',
            employeeDiscount: JmhzXmlSample::employeeDiscountBlock(
                amount: null,
                claimed: false,
                orchard: true,
            ),
        );

        $matching = $this->validate(JmhzXmlSample::document($form, pvpoj: $pvpoj(1, 1_000)));
        self::assertSame(JmhzControlOutcome::Passed, $this->finding($matching, 269)->outcome);
        self::assertSame(JmhzControlOutcome::Passed, $this->finding($matching, 298)->outcome);

        $wrong = $this->validate(JmhzXmlSample::document($form, pvpoj: $pvpoj(2, 900)));
        self::assertContains(269, $this->failedIds($wrong));
        self::assertContains(298, $this->failedIds($wrong));
    }

    /**
     * Kontroly 9 a 142 — úhrn dílčích základů zaměstnavatele podle § 5a
     * odst. 1 písm. b) a c) (10025, 10483) je součet týchž dílčích základů
     * zaměstnanců (10479, 10480).
     */
    #[JmhzRejects([9, 142])]
    public function testEmployerPartialBasesMustMatchTheSumOfForms(): void
    {
        $form = str_replace(
            '<form:pismenoA>1000</form:pismenoA>',
            "<form:pismenoA>500</form:pismenoA>\n"
                . "<form:pismenoB>300</form:pismenoB>\n"
                . '<form:pismenoC>200</form:pismenoC>',
            JmhzXmlSample::form('1000000001', '2000000000000000000001'),
        );
        $pvpoj = static fn (int $letterB, int $letterC): string => str_replace(
            '<pvpoj:pojistneZamestnavateleCelkem>',
            "<pvpoj:zakladZamestnavateleB>{$letterB}</pvpoj:zakladZamestnavateleB>\n"
                . "<pvpoj:zakladZamestnavateleC>{$letterC}</pvpoj:zakladZamestnavateleC>\n"
                . '<pvpoj:pojistneZamestnavateleCelkem>',
            JmhzXmlSample::defaultPvpoj(),
        );

        $matching = $this->validate(JmhzXmlSample::document($form, pvpoj: $pvpoj(300, 200)));
        self::assertSame(JmhzControlOutcome::Passed, $this->finding($matching, 9)->outcome);
        self::assertSame(JmhzControlOutcome::Passed, $this->finding($matching, 142)->outcome);

        $wrong = $this->validate(JmhzXmlSample::document($form, pvpoj: $pvpoj(250, 150)));
        self::assertContains(9, $this->failedIds($wrong));
        self::assertContains(142, $this->failedIds($wrong));
    }

    /** Kontrola 208 — výše slevy 10491 jen při 10490 = ANO. */
    #[JmhzRejects([208])]
    public function testEmployeeDiscountAmountWithoutFlagIsRefused(): void
    {
        $report = $this->validate(JmhzXmlSample::document(
            JmhzXmlSample::form(
                '1000000001',
                '2000000000000000000001',
                employeeDiscount: JmhzXmlSample::employeeDiscountBlock(claimed: false),
            ),
            pvpoj: JmhzXmlSample::employeeDiscountPvpoj(),
        ));

        self::assertContains(208, $this->failedIds($report));
    }

    /** Kontrola 275 — sleva pracujícího důchodce a sezónní sleva se vylučují. */
    #[JmhzRejects([275])]
    public function testWorkingPensionerAndSeasonalDiscountsAreExclusive(): void
    {
        $report = $this->validate(JmhzXmlSample::document(
            JmhzXmlSample::form(
                '1000000001',
                '2000000000000000000001',
                employeeDiscount: JmhzXmlSample::employeeDiscountBlock(orchard: true),
            ),
            pvpoj: JmhzXmlSample::employeeDiscountPvpoj(),
        ));

        self::assertContains(275, $this->failedIds($report));
    }

    /** @return list<int> */
    private function failedIds(JmhzControlEvaluationReport $report): array
    {
        return array_map(
            static fn (JmhzControlFinding $finding): int => $finding->controlId,
            array_values(array_filter(
                $report->findings,
                static fn (JmhzControlFinding $finding): bool
                    => $finding->outcome === JmhzControlOutcome::Failed,
            )),
        );
    }

    private function validate(
        string $xml,
        ?JmhzControlContext $context = null,
    ): JmhzControlEvaluationReport {
        return JmhzControlValidatorFactory::create()->validate(
            $xml,
            $context ?? new JmhzControlContext('2026-08-14'),
        );
    }

    private function amendmentXml(string $formType = 'O', bool $keepBody = true): string
    {
        $xml = str_replace(
            ['<typPodani>R</typPodani>', '<typFormulare>R</typFormulare>'],
            ['<typPodani>O</typPodani>', "<typFormulare>{$formType}</typFormulare>"],
            JmhzXmlSample::minimal(),
        );
        if ($keepBody) {
            return $xml;
        }

        return (string) preg_replace(
            '~(</hlavicka>)\s*<form:bezPriznaku>.*?</form:bezPriznaku>~s',
            '$1',
            $xml,
            1,
        );
    }

    /** @return list<int> */
    private function blockingIds(JmhzControlEvaluationReport $report): array
    {
        return array_map(
            static fn (JmhzControlFinding $finding): int => $finding->controlId,
            $report->blocking(),
        );
    }

    private function finding(JmhzControlEvaluationReport $report, int $controlId): JmhzControlFinding
    {
        foreach ($report->findings as $finding) {
            if ($finding->controlId === $controlId) {
                return $finding;
            }
        }

        self::fail("Kontrola {$controlId} v reportu chybí.");
    }

    /** @param list<string>|null $children */
    private function monthlyChildCreditXml(
        ?array $children = null,
        bool $otherCaregiver = false,
        string $caregiverXml = '',
        bool $schemaValid = true,
    ): string {
        $children ??= [$this->monthlyChild('Jana', 'Nováková', '2015-04-11', '1')];
        $flag = $otherCaregiver ? 'true' : 'false';
        $credit = '<form:prohlaseniPoplatnikaDane>'
            . '<form:danoveZvyhodneniDetiMesic>1267</form:danoveZvyhodneniDetiMesic>'
            . '<form:zvyhodneniDetiMesic><form:vyzivujeJinaOsoba>' . $flag
            . '</form:vyzivujeJinaOsoba>' . $caregiverXml
            . '<form:vyzivovaneDeti>' . implode('', $children)
            . '</form:vyzivovaneDeti></form:zvyhodneniDetiMesic>'
            . '<form:slevaDite>1267</form:slevaDite>'
            . '</form:prohlaseniPoplatnikaDane>';

        $xml = str_replace(
            '<form:prohlaseniPoplatnika>false</form:prohlaseniPoplatnika>',
            '<form:prohlaseniPoplatnika>true</form:prohlaseniPoplatnika>' . $credit,
            JmhzXmlSample::minimal(),
        );
        if ($schemaValid) {
            $this->assertSchemaValid($xml);
        }

        return $xml;
    }

    private function monthlyChild(
        string $givenName,
        string $familyName,
        string $birthDate,
        string $order,
    ): string {
        return '<form:vyzivovaneDite><form:dite>'
            . '<form:jmeno>' . $givenName . '</form:jmeno>'
            . '<form:prijmeni>' . $familyName . '</form:prijmeni>'
            . '<form:datumNarozeni>' . $birthDate . '</form:datumNarozeni>'
            . '</form:dite><form:prukazZtpp>false</form:prukazZtpp>'
            . '<form:poradi>' . $order . '</form:poradi></form:vyzivovaneDite>';
    }

    /**
     * Únorové hlášení s provedeným ročním zúčtováním za předchozí rok
     * a uplatněným zvýhodněním na děti.
     *
     * @param list<string>|null $children
     */
    private function annualChildCreditXml(
        ?array $children = null,
        bool $otherCaregiver = false,
        string $caregiverXml = '',
    ): string {
        $children ??= [$this->annualChild('Jana', 'Nováková', '2015-04-11', '111111111111')];
        $flag = $otherCaregiver ? 'true' : 'false';
        $annual = '<form:rocniUhrny>'
            . '<form:rocniZuctovaniProvedeno>true</form:rocniZuctovaniProvedeno>'
            . '<form:vysledekRocnihoZuctovani>'
            . '<form:preplatekRok>0</form:preplatekRok>'
            . '<form:danPreplatekRok>0</form:danPreplatekRok>'
            . '<form:danBonusPreplatekRok>0</form:danBonusPreplatekRok>'
            . '<form:uplatnenaSlevaNaPartnera>false</form:uplatnenaSlevaNaPartnera>'
            . '<form:uplatnenoZvyhodneniNaDeti>true</form:uplatnenoZvyhodneniNaDeti>'
            . '<form:zvyhodneniNaDeti><form:vyzivujeJinaOsoba>' . $flag
            . '</form:vyzivujeJinaOsoba>' . $caregiverXml
            . '<form:vyzivovaneDeti>' . implode('', $children) . '</form:vyzivovaneDeti>'
            . '</form:zvyhodneniNaDeti>'
            . '</form:vysledekRocnihoZuctovani>'
            . '</form:rocniUhrny>';

        $xml = str_replace(
            '<form:prohlaseniPoplatnika>false</form:prohlaseniPoplatnika>',
            '<form:prohlaseniPoplatnika>false</form:prohlaseniPoplatnika>' . $annual,
            JmhzXmlSample::document(
                JmhzXmlSample::form('1000000001', '2000000000000000000001'),
                month: '2',
            ),
        );
        $this->assertSchemaValid($xml);

        return $xml;
    }

    private function annualChild(
        string $givenName,
        string $familyName,
        string $birthDate,
        string $orderMask,
    ): string {
        return '<form:vyzivovaneDite><form:dite>'
            . '<form:jmeno>' . $givenName . '</form:jmeno>'
            . '<form:prijmeni>' . $familyName . '</form:prijmeni>'
            . '<form:datumNarozeni>' . $birthDate . '</form:datumNarozeni>'
            . '</form:dite>'
            . '<form:poradi>' . $orderMask . '</form:poradi></form:vyzivovaneDite>';
    }

    private function assertSchemaValid(string $xml): void
    {
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $valid = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS)
            && $dom->schemaValidate((new JmhzSchemaCatalog())->entryPoint()['path']);
        $messages = array_map(
            static fn (\LibXMLError $error): string => trim($error->message),
            libxml_get_errors(),
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        self::assertTrue($valid, implode('; ', $messages));
    }
}
