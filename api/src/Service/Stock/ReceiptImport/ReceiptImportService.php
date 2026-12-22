<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock\ReceiptImport;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\StockAttributeRepository;
use MyInvoice\Repository\StockDocumentRepository;
use MyInvoice\Repository\StockItemVendorRepository;
use MyInvoice\Service\Eshop\EshopException;
use MyInvoice\Service\Eshop\Import\CatalogImportReader;
use MyInvoice\Service\Eshop\Import\CatalogImportSourceStore;
use MyInvoice\Service\Stock\PurchaseLineStockMatcher;
use MyInvoice\Service\Stock\StockDocumentService;
use PDO;

/**
 * Příjem dodávky ze souboru (CSV/XLSX) nebo z řádků JSON: náhled bez zápisu a potvrzení,
 * které v jedné transakci založí chybějící karty (případně výrobce a hodnoty parametrů)
 * a vytvoří koncept příjemky nebo do existujícího konceptu připojí řádky.
 *
 * Příjemka zůstává koncept: zásoba se pohne až ručním zaúčtováním ({@see StockDocumentService::post()}).
 * Cena řádku je nákupní cena ze souboru, ne prodejní cena karty. Opakované potvrzení téhož
 * náhledu vrátí už vytvořený doklad (token náhledu, stav `applied`).
 */
final class ReceiptImportService
{
    public const PREVIEW_TTL_HOURS = 24;
    /** Potvrzené importy (jen výsledek pro opakované potvrzení) se po této době mažou. */
    public const APPLIED_RETENTION_DAYS = 90;
    private const SAMPLE_ROWS = 5;

    public function __construct(
        private readonly Connection $db,
        private readonly CatalogImportSourceStore $sources,
        private readonly CatalogImportReader $reader,
        private readonly ReceiptImportPlanner $planner,
        private readonly ReceiptImportCardWriter $cards,
        private readonly ReceiptImportProfileStore $profiles,
        private readonly StockDocumentService $documents,
        private readonly StockDocumentRepository $docs,
        private readonly StockAttributeRepository $attributes,
        private readonly PurchaseLineStockMatcher $matcher,
        private readonly StockItemVendorRepository $vendorOffers,
    ) {}

    /**
     * Hlavička a první řádky souboru, návrh mapování z hlaviček a výchozí profil dodavatele.
     *
     * @param array<string,mixed> $reader
     * @return array<string,mixed>
     */
    public function sample(int $supplierId, int $sourceId, array $reader, ?int $vendorId): array
    {
        $source = $this->sources->get($supplierId, $sourceId);
        $readerOptions = ReceiptImportProfile::normalize(['reader' => $reader], false)['reader'];
        $sample = [];
        foreach ($this->readRows($supplierId, $source, $readerOptions, self::SAMPLE_ROWS + 1) as $row) {
            $sample[] = $row;
            if (count($sample) > self::SAMPLE_ROWS) {
                break;
            }
        }
        $header = array_map(static fn ($cell): string => trim((string) $cell), array_shift($sample) ?? []);
        $attributes = array_map(static fn (array $a): array => [
            'id' => (int) $a['id'], 'name' => (string) $a['name'], 'code' => (string) $a['code'], 'data_type' => (string) $a['data_type'],
        ], $this->attributes->listForSupplier($supplierId, true));
        return [
            'source' => $source,
            'header' => $header,
            'rows' => $sample,
            'fields' => ReceiptImportProfile::FIELDS,
            'required' => ReceiptImportProfile::REQUIRED,
            'attributes' => $attributes,
            'suggestion' => ReceiptImportProfile::suggest($header, $attributes),
            'vendor_profile' => $vendorId !== null ? $this->profiles->defaultForVendor($supplierId, $vendorId) : null,
        ];
    }

    /**
     * Náhled příjmu. Vstup: `source_id` (nahraný soubor) + `config` s mapováním, nebo `rows`
     * (pole řádků se stejnými poli) + volitelné `options` nebo `config.options`; hlavička `warehouse_id`,
     * `doc_date`, `vendor_id`, `document_id` (připojit do konceptu), `description`.
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public function preview(int $supplierId, array $body, ReceiptImportRights $rights, ?int $userId): array
    {
        $allowed = ['source_id', 'rows', 'config', 'options', 'warehouse_id', 'doc_date', 'vendor_id', 'document_id', 'description'];
        if (array_diff(array_keys($body), $allowed) !== []) {
            throw new ReceiptImportException('request_invalid', 'Požadavek obsahuje neznámé pole.');
        }
        $hasSource = array_key_exists('source_id', $body);
        if ($hasSource === array_key_exists('rows', $body)) {
            throw new ReceiptImportException('request_invalid', 'Pošlete buď nahraný soubor (source_id), nebo řádky (rows).');
        }
        $config = $body['config'] ?? [];
        if (!is_array($config)) {
            throw new ReceiptImportException('request_invalid', 'Konfigurace importu musí být objekt.');
        }
        if (array_key_exists('options', $body)) {
            if (array_key_exists('options', $config)) {
                throw new ReceiptImportException('request_invalid', 'Volby importu zadejte jen jednou, v options nebo v config.options.');
            }
            if (!is_array($body['options'])) {
                throw new ReceiptImportException('options_invalid', 'Volby importu musí být objekt.');
            }
            $config['options'] = $body['options'];
        }
        $source = null;
        if ($hasSource) {
            if (!is_int($body['source_id']) || $body['source_id'] < 1) {
                throw new ReceiptImportException('source_not_found', 'Nahraný soubor nenalezen.', 404);
            }
            $profile = ReceiptImportProfile::normalize($config);
            $source = $this->sources->get($supplierId, $body['source_id']);
            $rows = $this->fileRows($supplierId, $source, $profile);
            $attributeIds = array_column($profile['attributes'], 'attribute_id');
        } else {
            $profile = ReceiptImportProfile::normalize(array_intersect_key($config, ['options' => true]), false);
            $rows = [];
            $attributeIds = [];
            foreach (ReceiptImportProfile::normalizeJsonRows($body['rows']) as $index => $row) {
                $rows[] = $row + ['_source_row' => $index + 1];
                foreach (array_keys($row['attribute_values'] ?? []) as $attributeId) {
                    $attributeIds[$attributeId] = $attributeId;
                }
            }
            $attributeIds = array_values($attributeIds);
        }
        $input = [
            'rows' => $rows,
            'header' => array_intersect_key($body, array_flip(['warehouse_id', 'doc_date', 'vendor_id', 'document_id', 'description'])),
            'options' => $profile['options'],
            'attribute_ids' => $attributeIds,
            'source' => $source === null ? null : ['id' => $source['id'], 'name' => $source['original_name']],
        ];
        $plan = $this->planner->plan($supplierId, $input, $rights);

        $token = bin2hex(random_bytes(32));
        $pdo = $this->db->pdo();
        // Úklid: prošlé náhledy a potvrzené importy po uplynutí lhůty pro opakované potvrzení.
        $pdo->prepare("DELETE FROM stock_receipt_imports
            WHERE supplier_id = ? AND (
                (status = 'preview' AND created_at < NOW() - INTERVAL " . self::PREVIEW_TTL_HOURS . " HOUR)
                OR (status = 'applied' AND applied_at < NOW() - INTERVAL " . self::APPLIED_RETENTION_DAYS . ' DAY))')
            ->execute([$supplierId]);
        $pdo->prepare('INSERT INTO stock_receipt_imports (supplier_id, token, source_name, input_json, plan_hash, created_by)
            VALUES (?, ?, ?, ?, ?, ?)')->execute([
                $supplierId, $token, $source === null ? null : mb_substr((string) $source['original_name'], 0, 255),
                json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $plan['hash'], $userId,
            ]);
        return self::presentPlan($plan) + [
            'token' => $token,
            'expires_in_hours' => self::PREVIEW_TTL_HOURS,
            'source' => $input['source'],
        ];
    }

    /**
     * Potvrzení náhledu: v jedné transakci založí karty a koncept příjemky (nebo připojí řádky).
     *
     * @return array<string,mixed> {document, created_items, created_manufacturers, filled_items, already_applied}
     */
    public function confirm(int $supplierId, string $token, ReceiptImportRights $rights, ?int $userId): array
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
            throw new ReceiptImportException('preview_not_found', 'Náhled importu nenalezen.', 404);
        }
        return $this->runInTransaction(function () use ($supplierId, $token, $rights, $userId): array {
            $pdo = $this->db->pdo();
            $stmt = $pdo->prepare('SELECT id, status, input_json, plan_hash, document_id, result_json,
                    created_at < NOW() - INTERVAL ' . self::PREVIEW_TTL_HOURS . ' HOUR AS expired
                  FROM stock_receipt_imports WHERE supplier_id = ? AND token = ? FOR UPDATE');
            $stmt->execute([$supplierId, $token]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                throw new ReceiptImportException('preview_not_found', 'Náhled importu nenalezen.', 404);
            }
            if ($row['status'] === 'applied') {
                $result = json_decode((string) $row['result_json'], true, 32, JSON_THROW_ON_ERROR);
                $document = $row['document_id'] !== null ? $this->docs->findWithLines($supplierId, (int) $row['document_id']) : null;
                return ['document' => $document, 'already_applied' => true] + $result;
            }
            if ((bool) $row['expired']) {
                throw new ReceiptImportException('preview_expired', 'Náhled je starší než 24 hodin. Nahrajte soubor a zkontrolujte náhled znovu.', 409);
            }
            $input = json_decode((string) $row['input_json'], true, 64, JSON_THROW_ON_ERROR);
            // Připojení do konceptu: hlavičku zamknout dřív, než plán a zápis přečtou doklad a jeho
            // řádky. Jinak by souběžná úprava konceptu mezi čtením řádků a uložením zmizela.
            $documentId = $input['header']['document_id'] ?? null;
            if (is_int($documentId) && $documentId > 0) {
                $this->docs->lockForPost($supplierId, $documentId);
            }
            $plan = $this->planner->plan($supplierId, $input, $rights);
            if (!$plan['can_confirm']) {
                throw new ReceiptImportException('preview_has_errors', 'Náhled obsahuje chyby. Opravte soubor nebo nastavení a vytvořte nový náhled.', 409, ['counts' => $plan['counts']]);
            }
            if (!hash_equals((string) $row['plan_hash'], $plan['hash'])) {
                throw new ReceiptImportException('preview_stale', 'Karty nebo číselníky se od náhledu změnily. Zkontrolujte nový náhled.', 409);
            }

            $written = $this->cards->write($supplierId, $plan);
            $document = $this->writeDocument($supplierId, $plan, $written['items'], $input['source']['name'] ?? null, $userId);
            $this->writeVendorOffers($supplierId, $plan, $written['items']);

            $result = [
                'created_items' => $written['created_items'],
                'created_manufacturers' => $written['created_manufacturers'],
                'created_masters' => $written['created_masters'],
                'filled_items' => $written['filled_items'],
                'line_count' => count($plan['lines']),
                'appended' => $plan['header']['document_id'] !== null,
            ];
            // Řádky dodávky po potvrzení nejsou potřeba (výsledek stačí pro opakované potvrzení).
            $pdo->prepare("UPDATE stock_receipt_imports SET status = 'applied', document_id = ?, result_json = ?, input_json = '{}', applied_at = NOW(6)
                WHERE supplier_id = ? AND id = ?")->execute([
                    (int) $document['id'], json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $supplierId, (int) $row['id'],
                ]);
            return ['document' => $document, 'already_applied' => false] + $result;
        });
    }

    /**
     * @param array<string,mixed> $plan
     * @param array<int,int> $items číslo řádku => karta
     * @return array<string,mixed>
     */
    private function writeDocument(int $supplierId, array $plan, array $items, ?string $sourceName, ?int $userId): array
    {
        $lines = [];
        foreach ($plan['lines'] as $line) {
            $lines[] = [
                'stock_item_id' => $items[$line['line_no']],
                'qty' => $line['quantity'],
                'unit_cost' => $line['unit_cost'],
                'extra_cost' => '0',
                'source_description' => mb_substr(trim(($line['ean'] ?? '') . ' ' . ($line['name'] ?? '')), 0, 500),
                'source_qty' => $line['quantity'],
            ];
        }
        $header = $plan['header'];
        if ($header['document_id'] !== null) {
            // Hlavička je zamčená od začátku potvrzení, řádky jsou aktuální. Desetinná místa
            // nových řádků zkontroloval plán v téže transakci; updateDraft by kontroloval i uložené
            // řádky, které validací už prošly, proto tu kontrolu vypíná.
            $existing = $this->docs->lines($supplierId, $header['document_id']);
            return $this->documents->updateDraft($supplierId, $header['document_id'], ['lines' => [...$existing, ...$lines]], $userId, checkUnitDecimals: false);
        }
        $description = $header['description']
            ?? mb_substr('Příjem dodávky ze souboru' . ($sourceName !== null ? ' ' . $sourceName : ''), 0, 255);
        return $this->documents->create($supplierId, [
            'doc_type' => 'receipt',
            'origin' => 'manual',
            'warehouse_id' => $header['warehouse_id'],
            'doc_date' => $header['doc_date'],
            'description' => $description,
            'partner_name' => $header['vendor_name'],
            'lines' => $lines,
        ], $userId, checkUnitDecimals: true);
    }

    /**
     * Kód dodavatele a poslední nákupní cena do nabídek dodavatele ({@see StockItemVendorRepository}).
     *
     * @param array<string,mixed> $plan
     * @param array<int,int> $items
     */
    private function writeVendorOffers(int $supplierId, array $plan, array $items): void
    {
        $vendorId = $plan['header']['vendor_id'];
        $remember = (bool) ($plan['options']['remember_vendor_sku'] ?? false);
        $prices = (bool) ($plan['options']['update_vendor_offers'] ?? false);
        if ($vendorId === null || (!$remember && !$prices)) {
            return;
        }
        if ($remember) {
            $codes = [];
            foreach ($plan['lines'] as $line) {
                if ($line['vendor_sku'] !== null) {
                    $codes[mb_strtolower($line['vendor_sku'])][$items[$line['line_no']]] = $line['vendor_sku'];
                }
            }
            foreach ($codes as $cards) {
                // Stejný kód u dvou různých karet v jedné dodávce nerozhoduje, kód se neuloží.
                if (count($cards) === 1) {
                    $this->matcher->remember($supplierId, $vendorId, (int) array_key_first($cards), (string) reset($cards), 'CZK');
                }
            }
        }
        if (!$prices) {
            return;
        }
        $byItem = [];
        foreach ($plan['lines'] as $line) {
            $byItem[$items[$line['line_no']]] = $line['unit_cost'];
        }
        $ids = array_keys($byItem);
        $stmt = $this->db->pdo()->prepare('SELECT id, stock_item_id FROM stock_item_vendors
            WHERE supplier_id = ? AND client_id = ? AND stock_item_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute([$supplierId, $vendorId, ...$ids]);
        $offers = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $offer) {
            $offers[(int) $offer['stock_item_id']] = (int) $offer['id'];
        }
        foreach ($byItem as $itemId => $cost) {
            if (isset($offers[$itemId])) {
                $this->vendorOffers->updateOffer($supplierId, $offers[$itemId], ['purchase_price' => $cost, 'currency_code' => 'CZK']);
            } else {
                $this->vendorOffers->add($supplierId, $itemId, ['client_id' => $vendorId, 'purchase_price' => $cost, 'currency_code' => 'CZK', 'data_source' => 'import']);
            }
        }
    }

    /**
     * Řádky souboru namapované profilem (bez hlavičky, prázdné řádky vynechané).
     *
     * @param array<string,mixed> $source
     * @param array<string,mixed> $profile
     * @return list<array<string,mixed>>
     */
    private function fileRows(int $supplierId, array $source, array $profile): array
    {
        $rows = [];
        $indexes = null;
        foreach ($this->readRows($supplierId, $source, $profile['reader'], ReceiptImportProfile::MAX_ROWS) as $number => $cells) {
            if ($indexes === null) {
                $indexes = ReceiptImportProfile::headerIndexes($cells);
                ReceiptImportProfile::assertHeaders($profile, $indexes);
                continue;
            }
            $row = ReceiptImportProfile::mapRow($profile, $indexes, $cells);
            if ($row !== []) {
                $rows[] = $row + ['_source_row' => (int) $number];
            }
        }
        if ($indexes === null) {
            throw new ReceiptImportException('file_empty', 'Soubor je prázdný.');
        }
        return $rows;
    }

    /**
     * @param array<string,mixed> $source
     * @param array<string,mixed> $reader
     */
    private function readRows(int $supplierId, array $source, array $reader, int $maxRows): \Generator
    {
        try {
            yield from $this->reader->rows($this->sources->path($supplierId, (int) $source['id']), (string) $source['format'], $reader, 0, $maxRows);
        } catch (\InvalidArgumentException $e) {
            $code = preg_match('/^[a-z0-9_]{1,80}$/D', $e->getMessage()) === 1 ? $e->getMessage() : 'import_file_invalid';
            throw new ReceiptImportException('file_unreadable', match ($code) {
                'import_too_many_rows', 'import_sheet_too_large' => sprintf('Soubor má víc než %d řádků nebo příliš mnoho sloupců.', $maxRows),
                'import_encoding_invalid' => 'Soubor nejde přečíst ve zvoleném kódování. Zkuste jiné kódování.',
                'import_sheet_invalid' => 'Zvolený list v sešitu neexistuje.',
                default => 'Soubor nejde přečíst. Zkontrolujte, že jde o CSV nebo XLSX.',
            }, 422, ['reason' => $code]);
        }
    }

    /**
     * Plán pro odpověď API (bez interních polí).
     *
     * @param array<string,mixed> $plan
     * @return array<string,mixed>
     */
    public static function presentPlan(array $plan): array
    {
        unset($plan['hash'], $plan['writer_options']);
        return $plan;
    }

    /**
     * @template T
     * @param callable():T $fn
     * @return T
     */
    private function runInTransaction(callable $fn): mixed
    {
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) {
            throw new \LogicException('Potvrzení příjmu dodávky vyžaduje vlastní transakci.');
        }
        for ($attempt = 0; ; $attempt++) {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $pdo->beginTransaction();
            try {
                $result = $fn();
                $pdo->commit();
                return $result;
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($attempt === 0 && TransactionFailure::lockConflict($e)) {
                    continue;
                }
                if ($e instanceof EshopException) {
                    throw new ReceiptImportException('card_write_failed', $e->getMessage(), $e->httpStatus >= 500 ? 409 : $e->httpStatus, ['reason' => $e->errorCode]);
                }
                throw $e;
            }
        }
    }
}
