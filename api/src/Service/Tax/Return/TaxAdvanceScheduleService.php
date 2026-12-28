<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\TaxAdvanceOverrideRepository;
use MyInvoice\Repository\TaxAdvanceScheduleRepository;
use MyInvoice\Repository\TaxConstantsRepository;
use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\Bank\AccountNumberNormalizer;
use MyInvoice\Service\Report\CzechWorkingDays;
use MyInvoice\Service\Bank\VariableSymbolNormalizer;

/**
 * Správa předpisů záloh na daň a pojistné (E9, audit 2026-07).
 *
 * Z finalizovaného přiznání vygeneruje předpisy záloh na PŘÍŠTÍ rok:
 *   - DPPO daň §38a (pololetní 30–150 tis. / čtvrtletní > 150 tis., splatné 15. den),
 *   - OSVČ (FO) nové měsíční zálohy sociální a zdravotní.
 * Předpisy pak páruje s odchozími bankovními pohyby podle variabilního symbolu
 * (VS = DIČ / VS ČSSZ / číslo pojištěnce) — reuse vzoru StatementMatcher (VS + účet
 * supplera přes AccountNumberNormalizer, žádný samostatný sloupec supplier_id na
 * bank_transactions neexistuje). Spárované úhrady se sečtou a předvyplní do ř. 85/360
 * příštího přiznání resp. přehledu pojistného.
 *
 * DPFO respektuje zvláštní krácení podle podílu příjmů §6. Splatnosti DPPO jsou 15. den
 * 3., 6., 9. a 12. měsíce ZDAŇOVACÍHO OBDOBÍ (§ 38a odst. 3 a 4 ZDP), u hospodářského roku
 * se tedy posouvají s jeho začátkem ({@see PaidTaxAdvances::period()}); QR platba se nepřidává
 * (v systému neexistuje sdílený QR generátor k reuse).
 *
 * ZNÁMÁ MEZERA (adversariální review 2026-07, nález F2) — UZAVŘENO 2026-07 (párování dle
 * účtu FÚ): u druhu `tax` je očekávaný VS kmenová část DIČ (≈ IČO), který ale banka nese na
 * VŠECH platbách FÚ (DPPO, DPH, srážková daň, závislá činnost) — sám o sobě druh daně
 * NEROZLIŠÍ. Spolehlivý signál je PŘEDČÍSLÍ protiúčtu (`bank_transactions.counterparty_account`),
 * které kóduje typ daně dle číselníku berních účtů FÚ: 7704 = daň z příjmů PO (DPPO),
 * 721 = daň z příjmů FO podávajících přiznání (DPFO), 705 = DPH, 7720 = daň vybíraná srážkou,
 * 713 = daň ze závislé činnosti. `pickTransaction()` proto u daně §38a — je-li protiúčet
 * evidovaný — VYŽADUJE shodu předčíslí s očekávaným typem (DPPO/DPFO) a jinou daň i cizí
 * protistranu se stejným VS = DIČ vyloučí. Když protiúčet chybí (starší importy bez
 * counterparty_account), spadne zpět na původní ochranu úzkým oknem + tolerančním pásmem
 * částky. Doplatek daně (stejné předčíslí 7704, ale výrazně vyšší jednorázová částka poblíž
 * lhůty podání) se od zálohy odliší tolerančním pásmem částky ({@see amountMatches()}) —
 * padne jen jako NÁVRH k ověření, ne jako tichá záloha.
 */
final class TaxAdvanceScheduleService
{
    public function __construct(
        private readonly TaxAdvanceScheduleRepository $schedules,
        private readonly InsuranceSummaryService $insurance,
        private readonly Connection $db,
        private readonly TaxConstantsRepository $constants,
        private readonly TaxAdvanceOverrideRepository $overrides,
        private readonly PaidTaxAdvances $paidAdvances,
    ) {}

    /**
     * Okno párování kolem splatnosti — OSVČ měsíční zálohy (VS = VS ČSSZ / číslo
     * pojištěnce, kolize s vlastním identifikátorem je nepravděpodobná): širší okno,
     * protože platby často chodí s předstihem / mírným zpožděním.
     */
    private const DUE_WINDOW_BEFORE_DAYS = 20;
    private const DUE_WINDOW_AFTER_DAYS = 40;

    /**
     * Okno párování pro daň §38a (VS = DIČ/IČO — viz „ZNÁMÁ MEZERA" v docbloku třídy):
     * úzké okno kolem PŘESNÉHO 15. dne splatnosti, aby se snížila pravděpodobnost, že
     * se omylem spáruje nesouvisející odchozí platba nesoucí náhodou stejný VS.
     */
    private const TAX_DUE_WINDOW_BEFORE_DAYS = 5;
    private const TAX_DUE_WINDOW_AFTER_DAYS = 12;

    /**
     * Tolerance shody částky (F1): odchozí platba se považuje za „shodnou s předpisem",
     * když se od částky předpisu neliší o víc než tuto absolutní částku. Shoda částky
     * má PŘI VÝBĚRU KANDIDÁTA přednost před časovou blízkostí ke splatnosti — jinak by
     * jiná odchozí platba se STEJNÝM VS, ale JINOU částkou, blíž splatnosti „ukradla"
     * párování správné transakci a doplatek by vyšel podhodnocený/nadhodnocený.
     */
    private const AMOUNT_MATCH_TOLERANCE = 1.00;

    /**
     * Relativní tolerance shody částky pro daň §38a (audit 2026-07). Predikce zálohy je
     * jen ODHAD — počítá se z aktuálně finalizovaného přiznání, kdežto reálné zálohy byly
     * stanoveny z DŘÍVĚJŠÍ známé daňové povinnosti, takže se legitimně liší (zde +20 %:
     * predikce 150 000 vs reálná záloha 180 000). Absolutní koruna ({@see AMOUNT_MATCH_TOLERANCE})
     * by se proto NIKDY netrefila a matcher by spadl do amount-blind fallbacku, který u
     * daně (VS = DIČ nese i doplatky a DPH) spáruje cizí platbu. Místo toho: úhrada je
     * „jistá záloha" jen když se od predikce neliší o víc než toto pásmo; jinak se
     * NEspáruje (viz {@see pickTransaction()}). Pásmo je záměrně TĚSNÉ a bez násobků —
     * doplatek daně (≈ 4× čtvrtletní záloha) ani cizí platba (41 250 vs 150 000) se do něj
     * nevejdou; hraniční legitimní zálohy raději spadnou do návrhu k ručnímu potvrzení
     * (bezpečné) než k tichému nadhodnocení (nebezpečné).
     */
    private const TAX_AMOUNT_MATCH_RATIO = 0.30;

    private const INVALID_CHOICES = 'Rozhodnutí o zálohách se neuložilo, zkontrolujte periodicitu a zdroj';
    private const UNKNOWN_PERIODICITY = 'Neznámá periodicita. Použijte quarterly, semiannual, annual nebo none.';
    private const UNKNOWN_SOURCE = 'Neznámý zdroj. Použijte fu_decision nebo manual.';

    /**
     * Předčíslí berních účtů FÚ (číselník daní), kterými banka rozlišuje typ daně na
     * odchozí platbě (protiúčet `counterparty_account`). Pro zálohy §38a nás zajímá jen
     * daň z příjmů: 7704 = právnické osoby (DPPO), 721 = fyzické osoby podávající přiznání
     * (DPFO). Ostatní (705 DPH, 7720 srážková, 713 závislá činnost) nesou stejný VS = DIČ,
     * ale na zálohu na daň z příjmů NEpatří — předčíslí je odfiltruje.
     */
    private const FU_PREFIX_DPPO = \MyInvoice\Service\Tax\TaxOfficeBankAccounts::PREFIX_DPPO;
    private const FU_PREFIX_DPFO = \MyInvoice\Service\Tax\TaxOfficeBankAccounts::PREFIX_DPFO;

    /**
     * Vygeneruje předpisy záloh z finalizovaného přiznání za rok $year na období, která z něj zálohy odvozují
     * ({@see PaidTaxAdvances::advanceYears()}), nebo jen na $onlyYear.
     * PO: daň §38a z ř. 340 (next_advances). FO: měsíční soc./zdrav. z přehledu pojistného.
     *
     * Předpisy všech druhů se nahradí společně, při chybě zápisu zůstanou původní. Nejde-li sestavit přehled
     * pojistného (např. rok bez konstant), uloží se aspoň daň, typicky z rozhodnutí FÚ, a chyba se vyhodí až
     * potom. Při souběhu se neuloží nic, akci jde zopakovat.
     *
     * @param array<string,mixed> $computationResult výstup kalkulátoru (u PO nese next_advances)
     * @param bool $taxOnlyRequired volajícímu stačí předpisy daně (změna rozhodnutí FÚ se pojistného netýká),
     *        chyba přehledu pojistného se nevyhodí a jeho předpisy zůstanou, jak byly
     * @return array<string,int> počet vygenerovaných předpisů per druh
     */
    public function generateFromReturn(int $supplierId, int $year, string $type, ?int $sourceReturnId, array $computationResult, bool $taxOnlyRequired = false, ?int $onlyYear = null): array
    {
        if ($type === 'po') {
            $stored = ['tax' => 0, 'social' => 0, 'health' => 0];
            foreach ($onlyYear !== null ? [$onlyYear] : $this->paidAdvances->advanceYears($supplierId, 'po', $year) as $periodYear) {
                $rows = $this->taxRows($supplierId, 'po', $periodYear, $computationResult);
                $stored['tax'] += $this->replaceTogether($supplierId, 'po', $periodYear, ['tax' => $rows], $sourceReturnId)['tax'];
            }
            return $stored;
        }
        $periodYear = $year + 1;
        $taxRows = $this->taxRows($supplierId, $type, $periodYear, $computationResult);
        $ids = $this->supplierPaymentIdentifiers($supplierId);

        // FO — měsíční zálohy sociální a zdravotní z přehledu pojistného (stejný zdroj jako přehledy).
        // Přehled se počítá před prvním zápisem, aby nahrazené předpisy nebyly po dobu výpočtu zamčené.
        try {
            $summary = $this->insurance->build($supplierId, $year);
        } catch (\Throwable $e) {
            if (!\MyInvoice\Infrastructure\Database\TransactionFailure::lockConflict($e)) {
                $stored = $this->replaceTogether($supplierId, 'fo', $periodYear, ['tax' => $taxRows], $sourceReturnId);
                if ($taxOnlyRequired) return $stored;
            }
            throw $e;
        }
        $socialMonthly = round((float) ($summary['social']['monthly_advance'] ?? 0), 2);
        $healthMonthly = round((float) ($summary['health']['monthly_advance'] ?? 0), 2);
        $effectiveMonth = $this->insuranceAdvanceEffectiveMonth($sourceReturnId);
        $previousSocial = $this->previousMonthlyAmount($supplierId, 'social', $periodYear - 1);
        $previousHealth = $this->previousMonthlyAmount($supplierId, 'health', $periodYear - 1);
        // Minimum zálohy ROKU, na který se předpis tvoří ($periodYear = rok přehledu + 1),
        // spočtené v SocialInsuranceCalculator z konstant toho roku (oddíl F přehledu ČSSZ).
        $socialMinimum = isset($summary['social']['monthly_advance_minimum'])
            ? (float) $summary['social']['monthly_advance_minimum']
            : TaxFormAmount::ceilKc((float) ($summary['social']['min_base'] ?? 0) / 12 * (float) ($summary['rates']['social'] ?? 0.292));
        // Totéž pro zdravotní: minimum zálohy roku $periodYear z HealthInsuranceCalculator.
        $healthMinimum = isset($summary['health']['monthly_advance_minimum'])
            ? (float) $summary['health']['monthly_advance_minimum']
            : TaxFormAmount::ceilKc((float) ($summary['health']['min_base'] ?? 0) / 12 * (float) ($summary['rates']['health'] ?? 0.135));

        $socialRows = $this->buildMonthlyRows($periodYear, $socialMonthly, $ids['social_vs'], 'social', $effectiveMonth, $previousSocial, $socialMinimum);
        $healthRows = $this->buildMonthlyRows($periodYear, $healthMonthly, $ids['health_vs'], 'health', $effectiveMonth, $previousHealth, $healthMinimum);
        return $this->replaceTogether($supplierId, 'fo', $periodYear, ['tax' => $taxRows, 'social' => $socialRows, 'health' => $healthRows], $sourceReturnId);
    }

    /** @return list<int> {@see PaidTaxAdvances::advanceYears()} */
    public function advanceYears(int $supplierId, string $type, int $sourceYear): array
    {
        return $this->paidAdvances->advanceYears($supplierId, $type, $sourceYear);
    }

    /** {@see PaidTaxAdvances::sourceYear()} */
    public function sourceYear(int $supplierId, string $type, int $year): int
    {
        return $this->paidAdvances->sourceYear($supplierId, $type, $year);
    }

    /**
     * Zálohy na daň roku $periodYear bez zápisu, pro sestavy: uložené předpisy tak, jak jsou, a z výpočtu
     * jen chybějící. Má-li rok nezaplacené předpisy, jsou úplné i s ruční úpravou výše. Jsou-li v evidenci
     * jen zaplacené (např. převzaté), doplní se splatnosti, které v ní nejsou.
     *
     * @param array<string,mixed> $computationResult výpočet přiznání za předchozí rok
     * @return list<array{due_date:string,amount:float,status:string}>
     */
    public function taxAdvancesReadOnly(int $supplierId, string $type, int $periodYear, array $computationResult): array
    {
        $rows = [];
        foreach ($this->schedules->listForYear($supplierId, $periodYear, $type) as $row) {
            if ($row['advance_kind'] === 'tax') {
                $rows[] = ['due_date' => $row['due_date'], 'amount' => $row['amount'], 'status' => $row['status']];
            }
        }
        if (in_array('planned', array_column($rows, 'status'), true)) {
            return $rows;
        }
        $known = array_column($rows, 'due_date');
        foreach ($this->taxRows($supplierId, $type, $periodYear, $computationResult) as $row) {
            if (!in_array($row['due_date'], $known, true)) {
                $rows[] = ['due_date' => $row['due_date'], 'amount' => $row['amount'], 'status' => 'planned'];
            }
        }
        usort($rows, static fn (array $a, array $b): int => $a['due_date'] <=> $b['due_date']);
        return $rows;
    }

    /**
     * Předpisy daně z výpočtu přiznání a z rozhodnutí FÚ (§174). Rozhodnutí má přednost před predikcí a žije
     * nezávisle na finalizaci přiznání (#43/#42/#46). S rozsahem OD-DO jich může rok protínat víc: každé řídí
     * svůj úsek, zbytek roku zůstává na predikci (§38a).
     *
     * @param array<string,mixed> $computationResult
     * @return list<array{seq_no:int,amount:float,due_date:string,variable_symbol:?string}>
     */
    private function taxRows(int $supplierId, string $type, int $periodYear, array $computationResult): array
    {
        $period = $this->paidAdvances->period($supplierId, $type, $periodYear);
        return $this->buildTaxRows($supplierId, $type, $computationResult, $periodYear, $period, $this->supplierPaymentIdentifiers($supplierId)['tax_vs'],
            $this->overrides->intersectingPeriod($supplierId, $type, 'tax', ...$period));
    }

    /**
     * Nahradí předpisy uvedených druhů najednou. Uvnitř cizí transakce drží vlastní savepoint: předpisy se
     * nejdřív smažou, a když volající chybu vložení spolkne, musí zůstat původní.
     *
     * @param array<string,list<array{seq_no:int,amount:float,due_date:string,variable_symbol:?string}>> $rowsByKind
     * @return array<string,int> počet předpisů per druh
     */
    private function replaceTogether(int $supplierId, string $type, int $periodYear, array $rowsByKind, ?int $sourceReturnId): array
    {
        (new DimensionPeriodGuard($this->db))->transaction(function () use ($supplierId, $type, $periodYear, $rowsByKind, $sourceReturnId): void {
            foreach ($rowsByKind as $kind => $rows) {
                $this->schedules->replacePlanned($supplierId, $type, $kind, $periodYear, $rows, $sourceReturnId);
            }
        });
        return array_map(count(...), $rowsByKind) + ['tax' => 0, 'social' => 0, 'health' => 0];
    }

    /**
     * Předpisy §38a daně za zdaňovací období $period roku $periodYear — MERGE predikce (§38a) a rozhodnutí
     * FÚ (§174 DŘ) s rozsahem OD-DO (#43/#42/#46):
     *   - splatnost UVNITŘ rozsahu [effective_from, effective_to] některého rozhodnutí →
     *     výše + periodicita dle rozhodnutí ({@see buildTaxRowsFromOverride()});
     *   - splatnost MIMO všechny rozsahy → predikce z přiznání ({@see buildPredictedTaxRows()});
     *   - ROZHODNUTÍ VŽDY VYHRÁVÁ nad predikcí ve svém rozsahu (i „žádné zálohy" = FÚ zrušil
     *     zálohy pro úsek → predikce v úseku potlačena, žádný předpis nevznikne).
     *
     * PŘEKRYV rozhodnutí (obrana): rozsahy se při zápisu validují proti překryvu
     * ({@see assertNoOverlap()}), ale pro jistotu i tady NOVĚJŠÍ (pozdější effective_from)
     * VYHRÁVÁ na sdílené splatnosti — generování tak nikdy nezdvojí předpis.
     *
     * Proti výsledné (override/predikční) částce na předpisu se pak páruje
     * ({@see pickTransaction()}): reálná (snížená) záloha se napáruje jako 'exact', doplatek
     * daně / cizí platba se stejným VS = DIČ padnou mimo pásmo.
     *
     * @param array<string,mixed> $result
     * @param array{0:string,1:string} $period začátek a konec zdaňovacího období
     * @param list<array<string,mixed>> $overrides rozhodnutí protínající období (intersectingPeriod)
     * @return list<array{seq_no:int,amount:float,due_date:string,variable_symbol:?string}>
     */
    private function buildTaxRows(int $supplierId, string $type, array $result, int $periodYear, array $period, ?string $vs, array $overrides = []): array
    {
        $taxPeriod = $this->paidAdvances->taxPeriod($supplierId, $type, $periodYear);
        // Rozsahy účinnosti (pro potlačení predikce v úseku řízeném rozhodnutím). Prázdné
        // effective_from = -∞, NULL effective_to = +∞.
        $ranges = [];
        foreach ($overrides as $o) {
            $ranges[] = [
                (string) ($o['effective_from'] ?? ''),
                isset($o['effective_to']) && $o['effective_to'] !== null && $o['effective_to'] !== '' ? (string) $o['effective_to'] : null,
            ];
        }

        // Předpisy z rozhodnutí (klíč = splatnost). Při překryvu vyhrává pozdější effective_from.
        $byDue = [];
        foreach ($overrides as $o) {
            $eff = (string) ($o['effective_from'] ?? '');
            foreach ($this->buildTaxRowsFromOverride($periodYear, $taxPeriod, $vs, $o) as $r) {
                if ($r['due_date'] < $period[0] || ($taxPeriod[1] !== $period[1] && $r['due_date'] > $period[1])) {
                    continue;
                }
                $due = (string) $r['due_date'];
                if (!isset($byDue[$due]) || $eff >= $byDue[$due]['eff']) {
                    $byDue[$due] = ['amount' => $r['amount'], 'eff' => $eff];
                }
            }
        }

        $amounts = [];
        foreach ($byDue as $due => $info) {
            $amounts[$due] = $info['amount'];
        }
        // Predikce jen tam, kde ji žádné rozhodnutí nepřebíjí (mimo všechny rozsahy).
        foreach ($this->buildPredictedTaxRows($supplierId, $type, $result, $periodYear, $period) as $r) {
            $due = (string) $r['due_date'];
            if (isset($amounts[$due]) || $this->dateCoveredByRanges($due, $ranges)) {
                continue;
            }
            $amounts[$due] = round((float) $r['amount'], 2);
        }

        ksort($amounts);
        $rows = [];
        $seq = 0;
        foreach ($amounts as $due => $amount) {
            $rows[] = [
                'seq_no' => ++$seq,
                'amount' => $amount,
                'due_date' => (string) $due,
                'variable_symbol' => $vs,
            ];
        }
        return $rows;
    }

    /**
     * Predikované předpisy §38a z přiznání (bez rozhodnutí FÚ) — regime semiannual/quarterly/
     * none z DppoReturnCalculator, splatnosti 15. den. Zálohové období začíná dnem po lhůtě pro
     * podání přiznání za předchozí období (§ 38a odst. 1 ZDP): zadané ve výpočtu PO, jinak
     * {@see PaidTaxAdvances::filingDeadline()}, která zná poradce i povinný audit. Vrací kandidáty vč. případného přetečení do
     * následujícího období (jako dřív) — merge/párování si pak úseky pořeší dle rozsahů
     * rozhodnutí a splatnosti v období.
     *
     * @param array<string,mixed> $result
     * @param array{0:string,1:string} $period
     * @return list<array{due_date:string,amount:float}>
     */
    private function buildPredictedTaxRows(int $supplierId, string $type, array $result, int $periodYear, array $period): array
    {
        $c = $this->constants->forYear($periodYear);
        $deadlines = (array) ($c['filing_deadlines'] ?? []);
        $dueDay = (int) ($deadlines['tax_advance_day'] ?? 15);
        $next = (array) ($result['next_advances'] ?? []);
        $regime = (string) ($next['regime'] ?? 'none');
        $predAmount = round((float) ($next['amount'] ?? 0), 2);

        if ($regime === 'none' || $predAmount <= 0) {
            return [];
        }

        // Výpočet FO nese vždy základní lhůtu bez poradce, zadat ji uživatel nemůže.
        $entered = $type === 'po' ? (string) ($next['filing_deadline'] ?? '') : '';
        $filingDeadline = $entered !== '' ? $entered : $this->paidAdvances->filingDeadline($supplierId, $type, $this->paidAdvances->sourceYear($supplierId, $type, $periodYear));
        $months = $regime === 'semiannual'
            ? (array) ($c['advance_semiannual_months'] ?? [6, 12])
            : (array) ($c['advance_quarterly_months'] ?? [3, 6, 9, 12]);
        $candidates = [];
        $taxPeriod = $this->paidAdvances->taxPeriod($supplierId, $type, $periodYear);
        foreach ([$taxPeriod, PaidTaxAdvances::periodAfter($taxPeriod[1])] as $candidatePeriod) {
            array_push($candidates, ...self::advanceDueDates($candidatePeriod, $months, $dueDay));
        }
        $count = $regime === 'semiannual' ? 2 : 4;
        $dueDates = array_slice(
            array_values(array_filter($candidates, static fn (string $date): bool => $date > $filingDeadline)),
            0,
            $count
        );
        $until = $this->paidAdvances->advancesUntil($supplierId, $type, $periodYear);
        $rows = [];
        foreach ($dueDates as $dueDate) {
            // Jen splatnosti vlastní části roku rozděleného vstupem do likvidace, do lhůty pro přiznání za období před změnou.
            if ($dueDate < $period[0] || ($taxPeriod[1] !== $period[1] && $dueDate > $period[1]) || ($until !== null && $dueDate > $until)) {
                continue;
            }
            $rows[] = ['due_date' => $dueDate, 'amount' => $predAmount];
        }
        return $rows;
    }

    /**
     * Předpisy §38a řízené jedním rozhodnutím FÚ (§174 DŘ) / ručním override — zdroj pravdy
     * pro výši, periodicitu i ROZSAH zálohového období [effective_from, effective_to].
     * Emituje splatnosti zdaňovacího období $period UVNITŘ rozsahu:
     *   - `effective_from` = začátek období (den po lhůtě podání předchozího přiznání; u
     *     poradce 1. 7.) → žádná fantomová záloha před ním;
     *   - `effective_to` (#46) = konec období (včetně) → splatnost po něm už spadá zpět na
     *     predikci (řeší merge v {@see buildTaxRows()}); NULL = otevřený konec;
     *   - jen zdaňovací období $period → záloha splatná v dalším období patří do bucketu
     *     následujícího roku, ne sem.
     *
     * @param array{0:string,1:string} $period
     * @param array<string,mixed> $override tax_advance_overrides řádek
     * @return list<array{seq_no:int,amount:float,due_date:string,variable_symbol:?string}>
     */
    private function buildTaxRowsFromOverride(int $periodYear, array $period, ?string $vs, array $override): array
    {
        $amount = round((float) ($override['amount'] ?? 0), 2);
        $periodicity = (string) ($override['periodicity'] ?? 'none');
        if ($amount <= 0 || $periodicity === 'none') {
            return [];
        }
        $c = $this->constants->forYear($periodYear);
        $deadlines = (array) ($c['filing_deadlines'] ?? []);
        $dueDay = (int) ($deadlines['tax_advance_day'] ?? 15);
        $months = match ($periodicity) {
            'semiannual' => (array) ($c['advance_semiannual_months'] ?? [6, 12]),
            'annual' => [12],
            default => (array) ($c['advance_quarterly_months'] ?? [3, 6, 9, 12]),
        };
        $effectiveFrom = (string) ($override['effective_from'] ?? '');
        $effectiveTo = isset($override['effective_to']) && $override['effective_to'] !== null ? (string) $override['effective_to'] : '';
        $rows = [];
        $seq = 0;
        foreach (self::advanceDueDates($period, $months, $dueDay) as $dueDate) {
            if ($effectiveFrom !== '' && $dueDate < $effectiveFrom) {
                continue;
            }
            if ($effectiveTo !== '' && $dueDate > $effectiveTo) {
                continue;
            }
            $rows[] = [
                'seq_no' => ++$seq,
                'amount' => $amount,
                'due_date' => $dueDate,
                'variable_symbol' => $vs,
            ];
        }
        return $rows;
    }

    /**
     * Splatnosti záloh § 38a ZDP („do 15. dne N-tého měsíce zdaňovacího období") v období,
     * vzestupně. Je to lhůta: připadne-li na sobotu, neděli nebo svátek, končí nejbližší
     * následující pracovní den (§ 33 odst. 4 DŘ), stejně jako lhůty výkazů skládané přes
     * {@see CzechWorkingDays::deadline()}. Měsíc po konci zkráceného období se vynechá.
     *
     * @param array{0:string,1:string} $period
     * @param array<int|string,mixed> $months pořadová čísla měsíců období
     * @return list<string>
     */
    private static function advanceDueDates(array $period, array $months, int $day): array
    {
        $first = new \DateTimeImmutable(substr($period[0], 0, 7) . '-01');
        $out = [];
        foreach ($months as $month) {
            $due = $first->modify('+' . ((int) $month - 1) . ' months');
            if ($due->format('Y-m') <= substr($period[1], 0, 7)) {
                $out[] = CzechWorkingDays::deadline((int) $due->format('Y'), (int) $due->format('n'), $day);
            }
        }
        sort($out);
        return $out;
    }

    /**
     * Leží splatnost $date uvnitř aspoň jednoho rozsahu [from, to]? Prázdné from = -∞,
     * NULL to = +∞. @param list<array{0:string,1:?string}> $ranges
     */
    private function dateCoveredByRanges(string $date, array $ranges): bool
    {
        foreach ($ranges as [$from, $to]) {
            if ($from !== '' && $date < $from) {
                continue;
            }
            if ($to !== null && $to !== '' && $date > $to) {
                continue;
            }
            return true;
        }
        return false;
    }

    /**
     * 12 měsíčních předpisů. Sociální: splatná do konce kalendářního měsíce, za který se
     * platí. Zdravotní: splatná do 8. dne NÁSLEDUJÍCÍHO měsíce.
     *
     * @return list<array{seq_no:int,amount:float,due_date:string,variable_symbol:?string}>
     */
    private function buildMonthlyRows(
        int $periodYear,
        float $monthly,
        ?string $vs,
        string $kind,
        int $effectiveMonth = 1,
        ?float $previousMonthly = null,
        float $statutoryMinimum = 0.0,
    ): array
    {
        if ($monthly <= 0) {
            return [];
        }
        $rows = [];
        $deadlines = (array) ($this->constants->forYear($periodYear)['filing_deadlines'] ?? []);
        $healthDueDay = (int) ($deadlines['health_advance_day'] ?? 8);
        for ($m = 1; $m <= 12; $m++) {
            $amount = $monthly;
            if ($m < $effectiveMonth && $previousMonthly !== null) {
                $amount = max($previousMonthly, $statutoryMinimum);
            }
            // Splatnost pojistného se na rozdíl od záloh na daň ({@see advanceDueDates}) neposouvá:
            // § 33 odst. 4 DŘ upravuje daňové lhůty, pojistné řídí vlastní předpisy.
            if ($kind === 'health') {
                // do 8. dne následujícího měsíce (prosinec → 8. 1. dalšího roku)
                $dueMonth = $m === 12 ? 1 : $m + 1;
                $dueYear = $m === 12 ? $periodYear + 1 : $periodYear;
                $due = sprintf('%04d-%02d-%02d', $dueYear, $dueMonth, $healthDueDay);
            } else {
                // sociální: poslední den měsíce, za který se platí
                $due = (new \DateTimeImmutable(sprintf('%04d-%02d-01', $periodYear, $m)))
                    ->modify('last day of this month')->format('Y-m-d');
            }
            $rows[] = ['seq_no' => $m, 'amount' => $amount, 'due_date' => $due, 'variable_symbol' => $vs];
        }
        return $rows;
    }

    private function insuranceAdvanceEffectiveMonth(?int $sourceReturnId): int
    {
        if ($sourceReturnId === null) {
            return (int) (new \DateTimeImmutable('today'))->format('n');
        }
        $stmt = $this->db->pdo()->prepare('SELECT updated_at FROM income_tax_returns WHERE id = ?');
        $stmt->execute([$sourceReturnId]);
        $updatedAt = $stmt->fetchColumn();
        if (!is_string($updatedAt) || $updatedAt === '') {
            return (int) (new \DateTimeImmutable('today'))->format('n');
        }
        return (int) (new \DateTimeImmutable($updatedAt))->format('n');
    }

    private function previousMonthlyAmount(int $supplierId, string $kind, int $periodYear): ?float
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT amount FROM tax_advance_schedules
              WHERE supplier_id = ? AND taxpayer_type = 'fo' AND advance_kind = ? AND period_year = ?
              ORDER BY due_date DESC, seq_no DESC LIMIT 1"
        );
        $stmt->execute([$supplierId, $kind, $periodYear]);
        $amount = $stmt->fetchColumn();
        return $amount === false ? null : round((float) $amount, 2);
    }

    /**
     * Spáruje odchozí bankovní platby s naplánovanými předpisy za rok $periodYear a vrátí
     * součty zaplacených záloh per druh (pro předvyplnění přiznání/přehledu). FIFO dle
     * splatnosti; platba se přiřadí předpisu se shodným VS v okně kolem splatnosti.
     *
     * `totals` = JEN jisté (exact) shody, bezpečné k automatickému předvyplnění; nejisté
     * (nesedící částka u pojistného) jsou v `totals_uncertain`. `suggested` = počet daňových
     * návrhů, které se ZÁMĚRNĚ nespárovaly (VS = DIČ sedí, ale částka neodpovídá predikci)
     * a čekají na ruční potvrzení — jejich předpis zůstává 'planned' a do součtů nevstupují.
     *
     * Daňové zálohy se berou podle SPLATNOSTI ve zdaňovacím období, ne podle roku předpisu:
     * záloha splatná 15. 3. roku Y+1 patří na daň roku Y+1, i když je v předpisech roku Y.
     * `late` a `other_period` = zaplacené zálohy, které do součtu nepatří ({@see PaidTaxAdvances}).
     *
     * Platba, jejíž spárování uživatel zrušil, se sama už nepoužije. Při výslovném párování ($explicit)
     * se vrátí jen k předpisu, na který přesně sedí částkou ({@see AMOUNT_MATCH_TOLERANCE}).
     *
     * @return array{late:list<array<string,mixed>>,other_period:list<array<string,mixed>>,matched:int,suggested:int,totals:array{tax:float,social:float,health:float},totals_uncertain:array{tax:float,social:float,health:float},details:list<array<string,mixed>>}
     */
    public function matchPayments(int $supplierId, int $periodYear, string $type, bool $explicit = true): array
    {
        $ids = $this->supplierPaymentIdentifiers($supplierId);
        $kinds = $type === 'po'
            ? ['tax' => $ids['tax_vs']]
            : ['tax' => $ids['tax_vs'], 'social' => $ids['social_vs'], 'health' => $ids['health_vs']];
        // Očekávané předčíslí berního účtu FÚ pro daň z příjmů (párování dle účtu FÚ):
        // DPPO 7704 (po) / DPFO 721 (fo). U pojistného se předčíslí nekontroluje (jiná
        // protistrana ČSSZ/ZP a unikátní VS).
        $expectedTaxPrefix = $type === 'po' ? self::FU_PREFIX_DPPO : self::FU_PREFIX_DPFO;

        $period = $this->paidAdvances->period($supplierId, $type, $periodYear);
        $candidates = $this->outgoingCandidates($supplierId, $period);
        $usedTxIds = array_fill_keys($this->schedules->matchedTransactionIds($supplierId), true);
        $releasedTxIds = array_fill_keys($this->schedules->releasedTransactionIds($supplierId), true);
        if (!$explicit) {
            $usedTxIds += $releasedTxIds;
        }
        $matched = 0;
        $suggested = 0;
        $details = [];

        foreach ($kinds as $kind => $expectedVs) {
            if ($expectedVs === null || $expectedVs === '') {
                continue;
            }
            $taxPrefix = $kind === 'tax' ? $expectedTaxPrefix : null;
            $planned = $kind === 'tax'
                ? $this->schedules->plannedTaxDueInPeriod($supplierId, $type, $periodYear, ...$period)
                : $this->schedules->plannedForMatching($supplierId, $type, $kind, $periodYear);
            foreach ($planned as $schedule) {
                $pick = $this->pickTransaction($candidates, $usedTxIds, $expectedVs, (string) $schedule['due_date'], (float) $schedule['amount'], $kind, $taxPrefix, $releasedTxIds);
                if ($pick === null) {
                    continue;
                }
                $best = $pick['tx'];
                $paid = round(abs((float) $best['amount']), 2);
                $detail = [
                    'schedule_id' => (int) $schedule['id'],
                    'kind' => $kind,
                    'due_date' => (string) $schedule['due_date'],
                    'expected_amount' => round((float) $schedule['amount'], 2),
                    'paid_amount' => $paid,
                    'paid_on' => (string) $best['posted_at'],
                    'transaction_id' => (int) $best['id'],
                    'match_confidence' => $pick['confidence'],
                    // zpětná kompatibilita s FE (F1): true = částka nesedí na předpis.
                    'amount_mismatch' => $pick['confidence'] !== 'exact',
                ];

                if ($pick['suggested']) {
                    // F1 (audit 2026-07): daň §38a s nesedící částkou — NEspárovat naslepo.
                    // Předpis zůstává 'planned', transakce se NEoznačí použitou ani nezapíše
                    // jako zaplacená; vracíme jen jako NÁVRH k ručnímu potvrzení účetní.
                    $detail['suggested'] = true;
                    $detail['needs_review'] = true;
                    $details[] = $detail;
                    $suggested++;
                    continue;
                }

                $usedTxIds[$best['id']] = true;
                $this->schedules->markPaid($supplierId, (int) $schedule['id'], $paid, (string) $best['posted_at'], (int) $best['id'], $pick['confidence']);
                $matched++;
                $detail['suggested'] = false;
                $detail['needs_review'] = $pick['confidence'] !== 'exact';
                $details[] = $detail;
            }
        }

        $totals = $this->paidAdvances->totals($supplierId, $type, $periodYear);
        return [
            'matched' => $matched,
            'suggested' => $suggested,
            'totals' => $totals['exact'],
            'totals_uncertain' => $totals['uncertain'],
            'late' => $totals['late'],
            'other_period' => $totals['other_period'],
            'details' => $details,
        ];
    }

    /**
     * Vybere nepoužitou odchozí transakci se shodným VS v okně kolem splatnosti.
     *
     * Shoda ČÁSTKY má přednost před časovou blízkostí (F1). Výběr:
     * (1) mezi kandidáty, jejichž částka sedí na předpis ({@see amountMatches()} — koruna
     *     u pojistného, relativní pásmo u daně §38a), vyber nejbližší datu splatnosti →
     *     `confidence='exact'`, `suggested=false` (bezpečné k automatickému započtení).
     * (2) když ŽÁDNÝ amount-konzistentní kandidát v okně není:
     *     - DAŇ (F1 + audit 2026-07): VS = DIČ nese i doplatky daně a DPH, takže naslepo
     *       nejbližší platbu NEspárovat — vrátit ji jen jako NÁVRH (`suggested=true`),
     *       předpis zůstane 'planned' a do zaplacených záloh se nic tiše nezapíše;
     *     - POJISTNÉ (VS unikátní, kolize nepravděpodobná): částečnou/odlišnou úhradu
     *       spárovat, ale označit `confidence='uncertain'` — do automatického součtu
     *       nevstoupí, účetní ji potvrdí (žádná legitimní platba nezůstane tiše nespárovaná).
     *
     * F3 (audit 2026-07): záloha splatná v dalším zdaňovacím období se sem nedostane,
     * {@see matchPayments()} předává jen předpisy splatné v párovaném období.
     *
     * PÁROVÁNÍ DLE ÚČTU FÚ (2026-07): je-li `$expectedTaxPrefix` zadané (druh `tax`) a
     * kandidát MÁ evidovaný protiúčet (`counterparty_account`), musí jeho PŘEDČÍSLÍ sedět
     * na očekávaný typ daně (7704 DPPO / 721 DPFO) — jinak jde o jinou daň (DPH, srážková,
     * závislá činnost) nebo cizí protistranu se stejným VS = DIČ a kandidát se VYLOUČÍ. Když
     * protiúčet chybí (starší import), předčíslí se nekontroluje a platí původní ochrany.
     *
     * @param list<array<string,mixed>> $candidates
     * @param array<int,bool> $usedTxIds
     * @param string|null $expectedTaxPrefix očekávané předčíslí účtu FÚ (jen druh `tax`)
     * @param array<int,bool> $releasedTxIds platby se zrušeným spárováním, sedět musí na korunu
     * @return array{tx:array<string,mixed>,confidence:string,suggested:bool}|null
     */
    private function pickTransaction(array $candidates, array $usedTxIds, string $expectedVs, string $dueDate, float $expectedAmount, string $kind, ?string $expectedTaxPrefix = null, array $releasedTxIds = []): ?array
    {
        $due = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($dueDate, 0, 10));
        if ($due === false) {
            return null;
        }
        $beforeDays = $kind === 'tax' ? self::TAX_DUE_WINDOW_BEFORE_DAYS : self::DUE_WINDOW_BEFORE_DAYS;
        $afterDays = $kind === 'tax' ? self::TAX_DUE_WINDOW_AFTER_DAYS : self::DUE_WINDOW_AFTER_DAYS;
        $from = $due->modify('-' . $beforeDays . ' days');
        $to = $due->modify('+' . $afterDays . ' days');

        $bestExact = null;
        $bestExactDelta = PHP_INT_MAX;
        $bestAny = null;
        $bestAnyDelta = PHP_INT_MAX;

        foreach ($candidates as $tx) {
            if (!empty($usedTxIds[(int) $tx['id']])) {
                continue;
            }
            if ($tx['vs_key'] !== $expectedVs) {
                continue;
            }
            if (isset($releasedTxIds[(int) $tx['id']]) && abs(abs((float) $tx['amount']) - $expectedAmount) > self::AMOUNT_MATCH_TOLERANCE) {
                continue;
            }
            // Párování dle účtu FÚ: má-li platba evidovaný protiúčet, jeho předčíslí musí
            // odpovídat očekávanému typu daně z příjmů (7704/721). Jiná daň (705/7720/713)
            // nebo cizí protistrana se stejným VS = DIČ se tím vyloučí.
            if ($expectedTaxPrefix !== null) {
                $cpAccount = trim((string) ($tx['counterparty_account'] ?? ''));
                if ($cpAccount !== '' && AccountNumberNormalizer::czechAccountPrefix($cpAccount) !== $expectedTaxPrefix) {
                    continue;
                }
            }
            $posted = \DateTimeImmutable::createFromFormat('!Y-m-d', substr((string) $tx['posted_at'], 0, 10));
            if ($posted === false || $posted < $from || $posted > $to) {
                continue;
            }
            $delta = abs($posted->getTimestamp() - $due->getTimestamp());
            if ($delta < $bestAnyDelta) {
                $bestAnyDelta = $delta;
                $bestAny = $tx;
            }
            if ($this->amountMatches((float) $tx['amount'], $expectedAmount, $kind) && $delta < $bestExactDelta) {
                $bestExactDelta = $delta;
                $bestExact = $tx;
            }
        }

        if ($bestExact !== null) {
            return ['tx' => $bestExact, 'confidence' => 'exact', 'suggested' => false];
        }
        if ($bestAny === null) {
            return null;
        }
        if ($kind === 'tax') {
            // Nesedící částka u daně → jen návrh, NEspárovat (předpis zůstává 'planned').
            return ['tx' => $bestAny, 'confidence' => 'uncertain', 'suggested' => true];
        }
        // Pojistné: spárovat, ale jako nejistou (mimo automatický součet).
        return ['tx' => $bestAny, 'confidence' => 'uncertain', 'suggested' => false];
    }

    /**
     * Sedí částka odchozí platby na předepsanou zálohu? Pojistné: koruna na korunu
     * ({@see AMOUNT_MATCH_TOLERANCE}) — přesná záloha je známá. Daň §38a: relativní
     * pásmo ({@see TAX_AMOUNT_MATCH_RATIO}) — predikce je jen odhad z jiného přiznání.
     */
    private function amountMatches(float $txAmount, float $expectedAmount, string $kind): bool
    {
        $paid = abs($txAmount);
        if ($kind === 'tax') {
            if ($expectedAmount <= 0.0) {
                return false;
            }
            return abs($paid - $expectedAmount) <= $expectedAmount * self::TAX_AMOUNT_MATCH_RATIO;
        }
        return abs($paid - $expectedAmount) <= self::AMOUNT_MATCH_TOLERANCE;
    }

    /**
     * Odchozí bankovní pohyby (amount < 0) s VS patřící účtům supplera pro dané období
     * (+ tři měsíce po něm, mj. kvůli prosincové zdravotní záloze splatné 8. 1.).
     *
     * @param array{0:string,1:string} $period
     * @return list<array<string,mixed>> každý s klíčem vs_key (kanonický VS)
     */
    private function outgoingCandidates(int $supplierId, array $period): array
    {
        $accounts = $this->supplierAccounts($supplierId);
        if ($accounts === []) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT bt.id, bt.amount, bt.variable_symbol, bt.posted_at, bt.counterparty_account,
                    bs.account_number AS stmt_account, bs.bank_code AS stmt_bank
               FROM bank_transactions bt
               JOIN bank_statements bs ON bs.id = bt.statement_id
              WHERE bt.amount < 0
                AND bt.variable_symbol IS NOT NULL AND bt.variable_symbol <> ''
                AND bt.posted_at BETWEEN ? AND ?"
        );
        $stmt->execute([$period[0], (new \DateTimeImmutable($period[1]))->modify('+1 day +3 months -1 day')->format('Y-m-d')]);

        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (!$this->accountBelongsToSupplier($accounts, (string) ($row['stmt_account'] ?? ''), (string) ($row['stmt_bank'] ?? ''))) {
                continue;
            }
            $row['vs_key'] = VariableSymbolNormalizer::forMatching((string) $row['variable_symbol']);
            $out[] = $row;
        }
        return $out;
    }

    /**
     * @param list<array{account_number:?string,iban:?string,bank_code:?string}> $accounts
     */
    private function accountBelongsToSupplier(array $accounts, string $stmtAccount, string $stmtBank): bool
    {
        if ($stmtAccount === '') {
            return false;
        }
        foreach ($accounts as $acc) {
            $iban = $acc['iban'] !== null && $acc['iban'] !== '' ? $acc['iban'] : null;
            if ($stmtBank !== '') {
                $candBank = (string) ($acc['bank_code'] ?? '');
                if ($candBank === '' && $iban !== null) {
                    $candBank = (string) AccountNumberNormalizer::czechIbanBankCode($iban);
                }
                if ($candBank !== '' && $candBank !== $stmtBank) {
                    continue;
                }
            }
            if (AccountNumberNormalizer::matchesAny($stmtAccount, $acc['account_number'] ?? null, $iban)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return list<array{account_number:?string,iban:?string,bank_code:?string}>
     */
    private function supplierAccounts(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT account_number, iban, bank_code FROM currencies
              WHERE supplier_id = ? AND (account_number IS NOT NULL OR iban IS NOT NULL)'
        );
        $stmt->execute([$supplierId]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $out[] = [
                'account_number' => $r['account_number'] === null ? null : (string) $r['account_number'],
                'iban' => $r['iban'] === null ? null : (string) $r['iban'],
                'bank_code' => $r['bank_code'] === null ? null : (string) $r['bank_code'],
            ];
        }
        return $out;
    }

    /**
     * Očekávané VS pro párování: daň = kmenová část DIČ, sociální = VS ČSSZ (vsdp),
     * zdravotní = číslo pojištěnce ZP. Kanonizováno stejně jako VS bankovní transakce.
     *
     * @return array{tax_vs:?string,social_vs:?string,health_vs:?string}
     */
    private function supplierPaymentIdentifiers(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT dic, cssz_vsdp, health_insurance_number FROM supplier WHERE id = ?'
        );
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        return [
            'tax_vs' => $this->vsKey((string) ($row['dic'] ?? '')),
            'social_vs' => $this->vsKey((string) ($row['cssz_vsdp'] ?? '')),
            'health_vs' => $this->vsKey((string) ($row['health_insurance_number'] ?? '')),
        ];
    }

    private function vsKey(string $raw): ?string
    {
        $key = VariableSymbolNormalizer::forMatching($raw);
        return $key === '' ? null : $key;
    }

    /**
     * Předpisy pro rok $periodYear (per FE), s odvozeným příznakem po splatnosti.
     *
     * @return list<array<string,mixed>>
     */
    public function listForYear(int $supplierId, int $periodYear, ?string $type = null): array
    {
        return array_map([$this, 'withOverdue'], $this->schedules->listForYear($supplierId, $periodYear, $type));
    }

    /**
     * Předpisy NAPŘÍČ ROKY pro typ (globální tabulka předpisu placení záloh, #46), se stavem
     * po splatnosti. @return list<array<string,mixed>>
     */
    public function listAllYears(int $supplierId, string $type): array
    {
        return array_map([$this, 'withOverdue'], $this->schedules->listAllForType($supplierId, $type));
    }

    /** Roky, pro které existují předpisy daného typu. @return list<int> */
    public function scheduleYears(int $supplierId, string $type): array
    {
        return $this->schedules->distinctPeriodYears($supplierId, $type);
    }

    /**
     * Nadcházející nezaplacené předpisy pro dashboard widget.
     *
     * @return list<array<string,mixed>>
     */
    public function upcoming(int $supplierId, int $limit = 12): array
    {
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        // Nadcházející = splatné dnes a dál; k tomu i čerstvě po splatnosti (30 dní zpět).
        $from = (new \DateTimeImmutable('today'))->modify('-30 days')->format('Y-m-d');
        return array_map([$this, 'withOverdue'], $this->schedules->upcoming($supplierId, $from, $limit));
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function withOverdue(array $row): array
    {
        $row['is_overdue'] = $row['status'] === 'planned' && $row['due_date'] < (new \DateTimeImmutable('today'))->format('Y-m-d');
        return $row;
    }

    // ── Override výše záloh dle rozhodnutí FÚ (§174 DŘ, #43) ────────────────────

    /**
     * Účinný override daně §38a pro rok (nebo null). @return array<string,mixed>|null
     */
    public function activeTaxOverride(int $supplierId, string $type, int $periodYear): ?array
    {
        return $this->overrides->activeForPeriod($supplierId, $type, 'tax', ...$this->paidAdvances->period($supplierId, $type, $periodYear));
    }

    /**
     * Uloží (nahradí) override výše záloh na daň §38a pro rok. Vrací uložený řádek.
     * @return array<string,mixed>
     */
    public function saveTaxOverride(
        int $supplierId,
        string $type,
        int $periodYear,
        string $effectiveFrom,
        float $amount,
        string $periodicity,
        ?string $note,
        string $source,
    ): array {
        $periodicity = in_array($periodicity, ['quarterly', 'semiannual', 'annual', 'none'], true) ? $periodicity : 'quarterly';
        $source = $source === 'manual' ? 'manual' : 'fu_decision';
        return $this->overrides->upsert(
            $supplierId, $type, 'tax', $periodYear, $effectiveFrom, $amount, $periodicity, $note, $source
        );
    }

    /** Smaže override daně §38a pro rok. @return int počet smazaných */
    public function deleteTaxOverride(int $supplierId, string $type, int $periodYear): int
    {
        return $this->overrides->deleteGroup($supplierId, $type, 'tax', $periodYear);
    }

    // ── Rozhodnutí FÚ s rozsahem OD-DO — id-based CRUD napříč roky (#46) ────────

    /** Všechna rozhodnutí FÚ o dani §38a napříč roky. @return list<array<string,mixed>> */
    public function listTaxOverrides(int $supplierId, string $type): array
    {
        return $this->overrides->listAll($supplierId, $type, 'tax');
    }

    /** Jedno rozhodnutí FÚ dle id (scoping na supplera). @return array<string,mixed>|null */
    public function findTaxOverride(int $supplierId, int $id): ?array
    {
        return $this->overrides->find($supplierId, $id);
    }

    /**
     * Založí nové rozhodnutí FÚ (§174) s rozsahem OD-DO. Validuje rozsah i překryv s
     * ostatními rozhodnutími téhož druhu (novější/užší se řeší zamezením překryvu). Vrací
     * uložený řádek. @return array<string,mixed>
     * @throws TaxReturnException při neplatném rozsahu / překryvu
     */
    public function createTaxOverride(
        int $supplierId,
        string $type,
        string $effectiveFrom,
        ?string $effectiveTo,
        float $amount,
        string $periodicity,
        ?string $note,
        string $source,
    ): array {
        $effectiveTo = $this->normalizeTo($effectiveTo);
        self::assertKnownChoices($periodicity, $source);
        $this->assertValidRange($effectiveFrom, $effectiveTo);
        $this->assertNoOverlap($supplierId, $type, $effectiveFrom, $effectiveTo, null);
        $periodYear = (int) substr($effectiveFrom, 0, 4);
        return $this->overrides->insert(
            $supplierId, $type, 'tax', $periodYear, $effectiveFrom, $effectiveTo, $amount, $periodicity, $note, $source
        );
    }

    /**
     * Upraví existující rozhodnutí FÚ. Stejná validace jako {@see createTaxOverride()},
     * překryv se počítá s VYNECHÁNÍM upravovaného id. @return array<string,mixed>
     * @throws TaxReturnException při neplatném rozsahu / překryvu / neznámém id
     */
    public function updateTaxOverride(
        int $supplierId,
        int $id,
        string $effectiveFrom,
        ?string $effectiveTo,
        float $amount,
        string $periodicity,
        ?string $note,
        string $source,
    ): array {
        $existing = $this->overrides->find($supplierId, $id);
        if ($existing === null) {
            throw new TaxReturnException('override_not_found', 'Rozhodnutí FÚ nebylo nalezeno.', 404);
        }
        $type = (string) $existing['taxpayer_type'];
        $effectiveTo = $this->normalizeTo($effectiveTo);
        self::assertKnownChoices($periodicity, $source);
        $this->assertValidRange($effectiveFrom, $effectiveTo);
        $this->assertNoOverlap($supplierId, $type, $effectiveFrom, $effectiveTo, $id);
        $periodYear = (int) substr($effectiveFrom, 0, 4);
        $updated = $this->overrides->updateById(
            $supplierId, $id, $periodYear, $effectiveFrom, $effectiveTo, $amount, $periodicity, $note, $source
        );
        if ($updated === null) {
            throw new TaxReturnException('override_not_found', 'Rozhodnutí FÚ nebylo nalezeno.', 404);
        }
        return $updated;
    }

    /** Smaže jedno rozhodnutí FÚ dle id (scoping na supplera). @return bool */
    public function deleteTaxOverrideById(int $supplierId, int $id): bool
    {
        return $this->overrides->deleteById($supplierId, $id);
    }

    /** @throws TaxReturnException u hodnoty, kterou číselník nezná */
    private static function assertKnownChoices(string $periodicity, string $source): void
    {
        $fields = [];
        if (!in_array($periodicity, ['quarterly', 'semiannual', 'annual', 'none'], true)) {
            $fields['periodicity'] = self::UNKNOWN_PERIODICITY;
        }
        if (!in_array($source, ['fu_decision', 'manual'], true)) {
            $fields['source'] = self::UNKNOWN_SOURCE;
        }
        if ($fields !== []) {
            throw new TaxReturnException('advance_decision_invalid', self::INVALID_CHOICES, 422, fields: $fields);
        }
    }

    private function normalizeTo(?string $effectiveTo): ?string
    {
        return $effectiveTo !== null && $effectiveTo !== '' ? $effectiveTo : null;
    }

    /** @throws TaxReturnException když je konec před začátkem */
    private function assertValidRange(string $effectiveFrom, ?string $effectiveTo): void
    {
        if ($effectiveFrom === '') {
            throw new TaxReturnException('invalid_range', 'Účinnost OD je povinná.', 422);
        }
        if ($effectiveTo !== null && $effectiveTo < $effectiveFrom) {
            throw new TaxReturnException('invalid_range', TaxReturnService::INVALID_ADVANCE_RANGE, 422,
                fields: ['effective_to' => 'Konec účinnosti (DO) nesmí být před začátkem (OD).']);
        }
    }

    /**
     * Zamezí překryvu rozsahů rozhodnutí téhož druhu (dvě rozhodnutí by řídila stejnou
     * splatnost — nejednoznačná výše zálohy). Půlotevřené konce (NULL = +∞) se počítají.
     * @throws TaxReturnException při překryvu
     */
    private function assertNoOverlap(int $supplierId, string $type, string $newFrom, ?string $newTo, ?int $excludeId): void
    {
        foreach ($this->overrides->listAll($supplierId, $type, 'tax') as $o) {
            if ($excludeId !== null && (int) $o['id'] === $excludeId) {
                continue;
            }
            $from = (string) ($o['effective_from'] ?? '');
            $to = isset($o['effective_to']) && $o['effective_to'] !== null ? (string) $o['effective_to'] : null;
            // Překryv [newFrom,newTo] × [from,to] (NULL = ±∞): newFrom <= to && from <= newTo.
            $startsBeforeOtherEnds = $to === null || $newFrom <= $to;
            $otherStartsBeforeNewEnds = $newTo === null || $from <= $newTo;
            if ($startsBeforeOtherEnds && $otherStartsBeforeNewEnds) {
                throw new TaxReturnException(
                    'override_overlap',
                    sprintf('Rozsah rozhodnutí se překrývá s již existujícím rozhodnutím (%s – %s).', $from, $to ?? '…'),
                    409,
                );
            }
        }
    }

    // ── Ruční úprava / potvrzení úhrad (#43 bod 3) ─────────────────────────────

    /** Ověří, že předpis patří supplerovi (a typu/roku). @return array<string,mixed>|null */
    public function findSchedule(int $supplierId, int $id): ?array
    {
        return $this->schedules->findById($supplierId, $id);
    }

    /** Ruční úprava předepsané výše NEzaplaceného předpisu. @return bool */
    public function updatePlannedAmount(int $supplierId, int $id, float $amount): bool
    {
        return $this->schedules->updatePlannedAmount($supplierId, $id, $amount);
    }

    /**
     * Ruční potvrzení úhrady předpisu (bez bankovní transakce). Není-li částka zadaná,
     * použije předepsanou; není-li datum, použije splatnost. @return bool
     */
    public function confirmPaidManual(int $supplierId, int $id, ?float $amount, ?string $paidOn): bool
    {
        $schedule = $this->schedules->findById($supplierId, $id);
        if ($schedule === null || $schedule['status'] !== 'planned') {
            return false;
        }
        $amount ??= (float) $schedule['amount'];
        $paidOn = $paidOn !== null && $paidOn !== '' ? $paidOn : (string) $schedule['due_date'];
        return $this->schedules->markPaidManual($supplierId, $id, $amount, $paidOn);
    }

    /** Potvrdí platbu spárovanou s nesouhlasící částkou ve skutečné výši. @return bool */
    public function confirmUncertain(int $supplierId, int $id): bool
    {
        return $this->schedules->confirmUncertain($supplierId, $id);
    }

    /** Hromadné „vše zaplaceno" pro rok/typ (volitelně druh). @return int počet potvrzených */
    public function confirmAllPaidManual(int $supplierId, string $type, int $periodYear, ?string $kind = null): int
    {
        return $this->schedules->markAllPlannedPaidManual($supplierId, $type, $periodYear, $kind);
    }

    /** Vrátí ručně potvrzený nebo s bankou spárovaný předpis do 'planned'. @return bool */
    public function unconfirmManual(int $supplierId, int $id): bool
    {
        return $this->schedules->resetToPlanned($supplierId, $id);
    }

    /**
     * Zaplacené zálohy započitatelné na daň období ({@see PaidTaxAdvances::totals()}).
     *
     * @return array{exact:array{tax:float,social:float,health:float},uncertain:array{tax:float,social:float,health:float},late:list<array<string,mixed>>,other_period:list<array<string,mixed>>,filing_deadline:string}
     */
    public function paidTotals(int $supplierId, string $type, int $periodYear): array
    {
        return $this->paidAdvances->totals($supplierId, $type, $periodYear);
    }
}
