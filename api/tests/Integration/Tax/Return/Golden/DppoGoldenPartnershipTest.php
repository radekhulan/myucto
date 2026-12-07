<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax\Return\Golden;

use MyInvoice\Repository\TaxConstantsRepository;
use MyInvoice\Service\Tax\Return\TaxLossService;
use PHPUnit\Framework\Attributes\Group;

/**
 * Kontrolní příklad 6: osobní společnosti.
 *
 * - v.o.s. (právní forma 111): základ daně se celý rozděluje mezi společníky (§ 20 odst. 5
 *   a § 7 odst. 4 ZDP, ř. 201), u společnosti je předmětem daně jen příjem zdaněný zvláštní
 *   sazbou (§ 18b odst. 1), daň 0;
 * - k.s. (113): základ se snižuje o část připadající komplementářům (§ 20 odst. 4, ř. 201);
 *   bez ujednání ve společenské smlouvě se zisk dělí na polovinu (§ 126 odst. 1 ZOK).
 *   Ztráta společnosti je jen část nepřipadající komplementářům (§ 34 odst. 2). Dary
 *   lze odečíst jen do výše připadající na komanditisty (§ 20 odst. 10).
 *
 * Společné podklady 2025: 602 tržby 1 000 000, 518 služby 400 000, 513 reprezentace 10 000.
 *   ř. 10 = 590 000, ř. 40 = 10 000, ř. 200 = 600 000
 */
#[Group('integration')]
final class DppoGoldenPartnershipTest extends DppoGoldenTestCase
{
    private const YEAR = 2025;

    /** v.o.s.: ř. 201 = 600 000, ř. 220 = 0, ř. 270 = 0, daň 0. */
    public function testGeneralPartnershipAllocatesWholeBaseToPartners(): void
    {
        $this->partnership('Kontrolní v.o.s.', '111');
        $return = $this->draft(self::YEAR);
        $xml = $this->xml(self::YEAR);

        self::assertLines($return, $xml['vetaO'], [10 => 590000, 40 => 10000, 200 => 600000, 201 => 600000, 250 => 0, 270 => 0, 290 => 0]);
        self::assertSame(0.0, self::lines($return)[220]);
        self::assertSame('0', $xml['vetaO']['kc_ii_220'] ?? null);
        self::assertSame(0.0, (float) $return['computed']['tax']);
        self::assertWarningContains($return['warnings'], 'Veřejná obchodní společnost');
    }

    /**
     * k.s. bez ujednání: ř. 201 = 50 % × 600 000 = 300 000, ř. 220 = 300 000,
     * ř. 270 = 300 000, ř. 290 = 63 000.
     */
    public function testLimitedPartnershipStatutoryHalfForGeneralPartners(): void
    {
        $this->partnership('Kontrolní k.s.', '113');
        $return = $this->draft(self::YEAR);
        $xml = $this->xml(self::YEAR);

        self::assertLines($return, $xml['vetaO'], [200 => 600000, 201 => 300000, 250 => 300000, 270 => 300000, 290 => 63000]);
        self::assertSame('300000', $xml['vetaO']['kc_ii_220'] ?? null);
        self::assertWarningContains($return['warnings'], '§ 126 odst. 1 ZOK');
        self::assertSame('passed', $xml['xsd_status']);
    }

    /**
     * k.s. se společenskou smlouvou: komplementáři 70 %.
     *   ř. 201 = 420 000, ř. 220 = 180 000, ř. 290 = 37 800
     */
    public function testLimitedPartnershipContractualShare(): void
    {
        $this->partnership('Kontrolní k.s. 70', '113');
        $return = $this->draft(self::YEAR, ['general_partner_share_pct' => 70]);
        $xml = $this->xml(self::YEAR);

        self::assertLines($return, $xml['vetaO'], [201 => 420000, 250 => 180000, 270 => 180000, 290 => 37800]);
    }

    /**
     * k.s. se ztrátou: 602 200 000, 518 300 000 → ř. 10 = ř. 200 = −100 000.
     *   ř. 201 = −50 000 (komplementáři), ř. 220 = −50 000
     * Do evidence ztrát společnosti jde jen 50 000 (§ 34 odst. 2).
     */
    public function testLimitedPartnershipLossKeepsOnlyCompanyShare(): void
    {
        $this->company('Kontrolní k.s. ztráta', '113', [[2024, '2024-01-01', '2024-12-31'], [self::YEAR, '2025-01-01', '2025-12-31']]);
        $this->post('2025-03-31', [['311', '602', 200000]]);
        $this->post('2025-04-30', [['518', '321', 300000]]);

        $return = $this->draft(self::YEAR);
        $lines = self::lines($return);
        self::assertSame(-100000.0, $lines[200]);
        self::assertSame(-50000.0, $lines[201]);
        self::assertSame(-50000.0, $lines[220]);
        self::assertSame(0.0, (float) $return['computed']['tax']);

        $this->returns->finalize($this->supplierId, self::YEAR, 'po', $return['return']['row_version'], $this->userId);
        $card = (new TaxLossService($this->db, new TaxConstantsRepository($this->db)))->card($this->supplierId, 2026, 'po');
        self::assertSame([self::YEAR => 50000.0], array_column($card['losses'], 'amount', 'origin_year'));
    }

    /**
     * k.s. s dary: k podkladům přibude 543 dary 100 000 (nedaňový, ř. 40 = 110 000).
     *   ř. 10 = 490 000, ř. 200 = 600 000, ř. 201 = 300 000, ř. 220 = 300 000
     *   dary připadající na komanditisty (§ 20 odst. 10): 50 % × 100 000 = 50 000
     *   strop 30 % × 300 000 = 90 000 → ř. 260 = 50 000
     *   ř. 270 = 250 000, ř. 290 = 52 500
     * Tabulka G nese celou hodnotu darů 100 000 (pokyny: celková hodnota poskytnutých darů).
     */
    public function testLimitedPartnershipDeductsOnlyLimitedPartnersShareOfDonations(): void
    {
        $this->partnership('Kontrolní k.s. dary', '113');
        $this->post('2025-06-30', [['543', '221', 100000]], 'Dar');

        $return = $this->draft(self::YEAR, ['donation_items' => [['text' => 'Dar nadaci', 'amount' => 100000]]]);
        $xml = $this->xml(self::YEAR);
        self::assertLines($return, $xml['vetaO'], [10 => 490000, 40 => 110000, 200 => 600000, 201 => 300000, 260 => 50000, 270 => 250000, 290 => 52500]);
        self::assertSame('100000', $xml['dom']->getElementsByTagName('VetaL')->item(0)?->getAttribute('pr1g_1'));
    }

    private function partnership(string $name, string $legalForm): void
    {
        $this->company($name, $legalForm, [[self::YEAR, '2025-01-01', '2025-12-31']]);
        $this->post('2025-03-31', [['311', '602', 1000000]]);
        $this->post('2025-04-30', [['518', '321', 400000]]);
        $this->post('2025-05-31', [['513', '321', 10000]]);
    }
}
