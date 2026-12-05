<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

final class CompanyMessageWorkloadRepository
{
    public function __construct(private readonly Connection $db) {}

    /**
     * @param list<int> $supplierIds
     * @return array<int,array{staff_action:int,waiting_client:int,mine:int,unassigned:int,overdue:int}>
     */
    public function counts(array $supplierIds, int $userId, bool $isClient = false): array
    {
        if ($supplierIds === []) return [];

        $placeholders = implode(',', array_fill(0, count($supplierIds), '?'));
        $overdueState = $isClient ? " AND workflow_status = 'waiting_client'" : '';
        $stmt = $this->db->pdo()->prepare(
            "SELECT supplier_id,
                    SUM(workflow_status = 'waiting_accountant' AND (assignee_user_id IS NULL OR assignee_user_id = ?)) AS staff_action,
                    SUM(workflow_status = 'waiting_client') AS waiting_client,
                    SUM(IFNULL(assignee_user_id = ?, 0)) AS mine,
                    SUM(assignee_user_id IS NULL) AS unassigned,
                    SUM(due_on IS NOT NULL AND due_on < CURRENT_DATE()$overdueState) AS overdue
             FROM company_message_topics
             WHERE supplier_id IN ($placeholders) AND is_archived = 0 AND workflow_status <> 'resolved'
             GROUP BY supplier_id"
        );
        $stmt->execute([$userId, $userId, ...$supplierIds]);
        $result = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $supplierId = (int) $row['supplier_id'];
            unset($row['supplier_id']);
            $result[$supplierId] = array_map('intval', $row);
        }
        return $result;
    }
}
