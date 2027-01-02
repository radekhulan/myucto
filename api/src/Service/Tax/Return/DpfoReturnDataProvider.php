<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\TaxConstantsRepository;
use MyInvoice\Service\Accounting\Assets\DisposalResiduals;
use MyInvoice\Repository\AccountingModeRepository;
use MyInvoice\Repository\PayrollMonthlyRecordRepository;
use MyInvoice\Repository\TaxProfileRepository;
use MyInvoice\Service\Accounting\Closing\ClosingSourceId;
use MyInvoice\Service\Accounting\FiscalPeriodKey;
use MyInvoice\Service\Invoice\IssuedCzkAmounts;
use MyInvoice\Service\Payroll\Report\PayrollAnnualReportService;
use MyInvoice\Service\Tax\DpfoCalculator;
use MyInvoice\Service\TaxEvidence\CashJournalService;
use MyInvoice\Service\TaxEvidence\TransitionReportService;
use MyInvoice\Service\Vat\VatStatusService;

/**
 * Podklady §7 pro DPFO přiznání ({@see DpfoReturnCalculator}) — Epic DP (issue #18).
 *
 * §7 dílčí základ `s7_base` = příjmy − výdaje + úpravy § 23 z roční uzávěrky daňové
 * evidence, tj. konečný ř. 113 Přílohy 1 ({@see DpfoReturnCalculator::section7}). Zdroj příjmů:
 *   - režim tax_evidence → daňový příjem z peněžního deníku (CashJournalService, kasová
 *     báze: hotovostní tržby bez faktury i částečné úhrady, ne jen faktury status='paid')
 *     bez ohledu na to, zda se výdaje uplatňují paušálem nebo skutečné;
 *   - jinak → zaplacené faktury (TaxProfileRepository::annualIncome).
 * Výdaje:
 *   - skutečné + režim tax_evidence → z peněžního deníku (daňové výdaje dle data úhrady);
 *   - skutečné jinak → pole actual_expenses z profilu;
 *   - jinak → výdajový paušál % se stropem (DpfoCalculator::expenses).
 *
 * Osobní odpočty §15 a slevy zůstávají v tax_profiles (jeden zdroj s optimalizátorem).
 *
 * FO s podvojným účetnictvím (§23/2 ZDP, Fáze E nález N1): §7 z VH dostává STEJNÝ §25
 * addback nedaňových nákladů jako DPPO ({@see NonDeductibleCostsService}, jeden zdroj) a
 * podporuje ruční položky §23 (`manual_increase_items`/`manual_decrease_items`, tvar jako
 * u DPPO — {@see ManualItemsSum}) předané volitelně přes $inputs.
 */
final class DpfoReturnDataProvider
{
    public function __construct(
        private readonly Connection $db,
        private readonly TaxProfileRepository $profiles,
        private readonly TaxConstantsRepository $constants,
        private readonly CashJournalService $cashJournal,
        private readonly NonDeductibleCostsService $nonDeductibleCostsService,
        private readonly AccountingModeRepository $accountingModes,
        private readonly VatStatusService $vatStatus,
        // Mzdy pro `kc_dpfmz18` — obě agendy najednou, viz payrollGross().
        private readonly PayrollAnnualReportService $payrollReports,
        private readonly PayrollMonthlyRecordRepository $payrollRecords,
        private readonly PaidTaxAdvances $paidAdvances,
    ) {}

    /**
     * @param array<string,mixed> $inputs ruční vstupy přiznání (jen manual_increase_items/
     *   manual_decrease_items se použijí, a jen pro accounting_mode='double_entry')
     * @param 'actual'|'pausal'|null $expenseModeOverride způsob uplatnění výdajů místo
     *   volby v profilu; jen pro srovnání variant v odhadu daně, přiznání ho nepředává.
     *   Na podvojné účetnictví nemá vliv (výdaje jsou vždy náklady z VH).
     * @return array{
     *   profile: array<string,mixed>,
     *   s7_income: float, s7_expenses: float, s7_base: float,
     *   expense_mode: string, expense_rate: int,
     *   is_vat_payer: bool, accounting_mode: string,
     *   warnings: list<string>,
     *   bank_account: array{account_number:?string,bank_code:?string,bank_name:?string,iban:?string}|null
     * }
     */
    public function gather(int $supplierId, int $year, array $inputs = [], ?string $expenseModeOverride = null): array
    {
        $warnings = [];
        $blockingIssues = [];
        $c = $this->constants->forYear($year);
        // Plátcovství k 31. 12. zdaňovacího roku přiznání (ne živá cache „dneška") —
        // stejný princip jako accounting_mode, který má vlastní historii per rok.
        $isVatPayer = $this->vatStatus->isVatPayerAt($supplierId, sprintf('%04d-12-31', $year));
        $accountingMode = $this->accountingModes->forYear($supplierId, $year);

        $storedProfile = $this->profiles->find($supplierId, $year);
        $profile = $storedProfile ?? $this->defaultProfile($year);
        if ($storedProfile === null && $accountingMode !== 'double_entry') {
            // Bez uloženého daňového profilu roku počítá přiznání s výchozím paušálem —
            // u daňové evidence se skutečnými výdaji to dá úplně jinou daň, proto nahlas.
            $warnings[] = 'Daňový profil roku ' . FiscalPeriodKey::label($year) . ' není uložený — výpočet použil výchozí výdajový '
                . 'paušál ' . (int) ($profile['activity_rate'] ?? 60) . ' %. Zvolte způsob uplatnění výdajů '
                . 'a činnosti § 7 v přiznání (záložka Úpravy a profil) a profil uložte.';
        }
        $rate = (int) ($profile['activity_rate'] ?? 60);
        $profileActual = !empty($profile['use_actual_expenses']);
        $useActual = $expenseModeOverride !== null ? $expenseModeOverride === 'actual' : $profileActual;
        $previousProfile = $this->profiles->find($supplierId, $year - 1);
        if ($previousProfile !== null && !empty($previousProfile['use_actual_expenses']) !== $profileActual) {
            $warnings[] = $this->expenseModeTransitionWarning($supplierId, $year, $profileActual);
        }

        if (($profile['flat_tax_band'] ?? 'none') !== 'none') {
            $warnings[] = 'Firma je v paušálním režimu daně — pokud podmínky trvají, přiznání se nepodává (daň i pojistné jsou vypořádány paušální zálohou). Tato stránka slouží jen pro kontrolu.';
        }

        $income = $this->profiles->annualIncome($supplierId, $year, $isVatPayer);

        // FO s podvojným účetnictvím (§23 odst. 2 ZDP): §7 dílčí základ se odvozuje z VÝSLEDKU
        // HOSPODAŘENÍ deníku (výnosy 6xx − náklady 5xx mimo 59x), NE z kasové báze ani paušálu.
        $vhBased = false;
        $vhExpenses = 0.0;
        if ($accountingMode === 'double_entry') {
            $manualIncrease = ManualItemsSum::sum($inputs['manual_increase_items'] ?? []);
            $manualDecrease = ManualItemsSum::sum($inputs['manual_decrease_items'] ?? []);
            [$vhRevenues, $vhExpenses, $vhWarn] = $this->vhBase($supplierId, $year, $manualIncrease, $manualDecrease);
            $income = $vhRevenues;
            $vhBased = true;
            $warnings = array_merge($warnings, $vhWarn);
        }

        $cash = null;
        if ($accountingMode === 'tax_evidence') {
            $cash = $this->cashBase($supplierId, $year);
            if ($cash['income'] !== null) {
                $income = $cash['income'];
            }
            $warnings = array_merge($warnings, $cash['warnings']);
            $blockingIssues = array_merge($blockingIssues, $cash['blocking_issues']);
        }

        if ($vhBased) {
            // Účetnictví: výdaje = náklady z VH (skutečné), výdajový paušál se neuplatní.
            $expenseMode = 'actual';
            $expenses = $vhExpenses;
            $rate = 0;
        } elseif ($useActual) {
            $expenseMode = 'actual';
            if ($cash !== null && $cash['income'] !== null) {
                $expenses = $cash['expenses'];
            } else {
                $expenses = max(0.0, (float) ($profile['actual_expenses'] ?? 0));
            }
            $rate = 0;
        } else {
            $expenseMode = 'pausal';
            $expenses = DpfoCalculator::expenses($rate, false, 0.0, $income, $c);
        }

        $closing = $accountingMode === 'tax_evidence' ? $this->closing($supplierId, $year) : null;
        if (DpfoTaxEvidenceRule::declaresTaxEvidence($accountingMode, $expenseMode) && ($closing === null || $closing['status'] !== 'final')) {
            $blockingIssues[] = ['key' => 'tax_evidence_closing', 'message' => 'Roční uzávěrka daňové evidence není dokončená.'];
        }
        $increase = round((float) ($closing['adjustments']['increase'] ?? 0), 2);
        $stockRecoveryItems = $vhBased ? $this->nonDeductibleCostsService->stockRecoveryAdjustments($supplierId, sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year)) : [];
        $decrease = round((float) ($closing['adjustments']['decrease'] ?? 0) + ManualItemsSum::sum($stockRecoveryItems), 2);
        // Konečný dílčí základ § 7 (ř. 113) ze stejného výpočtu jako přiznání, včetně
        // činností na profilu. Přehledy ČSSZ a ZP ho berou odsud, takže nesmí vzniknout jinak.
        $base = DpfoReturnCalculator::section7([
            's7_income' => $income,
            's7_expenses' => $expenses,
            's7_increase' => $increase,
            's7_decrease' => $decrease,
            'activities' => (array) ($profile['activities'] ?? []),
        ], $c)['base'];

        [$payrollGross, $payrollWarning] = $this->payrollGross($supplierId, $year);
        if ($payrollWarning !== null) {
            $warnings[] = $payrollWarning;
        }
        array_push($warnings, ...$this->paidAdvances->warnings($supplierId, 'fo', $year));

        return [
            'year' => $year,
            'profile' => $profile,
            'profile_saved' => $storedProfile !== null,
            's7_income' => round($income, 2),
            's7_expenses' => round($expenses, 2),
            's7_base' => $base,
            'expense_mode' => $expenseMode,
            'expense_rate' => $rate,
            'is_vat_payer' => $isVatPayer,
            'accounting_mode' => $accountingMode,
            'activities' => (array) ($profile['activities'] ?? []),
            'closing' => $closing,
            's7_increase' => $increase,
            's7_decrease' => $decrease,
            // Položkový rozpis oddílu E Přílohy č. 1 (VetaC/VetaE) — ze stejných řádků,
            // ze kterých se sčítá $increase/$decrease výše, viz closing().
            's7_increase_items' => (array) (($closing['adjustment_items'] ?? [])['increase'] ?? []),
            's7_decrease_items' => [...(array) (($closing['adjustment_items'] ?? [])['decrease'] ?? []), ...$stockRecoveryItems],
            // Mzdy (Příloha 1, `kc_dpfmz18`) — toková veličina ze mzdové agendy, ne stav
            // k datu; null = agenda nic za rok nedává (nevyplňuje se a nevaruje se).
            'payroll_gross' => $payrollGross,
            'source_manifest' => (array) ($cash['source_manifest'] ?? []),
            // Rozpad skutečných výdajů daňové evidence (peněžní deník, potvrzené daňové
            // odpisy, zůstatkové ceny vyřazeného majetku); null mimo daňovou evidenci.
            'cash_expense_parts' => $cash['parts'] ?? null,
            'blocking_issues' => $blockingIssues,
            'warnings' => $warnings,
            'bank_account' => $this->bankAccount($supplierId),
        ];
    }

    /**
     * Výchozí CZK bankovní účet poplatníka (`currencies`, stejný zdroj jako platební
     * příkazy — {@see \MyInvoice\Repository\PaymentOrderRepository::payerAccounts}) —
     * jediný podklad, odkud VetaN (žádost o vrácení přeplatku) může vzít bankovní
     * spojení. Stejná tabulka jako u DPPO ({@see DppoReturnDataProvider::bankAccount})
     * — u OSVČ je `suppliers`/`currencies` řádek totéž „firemní" konto, které
     * fyzická osoba v praxi vede jako svůj jediný podnikatelský účet, takže použití
     * stejného zdroje je u FO věcně správné, ne jen pohodlné.
     *
     * @return array{account_number:?string,bank_code:?string,bank_name:?string,iban:?string}|null
     */
    private function bankAccount(int $supplierId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT account_number, bank_code, bank_name, iban
               FROM currencies
              WHERE supplier_id = ? AND code = 'CZK' AND is_active = 1
           ORDER BY is_default DESC, id
              LIMIT 1"
        );
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /**
     * §7 dílčí základ FO s podvojným účetnictvím z výsledku hospodaření deníku (§23/2 ZDP):
     * výnosy 6xx (Σ credit−debit) a náklady 5xx mimo 59x (Σ debit−credit) za kalendářní rok.
     * Vylučuje JEN close_books zápis (source_id < STOCK_SLOT_BASE); slotované skladové
     * zápisy §3.4 (501/504/549/648) do základu PATŘÍ a počítají se. Analogicky
     * {@see DppoReturnDataProvider::profitBeforeTax}, ale rozdělené na příjmy/výdaje pro §7.
     *
     * Fáze E nález N1: nedaňové náklady §25 (stejný zdroj jako DPPO ř. 40,
     * {@see NonDeductibleCostsService}) a ruční položky §23 (manual_increase/decrease_items,
     * stejně jako DPPO) se PŘIČTOU ZPĚT k výsledku, tj. odečtou z uznaných výdajů §7 —
     * jinak by FO s podvojným účetnictvím systematicky podhodnotila základ o každý nedaňový
     * náklad (513 reprezentace, 543 dary nad limit, 545 pokuty apod.).
     *
     * @return array{0:float,1:float,2:list<string>} [výnosy, uznané (daňové) výdaje, warnings]
     */
    private function vhBase(int $supplierId, int $year, float $manualIncrease = 0.0, float $manualDecrease = 0.0): array
    {
        $startsOn = sprintf('%04d-01-01', $year);
        $endsOn = sprintf('%04d-12-31', $year);
        $stmt = $this->db->pdo()->prepare(
            "WITH RECURSIVE " . JournalTaxOrigin::cte($supplierId) . " SELECT a.account_type,
                    COALESCE(SUM(CASE WHEN l.side = 'credit' THEN l.signed_amount ELSE -l.signed_amount END), 0) AS bal
               FROM journal_entry_lines l
               JOIN journal_entries e   ON e.id = l.entry_id
               " . JournalTaxOrigin::join() . "
               JOIN chart_of_accounts a ON a.id = l.account_id
              WHERE l.supplier_id = ? AND e.posted_at IS NOT NULL
                AND e.entry_date BETWEEN ? AND ?
                AND " . JournalTaxOrigin::includedSql() . "
                AND a.account_type IN ('revenue','expense')
                AND a.account_code NOT LIKE '59%'
              GROUP BY a.account_type"
        );
        $stmt->execute([$supplierId, $startsOn, $endsOn, ClosingSourceId::STOCK_SLOT_BASE]);

        $revenues = 0.0;
        $ledgerExpenses = 0.0;
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            // revenue: Σ(credit−debit) = kladný výnos; expense: Σ(credit−debit) je záporné → náklad = −bal.
            if ((string) $row['account_type'] === 'revenue') {
                $revenues = round((float) $row['bal'], 2);
            } else {
                $ledgerExpenses = round(-(float) $row['bal'], 2);
            }
        }

        $nonDeductible = $this->nonDeductibleCostsService->sum($supplierId, $startsOn, $endsOn);
        // Uznané (daňové) výdaje = účetní náklady MINUS nedaňové (§25) MINUS §23 manuální
        // zvýšení základu (= snížení výdajů) PLUS §23 manuální snížení základu (= zvýšení
        // výdajů) — zrcadlí DppoReturnCalculator ř. 40/62/162, jen promítnuté do výdajů §7
        // místo samostatných řádků formuláře DPFDP7 (Příloha 1 nemá ekvivalent ř. 40/62/162).
        // § 24 odst. 2 písm. w) platí i pro podíly v obchodním majetku FO — stejné pravidlo
        // jako DPPO ř. 40 ze stejného zdroje ({@see SecuritiesSaleCostLimit}). Týká se jen
        // podvojného účetnictví: v daňové evidenci 561/661 nejsou a prodej cenných papírů
        // mimo obchodní majetek je příjem podle § 10 (Příloha č. 2, výdaje se tam párují
        // s příjmem téhož druhu už ve výpočtu § 10), takže tam omezení deník nepotřebuje.
        $securitiesAddback = (new SecuritiesSaleCostLimit($this->db))->forPeriod($supplierId, $startsOn, $endsOn)['addback'];
        $expenses = max(0.0, round($ledgerExpenses - $nonDeductible - $securitiesAddback - $manualIncrease + $manualDecrease, 2));

        $warnings = [
            'Fyzická osoba s podvojným účetnictvím: dílčí základ §7 je odvozen z výsledku hospodaření '
            . 'deníku (výnosy − náklady, §23 odst. 2 ZDP), nikoli z kasové báze faktur.',
        ];
        // Rozpuštění účetních rezerv a OP (§ 23 odst. 3 písm. c) bod 3) je v součtu nedaňových
        // nákladů se záporným znaménkem: výdaje § 7 se o ně vrátí na skutečné daňové náklady,
        // takže je základ nezdaní. DPFO nemá řádky ř. 40/112 DPPO, záporný řádek tu nevzniká.
        $release = $this->nonDeductibleCostsService->provisionReleases($supplierId, $startsOn, $endsOn);
        $created = round($nonDeductible + $release, 2);
        if ($created > 0) {
            $warnings[] = 'Nedaňové náklady (§25 ZDP, ' . number_format($created, 0, ',', ' ')
                . ' Kč, dle příznaku „Daňová uznatelnost" na účtech) byly z výdajů §7 vyloučeny (přičteny zpět k základu).';
        }
        if ($release > 0) {
            $warnings[] = 'Rozpuštění účetních rezerv a opravných položek (' . number_format($release, 0, ',', ' ')
                . ' Kč), jejichž tvorba nebyla daňovým výdajem, základ §7 nezvyšuje (§ 23 odst. 3 písm. c) bod 3 ZDP).';
        }
        if ($securitiesAddback > 0) {
            $warnings[] = 'Nabývací cena prodaných podílů (561P) převyšuje příjmy z prodeje (661) o '
                . number_format($securitiesAddback, 0, ',', ' ') . ' Kč; převis je podle § 24 odst. 2 písm. w) ZDP '
                . 'nedaňový a byl z výdajů §7 vyloučen.';
        }
        if ($manualIncrease > 0 || $manualDecrease > 0) {
            $warnings[] = 'Ruční položky §23 promítnuty do §7: zvýšení základu '
                . number_format($manualIncrease, 0, ',', ' ') . ' Kč, snížení základu '
                . number_format($manualDecrease, 0, ',', ' ') . ' Kč.';
        }
        $warnings[] = 'Rozdíl účetních a daňových odpisů se v §7 automaticky nepromítá — ověřte a případně upravte ručně.';

        return [$revenues, $expenses, $warnings];
    }

    /** @return array{income:float|null,expenses:float,parts:array{cash_journal:float,confirmed_depreciation:float,disposal_residuals:float}|null,warnings:list<string>,blocking_issues:list<array<string,mixed>>,source_manifest:list<array<string,mixed>>} */
    private function cashBase(int $supplierId, int $year): array
    {
        try {
            $j = $this->cashJournal->build($supplierId, sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year), ['year' => $year]);
            $totals = (array) ($j['totals'] ?? []);
            $income = round((float) ($totals['prijem_danovy'] ?? 0), 2);
            $expenses = round((float) ($totals['vydaj_danovy'] ?? 0), 2);
            $cashExpenses = $expenses;
            $depreciation = $this->db->pdo()->prepare(
                "SELECT COALESCE(SUM(amount), 0) FROM depreciation_entries
                  WHERE supplier_id = ? AND fiscal_year = ? AND kind = 'tax' AND status = 'confirmed'"
            );
            $depreciation->execute([$supplierId, $year]);
            $confirmedDepreciation = round((float) $depreciation->fetchColumn(), 2);
            $expenses = round($expenses + $confirmedDepreciation, 2);
            $warn = [];
            $blocking = [];
            // Daňová zůstatková cena majetku prodaného nebo zlikvidovaného v roce je výdajem
            // § 24 odst. 2 písm. b) ZDP. Pořízení majetku peněžní deník z výdajů vyřazuje
            // (is_fixed_asset), takže se ZC uplatní jen tady a jen jednou.
            $residuals = (new DisposalResiduals($this->db))->forPeriod(
                $supplierId,
                sprintf('%04d-01-01', $year),
                sprintf('%04d-12-31', $year),
            );
            $residualExpense = 0.0;
            foreach ($residuals['rows'] as $row) {
                $deductibility = DisposalResiduals::deductibility($row['disposal_type']);
                if ($deductibility === 'full' && $row['tax_deductible_value'] !== null) {
                    $residualExpense += $row['tax_deductible_value'];
                } elseif ($deductibility === 'limited') {
                    $warn[] = 'Majetek ' . $row['inventory_number'] . ' vyřazený jako škoda: daňová zůstatková cena je výdajem jen '
                        . 'do výše náhrad, nebo při živelní pohromě či neznámém pachateli (§ 24 odst. 2 písm. l) ZDP). '
                        . 'Uznatelnou část zadejte v roční uzávěrce daňové evidence.';
                }
            }
            foreach ($residuals['warnings'] as $residualWarning) {
                $warn[] = $residualWarning;
            }
            if ($residualExpense > 0.0) {
                $expenses = round($expenses + $residualExpense, 2);
                $warn[] = 'Do výdajů § 7 je zahrnuta daňová zůstatková cena prodaného nebo zlikvidovaného majetku '
                    . number_format($residualExpense, 2, ',', ' ') . ' Kč (§ 24 odst. 2 písm. b) ZDP).';
            }
            if (!empty($j['warnings'])) {
                $warn[] = 'Peněžní deník obsahuje nezařazené/varovné pohyby — zkontrolujte daňovou evidenci před podáním.';
                foreach ((array) $j['warnings'] as $warning) {
                    if (is_array($warning) && !empty($warning['blocking'])) {
                        // Zdroj pohybu jde dál, aby předfinalizační kontrola mohla odkázat
                        // přímo na řádek peněžního deníku, kde se nález opraví.
                        $blocking[] = [
                            'key' => (string) ($warning['type'] ?? 'cash_journal'),
                            'message' => (string) ($warning['message'] ?? 'Blokující chyba peněžního deníku.'),
                            'source_type' => (string) ($warning['source_type'] ?? ''),
                            'source_id' => (int) ($warning['source_id'] ?? 0),
                            'date' => (string) ($warning['date'] ?? ''),
                        ];
                    }
                }
            }
            $expl = (array) (((array) ($j['checks'] ?? []))['explanations'] ?? []);
            $cashSales = round((float) ($expl['cash_sales_without_invoice'] ?? 0), 2);
            $partial = round((float) ($expl['partial_payments'] ?? 0), 2);
            $parts = [];
            if ($cashSales != 0.0) {
                $parts[] = 'hotovostní tržby bez faktury ' . number_format($cashSales, 2, ',', ' ') . ' Kč';
            }
            if ($partial != 0.0) {
                $parts[] = 'částečné úhrady faktur ' . number_format($partial, 2, ',', ' ') . ' Kč';
            }
            if ($parts !== []) {
                $warn[] = 'Do §7 příjmů byly z peněžního deníku (kasová báze) zahrnuty: ' . implode(', ', $parts) . '.';
            }
            $manifest = array_map(static fn (array $row): array => [
                'source_type' => (string) ($row['source_type'] ?? ''),
                'source_id' => (int) ($row['source_id'] ?? 0),
                'date' => (string) ($row['date'] ?? ''),
                'direction' => (string) ($row['direction'] ?? ''),
                'amount' => round((float) (($row['income'] ?? null) ?? ($row['expense'] ?? 0)), 2),
                'bucket' => (string) ($row['bucket'] ?? ''),
                'base' => round((float) ($row['base'] ?? 0), 2),
                'vat' => round((float) ($row['vat'] ?? 0), 2),
            ], (array) ($j['rows'] ?? []));
            return [
                'income' => $income,
                'expenses' => $expenses,
                'parts' => [
                    'cash_journal' => $cashExpenses,
                    'confirmed_depreciation' => $confirmedDepreciation,
                    'disposal_residuals' => round($residualExpense, 2),
                ],
                'warnings' => $warn,
                'blocking_issues' => $blocking,
                'source_manifest' => $manifest,
            ];
        } catch (\Throwable $e) {
            return [
                'income' => null,
                'expenses' => 0.0,
                'parts' => null,
                'warnings' => ['Pracovní náhled použil příjem ze zaplacených faktur, protože se peněžní deník nepodařilo načíst.'],
                'blocking_issues' => [['key' => 'cash_journal_error', 'message' => 'Peněžní deník se nepodařilo načíst: ' . $e->getMessage()]],
                'source_manifest' => [],
            ];
        }
    }

    /**
     * Údaj „Mzdy" Přílohy č. 1 (`kc_dpfmz18`): celkový objem zúčtovaných mezd za
     * zdaňovací období podle úředního popisu struktury DPFDP7 („Údaje o mzdách se
     * přebírají ze mzdové agendy … Uveďte celkový objem zúčtovaných mezd za zdaňovací
     * období."). Je to TOKOVÁ veličina, ne stav k datu — proto k němu neexistuje
     * protějšek `kc_z_dpfmz18` a nepatří do tabulky majetku a dluhů.
     *
     * Mzdy můžou v aplikaci běžet dvěma cestami a rok se mezi ně smí rozpůlit:
     * modul Mzdy (schválené revize běhů) a ruční mzdová rekapitulace v Účetnictví
     * (`payroll_monthly_records`). Dvojímu započtení brání rezervace období
     * ({@see \MyInvoice\Service\Payroll\PayrollPeriodOwnershipService}): měsíc převzatý
     * modulem se v rekapitulaci odloží (`retired_at`) a čtení ho vynechává. Součet
     * obou cest je proto úhrn roku, ne dvojnásobek.
     *
     * @return array{0:?float,1:?string} [úhrn v Kč nebo null, varování nebo null]
     */
    private function payrollGross(int $supplierId, int $year): array
    {
        $total = null;
        $warning = null;

        try {
            $report = $this->payrollReports->report($supplierId, $year);
            $grossMinor = $report['totals']['gross_minor'] ?? null;
            if ((int) ($report['totals']['approved_revision_count'] ?? 0) > 0) {
                if ($grossMinor === null) {
                    // Schválená revize existuje, ale úhrn z ní přečíst nejde. Odhadnout
                    // ho nelze a tiše poslat 0 už vůbec — údaj zůstane prázdný a účetní
                    // se to dozví (zásada „radši prázdný atribut a varování").
                    $warning = 'Mzdový modul má za rok schválené mzdové běhy, ale úhrn hrubých mezd z nich '
                        . 'nejde přečíst — údaj „Mzdy" v Příloze č. 1 (kc_dpfmz18) zůstane prázdný. '
                        . 'Doplňte ho ve formuláři přiznání ručně podle rekapitulace mezd.';
                } else {
                    $total = round((int) $grossMinor / 100, 2);
                }
            }
        } catch (\Throwable $e) {
            $warning = 'Úhrn hrubých mezd ze mzdového modulu se nepodařilo načíst ('
                . $e->getMessage() . ') — údaj „Mzdy" v Příloze č. 1 zůstane prázdný.';
        }

        try {
            $legacy = $this->payrollRecords->annualGross($supplierId, $year);
            if ($legacy !== null) {
                $total = round(($total ?? 0.0) + $legacy, 2);
            }
        } catch (\Throwable) {
            // Ruční rekapitulace nemusí být v instalaci vůbec použitá — nečteme z ní
            // nic povinného, takže selhání jen znamená „tahle cesta nic nedává".
        }

        return [$total, $warning];
    }

    /** @return array<string,mixed>|null */
    private function closing(int $supplierId, int $year): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, status, checklist, opening_balances, closing_balances, unsupported_cases,
                    source_snapshot, source_hash, row_version, finalized_at, finalized_by
               FROM tax_evidence_closings WHERE supplier_id = ? AND year = ?'
        );
        $stmt->execute([$supplierId, $year]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        // Položky, ne jen součty: oddíl E Přílohy č. 1 (VetaC/VetaE) chce ke každé úpravě
        // § 23 vlastní řádek s popisem. Dokud se sem četlo jen `SUM(amount) GROUP BY
        // direction`, jel stavěč XML v produkci VŽDY fallback větví „jeden souhrnný řádek
        // + varování", přestože položky v téhle tabulce jsou. Souhrn se dopočítává ze
        // stejných řádků, takže úhrn na ř. 105/106 a součet položek nemohou rozejít.
        $adjust = $this->db->pdo()->prepare(
            "SELECT direction, amount, description, evidence_ref, adjustment_on
               FROM tax_evidence_non_cash_adjustments
              WHERE supplier_id = ? AND closing_id = ?
              ORDER BY adjustment_on, id"
        );
        $adjust->execute([$supplierId, (int) $row['id']]);
        $sums = ['increase' => 0.0, 'decrease' => 0.0, 'neutral' => 0.0];
        $items = ['increase' => [], 'decrease' => [], 'neutral' => []];
        foreach ($adjust->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $adjustment) {
            $direction = (string) $adjustment['direction'];
            if (!array_key_exists($direction, $sums)) {
                continue;
            }
            $amount = round((float) $adjustment['amount'], 2);
            $sums[$direction] = round($sums[$direction] + $amount, 2);
            $items[$direction][] = [
                'amount' => $amount,
                'description' => (string) ($adjustment['description'] ?? ''),
                'evidence_ref' => (string) ($adjustment['evidence_ref'] ?? ''),
                'date' => (string) ($adjustment['adjustment_on'] ?? ''),
            ];
        }
        foreach (['checklist', 'opening_balances', 'closing_balances', 'unsupported_cases', 'source_snapshot'] as $key) {
            $decoded = json_decode((string) ($row[$key] ?? ''), true);
            $row[$key] = is_array($decoded) ? $decoded : [];
        }
        $row['id'] = (int) $row['id'];
        $row['row_version'] = (int) $row['row_version'];
        $row['adjustments'] = $sums;
        $row['adjustment_items'] = $items;
        return $row;
    }

    private function expenseModeTransitionWarning(int $supplierId, int $year, bool $useActual): string
    {
        $asOf = sprintf('%04d-12-31', $year - 1);
        $open = 'i.amount_to_pay - ' . TransitionReportService::receivedAsOfSql();
        $rate = "CASE WHEN c.code = 'CZK' THEN 1 ELSE COALESCE(i.exchange_rate, 1) END";
        $receivables = $this->db->pdo()->prepare(
            "SELECT COALESCE(SUM(" . IssuedCzkAmounts::allocationSql('i', 'i.open_amount', "i.open_amount * {$rate}") . "), 0)
               FROM (SELECT i.*, {$open} AS open_amount FROM invoices i
                      WHERE i.supplier_id = ? AND i.issue_date <= ?
                        AND i.invoice_type NOT IN ('proforma','tax_document','rent_calendar','advance_calendar')
                        AND i.status NOT IN ('draft','cancelled')) i
          LEFT JOIN currencies c ON c.id = i.currency_id
              WHERE i.invoice_type <> 'invoice' OR i.open_amount > 0"
        );
        $receivables->execute([...array_fill(0, substr_count($open, '?'), $asOf), $supplierId, $asOf]);
        $receivableTotal = round((float) $receivables->fetchColumn(), 2);

        $open = TransitionReportService::openPayableSql();
        $payables = $this->db->pdo()->prepare(
            "SELECT COALESCE(SUM({$open} * CASE WHEN cur.code = 'CZK' THEN 1 ELSE COALESCE(pi.exchange_rate, 1) END), 0)
               FROM purchase_invoices pi
          LEFT JOIN currencies cur ON cur.id = pi.currency_id
              WHERE pi.supplier_id = ? AND pi.issue_date <= ?
                AND pi.document_kind NOT IN ('advance', 'tax_document') AND pi.status NOT IN ('draft','cancelled')
                AND (pi.status <> 'paid' OR pi.paid_at IS NULL OR DATE(pi.paid_at) > ?)"
        );
        $payables->execute([...array_fill(0, substr_count($open, '?'), $asOf), $supplierId, $asOf, $asOf]);
        $payableTotal = round((float) $payables->fetchColumn(), 2);

        $direction = $useActual ? 'z výdajového paušálu na skutečné výdaje' : 'ze skutečných výdajů na výdajový paušál';
        return 'VAROVÁNÍ §23 odst. 8 ZDP: zjistili jsme přechod ' . $direction . '. '
            . 'K ' . $asOf . ' evidujeme otevřené pohledávky ' . number_format($receivableTotal, 2, ',', ' ')
            . ' Kč a závazky ' . number_format($payableTotal, 2, ',', ' ') . ' Kč. Před finalizací ověřte dodatečné '
            . 'přiznání předchozího roku, zásoby a další povinné úpravy základu; automatický výpočet není úplný.';
    }

    /** @return array<string,mixed> */
    private function defaultProfile(int $year): array
    {
        return [
            'year' => $year,
            'activity_rate' => 60,
            'use_actual_expenses' => false,
            'actual_expenses' => 0.0,
            'flat_tax_band' => 'none',
            'is_secondary' => false,
            'spouse_credit' => false,
            'children_count' => 0,
            'mortgage_interest' => 0.0,
            'mortgage_months' => 12,
            'pension_contrib' => 0.0,
            'life_insurance' => 0.0,
            'dip_contrib' => 0.0,
            'long_term_care' => 0.0,
            'disability_12_months' => 0,
            'disability_3_months' => 0,
            'ztpp_months' => 0,
            'eet_surcharge_months' => 0,
            'sales_evidence_credit' => false,
            'student_months' => 0,
            'donations' => 0.0,
            'activities' => [],
            'children' => [],
            'spouse_claim' => null,
            'osvc_months' => [],
            'sickness_insured' => false,
            'sickness_monthly_base' => null,
        ];
    }
}
