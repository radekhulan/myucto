<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Import\Jmhz;

use MyInvoice\Service\Payroll\PayrollEmploymentJmhzActivityFamily;

/**
 * Průběh pracovních vztahů napříč měsíci jedné dávky hlášení.
 *
 * Jednotlivý formulář říká jen to, co platilo v jeho měsíci. Řada měsíců ale
 * dokládá i to, co hlášení výslovně nenese: kdy vztah začal a skončil, jaký je
 * úvazek a jestli jde o měsíční mzdu. Tahle třída to odvozuje JEDNOU nad celou
 * dávkou, aby náhled, založení osoby i zápis podmínek četly totéž.
 *
 * Vztah se pozná podle ID PPV; formulář větve B (osoba ještě bez OIČ) podle
 * jména a data narození ({@see JmhzReportForm::relationKey()}).
 *
 * ── Úplný měsíc ─────────────────────────────────────────────────────────────
 * Zaměstnavatel hlásí KAŽDÝ trvající vztah každý měsíc, i s nulovým příjmem.
 * Chybí-li vztah v měsíci, za který dávka nese řádné hlášení se všemi balíky,
 * v předchozím měsíci skončil. Opravné podání takový důkaz není — může nést
 * jen opravované součásti.
 *
 * ── Co se jen odhaduje ──────────────────────────────────────────────────────
 * Nástup, který vyjde na první den nejstaršího hlášeného měsíce, je dolní odhad:
 * vztah mohl začít dřív, jen hlášení za dřívější měsíce v dávce nejsou.
 */
final class JmhzEmploymentHistory
{
    public const START_DATE = 'start_date';
    public const START_CSSZ_EXPORT = 'cssz_export';
    public const START_INSURANCE_FROM = 'insurance_from';
    public const START_FIRST_REPORT = 'first_report';

    public const END_INSURANCE_TO = 'insurance_to';
    public const END_MISSING_NEXT = 'missing_next';

    /** Rozhodný příjem zaměstnání malého rozsahu (a DPČ) — pod ním není účast na pojištění. */
    public const SMALL_SCALE_LIMIT_CZK = 4_500;

    /** 10261 „missingová hodnota" — dohoda bez stanovené týdenní pracovní doby. */
    public const WEEKLY_MISSING = '99';

    /** @var array<string,array<string,JmhzBatchItem>> klíč vztahu => období => formulář */
    private array $months = [];
    /** @var array<string,true> */
    private array $completePeriods = [];
    /** @var array<string,string> */
    private array $declaredStarts = [];

    public static function fromBatch(JmhzBatch $batch): self
    {
        $history = new self();
        foreach ($batch->effective() as $item) {
            $key = $item->form->relationKey();
            if ($key === null) {
                continue;
            }
            $history->months[$key][$item->period()] = $item;
            $declared = $batch->declaredStart($key);
            if ($declared !== null) {
                $history->declaredStarts[$key] = $declared;
            }
        }
        foreach ($batch->items() as $item) {
            if ($item->file->submissionType === 'R' && $batch->packageComplete($item)) {
                $history->completePeriods[$item->period()] = true;
            }
        }
        foreach ($history->months as &$periods) {
            ksort($periods, SORT_STRING);
        }
        unset($periods);

        return $history;
    }

    /** @return list<string> */
    public function keys(): array
    {
        $keys = array_keys($this->months);
        sort($keys, SORT_STRING);

        return $keys;
    }

    /** @return array<string,JmhzBatchItem> období => formulář, vzestupně */
    public function months(string $key): array
    {
        return $this->months[$key] ?? [];
    }

    public function first(string $key): ?JmhzBatchItem
    {
        $months = $this->months($key);

        return $months === [] ? null : reset($months);
    }

    public function latest(string $key): ?JmhzBatchItem
    {
        $months = $this->months($key);

        return $months === [] ? null : end($months);
    }

    public function isComplete(string $period): bool
    {
        return isset($this->completePeriods[$period]);
    }

    /**
     * Nástup vztahu: datum nástupu z identifikace (10223), jinak začátek
     * pojistného vztahu z exportu zaměstnanců ČSSZ téže dávky, jinak začátek
     * pojištění v prvním hlášeném měsíci. Začátek pojištění prvního dne měsíce
     * je přesný jen tehdy, když dávka nese úplné hlášení předchozího měsíce
     * a vztah v něm není — jinak je nástup jen odhad (`needs_check`).
     *
     * @return array{on:string,source:string,period:string,needs_check:bool}|null
     */
    public function start(string $key): ?array
    {
        $first = $this->first($key);
        if ($first === null) {
            return null;
        }
        $exported = $this->declaredStarts[$key] ?? null;
        $declared = null;
        foreach ($this->months($key) as $item) {
            if ($item->form->startDate !== null) {
                $declared = $declared === null ? $item->form->startDate : min($declared, $item->form->startDate);
            }
        }
        if ($declared !== null) {
            return ['on' => $declared, 'source' => self::START_DATE, 'period' => $first->period(), 'needs_check' => false];
        }
        if ($exported !== null) {
            return ['on' => $exported, 'source' => self::START_CSSZ_EXPORT, 'period' => $first->period(), 'needs_check' => false];
        }
        $monthStart = $first->file->periodStart();
        $from = $first->form->insuranceFrom;
        if ($from !== null && $from > $monthStart && $from <= $first->file->periodEnd()) {
            return ['on' => $from, 'source' => self::START_INSURANCE_FROM, 'period' => $first->period(), 'needs_check' => false];
        }

        return [
            'on' => $monthStart,
            'source' => $from === null ? self::START_FIRST_REPORT : self::START_INSURANCE_FROM,
            'period' => $first->period(),
            'needs_check' => !$this->isComplete(self::previousPeriod($first->period())),
        ];
    }

    /**
     * Skončení vztahu podle posledního hlášeného měsíce.
     *
     *  - Pojištění končí před koncem měsíce a vztah v dalším měsíci dávky není
     *    ⇒ skončil ke dni konce pojištění.
     *  - Pojištění trvá do konce měsíce a úplné hlášení dalšího měsíce vztah
     *    nenese ⇒ skončil posledním dnem měsíce.
     *
     * @return array{on:string,source:string,period:string}|null
     */
    public function end(string $key): ?array
    {
        $last = $this->latest($key);
        if ($last === null) {
            return null;
        }
        $monthEnd = $last->file->periodEnd();
        $next = self::nextPeriod($last->period());
        $to = $last->form->insuranceTo;
        if ($to !== null && $to >= $last->file->periodStart() && $to < $monthEnd) {
            return ['on' => $to, 'source' => self::END_INSURANCE_TO, 'period' => $last->period()];
        }
        if ($this->isComplete($next)) {
            return ['on' => $monthEnd, 'source' => self::END_MISSING_NEXT, 'period' => $last->period()];
        }

        return null;
    }

    /**
     * Měsíční mzda: tarif (10329) v měsících bez dovolené, nemoci a OČR
     * je stejný, i když se fond pracovní doby liší. Svátek tarif
     * měsíční mzdy nekrátí, a proto se nepočítá. Při
     * hodinové mzdě by se tarif měnil s počtem hodin. Bere se poslední souvislá
     * skupina stejného tarifu — mzda se mohla během roku zvýšit.
     *
     * @return array{amount:int,period:string}|null částka v Kč a měsíc, od kterého platí
     */
    public function monthlySalary(string $key): ?array
    {
        $full = [];
        foreach ($this->months($key) as $period => $item) {
            $form = $item->form;
            if ($item->file->lenient || $form->tariff === null || $form->tariff <= 0
                || $form->unworkedMillihours === null || ($form->workedMillihours ?? 0) <= 0
                || ($form->leaveMillihours ?? 0) > 0 || $form->absenceMillihours !== 0
                || $form->fund === null
            ) {
                continue;
            }
            $full[$period] = ['tariff' => $form->tariff, 'fund' => $form->fund['agreed']];
        }
        if ($full === []) {
            return null;
        }
        $latest = end($full)['tariff'];
        $group = [];
        foreach (array_reverse($full, true) as $period => $row) {
            if ($row['tariff'] !== $latest) {
                break;
            }
            $group[$period] = $row['fund'];
        }
        if (count(array_unique($group)) < 2) {
            return null;
        }

        return ['amount' => $latest, 'period' => (string) array_key_last($group)];
    }

    /**
     * Upozornění na dlouhodobou nepřítomnost: posledních N hlášených měsíců bez
     * odpracované hodiny a bez mzdy, i když vztah trvá.
     *
     * @return array{months:int,from:string}|null
     */
    public function trailingIdleMonths(string $key): ?array
    {
        $count = 0;
        $from = null;
        foreach (array_reverse($this->months($key), true) as $period => $item) {
            $form = $item->form;
            if (($form->workedMillihours ?? 0) > 0 || ($form->wage ?? 0) > 0
                || ($form->taxableIncome ?? 0) > 0 || ($form->paragraph6Income ?? 0) > 0
            ) {
                break;
            }
            $count++;
            $from = $period;
        }

        return $count === 0 || $from === null ? null : ['months' => $count, 'from' => $from];
    }

    /**
     * Druh činnosti: kód z identifikace formuláře (10239), jinak z kódu ELDP
     * (10240), např. „1++" ⇒ „1", „ZA++" ⇒ „ZA". Kód ELDP nese jen vztah účastný
     * na pojištění; neúčastnou dohodu pozná {@see uninsuredAgreement()}.
     */
    public function activityCode(string $key): ?string
    {
        foreach (array_reverse($this->months($key)) as $item) {
            $code = self::formActivityCode($item->form);
            if ($code !== null) {
                return $code;
            }
        }

        return null;
    }

    /**
     * Druh činnosti jednoho formuláře: kód z identifikace (10239, jen větev B),
     * jinak první pozice kódu ELDP (10240). `null`, když ho formulář nenese.
     */
    public static function formActivityCode(JmhzReportForm $form): ?string
    {
        if ($form->activityCode !== null) {
            return $form->activityCode;
        }
        // Formulář mezinárodního pronájmu síly má podle kontroly 343 jediný
        // druh činnosti (12) a ELDP nenese, takže ho určuje sám formulář.
        if ($form->variant === 'mezinarodniPronajemSily') {
            return '12';
        }
        $code = $form->eldp['code'] ?? null;
        if (is_string($code) && preg_match('/^(Z[A-C]|[1-9A-JST-Z])\+/', $code, $match) === 1) {
            return $match[1];
        }

        return null;
    }

    /**
     * Bližší určení pracovněprávního vztahu (10502), které formulář prozrazuje:
     * formulář vězně se podává jen u druhu činnosti 1 až 9 s určením „výkon
     * trestu" (kontrola 343 bod 4). U ostatních formulářů `null` - určení se
     * ponechá výchozí podle druhu vztahu.
     */
    public function relationshipDetailCode(string $key): ?string
    {
        $latest = $this->latest($key);

        return $latest !== null && $latest->form->variant === 'vezen'
            ? PayrollEmploymentJmhzActivityFamily::PRISONER_RELATIONSHIP_DETAIL
            : null;
    }

    /** Formulář jiného příjmu (druh činnosti 11, 13 nebo 14), z něhož druh činnosti nejde odlišit. */
    public function otherIncomeWithoutActivity(string $key): bool
    {
        $latest = $this->latest($key);

        return $latest !== null
            && $latest->form->variant === 'jinyPrijem'
            && $this->activityCode($key) === null;
    }

    /**
     * Dohoda bez účasti na pojištění, kterou dokládá řada měsíců, i když hlášení
     * druh činnosti nenese: ve VŠECH měsících chybí kód ELDP, vyměřovací základ
     * je nulový (10477) a stanovená týdenní doba je „missingová" 99 (10261), a aspoň
     * v jednom měsíci je příjem z nepojištěné činnosti (10476). Takový vztah je
     * DPP. Když byl příjem ve všech měsících pod rozhodným příjmem zaměstnání
     * malého rozsahu, může jít i o DPČ malého rozsahu — pak rozhoduje účetní.
     *
     * @return array{relation_type:string,options:list<string>,max_income:int}|null
     */
    public function uninsuredAgreement(string $key): ?array
    {
        $months = $this->months($key);
        if ($months === [] || $this->activityCode($key) !== null) {
            return null;
        }
        $maxIncome = 0;
        foreach ($months as $item) {
            $form = $item->form;
            if (($form->eldp['code'] ?? null) !== null || ($form->socialBase ?? 0) !== 0
                || ($form->fund !== null && !self::weeklyMissing($form->fund['weekly']))
            ) {
                return null;
            }
            $maxIncome = max($maxIncome, $form->uninsuredIncome ?? 0);
        }
        if ($maxIncome <= 0) {
            return null;
        }

        return [
            'relation_type' => 'dpp',
            'options' => $maxIncome < self::SMALL_SCALE_LIMIT_CZK ? ['dpp', 'dpc'] : ['dpp'],
            'max_income' => $maxIncome,
        ];
    }

    public static function weeklyMissing(string $weekly): bool
    {
        return preg_match('/^0*99(?:\.0+)?$/D', trim($weekly)) === 1;
    }

    public static function previousPeriod(string $period): string
    {
        return (new \DateTimeImmutable($period . '-01'))->modify('-1 month')->format('Y-m');
    }

    public static function nextPeriod(string $period): string
    {
        return (new \DateTimeImmutable($period . '-01'))->modify('+1 month')->format('Y-m');
    }
}
