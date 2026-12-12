<?php

declare(strict_types=1);

namespace MyInvoice\Action\PurchaseInvoice;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Repository\ClientRepository;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Payment\VatRegistryAccountCheck;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PreviewPaymentRegistryCheckAction
{
    public function __construct(
        private readonly ClientRepository $clients,
        private readonly PurchaseInvoiceRepository $invoices,
        private readonly VatRegistryAccountCheck $registry,
    ) {}

    public function __invoke(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::allows($request, 'purchase_invoices', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'Pro tuto akci nemáte oprávnění.', 403);
        }

        $body = (array) $request->getParsedBody();
        $supplierId = SupplierGuard::currentId($request);
        $vendorId = filter_var($body['vendor_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $vendor = $vendorId === false ? null : $this->clients->find($vendorId);
        if (!SupplierGuard::owns($request, $vendor)) {
            return Json::error($response, 'not_found', 'Dodavatel nenalezen.', 404);
        }
        $dic = $vendor['dic'] ?? null;
        $invoiceId = filter_var($body['invoice_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($invoiceId !== false) {
            $invoice = $this->invoices->find($invoiceId, $supplierId);
            if ($invoice === null) {
                return Json::error($response, 'not_found', 'Přijatá faktura nenalezena.', 404);
            }
            if ((int) $invoice['vendor_id'] === $vendorId) {
                $dic = $invoice['vendor_dic'] ?? $dic;
            }
        }

        $payee = [];
        foreach (['account_number' => 34, 'bank_code' => 10, 'iban' => 34] as $key => $limit) {
            $value = $body[$key] ?? '';
            if (!is_string($value) || strlen($value) > 80) {
                return Json::error($response, 'invalid_account', 'Neplatný formát bankovního účtu.', 422);
            }
            $value = (string) preg_replace('/\s+/', '', $value);
            if (strlen($value) > $limit) {
                return Json::error($response, 'invalid_account', 'Neplatný formát bankovního účtu.', 422);
            }
            $payee[$key] = $value;
        }

        $check = $this->registry->check($dic, $payee);
        return Json::ok($response, array_intersect_key($check, array_flip(['account_verified', 'checked_at', 'unreliable'])));
    }
}
