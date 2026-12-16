<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll;

final class PayrollTaxDeclarationSignatureDatesException extends \DomainException
{
    /** @param array<string,list<string>> $fields */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus,
        public readonly array $fields = [],
    ) {
        parent::__construct($message);
    }
}
