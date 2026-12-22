<?php

declare(strict_types=1);

namespace MyInvoice\Action\PurchaseInvoice\Approval;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\PurchaseApprovalWorkflowSettingsRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use PDO;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PurchaseApprovalPendingNotificationsAction
{
    public function __construct(
        private readonly Connection $db,
        private readonly PurchaseApprovalWorkflowSettingsRepository $settings,
    ) {}

    public function __invoke(Request $request, Response $response): Response
    {
        $supplierId = SupplierGuard::currentId($request);
        $userId = (int) ($request->getAttribute(AuthMiddleware::ATTR_USER, [])['id'] ?? 0);
        if ($supplierId <= 0 || $userId <= 0 || !RequestAuthorization::actsAsSession($request)
            || RequestAuthorization::isClientType($request)
            || !RequestAuthorization::allows($request, 'purchase_invoices.approve', AccessLevel::READ)) {
            return Json::error($response, 'forbidden_permission', 'Schvalování dokladů není pro tuto roli dostupné.', 403);
        }

        $managed = $this->settings->options($supplierId)['managed'];
        $ids = [];
        if ($managed) {
            $stmt = $this->db->pdo()->prepare(
                "SELECT a.id FROM purchase_invoice_approvals a
                  WHERE a.supplier_id = ? AND a.approver_user_id = ? AND a.status = 'pending'"
            );
            $stmt->execute([$supplierId, $userId]);
            $ids = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        }
        return Json::ok($response, ['supplier_id' => $supplierId, 'user_id' => $userId, 'managed' => $managed, 'task_ids' => $ids]);
    }
}
