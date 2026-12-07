<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting;

/**
 * Účetní období nelze smazat ({@see AccountingPeriodDeletion}). Nese strojový kód,
 * HTTP status a doplňující údaje pro odpověď API.
 */
final class AccountingPeriodDeletionException extends \RuntimeException
{
    /** @param array<string,mixed> $extra */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 422,
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }
}
