<?php

declare(strict_types=1);

namespace MyInvoice\Service\Renumber;

/**
 * Potvrzený náhled přečíslování (`plan_hash`) už neodpovídá datům: doklad mezitím přibyl,
 * změnil se nebo ho přečísloval někdo jiný. Akce ho hlásí jako `renumber_plan_stale`
 * (409), ne jako uzavřené období: stačí načíst nový náhled a potvrdit ho znovu.
 */
final class RenumberPlanStaleException extends \DomainException
{
    public const CODE = 'renumber_plan_stale';

    public function __construct(string $message = 'Náhled přečíslování se změnil. Před potvrzením jej načtěte znovu.')
    {
        parent::__construct($message);
    }
}
