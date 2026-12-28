<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\AccountingSupplierSettingsRepository;
use MyInvoice\Service\Accounting\FiscalCalendar;
use MyInvoice\Service\Report\CzechWorkingDays;

/**
 * Lhůta pro podání DPPO počítaná od konce skutečného účetního období (§ 136 odst. 1 a 2 DŘ):
 * tři měsíce, elektronicky čtyři, s daňovým poradcem nebo povinným auditem šest. Konec lhůty
 * na víkendu či svátku se posouvá na pracovní den (§ 33 odst. 4 DŘ). Za období před změnou
 * zdaňovacího období platí vždy tři měsíce (§ 38ma odst. 2 ZDP) a za část období před vstupem
 * do likvidace 30 dnů ode dne vstupu (§ 240c DŘ), prodloužit je nejde.
 */
final class DppoFilingDeadline
{
    public function __construct(private readonly Connection $db) {}

    public static function paper(string $endsOn): string
    {
        return self::from($endsOn, '04-01');
    }

    public static function electronic(string $endsOn): string
    {
        return self::from($endsOn, '05-01');
    }

    /** Šest měsíců, podává-li daňový poradce nebo má-li firma povinný audit. */
    public static function extended(string $endsOn): string
    {
        return self::from($endsOn, '07-01');
    }

    /** Lhůta, která se na firmu vztahuje, podává-li elektronicky. */
    public function forPeriodEnd(int $supplierId, string $endsOn): string
    {
        $calendar = (new AccountingPeriodRepository($this->db))->fiscalCalendar($supplierId);
        $year = $calendar->fiscalYearOfDate($endsOn);
        $fixed = $calendar->periodEnd($year) === substr($endsOn, 0, 10) ? self::fixed($calendar, $year, $endsOn) : null;

        return $this->forPeriod($supplierId, ['ends_on' => $endsOn, 'fixed_deadline' => $fixed]);
    }

    /**
     * Totéž pro období z {@see periods()}, bez dalšího čtení účetních období.
     *
     * @param array{ends_on:string, fixed_deadline:?string} $period
     */
    public function forPeriod(int $supplierId, array $period): string
    {
        return $period['fixed_deadline']
            ?? ($this->isExtended($supplierId, $period['ends_on']) ? self::extended($period['ends_on']) : self::electronic($period['ends_on']));
    }

    /** Podání daňovým poradcem nebo povinný audit prodlužují lhůtu na šest měsíců (§ 136 odst. 2 DŘ). */
    public function isExtended(int $supplierId, string $endsOn): bool
    {
        return TaxRepresentationService::isTaxAdvisor(TaxRepresentationService::statusAt($this->db->pdo(), $supplierId, self::paper($endsOn)))
            || (bool) ((new AccountingSupplierSettingsRepository($this->db))->get($supplierId)['statutory_audit'] ?? false);
    }

    /** Lhůta, kterou nejde prodloužit, nebo null. */
    private static function fixed(FiscalCalendar $calendar, int $year, string $endsOn): ?string
    {
        if ($calendar->isPeriodChange($year)) {
            return self::paper($endsOn);
        }
        if (!$calendar->isBeforeSplit($year)) {
            return null;
        }
        $last = (new \DateTimeImmutable(PaidTaxAdvances::periodAfter($endsOn)[0]))->modify('+30 days');

        return CzechWorkingDays::deadline((int) $last->format('Y'), (int) $last->format('n'), (int) $last->format('j'));
    }

    /**
     * Účetní období kolem dne $today s označením, pod kterým se DPPO podává. Nezaložené
     * období doplní kalendář firmy, pokud nezasahuje do některého založeného.
     *
     * @return list<array{year:int, starts_on:string, ends_on:string, fixed_deadline:?string}> vzestupně podle konce, `fixed_deadline` je lhůta, kterou nejde prodloužit
     */
    public function periods(int $supplierId, string $today): array
    {
        $snapshot = (new AccountingPeriodRepository($this->db))->fiscalCalendarSnapshot($supplierId);
        $periods = array_map(static fn (array $p): array => [
            'year' => (int) $p['fiscal_year'],
            'starts_on' => substr((string) $p['starts_on'], 0, 10),
            'ends_on' => substr((string) $p['ends_on'], 0, 10),
            'fixed_deadline' => self::fixed($snapshot['calendar'], (int) $p['fiscal_year'], (string) $p['ends_on']),
        ], $snapshot['periods']);
        $calendar = $snapshot['calendar']->base();
        $year = (int) substr($today, 0, 4);
        $stored = $periods;
        foreach ([$year - 2, $year - 1, $year] as $label) {
            $start = $calendar->periodStart($label);
            $end = $calendar->periodEnd($label);
            foreach ($stored as $p) {
                if ($p['year'] === $label || ($p['starts_on'] <= $end && $p['ends_on'] >= $start)) {
                    continue 2;
                }
            }
            $periods[] = ['year' => $label, 'starts_on' => $start, 'ends_on' => $end, 'fixed_deadline' => null];
        }
        usort($periods, static fn (array $a, array $b): int => strcmp($a['ends_on'], $b['ends_on']));

        return $periods;
    }

    private static function from(string $endsOn, string $monthDay): string
    {
        return PaidTaxAdvances::deadlineFrom(PaidTaxAdvances::periodAfter($endsOn)[0], $monthDay);
    }
}
