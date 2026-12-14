<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock\ReceiptImport;

use MyInvoice\Support\Slugifier;

/**
 * Profil mapování sloupců souboru dodávky na pole příjmu a jeho normalizace.
 *
 * Pole mají stejné názvy jako hodnoty Importu zboží ({@see \MyInvoice\Service\Eshop\Import\CatalogImportProfile}),
 * aby šly nové karty předat writeru katalogu beze změny: `vat_rate` (DPH v %), `manufacturer_name`,
 * `model_code` a `attribute_values` (parametr karty => hodnota). Pole jen pro příjemku jsou
 * `quantity`, `purchase_price` (pořizovací cena za jednotku) a `vendor_sku` (kód dodavatele).
 */
final class ReceiptImportProfile
{
    public const FIELDS = [
        'ean', 'quantity', 'unit', 'purchase_price', 'sale_price', 'vat_rate', 'model_code',
        'manufacturer_name', 'name', 'sku', 'vendor_sku', 'note',
    ];
    public const REQUIRED = ['ean', 'quantity', 'purchase_price'];
    public const OPTIONS = [
        'create_missing_manufacturers', 'create_missing_attribute_options', 'fill_empty_card_fields',
        'remember_vendor_sku', 'update_vendor_offers',
    ];
    public const MAX_ATTRIBUTES = 20;
    public const MAX_ROWS = 5000;

    /**
     * Synonyma hlaviček pro návrh mapování (porovnává se po {@see self::headerKey()}).
     *
     * @var array<string,list<string>>
     */
    private const SYNONYMS = [
        'ean' => ['ean', 'ean13', 'ean 13', 'ean8', 'gtin', 'carovy kod', 'carkovy kod', 'barcode', 'bar code', 'kod ean'],
        'quantity' => ['mnozstvi', 'pocet', 'ks', 'pocet ks', 'pocet kusu', 'qty', 'quantity', 'mnozstvi ks', 'dodane mnozstvi', 'dodano'],
        'unit' => ['mj', 'm j', 'jednotka', 'merna jednotka', 'unit', 'uom'],
        'purchase_price' => ['nakupni cena', 'nakupni cena bez dph', 'cena nakup', 'nakup', 'nakupni', 'cena bez dph', 'cena za ks',
            'cena za kus', 'jednotkova cena', 'purchase price', 'cost', 'unit cost', 'unit price', 'velkoobchodni cena', 'vo cena'],
        'sale_price' => ['prodejni cena', 'prodejni cena bez dph', 'prodej', 'prodejni', 'moc bez dph', 'doporucena cena',
            'doporucena prodejni cena', 'sale price', 'retail price', 'retail', 'price'],
        'vat_rate' => ['dph', 'sazba dph', 'sazba', 'dph sazba', 'vat', 'vat rate', 'tax', 'tax rate'],
        'model_code' => ['kod vyrobce', 'model', 'kod modelu', 'cislo modelu', 'katalogove cislo', 'mpn', 'manufacturer code',
            'style', 'style code', 'article', 'artikl'],
        'manufacturer_name' => ['vyrobce', 'znacka', 'nazev vyrobce', 'brand', 'manufacturer', 'manufacturer name'],
        'name' => ['nazev', 'nazev zbozi', 'nazev produktu', 'zbozi', 'produkt', 'name', 'product name', 'product', 'item name'],
        'sku' => ['sku', 'kod', 'kod zbozi', 'interni kod', 'kod karty', 'item code', 'product code'],
        'vendor_sku' => ['kod dodavatele', 'objednaci kod', 'objednaci cislo', 'vendor code', 'supplier code', 'vendor sku', 'supplier sku'],
        'note' => ['material', 'popis materialu', 'slozeni', 'popis', 'poznamka', 'description', 'composition', 'material description'],
    ];

    /**
     * Synonyma běžných parametrů karty; porovnávají se s názvem a kódem parametru firmy.
     *
     * @var list<list<string>>
     */
    private const ATTRIBUTE_SYNONYMS = [
        ['velikost', 'size', 'vel'],
        ['barva', 'color', 'colour', 'barvy'],
        ['material', 'slozeni', 'composition'],
    ];

    /**
     * @param array<string,mixed> $input
     * @return array{mapping:array<string,string>,attributes:list<array{attribute_id:int,header:string}>,reader:array{encoding:string,delimiter:string,sheet:int},options:array<string,bool>}
     */
    public static function normalize(array $input, bool $requireMapping = true): array
    {
        if (array_diff(array_keys($input), ['mapping', 'attributes', 'reader', 'options']) !== []) {
            throw new ReceiptImportException('profile_unknown_field', 'Profil importu obsahuje neznámé pole.');
        }
        $mapping = $input['mapping'] ?? [];
        if (!is_array($mapping) || array_diff(array_keys($mapping), self::FIELDS) !== []) {
            throw new ReceiptImportException('mapping_invalid', 'Mapování sloupců obsahuje neznámé pole.');
        }
        $clean = [];
        foreach ($mapping as $field => $header) {
            if ($header === null || $header === '') {
                continue;
            }
            if (!is_string($header) || trim($header) === '' || mb_strlen($header) > 200) {
                throw new ReceiptImportException('mapping_invalid', 'Název sloupce v mapování je neplatný.', 422, ['field' => $field]);
            }
            $clean[$field] = trim($header);
        }
        if ($requireMapping) {
            $missing = array_values(array_diff(self::REQUIRED, array_keys($clean)));
            if ($missing !== []) {
                throw new ReceiptImportException('mapping_required', 'Namapujte sloupce EAN, množství a nákupní cena.', 422, ['fields' => $missing]);
            }
        }
        $attributes = $input['attributes'] ?? [];
        if (!is_array($attributes) || !array_is_list($attributes) || count($attributes) > self::MAX_ATTRIBUTES) {
            throw new ReceiptImportException('mapping_invalid', 'Seznam parametrů karty je neplatný.');
        }
        $seen = [];
        $cleanAttributes = [];
        foreach ($attributes as $attribute) {
            $id = is_array($attribute) ? ($attribute['attribute_id'] ?? null) : null;
            $header = is_array($attribute) ? ($attribute['header'] ?? null) : null;
            if (!is_int($id) || $id < 1 || !is_string($header) || trim($header) === '' || mb_strlen($header) > 200 || isset($seen[$id])) {
                throw new ReceiptImportException('mapping_invalid', 'Parametr karty v mapování je neplatný nebo uvedený dvakrát.');
            }
            $seen[$id] = true;
            $cleanAttributes[] = ['attribute_id' => $id, 'header' => trim($header)];
        }
        $reader = $input['reader'] ?? [];
        if (!is_array($reader) || array_diff(array_keys($reader), ['encoding', 'delimiter', 'sheet']) !== []
            || !in_array($reader['encoding'] ?? 'UTF-8', ['UTF-8', 'Windows-1250', 'ISO-8859-2'], true)
            || !in_array($reader['delimiter'] ?? ';', [';', ',', "\t", '|'], true)
            || !is_int($reader['sheet'] ?? 0) || ($reader['sheet'] ?? 0) < 0) {
            throw new ReceiptImportException('reader_invalid', 'Nastavení čtení souboru je neplatné.');
        }
        $options = $input['options'] ?? [];
        if (!is_array($options) || array_diff(array_keys($options), self::OPTIONS) !== []) {
            throw new ReceiptImportException('options_invalid', 'Volby importu obsahují neznámé pole.');
        }
        $cleanOptions = [];
        foreach (self::OPTIONS as $option) {
            $value = $options[$option] ?? false;
            if (!is_bool($value)) {
                throw new ReceiptImportException('options_invalid', 'Volba importu musí být ano/ne.', 422, ['option' => $option]);
            }
            $cleanOptions[$option] = $value;
        }
        ksort($clean);
        usort($cleanAttributes, static fn (array $a, array $b): int => $a['attribute_id'] <=> $b['attribute_id']);
        return [
            'mapping' => $clean,
            'attributes' => $cleanAttributes,
            'reader' => [
                'encoding' => $reader['encoding'] ?? 'UTF-8',
                'delimiter' => $reader['delimiter'] ?? ';',
                'sheet' => $reader['sheet'] ?? 0,
            ],
            'options' => $cleanOptions,
        ];
    }

    /**
     * Index sloupců podle hlavičky; prázdné hlavičky se přeskočí, duplicitní se odmítnou.
     *
     * @param list<string> $header
     * @return array<string,int>
     */
    public static function headerIndexes(array $header): array
    {
        $indexes = [];
        foreach ($header as $index => $label) {
            $label = trim((string) $label);
            if ($label === '') {
                continue;
            }
            if (isset($indexes[$label])) {
                throw new ReceiptImportException('duplicate_header', sprintf('Sloupec „%s" je v hlavičce souboru dvakrát.', $label), 422, ['header' => $label]);
            }
            $indexes[$label] = $index;
        }
        return $indexes;
    }

    /**
     * Ověří, že soubor má všechny namapované sloupce.
     *
     * @param array{mapping:array<string,string>,attributes:list<array{attribute_id:int,header:string}>} $profile
     * @param array<string,int> $indexes
     */
    public static function assertHeaders(array $profile, array $indexes): void
    {
        $headers = array_values($profile['mapping']);
        foreach ($profile['attributes'] as $attribute) {
            $headers[] = $attribute['header'];
        }
        $missing = array_values(array_unique(array_filter($headers, static fn (string $h): bool => !isset($indexes[$h]))));
        if ($missing !== []) {
            throw new ReceiptImportException('missing_header', 'V souboru chybí namapované sloupce: ' . implode(', ', $missing) . '.', 422, ['headers' => $missing]);
        }
    }

    /**
     * Řádek souboru → surové hodnoty polí (texty bez okrajových mezer, prázdné vynechané).
     *
     * @param array{mapping:array<string,string>,attributes:list<array{attribute_id:int,header:string}>} $profile
     * @param array<string,int> $indexes
     * @param list<string> $cells
     * @return array<string,mixed>
     */
    public static function mapRow(array $profile, array $indexes, array $cells): array
    {
        $row = [];
        foreach ($profile['mapping'] as $field => $header) {
            $value = trim((string) ($cells[$indexes[$header]] ?? ''));
            if ($value !== '') {
                $row[$field] = $value;
            }
        }
        $attributes = [];
        foreach ($profile['attributes'] as $attribute) {
            $value = trim((string) ($cells[$indexes[$attribute['header']]] ?? ''));
            if ($value !== '') {
                $attributes[$attribute['attribute_id']] = $value;
            }
        }
        if ($attributes !== []) {
            $row['attribute_values'] = $attributes;
        }
        return $row;
    }

    /**
     * Řádky z JSON (API, MCP) → stejné surové hodnoty jako z mapovaného souboru.
     *
     * @param mixed $rows
     * @return list<array<string,mixed>>
     */
    public static function normalizeJsonRows(mixed $rows): array
    {
        if (!is_array($rows) || !array_is_list($rows) || $rows === []) {
            throw new ReceiptImportException('rows_invalid', 'Pošlete aspoň jeden řádek dodávky.');
        }
        if (count($rows) > self::MAX_ROWS) {
            throw new ReceiptImportException('too_many_rows', sprintf('Dodávka může mít nejvýše %d řádků.', self::MAX_ROWS));
        }
        $out = [];
        foreach ($rows as $index => $row) {
            if (!is_array($row) || ($row !== [] && array_is_list($row))
                || array_diff(array_keys($row), [...self::FIELDS, 'attribute_values']) !== []) {
                throw new ReceiptImportException('rows_invalid', 'Řádek dodávky obsahuje neznámé pole.', 422, ['row' => $index + 1]);
            }
            $clean = [];
            foreach (self::FIELDS as $field) {
                $value = $row[$field] ?? null;
                if ($value === null) {
                    continue;
                }
                if (!is_string($value) && !is_int($value) && !is_float($value)) {
                    throw new ReceiptImportException('rows_invalid', 'Hodnota řádku dodávky musí být text nebo číslo.', 422, ['row' => $index + 1, 'field' => $field]);
                }
                $value = trim(is_float($value) ? rtrim(rtrim(sprintf('%.6F', $value), '0'), '.') : (string) $value);
                if ($value !== '') {
                    $clean[$field] = $value;
                }
            }
            $attributes = $row['attribute_values'] ?? [];
            if (!is_array($attributes) || count($attributes) > self::MAX_ATTRIBUTES) {
                throw new ReceiptImportException('rows_invalid', 'Parametry karty řádku musí být objekt parametr => hodnota.', 422, ['row' => $index + 1]);
            }
            foreach ($attributes as $attributeId => $value) {
                if (!is_int($attributeId) && !(is_string($attributeId) && preg_match('/^[1-9][0-9]{0,18}$/D', $attributeId))) {
                    throw new ReceiptImportException('rows_invalid', 'Parametr karty musí být určený číslem parametru.', 422, ['row' => $index + 1]);
                }
                if ($value === null || $value === '') {
                    continue;
                }
                if (!is_string($value) && !is_int($value) && !is_float($value)) {
                    throw new ReceiptImportException('rows_invalid', 'Hodnota parametru karty musí být text nebo číslo.', 422, ['row' => $index + 1]);
                }
                $clean['attribute_values'][(int) $attributeId] = trim((string) $value);
            }
            $out[] = $clean;
        }
        return $out;
    }

    /**
     * Návrh mapování podle hlaviček souboru (česká i anglická synonyma). Každé pole i sloupec
     * se použije nejvýše jednou; přesná shoda má přednost před výskytem slova v delší hlavičce.
     *
     * @param list<string> $headers
     * @param list<array{id:int,name:string,code:string}> $attributes parametry karet firmy
     * @return array{mapping:array<string,string>,attributes:list<array{attribute_id:int,header:string}>}
     */
    public static function suggest(array $headers, array $attributes = []): array
    {
        $keys = [];
        foreach ($headers as $header) {
            $header = trim((string) $header);
            if ($header !== '') {
                $keys[$header] = self::headerKey($header);
            }
        }
        $candidates = [];
        foreach ($keys as $header => $key) {
            foreach (self::SYNONYMS as $field => $synonyms) {
                foreach ($synonyms as $synonym) {
                    if ($key === $synonym) {
                        $candidates[] = [2000 + strlen($synonym), $field, $header];
                    } elseif (preg_match('/(^| )' . preg_quote($synonym, '/') . '( |$)/', $key) === 1) {
                        $candidates[] = [1000 + strlen($synonym), $field, $header];
                    }
                }
            }
        }
        usort($candidates, static fn (array $a, array $b): int => $b[0] <=> $a[0]);
        $mapping = [];
        $used = [];
        foreach ($candidates as [, $field, $header]) {
            if (isset($mapping[$field]) || isset($used[$header])) {
                continue;
            }
            $mapping[$field] = $header;
            $used[$header] = true;
        }

        $suggestedAttributes = [];
        foreach ($attributes as $attribute) {
            $names = [self::headerKey($attribute['name']), self::headerKey($attribute['code'])];
            foreach (self::ATTRIBUTE_SYNONYMS as $group) {
                if (array_intersect($names, $group) !== []) {
                    $names = [...$names, ...$group];
                }
            }
            foreach ($keys as $header => $key) {
                if (!isset($used[$header]) && in_array($key, $names, true)) {
                    $suggestedAttributes[] = ['attribute_id' => (int) $attribute['id'], 'header' => $header];
                    $used[$header] = true;
                    break;
                }
            }
        }
        // Materiál jako parametr karty má přednost před poznámkou, pokud ho firma vede.
        if (isset($mapping['note']) && in_array($mapping['note'], array_column($suggestedAttributes, 'header'), true)) {
            unset($mapping['note']);
        }
        ksort($mapping);
        return ['mapping' => $mapping, 'attributes' => $suggestedAttributes];
    }

    /** Hlavička pro porovnání: malá písmena bez diakritiky, bez měny, procent a závorek. */
    public static function headerKey(string $header): string
    {
        $value = mb_strtolower(Slugifier::transliterate(trim($header)), 'UTF-8');
        $value = (string) preg_replace('/\([^)]*\)/', ' ', $value);
        $value = (string) preg_replace('/[^a-z0-9]+/', ' ', $value);
        $value = (string) preg_replace('/(^| )(czk|kc|eur|v)(?= |$)/', ' ', $value);
        return trim((string) preg_replace('/\s+/', ' ', $value));
    }
}
