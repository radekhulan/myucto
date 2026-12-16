<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Absence;

final class PayrollAbsenceDecisionException extends \InvalidArgumentException
{
    public function __construct(public readonly string $reasonCode, string $message)
    {
        parent::__construct($message);
    }
}
