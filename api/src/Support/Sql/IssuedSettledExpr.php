<?php

declare(strict_types=1);

namespace MyInvoice\Support\Sql;

/**
 * Uhrazená část vydaného dokladu v měně dokladu a ve velikosti (u dobropisu proti absolutní
 * hodnotě). Protějšek {@see PurchaseSettledExpr} pro vydanou stranu.
 *
 * `invoice_payments` nese jen kladné úhrady ve směru dokladu. Vrácené peníze (odchozí pohyb
 * nebo výdejový doklad k faktuře, příchozí k dobropisu) v ní řádek nemají, drží je jen
 * párování pohybu nebo vazba pokladního dokladu; tady se odečtou. Starší převody zapsaly
 * i takovou vratku jako kladnou úhradu, její směr proto určí pohyb, na který je navázaná.
 *
 * Výjimkou je doklad odečtený v hromadné platbě (dobropis stržený z úhrady faktur): peníze šly
 * proti jeho směru, ale vyrovnaný je ({@see nettedSql()}).
 */
final class IssuedSettledExpr
{
    /**
     * Jde pohyb proti směru dokladu? NULL u úhrady bez pohybu.
     *
     * @param string $doc          alias `invoices`
     * @param string $signedAmount částka pohybu se znaménkem (příchozí kladná)
     */
    public static function refundSql(string $doc, string $signedAmount): string
    {
        return "(({$signedAmount}) < 0) <> ({$doc}.total_with_vat < 0)";
    }

    /**
     * Je doklad, proti jehož směru pohyb jde, odečtený v hromadné platbě? Pozná se podle toho, že
     * doklady ve směru pohybu dávají víc než pohyb sám. Vratku od odečtu jinak odlišit nejde.
     *
     * @param string $transactionId výraz s ID bankovního pohybu
     */
    public static function nettedSql(string $transactionId): string
    {
        return "COALESCE((SELECT SUM(npm.amount) > MAX(ABS(nbt.amount)) + 0.01
                            FROM payment_matches npm
                            JOIN bank_transactions nbt ON nbt.id = npm.bank_transaction_id
                            LEFT JOIN invoices ni ON ni.id = npm.invoice_id
                            LEFT JOIN purchase_invoices npi ON npi.id = npm.purchase_invoice_id
                           WHERE npm.bank_transaction_id = {$transactionId}
                             AND (COALESCE(ni.total_with_vat, -npi.total_with_vat) < 0) = (nbt.amount < 0)), 0)";
    }

    /**
     * Se `$asOf` obsahuje TŘI placeholdery rozhodného dne: úhrada, bankovní vratka, hotovostní vratka.
     *
     * @param string $doc alias `invoices` (v UPDATE název tabulky)
     */
    public static function paid(string $doc = 'i', bool $asOf = false): string
    {
        $on = static fn (string $column): string => $asOf ? " AND {$column} <= ?" : '';
        $linked = "COALESCE((SELECT ipbt.amount FROM bank_transactions ipbt WHERE ipbt.id = ip.bank_transaction_id),
                            (SELECT CASE WHEN ipcd.doc_type = 'out' THEN -1 ELSE 1 END FROM cash_documents ipcd
                              WHERE ipcd.supplier_id = ip.supplier_id AND ipcd.invoice_payment_id = ip.id LIMIT 1))";
        $bankAmount = "CASE WHEN rbt.currency = 'CZK' AND rcur.code <> 'CZK' AND {$doc}.exchange_rate > 0
                            THEN ROUND(rpm.amount / {$doc}.exchange_rate, 2) ELSE rpm.amount END";

        return "(COALESCE((SELECT SUM(CASE WHEN " . self::refundSql($doc, $linked) . " AND NOT " . self::nettedSql('ip.bank_transaction_id') . " THEN -ip.amount ELSE ip.amount END)
                             FROM invoice_payments ip
                            WHERE ip.supplier_id = {$doc}.supplier_id AND ip.invoice_id = {$doc}.id{$on('ip.paid_on')}), 0)
               - COALESCE((SELECT SUM(CASE WHEN " . self::nettedSql('rbt.id') . " THEN -1 ELSE 1 END * {$bankAmount})
                             FROM payment_matches rpm
                             JOIN bank_transactions rbt ON rbt.id = rpm.bank_transaction_id
                             LEFT JOIN currencies rcur ON rcur.id = {$doc}.currency_id
                            WHERE rpm.supplier_id = {$doc}.supplier_id AND rpm.invoice_id = {$doc}.id
                              AND " . self::refundSql($doc, 'rbt.amount') . "
                              AND NOT EXISTS (SELECT 1 FROM invoice_payments rip
                                               WHERE rip.bank_transaction_id = rpm.bank_transaction_id AND rip.invoice_id = rpm.invoice_id){$on('rbt.posted_at')}), 0)
               - COALESCE((SELECT SUM(ABS(" . CashSettledAmountSql::sale('rcd', $doc, 'rccur') . "))
                             FROM cash_documents rcd
                             LEFT JOIN currencies rccur ON rccur.id = {$doc}.currency_id
                            WHERE rcd.supplier_id = {$doc}.supplier_id AND rcd.invoice_id = {$doc}.id
                              AND rcd.status = 'posted' AND rcd.purpose = 'invoice_payment' AND rcd.invoice_payment_id IS NULL
                              AND " . self::refundSql($doc, "CASE WHEN rcd.doc_type = 'out' THEN -1 ELSE 1 END") . "{$on('rcd.issue_date')}), 0))";
    }

    /** Je k dokladu navázaná vratka (pohyb proti jeho směru)? */
    public static function hasRefund(string $doc = 'i'): string
    {
        return "(EXISTS (SELECT 1 FROM payment_matches hpm JOIN bank_transactions hbt ON hbt.id = hpm.bank_transaction_id
                          WHERE hpm.supplier_id = {$doc}.supplier_id AND hpm.invoice_id = {$doc}.id
                            AND " . self::refundSql($doc, 'hbt.amount') . " AND NOT " . self::nettedSql('hbt.id') . ")
                 OR EXISTS (SELECT 1 FROM cash_documents hcd
                             WHERE hcd.supplier_id = {$doc}.supplier_id AND hcd.invoice_id = {$doc}.id
                               AND hcd.status = 'posted' AND hcd.purpose = 'invoice_payment'
                               AND " . self::refundSql($doc, "CASE WHEN hcd.doc_type = 'out' THEN -1 ELSE 1 END") . '))';
    }
}
