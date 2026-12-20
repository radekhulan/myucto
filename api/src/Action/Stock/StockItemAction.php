<?php

declare(strict_types=1);

namespace MyInvoice\Action\Stock;

use MyInvoice\Action\Accounting\AccountingActionSupport;
use MyInvoice\Http\Json;
use MyInvoice\Http\PosCatalogQuery;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\StockItemRepository;
use MyInvoice\Repository\StockCategoryRepository;
use MyInvoice\Repository\StockLevelRepository;
use MyInvoice\Repository\StockItemCustomerPriceRepository;
use MyInvoice\Repository\StockPackagingUnitRepository;
use MyInvoice\Repository\StockTrackingRepository;
use MyInvoice\Service\Eet\EetStoredValueCalculator;
use MyInvoice\Service\Stock\StockItemPackagingService;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\ClientStockItemPolicy;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Accounting\Product\ProductPostingDefaults;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Eshop\Pricing\EffectivePriceResolver;
use MyInvoice\Service\Eshop\CatalogFilter;
use MyInvoice\Service\Eshop\EshopException;
use MyInvoice\Service\Eshop\ProductCardService;
use MyInvoice\Service\Invoice\UnitPricePrecision;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Pdf\StockItemMovementsPdfRenderer;
use MyInvoice\Service\Stock\PosWeightedBarcodes;
use MyInvoice\Service\Stock\StockReportXlsxExporter;
use MyInvoice\Service\Stock\StockValuation;
use MyInvoice\Service\Stock\StockItemLifecycleService;
use MyInvoice\Service\Stock\StockItemDuplicationService;
use MyInvoice\Service\Stock\StockItemIntrastatValidator;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockItemTemplateService;
use MyInvoice\Service\Stock\StockSalePrice;
use MyInvoice\Support\Pagination;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Skladové karty (Epic SKLAD).
 *
 *   GET    /api/stock/items/search                 — našeptávač (autocomplete)
 *   GET    /api/stock/items/scan                   — přesné dohledání kódu ze čtečky (?code=)
 *   GET    /api/stock/items                        — seznam, stránkovaný (filtry: type, active, q, only_below_min)
 *   POST   /api/stock/items                        — nová karta
 *   GET    /api/stock/items/{id}                   — detail
 *   PUT    /api/stock/items/{id}                   — úprava
 *   DELETE /api/stock/items/{id}                   — smazání (jen bez pohybů; jinak deaktivace)
 *   GET    /api/stock/items/{id}/movements         — skladová kniha karty (stránkovaná, s běžnou bilancí,
 *                                                     dokladem a protistranou podle práv k fakturám)
 *   GET    /api/stock/items/{id}/movements/export  — export skladové karty (?format=pdf|xlsx)
 */
final class StockItemAction
{
    use AccountingActionSupport;
    use GuardsStockEnabled;

    /** E-shop parametry z formuláře nové karty, které při založení ukládá {@see ProductCardService::updateForEditor()}. */
    private const CREATE_ESHOP_FIELDS = ['manufacturer_id', 'warranty_months', 'delivery_days', 'weight_g', 'pricing_base', 'export_eshop'];

    public function __construct(
        private readonly Connection $db,
        private readonly StockItemRepository $items,
        private readonly StockLevelRepository $levels,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        private readonly StockItemMovementsPdfRenderer $movementsPdf,
        private readonly StockReportXlsxExporter $xlsx,
        private readonly EffectivePriceResolver $effectivePrice,
        private readonly StockItemLifecycleService $lifecycle,
        private readonly StockItemDuplicationService $duplication,
        private readonly StockItemTemplateService $templates,
        private readonly StockItemIntrastatValidator $intrastat,
        private readonly StockTrackingRepository $tracking,
        private readonly StockPackagingUnitRepository $packagingUnits,
        private readonly StockItemCustomerPriceRepository $customerPrices,
        private readonly ProductCardService $productCards,
        private readonly PosWeightedBarcodes $weightedBarcodes,
        private readonly StockCategoryRepository $stockCategories,
    ) {}

    /**
     * Doplní řádkům platnou cenu (akční cena nad standardní cenotvorbou, migrace
     * 1328). Cena se NIKDY nečte přímo ze `sale_price_without_vat` — jediná cesta
     * je {@see EffectivePriceResolver}, aby doklad, seznam i našeptávač quotovaly
     * totéž. Dávkově = konstantní počet dotazů bez ohledu na počet řádků.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function withEffectivePrice(int $supplierId, array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $resolved = $this->effectivePrice->resolveMany($supplierId, $ids);
        foreach ($rows as &$row) {
            $r = $resolved[(int) $row['id']] ?? null;
            $row['effective_price']     = $r['unit_price'] ?? ($row['sale_price_without_vat'] ?? null);
            $row['promo_price']         = ($r !== null && $r['promo_applied']) ? $r['promo']['promo_price'] : null;
            $row['promo_label']         = ($r !== null && $r['promo_applied']) ? $r['promo']['label'] : null;
            $row['promo_qty_available'] = $r['promo_qty_available'] ?? null;
        }
        unset($row);
        return $rows;
    }

    public function list(Request $request, Response $response): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) {
            return $err;
        }
        $q = $request->getQueryParams();
        if (RequestAuthorization::isClientType($request) && ($q['sort'] ?? '') === 'value') {
            return Json::error($response, 'forbidden_fields', 'Klientská role nemá přístup k ocenění zásob.', 403);
        }
        try {
            $filters = CatalogFilter::normalize($q);
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 400);
        }
        // Volitelný sloupec seznamu: hodnota jednoho parametru karty (ne filtr). Parametry
        // spravuje e-shop, bez práva ho číst se sloupec tiše vynechá.
        if (($q['display_attribute_id'] ?? '') !== '') {
            $displayAttributeId = filter_var($q['display_attribute_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($displayAttributeId === false) {
                return Json::error($response, 'validation_failed', 'display_attribute_id musí být kladné celé číslo.', 400);
            }
            if (RequestAuthorization::allows($request, 'eshop', AccessLevel::READ)) {
                $filters['display_attribute_id'] = $displayAttributeId;
            }
        }

        $p = Pagination::fromQuery($q, 50);
        [$rows, $total] = $this->items->listPaged($supplierId, $filters, $p['per_page'], $p['offset']);
        $rows = $this->withSearchMatch($supplierId, $this->withEffectivePrice($supplierId, $rows), (string) ($filters['q'] ?? ''));
        return Json::ok($response, Pagination::envelope(array_map(fn (array $row): array => $this->visibleItem($request, $row), $this->withSetFlag($supplierId, $rows)), $total, $p['page'], $p['per_page']));
    }

    /**
     * `is_set` = karta má definici sady, `set_id` = ID pro `/api/v1/stock/sets/{id}`
     * (shodné s ID karty), jinak null. Sada je vždy karta bez skladové zásoby.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function withSetFlag(int $supplierId, array $rows): array
    {
        $ids = array_map(static fn (array $r): int => (int) $r['id'], array_filter($rows, static fn (array $r): bool => !(bool) ($r['is_stocked'] ?? true)));
        $sets = [];
        if ($ids !== []) {
            $stmt = $this->db->pdo()->prepare('SELECT stock_item_id FROM product_sets WHERE supplier_id = ? AND stock_item_id IN ('
                . implode(',', array_fill(0, count($ids), '?')) . ')');
            $stmt->execute([$supplierId, ...array_values($ids)]);
            $sets = array_flip(array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN) ?: []));
        }
        foreach ($rows as $i => $row) {
            $isSet = isset($sets[(int) $row['id']]);
            $rows[$i]['is_set'] = $isSet;
            $rows[$i]['set_id'] = $isSet ? (int) $row['id'] : null;
        }
        return $rows;
    }

    public function search(Request $request, Response $response): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) {
            return $err;
        }
        $q = $request->getQueryParams();
        $limit = max(1, min(200, (int) ($q['limit'] ?? 50)));
        $term = trim((string) ($q['q'] ?? ''));
        $rows = $this->items->search($supplierId, $term, $limit);
        $warehouseId = !empty($q['warehouse_id']) ? (int) $q['warehouse_id'] : null;
        return $this->searchResponse($request, $response, $supplierId, $term, $rows, $warehouseId);
    }

    public function posPicker(Request $request, Response $response): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) return $err;
        $q = $request->getQueryParams();
        $categoryId = !isset($q['category']) ? null : filter_var($q['category'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($categoryId === false) {
            return Json::error($response, 'validation_failed', 'Neplatná kategorie pokladního katalogu.', 400);
        }
        try {
            $term = PosCatalogQuery::searchTerm($q['q'] ?? '');
            $itemIds = PosCatalogQuery::itemIds($q['ids'] ?? null);
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 400);
        }
        if ($categoryId !== null) {
            $category = $this->stockCategories->find($supplierId, $categoryId);
            if ($category === null || $category['archived']) return Json::ok($response, []);
        }
        $rows = $this->items->search($supplierId, $term, PosCatalogQuery::LIMIT, $categoryId, $itemIds, true);
        return $this->searchResponse($request, $response, $supplierId, $term, $rows, null);
    }

    public function posCategories(Request $request, Response $response): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) return $err;
        $rows = $this->stockCategories->listForSupplier($supplierId);
        $names = array_column($rows, 'name', 'id');
        $data = [];
        foreach ($rows as $row) {
            if ($row['archived']) continue;
            $parents = array_values(array_filter(explode('/', trim($row['path'], '/'))));
            $labels = array_map(static fn (string $id): ?string => $names[(int) $id] ?? null, $parents);
            $data[] = ['id' => (string) $row['id'], 'name' => implode(' / ', array_filter($labels)) ?: $row['name']];
        }
        return Json::ok($response, $data);
    }

    private function searchResponse(Request $request, Response $response, int $supplierId, string $term, array $rows, ?int $warehouseId): Response
    {
        $rows = $this->withSearchMatch(
            $supplierId,
            $this->withPackaging($supplierId, $this->withEffectivePrice($supplierId, $rows), $term),
            $term,
        );
        $rows = $this->withStockLevel($supplierId, $rows, $warehouseId);
        return Json::ok($response, array_map(fn (array $row): array => $this->visibleItem($request, $row), $this->withSetFlag($supplierId, $rows)));
    }

    /**
     * Kód načtený čtečkou (EAN karty, EAN balení nebo kód karty) - jen přesné shody,
     * ve stejném tvaru jako našeptávač; `matched_unit` = balení, jehož EAN se načetl.
     */
    public function scan(Request $request, Response $response): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) {
            return $err;
        }
        $q = $request->getQueryParams();
        $code = mb_substr(trim((string) ($q['code'] ?? '')), 0, 100);
        if ($code === '') {
            return Json::error($response, 'stock_scan_code_required', 'Chybí načtený kód.', 422);
        }
        $rows = $this->items->scanMatches($supplierId, $code);
        if ($rows === [] && ($q['pos_weighted'] ?? null) === '1' && RequestAuthorization::canUsePosSession($request)
            && !RequestAuthorization::isClientType($request)) {
            try {
                $weighted = $this->weightedBarcodes->match($supplierId, $code);
                $rows = $weighted === null ? [] : [$weighted];
            } catch (StockException $error) {
                return Json::error($response, $error->errorCode, $error->getMessage(), $error->httpStatus);
            }
        }
        $warehouseId = !empty($q['warehouse_id']) ? (int) $q['warehouse_id'] : null;
        $rows = $this->withPackaging($supplierId, $this->withEffectivePrice($supplierId, $rows), $code);
        $rows = $this->withStockLevel($supplierId, $rows, $warehouseId);
        return Json::ok($response, array_map(fn (array $row): array => $this->visibleItem($request, $row), $this->withSetFlag($supplierId, $rows)));
    }

    /**
     * `qty` = stav karty v základní jednotce stejně jako GET /stock/availability
     * (součet aktivních prodejních skladů, s `warehouse_id` jen ten sklad), aby
     * nabídka v editoru dokladu ukazovala totéž číslo jako řádek po výběru.
     * Skladová karta bez pohybu má `0.000`, neskladová (`is_stocked` = false) null.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function withStockLevel(int $supplierId, array $rows, ?int $warehouseId): array
    {
        $stocked = array_values(array_map(
            static fn (array $r): int => (int) $r['id'],
            array_filter($rows, static fn (array $r): bool => (bool) ($r['is_stocked'] ?? true)),
        ));
        $levels = $stocked === [] ? [] : $this->levels->availability($supplierId, $stocked, $warehouseId);
        foreach ($rows as $i => $row) {
            $rows[$i]['qty'] = ($row['is_stocked'] ?? true) ? ($levels[(int) $row['id']] ?? '0.000') : null;
        }
        return $rows;
    }

    /**
     * `search_match` = kde karta hledanému textu vyhověla, pokud ne v kódu, názvu
     * ani EAN (sériové číslo, šarže, textový parametr); jinak null. Rozhoduje SQL
     * se stejnou kolací jako hledání ({@see StockItemRepository::searchMatches()}).
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function withSearchMatch(int $supplierId, array $rows, string $term): array
    {
        $matches = trim($term) === '' ? [] : $this->items->searchMatches(
            $supplierId,
            array_map(static fn (array $r): int => (int) $r['id'], $rows),
            $term,
        );
        foreach ($rows as $i => $row) {
            $rows[$i]['search_match'] = $matches[(int) $row['id']] ?? null;
        }
        return $rows;
    }

    /**
     * Balení karet pro editor dokladu (issue #17): `units` jako GET /packaging
     * (bez `in_use`; jen balení, nikdy převodní jednotky šarží), `matched_unit`
     * = kód balení, jehož EAN přesně odpovídá hledanému textu — načtený čárový
     * kód kartonu tak rovnou vybere karton — a `has_customer_prices`. Editor
     * zapíná novou logiku jen pro karty s balením nebo zákaznickými cenami;
     * `effective_price` zůstává beze změny (CZK, dnes, bez klienta).
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function withPackaging(int $supplierId, array $rows, string $term): array
    {
        if ($rows === []) {
            return $rows;
        }
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $units = $this->tracking->unitsForItems($supplierId, $ids);
        $withPrices = $this->customerPrices->itemsWithPrices($supplierId, $ids);
        $names = $units === [] ? [] : $this->packagingUnits->byLowerCode($supplierId);
        foreach ($rows as &$row) {
            $row['has_customer_prices'] = isset($withPrices[(int) $row['id']]);
            $row['units'] = [];
            $row['matched_unit'] = null;
            foreach ($units[(int) $row['id']] ?? [] as $u) {
                $row['units'][] = StockItemPackagingService::unitPayload($u, $names[mb_strtolower($u['unit_code'])]['name'] ?? null);
                if ($term !== '' && $u['ean'] !== null && (string) $u['ean'] === $term) {
                    $row['matched_unit'] = $u['unit_code'];
                }
            }
        }
        unset($row);
        return $rows;
    }

    public function get(Request $request, Response $response, array $args): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) {
            return $err;
        }
        $item = $this->items->find($supplierId, (int) $args['id']);
        if ($item === null) {
            return Json::error($response, 'not_found', 'Skladová karta nenalezena.', 404);
        }
        return Json::ok($response, $this->visibleItem($request, $this->withSetFlag($supplierId, $this->withPackaging($supplierId, $this->withEffectivePrice($supplierId, [$item]), ''))[0]));
    }

    public function create(Request $request, Response $response): Response
    {
        if (!$this->requireItemWrite($request, $response, $err)) {
            return $err;
        }
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) {
            return $err;
        }
        $body = (array) ($request->getParsedBody() ?? []);
        if (RequestAuthorization::isClientType($request) && ClientStockItemPolicy::forbiddenFields($body) !== []) {
            return Json::error($response, 'forbidden_fields', 'Klientská role může měnit pouze provozní údaje skladové karty.', 403);
        }
        // E-shop parametry z formuláře nové karty zapisuje editor produktu, proto se stejným právem.
        $eshop = array_intersect_key($body, array_flip(self::CREATE_ESHOP_FIELDS));
        if ($eshop !== [] && !$this->requirePermission($request, $response, 'eshop.write', AccessLevel::WRITE, $err)) {
            return $err;
        }
        [$data, $validationErr] = $this->validate($response, $body);
        if ($validationErr !== null) {
            return $validationErr;
        }
        // Volba Skladová položka z formuláře nové karty; hotové kartě ji mění editor produktu.
        $data['is_stocked'] = (bool) ($body['is_stocked'] ?? true);
        if ($this->items->findBySku($supplierId, $data['sku']) !== null) {
            return Json::error($response, 'sku_taken', 'Skladová karta s tímto SKU už existuje.', 409);
        }
        [$accounts, $accountErr] = $this->postingAccounts($response, $supplierId, $body);
        if ($accountErr !== null) {
            return $accountErr;
        }
        [$eetKind, $eetKindErr] = self::eetItemKind($response, $body);
        if ($eetKindErr !== null) {
            return $eetKindErr;
        }
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $id = $this->items->insert($supplierId, $data);
            if ($eshop !== []) {
                $base = $this->items->find($supplierId, $id) ?? throw new \LogicException('Nová skladová karta chybí.');
                $this->productCards->updateForEditor($supplierId, $id, $base, $eshop);
            }
            if (!RequestAuthorization::isClientType($request)) $this->items->updatePostingAccounts($supplierId, $id, $accounts);
            if ($eetKind !== null) $this->items->updateEetItemKind($supplierId, $id, $eetKind);
            if ($ownTx) {
                $pdo->commit();
            }
        } catch (EshopException $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->details);
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        $this->log($request, 'stock.item_created', $id, ['sku' => $data['sku']]);
        return Json::ok($response, $this->visibleItem($request, $this->items->find($supplierId, $id)), 201);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        if (!$this->requireItemWrite($request, $response, $err)) {
            return $err;
        }
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) {
            return $err;
        }
        $id = (int) $args['id'];
        $existing = $this->items->find($supplierId, $id);
        if ($existing === null) {
            return Json::error($response, 'not_found', 'Skladová karta nenalezena.', 404);
        }
        $body = (array) ($request->getParsedBody() ?? []);
        if (RequestAuthorization::isClientType($request) && ClientStockItemPolicy::forbiddenFields($body) !== []) {
            return Json::error($response, 'forbidden_fields', 'Klientská role může měnit pouze provozní údaje skladové karty.', 403);
        }
        [$data, $validationErr] = $this->validate($response, $body, $existing);
        if ($validationErr !== null) {
            return $validationErr;
        }
        $bySku = $this->items->findBySku($supplierId, $data['sku']);
        if ($bySku !== null && (int) $bySku['id'] !== $id) {
            return Json::error($response, 'sku_taken', 'Skladová karta s tímto SKU už existuje.', 409);
        }
        if ($data['tracking_mode'] !== ($existing['tracking_mode'] ?? 'none')) {
            $stmt = $this->db->pdo()->prepare('SELECT 1 FROM stock_tracking_units WHERE supplier_id = ? AND stock_item_id = ? LIMIT 1');
            $stmt->execute([$supplierId, $id]);
            if ($stmt->fetchColumn() !== false) {
                return Json::error($response, 'tracking_mode_in_use', 'Režim sledování nelze změnit po prvním pohybu šarže nebo sériového čísla.', 409);
            }
            $stmt = $this->db->pdo()->prepare('SELECT 1 FROM stock_location_movements WHERE supplier_id = ? AND stock_item_id = ? LIMIT 1');
            $stmt->execute([$supplierId, $id]);
            if ($stmt->fetchColumn() !== false) {
                return Json::error($response, 'tracking_mode_in_use', 'Režim sledování nelze změnit po prvním pohybu karty na skladové lokaci.', 409);
            }
            // Výběr kusů na rozpracované faktuře (2016) by po změně režimu nešel uložit ani vydat.
            if ($this->db->hasColumn('invoice_items', 'tracking_json')) {
                $stmt = $this->db->pdo()->prepare(
                    "SELECT 1 FROM invoice_items ii
                       JOIN invoices i ON i.id = ii.invoice_id AND i.supplier_id = ?
                      WHERE ii.stock_item_id = ? AND ii.tracking_json IS NOT NULL AND i.status <> 'cancelled'
                      LIMIT 1"
                );
                $stmt->execute([$supplierId, $id]);
                if ($stmt->fetchColumn() !== false) {
                    return Json::error($response, 'tracking_mode_in_use', 'Režim sledování nelze změnit, faktura už u karty vybrala sériová čísla nebo šarže.', 409);
                }
            }
            $stmt = $this->db->pdo()->prepare('SELECT 1 FROM stock_levels WHERE supplier_id = ? AND stock_item_id = ? AND qty <> 0 LIMIT 1');
            $stmt->execute([$supplierId, $id]);
            if ($stmt->fetchColumn() !== false) {
                return Json::error($response, 'tracking_mode_stock_exists', 'Režim sledování lze zapnout jen při nulovém stavu karty.', 409);
            }
        }
        [$accounts, $accountErr] = $this->postingAccounts($response, $supplierId, $body);
        if ($accountErr !== null) {
            return $accountErr;
        }
        [$eetKind, $eetKindErr] = self::eetItemKind($response, $body);
        if ($eetKindErr !== null) {
            return $eetKindErr;
        }
        $expectedVersion = RequestAuthorization::isClientType($request) ? (int) ($body['row_version'] ?? 0) : null;
        if (!$this->items->update($supplierId, $id, $data, $expectedVersion)) {
            if ($data['item_type'] !== $existing['item_type'] && $this->items->isAccountingTypeLocked($supplierId, $id)) {
                return Json::error($response, 'stock_accounting_item_type_locked',
                    'Druh zásoby nelze změnit po jejím zachycení ve skladové evidenci způsobu A.', 409);
            }
            return Json::error($response, 'version_conflict', 'Skladová karta se změnila; načtěte ji znovu.', 409);
        }
        if (!RequestAuthorization::isClientType($request)) $this->items->updatePostingAccounts($supplierId, $id, $accounts);
        if ($eetKind !== null) $this->items->updateEetItemKind($supplierId, $id, $eetKind);
        $this->log($request, 'stock.item_updated', $id, ['sku' => $data['sku']] + $accounts + ($eetKind !== null ? ['eet_item_kind' => $eetKind] : []));
        return Json::ok($response, $this->visibleItem($request, $this->items->find($supplierId, $id)));
    }

    /**
     * PUT /api/stock/items/{id}/posting-defaults — jen výchozí účet výnosů / nákladů karty
     * (F1). Samostatně od úpravy karty, aby nesahal na `row_version` editoru produktu.
     */
    public function updateAccounts(Request $request, Response $response, array $args): Response
    {
        if (!$this->requireWrite($request, $response, $err)) {
            return $err;
        }
        $supplierId = $this->currentSupplierId($request);
        $id = (int) $args['id'];
        if ($this->items->find($supplierId, $id) === null) {
            return Json::error($response, 'not_found', 'Skladová karta nenalezena.', 404);
        }
        $body = (array) ($request->getParsedBody() ?? []);
        [$accounts, $accountErr] = $this->postingAccounts($response, $supplierId, $body);
        if ($accountErr !== null) {
            return $accountErr;
        }
        $this->items->updatePostingAccounts($supplierId, $id, $accounts);
        $this->log($request, 'stock.item_accounts_updated', $id, $accounts);
        $item = $this->items->find($supplierId, $id);
        return Json::ok($response, [
            'revenue_account_code' => $item['revenue_account_code'] ?? null,
            'expense_account_code' => $item['expense_account_code'] ?? null,
        ]);
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        if (!$this->requireItemWrite($request, $response, $err)) {
            return $err;
        }
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) {
            return $err;
        }
        $id = (int) $args['id'];
        $existing = $this->items->find($supplierId, $id);
        if ($existing === null) {
            return Json::error($response, 'not_found', 'Skladová karta nenalezena.', 404);
        }
        if ($this->items->hasMovements($supplierId, $id)) {
            return Json::error(
                $response,
                'item_in_use',
                'Skladovou kartu nelze smazat — má skladové pohyby. Deaktivujte ji místo mazání.',
                409,
                ['suggestion' => 'deactivate'],
            );
        }
        // Řádky objednávek si nesou vlastní popis a kartu nepotřebují. Rezervace, expedice,
        // inventury, sestavy a varianty bez karty smysl nemají a mazání zastaví cizí klíč.
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $this->items->delete($supplierId, $id);
            if ($ownTx) {
                $pdo->commit();
            }
        } catch (\PDOException $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (($e->errorInfo[0] ?? null) !== '23000') {
                throw $e;
            }
            return Json::error(
                $response,
                'item_in_use',
                'Skladovou kartu nelze smazat — používají ji rezervace, expedice, inventura, sestava nebo varianta. Deaktivujte ji místo mazání.',
                409,
                ['suggestion' => 'deactivate'],
            );
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        $this->log($request, 'stock.item_deleted', $id, []);
        return Json::ok($response, ['deleted' => true]);
    }

    public function lifecycle(Request $request, Response $response, array $args): Response
    {
        if (!$this->requireLifecycleWrite($request, $response, $err)) return $err;
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) return $err;
        $body = (array) ($request->getParsedBody() ?? []);
        try {
            $item = $this->lifecycle->transition($supplierId, (int) $args['id'], (string) ($body['status'] ?? ''), (int) ($body['row_version'] ?? 0));
        } catch (StockException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->details);
        }
        $this->log($request, 'stock.item_lifecycle_changed', (int) $args['id'], ['status' => $item['lifecycle_status']]);
        return Json::ok($response, $item);
    }

    public function duplicate(Request $request, Response $response, array $args): Response
    {
        if (!$this->requireLifecycleWrite($request, $response, $err)) return $err;
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) return $err;
        try {
            $item = $this->duplication->duplicate($supplierId, (int) $args['id'], (array) ($request->getParsedBody() ?? []));
        } catch (StockException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->details);
        }
        $this->log($request, 'stock.item_duplicated', (int) $item['id'], ['source_id' => (int) $args['id']]);
        return Json::ok($response, $item, 201);
    }

    public function templates(Request $request, Response $response): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) return $err;
        return Json::ok($response, $this->templates->list($supplierId));
    }

    public function saveTemplate(Request $request, Response $response, array $args): Response
    {
        if (!$this->requireLifecycleWrite($request, $response, $err)) return $err;
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) return $err;
        try {
            $template = $this->templates->save($supplierId, (int) $args['id'], (array) ($request->getParsedBody() ?? []));
        } catch (StockException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->details);
        }
        $this->log($request, 'stock.item_template_saved', (int) $args['id'], ['template_id' => $template['id']]);
        return Json::ok($response, $template, 201);
    }

    public function deleteTemplate(Request $request, Response $response, array $args): Response
    {
        if (!$this->requireLifecycleWrite($request, $response, $err)) return $err;
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) return $err;
        try {
            $this->templates->delete($supplierId, (int) $args['templateId'], (int) ($request->getQueryParams()['row_version'] ?? 0));
        } catch (StockException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->details);
        }
        return Json::ok($response, ['deleted' => true]);
    }

    public function applyTemplate(Request $request, Response $response, array $args): Response
    {
        if (!$this->requireLifecycleWrite($request, $response, $err)) return $err;
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) return $err;
        try {
            $item = $this->templates->apply($supplierId, (int) $args['templateId'], (array) ($request->getParsedBody() ?? []));
        } catch (StockException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->details);
        }
        $this->log($request, 'stock.item_template_applied', (int) $item['id'], ['template_id' => (int) $args['templateId']]);
        return Json::ok($response, $item, 201);
    }

    private function requireLifecycleWrite(Request $request, Response $response, ?Response &$err): bool
    {
        return $this->requirePermission($request, $response, 'stock.items.write', AccessLevel::WRITE, $err)
            && $this->requirePermission($request, $response, 'eshop.write', AccessLevel::WRITE, $err);
    }

    /** Skladová kniha karty (stránkovaná) s běžnou bilancí (running balance). */
    public function movements(Request $request, Response $response, array $args): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) {
            return $err;
        }
        $itemId = (int) $args['id'];
        if ($this->items->find($supplierId, $itemId) === null) {
            return Json::error($response, 'not_found', 'Skladová karta nenalezena.', 404);
        }

        $q = $request->getQueryParams();
        $limit  = max(1, min(500, (int) ($q['limit'] ?? 100)));
        $offset = max(0, (int) ($q['offset'] ?? 0));
        $warehouseId = !empty($q['warehouse_id']) ? (int) $q['warehouse_id'] : null;
        $from = !empty($q['from']) ? (string) $q['from'] : null;
        $to   = !empty($q['to']) ? (string) $q['to'] : null;

        $baseOpts = array_filter([
            'warehouse_id' => $warehouseId,
            'from'         => $from,
            'to'           => $to,
        ], static fn ($v): bool => $v !== null);

        $order = $q['order'] ?? 'asc';
        if (!in_array($order, ['asc', 'desc'], true)) {
            return Json::error($response, 'validation_failed', 'Řazení pohybů musí být asc nebo desc.', 400);
        }
        if ($order === 'desc') {
            // Nejnovější nahoře: stránka se čte po indexu od konce a počáteční stav
            // před jejím nejstarším řádkem = součet celé knihy ve filtru − novější
            // řádky před stránkou − řádky stránky. Celá kniha se neřadí.
            $totals = $this->levels->ledgerTotals($supplierId, $itemId, $baseOpts);
            $pageOpts = $baseOpts + ['order' => 'desc', 'transfer_in' => $totals['transfer_in'] > 0];
            $rows = $offset >= $totals['count'] ? [] : $this->withDocumentAccess($request, $this->levels->ledgerForItem(
                $supplierId, $itemId, $pageOpts + ['limit' => $limit, 'offset' => $offset],
            ));
            $newerT = StockValuation::qtyToT($this->levels->ledgerQtyBefore($supplierId, $itemId, $pageOpts, min($offset, $totals['count'])));
            $openingT = StockValuation::qtyToT($totals['qty']) - $newerT;
            foreach ($rows as $r) {
                $openingT -= StockValuation::qtyToT((string) $r['qty_signed']);
            }
            $rows = array_reverse($rows);
        } else {
            // Počáteční bilance = součet qty_signed VŠECH řádků PŘED touto stránkou
            // (stejné filtry) jedním SUM v DB; dřív se řádky načítaly přes ledgerForItem,
            // jehož strop 500 řádků bilanci od sedmé stránky tiše uřízl.
            $openingT = StockValuation::qtyToT($this->levels->ledgerQtyBefore($supplierId, $itemId, $baseOpts, $offset));
            $rows = $this->withDocumentAccess($request, $this->levels->ledgerForItem(
                $supplierId, $itemId, $baseOpts + ['limit' => $limit, 'offset' => $offset],
            ));
        }
        $runningT = $openingT;
        foreach ($rows as &$r) {
            $runningT += StockValuation::qtyToT((string) $r['qty_signed']);
            $r['balance_after'] = StockValuation::tToDecimal($runningT);
        }
        unset($r);

        return Json::ok($response, [
            'items'           => $order === 'desc' ? array_reverse($rows) : $rows,
            'opening_balance' => StockValuation::tToDecimal($openingT),
            'limit'           => $limit,
            'offset'          => $offset,
        ]);
    }

    /** Export skladové karty (PDF/XLSX) — kompletní historie (batch fetch přes ledgerForItem, repo limit 500/page). */
    public function movementsExport(Request $request, Response $response, array $args): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) {
            return $err;
        }
        $itemId = (int) $args['id'];
        $item = $this->items->find($supplierId, $itemId);
        if ($item === null) {
            return Json::error($response, 'not_found', 'Skladová karta nenalezena.', 404);
        }

        $format = strtolower(trim((string) ($request->getQueryParams()['format'] ?? '')));
        if (!in_array($format, ['pdf', 'xlsx'], true)) {
            return Json::error($response, 'validation_failed', "format musí být 'pdf' nebo 'xlsx'.", 422);
        }

        $q = $request->getQueryParams();
        $baseOpts = array_filter([
            'warehouse_id' => !empty($q['warehouse_id']) ? (int) $q['warehouse_id'] : null,
            'from'         => !empty($q['from']) ? (string) $q['from'] : null,
            'to'           => !empty($q['to']) ? (string) $q['to'] : null,
        ], static fn ($v): bool => $v !== null);

        $movements = $this->fetchAllMovements($supplierId, $itemId, $baseOpts);
        $movements['items'] = $this->withDocumentAccess($request, $movements['items']);

        $out = $format === 'pdf'
            ? [
                'bytes'    => $this->movementsPdf->render(['item' => $item, 'movements' => $movements]),
                'filename' => 'skladova-karta-' . (string) $item['sku'] . '.pdf',
                'mime'     => 'application/pdf',
            ]
            : $this->xlsx->itemMovements($item, $movements);

        $this->log($request, 'stock.item_movements_exported', $itemId, ['format' => $format]);

        // Sanitizace názvu souboru — SKU je uživatelský vstup (bez charset filtru),
        // syrově by umožnilo header/Content-Disposition injection (uvozovka, /, \, CR/LF).
        $safeName = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $out['filename']) ?? 'export';

        $response->getBody()->write($out['bytes']);
        return $response
            ->withHeader('Content-Type', $out['mime'])
            ->withHeader('Content-Disposition', 'attachment; filename="' . $safeName . '"')
            ->withHeader('Content-Length', (string) strlen($out['bytes']))
            ->withHeader('Cache-Control', 'private, no-store');
    }

    /**
     * Pohyb nese číslo faktury, odběratele a prodejní cenu z FV, resp. číslo
     * a dodavatele z PF. Sklad smí vidět i role bez přístupu k fakturám; té se
     * údaje z dokladu, ke kterému nemá právo, vynulují (odkaz i protistrana).
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function withDocumentAccess(Request $request, array $rows): array
    {
        $invoices = RequestAuthorization::allows($request, 'invoices', AccessLevel::READ);
        $purchases = RequestAuthorization::allows($request, 'purchase_invoices', AccessLevel::READ);
        if ($invoices && $purchases) {
            return $rows;
        }
        foreach ($rows as &$r) {
            if (!$invoices && $r['invoice_id'] !== null) {
                $r['invoice_id'] = $r['invoice_number'] = $r['invoice_type'] = null;
                $r['sale_unit_price'] = $r['sale_unit'] = $r['sale_currency'] = null;
                $r['partner'] = null;
            }
            if (!$purchases && $r['purchase_invoice_id'] !== null) {
                $r['purchase_invoice_id'] = $r['purchase_invoice_number'] = null;
                $r['partner'] = null;
            }
        }
        unset($r);
        return $rows;
    }

    /**
     * Kompletní skladová kniha karty (bez stránkování) — batch přes ledgerForItem
     * po 500 (interní cap repo), s běžnou bilancí od začátku (A6, money-safe tisíciny).
     *
     * @param array<string,mixed> $baseOpts
     * @return array{items:list<array<string,mixed>>, opening_balance:string}
     */
    private function fetchAllMovements(int $supplierId, int $itemId, array $baseOpts): array
    {
        $rows = [];
        $offset = 0;
        $batch = 500;
        for ($i = 0; $i < 100; $i++) { // pojistka proti nekonečné smyčce (max 50 000 řádků)
            $page = $this->levels->ledgerForItem($supplierId, $itemId, $baseOpts + ['limit' => $batch, 'offset' => $offset]);
            if ($page === []) {
                break;
            }
            $rows = array_merge($rows, $page);
            $offset += $batch;
            if (count($page) < $batch) {
                break;
            }
        }

        $runningT = 0;
        foreach ($rows as &$r) {
            $runningT += StockValuation::qtyToT((string) $r['qty_signed']);
            $r['balance_after'] = StockValuation::tToDecimal($runningT);
        }
        unset($r);

        return ['items' => $rows, 'opening_balance' => StockValuation::tToDecimal(0)];
    }

    /**
     * @param array<string,mixed> $body
     * @param array<string,mixed>|null $existing
     * @return array{0:array<string,mixed>, 1:?Response}
     */
    /**
     * Druh položky pro EET z těla (`eet_item_kind`), null = beze změny. Klientská role
     * pole poslat nesmí (ClientStockItemPolicy ho mezi provozní údaje nepouští).
     *
     * @param array<string,mixed> $body
     * @return array{0:?string, 1:?Response}
     */
    private static function eetItemKind(Response $response, array $body): array
    {
        if (!array_key_exists('eet_item_kind', $body) || $body['eet_item_kind'] === null) {
            return [null, null];
        }
        $kind = $body['eet_item_kind'];
        if (!is_string($kind) || !in_array($kind, EetStoredValueCalculator::ITEM_KINDS, true)) {
            return [null, Json::error($response, 'validation_failed',
                "eet_item_kind musí být 'standard', 'specific_voucher' nebo 'stored_value'.", 400)];
        }
        return [$kind, null];
    }

    private function validate(Response $response, array $body, ?array $existing = null): array
    {
        $name = trim((string) ($body['name'] ?? $existing['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 255) {
            return [[], Json::error($response, 'validation_failed', 'Název karty je povinný (max 255 znaků).', 400)];
        }

        $sku = trim((string) ($body['sku'] ?? ($existing['sku'] ?? '')));
        if ($sku === '') {
            $sku = $this->slugFromName($name);
        }
        if (mb_strlen($sku) > 50) {
            return [[], Json::error($response, 'validation_failed', 'SKU má max 50 znaků.', 400)];
        }

        $itemType = (string) ($body['item_type'] ?? $existing['item_type'] ?? 'goods');
        if (!in_array($itemType, ['material', 'goods', 'product', 'service'], true)) {
            return [[], Json::error($response, 'validation_failed', "item_type musí být 'material', 'goods', 'product' nebo 'service'.", 400)];
        }
        if ($itemType === 'service' && $existing !== null && ($existing['item_type'] ?? '') !== 'service'
            && $this->items->hasMovements((int) $existing['supplier_id'], (int) $existing['id'])) {
            return [[], Json::error($response, 'item_has_movements', 'Kartu se skladovými pohyby nelze změnit na službu.', 409)];
        }

        $unit = trim((string) ($body['unit'] ?? $existing['unit'] ?? 'ks'));
        if ($unit === '') {
            $unit = 'ks';
        }

        $trackingMode = (string) ($body['tracking_mode'] ?? $existing['tracking_mode'] ?? 'none');
        if (!in_array($trackingMode, ['none', 'lot', 'serial'], true)) {
            return [[], Json::error($response, 'validation_failed', "tracking_mode musí být 'none', 'lot' nebo 'serial'.", 400)];
        }
        if ($itemType === 'service') {
            $trackingMode = 'none';
        }

        try {
            $intrastat = $this->intrastat->normalize($body, $existing);
        } catch (\InvalidArgumentException $e) {
            return [[], Json::error($response, 'validation_failed', $e->getMessage(), 400)];
        }

        $salePrice = $body['sale_price_without_vat'] ?? null;
        if ($salePrice !== null && $salePrice !== ''
            && (!is_numeric($salePrice) || preg_match('/^-?\d{1,10}(?:\.\d+)?$/D', trim((string) $salePrice)) !== 1
                || !UnitPricePrecision::isWithinPrecision($salePrice))) {
            return [[], Json::error($response, 'validation_failed', 'Prodejní cena musí být číslo s nejvýše šesti desetinnými místy.', 400)];
        }

        $data = [
            'sku'                    => $sku,
            'name'                   => $name,
            'item_type'              => $itemType,
            'unit'                   => $unit,
            'tracking_mode'          => $trackingMode,
            'ean'                    => array_key_exists('ean', $body)
                ? $this->nullable($body['ean']) : ($existing['ean'] ?? null),
            'vat_rate_id'            => array_key_exists('vat_rate_id', $body)
                ? (($body['vat_rate_id'] !== null && $body['vat_rate_id'] !== '') ? (int) $body['vat_rate_id'] : null)
                : ($existing['vat_rate_id'] ?? null),
            'sale_price_without_vat' => array_key_exists('sale_price_without_vat', $body)
                ? (($body['sale_price_without_vat'] !== null && $body['sale_price_without_vat'] !== '') ? (string) $body['sale_price_without_vat'] : null)
                : ($existing['sale_price_without_vat'] ?? null),
            'min_qty'                => array_key_exists('min_qty', $body)
                ? (($body['min_qty'] !== null && $body['min_qty'] !== '') ? (string) $body['min_qty'] : null)
                : ($existing['min_qty'] ?? null),
            ...$intrastat,
            'is_active'              => array_key_exists('is_active', $body) ? (bool) $body['is_active'] : (bool) ($existing['is_active'] ?? true),
            'note'                   => array_key_exists('note', $body)
                ? (trim((string) $body['note']) !== '' ? trim((string) $body['note']) : null)
                : ($existing['note'] ?? null),
        ];
        try {
            $data = StockSalePrice::apply($this->db, $data, $body);
        } catch (\InvalidArgumentException $e) {
            return [[], Json::error($response, 'validation_failed', $e->getMessage(), 400)];
        }
        return [$data, null];
    }

    /**
     * Výchozí účet výnosů / nákladů karty (F1). Jen klíče přítomné v těle — úprava bez nich
     * účty nemění. Účet musí být v rozvrhu firmy, aktivní a výsledkový (6xx / 5xx).
     *
     * @param array<string,mixed> $body
     * @return array{0:array<string,?string>, 1:?Response}
     */
    private function postingAccounts(Response $response, int $supplierId, array $body): array
    {
        try {
            return [(new ProductPostingDefaults($this->db))->accountsFromPayload($supplierId, $body), null];
        } catch (\InvalidArgumentException $e) {
            return [[], Json::error($response, 'invalid_account', $e->getMessage(), 400)];
        }
    }

    private function requireItemWrite(Request $request, Response $response, ?Response &$err): bool
    {
        // Interní zápis si ponechává účetní bránu, protože podporuje také účty.
        // Klient zapisuje jen provozní allowlist bez účetních a e-shop polí.
        return RequestAuthorization::isClientType($request)
            ? $this->requirePermission($request, $response, 'stock.items.write', AccessLevel::WRITE, $err)
            : $this->requireWrite($request, $response, $err);
    }

    private function visibleItem(Request $request, array $item): array
    {
        return RequestAuthorization::isClientType($request) ? ClientStockItemPolicy::item($item) : $item;
    }

    private function nullable(mixed $v): ?string
    {
        $s = trim((string) $v);
        return $s === '' ? null : $s;
    }

    /** Jednoduchý slug z názvu (bez diakritiky, VELKÁ, jen [A-Z0-9-]) — fallback SKU. */
    private function slugFromName(string $name): string
    {
        $s = \MyInvoice\Support\Slugifier::slug($name, '-', 'upper', 50);
        if ($s === '') {
            $s = 'SKU-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
        }
        return $s;
    }

    private function log(Request $request, string $action, int $id, array $payload): void
    {
        $this->logger->log(
            $action,
            $this->userId($request),
            'stock_item',
            $id,
            $payload,
            $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
            $request->getHeaderLine('User-Agent'),
            $this->currentSupplierId($request),
        );
    }
}
