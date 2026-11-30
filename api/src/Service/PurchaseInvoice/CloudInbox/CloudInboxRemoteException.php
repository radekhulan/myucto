<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice\CloudInbox;

final class CloudInboxRemoteException extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, public readonly int $httpStatus = 0)
    {
        parent::__construct($errorCode);
    }
}
