<?php

declare(strict_types=1);

namespace MyInvoice\Support\Sql;

/**
 * Úhrada dokladu pokladním dokladem se znaménkem a v měně dokladu.
 *
 * `cash_documents.total_amount` je vždy kladné a v Kč (i u valutové pokladny), směr nese
 * `doc_type` a cizí částku `amount_foreign`. U přijatého dokladu výdej hradí a příjem je
 * vratka od dodavatele, u vydaného naopak. Dobropis má zápornou částku k úhradě, takže
 * jeho příjem (u vydaného výdej) vyjde záporně a kryje ho: podíl úhrady se počítá
 * z částky vynásobené znaménkem dokladu, nikdy z absolutní hodnoty.
 */
final class CashSettledAmountSql
{
    /**
     * @param string $cd          alias `cash_documents`
     * @param string $doc         alias `purchase_invoices` ('' = bez aliasu)
     * @param string $docCurrency alias `currencies` měny dokladu
     */
    public static function purchase(string $cd, string $doc, string $docCurrency): string
    {
        return self::purchaseSign($cd) . "\n                * " . self::inDocumentCurrency($cd, $doc, $docCurrency);
    }

    /**
     * @param string $cd          alias `cash_documents`
     * @param string $doc         alias `invoices` ('' = bez aliasu)
     * @param string $docCurrency alias `currencies` měny dokladu
     */
    public static function sale(string $cd, string $doc, string $docCurrency): string
    {
        return "(CASE WHEN {$cd}.doc_type = 'out' THEN -1 ELSE 1 END)\n                * " . self::inDocumentCurrency($cd, $doc, $docCurrency);
    }

    public static function purchaseSign(string $cd): string
    {
        return "(CASE WHEN {$cd}.doc_type = 'in' THEN -1 ELSE 1 END)";
    }

    private static function inDocumentCurrency(string $cd, string $doc, string $docCurrency): string
    {
        $d = $doc === '' ? '' : $doc . '.';

        return "(CASE WHEN {$cd}.settled_document_amount IS NOT NULL THEN {$cd}.settled_document_amount
                        WHEN UPPER({$docCurrency}.code) = 'CZK' AND UPPER({$cd}.currency_code) = 'CZK' THEN {$cd}.total_amount
                        WHEN UPPER({$cd}.currency_code) = UPPER({$docCurrency}.code) THEN COALESCE({$cd}.amount_foreign, {$cd}.total_amount)
                        WHEN {$d}exchange_rate > 0 THEN ROUND({$cd}.total_amount / {$d}exchange_rate, 2)
                        ELSE {$cd}.total_amount END)";
    }
}
