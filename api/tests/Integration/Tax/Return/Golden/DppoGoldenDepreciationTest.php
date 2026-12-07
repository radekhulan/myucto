<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax\Return\Golden;

use MyInvoice\Service\Accounting\Assets\AssetService;
use MyInvoice\Service\Accounting\Assets\DepreciationPostingService;
use PHPUnit\Framework\Attributes\Group;

/**
 * Kontrolní příklad 4: rozdíl účetních a daňových odpisů z karet majetku (ř. 50 a 150)
 * a tabulka B přílohy č. 1 (VetaF, uplatněné daňové odpisy podle odpisových skupin).
 *
 * Daňové odpisy: § 31 (rovnoměrné, 1. rok sk. 1 = 20 %) a § 32 (zrychlené, 1. rok
 * = VC / koeficient 5 pro sk. 2). Účetní odpisy: rovnoměrně měsíčně od měsíce
 * následujícího po zařazení, měsíční odpis zaokrouhlený na celé Kč.
 */
#[Group('integration')]
final class DppoGoldenDepreciationTest extends DppoGoldenTestCase
{
    private const YEAR = 2025;

    /**
     * Karta A: VC 300 000, zařazena 15. 1. 2025, sk. 1 rovnoměrně, účetně 36 měsíců.
     *   daňově 300 000 × 20 % = 60 000
     *   účetně round(300 000 / 36) = 8 333 × 11 měsíců (02–12) = 91 663
     * Karta B: VC 500 000, zařazena 20. 6. 2025, sk. 2 zrychleně, účetně 72 měsíců.
     *   daňově 500 000 / 5 = 100 000
     *   účetně round(500 000 / 72) = 6 944 × 6 měsíců (07–12) = 41 664
     * Celkem účetně 133 327, daňově 160 000 → ř. 150 = 26 673, ř. 50 = 0.
     *
     * 602 tržby 1 000 000: ř. 10 = 1 000 000 − 133 327 = 866 673
     *   ř. 200 = 866 673 − 26 673 = 840 000, ř. 270 = 840 000, ř. 290 = 176 400
     * Tabulka B: sk. 1 60 000, sk. 2 100 000, celkem 160 000.
     */
    public function testTaxDepreciationAboveAccountingReducesBase(): void
    {
        $this->company('Kontrolní odpisy s.r.o.', '112', [[self::YEAR, '2025-01-01', '2025-12-31']]);
        $this->post('2025-03-31', [['311', '602', 1000000]]);
        $this->card('A-1', 300000, '2025-01-15', 1, 'straight', 36);
        $this->card('B-1', 500000, '2025-06-20', 2, 'accelerated', 72);
        $this->container->get(DepreciationPostingService::class)->bookYear($this->supplierId, self::YEAR, $this->meta());

        $return = $this->draft(self::YEAR);
        self::assertSame(['tax' => 160000.0, 'accounting' => 133327.0], $return['podklady']['depreciation']);
        $xml = $this->xml(self::YEAR);
        self::assertLines($return, $xml['vetaO'], [
            10 => 866673, 50 => 0, 150 => 26673, 170 => 26673, 200 => 840000, 270 => 840000, 290 => 176400,
        ]);
        $vetaF = $xml['dom']->getElementsByTagName('VetaF')->item(0);
        self::assertSame('60000', $vetaF?->getAttribute('kc_dppb1'));
        self::assertSame('100000', $vetaF?->getAttribute('kc_dppb2'));
        self::assertSame('160000', $vetaF?->getAttribute('kc_dppb6_b8'));
        self::assertSame('passed', $xml['xsd_status']);
    }

    /**
     * Jen karta A (účetně 91 663 > daňově 60 000): ř. 50 = 31 663.
     *   ř. 10 = 1 000 000 − 91 663 = 908 337, ř. 200 = 940 000, ř. 290 = 197 400
     */
    public function testAccountingDepreciationAboveTaxIncreasesBase(): void
    {
        $this->company('Kontrolní odpisy 2 s.r.o.', '112', [[self::YEAR, '2025-01-01', '2025-12-31']]);
        $this->post('2025-03-31', [['311', '602', 1000000]]);
        $this->card('A-1', 300000, '2025-01-15', 1, 'straight', 36);
        $this->container->get(DepreciationPostingService::class)->bookYear($this->supplierId, self::YEAR, $this->meta());

        $return = $this->draft(self::YEAR);
        $xml = $this->xml(self::YEAR);
        self::assertLines($return, $xml['vetaO'], [10 => 908337, 50 => 31663, 70 => 31663, 150 => 0, 200 => 940000, 290 => 197400]);
    }

    private function card(string $number, float $price, string $inUse, int $taxGroup, string $taxMethod, int $lifeMonths): int
    {
        $created = $this->container->get(AssetService::class)->create($this->supplierId, [
            'inventory_number' => $number, 'name' => 'Syntetický stroj ' . $number, 'input_price' => $price,
            'acquisition_date' => $inUse, 'put_into_use_date' => $inUse, 'status' => 'in_use',
            'tax_method' => $taxMethod, 'tax_group' => $taxGroup,
            'acc_method' => 'straight_line', 'acc_useful_life_months' => $lifeMonths,
        ], ['user_id' => $this->userId]);
        return (int) $created['asset']['id'];
    }
}
