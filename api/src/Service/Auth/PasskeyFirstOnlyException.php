<?php

declare(strict_types=1);

namespace MyInvoice\Service\Auth;

/**
 * Registraci potvrdil způsob (heslo, záložní kód, metoda mimo politiku MFA), který
 * stačí jen na první přístupový klíč účtu, ale účet už aktivní klíč má.
 */
final class PasskeyFirstOnlyException extends \DomainException
{
    public const CODE = 'passkey_confirmation_insufficient';
    public const MESSAGE = 'Další přístupový klíč potvrďte stávajícím přístupovým klíčem nebo kódem z ověřovací aplikace. '
        . 'Heslo ani záložní kód na to nestačí, platí jen pro první klíč účtu.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
