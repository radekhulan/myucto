<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Return;

use MyInvoice\Service\Tax\Return\DppoReturnCalculator;
use MyInvoice\Service\Tax\Return\DppoXmlBuilder;
use MyInvoice\Service\Tax\TaxConstants;
use MyInvoice\Service\Tax\TaxOfficeCatalog;
use PHPUnit\Framework\TestCase;

/**
 * Kód finančního úřadu (`c_ufo_cil`) a územní pracoviště v DPPDP9. DPFO na neplatný
 * kód z Nastavení firmy (čtyřmístný kód mzdových podání, pracoviště cizího úřadu)
 * upozorňovalo, DPPO jen na chybějící kód. Pravidlo je společné
 * ({@see TaxOfficeCatalog::epoFilingProblem}).
 */
final class DppoXmlBuilderTaxOfficeTest extends TestCase
{
    /** @return list<string> */
    private function officeWarnings(string $office, string $workplace): array
    {
        $calc = (new DppoReturnCalculator())->compute(
            ['vh' => 100000, 'depreciation' => ['tax' => 0, 'accounting' => 0]],
            ['tax_paid_advances' => 0],
            TaxConstants::forYear(2025),
        );
        $supplier = [
            'company_name' => 'Ukázková firma s.r.o.', 'street' => 'Zkušební 1', 'city' => 'Vzorov',
            'zip' => '100 00', 'country_iso2' => 'CZ', 'ic' => '12345678', 'dic' => 'CZ12345678',
            'taxpayer_type' => 'po', 'financial_office_code' => $office, 'workplace_code' => $workplace,
            'cz_nace_code' => '62020',
        ];
        $built = (new DppoXmlBuilder())->build($supplier, 2025, $calc);

        return array_values(array_filter(
            $built['warnings'],
            static fn (string $w): bool => str_contains($w, 'finančního úřadu') || str_contains($w, 'Územní pracoviště'),
        ));
    }

    public function testValidOfficeAndWorkplaceDoNotWarn(): void
    {
        self::assertSame([], $this->officeWarnings('451', '2001'));
        self::assertSame([], $this->officeWarnings('451', ''));
    }

    public function testPayrollOfficeCodeWarns(): void
    {
        $warnings = $this->officeWarnings('2000', '');
        self::assertCount(1, $warnings);
        self::assertStringContainsString('není v číselníku EPO', $warnings[0]);
    }

    public function testWorkplaceOfOtherOfficeWarns(): void
    {
        $warnings = $this->officeWarnings('451', '2301');
        self::assertCount(1, $warnings);
        self::assertStringContainsString('nepatří k finančnímu úřadu', $warnings[0]);
    }

    public function testMissingOfficeWarns(): void
    {
        $warnings = $this->officeWarnings('', '');
        self::assertCount(1, $warnings);
        self::assertStringContainsString('fallback 451', $warnings[0]);
    }

    /**
     * Oprávněná osoba právnické osoby: bez ní zkušební EPO 8. 12. 2026 DPPO odmítlo („Jméno/
     * Příjmení/Vztah k právnické osobě oprávněné osoby je třeba vyplnit"), builder mlčel.
     */
    public function testMissingCorporateSignerWarns(): void
    {
        $calc = (new DppoReturnCalculator())->compute(
            ['vh' => 100000, 'depreciation' => ['tax' => 0, 'accounting' => 0]],
            ['tax_paid_advances' => 0],
            TaxConstants::forYear(2025),
        );
        $supplier = [
            'company_name' => 'Ukázková firma s.r.o.', 'ic' => '12345678', 'dic' => 'CZ12345678',
            'taxpayer_type' => 'po', 'financial_office_code' => '451',
        ];
        $signer = ['opr_jmeno' => 'Jan', 'opr_prijmeni' => 'Jednatel', 'opr_postaveni' => 'jednatel'];
        $has = static fn (array $built): bool => in_array(DppoXmlBuilder::SIGNER_MISSING_WARNING, $built['warnings'], true);
        $builder = new DppoXmlBuilder();

        self::assertTrue($has($builder->build($supplier, 2025, $calc)));
        self::assertTrue($has($builder->build(['opr_postaveni' => ''] + $signer + $supplier, 2025, $calc)));
        self::assertFalse($has($builder->build($signer + $supplier, 2025, $calc)));
        // Zástupce fyzická osoba podepisuje sám, oprávněnou osobu firmy podání nepotřebuje.
        $advisor = ['represented' => true, 'type' => 'F', 'code' => '4b', 'first_name' => 'Petr', 'last_name' => 'Poradce', 'ev_number' => '1'];
        self::assertFalse($has($builder->build($supplier, 2025, $calc, ['representation' => $advisor])));
        // Zástupce právnická osoba bez vlastní podepisující osoby přebírá oprávněnou osobu firmy.
        $firm = ['represented' => true, 'type' => 'P', 'code' => '4c', 'company_name' => 'Poradna s.r.o.', 'ico' => '27604977'];
        self::assertTrue($has($builder->build($supplier, 2025, $calc, ['representation' => $firm])));
        self::assertFalse($has($builder->build($supplier, 2025, $calc, ['representation' => $firm + ['signer_first_name' => 'Eva', 'signer_last_name' => 'Podepisující']])));
    }

    public function testProblemCodes(): void
    {
        self::assertSame('missing', TaxOfficeCatalog::epoFilingProblem('', '2001'));
        self::assertSame('office_unknown', TaxOfficeCatalog::epoFilingProblem('2707', ''));
        self::assertSame('workplace_mismatch', TaxOfficeCatalog::epoFilingProblem('451', '2301'));
        self::assertNull(TaxOfficeCatalog::epoFilingProblem('0451', '2001'));
    }
}
