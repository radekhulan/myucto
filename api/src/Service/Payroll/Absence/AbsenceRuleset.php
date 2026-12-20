<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Absence;

use MyInvoice\Service\Payroll\Ruleset\PayrollRuleValue;
use MyInvoice\Service\Payroll\Ruleset\PayrollRulesetDomain;
use MyInvoice\Service\Payroll\Ruleset\PayrollRulesetProvider;
use MyInvoice\Service\Payroll\Ruleset\PayrollRulesetVersion;
use MyInvoice\Service\Payroll\Ruleset\PayrollRulesetYearCoverage;

/**
 * Jediná čtecí cesta k zákonným číslům absencí, průměrů a dovolené.
 *
 * Tahle čísla (60 % náhrada při DPN, 14denní okno § 192, hranice 21 odpracovaných
 * dnů § 355, parametry dovolené § 213) se historicky měnila a mění se dál. Dokud
 * žila jako literály v kalkulátorech, změna v administraci rulesetů se do absencí
 * nepromítla a výsledky se rozešly s mzdovým listem. Proto je čte výhradně tenhle
 * objekt — kdo potřebuje zákonné číslo absence, jde přes něj.
 */
final class AbsenceRuleset
{
    private function __construct(public readonly PayrollRulesetVersion $version) {}

    public static function forDate(PayrollRulesetProvider $rulesets, string $date): self
    {
        return new self(
            $rulesets->forDate(PayrollRulesetDomain::CompensationAverages, $date),
        );
    }

    /**
     * Ruleset pro okno náhrady § 192 ZP neschopnosti, která vznikla `$onset`.
     *
     * Den vzniku před prvním rulesetem má typicky neschopnost převzatá z předchozího
     * programu jako historická evidence (ručně ji před prvním rulesetem zapsat nejde),
     * která trvá do období s rulesetem. Okno ovlivní jen tu pozdější část a ta se
     * počítá podle prvního rulesetu; délka okna (14 dnů) se od roku 2014 nezměnila.
     * Na den PO posledním rulesetu se fallback nevztahuje, ten dál selže.
     */
    public static function forSicknessWindow(PayrollRulesetProvider $rulesets, string $onset): self
    {
        $first = PayrollRulesetYearCoverage::firstCoveredDate($rulesets, PayrollRulesetDomain::CompensationAverages);

        return self::forDate($rulesets, $first !== null && $onset < $first ? $first : $onset);
    }

    public static function forYear(PayrollRulesetProvider $rulesets, int $year): self
    {
        return self::forDate($rulesets, sprintf('%04d-01-01', $year));
    }

    public function hourlyBoundaryMinor(int $band): int
    {
        return $this->integer("wage_compensation.hourly_boundary_{$band}_minor");
    }

    public function reductionBandBasisPoints(int $band): int
    {
        return $this->rateBasisPoints("wage_compensation.reduction_band_{$band}_rate");
    }

    public function compensationRateBasisPoints(): int
    {
        return $this->rateBasisPoints('wage_compensation.compensation_rate');
    }

    /** Okno náhrady mzdy při DPN podle § 192 ZP (historicky 21, dnes 14 dnů). */
    public function sicknessWindowCalendarDays(): int
    {
        return $this->integer('wage_compensation.window_calendar_days');
    }

    /**
     * Poslední den okna náhrady mzdy.
     *
     * `$carriedCalendarDays` jsou dny okna vyčerpané ještě PŘED `$windowFrom` — typicky
     * u neschopnosti převzaté z jiného mzdového programu, která u nás pokračuje
     * (`payroll_absences.sickness_window_carried_days`, migrace 1850). Okno je jedna
     * souvislá řada kalendářních dnů od vzniku neschopnosti, ne nárok každého plátce
     * zvlášť, takže se o ně zkracuje. Vyčerpané okno vrací den PŘED začátkem, čímž
     * volajícím vyjde prázdný rozsah a náhrada se neposkytne vůbec.
     */
    public function sicknessWindowEnd(
        \DateTimeImmutable $windowFrom,
        int $carriedCalendarDays = 0,
    ): \DateTimeImmutable {
        // Vyčerpat se dá nejvýš celé okno; víc dnů než jeho délka posune konec zpět
        // o nesmyslný počet dnů a rozsah by pak nebyl prázdný, ale obrácený.
        $remaining = max(0, $this->sicknessWindowCalendarDays() - max(0, $carriedCalendarDays));

        return $windowFrom->modify(($remaining - 1) . ' days');
    }

    /** Podpůrčí doba otcovské podle § 38b odst. 1 z. č. 187/2006 Sb. */
    public function paternitySupportDays(): int
    {
        return $this->integer('sickness_benefit.paternity_support_days');
    }

    /** Podpůrčí doba ošetřovného podle § 40 odst. 1 písm. a) z. č. 187/2006 Sb. */
    public function careSupportDays(): int
    {
        return $this->integer('sickness_benefit.care_support_days');
    }

    /**
     * Podpůrčí doba ošetřovného u osamělého pojištěnce s dítětem do 16 let
     * podle § 40 odst. 1 písm. b) z. č. 187/2006 Sb.
     */
    public function careSupportDaysLoneCarer(): int
    {
        return $this->integer('sickness_benefit.care_support_days_lone_carer');
    }

    /** Hranice odpracovaných dnů pro skutečný průměr podle § 355 ZP. */
    public function averageEarningMinimumWorkedDays(): int
    {
        return $this->integer('average_earning.minimum_worked_days');
    }

    /** Zákonné minimum výměry dovolené podle § 213 odst. 1 ZP. */
    public function leaveStatutoryMinimumWeeks(): int
    {
        return $this->integer('leave.entitlement_weeks.statutory_minimum');
    }

    public function leaveMinimumContinuousCalendarDays(): int
    {
        return $this->integer('leave.minimum_continuous_calendar_days');
    }

    public function leaveMinimumWorkedWeekMultiples(): int
    {
        return $this->integer('leave.minimum_worked_week_multiples');
    }

    /** Strop odpracovaných násobků i jmenovatel ročního poměru — týdny v roce. */
    public function leaveWeeksPerYear(): int
    {
        return $this->integer('leave.weeks_per_year');
    }

    /**
     * Fikce týdenní pracovní doby u DPP/DPČ pro účely dovolené (20 hodin)
     * podle § 77 odst. 8 ZP, vloženého zák. č. 281/2023 Sb. od 1. 1. 2024.
     * Číslo i znění jsou stejné ve znění účinném od 1. 11. 2026 i od 1. 1. 2027
     * (ověřeno 2026-12-20), ruleset 2027 cituje totéž; § 213 má jen odstavce
     * 1 až 5.
     */
    public function leaveAgreementWeeklyMinutes(): int
    {
        return $this->integer('leave.agreement_weekly_minutes');
    }

    private function integer(string $key): int
    {
        $value = $this->raw($key);
        if (!is_int($value->value) || $value->value <= 0) {
            throw new \LogicException("Ruleset neobsahuje kladný celočíselný parametr {$key}.");
        }

        return $value->value;
    }

    private function rateBasisPoints(string $key): int
    {
        $text = $this->raw($key)->value;
        if (!is_string($text) || preg_match('/^0\.([0-9]{1,4})$/', $text, $match) !== 1) {
            throw new \LogicException("Ruleset neobsahuje kanonickou desetinnou sazbu {$key}.");
        }
        $basisPoints = (int) str_pad($match[1], 4, '0');
        if ($basisPoints <= 0 || $basisPoints > 10_000) {
            throw new \LogicException("Ruleset obsahuje neplatnou sazbu {$key}.");
        }

        return $basisPoints;
    }

    private function raw(string $key): PayrollRuleValue
    {
        $value = $this->version->parameters[$key] ?? null;
        if (!$value instanceof PayrollRuleValue) {
            throw new \LogicException("Ruleset neobsahuje parametr {$key}.");
        }

        return $value;
    }
}
