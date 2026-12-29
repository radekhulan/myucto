<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\AnnualSettlement;

use MyInvoice\Service\Payroll\IncomeTax\TaxIntegerMath;
use MyInvoice\Service\Payroll\IncomeTax\TaxpayerCreditEntitlement;
use MyInvoice\Service\Payroll\Migration\PayrollTakeoverTaxEvidence;

final readonly class AnnualSettlementDeclaredIncome
{
    private function __construct(
        public int $baseMinorUnits,
        public int $taxMinorUnits,
        public array $months,
    ) {}

    public static function signedMonths(array $declarations, int $year): array
    {
        return TaxpayerCreditEntitlement::signedMonths(array_filter(
            $declarations,
            static fn (array $row): bool => trim((string) ($row['evidence_reference'] ?? '')) !== '',
        ), $year);
    }

    public static function separateOnlyMonths(array $state, array $signedMonths): array
    {
        $rows = self::monthRows($state, []);
        $only = array_filter($rows, static fn (array $row): bool =>
            ($row['withholding_base_minor_units'] ?? 0) > 0 && ($row['advance_base_minor_units'] ?? null) === 0);

        return array_values(array_diff(array_keys($only), $signedMonths));
    }

    /**
     * Měsíce, ve kterých podle schválených výsledků nebyl u plátce zúčtovaný
     * žádný příjem. Měsíc bez výsledku mezi ně nepatří, o jeho příjmu se nic neví.
     */
    public static function withoutIncomeMonths(array $state): array
    {
        return array_keys(array_filter(self::monthRows($state, []), static fn (array $row): bool =>
            ($row['advance_base_minor_units'] ?? null) === 0
            && ($row['withholding_base_minor_units'] ?? null) === 0
            && ($row['bonus_qualifying_income_minor_units'] ?? 0) === 0));
    }

    public static function unroundedIncome(array $groups): ?int
    {
        $total = 0;
        foreach ($groups as $group) {
            $income = $group['unrounded_base_minor_units'] ?? null;
            if (!is_int($income) || $income < 0) {
                return null;
            }
            $total = TaxIntegerMath::add($total, $income);
        }

        return $groups === [] ? null : $total;
    }

    private static function monthRows(array $state, array $groupsByRevision): array
    {
        $rows = PayrollTakeoverTaxEvidence::openingMonthRows($state['opening_balance']);
        foreach ($state['approved_results'] as $entry) {
            $month = (int) substr($entry['period_start'], 5, 2);
            $rows[$month] = $entry['values'];
            $groups = $groupsByRevision[$entry['revision_id']] ?? [];
            $rows[$month]['unrounded_base_minor_units'] = self::unroundedIncome($groups);
        }

        return $rows;
    }

    public static function fromState(array $state, array $signedMonths, array $groupsByRevision): ?self
    {
        $included = [];
        $rows = self::monthRows($state, $groupsByRevision);
        $incomeTotal = 0;
        $taxTotal = 0;
        foreach ($signedMonths as $month) {
            $row = $rows[$month] ?? [];
            $income = $row['unrounded_base_minor_units'] ?? $row['withholding_base_minor_units'] ?? 0;
            $tax = $row['withholding_tax_minor_units'] ?? 0;
            if ($income === 0 && $tax === 0) {
                continue;
            }
            $incomeTotal = TaxIntegerMath::add($incomeTotal, $income);
            $taxTotal = TaxIntegerMath::add($taxTotal, $tax);
            $included[$month] = ['base_minor_units' => $income, 'advance_tax_minor_units' => $tax];
        }

        return $included === [] ? null : new self($incomeTotal, $taxTotal, $included);
    }
}
