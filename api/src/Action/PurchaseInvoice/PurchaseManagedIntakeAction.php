<?php

declare(strict_types=1);

namespace MyInvoice\Action\PurchaseInvoice;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\PurchaseManagedIntakeRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\PurchaseInvoice\PurchaseInvoiceSubmissionException;
use MyInvoice\Service\PurchaseInvoice\PurchaseManagedIntake;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PurchaseManagedIntakeAction
{
    public function __construct(
        private readonly PurchaseManagedIntakeRepository $repository,
        private readonly PurchaseManagedIntake $intake,
    ) {}

    public function evidence(Request $request, Response $response, array $args): Response
    {
        if ($denied = $this->deny($request, $response, requireManaged: false)) return $denied;
        $supplierId = SupplierGuard::currentId($request);
        $result = $this->intake->evidence($supplierId, (int) $args['id']);
        if ($result === null) return Json::error($response, 'not_found', 'Podání nebylo nalezeno.', 404);
        if (!$this->repository->enabled($supplierId) && !$result['parent_id'] && $result['attachments'] === []) {
            return $this->disabled($response);
        }
        return Json::ok($response, $result);
    }

    public function invoice(Request $request, Response $response, array $args): Response
    {
        if ($denied = $this->deny($request, $response)) return $denied;
        if (!RequestAuthorization::allows($request, 'purchase_invoices', AccessLevel::READ)) {
            return Json::error($response, 'forbidden_permission', 'Doklad není dostupný.', 403);
        }
        $supplierId = SupplierGuard::currentId($request);
        $cases = $this->repository->invoiceEvidence($supplierId, (int) $args['id']);
        return Json::ok($response, ['cases' => $cases]);
    }

    public function attachment(Request $request, Response $response, array $args): Response
    {
        if ($denied = $this->deny($request, $response, write: true, requireManaged: false)) return $denied;
        $supplierId = SupplierGuard::currentId($request);
        $body = (array) ($request->getParsedBody() ?? []);
        $kind = $body['kind'] ?? null;
        if (!array_key_exists('kind', $body) || !in_array($kind, [null, 'supporting', 'representation'], true)) {
            return Json::error($response, 'invalid_intake_attachment', 'Vyberte typ přílohy.', 422);
        }
        if ($kind !== null && !$this->repository->enabled($supplierId)) return $this->disabled($response);
        $id = (int) $args['id'];
        $user = $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        try {
            $this->intake->link($supplierId, $id, (int) $args['attachmentId'], $kind, (int) ($user['id'] ?? 0) ?: null);
        } catch (PurchaseInvoiceSubmissionException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
        }
        return Json::ok($response, $this->intake->evidence($supplierId, $id));
    }

    public function getSettings(Request $request, Response $response): Response
    {
        if ($denied = $this->deny($request, $response, settings: true)) return $denied;
        return Json::ok($response, $this->repository->settings(SupplierGuard::currentId($request)));
    }

    public function saveSettings(Request $request, Response $response): Response
    {
        if ($denied = $this->deny($request, $response, settings: true)) return $denied;
        $supplierId = SupplierGuard::currentId($request);
        $body = (array) ($request->getParsedBody() ?? []);
        $sources = $body['permitted_sources'] ?? null;
        $limit = $body['monthly_limit'] ?? null;
        if (!is_array($sources) || !array_is_list($sources) || count($sources) > count(PurchaseManagedIntakeRepository::SOURCES)
            || array_filter($sources, static fn ($value) => !in_array($value, PurchaseManagedIntakeRepository::SOURCES, true)) !== []
            || ($limit !== null && (!is_int($limit) || $limit < 0 || $limit > 100000))) {
            return Json::error($response, 'invalid_intake_ai_settings', 'Zkontrolujte zdroje a měsíční limit (0 až 100 000).', 422);
        }
        $this->repository->saveSettings($supplierId, array_unique($sources), $limit);
        return Json::ok($response, $this->repository->settings($supplierId));
    }

    private function deny(Request $request, Response $response, bool $write = false, bool $settings = false, bool $requireManaged = true): ?Response
    {
        $permission = $settings ? 'settings.company.write' : 'documents.inbox';
        $access = $settings || $write ? AccessLevel::WRITE : AccessLevel::READ;
        if (!RequestAuthorization::actsAsSession($request) || RequestAuthorization::isClientType($request)
            || !RequestAuthorization::allows($request, $permission, $access)) {
            return Json::error($response, 'forbidden_permission', 'Podatelna není dostupná.', 403);
        }
        return $requireManaged && !$this->repository->enabled(SupplierGuard::currentId($request)) ? $this->disabled($response) : null;
    }

    private function disabled(Response $response): Response
    {
        return Json::error($response, 'managed_intake_disabled', 'Řízený oběh dokladů není aktivní.', 404);
    }
}
