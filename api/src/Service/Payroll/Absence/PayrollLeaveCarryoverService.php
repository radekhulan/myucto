<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Absence;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\Payroll\PayrollLeaveRepository;
use MyInvoice\Service\Payroll\PayrollYearCloseGuard;
use PDO;

/**
 * Převod nevyčerpané dovolené z předchozího roku pro celou firmu.
 *
 * Dovolená nevyčerpaná v roce, ve kterém na ni vzniklo právo, se čerpá
 * v dalším roce (§ 218 zákoníku práce). Kniha dovolené se vede po letech,
 * takže zůstatek musí do nového roku přejít jako položka `carryover`.
 */
final class PayrollLeaveCarryoverService
{
    public const MAX_BATCH = 500;

    public const STATE_READY = 'ready';
    public const STATE_DONE = 'done';
    /** V předchozím roce chybí stanovený nárok, zůstatek proto nic neříká. */
    public const STATE_UNDETERMINED = 'entitlement_missing';
    /** Vyčerpáno víc, než byl nárok; záporný zůstatek se nepřevádí. */
    public const STATE_OVERDRAWN = 'overdrawn';

    private readonly PayrollYearCloseGuard $yearClose;

    public function __construct(
        private readonly Connection $db,
        private readonly PayrollLeaveRepository $leave,
    ) {
        $this->yearClose = new PayrollYearCloseGuard($db);
    }

    /**
     * Vztahy trvající k 1. lednu, které v předchozím roce mají v knize dovolené
     * nenulový zůstatek nebo už mají převod zapsaný.
     *
     * @return list<array{employment_id:int,employee_name:string,employment_code:string,minutes:int,state:string}>
     */
    public function candidates(int $supplierId, int $year): array
    {
        $this->assertYear($year);
        $stmt = $this->db->pdo()->prepare(
            "SELECT employment.id, employment.code, employee.full_name,
                    ledger.balance_minutes, ledger.carried_minutes
               FROM (
                    SELECT employment_id,
                           SUM(IF(leave_year = ?, minutes_delta, 0)) AS balance_minutes,
                           SUM(IF(leave_year = ? AND entry_type = 'carryover', minutes_delta, 0)) AS carried_minutes
                      FROM payroll_leave_ledger
                     WHERE supplier_id = ? AND leave_year IN (?, ?)
                     GROUP BY employment_id
               ) ledger
               JOIN payroll_employments employment
                 ON employment.supplier_id = ? AND employment.id = ledger.employment_id
               JOIN payroll_employees employee
                 ON employee.supplier_id = employment.supplier_id
                AND employee.id = employment.employee_id
              WHERE employment.status IN ('active','suspended','ended')
                AND COALESCE(employment.actual_start_date, employment.start_date) < ?
                AND (employment.end_date IS NULL OR employment.end_date >= ?)
                AND (ledger.balance_minutes <> 0 OR ledger.carried_minutes <> 0)
              ORDER BY employee.full_name, employment.code, employment.id",
        );
        $firstDay = sprintf('%04d-01-01', $year);
        $stmt->execute([
            $year - 1, $year, $supplierId, $year - 1, $year, $supplierId, $firstDay, $firstDay,
        ]);
        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['id'];
            $balance = (int) $row['balance_minutes'];
            $carried = (int) $row['carried_minutes'];
            $state = match (true) {
                $carried > 0 => self::STATE_DONE,
                !$this->leave->balanceIsKnown($supplierId, $id, $year - 1) => self::STATE_UNDETERMINED,
                $balance < 0 => self::STATE_OVERDRAWN,
                default => self::STATE_READY,
            };
            $items[] = [
                'employment_id' => $id,
                'employee_name' => (string) $row['full_name'],
                'employment_code' => (string) $row['code'],
                'minutes' => $state === self::STATE_DONE ? $carried : $balance,
                'state' => $state,
            ];
        }

        return $items;
    }

    /**
     * @param list<array{employment_id:int,minutes:int}> $requested zůstatky, které účetní viděla
     * @return int počet zapsaných převodů
     */
    public function apply(int $supplierId, int $year, array $requested, ?int $userId): int
    {
        $this->assertYear($year);
        if ($requested === [] || count($requested) > self::MAX_BATCH) {
            throw new \InvalidArgumentException('Vyberte 1 až ' . self::MAX_BATCH . ' pracovních vztahů.');
        }
        $pdo = $this->db->pdo();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $this->yearClose->assertOpenForYear($supplierId, $year);
            $ids = array_values(array_unique(array_column($requested, 'employment_id')));
            if (count($ids) !== count($requested)) {
                throw new \InvalidArgumentException('Pracovní vztah je ve výběru vícekrát.');
            }
            sort($ids);
            $lock = $pdo->prepare('SELECT id FROM payroll_employments WHERE supplier_id = ? AND id = ? FOR UPDATE');
            foreach ($ids as $id) {
                $lock->execute([$supplierId, $id]);
                $lock->fetchAll();
            }
            $current = array_column($this->candidates($supplierId, $year), null, 'employment_id');
            foreach ($requested as $item) {
                $candidate = $current[$item['employment_id']] ?? null;
                if ($candidate === null
                    || $candidate['state'] !== self::STATE_READY
                    || $candidate['minutes'] !== $item['minutes']
                ) {
                    throw new \DomainException('Zůstatky dovolené se mezitím změnily. Zkontrolujte načtený přehled a převod zopakujte.');
                }
                $this->leave->appendManual(
                    $supplierId,
                    $item['employment_id'],
                    $year,
                    sprintf('%04d-01-01', $year),
                    'carryover',
                    $candidate['minutes'],
                    PayrollLeaveRepository::PREVIOUS_YEAR_CARRYOVER_NOTE . ' ' . ($year - 1) . '.',
                    $userId,
                );
            }
            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $exception) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }

        return count($requested);
    }

    private function assertYear(int $year): void
    {
        if ($year < 2001 || $year > 2100) {
            throw new \InvalidArgumentException('Rok dovolené není platný.');
        }
    }
}
