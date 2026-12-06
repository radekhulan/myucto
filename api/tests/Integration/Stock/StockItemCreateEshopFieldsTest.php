<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Action\Stock\StockItemAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\EffectiveRole;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * E-shop parametry z formuláře nové karty (výrobce, cenová báze, hmotnost, záruka, dodací
 * lhůta, export) se ukládají už při založení, stejnou validací a stejným právem jako
 * v editoru produktu. Data jsou syntetická.
 */
#[Group('integration')]
final class StockItemCreateEshopFieldsTest extends StockTestCase
{
    public function testNewCardStoresEshopFieldsFromTheForm(): void
    {
        $sid = $this->createSupplier();
        $manufacturerId = $this->manufacturer($sid);

        $created = $this->create($sid, [
            'sku' => 'NEW-ESHOP',
            'name' => 'Nová karta s e-shopem',
            'manufacturer_id' => $manufacturerId,
            'pricing_base' => 'manual',
            'weight_g' => 250,
            'warranty_months' => 24,
            'delivery_days' => 3,
            'export_eshop' => true,
        ]);

        self::assertSame(201, $created['status']);
        $item = $this->itemsRepo->find($sid, (int) $created['body']['id']);
        self::assertNotNull($item);
        self::assertSame($manufacturerId, (int) $item['manufacturer_id']);
        self::assertSame('manual', $item['pricing_base']);
        self::assertSame(250, (int) $item['weight_g']);
        self::assertSame(24, (int) $item['warranty_months']);
        self::assertSame(3, (int) $item['delivery_days']);
        self::assertTrue((bool) $item['export_eshop']);
        self::assertTrue((bool) $item['is_stocked'], 'Bez volby zůstává karta skladová.');
        self::assertSame($manufacturerId, (int) $created['body']['manufacturer_id'], 'Odpověď vrací uložený stav.');
    }

    public function testEshopIntegersAcceptValidBoundariesAndEmptyFields(): void
    {
        $sid = $this->createSupplier();
        $created = $this->create($sid, [
            'sku' => 'NEW-ESHOP-LIMITS',
            'name' => 'Hraniční e-shop parametry',
            'weight_g' => '4294967295',
            'warranty_months' => 65535,
            'delivery_days' => 0,
        ]);
        self::assertSame(201, $created['status']);
        self::assertEquals(4294967295, $created['body']['weight_g']);
        self::assertEquals(65535, $created['body']['warranty_months']);
        self::assertEquals(0, $created['body']['delivery_days']);

        $empty = $this->create($sid, [
            'sku' => 'NEW-ESHOP-EMPTY',
            'name' => 'Prázdné e-shop parametry',
            'weight_g' => null,
            'warranty_months' => '',
        ]);
        self::assertSame(201, $empty['status']);
        self::assertNull($empty['body']['weight_g']);
        self::assertNull($empty['body']['warranty_months']);
    }

    public function testForeignManufacturerIsRejectedAndNoCardIsCreated(): void
    {
        $sid = $this->createSupplier();
        $foreignManufacturerId = $this->manufacturer($this->createSupplier());

        $created = $this->create($sid, [
            'sku' => 'NEW-FOREIGN-MF',
            'name' => 'Karta s cizím výrobcem',
            'manufacturer_id' => $foreignManufacturerId,
        ]);

        self::assertSame(422, $created['status']);
        self::assertSame('manufacturer_invalid', $created['body']['error']['code']);
        self::assertNull($this->itemsRepo->findBySku($sid, 'NEW-FOREIGN-MF'), 'Karta se v transakci vrátí.');
    }

    public function testEshopFieldsNeedEshopWritePermission(): void
    {
        $sid = $this->createSupplier();
        $stockOnly = new EffectiveRole(1, 'Sklad bez e-shopu', 'staff', true, [
            'accounting' => AccessLevel::WRITE->value,
            'stock.items.write' => AccessLevel::WRITE->value,
        ]);

        $refused = $this->create($sid, ['sku' => 'NEW-NO-ESHOP', 'name' => 'Bez práva e-shopu', 'warranty_months' => 12], $stockOnly);
        self::assertSame(403, $refused['status']);
        self::assertNull($this->itemsRepo->findBySku($sid, 'NEW-NO-ESHOP'));

        $plain = $this->create($sid, ['sku' => 'NEW-PLAIN', 'name' => 'Jen skladová pole', 'is_stocked' => false], $stockOnly);
        self::assertSame(201, $plain['status'], 'Skladová pole a Skladová položka právo e-shopu nepotřebují.');
    }

    #[DataProvider('invalidEshopIntegers')]
    public function testInvalidEshopIntegerDoesNotCreateCard(string $field, mixed $value): void
    {
        $sid = $this->createSupplier();
        $created = $this->create($sid, ['sku' => 'NEW-INVALID-ESHOP', 'name' => 'Neplatný e-shop parametr', $field => $value]);

        self::assertSame(422, $created['status']);
        self::assertSame('invalid_eshop_number', $created['body']['error']['code']);
        self::assertSame($field, $created['body']['error']['field']);
        self::assertNull($this->itemsRepo->findBySku($sid, 'NEW-INVALID-ESHOP'));
    }

    public static function invalidEshopIntegers(): iterable
    {
        yield 'záporná záruka' => ['warranty_months', -1];
        yield 'dodací lhůta mimo SMALLINT' => ['delivery_days', 65536];
        yield 'hmotnost mimo INT' => ['weight_g', 4294967296];
        yield 'desetinná hmotnost' => ['weight_g', 1.5];
        yield 'nečíselná záruka' => ['warranty_months', 'nedostupná'];
    }

    /** @param array<string,mixed> $body @return array{status:int,body:array<string,mixed>} */
    private function create(int $supplierId, array $body, ?EffectiveRole $role = null): array
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/stock/items')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => $role === null ? 'admin' : 'readonly'])
            ->withParsedBody($body);
        if ($role !== null) {
            $request = $request->withAttribute('auth.effective_role', $role);
        }
        $response = $this->container->get(StockItemAction::class)->create($request, new Response());
        $response->getBody()->rewind();
        $decoded = json_decode((string) $response->getBody(), true);

        return ['status' => $response->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }

    private function manufacturer(int $supplierId): int
    {
        $this->db->pdo()->prepare('INSERT INTO manufacturers (supplier_id, code, name) VALUES (?, ?, ?)')
            ->execute([$supplierId, 'MF-' . bin2hex(random_bytes(4)), 'Testovací výrobce']);
        return (int) $this->db->pdo()->lastInsertId();
    }
}
