<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank;

use MyInvoice\Service\Integration\InvoiceWebhookEvents;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\ClientBankAccountRepository;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Import\ImportedPaidInvoicePayment;
use MyInvoice\Service\Invoice\AdvanceDrawLinks;
use MyInvoice\Service\Invoice\FinalFromProformaCreator;
use MyInvoice\Service\Invoice\ProformaPaymentDocuments;
use MyInvoice\Service\Invoice\InvoiceOtherItemPayments;
use MyInvoice\Service\Invoice\InvoicePaymentService;
use MyInvoice\Service\Invoice\IssuedCzkAmounts;
use MyInvoice\Service\Invoice\PaymentTaxDocumentCreator;
use MyInvoice\Service\Invoice\RefundDocument;
use MyInvoice\Service\Mail\PaymentThanksMailer;
use MyInvoice\Service\Bank\Match\MatchSuggestionService;
use MyInvoice\Service\Nonprofit\Membership\MembershipBankPaymentGuard;
use MyInvoice\Service\Payroll\Payment\PayrollBankEvidenceGuard;
use MyInvoice\Support\Sql\PurchaseSettledExpr;
use PDO;

/**
 * Matchne bankovní transakci na fakturu podle VS + amount.
 *
 * Strategie:
 *   1. Příchozí (amount > 0) — hledá fakturu se shodným varsymbol
 *      a) |amount - amount_to_pay| <= 0.05 Kč → 'auto_exact', faktura → paid
 *      b) |amount - amount_to_pay| <= 1 Kč → 'auto_partial' (částečná platba)
 *   2. Odchozí (amount < 0) — hledá přijatou fakturu podle payment_variable_symbol,
 *      varsymbol nebo vendor_invoice_number a částky včetně zaokrouhlení, payment_matches N:N.
 *
 * Tolerance 0.05 Kč pro exact match: typické zaokrouhlení 21 % DPH na
 * vícepoložkové faktuře dává ±0.01 — ±0.04 Kč rozdíl mezi součtem
 * položek a total_with_vat. Příklad: 1241.34 × 1.21 = 1502.0214 →
 * zaokrouhlí buď na 1502.02 (per řádek po výpočtu DPH) nebo 1502.00
 * (suma per řádek bez DPH × sazba). Bank převod je za jednu z hodnot,
 * faktura má druhou — diff 0.02 je legitní. Před 0.05 tolerancí toto
 * padalo do auto_partial a faktura zůstávala neoznačena jako paid.
 *
 * Multi-supplier: VS je unique per (supplier_id, varsymbol). Matcher určuje
 * supplier_id z bank_statement.account_number → currencies.account_number → supplier_id.
 * Pokud žádná currency neodpovídá účtu (bank statement nepatří žádnému supplierovi),
 * vrátí 'unmatched/unknown_supplier'.
 */
final class StatementMatcher
{
    /** Tolerance pro auto_exact match — pokrývá DPH zaokrouhlení (±2-4 haléře typicky). */
    private const EXACT_MATCH_TOLERANCE = 0.05;
    /** Tolerance pro auto_partial — vyšší rozdíly už se ručně rozeznají (splátka / přeplatek). */
    private const PARTIAL_MATCH_TOLERANCE = FxPaymentSettlement::AMOUNT_TOLERANCE;
    /** Účetní (tuzemská) měna — base částky, na kterou přepočítáváme cizoměnové faktury. */
    private const LOCAL_CURRENCY = FxPaymentSettlement::LOCAL_CURRENCY;
    /** Síla shody VS ve sloupci `vs_match_rank`: 2 = doslovná shoda čísla dokladu,
     *  1 = shoda až po normalizaci na číslice (viz preferExactVsMatches). */
    private const VS_RANK_EXACT = 2;

    public function __construct(
        private readonly Connection $db,
        private readonly FinalFromProformaCreator $finalCreator,
        // Volitelný — automatické cesty (GPC import, e-mailové avízo, cron, rescan) jdou
        // přes match() (ne přes MarkPaidAction/manualMatch), takže děkovný e-mail za úhradu
        // se musí poslat odsud. Nullable kvůli izolovaným konstrukcím v testech/skriptech;
        // produkční wiring (Bootstrap) ho vždy injektuje. Viz #127.
        private readonly ?PaymentThanksMailer $paymentThanks = null,
        // Evidence plateb (#89) — exact/partial match příchozí platby vytváří záznam
        // v invoice_payments (N:1, idempotentně přes UNIQUE bank_transaction_id).
        // Nullable kvůli izolovaným konstrukcím v testech; bez service běží legacy
        // chování (přímý UPDATE statusu, bez payment řádků). Bootstrap injektuje vždy.
        private readonly ?InvoicePaymentService $payments = null,
        // Daňový doklad k přijaté platbě — auto DRAFT při částečné úhradě proformy
        // (jen plátce DPH, ne-RC; creator si podmínky hlídá sám, viz catch níže).
        private readonly ?PaymentTaxDocumentCreator $taxDocCreator = null,
        // Aktivita dokladu — zápis „payment_matched" proti vystavené i přijaté faktuře,
        // ať je auto-spárování platby vidět v aktivitě dokladu (GPC import, e-mailové
        // avízo, cron, rematch jdou přes match(), takže ruční logging v Action vrstvě
        // je míjí). Nullable kvůli izolovaným konstrukcím v testech; Bootstrap injektuje.
        private readonly ?ActivityLogger $activityLogger = null,
        private readonly ?ClientBankAccountRepository $clientBankAccounts = null,
        private readonly ?MatchSuggestionService $matchV2 = null,
        // Mzdy spotřebují bankovní pohyb, aniž by přepsaly `match_status` —
        // ten je vyhrazený fakturačnímu párování. Bez téhle stráže by matcher
        // odchozí platbu odvodu podruhé přiřadil k přijaté faktuře a rozpadlo
        // by se saldo. Nullable kvůli izolovaným konstrukcím v testech;
        // Bootstrap injektuje vždy.
        private readonly ?PayrollBankEvidenceGuard $payrollEvidence = null,
        private readonly ?MatchedInvoicePaymentRepair $paymentRepair = null,
        // Jistý převod mezi vlastními účty se spáruje dřív, než by se pohyb nabídl
        // k úhradě dokladu (i bez VS). Nullable kvůli izolovaným konstrukcím v testech.
        private readonly ?\MyInvoice\Service\Accounting\Bank\TransferPairService $ownTransfers = null,
        // Ostatní pohledávky a závazky se zkouší až po fakturách, jen u firmy se zapnutým
        // automatickým párováním. Nullable kvůli izolovaným konstrukcím v testech.
        private readonly ?\MyInvoice\Service\Accounting\OtherItemAutoMatcher $otherItems = null,
        // Pravidlo účtování s předností před párováním si pohyb vezme dřív, než by se
        // spároval s dokladem. Nullable kvůli izolovaným konstrukcím v testech.
        private readonly ?\MyInvoice\Service\Accounting\Bank\DocumentMatchingRulePrecedence $rulePrecedence = null,
    ) {}

    /**
     * Zaloguj spárování platby proti dokladu (vystavená 'invoice' / přijatá
     * 'purchase_invoice'), ať je auto-úhrada vidět v aktivitě dokladu. Volá se UVNITŘ
     * transakce párování (doMatch), aby záznam a úhrada vznikly nebo zanikly spolu.
     * Běžná chyba zápisu shodí jen svůj příkaz a párování pokračuje; odvolanou transakci
     * (1020/1213) ale spolknout nelze, další zápisy by běžely v autocommitu.
     */
    private function logPaymentMatch(
        string $entityType,
        int $entityId,
        ?int $supplierId,
        string $matchStatus,
        float $amount,
        string $vs,
        int $transactionId,
        bool $alreadyPaid = false,
        ?string $endToEndReference = null,
    ): void {
        if ($this->activityLogger === null) {
            return;
        }
        try {
            $this->activityLogger->log(
                $entityType . '.payment_matched',
                null,
                $entityType,
                $entityId,
                [
                    'match'               => $matchStatus,
                    'amount'              => round($amount, 2),
                    'variable_symbol'     => $vs !== '' ? $vs : null,
                    'bank_transaction_id' => $transactionId,
                    'source'              => 'bank',
                    'already_paid'        => $alreadyPaid ?: null,
                ] + ($endToEndReference === null ? [] : ['end_to_end_reference' => $endToEndReference]),
                null,
                null,
                // purchase_invoice ActivityLogger sám neresolvuje → předáváme supplier
                // explicitně; pro 'invoice' se doplní auto z entity (může být null).
                $supplierId,
            );
        } catch (\Throwable $e) {
            if (TransactionFailure::aborted($e)) {
                throw $e;
            }
        }
    }

    /**
     * Očekávaná částka faktury vyjádřená v měně transakce + tolerance (exact, partial).
     * Vrací null, když měny nejdou spolehlivě porovnat (cizoměnový účet × jiná měna faktury
     * — bez kurzu transakce neumíme převést; raději nepárovat než špatně).
     *
     * Platba kartou ($card) má širší kurzovou toleranci (přirážka karetního schématu).
     * Když banka u pohybu uvádí původní částku nákupu v měně dokladu ($original), porovná
     * se přímo ta: eurový pohyb za dolarovou fakturu pak sedí na cent bez jakéhokoli kurzu.
     *
     * @param array{amount: float, currency: string, tx_amount: float}|null $original
     * @return array{expected: float, exact: float, partial: float}|null
     */
    private function expectedMatch(
        float $invoiceAmount,
        string $invoiceCcy,
        float $rate,
        ?string $txCurrency,
        ?float $exactTolerance = null,
        bool $card = false,
        ?array $original = null,
    ): ?array {
        $exact = $exactTolerance !== null && $exactTolerance >= 0.0
            ? $exactTolerance
            : self::EXACT_MATCH_TOLERANCE;
        // Neznámá měna transakce (legacy výpisy) nebo shodná měna → přímé porovnání.
        if ($txCurrency === null || strtoupper($txCurrency) === strtoupper($invoiceCcy)) {
            return ['expected' => $invoiceAmount, 'exact' => $exact, 'partial' => max($exact, self::PARTIAL_MATCH_TOLERANCE)];
        }
        if ($original !== null
            && strtoupper($original['currency']) === strtoupper($invoiceCcy)
            && $original['amount'] > 0.0
            && $original['tx_amount'] > 0.0) {
            // Pohyb v měně účtu odpovídá původní částce nákupu; doklad se porovná v ní a
            // výsledek se vrátí v měně pohybu, aby ho volající srovnal se svou částkou.
            // Jiná původní částka než zbytek dokladu = jiný nákup, nebo částečná úhrada.
            return abs($invoiceAmount - $original['amount']) <= $exact
                ? ['expected' => $original['tx_amount'], 'exact' => $exact, 'partial' => $exact]
                : null;
        }
        // Tuzemská platba cizoměnové faktury → přepočet kurzem faktury (CZK = částka × kurz).
        // Relativní tolerance kvůli kurzovému driftu; partial tier zde nemá smysl (= exact).
        if (strtoupper($txCurrency) === self::LOCAL_CURRENCY) {
            $r = $rate > 0 ? $rate : 1.0;
            // Bankovní pohyb je na haléře; nezaokrouhlený mezivýsledek nesmí
            // na hraně tolerance rozhodnout jinak než skutečná peněžní částka.
            $czk = FxPaymentSettlement::expectedLocalAmount($invoiceAmount, $r);
            $tol = FxPaymentSettlement::matchTolerance($czk, $exact, $card);
            return ['expected' => $czk, 'exact' => $tol, 'partial' => $tol];
        }
        // Cizoměnový účet × jiná měna faktury (např. EUR výpis × CZK/USD faktura) — skip.
        return null;
    }

    /**
     * Z kandidátů nechá jen ty s NEJSILNĚJŠÍ shodou VS.
     *
     * Numerická větev dotazů (`CAST(REGEXP_REPLACE(…,'[^0-9]','') AS UNSIGNED)`) srovná
     * interní varsymbol s písmenným prefixem („PF-2026-0042") na holé číslo, které může
     * kolidovat s `vendor_invoice_number` úplně jiného dokladu. Doslovná shoda čísla
     * dokladu je ale silnější důkaz než shoda až po odstranění prefixu, takže kolizi
     * tohohle druhu rozhodneme ve prospěch přesného kandidáta místo `ambiguous_vs*`
     * a propadu na slabší shodu podle částky a data.
     *
     * Dva doslovně shodné kandidáty (náš VS × VS dodavatele) zůstávají nejednoznačné —
     * tam přednost nemá čemu vzniknout a auto-párování by hádalo.
     *
     * @param list<array<string,mixed>> $matches
     * @return list<array<string,mixed>>
     */
    private function preferExactVsMatches(array $matches): array
    {
        if (count($matches) < 2) {
            return $matches;
        }
        $exact = array_values(array_filter(
            $matches,
            static fn (array $m): bool => (int) ($m['vs_match_rank'] ?? 0) >= self::VS_RANK_EXACT,
        ));
        return $exact === [] ? $matches : $exact;
    }

    /**
     * Zúží kolizi „proforma + její vlastní finál" na proformu. Normalizace VS na číslice
     * srovná „Z2408001" (proforma) i „2408001" (finál z ní vzniklý) na tutéž hodnotu, takže
     * dotaz vrátí obě — to ale není nejednoznačnost, jen dva pohledy na týž obchodní případ.
     * Vrací proformu; kam platbu navázat, rozhodne až logika přesměrování v doMatch().
     *
     * Zúží jen PRÁVĚ pár 1 proforma + 1 finál, který ji čerpá (parent_invoice_id, nebo u faktury
     * čerpající víc záloh odpočtový řádek, {@see AdvanceDrawLinks}). Tři a víc shod, dvě
     * proformy nebo dva nepříbuzné doklady zůstanou nedotčené → dál `ambiguous_vs` (správně).
     *
     * @param list<array<string,mixed>> $matches
     * @return list<array<string,mixed>>
     */
    private function collapseProformaFinalPair(array $matches, int $supplierId): array
    {
        if (count($matches) !== 2) {
            return $matches;
        }
        foreach ([[0, 1], [1, 0]] as [$p, $f]) {
            $proforma = $matches[$p];
            $final    = $matches[$f];
            if (($proforma['invoice_type'] ?? '') === 'proforma'
                && ($final['invoice_type'] ?? '') === 'invoice'
                && ((int) ($final['parent_invoice_id'] ?? 0) === (int) $proforma['id']
                    || ((int) ($final['parent_invoice_id'] ?? 0) === 0
                        && AdvanceDrawLinks::finalDrawsAdvance($this->db->pdo(), $supplierId, (int) $final['id'], (int) $proforma['id'])))
            ) {
                return [$proforma];
            }
        }
        return $matches;
    }

    /**
     * Víc faktur se shodným SAMOSTATNÝM platebním VS (#249) — typicky pravidelná
     * fakturace, kde zákazník platí trvalým příkazem pod jedním VS. Samotný VS tu nestačí:
     * rozhodne částka v měně transakce mezi NEZAPLACENÝMI doklady (zbývající dluh, tolerance
     * jako u běžné shody). Vrací jediného kandidáta, nebo původní seznam, když částka
     * nerozhodne — platba pak zůstane k ručnímu spárování, nikdy se nepřiřadí náhodně.
     *
     * Kolize čistě mezi čísly dokladů (bez platebního VS) se tu záměrně neřeší — ty dál
     * končí jako `ambiguous_vs`, stejně jako dřív.
     *
     * @param list<array<string,mixed>> $matches
     * @return list<array<string,mixed>>
     */
    private function resolveSharedPaymentVs(array $matches, float $amount, ?string $txCurrency, ?float $exactTolerance): array
    {
        $viaPaymentVs = array_filter($matches, static fn (array $m): bool => !empty($m['payment_vs_match']));
        if ($viaPaymentVs === []) {
            return $matches;
        }
        $exact = [];
        $partial = [];
        foreach ($matches as $m) {
            if (($m['status'] ?? '') === 'paid') {
                continue;
            }
            $remaining = round((float) $m['amount_to_pay'] - (float) ($m['paid_total'] ?? 0), 2);
            if ($remaining <= 0.005) {
                continue;
            }
            $expected = $this->expectedMatch($remaining, (string) $m['currency'], IssuedCzkAmounts::settlementRate($m), $txCurrency, $exactTolerance);
            if ($expected === null) {
                continue;
            }
            $diff = abs($amount - $expected['expected']);
            if ($diff <= $expected['exact']) {
                $exact[] = $m;
            } elseif ($diff <= $expected['partial']) {
                $partial[] = $m;
            }
        }
        if (count($exact) === 1) {
            return $exact;
        }
        if ($exact === [] && count($partial) === 1) {
            return $partial;
        }
        // Stejně vysoké splátky téhož kalendáře: trvalý příkaz hradí nejstarší nezaplacenou.
        $calendars = array_unique(array_map(static fn (array $m): int => (int) ($m['calendar_id'] ?? 0), $exact));
        if (count($exact) > 1 && count($calendars) === 1 && $calendars[array_key_first($calendars)] > 0) {
            usort($exact, static fn (array $a, array $b): int => [$a['due_date'], $a['id']] <=> [$b['due_date'], $b['id']]);
            return [$exact[0]];
        }
        return $matches;
    }

    public function match(int $transactionId): array
    {
        return $this->rememberReason($transactionId, $this->matchOtherItem(
            $transactionId,
            $this->afterMatch($transactionId, $this->doMatch($transactionId, false)),
        ));
    }

    /**
     * Spáruje dávku ve dvou průchodech. Nejdřív proběhnou u všech pohybů silné
     * deterministické shody a skórované návrhy, teprve potom přesná shoda
     * částka+datum u dosud volných odchozích plateb bez VS.
     *
     * @param list<int> $transactionIds
     * @return array<int,array<string,mixed>> Výsledky indexované ID transakce
     */
    public function matchBatch(array $transactionIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $transactionIds),
            static fn (int $id): bool => $id > 0,
        )));
        // Pravidla s předností před párováním se načtou jednou za dávku, ne za každý pohyb.
        return $this->rulePrecedence === null
            ? $this->matchBatchIds($ids)
            : $this->rulePrecedence->withinBatch(fn (): array => $this->matchBatchIds($ids));
    }

    /**
     * @param list<int> $ids
     * @return array<int,array<string,mixed>>
     */
    private function matchBatchIds(array $ids): array
    {
        $results = [];
        foreach ($ids as $transactionId) {
            $results[$transactionId] = $this->doMatch($transactionId, false);
        }
        foreach ($ids as $transactionId) {
            $results[$transactionId] = $this->afterMatch($transactionId, $results[$transactionId]);
        }
        foreach ($ids as $transactionId) {
            if (($results[$transactionId]['reason'] ?? null) === 'property_payment_source_immutable') continue;
            if (($results[$transactionId]['status'] ?? 'unmatched') !== 'unmatched') {
                continue;
            }
            $fallback = $this->doMatch($transactionId, true);
            if (($fallback['status'] ?? 'unmatched') !== 'unmatched') {
                $results[$transactionId] = $this->afterMatch($transactionId, $fallback);
            } elseif (!empty($fallback['requires_review'])) {
                $results[$transactionId] = $fallback + array_intersect_key(
                    $results[$transactionId],
                    ['match_suggestion_id' => true],
                );
            } elseif (!isset($results[$transactionId]['match_suggestion_id'])) {
                $results[$transactionId] = $fallback;
            }
        }
        // Ostatní položky až po všech průchodech: pohyb, který si nárokuje faktura (i až
        // shodou částky a data), jim nepřipadne.
        foreach ($results as $transactionId => $result) {
            $results[$transactionId] = $this->rememberReason($transactionId, $this->matchOtherItem($transactionId, $result));
        }
        return $results;
    }

    /**
     * Pohyb, který fakturační párování nespárovalo ani nenavrhlo, zkusí přiřadit ostatní
     * pohledávce nebo závazku ({@see \MyInvoice\Service\Accounting\OtherItemAutoMatcher}).
     * Přiřazení běží v savepointu: odmítnuté (přeplatek, uzavřené období, pohyb zaúčtovaný
     * jinam) se celé vrátí a pohyb zůstane k ručnímu výběru v dialogu Spárovat.
     *
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    private function matchOtherItem(int $transactionId, array $result): array
    {
        if ($this->otherItems === null || !\MyInvoice\Service\Accounting\OtherItemAutoMatcher::eligible($result)) {
            return $result;
        }
        $pdo = $this->db->pdo();
        try {
            $other = TransactionFailure::retrying($pdo, function () use ($pdo, $transactionId): ?array {
                $this->begin($pdo);
                try {
                    $found = $this->otherItems?->matchTransaction($transactionId);
                    $this->commit($pdo);
                    return $found;
                } catch (\Throwable $e) {
                    $this->rollBackIfOpen($pdo, $e);
                    throw $e;
                }
            });
        } catch (\MyInvoice\Service\Accounting\OtherItemException
            | PostingException
            | \MyInvoice\Service\Accounting\Closing\ClosingException) {
            return ['status' => 'unmatched', 'reason' => \MyInvoice\Service\Accounting\OtherItemAutoMatcher::RESULT_CANDIDATES]
                + array_diff_key($result, ['reason' => true]);
        }
        return $other === null ? $result : $other + array_diff_key($result, ['reason' => true, 'status' => true]);
    }

    /**
     * Důvod posledního neúspěšného automatického párování (#46) — UI ho ukáže
     * u nespárovaného pohybu. Spárováním se důvod maže; už zapsaný stav
     * (already_recorded) ani chybějící pohyb se nepřepisují. Příznak převodu, že pohyb
     * nesmí do automatického účtování ({@see BankTransactionPostingScope}), párování nemaže.
     *
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    private function rememberReason(int $transactionId, array $result): array
    {
        if (!empty($result['already_recorded']) || ($result['reason'] ?? null) === 'transaction_not_found') {
            return $result;
        }
        return (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->transaction(function () use ($transactionId, $result): array {
            $row = (new BankTransactionContext($this->db))->find($transactionId);
            if ($row === null) return $result;
            $supplierId = (int) ($row['statement_supplier_id'] ?? 0);
            if ($supplierId === 0) $supplierId = $this->discoverSupplier($row);
            try {
                if ($supplierId > 0) (new BankTransactionContext($this->db))->mutableTransaction($supplierId, $transactionId);
            } catch (PostingException $e) {
                // Členskou vazbu ukazuje řádek pohybu sám; důvod se k neměnnému pohybu nezapisuje.
                if ($e->errorCode === 'nonprofit_membership_payment_in_use') return ['status' => 'unmatched', 'reason' => 'membership_settled'];
                if ($e->errorCode !== 'property_payment_source_immutable') throw $e;
                return self::propertyPaymentResult();
            }
            return $this->writeReason($transactionId, $result);
        });
    }

    private function writeReason(int $transactionId, array $result): array
    {
        $reason = ($result['status'] ?? 'unmatched') === 'unmatched' && is_string($result['reason'] ?? null)
            ? mb_substr($result['reason'], 0, 40)
            : null;
        $this->db->pdo()->prepare('UPDATE bank_transactions SET match_reason = ? WHERE id = ? AND '
                . BankTransactionPostingScope::noMigrationReviewSql('bank_transactions'))
            ->execute([$reason, $transactionId]);
        return $result;
    }

    /** @var list<string|null> otevřené úrovně: null = vlastní transakce, jinak jméno savepointu */
    private array $txStack = [];

    /**
     * Transakce párování. Běží-li už transakce volajícího (import v transakci, test),
     * použije se savepoint: dřív tu PDO spadlo na „There is already an active
     * transaction". Bez vnější transakce se chová přesně jako dřív.
     */
    private function begin(PDO $pdo): void
    {
        if ($pdo->inTransaction()) {
            $name = 'stmt_match_' . count($this->txStack);
            $pdo->exec('SAVEPOINT ' . $name);
            $this->txStack[] = $name;
            return;
        }
        $pdo->beginTransaction();
        $this->txStack[] = null;
    }

    private function commit(PDO $pdo): void
    {
        $level = array_pop($this->txStack);
        if ($level === null) {
            $pdo->commit();
            return;
        }
        $pdo->exec('RELEASE SAVEPOINT ' . $level);
    }

    private function rollBack(PDO $pdo): void
    {
        $level = array_pop($this->txStack);
        if ($level === null) {
            $pdo->rollBack();
            return;
        }
        $pdo->exec('ROLLBACK TO SAVEPOINT ' . $level);
        $pdo->exec('RELEASE SAVEPOINT ' . $level);
    }

    private function rollBackIfOpen(PDO $pdo, ?\Throwable $cause = null): void
    {
        if ($cause !== null && TransactionFailure::rollbackIfAborted($pdo, $cause)) {
            $this->txStack = [];
            return;
        }
        if ($this->txStack !== [] && $pdo->inTransaction()) {
            $this->rollBack($pdo);
        } else {
            $this->txStack = [];
        }
    }

    /**
     * Firma výpisu kreditní karty: hlavička výpisu ji nese, ale platí jen tehdy, když
     * je účet výpisu u té firmy evidovaný jako úvěrový účet kreditní karty. Jinak 0
     * (neznámý účet zůstane nespárovaný jako dosud).
     */
    private function creditCardStatementSupplier(int $statementSupplierId, string $account): int
    {
        $canonical = AccountNumberNormalizer::canonical($account);
        if ($canonical === null) {
            return 0;
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT 1 FROM supplier_bank_accounts
              WHERE supplier_id = ? AND kind = 'credit_card' AND account_canonical = ? LIMIT 1"
        );
        $stmt->execute([$statementSupplierId, $canonical]);
        return $stmt->fetchColumn() !== false ? $statementSupplierId : 0;
    }

    /** @return array<string,mixed> */
    private function afterMatch(int $transactionId, array $result): array
    {
        if (($result['reason'] ?? null) === 'property_payment_source_immutable') return $result;
        if (($result['status'] ?? 'unmatched') !== 'unmatched' && empty($result['already_recorded'])) {
            $this->syncAdvanceCoveredStatus($transactionId);
        }
        if ($this->matchV2 === null) return $result;
        try {
            return $this->matchV2->afterMatch($transactionId, $result);
        } catch (\Throwable $e) {
            if (TransactionFailure::rollbackIfAborted($this->db->pdo(), $e)) {
                throw $e;
            }
            return $result;
        }
    }

    /** Spárovaná úhrada přijatých dokladů: datum úhrady a konečné faktury krytá zálohou. */
    private function syncAdvanceCoveredStatus(int $transactionId): void
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT supplier_id, purchase_invoice_id FROM payment_matches
              WHERE bank_transaction_id = ? AND purchase_invoice_id IS NOT NULL'
        );
        $stmt->execute([$transactionId]);
        $bySupplier = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $bySupplier[(int) $row['supplier_id']][] = (int) $row['purchase_invoice_id'];
        }
        $sync = new \MyInvoice\Service\PurchaseInvoice\AdvanceCoveredPaidStatus($this->db);
        foreach ($bySupplier as $supplierId => $ids) {
            $sync->afterPaymentsChanged($supplierId, $ids);
        }
    }

    /** @return array<string,mixed> */
    private function doMatch(int $transactionId, bool $allowAmountDateFallback): array
    {
        $pdo = $this->db->pdo();
        $tx = $pdo->prepare(
            'SELECT bt.*, bs.account_number AS recipient_account, bs.bank_code AS recipient_bank,
                    bs.currency AS statement_currency, bs.supplier_id AS statement_supplier_id
               FROM bank_transactions bt
               JOIN bank_statements   bs ON bs.id = bt.statement_id
              WHERE bt.id = ?'
        );
        $tx->execute([$transactionId]);
        $row = $tx->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return ['status' => 'unmatched', 'reason' => 'transaction_not_found'];
        }
        $recorded = in_array((string) ($row['match_status'] ?? ''), ['auto_exact', 'manual', 'ignored'], true);
        $supplierId = $recorded && (int) ($row['statement_supplier_id'] ?? 0) > 0
            ? (int) $row['statement_supplier_id']
            : $this->discoverSupplier($row);
        // Odvolanou transakci (1020/1213) zopakuje, jen když ji vlastní; v cizí ji dostane vlastník.
        $result = TransactionFailure::retrying($pdo, function () use ($pdo, $transactionId, $allowAmountDateFallback, $supplierId, $row, $recorded): array {
            $this->begin($pdo);
            try {
                if ((int) ($row['statement_supplier_id'] ?? 0) > 0) {
                    (new \MyInvoice\Service\Property\Payments\Workflow\PaymentMutationContext($this->db))->assertSourceMutable((int) $row['statement_supplier_id'], 'bank', $transactionId);
                }
                if ($supplierId === 0) {
                    $result = $recorded ? $this->recordedResult($transactionId, $row, false)
                        : ['status' => 'unmatched', 'reason' => 'unknown_supplier_for_account'];
                } else {
                    $current = (new BankTransactionContext($this->db))->mutableTransaction($supplierId, $transactionId);
                    $result = $current === null
                        ? ['status' => 'unmatched', 'reason' => 'transaction_not_found']
                        : $this->doMatchCurrent($transactionId, $allowAmountDateFallback, $current, $supplierId);
                }
                $this->commit($pdo);
                return $result;
            } catch (\Throwable $e) {
                $this->rollBackIfOpen($pdo, $e);
                if ($e instanceof PostingException && $e->errorCode === 'property_payment_source_immutable') return self::propertyPaymentResult();
                // Pohyb uhradil členský předpis: jeden takový nesmí shodit přepárování celého výpisu.
                if ($e instanceof PostingException && $e->errorCode === 'nonprofit_membership_payment_in_use') {
                    return ['status' => 'unmatched', 'reason' => 'membership_settled'];
                }
                throw $e;
            }
        });
        if (!$pdo->inTransaction() && !empty($result['invoice_id'])) {
            try {
                $this->paymentThanks?->flushDeferred((int) $result['invoice_id']);
            } catch (\Throwable $e) {
                if ($pdo->inTransaction() || TransactionFailure::aborted($e)) throw $e;
                // Platba je commitnutá; trvalý intent zpracuje cron, který chybu fronty hlásí.
            }
        }
        return $result;
    }

    private static function propertyPaymentResult(): array
    {
        return ['status' => 'unmatched', 'reason' => 'property_payment_source_immutable', 'already_recorded' => true, 'requires_review' => true];
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function recordedResult(int $transactionId, array $row, bool $repaired): array
    {
        $pdo = $this->db->pdo();
        $result = ['status' => (string) $row['match_status'], 'already_recorded' => !$repaired];
        if (!empty($row['matched_invoice_id'])) {
            $result['invoice_id'] = (int) $row['matched_invoice_id'];
        } else {
            $purchase = $pdo->prepare(
                'SELECT purchase_invoice_id FROM payment_matches
                  WHERE bank_transaction_id = ? AND purchase_invoice_id IS NOT NULL
                  ORDER BY id LIMIT 1'
            );
            $purchase->execute([$transactionId]);
            $purchaseId = $purchase->fetchColumn();
            if ($purchaseId !== false) {
                $result['purchase_invoice_id'] = (int) $purchaseId;
            }
        }
        return $result;
    }

    /** @param array<string,mixed> $row */
    private function discoverSupplier(array $row): int
    {
        $pdo = $this->db->pdo();
        $isOutgoing = (float) $row['amount'] < 0;
        // Určení supplier_id z bank účtu (currencies.account_number + bank_code).
        // Normalizace přes AccountNumberNormalizer (řeší zero-padding a prefix).
        // Porovnává se i domácí část IBANu (#109) — cizoměnové účty bývají evidované
        // jen IBANem (viz schema currencies), GPC ale nese domácí číslo účtu; bez toho
        // EUR výpis skončil jako unknown_supplier_for_account a nikdy se nespároval.
        $supplierIds = [];
        if (!empty($row['recipient_account'])) {
            $stmt = $pdo->query(
                'SELECT supplier_id, account_number, iban, bank_code FROM currencies
                  WHERE account_number IS NOT NULL OR iban IS NOT NULL'
            );
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $candidate) {
                $iban = isset($candidate['iban']) && is_string($candidate['iban']) ? $candidate['iban'] : null;
                // Bank code filter (jen když výpis kód banky nese): kandidátův kód
                // z bank_code sloupce, případně z IBANu. Neznámý kód nevyřazuje —
                // radši porovnat číslo účtu než ztratit IBAN-only řádek.
                if (!empty($row['recipient_bank'])) {
                    $candidateBank = (string) ($candidate['bank_code'] ?? '');
                    if ($candidateBank === '' && $iban !== null) {
                        $candidateBank = (string) AccountNumberNormalizer::czechIbanBankCode($iban);
                    }
                    if ($candidateBank !== '' && $candidateBank !== (string) $row['recipient_bank']) {
                        continue;
                    }
                }
                if (AccountNumberNormalizer::matchesAny((string) $row['recipient_account'], $candidate['account_number'] ?? null, $iban)) {
                    $supplierIds[] = (int) $candidate['supplier_id'];
                }
            }
        }
        $supplierIds = array_values(array_unique($supplierIds));
        $supplierId = count($supplierIds) === 1 ? $supplierIds[0] : 0;
        // Úvěrový účet kreditní karty v `currencies` není (není to účet plátce), firmu
        // proto nese hlavička výpisu. Jen nákupy (odchozí) — příchozí pohyb na kreditce
        // je splátka nebo vratka, úhradou vydané faktury být nemůže.
        if ($supplierId === 0 && $supplierIds === [] && $isOutgoing && !empty($row['statement_supplier_id'])) {
            $supplierId = $this->creditCardStatementSupplier(
                (int) $row['statement_supplier_id'],
                (string) ($row['recipient_account'] ?? ''),
            );
        }
        return $supplierId;
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function doMatchCurrent(int $transactionId, bool $allowAmountDateFallback, array $row, int $supplierId): array
    {
        $pdo = $this->db->pdo();
        $storedStatus = (string) ($row['match_status'] ?? 'unmatched');
        if (in_array($storedStatus, ['auto_exact', 'manual', 'ignored'], true)) {
            $repaired = $storedStatus === 'auto_exact' && ($this->paymentRepair?->repair($transactionId) ?? false);
            if ($repaired) {
                $this->logPaymentMatch('invoice', (int) $row['matched_invoice_id'], null, $storedStatus,
                    (float) $row['amount'], (string) ($row['variable_symbol'] ?? ''), $transactionId);
            }
            return $this->recordedResult($transactionId, $row, $repaired);
        }
        // Úhradu z avíza převzal oficiální výpis. Automat ho znovu nepáruje (rematch
        // avízového výpisu by založil druhou úhradu); ruční spárování zůstává možné.
        if (BankNoticeLifecycle::isSuperseded($pdo, $transactionId)) {
            return ['status' => $storedStatus, 'reason' => 'notice_superseded', 'already_recorded' => true];
        }
        if (($taken = $this->takenElsewhereReason($pdo, $transactionId)) !== null) {
            return ['status' => 'unmatched', 'reason' => $taken];
        }
        // Pohyb, který už spotřebovala mzdová platba, není volný — druhé
        // přiřazení k faktuře by tutéž korunu použilo dvakrát. Důvod
        // `payroll_settled` záměrně NENÍ v MatchSuggestionService::ALLOWED_REASONS,
        // takže se ani nenavrhne ke schválení.
        if ($this->payrollEvidence?->isUsedByPayrollSafely($transactionId) === true) {
            return ['status' => 'unmatched', 'reason' => 'payroll_settled'];
        }
        $vs = $row['variable_symbol'];
        $amount = (float) $row['amount'];
        // VS může chybět (karetní platby) — řeší se per-směr níže: odchozí přes fuzzy
        // (částka + podobný název), příchozí stále vyžadují VS.
        // Currency guard: tx currency (preferováno) → statement currency
        // (fallback) → null (backward compat — staré výpisy bez měny matchují
        // jakoukoli fakturu, jak to dělaly před fixem v4.1.0).
        $txCurrency = is_string($row['currency'] ?? null) && $row['currency'] !== ''
            ? (string) $row['currency']
            : (is_string($row['statement_currency'] ?? null) && $row['statement_currency'] !== ''
                ? (string) $row['statement_currency']
                : null);
        // Outgoing (amount < 0) → match na purchase_invoice (přijatou) — fáze 3.
        // Incoming (amount > 0) → match na invoice (vydanou) — existing flow.
        $isOutgoing = $amount < 0;
        $exactTolerance = isset($row['match_tolerance']) && $row['match_tolerance'] !== null
            ? max(0.0, (float) $row['match_tolerance'])
            : null;

        // Převod mezi vlastními účty se zrcadlovým protipohybem je jistý i bez VS; jinak
        // by odchozí noha bez VS šla do párování podle částky a data na přijatou fakturu.
        if ($this->ownTransfers?->pairIfCertain($supplierId, $transactionId) !== null) {
            return ['status' => 'unmatched', 'reason' => 'own_transfer_matched'];
        }

        // Pravidlo účtování s předností (faktoring, inkasní agentura, leasing s VS naší
        // faktury): pohyb se s doklady automaticky nepáruje a zaúčtuje ho pravidlo. Důvod
        // není mezi důvody návrhů párování ani automatiky ostatních položek.
        if ($this->rulePrecedence?->skipsDocumentMatching($supplierId, $row) === true) {
            return ['status' => 'unmatched', 'reason' => \MyInvoice\Service\Accounting\Bank\DocumentMatchingRulePrecedence::REASON];
        }

        // ── Outgoing → purchase_invoice (přijaté faktury) ────────────────
        if ($isOutgoing) {
            $invoiceVs = $vs && !\MyInvoice\Service\Bank\Card\CardNumberMask::isFioCardSymbol($row);
            $endToEndReference = (string) ($row['end_to_end_reference'] ?? '');
            if (!$vs && $endToEndReference !== '' && ($row['card_last4'] ?? null) === null) {
                return $this->matchPurchaseByEndToEnd(
                    $pdo, $supplierId, $endToEndReference, abs($amount), (string) $row['posted_at'], $transactionId, $txCurrency,
                );
            }
            // Vrácení peněz odběrateli k dokladu k vyplacení (dobropis, záporná faktura): 311/221.
            if ($invoiceVs) {
                $refund = $this->matchIssuedCreditRefund(
                    $pdo,
                    $supplierId,
                    (string) $vs,
                    abs($amount),
                    (string) $row['posted_at'],
                    $transactionId,
                    $txCurrency,
                );
                if (($refund['status'] ?? 'unmatched') !== 'unmatched') {
                    return $refund;
                }
            }
            // 1) přesný match dle VS dodavatele (vendor_invoice_number / varsymbol)
            if ($invoiceVs) {
                $res = $this->matchPurchase($pdo, $supplierId, (string) $vs, abs($amount), (string) $row['posted_at'], $transactionId, $txCurrency);
                if (($res['status'] ?? 'unmatched') !== 'unmatched' || !empty($res['requires_review'])) {
                    return $res;
                }
            }
            // 2) pohyb kartou → doklad téže karty (koncovka + částka + datum). Koncovka je
            //    silný signál: doklad JINÉ karty se nespáruje ani v dalších krocích.
            $cardLast4 = isset($row['card_last4']) && \MyInvoice\Service\Bank\Card\CardNumberMask::isValidLast4((string) $row['card_last4'])
                ? (string) $row['card_last4']
                : null;
            $original = self::originalAmount($row);
            if ($cardLast4 !== null) {
                $card = $this->matchPurchaseByCard(
                    $pdo,
                    $supplierId,
                    $cardLast4,
                    abs($amount),
                    (string) $row['posted_at'],
                    $transactionId,
                    $txCurrency,
                    \MyInvoice\Service\Bank\Card\CardPaymentCandidates::merchantNames($row['counterparty_name'] ?? null, $row['description'] ?? null),
                    $original,
                    \MyInvoice\Service\Bank\Card\CardMerchantMap::key($row['counterparty_name'] ?? null, $row['description'] ?? null),
                );
                if (($card['status'] ?? 'unmatched') !== 'unmatched' || !empty($card['requires_review'])) {
                    return $card;
                }
            }
            // 3) karetní platby (bez VS) / VS bez shody → fuzzy dle částky + podobného
            //    názvu protistrany (u karet je název obchodníka odlišný od jména dodavatele).
            $res = $this->matchPurchaseFuzzy($pdo, $supplierId, abs($amount), (string) ($row['counterparty_name'] ?? ''), (string) $row['posted_at'], $transactionId, $txCurrency, $cardLast4, $row['description'] ?? null, $original);
            $fuzzyReview = !empty($res['requires_review']) ? $res : null;
            if (($res['status'] ?? 'unmatched') !== 'unmatched'
                || ($fuzzyReview !== null && (!$allowAmountDateFallback || !empty($vs)))) {
                return $res;
            }
            if (!$allowAmountDateFallback || !empty($vs)) {
                return $res;
            }
            $fallback = $this->matchPurchaseByAmountDate(
                $pdo,
                $supplierId,
                abs($amount),
                (string) $row['posted_at'],
                $transactionId,
                $txCurrency,
                (int) $row['statement_id'],
                (string) ($row['counterparty_name'] ?? ''),
                $cardLast4,
            );
            if (($fallback['status'] ?? 'unmatched') !== 'unmatched' || !empty($fallback['requires_review'])) {
                return $fallback;
            }
            return $fuzzyReview ?? $fallback;
        }

        // Příchozí platby stále vyžadují VS (vystavené faktury se párují na náš VS).
        if (!$vs) {
            return ['status' => 'unmatched', 'reason' => 'no_vs'];
        }

        // Refundace přijatého dobropisu od dodavatele: 221/321.
        $purchaseRefund = $this->matchPurchaseCreditRefund(
            $pdo,
            $supplierId,
            (string) $vs,
            $amount,
            (string) $row['posted_at'],
            $transactionId,
            $txCurrency,
        );
        if (($purchaseRefund['status'] ?? 'unmatched') !== 'unmatched') {
            return $purchaseRefund;
        }

        // ── Incoming → invoice (vystavené faktury) — existing flow ─────────
        // Najdi fakturu s VS = transakce.VS, supplier scope, status in (issued, sent, reminded, paid),
        // amount_to_pay sedí. 'paid' je v setu, aby se transakce navázala i na fakturu už označenou
        // za zaplacenou ručně (ať ve výpisu nevisí unmatched). Status/paid_at v tom případě
        // ponecháme — netouchujeme stav, který uživatel nastavil ručně.
        // Proformu povolujeme — zaplacená proforma se označí paid a navíc vytvoří DRAFT finální faktury.
        // Currency-aware match: fakturu hledáme jen dle VS (ne dle měny), částku pak
        // porovnáváme v měně transakce — u cizoměnové faktury placené z CZK účtu přes
        // kurz faktury (viz expectedMatch). Nebezpečný případ (EUR výpis × CZK faktura
        // stejného VS+amount) expectedMatch vrátí null → zůstane unmatched.
        // VS match: 1) přesná shoda (rychlá cesta pro čistě číselné VS), 2) numerická
        // shoda po normalizaci — `invoices.varsymbol` slouží i jako číslo dokladu, takže
        // může nést pomlčku/lomítko (např. „2026-00001"), zatímco banka pošle jen číslice
        // („202600001"). CAST(REGEXP_REPLACE(...) AS UNSIGNED) zrcadlí
        // VariableSymbolNormalizer::forMatching (číslice bez vodicích nul). REGEXP '[1-9]'
        // vyřadí prázdné / samé-nuly varsymboly (CAST '' → 0), aby nevznikla planá shoda.
        //
        // Samostatný platební VS (#249, `payment_variable_symbol`, jen číslice) se hledá
        // vedle čísla dokladu. Na rozdíl od čísla dokladu NENÍ unikátní — pravidelná
        // fakturace mívá jeden VS pro všechny doklady — proto víc shod rozhodne až částka
        // (resolveSharedPaymentVs) a limit kandidátů je vyšší.
        $vsKey = VariableSymbolNormalizer::matchKey((string) $vs);
        $paymentVsMatch = $this->vsKeyMatches('invoices', 'i', 'payment_variable_symbol');
        [$candidateSql, $candidateParams] = $this->vsCandidates('invoices', 'i', (string) $vs, $supplierId, ['varsymbol'], ['varsymbol', 'payment_variable_symbol']);
        $sql = "SELECT i.id, i.varsymbol, i.amount_to_pay, i.paid_total, i.exchange_rate, i.import_amount_to_pay_czk,
                       i.status, i.invoice_type, i.parent_invoice_id, i.calendar_id, i.due_date, cur.code AS currency,
                       CASE WHEN i.varsymbol = ? OR i.payment_variable_symbol = ? THEN 2 ELSE 1 END AS vs_match_rank,
                       {$paymentVsMatch} AS payment_vs_match
                  FROM invoices i
                  JOIN currencies cur ON cur.id = i.currency_id
                 WHERE i.supplier_id = ?
                   AND {$candidateSql}
                   AND i.status IN ('issued', 'sent', 'reminded', 'paid')
                   AND i.invoice_type IN ('invoice', 'proforma')
                   AND " . InvoiceOtherItemPayments::notLinkedSql('i') . "
                 ORDER BY vs_match_rank DESC, i.id LIMIT 100";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$vs, $vs, $vsKey, $supplierId, ...$candidateParams]);
        $matches = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        // Pořadí je podstatné: pár „proforma + její finál" se zúží DŘÍV, než se sáhne po
        // doslovné shodě — jinak by přednost dostal finál („2408001") před proformou
        // („Z2408001") a přesměrování platby proforma→finál by se nikdy nespustilo.
        $matches = $this->preferExactVsMatches($this->collapseProformaFinalPair($matches, $supplierId));
        if (count($matches) > 1) {
            $matches = $this->resolveSharedPaymentVs($matches, $amount, $txCurrency, $exactTolerance);
            if (count($matches) !== 1) {
                return ['status' => 'unmatched', 'reason' => 'ambiguous_vs', 'tx_currency' => $txCurrency];
            }
        }
        $inv = $matches[0] ?? null;
        if ($inv === null) {
            return ['status' => 'unmatched', 'reason' => 'no_invoice_with_vs', 'tx_currency' => $txCurrency];
        }

        // Pár proforma + její vlastní finál NENÍ nejednoznačnost — je to očekávaný stav:
        // proforma nese číslo dokladu s prefixem („Z2408001"), finál z ní vzniklý číslo bez
        // prefixu („2408001"), a normalizace VS na číslice je oba srovná na tutéž hodnotu.
        // Kolizi vyřeš zúžením na proformu; o tom, kam platbu nakonec navázat, rozhodne
        // níže logika přesměrování proforma→finál (ta případ zná a řeší ho správně).
        // Bez tohoto zúžení by shoda skončila na `ambiguous_vs` a přesměrování by se
        // nikdy nespustilo → uhrazené zálohy se nepárují a účet 324 zůstane bez inkasa.

        // Spárovaná proforma (existuje nestornovaný finál): pohledávku nese FINÁL —
        // doplatek poslaný pod VS proformy se přesměruje na něj. Platba na proformě
        // by visela mimo dluh (receivable guard proformy s finálem vylučuje) a navíc
        // by spustila daňový doklad k platbě, který už finál nikdy neodečte (§ 37a).
        if (($inv['invoice_type'] ?? '') === 'proforma') {
            $proformaPaid = ($inv['status'] === 'paid');
            // Finál = vazba dokladu i faktura čerpající zálohu odpočtovým řádkem (víc záloh).
            $finRow = AdvanceDrawLinks::firstFinalOf($pdo, $supplierId, (int) $inv['id'], ['issued', 'sent', 'reminded', 'paid']);
            if ($finRow) {
                // Přesměruj na finál JEN když je co vybrat — finál nese otevřenou pohledávku
                // NEBO proforma sama ještě není uhrazená (finál je doklad k úhradě). Když je
                // ale proforma i finál plně vyrovnané, platba už jen potvrzuje uhrazenou
                // zálohu a navážeme ji na PROFORMU: finál z uhrazené proformy má
                // amount_to_pay=0 i paid_total=0 (pohledávku i platbu drží proforma), takže
                // přesměrování by porovnávalo platbu proti nule a uhrazená záloha by se
                // nikdy nespárovala (issue: „zálohové faktury se nepárují").
                $finRemaining = round((float) $finRow['amount_to_pay'] - (float) ($finRow['paid_total'] ?? 0), 2);
                $finSettled = ($finRow['status'] === 'paid') || $finRemaining <= 0.005;
                if (!($proformaPaid && $finSettled)) {
                    $inv = $finRow;
                }
            }
        }

        // Zrcadlo přijaté strany ({@see AdvanceFinalMatchGuard}): platba, která odpovídá
        // neuhrazené proformě a ne zbytku vyúčtovací faktury, patří na PROFORMU — i když
        // VS (nebo přesměrování výš) míří na vyúčtovací fakturu.
        // Faktura čerpající víc záloh vazbu dokladu nemá: zálohu, na kterou platba patří, určí strážce.
        if (($inv['invoice_type'] ?? '') === 'invoice'
            && (!empty($inv['parent_invoice_id']) || AdvanceDrawLinks::drawingByLines($pdo, [(int) $inv['id']]) !== [])
            && ($advanceViolation = $this->advanceGuard()->issuedViolation($supplierId, (int) $inv['id'], $amount)) !== null) {
            $proforma = $pdo->prepare(
                "SELECT i.id, i.varsymbol, i.amount_to_pay, i.paid_total, i.exchange_rate, i.import_amount_to_pay_czk, i.status, i.invoice_type,
                        i.parent_invoice_id, cur.code AS currency
                   FROM invoices i
                   JOIN currencies cur ON cur.id = i.currency_id
                  WHERE i.id = ? AND i.supplier_id = ? AND i.invoice_type = 'proforma'"
            );
            $proforma->execute([$advanceViolation['advance_id'], $supplierId]);
            $proformaRow = $proforma->fetch(PDO::FETCH_ASSOC);
            if ($proformaRow !== false) {
                $inv = $proformaRow;
            }
        }

        // Idempotence (#89): transakce už jednou založila platbu (rematch bere i
        // auto_partial) — nic znovu nevytvářet, jen reportovat stávající stav.
        if ($this->payments !== null) {
            $dup = $pdo->prepare('SELECT invoice_id FROM invoice_payments WHERE bank_transaction_id = ?');
            $dup->execute([$transactionId]);
            $dupInvoiceId = $dup->fetchColumn();
            if ($dupInvoiceId !== false) {
                return [
                    'status'           => (string) ($row['match_status'] ?? 'auto_partial') ?: 'auto_partial',
                    'invoice_id'       => (int) $dupInvoiceId,
                    'already_recorded' => true,
                ];
            }
        }

        // Porovnáváme proti ZBÝVAJÍCÍ částce (amount_to_pay - paid_total) — dřívější
        // částečné úhrady (jiné transakce, ruční záznamy) match nesmí rozbít (#89).
        $alreadyPaid = ($inv['status'] === 'paid');
        if (!$alreadyPaid && (float) ($inv['paid_total'] ?? 0) > 0
            && ImportedPaidInvoicePayment::hasUnlinkedPartialOn($pdo, (int) $inv['id'], (string) $row['posted_at'])) {
            return ['status' => 'unmatched', 'reason' => 'idoklad_partial_verify', 'tx_currency' => $txCurrency];
        }
        $remaining = round((float) $inv['amount_to_pay'] - (float) ($inv['paid_total'] ?? 0), 2);
        // Už zaplacená faktura má remaining = 0 (paid_total pokrývá celou částku), takže
        // porovnání plné bankovní platby proti 0 by vždy selhalo a paid faktura by ve
        // výpisu visela jako unmatched — přesně tohle uživatel reportoval. Chceme ji ale
        // jen NAVÁZAT (status/paid_at zůstane), proto porovnáváme proti CELKOVÉ částce
        // faktury (amount_to_pay; fallback paid_total, kdyby header byl 0). U nezaplacených
        // zůstává porovnání proti zbývajícímu dluhu beze změny.
        // Část vyrovnaná jinak než bankou (zápočet dobropisu, zápočet proti účtu, pokladna)
        // bankou nepřijde: zaplacenou fakturu potvrzuje pohyb na zbytek po ní.
        $settledElsewhere = $alreadyPaid ? $this->settledOutsideBank($pdo, (int) $inv['id']) : 0.0;
        $compareBase = $alreadyPaid
            ? round(max((float) $inv['amount_to_pay'], (float) ($inv['paid_total'] ?? 0)) - $settledElsewhere, 2)
            : $remaining;
        $rate = IssuedCzkAmounts::settlementRate($inv);
        $m = $this->expectedMatch($compareBase, (string) $inv['currency'], $rate, $txCurrency, $exactTolerance);
        if ($m === null) {
            return ['status' => 'unmatched', 'reason' => 'currency_mismatch',
                    'tx_currency' => $txCurrency, 'invoice_currency' => $inv['currency']];
        }
        // Odběratel zaplatil původní částku i přes zápočet dobropisu → plná úhrada.
        // Zápočet zruší až evidence platby (InvoicePaymentService::recordPayment).
        if (!$alreadyPaid && $amount - $m['expected'] > $m['exact']) {
            $offsetTotal = $this->creditNoteOffsetTotal($pdo, (int) $inv['id']);
            if ($offsetTotal > 0) {
                $full = $this->expectedMatch(round($remaining + $offsetTotal, 2), (string) $inv['currency'], $rate, $txCurrency, $exactTolerance);
                if ($full !== null && abs($amount - $full['expected']) <= $full['exact']) {
                    $m = $full;
                    $remaining = round($remaining + $offsetTotal, 2);
                }
            }
        }

        $diff = abs($amount - $m['expected']);
        // Exact = doplacení v toleranci; drobný přeplatek do partial tier (≤ 1 Kč)
        // bereme taky jako úhradu. Ve stejné měně evidujeme skutečnou částku;
        // cross-currency exact vypořádá celý zbytek v měně faktury.
        $isExact = $diff <= $m['exact']
            || (!$alreadyPaid && $amount > $m['expected'] && $diff <= $m['partial']);
        if ($isExact) {
            // Exact match — pokud faktura ještě není paid, zaevidovat platbu (service
            // překlopí status + paid_at) a u proformy vyrobit final draft.
            // Pro již ručně paid fakturu jen navážeme transakci (status/paid_at netknuté).
            $this->begin($pdo);
            try {
                if (!$this->claimTransaction($pdo, $transactionId)) {
                    $this->rollBack($pdo);
                    return ['status' => 'unmatched', 'reason' => 'transaction_not_free'];
                }
                $recorded = null;
                if (!$alreadyPaid) {
                    if ($this->payments !== null) {
                        $paymentAmount = $this->txAmountInInvoiceCurrency(
                            $amount,
                            $inv,
                            $txCurrency,
                            $remaining,
                            settleRemaining: true,
                        );
                        // Drobný přeplatek ořízne na zbývající dluh až recordPayment() —
                        // jediné pravidlo pro automatické i ruční párování.
                        $recorded = $this->payments->recordPayment(
                            (int) $inv['id'],
                            $paymentAmount,
                            (string) $row['posted_at'],
                            [
                                'source'              => 'bank',
                                'bank_transaction_id' => $transactionId,
                                'variable_symbol'     => (string) $vs,
                                'bank_reference'      => isset($row['bank_ref']) ? (string) $row['bank_ref'] : null,
                            ],
                        );
                    } else {
                        // Legacy fallback (izolované konstrukce bez payment service).
                        $update = $pdo->prepare(
                            "UPDATE invoices SET status = 'paid', paid_at = ? WHERE id = ? AND status IN ('issued', 'sent', 'reminded')"
                        );
                        $update->execute([$row['posted_at'], $inv['id']]);
                        if ($update->rowCount() === 1) {
                            InvoiceWebhookEvents::publish($pdo, (int) $inv['id'], InvoiceWebhookEvents::PAID, InvoiceWebhookEvents::PAYMENT);
                        }
                    }
                }
                $pdo->prepare(
                    "UPDATE bank_transactions
                        SET matched_invoice_id = ?, match_status = 'auto_exact', matched_at = NOW()
                      WHERE id = ?"
                )->execute([$inv['id'], $transactionId]);

                $finalDraftId = $recorded['final_draft_id'] ?? null;
                $taxDocId = $recorded['tax_document_id'] ?? null;
                if (!$alreadyPaid && $this->payments === null) {
                    $followUp = ProformaPaymentDocuments::afterPayment(
                        $this->finalCreator,
                        $this->taxDocCreator,
                        (int) $inv['id'],
                        isset($inv['invoice_type']) ? (string) $inv['invoice_type'] : null,
                        true,
                        null,
                        0,
                        (string) $row['posted_at'],
                        $pdo,
                    );
                    $finalDraftId = $followUp['final_draft_id'];
                    $taxDocId = $followUp['tax_document_id'];
                }
                $this->commit($pdo);
            } catch (\Throwable $e) {
                $this->rollBackIfOpen($pdo, $e);
                throw $e;
            }

            $this->clientBankAccounts?->captureForInvoiceTransaction((int) $inv['id'], $transactionId);

            // Intent patří ke stejné platbě; PDF a SMTP smí běžet až po outermost commit.
            if (!$alreadyPaid) {
                $this->paymentThanks?->sendForInvoice((int) $inv['id'], 'bank_match', null, null, null, requireUnsent: true);
            }

            $this->logPaymentMatch('invoice', (int) $inv['id'], null, 'auto_exact', $amount, (string) $vs, $transactionId, $alreadyPaid);

            $result = ['status' => 'auto_exact', 'invoice_id' => (int) $inv['id'], 'varsymbol' => $vs];
            if ($finalDraftId !== null) {
                $result['final_draft_id'] = $finalDraftId;
            }
            if ($taxDocId !== null) {
                $result['tax_document_id'] = $taxDocId;
            }
            if ($alreadyPaid) {
                $result['already_paid'] = true;
            }
            return $result;
        }

        // Podplatba (částečná úhrada, #89): VS sedí, částka je menší než zbývající.
        // Zaeviduj platbu (faktura zůstává pohledávkou se sníženým zůstatkem) a u
        // proformy vystav DRAFT daňového dokladu k přijaté platbě (plátce DPH, ne-RC).
        if (!$alreadyPaid && $this->payments !== null && $amount < $m['expected'] - $m['exact']) {
            $this->begin($pdo);
            try {
                if (!$this->claimTransaction($pdo, $transactionId)) {
                    $this->rollBack($pdo);
                    return ['status' => 'unmatched', 'reason' => 'transaction_not_free'];
                }
                $recorded = $this->payments->recordPayment(
                    (int) $inv['id'],
                    $this->txAmountInInvoiceCurrency($amount, $inv, $txCurrency, 0.0),
                    (string) $row['posted_at'],
                    [
                        'source'              => 'bank',
                        'bank_transaction_id' => $transactionId,
                        'variable_symbol'     => (string) $vs,
                        'bank_reference'      => isset($row['bank_ref']) ? (string) $row['bank_ref'] : null,
                    ],
                );
                $pdo->prepare(
                    "UPDATE bank_transactions
                        SET matched_invoice_id = ?, match_status = 'auto_partial', matched_at = NOW()
                      WHERE id = ?"
                )->execute([$inv['id'], $transactionId]);

                $taxDocId = $recorded['tax_document_id'];
                $this->commit($pdo);
            } catch (\Throwable $e) {
                $this->rollBackIfOpen($pdo, $e);
                throw $e;
            }
            $this->clientBankAccounts?->captureForInvoiceTransaction((int) $inv['id'], $transactionId);
            $this->logPaymentMatch('invoice', (int) $inv['id'], null, 'auto_partial', $amount, (string) $vs, $transactionId);

            $result = [
                'status'          => 'auto_partial',
                'invoice_id'      => (int) $inv['id'],
                'partial_payment' => true,
                'remaining'       => $recorded['remaining'],
                'diff'            => $diff,
            ];
            if ($taxDocId !== null) {
                $result['tax_document_id'] = $taxDocId;
            }
            return $result;
        }

        if ($diff <= $m['partial']) {
            // Partial match (legacy fallback / již paid faktura) — flag, ale nepaint paid.
            $this->begin($pdo);
            try {
                if (!$this->claimTransaction($pdo, $transactionId)) {
                    $this->rollBack($pdo);
                    return ['status' => 'unmatched', 'reason' => 'transaction_not_free'];
                }
                $pdo->prepare(
                    "UPDATE bank_transactions
                        SET matched_invoice_id = ?, match_status = 'auto_partial', matched_at = NOW()
                      WHERE id = ?"
                )->execute([$inv['id'], $transactionId]);
                $this->commit($pdo);
            } catch (\Throwable $e) {
                $this->rollBackIfOpen($pdo, $e);
                throw $e;
            }
            $this->clientBankAccounts?->captureForInvoiceTransaction((int) $inv['id'], $transactionId);
            return ['status' => 'auto_partial', 'invoice_id' => (int) $inv['id'], 'diff' => $diff];
        }

        return ['status' => 'unmatched', 'reason' => 'amount_mismatch', 'expected' => $m['expected'], 'got' => $amount];
    }

    /**
     * Částka transakce vyjádřená v měně faktury (pro záznam do invoice_payments).
     * Stejná/neznámá měna → přímo. U přijaté úplné FX úhrady ukládáme
     * celý zbytek v měně faktury; skutečná CZK částka zůstává na bankovní transakci.
     * Částečná CZK platba se nadále přepočítá kurzem faktury. Jiná nepřevoditelná
     * kombinace měn použije $fallback.
     */
    /** Součet úhrad faktury, které bankovní pohyb nepotvrzuje (viz InvoicePaymentService::bankSettleableSql). */
    private function settledOutsideBank(\PDO $pdo, int $invoiceId): float
    {
        $stmt = $pdo->prepare(
            'SELECT COALESCE(SUM(p.amount), 0) FROM invoice_payments p
              WHERE p.invoice_id = ? AND NOT ' . InvoicePaymentService::bankSettleableSql('p')
        );
        $stmt->execute([$invoiceId]);
        return round((float) $stmt->fetchColumn(), 2);
    }

    private function creditNoteOffsetTotal(\PDO $pdo, int $invoiceId): float
    {
        $stmt = $pdo->prepare(
            "SELECT COALESCE(SUM(amount), 0) FROM invoice_payments WHERE invoice_id = ? AND source = 'credit_note'"
        );
        $stmt->execute([$invoiceId]);
        return round((float) $stmt->fetchColumn(), 2);
    }

    private function txAmountInInvoiceCurrency(
        float $txAmount,
        array $inv,
        ?string $txCurrency,
        float $fallback,
        bool $settleRemaining = false,
    ): float
    {
        return FxPaymentSettlement::amountInInvoiceCurrency(
            $txAmount,
            (string) $inv['currency'],
            IssuedCzkAmounts::settlementRate($inv),
            $txCurrency,
            $fallback,
            $settleRemaining,
        );
    }

    /**
     * Match outgoing transakce na přijatou fakturu.
     * bank_transactions.matched_invoice_id slouží jen pro vystavené faktury,
     * pro přijaté používáme payment_matches table (N:N model).
     */
    /**
     * Podmínka „doklad nese VS pohybu" a její parametry: doslovná shoda v `$exactColumns`
     * nebo shoda číslic bez vodicích nul v `$keyColumns`.
     *
     * Číslice se porovnávají přes indexované sloupce `*_match_key` (migrace 2010); výraz
     * nad REGEXP_REPLACE index nepoužije a procházel by všechny doklady firmy na každý
     * pohyb. Nese-li VS nenulovou číslici, doslovná shoda z klíče plyne vždy (týž řetězec
     * má tytéž číslice), takže stačí sjednocení dotazů podle klíče. Bez nenulové číslice
     * klíčem nic neprojde a zbývá doslovná shoda. Bez sloupců klíče (SQLite v jednotkových
     * testech) se použije původní výraz se stejným výsledkem.
     *
     * @param list<string> $exactColumns
     * @param list<string> $keyColumns
     * @return array{0: string, 1: list<int|string>}
     */
    private function vsCandidates(string $table, string $alias, string $vs, int $supplierId, array $exactColumns, array $keyColumns): array
    {
        $key = VariableSymbolNormalizer::matchKey($vs);
        $exact = [];
        $exactParams = [];
        foreach ($exactColumns as $column) {
            $exact[] = "{$alias}.{$column} = ?";
            $exactParams[] = $vs;
        }
        if (!$this->hasVsMatchKeys($table, $keyColumns)) {
            $branches = $exact;
            $params = $exactParams;
            foreach ($keyColumns as $column) {
                $branches[] = $this->vsKeyMatches($table, $alias, $column);
                $params[] = $key;
            }
            return ['(' . implode(' OR ', $branches) . ')', $params];
        }
        if ($key === '') {
            return ['(' . implode(' OR ', $exact) . ')', $exactParams];
        }
        $selects = [];
        $params = [];
        foreach ($keyColumns as $column) {
            $selects[] = "SELECT id FROM {$table} WHERE supplier_id = ? AND {$column}_match_key = ?";
            array_push($params, $supplierId, $key);
        }
        // Odvozená tabulka kolem UNION: bez ní MariaDB vyhodnotí IN jako závislý poddotaz
        // nad každým dokladem firmy a index klíče se tím zase obejde.
        return ["{$alias}.id IN (SELECT vs_hit.id FROM (" . implode(' UNION ', $selects) . ') vs_hit)', $params];
    }

    /** Výraz „číslice sloupce bez vodicích nul = ?" (parametr {@see VariableSymbolNormalizer::matchKey()}). */
    private function vsKeyMatches(string $table, string $alias, string $column): string
    {
        if ($this->db->hasColumn($table, $column . '_match_key')) {
            return "({$alias}.{$column}_match_key = ?)";
        }
        return "({$alias}.{$column} REGEXP '[1-9]'"
            . " AND CAST(REGEXP_REPLACE({$alias}.{$column}, '[^0-9]', '') AS UNSIGNED) = CAST(? AS UNSIGNED))";
    }

    /** @param list<string> $columns */
    private function hasVsMatchKeys(string $table, array $columns): bool
    {
        foreach ($columns as $column) {
            if (!$this->db->hasColumn($table, $column . '_match_key')) {
                return false;
            }
        }
        return true;
    }

    private function matchPurchase(\PDO $pdo, int $supplierId, string $vs, float $absAmount, string $postedAt, int $transactionId, ?string $txCurrency = null): array
    {
        // 'paid' v setu: dovolíme navázat transakci i na ručně zaplacenou přijatou fakturu
        // (ať ve výpisu nevisí). Status/paid_at v tom případě nepřepisujeme.
        // Currency guard viz match() — bez něj by EUR výdaj napároval CZK přijatou.
        //
        // Platební VS může být jiný než číslo dokladu. Zachováváme i hledání
        // podle interního a dodavatelského čísla, včetně numerické normalizace.
        $purchaseVsColumns = ['payment_variable_symbol', 'varsymbol', 'vendor_invoice_number'];
        [$candidateSql, $candidateParams] = $this->vsCandidates('purchase_invoices', 'pi', $vs, $supplierId, $purchaseVsColumns, $purchaseVsColumns);
        // Vlastní alokace pohybu (z dřívějšího auto_partial) se vynechá přímo ve výrazu:
        // součet je v měně dokladu, takže odečíst syrovou částku párování by u korunové
        // úhrady cizoměnové faktury míchalo dvě měny.
        $settled = PurchaseSettledExpr::settled('pi', excludeBankTransactionId: $transactionId);
        $sql = "SELECT pi.id, pi.varsymbol, pi.vendor_invoice_number,
                       COALESCE(pi.amount_to_pay, pi.total_with_vat, 0) + COALESCE(pi.rounding, 0) AS amount_to_pay,
                       ({$settled}) AS settled_amount,
                       pi.exchange_rate, pi.status, cur.code AS currency,
                       CASE WHEN pi.payment_variable_symbol = ? OR pi.varsymbol = ? OR pi.vendor_invoice_number = ? THEN 2 ELSE 1 END AS vs_match_rank
                  FROM purchase_invoices pi
             LEFT JOIN currencies cur ON cur.id = pi.currency_id
                 WHERE pi.supplier_id = ?
                   AND {$candidateSql}
                   AND pi.status IN ('received', 'booked', 'paid')
                   -- DDKP (daňový doklad k platbě) není platební cíl: nemá závazek 321 ani
                   -- vlastní úhradu, peníze patří k zálohové faktuře (advance). Vyluč z párování.
                   AND pi.document_kind <> 'tax_document'
                 -- Doslovné shody první: LIMIT nesmí uříznout přesného kandidáta ve prospěch
                 -- těch, které trefila až normalizace na číslice (viz preferExactVsMatches).
                 ORDER BY vs_match_rank DESC, pi.id LIMIT 5";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$vs, $vs, $vs, $supplierId, ...$candidateParams]);
        $matches = $this->preferExactVsMatches($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
        if (count($matches) > 1) {
            return ['status' => 'unmatched', 'reason' => 'ambiguous_vs_purchase', 'tx_currency' => $txCurrency];
        }
        $pi = $matches[0] ?? null;
        if ($pi === null) {
            return ['status' => 'unmatched', 'reason' => 'no_purchase_with_vs', 'tx_currency' => $txCurrency];
        }
        // VS míří na konečnou fakturu, ale platba je záloha: nepárovat na fakturu, návrh
        // ({@see \MyInvoice\Service\Bank\Match\MatchSuggestionService}) nabídne zálohu.
        $advanceViolation = $this->advanceGuard()->purchaseViolation($supplierId, (int) $pi['id'], $absAmount);
        if ($advanceViolation !== null) {
            return [
                'status' => 'unmatched',
                'reason' => 'advance_payment_for_final',
                'requires_review' => true,
                'purchase_invoice_id' => (int) $pi['id'],
                'advance_purchase_invoice_id' => $advanceViolation['advance_id'],
            ];
        }

        $alreadyPaid = ($pi['status'] === 'paid');
        // Vlastní alokace pohybu (z dřívějšího auto_partial) není cizí úhrada — jinak by
        // opakované párování porovnávalo platbu sama se sebou a přesná shoda by ji zdvojila.
        // Vynechává ji už výraz výše (excludeBankTransactionId).
        $settledAmount = round((float) ($pi['settled_amount'] ?? 0.0), 2);
        $remaining = round((float) $pi['amount_to_pay'] - $settledAmount, 2);
        if (!$alreadyPaid && $remaining <= 0.005) {
            return [
                'status' => 'unmatched',
                'reason' => 'already_paid_verify',
                'requires_review' => true,
                'purchase_invoice_id' => (int) $pi['id'],
            ];
        }
        $compareAmount = $alreadyPaid ? (float) $pi['amount_to_pay'] : $remaining;
        $m = $this->expectedMatch($compareAmount, (string) ($pi['currency'] ?? self::LOCAL_CURRENCY), (float) ($pi['exchange_rate'] ?: 0), $txCurrency);
        if ($m === null) {
            return ['status' => 'unmatched', 'reason' => 'currency_mismatch_purchase',
                    'tx_currency' => $txCurrency, 'invoice_currency' => $pi['currency']];
        }

        $diff = abs($absAmount - $m['expected']);
        if ($diff <= $m['exact']) {
            // Uhrazená jen evidenčně (ručně „Označit jako uhrazené", žádná úhrada bankou,
            // pokladnou ani zápočtem): přesná shoda VS i částky je právě ta úhrada. Ke kontrole
            // jde až faktura, kterou už nějaká úhrada kryje — tam hrozí dvojí platba.
            if ($alreadyPaid && abs($settledAmount) >= 0.005) {
                return [
                    'status' => 'unmatched',
                    'reason' => 'already_paid_verify',
                    'requires_review' => true,
                    'purchase_invoice_id' => (int) $pi['id'],
                ];
            }
            return $this->recordExactPurchaseMatch(
                $pdo, $supplierId, (int) $pi['id'], $transactionId, $postedAt, $absAmount, $alreadyPaid, $vs,
            );
        }
        if ($diff <= $m['partial']) {
            // Partial: zaznam do payment_matches + status na tx, ať UI vidí link
            // (předtím tady byl jen `return` bez zápisu — transakce zůstávaly
            // unmatched, partial match se v UI nikdy nezobrazil).
            //
            // Na rozdíl od auto_exact větve výše tady rematch-guard „tx je už auto_exact,
            // takže do rematch setu nespadne" NEPLATÍ: partial nechává tx v auto_partial,
            // takže opakovaný rematch tutéž dvojici (tx, PF) potkává znovu a INSERT by
            // vyrobil druhý payment_matches řádek. Součet alokací by pak byl dvojnásobek
            // částky transakce a BankPostingService::buildOutgoingMatched by doklad odmítl
            // jako 'allocation_mismatch' — tj. haléřová platba by se nikdy nezaúčtovala.
            // Párování je (tx, PF) jedinečné → existující řádek jen aktualizujeme.
            $this->begin($pdo);
            try {
                if (!$this->claimTransaction($pdo, $transactionId)) {
                    $this->rollBack($pdo);
                    return ['status' => 'unmatched', 'reason' => 'transaction_not_free'];
                }
                PurchasePaymentMatchWriter::record($pdo, $supplierId, $transactionId, (int) $pi['id'], $absAmount, 'auto', 70);
                $pdo->prepare(
                    "UPDATE bank_transactions
                        SET match_status = 'auto_partial', matched_at = NOW()
                      WHERE id = ?"
                )->execute([$transactionId]);
                $this->commit($pdo);
            } catch (\Throwable $e) {
                $this->rollBackIfOpen($pdo, $e);
                throw $e;
            }
            $this->clientBankAccounts?->captureForPurchaseInvoiceTransaction((int) $pi['id'], $transactionId);
            $this->logPaymentMatch('purchase_invoice', (int) $pi['id'], $supplierId, 'auto_partial', $absAmount, (string) $vs, $transactionId);

            return [
                'status' => 'auto_partial',
                'purchase_invoice_id' => (int) $pi['id'],
                'diff' => $diff,
                'expected' => (float) $pi['amount_to_pay'],
                'got' => $absAmount,
            ];
        }
        return ['status' => 'unmatched', 'reason' => 'amount_mismatch_purchase', 'expected' => $m['expected'], 'got' => $absAmount];
    }

    private function matchPurchaseByEndToEnd(
        PDO $pdo, int $supplierId, string $reference, float $amount, string $postedAt, int $transactionId, ?string $currency,
    ): array {
        $matches = $currency === null ? [] : PurchaseEndToEndCandidates::find($pdo, $supplierId, $reference, $currency, $amount, lock: true);
        if (count($matches) !== 1) {
            return ['status' => 'unmatched', 'reason' => $matches === [] ? 'no_purchase_with_end_to_end' : 'ambiguous_end_to_end'];
        }
        $invoice = $matches[0];
        $invoiceId = (int) $invoice['id'];
        if (!PurchaseEndToEndCandidates::canAllocate($invoice, $postedAt)) {
            return ['status' => 'unmatched', 'reason' => 'already_paid_verify', 'requires_review' => true, 'purchase_invoice_id' => $invoiceId];
        }
        $previous = $pdo->prepare('SELECT 1 FROM payment_matches WHERE bank_transaction_id = ? LIMIT 1');
        $previous->execute([$transactionId]);
        if ($previous->fetchColumn() !== false) {
            return ['status' => 'unmatched', 'reason' => 'transaction_not_free'];
        }
        $advance = $this->advanceGuard()->purchaseViolation($supplierId, $invoiceId, $amount);
        if ($advance !== null) {
            return [
                'status' => 'unmatched', 'reason' => 'advance_payment_for_final', 'requires_review' => true,
                'purchase_invoice_id' => $invoiceId, 'advance_purchase_invoice_id' => $advance['advance_id'],
            ];
        }
        return $this->recordExactPurchaseMatch(
            $pdo, $supplierId, $invoiceId, $transactionId, $postedAt, $amount, $invoice['status'] === 'paid', '', $reference,
        );
    }

    private function recordExactPurchaseMatch(
        PDO $pdo, int $supplierId, int $invoiceId, int $transactionId, string $postedAt, float $amount, bool $alreadyPaid,
        string $vs, ?string $endToEndReference = null,
    ): array {
        $this->begin($pdo);
        try {
            if (!$this->claimTransaction($pdo, $transactionId)) {
                $this->rollBack($pdo);
                return ['status' => 'unmatched', 'reason' => 'transaction_not_free'];
            }
            if (!$alreadyPaid) {
                $pdo->prepare(
                    "UPDATE purchase_invoices SET status = 'paid', paid_at = ? WHERE id = ?"
                )->execute([$postedAt, $invoiceId]);
            }
            PurchasePaymentMatchWriter::record($pdo, $supplierId, $transactionId, $invoiceId, $amount, 'auto', 95);
            $pdo->prepare(
                "UPDATE bank_transactions SET match_status = 'auto_exact', matched_at = NOW() WHERE id = ?"
            )->execute([$transactionId]);
            $this->commit($pdo);
        } catch (\Throwable $e) {
            $this->rollBackIfOpen($pdo, $e);
            throw $e;
        }
        $this->clientBankAccounts?->captureForPurchaseInvoiceTransaction($invoiceId, $transactionId);
        $this->logPaymentMatch('purchase_invoice', $invoiceId, $supplierId, 'auto_exact', $amount, $vs, $transactionId, $alreadyPaid, $endToEndReference);
        return ['status' => 'auto_exact', 'purchase_invoice_id' => $invoiceId]
            + ($endToEndReference === null ? ['varsymbol' => $vs] : ['end_to_end_reference' => $endToEndReference]);
    }

    /**
     * Fuzzy párování ODCHOZÍ platby na přijatou fakturu — pro karetní platby (bez VS),
     * kde název protistrany ve výpisu (obchodník) bývá odlišný od jména dodavatele.
     * Pravidlo: shodná částka (v toleranci) + měna + status received/booked. Z těchto
     * kandidátů vybere ty s podobným názvem (sdílí významný token). Spáruje JEN když je
     * právě jeden takový — jinak je shoda nejednoznačná a necháme unmatched (radši ručně
     * než špatně). Confidence 60 + auto_partial = příznak ke kontrole.
     */
    /** @param array{amount: float, currency: string, tx_amount: float}|null $original */
    private function matchPurchaseFuzzy(\PDO $pdo, int $supplierId, float $absAmount, string $cpName, string $postedAt, int $transactionId, ?string $txCurrency, ?string $cardLast4 = null, ?string $description = null, ?array $original = null): array
    {
        $names = $cardLast4 !== null
            ? \MyInvoice\Service\Bank\Card\CardPaymentCandidates::merchantNames($cpName, $description)
            : [$cpName];
        // Měnu nefiltrujeme v SQL — částku porovnáváme přes expectedMatch (cizoměnová
        // faktura placená kartou z CZK účtu se přepočte kurzem faktury).
        $settled = PurchaseSettledExpr::settled('pi');
        $sql = "SELECT pi.id, COALESCE(pi.amount_to_pay, pi.total_with_vat, 0) + COALESCE(pi.rounding, 0) AS amount_to_pay,
                       ({$settled}) AS settled_amount, pi.card_last4,
                       pi.exchange_rate, c.company_name AS vendor_name, cur.code AS currency
                  FROM purchase_invoices pi
                  JOIN clients c ON c.id = pi.vendor_id
             LEFT JOIN currencies cur ON cur.id = pi.currency_id
                 WHERE pi.supplier_id = ?
                   AND pi.status IN ('received', 'booked')
                   AND pi.document_kind <> 'tax_document'"; // DDKP není platební cíl (viz matchPurchase)
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$supplierId]);

        $similar = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $remaining = round((float) $r['amount_to_pay'] - (float) ($r['settled_amount'] ?? 0.0), 2);
            if ($remaining <= 0.005) {
                continue;
            }
            if ($this->cardCandidates()->isOtherCard($supplierId, $cardLast4, $r['card_last4'] ?? null)) {
                continue; // doklad jiné karty firmy — koncovka přebíjí podobnost názvu
            }
            $m = $this->expectedMatch($remaining, (string) ($r['currency'] ?? self::LOCAL_CURRENCY), (float) ($r['exchange_rate'] ?: 0), $txCurrency, null, $cardLast4 !== null, $original);
            if ($m === null || abs($absAmount - $m['expected']) > $m['exact']) {
                continue; // částka (po přepočtu) musí sedět
            }
            foreach ($names as $name) {
                if ($this->nameSimilarity($name, (string) $r['vendor_name']) > 0.0) {
                    $similar[] = $r;
                    break;
                }
            }
        }
        if (count($similar) !== 1) {
            return ['status' => 'unmatched', 'reason' => empty($similar) ? 'no_fuzzy_match' : 'ambiguous_fuzzy_match'];
        }
        $pi = $similar[0];

        return [
            'status' => 'unmatched',
            'reason' => 'fuzzy_match_requires_review',
            'requires_review' => true,
            'purchase_invoice_id' => (int) $pi['id'],
            'fuzzy' => true,
        ];
    }

    /** Stavy pohybu, ze kterých ho automatické párování smí (znovu) spárovat — viz doMatch(). */
    private const FREE_STATUSES = ['unmatched', 'auto_partial'];

    /**
     * Zamkne pohyb a ověří, že ho mezitím nespároval jiný běh (souběžné párování,
     * ruční spárování). Volá se uvnitř transakce PŘED úhradou dokladu a zápisem do
     * payment_matches — podmíněný UPDATE pohybu na konci by souběh poznal až ve chvíli,
     * kdy už bylo párování vložené a doklad označený jako zaplacený.
     *
     * @param list<string> $free stavy, ze kterých smí tahle větev párovat
     */
    private function claimTransaction(\PDO $pdo, int $transactionId, array $free = self::FREE_STATUSES): bool
    {
        // SQLite (jednotkové testy) FOR UPDATE nezná; zápisy v transakci serializuje sám.
        $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $stmt = $pdo->prepare('SELECT match_status FROM bank_transactions WHERE id = ?' . $lock);
        $stmt->execute([$transactionId]);
        $status = $stmt->fetchColumn();
        return $status !== false && in_array((string) $status, $free, true)
            && $this->takenElsewhereReason($pdo, $transactionId) === null;
    }

    /**
     * Pohyb, který už spotřebovala jiná evidence: úhrada ostatní pohledávky či závazku,
     * nebo převod mezi vlastními účty. Na doklad se párovat nesmí, jinak by tatáž
     * koruna zaplatila dvě věci; převod mezi vlastními účty se shodným VS by se navíc
     * tvářil jako úhrada faktury. Podmínka nad aliasem `bt`, sdílená všemi dotazy
     * matcheru na volné pohyby.
     */
    private const TAKEN_ELSEWHERE_SQL =
        '(EXISTS (SELECT 1 FROM other_item_allocations oia WHERE oia.bank_transaction_id = bt.id)'
        . ' OR EXISTS (SELECT 1 FROM bank_transfer_matches btm'
        . ' WHERE btm.out_transaction_id = bt.id OR btm.in_transaction_id = bt.id))';

    /** Důvod, proč pohyb nejde párovat na doklad (viz TAKEN_ELSEWHERE_SQL), nebo null. */
    private function takenElsewhereReason(PDO $pdo, int $transactionId): ?string
    {
        $stmt = $pdo->prepare('SELECT 1 FROM other_item_allocations WHERE bank_transaction_id = ? LIMIT 1');
        $stmt->execute([$transactionId]);
        if ($stmt->fetchColumn() !== false) {
            return 'other_item_allocated';
        }
        $stmt = $pdo->prepare(
            'SELECT 1 FROM bank_transfer_matches WHERE out_transaction_id = ? OR in_transaction_id = ? LIMIT 1'
        );
        $stmt->execute([$transactionId, $transactionId]);
        if ($stmt->fetchColumn() !== false) {
            return 'own_transfer_matched';
        }
        // Členská úhrada nechává pohyb `unmatched` (vazba je jen v párování deníku), proto ji
        // matcher musí poznat sám, jinak by tutéž platbu podle VS použil ještě na fakturu.
        // SSOT podmínky je MembershipBankPaymentGuard::entryUsedSql (sdílí ji NonInvoiceBankTransactionScope).
        // Firmu volající neznají. Hledá se jen ve firmách s členskými předpisy (volné čtení indexu
        // předpisů), u každé po idx_je_supplier_source; instance bez členství tak nečte deník vůbec.
        // Platí pro příchozí úhrady i pro odchozí vratku spárovanou v členském okruhu; TAKEN_ELSEWHERE_SQL
        // členský okruh nezná, proto tato kontrola běží v takenElsewhereReason pro každý pohyb.
        // Jednotkové testy nad SQLite (viz claimTransaction) členský modul ani deník nemají.
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return null;
        }
        $stmt = $pdo->prepare(
            "SELECT STRAIGHT_JOIN 1 FROM (SELECT DISTINCT supplier_id FROM nonprofit_membership_charge_claims) ms
               JOIN journal_entries je FORCE INDEX(idx_je_supplier_source) ON je.supplier_id = ms.supplier_id AND je.source_type = 'bank'
                AND je.source_id = ? AND je.reversed_by IS NULL
              WHERE " . MembershipBankPaymentGuard::entryUsedSql('je') . ' LIMIT 1'
        );
        $stmt->execute([$transactionId]);
        return $stmt->fetchColumn() !== false ? 'membership_settled' : null;
    }

    private ?\MyInvoice\Service\Bank\Card\CardPaymentCandidates $cardCandidatesInstance = null;

    private function cardCandidates(): \MyInvoice\Service\Bank\Card\CardPaymentCandidates
    {
        return $this->cardCandidatesInstance ??= new \MyInvoice\Service\Bank\Card\CardPaymentCandidates($this->db);
    }

    private ?AdvanceFinalMatchGuard $advanceGuardInstance = null;

    /**
     * Automat nesmí platbu neuhrazené zálohy navrhnout ani spárovat s konečnou fakturou,
     * která zálohu vyúčtovává. Kandidát se vyřadí stejným pravidlem jako ruční párování.
     */
    private function isAdvancePaymentForFinal(int $supplierId, int $purchaseInvoiceId, float $absAmount): bool
    {
        return $this->advanceGuard()->purchaseViolation($supplierId, $purchaseInvoiceId, $absAmount) !== null;
    }

    private function advanceGuard(): AdvanceFinalMatchGuard
    {
        return $this->advanceGuardInstance ??= new AdvanceFinalMatchGuard($this->db);
    }

    /**
     * Pohyb kartou → přijatý doklad (účtenka, faktura) téže karty.
     *
     * Jediný doklad se STEJNOU koncovkou, sedící částkou a datem se spáruje
     * automaticky. Doklad placený kartou bez koncovky je jen návrh ke kontrole, a to
     * pouze tehdy, když si ho nemůže nárokovat pohyb jiné karty se stejnou částkou.
     * Doklad s koncovkou, kterou banka firmy nezná (platba telefonem), se páruje jen při
     * shodě obchodníka nebo naučeného čísla zařízení, jinak jde ke kontrole. Doklad jiné
     * karty firmy kandidátem není nikdy (viz CardPaymentCandidates).
     *
     * @param list<string> $merchantNames
     * @param array{amount: float, currency: string, tx_amount: float}|null $original
     */
    private function matchPurchaseByCard(\PDO $pdo, int $supplierId, string $last4, float $absAmount, string $postedAt, int $transactionId, ?string $txCurrency, array $merchantNames = [], ?array $original = null, ?string $merchantKey = null): array
    {
        $cards = $this->cardCandidates();
        $strong = [];
        $weak = [];
        foreach ($cards->openDocuments($supplierId, $last4, $postedAt) as $r) {
            $remaining = round((float) $r['amount_to_pay'] - (float) ($r['settled_amount'] ?? 0.0), 2);
            if ($remaining <= 0.005) {
                continue;
            }
            $m = $this->expectedMatch($remaining, (string) ($r['currency'] ?? self::LOCAL_CURRENCY), (float) ($r['exchange_rate'] ?: 0), $txCurrency, null, true, $original);
            if ($m === null || abs($absAmount - $m['expected']) > $m['exact']) {
                continue;
            }
            $r['exact_amount'] = abs($absAmount - $m['expected']) < 0.005
                && ($txCurrency === null || strtoupper($txCurrency) === strtoupper((string) ($r['currency'] ?? self::LOCAL_CURRENCY)));
            if ($this->isAdvancePaymentForFinal($supplierId, (int) $r['id'], $absAmount)) {
                continue;
            }
            if (($r['card_last4'] ?? null) === $last4 || $cards->isAliasOf($supplierId, $last4, $r['card_last4'] ?? null)) {
                $strong[] = $r;
            } else {
                $weak[] = $r;
            }
        }

        if (count($strong) > 1) {
            return ['status' => 'unmatched', 'reason' => 'ambiguous_card_match'];
        }
        if (count($strong) === 1) {
            $pi = $strong[0];
            // Dvě stejné platby toutéž kartou (a jeden doklad) — nehádat, který pohyb to je.
            if ($cards->competingTransactions($supplierId, $transactionId, $last4, $absAmount, $postedAt, true) > 0) {
                return [
                    'status' => 'unmatched',
                    'reason' => 'card_match_requires_review',
                    'requires_review' => true,
                    'purchase_invoice_id' => (int) $pi['id'],
                    'card_last4' => $last4,
                ];
            }
            return $this->pairCardDocument($pdo, $supplierId, $transactionId, $pi, $absAmount, $postedAt, $last4, 90);
        }
        $foreignNumber = false;
        foreach ($weak as $r) {
            $foreignNumber = $foreignNumber || ($r['card_last4'] ?? null) !== null;
        }
        if ($foreignNumber) {
            // Na účtence je číslo, které firma z banky nezná: může jít o zařízení, ale i o cizí
            // kartu. Rozhoduje obchodník, samotná částka a datum stačí jen na návrh.
            $named = $this->matchPurchaseByCardMerchant($pdo, $supplierId, $last4, $absAmount, $postedAt, $transactionId, $txCurrency, $merchantNames, $original, $merchantKey);
            if ($named !== null) {
                return $named;
            }
        }
        if (count($weak) === 1
            && $cards->competingTransactions($supplierId, $transactionId, $last4, $absAmount, $postedAt, false) === 0
            && $cards->competingTransactions($supplierId, $transactionId, $last4, $absAmount, $postedAt, true) === 0) {
            // Doklad placený kartou bez koncovky, částka sedí na haléř ve stejné měně a o tutéž
            // částku nesoupeří žádný jiný volný pohyb kartou: není co hádat, páruje se.
            // Doklad si zároveň zapamatuje koncovku, příště jde silnou větví.
            if ($weak[0]['exact_amount'] && !$foreignNumber) {
                return $this->pairCardDocument($pdo, $supplierId, $transactionId, $weak[0], $absAmount, $postedAt, $last4, 70, true);
            }
            return [
                'status' => 'unmatched',
                'reason' => 'card_match_requires_review',
                'requires_review' => true,
                'purchase_invoice_id' => (int) $weak[0]['id'],
                'card_last4' => $last4,
            ];
        }
        if ($weak === []) {
            $named = $this->matchPurchaseByCardMerchant($pdo, $supplierId, $last4, $absAmount, $postedAt, $transactionId, $txCurrency, $merchantNames, $original, $merchantKey);
            if ($named !== null) {
                return $named;
            }
        }
        return ['status' => 'unmatched', 'reason' => $weak === [] ? 'no_card_match' : 'ambiguous_card_match'];
    }

    /**
     * Pohyb kartou → doklad bez koncovky známé karty, jehož dodavatel je obchodník z pohybu.
     *
     * Doklad, na kterém karta nestojí (Google Pay přečtený jako jiný způsob úhrady), se
     * spáruje automaticky, jen když sedí všechno ostatní: název dodavatele sdílí významné
     * slovo s obchodníkem, částka včetně zaokrouhlení sedí na haléř, datum je v okně karty
     * a takový doklad je jediný. Stejnou částku si navíc nesmí nárokovat žádný jiný volný
     * pohyb kartou (téže ani jiné karty), jinak by shoda podle jména párovala křížem.
     *
     * Obchodník se s dodavatelem shoduje buď významným slovem názvu, nebo naučenou
     * vazbou z dřívějšího ručního spárování ({@see \MyInvoice\Service\Bank\Card\CardMerchantMap}).
     * Cizoměnový doklad placený z korunového účtu se porovnává v karetní kurzové toleranci,
     * z účtu v jiné cizí měně jen přes původní částku nákupu uvedenou bankou.
     *
     * @param list<string> $merchantNames
     * @param array{amount: float, currency: string, tx_amount: float}|null $original
     * @return array<string,mixed>|null null = žádný jednoznačný doklad
     */
    private function matchPurchaseByCardMerchant(\PDO $pdo, int $supplierId, string $last4, float $absAmount, string $postedAt, int $transactionId, ?string $txCurrency, array $merchantNames, ?array $original = null, ?string $merchantKey = null): ?array
    {
        if ($merchantNames === []) {
            return null;
        }
        $cards = $this->cardCandidates();
        $learned = $merchantKey !== null
            ? (new \MyInvoice\Service\Bank\Card\CardMerchantMap($this->db))->clientsFor($supplierId, $merchantKey)
            : [];
        $named = [];
        foreach ($cards->merchantDocuments($supplierId, $last4, $postedAt) as $r) {
            $remaining = round((float) $r['amount_to_pay'] - (float) ($r['settled_amount'] ?? 0.0), 2);
            if ($remaining <= 0.005) {
                continue;
            }
            $m = $this->expectedMatch($remaining, (string) ($r['currency'] ?? self::LOCAL_CURRENCY), (float) ($r['exchange_rate'] ?: 0), $txCurrency, null, true, $original);
            if ($m === null || abs($absAmount - $m['expected']) > $m['exact']) {
                continue;
            }
            $similar = in_array((int) $r['vendor_id'], $learned, true);
            foreach ($merchantNames as $name) {
                $similar = $similar || $this->nameSimilarity($name, (string) $r['vendor_name']) > 0.0;
            }
            if (!$similar || $this->isAdvancePaymentForFinal($supplierId, (int) $r['id'], $absAmount)) {
                continue;
            }
            $named[] = $r;
        }
        if (count($named) !== 1
            || $cards->competingTransactions($supplierId, $transactionId, $last4, $absAmount, $postedAt, true) > 0
            || $cards->competingTransactions($supplierId, $transactionId, $last4, $absAmount, $postedAt, false) > 0) {
            return null;
        }
        return $this->pairCardDocument($pdo, $supplierId, $transactionId, $named[0], $absAmount, $postedAt, $last4, 80);
    }

    /**
     * Zapíše automatické spárování pohybu kartou s dokladem (úhrada, payment_matches, stav
     * pohybu) v jedné transakci. $learnCard doplní koncovku na doklad, který ji neměl.
     *
     * @param array<string,mixed> $pi
     * @return array<string,mixed>
     */
    private function pairCardDocument(\PDO $pdo, int $supplierId, int $transactionId, array $pi, float $absAmount, string $postedAt, string $last4, int $confidence, bool $learnCard = false): array
    {
        $this->begin($pdo);
        try {
            if (!$this->claimTransaction($pdo, $transactionId, ['unmatched'])) {
                $this->rollBack($pdo);
                return ['status' => 'unmatched', 'reason' => 'transaction_not_free'];
            }
            $pdo->prepare("UPDATE purchase_invoices SET status = 'paid', paid_at = ? WHERE id = ? AND supplier_id = ?")
                ->execute([$postedAt, $pi['id'], $supplierId]);
            if ($learnCard) {
                $pdo->prepare('UPDATE purchase_invoices SET card_last4 = ? WHERE id = ? AND supplier_id = ? AND card_last4 IS NULL')
                    ->execute([$last4, $pi['id'], $supplierId]);
            }
            PurchasePaymentMatchWriter::record($pdo, $supplierId, $transactionId, (int) $pi['id'], $absAmount, 'auto', $confidence);
            $pdo->prepare(
                "UPDATE bank_transactions SET match_status = 'auto_exact', matched_at = NOW()
                  WHERE id = ? AND match_status = 'unmatched'"
            )->execute([$transactionId]);
            $this->commit($pdo);
        } catch (\Throwable $e) {
            $this->rollBackIfOpen($pdo, $e);
            throw $e;
        }
        $this->logPaymentMatch('purchase_invoice', (int) $pi['id'], $supplierId, 'auto_exact', $absAmount, '', $transactionId);
        return ['status' => 'auto_exact', 'purchase_invoice_id' => (int) $pi['id'], 'card_last4' => $last4];
    }

    /**
     * Původní částka nákupu kartou v jiné měně, než je měna pohybu ({@see expectedMatch()}).
     *
     * @param array<string,mixed> $row
     * @return array{amount: float, currency: string, tx_amount: float}|null
     */
    private static function originalAmount(array $row): ?array
    {
        $currency = strtoupper(trim((string) ($row['original_currency'] ?? '')));
        $amount = abs((float) ($row['original_amount'] ?? 0));
        if (preg_match('/^[A-Z]{3}$/D', $currency) !== 1 || $amount < 0.005) {
            return null;
        }
        return ['amount' => round($amount, 2), 'currency' => $currency, 'tx_amount' => round(abs((float) ($row['amount'] ?? 0)), 2)];
    }

    /**
     * Doklad s koncovkou karty dorazil AŽ PO platbě (AI import účtenky, připojený sken,
     * přijetí konceptu) — najdi k němu nespárovaný pohyb téže karty a spáruj ho.
     *
     * Opačný směr než {@see matchPurchaseByCard()}, ale rozhodnutí dělá TÁŽ větev: když
     * k dokladu sedí právě jeden volný pohyb (koncovka, částka, datové okno), pustí se
     * na něj běžné {@see match()} se všemi pojistkami (konkurenční pohyby, jiná karta,
     * souběh). Vrací id spárovaného pohybu, nebo null.
     */
    public function matchCardDocument(int $supplierId, int $purchaseInvoiceId): ?int
    {
        $pdo = $this->db->pdo();
        $settled = PurchaseSettledExpr::settled('pi');
        $doc = $pdo->prepare(
            "SELECT pi.id, pi.status, pi.card_last4, pi.document_kind, pi.cash_register_id, pi.exchange_rate,
                    COALESCE(pi.amount_to_pay, pi.total_with_vat, 0) + COALESCE(pi.rounding, 0) AS amount_to_pay,
                    ({$settled}) AS settled_amount,
                    COALESCE(pi.tax_date, pi.issue_date) AS doc_date, cur.code AS currency
               FROM purchase_invoices pi
          LEFT JOIN currencies cur ON cur.id = pi.currency_id
              WHERE pi.id = ? AND pi.supplier_id = ?"
        );
        $doc->execute([$purchaseInvoiceId, $supplierId]);
        $pi = $doc->fetch(PDO::FETCH_ASSOC);
        if ($pi === false
            || !\MyInvoice\Service\Bank\Card\CardNumberMask::isValidLast4((string) ($pi['card_last4'] ?? ''))
            || !in_array((string) $pi['status'], ['received', 'booked', 'paid'], true)
            || (string) $pi['document_kind'] === 'tax_document'
            || $pi['cash_register_id'] !== null
            || $pi['doc_date'] === null
        ) {
            return null;
        }
        $remaining = round((float) $pi['amount_to_pay'] - (float) ($pi['settled_amount'] ?? 0.0), 2);
        if ($remaining <= 0.005) {
            return null;
        }
        $stmt = $pdo->prepare(
            "SELECT bt.id, bt.amount, COALESCE(NULLIF(bt.currency, ''), bs.currency) AS currency
               FROM bank_transactions bt
               JOIN bank_statements bs ON bs.id = bt.statement_id
              WHERE bt.card_last4 = ?
                AND bt.match_status = 'unmatched'
                AND bt.source = 'statement'
                AND bt.amount < 0
                AND DATEDIFF(bt.posted_at, ?) BETWEEN ? AND ?
                AND NOT EXISTS (SELECT 1 FROM payment_matches pm WHERE pm.bank_transaction_id = bt.id)
                AND NOT " . self::TAKEN_ELSEWHERE_SQL . "
                AND " . \MyInvoice\Repository\BankStatementOwnershipResolver::sql('bs') . '
              ORDER BY bt.posted_at, bt.id'
        );
        $stmt->execute(array_merge(
            [
                (string) $pi['card_last4'],
                (string) $pi['doc_date'],
                -\MyInvoice\Service\Bank\Card\CardPaymentCandidates::DAYS_AFTER_POSTING,
                \MyInvoice\Service\Bank\Card\CardPaymentCandidates::DAYS_BEFORE_POSTING,
            ],
            \MyInvoice\Repository\BankStatementOwnershipResolver::params($supplierId),
        ));
        $hits = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $tx) {
            $m = $this->expectedMatch(
                $remaining,
                (string) ($pi['currency'] ?? self::LOCAL_CURRENCY),
                (float) ($pi['exchange_rate'] ?: 0),
                $tx['currency'] !== null && $tx['currency'] !== '' ? (string) $tx['currency'] : null,
            );
            if ($m !== null && abs(abs((float) $tx['amount']) - $m['expected']) <= $m['exact']) {
                $hits[] = (int) $tx['id'];
            }
        }
        if (count($hits) !== 1) {
            return null;
        }
        $result = $this->match($hits[0]);
        return in_array($result['status'] ?? null, ['auto_exact', 'auto_partial'], true)
            && (int) ($result['purchase_invoice_id'] ?? 0) === $purchaseInvoiceId
            ? $hits[0]
            : null;
    }

    /** Okno ±N dní kolem data platby pro shodu dle částky+data (zrcadlí BankStatementAction). */
    private const AMOUNT_DATE_DAY_WINDOW = 14;

    /**
     * Druhý průchod pro odchozí platbu bez VS. Automatická shoda vyžaduje přesnou
     * částku i měnu, jediný volný doklad v okně ±14 dní a jediný dosud nespárovaný
     * pohyb dané částky na výpisu. Ručně zaplacený doklad navíc musí mít stejné
     * datum úhrady a společný významný token názvu dodavatele a obchodníka.
     */
    private function matchPurchaseByAmountDate(
        \PDO $pdo,
        int $supplierId,
        float $absAmount,
        string $postedAt,
        int $transactionId,
        ?string $txCurrency,
        int $statementId,
        string $counterpartyName,
        ?string $cardLast4 = null,
    ): array {
        if ($txCurrency === null || trim($txCurrency) === '') {
            return ['status' => 'unmatched', 'reason' => 'amount_date_currency_unknown'];
        }
        $currency = strtoupper($txCurrency);
        $settled = PurchaseSettledExpr::settled('pi');
        $this->begin($pdo);
        try {
            $lock = $pdo->prepare(
                "SELECT match_status, variable_symbol
                   FROM bank_transactions
                  WHERE id = ? AND statement_id = ?
                  FOR UPDATE"
            );
            $lock->execute([$transactionId, $statementId]);
            $lockedTx = $lock->fetch(PDO::FETCH_ASSOC);
            if ($lockedTx === false
                || (string) $lockedTx['match_status'] !== 'unmatched'
                || trim((string) ($lockedTx['variable_symbol'] ?? '')) !== '') {
                $this->rollBack($pdo);
                return ['status' => 'unmatched', 'reason' => 'amount_date_transaction_not_free'];
            }
            if (($taken = $this->takenElsewhereReason($pdo, $transactionId)) !== null) {
                $this->rollBack($pdo);
                return ['status' => 'unmatched', 'reason' => $taken];
            }

            $sameAmount = $pdo->prepare(
                "SELECT COUNT(*)
                   FROM bank_transactions bt
                  WHERE bt.statement_id = ?
                    AND bt.match_status = 'unmatched'
                    AND bt.amount < 0
                    AND NOT " . self::TAKEN_ELSEWHERE_SQL . "
                    AND ABS(ABS(bt.amount) - ?) < 0.005
                    AND UPPER(COALESCE(NULLIF(bt.currency, ''), ?)) = ?"
            );
            $sameAmount->execute([$statementId, $absAmount, $currency, $currency]);
            if ((int) $sameAmount->fetchColumn() !== 1) {
                $this->rollBack($pdo);
                return ['status' => 'unmatched', 'reason' => 'ambiguous_amount_transaction'];
            }

            $win = self::AMOUNT_DATE_DAY_WINDOW;
            $stmt = $pdo->prepare(
                "SELECT pi.id, pi.status, pi.paid_at, pi.payment_method, pi.card_last4,
                        COALESCE(pi.amount_to_pay, pi.total_with_vat, 0) + COALESCE(pi.rounding, 0) AS amount_to_pay,
                        ({$settled}) AS settled_amount,
                        cur.code AS currency, c.company_name AS vendor_name
                   FROM purchase_invoices pi
                   JOIN clients c ON c.id = pi.vendor_id AND c.supplier_id = pi.supplier_id
                   JOIN currencies cur ON cur.id = pi.currency_id
                  WHERE pi.supplier_id = ?
                    AND pi.status IN ('received', 'booked', 'paid')
                    -- Zálohová faktura i účtenka zaplacená kartou nemá na pohybu VS, jinak se chová jako faktura.
                    AND " . PurchasePaymentKinds::bankPayableSql('pi') . "
                    AND pi.cash_register_id IS NULL
                    AND pi.payment_method IN ('bank_transfer', 'card', 'direct_debit')
                    AND (ABS(DATEDIFF(pi.due_date, ?)) <= ? OR ABS(DATEDIFF(pi.issue_date, ?)) <= ?)
                  FOR UPDATE"
            );
            $stmt->execute([$supplierId, $postedAt, $win, $postedAt, $win]);

            $matches = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $candidate) {
                if (strtoupper((string) $candidate['currency']) !== $currency) {
                    continue;
                }
                if ($this->cardCandidates()->isOtherCard($supplierId, $cardLast4, $candidate['card_last4'] ?? null)) {
                    continue;
                }
                $settledAmount = round((float) $candidate['settled_amount'], 2);
                if (abs($settledAmount) >= 0.005) {
                    continue;
                }
                $expected = round((float) $candidate['amount_to_pay'], 2);
                if (abs($absAmount - $expected) >= 0.005) {
                    continue;
                }
                if ($this->isAdvancePaymentForFinal($supplierId, (int) $candidate['id'], $absAmount)) {
                    continue;
                }
                $matches[] = $candidate;
            }
            if (count($matches) !== 1) {
                $this->rollBack($pdo);
                return [
                    'status' => 'unmatched',
                    'reason' => $matches === [] ? 'no_amount_date_match' : 'ambiguous_amount_date_match',
                ];
            }

            $pi = $matches[0];
            // Doklad placený kartou bez koncovky si může nárokovat i pohyb jiné karty
            // se stejnou částkou — v tu chvíli by shoda jen podle částky párovala křížem.
            if ($cardLast4 !== null && ($pi['card_last4'] ?? null) === null
                && $this->cardCandidates()->competingTransactions($supplierId, $transactionId, $cardLast4, $absAmount, $postedAt, false) > 0) {
                $this->rollBack($pdo);
                return ['status' => 'unmatched', 'reason' => 'ambiguous_amount_date_match'];
            }
            $alreadyPaid = (string) $pi['status'] === 'paid';
            $unknownCard = $this->cardCandidates()->hasUnknownNumber($supplierId, $cardLast4, $pi['card_last4'] ?? null);
            if (($alreadyPaid && (string) ($pi['paid_at'] ?? '') !== $postedAt)
                || (($alreadyPaid || $unknownCard) && $this->nameSimilarity($counterpartyName, (string) $pi['vendor_name']) <= 0.0)) {
                $this->rollBack($pdo);
                return [
                    'status' => 'unmatched',
                    'reason' => 'amount_date_requires_review',
                    'requires_review' => true,
                    'purchase_invoice_id' => (int) $pi['id'],
                    'amount_date' => true,
                ];
            }

            if (!$alreadyPaid) {
                $pdo->prepare("UPDATE purchase_invoices SET status = 'paid', paid_at = ? WHERE id = ?")
                    ->execute([$postedAt, $pi['id']]);
            }
            PurchasePaymentMatchWriter::record($pdo, $supplierId, $transactionId, (int) $pi['id'], $absAmount, 'auto', 80);
            $pdo->prepare(
                "UPDATE bank_transactions
                    SET match_status = 'auto_exact', matched_at = NOW()
                  WHERE id = ? AND match_status = 'unmatched'"
            )->execute([$transactionId]);
            $this->commit($pdo);
        } catch (\Throwable $e) {
            $this->rollBackIfOpen($pdo, $e);
            throw $e;
        }

        $this->clientBankAccounts?->captureForPurchaseInvoiceTransaction((int) $pi['id'], $transactionId);
        $this->logPaymentMatch(
            'purchase_invoice',
            (int) $pi['id'],
            $supplierId,
            'auto_exact',
            $absAmount,
            '',
            $transactionId,
            $alreadyPaid,
        );
        return [
            'status' => 'auto_exact',
            'purchase_invoice_id' => (int) $pi['id'],
            'amount_date' => true,
            'second_pass' => true,
            'already_paid' => $alreadyPaid,
        ];
    }

    private function matchIssuedCreditRefund(
        \PDO $pdo,
        int $supplierId,
        string $vs,
        float $absAmount,
        string $postedAt,
        int $transactionId,
        ?string $txCurrency,
    ): array {
        [$candidateSql, $candidateParams] = $this->vsCandidates('invoices', 'i', $vs, $supplierId, ['varsymbol'], ['varsymbol']);
        $stmt = $pdo->prepare(
            "SELECT i.id, i.amount_to_pay, i.exchange_rate, i.import_amount_to_pay_czk, cur.code AS currency,
                    CASE WHEN i.varsymbol = ? THEN 2 ELSE 1 END AS vs_match_rank
               FROM invoices i JOIN currencies cur ON cur.id = i.currency_id
              WHERE i.supplier_id = ? AND " . RefundDocument::openRefundSql('i') . "
                AND {$candidateSql}"
        );
        $stmt->execute([$vs, $supplierId, ...$candidateParams]);
        $matches = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $currency = (string) $row['currency'];
            if ($currency !== strtoupper($txCurrency ?? self::LOCAL_CURRENCY)
                || ($currency !== self::LOCAL_CURRENCY && $row['import_amount_to_pay_czk'] === null)) continue;
            $remaining = CreditRefundAllocation::issuedRemaining($pdo, $supplierId, (int) $row['id'], $transactionId);
            if ($remaining === null || $remaining <= InvoicePaymentService::TOLERANCE) continue;
            $m = $this->expectedMatch($remaining, (string) $row['currency'], (float) ($row['exchange_rate'] ?: 0), $txCurrency);
            if ($m !== null && abs($absAmount - $m['expected']) <= $m['exact']) $matches[] = $row;
        }
        $matches = $this->preferExactVsMatches($matches);
        if (count($matches) !== 1) {
            return ['status' => 'unmatched', 'reason' => count($matches) > 1 ? 'ambiguous_credit_refund' : 'no_credit_refund'];
        }
        $credit = $matches[0];
        $this->begin($pdo);
        try {
            if (!$this->claimTransaction($pdo, $transactionId)) {
                $this->rollBack($pdo);
                return ['status' => 'unmatched', 'reason' => 'transaction_not_free'];
            }
            $allocation = CreditRefundAllocation::allocateIssued(
                $pdo,
                $supplierId,
                $transactionId,
                (int) $credit['id'],
                $absAmount,
                'auto',
                95,
                exactTolerance: self::EXACT_MATCH_TOLERANCE,
            );
            if ($allocation === null) {
                $this->rollBack($pdo);
                return ['status' => 'unmatched', 'reason' => 'credit_refund_changed'];
            }
            $pdo->prepare("UPDATE invoices SET status='paid', paid_at=? WHERE id=? AND status<>'paid'")
                ->execute([$postedAt, $credit['id']]);
            $pdo->prepare("UPDATE bank_transactions SET matched_invoice_id=?, match_status='auto_exact', matched_at=NOW() WHERE id=?")
                ->execute([$credit['id'], $transactionId]);
            $this->commit($pdo);
        } catch (\Throwable $e) {
            $this->rollBackIfOpen($pdo, $e);
            throw $e;
        }
        $this->clientBankAccounts?->captureForInvoiceTransaction((int) $credit['id'], $transactionId);
        $this->logPaymentMatch('invoice', (int) $credit['id'], $supplierId, 'auto_exact', $absAmount, $vs, $transactionId);
        return ['status' => 'auto_exact', 'invoice_id' => (int) $credit['id'], 'credit_refund' => true];
    }

    private function matchPurchaseCreditRefund(
        \PDO $pdo,
        int $supplierId,
        string $vs,
        float $amount,
        string $postedAt,
        int $transactionId,
        ?string $txCurrency,
    ): array {
        if ($txCurrency !== null && strtoupper($txCurrency) !== self::LOCAL_CURRENCY) {
            return ['status' => 'unmatched', 'reason' => 'fx_credit_refund_requires_manual'];
        }
        $purchaseVsColumns = ['payment_variable_symbol', 'varsymbol', 'vendor_invoice_number'];
        [$candidateSql, $candidateParams] = $this->vsCandidates('purchase_invoices', 'pi', $vs, $supplierId, $purchaseVsColumns, $purchaseVsColumns);
        $stmt = $pdo->prepare(
            "SELECT pi.id, COALESCE(pi.amount_to_pay, pi.total_with_vat, 0) + COALESCE(pi.rounding, 0) AS amount_to_pay,
                    pi.exchange_rate, cur.code AS currency,
                    CASE WHEN pi.payment_variable_symbol = ? OR pi.varsymbol = ? OR pi.vendor_invoice_number = ? THEN 2 ELSE 1 END AS vs_match_rank
               FROM purchase_invoices pi LEFT JOIN currencies cur ON cur.id = pi.currency_id
              WHERE pi.supplier_id = ? AND " . \MyInvoice\Service\PurchaseInvoice\PurchaseRefundDocument::refundDocumentSql('pi') . "
                -- Vratka dobropisu i přeplatku konečné faktury (vyúčtování záloh s přeplatkem).
                -- 'paid' v setu ze stejného důvodu jako v matchPurchase(): dobropis bývá
                -- označený za uhrazený ručně dřív, než dorazí výpis. Bez něj transakce
                -- visí ve výpisu nespárovaná a úhrada se nezaúčtuje (221/321), takže
                -- závazek 321 zůstane v deníku otevřený. paid_at nepřepisujeme (viz UPDATE níž).
                AND pi.status IN ('received','booked','paid')
                AND {$candidateSql}"
        );
        $stmt->execute([$vs, $vs, $vs, $supplierId, ...$candidateParams]);
        $matches = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ((string) $row['currency'] !== self::LOCAL_CURRENCY) continue;
            $remaining = CreditRefundAllocation::purchaseRemaining($pdo, $supplierId, (int) $row['id'], $transactionId);
            if ($remaining === null || $remaining <= InvoicePaymentService::TOLERANCE) continue;
            $m = $this->expectedMatch($remaining, (string) $row['currency'], (float) ($row['exchange_rate'] ?: 0), $txCurrency);
            if ($m !== null && abs($amount - $m['expected']) <= $m['exact']) $matches[] = $row;
        }
        $matches = $this->preferExactVsMatches($matches);
        if (count($matches) !== 1) {
            return ['status' => 'unmatched', 'reason' => count($matches) > 1 ? 'ambiguous_purchase_credit_refund' : 'no_purchase_credit_refund'];
        }
        $credit = $matches[0];
        $this->begin($pdo);
        try {
            if (!$this->claimTransaction($pdo, $transactionId)) {
                $this->rollBack($pdo);
                return ['status' => 'unmatched', 'reason' => 'transaction_not_free'];
            }
            $allocation = CreditRefundAllocation::allocatePurchase(
                $pdo,
                $supplierId,
                $transactionId,
                (int) $credit['id'],
                $amount,
                'auto',
                95,
                exactTolerance: self::EXACT_MATCH_TOLERANCE,
            );
            if ($allocation === null) {
                $this->rollBack($pdo);
                return ['status' => 'unmatched', 'reason' => 'purchase_credit_refund_changed'];
            }
            $pdo->prepare("UPDATE purchase_invoices SET status='paid', paid_at=? WHERE id=? AND status<>'paid'")
                ->execute([$postedAt, $credit['id']]);
            $pdo->prepare("UPDATE bank_transactions SET match_status='auto_exact', matched_at=NOW() WHERE id=?")
                ->execute([$transactionId]);
            $this->commit($pdo);
        } catch (\Throwable $e) {
            $this->rollBackIfOpen($pdo, $e);
            throw $e;
        }
        $this->clientBankAccounts?->captureForPurchaseInvoiceTransaction((int) $credit['id'], $transactionId);
        $this->logPaymentMatch('purchase_invoice', (int) $credit['id'], $supplierId, 'auto_exact', $amount, $vs, $transactionId);
        return ['status' => 'auto_exact', 'purchase_invoice_id' => (int) $credit['id'], 'credit_refund' => true];
    }

    /**
     * Podobnost dvou názvů firem (0..1) — Jaccard překryv normalizovaných tokenů.
     * Sdílený významný token (např. značka) → > 0. Obchodník na kartě často píše značku
     * dohromady („ELEVENLABS.IO" proti „Eleven Labs Inc."), proto se shodou počítá i token
     * jednoho názvu rovný několika po sobě jdoucím tokenům druhého.
     */
    private function nameSimilarity(string $a, string $b): float
    {
        $ta = $this->nameTokens($a);
        $tb = $this->nameTokens($b);
        if (!$ta || !$tb) return 0.0;
        $inter = array_intersect($ta, $tb);
        $union = array_unique(array_merge($ta, $tb));
        if ($inter === [] && ($this->joinedTokenMatch($ta, $tb) || $this->joinedTokenMatch($tb, $ta))) {
            return 0.5;
        }
        return count($union) > 0 ? count($inter) / count($union) : 0.0;
    }

    /**
     * Je některý token z $single (aspoň 6 znaků) roven spojení dvou a více po sobě jdoucích
     * tokenů z $split?
     *
     * @param list<string> $single
     * @param list<string> $split
     */
    private function joinedTokenMatch(array $single, array $split): bool
    {
        $count = count($split);
        for ($i = 0; $i < $count - 1; $i++) {
            $joined = $split[$i];
            for ($j = $i + 1; $j < $count; $j++) {
                $joined .= $split[$j];
                if (strlen($joined) >= 6 && in_array($joined, $single, true)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Normalizace názvu na tokeny: velká písmena, bez diakritiky, jen alfanum, tokeny
     * délky >= 3, bez právních forem / kódů zemí / častých lokalit.
     *
     * @return list<string>
     */
    private function nameTokens(string $name): array
    {
        $s = mb_strtoupper($name, 'UTF-8');
        $s = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) ?: $s;
        $s = preg_replace('/[^A-Z0-9]+/', ' ', $s) ?? '';
        $stop = ['SRO', 'AS', 'INC', 'LTD', 'LLC', 'GMBH', 'VOS', 'SPOL', 'THE', 'AND',
                 'CZ', 'CZE', 'SK', 'SVK', 'DE', 'DEU', 'NL', 'NLD', 'USA', 'GBR', 'AT', 'AUT',
                 'PRAHA', 'PRAGUE', 'BRNO', 'PLZEN', 'OSTRAVA', 'WWW', 'COM', 'NET', 'ORG'];
        $tokens = [];
        foreach (preg_split('/\s+/', trim($s)) as $tok) {
            if (strlen($tok) < 3 || in_array($tok, $stop, true)) continue;
            $tokens[] = $tok;
        }
        return array_values(array_unique($tokens));
    }
}
