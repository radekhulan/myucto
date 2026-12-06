<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\AccountingDocument;

/** Doklad pro stranu „Účetní doklad" neexistuje nebo patří jiné firmě. */
final class AccountingDocumentNotFound extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Doklad nenalezen.');
    }
}
