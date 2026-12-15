<?php

declare(strict_types=1);

namespace MyInvoice\Repository\Payroll;

/**
 * Skutečný nástup nejde opravit — měsíc, kterého se oprava týká, pokrývá
 * schválená nebo uzavřená mzda. Nese období nejstaršího takového běhu, aby
 * hláška řekla, KTERÝ běh je nutné nejdřív otevřít k opravě.
 */
final class PayrollActualStartSettledException extends \DomainException
{
    public function __construct(public readonly string $settledPeriod)
    {
        parent::__construct(sprintf(
            'Skutečný nástup nejde opravit - za období %d/%d je mzda tohoto vztahu schválená nebo uzavřená. '
            . 'V Mzdových bězích u tohoto měsíce (a u dalších schválených měsíců mezi starým a novým nástupem) '
            . 'vyžádejte opravu, potom nástup opravte a v opravě mzdu přepočítejte tlačítkem Obnovit podklady.',
            (int) substr($settledPeriod, 5, 2),
            (int) substr($settledPeriod, 0, 4),
        ));
    }
}
