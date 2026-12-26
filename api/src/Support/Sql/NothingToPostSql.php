<?php

declare(strict_types=1);

namespace MyInvoice\Support\Sql;

/**
 * Vydaná faktura, která nemá co zaúčtovat: základ, daň i součet jsou nula a nečerpá zálohu
 * (`supplier.allow_zero_invoices`). Do deníku nikdy nepůjde, takže nepatří ani mezi doklady
 * k zaúčtování. Vyúčtování zálohy na nulu sem nespadá, to předpis výnosu nese
 * ({@see \MyInvoice\Service\Accounting\PostingService::buildFromInvoice()}). Doklad bez položek
 * taky ne: ten je vadný a má se dál hlásit.
 *
 * Argument je alias (nebo jméno) tabulky `invoices`, nikdy uživatelský vstup.
 */
final class NothingToPostSql
{
    public static function issued(string $invoice): string
    {
        if (preg_match('/^[a-z_][a-z0-9_]*$/D', $invoice) !== 1) {
            throw new \InvalidArgumentException('Neplatný alias.');
        }
        return "({$invoice}.invoice_type = 'invoice' AND {$invoice}.parent_invoice_id IS NULL"
            . " AND {$invoice}.total_without_vat = 0 AND {$invoice}.total_vat = 0 AND {$invoice}.total_with_vat = 0"
            . " AND EXISTS (SELECT 1 FROM invoice_items ntp WHERE ntp.invoice_id = {$invoice}.id)"
            . " AND NOT EXISTS (SELECT 1 FROM invoice_items ntp WHERE ntp.invoice_id = {$invoice}.id AND ntp.advance_invoice_id IS NOT NULL))";
    }
}
