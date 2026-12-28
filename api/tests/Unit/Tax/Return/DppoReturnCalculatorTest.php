<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Return;

use MyInvoice\Service\Tax\Return\DppoEpoXmlParser;
use MyInvoice\Service\Tax\Return\DppoReconciliationDiffBuilder;
use MyInvoice\Service\Tax\Return\DppoReturnCalculator;
use PHPUnit\Framework\TestCase;

/**
 * Jednotkové testy výpočtu DPPO (Epic DP, issue #18). Hodnoty ručně dopočtené.
 * Pokrývá: kladný/záporný VH, oba směry rozdílu odpisů, ztráta §34, dary s capem,
 * zaokrouhlení ↓1000, sleva §35, zálohy dle prahů §38a.
 */
final class DppoReturnCalculatorTest extends TestCase
{
    private DppoReturnCalculator $calc;

    /** @var array<string,mixed> */
    private array $c = [
        'corporate_tax_rate' => 0.21,
        'donation_cap_po_pct' => 0.30,
        'disabled_employee_credit' => 18000,
        'disabled_employee_credit_severe' => 60000,
        'advance_threshold_low' => 30000,
        'advance_threshold_high' => 150000,
        'rounding_base_po' => 1000,
    ];

    protected function setUp(): void
    {
        $this->calc = new DppoReturnCalculator();
    }

    /** @param array<string,mixed> $data @param array<string,mixed> $inputs @return array<string,mixed> */
    private function calcRun(array $data, array $inputs): array
    {
        return $this->calc->compute($data, $inputs, $this->c);
    }

    /** @param list<array<string,mixed>> $lines */
    private static function lineValue(array $lines, int $n): float
    {
        foreach ($lines as $l) {
            if ($l['line'] === $n) {
                return (float) $l['value'];
            }
        }
        throw new \RuntimeException("Řádek $n nenalezen");
    }

    public function testSeparateBaseRequiresManualTaxBeforeFiling(): void
    {
        $r = $this->calcRun(['vh' => 100000], [
            'manual_decrease_items' => [['text' => 'Zahraniční dividenda', 'amount' => 100000, 'line' => 130]],
        ]);
        self::assertSame(100000.0, self::lineValue($r['lines'], 130));
        self::assertStringContainsString('331 až 335', implode("\n", $r['warnings']));
    }

    public function testComprehensiveScenario(): void
    {
        $r = $this->calcRun(
            [
                'vh' => 500000,
                'non_deductible_costs' => 20000,
                'disposal_nondeductible_residual' => 10000,
                'depreciation' => ['tax' => 40000, 'accounting' => 100000],
            ],
            [
                'manual_increase_items' => [['text' => 'x', 'amount' => 5000]],
                'manual_decrease_items' => [['text' => 'y', 'amount' => 15000]],
                'loss_carryforward' => 100000,
                'donations' => 200000,
                'disabled_employees_avg' => 1,
                'tax_paid_advances' => 20000,
            ]
        );
        $L = $r['lines'];
        self::assertSame(30000.0, self::lineValue($L, 40));   // 20000 + 10000
        self::assertSame(60000.0, self::lineValue($L, 50));   // účetní 100k − daňové 40k
        self::assertSame(0.0, self::lineValue($L, 150));
        self::assertSame(580000.0, self::lineValue($L, 200)); // 500+30+60+5−15 tis
        self::assertSame(100000.0, self::lineValue($L, 230)); // ztráta plně
        self::assertSame(480000.0, self::lineValue($L, 250));
        self::assertSame(144000.0, self::lineValue($L, 260)); // cap 30 % z 480k
        self::assertSame(336000.0, self::lineValue($L, 270)); // 480−144, zaokr. tis.
        self::assertSame(70560.0, self::lineValue($L, 290));  // 336000 × 0.21
        self::assertSame(18000.0, self::lineValue($L, 300));  // 1 zaměstnanec se ZP
        self::assertSame(52560.0, self::lineValue($L, 340));  // 70560 − 18000
        self::assertSame(52560.0, self::lineValue($L, 360));  // poslední známá daň pro §38a
        self::assertSame(32560.0, $r['balance_due']);
        self::assertSame(52560.0, $r['tax']);
        // Zálohy §38a: 52 560 v pásmu 30–150 tis → 2 pololetní po 40 % = 21 100 (↑100).
        self::assertSame('semiannual', $r['next_advances']['regime']);
        self::assertSame(21100.0, $r['next_advances']['amount']);
        self::assertNotEmpty($r['warnings']); // dary nadlimit
    }

    public function testNegativeVhProducesLossWarningAndZeroTax(): void
    {
        $r = $this->calcRun(['vh' => -50000], ['loss_carryforward' => 100000]);
        self::assertSame(-50000.0, self::lineValue($r['lines'], 200));
        self::assertSame(0.0, self::lineValue($r['lines'], 230), 'Ztráta se na zápornou základnu neuplatní.');
        self::assertSame(0.0, self::lineValue($r['lines'], 270));
        self::assertSame(0.0, $r['tax']);
        self::assertSame('none', $r['next_advances']['regime']);
        self::assertNotEmpty($r['warnings']);
    }

    public function testDepreciationDecreaseLowersBase(): void
    {
        $r = $this->calcRun(['vh' => 200000, 'depreciation' => ['tax' => 100000, 'accounting' => 40000]], []);
        self::assertSame(60000.0, self::lineValue($r['lines'], 150)); // daňové > účetní
        self::assertSame(0.0, self::lineValue($r['lines'], 50));
        self::assertSame(140000.0, self::lineValue($r['lines'], 200));
        self::assertSame(29400.0, $r['tax']); // 140000 × 0.21
        self::assertSame('none', $r['next_advances']['regime']); // 29 400 ≤ 30 000
    }

    public function testRoundingDownToThousands(): void
    {
        $r = $this->calcRun(['vh' => 123456], []);
        self::assertSame(123000.0, self::lineValue($r['lines'], 270));
        self::assertSame(25830.0, $r['tax']); // 123000 × 0.21
    }

    public function testLossCappedToBase(): void
    {
        $r = $this->calcRun(['vh' => 30000], ['loss_carryforward' => 100000]);
        self::assertSame(30000.0, self::lineValue($r['lines'], 230), 'Ztráta jen do výše základu.');
        self::assertSame(0.0, self::lineValue($r['lines'], 250));
        self::assertSame(0.0, $r['tax']);
        // Zbytek ztráty k převodu → warning.
        self::assertNotEmpty($r['warnings']);
    }

    public function testAdvancesQuarterlyAboveHighThreshold(): void
    {
        $r = $this->calcRun(['vh' => 2000000], []);
        self::assertSame(420000.0, $r['tax']); // 2M × 0.21
        self::assertSame('quarterly', $r['next_advances']['regime']);
        self::assertSame(105000.0, $r['next_advances']['amount']); // 25 % z 420k
        self::assertSame(420000.0, $r['next_advances']['total']);
    }

    public function testSevereDisabledCredit(): void
    {
        $r = $this->calcRun(['vh' => 1000000], ['disabled_employees_avg' => 2, 'disabled_employees_severe_avg' => 1]);
        // 2×18000 + 1×60000 = 96000
        self::assertSame(96000.0, self::lineValue($r['lines'], 300));
        self::assertSame(210000.0 - 96000.0, $r['tax']);
    }

    public function testCreditsCannotMakeTaxNegative(): void
    {
        $r = $this->calcRun(['vh' => 50000], ['disabled_employees_avg' => 100]);
        self::assertSame(0.0, $r['tax'], 'Slevy §35 nemohou daň stlačit pod nulu.');
        self::assertSame(10500.0, self::lineValue($r['lines'], 300), 'Ř. 300 je omezen daní z ř. 290.');
        self::assertSame(1800000.0, $r['summary']['credits_entitlement']);
    }

    public function testLossYearKeepsLine250NonNegative(): void
    {
        $r = $this->calcRun(['vh' => -50000], []);
        self::assertSame(-50000.0, self::lineValue($r['lines'], 200));
        self::assertSame(0.0, self::lineValue($r['lines'], 250));
    }

    /**
     * Pokyny k DPPO: účetní ZC vyřazeného majetku vyšší než daňová = ř. 40 (náklad nad
     * daňový výdaj § 24/25), daňová ZC vyšší = ř. 160 (výslovně „rozdíl, o který daňová
     * zůstatková cena převyšuje účetní"). Ř. 62/162 jsou jen pro případy neuvedené jinde.
     */
    public function testDisposalResidualBridgeAdjustsBaseBothWays(): void
    {
        $increase = $this->calcRun(['vh' => 100000, 'non_deductible_costs' => 1000, 'disposal_tax_increase' => 20000], []);
        self::assertSame(21000.0, self::lineValue($increase['lines'], 40));
        self::assertSame(0.0, self::lineValue($increase['lines'], 62));
        self::assertSame(21000.0, self::lineValue($increase['lines'], 70));
        self::assertSame(121000.0, self::lineValue($increase['lines'], 200));

        $decrease = $this->calcRun(['vh' => 100000, 'disposal_tax_decrease' => 30000, 'disposal_decrease_groups' => ['54' => 25000, '55' => 5000]], []);
        self::assertSame(30000.0, self::lineValue($decrease['lines'], 160));
        self::assertSame(0.0, self::lineValue($decrease['lines'], 162));
        self::assertSame(30000.0, self::lineValue($decrease['lines'], 170));
        self::assertSame(70000.0, self::lineValue($decrease['lines'], 200));
        self::assertSame([['group' => '54', 'amount' => 25000.0], ['group' => '55', 'amount' => 5000.0]], $decrease['line160_appendix']);
    }

    /** § 24/2/w ZDP: převis nabývací ceny prodaných podílů nad příjmy z prodeje je nedaňový → ř. 40. */
    public function testSecuritiesCostExcessIsAddedOnLine40(): void
    {
        $r = $this->calcRun(['vh' => 100000, 'non_deductible_costs' => 1000, 'securities_cost_excess' => 200], []);
        self::assertSame(1200.0, self::lineValue($r['lines'], 40));
        self::assertSame(0.0, self::lineValue($r['lines'], 62));
        self::assertSame(101200.0, self::lineValue($r['lines'], 200));
        self::assertStringContainsString('§24/2/w', self::lineSource($r['lines'], 40));
        self::assertSame(1200.0, DppoReturnCalculator::accountingAdjustments(['non_deductible_costs' => 1000, 'securities_cost_excess' => 200])[40],
            'Převzaté podané přiznání odečítá z ř. 40 část z účetnictví; připočet podílů do ní patří.');

        $none = $this->calcRun(['vh' => 100000, 'securities_cost_excess' => 0], []);
        self::assertSame(0.0, self::lineValue($none['lines'], 40));
        self::assertStringNotContainsString('§24/2/w', self::lineSource($none['lines'], 40));
    }

    /** @param list<array<string,mixed>> $lines */
    private static function lineSource(array $lines, int $n): string
    {
        foreach ($lines as $l) {
            if ($l['line'] === $n) {
                return (string) $l['source'];
            }
        }
        throw new \RuntimeException("Řádek $n nenalezen");
    }

    public function testDonationItemsExcludeBelow2000(): void
    {
        // E7 (audit 2026-07): §20/8 — PO odečte jen dary v hodnotě ≥ 2 000 Kč.
        // Položky: 5 000 + 2 000 (uznatelné) + 1 500 + 500 (pod limitem → vyloučit).
        $r = $this->calcRun(
            ['vh' => 1000000],
            ['donation_items' => [
                ['text' => 'Nadace A', 'amount' => 5000],
                ['text' => 'Spolek B', 'amount' => 2000],
                ['text' => 'Malý dar C', 'amount' => 1500],
                ['text' => 'Drobnost D', 'amount' => 500],
            ]],
        );
        self::assertSame(7000.0, self::lineValue($r['lines'], 260), 'Odečet jen 5000 + 2000.');
        self::assertNotEmpty($r['warnings']);
        $joined = implode("\n", $r['warnings']);
        self::assertStringContainsString('2 000 Kč', $joined);
    }

    public function testAggregateDonationsEmitsMinimumWarning(): void
    {
        $r = $this->calcRun(['vh' => 1000000], ['donations' => 10000]);
        self::assertSame(10000.0, self::lineValue($r['lines'], 260), 'Agregát se použije beze změny.');
        $joined = implode("\n", $r['warnings']);
        self::assertStringContainsString('2 000 Kč', $joined, 'Varování k ověření minima daru.');
    }

    // ── §38a splatnosti záloh — kotví se na ZAČÁTEK zálohového období (ends_on + 1) ──

    public function testAdvanceDueDatesCalendarYear(): void
    {
        // Kalendářní rok → čtvrtletní zálohy 15. 3./6./9./12.
        $r = $this->calcRun(['vh' => 2000000, 'period' => ['starts_on' => '2024-01-01', 'ends_on' => '2024-12-31']], []);
        self::assertSame('quarterly', $r['next_advances']['regime']);
        self::assertStringContainsString('15. 3., 15. 6., 15. 9. a 15. 12.', $r['next_advances']['note']);
    }

    public function testAdvanceDueDatesFiscalYearShifted(): void
    {
        // Hospodářský rok 1. 7. 2024 – 30. 6. 2025 → zálohové období začíná 1. 7.,
        // čtvrtletní splatnosti 3./6./9./12. měsíce období = 15. 9./12./3./6.
        $r = $this->calcRun(['vh' => 2000000, 'period' => ['starts_on' => '2024-07-01', 'ends_on' => '2025-06-30']], []);
        self::assertSame('quarterly', $r['next_advances']['regime']);
        self::assertStringContainsString('15. 9., 15. 12., 15. 3. a 15. 6.', $r['next_advances']['note']);
    }

    public function testAdvanceDueDatesShortenedPeriodFollowsNextCalendarYear(): void
    {
        // Zkrácené první období 15. 3. – 31. 12. 2024: zálohy NEsmí být posunuté podle
        // března (starts_on), ale navazovat na následující řádný kalendářní rok (ends_on+1
        // = 1. 1.) → 15. 3./6./9./12. Regrese na starý bug „odvozeno z počátku období".
        $r = $this->calcRun(['vh' => 2000000, 'period' => ['starts_on' => '2024-03-15', 'ends_on' => '2024-12-31']], []);
        self::assertStringContainsString('15. 3., 15. 6., 15. 9. a 15. 12.', $r['next_advances']['note']);
    }

    public function testAdvancesFromProlongedFirstPeriodAreRecalculatedTo12Months(): void
    {
        // § 38a odst. 6 ZDP: prodloužené první období 10. 11. 2026 – 31. 12. 2027 má 14 měsíců.
        // Daň 420 000 Kč se pro zálohy přepočte na 12 měsíců: 420 000 / 14 × 12 = 360 000 Kč.
        $r = $this->calcRun(['vh' => 2000000, 'period' => ['starts_on' => '2026-11-10', 'ends_on' => '2027-12-31']], []);
        self::assertSame(420000.0, $r['tax']);
        self::assertSame('quarterly', $r['next_advances']['regime']);
        self::assertSame(90000.0, $r['next_advances']['amount']); // 25 % z 360 000
        self::assertSame(14, $r['next_advances']['period_months']);
        self::assertSame(360000.0, $r['next_advances']['last_known_tax_12m']);
        self::assertStringContainsString('§ 38a odst. 6', $r['next_advances']['note']);
    }

    public function testAdvancesFromShortenedPeriodAreRecalculatedTo12MonthsIncludingRegime(): void
    {
        // Zkrácené první období 15. 3. – 31. 12. 2024 = 10 měsíců: daň 29 400 Kč (pod hranicí
        // 30 000 Kč) se přepočte na 35 280 Kč → pololetní zálohy 40 %, ne „bez záloh".
        $r = $this->calcRun(['vh' => 140000, 'period' => ['starts_on' => '2024-03-15', 'ends_on' => '2024-12-31']], []);
        self::assertSame(29400.0, $r['tax']);
        self::assertSame(10, $r['next_advances']['period_months']);
        self::assertSame(35280.0, $r['next_advances']['last_known_tax_12m']);
        self::assertSame('semiannual', $r['next_advances']['regime']);
        self::assertSame(14200.0, $r['next_advances']['amount']); // 40 % z 35 280, nahoru na stovky
    }

    public function testAdvancesFromFullYearAreNotRecalculated(): void
    {
        $r = $this->calcRun(['vh' => 2000000, 'period' => ['starts_on' => '2024-07-01', 'ends_on' => '2025-06-30']], []);
        self::assertSame(105000.0, $r['next_advances']['amount']);
        self::assertArrayNotHasKey('period_months', $r['next_advances']);
        self::assertSame(12, DppoReturnCalculator::periodMonths('2024-07-01', '2025-06-30'));
        self::assertSame(14, DppoReturnCalculator::periodMonths('2026-11-10', '2027-12-31'));
        self::assertNull(DppoReturnCalculator::periodMonths('', '2025-06-30'));
    }

    public function testAdvanceDatesSemiannualCalendar(): void
    {
        // Pásmo 30–150 tis → 2 pololetní zálohy, kalendářní rok = 15. 6. a 15. 12.
        $r = $this->calcRun(['vh' => 300000, 'period' => ['starts_on' => '2024-01-01', 'ends_on' => '2024-12-31']], []);
        self::assertSame('semiannual', $r['next_advances']['regime']);
        self::assertStringContainsString('15. 6. a 15. 12.', $r['next_advances']['note']);
    }

    public function testMissingPeriodWarnsAboutAssumedCalendarAdvances(): void
    {
        // Bez období se předpokládá kalendářní rok → warning, ať to není tiché.
        $r = $this->calcRun(['vh' => 2000000], []);
        self::assertSame('quarterly', $r['next_advances']['regime']);
        self::assertNotEmpty(array_filter($r['warnings'], static fn ($w) => str_contains($w, '§38a')));
    }

    /**
     * Feature 1 — projekce: z podkladů s closing_projection se dopočte PROJEKTOVANÁ daň z
     * projektovaného VH, aniž se změní posted řádky. Základ jen z VH (žádné jiné úpravy):
     * posted 500 000 → daň 105 000 (× 21 %); projektovaný 600 000 → daň 126 000.
     */
    public function testProjectionDerivesProjectedTaxFromProjectedVh(): void
    {
        $r = $this->calcRun(
            [
                'vh' => 500000,
                'closing_projection' => [
                    'is_projection' => true,
                    'vh_posted' => 500000.0,
                    'vh_projected' => 600000.0,
                    'items' => [
                        ['key' => 'small_asset_accrual', 'label_key' => 'x', 'amount' => 90000.0, 'sign' => 1, 'optional' => false],
                    ],
                ],
            ],
            []
        );
        // Posted daň beze změny.
        self::assertSame(105000.0, $r['tax']);
        self::assertNotNull($r['projection']);
        self::assertTrue($r['projection']['is_projection']);
        self::assertSame(600000.0, $r['projection']['vh_projected']);
        self::assertSame(600000.0, $r['projection']['projected_base']);
        self::assertSame(126000.0, $r['projection']['projected_tax']);
    }

    /**
     * Nezaúčtované odpisy v projekci jdou do rozdílu odpisů stejnou cestou jako zaúčtované:
     * zaúčtováno účetní 10 000 / daňové 10 000 (ř. 50 = 0), nezaúčtováno účetní 30 000 /
     * daňové 12 000 → ř. 50 projekce = 18 000. Základ 500 000 − 30 000 + 18 000 = 488 000.
     */
    public function testProjectedDepreciationUsesSameLine50And150AsPosted(): void
    {
        $r = $this->calcRun(
            [
                'vh' => 500000,
                'depreciation' => ['tax' => 10000.0, 'accounting' => 10000.0],
                'closing_projection' => [
                    'is_projection' => true,
                    'vh_posted' => 500000.0,
                    'vh_projected' => 470000.0,
                    'depreciation' => ['accounting' => 30000.0, 'tax' => 12000.0],
                    'items' => [['key' => 'depreciation', 'label_key' => 'x', 'amount' => 30000.0, 'sign' => -1, 'optional' => false]],
                ],
            ],
            []
        );
        self::assertSame(500000.0, $r['summary']['base'], 'Zaúčtovaný základ se nemění.');
        self::assertSame(18000.0, $r['projection']['projected_increases']);
        self::assertSame(0.0, $r['projection']['projected_decreases']);
        self::assertSame(488000.0, $r['projection']['projected_base']);
        self::assertSame(102480.0, $r['projection']['projected_tax']);

        // Tentýž stav po zaúčtování (odpisy v podkladech, projekce bez odpisů) dá stejný základ.
        $posted = $this->calcRun(['vh' => 470000, 'depreciation' => ['tax' => 22000.0, 'accounting' => 40000.0]], []);
        self::assertSame(488000.0, $posted['summary']['base']);
        self::assertSame(102480.0, $posted['tax']);
    }

    /** Bez projekce (nebo is_projection=false) je result['projection'] null a posted daň beze změny. */
    public function testNoProjectionKeyWhenNotProjecting(): void
    {
        $r = $this->calcRun(['vh' => 500000], []);
        self::assertNull($r['projection']);
        self::assertSame(105000.0, $r['tax']);
    }

    // ── Úkol #41 — paušální výdaj na dopravu (§24/2/zt): řádkový rozpis ──────────
    //
    // Rekonciliace proti skutečně podanému přiznání ukázala, že základ i daň SEDÍ, ale
    // rozpis na řádky se lišil: add-back PHM patří CELÝ na ř.40 spolu s ostatními
    // nedaňovými náklady, ne na ř.62. Paušál sám jde podle pokynů na ř.162; podání, které
    // ho má na ř.112, se převezme s výslovným řádkem položky.

    public function testFlatRateTravelExpenseMapsToLine162AndAddbackToLine40(): void
    {
        $r = $this->calcRun(
            ['vh' => 3010500, 'non_deductible_costs' => 12000, 'depreciation' => ['tax' => 0, 'accounting' => 0]],
            [
                'manual_increase_items' => [['text' => 'PHM přičtené zpět (uplatněn paušál na dopravu)', 'amount' => 14000]],
                'manual_decrease_items' => [['text' => 'Paušální výdaj na dopravu §24/2 zt (9 měsíců × 5 000)', 'amount' => 45000]],
            ]
        );
        $L = $r['lines'];
        self::assertSame(26000.0, self::lineValue($L, 40), 'ř.40 = celý add-back (12 000 nedaňové + 14 000 PHM), stejně jako v podaném přiznání.');
        self::assertSame(0.0, self::lineValue($L, 62), 'ř.62 už paušál dopravy (add-back PHM) neobsahuje.');
        self::assertSame(0.0, self::lineValue($L, 112));
        self::assertSame(45000.0, self::lineValue($L, 162), 'ř.162 = paušál na dopravu.');
        self::assertSame(45000.0, self::lineValue($L, 170), 'ř.170 souhrn snižujících = paušál dopravy.');
        self::assertSame(2991500.0, self::lineValue($L, 200), 'Základ daně beze změny.');
        self::assertSame(628110.0, $r['tax'], 'Daň beze změny.');
        $joined = implode("\n", $r['warnings']);
        self::assertStringNotContainsString('Paušální výdaj na dopravu', $joined, 'Mapování je věcně ověřené proti podanému přiznání 2024 — bez varování.');
    }

    /** Beze změny textu (obecná §23 položka) zůstává mapování na ř.62/162, jako dřív. */
    public function testNonTravelManualItemsStillMapToLine62And162(): void
    {
        $r = $this->calcRun([], [
            'manual_increase_items' => [['text' => 'Pokuta od finančního úřadu', 'amount' => 3000]],
            'manual_decrease_items' => [['text' => 'Jiná ruční položka §23', 'amount' => 4000]],
        ]);
        $L = $r['lines'];
        self::assertSame(0.0, self::lineValue($L, 40));
        self::assertSame(3000.0, self::lineValue($L, 62));
        self::assertSame(0.0, self::lineValue($L, 112));
        self::assertSame(4000.0, self::lineValue($L, 162));
        self::assertSame(4000.0, self::lineValue($L, 170), 'ř.170 souhrn i pro obecné §23 položky mimo paušál dopravy.');
    }

    /**
     * Rekonciliace ŘÁDEK PO ŘÁDKU proti skutečně podanému EPO XML (viz test výše) —
     * dřív 13/16 (ř.40/62/162 neseděly), teď musí sedět VŠECHNY tracked řádky (0 mismatch).
     */
    public function testFlatRateTravelExpenseReconcilesAllLinesAgainstFiledXml(): void
    {
        $filedXml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<Pisemnost nazevSW="EPO MF ČR" verzeSW="45.9.2">
<DPPDP9 verzePis="04.01">
<VetaD c_nace="620900" typ_dapdpp="M" typ_zo="A" typ_popldpp="1" c_ufo_cil="451" zdobd_od="01.01.2024" dokument="DP9" kc_v_4="-628110" dapdpp_forma="B" k_uladis="DPP" zdobd_do="31.12.2024" />
<VetaP psc="11000" zkrobchjm="Ukázková firma s.r.o." dic="12345678" naz_obce="Praha 1" rod_c="12345678" />
<VetaO kc_ii_360="628110" kc_ii_340="628110" kc_ii230_250="2991500" kc_ii270_280="21" kc_ii260_270="2991000" kc_ii300_310="628110" kc_ii50_40="26000" kc_ii190_170="45000" kc_ii_112="45000" kc_ii200_200="2991500" kc_ii320_330="628110" kc_ii280_290="628110" kc_ii10_10="3010500" kc_ii80_70="26000" kc_ii_220="2991500" d_hospvysl="31.12.2024" />
</DPPDP9>
</Pisemnost>
XML;
        $parsed = (new DppoEpoXmlParser())->parse($filedXml);

        $r = $this->calcRun(
            ['vh' => 3010500, 'non_deductible_costs' => 12000, 'depreciation' => ['tax' => 0, 'accounting' => 0]],
            [
                'manual_increase_items' => [['text' => 'PHM přičtené zpět (uplatněn paušál na dopravu)', 'amount' => 14000]],
                'manual_decrease_items' => [['text' => 'Paušální výdaj na dopravu §24/2 zt (9 měsíců × 5 000)', 'amount' => 45000, 'line' => 112]],
            ]
        );

        $diff = (new DppoReconciliationDiffBuilder())->build((array) $r['lines'], $parsed['lines']);

        $mismatchDetail = implode("\n", array_map(
            static fn (array $row): string => sprintf('ř.%d: our=%s filed=%s', $row['line'], $row['our_value'], $row['filed_value']),
            array_values(array_filter($diff['rows'], static fn (array $row): bool => !$row['match']))
        ));
        self::assertSame(0, $diff['mismatched'], "Řádky, které nesedí:\n" . $mismatchDetail);
        self::assertSame(count($r['lines']), $diff['matched']);
    }

    public function testFilingDeadlineWithinThePeriodIsReported(): void
    {
        $period = ['vh' => 1000, 'period' => ['starts_on' => '2025-07-01', 'ends_on' => '2026-06-30']];
        $reported = fn (string $deadline): bool => str_contains(implode("\n", $this->calcRun($period, ['filing_deadline' => $deadline])['warnings']), 'není po konci období');
        self::assertTrue($reported('2026-06-30'));
        self::assertFalse($reported('2026-07-01'));
        self::assertFalse($reported(''));
    }
}
