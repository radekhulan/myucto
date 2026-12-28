<?php

declare(strict_types=1);

namespace MyInvoice\Service\TaxEvidence;

/** Neplatné údaje uzávěrky daňové evidence, `fields` jsou cesty ve vstupu (`adjustments.0.amount`) => hláška. */
final class InvalidAnnualClosingException extends \DomainException
{
    /** @param array<string,string> $fields */
    public function __construct(public readonly array $fields)
    {
        parent::__construct('Uzávěrka se neuložila, zkontrolujte označená pole');
    }
}
