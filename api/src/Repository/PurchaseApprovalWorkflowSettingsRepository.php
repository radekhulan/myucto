<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalWorkflowConfiguration;
use PDO;

final class PurchaseApprovalWorkflowSettingsRepository
{
    public const AUDIT_ACTION = 'purchase_approval.workflow_settings_saved';

    private const DEFAULTS = [
        'enabled' => false, 'revision' => 0, 'managed' => false, 'hold_payment' => false,
        'accountant_review' => false, 'exclude_self' => true, 'credit_note_amount' => 'signed',
        'fallback_steps' => [], 'rules' => [], 'groups' => [], 'delegations' => [],
        'batch_limit_czk' => null, 'procurement_review' => false, 'procurement_budget_czk' => null,
        'procurement_qty_tolerance' => 0.0, 'procurement_price_tolerance' => 0.0,
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly DimensionRepository $dimensions,
    ) {}

    public function get(int $supplierId, bool $currentRead = false): array
    {
        $settings = $this->stored($supplierId, $currentRead);
        unset($settings['legacy_configuration']);
        return $settings;
    }

    private function stored(int $supplierId, bool $currentRead = false): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT enabled, revision, configuration FROM purchase_approval_workflow_settings WHERE supplier_id = ?'
                . ($currentRead ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) return self::DEFAULTS;

        return ['enabled' => (bool) $row['enabled'], 'revision' => (int) $row['revision']]
            + json_decode((string) $row['configuration'], true, flags: JSON_THROW_ON_ERROR)
            + self::DEFAULTS;
    }

    public function enabled(int $supplierId): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT enabled FROM purchase_approval_workflow_settings WHERE supplier_id = ?');
        $stmt->execute([$supplierId]);
        return (bool) $stmt->fetchColumn();
    }

    public function options(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT JSON_EXTRACT(configuration, '$.managed') AS managed,
                    JSON_EXTRACT(configuration, '$.hold_payment') AS hold_payment,
                    JSON_EXTRACT(configuration, '$.accountant_review') AS accountant_review,
                    JSON_EXTRACT(configuration, '$.exclude_self') AS exclude_self
               FROM purchase_approval_workflow_settings WHERE supplier_id = ?"
        );
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $options = [];
        foreach (PurchaseApprovalWorkflowConfiguration::OPTIONS as $key) {
            if (isset($row[$key])) $options[$key] = json_decode((string) $row[$key], true, flags: JSON_THROW_ON_ERROR);
        }
        return PurchaseApprovalWorkflowConfiguration::options($options);
    }

    public function save(int $supplierId, array $settings): bool
    {
        $revision = $settings['revision'];
        $current = $this->stored($supplierId);
        if ($current['revision'] !== $revision) return false;
        $settings += self::DEFAULTS;
        if ($settings['managed']) {
            $settings['legacy_configuration'] = $current['legacy_configuration'] ?? array_intersect_key(
                $current, array_flip(['enabled', 'rules', 'groups', 'delegations']),
            );
            $settings['enabled'] = true;
        } elseif ($current['managed']) {
            $settings = ($current['legacy_configuration'] ?? []) + $settings;
        }
        $configuration = json_encode(array_diff_key($settings, array_flip(['revision', 'enabled'])), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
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

    public function history(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT a.id, a.user_id, u.name AS user_name, a.created_at, a.payload
               FROM activity_log a LEFT JOIN users u ON u.id = a.user_id
              WHERE a.supplier_id = ? AND a.action = ? AND a.entity_type = ? AND a.entity_id = ?
              ORDER BY a.id DESC LIMIT 25'
        );
        $stmt->execute([$supplierId, self::AUDIT_ACTION, 'supplier', $supplierId]);
        return array_map(static function (array $row): array {
            $payload = json_decode((string) $row['payload'], true, flags: JSON_THROW_ON_ERROR);
            return [
                'id' => (int) $row['id'], 'user_id' => $row['user_id'] === null ? null : (int) $row['user_id'],
                'user_name' => $row['user_name'], 'created_at' => $row['created_at'],
                'revision' => $payload['revision'], 'enabled' => $payload['enabled'],
                'managed' => $payload['managed'] ?? false, 'configuration' => $payload['configuration'] ?? null,
                'previous_configuration' => $payload['previous_configuration'] ?? null,
            ];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return list<int> */
    public function recentInvoices(int $supplierId, int $limit): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT id FROM purchase_invoices WHERE supplier_id = ? ORDER BY id DESC LIMIT ?');
        $stmt->bindValue(1, $supplierId, PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @param list<int> $ids @return array<int,int> */
    public function vendorIds(int $supplierId, array $ids): array
    {
        if ($ids === []) return [];
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT id FROM clients WHERE supplier_id = ? AND is_vendor = 1 AND id IN ($marks)");
        $stmt->execute([$supplierId, ...$ids]);
        $found = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        return array_combine($found, $found);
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
            "SELECT v.id, v.code, v.name, v.type_id, v.responsible_user_id AS owner_user_id, t.name AS type_name FROM dimension_values v
               JOIN dimension_types t ON t.id = v.type_id AND t.is_active = 1
              WHERE $valueVisible AND $typeVisible AND v.is_active = 1
              ORDER BY t.sort_order, t.name, v.sort_order, v.code, v.id"
        );
        $stmt->execute([...$valueParameters, ...$typeParameters]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row['id'] = (int) $row['id'];
            $row['type_id'] = (int) $row['type_id'];
            $row['owner_user_id'] = $row['owner_user_id'] === null ? null : (int) $row['owner_user_id'];
            $out[$row['id']] = $row;
        }
        return $out;
    }

    /** @return array<int,array{id:int,name:string}> */
    public function dimensionTypes(int $supplierId): array
    {
        if (!$this->dimensions->enabled($supplierId)) return [];
        [$visible, $parameters] = $this->dimensions->visibleSql($supplierId, 't');
        $stmt = $this->db->pdo()->prepare("SELECT t.id, t.name FROM dimension_types t WHERE $visible AND t.is_active = 1 ORDER BY t.sort_order, t.name, t.id");
        $stmt->execute($parameters);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['id'];
            $out[$id] = ['id' => $id, 'name' => $row['name']];
        }
        return $out;
    }
}
