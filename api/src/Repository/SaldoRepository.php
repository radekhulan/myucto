<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Activation\OpeningBalanceDocuments;
use MyInvoice\Service\Accounting\AdvanceSettlementEvidenceReader;
use MyInvoice\Service\Accounting\Card\CardSettlementService;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Service\Invoice\IssuedCzkAmounts;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceLinks;
use MyInvoice\Support\Sql\AdvanceDrawSql;
use MyInvoice\Support\Sql\CreditNoteRefundExpr;
use MyInvoice\Support\Sql\JournalSettlementAllocationSql;
use MyInvoice\Support\Sql\LinkedManualSettlementSql;
use MyInvoice\Support\Sql\LockingReadIndexes;
use MyInvoice\Support\Sql\PurchaseSettledExpr;
use PDO;

/**
 * Repository saldokonta (audit 2026-07, nález H13 — fáze D6/1). Otevřené položky
 * účtů pohledávek/závazků (311/321/314/324…) dovozené z faktur přes vazbu
 * hlavičky zápisu (journal_entries.source_type/source_id → invoices/purchase_invoices).
 *
 * FÁZE 1: partner je dovoditelný jen u AUTOMATICKY účtovaných dokladů
 * (source_type invoice/purchase_invoice); ruční a bankovní zápisy na saldokontní
 * účet partnera nenesou a spadnou do „nespárovaného zbytku" (rozdíl konfrontace).
 * Partner dimenze přímo na journal_entry_lines je fáze 2 (mimo scope).
 *
 * Návratové hodnoty jsou SIGNED (debet mínus kredit, bez abs()) — orientaci na
 * normální stranu účtu (kladné = pohledávka/závazek) dělá až SaldoService, stejně
 * jako už dělá pro `gl_balance`. Díky tomu se dobropis (opačná strana účtu) v netto
 * součtu partnera správně ODEČÍTÁ, ne přičítá (post-review fix H1 — abs() by
 * dobropis proměnil v další kladnou pohledávku místo odpočtu).
 *
 * `paid_ratio` (0..1) je dopočten PER DOKLAD K ASOF ze zdroje pravdy platby daného typu
 * dokladu (post-review fix H2 — dřívější `payment_matches` pokrývalo jen bankovní
 * úhrady, hotovostní/ruční úhrady faktur zůstávaly nezapočtené a doklad vypadal
 * jako plně otevřený i po zaplacení):
 *   - invoices: suma `invoice_payments.amount` s `paid_on <= asOf` vůči
 *     `amount_to_pay` (obojí v MĚNĚ FAKTURY — poměr je tedy stejnoměnný,
 *     bez míchání CZK zaúčtované hodnoty s cizoměnovou platbou).
 *   - purchase_invoices: nemají obdobu `invoice_payments` — `status='paid'`
 *     je plně krytý až od `paid_at`
 *     (nastaví ho i hotovostní úhrada přes CashDocumentService::applySideEffects)
 *     = plně kryto; jinak se poměr skládá ze Σ `payment_matches.amount` (banka),
 *     Σ pokladních dokladů a Σ obou ZÁPOČTOVÝCH cest k asOf ({@see \MyInvoice\Support\Sql\PurchaseSettledExpr::offsetSettledAsOf}
 *     — `offset_agreement_items` a `invoice_settlements`). Na `status='paid'` se
 *     u zápočtu spolehnout NELZE: doúčtování zápočtu bez účetní stopy stav dokladu
 *     záměrně nepřestavuje (`InvoiceSettlementService::postRow`) a ČÁSTEČNÝ zápočet
 *     doklad na `paid` nepřeklápí vůbec — bez téhle složky by vyrovnaná faktura
 *     svítila jako celá otevřená a částečně započtená celou částkou místo zbytkem.
 *     Ani `status='paid'` není bezpodmínečný: když k dokladu úhrady EXISTUJÍ a nechávají
 *     na saldokontě zbytek nad {@see SHORTFALL_TOLERANCE_CZK}, jde o nedoplatek a doklad
 *     zůstává otevřený svým zbytkem (dřív ho ruční párování s nižší platbou tiše
 *     uzavřelo a saldo zbytek na 321 schovalo).
 *     `payment_matches.amount` je v MĚNĚ TRANSAKCE; do měny PF ho převádí
 *     {@see \MyInvoice\Support\Sql\PurchaseSettledExpr::bankAmountSql()} (dříve KNOWN GAP H3).
 *     Nepřevoditelná kombinace (cizí měna pohybu × jiná měna dokladu) zůstává nepřesná
 *     a projeví se jako rozdíl konfrontace.
 *
 * DATUM VYROVNÁNÍ musí být totéž, které zná HLAVNÍ KNIHA (jinak konfrontace nesedí):
 * u bankovních úhrad se proto NEBERE `invoice_payments.paid_on` / `purchase_invoices.paid_at`
 * (den z dokladu, u legacy importů běžně den vystavení faktury), ale `entry_date`
 * ZAÚČTOVANÉHO bankovního zápisu, s fallbackem na `bank_transactions.posted_at` a teprve
 * pak na doklad. Lednový výpis k prosincové faktuře tak fakturu k 31. 12. NESKRYJE —
 * HK ji k tomu dni také má otevřenou. Nezaúčtovaný výpis fallbackem propadne na datum
 * pohybu, takže se v konfrontaci projeví jako ROZDÍL — což je žádoucí, je to nález
 * („banka není zaúčtovaná"), ne chyba sestavy.
 *
 * ZÁLOHA INKASOVANÁ PŘÍMO NA SALDOKONTNÍ ÚČET (bez 324/314) — viz
 * {@see advanceOnAccountCte}: proforma je samostatný doklad a platba míří na NI, ne na
 * finální fakturu; když ji účetní účtuje rovnou na 311, vypadá plně předplacená faktura
 * jako celá otevřená. Agregace proto přičte takovou zálohu do čitatele i jmenovatele
 * poměru — a protože je podmíněná tím, že úhrada zálohy dopadla NA TENHLE účet, tenantů
 * používajících 324/314 se nedotkne. Dokud konečná faktura neexistuje, drží hlavní kniha
 * inkaso na účtu jako přijatou zálohu a saldokonto ji ukazuje jako zápornou položku
 * proformy ({@see fetchReceivedAdvances} s `$onReceivable`). Zrcadlově poskytnutá záloha
 * placená přímo na 321 ({@see fetchPaidAdvances} s `$onPayable`).
 *
 * Storno (H4): dřívější filtr `reversed_by IS NULL` odrážel AKTUÁLNÍ stav, ne stav
 * K ASOF — doklad stornovaný AŽ PO rozvahovém dni by k asOf zmizel ze seznamu,
 * přestože k tomu dni byl v hlavní knize ještě živý. Filtrujeme proto podle
 * `entry_date` protizápisu (storno platí, jen když jeho zápis má
 * `entry_date <= asOf`), shodně s tím, jak časovou platnost storna řeší hlavní
 * kniha (LedgerReportRepository počítá vše přes `entry_date`, ne přes flag).
 *
 * Storno RUČNÍM protidokladem (H4b): doklad může být účetně vyrušen i zrcadlovým
 * RUČNÍM zápisem (source_type='manual'), který VĚDOMĚ nechává původní kontaci živou
 * (oba zápisy live → HK i VH netují na 0, `reversed_by` se ZÁMĚRNĚ nenastavuje, aby
 * dotazy `reversed_by IS NULL` nevyloučily jen jednu stranu a nerozbily VH). Takový
 * protidoklad ale nenese `source_type='invoice'/'purchase_invoice'`, takže se na úrovni
 * DOKLADU s původní fakturou v saldu neztuluje a faktura by svítila jako otevřená.
 * Řešíme ČASOVĚ UVĚDOMĚLE přes `cancelled_at` jako den vyrovnání (settlement date):
 * stornovaný doklad je otevřený k asOf < cancelled_at a uzavřený k asOf >= cancelled_at.
 * Filtr je pro NORMÁLNĚ stornované doklady no-op — ty už vyloučil `reversed_by` výše
 * (běžný storno reverzuje kontaci k `entry_date` originálu, tedy DŘÍV než cancelled_at),
 * takže bije jen na ručně vyrovnané anomálie, kde je kontace živá. `cancelled_at IS NULL`
 * (H4 scénář reverzí bez timestampu) filtr nechává beze změny — vyřeší ho `reversed_by`.
 */
final class SaldoRepository
{
    /**
     * Bezpečnostní pásmo SQL filtru otevřenosti (viz {@see openFilterSql}). Je ZÁMĚRNĚ
     * menší než haléřový práh 0,005, kterým rozhoduje `SaldoService::buildAccount()` —
     * SQL tak vrací nadmnožinu otevřených položek a poslední slovo má pořád PHP.
     */
    private const OPEN_EPSILON = '0.0045';
    /**
     * Zbytek na saldokontě (Kč), nad kterým „uhrazená" přijatá faktura se zaznamenanou
     * úhradou přestává být plně krytá. Táž koruna jako dorovnání 548/648 v bance
     * (`BankPostingService::ROUNDING_TOLERANCE_CENTS`) a uzávěrková kontrola
     * `ClosingRepository::paidPurchasesOpenSaldo()` — co banka dorovná, saldo neukáže,
     * a co kontrola hlásí, saldo neschová.
     */
    private const SHORTFALL_TOLERANCE_CZK = 1.0;
    /**
     * Uhrazeno u ostatní položky k asOf: přiřazené úhrady (`paid`) a úhrada převzatá z jiného
     * programu mimo evidované kanály (`settled_outside_amount`, migrace 2207). Ta datum nenese,
     * stejně jako u přijatých faktur, a je to jediný údaj, kterým převod uzavře položku vyrovnanou
     * zápočtem nebo interním dokladem: ruční zápis na položku navázat nejde a bankovní párování
     * ji jako uhrazenou nenabídne. Úhradu mimo evidenci započítává stejně {@see OtherItemRepository}
     * (detail, seznam, párování v bance). Pro EUR používáme zaúčtovanou korunovou jistinu.
     */
    private const OTHER_ITEM_PAID_SQL = '(COALESCE(paid.paid_sum, 0) + oi.settled_outside_amount)';
    private const CANDIDATE_PAGE_SIZE = 5000;

    public function __construct(
        private readonly Connection $db,
        private readonly int $candidatePageSize = self::CANDIDATE_PAGE_SIZE,
    ) {
        if ($candidatePageSize < 1 || $candidatePageSize > self::CANDIDATE_PAGE_SIZE) {
            throw new \InvalidArgumentException('Neplatná velikost dávky saldokonta.');
        }
    }

    /**
     * Syntetický (nebo listový) účet firmy dle kódu. Vrací i normal_side a typ pro
     * určení strany zůstatku. NULL = účet v osnově firmy neexistuje.
     *
     * @return array{id:int, code:string, name:string, account_type:string, normal_side:?string}|null
     */
    public function resolveAccount(int $supplierId, string $code, ?string $asOf = null): ?array
    {
        $relation=AccountDefinitionRepository::relation($asOf??date('Y-m-d'),$supplierId);
        $stmt = $this->db->pdo()->prepare(
            "SELECT id, account_code, name, account_type, normal_side
               FROM {$relation} a
              WHERE supplier_id = ? AND account_code = ?
              ORDER BY is_synthetic DESC, id
              LIMIT 1"
        );
        $stmt->execute([$supplierId, $code]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        return [
            'id'           => (int) $row['id'],
            'code'         => (string) $row['account_code'],
            'name'         => (string) $row['name'],
            'account_type' => (string) $row['account_type'],
            'normal_side'  => $row['normal_side'] === null ? null : (string) $row['normal_side'],
        ];
    }

    /**
     * Otevřené položky účtu k rozvahovému dni: faktury (vydané + přijaté) zaúčtované
     * na daný účet (vč. analytik pod syntetikou) s vazbou přes source_type/source_id.
     * `booked_signed`/`foreign_signed` = SUM(debit − credit) za doklad, SIGNED (viz
     * doc-komentář třídy). `paid_ratio` viz tamtéž.
     *
     * Uzavřené položky (netto remaining = 0) odfiltruje UŽ SQL ({@see openFilterSql}) —
     * bez toho se do PHP tahal každý doklad, který firma kdy na 311/321 zaúčtovala,
     * a sestava padala na `memory_limit` (1 mil. dokladů ≈ 750 MB) dřív, než se
     * vůbec dostala k filtru. SQL filtr je jeho NADMNOŽINA; definitivní haléřový
     * filtr proto repository aplikuje při stránkování kandidátů a stejný veřejný
     * výpočet používají i obě navazující služby.
     *
     * DOLNÍ HRANICE DATA tu ZÁMĚRNĚ NENÍ (a nesmí být): saldo je kumulativní veličina
     * „k datu". Otevřenou položkou k 31. 12. 2026 může být faktura z roku 2019, kterou
     * nikdo nezaplatil — jakékoli „ber jen posledních N let" by ji ze seznamu vyhodilo,
     * Σ otevřených položek by přestala odpovídat zůstatku hlavní knihy (ten dolní
     * hranici nemá) a rozdíl by se vykázal jako inventarizační nález. Zdola omezit lze
     * až tehdy, kdyby se sestava počítala od zůstatku po uzávěrce, což by ale zrušila
     * možnost saldokonta k libovolnému dni napříč obdobími. Objem místo toho řeší
     * filtr otevřenosti (uzavřené položky se nenačtou) a strop s odmítnutím.
     *
     * @param int|null $limit maximální počet vrácených řádků (NULL = bez stropu).
     *                        Volající si vyžádá o jeden víc, než smí zobrazit, a podle
     *                        přetečení pozná, že je sestava nad stropem — viz
     *                        `SaldoService::MAX_OPEN_ITEMS`.
     * @param int|null $partnerId filtr na jednoho partnera. Musí být v SQL, ne až v PHP:
     *                        s `$limit` by se strop vyčerpal na cizích partnerech a
     *                        položky toho hledaného by tiše vypadly.
     * @param string|null $dueBefore volitelná horní hranice splatnosti (exclusive),
     *                        aplikovaná v SQL před stránkováním.
     * @param bool $orderByDue řadit kandidáty primárně od nejstarší splatnosti.
     * @param bool $withOverdrawnAdvances na 324 i neuhrazené zálohy, které konečná faktura
     *                        čerpala dřív než přišla platba ({@see fetchReceivedAdvances()}
     *                        s `$overdrawn`). Jen pro sestavu saldokonta: párování a čerpání
     *                        záloh (převod Money S3, AdvanceDeductionService) s nimi nepočítá.
     * @return list<array{doc_type:string, doc_id:int, doc_no:string, issue_date:string,
     *                    due_date:string, status:string, partner_id:int, partner_name:string,
     *                    currency_code:string, booked_signed:float, foreign_signed:float,
     *                    paid_ratio:float}>
     */
    public function openItems(
        int $supplierId,
        int $accountId,
        string $asOf,
        ?string $accountCode = null,
        ?int $limit = null,
        ?int $partnerId = null,
        ?string $dueBefore = null,
        bool $orderByDue = false,
        bool $withOverdrawnAdvances = false,
    ): array {
        $pdo = $this->db->pdo();
        $ownsSnapshot = !$pdo->inTransaction();
        if ($ownsSnapshot) {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $pdo->exec('SET TRANSACTION READ ONLY');
            $pdo->beginTransaction();
        }

        try {
            if (str_starts_with((string) $accountCode, '324')) {
                $result = array_merge(
                    $this->fetchReceivedAdvances($supplierId, $accountId, $asOf, $limit, $partnerId, $dueBefore, $orderByDue),
                    $withOverdrawnAdvances && $dueBefore === null
                        ? $this->fetchReceivedAdvances($supplierId, $accountId, $asOf, $limit, $partnerId, null, $orderByDue, overdrawn: true)
                        : [],
                    $this->fetchOpenOtherItems($supplierId, $accountId, $asOf, $limit, $partnerId, $dueBefore, $orderByDue),
                );
            } elseif (str_starts_with((string) $accountCode, '314')) {
                $result = array_merge(
                    $this->fetchPaidAdvances($supplierId, $accountId, $asOf, $limit, $partnerId, $dueBefore, $orderByDue),
                    $this->fetchOpeningDocuments($supplierId, $accountId, $asOf, 'advances', $partnerId, $dueBefore),
                    $this->fetchInvoicePrepayments($supplierId, $accountId, $asOf, $partnerId, $dueBefore),
                    $this->fetchOpenOtherItems($supplierId, $accountId, $asOf, $limit, $partnerId, $dueBefore, $orderByDue),
                );
            } else {
                $result = array_merge(
                    $this->fetchOpenInvoices($supplierId, $accountId, $asOf, $limit, $partnerId, $dueBefore, $orderByDue),
                    // Přijatá záloha inkasovaná rovnou na tenhle účet a ještě nevyúčtovaná
                    // konečnou fakturou. Není to pohledávka po splatnosti, proto ji přehled
                    // neuhrazených dokladů (volá s $dueBefore) nedostane.
                    $dueBefore === null
                        ? $this->fetchReceivedAdvances($supplierId, $accountId, $asOf, $limit, $partnerId, null, $orderByDue, onReceivable: true)
                        : [],
                    $this->fetchOpenPurchases($supplierId, $accountId, $asOf, $limit, $partnerId, $dueBefore, $orderByDue),
                    $dueBefore === null
                        ? $this->fetchPaidAdvances($supplierId, $accountId, $asOf, $limit, $partnerId, null, $orderByDue, onPayable: true)
                        : [],
                    $this->fetchOpeningDocuments($supplierId, $accountId, $asOf, 'documents', $partnerId, $dueBefore),
                    $dueBefore === null ? $this->fetchPaidBeforeBooking($supplierId, $accountId, $asOf, $partnerId) : [],
                    $this->fetchOpenOtherItems($supplierId, $accountId, $asOf, $limit, $partnerId, $dueBefore, $orderByDue),
                );
            }
            if ($ownsSnapshot) {
                $pdo->commit();
            }
            return $result;
        } catch (\Throwable $e) {
            if ($ownsSnapshot && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return list<array<string,mixed>> */
    private function fetchOpenOtherItems(
        int $supplierId,
        int $accountId,
        string $asOf,
        ?int $limit,
        ?int $partnerId,
        ?string $dueBefore,
        bool $orderByDue,
    ): array {
        $booked = "ROUND(SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END), 2)";
        $paid = "CASE WHEN oi.currency = 'EUR' THEN COALESCE(paid.paid_czk, 0) ELSE " . self::OTHER_ITEM_PAID_SQL . " END";
        $valuation = "COALESCE(fx.delta_czk, 0)";
        $ratio = "CASE WHEN ABS({$booked}) < 0.005 THEN 0
                       ELSE LEAST(1, GREATEST(0, {$paid} / ABS({$booked}))) END";
        $adjustment = "CASE WHEN oi.currency = 'EUR'
            THEN SIGN({$booked}) * ({$valuation} - GREATEST(0, {$paid} - ABS({$booked}))) ELSE 0 END";
        $partnerFilter = $partnerId === null ? '' : ' AND oi.partner_id = ' . $partnerId;
        $dueFilter = self::dueBeforeSql('oi', $dueBefore, 'due_on');
        $order = $orderByDue
            ? ' ORDER BY oi.due_on, oi.id'
            : ' ORDER BY partner_name, oi.due_on, oi.id';
        $sql = "SELECT oi.id AS doc_id, COALESCE(oi.document_no, CONCAT('#', oi.id)) AS doc_no,
                       oi.issued_on AS issue_date, oi.due_on AS due_date, oi.status,
                       COALESCE(oi.partner_id, -CAST(oi.id AS SIGNED)) AS partner_id,
                       COALESCE(cl.company_name, NULLIF(oi.partner_name, ''), 'Bez partnera') AS partner_name,
                       oi.currency AS currency_code, oi.amount AS amount_foreign,
                       {$booked} AS booked_signed, {$paid} AS paid_as_of,
                       COALESCE(paid.paid_sum, 0) AS paid_foreign, {$valuation} AS delta_czk
                  FROM journal_entries e
                  JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                  JOIN chart_of_accounts ca ON ca.id = l.account_id
                  LEFT JOIN journal_entries rev ON rev.id = e.reversed_by
                  JOIN other_items oi ON oi.id = e.source_id AND oi.supplier_id = e.supplier_id
                  LEFT JOIN clients cl ON cl.id = oi.partner_id AND cl.supplier_id = oi.supplier_id
                  LEFT JOIN (
                    SELECT a.other_item_id, SUM(a.amount) AS paid_sum, SUM(a.principal_czk) AS paid_czk
                      FROM other_item_allocations a
                      JOIN other_items payment_item ON payment_item.id = a.other_item_id
                           AND payment_item.supplier_id = a.supplier_id
                     WHERE a.supplier_id = {$supplierId}
                       AND (a.reversed_on IS NULL OR a.reversed_on > ?)
                       AND ((a.journal_allocation_id IS NULL AND EXISTS (
                           SELECT 1 FROM journal_entries pe
                           JOIN journal_entry_lines pl ON pl.entry_id = pe.id AND pl.supplier_id = pe.supplier_id
                           LEFT JOIN journal_entries prev ON prev.id = pe.reversed_by
                          WHERE pe.supplier_id = a.supplier_id
                            AND pe.source_type = CASE WHEN a.bank_transaction_id IS NOT NULL THEN 'bank' ELSE 'cash' END
                            AND pe.source_id = COALESCE(a.bank_transaction_id, a.cash_document_id)
                            AND (a.fx_entry_id IS NULL OR pe.id = a.fx_entry_id)
                            AND pe.posted_at IS NOT NULL AND pe.entry_date <= ?
                            AND (pe.reversed_by IS NULL OR prev.entry_date > ?)
                            AND pl.side = CASE WHEN payment_item.side = 'receivable' THEN 'credit' ELSE 'debit' END
                            AND EXISTS (
                                SELECT 1 FROM journal_entries item_entry
                                JOIN journal_entry_lines item_line ON item_line.entry_id = item_entry.id
                                     AND item_line.supplier_id = item_entry.supplier_id
                                 WHERE item_entry.supplier_id = payment_item.supplier_id
                                   AND item_entry.source_type = 'other_item'
                                   AND item_entry.source_id = payment_item.id
                                   AND item_entry.posted_at IS NOT NULL
                                   AND item_line.account_id = pl.account_id
                                   AND item_line.side = CASE WHEN payment_item.side = 'receivable' THEN 'debit' ELSE 'credit' END
                            )
                       )) OR (a.journal_allocation_id IS NOT NULL AND EXISTS (
                           SELECT 1 FROM journal_settlement_allocations oja
                           JOIN journal_entries pe ON pe.id = oja.entry_id AND pe.supplier_id = oja.supplier_id
                           " . JournalSettlementAllocationSql::lineJoin('oja', 'pl') . "
                           LEFT JOIN journal_entries prev ON prev.id = pe.reversed_by
                          WHERE oja.id = a.journal_allocation_id AND oja.supplier_id = a.supplier_id
                            AND pe.posted_at IS NOT NULL AND pe.entry_date <= ?
                            AND (pe.reversed_by IS NULL OR prev.entry_date > ?)
                            AND oja.side = CASE WHEN payment_item.side = 'receivable' THEN 'credit' ELSE 'debit' END
                            AND EXISTS (
                                SELECT 1 FROM journal_entries item_entry
                                JOIN journal_entry_lines item_line ON item_line.entry_id = item_entry.id
                                     AND item_line.supplier_id = item_entry.supplier_id
                                 WHERE item_entry.supplier_id = payment_item.supplier_id
                                   AND item_entry.source_type = 'other_item'
                                   AND item_entry.source_id = payment_item.id
                                   AND item_entry.posted_at IS NOT NULL
                                   AND item_line.account_id = oja.account_id
                                   AND item_line.side = CASE WHEN payment_item.side = 'receivable' THEN 'debit' ELSE 'credit' END
                            )
                       )))
                     GROUP BY a.other_item_id
                  ) paid ON paid.other_item_id = oi.id
                  " . self::otherItemRevaluationsSql($supplierId) . "
                 WHERE e.supplier_id = {$supplierId} AND e.source_type = 'other_item'
                   AND e.posted_at IS NOT NULL AND e.entry_date <= ?
                   AND (e.reversed_by IS NULL OR rev.entry_date > ?)
                   AND (ca.id = {$accountId} OR ca.parent_id = {$accountId})
                   AND l.side = CASE WHEN oi.side = 'receivable' THEN 'debit' ELSE 'credit' END
                   AND oi.deleted_at IS NULL
                   {$partnerFilter}{$dueFilter}
                 GROUP BY oi.id, oi.document_no, oi.issued_on, oi.due_on, oi.status,
                          oi.partner_id, cl.company_name, oi.partner_name, oi.currency, oi.amount,
                          oi.settled_outside_amount, paid.paid_sum, paid.paid_czk, fx.delta_czk
                HAVING " . self::openFilterSql($booked, $ratio, $adjustment) . $order;

        $map = static function (array $row): array {
            $booked = round((float) $row['booked_signed'], 2);
            $paid = (float) $row['paid_as_of'];
            $item = [
                'doc_type' => 'other_item',
                'doc_id' => (int) $row['doc_id'],
                'doc_no' => (string) $row['doc_no'],
                'issue_date' => (string) $row['issue_date'],
                'due_date' => (string) $row['due_date'],
                'status' => (string) $row['status'],
                'partner_id' => (int) $row['partner_id'],
                'partner_name' => (string) $row['partner_name'],
                'currency_code' => (string) $row['currency_code'],
                'booked_signed' => $booked,
                'foreign_signed' => $row['currency_code'] === 'CZK' ? 0.0
                    : ($booked < 0 ? -1 : 1) * (float) $row['amount_foreign'],
                'paid_ratio' => abs($booked) < 0.005 ? 0.0 : min(1.0, max(0.0, $paid / abs($booked))),
            ];
            if ($row['currency_code'] === 'EUR') {
                $sign = $booked < 0 ? -1 : 1;
                $delta = (float) $row['delta_czk'];
                $item['fx_booked'] = $sign * $delta;
                $item['fx_remaining'] = $sign * ($delta - max(0.0, $paid - abs($booked)));
                $item['remaining_foreign_signed'] = $sign * round((float) $row['amount_foreign'] - (float) $row['paid_foreign'], 2);
            }
            return $item;
        };
        $rows = $this->fetchDefinitiveOpenRows(
            $sql,
            static fn (string $pageSql): array => self::asOfParams($pageSql, $asOf),
            $map,
            $limit,
        );
        $origin = $limit !== null && count($rows) >= $limit
            ? []
            : $this->fetchOriginOtherItems($supplierId, $accountId, $asOf, $partnerId, $dueBefore, $orderByDue, $limit === null ? null : $limit - count($rows), $map);
        return array_merge($rows, $origin);
    }

    /**
     * Ostatní pohledávka / závazek založený ze zůstatku bez dokladu: předpisem není vlastní
     * zápis položky, ale část řádku převzatého zápisu (`journal_settlement_allocations`
     * druhu `origin`). Položka se neúčtuje, takže hlavní kniha ji nese jen tím původním
     * řádkem a saldokonto tak zůstatek nezdvojí. Úhrady jako u ostatních položek
     * (`other_item_allocations`), jen s bankovním či pokladním řádkem na tomtéž
     * saldokontním účtu, protože zápis položky, podle kterého se účet jinak ověřuje, neexistuje.
     * Storno položky platí od `released_on`, k dřívějšímu dni ji saldokonto dál ukazuje.
     *
     * Firma bez takové položky (naprostá většina) zaplatí jen bodový dotaz po indexu.
     *
     * @param callable(array<string,mixed>):array<string,mixed> $map
     * @return list<array<string,mixed>>
     */
    private function fetchOriginOtherItems(int $supplierId, int $accountId, string $asOf, ?int $partnerId, ?string $dueBefore, bool $orderByDue, ?int $limit, callable $map): array
    {
        $any = $this->db->pdo()->prepare(
            "SELECT 1 FROM journal_settlement_allocations WHERE supplier_id = ? AND doc_type = 'other_item' AND kind = 'origin' LIMIT 1"
        );
        $any->execute([$supplierId]);
        if ($any->fetchColumn() === false) {
            return [];
        }
        $partnerFilter = $partnerId === null ? '' : ' AND oi.partner_id = ' . $partnerId;
        $order = $orderByDue ? 'oi.due_on, oi.id' : 'partner_name, oi.due_on, oi.id';
        $sql = "SELECT oi.id AS doc_id, COALESCE(oi.document_no, CONCAT('#', oi.id)) AS doc_no,
                       oi.issued_on AS issue_date, oi.due_on AS due_date, oi.status,
                       COALESCE(oi.partner_id, -CAST(oi.id AS SIGNED)) AS partner_id,
                       COALESCE(cl.company_name, NULLIF(oi.partner_name, ''), 'Bez partnera') AS partner_name,
                       oi.currency AS currency_code, oi.amount AS amount_foreign,
                       ROUND(SUM(CASE WHEN l.side = 'debit' THEN ja.amount ELSE -ja.amount END), 2) AS booked_signed,
                       CASE WHEN oi.currency = 'EUR' THEN COALESCE(paid.paid_czk, 0) ELSE " . self::OTHER_ITEM_PAID_SQL . " END AS paid_as_of,
                       COALESCE(paid.paid_sum, 0) AS paid_foreign, COALESCE(fx.delta_czk, 0) AS delta_czk
                  FROM journal_settlement_allocations ja
                  JOIN journal_entries e ON e.id = ja.entry_id AND e.supplier_id = ja.supplier_id
                  " . JournalSettlementAllocationSql::lineJoin('ja', 'l') . "
                  JOIN chart_of_accounts ca ON ca.id = l.account_id
                  LEFT JOIN journal_entries rev ON rev.id = e.reversed_by
                  JOIN other_items oi ON oi.id = ja.doc_id AND oi.supplier_id = ja.supplier_id
                  LEFT JOIN clients cl ON cl.id = oi.partner_id AND cl.supplier_id = oi.supplier_id
                  LEFT JOIN (
                    SELECT a.other_item_id, SUM(a.amount) AS paid_sum, SUM(a.principal_czk) AS paid_czk
                      FROM other_item_allocations a
                      JOIN other_items payment_item ON payment_item.id = a.other_item_id
                           AND payment_item.supplier_id = a.supplier_id
                     WHERE a.supplier_id = {$supplierId}
                       AND a.other_item_id IN (SELECT oja.doc_id FROM journal_settlement_allocations oja
                                                WHERE oja.supplier_id = {$supplierId} AND oja.doc_type = 'other_item'
                                                  AND oja.kind = 'origin')
                       AND (a.reversed_on IS NULL OR a.reversed_on > ?)
                       AND ((a.journal_allocation_id IS NULL AND EXISTS (
                           SELECT 1 FROM journal_entries pe
                           JOIN journal_entry_lines pl ON pl.entry_id = pe.id AND pl.supplier_id = pe.supplier_id
                           JOIN chart_of_accounts pca ON pca.id = pl.account_id
                           LEFT JOIN journal_entries prev ON prev.id = pe.reversed_by
                          WHERE pe.supplier_id = a.supplier_id
                            AND pe.source_type = CASE WHEN a.bank_transaction_id IS NOT NULL THEN 'bank' ELSE 'cash' END
                            AND pe.source_id = COALESCE(a.bank_transaction_id, a.cash_document_id)
                            AND (a.fx_entry_id IS NULL OR pe.id = a.fx_entry_id)
                            AND pe.posted_at IS NOT NULL AND pe.entry_date <= ?
                            AND (pe.reversed_by IS NULL OR prev.entry_date > ?)
                            AND pl.side = CASE WHEN payment_item.side = 'receivable' THEN 'credit' ELSE 'debit' END
                            AND (pca.id = {$accountId} OR pca.parent_id = {$accountId})
                       )) OR (a.journal_allocation_id IS NOT NULL AND EXISTS (
                           SELECT 1 FROM journal_settlement_allocations oja
                           JOIN journal_entries pe ON pe.id = oja.entry_id AND pe.supplier_id = oja.supplier_id
                           " . JournalSettlementAllocationSql::lineJoin('oja', 'pl') . "
                           JOIN chart_of_accounts pca ON pca.id = pl.account_id
                           LEFT JOIN journal_entries prev ON prev.id = pe.reversed_by
                          WHERE oja.id = a.journal_allocation_id AND oja.supplier_id = a.supplier_id
                            AND pe.posted_at IS NOT NULL AND pe.entry_date <= ?
                            AND (pe.reversed_by IS NULL OR prev.entry_date > ?)
                            AND oja.side = CASE WHEN payment_item.side = 'receivable' THEN 'credit' ELSE 'debit' END
                            AND (pca.id = {$accountId} OR pca.parent_id = {$accountId})
                       )))
                     GROUP BY a.other_item_id
                  ) paid ON paid.other_item_id = oi.id
                  " . self::otherItemRevaluationsSql($supplierId) . "
                 WHERE ja.supplier_id = {$supplierId} AND ja.kind = 'origin' AND ja.doc_type = 'other_item'
                   AND e.posted_at IS NOT NULL AND e.entry_date <= ?
                   AND (e.reversed_by IS NULL OR rev.entry_date > ?)
                   AND (ca.id = {$accountId} OR ca.parent_id = {$accountId})
                   AND (ja.released_on IS NULL OR ja.released_on > ?)
                   AND oi.deleted_at IS NULL
                   {$partnerFilter}" . self::dueBeforeSql('oi', $dueBefore, 'due_on') . "
                 GROUP BY oi.id, oi.document_no, oi.issued_on, oi.due_on, oi.status,
                          oi.partner_id, cl.company_name, oi.partner_name, oi.currency, oi.amount,
                          oi.settled_outside_amount, paid.paid_sum, paid.paid_czk, fx.delta_czk
                 ORDER BY {$order}";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(self::asOfParams($sql, $asOf));
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $item = $map($row);
            if (self::settlementAmounts((float) $item['booked_signed'], (float) $item['paid_ratio'],
                (float) ($item['fx_remaining'] ?? 0))['open']) {
                $out[] = $item;
                if ($limit !== null && count($out) >= $limit) {
                    break;
                }
            }
        }
        return $out;
    }

    private static function otherItemRevaluationsSql(int $supplierId): string
    {
        return "LEFT JOIN (
            SELECT f.other_item_id, SUM(f.delta_czk) AS delta_czk
              FROM other_item_fx_revaluations f
              JOIN journal_entries fe ON fe.id = f.journal_entry_id AND fe.supplier_id = f.supplier_id
              LEFT JOIN journal_entries fr ON fr.id = fe.reversed_by AND fr.supplier_id = fe.supplier_id
             WHERE f.supplier_id = {$supplierId} AND fe.posted_at IS NOT NULL AND fe.entry_date <= ?
               AND (fe.reversed_by IS NULL OR fr.entry_date > ?)
             GROUP BY f.other_item_id
        ) fx ON fx.other_item_id = oi.id AND oi.currency = 'EUR'";
    }

    /**
     * Doklady zastoupené v POČÁTEČNÍCH STAVECH: vznikly před začátkem vedení účetnictví
     * v MyÚčtu (převod z jiného programu, aktivace účetnictví), jejich předpis je jen
     * v otevíracím zápisu a doklad je na něj navázaný ({@see OpeningBalanceDocuments}).
     * Vlastní zápis nemají, takže je hlavní zdroje sestavy (vazba přes `source_id`)
     * nevidí — a neuhrazená faktura minulého roku tak chyběla v saldokontu, přestože
     * počáteční stav účtu ji nese.
     *
     * Bere se doklad navázaný na živý otevírací zápis s řádkem na tomto účtu, který
     * vlastní předpis nemá. Předpisem je částka dokladu v Kč; úhrady jako u ostatních
     * položek k asOf. Vydaná faktura započte i úhradu z doby před počátečním stavem
     * (`paid_total` nad evidovanými platbami), jinak by částečně uhrazená faktura
     * svítila celou částkou. Záloha (314) se čerpá vyúčtovací fakturou nebo DDKP
     * stejně jako ve {@see fetchPaidAdvances}.
     *
     * @param 'documents'|'advances' $scope doklady saldokontních účtů, nebo zálohy na 314
     * @return list<array<string,mixed>>
     */
    private function fetchOpeningDocuments(
        int $supplierId,
        int $accountId,
        string $asOf,
        string $scope,
        ?int $partnerId = null,
        ?string $dueBefore = null,
    ): array {
        $pdo = $this->db->pdo();
        // Otevírací zápis je jediný zápis s řádky na všech účtech a doklad účet nenese:
        // účet se proto určí druhem dokladu, jak ho doklady MyÚčta účtují - vydaná
        // faktura 311, přijatá 321, přijatá záloha 314.
        $code = $pdo->prepare('SELECT COALESCE(p.account_code, a.account_code) FROM chart_of_accounts a LEFT JOIN chart_of_accounts p ON p.id = a.parent_id WHERE a.id = ?');
        $code->execute([$accountId]);
        $synthetic = substr((string) $code->fetchColumn(), 0, 3);
        if ($scope === 'advances' ? $synthetic !== '314' : !in_array($synthetic, ['311', '321'], true)) {
            return [];
        }
        $onOpening = static fn (string $docType, string $alias): string =>
            "EXISTS (SELECT 1 FROM journal_entry_document_links ol
                       JOIN journal_entries oe ON oe.id = ol.entry_id AND oe.supplier_id = ol.supplier_id
                       JOIN journal_entry_lines oln ON oln.entry_id = oe.id AND oln.supplier_id = oe.supplier_id
                       JOIN chart_of_accounts oca ON oca.id = COALESCE(ol.opening_account_id, oln.account_id) AND oca.supplier_id = ol.supplier_id
                      WHERE ol.supplier_id = {$alias}.supplier_id AND ol.doc_type = '{$docType}' AND ol.doc_id = {$alias}.id
                        AND oe.source_type = 'opening' AND oe.posted_at IS NOT NULL AND oe.reversed_by IS NULL
                        AND oe.entry_date <= ?
                        AND (oca.id = {$accountId} OR oca.parent_id = {$accountId}))
             AND NOT " . DocumentPostingGroup::activePostingExistsSql("'{$docType}'", "{$alias}.id", "{$alias}.supplier_id");
        $home = static fn (string $amount, string $alias): string =>
            "(CASE WHEN {$alias}.exchange_rate IS NULL OR cur.code = 'CZK' THEN {$amount} ELSE ROUND({$amount} * {$alias}.exchange_rate, 2) END)";
        $out = [];

        if ($scope === 'documents') {
            if ($synthetic === '311') {
                $sql = "SELECT d.id, COALESCE(NULLIF(d.varsymbol, ''), CONCAT('#', d.id)) AS doc_no, d.issue_date, d.due_date, d.status,
                               cl.id AS partner_id, cl.company_name AS partner_name, cur.code AS currency_code,
                               " . IssuedCzkAmounts::grossSql('d', $home('d.total_with_vat', 'd')) . " AS booked,
                               CASE WHEN d.import_total_with_vat_czk IS NOT NULL THEN d.total_with_vat ELSE 0 END AS foreign_booked,
                               d.amount_to_pay, d.paid_total, d.invoice_type, d.paid_at, d.parent_invoice_id,
                               (SELECT COALESCE(SUM(ip.amount), 0) FROM invoice_payments ip
                                  LEFT JOIN bank_transactions ipbt ON ipbt.id = ip.bank_transaction_id
                                 WHERE ip.invoice_id = d.id AND COALESCE(DATE(ipbt.posted_at), ip.paid_on) <= ?) AS paid_as_of,
                               (SELECT COALESCE(SUM(ip.amount), 0) FROM invoice_payments ip WHERE ip.invoice_id = d.id) AS paid_all
                          FROM invoices d
                          JOIN clients cl ON cl.id = d.client_id
                          JOIN currencies cur ON cur.id = d.currency_id
                         WHERE d.supplier_id = {$supplierId} AND d.status NOT IN ('draft', 'cancelled')
                           AND " . $onOpening('invoice', 'd') . self::partnerSql($partnerId) . self::dueBeforeSql('d', $dueBefore);
                $stmt = $pdo->prepare($sql);
                $stmt->execute(self::asOfParams($sql, $asOf));
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $toPay = abs((float) $r['amount_to_pay']);
                    $prior = max(0.0, abs((float) $r['paid_total']) - (float) $r['paid_all']);
                    $ratio = $toPay < 0.005 ? 1.0 : min(1.0, max(0.0, ((float) $r['paid_as_of'] + $prior) / $toPay));
                    // Proplacený nebo započtený dobropis z počátečních stavů v `invoice_payments` není
                    // (peníze tečou opačně), uzavírá ho stav dokladu shodně s fetchOpenInvoices.
                    if (CreditNoteRefundExpr::isRefundedAsOf((string) $r['invoice_type'], (string) $r['status'],
                        $r['paid_at'] !== null ? (string) $r['paid_at'] : null, $asOf, (float) $r['amount_to_pay'],
                        $r['parent_invoice_id'] !== null ? (int) $r['parent_invoice_id'] : null)) {
                        $ratio = 1.0;
                    }
                    $out[] = self::openingItem('invoice', $r, round((float) $r['booked'], 2), $ratio);
                }
            }

            if ($synthetic === '321') {
                $bankAmount = PurchaseSettledExpr::bankAmountSql('pm', 'bt', 'bs', 'd', 'cur');
                $cashAmount = PurchaseSettledExpr::cashAmountSql('cd', 'd', 'cur');
                $sql = "SELECT d.id, COALESCE(NULLIF(d.vendor_invoice_number, ''), NULLIF(d.varsymbol, ''), CONCAT('#', d.id)) AS doc_no,
                               d.issue_date, d.due_date, d.status, d.paid_at,
                               cl.id AS partner_id, cl.company_name AS partner_name, cur.code AS currency_code,
                               {$home('d.total_with_vat', 'd')} AS booked, d.amount_to_pay,
                               (SELECT COALESCE(SUM({$bankAmount}), 0) FROM payment_matches pm
                                  JOIN bank_transactions bt ON bt.id = pm.bank_transaction_id
                                  JOIN bank_statements bs ON bs.id = bt.statement_id
                                 WHERE pm.supplier_id = d.supplier_id AND pm.purchase_invoice_id = d.id AND DATE(bt.posted_at) <= ?)
                             + (SELECT COALESCE(SUM({$cashAmount}), 0) FROM cash_documents cd
                                 WHERE cd.supplier_id = d.supplier_id AND cd.purchase_invoice_id = d.id AND cd.status = 'posted' AND cd.issue_date <= ?) AS paid,
                               " . PurchaseSettledExpr::offsetSettledAsOf('d') . " + d.settled_outside_amount AS offset_paid
                          FROM purchase_invoices d
                          JOIN clients cl ON cl.id = d.vendor_id
                          JOIN currencies cur ON cur.id = d.currency_id
                         WHERE d.supplier_id = {$supplierId} AND d.status NOT IN ('draft', 'cancelled') AND d.document_kind <> 'advance'
                           AND " . $onOpening('purchase_invoice', 'd') . self::partnerSql($partnerId) . self::dueBeforeSql('d', $dueBefore);
                $stmt = $pdo->prepare($sql);
                $stmt->execute(self::asOfParams($sql, $asOf));
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $toPay = abs((float) $r['amount_to_pay']);
                    // Uhrazený doklad je k datu úhrady vyrovnaný celý: část mohl uhradit už před
                    // počátečním stavem, a ta v evidovaných úhradách není (přijatý doklad nemá
                    // obdobu `paid_total`). Počáteční stav účtu ji pak také nenese.
                    $paidByStatus = (string) $r['status'] === 'paid'
                        && ($r['paid_at'] === null || substr((string) $r['paid_at'], 0, 10) <= $asOf);
                    $ratio = $paidByStatus || $toPay < 0.005 ? 1.0 : min(1.0, max(0.0,
                        ((float) $r['paid'] * ((float) $r['amount_to_pay'] < 0 ? -1 : 1) + abs((float) $r['offset_paid'])) / $toPay));
                    // Závazek je na 321 kreditní: orientace jako fetchOpenPurchases (debet − kredit).
                    $out[] = self::openingItem('purchase_invoice', $r, -round((float) $r['booked'], 2), $ratio);
                }
            }
            return array_values(array_filter($out, static fn (array $i): bool => self::settlementAmounts($i['booked_signed'], $i['paid_ratio'])['open']));
        }

        $sql = "SELECT d.id, COALESCE(NULLIF(d.vendor_invoice_number, ''), NULLIF(d.varsymbol, ''), CONCAT('#', d.id)) AS doc_no,
                       d.issue_date, d.due_date, d.status,
                       cl.id AS partner_id, cl.company_name AS partner_name, cur.code AS currency_code,
                       {$home('d.total_with_vat', 'd')} AS booked, {$home('d.total_vat', 'd')} AS vat,
                       (SELECT COUNT(*) FROM purchase_invoices td WHERE td.supplier_id = d.supplier_id AND td.parent_purchase_invoice_id = d.id
                           AND td.document_kind = 'tax_document' AND td.status NOT IN ('draft', 'cancelled')) AS tax_documents,
                       (SELECT COALESCE(SUM(CASE WHEN td.exchange_rate IS NULL OR tcur.code = 'CZK' THEN td.total_vat
                                                 ELSE ROUND(td.total_vat * td.exchange_rate, 2) END), 0)
                          FROM purchase_invoices td
                          JOIN currencies tcur ON tcur.id = td.currency_id
                         WHERE td.supplier_id = d.supplier_id AND td.parent_purchase_invoice_id = d.id
                           AND td.document_kind = 'tax_document' AND td.status NOT IN ('draft', 'cancelled')
                           AND NOT " . DocumentPostingGroup::activePostingExistsSql("'purchase_invoice'", 'td.id', 'td.supplier_id') . "
                           AND td.issue_date < (
                               SELECT MIN(pe.entry_date) FROM journal_entry_document_links pl
                                 JOIN journal_entries pe ON pe.id = pl.entry_id AND pe.supplier_id = pl.supplier_id
                                WHERE pl.supplier_id = d.supplier_id AND pl.doc_type = 'purchase_invoice' AND pl.doc_id = d.id
                                  AND pe.source_type = 'opening' AND pe.reversed_by IS NULL)) AS prior_tax_vat,
                       (SELECT COALESCE(SUM(CASE WHEN " . self::txCurrencySql('bt', 'bs') . " = 'CZK' THEN pm.amount
                                                 ELSE COALESCE((SELECT SUM(rl.signed_amount)
                                                                  FROM journal_entries re
                                                                  JOIN journal_entry_lines rl ON rl.entry_id = re.id AND rl.supplier_id = re.supplier_id
                                                                       AND rl.side = 'credit'
                                                                  JOIN chart_of_accounts rca ON rca.id = rl.account_id
                                                                 WHERE re.supplier_id = pm.supplier_id AND re.source_type = 'bank'
                                                                   AND re.source_id = bt.id AND re.posted_at IS NOT NULL AND re.reversed_by IS NULL
                                                                   AND (rca.id = {$accountId} OR rca.parent_id = {$accountId})), pm.amount) END), 0)
                          FROM payment_matches pm
                          JOIN bank_transactions bt ON bt.id = pm.bank_transaction_id AND bt.amount > 0
                          JOIN bank_statements bs ON bs.id = bt.statement_id
                         WHERE pm.supplier_id = d.supplier_id AND pm.purchase_invoice_id = d.id AND DATE(bt.posted_at) <= ?)
                     + (SELECT COALESCE(SUM(CASE WHEN ch.document_kind = 'tax_document'
                                                 THEN (CASE WHEN l.side = 'credit' THEN l.signed_amount ELSE -l.signed_amount END)
                                                 WHEN l.side = 'credit' THEN l.signed_amount ELSE 0 END), 0)
                          FROM purchase_invoices ch
                          JOIN (" . DocumentPostingGroup::entriesSql('purchase_invoice', $supplierId) . ") de ON de.doc_id = ch.id
                          JOIN journal_entries e ON e.supplier_id = ch.supplier_id AND e.id = de.entry_id
                          JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                          JOIN chart_of_accounts ca ON ca.id = l.account_id
                          LEFT JOIN journal_entries rev ON rev.id = e.reversed_by
                         WHERE ch.supplier_id = d.supplier_id
                           AND (ch.advance_purchase_invoice_id = d.id
                                OR (ch.document_kind IN ('tax_document', 'credit_note') AND ch.parent_purchase_invoice_id = d.id AND ch.advance_purchase_invoice_id IS NULL))
                           AND e.posted_at IS NOT NULL AND e.entry_date <= ?
                           AND (e.reversed_by IS NULL OR rev.entry_date > ?)
                           AND (ca.id = {$accountId} OR ca.parent_id = {$accountId}))
                     + (SELECT COALESCE(SUM(cd.total_amount), 0) FROM cash_documents cd
                         WHERE cd.supplier_id = d.supplier_id AND cd.purchase_invoice_id = d.id
                           AND cd.doc_type = 'in' AND cd.status = 'posted' AND cd.issue_date <= ?)
                     + (SELECT COALESCE(SUM(pad.amount), 0) FROM purchase_advance_deductions pad
                         WHERE pad.supplier_id = d.supplier_id AND pad.advance_invoice_id = d.id
                           AND " . self::advanceDeductionCountsSql('pad', 'purchase_invoice', '?') . ") AS settled
                  FROM purchase_invoices d
                  JOIN clients cl ON cl.id = d.vendor_id
                  JOIN currencies cur ON cur.id = d.currency_id
                 WHERE d.supplier_id = {$supplierId} AND d.status NOT IN ('draft', 'cancelled') AND d.document_kind = 'advance'
                   AND NOT " . OpeningBalanceDocuments::xlsxImportedSql('purchase_invoice', 'd') . "
                   AND " . $onOpening('purchase_invoice', 'd') . self::partnerSql($partnerId) . self::dueBeforeSql('d', $dueBefore);
        $stmt = $pdo->prepare($sql);
        $stmt->execute(self::asOfParams($sql, $asOf));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $allocated = $this->advanceAllocations($supplierId, 'purchase_invoice', $accountId, $asOf, array_map(static fn (array $r): int => (int) $r['id'], $rows));
        foreach ($rows as $r) {
            // DPH zálohy zaplacené před počátečním stavem čerpal DDKP minulého roku, počáteční
            // stav zálohového účtu tak nese jen základ: bez DDKP mezi převedenými doklady DPH zálohy,
            // jinak DPH DDKP vystavených před počátečním stavem bez vlastního zápisu (převzatých
            // jako doklad minulého roku, i když DPH z nich uplatnil až vybraný rok).
            $booked = round((float) $r['booked'] - (float) $r['prior_tax_vat']
                - ((int) $r['tax_documents'] === 0 ? (float) $r['vat'] : 0.0), 2);
            $settled = (float) $r['settled'] + ($allocated[(int) $r['id']] ?? 0.0);
            $ratio = $booked > 0.0 ? min(1.0, max(0.0, $settled / $booked)) : 0.0;
            // Zálohu z počátečního stavu vyrovná čerpání konečnou fakturou (`settled` ho nese)
            // nebo rozpad ručního zápisu na zálohu.
            // Debet ZDD na zálohovém účtu tu pohybem zálohy není (na rozdíl od fetchPaidAdvances):
            // předpis položky je záloha zaplacená před počátečním stavem, který ji už nese.
            $out[] = [...self::openingItem('purchase_invoice', $r, $booked, $ratio), 'settleable' => true];
        }
        return array_values(array_filter($out, static fn (array $i): bool => self::settlementAmounts($i['booked_signed'], $i['paid_ratio'])['open']));
    }

    /**
     * Záloha placená v konečné faktuře: přijatá faktura, jejíž předpis má DEBET na
     * zálohovém účtu (typicky „záloha na služby" v měsíční faktuře nájmu, kterou
     * vyúčtuje až roční vyúčtování služeb). Zálohový doklad k ní neexistuje, takže ji
     * {@see fetchPaidAdvances} nevidí a hlavní kniha ji přitom nese. Položkou je debet
     * předpisu na účtu; vyúčtování na ni vazbu nenese, proto zůstává otevřená, dokud
     * nevznikne čerpání (`purchase_advance_deductions`, záloha = tato faktura).
     *
     * @return list<array<string,mixed>>
     */
    private function fetchInvoicePrepayments(int $supplierId, int $accountId, string $asOf, ?int $partnerId = null, ?string $dueBefore = null): array
    {
        $sql = "SELECT d.id, COALESCE(NULLIF(d.vendor_invoice_number, ''), NULLIF(d.varsymbol, ''), CONCAT('#', d.id)) AS doc_no,
                       d.issue_date, d.due_date, d.status,
                       cl.id AS partner_id, cl.company_name AS partner_name, cur.code AS currency_code,
                       e.id AS entry_id, l.side, l.signed_amount, l.account_id,
                       (SELECT COALESCE(SUM(pad.amount), 0) FROM purchase_advance_deductions pad
                         WHERE pad.supplier_id = d.supplier_id AND pad.advance_invoice_id = d.id
                           AND " . self::advanceDeductionCountsSql('pad', 'purchase_invoice', '?') . ") AS settled
                  FROM (" . DocumentPostingGroup::entriesSql('purchase_invoice', $supplierId) . ") de
                  JOIN purchase_invoices d ON d.id = de.doc_id AND d.supplier_id = {$supplierId}
                  JOIN journal_entries e ON e.supplier_id = d.supplier_id AND e.id = de.entry_id
                  JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                  JOIN chart_of_accounts ca ON ca.id = l.account_id
                  LEFT JOIN journal_entries rev ON rev.id = e.reversed_by
                  JOIN clients cl ON cl.id = d.vendor_id
                  JOIN currencies cur ON cur.id = d.currency_id
                 WHERE d.supplier_id = {$supplierId} AND d.document_kind IN ('invoice', 'credit_note')
                   AND d.status NOT IN ('draft', 'cancelled')
                   AND e.posted_at IS NOT NULL AND e.entry_date <= ? AND (e.reversed_by IS NULL OR rev.entry_date > ?)
                   AND (ca.id = {$accountId} OR ca.parent_id = {$accountId})
                   AND EXISTS (SELECT 1 FROM journal_entry_lines dl JOIN chart_of_accounts dca ON dca.id = dl.account_id
                                WHERE dl.entry_id = e.id AND dl.supplier_id = e.supplier_id
                                  AND (dl.side = 'debit') = (dl.signed_amount > 0)
                                  AND (dca.id = {$accountId} OR dca.parent_id = {$accountId}))"
                   . self::partnerSql($partnerId) . self::dueBeforeSql('d', $dueBefore) . "
                 ORDER BY d.id, e.id, l.id";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(self::asOfParams($sql, $asOf));
        $docs = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $docs[(int) $r['id']]['row'] = $r;
            $docs[(int) $r['id']]['lines'][(int) $r['entry_id']][] = $r;
        }
        $credited = $this->creditNotesOnPrepayments($supplierId, $accountId, $asOf, array_keys($docs));
        $allocated = $this->advanceAllocations($supplierId, 'purchase_invoice', $accountId, $asOf, array_keys($docs));
        $out = [];
        foreach ($docs as $docId => $doc) {
            // Debet, ke kterému má tentýž zápis stejně velký kredit na jiné analytice účtu,
            // je přeúčtování uvnitř zálohového účtu (např. DPH zálohy 314.641 / 314.640 v
            // konečné faktuře z Money S3), ne záloha placená fakturou.
            // Strana řádku podle znaménka jako v hlavní knize: červené storno debetu
            // (ABRA Flexi tak účtuje odpočet zálohy, 314 MD −x / 321 D −x) je pohyb na
            // DAL, tedy čerpání zálohy. To vede `purchase_advance_deductions` u zálohy;
            // jako záporná záloha placená fakturou by se odečetlo podruhé.
            $booked = 0.0;
            foreach ($doc['lines'] as $lines) {
                $credits = [];
                $debits = [];
                foreach ($lines as $l) {
                    $signed = round((float) $l['signed_amount'], 2);
                    $debit = ($l['side'] === 'debit') === ($signed > 0);
                    if ($debit) {
                        $debits[] = [(int) $l['account_id'], abs($signed)];
                    } else {
                        $credits[] = [(int) $l['account_id'], abs($signed)];
                    }
                }
                foreach ($debits as [$debitAccount, $amount]) {
                    foreach ($credits as $i => [$creditAccount, $creditAmount]) {
                        if ($creditAccount !== $debitAccount && abs($creditAmount - $amount) < 0.005) {
                            unset($credits[$i]);
                            continue 2;
                        }
                    }
                    $booked += $amount;
                }
            }
            $booked = round($booked, 2);
            if ($booked < 0.005) {
                continue;
            }
            $settled = (float) $doc['row']['settled'] + ($credited[$docId] ?? 0.0) + ($allocated[$docId] ?? 0.0);
            $ratio = min(1.0, max(0.0, $settled / $booked));
            $item = [...self::openingItem('purchase_invoice', $doc['row'], $booked, $ratio), 'settleable' => true];
            if (self::settlementAmounts($item['booked_signed'], $item['paid_ratio'])['open']) {
                $out[] = $item;
            }
        }
        return $out;
    }

    /**
     * Rozpad řádků ručních zápisů na zálohu na zálohovém účtu `$accountId` (vč. analytik),
     * agregace `doc_id`, `settled` (Kč, kladné = čerpá zálohu). Jen výslovné rozpady
     * (`journal_settlement_allocations`), ne stará vazba bez částky: ta zálohové položky
     * nikdy nevyrovnávala a její započtení by změnilo saldo existujících dat.
     *
     * @param 'invoice'|'purchase_invoice' $docType
     */
    private static function advanceAllocationsSql(string $docType, int $supplierId, int $accountId, string $asOfExpr): string
    {
        return JournalSettlementAllocationSql::settledSql($docType, LinkedManualSettlementSql::accountIdPredicate($accountId), (string) $supplierId, $asOfExpr);
    }

    /**
     * {@see advanceAllocationsSql()} pro vybrané doklady jedním dotazem.
     *
     * @param 'invoice'|'purchase_invoice' $docType
     * @param list<int> $docIds
     * @return array<int,float> čerpáno rozpadem podle id dokladu (Kč)
     */
    private function advanceAllocations(int $supplierId, string $docType, int $accountId, string $asOf, array $docIds): array
    {
        if ($docIds === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk(array_values(array_unique($docIds)), 500) as $chunk) {
            $sql = 'SELECT ja.doc_id, ja.settled FROM (' . self::advanceAllocationsSql($docType, $supplierId, $accountId, '?') . ') ja
                     WHERE ja.doc_id IN (' . implode(',', array_map('intval', $chunk)) . ')';
            $stmt = $this->db->pdo()->prepare($sql);
            $stmt->execute(self::asOfParams($sql, $asOf));
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[(int) $r['doc_id']] = round((float) $r['settled'], 2);
            }
        }
        return $out;
    }

    /**
     * Dobropis k faktuře se zálohou placenou fakturou ({@see fetchInvoicePrepayments}): opravný
     * doklad vrací debet zálohového účtu kreditem (321 MD / 314 D). Hlavní kniha je pak na nule,
     * jenže položka čekala jen na čerpání vyúčtováním a svítila dál celou částkou bez cesty, jak
     * ji uzavřít. Vyrovnáním je čistý kredit dobropisu na účtu, pokud je s fakturou svázaný
     * (`parent_purchase_invoice_id`, nebo zápočet dobropisu `credit_note_offsets`). Dobropis,
     * který zálohu čerpá jako konečný doklad (`purchase_advance_deductions`), se nepočítá:
     * jeho čerpání už nese `settled`.
     *
     * @param list<int> $docIds
     * @return array<int,float> vyrovnáno dobropisy podle id faktury (Kč)
     */
    private function creditNotesOnPrepayments(int $supplierId, int $accountId, string $asOf, array $docIds): array
    {
        if ($docIds === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($docIds, 500) as $chunk) {
            $ids = implode(',', array_map('intval', $chunk));
            $sql = "SELECT lnk.doc_id, SUM(CASE WHEN l.side = 'credit' THEN l.signed_amount ELSE -l.signed_amount END) AS credited
                      FROM (SELECT cn.parent_purchase_invoice_id AS doc_id, cn.id AS credit_note_id
                              FROM purchase_invoices cn
                             WHERE cn.supplier_id = {$supplierId} AND cn.parent_purchase_invoice_id IN ({$ids})
                               AND cn.document_kind = 'credit_note' AND cn.status NOT IN ('draft', 'cancelled')
                            UNION
                            SELECT o.invoice_id, o.credit_note_id
                              FROM credit_note_offsets o
                              JOIN purchase_invoices ocn ON ocn.id = o.credit_note_id AND ocn.supplier_id = o.supplier_id
                             WHERE o.supplier_id = {$supplierId} AND o.doc_type = 'purchase_invoice' AND o.invoice_id IN ({$ids})
                               AND ocn.document_kind = 'credit_note' AND ocn.status NOT IN ('draft', 'cancelled')) lnk
                      JOIN (" . DocumentPostingGroup::entriesSql('purchase_invoice', $supplierId) . ") de ON de.doc_id = lnk.credit_note_id
                      JOIN journal_entries e ON e.supplier_id = {$supplierId} AND e.id = de.entry_id
                      JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                      JOIN chart_of_accounts ca ON ca.id = l.account_id
                      LEFT JOIN journal_entries rev ON rev.id = e.reversed_by
                     WHERE e.posted_at IS NOT NULL AND e.entry_date <= ? AND (e.reversed_by IS NULL OR rev.entry_date > ?)
                       AND (ca.id = {$accountId} OR ca.parent_id = {$accountId})
                       AND NOT EXISTS (SELECT 1 FROM purchase_advance_deductions pad
                                        WHERE pad.supplier_id = {$supplierId} AND pad.advance_invoice_id = lnk.doc_id
                                          AND pad.final_invoice_id = lnk.credit_note_id)
                     GROUP BY lnk.doc_id";
            $stmt = $this->db->pdo()->prepare($sql);
            $stmt->execute(self::asOfParams($sql, $asOf));
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[(int) $r['doc_id']] = max(0.0, round((float) $r['credited'], 2));
            }
        }
        return $out;
    }

    /**
     * Uhrazeno před zaúčtováním dokladu: úhrada spárovaná s dokladem a zaúčtovaná na
     * saldokontní účet k rozvahovému dni, jehož předpis je až po něm (nájem za listopad
     * placený v říjnu). Hlavní kniha úhradu nese, doklad ne, takže bez téhle položky
     * vychází rozdíl. Položkou je úhrada se znaménkem přeplatku; jakmile je doklad
     * k rozvahovému dni zaúčtovaný, vyrovná ji jeho vlastní řádek a tady zmizí.
     * Proforma a daňový doklad k platbě se nezaúčtovávají nikdy, platbu na nich řeší
     * zálohové položky ({@see fetchInvoicePrepayments}). Zaúčtováním je i zápis skupiny
     * zaúčtování (`journal_document_postings`, převod účtující doklad po řádcích bez
     * `source_id`), stejně jako u předpisu ve {@see fetchOpenPurchases}.
     *
     * @return list<array<string,mixed>>
     */
    private function fetchPaidBeforeBooking(int $supplierId, int $accountId, string $asOf, ?int $partnerId = null): array
    {
        $bookedLater = static fn (string $type): string =>
            "NOT EXISTS (SELECT 1 FROM journal_entries own LEFT JOIN journal_entries orev ON orev.id = own.reversed_by
                          WHERE own.supplier_id = d.supplier_id AND own.source_type = '{$type}' AND own.source_id = d.id
                            AND own.posted_at IS NOT NULL AND own.entry_date <= ? AND (own.reversed_by IS NULL OR orev.entry_date > ?))
             AND NOT EXISTS (SELECT 1 FROM journal_document_postings gp
                               JOIN journal_entries ge ON ge.id = gp.entry_id AND ge.supplier_id = gp.supplier_id
                               LEFT JOIN journal_entries grev ON grev.id = ge.reversed_by
                              WHERE gp.supplier_id = d.supplier_id AND gp.doc_type = '{$type}' AND gp.doc_id = d.id
                                AND ge.posted_at IS NOT NULL AND ge.entry_date <= ? AND (ge.reversed_by IS NULL OR grev.entry_date > ?))
             AND NOT EXISTS (SELECT 1 FROM journal_entry_document_links ol JOIN journal_entries oe ON oe.id = ol.entry_id
                              WHERE ol.supplier_id = d.supplier_id AND ol.doc_type = '{$type}' AND ol.doc_id = d.id AND oe.source_type = 'opening')";
        $bankOnAccount = static fn (string $txExpr, string $side): string =>
            "EXISTS (SELECT 1 FROM journal_entries be
                       JOIN journal_entry_lines bl ON bl.entry_id = be.id AND bl.supplier_id = be.supplier_id AND bl.side = '{$side}'
                       JOIN chart_of_accounts bca ON bca.id = bl.account_id
                       LEFT JOIN journal_entries brev ON brev.id = be.reversed_by
                      WHERE be.supplier_id = d.supplier_id AND be.source_type = 'bank' AND be.source_id = {$txExpr}
                        AND be.posted_at IS NOT NULL AND be.entry_date <= ? AND (be.reversed_by IS NULL OR brev.entry_date > ?)
                        AND (bca.id = {$accountId} OR bca.parent_id = {$accountId}))";
        $queries = [
            ['purchase_invoice', 1.0,
                "SELECT d.id, COALESCE(NULLIF(d.vendor_invoice_number, ''), NULLIF(d.varsymbol, ''), CONCAT('#', d.id)) AS doc_no,
                        d.issue_date, d.due_date, d.status, cl.id AS partner_id, cl.company_name AS partner_name, cur.code AS currency_code,
                        SUM(pm.amount) AS paid
                   FROM purchase_invoices d
                   JOIN payment_matches pm ON pm.supplier_id = d.supplier_id AND pm.purchase_invoice_id = d.id
                   JOIN bank_transactions bt ON bt.id = pm.bank_transaction_id AND bt.amount < 0
                   JOIN clients cl ON cl.id = d.vendor_id
                   JOIN currencies cur ON cur.id = d.currency_id
                  WHERE d.supplier_id = {$supplierId} AND d.status NOT IN ('draft', 'cancelled') AND d.document_kind IN ('invoice', 'credit_note')
                    AND " . $bookedLater('purchase_invoice') . ' AND ' . $bankOnAccount('bt.id', 'debit') . self::partnerSql($partnerId) . '
                  GROUP BY d.id, doc_no, d.issue_date, d.due_date, d.status, cl.id, cl.company_name, cur.code'],
            ['invoice', -1.0,
                "SELECT d.id, COALESCE(NULLIF(d.varsymbol, ''), CONCAT('#', d.id)) AS doc_no,
                        d.issue_date, d.due_date, d.status, cl.id AS partner_id, cl.company_name AS partner_name, cur.code AS currency_code,
                        SUM(ip.amount) AS paid
                   FROM invoices d
                   JOIN invoice_payments ip ON ip.supplier_id = d.supplier_id AND ip.invoice_id = d.id AND ip.bank_transaction_id IS NOT NULL
                   JOIN clients cl ON cl.id = d.client_id
                   JOIN currencies cur ON cur.id = d.currency_id
                  WHERE d.supplier_id = {$supplierId} AND d.status NOT IN ('draft', 'cancelled') AND cur.code = 'CZK'
                    AND d.invoice_type NOT IN ('proforma', 'tax_document')
                    AND " . $bookedLater('invoice') . ' AND ' . $bankOnAccount('ip.bank_transaction_id', 'credit') . self::partnerSql($partnerId) . '
                  GROUP BY d.id, doc_no, d.issue_date, d.due_date, d.status, cl.id, cl.company_name, cur.code'],
        ];
        $out = [];
        foreach ($queries as [$docType, $sign, $sql]) {
            $stmt = $this->db->pdo()->prepare($sql);
            $stmt->execute(self::asOfParams($sql, $asOf));
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $paid = round((float) $r['paid'], 2);
                if ($paid >= 0.01) {
                    $out[] = self::openingItem($docType, $r, $sign * $paid, 0.0);
                }
            }
        }
        return $out;
    }

    /**
     * Položka sestavy pro doklad počátečních stavů ({@see fetchOpeningDocuments}).
     *
     * @param array<string,mixed> $r
     * @return array<string,mixed>
     */
    private static function openingItem(string $docType, array $r, float $booked, float $ratio): array
    {
        return [
            'doc_type'       => $docType,
            'doc_id'         => (int) $r['id'],
            'doc_no'         => (string) $r['doc_no'],
            'issue_date'     => (string) $r['issue_date'],
            'due_date'       => (string) $r['due_date'],
            'status'         => (string) $r['status'],
            'partner_id'     => (int) $r['partner_id'],
            'partner_name'   => (string) $r['partner_name'],
            'currency_code'  => (string) $r['currency_code'],
            'booked_signed'  => $booked,
            'foreign_signed' => (float) ($r['foreign_booked'] ?? 0.0),
            'paid_ratio'     => $ratio,
        ];
    }

    /** Měna bankovního pohybu (prázdná měna pohybu = měna výpisu), velkými písmeny. */
    private static function txCurrencySql(string $bt, string $bs): string
    {
        return "UPPER(COALESCE(NULLIF({$bt}.currency, ''), NULLIF({$bs}.currency, ''), 'CZK'))";
    }

    /**
     * Částka bankovního párování zálohy v Kč, jak ji nese zálohový účet. Korunový pohyb se
     * bere částkou párování. U cizoměnového pohybu je `payment_matches.amount` v měně pohybu
     * (převody z jiných programů ho ale plní i v Kč), proto se bere částka, kterou bankovní
     * zápis zaúčtoval na účet `x.account_id` na straně `$side`, tedy kurzem pohybu shodně
     * s hlavní knihou; pohyb pro víc záloh se rozpočte poměrem párování. Kurzový rozdíl
     * proti čerpání kurzem dokladu vyrovnává až kurzový zápis. Vyžaduje aliasy `x` (params),
     * `pm`, `bt`, `bs` a `$doc` (`purchase_invoices` zálohy).
     */
    private static function advanceMatchCzkSql(string $side, string $doc): string
    {
        return "CASE WHEN " . self::txCurrencySql('bt', 'bs') . " = 'CZK' THEN pm.amount
                     ELSE COALESCE(
                         (SELECT SUM(CASE WHEN fl.side = '{$side}' THEN fl.signed_amount ELSE 0 END)
                            FROM journal_entries fe
                            JOIN journal_entry_lines fl ON fl.entry_id = fe.id AND fl.supplier_id = fe.supplier_id
                            JOIN chart_of_accounts fca ON fca.id = fl.account_id
                            LEFT JOIN journal_entries frev ON frev.id = fe.reversed_by
                           WHERE fe.supplier_id = pm.supplier_id AND fe.source_type = 'bank' AND fe.source_id = bt.id
                             AND fe.posted_at IS NOT NULL AND fe.entry_date <= x.as_of
                             AND (fe.reversed_by IS NULL OR frev.entry_date > x.as_of)
                             AND (fca.id = x.account_id OR fca.parent_id = x.account_id))
                         * pm.amount / NULLIF((SELECT SUM(fpm.amount) FROM payment_matches fpm
                                                 JOIN purchase_invoices fpi ON fpi.id = fpm.purchase_invoice_id
                                                      AND fpi.supplier_id = fpm.supplier_id
                                                      AND fpi.document_kind IN ('advance', 'tax_document')
                                                WHERE fpm.supplier_id = pm.supplier_id
                                                  AND fpm.bank_transaction_id = pm.bank_transaction_id), 0),
                         ROUND(pm.amount * COALESCE(NULLIF({$doc}.exchange_rate, 0), 1), 2)) END";
    }

    /**
     * Úhrada proformy (`invoice_payments.amount`, měna dokladu) v Kč, jak ji nese účet
     * `x.account_id` (zrcadlo {@see advanceMatchCzkSql}). Korunová se bere, jak je, cizoměnová
     * částkou, kterou zaúčtoval bankovní zápis (poměrem úhrad téhož pohybu) nebo pokladní
     * doklad úhrady; bez zaúčtování kurzem proformy. Vyžaduje aliasy `x`, `ip` a `ipf`.
     */
    private static function proformaPaymentCzkSql(): string
    {
        $accounts = 'fca.id = x.account_id OR fca.parent_id = x.account_id';
        $bank = AdvanceSettlementEvidenceReader::proformaBankReceiptCzkSql($accounts, 'x.as_of');
        $cash = AdvanceSettlementEvidenceReader::proformaCashReceiptCzkSql($accounts, 'x.as_of');
        $fallback = IssuedCzkAmounts::allocationSql('ipf', 'ip.amount', 'ROUND(ip.amount * COALESCE(NULLIF(ipf.exchange_rate, 0), 1), 2)');
        return "CASE WHEN UPPER(COALESCE(NULLIF(ip.currency, ''), 'CZK')) = 'CZK' THEN ip.amount
                     ELSE COALESCE({$bank}, {$cash}, {$fallback}) END";
    }

    /** `AND cl.id = <id>` (int literál, viz fetchOpenInvoices) nebo prázdný řetězec. */
    private static function partnerSql(?int $partnerId): string
    {
        return $partnerId === null ? '' : ' AND cl.id = ' . $partnerId;
    }

    /**
     * Hodnoty pro placeholdery dotazů, kde je jediným parametrem `asOf` (viz komentář
     * u {@see fetchOpenInvoices} o literálních ID). Počet se bere ze SQL, takže se
     * parametry nemohou rozejít s dotazem.
     *
     * @return list<string>
     */
    private static function asOfParams(string $sql, string $asOf): array
    {
        return array_fill(0, substr_count($sql, '?'), $asOf);
    }

    /**
     * Čerpání zálohy konečnou fakturou (`purchase_advance_deductions` / `invoice_advance_deductions`,
     * řádek `$alias`) platí, dokud má konečná faktura k `$asOfExpr` živý zápis své skupiny
     * zaúčtování: přímý zápis se zdrojem faktury, nebo zápis, který faktura vlastní ve skupině
     * (`journal_document_postings`, převod účtující doklad po řádcích). Je to táž množina
     * zápisů, ze které saldokonto i výběr kandidátů ({@see \MyInvoice\Repository\AdvanceDeductionRepository::finals()})
     * berou stranu čerpání ({@see DocumentPostingGroup::entriesSql()}). Den, od kterého
     * čerpání platí, dává {@see advanceDeductionEntriesSql()} nad toutéž množinou.
     *
     * `$asOfExpr` je SQL výraz (sloupec nebo `?`), vyskytne se čtyřikrát.
     *
     * @param 'invoice'|'purchase_invoice' $docType
     */
    public static function advanceDeductionCountsSql(string $alias, string $docType, string $asOfExpr): string
    {
        [$direct, $grouped] = self::finalEntryBranches($docType, "{$alias}.supplier_id", "{$alias}.final_invoice_id");
        $live = self::liveFinalEntrySql($asOfExpr);
        return "(EXISTS (SELECT 1 {$direct} AND {$live}) OR EXISTS (SELECT 1 {$grouped} AND {$live}))";
    }

    /**
     * Živé zápisy konečných faktur `$finalIdsCsv` (celá čísla oddělená čárkou) k `$asOfExpr`
     * se stavem období, nad toutéž množinou jako {@see advanceDeductionCountsSql()}:
     * `final_id`, `entry_id`, `entry_date`, `period_status`, `reversed_on` (den storna, nebo NULL).
     * `$asOfExpr = null` vrátí i stornované zápisy (hlídání uzavřeného období při zrušení
     * čerpání, které zápis storna v období mohl ovlivnit).
     *
     * @param 'invoice'|'purchase_invoice' $docType
     */
    public static function advanceDeductionEntriesSql(string $docType, int $supplierId, string $finalIdsCsv, ?string $asOfExpr): string
    {
        if (preg_match('/^\d+(,\d+)*$/D', $finalIdsCsv) !== 1) {
            throw new \InvalidArgumentException('Neplatný seznam konečných faktur.');
        }
        $select = 'SELECT %s AS final_id, fe.id AS entry_id, fe.entry_date, ap.status AS period_status, frev.entry_date AS reversed_on';
        [$direct, $grouped] = self::finalEntryBranches($docType, (string) $supplierId, "fe.source_id");
        $periods = ' LEFT JOIN accounting_periods ap ON ap.id = fe.period_id AND ap.supplier_id = fe.supplier_id';
        $live = $asOfExpr === null ? 'fe.posted_at IS NOT NULL' : self::liveFinalEntrySql($asOfExpr);
        $directSql = sprintf($select, 'fe.source_id') . ' ' . str_replace(' WHERE ', $periods . ' WHERE ', $direct)
            . " AND fe.source_id IN ({$finalIdsCsv}) AND {$live}";
        [, $groupedAny] = self::finalEntryBranches($docType, (string) $supplierId, 'fjdp.doc_id');
        $groupedSql = sprintf($select, 'fjdp.doc_id') . ' ' . str_replace(' WHERE ', $periods . ' WHERE ', $groupedAny)
            . " AND fjdp.doc_id IN ({$finalIdsCsv}) AND {$live}";
        return "{$directSql} UNION ALL {$groupedSql}";
    }

    /**
     * FROM … WHERE obou větví skupiny zaúčtování konečné faktury (alias zápisu `fe`, storna
     * `frev`): přímý zápis se zdrojem faktury a zápis vlastněný ve skupině.
     *
     * @return array{0:string, 1:string}
     */
    private static function finalEntryBranches(string $docType, string $supplierExpr, string $finalIdExpr): array
    {
        if (!in_array($docType, ['invoice', 'purchase_invoice'], true)) {
            throw new \InvalidArgumentException('Neplatný druh konečné faktury.');
        }
        return [
            "FROM journal_entries fe LEFT JOIN journal_entries frev ON frev.id = fe.reversed_by
              WHERE fe.supplier_id = {$supplierExpr} AND fe.source_type = '{$docType}' AND fe.source_id = {$finalIdExpr}",
            "FROM journal_document_postings fjdp
              JOIN journal_entries fe ON fe.supplier_id = fjdp.supplier_id AND fe.id = fjdp.entry_id
              LEFT JOIN journal_entries frev ON frev.id = fe.reversed_by
              WHERE fjdp.supplier_id = {$supplierExpr} AND fjdp.doc_type = '{$docType}' AND fjdp.doc_id = {$finalIdExpr}",
        ];
    }

    private static function liveFinalEntrySql(string $asOfExpr): string
    {
        return "fe.posted_at IS NOT NULL AND fe.entry_date <= {$asOfExpr} AND (fe.reversed_by IS NULL OR frev.entry_date > {$asOfExpr})";
    }

    /**
     * SQL protějšek filtru `SaldoService::buildAccount()` („zbytek v haléřích = 0 ⇒
     * položka je uzavřená"). Platí `remaining = ROUND(booked × (1 − ratio), 2)`, protože
     * `booked` je už na haléřové mřížce a odečtení mřížkové hodnoty se zaokrouhlením
     * komutuje; k uzavření tedy stačí `|booked × (1 − ratio)| < 0,005`.
     *
     * Práh je tu ZÁMĚRNĚ nižší ({@see OPEN_EPSILON} = 0,0045): v pásmu ⟨0,0045; 0,005)
     * a na půlhaléřových remízách (kde se komutace zaokrouhlení rozchází o haléř) SQL
     * řádek raději PUSTÍ a zahodí ho až PHP. Filtr je proto prokazatelná NADMNOŽINA
     * toho PHP — nikdy nezahodí položku, kterou by sestava zobrazila.
     *
     * @param string $booked SQL výraz se signed zaúčtovanou částkou (zaokrouhlenou na 2 des. místa)
     * @param string $ratio  SQL výraz s poměrem uhrazeno/celkem v ⟨0;1⟩
     */
    private static function openFilterSql(string $booked, string $ratio, string $adjustment = '0'): string
    {
        return 'ABS(' . $booked . ' * (1 - (' . $ratio . ')) + (' . $adjustment . ')) >= ' . self::OPEN_EPSILON;
    }

    private static function revaluationRemainingSql(string $toPay, string $ratio, int $sign): string
    {
        return "COALESCE((SELECT SUM(
                    CASE WHEN ({$ratio}) >= 1 THEN 0
                         WHEN fx.basis IS NULL OR fx.basis <= 0 THEN fx.delta
                         ELSE ROUND(fx.delta * LEAST(1, ABS({$toPay}) * (1 - ({$ratio})) / fx.basis), 2)
                    END)
                  FROM fx WHERE fx.doc_id = d.id), 0) * {$sign}";
    }

    /**
     * SQL protějšek {@see paidRatio()} bez zkratky „plně uhrazeno" — clamp do ⟨0;1⟩
     * a haléřová ochrana proti dělení nulovým `amount_to_pay`.
     */
    private static function paidRatioSql(string $paidSignal, string $amountToPay): string
    {
        return "CASE WHEN ABS({$amountToPay}) < 0.005 THEN 0
                     ELSE LEAST(1, GREATEST(0, ({$paidSignal}) / ({$amountToPay}))) END";
    }

    /**
     * Filtr otevřenosti pro zálohové účty (324/314), kde otevřenou položkou není faktura,
     * ale ZAÚČTOVANÝ POHYB peněz snížený o čerpání. Poměr se počítá z pohybu, ne z
     * `amount_to_pay` — proto vlastní varianta {@see paidRatioSql}: `$movement <= 0`
     * znamená (shodně s PHP) nulový poměr, ne dělení záporným jmenovatelem.
     */
    private static function advanceOpenFilterSql(string $movement, string $settled): string
    {
        $m = "ROUND({$movement}, 2)";
        $s = "ROUND({$settled}, 2)";

        return self::openFilterSql($m, "CASE WHEN {$m} > 0 THEN LEAST(1, GREATEST(0, {$s} / {$m})) ELSE 0 END");
    }

    /**
     * `EXISTS`: vydaný doklad má k `x.as_of` živý zaúčtovaný předpis na účtu `x.account_id`
     * (vč. analytik). Časovou platnost měří stejně jako hlavní kniha, tj. `entry_date`
     * zápisu a jeho případného protizápisu. Vyžaduje v dotazu alias `x` z CTE `params`.
     */
    private static function invoiceBookedOnAccountSql(string $invoiceIdExpr): string
    {
        return self::bookedOnAccountSql('invoice', $invoiceIdExpr);
    }

    /** Zrcadlo {@see invoiceBookedOnAccountSql} pro přijatý doklad. */
    private static function purchaseBookedOnAccountSql(string $purchaseIdExpr): string
    {
        return self::bookedOnAccountSql('purchase_invoice', $purchaseIdExpr);
    }

    /**
     * Předpisem je přímý zápis dokladu i zápis z jeho skupiny zaúčtování. Dva samostatné
     * EXISTS, aby každá větev zůstala bodovým dotazem po indexu.
     */
    private static function bookedOnAccountSql(string $sourceType, string $docIdExpr): string
    {
        $onAccount = "JOIN journal_entry_lines bl ON bl.entry_id = be.id AND bl.supplier_id = be.supplier_id
                     JOIN chart_of_accounts bca ON bca.id = bl.account_id
                     LEFT JOIN journal_entries brev ON brev.id = be.reversed_by
                    WHERE be.supplier_id = x.supplier_id
                      AND be.posted_at IS NOT NULL AND be.entry_date <= x.as_of
                      AND (be.reversed_by IS NULL OR brev.entry_date > x.as_of)
                      AND (bca.id = x.account_id OR bca.parent_id = x.account_id)";
        return "(EXISTS (
                   SELECT 1
                     FROM journal_entries be
                     {$onAccount}
                      AND be.source_type = '{$sourceType}' AND be.source_id = {$docIdExpr}
               ) OR EXISTS (
                   SELECT 1
                     FROM journal_document_postings bjdp
                     JOIN journal_entries be ON be.supplier_id = bjdp.supplier_id AND be.id = bjdp.entry_id
                     {$onAccount}
                      AND bjdp.supplier_id = x.supplier_id AND bjdp.doc_type = '{$sourceType}' AND bjdp.doc_id = {$docIdExpr}
                      AND be.source_id IS NULL
               ))";
    }

    private static function dueBeforeSql(string $alias, ?string $dueBefore, string $column = 'due_date'): string
    {
        if ($dueBefore === null) {
            return '';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $dueBefore) !== 1) {
            throw new \InvalidArgumentException('saldo_due_date_invalid');
        }
        return " AND {$alias}.{$column} < '{$dueBefore}'";
    }

    private static function orderSql(string $alias, bool $orderByDue): string
    {
        return $orderByDue
            ? " ORDER BY {$alias}.due_date, {$alias}.id, cl.company_name"
            : " ORDER BY cl.company_name, {$alias}.due_date, {$alias}.id";
    }

    private static function limitSql(int $limit, int $offset): string
    {
        return ' LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset);
    }

    /**
     * @return array{paid:float, remaining:float, open:bool}
     */
    public static function settlementAmounts(float $bookedAmount, float $paidRatio, float $fxRemaining = 0.0, float $fxBooked = 0.0): array
    {
        $paid = round($bookedAmount * $paidRatio, 2);
        $remaining = round($bookedAmount - $paid + $fxRemaining, 2);
        return [
            'paid' => round($paid + $fxBooked - $fxRemaining, 2),
            'remaining' => $remaining,
            'open' => (int) round($remaining * 100.0) !== 0,
        ];
    }

    /**
     * SQL filtr vrací záměrnou nadmnožinu. Tato smyčka plní volající limit až po
     * definitivním haléřovém filtru a drží každý SQL batch paměťově ohraničený.
     *
     * @param callable(string):list<mixed> $params
     * @param callable(array<string,mixed>):array<string,mixed> $map
     * @return list<array<string,mixed>>
     */
    private function fetchDefinitiveOpenRows(string $sql, callable $params, callable $map, ?int $limit): array
    {
        return iterator_to_array($this->iterateDefinitiveOpenRows($sql, $params, $map, $limit), false);
    }

    private function iterateDefinitiveOpenRows(string $sql, callable $params, callable $map, ?int $limit, bool $currentRead = false, bool $componentsOnly = false): \Generator
    {
        $pageSize = $limit === null
            ? $this->candidatePageSize
            : min($this->candidatePageSize, max(1, $limit));
        $offset = 0;
        $count = 0;
        do {
            $pageSql = $currentRead
                ? LockingReadIndexes::apply($sql . self::limitSql($pageSize, $offset) . ' FOR UPDATE')
                : $sql . self::limitSql($pageSize, $offset);
            $stmt = $this->db->pdo()->prepare($pageSql);
            $stmt->execute($params($pageSql));
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            foreach ($rows as $row) {
                $item = $map($row);
                if (!$componentsOnly && !self::settlementAmounts((float) $item['booked_signed'], (float) $item['paid_ratio'], $item['fx_remaining'] ?? 0.0)['open']) {
                    continue;
                }
                yield $item;
                if ($limit !== null && ++$count >= $limit) {
                    return;
                }
            }
            $offset += count($rows);
        } while (count($rows) === $pageSize);
    }

    /**
     * Přeplacené doklady účtu k asOf: evidované úhrady převyšují částku dokladu o víc než korunu
     * (faktura spárovaná se dvěma platbami). {@see openItems()} je nevrací, poměr úhrady končí na 1
     * a doklad vypadá vyrovnaný, zatímco hlavní kniha přebytek nese a konfrontace hlásí rozdíl.
     * `paid_ratio` je tu proto větší než 1 a zbytek vyjde záporně.
     *
     * Jen pro sestavu saldokonta: upomínky, zápočty ani vyrovnání přeplatek jako otevřenou
     * položku nečekají. Jen korunové doklady placené v korunách s úhradou zaúčtovanou na tomto
     * účtu v plné výši; u cizí měny rozdíl často nese kurz, ne druhá platba.
     *
     * @return list<array<string,mixed>> tvar položky {@see openItems()} s `kind` = `overpaid`
     */
    public function overpaidItems(int $supplierId, int $accountId, string $asOf, ?int $partnerId = null): array
    {
        $out = [];
        foreach (['invoice', 'purchase_invoice'] as $docType) {
            $ids = $this->overpaidCandidates($supplierId, $accountId, $asOf, $docType, $partnerId);
            if ($ids === []) {
                continue;
            }
            foreach ($this->settlementComponentsBatch($supplierId, $docType, $accountId, $ids, $asOf) as $r) {
                $advance = round((float) $r['advance_on_account'], 2);
                $toPay = (float) $r['amount_to_pay'] + $advance;
                $booked = round((float) $r['booked_signed'], 2);
                if ($toPay < 0.005 || abs($booked) < 0.005) {
                    continue;
                }
                $paid = $advance + ($docType === 'invoice'
                    ? (float) $r['paid_as_of']
                    : (float) $r['paid_from_matches'] + (float) $r['paid_from_cash']
                        + (float) $r['settled_by_offsets']);
                // Úhrada převzatá mimo evidenci a vyrovnání ručním zápisem se nesčítají: u převedených
                // dokladů popisují tutéž platbu podruhé.
                $ratio = $paid / $toPay;
                if (abs($booked) * ($ratio - 1) <= self::SHORTFALL_TOLERANCE_CZK) {
                    continue;
                }
                $out[] = [
                    'doc_type'       => $docType,
                    'doc_id'         => (int) $r['doc_id'],
                    'doc_no'         => (string) $r['doc_no'],
                    'issue_date'     => (string) $r['issue_date'],
                    'due_date'       => (string) $r['due_date'],
                    'status'         => (string) $r['status'],
                    'partner_id'     => (int) $r['partner_id'],
                    'partner_name'   => (string) $r['partner_name'],
                    'currency_code'  => (string) $r['currency_code'],
                    'booked_signed'  => $booked,
                    'foreign_signed' => 0.0,
                    'paid_ratio'     => $ratio,
                    'kind'           => 'overpaid',
                    'settleable'     => false,
                ];
            }
        }
        return $out;
    }

    /**
     * Korunové doklady, jejichž bankovní úhrady zaúčtované k asOf na účtu převyšují částku
     * dokladu. Pohyb se bere, jen když na účet dopadl celou přiřazenou částkou, a doklad
     * s nezaúčtovanou úhradou se vynechá: přebytek by hlavní kniha neznala.
     *
     * @param 'invoice'|'purchase_invoice' $docType
     * @return list<int>
     */
    private function overpaidCandidates(int $supplierId, int $accountId, string $asOf, string $docType, ?int $partnerId): array
    {
        [$table, $payments, $docColumn, $partnerColumn, $side] = $docType === 'invoice'
            ? ['invoices', 'invoice_payments', 'invoice_id', 'client_id', 'credit']
            : ['purchase_invoices', 'payment_matches', 'purchase_invoice_id', 'vendor_id', 'debit'];
        $partner = $partnerId === null ? '' : " AND d.{$partnerColumn} = {$partnerId}";
        $sources = "'bank', '" . CardSettlementService::SOURCE_SETTLEMENT . "'";
        $sql = "WITH cand AS (
                    SELECT p.{$docColumn} AS doc_id
                      FROM {$payments} p
                      JOIN {$table} d ON d.id = p.{$docColumn} AND d.supplier_id = p.supplier_id
                      JOIN currencies cur ON cur.id = d.currency_id AND UPPER(cur.code) = 'CZK'
                     WHERE p.supplier_id = {$supplierId} AND d.amount_to_pay > 0
                       AND d.status NOT IN ('draft', 'cancelled'){$partner}
                       AND NOT " . PurchaseSettledExpr::paidFromForeignAccount($payments, $docColumn, 'd') . "
                     GROUP BY p.{$docColumn}, d.amount_to_pay
                    HAVING COUNT(*) > 1 OR SUM(p.amount) > d.amount_to_pay + " . self::SHORTFALL_TOLERANCE_CZK . "
                ), tx AS (
                    SELECT p.{$docColumn} AS doc_id, p.bank_transaction_id, SUM(p.amount) AS amount,
                           (SELECT SUM(a.amount) FROM {$payments} a
                             WHERE a.supplier_id = {$supplierId} AND a.bank_transaction_id = p.bank_transaction_id
                               AND a.{$docColumn} IS NOT NULL) AS allocated,
                           (SELECT COALESCE(SUM(CASE WHEN l.side = '{$side}' THEN l.signed_amount ELSE -l.signed_amount END), 0)
                              FROM journal_entries e
                              JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                              JOIN chart_of_accounts ca ON ca.id = l.account_id
                              LEFT JOIN journal_entries rev ON rev.id = e.reversed_by
                             WHERE e.supplier_id = {$supplierId} AND e.source_type IN ({$sources})
                               AND e.source_id = p.bank_transaction_id
                               AND e.posted_at IS NOT NULL AND e.entry_date <= ?
                               AND (e.reversed_by IS NULL OR rev.entry_date > ?)
                               AND (ca.id = {$accountId} OR ca.parent_id = {$accountId})) AS on_account,
                           (DATE(bt.posted_at) > ? OR EXISTS (SELECT 1 FROM journal_entries le
                             WHERE le.supplier_id = {$supplierId} AND le.source_type IN ({$sources})
                               AND le.source_id = p.bank_transaction_id AND le.posted_at IS NOT NULL
                               AND le.reversed_by IS NULL AND le.entry_date > ?)) AS after_as_of
                      FROM {$payments} p
                      JOIN cand ON cand.doc_id = p.{$docColumn}
                      JOIN bank_transactions bt ON bt.id = p.bank_transaction_id
                     WHERE p.supplier_id = {$supplierId}
                     GROUP BY p.{$docColumn}, p.bank_transaction_id, bt.posted_at
                )
                SELECT doc_id FROM tx
                 GROUP BY doc_id
                HAVING SUM(CASE WHEN after_as_of = 0 AND on_account < allocated - " . self::SHORTFALL_TOLERANCE_CZK . " THEN 1 ELSE 0 END) = 0
                   AND SUM(CASE WHEN on_account > 0 THEN 1 ELSE 0 END) > 0
                 ORDER BY doc_id";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([$asOf, $asOf, $asOf, $asOf]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Otevřené položky jednoho dokladu s vlastním předpisem na účtu (vydaný nebo přijatý),
     * spočtené stejně jako sestava, ale jen pro ten doklad. Pro rozpad zápisu na doklady:
     * celé saldo partnera by se počítalo uvnitř zápisové transakce zbytečně.
     *
     * @param 'invoice'|'purchase_invoice' $docType
     * @return list<array<string,mixed>>
     */
    public function documentOpenItems(int $supplierId, string $docType, int $docId, int $accountId, string $asOf): array
    {
        return match ($docType) {
            'invoice' => iterator_to_array($this->fetchOpenInvoices($supplierId, $accountId, $asOf, null, stream: true, invoiceIds: [$docId]), false),
            'purchase_invoice' => $this->fetchOpenPurchases($supplierId, $accountId, $asOf, null, documentIds: [$docId]),
            default => throw new \InvalidArgumentException('Invalid settlement document type.'),
        };
    }

    /**
     * Otevřené položky jednoho dokladu na zálohovém účtu 314/324 (poskytnutá, přijatá záloha),
     * spočtené jako sestava saldokonta omezená na partnera dokladu. Pro rozpad zápisu na zálohu:
     * zálohové položky skládá víc zdrojů (úhrada, čerpání, záloha placená fakturou, počáteční
     * stav), proto se nepočítají zvlášť.
     *
     * @param 'invoice'|'purchase_invoice' $docType
     * @return list<array<string,mixed>>
     */
    public function advanceDocumentOpenItems(int $supplierId, string $docType, int $docId, int $partnerId, int $accountId, string $accountCode, string $asOf): array
    {
        if (!str_starts_with($accountCode, '314') && !str_starts_with($accountCode, '324')) {
            throw new \InvalidArgumentException('Advance account expected.');
        }
        return array_values(array_filter(
            $this->openItems($supplierId, $accountId, $asOf, $accountCode, null, $partnerId),
            static fn (array $it): bool => $it['doc_type'] === $docType && (int) $it['doc_id'] === $docId,
        ));
    }

    public function settlementComponents(int $supplierId, string $docType, int $docId, int $accountId, string $asOf, bool $currentRead = false): ?array
    {
        return $this->settlementComponentsBatch($supplierId, $docType, $accountId, [$docId], $asOf, $currentRead)[$docId] ?? null;
    }

    /**
     * Složky vypořádání více dokladů jednoho účtu jedním dotazem. Dotaz agreguje kanály úhrad
     * za celou firmu a omezení na doklad přichází až na konci, proto je jeho cena skoro stejná
     * pro jeden doklad jako pro stovky; volání po dokladech (přecenění, kontroly uzávěrky)
     * ho opakovalo stokrát se stejnými parametry. Výsledek je pro každý doklad stejný jako
     * u {@see settlementComponents()}: řádky se skládají po `d.id`.
     *
     * @param 'invoice'|'purchase_invoice' $docType
     * @param list<int> $docIds
     * @return array<int,array<string,mixed>> podle id dokladu; doklad bez řádku chybí
     */
    public function settlementComponentsBatch(int $supplierId, string $docType, int $accountId, array $docIds, string $asOf, bool $currentRead = false): array
    {
        if ($currentRead && !$this->db->pdo()->inTransaction()) throw new \LogicException('Current settlement reads require caller period-first locks and a transaction.');
        if (!in_array($docType, ['invoice', 'purchase_invoice'], true)) throw new \InvalidArgumentException('Invalid settlement document type.');
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $docIds))), 500) as $chunk) {
            $rows = $docType === 'invoice'
                ? iterator_to_array($this->fetchOpenInvoices($supplierId, $accountId, $asOf, null, stream: true, invoiceIds: $chunk, currentRead: $currentRead, componentsOnly: true), false)
                : $this->fetchOpenPurchases($supplierId, $accountId, $asOf, null, currentRead: $currentRead, componentsOnly: true, documentIds: $chunk);
            foreach ($rows as $row) {
                $id = (int) $row['doc_id'];
                if (isset($out[$id])) throw new \LogicException('Ambiguous document settlement components.');
                $out[$id] = $row;
            }
        }
        return $out;
    }

    public function iterateOpenInvoiceItems(int $supplierId, int $accountId, string $asOf, ?array $invoiceIds = null, bool $currentRead = false): \Generator
    {
        if ($invoiceIds === []) {
            return;
        }
        $pdo = $this->db->pdo();
        if ($currentRead && !$pdo->inTransaction()) throw new \LogicException('Current saldo reads require caller period-first locks and a transaction.');
        $ownsSnapshot = !$pdo->inTransaction();
        if ($ownsSnapshot) {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $pdo->exec('SET TRANSACTION READ ONLY');
            $pdo->beginTransaction();
        }
        try {
            if ($invoiceIds === null) {
                yield from $this->fetchOpenInvoices($supplierId, $accountId, $asOf, null, stream: true, currentRead: $currentRead);
            } else {
                foreach (array_chunk(array_values(array_unique(array_map('intval', $invoiceIds))), 500) as $chunk) {
                    yield from $this->fetchOpenInvoices($supplierId, $accountId, $asOf, null, stream: true, invoiceIds: $chunk, currentRead: $currentRead);
                }
            }
        } finally {
            if ($ownsSnapshot && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    /**
     * Den, ke kterému HLAVNÍ KNIHA uznává bankovní pohyb: `entry_date` zaúčtovaného
     * bankovního zápisu, jehož případný protizápis platí až PO asOf. Právě tenhle den,
     * ne `paid_at`/`paid_on` z dokladu, řídí, kdy z účtu 311/321 mizí pohledávka/závazek —
     * konfrontace se zůstatkem HK proto musí počítat se stejným datem. Volající si
     * doplňuje fallback na `DATE(bt.posted_at)` (nezaúčtovaný výpis), u vydaných faktur
     * ještě na `ip.paid_on`.
     *
     * Dřív šlo o KORELOVANÝ poddotaz vyhodnocovaný na každý řádek platby (a ten byl
     * navíc uvnitř dalšího poddotazu na každý řádek sestavy); teď je to jedna agregace
     * přes bankovní zápisy firmy. Obsahuje JEDEN placeholder: asOf.
     */
    private static function bankSettleCte(int $supplierId, bool $currentRead = false): string
    {
        return
            "SELECT be.source_id AS bank_transaction_id, MIN(be.entry_date) AS settled_on
               FROM journal_entries be
               LEFT JOIN journal_entries brev ON brev.id = be.reversed_by
              WHERE be.supplier_id = {$supplierId} AND be.source_type = 'bank' AND be.posted_at IS NOT NULL
                AND (be.reversed_by IS NULL OR brev.entry_date > ?)
              GROUP BY be.source_id" . ($currentRead ? ' FOR UPDATE' : '');
    }

    /**
     * Přijaté zálohy na 324 vznikají peněžním zápisem banky/pokladny, nikoli
     * předpisem proformy. Otevřenou položkou je proto zaúčtované inkaso proformy
     * snížené o čerpání 324 z DDKP a vyúčtovacích faktur navázaných přes
     * parent_invoice_id. Odvození jen z invoice journalu by ukázalo samotné čerpání
     * jako zápornou otevřenou položku a zcela minulo původní 221/324.
     *
     * `$onReceivable` = stejná záloha, jen inkasovaná PŘÍMO na saldokontní účet
     * (pravidlo `advance.received.collection` s 311 místo 324). Inkaso 221 MD / 311 D
     * nemá na 311 žádný doklad, ke kterému by patřilo, a DDKP k němu (311 MD / 343 D)
     * uzavře {@see advanceOnAccountCte} jako předplacený. Hlavní kniha přitom na 311
     * drží přijatou zálohu bez DPH, dokud nevznikne konečná faktura — saldokonto ji
     * dřív neukázalo vůbec a konfrontace hlásila rozdíl ve výši zálohy. Položkou je
     * proto inkaso snížené o čistý pohyb DDKP na účtu, a to jen do chvíle, kdy k asOf
     * existuje zaúčtovaná konečná faktura: od té doby zálohu vypořádává její řádek
     * poměrem v {@see fetchOpenInvoices} (čitatel i jmenovatel nesou zálohu), takže by
     * se tu započetla podruhé. Proforma s vlastním předpisem na účtu se nebere, tu
     * vyrovnávají její vlastní úhrady už ve {@see fetchOpenInvoices}.
     *
     * @return list<array<string,mixed>>
     */
    private function fetchReceivedAdvances(
        int $supplierId,
        int $accountId,
        string $asOf,
        ?int $limit,
        ?int $partnerId = null,
        ?string $dueBefore = null,
        bool $orderByDue = false,
        bool $onReceivable = false,
        bool $overdrawn = false,
    ): array
    {
        if ($onReceivable && $overdrawn) {
            throw new \LogicException('Přečerpaná záloha je jen položkou zálohového účtu.');
        }
        if ($overdrawn) {
            // Čerpání čistým pohybem zápisů konečné faktury na zálohovém účtu: převod z Money S3
            // v nich přeúčtovává DPH zálohy (debet i kredit 324), samotný debet by čerpání nadsadil.
            $settledAmount = "CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END";
            $settledFilter = '';
            $receivableFilter = '';
        } elseif ($onReceivable) {
            $settledAmount = "CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END";
            $settledFilter = "AND child.invoice_type = 'tax_document'";
            $receivableFilter = '
               AND NOT ' . self::invoiceBookedOnAccountSql('p.id');
        } else {
            $settledAmount = 'l.signed_amount';
            $settledFilter = "AND l.side = 'debit'";
            $receivableFilter = '';
        }
        // Čerpání po dvojicích záloha × konečná faktura (`invoice_advance_deductions`, zrcadlo
        // purchase_advance_deductions): faktura, která vyúčtuje víc záloh, nebo záloha čerpaná
        // víc fakturami. Patří sem i faktura čerpající víc záloh odpočtovými řádky, která vazbu
        // dokladu nemá ({@see AdvanceDeductionRepository::deductionsSource()}). Platí od zaúčtování
        // konečné faktury. Jen pro zálohový účet: zálohu inkasovanou přímo na 311 vypořádává
        // konečná faktura poměrem ve fetchOpenInvoices.
        $deductedCte = $onReceivable ? '' : ",
            deducted AS (
                SELECT iad.advance_invoice_id AS invoice_id, SUM(iad.amount) AS amount
                  FROM " . AdvanceDeductionRepository::deductionsSource('invoice', $supplierId) . " iad
                  CROSS JOIN params x
                 WHERE iad.supplier_id = x.supplier_id
                   AND " . self::advanceDeductionCountsSql('iad', 'invoice', 'x.as_of') . '
                 GROUP BY iad.advance_invoice_id
            )';
        // Záloha inkasovaná přímo na 311: zaúčtovaná konečná faktura z ní ubírá jen to, co sama
        // odečítá ({@see drawnOnReceivableCte}). Faktura bez odpočtu i odečtu úhrady v hlavičce
        // (ručně navázaná, převzatá) zálohu vypořádá celou, shodně s dřívějším vyřazením zálohy.
        if ($onReceivable) {
            $deductedCte = ",
            drawn AS (
                " . self::drawnOnReceivableCte() . '
            )';
        }
        $deductedJoin = $onReceivable ? ' LEFT JOIN drawn dd ON dd.invoice_id = p.id' : ' LEFT JOIN deducted dd ON dd.invoice_id = p.id';
        $settledTotal = $onReceivable
            ? 'CASE WHEN COALESCE(dd.full_cover, 0) = 1 THEN c.collected_czk ELSE COALESCE(s.settled_czk, 0) + COALESCE(dd.amount, 0) END'
            : 'COALESCE(s.settled_czk, 0) + COALESCE(dd.amount, 0)';
        // Záloha přijatá před otevřením knih (proforma v počátečních stavech): inkasem je
        // úhrada převzatá z počátečních stavů ({@see AdvanceSettlementEvidenceReader::openingReceiptSql()})
        // proti otevíracímu zápisu s řádkem na zálohovém účtu. Daň jejího převzatého DDKP
        // odčerpal předchozí systém (otevírací zápis nese 324 už po dani), proto se počítá
        // jako vyrovnaná stejně jako debet zaúčtovaného DDKP. Jen pro zálohový účet.
        $openingCollected = '';
        $openingVatCte = '';
        $openingVatJoin = '';
        if (!$onReceivable && !$overdrawn) {
            $openingCollected = '
                       OR (' . AdvanceSettlementEvidenceReader::openingReceiptSql('ip', 'ipf', 'x.as_of') . '
                           AND EXISTS (
                               SELECT 1
                                 FROM journal_entry_document_links ocl
                                 JOIN journal_entries oce ON oce.id = ocl.entry_id AND oce.supplier_id = ocl.supplier_id
                                 JOIN journal_entry_lines ocn ON ocn.entry_id = oce.id AND ocn.supplier_id = oce.supplier_id
                                 JOIN chart_of_accounts oca ON oca.id = COALESCE(ocl.opening_account_id, ocn.account_id) AND oca.supplier_id = ocl.supplier_id
                                WHERE ocl.supplier_id = ipf.supplier_id AND ocl.doc_type = \'invoice\' AND ocl.doc_id = ipf.id
                                  AND oce.source_type = \'opening\' AND oce.posted_at IS NOT NULL AND oce.reversed_by IS NULL
                                  AND oce.entry_date <= x.as_of AND (ocl.opening_account_id IS NOT NULL OR ocn.side = \'credit\')
                                  AND (oca.id = x.account_id OR oca.parent_id = x.account_id)
                           ))';
            $openingVatCte = ",
            opening_vat AS (
                SELECT td.parent_invoice_id AS invoice_id,
                       SUM(" . IssuedCzkAmounts::vatSql('td', "CASE WHEN tdc.code = 'CZK' OR td.exchange_rate IS NULL THEN td.total_vat
                                ELSE ROUND(td.total_vat * td.exchange_rate, 2) END") . ") AS vat_czk
                  FROM invoices td
                  CROSS JOIN params x
                  JOIN currencies tdc ON tdc.id = td.currency_id
                 WHERE td.supplier_id = x.supplier_id AND td.invoice_type = 'tax_document'
                   AND td.parent_invoice_id IS NOT NULL AND td.status NOT IN ('draft', 'cancelled')
                   AND td.id IN (SELECT tdl.doc_id
                                   FROM journal_entries tde
                                   JOIN journal_entry_document_links tdl
                                     ON tdl.supplier_id = tde.supplier_id AND tdl.entry_id = tde.id AND tdl.doc_type = 'invoice'
                                  WHERE tde.supplier_id = x.supplier_id AND tde.source_type = 'opening'
                                    AND tde.posted_at IS NOT NULL AND tde.reversed_by IS NULL AND tde.entry_date <= x.as_of)
                 GROUP BY td.parent_invoice_id
            )";
            $openingVatJoin = ' LEFT JOIN opening_vat ov ON ov.invoice_id = p.id';
            // Rozpad ručního zápisu na zálohu (vrácení zálohy 324 MD / 221 D, které úhradu
            // proformy nepárovalo): debet zálohového účtu přiřazený záloze ji vyrovnává.
            $openingVatCte .= ",
            allocated AS (
                SELECT ja.doc_id AS invoice_id, ja.settled
                  FROM (" . self::advanceAllocationsSql('invoice', $supplierId, $accountId, '(SELECT px.as_of FROM params px)') . ") ja
            )";
            $openingVatJoin .= ' LEFT JOIN allocated al ON al.invoice_id = p.id';
            $settledTotal = 'COALESCE(s.settled_czk, 0) + COALESCE(ov.vat_czk, 0) + COALESCE(dd.amount, 0) + COALESCE(al.settled, 0)';
        }

        $sql =
            "WITH params AS (
                SELECT CAST(? AS UNSIGNED) AS supplier_id,
                       CAST(? AS DATE) AS as_of,
                       CAST(? AS UNSIGNED) AS account_id
            ), collected AS (
                SELECT ip.invoice_id, SUM(" . self::proformaPaymentCzkSql() . ") AS collected_czk
                  FROM invoice_payments ip
                  CROSS JOIN params x
                  JOIN invoices ipf ON ipf.id = ip.invoice_id AND ipf.supplier_id = ip.supplier_id
                                   AND ipf.invoice_type = 'proforma'
                 WHERE ip.supplier_id = x.supplier_id AND ip.paid_on <= x.as_of
                   AND (
                       EXISTS (
                           SELECT 1
                             FROM journal_entries e
                             JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                             JOIN chart_of_accounts ca ON ca.id = l.account_id
                             LEFT JOIN journal_entries rev ON rev.id = e.reversed_by
                            WHERE ip.bank_transaction_id IS NOT NULL
                              AND e.supplier_id = ip.supplier_id
                              AND e.source_type = 'bank' AND e.source_id = ip.bank_transaction_id
                              AND e.posted_at IS NOT NULL AND e.entry_date <= x.as_of
                              AND (e.reversed_by IS NULL OR rev.entry_date > x.as_of)
                              AND l.side = 'credit'
                              AND (ca.id = x.account_id OR ca.parent_id = x.account_id)
                       )
                       OR EXISTS (
                           SELECT 1
                             FROM cash_documents cd
                             JOIN journal_entries e
                               ON e.supplier_id = cd.supplier_id AND e.source_type = 'cash' AND e.source_id = cd.id
                             JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                             JOIN chart_of_accounts ca ON ca.id = l.account_id
                             LEFT JOIN journal_entries rev ON rev.id = e.reversed_by
                            WHERE cd.supplier_id = ip.supplier_id AND cd.invoice_payment_id = ip.id
                              AND e.posted_at IS NOT NULL AND e.entry_date <= x.as_of
                              AND (e.reversed_by IS NULL OR rev.entry_date > x.as_of)
                              AND l.side = 'credit'
                              AND (ca.id = x.account_id OR ca.parent_id = x.account_id)
                       )
                       OR (" . AdvanceSettlementEvidenceReader::takenOverSettlementReceiptSql('ip', 'x.account_id', 'x.as_of') . "){$openingCollected}
                   )
                 GROUP BY ip.invoice_id
            ), settled AS (
                SELECT child.parent_invoice_id AS invoice_id, SUM({$settledAmount}) AS settled_czk
                  FROM invoices child
                  CROSS JOIN params x
                  JOIN (" . DocumentPostingGroup::entriesSql('invoice', $supplierId) . ") de ON de.doc_id = child.id
                  JOIN journal_entries e ON e.supplier_id = child.supplier_id AND e.id = de.entry_id
                  JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                  JOIN chart_of_accounts ca ON ca.id = l.account_id
                  LEFT JOIN journal_entries rev ON rev.id = e.reversed_by
                 WHERE child.supplier_id = x.supplier_id AND child.parent_invoice_id IS NOT NULL
                   AND e.posted_at IS NOT NULL AND e.entry_date <= x.as_of
                   AND (e.reversed_by IS NULL OR rev.entry_date > x.as_of)
                   {$settledFilter}
                   AND (ca.id = x.account_id OR ca.parent_id = x.account_id)
                 GROUP BY child.parent_invoice_id
            ){$deductedCte}{$openingVatCte}
            SELECT p.id AS doc_id,
                   COALESCE(NULLIF(p.varsymbol, ''), CONCAT('#', p.id)) AS doc_no,
                   p.issue_date, p.due_date, p.status,
                   cl.id AS partner_id, cl.company_name AS partner_name,
                   cur.code AS currency_code,
                   " . ($overdrawn ? 'LEAST(' . IssuedCzkAmounts::grossSql('p', 'p.total_with_vat') . ', ' . $settledTotal . ')' : '0') . " AS overdrawn_czk,
                   c.collected_czk, {$settledTotal} AS settled_czk,
                   (SELECT td.id FROM invoices td
                     WHERE td.supplier_id = p.supplier_id AND td.parent_invoice_id = p.id
                       AND td.invoice_type = 'tax_document' AND td.status NOT IN ('draft', 'cancelled')
                     ORDER BY td.id LIMIT 1) AS tax_document_id
              FROM " . ($overdrawn
                ? '(SELECT invoice_id FROM settled UNION SELECT invoice_id FROM deducted) od
              LEFT JOIN collected c ON c.invoice_id = od.invoice_id
              JOIN invoices p ON p.id = od.invoice_id'
                : 'collected c
              JOIN invoices p ON p.id = c.invoice_id') . "
              JOIN params x ON x.supplier_id = p.supplier_id
              JOIN clients cl ON cl.id = p.client_id
              JOIN currencies cur ON cur.id = p.currency_id
              LEFT JOIN settled s ON s.invoice_id = p.id{$deductedJoin}{$openingVatJoin}
             WHERE p.invoice_type = 'proforma'
               AND " . ($overdrawn
                   // Zcela neuhrazená korunová záloha, kterou konečná faktura už čerpala. Uhrazená
                   // nebo částečně uhrazená proforma sem nepatří: převzatý deník (Helios, Money S3)
                   // čerpá kurzem či zaokrouhlením jinak než úhrada a úhradu ne vždy účtuje bankovním
                   // zápisem MyÚčta, rozdíl by se tvářil jako nezaplacená záloha.
                   ? "p.status <> 'paid' AND cur.code = 'CZK' AND p.paid_total = 0 AND COALESCE(c.collected_czk, 0) = 0
                      AND ROUND(LEAST(p.total_with_vat, {$settledTotal}), 2) > 0"
                   : self::advanceOpenFilterSql('c.collected_czk', $settledTotal))
               . $receivableFilter
               . self::partnerSql($partnerId)
               . self::dueBeforeSql('p', $dueBefore)
               . self::orderSql('p', $orderByDue);

        return $this->fetchDefinitiveOpenRows(
            $sql,
            static fn (string $pageSql): array => [$supplierId, $asOf, $accountId],
            static function (array $r) use ($onReceivable, $overdrawn): array {
                $collected = round((float) $r['collected_czk'], 2);
                $settled = round((float) $r['settled_czk'], 2);
                if ($overdrawn) {
                    // Zálohový účet má na zálohu debet: pohledávka za odběratelem, dokud nepřijde
                    // platba. Vyrovná ji úhrada proformy, ne další čerpání.
                    return [
                        'kind'           => 'document',
                        'settleable'     => false,
                        'tax_document_id' => null,
                        'doc_type'       => 'invoice',
                        'doc_id'         => (int) $r['doc_id'],
                        'doc_no'         => (string) $r['doc_no'],
                        'issue_date'     => (string) $r['issue_date'],
                        'due_date'       => (string) $r['due_date'],
                        'status'         => (string) $r['status'],
                        'partner_id'     => (int) $r['partner_id'],
                        'partner_name'   => (string) $r['partner_name'],
                        'currency_code'  => (string) $r['currency_code'],
                        'booked_signed'  => round((float) $r['overdrawn_czk'], 2),
                        'foreign_signed' => 0.0,
                        'paid_ratio'     => 0.0,
                    ];
                }
                return [
                    // Záloha na saldokontním účtu čekající na vyúčtování — sestava ji musí
                    // popsat jinak než fakturu (částka = přijatá platba, uhrazeno = daň DDKP).
                    'kind'           => $onReceivable ? 'advance_pending' : 'document',
                    // Přijatá záloha na zálohovém účtu: vyrovná ji čerpání konečnou fakturou.
                    'settleable'     => !$onReceivable,
                    'tax_document_id' => $r['tax_document_id'] !== null ? (int) $r['tax_document_id'] : null,
                    'doc_type'       => 'invoice',
                    'doc_id'         => (int) $r['doc_id'],
                    'doc_no'         => (string) $r['doc_no'],
                    'issue_date'     => (string) $r['issue_date'],
                    'due_date'       => (string) $r['due_date'],
                    'status'         => (string) $r['status'],
                    'partner_id'     => (int) $r['partner_id'],
                    'partner_name'   => (string) $r['partner_name'],
                    'currency_code'  => (string) $r['currency_code'],
                    'booked_signed'  => -$collected,
                    'foreign_signed' => 0.0,
                    'paid_ratio'     => $collected > 0.0 ? min(1.0, max(0.0, $settled / $collected)) : 0.0,
                ];
            },
            $limit,
        );
    }

    /**
     * Poskytnuté zálohy na 314: bankovní/pokladní platba zálohové přijaté
     * faktury snížená o zúčtování 321/314 z finální přijaté faktury.
     *
     * Otevřenou položkou je i SAMOSTATNÝ DDKP (`tax_document` BEZ zálohové faktury) —
     * typicky nákup zaplacený kartou, kde prodejce vystaví jen „daňový doklad ke dni
     * přijaté úplaty" (§ 28/8) a fakturu pošle až s dodáním. `BankPostingService::
     * outgoingCounterAccount()` jeho úhradu ZÁMĚRNĚ účtuje na 314 (§ 20a/2), jenže
     * tahle metoda dřív brala jen `document_kind='advance'`, takže doklad ze saldokonta
     * vypadl CELÝ — debet z platby i vlastní kredit DPH. Hlavní kniha ho přitom měla,
     * takže konfrontace ukazovala rozdíl o zaplacenou částku sníženou o daň, aniž by
     * bylo z čeho poznat proč.
     *
     * `$onPayable` = zrcadlo {@see fetchReceivedAdvances} s `$onReceivable`: zálohová PF
     * zaplacená přímo na saldokontní účet (pravidlo `advance.paid.payment` s 321 místo 314).
     * Úhrada 321 MD / 221 D nemá na 321 doklad a přijatý DDKP k ní (343 MD / 321 D) uzavře
     * zkratka „uhrazeno" ve {@see fetchOpenPurchases}. Položkou je proto úhrada snížená
     * o čistý pohyb DDKP na účtu, dokud k asOf není zaúčtovaná konečná faktura (tu pak
     * vyrovnává {@see advanceOnAccountCte}). Záloha s vlastním předpisem na účtu se nebere
     * a samostatný DDKP taky ne: ten na 321 nese vlastní předpis i úhradu a vyrovná se sám.
     *
     * Úhrada zálohy je v Kč ({@see advanceMatchCzkSql}): `payment_matches.amount` cizoměnového
     * pohybu je v měně pohybu a položka pak nesla částku v dolarech či eurech jako koruny. Čerpání DDKP a konečnou fakturou se bere ze všech zápisů
     * jejich skupiny zaúčtování.
     *
     * @return list<array<string,mixed>>
     */
    private function fetchPaidAdvances(
        int $supplierId,
        int $accountId,
        string $asOf,
        ?int $limit,
        ?int $partnerId = null,
        ?string $dueBefore = null,
        bool $orderByDue = false,
        bool $onPayable = false,
    ): array
    {
        if ($onPayable) {
            $settledAmount = "CASE WHEN l.side = 'credit' THEN l.signed_amount ELSE -l.signed_amount END";
            $settledSide = '';
            $kindFilter = "p.document_kind = 'advance'"
                . ' AND NOT ' . self::purchaseBookedOnAccountSql('p.id') . "
               AND NOT EXISTS (
                   SELECT 1 FROM purchase_invoices fin
                    WHERE fin.supplier_id = p.supplier_id AND fin.advance_purchase_invoice_id = p.id
                      AND " . self::purchaseBookedOnAccountSql('fin.id') . "
               )
               -- Totéž pro zálohu faktury s víc zálohami (PurchaseAdvanceLinks).
               AND NOT EXISTS (
                   SELECT 1 FROM purchase_advance_deductions lnk
                    WHERE lnk.supplier_id = p.supplier_id AND lnk.advance_invoice_id = p.id
                      AND lnk.source = '" . PurchaseAdvanceLinks::SOURCE . "'
                      AND " . self::purchaseBookedOnAccountSql('lnk.final_invoice_id') . '
               )';
            $links = "SELECT id AS child_id, supplier_id, parent_purchase_invoice_id AS advance_id
                        FROM purchase_invoices
                       WHERE document_kind = 'tax_document'
                         AND parent_purchase_invoice_id IS NOT NULL
                         AND advance_purchase_invoice_id IS NULL";
        } else {
            // Konečná faktura čerpá zálohu kreditem zálohového účtu; její debet na témž účtu
            // (např. záloha na služby v téže faktuře) zálohu nečerpá. DDKP se bere čistým
            // pohybem: POHODA jím přeúčtovává základ mezi analytikami 314 a čerpá jen DPH.
            $settledAmount = "CASE WHEN chd.document_kind = 'tax_document'
                                  THEN (CASE WHEN l.side = 'credit' THEN l.signed_amount ELSE -l.signed_amount END)"
                . " WHEN l.side = 'credit' THEN l.signed_amount ELSE 0 END";
            $settledSide = '';
            $kindFilter = "(p.document_kind = 'advance'
                    OR (p.document_kind = 'tax_document' AND p.parent_purchase_invoice_id IS NULL))";
            // Čerpání zálohy má TŘI vazební cesty a všechny musí do součtu:
            //   advance_purchase_invoice_id — vyúčtovací faktura (321 MD / 314 D),
            //   parent_purchase_invoice_id  — přijatý DDKP § 28 (343 MD / 314 D),
            //   samostatný DDKP bez rodiče  — čerpá SÁM SEBE (343 MD / 314 D).
            // DDKP první cestu použít NEMŮŽE: nad advance_purchase_invoice_id je
            // UNIQUE index (jedna záloha = jedna vyúčtovací faktura). Bez druhé větve
            // proto kredit DDKP na 314 vypadl a záloha svítila jako otevřená o celou
            // částku DPH navíc. Vydaná větev (324) tenhle problém nemá — používá
            // obecné parent_invoice_id IS NOT NULL, které chytí DDKP i finál.
            // Podmínka advance_purchase_invoice_id IS NULL v druhé větvi brání dvojímu
            // započtení, kdyby jeden doklad nesl obě vazby.
            // Dobropis k záloze nebo k samostatnému DDKP (vrácení zálohy s opravným dokladem) čerpá
            // zálohu stejně jako DDKP: kredit zálohového účtu. Vydaná větev ho bere obecnou
            // vazbou parent_invoice_id, přijatá ho dřív vynechávala a záloha zůstala otevřená.
            // Samostatný DDKP je sám sobě zálohou i jejím čerpáním: na 314 mu sedí debet
            // z úhrady a kredit vlastní daně, zbytek (základ) čeká na konečnou fakturu. Bez
            // třetí větve by svítil jako otevřený o celou zaplacenou částku včetně daně.
            $links = "SELECT id AS child_id, supplier_id, advance_purchase_invoice_id AS advance_id
                        FROM purchase_invoices
                       WHERE advance_purchase_invoice_id IS NOT NULL
                      UNION ALL
                      SELECT id, supplier_id, parent_purchase_invoice_id
                        FROM purchase_invoices
                       WHERE document_kind IN ('tax_document', 'credit_note')
                         AND parent_purchase_invoice_id IS NOT NULL
                         AND advance_purchase_invoice_id IS NULL
                      UNION ALL
                      SELECT id, supplier_id, id
                        FROM purchase_invoices
                       WHERE document_kind = 'tax_document'
                         AND parent_purchase_invoice_id IS NULL
                         AND advance_purchase_invoice_id IS NULL";
        }
        // Daňový doklad k platbě s čistým DEBETEM na zálohovém účtu zálohu nečerpá, ale
        // přeúčtovává na něj: ABRA Flexi účtuje úhradu zálohy 321 MD / 221 D a ZDD pak
        // 314 MD základ + 343 MD daň / 321 D. Na 314 tak záloha dopadne jen tímhle debetem
        // a bez něj by v saldokontu chyběla, přestože ji hlavní kniha nese až do čerpání
        // konečnou fakturou. Debet se proto přičte k pohybu zálohy, ne odečte od čerpání
        // (záporné čerpání by poměr srazilo na nulu a položka by se vůbec nevybrala).
        // Na saldokontním účtu (`$onPayable`) ZDD dál jen čerpá: debet ZDD na 321 by byl
        // úhradou, kterou vede banka.
        $childSettled = $onPayable ? 'amount' : "CASE WHEN document_kind = 'tax_document' AND amount < 0 THEN 0 ELSE amount END";
        $childFunded = $onPayable ? '0' : "CASE WHEN document_kind = 'tax_document' AND amount < 0 THEN -amount ELSE 0 END";
        $movement = 'COALESCE(paid.paid_czk, 0) + COALESCE(s.funded_czk, 0)';
        // Rozpad ručního zápisu na zálohu (vrácení zálohy zaúčtované ručně, přeúčtování 321/314
        // mimo doklady): kredit zálohového účtu přiřazený záloze ji čerpá. Jen na zálohovém účtu.
        $allocatedBranch = $onPayable ? '' : "
                UNION ALL
                SELECT ja.doc_id, ja.settled
                  FROM (" . self::advanceAllocationsSql('purchase_invoice', $supplierId, $accountId, '(SELECT px.as_of FROM params px)') . ') ja';

        $sql =
            "WITH params AS (
                SELECT CAST(? AS UNSIGNED) AS supplier_id,
                       CAST(? AS DATE) AS as_of,
                       CAST(? AS UNSIGNED) AS account_id
            ), paid AS (
                SELECT advance_id, SUM(paid_czk) AS paid_czk
                  FROM (
                      SELECT pm.purchase_invoice_id AS advance_id, " . self::advanceMatchCzkSql('debit', 'ppi') . " AS paid_czk
                        FROM payment_matches pm
                        CROSS JOIN params x
                        JOIN bank_transactions bt ON bt.id = pm.bank_transaction_id
                        JOIN bank_statements bs ON bs.id = bt.statement_id
                        JOIN purchase_invoices ppi ON ppi.id = pm.purchase_invoice_id AND ppi.supplier_id = pm.supplier_id
                                                  AND ppi.document_kind IN ('advance', 'tax_document')
                       WHERE pm.supplier_id = x.supplier_id AND pm.purchase_invoice_id IS NOT NULL
                         AND DATE(bt.posted_at) <= x.as_of
                         AND EXISTS (
                             SELECT 1
                               FROM journal_entries e
                               JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                               JOIN chart_of_accounts ca ON ca.id = l.account_id
                               LEFT JOIN journal_entries rev ON rev.id = e.reversed_by
                              WHERE e.supplier_id = pm.supplier_id
                                AND e.source_type = 'bank' AND e.source_id = bt.id
                                AND e.posted_at IS NOT NULL AND e.entry_date <= x.as_of
                                AND (e.reversed_by IS NULL OR rev.entry_date > x.as_of)
                                AND l.side = 'debit'
                                AND (ca.id = x.account_id OR ca.parent_id = x.account_id)
                         )
                      UNION ALL
                      SELECT cd.purchase_invoice_id AS advance_id, cd.total_amount AS paid_czk
                        FROM cash_documents cd
                        CROSS JOIN params x
                        JOIN purchase_invoices cpi ON cpi.id = cd.purchase_invoice_id AND cpi.supplier_id = cd.supplier_id
                                                  AND cpi.document_kind IN ('advance', 'tax_document')
                       WHERE cd.supplier_id = x.supplier_id AND cd.purchase_invoice_id IS NOT NULL
                         AND cd.issue_date <= x.as_of
                         AND EXISTS (
                             SELECT 1
                               FROM journal_entries e
                               JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                               JOIN chart_of_accounts ca ON ca.id = l.account_id
                               LEFT JOIN journal_entries rev ON rev.id = e.reversed_by
                              WHERE e.supplier_id = cd.supplier_id
                                AND e.source_type = 'cash' AND e.source_id = cd.id
                                AND e.posted_at IS NOT NULL AND e.entry_date <= x.as_of
                                AND (e.reversed_by IS NULL OR rev.entry_date > x.as_of)
                                AND l.side = 'debit'
                                AND (ca.id = x.account_id OR ca.parent_id = x.account_id)
                         )
                      UNION ALL
                      SELECT l.doc_id, l.opening_amount
                        FROM params x
                        JOIN journal_entries e ON e.supplier_id = x.supplier_id AND e.source_type = 'opening'
                             AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL AND e.entry_date <= x.as_of
                        JOIN journal_entry_document_links l ON l.supplier_id = e.supplier_id AND l.entry_id = e.id
                             AND l.doc_type = 'purchase_invoice' AND l.opening_amount > 0
                        JOIN chart_of_accounts ca ON ca.id = l.opening_account_id AND ca.supplier_id = l.supplier_id
                        JOIN purchase_invoices opa ON opa.id = l.doc_id AND opa.supplier_id = l.supplier_id
                             AND opa.document_kind = 'advance' AND opa.status NOT IN ('draft', 'cancelled')
                       WHERE ca.id = x.account_id OR ca.parent_id = x.account_id
                  ) movements
                 GROUP BY advance_id
            ), settled_child AS (
                SELECT link.advance_id, link.child_id, chd.document_kind, SUM({$settledAmount}) AS amount
                  FROM (
                      {$links}
                  ) link
                  CROSS JOIN params x
                  JOIN purchase_invoices chd ON chd.id = link.child_id
                  JOIN (" . DocumentPostingGroup::entriesSql('purchase_invoice', $supplierId) . ") de ON de.doc_id = link.child_id
                  JOIN journal_entries e ON e.supplier_id = link.supplier_id AND e.id = de.entry_id
                  JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                  JOIN chart_of_accounts ca ON ca.id = l.account_id
                  LEFT JOIN journal_entries rev ON rev.id = e.reversed_by
                 WHERE link.supplier_id = x.supplier_id
                   AND e.posted_at IS NOT NULL AND e.entry_date <= x.as_of
                   AND (e.reversed_by IS NULL OR rev.entry_date > x.as_of)
                   {$settledSide}
                   AND (ca.id = x.account_id OR ca.parent_id = x.account_id)
                 GROUP BY link.advance_id, link.child_id, chd.document_kind
            ), settled AS (
                SELECT advance_id, SUM({$childSettled}) AS settled_czk, SUM({$childFunded}) AS funded_czk
                  FROM settled_child
                 GROUP BY advance_id
            ), deducted AS (
                -- Čerpání po dvojicích záloha × konečná faktura (purchase_advance_deductions):
                -- faktura, která odečítá víc záloh, nebo záloha čerpaná víc fakturami.
                -- Platí od zaúčtování konečné faktury, stejně jako vazba výše.
                SELECT pad.advance_invoice_id AS advance_id, SUM(pad.amount) AS amount
                  FROM purchase_advance_deductions pad
                  CROSS JOIN params x
                 WHERE pad.supplier_id = x.supplier_id
                   AND " . self::advanceDeductionCountsSql('pad', 'purchase_invoice', 'x.as_of') . "
                 GROUP BY pad.advance_invoice_id
                UNION ALL
                -- Vrácení zálohy: příchozí platba spárovaná se zálohou, zaúčtovaná na zálohový účet.
                SELECT pm.purchase_invoice_id, SUM(" . self::advanceMatchCzkSql('credit', 'rpi') . ")
                  FROM payment_matches pm
                  CROSS JOIN params x
                  JOIN bank_transactions bt ON bt.id = pm.bank_transaction_id AND bt.amount > 0
                  JOIN bank_statements bs ON bs.id = bt.statement_id
                  JOIN purchase_invoices rpi ON rpi.id = pm.purchase_invoice_id AND rpi.supplier_id = pm.supplier_id
                 WHERE pm.supplier_id = x.supplier_id AND pm.purchase_invoice_id IS NOT NULL
                   AND EXISTS (SELECT 1 FROM journal_entries re
                                 JOIN journal_entry_lines rl ON rl.entry_id = re.id AND rl.supplier_id = re.supplier_id
                                 JOIN chart_of_accounts rca ON rca.id = rl.account_id
                                 LEFT JOIN journal_entries rrev ON rrev.id = re.reversed_by
                                WHERE re.supplier_id = pm.supplier_id AND re.source_type = 'bank' AND re.source_id = bt.id
                                  AND re.posted_at IS NOT NULL AND re.entry_date <= x.as_of
                                  AND (re.reversed_by IS NULL OR rrev.entry_date > x.as_of)
                                  AND rl.side = 'credit' AND (rca.id = x.account_id OR rca.parent_id = x.account_id))
                 GROUP BY pm.purchase_invoice_id
                UNION ALL
                -- Vratka zálohy pokladnou: příjmový doklad navázaný na zálohu účtuje 211 MD / 314 D
                -- ({@see \MyInvoice\Service\Accounting\Cash\CashDocumentService}). Bez téhle větve
                -- hlavní kniha zálohu vynulovala, saldokonto ji drželo otevřenou celou.
                SELECT cd.purchase_invoice_id, SUM(cd.total_amount)
                  FROM cash_documents cd
                  CROSS JOIN params x
                  JOIN purchase_invoices cpi ON cpi.id = cd.purchase_invoice_id AND cpi.supplier_id = cd.supplier_id
                 WHERE cd.supplier_id = x.supplier_id AND cd.purchase_invoice_id IS NOT NULL
                   AND cd.doc_type = 'in' AND cd.issue_date <= x.as_of
                   AND EXISTS (SELECT 1 FROM journal_entries re
                                 JOIN journal_entry_lines rl ON rl.entry_id = re.id AND rl.supplier_id = re.supplier_id
                                 JOIN chart_of_accounts rca ON rca.id = rl.account_id
                                 LEFT JOIN journal_entries rrev ON rrev.id = re.reversed_by
                                WHERE re.supplier_id = cd.supplier_id AND re.source_type = 'cash' AND re.source_id = cd.id
                                  AND re.posted_at IS NOT NULL AND re.entry_date <= x.as_of
                                  AND (re.reversed_by IS NULL OR rrev.entry_date > x.as_of)
                                  AND rl.side = 'credit' AND (rca.id = x.account_id OR rca.parent_id = x.account_id))
                 GROUP BY cd.purchase_invoice_id{$allocatedBranch}
            ), deducted_sum AS (
                SELECT advance_id, SUM(amount) AS amount FROM deducted GROUP BY advance_id
            )
            SELECT p.id AS doc_id,
                   COALESCE(NULLIF(p.vendor_invoice_number, ''), NULLIF(p.varsymbol, ''), CONCAT('#', p.id)) AS doc_no,
                   p.issue_date, p.due_date, p.status,
                   cl.id AS partner_id, cl.company_name AS partner_name,
                   cur.code AS currency_code,
                   {$movement} AS paid_czk, COALESCE(s.settled_czk, 0) + COALESCE(dd.amount, 0) AS settled_czk,
                   (SELECT td.id FROM purchase_invoices td
                     WHERE td.supplier_id = p.supplier_id AND td.parent_purchase_invoice_id = p.id
                       AND td.document_kind = 'tax_document' AND td.status NOT IN ('draft', 'cancelled')
                     ORDER BY td.id LIMIT 1) AS tax_document_id
              FROM (SELECT advance_id FROM paid
                    UNION
                    SELECT advance_id FROM settled WHERE funded_czk > 0) src
              JOIN purchase_invoices p ON p.id = src.advance_id
              JOIN params x ON x.supplier_id = p.supplier_id
              JOIN clients cl ON cl.id = p.vendor_id
              JOIN currencies cur ON cur.id = p.currency_id
              LEFT JOIN paid ON paid.advance_id = p.id
              LEFT JOIN settled s ON s.advance_id = p.id
              LEFT JOIN deducted_sum dd ON dd.advance_id = p.id
             WHERE {$kindFilter}
               AND " . self::advanceOpenFilterSql($movement, 'COALESCE(s.settled_czk, 0) + COALESCE(dd.amount, 0)')
               . self::partnerSql($partnerId)
               . self::dueBeforeSql('p', $dueBefore)
               . self::orderSql('p', $orderByDue);

        return $this->fetchDefinitiveOpenRows(
            $sql,
            static fn (string $pageSql): array => [$supplierId, $asOf, $accountId],
            static function (array $r) use ($onPayable): array {
                $paid = round((float) $r['paid_czk'], 2);
                $settled = round((float) $r['settled_czk'], 2);
                return [
                    'kind'           => $onPayable ? 'advance_pending' : 'document',
                    // Záloha na zálohovém účtu: vyrovná ji čerpání konečnou fakturou.
                    'settleable'     => !$onPayable,
                    'tax_document_id' => $r['tax_document_id'] !== null ? (int) $r['tax_document_id'] : null,
                    'doc_type'       => 'purchase_invoice',
                    'doc_id'         => (int) $r['doc_id'],
                    'doc_no'         => (string) $r['doc_no'],
                    'issue_date'     => (string) $r['issue_date'],
                    'due_date'       => (string) $r['due_date'],
                    'status'         => (string) $r['status'],
                    'partner_id'     => (int) $r['partner_id'],
                    'partner_name'   => (string) $r['partner_name'],
                    'currency_code'  => (string) $r['currency_code'],
                    'booked_signed'  => $paid,
                    'foreign_signed' => 0.0,
                    'paid_ratio'     => $paid > 0.0 ? min(1.0, max(0.0, $settled / $paid)) : 0.0,
                ];
            },
            $limit,
        );
    }

    /**
     * Vydané faktury otevřené k asOf. Oproti původní verzi tři změny, VŠECHNY
     * výkonové (výstup je řádek po řádku shodný):
     *   1. `paid_as_of` a `advance_on_account` byly korelované poddotazy počítané
     *      na KAŽDÝ řádek sestavy (a `paid_as_of` v sobě mělo ještě jeden poddotaz
     *      na řádek platby); teď jsou to CTE agregace spočtené jednou.
     *   2. Filtr otevřenosti ({@see openFilterSql}) je v SQL, takže se do PHP
     *      netahají doklady, které sestava stejně zahodí.
     *   3. Volitelný `LIMIT` — sestava má strop, viz `SaldoService::MAX_OPEN_ITEMS`.
     *
     * Filtr je v `HAVING`, ne v obalujícím `SELECT * FROM (…)`: obal by MariaDB donutil
     * materializovat KAŽDÝ zaúčtovaný doklad do temp tabulky (nad `tmp_table_size` na disk),
     * což bylo měřitelně dvakrát dražší než ponechat agregaci v hlavním dotazu.
     *
     * `HAVING` NESMÍ odkazovat aliasy `paid_as_of` / `advance_on_account` /
     * `amount_to_pay` — jsou stejnojmenné jako podkladové sloupce a MariaDB tam
     * přednostně vezme SLOUPEC, tedy `NULL` místo `COALESCE(...,0)`, a filtr pak tiše
     * zahodí všechny řádky. Výrazy proto drží proměnné `$…Expr` a používají se v SELECT
     * i v HAVING doslova.
     *
     * ID (supplier/account/partner) jdou do SQL LITERÁLEM, ne placeholderem — jsou to
     * `int`, takže tudy neprojde uživatelský vstup (týž vzor jako
     * {@see PurchaseSettledExpr::settled()}). Není to kosmetika: nativní prepared
     * statement se v MariaDB optimalizuje BEZ znalosti hodnot a u těchhle ID pak
     * neprovede rozklad CTE na LATERAL DERIVED — naměřeno 1,63 s místo 0,81 s na
     * stejném dotazu. Zbylé placeholdery jsou tím pádem VŠECHNY `asOf`, takže se
     * parametry nedají prohodit.
     *
     * @return list<array<string,mixed>>
     */
    private function fetchOpenInvoices(
        int $supplierId,
        int $accountId,
        string $asOf,
        ?int $limit,
        ?int $partnerId = null,
        ?string $dueBefore = null,
        bool $orderByDue = false,
        bool $stream = false,
        ?array $invoiceIds = null,
        bool $currentRead = false,
        bool $componentsOnly = false,
    ): array|\Generator
    {
        $invoiceFilter = $invoiceIds === null ? '' : ' AND d.id IN (' . implode(',', array_map('intval', $invoiceIds)) . ')';
        $lock = $currentRead ? ' FOR UPDATE' : '';
        $advanceCte = $this->advanceOnAccountCte('credit', $supplierId, $accountId, $currentRead);

        $paidExpr    = 'COALESCE(paid.paid_sum, 0)';
        // Předplacení zálohami uhrazenými přímo na účet, po konečných fakturách ({@see advanceDrawLinesCte}).
        $advanceExpr = 'ROUND(COALESCE(advl.lines_sum, 0), 2)';
        $toPayExpr   = 'COALESCE(d.amount_to_pay, 0)';
        $bookedExpr  = 'ROUND(SUM(b.booked_part), 2)';
        $foreignExpr = "CASE WHEN SUM(b.foreign_trace) = 0 AND d.import_amount_to_pay_czk IS NOT NULL
                             THEN CASE WHEN {$bookedExpr} = d.import_total_with_vat_czk THEN d.total_with_vat
                                       WHEN {$bookedExpr} = -ABS(d.import_total_with_vat_czk) THEN -ABS(d.total_with_vat)
                                       ELSE COALESCE(ROUND({$bookedExpr} * ABS(d.amount_to_pay) / NULLIF(ABS(d.import_amount_to_pay_czk), 0), 2), 0) END
                             ELSE ROUND(SUM(b.foreign_part), 2) END";
        // Proplacený dobropis se v `invoice_payments` neobjeví (PAYABLE_TYPES ho tam
        // nepustí) — zkratka „vrácené peníze ⇒ poměr 1" je proto jediný způsob, jak
        // ho uzavřít. Zrcadlí zkratku `d.status='paid'` z fetchOpenPurchases().
        // SSOT predikátu: {@see CreditNoteRefundExpr}.
        $refundedExpr = CreditNoteRefundExpr::refundedAsOfSql('d');
        $manualExpr = 'ROUND(COALESCE(man.settled, 0), 2)';
        $paymentRatio = "CASE WHEN {$refundedExpr} THEN 1 ELSE " . self::paidRatioSql(
            "{$paidExpr} + {$advanceExpr}",
            "{$toPayExpr} + {$advanceExpr}",
        ) . ' END';
        $ratio = self::withManualSettlementSql($paymentRatio, $manualExpr, $bookedExpr);
        $fxCte = LinkedManualSettlementSql::revaluationsSql('invoice', 'credit',
            LinkedManualSettlementSql::accountIdPredicate($accountId), (string) $supplierId);
        $fxRemaining = self::revaluationRemainingSql($toPayExpr, $paymentRatio, 1);
        $manualCte = LinkedManualSettlementSql::settledSql(
            'invoice',
            'credit',
            LinkedManualSettlementSql::accountIdPredicate($accountId),
            (string) $supplierId,
            currentRead: $currentRead,
        );

        $sql =
            "WITH bank_settle AS (
                " . self::bankSettleCte($supplierId, $currentRead) . "
            ), fx AS (
                {$fxCte}
            ), man AS (
                {$manualCte}
            ), paid AS (
                SELECT ip.invoice_id, SUM(ip.amount) AS paid_sum
                  FROM invoice_payments ip
                  LEFT JOIN bank_transactions ipbt ON ipbt.id = ip.bank_transaction_id
                  LEFT JOIN bank_settle bs ON bs.bank_transaction_id = ip.bank_transaction_id
                 WHERE ip.supplier_id = {$supplierId}
                   AND COALESCE(bs.settled_on, DATE(ipbt.posted_at), ip.paid_on) <= ?
                 GROUP BY ip.invoice_id{$lock}
            ), advances AS (
                {$advanceCte}
            ), " . self::advanceDrawLinesCte($supplierId, $currentRead) . "
            
            SELECT d.id AS doc_id,
                   COALESCE(NULLIF(d.varsymbol, ''), CONCAT('#', d.id)) AS doc_no,
                   d.issue_date, d.due_date, d.status, d.invoice_type, d.paid_at, d.parent_invoice_id,
                   cl.id AS partner_id, cl.company_name AS partner_name,
                   cur.code AS currency_code,
                   {$toPayExpr} AS amount_to_pay,
                   {$paidExpr} AS paid_as_of,
                   {$advanceExpr} AS advance_on_account,
                   {$manualExpr} AS manual_settled,
                   {$fxRemaining} AS fx_remaining,
                   COALESCE((SELECT SUM(fx.delta) FROM fx WHERE fx.doc_id = d.id), 0) AS fx_booked,
                   {$bookedExpr} AS booked_signed,
                   {$foreignExpr} AS foreign_signed
              FROM (" . self::bookedByDocSql('invoice', $supplierId, $accountId, $currentRead, $invoiceIds) . ") b
              JOIN invoices d      ON d.id = b.doc_id AND d.supplier_id = {$supplierId}
              JOIN clients cl      ON cl.id = d.client_id
              JOIN currencies cur  ON cur.id = d.currency_id
              LEFT JOIN paid       ON paid.invoice_id = d.id
              LEFT JOIN advance_lines advl ON advl.final_id = d.id
              LEFT JOIN man        ON man.doc_id = d.id
             WHERE d.status <> 'draft'
               AND (d.status <> 'cancelled' OR d.cancelled_at IS NULL OR DATE(d.cancelled_at) > ?)
               " . self::partnerSql($partnerId) . self::dueBeforeSql('d', $dueBefore) . $invoiceFilter . "
             GROUP BY d.id, doc_no, d.issue_date, d.due_date, d.status, d.invoice_type, d.paid_at, d.parent_invoice_id,
                      cl.id, cl.company_name, cur.code, d.amount_to_pay, d.total_with_vat, d.import_amount_to_pay_czk, d.import_total_with_vat_czk,
                      paid.paid_sum, advl.lines_sum, man.settled
            HAVING " . ($componentsOnly ? '1=1' : self::openFilterSql($bookedExpr, $ratio, 'fx_remaining')) . "
             " . ($stream ? ' ORDER BY cl.id, d.due_date, d.id' : self::orderSql('d', $orderByDue));

        $fetch = $stream ? 'iterateDefinitiveOpenRows' : 'fetchDefinitiveOpenRows';
        return $this->$fetch(
            $sql,
            static fn (string $pageSql): array => self::asOfParams($pageSql, $asOf),
            function (array $r) use ($asOf, $componentsOnly): array {
                if ($componentsOnly) return $r;
                // Předplacení z proformy uhrazené PŘÍMO na tenhle účet (viz advanceOnAccountCte):
                // vstupuje do čitatele i jmenovatele poměru. `amount_to_pay` finální faktury je
                // o zálohu snížené (u plně předplacené je nulové), takže bez téhle korekce vyjde
                // poměr 0 (nebo 1 z nesouvisejícího zbytku) a doklad svítí jako celý otevřený.
                $advance = round((float) $r['advance_on_account'], 2);
                return [
                    'doc_type'       => 'invoice',
                    'doc_id'         => (int) $r['doc_id'],
                    'doc_no'         => (string) $r['doc_no'],
                    'issue_date'     => (string) $r['issue_date'],
                    'due_date'       => (string) $r['due_date'],
                    'status'         => (string) $r['status'],
                    'partner_id'     => (int) $r['partner_id'],
                    'partner_name'   => (string) $r['partner_name'],
                    'currency_code'  => (string) $r['currency_code'],
                    'booked_signed'  => round((float) $r['booked_signed'], 2),
                    'foreign_signed' => round((float) $r['foreign_signed'], 2),
                    'fx_remaining'   => (float) $r['fx_remaining'],
                    'fx_booked'      => (float) $r['fx_booked'],
                    // Doklad s vlastním předpisem na účtu: jen ten jde vyrovnat rozpadem zápisu.
                    'settleable'     => true,
                    // Stejnoměnný poměr k asOf; invoice_payments pokrývá bankovní,
                    // hotovostní i ruční platby jednotně. Dobropis tam ale nikdy
                    // nepřistane — jeho proplacení nese stav dokladu (CreditNoteRefundExpr).
                    'paid_ratio'     => self::withManualSettlement(
                        $this->paidRatio(
                            CreditNoteRefundExpr::isRefundedAsOf(
                                (string) $r['invoice_type'],
                                (string) $r['status'],
                                $r['paid_at'] === null ? null : (string) $r['paid_at'],
                                $asOf,
                                (float) $r['amount_to_pay'],
                                $r['parent_invoice_id'] === null ? null : (int) $r['parent_invoice_id'],
                            ),
                            (float) $r['paid_as_of'] + $advance,
                            (float) $r['amount_to_pay'] + $advance,
                        ),
                        (float) $r['manual_settled'],
                        round((float) $r['booked_signed'], 2),
                    ),
                ];
            },
            $limit,
            ...($stream ? [$currentRead, $componentsOnly] : []),
        );
    }

    /**
     * Předpis dokladů na účtu `$accountId` (vč. analytik) k asOf po dokladech: `doc_id`,
     * `booked_part` (MD − D v Kč), `foreign_part` (totéž v cizí měně). Přímý zápis se
     * zdrojem dokladu a zápisy, které doklad vlastní ve skupině zaúčtování
     * ({@see DocumentPostingGroup::entriesSql}): převod z programu, který účtuje doklad po
     * řádcích, nese zdroj jen na prvním zápisu a doklad pak vypadal otevřený o všechny
     * ostatní řádky. Doklad může mít řádek v obou větvích, volající je sčítá v GROUP BY.
     *
     * Každá větev agreguje zvlášť a jde od svého indexu (idx_je_supplier_source, resp.
     * uq_jdp_doc_entry), účet filtruje už uvnitř. Odvozená tabulka nad všemi zápisy dokladů
     * vedla optimalizátor od dokladů k řádkům a u účtu bez dokladů ztrojnásobila čas.
     * Čtyři placeholdery asOf (entry_date a storno v každé větvi).
     *
     * @param 'invoice'|'purchase_invoice' $docType
     * @param list<int>|null $docIds omezení na doklady (rozpad jednoho dokladu)
     */
    private static function bookedByDocSql(string $docType, int $supplierId, int $accountId, bool $currentRead, ?array $docIds = null): string
    {
        $lock = $currentRead ? ' FOR UPDATE' : '';
        $ids = $docIds === null ? null : implode(',', array_map('intval', $docIds));
        $sums = "SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END) AS booked_part,
                 SUM(CASE WHEN l.currency_code IS NOT NULL AND l.currency_code <> 'CZK'
                          THEN (CASE WHEN l.side = 'debit' THEN l.signed_amount_foreign ELSE -l.signed_amount_foreign END)
                          ELSE 0 END) AS foreign_part,
                 COUNT(CASE WHEN l.currency_code <> 'CZK' AND l.amount_foreign IS NOT NULL THEN 1 END) AS foreign_trace";
        $lines = "JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                  JOIN chart_of_accounts ca ON ca.id = l.account_id
                  LEFT JOIN journal_entries rev ON rev.id = e.reversed_by";
        $live = "AND e.posted_at IS NOT NULL AND e.entry_date <= ?
                   AND (e.reversed_by IS NULL OR rev.entry_date > ?)
                   AND (ca.id = {$accountId} OR ca.parent_id = {$accountId})";
        return "(SELECT e.source_id AS doc_id, {$sums}
                   FROM journal_entries e
                   {$lines}
                  WHERE e.supplier_id = {$supplierId} AND e.source_type = '{$docType}'
                    " . ($ids === null ? '' : "AND e.source_id IN ({$ids})") . "
                    {$live}
                  GROUP BY e.source_id{$lock})
                UNION ALL
                (SELECT jdp.doc_id, {$sums}
                   FROM journal_document_postings jdp
                   JOIN journal_entries e ON e.supplier_id = jdp.supplier_id AND e.id = jdp.entry_id
                   {$lines}
                  WHERE jdp.supplier_id = {$supplierId} AND jdp.doc_type = '{$docType}' AND e.source_id IS NULL
                    " . ($ids === null ? '' : "AND jdp.doc_id IN ({$ids})") . "
                    {$live}
                  GROUP BY jdp.doc_id{$lock})";
    }

    /**
     * Poměr uhrazení rozšířený o ruční zápis navázaný na doklad ({@see LinkedManualSettlementSql}).
     * Ruční vyrovnání (kurzový rozdíl, odpis) žije jen v CZK na saldokontním účtu, takže
     * se k poměru z úhrad přičítá jako podíl zaúčtované částky, ne jako úhrada v měně
     * dokladu. `$manual` i `$bookedOriented` jsou orientované na normální stranu dokladu
     * (kladné = snižuje saldo, resp. předpis), takže dobropis vychází se správným znaménkem.
     */
    private static function withManualSettlement(float $ratio, float $manual, float $bookedOriented): float
    {
        if (abs($manual) < 0.005 || abs($bookedOriented) < 0.005) {
            return $ratio;
        }
        return max(0.0, min(1.0, $ratio + $manual / $bookedOriented));
    }

    /** SQL protějšek {@see withManualSettlement}; výrazy se vkládají doslova (HAVING). */
    private static function withManualSettlementSql(string $ratio, string $manual, string $bookedOriented): string
    {
        return "CASE WHEN ABS({$manual}) < 0.005 OR ABS({$bookedOriented}) < 0.005 THEN ({$ratio})
                     ELSE LEAST(1, GREATEST(0, ({$ratio}) + {$manual} / ({$bookedOriented}))) END";
    }

    /**
     * Předplacení dokladů zálohami uhrazenými přímo na saldokontní účet: `final_id`,
     * `lines_sum` (v měně dokladu). Doklad navázaný na zálohu (vazbou dokladu nebo
     * odpočtovým řádkem faktury s víc zálohami, {@see AdvanceDrawSql}) má předplaceno to,
     * co ze zálohy sám odečítá: odpočtové řádky zálohy s DPH a k nim odečet úhrady bez DDKP
     * v hlavičce (`advance_paid_amount`), nejvýš úhradu zálohy zaúčtovanou na účtu. Postupné
     * čerpání jedné zálohy víc fakturami tak každé faktuře připíše jen její díl. Doklad bez
     * odpočtových řádků zálohy (ručně navázaný, převzatý, vyúčtování jen odečtem v hlavičce,
     * daňový doklad k platbě) má předplacenou celou úhradu zálohy jako dřív. Odkazuje na CTE
     * `advances` ({@see advanceOnAccountCte}), vrací tři CTE (bez úvodního `WITH`).
     */
    private static function advanceDrawLinesCte(int $supplierId, bool $currentRead = false): string
    {
        // Aktuální čtení (uzávěrka pod zámkem) musí vidět i vazbu, kterou mezitím zapsal jiný
        // požadavek, stejně jako `advances`: každá větev je proto samostatný zamykací SELECT.
        $lock = $currentRead ? ' FOR UPDATE' : '';
        // Index zálohy na řádku faktury je společný všem firmám, zamykací čtení proto jde od záloh firmy.
        $stampedItems = $currentRead
            ? 'advances a1 STRAIGHT_JOIN invoice_items ii FORCE INDEX (ix_ii_advance_invoice) ON ii.advance_invoice_id = a1.advance_id'
            : 'invoice_items ii';
        $parentLines = "SELECT -SUM(pii.total_with_vat) FROM invoice_items pii
                          WHERE pii.invoice_id = f.id AND COALESCE(pii.advance_invoice_id, f.parent_invoice_id) = f.parent_invoice_id
                            AND " . AdvanceDrawSql::deductionLine('pii');
        return "advance_parent AS (
                SELECT f.id AS final_id, f.parent_invoice_id AS advance_id, f.invoice_type AS final_type,
                       CASE WHEN COALESCE(({$parentLines}), 0) > 0.005
                            THEN f.advance_paid_amount + ({$parentLines}) ELSE 0 END AS explicit
                  FROM advances a0
                  JOIN invoices f ON f.supplier_id = {$supplierId} AND f.parent_invoice_id = a0.advance_id{$lock}
            ), advance_stamped AS (
                SELECT ii.invoice_id AS final_id, ii.advance_invoice_id AS advance_id, 'invoice' AS final_type,
                       -SUM(ii.total_with_vat) AS explicit
                  FROM {$stampedItems}
                  JOIN invoices f ON f.id = ii.invoice_id
                 WHERE ii.advance_invoice_id IS NOT NULL AND f.supplier_id = {$supplierId}
                   AND f.invoice_type = 'invoice' AND ii.advance_invoice_id <> COALESCE(f.parent_invoice_id, 0)
                   AND " . AdvanceDrawSql::deductionLine('ii') . "
                 GROUP BY ii.invoice_id, ii.advance_invoice_id{$lock}
            ), advance_lines AS (
                SELECT dl.final_id,
                       SUM(CASE WHEN dl.final_type = 'invoice' AND dl.explicit > 0.005
                                THEN LEAST(dl.explicit, a.advance_sum) ELSE a.advance_sum END) AS lines_sum
                  FROM (SELECT final_id, advance_id, final_type, explicit FROM advance_parent
                        UNION ALL
                        SELECT final_id, advance_id, final_type, explicit FROM advance_stamped) dl
                  JOIN advances a ON a.advance_id = dl.advance_id
                 GROUP BY dl.final_id
            )";
    }

    /**
     * Záloha inkasovaná přímo na pohledávku: kolik z ní ubraly konečné faktury zaúčtované
     * na účtu k `x.as_of` (`invoice_id` zálohy, `amount` v Kč, `full_cover`). Faktura
     * s odpočtovými řádky zálohy ubírá jejich základ (daň zálohy už z účtu odčerpal daňový
     * doklad k platbě) a k nim odečet úhrady bez DDKP v hlavičce. Faktura bez odpočtových
     * řádků zálohy (ručně navázaná, převzatá, vyúčtování jen odečtem v hlavičce) zálohu
     * vypořádá celou (`full_cover`), shodně s dřívějším vyřazením zálohy. Vyžaduje CTE `collected` a `params x`.
     */
    private static function drawnOnReceivableCte(): string
    {
        $rate = "CASE WHEN fcur.code = 'CZK' OR f.exchange_rate IS NULL OR f.exchange_rate <= 0 THEN 1 ELSE f.exchange_rate END";
        $parentCzk = AdvanceDrawSql::parentDrawCzk('f', $rate);
        return "SELECT dr.advance_id AS invoice_id, SUM(dr.amount) AS amount, MAX(dr.amount <= 0.005) AS full_cover
                  FROM (SELECT f.parent_invoice_id AS advance_id, {$parentCzk} AS amount
                          FROM collected c0
                          CROSS JOIN params x
                          JOIN invoices f ON f.supplier_id = x.supplier_id AND f.parent_invoice_id = c0.invoice_id
                                         AND f.invoice_type NOT IN ('proforma', 'tax_document')
                          JOIN currencies fcur ON fcur.id = f.currency_id
                         WHERE " . self::invoiceBookedOnAccountSql('f.id') . "
                        UNION ALL
                        SELECT ii.advance_invoice_id, ROUND(-SUM(COALESCE(ii.import_tax_base_czk, ii.total_without_vat * {$rate})), 2)
                          FROM collected c0
                          CROSS JOIN params x
                          JOIN invoice_items ii ON ii.advance_invoice_id = c0.invoice_id
                          JOIN invoices f ON f.id = ii.invoice_id AND f.supplier_id = x.supplier_id
                                         AND f.invoice_type = 'invoice'
                                         AND ii.advance_invoice_id <> COALESCE(f.parent_invoice_id, 0)
                          JOIN currencies fcur ON fcur.id = f.currency_id
                         WHERE " . AdvanceDrawSql::deductionLine('ii') . '
                           AND ' . self::invoiceBookedOnAccountSql('f.id') . "
                         GROUP BY ii.invoice_id, ii.advance_invoice_id, fcur.code, f.exchange_rate) dr
                 GROUP BY dr.advance_id";
    }

    /**
     * Korelovaný poddotaz: kolik z dokladu `d` je předplaceno ZÁLOHOU (proformou /
     * zálohovou PF), jejíž úhrada je zaúčtovaná PŘÍMO NA TENHLE saldokontní účet —
     * tedy bez průchodu přes 324/314.
     *
     * Proč to musí být: proforma je samostatný doklad (`invoices.invoice_type='proforma'`,
     * resp. `purchase_invoices.document_kind='advance'`) a finální faktura na ni ukazuje
     * přes `parent_invoice_id` / `advance_purchase_invoice_id`. `invoice_payments.invoice_id`
     * i `payment_matches.purchase_invoice_id` míří na ZÁLOHU, ne na finální doklad. Účetní,
     * která inkaso proformy účtuje rovnou na 311 (a ne na 324), tak dostane finální fakturu
     * se `amount_to_pay = 0`, žádnou vlastní platbou a plným předpisem na 311 → doklad
     * svítí jako celý otevřený, přestože hlavní kniha ho má vyrovnaný.
     *
     * Podmínka „úhrada zálohy je zaúčtovaná na TENHLE účet" je zároveň rozlišovací znak
     * proti tenantům, kteří 324/314 POUŽÍVAJÍ: tam inkaso kredituje 324 (ne 311) a finální
     * faktura si zálohu zúčtuje sama zápisem 324 MD / 311 D ve VLASTNÍM zápisu, takže
     * `booked_signed` už přichází netto. Pro ně vyjde tenhle poddotaz 0 a chování se nemění.
     *
     * Dřív to byl KORELOVANÝ poddotaz počítaný na každý řádek sestavy; teď je to CTE
     * agregované jednou přes všechny zálohy firmy a napojené `LEFT JOIN`em na
     * `parent_invoice_id` / `advance_purchase_invoice_id`. Podmínka „záloha má vůbec
     * nějaký navazující doklad" ({@see $childExists}) není nový filtr, jen předvýběr:
     * zálohy bez následníka se stejně nemají na co napojit, takže výsledek je shodný.
     *
     * Všechny placeholdery jsou asOf (entry_date a storno za každou větev), hodnoty dodává
     * {@see asOfParams()}; ID jsou literály.
     *
     * @param 'credit'|'debit' $side strana, na kterou úhrada zálohy dopadá na daném účtu
     *                               (311 pohledávka → credit, 321 závazek → debit)
     */
    private function advanceOnAccountCte(string $side, int $supplierId, int $accountId, bool $currentRead = false): string
    {
        $lock = $currentRead ? ' FOR UPDATE' : '';
        // Každý kanál úhrady je samostatný EXISTS, ne jeden s OR uvnitř.
        // Jediný EXISTS MariaDB přepsala na semi-join a vedla ho od CELÉHO deníku firmy
        // přes všechny zálohy do plateb (velká firma: 3,7 mil. bodových čtení, 3,5 s). Takhle
        // je každá větev bodový dotaz přes idx_je_supplier_source na jednu platbu.
        $posted = static fn (string $sourceTypes, string $sourceId, string $firm, string $entrySide): string =>
            "EXISTS (SELECT 1
                       FROM journal_entries pe
                       JOIN journal_entry_lines pl ON pl.entry_id = pe.id AND pl.supplier_id = pe.supplier_id
                       JOIN chart_of_accounts pca ON pca.id = pl.account_id
                       LEFT JOIN journal_entries prev ON prev.id = pe.reversed_by
                      WHERE pe.supplier_id = {$firm} AND pe.source_type IN ({$sourceTypes}) AND pe.source_id = {$sourceId}
                        AND pe.posted_at IS NOT NULL AND pe.entry_date <= ?
                        AND (pe.reversed_by IS NULL OR prev.entry_date > ?)
                        AND pl.side = {$entrySide} AND pca.supplier_id = {$supplierId}
                        AND (pca.id = {$accountId} OR pca.parent_id = {$accountId}){$lock})";

        if ($side === 'credit') {
            // Navazující doklad: vazba dokladu, nebo konečná faktura čerpající zálohu
            // odpočtovým řádkem (faktura s víc zálohami, AdvanceDrawSql).
            $childExists = "(EXISTS (SELECT 1 FROM invoices ch
                                     WHERE ch.supplier_id = pf.supplier_id AND ch.parent_invoice_id = pf.id{$lock})
                             OR " . AdvanceDrawSql::advanceHasDrawLines('pf') . ')';

            return
                "SELECT pip.invoice_id AS advance_id, SUM(pip.amount) AS advance_sum
                   FROM invoice_payments pip
                   JOIN invoices pf ON pf.id = pip.invoice_id AND pf.supplier_id = pip.supplier_id
                                   AND pf.invoice_type = 'proforma'
                  WHERE pip.supplier_id = {$supplierId}
                    AND {$childExists}
                    AND (
                        (pip.bank_transaction_id IS NOT NULL AND " . $posted("'bank'", 'pip.bank_transaction_id', 'pip.supplier_id', "'credit'") . ")
                        OR EXISTS (SELECT 1 FROM cash_documents cd
                                    WHERE cd.supplier_id = pip.supplier_id AND cd.invoice_payment_id = pip.id
                                      AND " . $posted("'cash'", 'cd.id', 'cd.supplier_id', "'credit'") . "{$lock})
                        OR (pip.source = 'settlement' AND EXISTS (SELECT 1 FROM invoice_settlements stl
                                    WHERE stl.supplier_id = pip.supplier_id AND stl.doc_type = 'invoice'
                                      AND stl.doc_id = pip.invoice_id AND stl.invoice_payment_id = pip.id
                                      AND " . $posted("'settlement'", 'stl.id', 'stl.supplier_id', "'credit'") . "{$lock}))
                    )
                  GROUP BY pip.invoice_id{$lock}";
        }

        // Přijatá strana nemá jednu tabulku úhrad: záloha se platí bankou (i kartou přes mezičlen,
        // kde závazek odúčtuje až vypořádání), pokladnou nebo zápočtem proti účtu. Dohodu
        // o zápočtu zálohová faktura uzavřít nejde ({@see OffsetRepository::openPayables()}).
        // Částky jsou v měně zálohy a se znaménkem, vratka od dodavatele odečítá.
        $advance = "JOIN purchase_invoices pf ON pf.id = %s AND pf.supplier_id = {$supplierId} AND pf.document_kind = 'advance'
                    JOIN currencies pfc ON pfc.id = pf.currency_id";
        $linked = PurchaseAdvanceLinks::linksSql((string) $supplierId);
        $bankAmount = PurchaseSettledExpr::bankAmountSql('pip', 'pbt', 'pbs', 'pf', 'pfc');
        $cashAmount = PurchaseSettledExpr::cashAmountSql('cd', 'pf', 'pfc');

        return
            "SELECT paid.advance_id, SUM(paid.amount) AS advance_sum
               FROM (
                    SELECT pip.purchase_invoice_id AS advance_id, {$bankAmount} AS amount
                      FROM payment_matches pip
                      JOIN bank_transactions pbt ON pbt.id = pip.bank_transaction_id
                      JOIN bank_statements pbs ON pbs.id = pbt.statement_id
                      " . sprintf($advance, 'pip.purchase_invoice_id') . "
                     WHERE pip.supplier_id = {$supplierId}
                       AND " . $posted("'bank', '" . CardSettlementService::SOURCE_SETTLEMENT . "'", 'pip.bank_transaction_id', 'pip.supplier_id',
                "(CASE WHEN pbt.amount > 0 THEN 'credit' ELSE 'debit' END)") . "
                    UNION ALL
                    SELECT cd.purchase_invoice_id, {$cashAmount}
                      FROM cash_documents cd
                      " . sprintf($advance, 'cd.purchase_invoice_id') . "
                     WHERE cd.supplier_id = {$supplierId}
                       AND " . $posted("'cash'", 'cd.id', 'cd.supplier_id', "(CASE WHEN cd.doc_type = 'in' THEN 'credit' ELSE 'debit' END)") . "
                    UNION ALL
                    SELECT stl.doc_id, stl.amount
                      FROM invoice_settlements stl
                      " . sprintf($advance, 'stl.doc_id') . "
                     WHERE stl.supplier_id = {$supplierId} AND stl.doc_type = 'purchase_invoice'
                       AND " . $posted("'settlement'", 'stl.id', 'stl.supplier_id', "'debit'") . "
               ) paid
              WHERE paid.advance_id IN (SELECT used.advance_id FROM ({$linked}) used)
              GROUP BY paid.advance_id{$lock}";
    }

    /**
     * Přijaté faktury otevřené k asOf — zrcadlo {@see fetchOpenInvoices} (viz tamní
     * komentář k CTE, filtru otevřenosti a limitu).
     *
     * `settled_by_offsets` zůstává KORELOVANÝM výrazem záměrně: je to sdílený zdroj
     * pravdy {@see PurchaseSettledExpr::offsetSettledAsOf()}, který používají i uzávěrka
     * a zápočty. Vlastní „rychlejší" kopie by z něj udělala dvě pravdy — a zápočtové
     * tabulky (`offset_agreement_items`, `invoice_settlements`) jsou o řády menší než
     * platby, takže na nich stojí zlomek nákladu.
     *
     * @return list<array<string,mixed>>
     */
    private function fetchOpenPurchases(
        int $supplierId,
        int $accountId,
        string $asOf,
        ?int $limit,
        ?int $partnerId = null,
        ?string $dueBefore = null,
        bool $orderByDue = false,
        bool $currentRead = false,
        bool $componentsOnly = false,
        ?array $documentIds = null,
    ): array
    {
        $lock = $currentRead ? ' FOR UPDATE' : '';
        $documentFilter = $documentIds === null ? '' : ' AND d.id IN (' . implode(',', array_map('intval', $documentIds ?: [0])) . ')';
        $advanceCte = $this->advanceOnAccountCte('debit', $supplierId, $accountId, $currentRead);
        $offsets = PurchaseSettledExpr::offsetSettledAsOf('d', $currentRead);

        $settlementDate = 'COALESCE(bs.settled_on, DATE(bt.posted_at))';
        $matchAmount    = PurchaseSettledExpr::bankAmountSql('pm', 'bt', 'mbs', 'mpi', 'mdc');
        $cashAmount     = PurchaseSettledExpr::cashAmountSql('cd', 'cpi', 'cdc');
        $cashExpr       = 'COALESCE(ch.cash_sum, 0)';
        $matchedExpr    = 'COALESCE(m.matched_sum, 0)';
        $afterExpr      = 'COALESCE(m.matched_after, 0)';
        $advanceExpr    = 'ROUND(COALESCE(adv.advance_sum, 0), 2)';
        $toPayExpr      = 'COALESCE(d.amount_to_pay, 0)';
        $bookedExpr     = 'ROUND(SUM(b.booked_part), 2)';
        $foreignExpr    = 'ROUND(SUM(b.foreign_part), 2)';

        // Zkratka „doklad je k asOf plně uhrazený podle svého stavu" — SQL protějšek
        // $paidByStatusAsOf níže; bez ní by se do PHP tahaly i doklady, které sestava
        // zahodí jako uzavřené. `{$offsets}` se v HAVING vyhodnotí znovu (aliasy tu
        // odkazovat nelze, viz fetchOpenInvoices) — jsou to dva indexové poddotazy
        // nad drobnými zápočtovými tabulkami.
        // Zkratka „paid ⇒ plně kryto" NEPLATÍ pro doklad, jehož evidované úhrady ho
        // prokazatelně nepokrývají: úhrada existuje, ale nechává na saldokontě zbytek nad
        // korunovou toleranci. Přesně tak vypadal ručně spárovaný nedoplatek — doklad
        // `paid`, banka zaúčtovala jen skutečnou platbu a zbytek na 321 saldokonto
        // schovalo. Dobropisy (záporné `amount_to_pay`) se nehodnotí: jejich proplacení
        // se do poměru nepromítá a zkratka je jediné, co je uzavírá. SQL práh je o haléř
        // nižší než PHP ({@see SHORTFALL_TOLERANCE_CZK}), aby filtr zůstal nadmnožinou.
        $ratioFor = static function (string $offsets) use ($matchedExpr, $cashExpr, $advanceExpr, $toPayExpr, $afterExpr, $bookedExpr): string {
            // settled_outside_amount: úhrada převzatého dokladu mimo evidované kanály, datum nenese.
            $signal = "{$matchedExpr} + {$cashExpr} + ({$offsets}) + {$advanceExpr} + d.settled_outside_amount";
            $signalRatio = self::paidRatioSql($signal, "{$toPayExpr} + {$advanceExpr}");
            $shortfallThreshold = number_format(self::SHORTFALL_TOLERANCE_CZK - 0.01, 2, '.', '');

            return "CASE WHEN d.status = 'paid' AND d.paid_at IS NOT NULL
                          AND DATE(d.paid_at) <= ? AND {$afterExpr} = 0
                          AND NOT ({$toPayExpr} > 0 AND ({$signal}) > 0.005
                                   AND ABS({$bookedExpr} * (1 - ({$signalRatio}))) > {$shortfallThreshold})
                     THEN 1 ELSE {$signalRatio} END";
        };
        $manualExpr = 'ROUND(COALESCE(man.settled, 0), 2)';
        $fxCte = LinkedManualSettlementSql::revaluationsSql('purchase_invoice', 'debit',
            LinkedManualSettlementSql::accountIdPredicate($accountId), (string) $supplierId);
        $fxRemaining = self::revaluationRemainingSql($toPayExpr, $ratioFor($offsets), -1);
        $manualCte = LinkedManualSettlementSql::settledSql(
            'purchase_invoice',
            'debit',
            LinkedManualSettlementSql::accountIdPredicate($accountId),
            (string) $supplierId,
            currentRead: $currentRead,
        );

        $sql =
            "WITH bank_settle AS (
                " . self::bankSettleCte($supplierId, $currentRead) . "
            ), matches AS (
                SELECT pm.purchase_invoice_id AS doc_id,
                       SUM(CASE WHEN {$settlementDate} <= ? THEN {$matchAmount} ELSE 0 END) AS matched_sum,
                       SUM(CASE WHEN {$settlementDate} >  ? THEN 1 ELSE 0 END) AS matched_after
                  FROM payment_matches pm
                  JOIN bank_transactions bt ON bt.id = pm.bank_transaction_id
                  JOIN bank_statements mbs ON mbs.id = bt.statement_id
                  JOIN purchase_invoices mpi ON mpi.id = pm.purchase_invoice_id AND mpi.supplier_id = pm.supplier_id
                  JOIN currencies mdc ON mdc.id = mpi.currency_id
                  LEFT JOIN bank_settle bs ON bs.bank_transaction_id = pm.bank_transaction_id
                 WHERE pm.supplier_id = {$supplierId} AND pm.purchase_invoice_id IS NOT NULL
                 GROUP BY pm.purchase_invoice_id{$lock}
            ), cash AS (
                -- Pokladní úhrady k asOf (vratka odečítá). Stornovaný doklad se počítá,
                -- dokud jeho protizápis k asOf ještě nenastal — stejně jako u zápočtů.
                SELECT cd.purchase_invoice_id AS doc_id, SUM({$cashAmount}) AS cash_sum
                  FROM cash_documents cd
                  JOIN purchase_invoices cpi ON cpi.id = cd.purchase_invoice_id AND cpi.supplier_id = cd.supplier_id
                  JOIN currencies cdc ON cdc.id = cpi.currency_id
                  LEFT JOIN journal_entries crev ON crev.id = cd.reversal_entry_id
                 WHERE cd.supplier_id = {$supplierId} AND cd.purchase_invoice_id IS NOT NULL
                   AND cd.issue_date <= ?
                   AND (cd.status = 'posted' OR (cd.status = 'reversed' AND crev.entry_date > ?))
                 GROUP BY cd.purchase_invoice_id{$lock}
            ), advances AS (
                {$advanceCte}
            ), fx AS (
                {$fxCte}
            ), man AS (
                {$manualCte}
            )
            SELECT d.id AS doc_id,
                   COALESCE(NULLIF(d.varsymbol, ''), CONCAT('#', d.id)) AS doc_no,
                   d.issue_date, d.due_date, d.status, d.paid_at,
                   cl.id AS partner_id, cl.company_name AS partner_name,
                   cur.code AS currency_code,
                   {$toPayExpr} AS amount_to_pay,
                   {$matchedExpr} AS paid_from_matches,
                   {$cashExpr} AS paid_from_cash,
                   {$afterExpr} AS matches_after_as_of,
                   {$offsets} AS settled_by_offsets,
                   d.settled_outside_amount,
                   {$advanceExpr} AS advance_on_account,
                   {$manualExpr} AS manual_settled,
                   {$fxRemaining} AS fx_remaining,
                   -COALESCE((SELECT SUM(fx.delta) FROM fx WHERE fx.doc_id = d.id), 0) AS fx_booked,
                   {$bookedExpr} AS booked_signed,
                   {$foreignExpr} AS foreign_signed
              FROM (" . self::bookedByDocSql('purchase_invoice', $supplierId, $accountId, $currentRead, $documentIds === null ? null : ($documentIds ?: [0])) . ") b
              JOIN purchase_invoices d ON d.id = b.doc_id AND d.supplier_id = {$supplierId}
              JOIN clients cl          ON cl.id = d.vendor_id
              JOIN currencies cur      ON cur.id = d.currency_id
              LEFT JOIN matches m      ON m.doc_id = d.id
              LEFT JOIN cash ch        ON ch.doc_id = d.id
              -- Zálohy faktury: hlavička i víc záloh (PurchaseAdvanceLinks), součet po faktuře.
              LEFT JOIN (SELECT lnk.final_id, SUM(a.advance_sum) AS advance_sum
                           FROM (" . PurchaseAdvanceLinks::linksSql((string) $supplierId) . ") lnk
                           JOIN advances a ON a.advance_id = lnk.advance_id
                          GROUP BY lnk.final_id) adv ON adv.final_id = d.id
              LEFT JOIN man            ON man.doc_id = d.id
             WHERE d.status <> 'draft'
               AND (d.status <> 'cancelled' OR d.cancelled_at IS NULL OR DATE(d.cancelled_at) > ?)
               " . self::partnerSql($partnerId) . self::dueBeforeSql('d', $dueBefore) . $documentFilter . "
             GROUP BY d.id, d.supplier_id, doc_no, d.issue_date, d.due_date, d.status, d.paid_at,
                      cl.id, cl.company_name, cur.code, d.amount_to_pay, d.settled_outside_amount,
                      m.matched_sum, m.matched_after, ch.cash_sum, adv.advance_sum, man.settled
            HAVING " . ($componentsOnly ? '1=1' : self::openFilterSql($bookedExpr, self::withManualSettlementSql(
                $ratioFor(PurchaseSettledExpr::offsetSettledAsOf('d', $currentRead)),
                $manualExpr,
                "-({$bookedExpr})",
            ), 'fx_remaining')) . "
             " . self::orderSql('d', $orderByDue);

        return iterator_to_array($this->iterateDefinitiveOpenRows(
            $sql,
            static fn (string $pageSql): array => self::asOfParams($pageSql, $asOf),
            function (array $r) use ($asOf, $componentsOnly): array {
                // `status='paid'` je stav DOKLADU (kdy ho účetní odkliká), ne datum, ke kterému
                // úhradu zná HLAVNÍ KNIHA. Když k dokladu existuje bankovní párování, které deník
                // uznává AŽ PO rozvahovém dni (PF vystavená 31. 12., zaplacená v lednu, ale
                // `paid_at` doklad nese v prosinci), zkratka „paid ⇒ ratio 1" doklad ze salda
                // vyhodí, přestože HK ho k asOf má otevřený — a konfrontace pak nesedí o celou
                // fakturu. V takovém případě zkratku potlačíme a poměr počítáme z DATOVANÝCH
                // úhrad. Dokladům BEZ bankovního párování (hotovost, ruční „označit zaplaceno")
                // zkratka zůstává — jinak by se z nich staly trvale otevřené položky.
                $paidByStatusAsOf = (string) $r['status'] === 'paid'
                    && $r['paid_at'] !== null
                    && substr((string) $r['paid_at'], 0, 10) <= $asOf
                    && (int) $r['matches_after_as_of'] === 0;
                $advance = round((float) $r['advance_on_account'], 2);
                $booked = round((float) $r['booked_signed'], 2);
                $signal = (float) $r['paid_from_matches'] + (float) $r['paid_from_cash']
                    + (float) $r['settled_by_offsets'] + (float) $r['settled_outside_amount'] + $advance;
                $toPay = (float) $r['amount_to_pay'] + $advance;
                // Nedoplatek na „uhrazeném" dokladu (viz $ratioFor výš): úhrady existují,
                // ale nechávají na saldokontě zbytek nad toleranci → zkratka neplatí.
                $shortfall = (float) $r['amount_to_pay'] > 0
                    && $signal > 0.005
                    && abs(self::settlementAmounts($booked, $this->paidRatio(false, $signal, $toPay))['remaining'])
                        > self::SHORTFALL_TOLERANCE_CZK;
                if ($componentsOnly) return [...$r, 'fully_paid_as_of' => $paidByStatusAsOf && !$shortfall];
                return [
                    'doc_type'       => 'purchase_invoice',
                    'doc_id'         => (int) $r['doc_id'],
                    'doc_no'         => (string) $r['doc_no'],
                    'issue_date'     => (string) $r['issue_date'],
                    'due_date'       => (string) $r['due_date'],
                    'status'         => (string) $r['status'],
                    'partner_id'     => (int) $r['partner_id'],
                    'partner_name'   => (string) $r['partner_name'],
                    'currency_code'  => (string) $r['currency_code'],
                    'booked_signed'  => round((float) $r['booked_signed'], 2),
                    'foreign_signed' => round((float) $r['foreign_signed'], 2),
                    'fx_remaining'   => (float) $r['fx_remaining'],
                    'fx_booked'      => (float) $r['fx_booked'],
                    'settleable'     => true,
                    // status='paid' je autoritativní až od paid_at (a jen bez nedoplatku); jinak
                    // se poměr skládá z kanálů, kterými se přijatá faktura umí vyrovnat: banka
                    // (payment_matches převedené do měny dokladu), pokladna a oba zápočty
                    // ({@see PurchaseSettledExpr::offsetSettledAsOf}). Zálohová PF uhrazená přímo
                    // na 321 (bez 314) vstupuje do poměru zrcadlově k vydané větvi.
                    'paid_ratio'     => self::withManualSettlement(
                        $this->paidRatio($paidByStatusAsOf && !$shortfall, $signal, $toPay),
                        (float) $r['manual_settled'],
                        -$booked,
                    ),
                ];
            },
            $limit,
            $currentRead,
            $componentsOnly,
        ), false);
    }

    /**
     * Poměr uhrazeno/celkem (0..1). Autoritativní stav plné úhrady má přednost (kryje i
     * zaokrouhlovací toleranci InvoicePaymentService a hotovostní plnou úhradu PF,
     * která `paidSignal` vůbec nenaplní). `amount_to_pay` může být záporné
     * (dobropis) — poměr pak vyjde 0 (dobropis se neplatí, PAYABLE_TYPES ho
     * vylučuje z invoice_payments), doklad zůstane plně "otevřený" v původním
     * (záporném) znaménku, což je žádoucí pro netto součet v partnerově saldu.
     */
    private function paidRatio(bool $fullyPaidAsOf, float $paidSignal, float $amountToPay): float
    {
        if ($fullyPaidAsOf) {
            return 1.0;
        }
        if (abs($amountToPay) < 0.005) {
            return 0.0;
        }
        $ratio = $paidSignal / $amountToPay;
        return max(0.0, min(1.0, $ratio));
    }
}
