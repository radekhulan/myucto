<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Action\Stock\StockItemAction;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Service\Eshop\CategoryTreeService;
use PHPUnit\Framework\Attributes\Group;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

#[Group('integration')]
final class StockPosCatalogTest extends StockTestCase
{
    public function testRegisterCatalogBrowsesSubcategoriesAndFavoritesWithinCurrentSupplier(): void
    {
        $sid = $this->createSupplier();
        $otherSid = $this->createSupplier();
        $coffee = $this->item($sid, 'POS-COFFEE');
        $cake = $this->item($sid, 'POS-CAKE');
        $inactive = $this->item($sid, 'POS-INACTIVE', 'goods', false);
        $foreign = $this->item($otherSid, 'POS-FOREIGN');
        $tree = $this->container->get(CategoryTreeService::class);
        $root = $tree->create($sid, ['code' => 'pos-menu', 'name' => 'Menu']);
        $leaf = $tree->create($sid, ['code' => 'pos-hot', 'name' => 'Teplé', 'parent_id' => $root['id']]);
        $archived = $tree->create($sid, ['code' => 'pos-old', 'name' => 'Dřívější']);
        $foreignCategory = $tree->create($otherSid, ['code' => 'pos-foreign', 'name' => 'Cizí']);
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE stock_categories SET archived = 1 WHERE id = ?')->execute([$archived['id']]);
        $link = $pdo->prepare('INSERT INTO stock_item_categories (supplier_id, stock_item_id, category_id) VALUES (?, ?, ?)');
        $link->execute([$sid, $coffee, $leaf['id']]);
        $link->execute([$sid, $inactive, $leaf['id']]);
        $link->execute([$otherSid, $foreign, $foreignCategory['id']]);

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/stock/items/pos-picker')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $sid);
        $action = $this->container->get(StockItemAction::class);
        $categories = $action->posCategories($request, new Response());
        self::assertSame(200, $categories->getStatusCode());
        self::assertSame([
            ['id' => (string) $root['id'], 'name' => 'Menu'],
            ['id' => (string) $leaf['id'], 'name' => 'Menu / Teplé'],
        ], json_decode((string) $categories->getBody(), true, flags: JSON_THROW_ON_ERROR));

        foreach ([
            [[], [$cake, $coffee]],
            [['category' => (string) $root['id']], [$coffee]],
            [['category' => (string) $foreignCategory['id']], []],
            [['category' => (string) $archived['id']], []],
            [['q' => 'POS-CAKE', 'ids' => "$cake,$foreign,$inactive"], [$cake]],
            [['q' => 'POS-CAKE', 'ids' => "$coffee,$foreign"], []],
        ] as [$query, $expected]) {
            $response = $action->posPicker($request->withQueryParams($query), new Response());
            self::assertSame(200, $response->getStatusCode());
            self::assertSame($expected, array_column(json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR), 'id'));
        }
        $oldSearch = $action->search($request, new Response());
        self::assertSame([], json_decode((string) $oldSearch->getBody(), true, flags: JSON_THROW_ON_ERROR));
        $bad = $action->posPicker($request->withQueryParams(['ids' => '0']), new Response());
        self::assertSame(400, $bad->getStatusCode());
    }
}
