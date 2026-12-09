<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Setup;

/**
 * Žádný z vybraných návrhů nejde schválit. Nese důvody po jednotlivých návrzích,
 * aby je obrazovka ukázala u konkrétních řádků místo jedné obecné chyby.
 */
final class AccountingSetupApprovalException extends \RuntimeException
{
    /** @param list<array<string,mixed>> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct((string) ($errors[0]['code'] ?? 'proposal_selection_invalid'));
    }
}
