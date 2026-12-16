<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Payroll;

use MyInvoice\Repository\Payroll\PayrollComponentJmhzMappingRepository;
use MyInvoice\Service\Payroll\Import\Attendance\AttendanceImportService;
use MyInvoice\Service\Payroll\Time\PayrollTimeImportApprovalService;
use MyInvoice\Tests\Support\PayrollFullFlowTrait;
use MyInvoice\Tests\Unit\Payroll\Import\Attendance\AttendanceFixture;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * MYINVOICE_PAYROLL_HPP_ATTENDANCE_BENCHMARK=600 php api/vendor/bin/phpunit -c api/phpunit.xml --filter PayrollHppAttendanceBenchmarkTest
 */
#[Group('integration')]
#[Group('performance')]
final class PayrollHppAttendanceBenchmarkTest extends TestCase
{
    use PayrollFullFlowTrait;

    private const PERIOD = '2026-04';
    private const PERIOD_START = self::PERIOD . '-01';
    private const PAYDAY = '2026-05-15';
    private const MONTHLY_GROSS_MINOR = 4_200_000;

    protected function setUp(): void
    {
        if ((int) getenv('MYINVOICE_PAYROLL_HPP_ATTENDANCE_BENCHMARK') < 1) {
            self::markTestSkipped('Nastavte MYINVOICE_PAYROLL_HPP_ATTENDANCE_BENCHMARK na počet pracovních poměrů (např. 600).');
        }
        $this->bootPayrollFullFlow();
    }

    protected function tearDown(): void
    {
        $this->tearDownPayrollFullFlow();
    }

    public function testFullTimeMonthlyPayrollFromDailyAttendance(): void
    {
        $size = min(1000, (int) getenv('MYINVOICE_PAYROLL_HPP_ATTENDANCE_BENCHMARK'));
        $officeId = $this->createOffice('DHB', 'Syntetická účtárna měření docházky', '1100001237');
        $this->configureSocialInsuranceOutput($officeId);
        $this->configureHealthInsuranceOutput();
        $this->configureIncomeTaxOutput();
        $componentId = $this->createComponent('MZDA_HPP_BENCH', 'base_wage', 'regular');
        $this->container->get(PayrollComponentJmhzMappingRepository::class)
            ->put($this->supplierId, $componentId, '10329', null, $this->actors[0]);
        $dates = self::workdays(self::PERIOD);
        $csv = $this->measure('příprava syntetických podkladů', fn (): string => $this->fixtures($size, $officeId, $componentId, $dates));
        $files = [AttendanceFixture::file('synteticka-denni-dochazka-2026-04.csv', $csv)];
        fwrite(STDERR, sprintf("HPP: %d vztahů, %d denních řádků, %d B CSV\n", $size, $size * count($dates), strlen($csv)));
        $attendance = $this->container->get(AttendanceImportService::class);
        $preview = $this->measure('náhled docházky', fn (): array => $attendance->preview($this->supplierId, self::PERIOD, $files, null, null));
        self::assertCount($size, $preview['persons']);
        $apply = $this->measure('zápis docházky', fn (): array => $attendance->apply(
            $this->supplierId, self::PERIOD, $files, $preview['rules'], [], false, false, $this->actors[0],
            writeTimeSummary: true,
        ));
        self::assertSame($size, $apply['time_summary']['written']);
        self::assertSame([], $apply['time_summary']['exceptions']);
        $timeApproval = $this->container->get(PayrollTimeImportApprovalService::class);
        $time = $this->measure('schválení pracovních měsíců', fn (): array => $timeApproval->applyBatch(
            $this->supplierId, (int) $apply['batch']['id'], true, $this->actors[0],
        ));
        self::assertSame($size, $time['approved'], json_encode(array_slice($time['exceptions'], 0, 3), JSON_UNESCAPED_UNICODE));

        $run = $this->runs->createRun($this->supplierId, self::PERIOD_START, self::PAYDAY, $officeId, $this->actors[0]);
        $runId = (int) $run['id'];
        $locked = $this->measure('zamknutí vstupů', fn () => $this->runs->lockInputs(
            $this->supplierId, $runId, (int) $run['row_version'], 'hpp-attendance-lock', $this->actors[0],
        ));
        $version = (int) $locked->run['row_version'];
        unset($locked);
        $calculated = $this->measure('výpočet mezd', fn () => $this->runs->calculate(
            $this->supplierId, $runId, $version, 'hpp-attendance-calculate', $this->actors[0],
        ));
        self::assertSame([], $this->blockingValidations((int) $calculated->revision['id']));
        self::assertSame($size * self::MONTHLY_GROSS_MINOR, $calculated->revision['result_snapshot']['totals']['source_amount_minor']);
        self::assertCount($size, $calculated->revision['result_snapshot']['statutory']['people']);
        $version = (int) $calculated->run['row_version'];
        unset($calculated);
        $reviewed = $this->runs->review($this->supplierId, $runId, $version, 'hpp-attendance-review', $this->actors[0]);
        $version = (int) $reviewed->run['row_version'];
        unset($reviewed);
        $approved = $this->measure('schválení běhu', fn () => $this->runs->approve(
            $this->supplierId, $runId, $version, 'hpp-attendance-approve', $this->actors[0],
        ));
        self::assertSame('approved', $approved->run['status']);

        $revisionId = (int) $approved->revision['id'];
        unset($approved, $apply, $preview);
        $preparation = $this->measure('příprava JMHZ', fn (): array => $this->prepareJmhz($revisionId, 'hpp-attendance-prepare'));
        self::assertSame('source_ready', $preparation['body']['readiness_status'] ?? null, json_encode(array_slice($preparation['body']['issues'] ?? [], 0, 3)));
        $tested = $this->measure('test JMHZ', fn (): array => $this->dryRunJmhz((int) $preparation['body']['id'], $officeId));
        self::assertSame('dry_run_valid', $tested['body']['status'] ?? null);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM submission_outbox WHERE supplier_id = ?', [$this->supplierId]));
    }

    /** @param list<string> $dates */
    private function fixtures(int $size, int $officeId, int $componentId, array $dates): string
    {
        $rows = ['Jméno;Příjmení;Číslo;Datum;Fond;Příchod;Odchod'];
        $terms = $this->db->pdo()->prepare(
            "UPDATE payroll_employment_terms
                SET remuneration_type = 'monthly', monthly_gross_minor = ?,
                    remuneration_basis_kind = 'contract', remuneration_basis = 'Syntetická smlouva'
              WHERE supplier_id = ? AND employment_id = ?",
        );
        for ($seq = 1; $seq <= $size; ++$seq) {
            $first = 'Syntetický';
            $last = 'Zkušební' . chr(65 + intdiv($seq, 676)) . chr(65 + intdiv($seq % 676, 26)) . chr(65 + $seq % 26);
            $birthDate = sprintf('19%02d-%02d-%02d', 80 + $seq % 20, 1 + $seq % 12, 1 + $seq % 27);
            $person = $this->createEmployment($officeId, $first . ' ' . $last, $seq, 'hpp', 'employment', 40, 10_000, true, self::PERIOD_START);
            $terms->execute([self::MONTHLY_GROSS_MINOR, $this->supplierId, $person['employment_id']]);
            $this->completeJmhzEmployment($person, identity: [
                'first_name' => $first, 'last_name' => $last, 'birth_date' => $birthDate, 'sex' => 'male',
                'birth_number' => self::syntheticBirthNumber($birthDate, 'male', $seq),
            ]);
            $this->assignJmhzIdentity($person, self::syntheticOic($seq), sprintf('2%020d', $seq));
            $this->createApprovedAverage($person['employment_id'], 2);
            $this->createApprovedInput($person, $componentId, self::MONTHLY_GROSS_MINOR, 'hpp-attendance-' . $seq, self::PERIOD_START);
            foreach ($dates as $date) {
                $rows[] = "{$first};{$last};FLOW-{$seq};{$date};8:00;8:00;16:00";
            }
        }

        return implode("\n", $rows);
    }

    private function measure(string $step, callable $work): mixed
    {
        $before = $this->questions();
        gc_collect_cycles();
        memory_reset_peak_usage();
        $memory = memory_get_usage();
        $start = hrtime(true);
        $result = $work();
        fwrite(STDERR, sprintf("  %-33s %6.2f s  %6d SQL  %5.1f MB PHP navíc\n", $step,
            (hrtime(true) - $start) / 1e9, $this->questions() - $before - 1,
            max(0, memory_get_peak_usage() - $memory) / 1_048_576,
        ));

        return $result;
    }

    private function questions(): int
    {
        return (int) ($this->db->pdo()->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_ASSOC)['Value'] ?? 0);
    }
}
