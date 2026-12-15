<?php

declare(strict_types=1);

namespace MyInvoice\Http;

final class PosCatalogQuery
{
    public const int LIMIT = 48;

    /** @return list<int> */
    public static function itemIds(mixed $value): array
    {
        if ($value === null) return [];
        if (!is_string($value) || preg_match('/^[1-9][0-9]{0,14}(?:,[1-9][0-9]{0,14}){0,47}$/D', $value) !== 1) {
            throw new \InvalidArgumentException('Neplatný seznam položek pokladního katalogu.');
        }
        return array_values(array_unique(array_map('intval', explode(',', $value))));
    }

    public static function searchTerm(mixed $value): string
    {
        if (!is_string($value)) {
            throw new \InvalidArgumentException('Neplatný hledaný výraz.');
        }
        return mb_substr(trim($value), 0, 120);
    }
}
