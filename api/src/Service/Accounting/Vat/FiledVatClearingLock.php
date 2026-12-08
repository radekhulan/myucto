<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Vat;

use MyInvoice\Infrastructure\Database\Connection;

/**
 * Úzká výjimka ze zámku účtování k datu pro zúčtování DPH (rozhodnutí vlastníka).
 *
 * Zámek k datu chrání podané DPH: co odešlo na finanční úřad, se změnou dokladu měnit
 * nesmí. Zúčtovací doklad (`source_type = 'vat_clearing'`, 343.100/343.200 → 343.900)
 * ale podanou daň nemění, jen ji převádí na zúčtovací účet, a jeho datum je poslední den
 * zdaňovacího období, tedy přesně datum, které podání zamyká. Bez výjimky by se
 * zúčtování za období podané mimo MyÚčto (nebo po vrácení zámku) už nikdy nezaúčtovalo.
 *
 * Výjimka platí jen současně:
 *  - zápis je zúčtování DPH a volající o ni výslovně požádal (vědomé spuštění, ne cron),
 *  - datum zápisu je konec zdaňovacího období, za které je přiznání k DPH podané
 *    (`submitted`/`accepted`, i zapsané jako podané mimo MyÚčto),
 *  - účetní období je otevřené (hlídá {@see \MyInvoice\Service\Accounting\PostingService}
 *    stejně jako u každého zápisu, výjimka ho neobchází).
 * Nic jiného výjimka nepovolí.
 */
final class FiledVatClearingLock
{
    /** Důvod v auditu (`activity_log`). */
    public const REASON = 'vat_return_filed';

    public function __construct(private readonly Connection $db) {}

    /**
     * Je `$entryDate` koncem zdaňovacího období s podaným přiznáním k DPH?
     *
     * @param 'monthly'|'quarterly'|null $periodType null = kterákoli periodicita
     */
    public function allows(int $supplierId, string $entryDate, ?string $periodType = null): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $entryDate, $m) !== 1) {
            return false;
        }
        $year = (int) $m[1];
        $month = (int) $m[2];
        if ($entryDate !== date('Y-m-t', (int) mktime(0, 0, 0, $month, 1, $year))) {
            return false;
        }
        $conditions = [];
        $params = [$supplierId, $year];
        if ($periodType !== 'quarterly') {
            $conditions[] = '(period_month = ? AND period_quarter IS NULL)';
            $params[] = $month;
        }
        if ($periodType !== 'monthly' && $month % 3 === 0) {
            $conditions[] = '(period_month IS NULL AND period_quarter = ?)';
            $params[] = intdiv($month, 3);
        }
        if ($conditions === []) {
            return false;
        }
        return self::filed($this->db->pdo(), $params, $conditions);
    }

    /**
     * Periodicita podaného přiznání k DPH, které pokrývá měsíc (měsíční má přednost),
     * nebo null, když za měsíc podané přiznání není.
     *
     * @return 'monthly'|'quarterly'|null
     */
    public function filedPeriodType(int $supplierId, int $year, int $month): ?string
    {
        $pdo = $this->db->pdo();
        if (self::filed($pdo, [$supplierId, $year, $month], ['(period_month = ? AND period_quarter IS NULL)'])) {
            return 'monthly';
        }
        if (self::filed($pdo, [$supplierId, $year, (int) ceil($month / 3)], ['(period_month IS NULL AND period_quarter = ?)'])) {
            return 'quarterly';
        }
        return null;
    }

    /**
     * @param list<int|string> $params
     * @param list<string> $conditions
     */
    private static function filed(\PDO $pdo, array $params, array $conditions): bool
    {
        $stmt = $pdo->prepare(
            "SELECT 1 FROM tax_submissions
              WHERE supplier_id = ? AND form_code = 'dphdp3' AND period_year = ?
                AND (" . implode(' OR ', $conditions) . ")
                AND status IN ('submitted', 'accepted') AND validation_status <> 'failed'
              LIMIT 1"
        );
        $stmt->execute($params);
        return $stmt->fetchColumn() !== false;
    }
}
