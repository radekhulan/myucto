<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\AccountingFrameworkService;
use MyInvoice\Service\Accounting\AccountingRoleProfile;
use PDO;

/**
 * Otevření účtů fondu (počáteční stav) a převedený zůstatek fondu: jedno pravidlo pro obě čtečky J6, strážce
 * rozhodnutí o daru i modul fondů.
 *
 * Otevřením je systémový zápis počátečního stavu (`opening`) i jiný zápis k prvnímu dni období s pohybem na účtu
 * role `closing.opening_balance` (961 Počáteční účet rozvažný) bez účtů tříd 5 a 6: jen převádí zůstatky, kredit
 * fondu v něm není přijetím daru ani nejednoznačným složeným zápisem. Ruční zápis na účet 961 PostingService
 * odmítá, takový zápis tedy pochází z dat převzatých z jiného programu.
 *
 * Řádek otevření, kterému předchází pohyb téhož účtu (`carried`), jen převádí zůstatek z dřívějšího období:
 * čerpat z něj by znamenalo čerpat podruhé (z přijetí i z jeho převodu) a původ zůstatku je dohledatelný.
 */
final class NonprofitFundOpening
{
    /** Účet role `closing.opening_balance` rámce 504 (počáteční účet rozvažný). */
    public static function openingBalanceAccount(): string
    {
        return (new AccountingRoleProfile(AccountingFrameworkService::CZ_504))->account('closing.opening_balance');
    }

    /**
     * @param bool $openingBalanceLine zápis má řádek na účtu {@see openingBalanceAccount()}
     * @param bool $profitLossLine zápis má řádek účtu třídy 5 nebo 6
     */
    public static function isOpening(?string $sourceType, string $entryDate, string $periodStart, bool $openingBalanceLine, bool $profitLossLine): bool
    {
        return $sourceType === 'opening' || ($entryDate === $periodStart && $openingBalanceLine && !$profitLossLine);
    }

    /**
     * SQL podmínka „zápis `$e` je otevřením“ ({@see isOpening()}); parametry nepřidává.
     *
     * Řádky zápisu čte jediný korelovaný skalární poddotaz (po `ix_jel_closing_by_entry`), ne dvojice EXISTS / NOT EXISTS:
     * ty MariaDB (`exists_to_in`) převádí na materializaci řádků tříd 5 a 6 všech firem a dotaz nad deníkem s miliony
     * řádků trval sekundy místo milisekund.
     */
    public static function entrySql(string $e): string
    {
        $account = self::openingBalanceAccount();
        if (!ctype_digit($account)) throw new \LogicException('Opening balance account must be numeric.');
        return "({$e}.source_type='opening' OR ({$e}.entry_date=(SELECT op.starts_on FROM accounting_periods op
                WHERE op.supplier_id={$e}.supplier_id AND op.id={$e}.period_id)
            AND COALESCE((SELECT MAX(oa.account_code LIKE '{$account}%') AND NOT MAX(oa.account_code LIKE '5%' OR oa.account_code LIKE '6%')
                FROM journal_entry_lines ol JOIN chart_of_accounts oa ON oa.supplier_id=ol.supplier_id AND oa.id=ol.account_id
                WHERE ol.supplier_id={$e}.supplier_id AND ol.entry_id={$e}.id), 0)=1))";
    }

    /**
     * SQL podmínka „řádek `$l` zápisu `$e` převádí zůstatek z dřívějšího období“ (`carried`): předchází mu platný pohyb
     * téhož účtu (stornovaný zápis, storno ani stornovaná dvojice se nepočítají); parametry nepřidává.
     */
    public static function carriedSql(string $l, string $e): string
    {
        return self::entrySql($e) . " AND EXISTS (SELECT 1 FROM journal_entry_lines cp
                JOIN journal_entries ce ON ce.supplier_id=cp.supplier_id AND ce.id=cp.entry_id
                WHERE cp.supplier_id={$l}.supplier_id AND cp.account_id={$l}.account_id AND ce.posted_at IS NOT NULL
                  AND ce.entry_date<{$e}.entry_date
                  AND ce.reversed_by IS NULL
                  AND NOT EXISTS (SELECT 1 FROM journal_entries ro WHERE ro.supplier_id=ce.supplier_id AND ro.reversed_by=ce.id)
                  AND NOT EXISTS (SELECT 1 FROM journal_pair_reversals pr WHERE pr.supplier_id=cp.supplier_id
                      AND pr.entry_id=cp.entry_id AND pr.pair_no=cp.pair_no)
                  AND NOT EXISTS (SELECT 1 FROM journal_pair_reversals rr WHERE rr.supplier_id=cp.supplier_id
                      AND rr.reversal_entry_id=cp.entry_id AND rr.reversal_pair_no=cp.pair_no))";
    }

    /**
     * Řádky deníku, které převádějí zůstatek z dřívějšího období (`carried`).
     *
     * @param list<int> $lineIds
     * @return array<int,true>
     */
    public static function carriedLines(Connection $db, int $supplierId, array $lineIds, bool $lock = false): array
    {
        if ($lineIds === []) return [];
        $marks = implode(',', array_fill(0, count($lineIds), '?'));
        $stmt = $db->pdo()->prepare("SELECT l.id FROM journal_entry_lines l
            JOIN journal_entries e ON e.supplier_id=l.supplier_id AND e.id=l.entry_id
            WHERE l.supplier_id=? AND l.id IN ({$marks}) AND e.posted_at IS NOT NULL AND " . self::carriedSql('l', 'e')
            . ' ORDER BY l.id' . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId, ...$lineIds]);
        return array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    }
}
