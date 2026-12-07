<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax\Return\Golden;

use MyInvoice\Repository\TaxConstantsRepository;
use MyInvoice\Service\Tax\Return\TaxLossService;
use PHPUnit\Framework\Attributes\Group;

/**
 * Kontrolní příklad 3: odečet darů (bezúplatných plnění) podle § 20 odst. 8 ZDP, ř. 260.
 *
 * Pravidla: dar se odečte jen při hodnotě alespoň 2 000 Kč; v úhrnu nejvýše 10 % ze
 * základu sníženého podle § 34 (ř. 250), za zdaňovací období skončená od 1. 3. 2022
 * do 28. 2. 2027 nejvýše 30 % (§ 1 odst. 2 zákona č. 128/2022 Sb.). Dar zaúčtovaný na
 * nedaňový účet 543 se nejdřív přičte na ř. 40 a teprve pak odečte na ř. 260.
 * Celková hodnota darů jde do tabulky G přílohy č. 1 (VetaL, `pr1g_1`).
 */
#[Group('integration')]
final class DppoGoldenDonationTest extends DppoGoldenTestCase
{
    private const YEAR = 2025;

    /**
     * Zaúčtováno 2025: 602 tržby 1 000 000, 518 služby 600 000, 543 dary 60 000.
     *   ř. 10 = 340 000, ř. 40 = 60 000 (543 je nedaňový), ř. 200 = 400 000, ř. 250 = 400 000
     * Dary podle položek: 50 000 + 8 500 + 1 500 (pod 2 000 Kč, vyloučen) = 58 500
     *   strop 30 % × 400 000 = 120 000 → ř. 260 = 58 500
     *   ř. 270 = 341 500 → 341 000, ř. 290 = 71 610
     */
    public function testDonationsBelowCapExcludeSmallGift(): void
    {
        $this->company('Kontrolní dary s.r.o.', '112', [[self::YEAR, '2025-01-01', '2025-12-31']]);
        $this->post('2025-03-31', [['311', '602', 1000000]]);
        $this->post('2025-04-30', [['518', '321', 600000]]);
        $this->post('2025-05-15', [['543', '221', 60000]], 'Dary');

        $read = $this->draft(self::YEAR);
        $suggested = array_column($read['podklady']['suggestions']['deductions'], 'amount', 'key');
        self::assertSame(60000.0, (float) ($suggested['donation_543'] ?? 0), 'Náhled nabídne dary z účtu 543.');

        $return = $this->draft(self::YEAR, ['donation_items' => [
            ['text' => 'Dar spolku na sport mládeže', 'amount' => 50000],
            ['text' => 'Dar obci na kulturu', 'amount' => 8500],
            ['text' => 'Drobný dar', 'amount' => 1500],
        ]]);
        $xml = $this->xml(self::YEAR);
        self::assertLines($return, $xml['vetaO'], [
            10 => 340000, 40 => 60000, 200 => 400000, 250 => 400000, 260 => 58500, 270 => 341000, 290 => 71610,
        ]);
        self::assertWarningContains($return['warnings'], 'vyloučeno 1 pod hranicí 2 000 Kč');
        self::assertSame('passed', $xml['xsd_status']);
        self::assertSame('58500', $xml['dom']->getElementsByTagName('VetaL')->item(0)?->getAttribute('pr1g_1'),
            'Tabulka G (celková hodnota darů ≥ 2 000 Kč) musí doprovázet ř. 260.');
    }

    /**
     * Strop omezí odečet: ztráta minulých let sníží základ před výpočtem stropu.
     *   ř. 200 = 400 000 (podklady jako výše), ztráta 2023 uplatněná 250 000
     *   ř. 250 = 150 000, strop 30 % = 45 000 → ř. 260 = 45 000 (z darů 58 500)
     *   ř. 270 = 105 000, ř. 290 = 22 050
     * Tabulka G nese celou hodnotu darů 58 500 i nad strop (pokyny k tabulce G, ř. 1).
     */
    public function testDonationCapComputedFromBaseReducedByLoss(): void
    {
        $this->company('Kontrolní dary se ztrátou s.r.o.', '112', [[2024, '2024-01-01', '2024-12-31'], [self::YEAR, '2025-01-01', '2025-12-31']]);
        (new TaxLossService($this->db, new TaxConstantsRepository($this->db)))->registerOpeningLoss($this->supplierId, 'po', 2023, 250000);
        $this->post('2025-03-31', [['311', '602', 1000000]]);
        $this->post('2025-04-30', [['518', '321', 600000]]);
        $this->post('2025-05-15', [['543', '221', 60000]], 'Dary');

        $return = $this->draft(self::YEAR, [
            'loss_carryforward' => 250000,
            'donation_items' => [
                ['text' => 'Dar spolku na sport mládeže', 'amount' => 50000],
                ['text' => 'Dar obci na kulturu', 'amount' => 8500],
            ],
        ]);
        $xml = $this->xml(self::YEAR);
        self::assertLines($return, $xml['vetaO'], [
            200 => 400000, 230 => 250000, 250 => 150000, 260 => 45000, 270 => 105000, 290 => 22050,
        ]);
        self::assertWarningContains($return['warnings'], 'Dary přesahují limit §20/8 (30 % základu = 45 000 Kč)');
        self::assertSame('58500', $xml['dom']->getElementsByTagName('VetaL')->item(0)?->getAttribute('pr1g_1'));
    }

    /** Bez darů tabulka G v XML není. */
    public function testNoDonationsNoTableG(): void
    {
        $this->company('Kontrolní bez darů s.r.o.', '112', [[self::YEAR, '2025-01-01', '2025-12-31']]);
        $this->post('2025-03-31', [['311', '602', 100000]]);
        $this->draft(self::YEAR);
        self::assertSame(0, $this->xml(self::YEAR)['dom']->getElementsByTagName('VetaL')->length);
    }
}
