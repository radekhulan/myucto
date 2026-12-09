<?php

declare(strict_types=1);

namespace MyInvoice\Action\Invoice;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Http\TenantReferenceGuard;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Service\Invoice\RecyclingFeeLines;
use MyInvoice\Service\Invoice\RecyclingFeeReport;
use MyInvoice\Support\ExchangeRateDate;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Recyklační příspěvek na vydané faktuře (§ 73 z. 542/2020 Sb.).
 *
 *   POST /api/invoices/recycling-fee-templates  šablony řádků příspěvků pro karty (editor)
 *   GET  /api/invoices/recycling-fees           souhrn příspěvků za období podle typu a skupiny
 */
final class RecyclingFeeAction
{
    public function __construct(
        private readonly RecyclingFeeLines $lines,
        private readonly RecyclingFeeReport $report,
        private readonly InvoiceRepository $invoices,
        private readonly TenantReferenceGuard $tenantRefs,
    ) {}

    public function templates(Request $request, Response $response): Response
    {
        $supplierId = SupplierGuard::currentId($request);
        $body = (array) ($request->getParsedBody() ?? []);
        $ids = $body['stock_item_ids'] ?? [];
        if (!is_array($ids) || count($ids) > 500) {
            return Json::error($response, 'validation_failed', 'stock_item_ids musí být pole (nejvýš 500 karet).', 400);
        }
        $bad = $this->tenantRefs->violations($supplierId, $body, ['currency_id']);
        if ($bad !== []) {
            return Json::error($response, 'invalid_reference', TenantReferenceGuard::message($bad), 400);
        }
        $ids = array_values(array_filter(array_map(static fn (mixed $v): int => is_numeric($v) ? (int) $v : 0, $ids), static fn (int $id): bool => $id > 0));
        if (!$this->lines->supplierHasRecyclingFees($supplierId)) {
            return Json::ok($response, ['enabled' => false, 'templates' => (object) [], 'exchange_rate' => null, 'warnings' => []]);
        }
        $result = $this->lines->templates($supplierId, $ids, [
            'currency'      => $this->invoices->currencyCode($body['currency_id'] ?? null) ?? 'CZK',
            'exchange_rate' => $body['exchange_rate'] ?? null,
            'rate_date'     => ExchangeRateDate::forInvoice($body),
            'language'      => (string) ($body['language'] ?? 'cs'),
        ]);
        return Json::ok($response, [
            'enabled'       => true,
            'templates'     => (object) $result['templates'],
            'exchange_rate' => $result['exchange_rate'],
            'warnings'      => $result['warnings'],
        ]);
    }

    public function summary(Request $request, Response $response): Response
    {
        try {
            [$from, $to] = RecyclingFeeReport::period($request->getQueryParams());
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 400);
        }
        return Json::ok($response, $this->report->summary(SupplierGuard::currentId($request), $from, $to));
    }
}
