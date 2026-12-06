<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Time;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\Payroll\PayrollEmploymentRepository;
use MyInvoice\Repository\Payroll\PayrollHourlyEvidenceRepository;
use MyInvoice\Repository\Payroll\PayrollHourlyWageCollisionGuard;
use MyInvoice\Repository\Payroll\PayrollInputRepository;
use MyInvoice\Repository\Payroll\PayrollTimeConflictException;
use MyInvoice\Repository\Payroll\PayrollTimeRepository;
use MyInvoice\Service\Payroll\Import\Attendance\AttendanceProfileComponents;
use MyInvoice\Service\Payroll\PayrollEmploymentTermsBody;
use MyInvoice\Service\Payroll\PayrollEmploymentValidator;
use MyInvoice\Service\Payroll\PayrollClosedRunGuard;
use MyInvoice\Service\Payroll\PayrollHistoricalPeriodService;
use MyInvoice\Service\Payroll\PayrollHourlyWagePreview;
use PDO;

final class PayrollImportedHourlyConversion
{
    private const REASON = 'Účetní potvrdila přechod z importované odměny na výpočet ze sjednané sazby bez příplatků a nepřítomností.';

    public function __construct(
        private readonly Connection $db,
        private readonly PayrollTimeService $time,
        private readonly PayrollTimeRepository $months,
        private readonly PayrollWorkedTimeEvidence $evidence,
        private readonly PayrollHourlyEvidenceRepository $hourlyEvidence,
        private readonly PayrollTimeImportHourlyAgreementService $approval,
        private readonly PayrollInputRepository $inputs,
        private readonly PayrollEmploymentRepository $employments,
        private readonly PayrollEmploymentValidator $validator,
        private readonly PayrollHistoricalPeriodService $historicalPeriods,
        private readonly PayrollHourlyWageCollisionGuard $wageGuard,
        private readonly PayrollHourlyWagePreview $wagePreview,
    ) {}

    /** @return array<string,mixed> */
    public function preview(int $supplierId, int $employmentId, string $period): array
    {
        return $this->candidate($supplierId, $employmentId, $period, false)['preview'];
    }

    /** @param array{hourly_rate_minor:?int,basis:?string,worked_duration_units:int,worked_days:?int} $confirmed
     *  @return array{month:array<string,mixed>,cancelled_input_id:?int,payable_total_minor:int} */
    public function convert(
        int $supplierId,
        int $employmentId,
        string $period,
        string $token,
        array $confirmed,
        ?int $userId,
        ?string $ip,
        ?string $userAgent,
    ): array {
        $pdo = $this->db->pdo();
        $savepoint = $pdo->inTransaction() ? 'imported_hourly_conversion' : null;
        $savepoint === null ? $pdo->beginTransaction() : $pdo->exec("SAVEPOINT {$savepoint}");
        try {
            $candidate = $this->candidate($supplierId, $employmentId, $period, true);
            $preview = $candidate['preview'];
            $version = $candidate['month_version'];
            if (!hash_equals($preview['token'], $token)) {
                throw new PayrollTimeConflictException($version);
            }
            $workedUnits = $confirmed['worked_duration_units'];
            $workedDays = $confirmed['worked_days'];
            $reason = $workedUnits === $preview['worked_duration_units'] && $workedDays === $preview['worked_days'] ? self::REASON
                : self::REASON . ' Po kontrole upravila hodiny nebo počet dnů proti importu.';
            $input = $candidate['input'];
            if ($input !== null) {
                $cancelled = $input['status'] === 'approved'
                    ? $this->inputs->cancelApproved($supplierId, $input['id'], $input['row_version'])
                    : $this->inputs->cancel($supplierId, $input['id'], $input['row_version']);
                if ($cancelled === null) {
                    throw new PayrollTimeConflictException($version);
                }
            }
            $periodStart = $candidate['period_start'];
            if ($this->wageGuard->employmentsWithExternalBaseWage(
                $supplierId, [$employmentId], $periodStart, $preview['needs_terms'] ? '9999-12-01' : $periodStart,
            ) !== []) {
                throw new \DomainException('Dohoda má další základní nebo hodinovou odměnu. Zkontrolujte ji v Měsíčních vstupech.');
            }
            $rateMinor = $confirmed['hourly_rate_minor'];
            $basis = $confirmed['basis'];
            if ($preview['needs_terms']) {
                if ($rateMinor === null || $basis === null) {
                    throw new \InvalidArgumentException('Doplňte sjednanou hodinovou sazbu a označení dohody.');
                }
                $this->saveTerms($supplierId, $employmentId, $candidate, $rateMinor, $basis, $userId, $ip, $userAgent);
            } elseif ($rateMinor !== null || $basis !== null) {
                throw new \InvalidArgumentException('Sjednaná sazba už je uložená. Změnu sazby uložte na kartě dohody.');
            }
            if ($preview['month_approved']) {
                $reopened = $this->time->reopen($supplierId, $period, [
                    'employment_id' => $employmentId, 'row_version' => $version, 'reason' => $reason,
                ], $userId);
                $version = (int) $reopened['row_version'];
            }
            $this->time->saveManualSummary($supplierId, $period, [
                'employment_id' => $employmentId,
                'row_version' => $version,
                'reason' => $reason,
                'replace_source' => true,
                'import_source_sha256' => $candidate['source_hash'],
                'segments' => [[
                    'date_from' => $preview['effective_from'], 'date_to' => $preview['date_to'],
                    'worked_duration_units' => $workedUnits, 'overtime_duration_units' => 0,
                    'worked_days' => $workedDays,
                ]],
            ], $userId);
            $this->approval->approveConvertedMonth($supplierId, $employmentId, $period, $periodStart, $reason, $userId);
            $result = $this->wagePreview->forMany($supplierId, $periodStart, [[
                'employment_id' => $employmentId, 'relation_type' => $preview['relation_type'],
            ]], true)[$employmentId] ?? [];
            if (($result['complete'] ?? false) !== true || $result['payable_total_minor'] === null) {
                throw new \DomainException($result['blockers'][0]['message'] ?? 'Výpočet vyžaduje doplnění mzdových podkladů.');
            }
            $month = $this->months->monthState($supplierId, $employmentId, $periodStart)
                ?? throw new \LogicException('Chybí schválený měsíc.');
            $savepoint === null ? $pdo->commit() : $pdo->exec("RELEASE SAVEPOINT {$savepoint}");

            return ['month' => $month, 'cancelled_input_id' => $input['id'] ?? null, 'payable_total_minor' => $result['payable_total_minor']];
        } catch (\Throwable $failure) {
            if (!TransactionFailure::rollbackIfAborted($pdo, $failure) && $pdo->inTransaction()) {
                if ($savepoint === null) {
                    $pdo->rollBack();
                } else {
                    $pdo->exec("ROLLBACK TO SAVEPOINT {$savepoint}");
                    $pdo->exec("RELEASE SAVEPOINT {$savepoint}");
                }
            }
            throw $failure;
        }
    }

    /** @return array<string,mixed> */
    private function candidate(int $supplierId, int $employmentId, string $period, bool $lock): array
    {
        [$periodStart, $nextMonth] = $this->time->periodBounds($period);
        if ($this->historicalPeriods->isHistorical($supplierId, $period)) {
            throw new \DomainException('Tento měsíc zpracoval předchozí program. Přepočet je dostupný od začátku vedení mezd v MyÚčtu.');
        }
        $periodEnd = (new \DateTimeImmutable($nextMonth))->modify('-1 day')->format('Y-m-d');
        $query = $this->db->pdo()->prepare('SELECT relation_type, status, row_version, start_date, actual_start_date, end_date
            FROM payroll_employments WHERE supplier_id = ? AND id = ?' . ($lock ? ' FOR UPDATE' : ''));
        $query->execute([$supplierId, $employmentId]);
        $employment = $query->fetch(PDO::FETCH_ASSOC);
        if ($employment === false) {
            throw new \OutOfBoundsException('Pracovní vztah nebyl nalezen.');
        }
        $startedOn = $employment['actual_start_date'] ?? $employment['start_date'];
        if (!in_array($employment['relation_type'], ['dpp', 'dpc'], true)
            || !in_array($employment['status'], ['active', 'suspended'], true)
            || $startedOn === null) {
            throw new \DomainException('Přepočet je dostupný u zahájené DPP nebo DPČ. Podklady ostatních vztahů upravte v měsíčním vstupu.');
        }
        if ($lock) {
            $this->hourlyEvidence->assertWritable($supplierId, $employmentId, $periodStart);
        } else {
            (new PayrollClosedRunGuard($this->db))->assertOpen($supplierId, $periodStart, $employmentId);
        }
        $source = $this->evidence->loadMany($supplierId, [$employmentId], $periodStart, $lock)[$employmentId] ?? null;
        $import = $source['import_summary'] ?? null;
        if (($source['work_source'] ?? null) !== 'import_summary' || !is_array($import)) {
            throw new \DomainException('Měsíc nemá použitelný souhrn z importu. Obnovte seznam nebo otevřete podklady hodin.');
        }
        $worked = PayrollWorkedTimeSource::fromImportSummary($import);
        if ($worked['issues'] !== [] || $worked['worked_duration_units'] === null || ($worked['overtime_duration_units'] ?? 0) > 0) {
            throw new \DomainException('Import obsahuje přesčas nebo neúplné hodiny. Zkontrolujte podklady v docházce.');
        }
        foreach ($import['values'] as $meaning => $units) {
            if ($units > 0 && !in_array($meaning, ['worked_hours', 'overtime_hours', 'fund_hours'], true)) {
                throw new \DomainException('Import obsahuje další údaje, například příplatky nebo nepřítomnost. Zkontrolujte je v docházce.');
            }
        }

        $effectiveFrom = max($periodStart, $startedOn);
        $dateTo = min($periodEnd, $employment['end_date'] ?? $periodEnd);
        $terms = $this->employments->currentTerms($supplierId, $employmentId);
        if (!is_array($terms) || $effectiveFrom > $dateTo || $terms['effective_from'] > $effectiveFrom
            || ($terms['effective_to'] !== null && $terms['effective_to'] < $dateTo)) {
            throw new \DomainException('Pro období je potřeba zkontrolovat účinnost podmínek na kartě dohody. Přepočet potřebuje jednu platnou sadu podmínek.');
        }
        $input = $this->importedWage($supplierId, $employmentId, $period, $periodStart, $lock);
        $monthVersion = (int) $source['row_version'];
        $token = hash('sha256', json_encode([
            $supplierId, $employmentId, $period, $employment['row_version'], $terms['id'], $terms['row_version'],
            $monthVersion, $import['content_sha256'], $input,
        ], JSON_THROW_ON_ERROR));
        $needsTerms = $terms['remuneration_type'] !== 'hourly';
        if ($needsTerms && $this->hasLaterImportedMonth($supplierId, $employmentId, $nextMonth)) {
            throw new \DomainException('Docházka je z importu už i v dalším měsíci. Před změnou sazby zkontrolujte také jeho podklady.');
        }
        $base = $input['amount_minor'] ?? null;
        $units = $worked['worked_duration_units'];
        $suggestedRate = $base !== null && $base > 0 && $units > 0
            ? (int) round($base * 3000 / $units) : null;

        return [
            'preview' => [
                'token' => $token, 'needs_terms' => $needsTerms, 'month_approved' => $source['status'] === 'approved',
                'effective_from' => $effectiveFrom, 'date_to' => $dateTo, 'relation_type' => $employment['relation_type'],
                'worked_duration_units' => $units, 'worked_days' => $worked['worked_days'],
                'overtime_known' => $worked['overtime_duration_units'] !== null,
                'imported_wage_minor' => $base,
                'hourly_rate_minor' => $needsTerms ? null : (int) $terms['hourly_rate_minor'],
                'suggested_rate_minor' => $needsTerms ? $suggestedRate : null,
                'basis' => $terms['remuneration_basis'],
            ],
            'period_start' => $periodStart, 'month_version' => $monthVersion, 'source_hash' => $import['content_sha256'],
            'employment_version' => (int) $employment['row_version'], 'terms' => $terms, 'input' => $input,
        ];
    }

    private function hasLaterImportedMonth(int $supplierId, int $employmentId, string $nextMonth): bool
    {
        $query = $this->db->pdo()->prepare("SELECT 1 FROM payroll_time_months
            WHERE supplier_id = ? AND employment_id = ? AND period_start >= ? AND work_source = 'import_summary' LIMIT 1");
        $query->execute([$supplierId, $employmentId, $nextMonth]);

        return $query->fetchColumn() !== false;
    }

    /** @return array{id:int,status:string,row_version:int,amount_minor:int}|null */
    private function importedWage(int $supplierId, int $employmentId, string $period, string $periodStart, bool $lock): ?array
    {
        $query = $this->db->pdo()->prepare("SELECT input.id, input.row_version, input.status, input.amount_minor, input.external_id, input.source_kind,
                component.code, component.component_kind
            FROM payroll_inputs input
            JOIN payroll_component_definitions component ON component.supplier_id = input.supplier_id AND component.id = input.component_id
            WHERE input.supplier_id = ? AND input.employment_id = ? AND input.period_start = ? AND input.status <> 'cancelled'
              AND (input.external_id LIKE ? OR input.external_id LIKE ?) ORDER BY input.id" . ($lock ? ' FOR UPDATE' : ''));
        $reference = "attendance:{$period}:{$employmentId}:";
        $query->execute([$supplierId, $employmentId, $periodStart, $reference . '%', 'leave:' . $reference . '%']);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return null;
        }
        $input = $rows[0];
        if (count($rows) !== 1 || $input['external_id'] !== $reference . AttendanceProfileComponents::RATE_WAGE_CODE
            || $input['source_kind'] !== 'import' || $input['code'] !== AttendanceProfileComponents::RATE_WAGE_CODE || $input['component_kind'] !== 'hourly_wage'
            || !in_array($input['status'], ['draft', 'approved'], true)) {
            throw new \DomainException('Import obsahuje jiné nebo další mzdové vstupy. Zkontrolujte je před přepočtem v Měsíčních vstupech.');
        }

        return ['id' => (int) $input['id'], 'row_version' => (int) $input['row_version'],
            'status' => $input['status'], 'amount_minor' => (int) $input['amount_minor']];
    }

    /** @param array<string,mixed> $candidate */
    private function saveTerms(int $supplierId, int $employmentId, array $candidate, int $rateMinor, string $basis, ?int $userId, ?string $ip, ?string $userAgent): void
    {
        $current = $candidate['terms'];
        $preview = $candidate['preview'];
        $body = PayrollEmploymentTermsBody::fromCurrent($current, self::REASON);
        unset($body['risky_work']);
        $body['effective_from'] = $preview['effective_from'];
        $body['remuneration_type'] = 'hourly';
        $body['hourly_rate_minor'] = $rateMinor;
        $body['remuneration_basis_kind'] = 'agreement';
        $body['remuneration_basis'] = $basis;
        $terms = $this->validator->terms($body, $current['cz_isco_code'], $current['other_withholding_eligibility'], $preview['relation_type'], $current);
        $version = $candidate['employment_version'];
        if ($current['effective_from'] === $body['effective_from']) {
            $this->employments->correctTerms($supplierId, $employmentId, $terms, $version, $userId, $ip, $userAgent);
        } else {
            $this->employments->addTerms($supplierId, $employmentId, $terms, $version, $userId, $ip, $userAgent);
        }
    }
}
