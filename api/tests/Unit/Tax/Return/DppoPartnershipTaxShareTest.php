<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Return;

use MyInvoice\Service\Tax\Return\DppoReturnCalculator;
use MyInvoice\Service\Tax\Return\DppoXmlBuilder;
use MyInvoice\Service\Tax\Return\PartnershipTaxShare;
use MyInvoice\Service\Tax\Return\UnsupportedCaseDetector;
use MyInvoice\Service\Tax\TaxConstants;
use PHPUnit\Framework\TestCase;

/**
 * Osobní společnosti v DPPO: v.o.s. rozděluje celý základ daně společníkům a daň ze zisku
 * jí nevzniká (§ 18b odst. 1, § 7 odst. 4, § 20 odst. 5 ZDP), k.s. snižuje základ o část
 * připadající komplementářům (§ 20 odst. 4, ř. 201).
 */
final class DppoPartnershipTaxShareTest extends TestCase
{
    /** @return array<string,mixed> */
    private function compute(?string $partnership, array $inputs = [], float $vh = 1000000.0): array
    {
        return (new DppoReturnCalculator())->compute(
            ['vh' => $vh, 'depreciation' => ['tax' => 0, 'accounting' => 0], 'partnership' => $partnership],
            $inputs,
            TaxConstants::forYear(2026),
        );
    }

    /** @param list<array<string,mixed>> $lines */
    private static function line(array $lines, int $n): ?float
    {
        foreach ($lines as $l) {
            if ($l['line'] === $n) {
                return (float) $l['value'];
            }
        }
        return null;
    }

    public function testLegalFormsMapToPartnerships(): void
    {
        self::assertSame(PartnershipTaxShare::VOS, PartnershipTaxShare::forLegalForm('111'));
        self::assertSame(PartnershipTaxShare::KS, PartnershipTaxShare::forLegalForm('113'));
        self::assertNull(PartnershipTaxShare::forLegalForm('112'));
        self::assertNull(PartnershipTaxShare::forLegalForm(null));
    }

    public function testGeneralPartnershipAllocatesWholeBaseToPartnersAndOwesNoTax(): void
    {
        $r = $this->compute(PartnershipTaxShare::VOS);

        self::assertSame(1000000.0, self::line($r['lines'], 200));
        self::assertSame(1000000.0, self::line($r['lines'], 201));
        self::assertSame(0.0, self::line($r['lines'], 220));
        self::assertSame(0.0, self::line($r['lines'], 290));
        self::assertSame(0.0, $r['tax']);
        self::assertSame('none', $r['next_advances']['regime']);
        self::assertSame(1000000.0, $r['summary']['partners_base']);
    }

    public function testGeneralPartnershipLossIsAlsoPartners(): void
    {
        $r = $this->compute(PartnershipTaxShare::VOS, [], -300000.0);

        self::assertSame(-300000.0, self::line($r['lines'], 201));
        self::assertSame(0.0, $r['summary']['base_after_partners']);
    }

    public function testLimitedPartnershipTaxesOnlyLimitedPartnersPart(): void
    {
        $r = $this->compute(PartnershipTaxShare::KS, ['general_partner_share_pct' => 40]);

        self::assertSame(400000.0, self::line($r['lines'], 201));
        self::assertSame(600000.0, self::line($r['lines'], 220));
        self::assertSame(600000.0, self::line($r['lines'], 270));
        self::assertSame(126000.0, $r['tax']);
    }

    public function testLimitedPartnershipDefaultsToStatutoryHalf(): void
    {
        $r = $this->compute(PartnershipTaxShare::KS);

        self::assertSame(500000.0, self::line($r['lines'], 201));
        self::assertSame(105000.0, $r['tax']);
    }

    public function testCompanyIsUnchanged(): void
    {
        $r = $this->compute(null);

        self::assertNull(self::line($r['lines'], 201));
        self::assertSame(210000.0, $r['tax']);
    }

    public function testXmlCarriesLine201And220(): void
    {
        $calc = $this->compute(PartnershipTaxShare::KS, ['general_partner_share_pct' => 40]);
        $result = (new DppoXmlBuilder())->build([
            'company_name' => 'Testovací komanditní společnost', 'ic' => '12345678',
            'country_iso2' => 'CZ', 'taxpayer_type' => 'po', 'financial_office_code' => '451',
        ], 2025, $calc);
        $dom = new \DOMDocument();
        self::assertTrue($dom->loadXML($result['xml']));
        $vetaO = $dom->getElementsByTagName('VetaO')->item(0);
        self::assertInstanceOf(\DOMElement::class, $vetaO);
        self::assertSame('1000000', $vetaO->getAttribute('kc_ii200_200'));
        self::assertSame('400000', $vetaO->getAttribute('kc_ii201_201'));
        self::assertSame('600000', $vetaO->getAttribute('kc_ii_220'));
        self::assertSame('126000', $vetaO->getAttribute('kc_ii_340'));
    }

    public function testDetectorExplainsThatGeneralPartnershipFilesNoReturn(): void
    {
        $findings = UnsupportedCaseDetector::detectForSupplier(['legal_form' => '111', 'taxpayer_type' => 'po'], 'po');
        self::assertContains('partnership_vos_no_return', array_column($findings, 'key'));

        $ks = UnsupportedCaseDetector::detectForSupplier(['legal_form' => '113', 'taxpayer_type' => 'po'], 'po', [], [], ['general_partner_share_pct' => 30]);
        self::assertNotContains('partnership_ks_share_default', array_column($ks, 'key'));
    }
}
