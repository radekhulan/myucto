<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll;

/** `2026-02` i `2026-02-01` → `02/2026` */
final class PayrollPeriodLabel
{
    public static function monthYear(string $period): string
    {
        if (preg_match('/^(\d{4})-(\d{2})(?:-\d{2})?/', $period, $match) !== 1) {
            return $period;
        }

        return $match[2] . '/' . $match[1];
    }

    /** `2026-02` i `2026-02-01` → `únor 2026` */
    public static function inWords(string $period): string
    {
        $months = [
            '01' => 'leden', '02' => 'únor', '03' => 'březen', '04' => 'duben',
            '05' => 'květen', '06' => 'červen', '07' => 'červenec', '08' => 'srpen',
            '09' => 'září', '10' => 'říjen', '11' => 'listopad', '12' => 'prosinec',
        ];
        if (preg_match('/^(\d{4})-(\d{2})(?:-\d{2})?$/D', $period, $match) !== 1
            || !isset($months[$match[2]])
        ) {
            return $period;
        }

        return $months[$match[2]] . ' ' . $match[1];
    }
}
