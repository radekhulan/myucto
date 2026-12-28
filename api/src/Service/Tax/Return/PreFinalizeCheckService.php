<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use MyInvoice\Service\Accounting\AccountingPeriodStatus;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingModeRepository;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\Closing\ClosingSourceId;
use MyInvoice\Service\Accounting\FiscalPeriodKey;
use MyInvoice\Service\Accounting\Reports\FinancialStatementService;
use MyInvoice\Repository\TaxConstantsRepository;
use MyInvoice\Service\Tax\DpfoCalculator;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoCorrectionCheck;
use MyInvoice\Service\Tax\TaxFamilyIdentifierService;
use MyInvoice\Service\Tax\TaxOfficeCatalog;

/**
 * Předfinalizační kontrolní checklist přiznání k dani z příjmů („závěrková kontrola
 * účetní", Fáze E audit 2026-07, návrh E10). Vzor {@see \MyInvoice\Service\Accounting\Closing\ClosingService::buildChecks}
 * (D8 Měsíční kontrola) — každá kontrola má klíč, závažnost (info|warning|blocker),
 * příznak ok a proklikatelný `value`. Kalkulátor slepě věří deníku; tyto kontroly
 * odhalí nezaúčtované odpisy, dary mimo účet 543, rozjetý VH, neuzavřené období,
 * nedaňové účty s obratem a nepodaná DPH přiznání DŘÍV, než se přiznání zmrazí.
 *
 * Kontroly (dle povahy poplatníka — účtující vs. daňová evidence):
 *   1. period_status         — účetní období roku je uzavřené (closed/approved)
 *   2. depreciation_551       — obrat 551 = účetní odpisy karet majetku v knihách (BookedAccountingDepreciation)
 *   2a. draft_assets_551      — karty v konceptu nemají odpisy na 551 (DPPO, blokuje finalizaci)
 *   2b. accounting_decree_xml — jiná vyhláška než 500, XML s výkazy by se nevydalo (DPPO, blokuje finalizaci)
 *   2c. nonprofit_notes     — příloha účetní závěrky 504 není úplná ani nahraná, XML by se nevydalo (blokuje finalizaci)
 *   3. donations_543          — obrat 543 = zadané dary §20/8 (PO)
 *   4. vh_vs_statement        — VH z přiznání = VH z výsledovky (jiná cesta výpočtu)
 *   5. non_deductible_accounts — výčet nedaňových účtů s nenulovým obratem (drill-down)
 *   6. vat_returns_filed      — DPH přiznání za všechna období DPH zdaňovacího období podána (tax_submissions)
 *
 * Čistě read-only; žádná perzistence — snapshot ukládá {@see TaxReturnService::finalize}.
 */
final class PreFinalizeCheckService
{
    public const EPS = 0.5; // tolerance shody v Kč (haléřové rozdíly zaokrouhlení)

    /** Závažnost kontroly, která při nesplnění blokuje finalizaci. */
    public const BLOCKING = 'blocker';

    public function __construct(
        private readonly Connection $db,
        private readonly AccountingPeriodRepository $periods,
        private readonly FinancialStatementService $statements,
        private readonly TaxConstantsRepository $constants,
        // P-1 — jednotná kontrola nepodporovaných případů pro OBĚ přiznání. Dřív
        // existovala jen u DPFO, a to jen jako ruční volný text `unsupported_cases`
        // v roční uzávěrce daňové evidence; u DPPO nebyla vůbec.
        private readonly UnsupportedCaseDetector $unsupportedCases,
        private readonly NonprofitDppoCorrectionCheck $costCorrections,
    ) {}

    /**
     * @param array<string,mixed> $inputs ruční vstupy přiznání
     * @param array{result:array<string,mixed>,podklady:array<string,mixed>,warnings:list<string>} $computation
     * @return array{checks:list<array<string,mixed>>,summary:array{ok:int,warning:int,blocker:int,na:int},can_finalize:bool}
     */
    public function run(int $supplierId, int $year, string $type, array $inputs, array $computation): array
    {
        $podklady = $computation['podklady'];
        $isDoubleEntry = $type === 'po' || ($podklady['accounting_mode'] ?? '') === 'double_entry';
        $period = $this->periods->findByYear($supplierId, $year);
        $startsOn = $period !== null ? (string) $period['starts_on'] : sprintf('%04d-01-01', FiscalPeriodKey::year($year));
        $endsOn = $period !== null ? (string) $period['ends_on'] : sprintf('%04d-12-31', FiscalPeriodKey::year($year));
        if ($type === 'po') {
            $podklady['accounting_decree'] = (new AccountingDecreeService($this->db))->forDate($supplierId, $startsOn);
        }

        $checks = [];
        $checks[] = $this->checkPeriodStatus($period, $isDoubleEntry,
            $period === null && $type === 'po' && (new AccountingModeRepository($this->db))->forYear($supplierId, $year) === 'double_entry');
        // Bez účetního období jako dřív v kalendářním roce (hranice výše).
        $booked = $isDoubleEntry
            ? (new BookedAccountingDepreciation($this->db))->forPeriod($supplierId, $year, $startsOn, $endsOn)
            : null;
        $checks[] = $this->checkDepreciation551($supplierId, $startsOn, $endsOn, $isDoubleEntry, $booked);
        $checks[] = $this->checkDraftAssets551($type, $booked, ($podklady['accounting_decree'] ?? null) === '504');
        $checks[] = $this->checkDonations543($supplierId, $type, $inputs, $startsOn, $endsOn, $year);
        $checks[] = $this->checkVhVsStatement($supplierId, $type, $period, $podklady, $isDoubleEntry);
        $checks[] = $this->checkBalanceSheet($supplierId, $period, $podklady, $isDoubleEntry);
        if ($type === 'po' && !in_array($podklady['accounting_decree'], [TaxpayerTypeCodebook::SUPPORTED_DECREE, '504'], true)
            && $period !== null && $this->statementsAttachable($supplierId, (int) $period['id'])) {
            $checks[] = ['key' => 'accounting_decree_xml', 'severity' => self::BLOCKING, 'ok' => false,
                'value' => ['decree' => $podklady['accounting_decree']]];
        }
        $notes = $podklady['nonprofit_calculation']['entity_proof']['notes'] ?? null;
        if (is_array($notes)) {
            $missing = empty($inputs['statement_pdf']) ? count((array) ($notes['missing'] ?? [])) : 0;
            $checks[] = ['key' => 'nonprofit_notes', 'severity' => self::BLOCKING, 'ok' => $missing === 0,
                'value' => ['missing' => $missing, 'period_id' => $period === null ? null : (int) $period['id']]];
        }
        $checks[] = $this->checkClosingEntriesMisclassified($supplierId, $period, $isDoubleEntry);
        $checks[] = $this->checkNonDeductibleAccounts($supplierId, $startsOn, $endsOn, $isDoubleEntry);
        $stockTax = $isDoubleEntry && $this->db->hasTable('stock_tax_assessments')
            && \MyInvoice\Service\Stock\StockAccountingTaxSettings::hasAccess($this->db->pdo(), $supplierId);
        if ($stockTax) {
            $stockCosts = new NonDeductibleCostsService($this->db);
            $pending = $stockCosts->pendingStockAssessments($supplierId, $startsOn, $endsOn);
            if ($pending > 0 || \MyInvoice\Service\Stock\StockAccountingTaxSettings::enabledForDate($this->db->pdo(), $supplierId, $startsOn)) {
                $checks[] = ['key' => 'stock_tax_pending', 'severity' => 'warning', 'ok' => $pending === 0, 'value' => $pending];
            }
            $gifts = $stockCosts->stockGiftThresholdChanges($supplierId, $startsOn, $endsOn);
            if ($gifts > 0) {
                $checks[] = ['key' => 'stock_tax_gift_prior_period', 'severity' => 'warning', 'ok' => false, 'value' => $gifts];
            }
            $gifts = $stockCosts->stockGiftThresholdChanges($supplierId, $startsOn, $endsOn, false);
            if ($gifts > 0) {
                $checks[] = ['key' => 'stock_tax_gift_revaluation', 'severity' => 'warning', 'ok' => false, 'value' => $gifts];
            }
            $recoveries = $stockCosts->stockRecoveryPriorPeriodConflicts($supplierId, $startsOn, $endsOn);
            if ($recoveries > 0) {
                $checks[] = ['key' => 'stock_tax_recovery_prior_period', 'severity' => 'warning', 'ok' => false, 'value' => $recoveries];
            }
        }
        if ($stockTax && $this->db->hasTable('stock_dated_cost_breakdown')) {
            $stmt = $this->db->pdo()->prepare("SELECT COUNT(DISTINCT b.target_document_id)
                FROM stock_dated_cost_breakdown b
                JOIN stock_documents d ON d.supplier_id=b.supplier_id AND d.id=b.target_document_id
                JOIN stock_dated_cost_adjustments j ON j.supplier_id=b.supplier_id AND j.id=b.adjustment_id
                JOIN journal_entries e ON e.supplier_id=j.supplier_id AND e.id=j.journal_entry_id
                WHERE b.supplier_id=? AND b.kind='expense' AND b.entry_date BETWEEN ? AND ? AND d.doc_date<?
                    AND d.status='posted' AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
                    AND (d.origin='inventory' OR d.accounting_purpose IN ('shortage','damage','disposal','donation','normal_loss'))");
            $stmt->execute([$supplierId, $startsOn, $endsOn, $startsOn]);
            $pending = (int) $stmt->fetchColumn();
            $checks[] = ['key' => 'stock_tax_cost_prior_period', 'severity' => 'warning', 'ok' => $pending === 0, 'value' => $pending];
            $stmt = $this->db->pdo()->prepare("SELECT COUNT(*)
                FROM stock_dated_cost_adjustments j
                JOIN journal_entries e ON e.supplier_id=j.supplier_id AND e.id=j.journal_entry_id
                WHERE j.supplier_id=? AND j.entry_date BETWEEN ? AND ? AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
                    AND NOT EXISTS (SELECT 1 FROM stock_dated_cost_breakdown b WHERE b.supplier_id=j.supplier_id AND b.adjustment_id=j.id)
                    AND EXISTS (
                        SELECT 1 FROM journal_entry_lines l JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id
                        WHERE l.supplier_id=e.supplier_id AND l.entry_id=e.id AND a.account_type='expense'
                    )");
            $stmt->execute([$supplierId, $startsOn, $endsOn]);
            $unallocated = (int) $stmt->fetchColumn();
            $checks[] = ['key' => 'stock_tax_cost_unallocated', 'severity' => 'warning', 'ok' => $unallocated === 0, 'value' => $unallocated];
        }
        $checks[] = $this->checkVatReturnsFiled($supplierId, $startsOn, $endsOn);
        $checks[] = $this->checkExpenseModeTransition((array) ($computation['warnings'] ?? []));
        $checks[] = $this->checkLossAllocation($podklady);
        if (($podklady['invalid_inputs'] ?? []) !== []) {
            $checks[] = $this->checkInvalidInputs((array) $podklady['invalid_inputs']);
        }
        if ($type === 'po' && isset($podklady['nonprofit']['assessment']['id'])) {
            array_push($checks, ...$this->costCorrections->checks($supplierId, $podklady['nonprofit']));
        }
        if ($type === 'po') {
            $checks[] = $this->checkDeductionDeadline($supplierId, $startsOn, (array) ($computation['result']['deductions'] ?? []));
            $checks[] = $this->checkLegalForm($podklady);
            $checks[] = $this->checkCorporateSigner($supplierId);
        }
        array_push($checks, ...$this->unsupportedCaseChecks(
            $supplierId, $type, $podklady, (array) ($computation['result'] ?? []), $inputs
        ));
        if ($type === 'fo') {
            array_push($checks, ...$this->dpfoChecks($podklady, (array) ($computation['result'] ?? []), $year));
        }
        // Kód FÚ (`c_ufo_cil`) nese DPPDP9 i DPFDP7 a EPO neplatný kód odmítne u obou,
        // včetně DPPO neziskové organizace (504), která jde stejným přiznáním.
        $checks[] = $this->checkTaxOffice($supplierId);

        return self::outcome($checks);
    }

    /**
     * Kontroly, které se ukládají s finálním přiznáním: bez upozornění na opravy nákladů, ta jsou jen podklad k rozhodnutí
     * před finalizací.
     *
     * @param array{checks:list<array<string,mixed>>} $result výsledek {@see run()}
     * @return array{checks:list<array<string,mixed>>,summary:array{ok:int,warning:int,blocker:int,na:int},can_finalize:bool}
     */
    public static function stored(array $result): array
    {
        return self::outcome(array_values(array_filter($result['checks'], static fn (array $check): bool =>
            !in_array($check['key'], [NonprofitDppoCorrectionCheck::BLOCKED, NonprofitDppoCorrectionCheck::REVIEW], true))));
    }

    /**
     * @param list<array<string,mixed>> $checks
     * @return array{checks:list<array<string,mixed>>,summary:array{ok:int,warning:int,blocker:int,na:int},can_finalize:bool}
     */
    private static function outcome(array $checks): array
    {
        $summary = ['ok' => 0, 'warning' => 0, 'blocker' => 0, 'na' => 0];
        foreach ($checks as $c) {
            if (($c['severity'] ?? 'info') === 'info' && ($c['na'] ?? false)) {
                $summary['na']++;
            } elseif ($c['ok']) {
                $summary['ok']++;
            } elseif (($c['severity'] ?? '') === self::BLOCKING) {
                $summary['blocker']++;
            } else {
                $summary['warning']++;
            }
        }

        return [
            'checks' => $checks,
            'summary' => $summary,
            // Nesplněná kontrola se závažností blocker finalizaci blokuje ({@see TaxReturnService::finalize}).
            'can_finalize' => $summary['blocker'] === 0,
        ];
    }

    /**
     * P-1 — nepodporované/neúplné situace ({@see UnsupportedCaseDetector}) jako kontroly
     * checklistu. Nálezy zůstávají varováním a finalizace i export pokračují.
     * Ruční `unsupported_cases` z roční uzávěrky daňové evidence detektor slévá
     * do stejného seznamu, aby měla účetní
     * jeden soupis nálezů, ne dva.
     *
     * @param array<string,mixed> $podklady
     * @param array<string,mixed> $result
     * @param array<string,mixed> $inputs
     * @return list<array<string,mixed>>
     */
    private function unsupportedCaseChecks(int $supplierId, string $type, array $podklady, array $result, array $inputs): array
    {
        $checks = [];
        foreach ($this->unsupportedCases->detect($supplierId, $type, $podklady, $result, $inputs) as $finding) {
            $checks[] = [
                'key' => 'unsupported_' . $finding['key'],
                'severity' => $finding['severity'],
                'ok' => false,
                'overrideable' => false,
                'value' => [
                    'case' => $finding['key'],
                    'message' => $finding['message'],
                    'action' => $finding['action'],
                ],
            ];
        }

        return $checks;
    }

    /** @return list<array<string,mixed>> */
    private function dpfoChecks(array $podklady, array $result, int $year): array
    {
        $checks = [];
        // Nálezy podkladů se slučují podle druhu: jeden řádek kontroly s počtem, prvními
        // hláškami a zdroji pohybů (odkaz do peněžního deníku). Dřív vznikl řádek za každý
        // nezařazený pohyb — stovky stejných položek se shodným klíčem. Nedokončená
        // uzávěrka má vlastní kontrolu níže, proto se tu nezdvojuje.
        $grouped = [];
        foreach ((array) ($podklady['blocking_issues'] ?? []) as $issue) {
            if (!is_array($issue)) {
                continue;
            }
            $key = (string) ($issue['key'] ?? '') ?: 'dpfo_source';
            if ($key === 'tax_evidence_closing') {
                continue;
            }
            $grouped[$key] ??= ['message' => '', 'count' => 0, 'messages' => [], 'sources' => []];
            $message = (string) ($issue['message'] ?? 'Neúplný podklad DPFO.');
            $grouped[$key]['count']++;
            if ($grouped[$key]['message'] === '') {
                $grouped[$key]['message'] = $message;
            }
            if (count($grouped[$key]['messages']) < 5 && !in_array($message, $grouped[$key]['messages'], true)) {
                $grouped[$key]['messages'][] = $message;
            }
            $sourceId = (int) ($issue['source_id'] ?? 0);
            if ($sourceId > 0 && count($grouped[$key]['sources']) < 20) {
                $grouped[$key]['sources'][] = [
                    'source_type' => (string) ($issue['source_type'] ?? ''),
                    'source_id' => $sourceId,
                    'date' => (string) ($issue['date'] ?? ''),
                ];
            }
        }
        foreach ($grouped as $key => $value) {
            $checks[] = ['key' => $key, 'severity' => 'warning', 'ok' => false, 'overrideable' => false, 'value' => $value];
        }

        // Způsob uplatnění výdajů bez uloženého profilu roku — výpočet použil výchozí paušál.
        if (($podklady['accounting_mode'] ?? '') !== 'double_entry') {
            $checks[] = ['key' => 'dpfo_expense_mode', 'severity' => 'warning',
                'ok' => ($podklady['profile_saved'] ?? true) !== false, 'overrideable' => false,
                'value' => ['expense_mode' => $podklady['expense_mode'] ?? null, 'expense_rate' => $podklady['expense_rate'] ?? null]];
        }

        $profile = (array) ($podklady['profile'] ?? []);
        $children = (array) ($profile['children'] ?? []);
        $legacyChildren = (int) ($profile['children_count'] ?? 0);
        $childrenOk = $legacyChildren === 0 || $children !== [];
        // Dítě bez uplatněných měsíců je v tabulce č. 2 jen kvůli slevě na manžela/ku
        // (pokyny k tab. č. 2) — prohlášení o druhém rodiči se u něj nevyžaduje.
        foreach ($children as $child) {
            $claimsCredit = is_array($child) && (array) ($child['months'] ?? []) !== [];
            if (!is_array($child)
                || trim((string) ($child['first_name'] ?? '')) === ''
                || trim((string) ($child['last_name'] ?? '')) === ''
                || (!TaxFamilyIdentifierService::hasBirthNumber($child) && empty($child['birth_date']))
                || empty($child['shared_household_proved'])
                || ($claimsCredit && empty($child['other_parent_not_claimed_proved']))) {
                $childrenOk = false;
                break;
            }
        }
        $checks[] = ['key' => 'dpfo_children', 'severity' => 'warning', 'ok' => $childrenOk,
            'overrideable' => false, 'value' => ['count' => count($children)]];

        // Limit vlastního příjmu manžela/ky (§ 35ba odst. 1 písm. b) se bere z ročníkových
        // konstant, ne natvrdo. Admin ho v číselníku daňových konstant edituje
        // (TaxConstantsAction) a do fáze F2 to byl tichý no-op: kontrola porovnávala
        // s literálem 68000, takže úprava limitu neměla žádný efekt. Novelizace limitu by
        // se projevila až změnou kódu — a nikdo by nevěděl, že se neprojevila.
        $yearConstants = $this->constants->forYear($year);
        $spouseIncomeLimit = (float) ($yearConstants['spouse_income_limit'] ?? 68000);
        // Věk dítěte, do kterého sleva na manžela/ku náleží. Systém ho neověřuje z data
        // narození (profil nese jen potvrzení `child_under_three_proved`), ale vrací ho
        // ve výsledku kontroly, aby UI ukázalo hranici platnou PRO DANÝ ROK — jinak by
        // se v textu držela trojka i po případné novelizaci.
        $spouseChildMaxAge = (int) ($yearConstants['spouse_child_max_age'] ?? 3);

        $spouse = is_array($profile['spouse_claim'] ?? null) ? $profile['spouse_claim'] : null;
        $legacySpouse = !empty($profile['spouse_credit']);
        $spouseOk = !$legacySpouse || $spouse !== null;
        if ($spouse !== null) {
            $spouseOk = trim((string) ($spouse['first_name'] ?? '')) !== ''
                && trim((string) ($spouse['last_name'] ?? '')) !== ''
                && (TaxFamilyIdentifierService::hasBirthNumber($spouse) || !empty($spouse['birth_date']))
                && !empty($spouse['income_proved'])
                && !empty($spouse['shared_household_proved'])
                && !empty($spouse['child_under_three_proved'])
                && (float) ($spouse['own_income'] ?? PHP_INT_MAX) <= $spouseIncomeLimit;
        }
        $checks[] = ['key' => 'dpfo_spouse', 'severity' => 'warning', 'ok' => $spouseOk,
            'overrideable' => false, 'value' => [
                'claimed'        => $legacySpouse || $spouse !== null,
                'income_limit'   => $spouseIncomeLimit,
                'child_max_age'  => $spouseChildMaxAge,
            ]];

        $activities = (array) ($profile['activities'] ?? []);
        $activitiesOk = true;
        foreach ($activities as $activity) {
            $nace = preg_replace('/\D/', '', (string) ($activity['nace_code'] ?? ''));
            if ($nace === '' || strlen($nace) > 6 || trim((string) ($activity['name'] ?? '')) === '') {
                $activitiesOk = false;
                break;
            }
        }
        if ($activities === [] && (float) ($podklady['s7_income'] ?? 0) > 0) {
            $activitiesOk = false;
        }
        $checks[] = ['key' => 'dpfo_activities', 'severity' => 'warning', 'ok' => $activitiesOk,
            'overrideable' => false, 'value' => ['count' => count($activities)]];
        // § 7 odst. 7 ZDP — výdaje u všech činností stejně (blokuje: EPO má kritickou kontrolu).
        $modeConflict = DpfoCalculator::section7ExpenseModeConflict(
            array_values($activities),
            ($podklady['accounting_mode'] ?? '') === 'double_entry' || !array_key_exists('use_actual_expenses', $profile)
                ? null : !empty($profile['use_actual_expenses']),
        );
        $checks[] = ['key' => 'dpfo_expense_mode_mixed', 'severity' => self::BLOCKING, 'ok' => $modeConflict === null,
            'overrideable' => false, 'value' => $modeConflict === null ? null : ['message' => $modeConflict]];

        $closing = is_array($podklady['closing'] ?? null) ? $podklady['closing'] : null;
        $closingOk = !DpfoTaxEvidenceRule::declaresTaxEvidence((string) ($podklady['accounting_mode'] ?? ''), (string) ($podklady['expense_mode'] ?? ''))
            || ($closing !== null && ($closing['status'] ?? '') === 'final' && (array) ($closing['unsupported_cases'] ?? []) === []);
        $checks[] = ['key' => 'tax_evidence_closing', 'severity' => 'warning', 'ok' => $closingOk,
            'overrideable' => false, 'value' => $closing];

        $months = (array) ($profile['osvc_months'] ?? []);
        $monthsOk = (float) ($podklady['s7_income'] ?? 0) <= 0 || count($months) === 12;
        if ($monthsOk && $months !== []) {
            $seen = [];
            foreach ($months as $month) {
                if (!is_array($month)
                    || (int) ($month['month'] ?? 0) < 1
                    || (int) ($month['month'] ?? 0) > 12
                    || !in_array($month['activity_status'] ?? '', ['inactive', 'main', 'secondary'], true)
                ) {
                    $monthsOk = false;
                    break;
                }
                $seen[(int) $month['month']] = true;
            }
            $monthsOk = $monthsOk && count($seen) === 12;
        }
        $checks[] = ['key' => 'osvc_month_statuses', 'severity' => 'warning', 'ok' => $monthsOk,
            'overrideable' => false, 'value' => ['months' => count($months)]];

        return $checks;
    }

    /**
     * Uzávěrka původního systému převzatá jako ruční zápis (převod výsledkových účtů na
     * 710/702 se zdrojem `manual`): VH pro DPPO i výsledovka vylučují jen zápisy
     * `closing`, takže by VH vyšel 0 a obě cesty by se shodly. Zápis, který převádí
     * výsledkové účty, finalizaci blokuje; nápravu nabízí přeznačení na převzatou
     * uzávěrku ({@see \MyInvoice\Service\Accounting\Closing\MisclassifiedClosingEntries}).
     *
     * @param array<string,mixed>|null $period
     */
    private function checkClosingEntriesMisclassified(int $supplierId, ?array $period, bool $isDoubleEntry): array
    {
        $key = \MyInvoice\Service\Accounting\Closing\MisclassifiedClosingEntries::CHECK_KEY;
        if (!$isDoubleEntry || $period === null) {
            return ['key' => $key, 'severity' => 'info', 'ok' => true, 'na' => true, 'value' => null];
        }
        $check = (new \MyInvoice\Service\Accounting\Closing\MisclassifiedClosingEntries($this->db))->check($supplierId, $period);
        return [
            'key' => $key,
            'severity' => $check['blocking'] ? self::BLOCKING : 'warning',
            'ok' => $check['ok'],
            'overrideable' => false,
            'value' => $check['value'],
        ];
    }

    /**
     * Kód FÚ a územního pracoviště z Nastavení firmy proti číselníku EPO. Ukládání je
     * hlídá, starší nebo převzatá data ale mohou nést kód mzdových podání nebo pracoviště
     * jiného úřadu — EPO takové podání odmítne nebo vytkne.
     */
    private function checkTaxOffice(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT financial_office_code, workplace_code FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        $office = trim((string) ($row['financial_office_code'] ?? ''));
        $workplace = trim((string) ($row['workplace_code'] ?? ''));
        $problem = TaxOfficeCatalog::epoFilingProblem($office, $workplace);
        return ['key' => 'tax_office_code', 'severity' => 'warning', 'ok' => $problem === null, 'overrideable' => false,
            'value' => ['office' => $office, 'workplace' => $workplace, 'problem' => $problem]];
    }

    /**
     * Oprávněná osoba právnické osoby (jméno, příjmení, vztah k PO), která podání podepisuje.
     * Bez ní zkušební EPO 8. 12. 2026 přiznání odmítlo; pravidlo sdílí sestavení XML
     * ({@see \MyInvoice\Service\Report\EpoSupplierBlockBuilder::corporateSignerMissing()}).
     * Zastoupení se čte k dnešku jako u pracovního náhledu XML.
     */
    private function checkCorporateSigner(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT opr_jmeno, opr_prijmeni, opr_postaveni FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        $supplier = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        $representation = TaxRepresentationService::statusAt($this->db->pdo(), $supplierId, date('Y-m-d'));
        $missing = \MyInvoice\Service\Report\EpoSupplierBlockBuilder::corporateSignerMissing($supplier, $representation);

        return ['key' => 'corporate_signer', 'severity' => 'warning', 'ok' => !$missing, 'overrideable' => false, 'value' => null];
    }

    /**
     * Účetní období roku přiznání. DPPO bez účetního období (500 i 504) blokuje finalizaci bez možnosti
     * výjimky: přiznání by neslo nuly, které nejsou podložené daty (podklady DPPO hledají období stejně
     * podle roku, {@see DppoReturnDataProvider::gather()}). Jiný tvar období (první zkrácený rok, přechodné
     * období hospodářského roku) má vlastní účetní období svého roku a blokaci nespouští. Cesty z nálezu:
     * založit účetní období, nebo přiznání podané jinde převzít (FiledDppoImporter). DPFO s podvojným
     * účetnictvím dostane jen upozornění, daňová evidence období nevede. Stejnou podmínku vynucuje
     * finalizace ({@see TaxReturnService::finalize()} volá tuto kontrolu a odmítne každý blokující nález).
     *
     * @param array<string,mixed>|null $period
     * @param bool $corporateDoubleEntry DPPO firmy, která v roce přiznání vede podvojné účetnictví
     */
    private function checkPeriodStatus(?array $period, bool $isDoubleEntry, bool $corporateDoubleEntry): array
    {
        if ($period === null) {
            if ($corporateDoubleEntry) {
                return ['key' => 'period_status', 'severity' => self::BLOCKING, 'ok' => false, 'overrideable' => false,
                    'value' => ['status' => 'missing', 'filed_import' => true]];
            }
            return $isDoubleEntry
                ? ['key' => 'period_status', 'severity' => 'warning', 'ok' => false, 'value' => ['status' => 'missing']]
                : ['key' => 'period_status', 'severity' => 'info', 'ok' => true, 'na' => true, 'value' => ['status' => 'na']];
        }
        $status = (string) $period['status'];
        return [
            'key' => 'period_status',
            'severity' => 'warning',
            'ok' => AccountingPeriodStatus::isClosed($status),
            'value' => ['status' => $status, 'fiscal_year' => (int) $period['fiscal_year']],
        ];
    }

    /**
     * Obrat 551 proti účetním odpisům karet majetku, se kterými počítá rozdíl odpisů v přiznání
     * ({@see BookedAccountingDepreciation}). Upozorní i na kartu, jejíž rok je celý v převzatém
     * deníku a modul majetku ho zaúčtoval znovu (`duplicates`).
     *
     * @param array<string,mixed>|null $booked
     */
    private function checkDepreciation551(int $supplierId, string $startsOn, string $endsOn, bool $isDoubleEntry, ?array $booked): array
    {
        if (!$isDoubleEntry || $booked === null) {
            return ['key' => 'depreciation_551', 'severity' => 'info', 'ok' => true, 'na' => true, 'value' => null];
        }
        $turnover = $this->accountTurnover($supplierId, '551', $startsOn, $endsOn);
        $entries = (float) $booked['total'];
        $diff = round($turnover - $entries, 2);
        return [
            'key' => 'depreciation_551',
            'severity' => 'warning',
            'ok' => abs($diff) < self::EPS && $booked['duplicates'] === [],
            'value' => [
                'account' => '551', 'turnover' => $turnover, 'accounting_entries' => $entries, 'diff' => $diff,
                'duplicates' => $booked['duplicates'],
            ],
        ];
    }

    /**
     * Karty majetku v konceptu s účetními odpisy na 551 v deníku roku: náklad snižuje základ
     * daně, ale přiznání k němu nemá daňový odpis z karty (rozdíl odpisů je u konceptu
     * neutrální). Blokuje finalizaci DPPO, jen když jde o kladný odpis v zápisech převzatých
     * z jiného programu: tam je vazba podle inventárního čísla spolehlivá (převod tak číslo
     * dokladu zapisuje). Ruční zápis, který jen náhodou nese stejné číslo jako karta (krátká
     * čísla „1", „15"), záporný zůstatek (storno) i nezisková organizace dostanou varování.
     *
     * @param array<string,mixed>|null $booked
     */
    private function checkDraftAssets551(string $type, ?array $booked, bool $nonprofit): array
    {
        if ($type !== 'po' || $booked === null) {
            return ['key' => 'draft_assets_551', 'severity' => 'info', 'ok' => true, 'na' => true, 'value' => null];
        }
        $drafts = $booked['drafts'];
        $amount = round((float) $drafts['amount'], 2);
        $takenOver = round((float) ($drafts['taken_over'] ?? 0.0), 2);
        $blocking = !$nonprofit && $takenOver >= 0.005;
        return [
            'key' => 'draft_assets_551',
            'severity' => $blocking ? self::BLOCKING : 'warning',
            'ok' => abs($amount) < 0.005 && abs($takenOver) < 0.005,
            'value' => ['assets' => (int) $drafts['assets'], 'amount' => $amount, 'taken_over' => $takenOver],
        ];
    }

    /** @param array<string,mixed> $inputs */
    private function checkDonations543(int $supplierId, string $type, array $inputs, string $startsOn, string $endsOn, int $year): array
    {
        if ($type !== 'po') {
            return ['key' => 'donations_543', 'severity' => 'info', 'ok' => true, 'na' => true, 'value' => null];
        }
        $turnover = $this->accountTurnover($supplierId, '543', $startsOn, $endsOn);
        $donations = $this->donationsInput($inputs, (float) ($this->constants->forYear(TaxPeriodShape::constantsYear(['starts_on' => $startsOn, 'ends_on' => $endsOn], $year))['donation_min_po'] ?? 2000));
        $diff = round($turnover - $donations, 2);
        return [
            'key' => 'donations_543',
            'severity' => 'warning',
            'ok' => abs($diff) < self::EPS,
            'value' => ['account' => '543', 'turnover' => $turnover, 'donations_input' => $donations, 'diff' => $diff],
        ];
    }

    /**
     * VH z přiznání (Σ 6xx − Σ 5xx mimo 59x, přímý dotaz do deníku) proti VH z výsledovky
     * (FinancialStatementService — jiná cesta: mapování syntetik na řádky VZZ). Výsledovka
     * dává VH PO zdanění; přičteme zpět daň z příjmů (59x) → VH před zdaněním. Rozdíl =
     * chyba mapování osnovy nebo zápis mimo výsledkové účty → základ daně by byl špatně.
     *
     * @param array<string,mixed>|null $period
     * @param array<string,mixed> $podklady
     */
    private function checkVhVsStatement(int $supplierId, string $type, ?array $period, array $podklady, bool $isDoubleEntry): array
    {
        if ($type !== 'po' || !$isDoubleEntry || $period === null) {
            return ['key' => 'vh_vs_statement', 'severity' => 'info', 'ok' => true, 'na' => true, 'value' => null];
        }
        $returnVh = round((float) ($podklady['vh'] ?? 0), 2);
        try {
            $stmt = $this->statements->incomeStatement($supplierId, (int) $period['id'], (string) $period['ends_on'], 'auto');
            $profitAfterTax = round((float) ($stmt['checks']['profit_current'] ?? 0), 2);
            $tax59x = $this->accountTurnover($supplierId, '59', (string) $period['starts_on'], (string) $period['ends_on']);
            $statementVh = round($profitAfterTax + $tax59x, 2);
        } catch (\Throwable $e) {
            // Neúčtující a ne-PO poplatník odpadl výš; tady výsledovka selhala doopravdy.
            // Kontrola, která nic neověřila, nesmí svítit zeleně.
            error_log(sprintf('Kontrola vh_vs_statement (supplier %d) selhala: %s: %s', $supplierId, $e::class, $e->getMessage()));
            return ['key' => 'vh_vs_statement', 'severity' => 'warning', 'ok' => false, 'value' => ['reason' => 'check_failed']];
        }
        $diff = round($returnVh - $statementVh, 2);
        return [
            'key' => 'vh_vs_statement',
            'severity' => 'warning',
            'ok' => abs($diff) < self::EPS,
            'value' => ['return_vh' => $returnVh, 'statement_vh' => $statementVh, 'diff' => $diff],
        ];
    }

    private function checkBalanceSheet(int $supplierId, ?array $period, array $podklady, bool $isDoubleEntry): array
    {
        if (!$isDoubleEntry || $period === null || ($podklady['accounting_decree'] ?? null) === '504') {
            return ['key' => 'balance_sheet_balanced', 'severity' => 'info', 'ok' => true, 'na' => true, 'value' => null];
        }
        try {
            $sheet = $this->statements->balanceSheet($supplierId, (int) $period['id'], null, 'auto');
            $assets = round((float) $sheet['checks']['assets_net'], 2);
            $liabilities = round((float) $sheet['checks']['liabilities_total'], 2);
            $diff = round($assets - $liabilities, 2);
            $priorYear = null;
            $prevPeriod = abs($diff) < self::EPS ? null : $sheet['prev_period'];
            $priorProfit = 0.0;
            while ($prevPeriod !== null && $priorYear === null) {
                $prior = $this->statements->balanceSheet($supplierId, (int) $prevPeriod['id'], null, 'auto');
                $priorProfit += (float) ($prior['checks']['profit_current'] ?? 0.0);
                if (abs($diff - $priorProfit) < self::EPS) {
                    $priorYear = (int) $prevPeriod['fiscal_year'];
                }
                $prevPeriod = $prior['prev_period'] ?? null;
            }
        } catch (\Throwable $e) {
            error_log(sprintf('Kontrola balance_sheet_balanced (supplier %d) selhala: %s: %s', $supplierId, $e::class, $e->getMessage()));
            return ['key' => 'balance_sheet_balanced', 'severity' => 'warning', 'ok' => false, 'value' => ['reason' => 'check_failed']];
        }
        return [
            'key' => 'balance_sheet_balanced',
            'severity' => 'warning',
            'ok' => abs($diff) < self::EPS,
            'value' => [
                'period_id' => (int) $period['id'], 'as_of' => (string) $sheet['as_of'],
                'assets' => $assets, 'liabilities' => $liabilities, 'diff' => $diff, 'prior_year' => $priorYear,
            ],
        ];
    }

    /** Vyhlášku závěrky (`uv_vyhl`) nese jen XML s výkazy; bez nich se přiznání vydá u každé vyhlášky ({@see TaxReturnService} buildDppoAppendix). */
    private function statementsAttachable(int $supplierId, int $periodId): bool
    {
        try {
            $this->statements->balanceSheet($supplierId, $periodId, null, 'auto');
            $this->statements->incomeStatement($supplierId, $periodId, null, 'full');
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    private function checkNonDeductibleAccounts(int $supplierId, string $startsOn, string $endsOn, bool $isDoubleEntry): array
    {
        if (!$isDoubleEntry) {
            return ['key' => 'non_deductible_accounts', 'severity' => 'info', 'ok' => true, 'na' => true, 'value' => null];
        }
        $stmt = $this->db->pdo()->prepare(
            "WITH RECURSIVE " . JournalTaxOrigin::cte($supplierId) . " SELECT a.id AS account_id, a.account_code, a.name,
                    ROUND(SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END), 2) AS turnover
               FROM journal_entry_lines l
               JOIN journal_entries e   ON e.id = l.entry_id
               " . JournalTaxOrigin::join() . "
               " . \MyInvoice\Repository\AccountDefinitionRepository::journalJoin($supplierId) . "
              WHERE l.supplier_id = ? AND e.posted_at IS NOT NULL
                AND e.entry_date BETWEEN ? AND ?
                AND " . JournalTaxOrigin::includedSql() . "
                AND a.account_type = 'expense'
                AND a.account_code NOT LIKE '59%'
                AND a.tax_deductibility = 'non_deductible'
              GROUP BY a.id, a.account_code, a.name
             HAVING ABS(turnover) >= 0.005
              ORDER BY a.account_code"
        );
        $stmt->execute([$supplierId, $startsOn, $endsOn, ClosingSourceId::STOCK_SLOT_BASE]);
        $accounts = [];
        $total = 0.0;
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $turnover = round((float) $r['turnover'], 2);
            $total = round($total + $turnover, 2);
            $accounts[] = [
                'account_id' => (int) $r['account_id'],
                'account_code' => (string) $r['account_code'],
                'name' => (string) $r['name'],
                'turnover' => $turnover,
            ];
        }
        // Informativní výčet (drill-down) — vždy „ok", jen upozorní účetní na částky ř. 40.
        return [
            'key' => 'non_deductible_accounts',
            'severity' => 'info',
            'ok' => true,
            'value' => ['count' => count($accounts), 'total' => $total, 'accounts' => $accounts],
        ];
    }

    /**
     * Přiznání k DPH za všechna období DPH ve zdaňovacím období přiznání. Hospodářský rok
     * (např. 1. 9. 2025 až 31. 8. 2026) zasahuje do dvou kalendářních let, proto se období
     * DPH berou z rozsahu `$startsOn`..`$endsOn`, ne z kalendářního roku. Za podané se počítá
     * jen prokazatelně odevzdané přiznání (`submitted`/`accepted`), stejně jako
     * {@see \MyInvoice\Service\Vat\FiledVatPeriodLookup}; vygenerované XML podáním není.
     * Přiznání podaná mimo MyÚčto se zapisují v archivu podání
     * ({@see \MyInvoice\Service\Report\ExternalVatFilingService}), nález na to odkazuje přes `remedy`.
     */
    private function checkVatReturnsFiled(int $supplierId, string $startsOn, string $endsOn): array
    {
        // Plátcovství KDYKOLI BĚHEM finalizovaného období, ne živý flag ani jen poslední den —
        // firma odregistrovaná v průběhu roku musí mít přiznání za období do zrušení
        // registrace a check nesmí celý rok tiše přeskočit (nález review VH follow-up).
        $pdo = $this->db->pdo();
        $payerDuringYear = \MyInvoice\Service\Vat\VatStatusService::payerDuring($pdo, $supplierId, $startsOn, $endsOn);
        [, $vatPeriod] = $this->vatSettings($supplierId, $endsOn);
        if (!$payerDuringYear || $vatPeriod === null) {
            return ['key' => 'vat_returns_filed', 'severity' => 'info', 'ok' => true, 'na' => true, 'value' => ['status' => 'not_payer']];
        }
        $periodicity = $vatPeriod === 'monthly' ? 'monthly' : 'quarterly';

        // Očekávaná období jen ta, ve kterých firma byla plátcem aspoň jeden den —
        // registrace v průběhu roku nesmí vyžadovat přiznání za měsíce před ní.
        $expected = [];
        foreach (\MyInvoice\Service\Report\ExternalVatFilingService::periods($periodicity, substr($startsOn, 0, 7), substr($endsOn, 0, 7)) as $p) {
            if (\MyInvoice\Service\Vat\VatStatusService::payerDuring($pdo, $supplierId, max($p['from'], $startsOn), min($p['to'], $endsOn))) {
                $expected[self::vatPeriodKey($p['year'], $p['month'], $p['quarter'])] = $p;
            }
        }

        $years = array_values(array_unique(array_map(static fn (array $p): int => $p['year'], $expected)));
        $submittedKeys = [];
        if ($years !== []) {
            $stmt = $pdo->prepare(
                "SELECT DISTINCT period_year, period_month, period_quarter
                   FROM tax_submissions
                  WHERE supplier_id = ? AND form_code = 'dphdp3' AND status IN ('submitted', 'accepted')
                    AND period_year IN (" . implode(',', array_fill(0, count($years), '?')) . ')'
            );
            $stmt->execute([$supplierId, ...$years]);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $submittedKeys[self::vatPeriodKey(
                    (int) $r['period_year'],
                    $r['period_month'] !== null ? (int) $r['period_month'] : null,
                    $r['period_quarter'] !== null ? (int) $r['period_quarter'] : null,
                )] = true;
            }
        }
        $submitted = array_values(array_intersect(array_keys($expected), array_keys($submittedKeys)));
        $missing = array_values(array_diff(array_keys($expected), $submitted));
        sort($submitted);
        sort($missing);
        $value = [
            'frequency' => $vatPeriod,
            'expected' => count($expected),
            'submitted' => $submitted,
            'missing' => $missing,
        ];
        if ($missing !== []) {
            // Náprava: zapsat podání mimo MyÚčto za rozsah chybějících období (UI otevře
            // archiv podání s předvyplněným formulářem), nebo přiznání podat z MyÚčta.
            $value['remedy'] = [
                'action' => 'record_external_vat_filing',
                'periodicity' => $periodicity,
                'from' => substr($expected[$missing[0]]['from'], 0, 7),
                'to' => substr($expected[$missing[count($missing) - 1]]['from'], 0, 7),
            ];
        }

        return [
            'key' => 'vat_returns_filed',
            'severity' => 'warning',
            'ok' => $missing === [],
            'value' => $value,
        ];
    }

    /** Klíč období DPH „RRRR-MM" (měsíc) nebo „RRRR-Qn" (čtvrtletí), řadí se chronologicky. */
    private static function vatPeriodKey(int $year, ?int $month, ?int $quarter): string
    {
        return $month !== null ? sprintf('%04d-%02d', $year, $month) : sprintf('%04d-Q%d', $year, (int) $quarter);
    }

    /** @param list<string> $warnings */
    /**
     * Odečet daňové ztráty (ř. 230 DPPO, § 34) musí jít přiřadit k evidovaným ztrátám tak,
     * jak to při finalizaci udělá {@see TaxLossService::allocationPlan()}. Problém zjistí výpočet
     * přiznání stejnou funkcí ({@see TaxReturnService::compute()}); tady z něj je blokující
     * nález s cestou do evidence ztrát, aby `can_finalize` neslibovalo finalizaci, která skončí 409.
     *
     * @param array<string,mixed> $podklady
     * @return array<string,mixed>
     */
    private function checkLossAllocation(array $podklady): array
    {
        $problem = $podklady['loss_allocation_error'] ?? null;
        if (!is_array($problem)) {
            return ['key' => 'loss_allocation', 'severity' => 'info', 'ok' => true, 'na' => true, 'value' => null];
        }
        return [
            'key' => 'loss_allocation',
            'severity' => self::BLOCKING,
            'ok' => false,
            'value' => ['code' => (string) ($problem['code'] ?? ''), 'message' => (string) ($problem['message'] ?? '')],
        ];
    }

    /**
     * Uložené vstupy 504, které zneplatnila pozdější změna jinde ({@see \MyInvoice\Service\Tax\Nonprofit\NonprofitDppoInputProblems}).
     *
     * @param list<array<string,mixed>> $invalid
     * @return array<string,mixed>
     */
    private function checkInvalidInputs(array $invalid): array
    {
        $saved = \MyInvoice\I18n\ErrorCatalog::lookup('Uložená částka v Kč: ', \MyInvoice\I18n\Locale::current());
        return [
            'key' => 'invalid_inputs',
            'severity' => self::BLOCKING,
            'ok' => false,
            'value' => ['issues' => array_map(static fn (array $i): string => self::invalidInputSource($i) . $i['message']
                . ($i['amount'] === null || $i['limit'] !== null ? '' : ' ' . $saved . number_format((float) $i['amount'], 0, ',', ' ') . '.'), $invalid)],
        ];
    }

    /** Zápis nebo majetek, kterého se neplatná položka týká; bez něj by dvě úpravy téhož druhu nešly rozlišit. @param array<string,mixed> $item */
    public static function invalidInputSource(array $item): string
    {
        $source = (array) ($item['source'] ?? []);
        $date = ($source['date'] ?? null) === null ? null : (new \DateTimeImmutable((string) $source['date']))->format('j. n. Y');
        $label = implode(' · ', array_filter([$source['asset'] ?? null, $source['document'] ?? null, $date, $source['account'] ?? null]));
        if ($label === '' && in_array($item['kind'] ?? '', ['adjustment', 'documented_line'], true)) {
            // Zdrojový zápis už neexistuje: zbývá řádek přiznání a doložení, které uživatel zadal.
            $value = (array) $item['value'];
            $line = isset($value['line']) ? \MyInvoice\I18n\ErrorCatalog::lookup('Řádek přiznání: ', \MyInvoice\I18n\Locale::current()) . $value['line'] : null;
            $label = implode(' · ', array_filter([$line, $value['evidence'] ?? null]));
        }
        return $label === '' ? '' : $label . ': ';
    }

    /** Nároky z tabulky F po lhůtě § 34 odst. 4 ZDP ({@see DppoDeductionAppendix::expired}). */
    private function checkDeductionDeadline(int $supplierId, string $startsOn, array $deductions): array
    {
        if (empty($deductions['rnd_periods']) && empty($deductions['education_periods'])) {
            return ['key' => 'deduction_deadline', 'severity' => 'info', 'ok' => true, 'na' => true, 'value' => null];
        }
        $issues = DppoDeductionAppendix::expired($deductions, $startsOn, $this->periods->listForTenant($supplierId));
        return ['key' => 'deduction_deadline', 'severity' => self::BLOCKING, 'ok' => $issues === [], 'value' => ['issues' => $issues]];
    }

    /**
     * Právní forma firmy (kód ARES) chybí: DPPO podle ní pozná osobní společnost (ř. 201)
     * a obecně prospěšnou společnost (§ 34 odst. 3). Bez ní by se v.o.s. a k.s. zdanily jako
     * kapitálová společnost. Formulář odkáže do nastavení firmy.
     *
     * @param array<string,mixed> $podklady
     * @return array<string,mixed>
     */
    private function checkLegalForm(array $podklady): array
    {
        if (!array_key_exists('legal_form', $podklady)) {
            return ['key' => 'legal_form', 'severity' => 'info', 'ok' => true, 'na' => true, 'value' => null];
        }
        $legalForm = $podklady['legal_form'];
        return ['key' => 'legal_form', 'severity' => 'warning', 'ok' => is_string($legalForm) && $legalForm !== '', 'value' => ['legal_form' => $legalForm]];
    }

    private function checkExpenseModeTransition(array $warnings): array
    {
        foreach ($warnings as $warning) {
            if (str_starts_with($warning, 'BLOKUJÍCÍ KONTROLA §23 odst. 8 ZDP:')
                || str_starts_with($warning, 'VAROVÁNÍ §23 odst. 8 ZDP:')) {
                return [
                    'key' => 'expense_mode_transition_23_8',
                    'severity' => 'warning',
                    'ok' => false,
                    'value' => ['message' => str_replace('BLOKUJÍCÍ KONTROLA §23 odst. 8 ZDP:', 'VAROVÁNÍ §23 odst. 8 ZDP:', $warning)],
                ];
            }
        }
        return [
            'key' => 'expense_mode_transition_23_8',
            'severity' => 'info',
            'ok' => true,
            'na' => true,
            'value' => null,
        ];
    }

    // ── Pomocné dotazy ───────────────────────────────────────────────────────

    /** Obrat výdajového účtu (debit−credit) za období; prefix dle account_code LIKE. Vylučuje jen close_books zápis (skladové sloty §3.4 se počítají). */
    private function accountTurnover(int $supplierId, string $codePrefix, string $startsOn, string $endsOn): float
    {
        $stmt = $this->db->pdo()->prepare(
            "WITH RECURSIVE " . JournalTaxOrigin::cte($supplierId) . " SELECT COALESCE(SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END), 0)
               FROM journal_entry_lines l
               JOIN journal_entries e   ON e.id = l.entry_id
               " . JournalTaxOrigin::join() . "
               JOIN chart_of_accounts a ON a.id = l.account_id
              WHERE l.supplier_id = ? AND e.posted_at IS NOT NULL
                AND e.entry_date BETWEEN ? AND ?
                AND " . JournalTaxOrigin::includedSql() . "
                AND a.account_code LIKE ?"
        );
        $stmt->execute([$supplierId, $startsOn, $endsOn, ClosingSourceId::STOCK_SLOT_BASE, $codePrefix . '%']);
        return round((float) $stmt->fetchColumn(), 2);
    }

    /**
     * Úhrn darů zadaných do přiznání (§20/8): preferuje položkový vstup (donation_items,
     * jen položky ≥ 2 000 Kč — pod limitem odčitatelné nejsou), jinak agregát `donations`.
     *
     * @param array<string,mixed> $inputs
     */
    private function donationsInput(array $inputs, float $minimum): float
    {
        $items = $inputs['donation_items'] ?? null;
        if (is_array($items) && $items !== []) {
            $sum = 0.0;
            foreach ($items as $it) {
                if (!is_array($it)) {
                    continue;
                }
                $amount = round((float) ($it['amount'] ?? 0), 2);
                if ($amount >= $minimum) {
                    $sum = round($sum + $amount, 2);
                }
            }
            return $sum;
        }
        return max(0.0, round((float) ($inputs['donations'] ?? 0), 2));
    }

    /**
     * @param ?string $statusDate rozhodné datum plátcovství (EPIC VH-04) — s datem se
     *        is_vat_payer čte z historie přes VatStatusService, bez něj živá cache dneška.
     * @return array{0:bool,1:?string} [is_vat_payer, vat_period(monthly|quarterly|null)]
     */
    private function vatSettings(int $supplierId, ?string $statusDate = null): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT is_vat_payer, vat_period FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return [false, null];
        }
        $period = $row['vat_period'] !== null ? (string) $row['vat_period'] : null;
        $isPayer = $statusDate !== null
            ? \MyInvoice\Service\Vat\VatStatusService::payerAt($this->db->pdo(), $supplierId, $statusDate)
            : (bool) $row['is_vat_payer'];
        return [$isPayer, $period];
    }
}
