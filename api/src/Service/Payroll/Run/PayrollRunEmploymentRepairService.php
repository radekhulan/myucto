<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Run;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\Payroll\PayrollInputConflictException;
use MyInvoice\Repository\Payroll\PayrollRunConflictException;
use MyInvoice\Repository\Payroll\PayrollRunRepository;
use MyInvoice\Service\Payroll\PayrollYearCloseGuard;
use MyInvoice\Service\Payroll\Ruleset\CanonicalJson;
use PDO;

final class PayrollRunEmploymentRepairService
{
    private const SAVEPOINT = 'payroll_run_employment_repair';
    private const CALCULATION_VALIDATIONS = [
        'enforcement_manual_review',
        'statutory_calculation_manual_review',
        'social_cap_allocation_applied',
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly PayrollRunRepository $runs,
        private readonly PayrollRunSnapshotBuilder $snapshots,
        private readonly PayrollRunCalculationPipeline $pipeline,
        private readonly PayrollYearCloseGuard $yearClose,
    ) {}

    /** @return array{employment_id:int,inputs:list<array<string,mixed>>}|null */
    public function details(int $supplierId, int $runId): ?array
    {
        $repair = $this->runs->activeEmploymentRepairs($supplierId, [$runId])[$runId] ?? null;
        if ($repair === null) {
            return null;
        }
        $revision = $this->runs->revision($supplierId, $repair['revision_id']);
        if ($revision === null) {
            throw new PayrollRunEmploymentRepairException('Snímek rozpracované opravy nebyl nalezen.');
        }

        return [
            'employment_id' => $repair['employment_id'],
            'inputs' => $this->editableInputs($supplierId, $revision['input_snapshot'], $repair['employment_id']),
        ];
    }

    /**
     * @param array<string,mixed> $input
     * @return array{run:array<string,mixed>,repair:?array<string,mixed>}
     */
    public function apply(
        int $supplierId,
        int $runId,
        int $version,
        string $operation,
        array $input,
        int $userId,
    ): array {
        $pdo = $this->db->pdo();
        $nested = $pdo->inTransaction();
        if ($nested) {
            $pdo->exec('SAVEPOINT ' . self::SAVEPOINT);
        } else {
            $pdo->beginTransaction();
        }
        try {
            $run = $this->runs->lock($supplierId, $runId)
                ?? throw new \OutOfBoundsException('Mzdový běh nebyl nalezen.');
            if ($version !== (int) $run['row_version']) {
                throw new PayrollRunConflictException((int) $run['row_version']);
            }
            $period = (string) $run['period_start'];
            PayrollRunModuleGuard::assertAvailable($this->db, $supplierId, $period);
            $this->yearClose->assertOpenForYear($supplierId, (int) substr($period, 0, 4));
            $revision = $this->runs->currentRevision($supplierId, $runId);
            if (!in_array($run['status'], ['calculated', 'reviewed'], true)
                || ($revision['revision_kind'] ?? null) !== 'regular'
                || ($revision['result_snapshot']['statutory']['status'] ?? null) !== 'calculated'
                || $this->runs->latestApprovedRevision($supplierId, $runId) !== null
            ) {
                throw new PayrollRunEmploymentRepairException('Oprava vstupů je dostupná ve spočítané řádné revizi dosud neschváleného běhu.');
            }

            $active = $this->runs->activeEmploymentRepairs($supplierId, [$runId])[$runId] ?? null;
            $reason = null;
            $changes = [];
            $repair = null;
            $revisionId = (int) $revision['id'];
            $newRevisionNo = null;
            $newStatus = (string) $run['status'];
            if ($operation === 'release') {
                if ($active !== null) {
                    throw new PayrollRunEmploymentRepairException('V běhu je už rozpracovaná jiná oprava vstupů.');
                }
                $employmentId = self::positiveInt($input['employment_id'] ?? null);
                $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
                if ($reason === '' || mb_strlen($reason) > 500) {
                    throw new \InvalidArgumentException('Důvod opravy musí mít 1 až 500 znaků.');
                }
                $person = $this->personForEmployment($revision['input_snapshot'], $employmentId);
                $this->assertIsolatedEmployment($supplierId, $runId, $period, (int) $person['employee']['id'], $employmentId);
                $available = $this->editableInputs($supplierId, $revision['input_snapshot'], $employmentId);
                if ($available === []) {
                    throw new PayrollRunEmploymentRepairException('Vztah nemá uzamčený ruční nebo převzatý vstup, jehož částku lze opravit.');
                }
                $pdo->prepare(
                    'INSERT INTO payroll_run_employment_repairs (supplier_id, run_id, revision_id, employment_id)
                     VALUES (?, ?, ?, ?)'
                )->execute([$supplierId, $runId, $revisionId, $employmentId]);
                $repair = ['employment_id' => $employmentId, 'inputs' => $available];
            } elseif ($active === null || $active['revision_id'] !== $revisionId) {
                throw new PayrollRunEmploymentRepairException('Pro aktuální revizi není rozpracovaná oprava vztahu.');
            } else {
                $employmentId = $active['employment_id'];
                if ($operation === 'recalculate') {
                    $person = $this->personForEmployment($revision['input_snapshot'], $employmentId);
                    $employeeId = (int) $person['employee']['id'];
                    $this->assertIsolatedEmployment($supplierId, $runId, $period, $employeeId, $employmentId);
                    $changes = $this->applyAmounts($supplierId, $period, $revision['input_snapshot'], $employmentId, $input['inputs'] ?? null, $userId);
                    [$revisionId, $newRevisionNo] = $this->recalculate($supplierId, $run, $revision, $employeeId, $employmentId, $changes, $userId);
                    $newStatus = 'calculated';
                } elseif ($operation !== 'discard') {
                    throw new \InvalidArgumentException('Typ opravy vztahu není platný.');
                }
                $pdo->prepare(
                    'UPDATE payroll_run_employment_repairs SET closed_at = NOW()
                      WHERE supplier_id = ? AND run_id = ? AND active_key = 1'
                )->execute([$supplierId, $runId]);
            }
            $updated = $this->runs->updateRun($supplierId, $runId, $version, $newStatus, $newRevisionNo, $userId);
            $this->runs->insertEvent(
                $supplierId, $runId, $revisionId, 'employment_repair_' . $operation,
                (string) $run['status'], $newStatus, $userId, $reason,
                ['employment_id' => $employmentId, 'changes' => array_values($changes)],
            );
            if ($nested) {
                $pdo->exec('RELEASE SAVEPOINT ' . self::SAVEPOINT);
            } else {
                $pdo->commit();
            }

            return ['run' => $updated, 'repair' => $repair];
        } catch (\Throwable $e) {
            if (!TransactionFailure::rollbackIfAborted($pdo, $e) && $pdo->inTransaction()) {
                if ($nested) {
                    $pdo->exec('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT);
                    $pdo->exec('RELEASE SAVEPOINT ' . self::SAVEPOINT);
                } else {
                    $pdo->rollBack();
                }
            }
            throw $e;
        }
    }

    /** @param array<string,mixed> $snapshot @return array<string,mixed> */
    private function personForEmployment(array $snapshot, int $employmentId): array
    {
        foreach ($snapshot['people'] as $person) {
            foreach ($person['employments'] as $employment) {
                if ((int) $employment['employment']['id'] !== $employmentId) {
                    continue;
                }
                if (count($person['employments']) !== 1) {
                    throw new PayrollRunEmploymentRepairException('Osoba má v běhu souběžné vztahy se společným zákonným výpočtem.');
                }
                return $person;
            }
        }

        throw new \OutOfBoundsException('Pracovní vztah není součástí tohoto běhu.');
    }

    private function assertIsolatedEmployment(int $supplierId, int $runId, string $period, int $employeeId, int $employmentId): void
    {
        $pdo = $this->db->pdo();
        $periodEnd = (new \DateTimeImmutable($period))->modify('last day of this month')->format('Y-m-d');
        $stmt = $pdo->prepare(
            'SELECT id FROM payroll_employments
              WHERE supplier_id = ? AND employee_id = ?
                AND status IN ("active", "suspended", "ended")
                AND COALESCE(actual_start_date, start_date) <= ?
                AND (end_date IS NULL OR end_date >= ?)
              ORDER BY id FOR UPDATE'
        );
        $stmt->execute([$supplierId, $employeeId, $periodEnd, $period]);
        if (array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)) !== [$employmentId]) {
            throw new PayrollRunEmploymentRepairException('V období se změnil rozsah pracovních vztahů osoby nebo osoba pracuje ve více vztazích.');
        }
        $stmt = $pdo->prepare(
            'SELECT 1
               FROM payroll_run_employments frozen
               JOIN payroll_run_revisions revision ON revision.supplier_id = frozen.supplier_id AND revision.id = frozen.revision_id
               JOIN payroll_runs run ON run.supplier_id = revision.supplier_id AND run.id = revision.run_id
              WHERE frozen.supplier_id = ? AND frozen.employee_id = ? AND frozen.period_start = ?
                AND run.id <> ?
                AND (revision.status = "approved"
                     OR (run.status <> "cancelled" AND revision.revision_no = run.current_revision_no
                         AND revision.status IN ("snapshot", "calculated", "reviewed")))
              LIMIT 1 FOR UPDATE'
        );
        $stmt->execute([$supplierId, $employeeId, $period, $runId]);
        if ($stmt->fetchColumn() !== false) {
            throw new PayrollRunEmploymentRepairException('Podklady osoby už používá jiný mzdový běh za stejné období.');
        }
    }

    /** @param array<string,mixed> $snapshot @return list<array<string,mixed>> */
    private function editableInputs(int $supplierId, array $snapshot, int $employmentId, bool $lock = false): array
    {
        $person = $this->personForEmployment($snapshot, $employmentId);
        $frozen = array_column($person['employments'][0]['inputs'], null, 'id');
        if ($frozen === []) {
            return [];
        }
        $in = implode(', ', array_fill(0, count($frozen), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT input.id, input.row_version, input.amount_minor, LOWER(HEX(input.component_snapshot_hash)) AS component_hash,
                    JSON_VALUE(input.component_snapshot_json, '$.name') AS component_name
               FROM payroll_inputs input
              WHERE input.supplier_id = ? AND input.employment_id = ? AND input.period_start = ?
                AND input.id IN ({$in}) AND input.status = 'locked'
                AND input.source_kind IN ('manual', 'import') AND input.source_snapshot_json IS NULL
                AND input.benefit_basket IS NULL AND input.amount_minor >= 0
                AND NOT EXISTS (
                    SELECT 1 FROM payroll_travel_compensation_links travel
                     WHERE travel.supplier_id = input.supplier_id AND travel.input_id = input.id
                )
                AND NOT EXISTS (
                    SELECT 1 FROM payroll_benefit_accumulators benefit
                     WHERE benefit.supplier_id = input.supplier_id AND benefit.input_id = input.id
                       AND benefit.status = 'active'
                )
              ORDER BY input.id" . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$supplierId, $employmentId, $snapshot['period_start'], ...array_keys($frozen)]);
        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $entry = $frozen[(int) $row['id']];
            if ((int) $row['amount_minor'] !== $entry['amount_minor']
                || $row['component_hash'] !== $entry['component_snapshot_hash']
                || isset($entry['hourly_calculation'])
            ) {
                continue;
            }
            $result[] = [
                'id' => (int) $row['id'],
                'row_version' => (int) $row['row_version'],
                'amount_minor' => (int) $row['amount_minor'],
                'component_name' => (string) ($row['component_name'] ?? $entry['component']['code']),
            ];
        }

        return $result;
    }

    /**
     * @param array<string,mixed> $snapshot
     * @return array<int,array{input_id:int,from_minor:int,to_minor:int}>
     */
    private function applyAmounts(int $supplierId, string $period, array $snapshot, int $employmentId, mixed $items, int $userId): array
    {
        if (!is_array($items) || !array_is_list($items) || $items === [] || count($items) > 500) {
            throw new \InvalidArgumentException('Zadejte opravenou částku alespoň jednoho vstupu.');
        }
        $allowed = array_column($this->editableInputs($supplierId, $snapshot, $employmentId, true), null, 'id');
        $changes = [];
        $update = $this->db->pdo()->prepare(
            'UPDATE payroll_inputs SET amount_minor = ?, approved_by = ?, approved_at = NOW(), row_version = row_version + 1
              WHERE supplier_id = ? AND employment_id = ? AND period_start = ?
                AND id = ? AND row_version = ? AND status = "locked"'
        );
        foreach ($items as $item) {
            if (!is_array($item) || !is_int($item['amount_minor'] ?? null) || $item['amount_minor'] < 0 || $item['amount_minor'] > 999_999_999_999) {
                throw new \InvalidArgumentException('Opravená částka musí být nezáporná částka v haléřích.');
            }
            $id = self::positiveInt($item['id'] ?? null);
            $version = self::positiveInt($item['row_version'] ?? null);
            if (!isset($allowed[$id]) || isset($changes[$id])) {
                throw new PayrollRunEmploymentRepairException('Vstup nepatří k opravovanému vztahu nebo je jeho podklad uzamčený.');
            }
            if ($allowed[$id]['row_version'] !== $version) {
                throw new PayrollInputConflictException($allowed[$id]['row_version']);
            }
            $amount = $item['amount_minor'];
            $original = $allowed[$id]['amount_minor'];
            if ($original === $amount) {
                continue;
            }
            $update->execute([$amount, $userId, $supplierId, $employmentId, $period, $id, $version]);
            if ($update->rowCount() !== 1) {
                throw new PayrollInputConflictException($version);
            }
            $changes[$id] = ['input_id' => $id, 'from_minor' => $original, 'to_minor' => $amount];
        }
        if ($changes === []) {
            throw new \InvalidArgumentException('Částka žádného vstupu se nezměnila.');
        }

        return $changes;
    }

    /**
     * @param array<string,mixed> $run
     * @param array<string,mixed> $revision
     * @param array<int,array{input_id:int,from_minor:int,to_minor:int}> $changes
     * @return array{int,int}
     */
    private function recalculate(
        int $supplierId, array $run, array $revision, int $employeeId, int $employmentId, array $changes, int $userId,
    ): array {
        $runId = (int) $run['id'];
        $original = $revision['input_snapshot'];
        $snapshot = $original;
        foreach ($snapshot['people'] as &$person) {
            if ((int) $person['employee']['id'] !== $employeeId) {
                continue;
            }
            foreach ($person['employments'][0]['inputs'] as &$entry) {
                $entry['amount_minor'] = $changes[$entry['id']]['to_minor'] ?? $entry['amount_minor'];
            }
            unset($entry);
        }
        unset($person);
        $fresh = $this->snapshots->build(
            $supplierId, (string) $run['period_start'], (string) $run['payment_date'],
            $run['office_id'] === null ? null : (int) $run['office_id'],
        );
        $freshPerson = $this->personForEmployment($fresh->data, $employmentId);
        if (CanonicalJson::encode($freshPerson) !== CanonicalJson::encode($this->personForEmployment($snapshot, $employmentId))
            || CanonicalJson::encode(array_diff_key($fresh->data, ['people' => true])) !== CanonicalJson::encode(array_diff_key($original, ['people' => true]))
        ) {
            throw new PayrollRunEmploymentRepairException('U osoby nebo firmy se změnily další podklady. Zahoďte rozpracovanou opravu nebo nejprve obnovte podklady běhu.');
        }
        $validations = $this->repairValidations($supplierId, (int) $revision['id'], $fresh, $employeeId, $employmentId);
        $json = CanonicalJson::encode($snapshot);
        $input = new PayrollRunInputSnapshot($snapshot, $json, hash('sha256', $json), $fresh->rulesetManifestHash, $validations);

        $revisionNo = $this->runs->nextRevisionNo($supplierId, $runId);
        $revisionId = $this->runs->insertRevision(
            $supplierId, $runId, $revisionNo, (int) $revision['id'], 'regular',
            $input, random_bytes(32),
        );
        $this->runs->insertSnapshotGraph($supplierId, $revisionId, $input);
        $this->runs->carryOverOverrides($supplierId, $revisionId, (int) $revision['id']);
        $result = $this->pipeline->calculate($snapshot, $supplierId, $revisionId, $userId);
        $unchangedStatutory = static fn (array $row): bool => ($row['person_reference'] ?? null) !== "employee:{$employeeId}";
        $before = $revision['result_snapshot'];
        if (($result['statutory']['status'] ?? null) !== 'calculated'
            || !self::otherEmployeeResultsMatch($before['people'], $result['people'], $employeeId)
            || CanonicalJson::encode(array_values(array_filter($before['statutory']['people'], $unchangedStatutory)))
                !== CanonicalJson::encode(array_values(array_filter($result['statutory']['people'], $unchangedStatutory)))
        ) {
            throw new PayrollRunEmploymentRepairException('Oprava by ovlivnila další osoby nebo zákonný výpočet není úplný. Mzdové vstupy a výsledek zůstaly uložené v původní revizi.');
        }
        $this->runs->replaceEnforcementValidations($supplierId, $revisionId, $result);
        $this->runs->replaceStatutoryValidations($supplierId, $revisionId, $result);
        $this->runs->saveCalculation($supplierId, $revisionId, $result, $userId);

        return [$revisionId, $revisionNo];
    }

    private static function otherEmployeeResultsMatch(array $before, array $after, int $employeeId): bool
    {
        if (count($before) !== count($after)) {
            return false;
        }
        foreach ($before as $index => $old) {
            $new = $after[$index] ?? null;
            if ($new === null || $new['employee_id'] !== $old['employee_id']) {
                return false;
            }
            if ((int) $old['employee_id'] === $employeeId) {
                continue;
            }
            unset($old['payslip_document']['employer_social_minor_units'], $new['payslip_document']['employer_social_minor_units']);
            if (CanonicalJson::encode($old) !== CanonicalJson::encode($new)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<PayrollRunValidation> */
    private function repairValidations(int $supplierId, int $revisionId, PayrollRunInputSnapshot $fresh, int $employeeId, int $employmentId): array
    {
        $belongs = static fn (PayrollRunValidation $item): bool => match ($item->entityType) {
            'employee' => $item->entityId === $employeeId,
            'employment' => $item->entityId === $employmentId,
            default => false,
        };
        $global = static fn (PayrollRunValidation $item): bool => $item->entityType === 'run';
        $current = [];
        foreach ($this->runs->validations($supplierId, $revisionId) as $storedValidation) {
            if (in_array($storedValidation['code'], self::CALCULATION_VALIDATIONS, true)) {
                continue;
            }
            $current[] = new PayrollRunValidation(
                $storedValidation['severity'], $storedValidation['code'], $storedValidation['entity_type'], $storedValidation['entity_id'], $storedValidation['message'],
                $storedValidation['remediation_path'], $storedValidation['requires_override'], $storedValidation['subject_ids'],
            );
        }
        $keys = static function (array $rows) use ($global): array {
            $items = array_map(static fn (PayrollRunValidation $row): string => CanonicalJson::encode((array) $row), array_filter($rows, $global));
            sort($items);
            return $items;
        };
        if ($keys($current) !== $keys($fresh->validations)) {
            throw new PayrollRunEmploymentRepairException('Kontroly za celý běh se změnily. Pro přepočet použijte obnovu podkladů běhu.');
        }
        return [
            ...array_filter($current, static fn (PayrollRunValidation $item): bool => !$belongs($item)),
            ...array_filter($fresh->validations, $belongs),
        ];
    }

    private static function positiveInt(mixed $value): int
    {
        if (!is_int($value) || $value < 1) {
            throw new \InvalidArgumentException('Identifikátor nebo verze opravy není platná.');
        }

        return $value;
    }
}
