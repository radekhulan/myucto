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
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalException;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalWorkflowConfiguration;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PurchaseApprovalWorkflowSettingsAction
{
    public function __construct(
        private readonly Connection $db,
        private readonly PurchaseApprovalWorkflowSettingsRepository $settings,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
    ) {}

    public function get(Request $request, Response $response): Response
    {
        if ($denied = $this->deny($request, $response)) return $denied;
        $supplierId = SupplierGuard::currentId($request);
        return Json::ok($response, $this->settings->get($supplierId) + $this->lookups($supplierId));
    }

    public function save(Request $request, Response $response): Response
    {
        if ($denied = $this->deny($request, $response)) return $denied;
        $supplierId = SupplierGuard::currentId($request);
        $body = (array) ($request->getParsedBody() ?? []);
        $users = $this->settings->approvers($supplierId);
        $dimensions = $this->settings->dimensionValues($supplierId);
        try {
            $configuration = PurchaseApprovalWorkflowConfiguration::validate($body, $users, $dimensions);
            $this->persist($request, $supplierId, $configuration);
        } catch (PurchaseApprovalException $exception) {
            return Json::error($response, $exception->errorCode, $exception->getMessage(), $exception->httpStatus, $exception->details);
        }

        $configuration['revision']++;
        return Json::ok($response, $configuration + [
            'users' => array_values($users), 'dimension_values' => array_values($dimensions),
            'document_kinds' => PurchaseApprovalWorkflowConfiguration::DOCUMENT_KINDS,
        ]);
    }

    private function persist(Request $request, int $supplierId, array $configuration): void
    {
        $pdo = $this->db->pdo();
        $own = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();
        try {
            if (!$this->settings->save($supplierId, $configuration)) {
                throw new PurchaseApprovalException('workflow_settings_changed', 'Nastavení se mezitím změnilo. Načtěte aktuální verzi.', 409);
            }
            $this->logger->log(
                'purchase_approval.workflow_settings_saved',
                (int) ($request->getAttribute(AuthMiddleware::ATTR_USER, [])['id'] ?? 0) ?: null,
                'supplier',
                $supplierId,
                ['revision' => $configuration['revision'] + 1, 'enabled' => $configuration['enabled']],
                $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
                $request->getHeaderLine('User-Agent'),
                $supplierId,
            );
            if ($own) $pdo->commit();
        } finally {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
        }
    }

    private function lookups(int $supplierId): array
    {
        return [
            'users' => array_values($this->settings->approvers($supplierId)),
            'dimension_values' => array_values($this->settings->dimensionValues($supplierId)),
            'document_kinds' => PurchaseApprovalWorkflowConfiguration::DOCUMENT_KINDS,
        ];
    }

    private function deny(Request $request, Response $response): ?Response
    {
        if (!RequestAuthorization::isSessionAuth($request)) return Json::sessionRequired($response);
        return SupplierGuard::currentId($request) > 0 && !RequestAuthorization::isClientType($request)
            && RequestAuthorization::allows($request, 'settings.company.write', AccessLevel::WRITE)
            ? null
            : Json::error($response, 'forbidden_permission', 'Nastavení schvalovacích cest není dostupné.', 403);
    }
}
