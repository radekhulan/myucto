<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Invoice;

use MyInvoice\Action\Settings\SettingsAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\RuntimePaths;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use MyInvoice\Service\Pdf\MpdfFontConfig;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * Kompaktní hlavička PDF faktury (`supplier.invoice_pdf_compact_header`, migrace 2367).
 *
 * 1. Volba je ve výchozím stavu vypnutá, ukládá se přes nastavení firmy a týká se jen dané firmy.
 * 2. Bez volby je hlavička dnešní (název firmy nahoře i v bloku Dodavatel).
 * 3. S volbou jsou označení a číslo dokladu na jednom řádku, název firmy jen v bloku
 *    Dodavatel a z hlavičky se neztratí žádný jiný údaj, u všech typů dokladu.
 * 4. Hlavička typického dokladu v PDF zabere nejvýš čtvrtinu výšky A4.
 *
 * Render běží nad syntetickým polem faktury jako InvoicePdfCompactItemsTest.
 */
#[Group('integration')]
final class InvoicePdfCompactHeaderTest extends TestCase
{
    use IsolatedSupplierTrait;

    private InvoicePdfRenderer $renderer;
    private string $rootDir;

    protected function setUp(): void
    {
        $this->rootDir = dirname(__DIR__, 4);
        if (!is_file($this->rootDir . '/cfg.php')) {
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

            self::assertFalse($this->read($settings->getSupplier($request, new Response()))['invoice_pdf_compact_header']);

            $response = $settings->updateSupplier($request->withParsedBody(['invoice_pdf_compact_header' => true]), new Response());
            self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
            self::assertTrue($this->read($settings->getSupplier($request, new Response()))['invoice_pdf_compact_header']);
            $stored = $pdo->prepare('SELECT invoice_pdf_compact_header FROM supplier WHERE id = ?');
            $stored->execute([$supplierId]);
            self::assertSame(1, (int) $stored->fetchColumn());

            $other = $request->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $otherId);
            self::assertFalse($this->read($settings->getSupplier($other, new Response()))['invoice_pdf_compact_header']);
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
    }

    public function testWithoutOptionHeaderKeepsTodaysLayout(): void
    {
        $html = $this->renderer->renderHtml($this->invoice(), includeCss: false);

        self::assertStringContainsString('<table class="head">', $html);
        self::assertStringContainsString('<div class="brand-name">Testovací dodavatel s.r.o.</div>', $html);
        self::assertStringContainsString('<table class="parties">', $html);
        self::assertStringContainsString('<table class="meta-grid">', $html);
        self::assertStringContainsString('<h2>Dodavatel</h2>', $html);
        self::assertStringNotContainsString('compact', $html);
        self::assertStringNotContainsString(' hc', $html);
        // Vypnutá volba = stejný výstup, jako když ji firma vůbec nemá (dnešní stav).
        self::assertSame($html, $this->renderer->renderHtml($this->invoice(['invoice_pdf_compact_header' => 0]), includeCss: false));
    }

    /**
     * Bez volby je hlavička a blok stran znak po znaku jako ve verzi před volbou
     * (markup vygenerovaný šablonou z upstream/master, mezery sloučené do jedné).
     */
    public function testWithoutOptionMarkupEqualsThePreviousTemplate(): void
    {
        $html = $this->renderer->renderHtml($this->invoice(), includeCss: false, hasIsdocAttachment: true);
        self::assertSame(1, preg_match('~<table class="head">.*?<td class="party-customer">~s', $html, $m));
        self::assertSame(
            '<table class="head"> <tr> <td class="logo"> <div class="brand-name">Testovací dodavatel s.r.o.</div> </td> <td class="meta"> <div class="doc-type">Faktura — daňový doklad</div> <div class="varsymbol-big">KOMP0001</div> <div class="isdoc-badge">ISDOC</div> </td> </tr> </table> <table class="parties"> <tr> <td> <h2>Dodavatel</h2> <div class="spacer-3">&nbsp;</div> <div class="party-name">Testovací dodavatel s.r.o.</div> <div>Zkušební 1</div> <div>11000 Praha</div> <div>Česká republika</div> <div class="spacer-4">&nbsp;</div> <div class="ic-dic"> IČO: 12345679<br> DIČ: CZ12345679 </div> </td> <td class="party-customer">',
            preg_replace('/\s+/', ' ', $m[0]),
        );

        $expected = [
            'odběratel slovenský' => '<td class="party-customer"> <h2>Odběratel</h2> <div class="spacer-3">&nbsp;</div> <div class="party-name">Skúšobná s.r.o.</div> <div>Zkušební 2</div> <div>81101 Bratislava</div> <div>Slovensko</div> <div class="spacer-4">&nbsp;</div> <div class="ic-dic"> IČO: 12345678<br> DIČ: 2023456789<br> IČ DPH: SK2023456789 </div> </td>',
            'odběratel německý bez IČO' => '<td class="party-customer"> <h2>Odběratel</h2> <div class="spacer-3">&nbsp;</div> <div class="party-name">Example Trading GmbH</div> <div>Musterstraße 12</div> <div>10115 Berlin</div> <div>Německo</div> <div class="spacer-4">&nbsp;</div> <div class="ic-dic"> Steuernummer: 27/123/45678<br> DIČ: DE123456789 </div> </td>',
            'odběratel osoba bez IČO a DIČ, bez PSČ a města' => '<td class="party-customer"> <h2>Odběratel</h2> <div class="spacer-3">&nbsp;</div> <div class="party-name">Petr Zkušební</div> <div>Petr Zkušební</div> <div>Zkušební 2</div> <div> </div> <div>Česká republika</div> <div class="spacer-4">&nbsp;</div> <div class="ic-dic"> </div> </td>',
        ];
        foreach (self::clients() as $name => [$invoice]) {
            $html = $this->renderer->renderHtml($invoice + $this->invoice(), includeCss: false);
            if (!array_key_exists($name, $expected)) {
                // Koncový zákazník: buňka odběratele se netiskne, s volbou ani bez ní.
                self::assertStringNotContainsString('party-customer', $html, $name);
                continue;
            }
            self::assertSame(1, preg_match('~<td class="party-customer">.*?</td>~s', $html, $m), $name);
            self::assertSame($expected[$name], preg_replace('/\s+/', ' ', $m[0]), $name);
        }
    }

    public function testCompactHeaderPutsTypeAndNumberOnOneLineAndNamesTheCompanyOnce(): void
    {
        $html = $this->renderer->renderHtml($this->invoice(['invoice_pdf_compact_header' => 1]), includeCss: false, hasIsdocAttachment: true);

        self::assertMatchesRegularExpression(
            '~<table class="head head-compact">\s*<tr>\s*<td class="doc-type-compact">\s*<span class="doc-type hc">Faktura&nbsp;—&nbsp;daňový&nbsp;doklad</span>'
            . '\s*<span class="isdoc-badge hc">ISDOC</span>\s*</td>\s*<td class="number-compact"><span class="varsymbol-big hc">KOMP0001</span></td>\s*</tr>~u',
            $html,
        );
        self::assertStringNotContainsString('brand-name', $html);
        // Hlavička název netiskne, zbývá blok Dodavatel (a příjemce platby u QR jako dosud).
        $default = $this->renderer->renderHtml($this->invoice(), includeCss: false, hasIsdocAttachment: true);
        self::assertSame(substr_count($default, 'Testovací dodavatel s.r.o.') - 1, substr_count($html, 'Testovací dodavatel s.r.o.'));
        self::assertMatchesRegularExpression('~<div class="party-name hc">Testovací dodavatel s.r.o.</div>~u', $html);
        self::assertStringContainsString('<table class="parties parties-compact">', $html);
        self::assertStringContainsString('<table class="meta-grid meta-grid-compact">', $html);
        self::assertStringContainsString('<div>11000 Praha, Česká republika</div>', $html);
        self::assertMatchesRegularExpression('~IČO: 12345679 · \s*DIČ: CZ12345679~u', $html);
        self::assertMatchesRegularExpression('~IČO: 87654321 · \s*DIČ: CZ87654321~u', $html);

        // Odkaz na původní fakturu je jeden nezlomitelný celek za označením.
        $credit = ['invoice_type' => 'credit_note', 'advance_drawdown' => ['drawdowns' => [['varsymbol' => 'FV-2026-000122']]]]
            + $this->invoice(['invoice_pdf_compact_header' => 1]);
        self::assertStringContainsString('<span class="parent-ref hc"> · k&nbsp;faktuře&nbsp;FV-2026-000122</span>',
            $this->renderer->renderHtml($credit, includeCss: false));

        // Bez DIČ (neplátce, odběratel bez daňových čísel) za IČO oddělovač nevisí.
        $invoice = $this->invoice(['invoice_pdf_compact_header' => 1, 'is_vat_payer' => false, 'dic' => null]);
        $invoice['client_snapshot'] = json_encode(['dic' => null] + json_decode($invoice['client_snapshot'], true), JSON_UNESCAPED_UNICODE);
        $html = $this->renderer->renderHtml($invoice, includeCss: false);
        self::assertMatchesRegularExpression('~<div class="ic-dic hc">\s*IČO: 12345679\s*</div>~u', $html);
        self::assertMatchesRegularExpression('~<div class="ic-dic hc">\s*IČO: 87654321\s*</div>~u', $html);
    }

    public function testConsumerPurchaseUsesOriginalSaleDateAndOmitsCustomerOnBothPdfFormats(): void
    {
        $invoice = [
            'is_consumer_sale' => true,
            'status' => 'paid',
            'payment_method' => 'cash',
            'tax_date' => '2026-06-30',
            'vat_breakdown' => [['rate' => 21.0, 'base' => 200.0, 'vat' => 42.0, 'total' => 242.0]],
        ] + $this->invoice();
        $invoice['totals']['amount_to_pay'] = 242.0;
        $thermal = ['channel' => 'cash', 'parts' => []];
        foreach ([null, $thermal] as $posPayment) {
            $html = $this->renderer->renderHtml($invoice, includeCss: false, hasIsdocAttachment: true, posPayment: $posPayment);

            self::assertStringContainsString('Doklad o zakoupení', $html);
            self::assertStringContainsString('Datum nákupu', $html);
            self::assertStringContainsString('30. 6. 2026', $html);
            self::assertStringContainsString('Zkušební 1', $html);
            self::assertStringContainsString('12345679', $html);
            self::assertStringContainsString('Řetězová sada', $html);
            self::assertStringContainsString('42,00', $html);
            self::assertStringContainsString('242,00', $html);
            self::assertStringNotContainsString('Testovací odběratel', $html);
            self::assertStringNotContainsString('Odběratel', $html);
            self::assertStringNotContainsString('daňový doklad', $html);
            self::assertStringNotContainsString('ISDOC', $html);
        }

        $credit = ['invoice_type' => 'credit_note'] + $invoice;
        foreach ([null, $thermal] as $posPayment) {
            $html = $this->renderer->renderHtml($credit, includeCss: false, posPayment: $posPayment);
            self::assertStringContainsString('Vratka k dokladu o zakoupení', $html);
            self::assertStringNotContainsString('Opravný daňový doklad', $html);
            self::assertStringNotContainsString('Odběratel', $html);
        }
    }

    /**
     * Země se k PSČ a městu připojí čárkou jen tehdy, když je obojí na co navázat:
     * bez země ani bez PSČ a města čárka nevisí.
     */
    public function testCountryJoinsTheCityLineOnlyWithACommaBetweenTwoParts(): void
    {
        $render = fn (array $client): string => $this->renderer->renderHtml(
            ['client_snapshot' => self::client($client)] + $this->invoice(['invoice_pdf_compact_header' => 1]),
            includeCss: false,
        );

        self::assertStringContainsString('<div>60200 Brno, Česká republika</div>', $render([]));
        self::assertStringContainsString('<div>60200 Brno</div>', $render(['country_name_cs' => '', 'country_name_en' => '']));
        self::assertStringContainsString('<div> Česká republika</div>', $render(['zip' => '', 'city' => '']));
        $html = $render(['zip' => '', 'city' => '', 'country_name_cs' => null, 'country_name_en' => null]);
        self::assertMatchesRegularExpression('~<div>Zkušební 2</div>\s*<div> </div>~u', $html);
        self::assertStringNotContainsString(', </div>', $html);
    }

    /** @return iterable<string, array{array<string,mixed>, array<string,mixed>, string}> */
    public static function documents(): iterable
    {
        yield 'faktura' => [[], [], 'Faktura — daňový doklad'];
        yield 'faktura neplátce' => [[], ['is_vat_payer' => false, 'dic' => null], 'Faktura'];
        yield 'zálohová' => [['invoice_type' => 'proforma', 'tax_date' => null], [], 'Zálohová faktura'];
        yield 'dobropis k faktuře' => [['invoice_type' => 'credit_note', 'advance_drawdown' => ['drawdowns' => [['varsymbol' => 'KOMP0000']]]], [], 'Opravný daňový doklad'];
        yield 'daňový doklad k platbě' => [['invoice_type' => 'tax_document'], [], 'Daňový doklad k přijaté platbě'];
        yield 'storno' => [['invoice_type' => 'cancellation'], [], 'Storno (interní)'];
        yield 'zjednodušený' => [['is_simplified' => 1, 'payment_method' => 'cash'], [], 'Zjednodušený daňový doklad'];
        yield 'platební kalendář' => [['invoice_type' => 'payment_calendar'], [], 'Platební kalendář — daňový doklad'];
        yield 'faktura anglicky' => [['language' => 'en', 'currency' => 'EUR'], [], 'Invoice — Tax document'];
        yield 'všechny údaje' => [[
            'project_name' => 'Zakázka 7', 'project_number' => 'PO-1', 'contract_number' => 'SML-1',
            'supplier_order_number' => 'OBJ-1', 'note_above_items' => 'Poznámka nad položkami',
        ], ['display_name' => 'Obchodní název'], 'Faktura — daňový doklad'];
        foreach (self::clients() as $name => [$invoice]) {
            yield $name => [$invoice, [], isset($invoice['is_simplified']) ? 'Zjednodušený daňový doklad' : 'Faktura — daňový doklad'];
        }
        yield 'zjednodušený, odběratel netištěný' => [['is_simplified' => 1, 'hide_customer_on_pdf' => 1], [], 'Zjednodušený daňový doklad'];
        yield 'dodavatel slovenský plátce' => [[], ['dic' => 'SK2023456789', 'country_iso2' => 'SK'], 'Faktura — daňový doklad'];
    }

    /** @return iterable<string, array{array<string,mixed>}> odběratelé, u kterých se liší blok daňových čísel */
    public static function clients(): iterable
    {
        yield 'odběratel slovenský' => [['client_snapshot' => self::client([
            'company_name' => 'Skúšobná s.r.o.', 'city' => 'Bratislava', 'zip' => '81101', 'country_iso2' => 'SK',
            'country_name_cs' => 'Slovensko', 'country_name_en' => 'Slovakia', 'ic' => '12345678', 'dic' => 'SK2023456789',
        ])]];
        yield 'odběratel německý bez IČO' => [['client_snapshot' => self::client([
            'company_name' => 'Example Trading GmbH', 'street' => 'Musterstraße 12', 'city' => 'Berlin', 'zip' => '10115',
            'country_iso2' => 'DE', 'country_name_cs' => 'Německo', 'country_name_en' => 'Germany',
            'ic' => null, 'dic' => 'DE123456789', 'tax_number' => '27/123/45678',
        ])]];
        yield 'odběratel osoba bez IČO a DIČ, bez PSČ a města' => [['client_snapshot' => self::client([
            'company_name' => 'Petr Zkušební', 'first_name' => 'Petr', 'last_name' => 'Zkušební',
            'zip' => '', 'city' => '', 'ic' => null, 'dic' => null,
        ])]];
        yield 'koncový zákazník' => [['is_simplified' => 1, 'payment_method' => 'cash', 'client_snapshot' => self::client(['is_walk_in' => true])]];
    }

    /**
     * Kompaktní hlavička jen přeskládá: kromě druhého výskytu názvu firmy nese stejná
     * slova jako dnešní (země, IČO, DIČ, data, symboly, úhrada, odkaz na fakturu, ISDOC).
     *
     * @param array<string,mixed> $invoice
     * @param array<string,mixed> $supplier
     */
    #[DataProvider('documents')]
    public function testCompactHeaderLosesNothingButTheRepeatedCompanyName(array $invoice, array $supplier, string $label): void
    {
        $default = $this->renderer->renderHtml($invoice + $this->invoice($supplier), includeCss: false, hasIsdocAttachment: true);
        $compact = $this->renderer->renderHtml($invoice + $this->invoice(['invoice_pdf_compact_header' => 1] + $supplier), includeCss: false, hasIsdocAttachment: true);

        // Mezery uvnitř označení jsou nezlomitelné, řádek se láme jen mezi celky.
        self::assertMatchesRegularExpression('~<span class="doc-type hc">' . preg_quote(str_replace(' ', '&nbsp;', $label), '~') . '</span>~u', $compact);
        $expected = self::words($default);
        foreach (['Testovací', 'dodavatel', 's.r.o.'] as $word) {
            unset($expected[array_search($word, $expected, true)]);
        }
        $expected = array_values($expected);
        sort($expected, SORT_STRING);
        $actual = self::words($compact);
        sort($actual, SORT_STRING);
        self::assertSame($expected, $actual);
    }

    /** Vystavil, černobílá faktura a patička s bankou z živé firmy spolu s kompaktní hlavičkou. */
    public function testCompactHeaderCombinesWithIssuedByMonochromeAndBankFooter(): void
    {
        $pdo = Bootstrap::buildContainer()->get(Connection::class)->pdo();
        $pdo->beginTransaction();
        try {
            $supplierId = $this->createIsolatedSupplier($pdo, 1);
            $pdo->prepare('UPDATE supplier SET invoice_pdf_compact_header = 1, invoice_pdf_show_issued_by = 1,
                invoice_pdf_monochrome = 1, invoice_pdf_bank_in_footer = 1 WHERE id = ?')->execute([$supplierId]);
            $invoice = ['supplier_id' => $supplierId, 'issued_by_name' => 'Jana Testovací'] + $this->invoice();
            $invoice['bank_snapshot'] = json_encode([
                'account_number' => '1000000005', 'bank_code' => '0100',
                'bank_name' => 'Syntetická banka', 'iban' => null, 'bic' => null,
            ], JSON_THROW_ON_ERROR);

            $rendered = $this->renderer->renderHtmlAndCss($invoice);

            self::assertStringContainsString('<table class="head head-compact">', $rendered['body']);
            self::assertMatchesRegularExpression('~<td class="meta-label">Vystavil</td>\s*<td class="meta-value" colspan="3">Jana Testovací</td>~u', $rendered['body']);
            self::assertStringContainsString('class="page-bank"', $rendered['body']);
            self::assertStringContainsString('Úsporná černobílá varianta', $rendered['css']);
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
    }

    /**
     * Logo živé firmy zůstává v řádku s označením a číslem (menší), název vedle loga jen
     * s volbou pdf_logo_show_name. Hlavička s logem se vejde do čtvrtiny A4.
     */
    public function testCompactHeaderKeepsTheLogoAndOptionalNameNextToIt(): void
    {
        $pdo = Bootstrap::buildContainer()->get(Connection::class)->pdo();
        $pdo->beginTransaction();
        $dir = RuntimePaths::storage('supplier-logos');
        $supplierId = 0;
        try {
            $supplierId = $this->createIsolatedSupplier($pdo, 1);
            if (!is_dir($dir)) mkdir($dir, 0755, true);
            $image = imagecreatetruecolor(600, 200);
            imagefill($image, 0, 0, (int) imagecolorallocate($image, 200, 30, 40));
            imagepng($image, $dir . "/sup-{$supplierId}.png");
            $pdo->prepare("UPDATE supplier SET invoice_pdf_compact_header = 1, email_branding_enabled = 1, pdf_logo_show_name = 0,
                display_name = NULL, logo_path = ? WHERE id = ?")->execute(["storage/supplier-logos/sup-{$supplierId}.png", $supplierId]);
            $invoice = ['supplier_id' => $supplierId] + $this->invoice();

            $html = $this->renderer->renderHtml($invoice, includeCss: false);
            self::assertMatchesRegularExpression('~<table class="head head-compact">\s*<tr>\s*<td class="logo-compact"><img src="[^"]+" alt="logo" style="max-width: 40mm; max-height: 9mm;"></td>\s*<td class="doc-type-compact">~u', $html);
            self::assertStringNotContainsString('logo-name', $html);
            self::assertLessThanOrEqual(74.25, $this->itemsTableTopMm($invoice));

            $pdo->prepare('UPDATE supplier SET pdf_logo_show_name = 1 WHERE id = ?')->execute([$supplierId]);
            $html = $this->renderer->renderHtml($invoice, includeCss: false);
            self::assertMatchesRegularExpression('~</td>\s*<td class="logo-name">Testovací dodavatel s.r.o.</td>\s*<td class="doc-type-compact">~u', $html);
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
            foreach (glob($dir . "/sup-{$supplierId}.*") ?: [] as $file) unlink($file);
        }
    }

    /**
     * Hlavička typického dokladu (plátce, odběratel s IČO a DIČ, bankovní spojení,
     * číslo objednávky) od horního okraje A4 po záhlaví tabulky položek: dnes zhruba
     * polovina strany, s volbou nejvýš čtvrtina (74 mm).
     */
    public function testCompactHeaderTakesAtMostAQuarterOfTheA4Page(): void
    {
        $without = $this->itemsTableTopMm($this->invoice());
        $with = $this->itemsTableTopMm($this->invoice(['invoice_pdf_compact_header' => 1]));

        self::assertGreaterThan(120.0, $without);
        self::assertLessThanOrEqual(74.25, $with, sprintf('hlavička %.1f mm', $with));
    }

    public function testCompactStylesheetRulesOnlyShrinkSpacingAndType(): void
    {
        $css = (string) file_get_contents($this->rootDir . '/styles/invoice.css');
        preg_match_all('/(?:head-compact|parties-compact|meta-grid-compact|logo-compact|number-compact|doc-type-compact|\.hc\b)[^{]*\{([^}]*)\}/', $css, $m);

        self::assertGreaterThanOrEqual(10, count($m[1]), 'invoice.css nemá pravidla kompaktní hlavičky');
        foreach ($m[1] as $body) {
            // Barvy a plochy zůstávají ze základních pravidel (černobílá varianta je pokrývá).
            self::assertDoesNotMatchRegularExpression('/(^|;)\s*(color|background|border)/i', $body);
        }
    }

    /** Horní hrana tabulky položek na první straně PDF v mm od horní hrany A4. */
    private function itemsTableTopMm(array $invoice): float
    {
        $rendered = $this->renderer->renderHtmlAndCss($invoice, true);
        $mpdf = new \Mpdf\Mpdf([
            'mode' => 'utf-8', 'format' => 'A4', 'margin_top' => 15, 'margin_bottom' => 18,
            'margin_left' => 12, 'margin_right' => 12, 'tempDir' => sys_get_temp_dir(), ...MpdfFontConfig::options(),
        ]);
        $mpdf->WriteHTML($rendered['css'], \Mpdf\HTMLParserMode::HEADER_CSS);
        // Kotva těsně před tabulkou položek: její Y na stránce = horní hrana tabulky.
        $body = preg_replace('~<table class="items~', '<a name="items-top"></a><table class="items', $rendered['body'], 1);
        $mpdf->WriteHTML((string) $body, \Mpdf\HTMLParserMode::HTML_BODY);
        self::assertArrayHasKey('items-top', $mpdf->internallink);
        return (float) $mpdf->internallink['items-top']['Y'];
    }

    /** @param array<string,mixed> $override */
    private static function client(array $override = []): string
    {
        return json_encode($override + [
            'company_name'    => 'Testovací odběratel a.s.',
            'street'          => 'Zkušební 2',
            'city'            => 'Brno',
            'zip'             => '60200',
            'country_iso2'    => 'CZ',
            'country_name_cs' => 'Česká republika',
            'country_name_en' => 'Czech Republic',
            'ic'              => '87654321',
            'dic'             => 'CZ87654321',
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** @return list<string> viditelná slova HTML bez oddělovačů, které kompaktní hlavička přidává */
    private static function words(string $html): array
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $words = preg_split('/[\s\x{00A0}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_map(static fn (string $w): string => rtrim($w, ','), $words);
        return array_values(array_filter($words, static fn (string $w): bool => $w !== '·' && $w !== ''));
    }

    /** @return array<string,mixed> */
    private function read(\Psr\Http\Message\ResponseInterface $response): array
    {
        $data = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        return (array) ($data['data'] ?? $data);
    }

    /**
     * Typický syntetický doklad: plátce DPH, odběratel s IČO a DIČ, bankovní spojení,
     * číslo objednávky. Snapshot dodavatele je vyplněný, render tedy nesahá na živou firmu.
     *
     * @param array<string,mixed> $supplier
     * @return array<string,mixed>
     */
    private function invoice(array $supplier = []): array
    {
        $line = [
            'vat_rate_snapshot' => 21.0, 'item_kind' => 'standard',
            'oss_applicable' => false, 'oss_consumer_country' => null,
            'quantity' => 1.0, 'unit' => 'ks',
            'unit_price_without_vat' => 100.0, 'total_without_vat' => 100.0,
            'total_vat' => 21.0, 'total_with_vat' => 121.0,
        ];
        return [
            'id'                  => 0,
            'invoice_type'        => 'invoice',
            'status'              => 'issued',
            'language'            => 'cs',
            'currency'            => 'CZK',
            'currency_id'         => 0,
            'client_id'           => 0,
            'supplier_id'         => 0,
            'varsymbol'           => 'KOMP0001',
            'issue_date'          => '2026-07-01',
            'tax_date'            => '2026-07-01',
            'due_date'            => '2026-07-15',
            'paid_at'             => null,
            'amount_to_pay'       => 242.0,
            'paid_total'          => 0.0,
            'parent_invoice_id'   => null,
            'payment_method'      => 'bank_transfer',
            'prices_include_vat'  => false,
            'reverse_charge'      => false,
            'is_simplified'       => 0,
            'branding_profile_id' => null,
            'advance_paid_amount' => 0.0,
            'czk_recap'           => null,
            'project_number'      => 'PO-2026-0457',
            'supplier_snapshot'   => json_encode($supplier + [
                'company_name'    => 'Testovací dodavatel s.r.o.',
                'street'          => 'Zkušební 1',
                'city'            => 'Praha',
                'zip'             => '11000',
                'country_iso2'    => 'CZ',
                'country_name_cs' => 'Česká republika',
                'country_name_en' => 'Czech Republic',
                'ic'              => '12345679',
                'dic'             => 'CZ12345679',
                'is_vat_payer'    => true,
            ], JSON_UNESCAPED_UNICODE),
            'client_snapshot'     => self::client(),
            'bank_snapshot'       => json_encode([
                'account_number' => '1000000005', 'bank_code' => '0100',
                'bank_name' => 'Syntetická banka', 'iban' => null, 'bic' => null,
            ], JSON_UNESCAPED_UNICODE),
            'items'               => [
                $line + ['description' => 'Řetězová sada'],
                $line + ['description' => 'Brzdové destičky'],
            ],
            'totals'              => ['without_vat' => 200.0, 'vat' => 42.0, 'with_vat' => 242.0],
            'vat_breakdown'       => [],
        ];
    }
}
