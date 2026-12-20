<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Return;

use MyInvoice\Service\Report\CzechWorkingDays;
use MyInvoice\Service\Tax\Return\HealthInsuranceCalculator;
use MyInvoice\Service\Tax\Return\SocialInsuranceCalculator;
use MyInvoice\Service\Tax\TaxConstants;
use PHPUnit\Framework\TestCase;

/**
 * Jednotkové testy pojistného OSVČ (Epic DP, issue #18). Hodnoty ručně dopočtené
 * proti konstantám 2025 (soc. min hlavní 195 540, vedlejší 61 476, rozhodná 111 736;
 * zdrav. min 279 342; sazby 29,2 % / 13,5 % / nemocenské 2,7 %).
 */
final class InsuranceCalculatorTest extends TestCase
{
    /** @var array<string,mixed> */
    private array $c;
    private SocialInsuranceCalculator $social;
    private HealthInsuranceCalculator $health;

    protected function setUp(): void
    {
        $this->c = TaxConstants::forYear(2025);
        $this->social = new SocialInsuranceCalculator();
        $this->health = new HealthInsuranceCalculator();
    }

    public function testSocialMainAboveMinimum(): void
    {
        // Zisk 500k → VZ 55 % = 275 000 (nad min). Pojistné 275 000 × 0,292 = 80 300.
        $r = $this->social->compute(500000, false, 0, false, null, $this->c);
        self::assertSame(275000.0, $r['assessment_base']);
        self::assertSame(80300.0, $r['insurance']);
        self::assertSame(80300.0, $r['balance_due']);
        self::assertTrue($r['participates']);
        // Nová měsíční záloha = ceil(80300/12) = 6692 (nad min. zálohou 4759).
        self::assertSame(6692.0, $r['monthly_advance']);
    }

    public function testSocialMainUsesMinimumBase(): void
    {
        // Nízký zisk 100k → VZ = min 195 540 (55 % = 55 000 je méně).
        // REGRESE (Fáze E nález E6): pojistné se zaokrouhluje na celé Kč NAHORU (ceil),
        // stejně jako CsszPrehledXmlBuilder → 195 540 × 0,292 = 57 097,68 → 57 098 (dřív 57 097,68).
        $r = $this->social->compute(100000, false, 0, false, null, $this->c);
        self::assertSame(195540.0, $r['assessment_base']);
        self::assertSame(57098.0, $r['insurance']);
    }

    /**
     * Zákon 90/2026 Sb. vrátil nejnižší měsíční VZ hlavní činnosti na 35 % průměrné mzdy
     * a čl. II bod 5 ho použil i pro roční minimum celého roku 2026. Přehled za 2026
     * proto nesmí počítat s původními 40 % (235 044 Kč, záloha 5 720 Kč).
     */
    public function testSocialMainMinimum2026FollowsAct90Of2026(): void
    {
        $r = $this->social->compute(0, false, 0, false, null, TaxConstants::forYear(2026));
        self::assertSame(205668.0, $r['assessment_base']);   // 17 139 × 12
        self::assertSame(60056.0, $r['insurance']);          // ceil(205 668 × 0,292)
        self::assertSame(5005.0, $r['monthly_advance']);     // ceil(17 139 × 0,292)
    }

    /**
     * Vyměřovací základ i pojistné se zaokrouhlují nahoru ze SOUČINU, který ve float nese
     * šum: 400 000 × 0,55 = 220000.00000000003 a 1 800 × 0,135 = 243.00000000000003.
     * Holé ceil() z toho dělalo VZ 220 001 a pojistné o korunu vyšší (ČSSZ XML i PDF).
     */
    public function testRoundingUpIgnoresFloatNoise(): void
    {
        $social = $this->social->compute(400000, false, 0, false, null, $this->c);
        self::assertSame(220000.0, $social['assessment_base']);
        self::assertSame(64240.0, $social['insurance']);

        $health = $this->health->compute(3600, true, 0, $this->c);
        self::assertSame(1800.0, $health['assessment_base']);
        self::assertSame(243.0, $health['insurance']);
    }

    public function testSocialAssessmentBaseIsCappedAtFortyEightAverageWages(): void
    {
        foreach ([2025 => 2234736.0, 2026 => 2350416.0] as $year => $maximum) {
            $constants = TaxConstants::forYear($year);
            $result = $this->social->compute(10000000, false, 0, false, null, $constants);
            self::assertSame($maximum, $result['assessment_base']);
            self::assertSame(ceil($maximum * 0.292), $result['insurance']);
            self::assertSame($maximum, $result['max_base']);
        }
    }

    public function testSocialSecondaryBelowThresholdIsZero(): void
    {
        // Vedlejší, zisk 50k < rozhodná 111 736 → pojistné 0, bez účasti.
        $r = $this->social->compute(50000, true, 0, false, null, $this->c);
        self::assertFalse($r['participates']);
        self::assertSame(0.0, $r['insurance']);
        self::assertSame(0.0, $r['monthly_advance']);
        self::assertNotSame('', $r['note']);
    }

    /**
     * Nová záloha z přehledu za 2026 se platí v roce 2027, takže minimum je z konstant 2027:
     * Zadání pro programátory OSVC26, ř. 35 min. 18 083 Kč, ř. 36 min. 5 281 Kč
     * (dřív 5 005 Kč z minima roku přehledu).
     */
    public function testNewAdvanceFromPrehled2026UsesMinimumOf2027(): void
    {
        $r = $this->social->compute(0, false, 0, false, null, TaxConstants::forYear(2026), [], TaxConstants::forYear(2027));
        self::assertSame(205668.0, $r['assessment_base']);
        self::assertSame(18083.0, $r['monthly_advance_base']);
        self::assertSame(5281.0, $r['monthly_advance']);
        self::assertSame(5281.0, $r['monthly_advance_minimum']);

        $secondary = $this->social->compute(150000, true, 0, false, null, TaxConstants::forYear(2026), [], TaxConstants::forYear(2027));
        self::assertTrue($secondary['participates']);
        // ř. 35 = ⌈150 000 × 55 % / 12⌉ = 6 875 (nad min. 5 683); ř. 36 = ⌈6 875 × 29,2 %⌉ = 2 008.
        self::assertSame(6875.0, $secondary['monthly_advance_base']);
        self::assertSame(2008.0, $secondary['monthly_advance']);
        self::assertSame(1660.0, $secondary['monthly_advance_minimum']);
    }

    /** Vzor OSVC26: daňový základ 600 000 Kč za celý rok → ř. 35 = 27 500, ř. 36 = 8 030. */
    public function testNewAdvanceMatchesOfficialSample2026(): void
    {
        $r = $this->social->compute(600000, false, 72000, false, null, TaxConstants::forYear(2026), [], TaxConstants::forYear(2027));
        self::assertSame(330000.0, $r['assessment_base']);
        self::assertSame(96360.0, $r['insurance']);
        self::assertSame(24360.0, $r['balance_due']);
        self::assertSame(27500.0, $r['monthly_advance_base']);
        self::assertSame(8030.0, $r['monthly_advance']);
    }

    /**
     * ř. 35 dělí daňový základ počtem měsíců výkonu (ř. 21), ne dvanácti: hlavní činnost
     * od července, základ 300 000 → 300 000 × 55 % / 6 = 27 500 → záloha 8 030 Kč.
     */
    public function testNewAdvanceDividesByMonthsOfActivity(): void
    {
        $months = [];
        for ($m = 1; $m <= 12; $m++) {
            $months[] = ['month' => $m, 'activity_status' => $m >= 7 ? 'main' : 'inactive', 'social_participates' => $m >= 7];
        }
        $r = $this->social->compute(300000, false, 0, false, null, TaxConstants::forYear(2026), $months, TaxConstants::forYear(2027));
        self::assertSame(165000.0, $r['assessment_base']);
        self::assertSame(27500.0, $r['monthly_advance_base']);
        self::assertSame(8030.0, $r['monthly_advance']);
    }

    /**
     * Rozhodná částka pro vedlejší SVČ vykonávanou jen část roku podle tabulky ČSSZ
     * „OSVC26 Rozhodné částky": 6 měsíců = 117 521 − 6 × 9 794 = 58 757 Kč
     * (prostá dvanáctina 58 760,50 Kč nechávala základ 58 758 Kč bez účasti).
     */
    public function testSecondaryPartialYearThresholdFollowsCsszTable(): void
    {
        $months = [];
        for ($m = 1; $m <= 12; $m++) {
            $months[] = ['month' => $m, 'activity_status' => $m >= 7 ? 'secondary' : 'inactive', 'social_participates' => $m >= 7];
        }
        $c = TaxConstants::forYear(2026);
        self::assertTrue($this->social->compute(58757, true, 0, false, null, $c, $months)['participates']);
        self::assertFalse($this->social->compute(58756, true, 0, false, null, $c, $months)['participates']);

        $one = [['month' => 12, 'activity_status' => 'secondary', 'social_participates' => true]];
        self::assertTrue($this->social->compute(9787, true, 0, false, null, $c, $one)['participates']);   // tabulka: 1 měsíc = 9 787
        self::assertFalse($this->social->compute(9786, true, 0, false, null, $c, $one)['participates']);
    }

    /**
     * Zadání pro programátory OSVC26, ř. 40: přehled za 2026 po elektronickém přiznání do
     * 3. 6. 2027 (lhůta přiznání 3. 5. 2027 + měsíc), s daňovým poradcem do 2. 8. 2027.
     */
    public function testPrehled2026DeadlinesFollowCssz(): void
    {
        $rules = TaxConstants::forYear(2026)['filing_deadlines'];
        self::assertSame('2027-06-03', CzechWorkingDays::deadlineFromMonthDay(2027, $rules['insurance_electronic']));
        self::assertSame('2027-08-02', CzechWorkingDays::deadlineFromMonthDay(2027, $rules['insurance_advisor']));
    }

    public function testSocialSecondaryAboveThreshold(): void
    {
        // Vedlejší, zisk 150k ≥ 111 736 → VZ 82 500, pojistné 24 090.
        $r = $this->social->compute(150000, true, 0, false, null, $this->c);
        self::assertTrue($r['participates']);
        self::assertSame(82500.0, $r['assessment_base']);
        self::assertSame(24090.0, $r['insurance']);
    }

    public function testSicknessInsurance(): void
    {
        // Nemocenské z minimálního VZ 9 000 (2025+) → 9 000 × 2,7 % = 243 Kč/měs.
        $r = $this->social->compute(500000, false, 0, true, null, $this->c);
        self::assertTrue($r['sickness']['insured']);
        self::assertSame(9000.0, $r['sickness']['monthly_base']);
        self::assertSame(243.0, $r['sickness']['monthly_premium']);
        self::assertSame(2916.0, $r['sickness']['annual']);

        // Zvolený vyšší VZ 15 000 → 405 Kč/měs.
        $r2 = $this->social->compute(500000, false, 0, true, 15000, $this->c);
        self::assertSame(405.0, $r2['sickness']['monthly_premium']);
    }

    /**
     * Regrese H12 (audit 2026-07): min. měsíční VZ dobrovolného nemocenského OSVČ je
     * od 2025 9 000 Kč (2× rozhodný příjem 4 500), min. pojistné 9 000 × 2,7 % = 243 Kč/měs.
     * Platí pro 2025 i 2026 (rozhodný příjem se nezměnil).
     */
    public function testSicknessMinimumBasePerYear(): void
    {
        foreach ([2025, 2026] as $year) {
            $c = TaxConstants::forYear($year);
            self::assertSame(9000, $c['sickness_min_monthly_base'], "min VZ $year");

            // Bez zvoleného vyššího VZ se použije zákonné minimum.
            $r = $this->social->compute(500000, false, 0, true, null, $c);
            self::assertSame(9000.0, $r['sickness']['monthly_base'], "monthly_base $year");
            self::assertSame(243.0, $r['sickness']['monthly_premium'], "monthly_premium $year");
            self::assertSame(2916.0, $r['sickness']['annual'], "annual $year");

            // Podkročený zvolený VZ (5 000) se zdvihne na zákonné minimum 9 000.
            $rLow = $this->social->compute(500000, false, 0, true, 5000, $c);
            self::assertSame(9000.0, $rLow['sickness']['monthly_base'], "floor $year");
            self::assertSame(243.0, $rLow['sickness']['monthly_premium'], "floor premium $year");
        }
    }

    /**
     * E6 (audit 2026-07): kalkulátor pojistného (PDF přehled) a CsszPrehledXmlBuilder (ČSSZ XML)
     * musí dávat STEJNÉ číslo — oba počítají VZ i pojistné ceil na celé Kč z celokorunového
     * daňového základu §7. Ověřeno replikací derivace XML builderu.
     */
    public function testSocialInsuranceCeilMatchesCsszXmlDerivation(): void
    {
        $taxBase = 100000; // 55 % = 55 000 < min 195 540 → VZ = min
        $r = $this->social->compute($taxBase, false, 0, false, null, $this->c);
        // Derivace CsszPrehledXmlBuilder::socialInts:
        $pri = (int) round($taxBase);
        $vvz = (int) ceil($pri * 0.55);
        $mvz = (int) ceil(195540.0);
        $uvz = max($vvz, $mvz);
        $poj = (int) ceil($uvz * 0.292);
        self::assertSame((float) $uvz, $r['assessment_base'], 'Určený VZ shodný s XML.');
        self::assertSame((float) $poj, $r['insurance'], 'Pojistné shodné s XML (PDF == ČSSZ XML).');
    }

    public function testSocialAdvancesReducesBalance(): void
    {
        $r = $this->social->compute(500000, false, 60000, false, null, $this->c);
        self::assertSame(80300.0 - 60000.0, $r['balance_due']);
    }

    public function testHealthMainUsesMinimum(): void
    {
        // Zisk 500k → 50 % = 250 000 < min 279 342 → VZ = 279 342.
        // REGRESE (Fáze E nález E6): pojistné ceil na celé Kč → 279 342 × 0,135 = 37 711,17 → 37 712.
        $r = $this->health->compute(500000, false, 0, $this->c);
        self::assertSame(279342.0, $r['assessment_base']);
        self::assertSame(37712.0, $r['insurance']);
        self::assertTrue($r['min_applies']);
        // Min. měsíční záloha ceil(279342/12 × 0,135) = 3143.
        self::assertSame(3143.0, $r['monthly_advance']);
    }

    /**
     * Nová zdravotní záloha z přehledu za 2026 se platí v roce 2027, minimum je z konstant
     * 2027: 309 978 / 12 × 13,5 % = 3 487,25 → 3 488 Kč (VZP), ne 3 306 Kč z roku 2026.
     */
    public function testHealthNewAdvanceFromPrehled2026UsesMinimumOf2027(): void
    {
        $r = $this->health->compute(0, false, 0, TaxConstants::forYear(2026), [], TaxConstants::forYear(2027));
        self::assertSame(293802.0, $r['assessment_base']);
        self::assertSame(3488.0, $r['monthly_advance_minimum']);
        self::assertSame(3488.0, $r['monthly_advance']);

        // Nad minimem rozhoduje pojistné / 12: základ 800 000 → VZ 400 000 → 54 000 / 12 = 4 500.
        $high = $this->health->compute(800000, false, 0, TaxConstants::forYear(2026), [], TaxConstants::forYear(2027));
        self::assertSame(4500.0, $high['monthly_advance']);

        // Vedlejší při souběhu se zaměstnáním: minimum se neuplatní ani pro novou zálohu.
        $secondary = $this->health->compute(0, true, 0, TaxConstants::forYear(2026), [], TaxConstants::forYear(2027));
        self::assertSame(0.0, $secondary['monthly_advance_minimum']);
    }

    public function testHealthMainAboveMinimum(): void
    {
        // Zisk 800k → 50 % = 400 000 > min → VZ 400 000, pojistné 54 000.
        $r = $this->health->compute(800000, false, 0, $this->c);
        self::assertSame(400000.0, $r['assessment_base']);
        self::assertSame(54000.0, $r['insurance']);
    }

    public function testHealthSecondaryNoMinimum(): void
    {
        // Vedlejší (souběh se zaměstnáním) → min se neuplatní, VZ = 50 000, pojistné 6 750.
        $r = $this->health->compute(100000, true, 0, $this->c);
        self::assertFalse($r['min_applies']);
        self::assertSame(50000.0, $r['assessment_base']);
        self::assertSame(6750.0, $r['insurance']);
    }
}
