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
