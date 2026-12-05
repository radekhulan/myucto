<?php

declare(strict_types=1);

namespace MyInvoice\Action\Eet;

use MyInvoice\Http\SupplierGuard;
use MyInvoice\Service\Eet\EetPaymentHistory;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class EetPaymentHistoryAction
{
    use RespondsWithEetErrors;

    public function __construct(private readonly EetPaymentHistory $history) {}

    public function list(Request $request, Response $response): Response
    {
        return $this->respond($response, fn (): array => $this->history->list(
            SupplierGuard::currentId($request), $request->getQueryParams(),
        ));
    }

    public function summary(Request $request, Response $response): Response
    {
        return $this->respond($response, fn (): array => $this->history->summary(
            SupplierGuard::currentId($request), $request->getQueryParams(),
        ));
    }
}
