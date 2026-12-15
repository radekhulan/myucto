<?php

declare(strict_types=1);

namespace MyInvoice\Action\Mobile;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Eet\EetCommandException;
use MyInvoice\Service\Mobile\GastroOrders;
use MyInvoice\Service\Mobile\GastroSettlement;
use MyInvoice\Service\Mobile\QuickReceiptException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Response as ActionResponse;

final class PosGastroSettlementAction
{
    public function __construct(
        private readonly GastroSettlement $settlements,
        private readonly QuickReceiptAction $receipts,
    ) {}

    public function __invoke(Request $request, Response $response, array $args): Response
    {
        $company = SupplierGuard::currentId($request);
        $actor = (int) ($request->getAttribute(AuthMiddleware::ATTR_USER, [])['id'] ?? 0);
        if (!RequestAuthorization::canUsePosSession($request)
            || $company <= 0 || $actor <= 0 || !RequestAuthorization::allows($request, 'pos.gastro', AccessLevel::WRITE)
            || !RequestAuthorization::canIssueQuickReceipt($request)) {
            return Json::error($response, 'forbidden', 'K placení účtu potřebujete oprávnění k účtence i ke stolům.', 403);
        }
        try {
            $input = (array) $request->getParsedBody();
            $order = (int) $args['id'];
            $version = GastroOrders::positiveInt($input['version'] ?? null, 'version');
            $claim = GastroSettlement::claimKey($input['claim_key'] ?? null);
            if ($args['command'] === 'reserve') {
                return Json::ok($response, $this->settlements->reserve($company, $actor, $order, $version, $claim, $input['item_ids'] ?? null));
            }
            if ($args['command'] === 'release') {
                return Json::ok($response, $this->settlements->release($company, $actor, $order, $version, $claim));
            }
            $payment = is_array($input['payment'] ?? null) ? $input['payment'] : [];
            $attempt = $this->settlements->prepare($company, $actor, $order, $version, $claim, $payment, $args['command'] === 'recover');
            $result = ($this->receipts)($request->withHeader('Idempotency-Key', $attempt['key'])->withParsedBody($attempt['body']), new ActionResponse());
            if ($result->getStatusCode() < 300) {
                $receipt = json_decode((string) $result->getBody(), true, flags: JSON_THROW_ON_ERROR);
                $this->settlements->recordResult($company, $actor, $order, $version, $claim, $receipt, $attempt['recovery']);
            }
            return $result;
        } catch (QuickReceiptException | EetCommandException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->extra);
        }
    }
}
