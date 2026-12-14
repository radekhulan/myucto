<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Eshop;

use MyInvoice\Service\Eshop\Import\CatalogImportProfile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CatalogImportProfileTest extends TestCase
{
    public function testMappedValuesPreserveIdentifiersAndNormalizeDecimals(): void
    {
        $profile = CatalogImportProfile::normalize(['mapping' => ['sku' => 'Kód', 'min_qty' => 'Minimum', 'is_active' => 'Aktivní']]);
        self::assertSame(['is_active' => true, 'min_qty' => '100.000', 'sku' => '000123'],
            CatalogImportProfile::map($profile, ['Kód', 'Minimum', 'Aktivní'], ['000123', '100,00', 'ano']));
        self::assertSame(
            CatalogImportProfile::map($profile, ['Kód', 'Minimum', 'Aktivní'], ['000123', '100.00', '1']),
            CatalogImportProfile::map($profile, ['Kód', 'Minimum', 'Aktivní'], ['000123', '100', 'true']),
        );
    }

    public function testWeightInKilogramsIsConvertedToGrams(): void
    {
        $profile = CatalogImportProfile::normalize(['mapping' => ['sku' => 'Kód', 'weight_kg' => 'Net Weight']]);
        self::assertSame(['sku' => '000123', 'weight_g' => 1], CatalogImportProfile::map($profile, ['Kód', 'Net Weight'], ['000123', '0,001']));
        self::assertSame(['sku' => 'A', 'weight_g' => 1250], CatalogImportProfile::map($profile, ['Kód', 'Net Weight'], ['A', '1.25']));
        self::assertSame(['sku' => 'A', 'weight_g' => 1], CatalogImportProfile::map($profile, ['Kód', 'Net Weight'], ['A', '0,0005']));
        $this->expectException(\InvalidArgumentException::class);
        CatalogImportProfile::normalize(['mapping' => ['sku' => 'Kód', 'weight_kg' => 'A', 'weight_g' => 'B']]);
    }

    public function testMissingAndBlankFieldsRemainUntouchedUnlessExplicitlyCleared(): void
    {
        $profile = CatalogImportProfile::normalize(['mapping' => ['sku' => 'sku', 'ean' => 'ean', 'note' => 'note'], 'operations' => ['note' => 'preserve', 'categories' => 'clear']]);
        self::assertSame(['sku' => 'A', 'categories' => []], CatalogImportProfile::map($profile, ['sku', 'ean', 'note'], ['A', '', 'ignored']));
        $profile['blank'] = 'clear';
        self::assertSame(['ean' => null, 'sku' => 'A', 'categories' => []], CatalogImportProfile::map($profile, ['sku', 'ean', 'note'], ['A', '', 'ignored']));
    }

    #[DataProvider('invalidValues')]
    public function testInvalidDomainValuesAreRejected(string $field, string $value): void
    {
        $profile = CatalogImportProfile::normalize(['mapping' => ['sku' => 'sku', $field => 'value']]);
        $this->expectException(\InvalidArgumentException::class);
        CatalogImportProfile::map($profile, ['sku', 'value'], ['A', $value]);
    }

    public static function invalidValues(): iterable
    {
        yield ['min_qty', '100000000000'];
        yield ['min_qty', '-1'];
        yield ['min_qty', '1.0001'];
        yield ['is_active', 'maybe'];
        yield ['manufacturer_id', '1.5'];
        yield ['vat_rate_id', '0'];
        yield ['prices', '{}'];
        yield ['categories', '[invalid]'];
        yield ['categories', '[{"id":1}]'];
        yield ['categories', '[{"category_id":0}]'];
        yield ['tag_ids', '[0]'];
        yield ['fees', '[{"amount":"10"}]'];
        yield ['i18n', '[{"locale":"cs","name":""}]'];
        yield ['prices', '[{"currency_code":"CZK","is_manual_override":"false"}]'];
        yield ['item_type', 'service'];
        yield ['ean', str_repeat('1', 21)];
    }

    public function testDuplicateHeaderDoesNotSilentlyChooseOneColumn(): void
    {
        $profile = CatalogImportProfile::normalize(['mapping' => ['sku' => 'sku']]);
        $this->expectException(\InvalidArgumentException::class);
        CatalogImportProfile::map($profile, ['sku', 'sku'], ['A', 'B']);
    }

    public function testExternalIdentityRequiresNamedSource(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CatalogImportProfile::normalize(['identity' => 'external_id', 'mapping' => ['external_id' => 'id']]);
    }

    public function testCategoryCodeCannotBeCombinedWithCategoriesAndCannotBeCleared(): void
    {
        $profile = CatalogImportProfile::normalize(['mapping' => ['sku' => 'Kód', 'category_code' => 'Skupina']]);
        self::assertSame(['category_code' => 'C', 'sku' => 'X'], CatalogImportProfile::map($profile, ['Kód', 'Skupina'], ['X', 'C']));

        $cleared = CatalogImportProfile::normalize(['mapping' => ['sku' => 'Kód', 'category_code' => 'Skupina'], 'blank' => 'clear']);
        try {
            CatalogImportProfile::map($cleared, ['Kód', 'Skupina'], ['X', '']);
            self::fail('Prázdný kód kategorie nesmí vymazat zařazení.');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('import_required_value', $e->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        CatalogImportProfile::normalize(['mapping' => ['sku' => 'Kód', 'category_code' => 'A', 'categories' => 'B']]);
    }

    public function testClothingDeliveryColumnsMapWithoutJson(): void
    {
        $profile = CatalogImportProfile::normalize([
            'identity' => 'ean',
            'mapping' => ['ean' => 'EAN', 'name' => 'Název', 'vat_rate' => 'DPH', 'manufacturer_name' => 'Značka',
                'model_code' => 'Model', 'attr:7' => 'Velikost', 'attr:3' => 'Barva'],
            'create_missing_manufacturers' => true,
            'variant_attributes' => [7, 3],
        ]);
        self::assertSame('ean', $profile['identity']);
        self::assertTrue($profile['create_missing_manufacturers']);
        self::assertFalse($profile['create_missing_attribute_options']);
        self::assertSame([7, 3], $profile['variant_attributes']);
        self::assertNull($profile['vat_date']);

        $header = ['EAN', 'Název', 'DPH', 'Značka', 'Model', 'Velikost', 'Barva'];
        self::assertSame([
            'ean' => '8590000000017',
            'manufacturer_name' => 'Fiktivní Móda',
            'model_code' => 'TRI-01',
            'name' => 'Tričko',
            'vat_rate' => '12.00',
            'attribute_values' => [3 => 'černá', 7 => 'M'],
        ], CatalogImportProfile::map($profile, $header, ['8590000000017', 'Tričko', '12 %', 'Fiktivní Móda', 'TRI-01', 'M', 'černá']));
    }

    public function testEmptyModelCodeKeepsStandaloneCardAndBlankClearRemovesParameterValue(): void
    {
        $profile = CatalogImportProfile::normalize(['mapping' => ['sku' => 'sku', 'model_code' => 'model', 'attr:5' => 'barva'], 'blank' => 'clear']);
        self::assertSame(['sku' => 'A', 'attribute_values' => [5 => null]], CatalogImportProfile::map($profile, ['sku', 'model', 'barva'], ['A', '', '']));
    }

    #[DataProvider('vatPercents')]
    public function testVatPercentAcceptsCommonForms(mixed $input, string $expected): void
    {
        self::assertSame($expected, CatalogImportProfile::vatPercent($input));
    }

    public static function vatPercents(): iterable
    {
        yield ['21', '21.00'];
        yield ['12 %', '12.00'];
        yield ['12%', '12.00'];
        yield ['0', '0.00'];
        yield [21, '21.00'];
        yield [12.5, '12.50'];
        yield ['10,5', '10.50'];
    }

    #[DataProvider('invalidVatPercents')]
    public function testVatPercentRejectsNonPercentValues(mixed $input): void
    {
        $this->expectExceptionMessage('import_vat_rate_invalid');
        CatalogImportProfile::vatPercent($input);
    }

    public static function invalidVatPercents(): iterable
    {
        yield ['0.21x'];
        yield ['-21'];
        yield ['100'];
        yield ['DPH'];
        yield [null];
    }

    #[DataProvider('invalidNewProfiles')]
    public function testInvalidCombinationsOfNewFieldsAreRejected(array $input): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CatalogImportProfile::normalize($input);
    }

    public static function invalidNewProfiles(): iterable
    {
        yield 'sazba v procentech i ID' => [['mapping' => ['sku' => 'a', 'vat_rate' => 'b', 'vat_rate_id' => 'c']]];
        yield 'výrobce názvem i kódem' => [['mapping' => ['sku' => 'a', 'manufacturer_name' => 'b', 'manufacturer_code' => 'c']]];
        yield 'výrobce názvem i ID' => [['mapping' => ['sku' => 'a', 'manufacturer_name' => 'b', 'manufacturer_id' => 'c']]];
        yield 'model i ID masteru' => [['mapping' => ['sku' => 'a', 'model_code' => 'b', 'master_id' => 'c']]];
        yield 'model i externí master' => [['source_key' => 'x', 'mapping' => ['sku' => 'a', 'model_code' => 'b', 'master_external_id' => 'c']]];
        yield 'model i JSON volby' => [['mapping' => ['sku' => 'a', 'model_code' => 'b', 'variant_options' => 'c']]];
        yield 'parametr sloupcem i JSON' => [['mapping' => ['sku' => 'a', 'attr:1' => 'b', 'attributes' => 'c']]];
        yield 'neplatný klíč parametru' => [['mapping' => ['sku' => 'a', 'attr:0' => 'b']]];
        yield 'text místo ID parametru' => [['mapping' => ['sku' => 'a', 'attr:barva' => 'b']]];
        yield 'EAN identita bez sloupce' => [['identity' => 'ean', 'mapping' => ['sku' => 'a']]];
        yield 'přepínač výrobců není bool' => [['mapping' => ['sku' => 'a'], 'create_missing_manufacturers' => 'ano']];
        yield 'přepínač voleb není bool' => [['mapping' => ['sku' => 'a'], 'create_missing_attribute_options' => 1]];
        yield 'variantní parametr bez sloupce' => [['mapping' => ['sku' => 'a', 'model_code' => 'm', 'attr:1' => 'b'], 'variant_attributes' => [2]]];
        yield 'variantní parametr bez modelu' => [['mapping' => ['sku' => 'a', 'attr:1' => 'b'], 'variant_attributes' => [1]]];
        yield 'mazání kódu modelu' => [['mapping' => ['sku' => 'a', 'model_code' => 'm'], 'operations' => ['model_code' => 'clear']]];
        yield 'neplatné datum sazby' => [['mapping' => ['sku' => 'a'], 'vat_date' => '2026-02-31']];
    }

    public function testExistingProfilesNormalizeWithDefaultsForNewOptions(): void
    {
        $profile = CatalogImportProfile::normalize(['mapping' => ['sku' => 'sku']]);
        self::assertFalse($profile['create_missing_manufacturers']);
        self::assertFalse($profile['create_missing_attribute_options']);
        self::assertSame([], $profile['variant_attributes']);
        self::assertNull($profile['vat_date']);
        self::assertSame($profile, CatalogImportProfile::normalize($profile));
    }
}
