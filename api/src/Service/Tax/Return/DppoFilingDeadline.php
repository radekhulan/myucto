<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\AccountingSupplierSettingsRepository;
use MyInvoice\Service\Accounting\FiscalCalendar;

/**
 * Lhůta pro podání DPPO počítaná od konce skutečného účetního období (§ 136 odst. 1 a 2 DŘ):
 * tři měsíce, elektronicky čtyři, s daňovým poradcem nebo povinným auditem šest. Konec lhůty
 * na víkendu či svátku se posouvá na pracovní den (§ 33 odst. 4 DŘ). Za období před změnou
 * zdaňovacího období platí vždy tři měsíce (§ 38ma odst. 2 ZDP).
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

    /** Lhůta, která se na firmu vztahuje, podává-li elektronicky. $beforeChange je příznak z {@see periods()}, null ho zjistí. */
    public function forPeriodEnd(int $supplierId, string $endsOn, ?bool $beforeChange = null): string
    {
        if ($beforeChange ?? $this->isBeforePeriodChange($supplierId, $endsOn)) {
            return self::paper($endsOn);
        }
        $extended = TaxRepresentationService::isTaxAdvisor(TaxRepresentationService::statusAt($this->db->pdo(), $supplierId, self::paper($endsOn)))
            || (bool) ((new AccountingSupplierSettingsRepository($this->db))->get($supplierId)['statutory_audit'] ?? false);

        return $extended ? self::from($endsOn, '07-01') : self::electronic($endsOn);
    }

    /** Období předcházející změně zdaňovacího období (§ 38ma odst. 1 písm. c) ZDP). */
    private function isBeforePeriodChange(int $supplierId, string $endsOn): bool
    {
        $change = FiscalCalendar::returnToCalendarYear((new AccountingPeriodRepository($this->db))->fiscalCalendarSnapshot($supplierId)['periods']);

        return $change !== null && $change['ends_on'] === substr($endsOn, 0, 10);
    }

    /**
     * Účetní období kolem dne $today s označením, pod kterým se DPPO podává. Nezaložené
     * období doplní kalendář firmy, pokud nezasahuje do některého založeného.
     *
     * @return list<array{year:int, starts_on:string, ends_on:string, before_change:bool}> vzestupně podle konce, `before_change` {@see isBeforePeriodChange()}
     */
    public function periods(int $supplierId, string $today): array
    {
        $snapshot = (new AccountingPeriodRepository($this->db))->fiscalCalendarSnapshot($supplierId);
        $changeEnd = FiscalCalendar::returnToCalendarYear($snapshot['periods'])['ends_on'] ?? null;
        $periods = array_map(static fn (array $p): array => [
            'year' => (int) $p['fiscal_year'],
            'starts_on' => substr((string) $p['starts_on'], 0, 10),
            'ends_on' => substr((string) $p['ends_on'], 0, 10),
            'before_change' => substr((string) $p['ends_on'], 0, 10) === $changeEnd,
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
            $periods[] = ['year' => $label, 'starts_on' => $start, 'ends_on' => $end, 'before_change' => false];
        }
        usort($periods, static fn (array $a, array $b): int => strcmp($a['ends_on'], $b['ends_on']));

        return $periods;
    }

    private static function from(string $endsOn, string $monthDay): string
    {
        return PaidTaxAdvances::deadlineFrom(PaidTaxAdvances::periodAfter($endsOn)[0], $monthDay);
    }
}
