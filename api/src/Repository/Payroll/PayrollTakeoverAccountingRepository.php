<?php

declare(strict_types=1);

namespace MyInvoice\Repository\Payroll;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Obě strany kontroly „převzaté mzdy vs. účetnictví"
 * ({@see \MyInvoice\Service\Payroll\Migration\PayrollTakeoverAccountingCheck}).
 *
 * Převzatá strana jsou měsíční úhrny `payroll_migration_reference_totals` po druhu
 * vztahu, účetní strana měsíční obraty mzdových syntetik v deníku. Obojí jedním
 * dotazem za firmu a rok; porovnání dělá služba.
 */
final class PayrollTakeoverAccountingRepository
{
    public function __construct(private readonly Connection $db) {}

    /**
     * Převzaté úhrny za měsíc a skupinu vztahů. Skupina je `relation_type`
     * statutárního orgánu a společníka; vše ostatní (pracovní poměr, dohody,
     * neuvedený druh) je `employment`, protože se účtuje na týž nákladový účet.
     *
     * @return list<array{period:string,relation_group:string,gross_minor:int,employer_insurance_minor:int,insurance_minor:int,tax_minor:int}>
     */
    public function takeoverMonthly(int $supplierId, int $year): array
    {
        $statement = $this->db->pdo()->prepare(
            "SELECT DATE_FORMAT(period_start, '%Y-%m') AS period,
                    CASE WHEN relation_type IN ('statutory_body', 'partner_dependent')
                         THEN relation_type ELSE 'employment' END AS relation_group,
                    SUM(COALESCE(gross_minor, 0)) AS gross_minor,
                    SUM(COALESCE(employer_social_minor, 0) + COALESCE(employer_health_minor, 0))
                        AS employer_insurance_minor,
                    SUM(COALESCE(employee_social_minor, 0) + COALESCE(employee_health_minor, 0)
                        + COALESCE(employer_social_minor, 0) + COALESCE(employer_health_minor, 0))
                        AS insurance_minor,
                    SUM(COALESCE(advance_tax_minor, 0) + COALESCE(withholding_tax_minor, 0)) AS tax_minor
               FROM payroll_migration_reference_totals
              WHERE supplier_id = ?
                AND period_start >= ?
                AND period_start < ?
              GROUP BY period, relation_group
              ORDER BY period, relation_group",
        );
        $statement->execute([$supplierId, sprintf('%04d-01-01', $year), sprintf('%04d-01-01', $year + 1)]);

        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'period' => (string) $row['period'],
                'relation_group' => (string) $row['relation_group'],
                'gross_minor' => (int) $row['gross_minor'],
                'employer_insurance_minor' => (int) $row['employer_insurance_minor'],
                'insurance_minor' => (int) $row['insurance_minor'],
                'tax_minor' => (int) $row['tax_minor'],
            ];
        }

        return $rows;
    }

    /**
     * Měsíční obraty syntetických účtů včetně analytik, po stranách, v haléřích.
     *
     * Bere se jen zaúčtovaný živý zápis: bez konceptů, bez počátečních stavů
     * a uzávěrky a bez storno dvojic (stornovaný zápis i jeho storno). Červené
     * storno uvnitř živého zápisu snižuje obrat přes `signed_amount`.
     *
     * Bez peněžních pohybů z banky, pokladny a úhrad mezd: předpis mezd,
     * pojistného a daně z nich nevzniká. Na porovnávané strany padá jen
     * výjimečný pohyb, typicky vratka přeplatku od finančního úřadu nebo
     * pojišťovny (D 342 / D 336 proti bance), který by se jinak ukázal jako
     * rozdíl proti převzatým mzdám.
     *
     * Plán: osnova firmy podle prefixu (malá množina účtů) → řádky deníku po
     * `ix_jel_closing_by_account (supplier_id, account_id, …)` → zápis po
     * primárním klíči s filtrem na datum. Storno dvojice přes
     * `idx_je_supplier_reversed_by`.
     *
     * @param list<string> $synthetics trojmístné syntetické účty
     * @return array<string,array<string,array{debit:int,credit:int}>> období => syntetika => strany
     */
    public function journalTurnovers(int $supplierId, int $year, array $synthetics): array
    {
        $synthetics = array_values(array_unique(array_filter(
            $synthetics,
            static fn (string $code): bool => preg_match('/^[0-9]{3}$/D', $code) === 1,
        )));
        if ($synthetics === []) {
            return [];
        }
        $prefixes = implode(' OR ', array_fill(0, count($synthetics), 'account.account_code LIKE ?'));
        $statement = $this->db->pdo()->prepare(
            "SELECT DATE_FORMAT(entry.entry_date, '%Y-%m') AS period,
                    LEFT(account.account_code, 3) AS synthetic,
                    line.side,
                    SUM(line.signed_amount) AS amount
               FROM chart_of_accounts account
               JOIN journal_entry_lines line
                 ON line.supplier_id = account.supplier_id
                AND line.account_id = account.id
               JOIN journal_entries entry
                 ON entry.supplier_id = line.supplier_id
                AND entry.id = line.entry_id
              WHERE account.supplier_id = ?
                AND ({$prefixes})
                AND entry.entry_date >= ?
                AND entry.entry_date < ?
                AND entry.posted_at IS NOT NULL
                AND entry.reversed_by IS NULL
                AND entry.source_type NOT IN ('opening', 'closing', 'bank', 'cash', 'payroll_payment')
                AND NOT (
                    entry.source_type = 'manual'
                    AND LEFT(account.account_code, 3) IN ('336', '342')
                    AND line.side = 'credit'
                    AND NOT EXISTS (
                        SELECT 1
                          FROM journal_entry_lines debit_line
                          JOIN chart_of_accounts debit_account
                            ON debit_account.supplier_id = debit_line.supplier_id
                           AND debit_account.id = debit_line.account_id
                         WHERE debit_line.supplier_id = entry.supplier_id
                           AND debit_line.entry_id = entry.id
                           AND debit_line.side = 'debit'
                           AND LEFT(debit_account.account_code, 3) NOT IN ('211', '221')
                    )
                )
                AND NOT EXISTS (
                    SELECT 1 FROM journal_entries original
                     WHERE original.supplier_id = entry.supplier_id
                       AND original.reversed_by = entry.id
                )
              GROUP BY period, synthetic, line.side",
        );
        $statement->execute([
            $supplierId,
            ...array_map(static fn (string $code): string => $code . '%', $synthetics),
            sprintf('%04d-01-01', $year),
            sprintf('%04d-01-01', $year + 1),
        ]);

        $turnovers = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $period = (string) $row['period'];
            $synthetic = (string) $row['synthetic'];
            $turnovers[$period][$synthetic] ??= ['debit' => 0, 'credit' => 0];
            $turnovers[$period][$synthetic][(string) $row['side'] === 'credit' ? 'credit' : 'debit']
                += self::minor((string) $row['amount']);
        }

        return $turnovers;
    }

    /** Nákladový účet odměn statutárního orgánu z nastavení mezd firmy, jinak null. */
    public function statutoryGrossDebitAccount(int $supplierId): ?string
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT statutory_gross_debit_account FROM payroll_employer_settings WHERE supplier_id = ?',
        );
        $statement->execute([$supplierId]);
        $code = trim((string) ($statement->fetchColumn() ?: ''));

        return $code === '' ? null : $code;
    }

    /** Desetinná částka z DB na haléře bez float aritmetiky. */
    private static function minor(string $amount): int
    {
        $negative = str_starts_with($amount, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($amount, '-'), 2), 2, '');
        $minor = (int) $whole * 100 + (int) str_pad(substr($fraction, 0, 2), 2, '0');

        return $negative ? -$minor : $minor;
    }
}
