<?php

declare(strict_types=1);

namespace MyInvoice\Action\Mobile;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Accounting\Cash\CashException;
use MyInvoice\Service\Eet\EetCommandException;
use MyInvoice\Service\Mobile\PosShiftService;
use MyInvoice\Service\Mobile\QuickReceiptException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PosShiftAction
{
    public function __construct(private readonly PosShiftService $shifts) {}

    public function status(Request $request, Response $response): Response
    {
        return $this->run($request, $response, 'cash', AccessLevel::READ,
            function (int $supplierId, int $userId) use ($request): array {
                $query = $request->getQueryParams();
                $registerId = self::id($query['cash_register_id'] ?? null, 'cash_register_id');
                $deviceId = self::optionalId($query['device_id'] ?? null, 'device_id');
                $data = $this->shifts->status($supplierId, $registerId);
                $write = RequestAuthorization::allows($request, 'cash.document.write', AccessLevel::WRITE);
                return $data + [
                    'can_open' => $write,
                    'can_move' => $write && $data['active'] !== null && $deviceId === $data['active']['device_id'],
                    'can_close' => RequestAuthorization::allows($request, 'cash.close', AccessLevel::WRITE),
                ];
            });
    }

    public function detail(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, 'cash', AccessLevel::READ,
            fn (int $supplierId, int $userId): array => $this->shifts->detail(
                $supplierId, (int) $args['id'],
                self::optionalId($request->getQueryParams()['before_id'] ?? null, 'before_id'),
            ));
    }

    public function open(Request $request, Response $response): Response
    {
        return $this->run($request, $response, 'cash.document.write', AccessLevel::WRITE,
            function (int $supplierId, int $userId) use ($request): array {
                $body = (array) $request->getParsedBody();
                return $this->shifts->open(
                    $supplierId, self::id($body['cash_register_id'] ?? null, 'cash_register_id'),
                    self::optionalId($body['device_id'] ?? null, 'device_id'),
                    $userId, self::requestKey($request), $body['opening_amount'] ?? null,
                );
            }, 201);
    }

    public function transfer(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, 'cash.document.write', AccessLevel::WRITE,
            function (int $supplierId, int $userId) use ($request, $args): array {
                $body = (array) $request->getParsedBody();
                return $this->shifts->transfer(
                    $supplierId, (int) $args['id'], $userId, self::requestKey($request),
                    $body['direction'] ?? null, $body['amount'] ?? null, $body['note'] ?? null,
                );
            }, 201);
    }

    public function close(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, 'cash.close', AccessLevel::WRITE,
            function (int $supplierId, int $userId) use ($request, $args): array {
                $body = (array) $request->getParsedBody();
                return $this->shifts->close(
                    $supplierId, (int) $args['id'], $userId, $body['counted_amount'] ?? null,
                    $body['note'] ?? null, $body['expected_amount'] ?? null,
                );
            });
    }

    private function run(Request $request, Response $response, string $permission, AccessLevel $level, callable $work, int $status = 200): Response
    {
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $userId = (int) ($user['id'] ?? 0);
        if ($userId <= 0 || RequestAuthorization::isClientType($request) || RequestAuthorization::isBearerAuth($request)
            || !RequestAuthorization::allows($request, $permission, $level)) {
            return Json::error($response, 'forbidden', 'K této operaci směny chybí oprávnění.', 403);
        }
        try {
            return Json::ok($response, $work(SupplierGuard::currentId($request), $userId), $status);
        } catch (QuickReceiptException | EetCommandException | CashException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->extra);
        } catch (\Throwable $e) {
            if (TransactionFailure::lockConflict($e)) {
                return Json::error($response, 'pos_shift_conflict', 'Pokladna se právě zpracovává. Zkuste akci znovu.', 409);
            }
            throw $e;
        }
    }

    private static function requestKey(Request $request): string
    {
        $key = $request->getHeaderLine('Idempotency-Key');
        if (preg_match('/^[A-Za-z0-9._:-]{1,80}$/D', $key) !== 1) {
            throw QuickReceiptException::validation('Chybí platný klíč požadavku.', 'idempotency_key');
        }
        return $key;
    }

    private static function optionalId(mixed $value, string $field): ?int
    {
        return $value === null ? null : self::id($value, $field);
    }

    private static function id(mixed $value, string $field): int
    {
        $id = is_string($value) || is_int($value)
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        if ($id === false) {
            throw QuickReceiptException::validation('Zadejte platný identifikátor.', $field);
        }
        return $id;
    }
}
