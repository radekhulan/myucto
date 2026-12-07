<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax\Return\Golden;

use PHPUnit\Framework\Attributes\Group;

/**
 * Kontrolní příklad 1: s.r.o. se ziskem, nedaňovými náklady § 25 a ruční připočitatelnou
 * položkou § 23, zaokrouhlení základu na tisíce dolů a daň 21 % (§ 21 odst. 1 ZDP).
 */
#[Group('integration')]
final class DppoGoldenProfitTest extends DppoGoldenTestCase
{
    private const YEAR = 2025;

    /**
     * Zaúčtováno v roce 2025:
     *   602 tržby                         2 000 000,00
     *   518 služby                          900 000,00
     *   521 mzdy                            400 000,00
     *   513 reprezentace (§ 25/1/t)          45 000,00  nedaňový účet
     *   545 pokuta (§ 25/1/f)                12 345,67  nedaňový účet
     *   549 manko v pokladně (§ 25/1/n)       8 000,00  nedaňový účet
     * Ruční zvyšující položka § 23 (ř. 62): 15 250 Kč.
     *
     * ř. 10  VH = 2 000 000 − 1 365 345,67 = 634 654,33 → 634 654
     * ř. 40  45 000 + 12 345,67 + 8 000 = 65 345,67 → 65 346
     * ř. 62  15 250
     * ř. 70  65 346 + 15 250 = 80 596
     * ř. 200 634 654 + 80 596 = 715 250 (součet zaokrouhlených řádků, ř. 10 + 70 − 170)
     * ř. 250 715 250 (bez ztráty a odečtů)
     * ř. 270 715 000 (§ 20 odst. 11: na celé tisíce dolů)
     * ř. 290 715 000 × 21 % = 150 150
     * ř. 340 150 150
     * Zálohy § 38a odst. 1: poslední známá daň nad 150 000 → čtvrtletní 25 % = 37 537,50,
     * zaokrouhleno na celé stokoruny nahoru (§ 38a odst. 9 nebo pokyny) 37 600.
     */
    public function testProfitWithNonDeductibleCostsAndManualIncrease(): void
    {
        $periodIds = $this->company('Kontrolní zisk s.r.o.', '112', [[self::YEAR, '2025-01-01', '2025-12-31']]);
        $this->post('2025-03-31', [['311', '602', 2000000]], 'Tržby');
        $this->post('2025-04-30', [['518', '321', 900000]], 'Služby');
        $this->post('2025-05-31', [['521', '331', 400000]], 'Mzdy');
        $this->post('2025-06-15', [['513', '321', 45000]], 'Reprezentace');
        $this->post('2025-07-10', [['545', '379', 12345.67]], 'Pokuta');
        $this->post('2025-08-31', [['549', '211', 8000]], 'Manko v pokladně');

        $return = $this->draft(self::YEAR, ['manual_increase_items' => [
            ['text' => 'Neuhrazený závazek 30 měsíců po splatnosti (§ 23/3/a/12)', 'amount' => 15250],
        ]]);
        $xml = $this->xml(self::YEAR);

        self::assertLines($return, $xml['vetaO'], [
            10 => 634654, 40 => 65346, 50 => 0, 62 => 15250, 70 => 80596,
            150 => 0, 170 => 0, 200 => 715250, 230 => 0, 250 => 715250, 260 => 0,
            270 => 715000, 290 => 150150, 300 => 0, 310 => 150150,
        ]);
        self::assertSame(150150.0, (float) $return['computed']['tax']);
        self::assertSame('21', $xml['vetaO']['kc_ii270_280'], 'Sazba daně v XML je celé procento.');
        self::assertSame('passed', $xml['xsd_status']);

        // Příloha č. 1, tabulka A: celkem se rovná ř. 40, ř. 62 má zvláštní přílohu.
        self::assertSame('65346', $xml['dom']->getElementsByTagName('VetaE')->item(0)?->getAttribute('kc_dpp_a12'));
        $appendix = $xml['dom']->getElementsByTagName('VetaR')->item(0);
        self::assertSame('62', $appendix?->getAttribute('c_radku'));
        self::assertStringContainsString('15 250 Kč', (string) $appendix?->getAttribute('t_prilohy'));

        $advances = $return['computed']['next_advances'];
        self::assertSame('quarterly', $advances['regime']);
        self::assertSame(37600.0, (float) $advances['amount']);
        self::assertStringContainsString('15. 3., 15. 6., 15. 9. a 15. 12.', $advances['note']);

        // Krok uzávěrky „Daň z příjmů" navrhuje stejnou daň jako rozpracované přiznání.
        $preview = $this->closing->incomeTaxPreview($this->supplierId, $periodIds[self::YEAR]);
        self::assertSame(150150.0, (float) $preview['suggested_amount']);
        self::assertSame('computed_from_ledger', $preview['suggested_source']);
    }

    /** Chybějící právní forma je nález předfinalizační kontroly (UI z něj odkáže do nastavení firmy). */
    public function testMissingLegalFormIsReported(): void
    {
        $this->company('Kontrolní bez právní formy', null, [[self::YEAR, '2025-01-01', '2025-12-31']]);
        $this->post('2025-03-31', [['311', '602', 100000]]);
        $checks = array_column($this->draft(self::YEAR)['prefinalize_check']['checks'], null, 'key');
        self::assertFalse($checks['legal_form']['ok']);
        self::assertSame('warning', $checks['legal_form']['severity']);

        $this->company('Kontrolní s právní formou s.r.o.', '112', [[self::YEAR, '2025-01-01', '2025-12-31']]);
        $checks = array_column($this->draft(self::YEAR)['prefinalize_check']['checks'], null, 'key');
        self::assertTrue($checks['legal_form']['ok']);
    }

    /**
     * Základ těsně pod tisícem a halíře na obou stranách: zaokrouhlení po řádcích nesmí
     * posunout základ o korunu proti ř. 10 + 70 − 170 a ř. 270 jde vždy dolů.
     *
     *   602 tržby  1 000 999,49 ; 518 služby 0,49 ; 513 reprezentace 0,51
     *   VH = 1 000 998,49 → ř. 10 = 1 000 998
     *   ř. 40 = 0,51 → 1
     *   ř. 200 = 1 000 999 → ř. 270 = 1 000 000 → ř. 290 = 210 000
     */
    public function testRoundingOfLinesAndBase(): void
    {
        $this->company('Kontrolní zaokrouhlení s.r.o.', '112', [[self::YEAR, '2025-01-01', '2025-12-31']]);
        $this->post('2025-02-28', [['311', '602', 1000999.49]]);
        $this->post('2025-03-31', [['518', '321', 0.49]]);
        $this->post('2025-03-31', [['513', '321', 0.51]]);

        $return = $this->draft(self::YEAR);
        $xml = $this->xml(self::YEAR);

        self::assertLines($return, $xml['vetaO'], [
            10 => 1000998, 40 => 1, 70 => 1, 200 => 1000999, 270 => 1000000, 290 => 210000,
        ]);
    }
}
