<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payment;

final class VatPaymentReviewRequired extends \RuntimeException
{
    public function __construct(public readonly array $rows)
    {
        parent::__construct('Zkontrolujte rizikové platby a potvrďte postup u každého dokladu.');
    }
}
