<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Payroll;

use MyInvoice\Service\Payroll\Ruleset\CanonicalJson;
use MyInvoice\Service\Payroll\Run\PayrollRunReadinessService;
use MyInvoice\Tests\Support\PayrollFullFlowTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Pracovní poměr, který má v měsíci jen odměnu, prošel kontrolou před během
 * bez zmínky o chybějící mzdě: vstup měl, takže „bez vstupu" nebyl.
 */
#[Group('integration')]
#[Group('payroll-full-flow')]
final class PayrollRunMissingBaseWageCheckTest extends TestCase
{
    use PayrollFullFlowTrait;

    private const PERIOD_START = '2026-07-01';
    private const PAYDAY = '2026-08-14';

    protected function setUp(): void
    {
        $this->bootPayrollFullFlow();
    }

    protected function tearDown(): void
    {
        $this->tearDownPayrollFullFlow();
    }

    public function testReadinessWarnsOnlyWhereTheWageIsReallyMissing(): void
    {
        $officeId = $this->createOffice('MBW', 'Syntetická účtárna', '1100001237');
        $base = $this->createComponent('MZDA_MBW', 'base_wage', 'regular');
        $task = $this->createComponent('UKOL_MBW', 'task_wage', 'regular');
        $bonus = $this->createComponent('ODMENA_MBW', 'bonus', 'one_off');
        $hire = fn (string $name, int $sequence, string $type = 'hpp', string $relation = 'employment'): array
            => $this->createEmployment($officeId, $name, $sequence, $type, $relation, 40, 10_000, true, self::PERIOD_START);
        $missing = $hire('Syntetický Bezmzdový', 1);
        $manual = $hire('Syntetická Ruční', 2);
        $piecework = $hire('Syntetický Úkolový', 3);
        $maternity = $hire('Syntetická Mateřská', 4);
        $agreement = $hire('Syntetický Dohodář', 5, 'dpc', 'dpc');
        foreach ([$missing, $manual, $piecework, $maternity, $agreement] as $index => $person) {
            $this->createApprovedInput($person, $bonus, 200_000, "odmena-{$index}", self::PERIOD_START);
        }
        $this->createApprovedInput($manual, $base, 4_000_000, 'mzda-rucni', self::PERIOD_START);
        $this->createApprovedInput($piecework, $task, 3_500_000, 'mzda-ukol', self::PERIOD_START);
        $this->createApprovedAbsence($maternity['employment_id'], 'ppm', '2026-07-01', '2026-07-31', null, [
            'expected_childbirth_date' => '2026-08-10',
        ]);

        $findings = array_column(
            $this->container->get(PayrollRunReadinessService::class)
                ->inspect($this->supplierId, self::PERIOD_START, self::PAYDAY)['findings'],
            null,
            'code',
        );
        $finding = $findings['employment_without_base_wage'] ?? null;
        self::assertNotNull($finding, CanonicalJson::encode(array_keys($findings)));
        self::assertSame('warning', $finding['severity']);
        self::assertSame('revision', $finding['impact']);
        self::assertSame([$missing['employment_id']], array_column($finding['entities'], 'entity_id'));
        self::assertStringContainsString(
            "employment={$missing['employment_id']}",
            (string) $finding['entities'][0]['remediation_path'],
        );
    }
}
