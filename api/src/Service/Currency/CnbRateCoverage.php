<?php

declare(strict_types=1);

namespace MyInvoice\Service\Currency;

use MyInvoice\Service\Report\CzechWorkingDays;

/**
 * Pokrytí kurzů ČNB pro měny a období ({@see CnbRateHistory::coverage()}, {@see CnbRateHistory::ensure()}).
 *
 * Kurz je potřeba ke každému pracovnímu dni období (ČNB vyhlašuje jen v pracovní dny,
 * víkend a svátek kryje kurz posledního vyhlášeného dne, stejně jako lookup kurzu).
 * `missing` = pracovní dny bez kurzu, `unknown` = měny, které ČNB v denním kurzovním
 * lístku nevyhlašuje (kurz k nim nejde dohledat nikdy, převod je nečte z tabulky kurzů).
 */
final class CnbRateCoverage
{
    /**
     * @param list<string> $currencies požadované měny (velkými písmeny, bez CZK)
     * @param array<string,list<string>> $missing měna => pracovní dny bez kurzu (Y-m-d, vzestupně)
     * @param list<string> $unknown měny, které ČNB nevyhlašuje
     * @param list<int> $fetchedYears roky doplněné stažením ročního souboru
     * @param list<int> $failedYears roky, jejichž stažení selhalo
     */
    public function __construct(
        public readonly array $currencies,
        public readonly string $from,
        public readonly string $to,
        public readonly array $missing,
        public readonly array $unknown,
        public readonly int $cachedDays,
        public readonly int $fetchedDays,
        public readonly array $fetchedYears = [],
        public readonly array $failedYears = [],
    ) {}

    public static function none(): self
    {
        return new self([], '', '', [], [], 0, 0);
    }

    /** Převod bez cizích měn: kurzy nepotřebuje. */
    public function isEmpty(): bool
    {
        return $this->currencies === [];
    }

    public function complete(): bool
    {
        return $this->missing === [];
    }

    /** Roky, ve kterých chybí aspoň jeden kurz. @return list<int> */
    public function missingYears(): array
    {
        $years = [];
        foreach ($this->missing as $dates) {
            foreach ($dates as $date) {
                $years[(int) substr($date, 0, 4)] = true;
            }
        }
        $years = array_keys($years);
        sort($years);
        return $years;
    }

    /**
     * Chybějící dny měny sloučené do souvislých úseků (mezi dny úseku leží jen víkendy a svátky).
     *
     * @return array<string,list<array{from:string,to:string}>>
     */
    public function missingRanges(): array
    {
        $out = [];
        foreach ($this->missing as $currency => $dates) {
            $ranges = [];
            foreach ($dates as $date) {
                $last = $ranges === [] ? null : $ranges[count($ranges) - 1]['to'];
                if ($last !== null && self::nextWorkingDay($last) === $date) {
                    $ranges[count($ranges) - 1]['to'] = $date;
                } else {
                    $ranges[] = ['from' => $date, 'to' => $date];
                }
            }
            $out[$currency] = $ranges;
        }
        return $out;
    }

    /** Text chybějících období: `EUR 2. 1. 2026 - 23. 9. 2026, USD 5. 1. 2026`. */
    public function describeMissing(): string
    {
        $parts = [];
        foreach ($this->missingRanges() as $currency => $ranges) {
            $texts = array_map(static fn (array $r): string => $r['from'] === $r['to']
                ? self::czDate($r['from']) : self::czDate($r['from']) . ' - ' . self::czDate($r['to']), $ranges);
            if (count($texts) > 4) {
                $texts = [...array_slice($texts, 0, 3), sprintf('a dalších %d úseků', count($texts) - 3)];
            }
            $parts[] = $currency . ' ' . implode(', ', $texts);
        }
        return implode('; ', $parts);
    }

    /** Příkaz, který chybějící roky doplní ručně. */
    public function backfillCommand(): string
    {
        $years = $this->missingYears();
        if ($years === []) {
            return '';
        }
        return sprintf('php api/bin/backfill-cnb-rates.php --from=%d --to=%d --apply', min($years), max($years));
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'currencies' => $this->currencies,
            'from' => $this->from,
            'to' => $this->to,
            'complete' => $this->complete(),
            'missing' => $this->missingRanges(),
            'unknown' => $this->unknown,
            'cached_days' => $this->cachedDays,
            'fetched_days' => $this->fetchedDays,
            'fetched_years' => $this->fetchedYears,
            'failed_years' => $this->failedYears,
        ];
    }

    public static function czDate(string $date): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $d === false ? $date : $d->format('j. n. Y');
    }

    private static function nextWorkingDay(string $date): string
    {
        $d = new \DateTimeImmutable($date);
        do {
            $d = $d->modify('+1 day');
        } while (!CzechWorkingDays::isWorkingDay($d));
        return $d->format('Y-m-d');
    }
}
