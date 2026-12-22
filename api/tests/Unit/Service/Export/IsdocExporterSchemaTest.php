<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Export;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Service\Export\IsdocExporter;
use MyInvoice\Service\Import\IsdocParser;
use PHPUnit\Framework\TestCase;

/**
 * Validuje výstup IsdocExporter::buildXml() proti oficiálnímu XSD
 * (api/xsd/isdoc-invoice-6.0.2.xsd, staženo z https://isdoc.cz/6.0.2/xsd/).
 *
 * Co test chytá: strukturální regrese — pořadí elementů v sekvenci, povinné
 * elementy, datové typy. Element ordering je v exportéru ručně udržované (viz
 * komentáře "přesné pořadí dle isdoc-invoice-6.0.2.xsd"), takže je křehké.
 *
 * Co test NEchytá: business-rule omezení, která čisté XSD neumí vyjádřit. ISDOC
 * 6.0.2 nemá žádný <xs:assert> a `LineExtensionAmountCurr` je minOccurs="0", takže
 * pravidlo "doklad v cizí měně musí nést *Curr hodnoty" se validací neověří —
 * to je Schematron-level kontrola. Cizoměnové faktury proto projdou XSD validací
 * i s aktuálním (vůči standardu nekonformním) mapováním cizí měny do <UnitPrice>.
 */
final class IsdocExporterSchemaTest extends TestCase
{
    private const XSD = __DIR__ . '/../../../../xsd/isdoc-invoice-6.0.2.xsd';

    private IsdocExporter $exporter;

    protected function setUp(): void
    {
        if (!is_file(self::XSD)) {
            self::markTestSkipped('ISDOC XSD chybí — spusť cmd/download-xsd.sh isdoc.');
        }
        // buildXml() pracuje čistě nad polem; resolve* sahá na DB jen pro
        // supplier_id/client_id > 0. Faktury níže nesou jen snapshoty, takže
        // stuby repo/db nejsou nikdy zavolané.
        $this->exporter = new IsdocExporter(
            $this->createStub(InvoiceRepository::class),
            $this->createStub(Connection::class),
        );
    }

    public function testDomesticCzkInvoiceIsSchemaValid(): void
    {
        $xml = $this->exporter->buildXml($this->invoice());
        $this->assertValidIsdoc($xml);
        self::assertSame('42', $this->xpathOne($xml, '//i:Payment/i:PaymentMeansCode'));
        self::assertSame('1000000005', $this->xpathOne($xml, '//i:Payment/i:Details/i:ID'));
    }

    public function testOnlineCardOmitsTransferInstructionsEvenWithBankSnapshot(): void
    {
        $xml = $this->exporter->buildXml($this->invoice([
            'payment_method' => 'card_online',
            'amount_to_pay' => 3049.2,
        ]));

        $this->assertValidIsdoc($xml);
        self::assertSame('48', $this->xpathOne($xml, '//i:Payment/i:PaymentMeansCode'));
        self::assertSame('3049.20', $this->xpathOne($xml, '//i:Payment/i:PaidAmount'));
        self::assertSame(0, $this->xpathCount($xml, '//i:Payment/i:Details'));
        $parsed = (new IsdocParser())->parse($xml)['invoices'][0];
        self::assertSame('card', $parsed['payment_method'] ?? null);
    }

    public function testOnlineCardWithoutBankKeepsPaymentInLocalCurrency(): void
    {
        $xml = $this->exporter->buildXml($this->invoice([
            'payment_method' => 'card_online',
            'bank_snapshot' => null,
            'currency' => 'EUR',
            'exchange_rate' => 24.36,
            'amount_to_pay' => 3049.2,
        ]));

        $this->assertValidIsdoc($xml);
        self::assertSame('48', $this->xpathOne($xml, '//i:Payment/i:PaymentMeansCode'));
        self::assertSame('74278.51', $this->xpathOne($xml, '//i:Payment/i:PaidAmount'));
        self::assertSame(0, $this->xpathCount($xml, '//i:Payment/i:Details'));
    }

    public function testMixedPaymentMeansDoNotForceCardOnImport(): void
    {
        $xml = $this->exporter->buildXml($this->invoice([
            'payment_method' => 'card_online',
            'amount_to_pay' => 3049.2,
            'retention_mode' => 'amount',
            'retention_amount' => 1000.0,
            'retention_due_date' => '2027-05-18',
        ]));

        $this->assertValidIsdoc($xml);
        self::assertSame(2, $this->xpathCount($xml, '//i:Payment[i:PaymentMeansCode="48"]'));
        $parser = new IsdocParser();
        self::assertSame('card', $parser->parse($xml)['invoices'][0]['payment_method'] ?? null);
        $mixed = preg_replace('~<PaymentMeansCode>48</PaymentMeansCode>~', '<PaymentMeansCode>42</PaymentMeansCode>', $xml, 1);
        self::assertSame(1, $this->xpathCount($mixed, '//i:Payment[i:PaymentMeansCode="42"]'));
        self::assertNull($parser->parse($mixed)['invoices'][0]['payment_method'] ?? null);
    }

    public function testMinuteDurationKeepsHourlyUnitRateAndAuthoritativeLineTotal(): void
    {
        $xml = $this->exporter->buildXml($this->invoice([
            'items' => [$this->item([
                'description' => 'Jedna minuta konzultace',
                'duration_minutes' => 1,
                'quantity' => 0.017,
                'unit' => 'h',
                'unit_price_without_vat' => 1000.123456,
                'total_without_vat' => 16.67,
                'total_vat' => 3.50,
                'total_with_vat' => 20.17,
            ])],
            'vat_breakdown' => [['rate' => 21.0, 'base' => 16.67, 'vat' => 3.50]],
            'totals' => ['without_vat' => 16.67, 'with_vat' => 20.17, 'rounding' => 0.0],
            'amount_to_pay' => 20.17,
        ]));

        $this->assertValidIsdoc($xml);
        self::assertSame('0.016666666667', $this->xpathOne($xml, '//i:InvoiceLine/i:InvoicedQuantity'));
        self::assertSame('h', $this->xpathAttribute($xml, '//i:InvoiceLine/i:InvoicedQuantity', 'unitCode'));
        self::assertSame('1000.123456', $this->xpathOne($xml, '//i:InvoiceLine/i:UnitPrice'));
        self::assertSame('16.67', $this->xpathOne($xml, '//i:InvoiceLine/i:LineExtensionAmount'));
    }

    public function testHalfCentMinuteBoundaryKeepsAuthoritativeRoundedTotal(): void
    {
        $xml = $this->exporter->buildXml($this->invoice([
            'items' => [$this->item([
                'duration_minutes' => 2,
                'quantity' => 0.033,
                'unit' => 'h',
                'unit_price_without_vat' => 0.15,
                'vat_rate_snapshot' => 0.0,
                'total_without_vat' => 0.01,
                'total_vat' => 0.0,
                'total_with_vat' => 0.01,
            ])],
            'vat_breakdown' => [['rate' => 0.0, 'base' => 0.01, 'vat' => 0.0]],
            'totals' => ['without_vat' => 0.01, 'with_vat' => 0.01, 'rounding' => 0.0],
            'amount_to_pay' => 0.01,
        ]));

        $this->assertValidIsdoc($xml);
        self::assertSame('0.033333333333', $this->xpathOne($xml, '//i:InvoiceLine/i:InvoicedQuantity'));
        self::assertSame('0.15', $this->xpathOne($xml, '//i:InvoiceLine/i:UnitPrice'));
        self::assertSame('0.01', $this->xpathOne($xml, '//i:InvoiceLine/i:LineExtensionAmount'));
    }

    public function testTerminatingMinuteQuantitiesRoundTripWithExactDuration(): void
    {
        $parser = new IsdocParser();

        foreach ([60 => 0.70, 30 => 0.35, 15 => 0.18, 1 => 0.01, -15 => -0.18] as $minutes => $lineTotal) {
            $xml = $this->exporter->buildXml($this->invoice([
                'invoice_type' => $minutes < 0 ? 'credit_note' : 'invoice',
                'items' => [$this->item([
                    'duration_minutes' => $minutes,
                    'quantity' => $minutes / 60,
                    'unit' => 'hod',
                    'unit_price_without_vat' => 0.70,
                    'vat_rate_snapshot' => 0.0,
                    'total_without_vat' => $lineTotal,
                    'total_vat' => 0.0,
                    'total_with_vat' => $lineTotal,
                ])],
                'vat_breakdown' => [['rate' => 0.0, 'base' => $lineTotal, 'vat' => 0.0]],
                'totals' => ['without_vat' => $lineTotal, 'with_vat' => $lineTotal, 'rounding' => 0.0],
                'amount_to_pay' => $lineTotal,
            ]));

            $this->assertValidIsdoc($xml);
            self::assertStringContainsString(
                sprintf('id="1" durationMinutes="%d"', $minutes),
                $xml,
            );
            $item = $parser->parse($xml)['invoices'][0]['items'][0];
            self::assertSame($minutes, $item['duration_minutes']);
            self::assertSame(0.70, $item['unit_price_without_vat']);
        }
    }

    public function testLegacyInvoiceDoesNotGainTimeBillingExtension(): void
    {
        $xml = $this->exporter->buildXml($this->invoice());

        $this->assertValidIsdoc($xml);
        self::assertStringNotContainsString('TimeBilling', $xml);
        self::assertStringNotContainsString('DurationMinutes', $xml);
    }

    public function testExportAppliesFinalizerToEveryInvoiceXml(): void
    {
        $repo = $this->createStub(InvoiceRepository::class);
        $repo->method('find')->willReturnCallback(fn (int $id): array => $this->invoice([
            'id' => $id, 'varsymbol' => "2026{$id}",
        ]));
        $exporter = new IsdocExporter($repo, $this->createStub(Connection::class));
        $seen = [];
        $finalize = function (string $xml, array $invoice) use (&$seen): string {
            $seen[] = (int) $invoice['id'];
            return $xml . '<!-- finalized -->';
        };

        self::assertStringEndsWith('<!-- finalized -->', $exporter->export([1], '', $finalize)['content']);
        $exporter->export([2, 3], '', $finalize);
        self::assertSame([1, 2, 3], $seen);
    }

    public function testExportFilenamesCannotEscapeArchiveDirectory(): void
    {
        $repo = $this->createStub(InvoiceRepository::class);
        $repo->method('find')->willReturnCallback(fn (int $id): array => $this->invoice([
            'id' => $id, 'varsymbol' => "/../../synthetic-{$id}\\name\r\n",
        ]));
        $exporter = new IsdocExporter($repo, $this->createStub(Connection::class));
        $single = $exporter->export([1]);
        self::assertDoesNotMatchRegularExpression('~[/\\\\\r\n]~', $single['filename']);
        $output = $exporter->export([1, 2]);
        $path = tempnam(sys_get_temp_dir(), 'isdoc-security-');
        try {
            file_put_contents($path, $output['content']);
            $zip = new \ZipArchive();
            self::assertTrue($zip->open($path));
            self::assertSame(2, $zip->numFiles);
            for ($i = 0; $i < $zip->numFiles; $i++) {
                self::assertDoesNotMatchRegularExpression('~[/\\\\\r\n]~', $zip->getNameIndex($i));
            }
            $zip->close();
        } finally {
            unlink($path);
        }
    }

    public function testForeignCurrencyInvoiceIsSchemaValid(): void
    {
        $xml = $this->exporter->buildXml($this->invoice([
            'currency'      => 'EUR',
            'exchange_rate' => 24.36,
        ]));
        $this->assertValidIsdoc($xml);
    }

    public function testLegacyHourlyForeignRateKeepsTwoDecimalCurrencyFormatting(): void
    {
        $xml = $this->exporter->buildXml($this->invoice([
            'currency' => 'EUR',
            'exchange_rate' => 24.36456,
            'items' => [$this->item([
                'duration_minutes' => null,
                'unit' => 'h',
                'unit_price_without_vat' => 121.0,
            ])],
        ]));

        self::assertSame('2948.11', $this->xpathOne($xml, '//i:InvoiceLine/i:UnitPrice'));
    }

    public function testCreditNoteIsSchemaValid(): void
    {
        $this->assertValidIsdoc($this->exporter->buildXml($this->invoice([
            'invoice_type' => 'credit_note',
        ])));
    }

    // ─── DocumentType číselník (ISDOC 6.0.2) + nedaňový doklad (4.1.5) ───

    public function testCreditNoteIsDocumentType2(): void
    {
        $xml = $this->exporter->buildXml($this->invoice(['invoice_type' => 'credit_note']));
        self::assertSame('2', $this->xpathOne($xml, '//i:Invoice/i:DocumentType'));
    }

    public function testProformaIsDocumentType4AndNonTax(): void
    {
        // Zálohová faktura = nedaňový zálohový list (DocumentType 4). Dle ISDOC 4.1.5 musí
        // být doklad i všechny jeho řádky nedaňové → VATApplicable=false na úrovni dokladu
        // i uvnitř každého ClassifiedTaxCategory. Výstup musí být validní vůči XSD.
        $xml = $this->exporter->buildXml($this->invoice([
            'invoice_type' => 'proforma',
            'items'        => [
                $this->item(['description' => 'Vývoj', 'quantity' => 10.0, 'unit_price_without_vat' => 1000.0]),
                $this->item(['description' => 'Konzultace', 'quantity' => 2.0, 'unit_price_without_vat' => 1500.0, 'vat_rate_snapshot' => 12.0]),
            ],
            'vat_breakdown' => [
                ['rate' => 21.0, 'base' => 10000.0, 'vat' => 2100.0],
                ['rate' => 12.0, 'base' => 3000.0,  'vat' => 360.0],
            ],
            'totals'        => ['without_vat' => 13000.0, 'with_vat' => 15460.0, 'rounding' => 0.0],
            'amount_to_pay' => 15460.0,
        ]));

        $this->assertValidIsdoc($xml);
        self::assertSame('4', $this->xpathOne($xml, '//i:Invoice/i:DocumentType'));
        self::assertSame('false', $this->xpathOne($xml, '//i:Invoice/i:VATApplicable'));

        // 4.1.5: každý řádek nedaňový — VATApplicable=false v ClassifiedTaxCategory.
        self::assertSame(2, $this->xpathCount($xml, '//i:InvoiceLine'));
        self::assertSame(2, $this->xpathCount($xml, '//i:InvoiceLine/i:ClassifiedTaxCategory[i:VATApplicable="false"]'));
    }

    public function testMissingCustomerIcEmitsEmptyIdNotZero(): void
    {
        // Odběratel bez IČO (B2C / fyzická osoba) → <ID> prázdné, ne fiktivní "0".
        // XSD to dovolí (IDType = neomezený xs:string) a doklad zůstává validní.
        $xml = $this->exporter->buildXml($this->invoice([
            'client_snapshot' => [
                'company_name' => 'Jan Novák',
                'street'       => 'Nádražní 7',
                'city'         => 'Ostrava',
                'zip'          => '70030',
                'country_iso2' => 'CZ',
            ],
        ]));

        $this->assertValidIsdoc($xml);
        self::assertSame('', $this->xpathOne($xml, '//i:AccountingCustomerParty/i:Party/i:PartyIdentification/i:ID'));
        // Dodavatel (tenant) IČO má → není prázdné.
        self::assertSame('01698401', $this->xpathOne($xml, '//i:AccountingSupplierParty/i:Party/i:PartyIdentification/i:ID'));
    }

    public function testTaxInvoiceLinesOmitVatApplicable(): void
    {
        // Obrácené pravidlo neplatí: na daňovém dokladu řádky VATApplicable mít nemusejí
        // (vynecháváme ho → položka je daňová). Pojistka proti regresi 4.1.5 do druhé strany.
        $xml = $this->exporter->buildXml($this->invoice());
        self::assertSame('true', $this->xpathOne($xml, '//i:Invoice/i:VATApplicable'));
        self::assertSame(0, $this->xpathCount($xml, '//i:InvoiceLine/i:ClassifiedTaxCategory/i:VATApplicable'));
    }

    public function testReverseChargeInvoiceIsSchemaValid(): void
    {
        $this->assertValidIsdoc($this->exporter->buildXml($this->invoice([
            'reverse_charge' => true,
        ])));
    }

    public function testReverseChargeUnitPriceTaxInclusiveMatchesNet(): void
    {
        // Tuzemský §92 reverse charge: nominální sazba 21 %, ale daň se přenáší → 0.
        // Jednotková cena s DPH NESMÍ být dopočtena nominální sazbou (to by dalo falešné
        // brutto 121 000 vedle LineExtensionAmountTaxInclusive 100 000 → řádek by si protiřečil).
        // Musí sednout na řádkový total_with_vat (= netto, daň 0).
        $xml = $this->exporter->buildXml($this->invoice([
            'reverse_charge' => true,
            'items'          => [$this->item([
                'quantity'               => 1.0,
                'unit_price_without_vat' => 100000.0,
                'vat_rate_snapshot'      => 21.0,
                'total_without_vat'      => 100000.0,
                'total_vat'              => 0.0,
                'total_with_vat'         => 100000.0,
            ])],
            'vat_breakdown'  => [['rate' => 21.0, 'base' => 100000.0, 'vat' => 0.0]],
            'totals'         => ['without_vat' => 100000.0, 'with_vat' => 100000.0, 'rounding' => 0.0],
            'amount_to_pay'  => 100000.0,
        ]));

        $this->assertValidIsdoc($xml);
        self::assertSame('100000.00', $this->xpathOne($xml, '//i:InvoiceLine/i:UnitPrice'));
        self::assertSame('100000.00', $this->xpathOne($xml, '//i:InvoiceLine/i:UnitPriceTaxInclusive'));
        self::assertSame('100000.00', $this->xpathOne($xml, '//i:InvoiceLine/i:LineExtensionAmountTaxInclusive'));
        self::assertSame('0.00', $this->xpathOne($xml, '//i:InvoiceLine/i:LineExtensionTaxAmount'));
        // Rekapitulace nese RC příznak s nominální sazbou.
        self::assertSame('true', $this->xpathOne($xml, '//i:TaxTotal/i:TaxSubTotal/i:TaxCategory/i:LocalReverseChargeFlag'));
        self::assertSame('21.00', $this->xpathOne($xml, '//i:TaxTotal/i:TaxSubTotal/i:TaxCategory/i:Percent'));
    }

    public function testNormalInvoiceUnitPriceTaxInclusiveIsGross(): void
    {
        // Kontrola, že běžná (ne-RC) faktura má UnitPriceTaxInclusive = brutto (netto + DPH).
        $xml = $this->exporter->buildXml($this->invoice());
        self::assertSame('2520.00', $this->xpathOne($xml, '//i:InvoiceLine/i:UnitPrice'));
        self::assertSame('3049.20', $this->xpathOne($xml, '//i:InvoiceLine/i:UnitPriceTaxInclusive'));
        self::assertSame('3049.20', $this->xpathOne($xml, '//i:InvoiceLine/i:LineExtensionAmountTaxInclusive'));
    }

    public function testMultiItemInvoiceWithProjectAndContractIsSchemaValid(): void
    {
        $this->assertValidIsdoc($this->exporter->buildXml($this->invoice([
            'project_number'  => 'OBJ-2026-12',
            'contract_number' => 'SML-7',
            'items'           => [
                $this->item(['description' => 'Vývoj', 'quantity' => 10.0, 'unit_price_without_vat' => 1000.0]),
                $this->item(['description' => 'Konzultace', 'quantity' => 2.0, 'unit_price_without_vat' => 1500.0, 'vat_rate_snapshot' => 12.0]),
            ],
            'vat_breakdown'   => [
                ['rate' => 21.0, 'base' => 10000.0, 'vat' => 2100.0],
                ['rate' => 12.0, 'base' => 3000.0,  'vat' => 360.0],
            ],
            'totals'          => ['without_vat' => 13000.0, 'with_vat' => 15460.0, 'rounding' => 0.0],
            'amount_to_pay'   => 15460.0,
        ])));
    }

    // ─── Měnová sémantika (business rule, kterou XSD samo nevynutí) ───

    public function testForeignCurrencyEmitsLocalCzkBaseAndForeignCurr(): void
    {
        // 1 ks à 2520 EUR, kurz 24.36 → base v CZK = 61 387.20, Curr v EUR = 2520.00.
        $xml = $this->exporter->buildXml($this->invoice([
            'currency'      => 'EUR',
            'exchange_rate' => 24.36,
            'amount_to_pay' => 3049.2,   // s DPH
        ]));

        // <UnitPrice> je dle ISDOC vždy lokální (CZK) a Curr variantu nemá.
        self::assertSame('61387.20', $this->xpathOne($xml, '//i:InvoiceLine/i:UnitPrice'));
        self::assertNull($this->xpathOne($xml, '//i:InvoiceLine/i:UnitPriceCurr'), 'UnitPrice nemá Curr variantu');

        // LineExtensionAmount: base v CZK, Curr v EUR.
        self::assertSame('2520.00',  $this->xpathOne($xml, '//i:InvoiceLine/i:LineExtensionAmountCurr'));
        self::assertSame('61387.20', $this->xpathOne($xml, '//i:InvoiceLine/i:LineExtensionAmount'));

        // Celková částka k zaplacení: PayableAmount v CZK (3049.2 × 24.36), PayableAmountCurr v EUR.
        self::assertSame('74278.51', $this->xpathOne($xml, '//i:LegalMonetaryTotal/i:PayableAmount'));
        self::assertSame('3049.20',  $this->xpathOne($xml, '//i:LegalMonetaryTotal/i:PayableAmountCurr'));
    }

    public function testForeignImportUsesSourceAmountsInLocalIsdocFields(): void
    {
        $invoice = $this->invoice([
            'currency' => 'EUR',
            'exchange_rate' => 25.12,
            'amount_to_pay' => 8.10,
            'advance_paid_amount' => 4.0,
            'import_total_without_vat_czk' => 251.21,
            'import_total_vat_czk' => 52.76,
            'import_total_with_vat_czk' => 304.0,
            'import_advance_paid_czk' => 100.0,
            'import_amount_to_pay_czk' => 204.0,
            'items' => [[
                'quantity' => 1.0,
                'unit_price_without_vat' => 10.0,
                'vat_rate_snapshot' => 21.0,
                'total_without_vat' => 10.0,
                'total_vat' => 2.10,
                'total_with_vat' => 12.10,
                'import_tax_base_czk' => 251.21,
                'import_tax_vat_czk' => 52.76,
            ]],
            'vat_breakdown' => [['rate' => 21.0, 'base' => 10.0, 'vat' => 2.10]],
            'totals' => ['without_vat' => 10.0, 'with_vat' => 12.10, 'rounding' => 0.0],
            'czk_recap' => ['breakdown' => [['rate' => 21.0, 'base_czk' => 251.21, 'vat_czk' => 52.76, 'with_vat_czk' => 303.97]]],
        ]);
        $xml = $this->exporter->buildXml($invoice);

        $this->assertValidIsdoc($xml);
        self::assertSame('251.21', $this->xpathOne($xml, '//i:InvoiceLine/i:LineExtensionAmount'));
        self::assertSame('52.76', $this->xpathOne($xml, '//i:InvoiceLine/i:LineExtensionTaxAmount'));
        self::assertSame('52.76', $this->xpathOne($xml, '//i:TaxSubTotal/i:TaxAmount'));
        self::assertSame('204.00', $this->xpathOne($xml, '//i:LegalMonetaryTotal/i:PayableAmount'));
        self::assertSame('8.10', $this->xpathOne($xml, '//i:LegalMonetaryTotal/i:PayableAmountCurr'));
        self::assertSame('0.03', $this->xpathOne($xml, '//i:LegalMonetaryTotal/i:PayableRoundingAmount'));
    }

    public function testDomesticInvoiceEmitsNoCurrElementsAndIsUnchanged(): void
    {
        $xml = $this->exporter->buildXml($this->invoice(['amount_to_pay' => 3049.2]));

        // ISDOC pravidlo: bez <ForeignCurrencyCode> nesmí existovat žádný *Curr element.
        self::assertSame(0, substr_count($xml, 'Curr>'), 'CZK faktura nesmí mít žádné *Curr elementy');
        self::assertNull($this->xpathOne($xml, '//i:ForeignCurrencyCode'));

        // Base hodnoty zůstávají v CZK = vstupní hodnoty (kurz 1).
        self::assertSame('2520.00', $this->xpathOne($xml, '//i:InvoiceLine/i:UnitPrice'));
        self::assertSame('3049.20', $this->xpathOne($xml, '//i:LegalMonetaryTotal/i:PayableAmount'));
    }

    public function testForeignCurrencyRoundTripsThroughParser(): void
    {
        // Export EUR faktury → import zpět → jednotková cena musí být v EUR (ne CZK).
        $xml = $this->exporter->buildXml($this->invoice([
            'currency'      => 'EUR',
            'exchange_rate' => 24.36,
            'items'         => [$this->item([
                'quantity'               => 4.0,
                'unit_price_without_vat' => 125.0,
                'total_without_vat'      => 500.0,
                'total_vat'              => 105.0,
                'total_with_vat'         => 605.0,
            ])],
            'vat_breakdown' => [['rate' => 21.0, 'base' => 500.0, 'vat' => 105.0]],
            'totals'        => ['without_vat' => 500.0, 'with_vat' => 605.0, 'rounding' => 0.0],
            'amount_to_pay' => 605.0,
        ]));

        $parsed = (new IsdocParser())->parse($xml);
        $invoice = $parsed['invoices'][0];

        self::assertSame('EUR', $invoice['currency']);
        // LineExtensionAmountCurr (500 EUR) / qty 4 = 125 EUR.
        self::assertSame(125.0, $invoice['items'][0]['unit_price_without_vat']);
    }

    /**
     * Vrátí textový obsah prvního uzlu pro XPath výraz (namespace `i:`), nebo null.
     */
    /**
     * Textový řádek není plnění: v <InvoiceLines> by ho příjemce naimportoval jako
     * nulovou položku. Jde proto do <Note> dokladu, řádky se číslují bez něj a
     * rozšíření o časové položce ukazuje na přečíslovaný řádek.
     */
    public function testTextRowGoesToNoteAndLineIdsStaySequential(): void
    {
        $xml = $this->exporter->buildXml($this->invoice([
            'items' => [
                $this->item(['item_kind' => 'text', 'description' => 'Zakázka: montáž', 'quantity' => 0.0,
                    'unit' => '', 'unit_price_without_vat' => 0.0, 'total_without_vat' => 0.0,
                    'total_vat' => 0.0, 'total_with_vat' => 0.0]),
                $this->item(['description' => 'Konzultace', 'duration_minutes' => 90, 'quantity' => 1.5, 'unit' => 'h',
                    'unit_price_without_vat' => 1680.0]),
                $this->item(['item_kind' => 'text', 'description' => "Materiál\ndodán na stavbu", 'quantity' => 0.0,
                    'unit' => '', 'unit_price_without_vat' => 0.0, 'total_without_vat' => 0.0,
                    'total_vat' => 0.0, 'total_with_vat' => 0.0]),
            ],
        ]));

        $this->assertValidIsdoc($xml);
        self::assertSame(1, $this->xpathCount($xml, '//i:InvoiceLines/i:InvoiceLine'));
        self::assertSame('1', $this->xpathOne($xml, '//i:InvoiceLine/i:ID'));
        self::assertSame('Konzultace', $this->xpathOne($xml, '//i:InvoiceLine/i:Item/i:Description'));
        self::assertSame("Zakázka: montáž\nMateriál\ndodán na stavbu", $this->xpathOne($xml, '/i:Invoice/i:Note'));
        self::assertStringContainsString('<myi:Line id="1" durationMinutes="90"/>', $xml);
    }

    public function testInvoiceWithoutTextRowHasNoNote(): void
    {
        self::assertSame(0, $this->xpathCount($this->exporter->buildXml($this->invoice()), '/i:Invoice/i:Note'));
    }

    /**
     * Pozastávka: PayableAmount zůstává celý dluh, PaymentMeans nese dvě platby
     * (část k úhradě nyní se splatností dokladu, pozastávka se svou splatností).
     */
    public function testRetentionSplitsPaymentsAndKeepsPayableAmount(): void
    {
        $xml = $this->exporter->buildXml($this->invoice([
            'amount_to_pay'      => 3049.2,
            'retention_mode'     => 'percent',
            'retention_percent'  => 10.0,
            'retention_amount'   => 304.92,
            'retention_due_date' => '2027-05-18',
        ]));

        $this->assertValidIsdoc($xml);
        self::assertSame('3049.20', $this->xpathOne($xml, '//i:LegalMonetaryTotal/i:PayableAmount'));
        self::assertSame(2, $this->xpathCount($xml, '//i:PaymentMeans/i:Payment'));
        self::assertSame('2744.28', $this->xpathOne($xml, '//i:PaymentMeans/i:Payment[1]/i:PaidAmount'));
        self::assertSame('2026-05-18', $this->xpathOne($xml, '//i:PaymentMeans/i:Payment[1]/i:Details/i:PaymentDueDate'));
        self::assertSame('304.92', $this->xpathOne($xml, '//i:PaymentMeans/i:Payment[2]/i:PaidAmount'));
        self::assertSame('2027-05-18', $this->xpathOne($xml, '//i:PaymentMeans/i:Payment[2]/i:Details/i:PaymentDueDate'));
        self::assertStringContainsString('Pozastávka 304.92, splatná 2027-05-18', (string) $this->xpathOne($xml, '/i:Invoice/i:Note'));
    }

    /** Pozastávka „do dokončení díla" nemá datum, takže platbou není: jen část nyní + poznámka. */
    public function testRetentionWithoutDueDateEmitsOnlyAmountDueNow(): void
    {
        $xml = $this->exporter->buildXml($this->invoice([
            'amount_to_pay'    => 3049.2,
            'retention_mode'   => 'amount',
            'retention_amount' => 1000.0,
        ]));

        $this->assertValidIsdoc($xml);
        self::assertSame(1, $this->xpathCount($xml, '//i:PaymentMeans/i:Payment'));
        self::assertSame('2049.20', $this->xpathOne($xml, '//i:PaymentMeans/i:Payment[1]/i:PaidAmount'));
        self::assertStringContainsString('splatná po dokončení díla', (string) $this->xpathOne($xml, '/i:Invoice/i:Note'));
    }

    private function xpathOne(string $xml, string $expr): ?string
    {
        $dom = new \DOMDocument();
        $dom->loadXML($xml);
        $xp = new \DOMXPath($dom);
        $xp->registerNamespace('i', 'http://isdoc.cz/namespace/2013');
        $node = $xp->query($expr)->item(0);
        return $node?->textContent;
    }

    /** Počet uzlů odpovídajících XPath výrazu (namespace `i:`). */
    private function xpathCount(string $xml, string $expr): int
    {
        $dom = new \DOMDocument();
        $dom->loadXML($xml);
        $xp = new \DOMXPath($dom);
        $xp->registerNamespace('i', 'http://isdoc.cz/namespace/2013');
        return $xp->query($expr)->length;
    }

    private function xpathAttribute(string $xml, string $expr, string $attribute): ?string
    {
        $dom = new \DOMDocument();
        $dom->loadXML($xml);
        $xp = new \DOMXPath($dom);
        $xp->registerNamespace('i', 'http://isdoc.cz/namespace/2013');
        $node = $xp->query($expr)->item(0);
        return $node instanceof \DOMElement ? $node->getAttribute($attribute) : null;
    }

    /**
     * Reálná data MyInvoice (snapshoty) — co vrací InvoiceRepository::find().
     *
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function invoice(array $overrides = []): array
    {
        $base = [
            'id'               => 1,
            'invoice_type'     => 'invoice',
            'varsymbol'        => '2026001',
            'issue_date'       => '2026-05-04',
            'tax_date'         => '2026-05-04',
            'due_date'         => '2026-05-18',
            'currency'         => 'CZK',
            'exchange_rate'    => null,
            'reverse_charge'   => false,
            'project_number'   => null,
            'contract_number'  => null,
            'advance_paid_amount' => 0.0,
            'amount_to_pay'    => 2520.0,
            'supplier_snapshot' => [
                'ic'           => '01698401',
                'dic'          => 'CZ01698401',
                'company_name' => 'Dodavatel s.r.o.',
                'street'       => 'Zkušební 123/4',
                'city'         => 'Vzorov',
                'zip'          => '10000',
                'country_iso2' => 'CZ',
                'main_email'   => 'fakturace@dodavatel.cz',
            ],
            'client_snapshot'  => [
                'ic'           => '27140130',
                'dic'          => 'CZ27140130',
                'company_name' => 'Odběratel a.s.',
                'street'       => 'Václavské náměstí 1',
                'city'         => 'Praha 1',
                'zip'          => '11000',
                'country_iso2' => 'CZ',
            ],
            'bank_snapshot'    => [
                'account_number' => '1000000005',
                'bank_code'      => '0100',
                'bank_name'      => 'Komerční banka',
            ],
            'items'            => [$this->item()],
            'vat_breakdown'    => [['rate' => 21.0, 'base' => 2520.0, 'vat' => 529.2]],
            'totals'           => ['without_vat' => 2520.0, 'with_vat' => 3049.2, 'rounding' => 0.0],
        ];

        return array_merge($base, $overrides);
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function item(array $overrides = []): array
    {
        return array_merge([
            'description'            => 'Vývoj systému',
            'quantity'               => 1.0,
            'unit'                   => 'ks',
            'unit_price_without_vat' => 2520.0,
            'vat_rate_snapshot'      => 21.0,
            'total_without_vat'      => 2520.0,
            'total_vat'              => 529.2,
            'total_with_vat'         => 3049.2,
        ], $overrides);
    }

    private function assertValidIsdoc(string $xml): void
    {
        $dom = new \DOMDocument();
        self::assertTrue($dom->loadXML($xml), 'Export není well-formed XML.');

        $prev = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $ok = $dom->schemaValidate(self::XSD);
        $errors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (!$ok) {
            $lines = array_map(
                static fn (\LibXMLError $e): string => sprintf('  [ř. %d] %s', $e->line, trim($e->message)),
                $errors,
            );
            self::fail("ISDOC XML není validní vůči isdoc-invoice-6.0.2.xsd:\n" . implode("\n", $lines));
        }

        self::assertTrue($ok);
    }
}
