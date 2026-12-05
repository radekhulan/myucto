<?php

declare(strict_types=1);

namespace MyInvoice\Repository\Payroll;

final class PayrollPersonProfileIncompleteException extends \InvalidArgumentException
{
    /** @param non-empty-list<string> $missingSections */
    public function __construct(public readonly array $missingSections, string $message)
    {
        parent::__construct($message);
    }
}
