<?php

declare(strict_types=1);

namespace MyInvoice\Action\PurchaseInvoice\Approval;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\PurchaseApprovalWorkflowSettingsRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Procurement\ProcurementSettings;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalException;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalWorkflowConfiguration;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalWorkflowPlanner;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalWorkflowSimulation;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PurchaseApprovalWorkflowSettingsAction
{
    public function __construct(
        private readonly Connection $db,
        private readonly PurchaseApprovalWorkflowSettingsRepository $settings,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        private readonly PurchaseApprovalWorkflowPlanner $planner,
        private readonly ProcurementSettings $procurement,
    ) {}

    public function get(Request $request, Response $response): Response
    {
        if ($denied = $this->deny($request, $response)) return $denied;
        $supplierId = SupplierGuard::currentId($request);
        $settings = $this->settings->get($supplierId);
        return Json::ok($response, $settings + $this->lookups($supplierId, $settings));
    }

    public function save(Request $request, Response $response): Response
    {
        if ($denied = $this->deny($request, $response)) return $denied;
        $supplierId = SupplierGuard::currentId($request);
        $body = (array) ($request->getParsedBody() ?? []);
        try {
            $current = $this->settings->get($supplierId);
            if ($current['managed'] && !array_key_exists('managed', $body)) {
                throw new PurchaseApprovalException('workflow_settings_changed', 'Načtěte aktuální nastavení řízeného oběhu.', 409);
            }
            $lookups = $this->lookups($supplierId, $current);
            $configuration = $current['managed'] && ($body['managed'] ?? null) === false
                ? ['revision' => $body['revision'] ?? null, 'managed' => false] + $current
                : $this->validateConfiguration($supplierId, $body, $lookups);
            $saved = $this->persist($request, $supplierId, $configuration, $current);
        } catch (PurchaseApprovalException $exception) {
            return Json::error($response, $exception->errorCode, $exception->getMessage(), $exception->httpStatus, $exception->details);
        }

        return Json::ok($response, $saved + array_replace($lookups, ['document_kinds' => $this->documentKinds($supplierId, $saved)]));
    }

    public function history(Request $request, Response $response): Response
    {
        if ($denied = $this->deny($request, $response)) return $denied;
        return Json::ok($response, ['history' => $this->settings->history(SupplierGuard::currentId($request))]);
    }

    public function simulate(Request $request, Response $response): Response
    {
        if ($denied = $this->deny($request, $response)) return $denied;
        $supplierId = SupplierGuard::currentId($request);
        $body = (array) ($request->getParsedBody() ?? []);
        $source = array_intersect_key($body, array_flip(['invoice_id', 'sample_size', 'model']));
        if (count($source) !== 1 || !is_array($body['configuration'] ?? null)) {
            return Json::error($response, 'invalid_workflow_simulation', 'Vyberte jeden zdroj dat a přiložte nastavení schvalování.', 422);
        }
        $isModel = array_key_exists('model', $source);
        if (!$isModel && !RequestAuthorization::allows($request, 'purchase_invoices', AccessLevel::READ)) {
            return Json::error($response, 'forbidden_permission', 'Doklady pro simulaci nejsou dostupné.', 403);
        }
        $invoiceId = $body['invoice_id'] ?? null;
        $sampleSize = $body['sample_size'] ?? null;
        if ((array_key_exists('invoice_id', $source) && (!is_int($invoiceId) || $invoiceId < 1))
            || (array_key_exists('sample_size', $source) && (!is_int($sampleSize) || $sampleSize < 1 || $sampleSize > 30))
            || ($isModel && !is_array($body['model']))) {
            return Json::error($response, 'invalid_workflow_simulation', 'Zadejte platný doklad, model nebo velikost vzorku 1 až 30.', 422);
        }

        try {
            $current = $this->settings->get($supplierId);
            $lookups = $this->lookups($supplierId, $current);
            $proposed = $this->validateConfiguration($supplierId, $body['configuration'], $lookups);
            $model = null;
            if ($isModel) {
                $vendor = $body['model']['vendor_id'] ?? null;
                $model = PurchaseApprovalWorkflowConfiguration::simulationModel(
                    $body['model'], array_column($lookups['dimension_values'], null, 'id'),
                    $this->settings->vendorIds($supplierId, is_int($vendor) && $vendor > 0 ? [$vendor] : []),
                );
            }
            $results = [];
            $ids = $sampleSize === null ? [$invoiceId] : $this->settings->recentInvoices($supplierId, $sampleSize);
            foreach ($ids as $id) {
                $result = $this->planner->compare($supplierId, $current, $proposed, $id, $model);
                if ($result !== null) $results[] = $result;
            }
            if ($invoiceId !== null && $results === []) {
                return Json::error($response, 'invoice_not_found', 'Doklad pro simulaci nebyl nalezen.', 404);
            }
            return Json::ok($response, [
                'results' => $results, 'analysis' => PurchaseApprovalWorkflowSimulation::summarize($results, $proposed['rules']),
            ]);
        } catch (PurchaseApprovalException $exception) {
            return Json::error($response, $exception->errorCode, $exception->getMessage(), $exception->httpStatus, $exception->details);
        }
    }

    private function validateConfiguration(int $supplierId, array $body, array $lookups): array
    {
        $rules = $body['rules'] ?? null;
        $vendorIds = [];
        if (is_array($rules) && count($rules) <= 80) {
            foreach ($rules as $rule) {
                $vendor = $rule['vendor_id'] ?? null;
                if (is_int($vendor) && $vendor > 0) $vendorIds[$vendor] = $vendor;
            }
        }
        return PurchaseApprovalWorkflowConfiguration::validate(
            $body, array_column($lookups['users'], null, 'id'), array_column($lookups['dimension_values'], null, 'id'),
            array_column($lookups['dimension_types'], null, 'id'), $this->settings->vendorIds($supplierId, array_values($vendorIds)),
        );
    }

    private function persist(Request $request, int $supplierId, array $configuration, array $current): array
    {
        $pdo = $this->db->pdo();
        return TransactionFailure::retrying($pdo, function () use ($pdo, $request, $supplierId, $configuration, $current): array {
            $own = !$pdo->inTransaction();
            if ($own) $pdo->beginTransaction();
            try {
                if ($current['managed'] && !$configuration['managed'] && $this->procurement->get($supplierId, true)['enabled']) {
                    throw new PurchaseApprovalException(
                        'procurement_requires_managed_flow', 'Nejdříve vypněte řízený nákup v nastavení nákupu.', 409,
                    );
                }
                if ($current['revision'] !== $configuration['revision'] || !$this->settings->save($supplierId, $configuration)) {
                    throw new PurchaseApprovalException('workflow_settings_changed', 'Nastavení se mezitím změnilo. Načtěte aktuální verzi.', 409);
                }
                $saved = $this->settings->get($supplierId);
                $this->logger->log(
                    PurchaseApprovalWorkflowSettingsRepository::AUDIT_ACTION,
                    (int) ($request->getAttribute(AuthMiddleware::ATTR_USER, [])['id'] ?? 0) ?: null,
                    'supplier',
                    $supplierId,
                    ['revision' => $saved['revision'], 'enabled' => $saved['enabled'], 'managed' => $saved['managed'],
                        'configuration' => $saved, 'previous_configuration' => $current],
                    $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
                    $request->getHeaderLine('User-Agent'),
                    $supplierId,
                );
                if ($own) $pdo->commit();
                return $saved;
            } finally {
                if ($own && $pdo->inTransaction()) $pdo->rollBack();
            }
        });
    }

    private function lookups(int $supplierId, array $settings): array
    {
        return [
            'users' => array_values($this->settings->approvers($supplierId)),
            'dimension_values' => array_values($this->settings->dimensionValues($supplierId)),
            'dimension_types' => array_values($this->settings->dimensionTypes($supplierId)),
            'document_kinds' => $this->documentKinds($supplierId, $settings),
        ];
    }

    private function documentKinds(int $supplierId, array $settings): array
    {
        $procurement = $this->procurement->get($supplierId);
        $used = array_column($settings['rules'], 'document_kind');
        $kinds = PurchaseApprovalWorkflowConfiguration::INVOICE_DOCUMENT_KINDS;
        if ($procurement['enabled'] || in_array('order', $used, true)) $kinds[] = 'order';
        if (($procurement['enabled'] && $procurement['contracts_enabled']) || in_array('contract', $used, true)) $kinds[] = 'contract';
        return $kinds;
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
