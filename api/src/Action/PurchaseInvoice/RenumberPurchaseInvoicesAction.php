<?php

declare(strict_types=1);

namespace MyInvoice\Action\PurchaseInvoice;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\PurchaseInvoice\PurchaseInvoiceRenumberService;
use MyInvoice\Service\Renumber\PurchaseDocumentSeriesRenumberService;
use MyInvoice\Service\Renumber\PurchaseRenumberKhWarnings;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * GET  /api/purchase-invoices/renumber?period=2026-10&date_basis=received  náhled přečíslování měsíce
 * POST /api/purchase-invoices/renumber {period, date_basis}                 přečíslování měsíce
 *
 * date_basis = issue (datum vystavení) | received (datum přijetí) | tax (DUZP). Bez něj
 * platí nastavení firmy „Číslovat přijaté doklady podle data“, provedené přečíslování
 * zvolené datum do nastavení uloží.
 *
 * Interní plumbing (není ve veřejném API). Klient přečíslovat nesmí, interní čísla
 * spravuje účetní.
 */
final class RenumberPurchaseInvoicesAction
{
    public function __construct(
        private readonly PurchaseInvoiceRenumberService $service,
        private readonly PurchaseDocumentSeriesRenumberService $selected,
        private readonly PurchaseRenumberKhWarnings $khWarnings,
    ) {}

    public function preview(Request $request, Response $response): Response
    {
        if (RequestAuthorization::isClientType($request)) {
            return Json::error($response, 'forbidden', 'Přečíslování dokladů je vyhrazeno účetní.', 403);
        }
        $query = $request->getQueryParams();
        $period = (string) ($query['period'] ?? '');
        try {
            $supplierId = SupplierGuard::currentId($request);
            $plan = self::hasScope($query)
                ? self::seriesPlan($this->selected->preview($supplierId, $period, self::scope($query)))
                : $this->service->preview($supplierId, $period, self::basis($query));
            return Json::ok($response, $this->khWarnings->annotate($supplierId, $plan));
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 400);
        }
    }

    public function renumber(Request $request, Response $response): Response
    {
        if (RequestAuthorization::isClientType($request)) {
            return Json::error($response, 'forbidden', 'Přečíslování dokladů je vyhrazeno účetní.', 403);
        }
        $body = (array) ($request->getParsedBody() ?? []);
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        try {
            $supplierId = SupplierGuard::currentId($request);
            $period = (string) ($body['period'] ?? '');
            $userId = isset($user['id']) ? (int) $user['id'] : null;
            $plan = self::hasScope($body)
                ? self::seriesPlan($this->selected->renumber($supplierId, $period, self::scope($body), $userId))
                : $this->service->renumber($supplierId, $period, $userId, self::basis($body), isset($body['plan_hash']) ? (string) $body['plan_hash'] : null);
            return Json::ok($response, $this->khWarnings->annotate($supplierId, $plan));
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 400);
        } catch (\DomainException $e) {
            return Json::error($response, 'period_locked', $e->getMessage(), 409);
        }
    }

    /** @param array<string,mixed> $input */
    private static function basis(array $input): ?string
    {
        $basis = $input['date_basis'] ?? null;
        if ($basis === null || $basis === '') {
            return null;
        }
        // Neplatná hodnota (i pole) skončí validační chybou služby.
        return is_scalar($basis) ? (string) $basis : '?';
    }

    private static function hasScope(array $input): bool
    {
        return isset($input['period_to']) || isset($input['number_series_id']);
    }

    private static function scope(array $input): array
    {
        return array_intersect_key($input, array_flip(['period_to', 'number_series_id', 'plan_hash'])) + ['date_basis' => self::basis($input)];
    }

    private static function seriesPlan(array $plan): array
    {
        $plan['date_basis'] = $plan['scope']['date_basis'];
        foreach ($plan['changes'] as &$row) {
            $row['new_varsymbol'] = $row['new_number'];
        }
        unset($row);
        return $plan;
    }
}
