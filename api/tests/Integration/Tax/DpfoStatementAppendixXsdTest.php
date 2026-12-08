<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Service\Tax\Return\DpfoReturnCalculator;
use MyInvoice\Service\Tax\Return\DpfoXmlBuilder;
use MyInvoice\Service\Tax\Return\DppoReturnCalculator;
use MyInvoice\Service\Tax\Return\DppoXmlBuilder;
use MyInvoice\Service\Tax\TaxConstants;
use MyInvoice\Service\Validation\XmlSchemaValidator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * DPFDP7 fyzické osoby s podvojným účetnictvím nese rozvahu a výkaz zisku a ztráty
 * (VetaUA/VetaUB/VetaUD) stejně jako DPPDP9. Dřív je nenesla vůbec; sestavení je sdílené
 * ({@see \MyInvoice\Service\Tax\Return\StatementAppendixBuilder}), takže věty i součtové
 * vazby musí být v obou přiznáních totožné. Atributy VetaD podle dpfdp7_epo2.xsd:
 * uv_vyhl, d_uv, uv_rozsah_rozv, uv_rozsah_vzz; souhrnné uv_rozsah se u vyhlášky 500
 * s individuálními rozsahy nevyplňuje. Hodnoty jsou vymyšlené.
 */
#[Group('integration')]
final class DpfoStatementAppendixXsdTest extends TestCase
{
    private function supplier(): array
    {
        return [
            'id' => 1, 'company_name' => 'Jan Novák', 'street' => 'Krátká 12/3', 'city' => 'Praha',
            'zip' => '110 00', 'country_iso2' => 'CZ', 'ic' => '87654321', 'dic' => 'CZ7801011234',
            'taxpayer_type' => 'fo', 'financial_office_code' => '451', 'cz_nace_code' => '62020',
        ];
    }

    /** @return array<string,mixed> */
    private function appendix(string $scope = 'micro', bool $audit = false): array
    {
        return [
            'balance_sheet' => [
                'period' => ['starts_on' => '2025-01-01', 'ends_on' => '2025-12-31'],
                'assets' => [
                    ['row_code' => 'AKTIVA', 'gross' => 1_250_400.0, 'correction' => 250_000.0, 'net' => 1_000_400.0, 'prev_gross' => 0.0, 'prev_correction' => 0.0, 'prev_net' => 0.0],
                    ['row_code' => 'B.', 'gross' => 500_000.0, 'correction' => 250_000.0, 'net' => 250_000.0, 'prev_gross' => 0.0, 'prev_correction' => 0.0, 'prev_net' => 0.0],
                    ['row_code' => 'C.', 'gross' => 750_400.0, 'correction' => 0.0, 'net' => 750_400.0, 'prev_gross' => 0.0, 'prev_correction' => 0.0, 'prev_net' => 0.0],
                ],
                'liabilities' => [
                    ['row_code' => 'PASIVA', 'amount' => 1_000_400.0, 'prev_amount' => 0.0],
                    ['row_code' => 'P.A.', 'amount' => 700_400.0, 'prev_amount' => 0.0],
                    ['row_code' => 'P.A.I.', 'amount' => 100_000.0, 'prev_amount' => 0.0],
                    ['row_code' => 'P.A.V.', 'amount' => 600_400.0, 'prev_amount' => 0.0],
                    ['row_code' => 'P.C.', 'amount' => 300_000.0, 'prev_amount' => 0.0],
                ],
            ],
            'income_statement' => ['rows' => [
                ['row_code' => 'I.', 'amount' => 1_500_000.0, 'prev_amount' => 0.0],
                ['row_code' => 'A.', 'amount' => 899_600.0, 'prev_amount' => 0.0],
                ['row_code' => 'PVH', 'amount' => 600_400.0, 'prev_amount' => 0.0],
                ['row_code' => 'FVH', 'amount' => 0.0, 'prev_amount' => 0.0],
                ['row_code' => 'VHPZ', 'amount' => 600_400.0, 'prev_amount' => 0.0],
                ['row_code' => 'L.', 'amount' => 0.0, 'prev_amount' => 0.0],
                ['row_code' => 'VHPO', 'amount' => 600_400.0, 'prev_amount' => 0.0],
                ['row_code' => 'VH', 'amount' => 600_400.0, 'prev_amount' => 0.0],
            ]],
            'category' => ['category' => 'micro', 'scope' => $scope],
            'settings' => ['statutory_audit' => $audit],
        ];
    }

    private function calc(string $mode): array
    {
        return (new DpfoReturnCalculator())->compute(
            ['s7_income' => 1_500_000, 's7_expenses' => 899_600, 's7_base' => 600_400, 'expense_mode' => 'actual',
                'expense_rate' => 0, 'accounting_mode' => $mode],
            ['tax_paid_advances' => 0],
            [],
            TaxConstants::forYear(2025),
        );
    }

    /** @return list<string> */
    private static function rows(string $xml, string $veta): array
    {
        $dom = new \DOMDocument();
        $dom->loadXML($xml);
        $out = [];
        foreach ($dom->getElementsByTagName($veta) as $el) {
            $attrs = [];
            foreach ($el->attributes as $a) {
                $attrs[$a->name] = $a->value;
            }
            ksort($attrs);
            $out[] = http_build_query($attrs);
        }
        return $out;
    }

    public function testDoubleEntryCarriesStatementsAndPassesXsd(): void
    {
        $built = (new DpfoXmlBuilder())->build($this->supplier(), 2025, $this->calc('double_entry'), [], $this->appendix());
        $xml = $built['xml'];

        $dom = new \DOMDocument();
        $dom->loadXML($xml);
        $vetaD = $dom->getElementsByTagName('VetaD')->item(0);
        self::assertSame('500', $vetaD?->getAttribute('uv_vyhl'));
        self::assertSame('31.12.2025', $vetaD?->getAttribute('d_uv'));
        self::assertSame('M', $vetaD?->getAttribute('uv_rozsah_rozv'));
        self::assertSame('P', $vetaD?->getAttribute('uv_rozsah_vzz'));
        self::assertFalse($vetaD?->hasAttribute('uv_rozsah'), 'uv_rozsah se u vyhlášky 500 s individuálními rozsahy nevyplňuje.');
        self::assertSame('N', $vetaD?->getAttribute('audit'));

        self::assertContains('c_radku=1&kc_brutto=1250&kc_korekce=250&kc_netto=1000&kc_netto_min=0', self::rows($xml, 'VetaUA'));
        self::assertContains('c_radku=55&kc_min=0&kc_sled=600', self::rows($xml, 'VetaUB'));
        self::assertContains('c_radku=22&kc_min=0&kc_sled=600', self::rows($xml, 'VetaUD'));

        // Věty výkazů jsou stejné jako v DPPO ze stejných podkladů (sdílené sestavení).
        $dppo = (new DppoXmlBuilder())->build(
            ['company_name' => 'Ukázková firma s.r.o.', 'ic' => '12345678', 'dic' => 'CZ12345678', 'taxpayer_type' => 'po', 'financial_office_code' => '451'],
            2025,
            (new DppoReturnCalculator())->compute(['vh' => 600_400, 'depreciation' => ['tax' => 0, 'accounting' => 0]], [], TaxConstants::forYear(2025)),
            [],
            $this->appendix(),
        )['xml'];
        foreach (['VetaUA', 'VetaUB', 'VetaUD'] as $veta) {
            self::assertSame(self::rows($dppo, $veta), self::rows($xml, $veta), $veta);
        }

        $validator = new XmlSchemaValidator();
        if (!$validator->hasSchema('dpfdp7')) {
            self::markTestSkipped('XSD dpfdp7_epo2.xsd není k dispozici.');
        }
        $validation = $validator->validate($xml, 'dpfdp7');
        self::assertSame('passed', $validation['status'], 'XSD chyby: ' . implode(' | ', $validation['errors']));
    }

    /** Opis přílohy účetní závěrky jde jako předepsaná příloha PP_OPISPUV (zkušební EPO ji bez ní připomíná). */
    public function testStatementNotesAttachedAsPrescribedAttachment(): void
    {
        $appendix = $this->appendix() + ['statement_notes_attachment' => [
            'content' => '%PDF-1.4 syntetický obsah', 'filename' => 'priloha-ucetni-zaverky-2025.pdf', 'label' => 'Příloha v účetní závěrce za rok 2025',
        ]];
        $xml = (new DpfoXmlBuilder())->build($this->supplier(), 2025, $this->calc('double_entry'), [], $appendix)['xml'];

        $dom = new \DOMDocument();
        $dom->loadXML($xml);
        $attachment = $dom->getElementsByTagName('PredepsanaPriloha')->item(0);
        self::assertSame('PP_OPISPUV', $attachment?->getAttribute('kod'));
        self::assertSame('1', $attachment?->getAttribute('cislo'));
        self::assertSame('%PDF-1.4 syntetický obsah', base64_decode((string) $attachment?->textContent));

        $validator = new XmlSchemaValidator();
        if (!$validator->hasSchema('dpfdp7')) {
            self::markTestSkipped('XSD dpfdp7_epo2.xsd není k dispozici.');
        }
        $validation = $validator->validate($xml, 'dpfdp7');
        self::assertSame('passed', $validation['status'], 'XSD chyby: ' . implode(' | ', $validation['errors']));
    }

    public function testAuditAndFullScopeFollowSettings(): void
    {
        $xml = (new DpfoXmlBuilder())->build($this->supplier(), 2025, $this->calc('double_entry'), [], $this->appendix('full', true))['xml'];
        $dom = new \DOMDocument();
        $dom->loadXML($xml);
        $vetaD = $dom->getElementsByTagName('VetaD')->item(0);
        self::assertSame('P', $vetaD?->getAttribute('uv_rozsah_rozv'));
        self::assertSame('A', $vetaD?->getAttribute('audit'));
    }

    /** Daňová evidence výkazy nevede: ani předané podklady se do přiznání nedostanou. */
    public function testTaxEvidenceHasNoStatements(): void
    {
        $xml = (new DpfoXmlBuilder())->build($this->supplier(), 2025, $this->calc('tax_evidence'), [], $this->appendix())['xml'];
        self::assertStringNotContainsString('<VetaUA', $xml);
        self::assertStringNotContainsString('uv_vyhl', $xml);
    }

    public function testAppendixWarningsReachBuildOutput(): void
    {
        $built = (new DpfoXmlBuilder())->build($this->supplier(), 2025, $this->calc('double_entry'), [], ['warnings' => ['Výkazy chybí.']]);
        self::assertContains('Výkazy chybí.', $built['warnings']);
        self::assertStringNotContainsString('<VetaUA', $built['xml']);
    }
}
