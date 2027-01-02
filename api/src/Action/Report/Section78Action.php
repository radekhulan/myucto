<?php

declare(strict_types=1);

namespace MyInvoice\Action\Report;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Http\TenantReferenceGuard;
use MyInvoice\Repository\AssetRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Accounting\AssetSale\AssetSaleVatAdjustmentService;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Report\DphPriznaniBuilder;
use MyInvoice\Service\Report\VatDeductionAdjustmentService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * § 78 a 78a ZDPH: každoroční úprava odpočtu u dlouhodobého majetku (ř. 60).
 *
 *   GET    /api/reports/s78?year=2026      rozpis roku, koeficient, součet a nezaevidované karty
 *   GET    /api/reports/s78/asset/{id}     údaje karty pro předvyplnění formuláře
 *   POST   /api/reports/s78                zaeviduje majetek
 *   PUT    /api/reports/s78/{id}/ratio     { year, ratio_pct|null } nárok podle skutečného použití
 *   DELETE /api/reports/s78/{id}
 *
 * Prodej majetku ve lhůtě řeší karta majetku (§ 78d).
 */
final class Section78Action
{
    public function __construct(
        private readonly VatDeductionAdjustmentService $service,
        private readonly DphPriznaniBuilder $builder,
        private readonly AssetSaleVatAdjustmentService $assetSource,
        private readonly AssetRepository $assets,
        private readonly TenantReferenceGuard $tenantRefs,
    ) {}

    public function list(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::allows($request, 'reports', AccessLevel::READ)) {
            return $this->forbidden($response);
        }
        $year = self::year($request->getQueryParams()['year'] ?? null);
        if ($year === null) {
            return Json::error($response, 'validation_failed', 'Neplatný rok.', 422);
        }

        return Json::ok($response, $this->overview(SupplierGuard::currentId($request), $year));
    }

    public function asset(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::allows($request, 'reports', AccessLevel::READ)) {
            return $this->forbidden($response);
        }
        $supplierId = SupplierGuard::currentId($request);
        $asset = $this->assets->find($supplierId, (int) ($args['id'] ?? 0));
        if ($asset === null) {
            return Json::error($response, 'not_found', 'Majetek nenalezen.', 404);
        }

        return Json::ok($response, ['items' => $this->assetSource->proposal($supplierId, $asset)]);
    }

    public function create(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::allows($request, 'reports.finalize', AccessLevel::WRITE)) {
            return $this->forbidden($response);
        }
        $supplierId = SupplierGuard::currentId($request);
        $body = (array) ($request->getParsedBody() ?? []);
        $label = mb_substr(trim((string) ($body['label'] ?? '')), 0, 190);
        $acquired = (string) ($body['acquired_on'] ?? '');
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $acquired);
        $vat = $body['original_vat'] ?? null;
        $ratio = $body['original_ratio_pct'] ?? null;
        if ($label === '' || $date === false || $date->format('Y-m-d') !== $acquired || !is_numeric($vat) || !is_int($ratio)) {
            return Json::error($response, 'validation_failed', 'Vyplňte název, datum pořízení, daň na vstupu a původní odpočet v celých procentech.', 422);
        }
        $badRefs = $this->tenantRefs->violations($supplierId, $body, ['asset_id']);
        if ($badRefs !== []) {
            return Json::error($response, 'invalid_reference', TenantReferenceGuard::message($badRefs), 400);
        }
        try {
            $id = $this->service->register(
                $supplierId,
                $label,
                $acquired,
                (int) ($body['period_years'] ?? 0),
                (float) $vat,
                $ratio,
                ['asset_id' => isset($body['asset_id']) ? (int) $body['asset_id'] : null],
                (string) ($body['ratio_source'] ?? ''),
            );
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        }

        return Json::ok($response, ['id' => $id], 201);
    }

    public function ratio(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::allows($request, 'reports.finalize', AccessLevel::WRITE)) {
            return $this->forbidden($response);
        }
        $supplierId = SupplierGuard::currentId($request);
        $body = (array) ($request->getParsedBody() ?? []);
        $year = self::year($body['year'] ?? null);
        $ratio = $body['ratio_pct'] ?? null;
        if ($year === null || ($ratio !== null && !is_int($ratio))) {
            return Json::error($response, 'validation_failed', 'Zadejte rok a nárok v celých procentech.', 422);
        }
        try {
            $this->service->setYearRatio($supplierId, (int) ($args['id'] ?? 0), $year, $ratio);
        } catch (\OutOfBoundsException $e) {
            return Json::error($response, 'not_found', $e->getMessage(), 404);
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        }

        return Json::ok($response, $this->overview($supplierId, $year));
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::allows($request, 'reports.finalize', AccessLevel::WRITE)) {
            return $this->forbidden($response);
        }
        $id = (int) ($args['id'] ?? 0);

        return $this->service->delete(SupplierGuard::currentId($request), $id)
            ? Json::ok($response, ['deleted' => $id])
            : Json::error($response, 'not_found', 'Majetek v evidenci není.', 404);
    }

    /** @return array<string,mixed> */
    private function overview(int $supplierId, int $year): array
    {
        $coefficient = null;
        $coefficientError = null;
        try {
            $coefficient = $this->builder->computeAnnualCoefficient($supplierId, $year)['final_percent'];
        } catch (PostingException $e) {
            $coefficientError = $e->getMessage();
        }

        return [
            'year' => $year,
            'coefficient' => $coefficient,
            'coefficient_error' => $coefficientError,
            'rows' => $this->service->previewYear($supplierId, $year, $coefficient),
            'total' => $this->service->totalForReturn($supplierId, $year, $coefficient),
            'candidates' => $this->service->candidates($supplierId, $year),
        ];
    }

    private static function year(mixed $value): ?int
    {
        return is_scalar($value) && preg_match('/^(20\d{2})$/D', (string) $value) === 1 ? (int) $value : null;
    }

    private function forbidden(Response $response): Response
    {
        return Json::error($response, 'forbidden', 'Nemáte oprávnění.', 403);
    }
}
