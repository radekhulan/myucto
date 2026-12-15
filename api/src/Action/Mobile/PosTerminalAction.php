<?php

declare(strict_types=1);

namespace MyInvoice\Action\Mobile;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Accounting\Cash\CashException;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Eet\EetCommandException;
use MyInvoice\Service\Eet\IdempotencyConflictException;
use MyInvoice\Service\Mobile\QuickReceiptException;
use MyInvoice\Service\NumberSeries\NumberSeriesException;
use MyInvoice\Service\Pos\ComgateTerminalClient;
use MyInvoice\Service\Pos\PosCommercialLicense;
use MyInvoice\Service\Pos\PosTerminalService;
use MyInvoice\Service\Stock\StockException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PosTerminalAction
{
    public function __construct(
        private readonly PosTerminalService $terminal,
        private readonly PosCommercialLicense $license,
    ) {}

    public function available(Request $request, Response $response): Response
    {
        return $this->run($request, $response, function (int $supplierId, int $userId, bool $mayRecordEet) use ($request): array {
            $deviceId = filter_var($request->getQueryParams()['device_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            return ['available' => $deviceId !== false && $deviceId !== null && $this->terminal->available($supplierId, $deviceId)];
        });
    }

    public function start(Request $request, Response $response): Response
    {
        return $this->run($request, $response, function (int $supplierId, int $userId, bool $mayRecordEet) use ($request): array {
            $this->license->requireNewSale();
            return $this->terminal->start($supplierId, $userId, $request->getHeaderLine('Idempotency-Key'),
                (array) $request->getParsedBody(), $mayRecordEet);
        });
    }

    public function sync(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, function (int $supplierId, int $userId, bool $mayRecordEet) use ($request, $args): array {
            $input = (array) $request->getParsedBody();
            $transaction = $input['transaction_id'] ?? null;
            $receivedAt = $input['received_at'] ?? null;
            if ($transaction !== null && !ComgateTerminalClient::validId($transaction)) {
                throw QuickReceiptException::validation('Zadejte platný kód transakce z terminálu.', 'transaction_id');
            }
            if ($receivedAt !== null && (!is_string($receivedAt) || $receivedAt === '')) {
                throw QuickReceiptException::validation('Zadejte čas platby z terminálu.', 'received_at');
            }
            return $this->terminal->sync($supplierId, $userId, $args['key'], $mayRecordEet, $transaction, $receivedAt);
        });
    }

    private function run(Request $request, Response $response, callable $work): Response
    {
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $userId = (int) ($user['id'] ?? 0);
        if ($userId <= 0 || RequestAuthorization::isBearerAuth($request) || RequestAuthorization::isClientType($request)
            || !RequestAuthorization::canIssueQuickReceipt($request)) {
            return Json::error($response, 'forbidden', 'K obsluze terminálu je třeba oprávnění vystavit a uhradit fakturu.', 403);
        }
        try {
            return Json::ok($response, $work(SupplierGuard::currentId($request), $userId,
                RequestAuthorization::allows($request, 'eet.accept_payment', AccessLevel::WRITE)));
        } catch (IdempotencyConflictException $e) {
            return Json::error($response, 'idempotency_conflict', $e->getMessage(), 409);
        } catch (QuickReceiptException | EetCommandException | CashException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->extra);
        } catch (PostingException | NumberSeriesException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
        } catch (StockException $e) {
            return Json::error($response, 'stock.error.' . $e->errorCode, $e->getMessage(), $e->httpStatus, ['items' => $e->details]);
        }
    }
}
