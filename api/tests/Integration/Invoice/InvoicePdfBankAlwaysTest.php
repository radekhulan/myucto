<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Invoice;

use MyInvoice\Action\Settings\SettingsAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * Bankovní spojení na všech dokladech (`supplier.invoice_pdf_bank_always`).
 *
 * 1. Volba je ve výchozím stavu vypnutá, ukládá se přes nastavení firmy a týká se jen dané firmy.
 * 2. Bez volby se PDF nemění (bez řádku Bankovní spojení v údajích dokladu, karta s větou
 *    „Bankovní převod ani QR se nepoužije.", hotově uhrazeno jako UHRAZENO).
 * 3. S volbou se bankovní spojení tiskne na každém dokladu na stejném místě: v údajích
 *    dokladu pod řádkem Úhrada, u všech forem úhrady; s volbou patičky v patičce bez výjimek.
 *    Panel převodu k úhradě pak účet neopakuje, nese QR a variabilní symbol.
 * 4. U zaplaceného dokladu, vratky a nepřevodových plateb je účet informativní.
 *    Stav úhrady a pokyn ke kartě se zachovají. QR jen u převodu k úhradě.
 */
#[Group('integration')]
final class InvoicePdfBankAlwaysTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const BANK_ROW = '~<td class="meta-label">Bankovní spojení(?: \(informativně\))?</td>\s*<td class="meta-value" colspan="3" style="white-space:normal;">1000000005 / 0100 · IBAN: CZ65 0100 0000 0010 0000 0005 · BIC: KOMBCZPP · Testovací banka</td>~u';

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

    public function testOptionIsOffByDefaultAndRoundTripsPerSupplier(): void
    {
        $container = Bootstrap::buildContainer();
        $pdo = $container->get(Connection::class)->pdo();
        $settings = $container->get(SettingsAction::class);
        $pdo->beginTransaction();
        try {
            $supplierId = $this->createIsolatedSupplier($pdo, 1);
            $otherId = $this->createIsolatedSupplier($pdo, 1);
            $request = (new ServerRequestFactory())->createServerRequest('PUT', '/api/settings/supplier')
                ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplierId)
                ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => 1, 'role' => 'admin']);

            self::assertFalse($this->read($settings->getSupplier($request, new Response()))['invoice_pdf_bank_always']);

            $response = $settings->updateSupplier($request->withParsedBody(['invoice_pdf_bank_always' => true]), new Response());
            self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
            self::assertTrue($this->read($settings->getSupplier($request, new Response()))['invoice_pdf_bank_always']);
            $stored = $pdo->prepare('SELECT invoice_pdf_bank_always FROM supplier WHERE id = ?');
            $stored->execute([$supplierId]);
            self::assertSame(1, (int) $stored->fetchColumn());

            $other = $request->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $otherId);
            self::assertFalse($this->read($settings->getSupplier($other, new Response()))['invoice_pdf_bank_always']);
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
    }

    /** @return iterable<string,array{array<string,mixed>}> */
    public static function statesWithoutBankInPanel(): iterable
    {
        yield 'převod uhrazeno' => [self::paid()];
        yield 'hotově' => [['payment_method' => 'cash']];
        yield 'hotově uhrazeno' => [['payment_method' => 'cash'] + self::paid()];
        yield 'kartou' => [['payment_method' => 'card']];
        yield 'kartou uhrazeno' => [['payment_method' => 'card'] + self::paid()];
        yield 'inkaso' => [['payment_method' => 'direct_debit']];
        yield 'dobírka' => [['payment_method' => 'cash_on_delivery']];
        yield 'zápočet' => [['payment_method' => 'offset']];
        yield 'vratka' => [['amount_to_pay' => -121.0]];
    }

    /** @param array<string,mixed> $state */
    #[DataProvider('statesWithoutBankInPanel')]
    public function testWithoutOptionNoBankDetailsAppear(array $state): void
    {
        $html = $this->render($state + $this->invoice());

        self::assertStringNotContainsString('1000000005', $html);
        self::assertDoesNotMatchRegularExpression(self::BANK_ROW, $html);
    }

    /** @param array<string,mixed> $state */
    #[DataProvider('statesWithoutBankInPanel')]
    public function testOptionPrintsBankDetailsBelowThePaymentRow(array $state): void
    {
        $html = $this->render($state + $this->invoice(['invoice_pdf_bank_always' => 1]));

        self::assertMatchesRegularExpression(self::BANK_ROW, $html);
        self::assertStringContainsString('Bankovní spojení (informativně)', $html);
        self::assertStringNotContainsString('pay-qr', $html, 'QR jen u převodu k úhradě.');
        self::assertStringNotContainsString('page-bank', $html);
    }

    /** @param array<string,mixed> $state */
    #[DataProvider('statesWithoutBankInPanel')]
    public function testOptionWithFooterPrintsBankDetailsInTheFooterOfEveryDocument(array $state): void
    {
        $html = $this->render($state + $this->invoice(['invoice_pdf_bank_always' => 1, 'invoice_pdf_bank_in_footer' => 1]));

        self::assertStringContainsString(
            'Bankovní spojení (informativně): 1000000005 / 0100 · IBAN: CZ65 0100 0000 0010 0000 0005 · BIC: KOMBCZPP · Testovací banka',
            $this->pageFooter($html),
        );
        self::assertDoesNotMatchRegularExpression(self::BANK_ROW, $html, 'S patičkou se v údajích dokladu neopakuje.');
        self::assertStringContainsString('<td class="pay-info">', $html, 'Panel se stavem úhrady zůstává.');
    }

    /** @return iterable<string,array{string}> */
    public static function allMethods(): iterable
    {
        foreach (\MyInvoice\Support\PaymentMethods::ALL as $method) yield $method => [$method];
    }

    /** Řádek je na stejném místě u každé formy úhrady, uhrazené i neuhrazené. */
    #[DataProvider('allMethods')]
    public function testOptionPrintsTheRowForEveryPaymentMethod(string $method): void
    {
        foreach ([[], self::paid()] as $state) {
            $html = $this->render(['payment_method' => $method] + $state + $this->invoice(['invoice_pdf_bank_always' => 1]));
            self::assertMatchesRegularExpression(self::BANK_ROW, $html, $method);
            self::assertSame(1, substr_count($html, '1000000005 / 0100'), 'Účet se na dokladu neopakuje: ' . $method);
        }
    }

    public function testBankTransferToBePaidKeepsQrAndVariableSymbolWithoutRepeatingTheAccount(): void
    {
        $html = $this->render($this->invoice(['invoice_pdf_bank_always' => 1]));

        self::assertStringContainsString('<td class="pay-qr">', $html);
        self::assertMatchesRegularExpression($this->methodPanel('Bankovní převod'), $html);
        self::assertStringContainsString('<div class="bank-meta-line">Var. symbol: <span style="font-family:\'geistmono\',monospace;color:#15131D;">2026000123</span></div>', $html);
        self::assertStringNotContainsString('<div class="bank-label">Bankovní spojení</div>', $html);
        self::assertStringNotContainsString('IBAN: CZ65 0100 0000 0010 0000 0005</div>', $html);
    }

    public function testBankTransferToBePaidWithFooterStaysAsBefore(): void
    {
        $footer = ['invoice_pdf_bank_in_footer' => 1];
        self::assertSame(
            $this->render($this->invoice($footer)),
            $this->render($this->invoice(['invoice_pdf_bank_always' => 1] + $footer)),
        );
    }

    public function testCardKeepsTheSentenceAboutBankTransferWithTheOption(): void
    {
        $sentence = 'Bankovní převod ani QR se nepoužije.';
        self::assertStringContainsString($sentence, $this->render(['payment_method' => 'card'] + $this->invoice()));

        $html = $this->render(['payment_method' => 'card'] + $this->invoice(['invoice_pdf_bank_always' => 1]));
        self::assertStringContainsString($sentence, $html);
        self::assertMatchesRegularExpression($this->methodPanel('Platební karta'), $html);
    }

    public function testPaidCashKeepsPaidStatusMethodAndDateWithTheOption(): void
    {
        $state = ['payment_method' => 'cash'] + self::paid();
        $off = $this->render($state + $this->invoice());
        self::assertStringContainsString('UHRAZENO', $off);

        $html = $this->render($state + $this->invoice(['invoice_pdf_bank_always' => 1]));
        self::assertStringContainsString('UHRAZENO', $html);
        self::assertStringContainsString('<div class="bank-value paid-mark">Hotově</div>', $html);
        self::assertStringContainsString('<div class="bank-meta-line">Datum úhrady: 26. 11. 2026</div>', $html);

        $en = $this->render(['language' => 'en'] + $state + $this->invoice(['invoice_pdf_bank_always' => 1]));
        self::assertStringContainsString('Bank account (for information only)', $en);
        self::assertStringContainsString('<div class="bank-value paid-mark">Cash</div>', $en);
    }

    public function testUnpaidCashPanelIsUnchanged(): void
    {
        $state = ['payment_method' => 'cash'];
        $off = $this->render($state + $this->invoice());
        $on = $this->render($state + $this->invoice(['invoice_pdf_bank_always' => 1]));

        // Mimo přidaný řádek v údajích dokladu je HTML stejné jako bez volby (až na odsazení).
        $squash = static fn (string $html): string => (string) preg_replace('~\s+~', ' ', $html);
        self::assertSame($squash($off), $squash($this->withoutBankRow($on)));
        self::assertMatchesRegularExpression($this->methodPanel('Hotově'), $on);
    }

    /** Zahraniční účet a dlouhý název banky: sort code zvlášť, buňka se smí zalomit. */
    public function testForeignAccountWithLongBankNameInTheDocumentDetails(): void
    {
        $british = ['currency' => 'GBP', 'payment_method' => 'cash', 'bank_snapshot' => json_encode([
            'account_number' => '12345678', 'bank_code' => '608464',
            'bank_name' => 'Československá obchodní banka, a. s., pobočka zahraničních plateb',
            'iban' => 'GB33BUKB20201555555555', 'bic' => 'BUKBGB22',
        ], JSON_UNESCAPED_UNICODE)];
        $html = $this->render($british + $this->invoice(['invoice_pdf_bank_always' => 1]));

        self::assertStringContainsString(
            '<td class="meta-value" colspan="3" style="white-space:normal;">12345678 · Sort code: 60-84-64 · IBAN: GB33 BUKB 2020 1555 5555 55'
            . ' · BIC: BUKBGB22 · Československá obchodní banka, a. s., pobočka zahraničních plateb</td>',
            $html,
        );
    }

    /** Firma bez bankovního účtu: volba nemá co tisknout, doklad zůstává jako bez ní. */
    public function testOptionWithoutBankAccountChangesNothing(): void
    {
        foreach ([['payment_method' => 'cash'] + self::paid(), ['payment_method' => 'card'], self::paid()] as $state) {
            $noBank = ['bank_snapshot' => null] + $state;
            self::assertSame(
                $this->render($noBank + $this->invoice()),
                $this->render($noBank + $this->invoice(['invoice_pdf_bank_always' => 1])),
            );
        }
        $paidCash = ['bank_snapshot' => null, 'payment_method' => 'cash'] + self::paid();
        self::assertStringContainsString('UHRAZENO', $this->render($paidCash + $this->invoice(['invoice_pdf_bank_always' => 1])));
    }

    /** @return array<string,mixed> */
    private static function paid(): array
    {
        return ['paid_at' => '2026-11-26', 'paid_total' => 121.0, 'status' => 'paid'];
    }

    private function methodPanel(string $label): string
    {
        return '~<div class="bank-label">Způsob úhrady</div>\s*<div class="spacer-3">&nbsp;</div>\s*<div class="bank-value">'
            . preg_quote($label, '~') . '</div>~u';
    }

    /** HTML bez řádku bankovního spojení v údajích dokladu (i s okolním odřádkováním). */
    private function withoutBankRow(string $html): string
    {
        return (string) preg_replace('~\s*<tr>\s*' . substr(self::BANK_ROW, 1, -2) . '\s*</tr>~u', '', $html);
    }

    private function render(array $invoice): string
    {
        return $this->renderer->renderHtml($invoice, includeCss: false);
    }

    private function pageFooter(string $html): string
    {
        self::assertSame(1, preg_match('~<htmlpagefooter name="attribution">(.*?)</htmlpagefooter>~s', $html, $m));
        return $m[1];
    }

    /** @return array<string,mixed> */
    private function read(\Psr\Http\Message\ResponseInterface $response): array
    {
        $data = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        return (array) ($data['data'] ?? $data);
    }

    /**
     * Syntetický nezaplacený doklad k úhradě převodem, snapshot dodavatele a banky je
     * vyplněný, render tedy nesahá na živou firmu ani účet.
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
