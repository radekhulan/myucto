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
 *
 * Návrat z hospodářského roku na kalendářní ({@see fromPeriods()}): dny do konce přechodného
 * období (1. 7. - 31. 12. 2025, label 2025) mapuje dosavadní kalendář hospodářského roku,
 * pozdější dny kalendářní rok. Režim firmy je ten nový.
 */
final class FiscalCalendar
{
    /**
     * @param int $startMonth 1..12 — měsíc počátku období
     * @param int $startDay   1..31 — den počátku (u hospodářského roku vždy 1)
     * @param list<array{fiscal_year:int, starts_on:string, ends_on:string}> $extendedPeriods
     *        období delší než rok ({@see withPeriods()}), vzestupně
     * @param self|null $previous kalendář platný do dne $previousUntil včetně ({@see fromPeriods()})
     */
    public function __construct(
        private readonly int $startMonth = 1,
        private readonly int $startDay = 1,
        private readonly array $extendedPeriods = [],
        private readonly ?self $previous = null,
        private readonly string $previousUntil = '',
    ) {}

    /**
     * Kalendář firmy podle založených období a nastavení firmy. Nejnovější hospodářský rok
     * určuje režim, dokud po něm nenásleduje přechodné období do 31. 12. (§ 3 odst. 2 ZoÚ):
     * tím se firma vrátila na kalendářní rok bez ohledu na nastavení, které platilo předtím.
     *
     * @param list<array<string,mixed>> $periods řádky accounting_periods (fiscal_year, starts_on, ends_on)
     * @param callable():int $companyStartMonth nastavení firmy, čte se jen když období režim neurčí
     */
    public static function fromPeriods(array $periods, callable $companyStartMonth): self
    {
        usort($periods, static fn (array $a, array $b): int => strcmp((string) $a['starts_on'], (string) $b['starts_on']));
        $transitional = self::returnToCalendarYear($periods);
        if ($transitional !== null) {
            $until = $transitional['ends_on'];
            $older = array_values(array_filter($periods, static fn (array $p): bool => (string) $p['starts_on'] < $until));
            $previous = self::fromPeriodStart($transitional['starts_on'])->withPeriods($older);
            $newer = array_values(array_filter($periods, static fn (array $p): bool => (string) $p['starts_on'] > $until));
            $current = self::calendar()->withPeriods($newer);
            return new self(1, 1, $current->extendedPeriods,
                new self($previous->startMonth, 1, [...$previous->extendedPeriods, $transitional]), $until);
        }
        $calendar = self::forPeriods(array_reverse($periods));
        if ($calendar->isCalendar()) {
            $calendar = new self($companyStartMonth());
        }
        return $calendar->withPeriods($periods);
    }

    /**
     * Přechodné období, kterým se firma vrátila z hospodářského roku na kalendářní: navazuje
     * na poslední hospodářský rok, je kratší než rok a končí 31. 12.
     *
     * @param list<array<string,mixed>> $periods vzestupně podle začátku
     * @return array{fiscal_year:int, starts_on:string, ends_on:string}|null
     */
    public static function returnToCalendarYear(array $periods): ?array
    {
        for ($i = count($periods) - 2; $i >= 0; $i--) {
            $starts = substr((string) $periods[$i + 1]['starts_on'], 0, 10);
            $ends = substr((string) $periods[$i + 1]['ends_on'], 0, 10);
            if (self::isFiscalYearShape($starts, $ends)) {
                return null;
            }
            $fiscalEnd = substr((string) $periods[$i]['ends_on'], 0, 10);
            if (!self::isFiscalYearShape(substr((string) $periods[$i]['starts_on'], 0, 10), $fiscalEnd)) {
                continue;
            }
            $label = (int) $periods[$i + 1]['fiscal_year'];
            $follows = (new \DateTimeImmutable($fiscalEnd))->modify('+1 day')->format('Y-m-d') === $starts;
            return $follows && $ends === sprintf('%04d-12-31', $label) && substr($starts, 0, 4) === (string) $label
                ? ['fiscal_year' => $label, 'starts_on' => $starts, 'ends_on' => $ends]
                : null;
        }
        return null;
    }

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
        return new self($this->startMonth, $this->startDay, $extended, $this->previous, $this->previousUntil);
    }

    /** Stejný režim firmy bez prodloužených období (pravidelné roky). */
    public function base(): self
    {
        if ($this->previous !== null) {
            $regular = array_values(array_filter($this->previous->extendedPeriods,
                static fn (array $p): bool => !self::isLongerThanYear($p['starts_on'], $p['ends_on'])));
            return new self($this->startMonth, $this->startDay, [],
                new self($this->previous->startMonth, $this->previous->startDay, $regular), $this->previousUntil);
        }
        return $this->extendedPeriods === [] ? $this : new self($this->startMonth, $this->startDay);
    }

    /** Kalendář, který platil před návratem na kalendářní rok, jako by pokračoval dál; bez návratu null. */
    public function beforeReturn(): ?self
    {
        return $this->previous === null ? null : new self($this->previous->startMonth, $this->previous->startDay,
            array_values(array_filter($this->previous->extendedPeriods,
                static fn (array $p): bool => self::isLongerThanYear($p['starts_on'], $p['ends_on']))));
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
        if ($this->belongsToPrevious($fiscalYear)) {
            return $this->previous->extendedPeriod($fiscalYear);
        }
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

    /** Období před změnou účetního období: není zdaňovacím obdobím (§ 21a ZDP), podává se za ně jen přiznání. */
    public function isTransitional(int $fiscalYear): bool
    {
        return $this->previous !== null && $fiscalYear === (int) substr($this->previousUntil, 0, 4);
    }

    public function isCalendar(): bool
    {
        return $this->startMonth === 1 && $this->startDay === 1;
    }

    /**
     * Firma vede kalendářní rok ve všech obdobích. Po návratu z hospodářského roku je {@see isCalendar()} už
     * pravda, starší období ale mají jiný tvar: převod nebo přehled minulých let se musí ptát tudy.
     */
    public function isAlwaysCalendar(): bool
    {
        return $this->isCalendar() && $this->previous === null;
    }

    /** Období daného labelu leží v kalendářní části historie firmy (ne před návratem z hospodářského roku). */
    public function usesCalendarYear(int $fiscalYear): bool
    {
        return $this->isCalendar() && !$this->belongsToPrevious($fiscalYear);
    }

    /** Poslední den přechodného období, kterým skončil hospodářský rok; prázdný řetězec = firma se nevracela. */
    public function returnedOn(): string
    {
        return $this->previous === null ? '' : $this->previousUntil;
    }

    public function startMonth(): int
    {
        return $this->startMonth;
    }

    /** Měsíc, kterým začínaly účetní roky v době období daného labelu. */
    public function startMonthOf(int $fiscalYear): int
    {
        return $this->belongsToPrevious($fiscalYear) ? $this->previous->startMonth : $this->startMonth;
    }

    /** Label (fiscal_year) období, do něhož spadá dané datum (Y-m-d). */
    public function fiscalYearOfDate(string $date): int
    {
        $date = substr($date, 0, 10);
        if ($this->previous !== null && $date <= $this->previousUntil) {
            return $this->previous->fiscalYearOfDate($date);
        }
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
        if ($this->previous !== null && $monthIndex <= self::monthIndexOf($this->previousUntil)) {
            return $this->previous->fiscalYearOfMonthIndex($monthIndex);
        }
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
        if ($this->belongsToPrevious($fiscalYear)) {
            return $this->previous->firstMonthIndex($fiscalYear);
        }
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
        if ($this->belongsToPrevious($fiscalYear)) {
            return $this->previous->lastMonthIndex($fiscalYear);
        }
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
        if ($this->belongsToPrevious($fiscalYear)) {
            return $this->previous->periodStart($fiscalYear);
        }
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
        if ($this->belongsToPrevious($fiscalYear)) {
            return $this->previous->periodEnd($fiscalYear);
        }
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

    /** @phpstan-assert-if-true !null $this->previous */
    private function belongsToPrevious(int $fiscalYear): bool
    {
        return $this->previous !== null && $fiscalYear <= (int) substr($this->previousUntil, 0, 4);
    }

    private static function monthIndexOf(string $date): int
    {
        return ((int) substr($date, 0, 4)) * 12 + ((int) substr($date, 5, 2)) - 1;
    }
}
