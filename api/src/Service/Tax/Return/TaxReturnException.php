<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

/**
 * Doménová výjimka přiznání k dani z příjmů (Epic DP, issue #18) — nese strojový
 * kód a HTTP status pro mapování na Json::error v Action vrstvě. `fields` říká, ke kterým
 * vstupům chyba patří (klíč `seznam.pořadí.pole` od nuly => česká hláška z ErrorCatalog).
 */
final class TaxReturnException extends \RuntimeException
{
    /** @param array<string,string> $fields */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 422,
        ?\Throwable $previous = null,
        public readonly array $fields = [],
    ) {
        parent::__construct($message, 0, $previous);
    }
}
