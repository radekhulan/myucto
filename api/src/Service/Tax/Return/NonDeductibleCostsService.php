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

    public function stockAssessmentDifference(int $supplierId, string $startsOn, string $endsOn): float
    {
        if (!$this->db->hasTable('stock_tax_assessments')) return 0.0;
        $stmt = $this->db->pdo()->prepare("WITH approved AS (
            SELECT d.id AS document_id,d.journal_entry_id,s.nondeductible FROM stock_tax_assessments s
            JOIN stock_documents d ON d.id=s.stock_document_id AND d.supplier_id=s.supplier_id
            WHERE s.supplier_id=? AND s.expense_on BETWEEN ? AND ? AND s.cancelled_at IS NULL
                AND d.status='posted' AND d.accounting_revision=s.accounting_revision
        ), assessed_entries AS (
            SELECT journal_entry_id FROM approved
            UNION ALL
            SELECT x.journal_entry_id FROM stock_accounting_adjustments x
            JOIN approved USING (document_id)
            WHERE x.supplier_id=?
        ), previously_counted AS (
            SELECT COALESCE(SUM(CASE WHEN l.side='debit' THEN l.signed_amount ELSE -l.signed_amount END),0) AS value
            FROM assessed_entries x JOIN journal_entries e ON e.id=x.journal_entry_id
            JOIN journal_entry_lines l ON l.entry_id=e.id AND l.supplier_id=e.supplier_id
            " . \MyInvoice\Repository\AccountDefinitionRepository::journalJoin($supplierId) . "
            WHERE e.supplier_id=? AND e.entry_date BETWEEN ? AND ? AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
                AND a.account_type='expense' AND a.account_code NOT LIKE '59%' AND a.tax_deductibility='non_deductible'
        ) SELECT COALESCE((SELECT SUM(nondeductible) FROM approved),0)-value FROM previously_counted");
        $stmt->execute([$supplierId, $startsOn, $endsOn, $supplierId, $supplierId, $startsOn, $endsOn]);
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
