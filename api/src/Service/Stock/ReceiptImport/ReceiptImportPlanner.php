<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock\ReceiptImport;

use MyInvoice\Http\IsoDate;
use MyInvoice\Service\Codebook\UnitPrecision;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\StockAttributeRepository;
use MyInvoice\Repository\WarehouseRepository;
use MyInvoice\Service\Eshop\EshopException;
use MyInvoice\Service\Eshop\Import\CatalogImportWriter;
use MyInvoice\Service\Eshop\ManufacturerResolver;
use MyInvoice\Service\Eshop\Pricing\PricingInputException;
use MyInvoice\Service\Migration\Pohoda\PohodaStock;
use MyInvoice\Service\Oss\OssItemPlanner;
use MyInvoice\Service\Stock\PurchaseLineStockMatcher;
use MyInvoice\Service\Stock\StockUnitConverter;
use MyInvoice\Service\Stock\StockValuation;
use MyInvoice\Support\LocaleNumber;
use PDO;

/**
 * Plán příjmu dodávky: z řádků souboru (nebo JSON) a hlavičky spočítá, které řádky se spárují
 * na existující karty, které karty se založí a co je potřeba opravit. Nic nezapisuje; stejný
 * plán počítá náhled i potvrzení (to ho přepočítá v transakci a porovná otisk s náhledem).
 *
 * Párování dělá {@see PurchaseLineStockMatcher} (kód dodavatele, EAN). Karty, výrobci, sazby
 * a parametry se dohledávají dávkově, ne po řádcích. Nové karty a doplnění karet se nakonec
 * zkušebně zapíšou writerem Importu zboží v savepointu (stejné hodnoty a profil jako potvrzení),
 * takže náhled odhalí vše, co by zápis odmítl, a ukáže, co se založí (výrobci, hodnoty
 * parametrů, hlavní produkty podle kódu modelu).
 *
 * Stejný EAN vícekrát v souboru se sečte do jednoho řádku příjemky a cena se zprůměruje váženě
 * množstvím. Dodavatel tak typicky rozepisuje jednu variantu do více kartonů nebo dodacích
 * listů; vážený průměr drží pořizovací hodnotu dodávky (až na zaokrouhlení ceny na 6 desetinných
 * míst a hodnoty řádku na haléře), a když se ceny liší, náhled to ukáže jako upozornění. Stejný
 * EAN s různou jednotkou se nesčítá, je to chyba `unit_conflict`.
 *
 * Hodnota řádku se počítá stejně jako hodnota řádku konceptu ve {@see \MyInvoice\Service\Stock\StockDocumentService},
 * aby náhled ukázal přesně to, co bude na dokladu.
 */
final class ReceiptImportPlanner
{
    private const TEXT_LIMITS = [
        'name' => 255, 'unit' => 20, 'sku' => 50, 'vendor_sku' => 80, 'model_code' => 50,
        'manufacturer_name' => 150, 'note' => 10000,
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly PurchaseLineStockMatcher $matcher,
        private readonly StockUnitConverter $units,
        private readonly WarehouseRepository $warehouses,
        private readonly ManufacturerResolver $manufacturers,
        private readonly StockAttributeRepository $attributes,
        private readonly OssItemPlanner $vatRates,
        private readonly UnitPrecision $unitPrecision,
        private readonly CatalogImportWriter $writer,
    ) {}

    /**
     * @param array{rows:list<array<string,mixed>>,header:array<string,mixed>,options:array<string,bool>,attribute_ids:list<int>} $input
     * @return array<string,mixed>
     */
    public function plan(int $supplierId, array $input, ReceiptImportRights $rights): array
    {
        $options = $input['options'];
        $header = $this->header($supplierId, $input['header']);
        if (!$rights->canWriteCards) {
            foreach (['fill_empty_card_fields', 'remember_vendor_sku', 'update_vendor_offers'] as $option) {
                if ($options[$option] ?? false) {
                    throw new ReceiptImportException('card_write_forbidden', 'Doplnění karet a nabídek dodavatele vyžaduje právo upravovat skladové karty.', 403, ['option' => $option]);
                }
            }
        }
        if (($options['remember_vendor_sku'] ?? false) || ($options['update_vendor_offers'] ?? false)) {
            if ($header['vendor_id'] === null) {
                throw new ReceiptImportException('vendor_required', 'Kód dodavatele a nákupní cenu lze uložit jen s vybraným dodavatelem.');
            }
        }
        $attributeDefs = $this->attributeDefinitions($supplierId, $input['attribute_ids']);

        $lines = $this->group(array_map(fn (array $row): array => $this->parse($row), $input['rows']));
        if ($lines === []) {
            throw new ReceiptImportException('file_empty', 'Soubor neobsahuje žádný řádek dodávky.');
        }
        $this->match($supplierId, $header['vendor_id'], $lines);
        $this->resolveCards($supplierId, $lines, $options, $rights);
        $this->resolveVatRates($supplierId, $header['doc_date'], $lines);
        $this->resolveManufacturers($supplierId, $lines, $options, $rights);
        $this->resolveAttributes($supplierId, $lines, $attributeDefs, $options, $rights);
        $writerOptions = [
            'create_missing_manufacturers' => ($options['create_missing_manufacturers'] ?? false) && $rights->canWriteCodebooks,
            'create_missing_attribute_options' => ($options['create_missing_attribute_options'] ?? false) && $rights->canWriteCodebooks,
            // Osy hlavního produktu: jednohodnotové výběrové parametry z mapování, pro všechny modely stejné.
            'variant_attributes' => array_values(array_map('intval', array_keys(array_filter($attributeDefs, static fn (array $d): bool
                => $d['data_type'] === 'enum' && !(bool) ($d['is_multivalue'] ?? false) && !(bool) ($d['archived'] ?? false))))),
        ];
        sort($writerOptions['variant_attributes']);
        $toCreate = $this->trialWrite($supplierId, $lines, $header, $writerOptions, $options);

        $counts = ['all' => count($lines), 'matched' => 0, 'new' => 0, 'error' => 0, 'warning' => 0];
        $total = '0';
        foreach ($lines as &$line) {
            if ($line['unit_cost'] !== null && bccomp($line['unit_cost'], '0', 6) === 0) {
                self::warning($line, 'zero_cost', 'Nákupní cena je nulová, zboží se naskladní v nulové hodnotě. Zkontrolujte cenu v souboru.');
            }
            $line['status'] = $line['errors'] !== [] ? 'error' : ($line['stock_item'] !== null ? 'matched' : 'new');
            $counts[$line['status']]++;
            if ($line['warnings'] !== []) {
                $counts['warning']++;
            }
            if ($line['quantity'] !== null && $line['unit_cost'] !== null) {
                $line['value'] = self::lineValue($line['quantity'], $line['unit_cost']);
                $total = bcadd($total, $line['value'], 2);
            }
        }
        unset($line);

        $plan = [
            'header' => $header,
            'lines' => $lines,
            'counts' => $counts,
            'total_value' => $total,
            'manufacturers_to_create' => $toCreate['manufacturers'],
            'attribute_options_to_create' => $toCreate['attribute_options'],
            'masters_to_create' => $toCreate['masters'],
            'options' => $options,
            'writer_options' => $writerOptions,
            'can_confirm' => $counts['error'] === 0,
        ];
        $plan['hash'] = self::fingerprint($plan);
        return $plan;
    }

    /**
     * Otisk toho, co potvrzení zapíše. Změní-li se mezi náhledem a potvrzením (karta mezitím
     * vznikla, EAN se přesunul), potvrzení se odmítne a uživatel musí vidět nový náhled.
     *
     * @param array<string,mixed> $plan
     */
    public static function fingerprint(array $plan): string
    {
        $lines = array_map(static fn (array $line): array => [
            $line['status'], $line['ean'], $line['stock_item']['id'] ?? null, $line['sku'], $line['quantity'],
            $line['unit_cost'], $line['card_fill'], $line['manufacturer_id'], $line['manufacturer_create'],
            $line['vat_rate_id'], array_map(static fn (array $a): array => [$a['attribute_id'], $a['option_id'], $a['create_option']], $line['attribute_values']),
            $line['model_code'], $line['model_create'],
        ], $plan['lines']);
        return hash('sha256', json_encode([
            $plan['header']['warehouse_id'], $plan['header']['document_id'], $plan['header']['vendor_id'], $plan['header']['doc_date'],
            $lines, $plan['manufacturers_to_create'], $plan['attribute_options_to_create'], $plan['masters_to_create'],
            $plan['options'], $plan['writer_options'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param array<string,mixed> $raw
     * @return array<string,mixed>
     */
    private function header(int $supplierId, array $raw): array
    {
        $docDate = $raw['doc_date'] ?? null;
        if (!is_string($docDate) || !IsoDate::isValid($docDate)) {
            throw new ReceiptImportException('doc_date_invalid', 'Datum příjemky je povinné (RRRR-MM-DD).');
        }
        $description = $raw['description'] ?? null;
        if ($description !== null && (!is_string($description) || mb_strlen($description) > 255)) {
            throw new ReceiptImportException('description_invalid', 'Popis příjemky může mít nejvýše 255 znaků.');
        }
        $pdo = $this->db->pdo();
        $documentId = $raw['document_id'] ?? null;
        $documentNumber = null;
        $warehouseId = $raw['warehouse_id'] ?? null;
        if ($documentId !== null) {
            if (!is_int($documentId) || $documentId < 1) {
                throw new ReceiptImportException('document_not_found', 'Koncept příjemky nenalezen.', 404);
            }
            $stmt = $pdo->prepare('SELECT id, doc_type, status, origin, warehouse_id, doc_number, purchase_invoice_id, purchase_order_id
                FROM stock_documents WHERE supplier_id = ? AND id = ?');
            $stmt->execute([$supplierId, $documentId]);
            $doc = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($doc === false) {
                throw new ReceiptImportException('document_not_found', 'Koncept příjemky nenalezen.', 404);
            }
            if ($doc['doc_type'] !== 'receipt' || $doc['status'] !== 'draft') {
                throw new ReceiptImportException('document_not_draft_receipt', 'Řádky lze připojit jen do konceptu příjemky.', 409);
            }
            // Příjemka z přijaté faktury nebo objednávky drží vazby řádků na zdroj; řádky ze souboru
            // by se k nim přimíchaly bez vazby a rozbily kontrolu přijatého množství.
            if ($doc['origin'] !== 'manual' || $doc['purchase_invoice_id'] !== null || $doc['purchase_order_id'] !== null) {
                throw new ReceiptImportException('document_not_manual', 'Řádky ze souboru lze připojit jen do ručně založeného konceptu příjemky, ne do příjemky z přijaté faktury nebo objednávky.', 409);
            }
            $warehouseId = (int) $doc['warehouse_id'];
            $documentNumber = $doc['doc_number'];
        }
        if (!is_int($warehouseId) || $warehouseId < 1) {
            throw new ReceiptImportException('warehouse_required', 'Vyberte sklad.');
        }
        $warehouse = $this->warehouses->find($supplierId, $warehouseId);
        if ($warehouse === null || !$warehouse['is_active']) {
            throw new ReceiptImportException('warehouse_not_found', 'Sklad nenalezen nebo není aktivní.', 422);
        }
        $vendorId = $raw['vendor_id'] ?? null;
        $vendorName = null;
        if ($vendorId !== null) {
            if (!is_int($vendorId) || $vendorId < 1) {
                throw new ReceiptImportException('vendor_not_found', 'Dodavatel nenalezen.', 422);
            }
            $stmt = $pdo->prepare('SELECT company_name FROM clients WHERE supplier_id = ? AND id = ?');
            $stmt->execute([$supplierId, $vendorId]);
            $vendorName = $stmt->fetchColumn();
            if ($vendorName === false) {
                throw new ReceiptImportException('vendor_not_found', 'Dodavatel nenalezen.', 422);
            }
        }
        return [
            'warehouse_id' => $warehouseId,
            'warehouse_name' => (string) $warehouse['name'],
            'doc_date' => $docDate,
            'vendor_id' => $vendorId,
            'vendor_name' => $vendorName === null ? null : (string) $vendorName,
            'document_id' => $documentId,
            'document_number' => $documentNumber,
            'description' => $description !== null && trim($description) !== '' ? trim($description) : null,
        ];
    }

    /**
     * Surový řádek → hodnoty řádku příjemky s chybami jednotlivých polí.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function parse(array $row): array
    {
        $line = [
            'line_no' => 0, 'source_rows' => [(int) ($row['_source_row'] ?? 0)], 'status' => 'error',
            'ean' => null, 'name' => null, 'quantity' => null, 'unit' => null, 'unit_cost' => null, 'value' => null,
            'sale_price' => null, 'vat_rate' => null, 'vat_rate_id' => null, 'model_code' => null,
            'manufacturer_name' => null, 'manufacturer_id' => null, 'manufacturer_create' => false, 'model_create' => false,
            'sku' => null, 'vendor_sku' => null, 'note' => null, 'attribute_values' => [], 'raw_attributes' => [],
            'stock_item' => null, 'match_source' => null, 'card_fill' => [], 'errors' => [], 'warnings' => [],
        ];
        foreach (self::TEXT_LIMITS as $field => $limit) {
            $value = $row[$field] ?? null;
            if ($value === null) {
                continue;
            }
            $value = (string) $value;
            if (mb_strlen($value) > $limit || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
                self::error($line, 'text_invalid', sprintf('Hodnota pole %s je delší než %d znaků nebo obsahuje řídicí znaky.', $field, $limit), ['field' => $field, 'limit' => $limit]);
                continue;
            }
            $line[$field] = $value;
        }

        $ean = isset($row['ean']) ? (string) $row['ean'] : '';
        if ($ean === '') {
            self::error($line, 'ean_missing', 'Řádek nemá EAN.');
        } else {
            $normalized = self::eanFromCell($ean);
            if ($normalized === null) {
                $scientific = preg_match('/^\d+(?:[.,]\d+)?e\+?\d+$/i', str_replace(' ', '', $ean)) === 1;
                self::error($line, $scientific ? 'ean_scientific' : 'ean_invalid', $scientific
                    ? sprintf('EAN „%s" je zkrácený na vědecký zápis. V tabulce nastavte sloupec EAN jako text a soubor uložte znovu.', $ean)
                    : sprintf('EAN „%s" není platný (8, 12, 13 nebo 14 číslic s kontrolní číslicí).', $ean), ['value' => $ean]);
                $line['ean'] = $ean;
            } else {
                $line['ean'] = $normalized;
            }
        }

        $quantity = self::decimal($row['quantity'] ?? null, 11, 3);
        if ($quantity === null || bccomp($quantity, '0', 3) <= 0) {
            self::error($line, 'quantity_invalid', 'Množství musí být kladné číslo s nejvýše 3 desetinnými místy.', ['value' => $row['quantity'] ?? null]);
        } else {
            $line['quantity'] = $quantity;
        }
        $cost = self::decimal($row['purchase_price'] ?? null, 10, 6);
        if ($cost === null) {
            self::error($line, 'purchase_price_invalid', 'Nákupní cena musí být nezáporné číslo s nejvýše 6 desetinnými místy.', ['value' => $row['purchase_price'] ?? null]);
        } else {
            $line['unit_cost'] = $cost;
        }
        if (isset($row['sale_price'])) {
            $sale = self::decimal($row['sale_price'], 10, 6);
            if ($sale === null) {
                self::error($line, 'sale_price_invalid', 'Prodejní cena musí být nezáporné číslo.', ['value' => $row['sale_price']]);
            } else {
                $line['sale_price'] = $sale;
            }
        }
        if (isset($row['vat_rate'])) {
            $rate = self::decimal(rtrim(trim((string) $row['vat_rate']), '% '), 3, 2);
            if ($rate === null || bccomp($rate, '100', 2) > 0) {
                self::error($line, 'vat_rate_invalid', 'Sazba DPH musí být procento, např. 21.', ['value' => $row['vat_rate']]);
            } else {
                $line['vat_rate'] = $rate;
            }
        }
        $line['raw_attributes'] = is_array($row['attribute_values'] ?? null) ? $row['attribute_values'] : [];
        return $line;
    }

    /**
     * Sloučí řádky se stejným platným EAN (součet množství, vážený průměr ceny).
     *
     * @param list<array<string,mixed>> $parsed
     * @return list<array<string,mixed>>
     */
    private function group(array $parsed): array
    {
        $lines = [];
        $byEan = [];
        foreach ($parsed as $line) {
            $key = $line['ean'] !== null && PohodaStock::ean($line['ean']) !== null ? $line['ean'] : null;
            if ($key !== null && isset($byEan[$key]) && self::unitsConflict($lines[$byEan[$key]]['unit'], $line['unit'])) {
                // Stejný EAN v různých jednotkách nejde sečíst; dodavatel musí řádky sjednotit.
                $first = &$lines[$byEan[$key]];
                $params = ['units' => [$first['unit'], $line['unit']]];
                if (!self::hasError($first, ['unit_conflict'])) {
                    self::error($first, 'unit_conflict', sprintf('EAN je v souboru vícekrát v různých jednotkách (%s, %s). Sjednoťte jednotku na všech řádcích s tímto EAN.', $first['unit'], $line['unit']), $params);
                }
                unset($first);
                self::error($line, 'unit_conflict', sprintf('EAN je v souboru vícekrát v různých jednotkách (%s, %s). Sjednoťte jednotku na všech řádcích s tímto EAN.', $lines[$byEan[$key]]['unit'], $line['unit']), $params);
                $lines[] = $line + ['_parts' => [[$line['quantity'], $line['unit_cost']]]];
                continue;
            }
            if ($key === null || !isset($byEan[$key])) {
                $lines[] = $line + ['_parts' => [[$line['quantity'], $line['unit_cost']]]];
                if ($key !== null) {
                    $byEan[$key] = array_key_last($lines);
                }
                continue;
            }
            $target = &$lines[$byEan[$key]];
            $target['source_rows'] = [...$target['source_rows'], ...$line['source_rows']];
            $target['errors'] = [...$target['errors'], ...$line['errors']];
            $target['_parts'][] = [$line['quantity'], $line['unit_cost']];
            foreach (['name', 'unit', 'sale_price', 'vat_rate', 'model_code', 'manufacturer_name', 'sku', 'vendor_sku', 'note'] as $field) {
                $target[$field] ??= $line[$field];
            }
            $target['raw_attributes'] += $line['raw_attributes'];
            unset($target);
        }
        foreach ($lines as $index => &$line) {
            $line['line_no'] = $index + 1;
            $parts = $line['_parts'];
            unset($line['_parts']);
            if (count($parts) < 2) {
                continue;
            }
            $complete = array_filter($parts, static fn (array $p): bool => $p[0] !== null && $p[1] !== null);
            if (count($complete) === count($parts)) {
                $quantity = '0';
                $value = '0';
                foreach ($parts as [$qty, $cost]) {
                    $quantity = bcadd($quantity, $qty, 3);
                    $value = bcadd($value, bcmul($qty, $cost, 9), 9);
                }
                $line['quantity'] = $quantity;
                $line['unit_cost'] = self::roundHalfUp(bcdiv($value, $quantity, 9), 6);
            }
            $costs = array_unique(array_filter(array_column($parts, 1), static fn (?string $c): bool => $c !== null));
            self::warning($line, 'duplicate_ean_merged', sprintf(
                'EAN je v souboru na řádcích %s; množství se sečetlo%s.',
                implode(', ', $line['source_rows']),
                count($costs) > 1 ? ' a nákupní cena je vážený průměr zaokrouhlený na 6 desetinných míst, hodnota řádku se proto může od součtu řádků souboru lišit o haléře' : '',
            ), ['rows' => $line['source_rows'], 'prices_differ' => count($costs) > 1]);
        }
        unset($line);
        return $lines;
    }

    /** @param list<array<string,mixed>> $lines */
    private function match(int $supplierId, ?int $vendorId, array &$lines): void
    {
        $candidates = [];
        foreach ($lines as $index => $line) {
            if ($line['ean'] !== null && PohodaStock::ean($line['ean']) !== null) {
                $candidates[$index] = ['seller_item_code' => $line['vendor_sku'], 'item_ean' => $line['ean']];
            }
        }
        if ($candidates === []) {
            return;
        }
        $matches = $this->matcher->match($supplierId, $vendorId ?? 0, $candidates);
        $unmatched = [];
        foreach ($candidates as $index => $candidate) {
            $match = $matches[$index] ?? null;
            if ($match !== null && $match['auto']) {
                $lines[$index]['stock_item'] = ['id' => $match['stock_item_id']];
                $lines[$index]['match_source'] = $match['source'];
            } elseif ($match !== null) {
                $lines[$index]['_suggested'] = $match['stock_item_id'];
                $unmatched[$index] = $candidate['item_ean'];
            } else {
                $unmatched[$index] = $candidate['item_ean'];
            }
        }
        if ($unmatched === []) {
            return;
        }
        // Karty se stejným EAN, které párování nepoužilo: více karet, neaktivní karta, služba,
        // nebo kód dodavatele uložený u více karet. Novou kartu se stejným EAN zakládat nelze.
        $values = array_values(array_unique($unmatched));
        $stmt = $this->db->pdo()->prepare('SELECT id, sku, name, ean, is_active, item_type FROM stock_items
            WHERE supplier_id = ? AND ean IN (' . implode(',', array_fill(0, count($values), '?')) . ') ORDER BY id');
        $stmt->execute([$supplierId, ...$values]);
        $byEan = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $card) {
            $byEan[(string) $card['ean']][] = $card;
        }
        $suggested = array_filter(array_map(static fn (array $l): ?int => $l['_suggested'] ?? null, $lines));
        $suggestedCards = $this->cardsById($supplierId, array_values($suggested));
        foreach ($unmatched as $index => $ean) {
            $cards = $byEan[$ean] ?? [];
            $brief = array_map(static fn (array $c): array => ['id' => (int) $c['id'], 'sku' => (string) $c['sku'], 'name' => (string) $c['name']], $cards);
            if (count($cards) > 1) {
                self::error($lines[$index], 'ean_ambiguous', 'EAN má více skladových karet. Ponechte EAN jen na jedné kartě.', ['cards' => $brief]);
            } elseif (count($cards) === 1 && !(bool) $cards[0]['is_active']) {
                self::error($lines[$index], 'ean_inactive_card', 'EAN patří neaktivní kartě. Kartu znovu aktivujte, nebo jí EAN odeberte.', ['cards' => $brief]);
            } elseif (count($cards) === 1 && $cards[0]['item_type'] === 'service') {
                self::error($lines[$index], 'ean_service_card', 'EAN patří kartě služby, která nevede zásobu.', ['cards' => $brief]);
            } elseif (count($cards) === 1) {
                self::error($lines[$index], 'vendor_sku_ambiguous', 'Kód dodavatele z řádku je uložený u více karet, řádek nejde spárovat. Opravte kód dodavatele na kartách.', ['cards' => $brief, 'vendor_sku' => $lines[$index]['vendor_sku']]);
            } elseif (isset($lines[$index]['_suggested'])) {
                $card = $suggestedCards[$lines[$index]['_suggested']] ?? null;
                self::error($lines[$index], 'code_suggestion_only', 'Kód dodavatele odpovídá kódu karty, ale EAN ne. Doplňte EAN na kartu, nebo kód v souboru opravte.', [
                    'cards' => $card === null ? [] : [['id' => (int) $card['id'], 'sku' => (string) $card['sku'], 'name' => (string) $card['name']]],
                ]);
            }
            unset($lines[$index]['_suggested']);
        }
    }

    /**
     * Doplní spárované karty, přepočet jednotky, údaje k doplnění a kontroly nových karet.
     *
     * @param list<array<string,mixed>> $lines
     * @param array<string,bool> $options
     */
    private function resolveCards(int $supplierId, array &$lines, array $options, ReceiptImportRights $rights): void
    {
        $matchedIds = [];
        foreach ($lines as $line) {
            if ($line['stock_item'] !== null) {
                $matchedIds[] = (int) $line['stock_item']['id'];
            }
        }
        $cards = $this->cardsById($supplierId, $matchedIds);
        $ratioInput = [];
        foreach ($lines as $index => $line) {
            if ($line['stock_item'] !== null && $line['unit'] !== null) {
                $ratioInput[$index] = ['stock_item_id' => (int) $line['stock_item']['id'], 'unit' => $line['unit']];
            }
        }
        $ratios = $ratioInput === [] ? [] : $this->units->ratios($supplierId, $ratioInput);
        $eanOwners = $this->eanOwners($supplierId, $lines, $cards);

        $newSkus = [];
        foreach ($lines as $index => &$line) {
            unset($line['_suggested']);
            if ($line['stock_item'] !== null) {
                $card = $cards[(int) $line['stock_item']['id']];
                $line['stock_item'] = [
                    'id' => (int) $card['id'], 'sku' => (string) $card['sku'], 'name' => (string) $card['name'],
                    'unit' => (string) $card['unit'], 'row_version' => (int) $card['row_version'],
                ];
                $line['sku'] = (string) $card['sku'];
                $line['name'] ??= (string) $card['name'];
                $brief = ['id' => (int) $card['id'], 'sku' => (string) $card['sku'], 'name' => (string) $card['name']];
                $cardEan = trim((string) ($card['ean'] ?? ''));
                $owners = array_values(array_filter($eanOwners[(string) $line['ean']] ?? [], static fn (array $o): bool => $o['id'] !== (int) $card['id']));
                // Párování podle kódu dodavatele našlo kartu s jiným EAN: buď je kód u karty
                // uložený chybně, nebo dodavatel poslal jinou variantu. Rozhodnout musí uživatel.
                if ($cardEan !== '' && $cardEan !== $line['ean']) {
                    self::error($line, 'ean_mismatch', sprintf(
                        'Řádek se spároval podle kódu dodavatele na kartu %s, která má jiný EAN (%s). Opravte kód dodavatele u karty, nebo EAN v souboru.',
                        $card['sku'], $cardEan,
                    ), ['cards' => [$brief, ...$owners], 'card_ean' => $cardEan, 'ean' => $line['ean']]);
                }
                if ($card['tracking_mode'] !== 'none') {
                    self::warning($line, 'tracking_required', sprintf(
                        'Karta %s sleduje %s. Před zaúčtováním příjemky je doplňte v konceptu.',
                        $card['sku'], $card['tracking_mode'] === 'serial' ? 'sériová čísla' : 'šarže',
                    ), ['cards' => [$brief], 'tracking_mode' => (string) $card['tracking_mode']]);
                }
                $ratio = $ratios[$index] ?? null;
                if ($ratio !== null && !$ratio['is_base']) {
                    if ($line['quantity'] !== null) {
                        $line['quantity'] = StockUnitConverter::applyRatio($line['quantity'], $ratio['numerator'], $ratio['denominator']);
                    }
                    if ($line['unit_cost'] !== null) {
                        $line['unit_cost'] = StockUnitConverter::perBase($line['unit_cost'], $ratio['numerator'], $ratio['denominator']);
                    }
                    self::warning($line, 'unit_converted', sprintf('Množství je v jednotce %s, na příjemku se přepočetlo na %s.', $line['unit'], $card['unit']), [
                        'unit' => $line['unit'], 'base_unit' => (string) $card['unit'],
                    ]);
                } elseif ($ratio !== null && mb_strtolower($line['unit']) !== mb_strtolower((string) $card['unit'])) {
                    self::warning($line, 'unit_not_on_card', sprintf('Karta nemá jednotku %s, množství se bere v jednotce karty %s.', $line['unit'], $card['unit']), [
                        'unit' => $line['unit'], 'base_unit' => (string) $card['unit'],
                    ]);
                }
                if ($options['fill_empty_card_fields'] ?? false) {
                    $fill = [];
                    if ($cardEan === '' && $line['ean'] !== null) {
                        // EAN se doplní jen tehdy, když ho nemá jiná karta; dvě karty se stejným
                        // EAN by příští import nespároval.
                        if ($owners === []) {
                            $fill[] = 'ean';
                        } else {
                            self::warning($line, 'ean_not_filled', 'EAN z řádku už má jiná karta, na tuto kartu se nedoplní.', ['cards' => $owners]);
                        }
                    }
                    if ($card['vat_rate_id'] === null && $line['vat_rate'] !== null) {
                        $fill[] = 'vat_rate';
                    }
                    if ($card['manufacturer_id'] === null && $line['manufacturer_name'] !== null) {
                        $fill[] = 'manufacturer_name';
                    }
                    if (trim((string) $card['note']) === '' && $line['note'] !== null) {
                        $fill[] = 'note';
                    }
                    if ($card['sale_price_without_vat'] === null && $line['sale_price'] !== null) {
                        $fill[] = 'sale_price';
                    }
                    $line['card_fill'] = $fill;
                }
                continue;
            }
            if ($line['ean'] === null || PohodaStock::ean($line['ean']) === null || self::hasError($line, ['ean_ambiguous', 'ean_inactive_card', 'ean_service_card', 'vendor_sku_ambiguous', 'code_suggestion_only'])) {
                continue;
            }
            if (!$rights->canWriteCards) {
                self::error($line, 'card_create_forbidden', 'EAN nemá skladovou kartu a nemáte právo karty zakládat.');
            }
            if ($line['name'] === null) {
                self::error($line, 'name_missing', 'Nová karta potřebuje název. Namapujte sloupec s názvem, nebo ho v souboru doplňte.');
            }
            $line['sku'] ??= $line['ean'];
            $line['unit'] ??= 'ks';
            $newSkus[$index] = $line['sku'];
        }
        unset($line);
        $this->checkUnitDecimals($lines);

        if ($newSkus === []) {
            return;
        }
        $counts = array_count_values(array_map('mb_strtolower', $newSkus));
        $values = array_values(array_unique($newSkus));
        $stmt = $this->db->pdo()->prepare('SELECT id, sku, name FROM stock_items
            WHERE supplier_id = ? AND sku IN (' . implode(',', array_fill(0, count($values), '?')) . ')');
        $stmt->execute([$supplierId, ...$values]);
        $taken = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $card) {
            $taken[mb_strtolower((string) $card['sku'])] = ['id' => (int) $card['id'], 'sku' => (string) $card['sku'], 'name' => (string) $card['name']];
        }
        foreach ($newSkus as $index => $sku) {
            $key = mb_strtolower($sku);
            if (isset($taken[$key])) {
                self::error($lines[$index], 'sku_taken', sprintf('Kód karty %s už má jiná karta s jiným EAN. Doplňte EAN na tu kartu, nebo namapujte jiný kód.', $sku), ['cards' => [$taken[$key]]]);
            } elseif ($counts[$key] > 1) {
                self::error($lines[$index], 'sku_duplicate', sprintf('Kód karty %s mají v souboru dva různé EAN.', $sku), ['sku' => $sku]);
            }
        }
    }

    /**
     * Karty, které už mají EAN spárovaných řádků (jedním dotazem). Slouží ke kontrole shody
     * EAN u řádků spárovaných podle kódu dodavatele a k bezpečnému doplnění prázdného EAN.
     *
     * @param list<array<string,mixed>> $lines
     * @param array<int,array<string,mixed>> $cards spárované karty
     * @return array<string,list<array{id:int,sku:string,name:string}>> EAN => karty
     */
    private function eanOwners(int $supplierId, array $lines, array $cards): array
    {
        $eans = [];
        foreach ($lines as $line) {
            if ($line['stock_item'] === null || $line['ean'] === null) {
                continue;
            }
            $card = $cards[(int) $line['stock_item']['id']] ?? null;
            if ($card !== null && trim((string) ($card['ean'] ?? '')) !== $line['ean']) {
                $eans[$line['ean']] = $line['ean'];
            }
        }
        if ($eans === []) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare('SELECT id, sku, name, ean FROM stock_items
            WHERE supplier_id = ? AND ean IN (' . implode(',', array_fill(0, count($eans), '?')) . ') ORDER BY id');
        $stmt->execute([$supplierId, ...array_values($eans)]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $card) {
            $out[(string) $card['ean']][] = ['id' => (int) $card['id'], 'sku' => (string) $card['sku'], 'name' => (string) $card['name']];
        }
        return $out;
    }

    /**
     * Desetinná místa množství podle jednotky ({@see UnitPrecision}): u spárované karty v její
     * jednotce (po přepočtu), u nové karty v jednotce řádku. Chybu ukáže už náhled, ne až uložení.
     *
     * @param list<array<string,mixed>> $lines
     */
    private function checkUnitDecimals(array &$lines): void
    {
        $rows = [];
        $indexes = [];
        foreach ($lines as $index => $line) {
            if ($line['quantity'] === null) {
                continue;
            }
            $unit = $line['stock_item'] !== null ? $line['stock_item']['unit'] : $line['unit'];
            if ($unit === null) {
                continue;
            }
            $rows[] = ['qty' => $line['quantity'], 'unit' => $unit];
            $indexes[] = $index;
        }
        foreach ($this->unitPrecision->check($rows, 'qty') as $violation) {
            $index = $indexes[$violation['index']];
            self::error($lines[$index], 'quantity_decimals', sprintf(
                'Množství %s má víc desetinných míst, než dovoluje jednotka %s (nejvýš %d). Opravte množství v souboru, nebo nastavení jednotky.',
                rtrim(rtrim((string) $lines[$index]['quantity'], '0'), '.'), $violation['unit'], $violation['decimals'],
            ), ['unit' => $violation['unit'], 'decimals' => $violation['decimals']]);
        }
    }

    /** @param list<array<string,mixed>> $lines */
    private function resolveVatRates(int $supplierId, string $docDate, array &$lines): void
    {
        $resolved = [];
        foreach ($lines as &$line) {
            $needed = $line['vat_rate'] !== null && ($line['stock_item'] === null || in_array('vat_rate', $line['card_fill'], true));
            if (!$needed || ($line['stock_item'] === null && $line['errors'] !== [] && $line['sku'] === null)) {
                continue;
            }
            // Distinktních sazeb je v dodávce pár, číselník se ptá jednou na každou.
            $match = $resolved[$line['vat_rate']] ??= $this->vatRates->resolveDomesticRate($supplierId, (float) $line['vat_rate'], $docDate);
            if ($match->found() && !$match->isWarning()) {
                $line['vat_rate_id'] = $match->id;
            } elseif ($match->found() && $line['stock_item'] === null) {
                // Writer Importu zboží sazbu, která k datu příjemky neplatí, odmítne; náhled stejně.
                self::error($line, 'vat_rate_outside_validity', $match->message, ['vat_rate' => $line['vat_rate'], 'date' => $docDate]);
            } elseif ($line['stock_item'] === null) {
                self::error($line, 'vat_rate_unknown', sprintf('Sazbu DPH %s %% nelze k datu příjemky najít v číselníku sazeb.', $line['vat_rate']), ['vat_rate' => $line['vat_rate']]);
            } else {
                $line['card_fill'] = array_values(array_diff($line['card_fill'], ['vat_rate']));
                self::warning($line, 'vat_rate_not_filled', sprintf('Sazbu DPH %s %% nelze k datu příjemky najít, na kartu se nedoplní.', $line['vat_rate']), ['vat_rate' => $line['vat_rate']]);
            }
        }
        unset($line);
    }

    /**
     * Výrobci podle názvu stejným resolverem jako writer ({@see ManufacturerResolver::matchNames()}):
     * archivovaný výrobce je chyba nové karty (writer ho nepřiřadí ani nezaloží druhého).
     *
     * @param list<array<string,mixed>> $lines
     * @param array<string,bool> $options
     */
    private function resolveManufacturers(int $supplierId, array &$lines, array $options, ReceiptImportRights $rights): void
    {
        $names = [];
        foreach ($lines as $line) {
            if ($line['manufacturer_name'] !== null && ($line['stock_item'] === null || in_array('manufacturer_name', $line['card_fill'], true))) {
                $names[] = $line['manufacturer_name'];
            }
        }
        if ($names === []) {
            return;
        }
        $found = $this->manufacturers->matchNames($supplierId, $names);
        foreach ($lines as &$line) {
            $name = $line['manufacturer_name'];
            $isNew = $line['stock_item'] === null;
            if ($name === null || (!$isNew && !in_array('manufacturer_name', $line['card_fill'], true))) {
                continue;
            }
            $key = ManufacturerResolver::key($name);
            if (isset($found[$key]) && $found[$key]['archived']) {
                $message = sprintf('Výrobce „%s" je v číselníku archivovaný. Obnovte ho, nebo v souboru použijte jiný název.', $name);
                if ($isNew) {
                    self::error($line, 'manufacturer_archived', $message, ['manufacturer_name' => $name]);
                } else {
                    $line['card_fill'] = array_values(array_diff($line['card_fill'], ['manufacturer_name']));
                    self::warning($line, 'manufacturer_archived', sprintf('Výrobce „%s" je v číselníku archivovaný, na kartu se nedoplní.', $name), ['manufacturer_name' => $name]);
                }
                continue;
            }
            if (isset($found[$key])) {
                $line['manufacturer_id'] = $found[$key]['id'];
                continue;
            }
            if (($options['create_missing_manufacturers'] ?? false) && $rights->canWriteCodebooks) {
                $line['manufacturer_create'] = true;
                continue;
            }
            $code = ($options['create_missing_manufacturers'] ?? false) ? 'manufacturer_create_forbidden' : 'manufacturer_unknown';
            $message = $code === 'manufacturer_unknown'
                ? sprintf('Výrobce „%s" není v číselníku. Zapněte zakládání chybějících výrobců, nebo výrobce založte v číselníku.', $name)
                : sprintf('Výrobce „%s" není v číselníku a nemáte právo ho založit.', $name);
            if ($isNew) {
                self::error($line, $code, $message, ['manufacturer_name' => $name]);
            } else {
                $line['card_fill'] = array_values(array_diff($line['card_fill'], ['manufacturer_name']));
                self::warning($line, 'manufacturer_not_filled', $message, ['manufacturer_name' => $name]);
            }
        }
        unset($line);
    }

    /**
     * Hodnoty parametrů nových karet. U existujících karet se parametry nemění. Volbu výběrového
     * parametru páruje stejně jako writer podle popisku nebo kódu; chybějící volbu (a zda ji lze
     * založit) rozhodne zkušební zápis ({@see self::trialWrite()}), který zná i volnější shodu writeru.
     *
     * @param list<array<string,mixed>> $lines
     * @param array<int,array<string,mixed>> $definitions
     * @param array<string,bool> $options
     */
    private function resolveAttributes(int $supplierId, array &$lines, array $definitions, array $options, ReceiptImportRights $rights): void
    {
        foreach ($lines as &$line) {
            $raw = $line['raw_attributes'];
            unset($line['raw_attributes']);
            foreach ($raw as $attributeId => $value) {
                $attributeId = (int) $attributeId;
                $definition = $definitions[$attributeId] ?? null;
                if ($definition === null) {
                    throw new ReceiptImportException('attribute_not_found', 'Parametr karty z mapování neexistuje.', 422, ['attribute_id' => $attributeId]);
                }
                $entry = ['attribute_id' => $attributeId, 'attribute_name' => (string) $definition['name'], 'data_type' => (string) $definition['data_type'], 'value' => (string) $value, 'option_id' => null, 'create_option' => false];
                if ($line['stock_item'] !== null) {
                    $line['attribute_values'][] = $entry;
                    continue;
                }
                $params = ['attribute_id' => $attributeId, 'attribute_name' => (string) $definition['name'], 'value' => (string) $value];
                $error = null;
                if ((bool) ($definition['archived'] ?? false)) {
                    self::error($line, 'attribute_archived', sprintf('Parametr %s je archivovaný, hodnotu do něj nelze zapsat. Obnovte ho, nebo sloupec v mapování nenačítejte.', $definition['name']), $params);
                } elseif (mb_strlen((string) $value) > 120 && $definition['data_type'] === 'enum' || mb_strlen((string) $value) > 500) {
                    $error = 'attribute_value_invalid';
                } elseif ($definition['data_type'] === 'number' && LocaleNumber::parse((string) $value) === null) {
                    $error = 'attribute_value_invalid';
                } elseif ($definition['data_type'] === 'bool' && !in_array(mb_strtolower((string) $value), ['1', '0', 'ano', 'ne', 'true', 'false', 'yes', 'no'], true)) {
                    $error = 'attribute_value_invalid';
                } elseif ($definition['data_type'] === 'enum') {
                    $entry['option_id'] = $definition['options'][ManufacturerResolver::key((string) $value)] ?? null;
                }
                if ($error !== null) {
                    self::error($line, $error, sprintf('Hodnota „%s" neodpovídá typu parametru %s.', $value, $definition['name']), $params);
                }
                $line['attribute_values'][] = $entry;
            }
        }
        unset($line);
    }

    /**
     * Zkušební zápis nových karet a doplnění karet writerem Importu zboží, každý řádek ve vlastním
     * savepointu, který se vrátí. Odmítnutí writeru je chyba řádku; co by zápis založil, vrátí
     * seznamy pro souhrn náhledu. Náhled běží ve vlastní transakci, kterou nakonec vrátí;
     * potvrzení v té své.
     *
     * @param list<array<string,mixed>> $lines
     * @param array<string,mixed> $header
     * @param array<string,mixed> $writerOptions
     * @param array<string,bool> $options
     * @return array{manufacturers:list<string>,attribute_options:list<array{attribute_id:int,attribute_name:string,label:string}>,masters:list<string>}
     */
    private function trialWrite(int $supplierId, array &$lines, array $header, array $writerOptions, array $options): array
    {
        $profile = ReceiptImportCardWriter::writerProfile(['writer_options' => $writerOptions, 'header' => $header]);
        $created = ['manufacturers' => [], 'attribute_options' => [], 'masters' => []];
        $pending = array_filter($lines, static fn (array $line): bool => $line['errors'] === []
            && ReceiptImportCardWriter::writerValues($line, $header['doc_date']) !== null);
        if ($pending === []) {
            return array_map('array_values', $created);
        }
        $pdo = $this->db->pdo();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        $this->writer->resetCache();
        try {
            foreach (array_keys($pending) as $index) {
                $line = &$lines[$index];
                $values = ReceiptImportCardWriter::writerValues($line, $header['doc_date']);
                $card = $line['stock_item'];
                try {
                    $state = $this->trial($supplierId, $card === null ? $profile : ['mode' => 'update'] + $profile, $values, $card);
                } catch (EshopException $e) {
                    self::writerError($line, $e->errorCode, $e->getMessage(), $e->details, $options);
                    unset($line);
                    continue;
                } catch (PricingInputException $e) {
                    self::writerError($line, $e->errorCode, $e->getMessage(), $e->details, $options);
                    unset($line);
                    continue;
                }
                $made = $state['import_created'] ?? [];
                $line['manufacturer_create'] = ($made['manufacturers'] ?? []) !== [];
                foreach ($made['manufacturers'] ?? [] as $name) {
                    $created['manufacturers'][ManufacturerResolver::key((string) $name)] = trim((string) $name);
                }
                $line['model_create'] = ($made['masters'] ?? []) !== [];
                foreach ($made['masters'] ?? [] as $code) {
                    $created['masters'][(string) $code] = (string) $code;
                }
                foreach ($made['attribute_options'] ?? [] as $option) {
                    $key = (int) $option['attribute_id'] . ':' . ManufacturerResolver::key((string) $option['label']);
                    $created['attribute_options'][$key] = ['attribute_id' => (int) $option['attribute_id'],
                        'attribute_name' => (string) $option['attribute_name'], 'label' => (string) $option['label']];
                    foreach ($line['attribute_values'] as &$entry) {
                        if ($entry['attribute_id'] === (int) $option['attribute_id']
                            && ManufacturerResolver::key($entry['value']) === ManufacturerResolver::key((string) $option['label'])) {
                            $entry['create_option'] = true;
                        }
                    }
                    unset($entry);
                }
                unset($line);
            }
        } finally {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
        return array_map('array_values', $created);
    }

    /**
     * @param array<string,mixed> $profile
     * @param array<string,mixed> $values
     * @param array<string,mixed>|null $card spárovaná karta (doplnění) nebo null (nová karta)
     * @return array<string,mixed>
     */
    private function trial(int $supplierId, array $profile, array $values, ?array $card): array
    {
        $pdo = $this->db->pdo();
        $pdo->exec('SAVEPOINT receipt_import_trial');
        try {
            return $this->writer->write($supplierId, $profile, $values, $card === null ? null : (int) $card['id'], $card === null ? null : (int) $card['row_version']);
        } catch (\Throwable $e) {
            // Odvolaná transakce savepoint nemá; ROLLBACK TO ve finally by ji přemaskoval.
            TransactionFailure::rollbackIfAborted($pdo, $e);
            throw $e;
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK TO SAVEPOINT receipt_import_trial');
                $pdo->exec('RELEASE SAVEPOINT receipt_import_trial');
            }
        }
    }

    /**
     * Odmítnutí writeru jako chyba řádku s kódem náhledu (pro překlad a nápovědu v UI).
     *
     * @param array<string,mixed> $line
     * @param array<string,mixed> $details
     * @param array<string,bool> $options
     */
    private static function writerError(array &$line, string $writerCode, string $message, array $details, array $options): void
    {
        $code = match ($writerCode) {
            'import_attribute_option_missing' => ($options['create_missing_attribute_options'] ?? false) ? 'attribute_option_create_forbidden' : 'attribute_option_unknown',
            'import_attribute_value_invalid' => 'attribute_value_invalid',
            'import_attribute_archived' => 'attribute_archived',
            'import_manufacturer_not_found' => ($options['create_missing_manufacturers'] ?? false) ? 'manufacturer_create_forbidden' : 'manufacturer_unknown',
            'import_manufacturer_archived' => 'manufacturer_archived',
            'import_manufacturer_invalid' => 'text_invalid',
            'import_vat_rate_not_found', 'import_vat_rate_invalid' => 'vat_rate_unknown',
            'import_model_archived' => 'model_archived',
            'import_model_code_invalid' => 'model_code_invalid',
            'import_variant_option_missing' => 'variant_option_missing',
            'import_model_conflict' => 'model_conflict',
            default => 'card_invalid',
        };
        if ($code === 'text_invalid') {
            $details += ['field' => 'manufacturer_name', 'limit' => 150];
        }
        // Ostatní odmítnutí nemají parametry pro překlad, UI ukáže text writeru.
        self::error($line, $code, $message, $details + ['reason' => $writerCode]);
    }

    /**
     * @param list<int> $attributeIds
     * @return array<int,array<string,mixed>> definice s mapou hodnot (`options`: popis/kód malými písmeny => id)
     */
    private function attributeDefinitions(int $supplierId, array $attributeIds): array
    {
        if ($attributeIds === []) {
            return [];
        }
        $out = [];
        foreach ($this->attributes->listForSupplier($supplierId) as $attribute) {
            if (in_array((int) $attribute['id'], $attributeIds, true)) {
                $out[(int) $attribute['id']] = $attribute + ['options' => []];
            }
        }
        foreach ($attributeIds as $id) {
            if (!isset($out[$id])) {
                throw new ReceiptImportException('attribute_not_found', 'Parametr karty z mapování neexistuje.', 422, ['attribute_id' => $id]);
            }
            if ($out[$id]['data_type'] === 'enum') {
                // Jeden dotaz na parametr z mapování (typicky velikost a barva), ne na řádek.
                foreach ($this->attributes->listOptions($supplierId, $id) as $option) {
                    $out[$id]['options'][ManufacturerResolver::key((string) $option['label'])] ??= (int) $option['id'];
                    $out[$id]['options'][ManufacturerResolver::key((string) $option['code'])] ??= (int) $option['id'];
                }
            }
        }
        return $out;
    }

    /**
     * @param list<int> $ids
     * @return array<int,array<string,mixed>>
     */
    private function cardsById(int $supplierId, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare('SELECT id, sku, name, unit, ean, vat_rate_id, manufacturer_id, note, sale_price_without_vat, row_version, tracking_mode
            FROM stock_items WHERE supplier_id = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute([$supplierId, ...$ids]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $card) {
            $out[(int) $card['id']] = $card;
        }
        return $out;
    }

    /**
     * EAN z buňky: XLSX číslo „8594000000001.0" i text s mezerami. Vědecký zápis se neopravuje,
     * číslice za přesností jsou ztracené.
     */
    public static function eanFromCell(string $value): ?string
    {
        $value = str_replace([' ', "\u{00A0}"], '', trim($value));
        if (preg_match('/^(\d+)[.,]0+$/D', $value, $m) === 1) {
            $value = $m[1];
        }
        return PohodaStock::ean($value);
    }

    private static function decimal(mixed $value, int $integerDigits, int $scale): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $parsed = LocaleNumber::parse((string) $value);
        if ($parsed === null || preg_match('/^(\d+)(?:\.(\d+))?$/D', $parsed, $m) !== 1) {
            return null;
        }
        $integer = ltrim($m[1], '0');
        $fraction = rtrim($m[2] ?? '', '0');
        if (strlen($integer) > $integerDigits || strlen($fraction) > $scale) {
            return null;
        }
        return ($integer === '' ? '0' : $integer) . '.' . str_pad($fraction, $scale, '0');
    }

    /**
     * Hodnota řádku stejně jako informativní hodnota řádku konceptu příjemky
     * ({@see \MyInvoice\Service\Stock\StockDocumentService}: `round(qty * unit_cost, 2)`).
     */
    private static function lineValue(string $quantity, string $unitCost): string
    {
        return StockValuation::cToDecimal(StockValuation::valueToC(round((float) $quantity * (float) $unitCost, 2)));
    }

    private static function unitsConflict(?string $a, ?string $b): bool
    {
        return $a !== null && $b !== null && mb_strtolower(trim($a)) !== mb_strtolower(trim($b));
    }

    private static function roundHalfUp(string $value, int $scale): string
    {
        return bcadd($value, '0.' . str_repeat('0', $scale) . '5', $scale);
    }

    /** @param array<string,mixed> $line */
    private static function error(array &$line, string $code, string $message, array $params = []): void
    {
        $line['errors'][] = ['code' => $code, 'message' => $message, 'params' => $params];
    }

    /** @param array<string,mixed> $line */
    private static function warning(array &$line, string $code, string $message, array $params = []): void
    {
        $line['warnings'][] = ['code' => $code, 'message' => $message, 'params' => $params];
    }

    /**
     * @param array<string,mixed> $line
     * @param list<string> $codes
     */
    private static function hasError(array $line, array $codes): bool
    {
        return array_intersect(array_column($line['errors'], 'code'), $codes) !== [];
    }
}
