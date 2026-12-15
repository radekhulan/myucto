<?php

declare(strict_types=1);

namespace MyInvoice\Action\Mobile;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Mobile\GastroOrders;
use MyInvoice\Service\Mobile\GastroReservations;
use MyInvoice\Service\Mobile\QuickReceiptException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PosGastroAction
{
    public function __construct(
        private readonly GastroOrders $orders,
        private readonly GastroReservations $reservations,
    ) {}

    public function list(Request $request, Response $response): Response
    {
        return $this->run($request, $response, 'pos.gastro', AccessLevel::READ,
            fn (int $company): array => ['tables' => $this->orders->tables($company)]);
    }

    public function createTable(Request $request, Response $response): Response
    {
        return $this->run($request, $response, 'pos.gastro.manage', AccessLevel::WRITE,
            fn (int $company): array => $this->orders->createTable($company, (array) $request->getParsedBody()), 201);
    }

    public function open(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, 'pos.gastro', AccessLevel::WRITE,
            fn (int $company, int $user): array => $this->orders->open($company, $user, (int) $args['id']));
    }

    public function detail(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, 'pos.gastro', AccessLevel::READ,
            fn (int $company): array => $this->orders->detail($company, (int) $args['id']));
    }

    public function append(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, 'pos.gastro', AccessLevel::WRITE, function (int $company, int $user) use ($request, $args): array {
            $input = (array) $request->getParsedBody();
            if (!RequestAuthorization::allows($request, 'stock', AccessLevel::READ)) {
                foreach ((array) ($input['items'] ?? []) as $item) {
                    if (is_array($item) && isset($item['stock_item_id'])) {
                        throw new QuickReceiptException('forbidden', 'K přidání skladové položky nemáte oprávnění.', 403);
                    }
                }
            }
            return $this->orders->append($company, $user, (int) $args['id'], $input);
        });
    }

    public function edit(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, 'pos.gastro', AccessLevel::WRITE,
            fn (int $company, int $user): array => $this->orders->edit(
                $company, $user, (int) $args['id'], (array) $request->getParsedBody(),
            ));
    }

    public function orderCommand(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, 'pos.gastro', AccessLevel::WRITE, function (int $company, int $user) use ($request, $args): array {
            $input = (array) $request->getParsedBody();
            $id = (int) $args['id'];
            $version = GastroOrders::positiveInt($input['version'] ?? null, 'version');
            return match ($args['command']) {
                'send' => $this->orders->sendToKitchen($company, $user, $id, $version, $input['course'] ?? null),
                'ready' => $this->orders->transition($company, $user, $id, $version, 'ready'),
                'reopen' => $this->orders->transition($company, $user, $id, $version, 'open'),
                'cancel' => $this->orders->transition($company, $user, $id, $version, 'cancelled'),
                'move' => $this->orders->move($company, $user, $id, $version,
                    GastroOrders::positiveInt($input['target_table_id'] ?? null, 'target_table_id')),
                'merge' => $this->orders->merge($company, $user, $id, $version,
                    GastroOrders::positiveInt($input['target_order_id'] ?? null, 'target_order_id'),
                    GastroOrders::positiveInt($input['target_version'] ?? null, 'target_version')),
                'split' => $this->orders->split($company, $user, $id, $version,
                    GastroOrders::positiveInt($input['target_table_id'] ?? null, 'target_table_id'),
                    is_array($input['item_ids'] ?? null) ? $input['item_ids'] : []),
            };
        });
    }

    public function kitchen(Request $request, Response $response): Response
    {
        return $this->run($request, $response, 'pos.kitchen', AccessLevel::READ,
            fn (int $company): array => ['tickets' => $this->orders->kitchen($company)]);
    }

    public function pickupBoard(Request $request, Response $response): Response
    {
        return $this->run($request, $response, 'pos.kitchen', AccessLevel::READ,
            fn (int $company): array => $this->orders->pickupBoard($company));
    }

    public function kitchenReady(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, 'pos.kitchen', AccessLevel::WRITE,
            fn (int $company, int $user): array => $this->orders->kitchenReady($company, $user, (int) $args['id']));
    }

    public function reservations(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        return $this->run($request, $response, 'pos.gastro', AccessLevel::READ,
            fn (int $company): array => $this->reservations->day(
                $company, $query['day'] ?? null, $query['page'] ?? null, $query['table_id'] ?? null,
            ));
    }

    public function bookReservation(Request $request, Response $response): Response
    {
        return $this->run($request, $response, 'pos.gastro', AccessLevel::WRITE,
            fn (int $company, int $user): array => $this->reservations->book(
                $company, $user, (array) $request->getParsedBody(),
            ), 201);
    }

    public function reservationCommand(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, 'pos.gastro', AccessLevel::WRITE, function (int $company, int $user) use ($args): array {
            $next = match ($args['command']) {
                'arrive' => 'arrived',
                'complete' => 'completed',
                'cancel' => 'cancelled',
            };
            return $this->reservations->transition($company, $user, (int) $args['id'], $next);
        });
    }

    private function run(Request $request, Response $response, string $permission, AccessLevel $access,
        callable $callback, int $status = 200): Response
    {
        $company = SupplierGuard::currentId($request);
        $user = (int) ($request->getAttribute(AuthMiddleware::ATTR_USER, [])['id'] ?? 0);
        if (!RequestAuthorization::canUsePosSession($request)
            || $company <= 0 || $user <= 0 || !RequestAuthorization::allows($request, $permission, $access)) {
            return Json::error($response, 'forbidden', 'K této operaci nemáte oprávnění.', 403);
        }
        try {
            return Json::ok($response, $callback($company, $user), $status);
        } catch (QuickReceiptException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->extra);
        }
    }
}
