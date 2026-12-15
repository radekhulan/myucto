<?php

declare(strict_types=1);

namespace MyInvoice\Action\Mobile;

use MyInvoice\Action\Stock\GuardsStockEnabled;
use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Eet\EetCommandException;
use MyInvoice\Service\Mobile\PosPriceQuotes;
use MyInvoice\Service\Mobile\QuickReceiptException;
use MyInvoice\Service\Stock\StockException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PosPriceQuotesAction
{
    use GuardsStockEnabled;

    public function __construct(
        private readonly Connection $db,
        private readonly PosPriceQuotes $quotes,
        private readonly QuickReceiptAction $receipts,
    ) {}

    public function levels(Request $request, Response $response): Response
    {
        return $this->run($request, $response, fn (int $company): array => $this->quotes->levels($company));
    }

    public function quote(Request $request, Response $response): Response
    {
        $body = (array) $request->getParsedBody();
        if (isset($body['client_id']) && !RequestAuthorization::allows($request, 'clients', AccessLevel::READ)) {
            return Json::error($response, 'forbidden', 'K výběru odběratele nemáte oprávnění.', 403);
        }
        return $this->run($request, $response, fn (int $company, int $cashier): array =>
            $this->quotes->quote($company, $cashier, $body), 201);
    }

    public function authorize(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, fn (int $company, int $cashier): array =>
            $this->quotes->authorize($company, $cashier, $args['quote'], (array) $request->getParsedBody(),
                RequestAuthorization::allows($request, 'eet.accept_payment', AccessLevel::WRITE)));
    }

    public function complete(Request $request, Response $response, array $args): Response
    {
        if (!self::sessionCanSell($request)) {
            return Json::error($response, 'forbidden', 'K prodeji nemáte oprávnění.', 403);
        }
        try {
            $payment = $this->quotes->payment(SupplierGuard::currentId($request), self::cashier($request),
                $args['quote'], (array) $request->getParsedBody());
            return ($this->receipts)($request->withParsedBody($payment['input'])
                ->withHeader('Idempotency-Key', $payment['key'])
                ->withAttribute(QuickReceiptAction::TRUSTED_POS_PRICING, $payment['pricing'])
                ->withAttribute(QuickReceiptAction::TRUSTED_POS_WAREHOUSE, $payment['warehouse']), $response);
        } catch (QuickReceiptException|EetCommandException $error) {
            return Json::error($response, $error->errorCode, $error->getMessage(), $error->httpStatus, $error->extra);
        }
    }

    private function run(Request $request, Response $response, callable $operation, int $status = 200): Response
    {
        $company = SupplierGuard::currentId($request);
        if (!self::sessionCanSell($request) || !RequestAuthorization::allows($request, 'stock', AccessLevel::READ)
            || !RequestAuthorization::allows($request, 'pos.price_levels', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'K použití cenové hladiny v pokladně nemáte oprávnění.', 403);
        }
        if (!$this->guardStockEnabled($this->db, $company, $response, $error)) {
            return $error;
        }
        try {
            return Json::ok($response, $operation($company, self::cashier($request)), $status);
        } catch (QuickReceiptException|EetCommandException $error) {
            return Json::error($response, $error->errorCode, $error->getMessage(), $error->httpStatus, $error->extra);
        } catch (StockException $error) {
            return Json::error($response, $error->errorCode, $error->getMessage(), $error->httpStatus, $error->details);
        }
    }

    private static function sessionCanSell(Request $request): bool
    {
        return RequestAuthorization::canUsePosSession($request)
            && SupplierGuard::currentId($request) > 0 && self::cashier($request) > 0
            && RequestAuthorization::canIssueQuickReceipt($request);
    }

    private static function cashier(Request $request): int
    {
        return (int) ($request->getAttribute(AuthMiddleware::ATTR_USER, [])['id'] ?? 0);
    }
}
