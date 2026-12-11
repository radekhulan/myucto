<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Import;

use MyInvoice\Service\Import\PohodaXmlParser;
use PHPUnit\Framework\TestCase;

/**
 * Vyúčtování záloh v Pohoda XML (export dodavatele energií): odpočty záloh po řádcích,
 * párovací klíč z textu dokladu, `liquidation` jako částka k úhradě a rekapitulace snížená
 * o zdaněné zálohy bez falešného rozporu. Data jsou syntetická.
 */
final class PohodaXmlParserAdvanceSettlementTest extends TestCase
{
    private const SUPPLY = 2500.123456;
    private const ADV_BASE = 826.446281;
    private const ADV_VAT = 173.553719;

    public function testAdvanceRowsCarryAmountAndPaymentDate(): void
    {
        $inv = $this->parse();

        self::assertCount(3, $inv['advance_items']);
        $first = $inv['advance_items'][0];
        self::assertSame(1000.0, $first['gross']);
        self::assertEqualsWithDelta(self::ADV_BASE, $first['base'], 0.000001);
        self::assertEqualsWithDelta(21.0, (float) $first['vat_rate'], 0.001);
        self::assertSame('2099-03-15', $first['paid_on']);
        self::assertNull($first['source_document_number']);
    }

    public function testPairingKeyComesFromHeaderTextAndNotFromDocumentNumber(): void
    {
        $inv = $this->parse();

        self::assertSame('900111', $inv['pairing_key']);
        self::assertSame('header_text', $inv['pairing_key_source']);
        self::assertSame('Vyúčtování klienta č. 900111', $inv['note_above']);
    }

    public function testPairingKeySourcesInOrder(): void
    {
        $advance = [['sym_par' => '700', 'note' => 'Platba zákazníka č. 800, (platba přijata 2099-01-01)']];
        self::assertSame(['500', 'partner_ext_id'], PohodaXmlParser::pairingKey([['ids' => '500', 'system' => null]], '600', $advance, 'Vyúčtování klienta č. 900'));
        self::assertSame(['600', 'sym_par'], PohodaXmlParser::pairingKey([], '600', $advance, 'Vyúčtování klienta č. 900'));
        self::assertSame(['700', 'advance_sym_par'], PohodaXmlParser::pairingKey([], '', $advance, 'Vyúčtování klienta č. 900'));
        self::assertSame(['900', 'header_text'], PohodaXmlParser::pairingKey([], '', [['note' => 'Platba zákazníka č. 800']], 'Vyúčtování klienta č. 900'));
        self::assertSame(['800', 'advance_note'], PohodaXmlParser::pairingKey([], '', [['note' => 'Platba zákazníka č. 800']], 'Vyúčtování'));
        self::assertSame([null, null], PohodaXmlParser::pairingKey([], '', [], 'Faktura č. 2099000101', '2099000101'), 'Vlastní číslo dokladu klíčem není.');
    }

    public function testDateInText(): void
    {
        self::assertSame('2099-05-15', PohodaXmlParser::dateInText('Platba zákazníka č. 1, (platba přijata 2099-05-15)'));
        self::assertSame('2099-05-15', PohodaXmlParser::dateInText('přijato 15. 5. 2099'));
        self::assertNull(PohodaXmlParser::dateInText('přijato 2099-02-30'));
        self::assertNull(PohodaXmlParser::dateInText('bez data'));
    }

    public function testLiquidationIsPayableOnlyInDataPackAndWhenItMatchesSummary(): void
    {
        $inv = $this->parse();
        self::assertSame(25.15, $inv['monetary']['payable']);

        self::assertNull($this->parse(liquidation: '1000')['monetary'], 'Zbytek po úhradách na rekapitulaci nesedí.');
        self::assertNull($this->parse(root: 'responsePack')['monetary'] ?? null, 'Export z Pohody nese stav likvidace, ne částku k úhradě.');
    }

    public function testTaxedAdvancesDoNotRaiseFalseRecapConflict(): void
    {
        self::assertSame([], $this->parse()['file_issues']);
    }

    public function testHeaderReferencesAreRead(): void
    {
        $inv = $this->parse(extra: '<inv:extId><typ:ids>SRC-1</typ:ids><typ:exSystemName>Transformace</typ:exSystemName></inv:extId>'
            . '<inv:paymentAccount><typ:accountNo>123457</typ:accountNo><typ:bankCode>0100</typ:bankCode></inv:paymentAccount>');

        self::assertSame(['ids' => 'SRC-1', 'system' => 'Transformace'], $inv['ext_id']);
        self::assertSame(['account_number' => '123457', 'bank_code' => '0100'], $inv['payment_account']);
    }

    /** @return array<string,mixed> */
    private function parse(string $root = 'dataPack', ?string $liquidation = null, string $extra = ''): array
    {
        $base = self::SUPPLY - 3 * self::ADV_BASE;
        $vat = self::SUPPLY * 0.21 - 3 * self::ADV_VAT;
        $sum = $base + $vat;
        $liquidation ??= (string) $sum;
        $advances = '';
        foreach (['03', '04', '05'] as $month) {
            $advances .= '<inv:invoiceAdvancePaymentItem><inv:text>Záloha</inv:text><inv:quantity>1</inv:quantity>'
                . '<inv:rateVAT>high</inv:rateVAT><inv:homeCurrency>'
                . '<typ:unitPrice>-' . self::ADV_BASE . '</typ:unitPrice><typ:price>-' . self::ADV_BASE . '</typ:price>'
                . '<typ:priceVAT>-' . self::ADV_VAT . '</typ:priceVAT><typ:priceSum>-1000</typ:priceSum></inv:homeCurrency>'
                . "<inv:note>Platba zákazníka č. 900111, (platba přijata 2099-{$month}-15)</inv:note>"
                . '</inv:invoiceAdvancePaymentItem>';
        }
        $item = self::SUPPLY;
        $rootNs = $root === 'dataPack' ? 'http://www.stormware.cz/schema/version_2/data.xsd' : 'http://www.stormware.cz/schema/version_2/response.xsd';
        $itemEl = $root === 'dataPack' ? 'dataPackItem' : 'responsePackItem';
        $xml = <<<XML
            <dat:{$root} xmlns:dat="{$rootNs}" xmlns:inv="http://www.stormware.cz/schema/version_2/invoice.xsd"
                xmlns:typ="http://www.stormware.cz/schema/version_2/type.xsd" version="2.0" ico="12345678" application="Transformace">
              <dat:{$itemEl} version="2.0">
                <inv:invoice version="2.0">
                  <inv:invoiceHeader>
                    {$extra}
                    <inv:invoiceType>issuedInvoice</inv:invoiceType>
                    <inv:number><typ:numberRequested>2099000101</typ:numberRequested></inv:number>
                    <inv:symVar>2099000101</inv:symVar>
                    <inv:date>2099-06-10</inv:date>
                    <inv:dateTax>2099-05-31</inv:dateTax>
                    <inv:text>Vyúčtování klienta č. 900111</inv:text>
                    <inv:partnerIdentity><typ:address><typ:company>Jana Testovací</typ:company><typ:city>Testov</typ:city><typ:zip>12345</typ:zip></typ:address></inv:partnerIdentity>
                    <inv:liquidation><typ:amountHome>{$liquidation}</typ:amountHome></inv:liquidation>
                  </inv:invoiceHeader>
                  <inv:invoiceDetail>
                    <inv:invoiceItem><inv:text>Dodávka zemního plynu</inv:text><inv:quantity>1</inv:quantity><inv:payVAT>false</inv:payVAT>
                      <inv:rateVAT>high</inv:rateVAT><inv:homeCurrency><typ:unitPrice>{$item}</typ:unitPrice></inv:homeCurrency></inv:invoiceItem>
                    {$advances}
                  </inv:invoiceDetail>
                  <inv:invoiceSummary><inv:homeCurrency>
                    <typ:priceNone>0</typ:priceNone><typ:priceHigh>{$base}</typ:priceHigh>
                    <typ:priceHighVAT rate="21">{$vat}</typ:priceHighVAT><typ:priceHighSum>{$sum}</typ:priceHighSum>
                  </inv:homeCurrency></inv:invoiceSummary>
                </inv:invoice>
              </dat:{$itemEl}>
            </dat:{$root}>
            XML;
        $out = (new PohodaXmlParser())->parse($xml);
        self::assertCount(1, $out['invoices']);
        return $out['invoices'][0];
    }
}
