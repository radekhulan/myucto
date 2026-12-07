<?php

declare(strict_types=1);

namespace MyInvoice\Action\Report;

use MyInvoice\Http\IsoDate;
use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Report\ExternalVatFilingService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * POST /api/reports/submissions/external — zapíše přiznání k DPH, kontrolní a souhrnná
 * hlášení podaná mimo MyÚčto za rozsah období ({@see ExternalVatFilingService}).
 *
 * Tělo: { forms: ['dphdp3','dphkh1','dphshv'], periodicity: 'monthly'|'quarterly',
 *         from: 'RRRR-MM', to: 'RRRR-MM', filed_on?: 'RRRR-MM-DD', note: string }
 */
final class TaxSubmissionExternalAction
{
    public function __construct(private readonly ExternalVatFilingService $service) {}

    public function __invoke(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::canManageTaxSubmissionEvidence($request)) {
            return Json::error($response, 'forbidden', 'Nemáš oprávnění zapisovat podání.', 403);
        }
        $supplierId = SupplierGuard::currentId($request);
        $body = (array) ($request->getParsedBody() ?? []);
        $forms = $body['forms'] ?? null;
        if (!is_array($forms) || !array_is_list($forms) || array_filter($forms, static fn ($f): bool => !is_string($f)) !== []) {
            return Json::error($response, 'validation_failed', 'forms musí být seznam kódů výkazů.', 422);
        }
        $filedOn = $body['filed_on'] ?? null;
        if (!IsoDate::isValidOptional($filedOn)) {
            return Json::error($response, 'validation_failed', 'Datum podání zadejte jako RRRR-MM-DD.', 422);
        }
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $userId = (int) ($user['id'] ?? 0) ?: null;
        $server = $request->getServerParams();
        try {
            $result = $this->service->record(
                $supplierId,
                $forms,
                (string) ($body['periodicity'] ?? ''),
                (string) ($body['from'] ?? ''),
                (string) ($body['to'] ?? ''),
                $filedOn === '' ? null : $filedOn,
                is_string($body['note'] ?? null) ? $body['note'] : '',
                $userId,
                ['ip' => $server['REMOTE_ADDR'] ?? null, 'user_agent' => $request->getHeaderLine('User-Agent') ?: null],
            );
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        }
        return Json::ok($response, $result);
    }
}
