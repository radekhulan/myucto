<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Action\Stock\StockItemAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Service\Eshop\ProductEditorService;
use MyInvoice\Service\Stock\StockSalePrice;
use PHPUnit\Framework\Attributes\Group;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * Prodejní cena karty zadaná s DPH (migrace 2470): uloží se přesně, cena bez DPH
 * se z ní dopočte a doklad s cenami včetně DPH dostane zadanou cenu beze změny.
 */
#[Group('integration')]
final class StockItemSalePriceWithVatTest extends StockTestCase
{
    private StockItemAction $action;
    private int $vat21 = 0;
    private int $vat12 = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->action = $this->container->get(StockItemAction::class);
        $pdo = $this->db->pdo();
        $this->vat21 = (int) $pdo->query("SELECT id FROM vat_rates WHERE code = 'CZ-21'")->fetchColumn();
        $this->vat12 = (int) $pdo->query("SELECT id FROM vat_rates WHERE code = 'CZ-12'")->fetchColumn();
        if ($this->vat21 === 0 || $this->vat12 === 0) {
            self::markTestSkipped('Chybí sazby CZ-21 a CZ-12.');
        }
    }

    public function testGrossPriceIsStoredExactlyAndNetIsDerived(): void
    {
        $supplierId = $this->createSupplier();
        $created = $this->call('create', $supplierId, [
            'name' => 'Zboží za cenu s DPH', 'vat_rate_id' => $this->vat21, 'sale_price_with_vat' => '149,90',
        ]);

        self::assertSame(201, $created['status'], json_encode($created['body']) ?: '');
        self::assertSame('149.90', $created['body']['sale_price_with_vat']);
        self::assertSame('123.884298', $created['body']['sale_price_without_vat']);

        // Přepočet z ceny bez DPH na šest míst zadanou cenu nevrátí, proto se ukládá cena s DPH.
        self::assertSame('149.900001', bcadd(bcmul('123.884298', '1.21', 10), '0.0000005', 6));

        $read = $this->get($supplierId, (int) $created['body']['id']);
        self::assertSame('123.884298', $read['effective_price']);
        self::assertSame('149.90', $read['sale_price_with_vat']);
        self::assertSame('149.900000', StockSalePrice::enteredGross($read, (string) $read['effective_price']));
        self::assertNull(StockSalePrice::enteredGross($read, '100.00'), 'Akce nebo sleva cenu s DPH karty nepřebírá.');
    }

    public function testRateChangeRecalculatesNetFromEnteredGross(): void
    {
        $supplierId = $this->createSupplier();
        $id = (int) $this->call('create', $supplierId, [
            'name' => 'Zboží', 'vat_rate_id' => $this->vat21, 'sale_price_with_vat' => '99',
        ])['body']['id'];

        $updated = $this->call('update', $supplierId, [
            'vat_rate_id' => $this->vat12, 'sale_price_with_vat' => '99.00', 'sale_price_without_vat' => '81.818182',
        ], $id);

        self::assertSame(200, $updated['status']);
        self::assertSame('99.00', $updated['body']['sale_price_with_vat']);
        self::assertSame('88.392857', $updated['body']['sale_price_without_vat']);
    }

    public function testLegacyNetWritesKeepOrDropGrossConsistently(): void
    {
        $supplierId = $this->createSupplier();
        $id = (int) $this->call('create', $supplierId, [
            'name' => 'Zboží', 'vat_rate_id' => $this->vat21, 'sale_price_with_vat' => '149.90',
        ])['body']['id'];

        $renamed = $this->call('update', $supplierId, ['name' => 'Přejmenované zboží'], $id);
        self::assertSame('149.90', $renamed['body']['sale_price_with_vat'], 'Bez změny ceny a sazby cena s DPH zůstává.');

        $sameNet = $this->call('update', $supplierId, ['sale_price_without_vat' => '123.884298'], $id);
        self::assertSame('149.90', $sameNet['body']['sale_price_with_vat']);

        $otherRate = $this->call('update', $supplierId, ['vat_rate_id' => $this->vat12], $id);
        self::assertNull($otherRate['body']['sale_price_with_vat'], 'Jiná sazba bez ceny s DPH: zadaná je cena bez DPH.');
        self::assertSame('123.884298', $otherRate['body']['sale_price_without_vat']);

        $this->call('update', $supplierId, ['vat_rate_id' => $this->vat21, 'sale_price_with_vat' => '149.90'], $id);
        $netEntered = $this->call('update', $supplierId, ['sale_price_without_vat' => '120'], $id);
        self::assertNull($netEntered['body']['sale_price_with_vat']);
        self::assertSame('120.00', $netEntered['body']['sale_price_without_vat']);

        $this->call('update', $supplierId, ['sale_price_with_vat' => '149.90'], $id);
        $explicitNull = $this->call('update', $supplierId, ['sale_price_with_vat' => null, 'sale_price_without_vat' => '123.884298'], $id);
        self::assertNull($explicitNull['body']['sale_price_with_vat']);

        // Zrcadlo cenotvorby e-shopu: stejná cena bez DPH cenu s DPH drží, jiná ji ruší.
        $this->call('update', $supplierId, ['sale_price_with_vat' => '149.90'], $id);
        $this->itemsRepo->setSalePrice($supplierId, $id, '123.884298');
        self::assertSame('149.90', $this->itemsRepo->find($supplierId, $id)['sale_price_with_vat']);
        $this->itemsRepo->setSalePrice($supplierId, $id, '130.00');
        self::assertNull($this->itemsRepo->find($supplierId, $id)['sale_price_with_vat']);
    }

    public function testCardWithoutGrossBehavesAsBefore(): void
    {
        $supplierId = $this->createSupplier();
        $created = $this->call('create', $supplierId, [
            'name' => 'Zboží za cenu bez DPH', 'vat_rate_id' => $this->vat21, 'sale_price_without_vat' => '123.884298',
        ]);

        self::assertSame(201, $created['status']);
        self::assertNull($created['body']['sale_price_with_vat']);
        self::assertSame('123.884298', $created['body']['sale_price_without_vat']);
        self::assertNull(StockSalePrice::enteredGross($created['body'], '123.884298'));
    }

    public function testValidationAndCardWithoutVatRate(): void
    {
        $supplierId = $this->createSupplier();
        $negative = $this->call('create', $supplierId, ['name' => 'Zboží', 'sale_price_with_vat' => '-1']);
        self::assertSame(400, $negative['status']);
        self::assertSame('validation_failed', $negative['body']['error']['code'] ?? null);
        $tooPrecise = $this->call('create', $supplierId, ['name' => 'Zboží', 'sale_price_with_vat' => '1.1234567']);
        self::assertSame(400, $tooPrecise['status']);
        $text = $this->call('create', $supplierId, ['name' => 'Zboží', 'sale_price_with_vat' => 'abc']);
        self::assertSame(400, $text['status']);

        $withoutRate = $this->call('create', $supplierId, ['name' => 'Bez sazby', 'sale_price_with_vat' => '50.5']);
        self::assertSame(201, $withoutRate['status']);
        self::assertSame('50.50', $withoutRate['body']['sale_price_with_vat']);
        self::assertSame('50.50', $withoutRate['body']['sale_price_without_vat']);
    }

    public function testProductEditorSavesGrossPrice(): void
    {
        $supplierId = $this->createSupplier();
        $created = $this->call('create', $supplierId, ['name' => 'Zboží v editoru', 'vat_rate_id' => $this->vat21]);
        $card = $created['body'];

        $saved = $this->container->get(ProductEditorService::class)->save($supplierId, (int) $card['id'], [
            'row_version' => $card['row_version'],
            'item' => [
                'name' => $card['name'], 'sku' => $card['sku'], 'vat_rate_id' => $this->vat21,
                'sale_price_without_vat' => '123.88', 'sale_price_with_vat' => '149.90',
            ],
        ]);

        self::assertSame('149.90', $saved['sale_price_with_vat']);
        self::assertSame('123.884298', $saved['sale_price_without_vat']);
    }

    /** @return array<string,mixed> */
    private function get(int $supplierId, int $id): array
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/api/stock/items/' . $id)
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'accountant']);
        $response = $this->action->get($request, new Response(), ['id' => (string) $id]);
        $response->getBody()->rewind();
        return (array) json_decode((string) $response->getBody(), true);
    }

    /** @return array{status:int, body:array<string,mixed>} */
    private function call(string $method, int $supplierId, array $body, ?int $itemId = null): array
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest($method === 'create' ? 'POST' : 'PUT', '/api/stock/items')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'accountant'])
            ->withParsedBody($body);
        $response = $method === 'create'
            ? $this->action->create($request, new Response())
            : $this->action->update($request, new Response(), ['id' => (string) $itemId]);
        $response->getBody()->rewind();
        $decoded = json_decode((string) $response->getBody(), true);
        return ['status' => $response->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }
}
