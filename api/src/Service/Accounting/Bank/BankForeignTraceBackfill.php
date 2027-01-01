<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Bank;

use PDO;

/**
 * Doplní cizí měnu na bankovní řádek zápisů, které úhradu z devizového účtu zaúčtovaly jen
 * v korunách. Bez ní deník nezná zůstatek účtu v cizí měně a uzávěrka ho nenabídne
 * k přecenění (§ 24 odst. 6 zákona o účetnictví).
 *
 * Částku v cizí měně nese bankovní pohyb, ze kterého zápis vznikl, korunová částka se nemění.
 * Doplňuje se jen tam, kde je přiřazení jednoznačné: platný zápis má jediný řádek na účtu 221
 * na straně odpovídající směru pohybu. Zápisy uzavřených období zůstávají beze změny.
 */
final class BankForeignTraceBackfill
{
    private const PENDING_SQL =
        "SELECT MIN(l.id) AS line_id, MAX(COALESCE(NULLIF(t.currency, ''), s.currency)) AS currency,
                MAX(ABS(t.amount)) AS amount_foreign
           FROM bank_statements s
           JOIN bank_transactions t ON t.statement_id = s.id
           JOIN journal_entries e FORCE INDEX (idx_je_supplier_source)
                ON e.supplier_id = s.supplier_id AND e.source_type = 'bank' AND e.source_id = t.id
           JOIN accounting_periods p ON p.supplier_id = e.supplier_id
                AND e.entry_date BETWEEN p.starts_on AND p.ends_on AND p.status IN ('open', 'closing')
           JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
           JOIN chart_of_accounts a ON a.id = l.account_id AND a.account_code LIKE '221%'
          WHERE COALESCE(NULLIF(t.currency, ''), s.currency) <> 'CZK' AND t.amount <> 0
            AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
          GROUP BY e.id, t.id
         HAVING COUNT(*) = 1 AND MAX(l.currency_code) IS NULL AND MAX(l.amount_foreign) IS NULL
            AND MAX(l.is_red_storno) = 0 AND MAX(l.amount) > 0
            AND MAX(l.side) = IF(MAX(t.amount) > 0, 'debit', 'credit')";

    public function __construct(private readonly PDO $pdo) {}

    public function pending(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM (' . self::PENDING_SQL . ') x')->fetchColumn();
    }

    /** @return array{found:int, updated:int} */
    public function run(bool $apply): array
    {
        $rows = $this->pdo->query(self::PENDING_SQL)->fetchAll(PDO::FETCH_ASSOC);
        $updated = 0;
        if ($apply) {
            $update = $this->pdo->prepare(
                'UPDATE journal_entry_lines
                    SET currency_code = ?, amount_foreign = ?, fx_rate = ROUND(amount / ?, 6)
                  WHERE id = ? AND currency_code IS NULL AND amount_foreign IS NULL'
            );
            foreach ($rows as $row) {
                $update->execute([$row['currency'], $row['amount_foreign'], $row['amount_foreign'], $row['line_id']]);
                $updated += $update->rowCount();
            }
        }
        return ['found' => count($rows), 'updated' => $updated];
    }
}
