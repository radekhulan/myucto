<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Import;

use MyInvoice\Service\Import\AiPdfExtractor;
use MyInvoice\Service\Import\AnthropicClient;
use MyInvoice\Service\Import\InvoiceExtractionPrompt;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Kurz uvedený na tuzemském dokladu v cizí měně (§ 29/1/l ZDPH) se převezme místo ČNB,
 * aby daň v Kč seděla s dokladem; jinak zůstává ČNB.
 */
final class InvoiceExtractionExchangeRateTest extends TestCase
{
    /** @return array<string,mixed> */
    private static function euroInvoice(mixed $rate): array
    {
        return [
            'currency'          => 'EUR',
            'exchange_rate'     => $rate,
            'total_without_vat' => 765.0,
            'total_with_vat'    => 925.65,
            'vat_recap'         => [['rate' => 21, 'base' => 765.0, 'vat' => 160.65]],
            'items'             => [['quantity' => 1, 'unit_price_without_vat' => 765.0, 'vat_rate' => 21]],
        ];
    }

    public function testPromptsAndSchemaDeclareField(): void
    {
        $schema = InvoiceExtractionPrompt::invoiceJsonSchema();
        self::assertSame(['number', 'null'], $schema['properties']['exchange_rate']['type']);
        self::assertContains('exchange_rate', $schema['required']);

        $source = file_get_contents((string) (new ReflectionClass(AnthropicClient::class))->getFileName());
        self::assertIsString($source);
        foreach (['sdílený' => InvoiceExtractionPrompt::invoiceSystem(), 'anthropic' => $source] as $label => $prompt) {
            self::assertStringContainsString('"exchange_rate": number|null', $prompt, $label);
        }
        self::assertStringContainsString(InvoiceExtractionPrompt::exchangeRateFieldRules(), InvoiceExtractionPrompt::invoiceSystem());
        self::assertStringContainsString('InvoiceExtractionPrompt::exchangeRateFieldRules()', $source);
    }

    public function testDomesticVatInvoiceTakesDocumentRate(): void
    {
        $rate = AiPdfExtractor::documentExchangeRate(self::euroInvoice(24.461), false, 24.43);
        self::assertSame(24.461, $rate);
        self::assertSame(3929.66, round(160.65 * (float) $rate, 2), 'daň v Kč sedí s dokladem');
        self::assertSame(24.461, AiPdfExtractor::documentExchangeRate(self::euroInvoice('24.461'), false, null));
    }

    public function testFallsBackToCnbWhenRateMissingOrNotApplicable(): void
    {
        self::assertNull(AiPdfExtractor::documentExchangeRate(self::euroInvoice(null), false, 24.43));
        self::assertNull(AiPdfExtractor::documentExchangeRate(self::euroInvoice(0), false, 24.43));
        self::assertNull(AiPdfExtractor::documentExchangeRate(self::euroInvoice('kurz'), false, 24.43));
        self::assertNull(AiPdfExtractor::documentExchangeRate(self::euroInvoice(24.461), true, 24.43), 'přenesení daně: kurz odběratele');
        self::assertNull(AiPdfExtractor::documentExchangeRate(['currency' => 'CZK', 'exchange_rate' => 1.0] + self::euroInvoice(1.0), false, null));
    }

    public function testInvoiceWithoutVatKeepsCnb(): void
    {
        $data = ['currency' => 'EUR', 'exchange_rate' => 24.461, 'total_without_vat' => 765.0, 'total_with_vat' => 765.0,
            'vat_recap' => [], 'items' => [['quantity' => 1, 'unit_price_without_vat' => 765.0, 'vat_rate' => 0]]];
        self::assertNull(AiPdfExtractor::documentExchangeRate($data, false, 24.43));
    }

    public function testImplausibleRateIsRejected(): void
    {
        self::assertNull(AiPdfExtractor::documentExchangeRate(self::euroInvoice(2446.1), false, 24.43), 'kurz za 100 jednotek');
        self::assertNull(AiPdfExtractor::documentExchangeRate(self::euroInvoice(0.0409), false, 24.43), 'obrácený kurz');
        self::assertSame(26.5, AiPdfExtractor::documentExchangeRate(self::euroInvoice(26.5), false, 24.43));
    }
}
