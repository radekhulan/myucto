<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Payment;

use MyInvoice\Repository\Payroll\PayrollPaymentPostingRepository;
use MyInvoice\Repository\Payroll\PayrollStatutoryResultRepository;
use MyInvoice\Service\Payroll\PayrollAccountingDefaults;
use MyInvoice\Service\Payroll\PayrollInsuranceAccounts;
use MyInvoice\Service\Payroll\Posting\PayrollPostingLineBuilder;
use MyInvoice\Service\Payroll\Posting\PayrollPostingProportion;

final readonly class PayrollInsurancePaymentAccounts
{
    public function __construct(
        private PayrollPaymentPostingRepository $repository,
        private PayrollStatutoryResultRepository $statutory,
        private PayrollPostingLineBuilder $builder,
        private PayrollSocialOfficeAllocator $socialOffices,
    ) {}

    public function amounts(int $supplierId, array $liability, array $match): ?array
    {
        $sourceId = $match['source_match_id'];
        $balances = $this->repository->insuranceMovementBalances(
            $supplierId, $liability, $match['id'], $sourceId,
        );
        if ($sourceId === null) {
            try {
                $target = $this->target($supplierId, $liability);
            } catch (\DomainException) {
                return null;
            }
            if ($target === null) {
                return null;
            }
            foreach ($balances as $account => $minor) {
                $target[$account] = ($target[$account] ?? 0) - $minor;
            }
            $balances = array_filter($target);
        }
        if ($liability['direction'] === 'incoming') {
            $balances = array_map(static fn (int $minor): int => -$minor, $balances);
        }

        return self::partial($balances, abs($match['amount_minor']));
    }

    private static function partial(array $balances, int $amount): ?array
    {
        $open = array_sum($balances);
        if ($amount > $open) {
            return null;
        }
        ksort($balances, SORT_STRING);
        if ($amount === $open) {
            return $balances;
        }
        $positive = array_filter($balances, static fn (int $minor): bool => $minor > 0);
        $negative = array_map('abs', array_diff_key($balances, $positive));
        if ($negative === []) {
            return PayrollPostingProportion::split($amount, $positive);
        }
        $offset = (int) bcdiv(bcmul((string) $amount, (string) array_sum($negative), 0), (string) $open, 0);

        return PayrollPostingProportion::split($amount + $offset, $positive)
            + PayrollPostingProportion::split(-$offset, $negative);
    }

    private function target(int $supplierId, array $liability): ?array
    {
        $batch = $this->repository->insurancePosting($supplierId, $liability);
        if ($batch === null) {
            return null;
        }
        $revisionId = (int) $batch['revision_id'];
        $kind = $liability['liability_kind'] === 'social_insurance' ? 'social' : 'health';
        $total = (int) $batch['target_minor'];
        if ($total === 0) {
            return [];
        }
        if ($batch['batch_id'] === null) {
            $snapshot = $this->repository->revisionSnapshot($supplierId, $revisionId);
            $accounts = $snapshot['employer']['accounting_accounts'] ?? null;
            if (!is_array($accounts) || $accounts === []) {
                return null;
            }
            $codes = [];
            foreach (['employee', 'partner', 'employer'] as $group) {
                $codes[PayrollInsuranceAccounts::credit($accounts + PayrollAccountingDefaults::codes(), $kind, $group)] = $total;
            }
            if (count($codes) === 1) {
                return $codes;
            }
            $result = $this->repository->revisionResult($supplierId, $revisionId);
            $sets = [
                'social_insurance' => $this->statutory->find($supplierId, $revisionId, 'social_insurance'),
                'health_insurance' => $this->statutory->find($supplierId, $revisionId, 'health_insurance'),
                'income_tax' => $this->statutory->find($supplierId, $revisionId, 'income_tax'),
                'net_pay' => $this->statutory->find($supplierId, $revisionId, 'net_pay'),
            ];
            if ($result === null || in_array(null, $sets, true)) {
                return null;
            }
            $allocations = $this->builder->build($snapshot, $result, $sets, $accounts)->targetAllocations;
        } elseif ($batch['status'] === 'no_change'
            || ($batch['status'] === 'posted' && $batch['reversed_by'] === null && $batch['posted_at'] !== null)
        ) {
            $allocations = $this->repository->insuranceAllocations($supplierId, (int) $batch['batch_id'], $kind);
        } else {
            return null;
        }

        $all = [];
        $people = [];
        $employer = null;
        foreach ($allocations as $row) {
            $key = $row['allocation_key'];
            $account = $row['account_code'];
            $minor = -(int) $row['signed_minor'];
            if ($key === "employer-insurance:{$kind}:credit") {
                $employer = $account;
            } elseif (preg_match("/^employee:(\\d+):{$kind}-insurance(?::(employee|partner))?:liability$/D", $key, $parts)) {
                $people[(int) $parts[1]][$parts[2] ?? 'all'] = [$account, $minor];
            } else {
                continue;
            }
            if ($minor <= 0) {
                return null;
            }
            $all[$account] = ($all[$account] ?? 0) + $minor;
        }
        if (array_sum($all) === $total) {
            return $all;
        }
        if (array_sum($all) < $total) {
            return null;
        }
        if (count($all) === 1) {
            return [array_key_first($all) => $total];
        }

        $set = $sets[$liability['liability_kind']] ?? $this->statutory->find($supplierId, $revisionId, $liability['liability_kind']);
        if (($set['result_status'] ?? null) !== 'calculated') {
            return null;
        }
        $reference = $liability['liability_reference'];
        if ($kind === 'health') {
            $amounts = self::healthInsurer($set, $reference, $people, $employer);
        } else {
            $snapshot ??= $this->repository->revisionSnapshot($supplierId, $revisionId);
            $amounts = $snapshot === null ? null : $this->socialOffice($snapshot, $set, $reference, $people, $employer, $allocations);
        }

        return $amounts !== null && array_sum($amounts) === $total ? $amounts : null;
    }

    private static function healthInsurer(array $set, string $reference, array $people, ?string $employer): ?array
    {
        $amounts = [];
        foreach ($set['people'] as $person) {
            $result = $person['result_snapshot'];
            if ('health-insurance:i' . ($result['insurer_code'] ?? '') !== $reference) {
                continue;
            }
            foreach ($people[$person['employee_id']] ?? [] as [$account, $minor]) {
                $amounts[$account] = ($amounts[$account] ?? 0) + $minor;
            }
            if ($employer !== null) {
                $amounts[$employer] = ($amounts[$employer] ?? 0) + ($result['employer_contribution_minor_units'] ?? 0);
            }
        }

        return $amounts;
    }

    private function socialOffice(
        array $snapshot,
        array $set,
        string $reference,
        array $people,
        ?string $employer,
        array $allocations,
    ): ?array {
        $offices = $this->socialOffices->allocate($snapshot, $set['people'], $set['result_snapshot'], byEmployee: true);
        $officeByEmployment = [];
        foreach ($snapshot['people'] as $person) {
            foreach ($person['employments'] as $row) {
                $officeByEmployment[$row['employment']['id']] = $row['employment']['office_id'];
            }
        }
        $settlements = [];
        foreach ($allocations as $row) {
            if (preg_match('/^employee:(\d+):social-insurance:(employee|partner):settlement:employment:(\d+):/D', $row['allocation_key'], $parts)) {
                $office = $officeByEmployment[$parts[3]] ?? null;
                if ($office === null) {
                    return null;
                }
                $settlements[$office][$parts[1]][$parts[2]] =
                    ($settlements[$office][$parts[1]][$parts[2]] ?? 0) + (int) $row['signed_minor'];
            }
        }
        foreach ($offices as $office) {
            $officeId = $office['office_id'];
            if ("social-insurance:office:{$officeId}" !== $reference) {
                continue;
            }
            $amounts = $employer === null ? [] : [$employer => $office['employer_minor']];
            foreach ($office['employee_contributions'] as $employeeId => $minor) {
                $groups = $people[$employeeId] ?? [];
                $shares = count($groups) === 1
                    ? [array_key_first($groups) => $minor]
                    : ($settlements[$officeId][$employeeId] ?? []);
                if (array_sum($shares) !== $minor) {
                    return null;
                }
                foreach ($shares as $group => $share) {
                    if (!isset($groups[$group]) || $share > $groups[$group][1]) {
                        return null;
                    }
                    [$account] = $groups[$group];
                    $amounts[$account] = ($amounts[$account] ?? 0) + $share;
                }
            }

            return $amounts;
        }

        return null;
    }
}
