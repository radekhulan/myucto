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
 * pozdější dny kalendářní rok. Režim firmy je ten nový. Stejně se skládá i přechod z kalendářního
 * roku na hospodářský ({@see changeToFiscalYear()}).
 *
 * Druhé období začínající v témže roce nese označení s pořadím ({@see FiscalPeriodKey}, 2026/2).
 * Pravidlo „rok počátku" pro něj neplatí, kalendář ho proto drží mezi výslovnými obdobími stejně
 * jako období delší než rok. Sousední označení dává {@see next()}, ne přičtení jedničky.
 */
final class FiscalCalendar
{
    /**
     * @param int $startMonth 1..12 — měsíc počátku období
     * @param int $startDay   1..31 — den počátku (u hospodářského roku vždy 1)
     * @param list<array{fiscal_year:int, starts_on:string, ends_on:string}> $extendedPeriods
     *        období s hranicemi, které z označení nevyplývají ({@see withPeriods()}), vzestupně
     * @param self|null $previous kalendář platný do dne $previousUntil včetně ({@see fromPeriods()})
     */
    public function __construct(
        private readonly int $startMonth = 1,
        private readonly int $startDay = 1,
        private readonly array $extendedPeriods = [],
        private readonly ?self $previous = null,
        private readonly string $previousUntil = '',
        private readonly int $previousKey = 0,
    ) {}

    /**
     * Kalendář firmy podle založených období a nastavení firmy. Nejnovější hospodářský rok
     * určuje režim, dokud po něm nenásleduje přechodné období do 31. 12. (§ 3 odst. 2 ZoÚ):
     * tím se firma vrátila na kalendářní rok bez ohledu na nastavení, které platilo předtím.
     *
     * Z tvaru období změnu nejde poznat, když je období před změnou první vedené. Nese proto příznak `before_year_change`.
     *
     * @param list<array<string,mixed>> $periods řádky accounting_periods (fiscal_year, starts_on, ends_on, before_year_change)
     * @param callable():int $companyStartMonth nastavení firmy, čte se jen když období režim neurčí
     */
    public static function fromPeriods(array $periods, callable $companyStartMonth): self
    {
        usort($periods, static fn (array $a, array $b): int => strcmp((string) $a['starts_on'], (string) $b['starts_on']));
        $transitional = self::returnToCalendarYear($periods) ?? self::changeToFiscalYear($periods);
        if ($transitional !== null) {
            $until = $transitional['ends_on'];
            $older = array_values(array_filter($periods, static fn (array $p): bool => (string) $p['starts_on'] < $transitional['starts_on']));
            $newer = array_values(array_filter($periods, static fn (array $p): bool => (string) $p['starts_on'] > $until));
            $previous = self::fromPeriods($older, static fn (): int => (int) substr($transitional['starts_on'], 5, 2));
            $first = $newer === [] ? '' : (string) $newer[0]['starts_on'];
            $current = (str_ends_with($until, '-12-31') ? self::calendar() : self::fromPeriodStart($first))->withPeriods($newer);
            return new self($current->startMonth, 1, $current->extendedPeriods,
                new self($previous->startMonth, 1, [...$previous->extendedPeriods, $transitional], $previous->previous, $previous->previousUntil, $previous->previousKey),
                $until, $transitional['fiscal_year']);
        }
        $calendar = self::forPeriods(array_reverse(self::joinedParts($periods)));
        if ($calendar->isCalendar()) {
            $startMonth = $companyStartMonth();
            $transitional = self::firstPeriodToCalendarYear($periods, $startMonth);
            if ($transitional !== null) {
                return new self(1, 1, self::calendar()->withPeriods(array_slice($periods, 1))->extendedPeriods,
                    new self((int) substr($transitional['starts_on'], 5, 2), 1, [$transitional]), $transitional['ends_on'], $transitional['fiscal_year']);
            }
            $calendar = new self($startMonth);
        }
        return $calendar->withPeriods($periods);
    }

    /**
     * Přechodné období, kterým se firma vrátila z hospodářského roku na kalendářní: navazuje
     * na poslední hospodářský rok a končí 31. 12. Může být kratší i delší než rok (§ 3 odst. 2 ZoÚ).
     *
     * @param list<array<string,mixed>> $periods vzestupně podle začátku
     * @return array{fiscal_year:int, starts_on:string, ends_on:string}|null
     */
    public static function returnToCalendarYear(array $periods): ?array
    {
        $periods = self::joinedParts($periods);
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
            $follows = self::dayAfter($fiscalEnd) === $starts;
            $lastEnd = (FiscalPeriodKey::year($label) + (self::isLongerThanYear($starts, $ends) ? 1 : 0)) . '-12-31';
            return $follows && $ends === $lastEnd && substr($starts, 0, 4) === (string) FiscalPeriodKey::year($label)
                ? ['fiscal_year' => $label, 'starts_on' => $starts, 'ends_on' => $ends]
                : null;
        }
        return null;
    }

    /**
     * Návrat na kalendářní rok hned v prvním vedeném období. Starší hospodářské roky vedla firma jinde, změnu prozradí
     * příznak období, jinak nastavený začátek účetního roku: období jím začíná, končí 31. 12. a navazuje na ně kalendářní rok.
     *
     * @param list<array<string,mixed>> $periods vzestupně podle začátku
     * @return array{fiscal_year:int, starts_on:string, ends_on:string}|null
     */
    private static function firstPeriodToCalendarYear(array $periods, int $startMonth): ?array
    {
        $marked = !empty($periods[0]['before_year_change']);
        if (!$marked && ($startMonth === 1 || count($periods) < 2)) {
            return null;
        }
        $starts = substr((string) $periods[0]['starts_on'], 0, 10);
        $ends = substr((string) $periods[0]['ends_on'], 0, 10);
        $label = (int) $periods[0]['fiscal_year'];
        return ($marked ? substr($starts, 8) === '01' && substr($starts, 5, 2) !== '01' : substr($starts, 5) === sprintf('%02d-01', $startMonth))
            && substr($ends, 5) === '12-31' && (string) $label === substr($starts, 0, 4)
            && (!isset($periods[1]) || self::dayAfter($ends) === substr((string) $periods[1]['starts_on'], 0, 10))
            ? ['fiscal_year' => $label, 'starts_on' => $starts, 'ends_on' => $ends]
            : null;
    }

    /**
     * Přechodné období, kterým firma přešla na hospodářský rok, z kalendářního nebo z hospodářského s jiným
     * začátkem (§ 38ma odst. 1 písm. c) ZDP): začíná dnem, kterým začínaly dosavadní účetní roky, a končí den před
     * prvním novým hospodářským rokem. Zkrácené první období nové firmy změnou není, nic mu nepředchází.
     *
     * @param list<array<string,mixed>> $periods vzestupně podle začátku
     * @return array{fiscal_year:int, starts_on:string, ends_on:string}|null
     */
    public static function changeToFiscalYear(array $periods): ?array
    {
        $periods = self::joinedParts($periods);
        for ($i = count($periods) - 1; $i >= 1; $i--) {
            $starts = substr((string) $periods[$i]['starts_on'], 0, 10);
            $before = substr((string) $periods[$i - 1]['starts_on'], 0, 10);
            $ends = substr((string) $periods[$i - 1]['ends_on'], 0, 10);
            if ($i === 1) {
                // Starší roky vedla firma jinde. Změnu prozradí příznak období, jinak označení: druhé období téhož roku, nebo
                // období delší než rok s označením podle začátku (prodloužené první období ho má podle konce).
                $label = (int) $periods[0]['fiscal_year'];
                $changed = !empty($periods[0]['before_year_change'])
                    || (FiscalPeriodKey::isPart((int) $periods[1]['fiscal_year']) && FiscalPeriodKey::year((int) $periods[1]['fiscal_year']) === $label)
                    || (self::isLongerThanYear($before, $ends) && (string) $label === substr($before, 0, 4));
                return $changed && self::isFiscalYearShape($starts, substr((string) $periods[1]['ends_on'], 0, 10)) && self::dayAfter($ends) === $starts
                    ? ['fiscal_year' => $label, 'starts_on' => $before, 'ends_on' => $ends]
                    : null;
            }
            $regularEnd = substr((string) $periods[$i - 2]['ends_on'], 0, 10);
            if (!self::isFiscalYearShape($starts, substr((string) $periods[$i]['ends_on'], 0, 10))
                || substr($before, 5) === substr($starts, 5)
                || self::dayAfter($ends) !== $starts || self::dayAfter($regularEnd) !== $before) {
                continue;
            }
            $older = self::fromPeriods(array_slice($periods, 0, $i - 1), static fn (): int => (int) substr($before, 5, 2));
            if (substr($before, 5) === sprintf('%02d-01', $older->startMonth())) {
                return ['fiscal_year' => (int) $periods[$i - 1]['fiscal_year'], 'starts_on' => $before, 'ends_on' => $ends];
            }
        }
        return null;
    }

    /**
     * Účetní roky s částmi před a po vstupu do likvidace spojenými zpátky. Části dají dohromady nejvýš dvanáct měsíců;
     * přechodné období s navazujícím hospodářským rokem téhož označení víc, to se nespojuje.
     *
     * @param list<array<string,mixed>> $periods vzestupně podle začátku
     * @return list<array<string,mixed>>
     */
    private static function joinedParts(array $periods): array
    {
        $out = [];
        foreach (array_reverse($periods) as $p) {
            $next = $out[0] ?? null;
            if ($next !== null && FiscalPeriodKey::isPart((int) $next['fiscal_year'])
                && FiscalPeriodKey::year((int) $next['fiscal_year']) === FiscalPeriodKey::year((int) $p['fiscal_year'])
                && !self::isLongerThanYear(substr((string) $p['starts_on'], 0, 10), substr((string) $next['ends_on'], 0, 10))) {
                $out[0] = array_replace($p, ['ends_on' => $next['ends_on']]);
                continue;
            }
            array_unshift($out, $p);
        }
        return $out;
    }

    private static function dayAfter(string $date): string
    {
        return (new \DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
    }

    /**
     * Kalendář doplněný o období, jejichž hranice z označení nevyplývají: druhé období téhož roku
     * a období delší než rok (prodloužené první). U delšího bere jen označení roku konce podle
     * základního kalendáře; jiný tvar (převzatá historie s označením počátku) by mapování dnů
     * rozbil, takže zůstane mimo a chová se jako dřív.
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
            $label = (int) ($p['fiscal_year'] ?? 0);
            if (FiscalPeriodKey::isPart($label) && $starts !== '' && $ends !== '') {
                $extended[] = ['fiscal_year' => $label, 'starts_on' => $starts, 'ends_on' => $ends];
                continue;
            }
            if (!self::isLongerThanYear($starts, $ends)) {
                continue;
            }
            if ($label !== $base->fiscalYearOfDate($ends)) {
                continue;
            }
            $extended[] = ['fiscal_year' => $label, 'starts_on' => $starts, 'ends_on' => $ends];
        }
        usort($extended, static fn (array $a, array $b): int => strcmp($a['starts_on'], $b['starts_on']));
        return new self($this->startMonth, $this->startDay, $extended, $this->previous, $this->previousUntil, $this->previousKey);
    }

    /** Stejný režim firmy bez prodloužených období (pravidelné roky). */
    public function base(): self
    {
        if ($this->previous !== null) {
            $previous = $this->previous;
            return new self($this->startMonth, $this->startDay, $this->regularPeriods(),
                new self($previous->startMonth, $previous->startDay, $previous->regularPeriods($this->previousKey),
                    $previous->previous?->base(), $previous->previousUntil, $previous->previousKey),
                $this->previousUntil, $this->previousKey);
        }
        return $this->extendedPeriods === [] ? $this : new self($this->startMonth, $this->startDay, $this->regularPeriods());
    }

    /** Kalendář, který platil před návratem na kalendářní rok, jako by pokračoval dál; bez návratu null. */
    public function beforeReturn(): ?self
    {
        return $this->previous === null ? null : new self($this->previous->startMonth, $this->previous->startDay,
            array_values(array_filter($this->previous->extendedPeriods,
                fn (array $p): bool => $p['fiscal_year'] !== $this->previousKey)),
            $this->previous->previous, $this->previous->previousUntil, $this->previous->previousKey);
    }

    /** @return list<array{fiscal_year:int, starts_on:string, ends_on:string}> výslovná období bez prodloužených */
    private function regularPeriods(int $keep = 0): array
    {
        return array_values(array_filter($this->extendedPeriods, static fn (array $p): bool => $p['fiscal_year'] === $keep
            || FiscalPeriodKey::isPart($p['fiscal_year']) || !self::isLongerThanYear($p['starts_on'], $p['ends_on'])));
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
        // Delší než dvanáct měsíců je zdaňovacím obdobím samo (§ 21a písm. d) ZDP).
        return $this->isPeriodChange($fiscalYear) && !self::isLongerThanYear($this->periodStart($fiscalYear), $this->periodEnd($fiscalYear));
    }

    /** Období předcházející změně zdaňovacího období, kratší i delší než rok (§ 38ma odst. 1 písm. c) ZDP). */
    public function isPeriodChange(int $fiscalYear): bool
    {
        return $this->previous !== null && ($fiscalYear === $this->previousKey || $this->previous->isPeriodChange($fiscalYear));
    }

    /**
     * První část účetního roku rozděleného vstupem do likvidace. Zdaňovací období se nedělí, za část před vstupem se jen
     * podává samostatné přiznání (§ 240c daňového řádu).
     */
    public function isBeforeSplit(int $fiscalYear): bool
    {
        if ($this->belongsToPrevious($fiscalYear)) {
            return $fiscalYear !== $this->previousKey && $this->previous->isBeforeSplit($fiscalYear);
        }
        foreach ($this->extendedPeriods as $p) {
            if (FiscalPeriodKey::compare($p['fiscal_year'], $fiscalYear) > 0) {
                return FiscalPeriodKey::isPart($p['fiscal_year']) && FiscalPeriodKey::year($p['fiscal_year']) === FiscalPeriodKey::year($fiscalYear)
                    && $p['starts_on'] !== $this->regimeStart();
            }
        }
        return false;
    }

    /** Další část účetního roku po vstupu do likvidace. */
    public function isAfterSplit(int $fiscalYear): bool
    {
        return FiscalPeriodKey::isPart($fiscalYear) && $this->isBeforeSplit($this->before($fiscalYear));
    }

    /** Období, za které se jen podává přiznání: do lhůt vázaných na zdaňovací období se nepočítá (pokyn GFŘ D-59 k § 34 odst. 1 ZDP). */
    public function isReturnOnly(int $fiscalYear): bool
    {
        return $this->isTransitional($fiscalYear) || $this->isBeforeSplit($fiscalYear);
    }

    /**
     * Počet zdaňovacích období od jednoho označení k druhému, dozadu záporně. Období, za které se jen podává přiznání,
     * vzdálenost nezvětšuje; samo má vzdálenost nejbližšího zdaňovacího období, které by na jeho místě bylo.
     */
    public function taxPeriodsBetween(int $from, int $to): int
    {
        $direction = FiscalPeriodKey::compare($to, $from);
        if ($direction === 0) {
            return 0;
        }
        [$low, $high] = $direction > 0 ? [$from, $to] : [$to, $from];
        $between = 0;
        for ($key = $this->next($low), $guard = 0; FiscalPeriodKey::compare($key, $high) < 0 && $guard < 400; $guard++) {
            $between += $this->countsFrom($low, $key) ? 1 : 0;
            $key = $this->next($key);
        }
        return $direction * ($between + 1);
    }

    /** Je období dalším zdaňovacím obdobím pro lhůtu běžící od `$from`? Část téhož roku po vstupu do likvidace není. */
    public function countsFrom(int $from, int $key): bool
    {
        return !$this->isReturnOnly($key)
            && !($this->isAfterSplit($key) && FiscalPeriodKey::year($key) === FiscalPeriodKey::year($from));
    }

    private function regimeStart(): string
    {
        return $this->previous === null ? '' : self::dayAfter($this->previousUntil);
    }

    /** Označení období, které na dané navazuje. Mezi roky je to rok + 1, u druhého období téhož roku ne. */
    public function next(int $fiscalYear): int
    {
        if ($this->previous === null && $this->extendedPeriods === []) {
            return $fiscalYear + 1;
        }
        return $this->fiscalYearOfDate(self::dayAfter($this->periodEnd($fiscalYear)));
    }

    /** Označení předcházejícího období. */
    public function before(int $fiscalYear): int
    {
        if ($this->previous === null && $this->extendedPeriods === []) {
            return $fiscalYear - 1;
        }
        return $this->fiscalYearOfDate((new \DateTimeImmutable($this->periodStart($fiscalYear)))->modify('-1 day')->format('Y-m-d'));
    }

    /** Označení období o `$count` období později (záporně dříve). */
    public function shift(int $fiscalYear, int $count): int
    {
        for ($i = 0; $i < abs($count); $i++) {
            $fiscalYear = $count > 0 ? $this->next($fiscalYear) : $this->before($fiscalYear);
        }
        return $fiscalYear;
    }

    /**
     * Označení nového období roku, které ještě žádné období firmy nemá.
     *
     * @param list<int> $usedKeys
     */
    public static function freeKey(int $year, array $usedKeys): int
    {
        for ($part = 1; $part <= FiscalPeriodKey::MAX_PART; $part++) {
            $key = FiscalPeriodKey::of($year, $part);
            if (!in_array($key, $usedKeys, true)) {
                return $key;
            }
        }
        throw new \DomainException('V jednom roce může začínat nejvýše ' . FiscalPeriodKey::MAX_PART . ' účetních období.');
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

    /** Poslední den přechodného období, kterým firma změnila účetní rok; prázdný řetězec = nezměnila. */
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
                $index = self::monthIndexOf($p['ends_on']) + 1;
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
        foreach (array_reverse($this->extendedPeriods) as $p) {
            if ($index >= self::monthIndexOf($p['starts_on']) && $index <= self::monthIndexOf($p['ends_on'])) {
                $index = self::monthIndexOf($p['starts_on']) - 1;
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
                $start = self::dayAfter($p['ends_on']);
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
        foreach (array_reverse($this->extendedPeriods) as $p) {
            if ($end >= $p['starts_on'] && $end <= $p['ends_on']) {
                $end = (new \DateTimeImmutable($p['starts_on']))->modify('-1 day')->format('Y-m-d');
            }
        }
        return $end;
    }

    /** @phpstan-assert-if-true !null $this->previous */
    private function belongsToPrevious(int $fiscalYear): bool
    {
        return $this->previous !== null && FiscalPeriodKey::compare($fiscalYear, $this->previousKey) <= 0;
    }

    private static function monthIndexOf(string $date): int
    {
        return ((int) substr($date, 0, 4)) * 12 + ((int) substr($date, 5, 2)) - 1;
    }
}
