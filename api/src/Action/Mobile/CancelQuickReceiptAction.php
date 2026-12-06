<?php

declare(strict_types=1);

namespace MyInvoice\Action\Mobile;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Demo\AppDemoAccess;
use MyInvoice\Service\Eet\EetCommandException;
use MyInvoice\Service\Eet\IdempotencyConflictException;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Mobile\QuickReceiptCancellation;
use MyInvoice\Service\Mobile\QuickReceiptException;
use MyInvoice\Service\Stock\StockException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CancelQuickReceiptAction
{
    public function __construct(
        private readonly QuickReceiptCancellation $cancellation,
        private readonly IpMatcher $ipMatcher,
        private readonly AppDemoAccess $appDemo,
    ) {}

    /** @param array<string,string> $args */
    public function __invoke(Request $request, Response $response, array $args): Response
    {
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $userId = (int) ($user['id'] ?? 0);
        if ($userId > 0 && $userId === $this->appDemo->accountId()) {
            return Json::error($response, 'app_demo_read_only', 'Ukázkový účet nemůže rušit QR účtenky.', 403);
        }
        if (!RequestAuthorization::canManageQuickReceiptQr($request)) {
            return Json::error($response, 'forbidden', 'Ke zrušení QR účtenky je potřeba oprávnění vystavit rychlou účtenku a přijmout platbu s EET.', 403);
        }

        try {
            return Json::ok($response, $this->cancellation->cancel(
                SupplierGuard::currentId($request),
                $userId,
                (int) $args['id'],
                $request->getHeaderLine('Idempotency-Key'),
                $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
                $request->getHeaderLine('User-Agent'),
            ));
        } catch (IdempotencyConflictException $e) {
            return Json::error($response, 'idempotency_conflict', $e->getMessage(), 409);
        } catch (QuickReceiptException | EetCommandException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->extra);
        } catch (PostingException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->context);
        } catch (StockException $e) {
            return Json::error($response, 'stock.error.' . $e->errorCode, $e->getMessage(), $e->httpStatus, ['items' => $e->details]);
        }
    }
}
