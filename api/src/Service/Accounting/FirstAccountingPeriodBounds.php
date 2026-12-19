<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting;

/**
 * Povolené konce PRVNÍHO účetního období (§ 3 odst. 2 ZoÚ) — SSOT pro validaci
 * změny hranic ({@see \MyInvoice\Action\Accounting\AccountingPeriodAction::updateStart})
 * i pro nabídku v seznamu období.
 *
 * První období začíná dnem vzniku a končí koncem účetního roku, do kterého vznik
 * spadá. Vznikla-li účetní jednotka v posledních třech měsících kalendářního nebo
 * hospodářského roku, smí první období ukončit až koncem následujícího roku
 * (prodloužené první období, např. 10. 11. 2026 – 31. 12. 2027). Zdaňovací období
 * DPPO se s ním kryje (§ 21a písm. d) ZDP), label období je rok jeho konce.
 */
final class FirstAccountingPeriodBounds
{
    /** Kolik posledních měsíců účetního roku dovoluje prodloužit první období. */
    public const PROLONG_LAST_MONTHS = 3;

    /**
     * @param FiscalCalendar $calendar kalendář firmy (prodloužená období se ignorují)
     * @return list<array{ends_on:string, fiscal_year:int, prolonged:bool}> řádný konec, případně prodloužený
     */
    public static function allowedEnds(FiscalCalendar $calendar, string $startsOn): array
    {
        $base = $calendar->base();
        $year = $base->fiscalYearOfDate($startsOn);
        $regularEnd = $base->periodEnd($year);
        $ends = [['ends_on' => $regularEnd, 'fiscal_year' => $year, 'prolonged' => false]];
        if (self::mayProlong($base, $startsOn)) {
            $ends[] = ['ends_on' => $base->periodEnd($year + 1), 'fiscal_year' => $year + 1, 'prolonged' => true];
        }
        return $ends;
    }

    /** Začátek leží v posledních třech měsících účetního roku. */
    public static function mayProlong(FiscalCalendar $calendar, string $startsOn): bool
    {
        $base = $calendar->base();
        $year = $base->fiscalYearOfDate($startsOn);
        $from = (new \DateTimeImmutable($base->periodEnd($year)))
            ->modify('+1 day')
            ->modify('-' . self::PROLONG_LAST_MONTHS . ' months')
            ->format('Y-m-d');
        return $startsOn >= $from;
    }

    /**
     * Label povoleného konce, nebo null, když konec k začátku nepatří.
     */
    public static function labelFor(FiscalCalendar $calendar, string $startsOn, string $endsOn): ?int
    {
        foreach (self::allowedEnds($calendar, $startsOn) as $end) {
            if ($end['ends_on'] === $endsOn) {
                return $end['fiscal_year'];
            }
        }
        return null;
    }
}
