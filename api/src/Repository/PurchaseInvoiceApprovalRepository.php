<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Service\Integration\WebhookEvents;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\PurchaseInvoice\Approval\FlowPaymentGuard;
use PDO;

/**
 * Schvalování přijatých dokladů manažerem střediska (`purchase_invoice_approvals`,
 * migrace 1959). Jen zápis a čtení; pravidla drží
 * {@see \MyInvoice\Service\PurchaseInvoice\Approval\PurchaseInvoiceApprovalService}.
 *
 * Každý dotaz nese `supplier_id` — výjimkou je jen vyhledání podle hashe tokenu
 * z veřejného odkazu, kde firmu teprve zjišťujeme (256 bitů entropie tokenu je
 * sama o sobě autorizace, tenantovou doménu ověří akce přes PublicTenantGuard).
 */
final class PurchaseInvoiceApprovalRepository
{
    private const ROW_SELECT = "SELECT a.id, a.supplier_id, a.purchase_invoice_id, a.dimension_value_id, a.approver_user_id,
                a.round, a.status, a.amount_czk, a.token_expires_at, a.requested_at, a.requested_by,
                a.decided_at, a.decided_via, a.comment, a.reminders_sent, a.last_reminder_at,
                a.workflow_group_id, wg.workflow_run_id, wg.stage AS workflow_stage,
                wg.name AS workflow_step_name, wg.quorum_mode AS workflow_mode, wg.participants AS workflow_participants,
                wr.document_fingerprint AS workflow_fingerprint, wr.status AS workflow_run_status,
                wr.procurement_match IS NOT NULL AS workflow_procurement_confirmation,
                v.code AS dimension_value_code, v.name AS dimension_value_name, v.semantic_key AS dimension_value_semantic_key,
                t.id AS dimension_type_id, t.name AS dimension_type_name,
                u.name AS approver_name, u.email AS approver_email,
                pi.varsymbol AS invoice_varsymbol, pi.vendor_invoice_number AS invoice_vendor_number,
                pi.issue_date AS invoice_issue_date, pi.tax_date AS invoice_tax_date, pi.due_date AS invoice_due_date,
                pi.total_without_vat AS invoice_total_without_vat, pi.total_vat AS invoice_total_vat,
                pi.total_with_vat AS invoice_total_with_vat,
                pi.status AS invoice_status, pi.approval_status AS invoice_approval_status,
                pi.pdf_path AS invoice_pdf_path, pi.vendor_snapshot AS invoice_vendor_snapshot,
                cur.code AS invoice_currency,
                c.company_name AS invoice_vendor_name, c.ic AS invoice_vendor_ic
           FROM purchase_invoice_approvals a
           JOIN purchase_invoices pi ON pi.id = a.purchase_invoice_id AND pi.supplier_id = a.supplier_id
           JOIN currencies cur ON cur.id = pi.currency_id
           JOIN clients c ON c.id = pi.vendor_id
           LEFT JOIN dimension_values v ON v.id = a.dimension_value_id
           LEFT JOIN dimension_types t ON t.id = v.type_id
           JOIN users u ON u.id = a.approver_user_id
           LEFT JOIN purchase_approval_workflow_groups wg ON wg.id = a.workflow_group_id AND wg.supplier_id = a.supplier_id
           LEFT JOIN purchase_approval_workflow_runs wr ON wr.id = wg.workflow_run_id
                AND wr.supplier_id = a.supplier_id AND wr.purchase_invoice_id = a.purchase_invoice_id";

    public function __construct(private readonly Connection $db) {}

    /** @return array<string,mixed>|null */
    public function find(int $supplierId, int $id): ?array
    {
        $stmt = $this->db->pdo()->prepare(self::ROW_SELECT . ' WHERE a.id = ? AND a.supplier_id = ?');
        $stmt->execute([$id, $supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * Vyhledání podle SHA-256 tokenu z e-mailu. Porovnání hashe běží v indexu
     * (rovnost hashů neprozrazuje nic o tokenu); akce navíc ověří hash_equals.
     *
     * @return array<string,mixed>|null
     */
    public function findByTokenHash(string $tokenHash): ?array
    {
        $sql = str_replace(' FROM purchase_invoice_approvals a', ', a.token_hash FROM purchase_invoice_approvals a', self::ROW_SELECT)
            . ' WHERE a.token_hash = ? AND a.supplier_id = pi.supplier_id';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([$tokenHash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @return list<array<string,mixed>> všechna kola dokladu, nejnovější první */
    public function forInvoice(int $supplierId, int $invoiceId): array
    {
        $stmt = $this->db->pdo()->prepare(
            self::ROW_SELECT . ' WHERE a.supplier_id = ? AND a.purchase_invoice_id = ? ORDER BY a.round DESC, a.id DESC'
        );
        $stmt->execute([$supplierId, $invoiceId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string,mixed>> */
    public function pendingForInvoice(int $supplierId, int $invoiceId): array
    {
        $stmt = $this->db->pdo()->prepare(self::ROW_SELECT . " WHERE a.supplier_id = ? AND a.purchase_invoice_id = ?
            AND a.status = 'pending' AND pi.status = 'draft' AND (wg.id IS NULL OR (wg.status = 'active' AND wr.status = 'pending'))");
        $stmt->execute([$supplierId, $invoiceId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Schránka schvalovatele / přehled účetní.
     *
     * @param 'pending'|'decided' $status
     * @return array{rows:list<array<string,mixed>>, total:int}
     */
    public function inbox(int $supplierId, ?int $approverUserId, string $status, int $page, int $perPage, bool $managed = false): array
    {
        $where = ['1 = 1'];
        $params = [$supplierId];
        if ($approverUserId !== null) {
            $where[] = 'a.approver_user_id = ?';
            $params[] = $approverUserId;
        }
        $where[] = $status === 'pending' ? "a.status = 'pending'" : "a.status IN ('approved','rejected','returned')";
        $order = $status === 'pending' ? 'a.requested_at ASC, a.id ASC' : 'a.decided_at DESC, a.id DESC';
        if ($managed && $status === 'pending') $order = 'pi.due_date ASC, ' . $order;
        $sql = str_replace('SELECT a.id,', 'SELECT COUNT(*) OVER() AS total_rows, a.id,', self::ROW_SELECT)
            . ' WHERE a.supplier_id = ? AND ' . implode(' AND ', $where) . " ORDER BY {$order} LIMIT ? OFFSET ?";
        $stmt = $this->db->pdo()->prepare($sql);
        $i = 1;
        foreach ($params as $p) {
            $stmt->bindValue($i++, $p, PDO::PARAM_INT);
        }
        $stmt->bindValue($i++, $perPage, PDO::PARAM_INT);
        $stmt->bindValue($i, max(0, ($page - 1) * $perPage), PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $total = $rows === [] ? 0 : (int) $rows[0]['total_rows'];
        foreach ($rows as &$r) {
            unset($r['total_rows']);
        }
        unset($r);
        if ($rows === [] && $page > 1) {
            $count = $this->db->pdo()->prepare(
                'SELECT COUNT(*) FROM purchase_invoice_approvals a WHERE a.supplier_id = ? AND ' . implode(' AND ', $where)
            );
            $count->execute($params);
            $total = (int) $count->fetchColumn();
        }
        return ['rows' => $rows, 'total' => $total];
    }

    public function pendingCountForApprover(int $supplierId, int $userId): int
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT COUNT(*) FROM purchase_invoice_approvals
              WHERE supplier_id = ? AND approver_user_id = ? AND status = 'pending'"
        );
        $stmt->execute([$supplierId, $userId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * @param array<string,string|int> $filters
     * @return array{rows:array,total:int,insights:?array}
     */
    public function workQueue(int $supplierId, array $filters, int $page, int $perPage): array
    {
        $from = "FROM purchase_invoices pi
            JOIN clients c ON c.id = pi.vendor_id AND c.supplier_id = pi.supplier_id
            LEFT JOIN purchase_approval_workflow_runs wr ON wr.id = (
                SELECT r.id FROM purchase_approval_workflow_runs r
                 WHERE r.supplier_id = pi.supplier_id AND r.purchase_invoice_id = pi.id
                 ORDER BY r.round DESC LIMIT 1
            )";
        $hasPending = "EXISTS (SELECT 1 FROM purchase_invoice_approvals a
                 WHERE a.supplier_id = pi.supplier_id AND a.purchase_invoice_id = pi.id AND a.status = 'pending')";
        $hasDimensions = "EXISTS (SELECT 1 FROM document_dimensions d
                WHERE d.supplier_id = pi.supplier_id AND d.doc_type = 'purchase_invoice' AND d.doc_id = pi.id)
            OR EXISTS (SELECT 1 FROM document_dimension_splits d
                WHERE d.supplier_id = pi.supplier_id AND d.doc_type = 'purchase_invoice' AND d.doc_id = pi.id)";
        $state = $filters['state'] ?? 'intervention';
        $caseStatus = $state === 'intervention' ? "CASE
            WHEN wr.status IN ('blocked','returned','rejected') THEN wr.status
            WHEN pi.approval_status = 'rejected' THEN 'rejected'
            ELSE 'blocked'
            END" : match ($state) {
                'waiting' => "'waiting'",
                'accountant' => "'accountant'",
                'discussion' => "'discussion'",
                'payment' => "'payment'",
                default => "'done'",
            };
        $lastDecision = "(SELECT a.id FROM purchase_invoice_approvals a
              WHERE a.supplier_id = pi.supplier_id AND a.purchase_invoice_id = pi.id
                AND a.status IN ('returned','rejected') AND (wr.id IS NULL OR a.round = wr.round)
              ORDER BY a.round DESC, a.id DESC LIMIT 1)";
        $oldestPending = "(SELECT MIN(a.requested_at) FROM purchase_invoice_approvals a
             WHERE a.supplier_id = pi.supplier_id AND a.purchase_invoice_id = pi.id AND a.status = 'pending')";
        $openDiscussion = 'd.supplier_id = pi.supplier_id AND d.purchase_invoice_id = pi.id AND d.resolved_at IS NULL';
        $since = $state === 'discussion' ? "(SELECT MIN(d.asked_at) FROM purchase_approval_discussions d WHERE $openDiscussion)"
            : "COALESCE(wr.finished_at, $oldestPending, wr.started_at, last_decision.decided_at, pi.created_at)";
        $where = ['pi.supplier_id = ?'];
        $params = [$supplierId];

        $status = $filters['case_status'] ?? null;
        $payment = "pi.status IN ('received','booked') AND pi.approval_status = 'approved'
            AND wr.status <=> 'approved' AND pi.payment_method = 'bank_transfer'
            AND pi.document_kind <> 'tax_document' AND pi.amount_to_pay > 0
            AND NOT (" . FlowPaymentGuard::allowedSql() . ")";
        if ($state === 'done') {
            $where[] = "pi.status IN ('received','booked','paid') AND pi.approval_status = 'approved' AND NOT ($payment)";
        } elseif ($state === 'payment') {
            $where[] = $payment;
        } elseif ($state === 'discussion') {
            $where[] = "pi.status IN ('draft','received','booked','paid') AND EXISTS (
                SELECT 1 FROM purchase_approval_discussions d WHERE $openDiscussion)";
        } elseif ($state === 'accountant') {
            $where[] = "pi.status = 'draft' AND pi.approval_status = 'approved'";
        } elseif ($state === 'waiting') {
            $where[] = "pi.status = 'draft' AND pi.approval_status = 'pending'
                AND (wr.status IS NULL OR wr.status = 'pending') AND $hasPending";
        } else {
            $where[] = "pi.status = 'draft' AND pi.approval_status IN ('none','pending','rejected')
                AND (wr.status IN ('blocked','returned','rejected') OR pi.approval_status = 'rejected'
                    OR (pi.approval_status = 'pending' AND NOT $hasPending))";
            if ($status !== null) {
                $where[] = "($caseStatus) = ?";
                $params[] = $status;
            }
        }

        if (isset($filters['search'])) {
            $term = '%' . strtr((string) $filters['search'], ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $where[] = "(pi.vendor_invoice_number LIKE ? ESCAPE '!' OR pi.varsymbol LIKE ? ESCAPE '!'
                OR c.company_name LIKE ? ESCAPE '!')";
            array_push($params, $term, $term, $term);
        }
        $due = match ($filters['due'] ?? null) {
            'overdue' => 'pi.due_date < CURRENT_DATE',
            'soon' => 'pi.due_date BETWEEN CURRENT_DATE AND CURRENT_DATE + INTERVAL 2 DAY',
            'later' => 'pi.due_date > CURRENT_DATE + INTERVAL 2 DAY',
            default => null,
        };
        if ($due !== null) $where[] = $due;
        if (isset($filters['dimensions'])) {
            $where[] = ($filters['dimensions'] === 'without' ? 'NOT ' : '') . "($hasDimensions)";
        }
        if (isset($filters['document_kind'])) {
            $where[] = 'pi.document_kind = ?';
            $params[] = $filters['document_kind'];
        }
        if (isset($filters['owner_user_id'])) {
            $where[] = $state === 'waiting'
                ? "EXISTS (SELECT 1 FROM purchase_invoice_approvals a WHERE a.supplier_id = pi.supplier_id
                    AND a.purchase_invoice_id = pi.id AND a.status = 'pending' AND a.approver_user_id = ?)"
                : 'wr.requested_by = ?';
            $params[] = $filters['owner_user_id'];
        }
        if (isset($filters['vendor_id'])) {
            $where[] = 'pi.vendor_id = ?';
            $params[] = $filters['vendor_id'];
        }
        $where = implode(' AND ', $where);
        $order = $state === 'done' ? 'since DESC, pi.id DESC' : 'pi.due_date, since, pi.id';
        $stmt = $this->db->pdo()->prepare("SELECT COUNT(*) OVER() AS total_rows, pi.id, pi.vendor_id,
                COALESCE(NULLIF(pi.vendor_invoice_number, ''), pi.varsymbol) AS document_number,
                c.company_name AS supplier_name, pi.document_kind, pi.due_date, pi.total_without_vat,
                pi.total_with_vat, cur.code AS currency, pi.status AS invoice_status, pi.approval_status,
                $caseStatus AS case_status, $since AS since, DATEDIFF(CURRENT_DATE, $since) AS age_days,
                wr.issues, wr.requested_by AS requester_id, requester.name AS requester_name,
                last_decision.comment, (pi.due_date < CURRENT_DATE) AS overdue
            $from
            JOIN currencies cur ON cur.id = pi.currency_id AND cur.supplier_id = pi.supplier_id
            LEFT JOIN users requester ON requester.id = wr.requested_by
            LEFT JOIN purchase_invoice_approvals last_decision ON last_decision.supplier_id = pi.supplier_id AND last_decision.id = $lastDecision
            WHERE $where ORDER BY $order LIMIT ? OFFSET ?");
        foreach ($params as $i => $value) {
            $stmt->bindValue($i + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(count($params) + 1, $perPage, PDO::PARAM_INT);
        $stmt->bindValue(count($params) + 2, ($page - 1) * $perPage, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $total = (int) ($rows[0]['total_rows'] ?? 0);
        if ($rows === [] && $page > 1) {
            $count = $this->db->pdo()->prepare("SELECT COUNT(*) $from WHERE $where");
            $count->execute($params);
            $total = (int) $count->fetchColumn();
        }

        $tasks = $state === 'waiting' && $rows !== []
            ? $this->workQueueTasks($supplierId, array_column($rows, 'id'))
            : [];
        foreach ($rows as &$row) {
            $row['tasks'] = $tasks[$row['id']] ?? [];
        }
        unset($row);
        $insights = isset($filters['insights']) && in_array($state, ['waiting', 'intervention'], true)
            ? $this->workQueueInsights($from, $where, $params, $state === 'intervention')
            : null;
        return ['rows' => $rows, 'total' => $total, 'insights' => $insights];
    }

    /** @param list<int> $invoiceIds */
    private function workQueueTasks(int $supplierId, array $invoiceIds): array
    {
        $ids = implode(',', array_fill(0, count($invoiceIds), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT a.id, a.purchase_invoice_id, a.approver_user_id, a.workflow_group_id,
                 COALESCE(NULLIF(u.name, ''), u.email) AS approver_name, wg.name AS step_name, a.requested_at, a.last_reminder_at,
                 wr.procurement_match IS NOT NULL AS app_only
            FROM purchase_invoice_approvals a
            JOIN users u ON u.id = a.approver_user_id
            LEFT JOIN purchase_approval_workflow_groups wg ON wg.id = a.workflow_group_id AND wg.supplier_id = a.supplier_id
            LEFT JOIN purchase_approval_workflow_runs wr ON wr.id = wg.workflow_run_id AND wr.supplier_id = a.supplier_id
                AND wr.purchase_invoice_id = a.purchase_invoice_id
            WHERE a.supplier_id = ? AND a.purchase_invoice_id IN ($ids) AND a.status = 'pending'
            ORDER BY a.requested_at, a.id");
        $stmt->execute([$supplierId, ...$invoiceIds]);
        $tasks = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $task) {
            $tasks[$task['purchase_invoice_id']][] = [
                'id' => (int) $task['id'],
                'user_id' => (int) $task['approver_user_id'],
                'name' => (string) $task['approver_name'],
                'step' => $task['step_name'],
                'supports_handoff' => $task['workflow_group_id'] !== null && !$task['app_only'],
                'requested_at' => $task['requested_at'],
                'last_reminder_at' => $task['last_reminder_at'],
            ] + ($task['app_only'] ? ['app_only' => true] : []);
        }
        return $tasks;
    }

    private function workQueueInsights(string $from, string $where, array $params, bool $issues): array
    {
        $pdo = $this->db->pdo();
        $ownerRows = [];
        if (!$issues) {
            $owners = $pdo->prepare("SELECT u.id, COALESCE(NULLIF(u.name, ''), u.email) AS name,
                COUNT(DISTINCT pi.id) AS documents,
                COUNT(DISTINCT CASE WHEN pi.due_date < CURRENT_DATE THEN pi.id END) AS overdue,
                MAX(DATEDIFF(CURRENT_DATE, a.requested_at)) AS oldest_days
             $from
             JOIN purchase_invoice_approvals a ON a.supplier_id = pi.supplier_id AND a.purchase_invoice_id = pi.id AND a.status = 'pending'
             JOIN users u ON u.id = a.approver_user_id
             WHERE $where GROUP BY u.id, u.name, u.email
             ORDER BY overdue DESC, documents DESC, u.id LIMIT 10");
            $owners->execute($params);
            $ownerRows = $owners->fetchAll(PDO::FETCH_ASSOC);
        }
        $repeatOnly = $issues ? ' HAVING COUNT(*) > 1' : '';
        $vendors = $pdo->prepare("SELECT c.id, c.company_name AS name, COUNT(*) AS documents,
                SUM(pi.due_date < CURRENT_DATE) AS overdue,
                MAX(DATEDIFF(CURRENT_DATE, COALESCE(wr.started_at, pi.created_at))) AS oldest_days
             $from
             WHERE $where GROUP BY c.id, c.company_name $repeatOnly
             ORDER BY overdue DESC, documents DESC, c.id LIMIT 10");
        $vendors->execute($params);
        $serialize = static fn (array $row): array => [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'documents' => (int) $row['documents'],
            'overdue' => (int) $row['overdue'],
            'oldest_days' => max(0, (int) $row['oldest_days']),
        ];
        return ['owners' => array_map($serialize, $ownerRows),
            'vendors' => array_map($serialize, $vendors->fetchAll(PDO::FETCH_ASSOC))];
    }

    /** @return list<int> čekající schválení uživatele (akční položky) */
    public function pendingIdsForApprover(int $supplierId, int $userId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT id FROM purchase_invoice_approvals
              WHERE supplier_id = ? AND approver_user_id = ? AND status = 'pending'"
        );
        $stmt->execute([$supplierId, $userId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<int> zamítnuté koncepty (akční položka účetní) */
    public function rejectedInvoiceIds(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT id FROM purchase_invoices
              WHERE supplier_id = ? AND approval_status = 'rejected' AND status = 'draft'"
        );
        $stmt->execute([$supplierId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function isApproverOf(int $supplierId, int $userId, int $invoiceId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1 FROM purchase_invoice_approvals
              WHERE supplier_id = ? AND approver_user_id = ? AND purchase_invoice_id = ? LIMIT 1'
        );
        $stmt->execute([$supplierId, $userId, $invoiceId]);
        return $stmt->fetchColumn() !== false;
    }

    public function invoiceExists(int $supplierId, int $invoiceId): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT 1 FROM purchase_invoices WHERE id = ? AND supplier_id = ?');
        $stmt->execute([$invoiceId, $supplierId]);
        return $stmt->fetchColumn() !== false;
    }

    public function hasUnfinishedLegacyApproval(int $supplierId, int $invoiceId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT 1 FROM purchase_invoice_approvals a
              JOIN purchase_invoices pi ON pi.id = a.purchase_invoice_id AND pi.supplier_id = a.supplier_id
             WHERE a.supplier_id = ? AND a.purchase_invoice_id = ? AND a.workflow_group_id IS NULL
               AND (a.status = 'pending' OR (a.status = 'approved' AND pi.approval_status = 'approved'))
             LIMIT 1",
        );
        $stmt->execute([$supplierId, $invoiceId]);
        return $stmt->fetchColumn() !== false;
    }

    public function lockInvoice(int $supplierId, int $invoiceId): ?string
    {
        $stmt = $this->db->pdo()->prepare('SELECT status FROM purchase_invoices WHERE supplier_id = ? AND id = ? FOR UPDATE');
        $stmt->execute([$supplierId, $invoiceId]);
        $status = $stmt->fetchColumn();
        return $status === false ? null : (string) $status;
    }

    public function lockDecisionRow(int $supplierId, int $id): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT approval.purchase_invoice_id, approval.workflow_group_id, approval.approver_user_id,
                    approval.status, approval.token_hash, approval.token_expires_at
               FROM purchase_invoice_approvals approval
              WHERE approval.supplier_id = ? AND approval.id = ? FOR UPDATE',
        );
        $stmt->execute([$supplierId, $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @param list<int> $approvalIds @return list<array<string,mixed>> */
    public function pendingWorkflowRows(int $supplierId, array $approvalIds): array
    {
        if ($approvalIds === []) return [];

        $ids = implode(', ', array_fill(0, count($approvalIds), '?'));
        $select = str_replace('SELECT a.id,', 'SELECT a.id, a.token_hash,', self::ROW_SELECT);
        $stmt = $this->db->pdo()->prepare($select
            . " WHERE a.supplier_id = ? AND a.status = 'pending' AND a.workflow_group_id IS NOT NULL AND a.id IN ({$ids})");
        $stmt->execute([$supplierId, ...$approvalIds]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function maxRound(int $supplierId, int $invoiceId): int
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT COALESCE(MAX(round), 0) FROM purchase_invoice_approvals WHERE supplier_id = ? AND purchase_invoice_id = ?'
        );
        $stmt->execute([$supplierId, $invoiceId]);
        return (int) $stmt->fetchColumn();
    }

    public function create(
        int $supplierId,
        int $invoiceId,
        ?int $valueId,
        int $approverUserId,
        int $round,
        float $amountCzk,
        string $tokenHash,
        string $tokenExpiresAt,
        ?int $requestedBy,
        ?int $workflowGroupId = null,
    ): int {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO purchase_invoice_approvals
                (supplier_id, purchase_invoice_id, dimension_value_id, approver_user_id, round, status,
                 amount_czk, token_hash, token_expires_at, requested_at, requested_by, workflow_group_id)
             VALUES (?, ?, ?, ?, ?, \'pending\', ?, ?, ?, NOW(), ?, ?)'
        )->execute([
            $supplierId, $invoiceId, $valueId, $approverUserId, $round,
            round($amountCzk, 2), $tokenHash, $tokenExpiresAt, $requestedBy, $workflowGroupId,
        ]);
        return (int) $pdo->lastInsertId();
    }

    /**
     * @param list<array{group_id:int,dimension_value_id:?int,user_id:int,amount_czk:?float,token:?string,hash:?string,expires:?string}> $tasks
     * @return list<array{id:int,token:string}>
     */
    public function createWorkflowApprovals(int $supplierId, int $invoiceId, int $round, ?int $requesterId, array $tasks): array
    {
        if ($tasks === []) return [];

        $pdo = $this->db->pdo();
        $values = implode(', ', array_fill(0, count($tasks), "(?, ?, ?, ?, ?, 'pending', ?, ?, ?, NOW(), ?, ?)"));
        $parameters = [];
        $tokensByHash = [];
        foreach ($tasks as $task) {
            array_push(
                $parameters, $supplierId, $invoiceId, $task['dimension_value_id'], $task['user_id'], $round,
                $task['amount_czk'] ?? 0, $task['hash'], $task['expires'], $requesterId, $task['group_id'],
            );
            if ($task['hash'] !== null) $tokensByHash[$task['hash']] = $task['token'];
        }
        $pdo->prepare(
            'INSERT INTO purchase_invoice_approvals
                (supplier_id, purchase_invoice_id, dimension_value_id, approver_user_id, round, status,
                 amount_czk, token_hash, token_expires_at, requested_at, requested_by, workflow_group_id)
              VALUES ' . $values,
        )->execute($parameters);

        if ($tokensByHash === []) return [];

        $hashes = implode(', ', array_fill(0, count($tokensByHash), '?'));
        $stmt = $pdo->prepare(
            "SELECT id, token_hash FROM purchase_invoice_approvals
              WHERE supplier_id = ? AND purchase_invoice_id = ? AND token_hash IN ({$hashes}) ORDER BY id",
        );
        $stmt->execute([$supplierId, $invoiceId, ...array_keys($tokensByHash)]);
        return array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'token' => $tokensByHash[$row['token_hash']]],
            $stmt->fetchAll(PDO::FETCH_ASSOC),
        );
    }

    /**
     * Rozhodnutí — atomicky jen nad čekajícím řádkem. Souběžné kliknutí v aplikaci
     * a v e-mailu tak rozhodne právě jednou; druhý dostane false.
     */
    public function decideIfPending(
        int $supplierId,
        int $id,
        string $status,
        string $via,
        ?string $comment,
        ?string $expectedTokenHash = null,
    ): bool {
        $tokenCondition = $expectedTokenHash === null ? '' : ' AND token_hash = ? AND token_expires_at >= NOW()';
        $stmt = $this->db->pdo()->prepare(
            "UPDATE purchase_invoice_approvals
                SET status = ?, decided_at = NOW(), decided_via = ?, comment = ?
              WHERE id = ? AND supplier_id = ? AND status = 'pending'" . $tokenCondition
        );
        $params = [$status, $via, $comment, $id, $supplierId];
        if ($expectedTokenHash !== null) {
            $params[] = $expectedTokenHash;
        }
        $stmt->execute($params);
        return $stmt->rowCount() === 1;
    }

    /**
     * Zruší čekající schválení dokladu (vše, nebo jen vybraná id).
     *
     * @param list<int>|null $ids
     */
    public function cancelPending(int $supplierId, int $invoiceId, ?array $ids = null): int
    {
        $sql = "UPDATE purchase_invoice_approvals SET status = 'cancelled', decided_at = NOW()
                 WHERE supplier_id = ? AND purchase_invoice_id = ? AND status = 'pending'";
        $params = [$supplierId, $invoiceId];
        if ($ids !== null) {
            if ($ids === []) {
                return 0;
            }
            $sql .= ' AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            array_push($params, ...$ids);
        }
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    public function rotateToken(int $supplierId, int $id, string $tokenHash, string $expiresAt, bool $isReminder): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE purchase_invoice_approvals
                SET token_hash = ?, token_expires_at = ?'
                . ($isReminder ? ', reminders_sent = reminders_sent + 1, last_reminder_at = NOW()' : '') . "
              WHERE id = ? AND supplier_id = ? AND status = 'pending'"
        );
        $stmt->execute([$tokenHash, $expiresAt, $id, $supplierId]);
        return $stmt->rowCount() === 1;
    }

    public function setInvoiceStatus(int $supplierId, int $invoiceId, string $approvalStatus): void
    {
        $pdo = $this->db->pdo();
        if ($approvalStatus !== 'approved') {
            $pdo->prepare('UPDATE purchase_invoices SET approval_status = ? WHERE id = ? AND supplier_id = ?')
                ->execute([$approvalStatus, $invoiceId, $supplierId]);
            return;
        }

        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $update = $pdo->prepare(
                "UPDATE purchase_invoices SET approval_status = 'approved'
                  WHERE id = ? AND supplier_id = ? AND status = 'draft' AND NOT (approval_status <=> 'approved')"
            );
            $update->execute([$invoiceId, $supplierId]);
            if ($update->rowCount() === 1) {
                WebhookEvents::enqueue($pdo, $supplierId, WebhookEvents::PURCHASE_APPROVED, ['purchase_invoice_id' => $invoiceId]);
            }
            if ($own) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public function pendingCount(int $supplierId, int $invoiceId): int
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT COUNT(*) FROM purchase_invoice_approvals
              WHERE supplier_id = ? AND purchase_invoice_id = ? AND status = 'pending'"
        );
        $stmt->execute([$supplierId, $invoiceId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Kandidáti připomínky napříč firmami (cron): čekající, poslední kontakt starší
     * než N dní, pod limitem připomínek.
     *
     * @return list<array{id:int, supplier_id:int}>
     */
    public function reminderCandidates(int $minDays, int $maxReminders): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT a.id, a.supplier_id
               FROM purchase_invoice_approvals a
               JOIN purchase_invoices pi ON pi.id = a.purchase_invoice_id AND pi.supplier_id = a.supplier_id
              WHERE a.status = 'pending' AND pi.status = 'draft'
                AND NOT EXISTS (
                    SELECT 1 FROM purchase_approval_workflow_groups g
                    JOIN purchase_approval_workflow_runs r ON r.supplier_id = g.supplier_id AND r.id = g.workflow_run_id
                    WHERE g.supplier_id = a.supplier_id AND g.id = a.workflow_group_id AND r.procurement_match IS NOT NULL
                )
                AND a.reminders_sent < ?
                AND (COALESCE(a.last_reminder_at, a.requested_at) <= DATE_SUB(NOW(), INTERVAL ? DAY)
                    OR (a.workflow_group_id IS NOT NULL AND pi.due_date <= CURRENT_DATE + INTERVAL 2 DAY
                        AND COALESCE(a.last_reminder_at, a.requested_at) <= NOW() - INTERVAL 1 DAY
                        AND EXISTS (SELECT 1 FROM purchase_approval_workflow_settings s WHERE s.supplier_id = pi.supplier_id
                            AND JSON_VALUE(s.configuration, '$.managed') = 1)))
              ORDER BY a.supplier_id, a.id"
        );
        $stmt->execute([$maxReminders, $minDays]);
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'supplier_id' => (int) $r['supplier_id']],
            $stmt->fetchAll(PDO::FETCH_ASSOC));
    }
}
