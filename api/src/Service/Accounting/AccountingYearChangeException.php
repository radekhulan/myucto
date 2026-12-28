<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting;

/** Změnu účetního roku nebo vstup do likvidace nejde provést. */
final class AccountingYearChangeException extends \DomainException
{
    /** @param array<string,mixed> $extra */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 409,
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }
}
