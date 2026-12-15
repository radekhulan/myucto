<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock\ReceiptImport;

/**
 * Příjem dodávky ze souboru nelze provést (neplatný profil, soubor, náhled nebo hlavička).
 * Kód chyby jde do UI jako `stock.receipt_import.error.<kód>`, `$details` nese podklady
 * k hlášce (sloupce, řádky, karty). Chyby jednotlivých řádků nejsou výjimky, vrací je náhled.
 */
final class ReceiptImportException extends \RuntimeException
{
    /** @param array<string,mixed> $details */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 422,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }
}
