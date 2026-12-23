<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Return;

use MyInvoice\Service\Tax\TaxConstants;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Konstanty DPPO se berou z roku prvního dne období ({@see \MyInvoice\Service\Tax\Return\TaxPeriodShape::constantsYear()}).
 * U těchto hodnot zákon rozhoduje jinak a první den stačí jen proto, že jsou ve všech letech stejné. Až se hodnota změní,
 * neupravuj jen test: podle přechodného ustanovení novely je potřeba určit, který rok pro ni platí.
 */
final class TaxPeriodConstantsGuardTest extends TestCase
{
    /** @return array<string,array{0:string,1:string}> */
    public static function keys(): array
    {
        $loss = 'pravidla ztráty se volí podle konce období, za které ztráta vznikla (čl. III zák. č. 299/2020 Sb.)';
        $credit = 'sleva se počítá částkou platnou k poslednímu dni období (§ 35 odst. 3 ZDP)';
        return [
            'lhůta ztráty vpřed' => ['tax_loss_carry_years', $loss],
            'lhůta ztráty zpět' => ['tax_loss_carryback_years', $loss],
            'limit ztráty zpět' => ['tax_loss_carryback_limit', $loss],
            'sleva § 35' => ['disabled_employee_credit', $credit],
            'sleva § 35, těžší postižení' => ['disabled_employee_credit_severe', $credit],
        ];
    }

    #[DataProvider('keys')]
    public function testValueIsTheSameInAllYears(string $key, string $rule): void
    {
        $values = [];
        foreach (TaxConstants::availableYears() as $year) {
            $constants = TaxConstants::forYear($year);
            self::assertArrayHasKey($key, $constants, (string) $year);
            $values[$year] = (float) $constants[$key];
        }
        self::assertGreaterThan(1, count($values));
        self::assertCount(1, array_unique($values), $key . ' se mezi roky liší, rok prvního dne už nemusí platit: ' . $rule . '. ' . json_encode($values));
    }
}
