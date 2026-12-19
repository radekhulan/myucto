<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting;

/**
 * Kalendář zdaňovacího/účetního období — čistá hodnota bez DB závislostí.
 *
 * Řeší mapování datum ↔ label období (`fiscal_year`) a hranice období pro
 * kalendářní i hospodářský rok (§21a ZDP). Konvence labelu je shodná se
 * systémem (F4 {@see \MyInvoice\Service\Accounting\Closing\ClosingService}
 * a {@see \MyInvoice\Repository\AccountingPeriodRepository::ensureOpenPeriodFor}):
 * **label = kalendářní rok počátku období** (`year(starts_on)`).
 *
 * Hospodářský rok dle §21a vždy začíná PRVNÍM dnem měsíce jiného než leden,
 * takže `startDay` je pro účely měsíčního bucketingu vždy 1 (žádná nejednoznačnost
 * uvnitř měsíce). Default = kalendářní rok (1. 1.) → chování shodné s dřívějším
 * `substr($date, 0, 4)`, kalendářní poplatníci se tím nemění.
 *
 * `monthIndex` = absolutní index měsíce `rok*12 + (měsíc-1)`, jak jej používají
 * měsíční strategie odpisů.
 *
 * Prodloužené první období (§ 3 odst. 2 ZoÚ: účetní jednotka vzniklá v posledních třech
 * měsících roku smí první období ukončit až koncem následujícího roku, např. 10. 11. 2026 –
 * 31. 12. 2027) nese label roku svého KONCE: za ten rok se podává přiznání a podle něj
 * ho hledá uzávěrka, DPPO i odpisy. Kalendář s takovým obdobím ({@see withPeriods()})
 * mapuje všechny dny i měsíce období na jeho label, `periodStart`/`periodEnd` labelu
 * vrací skutečné hranice a sousední roky se o něj zkracují. Režim firmy (`startMonth`,
 * `isCalendar`) se tím nemění. Rok bez prodlouženého období se chová přesně jako dřív.
 */
final class FiscalCalendar
{
    /**
     * @param int $startMonth 1..12 — měsíc počátku období
     * @param int $startDay   1..31 — den počátku (u hospodářského roku vždy 1)
     * @param list<array{fiscal_year:int, starts_on:string, ends_on:string}> $extendedPeriods
     *        období delší než rok ({@see withPeriods()}), vzestupně
     */
    public function __construct(
        private readonly int $startMonth = 1,
        private readonly int $startDay = 1,
        private readonly array $extendedPeriods = [],
    ) {}

    /**
     * Kalendář doplněný o období delší než rok (prodloužené první období). Bere jen období
     * s labelem roku konce podle základního kalendáře; jiný tvar (převzatá historie s
     * labelem počátku) by mapování dnů rozbil, takže zůstane mimo a chová se jako dřív.
     *
     * @param list<array<string,mixed>> $periods řádky accounting_periods (fiscal_year, starts_on, ends_on)
     */
    public function withPeriods(array $periods): self
    {
        $base = $this->base();
        $extended = [];
        foreach ($periods as $p) {
            $starts = substr((string) ($p['starts_on'] ?? ''), 0, 10);
            $ends = substr((string) ($p['ends_on'] ?? ''), 0, 10);
            if (!self::isLongerThanYear($starts, $ends)) {
                continue;
            }
            $label = (int) ($p['fiscal_year'] ?? 0);
            if ($label !== $base->fiscalYearOfDate($ends)) {
                continue;
            }
            $extended[] = ['fiscal_year' => $label, 'starts_on' => $starts, 'ends_on' => $ends];
        }
        usort($extended, static fn (array $a, array $b): int => strcmp($a['starts_on'], $b['starts_on']));
        return new self($this->startMonth, $this->startDay, $extended);
    }

    /** Stejný režim firmy bez prodloužených období (pravidelné roky). */
    public function base(): self
    {
        return $this->extendedPeriods === [] ? $this : new self($this->startMonth, $this->startDay);
    }

    /** Období je delší než jeden rok (konec po dni před výročím začátku). */
    public static function isLongerThanYear(string $startsOn, string $endsOn): bool
    {
        if (strlen($startsOn) < 10 || strlen($endsOn) < 10) {
            return false;
        }
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $startsOn);
        if ($start === false) {
            return false;
        }
        return $endsOn > $start->modify('+1 year -1 day')->format('Y-m-d');
    }

    /**
     * Prodloužené období daného labelu, nebo null.
     *
     * @return array{fiscal_year:int, starts_on:string, ends_on:string}|null
     */
    public function extendedPeriod(int $fiscalYear): ?array
    {
        foreach ($this->extendedPeriods as $p) {
            if ($p['fiscal_year'] === $fiscalYear) {
                return $p;
            }
        }
        return null;
    }

    /** @return list<array{fiscal_year:int, starts_on:string, ends_on:string}> */
    public function extendedPeriods(): array
    {
        return $this->extendedPeriods;
    }

    public static function calendar(): self
    {
        return new self(1, 1);
    }

    /**
     * Odvodí kalendář z hranic období počátku (starts_on ve formátu Y-m-d).
     * Hospodářský rok dle §21a začíná vždy 1. dnem měsíce ≠ leden → `startDay`
     * se normalizuje na 1; leden/neplatné → kalendářní rok.
     */
    public static function fromPeriodStart(string $startsOn): self
    {
        $month = (int) substr($startsOn, 5, 2);
        if ($month < 2 || $month > 12) {
            return self::calendar();
        }
        return new self($month, 1);
    }

    /**
     * Určí režim firmy (kalendářní vs hospodářský rok) dle TVARU období, ne dle
     * jednoho kotevního data. Hledá reprezentativní ~roční hospodářské období
     * (začíná 1. dnem měsíce ≠ leden, končí jiným dnem než 31. 12., délka ~12 měsíců).
     * Zkrácené první období (končící 31. 12.) i kalendářní roky → kalendář.
     *
     * @param list<array<string,mixed>> $periods řádky accounting_periods
     */
    public static function forPeriods(array $periods): self
    {
        foreach ($periods as $p) {
            $starts = (string) ($p['starts_on'] ?? '');
            $ends = (string) ($p['ends_on'] ?? '');
            if (self::isFiscalYearShape($starts, $ends)) {
                return self::fromPeriodStart($starts);
            }
        }
        return self::calendar();
    }

    /** Období je hospodářský rok (ne kalendář, ne zkrácené období končící 31. 12.). */
    public static function isFiscalYearShape(string $startsOn, string $endsOn): bool
    {
        if (strlen($startsOn) < 10 || strlen($endsOn) < 10) {
            return false;
        }
        // Období končící 31. 12. je kalendářní režim (i zkrácený první rok).
        if (substr($endsOn, 5) === '12-31') {
            return false;
        }
        // Musí začínat 1. dnem měsíce ≠ leden.
        if (substr($startsOn, 8, 2) !== '01' || substr($startsOn, 5, 2) === '01') {
            return false;
        }
        // Délka ~12 měsíců (přechodná období mimo → řeší se zvlášť, v2.1).
        $days = (int) (new \DateTimeImmutable($endsOn))->diff(new \DateTimeImmutable($startsOn))->days;
        return $days >= 350 && $days <= 380;
    }

    public function isCalendar(): bool
    {
        return $this->startMonth === 1 && $this->startDay === 1;
    }

    public function startMonth(): int
    {
        return $this->startMonth;
    }

    /** Label (fiscal_year) období, do něhož spadá dané datum (Y-m-d). */
    public function fiscalYearOfDate(string $date): int
    {
        $date = substr($date, 0, 10);
        foreach ($this->extendedPeriods as $p) {
            if ($date >= $p['starts_on'] && $date <= $p['ends_on']) {
                return $p['fiscal_year'];
            }
        }
        $year = (int) substr($date, 0, 4);
        if ($this->isCalendar()) {
            return $year;
        }
        $boundary = sprintf('%04d-%02d-%02d', $year, $this->startMonth, $this->startDay);
        return $date < $boundary ? $year - 1 : $year;
    }

    /**
     * Label období, do něhož spadá absolutní index měsíce. Měsíc začátku prodlouženého
     * období patří celý jemu (odpisy a rozpouštění běží po celých měsících).
     */
    public function fiscalYearOfMonthIndex(int $monthIndex): int
    {
        foreach ($this->extendedPeriods as $p) {
            if ($monthIndex >= self::monthIndexOf($p['starts_on']) && $monthIndex <= self::monthIndexOf($p['ends_on'])) {
                return $p['fiscal_year'];
            }
        }
        $year = intdiv($monthIndex, 12);
        $month = ($monthIndex % 12) + 1;
        return $month < $this->startMonth ? $year - 1 : $year;
    }

    /** První absolutní index měsíce období daného labelu. */
    public function firstMonthIndex(int $fiscalYear): int
    {
        $extended = $this->extendedPeriod($fiscalYear);
        if ($extended !== null) {
            return self::monthIndexOf($extended['starts_on']);
        }
        $index = $fiscalYear * 12 + ($this->startMonth - 1);
        foreach ($this->extendedPeriods as $p) {
            if ($index >= self::monthIndexOf($p['starts_on']) && $index <= self::monthIndexOf($p['ends_on'])) {
                return self::monthIndexOf($p['ends_on']) + 1;
            }
        }
        return $index;
    }

    /** Poslední absolutní index měsíce období daného labelu. */
    public function lastMonthIndex(int $fiscalYear): int
    {
        $extended = $this->extendedPeriod($fiscalYear);
        if ($extended !== null) {
            return self::monthIndexOf($extended['ends_on']);
        }
        $index = ($fiscalYear + 1) * 12 + ($this->startMonth - 1) - 1;
        foreach ($this->extendedPeriods as $p) {
            if ($index >= self::monthIndexOf($p['starts_on']) && $index <= self::monthIndexOf($p['ends_on'])) {
                return self::monthIndexOf($p['starts_on']) - 1;
            }
        }
        return $index;
    }

    /** Počátek období (Y-m-d) daného labelu. */
    public function periodStart(int $fiscalYear): string
    {
        $extended = $this->extendedPeriod($fiscalYear);
        if ($extended !== null) {
            return $extended['starts_on'];
        }
        $start = sprintf('%04d-%02d-%02d', $fiscalYear, $this->startMonth, $this->startDay);
        foreach ($this->extendedPeriods as $p) {
            if ($start >= $p['starts_on'] && $start <= $p['ends_on']) {
                return (new \DateTimeImmutable($p['ends_on']))->modify('+1 day')->format('Y-m-d');
            }
        }
        return $start;
    }

    /** Konec období (Y-m-d) daného labelu = počátek následujícího − 1 den. */
    public function periodEnd(int $fiscalYear): string
    {
        $extended = $this->extendedPeriod($fiscalYear);
        if ($extended !== null) {
            return $extended['ends_on'];
        }
        $end = (new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $fiscalYear + 1, $this->startMonth, $this->startDay)))
            ->modify('-1 day')->format('Y-m-d');
        foreach ($this->extendedPeriods as $p) {
            if ($end >= $p['starts_on'] && $end <= $p['ends_on']) {
                return (new \DateTimeImmutable($p['starts_on']))->modify('-1 day')->format('Y-m-d');
            }
        }
        return $end;
    }

    private static function monthIndexOf(string $date): int
    {
        return ((int) substr($date, 0, 4)) * 12 + ((int) substr($date, 5, 2)) - 1;
    }
}
