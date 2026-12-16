<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Payment;

final class PayrollEvidenceUnavailable extends \DomainException
{
    /** @param array<string,int|string|null> $details */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $details,
    ) {
        parent::__construct($message);
    }
}
