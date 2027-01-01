<?php

declare(strict_types=1);

namespace MyInvoice\Service\Invoice;

use DateTimeImmutable;

/**
 * Synchronizuje měsíc/rok v popisku položky s konkrétním datem (typicky DUZP
 * vygenerované faktury). Na rozdíl od {@see MonthIncrementer} nepřičítá +N
 * měsíců — nahrazuje pattern M/YYYY přímo měsícem/rokem z předaného data.
 *
 * Použití v {@see RecurringInvoiceGenerator}: popis šablony obsahuje období
 * (např. "Hosting - 05/2026"). Při každém vygenerování se M/YYYY synchronizuje
 * k tax_date (DUZP) faktury, takže:
 *   - 1. cyklus (issue/tax_date 5/2026) → "05/2026"
 *   - 2. cyklus (issue/tax_date 6/2026) → "06/2026"
 *   - šablonová hodnota se nikdy nemění; sync je idempotentní
 *
 * Podporované formáty (stejné jako {@see MonthIncrementer}, jen místo inkrementu
 * substituce — rok musí být přesně 4 číslice, jinak je dvojice ambiguózní):
 *   M/YYYY, MM/YYYY        "3/2026"   → "5/2026"    (pro target 5/2026)
 *   YYYY-MM, YYYY-M        "2026-03"  → "2026-05"
 *   YYYY/MM                "2026/03"  → "2026/05"
 *   MM.YYYY, M.YYYY        "12.2025"  → "5.2026"
 *   MM-YYYY, M-YYYY        "12-2025"  → "5-2026"
 *
 * Rozsah měsíců ("01/2026 - 12/2026") si drží délku a posune se o celé násobky této
 * délky tak, aby cílový měsíc ležel uvnitř: pro 1/2027 vyjde "01/2027 - 12/2027".
 * Čtvrtletí ("Q1/2026", "1Q/2026") se nahradí čtvrtletím cílového data.
 *
 * Zachovává původní separátor i zero-padding měsíce.
 * Plná data ("2026-05-15", "20.5.2026") jsou chráněna lookaroundy a nemění se,
 * stejně jako číslo uvozené „č.", „číslo" nebo „#" ("Smlouva č. 12/2024").
 */
final class MonthSynchronizer
{
    private const PATTERN = '/
        (?<number>(?<![\pL\d])(?:č\.|číslo|\#)\s*\d[\d.\/\-]*)
      | (?<![\pL\d])(?<qpre>Q)(?<qnum>[1-4])(?<qsep>[\/\-.\ ])(?<qyear>\d{4})(?![\d.\/\-])
      | (?<![\pL\d.\/\-])(?<rnum>[1-4])(?<rsuf>Q)(?<rsep>[\/\-.\ ])(?<ryear>\d{4})(?![\d.\/\-])
      | (?<![\d.\/\-])(?<from>\d{1,4}(?<sep>[.\/\-])\d{1,4})
        (?<dash>(?:(?<!\s)[-–—](?!\s)|\s+(?:[-–—]|až|do|to)\s+))
        (?<to>\d{1,4}\k<sep>\d{1,4})(?![\d.\/\-])
      | (?<![\d.\/\-])(?<single>\d{1,4}[.\/\-]\d{1,4})(?![\d.\/\-])
    /xiu';

    public static function syncTo(string $text, DateTimeImmutable $target): string
    {
        $year  = (int) $target->format('Y');
        $month = (int) $target->format('n');
        $index = $year * 12 + $month - 1;
        $quarter = intdiv($month - 1, 3) + 1;

        return preg_replace_callback(
            self::PATTERN,
            static function (array $m) use ($year, $index, $quarter): string {
                if ($m['number'] !== null) {
                    return $m[0];
                }
                if ($m['qpre'] !== null) {
                    return $m['qpre'] . $quarter . $m['qsep'] . $year;
                }
                if ($m['rsuf'] !== null) {
                    return $quarter . $m['rsuf'] . $m['rsep'] . $year;
                }
                if ($m['single'] !== null) {
                    return self::replaceMonth($m['single'], $index);
                }
                $from = self::monthIndex($m['from']);
                $to   = self::monthIndex($m['to']);
                // Úvodní nula u jednoho konce platí pro oba: z "07/2026 - 12/2026" je "01/2027 - 06/2027".
                $padded = (self::parse($m['from'])['padded'] ?? false) || (self::parse($m['to'])['padded'] ?? false);
                if ($from === null || $to === null || $to < $from) {
                    return self::replaceMonth($m['from'], $index) . $m['dash'] . self::replaceMonth($m['to'], $index);
                }
                $length = $to - $from + 1;
                $shift  = (int) floor(($index - $from) / $length) * $length;
                return self::replaceMonth($m['from'], $from + $shift, $padded)
                    . $m['dash'] . self::replaceMonth($m['to'], $to + $shift, $padded);
            },
            $text,
            flags: PREG_UNMATCHED_AS_NULL,
        ) ?? $text;
    }

    /** Pořadí měsíce (rok × 12 + měsíc − 1), nebo null, když dvojice není měsíc a čtyřmístný rok. */
    private static function monthIndex(string $token): ?int
    {
        $parts = self::parse($token);
        return $parts === null ? null : $parts['year'] * 12 + $parts['month'] - 1;
    }

    private static function replaceMonth(string $token, int $index, bool $forcePadding = false): string
    {
        $parts = self::parse($token);
        if ($parts === null) {
            return $token;
        }
        $year  = intdiv($index, 12);
        $month = $index % 12 + 1;
        $monthStr = $forcePadding || $parts['padded'] ? sprintf('%02d', $month) : (string) $month;
        return $parts['year_first'] ? $year . $parts['sep'] . $monthStr : $monthStr . $parts['sep'] . $year;
    }

    /**
     * ISO formát "YYYY-MM" měsíc vždy paduje (konvence), month-first formáty jen když
     * uživatel sám napsal úvodní nulu.
     *
     * @return array{year:int, month:int, sep:string, year_first:bool, padded:bool}|null
     */
    private static function parse(string $token): ?array
    {
        if (preg_match('/^(\d{1,4})([.\/\-])(\d{1,4})$/', $token, $m) !== 1) {
            return null;
        }
        [, $left, $sep, $right] = $m;
        $yearFirst = strlen($left) === 4 && strlen($right) <= 2;
        if (!$yearFirst && !(strlen($right) === 4 && strlen($left) <= 2)) {
            return null;
        }
        $month = (int) ($yearFirst ? $right : $left);
        if ($month < 1 || $month > 12) {
            return null;
        }
        return [
            'year'       => (int) ($yearFirst ? $left : $right),
            'month'      => $month,
            'sep'        => $sep,
            'year_first' => $yearFirst,
            'padded'     => $yearFirst || (strlen($left) === 2 && $left[0] === '0'),
        ];
    }
}
