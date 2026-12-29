<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Absence;

/**
 * Kolik hodin započítaných překážek smí do odpracované doby pro dovolenou.
 *
 * § 216 odst. 2 ZP: pracovní neschopnost, karanténa, rodičovská dovolená a jiné
 * důležité osobní překážky se za výkon práce považují JEN DOHROMADY do
 * 20násobku týdenní pracovní doby v kalendářním roce. § 216 odst. 3: a to jen
 * tehdy, když zaměstnanec mimo dobu jejich trvání odpracoval aspoň 12násobek.
 *
 * Výjimky z limitu (pracovní úraz, nemoc z povolání, rodičovská po dobu, kdy by
 * matka mohla čerpat mateřskou) z druhu nepřítomnosti poznat nejde, řeší je
 * ruční výpočet nároku. Ostatní druhy (mateřská, ošetřování, překážky podle
 * nařízení vlády č. 590/2006 Sb.) limit nemají.
 */
final class LeaveAbsenceCreditLimiter
{
    public const LIMITED_TYPES = ['dpn', 'quarantine', 'parental', 'unpaid_leave'];
    public const REASON_TWENTY_WEEKS = 'twenty_weeks_limit';
    public const REASON_TWELVE_WEEKS = 'twelve_weeks_not_worked';

    private const LIMIT_WEEKS = 20;
    private const REQUIRED_WORKED_WEEKS = 12;

    /**
     * @param list<array{type:string,minutes:int}> $absences započítané nepřítomnosti v pořadí podle data
     * @param int $workedMinutes odpracovaná doba včetně dovolené a svátků, bez těchto nepřítomností
     * @return list<array{minutes:int,reason:?string}>
     */
    public static function apply(array $absences, int $workedMinutes, int $weeklyMinutes): array
    {
        foreach ($absences as $absence) {
            if (!in_array($absence['type'], self::LIMITED_TYPES, true)) {
                $workedMinutes += $absence['minutes'];
            }
        }
        $workedEnough = $workedMinutes >= self::REQUIRED_WORKED_WEEKS * $weeklyMinutes;
        $remaining = self::LIMIT_WEEKS * $weeklyMinutes;

        $credited = [];
        foreach ($absences as $absence) {
            if (!in_array($absence['type'], self::LIMITED_TYPES, true)) {
                $credited[] = ['minutes' => $absence['minutes'], 'reason' => null];
                continue;
            }
            if (!$workedEnough) {
                $credited[] = ['minutes' => 0, 'reason' => self::REASON_TWELVE_WEEKS];
                continue;
            }
            $minutes = min($absence['minutes'], $remaining);
            $remaining -= $minutes;
            $credited[] = [
                'minutes' => $minutes,
                'reason' => $minutes < $absence['minutes'] ? self::REASON_TWENTY_WEEKS : null,
            ];
        }

        return $credited;
    }
}
