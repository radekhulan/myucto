<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Ruleset;

/**
 * Dodaná legislativní sada pro rok 2027 — immutable ročník vedle
 * {@see CzechPayrollRulesets2026}, skládaný v {@see CzechPayrollRulesets}.
 *
 * ── Co ročník pokrývá ───────────────────────────────────────────────────────
 * Základní mzdové parametry ověřené k 28. 10. 2026:
 *
 *  • minimální mzda 24 900 Kč a 148,30 Kč za hodinu — nař. vlády č. 164/2026 Sb.
 *    (koeficient 0,446) a sdělení MPSV č. 171/2026 Sb.,
 *  • průměrná mzda 51 663 Kč — § 23b odst. 4 z. č. 589/1992 Sb. ze vstupů nař.
 *    vlády č. 177/2026 Sb. (48 900 Kč × 1,0565 = 51 662,85 → nahoru na koruny);
 *    samo číslo nařízení neobsahuje, je to výpočet, který potvrzují všechna
 *    z něj odvozená vyhlášená čísla (12 500 / 5 000 Kč),
 *  • rozhodný příjem 5 000 Kč — sdělení MPSV č. 186/2026 Sb.,
 *  • rozhodná částka u DPP 12 500 Kč — sdělení MPSV č. 184/2026 Sb.,
 *  • redukční hranice 1 723 / 2 584 / 5 167 Kč — sdělení MPSV č. 185/2026 Sb.,
 *  • sleva na studenta 4 020 Kč ročně — § 35bc ZDP ve znění zák. č. 180/2026 Sb.,
 *  • sazba zaměstnavatele u rizikového zaměstnání 28,8 % — § 7 odst. 1 písm. c)
 *    bod 3 z. č. 589/1992 Sb.
 *
 * Ostatní parametry jsou zákonná čísla, která se proti roku 2026 nemění (sazby
 * pojistného a daně, slevy podle § 35ba, zvýhodnění na děti, lhůty a podíly
 * podle zákoníku práce). Nesou se proto se stejnou hodnotou — jejich nezměněné
 * znění k 1. 1. 2027 ověřila tatáž rešerše.
 *
 * Od 1. 1. 2027 platí pro tuzemské cesty a příspěvek na stravování vyhláška
 * č. 301/2026 Sb. a pro exekuční srážky nařízení vlády č. 297/2026 Sb.
 * Pro JMHZ sada obsahuje lhůty, zatím chybí číselníky a podání.
 *
 * `benefit_exemption.non_cash_leisure.yearly` nese od 1. 1. 2027 hodnotu
 * `unlimited`: zák. č. 180/2026 Sb. zrušil u § 6 odst. 9 písm. d) bodu 2 ZDP
 * společný limit poloviny průměrné mzdy, rekreace a zájezd mají vlastní koš
 * 20 000 Kč podle bodu 3.
 *
 * ── Co zůstává podle roku 2026 a mění se samostatně ─────────────────────────
 * Zrušení srážkové daně podle § 6 odst. 4 ZDP (zák. č. 360/2025 Sb.) je změna
 * ALGORITMU, ne hodnot: od 1. 1. 2027 jde o samostatný základ zálohy se
 * zaokrouhlením nahoru. Tahle sada nese aktuální rozhodné částky (12 500 / 5 000
 * Kč), sazbu 15 % a algoritmus nemění.
 */
final class CzechPayrollRulesets2027
{
    public const RETRIEVED_ON = '2026-10-28';

    private const PUBLICATION_REVIEW_ON = '2026-12-27';

    public static function provider(): PayrollRulesetProvider
    {
        $technicalReview = new RulesetTechnicalReview(
            'myucto/payroll-ruleset-source-check',
            self::RETRIEVED_ON,
            'Manifest oficiálních zdrojů ve Sbírce zákonů, kontrola přesných hodnot a testy bajtové '
            . 'stability — technická kontrola, ne odborné ani právní schválení.',
        );

        $publicationReview = new RulesetTechnicalReview(
            $technicalReview->checkedBy,
            self::PUBLICATION_REVIEW_ON,
            $technicalReview->evidence,
        );

        return new PayrollRulesetProvider([
            self::incomeTax($publicationReview),
            self::travelAllowances($publicationReview),
            self::enforcementDeductions($publicationReview),
            self::socialInsurance($technicalReview),
            self::healthInsurance($technicalReview),
            self::employmentThresholds($technicalReview),
            self::compensationAverages($technicalReview),
            self::jmhzDeadlines($technicalReview),
        ]);
    }

    /**
     * Lhůta měsíčního hlášení za vykazovaná období roku 2027: § 7 odst. 1
     * zákona č. 323/2025 Sb. („ve lhůtě od prvního do dvacátého dne
     * kalendářního měsíce bezprostředně následujícího"). Je to trvalé
     * pravidlo zákona; přechodné okno § 34 odst. 1 platilo jen pro leden až
     * březen 2026 a jiné přechodné ustanovení pro rok 2027 zákon nemá.
     * Tvar parametrů je stejný jako u ročníku 2026 (JmhzDeadlinePolicy).
     */
    private static function jmhzDeadlines(RulesetTechnicalReview $technicalReview): PayrollRulesetVersion
    {
        return self::version(
            'cz-jmhz-deadlines-2027.regular.v1',
            PayrollRulesetDomain::Deadlines,
            PayrollRulesetCapability::Supported,
            [self::jmhzAct2027()],
            [
                // Posun konce lhůty ze soboty, neděle nebo svátku na nejbližší pracovní den:
                // obecné pravidlo počítání lhůt, § 40 odst. 1 písm. c) zák. č. 500/2004 Sb.
                // (správní řád), zákon č. 323/2025 Sb. vlastní pravidlo nemá. Klíče
                // calendar_basis a due_shift jsou tvar tohoto pravidla v aplikaci (ověřeno 2026-12-20).
                'jmhz.deadline.calendar_basis' => PayrollRuleValue::text('business_days'),
                // § 14 zák. č. 323/2025 Sb. ve znění od 1. 1. 2027: opravné hlášení lze podat
                // do 10 let. Zvláštní okno § 34 platí jen pro leden až březen 2026; storno
                // v okně lhůty je jinak volba aplikace, ne zákonná hodnota (ověřeno 2026-12-20).
                'jmhz.deadline.cancellation_allowed' => PayrollRuleValue::boolean(true),
                // § 7 odst. 1 zák. č. 323/2025 Sb. ve znění od 1. 1. 2027: „od prvního do dvacátého
                // dne kalendářního měsíce bezprostředně následujícího" (due_day, earliest_day,
                // month_offset, rule) (ověřeno 2026-12-20).
                'jmhz.deadline.due_day' => PayrollRuleValue::integer(20),
                'jmhz.deadline.due_shift' => PayrollRuleValue::text('next_czech_working_day'),
                'jmhz.deadline.earliest_day' => PayrollRuleValue::integer(1),
                'jmhz.deadline.month_offset' => PayrollRuleValue::integer(1),
                'jmhz.deadline.rule' => PayrollRuleValue::text('following_month_day_window'),
            ],
            $technicalReview,
        );
    }

    private static function jmhzAct2027(): RulesetSource
    {
        return new RulesetSource(
            'zakonyprolidi-jmhz-act-2027',
            'Zákon č. 323/2025 Sb., o jednotném měsíčním hlášení zaměstnavatele, § 7 odst. 1',
            'https://www.zakonyprolidi.cz/cs/2025-323',
            self::RETRIEVED_ON,
        );
    }

    private static function travelDecree(): RulesetSource
    {
        return new RulesetSource(
            'sb-2026-301',
            'Vyhláška č. 301/2026 Sb., § 1 až 4, cestovní náhrady a stravné od 1. 1. 2027',
            'https://www.zakonyprolidi.cz/cs/2026-301',
            self::PUBLICATION_REVIEW_ON,
        );
    }

    private static function travelAllowances(RulesetTechnicalReview $technicalReview): PayrollRulesetVersion
    {
        return self::version(
            'cz-payroll-2027.travel-allowances.v1',
            PayrollRulesetDomain::TravelAllowances,
            PayrollRulesetCapability::Supported,
            [
                self::travelDecree(),
                new RulesetSource(
                    'sb-2006-262',
                    'Zákoník práce č. 262/2006 Sb., § 157 až 163 a § 176',
                    'https://www.zakonyprolidi.cz/cs/2006-262',
                    self::PUBLICATION_REVIEW_ON,
                ),
            ],
            [
                'foreign_travel' => PayrollRuleValue::manualReview(
                    'Zahraniční pracovní cesty (zahraniční stravné, kapesné, přepočet měn) tenhle '
                    . 'ruleset neřeší a vyúčtují se ručně podle vyhlášky pro daný stát.',
                ),
                'fuel.average_price.diesel_per_litre' => PayrollRuleValue::moneyMinor(4_490),
                'fuel.average_price.electricity_per_kwh' => PayrollRuleValue::moneyMinor(650),
                'fuel.average_price.petrol_95_per_litre' => PayrollRuleValue::moneyMinor(3_970),
                'fuel.average_price.petrol_98_per_litre' => PayrollRuleValue::moneyMinor(4_330),
                'meal_allowance.band_1.free_meal_reduction_rate' => PayrollRuleValue::rate('0.70'),
                'meal_allowance.band_1.minimum' => PayrollRuleValue::moneyMinor(16_200),
                'meal_allowance.band_1.tax_exempt_maximum' => PayrollRuleValue::moneyMinor(19_200),
                'meal_allowance.band_1.to_minutes' => PayrollRuleValue::integer(720),
                'meal_allowance.band_2.free_meal_reduction_rate' => PayrollRuleValue::rate('0.35'),
                'meal_allowance.band_2.minimum' => PayrollRuleValue::moneyMinor(24_500),
                'meal_allowance.band_2.tax_exempt_maximum' => PayrollRuleValue::moneyMinor(29_600),
                'meal_allowance.band_2.to_minutes' => PayrollRuleValue::integer(1_080),
                'meal_allowance.band_3.free_meal_reduction_rate' => PayrollRuleValue::rate('0.25'),
                'meal_allowance.band_3.minimum' => PayrollRuleValue::moneyMinor(38_500),
                'meal_allowance.band_3.tax_exempt_maximum' => PayrollRuleValue::moneyMinor(46_000),
                'meal_allowance.from_minutes' => PayrollRuleValue::integer(300),
                'meal_allowance.two_day_merge_rule' => PayrollRuleValue::text(
                    'merge-two-calendar-days-when-more-favourable',
                ),
                'rounding.entitlement' => PayrollRuleValue::text('ceil-to-1-czk'),
                'vehicle.basic_compensation.car_per_km' => PayrollRuleValue::moneyMinor(600),
                'vehicle.basic_compensation.single_track_per_km' => PayrollRuleValue::moneyMinor(160),
            ],
            $technicalReview,
        );
    }

    private static function enforcementDeductions(RulesetTechnicalReview $technicalReview): PayrollRulesetVersion
    {
        return self::version(
            'cz-payroll-2027.enforcement-deductions.v1',
            PayrollRulesetDomain::EnforcementDeductions,
            PayrollRulesetCapability::Supported,
            [
                new RulesetSource(
                    'sb-2026-297',
                    'Nařízení vlády č. 297/2026 Sb., čl. I až III, podíl 90 % a dvojnásobek základu',
                    'https://www.zakonyprolidi.cz/cs/2026-297',
                    self::PUBLICATION_REVIEW_ON,
                ),
                new RulesetSource(
                    'sb-2006-595',
                    'Nařízení vlády č. 595/2006 Sb., § 1 až 4, výpočet a zaokrouhlení nezabavitelné částky',
                    'https://www.zakonyprolidi.cz/cs/2006-595',
                    self::PUBLICATION_REVIEW_ON,
                ),
                new RulesetSource(
                    'sb-2006-110',
                    'Zákon č. 110/2006 Sb., § 2, životní minimum jednotlivce',
                    'https://www.zakonyprolidi.cz/cs/2006-110',
                    self::PUBLICATION_REVIEW_ON,
                ),
                new RulesetSource(
                    'sb-2025-151',
                    'Zákon č. 151/2025 Sb., § 28 a § 32, normativní nájemné a energetický paušál',
                    'https://www.zakonyprolidi.cz/cs/2025-151',
                    self::PUBLICATION_REVIEW_ON,
                ),
                new RulesetSource(
                    'sb-2026-284',
                    'Sdělení MPSV č. 284/2026 Sb., normativní nájemné pro rok 2027',
                    'https://www.zakonyprolidi.cz/cs/2026-284',
                    self::PUBLICATION_REVIEW_ON,
                ),
                new RulesetSource(
                    'sb-1963-99',
                    'Občanský soudní řád č. 99/1963 Sb., § 278 až 280, srážky ze mzdy',
                    'https://www.zakonyprolidi.cz/cs/1963-99',
                    self::PUBLICATION_REVIEW_ON,
                ),
                new RulesetSource(
                    'sb-2000-485',
                    'Vyhláška č. 485/2000 Sb., paušální náhrada nákladů plátce mzdy',
                    'https://www.zakonyprolidi.cz/cs/2000-485',
                    self::PUBLICATION_REVIEW_ON,
                ),
                new RulesetSource(
                    'msp-2027',
                    'Ministerstvo spravedlnosti, průměr normativního nájemného k 1. 1. 2027',
                    'https://msp.gov.cz/web/msp/nezabaviteln%C3%A1-%C4%8D%C3%A1stka',
                    self::PUBLICATION_REVIEW_ON,
                ),
            ],
            [
                'debtor_share.denominator' => PayrollRuleValue::integer(100),
                'debtor_share.numerator' => PayrollRuleValue::integer(90),
                'dependant_share.denominator' => PayrollRuleValue::integer(4),
                'dependant_share.numerator' => PayrollRuleValue::integer(1),
                'employer_flat_fee.maximum.monthly' => PayrollRuleValue::moneyMinor(5_000),
                'employer_flat_fee.order_effective_from' => PayrollRuleValue::text('2022-01-01'),
                'energy_flat.monthly' => PayrollRuleValue::moneyMinor(230_000),
                'four_enforcement_rule.pension_exception_limit' =>
                    PayrollRuleValue::moneyMinor(108_900),
                'fully_attachable.factor_denominator' => PayrollRuleValue::integer(1),
                'fully_attachable.factor_numerator' => PayrollRuleValue::integer(2),
                'fully_attachable.threshold.monthly' => PayrollRuleValue::moneyMinor(3_284_064),
                'life_minimum.monthly' => PayrollRuleValue::moneyMinor(550_000),
                'normative_rent.monthly' => PayrollRuleValue::moneyMinor(862_032),
                'protected_amount.calculation_base.monthly' =>
                    PayrollRuleValue::moneyMinor(1_642_032),
                'protected_amount.debtor_base.monthly' => PayrollRuleValue::moneyMinor(1_477_829),
                'rounding.proportional_allocation' =>
                    PayrollRuleValue::text('floor_minor_units_then_largest_remainder'),
                'rounding.protected_total' => PayrollRuleValue::text('ceil_to_whole_czk_from_unrounded_share'),
                'rounding.thirds_base' =>
                    PayrollRuleValue::text('floor_to_whole_czk_divisible_by_three'),
            ],
            $technicalReview,
        );
    }

    private static function incomeTax(RulesetTechnicalReview $technicalReview): PayrollRulesetVersion
    {
        return self::version(
            'cz-payroll-2027.income-tax.v1',
            PayrollRulesetDomain::IncomeTax,
            PayrollRulesetCapability::Supported,
            [self::incomeTaxAct2027(), self::incomeTaxAmendment2027(), self::averageWage2027(), self::minimumWage2027(), self::travelDecree()],
            [
                // § 38h odst. 2 ZDP ve znění od 1. 1. 2027: sazba zálohy 15 % a 23 % (ověřeno 2026-12-20).
                'advance.high_rate' => PayrollRuleValue::rate('0.23'),
                // § 38h odst. 2 ZDP: trojnásobek průměrné mzdy, 3 × 51 663 Kč.
                'advance.high_threshold.monthly' => PayrollRuleValue::moneyMinor(15_498_900),
                'advance.low_rate' => PayrollRuleValue::rate('0.15'),
                // § 38h odst. 1 věta poslední ZDP ve znění od 1. 1. 2027: základ do 100 Kč
                // na koruny nahoru, nad 100 Kč na stokoruny nahoru; § 38h odst. 3: záloha
                // na koruny nahoru (ověřeno 2026-12-20).
                'advance.rounding.base_above_100_czk' => PayrollRuleValue::text('ceil-to-100-czk'),
                'advance.rounding.base_up_to_100_czk' => PayrollRuleValue::text('ceil-to-1-czk'),
                'advance.rounding.result' => PayrollRuleValue::text('ceil-to-1-czk'),
                // § 6 odst. 9 písm. b) ZDP ve znění od 1. 1. 2027: práce „alespoň 3 hodiny"
                // za směnu (ověřeno 2026-12-20).
                'benefit_exemption.meal.minimum_work_minutes' => PayrollRuleValue::integer(180),
                'benefit_exemption.meal.per_shift' => PayrollRuleValue::moneyMinor(13_440),
                // § 6 odst. 9 písm. b) ZDP ve znění od 1. 1. 2027: další příspěvek, je-li
                // směna s přestávkou „delší než 11 hodin" (směny), resp. práce „alespoň
                // 11 hodin" během dne (bez rozvrhu směn); obojí do 70 % horní hranice
                // stravného 5 až 12 hodin (ověřeno 2026-12-20).
                'benefit_exemption.meal.second_contribution_day_minutes' =>
                    PayrollRuleValue::integer(660),
                'benefit_exemption.meal.second_contribution_shift_minutes' =>
                    PayrollRuleValue::integer(660),
                'benefit_exemption.meal.shift_rate' => PayrollRuleValue::rate('0.70'),
                // § 6 odst. 9 písm. d) bod 1 ZDP: průměrná mzda 51 663 Kč.
                'benefit_exemption.non_cash_health.yearly' => PayrollRuleValue::moneyMinor(5_166_300),
                // § 6 odst. 9 písm. d) bod 2 ZDP ve znění zák. č. 180/2026 Sb.: věta
                // „v úhrnu do výše poloviny průměrné mzdy" vypadla, plnění jsou
                // osvobozena bez číselného limitu. Rekreace a zájezd mají vlastní
                // koš podle bodu 3 (benefit_exemption.recreation.yearly). Hodnota
                // musí souhlasit s PayrollBenefitExemptionBasket::isUnlimited(),
                // hlídá to CzechPayrollRulesets2027Test.
                'benefit_exemption.non_cash_leisure.yearly' => PayrollRuleValue::text('unlimited'),
                // § 6 odst. 9 písm. m) ZDP ve znění od 1. 1. 2027: příspěvek na produkty
                // spoření na stáří a pojištění dlouhodobé péče do 50 000 Kč ročně (ověřeno 2026-12-20).
                'benefit_exemption.old_age_savings.yearly' => PayrollRuleValue::moneyMinor(5_000_000),
                // § 6 odst. 9 písm. d) bod 3 ZDP ve znění zák. č. 180/2026 Sb.:
                // rekreace a zájezd samostatně nejvýš 20 000 Kč za zdaňovací období.
                'benefit_exemption.recreation.yearly' => PayrollRuleValue::moneyMinor(2_000_000),
                // § 6 odst. 9 písm. i) ZDP ve znění od 1. 1. 2027: přechodné ubytování
                // „maximálně do výše 3 500 Kč měsíčně" (ověřeno 2026-12-20).
                'benefit_exemption.temporary_accommodation.monthly' =>
                    PayrollRuleValue::moneyMinor(350_000),
                // § 21g odst. 1 a § 35bd ZDP: minimální mzda k 1. 1. roku (NV č. 164/2026 Sb.)
                // – strop slevy za umístění dítěte; hlídaná proti 6 × bonus.minimum_income.yearly.
                'minimum_wage.monthly' => PayrollRuleValue::moneyMinor(2_490_000),
                // § 35d odst. 4 věta druhá ZDP ve znění od 1. 1. 2027: měsíční bonus „alespoň
                // 50 Kč"; § 35c odst. 3 věta druhá: roční bonus „alespoň 100 Kč" (ověřeno 2026-12-20).
                'bonus.minimum_amount.monthly' => PayrollRuleValue::moneyMinor(5_000),
                'bonus.minimum_amount.yearly' => PayrollRuleValue::moneyMinor(10_000),
                // § 35d odst. 4: polovina minimální mzdy 24 900 Kč zaokrouhlená
                // dolů = 12 450 Kč; § 35c odst. 4: šestinásobek = 149 400 Kč.
                // Minimální mzda je ta účinná k 1. dni zdaňovacího období (§ 21g).
                'bonus.minimum_income.monthly' => PayrollRuleValue::moneyMinor(1_245_000),
                'bonus.minimum_income.yearly' => PayrollRuleValue::moneyMinor(14_940_000),
                // § 35c odst. 1 ZDP ve znění od 1. 1. 2027: 15 204 / 22 320 / 27 840 Kč ročně,
                // měsíčně dvanáctina podle § 35d odst. 2 = 1 267 / 1 860 / 2 320 Kč (ověřeno 2026-12-20).
                'credit.child.first.monthly' => PayrollRuleValue::moneyMinor(126_700),
                'credit.child.second.monthly' => PayrollRuleValue::moneyMinor(186_000),
                'credit.child.third_and_next.monthly' => PayrollRuleValue::moneyMinor(232_000),
                // § 35ba odst. 1 písm. c) a d) ZDP ve znění od 1. 1. 2027: 2 520 a 5 040 Kč ročně,
                // dvanáctina podle § 35d odst. 2 = 210 a 420 Kč (ověřeno 2026-12-20).
                'credit.disability.basic.monthly' => PayrollRuleValue::moneyMinor(21_000),
                'credit.disability.extended.monthly' => PayrollRuleValue::moneyMinor(42_000),
                // § 35bb odst. 2 ZDP ve znění od 1. 1. 2027: společná domácnost, dítě do 3 let,
                // vlastní příjem manžela (ověřeno 2026-12-20).
                'credit.spouse.eligibility' => PayrollRuleValue::manualReview(
                    'Nárok na slevu na manžela závisí na společně hospodařící domácnosti, '
                    . 'na vyživovaném dítěti do 3 let věku, na vlastním příjmu manžela '
                    . 'a na doložení podle § 38l — musí ho posoudit mzdová účetní.',
                ),
                // § 35bb odst. 1 ZDP ve znění od 1. 1. 2027: 24 840 Kč, u manžela s průkazem
                // ZTP/P dvojnásobek (ověřeno 2026-12-20).
                'credit.spouse.yearly' => PayrollRuleValue::moneyMinor(2_484_000),
                'credit.spouse.ztp_p_multiplier' => PayrollRuleValue::integer(2),
                // § 35bc odst. 1 ZDP ve znění zák. č. 180/2026 Sb.: „Výše slevy na
                // studenta činí 4020 Kč." Měsíčně dvanáctina podle § 35d odst. 2
                // (od 1. 1. 2027 odkazuje na § 35ba odst. 1 písm. a) až f)), tj.
                // 335 Kč. Ve výčtu pro nerezidenta (§ 35ba odst. 2) sleva NENÍ.
                'credit.student.monthly' => PayrollRuleValue::moneyMinor(33_500),
                // § 35ba odst. 1 písm. a) ZDP ve znění od 1. 1. 2027: 30 840 Kč ročně,
                // dvanáctina podle § 35d odst. 2 = 2 570 Kč (ověřeno 2026-12-20).
                'credit.taxpayer.monthly' => PayrollRuleValue::moneyMinor(257_000),
                // § 35ba odst. 1 písm. e) ZDP ve znění od 1. 1. 2027: 16 140 Kč ročně,
                // dvanáctina 1 345 Kč (ověřeno 2026-12-20).
                'credit.ztp_p.monthly' => PayrollRuleValue::moneyMinor(134_500),
                // Rozhodná částka u DPP — § 7a odst. 1 z. č. 187/2006 Sb., 25 %
                // průměrné mzdy dolů na celých 500 Kč, sdělení MPSV č. 184/2026 Sb.
                // Test zůstává OSTRÝ („nedosáhne"). Od 1. 1. 2027 je to hranice
                // samostatného základu zálohy podle § 6 odst. 4 písm. a) ZDP (ověřeno 2026-12-20).
                'dpp.withholding.threshold' => PayrollRuleValue::moneyMinor(1_250_000),
                // Rozhodný příjem pro nemocenské pojištění — sdělení MPSV
                // č. 186/2026 Sb. (§ 6 odst. 2 z. č. 187/2006 Sb.); hranice samostatného
                // základu zálohy podle § 6 odst. 4 písm. b) ZDP ve znění od 1. 1. 2027 (ověřeno 2026-12-20).
                'other.withholding.threshold' => PayrollRuleValue::moneyMinor(500_000),
                // § 35d odst. 8 ZDP ve znění od 1. 1. 2027: doplatek ze zúčtování se vyplácí,
                // „činí-li úhrnná výše ... více než 50 Kč" (ověřeno 2026-12-20).
                'settlement.payout_threshold' => PayrollRuleValue::moneyMinor(5_000),
                // § 35bb odst. 2 písm. b) ZDP ve znění od 1. 1. 2027: vlastní příjem manžela
                // nepřesahující 68 000 Kč (ověřeno 2026-12-20).
                'spouse.income_limit' => PayrollRuleValue::moneyMinor(6_800_000),
                // § 38h odst. 2 ZDP ve znění od 1. 1. 2027 (sazba zálohy 15 % i pro samostatný
                // základ podle § 6 odst. 4) a § 36 odst. 2 ZDP (zvláštní sazba 15 %) (ověřeno 2026-12-20).
                'withholding.rate' => PayrollRuleValue::rate('0.15'),
            ],
            $technicalReview,
        );
    }

    private static function socialInsurance(RulesetTechnicalReview $technicalReview): PayrollRulesetVersion
    {
        return self::version(
            'cz-payroll-2027.social-insurance.v1',
            PayrollRulesetDomain::SocialInsurance,
            PayrollRulesetCapability::Supported,
            [self::socialInsuranceAct2027(), self::averageWage2027(), self::agreementParticipation2027(), self::sicknessParticipation2027()],
            [
                // § 7f a § 7g z. č. 589/1992 Sb. ve znění od 1. 1. 2027: sleva 7,1 % u DPP
                // v ovocnářství a pěstování zeleniny podle § 6 zákona o zemědělství (ověřeno 2026-12-20).
                'employee.discount.agriculture_dpp' => PayrollRuleValue::manualReview(
                    'Nárok na slevu závisí na zákonných podmínkách sezónní zemědělské činnosti '
                    . 'a musí ho posoudit člověk.',
                ),
                // § 7e odst. 1 z. č. 589/1992 Sb. ve znění od 1. 1. 2027: 6,5 % (ověřeno 2026-12-20).
                'employee.discount.working_pensioner' => PayrollRuleValue::rate('0.065'),
                // § 7 odst. 1 písm. d) z. č. 589/1992 Sb. ve znění od 1. 1. 2027: 7,1 % (ověřeno 2026-12-20).
                'employee.rate.ordinary' => PayrollRuleValue::rate('0.071'),
                // Sleva zaměstnavatele za zkrácený úvazek, z. č. 589/1992 Sb. ve znění od 1. 1. 2027
                // (ověřeno 2026-12-20): sazba 5 % § 7b odst. 1; strop 1,5násobku průměrné mzdy
                // § 7a odst. 3 písm. a); hodinový strop 1,15 % průměrné mzdy § 7a odst. 3 písm. b);
                // nejvýše 138 hodin měsíčně § 7a odst. 3 písm. c); úvazek 8 až 30 hodin týdně § 7a odst. 2.
                'employer.discount.part_time' => PayrollRuleValue::rate('0.05'),
                'employer.discount.part_time.assessment_base_limit_multiple' =>
                    PayrollRuleValue::rate('1.5'),
                'employer.discount.part_time.hourly_assessment_base_limit' =>
                    PayrollRuleValue::rate('0.0115'),
                'employer.discount.part_time.maximum_monthly_millihours' =>
                    PayrollRuleValue::integer(138_000),
                'employer.discount.part_time.maximum_weekly_millihours' =>
                    PayrollRuleValue::integer(30_000),
                'employer.discount.part_time.minimum_weekly_millihours' =>
                    PayrollRuleValue::integer(8_000),
                // § 23b odst. 4 z. č. 589/1992 Sb. ze vstupů nař. vlády č. 177/2026 Sb.
                // (48 900 Kč × 1,0565 = 51 662,85 → 51 663 Kč) (ověřeno 2026-12-20).
                'average_wage.monthly' => PayrollRuleValue::moneyMinor(5_166_300),
                // § 7 odst. 1 písm. a) z. č. 589/1992 Sb. ve znění od 1. 1. 2027: 24,8 % (ověřeno 2026-12-20).
                'employer.rate.ordinary' => PayrollRuleValue::rate('0.248'),
                // § 7 odst. 1 písm. b) bod 4 z. č. 589/1992 Sb. ve znění od 1. 1. 2027:
                // „počínaje rokem 2026 29,8 %" pro zdravotnické záchranáře a členy HZS podniku
                // (§ 5a odst. 1 písm. b)) (ověřeno 2026-12-20).
                'employer.rate.rescue_and_company_fire_service' => PayrollRuleValue::rate('0.298'),
                // § 7 odst. 1 písm. c) bod 3: „v roce 2027 28,8 %" (25,5 % důchodové
                // + 2,1 % nemocenské + 1,2 % SPZ). V roce 2028 to bude 29,8 %.
                'employer.rate.risk_employment' => PayrollRuleValue::rate('0.288'),
                // § 15a odst. 1: 48 × 51 663 Kč.
                'maximum_assessment_base.yearly' => PayrollRuleValue::moneyMinor(247_982_400),
                // § 7a odst. 1 z. č. 187/2006 Sb. a sdělení MPSV č. 184/2026 Sb.: 12 500 Kč (ověřeno 2026-12-20).
                'participation.dpp.minimum' => PayrollRuleValue::moneyMinor(1_250_000),
                // § 6 odst. 2 z. č. 187/2006 Sb. a sdělení MPSV č. 186/2026 Sb.: rozhodný
                // příjem 5 000 Kč (zaměstnání malého rozsahu) (ověřeno 2026-12-20).
                'participation.small_scale.minimum' => PayrollRuleValue::moneyMinor(500_000),
                // Povinný příspěvek u rizikové práce, zák. č. 324/2025 Sb. (účinnost 1. 1. 2026,
                // ve znění k 1. 1. 2027 beze změny) (ověřeno 2026-12-20): účinnost § 1 závěrečného
                // ustanovení; 4 % z vyměřovacího základu § 3 odst. 1; aspoň 3 směny = 24 osmin
                // § 3 odst. 1 a 2; splatnost do konce prvního měsíce po rozhodném období § 3 odst. 3.
                'risky_savings.effective_from' => PayrollRuleValue::text('2026-01-01'),
                'risky_savings.minimum_shift_eighths' => PayrollRuleValue::integer(24),
                'risky_savings.payment_due.months_after_period' => PayrollRuleValue::integer(1),
                'risky_savings.payment_due.rule' => PayrollRuleValue::text('last_day_of_month'),
                'risky_savings.rate' => PayrollRuleValue::rate('0.04'),
            ],
            $technicalReview,
        );
    }

    private static function healthInsurance(RulesetTechnicalReview $technicalReview): PayrollRulesetVersion
    {
        return self::version(
            'cz-payroll-2027.health-insurance.v1',
            PayrollRulesetDomain::HealthInsurance,
            PayrollRulesetCapability::Supported,
            [self::healthInsuranceAct2027(), self::minimumWage2027(), self::agreementParticipation2027(), self::sicknessParticipation2027()],
            [
                // § 2 odst. 1 z. č. 592/1992 Sb. ve znění od 1. 1. 2027: 13,5 %; § 9 odst. 2
                // z. č. 48/1997 Sb.: zaměstnanec jedna třetina, zaměstnavatel dvě třetiny
                // (4,5 % a 9 %) (ověřeno 2026-12-20).
                'employee.rate' => PayrollRuleValue::rate('0.045'),
                'employer.rate' => PayrollRuleValue::rate('0.09'),
                // § 3 odst. 6 z. č. 592/1992 Sb.: minimální mzda 24 900 Kč;
                // 13,5 % = 3 361,50 Kč → nahoru na koruny 3 362 Kč.
                'minimum_assessment_base.monthly' => PayrollRuleValue::moneyMinor(2_490_000),
                'minimum_contribution.monthly' => PayrollRuleValue::moneyMinor(336_200),
                // § 5 písm. a) body 3 a 6 z. č. 48/1997 Sb. ve znění od 1. 1. 2027: DPP a DPČ
                // jsou plátci pojistného od částky rozhodné pro nemocenské pojištění, tj.
                // 12 500 Kč (sdělení MPSV č. 184/2026 Sb.) a 5 000 Kč (sdělení č. 186/2026 Sb.)
                // (ověřeno 2026-12-20).
                'participation.dpc.minimum' => PayrollRuleValue::moneyMinor(500_000),
                'participation.dpp.minimum' => PayrollRuleValue::moneyMinor(1_250_000),
                // § 2 odst. 2 z. č. 592/1992 Sb. ve znění od 1. 1. 2027: na celé koruny nahoru (ověřeno 2026-12-20).
                'rounding.total' => PayrollRuleValue::text('ceil-to-1-czk'),
                // § 2 odst. 1 z. č. 592/1992 Sb. ve znění od 1. 1. 2027: 13,5 % (ověřeno 2026-12-20).
                'total.rate' => PayrollRuleValue::rate('0.135'),
            ],
            $technicalReview,
        );
    }

    private static function employmentThresholds(RulesetTechnicalReview $technicalReview): PayrollRulesetVersion
    {
        return self::version(
            'cz-payroll-2027.employment-thresholds.v1',
            PayrollRulesetDomain::EmploymentThresholds,
            PayrollRulesetCapability::Supported,
            [self::minimumWage2027(), self::minimumWageAnnouncement2027(), self::averageWage2027(), self::agreementParticipation2027(), self::sicknessParticipation2027()],
            [
                // § 23b odst. 4 z. č. 589/1992 Sb. ze vstupů nař. vlády č. 177/2026 Sb.: 51 663 Kč (ověřeno 2026-12-20).
                'average_wage.monthly' => PayrollRuleValue::moneyMinor(5_166_300),
                // Sdělení MPSV č. 171/2026 Sb. (§ 111 odst. 7 písm. b) zákoníku práce): pro 40 hodin
                // týdně 24 900 Kč měsíčně a 148,30 Kč za hodinu (ověřeno 2026-12-20).
                'minimum_wage.hourly_40h_week' => PayrollRuleValue::moneyMinor(14_830),
                'minimum_wage.monthly_40h_week' => PayrollRuleValue::moneyMinor(2_490_000),
                // § 79 odst. 1 zák. č. 262/2006 Sb. ve znění od 1. 1. 2027: 40 hodin týdně (ověřeno 2026-12-20).
                'minimum_wage.standard_weekly_minutes' => PayrollRuleValue::integer(2_400),
                // § 93 odst. 2 zák. č. 262/2006 Sb. ve znění od 1. 1. 2027: nařízená práce přesčas
                // nejvýše 8 hodin týdně a 150 hodin ročně (ověřeno 2026-12-20).
                'overtime.ordered.weekly_max_minutes' => PayrollRuleValue::integer(480),
                'overtime.ordered.yearly_max_minutes' => PayrollRuleValue::integer(9_000),
                // § 93 odst. 4 zák. č. 262/2006 Sb. ve znění od 1. 1. 2027: v průměru nejvýše
                // 8 hodin týdně za nejvýše 26 týdnů (52 jen kolektivní smlouvou) (ověřeno 2026-12-20).
                'overtime.averaging.max_weeks' => PayrollRuleValue::integer(26),
                'overtime.averaging.weekly_average_max_minutes' => PayrollRuleValue::integer(480),
                // Interní parametr aplikace, ne zákonná hodnota: upozornění při 80 % ročního
                // limitu přesčasů podle § 93 odst. 2 zákoníku práce.
                'overtime.annual.early_warning_basis_points' => PayrollRuleValue::integer(8_000),
                // § 6 odst. 2 a § 7a odst. 1 z. č. 187/2006 Sb., sdělení MPSV č. 186/2026 Sb.
                // (5 000 Kč) a č. 184/2026 Sb. (12 500 Kč) (ověřeno 2026-12-20).
                'participation.dpc.minimum' => PayrollRuleValue::moneyMinor(500_000),
                'participation.dpp.minimum' => PayrollRuleValue::moneyMinor(1_250_000),
                'participation.small_scale.minimum' => PayrollRuleValue::moneyMinor(500_000),
            ],
            $technicalReview,
        );
    }

    private static function compensationAverages(RulesetTechnicalReview $technicalReview): PayrollRulesetVersion
    {
        return self::version(
            'cz-payroll-2027.compensation-averages.v1',
            PayrollRulesetDomain::CompensationAverages,
            PayrollRulesetCapability::ManualReview,
            [self::averageWage2027(), self::reductionLimits2027(), self::minimumWage2027()],
            [
                // § 355 odst. 1 zák. č. 262/2006 Sb. ve znění od 1. 1. 2027: méně než 21
                // odpracovaných dnů → pravděpodobný výdělek (ověřeno 2026-12-20).
                'average_earning.minimum_worked_days' => PayrollRuleValue::integer(21),
                // § 23b odst. 4 z. č. 589/1992 Sb. ze vstupů nař. vlády č. 177/2026 Sb.: 51 663 Kč (ověřeno 2026-12-20).
                'average_wage.monthly' => PayrollRuleValue::moneyMinor(5_166_300),
                // Dovolená, zák. č. 262/2006 Sb. ve znění od 1. 1. 2027 (ověřeno 2026-12-20):
                // fiktivní týdenní doba DPP a DPČ 20 hodin § 77 odst. 8; výměra nejméně 4 týdny
                // § 212 odst. 1; poměrná část při nepřetržitém trvání vztahu a odpracování
                // alespoň 4 týdnů (28 kalendářních dnů, 4 násobky týdenní doby) § 213 odst. 3;
                // 52 týdnů a dvaapadesátiny § 213 odst. 1 a 4.
                'leave.agreement_weekly_minutes' => PayrollRuleValue::integer(1_200),
                'leave.entitlement_weeks.statutory_minimum' => PayrollRuleValue::integer(4),
                'leave.minimum_continuous_calendar_days' => PayrollRuleValue::integer(28),
                'leave.minimum_worked_week_multiples' => PayrollRuleValue::integer(4),
                'leave.weeks_per_year' => PayrollRuleValue::integer(52),
                // Z. č. 187/2006 Sb. ve znění od 1. 1. 2027 (ověřeno 2026-12-20): podpůrčí doba
                // otcovské 2 týdny § 38b odst. 1; ošetřovného 9 a 16 kalendářních dnů
                // (osamělý pojištěnec) § 40 odst. 1 písm. a) a b).
                'sickness_benefit.paternity_support_days' => PayrollRuleValue::integer(14),
                'sickness_benefit.care_support_days' => PayrollRuleValue::integer(9),
                'sickness_benefit.care_support_days_lone_carer' => PayrollRuleValue::integer(16),
                // Příplatky a odměny, zák. č. 262/2006 Sb. ve znění od 1. 1. 2027 (ověřeno 2026-12-20):
                // ztížené prostředí nejméně 10 % minimální mzdy § 117 odst. 2; svátek náhradní volno
                // do konce třetího měsíce, nebo příplatek nejméně průměrný výdělek § 115 odst. 1 a 2;
                // noc 10 % průměrného výdělku § 116, noční doba 22 až 6 hodin § 78 odst. 1 písm. j);
                // přesčas 25 % a náhradní volno do 3 měsíců § 114 odst. 1 a 2; pohotovost 10 % § 140;
                // sobota a neděle 10 % § 118 odst. 1.
                'surcharge.difficult_environment.basis' => PayrollRuleValue::text('minimum_wage_hourly'),
                'surcharge.difficult_environment.rate' => PayrollRuleValue::rate('0.10'),
                'surcharge.holiday.basis' => PayrollRuleValue::text('average_earning'),
                'surcharge.holiday.rate' => PayrollRuleValue::rate('1.00'),
                'surcharge.holiday.time_off_months' => PayrollRuleValue::integer(3),
                'surcharge.night.basis' => PayrollRuleValue::text('average_earning'),
                'surcharge.night.rate' => PayrollRuleValue::rate('0.10'),
                'surcharge.night.window_end_hour' => PayrollRuleValue::integer(6),
                'surcharge.night.window_start_hour' => PayrollRuleValue::integer(22),
                'surcharge.overtime.basis' => PayrollRuleValue::text('average_earning'),
                'surcharge.overtime.rate' => PayrollRuleValue::rate('0.25'),
                'surcharge.overtime.time_off_months' => PayrollRuleValue::integer(3),
                'surcharge.standby.basis' => PayrollRuleValue::text('average_earning'),
                'surcharge.standby.rate' => PayrollRuleValue::rate('0.10'),
                'surcharge.weekend.basis' => PayrollRuleValue::text('average_earning'),
                'surcharge.weekend.rate' => PayrollRuleValue::rate('0.10'),
                // § 192 odst. 2 zák. č. 262/2006 Sb. ve znění od 1. 1. 2027: 60 % průměrného
                // výdělku (ověřeno 2026-12-20).
                'wage_compensation.compensation_rate' => PayrollRuleValue::rate('0.60'),
                // § 192 odst. 2 zákoníku práce: denní redukční hranice ze sdělení
                // MPSV č. 185/2026 Sb. (1 723 / 2 584 / 5 167 Kč) × 0,175,
                // zaokrouhleno nahoru na haléře.
                'wage_compensation.hourly_boundary_1_minor' => PayrollRuleValue::moneyMinor(30_153),
                'wage_compensation.hourly_boundary_2_minor' => PayrollRuleValue::moneyMinor(45_220),
                'wage_compensation.hourly_boundary_3_minor' => PayrollRuleValue::moneyMinor(90_423),
                // § 192 odst. 1, 4 a 5 zák. č. 262/2006 Sb. ve znění od 1. 1. 2027: podmínky nároku,
                // poloviční výše a krácení posuzuje člověk (ověřeno 2026-12-20).
                'wage_compensation.manual_review' => PayrollRuleValue::manualReview(
                    'Nárok na náhradu, úplnost rozvrhu směn, souběh s dávkami a přerušené směny '
                    . 'musí posoudit mzdová účetní.',
                ),
                // § 192 odst. 2 zák. č. 262/2006 Sb. odkazem na § 21 odst. 1 písm. a)
                // z. č. 187/2006 Sb. ve znění od 1. 1. 2027: 90 / 60 / 30 % (ověřeno 2026-12-20).
                'wage_compensation.reduction_band_1_rate' => PayrollRuleValue::rate('0.90'),
                'wage_compensation.reduction_band_2_rate' => PayrollRuleValue::rate('0.60'),
                'wage_compensation.reduction_band_3_rate' => PayrollRuleValue::rate('0.30'),
                // § 192 odst. 1 zák. č. 262/2006 Sb. ve znění od 1. 1. 2027: prvních 14 kalendářních
                // dnů (ověřeno 2026-12-20).
                'wage_compensation.window_calendar_days' => PayrollRuleValue::integer(14),
            ],
            $technicalReview,
        );
    }

    /**
     * @param non-empty-list<RulesetSource> $sources
     * @param non-empty-array<string, PayrollRuleValue> $parameters
     */
    private static function version(
        string $id,
        PayrollRulesetDomain $domain,
        PayrollRulesetCapability $capability,
        array $sources,
        array $parameters,
        RulesetTechnicalReview $technicalReview,
    ): PayrollRulesetVersion {
        ksort($parameters, SORT_STRING);

        return new PayrollRulesetVersion(
            $id,
            $domain === PayrollRulesetDomain::IncomeTax ? '2027.1.1' : '2027.1.0',
            $domain,
            '2027-01-01',
            '2027-12-31',
            PayrollRulesetLifecycle::Active,
            $capability,
            $sources,
            $parameters,
            VendorRulesetApprover::approval($technicalReview, $technicalReview->checkedOn),
            $technicalReview,
        );
    }

    private static function incomeTaxAct2027(): RulesetSource
    {
        return new RulesetSource(
            'zakonyprolidi-income-tax-act-2027',
            'Zákon č. 586/1992 Sb., o daních z příjmů, ve znění účinném od 1. 1. 2027',
            'https://www.zakonyprolidi.cz/cs/1992-586/zneni-20270101',
            self::RETRIEVED_ON,
        );
    }

    private static function incomeTaxAmendment2027(): RulesetSource
    {
        return new RulesetSource(
            'sb-2026-180',
            'Zákon č. 180/2026 Sb., část druhá — změna zákona o daních z příjmů (sleva na studenta, '
            . 'benefity, hranice přiznání), účinnost 1. 1. 2027',
            'https://www.zakonyprolidi.cz/cs/2026-180',
            self::RETRIEVED_ON,
        );
    }

    private static function averageWage2027(): RulesetSource
    {
        return new RulesetSource(
            'sb-2026-177',
            'Nařízení vlády č. 177/2026 Sb. — všeobecný vyměřovací základ za rok 2025 a přepočítací '
            . 'koeficient; průměrná mzda 2027 podle § 23b odst. 4 z. č. 589/1992 Sb. = 51 663 Kč',
            'https://www.zakonyprolidi.cz/cs/2026-177',
            self::RETRIEVED_ON,
        );
    }

    private static function minimumWage2027(): RulesetSource
    {
        return new RulesetSource(
            'sb-2026-164',
            'Nařízení vlády č. 164/2026 Sb. — koeficient minimální mzdy pro rok 2027 (0,446)',
            'https://www.zakonyprolidi.cz/cs/2026-164',
            self::RETRIEVED_ON,
        );
    }

    private static function minimumWageAnnouncement2027(): RulesetSource
    {
        return new RulesetSource(
            'sb-2026-171',
            'Sdělení MPSV č. 171/2026 Sb. — minimální mzda 24 900 Kč a 148,30 Kč za hodinu pro rok 2027',
            'https://www.zakonyprolidi.cz/cs/2026-171',
            self::RETRIEVED_ON,
        );
    }

    private static function agreementParticipation2027(): RulesetSource
    {
        return new RulesetSource(
            'sb-2026-184',
            'Sdělení MPSV č. 184/2026 Sb. — částka rozhodná pro účast na pojištění u dohody '
            . 'o provedení práce 12 500 Kč',
            'https://www.zakonyprolidi.cz/cs/2026-184',
            self::RETRIEVED_ON,
        );
    }

    private static function sicknessParticipation2027(): RulesetSource
    {
        return new RulesetSource(
            'sb-2026-186',
            'Sdělení MPSV č. 186/2026 Sb. — rozhodný příjem pro účast na nemocenském pojištění 5 000 Kč',
            'https://www.zakonyprolidi.cz/cs/2026-186',
            self::RETRIEVED_ON,
        );
    }

    private static function reductionLimits2027(): RulesetSource
    {
        return new RulesetSource(
            'sb-2026-185',
            'Sdělení MPSV č. 185/2026 Sb. — redukční hranice denního vyměřovacího základu pro rok 2027',
            'https://www.zakonyprolidi.cz/cs/2026-185',
            self::RETRIEVED_ON,
        );
    }

    private static function socialInsuranceAct2027(): RulesetSource
    {
        return new RulesetSource(
            'zakonyprolidi-social-insurance-act-2027',
            'Zákon č. 589/1992 Sb., o pojistném na sociální zabezpečení, § 7, § 15a a § 23b',
            'https://www.zakonyprolidi.cz/cs/1992-589',
            self::RETRIEVED_ON,
        );
    }

    private static function healthInsuranceAct2027(): RulesetSource
    {
        return new RulesetSource(
            'zakonyprolidi-health-insurance-act',
            'Zákon č. 592/1992 Sb., o pojistném na veřejné zdravotní pojištění',
            'https://www.zakonyprolidi.cz/cs/1992-592',
            self::RETRIEVED_ON,
        );
    }
}
