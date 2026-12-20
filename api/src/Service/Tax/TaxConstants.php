<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax;

use MyInvoice\Service\Payroll\Ruleset\CzechPayrollRulesets;
use MyInvoice\Service\Payroll\Ruleset\PayrollRulesetDomain;
use MyInvoice\Service\Payroll\Ruleset\PayrollRulesetVersion;

/**
 * Roční daňové konstanty (CZ) — referenční DEFAULTY / fallback.
 *
 * V produkci se čtou přes {@see \MyInvoice\Repository\TaxConstantsRepository},
 * který vrací admin override z tabulky `tax_constants` (migrace 0079), a teprve
 * když override pro daný rok není, spadne na tyhle hodnoty. Tahle třída je tedy
 * jediný zdroj výchozích čísel v kódu (a fallback pro testy/CLI bez DB).
 *
 * Hodnoty ověřeny k 2026-07 dle Finanční správy / ČSSZ / VZP:
 *  - paušální daň 2024 7 498/16 745/27 139 Kč/měs, 2025 8 716/16 745/27 139 Kč/měs;
 *    2026 9 984/16 745/27 139 Kč/měs do června, od 1. 7. 2026 klesá 1. pásmo na
 *    9 162 Kč/měs (2. a 3. beze změny — na minimum OSVČ je navázaná jen důchodová
 *    složka 1. pásma)
 *  - průměrná mzda 2024 43 967 Kč, 2025 46 557 Kč, 2026 48 967 Kč → hranice 23 % = 36×
 *  - vyměřovací základ: sociální 55 % zisku, zdravotní 50 % zisku (§7)
 *  - min. roční vyměřovací základ: soc. hlavní 30 % (2024) / 35 % (2025) / 35 % (2026, z. 90/2026 Sb.
 *    místo původních 40 %) prům. mzdy, zdravotní 50 % prům. mzdy × 12
 *
 * Ročník 2027 ověřen k 2026-11-03 proti znění zákonů účinnému od 1. 1. 2027
 * (ZDP, ZDPH, z. č. 589/1992, 592/1992 a 155/1995 Sb.) a nař. vlády č. 177/2026 Sb.
 * (průměrná mzda 51 663 Kč); jednotlivé klíče nesou citaci u hodnoty, celý ročník
 * včetně {@see self::eetOffTerms()} a {@see self::salesEvidenceCreditTerms()} znovu
 * ověřen 2026-12-20. Od ročníku 2027 musí mít každý klíč uvedený zdroj (hlídá
 * `TaxConstantsSourceCitationTest`).
 *
 * Ročníky 2019–2023 slouží importu historického účetnictví. Ověřeny k 2026-09 dle
 * NV o minimální mzdě a o VVZ, ČSSZ (rozhodné částky, minimální zálohy), MF/GFŘ
 * (paušální daň, slevy) a znění ZDP/ZDPH platného v daném roce. Rok před 2019
 * sadu nemá a odmítne se stejně jako neznámý budoucí rok.
 */
final class TaxConstants
{
    private const NONPROFIT_REDUCTION_V1 = [
        'nonprofit_reduction_rate' => 0.30,
        'nonprofit_reduction_min' => 300000,
        'nonprofit_reduction_max' => 1000000,
        'nonprofit_reduction_university_min' => 1000000,
        'nonprofit_reduction_university_max' => 3000000,
    ];

    public static function legacyNonprofitReduction(string $ruleset, int $year): array
    {
        if ($ruleset !== 'cz-dppo504-2026-v1' || !in_array($year, [2024, 2025, 2026], true)) {
            throw new \OutOfRangeException('Unknown legacy nonprofit reduction ruleset or year.');
        }
        return self::NONPROFIT_REDUCTION_V1;
    }

    /**
     * Roky, pro které existuje mzdový ruleset ({@see CzechPayrollRulesets}).
     * Pro ně je zdrojem mzdových hodnot ruleset, ne {@see self::TABLE}.
     */
    private const RULESET_YEARS = [2025, 2026, 2027];

    public static function hasPayrollRuleset(int $year): bool
    {
        return in_array($year, self::RULESET_YEARS, true);
    }

    /**
     * Zástupná hodnota v {@see self::TABLE} pro klíč, jehož číslo drží mzdový
     * ruleset ({@see self::withPayrollRulesetConstants()}).
     *
     * Proč zástupce a ne prostě chybějící klíč: pořadí klíčů v sadě musí být
     * napříč ročníky stejné (hlídá `TaxConstantsTest`) a určuje i pořadí polí
     * v číselníkovém editoru. Doplněný klíč by se přilepil na konec a ročník
     * s rulesetem by měl jiné pořadí než ročník bez něj.
     *
     * Druhý důvod je fail-loud: kdyby zrcadlení neproběhlo, projde dál tenhle
     * řetězec — ne tiše nesprávné číslo, se kterým by se spočítala mzda.
     */
    private const FROM_PAYROLL_RULESET = '@payroll-ruleset';

    /**
     * Konstanty pro daný rok. Neznámý rok se nesmí tiše počítat hodnotami jiného
     * období; chybějící sadu musí doplnit release nebo explicitní DB override.
     *
     * `pausal_annual` se dopočítá z rozvrhu měsíčních záloh pro daný rok
     * ({@see PausalSchedule}).
     * @return array<string, mixed>
     */
    public static function forYear(int $year): array
    {
        if (isset(self::TABLE[$year])) {
            return self::withDerived(self::TABLE[$year], $year);
        }
        throw new \OutOfRangeException('Pro rok ' . $year . ' nejsou ověřené daňové konstanty.');
    }

    /**
     * Přirážka zprošťující povinnosti evidovat tržby (EET OFF), zákon č. 180/2026 Sb.,
     * část druhá, účinnost 1. 1. 2027: přirážka 1 400 Kč měsíčně (§ 38lk odst. 8 ZDP)
     * zvyšuje zálohu prvního pásma (§ 38lk odst. 7 písm. a)); přihlásit se může poplatník,
     * jehož příjmy ze samostatné činnosti v předchozím období nepřesáhly 1 000 000 Kč
     * (§ 2b odst. 1 písm. a) a odst. 2 písm. a)).
     *
     * @return array{monthly_surcharge:int,prior_income_limit:int}|null
     */
    public static function eetOffTerms(int $year): ?array
    {
        return $year === 2027
            ? ['monthly_surcharge' => 1400, 'prior_income_limit' => 1000000]
            : null;
    }

    /**
     * Sleva na evidenci tržeb, § 35ba odst. 1 písm. h) a § 35be ZDP ve znění zák.
     * č. 180/2026 Sb., účinnost 1. 1. 2027: nejvýše 5 000 Kč (§ 35be odst. 1 písm. a)),
     * jinak kladný rozdíl 15 % dílčího základu podle § 7 a základní slevy na poplatníka
     * (písm. b) a c)). Výpočet drží {@see EetTaxSettlement::salesEvidenceCredit()}.
     *
     * @return array{max_credit:int,section7_base_rate:float}|null
     */
    public static function salesEvidenceCreditTerms(int $year): ?array
    {
        return $year === 2027
            ? ['max_credit' => 5000, 'section7_base_rate' => 0.15]
            : null;
    }

    /**
     * Roční sleva na studenta, § 35ba odst. 1 písm. f) a § 35bc odst. 1 ZDP ve znění zák.
     * č. 180/2026 Sb., účinnost 1. 1. 2027: 4 020 Kč (dvanáctina 335 Kč za měsíc, § 35ba
     * odst. 3). Částku drží mzdový ruleset daně z příjmů (`credit.student.monthly`,
     * {@see \MyInvoice\Service\Payroll\IncomeTax\StudentTaxCredit::RULESET_KEY}), ze kterého
     * ji bere i roční zúčtování mezd — jeden zdroj pro mzdy i DPFO. Rok bez rulesetu nebo
     * ruleset bez klíče slevu nezná (`null`).
     */
    public static function studentCreditAnnual(int $year): ?int
    {
        if (!self::hasPayrollRuleset($year)) {
            return null;
        }
        $version = CzechPayrollRulesets::provider()->forDate(PayrollRulesetDomain::IncomeTax, sprintf('%04d-01-01', $year));
        $key = \MyInvoice\Service\Payroll\IncomeTax\StudentTaxCredit::RULESET_KEY;
        $parameter = $version->parameters[$key] ?? null;
        if ($parameter === null || $parameter->type !== 'money_minor' || !is_int($parameter->value)) {
            return null;
        }

        return intdiv($parameter->value * 12, 100);
    }

    /**
     * Doplní odvozené klíče (`pausal_annual` z `pausal_monthly`, mzdové sazby
     * a měsíční hranice z mzdového rulesetu). Voláno i repository po sloučení
     * s DB override, aby uložená roční částka nemohla přebít měsíční rozvrh.
     *
     * @param array<string, mixed> $constants
     * @return array<string, mixed>
     */
    public static function withDerived(array $constants, int $year): array
    {
        $constants = self::withPayrollRulesetConstants($constants, $year);
        $constants = self::withDppWithholdingThreshold($constants, $year);
        $segments = PausalSchedule::normalize($constants['pausal_monthly'] ?? []);
        if ($segments === []) {
            // Legacy override bez rozvrhu: roční částku ber doslova, měsíční
            // hodnoty jen dopočti pro zobrazení.
            $constants['pausal_monthly'] = PausalSchedule::fromAnnual($year, $constants['pausal_annual'] ?? []);
            // Ročník bez paušálního režimu (před 2021) nemá ani rozvrh, ani roční
            // částky — klíč zůstává prázdný, aby sada měla stejné klíče jako ostatní.
            $constants['pausal_annual'] ??= [];
            return $constants;
        }
        // Rozvrh se ukotví k požadovanému roku: segmenty z jiného roku (fallback na
        // poslední známý rok) se srazí na jedinou sazbu platnou k 1. 1. — pro budoucí
        // rok platí poslední známá záloha celý rok, ne zopakovaný schod uprostřed roku.
        $anchored = [['from' => sprintf('%04d-01-01', $year)] + PausalSchedule::monthlyAt($year, 1, $segments)];
        foreach ($segments as $seg) {
            if (substr((string) $seg['from'], 0, 4) === (string) $year) {
                $anchored[] = $seg;
            }
        }
        $segments = PausalSchedule::normalize($anchored);

        $constants['pausal_monthly'] = $segments;
        $constants['pausal_annual']  = PausalSchedule::annual($year, $segments);
        return $constants;
    }

    /**
     * Mzdové sazby a měsíční hranice ze závislé činnosti (§ 6 ZDP) pro roky,
     * které pokrývá mzdový ruleset — JEDINÝ zdroj pravdy pro tyhle hodnoty.
     *
     * ── Proč to tady je ────────────────────────────────────────────────────────
     * Mzda se počítala ze DVOU nezávislých sad. Modul Mzdy čte ruleset
     * ({@see CzechPayrollRulesets}), starší mzdová rekapitulace
     * ({@see \MyInvoice\Service\Accounting\Payroll\PayrollCalculator}) četla
     * literály z {@see self::TABLE}: minimální mzdu, měsíční hranici progrese
     * § 38h odst. 2, rozhodný příjem a celý blok sazeb pojistného a zálohové
     * daně. Dnes shodou okolností sedí; nic ale nebránilo tomu, aby se po
     * legislativní změně doplnila jen jedna sada a táž mzda se podle použité
     * cesty spočítala jinak. Sync test hlídal jen dvě sazby zaměstnavatele.
     *
     * Ruleset je administrovatelný a doložený zdroji, takže vyhrává on. Tahle
     * metoda jeho hodnoty ZRCADLÍ, nekopíruje — v `self::TABLE` pro pokryté
     * roky žádné takové číslo není, takže se nemá co rozejít. Vzor i vědomá
     * omezení jsou tytéž jako u {@see self::withDppWithholdingThreshold()}:
     * čte se VÝCHOZÍ sada z kódu (ne override z `payroll_rulesets`) a případný
     * override z tabulky `tax_constants` se pro pokryté roky ignoruje záměrně —
     * dvě administrátorské cesty k téže sazbě by vrátily přesně ten rozpor,
     * který tahle změna odstraňuje. Administruje se v Mzdy → Legislativní pravidla.
     *
     * Rok 2024 ruleset nemá a hodnoty si drží sám v {@see self::TABLE}
     * ({@see self::PAYROLL_2024}) — historické měsíce se přepočtem nesmí hnout.
     *
     * ── Co se sem ZÁMĚRNĚ nepřenáší ────────────────────────────────────────────
     * `social_max_base`, `credit_taxpayer`, `child_credits`, `credit_spouse`,
     * `spouse_income_limit` a `child_bonus_min_income` čte i daňová část (DPFO
     * a přehledy OSVČ, {@see DpfoCalculator}, {@see Return\DpfoReturnCalculator},
     * {@see Return\SocialInsuranceCalculator}) a per-klíč override v tabulce
     * `tax_constants` je u nich živá, testovaná funkce. Přesměrovat je na mzdový
     * ruleset by ten override tiše zabilo, a to u konstant, které s výplatou
     * nesouvisí. Zůstávají tedy v `self::TABLE` a jejich shodu s rulesetem
     * hlídá `TaxConstantsPayrollRatesMatchRulesetTest`.
     *
     * @param array<string, mixed> $constants
     * @return array<string, mixed>
     */
    private static function withPayrollRulesetConstants(array $constants, int $year): array
    {
        $derived = self::rulesetPayrollConstants($year);
        if ($derived !== null) {
            // array_replace drží pozici existujícího klíče — zástupci
            // v `self::TABLE` proto zachovají pořadí sady.
            $constants = array_replace($constants, $derived);
        }
        self::assertRulesetPlaceholdersResolved($constants, $year);

        return $constants;
    }

    /**
     * Zástupce, kterého nikdo nenahradil, znamená ročník bez mzdového rulesetu —
     * počítat s ním nelze a tiše ho přeskočit už vůbec ne.
     *
     * @param array<string, mixed> $constants
     */
    private static function assertRulesetPlaceholdersResolved(array $constants, int $year): void
    {
        foreach ($constants as $key => $value) {
            $unresolved = $value === self::FROM_PAYROLL_RULESET
                || (is_array($value) && in_array(self::FROM_PAYROLL_RULESET, $value, true));
            if ($unresolved) {
                throw new \DomainException(
                    'Sada ' . $year . ' čeká u klíče `' . $key . '` hodnotu z mzdového rulesetu, '
                    . 'ten ale pro tento rok neexistuje.',
                );
            }
        }
    }

    /**
     * Mzdové konstanty roku z rulesetu, nebo `null` pro roky bez něj.
     *
     * Peněžní parametry rulesetu jsou v setinách (minor units), `self::TABLE`
     * je vede v celých korunách — převod je proto explicitní a celočíselný,
     * aby se z 2 240 000 haléřů nestal float 22400.0 a nezměnil typ, na kterém
     * visí `assertSame` v testech i `(int)` přetypování v kalkulátoru.
     *
     * @return array<string, mixed>|null
     */
    private static function rulesetPayrollConstants(int $year): ?array
    {
        /** @var array<int, array<string, mixed>|null> $cache */
        static $cache = [];
        if (array_key_exists($year, $cache)) {
            return $cache[$year];
        }

        $cache[$year] = null;
        if (!self::hasPayrollRuleset($year)) {
            return null;
        }

        $date = sprintf('%04d-01-01', $year);
        $provider = CzechPayrollRulesets::provider();
        $incomeTax = $provider->forDate(PayrollRulesetDomain::IncomeTax, $date);
        $social = $provider->forDate(PayrollRulesetDomain::SocialInsurance, $date);
        $health = $provider->forDate(PayrollRulesetDomain::HealthInsurance, $date);
        $employment = $provider->forDate(PayrollRulesetDomain::EmploymentThresholds, $date);

        $cache[$year] = [
            // § 3 odst. 6 z. č. 592/1992 Sb. — minimálním vyměřovacím základem
            // zaměstnance je minimální mzda; ruleset ji vede jako základní sazbu
            // pro čtyřicetihodinový týden.
            'minimum_wage' => self::rulesetMoneyCzk($employment, 'minimum_wage.monthly_40h_week'),
            // § 38h odst. 2 ZDP — měsíční hranice 23% sazby (3× průměrná mzda).
            'advance_tax_high_threshold' => self::rulesetMoneyCzk($incomeTax, 'advance.high_threshold.monthly'),
            // § 6 odst. 1 písm. a) z. č. 187/2006 Sb. — rozhodný příjem; v rulesetu
            // je to týž parametr pod jménem zaměstnání malého rozsahu (§ 7).
            'sickness_participation_threshold' => self::rulesetMoneyCzk($social, 'participation.small_scale.minimum'),
            'payroll' => [
                'employee_social' => self::rulesetRate($social, 'employee.rate.ordinary'),
                'employee_health' => self::rulesetRate($health, 'employee.rate'),
                // Sazba § 7 odst. 1 PÍSM. a) — ostatní zaměstnanci. Kategorie b) a c)
                // starší modul nemá čím doložit a brát je odsud nesmí.
                'employer_social' => self::rulesetRate($social, 'employer.rate.ordinary'),
                'employer_health' => self::rulesetRate($health, 'employer.rate'),
                'health_total'    => self::rulesetRate($health, 'total.rate'),
                'advance_tax'     => self::rulesetRate($incomeTax, 'advance.low_rate'),
                'advance_tax_high' => self::rulesetRate($incomeTax, 'advance.high_rate'),
            ],
        ];

        return $cache[$year];
    }

    /** Peněžní parametr rulesetu v celých korunách (ruleset je vede v setinách). */
    private static function rulesetMoneyCzk(PayrollRulesetVersion $version, string $key): int|float
    {
        $value = $version->parameter($key);
        if ($value->type !== 'money_minor' || !is_int($value->value)) {
            throw new \DomainException(
                'Mzdový ruleset ' . $version->id . ' nenese peněžní parametr `' . $key . '`.',
            );
        }

        return $value->value % 100 === 0 ? intdiv($value->value, 100) : $value->value / 100;
    }

    private static function rulesetRate(PayrollRulesetVersion $version, string $key): float
    {
        $value = $version->parameter($key);
        if ($value->type !== 'decimal_rate' || !is_string($value->value)) {
            throw new \DomainException(
                'Mzdový ruleset ' . $version->id . ' nenese sazbu `' . $key . '`.',
            );
        }

        return (float) $value->value;
    }

    /**
     * Hranice srážkové daně z DPP (§ 6 odst. 4 ZDP) pro roky, které pokrývá mzdový
     * ruleset — JEDINÝ zdroj pravdy pro tuhle hodnotu.
     *
     * ── Proč to tady vůbec je ──────────────────────────────────────────────────
     * Hranice žila v systému dvakrát: `dpp_withholding_limit` v téhle tabulce
     * (12 000 Kč, porovnávané `<=`) a `dpp.withholding.maximum` v rulesetu
     * (11 999 Kč, také `<=`). Odměna PŘESNĚ 12 000 Kč tak dostala jiný daňový
     * režim podle toho, kterou cestou firma jela — moderní mzdový běh ji zdanil
     * zálohou, legacy zaúčtování srážkou. Nešlo o kosmetiku: jsou to jiné peníze,
     * jiné odvody a jiný řádek v podání.
     *
     * Ruleset je administrovatelný (MZ-02-W08), takže vyhrává on. Tahle metoda
     * jeho hodnotu ZRCADLÍ, nekopíruje — v `self::TABLE` pro pokryté roky žádné
     * číslo není, takže se nemá co rozejít.
     *
     * Vědomé omezení: čte se VÝCHOZÍ sada z kódu, ne override z tabulky
     * `payroll_rulesets`. Legacy účetní cesta ({@see \MyInvoice\Service\Accounting\Payroll\PayrollPostingService})
     * běží bez DI na ruleset registry; admin override se proto projeví ve mzdovém
     * běhu, ne tady. Rozdíl mezi 12 000 a 11 999 to neřeší jen zdánlivě — ten je
     * pryč nadobro; zbývá jen scénář „admin si hranici přepsal ručně".
     *
     * Případný override z tabulky `tax_constants` se pro pokryté roky ignoruje
     * ZÁMĚRNĚ: dvě administrátorské cesty k téže hranici by vrátily přesně ten
     * rozpor, který tahle změna odstraňuje.
     *
     * @param array<string, mixed> $constants
     * @return array<string, mixed>
     */
    private static function withDppWithholdingThreshold(array $constants, int $year): array
    {
        $thresholdMinor = self::rulesetDppWithholdingThresholdMinor($year);
        if ($thresholdMinor === null) {
            return $constants;
        }
        $constants['dpp_withholding_limit'] = $thresholdMinor / 100;
        // Ruleset existuje až od roku 2026, tedy výhradně pro znění § 6 odst. 4
        // písm. a) ZDP po novele č. 470/2024 Sb. („nedosáhne") — hranice je ostrá.
        $constants['dpp_withholding_limit_inclusive'] = false;

        return $constants;
    }

    /**
     * Rozhodná částka v haléřích, nebo `null` pro roky bez mzdového rulesetu.
     *
     * Ročníky, které registry drží, se čtou z něj — jinak by táž hranice žila
     * na dvou místech a rozešla by se. Rok 2024 ruleset nemá (a mít nebude:
     * do 31. 12. 2024 zněl § 6 odst. 4 ZDP „nepřesáhne 10 000 Kč“, tedy pevná
     * částka s NEOSTRÝM operátorem, kterou dnešní klíč `*.threshold` neumí
     * vyjádřit) a hodnotu si drží sám v {@see self::TABLE}.
     */
    private static function rulesetDppWithholdingThresholdMinor(int $year): ?int
    {
        /** @var array<int, int|null> $cache */
        static $cache = [];
        if (array_key_exists($year, $cache)) {
            return $cache[$year];
        }

        $cache[$year] = null;
        if (self::hasPayrollRuleset($year)) {
            $ruleset = CzechPayrollRulesets::provider()->forDate(
                PayrollRulesetDomain::IncomeTax,
                sprintf('%04d-01-01', $year),
            );
            $value = $ruleset->parameters['dpp.withholding.threshold'] ?? null;
            if ($value === null || $value->type !== 'money_minor' || !is_int($value->value)) {
                throw new \DomainException(
                    'Mzdový ruleset pro rok ' . $year . ' nenese peněžní parametr '
                    . '`dpp.withholding.threshold`. Bez něj nelze určit hranici srážkové '
                    . 'daně z DPP — doplňte parametr v Mzdy → Legislativní pravidla.',
                );
            }
            $cache[$year] = $value->value;
        }

        return $cache[$year];
    }

    public static function availableYears(): array
    {
        return array_keys(self::TABLE);
    }

    /**
     * Sazby pojistného a zálohové daně ze závislé činnosti (§6 ZDP) pro rok 2024.
     *
     *  - `employee_social` 7,1 % = 6,5 % důchodové (§7 z. 589/1992) + 0,6 % nemocenské,
     *    které zaměstnanci platí nově od 1. 1. 2024 (novela z. 349/2023 Sb.)
     *  - `employee_health` 4,5 % / `employer_health` 9,0 %, dohromady `health_total`
     *    13,5 % z vyměřovacího základu (§2 z. 592/1992)
     *  - `employer_social` 24,8 % — sazba § 7 odst. 1 PÍSM. a), ostatní zaměstnanci
     *  - `advance_tax` 15 % / `advance_tax_high` 23 % — progresivní zálohová daň
     *    (§38h odst. 2 ZDP). Vyšší sazbou se daní jen ČÁST základu nad měsíční hranicí
     *    `advance_tax_high_threshold`, ne celý základ.
     *
     * ── Proč jen 2024 ──────────────────────────────────────────────────────────
     * Do 8/2026 se tahle sada sdílela pro 2024–2026 a byla druhou, nezávislou
     * kopií toho, co drží mzdový ruleset. Pro roky, které ruleset pokrývá, ji
     * proto nahradilo zrcadlení ({@see self::withPayrollRulesetConstants()}).
     * Rok 2026 ruleset má, rok 2024 ne a mít nebude — je uzavřený a jeho
     * výsledky jsou porovnané s reálným deníkem účetní, takže si hodnoty drží
     * sám. Kdyby ruleset někdy přibyl i pro 2024, tahle konstanta zmizí.
     *
     * Kategorie § 5a odst. 1 písm. b) 29,8 % a písm. c) 27,8 % se sem dostat
     * NESMÍ: starší modul mzdové rekapitulace nemá zaměstnance ani evidenci
     * zařazení, takže kategorii nemá čím doložit a hádat ji je horší než ji
     * neznat ({@see \MyInvoice\Service\Payroll\SocialInsurance\SocialEmployerRateCategory::Unverified}).
     * Kdo potřebuje kategorie, slevu § 7a nebo strop § 15a per zaměstnanec,
     * musí použít modul Mzdy. Hlídá to `TaxConstantsPayrollRatesMatchRulesetTest`.
     */
    private const PAYROLL_2024 = [
        'employee_social' => 0.071,
        'employee_health' => 0.045,
        'employer_social' => 0.248,
        'employer_health' => 0.090,
        'health_total'    => 0.135,
        'advance_tax'     => 0.15,
        'advance_tax_high' => 0.23,
    ];

    /**
     * Sazby ze závislé činnosti pro historické ročníky 2019–2023 (před novelou
     * 349/2023 Sb.): zaměstnanec 6,5 % jen důchodové (nemocenské zaměstnanců až od
     * 2024), zdravotní 4,5 % + 9 %, zaměstnavatel § 7 odst. 1 písm. a) 24,8 %.
     * Sada nese hodnotu platnou k 1. 1. roku, stejně jako zrcadlení rulesetu — proto
     * 2019 zaměstnavatel 25 % (od 1. 7. 2019 24,8 %, zák. 32/2019 Sb. snížil
     * nemocenské z 2,3 na 2,1 %).
     *
     * 2019–2020 byla základem zálohy SUPERHRUBÁ mzda (§ 6 odst. 12 ZDP ve znění do
     * 31. 12. 2020) a nad 4× průměrné mzdy se přičítalo solidární zvýšení 7 % z hrubé
     * mzdy. Příznak `super_gross_base` nese ten rozdíl jako data;
     * {@see \MyInvoice\Service\Accounting\Payroll\PayrollCalculator} umí jen hrubou
     * mzdu, takový ročník proto odmítne místo tichého výpočtu jiné zálohy.
     */
    private const PAYROLL_2019 = [
        'employee_social' => 0.065,
        'employee_health' => 0.045,
        'employer_social' => 0.25,
        'employer_health' => 0.090,
        'health_total'    => 0.135,
        'advance_tax'     => 0.15,
        'advance_tax_high' => 0.22,
        'super_gross_base' => true,
    ];

    private const PAYROLL_2020 = [
        'employee_social' => 0.065,
        'employee_health' => 0.045,
        'employer_social' => 0.248,
        'employer_health' => 0.090,
        'health_total'    => 0.135,
        'advance_tax'     => 0.15,
        'advance_tax_high' => 0.22,
        'super_gross_base' => true,
    ];

    /** Od 2021 záloha z hrubé mzdy, 15 % / 23 % nad 4× průměrné mzdy (zák. 609/2020 Sb.). */
    private const PAYROLL_2021_2023 = [
        'employee_social' => 0.065,
        'employee_health' => 0.045,
        'employer_social' => 0.248,
        'employer_health' => 0.090,
        'health_total'    => 0.135,
        'advance_tax'     => 0.15,
        'advance_tax_high' => 0.23,
    ];

    private const TABLE = [
        // ── Historické ročníky 2019–2023 (import účetnictví z dřívějších systémů) ──
        // Hodnoty podle znění platného k 1. 1. daného roku; změna uprostřed roku je
        // u dotčeného klíče v komentáři. Průměrná mzda (NV o VVZ): 2019 32 699,
        // 2020 34 835, 2021 35 441, 2022 38 911, 2023 40 324 Kč. Do 2023 dále platilo:
        // minimální VZ OSVČ hlavní 25 % / vedlejší 10 % průměrné mzdy (měsíčně nahoru
        // na Kč, ročně × 12), vyměřovací základ 50 % zisku, hranice vyšší sazby
        // 48× průměrné mzdy (4× měsíčně u záloh), DPPO 19 %, registrační limit DPH
        // 1 000 000 Kč za 12 měsíců, čtvrtletní období DPH do obratu 10 mil. Kč,
        // snížené sazby DPH 15 % a 10 % (klíč `vat_rate_reduced` nese první z nich).
        //
        // Klíče pro instituty zavedené později (§ 46 odst. 1 písm. i) a § 74b ZDPH,
        // lhůta § 94 v pracovních dnech — vše od 2025) nesou hodnotu roku 2024 jen kvůli
        // úplnosti sady. Konzumenti je pro starší ročníky nepoužijí: registrační služba
        // vrací `applicable = false` (limity se rovnají) a korekce se dělají v běžném období.
        2019 => [
            'year' => 2019,
            // Paušální režim (§ 2a ZDP) zavedl až zák. 540/2020 Sb. od 2021. Prázdný
            // rozvrh znamená „režim neexistoval", ne nulovou zálohu.
            'pausal_monthly' => [],
            'band_ceilings' => [],
            'credit_taxpayer' => 24840,
            'credit_spouse'   => 24840,
            'credit_disability_12' => 2520,
            'credit_disability_3'  => 5040,
            'credit_ztpp'          => 16140,
            'child_credits'   => [15204, 19404, 24204],
            // § 35c odst. 3 — bonus nejméně 100 Kč; do 2020 také nejvýše 60 300 Kč ročně
            // (strop zrušen od 2021, sada pro něj klíč nemá).
            'child_bonus_min' => 100,
            'minimum_wage' => 13350,
            'payroll' => self::PAYROLL_2019,
            // § 38h odst. 2 (do 2020) — solidární zvýšení zálohy nad 4× průměrné mzdy.
            'advance_tax_high_threshold' => 130796, // 4 × 32 699

            'child_bonus_min_income' => 80100, // 6× minimální mzda
            'spouse_income_limit' => 68000,
            'spouse_child_max_age' => 3,
            'fixed_asset_limit' => 40000, // 80 000 Kč až od 2021 (zák. 609/2020 Sb.)
            // § 38g odst. 1 a 2 ZDP ve znění do 2022.
            'filing_duty_income_limit' => 15000,
            'filing_duty_other_income_limit' => 6000,
            'separate_base_rate' => 0.15,
            'transition_receivables_max_years' => 9,
            'tax_loss_carry_years' => 5,
            ...self::NONPROFIT_REDUCTION_V1,
            // Zpětné uplatnění ztráty (zák. 299/2020 Sb.) šlo i DO roku 2019 — sada se
            // čte za rok, od jehož základu se ztráta odečítá.
            'tax_loss_carryback_years' => 2,
            'tax_loss_carryback_limit' => 30000000,
            'tax_rate_low'        => 0.15,
            // Do 2020 solidární zvýšení daně 7 % (§ 16a ZDP) nad 48× průměrné mzdy, tedy
            // mezní sazba 22 %. U samotného § 7 to sedí přesně; zvýšení se ale počítalo
            // jen z úhrnu § 6 (ze superhrubé mzdy) a § 7, ne z celého základu.
            'tax_rate_high'       => 0.22,
            'tax_high_threshold'  => 1569552, // 48 × 32 699
            'social_rate'         => 0.292,
            'health_rate'         => 0.135,
            'social_assessment_pct' => 0.50,
            'health_assessment_pct' => 0.50,
            'social_min_base_main'      => 98100,   // 8 175 × 12
            'social_min_base_secondary' => 39240,   // 3 270 × 12
            'social_max_base'           => 1569552, // 48 × 32 699
            'social_secondary_participation_threshold' => 78476,
            'health_min_base'           => 196194,  // 50 % × 32 699 × 12
            'expense_caps' => [30 => 600000, 40 => 800000, 60 => 1200000, 80 => 1600000],
            // Strop 150 000 Kč platí jen pro bytovou potřebu obstaranou od 2021.
            'mortgage_cap' => 300000,
            'mortgage_cap_pre2021' => 300000,
            'mortgage_pre2021_cutoff' => '2020-12-31',
            // Do 2023 dva SAMOSTATNÉ stropy po 24 000 Kč (penzijní produkty / soukromé
            // životní pojištění), společný strop 48 000 Kč až od 2024. Kalkulátory
            // modelují jen společný strop — životní pojištění vedle penzijka proto
            // uplatní méně, než zákon dovoloval.
            'pension_cap'  => 24000,
            'vat_limit_low'  => 1000000,
            'vat_limit_high' => 1000000,
            'vat_rate_standard' => 21.0,
            'penalty_repo_surcharge_points' => 8.0,
            'vat_quarterly_turnover_limit' => 10000000,
            'vat_rate_reduced'  => 15.0,
            'kh_item_threshold' => 10000,
            'cash_payment_limit' => 270000,
            'vat_coefficient_full_threshold_pct' => 95,
            // Do 30. 6. 2021 platil práh 10 000 EUR jen pro telekomunikační, vysílací
            // a elektronické služby (MOSS); zasílání zboží mělo prahy jednotlivých států.
            'oss_threshold_eur' => 10000,
            'bad_debt_provision_8a_50pct_months' => 18,
            'bad_debt_provision_8a_100pct_months' => 30,
            'bad_debt_provision_8c_months' => 12,
            'bad_debt_provision_8c_limit' => 30000,
            'receivable_limitation_warning_months' => 36,
            'bad_debt_small_receivable_limit' => 10000,
            'bad_debt_small_receivable_debtor_year_limit' => 20000,
            'bad_debt_small_receivable_months' => 6,
            'unpaid_liability_aging_months' => 30,
            'advance_employment_exempt_share' => 0.50,
            'advance_employment_half_share' => 0.15,
            's74b_aging_months' => 6,
            's79_claim_window_months' => 12,
            'vat_adjustment_period_years' => [5, 10],
            'vat_adjustment_tolerance_points' => 10,
            'assessment_period_years' => 3,
            'simplified_document_limit_with_vat' => 10000,
            'oss_evidence_retention_years' => 10,
            // § 94 odst. 1 do 2024: přihláška do 15 dnů po skončení měsíce překročení.
            'vat_registration_application_deadline_working_days' => 10,
            'corporate_tax_rate' => 0.19,
            'withholding_rate'   => 0.15,
            'dpp_withholding_limit' => 10000,
            'dpp_withholding_limit_inclusive' => true,
            'author_fee_withholding_limit' => 10000,
            // Do 30. 6. 2019 2,3 %, od 1. 7. 2019 2,1 % (zák. 32/2019 Sb.).
            'sickness_rate'             => 0.023,
            'sickness_min_monthly_base' => 6000,
            'sickness_participation_threshold' => 3000,
            // Zvýšený strop 30 % platí až od 2020 (zák. 299/2020 Sb.).
            'donation_cap_po_pct' => 0.10,
            'donation_cap_fo_pct' => 0.15,
            'donation_min_fo'     => 1000,
            'donation_min_fo_pct' => 0.02,
            'donation_min_po' => 2000,
            'disabled_employee_credit'        => 18000,
            'disabled_employee_credit_severe' => 60000,
            'advance_threshold_low'  => 30000,
            'advance_threshold_high' => 150000,
            'advance_semiannual_rate' => 0.40,
            'advance_quarterly_rate' => 0.25,
            'advance_rounding_step' => 100,
            'advance_semiannual_months' => [6, 12],
            'advance_quarterly_months' => [3, 6, 9, 12],
            // Strop 2 mil. Kč u M1 zavedl až zák. 349/2023 Sb. pro vozidla pořízená od
            // 2024. Nula = v roce strop neexistoval (strategie odpisů pak nekrátí).
            'm1_depreciation_limit' => 0,
            // Okno mimořádných odpisů bezemisních vozidel (od 2024) pořízení v tomto
            // roce nezahrnuje. Mimořádné odpisy 1. a 2. skupiny pro majetek pořízený
            // 2020–2023 (zák. 299/2020 Sb. a navazující prodloužení) aplikace nemodeluje.
            'extraordinary_depreciation' => ['eligible_from' => '2024-01-01', 'eligible_to' => '2028-12-31', 'total_months' => 24, 'phase1_months' => 12, 'phase1_share' => 0.60],
            'depreciation_straight_rates' => [
                'basic' => [1 => [20.0,40.0,33.3], 2 => [11.0,22.25,20.0], 3 => [5.5,10.5,10.0], 4 => [2.15,5.15,5.0], 5 => [1.4,3.4,3.4], 6 => [1.02,2.02,2.0]],
                'p20' => [1 => [40.0,30.0,33.3], 2 => [31.0,17.25,20.0], 3 => [24.4,8.4,10.0]],
                'p15' => [1 => [35.0,32.5,33.3], 2 => [26.0,18.5,20.0], 3 => [19.0,9.0,10.0]],
                'p10' => [1 => [30.0,35.0,33.3], 2 => [21.0,19.75,20.0], 3 => [15.4,9.4,10.0]],
            ],
            'depreciation_accelerated_coefficients' => [1 => [3,4,3], 2 => [5,6,5], 3 => [10,11,10], 4 => [20,21,20], 5 => [30,31,30], 6 => [50,51,50]],
            // § 1b zákona o účetnictví před zvýšením limitů pro účetní období od 2024.
            'entity_category_thresholds' => [
                'micro' => ['assets_net' => 9000000, 'net_turnover' => 18000000, 'employees' => 10],
                'small' => ['assets_net' => 100000000, 'net_turnover' => 200000000, 'employees' => 50],
                'medium' => ['assets_net' => 500000000, 'net_turnover' => 1000000000, 'employees' => 250],
            ],
            // Prodloužení lhůty o měsíc při elektronickém podání (§ 136 DŘ) platí až pro
            // přiznání za 2020, přehledy pojišťovnám se počítají od lhůty přiznání.
            // Lhůty za rok 2019 navíc posunula opatření k epidemii (prominutí do 1. 7. 2020).
            'filing_deadlines' => ['dpfo_paper' => '04-01', 'dpfo_electronic' => '04-01', 'advisor' => '07-01', 'insurance_electronic' => '05-01', 'insurance_advisor' => '08-01', 'health_advance_day' => 8, 'tax_advance_day' => 15],
            'rounding_base_po' => 1000,
            'rounding_base_fo' => 100,
        ],
        2020 => [
            'year' => 2020,
            'pausal_monthly' => [],
            'band_ceilings' => [],
            'credit_taxpayer' => 24840,
            'credit_spouse'   => 24840,
            'credit_disability_12' => 2520,
            'credit_disability_3'  => 5040,
            'credit_ztpp'          => 16140,
            'child_credits'   => [15204, 19404, 24204],
            'child_bonus_min' => 100,
            'minimum_wage' => 14600,
            'payroll' => self::PAYROLL_2020,
            'advance_tax_high_threshold' => 139340, // 4 × 34 835

            'child_bonus_min_income' => 87600,
            'spouse_income_limit' => 68000,
            'spouse_child_max_age' => 3,
            // Přechodné ustanovení zák. 609/2020 Sb. dovolilo u majetku pořízeného v roce
            // 2020 zvolit už limit 80 000 Kč; zákonná výchozí hodnota roku je 40 000 Kč.
            'fixed_asset_limit' => 40000,
            'filing_duty_income_limit' => 15000,
            'filing_duty_other_income_limit' => 6000,
            'separate_base_rate' => 0.15,
            'transition_receivables_max_years' => 9,
            'tax_loss_carry_years' => 5,
            ...self::NONPROFIT_REDUCTION_V1,
            'tax_loss_carryback_years' => 2,
            'tax_loss_carryback_limit' => 30000000,
            'tax_rate_low'        => 0.15,
            'tax_rate_high'       => 0.22, // solidární zvýšení, viz rok 2019
            'tax_high_threshold'  => 1672080, // 48 × 34 835
            'social_rate'         => 0.292,
            'health_rate'         => 0.135,
            'social_assessment_pct' => 0.50,
            'health_assessment_pct' => 0.50,
            'social_min_base_main'      => 104508,  // 8 709 × 12
            'social_min_base_secondary' => 41808,   // 3 484 × 12
            'social_max_base'           => 1672080, // 48 × 34 835
            'social_secondary_participation_threshold' => 83603,
            'health_min_base'           => 209010,  // 50 % × 34 835 × 12
            'expense_caps' => [30 => 600000, 40 => 800000, 60 => 1200000, 80 => 1600000],
            'mortgage_cap' => 300000,
            'mortgage_cap_pre2021' => 300000,
            'mortgage_pre2021_cutoff' => '2020-12-31',
            'pension_cap'  => 24000, // dva samostatné stropy, viz rok 2019
            'vat_limit_low'  => 1000000,
            'vat_limit_high' => 1000000,
            'vat_rate_standard' => 21.0,
            'penalty_repo_surcharge_points' => 8.0,
            'vat_quarterly_turnover_limit' => 10000000,
            'vat_rate_reduced'  => 15.0,
            'kh_item_threshold' => 10000,
            'cash_payment_limit' => 270000,
            'vat_coefficient_full_threshold_pct' => 95,
            'oss_threshold_eur' => 10000,
            'bad_debt_provision_8a_50pct_months' => 18,
            'bad_debt_provision_8a_100pct_months' => 30,
            'bad_debt_provision_8c_months' => 12,
            'bad_debt_provision_8c_limit' => 30000,
            'receivable_limitation_warning_months' => 36,
            'bad_debt_small_receivable_limit' => 10000,
            'bad_debt_small_receivable_debtor_year_limit' => 20000,
            'bad_debt_small_receivable_months' => 6,
            'unpaid_liability_aging_months' => 30,
            'advance_employment_exempt_share' => 0.50,
            'advance_employment_half_share' => 0.15,
            's74b_aging_months' => 6,
            's79_claim_window_months' => 12,
            'vat_adjustment_period_years' => [5, 10],
            'vat_adjustment_tolerance_points' => 10,
            'assessment_period_years' => 3,
            'simplified_document_limit_with_vat' => 10000,
            'oss_evidence_retention_years' => 10,
            'vat_registration_application_deadline_working_days' => 10,
            'corporate_tax_rate' => 0.19,
            'withholding_rate'   => 0.15,
            'dpp_withholding_limit' => 10000,
            'dpp_withholding_limit_inclusive' => true,
            'author_fee_withholding_limit' => 10000,
            'sickness_rate'             => 0.021,
            'sickness_min_monthly_base' => 6000,
            'sickness_participation_threshold' => 3000,
            'donation_cap_po_pct' => 0.30,
            'donation_cap_fo_pct' => 0.30,
            'donation_min_fo'     => 1000,
            'donation_min_fo_pct' => 0.02,
            'donation_min_po' => 2000,
            'disabled_employee_credit'        => 18000,
            'disabled_employee_credit_severe' => 60000,
            'advance_threshold_low'  => 30000,
            'advance_threshold_high' => 150000,
            'advance_semiannual_rate' => 0.40,
            'advance_quarterly_rate' => 0.25,
            'advance_rounding_step' => 100,
            'advance_semiannual_months' => [6, 12],
            'advance_quarterly_months' => [3, 6, 9, 12],
            'm1_depreciation_limit' => 0,
            'extraordinary_depreciation' => ['eligible_from' => '2024-01-01', 'eligible_to' => '2028-12-31', 'total_months' => 24, 'phase1_months' => 12, 'phase1_share' => 0.60],
            'depreciation_straight_rates' => [
                'basic' => [1 => [20.0,40.0,33.3], 2 => [11.0,22.25,20.0], 3 => [5.5,10.5,10.0], 4 => [2.15,5.15,5.0], 5 => [1.4,3.4,3.4], 6 => [1.02,2.02,2.0]],
                'p20' => [1 => [40.0,30.0,33.3], 2 => [31.0,17.25,20.0], 3 => [24.4,8.4,10.0]],
                'p15' => [1 => [35.0,32.5,33.3], 2 => [26.0,18.5,20.0], 3 => [19.0,9.0,10.0]],
                'p10' => [1 => [30.0,35.0,33.3], 2 => [21.0,19.75,20.0], 3 => [15.4,9.4,10.0]],
            ],
            'depreciation_accelerated_coefficients' => [1 => [3,4,3], 2 => [5,6,5], 3 => [10,11,10], 4 => [20,21,20], 5 => [30,31,30], 6 => [50,51,50]],
            'entity_category_thresholds' => [
                'micro' => ['assets_net' => 9000000, 'net_turnover' => 18000000, 'employees' => 10],
                'small' => ['assets_net' => 100000000, 'net_turnover' => 200000000, 'employees' => 50],
                'medium' => ['assets_net' => 500000000, 'net_turnover' => 1000000000, 'employees' => 250],
            ],
            // První přiznání s lhůtou prodlouženou o měsíc při elektronickém podání:
            // 1. 5. 2021 byla sobota, přiznání tedy 3. 5. a přehled pojišťovně 3. 6. 2021.
            'filing_deadlines' => ['dpfo_paper' => '04-01', 'dpfo_electronic' => '05-01', 'advisor' => '07-01', 'insurance_electronic' => '06-03', 'insurance_advisor' => '08-01', 'health_advance_day' => 8, 'tax_advance_day' => 15],
            'rounding_base_po' => 1000,
            'rounding_base_fo' => 100,
        ],
        2021 => [
            'year' => 2021,
            // Paušální režim 2021–2022: jediná záloha pro všechny (5 469 Kč/měs) a limit
            // příjmů 1 000 000 Kč bez ohledu na výdajový paušál. Tři pásma až od 2023,
            // proto všechna pásma nesou tutéž zálohu i strop.
            'pausal_monthly' => [
                ['from' => '2021-01-01', 'band1' => 5469, 'band2' => 5469, 'band3' => 5469],
            ],
            'band_ceilings' => [
                30 => ['band1' => 1000000, 'band2' => 1000000, 'band3' => 1000000],
                40 => ['band1' => 1000000, 'band2' => 1000000, 'band3' => 1000000],
                60 => ['band1' => 1000000, 'band2' => 1000000, 'band3' => 1000000],
                80 => ['band1' => 1000000, 'band2' => 1000000, 'band3' => 1000000],
            ],
            'credit_taxpayer' => 27840, // zák. 609/2020 Sb.
            'credit_spouse'   => 24840,
            'credit_disability_12' => 2520,
            'credit_disability_3'  => 5040,
            'credit_ztpp'          => 16140,
            // Zvýšení na 2. a 3.+ dítě platí zpětně pro celý rok 2021.
            'child_credits'   => [15204, 22320, 27840],
            'child_bonus_min' => 100,
            'minimum_wage' => 15200,
            'payroll' => self::PAYROLL_2021_2023,
            'advance_tax_high_threshold' => 141764, // 4 × 35 441

            'child_bonus_min_income' => 91200,
            'spouse_income_limit' => 68000,
            'spouse_child_max_age' => 3,
            'fixed_asset_limit' => 80000,
            'filing_duty_income_limit' => 15000,
            'filing_duty_other_income_limit' => 6000,
            'separate_base_rate' => 0.15,
            'transition_receivables_max_years' => 9,
            'tax_loss_carry_years' => 5,
            ...self::NONPROFIT_REDUCTION_V1,
            'tax_loss_carryback_years' => 2,
            'tax_loss_carryback_limit' => 30000000,
            'tax_rate_low'        => 0.15,
            'tax_rate_high'       => 0.23, // od 2021, superhrubá mzda zrušena
            'tax_high_threshold'  => 1701168, // 48 × 35 441
            'social_rate'         => 0.292,
            'health_rate'         => 0.135,
            'social_assessment_pct' => 0.50,
            'health_assessment_pct' => 0.50,
            'social_min_base_main'      => 106332,  // 8 861 × 12
            'social_min_base_secondary' => 42540,   // 3 545 × 12
            'social_max_base'           => 1701168, // 48 × 35 441
            'social_secondary_participation_threshold' => 85058,
            'health_min_base'           => 212646,  // 50 % × 35 441 × 12
            'expense_caps' => [30 => 600000, 40 => 800000, 60 => 1200000, 80 => 1600000],
            'mortgage_cap' => 150000,
            'mortgage_cap_pre2021' => 300000,
            'mortgage_pre2021_cutoff' => '2020-12-31',
            'pension_cap'  => 24000, // dva samostatné stropy, viz rok 2019
            'vat_limit_low'  => 1000000,
            'vat_limit_high' => 1000000,
            'vat_rate_standard' => 21.0,
            'penalty_repo_surcharge_points' => 8.0,
            'vat_quarterly_turnover_limit' => 10000000,
            'vat_rate_reduced'  => 15.0,
            'kh_item_threshold' => 10000,
            'cash_payment_limit' => 270000,
            'vat_coefficient_full_threshold_pct' => 95,
            'oss_threshold_eur' => 10000, // OSS od 1. 7. 2021
            'bad_debt_provision_8a_50pct_months' => 18,
            'bad_debt_provision_8a_100pct_months' => 30,
            'bad_debt_provision_8c_months' => 12,
            'bad_debt_provision_8c_limit' => 30000,
            'receivable_limitation_warning_months' => 36,
            'bad_debt_small_receivable_limit' => 10000,
            'bad_debt_small_receivable_debtor_year_limit' => 20000,
            'bad_debt_small_receivable_months' => 6,
            'unpaid_liability_aging_months' => 30,
            'advance_employment_exempt_share' => 0.50,
            'advance_employment_half_share' => 0.15,
            's74b_aging_months' => 6,
            's79_claim_window_months' => 12,
            'vat_adjustment_period_years' => [5, 10],
            'vat_adjustment_tolerance_points' => 10,
            'assessment_period_years' => 3,
            'simplified_document_limit_with_vat' => 10000,
            'oss_evidence_retention_years' => 10,
            'vat_registration_application_deadline_working_days' => 10,
            'corporate_tax_rate' => 0.19,
            'withholding_rate'   => 0.15,
            'dpp_withholding_limit' => 10000,
            'dpp_withholding_limit_inclusive' => true,
            'author_fee_withholding_limit' => 10000,
            'sickness_rate'             => 0.021,
            'sickness_min_monthly_base' => 7000,
            'sickness_participation_threshold' => 3500,
            'donation_cap_po_pct' => 0.30,
            'donation_cap_fo_pct' => 0.30,
            'donation_min_fo'     => 1000,
            'donation_min_fo_pct' => 0.02,
            'donation_min_po' => 2000,
            'disabled_employee_credit'        => 18000,
            'disabled_employee_credit_severe' => 60000,
            'advance_threshold_low'  => 30000,
            'advance_threshold_high' => 150000,
            'advance_semiannual_rate' => 0.40,
            'advance_quarterly_rate' => 0.25,
            'advance_rounding_step' => 100,
            'advance_semiannual_months' => [6, 12],
            'advance_quarterly_months' => [3, 6, 9, 12],
            'm1_depreciation_limit' => 0,
            'extraordinary_depreciation' => ['eligible_from' => '2024-01-01', 'eligible_to' => '2028-12-31', 'total_months' => 24, 'phase1_months' => 12, 'phase1_share' => 0.60],
            'depreciation_straight_rates' => [
                'basic' => [1 => [20.0,40.0,33.3], 2 => [11.0,22.25,20.0], 3 => [5.5,10.5,10.0], 4 => [2.15,5.15,5.0], 5 => [1.4,3.4,3.4], 6 => [1.02,2.02,2.0]],
                'p20' => [1 => [40.0,30.0,33.3], 2 => [31.0,17.25,20.0], 3 => [24.4,8.4,10.0]],
                'p15' => [1 => [35.0,32.5,33.3], 2 => [26.0,18.5,20.0], 3 => [19.0,9.0,10.0]],
                'p10' => [1 => [30.0,35.0,33.3], 2 => [21.0,19.75,20.0], 3 => [15.4,9.4,10.0]],
            ],
            'depreciation_accelerated_coefficients' => [1 => [3,4,3], 2 => [5,6,5], 3 => [10,11,10], 4 => [20,21,20], 5 => [30,31,30], 6 => [50,51,50]],
            'entity_category_thresholds' => [
                'micro' => ['assets_net' => 9000000, 'net_turnover' => 18000000, 'employees' => 10],
                'small' => ['assets_net' => 100000000, 'net_turnover' => 200000000, 'employees' => 50],
                'medium' => ['assets_net' => 500000000, 'net_turnover' => 1000000000, 'employees' => 250],
            ],
            'filing_deadlines' => ['dpfo_paper' => '04-01', 'dpfo_electronic' => '05-02', 'advisor' => '07-01', 'insurance_electronic' => '06-02', 'insurance_advisor' => '08-01', 'health_advance_day' => 8, 'tax_advance_day' => 15],
            'rounding_base_po' => 1000,
            'rounding_base_fo' => 100,
        ],
        2022 => [
            'year' => 2022,
            'pausal_monthly' => [
                ['from' => '2022-01-01', 'band1' => 5994, 'band2' => 5994, 'band3' => 5994],
            ],
            'band_ceilings' => [
                30 => ['band1' => 1000000, 'band2' => 1000000, 'band3' => 1000000],
                40 => ['band1' => 1000000, 'band2' => 1000000, 'band3' => 1000000],
                60 => ['band1' => 1000000, 'band2' => 1000000, 'band3' => 1000000],
                80 => ['band1' => 1000000, 'band2' => 1000000, 'band3' => 1000000],
            ],
            // Zvýšeno zpětně pro celý rok 2022.
            'credit_taxpayer' => 30840,
            'credit_spouse'   => 24840,
            'credit_disability_12' => 2520,
            'credit_disability_3'  => 5040,
            'credit_ztpp'          => 16140,
            'child_credits'   => [15204, 22320, 27840],
            'child_bonus_min' => 100,
            'minimum_wage' => 16200,
            'payroll' => self::PAYROLL_2021_2023,
            'advance_tax_high_threshold' => 155644, // 4 × 38 911

            'child_bonus_min_income' => 97200,
            'spouse_income_limit' => 68000,
            'spouse_child_max_age' => 3,
            'fixed_asset_limit' => 80000,
            'filing_duty_income_limit' => 15000,
            'filing_duty_other_income_limit' => 6000,
            'separate_base_rate' => 0.15,
            'transition_receivables_max_years' => 9,
            'tax_loss_carry_years' => 5,
            ...self::NONPROFIT_REDUCTION_V1,
            'tax_loss_carryback_years' => 2,
            'tax_loss_carryback_limit' => 30000000,
            'tax_rate_low'        => 0.15,
            'tax_rate_high'       => 0.23,
            'tax_high_threshold'  => 1867728, // 48 × 38 911
            'social_rate'         => 0.292,
            'health_rate'         => 0.135,
            'social_assessment_pct' => 0.50,
            'health_assessment_pct' => 0.50,
            'social_min_base_main'      => 116736,  // 9 728 × 12
            'social_min_base_secondary' => 46704,   // 3 892 × 12
            'social_max_base'           => 1867728, // 48 × 38 911
            'social_secondary_participation_threshold' => 93387,
            'health_min_base'           => 233466,  // 50 % × 38 911 × 12
            'expense_caps' => [30 => 600000, 40 => 800000, 60 => 1200000, 80 => 1600000],
            'mortgage_cap' => 150000,
            'mortgage_cap_pre2021' => 300000,
            'mortgage_pre2021_cutoff' => '2020-12-31',
            'pension_cap'  => 24000, // dva samostatné stropy, viz rok 2019
            'vat_limit_low'  => 1000000,
            'vat_limit_high' => 1000000,
            'vat_rate_standard' => 21.0,
            'penalty_repo_surcharge_points' => 8.0,
            'vat_quarterly_turnover_limit' => 10000000,
            'vat_rate_reduced'  => 15.0,
            'kh_item_threshold' => 10000,
            'cash_payment_limit' => 270000,
            'vat_coefficient_full_threshold_pct' => 95,
            'oss_threshold_eur' => 10000,
            'bad_debt_provision_8a_50pct_months' => 18,
            'bad_debt_provision_8a_100pct_months' => 30,
            'bad_debt_provision_8c_months' => 12,
            'bad_debt_provision_8c_limit' => 30000,
            'receivable_limitation_warning_months' => 36,
            'bad_debt_small_receivable_limit' => 10000,
            'bad_debt_small_receivable_debtor_year_limit' => 20000,
            'bad_debt_small_receivable_months' => 6,
            'unpaid_liability_aging_months' => 30,
            'advance_employment_exempt_share' => 0.50,
            'advance_employment_half_share' => 0.15,
            's74b_aging_months' => 6,
            's79_claim_window_months' => 12,
            'vat_adjustment_period_years' => [5, 10],
            'vat_adjustment_tolerance_points' => 10,
            'assessment_period_years' => 3,
            'simplified_document_limit_with_vat' => 10000,
            'oss_evidence_retention_years' => 10,
            'vat_registration_application_deadline_working_days' => 10,
            'corporate_tax_rate' => 0.19,
            'withholding_rate'   => 0.15,
            'dpp_withholding_limit' => 10000,
            'dpp_withholding_limit_inclusive' => true,
            'author_fee_withholding_limit' => 10000,
            'sickness_rate'             => 0.021,
            'sickness_min_monthly_base' => 7000,
            'sickness_participation_threshold' => 3500,
            'donation_cap_po_pct' => 0.30,
            'donation_cap_fo_pct' => 0.30,
            'donation_min_fo'     => 1000,
            'donation_min_fo_pct' => 0.02,
            'donation_min_po' => 2000,
            'disabled_employee_credit'        => 18000,
            'disabled_employee_credit_severe' => 60000,
            'advance_threshold_low'  => 30000,
            'advance_threshold_high' => 150000,
            'advance_semiannual_rate' => 0.40,
            'advance_quarterly_rate' => 0.25,
            'advance_rounding_step' => 100,
            'advance_semiannual_months' => [6, 12],
            'advance_quarterly_months' => [3, 6, 9, 12],
            'm1_depreciation_limit' => 0,
            'extraordinary_depreciation' => ['eligible_from' => '2024-01-01', 'eligible_to' => '2028-12-31', 'total_months' => 24, 'phase1_months' => 12, 'phase1_share' => 0.60],
            'depreciation_straight_rates' => [
                'basic' => [1 => [20.0,40.0,33.3], 2 => [11.0,22.25,20.0], 3 => [5.5,10.5,10.0], 4 => [2.15,5.15,5.0], 5 => [1.4,3.4,3.4], 6 => [1.02,2.02,2.0]],
                'p20' => [1 => [40.0,30.0,33.3], 2 => [31.0,17.25,20.0], 3 => [24.4,8.4,10.0]],
                'p15' => [1 => [35.0,32.5,33.3], 2 => [26.0,18.5,20.0], 3 => [19.0,9.0,10.0]],
                'p10' => [1 => [30.0,35.0,33.3], 2 => [21.0,19.75,20.0], 3 => [15.4,9.4,10.0]],
            ],
            'depreciation_accelerated_coefficients' => [1 => [3,4,3], 2 => [5,6,5], 3 => [10,11,10], 4 => [20,21,20], 5 => [30,31,30], 6 => [50,51,50]],
            'entity_category_thresholds' => [
                'micro' => ['assets_net' => 9000000, 'net_turnover' => 18000000, 'employees' => 10],
                'small' => ['assets_net' => 100000000, 'net_turnover' => 200000000, 'employees' => 50],
                'medium' => ['assets_net' => 500000000, 'net_turnover' => 1000000000, 'employees' => 250],
            ],
            'filing_deadlines' => ['dpfo_paper' => '04-01', 'dpfo_electronic' => '05-02', 'advisor' => '07-01', 'insurance_electronic' => '06-02', 'insurance_advisor' => '08-03', 'health_advance_day' => 8, 'tax_advance_day' => 15],
            'rounding_base_po' => 1000,
            'rounding_base_fo' => 100,
        ],
        2023 => [
            'year' => 2023,
            // Tři pásma od 2023 (zák. 366/2022 Sb.), podmínky pásem shodné s rokem 2024.
            'pausal_monthly' => [
                ['from' => '2023-01-01', 'band1' => 6208, 'band2' => 16000, 'band3' => 26000],
            ],
            'band_ceilings' => [
                30 => ['band1' => 1000000, 'band2' => 1500000, 'band3' => 2000000],
                40 => ['band1' => 1000000, 'band2' => 1500000, 'band3' => 2000000],
                60 => ['band1' => 1500000, 'band2' => 2000000, 'band3' => 2000000],
                80 => ['band1' => 2000000, 'band2' => 2000000, 'band3' => 2000000],
            ],
            'credit_taxpayer' => 30840,
            'credit_spouse'   => 24840,
            'credit_disability_12' => 2520,
            'credit_disability_3'  => 5040,
            'credit_ztpp'          => 16140,
            'child_credits'   => [15204, 22320, 27840],
            'child_bonus_min' => 100,
            'minimum_wage' => 17300,
            'payroll' => self::PAYROLL_2021_2023,
            'advance_tax_high_threshold' => 161296, // 4 × 40 324

            'child_bonus_min_income' => 103800,
            'spouse_income_limit' => 68000,
            'spouse_child_max_age' => 3,
            'fixed_asset_limit' => 80000,
            // § 38g odst. 1 a 2 ZDP — zvýšeno zák. 366/2022 Sb. poprvé za rok 2023.
            'filing_duty_income_limit' => 50000,
            'filing_duty_other_income_limit' => 20000,
            'separate_base_rate' => 0.15,
            'transition_receivables_max_years' => 9,
            'tax_loss_carry_years' => 5,
            ...self::NONPROFIT_REDUCTION_V1,
            'tax_loss_carryback_years' => 2,
            'tax_loss_carryback_limit' => 30000000,
            'tax_rate_low'        => 0.15,
            'tax_rate_high'       => 0.23,
            'tax_high_threshold'  => 1935552, // 48 × 40 324
            'social_rate'         => 0.292,
            'health_rate'         => 0.135,
            'social_assessment_pct' => 0.50,
            'health_assessment_pct' => 0.50,
            'social_min_base_main'      => 120972,  // 10 081 × 12
            'social_min_base_secondary' => 48396,   // 4 033 × 12
            'social_max_base'           => 1935552, // 48 × 40 324
            'social_secondary_participation_threshold' => 96777,
            'health_min_base'           => 241944,  // 50 % × 40 324 × 12
            'expense_caps' => [30 => 600000, 40 => 800000, 60 => 1200000, 80 => 1600000],
            'mortgage_cap' => 150000,
            'mortgage_cap_pre2021' => 300000,
            'mortgage_pre2021_cutoff' => '2020-12-31',
            'pension_cap'  => 24000, // dva samostatné stropy, viz rok 2019
            'vat_limit_low'  => 1000000,
            'vat_limit_high' => 1000000,
            'vat_rate_standard' => 21.0,
            'penalty_repo_surcharge_points' => 8.0,
            'vat_quarterly_turnover_limit' => 10000000,
            'vat_rate_reduced'  => 15.0,
            'kh_item_threshold' => 10000,
            'cash_payment_limit' => 270000,
            'vat_coefficient_full_threshold_pct' => 95,
            'oss_threshold_eur' => 10000,
            'bad_debt_provision_8a_50pct_months' => 18,
            'bad_debt_provision_8a_100pct_months' => 30,
            'bad_debt_provision_8c_months' => 12,
            'bad_debt_provision_8c_limit' => 30000,
            'receivable_limitation_warning_months' => 36,
            'bad_debt_small_receivable_limit' => 10000,
            'bad_debt_small_receivable_debtor_year_limit' => 20000,
            'bad_debt_small_receivable_months' => 6,
            'unpaid_liability_aging_months' => 30,
            'advance_employment_exempt_share' => 0.50,
            'advance_employment_half_share' => 0.15,
            's74b_aging_months' => 6,
            's79_claim_window_months' => 12,
            'vat_adjustment_period_years' => [5, 10],
            'vat_adjustment_tolerance_points' => 10,
            'assessment_period_years' => 3,
            'simplified_document_limit_with_vat' => 10000,
            'oss_evidence_retention_years' => 10,
            'vat_registration_application_deadline_working_days' => 10,
            'corporate_tax_rate' => 0.19,
            'withholding_rate'   => 0.15,
            'dpp_withholding_limit' => 10000,
            'dpp_withholding_limit_inclusive' => true,
            'author_fee_withholding_limit' => 10000,
            'sickness_rate'             => 0.021,
            'sickness_min_monthly_base' => 8000,
            'sickness_participation_threshold' => 4000,
            'donation_cap_po_pct' => 0.30,
            'donation_cap_fo_pct' => 0.30,
            'donation_min_fo'     => 1000,
            'donation_min_fo_pct' => 0.02,
            'donation_min_po' => 2000,
            'disabled_employee_credit'        => 18000,
            'disabled_employee_credit_severe' => 60000,
            'advance_threshold_low'  => 30000,
            'advance_threshold_high' => 150000,
            'advance_semiannual_rate' => 0.40,
            'advance_quarterly_rate' => 0.25,
            'advance_rounding_step' => 100,
            'advance_semiannual_months' => [6, 12],
            'advance_quarterly_months' => [3, 6, 9, 12],
            'm1_depreciation_limit' => 0,
            'extraordinary_depreciation' => ['eligible_from' => '2024-01-01', 'eligible_to' => '2028-12-31', 'total_months' => 24, 'phase1_months' => 12, 'phase1_share' => 0.60],
            'depreciation_straight_rates' => [
                'basic' => [1 => [20.0,40.0,33.3], 2 => [11.0,22.25,20.0], 3 => [5.5,10.5,10.0], 4 => [2.15,5.15,5.0], 5 => [1.4,3.4,3.4], 6 => [1.02,2.02,2.0]],
                'p20' => [1 => [40.0,30.0,33.3], 2 => [31.0,17.25,20.0], 3 => [24.4,8.4,10.0]],
                'p15' => [1 => [35.0,32.5,33.3], 2 => [26.0,18.5,20.0], 3 => [19.0,9.0,10.0]],
                'p10' => [1 => [30.0,35.0,33.3], 2 => [21.0,19.75,20.0], 3 => [15.4,9.4,10.0]],
            ],
            'depreciation_accelerated_coefficients' => [1 => [3,4,3], 2 => [5,6,5], 3 => [10,11,10], 4 => [20,21,20], 5 => [30,31,30], 6 => [50,51,50]],
            'entity_category_thresholds' => [
                'micro' => ['assets_net' => 9000000, 'net_turnover' => 18000000, 'employees' => 10],
                'small' => ['assets_net' => 100000000, 'net_turnover' => 200000000, 'employees' => 50],
                'medium' => ['assets_net' => 500000000, 'net_turnover' => 1000000000, 'employees' => 250],
            ],
            'filing_deadlines' => ['dpfo_paper' => '04-01', 'dpfo_electronic' => '05-02', 'advisor' => '07-01', 'insurance_electronic' => '06-02', 'insurance_advisor' => '08-01', 'health_advance_day' => 8, 'tax_advance_day' => 15],
            'rounding_base_po' => 1000,
            'rounding_base_fo' => 100,
        ],
        2024 => [
            'year' => 2024,
            // Sazba se v roce 2024 neměnila — jediný segment od 1. 1.
            // (7 498 / 16 745 / 27 139 Kč/měs → 89 976 / 200 940 / 325 668 Kč ročně).
            'pausal_monthly' => [
                ['from' => '2024-01-01', 'band1' => 7498, 'band2' => 16745, 'band3' => 27139],
            ],
            'band_ceilings' => [
                30 => ['band1' => 1000000, 'band2' => 1500000, 'band3' => 2000000],
                40 => ['band1' => 1000000, 'band2' => 1500000, 'band3' => 2000000],
                60 => ['band1' => 1500000, 'band2' => 2000000, 'band3' => 2000000],
                80 => ['band1' => 2000000, 'band2' => 2000000, 'band3' => 2000000],
            ],
            'credit_taxpayer' => 30840,
            'credit_spouse'   => 24840,
            'credit_disability_12' => 2520,
            'credit_disability_3'  => 5040,
            'credit_ztpp'          => 16140,
            'child_credits'   => [15204, 22320, 27840],
            'child_bonus_min' => 100,
            'minimum_wage' => 18900,
            'payroll' => self::PAYROLL_2024,
            // §38h odst. 2: 3× průměrná mzda měsíčně = social_max_base / 16 (48× ročně).
            'advance_tax_high_threshold' => 131901, // 3 × 43 967

            'child_bonus_min_income' => 113400,
            'spouse_income_limit' => 68000,
            'spouse_child_max_age' => 3,
            'fixed_asset_limit' => 80000,
            // § 38g odst. 1 a 2 ZDP — hranice povinnosti podat přiznání. Od zdaňovacího
            // období 2023 zvýšené novelou 366/2022 Sb. z 15 000 / 6 000 Kč.
            'filing_duty_income_limit' => 50000,
            'filing_duty_other_income_limit' => 20000,
            // § 16a odst. 2 — sazba daně ze samostatného základu daně (zahraniční podíly
            // na zisku a obdobné příjmy § 8, které poplatník do samostatného základu zvolí).
            'separate_base_rate' => 0.15,
            'transition_receivables_max_years' => 9,
            'tax_loss_carry_years' => 5,
            ...self::NONPROFIT_REDUCTION_V1,
            // § 34 odst. 1 ZDP ve znění novely 299/2020 — ztrátu lze uplatnit i ZPĚTNĚ
            // ve 2 obdobích bezprostředně předcházejících, a to nejvýše v souhrnné výši
            // 30 000 000 Kč (limit se počítá na jednotlivou ztrátu, ne na rok uplatnění).
            'tax_loss_carryback_years' => 2,
            'tax_loss_carryback_limit' => 30000000,
            'tax_rate_low'        => 0.15,
            'tax_rate_high'       => 0.23,
            'tax_high_threshold'  => 1582812, // 36× průměrné mzdy 2024 (43 967)
            'social_rate'         => 0.292,
            'health_rate'         => 0.135,
            'social_assessment_pct' => 0.55,
            'health_assessment_pct' => 0.50,
            'social_min_base_main'      => 158292, // 30 % × 43 967 × 12
            'social_min_base_secondary' => 58044,
            'social_max_base'           => 2110416, // 48 × průměrná mzda
            'social_secondary_participation_threshold' => 105520,
            'health_min_base'           => 263802, // 50 % × 43 967 × 12
            'expense_caps' => [30 => 600000, 40 => 800000, 60 => 1200000, 80 => 1600000],
            'mortgage_cap' => 150000,
            'mortgage_cap_pre2021' => 300000,
            'mortgage_pre2021_cutoff' => '2020-12-31',
            'pension_cap'  => 48000,
            // Do konce 2024 existoval jediný registrační limit DPH (1 mil. Kč za 12 měsíců,
            // § 6 ZDPH ve znění do 2024); oba klíče proto nesou tutéž hodnotu. 2 mil. až od 2025.
            'vat_limit_low'  => 1000000,
            'vat_limit_high' => 1000000,
            'vat_rate_standard' => 21.0,
            // NV č. 351/2013 Sb., § 2 — zákonný úrok z prodlení = 2týdenní repo sazba ČNB
            // platná k prvnímu dni pololetí, v němž prodlení VZNIKLO, ZVÝŠENÁ o tolik
            // procentních bodů. Repo sazby jsou v číselníku (`cnb_repo_rates`) a přirážka
            // patří vedle nich: jde přímo do částky penále na dokladu pro klienta, takže
            // špatná hodnota = špatně vyfakturovaný úrok. V kódu zůstává jen dokumentovaný
            // fallback {@see \MyInvoice\Service\Penalty\PenaltyInterestCalculator::SURCHARGE_POINTS}.
            'penalty_repo_surcharge_points' => 8.0,
            // § 99a odst. 1 ZDPH — obrat za předcházející kalendářní rok, do kterého
            // si plátce může zvolit čtvrtletní zdaňovací období (10 mil. do 2024, 15 mil. od 2025).
            'vat_quarterly_turnover_limit' => 10000000,
            'vat_rate_reduced'  => 12.0,
            'kh_item_threshold' => 10000,
            // § 4 z. č. 254/2004 Sb., o omezení plateb v hotovosti — jedna platba téhož dne
            // mezi týmiž osobami nad tento limit se MUSÍ provést bezhotovostně. Není to
            // účetní chyba, ale povinnost plátce → v pokladně jen varování, ne blokace.
            'cash_payment_limit' => 270000,
            'vat_coefficient_full_threshold_pct' => 95,
            // § 8 odst. 3 / § 10i ZDPH — celounijní práh pro zasílání zboží a digitální
            // služby B2C. Je v EUR (ne v Kč) a je společný pro všechny členské státy;
            // po jeho překročení se místo plnění přesouvá do státu spotřeby.
            'oss_threshold_eur' => 10000,
            // § 8a/§ 8c z. 593/1992 Sb. o rezervách — návrh zákonné OP k pohledávkám
            // (ClosingService krok „opravné položky"): §8a 50 % po 18, 100 % po 30
            // měsících po splatnosti; §8c malá pohledávka do limitu po 12 měsících;
            // varování na možné promlčení po 36 měsících.
            'bad_debt_provision_8a_50pct_months' => 18,
            'bad_debt_provision_8a_100pct_months' => 30,
            'bad_debt_provision_8c_months' => 12,
            'bad_debt_provision_8c_limit' => 30000,
            'receivable_limitation_warning_months' => 36,
            // § 46 odst. 1 písm. i) ZDPH — malá nedobytná pohledávka (věřitelská oprava
            // základu daně): limit vč. daně, roční strop na dlužníka, lhůta po splatnosti.
            'bad_debt_small_receivable_limit' => 10000,
            'bad_debt_small_receivable_debtor_year_limit' => 20000,
            'bad_debt_small_receivable_months' => 6,
            // § 23 odst. 3 písm. a) bod 12 ZDP — neuhrazený dluh se připočte k základu
            // daně po tomto počtu měsíců od splatnosti.
            'unpaid_liability_aging_months' => 30,
            // § 38a odst. 5 ZDP — podíl příjmů ze závislé činnosti na základu daně: od
            // tohoto podílu se zálohy neplatí vůbec, od nižšího (ale aspoň tohoto) jen
            // v poloviční výši.
            'advance_employment_exempt_share' => 0.50,
            'advance_employment_half_share' => 0.15,
            // § 74b ZDPH — korekce odpočtu u neuhrazeného závazku dlužníka po tomto počtu
            // kalendářních měsíců od měsíce splatnosti (platí od 1. 1. 2025).
            's74b_aging_months' => 6,
            // § 79 odst. 1 ZDPH — nárok na odpočet při registraci jen z plnění pořízeného
            // v okně tolika měsíců přede dnem registrace.
            's79_claim_window_months' => 12,
            // § 78 odst. 3 ZDPH — lhůta pro úpravu odpočtu u dlouhodobého majetku (roky).
            'vat_adjustment_period_years' => [5, 10],
            // § 78a odst. 3 ZDPH — do tolika procentních bodů rozdílu poměru se odpočet
            // neupravuje.
            'vat_adjustment_tolerance_points' => 10,
            // § 148 DŘ — lhůta pro stanovení daně (roky), po jejímž uplynutí nelze opravu
            // podle § 43 ZDPH provést.
            'assessment_period_years' => 3,
            // § 30 odst. 1 ZDPH — horní hranice částky VČETNĚ daně pro zjednodušený
            // daňový doklad.
            'simplified_document_limit_with_vat' => 10000,
            // § 110f odst. 2 písm. a) ZDPH — uchování evidence OSS (roky od konce
            // kalendářního roku uskutečnění plnění).
            'oss_evidence_retention_years' => 10,
            // § 94 odst. 1 ZDPH (znění od 1. 1. 2025) — lhůta pro podání přihlášky k
            // registraci DPH po překročení obratu (pracovní dny).
            'vat_registration_application_deadline_working_days' => 10,
            'corporate_tax_rate' => 0.21,
            'withholding_rate'   => 0.15,
            // § 6 odst. 4 ZDP — dohoda o provedení práce do tohoto měsíčního limitu
            // u JEDNOHO zaměstnavatele a BEZ podepsaného prohlášení k dani tvoří
            // samostatný základ daně zdaněný srážkou. Od 1. 1. 2024 je to současně
            // hranice, do které se z DPP neodvádí sociální ani zdravotní pojištění.
            'dpp_withholding_limit' => 10000,
            // Do 31. 12. 2024 zněl § 6 odst. 4 ZDP „NEPŘESÁHNE … 10 000 Kč“, tedy
            // hranice VČETNĚ: odměna přesně 10 000 Kč se ještě daní srážkou. Od
            // 1. 1. 2025 je znění „nedosáhne rozhodné částky“ a hranice je ostrá.
            // Ten rozdíl je tady jako data, ne jako podmínka na rok v kalkulátoru —
            // historické měsíce se přepočtem nesmí překlopit do jiného režimu.
            'dpp_withholding_limit_inclusive' => true,
            // § 7 odst. 6 ZDP — autorský honorář do tohoto měsíčního limitu od jednoho
            // plátce se rovněž zdaňuje srážkou a do přiznání se neuvádí.
            'author_fee_withholding_limit' => 10000,
            'sickness_rate'             => 0.027,
            'sickness_min_monthly_base' => 8000,
            // § 6 odst. 1 písm. a) z. 187/2006 — ROZHODNÝ PŘÍJEM. Účast na nemocenském
            // (a tím i důchodovém) pojištění vzniká až při jeho DOSAŽENÍ; pod ním jde
            // o zaměstnání malého rozsahu (§ 7) a sociální pojistné se neodvádí vůbec.
            // Odvozeno jako 1/10 průměrné mzdy zaokrouhlená dolů na celých 500 Kč;
            // `sickness_min_monthly_base` výš je přesně jeho dvojnásobek.
            'sickness_participation_threshold' => 4000,
            'donation_cap_po_pct' => 0.30,
            'donation_cap_fo_pct' => 0.30,
            'donation_min_fo'     => 1000,
            'donation_min_fo_pct' => 0.02,
            'donation_min_po' => 2000,
            'disabled_employee_credit'        => 18000,
            'disabled_employee_credit_severe' => 60000,
            'advance_threshold_low'  => 30000,
            'advance_threshold_high' => 150000,
            'advance_semiannual_rate' => 0.40,
            'advance_quarterly_rate' => 0.25,
            'advance_rounding_step' => 100,
            'advance_semiannual_months' => [6, 12],
            'advance_quarterly_months' => [3, 6, 9, 12],
            'm1_depreciation_limit' => 2000000,
            'extraordinary_depreciation' => ['eligible_from' => '2024-01-01', 'eligible_to' => '2028-12-31', 'total_months' => 24, 'phase1_months' => 12, 'phase1_share' => 0.60],
            'depreciation_straight_rates' => [
                'basic' => [1 => [20.0,40.0,33.3], 2 => [11.0,22.25,20.0], 3 => [5.5,10.5,10.0], 4 => [2.15,5.15,5.0], 5 => [1.4,3.4,3.4], 6 => [1.02,2.02,2.0]],
                'p20' => [1 => [40.0,30.0,33.3], 2 => [31.0,17.25,20.0], 3 => [24.4,8.4,10.0]],
                'p15' => [1 => [35.0,32.5,33.3], 2 => [26.0,18.5,20.0], 3 => [19.0,9.0,10.0]],
                'p10' => [1 => [30.0,35.0,33.3], 2 => [21.0,19.75,20.0], 3 => [15.4,9.4,10.0]],
            ],
            'depreciation_accelerated_coefficients' => [1 => [3,4,3], 2 => [5,6,5], 3 => [10,11,10], 4 => [20,21,20], 5 => [30,31,30], 6 => [50,51,50]],
            'entity_category_thresholds' => [
                'micro' => ['assets_net' => 11000000, 'net_turnover' => 22000000, 'employees' => 10],
                'small' => ['assets_net' => 120000000, 'net_turnover' => 240000000, 'employees' => 50],
                'medium' => ['assets_net' => 600000000, 'net_turnover' => 1200000000, 'employees' => 250],
            ],
            'filing_deadlines' => ['dpfo_paper' => '04-01', 'dpfo_electronic' => '05-02', 'advisor' => '07-01', 'insurance_electronic' => '06-02', 'insurance_advisor' => '08-01', 'health_advance_day' => 8, 'tax_advance_day' => 15],
            'rounding_base_po' => 1000,
            'rounding_base_fo' => 100,
        ],
        2025 => [
            'year' => 2025,
            // Paušální daň — měsíční záloha dle pásma; segment platí od `from`,
            // dokud ho nevystřídá další. Roční částka (`pausal_annual`) je odvozená.
            'pausal_monthly' => [
                ['from' => '2025-01-01', 'band1' => 8716, 'band2' => 16745, 'band3' => 27139],
            ],
            // Stropy pásem dle příjmu × výdajového paušálu (§7a ZDP).
            // Klíč = sazba výdajového paušálu; hodnota = strop pro [band1, band2, band3].
            // Pozn.: SummaryAction::FLAT_TAX_BANDS drží zjednodušenou (činnost-neutrální)
            // variantu týchž stropů; sjednotit dashboard na tento zdroj je follow-up.
            'band_ceilings' => [
                30 => ['band1' => 1000000, 'band2' => 1500000, 'band3' => 2000000],
                40 => ['band1' => 1000000, 'band2' => 1500000, 'band3' => 2000000],
                60 => ['band1' => 1500000, 'band2' => 2000000, 'band3' => 2000000],
                80 => ['band1' => 2000000, 'band2' => 2000000, 'band3' => 2000000],
            ],
            // Slevy a zvýhodnění
            'credit_taxpayer' => 30840,
            'credit_spouse'   => 24840,
            'credit_disability_12' => 2520,
            'credit_disability_3'  => 5040,
            'credit_ztpp'          => 16140,
            'child_credits'   => [15204, 22320, 27840], // 1., 2., 3.+ dítě (3.+ se opakuje)
            'child_bonus_min' => 100,
            // Mzdové hodnoty drží pro rok 2025 mzdový ruleset a doplní je
            // {@see self::withDerived()} — druhá kopie tady byla druhou
            // nezávislou sadou pro tutéž mzdu.
            'minimum_wage' => self::FROM_PAYROLL_RULESET,
            'payroll' => self::FROM_PAYROLL_RULESET,
            'advance_tax_high_threshold' => self::FROM_PAYROLL_RULESET,

            'child_bonus_min_income' => 124800,
            'spouse_income_limit' => 68000,
            'spouse_child_max_age' => 3,
            'fixed_asset_limit' => 80000,
            // § 38g odst. 1 a 2 ZDP — hranice povinnosti podat přiznání. Od zdaňovacího
            // období 2023 zvýšené novelou 366/2022 Sb. z 15 000 / 6 000 Kč.
            'filing_duty_income_limit' => 50000,
            'filing_duty_other_income_limit' => 20000,
            // § 16a odst. 2 — sazba daně ze samostatného základu daně (zahraniční podíly
            // na zisku a obdobné příjmy § 8, které poplatník do samostatného základu zvolí).
            'separate_base_rate' => 0.15,
            'transition_receivables_max_years' => 9,
            'tax_loss_carry_years' => 5,
            ...self::NONPROFIT_REDUCTION_V1,
            // § 34 odst. 1 ZDP ve znění novely 299/2020 — ztrátu lze uplatnit i ZPĚTNĚ
            // ve 2 obdobích bezprostředně předcházejících, a to nejvýše v souhrnné výši
            // 30 000 000 Kč (limit se počítá na jednotlivou ztrátu, ne na rok uplatnění).
            'tax_loss_carryback_years' => 2,
            'tax_loss_carryback_limit' => 30000000,
            // Daň z příjmu
            'tax_rate_low'        => 0.15,
            'tax_rate_high'       => 0.23,
            'tax_high_threshold'  => 1676052, // 36× průměrné mzdy 2025 (46 557)
            // Pojistné — sazby a vyměřovací základy (% ze zisku §7)
            'social_rate'         => 0.292,
            'health_rate'         => 0.135,
            'social_assessment_pct' => 0.55, // sociální: 55 % zisku
            'health_assessment_pct' => 0.50, // zdravotní: 50 % zisku
            'social_min_base_main'      => 195540, // 35 % × 46 557 × 12
            'social_min_base_secondary' => 61464,  // 5 122 × 12 (11 % × 46 557 nahoru; pokyny ČSSZ k Přehledu OSVČ 2025, ř. 27)
            'social_max_base'           => 2234736, // 48 × průměrná mzda (§15a z. 589/1992 Sb.)
            // Rozhodná částka (daňový základ / zisk) pro povinnou účast na důchodovém
            // pojištění u vedlejší SVČ — pod ní se sociální pojištění neplatí (ČSSZ).
            'social_secondary_participation_threshold' => 111736, // 2025
            'health_min_base'           => 279342, // 50 % × 46 557 × 12
            // Výdajové paušály — strop uplatnitelných výdajů dle sazby
            'expense_caps' => [30 => 600000, 40 => 800000, 60 => 1200000, 80 => 1600000],
            // Odpočty — stropy
            // §15 odst. 3/4 ZDP: úroky z úvěru na bytovou potřebu. Obstarání od 1. 1. 2021
            // (zák. 386/2020 Sb.) → strop 150 000 Kč; obstarání do 31. 12. 2020 → 300 000 Kč.
            'mortgage_cap' => 150000,
            'mortgage_cap_pre2021' => 300000,
            'mortgage_pre2021_cutoff' => '2020-12-31',
            'pension_cap'  => 48000,
            // DPH — platí pro VŠECHNY plátce (nejen OSVČ)
            'vat_limit_low'  => 2000000,
            'vat_limit_high' => 2536500,
            'vat_rate_standard' => 21.0,
            // NV č. 351/2013 Sb., § 2 — zákonný úrok z prodlení = 2týdenní repo sazba ČNB
            // platná k prvnímu dni pololetí, v němž prodlení VZNIKLO, ZVÝŠENÁ o tolik
            // procentních bodů. Repo sazby jsou v číselníku (`cnb_repo_rates`) a přirážka
            // patří vedle nich: jde přímo do částky penále na dokladu pro klienta, takže
            // špatná hodnota = špatně vyfakturovaný úrok. V kódu zůstává jen dokumentovaný
            // fallback {@see \MyInvoice\Service\Penalty\PenaltyInterestCalculator::SURCHARGE_POINTS}.
            'penalty_repo_surcharge_points' => 8.0,
            // § 99a odst. 1 ZDPH — obrat za předcházející kalendářní rok, do kterého
            // si plátce může zvolit čtvrtletní zdaňovací období.
            'vat_quarterly_turnover_limit' => 15000000,  // základní sazba § 47 ZDPH
            'vat_rate_reduced'  => 12.0,  // snížená sazba (od 2024 jednotná 12 %)
            'kh_item_threshold' => 10000, // limit KH: nad → A.4/B.2 jednotlivě, do → A.5/B.3 sumace
            // § 4 z. č. 254/2004 Sb., o omezení plateb v hotovosti — jedna platba téhož dne
            // mezi týmiž osobami nad tento limit se MUSÍ provést bezhotovostně. Není to
            // účetní chyba, ale povinnost plátce → v pokladně jen varování, ne blokace.
            'cash_payment_limit' => 270000,
            'vat_coefficient_full_threshold_pct' => 95,
            // § 8 odst. 3 / § 10i ZDPH — celounijní práh pro zasílání zboží a digitální
            // služby B2C. Je v EUR (ne v Kč) a je společný pro všechny členské státy;
            // po jeho překročení se místo plnění přesouvá do státu spotřeby.
            'oss_threshold_eur' => 10000,
            // § 8a/§ 8c z. 593/1992 Sb. o rezervách — návrh zákonné OP k pohledávkám
            // (ClosingService krok „opravné položky"): §8a 50 % po 18, 100 % po 30
            // měsících po splatnosti; §8c malá pohledávka do limitu po 12 měsících;
            // varování na možné promlčení po 36 měsících.
            'bad_debt_provision_8a_50pct_months' => 18,
            'bad_debt_provision_8a_100pct_months' => 30,
            'bad_debt_provision_8c_months' => 12,
            'bad_debt_provision_8c_limit' => 30000,
            'receivable_limitation_warning_months' => 36,
            // § 46 odst. 1 písm. i) ZDPH — malá nedobytná pohledávka (věřitelská oprava
            // základu daně): limit vč. daně, roční strop na dlužníka, lhůta po splatnosti.
            'bad_debt_small_receivable_limit' => 10000,
            'bad_debt_small_receivable_debtor_year_limit' => 20000,
            'bad_debt_small_receivable_months' => 6,
            // § 23 odst. 3 písm. a) bod 12 ZDP — neuhrazený dluh se připočte k základu
            // daně po tomto počtu měsíců od splatnosti.
            'unpaid_liability_aging_months' => 30,
            // § 38a odst. 5 ZDP — podíl příjmů ze závislé činnosti na základu daně: od
            // tohoto podílu se zálohy neplatí vůbec, od nižšího (ale aspoň tohoto) jen
            // v poloviční výši.
            'advance_employment_exempt_share' => 0.50,
            'advance_employment_half_share' => 0.15,
            // § 74b ZDPH — korekce odpočtu u neuhrazeného závazku dlužníka po tomto počtu
            // kalendářních měsíců od měsíce splatnosti (platí od 1. 1. 2025).
            's74b_aging_months' => 6,
            // § 79 odst. 1 ZDPH — nárok na odpočet při registraci jen z plnění pořízeného
            // v okně tolika měsíců přede dnem registrace.
            's79_claim_window_months' => 12,
            // § 78 odst. 3 ZDPH — lhůta pro úpravu odpočtu u dlouhodobého majetku (roky).
            'vat_adjustment_period_years' => [5, 10],
            // § 78a odst. 3 ZDPH — do tolika procentních bodů rozdílu poměru se odpočet
            // neupravuje.
            'vat_adjustment_tolerance_points' => 10,
            // § 148 DŘ — lhůta pro stanovení daně (roky), po jejímž uplynutí nelze opravu
            // podle § 43 ZDPH provést.
            'assessment_period_years' => 3,
            // § 30 odst. 1 ZDPH — horní hranice částky VČETNĚ daně pro zjednodušený
            // daňový doklad.
            'simplified_document_limit_with_vat' => 10000,
            // § 110f odst. 2 písm. a) ZDPH — uchování evidence OSS (roky od konce
            // kalendářního roku uskutečnění plnění).
            'oss_evidence_retention_years' => 10,
            // § 94 odst. 1 ZDPH (znění od 1. 1. 2025) — lhůta pro podání přihlášky k
            // registraci DPH po překročení obratu (pracovní dny).
            'vat_registration_application_deadline_working_days' => 10,
            // ── Daň z příjmů PO (DPPO) + odvody OSVČ — Epic DP (issue #18) ──────
            'corporate_tax_rate' => 0.21,   // §21 ZDP sazba DPPO od 2024
            'withholding_rate'   => 0.15,
            // § 6 odst. 4 ZDP — dohoda o provedení práce do tohoto měsíčního limitu
            // u JEDNOHO zaměstnavatele a BEZ podepsaného prohlášení k dani tvoří
            // samostatný základ daně zdaněný srážkou. Od 1. 1. 2024 je to současně
            // hranice, do které se z DPP neodvádí sociální ani zdravotní pojištění.
            // Od 1. 1. 2025 NENÍ pevných 10 000: § 6/4 odkazuje na rozhodnou částku pro
            // účast na nemocenském pojištění, a ta je podle § 7a z. 187/2006 (novela
            // 163/2024 Sb.) 25 % průměrné mzdy zaokrouhlených DOLŮ na celých 500 Kč.
            // 2025: 46 557 × 0,25 = 11 639,25 → 11 500.
            // Mzdový ruleset pro rok 2025 neexistuje (registry začíná 2026), takže
            // tenhle rok si hodnotu drží sám; pro 2026 ji dodá ruleset.
            'dpp_withholding_limit' => 11500,
            // Zák. č. 470/2024 Sb. změnil od 1. 1. 2025 znění § 6 odst. 4 písm. a) ZDP
            // z „nepřesáhne" na „NEDOSÁHNE" — odměna přesně na rozhodné částce už
            // srážkou nejde. Viz komentář u roku 2024.
            'dpp_withholding_limit_inclusive' => false,
            // § 7 odst. 6 ZDP — autorský honorář do tohoto měsíčního limitu od jednoho
            // plátce se rovněž zdaňuje srážkou a do přiznání se neuvádí. Na rozhodnou
            // částku NAVÁZANÝ NENÍ — zůstává 10 000 Kč.
            'author_fee_withholding_limit' => 10000,   // §36 srážková daň z podílu na zisku
            // Nemocenské pojištění OSVČ (dobrovolné) — sazba a min. měsíční VZ
            'sickness_rate'             => 0.027, // 2,7 % z měsíčního VZ
            // min. měsíční VZ nemocenského = 2× rozhodný příjem (§5b/3 z. 589/1992 Sb.);
            // rozhodný příjem 2025 = 4 500 (1/10 prům. mzdy 46 557 zaokr. dolů na 500) → 9 000
            'sickness_min_monthly_base' => 9000,  // min. pojistné 9 000 × 2,7 % = 243 Kč/měs
            // § 6 odst. 1 písm. a) z. 187/2006 — ROZHODNÝ PŘÍJEM. Účast na nemocenském
            // (a tím i důchodovém) pojištění vzniká až při jeho DOSAŽENÍ; pod ním jde
            // o zaměstnání malého rozsahu (§ 7) a sociální pojistné se neodvádí vůbec.
            // Odvozeno jako 1/10 průměrné mzdy zaokrouhlená dolů na celých 500 Kč;
            // `sickness_min_monthly_base` výš je přesně jeho dvojnásobek. Samotnou
            // částku drží mzdový ruleset (`participation.small_scale.minimum`) —
            // viz {@see self::withPayrollRulesetConstants()}.
            'sickness_participation_threshold' => self::FROM_PAYROLL_RULESET,
            // Dary — stropy odpočtu (§20/8 PO, §15/1 FO); 2020–2026 zvýšeno na 30 %
            'donation_cap_po_pct' => 0.30,  // §20/8 — dočasné zvýšení do 2026
            'donation_cap_fo_pct' => 0.30,  // §15/1 — dtto
            'donation_min_fo'     => 1000,  // §15/1 spodní limit (nebo 2 % ZD)
            'donation_min_fo_pct' => 0.02,
            'donation_min_po' => 2000,
            // Sleva na zaměstnance se zdravotním postižením (§35/1 ZDP)
            'disabled_employee_credit'        => 18000, // na zaměstnance se ZP (§35/1/a)
            'disabled_employee_credit_severe' => 60000, // s těžším ZP (§35/1/b)
            // §38a zálohy na daň: do 30 000 nic; 30 000–150 000 → 40 % pololetně;
            // nad 150 000 → 25 % čtvrtletně (poslední daňová povinnost)
            'advance_threshold_low'  => 30000,
            'advance_threshold_high' => 150000,
            'advance_semiannual_rate' => 0.40,
            'advance_quarterly_rate' => 0.25,
            'advance_rounding_step' => 100,
            'advance_semiannual_months' => [6, 12],
            'advance_quarterly_months' => [3, 6, 9, 12],
            'm1_depreciation_limit' => 2000000,
            'extraordinary_depreciation' => ['eligible_from' => '2024-01-01', 'eligible_to' => '2028-12-31', 'total_months' => 24, 'phase1_months' => 12, 'phase1_share' => 0.60],
            'depreciation_straight_rates' => [
                'basic' => [1 => [20.0,40.0,33.3], 2 => [11.0,22.25,20.0], 3 => [5.5,10.5,10.0], 4 => [2.15,5.15,5.0], 5 => [1.4,3.4,3.4], 6 => [1.02,2.02,2.0]],
                'p20' => [1 => [40.0,30.0,33.3], 2 => [31.0,17.25,20.0], 3 => [24.4,8.4,10.0]],
                'p15' => [1 => [35.0,32.5,33.3], 2 => [26.0,18.5,20.0], 3 => [19.0,9.0,10.0]],
                'p10' => [1 => [30.0,35.0,33.3], 2 => [21.0,19.75,20.0], 3 => [15.4,9.4,10.0]],
            ],
            'depreciation_accelerated_coefficients' => [1 => [3,4,3], 2 => [5,6,5], 3 => [10,11,10], 4 => [20,21,20], 5 => [30,31,30], 6 => [50,51,50]],
            'entity_category_thresholds' => [
                'micro' => ['assets_net' => 11000000, 'net_turnover' => 22000000, 'employees' => 10],
                'small' => ['assets_net' => 120000000, 'net_turnover' => 240000000, 'employees' => 50],
                'medium' => ['assets_net' => 600000000, 'net_turnover' => 1200000000, 'employees' => 250],
            ],
            'filing_deadlines' => ['dpfo_paper' => '04-01', 'dpfo_electronic' => '05-02', 'advisor' => '07-01', 'insurance_electronic' => '06-04', 'insurance_advisor' => '08-01', 'health_advance_day' => 8, 'tax_advance_day' => 15],
            // Zaokrouhlení základu daně: PO dolů na celé tisíce, FO dolů na sta Kč
            'rounding_base_po' => 1000,
            'rounding_base_fo' => 100,
        ],
        2026 => [
            'year' => 2026,
            // Od 1. 7. 2026 klesá záloha 1. pásma z 9 984 na 9 162 Kč (novela zákona
            // o minimálním pojistném OSVČ). Roční částka 1. pásma tak vychází
            // 6× 9 984 + 6× 9 162 = 114 876 Kč, ne 12× 9 984.
            'pausal_monthly' => [
                ['from' => '2026-01-01', 'band1' => 9984, 'band2' => 16745, 'band3' => 27139],
                ['from' => '2026-07-01', 'band1' => 9162, 'band2' => 16745, 'band3' => 27139],
            ],
            'band_ceilings' => [
                30 => ['band1' => 1000000, 'band2' => 1500000, 'band3' => 2000000],
                40 => ['band1' => 1000000, 'band2' => 1500000, 'band3' => 2000000],
                60 => ['band1' => 1500000, 'band2' => 2000000, 'band3' => 2000000],
                80 => ['band1' => 2000000, 'band2' => 2000000, 'band3' => 2000000],
            ],
            'credit_taxpayer' => 30840,
            'credit_spouse'   => 24840,
            'credit_disability_12' => 2520,
            'credit_disability_3'  => 5040,
            'credit_ztpp'          => 16140,
            'child_credits'   => [15204, 22320, 27840],
            'child_bonus_min' => 100,
            // Mzdové hodnoty drží pro rok 2026 mzdový ruleset a doplní je
            // {@see self::withDerived()}.
            'minimum_wage' => self::FROM_PAYROLL_RULESET,
            'payroll' => self::FROM_PAYROLL_RULESET,
            'advance_tax_high_threshold' => self::FROM_PAYROLL_RULESET,

            'child_bonus_min_income' => 134400,
            'spouse_income_limit' => 68000,
            'spouse_child_max_age' => 3,
            'fixed_asset_limit' => 80000,
            // § 38g odst. 1 a 2 ZDP — hranice povinnosti podat přiznání. Od zdaňovacího
            // období 2023 zvýšené novelou 366/2022 Sb. z 15 000 / 6 000 Kč.
            'filing_duty_income_limit' => 50000,
            'filing_duty_other_income_limit' => 20000,
            // § 16a odst. 2 — sazba daně ze samostatného základu daně (zahraniční podíly
            // na zisku a obdobné příjmy § 8, které poplatník do samostatného základu zvolí).
            'separate_base_rate' => 0.15,
            'transition_receivables_max_years' => 9,
            'tax_loss_carry_years' => 5,
            ...self::NONPROFIT_REDUCTION_V1,
            // § 34 odst. 1 ZDP ve znění novely 299/2020 — ztrátu lze uplatnit i ZPĚTNĚ
            // ve 2 obdobích bezprostředně předcházejících, a to nejvýše v souhrnné výši
            // 30 000 000 Kč (limit se počítá na jednotlivou ztrátu, ne na rok uplatnění).
            'tax_loss_carryback_years' => 2,
            'tax_loss_carryback_limit' => 30000000,
            'tax_rate_low'        => 0.15,
            'tax_rate_high'       => 0.23,
            'tax_high_threshold'  => 1762812, // 36× průměrné mzdy 2026 (48 967)
            'social_rate'         => 0.292,
            'health_rate'         => 0.135,
            'social_assessment_pct' => 0.55,
            'health_assessment_pct' => 0.50,
            // § 14 odst. 5 věta první z. 589/1992 Sb. ve znění z. 90/2026 Sb.: 35 % průměrné
            // mzdy (dřív 40 % od 2026). Podle čl. II bodu 5 téže novely platí 35 % pro roční
            // minimum § 5b odst. 2 písm. a) za CELÝ rok 2026, i když zálohy do června šly
            // ze 40 %: 17 138,45 → 17 139 × 12.
            'social_min_base_main'      => 205668,
            'social_min_base_secondary' => 64644,  // 5 387 × 12 (11 % × 48 967 nahoru)
            'social_max_base'           => 2350416, // 48 × průměrná mzda (§15a z. 589/1992 Sb.)
            'social_secondary_participation_threshold' => 117521, // 2026 (ČSSZ)
            'health_min_base'           => 293802, // 50 % × 48 967 × 12
            'expense_caps' => [30 => 600000, 40 => 800000, 60 => 1200000, 80 => 1600000],
            // §15/3-4 ZDP: 150k od 2021, 300k pro bytové potřeby obstarané do 31. 12. 2020.
            'mortgage_cap' => 150000,
            'mortgage_cap_pre2021' => 300000,
            'mortgage_pre2021_cutoff' => '2020-12-31',
            'pension_cap'  => 48000,
            'vat_limit_low'  => 2000000,
            'vat_limit_high' => 2536500,
            'vat_rate_standard' => 21.0,
            // NV č. 351/2013 Sb., § 2 — zákonný úrok z prodlení = 2týdenní repo sazba ČNB
            // platná k prvnímu dni pololetí, v němž prodlení VZNIKLO, ZVÝŠENÁ o tolik
            // procentních bodů. Repo sazby jsou v číselníku (`cnb_repo_rates`) a přirážka
            // patří vedle nich: jde přímo do částky penále na dokladu pro klienta, takže
            // špatná hodnota = špatně vyfakturovaný úrok. V kódu zůstává jen dokumentovaný
            // fallback {@see \MyInvoice\Service\Penalty\PenaltyInterestCalculator::SURCHARGE_POINTS}.
            'penalty_repo_surcharge_points' => 8.0,
            // § 99a odst. 1 ZDPH — obrat za předcházející kalendářní rok, do kterého
            // si plátce může zvolit čtvrtletní zdaňovací období.
            'vat_quarterly_turnover_limit' => 15000000,
            'vat_rate_reduced'  => 12.0,
            'kh_item_threshold' => 10000,
            // § 4 z. č. 254/2004 Sb., o omezení plateb v hotovosti — jedna platba téhož dne
            // mezi týmiž osobami nad tento limit se MUSÍ provést bezhotovostně. Není to
            // účetní chyba, ale povinnost plátce → v pokladně jen varování, ne blokace.
            'cash_payment_limit' => 270000,
            'vat_coefficient_full_threshold_pct' => 95,
            // § 8 odst. 3 / § 10i ZDPH — celounijní práh pro zasílání zboží a digitální
            // služby B2C. Je v EUR (ne v Kč) a je společný pro všechny členské státy;
            // po jeho překročení se místo plnění přesouvá do státu spotřeby.
            'oss_threshold_eur' => 10000,
            // § 8a/§ 8c z. 593/1992 Sb. o rezervách — návrh zákonné OP k pohledávkám
            // (ClosingService krok „opravné položky"): §8a 50 % po 18, 100 % po 30
            // měsících po splatnosti; §8c malá pohledávka do limitu po 12 měsících;
            // varování na možné promlčení po 36 měsících.
            'bad_debt_provision_8a_50pct_months' => 18,
            'bad_debt_provision_8a_100pct_months' => 30,
            'bad_debt_provision_8c_months' => 12,
            // § 8c písm. b) a d) ZoR ve znění zák. č. 360/2025 Sb. (účinnost 1. 1. 2026, bez přechodného
            // ustanovení): limit pohledávky i souhrnu za dlužníka a období 50 000 Kč (do 2025 30 000 Kč).
            'bad_debt_provision_8c_limit' => 50000,
            'receivable_limitation_warning_months' => 36,
            // § 46 odst. 1 písm. i) ZDPH — malá nedobytná pohledávka (věřitelská oprava
            // základu daně): limit vč. daně, roční strop na dlužníka, lhůta po splatnosti.
            'bad_debt_small_receivable_limit' => 10000,
            'bad_debt_small_receivable_debtor_year_limit' => 20000,
            'bad_debt_small_receivable_months' => 6,
            // § 23 odst. 3 písm. a) bod 12 ZDP — neuhrazený dluh se připočte k základu
            // daně po tomto počtu měsíců od splatnosti.
            'unpaid_liability_aging_months' => 30,
            // § 38a odst. 5 ZDP — podíl příjmů ze závislé činnosti na základu daně: od
            // tohoto podílu se zálohy neplatí vůbec, od nižšího (ale aspoň tohoto) jen
            // v poloviční výši.
            'advance_employment_exempt_share' => 0.50,
            'advance_employment_half_share' => 0.15,
            // § 74b ZDPH — korekce odpočtu u neuhrazeného závazku dlužníka po tomto počtu
            // kalendářních měsíců od měsíce splatnosti (platí od 1. 1. 2025).
            's74b_aging_months' => 6,
            // § 79 odst. 1 ZDPH — nárok na odpočet při registraci jen z plnění pořízeného
            // v okně tolika měsíců přede dnem registrace.
            's79_claim_window_months' => 12,
            // § 78 odst. 3 ZDPH — lhůta pro úpravu odpočtu u dlouhodobého majetku (roky).
            'vat_adjustment_period_years' => [5, 10],
            // § 78a odst. 3 ZDPH — do tolika procentních bodů rozdílu poměru se odpočet
            // neupravuje.
            'vat_adjustment_tolerance_points' => 10,
            // § 148 DŘ — lhůta pro stanovení daně (roky), po jejímž uplynutí nelze opravu
            // podle § 43 ZDPH provést.
            'assessment_period_years' => 3,
            // § 30 odst. 1 ZDPH — horní hranice částky VČETNĚ daně pro zjednodušený
            // daňový doklad.
            'simplified_document_limit_with_vat' => 10000,
            // § 110f odst. 2 písm. a) ZDPH — uchování evidence OSS (roky od konce
            // kalendářního roku uskutečnění plnění).
            'oss_evidence_retention_years' => 10,
            // § 94 odst. 1 ZDPH (znění od 1. 1. 2025) — lhůta pro podání přihlášky k
            // registraci DPH po překročení obratu (pracovní dny).
            'vat_registration_application_deadline_working_days' => 10,
            // ── Daň z příjmů PO (DPPO) + odvody OSVČ — Epic DP (issue #18) ──────
            'corporate_tax_rate' => 0.21,
            'withholding_rate'   => 0.15,
            // `dpp_withholding_limit` tu ZÁMĚRNĚ NENÍ. Pro rok 2026 už legislativní
            // hodnotu drží mzdový ruleset (`dpp.withholding.threshold`) a doplní ji
            // {@see self::withDerived()}. Druhá kopie tady vedla k tomu, že tatáž
            // odměna dostala podle použité cesty jiný daňový režim.
            // Hranice je od 1. 1. 2025 OSTRÁ — viz `dpp_withholding_limit_inclusive`.
            // § 7 odst. 6 ZDP — autorský honorář; na rozhodnou částku navázaný není.
            'author_fee_withholding_limit' => 10000,
            'sickness_rate'             => 0.027,
            // 2× rozhodný příjem: 2026 prům. mzda 48 967 → 1/10 = 4 896,7 → zaokr. dolů 4 500 → 9 000
            'sickness_min_monthly_base' => 9000,  // min. pojistné 9 000 × 2,7 % = 243 Kč/měs
            // § 6 odst. 1 písm. a) z. 187/2006 — ROZHODNÝ PŘÍJEM. Účast na nemocenském
            // (a tím i důchodovém) pojištění vzniká až při jeho DOSAŽENÍ; pod ním jde
            // o zaměstnání malého rozsahu (§ 7) a sociální pojistné se neodvádí vůbec.
            // Odvozeno jako 1/10 průměrné mzdy zaokrouhlená dolů na celých 500 Kč;
            // `sickness_min_monthly_base` výš je přesně jeho dvojnásobek. Samotnou
            // částku drží mzdový ruleset (`participation.small_scale.minimum`) —
            // viz {@see self::withPayrollRulesetConstants()}.
            'sickness_participation_threshold' => self::FROM_PAYROLL_RULESET,
            'donation_cap_po_pct' => 0.30,
            'donation_cap_fo_pct' => 0.30,
            'donation_min_fo'     => 1000,
            'donation_min_fo_pct' => 0.02,
            'donation_min_po' => 2000,
            'disabled_employee_credit'        => 18000,
            'disabled_employee_credit_severe' => 60000,
            'advance_threshold_low'  => 30000,
            'advance_threshold_high' => 150000,
            'advance_semiannual_rate' => 0.40,
            'advance_quarterly_rate' => 0.25,
            'advance_rounding_step' => 100,
            'advance_semiannual_months' => [6, 12],
            'advance_quarterly_months' => [3, 6, 9, 12],
            'm1_depreciation_limit' => 2000000,
            'extraordinary_depreciation' => ['eligible_from' => '2024-01-01', 'eligible_to' => '2028-12-31', 'total_months' => 24, 'phase1_months' => 12, 'phase1_share' => 0.60],
            'depreciation_straight_rates' => [
                'basic' => [1 => [20.0,40.0,33.3], 2 => [11.0,22.25,20.0], 3 => [5.5,10.5,10.0], 4 => [2.15,5.15,5.0], 5 => [1.4,3.4,3.4], 6 => [1.02,2.02,2.0]],
                'p20' => [1 => [40.0,30.0,33.3], 2 => [31.0,17.25,20.0], 3 => [24.4,8.4,10.0]],
                'p15' => [1 => [35.0,32.5,33.3], 2 => [26.0,18.5,20.0], 3 => [19.0,9.0,10.0]],
                'p10' => [1 => [30.0,35.0,33.3], 2 => [21.0,19.75,20.0], 3 => [15.4,9.4,10.0]],
            ],
            'depreciation_accelerated_coefficients' => [1 => [3,4,3], 2 => [5,6,5], 3 => [10,11,10], 4 => [20,21,20], 5 => [30,31,30], 6 => [50,51,50]],
            'entity_category_thresholds' => [
                'micro' => ['assets_net' => 11000000, 'net_turnover' => 22000000, 'employees' => 10],
                'small' => ['assets_net' => 120000000, 'net_turnover' => 240000000, 'employees' => 50],
                'medium' => ['assets_net' => 600000000, 'net_turnover' => 1200000000, 'employees' => 250],
            ],
            // Přehled OSVČ za 2026 se podává do měsíce po lhůtě pro elektronické přiznání
            // (§ 15 odst. 1 z. č. 589/1992 Sb.): ta v roce 2027 připadá na po 3. 5. (1. a 2. 5.
            // víkend), takže přehled do 3. 6. 2027 (Zadání pro programátory OSVC26, ř. 40).
            // S daňovým poradcem 1. 8. 2027 je neděle → 2. 8. 2027 (posun na pracovní den).
            'filing_deadlines' => ['dpfo_paper' => '04-01', 'dpfo_electronic' => '05-02', 'advisor' => '07-01', 'insurance_electronic' => '06-03', 'insurance_advisor' => '08-01', 'health_advance_day' => 8, 'tax_advance_day' => 15],
            'rounding_base_po' => 1000,
            'rounding_base_fo' => 100,
        ],
        2027 => [
            // Každý klíč nese zdroj. Bez jiné poznámky jde o znění účinné od 1. 1. 2027
            // (zakonyprolidi.cz/cs/<rok>-<číslo>/zneni-20270101), hodnota ověřena 2026-12-20.
            // Zkratky: ZDP = z. č. 586/1992 Sb., ZDPH = z. č. 235/2004 Sb., DŘ = z. č. 280/2009 Sb.,
            // ZoR = z. č. 593/1992 Sb., ZPSZ = z. č. 589/1992 Sb., ZPVZP = z. č. 592/1992 Sb.
            // Ročník sady (metadata, bez zákonného zdroje).
            'year' => 2027,
            // Paušální záloha § 38lk ZDP = záloha na daň (odst. 7: 100 / 4 963 / 9 320 Kč)
            // + záloha na důchodové pojištění + záloha na zdravotní pojištění.
            // 1. pásmo: vyměřovací základ § 14 odst. 3 písm. a) z. č. 589/1992 Sb. je nejnižší
            // měsíční VZ podle odst. 5 (35 % × 51 663 = 18 082,05 → 18 083 Kč, odst. 13)
            // zvýšený o 15 % = 20 795,45 → 20 796 Kč; 29,2 % = 6 072,43 → 6 073 Kč.
            // Zdravotní záloha je 13,5 % z dvanáctiny minimálního VZ § 3a odst. 2 a 5 písm. a)
            // z. č. 592/1992 Sb. (50 % × 51 663 = 25 831,50 Kč) = 3 487,25 → 3 488 Kč.
            // 100 + 6 073 + 3 488 = 9 661 Kč. Finanční správa potvrdila částky
            // všech tří pásem 3. 12. 2026:
            // https://financnisprava.gov.cz/cs/financni-sprava/media-a-verejnost/tiskove-zpravy-gfr/tiskove-zpravy-2026/pausalni-dan-2027-nove-zalohy-a-moznost-eet-off
            // 2. a 3. pásmo mají vyměřovací základy pevně v zákoně (§ 14 odst. 3 písm. b), c)
            // z. č. 589/1992 Sb.: 28 050 / 42 900 Kč, § 3a odst. 5 z. č. 592/1992 Sb.:
            // 319 200 / 470 400 Kč ročně), proto se nemění.
            'pausal_monthly' => [
                ['from' => '2027-01-01', 'band1' => 9661, 'band2' => 16745, 'band3' => 27139],
            ],
            // § 2a odst. 5 ZDP: rozhodné příjmy pásem podle podílu příjmů s paušálem 80 / 60 %
            // (1. pásmo 1 / 1,5 / 2 mil., 2. pásmo 1,5 / 2 mil., 3. pásmo 2 mil. Kč).
            'band_ceilings' => [
                30 => ['band1' => 1000000, 'band2' => 1500000, 'band3' => 2000000],
                40 => ['band1' => 1000000, 'band2' => 1500000, 'band3' => 2000000],
                60 => ['band1' => 1500000, 'band2' => 2000000, 'band3' => 2000000],
                80 => ['band1' => 2000000, 'band2' => 2000000, 'band3' => 2000000],
            ],
            // § 35ba odst. 1 písm. a) ZDP: základní sleva 30 840 Kč.
            'credit_taxpayer' => 30840,
            // § 35bb odst. 1 ZDP: sleva na manžela 24 840 Kč.
            'credit_spouse'   => 24840,
            // § 35ba odst. 1 písm. c), d) a e) ZDP: 2 520 / 5 040 / 16 140 Kč.
            'credit_disability_12' => 2520,
            'credit_disability_3'  => 5040,
            'credit_ztpp'          => 16140,
            // § 35c odst. 1 ZDP: 15 204 / 22 320 / 27 840 Kč ročně.
            'child_credits'   => [15204, 22320, 27840],
            // § 35c odst. 3 věta druhá ZDP: daňový bonus jen je-li alespoň 100 Kč.
            'child_bonus_min' => 100,
            // Mzdové hodnoty drží pro rok 2027 mzdový ruleset (CzechPayrollRulesets2027,
            // zdroj u každého parametru) a doplní je {@see self::withDerived()}.
            'minimum_wage' => self::FROM_PAYROLL_RULESET,
            'payroll' => self::FROM_PAYROLL_RULESET,
            'advance_tax_high_threshold' => self::FROM_PAYROLL_RULESET,

            // § 35c odst. 4 ZDP — šestinásobek minimální mzdy 24 900 Kč (sdělení MPSV
            // č. 171/2026 Sb.).
            'child_bonus_min_income' => 149400,
            // § 35bb odst. 2 písm. b) ZDP: vlastní příjem manžela nejvýš 68 000 Kč.
            'spouse_income_limit' => 68000,
            // § 35bb odst. 2 písm. a) ZDP: dítě, které nedovršilo 3 let.
            'spouse_child_max_age' => 3,
            // § 26 odst. 2 písm. a) ZDP: hmotný majetek se vstupní cenou vyšší než 80 000 Kč.
            'fixed_asset_limit' => 80000,
            // § 38g odst. 1 a 2 ZDP ve znění zák. č. 180/2026 Sb. (§ 30 body 21 a 22),
            // poprvé za zdaňovací období 2027: 100 000 Kč a 40 000 Kč.
            'filing_duty_income_limit' => 100000,
            'filing_duty_other_income_limit' => 40000,
            // § 16a odst. 1 ZDP: sazba pro samostatný základ daně 15 %.
            'separate_base_rate' => 0.15,
            // § 23 odst. 14 ZDP: zásoby a pohledávky při přechodu na účetnictví postupně
            // po 9 následujících zdaňovacích období.
            'transition_receivables_max_years' => 9,
            // § 34 odst. 1 ZDP: ztráta v 5 obdobích následujících.
            'tax_loss_carry_years' => 5,
            // § 20 odst. 7 ZDP ve znění od 1. 1. 2027 — 30 %, 300 000 / 1 000 000 Kč
            // a u vysokých škol a v. v. i. 1 000 000 / 3 000 000 Kč, beze změny.
            ...self::NONPROFIT_REDUCTION_V1,
            // § 34 odst. 1 ZDP: zpětně ve 2 obdobích, souhrnně nejvýš 30 000 000 Kč.
            'tax_loss_carryback_years' => 2,
            'tax_loss_carryback_limit' => 30000000,
            // § 16 odst. 1 ZDP: 15 % do 36násobku průměrné mzdy, 23 % nad něj.
            'tax_rate_low'        => 0.15,
            'tax_rate_high'       => 0.23,
            'tax_high_threshold'  => 1859868, // 36× průměrné mzdy 2027 (51 663), § 16 odst. 1 ZDP
            // § 7 odst. 1 písm. e) bod 1 ZPSZ: OSVČ 29,2 %.
            'social_rate'         => 0.292,
            // § 2 odst. 1 ZPVZP: 13,5 %.
            'health_rate'         => 0.135,
            // § 5b odst. 1 ZPSZ: od roku 2024 55 % daňového základu.
            'social_assessment_pct' => 0.55,
            // § 3a odst. 1 ZPVZP: 50 % daňového základu.
            'health_assessment_pct' => 0.50,
            // § 14 odst. 5 věta první a odst. 13 z. č. 589/1992 Sb.: 35 % × 51 663 =
            // 18 082,05 → 18 083 Kč měsíčně, ročně × 12.
            'social_min_base_main'      => 216996,
            // § 14 odst. 5 věta třetí: 11 % × 51 663 = 5 682,93 → 5 683 Kč × 12.
            'social_min_base_secondary' => 68196,
            'social_max_base'           => 2479824, // 48 × průměrná mzda (§15a z. 589/1992 Sb.)
            // § 10 odst. 2 z. č. 155/1995 Sb.: 2,4 × (48 900 × 1,0565 = 51 662,85)
            // = 123 990,84 → nahoru 123 991 Kč (počítá se z nezaokrouhleného součinu).
            'social_secondary_participation_threshold' => 123991,
            'health_min_base'           => 309978, // 12 × 50 % × 51 663 (§ 3a odst. 2 z. č. 592/1992 Sb.)
            // § 7 odst. 7 písm. a) až d) ZDP: stropy 1 600 000 / 1 200 000 / 600 000 / 800 000 Kč.
            'expense_caps' => [30 => 600000, 40 => 800000, 60 => 1200000, 80 => 1600000],
            // § 15 odst. 4 ZDP: úroky za domácnost nejvýš 150 000 Kč.
            'mortgage_cap' => 150000,
            // Čl. IV body 3 a 4 zák. č. 386/2020 Sb.: bytová potřeba obstaraná před 1. 1. 2021
            // se řídí dosavadním § 15 odst. 3 a 4 ZDP (300 000 Kč).
            'mortgage_cap_pre2021' => 300000,
            'mortgage_pre2021_cutoff' => '2020-12-31',
            // § 15 odst. 6 ZDP: produkty spoření na stáří a pojištění dlouhodobé péče
            // v úhrnu nejvýš 48 000 Kč.
            'pension_cap'  => 48000,
            // § 6 odst. 1 a odst. 2 písm. b) ZDPH: obrat 2 000 000 / 2 536 500 Kč.
            'vat_limit_low'  => 2000000,
            'vat_limit_high' => 2536500,
            // § 47 odst. 1 písm. a) ZDPH: základní sazba 21 %.
            'vat_rate_standard' => 21.0,
            // NV č. 351/2013 Sb., § 2 odst. 1 (znění od 1. 1. 2026, platné i k 1. 1. 2027):
            // repo sazba ČNB zvýšená o 8 procentních bodů.
            'penalty_repo_surcharge_points' => 8.0,
            // § 99a odst. 1 písm. a) ZDPH: čtvrtletní období při obratu do 15 000 000 Kč.
            'vat_quarterly_turnover_limit' => 15000000,
            // § 47 odst. 1 písm. b) ZDPH: snížená sazba 12 %.
            'vat_rate_reduced'  => 12.0,
            // Zákon hranici neobsahuje: oddíly A.4/A.5 a B.2/B.3 kontrolního hlášení dělí
            // pokyny k formuláři podle vyhl. č. 457/2020 Sb. (limit 10 000 Kč vč. daně),
            // metodická informace FS:
            // https://financnisprava.gov.cz/assets/cs/prilohy/d-seznam-dani/Metodicka_informace_k_vyplneni_KH_20240101.pdf
            'kh_item_threshold' => 10000,
            // § 4 odst. 1 z. č. 254/2004 Sb. (znění od 1. 7. 2017, beze změny k 1. 1. 2027): 270 000 Kč.
            'cash_payment_limit' => 270000,
            // § 76 odst. 5 ZDPH: koeficient 95 % a vyšší se považuje za 100 %.
            'vat_coefficient_full_threshold_pct' => 95,
            // § 8 odst. 2 písm. c) a odst. 3, § 10i odst. 3 písm. c) ZDPH: 10 000 EUR.
            'oss_threshold_eur' => 10000,
            // § 8a odst. 1 písm. a) a b) ZoR (znění od 1. 1. 2026, platné k 1. 1. 2027):
            // 50 % po 18 měsících, 100 % po 30 měsících po splatnosti.
            'bad_debt_provision_8a_50pct_months' => 18,
            'bad_debt_provision_8a_100pct_months' => 30,
            // § 8c písm. c) ZoR: nejméně 12 měsíců po splatnosti.
            'bad_debt_provision_8c_months' => 12,
            // § 8c písm. b) a d) ZoR ve znění zák. č. 360/2025 Sb. (účinnost 1. 1. 2026, bez přechodného
            // ustanovení): limit pohledávky i souhrnu za dlužníka a období 50 000 Kč (do 2025 30 000 Kč).
            'bad_debt_provision_8c_limit' => 50000,
            // § 629 odst. 1 z. č. 89/2012 Sb.: promlčecí lhůta tři roky (varování aplikace).
            'receivable_limitation_warning_months' => 36,
            // § 46 odst. 1 písm. i) ZDPH ve znění zák. č. 180/2026 Sb. (účinnost 1. 1. 2027):
            // pohledávka nejvýš 20 000 Kč vč. daně, aspoň 3 měsíce po splatnosti, souhrn
            // za dlužníka nejvýš 100 000 Kč za kalendářní rok. Podle § 33 bodu 2 zák.
            // č. 180/2026 Sb. platí pro opravy uplatněné za období od 1. 1. 2027 u plnění
            // uskutečněných od 1. 1. 2025 — rozhoduje tedy rok opravy, ne rok plnění.
            'bad_debt_small_receivable_limit' => 20000,
            'bad_debt_small_receivable_debtor_year_limit' => 100000,
            'bad_debt_small_receivable_months' => 3,
            // § 23 odst. 3 písm. a) bod 11 ZDP: neuhrazený dluh po 30 měsících od splatnosti.
            'unpaid_liability_aging_months' => 30,
            // § 38a odst. 5 ZDP: dílčí základ § 6 aspoň 50 % = zálohy se neplatí,
            // 15 % až méně než 50 % = poloviční zálohy.
            'advance_employment_exempt_share' => 0.50,
            'advance_employment_half_share' => 0.15,
            // § 74b odst. 3 ZDPH ve znění zák. č. 180/2026 Sb. (§ 32 bod 10), účinné od
            // 1. 1. 2027: třetí kalendářní měsíc po měsíci splatnosti. Pro plnění před tímto
            // datem vybírá Section74bService dosavadní lhůtu podle § 33 bodu 1 téže novely.
            's74b_aging_months' => 3,
            // § 79 odst. 1 písm. a) ZDPH: 12 po sobě jdoucích měsíců přede dnem registrace.
            's79_claim_window_months' => 12,
            // § 78 odst. 3 ZDPH: 5 let, u staveb, jednotek a pozemků 10 let.
            'vat_adjustment_period_years' => [5, 10],
            // § 78a odst. 3 ZDPH: úprava jen při rozdílu větším než 10 procentních bodů.
            'vat_adjustment_tolerance_points' => 10,
            // § 148 odst. 1 DŘ (znění od 1. 1. 2026, platné k 1. 1. 2027): 3 roky.
            'assessment_period_years' => 3,
            // § 30 odst. 1 ZDPH: zjednodušený doklad do 10 000 Kč.
            'simplified_document_limit_with_vat' => 10000,
            // § 110f odst. 2 písm. a) ZDPH: evidence OSS 10 let od konce roku plnění.
            'oss_evidence_retention_years' => 10,
            // § 94 odst. 1 ZDPH: přihláška do 10 pracovních dnů.
            'vat_registration_application_deadline_working_days' => 10,
            // § 21 odst. 1 ZDP: 21 %.
            'corporate_tax_rate' => 0.21,
            // § 36 odst. 1 písm. a) ZDP: zvláštní sazba 15 %.
            'withholding_rate'   => 0.15,
            // `dpp_withholding_limit` drží mzdový ruleset (`dpp.withholding.threshold`
            // 12 500 Kč). Od 2027 už to není hranice srážky, ale samostatného základu
            // zálohy (§ 6 odst. 4 ZDP ve znění zák. č. 360/2025 Sb.); legacy výpočet
            // takový měsíc odmítne ({@see \MyInvoice\Service\Accounting\Payroll\WithholdingTaxCalculator}).
            // § 7 odst. 6 ZDP: příspěvek autora od téhož plátce do 10 000 Kč měsíčně.
            'author_fee_withholding_limit' => 10000,
            // § 7 odst. 1 písm. e) bod 2 ZPSZ: nemocenské pojištění OSVČ 2,7 %.
            'sickness_rate'             => 0.027,
            // § 5b odst. 4 z. č. 589/1992 Sb.: dvojnásobek rozhodného příjmu 5 000 Kč
            // (sdělení MPSV č. 186/2026 Sb.).
            'sickness_min_monthly_base' => 10000,
            // Drží mzdový ruleset (CzechPayrollRulesets2027, sdělení MPSV č. 186/2026 Sb.).
            'sickness_participation_threshold' => self::FROM_PAYROLL_RULESET,
            // § 15 odst. 1 a § 20 odst. 8 ZDP: 15 % (FO) a 10 % (PO). Zvýšený strop 30 %
            // prodloužil zák. č. 24/2025 Sb. jen pro FO za roky 2022 až 2026 a pro PO za
            // období končící do 28. 2. 2027. Hospodářský rok PO končící v lednu nebo únoru
            // 2027 ještě 30 % má; tahle kalendářní sada ho nerozliší.
            'donation_cap_po_pct' => 0.10,
            'donation_cap_fo_pct' => 0.15,
            // § 15 odst. 1 ZDP: úhrn přesáhne 2 % základu daně nebo činí alespoň 1 000 Kč.
            'donation_min_fo'     => 1000,
            'donation_min_fo_pct' => 0.02,
            // § 20 odst. 8 ZDP: bezúplatné plnění alespoň 2 000 Kč.
            'donation_min_po' => 2000,
            // § 35 odst. 1 písm. a) a b) ZDP: 18 000 / 60 000 Kč.
            'disabled_employee_credit'        => 18000,
            'disabled_employee_credit_severe' => 60000,
            // § 38a odst. 2 písm. a), odst. 3 a 4 ZDP: do 30 000 Kč nic, do 150 000 Kč 40 %
            // pololetně (6. a 12. měsíc), nad 150 000 Kč 1/4 čtvrtletně (3., 6., 9., 12. měsíc).
            'advance_threshold_low'  => 30000,
            'advance_threshold_high' => 150000,
            'advance_semiannual_rate' => 0.40,
            'advance_quarterly_rate' => 0.25,
            // § 146 odst. 2 DŘ: záloha na daň se zaokrouhluje na celé stokoruny nahoru.
            'advance_rounding_step' => 100,
            // § 38a odst. 3 a 4 ZDP (splatnost do 15. dne uvedených měsíců).
            'advance_semiannual_months' => [6, 12],
            'advance_quarterly_months' => [3, 6, 9, 12],
            // § 30e odst. 2 ZDP: částka omezení výdajů u vozidla M1 2 000 000 Kč.
            'm1_depreciation_limit' => 2000000,
            // § 30a odst. 1 ZDP: bezemisní vozidlo pořízené 1. 1. 2024 až 31. 12. 2028,
            // 24 měsíců, za prvních 12 měsíců 60 %.
            'extraordinary_depreciation' => ['eligible_from' => '2024-01-01', 'eligible_to' => '2028-12-31', 'total_months' => 24, 'phase1_months' => 12, 'phase1_share' => 0.60],
            // § 31 odst. 1 písm. a) až d) ZDP (tabulky sazeb).
            'depreciation_straight_rates' => [
                'basic' => [1 => [20.0,40.0,33.3], 2 => [11.0,22.25,20.0], 3 => [5.5,10.5,10.0], 4 => [2.15,5.15,5.0], 5 => [1.4,3.4,3.4], 6 => [1.02,2.02,2.0]],
                'p20' => [1 => [40.0,30.0,33.3], 2 => [31.0,17.25,20.0], 3 => [24.4,8.4,10.0]],
                'p15' => [1 => [35.0,32.5,33.3], 2 => [26.0,18.5,20.0], 3 => [19.0,9.0,10.0]],
                'p10' => [1 => [30.0,35.0,33.3], 2 => [21.0,19.75,20.0], 3 => [15.4,9.4,10.0]],
            ],
            // § 32 odst. 1 ZDP (koeficienty pro zrychlené odpisování).
            'depreciation_accelerated_coefficients' => [1 => [3,4,3], 2 => [5,6,5], 3 => [10,11,10], 4 => [20,21,20], 5 => [30,31,30], 6 => [50,51,50]],
            // § 1b odst. 1 až 3 z. č. 563/1991 Sb. (znění od 1. 1. 2026, platné k 1. 1. 2027).
            'entity_category_thresholds' => [
                'micro' => ['assets_net' => 11000000, 'net_turnover' => 22000000, 'employees' => 10],
                'small' => ['assets_net' => 120000000, 'net_turnover' => 240000000, 'employees' => 50],
                'medium' => ['assets_net' => 600000000, 'net_turnover' => 1200000000, 'employees' => 250],
            ],
            // Lhůty pro podání za rok 2027 (v roce 2028), posun víkendu a svátku § 33 odst. 4 DŘ
            // dělá CzechWorkingDays: § 136 odst. 1 a 2 DŘ (3 / 4 / 6 měsíce: 1. 4., 1. 5. → 2. 5.,
            // 1. 7.); přehledy do měsíce od uplynutí lhůty pro přiznání (§ 15 odst. 1 ZPSZ,
            // § 24 odst. 2 ZPVZP); zálohy zdravotní do 8. dne (§ 7 odst. 2 ZPVZP), zálohy daně
            // do 15. dne (§ 38a odst. 3 a 4 ZDP). S poradcem 1. 7. 2028 je sobota → 3. 7. 2028,
            // přehledy proto do 3. 8. 2028, ne 1. 8.
            'filing_deadlines' => ['dpfo_paper' => '04-01', 'dpfo_electronic' => '05-02', 'advisor' => '07-01', 'insurance_electronic' => '06-02', 'insurance_advisor' => '08-03', 'health_advance_day' => 8, 'tax_advance_day' => 15],
            // § 21 odst. 1 ZDP: PO na celé tisíce Kč dolů.
            'rounding_base_po' => 1000,
            // § 16 odst. 2 ZDP: FO na celá sta Kč dolů.
            'rounding_base_fo' => 100,
        ],
    ];
}
