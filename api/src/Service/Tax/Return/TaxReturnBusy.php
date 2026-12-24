<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

/** Kód a hláška souběžné změny podkladů přiznání. HTTP odpověď z ní dělá `TaxReturnBusyResponse`. */
final class TaxReturnBusy
{
    public const CODE = 'tax_return_busy';

    public const MESSAGE = 'Podklady přiznání právě mění jiná operace, akce se proto neprovedla. Zkuste ji za chvíli znovu.';
}
