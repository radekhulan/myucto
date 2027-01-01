<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank;

/** Hledání v bankovních pohybech: protistrana, zpráva, protiúčet, variabilní symbol a částka. */
final class BankTransactionSearch
{
    private const MAX_LENGTH = 100;

    /** @return array{0:string, 1:list<mixed>} podmínka nad aliasem `bt` a parametry; prázdný dotaz = prázdná podmínka */
    public static function sql(mixed $query): array
    {
        $q = is_string($query) ? mb_substr(trim($query), 0, self::MAX_LENGTH) : '';
        if ($q === '') {
            return ['', []];
        }
        // Escape wildcardů, ať uživatelský vstup nedělá slow-query ani nečekanou shodu.
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $amount = BankAmountSearch::normalize($q);
        $sql = '(bt.counterparty_name LIKE ? OR bt.description LIKE ? OR bt.counterparty_account LIKE ? OR bt.variable_symbol LIKE ?'
            . ($amount !== null ? ' OR ABS(bt.amount) = CAST(? AS DECIMAL(18,2))' : '') . ')';

        return [$sql, [$like, $like, $like, $like, ...($amount !== null ? [$amount] : [])]];
    }
}
