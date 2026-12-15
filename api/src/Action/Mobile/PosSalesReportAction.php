<?php

declare(strict_types=1);

namespace MyInvoice\Action\Mobile;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Mobile\PosSalesReport;
use MyInvoice\Service\Mobile\QuickReceiptException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PosSalesReportAction
{
    public function __construct(private readonly PosSalesReport $sales) {}

    public function __invoke(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::canUsePosSession($request)
            || !RequestAuthorization::allows($request, 'invoices', AccessLevel::READ)) {
            return Json::error($response, 'forbidden', 'K přehledu prodejů chybí oprávnění.', 403);
        }
        $canReadAccounting = RequestAuthorization::allows($request, 'accounting', AccessLevel::READ);
        $canReadStock = RequestAuthorization::allows($request, 'stock', AccessLevel::READ);
        if (!$canReadStock && isset($request->getQueryParams()['warehouse_id'])) {
            return Json::error($response, 'forbidden', 'K filtrování tržeb podle skladu chybí oprávnění.', 403);
        }
        try {
            $report = $this->sales->report(
                SupplierGuard::currentId($request), $request->getQueryParams(),
                $canReadStock && $canReadAccounting,
                $canReadStock,
            );
            return Json::ok($response, $report + ['can_preview_payout' => $canReadAccounting]);
        } catch (QuickReceiptException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->extra);
        }
    }
}
