<?php

declare(strict_types=1);

namespace MyInvoice\Action\Mobile;

use MyInvoice\Http\GuardsDocumentLock;
use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Accounting\Cash\CashException;
use MyInvoice\Service\Accounting\DocumentLockService;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Eet\EetCommandException;
use MyInvoice\Service\Eet\EetValues;
use MyInvoice\Service\Eet\IdempotencyConflictException;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Mobile\PosReceiptPricing;
use MyInvoice\Service\Mobile\PosStockWarehouse;
use MyInvoice\Service\Mobile\QuickReceiptException;
use MyInvoice\Service\Mobile\QuickReceiptService;
use MyInvoice\Service\NumberSeries\NumberSeriesException;
use MyInvoice\Service\Stock\StockException;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Factory\StreamFactory;

/**
 * POST /api/mobile/receipts — rychlá účtenka (prodej bez předchozí faktury).
 *
 * Vyžaduje hlavičku `Idempotency-Key`. Route hlídá `invoices.create` (RoutePermissionMap);
 * účtenka zároveň doklad vystaví a uhradí, takže akce ověřuje i `invoices.issue`
 * a `invoices.mark_paid` ({@see RequestAuthorization::canIssueQuickReceipt()}).
 * Právo `eet.accept_payment` se vyžaduje, když firma eviduje tržby. Datum dokladu
 * (dnes) nesmí padnout do uzavřeného období.
 */
final class QuickReceiptAction
{
    use GuardsDocumentLock;

    public const TRUSTED_POS_PRICING = 'pos.trusted_price_quote';
    public const TRUSTED_POS_WAREHOUSE = 'pos.trusted_stock_warehouse';

    public function __construct(
        private readonly QuickReceiptService $receipts,
        private readonly DocumentLockService $locks,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        private readonly ClockInterface $clock,
    ) {}

    public function __invoke(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::canIssueQuickReceipt($request)) {
            return Json::error($response, 'forbidden', 'K rychlé účtence je potřeba právo vystavit a uhradit fakturu.', 403);
        }
        $supplierId = SupplierGuard::currentId($request);
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        $documentBlock = null;
        $lock = $this->locks->forDate($supplierId, EetValues::local($this->clock->now())->format('Y-m-d'));
        if ($deny = $this->denyIfLocked($request, $response, $lock, 'invoice', null)) {
            if ($deny->getStatusCode() !== 409 || ($body['payment_received'] ?? null) !== true) {
                return $deny;
            }
            $error = json_decode((string) $deny->getBody(), true)['error'] ?? null;
            if (($error['code'] ?? null) !== 'period_closed' || !is_string($error['message'] ?? null)) {
                return $deny;
            }
            $documentBlock = new QuickReceiptException('period_closed', $error['message'], 409);
            $response = $response->withBody((new StreamFactory())->createStream());
        }
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $posPricing = $request->getAttribute(self::TRUSTED_POS_PRICING);
        $warehouse = $request->getAttribute(self::TRUSTED_POS_WAREHOUSE);
        try {
            $result = $this->receipts->create(
                $supplierId,
                (int) ($user['id'] ?? 0),
                $request->getHeaderLine('Idempotency-Key'),
                $body,
                RequestAuthorization::allows($request, 'eet.accept_payment', AccessLevel::WRITE),
                $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
                $request->getHeaderLine('User-Agent'),
                $documentBlock,
                verifiedSaleAt: $posPricing instanceof PosReceiptPricing ? $posPricing->paidAt : null,
                posPricing: $posPricing instanceof PosReceiptPricing ? $posPricing : null,
                posWarehouse: $warehouse instanceof PosStockWarehouse ? $warehouse : null,
            );
        } catch (IdempotencyConflictException $e) {
            return Json::error($response, 'idempotency_conflict', $e->getMessage(), 409);
        } catch (QuickReceiptException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->extra);
        } catch (EetCommandException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->extra);
        } catch (CashException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->extra);
        } catch (PostingException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
        } catch (NumberSeriesException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
        } catch (StockException $e) {
            return Json::error($response, 'stock.error.' . $e->errorCode, $e->getMessage(), $e->httpStatus, ['items' => $e->details]);
        }
        if ($request->getAttribute('api.versioned') && !empty($result['invoice']['is_consumer_sale'])) {
            $result['invoice']['pdf_url'] = '/api/v1/invoices/' . $result['invoice']['id'] . '/pdf';
        }
        return Json::ok($response, $result, $result['idempotent_replay'] ? 200 : 201);
    }
}
