<?php

declare(strict_types=1);

namespace MyInvoice\Action\PurchaseInvoice;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Document\DocumentClone;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ClonePurchaseInvoiceAction
{
    public function __construct(private readonly PurchaseInvoiceRepository $invoices) {}

    public function __invoke(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::allows($request, 'purchase_invoices.create', AccessLevel::WRITE)
            || !RequestAuthorization::allows($request, 'purchase_invoices', AccessLevel::READ)) {
            return Json::error($response, 'forbidden', 'Pro tuto akci nemáte oprávnění.', 403);
        }
        $document = $this->invoices->find((int) $args['id'], SupplierGuard::currentId($request));
        return $document === null
            ? Json::error($response, 'not_found', 'Přijatá faktura nenalezena.', 404)
            : Json::ok($response, DocumentClone::purchase($document, date('Y-m-d')));
    }
}
