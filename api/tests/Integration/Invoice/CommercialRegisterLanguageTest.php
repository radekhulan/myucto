<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Invoice;

use MyInvoice\Action\Invoice\PublicInvoiceGetAction;
use MyInvoice\Action\Invoice\PublicReceiptAction;
use MyInvoice\Bootstrap;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use MyInvoice\Service\Supplier\SupplierCommercialRegister;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Zápis v obchodním rejstříku v jazyce dokladu (#486): anglický doklad tiskne
 * `commercial_register_en`, je-li vyplněné, jinak české znění jako dosud.
 *
 * Render jde přes reálnou šablonu nad syntetickým polem faktury, do DB se nic nezapisuje.
 */
#[Group('integration')]
final class CommercialRegisterLanguageTest extends TestCase
{
    private const CS = 'Spisová značka C 99999 vedená u Krajského soudu v Testově';
    private const EN = 'File No. C 99999 maintained by the Regional Court in Testov';

    private InvoicePdfRenderer $renderer;

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        try {
            $this->renderer = Bootstrap::buildContainer()->get(InvoicePdfRenderer::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }
    }

    public function testEnglishInvoicePrintsEnglishRegister(): void
    {
        $html = $this->renderer->renderHtml($this->invoice('en', self::EN), includeCss: false);

        self::assertStringContainsString(self::EN, $html);
        self::assertStringNotContainsString(self::CS, $html);
    }

    public function testEnglishInvoiceWithoutEnglishTextKeepsCzechRegister(): void
    {
        $html = $this->renderer->renderHtml($this->invoice('en', null), includeCss: false);

        self::assertStringContainsString(self::CS, $html);
    }

    public function testCzechInvoiceIgnoresEnglishRegister(): void
    {
        $html = $this->renderer->renderHtml($this->invoice('cs', self::EN), includeCss: false);

        self::assertStringContainsString(self::CS, $html);
        self::assertStringNotContainsString(self::EN, $html);
    }

    public function testBlankEnglishTextFallsBackToCzech(): void
    {
        $supplier = SupplierCommercialRegister::forLanguage(
            ['commercial_register' => self::CS, 'commercial_register_en' => '   '],
            'en',
        );

        self::assertSame(self::CS, $supplier['commercial_register']);
    }

    public function testPublicInvoiceAndReceiptFollowDocumentLanguage(): void
    {
        $supplier = ['company_name' => 'Testovací dodavatel', 'commercial_register' => self::CS, 'commercial_register_en' => self::EN];

        $en = PublicInvoiceGetAction::buildPayload(['language' => 'en'], $supplier, [], null, null);
        $cs = PublicInvoiceGetAction::buildPayload(['language' => 'cs'], $supplier, [], null, null);
        self::assertSame(self::EN, $en['supplier']['commercial_register']);
        self::assertSame(self::CS, $cs['supplier']['commercial_register']);
        self::assertArrayNotHasKey('commercial_register_en', $en['supplier']);

        $receipt = PublicReceiptAction::buildPayload(['language' => 'en'], $supplier, [], [], '2026-12-31 00:00:00');
        self::assertSame(self::EN, $receipt['supplier']['commercial_register']);
    }

    /** @return array<string,mixed> */
    private function invoice(string $language, ?string $registerEn): array
    {
        return [
            'id'                    => 0,
            'invoice_type'          => 'invoice',
            'status'                => 'issued',
            'language'              => $language,
            'currency'              => 'CZK',
            'currency_id'           => 0,
            'client_id'             => 0,
            'supplier_id'           => 0,
            'varsymbol'             => 'CRTEST1',
            'issue_date'            => '2026-07-01',
            'tax_date'              => '2026-07-01',
            'due_date'              => '2026-07-15',
            'paid_at'               => null,
            'amount_to_pay'         => 121.0,
            'paid_total'            => 0.0,
            'parent_invoice_id'     => null,
            'payment_method'        => 'bank_transfer',
            'prices_include_vat'    => false,
            'reverse_charge'        => false,
            'branding_profile_id'   => null,
            'advance_paid_amount'   => 0.0,
            'czk_recap'             => null,
            'supplier_snapshot'     => json_encode([
                'company_name'           => 'Testovací dodavatel',
                'street'                 => 'Zkušební 1',
                'city'                   => 'Praha',
                'zip'                    => '11000',
                'is_vat_payer'           => true,
                'commercial_register'    => self::CS,
                'commercial_register_en' => $registerEn,
            ], JSON_UNESCAPED_UNICODE),
            'client_snapshot'       => json_encode([
                'company_name' => 'Testovací odběratel',
                'street'       => 'Testovací 2',
                'city'         => 'Brno',
                'zip'          => '60200',
                'country_iso2' => 'CZ',
            ], JSON_UNESCAPED_UNICODE),
            'bank_snapshot'         => null,
            'items'                 => [[
                'description'            => 'Testovací plnění',
                'quantity'               => 1.0,
                'unit'                   => 'ks',
                'unit_price_without_vat' => 100.0,
                'vat_rate_snapshot'      => 21.0,
                'total_without_vat'      => 100.0,
                'total_vat'              => 21.0,
                'total_with_vat'         => 121.0,
                'item_kind'              => 'standard',
                'oss_applicable'         => false,
                'oss_consumer_country'   => null,
            ]],
            'totals'                => ['without_vat' => 100.0, 'vat' => 21.0, 'with_vat' => 121.0],
            'vat_breakdown'         => [],
        ];
    }
}
