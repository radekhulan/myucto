<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Action\Stock\ReceiptImportAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\StockAttributeRepository;
use MyInvoice\Service\Eshop\Import\CatalogImportSourceStore;
use MyInvoice\Service\Stock\ReceiptImport\ReceiptImportException;
use MyInvoice\Service\Stock\ReceiptImport\ReceiptImportProfileStore;
use MyInvoice\Service\Stock\ReceiptImport\ReceiptImportRights;
use MyInvoice\Service\Stock\ReceiptImport\ReceiptImportService;
use MyInvoice\Service\Stock\PurchaseLineStockMatcher;
use PHPUnit\Framework\Attributes\Group;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Psr7\UploadedFile;

/** Příjem dodávky ze souboru: náhled, potvrzení, karty, koncept příjemky. Jen syntetická data. */
#[Group('integration')]
final class ReceiptImportTest extends StockTestCase
{
    private const EAN_A = '8599000001008';
    private const EAN_B = '8599000001015';
    private const EAN_C = '8599000001022';
    private const DOC_DATE = '2026-12-10';

    private ReceiptImportService $imports;
    private int $sid = 0;
    private int $wh = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->imports = $this->container->get(ReceiptImportService::class);
        $this->sid = $this->createSupplier();
        $this->wh = $this->warehouse($this->sid);
    }

    public function testNewEanCreatesCardExistingEanOnlyAddsLineAndDuplicatesAreSummed(): void
    {
        $existing = $this->item($this->sid, 'TRIKO-S');
        $this->setEan($existing, self::EAN_A);
        $vendor = $this->client($this->sid, 'Dodavatel oblečení');

        $preview = $this->preview([
            ['ean' => self::EAN_A, 'quantity' => '2', 'purchase_price' => '100', 'name' => 'Přejmenovat nesmí', 'vat_rate' => '21'],
            ['ean' => self::EAN_B, 'quantity' => '3', 'purchase_price' => '50', 'name' => 'Triko M modré', 'vat_rate' => '21 %',
                'manufacturer_name' => 'Syntetická Značka', 'sale_price' => '199,00', 'unit' => 'ks', 'note' => '100 % bavlna', 'model_code' => 'TRK-01'],
            ['ean' => self::EAN_B, 'quantity' => '1', 'purchase_price' => '54'],
        ], ['vendor_id' => $vendor], ['create_missing_manufacturers' => true, 'update_vendor_offers' => true]);

        self::assertTrue($preview['can_confirm'], json_encode($preview['lines'], JSON_UNESCAPED_UNICODE));
        self::assertSame(['all' => 2, 'matched' => 1, 'new' => 1, 'error' => 0, 'warning' => 1], $preview['counts']);
        self::assertSame(['Syntetická Značka'], $preview['manufacturers_to_create']);
        [$matched, $new] = $preview['lines'];
        self::assertSame([$existing, 'ean'], [$matched['stock_item']['id'], $matched['match_source']]);
        self::assertSame(['4.000', '51.000000', [2, 3]], [$new['quantity'], $new['unit_cost'], $new['source_rows']]);
        self::assertSame('duplicate_ean_merged', $new['warnings'][0]['code']);
        self::assertTrue($new['warnings'][0]['params']['prices_differ']);
        self::assertSame('404.00', $preview['total_value']);

        $result = $this->imports->confirm($this->sid, $preview['token'], $this->rights(), $this->userId);
        $doc = $result['document'];
        self::assertFalse($result['already_applied']);
        self::assertSame(['receipt', 'draft', 'manual'], [$doc['doc_type'], $doc['status'], $doc['origin']]);
        self::assertSame('Dodavatel oblečení', $doc['partner_name']);
        self::assertCount(2, $doc['lines']);
        self::assertSame([$existing, '2.000', '100.000000'], [(int) $doc['lines'][0]['stock_item_id'], $doc['lines'][0]['qty'], $doc['lines'][0]['unit_cost']]);
        $newId = (int) $doc['lines'][1]['stock_item_id'];
        self::assertSame([['id' => $newId, 'sku' => self::EAN_B, 'name' => 'Triko M modré']], $result['created_items']);
        self::assertSame(['4.000', '51.000000'], [$doc['lines'][1]['qty'], $doc['lines'][1]['unit_cost']]);

        $card = $this->row('SELECT si.sku, si.name, si.ean, si.unit, si.note, si.vat_rate_id, vr.rate_percent, m.name AS manufacturer, si.sale_price_without_vat
            FROM stock_items si LEFT JOIN vat_rates vr ON vr.id = si.vat_rate_id LEFT JOIN manufacturers m ON m.id = si.manufacturer_id
            WHERE si.supplier_id = ? AND si.id = ?', [$this->sid, $newId]);
        self::assertSame([self::EAN_B, 'Triko M modré', self::EAN_B, 'ks', '100 % bavlna', 'Syntetická Značka'],
            [$card['sku'], $card['name'], $card['ean'], $card['unit'], $card['note'], $card['manufacturer']]);
        self::assertSame(21.0, (float) $card['rate_percent'], 'Sazba DPH v % se převede na sazbu z číselníku.');
        self::assertSame(199.0, (float) $card['sale_price_without_vat']);
        self::assertSame('Karta TRIKO-S', $this->row('SELECT name FROM stock_items WHERE id = ?', [$existing])['name'], 'Existující karta se nemění.');

        // Koncept: zásoba se nepohnula, nabídka dodavatele má poslední nákupní cenu.
        self::assertSame(0, (int) $this->row('SELECT COUNT(*) AS c FROM stock_levels WHERE supplier_id = ?', [$this->sid])['c']);
        self::assertSame(0, (int) $this->row('SELECT COUNT(*) AS c FROM stock_fifo_movements WHERE supplier_id = ?', [$this->sid])['c']);
        self::assertSame(51.0, (float) $this->row('SELECT purchase_price FROM stock_item_vendors WHERE supplier_id = ? AND stock_item_id = ? AND client_id = ?', [$this->sid, $newId, $vendor])['purchase_price']);
    }

    public function testConfirmIsIdempotent(): void
    {
        $preview = $this->preview([['ean' => self::EAN_A, 'quantity' => '1', 'purchase_price' => '10', 'name' => 'Ponožky']]);
        $first = $this->imports->confirm($this->sid, $preview['token'], $this->rights(), $this->userId);
        $second = $this->imports->confirm($this->sid, $preview['token'], $this->rights(), $this->userId);
        self::assertTrue($second['already_applied']);
        self::assertSame((int) $first['document']['id'], (int) $second['document']['id']);
        self::assertSame($first['created_items'], $second['created_items']);
        self::assertSame(1, (int) $this->row('SELECT COUNT(*) AS c FROM stock_documents WHERE supplier_id = ?', [$this->sid])['c']);
        self::assertSame(1, (int) $this->row('SELECT COUNT(*) AS c FROM stock_items WHERE supplier_id = ?', [$this->sid])['c']);
    }

    public function testEanOnTwoCardsIsErrorAndConfirmIsRefused(): void
    {
        foreach (['DVA-1', 'DVA-2'] as $sku) {
            $this->setEan($this->item($this->sid, $sku), self::EAN_A);
        }
        $inactive = $this->item($this->sid, 'STARA', 'goods', false);
        $this->setEan($inactive, self::EAN_B);
        $preview = $this->preview([
            ['ean' => self::EAN_A, 'quantity' => '1', 'purchase_price' => '10', 'name' => 'X'],
            ['ean' => self::EAN_B, 'quantity' => '1', 'purchase_price' => '10', 'name' => 'Y'],
            ['ean' => '8599000001009', 'quantity' => '1', 'purchase_price' => '10', 'name' => 'Z'],
            ['ean' => '8,59900E+12', 'quantity' => '1', 'purchase_price' => '10', 'name' => 'W'],
        ]);
        self::assertFalse($preview['can_confirm']);
        self::assertSame(['ean_ambiguous', 'ean_inactive_card', 'ean_invalid', 'ean_scientific'], array_map(
            static fn (array $line): string => $line['errors'][0]['code'], $preview['lines']));
        self::assertCount(2, $preview['lines'][0]['errors'][0]['params']['cards']);
        self::assertSame($inactive, $preview['lines'][1]['errors'][0]['params']['cards'][0]['id']);
        $this->assertImportError('preview_has_errors', fn () => $this->imports->confirm($this->sid, $preview['token'], $this->rights(), $this->userId));
        self::assertSame(0, (int) $this->row('SELECT COUNT(*) AS c FROM stock_documents WHERE supplier_id = ?', [$this->sid])['c']);
    }

    public function testRowErrorsAndUnknownVatRate(): void
    {
        $preview = $this->preview([
            ['ean' => self::EAN_A, 'quantity' => '0', 'purchase_price' => '-5', 'name' => 'A'],
            ['ean' => self::EAN_B, 'quantity' => '1', 'purchase_price' => '10'],
            ['ean' => self::EAN_C, 'quantity' => '1', 'purchase_price' => '10', 'name' => 'C', 'vat_rate' => '7'],
            ['quantity' => '1', 'purchase_price' => '10', 'name' => 'Bez EAN'],
        ]);
        $codes = array_map(static fn (array $line): array => array_column($line['errors'], 'code'), $preview['lines']);
        self::assertSame([['quantity_invalid', 'purchase_price_invalid'], ['name_missing'], ['vat_rate_unknown'], ['ean_missing']], $codes);
    }

    public function testMissingManufacturerWithoutOptionAndRightsAreReportedPerLine(): void
    {
        $existing = $this->item($this->sid, 'EXIST');
        $this->setEan($existing, self::EAN_A);
        $rows = [
            ['ean' => self::EAN_A, 'quantity' => '1', 'purchase_price' => '10'],
            ['ean' => self::EAN_B, 'quantity' => '1', 'purchase_price' => '10', 'name' => 'B', 'manufacturer_name' => 'Neznámý výrobce'],
        ];
        $preview = $this->preview($rows);
        self::assertSame(['manufacturer_unknown'], array_column($preview['lines'][1]['errors'], 'code'));

        $preview = $this->preview($rows, [], ['create_missing_manufacturers' => true], new ReceiptImportRights(false, false));
        self::assertSame('matched', $preview['lines'][0]['status'], 'Spárovaný řádek právo zakládat karty nepotřebuje.');
        self::assertSame(['card_create_forbidden', 'manufacturer_create_forbidden'], array_column($preview['lines'][1]['errors'], 'code'));

        $this->assertImportError('card_write_forbidden', fn () => $this->preview($rows, [], ['fill_empty_card_fields' => true], new ReceiptImportRights(false, true)));
    }

    public function testAppendsToExistingDraftAndFillsOnlyEmptyCardFields(): void
    {
        $first = $this->item($this->sid, 'PRVNI');
        $draft = $this->documents->create($this->sid, [
            'doc_type' => 'receipt', 'warehouse_id' => $this->wh, 'doc_date' => self::DOC_DATE, 'description' => 'Ruční koncept',
            'lines' => [['stock_item_id' => $first, 'qty' => '1', 'unit_cost' => '5']],
        ], $this->userId);
        $matched = $this->item($this->sid, 'DRUHA');
        $this->setEan($matched, self::EAN_A);
        $this->db->pdo()->prepare("UPDATE stock_items SET note = 'Původní poznámka' WHERE id = ?")->execute([$matched]);

        $preview = $this->preview([
            ['ean' => self::EAN_A, 'quantity' => '2', 'purchase_price' => '20', 'note' => 'Nová poznámka', 'vat_rate' => '12'],
        ], ['document_id' => (int) $draft['id'], 'warehouse_id' => null], ['fill_empty_card_fields' => true]);
        self::assertSame(['vat_rate'], $preview['lines'][0]['card_fill']);
        $result = $this->imports->confirm($this->sid, $preview['token'], $this->rights(), $this->userId);

        self::assertSame((int) $draft['id'], (int) $result['document']['id']);
        self::assertTrue($result['appended']);
        self::assertSame([$first, $matched], array_map(static fn (array $l): int => (int) $l['stock_item_id'], $result['document']['lines']));
        $card = $this->row('SELECT si.note, vr.rate_percent FROM stock_items si LEFT JOIN vat_rates vr ON vr.id = si.vat_rate_id WHERE si.id = ?', [$matched]);
        self::assertSame(['Původní poznámka', 12.0], [$card['note'], (float) $card['rate_percent']]);
    }

    public function testCompanyIsolation(): void
    {
        $other = $this->createSupplier();
        $otherWarehouse = $this->warehouse($other, 'CIZI');
        $otherCard = $this->item($other, 'CIZI-KARTA');
        $this->setEan($otherCard, self::EAN_A);
        $otherDraft = $this->documents->create($other, [
            'doc_type' => 'receipt', 'warehouse_id' => $otherWarehouse, 'doc_date' => self::DOC_DATE, 'description' => 'Cizí',
            'lines' => [['stock_item_id' => $otherCard, 'qty' => '1', 'unit_cost' => '1']],
        ], $this->userId);
        $rows = [['ean' => self::EAN_A, 'quantity' => '1', 'purchase_price' => '10', 'name' => 'Vlastní']];

        $this->assertImportError('warehouse_not_found', fn () => $this->preview($rows, ['warehouse_id' => $otherWarehouse]));
        $this->assertImportError('document_not_found', fn () => $this->preview($rows, ['document_id' => (int) $otherDraft['id']]));
        $preview = $this->preview($rows);
        self::assertSame('new', $preview['lines'][0]['status'], 'Karta cizí firmy se stejným EAN se nepáruje.');
        $this->assertImportError('preview_not_found', fn () => $this->imports->confirm($other, $preview['token'], $this->rights(), $this->userId));
    }

    public function testFileWithProfileMapsAttributesAndCreatesOptions(): void
    {
        $attributes = $this->container->get(StockAttributeRepository::class);
        $size = $attributes->insert($this->sid, ['code' => 'velikost', 'name' => 'Velikost', 'data_type' => 'enum']);
        $attributes->insertOption($this->sid, $size, ['code' => 'm', 'label' => 'M']);
        $color = $attributes->insert($this->sid, ['code' => 'barva', 'name' => 'Barva', 'data_type' => 'text']);
        $csv = "EAN;Množství;Nákupní cena;Název;Velikost;Barva\n"
            . self::EAN_A . ";2;120,50;Mikina;M;černá\n"
            . self::EAN_B . ";1;130;Mikina;XL;černá\n;;;;;\n";
        $path = tempnam(sys_get_temp_dir(), 'rcpt');
        file_put_contents($path, $csv);
        $source = $this->container->get(CatalogImportSourceStore::class)
            ->upload($this->sid, new UploadedFile($path, 'dodavka.csv', 'text/csv', strlen($csv)), $this->userId);

        $sample = $this->imports->sample($this->sid, $source['id'], ['delimiter' => ';'], null);
        self::assertSame(['ean' => 'EAN', 'name' => 'Název', 'purchase_price' => 'Nákupní cena', 'quantity' => 'Množství'], $sample['suggestion']['mapping']);
        self::assertSame([['attribute_id' => $color, 'header' => 'Barva'], ['attribute_id' => $size, 'header' => 'Velikost']],
            $sample['suggestion']['attributes']);

        $config = ['mapping' => $sample['suggestion']['mapping'], 'attributes' => $sample['suggestion']['attributes'],
            'options' => ['create_missing_attribute_options' => true]];
        $preview = $this->imports->preview($this->sid, [
            'source_id' => $source['id'], 'config' => $config, 'warehouse_id' => $this->wh, 'doc_date' => self::DOC_DATE,
        ], $this->rights(), $this->userId);
        self::assertSame(['all' => 2, 'matched' => 0, 'new' => 2, 'error' => 0, 'warning' => 0], $preview['counts']);
        self::assertSame([2, 3], array_merge(...array_column($preview['lines'], 'source_rows')));
        self::assertSame([['attribute_id' => $size, 'attribute_name' => 'Velikost', 'label' => 'XL']], $preview['attribute_options_to_create']);
        self::assertSame('dodavka.csv', $preview['source']['name']);

        $result = $this->imports->confirm($this->sid, $preview['token'], $this->rights(), $this->userId);
        self::assertStringContainsString('dodavka.csv', $result['document']['description']);
        $values = $this->db->pdo()->prepare('SELECT si.ean, a.code, o.label, v.value_text FROM stock_item_attribute_values v
            JOIN stock_items si ON si.id = v.stock_item_id JOIN stock_attributes a ON a.id = v.attribute_id
            LEFT JOIN stock_attribute_options o ON o.id = v.option_id WHERE v.supplier_id = ? ORDER BY si.ean, a.code');
        $values->execute([$this->sid]);
        self::assertSame([
            [self::EAN_A, 'barva', null, 'černá'], [self::EAN_A, 'velikost', 'M', null],
            [self::EAN_B, 'barva', null, 'černá'], [self::EAN_B, 'velikost', 'XL', null],
        ], $values->fetchAll(\PDO::FETCH_NUM));
    }

    public function testVendorDefaultProfileIsOfferedInSample(): void
    {
        $vendor = $this->client($this->sid, 'Dodavatel profilu');
        $store = $this->container->get(ReceiptImportProfileStore::class);
        $config = ['mapping' => ['ean' => 'EAN', 'quantity' => 'Ks', 'purchase_price' => 'Cena']];
        $old = $store->save($this->sid, null, null, 'Starý', $vendor, true, $config);
        $new = $store->save($this->sid, null, null, 'Nový', $vendor, true, $config);
        self::assertFalse($store->get($this->sid, $old['id'])['is_vendor_default'], 'Výchozí profil dodavatele je jen jeden.');
        self::assertSame($new['id'], $store->defaultForVendor($this->sid, $vendor)['id']);
        $this->assertImportError('profile_version_conflict', fn () => $store->save($this->sid, $new['id'], 99, 'Nový', $vendor, true, $config));
        $this->assertImportError('profile_not_found', fn () => $store->get($this->createSupplier(), $new['id']));
    }

    public function testAppendWaitsForDraftLockAndKeepsConcurrentLineChange(): void
    {
        $first = $this->item($this->sid, 'ZAMEK-1');
        $draft = $this->documents->create($this->sid, [
            'doc_type' => 'receipt', 'warehouse_id' => $this->wh, 'doc_date' => self::DOC_DATE, 'description' => 'Ruční koncept',
            'lines' => [['stock_item_id' => $first, 'qty' => '1', 'unit_cost' => '5']],
        ], $this->userId);
        $preview = $this->preview([['ean' => self::EAN_A, 'quantity' => '2', 'purchase_price' => '20', 'name' => 'Nová']],
            ['document_id' => (int) $draft['id'], 'warehouse_id' => null]);

        $ready = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rcpt-lock-' . bin2hex(random_bytes(4));
        $config = $this->container->get(Config::class);
        $env = getenv() + [
            'RCPT_WORKER_HOST' => (string) $config->get('db.host'),
            'RCPT_WORKER_PORT' => (string) $config->get('db.port', 3306),
            'RCPT_WORKER_DB' => (string) $config->get('db.name'),
            'RCPT_WORKER_USER' => (string) $config->get('db.user'),
            'RCPT_WORKER_PASS' => (string) $config->get('db.pass', ''),
            'RCPT_WORKER_SUPPLIER' => (string) $this->sid,
            'RCPT_WORKER_DOCUMENT' => (string) $draft['id'],
            'RCPT_WORKER_READY' => $ready,
        ];
        $process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/Support/ReceiptImportDraftLockWorker.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        self::assertIsResource($process);
        fclose($pipes[0]);
        unset($pipes[0]);
        try {
            $deadline = microtime(true) + 20;
            while (!is_file($ready) && microtime(true) < $deadline) {
                usleep(50000);
                clearstatcache(true, $ready);
            }
            if (!is_file($ready)) {
                self::fail('Souběžná úprava nezamkla koncept: ' . stream_get_contents($pipes[2]));
            }
            $result = $this->imports->confirm($this->sid, $preview['token'], $this->rights(), $this->userId);
        } finally {
            $stderr = stream_get_contents($pipes[2]);
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            $exit = proc_close($process);
            @unlink($ready);
        }
        self::assertSame(0, $exit, $stderr);
        self::assertSame(['7.000', '2.000'], array_column($result['document']['lines'], 'qty'),
            'Připojení musí počkat na zámek konceptu a zachovat souběžnou změnu řádku.');
    }

    public function testQuantityDecimalsFollowUnitInPreviewAndStoredDraftLinesStayValid(): void
    {
        $unit = 'rb' . bin2hex(random_bytes(3));
        $pdo = $this->db->pdo();
        $pdo->prepare('INSERT INTO units (code, label_cs, label_en, quantity_decimals) VALUES (?, ?, ?, 0)')->execute([$unit, $unit, $unit]);
        try {
            $card = $this->item($this->sid, 'CELE-KUSY');
            $pdo->prepare('UPDATE stock_items SET unit = ?, ean = ? WHERE id = ?')->execute([$unit, self::EAN_A, $card]);
            $preview = $this->preview([
                ['ean' => self::EAN_A, 'quantity' => '1,5', 'purchase_price' => '10'],
                ['ean' => self::EAN_B, 'quantity' => '2.5', 'purchase_price' => '10', 'name' => 'Nová', 'unit' => $unit],
                ['ean' => self::EAN_C, 'quantity' => '2', 'purchase_price' => '10', 'name' => 'Celá', 'unit' => $unit],
            ]);
            self::assertSame([['quantity_decimals'], ['quantity_decimals'], []], array_map(
                static fn (array $l): array => array_column($l['errors'], 'code'), $preview['lines']));
            self::assertSame(['unit' => $unit, 'decimals' => 0], $preview['lines'][0]['errors'][0]['params']);

            // Uložený řádek konceptu s 1,5 vznikl dřív (bez kontroly); připojení platného řádku ho nesmí odmítnout.
            $draft = $this->documents->create($this->sid, [
                'doc_type' => 'receipt', 'warehouse_id' => $this->wh, 'doc_date' => self::DOC_DATE, 'description' => 'Starší koncept',
                'lines' => [['stock_item_id' => $card, 'qty' => '1.5', 'unit_cost' => '5']],
            ], $this->userId);
            $preview = $this->preview([['ean' => self::EAN_A, 'quantity' => '3', 'purchase_price' => '10']],
                ['document_id' => (int) $draft['id'], 'warehouse_id' => null]);
            $result = $this->imports->confirm($this->sid, $preview['token'], $this->rights(), $this->userId);
            self::assertSame(['1.500', '3.000'], array_column($result['document']['lines'], 'qty'));
        } finally {
            $pdo->prepare('DELETE FROM stock_documents WHERE supplier_id = ?')->execute([$this->sid]);
            $pdo->prepare('UPDATE stock_items SET unit = ? WHERE supplier_id = ?')->execute(['ks', $this->sid]);
            $pdo->prepare('DELETE FROM units WHERE code = ?')->execute([$unit]);
        }
    }

    public function testVendorCodeMatchWithDifferentEanIsErrorAndEanIsFilledOnlyWhenFree(): void
    {
        $vendor = $this->client($this->sid, 'Dodavatel kódů');
        $matcher = $this->container->get(PurchaseLineStockMatcher::class);
        $withEan = $this->item($this->sid, 'S-EAN');
        $this->setEan($withEan, self::EAN_A);
        $matcher->remember($this->sid, $vendor, $withEan, 'DOD-1', 'CZK');
        $withoutEan = $this->item($this->sid, 'BEZ-EAN');
        $matcher->remember($this->sid, $vendor, $withoutEan, 'DOD-2', 'CZK');
        $owner = $this->item($this->sid, 'MA-EAN');
        $this->setEan($owner, self::EAN_C);
        $freeEan = $this->item($this->sid, 'VOLNY');
        $matcher->remember($this->sid, $vendor, $freeEan, 'DOD-3', 'CZK');

        $preview = $this->preview([
            ['ean' => self::EAN_B, 'vendor_sku' => 'DOD-1', 'quantity' => '1', 'purchase_price' => '10'],
            ['ean' => self::EAN_C, 'vendor_sku' => 'DOD-2', 'quantity' => '1', 'purchase_price' => '10'],
            ['ean' => '8599000001039', 'vendor_sku' => 'DOD-3', 'quantity' => '1', 'purchase_price' => '10'],
        ], ['vendor_id' => $vendor], ['fill_empty_card_fields' => true]);

        [$mismatch, $taken, $free] = $preview['lines'];
        self::assertSame(['ean_mismatch'], array_column($mismatch['errors'], 'code'));
        self::assertSame([$withEan], array_column($mismatch['errors'][0]['params']['cards'], 'id'));
        self::assertSame(self::EAN_A, $mismatch['errors'][0]['params']['card_ean']);
        self::assertSame([$withoutEan, [], ['ean_not_filled']], [$taken['stock_item']['id'], $taken['card_fill'], array_column($taken['warnings'], 'code')]);
        self::assertSame([$owner], array_column($taken['warnings'][0]['params']['cards'], 'id'));
        self::assertSame([$freeEan, ['ean']], [$free['stock_item']['id'], $free['card_fill']]);
    }

    public function testSameEanWithDifferentUnitsIsNotMerged(): void
    {
        $preview = $this->preview([
            ['ean' => self::EAN_A, 'quantity' => '1', 'purchase_price' => '10', 'name' => 'Ponožky', 'unit' => 'ks'],
            ['ean' => self::EAN_A, 'quantity' => '1', 'purchase_price' => '50', 'name' => 'Ponožky', 'unit' => 'bal'],
            ['ean' => self::EAN_A, 'quantity' => '2', 'purchase_price' => '10', 'unit' => 'KS'],
        ]);
        self::assertCount(2, $preview['lines']);
        self::assertSame([[1, 3], [2]], array_column($preview['lines'], 'source_rows'));
        self::assertSame(['3.000', '1.000'], array_column($preview['lines'], 'quantity'));
        foreach ($preview['lines'] as $line) {
            self::assertContains('unit_conflict', array_column($line['errors'], 'code'));
        }
        self::assertFalse($preview['can_confirm']);
    }

    public function testConcurrentConfirmReturnsConflictInsteadOfServerError(): void
    {
        $preview = $this->preview([['ean' => self::EAN_A, 'quantity' => '1', 'purchase_price' => '10', 'name' => 'Souběh']]);
        $other = Connection::withoutSharedTestConnection(static fn (): Connection => Bootstrap::buildContainer()->get(Connection::class));
        $pdoB = $other->pdo();
        $pdo = $this->db->pdo();
        $timeout = (int) $pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
        $pdoB->beginTransaction();
        try {
            $pdoB->prepare('SELECT id FROM stock_receipt_imports WHERE supplier_id = ? AND token = ? FOR UPDATE')->execute([$this->sid, $preview['token']]);
            $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
            $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/stock/receipt-import/confirm')
                ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->sid)
                ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
                ->withParsedBody(['token' => $preview['token']]);
            $response = $this->container->get(ReceiptImportAction::class)->confirm($request, new Response());
        } finally {
            $pdo->exec('SET SESSION innodb_lock_wait_timeout = ' . $timeout);
            $pdoB->rollBack();
            $other->close();
        }
        self::assertSame(409, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('stock.receipt_import.concurrent_request', json_decode((string) $response->getBody(), true)['error']['code']);
    }

    public function testLineValueIsRoundedLikeTheDocument(): void
    {
        $preview = $this->preview([['ean' => self::EAN_A, 'quantity' => '3', 'purchase_price' => '0,335', 'name' => 'Drobnost']]);
        self::assertSame(['1.01', '1.01'], [$preview['lines'][0]['value'], $preview['total_value']]);
        $result = $this->imports->confirm($this->sid, $preview['token'], $this->rights(), $this->userId);
        self::assertSame('1.01', $result['document']['lines'][0]['value_total']);
    }

    public function testAppendIsAllowedOnlyToManualDraftAndTrackedCardsWarn(): void
    {
        $card = $this->item($this->sid, 'SARZE');
        $this->setEan($card, self::EAN_A);
        $this->db->pdo()->prepare("UPDATE stock_items SET tracking_mode = 'lot' WHERE id = ?")->execute([$card]);
        $draft = $this->documents->create($this->sid, [
            'doc_type' => 'receipt', 'warehouse_id' => $this->wh, 'doc_date' => self::DOC_DATE, 'description' => 'Z faktury',
            'lines' => [['stock_item_id' => $this->item($this->sid, 'JINA'), 'qty' => '1', 'unit_cost' => '5']],
        ], $this->userId);
        $this->db->pdo()->prepare("UPDATE stock_documents SET origin = 'purchase_invoice' WHERE id = ?")->execute([(int) $draft['id']]);
        $rows = [['ean' => self::EAN_A, 'quantity' => '1', 'purchase_price' => '10']];

        $this->assertImportError('document_not_manual', fn () => $this->preview($rows, ['document_id' => (int) $draft['id'], 'warehouse_id' => null]));
        $preview = $this->preview($rows);
        self::assertSame(['tracking_required'], array_column($preview['lines'][0]['warnings'], 'code'));
        self::assertSame('lot', $preview['lines'][0]['warnings'][0]['params']['tracking_mode']);
        self::assertTrue($preview['can_confirm'], 'Šarže se doplní v konceptu, náhled je jen upozorní.');
    }

    public function testConfirmDropsInputRowsAndOldAppliedImportsAreDeleted(): void
    {
        $preview = $this->preview([['ean' => self::EAN_A, 'quantity' => '1', 'purchase_price' => '10', 'name' => 'Úklid']]);
        $this->imports->confirm($this->sid, $preview['token'], $this->rights(), $this->userId);
        self::assertSame('{}', $this->row('SELECT input_json FROM stock_receipt_imports WHERE supplier_id = ? AND token = ?', [$this->sid, $preview['token']])['input_json']);

        $insert = $this->db->pdo()->prepare("INSERT INTO stock_receipt_imports (supplier_id, token, status, input_json, plan_hash, result_json, created_at, applied_at)
            VALUES (?, ?, 'applied', '{}', ?, '{}', NOW() - INTERVAL ? DAY, NOW() - INTERVAL ? DAY)");
        foreach (['old' => 91, 'recent' => 89] as $label => $days) {
            $insert->execute([$this->sid, str_pad($label, 64, '0'), str_repeat('0', 64), $days, $days]);
        }
        $this->preview([['ean' => self::EAN_B, 'quantity' => '1', 'purchase_price' => '10', 'name' => 'Další']]);
        $tokens = $this->db->pdo()->prepare("SELECT token FROM stock_receipt_imports WHERE supplier_id = ? AND status = 'applied' ORDER BY token");
        $tokens->execute([$this->sid]);
        self::assertSame([$preview['token'], str_pad('recent', 64, '0')], array_values(array_diff($tokens->fetchAll(\PDO::FETCH_COLUMN), [])));
    }

    public function testZeroPurchasePriceWarns(): void
    {
        $preview = $this->preview([['ean' => self::EAN_A, 'quantity' => '1', 'purchase_price' => '0', 'name' => 'Vzorek zdarma']]);
        self::assertSame(['zero_cost'], array_column($preview['lines'][0]['warnings'], 'code'));
        self::assertTrue($preview['can_confirm']);
    }

    public function testPreviewRejectsUnknownOrAmbiguousOptions(): void
    {
        $body = [
            'warehouse_id' => $this->wh,
            'rows' => [['ean' => self::EAN_A, 'quantity' => 1, 'purchase_price' => 10, 'name' => 'Triko']],
        ];
        foreach ([null, 'ano', ['unknown' => true], ['create_missing_manufacturers' => 'true']] as $invalid) {
            $this->assertImportError('options_invalid', fn () => $this->imports->preview(
                $this->sid, $body + ['options' => $invalid], $this->rights(), $this->userId,
            ));
        }
        $this->assertImportError('request_invalid', fn () => $this->imports->preview($this->sid, $body + [
            'options' => ['create_missing_manufacturers' => true],
            'config' => ['options' => ['create_missing_manufacturers' => false]],
        ], $this->rights(), $this->userId));
        $this->assertImportError('request_invalid', fn () => $this->imports->preview(
            $this->sid, $body + ['unknown' => true], $this->rights(), $this->userId,
        ));
    }

    public function testVariantsOfOneModelShareOneMasterWithNewManufacturerAndVatPercent(): void
    {
        $attributes = $this->container->get(StockAttributeRepository::class);
        $size = $attributes->insert($this->sid, ['code' => 'velikost', 'name' => 'Velikost', 'data_type' => 'enum']);
        $attributes->insertOption($this->sid, $size, ['code' => 's', 'label' => 'S']);
        $rows = [
            ['ean' => self::EAN_A, 'quantity' => '2', 'purchase_price' => '300', 'name' => 'Mikina Alfa S', 'model_code' => 'ALFA-01',
                'manufacturer_name' => 'Nová Značka', 'vat_rate' => '21', 'attribute_values' => [$size => 'S']],
            ['ean' => self::EAN_B, 'quantity' => '1', 'purchase_price' => '300', 'name' => 'Mikina Alfa M', 'model_code' => 'ALFA-01',
                'manufacturer_name' => 'Nová Značka', 'vat_rate' => '21', 'attribute_values' => [$size => 'M']],
        ];
        $options = ['create_missing_manufacturers' => true, 'create_missing_attribute_options' => true];
        $body = ['warehouse_id' => $this->wh, 'doc_date' => self::DOC_DATE, 'rows' => $rows, 'options' => $options];
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/v1/stock/receipt-import/preview')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->sid)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withParsedBody($body);
        $response = $this->container->get(ReceiptImportAction::class)->preview($request, new Response());
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $preview = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $nested = $this->preview($rows, [], $options);
        self::assertSame($nested['lines'], $preview['lines']);
        $restricted = $this->imports->preview($this->sid, $body, new ReceiptImportRights(true, false), $this->userId);
        self::assertFalse($restricted['can_confirm']);
        self::assertContains('manufacturer_create_forbidden', array_column($restricted['lines'][0]['errors'], 'code'));
        self::assertTrue($preview['can_confirm'], json_encode($preview['lines'], JSON_UNESCAPED_UNICODE));
        self::assertSame(['ALFA-01'], $preview['masters_to_create']);
        self::assertSame(['Nová Značka'], $preview['manufacturers_to_create']);
        self::assertSame([['attribute_id' => $size, 'attribute_name' => 'Velikost', 'label' => 'M']], $preview['attribute_options_to_create']);
        self::assertSame(0, (int) $this->row('SELECT COUNT(*) AS c FROM product_masters WHERE supplier_id = ?', [$this->sid])['c'], 'Náhled nic nezapíše.');
        self::assertSame(0, (int) $this->row('SELECT COUNT(*) AS c FROM manufacturers WHERE supplier_id = ?', [$this->sid])['c']);

        $result = $this->imports->confirm($this->sid, $preview['token'], $this->rights(), $this->userId);
        self::assertCount(1, $result['created_masters']);
        self::assertSame('ALFA-01', $result['created_masters'][0]['model_code']);
        self::assertSame(['Nová Značka'], array_column($result['created_manufacturers'], 'name'));
        $masterId = $result['created_masters'][0]['id'];
        $variants = $this->db->pdo()->prepare('SELECT si.ean, v.master_id, o.label, vr.rate_percent, m.name AS manufacturer
            FROM stock_items si JOIN product_variants v ON v.stock_item_id = si.id AND v.supplier_id = si.supplier_id
            LEFT JOIN stock_item_attribute_values av ON av.stock_item_id = si.id AND av.attribute_id = ?
            LEFT JOIN stock_attribute_options o ON o.id = av.option_id
            LEFT JOIN vat_rates vr ON vr.id = si.vat_rate_id LEFT JOIN manufacturers m ON m.id = si.manufacturer_id
            WHERE si.supplier_id = ? ORDER BY si.ean');
        $variants->execute([$size, $this->sid]);
        self::assertSame([
            [self::EAN_A, $masterId, 'S', '21.00', 'Nová Značka'],
            [self::EAN_B, $masterId, 'M', '21.00', 'Nová Značka'],
        ], array_map(static fn (array $r): array => [$r[0], (int) $r[1], $r[2], $r[3], $r[4]], $variants->fetchAll(\PDO::FETCH_NUM)));
        self::assertSame(1, (int) $this->row('SELECT COUNT(*) AS c FROM product_masters WHERE supplier_id = ?', [$this->sid])['c']);
        self::assertSame('Nová Značka', $this->row(
            'SELECT m.name FROM product_masters pm JOIN manufacturers m ON m.id = pm.manufacturer_id AND m.supplier_id = pm.supplier_id
              WHERE pm.supplier_id = ? AND pm.id = ?', [$this->sid, $masterId])['name'] ?? null, 'Hlavní produkt převezme výrobce z řádku.');
        self::assertSame([$size], array_map('intval', array_column(
            $this->db->pdo()->query('SELECT attribute_id FROM product_master_axes WHERE master_id = ' . $masterId)->fetchAll(\PDO::FETCH_ASSOC), 'attribute_id')));
    }

    public function testTwoRowsOfOneModelWithoutVariantParametersMatchPreviewAndConfirm(): void
    {
        $rows = [
            ['ean' => self::EAN_A, 'quantity' => '2', 'purchase_price' => '300', 'name' => 'Mikina Beta S', 'model_code' => 'BETA-01'],
            ['ean' => self::EAN_B, 'quantity' => '1', 'purchase_price' => '300', 'name' => 'Mikina Beta M', 'model_code' => 'BETA-01'],
        ];
        $preview = $this->preview($rows, [], []);
        self::assertTrue($preview['can_confirm'], json_encode($preview['lines'], JSON_UNESCAPED_UNICODE));
        self::assertSame(['BETA-01'], $preview['masters_to_create']);
        $result = $this->imports->confirm($this->sid, $preview['token'], $this->rights(), $this->userId);
        self::assertCount(2, $result['created_items'], 'Náhled slíbil obě karty, potvrzení je musí založit.');
        self::assertCount(1, $result['created_masters']);
    }

    public function testPreviewRefusesArchivedManufacturerAndVatRateOutsideValidityLikeTheWriter(): void
    {
        $this->db->pdo()->prepare("INSERT INTO manufacturers (supplier_id, code, name, archived) VALUES (?, 'stara', 'Stará Značka', 1)")->execute([$this->sid]);
        $preview = $this->preview([
            ['ean' => self::EAN_A, 'quantity' => '1', 'purchase_price' => '10', 'name' => 'A', 'manufacturer_name' => 'stará značka'],
            ['ean' => self::EAN_B, 'quantity' => '1', 'purchase_price' => '10', 'name' => 'B', 'vat_rate' => '15'],
        ], [], ['create_missing_manufacturers' => true]);
        self::assertSame([['manufacturer_archived'], ['vat_rate_outside_validity']], array_map(
            static fn (array $l): array => array_column($l['errors'], 'code'), $preview['lines']));
        self::assertSame([], $preview['manufacturers_to_create']);
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @param array<string,mixed> $header
     * @param array<string,bool> $options
     * @return array<string,mixed>
     */
    private function preview(array $rows, array $header = [], array $options = [], ?ReceiptImportRights $rights = null): array
    {
        $body = array_filter($header + ['warehouse_id' => $this->wh, 'doc_date' => self::DOC_DATE], static fn ($v): bool => $v !== null)
            + ['rows' => $rows, 'config' => ['options' => $options]];
        return $this->imports->preview($this->sid, $body, $rights ?? $this->rights(), $this->userId);
    }

    private function rights(): ReceiptImportRights
    {
        return new ReceiptImportRights(true, true);
    }

    private function setEan(int $itemId, string $ean): void
    {
        $this->db->pdo()->prepare('UPDATE stock_items SET ean = ? WHERE id = ?')->execute([$ean, $itemId]);
    }

    /** @return array<string,mixed> */
    private function row(string $sql, array $params): array
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
    }

    private function assertImportError(string $code, callable $fn): void
    {
        try {
            $fn();
            self::fail('Očekávána chyba ' . $code);
        } catch (ReceiptImportException $e) {
            self::assertSame($code, $e->errorCode, $e->getMessage());
        }
    }
}
