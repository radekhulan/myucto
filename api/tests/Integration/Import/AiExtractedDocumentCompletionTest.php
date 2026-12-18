<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Import;

use MyInvoice\Service\Import\AiExtractedDocumentCompletion;
use MyInvoice\Tests\Integration\Stock\StockTestCase;
use PHPUnit\Framework\Attributes\Group;

/** Společné doplnění výstupu AI pro přijaté i vydané doklady: částečně vytěžit a upozornit, ne odmítnout. */
#[Group('integration')]
final class AiExtractedDocumentCompletionTest extends StockTestCase
{
    public function testGrossTotalWithoutItemsBecomesOneNetItem(): void
    {
        $supplierId = $this->createSupplier();
        $out = $this->container->get(AiExtractedDocumentCompletion::class)->complete($supplierId, [
            'currency' => 'CZK', 'items' => [], 'total_with_vat' => 1210,
            'vat_recap' => [['rate' => 21, 'base' => 1000, 'vat' => 210]],
        ]);

        self::assertCount(1, $out['data']['items']);
        self::assertEqualsWithDelta(1000.0, (float) $out['data']['items'][0]['unit_price_without_vat'], 0.001);
        self::assertSame(21.0, $out['data']['items'][0]['vat_rate']);
        self::assertCount(1, $out['warnings']);
    }

    public function testUnpricedDescriptionBecomesTextBesideFinancialLines(): void
    {
        $out = $this->container->get(AiExtractedDocumentCompletion::class)->complete($this->createSupplier(), [
            'currency' => 'CZK', 'total_with_vat' => 121,
            'items' => [
                ['description' => 'Objednávka X', 'quantity' => null, 'unit_price_without_vat' => null],
                ['description' => 'Služba', 'quantity' => 1, 'unit_price_without_vat' => 100, 'vat_rate' => 21],
                ['description' => 'Bezplatná záruka', 'quantity' => 1, 'unit_price_without_vat' => 0],
            ],
        ]);
        self::assertSame(['Objednávka X', 'Služba', 'Bezplatná záruka'], array_column($out['data']['items'], 'description'));
        self::assertSame('text', $out['data']['items'][0]['item_kind']);
        self::assertSame(0.0, $out['data']['items'][0]['quantity']);
        self::assertArrayNotHasKey('item_kind', $out['data']['items'][2]);
        self::assertSame([], $out['warnings']);
    }

    public function testExtractionWithoutAmountsIsLeftUntouched(): void
    {
        $supplierId = $this->createSupplier();
        $input = ['vendor' => ['ic' => '12345679'], 'items' => [['description' => 'Něco']]];
        $out = $this->container->get(AiExtractedDocumentCompletion::class)->complete($supplierId, $input);

        self::assertSame($input, $out['data']);
        self::assertSame([], $out['warnings']);
    }
}
