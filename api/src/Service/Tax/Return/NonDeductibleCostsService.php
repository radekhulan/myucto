<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Closing\ClosingSourceId;
use MyInvoice\Service\Stock\StockAccountingTaxSettings;
use MyInvoice\Service\Stock\Tax\StockTaxCostHistory;
use MyInvoice\Service\Stock\Tax\StockTaxGiftReview;

/**
 * Σ daňově neuznatelných nákladů (§25 ZDP) z deníku za období — jeden zdroj pravdy sdílený
 * {@see DppoReturnDataProvider} (§7 DPPO ř. 40) i {@see DpfoReturnDataProvider} (§7 DPFO,
 * Fáze E nález N1: FO s podvojným účetnictvím musí nedaňové náklady přičíst zpět k základu,
 * stejně jako PO — jinak podá systematicky podhodnocený §7 základ).
 *
 * Nedaňovost nese buď účet (`chart_of_accounts.tax_deductibility='non_deductible'` — 513,
 * 543, 545…), nebo hlavička přijaté faktury (`tax_deductible=0`). Jsou to dvě nezávislé
 * osy: starší nebo ručně účtovaná nedaňová služba může věcně zůstat na daňovém účtu 518,
 * ale pro DPFO/DPPO se přičte zpět. Podmínka je OR, takže nedaňový doklad na nedaňovém
 * účtu se nezapočítá dvakrát.
 *
 * Vylučuje JEN close_books zápis (source_id < STOCK_SLOT_BASE) a 59x (daň z příjmů je z VH
 * vyloučena, přidávat ji by ji do základu započetlo dvakrát); slotovaná skladová manka §3.4
 * na neuznatelném 549 (source_id >= STOCK_SLOT_BASE) se POČÍTAJÍ.
 */
final class NonDeductibleCostsService
{
    public function __construct(private readonly Connection $db) {}

    public static function predicate(): string
    {
        return "(a.account_code NOT LIKE '59%' AND (a.tax_deductibility = 'non_deductible' OR COALESCE(pi.tax_deductible, 1) = 0))";
    }

    public function sum(int $supplierId, string $startsOn, string $endsOn): float
    {
        return round(array_sum($this->byGroup($supplierId, $startsOn, $endsOn)), 2);
    }

    /**
     * Tytéž náklady podle účtových skupin účtové třídy 5, jak je chce tabulka A přílohy č. 1
     * II. oddílu DPPO; {@see sum()} je jejich součet, takže se ř. 40 a tabulka nemohou rozejít.
     *
     * @return array<string,float> účtová skupina (50, 51, …) → Kč
     */
    public function byGroup(int $supplierId, string $startsOn, string $endsOn): array
    {
        $stmt = $this->db->pdo()->prepare(
            "WITH RECURSIVE " . JournalTaxOrigin::cte($supplierId) . " SELECT SUBSTR(a.account_code, 1, 2) AS grp,
                    COALESCE(SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END), 0) AS c
               FROM journal_entry_lines l
               JOIN journal_entries e   ON e.id = l.entry_id
               " . JournalTaxOrigin::join() . "
               " . \MyInvoice\Repository\AccountDefinitionRepository::journalJoin($supplierId) . "
          LEFT JOIN purchase_invoices pi ON " . JournalTaxOrigin::sourceTypeSql() . " = 'purchase_invoice'
                                         AND pi.id = " . JournalTaxOrigin::sourceIdSql() . "
                                         AND pi.supplier_id = e.supplier_id
              WHERE l.supplier_id = ? AND e.posted_at IS NOT NULL
                AND e.entry_date BETWEEN ? AND ?
                AND " . JournalTaxOrigin::includedSql() . "
                AND a.account_type = 'expense'
                AND " . $this->excludeNormReclassification() . "
                AND " . self::predicate() . "
           GROUP BY SUBSTR(a.account_code, 1, 2)"
        );
        $stmt->execute([$supplierId, $startsOn, $endsOn, ClosingSourceId::STOCK_SLOT_BASE]);
        $groups = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $groups[(string) $row['grp']] = (float) $row['c'];
        }
        foreach ($this->stockAssessmentDifferenceByGroup($supplierId, $startsOn, $endsOn) as $group => $amount) {
            $groups[(string) $group] = ($groups[(string) $group] ?? 0.0) + $amount;
        }
        $groups = array_filter(array_map(static fn (float $amount): float => round($amount, 2), $groups), static fn (float $amount): bool => $amount !== 0.0);
        ksort($groups, SORT_STRING);
        return $groups;
    }

    public function stockRecoveryAdjustments(int $supplierId, string $startsOn, string $endsOn): array
    {
        if (!$this->db->hasTable('stock_tax_recoveries')) return [];
        $dated = $this->db->hasTable('stock_dated_cost_breakdown')
            ? StockTaxCostHistory::expenseAdjustmentSql('a.supplier_id', 'a.stock_document_id', 's.end_on') : '0';
        $limit = StockTaxCostHistory::recoveryLimitSql('a', $dated);
        $stmt = $this->db->pdo()->prepare("WITH scope AS (SELECT ? AS sid, CAST(? AS DATE) AS start_on, CAST(? AS DATE) AS end_on),
            approved AS (
                SELECT r.id,r.assessment_id,r.recovery_on,r.excluded_amount
                FROM scope s JOIN stock_tax_recoveries r ON r.supplier_id=s.sid AND r.recovery_on BETWEEN s.start_on AND s.end_on AND r.cancelled_at IS NULL
                JOIN journal_entries e ON e.id=r.journal_entry_id AND e.supplier_id=r.supplier_id AND e.entry_date=r.recovery_on
                WHERE e.posted_at IS NOT NULL AND e.reversed_by IS NULL
            ), balance AS (
                SELECT a.id,d.doc_number,$limit - COALESCE((SELECT SUM(r.excluded_amount) FROM stock_tax_recoveries r
                    JOIN journal_entries e ON e.id=r.journal_entry_id AND e.supplier_id=r.supplier_id AND e.entry_date=r.recovery_on
                    WHERE r.supplier_id=s.sid AND r.assessment_id=a.id AND r.recovery_on<s.start_on AND r.cancelled_at IS NULL
                        AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL),0) AS available
                FROM (SELECT DISTINCT assessment_id FROM approved) r CROSS JOIN scope s
                JOIN stock_tax_assessments a ON a.id=r.assessment_id AND a.supplier_id=s.sid AND a.cancelled_at IS NULL
                JOIN stock_documents d ON d.id=a.stock_document_id AND d.supplier_id=a.supplier_id AND d.status='posted' AND d.accounting_revision=a.accounting_revision
            ), amounts AS (
                SELECT r.id,b.doc_number,r.recovery_on,GREATEST(0,LEAST(r.excluded_amount,b.available - COALESCE(
                    SUM(r.excluded_amount) OVER (PARTITION BY r.assessment_id ORDER BY r.recovery_on,r.id
                        ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING),0))) AS excluded_amount
                FROM approved r JOIN balance b ON b.id=r.assessment_id
            ) SELECT doc_number,excluded_amount FROM amounts WHERE excluded_amount>0 ORDER BY recovery_on,id");
        $stmt->execute([$supplierId, $startsOn, $endsOn]);
        return array_map(static fn (array $row): array => [
            'line' => 140,
            'text' => sprintf('Náhrada za zásoby %s podle § 23 odst. 4 písm. e) ZDP', $row['doc_number']),
            'amount' => (float) $row['excluded_amount'],
        ], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    private static function stockIssuePredicate(): string
    {
        return "d.status='posted' AND d.doc_type='issue' AND d.journal_entry_id IS NOT NULL
            AND (d.origin='inventory' OR d.accounting_purpose IN ('shortage','damage','disposal','donation','normal_loss'))";
    }

    public function pendingStockAssessments(int $supplierId, string $startsOn, string $endsOn): int
    {
        $stmt = $this->db->pdo()->prepare("SELECT COUNT(*) FROM stock_documents d
            LEFT JOIN stock_tax_assessments a ON a.supplier_id=d.supplier_id AND a.active_document_id=d.id
                AND a.accounting_revision=d.accounting_revision
            WHERE d.supplier_id=? AND d.doc_date BETWEEN ? AND ? AND a.id IS NULL
                AND " . self::stockIssuePredicate() . ' AND ' . StockAccountingTaxSettings::appliesSql('d.supplier_id', 'd.doc_date'));
        $stmt->execute([$supplierId, $startsOn, $endsOn]);
        return (int) $stmt->fetchColumn();
    }

    public function stockGiftThresholdChanges(int $supplierId, string $startsOn, string $endsOn, bool $priorPeriod = true): int
    {
        if (!$this->db->hasTable('stock_dated_cost_breakdown')) return 0;
        $prior = StockTaxCostHistory::expenseAdjustmentSql('a.supplier_id', 'a.stock_document_id', 's.start_on - INTERVAL 1 DAY');
        $total = StockTaxCostHistory::expenseAdjustmentSql('a.supplier_id', 'a.stock_document_id', 's.end_on');
        $review = $this->giftReviewDecision('a', 's.end_on');
        $threshold = "500*JSON_VALUE(a.proof,'$.gift_count')";
        $basis = StockTaxGiftReview::thresholdBasisSql('a');
        $dateScope = $priorPeriod ? 'a.expense_on<s.start_on' : 'a.expense_on BETWEEN s.start_on AND s.end_on';
        $stmt = $this->db->pdo()->prepare(self::revaluedStockCte() . "
            SELECT COALESCE(SUM(CASE WHEN (($basis+$prior>$threshold) <> ($basis+$total>$threshold))
                AND $review IS NULL THEN 1 ELSE 0 END),0)
            FROM touched t CROSS JOIN scope s
            JOIN stock_tax_assessments a ON a.supplier_id=s.sid AND a.active_document_id=t.target_document_id
            JOIN stock_documents d ON d.supplier_id=a.supplier_id AND d.id=a.stock_document_id AND d.accounting_revision=a.accounting_revision
            WHERE $dateScope AND " . StockTaxGiftReview::eligibleSql('a') . " AND d.status='posted'");
        $stmt->execute([$supplierId, $startsOn, $endsOn]);
        return (int) $stmt->fetchColumn();
    }

    private function giftReviewDecision(string $alias, string $through): string
    {
        if (!$this->db->hasTable('stock_tax_gift_reviews')) return 'NULL';
        $total = StockTaxCostHistory::expenseAdjustmentSql("$alias.supplier_id", "$alias.stock_document_id", $through);
        return "(SELECT r.deductible FROM stock_tax_gift_reviews r
            WHERE r.supplier_id=$alias.supplier_id AND r.assessment_id=$alias.id AND r.revaluation_amount=$total
                AND r.revaluation_on=(SELECT b.entry_date FROM stock_dated_cost_breakdown b
                    JOIN stock_dated_cost_adjustments j ON j.supplier_id=b.supplier_id AND j.id=b.adjustment_id
                    JOIN journal_entries e ON e.supplier_id=j.supplier_id AND e.id=j.journal_entry_id
                    WHERE b.supplier_id=$alias.supplier_id AND b.target_document_id=$alias.stock_document_id AND b.kind='expense'
                        AND b.entry_date<=$through AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
                    GROUP BY b.entry_date HAVING SUM(b.amount)<>0 ORDER BY b.entry_date DESC LIMIT 1))";
    }

    private function excludeNormReclassification(): string
    {
        if (!$this->db->hasTable('stock_tax_norm_reclassifications')) return '1=1';
        return 'NOT EXISTS (SELECT 1 FROM stock_tax_norm_reclassifications r WHERE r.supplier_id=e.supplier_id AND r.journal_entry_id=e.id)';
    }

    public function stockRecoveryPriorPeriodConflicts(int $supplierId, string $startsOn, string $endsOn): int
    {
        if (!$this->db->hasTable('stock_dated_cost_breakdown') || !$this->db->hasTable('stock_tax_recoveries')) return 0;
        $prior = StockTaxCostHistory::expenseAdjustmentSql('a.supplier_id', 'a.stock_document_id', 's.start_on - INTERVAL 1 DAY');
        $total = StockTaxCostHistory::expenseAdjustmentSql('a.supplier_id', 'a.stock_document_id', 's.end_on');
        $before = StockTaxCostHistory::recoveryLimitSql('a', $prior);
        $after = StockTaxCostHistory::recoveryLimitSql('a', $total);
        $stmt = $this->db->pdo()->prepare(self::revaluedStockCte() . ", compared AS (
            SELECT $before AS limit_before, $after AS limit_after, SUM(r.excluded_amount) AS approved
            FROM touched t CROSS JOIN scope s
            JOIN stock_tax_assessments a ON a.supplier_id=s.sid AND a.active_document_id=t.target_document_id
            JOIN stock_documents d ON d.supplier_id=a.supplier_id AND d.id=a.stock_document_id AND d.accounting_revision=a.accounting_revision
            JOIN stock_tax_recoveries r ON r.supplier_id=a.supplier_id AND r.assessment_id=a.id AND r.cancelled_at IS NULL AND r.recovery_on<s.start_on
            JOIN journal_entries e ON e.id=r.journal_entry_id AND e.supplier_id=r.supplier_id AND e.entry_date=r.recovery_on
            WHERE d.status='posted' AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
            GROUP BY a.id,a.supplier_id,a.stock_document_id,a.book_cost,a.compensation_amount,s.start_on,s.end_on
        ) SELECT COALESCE(SUM(limit_after<LEAST(approved,limit_before)),0) FROM compared");
        $stmt->execute([$supplierId, $startsOn, $endsOn]);
        return (int) $stmt->fetchColumn();
    }

    private static function revaluedStockCte(): string
    {
        return "WITH scope AS (SELECT ? AS sid, CAST(? AS DATE) AS start_on, CAST(? AS DATE) AS end_on), touched AS (
            SELECT DISTINCT b.target_document_id FROM scope s
            JOIN stock_dated_cost_adjustments j ON j.supplier_id=s.sid AND j.entry_date BETWEEN s.start_on AND s.end_on
            JOIN journal_entries e ON e.supplier_id=j.supplier_id AND e.id=j.journal_entry_id
            JOIN stock_dated_cost_breakdown b ON b.supplier_id=j.supplier_id AND b.adjustment_id=j.id AND b.kind='expense'
            WHERE e.posted_at IS NOT NULL AND e.reversed_by IS NULL
        )";
    }

    private static function stockVatExpensePredicate(): string
    {
        return "(t.income_treatment='nondeductible' OR JSON_VALUE(t.proof,'$.vat_expense_deductible')=0)";
    }

    public function excludeStockAddbackSuggestions(): string
    {
        if (!$this->db->hasTable('stock_tax_assessments')) return '';
        $issue = self::handledStockIssuePredicate();
        return " AND " . $this->excludeNormReclassification() . " AND NOT EXISTS (
                SELECT 1 FROM stock_documents d
                WHERE e.source_type='stock' AND d.supplier_id=e.supplier_id AND d.id=e.source_id AND $issue
            ) AND NOT EXISTS (
                SELECT 1 FROM stock_accounting_adjustments x
                JOIN stock_documents d ON d.supplier_id=x.supplier_id AND d.id=x.document_id
                WHERE e.source_type='stock_adjustment' AND x.supplier_id=e.supplier_id AND x.id=e.source_id AND $issue
            ) AND NOT EXISTS (
                SELECT 1 FROM stock_tax_assessments t
                WHERE e.source_type='stock_tax_vat' AND t.supplier_id=e.supplier_id AND t.vat_journal_entry_id=e.id
                    AND t.cancelled_at IS NULL
            )";
    }

    public function stockAddbackSuggestionOffset(): string
    {
        if (!$this->db->hasTable('stock_tax_assessments') || !$this->db->hasTable('stock_dated_cost_breakdown')) return '0';
        $issue = self::handledStockIssuePredicate();
        return "CASE WHEN e.source_type='stock_adjustment' AND e.reversed_by IS NULL THEN COALESCE((
            SELECT SUM(b.amount) FROM stock_dated_cost_adjustments j
            JOIN stock_dated_cost_breakdown b ON b.supplier_id=j.supplier_id AND b.adjustment_id=j.id
            JOIN stock_documents d ON d.supplier_id=b.supplier_id AND d.id=b.target_document_id
            WHERE j.supplier_id=e.supplier_id AND j.journal_entry_id=e.id
                AND b.kind='expense' AND b.account_code=a.account_code AND $issue
        ),0) ELSE 0 END";
    }

    private static function handledStockIssuePredicate(): string
    {
        return self::stockIssuePredicate() . ' AND (' . StockAccountingTaxSettings::appliesSql('d.supplier_id', 'd.doc_date')
            . " OR EXISTS (SELECT 1 FROM stock_tax_assessments ta WHERE ta.supplier_id=d.supplier_id
                AND ta.active_document_id=d.id AND ta.accounting_revision=d.accounting_revision AND ta.cancelled_at IS NULL))";
    }

    public function stockAssessmentDifference(int $supplierId, string $startsOn, string $endsOn): float
    {
        return round(array_sum($this->stockAssessmentDifferenceByGroup($supplierId, $startsOn, $endsOn)), 2);
    }

    /**
     * Rozdíl daňového posouzení skladových výdejů proti účtům; doklad patří do skupiny svého nákladového účtu.
     *
     * @return array<int|string,float> účtová skupina → Kč
     */
    private function stockAssessmentDifferenceByGroup(int $supplierId, string $startsOn, string $endsOn): array
    {
        if (!$this->db->hasTable('stock_tax_assessments')) return [];
        $hasBreakdown = $this->db->hasTable('stock_dated_cost_breakdown');
        $dated = $hasBreakdown ? "
            UNION ALL
            SELECT b.target_document_id, e.entry_date, SUBSTR(b.account_code,1,2), b.amount,
                CASE WHEN a.tax_deductibility='non_deductible' AND a.account_code NOT LIKE '59%' THEN b.amount ELSE 0 END
            FROM scope s JOIN stock_dated_cost_adjustments j ON j.supplier_id=s.sid AND j.entry_date BETWEEN s.start_on AND s.end_on
            JOIN stock_dated_cost_breakdown b ON b.supplier_id=j.supplier_id AND b.adjustment_id=j.id AND b.kind='expense'
            JOIN journal_entries e ON e.supplier_id=j.supplier_id AND e.id=j.journal_entry_id
            JOIN journal_entry_lines l ON l.supplier_id=e.supplier_id AND l.entry_id=e.id
            " . \MyInvoice\Repository\AccountDefinitionRepository::journalJoin($supplierId) . "
            WHERE e.posted_at IS NOT NULL AND e.reversed_by IS NULL
                AND a.account_code=b.account_code AND a.account_type='expense' AND l.side=IF(b.amount<0,'credit','debit')
            GROUP BY b.id,b.target_document_id,e.entry_date,b.amount,a.tax_deductibility,a.account_code
        " : '';
        $priorDated = $hasBreakdown
            ? StockTaxCostHistory::expenseAdjustmentSql('s.sid', 'p.document_id', 's.start_on - INTERVAL 1 DAY') : '0';
        $prior = "(COALESCE(IF(t.expense_on<s.start_on,t.book_cost,0),0)+$priorDated)";
        $giftReview = $hasBreakdown ? $this->giftReviewDecision('t', 's.end_on') : 'NULL';
        $normBefore = $hasBreakdown
            ? StockTaxCostHistory::expenseAdjustmentSql('t.supplier_id', 't.stock_document_id', 's.start_on - INTERVAL 1 DAY', 'x.stock_item_id') : '0';
        $normAfter = $hasBreakdown
            ? StockTaxCostHistory::expenseAdjustmentSql('t.supplier_id', 't.stock_document_id', 's.end_on', 'x.stock_item_id') : '0';
        $normCosts = $this->db->hasTable('stock_tax_norm_allocations') ? "
            SELECT t.id AS assessment_id,
                SUM(ROUND((x.book_cost+$normAfter)*x.norm_qty/x.loss_qty,2)
                    - ROUND((IF(t.expense_on<s.start_on,x.book_cost,0)+$normBefore)*x.norm_qty/x.loss_qty,2)) AS deductible_cost
            FROM scope s JOIN per_document p
            JOIN stock_tax_assessments t ON t.supplier_id=s.sid AND t.active_document_id=p.document_id AND t.income_treatment='approved_norm'
            JOIN stock_tax_norm_allocations x ON x.supplier_id=s.sid AND x.assessment_id=t.id
            GROUP BY t.id" : 'SELECT NULL AS assessment_id,0 AS deductible_cost WHERE 1=0';
        $unassessed = StockAccountingTaxSettings::appliesSql('d.supplier_id', 'd.doc_date');
        $stmt = $this->db->pdo()->prepare("WITH scope AS (
            SELECT ? AS sid, CAST(? AS DATE) AS start_on, CAST(? AS DATE) AS end_on
        ), period_entries AS (
            SELECT d.id AS document_id, d.journal_entry_id
            FROM scope s JOIN stock_documents d ON d.supplier_id=s.sid AND d.doc_date BETWEEN s.start_on AND s.end_on
            WHERE " . self::stockIssuePredicate() . "
            UNION ALL
            SELECT x.document_id, x.journal_entry_id
            FROM scope s JOIN journal_entries e ON e.supplier_id=s.sid AND e.entry_date BETWEEN s.start_on AND s.end_on
            JOIN stock_accounting_adjustments x ON x.supplier_id=e.supplier_id AND x.journal_entry_id=e.id
            WHERE e.source_type='stock_adjustment'
        ), expense_parts AS (
            SELECT p.document_id, e.entry_date, MIN(SUBSTR(a.account_code,1,2)) AS account_group,
                SUM(IF(l.side='debit',l.signed_amount,-l.signed_amount)) AS amount,
                SUM(IF(a.tax_deductibility='non_deductible' AND a.account_code NOT LIKE '59%',IF(l.side='debit',l.signed_amount,-l.signed_amount),0)) AS already_counted
            FROM scope s JOIN period_entries p
            JOIN journal_entries e ON e.supplier_id=s.sid AND e.id=p.journal_entry_id
            JOIN journal_entry_lines l ON l.supplier_id=e.supplier_id AND l.entry_id=e.id
            " . \MyInvoice\Repository\AccountDefinitionRepository::journalJoin($supplierId) . "
            WHERE e.entry_date BETWEEN s.start_on AND s.end_on AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
                AND a.account_type='expense'
            GROUP BY p.document_id,e.entry_date
            $dated
        ), per_document AS (
            SELECT p.document_id,MIN(p.account_group) AS account_group,SUM(p.amount) AS amount,SUM(p.already_counted) AS already_counted
            FROM expense_parts p GROUP BY p.document_id
        ), allocated_norm_costs AS (
            $normCosts
        ), vat_expenses AS (
            SELECT SUBSTR(a.account_code,1,2) AS account_group, SUM(CASE WHEN " . self::stockVatExpensePredicate() . "
                    THEN IF(a.tax_deductibility='non_deductible',0,IF(l.side='debit',l.signed_amount,-l.signed_amount))
                    ELSE IF(a.tax_deductibility='non_deductible',-IF(l.side='debit',l.signed_amount,-l.signed_amount),0) END) AS difference
            FROM scope s JOIN stock_tax_assessments t ON t.supplier_id=s.sid AND t.vat_on BETWEEN s.start_on AND s.end_on
            JOIN journal_entries e ON e.supplier_id=t.supplier_id AND e.id=t.vat_journal_entry_id
            JOIN journal_entry_lines l ON l.supplier_id=e.supplier_id AND l.entry_id=e.id
            " . \MyInvoice\Repository\AccountDefinitionRepository::journalJoin($supplierId) . "
            WHERE t.cancelled_at IS NULL AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
                AND a.account_type='expense' AND a.account_code NOT LIKE '59%'
            GROUP BY SUBSTR(a.account_code,1,2)
        )
        SELECT p.account_group, COALESCE(SUM(
            CASE
                WHEN t.id IS NULL THEN IF($unassessed,p.amount,p.already_counted)
                WHEN " . StockTaxGiftReview::eligibleSql('t') . " AND $giftReview IS NOT NULL THEN IF($giftReview=1,0,p.amount)
                WHEN t.income_treatment='nondeductible' THEN p.amount
                WHEN t.income_treatment='compensated' THEN
                    GREATEST($prior+p.amount-t.compensation_amount,0) - GREATEST($prior-t.compensation_amount,0)
                WHEN nx.assessment_id IS NOT NULL THEN p.amount-nx.deductible_cost
                WHEN t.income_treatment='approved_norm' AND t.norm_qty < JSON_VALUE(t.proof,'$.loss_qty') THEN
                    p.amount - ROUND(($prior+p.amount)*t.norm_qty/JSON_VALUE(t.proof,'$.loss_qty'),2)
                        + ROUND($prior*t.norm_qty/JSON_VALUE(t.proof,'$.loss_qty'),2)
                WHEN t.income_treatment='promotional_gift' AND JSON_VALUE(t.proof,'$.gift_matches_book')=1
                    AND $prior+p.amount > 500*JSON_VALUE(t.proof,'$.gift_count') THEN p.amount
                ELSE 0
            END - p.already_counted
        ),0) AS difference
        FROM scope s JOIN per_document p
        JOIN stock_documents d ON d.supplier_id=s.sid AND d.id=p.document_id
        LEFT JOIN stock_tax_assessments t ON t.supplier_id=d.supplier_id AND t.active_document_id=d.id AND t.accounting_revision=d.accounting_revision
        LEFT JOIN allocated_norm_costs nx ON nx.assessment_id=t.id
        WHERE " . self::stockIssuePredicate() . "
        GROUP BY p.account_group
        UNION ALL SELECT account_group, difference FROM vat_expenses");
        $stmt->execute([$supplierId, $startsOn, $endsOn]);
        $groups = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $groups[(string) $row['account_group']] = ($groups[(string) $row['account_group']] ?? 0.0) + (float) $row['difference'];
        }
        return $groups;
    }

    /**
     * Rozpuštění účetních rezerv (554, finanční 574) a účetních opravných položek (559,
     * finanční 579) převyšující jejich tvorbu v období, po účtových skupinách. V {@see sum()} by čistý kreditní obrat snížil
     * ř. 40 DPPO, u rozpuštění rezervy nebo OP z minulých let i do záporu. Pokyny k DPPDP9
     * ale řádky 20 až 170 záporné nepřipouštějí a rozpuštění rezerv a OP, jejichž tvorba
     * nebyla daňovým nákladem, snižuje VH podle § 23 odst. 3 písm. c) bodu 3 ZDP na ř. 112.
     * Volající přičte vrácenou částku k ř. 40 ve stejné skupině a vykáže ji na ř. 112; základ
     * daně se nemění.
     *
     * @return array<string,float> účtová skupina (55, 57) → Kč
     */
    public function provisionReleasesByGroup(int $supplierId, string $startsOn, string $endsOn): array
    {
        $stmt = $this->db->pdo()->prepare(
            "WITH RECURSIVE " . JournalTaxOrigin::cte($supplierId) . " SELECT SUBSTR(a.account_code, 1, 3) AS grp,
                    COALESCE(SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END), 0) AS c
               FROM journal_entry_lines l
               JOIN journal_entries e   ON e.id = l.entry_id
               " . JournalTaxOrigin::join() . "
               " . \MyInvoice\Repository\AccountDefinitionRepository::journalJoin($supplierId) . "
          LEFT JOIN purchase_invoices pi ON " . JournalTaxOrigin::sourceTypeSql() . " = 'purchase_invoice'
                                         AND pi.id = " . JournalTaxOrigin::sourceIdSql() . "
                                         AND pi.supplier_id = e.supplier_id
              WHERE l.supplier_id = ? AND e.posted_at IS NOT NULL
                AND e.entry_date BETWEEN ? AND ?
                AND " . JournalTaxOrigin::includedSql() . "
                AND a.account_type = 'expense'
                AND (a.account_code LIKE '554%' OR a.account_code LIKE '559%'
                     OR a.account_code LIKE '574%' OR a.account_code LIKE '579%')
                AND " . self::predicate() . "
           GROUP BY SUBSTR(a.account_code, 1, 3)"
        );
        $stmt->execute([$supplierId, $startsOn, $endsOn, ClosingSourceId::STOCK_SLOT_BASE]);
        $releases = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $release = -round((float) $row['c'], 2);
            if ($release > 0.0) {
                $group = substr((string) $row['grp'], 0, 2);
                $releases[$group] = round(($releases[$group] ?? 0.0) + $release, 2);
            }
        }
        return $releases;
    }

    /** Úhrn {@see provisionReleasesByGroup()}. */
    public function provisionReleases(int $supplierId, string $startsOn, string $endsOn): float
    {
        return round(array_sum($this->provisionReleasesByGroup($supplierId, $startsOn, $endsOn)), 2);
    }
}
