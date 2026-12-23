<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Invoice;

use MyInvoice\Bootstrap;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use MyInvoice\Support\PaymentMethods;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Forma úhrady v PDF faktury.
 *
 * 1. Řádek „Úhrada" v údajích dokladu tiskne skutečnou formu úhrady (stejné názvy
 *    jako editor), ne „Bankovní převod" u inkasa, dobírky a zápočtu.
 * 2. Inkaso, dobírka a zápočet se převodem na účet dodavatele neplatí: platební panel
 *    ukáže jen „Způsob úhrady" s formou, bez bankovního spojení a bez QR. Totéž platí
 *    s volbou bankovního spojení v patičce.
 * 3. Převod a „jiný způsob" se nemění.
 *
 * Render běží nad syntetickým polem faktury jako InvoicePdfBankInFooterTest.
 */
#[Group('integration')]
final class InvoicePdfPaymentMethodTest extends TestCase
{
    private InvoicePdfRenderer $renderer;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje, test vyžaduje DB.');
        }
        try {
            $this->renderer = Bootstrap::buildContainer()->get(InvoicePdfRenderer::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }
    }

    /** @return iterable<string,array{string,string,string}> */
    public static function methodLabels(): iterable
    {
        yield 'převod'  => ['bank_transfer', 'Bankovní převod', 'Bank transfer'];
        yield 'inkaso'  => ['direct_debit', 'Inkaso', 'Direct debit'];
        yield 'karta'   => ['card', 'Platební karta', 'Card'];
        yield 'hotově'  => ['cash', 'Hotově', 'Cash'];
        yield 'dobírka' => ['cash_on_delivery', 'Dobírka', 'Cash on delivery'];
        yield 'zápočet' => ['offset', 'Zápočet', 'Offset'];
        yield 'jiný'    => ['other', 'Jiný způsob', 'Other'];
        yield 'platební brána' => ['card_online', 'Platební brána', 'Payment gateway'];
    }

    public function testEveryPaymentMethodHasALabel(): void
    {
        self::assertSame(PaymentMethods::ALL, array_column(iterator_to_array(self::methodLabels(), false), 0));
    }

    #[DataProvider('methodLabels')]
    public function testPaymentRowPrintsTheMethodInBothLanguages(string $method, string $cs, string $en): void
    {
        self::assertSame($cs, $this->paymentRow($this->render(['payment_method' => $method] + $this->invoice())));
        self::assertSame($en, $this->paymentRow($this->render(['payment_method' => $method, 'language' => 'en'] + $this->invoice())));
    }

    /** @return iterable<string,array{string,string}> */
    public static function methodsWithoutBankTransfer(): iterable
    {
        yield 'inkaso'  => ['direct_debit', 'Inkaso'];
        yield 'dobírka' => ['cash_on_delivery', 'Dobírka'];
        yield 'zápočet' => ['offset', 'Zápočet'];
        yield 'karta'   => ['card', 'Platební karta'];
        yield 'platební brána' => ['card_online', 'Platební brána'];
    }

    #[DataProvider('methodsWithoutBankTransfer')]
    public function testPanelShowsOnlyTheMethodWithoutBankDetailsOrQr(string $method, string $label): void
    {
        foreach ([[], ['invoice_pdf_bank_in_footer' => 1]] as $supplier) {
            $html = $this->render(['payment_method' => $method] + $this->invoice($supplier));

            self::assertStringNotContainsString('1000000005', $html, 'Bankovní spojení se u formy ' . $method . ' netiskne.');
            self::assertStringNotContainsString('pay-qr', $html);
            self::assertStringNotContainsString('page-bank', $html);
            self::assertMatchesRegularExpression(
                '~<div class="bank-label">Způsob úhrady</div>\s*<div class="spacer-3">&nbsp;</div>\s*<div class="bank-value">' . $label . '</div>~u',
                $html,
            );
        }
    }

    public function testPaidPanelTellsTheTerminalFromTheOnlineCard(): void
    {
        foreach (['card' => 'Platba kartou', 'card_online' => 'Platební brána'] as $method => $label) {
            $html = $this->render(['payment_method' => $method, 'status' => 'paid', 'paid_at' => '2026-10-02'] + $this->invoice());
            self::assertMatchesRegularExpression('~<div class="bank-value paid-mark">\s*' . $label . '\s*</div>~u', $html);
        }
    }

    public function testBankTransferAndOtherKeepBankDetailsInThePanel(): void
    {
        foreach (['bank_transfer', 'other'] as $method) {
            $html = $this->render(['payment_method' => $method] + $this->invoice());
            self::assertStringContainsString('<div class="bank-value">1000000005 / 0100</div>', $html, $method);
        }
        self::assertStringContainsString('<td class="pay-qr">', $this->render($this->invoice()));
    }

    private function render(array $invoice): string
    {
        return $this->renderer->renderHtml($invoice, includeCss: false);
    }

    private function paymentRow(string $html): string
    {
        self::assertSame(1, preg_match('~<td class="meta-label">(?:Úhrada|Payment)</td>\s*<td class="meta-value">(.*?)</td>~su', $html, $m));
        return trim($m[1]);
    }

    /**
     * Syntetický nezaplacený doklad, snapshot dodavatele a banky je vyplněný, render
     * tedy nesahá na živou firmu ani účet.
     *
     * @param array<string,mixed> $supplier
     * @return array<string,mixed>
     */
    private function invoice(array $supplier = []): array
    {
        return [
            'id'                  => 0,
            'invoice_type'        => 'invoice',
            'status'              => 'issued',
            'language'            => 'cs',
            'currency'            => 'CZK',
            'currency_id'         => 0,
            'client_id'           => 0,
            'supplier_id'         => 0,
            'varsymbol'           => '2026000123',
            'issue_date'          => '2026-10-01',
            'tax_date'            => '2026-10-01',
            'due_date'            => '2026-10-15',
            'paid_at'             => null,
            'amount_to_pay'       => 121.0,
            'paid_total'          => 0.0,
            'parent_invoice_id'   => null,
            'payment_method'      => 'bank_transfer',
            'prices_include_vat'  => false,
            'reverse_charge'      => false,
            'branding_profile_id' => null,
            'advance_paid_amount' => 0.0,
            'czk_recap'           => null,
            'supplier_snapshot'   => json_encode($supplier + [
                'company_name' => 'Testovací dodavatel',
                'street'       => 'Zkušební 1',
                'city'         => 'Praha',
                'zip'          => '11000',
                'is_vat_payer' => true,
            ], JSON_UNESCAPED_UNICODE),
            'client_snapshot'     => json_encode([
                'company_name' => 'Testovací odběratel',
                'street'       => 'Zkušební 2',
                'city'         => 'Brno',
                'zip'          => '60200',
                'country_iso2' => 'CZ',
            ], JSON_UNESCAPED_UNICODE),
            'bank_snapshot'       => json_encode([
                'account_number' => '1000000005',
                'bank_code'      => '0100',
                'bank_name'      => 'Testovací banka',
                'iban'           => 'CZ6501000000001000000005',
                'bic'            => 'KOMBCZPP',
            ], JSON_UNESCAPED_UNICODE),
            'items'               => [[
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
            'totals'              => ['without_vat' => 100.0, 'vat' => 21.0, 'with_vat' => 121.0],
            'vat_breakdown'       => [],
        ];
    }
}
