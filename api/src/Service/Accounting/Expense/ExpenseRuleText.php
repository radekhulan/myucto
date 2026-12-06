<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Expense;

use MyInvoice\Service\Accounting\PostingException;

final class ExpenseRuleText
{
    private const MAX_LENGTH = 120;
    private const LABELS = [
        'name' => 'Název pravidla',
        'vendor_name_contains' => 'Fragment názvu dodavatele',
        'description_contains' => 'Fragment textu položky',
    ];

    public static function normalize(string $field, mixed $value, array $context = []): ?string
    {
        $text = trim((string) ($value ?? ''));
        if ($text === '') {
            return null;
        }
        $length = mb_strlen($text);
        if ($length > self::MAX_LENGTH) {
            throw new PostingException(
                'value_too_long',
                sprintf('%s může mít nejvýš %d znaků, zadáno %d. Zkraťte ho na charakteristickou část textu.', self::LABELS[$field], self::MAX_LENGTH, $length),
                422,
                ['field' => $field, 'max_length' => self::MAX_LENGTH, 'length' => $length] + $context,
            );
        }
        return $text;
    }
}
