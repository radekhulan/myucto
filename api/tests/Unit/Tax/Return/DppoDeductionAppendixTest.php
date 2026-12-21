<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Return;

use MyInvoice\Service\Tax\Return\DppoDeductionAppendix;
use MyInvoice\Service\Tax\Return\TaxReturnException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DppoDeductionAppendixTest extends TestCase
{
    /** § 34 odst. 4 ZDP a čl. VII bod 7 zákona č. 360/2025 Sb. */
    #[DataProvider('deadlines')]
    public function testDeadlineCountsTaxPeriodsAfterTheOrigin(array $row, string $start, array $periods, ?string $expected): void
    {
        $data = DppoDeductionAppendix::inputs(['rnd_periods' => [$row]]);
        $issues = DppoDeductionAppendix::expired($data, $start, $periods);
        if ($expected === null) {
            self::assertSame([], $issues);
            return;
        }
        self::assertCount(1, $issues);
        self::assertStringContainsString($expected, $issues[0]);
    }

    public static function deadlines(): iterable
    {
        $row = static fn(string $from, string $to, int $applied, int $total = 10): array =>
            ['starts_on' => $from, 'ends_on' => $to, 'entitlement' => $total, 'applied' => $applied];
        $years = static fn(int $from, int $to): array => array_map(
            static fn(int $year): array => ['starts_on' => "$year-01-01", 'ends_on' => "$year-12-31"], range($from, $to));

        yield 'starý nárok ve 3. období beze zbytku' => [$row('2023-01-01', '2023-12-31', 10), '2026-01-01', $years(2024, 2026), null];
        yield 'starý nárok ve 3. období se zbytkem' => [$row('2023-01-01', '2023-12-31', 5), '2026-01-01', $years(2024, 2026), 'Zbytek už nejde převést'];
        yield 'starý nárok ve 4. období' => [$row('2022-01-01', '2022-12-31', 10), '2026-01-01', [], 'toto je 4. období'];
        yield 'nový nárok v 5. období' => [$row('2026-01-01', '2026-12-31', 10), '2031-01-01', [], null];
        yield 'nový nárok v 6. období' => [$row('2026-01-01', '2026-12-31', 10), '2032-01-01', [], 'lhůta je 5 období'];
        yield 'nový nárok ve 4. období se zbytkem' => [$row('2026-01-01', '2026-12-31', 5), '2030-01-01', [], null];
        yield 'hospodářský rok začatý před 2026 má 3 období' => [$row('2025-07-01', '2026-06-30', 10), '2029-07-01', [], 'lhůta je 3 období'];
        yield 'hospodářský rok do třetího období' => [$row('2025-07-01', '2026-06-30', 10), '2028-07-01', [], null];
        yield 'zkrácené období se počítá jako celé' => [
            $row('2023-01-01', '2023-12-31', 10), '2026-07-01',
            [...$years(2024, 2025), ['starts_on' => '2026-01-01', 'ends_on' => '2026-06-30']], 'toto je 4. období',
        ];
        yield 'prodloužené období je jen jedno' => [
            $row('2021-01-01', '2021-12-31', 10), '2025-07-01',
            [['starts_on' => '2022-01-01', 'ends_on' => '2022-12-31'], ['starts_on' => '2023-01-01', 'ends_on' => '2024-06-30'],
                ['starts_on' => '2024-07-01', 'ends_on' => '2025-06-30']], 'toto je 4. období',
        ];
        yield 'prodloužené období nezkrátí lhůtu' => [
            $row('2022-01-01', '2022-12-31', 10), '2025-07-01',
            [['starts_on' => '2023-01-01', 'ends_on' => '2024-06-30'], ['starts_on' => '2024-07-01', 'ends_on' => '2025-06-30']], null,
        ];
        yield 'neznámý úsek 18 měsíců je aspoň jedno období' => [$row('2022-01-01', '2022-12-31', 10), '2025-07-01',
            [['starts_on' => '2024-07-01', 'ends_on' => '2025-06-30']], null];
        yield 'období vzniku' => [$row('2026-01-01', '2026-12-31', 5), '2026-01-01', $years(2024, 2026), null];
    }

    public function testExpiredRowWithoutClaimIsAccepted(): void
    {
        $data = DppoDeductionAppendix::inputs(['education_periods' => [['starts_on' => '2020-01-01', 'ends_on' => '2020-12-31',
            'entitlement' => 10, 'applied' => 0, 'remaining' => 0]]]);
        self::assertSame([], DppoDeductionAppendix::expired($data, '2026-01-01', []));
    }

    public function testTooManyPeriodsAndWrongSumHaveTheirOwnMessages(): void
    {
        $rows = array_map(static fn(int $year): array => ['starts_on' => "$year-01-01", 'ends_on' => "$year-12-31",
            'entitlement' => 10, 'applied' => 1], range(2021, 2025));
        $calc = ['deductions' => ['rnd_periods' => $rows], 'lines' => [['line' => 242, 'value' => 5]]];
        self::assertStringContainsString('nejvýše pro 4 období, vyplněno je 5', $this->tableError($calc, 'dppdp9', 2025));
        $calc['lines'][0]['value'] = 1500;
        self::assertStringContainsString('(5 Kč) se liší od vypočteného ř. 242 (1 500 Kč)', $this->tableError($calc, 'dppd10', 2025));
    }

    /** Celek má jednu ovládající osobu; společně ovládaný poplatník může mít víc celků, každý s limitem 50 mil. Kč. */
    public function testLimitAppliesToEachControllerAndTheTotalOnlyWarns(): void
    {
        $company = static fn(string $name, int $expenses): array => ['name' => $name, 'identifier' => '', 'country' => 'CZ', 'expenses' => $expenses];
        $calc = ['deductions' => DppoDeductionAppendix::inputs(['rnd_group' => [$company('Alfa', 30_000_000), $company('Beta', 30_000_000)]])];
        $warnings = [];
        self::assertCount(2, DppoDeductionAppendix::controllers(new \DOMDocument(), $calc, 'dppd10', '2026-12-31', $warnings));
        self::assertStringContainsString('společně ovládaný poplatník', $warnings[0]);

        $this->expectExceptionMessage('přesahují 50 milionů Kč');
        DppoDeductionAppendix::inputs(['rnd_group' => [$company('Alfa', 50_000_001)]]);
    }

    private function tableError(array $calc, string $code, int $year): string
    {
        try {
            DppoDeductionAppendix::table(new \DOMDocument(), $calc, $code, "$year-01-01", "$year-12-31");
        } catch (TaxReturnException $e) {
            return $e->getMessage();
        }
        self::fail('Tabulka F měla být odmítnutá.');
    }
}
