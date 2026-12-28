<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\TaxAdvanceScheduleRepository;
use MyInvoice\Repository\TaxConstantsRepository;
use MyInvoice\Service\Accounting\FiscalPeriodKey;
use MyInvoice\Service\Report\CzechWorkingDays;

/**
 * Zaplacené zálohy započitatelné na daň zdaňovacího období (§ 38a odst. 1 ZDP). Jediný zdroj
 * pravdy pro předvyplnění přiznání i pro jeho upozornění.
 *
 * Na daň se započtou zálohy SPLATNÉ v průběhu zdaňovacího období; z opožděných jen ty, které
 * byly zaplacené do lhůty pro podání přiznání. O příslušnosti rozhoduje splatnost, ne rok
 * předpisu (`period_year`): předpisy vygenerované z přiznání za rok Y tvoří zálohové období,
 * které přesahuje do dalšího roku (březnová záloha), a hospodářský rok se s kalendářním
 * neshoduje vůbec. Pojistné OSVČ se tím neřídí a počítá se dál podle roku předpisu.
 *
 * Zdaňovací období PO je skutečné účetní období, FO vždy kalendářní rok.
 */
final class PaidTaxAdvances
{
    public function __construct(
        private readonly Connection $db,
        private readonly TaxAdvanceScheduleRepository $schedules,
        private readonly AccountingPeriodRepository $periods,
        private readonly TaxConstantsRepository $constants,
    ) {}

    /**
     * Hranice zdaňovacího období roku. Nezaložené období PO navazuje na konec předchozího
     * (stejně z něj odvozuje splatnosti {@see DppoReturnCalculator}), jinak platí kalendář firmy.
     *
     * @return array{0:string,1:string}
     */
    public function period(int $supplierId, string $type, int $year): array
    {
        if ($type !== 'po') {
            return [sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year)];
        }
        $own = $this->periods->findByYear($supplierId, $year);
        if ($own !== null) {
            return [substr((string) $own['starts_on'], 0, 10), substr((string) $own['ends_on'], 0, 10)];
        }
        $calendar = $this->periods->fiscalCalendar($supplierId);
        $previous = $this->periods->findByYear($supplierId, $calendar->before($year));
        if ($previous !== null) {
            return self::periodAfter((string) $previous['ends_on']);
        }
        return [$calendar->periodStart($year), $calendar->periodEnd($year)];
    }

    /**
     * Celé zdaňovací období, do něhož období patří. Vstup do likvidace účetní rok rozdělí, zdaňovací období ne
     * (§ 240c DŘ), splatnosti záloh se proto dál počítají od začátku roku.
     *
     * @return array{0:string,1:string}
     */
    public function taxPeriod(int $supplierId, string $type, int $year): array
    {
        $period = $this->period($supplierId, $type, $year);
        if ($type !== 'po') {
            return $period;
        }
        $calendar = $this->periods->fiscalCalendar($supplierId);
        for ($key = $year; $calendar->isAfterSplit($key); $key = $calendar->before($key)) {
            $period[0] = $calendar->periodStart($calendar->before($key));
        }
        for ($key = $year; $calendar->isBeforeSplit($key); $key = $calendar->next($key)) {
            $period[1] = $calendar->periodEnd($calendar->next($key));
        }
        return $period;
    }

    /** Období, z jehož přiznání se odvozují zálohy na dané období: předcházející zdaňovací období, ne část před vstupem do likvidace. */
    public function sourceYear(int $supplierId, string $type, int $year): int
    {
        if ($type !== 'po') {
            return $year - 1;
        }
        $calendar = $this->periods->fiscalCalendar($supplierId);
        $source = $calendar->before($year);
        while ($calendar->isBeforeSplit($source)) {
            $source = $calendar->before($source);
        }
        return $source;
    }

    /**
     * Období, na která se zálohy z přiznání za rok odvozují: následující, u roku rozděleného vstupem do likvidace obě
     * jeho části. Z části před vstupem žádné.
     *
     * @return list<int>
     */
    public function advanceYears(int $supplierId, string $type, int $sourceYear): array
    {
        if ($type !== 'po') {
            return [$sourceYear + 1];
        }
        $calendar = $this->periods->fiscalCalendar($supplierId);
        if ($calendar->isBeforeSplit($sourceYear)) {
            return [];
        }
        $years = [$year = $calendar->next($sourceYear)];
        while ($calendar->isBeforeSplit($year)) {
            $years[] = $year = $calendar->next($year);
        }
        return $years;
    }

    /** Poslední den, do kterého se zálohy z předchozího přiznání platí u období před změnou zdaňovacího období, jinak null. */
    public function advancesUntil(int $supplierId, string $type, int $year): ?string
    {
        return $type === 'po' && $this->periods->fiscalCalendar($supplierId)->isPeriodChange($year)
            ? $this->filingDeadline($supplierId, $type, $year)
            : null;
    }

    /**
     * Dvanáctiměsíční období navazující na $endsOn.
     *
     * @return array{0:string,1:string}
     */
    public static function periodAfter(string $endsOn): array
    {
        $start = (new \DateTimeImmutable(substr($endsOn, 0, 10)))->modify('+1 day');
        return [$start->format('Y-m-d'), $start->modify('+1 year -1 day')->format('Y-m-d')];
    }

    /**
     * Lhůta pro podání přiznání za rok: ručně zadaná v řádném přiznání, jinak ze zákona
     * (§ 136 odst. 2 DŘ) počítaná od konce období: s daňovým poradcem šest měsíců, jinak
     * čtyři (elektronické podání). DPPO počítá {@see DppoFilingDeadline} včetně povinného auditu. Dodatečné přiznání lhůtu řádného nemění.
     */
    public function filingDeadline(int $supplierId, string $type, int $year): string
    {
        $manual = $this->storedFilingDeadline($supplierId, $type, $year);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $manual) === 1) {
            return $manual;
        }
        $endsOn = $this->period($supplierId, $type, $year)[1];
        if ($type === 'po') {
            return (new DppoFilingDeadline($this->db))->forPeriodEnd($supplierId, $endsOn);
        }
        $deadlines = (array) ($this->constants->forYear($year)['filing_deadlines'] ?? []);
        $nextStart = self::periodAfter($endsOn)[0];
        $advisor = TaxRepresentationService::isTaxAdvisor(TaxRepresentationService::statusAt(
            $this->db->pdo(),
            $supplierId,
            self::deadlineFrom($nextStart, (string) ($deadlines['dpfo_paper'] ?? '04-01')),
        ));
        return self::deadlineFrom($nextStart, $advisor
            ? (string) ($deadlines['advisor'] ?? '07-01')
            : (string) ($deadlines['dpfo_electronic'] ?? '05-01'));
    }

    /**
     * Lhůta zadaná jako MM-DD po kalendářním roce, přenesená na období začínající $periodStart
     * (04-01 = začátek čtvrtého měsíce) a posunutá na pracovní den (§ 33 odst. 4 DŘ).
     */
    public static function deadlineFrom(string $periodStart, string $monthDay): string
    {
        $month = (int) substr($monthDay, 0, 2);
        $day = (int) substr($monthDay, 3, 2);
        $first = (new \DateTimeImmutable(substr($periodStart, 0, 7) . '-01'))->modify('+' . ($month - 1) . ' months');
        return CzechWorkingDays::deadline((int) $first->format('Y'), (int) $first->format('n'), $day);
    }

    /**
     * Součty zaplacených záloh podle druhu a spolehlivosti spárování. Daňové zálohy, které do
     * součtu nepatří, vrací zvlášť: `late` zaplacené po lhůtě pro podání, `other_period` z předpisů
     * roku, ale splatné v jiném zdaňovacím období.
     *
     * @return array{
     *   exact:array{tax:float,social:float,health:float},
     *   uncertain:array{tax:float,social:float,health:float},
     *   late:list<array{due_date:string,paid_on:string,amount:float}>,
     *   other_period:list<array{due_date:string,paid_on:string,amount:float}>,
     *   filing_deadline:string
     * }
     */
    public function totals(int $supplierId, string $type, int $year): array
    {
        [$from, $to] = $this->period($supplierId, $type, $year);
        $deadline = $this->filingDeadline($supplierId, $type, $year);
        $out = [
            'exact' => ['tax' => 0.0, 'social' => 0.0, 'health' => 0.0],
            'uncertain' => ['tax' => 0.0, 'social' => 0.0, 'health' => 0.0],
            'late' => [],
            'other_period' => [],
            'filing_deadline' => $deadline,
        ];
        $rows = $this->schedules->paidForPeriod($supplierId, $type, $year, $from, $to);
        $ownDue = [];
        foreach ($rows as $row) {
            if ($row['advance_kind'] === 'tax' && $row['period_year'] === $year) {
                $ownDue[$row['due_date']] = true;
            }
        }
        foreach ($rows as $row) {
            $kind = $row['advance_kind'];
            if ($kind === 'tax') {
                $own = $row['period_year'] === $year;
                if (!$own && isset($ownDue[$row['due_date']])) {
                    continue; // táž splatnost je zaplacená i v předpisech roku
                }
                $paidOn = substr((string) ($row['paid_on'] ?? $row['due_date']), 0, 10);
                $item = ['due_date' => $row['due_date'], 'paid_on' => $paidOn, 'amount' => $row['paid_amount']];
                if ($row['due_date'] < $from || $row['due_date'] > $to) {
                    $out['other_period'][] = $item;
                    continue;
                }
                if ($paidOn > $deadline) {
                    $out['late'][] = $item;
                    continue;
                }
            }
            $confidence = $row['match_confidence'];
            $out[$confidence][$kind] = round($out[$confidence][$kind] + $row['paid_amount'], 2);
        }
        return $out;
    }

    /**
     * Upozornění přiznání na zaplacené zálohy, které se do něj nepředvyplnily.
     *
     * @return list<string>
     */
    public function warnings(int $supplierId, string $type, int $year): array
    {
        $totals = $this->totals($supplierId, $type, $year);
        $out = [];
        if ($totals['late'] !== []) {
            $out[] = 'Do zaplacených záloh na daň se nezapočetlo ' . self::money($totals['late']) . ' uhrazených po lhůtě pro podání přiznání '
                . self::date($totals['filing_deadline']) . ' (' . self::listing($totals['late']) . '). Na daň období se započtou jen zálohy zaplacené '
                . 'do této lhůty (§ 38a odst. 1 ZDP). '
                . ($type === 'po'
                    ? 'Platí-li pro vás jiná lhůta, vyplňte pole Lhůta pro podání přiznání; částku lze upravit i přímo v poli Zaplacené zálohy na daň.'
                    : 'Částku lze upravit v poli Zaplacené zálohy na daň.');
        }
        if ($totals['other_period'] !== []) {
            $out[] = 'Zaplacené zálohy na daň ' . self::money($totals['other_period']) . ' z předpisů roku ' . FiscalPeriodKey::label($year) . ' (' . self::listing($totals['other_period'])
                . ') jsou splatné v jiném zdaňovacím období, započtou se proto až na jeho daň (§ 38a odst. 1 ZDP).';
        }
        return $out;
    }

    private function storedFilingDeadline(int $supplierId, string $type, int $year): string
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT inputs FROM income_tax_returns
              WHERE supplier_id = ? AND year = ? AND taxpayer_type = ? AND variant = 'radne' AND variant_seq = 1"
        );
        $stmt->execute([$supplierId, $year, $type]);
        $inputs = json_decode((string) ($stmt->fetchColumn() ?: ''), true);
        return is_array($inputs) ? trim((string) ($inputs['filing_deadline'] ?? '')) : '';
    }

    /** @param list<array{due_date:string,paid_on:string,amount:float}> $items */
    private static function money(array $items): string
    {
        return number_format(array_sum(array_column($items, 'amount')), 2, ',', ' ') . ' Kč';
    }

    /** @param list<array{due_date:string,paid_on:string,amount:float}> $items */
    private static function listing(array $items): string
    {
        return implode('; ', array_map(
            static fn (array $i): string => 'splatnost ' . self::date($i['due_date']) . ', úhrada ' . self::date($i['paid_on']),
            $items,
        ));
    }

    private static function date(string $ymd): string
    {
        return (new \DateTimeImmutable($ymd))->format('j. n. Y');
    }
}
