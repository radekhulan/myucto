<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Return;

use MyInvoice\Service\Tax\Return\DppoNonDeductibleTable;
use MyInvoice\Service\Tax\Return\DppoReturnCalculator;
use MyInvoice\Service\Tax\Return\DppoXmlBuilder;
use MyInvoice\Service\Tax\TaxConstants;
use MyInvoice\Service\Validation\XmlSchemaValidator;
use PHPUnit\Framework\TestCase;

/** Tabulka A přílohy č. 1: ř. 40 podle účtových skupin, součet přesně ř. 40. */
final class DppoNonDeductibleTableTest extends TestCase
{
    public function testRowsFollowAccountGroupsAndSumToLine40(): void
    {
        $r = $this->calc([
            'vh' => 500_000,
            'non_deductible_costs' => 30_000.90,
            'non_deductible_groups' => ['51' => 10_000.30, '54' => 20_000.60],
            'disposal_tax_increase' => 1_500.30,
            'disposal_increase_groups' => ['54' => 1_500.30],
            'securities_cost_excess' => 700.30,
        ], ['manual_increase_items' => [
            ['text' => 'PHM při paušálu na dopravu', 'amount' => 14_000.30],
            ['text' => 'Dary zaúčtované jinam', 'amount' => 99.30, 'line' => 40],
            ['text' => 'Obecné zvýšení', 'amount' => 5_000],
        ]]);

        self::assertSame([
            ['name' => '51 Služby', 'amount' => 10_000.0],
            ['name' => '54 Jiné provozní náklady', 'amount' => 21_501.0],
            ['name' => '56 Finanční náklady', 'amount' => 701.0],
            ['name' => '50 Spotřebované nákupy (PHM při paušálu na dopravu)', 'amount' => 14_000.0],
            ['name' => 'Dary zaúčtované jinam', 'amount' => 99.0],
        ], $r['table_a']);
        $line40 = array_column($r['lines'], 'value', 'line')[40];
        self::assertSame(46_301.0, $line40);
        self::assertSame($line40, array_sum(array_column($r['table_a'], 'amount')));

        $built = (new DppoXmlBuilder())->build(['company_name' => 'Syntetická s.r.o.', 'ic' => '12345678', 'dic' => 'CZ12345678', 'financial_office_code' => '451', 'city' => 'Praha', 'zip' => '11000'],
            2025, $r, ['zdobd_od' => '01.01.2025', 'zdobd_do' => '31.12.2025']);
        self::assertSame('passed', (new XmlSchemaValidator())->validate($built['xml'], 'dppdp9')['status']);
        $dom = new \DOMDocument();
        $dom->loadXML($built['xml']);
        $sum = 0;
        foreach ($dom->getElementsByTagName('VetaU') as $row) {
            $sum += (int) $row->getAttribute('kc_1a');
        }
        self::assertSame($dom->getElementsByTagName('VetaE')->item(0)->getAttribute('kc_dpp_a12'), (string) $sum);
        self::assertSame(5, $dom->getElementsByTagName('VetaU')->length);
    }

    public function testMoreThanTwelveRowsAreMergedWithoutLosingAmount(): void
    {
        $manual = [];
        for ($i = 1; $i <= 14; $i++) {
            $manual[] = ['text' => str_repeat('Dlouhý text ', 8) . $i, 'amount' => 10.0 * $i];
        }
        $rows = DppoNonDeductibleTable::build(['non_deductible_groups' => ['51' => 100.0]], 0.0, $manual, 1_150.0);

        self::assertCount(DppoNonDeductibleTable::MAX_ROWS, $rows);
        self::assertSame('Ostatní ruční úpravy', $rows[11]['name']);
        self::assertSame(1_150.0, array_sum(array_column($rows, 'amount')));
        self::assertSame(60, mb_strlen($rows[1]['name']));
    }

    /** Uložený výpočet bez rozpadu na skupiny tabulku nedostane, nic se nedomýšlí. */
    public function testDataWithoutGroupsHaveNoTable(): void
    {
        self::assertArrayNotHasKey('table_a', $this->calc(['vh' => 1_000, 'non_deductible_costs' => 500]));
    }

    private function calc(array $data, array $inputs = []): array
    {
        return (new DppoReturnCalculator())->compute($data + ['period' => ['starts_on' => '2025-01-01', 'ends_on' => '2025-12-31']], $inputs, TaxConstants::forYear(2025));
    }
}
