<?php

declare(strict_types=1);

namespace MyInvoice\Action\Mobile;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Mobile\QuickReceiptException;
use MyInvoice\Service\Pos\ComgatePayoutCsv;
use MyInvoice\Service\Pos\ComgatePayoutPreview;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;

final class ComgatePayoutPreviewAction
{
    public function __construct(private readonly ComgatePayoutPreview $payouts) {}

    public function __invoke(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::canUsePosSession($request)
            || !RequestAuthorization::allows($request, 'accounting', AccessLevel::READ)
            || !RequestAuthorization::allows($request, 'invoices', AccessLevel::READ)) {
            return Json::error($response, 'forbidden', 'K náhledu výplaty chybí oprávnění.', 403);
        }
        $response = $response->withHeader('Cache-Control', 'no-store');
        $file = $request->getUploadedFiles()['file'] ?? null;
        if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
            return Json::error($response, 'pos_payout_no_file', 'Vyberte denní výpis Comgate.');
        }
        if (($file->getSize() ?? 0) > ComgatePayoutCsv::MAX_BYTES) {
            return Json::error($response, 'pos_payout_file_size', 'Soubor může mít nejvýše 1 MB.', 413);
        }
        $device = $request->getQueryParams()['device_id'] ?? null;
        $deviceId = $device === null ? null : filter_var($device, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($deviceId === false) {
            return Json::error($response, 'pos_payout_invalid_device', 'Vyberte pokladní zařízení této firmy.');
        }
        try {
            return Json::ok($response, $this->payouts->preview(SupplierGuard::currentId($request), $deviceId,
                $file->getStream()->read(ComgatePayoutCsv::MAX_BYTES + 1)));
        } catch (QuickReceiptException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->extra);
        }
    }
}
