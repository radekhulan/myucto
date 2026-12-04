<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

final class PurchaseApprovalWorkflowSettingsRepository
{
    public function __construct(
        private readonly Connection $db,
        private readonly DimensionRepository $dimensions,
    ) {}

    public function get(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT enabled, revision, configuration FROM purchase_approval_workflow_settings WHERE supplier_id = ?'
        );
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $defaults = ['rules' => [], 'groups' => [], 'delegations' => []];
        if ($row === false) return ['enabled' => false, 'revision' => 0] + $defaults;

        return ['enabled' => (bool) $row['enabled'], 'revision' => (int) $row['revision']]
            + json_decode((string) $row['configuration'], true, flags: JSON_THROW_ON_ERROR)
            + $defaults;
    }

    public function enabled(int $supplierId): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT enabled FROM purchase_approval_workflow_settings WHERE supplier_id = ?');
        $stmt->execute([$supplierId]);
        return (bool) $stmt->fetchColumn();
    }

    public function save(int $supplierId, array $settings): bool
    {
        $revision = $settings['revision'];
        $configuration = json_encode([
            'rules' => $settings['rules'], 'groups' => $settings['groups'], 'delegations' => $settings['delegations'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $pdo = $this->db->pdo();
        if ($revision === 0) {
            $stmt = $pdo->prepare(
                'INSERT INTO purchase_approval_workflow_settings (supplier_id, enabled, revision, configuration)
                 VALUES (?, ?, 1, ?) ON DUPLICATE KEY UPDATE supplier_id = VALUES(supplier_id)'
            );
            $stmt->execute([$supplierId, (int) $settings['enabled'], $configuration]);
        } else {
            $stmt = $pdo->prepare(
                'UPDATE purchase_approval_workflow_settings SET enabled = ?, revision = revision + 1, configuration = ?
                 WHERE supplier_id = ? AND revision = ?'
            );
            $stmt->execute([(int) $settings['enabled'], $configuration, $supplierId, $revision]);
        }
        return $stmt->rowCount() === 1;
    }

    /** @param ?list<int> $userIds @return array<int,array{id:int,name:string}> */
    public function approvers(int $supplierId, ?array $userIds = null): array
    {
        if ($userIds === []) return [];
        if ($userIds === null) return $this->loadApprovers($supplierId, null);

        $out = [];
        foreach (array_chunk($userIds, 1000) as $batch) $out += $this->loadApprovers($supplierId, $batch);
        return $out;
    }

    /** @param ?list<int> $userIds @return array<int,array{id:int,name:string}> */
    private function loadApprovers(int $supplierId, ?array $userIds): array
    {
        $filter = '';
        $parameters = [$supplierId];
        if ($userIds !== null) {
            $filter = ' AND u.id IN (' . implode(',', array_fill(0, count($userIds), '?')) . ')';
            array_push($parameters, ...$userIds);
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT u.id, COALESCE(NULLIF(u.name, ''), u.email) AS name
              FROM user_suppliers us
              JOIN users u ON u.id = us.user_id AND u.is_active = 1
              JOIN roles base ON base.id = u.role_id AND base.role_type = 'staff' AND base.is_active = 1
              JOIN roles assigned ON assigned.id = COALESCE(us.role_id, u.role_id)
                AND assigned.role_type = 'staff' AND assigned.is_active = 1
                AND NOT (assigned.system_key <=> 'instance_admin')
              JOIN role_permissions p ON p.role_id = assigned.id
                AND p.permission_key = 'purchase_invoices.approve' AND p.access_level >= 1
             WHERE us.supplier_id = ?$filter
             UNION ALL
            SELECT u.id, COALESCE(NULLIF(u.name, ''), u.email) AS name
              FROM roles r
              JOIN users u ON u.role_id = r.id AND u.is_active = 1
             WHERE r.system_key = 'superadmin' AND r.role_type = 'superadmin' AND r.is_active = 1$filter
             ORDER BY name, id"
        );
        $stmt->execute($userIds === null ? $parameters : [...$parameters, ...$userIds]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['id'];
            $out[$id] = ['id' => $id, 'name' => (string) $row['name']];
        }
        return $out;
    }

    /** @return array<int,array{id:int,code:string,name:string,type_name:string}> */
    public function dimensionValues(int $supplierId): array
    {
        if (!$this->dimensions->enabled($supplierId)) return [];

        [$valueVisible, $valueParameters] = $this->dimensions->visibleSql($supplierId, 'v');
        [$typeVisible, $typeParameters] = $this->dimensions->visibleSql($supplierId, 't');
        $stmt = $this->db->pdo()->prepare(
            "SELECT v.id, v.code, v.name, t.name AS type_name FROM dimension_values v
               JOIN dimension_types t ON t.id = v.type_id AND t.is_active = 1
              WHERE $valueVisible AND $typeVisible AND v.is_active = 1
              ORDER BY t.sort_order, t.name, v.sort_order, v.code, v.id"
        );
        $stmt->execute([...$valueParameters, ...$typeParameters]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row['id'] = (int) $row['id'];
            $out[$row['id']] = $row;
        }
        return $out;
    }
}
