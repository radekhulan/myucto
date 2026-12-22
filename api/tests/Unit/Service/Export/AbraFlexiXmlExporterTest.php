<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Export;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Repository\TaxConstantsRepository;
use MyInvoice\Service\Export\AbraFlexiXmlExporter;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AbraFlexiXmlExporterTest extends TestCase
{
    /** Řádky číselníku `vat_classifications`, které testy používají. */
    private const CLASSIFICATIONS = [
        '1' => ['dphdp3_line' => '1', 'dphdp3_line_secondary' => null, 'kh_section' => 'A.4', 'kod_pred_pl' => null, 'kh_regime_code' => null],
        '1m' => ['dphdp3_line' => '1', 'dphdp3_line_secondary' => '51', 'kh_section' => 'A.4', 'kod_pred_pl' => null, 'kh_regime_code' => null],
        '1c' => ['dphdp3_line' => '1', 'dphdp3_line_secondary' => null, 'kh_section' => 'A.4', 'kod_pred_pl' => null, 'kh_regime_code' => '1'],
        '2' => ['dphdp3_line' => '2', 'dphdp3_line_secondary' => null, 'kh_section' => 'A.4', 'kod_pred_pl' => null, 'kh_regime_code' => null],
        '3' => ['dphdp3_line' => '50', 'dphdp3_line_secondary' => null, 'kh_section' => null, 'kod_pred_pl' => null, 'kh_regime_code' => null],
        '3m' => ['dphdp3_line' => '50', 'dphdp3_line_secondary' => '51b', 'kh_section' => null, 'kod_pred_pl' => null, 'kh_regime_code' => null],
        '22' => ['dphdp3_line' => '21', 'dphdp3_line_secondary' => null, 'kh_section' => null, 'kod_pred_pl' => null, 'kh_regime_code' => null],
        '25s' => ['dphdp3_line' => '25', 'dphdp3_line_secondary' => null, 'kh_section' => 'A.1', 'kod_pred_pl' => '4', 'kh_regime_code' => null],
        '1z' => ['dphdp3_line' => '1', 'dphdp3_line_secondary' => null, 'kh_section' => 'A.3', 'kod_pred_pl' => null, 'kh_regime_code' => null],
        '33x' => ['dphdp3_line' => '33', 'dphdp3_line_secondary' => null, 'kh_section' => null, 'kod_pred_pl' => null, 'kh_regime_code' => null],
        'mimo' => ['dphdp3_line' => null, 'dphdp3_line_secondary' => null, 'kh_section' => null, 'kod_pred_pl' => null, 'kh_regime_code' => null],
    ];

    private AbraFlexiXmlExporter $exporter;

    protected function setUp(): void
    {
        /** @var InvoiceRepository $repo */
        $repo = (new \ReflectionClass(InvoiceRepository::class))->newInstanceWithoutConstructor();
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE tax_constants (year INTEGER PRIMARY KEY, data TEXT NOT NULL)');
        $db = new Connection($this->createStub(Config::class));
        (new \ReflectionClass($db))->getProperty('pdo')->setValue($db, $pdo);

        $this->exporter = new AbraFlexiXmlExporter($repo, $db, new TaxConstantsRepository($db));
    }

    public function testInvoiceHeaderAndItem(): void
    {
        $xml = $this->build($this->invoice());

        self::assertSame('false', $this->value($xml, '/winstrom/@atomic'));
        self::assertSame('ignore', $this->value($xml, '//faktura-vydana/@update'));
        self::assertSame('code:2610001', $this->value($xml, '//faktura-vydana/id[1]'));
        self::assertSame('ext:myucto:1', $this->value($xml, '//faktura-vydana/id[2]'));
        self::assertSame('code:MYUCTO_FAKTURA', $this->value($xml, '//faktura-vydana/typDokl'));
        self::assertSame('2610001', $this->value($xml, '//faktura-vydana/varSym'));
        self::assertSame('2026-10-05', $this->value($xml, '//faktura-vydana/datVyst'));
        self::assertSame('2026-10-04', $this->value($xml, '//faktura-vydana/duzpPuv'));
        self::assertSame('2026-10-04', $this->value($xml, '//faktura-vydana/datUcto'));
        self::assertSame('Odběratel & syn s.r.o.', $this->value($xml, '//faktura-vydana/nazFirmy'));
        self::assertSame('code:PREVOD', $this->value($xml, '//faktura-vydana/formaUhradyCis'));
        self::assertSame('null', $this->value($xml, '//faktura-vydana/formaUhradyCis/@if-not-found'));
        self::assertSame([
            'nazev' => 'Služba',
            'typPolozkyK' => 'typPolozky.obecny',
            'mnozMj' => '3',
            'typCenyDphK' => 'typCeny.bezDph',
            'typSzbDphK' => 'typSzbDph.dphZakl',
            'szbDph' => '21',
            'cenaMj' => '33.333333',
            'sumZkl' => '100.00',
            'sumDph' => '21.00',
            'sumCelkem' => '121.00',
            'kopClenDph' => 'false',
            'clenDph' => 'code:01-02',
            'mj' => 'code:HOD',
            'clenKonVykDph' => 'code:A.4-5.AUTO',
            'kopClenKonVykDph' => 'false',
        ], $this->items($xml)[0]);
    }

    public function testFileCreatesItsDocumentTypesWithoutOverwritingExistingOnes(): void
    {
        $xml = $this->build($this->invoice());

        self::assertSame(4.0, $this->evaluate($xml, 'count(//typ-faktury-vydane[@update="ignore"])'));
        self::assertSame('typDokladu.zalohFaktura', $this->value($xml, '//typ-faktury-vydane[kod="MYUCTO_ZALOHA"]/typDoklK'));
        self::assertSame('false', $this->value($xml, '//typ-faktury-vydane[kod="MYUCTO_ZALOHA"]/ucetni'));
        self::assertSame('zaokrNa.zadne', $this->value($xml, '//typ-faktury-vydane[kod="MYUCTO_FAKTURA"]/zaokrNaSumK'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function documentTypes(): iterable
    {
        yield 'zálohová faktura' => ['proforma', 'code:MYUCTO_ZALOHA'];
        yield 'dobropis' => ['credit_note', 'code:MYUCTO_DOBROPIS'];
        yield 'daňový doklad k platbě' => ['tax_document', 'code:MYUCTO_DDPP'];
    }

    #[DataProvider('documentTypes')]
    public function testDocumentType(string $invoiceType, string $expected): void
    {
        $xml = $this->build($this->invoice(['invoice_type' => $invoiceType]));

        self::assertSame($expected, $this->value($xml, '//faktura-vydana/typDokl'));
    }

    public function testCreditNoteKeepsNegativeQuantityAndReferencesOriginal(): void
    {
        $xml = $this->build($this->invoice([
            'invoice_type' => 'credit_note',
            'parent_invoice' => ['id' => 9, 'varsymbol' => '2609001', 'status' => 'sent', 'invoice_type' => 'invoice'],
            'items' => [$this->item(['quantity' => -3.0, 'total_without_vat' => -100.0, 'total_vat' => -21.0])],
        ]));

        $item = $this->items($xml)[0];
        self::assertSame('-3', $item['mnozMj']);
        self::assertSame('33.333333', $item['cenaMj']);
        self::assertSame('-121.00', $item['sumCelkem']);
        self::assertSame('Oprava dokladu 2609001', $this->value($xml, '//faktura-vydana/poznam'));
    }

    public function testCreditNoteWithNegativePriceMovesSignToQuantity(): void
    {
        $xml = $this->build($this->invoice([
            'invoice_type' => 'credit_note',
            'rounding' => -0.4,
            'items' => [$this->item(['quantity' => 2.0, 'unit_price_without_vat' => -50.0, 'total_without_vat' => -100.0, 'total_vat' => -21.0])],
        ]));

        [$item, $rounding] = $this->items($xml);
        self::assertSame(['-2', '50', '-100.00'], [$item['mnozMj'], $item['cenaMj'], $item['sumZkl']]);
        self::assertSame(['-1', '0.4', '-0.40'], [$rounding['mnozMj'], $rounding['cenaMj'], $rounding['sumZkl']]);
    }

    public function testPositiveRoundingOfCreditNoteKeepsItsSign(): void
    {
        $xml = $this->build($this->invoice([
            'invoice_type' => 'credit_note',
            'rounding' => 0.4,
            'items' => [$this->item(['quantity' => -1.0, 'total_without_vat' => -100.0, 'total_vat' => -21.0])],
        ]));

        $rounding = $this->items($xml)[1];
        // Kladné množství na dobropisu Flexi odmítne, zápornou cenu přijme.
        self::assertSame(['-1', '-0.4', '0.40'], [$rounding['mnozMj'], $rounding['cenaMj'], $rounding['sumZkl']]);
    }

    public function testLongItemNameIsKeptWholeInNote(): void
    {
        $name = str_repeat('ž', 300);
        $items = $this->items($this->build($this->invoice(['items' => [
            $this->item(['description' => $name]),
            $this->item(['description' => $name, 'item_kind' => 'text']),
            $this->item(),
        ]])));

        foreach ([$items[0], $items[1]] as $item) {
            self::assertSame(255, mb_strlen($item['nazev']));
            self::assertSame($name, $item['poznam']);
        }
        self::assertArrayNotHasKey('poznam', $items[2]);
    }

    public function testInvoiceWithoutNumberIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/nemá číslo/');
        $this->build($this->invoice(['varsymbol' => null]));
    }

    public function testPricesIncludingVatKeepGrossUnitPrice(): void
    {
        $xml = $this->build($this->invoice([
            'prices_include_vat' => 1,
            'items' => [$this->item(['unit_price_without_vat' => 99.99, 'total_without_vat' => 247.9, 'total_vat' => 52.07])],
        ]));

        $item = $this->items($xml)[0];
        self::assertSame(
            ['typCeny.sDph', '99.99', '247.90', '52.07', '299.97'],
            [$item['typCenyDphK'], $item['cenaMj'], $item['sumZkl'], $item['sumDph'], $item['sumCelkem']],
        );
    }

    public function testForeignCurrencyUsesForeignAmountsAndRate(): void
    {
        $xml = $this->build($this->invoice([
            'currency' => 'EUR',
            'exchange_rate' => 24.515,
            'client_snapshot' => ['company_name' => 'Kunde GmbH', 'country_iso2' => 'DE', 'dic' => 'DE123456789'],
            'items' => [$this->item(['vat_classification_code' => '22', 'vat_rate_snapshot' => 0.0, 'total_vat' => 0.0])],
        ]));

        self::assertSame('code:EUR', $this->value($xml, '//faktura-vydana/mena'));
        self::assertSame('24.515', $this->value($xml, '//faktura-vydana/kurz'));
        self::assertSame('code:DE', $this->value($xml, '//faktura-vydana/stat'));
        self::assertSame('code:CZ', $this->value($xml, '//faktura-vydana/statDph'));
        $item = $this->items($xml)[0];
        self::assertSame('100.00', $item['sumZklMen']);
        self::assertArrayNotHasKey('sumZkl', $item);
        self::assertSame('code:21', $item['clenDph']);
    }

    /** @return iterable<string, array{string, float, string, ?string}> */
    public static function vatClassifications(): iterable
    {
        yield 'základní sazba' => ['1', 21.0, 'code:01-02', 'code:A.4-5.AUTO'];
        yield 'snížená sazba' => ['2', 12.0, 'code:01-02', 'code:A.4-5.AUTO'];
        yield 'prodej majetku mimo koeficient' => ['1m', 21.0, 'code:01-02, 51 SN', 'code:A.4-5.AUTO'];
        yield 'zvláštní režim § 89' => ['1c', 21.0, 'code:01-02', null];
        yield 'investiční zlato' => ['1z', 21.0, 'code:01-02', null];
        yield 'osvobozeno' => ['3', 0.0, 'code:50', 'code:0.0.'];
        yield 'osvobozeno mimo koeficient' => ['3m', 0.0, 'code:50, 51 BN', 'code:0.0.'];
        yield 'mimo předmět DPH' => ['mimo', 0.0, 'code:000U', 'code:0.0.'];
    }

    #[DataProvider('vatClassifications')]
    public function testVatClassification(string $code, float $rate, string $vatCode, ?string $controlStatementLine): void
    {
        $xml = $this->build($this->invoice(['items' => [$this->item(['vat_classification_code' => $code, 'vat_rate_snapshot' => $rate])]]));

        $item = $this->items($xml)[0];
        self::assertSame($vatCode, $item['clenDph']);
        self::assertSame($controlStatementLine, $item['clenKonVykDph'] ?? null);
    }

    public function testItemWithoutClassificationFallsBackToHeaderThenToDefault(): void
    {
        $item = $this->item(['vat_classification_code' => null]);

        $fromHeader = $this->build($this->invoice(['vat_classification_code' => '1m', 'items' => [$item]]));
        self::assertSame('code:01-02, 51 SN', $this->items($fromHeader)[0]['clenDph']);

        $default = $this->build($this->invoice(['items' => [$item]]));
        self::assertSame('code:01-02', $this->items($default)[0]['clenDph']);

        $zeroRate = $this->build($this->invoice([
            'items' => [$this->item(['vat_classification_code' => null, 'vat_rate_snapshot' => 0.0, 'total_vat' => 0.0])],
        ]));
        self::assertSame('code:000U', $this->items($zeroRate)[0]['clenDph'], 'Flexi by položce bez členění dala 01-02.');
    }

    public function testDomesticReverseChargeHasNoRateAndCarriesSubjectCode(): void
    {
        // Nominální sazba 21 % na položce zůstává, daň je nula.
        $xml = $this->build($this->invoice([
            'reverse_charge' => 1,
            'items' => [$this->item(['vat_classification_code' => null, 'total_vat' => 0.0])],
        ]));

        $item = $this->items($xml)[0];
        self::assertSame('typSzbDph.dphOsv', $item['typSzbDphK']);
        self::assertSame('0', $item['szbDph']);
        self::assertSame('code:25', $item['clenDph']);
        self::assertSame('code:4', $item['dphPren']);
        self::assertSame('code:A.1.', $item['clenKonVykDph']);
    }

    /** @return iterable<string, array{string, float, string}> */
    public static function historicalRates(): iterable
    {
        yield '12 % v roce 2026' => ['2026-10-04', 12.0, 'typSzbDph.dphSniz'];
        yield '15 % v roce 2023' => ['2023-10-04', 15.0, 'typSzbDph.dphSniz'];
        yield '10 % v roce 2023' => ['2023-10-04', 10.0, 'typSzbDph.dphSniz2'];
    }

    #[DataProvider('historicalRates')]
    public function testReducedRateLevels(string $taxDate, float $rate, string $level): void
    {
        $xml = $this->build($this->invoice([
            'tax_date' => $taxDate,
            'items' => [$this->item(['vat_classification_code' => '2', 'vat_rate_snapshot' => $rate])],
        ]));

        self::assertSame($level, $this->items($xml)[0]['typSzbDphK']);
    }

    public function testNonPayerAndPenaltyStayOutsideVat(): void
    {
        $nonPayer = $this->build($this->invoice(['supplier_snapshot' => ['is_vat_payer' => false]]));
        self::assertSame('code:000U', $this->items($nonPayer)[0]['clenDph']);

        $penalty = $this->build($this->invoice(['invoice_type' => 'penalty', 'vat_classification_code' => '1']));
        self::assertSame('code:000U', $this->items($penalty)[0]['clenDph']);
    }

    public function testZeroRateItemWithDomesticCodeStaysOutsideVat(): void
    {
        $xml = $this->build($this->invoice(['items' => [
            $this->item(['vat_classification_code' => '1', 'vat_rate_snapshot' => 0.0, 'total_vat' => 0.0]),
        ]]));

        $item = $this->items($xml)[0];
        self::assertSame(['code:000U', 'code:0.0.'], [$item['clenDph'], $item['clenKonVykDph']]);
    }

    public function testOnlineCardUsesTheFlexiCardForm(): void
    {
        $form = '//faktura-vydana/formaUhradyCis';
        $card = $this->value($this->build($this->invoice(['payment_method' => 'card'])), $form);
        self::assertStringContainsString('KARTA', (string) $card);
        self::assertSame($card, $this->value($this->build($this->invoice(['payment_method' => 'card_online'])), $form));
    }

    public function testDocumentTurnsOffFlexiRounding(): void
    {
        $xml = $this->build($this->invoice(['payment_method' => 'cash']));

        self::assertSame('zaokrJak.matem', $this->value($xml, '//faktura-vydana/zaokrJakSumK'));
        self::assertSame('zaokrNa.zadne', $this->value($xml, '//faktura-vydana/zaokrNaSumK'));
    }

    public function testTextAndZeroQuantityRowsBecomeTextRows(): void
    {
        $xml = $this->build($this->invoice(['items' => [
            $this->item(['item_kind' => 'text', 'description' => 'Nadpis', 'quantity' => 0.0]),
            $this->item(['description' => 'Zdarma', 'quantity' => 0.0, 'total_without_vat' => 0.0, 'total_vat' => 0.0]),
        ]]));

        self::assertSame([
            ['nazev' => 'Nadpis', 'typPolozkyK' => 'typPolozky.text'],
            ['nazev' => 'Zdarma', 'typPolozkyK' => 'typPolozky.text'],
        ], $this->items($xml));
    }

    public function testDurationItemExportsHoursWithinFlexiPrecision(): void
    {
        $xml = $this->build($this->invoice(['items' => [$this->item(['quantity' => 0.333, 'duration_minutes' => 20])]]));

        self::assertSame('0.333333', $this->items($xml)[0]['mnozMj']);
    }

    public function testAdvanceDeductedInHeaderFollowsItsAdvanceInvoice(): void
    {
        $xml = $this->build(
            $this->invoice([
                'id' => 2,
                'varsymbol' => '2610002',
                'advance_paid_amount' => 60.5,
                'parent_invoice' => ['id' => 7, 'varsymbol' => '92610001', 'status' => 'paid', 'invoice_type' => 'proforma'],
            ]),
            $this->invoice(['id' => 7, 'varsymbol' => '92610001', 'invoice_type' => 'proforma']),
        );

        self::assertSame('92610001', $this->value($xml, '//faktura-vydana[1]/kod'), 'Záloha musí být v souboru před fakturou.');
        self::assertSame('60.50', $this->value($xml, '//odpocet/castkaMen'));
        self::assertSame('code:92610001', $this->value($xml, '//odpocet/doklad'));
        self::assertNull($this->value($xml, '//faktura-vydana[2]/poznam'));
    }

    /** @return iterable<string, array{float, ?string, string}> */
    public static function advanceControlStatementLines(): iterable
    {
        yield 'nad limit, doplatek pod limitem' => [50000.0, 'CZ12345678', 'code:A.4.-0'];
        yield 'přesně limit' => [10000.0, 'CZ12345678', 'code:A.5.'];
        yield 'nad limit bez DIČ' => [50000.0, null, 'code:A.5.'];
    }

    #[DataProvider('advanceControlStatementLines')]
    public function testControlStatementLineOfInvoiceWithDeductedAdvance(float $total, ?string $dic, string $expected): void
    {
        $xml = $this->build($this->invoice([
            'total_with_vat' => $total,
            'advance_paid_amount' => 9000.0,
            'client_snapshot' => ['company_name' => 'Odběratel', 'country_iso2' => 'CZ', 'dic' => $dic],
            'parent_invoice' => ['id' => 7, 'varsymbol' => '92610001', 'status' => 'paid', 'invoice_type' => 'proforma'],
        ]));

        self::assertSame($expected, $this->items($xml)[0]['clenKonVykDph']);
    }

    public function testAdvanceWithoutKnownDocumentIsOnlyNoted(): void
    {
        $xml = $this->build($this->invoice(['advance_paid_amount' => 60.5]));

        self::assertNull($this->value($xml, '//odpocty-zaloh'));
        self::assertSame('Uhrazeno zálohou: 60.50 CZK', $this->value($xml, '//faktura-vydana/poznam'));
    }

    public function testPaymentTaxDocumentDoesNotDeductItsOwnAdvance(): void
    {
        $xml = $this->build($this->invoice([
            'invoice_type' => 'tax_document',
            'advance_paid_amount' => 121.0,
            'parent_invoice' => ['id' => 7, 'varsymbol' => '92610001', 'status' => 'paid', 'invoice_type' => 'proforma'],
        ]));

        self::assertNull($this->value($xml, '//odpocty-zaloh'));
        self::assertNull($this->value($xml, '//faktura-vydana/poznam'));
    }

    public function testControlCharactersAreRemoved(): void
    {
        $xml = $this->build($this->invoice(['items' => [$this->item(['description' => "Text\x0B s <značkou>"])]]));

        self::assertSame('Text s <značkou>', $this->items($xml)[0]['nazev']);
    }

    public function testOssDocumentIsRejected(): void
    {
        $this->expectExceptionMessageMatches('/OSS.*2610001/');
        $this->build($this->invoice(['items' => [$this->item(['oss_applicable' => 1])]]));
    }

    public function testUnknownClassificationIsRejected(): void
    {
        $this->expectExceptionMessageMatches('/2610001.*neznámou.*XX/');
        $this->build($this->invoice(['items' => [$this->item(['vat_classification_code' => 'XX'])]]));
    }

    public function testReturnLineWithoutFlexiCodeIsRejected(): void
    {
        $this->expectExceptionMessageMatches('/ř\. 33/');
        $this->build($this->invoice(['items' => [$this->item(['vat_classification_code' => '33x'])]]));
    }

    /** @param array<string,mixed> ...$invoices */
    private function build(array ...$invoices): string
    {
        return $this->exporter->buildXml($invoices, self::CLASSIFICATIONS);
    }

    private function evaluate(string $xml, string $expr): mixed
    {
        $dom = new \DOMDocument();
        self::assertTrue($dom->loadXML($xml), 'ABRA Flexi XML není well-formed.');
        return (new \DOMXPath($dom))->evaluate($expr);
    }

    private function value(string $xml, string $expr): ?string
    {
        return $this->evaluate($xml, $expr)->item(0)?->textContent;
    }

    /** @return list<array<string,string>> */
    private function items(string $xml): array
    {
        $items = [];
        foreach ($this->evaluate($xml, '//faktura-vydana-polozka') as $node) {
            $item = [];
            foreach ($node->childNodes as $child) {
                if ($child instanceof \DOMElement) {
                    $item[$child->nodeName] = $child->textContent;
                }
            }
            $items[] = $item;
        }
        return $items;
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function invoice(array $overrides = []): array
    {
        return array_merge([
            'id' => 1,
            'invoice_type' => 'invoice',
            'varsymbol' => '2610001',
            'issue_date' => '2026-10-05',
            'tax_date' => '2026-10-04',
            'due_date' => '2026-10-19',
            'currency' => 'CZK',
            'payment_method' => 'bank_transfer',
            'client_snapshot' => ['company_name' => 'Odběratel & syn s.r.o.', 'country_iso2' => 'CZ', 'ic' => '12345678', 'dic' => 'CZ12345678'],
            'supplier_snapshot' => ['is_vat_payer' => true],
            'total_with_vat' => 121.0,
            'items' => [$this->item()],
        ], $overrides);
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function item(array $overrides = []): array
    {
        return array_merge([
            'description' => 'Služba',
            'quantity' => 3.0,
            'unit' => 'hod',
            'unit_price_without_vat' => 33.333333,
            'vat_rate_snapshot' => 21.0,
            'vat_classification_code' => '1',
            'total_without_vat' => 100.0,
            'total_vat' => 21.0,
        ], $overrides);
    }
}
