<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\Submission;

use MyInvoice\Service\Payroll\Ruleset\CzechPayrollRulesets2026;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzAttributeProjection;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzCancellationRequest;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzCancellationXmlSerializer;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzControlContext;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzControlOutcome;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzControlSourceCatalog;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzControlVerdict;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzDeadlinePolicy;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzScenario1ControlEvaluator;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzScenario1XmlValidator;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSpecVersion;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSubmissionEnvelope;
use MyInvoice\Tests\Support\JmhzControlValidatorFactory;
use MyInvoice\Tests\Support\JmhzRejects;
use PHPUnit\Framework\TestCase;

/**
 * Porušení vykonávacích kontrol katalogu MH 1.4.2.10, které dosud zkoušel jen
 * kladný průchod základního vzorku. Každá kontrola má dvojici: podání, které
 * pravidlo porušuje a musí skončit „Failed", a nejbližší správné podání, které
 * projde. Bez té dvojice by zelená kontrola nic nedokazovala — prošla by
 * i tehdy, kdyby vyhodnocení podmínku vůbec nečetlo.
 *
 * Hodnoty jsou smyšlené; vychází se z `JmhzXmlSample::minimal()` (červenec
 * 2026, základ 1 000 Kč, fond 184 hodin).
 */
final class JmhzScenario1ControlViolationTest extends TestCase
{
    private const EVALUATED_ON = '2026-08-14';

    /** Kontroly 20, 23, 57, 144 a 145: hodiny proti sobě a proti fondu. */
    #[JmhzRejects([20, 23, 57, 144, 145])]
    public function testHoursMustNotExceedTheirCoveringTotals(): void
    {
        $this->assertFails(20, self::withHours('<form:rozpad><form:prescas>184.500</form:prescas></form:rozpad>'));
        $this->assertPasses(20, self::withHours('<form:rozpad><form:prescas>184.000</form:prescas></form:rozpad>'));

        $risky = static fn (string $hours): string => self::withHours(
            "<form:rozpad><form:riziko><form:hodinyOdpracovanePocet>{$hours}</form:hodinyOdpracovanePocet>"
                . '<form:kategorizaceRizika>1</form:kategorizaceRizika></form:riziko></form:rozpad>',
        );
        $this->assertFails(57, $risky('185'));
        $this->assertPasses(57, $risky('184'));
        // Desetinné 10268 se pro kontrolu 57 zaokrouhluje nahoru.
        $this->assertPasses(57, str_replace(
            '<form:pocet>184.000</form:pocet>',
            '<form:pocet>184.250</form:pocet>',
            $risky('185'),
        ));

        $unworked = static fn (string $paid, string $vacation): string => self::withProgress(
            '<form:neodpracovaneHodiny>'
                . '<form:hodinyNeodpracCelkem>16.000</form:hodinyNeodpracCelkem>'
                . "<form:hodinyNeodpracNahrada>{$paid}</form:hodinyNeodpracNahrada>"
                . "<form:hodinyNeodpracDovol>{$vacation}</form:hodinyNeodpracDovol>"
                . '</form:neodpracovaneHodiny>',
        );
        $this->assertFails(23, $unworked('8.000', '16.000'));
        $this->assertPasses(23, $unworked('16.000', '16.000'));

        foreach ([144 => 'prekazkaZamestnanec', 145 => 'prekazkaZamestnavatel'] as $controlId => $element) {
            $obstacle = static fn (string $hours): string => self::withProgress(
                "<form:prekazkyVPraci><form:{$element}>{$hours}</form:{$element}></form:prekazkyVPraci>",
            );
            $this->assertFails($controlId, $obstacle('184.500'));
            $this->assertPasses($controlId, $obstacle('184.000'));
        }
    }

    /** Kontroly 94, 95 a 96: fondy pracovní doby nejsou záporné. */
    #[JmhzRejects([94, 95, 96])]
    public function testWorkingTimeFundsMustNotBeNegative(): void
    {
        foreach ([
            94 => ['<form:stanovenyFond>184.000</form:stanovenyFond>', '<form:stanovenyFond>-1.000</form:stanovenyFond>'],
            95 => ['<form:sjednanyFond>184.000</form:sjednanyFond>', '<form:sjednanyFond>-1.000</form:sjednanyFond>'],
            96 => ['<form:stanovenaTydenniDoba>40.00</form:stanovenaTydenniDoba>', '<form:stanovenaTydenniDoba>-0.50</form:stanovenaTydenniDoba>'],
        ] as $controlId => [$valid, $negative]) {
            $this->assertPasses($controlId, JmhzXmlSample::minimal());
            $this->assertFails($controlId, str_replace($valid, $negative, JmhzXmlSample::minimal()));
            $this->assertPasses($controlId, str_replace($valid, str_replace('40.00', '0.00', str_replace('184.000', '0.000', $valid)), JmhzXmlSample::minimal()));
        }
    }

    /**
     * Kontroly 282, 283, 286, 328 a 329: je-li úhrn nulový, rozpad se
     * nevykazuje. Prázdný rozpad u nulového úhrnu projde.
     */
    #[JmhzRejects([282, 283, 286, 328, 329])]
    public function testBreakdownMustBeEmptyWhenItsTotalIsZero(): void
    {
        $noWork = str_replace('<form:pocet>184.000</form:pocet>', '<form:pocet>0.000</form:pocet>', JmhzXmlSample::minimal());
        $this->assertPasses(282, $noWork);
        $this->assertFails(282, str_replace(
            '<form:pocet>0.000</form:pocet>',
            '<form:pocet>0.000</form:pocet><form:rozpad><form:prescas>0.000</form:prescas></form:rozpad>',
            $noWork,
        ));

        $noIncome = str_replace(
            '<form:zuctovanoCelkem>1000</form:zuctovanoCelkem>',
            '<form:zuctovanoCelkem>0</form:zuctovanoCelkem>',
            JmhzXmlSample::minimal(),
        );
        $this->assertPasses(283, $noIncome);
        $this->assertFails(283, str_replace(
            '<form:zuctovanoCelkem>0</form:zuctovanoCelkem>',
            '<form:zuctovanoCelkem>0</form:zuctovanoCelkem><form:osvobozenoCelkem>0</form:osvobozenoCelkem>',
            $noIncome,
        ));

        $this->assertPasses(286, self::withProgress(
            '<form:neodpracovaneHodiny><form:hodinyNeodpracCelkem>0.000</form:hodinyNeodpracCelkem></form:neodpracovaneHodiny>',
        ));
        $this->assertFails(286, self::withProgress(
            '<form:neodpracovaneHodiny><form:hodinyNeodpracCelkem>0.000</form:hodinyNeodpracCelkem>'
                . '<form:hodinyNeodpracNahrada>8.000</form:hodinyNeodpracNahrada></form:neodpracovaneHodiny>',
        ));

        $this->assertPasses(328, self::withEldpDetail('<form:odecitaneDny><form:odecitaneDobyCelkem>0</form:odecitaneDobyCelkem></form:odecitaneDny>'));
        $this->assertFails(328, self::withEldpDetail(
            '<form:odecitaneDny><form:odecitaneDobyCelkem>0</form:odecitaneDobyCelkem>'
                . '<form:pracovniNeschopnost>2</form:pracovniNeschopnost></form:odecitaneDny>',
        ));

        $this->assertPasses(329, self::withEldpDetail('<form:vylouceneDny><form:vylouceneDobyCelkem>0</form:vylouceneDobyCelkem></form:vylouceneDny>'));
        $this->assertFails(329, self::withEldpDetail(
            '<form:vylouceneDny><form:vylouceneDobyCelkem>0</form:vylouceneDobyCelkem>'
                . '<form:docasNeschopnost>3</form:docasNeschopnost></form:vylouceneDny>',
        ));
    }

    /** Kontroly 121 a 98: úhrn vyloučených dob a denní atributy ELDP. */
    #[JmhzRejects([98, 121])]
    public function testExcludedPeriodTotalsMatchTheirPartsAndFitTheMonth(): void
    {
        $excluded = static fn (string $parts, int $total = 5): string => self::withEldpDetail(
            "<form:vylouceneDny><form:vylouceneDobyCelkem>{$total}</form:vylouceneDobyCelkem>{$parts}</form:vylouceneDny>",
        );
        $this->assertFails(121, $excluded('<form:docasNeschopnost>3</form:docasNeschopnost>'));
        $this->assertPasses(121, $excluded(
            '<form:docasNeschopnost>3</form:docasNeschopnost><form:penezitaPomocMaterstvi>2</form:penezitaPomocMaterstvi>',
        ));

        $this->assertFails(98, $excluded('<form:docasNeschopnost>32</form:docasNeschopnost>', 32));
        $this->assertPasses(98, $excluded('<form:docasNeschopnost>31</form:docasNeschopnost>', 31));
    }

    /** Kontroly 72, 304, 50, 109 a 74: příjmy, základy a daňový bonus. */
    #[JmhzRejects([50, 72, 74, 109, 304])]
    public function testIncomeTaxBaseAndBonusRespectTheirBounds(): void
    {
        $minimal = JmhzXmlSample::minimal();

        $this->assertPasses(72, $minimal);
        $this->assertFails(72, str_replace('<form:zuctovanoCelkem>1000</form:zuctovanoCelkem>', '<form:zuctovanoCelkem>-1</form:zuctovanoCelkem>', $minimal));

        $taxBase = static fn (string $value): string => (string) preg_replace(
            '~(<form:dan>\s*<form:zakladDane>)1000(</form:zakladDane>)~',
            '${1}' . $value . '${2}',
            JmhzXmlSample::minimal(),
        );
        $this->assertPasses(304, $minimal);
        $this->assertPasses(304, $taxBase('0'));
        $this->assertFails(304, $taxBase('-1'));

        $this->assertPasses(50, $minimal);
        $this->assertFails(50, str_replace('<form:vymerovaciZaklad>1000</form:vymerovaciZaklad>', '<form:vymerovaciZaklad>-1</form:vymerovaciZaklad>', $minimal));

        $nonResident = static fn (int $amount): string => str_replace(
            '<form:zuctovanoCelkem>1000</form:zuctovanoCelkem>',
            "<form:zuctovanoCelkem>1000</form:zuctovanoCelkem><form:odmenyNerezident>{$amount}</form:odmenyNerezident>",
            JmhzXmlSample::minimal(),
        );
        $this->assertFails(109, $nonResident(1001));
        $this->assertPasses(109, $nonResident(1000));

        $bonus = static fn (int $amount): string => str_replace(
            '<form:danZalohaPoSleve>150</form:danZalohaPoSleve>',
            "<form:danZalohaPoSleve>150</form:danZalohaPoSleve><form:danBonus>{$amount}</form:danBonus>",
            JmhzXmlSample::minimal(),
        );
        $this->assertFails(74, $bonus(49));
        $this->assertFails(74, $bonus(-1));
        $this->assertPasses(74, $bonus(50));
        $this->assertPasses(74, $bonus(0));
    }

    /** Kontroly 1, 3 a 137: sleva zaměstnavatele podle § 7a ZPSZ. */
    #[JmhzRejects([1, 3, 137])]
    public function testEmployerDiscountHeadcountAmountAndReason(): void
    {
        $form = JmhzXmlSample::form(
            '1000000001',
            '2000000000000000000001',
            discount: JmhzXmlSample::discountBlock(),
        );
        $this->assertPasses(1, JmhzXmlSample::withEmployerDiscount());
        $this->assertFails(1, JmhzXmlSample::document($form, pvpoj: JmhzXmlSample::discountPvpoj(headcount: 2)));

        $this->assertPasses(3, JmhzXmlSample::withEmployerDiscount());
        $this->assertFails(3, JmhzXmlSample::document($form, pvpoj: JmhzXmlSample::discountPvpoj(discount: 49)));
        // 5 % z 1 001 Kč je 50,05 Kč, zaokrouhleno nahoru 51 Kč.
        $this->assertFails(3, JmhzXmlSample::document($form, pvpoj: JmhzXmlSample::discountPvpoj(base: 1_001, discount: 50)));
        $this->assertPasses(3, JmhzXmlSample::document($form, pvpoj: JmhzXmlSample::discountPvpoj(base: 1_001, discount: 51)));

        $this->assertPasses(137, JmhzXmlSample::withEmployerDiscount());
        $this->assertFails(137, str_replace(
            '<form:duvodUplatneni>A</form:duvodUplatneni>',
            '',
            JmhzXmlSample::withEmployerDiscount(),
        ));
    }

    /** Kontroly 168 a 170: tolerance pojistného a slev proti úhrnu základů. */
    #[JmhzRejects([168, 170])]
    public function testEmployeeInsuranceAndDiscountTotalsStayWithinTolerance(): void
    {
        $this->assertPasses(168, JmhzXmlSample::minimal());
        $this->assertFails(168, str_replace(
            '<pvpoj:pojistneZamestnance>71</pvpoj:pojistneZamestnance>',
            '<pvpoj:pojistneZamestnance>172</pvpoj:pojistneZamestnance>',
            JmhzXmlSample::minimal(),
        ));
        // Absolutní tolerance 100 Kč: 171 Kč proti 71 Kč ještě projde.
        $this->assertPasses(168, str_replace(
            '<pvpoj:pojistneZamestnance>71</pvpoj:pojistneZamestnance>',
            '<pvpoj:pojistneZamestnance>171</pvpoj:pojistneZamestnance>',
            JmhzXmlSample::minimal(),
        ));

        $form = JmhzXmlSample::form(
            '1000000001',
            '2000000000000000000001',
            employeeDiscount: JmhzXmlSample::employeeDiscountBlock(),
        );
        $this->assertPasses(170, JmhzXmlSample::withEmployeeDiscount());
        $this->assertFails(170, JmhzXmlSample::document($form, pvpoj: JmhzXmlSample::employeeDiscountPvpoj(discount: 166)));
        $this->assertFails(170, JmhzXmlSample::document($form, pvpoj: JmhzXmlSample::employeeDiscountPvpoj(base: 0, discount: 65)));
    }

    /** Kontroly 271, 272, 273 a 296: sleva zaměstnance v ovocnářství. */
    #[JmhzRejects([271, 272, 273, 280, 296])]
    public function testOrchardEmployeeDiscountConditions(): void
    {
        $orchard = static fn (string $flag, ?int $amount, string $activity = 'T', int $base = 1000): string => self::orchardForm(
            $flag,
            $amount,
            $activity,
            $base,
        );

        $this->assertPasses(273, $orchard('true', 71));
        $this->assertFails(273, $orchard('true', 70));
        $this->assertFails(273, $orchard('true', null));

        $this->assertPasses(272, $orchard('true', 71));
        $this->assertFails(272, $orchard('false', 71));
        // Částka bez elementu příznaku: dřív kontrola součást tiše přeskočila.
        $this->assertFails(272, str_replace(
            '<form:slevaZamestnanceOvoZelEvidovana>true</form:slevaZamestnanceOvoZelEvidovana>',
            '',
            $orchard('true', 71),
        ));

        $this->assertPasses(296, $orchard('true', 71, 'T'));
        $this->assertPasses(296, $orchard('true', 71, 'ZC'));
        $this->assertFails(296, $orchard('true', 71, '1'));
        $this->assertPasses(296, $orchard('false', null, '1'));

        // Mez je parametr katalogu (source_row_16), ne literál v testu: hledá
        // se první základ, při kterém sleva přestane projít.
        $this->assertPasses(271, $orchard('true', 71, 'T', 1000));
        $this->assertFails(271, $orchard('true', 71, 'T', 10_000_000));
        $this->assertPasses(271, $orchard('false', null, 'T', 10_000_000));

        // Kontrola 280: úhrn slev v ovocnářství (10545) = součet 10547.
        $withTotal = static fn (string $xml, int $total): string => str_replace(
            '<pvpoj:pojistneUhrada>',
            '<pvpoj:slevyZamestnancuOvoZel><pvpoj:pocetZamestnancu>1</pvpoj:pocetZamestnancu>'
                . '<pvpoj:uhrnVymerovacichZakladu>1000</pvpoj:uhrnVymerovacichZakladu>'
                . "<pvpoj:pojistneSleva>{$total}</pvpoj:pojistneSleva></pvpoj:slevyZamestnancuOvoZel>"
                . '<pvpoj:pojistneUhrada>',
            $xml,
        );
        $this->assertPasses(280, $withTotal($orchard('true', 71), 71));
        $this->assertFails(280, $withTotal($orchard('true', 71), 70));
        $this->assertFails(280, $orchard('true', 71));
    }

    /** Kontroly 129, 93, 240 a 88: metadatová hlavička podání. */
    #[JmhzRejects([88, 93, 129, 240])]
    public function testSubmissionHeaderMetadata(): void
    {
        $minimal = JmhzXmlSample::minimal();

        $this->assertPasses(129, $minimal);
        $this->assertFails(129, str_replace('<mesic>7</mesic>', '<mesic>13</mesic>', $minimal));
        $this->assertFails(129, str_replace('<mesic>7</mesic>', '<mesic>0</mesic>', $minimal));

        $this->assertPasses(93, $minimal);
        $this->assertFails(93, str_replace(
            '<formularePocetCelkem>3</formularePocetCelkem>',
            '<formularePocetCelkem>2</formularePocetCelkem>',
            $minimal,
        ));

        $this->assertPasses(240, $minimal);
        $this->assertFails(240, str_replace('<balikPoradi>1</balikPoradi>', '', $minimal));
        $this->assertFails(240, str_replace('<formularePocetCelkem>3</formularePocetCelkem>', '', $minimal));

        $this->assertPasses(88, $minimal);
        $this->assertPasses(88, str_replace('2026-08-05T09:30:00Z', self::EVALUATED_ON . 'T23:59:00Z', $minimal));
        $this->assertFails(88, str_replace('2026-08-05T09:30:00Z', '2026-08-15T00:00:00Z', $minimal));
    }

    /** Kontroly 190 a 308: storno celého podání jen v lhůtě a bez částí podání. */
    #[JmhzRejects([190, 308])]
    public function testWholeSubmissionCancellationWindowAndParts(): void
    {
        $cancellation = static fn (int $month): string => (new JmhzCancellationXmlSerializer())->serialize(
            \Closure::bind(
                static fn (): JmhzCancellationRequest
                    => new JmhzCancellationRequest('0195E2C4-1A2B-7C3D-8E4F-5A6B7C8D9E0F', '1234567890', 2026, $month),
                null,
                JmhzCancellationRequest::class,
            )(),
            JmhzSubmissionEnvelope::create('0195E2C4-1A2B-7C3D-8E4F-5A6B7C8D9E0F', [], '2026-08-05T09:30:00Z', 'MyÚčto.cz', '6.0.0'),
        );

        $this->assertPasses(190, $cancellation(7));
        // Lhůta storna za 05/2026 skončila v červnu; za 03/2026 ČSSZ storno nepřipouští.
        $this->assertFails(190, $cancellation(5));
        $this->assertFails(190, $cancellation(3));

        $this->assertPasses(308, $cancellation(7));
        $this->assertFails(308, str_replace('<typPodani>R</typPodani>', '<typPodani>S</typPodani>', JmhzXmlSample::minimal()));
    }

    /** Kontroly 43, 44, 56, 58 a 99: data a dny proti hlášenému měsíci. */
    #[JmhzRejects([43, 44, 56, 58, 99])]
    public function testDatesAndDayCountsAgainstPeriodAndFilling(): void
    {
        $minimal = JmhzXmlSample::minimal();
        foreach ([43, 44] as $controlId) {
            $this->assertPasses($controlId, $minimal);
            $this->assertFails($controlId, str_replace(
                '<form:pojisteniOd>2026-07-01</form:pojisteniOd>',
                '<form:pojisteniOd>2026-08-01</form:pojisteniOd>',
                $minimal,
            ));
            $this->assertFails($controlId, str_replace(
                '<form:pojisteniDo>2026-07-31</form:pojisteniDo>',
                '<form:pojisteniDo>2026-08-06</form:pojisteniDo>',
                $minimal,
            ));
        }

        $exposure = static fn (string $date): string => self::withHours(
            "<form:rozpad><form:hornictvi><form:expoziceNpeDosazeniDatum>{$date}</form:expoziceNpeDosazeniDatum></form:hornictvi></form:rozpad>",
        );
        $this->assertPasses(56, $exposure('2026-08-05'));
        $this->assertFails(56, $exposure('2026-08-06'));

        $this->assertPasses(58, $minimal);
        $this->assertFails(58, str_replace('<form:pocetDnu>31</form:pocetDnu>', '<form:pocetDnu>32</form:pocetDnu>', $minimal));
        $february = JmhzXmlSample::document(
            str_replace(
                ['2026-07-01', '2026-07-31', '<form:pocetDnu>31</form:pocetDnu>'],
                ['2026-02-01', '2026-02-28', '<form:pocetDnu>29</form:pocetDnu>'],
                JmhzXmlSample::form('1000000001', '2000000000000000000001'),
            ),
            month: '2',
        );
        $this->assertFails(58, $february);

        $this->assertPasses(99, $minimal);
        $this->assertFails(99, str_replace(
            '<form:platnostOd>2026-07-01</form:platnostOd>',
            '<form:platnostOd>2026-06-30</form:platnostOd>',
            $minimal,
        ));
    }

    /** Kontroly 191, 192, 193 a 194: údaje vázané na určitý měsíc roku. */
    #[JmhzRejects([191, 192, 193, 194])]
    public function testAnnualAttributesOnlyInTheirMonths(): void
    {
        $annual = static fn (string $month, string $content): string => JmhzXmlSample::document(
            str_replace(
                '<form:prohlaseniPoplatnika>false</form:prohlaseniPoplatnika>',
                "<form:rocniUhrny>{$content}</form:rocniUhrny>"
                    . '<form:prohlaseniPoplatnika>false</form:prohlaseniPoplatnika>',
                JmhzXmlSample::form('1000000001', '2000000000000000000001'),
            ),
            month: $month,
        );

        // Správná součást v lednu až březnu skončí jako „nedopadá", ne „prošlo":
        // vyhodnocení se tam ptá jen na přítomnost atributu. Podstatné je, že ji
        // kontrola nezamítne a že roční údaj v jiném měsíci zamítne.
        $done = '<form:rocniZuctovaniProvedeno>false</form:rocniZuctovaniProvedeno>';
        $this->assertNotFailed(191, $annual('3', $done));
        $this->assertFails(191, $annual('4', $done));
        $this->assertFails(191, $annual('12', '<form:rocniZuctovaniZadost>false</form:rocniZuctovaniZadost>' . $done));

        $request = '<form:rocniZuctovaniZadost>false</form:rocniZuctovaniZadost>';
        $this->assertNotFailed(192, $annual('2', $request));
        $this->assertNotFailed(192, $annual('7', ''));
        $this->assertFails(192, $annual('3', $request));

        $totals = '<form:prijemZdanitelnyCelkem>12000</form:prijemZdanitelnyCelkem>';
        $this->assertPasses(193, $annual('1', $totals));
        $this->assertFails(193, $annual('2', $totals));

        $employerAnnual = static fn (string $month): string => str_replace(
            '<so:souhrn>',
            '<so:souhrn><so:zamestnavatelUdajeRok><so:formaVlastnictvi>1</so:formaVlastnictvi></so:zamestnavatelUdajeRok>',
            JmhzXmlSample::document(JmhzXmlSample::form('1000000001', '2000000000000000000001'), month: $month),
        );
        $this->assertPasses(194, $employerAnnual('12'));
        $this->assertFails(194, $employerAnnual('11'));

        // Kontrola 192: 10319 musí být v lednovém a únorovém podání u součásti se
        // souhrnnými daty (primární PPV). Vedlejší PPV ho nést nesmí (kontrola 248),
        // takže bez něj projde. Kontrola 191 povinnost 10320 nezakládá.
        $january = static fn (bool $primary, string $content): string => JmhzXmlSample::document(
            str_replace(
                '<form:prohlaseniPoplatnika>false</form:prohlaseniPoplatnika>',
                ($content !== '' ? "<form:rocniUhrny>{$content}</form:rocniUhrny>" : '')
                    . '<form:prohlaseniPoplatnika>false</form:prohlaseniPoplatnika>',
                JmhzXmlSample::form('1000000001', '2000000000000000000001', primary: $primary),
            ),
            month: '1',
        );
        $askedFor = '<form:rocniZuctovaniZadost>true</form:rocniZuctovaniZadost>';
        $this->assertFails(192, $january(true, ''));
        $this->assertPasses(192, $january(true, $askedFor));
        $this->assertPasses(192, $january(false, ''));
        $this->assertNotFailed(191, $january(true, $askedFor));
    }

    /** Kontroly 150 a 151: číselníky ročních údajů zaměstnavatele. */
    #[JmhzRejects([150, 151])]
    public function testEmployerAnnualCodebooks(): void
    {
        $summary = static fn (string $content): string => str_replace(
            '<so:souhrn>',
            "<so:souhrn><so:zamestnavatelUdajeRok>{$content}</so:zamestnavatelUdajeRok>",
            JmhzXmlSample::document(JmhzXmlSample::form('1000000001', '2000000000000000000001'), month: '12'),
        );
        $this->assertPasses(151, $summary('<so:formaVlastnictvi>4</so:formaVlastnictvi>'));
        $this->assertFails(151, $summary('<so:formaVlastnictvi>5</so:formaVlastnictvi>'));

        $agreements = static fn (string ...$types): string => $summary(
            '<so:kolektivniSmlouvy>' . implode('', array_map(
                static fn (string $type): string => "<so:kolektivniSmlouva><so:typKolektSmlouvy>{$type}</so:typKolektSmlouvy></so:kolektivniSmlouva>",
                $types,
            )) . '</so:kolektivniSmlouvy>',
        );
        $this->assertPasses(150, $agreements('1', '2'));
        $this->assertPasses(150, $agreements('0'));
        $this->assertFails(150, $agreements('6'));
        $this->assertFails(150, $agreements('0', '1'));
    }

    /** Kontroly 236, 211, 303, 255, 332 a 307: struktura součástí. */
    #[JmhzRejects([236, 255, 303, 307, 332])]
    public function testFormStructureControls(): void
    {
        $minimal = JmhzXmlSample::minimal();

        $this->assertPasses(236, $minimal);
        $this->assertFails(236, str_replace('<typFormulare>R</typFormulare>', '<typFormulare>O</typFormulare>', $minimal));

        $twoForms = JmhzXmlSample::twoForms();
        $cancelSecond = (string) preg_replace(
            '~<typFormulare>R</typFormulare>(?!.*<typFormulare>)~s',
            '<typFormulare>S</typFormulare>',
            $twoForms,
        );
        // Kontrola 211 se z jednoho podání rozhodnout nedá: opravné podání
        // storna součástí nese jen stornované hlavičky. Hlídá ji
        // JmhzCorrectiveSubmissionService proti platným součástem originálu.
        foreach ([$cancelSecond, str_replace('<typFormulare>R</typFormulare>', '<typFormulare>S</typFormulare>', $minimal)] as $xml) {
            self::assertSame([JmhzControlOutcome::NotEvaluable], $this->outcomes(211, $xml));
        }

        $this->assertPasses(303, $minimal);
        $this->assertFails(303, str_replace('</form:bezPriznaku>', '</form:bezPriznaku><form:vezen></form:vezen>', $minimal));
        $this->assertFails(303, (string) preg_replace('~<form:bezPriznaku>.*</form:bezPriznaku>~s', '', $minimal));
        // Stornující součást nese jen hlavičku; tělo formuláře mít nesmí.
        $this->assertPasses(303, JmhzXmlSample::document(
            JmhzXmlSample::form('1000000001', '2000000000000000000001')
                . '<formularOsoby><hlavicka><idFormulare>0195E2C4-1A2B-7C3D-8E4F-5A6B7C8D9E11</idFormulare>'
                . '<typFormulare>S</typFormulare></hlavicka></formularOsoby>',
            formCount: 4,
        ));

        // Dva vztahy téže osoby: jeden primární stačí, žádný nestačí.
        $samePerson = str_replace('1000000012', '1000000001', $twoForms);
        $this->assertPasses(255, $samePerson);
        $this->assertFails(255, str_replace('<primarniPpv>true</primarniPpv>', '<primarniPpv>false</primarniPpv>', $samePerson));
        $this->assertFails(255, $twoForms);

        $this->assertPasses(332, $minimal);
        $this->assertFails(332, str_replace('<primarniPpv>true</primarniPpv>', '', $minimal));

        $noCode = static fn (string $detail): string => JmhzXmlSample::document(JmhzXmlSample::form(
            '1000000001',
            '2000000000000000000001',
            eldp: "<form:eldp><form:pocetDnu>0</form:pocetDnu>{$detail}</form:eldp>",
        ));
        $this->assertPasses(307, $minimal);
        $this->assertFails(307, $noCode('<form:vymerovaciZaklad>1000</form:vymerovaciZaklad>'));
    }

    /** Kontroly 159, 162, 113, 112, 124, 310 a 60: podmíněně povinné údaje. */
    #[JmhzRejects([60, 112, 113, 124, 159, 162, 310])]
    public function testConditionallyRequiredAndForbiddenAttributes(): void
    {
        $minimal = JmhzXmlSample::minimal();

        $apz = static fn (string $instrument): string => str_replace(
            '<form:uplatnujiPrispevekApz>false</form:uplatnujiPrispevekApz>',
            "<form:uplatnujiPrispevekApz>true</form:uplatnujiPrispevekApz>{$instrument}",
            JmhzXmlSample::minimal(),
        );
        $this->assertFails(159, $apz(''));
        $this->assertPasses(159, $apz('<form:nastrojApzKod>1</form:nastrojApzKod>'));

        $this->assertPasses(162, $minimal);
        $this->assertFails(162, str_replace(
            '<pvpoj:zakladZamestnavateleA>1000</pvpoj:zakladZamestnavateleA>',
            '',
            $minimal,
        ));
        $this->assertFails(162, str_replace(
            '<pvpoj:zakladZamestnavateleA>1000</pvpoj:zakladZamestnavateleA>',
            '<pvpoj:zakladZamestnavateleA>-1</pvpoj:zakladZamestnavateleA>',
            $minimal,
        ));
        // ePortál ČSSZ (DIS 20162) odmítl spolek, kde nikdo neměl účast na
        // pojištění a podání neslo jen blok A s nulou. Bez kladného základu
        // musí být nulou vyplněné všechny tři základy.
        $onlyZeroA = str_replace(
            '<pvpoj:zakladZamestnavateleA>1000</pvpoj:zakladZamestnavateleA>'
                . '<pvpoj:pojistneZamestnavateleA>248</pvpoj:pojistneZamestnavateleA>',
            '<pvpoj:zakladZamestnavateleA>0</pvpoj:zakladZamestnavateleA>'
                . '<pvpoj:pojistneZamestnavateleA>0</pvpoj:pojistneZamestnavateleA>',
            self::compactPvpoj($minimal),
        );
        self::assertStringContainsString('<pvpoj:zakladZamestnavateleA>0<', $onlyZeroA);
        $this->assertFails(162, $onlyZeroA);
        $this->assertFails(162, str_replace(
            '<pvpoj:pojistneZamestnavateleA>0</pvpoj:pojistneZamestnavateleA>',
            '<pvpoj:pojistneZamestnavateleA>0</pvpoj:pojistneZamestnavateleA>'
                . '<pvpoj:zakladZamestnavateleB>0</pvpoj:zakladZamestnavateleB>',
            $onlyZeroA,
        ));
        $this->assertPasses(162, str_replace(
            '<pvpoj:pojistneZamestnavateleA>0</pvpoj:pojistneZamestnavateleA>',
            '<pvpoj:pojistneZamestnavateleA>0</pvpoj:pojistneZamestnavateleA>'
                . '<pvpoj:zakladZamestnavateleB>0</pvpoj:zakladZamestnavateleB>'
                . '<pvpoj:pojistneZamestnavateleB>0</pvpoj:pojistneZamestnavateleB>'
                . '<pvpoj:zakladZamestnavateleC>0</pvpoj:zakladZamestnavateleC>'
                . '<pvpoj:pojistneZamestnavateleC>0</pvpoj:pojistneZamestnavateleC>',
            $onlyZeroA,
        ));

        $caregiver = static fn (string $birth): string => str_replace(
            '<form:prohlaseniPoplatnika>false</form:prohlaseniPoplatnika>',
            '<form:prohlaseniPoplatnika>true</form:prohlaseniPoplatnika>'
                . '<form:prohlaseniPoplatnikaDane><form:zvyhodneniDetiMesic><form:jineOsoby><form:jinaOsoba>'
                . "<form:jmeno>Eva</form:jmeno><form:prijmeni>Nová</form:prijmeni>{$birth}"
                . '</form:jinaOsoba></form:jineOsoby></form:zvyhodneniDetiMesic></form:prohlaseniPoplatnikaDane>',
            JmhzXmlSample::minimal(),
        );
        $this->assertFails(113, $caregiver(''));
        $this->assertPasses(113, $caregiver('<form:datumNarozeni>1990-01-01</form:datumNarozeni>'));

        $result = static fn (string $performed, string $content): string => JmhzXmlSample::document(
            str_replace(
                '<form:prohlaseniPoplatnika>false</form:prohlaseniPoplatnika>',
                "<form:rocniUhrny><form:rocniZuctovaniProvedeno>{$performed}</form:rocniZuctovaniProvedeno>"
                    . "<form:vysledekRocnihoZuctovani>{$content}</form:vysledekRocnihoZuctovani></form:rocniUhrny>"
                    . '<form:prohlaseniPoplatnika>false</form:prohlaseniPoplatnika>',
                JmhzXmlSample::form('1000000001', '2000000000000000000001'),
            ),
            month: '2',
        );
        $child = static fn (string $order): string => '<form:uplatnenoZvyhodneniNaDeti>true</form:uplatnenoZvyhodneniNaDeti>'
            . '<form:zvyhodneniNaDeti><form:vyzivovaneDeti><form:vyzivovaneDite><form:dite>'
            . '<form:jmeno>Jan</form:jmeno><form:prijmeni>Novák</form:prijmeni>'
            . '<form:datumNarozeni>2015-04-11</form:datumNarozeni></form:dite>'
            . $order . '</form:vyzivovaneDite></form:vyzivovaneDeti></form:zvyhodneniNaDeti>';
        $this->assertPasses(112, $result('true', $child('<form:poradi>1</form:poradi>')));
        $this->assertFails(112, $result('true', $child('')));

        $spouse = static fn (string $months): string => '<form:uplatnenaSlevaNaPartnera>true</form:uplatnenaSlevaNaPartnera>'
            . '<form:slevaNaPartnera><form:partner><form:partnerUdaje>'
            . '<form:jmeno>Eva</form:jmeno><form:prijmeni>Nováková</form:prijmeni>'
            . '<form:datumNarozeni>1990-01-01</form:datumNarozeni></form:partnerUdaje>'
            . "<form:prukazZtpp>false</form:prukazZtpp>{$months}</form:partner></form:slevaNaPartnera>";
        $this->assertPasses(124, $result('true', $spouse('<form:slevaPocetMesicu>12</form:slevaPocetMesicu>')));
        $this->assertFails(124, $result('true', $spouse('')));

        $this->assertPasses(310, $result('false', ''));
        $this->assertFails(310, $result('false', '<form:preplatekRok>100</form:preplatekRok>'));

        $legalFact = static fn (string $date): string => str_replace(
            '<so:souhrn>',
            "<so:souhrn><so:specifickaSkutecnost><so:datum>{$date}</so:datum></so:specifickaSkutecnost>",
            JmhzXmlSample::minimal(),
        );
        $this->assertPasses(60, $legalFact('2026-08-04'));
        $this->assertFails(60, $legalFact('2026-08-05'));
    }

    /**
     * Kontroly 111, 115, 276, 277, 278 a 292: sleva na manžela v ročním
     * zúčtování (§ 35bb ZDP). Serializér blok vypisuje, kontroly ale dřív
     * implementaci neměly, takže každé takové únorové hlášení skončilo
     * mezerou v pokrytí a nešlo odeslat.
     */
    #[JmhzRejects([111, 115, 276, 277, 278, 292])]
    public function testAnnualSpouseCreditControls(): void
    {
        $spouse = static fn (
            string $identity = '<form:datumNarozeni>1990-01-01</form:datumNarozeni>',
            string $child = '<form:datumNarozeni>2024-05-10</form:datumNarozeni>',
            string $ztp = 'false',
            string $months = '12',
            string $ztpMonths = '',
        ): string => JmhzXmlSample::document(
            str_replace(
                '<form:prohlaseniPoplatnika>false</form:prohlaseniPoplatnika>',
                '<form:rocniUhrny><form:rocniZuctovaniProvedeno>true</form:rocniZuctovaniProvedeno>'
                    . '<form:vysledekRocnihoZuctovani>'
                    . '<form:uplatnenaSlevaNaPartnera>true</form:uplatnenaSlevaNaPartnera>'
                    . '<form:slevaNaPartnera><form:partner><form:partnerUdaje>'
                    . "<form:jmeno>Eva</form:jmeno><form:prijmeni>Nováková</form:prijmeni>{$identity}"
                    . '</form:partnerUdaje><form:deti><form:dite>'
                    . "<form:jmeno>Jan</form:jmeno><form:prijmeni>Novák</form:prijmeni>{$child}"
                    . "</form:dite></form:deti><form:prukazZtpp>{$ztp}</form:prukazZtpp>"
                    . "<form:slevaPocetMesicu>{$months}</form:slevaPocetMesicu>{$ztpMonths}"
                    . '</form:partner></form:slevaNaPartnera>'
                    . '</form:vysledekRocnihoZuctovani></form:rocniUhrny>'
                    . '<form:prohlaseniPoplatnika>false</form:prohlaseniPoplatnika>',
                JmhzXmlSample::form('1000000001', '2000000000000000000001'),
            ),
            month: '2',
            year: '2027',
        );

        foreach ([111, 115, 276, 277, 278, 292] as $controlId) {
            $this->assertPasses($controlId, $spouse());
        }
        $this->assertFails(115, $spouse(identity: ''));

        $this->assertPasses(111, $spouse(ztp: 'true', ztpMonths: '<form:slevaPocetMesicuZtpp>3</form:slevaPocetMesicuZtpp>'));
        $this->assertFails(111, $spouse(ztp: 'true'));
        $this->assertFails(111, $spouse(ztp: 'true', ztpMonths: '<form:slevaPocetMesicuZtpp>13</form:slevaPocetMesicuZtpp>'));
        $this->assertFails(111, $spouse(ztp: '1', months: '1', ztpMonths: '<form:slevaPocetMesicuZtpp>2</form:slevaPocetMesicuZtpp>'));
        $this->assertFails(111, $spouse(ztp: '0', ztpMonths: '<form:slevaPocetMesicuZtpp>1</form:slevaPocetMesicuZtpp>'));

        $this->assertFails(276, $spouse(months: '0'));
        $this->assertFails(276, $spouse(months: '13'));

        $this->assertFails(277, $spouse(child: ''));
        $this->assertPasses(277, $spouse(child: '<form:rodneCislo>2405100005</form:rodneCislo>'));

        // Rok podání 2027: dítě z roku 2022 už v roce zúčtování 2026 tři
        // roky mělo, dítě z roku 2023 je dovrší až během roku 2026.
        $this->assertFails(278, $spouse(child: '<form:datumNarozeni>2022-12-31</form:datumNarozeni>'));
        $this->assertPasses(278, $spouse(child: '<form:datumNarozeni>2023-01-01</form:datumNarozeni>'));

        // Narozené 1. 9. 2026 (počítá se září) dává 4 měsíce, 2. 9. 2026 jen 3.
        $this->assertPasses(292, $spouse(child: '<form:datumNarozeni>2026-09-01</form:datumNarozeni>', months: '4'));
        $this->assertFails(292, $spouse(child: '<form:datumNarozeni>2026-09-02</form:datumNarozeni>', months: '4'));
        $this->assertPasses(292, $spouse(child: '<form:datumNarozeni>2026-09-02</form:datumNarozeni>', months: '3'));
        // Tři roky 1. 4. 2026: duben se nepočítá, zbývá leden až březen.
        $this->assertPasses(292, $spouse(child: '<form:datumNarozeni>2023-04-01</form:datumNarozeni>', months: '3'));
        $this->assertFails(292, $spouse(child: '<form:datumNarozeni>2023-04-01</form:datumNarozeni>', months: '4'));
        $this->assertPasses(292, $spouse(child: '<form:datumNarozeni>2023-04-02</form:datumNarozeni>', months: '4'));
    }

    public function testAnnualSpouseControlsCheckEachPartnerSeparately(): void
    {
        $partner = static function (string $name, string $birth, int $months, string $identity, string $ztp = ''): string {
            $ztpFlag = $ztp === '' ? 'false' : 'true';

            return "<form:partner><form:partnerUdaje><form:jmeno>{$name}</form:jmeno>"
                . "<form:prijmeni>Zkušební</form:prijmeni>{$identity}</form:partnerUdaje>"
                . '<form:deti><form:dite><form:jmeno>Jana</form:jmeno><form:prijmeni>Zkušební</form:prijmeni>'
                . "<form:datumNarozeni>{$birth}</form:datumNarozeni></form:dite></form:deti>"
                . "<form:prukazZtpp>{$ztpFlag}</form:prukazZtpp><form:slevaPocetMesicu>{$months}</form:slevaPocetMesicu>"
                . "{$ztp}</form:partner>";
        };

        $schema = new JmhzScenario1XmlValidator(buildableGate: static function (JmhzSpecVersion $version): void {});
        foreach (JmhzSpecVersion::cases() as $version) {
            $year = (int) $version->value;
            $validator = JmhzControlValidatorFactory::create(version: $version);
            $validate = static function (string $partners) use ($version, $year, $validator, $schema): array {
                $annual = str_replace(
                    ['<form:rocniUhrny>', '<form:uplatnenaSlevaNaPartnera>false</form:uplatnenaSlevaNaPartnera>'],
                    [
                        '<form:rocniUhrny><form:rocniZuctovaniZadost>true</form:rocniZuctovaniZadost>',
                        '<form:uplatnenaSlevaNaPartnera>true</form:uplatnenaSlevaNaPartnera>'
                            . "<form:slevaNaPartnera>{$partners}</form:slevaNaPartnera>",
                    ],
                    JmhzXmlSample2027::annual(),
                );
                if ($version === JmhzSpecVersion::V2027) {
                    $body = JmhzXmlSample2027::bezPriznaku(['souhrnDataZec' => JmhzXmlSample2027::souhrnDataZec([
                        'annual' => $annual,
                    ])]);
                    $xml = JmhzXmlSample2027::document(JmhzXmlSample2027::form($body), month: 2);
                } else {
                    $annual = str_replace('form:doplatekRok>', 'form:preplatekRok>', $annual);
                    $body = str_replace(
                        '<form:prohlaseniPoplatnika>false</form:prohlaseniPoplatnika>',
                        '<form:prohlaseniPoplatnika>false</form:prohlaseniPoplatnika>' . $annual,
                        JmhzXmlSample::form('1000000001', '2000000000000000000001'),
                    );
                    $xml = JmhzXmlSample::document($body, month: '2');
                }
                $schema->validateFrozen($xml);
                $report = $validator->validate($xml, new JmhzControlContext("{$year}-08-15", schemaValidated: true));
                $outcomes = [];
                foreach ($report->findings as $finding) {
                    $outcomes[$finding->controlId] = $finding->outcome;
                }

                return $outcomes;
            };

            $identity = '<form:datumNarozeni>1990-01-01</form:datumNarozeni>';
            $first = $partner('Eva', ($year - 4) . '-02-01', 1, $identity);
            $secondBirth = ($year - 1) . '-12-01';
            $valid = $validate($first . $partner('Hana', $secondBirth, 1, $identity));
            foreach ([111, 115, 276, 277, 278, 292] as $id) {
                self::assertSame(JmhzControlOutcome::Passed, $valid[$id], "{$year}, kontrola {$id}");
            }

            $missingIdentity = $validate($first . $partner('Hana', $secondBirth, 1, ''));
            self::assertSame(JmhzControlOutcome::Failed, $missingIdentity[115]);

            $tooManyMonths = $validate($first . $partner('Hana', $secondBirth, 2, $identity));
            self::assertSame(JmhzControlOutcome::Failed, $tooManyMonths[292]);

            $tooManyZtpMonths = $validate($first . $partner(
                'Hana',
                $secondBirth,
                1,
                $identity,
                '<form:slevaPocetMesicuZtpp>2</form:slevaPocetMesicuZtpp>',
            ));
            self::assertSame(JmhzControlOutcome::Failed, $tooManyZtpMonths[111]);
        }
    }

    /**
     * Nepropustné kontroly, které dosud neměly test „musí neprojít" (pojistka
     * JmhzControlRejectionCoverageTest): sazby pojistného, roční zúčtování,
     * osvobozené příjmy, kód ELDP, § 18 odst. 7, velikost balíku a sleva
     * v ovocnářství.
     */
    #[JmhzRejects([78, 79, 87, 97, 165, 167, 270, 300, 301, 315, 330])]
    public function testMoneyAndStructureControlsWithoutEarlierRejectionTest(): void
    {
        $minimal = JmhzXmlSample::minimal();

        // 315: pojistné zaměstnavatele 10481 = 24,8 % z 1 000 Kč nahoru.
        $this->assertPasses(315, $minimal);
        $this->assertFails(315, str_replace(
            '<form:socialniPojisteni>248</form:socialniPojisteni>',
            '<form:socialniPojisteni>249</form:socialniPojisteni>',
            $minimal,
        ));

        // 167: pojistné zaměstnavatele v rizikovém zaměstnání (10484) = 27,8 % z 10483 nahoru.
        $risk = static fn (int $contribution): string => JmhzXmlSample::withPvpoj(str_replace(
            '<pvpoj:pojistneZamestnavateleCelkem>248</pvpoj:pojistneZamestnavateleCelkem>',
            '<pvpoj:zakladZamestnavateleC>100</pvpoj:zakladZamestnavateleC>'
                . "<pvpoj:pojistneZamestnavateleC>{$contribution}</pvpoj:pojistneZamestnavateleC>"
                . '<pvpoj:pojistneZamestnavateleCelkem>248</pvpoj:pojistneZamestnavateleCelkem>',
            JmhzXmlSample::defaultPvpoj(),
        ));
        $this->assertPasses(167, $risk(28));
        $this->assertFails(167, $risk(27));

        // 78 a 79: výsledek ročního zúčtování je součtem a při provedeném zúčtování úplný.
        $annual = static fn (string $result): string => str_replace(
            '<form:zdravPojZamestnavatel>',
            '<form:rocniUhrny><form:rocniZuctovaniProvedeno>true</form:rocniZuctovaniProvedeno>'
                . "<form:vysledekRocnihoZuctovani>{$result}</form:vysledekRocnihoZuctovani></form:rocniUhrny>"
                . '<form:zdravPojZamestnavatel>',
            $minimal,
        );
        $complete = static fn (int $total): string => "<form:preplatekRok>{$total}</form:preplatekRok>"
            . '<form:danPreplatekRok>1000</form:danPreplatekRok><form:danBonusPreplatekRok>500</form:danBonusPreplatekRok>'
            . '<form:uplatnenaSlevaNaPartnera>false</form:uplatnenaSlevaNaPartnera>'
            . '<form:uplatnenoZvyhodneniNaDeti>false</form:uplatnenoZvyhodneniNaDeti>';
        $this->assertPasses(78, $annual($complete(1500)));
        $this->assertFails(78, $annual($complete(1499)));
        $this->assertPasses(79, $annual($complete(1500)));
        $this->assertFails(79, $annual('<form:preplatekRok>1500</form:preplatekRok>'));

        // 97: osvobozené příjmy 10289 nepřevyšují zúčtovaný příjem 10286.
        $exempt = static fn (int $amount): string => str_replace(
            '<form:zuctovanoCelkem>1000</form:zuctovanoCelkem>',
            "<form:zuctovanoCelkem>1000</form:zuctovanoCelkem><form:osvobozenoCelkem>{$amount}</form:osvobozenoCelkem>",
            $minimal,
        );
        $this->assertPasses(97, $exempt(1000));
        $this->assertFails(97, $exempt(1001));

        // 87: první pozice kódu ELDP odpovídá druhu činnosti 10239.
        $activity = static fn (string $code): string => str_replace(
            ['<form:idPpv>2000000000000000000001</form:idPpv>', '<form:kod>1++</form:kod>'],
            ['<form:idPpv>2000000000000000000001</form:idPpv><form:druhCinnosti>1</form:druhCinnosti>', "<form:kod>{$code}</form:kod>"],
            $minimal,
        );
        $this->assertPasses(87, $activity('1++'));
        $this->assertFails(87, $activity('2++'));

        // 330: započtené dny vyžadují kód ELDP.
        $this->assertPasses(330, $minimal);
        $this->assertFails(330, str_replace('<form:kod>1++</form:kod>', '', $minimal));

        // 165: úhrn vyloučených dob podle § 18 odst. 7 (10366) je součtem 10473 až 10475.
        $section18 = static fn (int $excused): string => self::withEldpDetail(
            '<form:vylouceneDny><form:vyloucenePar18>3</form:vyloucenePar18>'
                . "<form:omluvenaNepritomnost>{$excused}</form:omluvenaNepritomnost></form:vylouceneDny>",
        );
        $this->assertPasses(165, $section18(3));
        $this->assertFails(165, $section18(1));

        // 300 a 301: první balík nejvýš 1 502 formulářů, další nejvýš 1 500.
        $package = static fn (int $ordinal, int $forms): string => str_replace(
            ['<balikPoradi>1</balikPoradi>', '<formularePocetVBaliku>3</formularePocetVBaliku>'],
            ["<balikPoradi>{$ordinal}</balikPoradi>", "<formularePocetVBaliku>{$forms}</formularePocetVBaliku>"],
            $minimal,
        );
        $this->assertPasses(300, $package(1, 1502));
        $this->assertFails(300, $package(1, 1503));
        $this->assertPasses(301, $package(2, 1500));
        $this->assertFails(301, $package(2, 1501));

        // 270: úhrn slev v ovocnářství (10545) je 7,1 % z 10544 s tolerancí.
        $orchard = static fn (int $total): string => str_replace(
            '<pvpoj:pojistneUhrada>',
            '<pvpoj:slevyZamestnancuOvoZel><pvpoj:pocetZamestnancu>1</pvpoj:pocetZamestnancu>'
                . '<pvpoj:uhrnVymerovacichZakladu>10000</pvpoj:uhrnVymerovacichZakladu>'
                . "<pvpoj:pojistneSleva>{$total}</pvpoj:pojistneSleva></pvpoj:slevyZamestnancuOvoZel>"
                . '<pvpoj:pojistneUhrada>',
            $minimal,
        );
        $this->assertPasses(270, $orchard(710));
        $this->assertFails(270, $orchard(1000));
    }

    /**
     * Kontrola 341: povinnost položek podle matice datového scénáře
     * a interakcí. Příznaky slev jsou nepodmíněně povinné (CORE DATA),
     * výsledek ročního zúčtování povinný při 10320 = ANO (IN09) a při nulovém
     * zúčtovaném příjmu (IN34) se osvobozené příjmy nevyplňují.
     */
    #[JmhzRejects([341])]
    public function testMatrixRequirementsOfTheScenario(): void
    {
        $minimal = JmhzXmlSample::minimal();
        $this->assertPasses(341, $minimal);
        $this->assertFails(341, (string) preg_replace(
            '~<form:slevaZamestnavatele>.*?</form:slevaZamestnavatele>~s',
            '',
            $minimal,
        ));

        $annual = static fn (string $result): string => str_replace(
            '<form:zdravPojZamestnavatel>',
            '<form:rocniUhrny><form:rocniZuctovaniProvedeno>true</form:rocniZuctovaniProvedeno>'
                . "<form:vysledekRocnihoZuctovani>{$result}</form:vysledekRocnihoZuctovani></form:rocniUhrny>"
                . '<form:zdravPojZamestnavatel>',
            $minimal,
        );
        $this->assertPasses(341, $annual(
            '<form:preplatekRok>0</form:preplatekRok><form:danPreplatekRok>0</form:danPreplatekRok>'
                . '<form:danBonusPreplatekRok>0</form:danBonusPreplatekRok>'
                . '<form:uplatnenaSlevaNaPartnera>false</form:uplatnenaSlevaNaPartnera>'
                . '<form:uplatnenoZvyhodneniNaDeti>false</form:uplatnenoZvyhodneniNaDeti>',
        ));
        $this->assertFails(341, $annual('<form:preplatekRok>0</form:preplatekRok>'));

        $income = static fn (int $total): string => str_replace(
            '<form:zuctovanoCelkem>1000</form:zuctovanoCelkem>',
            "<form:zuctovanoCelkem>{$total}</form:zuctovanoCelkem><form:osvobozenoCelkem>0</form:osvobozenoCelkem>",
            $minimal,
        );
        $this->assertPasses(341, $income(1000));
        $this->assertFails(341, $income(0));
    }

    private static function compactPvpoj(string $xml): string
    {
        return (string) preg_replace('/>\s+</', '><', $xml);
    }

    private static function withHours(string $breakdown): string
    {
        return str_replace(
            '<form:pocet>184.000</form:pocet>',
            "<form:pocet>184.000</form:pocet>{$breakdown}",
            JmhzXmlSample::minimal(),
        );
    }

    private static function withProgress(string $block): string
    {
        return str_replace(
            '</form:odpracovaneHodiny>',
            "</form:odpracovaneHodiny>{$block}",
            JmhzXmlSample::minimal(),
        );
    }

    private static function withEldpDetail(string $detail): string
    {
        $xml = str_replace(
            '<form:vymerovaciZaklad>1000</form:vymerovaciZaklad>',
            "<form:vymerovaciZaklad>1000</form:vymerovaciZaklad>{$detail}",
            JmhzXmlSample::minimal(),
        );
        self::assertStringContainsString($detail, $xml);

        return $xml;
    }

    private static function orchardForm(string $flag, ?int $amount, string $activity, int $base): string
    {
        $amountXml = $amount === null
            ? ''
            : "<form:slevaZamestnanceOvoZel><form:vyseSlevy>{$amount}</form:vyseSlevy></form:slevaZamestnanceOvoZel>";
        $block = '<form:slevaZamestnance><form:slevaZamestnanceEvidovana>false</form:slevaZamestnanceEvidovana>'
            . "<form:slevaZamestnanceOvoZelEvidovana>{$flag}</form:slevaZamestnanceOvoZelEvidovana>{$amountXml}"
            . '</form:slevaZamestnance>';
        $form = JmhzXmlSample::form('1000000001', '2000000000000000000001', employeeDiscount: $block);
        $form = str_replace(
            '<form:idPpv>2000000000000000000001</form:idPpv>',
            "<form:idPpv>2000000000000000000001</form:idPpv><form:druhCinnosti>{$activity}</form:druhCinnosti>",
            $form,
        );
        $form = str_replace(
            '<form:castkaOdvodPojistneho>1000</form:castkaOdvodPojistneho>',
            "<form:castkaOdvodPojistneho>{$base}</form:castkaOdvodPojistneho>",
            $form,
        );

        return JmhzXmlSample::document($form);
    }

    private function assertFails(int $controlId, string $xml): void
    {
        $outcomes = $this->outcomes($controlId, $xml);
        self::assertContains(
            JmhzControlOutcome::Failed,
            $outcomes,
            "Kontrola {$controlId} měla porušení odhalit, vrátila "
                . implode(', ', array_map(static fn (JmhzControlOutcome $o): string => $o->value, $outcomes)) . '.',
        );
    }

    private function assertNotFailed(int $controlId, string $xml): void
    {
        self::assertNotContains(
            JmhzControlOutcome::Failed,
            $this->outcomes($controlId, $xml),
            "Kontrola {$controlId} nesmí správné podání zamítnout.",
        );
    }

    private function assertPasses(int $controlId, string $xml): void
    {
        self::assertSame(
            [JmhzControlOutcome::Passed],
            $this->outcomes($controlId, $xml),
            "Kontrola {$controlId} měla správné podání pustit.",
        );
    }

    /** @return list<JmhzControlOutcome> */
    private function outcomes(int $controlId, string $xml): array
    {
        $catalog = JmhzControlSourceCatalog::load();
        $verdicts = (new JmhzScenario1ControlEvaluator(
            $catalog->parameters(),
            new JmhzDeadlinePolicy(CzechPayrollRulesets2026::provider()),
        ))->evaluate($controlId, JmhzAttributeProjection::fromXml($xml), new JmhzControlContext(self::EVALUATED_ON));

        return array_map(static fn (JmhzControlVerdict $verdict): JmhzControlOutcome => $verdict->outcome, $verdicts);
    }
}
