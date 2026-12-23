<?php

declare(strict_types=1);

namespace MyInvoice\Service\Epo;

use MyInvoice\Action\Tax\Return\TaxReturnBusyResponse;
use MyInvoice\Infrastructure\Database\TransactionFailure;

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
     * Souběh zámků před odesláním. Po odeslání ho nepoužívej: hláška tvrdí, že se akce neprovedla.
     */
    public static function busy(\Throwable $failure): ?self
    {
        return TransactionFailure::lockConflict($failure)
            ? new self(TaxReturnBusyResponse::CODE, TaxReturnBusyResponse::MESSAGE, 409)
            : null;
    }
}
