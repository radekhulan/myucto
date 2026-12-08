<?php

declare(strict_types=1);

namespace MyInvoice\Service\Report;

/**
 * Náhled vyrovnání DPH, podle kterého uživatel vybíral, už neodpovídá datům (přibyl doklad,
 * objevilo se cizí vyrovnání, posunul se zámek). Zápis se odvolá celý a klient si načte nový.
 */
final class VatClearingPreviewChanged extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Náhled vyrovnání DPH se mezitím změnil. Zkontrolujte nový náhled a zapište znovu.');
    }
}
