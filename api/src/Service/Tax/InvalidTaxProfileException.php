<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax;

/** Neplatné údaje daňového profilu, `fields` jsou cesty ve vstupu (`children.0.birth_date`) => hláška. */
final class InvalidTaxProfileException extends \InvalidArgumentException
{
    /** @param array<string,string> $fields */
    public function __construct(public readonly array $fields)
    {
        parent::__construct('Daňový profil se neuložil, zkontrolujte označená pole');
    }
}
