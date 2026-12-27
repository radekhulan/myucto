<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll;

final class PayrollEmploymentAccountingClassifier
{
    /**
     * @param array<string,mixed>|null $configuredAccounts
     * @return array{
     *   gross_debit:string,
     *   gross_credit:string,
     *   employer_insurance_debit:string,
     *   employer_insurance_credit:string
     * }
     */
    public function __invoke(
        string $relationType,
        ?array $configuredAccounts = null,
    ): array
    {
        return PayrollAccountingDefaults::forRelation(
            $relationType,
            $configuredAccounts,
        );
    }

    public function forCard(string $relationType, array $accounts, bool $statutoryPartner): array
    {
        $result = $this($relationType, $accounts);
        $result['gross_credit'] = PayrollAccountingDefaults::relationGrossCredit(
            $relationType,
            $accounts,
            $accounts,
            ['statutory_partner' => $statutoryPartner],
        );

        if (!array_any(
            PayrollAccountingDefaults::INSURANCE_DETAIL_ACCOUNTS,
            static fn (string $key): bool => PayrollAccountingDefaults::snapshotAllowsSplit($accounts, $key),
        )) {
            return $result;
        }

        $group = PayrollInsuranceAccounts::group($result['gross_credit']);
        foreach (['social', 'health'] as $kind) {
            $result['insurance']['employee_' . $kind] = [
                'debit' => $result['gross_credit'],
                'credit' => PayrollInsuranceAccounts::credit($accounts, $kind, $group),
            ];
        }
        foreach (['social', 'health'] as $kind) {
            $result['insurance']['employer_' . $kind] = [
                'debit' => PayrollInsuranceAccounts::debit($accounts, $kind),
                'credit' => PayrollInsuranceAccounts::credit($accounts, $kind, 'employer'),
            ];
        }

        return $result;
    }
}
