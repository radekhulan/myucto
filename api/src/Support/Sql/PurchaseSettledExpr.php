<?php

declare(strict_types=1);

namespace MyInvoice\Support\Sql;

use MyInvoice\Service\Bank\FxPaymentSettlement;

/**
 * Jediný zdroj pravdy pro otázku „kolik je na PŘIJATÉ faktuře už uhrazeno".
 *
 * Vydaná faktura má `paid_total` — jeden sloupec, který drží všechny kanály úhrady.
 * Přijatá ho NEMÁ: úhrada k ní visí ve čtyřech různých tabulkách podle toho, kudy přišla:
 *
 *   - **banka** — `payment_matches.purchase_invoice_id` (spárovaná bankovní transakce),
 *   - **pokladna** — `cash_documents.purchase_invoice_id` ve stavu `posted`
 *     (výdej úhradu zvyšuje, vratka `doc_type='in'` ji snižuje),
 *   - **vzájemný zápočet** — `offset_agreement_items` u dohody ve stavu `confirmed`
 *     ({@see \MyInvoice\Service\Accounting\OffsetService}, dvojice FV ↔ PF),
 *   - **zápočet proti účtu** — `invoice_settlements` ve stavu `confirmed`
 *     ({@see \MyInvoice\Service\Accounting\InvoiceSettlementService}, 321 MD / zvolený účet D),
 *   - **zápočet dobropisu** — `credit_note_offsets` na opravované faktuře
 *     ({@see \MyInvoice\Service\Invoice\CreditNoteOffsetService}, bez účetního zápisu:
 *     dobropis sám už 321 snížil),
 *   - **mimo evidenci** — `settled_outside_amount` u dokladu převzatého z jiného programu
 *     (úhrada v nepřevedeném roce, nenavázaný zápočet; v deníku už je).
 *
 * Všechno se sčítá v MĚNĚ DOKLADU, stejně jako `amount_to_pay`, proti kterému se zbytek
 * počítá. Zápočty se v ní evidují přímo. Banka a pokladna ne: `payment_matches.amount`
 * drží částku v měně TRANSAKCE a pokladní doklad v měně pokladny. Dokud se to sčítalo
 * napřímo, korunová úhrada eurové faktury vypadala jako mnohonásobný přeplatek a eurová
 * úhrada korunové faktury skoro jako nic ({@see bankAmountSql()}).
 *
 * Pokladna tu dřív nebyla s odůvodněním, že hotovostní úhrada je vždy v plné výši a doklad
 * rovnou překlopí na `paid`. Ruční pokladní doklad ale částečnou úhradu umí a ptá se na
 * zbytek i doklad ve stavu `paid` (sloupec „Zbývá uhradit" v seznamu), takže bez ní by
 * hotově zaplacená faktura svítila jako celá neuhrazená.
 */
final class PurchaseSettledExpr
{
    /**
     * Skalární SQL výraz se součtem už uhrazené části přijaté faktury v měně dokladu.
     *
     * Parametry `exclude*` slouží přepočtu při ZMĚNĚ daného dokladu — potvrzovaná dohoda,
     * rušený zápočet, přepárovaný pohyb nebo přepočítávaný pokladní doklad se nesmí počítat
     * proti sobě. Jde o čísla (int), takže se do SQL vkládají literálem; žádná uživatelská
     * hodnota se tudy nedostane. `currentRead` v otevřené transakci čte a zamyká
     * aktuální úhrady i při starším snímku REPEATABLE READ.
     *
     * @param string $alias      alias tabulky `purchase_invoices` v okolním dotazu
     * @param int    $excludeAgreementId  ID dohody o zápočtu, kterou vynechat (0 = žádnou)
     * @param int    $excludeSettlementId ID zápočtu proti účtu, který vynechat (0 = žádný)
     */
    public static function settled(
        string $alias = 'pi',
        int $excludeAgreementId = 0,
        int $excludeSettlementId = 0,
        int $excludeBankTransactionId = 0,
        int $excludeCashDocumentId = 0,
        bool $currentRead = false,
    ): string {
        $a = $alias === '' ? '' : $alias . '.';

        return sprintf(
            'COALESCE((SELECT SUM(%7$s) FROM payment_matches pm
                         LEFT JOIN bank_transactions pmbt ON pmbt.id = pm.bank_transaction_id
                         LEFT JOIN bank_statements pmbs ON pmbs.id = pmbt.statement_id
                         LEFT JOIN currencies pmdc ON pmdc.id = %1$scurrency_id
                        WHERE pm.supplier_id = %1$ssupplier_id AND pm.purchase_invoice_id = %1$sid
                          AND (%6$d = 0 OR pm.bank_transaction_id <> %6$d)%11$s), 0)
           + COALESCE((SELECT SUM(%9$s) FROM cash_documents pcd
                         LEFT JOIN currencies pcdc ON pcdc.id = %1$scurrency_id
                        WHERE pcd.supplier_id = %1$ssupplier_id AND pcd.purchase_invoice_id = %1$sid
                          AND pcd.status = %8$s AND pcd.id <> %10$d%11$s), 0)
           + COALESCE((SELECT SUM(oi.amount) FROM offset_agreement_items oi
                        JOIN offset_agreements oa ON oa.id = oi.agreement_id AND oa.status = %2$s
                       WHERE oi.supplier_id = %1$ssupplier_id AND oi.doc_type = %3$s
                         AND oi.doc_id = %1$sid AND oa.id <> %4$d%11$s), 0)
           + COALESCE((SELECT SUM(s.amount) FROM invoice_settlements s
                       WHERE s.supplier_id = %1$ssupplier_id AND s.doc_type = %3$s
                         AND s.doc_id = %1$sid AND s.status = %2$s AND s.id <> %5$d%11$s), 0)
           + COALESCE((SELECT SUM(cno.amount) FROM credit_note_offsets cno
                       WHERE cno.supplier_id = %1$ssupplier_id AND cno.doc_type = %3$s
                         AND cno.invoice_id = %1$sid%11$s), 0)
           + %1$ssettled_outside_amount',
            $a,
            "'confirmed'",
            "'purchase_invoice'",
            $excludeAgreementId,
            $excludeSettlementId,
            $excludeBankTransactionId,
            self::bankAmountSql('pm', 'pmbt', 'pmbs', $alias, 'pmdc'),
            "'posted'",
            self::cashAmountSql('pcd', $alias, 'pcdc'),
            $excludeCashDocumentId,
            $currentRead ? ' FOR UPDATE' : '',
        );
    }

    /**
     * Částka jednoho bankovního párování (`payment_matches`) převedená do MĚNY DOKLADU.
     *
     *   - Stejná měna transakce a dokladu → částka párování, jak je.
     *   - Pohyb s původní částkou v měně dokladu (banka u karetní platby uvádí, kolik
     *     dolarů z korunového účtu odešlo) → ta částka. Je to skutečná úhrada v měně
     *     dokladu, přepočet kurzem dokladu by z ní dělal přeplatek nebo nedoplatek.
     *   - Korunový pohyb k cizoměnovému dokladu → úhrada CELÉHO nominálu, pokud se pohyb
     *     vejde do kurzové tolerance ({@see FxPaymentSettlement::matchTolerance()}, u platby
     *     kartou širší). Přesně
     *     tak ho zaúčtuje banka: 321 jde ven v nominálu kurzem předpisu a rozdíl je kurzový
     *     (`BankPostingService::buildOutgoingCzkCardFx`). Mimo toleranci se přepočte kurzem
     *     dokladu — pak jde o skutečnou částečnou úhradu.
     *   - Cizoměnový pohyb ke korunovému dokladu (platba z devizového účtu) se převede kurzem,
     *     za který banka pohyb zaúčtovala (Kč zápisu pohybu / částka pohybu); v toleranci
     *     je to úhrada celého dokladu. Doklad označený jako uhrazený (kurzový rozdíl účetní
     *     vyrovnala zvlášť) a nezaúčtovaný pohyb platí jako dosud za celý nominál.
     *   - Jiná kombinace (cizí měna pohybu × jiná měna dokladu, třeba USD faktura placená
     *     z eurového účtu) se převést neumí. Banka ji automaticky nezaúčtuje
     *     (`cross_currency`), účetní ji zaúčtuje ručně celou i s kurzovým rozdílem — proto
     *     se bere jako úhrada celého nominálu. Syrová částka párování v cizí měně by se
     *     sčítala jako by byla v měně dokladu a vyrobila by nedoplatek, který v deníku není.
     *
     * Směr určuje znaménko, stejně jako u pokladny: `payment_matches.amount` je vždy kladné,
     * odchozí platba úhradu zvyšuje a PŘÍCHOZÍ (vratka dobropisu, vrácený přeplatek) ji
     * snižuje. Bez toho vrácený dobropis (`amount_to_pay` záporné) ukazoval zbytek
     * dvojnásobku své částky a saldo ho nechávalo otevřený. Platí to i pro větve s celým
     * nominálem: vratka kladné faktury v jiné měně úhradu ruší, vrácený dobropis (záporný
     * nominál, příchozí pohyb) vyjde záporně. Má-li „uhrazená" korunová faktura platbu i vratku,
     * převádějí se zaúčtovaným kurzem obě: stav `paid` neříká, kolik která z nich nese.
     * Dobropis odečtený z platby jiné faktury (společný pohyb proti směru dokladu) je vyrovnaný
     * svým nominálem, vratkou ani druhou platbou není.
     *
     * Veřejné, protože totéž potřebuje saldo k rozvahovému dni, které si banku skládá
     * vlastní agregací s datem zaúčtování.
     *
     * @param string $pm       alias `payment_matches`
     * @param string $bt       alias `bank_transactions` párování
     * @param string $bs       alias `bank_statements` transakce
     * @param string $doc      alias `purchase_invoices`
     * @param string $docCurrency alias `currencies` měny dokladu
     */
    public static function bankAmountSql(string $pm, string $bt, string $bs, string $doc, string $docCurrency): string
    {
        $d = $doc === '' ? '' : $doc . '.';
        $txCurrency = "UPPER(COALESCE(NULLIF({$bt}.currency, ''), NULLIF({$bs}.currency, ''), 'CZK'))";
        $nominalLocal = "ROUND({$d}amount_to_pay * {$d}exchange_rate, 2)";

        // Kurz, za který banka cizoměnový pohyb zaúčtovala: Kč zápisu pohybu / částka pohybu.
        // NULL, když pohyb zaúčtovaný není (pak platí dosavadní úhrada celého nominálu).
        $bookedRate = "(SELECT SUM(CASE WHEN bl.side = 'debit' THEN bl.signed_amount ELSE 0 END) / NULLIF(ABS({$bt}.amount), 0)
                          FROM journal_entries be
                          JOIN journal_entry_lines bl ON bl.entry_id = be.id AND bl.supplier_id = be.supplier_id
                         WHERE be.supplier_id = {$bs}.supplier_id AND be.source_type = 'bank' AND be.source_id = {$bt}.id
                           AND be.posted_at IS NOT NULL AND be.reversed_by IS NULL)";
        $local = "ROUND({$pm}.amount * {$bookedRate}, 2)";

        $direction = "(CASE WHEN {$bt}.amount > 0 THEN -1 ELSE 1 END)";
        $against = "{$direction} * {$d}amount_to_pay < 0";
        $netted = "({$against} AND EXISTS (SELECT 1 FROM payment_matches npm
                                 JOIN purchase_invoices npi ON npi.id = npm.purchase_invoice_id
                                 JOIN purchase_invoices own ON own.id = {$pm}.purchase_invoice_id
                                WHERE npm.bank_transaction_id = {$bt}.id AND npi.amount_to_pay * own.amount_to_pay < 0))";
        $refunded = "(({$against} AND NOT {$netted}) OR EXISTS (SELECT 1 FROM payment_matches rpm JOIN bank_transactions rbt ON rbt.id = rpm.bank_transaction_id
                                WHERE rpm.purchase_invoice_id = {$pm}.purchase_invoice_id AND rbt.amount * {$bt}.amount < 0))";
        $sign = "(CASE WHEN {$netted} THEN -1 ELSE 1 END) * {$direction}";

        // Bez GREATEST(): výraz běží i v jednotkových testech nad SQLite.
        return sprintf(
            "CASE WHEN %9\$s.id IS NULL OR %1\$s = UPPER(%2\$s.code) THEN %10\$s * %3\$s.amount
                  WHEN %12\$s IS NOT NULL THEN %10\$s * %12\$s
                  WHEN %1\$s = '%4\$s' AND %5\$sexchange_rate > 0 THEN
                       CASE WHEN ABS(%3\$s.amount - ABS(%6\$s)) <= %7\$s
                              OR ABS(%3\$s.amount - ABS(%6\$s)) <= ABS(%6\$s) * %8\$s
                            THEN %13\$s
                            ELSE %14\$s * ROUND(%3\$s.amount / %5\$sexchange_rate, 2) END
                  WHEN UPPER(%2\$s.code) = '%4\$s' AND (%5\$sstatus <> 'paid' OR %15\$s) AND %11\$s IS NOT NULL THEN
                       CASE WHEN ABS(%11\$s - ABS(%5\$samount_to_pay)) <= %7\$s
                              OR ABS(%11\$s - ABS(%5\$samount_to_pay)) <= ABS(%5\$samount_to_pay) * %8\$s
                            THEN %13\$s
                            ELSE %14\$s * %11\$s END
                  ELSE %13\$s END",
            $txCurrency,
            $docCurrency,
            $pm,
            FxPaymentSettlement::LOCAL_CURRENCY,
            $d,
            $nominalLocal,
            self::sqlNumber(FxPaymentSettlement::AMOUNT_TOLERANCE),
            "(CASE WHEN {$bt}.card_last4 IS NOT NULL THEN " . self::sqlNumber(FxPaymentSettlement::CARD_MATCH_TOLERANCE_PCT)
                . ' ELSE ' . self::sqlNumber(FxPaymentSettlement::MATCH_TOLERANCE_PCT) . ' END)',
            $bt,
            $direction,
            $local,
            self::originalAmountSql($pm, $bt, $docCurrency),
            "{$sign} * ABS({$d}amount_to_pay)",
            $sign,
            $refunded,
        );
    }

    /**
     * Část párování v měně dokladu podle původní částky, kterou banka u pohybu uvádí
     * (`original_amount`: karta za dolarovou službu z korunového účtu). Bez znaménka;
     * párování jen části pohybu dostane poměrný díl. NULL, když pohyb původní částku
     * v měně dokladu nenese.
     */
    public static function originalAmountSql(string $pm, string $bt, string $docCurrency): string
    {
        return "(CASE WHEN UPPER({$bt}.original_currency) = UPPER({$docCurrency}.code)
                       AND {$bt}.original_amount <> 0 AND {$bt}.amount <> 0
                      THEN ROUND(ABS({$bt}.original_amount) * {$pm}.amount / ABS({$bt}.amount), 2) END)";
    }

    /**
     * Částka pokladního dokladu převedená do měny dokladu, se znaménkem (vratka odečítá).
     * Korunová úhrada cizoměnového dokladu nese uhrazenou částku v měně dokladu přímo
     * (`settled_document_amount`, zapisuje ji zaúčtování stejným pravidlem jako banka,
     * {@see \MyInvoice\Service\Bank\FxPaymentSettlement}) — koruny zaplacené jiným kurzem,
     * než má doklad, by přepočtem vypadaly jako přeplatek nebo nedoplatek. Pokladna ve
     * měně dokladu nese cizí částku v `amount_foreign`; starší korunový doklad
     * k cizoměnovému dokladu bez uložené částky se přepočte kurzem dokladu. Veřejné ze
     * stejného důvodu jako {@see bankAmountSql()}.
     *
     * @param string $cd          alias `cash_documents`
     * @param string $doc         alias `purchase_invoices`
     * @param string $docCurrency alias `currencies` měny dokladu
     */
    public static function cashAmountSql(string $cd, string $doc, string $docCurrency): string
    {
        return CashSettledAmountSql::purchase($cd, $doc, $docCurrency);
    }

    /**
     * Σ započtené části přijaté faktury K DATU — jen obě ZÁPOČTOVÉ cesty, BEZ banky.
     *
     * Pro čtecí stranu (saldo, konfrontace s hlavní knihou), která se ptá „jak to vypadalo
     * k rozvahovému dni". {@see settled()} je oproti tomu stav K TEĎ a banku obsahuje —
     * saldo si ji počítá vlastním, přesnějším datem uznání (`SaldoRepository::bankSettleCte()`
     * bere `entry_date` zaúčtovaného bankovního zápisu), takže by se tudy jen zdvojila.
     *
     * Datum uznání zápočtu je `settled_on` / `agreement_date` — přesně to, s čím se zakládá
     * účetní zápis (`InvoiceSettlementService`, `OffsetService`), takže hlavní kniha zná týž den.
     *
     * STORNO je časově uvědomělé, stejně jako všude jinde v saldu: zrušený zápočet se k datu
     * PŘED protizápisem pořád počítá, jinak by dnešní storno zpětně otevřelo minulé saldo.
     * Zápočet bez účetního zápisu (daňová evidence, ještě nedoúčtovaný) protizápis nemá,
     * takže o něm rozhoduje jen jeho stav.
     *
     * Obsahuje PĚT placeholderů v pořadí: agreement_date, storno dohody, settled_on,
     * storno zápočtu, datum zápočtu dobropisu — všechny jsou `asOf`. Zápočet dobropisu
     * nemá storno: zrušený zápočet řádek smaže a dobropis zůstane otevřený sám za sebe.
     *
     * @param string $alias alias tabulky `purchase_invoices` v okolním dotazu
     */
    public static function offsetSettledAsOf(string $alias = 'pi', bool $currentRead = false): string
    {
        $a = $alias === '' ? '' : $alias . '.';
        $lock = $currentRead ? ' FOR UPDATE' : '';

        // „Byl zápočet k asOf ještě živý?" — buď platí dosud, nebo ho protizápis zrušil až potom.
        $liveAsOf = static fn (string $head): string =>
            "({$head}.status = 'confirmed'
              OR EXISTS (SELECT 1
                           FROM journal_entries oe
                           JOIN journal_entries orev ON orev.id = oe.reversed_by
                          WHERE oe.id = {$head}.journal_entry_id
                            AND oe.supplier_id = {$head}.supplier_id
                            AND orev.entry_date > ?{$lock}))";

        return sprintf(
            'COALESCE((SELECT SUM(oi.amount) FROM offset_agreement_items oi
                        JOIN offset_agreements oa ON oa.id = oi.agreement_id
                       WHERE oi.supplier_id = %1$ssupplier_id AND oi.doc_type = %2$s
                         AND oi.doc_id = %1$sid AND oa.agreement_date <= ? AND %3$s%5$s), 0)
           + COALESCE((SELECT SUM(s.amount) FROM invoice_settlements s
                       WHERE s.supplier_id = %1$ssupplier_id AND s.doc_type = %2$s
                         AND s.doc_id = %1$sid AND s.settled_on <= ? AND %4$s%5$s), 0)
           + COALESCE((SELECT SUM(cno.amount) FROM credit_note_offsets cno
                       WHERE cno.supplier_id = %1$ssupplier_id AND cno.doc_type = %2$s
                         AND cno.invoice_id = %1$sid AND cno.offset_on <= ?%5$s), 0)',
            $a,
            "'purchase_invoice'",
            $liveAsOf('oa'),
            $liveAsOf('s'),
            $lock,
        );
    }

    /**
     * Úhrada mimo evidenci k rozhodnému dni. Vlastní datum nenese, proto se počítá od počátku.
     * Jen kryje-li celý doklad, určuje její den `paid_at`.
     * Obsahuje JEDEN placeholder: `asOf`.
     */
    public static function outsideSettledAsOf(string $alias = 'pi'): string
    {
        $a = $alias === '' ? '' : $alias . '.';
        return "IF(DATE({$a}paid_at) > ? AND {$a}settled_outside_amount >= {$a}amount_to_pay - 0.01, 0, {$a}settled_outside_amount)";
    }

    /**
     * Platí úhrada, nebo byl její zápis jen stornován? Peníze odešly i bez zaúčtování (daňová
     * evidence deník nemá, pohyb může na zaúčtování čekat), úhradu ruší až storno bez nového
     * živého zápisu. Stornovaná a znovu zaúčtovaná platba dál platí.
     *
     * @param 'bank'|'cash' $sourceType
     */
    public static function paymentLiveSql(string $sourceType, string $supplierExpr, string $sourceIdExpr): string
    {
        $entry = static fn (string $reversed): string => "EXISTS (SELECT 1 FROM journal_entries lje
                WHERE lje.supplier_id = {$supplierExpr} AND lje.source_type = '{$sourceType}'
                  AND lje.source_id = {$sourceIdExpr} AND lje.reversed_by {$reversed})";
        return '(NOT ' . $entry('IS NOT NULL') . ' OR ' . $entry('IS NULL') . ')';
    }

    /**
     * Pohyb úhrad po označení dokladu za uhrazený, v měně dokladu a se znaménkem (vratka záporná).
     * Vratka v den `paid_at` se počítá, platba z téhož dne ne: tu už stav `paid` kryje. U dokladu
     * bez `paid_at` nejde platby zařadit, počítají se proto jen vratky.
     *
     * @param string $amount výraz {@see bankAmountSql()} nebo {@see cashAmountSql()}
     */
    public static function afterPaidSql(string $amount, string $date, string $alias = 'pi'): string
    {
        $a = $alias === '' ? '' : $alias . '.';
        return "CASE WHEN ({$amount}) < 0 AND ({$a}paid_at IS NULL OR {$date} >= DATE({$a}paid_at)) THEN ({$amount})
                     WHEN {$a}paid_at IS NOT NULL AND {$date} > DATE({$a}paid_at) THEN ({$amount})
                     ELSE 0 END";
    }

    /**
     * Uhrazeno u dokladu ve stavu `paid`: stav kryje celý doklad i bez platebních řádků (ruční
     * úhrada, převzatá data), pozdější vratka ho ale znovu otevře. Bankovní vratka stav dokladu
     * nemění, proto se nesmí číst jako plná úhrada i po ní. Vrácené haléře v toleranci
     * dorovnání (v korunách) doklad neotevřou.
     *
     * @param float $evidenced úhrady z evidence k rozhodnému dni
     * @param float $afterPaid součet {@see afterPaidSql()} k rozhodnému dni
     * @param float $rate      kurz dokladu
     */
    public static function paidStatusSettled(float $total, float $evidenced, float $afterPaid, float $rate = 1.0): float
    {
        $refunded = round(-$afterPaid, 2);
        if ($refunded * ($rate > 0.0 ? $rate : 1.0) <= FxPaymentSettlement::AMOUNT_TOLERANCE) {
            return max($evidenced, $total);
        }
        return max($evidenced, $total - $refunded);
    }

    /**
     * Zbytek k úhradě = `amount_to_pay` − {@see settled()}. Záporný nevzniká sám od sebe,
     * ale přeplatek (banka poslala víc) ho udělat může — volající si ho ořízne, když
     * potřebuje „kolik ještě smím započíst".
     */
    public static function remaining(string $alias = 'pi', int $excludeAgreementId = 0, int $excludeSettlementId = 0): string
    {
        $a = $alias === '' ? '' : $alias . '.';

        return sprintf(
            '%samount_to_pay - (%s)',
            $a,
            self::settled($alias, $excludeAgreementId, $excludeSettlementId),
        );
    }

    /**
     * „Uhrazeno" tak, jak ho ukazuje seznam a detail dokladu.
     *
     * Oproti {@see settled()} jediný rozdíl: doklad ve stavu `paid`, ke kterému žádná
     * evidovaná úhrada neexistuje (ruční „Označit jako uhrazené", převzatá data), se bere
     * jako uhrazený v plné výši. Tvrdí to jeho stav a nic, co by to vyvracelo, v evidenci
     * není — stejně ho čte saldo (`status='paid'` bez úhrady ⇒ plně kryto). Kde nějaká
     * úhrada existuje, rozhoduje její výše, takže nedoplatek na „uhrazeném" dokladu
     * zůstane vidět.
     */
    public static function paidAmount(string $alias = 'pi', bool $currentRead = false): string
    {
        $a = $alias === '' ? '' : $alias . '.';
        $settled = self::settled($alias, currentRead: $currentRead);

        // DDKP (§ 28 ZDPH) nic nedluží: peníze odešly na zálohové faktuře a jeho
        // `amount_to_pay` je jen generované brutto zálohy ({@see PayablePredicate}).
        return "CASE WHEN {$a}document_kind = '" . PayablePredicate::NON_PAYABLE_DOCUMENT_KIND . "' THEN {$a}amount_to_pay
                     WHEN {$a}status = 'paid' AND ABS({$settled}) < 0.005 THEN {$a}amount_to_pay
                     ELSE {$settled} END";
    }

    /**
     * Zbývá uhradit podle {@see paidAmount()} — v měně dokladu, jak ho platí dodavatel.
     *
     * `amount_to_pay` je nominál bez zaokrouhlení, dodavatel ale chce zaplatit částku po
     * zaokrouhlení (12 467,80 + 0,20 = 12 468). Otevřený zbytek proto zaokrouhlení nese.
     * Plná úhrada se při párování srovná na nominál a rozdíl jde na 548/648
     * ({@see \MyInvoice\Service\Accounting\Bank\BankPostingService::normalizeRoundingFullPurchase()}),
     * takže nulový zbytek zůstává nulou. Doklad bez zaokrouhlení CASE zkratuje a výraz
     * se pro něj nemění.
     */
    public static function remainingAmount(string $alias = 'pi', bool $currentRead = false): string
    {
        $a = $alias === '' ? '' : $alias . '.';
        return self::roundedRemainder($a, "{$a}amount_to_pay - (" . self::paidAmount($alias, $currentRead) . ')');
    }

    /**
     * Zbývá uhradit podle evidovaných úhrad ({@see settled()}), se zaokrouhlením jako
     * {@see remainingAmount()}. Na rozdíl od něj doklad ve stavu `paid` bez úhrad za uhrazený
     * nebere: pro hledání dokladů uhrazených bez krytí.
     */
    public static function unsettledAmount(string $alias = 'pi', bool $currentRead = false, int $excludeCashDocumentId = 0): string
    {
        $a = $alias === '' ? '' : $alias . '.';
        return self::roundedRemainder($a, "{$a}amount_to_pay - (" . self::settled(
            $alias, excludeCashDocumentId: $excludeCashDocumentId, currentRead: $currentRead,
        ) . ')');
    }

    /**
     * Doklad `paid`, jehož úhradu evidované úhrady nekryjí: zbytek {@see unsettledAmount()}
     * v Kč nad toleranci dorovnání, stejná hranice jako {@see paidShortfallCondition()}.
     *
     * @param string $currencyCode SQL výraz s kódem měny dokladu (typicky `cur.code`)
     */
    public static function unsettledShortfallCondition(string $alias, string $currencyCode, bool $currentRead = false): string
    {
        $a = $alias === '' ? '' : $alias . '.';
        return "({$a}status = 'paid' AND (" . self::unsettledAmount($alias, $currentRead) . ")
                 * (CASE WHEN UPPER({$currencyCode}) = 'CZK' THEN 1 ELSE COALESCE(NULLIF({$a}exchange_rate, 0), 1) END)
                 > " . self::sqlNumber(FxPaymentSettlement::AMOUNT_TOLERANCE) . ')';
    }

    /**
     * Zbytek se zaokrouhlením dokladu: nulový zbytek zůstává nulou, otevřený zaokrouhlení nese
     * (důvod viz {@see remainingAmount()}).
     *
     * @param string $a       prefix sloupců dokladu i s tečkou (`pi.`), nebo prázdný
     * @param string $nominal SQL výraz zbytku bez zaokrouhlení
     */
    public static function roundedRemainder(string $a, string $nominal): string
    {
        return "CASE WHEN COALESCE({$a}rounding, 0) = 0 OR ABS({$nominal}) < 0.005 THEN {$nominal}
                     ELSE {$nominal} + {$a}rounding END";
    }

    /**
     * „Uhrazeno s rozdílem": doklad `paid`, jehož zbytek po evidovaných úhradách je
     * v korunách vyšší než tolerance dorovnání. Hranice je v KORUNÁCH (zbytek × kurz
     * dokladu), stejně jako saldo (`SaldoRepository::SHORTFALL_TOLERANCE_CZK`)
     * a uzávěrková kontrola `paid_purchases_open_saldo` — haléřové zbytky, které banka
     * dorovnává, štítek nedostanou, eurový nedoplatek o pár eur ano.
     *
     * @param string $currencyCode SQL výraz s kódem měny dokladu (typicky `cur.code`)
     */
    public static function paidShortfallCondition(string $alias, string $currencyCode): string
    {
        $a = $alias === '' ? '' : $alias . '.';

        return "({$a}status = 'paid' AND (" . self::remainingAmount($alias) . ")
                 * (CASE WHEN UPPER({$currencyCode}) = 'CZK' THEN 1 ELSE COALESCE(NULLIF({$a}exchange_rate, 0), 1) END)
                 > " . self::sqlNumber(FxPaymentSettlement::AMOUNT_TOLERANCE) . ')';
    }

    /**
     * „Přeplaceno": evidované úhrady převyšují částku dokladu o víc než tolerance dorovnání.
     * Jen korunové doklady placené v korunách, u cizí měny přebytek často nese kurz úhrady, ne druhá
     * platba. Úhrada převzatá mimo evidenci se nesčítá, u převedených dokladů popisuje tutéž platbu.
     *
     * @param string $currencyCode SQL výraz s kódem měny dokladu (typicky `cur.code`)
     */
    public static function overpaidCondition(string $alias, string $currencyCode): string
    {
        $a = $alias === '' ? '' : $alias . '.';

        return "({$a}status NOT IN ('draft', 'cancelled') AND {$a}amount_to_pay > 0 AND UPPER({$currencyCode}) = 'CZK'
                 AND (" . self::settled($alias) . ") - COALESCE({$a}settled_outside_amount, 0) - {$a}amount_to_pay > " . self::sqlNumber(FxPaymentSettlement::AMOUNT_TOLERANCE) . "
                 AND NOT " . self::paidFromForeignAccount('payment_matches', 'purchase_invoice_id', $alias) . ')';
    }

    /**
     * `EXISTS`: některá bankovní úhrada dokladu přišla z pohybu v jiné měně než CZK.
     *
     * @param 'payment_matches'|'invoice_payments' $payments
     * @param 'purchase_invoice_id'|'invoice_id' $docColumn
     */
    public static function paidFromForeignAccount(string $payments, string $docColumn, string $alias): string
    {
        $a = $alias === '' ? '' : $alias . '.';
        return "EXISTS (SELECT 1 FROM {$payments} fpm
                          JOIN bank_transactions fbt ON fbt.id = fpm.bank_transaction_id
                          JOIN bank_statements fbs ON fbs.id = fbt.statement_id
                         WHERE fpm.supplier_id = {$a}supplier_id AND fpm.{$docColumn} = {$a}id
                           AND UPPER(COALESCE(NULLIF(fbt.currency, ''), NULLIF(fbs.currency, ''), 'CZK')) <> 'CZK')";
    }

    private static function sqlNumber(float $value): string
    {
        return rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');
    }
}
