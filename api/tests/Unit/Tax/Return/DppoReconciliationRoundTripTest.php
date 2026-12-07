<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Return;

use MyInvoice\Service\Tax\Return\DppoEpoXmlParser;
use MyInvoice\Service\Tax\Return\DppoReconciliationDiffBuilder;
use MyInvoice\Service\Tax\Return\DppoReturnCalculator;
use MyInvoice\Service\Tax\Return\DppoXmlBuilder;
use MyInvoice\Service\Tax\Return\PartnershipTaxShare;
use MyInvoice\Service\Tax\TaxConstants;
use PHPUnit\Framework\TestCase;

/**
 * Porovnání s podaným přiznáním nad XML, které MyÚčto samo vystavilo: každý řádek musí
 * sedět. Podané přiznání nese ř. 220 (základ po části společníků) vždy, výpočet ho vypisuje
 * jen u osobní společnosti, porovnání ho proto musí brát z obou stran stejně.
 */
final class DppoReconciliationRoundTripTest extends TestCase
{
    private function roundTrip(?string $partnership, float $vh): array
    {
        $calc = (new DppoReturnCalculator())->compute(
            ['vh' => $vh, 'depreciation' => ['tax' => 0, 'accounting' => 0], 'partnership' => $partnership],
            ['tax_paid_advances' => 0],
            TaxConstants::forYear(2025),
        );
        $supplier = [
            'company_name' => 'Ukázková firma k.s.', 'street' => 'Zkušební 123/4', 'city' => 'Vzorov',
            'zip' => '100 00', 'country_iso2' => 'CZ', 'ic' => '12345678', 'dic' => 'CZ12345678',
            'taxpayer_type' => 'po', 'financial_office_code' => '451', 'cz_nace_code' => '62020',
        ];
        $xml = (new DppoXmlBuilder())->build($supplier, 2025, $calc)['xml'];
        $parsed = (new DppoEpoXmlParser())->parse($xml);

        return (new DppoReconciliationDiffBuilder())->build((array) $calc['lines'], DppoReconciliationDiffBuilder::filedLines($parsed));
    }

    /** @return array<string,array{0:?string,1:float}> */
    public static function cases(): array
    {
        return [
            'komanditní společnost' => [PartnershipTaxShare::KS, 800000.0],
            'veřejná obchodní společnost' => [PartnershipTaxShare::VOS, 800000.0],
            'kapitálová společnost' => [null, 800000.0],
            'kapitálová společnost se ztrátou' => [null, -50000.0],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('cases')]
    public function testOwnXmlReconcilesWithoutDifferences(?string $partnership, float $vh): void
    {
        $diff = $this->roundTrip($partnership, $vh);

        $bad = array_values(array_filter($diff['rows'], static fn (array $r): bool => !$r['match']));
        self::assertSame([], $bad);
        self::assertContains(220, array_column($diff['rows'], 'line'), 'ř. 220 z podání se porovnává');
    }

    public function testLine220MismatchIsReported(): void
    {
        $ours = [
            ['line' => 200, 'code' => '200', 'label' => 'Základ daně', 'value' => 100000.0, 'source' => 'test'],
        ];
        $diff = (new DppoReconciliationDiffBuilder())->build($ours, [200 => 100000.0, 220 => 90000.0]);

        $row = array_values(array_filter($diff['rows'], static fn (array $r): bool => $r['line'] === 220))[0] ?? null;
        self::assertNotNull($row);
        self::assertSame(100000.0, $row['our_value'], 'bez ř. 201 je ř. 220 rovný ř. 200');
        self::assertFalse($row['match']);
    }
}
