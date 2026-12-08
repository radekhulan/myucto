<?php

declare(strict_types=1);

namespace MyInvoice\Action\Report;

use MyInvoice\Http\IsoDate;
use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Report\ExternalVatFilingService;
use MyInvoice\Service\Report\VatClearingPreviewChanged;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * POST /api/reports/submissions/external — zapíše přiznání k DPH, kontrolní a souhrnná
 * hlášení podaná mimo MyÚčto za rozsah období ({@see ExternalVatFilingService}).
 *
 * Tělo: { forms: ['dphdp3','dphkh1','dphshv'], periodicity: 'monthly'|'quarterly',
 *         from: 'RRRR-MM', to: 'RRRR-MM', filed_on?: 'RRRR-MM-DD', note: string,
 *         clearing?: {periodKey: bool}, declared?: {periodKey: částka}, preview_hash?: string }
 *
 * GET /api/reports/submissions/external/preview?forms[]=&periodicity=&from=&to= : náhled
 * vyrovnání DPH po obdobích. `can_post` říká, zda uživatel smí vyrovnání zaúčtovat;
 * bez práva se výběr nezaúčtuje a nález převezme kontrola uzávěrky.
 */
final class TaxSubmissionExternalAction
{
    public function __construct(private readonly ExternalVatFilingService $service) {}

    public function preview(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::canManageTaxSubmissionEvidence($request)) {
            return Json::error($response, 'forbidden', 'Nemáš oprávnění zapisovat podání.', 403);
        }
        $query = $request->getQueryParams();
        $forms = $query['forms'] ?? ['dphdp3'];
        if (is_string($forms)) {
            $forms = explode(',', $forms);
        }
        if (!is_array($forms) || array_filter($forms, static fn ($f): bool => !is_string($f)) !== []) {
            return Json::error($response, 'validation_failed', 'forms musí být seznam kódů výkazů.', 422);
        }
        try {
            $result = $this->service->preview(
                SupplierGuard::currentId($request),
                array_values($forms),
                (string) ($query['periodicity'] ?? ''),
                (string) ($query['from'] ?? ''),
                (string) ($query['to'] ?? ''),
            );
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        }
        return Json::ok($response, $result + ['can_post' => RequestAuthorization::canPostVatClearing($request)]);
    }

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
                null,
                [
                    'clearing'     => $body['clearing'] ?? [],
                    'declared'     => $body['declared'] ?? [],
                    'preview_hash' => is_string($body['preview_hash'] ?? null) ? $body['preview_hash'] : null,
                    'can_post'     => RequestAuthorization::canPostVatClearing($request),
                ],
            );
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        } catch (VatClearingPreviewChanged $e) {
            return Json::error($response, 'preview_changed', $e->getMessage(), 409);
        } catch (PostingException $e) {
            // Zúčtování selhalo (zavřené období, spárovaný doklad …): zápis podání se
            // odvolal celý, aby podání nezůstalo bez vyrovnání, které uživatel vybral.
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
        }
        return Json::ok($response, $result);
    }
}
