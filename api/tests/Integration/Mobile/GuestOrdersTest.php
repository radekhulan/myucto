<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Mobile;

use MyInvoice\Action\Mobile\PosGuestOrderAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Eet\EetValues;
use MyInvoice\Service\Mobile\GastroOrders;
use MyInvoice\Service\Mobile\GuestOrders;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\WithEnvironmentVariable;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Response;
use Symfony\Component\Clock\MockClock;

#[Group('integration')]
#[WithEnvironmentVariable('MYINVOICE_APP_URL', 'https://ucto.local')]
final class GuestOrdersTest extends TestCase
{
    private PDO $pdo;
    private MockClock $clock;
    private PosGuestOrderAction $action;
    private GastroOrders $gastro;
    private GuestOrders $guest;
    private int $company = 0;
    private int $foreign = 0;
    private int $table = 0;
    private int $item = 0;
    private int $privateItem = 0;
    private int $foreignItem = 0;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            self::markTestSkipped('cfg.php neexistuje.');
        }
        $container = Bootstrap::buildContainer();
        $this->clock = new MockClock('2026-12-15 12:00:00+01:00');
        $container->set(ClockInterface::class, $this->clock);
        $this->pdo = $container->get(Connection::class)->pdo();
        $this->gastro = $container->get(GastroOrders::class);
        $this->guest = $container->get(GuestOrders::class);
        $this->action = $container->get(PosGuestOrderAction::class);
        $this->company = $this->supplier('QR stoly A');
        $this->foreign = $this->supplier('QR stoly B');
        $this->table = $this->gastro->createTable($this->company, ['zone' => 'Salonek', 'label' => 'Stůl 04'])['id'];
        $this->item = $this->product($this->company, 'POL', 'Polévka', '100.00', false);
        $this->privateItem = $this->product($this->company, 'PRI', 'Nezveřejněné', '900.00', true);
        $this->foreignItem = $this->product($this->foreign, 'FOR', 'Cizí položka', '123.00', true);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->pdo->prepare('DELETE FROM supplier WHERE id IN (?, ?)')->execute([$this->company, $this->foreign]);
        }
    }

    public function testSharePublishesSelectedPricesAndAcceptsExactlyOnceBeforeKitchen(): void
    {
        $manager = $this->staff(['source' => 'price_list', 'item_ids' => [$this->item]]);
        $result = $this->action->issue($manager, new Response(), ['id' => $this->table]);
        self::assertSame(201, $result->getStatusCode(), (string) $result->getBody());
        $created = self::data($result);
        $token = parse_url($created['url'], PHP_URL_FRAGMENT);
        self::assertSame(64, strlen($token));
        self::assertStringStartsWith('https://ucto.local/pos/order#', $created['url']);
        self::assertStringStartsWith('data:image/png;base64,', $created['qr_data_uri']);
        $hash = $this->pdo->query('SELECT token_hash FROM pos_guest_order_links WHERE id = ' . (int) $created['id'])->fetchColumn();
        self::assertSame(hash('sha256', $token), $hash);
        self::assertNotSame($token, $hash);

        $menu = $this->action->menu($this->guestRequest($token), new Response());
        self::assertSame(200, $menu->getStatusCode(), (string) $menu->getBody());
        self::assertSame('no-store', $menu->getHeaderLine('Cache-Control'));
        self::assertSame('no-referrer', $menu->getHeaderLine('Referrer-Policy'));
        $quote = self::data($menu);
        self::assertSame(['label' => 'Stůl 04', 'zone' => 'Salonek'], $quote['table']);
        self::assertSame([['id' => $this->item, 'name' => 'Polévka', 'unit' => 'porce', 'unit_price' => '121.00']], $quote['products']);

        $input = ['request_id' => EetValues::uuid4(), 'catalog_version' => $quote['catalog_version'],
            'items' => [['id' => $this->item, 'quantity' => 2, 'unit_price' => '0.01']]];
        $request = $this->guestRequest($token, $input);
        $sent = $this->action->submit($request, new Response());
        self::assertSame(201, $sent->getStatusCode(), (string) $sent->getBody());
        self::assertSame(self::data($sent), self::data($this->action->submit($request, new Response())));
        self::assertSame('pending', self::data($sent)['status']);
        $table = $this->gastro->tables($this->company)[0];
        self::assertNull($table['order_id']);
        self::assertSame(1, $table['guest_pending_count']);
        self::assertSame([], $this->gastro->kitchen($this->company));
        self::assertSame(409, $this->action->submit($request->withParsedBody(['items' => [['id' => $this->item, 'quantity' => 3]]] + $input), new Response())->getStatusCode());
        $bad = ['request_id' => EetValues::uuid4(), 'items' => [['id' => $this->foreignItem, 'quantity' => 1]]] + $input;
        self::assertSame(422, $this->action->submit($this->guestRequest($token, $bad), new Response())->getStatusCode());

        $pending = $this->guest->status($this->company, $this->table)['pending'];
        self::assertCount(1, $pending);
        self::assertSame('242.00', $pending[0]['total_amount']);
        $review = ['id' => $pending[0]['id'], 'decision' => 'accept'];
        $foreign = $this->staff([])->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->foreign);
        self::assertSame(404, $this->action->review($foreign, new Response(), $review)->getStatusCode());
        $bearer = $this->staff([])->withAttribute(AuthMiddleware::ATTR_METHOD, 'bearer');
        self::assertSame(403, $this->action->review($bearer, new Response(), $review)->getStatusCode());

        $accepted = $this->action->review($this->staff([]), new Response(), $review);
        self::assertSame(200, $accepted->getStatusCode(), (string) $accepted->getBody());
        $accepted = self::data($accepted);
        self::assertSame('accepted', $accepted['status']);
        self::assertSame($accepted, self::data($this->action->review($this->staff([]), new Response(), $review)));
        self::assertSame([], $this->guest->status($this->company, $this->table)['pending']);
        self::assertSame(0, $this->gastro->tables($this->company)[0]['guest_pending_count']);
        self::assertSame([], $this->gastro->kitchen($this->company));
        $order = $this->gastro->detail($this->company, $accepted['gastro_order_id']);
        self::assertCount(1, $order['items']);
        self::assertSame('121.00', $order['items'][0]['unit_price']);
        self::assertSame('2.000', $order['items'][0]['quantity']);
        $this->gastro->sendToKitchen($this->company, 101, $order['id'], $order['version']);
        self::assertCount(1, $this->gastro->kitchen($this->company));
    }

    public function testChangedPricesNeedNewConfirmationAndLinksAreRevocableAndExpire(): void
    {
        $manager = $this->staff(['source' => 'price_list', 'item_ids' => [$this->item]]);
        $original = self::data($this->action->issue($manager, new Response(), ['id' => $this->table]));
        $token = parse_url($original['url'], PHP_URL_FRAGMENT);
        $current = self::data($this->action->menu($this->guestRequest($token), new Response()));
        $request = ['request_id' => EetValues::uuid4(), 'catalog_version' => $current['catalog_version'],
            'items' => [['id' => $this->item, 'quantity' => 1]]];
        $this->pdo->prepare('UPDATE price_list_item_prices SET unit_price = 200 WHERE price_list_item_id = ?')
            ->execute([$this->item]);
        $changed = $this->action->submit($this->guestRequest($token, $request), new Response());
        self::assertSame(409, $changed->getStatusCode());
        self::assertSame('pos_guest_menu_changed', self::data($changed)['error']['code']);

        $quote = self::data($this->action->menu($this->guestRequest($token), new Response()));
        $sent = $this->action->submit($this->guestRequest($token, ['catalog_version' => $quote['catalog_version']] + $request), new Response());
        self::assertSame(201, $sent->getStatusCode(), (string) $sent->getBody());
        $this->pdo->prepare('UPDATE price_list_item_prices SET unit_price = 300 WHERE price_list_item_id = ?')
            ->execute([$this->item]);
        $pending = $this->guest->status($this->company, $this->table)['pending'];
        $review = ['id' => $pending[0]['id'], 'decision' => 'accept'];
        self::assertSame(409, $this->action->review($manager, new Response(), $review)->getStatusCode());
        self::assertNull($this->gastro->tables($this->company)[0]['order_id']);
        self::assertSame(200, $this->action->review($manager, new Response(), ['decision' => 'dismiss'] + $review)->getStatusCode());

        self::assertSame(200, $this->action->revoke($manager, new Response(), ['id' => $this->table])->getStatusCode());
        self::assertSame(404, $this->action->menu($this->guestRequest($token), new Response())->getStatusCode());
        $next = self::data($this->action->issue($manager, new Response(), ['id' => $this->table]));
        $nextToken = parse_url($next['url'], PHP_URL_FRAGMENT);
        self::assertNotSame($token, $nextToken);
        $this->clock->modify('+2 hours');
        self::assertSame(404, $this->action->menu($this->guestRequest($nextToken), new Response())->getStatusCode());
        self::assertSame(404, $this->action->submit($this->guestRequest($nextToken, $request), new Response())->getStatusCode());
    }

    public function testFullRouterAllowsCapabilityWithoutSessionAndRejectsLargeBodies(): void
    {
        $app = Bootstrap::buildApp();
        $app->getContainer()->set(ClockInterface::class, $this->clock);
        $url = $this->guest->issue($this->company, $this->table, 101, 'price_list', [$this->item])['url'];
        $token = parse_url($url, PHP_URL_FRAGMENT);
        $requests = new ServerRequestFactory();
        $menu = $app->handle($requests->createServerRequest('GET', 'https://ucto.local/api/public/pos-order/menu')
            ->withHeader('X-Pos-Guest-Link', $token));
        self::assertSame(200, $menu->getStatusCode(), (string) $menu->getBody());
        $version = self::data($menu)['catalog_version'];
        $submit = $requests->createServerRequest('POST', 'https://ucto.local/api/public/pos-order/submit')
            ->withHeader('X-Pos-Guest-Link', $token)->withHeader('Content-Type', 'application/json');
        $streams = new StreamFactory();
        $oversize = $submit->withBody($streams->createStream(str_repeat('x', 8193)));
        self::assertSame(413, $app->handle($oversize)->getStatusCode());
        $submit = $submit->withBody($streams->createStream(json_encode([
            'request_id' => EetValues::uuid4(), 'catalog_version' => $version, 'items' => [['id' => $this->item, 'quantity' => 1]],
        ], JSON_THROW_ON_ERROR)));
        $accepted = $app->handle($submit);
        self::assertSame(201, $accepted->getStatusCode(), (string) $accepted->getBody());
        self::assertSame('pending', self::data($accepted)['status']);
        $staff = $app->handle($requests->createServerRequest('GET', 'https://ucto.local/api/pos/gastro/tables/' . $this->table . '/guest-orders')
            ->withHeader('X-Pos-Guest-Link', $token));
        self::assertSame(401, $staff->getStatusCode());
    }

    private function supplier(string $name): int
    {
        $this->pdo->prepare("INSERT INTO supplier (company_name, street, city, zip, country_id, email, ic, dic, is_vat_payer,
            default_currency_id, default_vat_rate_id, accounting_mode, stock_enabled)
            SELECT ?, 'Test 1', 'Praha', '11000', (SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1), ?,
                '00000019', 'CZ00000019', 1, (SELECT id FROM currencies WHERE code = 'CZK' LIMIT 1),
                (SELECT id FROM vat_rates WHERE code = 'CZ-21' LIMIT 1), 'tax_evidence', 0")
            ->execute([$name, uniqid('guest-') . '@example.invalid']);
        return (int) $this->pdo->lastInsertId();
    }

    private function product(int $supplierId, string $code, string $name, string $amount, bool $gross): int
    {
        $this->pdo->prepare("INSERT INTO price_list_items
            (supplier_id, code, name, description, unit, vat_rate_id, prices_include_vat, base_currency_code)
            SELECT ?, ?, ?, '', 'porce', id, ?, 'CZK' FROM vat_rates WHERE code = 'CZ-21' LIMIT 1")
            ->execute([$supplierId, $code, $name, (int) $gross]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO price_list_item_prices (supplier_id, price_list_item_id, currency_code, unit_price)
            VALUES (?, ?, 'CZK', ?)")->execute([$supplierId, $id, $amount]);
        return $id;
    }

    private function staff(array $body): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('POST', '/api/pos/gastro/guest-orders')
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')->withAttribute(AuthMiddleware::ATTR_USER, ['id' => 101])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->company)
            ->withAttribute('auth.effective_role', new EffectiveRole(1, 'Vedoucí', 'staff', true, [
                'pos.gastro' => 2, 'pos.gastro.manage' => 2, 'stock' => 1,
            ]))->withParsedBody($body);
    }

    private function guestRequest(string $token, array $body = []): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest($body === [] ? 'GET' : 'POST', '/api/public/pos-order/')
            ->withHeader('X-Pos-Guest-Link', $token)->withParsedBody($body);
    }

    private static function data(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
