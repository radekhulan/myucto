<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting;

use MyInvoice\Repository\PostingRuleRepository;

final class DocumentRoundingAccounts
{
    private const LOSS = 'invoice.rounding.loss';
    private const GAIN = 'invoice.rounding.gain';

    public static function validationError(string $key, ?string $debit, ?string $credit): ?string
    {
        return match (strtolower($key)) {
            self::LOSS => $credit === null && str_starts_with($debit ?? '', '5')
                ? null : 'Zaokrouhlení do nákladů vyžaduje pouze účet třídy 5 na straně MD.',
            self::GAIN => $debit === null && str_starts_with($credit ?? '', '6')
                ? null : 'Zaokrouhlení do výnosů vyžaduje pouze účet třídy 6 na straně Dal.',
            default => null,
        };
    }

    public static function resolve(
        PostingRuleRepository $rules,
        int $supplierId,
        bool $loss,
        ?AccountingRoleProfile $profile = null,
    ): string {
        $key = $loss ? self::LOSS : self::GAIN;
        $rule = $rules->resolve($supplierId, $key);
        if (($rule['supplier_id'] ?? null) === null) {
            return ($profile ?? new AccountingRoleProfile())->account($loss ? 'rounding.loss' : 'rounding.gain');
        }
        $error = self::validationError($key, $rule['debit_account_code'], $rule['credit_account_code']);
        if ($error !== null) {
            throw new PostingException('invalid_rounding_rule', $error);
        }

        return $rule[$loss ? 'debit_account_code' : 'credit_account_code'];
    }
}
