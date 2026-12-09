<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Setup;

use MyInvoice\Service\Accounting\Bank\BankMessageNormalizer;

/**
 * Stabilní otisk návrhu asistenta: stejné pravidlo dostane stejný otisk i v dalším běhu,
 * přestože se mezitím změní počty, částky, priorita nebo ukázkové pohyby. Podle otisku
 * se pozná návrh, který účetní už zamítla, a znovu se nenabízí.
 */
final class AccountingSetupProposalSignature
{
    /** @param array<string,mixed> $proposal */
    public static function expense(array $proposal): string
    {
        return self::hash('expense', [
            (int) ($proposal['vendor_client_id'] ?? 0),
            self::text($proposal['vendor_name_contains'] ?? null),
            self::text($proposal['description_contains'] ?? null),
            (string) ($proposal['expense_kind'] ?? ''),
            trim((string) ($proposal['target_account_code'] ?? '')),
        ]);
    }

    /** @param array<string,mixed> $proposal */
    public static function bank(array $proposal): string
    {
        return self::hash('bank', [
            (string) ($proposal['direction'] ?? ''),
            (string) ($proposal['counterparty_account'] ?? ''),
            (string) ($proposal['counterparty_bank'] ?? ''),
            (string) ($proposal['variable_symbol'] ?? ''),
            self::text($proposal['message_contains'] ?? null),
            trim((string) ($proposal['debit_account_code'] ?? '')),
            trim((string) ($proposal['credit_account_code'] ?? '')),
        ]);
    }

    /** @param array<string,mixed> $proposal */
    public static function chartAccount(array $proposal): string
    {
        return self::hash('chart', [
            trim((string) ($proposal['account_code'] ?? '')),
            trim((string) ($proposal['parent_account_code'] ?? '')),
        ]);
    }

    /** @param array<string,mixed> $proposal */
    public static function postingRule(array $proposal): string
    {
        return self::hash('posting', [
            (string) ($proposal['rule_key'] ?? ''),
            trim((string) ($proposal['debit_account_code'] ?? '')),
            trim((string) ($proposal['credit_account_code'] ?? '')),
        ]);
    }

    private static function text(mixed $value): string
    {
        return BankMessageNormalizer::normalizeKeepDigits((string) ($value ?? ''));
    }

    /** @param list<int|string> $parts */
    private static function hash(string $type, array $parts): string
    {
        return hash('sha256', $type . '|' . implode('|', $parts));
    }
}
