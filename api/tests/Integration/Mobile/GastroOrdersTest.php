<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Mobile;

use DI\Container;
use MyInvoice\Action\Mobile\PosGastroAction;
use MyInvoice\Action\Mobile\PosGastroSettlementAction;
use MyInvoice\Action\Mobile\QuickReceiptAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Accounting\Cash\CashRegisterService;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\DocumentLockService;
use MyInvoice\Service\Mobile\GastroOrders;
use MyInvoice\Service\Mobile\GastroSettlement;
use MyInvoice\Service\Mobile\QuickReceiptException;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Response;
use Symfony\Component\Clock\MockClock;

#[Group('integration')]
final class GastroOrdersTest extends TestCase
{
    private PDO $pdo;
    private Container $container;
    private GastroOrders $orders;
    private PosGastroAction $action;
    private int $company = 0;
    private int $other = 0;
    private int $first = 0;
    private int $second = 0;
    private const ITEM_A = '97a900aa-94ea-486f-a2ef-4d542cea456c';
    private const ITEM_B = 'cd50d9b2-7f5a-44ed-933c-907f07a39d55';
    private const ITEM_C = 'd94df7fa-17aa-436f-a24a-3bd45c62ee46';

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            self::markTestSkipped('cfg.php neexistuje.');
        }
        $container = $this->container = Bootstrap::buildContainer();
        $container->set(ClockInterface::class, new MockClock(new \DateTimeImmutable('2026-11-02T10:00:00+01:00')));
        $connection = $container->get(Connection::class);
        $this->pdo = $connection->pdo();
        $this->orders = new GastroOrders($connection);
        $this->action = $container->get(PosGastroAction::class);
        $this->company = $this->makeCompany('Syntetické gastro A');
        $this->other = $this->makeCompany('Syntetické gastro B');
        $this->first = $this->orders->createTable($this->company, ['zone' => 'Salonek', 'label' => 'Stůl 1'])['id'];
        $this->second = $this->orders->createTable($this->company, ['zone' => 'Salonek', 'label' => 'Stůl 2'])['id'];
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->pdo->prepare("UPDATE supplier SET default_currency_id = (SELECT id FROM currencies WHERE code = 'CZK'
                AND supplier_id NOT IN (?, ?) ORDER BY id LIMIT 1) WHERE id IN (?, ?)")
                ->execute([$this->company, $this->other, $this->company, $this->other]);
            foreach ([$this->company, $this->other] as $supplierId) {
                if ($supplierId > 0) {
                    $this->deleteFixture('supplier', $supplierId);
                }
            }
        }
    }

    public function testTwoWaitersCannotLoseChangesAndRepeatedDraftNeverDoublesQuantity(): void
    {
        $order = $this->orders->open($this->company, 101, $this->first);
        self::assertSame($order, $this->orders->open($this->company, 202, $this->first));
        $item = $this->item(self::ITEM_A);
        $change = $this->orders->append($this->company, 101, $order['id'], ['version' => 1, 'items' => [$item]]);
        self::assertSame(2, $change['version']);

        $this->assertError(409, 'gastro_version_conflict', fn () => $this->orders->append($this->company, 202,
            $order['id'], ['version' => 1, 'items' => [$this->item(self::ITEM_B)]]));
        self::assertSame($change, $this->orders->append($this->company, 101,
            $order['id'], ['version' => 1, 'items' => [$item]]));

        $changed = $this->orders->append($this->company, 202, $order['id'], [
            'version' => 2, 'items' => [$this->item(self::ITEM_B, '0.500')],
        ]);
        self::assertSame([self::ITEM_A, self::ITEM_B], array_column($changed['items'], 'id'));
        self::assertSame(['1.000', '0.500'], array_column($changed['items'], 'quantity'));
        $audit = $this->pdo->prepare(
            'SELECT event_type, user_id FROM pos_gastro_order_events WHERE supplier_id = ? AND order_id = ? ORDER BY order_version'
        );
        $audit->execute([$this->company, $order['id']]);
        self::assertSame(['opened', 'appended', 'appended'], array_column($audit->fetchAll(PDO::FETCH_ASSOC), 'event_type'));
    }

    public function testKitchenReceivesOnlyUnsentQuantityAndCompletionIsIdempotent(): void
    {
        $order = $this->orders->open($this->company, 101, $this->first);
        $this->orders->append($this->company, 101, $order['id'], ['version' => 1, 'items' => [$this->item(self::ITEM_A, '1.500')]]);
        $sent = $this->orders->sendToKitchen($this->company, 101, $order['id'], 2);
        self::assertSame('1.500', $sent['items'][0]['sent_quantity']);
        $this->assertError(409, 'gastro_version_conflict', fn () => $this->orders->sendToKitchen($this->company, 101, $order['id'], 2));
        $this->assertError(409, 'gastro_item_already_sent', fn () => $this->orders->edit($this->company, 202, $order['id'], [
            'version' => 3, 'item_id' => self::ITEM_A, 'quantity' => '1.499', 'kitchen_note' => 'bez cibule',
        ]));
        $edited = $this->orders->edit($this->company, 202, $order['id'], [
            'version' => 3, 'item_id' => self::ITEM_A, 'quantity' => '2.250', 'kitchen_note' => 'bez cibule',
        ]);
        $this->orders->sendToKitchen($this->company, 202, $order['id'], $edited['version']);
        $tickets = $this->orders->kitchen($this->company);
        self::assertCount(2, $tickets);
        self::assertSame('1.500', $tickets[0]['items'][0]['quantity']);
        self::assertSame('0.750', $tickets[1]['items'][0]['quantity']);
        self::assertSame('bez cibule', $tickets[1]['items'][0]['note']);
        self::assertArrayNotHasKey('unit_price', $tickets[0]['items'][0]);
        self::assertSame([], $this->orders->kitchen($this->other));
        $this->assertError(404, 'not_found', fn () => $this->orders->kitchenReady($this->other, 202, $tickets[0]['id']));
        $this->orders->kitchenReady($this->company, 203, $tickets[0]['id']);
        $this->orders->kitchenReady($this->company, 204, $tickets[0]['id']);
        self::assertSame([$tickets[1]['id']], array_column($this->orders->kitchen($this->company), 'id'));
        self::assertSame(203, (int) $this->pdo->query('SELECT ready_by FROM pos_gastro_kitchen_tickets WHERE id = ' . (int) $tickets[0]['id'])->fetchColumn());
    }

    public function testEachCourseSendsOnlyItsUnsentQuantityAndFreezesKitchenInstructions(): void
    {
        $order = $this->orders->open($this->company, 101, $this->first);
        $order = $this->orders->append($this->company, 101, $order['id'], [
            'version' => $order['version'],
            'items' => [
                array_replace($this->item(self::ITEM_A), ['course' => 'soup', 'modifiers' => ['no_onion']]),
                array_replace($this->item(self::ITEM_B, '2'), ['course' => 'main', 'kitchen_note' => 'na dva talíře']),
                $this->item(self::ITEM_C),
            ],
        ]);
        $edit = ['item_id' => self::ITEM_B, 'quantity' => '2', 'kitchen_note' => 'na dva talíře', 'version' => $order['version']];
        $this->assertError(422, 'validation_failed', fn () => $this->orders->edit($this->company, 101, $order['id'],
            $edit + ['modifiers' => ['no_sauce', 'sauce_on_side']]));
        $this->assertError(422, 'validation_failed', fn () => $this->orders->edit($this->company, 101, $order['id'],
            $edit + ['course' => 'not_a_course']));
        $order = $this->orders->edit($this->company, 101, $order['id'], $edit + ['modifiers' => ['sauce_on_side']]);
        self::assertArrayNotHasKey('course', $order['items'][2]);
        self::assertSame(['sauce_on_side'], $order['items'][1]['modifiers']);

        $request = new ServerRequestFactory()->createServerRequest('POST', '/api/pos/gastro/orders/1/send')
            ->withParsedBody(['version' => $order['version'], 'course' => 'soup'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => 101])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->company)
            ->withAttribute('auth.effective_role', new EffectiveRole(1, 'Obsluha', 'staff', true, ['pos.gastro' => 2]));
        $route = ['id' => $order['id'], 'command' => 'send'];
        $wrongCompany = $request->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->other);
        self::assertSame(404, $this->action->orderCommand($wrongCompany, new Response(), $route)->getStatusCode());
        $response = $this->action->orderCommand($request, new Response(), $route);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $sent = self::json($response);
        self::assertSame(['1.000', '0.000', '0.000'], array_column($sent['items'], 'sent_quantity'));
        $ticket = $this->orders->kitchen($this->company)[0];
        self::assertCount(1, $ticket['items']);
        self::assertSame('soup', $ticket['items'][0]['course']);
        self::assertSame(['no_onion'], $ticket['items'][0]['modifiers']);
        self::assertSame('bez cibule', $ticket['items'][0]['note']);
        self::assertSame([], $this->orders->kitchen($this->other));
        self::assertSame(409, $this->action->orderCommand($request, new Response(), $route)->getStatusCode());
        $this->assertError(422, 'validation_failed', fn () => $this->orders->sendToKitchen(
            $this->company, 202, $order['id'], $sent['version'], 'dessert',
        ));
        foreach ([['course' => 'main'], ['modifiers' => []], ['kitchen_note' => 'jinak']] as $change) {
            $input = $change + ['version' => $sent['version'], 'item_id' => self::ITEM_A, 'quantity' => '1', 'kitchen_note' => 'bez cibule'];
            $this->assertError(409, 'gastro_item_already_sent', fn () => $this->orders->edit($this->company, 202, $order['id'], $input));
        }
        $unassigned = $this->orders->sendToKitchen($this->company, 202, $order['id'], $sent['version'], 'unassigned');
        self::assertSame(['1.000', '0.000', '1.000'], array_column($unassigned['items'], 'sent_quantity'));
        $finished = $this->orders->sendToKitchen($this->company, 202, $order['id'], $unassigned['version']);
        self::assertSame(['1.000', '2.000', '1.000'], array_column($finished['items'], 'sent_quantity'));
        $tickets = $this->orders->kitchen($this->company);
        self::assertCount(3, $tickets);
        self::assertSame($ticket, $tickets[0]);
        self::assertArrayNotHasKey('course', $tickets[1]['items'][0]);
        self::assertSame('main', $tickets[2]['items'][0]['course']);
        self::assertSame('na dva talíře', $tickets[2]['items'][0]['note']);
        self::assertSame(['sauce_on_side'], $tickets[2]['items'][0]['modifiers']);
    }

    public function testReadyOrderFreezesSnapshotAndDoesNotConfirmPayment(): void
    {
        $order = $this->orders->open($this->company, 101, $this->first);
        $this->orders->append($this->company, 101, $order['id'], ['version' => 1, 'items' => [$this->item(self::ITEM_A)]]);
        $ready = $this->orders->transition($this->company, 101, $order['id'], 2, 'ready');
        self::assertSame('ready', $ready['status']);
        self::assertSame('25.00', $ready['items'][0]['unit_price']);
        $this->assertError(409, 'gastro_order_status', fn () => $this->orders->append($this->company, 202, $order['id'], [
            'version' => 3, 'items' => [$this->item(self::ITEM_B)],
        ]));
        $this->assertError(404, 'not_found', fn () => $this->orders->detail($this->other, $order['id']));
        $this->assertError(404, 'not_found', fn () => $this->orders->open($this->other, 202, $this->first));
        $opened = $this->orders->transition($this->company, 202, $order['id'], 3, 'open');
        self::assertSame('open', $opened['status']);
    }

    public function testSplitMergeAndMoveKeepEachLineExactlyOnce(): void
    {
        $original = $this->orders->open($this->company, 101, $this->first);
        $order = $this->orders->append($this->company, 101, $original['id'], [
            'version' => 1, 'items' => [$this->item(self::ITEM_A), $this->item(self::ITEM_B), $this->item(self::ITEM_C)],
        ]);
        $split = $this->orders->split($this->company, 101, $order['id'], 2, $this->second, [self::ITEM_B]);
        self::assertSame([self::ITEM_A, self::ITEM_C], array_column($split['source']['items'], 'id'));
        self::assertSame([self::ITEM_B], array_column($split['target']['items'], 'id'));

        $this->assertError(409, 'gastro_table_occupied',
            fn () => $this->orders->move($this->company, 101, $order['id'], 3, $this->second));
        $merged = $this->orders->merge($this->company, 202, $split['target']['id'], 1, $order['id'], 3);
        self::assertSame([self::ITEM_A, self::ITEM_C, self::ITEM_B], array_column($merged['items'], 'id'));
        self::assertSame('merged', $this->orders->detail($this->company, $split['target']['id'])['status']);

        $this->orders->sendToKitchen($this->company, 202, $order['id'], 4);
        $this->assertError(409, 'gastro_item_already_sent',
            fn () => $this->orders->split($this->company, 202, $order['id'], 5, $this->second, [self::ITEM_A]));
        $moved = $this->orders->move($this->company, 202, $order['id'], 5, $this->second);
        self::assertSame($this->second, $moved['table_id']);
        self::assertSame('Stůl 2', $this->orders->kitchen($this->company)[0]['label']);
        self::assertNull($this->orders->tables($this->company)[0]['order_id']);
    }

    public function testKitchenOnlyRoleHasNoAccessToOrdersAndBearerCannotUseKitchen(): void
    {
        $action = $this->action;
        $request = new ServerRequestFactory()->createServerRequest('GET', '/api/pos/gastro/kitchen')
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => 202])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->company)
            ->withAttribute('auth.effective_role', new EffectiveRole(1, 'Kuchyně', 'staff', true, ['pos.kitchen' => 2]));
        self::assertSame(200, $action->kitchen($request, new Response())->getStatusCode());
        self::assertSame(403, $action->list($request, new Response())->getStatusCode());
        self::assertSame(403, $action->open($request, new Response(), ['id' => $this->first])->getStatusCode());
        self::assertSame(403, $action->kitchen($request->withAttribute(AuthMiddleware::ATTR_METHOD, 'bearer'), new Response())->getStatusCode());
    }


    public function testTableCashAndExternalCardAllocateSeparatePaymentsWithOneReceipt(): void
    {
        $register = $this->configureCheckout();
        $order = $this->openPayableOrder();
        $claim = ['version' => $order['version'], 'claim_key' => '659aab35-45cf-409d-b2dc-00f2b1f15243'];
        self::assertSame(200, $this->checkout('reserve', $order['id'], $claim)->getStatusCode());
        $request = $claim + ['payment' => [
            'channel' => 'cash', 'cash_register_id' => $register,
            'confirmed_amount' => '25.00', 'received_amount' => '20.00',
            'payment_received' => true, 'received_at' => '2026-11-02T09:58:00+01:00',
            'payment_parts' => ['cash' => '10.00', 'card_terminal' => '16.00'],
        ]];
        self::assertSame(422, $this->checkout('settle', $order['id'], $request)->getStatusCode());
        self::assertSame(0, $this->countForCompany('quick_receipts'));
        $request['payment']['payment_parts']['card_terminal'] = '15.00';
        $sale = $this->checkout('settle', $order['id'], $request);
        self::assertSame(201, $sale->getStatusCode(), (string) $sale->getBody());
        $result = self::json($sale);
        self::assertSame('paid', $this->orders->detail($this->company, $order['id'])['status']);
        self::assertSame('10.00', $result['payment']['change_amount']);
        self::assertSame(['cash' => '10.00', 'card_terminal' => '15.00'], array_column($result['payment']['parts'], 'amount', 'channel'));
        self::assertSame($result['invoice']['id'], self::json($this->checkout('settle', $order['id'], $request))['invoice']['id']);
        self::assertSame(1, $this->countForCompany('quick_receipts'));
        self::assertSame(1, $this->countForCompany('cash_documents'));
        self::assertSame(2, $this->countForCompany('invoice_payments'));
    }

    public function testReservedCashUsesFrozenItemsAndCreatesOneReceiptEvenAfterLostResponse(): void
    {
        $register = $this->configureCheckout();
        $ready = $this->openPayableOrder();
        $claim = ['version' => $ready['version'], 'claim_key' => '971ea18b-42ca-4999-8c19-4119e2f311ab'];
        $alternative = ['version' => $ready['version'], 'claim_key' => '0f051728-364d-4678-9dd7-c4c514fe3ee2'];
        $first = $this->checkout('reserve', $ready['id'], $claim);
        self::assertSame(200, $first->getStatusCode(), (string) $first->getBody());
        self::assertSame(200, $this->checkout('reserve', $ready['id'], $claim)->getStatusCode());
        self::assertSame(409, $this->checkout('reserve', $ready['id'], $alternative,
            user: $this->actorId() + 1)->getStatusCode());
        $this->assertError(409, 'gastro_payment_locked',
            fn () => $this->orders->transition($this->company, 101, $ready['id'], $ready['version'], 'open'));

        $bad = $claim + ['payment' => ['channel' => 'qr_in_person', 'payment_received' => true]];
        self::assertSame(422, $this->checkout('settle', $ready['id'], $bad)->getStatusCode());
        $payment = $claim + ['payment' => [
            'channel' => 'cash', 'cash_register_id' => $register,
            'confirmed_amount' => '25.00', 'received_amount' => '30.00',
            'payment_received' => true, 'received_at' => '2026-11-02T09:58:00+01:00',
            'items' => [['description' => 'Cizí položka', 'quantity' => 999, 'unit_price' => '0.01']],
            'staff_cash_tip' => '2.00',
        ]];
        $attempt = $this->container->get(GastroSettlement::class)->prepare($this->company, $this->actorId(), $ready['id'],
            $claim['version'], $claim['claim_key'], $payment['payment'], false);
        $committed = ($this->container->get(QuickReceiptAction::class))(
            $this->checkoutRequest($attempt['body'])->withHeader('Idempotency-Key', $attempt['key']), new Response(),
        );
        self::assertSame(201, $committed->getStatusCode(), (string) $committed->getBody());
        self::assertSame('ready', $this->orders->detail($this->company, $ready['id'])['status']);
        $paid = $this->checkout('settle', $ready['id'], $payment);
        self::assertSame(200, $paid->getStatusCode(), (string) $paid->getBody());
        $result = self::json($paid);
        self::assertSame(self::json($committed)['invoice']['id'], $result['invoice']['id']);
        self::assertSame('25.00', $result['payment']['amount']);
        self::assertSame('5.00', $result['payment']['change_amount']);
        self::assertSame('2.00', $result['payment']['staff_cash_tip']);
        self::assertSame('paid', $this->orders->detail($this->company, $ready['id'])['status']);
        self::assertNull($this->orders->tables($this->company)[0]['order_id']);
        self::assertSame('Čerstvá polévka', (string) $this->pdo->query(
            'SELECT description FROM invoice_items WHERE invoice_id = ' . (int) $result['invoice']['id']
        )->fetchColumn());
        $replay = $this->checkout('settle', $ready['id'], $payment);
        self::assertSame(200, $replay->getStatusCode());
        self::assertSame($result['invoice']['id'], self::json($replay)['invoice']['id']);
        self::assertSame(1, $this->countForCompany('quick_receipts'));
        self::assertSame(1, $this->countForCompany('cash_documents'));
        self::assertSame(409, $this->checkout('release', $ready['id'], $claim)->getStatusCode());
        $payment['payment']['received_amount'] = '40.00';
        self::assertSame(409, $this->checkout('settle', $ready['id'], $payment)->getStatusCode());
    }

    public function testTableSettlementPreservesSubCentUnitPrice(): void
    {
        $this->configureCheckout();
        $order = $this->orders->open($this->company, $this->actorId(), $this->first);
        $order = $this->orders->append($this->company, $this->actorId(), $order['id'], [
            'version' => $order['version'],
            'items' => [[
                'id' => self::ITEM_A, 'description' => 'Vážený sýr', 'unit' => 'g', 'quantity' => '375',
                'unit_price' => '0.145', 'vat_rate' => '21',
            ]],
        ]);
        self::assertSame('0.145', $order['items'][0]['unit_price']);
        $ready = $this->orders->transition($this->company, $this->actorId(), $order['id'], $order['version'], 'ready');
        $claim = ['version' => $ready['version'], 'claim_key' => 'c2b584c3-cda0-46c7-bbe7-92983d25ac14'];
        self::assertSame(200, $this->checkout('reserve', $ready['id'], $claim)->getStatusCode());
        $paid = $this->checkout('settle', $ready['id'], $claim + ['payment' => [
            'channel' => 'card_terminal', 'payment_received' => true,
            'confirmed_amount' => '54.38', 'received_at' => '2026-11-02T09:58:00+01:00',
        ]]);
        self::assertSame(201, $paid->getStatusCode(), (string) $paid->getBody());
        $receipt = self::json($paid);
        self::assertSame('54.38', $receipt['payment']['amount']);
        self::assertNull($receipt['document_issue'] ?? null, (string) $paid->getBody());
        self::assertSame('paid', $this->orders->detail($this->company, $ready['id'])['status']);
        $price = $this->pdo->prepare('SELECT unit_price_without_vat FROM invoice_items WHERE invoice_id = ?');
        $price->execute([$receipt['invoice']['id']]);
        self::assertSame('0.145000', $price->fetchColumn());
    }

    public function testCardReceiptRecoversClosedPeriodWithoutAnotherMonetaryEvent(): void
    {
        $this->configureCheckout();
        $this->pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")->execute([$this->company]);
        $this->pdo->prepare("INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status)
            VALUES (?, 2026, '2026-01-01', '2026-12-31', 'closed')")->execute([$this->company]);
        $ready = $this->openPayableOrder();
        $claim = ['version' => $ready['version'], 'claim_key' => '82a0d39d-77a2-4c84-8679-1a5d053365eb'];
        $newClaim = ['version' => $ready['version'], 'claim_key' => '85e286a9-04f0-477c-9b48-30af443d38ff'];
        self::assertSame(200, $this->checkout('reserve', $ready['id'], $claim)->getStatusCode());
        self::assertSame(200, $this->checkout('release', $ready['id'], $claim)->getStatusCode());
        self::assertSame(409, $this->checkout('reserve', $ready['id'], $claim)->getStatusCode());
        self::assertSame(200, $this->checkout('reserve', $ready['id'], $newClaim)->getStatusCode());
        $paid = $this->checkout('settle', $ready['id'], $newClaim + ['payment' => [
            'channel' => 'card_terminal', 'payment_received' => true,
            'confirmed_amount' => '25.00', 'received_at' => '2026-11-02T09:58:00+01:00',
        ]]);
        self::assertSame(201, $paid->getStatusCode(), (string) $paid->getBody());
        $pending = self::json($paid);
        self::assertSame('period_closed', $pending['document_issue']['code']);
        self::assertSame('ready', $this->orders->detail($this->company, $ready['id'])['status']);
        self::assertSame(409, $this->checkout('release', $ready['id'], $newClaim)->getStatusCode());
        self::assertSame(1, $this->countForCompany('payment_events'));
        self::assertSame(0, $this->countForCompany('invoices'));
        $this->pdo->prepare("UPDATE accounting_periods SET status = 'open' WHERE supplier_id = ?")->execute([$this->company]);
        $this->container->get(DocumentLockService::class)->reset();
        $done = $this->checkout('recover', $ready['id'], $newClaim);
        self::assertSame(201, $done->getStatusCode(), (string) $done->getBody());
        self::assertSame('paid', $this->orders->detail($this->company, $ready['id'])['status']);
        $replay = $this->checkout('recover', $ready['id'], $newClaim);
        self::assertSame(200, $replay->getStatusCode(), (string) $replay->getBody());
        self::assertSame($pending['receipt_id'], self::json($replay)['receipt_id']);
        self::assertSame(self::json($done)['invoice']['id'], self::json($replay)['invoice']['id']);
        self::assertSame(1, $this->countForCompany('payment_events'));
        self::assertSame(0, $this->countForCompany('cash_documents'));
        self::assertSame(1, $this->countForCompany('invoices'));
    }

    public function testSelectedItemsMakeSeparateReceiptsWithoutMovingTheTableOrRepeatingTheKitchenTicket(): void
    {
        $register = $this->configureCheckout();
        $order = $this->orders->open($this->company, $this->actorId(), $this->first);
        $order = $this->orders->append($this->company, $this->actorId(), $order['id'], [
            'version' => $order['version'],
            'items' => [$this->item(self::ITEM_A), array_replace($this->item(self::ITEM_B, '2'), ['description' => 'Dvě kávy'])],
        ]);
        $order = $this->orders->sendToKitchen($this->company, $this->actorId(), $order['id'], $order['version']);
        $bon = $this->orders->kitchen($this->company);
        $ready = $this->orders->transition($this->company, $this->actorId(), $order['id'], $order['version'], 'ready');
        $id = $ready['id'];
        $base = ['version' => $ready['version']];
        $abandoned = $base + ['claim_key' => '562d6b3f-cde9-4184-ad6a-ec925c8bb73c', 'item_ids' => [self::ITEM_A]];
        $first = $base + ['claim_key' => '9c03e233-6e39-49c7-8a3d-2a14fd5dcab4', 'item_ids' => [self::ITEM_A]];
        $second = $base + ['claim_key' => '8bbccd59-7273-4775-ac52-0fb1a5d74130'];

        foreach ([[], [self::ITEM_C], [self::ITEM_A, self::ITEM_B]] as $invalid) {
            self::assertSame(422, $this->checkout('reserve', $id, array_replace($abandoned, ['item_ids' => $invalid]))->getStatusCode());
        }
        self::assertSame([self::ITEM_A], array_column(self::json($this->checkout('reserve', $id, $abandoned))['items'], 'id'));
        self::assertSame(409, $this->checkout('reserve', $id, $second, $this->actorId() + 1)->getStatusCode());
        self::assertSame(200, $this->checkout('release', $id, $abandoned)->getStatusCode());
        self::assertSame($ready, $this->orders->detail($this->company, $id));
        self::assertSame(409, $this->checkout('reserve', $id, $abandoned)->getStatusCode());
        self::assertSame(200, $this->checkout('reserve', $id, $first)->getStatusCode());
        self::assertSame(409, $this->checkout('reserve', $id, $first, $this->actorId() + 1)->getStatusCode());

        $firstPayment = $first + ['payment' => [
            'channel' => 'cash', 'cash_register_id' => $register, 'payment_received' => true,
            'confirmed_amount' => '25.00', 'received_amount' => '25.00', 'received_at' => '2026-11-02T09:58:00+01:00',
        ]];
        $attempt = $this->container->get(GastroSettlement::class)->prepare($this->company, $this->actorId(), $id,
            $first['version'], $first['claim_key'], $firstPayment['payment'], false);
        self::assertSame(['Čerstvá polévka'], array_column($attempt['body']['items'], 'description'));
        $committed = ($this->container->get(QuickReceiptAction::class))(
            $this->checkoutRequest($attempt['body'])->withHeader('Idempotency-Key', $attempt['key']), new Response(),
        );
        self::assertSame(201, $committed->getStatusCode(), (string) $committed->getBody());
        self::assertSame(409, $this->checkout('reserve', $id, $second, $this->actorId() + 1)->getStatusCode());
        $replay = $this->checkout('settle', $id, $firstPayment);
        self::assertSame(200, $replay->getStatusCode(), (string) $replay->getBody());
        $firstReceipt = self::json($replay);
        self::assertSame(self::json($committed)['invoice']['id'], $firstReceipt['invoice']['id']);
        $remaining = $this->orders->detail($this->company, $id);
        self::assertSame('ready', $remaining['status']);
        self::assertSame($this->first, $remaining['table_id']);
        self::assertSame([self::ITEM_B], array_column($remaining['items'], 'id'));
        self::assertSame(['2.000'], array_column($remaining['items'], 'sent_quantity'));
        self::assertSame($bon, $this->orders->kitchen($this->company));
        self::assertSame('paid', self::json($this->checkout('reserve', $id, $first))['status']);
        self::assertSame(409, $this->checkout('reserve', $id, $second)->getStatusCode());
        $reopened = $this->orders->transition($this->company, $this->actorId(), $id, $remaining['version'], 'open');
        $this->assertError(409, 'gastro_items_paid', fn () => $this->orders->append($this->company, $this->actorId(), $id, [
            'version' => $reopened['version'], 'items' => [$this->item(self::ITEM_A)],
        ]));
        $this->assertError(422, 'validation_failed', fn () => $this->orders->sendToKitchen($this->company, $this->actorId(), $id, $reopened['version']));
        $remaining = $this->orders->transition($this->company, $this->actorId(), $id, $reopened['version'], 'ready');
        $second['version'] = $remaining['version'];
        $reserved = $this->checkout('reserve', $id, $second);
        self::assertSame(200, $reserved->getStatusCode(), (string) $reserved->getBody());
        self::assertSame([self::ITEM_B], array_column(self::json($reserved)['items'], 'id'));

        $paid = $this->checkout('settle', $id, $second + ['payment' => [
            'channel' => 'card_terminal', 'payment_received' => true,
            'confirmed_amount' => '50.00', 'received_at' => '2026-11-02T09:59:00+01:00',
        ]]);
        self::assertSame(201, $paid->getStatusCode(), (string) $paid->getBody());
        $secondReceipt = self::json($paid);
        self::assertNotSame($firstReceipt['invoice']['id'], $secondReceipt['invoice']['id']);
        self::assertSame($firstReceipt['invoice']['id'], self::json($this->checkout('settle', $id, $firstPayment))['invoice']['id']);
        self::assertSame('paid', $this->orders->detail($this->company, $id)['status']);
        self::assertNull($this->orders->tables($this->company)[0]['order_id']);
        self::assertSame($bon, $this->orders->kitchen($this->company));
        self::assertSame(2, $this->countForCompany('quick_receipts'));
        self::assertSame(1, $this->countForCompany('cash_documents'));

        $audit = $this->pdo->prepare(
            "SELECT event_type, context_json FROM pos_gastro_order_events WHERE supplier_id = ? AND order_id = ?
                AND event_type IN ('part_paid', 'paid') ORDER BY order_version"
        );
        $audit->execute([$this->company, $id]);
        $events = $audit->fetchAll(PDO::FETCH_ASSOC);
        self::assertSame(['part_paid', 'paid'], array_column($events, 'event_type'));
        $context = array_map(fn (array $row) => json_decode($row['context_json'], true, flags: JSON_THROW_ON_ERROR), $events);
        self::assertSame([[self::ITEM_A], [self::ITEM_B]], array_column($context, 'item_ids'));
        self::assertSame([$firstReceipt['invoice']['id'], $secondReceipt['invoice']['id']], array_column($context, 'invoice_id'));
        self::assertSame(3, $this->countForCompany('pos_gastro_order_settlements'));
    }

    public function testLegacyStartedSettlementWithoutSnapshotPaysTheOriginalFullBill(): void
    {
        $this->configureCheckout();
        $ready = $this->openPayableOrder();
        $claim = ['version' => $ready['version'], 'claim_key' => '24afe57e-1335-4185-8860-963e6ce4d732'];
        $payment = [
            'channel' => 'card_terminal', 'payment_received' => true,
            'confirmed_amount' => '25.00', 'received_at' => '2026-11-02T09:58:00+01:00',
        ];
        $this->pdo->prepare(
            'INSERT INTO pos_gastro_order_settlements
                (supplier_id, order_id, order_version, claim_key, claimed_by, sale_key, recovery_key, payment_json)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$this->company, $ready['id'], $ready['version'], $claim['claim_key'], $this->actorId(),
            bin2hex(random_bytes(24)), bin2hex(random_bytes(24)), json_encode($payment, JSON_THROW_ON_ERROR)]);
        self::assertSame(409, $this->checkout('release', $ready['id'], $claim)->getStatusCode());
        self::assertSame([self::ITEM_A], array_column(self::json($this->checkout('reserve', $ready['id'], $claim))['items'], 'id'));
        $completed = $this->checkout('settle', $ready['id'], $claim + ['payment' => $payment]);
        self::assertSame(201, $completed->getStatusCode(), (string) $completed->getBody());
        $result = self::json($completed);
        self::assertSame('paid', $this->orders->detail($this->company, $ready['id'])['status']);
        self::assertSame($result['invoice']['id'], self::json($this->checkout('settle', $ready['id'], $claim + ['payment' => $payment]))['invoice']['id']);
        self::assertSame(1, $this->countForCompany('quick_receipts'));
    }

    private function openPayableOrder(): array
    {
        $opened = $this->orders->open($this->company, $this->actorId(), $this->first);
        $order = $this->orders->append($this->company, $this->actorId(), $opened['id'], [
            'version' => $opened['version'], 'items' => [$this->item(self::ITEM_A)],
        ]);
        return $this->orders->transition($this->company, $this->actorId(), $order['id'], $order['version'], 'ready');
    }

    private function checkout(string $command, int $order, array $body, ?int $user = null): ResponseInterface
    {
        return ($this->container->get(PosGastroSettlementAction::class))(
            $this->checkoutRequest($body, $user), new Response(), ['id' => $order, 'command' => $command],
        );
    }

    private function checkoutRequest(array $body, ?int $user = null): \Psr\Http\Message\ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest('POST', '/api/pos/gastro/orders/1/payment/settle')
            ->withParsedBody($body)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $user ?? $this->actorId(), 'is_superadmin' => true])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->company)
            ->withAttribute('auth.effective_role', new EffectiveRole(1, 'Superadmin', 'superadmin', true, [], 'superadmin'));
    }

    private function actorId(): int
    {
        $id = (int) $this->pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        self::assertGreaterThan(0, $id);
        return $id;
    }

    private function configureCheckout(): int
    {
        $this->pdo->prepare("INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, is_default)
            VALUES (?, 'CZK', 'CZK', 'Kč', 'Koruna', 'Koruna', 1)")->execute([$this->company]);
        $this->pdo->prepare('UPDATE supplier SET default_currency_id = ? WHERE id = ?')
            ->execute([(int) $this->pdo->lastInsertId(), $this->company]);
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->company);
        return $this->container->get(CashRegisterService::class)->create(
            $this->company, ['name' => 'Kasa gastro', 'account_code' => '211', 'is_default' => true],
        );
    }

    private function countForCompany(string $table): int
    {
        $count = $this->pdo->prepare("SELECT COUNT(*) FROM $table WHERE supplier_id = ?");
        $count->execute([$this->company]);
        return (int) $count->fetchColumn();
    }

    private static function json(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function item(string $id, string $quantity = '1.000'): array
    {
        return [
            'id' => $id, 'description' => 'Čerstvá polévka', 'unit' => 'ks', 'quantity' => $quantity,
            'unit_price' => '25.00', 'vat_rate' => 12, 'kitchen_note' => 'bez cibule',
        ];
    }

    private function assertError(int $status, string $code, callable $work): void
    {
        try {
            $work();
            self::fail('Operace měla být odmítnuta.');
        } catch (QuickReceiptException $e) {
            self::assertSame($status, $e->httpStatus);
            self::assertSame($code, $e->errorCode);
        }
    }

    private function deleteFixture(string $table, int $supplierId, int $depth = 0): void
    {
        $scope = $table === 'supplier' ? 'id' : 'supplier_id';
        for ($attempt = 0; $attempt < 32; $attempt++) {
            try {
                $this->pdo->prepare('DELETE FROM `' . $table . '` WHERE ' . $scope . ' = ?')->execute([$supplierId]);
                return;
            } catch (\PDOException $e) {
                if ($depth >= 8 || (int) ($e->errorInfo[1] ?? 0) !== 1451
                    || !preg_match('/`[^`]+`\.`([a-z0-9_]+)`, CONSTRAINT/', $e->getMessage(), $child)) {
                    throw $e;
                }
                $this->deleteFixture($child[1], $supplierId, $depth + 1);
            }
        }
        throw new \RuntimeException('Gastro test fixture cleanup did not finish.');
    }

    private function makeCompany(string $name): int
    {
        $this->pdo->prepare(
            "INSERT INTO supplier (company_name, street, city, zip, country_id, email, ic, dic, is_vat_payer,
                default_currency_id, default_vat_rate_id, accounting_mode, stock_enabled)
             SELECT ?, 'Test 1', 'Praha', '11000', (SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1), ?,
                '00000019', 'CZ00000019', 1, (SELECT id FROM currencies WHERE code = 'CZK' LIMIT 1),
                (SELECT id FROM vat_rates WHERE code = 'CZ-21' LIMIT 1), 'tax_evidence', 0"
        )->execute([$name, uniqid('gastro-') . '@example.invalid']);
        return (int) $this->pdo->lastInsertId();
    }
}
