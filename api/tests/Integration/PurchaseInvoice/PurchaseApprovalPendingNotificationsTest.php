<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\PurchaseInvoice;

use MyInvoice\Action\PurchaseInvoice\Approval\PurchaseApprovalPendingNotificationsAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\PurchaseApprovalWorkflowSettingsRepository;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Tests\Integration\Stock\StockTestCase;
use PHPUnit\Framework\Attributes\Group;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

#[Group('integration')]
final class PurchaseApprovalPendingNotificationsTest extends StockTestCase
{
    public function testSnapshotReturnsOnlyOwnPendingIdsInManagedCompany(): void
    {
        $company = $this->createSupplier();
        $other = $this->createSupplier();
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        $addUser = $pdo->prepare(
            "INSERT INTO users (email, password_hash, name, role_id, locale, is_active)
             SELECT ?, 'disabled-test-password', 'Testovací schvalovatel', id, 'cs', 1 FROM roles WHERE system_key = 'readonly'"
        );
        $addUser->execute(['flow-notifications-' . uniqid() . '@example.invalid']);
        $otherUser = (int) $pdo->lastInsertId();
        self::assertGreaterThan(0, $otherUser);

        $settings = $this->container->get(PurchaseApprovalWorkflowSettingsRepository::class);
        self::assertTrue($settings->save($company, ['revision' => 0, 'managed' => true]));
        $invoice = $this->purchaseInvoice($company, $this->client($company), ['status' => 'draft']);
        $otherInvoice = $this->purchaseInvoice($other, $this->client($other), ['status' => 'draft']);
        $insert = $pdo->prepare(
            'INSERT INTO purchase_invoice_approvals (supplier_id, purchase_invoice_id, approver_user_id, status) VALUES (?, ?, ?, ?)'
        );
        $insert->execute([$company, $invoice, $this->userId, 'pending']);
        $ownId = $pdo->lastInsertId();
        $insert->execute([$company, $invoice, $this->userId, 'approved']);
        $insert->execute([$company, $invoice, $otherUser, 'pending']);
        $insert->execute([$other, $otherInvoice, $this->userId, 'pending']);

        $action = $this->container->get(PurchaseApprovalPendingNotificationsAction::class);
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/purchase-invoice-approvals/notification-snapshot')
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $company);
        $response = $action($request, new Response());
        self::assertSame(200, $response->getStatusCode());
        self::assertSame([
            'supplier_id' => $company, 'user_id' => $this->userId, 'managed' => true, 'task_ids' => [$ownId],
        ], json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR));

        $unmanaged = $action($request->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $other), new Response());
        self::assertSame([
            'supplier_id' => $other, 'user_id' => $this->userId, 'managed' => false, 'task_ids' => [],
        ], json_decode((string) $unmanaged->getBody(), true, flags: JSON_THROW_ON_ERROR));
        $noPermission = $request->withAttribute('auth.effective_role', new EffectiveRole(1, 'Test', 'staff', true, []));
        self::assertSame(403, $action($noPermission, new Response())->getStatusCode());
    }
}
