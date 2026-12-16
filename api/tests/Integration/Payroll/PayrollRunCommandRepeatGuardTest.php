<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Payroll;

use MyInvoice\Action\Payroll\PayrollRunsAction;
use MyInvoice\Repository\Payroll\PayrollComponentJmhzMappingRepository;
use MyInvoice\Tests\Support\PayrollFullFlowTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Response;

/**
 * Výpočet a schválení běhu jsou jeden synchronní požadavek, u větší firmy na
 * desítky sekund. Účetní, která mezitím klikne znovu nebo obnoví stránku,
 * nesmí krok spustit podruhé:
 *
 *  - tentýž požadavek (stejný `Idempotency-Key`, typicky opakování po výpadku
 *    spojení) vrátí původní výsledek a nic nepřepočítá;
 *  - nový požadavek ze stránky, která ještě ukazuje starý stav (jiný klíč,
 *    stará `row_version`), skončí konfliktem verze a nic nezmění.
 */
#[Group('integration')]
#[Group('payroll-full-flow')]
final class PayrollRunCommandRepeatGuardTest extends TestCase
{
    use PayrollFullFlowTrait;

    private const PERIOD = '2026-04';
    private const PERIOD_START = '2026-04-01';
    private const WORKED = ['2026-04-04', '2026-04-11', '2026-04-18'];

    private PayrollRunsAction $action;

    protected function setUp(): void
    {
        $this->bootPayrollFullFlow();
        $this->action = $this->container->get(PayrollRunsAction::class);
    }

    protected function tearDown(): void
    {
        $this->tearDownPayrollFullFlow();
    }

    public function testRepeatedCalculationNeitherRecalculatesNorStartsASecondRevision(): void
    {
        $officeId = $this->createOffice('RPT', 'Syntetická účtárna opakování', '1100001237');
        $this->configureSocialInsuranceOutput($officeId);
        $this->configureHealthInsuranceOutput();
        $this->configureIncomeTaxOutput();
        $componentId = $this->createComponent('ODMENA_DPP_RPT', 'base_wage', 'regular');
        $this->container->get(PayrollComponentJmhzMappingRepository::class)
            ->put($this->supplierId, $componentId, '10329', null, $this->actors[0]);
        $person = $this->createEmployment($officeId, 'Opakovaná Syntetická', 1, 'dpp', 'dpp', 10, 2_500, true, self::PERIOD_START);
        $this->completeJmhzEmployment($person);
        $this->publishShifts($person['employment_id'], self::WORKED);
        self::assertSame(200, $this->approveTimeMonth($person['employment_id'], self::PERIOD, self::WORKED, dailyMinutes: 240)->getStatusCode());
        $this->createApprovedInput($person, $componentId, 360_000, 'rpt-1', self::PERIOD_START);

        $run = $this->runs->createRun($this->supplierId, self::PERIOD_START, '2026-05-15', $officeId, $this->actors[0]);
        $runId = (int) $run['id'];
        $version = (int) $run['row_version'];

        $first = $this->command($runId, $version, 'rpt-first-click');
        self::assertSame(200, $first->getStatusCode(), (string) $first->getBody());
        $firstBody = $this->json($first);
        self::assertFalse($firstBody['idempotent_replay']);
        self::assertSame('calculated', $firstBody['to_status']);
        $state = $this->state($runId);

        // Tentýž požadavek znovu (stejný klíč): původní výsledek, žádný přepočet.
        $replay = $this->command($runId, $version, 'rpt-first-click');
        self::assertSame(200, $replay->getStatusCode(), (string) $replay->getBody());
        $replayBody = $this->json($replay);
        self::assertTrue($replayBody['idempotent_replay']);
        self::assertSame($firstBody['revision']['id'], $replayBody['revision']['id']);
        self::assertSame($state, $this->state($runId));

        // Druhé kliknutí ze stránky se starým stavem (nový klíč, stará verze).
        $second = $this->command($runId, $version, 'rpt-second-click');
        self::assertSame(409, $second->getStatusCode(), (string) $second->getBody());
        $error = $this->json($second)['error'];
        self::assertSame('row_version_conflict', $error['code']);
        self::assertSame($firstBody['run']['row_version'], $error['current_row_version']);
        self::assertSame($state, $this->state($runId));
    }

    public static function correctionAmounts(): array
    {
        return [[360_000, 455_000], [1_200_000, 1_200_500]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('correctionAmounts')]
    public function testCorrectOneCalculatedEmploymentWithoutChangingOtherPeople(int $from, int $to): void
    {
        $officeId = $this->createOffice('REPAIR', 'Syntetická účtárna opravy', '1100001237');
        $this->configureSocialInsuranceOutput($officeId);
        $this->configureHealthInsuranceOutput();
        $this->configureIncomeTaxOutput();
        $componentId = $this->createComponent('ODMENA_DPP_OPRAVA', 'base_wage', 'regular');
        $this->container->get(PayrollComponentJmhzMappingRepository::class)
            ->put($this->supplierId, $componentId, '10329', null, $this->actors[0]);
        $people = [];
        foreach ([1 => 'Syntetická První', 2 => 'Syntetická Druhá'] as $ordinal => $name) {
            $person = $this->createEmployment($officeId, $name, $ordinal, 'dpp', 'dpp', 10, 2_500, true, self::PERIOD_START);
            $this->completeJmhzEmployment($person, identity: [
                'first_name' => 'Syntetická',
                'last_name' => $name,
                'birth_date' => '1991-02-03',
                'sex' => 'male',
                'birth_number' => self::syntheticBirthNumber('1991-02-03', 'male', $ordinal),
            ]);
            $this->publishShifts($person['employment_id'], self::WORKED);
            self::assertSame(200, $this->approveTimeMonth($person['employment_id'], self::PERIOD, self::WORKED, dailyMinutes: 240)->getStatusCode());
            $this->createApprovedInput($person, $componentId, $from, "repair-{$ordinal}", self::PERIOD_START);
            $people[] = $person;
        }
        $run = $this->runs->createRun($this->supplierId, self::PERIOD_START, '2026-05-15', $officeId, $this->actors[0]);
        $runId = (int) $run['id'];
        $calculated = $this->command($runId, (int) $run['row_version'], 'repair-locked-run');
        self::assertSame(200, $calculated->getStatusCode(), (string) $calculated->getBody());
        $version = (int) $this->json($calculated)['run']['row_version'];
        $repo = $this->container->get(\MyInvoice\Repository\Payroll\PayrollRunRepository::class);
        $original = $repo->currentRevision($this->supplierId, $runId);
        $request = fn (string $operation, array $body): ResponseInterface => $this->action->repairEmployment(
            $this->request('POST', "/api/payroll/runs/{$runId}/employment-repair/{$operation}")->withParsedBody($body),
            new Response(),
            ['id' => (string) $runId, 'operation' => $operation],
        );

        $payload = ['row_version' => $version, 'employment_id' => $people[0]['employment_id'], 'reason' => 'Syntetická oprava vstupu'];
        $opened = $request('release', $payload);
        self::assertSame(200, $opened->getStatusCode(), (string) $opened->getBody());
        $openedBody = $this->json($opened);
        $version = $openedBody['run']['row_version'];
        $input = $openedBody['repair']['inputs'][0];

        $blocked = $this->action->command(
            $this->request('POST', "/api/payroll/runs/{$runId}/commands/approve")
                ->withParsedBody(['row_version' => $version])->withHeader('Idempotency-Key', 'repair-block-approve'),
            new Response(),
            ['id' => (string) $runId, 'command' => 'approve'],
        );
        self::assertSame(409, $blocked->getStatusCode(), (string) $blocked->getBody());

        $discarded = $request('discard', ['row_version' => $version]);
        self::assertSame(200, $discarded->getStatusCode(), (string) $discarded->getBody());
        self::assertSame($original['id'], $repo->currentRevision($this->supplierId, $runId)['id']);

        $reopened = $request('release', ['row_version' => $this->json($discarded)['run']['row_version']] + $payload);
        self::assertSame(200, $reopened->getStatusCode(), (string) $reopened->getBody());
        $repairVersion = $this->json($reopened)['run']['row_version'];
        $foreign = $this->db->pdo()->prepare('SELECT id FROM payroll_inputs WHERE supplier_id = ? AND employment_id = ?');
        $foreign->execute([$this->supplierId, $people[1]['employment_id']]);
        $wrongTarget = $request('recalculate', [
            'row_version' => $repairVersion,
            'inputs' => [
                ['id' => $input['id'], 'row_version' => $input['row_version'], 'amount_minor' => $to],
                ['id' => (int) $foreign->fetchColumn(), 'row_version' => $input['row_version'], 'amount_minor' => 100],
            ],
        ]);
        self::assertSame(409, $wrongTarget->getStatusCode(), (string) $wrongTarget->getBody());
        $originalAmount = $this->db->pdo()->prepare('SELECT amount_minor FROM payroll_inputs WHERE supplier_id = ? AND id = ?');
        $originalAmount->execute([$this->supplierId, $input['id']]);
        self::assertSame($from, (int) $originalAmount->fetchColumn());
        $done = $request('recalculate', [
            'row_version' => $repairVersion,
            'inputs' => [['id' => $input['id'], 'row_version' => $input['row_version'], 'amount_minor' => $to]],
        ]);
        self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());
        $updated = $repo->currentRevision($this->supplierId, $runId);
        self::assertNotSame($original['id'], $updated['id']);
        self::assertSame($original['input_snapshot']['people'][1], $updated['input_snapshot']['people'][1]);
        $before = $original['result_snapshot']['people'][1];
        $after = $updated['result_snapshot']['people'][1];
        if ($from === 1_200_000) {
            self::assertNotSame($before['payslip_document']['employer_social_minor_units'], $after['payslip_document']['employer_social_minor_units']);
            $allocated = array_sum(array_map(
                static fn (array $person): int => $person['payslip_document']['employer_social_minor_units'],
                $updated['result_snapshot']['people'],
            ));
            self::assertSame(595_400, $allocated);
            self::assertSame($updated['result_snapshot']['statutory']['employer_social_minor_units'], $allocated);
            unset($before['payslip_document']['employer_social_minor_units'], $after['payslip_document']['employer_social_minor_units']);
        }
        self::assertSame($before, $after);
        self::assertSame($to, $updated['input_snapshot']['people'][0]['employments'][0]['inputs'][0]['amount_minor']);
        if ($from === 360_000) {
            self::assertSame(
                $original['result_snapshot']['totals']['cash_payable_minor'] + 95_000,
                $updated['result_snapshot']['totals']['cash_payable_minor'],
            );
        }
        $reviewer = $this->createActor('repair-reviewer');
        $approver = $this->createActor('repair-approver');
        $reviewed = $this->runs->review(
            $this->supplierId, $runId, (int) $this->json($done)['run']['row_version'], 'employment-repair-review', $reviewer,
        );
        $approved = $this->runs->approve(
            $this->supplierId, $runId, (int) $reviewed->run['row_version'], 'employment-repair-approve', $approver,
        );
        self::assertSame('approved', $approved->to->value);
        $locked = $request('release', ['row_version' => (int) $approved->run['row_version']] + $payload);
        self::assertSame(409, $locked->getStatusCode(), (string) $locked->getBody());
        self::assertSame($updated['id'], $repo->currentRevision($this->supplierId, $runId)['id']);
    }

    private function command(int $runId, int $rowVersion, string $key): ResponseInterface
    {
        return $this->action->command(
            $this->request('POST', "/api/payroll/runs/{$runId}/commands/lock_and_calculate")
                ->withParsedBody(['row_version' => $rowVersion])
                ->withHeader('Idempotency-Key', $key),
            new Response(),
            ['id' => (string) $runId, 'command' => 'lock_and_calculate'],
        );
    }

    /**
     * Otisk toho, co by druhé spuštění změnilo: verze běhu, počet revizí,
     * čas výpočtu a počet událostí auditu.
     *
     * @return array<string,mixed>
     */
    private function state(int $runId): array
    {
        return [
            'row_version' => (int) $this->scalar(
                'SELECT row_version FROM payroll_runs WHERE supplier_id = ? AND id = ?',
                [$this->supplierId, $runId],
            ),
            'revisions' => (int) $this->scalar(
                'SELECT COUNT(*) FROM payroll_run_revisions WHERE supplier_id = ? AND run_id = ?',
                [$this->supplierId, $runId],
            ),
            'result_hash' => (string) $this->scalar(
                'SELECT result_snapshot_hash FROM payroll_run_revisions WHERE supplier_id = ? AND run_id = ?',
                [$this->supplierId, $runId],
            ),
            'events' => (int) $this->scalar(
                'SELECT COUNT(*) FROM payroll_run_events WHERE supplier_id = ? AND run_id = ?',
                [$this->supplierId, $runId],
            ),
        ];
    }
}
