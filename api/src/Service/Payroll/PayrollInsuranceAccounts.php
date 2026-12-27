<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll;

use MyInvoice\Service\Payroll\HealthInsurance\HealthParticipationStatus;
use MyInvoice\Service\Payroll\Posting\PayrollPostingProportion;

final class PayrollInsuranceAccounts
{
    public static function relationshipShares(string $kind, int $amount, array $relationships): ?array
    {
        ksort($relationships, SORT_NUMERIC);
        $shares = [];
        $weights = [];
        $base = $kind === 'social' ? 'capped_assessment_base_minor_units' : 'participating_assessment_base_minor_units';
        foreach ($relationships as $id => $row) {
            $part = $row['employee_contribution_minor_units'] ?? null;
            if ($kind === 'social' && is_int($part) && $part >= 0) {
                $shares[$id] = $part;
            }
            if (is_int($row[$base] ?? null) && $row[$base] >= 0) {
                $weights[$id] = $row[$base];
            }
        }
        if ($shares !== [] && count($shares) === count($relationships)) {
            if (array_sum($shares) !== $amount) {
                throw new \DomainException('Součet srážek sociálního pojištění podle vztahů nesouhlasí s předpisem.');
            }
            return $shares;
        }
        if (count($weights) !== count($relationships)) {
            return null;
        }
        if ($kind === 'health' && array_sum($weights) === 0) {
            foreach ($relationships as $id => $row) {
                if (($row['participation']['status'] ?? null) === HealthParticipationStatus::Participates->value) {
                    return [$id => $amount];
                }
            }
        }
        if (array_sum($weights) === 0) {
            return null;
        }
        return PayrollPostingProportion::split($amount, array_filter($weights));
    }

    public static function group(string $settlementAccount): string
    {
        return str_starts_with($settlementAccount, '366') ? 'partner' : 'employee';
    }

    public static function credit(array $accounts, string $kind, string $group): string
    {
        return self::resolve($accounts, "{$group}_{$kind}_insurance_credit", "{$kind}_insurance_credit");
    }

    public static function debit(array $accounts, string $kind): string
    {
        return self::resolve($accounts, "employer_{$kind}_insurance_debit", 'employer_insurance_debit');
    }

    private static function resolve(array $accounts, string $key, string $fallback): string
    {
        $code = $accounts[$key] ?? '';
        if ($code === '') {
            $code = $accounts[$fallback] ?? '';
        }
        if (!is_string($code) || trim($code) === '') {
            throw new \DomainException("Chybí účetní předkontace {$fallback}.");
        }
        return $code;
    }
}
