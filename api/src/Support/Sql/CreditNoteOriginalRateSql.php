<?php

declare(strict_types=1);

namespace MyInvoice\Support\Sql;

use MyInvoice\Support\ExchangeRateDate;

/**
 * Jediný zdroj pravdy pro kurz vydaného dobropisu s vazbou na opravovaný doklad.
 *
 * Oprava základu daně podle § 42 odst. 1 písm. a) nebo b) ZDPH se přepočítává kurzem
 * „platným ke dni vzniku povinnosti přiznat daň u původního zdanitelného plnění"
 * (§ 42 odst. 7 písm. a) bod 1), oprava daňového dokladu k přijaté platbě kurzem platným
 * ke dni přijetí úplaty (§ 42 odst. 7 písm. b) bod 2). Obojí je kurz uložený na
 * opravovaném dokladu: daňový doklad k přijaté platbě má DUZP ke dni přijetí platby,
 * takže jeho kurz je kurzem úplaty. Kurz ČNB ke dni dobropisu by změnil korunový
 * základ i daň opravy.
 *
 * Vazba platí jen pro dobropis (`invoice_type = 'credit_note'`) k běžné faktuře nebo
 * daňovému dokladu k přijaté platbě ve STEJNÉ měně. Nemá-li opravovaný doklad kurz,
 * hledá se kurz k JEHO rozhodnému dni, ne ke dni dobropisu. Ostatní doklady (dobropis
 * bez vazby, jiná měna) dál berou kurz ke svému rozhodnému dni ({@see ExchangeRateDate}).
 *
 * Kurz prvního pracovního dne roku, ve kterém nastal důvod opravy (§ 42 odst. 7 písm. a)
 * bod 2), jde jen u souhrnného opravného dokladu podle § 45 odst. 4; ten se zadává ručním
 * kurzem na dokladu.
 */
final class CreditNoteOriginalRateSql
{
    /** Typy opravovaného dokladu, jejichž kurz dobropis přebírá. */
    public const ORIGINAL_TYPES = ['invoice', 'tax_document'];

    /**
     * `LEFT JOIN` opravovaného dokladu. Řádek `$original` je NULL, když se kurz ani rozhodný
     * den opravovaného dokladu nepřebírá. Kurz samotný se přebírá jen kladný.
     *
     * @param string $credit alias tabulky `invoices` dobropisu
     * @param string $original alias, pod kterým se připojí opravovaný doklad
     */
    public static function joinSql(string $credit = 'i', string $original = 'o'): string
    {
        $types = "'" . implode("', '", self::ORIGINAL_TYPES) . "'";

        return "LEFT JOIN invoices {$original}"
            . " ON {$credit}.invoice_type = 'credit_note'"
            . " AND {$original}.id = {$credit}.parent_invoice_id"
            . " AND {$original}.supplier_id = {$credit}.supplier_id"
            . " AND {$original}.currency_id = {$credit}.currency_id"
            . " AND {$original}.invoice_type IN ({$types})";
    }

    /**
     * Rozhodný den kurzu dokladu: u dobropisu s přebíraným kurzem rozhodný den
     * opravovaného dokladu, jinak vlastní. Vyžaduje {@see joinSql()} se stejnými aliasy.
     */
    public static function rateDateSql(string $credit = 'i', string $original = 'o'): string
    {
        return 'COALESCE(' . ExchangeRateDate::invoiceSql($original) . ', ' . ExchangeRateDate::invoiceSql($credit) . ')';
    }
}
