<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Invariants;

use MyInvoice\Service\Payroll\Absence\LeaveAbsenceCreditLimiter;
use MyInvoice\Service\Payroll\Absence\LeaveEntitlementCalculator;
use MyInvoice\Service\Payroll\Absence\SicknessCompensationCalculator;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualNonTaxableClaim;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualNonTaxableKind;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualSettlementChildMonths;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualSettlementCreditMonths;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualSettlementInput;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualTaxRates;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualTaxSettlementCalculator;
use MyInvoice\Service\Payroll\Garnishment;
use MyInvoice\Service\Payroll\HealthInsurance as Health;
use MyInvoice\Service\Payroll\IncomeTax\EmploymentRelationshipKind;
use MyInvoice\Service\Payroll\IncomeTax\EmploymentRelationshipTaxInput;
use MyInvoice\Service\Payroll\IncomeTax\IncomeTaxComponent;
use MyInvoice\Service\Payroll\IncomeTax\MonthlyEmploymentIncomeTaxCalculator;
use MyInvoice\Service\Payroll\IncomeTax\MonthlyEmploymentIncomeTaxInput;
use MyInvoice\Service\Payroll\IncomeTax\TaxCalculationStatus;
use MyInvoice\Service\Payroll\IncomeTax\TaxChildClaim;
use MyInvoice\Service\Payroll\IncomeTax\TaxCreditClaim;
use MyInvoice\Service\Payroll\IncomeTax\TaxCreditKind;
use MyInvoice\Service\Payroll\IncomeTax\TaxDeclarationEvidence;
use MyInvoice\Service\Payroll\IncomeTax\TaxDeclarationStatus;
use MyInvoice\Service\Payroll\IncomeTax\TaxEvidenceStatus;
use MyInvoice\Service\Payroll\IncomeTax\TaxResidence;
use MyInvoice\Service\Payroll\IncomeTax\TaxResidenceEvidence;
use MyInvoice\Service\Payroll\Ruleset\CzechPayrollRulesets;
use MyInvoice\Service\Payroll\Ruleset\PayrollRulesetDomain;
use MyInvoice\Service\Payroll\Ruleset\PayrollRulesetProvider;
use MyInvoice\Service\Payroll\Ruleset\PayrollRulesetYearCoverage;
use MyInvoice\Service\Payroll\SocialInsurance as Social;
use PHPUnit\Framework\TestCase;

/**
 * Mzdové výpočty proti druhému, nezávislému výpočtu v celých haléřích.
 *
 * Čísla v {@see self::LAW} jsou opsaná z předpisů, ne z rulesetu, a postup výpočtu je
 * napsaný podle znění zákona, ne podle kalkulačky. Test tak zachytí chybnou konstantu
 * i chybně pochopené pravidlo, které by očekávaná hodnota odvozená z kódu jen potvrdila.
 * Generátor míří na hranice pásem a skládá kombinace, které ručně psaný příklad vynechá.
 */
final class PayrollStatutoryOracleTest extends TestCase
{
    private const SEED = 20261229;
    private const CASES = 4000;

    /** Kč, kde není uvedeno jinak. */
    private const LAW = [
        2026 => [
            'dpp_limit' => 12000,        // § 7a zák. 187/2006 Sb., 25 % průměrné mzdy
            'small_scale' => 4500,       // § 6 odst. 2 zák. 187/2006 Sb., sdělení MPSV
            'tax_threshold' => 146901,   // § 38h odst. 2 ZDP, trojnásobek průměrné mzdy
            'tax_threshold_year' => 1762812, // § 16 ZDP, 36násobek
            'minimum_wage' => 22400,     // § 111 ZP
            'social_maximum' => 2350416, // § 15b zák. 589/1992 Sb., 48násobek
            'risk_rate' => 278,          // § 7 zák. 589/1992 Sb., riziková práce, promile
            'donation_percent' => 30,    // § 15 odst. 1 ZDP, zvýšený limit prodloužený i pro rok 2026
            'student_month' => 0,        // § 35ba odst. 1 písm. f) ZDP, do 2026 neexistuje
            'separate_tax_rounds_up' => false,
            'hourly_bounds' => [28578, 42858, 85698], // § 192 odst. 2 ZP: denní hranice 1 633, 2 449 a 4 897 Kč × 0,175, haléře nahoru
            'garnishment_base' => 1659000, // haléře: 4 860 + 9 430 + 2 300 Kč, § 1 odst. 1 NV 595/2006 Sb.
            'garnishment_share' => 85,     // § 1 odst. 1 NV 595/2006 Sb., procenta
            'garnishment_free_above' => 19, // § 2 NV 595/2006 Sb., desetiny násobku
        ],
        2027 => [
            'dpp_limit' => 12500,        // sdělení 184/2026 Sb.
            'small_scale' => 5000,       // sdělení 186/2026 Sb.
            'tax_threshold' => 154989,
            'tax_threshold_year' => 1859868,
            'minimum_wage' => 24900,     // sdělení 171/2026 Sb.
            'social_maximum' => 2479824,
            'risk_rate' => 288,
            'donation_percent' => 15,
            'student_month' => 335,      // § 35ba ZDP ve znění od 1. 1. 2027
            'separate_tax_rounds_up' => true, // § 6 odst. 4 a § 38h ZDP ve znění od 1. 1. 2027
            'hourly_bounds' => [30153, 45220, 90423], // sdělení 185/2026 Sb.: 1 723, 2 584 a 5 167 Kč
            'garnishment_base' => 1642032, // 5 500 + 8 620,32 (průměr okresů, sdělení 284/2026 Sb.) + 2 300 Kč
            'garnishment_share' => 90,     // NV 297/2026 Sb.
            'garnishment_free_above' => 20,
        ],
    ];

    /** § 35ba a § 35c ZDP, haléře za měsíc; u dětí podle pořadí. */
    private const TAXPAYER = 257000;
    private const ZTP = 134500;
    private const DISABILITY_BASIC = 21000;
    private const CHILDREN = [126700, 186000, 232000];

    private PayrollRulesetProvider $rulesets;

    protected function setUp(): void
    {
        $this->rulesets = CzechPayrollRulesets::provider();
        mt_srand(self::SEED);
    }

    /**
     * Nový rok v rulesetu bez opsaných zákonných čísel by se jinak neověřoval vůbec.
     * Měsíce před rokem 2026 aplikace nepočítá, jen je přebírá z původního programu.
     */
    public function testEveryRulesetYearHasIndependentStatutoryNumbers(): void
    {
        foreach ([PayrollRulesetDomain::IncomeTax, PayrollRulesetDomain::CompensationAverages] as $domain) {
            self::assertSame(
                array_keys(self::LAW),
                array_values(array_filter(
                    PayrollRulesetYearCoverage::years($this->rulesets, $domain),
                    static fn (int $year): bool => $year >= 2026,
                )),
                'Ruleset ' . $domain->value . ' zná rok, pro který tu chybí čísla opsaná z předpisu.',
            );
        }
    }

    public function testMonthlyIncomeTaxMatchesIndependentCalculation(): void
    {
        $calculator = new MonthlyEmploymentIncomeTaxCalculator($this->rulesets);
        $kinds = EmploymentRelationshipKind::cases();
        $compared = 0;
        for ($case = 0; $case < self::CASES; $case++) {
            [$year, $law] = self::year();
            $edges = [$law['dpp_limit'], $law['small_scale'], $law['tax_threshold'], intdiv($law['minimum_wage'], 2), 100];
            $relationships = [];
            $dpp = $other = 0;
            for ($index = mt_rand(1, 3); $index > 0; $index--) {
                $kind = $kinds[mt_rand(0, count($kinds) - 1)];
                $amount = self::amount($edges, 30000000);
                $relationships[] = new EmploymentRelationshipTaxInput("r{$index}", 'p', $kind, [new IncomeTaxComponent('mzda', $amount)]);
                if ($kind === EmploymentRelationshipKind::Dpp) {
                    $dpp += $amount;
                } else {
                    $other += $amount;
                }
            }
            $signed = mt_rand(0, 1) === 1;
            $resident = mt_rand(0, 3) > 0;
            $from = "{$year}-01-01";
            $credits = $children = [];
            $credit = $bonusClaim = 0;
            if ($signed) {
                $credit = self::TAXPAYER;
                if ($law['student_month'] > 0 && mt_rand(0, 2) === 0) {
                    $credits[] = new TaxCreditClaim(TaxCreditKind::Student, $from, "{$year}-12-31", TaxEvidenceStatus::Verified, 'x');
                    $credit += $law['student_month'] * 100;
                }
                if ($resident && mt_rand(0, 4) === 0) {
                    $credits[] = new TaxCreditClaim(TaxCreditKind::ZtpP, $from, null, TaxEvidenceStatus::Verified, 'x');
                    $credit += self::ZTP;
                }
                for ($order = 1, $count = $resident ? mt_rand(0, 4) : 0; $order <= $count; $order++) {
                    $disabled = mt_rand(0, 6) === 0;
                    $children[] = new TaxChildClaim("c{$order}", $order, $disabled, $from, null, TaxEvidenceStatus::Verified, true, true, 'x');
                    $bonusClaim += self::CHILDREN[min($order, 3) - 1] * ($disabled ? 2 : 1);
                }
            }
            $result = $calculator->calculate(new MonthlyEmploymentIncomeTaxInput(
                sprintf('%d-%02d-28', $year, mt_rand(1, 12)),
                'e',
                $relationships,
                [new TaxDeclarationEvidence($signed ? TaxDeclarationStatus::Signed : TaxDeclarationStatus::NotSigned, $from, null, 'x')],
                new TaxResidenceEvidence($resident ? TaxResidence::CzechResident : TaxResidence::NonResident, $from, null, 'x'),
                $credits,
                $children,
            ));
            if ($result->status !== TaxCalculationStatus::Calculated) {
                continue;
            }
            $compared++;

            $separate = [];
            $advance = $dpp + $other;
            if (!$signed) {
                $dppSeparate = $dpp < $law['dpp_limit'] * 100;
                $otherSeparate = $other < $law['small_scale'] * 100
                    && ($dppSeparate || $year >= 2027);
                $separate = [$dppSeparate ? $dpp : 0, $otherSeparate ? $other : 0];
                $advance -= array_sum($separate);
            }
            $separateTax = 0;
            foreach ($separate as $base) {
                $separateTax += $law['separate_tax_rounds_up']
                    ? self::ceilTo(self::ceilTo($base, 100) * 15 / 100, 100)
                    : intdiv(intdiv($base, 100) * 15, 100) * 100;
            }
            $base = self::ceilTo($advance, $advance <= 10000 ? 100 : 10000);
            $threshold = $law['tax_threshold'] * 100;
            $tax = self::ceilTo((min($base, $threshold) * 15 + max(0, $base - $threshold) * 23) / 100, 100);
            $afterCredits = max(0, $tax - $credit);
            $bonus = max(0, $bonusClaim - $afterCredits);
            if ($bonus < 5000 || $advance < $law['minimum_wage'] * 50) {
                $bonus = 0;
            }

            self::assertSame(
                [$separateTax, max(0, $afterCredits - $bonusClaim), $bonus],
                [$result->withholdingTaxMinorUnits, $result->advanceTax->taxAfterCreditsMinorUnits, $result->advanceTax->taxBonusMinorUnits],
                "rok {$year}, případ {$case}, DPP {$dpp}, ostatní {$other}, prohlášení " . ($signed ? 'ano' : 'ne'),
            );
        }
        self::assertGreaterThan(self::CASES * 0.8, $compared);
    }

    public function testSocialAndHealthInsuranceMatchIndependentCalculation(): void
    {
        $social = new Social\SocialInsuranceMonthCalculator($this->rulesets);
        $health = new Health\HealthInsuranceMonthCalculator($this->rulesets);
        $kinds = [
            [Social\SocialEmploymentKind::Employment, Health\HealthEmploymentKind::Employment],
            [Social\SocialEmploymentKind::Dpc, Health\HealthEmploymentKind::Dpc],
            [Social\SocialEmploymentKind::Dpp, Health\HealthEmploymentKind::Dpp],
            [Social\SocialEmploymentKind::CorporateBody, Health\HealthEmploymentKind::CorporateBody],
        ];
        $compared = 0;
        for ($case = 0; $case < self::CASES; $case++) {
            [$year, $law] = self::year();
            $month = mt_rand(2, 12);
            $days = (int) date('t', mktime(0, 0, 0, $month, 1, $year));
            $date = sprintf('%d-%02d-%02d', $year, $month, $days);
            $kind = mt_rand(0, 3);
            $amount = self::amount([$law['dpp_limit'], $law['small_scale'], $law['minimum_wage']], 30000000);
            $maximum = $law['social_maximum'] * 100;
            $yearToDate = mt_rand(0, 4) === 0 ? $maximum - mt_rand(0, 20000000) : 0;
            $pensioner = mt_rand(0, 3) === 0;
            $risk = $kind === 0 && mt_rand(0, 3) === 0;
            $limit = ($kind === 2 ? $law['dpp_limit'] : $law['small_scale']) * 100;

            $result = $social->calculate(new Social\SocialInsuranceMonthInput($date, [new Social\SocialPersonMonthInput(
                'p',
                Social\SocialJurisdictionEvidence::CzechRegimeVerified,
                $yearToDate,
                [new Social\SocialInsuranceRelationshipInput(
                    'r',
                    $kinds[$kind][0],
                    $kind === 0 ? 4500000 : null,
                    true,
                    Social\SocialIncomeAttribution::CurrentEmploymentMonth,
                    [new Social\SocialAssessmentComponent('mzda', $amount, Social\SocialComponentTreatment::Included, Social\SocialComponentTreatment::Included)],
                    employerRateCategory: $risk ? Social\SocialEmployerRateCategory::from('risk_employment') : Social\SocialEmployerRateCategory::Ordinary,
                    employerRateCategoryEvidenceReference: $risk ? 'e' : null,
                )],
                $pensioner ? Social\SocialDiscountEvidence::Verified : Social\SocialDiscountEvidence::NotClaimed,
                null,
                $pensioner ? 'e' : null,
            )]));
            if ($result->status === Social\SocialCalculationStatus::Calculated) {
                $compared++;
                $base = $kind === 0 || $amount >= $limit ? min(self::ceilTo($amount, 100), max(0, $maximum - $yearToDate)) : 0;
                self::assertSame(
                    [
                        self::ceilTo($base * 71 / 1000, 100) - ($pensioner ? self::ceilTo($base * 65 / 1000, 100) : 0),
                        self::ceilTo($base * ($risk ? $law['risk_rate'] : 248) / 1000, 100),
                    ],
                    [$result->employeeContributionMinorUnits, $result->employerContributionBeforeDiscountMinorUnits],
                    "sociální, {$date}, případ {$case}, základ {$amount}",
                );
            }

            $firstDay = mt_rand(0, 2) > 0 ? 1 : mt_rand(1, $days);
            $result = $health->calculate(new Health\HealthInsuranceMonthInput($date, [new Health\HealthPersonMonthInput(
                'p',
                Health\HealthJurisdictionEvidence::CzechRegimeVerified,
                null,
                Health\HealthInsurerSnapshotStatus::Verified,
                '111',
                'e',
                [new Health\HealthInsuranceRelationshipInput(
                    'r',
                    $kinds[$kind][1],
                    sprintf('%d-%02d-%02d', $year, $month, $firstDay),
                    null,
                    Health\HealthIncomeAttribution::CurrentEmploymentMonth,
                    [new Health\HealthAssessmentComponent('mzda', $amount, Health\HealthComponentTreatment::Included, Health\HealthComponentTreatment::Included)],
                )],
                [],
                [],
                Health\HealthMinimumTopUpResponsibility::Employee,
            )]));
            if ($result->status === Health\HealthCalculationStatus::Calculated) {
                $minimum = self::ceilDiv($law['minimum_wage'] * 100 * ($days - $firstDay + 1), $days);
                $insured = in_array($kind, [0, 3], true) || $amount >= $limit;
                $fromIncome = $insured ? self::ceilTo($amount * 135 / 1000, 100) : 0;
                $total = $insured ? self::ceilTo(max($amount, $minimum) * 135 / 1000, 100) : 0;
                $third = self::ceilDiv($fromIncome, 300) * 100;
                self::assertSame(
                    [$third + $total - $fromIncome, $fromIncome - $third],
                    [$result->employeeContributionMinorUnits, $result->employerContributionMinorUnits],
                    "zdravotní, {$date} od {$firstDay}., případ {$case}, základ {$amount}",
                );
            }
        }
        self::assertGreaterThan(self::CASES * 0.8, $compared);
    }

    public function testAnnualSettlementMatchesIndependentCalculation(): void
    {
        $calculator = new AnnualTaxSettlementCalculator();
        $compared = 0;
        for ($case = 0; $case < self::CASES; $case++) {
            [$year, $law] = self::year();
            $rates = AnnualTaxRates::forRuleset($this->rulesets->forDate(PayrollRulesetDomain::IncomeTax, "{$year}-12-01"));
            $threshold = $law['tax_threshold_year'] * 100;
            $minimumIncome = $law['minimum_wage'] * 600;
            $income = match (mt_rand(0, 3)) {
                0 => $threshold + mt_rand(-2000000, 2000000),
                1 => $minimumIncome + mt_rand(-3, 3) * 100,
                2 => mt_rand(0, 60000000),
                default => mt_rand(0, 300000000),
            };
            $advances = intdiv(mt_rand(0, max(1, intdiv($income, 6))), 100) * 100;
            $paidBonus = mt_rand(0, 2) === 0 ? mt_rand(0, 40) * 100000 : 0;
            $credits = [new AnnualSettlementCreditMonths(TaxCreditKind::Taxpayer, mt_rand(1, 12))];
            $credit = self::TAXPAYER * 12;
            if ($law['student_month'] > 0 && mt_rand(0, 1) === 1) {
                $credits[] = new AnnualSettlementCreditMonths(TaxCreditKind::Student, $months = mt_rand(1, 12));
                $credit += $law['student_month'] * 100 * $months;
            }
            if (mt_rand(0, 3) === 0) {
                $credits[] = new AnnualSettlementCreditMonths(TaxCreditKind::DisabilityBasic, $months = mt_rand(1, 12));
                $credit += self::DISABILITY_BASIC * $months;
            }
            $children = [];
            $childClaim = 0;
            for ($order = 1, $count = mt_rand(0, 4); $order <= $count; $order++) {
                $months = mt_rand(1, 12);
                $disabledMonths = mt_rand(0, 4) > 0 ? 0 : mt_rand(0, $months);
                $children[] = new AnnualSettlementChildMonths("c{$order}", $order, $months, $disabledMonths);
                $childClaim += self::CHILDREN[min(3, $order) - 1] * ($months + $disabledMonths);
            }
            $claims = [];
            $donation = mt_rand(0, 2) === 0 ? mt_rand(1, 30) * mt_rand(1, 200) * 10000 : 0;
            $savings = mt_rand(0, 2) === 0 ? mt_rand(1, 80) * 100000 : 0;
            $interest = mt_rand(0, 2) === 0 ? mt_rand(1, 250) * 100000 : 0;
            $interestMonths = mt_rand(1, 4095);
            foreach ([[AnnualNonTaxableKind::Donation, $donation], [AnnualNonTaxableKind::LifeInsurance, $savings], [AnnualNonTaxableKind::HousingInterest, $interest]] as [$kind, $amount]) {
                if ($amount > 0) {
                    $claims[] = new AnnualNonTaxableClaim(
                        $kind->value,
                        $kind,
                        $amount,
                        monthsMask: $kind === AnnualNonTaxableKind::HousingInterest ? $interestMonths : null,
                        evidenceStatus: TaxEvidenceStatus::Verified,
                        evidenceReference: 'e',
                        counterpartyName: 'x',
                    );
                }
            }
            $result = $calculator->calculate(
                new AnnualSettlementInput($year, 12, $income, $advances, 0, 0, $paidBonus, $income, 0, 0, $credits, $children, [], $claims),
                $rates,
            );
            if (!$result->performed) {
                continue;
            }
            $compared++;

            $deduction = min($savings, 4800000)
                + min($interest, intdiv(15000000 * substr_count(decbin($interestMonths), '1'), 12));
            if ($donation * 50 > $income || $donation >= 100000) {
                $deduction += min($donation, intdiv(intdiv($income * $law['donation_percent'], 100), 100) * 100);
            }
            $base = intdiv($income - min($deduction, $income), 10000) * 10000;
            $tax = self::ceilTo((min($base, $threshold) * 15 + max(0, $base - $threshold) * 23) / 100, 100);
            $afterCredits = max(0, $tax - $credit);
            $finalTax = max(0, $afterCredits - $childClaim);
            $bonus = max(0, $childClaim - $afterCredits);
            $entitled = $income >= $minimumIncome;
            if (!$entitled || $bonus < 10000) {
                $bonus = 0;
            }
            $difference = $advances - $finalTax + ($entitled ? $bonus - $paidBonus : 0);

            self::assertSame(
                [$finalTax, $bonus, $difference, $difference > 5000 ? $difference : 0],
                [$result->taxAfterAllCreditsMinorUnits, $result->annualTaxBonusMinorUnits, $result->settlementDifferenceMinorUnits, $result->payableMinorUnits],
                "roční zúčtování {$year}, případ {$case}, příjem {$income}",
            );
        }
        self::assertGreaterThan(self::CASES * 0.5, $compared);
    }

    /** § 192 ZP: hranice i sazba podle roku směny, zaokrouhlení za každý měsíc zvlášť. */
    public function testSicknessCompensationAcrossNewYearMatchesIndependentCalculation(): void
    {
        $calculator = new SicknessCompensationCalculator($this->rulesets);
        $crossed = 0;
        for ($case = 0; $case < self::CASES; $case++) {
            $average = mt_rand(13440, 200000);
            $onset = new \DateTimeImmutable('2026-12-' . mt_rand(10, 31));
            $segments = $months = [];
            for ($day = 0; $day < 14; $day++) {
                $date = $onset->modify("+{$day} days");
                if ((int) $date->format('N') > 5 || mt_rand(0, 9) === 0) {
                    continue;
                }
                $minutes = mt_rand(1, 16) * 30;
                $segments[] = ['shift_id' => null, 'local_date' => $date->format('Y-m-d'), 'planned_minutes' => 480, 'eligible_minutes' => $minutes];
                [$first, $second, $third] = self::LAW[(int) $date->format('Y')]['hourly_bounds'];
                $reduced = min($average, $first) * 90
                    + max(0, min($average, $second) - $first) * 60
                    + max(0, min($average, $third) - $second) * 30;
                $months[$date->format('Y-m')] = ($months[$date->format('Y-m')] ?? 0) + $reduced * 60 * $minutes;
            }
            if ($segments === []) {
                continue;
            }
            $crossed += count($months) > 1 ? 1 : 0;
            $expected = array_sum(array_map(static fn (int $sum): int => self::ceilDiv($sum, 60000000) * 100, $months));

            self::assertSame(
                $expected,
                $calculator->calculate($onset->format('Y-m-d'), $average, $segments)->compensationMinor,
                "náhrada při DPN od {$onset->format('Y-m-d')}, případ {$case}, průměr {$average}",
            );
        }
        self::assertGreaterThan(self::CASES * 0.3, $crossed);
    }

    /**
     * § 278 až 280 o. s. ř. a § 1 až 4 NV 595/2006 Sb. Rozhoduje rok výplaty, ne měsíc mzdy.
     * Část nad hranicí se bere z nezaokrouhleného zbytku, stejně jako v metodice MPSV.
     */
    public function testGarnishmentMatchesIndependentCalculation(): void
    {
        $calculator = new Garnishment\GarnishmentCalculator($this->rulesets);
        $years = array_keys(self::LAW);
        for ($case = 0; $case < self::CASES; $case++) {
            $year = $years[array_rand($years)];
            $law = self::LAW[$year];
            $people = mt_rand(0, 5);
            $spouse = mt_rand(0, 1) === 1;
            // Základ × podíl × (4 + osoby) / 4, nahoru na celé koruny až z výsledku.
            $numerator = $law['garnishment_base'] * $law['garnishment_share'] * (4 + $people + ($spouse ? 1 : 0));
            $protected = intdiv($numerator + 40000 - 1, 40000) * 100;
            $limit = intdiv($law['garnishment_base'] * $law['garnishment_free_above'], 10);
            $net = match (mt_rand(0, 3)) {
                0 => mt_rand(0, 9000000),
                1 => max(0, $protected + mt_rand(-500, 500)),
                2 => $protected + $limit + mt_rand(-500, 500),
                default => mt_rand(0, 90000) * 100,
            };
            $rest = max(0, $net - $protected);
            $third = intdiv(min($rest, $limit), 300) * 100;
            $free = max(0, $rest - $limit);

            $priorityDebt = mt_rand(0, 2) === 0 ? 0 : mt_rand(1, 6000000);
            $otherDebt = $priorityDebt === 0 || mt_rand(0, 1) === 1 ? mt_rand(1, 6000000) : 0;
            $priorityFirst = mt_rand(0, 1) === 1;

            // § 279 odst. 3: část nad hranicí doplní druhou třetinu, jen kolik přednostní pohledávka potřebuje.
            $priorityPaid = min($priorityDebt, $third + $free);
            $firstPool = $third + $free - max(0, $priorityPaid - $third);
            $candidates = array_unique([min(5000, $firstPool), ...range(intdiv(min(5000, $firstPool), 100) * 100, 0, -100)]);
            $prioritySecond = $priorityPaid;
            foreach ($candidates as $fee) {
                // § 279 odst. 1 o. s. ř.: náhrada plátce se bere před ostatními z první třetiny.
                $left = $firstPool - $fee;
                $priorityPaid = $prioritySecond;
                $otherPaid = 0;
                // § 280 odst. 1: zbytek přednostní pohledávky soutěží v první třetině podle pořadí.
                foreach ($priorityFirst ? ['priority', 'other'] : ['other', 'priority'] as $claim) {
                    $paid = min($left, $claim === 'priority' ? $priorityDebt - $priorityPaid : $otherDebt);
                    $left -= $paid;
                    $claim === 'priority' ? $priorityPaid += $paid : $otherPaid += $paid;
                }
                // § 4d a 4e vyhlášky 485/2000 Sb.: 50 Kč měsíčně, nejvýše třetina sražené částky na celé koruny nahoru.
                $creditors = $priorityPaid + $otherPaid;
                if ($fee === 0 || ($creditors > 0 && $fee <= intdiv($creditors + $fee + 299, 300) * 100)) {
                    break;
                }
            }

            $claims = [];
            foreach (['priority' => $priorityDebt, 'other' => $otherDebt] as $id => $debt) {
                if ($debt === 0) {
                    continue;
                }
                $claims[] = new Garnishment\DeductionClaim(
                    $id,
                    Garnishment\DeductionLegalBasis::Statutory,
                    $id === 'priority' ? Garnishment\ClaimCategory::OtherPriority : Garnishment\ClaimCategory::NonPriority,
                    $debt,
                    ($id === 'priority') === $priorityFirst ? '2026-01-01' : '2026-02-01',
                    legalTitleVerified: true,
                    orderOrNoticeDelivered: true,
                    orderIssuedOn: '2025-06-01',
                    priorityClassificationVerified: true,
                    dueMonetaryClaimVerified: true,
                    enforcementOrderId: $id,
                );
            }
            // Mzda za prosinec vyplacená v lednu patří do nového roku.
            $month = mt_rand(1, 12);
            $period = $month === 1 ? ($year - 1) . '-12' : sprintf('%d-%02d', $year, $month - 1);
            $result = $calculator->calculate(new Garnishment\GarnishmentInput(
                $period,
                sprintf('%d-%02d-12', $year, $month),
                (new Garnishment\GarnishableIncomeResolver())->resolve([
                    new Garnishment\GarnishableIncomeItem('net', Garnishment\GarnishableIncomeKind::Wage, $net, 'payer'),
                ], evidenceComplete: true),
                $claims,
                $people,
                true,
                $spouse,
                true,
                Garnishment\PensionEvidence::None,
                false,
                null,
                Garnishment\InsolvencyInstruction::none(),
                false,
                true,
                Garnishment\SpousePensionEvidence::Documented,
            ));

            $context = json_encode(compact('year', 'net', 'people', 'spouse', 'priorityDebt', 'otherDebt', 'priorityFirst'));
            self::assertSame(Garnishment\GarnishmentStatus::Supported, $result->status, $context . implode(',', $result->issues));
            $paid = ['priority' => 0, 'other' => 0];
            foreach ($result->allocations as $allocation) {
                $paid[$allocation->claimId] = $allocation->firstPoolMinorUnits + $allocation->secondPoolMinorUnits;
            }
            self::assertSame(
                [$protected, $third, $free, $fee, $priorityPaid, $otherPaid, $net - $fee - $priorityPaid - $otherPaid],
                [$result->protectedAmountMinorUnits, $result->thirdMinorUnits, $result->fullyAttachableExcessMinorUnits,
                    $result->employerFlatFeeMinorUnits, $paid['priority'], $paid['other'], $result->employeePaymentMinorUnits],
                (string) $context,
            );
        }
    }

    /** § 213 a § 216 odst. 2 až 4 ZP. */
    public function testLeaveEntitlementMatchesIndependentCalculation(): void
    {
        $calculator = new LeaveEntitlementCalculator($this->rulesets);
        $limited = ['dpn' => true, 'quarantine' => true, 'parental' => true, 'unpaid_leave' => true];
        $types = ['dpn', 'quarantine', 'parental', 'unpaid_leave', 'ppm', 'ocr', 'paternity'];
        $overYear = 0;
        for ($case = 0; $case < self::CASES; $case++) {
            $weekly = [2400, 2250, 1200, 1800, 1125][mt_rand(0, 4)];
            $worked = mt_rand(0, 60 * $weekly);
            $absences = [];
            $free = $capped = 0;
            for ($index = mt_rand(0, 5); $index > 0; $index--) {
                $type = $types[mt_rand(0, 6)];
                $minutes = mt_rand(0, 30 * $weekly);
                $absences[] = ['type' => $type, 'minutes' => $minutes];
                if (isset($limited[$type])) {
                    $capped += $minutes;
                } else {
                    $free += $minutes;
                }
            }
            $expected = $worked + $free + ($worked + $free >= 12 * $weekly ? min($capped, 20 * $weekly) : 0);
            $credited = $worked + array_sum(array_column(LeaveAbsenceCreditLimiter::apply($absences, $worked, $weekly), 'minutes'));
            self::assertSame($expected, $credited, "započtená doba, případ {$case}");

            $multiples = intdiv($credited, $weekly);
            if ($multiples < 4) {
                continue;
            }
            $overYear += $multiples > 52 ? 1 : 0;
            $weeks = mt_rand(4, 6);
            self::assertSame(
                self::ceilDiv($weekly * $weeks * $multiples, 60 * 52) * 60,
                $calculator->calculate(
                    (2026 + $case % 2) . '-01-01',
                    'employment',
                    $weekly,
                    $weeks,
                    365,
                    $credited,
                    'x',
                )->entitlementMinutes,
                "nárok na dovolenou, případ {$case}, násobků {$multiples}",
            );
        }
        self::assertGreaterThan(50, $overYear);
    }

    /** @return array{int,array<string,mixed>} */
    private static function year(): array
    {
        $year = array_rand(self::LAW);

        return [$year, self::LAW[$year]];
    }

    /** @param list<int> $edges hranice v Kč; polovina případů padne do jejich okolí */
    private static function amount(array $edges, int $maximum): int
    {
        return match (mt_rand(0, 3)) {
            0, 1 => max(1, $edges[mt_rand(0, count($edges) - 1)] * 100 + mt_rand(-2, 2) * [1, 50, 100][mt_rand(0, 2)]),
            2 => mt_rand(1, intdiv($maximum, 10)),
            default => mt_rand(1, $maximum),
        };
    }

    private static function ceilDiv(int $value, int $divisor): int
    {
        return intdiv($value + $divisor - 1, $divisor);
    }

    /** Zaokrouhlí nahoru na násobek; zlomky haléře vznikají jen dělením tisícem. */
    private static function ceilTo(int|float $value, int $multiple): int
    {
        return self::ceilDiv((int) ceil(round($value, 4)), $multiple) * $multiple;
    }
}
