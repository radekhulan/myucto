<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Run;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

final class PayrollRunModuleGuard
{
    public static function assertAvailable(Connection $db, int $supplierId, string $periodStart): void
    {
        $stmt = $db->pdo()->prepare(
            'SELECT supplier.payroll_enabled,
                    state.status AS module_status,
                    state.start_period
               FROM supplier
          LEFT JOIN payroll_module_state state ON state.supplier_id = supplier.id
              WHERE supplier.id = ?
              FOR UPDATE'
        );
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new \OutOfBoundsException('Firma nebyla nalezena.');
        }
        if (!(bool) $row['payroll_enabled']) {
            throw new \DomainException(PayrollModuleAvailabilityMessage::PAYROLL_DISABLED);
        }
        if ($row['module_status'] === null
            || in_array($row['module_status'], ['disabled', 'suspended'], true)
        ) {
            throw new \DomainException(PayrollModuleAvailabilityMessage::moduleInactive(
                $row['module_status'] === null ? null : (string) $row['module_status'],
            ));
        }
        if ($row['start_period'] !== null
            && (string) $row['start_period'] > $periodStart
        ) {
            throw new \DomainException(PayrollModuleAvailabilityMessage::periodBeforeStart(
                $periodStart,
                (string) $row['start_period'],
            ));
        }
    }
}
