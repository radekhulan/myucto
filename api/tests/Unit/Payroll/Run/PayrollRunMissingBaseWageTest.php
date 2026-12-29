<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\Run;

use MyInvoice\Service\Payroll\Run\PayrollRunMissingBaseWage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PayrollRunMissingBaseWageTest extends TestCase
{
    public function testWorkedMonthWithoutWageWarnsAndLeadsToTheFix(): void
    {
        $warning = self::check([], ['bonus'], self::worked(160));
        self::assertNotNull($warning);
        self::assertSame('warning', $warning->severity);
        self::assertFalse($warning->requiresOverride);
        self::assertSame(12, $warning->entityId);
        self::assertStringContainsString('40 000 Kč', $warning->message);
        self::assertSame('/payroll/quick-inputs?period=2027-02&employment=12', $warning->remediationPath);

        $notAgreed = self::check(['monthly_gross_minor' => null], ['bonus'], self::worked(160));
        self::assertSame(
            '/payroll/people?person=7&employment=12&panel=employment_terms&field=monthly_gross_minor',
            $notAgreed?->remediationPath,
        );
    }

    public function testUnknownWorkedTimeWarnsOnlyWithoutAbsence(): void
    {
        self::assertNotNull(self::check([], ['bonus'], null));
        self::assertNull(self::check([], ['bonus'], null, ['ppm']));
        self::assertNull(self::check(['employment_status' => 'suspended'], ['bonus'], null));
        // Část měsíce odpracovaná: za ni mzda náleží i vedle nepřítomnosti.
        self::assertNotNull(self::check([], ['compensation'], self::worked(80), ['unpaid_leave']));
    }

    /** @return iterable<string,array{0:array<string,mixed>,1:list<string>,2:array<string,mixed>|null,3:list<string>}> */
    public static function legitimate(): iterable
    {
        yield 'hodinová mzda sjednaná v podmínkách' => [['remuneration_type' => 'hourly'], ['bonus'], self::worked(160), []];
        yield 'ručně zadaná základní mzda' => [[], ['bonus', 'base_wage'], self::worked(160), []];
        yield 'ručně zadaná hodinová mzda' => [[], ['hourly_wage'], self::worked(160), []];
        yield 'úkolová mzda' => [[], ['task_wage'], self::worked(160), []];
        yield 'provize' => [[], ['commission'], self::worked(160), []];
        yield 'vlastní složka mzdy' => [[], ['other'], self::worked(160), []];
        yield 'celý měsíc neplaceného volna' => [[], ['benefit_meal'], self::worked(0), ['unpaid_leave']];
        yield 'celý měsíc mateřské' => [[], ['bonus'], self::worked(0), ['ppm']];
        yield 'celý měsíc dovolené s náhradou' => [[], ['compensation'], self::worked(0), ['vacation']];
        yield 'dohoda o provedení práce' => [['relation_type' => 'dpp'], ['bonus'], self::worked(20), []];
        yield 'jednatel' => [['relation_type' => 'statutory_body'], ['bonus'], self::worked(20), []];
        yield 'bez vstupu, hlásí jiná kontrola' => [[], [], self::worked(160), []];
    }

    /**
     * @param array<string,mixed> $employment
     * @param list<string> $kinds
     * @param array<string,mixed>|null $timeMonth
     * @param list<string> $absences
     */
    #[DataProvider('legitimate')]
    public function testLegitimateMonthIsNotReported(array $employment, array $kinds, ?array $timeMonth, array $absences): void
    {
        self::assertNull(self::check($employment, $kinds, $timeMonth, $absences));
    }

    /**
     * @param array<string,mixed> $employment
     * @param list<string> $kinds
     * @param array<string,mixed>|null $timeMonth
     * @param list<string> $absences
     */
    private static function check(array $employment, array $kinds, ?array $timeMonth, array $absences = []): ?\MyInvoice\Service\Payroll\Run\PayrollRunValidation
    {
        return PayrollRunMissingBaseWage::validation(
            $employment + [
                'employment_id' => 12,
                'employee_id' => 7,
                'full_name' => 'Syntetická Osoba',
                'relation_type' => 'employment',
                'remuneration_type' => 'monthly',
                'employment_status' => 'active',
                'monthly_gross_minor' => 4_000_000,
            ],
            array_map(static fn (string $kind): array => ['amount_minor' => 0, 'component' => ['component_kind' => $kind]], $kinds),
            $timeMonth,
            array_map(static fn (string $type): array => ['absence_type' => $type], $absences),
            '2027-02-01',
        );
    }

    /** @return array<string,mixed> */
    private static function worked(int $hours): array
    {
        return ['jmhz_work_summary' => ['values' => ['worked_millihours' => $hours * 1000]]];
    }
}
