<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax\Return\Golden;

use MyInvoice\Repository\TaxConstantsRepository;
use MyInvoice\Service\Tax\Return\TaxLossService;
use PHPUnit\Framework\Attributes\Group;

/**
 * Kontrolní příklad 2: odečet daňové ztráty z minulých let (§ 34 odst. 1 ZDP, ř. 230)
 * a daňová ztráta vzniklá v roce výpočtu.
 *
 * § 34 odst. 1: ztrátu lze odečíst v 5 zdaňovacích obdobích bezprostředně následujících
 * po období, za které se stanoví; pokyny k ř. 230: nejvýše do výše ř. 220 (zde ř. 200),
 * ř. 250 nesmí být záporný. Evidence ztrát uplatňuje nejstarší ztrátu jako první.
 */
#[Group('integration')]
final class DppoGoldenLossTest extends DppoGoldenTestCase
{
    private const YEAR = 2025;

    private TaxLossService $losses;

    protected function setUp(): void
    {
        parent::setUp();
        $this->losses = new TaxLossService($this->db, new TaxConstantsRepository($this->db));
    }

    /**
     * Evidované ztráty: 2019 80 000 (v roce 2025 už promlčená: 2019 + 5 = 2024),
     * 2021 300 000, 2023 50 000. Uplatnitelné v roce 2025 jsou 350 000.
     *
     * Zaúčtováno 2025: 602 tržby 900 000, 518 služby 579 544, 513 reprezentace 0.
     *   ř. 10 = 320 456, ř. 200 = 320 456
     * Účetní zadá celou dostupnou ztrátu 350 000:
     *   ř. 230 = min(350 000, 320 456) = 320 456, ř. 250 = 0, ř. 270 = 0, daň 0
     * Finalizace uplatní 320 456 od nejstarší: 2021 300 000 + 2023 20 456,
     * zbývá 2021 0, 2023 29 544.
     */
    public function testWholeBaseCoveredByCarriedForwardLossesOldestFirst(): void
    {
        $this->company('Kontrolní ztráta s.r.o.', '112', $this->calendarPeriods(2020, self::YEAR));
        $this->losses->registerOpeningLoss($this->supplierId, 'po', 2019, 80000);
        $this->losses->registerOpeningLoss($this->supplierId, 'po', 2021, 300000);
        $this->losses->registerOpeningLoss($this->supplierId, 'po', 2023, 50000);
        $this->post('2025-03-31', [['311', '602', 900000]]);
        $this->post('2025-04-30', [['518', '321', 579544]]);

        $card = $this->losses->card($this->supplierId, self::YEAR, 'po');
        self::assertSame(350000.0, $card['available_total'], 'Ztráta 2019 je v roce 2025 po pěti obdobích promlčená.');

        $return = $this->draft(self::YEAR, ['loss_carryforward' => 350000]);
        $xml = $this->xml(self::YEAR);
        self::assertLines($return, $xml['vetaO'], [10 => 320456, 200 => 320456, 230 => 320456, 250 => 0, 270 => 0, 290 => 0]);
        self::assertSame(0.0, (float) $return['computed']['tax']);
        self::assertWarningContains($return['warnings'], 'zbytek 29 544 Kč zůstává k převodu');

        $final = $this->returns->finalize($this->supplierId, self::YEAR, 'po', $return['return']['row_version'], $this->userId);
        self::assertSame('final', $final['return']['status']);
        self::assertSame([2021 => '300000.00', 2023 => '20456.00'], $this->applied(self::YEAR));
        $after = array_column($this->losses->card($this->supplierId, 2026, 'po')['losses'], 'remaining', 'origin_year');
        self::assertSame(0.0, $after[2021]);
        self::assertSame(29544.0, $after[2023]);
    }

    /**
     * Částečný odečet: tytéž podklady, účetní uplatní jen 200 000.
     *   ř. 230 = 200 000, ř. 250 = 120 456, ř. 270 = 120 000, ř. 290 = 25 200
     * Uplatnění jde celé na ztrátu 2021 (nejstarší uplatnitelná).
     */
    public function testPartialLossDeduction(): void
    {
        $this->company('Kontrolní částečná ztráta s.r.o.', '112', $this->calendarPeriods(2020, self::YEAR));
        $this->losses->registerOpeningLoss($this->supplierId, 'po', 2021, 300000);
        $this->losses->registerOpeningLoss($this->supplierId, 'po', 2023, 50000);
        $this->post('2025-03-31', [['311', '602', 900000]]);
        $this->post('2025-04-30', [['518', '321', 579544]]);

        $return = $this->draft(self::YEAR, ['loss_carryforward' => 200000]);
        $xml = $this->xml(self::YEAR);
        self::assertLines($return, $xml['vetaO'], [200 => 320456, 230 => 200000, 250 => 120456, 270 => 120000, 290 => 25200]);

        $this->returns->finalize($this->supplierId, self::YEAR, 'po', $return['return']['row_version'], $this->userId);
        self::assertSame([2021 => '200000.00'], $this->applied(self::YEAR));
    }

    /**
     * Ztráta v roce výpočtu: 602 tržby 400 000, 518 služby 535 802,40, 513 reprezentace 12 345,60.
     *   ř. 10 = 400 000 − 548 148 = −148 148
     *   ř. 40 = 12 346, ř. 200 = −135 802
     * Zadaný odečet minulé ztráty se při záporném základu neuplatní (ř. 230 = 0), daň 0.
     * Po finalizaci vznikne v evidenci ztráta roku 2025 ve výši 135 802 Kč, kterou karta
     * roku 2026 nabídne k uplatnění.
     */
    public function testLossOfTheYearIsRegisteredForFollowingYears(): void
    {
        $this->company('Kontrolní ztráta roku s.r.o.', '112', $this->calendarPeriods(2024, self::YEAR));
        $this->losses->registerOpeningLoss($this->supplierId, 'po', 2023, 50000);
        $this->post('2025-03-31', [['311', '602', 400000]]);
        $this->post('2025-04-30', [['518', '321', 535802.40]]);
        $this->post('2025-05-31', [['513', '321', 12345.60]]);

        $return = $this->draft(self::YEAR, ['loss_carryforward' => 50000]);
        $xml = $this->xml(self::YEAR);
        self::assertLines($return, $xml['vetaO'], [10 => -148148, 40 => 12346, 70 => 12346, 200 => -135802, 230 => 0, 250 => 0, 270 => 0, 290 => 0]);
        self::assertSame('passed', $xml['xsd_status']);
        self::assertWarningContains($return['warnings'], 'daňová ztráta 135 802 Kč');

        $this->returns->finalize($this->supplierId, self::YEAR, 'po', $return['return']['row_version'], $this->userId);
        self::assertSame([], $this->applied(self::YEAR));
        $next = $this->losses->card($this->supplierId, 2026, 'po');
        self::assertSame(185802.0, $next['available_total'], 'Ztráta 2023 50 000 + ztráta 2025 135 802.');
        $origins = array_column($next['losses'], 'amount', 'origin_year');
        self::assertSame(135802.0, $origins[2025]);
    }

    /** @return list<array{0:int,1:string,2:string}> */
    private function calendarPeriods(int $from, int $to): array
    {
        $out = [];
        for ($year = $from; $year <= $to; $year++) {
            $out[] = [$year, $year . '-01-01', $year . '-12-31'];
        }
        return $out;
    }

    /** @return array<int,string> rok vzniku ztráty → uplatněno v daném roce */
    private function applied(int $year): array
    {
        $q = $this->db->pdo()->prepare('SELECT l.origin_year, a.amount FROM tax_loss_applications a JOIN tax_losses l ON l.id = a.loss_id
            WHERE a.supplier_id = ? AND a.applied_year = ? ORDER BY l.origin_year');
        $q->execute([$this->supplierId, $year]);
        return array_map('strval', $q->fetchAll(\PDO::FETCH_KEY_PAIR));
    }
}
