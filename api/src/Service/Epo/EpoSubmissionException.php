<?php

declare(strict_types=1);

namespace MyInvoice\Service\Epo;

use MyInvoice\Service\Tax\Return\TaxReturnBusy;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Service\Tax\Return\IncomeTaxSubmissionGate;

final class EpoSubmissionException extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    /**
     * Souběh zámků před odesláním přiznání k dani z příjmů, u ostatních formulářů null. Po odeslání ho nepoužívej: hláška tvrdí, že se akce neprovedla.
     */
    public static function busy(\Throwable $failure, string $formCode): ?self
    {
        return IncomeTaxSubmissionGate::covers($formCode) && TransactionFailure::lockConflict($failure)
            ? new self(TaxReturnBusy::CODE, TaxReturnBusy::MESSAGE, 409)
            : null;
    }
}
