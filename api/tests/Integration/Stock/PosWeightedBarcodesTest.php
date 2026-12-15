<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Action\Mobile\PosWeightedBarcodesAction;
use MyInvoice\Action\Stock\StockItemAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\StockItemPromoPriceRepository;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Stock\StockInstanceAvailability;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

#[Group('integration')]
final class PosWeightedBarcodesTest extends StockTestCase
{
    private const FIRST = '280042000375';
    private const SECOND = '280042000125';

    public function testConfiguredWeightUsesEffectiveStockPriceAndExactCodeHasPriority(): void
    {
        $company = $this->createSupplier();
        $foreign = $this->createSupplier();
        $item = $this->product($company, 'CHEDDAR', 'kg');
        $this->product($foreign, 'CHEDDAR', 'g');
        $this->container->get(StockItemPromoPriceRepository::class)->insert($company, $item, [
            'currency_code' => 'CZK', 'promo_price' => '114.00', 'label' => 'Akce', 'valid_from' => null,
            'valid_to' => null, 'qty_mode' => 'unlimited', 'qty_limit' => null, 'is_active' => true, 'note' => null,
        ]);

        $code = self::finish(self::FIRST);
        self::assertSame([], $this->scan($company, $code));
        self::assertSame(201, $this->add($company, '28', '0042', 'CHEDDAR', false)->getStatusCode());

        $scan = $this->scan($company, $code);
        self::assertSame($item, $scan[0]['id']);
        self::assertSame('0.375', $scan[0]['scan_quantity']);
        self::assertSame('114.00', $scan[0]['effective_price']);
        self::assertSame('149.00', $scan[0]['sale_price_without_vat']);
        self::assertSame('0.125', $this->scan($company, self::finish(self::SECOND))[0]['scan_quantity']);
        self::assertSame([], $this->scan($company, $code, 'session', false));
        self::assertSame([], $this->scan($company, $code, 'bearer'));
        self::assertSame([], $this->scan($foreign, $code));
        self::assertSame([], $this->scan($company, self::finish('270042000375')));
        self::assertSame([], $this->scan($company, self::finish('280043000375')));

        self::assertSame(201, $this->add($foreign, '28', '0042', 'CHEDDAR', false)->getStatusCode());
        self::assertSame('375', $this->scan($foreign, $code)[0]['scan_quantity']);

        $byEan = $this->product($company, 'BALENE', 'ks', $code);
        $bySku = $this->product($company, self::finish(self::SECOND), 'ks');
        foreach ([$code => $byEan, self::finish(self::SECOND) => $bySku] as $barcode => $exact) {
            $result = $this->scan($company, (string) $barcode);
            self::assertCount(1, $result);
            self::assertSame($exact, $result[0]['id']);
            self::assertArrayNotHasKey('scan_quantity', $result[0]);
        }
    }

    public function testValidatesOuterAndInnerDigitsAndPositiveWeight(): void
    {
        $company = $this->createSupplier();
        $item = $this->product($company, 'ZELI', 'g');
        self::assertSame(201, $this->add($company, '29', '0001', 'ZELI', true)->getStatusCode());

        $valid = self::finish('290001831546');
        self::assertSame(201, $this->add($company, '29', '7332', 'ZELI', true)->getStatusCode());
        self::assertSame('882', $this->scan($company, '2973328008820')[0]['scan_quantity']);
        $row = $this->scan($company, $valid)[0];
        self::assertSame($item, $row['id']);
        self::assertSame('31546', $row['scan_quantity']);
        foreach ([
            substr($valid, 0, -1) . (((int) substr($valid, -1) + 1) % 10),
            self::finish('290001031546'),
            self::finish('290001931546'),
            self::finish('290001000000'),
        ] as $invalid) {
            $response = $this->scanResponse($company, $invalid);
            self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
            self::assertSame('pos_weighted_barcode_invalid', $this->json($response)['error']['code']);
        }

        $this->db->pdo()->prepare('UPDATE stock_items SET is_active = 0 WHERE supplier_id = ? AND id = ?')
            ->execute([$company, $item]);
        $denied = $this->scanResponse($company, $valid);
        self::assertSame(422, $denied->getStatusCode());
        self::assertSame('pos_weighted_item_invalid', $this->json($denied)['error']['code']);
    }

    public function testSettingsAreCompanySpecificAndRequireStockCardWritePermission(): void
    {
        $company = $this->createSupplier();
        $foreign = $this->createSupplier();
        $withoutStock = $this->createSupplier(stockEnabled: false);
        $this->product($company, 'ZELI', 'g');
        $tracked = $this->product($company, 'SARZE', 'kg');
        $this->db->pdo()->prepare("UPDATE stock_items SET tracking_mode = 'lot' WHERE supplier_id = ? AND id = ?")
            ->execute([$company, $tracked]);
        $this->product($company, 'KUS', 'ks');
        $this->product($foreign, 'CIZI', 'kg');

        self::assertSame(422, $this->add($company, '28', '42', 'ZELI', false)->getStatusCode());
        self::assertSame(422, $this->add($company, '27', '0042', 'ZELI', false)->getStatusCode());
        foreach (['CIZI', 'SARZE', 'KUS'] as $sku) {
            self::assertSame(422, $this->add($company, '28', '0042', $sku, false)->getStatusCode());
        }
        self::assertSame(403, $this->add($withoutStock, '28', '0042', 'ZELI', false)->getStatusCode());
        self::assertSame(403, $this->add($company, '28', '0042', 'ZELI', false, 'bearer')->getStatusCode());

        self::assertTrue(StockInstanceAvailability::isModulePath('/api/stock/pos-weighted-barcodes'));
        $readOnly = new EffectiveRole(1, 'Skladník', 'staff', true, ['stock' => 1]);
        $request = $this->request($company, 'GET')->withAttribute('auth.effective_role', $readOnly);
        $configuration = $this->container->get(PosWeightedBarcodesAction::class);
        self::assertSame(403, $configuration->list($request, new Response())->getStatusCode());
        self::assertSame(201, $this->add($company, '28', '0042', 'ZELI', false)->getStatusCode());
        self::assertSame(409, $this->add($company, '28', '0042', 'ZELI', true)->getStatusCode());
        $companyRows = $this->json($configuration->list($this->request($company, 'GET'), new Response()))['data'];
        self::assertSame('0042', $companyRows[0]['plu']);
        self::assertFalse($companyRows[0]['verify_weight_digit']);
        self::assertSame([], $this->json($configuration->list($this->request($foreign, 'GET'), new Response()))['data']);
        $route = ['prefix' => '28', 'plu' => '0042'];
        $configuration->remove($this->request($foreign, 'DELETE'), new Response(), $route);
        self::assertCount(1, $this->scan($company, self::finish(self::FIRST)));
        $configuration->remove($this->request($company, 'DELETE'), new Response(), $route);
        self::assertSame([], $this->scan($company, self::finish(self::FIRST)));
    }

    private function product(int $supplierId, string $sku, string $unit, ?string $ean = null): int
    {
        return $this->itemsRepo->insert($supplierId, [
            'sku' => $sku, 'name' => $sku, 'unit' => $unit, 'ean' => $ean, 'sale_price_without_vat' => '149.00',
        ]);
    }

    private function add(int $supplierId, string $prefix, string $plu, string $sku, bool $verify, string $auth = 'session'): Response
    {
        $request = $this->request($supplierId, 'POST', $auth)
            ->withParsedBody(['prefix' => $prefix, 'plu' => $plu, 'sku' => $sku, 'verify_weight_digit' => $verify]);
        return $this->container->get(PosWeightedBarcodesAction::class)->add($request, new Response());
    }

    private function scanResponse(int $supplierId, string $code, string $auth = 'session', bool $weighted = true): Response
    {
        $query = $weighted ? ['code' => $code, 'pos_weighted' => '1'] : ['code' => $code];
        $request = $this->request($supplierId, 'GET', $auth)->withQueryParams($query);
        return $this->container->get(StockItemAction::class)->scan($request, new Response());
    }

    private function scan(int $supplierId, string $code, string $auth = 'session', bool $weighted = true): array
    {
        $response = $this->scanResponse($supplierId, $code, $auth, $weighted);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        return $this->json($response);
    }

    private function request(int $supplierId, string $method, string $auth = 'session'): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest($method, '/api/stock/pos-weighted-barcodes')
            ->withAttribute(AuthMiddleware::ATTR_METHOD, $auth)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'is_superadmin' => true])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplierId)
            ->withAttribute('auth.effective_role', new EffectiveRole(1, 'Superadmin', 'superadmin', true, [], 'superadmin'));
    }

    private static function finish(string $base): string
    {
        $sum = 0;
        foreach (array_chunk(str_split($base), 2) as [$odd, $even]) {
            $sum += (int) $odd + 3 * (int) $even;
        }
        return $base . ((1000 - $sum) % 10);
    }

    private function json(Response $response): array
    {
        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }
}
