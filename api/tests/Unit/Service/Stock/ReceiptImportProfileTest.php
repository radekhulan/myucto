<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Stock;

use MyInvoice\Service\Stock\ReceiptImport\ReceiptImportException;
use MyInvoice\Service\Stock\ReceiptImport\ReceiptImportPlanner;
use MyInvoice\Service\Stock\ReceiptImport\ReceiptImportProfile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReceiptImportProfileTest extends TestCase
{
    public function testNormalizeFillsDefaultsAndDropsEmptyMapping(): void
    {
        $profile = ReceiptImportProfile::normalize([
            'mapping' => ['quantity' => ' Ks ', 'ean' => 'EAN', 'purchase_price' => 'Cena', 'note' => ''],
            'attributes' => [['attribute_id' => 9, 'header' => 'Barva'], ['attribute_id' => 3, 'header' => 'Velikost']],
            'options' => ['create_missing_manufacturers' => true],
        ]);
        self::assertSame(['ean' => 'EAN', 'purchase_price' => 'Cena', 'quantity' => 'Ks'], $profile['mapping']);
        self::assertSame([3, 9], array_column($profile['attributes'], 'attribute_id'));
        self::assertSame(['encoding' => 'UTF-8', 'delimiter' => ';', 'sheet' => 0], $profile['reader']);
        self::assertTrue($profile['options']['create_missing_manufacturers']);
        self::assertFalse($profile['options']['fill_empty_card_fields']);
    }

    /** @return iterable<string,array{0:array<string,mixed>,1:string}> */
    public static function invalidProfiles(): iterable
    {
        yield 'chybí povinné pole' => [['mapping' => ['ean' => 'EAN', 'quantity' => 'Ks']], 'mapping_required'];
        yield 'neznámé pole mapování' => [['mapping' => ['ean' => 'EAN', 'price' => 'X']], 'mapping_invalid'];
        yield 'neznámý klíč profilu' => [['mapping' => [], 'identity' => 'sku'], 'profile_unknown_field'];
        yield 'parametr dvakrát' => [['mapping' => ['ean' => 'E', 'quantity' => 'Q', 'purchase_price' => 'P'],
            'attributes' => [['attribute_id' => 1, 'header' => 'A'], ['attribute_id' => 1, 'header' => 'B']]], 'mapping_invalid'];
        yield 'volba není bool' => [['mapping' => ['ean' => 'E', 'quantity' => 'Q', 'purchase_price' => 'P'],
            'options' => ['fill_empty_card_fields' => 'ano']], 'options_invalid'];
        yield 'neplatný oddělovač' => [['mapping' => ['ean' => 'E', 'quantity' => 'Q', 'purchase_price' => 'P'],
            'reader' => ['delimiter' => '#']], 'reader_invalid'];
    }

    /** @param array<string,mixed> $input */
    #[DataProvider('invalidProfiles')]
    public function testInvalidProfileIsRejectedWithCode(array $input, string $code): void
    {
        try {
            ReceiptImportProfile::normalize($input);
            self::fail('Očekávána chyba ' . $code);
        } catch (ReceiptImportException $e) {
            self::assertSame([$code, 422], [$e->errorCode, $e->httpStatus]);
        }
    }

    public function testSuggestMapsCzechAndEnglishHeaders(): void
    {
        $czech = ReceiptImportProfile::suggest([
            'EAN', 'Množství', 'MJ', 'Nákupní cena CZK', 'Prodejní cena bez DPH', 'DPH %', 'Kód výrobce', 'Značka',
            'Název zboží', 'Velikost', 'Barva', 'Popis materiálu',
        ], [['id' => 4, 'name' => 'Velikost', 'code' => 'velikost'], ['id' => 7, 'name' => 'Color', 'code' => 'color']]);
        self::assertSame([
            'ean' => 'EAN', 'manufacturer_name' => 'Značka', 'model_code' => 'Kód výrobce', 'name' => 'Název zboží',
            'note' => 'Popis materiálu', 'purchase_price' => 'Nákupní cena CZK', 'quantity' => 'Množství',
            'sale_price' => 'Prodejní cena bez DPH', 'unit' => 'MJ', 'vat_rate' => 'DPH %',
        ], $czech['mapping']);
        self::assertSame([['attribute_id' => 4, 'header' => 'Velikost'], ['attribute_id' => 7, 'header' => 'Barva']], $czech['attributes']);

        $english = ReceiptImportProfile::suggest(['Barcode', 'Qty', 'Unit cost', 'Retail price', 'VAT rate', 'Brand', 'Product name', 'Style']);
        self::assertSame([
            'ean' => 'Barcode', 'manufacturer_name' => 'Brand', 'model_code' => 'Style', 'name' => 'Product name',
            'purchase_price' => 'Unit cost', 'quantity' => 'Qty', 'sale_price' => 'Retail price', 'vat_rate' => 'VAT rate',
        ], $english['mapping']);
    }

    public function testSuggestPrefersExactHeaderAndUsesEachColumnOnce(): void
    {
        $suggestion = ReceiptImportProfile::suggest(['Cena bez DPH', 'Prodejní cena bez DPH', 'Kód', 'Počet ks']);
        self::assertSame(['purchase_price' => 'Cena bez DPH', 'quantity' => 'Počet ks', 'sale_price' => 'Prodejní cena bez DPH', 'sku' => 'Kód'],
            $suggestion['mapping']);
    }

    public function testMapRowAndJsonRowsProduceSameValues(): void
    {
        $profile = ReceiptImportProfile::normalize([
            'mapping' => ['ean' => 'EAN', 'quantity' => 'Ks', 'purchase_price' => 'Cena', 'name' => 'Název'],
            'attributes' => [['attribute_id' => 5, 'header' => 'Velikost']],
        ]);
        $indexes = ReceiptImportProfile::headerIndexes(['EAN', 'Ks', 'Cena', 'Název', 'Velikost', '']);
        ReceiptImportProfile::assertHeaders($profile, $indexes);
        $fromFile = ReceiptImportProfile::mapRow($profile, $indexes, ['8599000001008', ' 2 ', '10,5', 'Triko', 'M', 'x']);
        $fromJson = ReceiptImportProfile::normalizeJsonRows([
            ['ean' => '8599000001008', 'quantity' => 2, 'purchase_price' => '10,5', 'name' => 'Triko', 'attribute_values' => ['5' => 'M']],
        ])[0];
        ksort($fromFile);
        ksort($fromJson);
        self::assertSame($fromFile, $fromJson);
        self::assertSame([], ReceiptImportProfile::mapRow($profile, $indexes, ['', '', '', '', '', '']));
    }

    public function testMissingAndDuplicateHeadersAreRejected(): void
    {
        $profile = ReceiptImportProfile::normalize(['mapping' => ['ean' => 'EAN', 'quantity' => 'Ks', 'purchase_price' => 'Cena']]);
        foreach ([[['EAN', 'Ks'], 'missing_header'], [['EAN', 'Ks', 'EAN'], 'duplicate_header']] as [$header, $code]) {
            try {
                ReceiptImportProfile::assertHeaders($profile, ReceiptImportProfile::headerIndexes($header));
                self::fail('Očekávána chyba ' . $code);
            } catch (ReceiptImportException $e) {
                self::assertSame($code, $e->errorCode);
            }
        }
    }

    public function testEanFromSpreadsheetCell(): void
    {
        self::assertSame('8599000001008', ReceiptImportPlanner::eanFromCell('8599000001008.0'));
        self::assertSame('8599000001008', ReceiptImportPlanner::eanFromCell(' 8599 0000 01008 '));
        self::assertNull(ReceiptImportPlanner::eanFromCell('8,599E+12'));
        self::assertNull(ReceiptImportPlanner::eanFromCell('8599000001009'), 'Chybná kontrolní číslice.');
    }
}
