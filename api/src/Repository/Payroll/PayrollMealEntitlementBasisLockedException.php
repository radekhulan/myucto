<?php

declare(strict_types=1);

namespace MyInvoice\Repository\Payroll;

final class PayrollMealEntitlementBasisLockedException extends \DomainException
{
    public function __construct(public readonly string $periodStart)
    {
        parent::__construct(
            'Režim nároku na stravování nelze změnit, protože zaměstnanec má '
            . 'schválený příspěvek s aktivním čerpáním za ' . substr($periodStart, 0, 7)
            . '. Zvolte účinnost mimo toto období nebo příspěvek stornujte.',
        );
    }
}
