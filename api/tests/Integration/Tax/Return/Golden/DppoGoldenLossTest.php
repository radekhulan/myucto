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

        // Tabulka E přílohy č. 1: sloupec 4 celkem = ř. 230 (XSD), řádky od nejmladší ztráty.
        self::assertSame([
            ['01.01.2023', '31.12.2023', '50000', '0', '20456', '29544'],
            ['01.01.2021', '31.12.2021', '300000', '0', '300000', '0'],
        ], self::tableE($xml['dom']));
        self::assertSame(['320456', '29544'], self::tableETotals($xml['dom']));
        self::assertSame('passed', $xml['xsd_status']);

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
        // Tabulka E jen rozepisuje ř. 230 do sloupce 4. Ztráta roku (ř. 220) ani neuplatněná
        // ztráta 2023 do ní nepatří; EPO by hlásilo „Řádky bez vyplněného sloupce 4 nemají
        // být od roku 2020 vyplňovány" a „nemůže být uplatněna DZ ze stejného ZO".
        self::assertSame([], self::tableE($xml['dom']));
        self::assertSame(['', ''], self::tableETotals($xml['dom']));
        self::assertWarningContains($return['warnings'], 'daňová ztráta 135 802 Kč');

        $this->returns->finalize($this->supplierId, self::YEAR, 'po', $return['return']['row_version'], $this->userId);
        self::assertSame([], $this->applied(self::YEAR));
        $next = $this->losses->card($this->supplierId, 2026, 'po');
        self::assertSame(185802.0, $next['available_total'], 'Ztráta 2023 50 000 + ztráta 2025 135 802.');
        $origins = array_column($next['losses'], 'amount', 'origin_year');
        self::assertSame(135802.0, $origins[2025]);
    }

    /**
     * Firma převedená do MyÚčta od roku 2025 (bez účetních období let vzniku ztráty). Ztrátu
     * hospodářského roku 1. 7. 2021 – 30. 6. 2022 (150 000 Kč, z toho 40 000 Kč uplatněno
     * v přiznání za rok 2022/2023) účetní zaeviduje ručně v kartě ztrát.
     *
     * 2025: 602 tržby 600 000, 518 služby 100 000 → ř. 200 = 500 000
     *   odečet 110 000 (zbytek ztráty): ř. 230 = 110 000, ř. 250 = 390 000, ř. 290 = 81 900
     * Tabulka E: období 1. 7. 2021 – 30. 6. 2022, ztráta 150 000, dříve uplatněno 40 000,
     *   nyní 110 000, zbývá 0.
     * Bez ruční evidence a bez účetních období 2021–2024 finalizace dřív skončila
     * `loss_allocation_period_unsupported`.
     */
    public function testMigratedCompanyDeclaresOpeningLossAndFinalizes(): void
    {
        $this->company('Kontrolní převod se ztrátou s.r.o.', '112', [[self::YEAR, '2025-01-01', '2025-12-31']]);
        $this->post('2025-03-31', [['311', '602', 600000]]);
        $this->post('2025-04-30', [['518', '321', 100000]]);
        $card = $this->returns->registerOpeningLoss($this->supplierId, self::YEAR, 'po', 2021, [
            'amount' => 150000, 'applied_before' => 40000, 'applied_until_year' => 2022,
            'starts_on' => '2021-07-01', 'ends_on' => '2022-06-30',
        ]);
        self::assertSame(110000.0, $card['available_total']);
        self::assertTrue($card['losses'][0]['editable']);

        $return = $this->draft(self::YEAR, ['loss_carryforward' => 110000]);
        $xml = $this->xml(self::YEAR);
        self::assertLines($return, $xml['vetaO'], [200 => 500000, 230 => 110000, 250 => 390000, 290 => 81900]);
        self::assertSame([['01.07.2021', '30.06.2022', '150000', '40000', '110000', '0']], self::tableE($xml['dom']));
        self::assertSame('passed', $xml['xsd_status']);
        self::assertTrue($return['prefinalize_check']['can_finalize']);

        $final = $this->returns->finalize($this->supplierId, self::YEAR, 'po', $return['return']['row_version'], $this->userId);
        self::assertSame('final', $final['return']['status']);
        self::assertSame([2021 => '110000.00'], $this->applied(self::YEAR));
    }

    /**
     * Odečet nad evidovanou ztrátu: předfinalizační kontrola musí blokovat stejně jako
     * finalizace (dřív `can_finalize = true` a finalizace pak 409).
     */
    public function testDeductionAboveLedgerBlocksPrefinalizeLikeFinalize(): void
    {
        $this->company('Kontrolní ztráta nad evidencí s.r.o.', '112', [[self::YEAR, '2025-01-01', '2025-12-31']]);
        $this->post('2025-03-31', [['311', '602', 600000]]);
        $this->returns->registerOpeningLoss($this->supplierId, self::YEAR, 'po', 2023, ['amount' => 70000]);

        $return = $this->draft(self::YEAR, ['loss_carryforward' => 200000]);
        $checks = array_column($return['prefinalize_check']['checks'], null, 'key');
        self::assertFalse($return['prefinalize_check']['can_finalize']);
        self::assertSame('blocker', $checks['loss_allocation']['severity']);
        self::assertSame('loss_allocation_insufficient', $checks['loss_allocation']['value']['code']);
        try {
            $this->returns->finalize($this->supplierId, self::YEAR, 'po', $return['return']['row_version'], $this->userId);
            self::fail('Finalizace prošla s odečtem nad evidovanou ztrátu.');
        } catch (\MyInvoice\Service\Tax\Return\TaxReturnException $e) {
            self::assertSame('loss_allocation_insufficient', $e->errorCode);
        }
    }

    /** Ruční evidence nesmí přepsat ztrátu stanovenou přiznáním v MyÚčtu ani uplatnění v jeho letech. */
    public function testOpeningLossValidation(): void
    {
        $this->company('Kontrolní validace ztrát s.r.o.', '112', $this->calendarPeriods(2024, self::YEAR));
        foreach ([
            [2023, ['amount' => 1000.5]],
            [2023, ['amount' => 1000, 'applied_before' => 2000, 'applied_until_year' => 2024]],
            [2023, ['amount' => 1000, 'applied_before' => 500, 'applied_until_year' => 2024]],
            [2023, ['amount' => 1000, 'starts_on' => '2022-07-01', 'ends_on' => '2023-06-30']],
        ] as [$origin, $body]) {
            try {
                $this->returns->registerOpeningLoss($this->supplierId, self::YEAR, 'po', $origin, $body);
                self::fail('Neplatná ruční evidence ztráty prošla: ' . json_encode($body));
            } catch (\MyInvoice\Service\Tax\Return\TaxReturnException $e) {
                self::assertSame('loss_opening_invalid', $e->errorCode);
            }
        }
        $this->returns->registerOpeningLoss($this->supplierId, self::YEAR, 'po', 2022, ['amount' => 1000, 'applied_before' => 500, 'applied_until_year' => 2023]);
        $this->returns->deleteOpeningLoss($this->supplierId, self::YEAR, 'po', 2022);
        self::assertSame([], $this->losses->card($this->supplierId, self::YEAR, 'po')['losses']);
    }

    /**
     * § 34 odst. 3 ZDP: obecně prospěšná společnost ztrátu neodečítá a nepřenáší, výjimkou je
     * o.p.s., která je vysokou školou nebo poskytovatelem zdravotních služeb.
     *   602 tržby 600 000, 518 služby 100 000 → ř. 200 = 500 000, evidovaná ztráta 2023 80 000
     *   bez výjimky: ř. 230 = 0, ř. 290 = 105 000; s výjimkou: ř. 230 = 80 000, ř. 290 = 88 200
     * Ztráta roku o.p.s. bez výjimky se do evidence pro další roky nezapíše.
     */
    public function testPublicBenefitCompanyCannotDeductLossUnlessException(): void
    {
        $this->company('Kontrolní o.p.s.', '141', [[self::YEAR, '2025-01-01', '2025-12-31']]);
        $this->post('2025-03-31', [['311', '602', 600000]]);
        $this->post('2025-04-30', [['518', '321', 100000]]);
        $this->returns->registerOpeningLoss($this->supplierId, self::YEAR, 'po', 2023, ['amount' => 80000]);

        $excluded = $this->draft(self::YEAR, ['loss_carryforward' => 80000]);
        self::assertSame(0.0, self::lines($excluded)[230]);
        self::assertSame(105000.0, self::lines($excluded)[290]);
        self::assertWarningContains($excluded['warnings'], '§ 34 odst. 3 ZDP');
        self::assertSame('141', $excluded['podklady']['legal_form']);

        $exception = $this->draft(self::YEAR, ['loss_exception_34_3' => 'university']);
        self::assertSame(80000.0, self::lines($exception)[230]);
        self::assertSame(88200.0, self::lines($exception)[290]);

        $this->company('Kontrolní ztrátová o.p.s.', '141', [[self::YEAR, '2025-01-01', '2025-12-31']]);
        $this->post('2025-04-30', [['518', '321', 100000]]);
        $loss = $this->draft(self::YEAR);
        self::assertSame(-100000.0, self::lines($loss)[200]);
        $this->returns->finalize($this->supplierId, self::YEAR, 'po', $loss['return']['row_version'], $this->userId);
        self::assertSame([], $this->losses->card($this->supplierId, 2026, 'po')['losses']);
    }

    /** @return list<list<string>> řádky tabulky E (VetaV) */
    private static function tableE(\DOMDocument $dom): array
    {
        $rows = [];
        foreach ($dom->getElementsByTagName('VetaV') as $row) {
            $rows[] = array_map(static fn (string $a): string => $row->getAttribute($a), ['pr1e_sl_1_od', 'pr1e_sl_1_do', 'pr1e_sl_2', 'pr1e_sl_3', 'pr1e_sl_4', 'pr1e_sl_5']);
        }
        return $rows;
    }

    /** @return array{0:string,1:string} celkem sloupce 4 a 5 tabulky E (VetaI) */
    private static function tableETotals(\DOMDocument $dom): array
    {
        $total = $dom->getElementsByTagName('VetaI')->item(0);
        return [(string) $total?->getAttribute('pr1e_sl_4_celk'), (string) $total?->getAttribute('kc_dppc65_d85')];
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
