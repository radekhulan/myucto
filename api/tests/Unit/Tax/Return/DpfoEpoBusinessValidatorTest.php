<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Return;

use MyInvoice\Service\Tax\Return\DpfoEpoBusinessValidator;
use MyInvoice\Service\Tax\Return\DpfoReturnCalculator;
use MyInvoice\Service\Tax\TaxConstants;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DpfoEpoBusinessValidatorTest extends TestCase
{
    #[DataProvider('matchingAmounts')]
    public function testMatchesSourceAmountsBeforeRoundingFormLines(
        int $activityCount,
        float $income,
        float $expenses,
        float $formIncome,
        float $formExpenses,
    ): void {
        $data = self::sourceData($activityCount, $income, $expenses);
        $result = (new DpfoReturnCalculator())->compute($data, [], [], TaxConstants::forYear(2026));

        self::assertSame($formIncome, $result['s7']['income']);
        self::assertSame($formExpenses, $result['s7']['expenses']);
        self::assertSame([], (new DpfoEpoBusinessValidator())->validate($result, $data));
    }

    public static function matchingAmounts(): iterable
    {
        yield 'jedna činnost' => [1, 1000.49, 800.49, 1000.0, 800.0];
        yield 'součet zaokrouhlených řádků se liší od zaokrouhleného úhrnu' => [2, 2000.98, 1600.98, 2000.0, 1600.0];
    }

    public function testDetectsSourceDifferencesEvenWhenWholeCrownValuesMatch(): void
    {
        $data = self::sourceData(1, 1000.0, 800.0);
        $result = (new DpfoReturnCalculator())->compute($data, [], [], TaxConstants::forYear(2026));

        self::assertSame([
            'DPFO: příjmy přiřazené činnostem §7 nesouhlasí s peněžním deníkem.',
            'DPFO: skutečné výdaje přiřazené činnostem §7 nesouhlasí s peněžním deníkem.',
        ], (new DpfoEpoBusinessValidator())->validate($result, $data));
    }

    /**
     * Sleva na manžela/manželku (§ 35ba odst. 1 písm. b), § 35bb) předpokládá dítě do 3 let
     * v tabulce č. 2. Zkušební EPO 8. 12. 2026 bez něj hlásí kritickou chybu „není splněna
     * podmínka … nejsou vyplněny údaje pro vyživované dítě mladší nebo dovršivší 3 let".
     */
    public function testSpouseCreditRequiresChildUnderThreeInChildrenTable(): void
    {
        $data = self::sourceData(1, 1000.0, 800.0) + ['year' => 2025];
        $data['activities'][0]['income'] = 1000.0;
        $data['activities'][0]['expenses'] = 800.0;
        $spouse = [
            'first_name' => 'Jana', 'last_name' => 'Testová', 'birth_date' => '1990-01-01',
            'eligible_months' => 12, 'income_proved' => true, 'shared_household_proved' => true,
            'child_under_three_proved' => true,
        ];
        $error = 'DPFO: sleva na manžela/manželku vyžaduje v tabulce dětí vyživované dítě, které v roce nebylo starší 3 let — doplňte ho v daňovém profilu (Děti) i bez uplatněného zvýhodnění.';

        $withoutChild = (new DpfoReturnCalculator())->compute($data, [], ['spouse_claim' => $spouse], TaxConstants::forYear(2025));
        self::assertContains($error, (new DpfoEpoBusinessValidator())->validate($withoutChild, $data));

        $olderChild = ['first_name' => 'Petr', 'last_name' => 'Testový', 'birth_date' => '2015-01-01', 'months' => [['month' => 1, 'claimed' => false, 'order' => 1]]];
        $withOlder = (new DpfoReturnCalculator())->compute($data, [], ['spouse_claim' => $spouse, 'children' => [$olderChild]], TaxConstants::forYear(2025));
        self::assertContains($error, (new DpfoEpoBusinessValidator())->validate($withOlder, $data));

        $youngChild = ['first_name' => 'Ema', 'last_name' => 'Testová', 'birth_date' => '2022-06-01', 'months' => [['month' => 1, 'claimed' => false, 'order' => 1]]];
        $withYoung = (new DpfoReturnCalculator())->compute($data, [], ['spouse_claim' => $spouse, 'children' => [$youngChild]], TaxConstants::forYear(2025));
        self::assertNotContains($error, (new DpfoEpoBusinessValidator())->validate($withYoung, $data));
    }

    /**
     * Pokyny k tab. č. 2: do tabulky patří i dítě, na které se zvýhodnění neuplatňuje
     * (počty měsíců nulové). Daňový profil takové dítě ukládá bez měsíců; validátor ho
     * nesmí hlásit jako neúplné, jinak nejde splnit podmínku slevy na manžela/ku.
     */
    public function testChildWithoutClaimedMonthsIsNotIncomplete(): void
    {
        $data = self::sourceData(1, 1000.0, 800.0) + ['year' => 2025];
        $data['activities'][0]['income'] = 1000.0;
        $data['activities'][0]['expenses'] = 800.0;
        $child = ['first_name' => 'Ema', 'last_name' => 'Testová', 'birth_date' => '2023-02-01', 'months' => []];
        $result = (new DpfoReturnCalculator())->compute($data, [], ['children' => [$child]], TaxConstants::forYear(2025));

        self::assertNotContains(
            'DPFO: neúplné identifikační údaje dítěte.',
            (new DpfoEpoBusinessValidator())->validate($result, $data),
        );
    }

    private static function sourceData(int $activityCount, float $income, float $expenses): array
    {
        return [
            's7_income' => $income,
            's7_expenses' => $expenses,
            'expense_mode' => 'actual',
            'accounting_mode' => 'tax_evidence',
            'closing' => ['status' => 'final'],
            'activities' => array_fill(0, $activityCount, [
                'nace_code' => '62020',
                'expense_mode' => 'actual',
                'expense_rate' => 0,
                'income' => 1000.49,
                'expenses' => 800.49,
            ]),
        ];
    }
}
