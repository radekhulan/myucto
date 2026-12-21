<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Closing\ClosingSourceId;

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
        $stmt = $this->db->pdo()->prepare(
            "WITH RECURSIVE " . JournalTaxOrigin::cte($supplierId) . " SELECT COALESCE(SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END), 0) AS c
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
                AND " . self::predicate()
        );
        $stmt->execute([$supplierId, $startsOn, $endsOn, ClosingSourceId::STOCK_SLOT_BASE]);
        return round((float) $stmt->fetchColumn() + $this->stockAssessmentDifference($supplierId, $startsOn, $endsOn), 2);
    }

    public function stockRecoveryAdjustments(int $supplierId, string $startsOn, string $endsOn): array
    {
        if (!$this->db->hasTable('stock_tax_recoveries')) return [];
        $stmt = $this->db->pdo()->prepare("SELECT r.id,d.doc_number,r.excluded_amount
            FROM stock_tax_recoveries r
            JOIN stock_tax_assessments a ON a.id=r.assessment_id AND a.supplier_id=r.supplier_id AND a.cancelled_at IS NULL
            JOIN stock_documents d ON d.id=a.stock_document_id AND d.supplier_id=a.supplier_id AND d.status='posted' AND d.accounting_revision=a.accounting_revision
            JOIN journal_entries e ON e.id=r.journal_entry_id AND e.supplier_id=r.supplier_id AND e.entry_date=r.recovery_on
            WHERE r.supplier_id=? AND r.recovery_on BETWEEN ? AND ? AND r.cancelled_at IS NULL
                AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
            ORDER BY r.recovery_on,r.id");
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

    private static function stockVatExpensePredicate(): string
    {
        return "(t.income_treatment='nondeductible' OR JSON_VALUE(t.proof,'$.vat_expense_deductible')=0)";
    }

    public function excludeStockAddbackSuggestions(?int $supplierId = null): string
    {
        if (!$this->db->hasTable('stock_tax_assessments')) return '';
        $issue = self::stockIssuePredicate();
        if ($supplierId !== null && !$this->stockTaxEnabled($supplierId)) {
            $issue .= " AND EXISTS (SELECT 1 FROM stock_tax_assessments ta WHERE ta.supplier_id=d.supplier_id
                AND ta.active_document_id=d.id AND ta.accounting_revision=d.accounting_revision AND ta.cancelled_at IS NULL)";
        }
        $dated = $this->db->hasTable('stock_dated_cost_breakdown') ? "
            AND NOT EXISTS (
                SELECT 1 FROM stock_dated_cost_adjustments j
                JOIN stock_dated_cost_breakdown b ON b.supplier_id=j.supplier_id AND b.adjustment_id=j.id
                JOIN stock_documents d ON d.supplier_id=b.supplier_id AND d.id=b.target_document_id
                WHERE e.source_type='stock_adjustment' AND j.supplier_id=e.supplier_id AND j.journal_entry_id=e.id
                    AND b.kind='expense' AND b.account_code=a.account_code AND $issue
            )" : '';
        return " AND NOT EXISTS (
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
            )$dated";
    }

    /**
     * Nedoložený úbytek bez posouzení se přičítá jen firmě s daňovým posouzením zásob. Bez něj
     * zůstávají skladové výdaje v ř. 40 jen podle daňové uznatelnosti účtu jako před zavedením A.
     */
    private function stockTaxEnabled(int $supplierId): bool
    {
        return \MyInvoice\Service\Stock\StockAccountingFeatures::enabled($this->db->pdo(), $supplierId, 'tax');
    }

    public function stockAssessmentDifference(int $supplierId, string $startsOn, string $endsOn): float
    {
        if (!$this->db->hasTable('stock_tax_assessments')) return 0.0;
        $hasBreakdown = $this->db->hasTable('stock_dated_cost_breakdown');
        $dated = $hasBreakdown ? "
            UNION ALL
            SELECT b.target_document_id, e.entry_date, b.amount,
                CASE WHEN a.tax_deductibility='non_deductible' AND a.account_code NOT LIKE '59%' THEN b.amount ELSE 0 END
            FROM scope s JOIN stock_dated_cost_breakdown b ON b.supplier_id=s.sid AND b.kind='expense' AND b.entry_date BETWEEN s.start_on AND s.end_on
            JOIN stock_dated_cost_adjustments j ON j.supplier_id=b.supplier_id AND j.id=b.adjustment_id
            JOIN journal_entries e ON e.supplier_id=j.supplier_id AND e.id=j.journal_entry_id
            JOIN journal_entry_lines l ON l.supplier_id=e.supplier_id AND l.entry_id=e.id
            " . \MyInvoice\Repository\AccountDefinitionRepository::journalJoin($supplierId) . "
            WHERE e.posted_at IS NOT NULL AND e.reversed_by IS NULL
                AND a.account_code=b.account_code AND a.account_type='expense' AND l.side=IF(b.amount<0,'credit','debit')
            GROUP BY b.id,b.target_document_id,e.entry_date,b.amount,a.tax_deductibility,a.account_code
        " : '';
        $priorDated = $hasBreakdown ? "COALESCE((SELECT SUM(b.amount)
            FROM stock_dated_cost_breakdown b
            JOIN stock_dated_cost_adjustments j ON j.supplier_id=b.supplier_id AND j.id=b.adjustment_id
            JOIN journal_entries e ON e.supplier_id=j.supplier_id AND e.id=j.journal_entry_id
            WHERE b.supplier_id=s.sid AND b.target_document_id=p.document_id AND b.kind='expense'
                AND b.entry_date<s.start_on AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL),0)" : '0';
        $prior = "(COALESCE(IF(t.expense_on<s.start_on,t.book_cost,0),0)+$priorDated)";
        $unassessed = $this->stockTaxEnabled($supplierId) ? 'p.amount' : 'p.already_counted';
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
            SELECT p.document_id, e.entry_date,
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
            SELECT p.document_id,SUM(p.amount) AS amount,SUM(p.already_counted) AS already_counted
            FROM expense_parts p GROUP BY p.document_id
        ), vat_expenses AS (
            SELECT SUM(CASE WHEN " . self::stockVatExpensePredicate() . "
                    THEN IF(a.tax_deductibility='non_deductible',0,IF(l.side='debit',l.signed_amount,-l.signed_amount))
                    ELSE IF(a.tax_deductibility='non_deductible',-IF(l.side='debit',l.signed_amount,-l.signed_amount),0) END) AS difference
            FROM scope s JOIN stock_tax_assessments t ON t.supplier_id=s.sid AND t.vat_on BETWEEN s.start_on AND s.end_on
            JOIN journal_entries e ON e.supplier_id=t.supplier_id AND e.id=t.vat_journal_entry_id
            JOIN journal_entry_lines l ON l.supplier_id=e.supplier_id AND l.entry_id=e.id
            " . \MyInvoice\Repository\AccountDefinitionRepository::journalJoin($supplierId) . "
            WHERE t.cancelled_at IS NULL AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
                AND a.account_type='expense' AND a.account_code NOT LIKE '59%'
        )
        SELECT COALESCE(SUM(
            CASE
                WHEN t.id IS NULL THEN $unassessed
                WHEN t.income_treatment='nondeductible' THEN p.amount
                WHEN t.income_treatment='compensated' THEN
                    GREATEST($prior+p.amount-t.compensation_amount,0) - GREATEST($prior-t.compensation_amount,0)
                WHEN t.income_treatment='approved_norm' AND t.norm_qty < JSON_VALUE(t.proof,'$.loss_qty') THEN
                    p.amount - ROUND(($prior+p.amount)*t.norm_qty/JSON_VALUE(t.proof,'$.loss_qty'),2)
                        + ROUND($prior*t.norm_qty/JSON_VALUE(t.proof,'$.loss_qty'),2)
                WHEN t.income_treatment='promotional_gift' AND JSON_VALUE(t.proof,'$.gift_matches_book')=1
                    AND $prior+p.amount > 500*JSON_VALUE(t.proof,'$.gift_count') THEN p.amount
                ELSE 0
            END - p.already_counted
        ),0) + COALESCE((SELECT difference FROM vat_expenses),0)
        FROM scope s JOIN per_document p
        JOIN stock_documents d ON d.supplier_id=s.sid AND d.id=p.document_id
        LEFT JOIN stock_tax_assessments t ON t.supplier_id=d.supplier_id AND t.active_document_id=d.id AND t.accounting_revision=d.accounting_revision
        WHERE " . self::stockIssuePredicate());
        $stmt->execute([$supplierId, $startsOn, $endsOn]);
        return round((float) $stmt->fetchColumn(), 2);
    }

    /**
     * Rozpuštění účetních rezerv (554) a účetních opravných položek (559) převyšující jejich
     * tvorbu v období, po účtových skupinách. V {@see sum()} by čistý kreditní obrat snížil
     * ř. 40 DPPO, u rozpuštění rezervy nebo OP z minulých let i do záporu. Pokyny k DPPDP9
     * ale řádky 20 až 170 záporné nepřipouštějí a rozpuštění rezerv a OP, jejichž tvorba
     * nebyla daňovým nákladem, snižuje VH podle § 23 odst. 3 písm. c) bodu 3 ZDP na ř. 112.
     * Volající přičte vrácenou částku k ř. 40 a vykáže ji na ř. 112; základ daně se nemění.
     */
    public function provisionReleases(int $supplierId, string $startsOn, string $endsOn): float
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
                AND (a.account_code LIKE '554%' OR a.account_code LIKE '559%')
                AND " . self::predicate() . "
           GROUP BY SUBSTR(a.account_code, 1, 3)"
        );
        $stmt->execute([$supplierId, $startsOn, $endsOn, ClosingSourceId::STOCK_SLOT_BASE]);
        $release = 0.0;
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $release += max(0.0, -round((float) $row['c'], 2));
        }
        return round($release, 2);
    }
}
