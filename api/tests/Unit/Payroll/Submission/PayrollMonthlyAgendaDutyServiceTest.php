<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\Submission;

use MyInvoice\Repository\Payroll\PayrollMonthlyAgendaDutyRepository;
use MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsuranceSubmissionService;
use MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthNotificationDeadlinePolicy;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzDeadlinePolicy;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzDeadlineWindow;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSubmissionBridgeService;
use MyInvoice\Service\Payroll\Submission\PayrollDeadlineAssessmentService;
use MyInvoice\Service\Payroll\Submission\PayrollMonthlyAgendaDutyService;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

/**
 * Povinnost existuje ZE ZÁKONA, ne z toho, že si ji někdo založil.
 *
 * Před opravou uměl měsíční přehled vypsat jen povinnosti, ke kterým UŽ
 * existoval řádek v evidenci — takže účetní, která ještě nic neudělala, četla
 * „za zvolené období nemá firma žádnou otevřenou položku". Testy proto hlídají
 * obojí: že povinnost bez podání vznikne, a že se s podáním neobjeví DVAKRÁT.
 */
final class PayrollMonthlyAgendaDutyServiceTest extends TestCase
{
    private const PERIOD = '2026-08';

    /** Lhůta JMHZ i přehledu o platbě padá na 21. 9. 2026 (20. je neděle). */
    private const DUE_ON = '2026-09-21';

    public function testUnpreparedRunYieldsJmhzAndOneItemPerInsurer(): void
    {
        $duties = $this->service([$this->runRow(insurerCodes: ['111', '201'])])
            ->unprepared(11, self::PERIOD, []);

        self::assertSame(
            [
                JmhzSubmissionBridgeService::AGENDA_CODE,
                HealthInsuranceSubmissionService::AGENDA_PAYMENT_OVERVIEW,
                HealthInsuranceSubmissionService::AGENDA_PAYMENT_OVERVIEW,
            ],
            array_column($duties, 'agenda_code'),
        );
        self::assertSame([null, '111', '201'], array_column($duties, 'insurer_code'));
        foreach ($duties as $duty) {
            self::assertSame(self::DUE_ON, $duty['due_on'], 'Lhůta musí být konkrétní datum.');
            self::assertSame(self::PERIOD, $duty['period']);
            self::assertSame(7, $duty['revision_id']);
        }
    }

    /**
     * Tentýž člověk u téže pojišťovny nesmí povinnost zdvojit — pojišťovna je
     * jedna, i když u ní má pojištěné tři lidi.
     */
    public function testSameInsurerYieldsSingleDuty(): void
    {
        $duties = $this->service([$this->runRow(insurerCodes: ['111'])])
            ->unprepared(11, self::PERIOD, []);

        self::assertCount(2, $duties);
        self::assertSame(['111'], array_values(array_filter(
            array_column($duties, 'insurer_code'),
        )));
    }

    /**
     * Jakmile podání existuje, mluví o povinnosti UŽ JEN pramen `submission`.
     * Kdyby ji vydal i tenhle, měla by účetní na obrazovce dva řádky o jedné
     * věci — a jeden z nich by tvrdil, že není nic hotovo.
     */
    public function testRegisteredObligationRemovesDutyFromThisSource(): void
    {
        $duties = $this->service([$this->runRow(insurerCodes: ['111', '201'])])
            ->unprepared(11, self::PERIOD, [
                // JMHZ nese navíc účtárnu, přehled o platbě kód pojišťovny.
                ['agenda_code' => JmhzSubmissionBridgeService::AGENDA_CODE,
                 'subject_reference' => 'payroll_run:3:office:1'],
                ['agenda_code' => HealthInsuranceSubmissionService::AGENDA_PAYMENT_OVERVIEW,
                 'subject_reference' => 'payroll_run:3:111'],
            ]);

        self::assertSame(
            [HealthInsuranceSubmissionService::AGENDA_PAYMENT_OVERVIEW],
            array_column($duties, 'agenda_code'),
        );
        self::assertSame(['201'], array_column($duties, 'insurer_code'));
    }

    /** Podání za JINÝ běh povinnost tohoto běhu neodškrtne. */
    public function testObligationOfAnotherRunDoesNotCoverThisDuty(): void
    {
        $duties = $this->service([$this->runRow(insurerCodes: ['111'])])
            ->unprepared(11, self::PERIOD, [
                ['agenda_code' => JmhzSubmissionBridgeService::AGENDA_CODE,
                 'subject_reference' => 'payroll_run:99:office:1'],
            ]);

        self::assertCount(2, $duties);
    }

    /** Běh bez lidí nezakládá ani hlášení, ani přehled o platbě. */
    public function testRunWithoutPeopleYieldsNothing(): void
    {
        $duties = $this->service([$this->runRow(insurerCodes: [], personCount: 0)])
            ->unprepared(11, self::PERIOD, []);

        self::assertSame([], $duties);
    }

    /** Běh se zaměstnanci, ale bez čitelné pojišťovny, má aspoň JMHZ. */
    public function testRunWithoutInsurerCodesStillOwesJmhz(): void
    {
        $duties = $this->service([$this->runRow(insurerCodes: [])])
            ->unprepared(11, self::PERIOD, []);

        self::assertSame(
            [JmhzSubmissionBridgeService::AGENDA_CODE],
            array_column($duties, 'agenda_code'),
        );
    }

    /**
     * Agentura s DPP pod rozhodným příjmem: pojišťovny ve snímku jsou, ale
     * vypočtený zdravotní výsledek nemá u žádné závazek. Přehled o platbě
     * se podává jen pojišťovně, u které měl zaměstnavatel pojištěnce.
     */
    public function testInsurerWithoutInsuredPeopleGetsNoPaymentOverview(): void
    {
        $none = $this->service([$this->runRow(insurerCodes: ['111', '201'], insuredCodes: [])])
            ->unprepared(11, self::PERIOD, []);
        self::assertSame([JmhzSubmissionBridgeService::AGENDA_CODE], array_column($none, 'agenda_code'));

        $one = $this->service([$this->runRow(insurerCodes: ['111', '201'], insuredCodes: ['201'])])
            ->unprepared(11, self::PERIOD, []);
        self::assertSame([null, '201'], array_column($one, 'insurer_code'));
    }

    public function testInvalidPeriodIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service([])->unprepared(11, '2026-13', []);
    }

    /**
     * Hlášení za měsíc podané mimo MyÚčto (převzatý doklad nebo potvrzení
     * účetní) povinnost splnilo. Příprava druhé řádné hlášení stejně odmítne;
     * přehled ho dřív nabízel jako „Nepřipraveno". Přehled o platbě tím
     * splněný není.
     */
    public function testMonthlyReportFiledOutsideMyUctoIsNotUnprepared(): void
    {
        $duties = $this->service([$this->runRow(insurerCodes: ['111'])], [self::PERIOD])
            ->unprepared(11, self::PERIOD, []);

        self::assertSame(
            [HealthInsuranceSubmissionService::AGENDA_PAYMENT_OVERVIEW],
            array_column($duties, 'agenda_code'),
        );
    }

    /**
     * Okno hlídače termínů bere tatáž pravidla jako jeden měsíc: povinnost
     * jen ze schváleného běhu, s lhůtou v okně a bez evidované povinnosti.
     */
    public function testWindowKeepsOnlyRequestedAgendaWithDueInWindow(): void
    {
        $service = $this->service([$this->runRow(insurerCodes: ['111'])], [], [self::PERIOD]);

        $duties = $service->unpreparedInWindow(11, 'production', '2026-09-01', '2026-09-30', [
            JmhzSubmissionBridgeService::AGENDA_CODE,
        ]);
        self::assertSame([JmhzSubmissionBridgeService::AGENDA_CODE], array_column($duties, 'agenda_code'));
        self::assertSame([self::PERIOD], array_column($duties, 'period'));

        self::assertSame([], $service->unpreparedInWindow(11, 'production', '2026-09-22', '2026-10-31', [
            JmhzSubmissionBridgeService::AGENDA_CODE,
        ]));
    }

    public function testBothOfficesMustBeRegisteredForTheSameRun(): void
    {
        $jmhz = JmhzSubmissionBridgeService::AGENDA_CODE;
        $run = $this->runRow([]) + ['office_ids' => [4, 7]];
        $registered = [
            ['agenda_code' => $jmhz, 'subject_reference' => 'payroll_run:3:office:4'],
            ['agenda_code' => $jmhz, 'subject_reference' => 'payroll_run:30:office:7'],
        ];
        $service = $this->service([$run], runPeriods: [self::PERIOD], registered: $registered);
        self::assertSame([$jmhz], array_column($service->unprepared(11, self::PERIOD, $registered), 'agenda_code'));
        self::assertSame([$jmhz], array_column(
            $service->unpreparedInWindow(11, 'test', '2026-09-01', '2026-10-31', [$jmhz]),
            'agenda_code',
        ));

        $registered[] = ['agenda_code' => $jmhz, 'subject_reference' => 'payroll_run:3:office:7'];
        $service = $this->service([$run], runPeriods: [self::PERIOD], registered: $registered);
        self::assertSame([], $service->unprepared(11, self::PERIOD, $registered));
        self::assertSame([], $service->unpreparedInWindow(11, 'test', '2026-09-01', '2026-10-31', [$jmhz]));
    }

    /**
     * @param list<string> $insurerCodes
     * @param ?list<string> $insuredCodes
     * @return array{run_id:int,revision_id:int,person_count:int,insurer_codes:list<string>,insured_codes:?list<string>}
     */
    private function runRow(array $insurerCodes, int $personCount = 3, ?array $insuredCodes = null): array
    {
        return [
            'run_id' => 3,
            'revision_id' => 7,
            'person_count' => $personCount,
            'insurer_codes' => $insurerCodes,
            'insured_codes' => $insuredCodes,
        ];
    }

    /**
     * @param list<array<string,mixed>> $runs
     * @param list<string> $filedElsewhere období podaná mimo MyÚčto
     * @param list<string> $runPeriods období se schváleným během (okno)
     */
    private function service(array $runs, array $filedElsewhere = [], array $runPeriods = [], array $registered = []): PayrollMonthlyAgendaDutyService
    {
        $repository = $this->createStub(PayrollMonthlyAgendaDutyRepository::class);
        $repository->method('approvedRunsForPeriod')->willReturn($runs);
        $repository->method('externallyFiledMonthlyPeriods')->willReturn($filedElsewhere);
        $repository->method('approvedRunPeriods')->willReturn($runPeriods);
        $repository->method('registeredObligations')->willReturn($registered);

        // Lhůta JMHZ žije v rulesetu (tedy v databázi), takže se sem předává
        // hotová; lhůta přehledu o platbě se počítá SKUTEČNOU politikou —
        // testuje se tím i to, že se termín nebere z nějakého druhého výpočtu.
        $jmhz = $this->createStub(JmhzDeadlinePolicy::class);
        $jmhz->method('forPeriod')->willReturn(new JmhzDeadlineWindow(
            '2026-09-01',
            self::DUE_ON,
            'business_days',
            'cz-jmhz-deadlines-2026.regular.v1',
            str_repeat('a', 64),
        ));

        return new PayrollMonthlyAgendaDutyService(
            $repository,
            $jmhz,
            new HealthNotificationDeadlinePolicy(),
            new PayrollDeadlineAssessmentService(
                new class () implements ClockInterface {
                    public function now(): \DateTimeImmutable
                    {
                        return new \DateTimeImmutable('2026-09-03 08:00:00', new \DateTimeZone('Europe/Prague'));
                    }
                },
            ),
        );
    }
}
