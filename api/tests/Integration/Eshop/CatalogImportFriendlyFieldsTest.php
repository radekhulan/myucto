<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Eshop;

use MyInvoice\Repository\CatalogJobItemRepository;
use MyInvoice\Service\Eshop\EshopException;
use MyInvoice\Service\Eshop\Import\CatalogImportProfile;
use MyInvoice\Service\Eshop\Import\CatalogImportService;
use MyInvoice\Service\Eshop\Import\CatalogImportSourceStore;
use MyInvoice\Service\Eshop\Import\CatalogImportWorker;
use MyInvoice\Service\Eshop\Import\CatalogImportWriter;
use MyInvoice\Tests\Integration\Stock\StockTestCase;
use Slim\Psr7\UploadedFile;

/**
 * Pole Importu zboží zadaná lidsky: EAN jako identita, sazba DPH v procentech, výrobce názvem,
 * kód modelu a parametry jednotlivými sloupci. Zápis přes writer (cesta příjmu dodávky)
 * i celý náhled a aplikace importu. Data jsou syntetická.
 */
final class CatalogImportFriendlyFieldsTest extends StockTestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        parent::tearDown();
    }

    /** @return array{size:int, color:int, material:int, black:int, s:int} */
    private function clothingAttributes(int $supplierId): array
    {
        $pdo = $this->db->pdo();
        $attribute = function (string $code, string $name, string $type) use ($pdo, $supplierId): int {
            $pdo->prepare('INSERT INTO stock_attributes (supplier_id, code, name, data_type) VALUES (?, ?, ?, ?)')
                ->execute([$supplierId, $code, $name, $type]);
            return (int) $pdo->lastInsertId();
        };
        $option = function (int $attributeId, string $code, string $label) use ($pdo, $supplierId): int {
            $pdo->prepare('INSERT INTO stock_attribute_options (supplier_id, attribute_id, code, label) VALUES (?, ?, ?, ?)')
                ->execute([$supplierId, $attributeId, $code, $label]);
            return (int) $pdo->lastInsertId();
        };
        $size = $attribute('VELIKOST', 'Velikost', 'enum');
        $color = $attribute('BARVA', 'Barva', 'enum');
        $material = $attribute('MATERIAL', 'Materiál', 'text');
        return ['size' => $size, 'color' => $color, 'material' => $material,
            's' => $option($size, 'S', 'S'), 'black' => $option($color, 'CERNA', 'černá')];
    }

    private function writer(): CatalogImportWriter
    {
        return $this->container->get(CatalogImportWriter::class);
    }

    private function vatRateId(string $code): int
    {
        $stmt = $this->db->pdo()->prepare('SELECT id FROM vat_rates WHERE code = ?');
        $stmt->execute([$code]);
        return (int) $stmt->fetchColumn();
    }

    private function writeError(callable $write): EshopException
    {
        try {
            $write();
        } catch (EshopException $e) {
            return $e;
        }
        self::fail('Zápis měl skončit chybou řádku.');
    }

    public function testWriterCreatesClothingVariantsFromFriendlyValues(): void
    {
        $sid = $this->createSupplier();
        $a = $this->clothingAttributes($sid);
        $profile = CatalogImportProfile::normalize([
            'identity' => 'ean', 'mode' => 'upsert',
            'mapping' => ['ean' => 'EAN', 'name' => 'Název', 'vat_rate' => 'DPH', 'manufacturer_name' => 'Značka', 'model_code' => 'Model',
                'attr:' . $a['size'] => 'Velikost', 'attr:' . $a['color'] => 'Barva', 'attr:' . $a['material'] => 'Materiál'],
            'create_missing_manufacturers' => true,
            'create_missing_attribute_options' => true,
            'variant_attributes' => [$a['size'], $a['color']],
        ]);
        $row = static fn (string $ean, string $size): array => ['ean' => $ean, 'name' => 'Tričko Basic ' . $size, 'vat_rate' => '12 %',
            'manufacturer_name' => 'Fiktivní Móda', 'model_code' => 'TRI-BASIC',
            'attribute_values' => [$a['size'] => $size, $a['color'] => 'ČERNÁ', $a['material'] => '100% bavlna']];

        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        $first = $this->writer()->write($sid, $profile, $row('8590000000017', 's'), null, null);
        $second = $this->writer()->write($sid, $profile, $row('8590000000024', 'L'), null, null);
        $pdo->commit();

        self::assertSame('8590000000017', $first['sku'], 'Bez SKU dostane nová karta EAN i jako SKU.');
        self::assertSame($this->vatRateId('CZ-12'), $first['vat_rate_id']);
        self::assertSame('12.00', $first['vat_rate']);
        self::assertSame(['Fiktivní Móda'], $first['import_created']['manufacturers']);
        self::assertSame(['TRI-BASIC'], $first['import_created']['masters']);
        self::assertArrayNotHasKey('manufacturers', $second['import_created']);
        self::assertSame([['attribute_id' => $a['size'], 'attribute_name' => 'Velikost', 'label' => 'L']], $second['import_created']['attribute_options']);
        self::assertSame($first['manufacturer_id'], $second['manufacturer_id']);
        self::assertSame($first['master_id'], $second['master_id']);
        self::assertSame('Tričko Basic s', $first['master_name']);

        $variants = $this->db->pdo()->prepare('SELECT stock_item_id, attribute_id, option_id FROM product_variant_options WHERE supplier_id = ? AND master_id = ? ORDER BY stock_item_id, display_order');
        $variants->execute([$sid, $first['master_id']]);
        $options = $variants->fetchAll(\PDO::FETCH_ASSOC);
        self::assertCount(4, $options);
        self::assertSame([$a['s'], $a['black']], array_map('intval', array_column(array_slice($options, 0, 2), 'option_id')),
            'Velikost „s" a barva „ČERNÁ" se spárují na volby S a černá bez ohledu na velikost písmen.');
        $material = array_values(array_filter($second['attributes'], static fn (array $row): bool => $row['attribute_id'] === $a['material']));
        self::assertSame('100% bavlna', $material[0]['value_text']);
        $axes = $this->db->pdo()->prepare('SELECT attribute_id FROM product_master_axes WHERE supplier_id = ? AND master_id = ? ORDER BY display_order');
        $axes->execute([$sid, $first['master_id']]);
        self::assertSame([$a['size'], $a['color']], array_map('intval', $axes->fetchAll(\PDO::FETCH_COLUMN)));

        // Opakovaný zápis stejného řádku nic nemění ani nezakládá.
        $pdo->beginTransaction();
        $repeat = $this->writer()->write($sid, $profile, $row('8590000000017', 's'), $first['id'], $first['row_version'] ?? null);
        $pdo->rollBack();
        self::assertArrayNotHasKey('import_created', $repeat);
        self::assertSame($this->writer()->comparable($first), $this->writer()->comparable($repeat));
    }

    public function testUnknownManufacturerOptionAndVatRateAreRowErrorsWithDetails(): void
    {
        $sid = $this->createSupplier();
        $a = $this->clothingAttributes($sid);
        $profile = CatalogImportProfile::normalize(['identity' => 'sku', 'mapping' => ['sku' => 'sku', 'name' => 'name', 'manufacturer_name' => 'm',
            'vat_rate' => 'v', 'attr:' . $a['size'] => 's']]);
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();

        $manufacturer = $this->writeError(fn () => $this->writer()->write($sid, $profile, ['sku' => 'A', 'name' => 'A', 'manufacturer_name' => 'Neznámá'], null, null));
        self::assertSame('import_manufacturer_not_found', $manufacturer->errorCode);
        self::assertSame(['manufacturer_name' => 'Neznámá'], $manufacturer->details);

        $option = $this->writeError(fn () => $this->writer()->write($sid, $profile, ['sku' => 'A', 'name' => 'A', 'attribute_values' => [$a['size'] => 'XXL']], null, null));
        self::assertSame('import_attribute_option_missing', $option->errorCode);
        self::assertSame(['attribute_id' => $a['size'], 'attribute_name' => 'Velikost', 'value' => 'XXL'], $option->details);

        $vat = $this->writeError(fn () => $this->writer()->write($sid, $profile, ['sku' => 'A', 'name' => 'A', 'vat_rate' => '17'], null, null));
        self::assertSame('import_vat_rate_not_found', $vat->errorCode);
        $conflict = $this->writeError(fn () => $this->writer()->write($sid, $profile, ['sku' => 'A', 'name' => 'A', 'vat_rate' => 21, 'vat_rate_id' => 1], null, null));
        self::assertSame('import_vat_rate_conflict', $conflict->errorCode);

        $written = $this->writer()->write($sid, $profile, ['sku' => 'A', 'name' => 'A', 'vat_rate' => 0], null, null);
        self::assertSame($this->vatRateId('CZ-0'), $written['vat_rate_id'], 'Nulová sazba nesmí trefit přenesenou daňovou povinnost.');
        $pdo->rollBack();

        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM manufacturers WHERE supplier_id = ?');
        $stmt->execute([$sid]);
        self::assertSame(0, (int) $stmt->fetchColumn());
    }

    public function testVatRateOutsideValidityIsRowErrorWithDate(): void
    {
        $sid = $this->createSupplier();
        $profile = CatalogImportProfile::normalize(['identity' => 'sku', 'mapping' => ['sku' => 'sku', 'name' => 'name', 'vat_rate' => 'v'],
            'vat_date' => '2026-03-01']);
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        $vat = $this->writeError(fn () => $this->writer()->write($sid, $profile, ['sku' => 'A', 'name' => 'A', 'vat_rate' => '15'], null, null));
        self::assertSame('import_vat_rate_not_found', $vat->errorCode);
        self::assertStringContainsString('1. 3. 2026', $vat->getMessage());
        self::assertSame(['vat_rate' => '15.00', 'date' => '2026-03-01', 'code' => 'CZ-15', 'valid_from' => '2013-01-01', 'valid_to' => '2023-12-31'], $vat->details);

        // Datum sazby z hodnot řádku (příjem dodávky podle data dokladu) má přednost před profilem.
        $old = $this->writer()->write($sid, $profile, ['sku' => 'B', 'name' => 'B', 'vat_rate' => '15', 'vat_date' => '2020-06-30'], null, null);
        self::assertSame($this->vatRateId('CZ-15'), $old['vat_rate_id']);
        $pdo->rollBack();
    }

    public function testArchivedManufacturerIsRowErrorEvenWithCreateMissing(): void
    {
        $sid = $this->createSupplier();
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO manufacturers (supplier_id, code, name, archived) VALUES (?, 'STARA', 'Stará Značka', 1)")->execute([$sid]);
        $archived = (int) $pdo->lastInsertId();
        $mapping = ['sku' => 'sku', 'name' => 'name', 'manufacturer_name' => 'm'];
        $pdo->beginTransaction();
        foreach ([false, true] as $create) {
            $profile = CatalogImportProfile::normalize(['identity' => 'sku', 'mapping' => $mapping, 'create_missing_manufacturers' => $create]);
            $error = $this->writeError(fn () => $this->writer()->write($sid, $profile, ['sku' => 'A', 'name' => 'A', 'manufacturer_name' => 'stará značka'], null, null));
            self::assertSame('import_manufacturer_archived', $error->errorCode);
            self::assertSame(['manufacturer_name' => 'stará značka', 'manufacturer_id' => $archived], $error->details);
        }
        $pdo->rollBack();
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM manufacturers WHERE supplier_id = ?');
        $stmt->execute([$sid]);
        self::assertSame(1, (int) $stmt->fetchColumn(), 'Archivovaný výrobce nedostane druhého se stejným jménem.');
    }

    public function testClearingVariantAxisValueIsRowError(): void
    {
        $sid = $this->createSupplier();
        $a = $this->clothingAttributes($sid);
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        $card = $this->writer()->write($sid, self::DIRECT_PROFILE, ['sku' => 'TEPL-S', 'name' => 'Tepláky S', 'model_code' => 'TEPL',
            'attribute_values' => [$a['size'] => 'S', $a['color'] => 'černá']], null, null);
        $profile = CatalogImportProfile::normalize(['identity' => 'sku', 'mode' => 'update', 'blank' => 'clear',
            'mapping' => ['sku' => 'SKU', 'attr:' . $a['size'] => 'Velikost', 'attr:' . $a['material'] => 'Materiál']]);
        $values = CatalogImportProfile::map($profile, ['SKU', 'Velikost', 'Materiál'], ['TEPL-S', '', 'bavlna']);
        self::assertSame([$a['size'] => null, $a['material'] => 'bavlna'], $values['attribute_values']);

        $error = $this->writeError(fn () => $this->writer()->write($sid, $profile, $values, $card['id'], $card['row_version']));
        self::assertSame('import_variant_option_missing', $error->errorCode);
        self::assertSame(['attribute_id' => $a['size'], 'attribute_name' => 'Velikost'], $error->details);
        $pdo->rollBack();
    }

    public function testArchivedAttributeValueIsRowError(): void
    {
        $sid = $this->createSupplier();
        $a = $this->clothingAttributes($sid);
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE stock_attributes SET archived = 1 WHERE supplier_id = ? AND id = ?')->execute([$sid, $a['material']]);
        $profile = CatalogImportProfile::normalize(['identity' => 'sku', 'blank' => 'clear',
            'mapping' => ['sku' => 'sku', 'name' => 'name', 'attr:' . $a['material'] => 'm']]);
        $pdo->beginTransaction();
        $error = $this->writeError(fn () => $this->writer()->write($sid, $profile, ['sku' => 'A', 'name' => 'A',
            'attribute_values' => [$a['material'] => 'len']], null, null));
        self::assertSame('import_attribute_archived', $error->errorCode);
        self::assertSame(['attribute_id' => $a['material'], 'attribute_name' => 'Materiál'], $error->details);

        $cleared = $this->writer()->write($sid, $profile, ['sku' => 'A', 'name' => 'A', 'attribute_values' => [$a['material'] => null]], null, null);
        self::assertSame([], $cleared['attributes'], 'Prázdná hodnota archivovaného parametru nic nezapisuje.');
        $pdo->rollBack();
    }

    public function testConcurrentModelCreationIsClearConflict(): void
    {
        $sid = $this->createSupplier();
        $a = $this->clothingAttributes($sid);
        $config = \MyInvoice\Infrastructure\Config\Config::load(dirname(__DIR__, 4));
        $other = new \PDO('mysql:host=' . $config->get('db.host') . ';port=' . $config->get('db.port') . ';dbname=' . $config->get('db.name') . ';charset=utf8mb4',
            (string) $config->get('db.user'), (string) $config->get('db.pass'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        // Snímek transakce vznikne dřív, než souběžný import model založí a potvrdí.
        $pdo->prepare('SELECT COUNT(*) FROM external_entity_map WHERE supplier_id = ?')->execute([$sid]);
        $other->prepare("INSERT INTO product_masters (supplier_id, name) VALUES (?, 'Souběžný')")->execute([$sid]);
        $theirs = (int) $other->lastInsertId();
        $other->prepare("INSERT INTO external_entity_map (supplier_id, source_key, entity_type, external_id, internal_id) VALUES (?, ?, 'product_master', 'SOUBEH', ?)")
            ->execute([$sid, CatalogImportWriter::MODEL_SOURCE_KEY, $theirs]);

        $error = $this->writeError(fn () => $this->writer()->write($sid, self::DIRECT_PROFILE, ['sku' => 'SOUBEH-S', 'name' => 'Souběh S',
            'model_code' => 'SOUBEH', 'attribute_values' => [$a['size'] => 'S', $a['color'] => 'černá']], null, null));
        self::assertSame('import_model_conflict', $error->errorCode);
        self::assertSame(['model_code' => 'SOUBEH'], $error->details);
        self::assertTrue($pdo->inTransaction(), 'Duplicitní klíč transakci neodvolá, volající ji vrátí sám.');
        $pdo->rollBack();

        $stmt = $pdo->prepare('SELECT id FROM product_masters WHERE supplier_id = ?');
        $stmt->execute([$sid]);
        self::assertSame([$theirs], array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN)), 'Zůstane jen hlavní produkt souběžného importu.');
    }

    public function testEanIdentityUpdatesSingleCardAndRejectsAmbiguousEan(): void
    {
        $sid = $this->createSupplier();
        $own = $this->itemsRepo->insert($sid, ['sku' => 'KARTA-1', 'name' => 'Původní', 'ean' => '8590000000031']);
        $first = $this->itemsRepo->insert($sid, ['sku' => 'DUP-1', 'name' => 'První', 'ean' => '8590000000048']);
        $this->itemsRepo->insert($sid, ['sku' => 'DUP-2', 'name' => 'Druhá', 'ean' => '8590000000048']);
        $foreign = $this->createSupplier();
        $this->itemsRepo->insert($foreign, ['sku' => 'CIZI', 'name' => 'Cizí', 'ean' => '8590000000031']);
        $profile = CatalogImportProfile::normalize(['identity' => 'ean', 'mapping' => ['ean' => 'ean', 'name' => 'name']]);

        self::assertSame($own, (int) $this->writer()->identify($sid, $profile, ['ean' => '8590000000031'])['id']);
        $index = $this->writer()->eanIndex($sid, ['8590000000031', '8590000000048', '8590000000055']);
        self::assertSame([], $index['8590000000055']);
        self::assertCount(2, $index['8590000000048']);

        $ambiguous = $this->writeError(fn () => $this->writer()->identify($sid, $profile, ['ean' => '8590000000048'], $index));
        self::assertSame('import_ean_ambiguous', $ambiguous->errorCode);
        self::assertSame([$first, $first + 1], array_column($ambiguous->details['items'], 'id'));
        self::assertSame(['DUP-1', 'DUP-2'], array_column($ambiguous->details['items'], 'sku'));
    }

    private function preview(int $supplierId, string $csv, array $config): array
    {
        $path = tempnam(sys_get_temp_dir(), 'catalog-friendly-');
        $this->files[] = $path;
        file_put_contents($path, $csv);
        $sources = $this->container->get(CatalogImportSourceStore::class);
        $source = $sources->upload($supplierId, new UploadedFile($path, 'dodavka.csv', 'text/csv', strlen($csv)), $this->userId);
        $this->files[] = $sources->path($supplierId, $source['id']);
        $this->container->get(CatalogImportService::class)->preview($supplierId, $source['id'], $config, $this->userId);
        return $this->container->get(CatalogImportWorker::class)->tickKind($supplierId, CatalogImportService::STAGE_KIND);
    }

    private function apply(int $supplierId, int $previewId): array
    {
        $this->container->get(CatalogImportService::class)->apply($supplierId, $previewId, $this->userId);
        return $this->container->get(CatalogImportWorker::class)->tickKind($supplierId, CatalogImportService::APPLY_KIND);
    }

    /** Zkušební zápis jako v náhledu: savepoint se vždy vrátí. */
    private function trialWrite(int $supplierId, array $profile, array $values): array
    {
        $pdo = $this->db->pdo();
        $pdo->exec('SAVEPOINT friendly_trial');
        try {
            return $this->writer()->write($supplierId, $profile, $values, null, null);
        } finally {
            $pdo->exec('ROLLBACK TO SAVEPOINT friendly_trial');
        }
    }

    private const DIRECT_PROFILE = ['identity' => 'sku', 'source_key' => null, 'mode' => 'create', 'mapping' => [], 'blank' => 'preserve',
        'operations' => [], 'create_missing_attribute_options' => true];

    public function testNewModelAxesFromProfileMatchBetweenPreviewAndApply(): void
    {
        $sid = $this->createSupplier();
        $a = $this->clothingAttributes($sid);
        $config = [
            'identity' => 'sku',
            'mapping' => ['sku' => 'SKU', 'name' => 'Název', 'model_code' => 'Model',
                'attr:' . $a['size'] => 'Velikost', 'attr:' . $a['color'] => 'Barva', 'attr:' . $a['material'] => 'Materiál'],
            'create_missing_attribute_options' => true,
        ];
        // První řádek modelu nemá barvu, druhý ano: osy nesmí záviset na tom, který řádek hlavní produkt založí.
        $csv = "SKU;Název;Model;Velikost;Barva;Materiál\n"
            . "MIK-02-S;Mikina S;MIK-02;S;;bavlna\n"
            . "MIK-02-M;Mikina M;MIK-02;M;černá;bavlna\n";

        $preview = $this->preview($sid, $csv, $config);
        $rows = $this->container->get(CatalogJobItemRepository::class)->page($sid, $preview['id'])['items'];
        self::assertSame('import_variant_option_missing', $rows[0]['error_code']);
        self::assertSame($a['color'], $rows[0]['input']['error_details']['attribute_id']);
        self::assertSame(1, $preview['report']['counts']['ready']);

        $applied = $this->apply($sid, $preview['id']);
        self::assertSame(1, $applied['report']['counts']['applied'], json_encode($this->container->get(CatalogJobItemRepository::class)->page($sid, $applied['id'])['items']));
        self::assertSame(0, $applied['report']['counts']['conflict']);
        $axes = $this->db->pdo()->prepare('SELECT a.attribute_id FROM product_master_axes a JOIN product_masters m ON m.id = a.master_id
            WHERE m.supplier_id = ? ORDER BY a.display_order');
        $axes->execute([$sid]);
        self::assertSame([$a['size'], $a['color']], array_map('intval', $axes->fetchAll(\PDO::FETCH_COLUMN)));
    }

    public function testDirectWriterKeepsAxesOfFirstRowForNewModelAcrossTrials(): void
    {
        $sid = $this->createSupplier();
        $a = $this->clothingAttributes($sid);
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        $first = $this->trialWrite($sid, self::DIRECT_PROFILE, ['sku' => 'BUNDA-S', 'name' => 'Bunda S', 'model_code' => 'BUNDA',
            'attribute_values' => [$a['size'] => 'S', $a['color'] => 'černá']]);
        self::assertSame(['BUNDA'], $first['import_created']['masters']);

        // Hlavní produkt ze zkušebního zápisu zmizel, druhý řádek ale musí dostat osy prvního řádku jako při skutečném zápisu.
        $second = $this->writeError(fn () => $this->trialWrite($sid, self::DIRECT_PROFILE, ['sku' => 'BUNDA-M', 'name' => 'Bunda M',
            'model_code' => 'BUNDA', 'attribute_values' => [$a['size'] => 'M']]));
        self::assertSame('import_variant_option_missing', $second->errorCode);
        self::assertSame($a['color'], $second->details['attribute_id']);

        $this->writer()->write($sid, self::DIRECT_PROFILE, ['sku' => 'BUNDA-S', 'name' => 'Bunda S', 'model_code' => 'BUNDA',
            'attribute_values' => [$a['size'] => 'S', $a['color'] => 'černá']], null, null);
        $real = $this->writeError(fn () => $this->writer()->write($sid, self::DIRECT_PROFILE, ['sku' => 'BUNDA-M', 'name' => 'Bunda M',
            'model_code' => 'BUNDA', 'attribute_values' => [$a['size'] => 'M']], null, null));
        self::assertSame('import_variant_option_missing', $real->errorCode);
        $pdo->rollBack();
    }

    private function selects(callable $work): int
    {
        $count = fn (): int => (int) $this->db->pdo()->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(\PDO::FETCH_NUM)[1];
        $before = $count();
        $work();
        return $count() - $before;
    }

    public function testFriendlyFieldsReadCodebooksOncePerBatch(): void
    {
        $sid = $this->createSupplier();
        $a = $this->clothingAttributes($sid);
        $pdo = $this->db->pdo();
        foreach (['M', 'L'] as $label) {
            $pdo->prepare('INSERT INTO stock_attribute_options (supplier_id, attribute_id, code, label) VALUES (?, ?, ?, ?)')->execute([$sid, $a['size'], $label, $label]);
        }
        $pdo->prepare("INSERT INTO manufacturers (supplier_id, code, name) VALUES (?, 'FM', 'Fiktivní Móda')")->execute([$sid]);
        $profile = CatalogImportProfile::normalize([
            'identity' => 'sku',
            'mapping' => ['sku' => 'SKU', 'name' => 'Název', 'vat_rate' => 'DPH', 'manufacturer_name' => 'Značka', 'model_code' => 'Model',
                'attr:' . $a['size'] => 'Velikost', 'attr:' . $a['color'] => 'Barva', 'attr:' . $a['material'] => 'Materiál'],
            'variant_attributes' => [$a['size'], $a['color']],
        ]);
        $row = static fn (string $size): array => ['sku' => 'POLO-' . $size, 'name' => 'Polo ' . $size, 'vat_rate' => '21', 'manufacturer_name' => 'Fiktivní Móda',
            'model_code' => 'POLO', 'attribute_values' => [$a['size'] => $size, $a['color'] => 'černá', $a['material'] => 'bavlna']];
        $pdo->beginTransaction();
        $this->writer()->write($sid, $profile, $row('S'), null, null);
        $pdo->commit();

        $pdo->beginTransaction();
        $this->writer()->resetCache();
        $cold = $this->selects(fn () => $this->trialWrite($sid, $profile, $row('M')));
        $warm = $this->selects(fn () => $this->trialWrite($sid, $profile, $row('L')));
        $pdo->rollBack();
        // Atributy s volbami, výrobce, sazba, hlavní produkt modelu s osami a názvy pro náhled se čtou jen u prvního řádku.
        self::assertLessThanOrEqual($cold - 8, $warm, sprintf('První řádek %d dotazů, další %d.', $cold, $warm));
    }

    public function testLegacyProfilePreviewSkipsDisplayNames(): void
    {
        $sid = $this->createSupplier();
        $this->itemsRepo->insert($sid, ['sku' => 'STARA-1', 'name' => 'Původní']);
        $preview = $this->preview($sid, "SKU;Název\nSTARA-1;Nový název\n", ['identity' => 'sku', 'mapping' => ['sku' => 'SKU', 'name' => 'Název']]);
        $row = $this->container->get(CatalogJobItemRepository::class)->page($sid, $preview['id'])['items'][0];
        self::assertSame('ready', $row['status']);
        foreach (['before', 'after'] as $side) {
            self::assertArrayNotHasKey('manufacturer_name', $row[$side], 'Profil bez nových polí nečte názvy pro náhled.');
            self::assertArrayNotHasKey('vat_rate', $row[$side]);
        }
    }

    public function testClothingDeliveryPreviewApplyAndRepeatWithoutChanges(): void
    {
        $sid = $this->createSupplier();
        $a = $this->clothingAttributes($sid);
        $this->itemsRepo->insert($sid, ['sku' => 'DUP-1', 'name' => 'První', 'ean' => '8590000000093']);
        $this->itemsRepo->insert($sid, ['sku' => 'DUP-2', 'name' => 'Druhá', 'ean' => '8590000000093']);
        $config = [
            'identity' => 'ean',
            'mapping' => ['ean' => 'EAN', 'name' => 'Název', 'vat_rate' => 'DPH', 'manufacturer_name' => 'Výrobce', 'model_code' => 'Model',
                'attr:' . $a['size'] => 'Velikost', 'attr:' . $a['color'] => 'Barva', 'attr:' . $a['material'] => 'Materiál'],
            'create_missing_manufacturers' => true,
            'create_missing_attribute_options' => true,
        ];
        $csv = "EAN;Název;DPH;Výrobce;Model;Velikost;Barva;Materiál\n"
            . "8590000000062;Mikina Komfort S;21 %;Fiktivní Móda;MIK-01;S;černá;bavlna\n"
            . "8590000000079;Mikina Komfort M;21 %;fiktivní móda;MIK-01;M;Cerna;bavlna\n"
            . "8590000000086;Mikina Komfort M modrá;21;Fiktivní Móda;MIK-01;M;Modrá;bavlna\n"
            . "8590000000093;Duplicitní EAN;21;Fiktivní Móda;;;;\n";

        $preview = $this->preview($sid, $csv, $config);
        self::assertSame('completed', $preview['status']);
        self::assertSame(3, $preview['report']['counts']['ready']);
        self::assertSame(1, $preview['report']['counts']['failed']);
        $rows = $this->container->get(CatalogJobItemRepository::class)->page($sid, $preview['id'])['items'];
        self::assertSame(['Fiktivní Móda'], $rows[0]['after']['import_created']['manufacturers']);
        self::assertSame(['MIK-01'], $rows[0]['after']['import_created']['masters']);
        self::assertSame('import_ean_ambiguous', $rows[3]['error_code']);
        self::assertSame(['DUP-1', 'DUP-2'], array_column($rows[3]['input']['error_details']['items'], 'sku'));
        self::assertNull($this->itemsRepo->findBySku($sid, '8590000000062'), 'Náhled nic nezapisuje.');

        $applied = $this->apply($sid, $preview['id']);
        self::assertSame(3, $applied['report']['counts']['applied'], json_encode($this->container->get(CatalogJobItemRepository::class)->page($sid, $applied['id'])['items']));
        self::assertSame(0, $applied['report']['counts']['conflict']);

        $count = fn (string $sql): int => (int) (function () use ($sql, $sid) {
            $stmt = $this->db->pdo()->prepare($sql);
            $stmt->execute([$sid]);
            return $stmt->fetchColumn();
        })();
        self::assertSame(1, $count('SELECT COUNT(*) FROM manufacturers WHERE supplier_id = ?'));
        self::assertSame(1, $count('SELECT COUNT(*) FROM product_masters WHERE supplier_id = ?'));
        self::assertSame(3, $count('SELECT COUNT(*) FROM product_variants WHERE supplier_id = ?'));
        self::assertSame(1, $count("SELECT COUNT(*) FROM stock_attribute_options WHERE supplier_id = ? AND label = 'Modrá'"));
        self::assertSame(1, $count("SELECT COUNT(*) FROM stock_attribute_options WHERE supplier_id = ? AND label = 'M'"));
        self::assertSame(0, $count("SELECT COUNT(*) FROM stock_attribute_options WHERE supplier_id = ? AND label = BINARY 'Cerna'"),
            'Hodnota bez diakritiky se spáruje na existující volbu „černá".');

        $repeat = $this->preview($sid, $csv, $config);
        self::assertSame(3, $repeat['report']['counts']['unchanged']);
        self::assertSame(0, $repeat['report']['counts']['ready']);
    }
}
