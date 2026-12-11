<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\BadDebt;

/**
 * Odmítnutý úkon v evidenci § 74b (výběr dokladů, označení mimo MyÚčto, vrácení označení).
 * Nese kód chyby a HTTP stav pro odpověď API; text říká uživateli, jak pokračovat.
 */
final class Section74bException extends \RuntimeException
{
    /**
     * @param array<string,mixed> $details
     */
    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly int $httpStatus = 422,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }
}
