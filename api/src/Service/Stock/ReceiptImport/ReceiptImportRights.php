<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock\ReceiptImport;

/**
 * Práva volajícího pro příjem dodávky ze souboru. Rozhoduje o nich akce přes
 * {@see \MyInvoice\Security\RequestAuthorization}; služba je jen uplatní na řádky.
 */
final readonly class ReceiptImportRights
{
    public function __construct(
        /** Zakládat a doplňovat skladové karty a nabídky dodavatele (`stock.items.write`). */
        public bool $canWriteCards,
        /** Zakládat výrobce a hodnoty parametrů v číselnících e-shopu (`eshop.write`). */
        public bool $canWriteCodebooks,
    ) {}
}
