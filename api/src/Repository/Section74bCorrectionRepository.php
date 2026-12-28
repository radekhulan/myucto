<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;

/**
 * Ledger §74b ZDPH — korekce odpočtu u neuhrazených závazků dlužníka (audit §2.5).
 *
 * Drží jednotlivé pohyby (snížení/obnovení) per dotčené přijaté plnění a období.
 * "Čistá korekce" plnění = Σ reduction − Σ restoration; z ní {@see Section74bService}
 * počítá deltu potřebnou v běžném období (netting zvládne částečné úhrady/splátky/zápočty).
 *
 * Pohyb s `is_external = 1` je oprava vykázaná mimo MyÚčto: do čisté korekce se počítá,
 * do přiznání, KH ani Knihy DPH ne (filtruje {@see Section74bService::periodCorrectionLines()}).
 */
final class Section74bCorrectionRepository
{
    /** Kolik id se vejde do jednoho `IN (…)` — viz {@see Section46CorrectionRepository::IN_CHUNK}. */
    private const IN_CHUNK = 1000;

    public function __construct(private readonly Connection $db) {}

    /**
     * Čistá dosud zaevidovaná korekce (Σ reduction − Σ restoration) per purchase_invoice_id
     * pro daného tenanta. Kladná hodnota = odpočet je aktuálně snížen o tuto částku.
     *
     * @param list<int> $invoiceIds
     * @return array<int,float> invoice_id => net corrected VAT
     */
    public function netCorrectedByInvoice(int $supplierId, array $invoiceIds, ?string $beforeMonth = null): array
    {
        $invoiceIds = array_values(array_unique(array_map('intval', $invoiceIds)));
        if ($invoiceIds === []) {
            return [];
        }
        $out = [];
        // Po dávkách — jeden placeholder na doklad naráží na tvrdý strop MariaDB
        // (65 535 parametrů na příkaz), viz {@see Section46CorrectionRepository::IN_CHUNK}.
        foreach (array_chunk($invoiceIds, self::IN_CHUNK) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $periodFilter = $beforeMonth === null ? '' : ' AND (period_year, period_month) < (?, ?)';
            $sql =
                "SELECT purchase_invoice_id,
                        SUM(CASE WHEN movement = 'reduction' THEN vat_amount ELSE -vat_amount END) AS net_corrected
                   FROM vat_s74b_corrections
                  WHERE supplier_id = ? AND purchase_invoice_id IN ({$ph}){$periodFilter}
               GROUP BY purchase_invoice_id";
            $stmt = $this->db->pdo()->prepare($sql);
            $params = [$supplierId, ...$chunk];
            if ($beforeMonth !== null) {
                $params[] = (int) substr($beforeMonth, 0, 4);
                $params[] = (int) substr($beforeMonth, 5, 2);
            }
            $stmt->execute($params);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $out[(int) $r['purchase_invoice_id']] = round((float) $r['net_corrected'], 2);
            }
        }
        return $out;
    }

    /**
     * Doklady, které mají pohyb evidence v období po daném měsíci, s posledním takovým obdobím.
     *
     * @param list<int> $invoiceIds
     * @return array<int,string> invoice_id => 'YYYY-MM'
     */
    public function latestPeriodAfter(int $supplierId, array $invoiceIds, int $year, int $month): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $invoiceIds))), self::IN_CHUNK) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->db->pdo()->prepare(
                "SELECT purchase_invoice_id, MAX(period_year * 100 + period_month) AS period
                   FROM vat_s74b_corrections
                  WHERE supplier_id = ? AND purchase_invoice_id IN ({$ph}) AND (period_year, period_month) > (?, ?)
               GROUP BY purchase_invoice_id"
            );
            $stmt->execute([$supplierId, ...$chunk, $year, $month]);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $out[(int) $r['purchase_invoice_id']] = sprintf('%04d-%02d', intdiv((int) $r['period'], 100), (int) $r['period'] % 100);
            }
        }
        return $out;
    }

    /**
     * Zapíše jeden pohyb korekce §74b (idempotence řeší volající — píše se jen nenulová delta).
     */
    public function recordMovement(
        int $supplierId,
        int $purchaseInvoiceId,
        int $year,
        int $month,
        string $movement,
        float $vatAmount,
        float $claimedDeductionVat,
        float $unpaidRatio,
        string $state,
        ?string $note,
        ?int $createdBy,
        bool $external = false,
    ): int {
        $stmt = $this->db->pdo()->prepare(
            "INSERT INTO vat_s74b_corrections
                (supplier_id, purchase_invoice_id, period_year, period_month, movement,
                 vat_amount, claimed_deduction_vat, unpaid_ratio, state, is_external, note, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $supplierId, $purchaseInvoiceId, $year, $month, $movement,
            round($vatAmount, 2), round($claimedDeductionVat, 2), round($unpaidRatio, 6),
            $state, $external ? 1 : 0, $note, $createdBy,
        ]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    /**
     * Poslední pohyb dokladu, pokud je to oprava mimo MyÚčto. Jen takový pohyb jde vrátit:
     * na pozdější pohyb už navazuje výpočet další korekce.
     *
     * @param list<int> $invoiceIds
     * @return array<int,array{id:int, period_year:int, period_month:int, vat_amount:float, note:?string, created_at:string}>
     */
    public function latestExternalByInvoice(int $supplierId, array $invoiceIds): array
    {
        $invoiceIds = array_values(array_unique(array_map('intval', $invoiceIds)));
        if ($invoiceIds === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($invoiceIds, self::IN_CHUNK) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $sql =
                "WITH ranked AS (
                    SELECT id, purchase_invoice_id, period_year, period_month, vat_amount, note,
                           created_at, is_external,
                           ROW_NUMBER() OVER (PARTITION BY purchase_invoice_id ORDER BY id DESC) AS rn
                      FROM vat_s74b_corrections
                     WHERE supplier_id = ? AND purchase_invoice_id IN ({$ph})
                 )
                 SELECT id, purchase_invoice_id, period_year, period_month, vat_amount, note, created_at
                   FROM ranked
                  WHERE rn = 1 AND is_external = 1";
            $stmt = $this->db->pdo()->prepare($sql);
            $stmt->execute(array_merge([$supplierId], $chunk));
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $out[(int) $r['purchase_invoice_id']] = [
                    'id'           => (int) $r['id'],
                    'period_year'  => (int) $r['period_year'],
                    'period_month' => (int) $r['period_month'],
                    'vat_amount'   => round((float) $r['vat_amount'], 2),
                    'note'         => $r['note'] !== null ? (string) $r['note'] : null,
                    'created_at'   => (string) $r['created_at'],
                ];
            }
        }
        return $out;
    }

    /**
     * Pohyb ledgeru firmy zamčený pro změnu (FOR UPDATE) + id posledního pohybu téhož dokladu.
     *
     * @return array{id:int, purchase_invoice_id:int, period_year:int, period_month:int, movement:string,
     *               vat_amount:float, is_external:bool, note:?string, latest_id:int}|null
     */
    public function findForUpdate(int $supplierId, int $id): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, purchase_invoice_id, period_year, period_month, movement, vat_amount, is_external, note
               FROM vat_s74b_corrections
              WHERE id = ? AND supplier_id = ?
              FOR UPDATE'
        );
        $stmt->execute([$id, $supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $latest = $this->db->pdo()->prepare(
            'SELECT MAX(id) FROM vat_s74b_corrections WHERE supplier_id = ? AND purchase_invoice_id = ? FOR UPDATE'
        );
        $latest->execute([$supplierId, (int) $row['purchase_invoice_id']]);
        return [
            'id'                  => (int) $row['id'],
            'purchase_invoice_id' => (int) $row['purchase_invoice_id'],
            'period_year'         => (int) $row['period_year'],
            'period_month'        => (int) $row['period_month'],
            'movement'            => (string) $row['movement'],
            'vat_amount'          => round((float) $row['vat_amount'], 2),
            'is_external'         => (int) $row['is_external'] === 1,
            'note'                => $row['note'] !== null ? (string) $row['note'] : null,
            'latest_id'           => (int) $latest->fetchColumn(),
        ];
    }

    /**
     * Zámek evidence § 74b firmy do konce transakce. Souběžné zaevidování téhož období
     * jinak spočte deltu ze stejného stavu ledgeru a zapíše korekci dvakrát.
     */
    public function lockSupplier(int $supplierId): void
    {
        $this->db->pdo()->prepare('SELECT id FROM supplier WHERE id = ? FOR UPDATE')->execute([$supplierId]);
    }

    /** Smaže jeden pohyb firmy (vrácení označení mimo MyÚčto). */
    public function delete(int $supplierId, int $id): bool
    {
        $stmt = $this->db->pdo()->prepare('DELETE FROM vat_s74b_corrections WHERE id = ? AND supplier_id = ?');
        $stmt->execute([$id, $supplierId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Pohyby zaevidované v daném období (pro report / auditní náhled).
     *
     * @return list<array<string,mixed>>
     */
    public function movementsForPeriod(int $supplierId, int $year, int $month): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT * FROM vat_s74b_corrections
              WHERE supplier_id = ? AND period_year = ? AND period_month = ?
           ORDER BY purchase_invoice_id, id"
        );
        $stmt->execute([$supplierId, $year, $month]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}
