<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Return;

use MyInvoice\Service\Tax\Return\DpfoReturnCalculator;
use MyInvoice\Service\Tax\Return\DpfoXmlBuilder;
use MyInvoice\Service\Tax\TaxConstants;
use PHPUnit\Framework\TestCase;

/**
 * VetaB (příznaky vložených příloh) a VetaN (žádost o vrácení přeplatku) — obě věty
 * chyběly úplně, viz private/DANE-PLAN.md §4/§7 nález 1 a 2.
 */
final class DpfoXmlBuilderVetaBAndNTest extends TestCase
{
    private function sampleSupplier(): array
    {
        return [
            'id' => 1,
            'company_name' => 'Jan Novák',
            'street' => 'Krátká 12/3',
            'city' => 'Praha',
            'zip' => '110 00',
            'country_iso2' => 'CZ',
            'ic' => '87654321',
            'dic' => 'CZ7801011234',
            'taxpayer_type' => 'fo',
            'financial_office_code' => '451',
            'cz_nace_code' => '62020',
        ];
    }

    /** @param array<string,mixed> $inputs */
    private function calc(array $data = [], array $inputs = ['tax_paid_advances' => 0], array $profile = []): array
    {
        return (new DpfoReturnCalculator())->compute(
            ['s7_income' => 1000000, 's7_expenses' => 600000, 's7_base' => 400000, 'expense_mode' => 'pausal', 'expense_rate' => 60] + $data,
            $inputs,
            $profile,
            TaxConstants::forYear(2025)
        );
    }

    private function build(array $calc, array $meta = []): array
    {
        return (new DpfoXmlBuilder())->build($this->sampleSupplier(), 2025, $calc, $meta);
    }

    public function testNaturalPersonTitleIsExportedInIdentification(): void
    {
        $supplier = $this->sampleSupplier() + ['person_title' => ' Ing. '];
        $result = (new DpfoXmlBuilder())->build($supplier, 2025, $this->calc());
        $dom = new \DOMDocument();
        $dom->loadXML($result['xml']);
        $v = $dom->getElementsByTagName('VetaP')->item(0);
        self::assertSame('Ing.', $v?->getAttribute('titul'));
        self::assertSame('Jan', $v?->getAttribute('jmeno'));
    }

    // ── VetaB ────────────────────────────────────────────────────────────────

    public function testVetaBBuiltWithPriloha1WhenSection7Present(): void
    {
        $xml = $this->build($this->calc())['xml'];
        self::assertStringContainsString('<VetaB', $xml);
        self::assertStringContainsString('priloha1="1"', $xml);
        // Příloha 2 (§9/§10) se nikdy nestaví (VetaV chybí) — priloha2 se nesmí tvrdit.
        self::assertStringNotContainsString('priloha2=', $xml);
    }

    public function testVetaBPrecedesVetaTInSchemaOrder(): void
    {
        $xml = $this->build($this->calc())['xml'];
        $vetaBPos = strpos($xml, '<VetaB');
        $vetaTPos = strpos($xml, '<VetaT');
        self::assertNotFalse($vetaBPos);
        self::assertNotFalse($vetaTPos);
        self::assertLessThan($vetaTPos, $vetaBPos, 'VetaB musí předcházet VetaT v XSD sekvenci.');
    }

    public function testVetaBOmittedWhenNoSection7BaseIsComputed(): void
    {
        // Ruční calc bez fields['kc_zd7'] vůbec — simuluje stav mimo DpfoReturnCalculator.
        $calc = ['fields' => [], 's7' => ['income' => 0], 'family' => []];
        $result = $this->build($calc);
        self::assertStringNotContainsString('<VetaB', $result['xml']);
    }

    /**
     * Zkušební EPO 30. 8. 2026: jakmile VetaB existuje, EPO navíc hlídá potv_zam
     * (potvrzení od zaměstnavatele) u §6 příjmů — appka žádné e-přílohy nepřikládá,
     * takže flag nesmí tvrdit, že doklad je vložený; místo toho jen varujeme.
     */
    public function testWarnsAboutMissingEmployerConfirmationWhenSection6IncomePresent(): void
    {
        $result = $this->build($this->calc([], ['s6_employment' => ['income' => 350000, 'withholding' => 40000], 'tax_paid_advances' => 0]));
        self::assertStringNotContainsString('potv_zam=', $result['xml']);
        $matches = array_filter($result['warnings'], static fn (string $w): bool => str_contains($w, 'potvrzení od zaměstnavatele'));
        self::assertNotEmpty($matches, 'chybí varování o chybějícím potvrzení od zaměstnavatele (§6)');
    }

    public function testNoEmployerConfirmationWarningWithoutSection6Income(): void
    {
        $result = $this->build($this->calc());
        $matches = array_filter($result['warnings'], static fn (string $w): bool => str_contains($w, 'potvrzení od zaměstnavatele'));
        self::assertEmpty($matches);
    }

    // ── VetaN ────────────────────────────────────────────────────────────────

    private function overpaymentCalc(): array
    {
        // zálohy výrazně převyšují vypočtenou daň → balance_due záporné = přeplatek.
        return $this->calc([], ['tax_paid_advances' => 999999999]);
    }

    public function testVetaNBuiltWhenOverpaymentAndBankAccountAvailable(): void
    {
        $calc = $this->overpaymentCalc();
        $calc['bank_account'] = ['account_number' => '19-2000145399', 'bank_code' => '0800', 'bank_name' => 'Testovací banka', 'iban' => null];
        $result = $this->build($calc);

        self::assertStringContainsString('<VetaN', $result['xml']);
        self::assertStringContainsString('zp_vrac="U"', $result['xml']);
        self::assertStringContainsString('zvp_pbu="19"', $result['xml']);
        self::assertStringContainsString('zvp_c_komds="2000145399"', $result['xml']);
        self::assertStringContainsString('zvp_k_bank="0800"', $result['xml']);
        self::assertStringContainsString('zvp_naz_bank="Testovací banka"', $result['xml']);
        self::assertMatchesRegularExpression('/kc_preplatek="\d+"/', $result['xml']);
    }

    public function testVetaNOmittedWithoutOverpayment(): void
    {
        $calc = $this->calc();
        $calc['bank_account'] = ['account_number' => '2000145399', 'bank_code' => '0100', 'bank_name' => 'Testovací banka', 'iban' => null];
        $result = $this->build($calc);
        self::assertStringNotContainsString('<VetaN ', $result['xml']);
    }

    public function testVetaNOmittedAndWarnsWhenOverpaymentButNoBankAccount(): void
    {
        $calc = $this->overpaymentCalc();
        $calc['bank_account'] = null;
        $result = $this->build($calc);

        self::assertStringNotContainsString('<VetaN ', $result['xml']);
        $matches = array_filter($result['warnings'], static fn (string $w): bool => str_contains($w, 'bankovní účet'));
        self::assertNotEmpty($matches, 'chybí varování o chybějícím bankovním účtu pro vrácení přeplatku');
    }

    public function testVetaNFollowsVetaUWhenClosingPresent(): void
    {
        $calc = (new DpfoReturnCalculator())->compute(
            [
                'activities' => [
                    ['name' => 'Řemeslo', 'nace_code' => '43320', 'income' => 300000, 'expenses' => 100000, 'expense_mode' => 'actual', 'expense_rate' => 0, 'active_months' => 12],
                ],
                's7_income' => 300000,
                's7_expenses' => 100000,
                'expense_mode' => 'actual',
                'expense_rate' => 0,
                'accounting_mode' => 'tax_evidence',
                'closing' => [
                    'status' => 'final',
                    'opening_balances' => ['fixed_assets' => 100000],
                    'closing_balances' => ['fixed_assets' => 80000, 'depreciation' => 20000],
                ],
            ],
            ['tax_paid_advances' => 999999999],
            [],
            TaxConstants::forYear(2025),
        );
        $calc['bank_account'] = ['account_number' => '2000145399', 'bank_code' => '0100', 'bank_name' => 'Testovací banka', 'iban' => null];
        $xml = $this->build($calc)['xml'];

        $vetaUPos = strpos($xml, '<VetaU ');
        $vetaNPos = strpos($xml, '<VetaN ');
        self::assertNotFalse($vetaUPos);
        self::assertNotFalse($vetaNPos);
        self::assertGreaterThan($vetaUPos, $vetaNPos, 'VetaN musí následovat za VetaU v XSD sekvenci.');
    }

    /**
     * Nulová sleva se do podání neposílá vůbec.
     *
     * Zkušební EPO 31. 8. 2026 hlásilo u nulové slevy na manžela („0 = 0 měsíců
     * × 2 070"), že ř.65a neodpovídá vzorci. Po vynechání atributů výtka zmizela,
     * spolu s ř.72. Úřad nulu nečte jako „nic", ale jako vyplněný údaj, který
     * musí projít kontrolou.
     */
    public function testZeroCreditsAreOmittedNotSentAsZero(): void
    {
        $xml = $this->build($this->calc())['xml'];

        self::assertStringNotContainsString('kc_op15_1c=', $xml);
        self::assertStringNotContainsString('m_manz=', $xml);
        self::assertStringNotContainsString('kc_manztpp=', $xml);
        self::assertStringNotContainsString('m_vyzmanzl=', $xml);
        self::assertStringNotContainsString('kc_danbonus=', $xml);
        // Součtové a daňové řádky se naopak plní i nulou — stojí na nich křížové kontroly.
        self::assertStringContainsString('uhrn_slevy35ba=', $xml);
    }

    public function testNonZeroSpouseCreditIsStillSent(): void
    {
        $calc = $this->calc(profile: ['spouse_claim' => ['eligible_months' => 12]]);
        $xml = $this->build($calc)['xml'];

        // ř. 65a: částka kc_op15_1c, počet měsíců m_vyzmanzl. m_manz patří ř. 65b (ZTP/P)
        // — zkušební EPO 8. 12. 2026 bisekcí: s m_manz u slevy bez ZTP/P hlásí „ř.65a
        // má být počet měsíců × 2070" i „ř.65b má být počet měsíců × 4140".
        self::assertStringContainsString('m_vyzmanzl="12"', $xml);
        self::assertStringContainsString('kc_op15_1c="24840"', $xml);
        self::assertStringNotContainsString('m_manz=', $xml);
        self::assertStringNotContainsString('kc_manztpp=', $xml);
    }

    /** ř. 65b: manžel/ka se ZTP/P — celá dvojnásobná sleva a měsíce jdou do ř. 65b, ř. 65a zůstává prázdný. */
    public function testZtppSpouseCreditGoesToLine65b(): void
    {
        $calc = $this->calc(profile: ['spouse_claim' => ['eligible_months' => 12, 'ztpp' => true]]);
        $xml = $this->build($calc)['xml'];

        self::assertStringContainsString('m_manz="12"', $xml);
        self::assertStringContainsString('kc_manztpp="49680"', $xml);
        self::assertStringNotContainsString('kc_op15_1c=', $xml);
        self::assertStringNotContainsString('m_vyzmanzl=', $xml);
        self::assertStringContainsString('uhrn_slevy35ba="80520"', $xml);
    }

    /**
     * ř. 76 (kc_danbonus) — při nároku na zvýhodnění (kc_dazvyhod > 0) musí jít i nulový
     * bonus výslovně. Zkušební EPO 8. 12. 2026: bez atributu „ř.76 neodpovídá výpočtu (0)".
     */
    public function testZeroChildBonusIsSentWhenChildCreditIsClaimed(): void
    {
        $months = array_map(static fn (int $m): array => ['month' => $m, 'claimed' => true, 'order' => 1, 'ztpp' => false], range(1, 12));
        $calc = $this->calc(profile: ['children' => [[
            'first_name' => 'Ema', 'last_name' => 'Testová', 'birth_date' => '2020-01-01', 'months' => $months,
        ]]]);
        self::assertSame(0.0, (float) $calc['fields']['kc_danbonus'], 'Předpoklad: daň pokryje celé zvýhodnění.');
        $xml = $this->build($calc)['xml'];

        self::assertStringContainsString('kc_dazvyhod="15204"', $xml);
        self::assertStringContainsString('kc_danbonus="0"', $xml);
    }

    /** Zveřejněná struktura EPO DPFDP7 přijímá jen roky 2024 a 2025. */
    /** @param array<string,mixed> $data */
    private function actualCalc(array $data): array
    {
        return (new DpfoReturnCalculator())->compute(
            $data + ['expense_mode' => 'actual', 'expense_rate' => 0, 'accounting_mode' => 'tax_evidence'],
            ['tax_paid_advances' => 0],
            [],
            TaxConstants::forYear(2025),
        );
    }

    /** ř. 57/58 jdou do XML s haléři (XSD: 2 desetinná místa), ř. 60 v celých korunách. */
    public function testLine57And58AreSentWithHalere(): void
    {
        $xml = $this->build($this->actualCalc(['s7_income' => 2445000, 's7_expenses' => 0, 's7_base' => 2445000]))['xml'];

        self::assertStringContainsString('da_dan16="428265.84"', $xml);
        self::assertStringContainsString('da_slezap="428265.84"', $xml);
        self::assertStringContainsString('da_celod13="428266"', $xml);
    }

    /**
     * 2. oddíl části B Přílohy č. 1 (pr_prij7/pr_vyd7, celk_pr_*, částky ve Vetac) se
     * vyplňuje jen při výdajích procentem z příjmů. Zkušební EPO 8. 12. 2026 u skutečných
     * výdajů hlásí čtyři kritické chyby „má být vyplněna pouze v případě, že poplatník
     * uplatňuje výdaje procentem z příjmů". Kód NACE vedlejší činnosti (Vetac.c_nace_dal)
     * zůstává.
     */
    public function testActualExpensesDoNotFillFlatRateTable(): void
    {
        $activities = [
            ['income' => 2400000, 'expenses' => 500000, 'expense_mode' => 'actual', 'expense_rate' => 60, 'nace_code' => '620000', 'active_months' => 12],
            ['income' => 300000, 'expenses' => 120000, 'expense_mode' => 'actual', 'expense_rate' => 60, 'nace_code' => '741000', 'active_months' => 12],
        ];
        $xml = $this->build($this->actualCalc(['activities' => $activities]))['xml'];

        self::assertStringContainsString('vyd7proc="N"', $xml);
        self::assertStringContainsString('kc_prij7="2700000"', $xml);
        self::assertStringContainsString('kc_vyd7="620000"', $xml);
        self::assertStringNotContainsString('pr_prij7=', $xml);
        self::assertStringNotContainsString('pr_vyd7=', $xml);
        self::assertStringNotContainsString('celk_pr_prij7=', $xml);
        self::assertStringNotContainsString('celk_pr_vyd7=', $xml);
        self::assertStringNotContainsString('prijmy7=', $xml);
        self::assertStringNotContainsString('sazba_dal=', $xml);
        self::assertStringContainsString('<Vetac c_nace_dal="741000"/>', $xml);
    }

    /** ř. 47 — m_uroky jde do VetaS jen spolu s nenulovými úroky. */
    public function testMortgageMonthsGoToVetaSOnlyWithInterest(): void
    {
        $with = $this->build($this->calc(profile: ['mortgage_interest' => 90000, 'mortgage_months' => 12]))['xml'];
        self::assertMatchesRegularExpression('/<VetaS [^>]*m_uroky="12"/', $with);

        $without = $this->build($this->calc())['xml'];
        self::assertStringNotContainsString('m_uroky=', $without);
    }

    /**
     * Dítě v tabulce č. 2 bez uplatněného zvýhodnění (např. kvůli slevě na manžela/ku):
     * ř. 72, 73 a 76 musí jít výslovně jako nula. Zkušební EPO 8. 12. 2026 jinak hlásí
     * „ř.72 neodpovídá výpočtu (0)", po doplnění ř. 72 totéž u ř. 73 a 76.
     */
    public function testChildTableWithoutCreditSendsZeroCreditLines(): void
    {
        $calc = $this->calc(profile: ['children' => [[
            'first_name' => 'Ema', 'last_name' => 'Testová', 'birth_date' => '2024-05-10', 'months' => [],
        ]]]);
        $xml = $this->build($calc)['xml'];

        self::assertStringContainsString('vyzdite_pocmes="0"', $xml);
        self::assertStringContainsString('kc_dazvyhod="0"', $xml);
        self::assertStringContainsString('kc_slevy35c="0"', $xml);
        self::assertStringContainsString('kc_danbonus="0"', $xml);
    }

    /**
     * Kód FÚ a územního pracoviště v Nastavení firmy se ověřuje proti číselníku EPO.
     * Zkušební EPO 8. 12. 2026 u pracoviště jiného úřadu hlásí „Cílové číslo územního
     * pracoviště nepatří finančnímu úřadu"; kód úřadu ve formátu REGZEL (2000 místo 451)
     * by podání neprošlo vůbec.
     */
    public function testWarnsAboutInvalidTaxOfficeOrForeignWorkplace(): void
    {
        $builder = new DpfoXmlBuilder();
        $foreignWorkplace = $builder->build(['workplace_code' => '2301'] + $this->sampleSupplier(), 2025, $this->calc())['warnings'];
        self::assertNotEmpty(array_filter($foreignWorkplace, static fn (string $w): bool => str_contains($w, 'pracoviště 2301')));

        $regzelCode = $builder->build(['financial_office_code' => '2000'] + $this->sampleSupplier(), 2025, $this->calc())['warnings'];
        self::assertNotEmpty(array_filter($regzelCode, static fn (string $w): bool => str_contains($w, 'úřadu 2000')));

        $valid = $builder->build(['workplace_code' => '2001'] + $this->sampleSupplier(), 2025, $this->calc())['warnings'];
        self::assertSame([], array_values(array_filter($valid, static fn (string $w): bool => str_contains($w, 'číselníku EPO'))));
    }

    /**
     * FO s účetnictvím: ř. 101 a 102 Přílohy č. 1 se nevyplňují, ř. 104 nese výsledek
     * hospodaření. Zkušební EPO 8. 12. 2026: „vede-li poplatník účetnictví, ř.101 (ř.102)
     * se nevyplňuje".
     */
    public function testDoubleEntryOmitsLines101And102(): void
    {
        $xml = $this->build($this->actualCalc([
            's7_income' => 1500000, 's7_expenses' => 900000, 's7_base' => 600000, 'accounting_mode' => 'double_entry',
        ]))['xml'];

        self::assertStringContainsString('uc_soust="2"', $xml);
        self::assertStringNotContainsString('kc_prij7=', $xml);
        self::assertStringNotContainsString('kc_vyd7=', $xml);
        self::assertStringContainsString('kc_hosp_rozd="600000"', $xml);
        self::assertStringContainsString('kc_zd7p="600000"', $xml);
    }

    public function testWarnsWhenEpoStructureDoesNotAcceptYear(): void
    {
        $supported = (new DpfoXmlBuilder())->build($this->sampleSupplier(), 2025, $this->calc());
        self::assertSame([], array_values(array_filter($supported['warnings'], static fn (string $w): bool => str_contains($w, 'struktura EPO'))));

        $future = (new DpfoXmlBuilder())->build($this->sampleSupplier(), 2026, $this->calc());
        self::assertCount(1, array_filter($future['warnings'], static fn (string $w): bool => str_contains($w, 'struktura EPO pro DPFO')));
        self::assertCount(1, array_filter($future['warnings'], static fn (string $w): bool => str_contains($w, 'zatím odmítne')));

        $past = (new DpfoXmlBuilder())->build($this->sampleSupplier(), 2021, $this->calc());
        $pastWarnings = array_values(array_filter($past['warnings'], static fn (string $w): bool => str_contains($w, 'struktura EPO pro DPFO')));
        self::assertCount(1, $pastWarnings);
        self::assertStringContainsString('starším vzoru', $pastWarnings[0]);
        self::assertStringNotContainsString('zatím', $pastWarnings[0]);
    }
}
