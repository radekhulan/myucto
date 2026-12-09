<?php

declare(strict_types=1);

namespace MyInvoice\Support\Sql;

/**
 * SQL výrazy pro pozastávku na vystavené faktuře (migrace 2409). Jediné místo, kde dotazy
 * na pohledávky (po splatnosti, upomínky, stárnutí, výhled cash flow, přehledy) zjišťují,
 * kolik a od kdy je dlužné. PHP protějšek je {@see \MyInvoice\Service\Invoice\InvoiceRetention},
 * shodu obou hlídá RetentionSqlParityTest.
 *
 * Pravidla: část „nyní" (amount_to_pay − retention_amount) je splatná k due_date, pozastávka
 * k retention_due_date (NULL = bez automatické splatnosti). Úhrady kryjí nejdřív část „nyní".
 * U dokladu bez pozastávky (retention_amount = 0) dávají výrazy stejný výsledek jako dosavadní
 * `amount_to_pay − paid_total` proti `due_date`. Splatnost pozastávky nikdy nepředchází
 * splatnosti faktury (validace), takže filtr `due_date < dnes` může zůstat na indexu a výrazy
 * níž ho jen zpřesňují.
 */
final class RetentionSql
{
    /** Neuhrazený zbytek části „nyní" (u dokladu bez pozastávky amount_to_pay − paid_total). */
    public static function outstandingNow(string $alias): string
    {
        $a = self::alias($alias);

        return "(CASE WHEN {$a}.retention_amount = 0 THEN {$a}.amount_to_pay - {$a}.paid_total
                      ELSE GREATEST(0, {$a}.amount_to_pay - {$a}.retention_amount - {$a}.paid_total) END)";
    }

    /** Neuhrazená část pozastávky (0 u dokladu bez pozastávky). */
    public static function outstandingRetention(string $alias): string
    {
        $a = self::alias($alias);

        return "LEAST({$a}.retention_amount, GREATEST(0, {$a}.amount_to_pay - {$a}.paid_total))";
    }

    /**
     * Dlužná částka po splatnosti u dokladu, který už prošel predikátem `due_date <op> dnes`
     * (a {@see overdueGuard()}). Bez pozastávky je to dosavadní `amount_to_pay − paid_total`,
     * s pozastávkou bez její části, která ještě splatná není.
     *
     * @param string $operator `<` nebo `<=` z {@see \MyInvoice\Service\Invoice\OverduePolicy::comparisonOperator()}
     * @param string $todaySql SQL výraz s dnešním datem (`CURDATE()`, literál; ne placeholder)
     */
    public static function overdueAmount(string $alias, string $operator, string $todaySql = 'CURDATE()'): string
    {
        $a = self::alias($alias);
        self::operator($operator);

        return "(CASE WHEN {$a}.retention_amount = 0 THEN {$a}.amount_to_pay - {$a}.paid_total
                      ELSE GREATEST(0, {$a}.amount_to_pay - {$a}.paid_total
                           - (CASE WHEN {$a}.retention_due_date {$operator} {$todaySql} THEN 0 ELSE {$a}.retention_amount END)) END)";
    }

    /**
     * Den, od kterého se počítá prodlení (dny po splatnosti): splatnost faktury, dokud
     * není uhrazená část „nyní", potom splatnost pozastávky.
     */
    public static function overdueSince(string $alias): string
    {
        $a = self::alias($alias);

        return "(CASE WHEN {$a}.retention_amount > 0 AND " . self::outstandingNow($alias) . " <= 0.005
                      THEN {$a}.retention_due_date ELSE {$a}.due_date END)";
    }

    /**
     * Splatnost poslední splátky dokladu: u faktury s pozastávkou splatnost pozastávky
     * (NULL = bez data, dochvilnost úhrady nejde posoudit), jinak due_date. Pro statistiky
     * dochvilnosti nad zaplacenými doklady, jejichž paid_at je den úhrady posledního zbytku.
     */
    public static function finalDueDate(string $alias): string
    {
        $a = self::alias($alias);

        return "(CASE WHEN {$a}.retention_amount > 0 THEN {$a}.retention_due_date ELSE {$a}.due_date END)";
    }

    /**
     * Zpřesnění predikátu „po splatnosti" pro doklady s pozastávkou: doklad, kterému zbývá
     * jen pozastávka ještě nesplatná (nebo bez data splatnosti), po splatnosti NENÍ. Připojuje
     * se přes AND k podmínce `due_date <op> dnes`; u dokladu bez pozastávky je vždy pravdivý.
     *
     * Pozor na placeholder: s `$todaySql = '?'` přidává do dotazu JEDEN parametr.
     */
    public static function overdueGuard(string $alias, string $operator, string $todaySql = 'CURDATE()'): string
    {
        $a = self::alias($alias);
        self::operator($operator);

        return "({$a}.retention_amount = 0
                 OR {$a}.amount_to_pay - {$a}.paid_total
                    - (CASE WHEN {$a}.retention_due_date {$operator} {$todaySql} THEN 0 ELSE {$a}.retention_amount END) > 0.005)";
    }

    /**
     * Rozpad pohledávky na dvě splátky (část „nyní" a pozastávka) pro přehledy podle
     * splatnosti (stárnutí, výhled cash flow). Připojí odvozenou tabulku `$part` s řádkem
     * 0 = část „nyní" a 1 = pozastávka; druhý řádek jen u dokladu s pozastávkou.
     */
    public static function trancheJoin(string $alias, string $part = 'rtp'): string
    {
        $a = self::alias($alias);
        $p = self::alias($part);

        return " JOIN (SELECT 0 AS part UNION ALL SELECT 1) {$p} ON ({$p}.part = 0 OR {$a}.retention_amount > 0)";
    }

    /** Splatnost splátky z {@see trancheJoin()}; NULL = pozastávka bez data splatnosti. */
    public static function trancheDueDate(string $alias, string $part = 'rtp'): string
    {
        $a = self::alias($alias);
        $p = self::alias($part);

        return "(CASE WHEN {$p}.part = 1 THEN {$a}.retention_due_date ELSE {$a}.due_date END)";
    }

    /** Neuhrazená částka splátky z {@see trancheJoin()}. */
    public static function trancheOutstanding(string $alias, string $part = 'rtp'): string
    {
        $p = self::alias($part);

        return "(CASE WHEN {$p}.part = 1 THEN " . self::outstandingRetention($alias)
            . ' ELSE ' . self::outstandingNow($alias) . ' END)';
    }

    /**
     * Vyřadí uhrazené splátky dokladu s pozastávkou (uhrazená část „nyní" nebo pozastávka).
     * U dokladu bez pozastávky nic nemění, tam platí dosavadní filtry volajícího.
     */
    public static function trancheOpen(string $alias, string $part = 'rtp'): string
    {
        $a = self::alias($alias);

        return "({$a}.retention_amount = 0 OR " . self::trancheOutstanding($alias, $part) . ' > 0.005)';
    }

    /** Doklad s neuhrazenou pozastávkou (filtr „otevřené pozastávky"). */
    public static function openRetention(string $alias): string
    {
        $a = self::alias($alias);

        return "({$a}.retention_amount > 0
                 AND {$a}.invoice_type = 'invoice'
                 AND {$a}.status IN ('issued', 'sent', 'reminded')
                 AND {$a}.amount_to_pay - {$a}.paid_total > 0.005)";
    }

    private static function alias(string $alias): string
    {
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $alias) !== 1) {
            throw new \InvalidArgumentException('Neplatný alias tabulky.');
        }

        return $alias;
    }

    private static function operator(string $operator): void
    {
        if (!in_array($operator, ['<', '<='], true)) {
            throw new \InvalidArgumentException('Neplatný operátor splatnosti.');
        }
    }
}
