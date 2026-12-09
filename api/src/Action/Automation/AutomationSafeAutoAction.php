<?php

declare(strict_types=1);

namespace MyInvoice\Action\Automation;

use MyInvoice\Http\Json;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountingModeRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Automation\SafeAutoModeService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** Automatický režim pro bezpečné kategorie pravidel aktivní firmy. */
final class AutomationSafeAutoAction
{
    public function __construct(
        private readonly SafeAutoModeService $safeAuto,
        private readonly AccountingModeRepository $modes,
    ) {}

    public function list(Request $request, Response $response): Response
    {
        $supplierId = (int) $request->getAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, 0);
        if (!$this->modes->hasDoubleEntry($supplierId)) {
            return Json::ok($response, ['items' => []]);
        }
        return Json::ok($response, ['items' => $this->safeAuto->candidates($supplierId)]);
    }

    public function enable(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::allows($request, 'bank.rules', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'Pro tuto akci nemáte oprávnění.', 403);
        }
        $supplierId = (int) $request->getAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, 0);
        $userId = (int) (((array) $request->getAttribute(AuthMiddleware::ATTR_USER, []))['id'] ?? 0);
        try {
            return Json::ok($response, $this->safeAuto->enable($supplierId, (int) ($args['id'] ?? 0), $userId > 0 ? $userId : null));
        } catch (\DomainException $e) {
            return $e->getMessage() === 'policy_not_auto'
                ? Json::error($response, 'policy_not_auto', 'Politika automatického zaúčtování firmy pro tuto kategorii automatiku nepovoluje.', 409)
                : Json::error($response, 'not_safe_candidate', 'Pravidlo nesplňuje podmínky pro automatický režim.', 409);
        }
    }
}
