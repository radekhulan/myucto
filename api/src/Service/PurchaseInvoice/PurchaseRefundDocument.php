<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice;

/**
 * Jediný zdroj pravdy pro „přijatý doklad, na který dodavatel vrací peníze": zrcadlo
 * vydané strany ({@see \MyInvoice\Service\Invoice\RefundDocument}). Patří sem
 *   - přijatý dobropis se zápornou částkou k úhradě,
 *   - konečná faktura se zápornou částkou k úhradě: vyúčtování záloh s přeplatkem
 *     ({@see PurchaseAdvanceDeduction::assertPartialWithinInvoice()}), kde odpočty záloh
 *     převážily plnění. Přeplatek je pohledávka za dodavatelem na saldokontu faktury (321)
 *     a vrácená platba ho vyrovná.
 * Vratka je příchozí platba. Páruje ji automatické párování podle VS, ruční párování
 * i zaúčtování banky stejně jako vratku dobropisu ({@see \MyInvoice\Service\Bank\CreditRefundAllocation}).
 */
final class PurchaseRefundDocument
{
    /** @param array<string,mixed> $purchase řádek přijatého dokladu (document_kind, amount_to_pay) */
    public static function isRefundDocument(array $purchase): bool
    {
        return in_array((string) ($purchase['document_kind'] ?? ''), ['credit_note', 'invoice'], true)
            && round((float) ($purchase['amount_to_pay'] ?? 0), 2) < 0;
    }

    /** SQL protějšek {@see isRefundDocument()} nad aliasem přijatého dokladu. */
    public static function refundDocumentSql(string $alias): string
    {
        if (preg_match('/^[a-z_][a-z0-9_]*$/D', $alias) !== 1) {
            throw new \InvalidArgumentException('Neplatný alias.');
        }
        return "({$alias}.document_kind IN ('credit_note', 'invoice') AND {$alias}.amount_to_pay < 0)";
    }
}
