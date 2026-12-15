<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Action\Mobile\PosGastroAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Mobile\GastroOrders;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

#[Group('integration')]
final class GastroPickupScreenTest extends StockTestCase
{
    public function testReadyBoardReadsOnlyRecentTicketsWithAnIndexedLongHistoryQuery(): void
    {
        $company = $this->createSupplier(stockEnabled: false);
        $other = $this->createSupplier(stockEnabled: false);
        $order = $this->order($company);
        $otherOrder = $this->order($other);
        $orders = $this->container->get(GastroOrders::class);

        $first = $this->ticket($company, $order, 1, 'queued');
        for ($version = 2; $version <= 550; $version++) {
            $this->ticket($company, $order, $version, 'old');
        }
        $queued = [];
        for ($version = 551; $version <= 680; $version++) {
            $queued[] = $this->ticket($company, $order, $version, 'queued');
        }
        $ready = $this->ticket($company, $order, 681, 'recent');
        $otherTicket = $this->ticket($other, $otherOrder, 1, 'recent');

        $before = $orders->pickupBoard($company);
        self::assertSame(['waiting' => [$first, ...array_slice($queued, 0, 99)], 'ready' => [$ready]], $before);
        self::assertSame(['waiting' => [], 'ready' => [$otherTicket]], $orders->pickupBoard($other));
        $orders->kitchenReady($company, 101, $first);
        self::assertSame(
            ['waiting' => array_slice($queued, 0, 100), 'ready' => [$first, $ready]],
            $orders->pickupBoard($company),
        );

        $plan = $this->db->pdo()->prepare(
            "EXPLAIN SELECT id, ready_at
               FROM pos_gastro_kitchen_tickets
              WHERE supplier_id = ? AND status = 'ready' AND ready_at >= CURRENT_TIMESTAMP - INTERVAL 15 MINUTE
              ORDER BY ready_at DESC, id DESC LIMIT 100"
        );
        $plan->execute([$company]);
        $row = $plan->fetch(PDO::FETCH_ASSOC);
        self::assertSame('ix_gastro_pickup_ready', $row['key']);
        self::assertSame('range', $row['type']);
    }

    public function testPickupNumbersRequireKitchenSessionAndContainNoTicketDetails(): void
    {
        $company = $this->createSupplier(stockEnabled: false);
        $order = $this->order($company);
        $ticket = $this->ticket($company, $order, 1, 'queued');
        $action = $this->container->get(PosGastroAction::class);
        $request = new ServerRequestFactory()->createServerRequest('GET', '/api/pos/gastro/kitchen/pickup')
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => 101])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $company)
            ->withAttribute('auth.effective_role', new EffectiveRole(1, 'Kuchyně', 'staff', true, ['pos.kitchen' => 1]));

        $response = $action->pickupBoard($request, new Response());
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['waiting' => [$ticket], 'ready' => []],
            json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR));

        foreach ([
            $request->withAttribute(AuthMiddleware::ATTR_METHOD, 'bearer'),
            $request->withAttribute('auth.effective_role', new EffectiveRole(1, 'Host', 'client', true, ['pos.kitchen' => 1])),
            $request->withAttribute('auth.effective_role', new EffectiveRole(1, 'Obsluha', 'staff', true, ['pos.gastro' => 1])),
            $request->withoutAttribute(AuthMiddleware::ATTR_USER),
        ] as $denied) {
            self::assertSame(403, $action->pickupBoard($denied, new Response())->getStatusCode());
        }
    }

    private function order(int $company): int
    {
        $orders = $this->container->get(GastroOrders::class);
        $table = $orders->createTable($company, ['zone' => 'Syntetická zóna', 'label' => 'Syntetický stůl']);
        return $orders->open($company, 101, $table['id'])['id'];
    }

    private function ticket(int $company, int $order, int $version, string $age): int
    {
        $pdo = $this->db->pdo();
        $readyAt = match ($age) {
            'old' => 'CURRENT_TIMESTAMP - INTERVAL 30 MINUTE',
            'recent' => 'CURRENT_TIMESTAMP - INTERVAL 1 MINUTE',
            default => 'NULL',
        };
        $insert = $pdo->prepare(
            "INSERT INTO pos_gastro_kitchen_tickets
                (supplier_id, order_id, order_version, order_mode, status, items_json, sent_by, ready_at)
             VALUES (?, ?, ?, 'here', ?, ?, 101, $readyAt)"
        );
        $items = json_encode([['description' => 'Syntetické jídlo', 'note' => 'Soukromý popis']], JSON_THROW_ON_ERROR);
        $insert->execute([$company, $order, $version, $age === 'queued' ? 'queued' : 'ready', $items]);
        return (int) $pdo->lastInsertId();
    }
}
