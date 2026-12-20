<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Return;

use MyInvoice\Service\Tax\Return\DpfoAppendix1Rule;
use MyInvoice\Service\Tax\Return\DpfoEpoBusinessValidator;
use MyInvoice\Service\Tax\Return\DpfoReturnCalculator;
use MyInvoice\Service\Tax\Return\DpfoXmlBuilder;
use MyInvoice\Service\Tax\TaxConstants;
use MyInvoice\Service\Validation\XmlSchemaValidator;
use PHPUnit\Framework\TestCase;

/**
 * Paušalista bez příjmů § 7: zkušební EPO 20. 12. 2026 odmítlo přiznání s nulovou
 * Přílohou č. 1 (VetaT s vyd7proc="A" bez řádku hlavní činnosti v části B). Podle pokynů
 * k DAP se příloha bez věcné náplně nepřikládá — ř. 37, VetaB.priloha1 ani VetaT nevznikají.
 */
final class DpfoZeroSection7AppendixTest extends TestCase
{
    /** @return array<string,mixed> */
    private function supplier(): array
    {
        return [
            'id' => 1,
            'company_name' => 'Jan Novák',
            'street' => 'Krátká 12/3',
            'city' => 'Praha',
            'zip' => '110 00',
            'country_iso2' => 'CZ',
            'dic' => 'CZ7801011234',
            'financial_office_code' => '451',
            'workplace_code' => '2001',
            'cz_nace_code' => '62020',
        ];
    }

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed> $profile
     * @return array<string,mixed>
     */
    private function calc(array $data, array $profile = []): array
    {
        return (new DpfoReturnCalculator())->compute(
            $data,
            ['s6_employment' => ['income' => 400000, 'withholding' => 30000], 'tax_paid_advances' => 0],
            $profile,
            TaxConstants::forYear(2025),
        );
    }

    /** @return array<string,mixed> */
    private function zeroFlatRate(): array
    {
        return $this->calc(
            ['s7_income' => 0, 's7_expenses' => 0, 'expense_mode' => 'pausal', 'expense_rate' => 60],
            ['activities' => [[
                'name' => 'Programování', 'nace_code' => '62010', 'expense_mode' => 'pausal',
                'expense_rate' => 60, 'income' => 0, 'active_months' => 12,
            ]]],
        );
    }

    public function testFlatRateTaxpayerWithoutIncomeOmitsAppendix1(): void
    {
        $calc = $this->zeroFlatRate();
        self::assertFalse(DpfoAppendix1Rule::hasContent((array) $calc['s7']));

        $built = (new DpfoXmlBuilder())->build($this->supplier(), 2025, $calc);
        $dom = new \DOMDocument();
        $dom->loadXML($built['xml']);

        self::assertSame(0, $dom->getElementsByTagName('VetaT')->length, 'Nulová Příloha č. 1 nesmí vzniknout.');
        self::assertSame(0, $dom->getElementsByTagName('Vetac')->length);
        self::assertSame(0, $dom->getElementsByTagName('VetaB')->length, 'Bez příloh 1 a 2 VetaB nevzniká.');
        $vetaO = $dom->getElementsByTagName('VetaO')->item(0);
        self::assertInstanceOf(\DOMElement::class, $vetaO);
        self::assertFalse($vetaO->hasAttribute('kc_zd7'), 'ř. 37 bez Přílohy č. 1 zůstává prázdný.');
        self::assertSame('400000', $vetaO->getAttribute('kc_zd6'));
        self::assertNotEmpty(array_filter($built['warnings'], static fn (string $w): bool => str_contains($w, 'Příloha č. 1')));

        $validator = new XmlSchemaValidator();
        if ($validator->hasSchema('dpfdp7')) {
            $validation = $validator->validate($built['xml'], 'dpfdp7');
            self::assertSame('passed', $validation['status'], implode(' | ', $validation['errors']));
        }
    }

    public function testPreSubmissionValidatorDoesNotDemandActivitiesForOmittedAppendix(): void
    {
        $calc = $this->zeroFlatRate();
        $calc['s7']['activities'] = [['nace_code' => '', 'income' => 0]];
        $errors = (new DpfoEpoBusinessValidator())->validate($calc, ['s7_income' => 0, 's7_expenses' => 0, 'activities' => []]);
        self::assertSame([], array_values(array_filter($errors, static fn (string $e): bool => str_contains($e, '§7'))));
    }

    public function testActualExpensesLossKeepsAppendix1(): void
    {
        $calc = $this->calc(['s7_income' => 0, 's7_expenses' => 50000, 'expense_mode' => 'actual', 'expense_rate' => 0]);
        self::assertTrue(DpfoAppendix1Rule::hasContent((array) $calc['s7']));
        $xml = (new DpfoXmlBuilder())->build($this->supplier(), 2025, $calc)['xml'];
        self::assertStringContainsString('<VetaT', $xml);
        self::assertStringContainsString('priloha1="1"', $xml);
        self::assertStringContainsString('kc_zd7="-50000"', $xml);
    }

    public function testFlatRateWithIncomeStillRequiresMainActivity(): void
    {
        $calc = $this->calc(['s7_income' => 500000, 's7_expenses' => 300000, 'expense_mode' => 'pausal', 'expense_rate' => 60]);
        $xml = (new DpfoXmlBuilder())->build($this->supplier(), 2025, $calc)['xml'];
        self::assertStringContainsString('vyd7proc="A"', $xml);
        $errors = (new DpfoEpoBusinessValidator())->validate($calc, ['s7_income' => 500000, 's7_expenses' => 0]);
        self::assertContains('DPFO: chybí položkový seznam činností §7.', $errors);
    }
}
