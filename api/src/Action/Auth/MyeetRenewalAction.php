<?php

declare(strict_types=1);

namespace MyInvoice\Action\Auth;

use MyInvoice\Http\Json;
use MyInvoice\Service\Auth\MyeetRenewal;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class MyeetRenewalAction
{
    public function __construct(private readonly MyeetRenewal $renewal) {}

    public function __invoke(Request $request, Response $response): Response
    {
        $response = $response->withHeader('Cache-Control', 'no-store')->withHeader('Referrer-Policy', 'no-referrer');
        $body = (array) $request->getParsedBody();
        $supplierId = $body['supplier_id'] ?? null;
        if (array_key_exists('supplier_id', $body) && (!is_int($supplierId) || $supplierId <= 0)) {
            return Json::error($response, 'myeet_renewal_invalid', 'Vyberte firmu k obnovení předplatného.', 422);
        }
        $order = $this->renewal->order($request, $supplierId === null ? null : [$supplierId]);
        if ($order === null) {
            return Json::error($response, 'myeet_renewal_unavailable', 'Obnova předplatného není pro tento účet dostupná.', 404);
        }
        $url = $this->renewal->paymentUrl($order);
        if ($url === null) {
            return Json::error($response, 'myeet_renewal_pending', 'Platební odkaz se nepodařilo načíst. Zkuste to za chvíli.', 503);
        }
        return Json::ok($response, ['data' => ['url' => $url]]);
    }
}
