<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice\Approval;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\DimensionRepository;
use MyInvoice\Repository\PurchaseApprovalWorkflowSettingsRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use PDO;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PurchaseApprovalWorkflowAlerts
{
    public function __construct(private readonly Connection $db) {}

    /** @return array{accountant:bool,approver:bool} */
    public static function audience(Request $request): array
    {
        $staff = RequestAuthorization::actsAsSession($request) && !RequestAuthorization::isClientType($request);
        return [
            'accountant' => $staff && RequestAuthorization::allows($request, 'purchase_invoices', AccessLevel::WRITE),
            'approver' => $staff && RequestAuthorization::allows($request, 'purchase_invoices.approve', AccessLevel::READ),
        ];
    }

    /** @param array{accountant?:bool,approver?:bool} $audience */
    public function forCompany(int $supplierId, int $userId, array $audience): array
    {
        $accountant = $audience['accountant'] ?? false;
        $approver = $audience['approver'] ?? false;
        if ($userId <= 0 || (!$accountant && !$approver)) return [];
        $settings = new PurchaseApprovalWorkflowSettingsRepository($this->db, new DimensionRepository($this->db));
        if (!$settings->options($supplierId)['managed']) return [];

        $items = [];
        $pdo = $this->db->pdo();
        $threads = $pdo->prepare(
            "SELECT COUNT(DISTINCT d.purchase_invoice_id) AS documents, MIN(d.purchase_invoice_id) AS first_invoice
              FROM purchase_approval_discussions d
              JOIN purchase_invoices pi ON pi.id = d.purchase_invoice_id AND pi.supplier_id = d.supplier_id
              WHERE d.supplier_id = ? AND d.resolved_at IS NULL AND pi.status <> 'cancelled'
                AND ((d.assigned_to = ? AND d.answered_at IS NULL) OR (d.asked_by = ? AND d.answered_at IS NOT NULL)
                    OR (? = 1 AND d.target_accounting = 1 AND d.answered_at IS NULL AND NOT (d.asked_by <=> ?)))",
        );
        $threads->execute([$supplierId, $userId, $userId, (int) $accountant, $userId]);
        $discussion = $threads->fetch(PDO::FETCH_ASSOC);
        if ((int) $discussion['documents'] > 0) {
            $items[] = [
                'type' => 'purchase_workflow_discussion', 'severity' => 'medium',
                'title' => 'Interní dotazy k dokladům', 'hint' => 'Otevřené dotazy nebo doručené odpovědi čekají na vaši reakci.',
                'link' => '/purchase-approvals?question_invoice=' . (int) $discussion['first_invoice'],
                'count' => (int) $discussion['documents'], 'dismissible' => false,
            ];
        }

        $overdue = $pdo->prepare(
            "SELECT COUNT(DISTINCT pi.id)
               FROM purchase_invoices pi
               JOIN purchase_invoice_approvals a ON a.supplier_id = pi.supplier_id AND a.purchase_invoice_id = pi.id
               JOIN purchase_approval_workflow_groups g ON g.supplier_id = a.supplier_id AND g.id = a.workflow_group_id AND g.status = 'active'
               JOIN purchase_approval_workflow_runs r ON r.supplier_id = g.supplier_id AND r.id = g.workflow_run_id AND r.status = 'pending'
              WHERE pi.supplier_id = ? AND pi.status = 'draft' AND pi.approval_status = 'pending'
                AND pi.due_date < CURRENT_DATE AND a.status = 'pending' AND (? = 1 OR a.approver_user_id = ?)",
        );
        $overdue->execute([$supplierId, (int) $accountant, $userId]);
        $count = (int) $overdue->fetchColumn();
        if ($count > 0) {
            $items[] = [
                'type' => 'purchase_workflow_overdue', 'severity' => 'high',
                'title' => 'Schvalování po splatnosti', 'hint' => 'Otevřete čekající doklady podle splatnosti.',
                'link' => $accountant ? '/purchase-approvals?work=waiting&due=overdue' : '/purchase-approvals',
                'count' => $count, 'dismissible' => false,
            ];
        }
        return $items;
    }
}
