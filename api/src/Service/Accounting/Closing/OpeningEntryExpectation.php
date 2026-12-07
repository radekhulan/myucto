<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Closing;

use MyInvoice\Service\Accounting\AccountingFrameworkService;
use MyInvoice\Service\Accounting\AccountingRoleProfile;

final class OpeningEntryExpectation
{
    public static function fromClosingLines(array $lines, float $profit, ?AccountingRoleProfile $profile = null, bool $preserveRetainedResult = false): array
    {
        $profile ??= new AccountingRoleProfile();
        $bs = [];
        $pl = [];
        // Zbytek na 701 zděděný z otevírací rozvahy se v uzavíracím zápisu projeví jako
        // nevyrovnaný 702 ({@see ClosingEntryBuilder::closingLines()}); otevření ho nese dál.
        $finalBalance = $profile->account('closing.final_balance');
        $final702Cents = 0;
        foreach ($lines as $line) {
            if ((string) $line['account_code'] === $finalBalance) {
                $cents = (int) round((float) $line['amount'] * 100);
                $final702Cents += $line['side'] === 'debit' ? $cents : -$cents;
            }
        }
        $carriedResidueCents = $profile->framework === AccountingFrameworkService::CZ_504 ? 0 : -$final702Cents;
        foreach ($lines as $line) {
            $balance = [
                'account_id' => (int) $line['account_id'],
                'account_code' => (string) $line['account_code'],
                'name' => (string) ($line['account_name'] ?? ''),
                'bal' => $line['side'] === 'credit' ? (float) $line['amount'] : -(float) $line['amount'],
            ] + array_intersect_key($line, ['dimensions' => true, 'dimension_splits' => true, 'cost_center' => true, 'project_id' => true]);
            if (in_array((string) $line['account_type'], ['revenue', 'expense'], true)) {
                $pl[] = $balance;
            } elseif (in_array((string) $line['account_type'], ['asset', 'liability', 'equity'], true)
                && ($profile->framework !== AccountingFrameworkService::CZ_504 || !$profile->isTransientAccount($balance['account_code']))) {
                if ($profile->framework === AccountingFrameworkService::CZ_504
                    || (($line['currency_code'] ?? null) !== null && $line['currency_code'] !== 'CZK')) {
                    $balance += array_intersect_key($line, ['currency_code' => true, 'amount_foreign' => true, 'fx_rate' => true]);
                }
                $bs[] = $balance;
            }
        }
        return (new ClosingEntryBuilder())->openingLines($bs, $profit, $profile, ClosingEntryBuilder::resultBalances($pl), $carriedResidueCents, $preserveRetainedResult);
    }
}
