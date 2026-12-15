<?php

declare(strict_types=1);

namespace MyInvoice\Service\Eshop\Import;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\StockItemPriceRepository;
use MyInvoice\Repository\StockItemRepository;
use MyInvoice\Service\Eshop\EshopException;
use MyInvoice\Service\Eshop\ManufacturerResolver;
use MyInvoice\Service\Eshop\ProductCardService;
use MyInvoice\Service\Eshop\Pricing\PriceWriteService;
use MyInvoice\Service\Eshop\Pricing\PriceCalculationService;
use MyInvoice\Repository\ProductMasterRepository;
use MyInvoice\Service\Eshop\ProductMasterService;
use MyInvoice\Service\Eshop\ProductRelationService;
use MyInvoice\Service\Oss\OssItemPlanner;
use MyInvoice\Support\LocaleNumber;
use MyInvoice\Support\Slugifier;

/**
 * Zápis jednoho řádku Importu zboží do karty. Volá ho náhled (zkušební zápis v savepointu),
 * aplikace importu i příjem dodávky ze souboru, proto se pole zadaná lidsky (sazba DPH
 * v procentech, výrobce názvem, kód modelu, parametry hodnotou) překládají na odkazy až tady.
 *
 * Vrácený stav může nést `import_refs` (id dohledaná podle názvu nebo kódu, pro porovnání
 * náhledu s aplikací nezávisle na id nově založených záznamů) a `import_created` (co zápis
 * založil, pro hlášku v náhledu). Obojí {@see self::comparable()} z porovnání vynechá.
 */
final class CatalogImportWriter
{
    /** Kód modelu se ukládá jako externí id hlavního produktu v jednom jmenném prostoru firmy. */
    public const MODEL_SOURCE_KEY = 'catalog.model_code';
    private const CORE = ['sku', 'name', 'unit', 'ean', 'item_type', 'vat_rate_id', 'min_qty', 'is_active', 'note'];
    private const PRODUCT = ['manufacturer_id', 'warranty_months', 'delivery_days', 'weight_g', 'export_eshop',
        'is_stocked', 'pricing_base', 'categories', 'tag_ids', 'i18n', 'attributes', 'fees'];

    /**
     * Osy nově zakládaného hlavního produktu podle kódu modelu v rámci dávky: první řádek modelu
     * je určí a další řádky téhož modelu je převezmou i ve zkušebním zápisu náhledu, kde hlavní
     * produkt prvního řádku po vrácení savepointu zmizel.
     *
     * @var array<int,array<string,list<int>>>
     */
    private array $modelAxes = [];

    /**
     * Číselníky čtené po řádcích (parametry s volbami, výrobci podle názvu, hlavní produkty
     * podle kódu modelu, sazby, názvy pro náhled) se v dávce čtou jednou. Zápis, který něco
     * založil, je zahodí ({@see self::forgetStored()}): zkušební zápis náhledu se vrací
     * a jeho nové id by v paměti zůstala.
     *
     * @var array<int,array<int,array<string,mixed>|false>>
     */
    private array $definitionCache = [];
    /** @var array<int,array<string,?array{id:int, archived:bool}>> */
    private array $manufacturerCache = [];
    /** @var array<int,array<string,?array{id:int, status:string, axes:list<int>}>> */
    private array $modelCache = [];
    /** @var array<int,array<string,\MyInvoice\Service\Vat\VatRateMatch>> */
    private array $vatCache = [];
    /** @var array<int,array<int,?string>> */
    private array $manufacturerNames = [];
    /** @var array<int,?string> */
    private array $vatPercents = [];
    /** @var array<int,array<int,list<int>>> */
    private array $axesCache = [];

    public function __construct(
        private readonly Connection $db,
        private readonly StockItemRepository $items,
        private readonly ProductCardService $cards,
        private readonly PriceWriteService $prices,
        private readonly StockItemPriceRepository $priceRows,
        private readonly PriceCalculationService $calculation,
        private readonly ProductMasterRepository $masters,
        private readonly ProductMasterService $masterService,
        private readonly ProductRelationService $relations,
        private readonly ManufacturerResolver $manufacturers,
        private readonly OssItemPlanner $vatRates,
    ) {}

    /**
     * @param array<string,list<array{id:int,sku:string,name:string}>>|null $eanIndex předem načtené karty podle EANu
     *        ({@see self::eanIndex()}); náhled je načte pro celou dávku jedním dotazem
     */
    public function identify(int $supplierId, array $profile, array $values, ?array $eanIndex = null): ?array
    {
        if ($profile['identity'] === 'ean') {
            $ean = trim((string) ($values['ean'] ?? ''));
            if ($ean === '') {
                throw new \InvalidArgumentException('import_identity_required');
            }
            $key = self::eanKey($ean);
            $cards = $eanIndex !== null && array_key_exists($key, $eanIndex) ? $eanIndex[$key] : ($this->eanIndex($supplierId, [$ean])[$key] ?? []);
            if (count($cards) > 1) {
                throw new EshopException('import_ean_ambiguous', sprintf('EAN %s mají karty %s. Ponechte EAN jen u jedné z nich.',
                    $ean, implode(', ', array_column($cards, 'sku'))), 422, ['ean' => $ean, 'items' => $cards]);
            }
            if ($cards === []) {
                return null;
            }
            return $this->items->find($supplierId, $cards[0]['id'])
                ?? throw new EshopException('unavailable', 'Karta není dostupná.', 422);
        }
        if ($profile['identity'] === 'sku') {
            return $this->items->findBySku($supplierId, $values['sku']);
        }
        if ($profile['identity'] === 'id') {
            $item = $this->items->find($supplierId, $values['id']);
            if ($item === null) {
                throw new EshopException('unavailable', 'Karta není dostupná.', 422);
            }
            return $item;
        }
        $stmt = $this->db->pdo()->prepare("SELECT internal_id FROM external_entity_map
            WHERE supplier_id = ? AND source_key = ? AND entity_type = 'stock_item' AND external_id = ?");
        $stmt->execute([$supplierId, $profile['source_key'], $values['external_id']]);
        $id = $stmt->fetchColumn();
        if ($id === false) {
            return null;
        }
        $item = $this->items->find($supplierId, (int) $id);
        if ($item === null) {
            throw new EshopException('external_identity_unavailable', 'Externí identita odkazuje na nedostupnou kartu.', 422);
        }
        return $item;
    }

    /**
     * Karty firmy podle EANů jedním dotazem (index `idx_si_supplier_ean`).
     *
     * @param list<string> $eans
     * @return array<string,list<array{id:int,sku:string,name:string}>> klíč = {@see self::eanKey()}
     */
    public function eanIndex(int $supplierId, array $eans): array
    {
        $eans = array_values(array_unique(array_filter(array_map(static fn ($ean): string => trim((string) $ean), $eans),
            static fn (string $ean): bool => $ean !== '')));
        if ($eans === []) {
            return [];
        }
        $index = array_fill_keys(array_map(self::eanKey(...), $eans), []);
        foreach (array_chunk($eans, 500) as $chunk) {
            $stmt = $this->db->pdo()->prepare('SELECT id, sku, name, ean FROM stock_items WHERE supplier_id = ? AND ean IN ('
                . implode(',', array_fill(0, count($chunk), '?')) . ') ORDER BY id');
            $stmt->execute([$supplierId, ...$chunk]);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $index[self::eanKey((string) $row['ean'])][] = ['id' => (int) $row['id'], 'sku' => (string) $row['sku'], 'name' => (string) $row['name']];
            }
        }
        return $index;
    }

    /** Zapomene vše, co si writer pamatuje mezi řádky; worker ho volá na začátku každé dávky. */
    public function resetCache(): void
    {
        $this->modelAxes = [];
        $this->vatCache = [];
        $this->forgetStored();
    }

    private function forgetStored(): void
    {
        $this->definitionCache = [];
        $this->manufacturerCache = [];
        $this->modelCache = [];
        $this->manufacturerNames = [];
        $this->vatPercents = [];
        $this->axesCache = [];
    }

    /**
     * Názvy výrobce, sazby, hlavního produktu a parametrů potřebuje náhled jen u profilu, který
     * tato pole mapuje; starší profily tak nečtou nic navíc.
     */
    public static function displayNames(array $profile, array $values = []): bool
    {
        $fields = ['vat_rate', 'manufacturer_name', 'model_code', 'attribute_values'];
        foreach (array_keys(is_array($profile['mapping'] ?? null) ? $profile['mapping'] : []) as $field) {
            if (in_array($field, $fields, true) || CatalogImportProfile::attributeId((string) $field) !== null) {
                return true;
            }
        }
        return array_intersect_key($values, array_flip($fields)) !== [];
    }

    public static function eanKey(string $ean): string
    {
        return mb_strtolower(trim($ean), 'UTF-8');
    }

    public function state(int $supplierId, int $itemId, bool $displayNames = false): array
    {
        $card = $this->cards->get($supplierId, $itemId);
        if ($card === null) {
            throw new EshopException('unavailable', 'Karta není dostupná.', 422);
        }
        $fields = array_merge(self::CORE, self::PRODUCT, ['id', 'row_version', 'sale_price_without_vat']);
        $state = array_intersect_key($card, array_flip($fields));
        $state['prices'] = $this->priceRows->listForItem($supplierId, $itemId);
        $state['categories'] = $this->withCategoryNames($supplierId, $state['categories'] ?? []);
        $context = $this->masters->variantContext($supplierId, $itemId);
        $state['master_id'] = $context['master_id'] ?? null;
        $state['variant_options'] = $card['variant']['options'] ?? [];
        $state['inheritance'] = $card['variant']['inheritance'] ?? [];
        $state['relations'] = $this->relations->get($supplierId, $itemId)['items'];
        return $displayNames ? $this->withDisplayNames($supplierId, $state, $card['variant']['master_name'] ?? null) : $state;
    }

    public function write(int $supplierId, array $profile, array $values, ?int $expectedId, ?int $expectedVersion): array
    {
        $created = [];
        try {
            return $this->writeRow($supplierId, $profile, $values, $expectedId, $expectedVersion, $created);
        } finally {
            if ($created !== []) {
                $this->forgetStored();
            }
        }
    }

    private function writeRow(int $supplierId, array $profile, array $values, ?int $expectedId, ?int $expectedVersion, array &$created): array
    {
        $displayNames = self::displayNames($profile, $values);
        $pdo = $this->db->pdo();
        if (!$pdo->inTransaction()) {
            throw new \LogicException('Import requires an active item transaction.');
        }
        $current = $this->identify($supplierId, $profile, $values);
        if (($current === null ? null : (int) $current['id']) !== $expectedId
            || ($current !== null && (int) $current['row_version'] !== $expectedVersion)) {
            throw new EshopException('version_conflict', 'Karta byla od náhledu změněna.', 409);
        }
        if (($profile['mode'] === 'create' && $current !== null) || ($profile['mode'] === 'update' && $current === null)) {
            throw new EshopException('import_mode_conflict', 'Řádek neodpovídá zvolenému režimu importu.', 422);
        }
        $refs = ['manufacturers' => [], 'masters' => [], 'options' => []];
        if (array_key_exists('manufacturer_code', $values) && $values['manufacturer_code'] === null) {
            $values['manufacturer_id'] = null;
        } elseif (isset($values['manufacturer_code'])) {
            $stmt = $pdo->prepare('SELECT id FROM manufacturers WHERE supplier_id = ? AND code = ?');
            $stmt->execute([$supplierId, $values['manufacturer_code']]);
            $manufacturer = $stmt->fetchColumn();
            if ($manufacturer === false || (isset($values['manufacturer_id']) && $values['manufacturer_id'] !== (int) $manufacturer)) {
                throw new EshopException('manufacturer_invalid', 'Výrobce není dostupný nebo mapování není jednoznačné.', 422);
            }
            $values['manufacturer_id'] = (int) $manufacturer;
        }
        if (array_key_exists('manufacturer_name', $values)) {
            $values = $this->withManufacturerName($supplierId, $profile, $values, $refs, $created);
        }
        if (array_key_exists('vat_rate', $values)) {
            $values = $this->withVatPercent($supplierId, $profile, $values);
        }
        unset($values['vat_date']);
        if (isset($values['master_external_id'])) {
            if (!is_string($profile['source_key'] ?? null) || $profile['source_key'] === '') {
                throw new EshopException('import_source_key_required', 'Externí master vyžaduje source_key.', 422);
            }
            $stmt = $pdo->prepare("SELECT internal_id FROM external_entity_map
                WHERE supplier_id = ? AND source_key = ? AND entity_type = 'product_master' AND external_id = ?");
            $stmt->execute([$supplierId, $profile['source_key'], $values['master_external_id']]);
            $masterId = $stmt->fetchColumn();
            if ($masterId === false || (isset($values['master_id']) && $values['master_id'] !== (int) $masterId)) {
                throw new EshopException('master_invalid', 'Master produktu není dostupný nebo mapování není jednoznačné.', 422);
            }
            $values['master_id'] = (int) $masterId;
        }
        if (isset($values['attribute_values']) || isset($values['model_code'])) {
            $values = $this->withAttributeValues($supplierId, $profile, $values, $current, $refs, $created);
        }
        if (isset($values['category_code'])) {
            $values = $this->withCategoryCode($supplierId, $values, $current === null ? [] : $this->cards->get($supplierId, $expectedId)['categories'] ?? []);
        }
        $base = array_replace($current ?? ['sku' => '', 'name' => '', 'item_type' => 'goods', 'unit' => 'ks', 'is_active' => true],
            array_intersect_key($values, array_flip(self::CORE)));
        if ($current === null && $profile['identity'] === 'ean' && ($base['sku'] ?? '') === '') {
            // Dodavatel posílá jen EAN: nová karta dostane EAN i jako SKU.
            $base['sku'] = mb_substr(trim((string) $values['ean']), 0, 50);
        }
        if (($base['sku'] ?? '') === '' || ($base['name'] ?? '') === '') {
            throw new EshopException('import_required_value', 'Nová karta vyžaduje SKU a název.', 422);
        }
        if (isset($base['vat_rate_id'])) {
            $stmt = $pdo->prepare('SELECT id FROM vat_rates WHERE id = ?');
            $stmt->execute([$base['vat_rate_id']]);
            if ($stmt->fetchColumn() === false) {
                throw new EshopException('vat_rate_invalid', 'Sazba DPH není dostupná.', 422);
            }
        }
        $sameSku = $this->items->findBySku($supplierId, $base['sku']);
        if ($sameSku !== null && (int) $sameSku['id'] !== $expectedId) {
            throw new EshopException('sku_taken', 'SKU patří jiné kartě.', 422);
        }
        if ($current === null) {
            $id = $this->items->insert($supplierId, $base);
        } else {
            $id = $expectedId;
            if (!$this->items->updateVersioned($supplierId, $id, $expectedVersion, $base)) {
                throw new EshopException('version_conflict', 'Karta byla od náhledu změněna.', 409);
            }
        }
        $product = array_intersect_key($values, array_flip(self::PRODUCT));
        if ($product !== []) {
            $this->cards->updateForEditor($supplierId, $id, $current ?? $base, $product);
        }
        if (array_key_exists('prices', $values)) {
            if (array_key_exists('price', $values)) {
                throw new EshopException('import_price_mapping_conflict', 'Mapujte cenu v CZK nebo měnové ceny, ne obě pole současně.', 422);
            }
            if ($values['prices'] === []) {
                foreach ($this->priceRows->listForItem($supplierId, $id) as $price) {
                    $this->prices->delete($supplierId, $id, $price['currency_code']);
                }
            } else {
                $this->prices->save($supplierId, $id, $values['prices'], false);
            }
        } elseif (array_key_exists('price', $values)) {
            if ($values['price'] === null) {
                $this->prices->delete($supplierId, $id, 'CZK');
            } else {
                $this->prices->save($supplierId, $id, [['currency_code' => 'CZK', 'price_mode' => 'fixed',
                    'fixed_price' => $values['price'], 'rounding' => 'none', 'is_manual_override' => false, 'use_pricing_rules' => false]], false);
            }
        } elseif (array_intersect(array_keys($product), ['manufacturer_id', 'categories', 'pricing_base']) !== []) {
            $this->calculation->recompute($supplierId, $id);
        }
        if ($profile['identity'] === 'external_id' && $current === null) {
            $pdo->prepare("INSERT INTO external_entity_map (supplier_id, source_key, entity_type, external_id, internal_id)
                VALUES (?, ?, 'stock_item', ?, ?)")->execute([$supplierId, $profile['source_key'], $values['external_id'], $id]);
        }
        if (array_intersect(['master_id', 'variant_options', 'inheritance'], array_keys($values)) !== []) {
            $this->writeVariant($supplierId, $id, $values);
        }
        if (array_key_exists('relations', $values)) {
            $card = $this->cards->get($supplierId, $id)
                ?? throw new EshopException('unavailable', 'Karta není dostupná.', 422);
            $this->relations->replace($supplierId, $id, ['row_version' => $card['row_version'], 'items' => $values['relations']]);
        }
        $state = $this->state($supplierId, $id, $displayNames);
        $refs = array_filter($refs);
        if ($refs !== []) {
            $state['import_refs'] = $refs;
        }
        if ($created !== []) {
            $state['import_created'] = $created;
        }
        return $state;
    }

    /** Název jen pro čitelný náhled; zápis ho nečte. */
    private function withCategoryNames(int $supplierId, array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $ids = array_map(static fn (array $row): int => (int) $row['category_id'], $rows);
        $stmt = $this->db->pdo()->prepare('SELECT id, name FROM stock_categories WHERE supplier_id = ? AND id IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute([$supplierId, ...$ids]);
        $names = $stmt->fetchAll(\PDO::FETCH_KEY_PAIR);
        return array_map(static fn (array $row): array => $row + ['name' => $names[$row['category_id']] ?? null], $rows);
    }

    /**
     * Zařadí kartu do kategorie podle kódu a vyřadí ji z ostatních kategorií se stejným nadřazeným.
     * Zařazení v jiných větvích zůstává. Kategorie v kořeni se odmítne, sourozenci by byly všechny kořenové.
     */
    private function withCategoryCode(int $supplierId, array $values, array $current): array
    {
        $code = $values['category_code'];
        unset($values['category_code']);
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT id, parent_id FROM stock_categories WHERE supplier_id = ? AND code = ?');
        $stmt->execute([$supplierId, $code]);
        $target = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($target === false || $target['parent_id'] === null) {
            throw new EshopException('import_category_invalid', 'Kategorie s tímto kódem neexistuje nebo nemá nadřazenou kategorii.', 422);
        }
        $targetId = (int) $target['id'];
        $stmt = $pdo->prepare('SELECT id FROM stock_categories WHERE supplier_id = ? AND parent_id = ?');
        $stmt->execute([$supplierId, $target['parent_id']]);
        $siblings = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        $inGroup = array_values(array_filter($current, static fn (array $row): bool => in_array((int) $row['category_id'], $siblings, true)));
        if (count($inGroup) === 1 && (int) $inGroup[0]['category_id'] === $targetId) {
            return $values;
        }
        $others = array_values(array_filter($current, static fn (array $row): bool => !in_array((int) $row['category_id'], $siblings, true)));
        $values['categories'] = [...$others, [
            'category_id' => $targetId,
            'is_primary' => array_filter(array_column($inGroup, 'is_primary')) !== [],
            'display_order' => $inGroup[0]['display_order'] ?? count($current),
        ]];
        return $values;
    }

    /**
     * Stav bez polí, která se mezi náhledem a aplikací mění bez změny obsahu (id, verze, čas
     * výpočtu, názvy pro zobrazení). Id dohledaná podle názvu nebo kódu se nahradí tímto
     * názvem: výrobce nebo model založený v náhledu dostane při aplikaci jiné id.
     *
     * @param array{manufacturers?:array<int,string>, masters?:array<int,string>, options?:array<int,string>} $refs
     *        další náhrady id (např. ze stavu po zápisu pro porovnání se stavem před ním)
     */
    /**
     * Výrobce podle názvu (bez ohledu na velikost písmen). Neznámý výrobce je chyba řádku,
     * pokud profil nedovolí ho založit (`create_missing_manufacturers`). Archivovaný výrobce
     * je chyba vždy: přiřadit ho nelze a založit druhého téhož jména také ne.
     */
    private function withManufacturerName(int $supplierId, array $profile, array $values, array &$refs, array &$created): array
    {
        if (array_key_exists('manufacturer_code', $values) || array_key_exists('manufacturer_id', $values)) {
            throw new EshopException('import_manufacturer_mapping_conflict', 'Výrobce mapujte názvem, nebo kódem či ID, ne obojím.', 422);
        }
        $name = $values['manufacturer_name'];
        unset($values['manufacturer_name']);
        if ($name === null) {
            $values['manufacturer_id'] = null;
            return $values;
        }
        $name = trim((string) $name);
        $key = ManufacturerResolver::key($name);
        if ($key === '' || mb_strlen($name) > 150) {
            throw new EshopException('import_manufacturer_invalid', 'Název výrobce je prázdný nebo delší než 150 znaků.', 422);
        }
        if (!array_key_exists($key, $this->manufacturerCache[$supplierId] ?? [])) {
            $this->manufacturerCache[$supplierId][$key] = $this->manufacturers->matchNames($supplierId, [$name])[$key] ?? null;
        }
        $match = $this->manufacturerCache[$supplierId][$key];
        if ($match !== null && $match['archived']) {
            throw new EshopException('import_manufacturer_archived', sprintf('Výrobce „%s" je v číselníku archivovaný. Obnovte ho, nebo v souboru použijte jiný název.', $name),
                422, ['manufacturer_name' => $name, 'manufacturer_id' => $match['id']]);
        }
        $found = [$key => $match['id'] ?? null];
        if ($found[$key] === null) {
            if (($profile['create_missing_manufacturers'] ?? false) !== true) {
                throw new EshopException('import_manufacturer_not_found', sprintf('Výrobce „%s" v číselníku není.', $name), 422,
                    ['manufacturer_name' => $name]);
            }
            $found = $this->manufacturers->resolveNames($supplierId, [$name], true);
            $created['manufacturers'][] = $name;
        }
        $values['manufacturer_id'] = $found[$key];
        $refs['manufacturers'][$found[$key]] = 'name:' . $key;
        return $values;
    }

    /**
     * Sazba DPH v procentech se páruje na tuzemskou sazbu platnou k datu řádku (`vat_date`,
     * např. datum dokladu příjmu), jinak k datu profilu, jinak k dnešku. Sazba, která k tomu
     * datu neplatí, je chyba řádku; karta nesmí tiše dostat historickou sazbu.
     */
    private function withVatPercent(int $supplierId, array $profile, array $values): array
    {
        if (array_key_exists('vat_rate_id', $values)) {
            throw new EshopException('import_vat_rate_conflict', 'Sazbu DPH mapujte v procentech, nebo jako ID sazby, ne obojím.', 422);
        }
        $raw = $values['vat_rate'];
        $rowDate = $values['vat_date'] ?? null;
        unset($values['vat_rate'], $values['vat_date']);
        if ($raw === null) {
            $values['vat_rate_id'] = null;
            return $values;
        }
        try {
            $percent = CatalogImportProfile::vatPercent($raw);
        } catch (\InvalidArgumentException) {
            throw new EshopException('import_vat_rate_invalid', 'Sazba DPH musí být procento, např. 21 nebo 12 %.', 422,
                ['vat_rate' => is_scalar($raw) ? (string) $raw : null]);
        }
        $date = is_string($rowDate) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $rowDate) ? $rowDate
            : (is_string($profile['vat_date'] ?? null) ? $profile['vat_date'] : date('Y-m-d'));
        $match = $this->vatCache[$supplierId][$percent . '|' . $date] ??= $this->vatRates->resolveDomesticRate($supplierId, (float) $percent, $date);
        $label = rtrim(rtrim($percent, '0'), '.');
        $day = (new \DateTimeImmutable($date))->format('j. n. Y');
        if (!$match->found()) {
            throw new EshopException('import_vat_rate_not_found', sprintf('Sazba DPH %s %% není v číselníku sazeb k %s.', $label, $day), 422,
                ['vat_rate' => $percent, 'date' => $date]);
        }
        if ($match->isWarning()) {
            $stmt = $this->db->pdo()->prepare('SELECT valid_from, valid_to FROM vat_rates WHERE id = ?');
            $stmt->execute([$match->id]);
            $validity = $stmt->fetch(\PDO::FETCH_ASSOC) ?: ['valid_from' => null, 'valid_to' => null];
            $format = static fn (string $value): string => (new \DateTimeImmutable($value))->format('j. n. Y');
            $window = $validity['valid_to'] === null ? 'platí od ' . $format((string) $validity['valid_from'])
                : 'platila ' . $format((string) $validity['valid_from']) . ' až ' . $format((string) $validity['valid_to']);
            throw new EshopException('import_vat_rate_not_found', sprintf('Sazba DPH %s %% k %s neplatí (%s %s). Opravte sazbu v souboru, nebo datum sazby.',
                $label, $day, $match->code, $window), 422,
                ['vat_rate' => $percent, 'date' => $date, 'code' => $match->code, 'valid_from' => $validity['valid_from'], 'valid_to' => $validity['valid_to']]);
        }
        $values['vat_rate_id'] = $match->id;
        return $values;
    }

    /**
     * Hodnoty parametrů (`attribute_values` = [attribute_id => text]) převede na zápis pole `attributes`
     * (doplní je ke stávajícím parametrům karty) a s kódem modelu (`model_code`) na `master_id`
     * a `variant_options`. Parametry, které jsou osou hlavního produktu, se zapisují jako volby varianty.
     */
    private function withAttributeValues(int $supplierId, array $profile, array $values, ?array $current, array &$refs, array &$created): array
    {
        $input = $values['attribute_values'] ?? [];
        unset($values['attribute_values']);
        if (!is_array($input)) {
            throw new EshopException('import_attribute_invalid', 'Hodnoty parametrů musí být pole podle ID parametru.', 422);
        }
        if ($input !== [] && array_key_exists('attributes', $values)) {
            throw new EshopException('import_attribute_mapping_conflict', 'Parametry mapujte jednotlivými sloupci, nebo jako JSON, ne obojím.', 422);
        }
        $definitions = $this->attributeDefinitions($supplierId, array_map('intval', array_keys($input)));
        $resolved = [];
        foreach ($input as $attributeId => $raw) {
            $attributeId = (int) $attributeId;
            $definition = $definitions[$attributeId] ?? throw new EshopException('import_attribute_invalid',
                sprintf('Parametr id=%d v číselníku parametrů není.', $attributeId), 422, ['attribute_id' => $attributeId]);
            $empty = $raw === null || trim((string) $raw) === '';
            if (!$empty && $definition['archived']) {
                throw new EshopException('import_attribute_archived', sprintf('Parametr „%s" je archivovaný, hodnotu do něj nelze zapsat.', $definition['name']),
                    422, ['attribute_id' => $attributeId, 'attribute_name' => $definition['name']]);
            }
            $resolved[$attributeId] = $empty ? null : $this->attributeEntries($supplierId, $profile, $definition, trim((string) $raw), $refs, $created);
        }

        $itemId = $current === null ? null : (int) $current['id'];
        $context = $itemId === null ? null : $this->masters->variantContext($supplierId, $itemId);
        $masterId = $values['master_id'] ?? $context['master_id'] ?? null;
        $axes = $masterId === null ? [] : $this->masterAxes($supplierId, (int) $masterId);
        if (isset($values['model_code'])) {
            [$masterId, $axes] = $this->resolveModel($supplierId, $profile, $values, $current, $resolved, $refs, $created);
            $values['master_id'] = $masterId;
        }
        unset($values['model_code']);

        $existing = $itemId === null ? [] : $this->attributeRows($supplierId, $itemId);
        if ($resolved !== []) {
            $keep = array_values(array_filter($existing, static fn (array $row): bool => !array_key_exists($row['attribute_id'], $resolved)
                || ($context !== null && in_array($row['attribute_id'], $axes, true))));
            $order = $existing === [] ? 0 : max(array_column($existing, 'display_order')) + 1;
            foreach ($resolved as $attributeId => $entries) {
                if ($entries === null || ($context !== null && in_array($attributeId, $axes, true))) {
                    continue;
                }
                $previous = array_values(array_filter($existing, static fn (array $row): bool => $row['attribute_id'] === $attributeId));
                foreach ($entries as $index => $entry) {
                    $keep[] = $entry + ['display_order' => isset($previous[0]) ? $previous[0]['display_order'] + $index : $order++];
                }
            }
            $values['attributes'] = $keep;
        }

        if ($masterId !== null && $axes !== [] && !array_key_exists('variant_options', $values)
            && (isset($values['master_id']) || array_intersect($axes, array_keys($resolved)) !== [])) {
            $currentOptions = [];
            foreach ($existing as $row) {
                if (in_array($row['attribute_id'], $axes, true) && $row['option_id'] !== null) {
                    $currentOptions[$row['attribute_id']] = $row['option_id'];
                }
            }
            $options = [];
            foreach ($axes as $axisId) {
                // Vymazaná hodnota osy (prázdná buňka s pravidlem vymazat) nesmí tiše ponechat původní volbu.
                $cleared = array_key_exists($axisId, $resolved) && $resolved[$axisId] === null;
                $optionId = isset($resolved[$axisId]) ? $resolved[$axisId][0]['option_id']
                    : ($context !== null && !$cleared ? ($currentOptions[$axisId] ?? null) : null);
                if ($optionId === null) {
                    $name = $definitions[$axisId]['name'] ?? $this->attributeDefinitions($supplierId, [$axisId])[$axisId]['name'] ?? (string) $axisId;
                    throw new EshopException('import_variant_option_missing', sprintf('Varianta modelu potřebuje hodnotu parametru „%s".', $name), 422,
                        ['attribute_id' => $axisId, 'attribute_name' => $name]);
                }
                $options[] = ['attribute_id' => $axisId, 'option_id' => $optionId];
            }
            $values['variant_options'] = $options;
        }
        return $values;
    }

    /**
     * Hlavní produkt podle kódu modelu; chybějící se založí s názvem z řádku a s osami podle
     * `variant_attributes` profilu (bez nich podle {@see self::derivedAxes()}).
     *
     * @return array{0:int, 1:list<int>} id hlavního produktu a jeho osy
     */
    private function resolveModel(int $supplierId, array $profile, array $values, ?array $current, array $resolved,
        array &$refs, array &$created): array
    {
        if (array_key_exists('master_id', $values) || array_key_exists('master_external_id', $values)) {
            throw new EshopException('import_model_mapping_conflict', 'Hlavní produkt mapujte kódem modelu, nebo ID, ne obojím.', 422);
        }
        $code = trim((string) $values['model_code']);
        if ($code === '' || mb_strlen($code) > 100) {
            throw new EshopException('import_model_code_invalid', 'Kód modelu je prázdný nebo delší než 100 znaků.', 422);
        }
        $pdo = $this->db->pdo();
        if (!array_key_exists($code, $this->modelCache[$supplierId] ?? [])) {
            $stmt = $pdo->prepare("SELECT id, internal_id FROM external_entity_map
                WHERE supplier_id = ? AND connection_scope_id = 0 AND source_key = ? AND entity_type = 'product_master' AND external_id = ?");
            $stmt->execute([$supplierId, self::MODEL_SOURCE_KEY, $code]);
            $link = $stmt->fetch(\PDO::FETCH_ASSOC);
            $master = $link === false ? null : $this->masters->find($supplierId, (int) $link['internal_id']);
            if ($link !== false && $master === null) {
                $pdo->prepare('DELETE FROM external_entity_map WHERE supplier_id = ? AND id = ?')->execute([$supplierId, $link['id']]);
            }
            $this->modelCache[$supplierId][$code] = $master === null ? null
                : ['id' => (int) $master['id'], 'status' => (string) $master['status'], 'axes' => $this->masterAxes($supplierId, (int) $master['id'])];
        }
        $master = $this->modelCache[$supplierId][$code];
        if ($master !== null) {
            if ($master['status'] !== 'active') {
                throw new EshopException('import_model_archived', sprintf('Hlavní produkt modelu %s je archivovaný.', $code), 422,
                    ['model_code' => $code, 'master_id' => $master['id']]);
            }
            $refs['masters'][$master['id']] = 'model:' . $code;
            return [$master['id'], $master['axes']];
        }
        $variant = array_values(array_filter($profile['variant_attributes'] ?? [], 'is_int'));
        if ($variant === []) {
            $variant = $this->modelAxes[$supplierId][$code] ?? $this->derivedAxes($supplierId, $profile, $resolved);
        }
        $this->modelAxes[$supplierId][$code] = $variant;
        $name = trim((string) ($values['name'] ?? $current['name'] ?? '')) ?: $code;
        $detail = $this->masterService->create($supplierId, [
            'name' => mb_substr($name, 0, 255),
            'manufacturer_id' => array_key_exists('manufacturer_id', $values) ? $values['manufacturer_id'] : ($current['manufacturer_id'] ?? null),
            'axis_attribute_ids' => $variant,
            'i18n' => [],
        ]);
        $masterId = (int) $detail['id'];
        try {
            $pdo->prepare("INSERT INTO external_entity_map (supplier_id, source_key, entity_type, external_id, internal_id)
                VALUES (?, ?, 'product_master', ?, ?)")->execute([$supplierId, self::MODEL_SOURCE_KEY, $code, $masterId]);
        } catch (\PDOException $e) {
            // Týž model mezitím založil a potvrdil souběžný import. Opakované dohledání by v naší
            // transakci (REPEATABLE READ) jeho hlavní produkt neprošlo dalšími čteními, proto
            // řádek skončí srozumitelnou chybou a volající vrátí i náš založený hlavní produkt.
            if (TransactionFailure::aborted($e) || (int) ($e->errorInfo[1] ?? 0) !== 1062) {
                throw $e;
            }
            throw new EshopException('import_model_conflict', sprintf('Hlavní produkt modelu %s mezitím založil jiný import. Vytvořte nový náhled.', $code),
                409, ['model_code' => $code]);
        }
        $created['masters'][] = $code;
        $refs['masters'][$masterId] = 'model:' . $code;
        return [$masterId, $variant];
    }

    /**
     * Osy bez výslovného `variant_attributes`: jednohodnotové výběrové parametry namapované
     * v profilu, takže všechny řádky modelu dostanou tytéž osy bez ohledu na prázdné buňky.
     * Volající bez mapování sloupců (příjem dodávky) dává parametry přímo; pak rozhodují
     * vyplněné parametry řádku a další řádky modelu je převezmou z {@see self::$modelAxes}.
     *
     * @return list<int>
     */
    private function derivedAxes(int $supplierId, array $profile, array $resolved): array
    {
        $ids = [];
        foreach (array_keys(is_array($profile['mapping'] ?? null) ? $profile['mapping'] : []) as $field) {
            if (($id = CatalogImportProfile::attributeId((string) $field)) !== null) {
                $ids[] = $id;
            }
        }
        if ($ids === []) {
            $ids = array_keys(array_filter($resolved, static fn (?array $entries): bool => $entries !== null));
        }
        sort($ids);
        $definitions = $this->attributeDefinitions($supplierId, $ids);
        return array_values(array_filter($ids, static fn (int $id): bool => isset($definitions[$id])
            && $definitions[$id]['data_type'] === 'enum' && !$definitions[$id]['is_multivalue'] && !$definitions[$id]['archived']));
    }

    /**
     * Položky zápisu `attributes` pro jednu hodnotu parametru podle jeho typu. Výběrová hodnota
     * se páruje na volbu podle popisku nebo kódu bez ohledu na velikost písmen; u vícenásobného
     * parametru odděluje hodnoty středník.
     *
     * @return list<array{attribute_id:int, option_id:?int, value_text:?string, value_num:?string, value_bool:?bool}>
     */
    private function attributeEntries(int $supplierId, array $profile, array $definition, string $raw, array &$refs, array &$created): array
    {
        $attributeId = (int) $definition['id'];
        $entry = ['attribute_id' => $attributeId, 'option_id' => null, 'value_text' => null, 'value_num' => null, 'value_bool' => null];
        $invalid = static fn (string $message): EshopException => new EshopException('import_attribute_value_invalid', $message, 422,
            ['attribute_id' => $attributeId, 'attribute_name' => $definition['name'], 'value' => $raw]);
        switch ($definition['data_type']) {
            case 'number':
                $number = LocaleNumber::parse($raw);
                if ($number === null || !is_numeric($number)) {
                    throw $invalid(sprintf('Hodnota parametru „%s" musí být číslo.', $definition['name']));
                }
                return [['value_num' => $number] + $entry];
            case 'bool':
                $bool = match (mb_strtolower($raw)) {
                    '1', 'true', 'ano', 'yes' => true,
                    '0', 'false', 'ne', 'no' => false,
                    default => throw $invalid(sprintf('Hodnota parametru „%s" musí být ano, nebo ne.', $definition['name'])),
                };
                return [['value_bool' => $bool] + $entry];
            case 'enum':
                $labels = $definition['is_multivalue'] ? array_values(array_filter(array_map('trim', explode(';', $raw)), 'strlen')) : [$raw];
                $entries = [];
                foreach ($labels as $label) {
                    if (mb_strlen($label) > 120) {
                        throw $invalid(sprintf('Hodnota parametru „%s" je delší než 120 znaků.', $definition['name']));
                    }
                    $key = ManufacturerResolver::key($label);
                    $optionId = $definition['options'][$key] ?? $definition['loose_options'][self::looseKey($label)] ?? null;
                    if ($optionId === null) {
                        if (($profile['create_missing_attribute_options'] ?? false) !== true) {
                            throw new EshopException('import_attribute_option_missing', sprintf('Parametr „%s" nemá volbu „%s".', $definition['name'], $label),
                                422, ['attribute_id' => $attributeId, 'attribute_name' => $definition['name'], 'value' => $label]);
                        }
                        $optionId = $this->createOption($supplierId, $attributeId, $label);
                        $created['attribute_options'][] = ['attribute_id' => $attributeId, 'attribute_name' => $definition['name'], 'label' => $label];
                    }
                    $refs['options'][$optionId] = 'option:' . $attributeId . ':' . $key;
                    $entries[] = ['option_id' => $optionId] + $entry;
                }
                return $entries;
            default:
                return [['value_text' => mb_substr($raw, 0, 500)] + $entry];
        }
    }

    /**
     * Definice parametrů firmy včetně voleb výběrových parametrů; v dávce se každý parametr
     * načte jednou (dva dotazy pro všechny dosud nenačtené).
     *
     * @param list<int> $ids
     * @return array<int,array{id:int, name:string, data_type:string, is_multivalue:bool, archived:bool,
     *     options:array<string,int>, loose_options:array<string,int>, labels:array<int,string>}>
     */
    private function attributeDefinitions(int $supplierId, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        $missing = array_values(array_filter($ids, fn (int $id): bool => !array_key_exists($id, $this->definitionCache[$supplierId] ?? [])));
        if ($missing !== []) {
            foreach ($missing as $id) {
                $this->definitionCache[$supplierId][$id] = false;
            }
            foreach ($this->loadDefinitions($supplierId, $missing) as $id => $definition) {
                $this->definitionCache[$supplierId][$id] = $definition;
            }
        }
        $definitions = [];
        foreach ($ids as $id) {
            if (($this->definitionCache[$supplierId][$id] ?? false) !== false) {
                $definitions[$id] = $this->definitionCache[$supplierId][$id];
            }
        }
        return $definitions;
    }

    /** @param list<int> $ids */
    private function loadDefinitions(int $supplierId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $pdo = $this->db->pdo();
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare('SELECT id, name, data_type, is_multivalue, archived FROM stock_attributes WHERE supplier_id = ? AND id IN (' . $placeholders . ')');
        $stmt->execute([$supplierId, ...$ids]);
        $definitions = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $definitions[(int) $row['id']] = ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'data_type' => (string) $row['data_type'],
                'is_multivalue' => (bool) $row['is_multivalue'], 'archived' => (bool) $row['archived'], 'options' => [], 'loose_options' => [], 'labels' => []];
        }
        $enum = array_keys(array_filter($definitions, static fn (array $row): bool => $row['data_type'] === 'enum'));
        if ($enum !== []) {
            $stmt = $pdo->prepare('SELECT id, attribute_id, code, label FROM stock_attribute_options WHERE supplier_id = ? AND attribute_id IN ('
                . implode(',', array_fill(0, count($enum), '?')) . ') ORDER BY display_order, id');
            $stmt->execute([$supplierId, ...$enum]);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            // Popisek má přednost před kódem: volba „M" se najde podle popisku, i když jiná volba má kód „M".
            foreach (['code', 'label'] as $column) {
                foreach ($rows as $row) {
                    $definitions[(int) $row['attribute_id']]['options'][ManufacturerResolver::key((string) $row[$column])] = (int) $row['id'];
                }
            }
            // Náhradně bez diakritiky („cerna" najde „černá"), aby import nezaložil druhou volbu téže hodnoty.
            foreach ($rows as $row) {
                $definitions[(int) $row['attribute_id']]['loose_options'][self::looseKey((string) $row['label'])] ??= (int) $row['id'];
                $definitions[(int) $row['attribute_id']]['labels'][(int) $row['id']] = (string) $row['label'];
            }
        }
        return $definitions;
    }

    private static function looseKey(string $value): string
    {
        return mb_strtolower(Slugifier::transliterate(ManufacturerResolver::key($value)), 'UTF-8');
    }

    private function createOption(int $supplierId, int $attributeId, string $label): int
    {
        $pdo = $this->db->pdo();
        $base = Slugifier::slug($label, '-', 'upper', 50, 'VOLBA');
        $stmt = $pdo->prepare('SELECT code FROM stock_attribute_options WHERE supplier_id = ? AND attribute_id = ? AND code LIKE ?');
        $stmt->execute([$supplierId, $attributeId, mb_substr($base, 0, 46) . '%']);
        $taken = array_flip(array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN)));
        $code = $base;
        for ($i = 2; isset($taken[$code]); $i++) {
            $code = mb_substr($base, 0, 50 - strlen('-' . $i)) . '-' . $i;
        }
        $stmt = $pdo->prepare('SELECT COALESCE(MAX(display_order), -1) + 1 FROM stock_attribute_options WHERE supplier_id = ? AND attribute_id = ?');
        $stmt->execute([$supplierId, $attributeId]);
        $pdo->prepare('INSERT INTO stock_attribute_options (supplier_id, attribute_id, code, label, display_order) VALUES (?, ?, ?, ?, ?)')
            ->execute([$supplierId, $attributeId, $code, $label, (int) $stmt->fetchColumn()]);
        unset($this->definitionCache[$supplierId][$attributeId]);
        return (int) $pdo->lastInsertId();
    }

    /** @return list<int> */
    private function masterAxes(int $supplierId, int $masterId): array
    {
        if (isset($this->axesCache[$supplierId][$masterId])) {
            return $this->axesCache[$supplierId][$masterId];
        }
        $stmt = $this->db->pdo()->prepare('SELECT attribute_id FROM product_master_axes WHERE supplier_id = ? AND master_id = ? ORDER BY display_order, attribute_id');
        $stmt->execute([$supplierId, $masterId]);
        return $this->axesCache[$supplierId][$masterId] = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** @return list<array{attribute_id:int, option_id:?int, value_text:?string, value_num:?string, value_bool:?bool, display_order:int}> */
    private function attributeRows(int $supplierId, int $itemId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT attribute_id, option_id, value_text, value_num, value_bool, display_order
            FROM stock_item_attribute_values WHERE supplier_id = ? AND stock_item_id = ? ORDER BY attribute_id, display_order, id');
        $stmt->execute([$supplierId, $itemId]);
        return array_map(static fn (array $row): array => [
            'attribute_id' => (int) $row['attribute_id'],
            'option_id' => $row['option_id'] === null ? null : (int) $row['option_id'],
            'value_text' => $row['value_text'],
            'value_num' => $row['value_num'],
            'value_bool' => $row['value_bool'] === null ? null : (bool) $row['value_bool'],
            'display_order' => (int) $row['display_order'],
        ], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Názvy výrobce, hlavního produktu, sazby a parametrů jen pro čitelný náhled; zápis ani porovnání
     * je nečte. Číselníky jdou přes paměť dávky, takže další řádky už dotazy nepřidávají.
     */
    private function withDisplayNames(int $supplierId, array $state, ?string $masterName): array
    {
        $pdo = $this->db->pdo();
        $state['manufacturer_name'] = null;
        if (isset($state['manufacturer_id'])) {
            $id = (int) $state['manufacturer_id'];
            if (!array_key_exists($id, $this->manufacturerNames[$supplierId] ?? [])) {
                $stmt = $pdo->prepare('SELECT name FROM manufacturers WHERE supplier_id = ? AND id = ?');
                $stmt->execute([$supplierId, $id]);
                $this->manufacturerNames[$supplierId][$id] = ($name = $stmt->fetchColumn()) === false ? null : (string) $name;
            }
            $state['manufacturer_name'] = $this->manufacturerNames[$supplierId][$id];
        }
        $state['vat_rate'] = null;
        if (isset($state['vat_rate_id'])) {
            $id = (int) $state['vat_rate_id'];
            if (!array_key_exists($id, $this->vatPercents)) {
                $stmt = $pdo->prepare('SELECT rate_percent FROM vat_rates WHERE id = ?');
                $stmt->execute([$id]);
                $this->vatPercents[$id] = ($rate = $stmt->fetchColumn()) === false ? null : (string) $rate;
            }
            $state['vat_rate'] = $this->vatPercents[$id];
        }
        $state['master_name'] = $masterName;
        $attributeIds = array_map('intval', array_merge(array_column($state['attributes'] ?? [], 'attribute_id'),
            array_column($state['variant_options'] ?? [], 'attribute_id')));
        $definitions = $this->attributeDefinitions($supplierId, $attributeIds);
        foreach (['attributes', 'variant_options'] as $section) {
            foreach ($state[$section] ?? [] as $index => $row) {
                $definition = $definitions[(int) $row['attribute_id']] ?? null;
                $state[$section][$index]['attribute_name'] = $definition['name'] ?? null;
                $state[$section][$index]['option_label'] = isset($row['option_id']) ? ($definition['labels'][(int) $row['option_id']] ?? null) : null;
            }
        }
        return $state;
    }

    public function comparable(array $state, array $refs = []): array
    {
        $own = is_array($state['import_refs'] ?? null) ? $state['import_refs'] : [];
        $map = static fn (string $kind): array => ($own[$kind] ?? []) + ($refs[$kind] ?? []);
        [$manufacturers, $masters, $options] = [$map('manufacturers'), $map('masters'), $map('options')];
        unset($state['id'], $state['row_version'], $state['import_refs'], $state['import_created'],
            $state['manufacturer_name'], $state['master_name'], $state['vat_rate']);
        if (isset($state['manufacturer_id'], $manufacturers[$state['manufacturer_id']])) {
            $state['manufacturer_id'] = $manufacturers[$state['manufacturer_id']];
        }
        if (isset($state['master_id'], $masters[$state['master_id']])) {
            $state['master_id'] = $masters[$state['master_id']];
        }
        foreach (['i18n', 'categories', 'attributes', 'fees', 'prices', 'variant_options', 'relations'] as $section) {
            foreach ($state[$section] ?? [] as $index => $row) {
                if (!is_array($row)) {
                    continue;
                }
                foreach (['id', 'stock_item_id', 'supplier_id', 'created_at', 'updated_at', 'computed_at'] as $key) {
                    unset($row[$key]);
                }
                if ($section === 'prices') {
                    unset($row['computed_context']['output']['calculation_date']);
                }
                if ($section === 'categories') {
                    unset($row['name']);
                }
                if ($section === 'attributes' || $section === 'variant_options') {
                    unset($row['attribute_name'], $row['option_label']);
                    if (isset($row['option_id'], $options[$row['option_id']])) {
                        $row['option_id'] = $options[$row['option_id']];
                    }
                }
                ksort($row);
                $state[$section][$index] = $row;
            }
        }
        ksort($state);
        return $state;
    }

    private function writeVariant(int $supplierId, int $itemId, array $values): void
    {
        $context = $this->masters->variantContext($supplierId, $itemId);
        $targetMasterId = array_key_exists('master_id', $values) ? $values['master_id'] : ($context['master_id'] ?? null);
        if ($targetMasterId === null) {
            if ($context !== null) {
                $preview = $this->masterService->detachPreview($supplierId, $context['master_id'], $itemId);
                $this->masterService->detach($supplierId, $context['master_id'], $itemId, [
                    'row_version' => $preview['row_version'], 'link_row_version' => $preview['link_row_version'],
                ]);
            } elseif (array_intersect(['variant_options', 'inheritance'], array_keys($values)) !== []) {
                throw new EshopException('master_required', 'Volby a dědění vyžadují master produktu.', 422);
            }
            return;
        }
        if (!is_int($targetMasterId) || $targetMasterId < 1) {
            throw new EshopException('master_invalid', 'Neplatný master produktu.', 422);
        }
        if ($context !== null && $context['master_id'] !== $targetMasterId) {
            throw new EshopException('master_change_requires_detach', 'Změna masteru vyžaduje nejprve odpojení varianty.', 409);
        }
        $card = $this->cards->get($supplierId, $itemId)
            ?? throw new EshopException('unavailable', 'Karta není dostupná.', 422);
        $options = $values['variant_options'] ?? ($card['variant']['options'] ?? []);
        $inheritance = $values['inheritance'] ?? ($card['variant']['inheritance'] ?? []);
        if ($context === null) {
            $master = $this->masters->find($supplierId, $targetMasterId)
                ?? throw new EshopException('master_invalid', 'Master produktu není dostupný.', 422);
            $this->masterService->attach($supplierId, $targetMasterId, [
                'master_row_version' => $master['row_version'],
                'variants' => [['stock_item_id' => $itemId, 'row_version' => $card['row_version'],
                    'options' => $options, 'inheritance' => $inheritance]],
            ]);
            return;
        }
        $this->masterService->updateVariant($supplierId, $targetMasterId, $itemId, [
            'row_version' => $card['row_version'], 'link_row_version' => $context['link_row_version'],
            'options' => $options, 'inheritance' => $inheritance,
        ]);
    }
}
