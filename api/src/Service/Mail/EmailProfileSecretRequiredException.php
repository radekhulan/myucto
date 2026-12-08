<?php

declare(strict_types=1);

namespace MyInvoice\Service\Mail;

/**
 * Uložené SMTP/IMAP tajemství e-mailového profilu nelze použít pro změněný cíl
 * (server, port, šifrování, uživatel, typ ověření) ani se slabší kontrolou TLS.
 * `field` říká, které pole musí uživatel vyplnit znovu.
 */
final class EmailProfileSecretRequiredException extends \InvalidArgumentException
{
    public const CODE = 'secret_required';

    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}
