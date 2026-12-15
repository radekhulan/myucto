<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock\ReceiptImport;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Eshop\Import\CatalogImportWriter;
use MyInvoice\Service\Eshop\ManufacturerResolver;

/**
 * Zápis karet z plánu příjmu: nové karty a doplnění prázdných údajů spárovaných karet jdou
 * přes writer Importu zboží ({@see CatalogImportWriter}), aby karta z dodávky vznikla stejně
 * jako z Importu zboží (sazba DPH v procentech k datu příjemky, výrobce názvem, parametry
 * hodnotou, varianty seskupené podle kódu modelu). Volá se uvnitř transakce potvrzení.
 *
 * Stejné hodnoty a profil používá zkušební zápis náhledu ({@see ReceiptImportPlanner}),
 * takže náhled a potvrzení dají stejný výsledek.
 */
final class ReceiptImportCardWriter
{
    public function __construct(
        private readonly Connection $db,
        private readonly CatalogImportWriter $writer,
        private readonly ManufacturerResolver $manufacturers,
    ) {}

    /**
     * @param array<string,mixed> $plan potvrzovaný plán bez chyb
     * @return array{items:array<int,int>,created_items:list<array{id:int,sku:string,name:string}>,
     *     created_manufacturers:list<array{id:int,name:string}>,created_masters:list<array{id:int,model_code:string,name:?string}>,
     *     filled_items:list<int>}
     *         `items` = číslo řádku => karta
     */
    public function write(int $supplierId, array $plan): array
    {
        if (!$this->db->pdo()->inTransaction()) {
            throw new \LogicException('Zápis karet z příjmu dodávky vyžaduje otevřenou transakci.');
        }
        $profile = self::writerProfile($plan);
        $this->writer->resetCache();
        $items = [];
        $created = [];
        $filled = [];
        $manufacturerNames = [];
        $masters = [];
        foreach ($plan['lines'] as $line) {
            $values = self::writerValues($line, $plan['header']['doc_date']);
            if ($line['stock_item'] !== null) {
                $items[$line['line_no']] = (int) $line['stock_item']['id'];
                if ($values === null) {
                    continue;
                }
                $state = $this->writer->write($supplierId, ['mode' => 'update'] + $profile, $values,
                    (int) $line['stock_item']['id'], (int) $line['stock_item']['row_version']);
                $filled[] = (int) $line['stock_item']['id'];
            } else {
                $state = $this->writer->write($supplierId, $profile, $values ?? [], null, null);
                $items[$line['line_no']] = (int) $state['id'];
                $created[] = ['id' => (int) $state['id'], 'sku' => (string) $state['sku'], 'name' => (string) $state['name']];
            }
            foreach ($state['import_created']['manufacturers'] ?? [] as $name) {
                $manufacturerNames[ManufacturerResolver::key((string) $name)] = (string) $name;
            }
            foreach ($state['import_created']['masters'] ?? [] as $code) {
                $masters[(string) $code] = ['id' => (int) $state['master_id'], 'model_code' => (string) $code, 'name' => $state['master_name'] ?? null];
            }
        }
        $manufacturerIds = $manufacturerNames === [] ? [] : $this->manufacturers->findByNames($supplierId, array_values($manufacturerNames));
        $createdManufacturers = [];
        foreach ($manufacturerNames as $key => $name) {
            if (isset($manufacturerIds[$key])) {
                $createdManufacturers[] = ['id' => $manufacturerIds[$key], 'name' => $name];
            }
        }
        return [
            'items' => $items,
            'created_items' => $created,
            'created_manufacturers' => $createdManufacturers,
            'created_masters' => array_values($masters),
            'filled_items' => array_values(array_unique($filled)),
        ];
    }

    /**
     * Profil writeru: identita podle SKU, bez mapování sloupců (hodnoty jsou už pojmenované),
     * zakládání výrobců a voleb parametrů podle voleb a práv, osy variant a datum sazby DPH.
     *
     * @param array<string,mixed> $plan
     * @return array<string,mixed>
     */
    public static function writerProfile(array $plan): array
    {
        return [
            'identity' => 'sku', 'source_key' => null, 'mode' => 'create', 'mapping' => [], 'blank' => 'preserve', 'operations' => [],
            'create_missing_manufacturers' => (bool) ($plan['writer_options']['create_missing_manufacturers'] ?? false),
            'create_missing_attribute_options' => (bool) ($plan['writer_options']['create_missing_attribute_options'] ?? false),
            'variant_attributes' => $plan['writer_options']['variant_attributes'] ?? [],
            'vat_date' => $plan['header']['doc_date'],
        ];
    }

    /**
     * Hodnoty řádku pro writer. Nová karta dostane všechna pole řádku, spárovaná jen pole
     * k doplnění (`card_fill`); spárovaná karta bez doplnění vrátí null. Prodejní cena bez DPH
     * je ve writeru pole `price` (CZK).
     *
     * @param array<string,mixed> $line
     * @return array<string,mixed>|null
     */
    public static function writerValues(array $line, string $vatDate): ?array
    {
        if ($line['stock_item'] !== null) {
            if ($line['card_fill'] === []) {
                return null;
            }
            $values = ['sku' => $line['stock_item']['sku']];
            foreach ($line['card_fill'] as $field) {
                $values[$field] = $line[$field];
            }
        } else {
            $values = array_filter([
                'sku' => $line['sku'],
                'name' => $line['name'],
                'unit' => $line['unit'],
                'ean' => $line['ean'],
                'note' => $line['note'],
                'sale_price' => $line['sale_price'],
                'vat_rate' => $line['vat_rate'],
                'manufacturer_name' => $line['manufacturer_name'],
                'model_code' => $line['model_code'],
            ], static fn (mixed $value): bool => $value !== null);
            if ($line['attribute_values'] !== []) {
                $values['attribute_values'] = array_column($line['attribute_values'], 'value', 'attribute_id');
            }
        }
        if (array_key_exists('sale_price', $values)) {
            $values['price'] = $values['sale_price'];
            unset($values['sale_price']);
        }
        if (isset($values['vat_rate'])) {
            $values['vat_date'] = $vatDate;
        }
        return $values;
    }
}
