<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax\Return;

use MyInvoice\Repository\TaxProfileRepository;
use MyInvoice\Service\Tax\Return\InsuranceSummaryService;
use MyInvoice\Service\Tax\Return\TaxReturnService;
use MyInvoice\Service\Validation\XmlSchemaValidator;
use MyInvoice\Tests\Integration\TaxEvidence\CashJournalTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Kontrolní příklady DPFO (DPFDP7) na korunu přes skutečné služby: peněžní deník daňové
 * evidence → podklady ({@see \MyInvoice\Service\Tax\Return\DpfoReturnDataProvider}) →
 * výpočet → XML → XSD `dpfdp7`. Data jsou syntetická, výpočet každého řádku je ručně
 * rozepsaný v komentáři u příkladu. Konstanty podle pokynů k DPFDP7 2025 (vzor 33)
 * a 2026 (vzor 34): sleva na poplatníka 30 840 Kč, hranice 23 % 1 676 052 (2025)
 * a 1 762 812 Kč (2026), zvýhodnění na děti 15 204 / 22 320 / 27 840 Kč, sleva na
 * manžela 24 840 Kč, dary nejvýše 30 % ř. 42, § 15a společně 48 000 Kč.
 *
 * Vše v jedné rollbackované transakci nad throwaway dodavatelem (FO, daňová evidence).
 */
#[Group('integration')]
final class DpfoControlExamplesTest extends CashJournalTestCase
{
    private TaxReturnService $returns;
    private TaxProfileRepository $profiles;

    protected function setUp(): void
    {
        parent::setUp();
        $this->returns = $this->container->get(TaxReturnService::class);
        $this->profiles = $this->container->get(TaxProfileRepository::class);
        $this->setVatPayer($this->supplierId, false);
        $this->db->pdo()->prepare(
            "UPDATE supplier SET taxpayer_type = 'fo', legal_form = '101', company_name = 'Jan Vzorový',
                    dic = 'CZ8803221247', ic = '12345679', cz_nace_code = '620000',
                    financial_office_code = '451', workplace_code = '2001',
                    street = 'Zkušební 45', city = 'Praha', zip = '11000'
              WHERE id = ?"
        )->execute([$this->supplierId]);
    }

    /**
     * Příklad 1 — 2025, OSVČ v daňové evidenci se skutečnými výdaji a souběžným zaměstnáním.
     *
     *   peněžní deník: příjem 900 000, výdaj 300 000 (neplátce DPH)
     *   Příloha 1: ř. 101 = 900 000, ř. 102 = 300 000, ř. 104 = ř. 113 = 600 000
     *   ř. 31 = ř. 34 = 240 000 (§ 6), ř. 37 = 600 000, ř. 41 = 600 000
     *   ř. 42 = 240 000 + 600 000 = 840 000 = ř. 45 = ř. 55 = ř. 56
     *   ř. 57 = 840 000 × 15 % = 126 000 = ř. 60
     *   ř. 64 = ř. 70 = 30 840, ř. 71 = 95 160 = ř. 74
     *   ř. 84 sražené zálohy 20 000, ř. 85 zaplacené 30 000 → ř. 91 = 95 160 − 50 000 = 45 160
     */
    public function testActualExpensesWithEmployment2025(): void
    {
        $year = 2025;
        $this->cashDoc('in', 'sale', 900000.0, [], null, $year . '-03-10');
        $this->cashDoc('out', 'purchase', 300000.0, [], null, $year . '-04-10');
        $this->finalClosing($year);
        $this->profiles->upsert($this->supplierId, $year, [
            'activity_rate' => 60, 'use_actual_expenses' => true, 'flat_tax_band' => 'none',
            'activities' => [$this->activity('actual', 60, 900000.0, 300000.0)],
        ]);
        $this->saveInputs($year, [
            's6_employment' => ['income' => 240000, 'withholding' => 20000],
            'tax_paid_advances' => 30000,
        ]);

        [$v, $xml, $built] = $this->xml($year);

        self::assertSame('900000', $v('VetaT', 'kc_prij7'));
        self::assertSame('300000', $v('VetaT', 'kc_vyd7'));
        self::assertSame('600000', $v('VetaT', 'kc_hosp_rozd'));
        self::assertSame('600000', $v('VetaT', 'kc_zd7p'));
        self::assertSame('N', $v('VetaT', 'vyd7proc'));
        self::assertSame('', $v('VetaT', 'pr_prij7'), 'Tabulka paušálu se u skutečných výdajů nevyplňuje.');
        self::assertSame('240000', $v('VetaO', 'kc_zd6'));
        self::assertSame('600000', $v('VetaO', 'kc_zd7'));
        self::assertSame('840000', $v('VetaO', 'kc_zakldan23'));
        self::assertSame('840000', $v('VetaS', 'kc_zdzaokr'));
        self::assertSame('126000', $v('VetaS', 'da_dan16'));
        self::assertSame('126000', $v('VetaD', 'da_celod13'));
        self::assertSame('30840', $v('VetaD', 'uhrn_slevy35ba'));
        self::assertSame('95160', $v('VetaD', 'da_slevy35ba'));
        self::assertSame('20000', $v('VetaD', 'kc_zalzavc'));
        self::assertSame('30000', $v('VetaD', 'kc_zalpred'));
        self::assertSame('45160', $v('VetaD', 'kc_zbyvpred'));
        self::assertSame('passed', $built['xsd_status'], implode(' | ', $built['warnings']));
        self::assertSame([], $built['business_errors']);
        self::assertStringContainsString('<VetaU', $xml, 'Daňová evidence s uzávěrkou nese tabulku majetku a dluhů.');
    }

    /**
     * Příklad 2 — 2026, paušál 60 % nad stropem, sazba 23 %, dvě děti.
     *
     *   ř. 101 = 2 500 000, ř. 102 = min(60 % = 1 500 000; strop 1 200 000) = 1 200 000
     *   ř. 113 = ř. 37 = 1 300 000; § 6 = 600 000 → ř. 42 = 1 900 000 = ř. 56
     *   ř. 57 = 1 762 812 × 15 % + (1 900 000 − 1 762 812) × 23 %
     *        = 264 421,80 + 31 553,24 = 295 975,04; ř. 60 = 295 976
     *   ř. 71 = 295 976 − 30 840 = 265 136
     *   ř. 72 = 15 204 + 22 320 = 37 524 = ř. 73; ř. 74 = 227 612; bonus 0
     *   ř. 91 = 227 612 − 60 000 (sražené) = 167 612
     */
    public function testFlatRateAboveCapAndHighRate2026(): void
    {
        $year = 2026;
        $this->cashDoc('in', 'sale', 2500000.0, [], null, $year . '-05-10');
        $this->finalClosing($year);
        $this->profiles->upsert($this->supplierId, $year, [
            'activity_rate' => 60, 'use_actual_expenses' => false, 'flat_tax_band' => 'none',
            'activities' => [$this->activity('pausal', 60, 2500000.0)],
            'children' => [
                $this->child('Adam', '2016-02-01', 1),
                $this->child('Bára', '2019-09-01', 2),
            ],
        ]);
        $this->saveInputs($year, ['s6_employment' => ['income' => 600000, 'withholding' => 60000]]);

        [$v, , $built] = $this->xml($year);

        self::assertSame('2500000', $v('VetaT', 'kc_prij7'));
        self::assertSame('1200000', $v('VetaT', 'kc_vyd7'));
        self::assertSame('A', $v('VetaT', 'vyd7proc'));
        self::assertSame('60', $v('VetaT', 'pr_sazba'));
        self::assertSame('1300000', $v('VetaO', 'kc_zd7'));
        self::assertSame('1900000', $v('VetaS', 'kc_zdzaokr'));
        self::assertSame('295975.04', $v('VetaS', 'da_dan16'));
        self::assertSame('295976', $v('VetaD', 'da_celod13'));
        self::assertSame('265136', $v('VetaD', 'da_slevy35ba'));
        self::assertSame('37524', $v('VetaD', 'kc_dazvyhod'));
        self::assertSame('37524', $v('VetaD', 'kc_slevy35c'));
        self::assertSame('0', $v('VetaD', 'kc_danbonus'));
        self::assertSame('227612', $v('VetaD', 'da_slevy35c'));
        self::assertSame('167612', $v('VetaD', 'kc_zbyvpred'));
        self::assertSame('12', $v('VetaD', 'm_deti'));
        self::assertSame('12', $v('VetaD', 'm_deti2'));
        self::assertSame('passed', $built['xsd_status'], implode(' | ', $built['warnings']));
        self::assertSame([], $built['business_errors']);
    }

    /**
     * Příklad 3 — 2025, paušál 40 % + § 8 + § 9 (paušál 30 %) + § 10 (výdaje nad příjem).
     *
     *   § 7: 400 000 − 40 % = 160 000 → ř. 37 = 240 000
     *   § 8: ř. 38 = 20 000
     *   § 9: 200 000 − 30 % (60 000) = 140 000 = ř. 39 (Příloha 2 ř. 201–206)
     *   § 10: C 100 000/40 000 → 60 000; A 10 000/15 000 → výdaje jen do 10 000, rozdíl 0
     *         ř. 207 = 110 000, ř. 208 = 50 000, ř. 209 = ř. 40 = 60 000
     *   ř. 41 = ř. 42 = 240 000 + 20 000 + 140 000 + 60 000 = 460 000
     *   ř. 57 = 69 000; ř. 71 = 69 000 − 30 840 = 38 160 = ř. 91
     */
    public function testOtherIncomeSections2025(): void
    {
        $year = 2025;
        $this->cashDoc('in', 'sale', 400000.0, [], null, $year . '-06-10');
        $this->finalClosing($year);
        $this->profiles->upsert($this->supplierId, $year, [
            'activity_rate' => 40, 'use_actual_expenses' => false, 'flat_tax_band' => 'none',
            'activities' => [$this->activity('pausal', 40, 400000.0)],
        ]);
        $this->saveInputs($year, [
            's8_capital' => ['base' => 20000],
            's9_rental' => ['income' => 200000, 'expenses' => 0, 'expense_mode' => 'pausal'],
            's10_items' => [
                ['kind_code' => 'C', 'text' => 'Prodej movité věci', 'income' => 100000, 'expenses' => 40000],
                ['kind_code' => 'A', 'text' => 'Příležitostná činnost', 'income' => 10000, 'expenses' => 15000],
            ],
        ]);

        [$v, , $built] = $this->xml($year);

        self::assertSame('240000', $v('VetaO', 'kc_zd7'));
        self::assertSame('20000', $v('VetaO', 'kc_zakldan8'));
        self::assertSame('140000', $v('VetaO', 'kc_zd9'));
        self::assertSame('60000', $v('VetaO', 'kc_zd10'));
        self::assertSame('460000', $v('VetaO', 'kc_uhrn'));
        self::assertSame('460000', $v('VetaO', 'kc_zakldan23'));
        self::assertSame('200000', $v('VetaV', 'kc_prij9'));
        self::assertSame('60000', $v('VetaV', 'kc_vyd9'));
        self::assertSame('A', $v('VetaV', 'vyd9proc'));
        self::assertSame('110000', $v('VetaV', 'kc_prij10'));
        self::assertSame('50000', $v('VetaV', 'kc_vyd10'));
        self::assertSame('55000', $v('VetaV', 'uhrn_vydaje10'));
        self::assertSame('60000', $v('VetaV', 'kc_zd10p'));
        self::assertSame('69000', $v('VetaS', 'da_dan16'));
        self::assertSame('38160', $v('VetaD', 'kc_zbyvpred'));
        self::assertSame('passed', $built['xsd_status'], implode(' | ', $built['warnings']));
        self::assertSame([], $built['business_errors']);
    }

    /**
     * Příklad 4 — 2025, § 15 a slevy § 35ba včetně manželky a dítěte do 3 let.
     *
     *   § 7: 600 000 − 60 % = 240 000 = ř. 42
     *   § 15: dary 6 000 (≥ 1 000, ≤ 30 % ř. 42) + úroky 80 000 (9 měsíců, strop 112 500)
     *         + penzijní 30 000 + životní 30 000 → § 15a společně max 48 000
     *         ř. 54 = 6 000 + 80 000 + 48 000 = 134 000; ř. 55 = ř. 56 = 106 000
     *   ř. 57 = 15 900; slevy: 30 840 + manželka 12 × 2 070 = 24 840 + invalidita
     *         1./2. st. 4 × 210 = 840 → ř. 70 = 56 520, ř. 71 = 0
     *   dítě (1. pořadí, 12 měsíců) 15 204 → sleva 0, bonus 15 204 (příjem § 7 600 000
     *         > 6× minimální mzdy 124 800) → ř. 91 = −15 204
     */
    public function testDeductionsCreditsAndBonus2025(): void
    {
        $year = 2025;
        $this->cashDoc('in', 'sale', 600000.0, [], null, $year . '-02-10');
        $this->finalClosing($year);
        $this->profiles->upsert($this->supplierId, $year, [
            'activity_rate' => 60, 'use_actual_expenses' => false, 'flat_tax_band' => 'none',
            'activities' => [$this->activity('pausal', 60, 600000.0)],
            'donations' => 6000, 'mortgage_interest' => 80000, 'mortgage_months' => 9,
            'pension_contrib' => 30000, 'life_insurance' => 30000, 'disability_12_months' => 4,
            'children' => [$this->child('Ema', '2024-05-10', 1)],
            'spouse_claim' => [
                'first_name' => 'Jana', 'last_name' => 'Vzorová', 'birth_date' => '1990-04-01',
                'eligible_months' => 12, 'ztpp' => false, 'own_income' => 20000,
                'income_proved' => true, 'shared_household_proved' => true, 'child_under_three_proved' => true,
            ],
        ]);
        $this->saveInputs($year, []);

        [$v, , $built] = $this->xml($year);

        self::assertSame('6000', $v('VetaS', 'kc_op15_8'));
        self::assertSame('80000', $v('VetaS', 'kc_op28_5'));
        self::assertSame('9', $v('VetaS', 'm_uroky'));
        self::assertSame('30000', $v('VetaS', 'kc_op15_12'));
        self::assertSame('18000', $v('VetaS', 'kc_op15_13'));
        self::assertSame('134000', $v('VetaS', 'kc_odcelk'));
        self::assertSame('106000', $v('VetaS', 'kc_zdzaokr'));
        self::assertSame('15900', $v('VetaS', 'da_dan16'));
        self::assertSame('24840', $v('VetaD', 'kc_op15_1c'));
        self::assertSame('12', $v('VetaD', 'm_vyzmanzl'));
        self::assertSame('840', $v('VetaD', 'kc_op15_1d'));
        self::assertSame('4', $v('VetaD', 'm_cinvduch'));
        self::assertSame('56520', $v('VetaD', 'uhrn_slevy35ba'));
        self::assertSame('0', $v('VetaD', 'da_slevy35ba'));
        self::assertSame('15204', $v('VetaD', 'kc_dazvyhod'));
        self::assertSame('0', $v('VetaD', 'kc_slevy35c'));
        self::assertSame('15204', $v('VetaD', 'kc_danbonus'));
        self::assertSame('15204', $v('VetaD', 'kc_db_po_odpd'));
        self::assertSame('-15204', $v('VetaD', 'kc_zbyvpred'));
        self::assertSame('passed', $built['xsd_status'], implode(' | ', $built['warnings']));
        self::assertSame([], $built['business_errors']);
    }

    /**
     * Příklad 5 — 2026, bonus jen při příjmu § 6 + § 7 aspoň 6× minimální mzdy (134 400).
     * § 7: 130 000 paušál 60 % → ř. 42 = 52 000, daň 7 800 < sleva 30 840 → ř. 71 = 0;
     * dítě 15 204 by bylo celé bonusem, ale příjem 130 000 < 134 400 → bonus 0.
     */
    public function testChildBonusNeedsMinimumIncome2026(): void
    {
        $year = 2026;
        $this->cashDoc('in', 'sale', 130000.0, [], null, $year . '-02-10');
        $this->finalClosing($year);
        $this->profiles->upsert($this->supplierId, $year, [
            'activity_rate' => 60, 'use_actual_expenses' => false, 'flat_tax_band' => 'none',
            'activities' => [$this->activity('pausal', 60, 130000.0)],
            'children' => [$this->child('Adam', '2016-02-01', 1)],
        ]);
        $this->saveInputs($year, []);

        $return = $this->returns->getReturn($this->supplierId, $year, 'fo', $this->userId);
        self::assertSame(0.0, (float) $return['computed']['summary']['child_bonus']);
        self::assertSame(0.0, (float) $return['computed']['balance_due']);
        self::assertNotEmpty(array_filter(
            $return['warnings'],
            static fn (string $w): bool => str_contains($w, '134 400'),
        ));
    }

    /**
     * Přehledy OSVČ pro rok 2025 z dílčího základu § 7 (ř. 113): 600 000 − 60 % = 240 000.
     *   sociální: 55 % × 240 000 = 132 000 < minimum hlavní SVČ 195 540 → VZ 195 540
     *   zdravotní: 50 % × 240 000 = 120 000 < minimum 279 342 → VZ 279 342
     */
    public function testInsuranceSummaryUsesMinimumBases2025(): void
    {
        $year = 2025;
        $this->cashDoc('in', 'sale', 600000.0, [], null, $year . '-02-10');
        $this->finalClosing($year);
        $this->profiles->upsert($this->supplierId, $year, [
            'activity_rate' => 60, 'use_actual_expenses' => false, 'flat_tax_band' => 'none',
            'activities' => [$this->activity('pausal', 60, 600000.0)],
        ]);

        $summary = $this->container->get(InsuranceSummaryService::class)->build($this->supplierId, $year);
        $flat = json_encode($summary, JSON_UNESCAPED_UNICODE) ?: '';

        self::assertStringContainsString('240000', $flat);
        self::assertStringContainsString('195540', $flat);
        self::assertStringContainsString('279342', $flat);
    }

    /**
     * Příklad 6 — 2025, sleva na manžela, dítě do 3 let uplatňuje druhý rodič. Dítě patří
     * do tabulky č. 2 s nulovými měsíci (pokyny k tab. č. 2); podání nesmí hlásit neúplné
     * dítě ani chybějící dítě do 3 let a předfinalizační kontrola dětí projde.
     *   § 7: 600 000 − 60 % = 240 000; ř. 57 = 36 000; ř. 70 = 30 840 + 24 840 = 55 680 → ř. 71 = 0
     */
    public function testSpouseCreditWithUnclaimedChildUnderThree2025(): void
    {
        $year = 2025;
        $this->cashDoc('in', 'sale', 600000.0, [], null, $year . '-02-10');
        $this->finalClosing($year);
        $child = $this->child('Ema', '2024-05-10', 1);
        $child['months'] = [];
        $child['other_parent_not_claimed_proved'] = false;
        $this->profiles->upsert($this->supplierId, $year, [
            'activity_rate' => 60, 'use_actual_expenses' => false, 'flat_tax_band' => 'none',
            'activities' => [$this->activity('pausal', 60, 600000.0)],
            'children' => [$child],
            'spouse_claim' => [
                'first_name' => 'Jana', 'last_name' => 'Vzorová', 'birth_date' => '1990-04-01',
                'eligible_months' => 12, 'ztpp' => false, 'own_income' => 0,
                'income_proved' => true, 'shared_household_proved' => true, 'child_under_three_proved' => true,
            ],
        ]);
        $this->saveInputs($year, []);

        [$v, $xml, $built] = $this->xml($year);
        self::assertSame('55680', $v('VetaD', 'uhrn_slevy35ba'));
        self::assertSame('0', $v('VetaD', 'da_slevy35ba'));
        self::assertSame('0', $v('VetaA', 'vyzdite_pocmes'));
        // ř. 72, 73 a 76 výslovně nulou — zkušební EPO je u vyplněné tabulky dětí jinak odmítá.
        self::assertSame('0', $v('VetaD', 'kc_dazvyhod'));
        self::assertSame('0', $v('VetaD', 'kc_slevy35c'));
        self::assertSame('0', $v('VetaD', 'kc_danbonus'));
        self::assertStringContainsString('<VetaA', $xml);
        self::assertSame([], $built['business_errors']);

        $checks = array_column(
            $this->returns->getReturn($this->supplierId, $year, 'fo', $this->userId)['prefinalize_check']['checks'],
            null,
            'key',
        );
        self::assertTrue($checks['dpfo_children']['ok']);
        self::assertTrue($checks['dpfo_spouse']['ok']);
    }

    /**
     * Předfinalizační kontrola musí každý nález podkladů ukázat jednou, s počtem a se zdroji
     * (odkaz do peněžního deníku), ne jako řádek za každý pohyb; nedokončená uzávěrka je
     * jediný řádek. Bez uloženého daňového profilu roku upozorní, že výpočet použil výchozí
     * paušál (jinak by OSVČ se skutečnými výdaji dostala daň z paušálu bez varování).
     */
    public function testPrefinalizeGroupsSourceIssuesAndFlagsMissingProfile(): void
    {
        $year = 2025;
        $statement = $this->statement($this->supplierId, $this->accountA);
        $first = $this->bankTx($statement, 12000.0, ['posted_at' => $year . '-03-01']);
        $this->bankTx($statement, 8000.0, ['posted_at' => $year . '-04-01']);

        $checks = $this->returns->getReturn($this->supplierId, $year, 'fo', $this->userId)['prefinalize_check']['checks'];
        $byKey = [];
        foreach ($checks as $check) {
            $byKey[$check['key']][] = $check;
        }

        self::assertCount(1, $byKey['cash_journal'] ?? [], 'Nezařazené pohyby mají jeden řádek kontroly.');
        self::assertSame(2, $byKey['cash_journal'][0]['value']['count']);
        self::assertSame('bank', $byKey['cash_journal'][0]['value']['sources'][0]['source_type']);
        self::assertContains($first, array_column($byKey['cash_journal'][0]['value']['sources'], 'source_id'));
        self::assertCount(1, $byKey['tax_evidence_closing'] ?? [], 'Nedokončená uzávěrka je jeden řádek.');
        self::assertFalse($byKey['dpfo_expense_mode'][0]['ok'] ?? true, 'Chybí uložený profil roku.');

        $this->profiles->upsert($this->supplierId, $year, ['activity_rate' => 60, 'use_actual_expenses' => true, 'flat_tax_band' => 'none']);
        $after = array_column($this->returns->getReturn($this->supplierId, $year, 'fo', $this->userId)['prefinalize_check']['checks'], null, 'key');
        self::assertTrue($after['dpfo_expense_mode']['ok']);
    }

    /**
     * Kombinace paušálu a skutečných výdajů mezi činnostmi § 7 není přípustná (§ 7 odst. 7
     * ZDP): uložení profilu ji odmítne s hláškou, starší uložený stav ukáže předfinalizační
     * kontrola (s akcí do profilu) a chyba podání.
     */
    public function testMixedSection7ExpenseModesAreBlocked(): void
    {
        $year = 2025;
        $mixed = [$this->activity('actual', 60, 100000.0, 40000.0), $this->activity('pausal', 60, 50000.0)];
        try {
            $this->profiles->upsert($this->supplierId, $year, ['activity_rate' => 60, 'use_actual_expenses' => true, 'activities' => $mixed]);
            self::fail('Smíšené výdaje § 7 se nesmí uložit.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('§ 7 odst. 7', $e->getMessage());
        }

        // Starší stav uložený před zavedením validace.
        $this->profiles->upsert($this->supplierId, $year, ['activity_rate' => 60, 'use_actual_expenses' => true, 'activities' => [$mixed[0]]]);
        $this->db->pdo()->prepare(
            "UPDATE tax_profile_activities SET expense_mode = 'pausal' WHERE supplier_id = ? AND year = ?"
        )->execute([$this->supplierId, $year]);
        $this->db->pdo()->prepare(
            "INSERT INTO tax_profile_activities (supplier_id, year, name, nace_code, expense_mode, expense_rate, income_amount, expense_amount, active_months, order_index)
             VALUES (?, ?, 'Druhá', '620000', 'actual', 60, 1000, 500, 12, 1)"
        )->execute([$this->supplierId, $year]);

        $checks = array_column($this->returns->getReturn($this->supplierId, $year, 'fo', $this->userId)['prefinalize_check']['checks'], null, 'key');
        self::assertFalse($checks['dpfo_expense_mode_mixed']['ok']);
        $built = $this->returns->previewXml($this->supplierId, $year, 'fo');
        self::assertNotEmpty(array_filter($built['business_errors'], static fn (string $e): bool => str_contains($e, '§ 7 odst. 7')));
    }

    /**
     * Příklad 7 — 2025, odečet ztráty § 34 s přílohou k ř. 44 (VetaM).
     *   evidence: ztráta 2022 30 000 (v roce 2023 uplatněno 10 000), ztráta 2023 40 000
     *   § 7: 600 000 − 60 % = 240 000 = ř. 41; ř. 44 = 50 000 → ř. 45 = 190 000
     *   příloha FIFO: 2022 | 30 000 | 10 000 | 20 000 | 0 ; 2023 | 40 000 | 0 | 30 000 | 10 000
     *   celkem sl. 4 = 50 000 = ř. 44, sl. 5 = 10 000 (VetaO.celk_sl4/celk_sl5)
     * Sloupce ověřené zkušebním EPO 8. 12. 2026: sl. 5 = sl. 2 − sl. 3 − sl. 4, ř. 44 = celkem sl. 4.
     */
    public function testLossCarryforwardAppendix2025(): void
    {
        $year = 2025;
        $this->cashDoc('in', 'sale', 600000.0, [], null, $year . '-02-10');
        $this->finalClosing($year);
        $this->profiles->upsert($this->supplierId, $year, [
            'activity_rate' => 60, 'use_actual_expenses' => false, 'flat_tax_band' => 'none',
            'activities' => [$this->activity('pausal', 60, 600000.0)],
        ]);
        $pdo = $this->db->pdo();
        $loss = $pdo->prepare("INSERT INTO tax_losses (supplier_id, taxpayer_type, origin_year, amount) VALUES (?, 'fo', ?, ?)");
        $loss->execute([$this->supplierId, 2022, 30000]);
        $loss2022 = (int) $pdo->lastInsertId();
        $loss->execute([$this->supplierId, 2023, 40000]);
        $pdo->prepare("INSERT INTO tax_loss_applications (supplier_id, taxpayer_type, loss_id, applied_year, amount) VALUES (?, 'fo', ?, 2023, 10000)")
            ->execute([$this->supplierId, $loss2022]);
        $this->saveInputs($year, ['loss_carryforward' => 50000]);

        [$v, $xml, $built] = $this->xml($year);

        self::assertSame('50000', $v('VetaS', 'kc_ztrata2') ?: $v('VetaO', 'kc_ztrata2'));
        self::assertSame('50000', $v('VetaO', 'celk_sl4'));
        self::assertSame('10000', $v('VetaO', 'celk_sl5'));
        $dom = new \DOMDocument();
        $dom->loadXML($xml);
        $rows = [];
        foreach ($dom->getElementsByTagName('VetaM') as $m) {
            $rows[] = [$m->getAttribute('prilztr_sl1'), $m->getAttribute('prilztr_sl2'), $m->getAttribute('prilztr_sl3'), $m->getAttribute('prilztr_sl4'), $m->getAttribute('prilztr_sl5')];
        }
        self::assertSame([['2022', '30000', '10000', '20000', '0'], ['2023', '40000', '0', '30000', '10000']], $rows);
        self::assertSame([], array_values(array_filter($built['warnings'], static fn (string $w): bool => str_contains($w, 'samostatnou přílohu'))));
    }

    /** Neplatný kód FÚ / cizí pracoviště u existující firmy hlásí předfinalizační kontrola. */
    public function testPrefinalizeFlagsInvalidTaxOffice(): void
    {
        $year = 2025;
        $key = fn (): array => array_column($this->returns->getReturn($this->supplierId, $year, 'fo', $this->userId)['prefinalize_check']['checks'], null, 'key');
        self::assertTrue($key()['tax_office_code']['ok']);

        $this->db->pdo()->prepare("UPDATE supplier SET workplace_code = '2301' WHERE id = ?")->execute([$this->supplierId]);
        self::assertFalse($key()['tax_office_code']['ok']);

        $this->db->pdo()->prepare("UPDATE supplier SET financial_office_code = '2000', workplace_code = NULL WHERE id = ?")->execute([$this->supplierId]);
        $check = $key()['tax_office_code'];
        self::assertFalse($check['ok']);
        self::assertSame('2000', $check['value']['office']);
    }

    // ── pomocníci ────────────────────────────────────────────────────────────

    private function finalClosing(int $year): void
    {
        $this->db->pdo()->prepare(
            "INSERT INTO tax_evidence_closings
                 (supplier_id, year, status, checklist, opening_balances, closing_balances, unsupported_cases)
             VALUES (?, ?, 'final', '{}', ?, ?, '[]')"
        )->execute([
            $this->supplierId,
            $year,
            json_encode(['fixed_assets' => 0, 'cash' => 0, 'bank' => 0, 'inventory' => 0, 'receivables' => 0, 'other_assets' => 0, 'liabilities' => 0, 'reserves' => 0]),
            json_encode(['fixed_assets' => 0, 'cash' => 0, 'bank' => 0, 'inventory' => 0, 'receivables' => 0, 'other_assets' => 0, 'liabilities' => 0, 'reserves' => 0]),
        ]);
    }

    /** @return array<string,mixed> */
    private function activity(string $mode, int $rate, float $income, float $expenses = 0.0): array
    {
        return [
            'name' => 'Vývoj software', 'nace_code' => '620000', 'expense_mode' => $mode,
            'expense_rate' => $rate, 'income' => $income, 'expenses' => $expenses, 'active_months' => 12,
        ];
    }

    /** @return array<string,mixed> */
    private function child(string $name, string $birthDate, int $order): array
    {
        return [
            'first_name' => $name, 'last_name' => 'Vzorový', 'birth_date' => $birthDate,
            'shared_household_proved' => true, 'other_parent_not_claimed_proved' => true,
            'months' => array_map(
                static fn (int $m): array => ['month' => $m, 'order' => $order, 'ztpp' => false, 'claimed' => true],
                range(1, 12),
            ),
        ];
    }

    /** @param array<string,mixed> $inputs */
    private function saveInputs(int $year, array $inputs): void
    {
        $row = $this->returns->getReturn($this->supplierId, $year, 'fo', $this->userId);
        $this->returns->saveInputs($this->supplierId, $year, 'fo', $inputs, (int) $row['return']['row_version'], $this->userId);
    }

    /**
     * @return array{0:\Closure(string,string):string,1:string,2:array<string,mixed>}
     */
    private function xml(int $year): array
    {
        $built = $this->returns->previewXml($this->supplierId, $year, 'fo');
        $xml = (string) $built['xml'];
        $dom = new \DOMDocument();
        $dom->loadXML($xml);
        $value = static function (string $veta, string $attr) use ($dom): string {
            $node = $dom->getElementsByTagName($veta)->item(0);
            return $node instanceof \DOMElement ? $node->getAttribute($attr) : '';
        };
        $schema = (new XmlSchemaValidator())->validate($xml, 'dpfdp7');
        self::assertSame('passed', $schema['status'], implode(' | ', $schema['errors']));

        return [$value, $xml, $built];
    }
}
