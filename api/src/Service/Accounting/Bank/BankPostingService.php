<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Bank;

use MyInvoice\Service\Accounting\Activation\OpeningBalanceDocuments;
use MyInvoice\Service\Integration\InvoiceWebhookEvents;
use MyInvoice\Service\Accounting\EntryForm\EntryFormService;
use MyInvoice\Service\Accounting\DocumentEntryNumber;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\AccountRoleResolver;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\BankPostingRuleRepository;
use MyInvoice\Repository\BankPostingSuggestionRepository;
use MyInvoice\Repository\BankStatementOwnershipResolver;
use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Repository\PostingRuleRepository;
use MyInvoice\Repository\SupplierBankAccountRepository;
use MyInvoice\Repository\TaxAdvanceScheduleRepository;
use MyInvoice\Service\Accounting\AdvancePaidAccount;
use MyInvoice\Service\Accounting\AdvanceSettlementSync;
use MyInvoice\Service\Accounting\Dimension\BankRuleDimensions;
use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Service\Accounting\AutoPostingPolicyService;
use MyInvoice\Service\Accounting\ForeignCurrencyAccountPolicy;
use MyInvoice\Service\Accounting\FxSettlementPosting;
use MyInvoice\Service\Accounting\OtherItemForeignBalance;
use MyInvoice\Service\Accounting\JournalLineAmount;
use MyInvoice\Service\Accounting\OperationType;
use MyInvoice\Service\Accounting\Pair\JournalPairer;
use MyInvoice\Service\Accounting\PolicyInput;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\PurchasePayableAccount;
use MyInvoice\Service\Accounting\TakenOverRecord;
use MyInvoice\Service\Payroll\Payment\PayrollBankEvidenceGuard;
use MyInvoice\Service\Accounting\Card\CardClearingRegime;
use MyInvoice\Service\Accounting\Card\CardSettlementService;
use MyInvoice\Service\Accounting\Bank\Detect\BankDetectorChain;
use MyInvoice\Service\Accounting\Bank\Detect\DetectionResult;
use MyInvoice\Service\Accounting\Learning\CorrectionRecorder;
use MyInvoice\Service\Accounting\Learning\RulePromotionService;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Bank\AccountNumberNormalizer;
use MyInvoice\Service\Bank\BankTransactionPostingScope;
use MyInvoice\Service\Bank\BankTransactionContext;
use MyInvoice\Service\Bank\FxPaymentSettlement;
use MyInvoice\Service\Bank\PurchasePaymentKinds;
use MyInvoice\Service\Bank\VariableSymbolNormalizer;
use MyInvoice\Service\Currency\CnbExchangeRateClient;
use MyInvoice\Service\Currency\ExchangeRateUnavailableException;
use MyInvoice\Service\Currency\FixedExchangeRateService;
use MyInvoice\Service\Currency\PaymentExchangeRate;
use MyInvoice\Service\Invoice\InvoicePaymentService;
use MyInvoice\Service\Invoice\IssuedCzkAmounts;
use MyInvoice\Service\Invoice\RefundDocument;
use MyInvoice\Service\Ai\AiKillSwitchService;
use MyInvoice\Service\Ai\AiSuggestionService;
use MyInvoice\Service\Ai\AnomalyDetector;
use MyInvoice\Service\Ai\EmbeddingWriter;
use MyInvoice\Support\Sql\PurchaseSettledExpr;
use PDO;

/**
 * Engine automatického zaúčtování bankovních transakcí (mini-epic AUTOMATIZACE).
 *
 * „Mysli jako účetní": spárované platby FV/PF → přímý zápis 221/311 | 321/221
 * (guard předpisu H1), opakované platby bez dokladu → pravidla (suggest/auto) nebo
 * naučený návrh (learned). Zaúčtování VÝHRADNĚ přes {@see PostingService}
 * (source_type='bank', idempotence na ('bank', bt.id)). handleTransaction je
 * best-effort hook (běžné chyby loguje, abort celé transakce propaguje), Action cesty (approve/reject/post/
 * unpost) chyby propagují jako {@see PostingException}.
 *
 * Nespárovaná cizoměnová platba potřebuje pravidlo pro svou měnu, jinak zůstává
 * k ručnímu zaúčtování. Učení vychází z korunových částek. Avíza se neúčtují.
 */
final class BankPostingService
{
    /** Saldokontní účty, které do pravidla/manuálu na ne-bankovní stranu nepatří (H2). */
    private const SALDO_BLACKLIST = ['311', '321', '314', '324', '325'];

    /** Tolerance dorovnání dle StatementMatcher::PARTIAL_MATCH_TOLERANCE = 1,00 Kč (haléře). */
    private const ROUNDING_TOLERANCE_CENTS = 100;

    public function __construct(
        private readonly Connection $db,
        private readonly PostingService $posting,
        private readonly PostingRuleRepository $postingRules,
        private readonly AccountingPeriodRepository $periods,
        private readonly JournalEntryRepository $journal,
        private readonly BankPostingRuleRepository $rules,
        private readonly BankPostingSuggestionRepository $suggestions,
        private readonly BankRuleMatcher $ruleMatcher,
        private readonly ActivityLogger $activity,
        private readonly CnbExchangeRateClient $cnb,
        private readonly FixedExchangeRateService $fixedRates,
        private readonly ?BankDetectorChain $detectors = null,
        private readonly ?TransferPairService $transfers = null,
        private readonly ?AutoPostingPolicyService $policy = null,
        private readonly ?TaxAdvanceScheduleRepository $taxSchedules = null,
        private readonly ?CorrectionRecorder $corrections = null,
        private readonly ?RulePromotionService $promotion = null,
        private readonly ?AnomalyDetector $anomalies = null,
        private readonly ?AiSuggestionService $aiSuggestions = null,
        private readonly ?AiKillSwitchService $aiKillSwitch = null,
        private readonly ?EmbeddingWriter $embeddingWriter = null,
        private readonly ?LegacyBankPaymentReconciler $legacyPayments = null,
        private readonly ?BankAnalyticResolver $bankAnalytics = null,
        private readonly ?BankPostingPreview $previews = null,
        /**
         * Ú-16: pohyb, který si nárokovaly mzdy, nesmí zaúčtovat i banka.
         *
         * Stráž existovala jen pro fakturační párování; účtování o ní nevědělo,
         * takže odvod na předčíslí 0710 mohl detektor zaúčtovat 336/221 i poté,
         * co týž pohyb zaúčtovala úhrada mzdového závazku — a závazek by se
         * odúčtoval DVAKRÁT. Mzdy `match_status` záměrně nepřepisují, takže
         * pohyb jinak vypadá jako nespárovaný a nic jiného by tomu nezabránilo.
         *
         * Pořadí nerozhoduje: kdo je první, ten pohyb zaúčtuje, a druhý ho
         * uvidí ({@see \MyInvoice\Service\Payroll\Payment\PayrollPaymentPostingService}
         * si cizí zápis poznamená jako `posted_elsewhere`, banka ho přeskočí).
         */
        private readonly ?PayrollBankEvidenceGuard $payrollEvidence = null,
        /**
         * Platby kartou přes mezičlen (378.x): bankovní zápis je vždy 378.x/221, spárování
         * s dokladem je samostatné vypořádání 321/378.x. Bez nich (nullable kvůli ručním
         * konstrukcím v testech) běží dosavadní účtování 321/221.
         */
        private readonly ?CardClearingRegime $cardRegime = null,
        private readonly ?CardSettlementService $cardSettlement = null,
        /**
         * Zúčtování zálohy (321/314, 324/311) v zápisu konečné faktury se počítá jen při
         * jejím zaúčtování. Úhrada zálohy zaúčtovaná nebo zrušená AŽ POTOM ho musí
         * dorovnat, jinak 314/324 zůstane rozjeté proti saldokontu.
         */
        private readonly ?AdvanceSettlementSync $advanceSettlement = null,
        /**
         * Pravidlo s cílovou ostatní položkou (`bank_posting_rules.other_item_id`) pohyb
         * po zaúčtování rovnou přiřadí položce. Nullable kvůli ručním konstrukcím v testech;
         * bez služby pravidlo pohyb jen zaúčtuje.
         */
        private readonly ?\MyInvoice\Service\Accounting\OtherItemService $otherItems = null,
    ) {}

    /**
     * Zálohy, jejichž úhradu pohyb nese — volající si je přečte PŘED zrušením párování,
     * protože potom už vazba v payment_matches / invoice_payments neexistuje.
     *
     * @return array{purchase:list<int>, sale:list<int>}
     */
    public function advancesOfTransaction(int $supplierId, int $txId): array
    {
        return $this->advanceSettlement?->advancesOfBankTransaction($supplierId, $txId)
            ?? ['purchase' => [], 'sale' => []];
    }

    /**
     * Dorovná zúčtování zálohy; chybu rušící celou transakci předá volajícímu.
     *
     * @param array{purchase?:list<int>, sale?:list<int>} $advances
     */
    public function syncAdvanceSettlements(int $supplierId, array $advances, ?int $userId = null): void
    {
        $this->advanceSettlement?->syncAdvances($supplierId, $advances, $userId);
    }

    /**
     * @param float $amount částka pohybu se znaménkem
     * @return list<string> varování pro uživatele; vratka zálohy, která se do zúčtování
     *                      konečné faktury nepromítla, stejně jako u pokladny
     */
    private function afterAdvancePaymentChanged(int $supplierId, int $txId, ?int $userId, float $amount = 0.0): array
    {
        if ($this->advanceSettlement === null) {
            return [];
        }
        $advances = $this->advanceSettlement->advancesOfBankTransaction($supplierId, $txId);
        if ($advances['purchase'] !== []) {
            // Při párování před zaúčtováním čte výpočet jen dříve zaúčtované úhrady.
            (new \MyInvoice\Service\PurchaseInvoice\AdvanceCoveredPaidStatus($this->db))
                ->afterPaymentsChanged($supplierId, $advances['purchase']);
        }
        $settled = $this->advanceSettlement->syncAdvances($supplierId, $advances, $userId);
        return !$settled && $amount > 0.0 && $advances['purchase'] !== [] ? ['advance_refund_unsettled'] : [];
    }

    /**
     * Pohyb má živý bankovní zápis převzatý z jiného účetního programu. Párování, alokaci
     * ani zápis takového pohybu automatika nesrovnává a nepřepisuje: zaúčtoval ho zdroj
     * a převedený deník musí s jeho deníkem souhlasit ({@see TakenOverRecord}).
     */
    private function hasTakenOverBankEntry(int $supplierId, int $txId): bool
    {
        return (new TakenOverRecord($this->db))->hasLiveBankEntry($supplierId, $txId);
    }

    /**
     * Nasměruje bankovní nohu ('221') na dedikovanou analytiku vlastního účtu
     * výpisu (#35 — analytic_suffix). No-op bez resolveru / bez suffixu.
     *
     * @param array<string,mixed> $tx
     * @param list<array<string,mixed>> $lines
     * @return list<array<string,mixed>>
     */
    private function withBankAnalytic(int $supplierId, array $tx, array $lines): array
    {
        return $this->bankAnalytics?->apply($supplierId, $tx, $lines) ?? $lines;
    }

    /**
     * Ruční zaúčtování pohybu dvojicí MD/D: stejný účet na obou stranách nic nezaúčtuje
     * (zůstatek se nehne, pohyb ale vypadá zaúčtovaný), proto se odmítne v každé formě
     * zápisu. Porovnává se až po doplnění analytiky banky, kdy „221" a „221.100" splynou.
     *
     * @param list<array<string,mixed>> $lines
     */
    private static function assertDistinctPairAccounts(array $lines): void
    {
        $codes = array_values(array_unique(array_map(
            static fn (array $l): string => (string) $l['account_code'],
            $lines,
        )));
        if (count($lines) >= 2 && count($codes) === 1) {
            throw new PostingException(
                'same_account',
                'Účet MD a účet Dal se musí lišit, na obou stranách je účet ' . $codes[0] . '.',
                422,
                ['account_code' => $codes[0]],
            );
        }
    }

    /**
     * Má transakce živý zápis TOTOŽNÝ s předloženými řádky? Vrací jeho id, jinak null.
     *
     * Porovnává se množina (strana, kód účtu, podepsaná částka v haléřích) — tedy účetní obsah,
     * ne pořadí řádků ani jejich id. Částky přes haléře, ať float reprezentace nedělá
     * falešné rozdíly.
     *
     * @param list<array{account_code:string, side:string, amount:float|int|string}> $lines
     */
    private function liveEntryMatching(int $supplierId, int $txId, array $lines): ?int
    {
        $existing = $this->journal->findBySource($supplierId, 'bank', $txId);
        if ($existing === null || ($existing['reversed_by'] ?? null) !== null) {
            return null;
        }
        $entryId = (int) $existing['id'];

        $stmt = $this->db->pdo()->prepare(
            'SELECT c.account_code AS code, jel.side, jel.amount, jel.is_red_storno, jel.pair_no
               FROM journal_entry_lines jel
               JOIN chart_of_accounts c ON c.id = jel.account_id
              WHERE jel.entry_id = ? AND jel.supplier_id = ?'
        );
        $stmt->execute([$entryId, $supplierId]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        // Zápis jednoduché formy je rozdělený na dvojice (221 po protiúčtech), takže
        // se srovnává součet po straně a účtu. Zápis bez dvojic beze změny po řádcích.
        $paired = array_filter($rows, static fn (array $r): bool => $r['pair_no'] !== null) !== [];

        $signature = static function (array $rows) use ($paired): array {
            $out = [];
            foreach ($rows as $r) {
                $key = (string) $r['side'] . '|' . (string) $r['code'];
                if ($paired) {
                    $out[$key] = ($out[$key] ?? 0) + JournalLineAmount::signedCents($r);
                    continue;
                }
                $out[] = $key . '|' . JournalLineAmount::signedCents($r);
            }
            if ($paired) {
                ksort($out);
                return $out;
            }
            sort($out);
            return $out;
        };

        $entryDate = substr((string) ($existing['entry_date'] ?? ''), 0, 10) ?: null;
        $proposed = $signature(array_map(
            fn (array $l): array => [
                'side'   => $l['side'],
                'code'   => $this->posting->redirectedAccountCode($supplierId, (string) $l['account_code'], $entryDate),
                'amount' => $l['amount'],
                'is_red_storno' => $l['is_red_storno'] ?? false,
            ],
            $lines
        ));

        return $signature($rows) === $proposed ? $entryId : null;
    }

    // ── hlavní hook ─────────────────────────────────────────────────────────────

    /**
     * Hlavní hook po každém (re)match/importu. Běžné chyby loguje (best-effort),
     * zrušení celé transakce předá volajícímu.
     *
     * Při výjimce vrací `reason='error'` a NAVÍC `message` s textem výjimky. Bez toho
     * je dávkový běh slepý: 14 transakcí padalo na chybějící sloupec z neaplikované
     * migrace a report ukazoval jen `error`, takže se příčina musela dolovat reflexí.
     *
     * @return array{action:string, reason?:string, message?:string, entry_id?:int, suggestion_id?:int}
     */
    public function handleTransaction(
        int $txId,
        ?int $userId = null,
        bool $suggestOnly = false,
        ?int $activationSupplierId = null,
        ?int $evaluationSupplierId = null,
    ): array
    {
        // Odvolanou transakci (1020/1213) zopakuje, jen když ji vlastní. Jinak by pohyb
        // z importu zůstal nezaúčtovaný a výpis by hlásil přerušené zpracování.
        return TransactionFailure::retrying(
            $this->db->pdo(),
            fn (): array => $this->handleTransactionOnce($txId, $userId, $suggestOnly, $activationSupplierId, $evaluationSupplierId),
        );
    }

    /** @return array{action:string, reason?:string, message?:string, entry_id?:int, suggestion_id?:int} */
    private function handleTransactionOnce(
        int $txId,
        ?int $userId,
        bool $suggestOnly,
        ?int $activationSupplierId,
        ?int $evaluationSupplierId,
    ): array
    {
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        $savepoint = 'bank_posting_' . max(0, $txId);
        if ($ownTx) {
            $pdo->beginTransaction();
        } else {
            $pdo->exec('SAVEPOINT ' . $savepoint);
        }
        try {
            $result = $this->handleTransactionInTransaction($txId, $userId, $suggestOnly, $activationSupplierId, $evaluationSupplierId);
            if ($evaluationSupplierId !== null && $suggestOnly && $result['action'] === 'suggested'
                && in_array($result['reason'] ?? null, AutoPostingPolicyService::TRANSIENT_NOTES, true)) {
                $this->suggestions->refreshNote($evaluationSupplierId, $result['suggestion_id'], $result['reason'] . ':manual_evaluation');
            }
            if ($ownTx) {
                $pdo->commit();
            } else {
                $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            return $result;
        } catch (\Throwable $e) {
            if (TransactionFailure::rollbackIfAborted($pdo, $e)) {
                throw $e;
            }
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            } elseif ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            try {
                $this->activity->log('bank_posting.error', $userId, 'bank_transaction', $txId,
                    ['message' => $e->getMessage()]);
            } catch (\Throwable $auditFailure) {
                if (TransactionFailure::rollbackIfAborted($pdo, $auditFailure)) {
                    throw $auditFailure;
                }
            }
            return ['action' => 'skipped', 'reason' => 'error', 'message' => $e->getMessage()];
        }
    }

    /** @return array{action:string, reason?:string, entry_id?:int, suggestion_id?:int} */
    private function handleTransactionInTransaction(
        int $txId,
        ?int $userId,
        bool $suggestOnly,
        ?int $activationSupplierId,
        ?int $evaluationSupplierId,
    ): array {
            $tx = $evaluationSupplierId === null ? $this->loadTx($txId) : $this->lockTransaction($evaluationSupplierId, $txId);
            if ($tx === null) {
                return ['action' => 'skipped', 'reason' => 'transaction_not_found'];
            }
            if ($evaluationSupplierId !== null && !$this->isStillUnevaluated($evaluationSupplierId, $txId)) {
                return ['action' => 'skipped', 'reason' => 'already_evaluated'];
            }

            // 1) tenant z čísla účtu výpisu (M4 — kandidáti, nikdy „první vyhrává").
            $candidates = $this->resolveSupplierCandidates($tx);
            if ($candidates === []) {
                return ['action' => 'skipped', 'reason' => 'unknown_supplier'];
            }
            if (count($candidates) > 1) {
                $this->activity->log('bank_posting.ambiguous_supplier', $userId, 'bank_transaction', $txId,
                    ['candidates' => $candidates]);
                return ['action' => 'skipped', 'reason' => 'ambiguous_supplier'];
            }
            $supplierId = $candidates[0];
            if ($evaluationSupplierId !== null && $supplierId !== $evaluationSupplierId) {
                return ['action' => 'skipped', 'reason' => 'unknown_supplier'];
            }

            // 2) jen podvojné účetnictví (hook běží z cronů/importu → gate v service).
            $activationBackfill = $suggestOnly && $activationSupplierId === $supplierId;
            if ($this->supplierMode($supplierId) !== 'double_entry' && !$activationBackfill) {
                return ['action' => 'skipped', 'reason' => 'not_double_entry'];
            }
            if ($evaluationSupplierId === null) {
                $tx = $this->lockTransaction($supplierId, $txId);
                if ($tx === null) {
                    return ['action' => 'skipped', 'reason' => 'transaction_not_found'];
                }
            }
            // 3) avízo je provizorní duplikát — nikdy se neúčtuje (GPC takeover doúčtuje GPC tx).
            if ((string) ($tx['source'] ?? 'statement') !== 'statement') {
                return ['action' => 'skipped', 'reason' => 'email_notice_provisional'];
            }
            // 4) ignorovaná tx se neúčtuje.
            if ((string) $tx['match_status'] === 'ignored') {
                return ['action' => 'skipped', 'reason' => 'ignored'];
            }
            if (BankTransactionPostingScope::requiresMigrationReview($tx)) {
                return ['action' => 'skipped', 'reason' => 'migration_review'];
            }
            // 4b) pohyb spotřebovaný mzdovou platbou účtuje mzdová strana.
            if ($this->skipPayrollPayment($supplierId, $txId)) {
                return ['action' => 'skipped', 'reason' => 'payroll_payment'];
            }
            $isMatched = in_array((string) $tx['match_status'], ['auto_exact', 'auto_partial', 'manual'], true)
                || !empty($tx['has_explicit_allocation']);

            // Platba kartou v režimu mezičlenu má bankovní zápis 378.x/221 bez ohledu na
            // párování — jde proto cestou spárované platby a pravidla typu „platba kartou
            // bez dokladu 548/221" ani detektory ji nepřebijí.
            if (!$isMatched && $this->cardClearingFor($supplierId, $tx, false) !== null) {
                $isMatched = true;
            }

            // Jediný hook detektorů před obecným FX guardem. Matched platby mají
            // přednost; stejnoměnný cizoměnový vlastní převod smí projít tierem 20.
            if (!$isMatched) {
                // Pravidla s přednostní prioritou porovnává řetězec i podle vlastního účtu výpisu.
                $detected = $this->detectors?->run(
                    $supplierId,
                    (new StatementOwnAccount($this->db))->withOwnAccount($supplierId, $tx, $tx),
                    $userId,
                    $suggestOnly,
                    onlyCurrentMovement: $evaluationSupplierId !== null,
                );
                if ($detected !== null) {
                    return $detected instanceof DetectionResult
                        ? $this->applyDetection($supplierId, $tx, $detected, $userId, $suggestOnly)
                        : $detected;
                }
            }

            // 5) cizí měna: spárovaná úhrada saldokonta jde FX větví (B6 — přepočet úhrady
            //    kurzem ČNB dne banky, kurzový rozdíl proti kurzu předpisu na 563/663).
            //    NESpárovaná cizoměnová tx (pravidla/učení) zůstává mimo automatiku —
            //    pravidla i learned pracují s CZK částkou, ne s cizoměnovým přepočtem.
            if ($this->effectiveCurrency($tx) !== 'CZK' && !$isMatched
                && !$this->hasMatchingRuleForCurrency($supplierId, $tx)) {
                return ['action' => 'skipped', 'reason' => 'fx_not_supported'];
            }

            // 6) stavová tabulka existujícího zápisu (H3).
            $existing = $this->journal->findBySource($supplierId, 'bank', $txId);
            $hasLiveEntry = $existing !== null && ($existing['reversed_by'] ?? null) === null;
            if ($hasLiveEntry && !$isMatched) {
                return ['action' => 'skipped', 'reason' => 'already_posted'];
            }

            // 7) matched → postMatched (idempotentní rewrite); jinak → applyRules.
            if ($isMatched) {
                return $this->matchedOutcome($supplierId, $tx, $userId, $activationBackfill, $suggestOnly && $evaluationSupplierId !== null);
            }
            return $this->applyRules($supplierId, $txId, $userId, $suggestOnly);
    }

    private function isStillUnevaluated(int $supplierId, int $txId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1 FROM bank_transactions bt JOIN bank_statements bs ON bs.id = bt.statement_id
              WHERE bt.id = ? AND bs.supplier_id = ? AND ' . BankTransactionPostingScope::unevaluatedSql(true) . ' FOR UPDATE'
        );
        $stmt->execute([$txId, $supplierId]);
        return $stmt->fetchColumn() !== false;
    }

    // ── spárované platby (guard H1 + M1) ────────────────────────────────────────

    /**
     * Spárovaná tx (FV/PF) → přímý zápis 221/311 | 321/221. Vrací entry id, null = skip.
     */
    public function postMatched(int $supplierId, int $txId, ?int $userId = null): ?int
    {
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $tx = $this->lockTransaction($supplierId, $txId);
            if ($tx === null) {
                if ($ownTx) {
                    $pdo->commit();
                }
                return null;
            }
            $res = $this->matchedOutcome($supplierId, $tx, $userId);
            if ($ownTx) {
                $pdo->commit();
            }
            return $res['action'] === 'posted' ? ($res['entry_id'] ?? null) : null;
        } catch (\Throwable $e) {
            if (TransactionFailure::rollbackIfAborted($pdo, $e)) {
                throw $e;
            }
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param array<string,mixed> $tx
     * @return array{action:string, reason?:string, entry_id?:int, suggestion_id?:int}
     */
    private function matchedOutcome(int $supplierId, array $tx, ?int $userId, bool $activationBackfill = false, bool $reviewOnly = false): array
    {
        $txId = (int) $tx['id'];
        if (BankTransactionPostingScope::requiresMigrationReview($tx)) {
            return ['action' => 'skipped', 'reason' => 'migration_review'];
        }
        if ($this->skipPayrollPayment($supplierId, $txId)) {
            return ['action' => 'skipped', 'reason' => 'payroll_payment'];
        }
        // Převzatý zápis zůstává, jak ho zaúčtoval zdroj: žádné dorovnání alokace, přepis
        // ani přerazítkování dimenzí. Vědomá oprava jde ručním přeúčtováním pohybu.
        if ($this->hasTakenOverBankEntry($supplierId, $txId)) {
            return ['action' => 'skipped', 'reason' => 'taken_over'];
        }
        $amount = (float) $tx['amount'];
        $absCents = (int) round(abs($amount) * 100.0);
        if ($absCents === 0) {
            return ['action' => 'skipped', 'reason' => 'zero_amount'];
        }

        // Haléřový nedoplatek/přeplatek (protistrana platí zaokrouhleně na koruny) → srovnat
        // alokaci na nominál předpisu, ať appendRounding() níž vytvoří 548/648 nohu a doklad
        // se uzavře. Idempotentní (po srovnání už alokace ≠ částka tx → no-op).
        // Obě větve, každá se guarduje sama podle znaménka pohybu.
        if (!$reviewOnly) {
            $this->reconcileLegacyIncoming($supplierId, $tx);
            $this->normalizeRoundingFullPurchase($supplierId, $txId);
            $this->normalizeRoundingFullInvoice($supplierId, $txId);
        }

        try {
            $build = $reviewOnly ? ['lines' => $this->previewMatchedLines($supplierId, $tx)] : $this->buildMatched($supplierId, $tx);
            $lines = $build['lines'];
        } catch (PostingException $e) {
            if ($e->errorCode === 'already_paid_verify') {
                return $this->paymentMatchSuggestion($supplierId, $tx, 'already_paid_verify');
            }
            // Přeplacená faktura: nový zápis nevznikne, pohyb jde ke kontrole. Pohyb, který
            // už zaúčtovaný je (typicky první z obou úhrad), se jen přeskočí — návrh by
            // vedle živého zápisu visel jako duch ve frontě.
            if ($e->errorCode === 'overpaid_verify') {
                $live = $this->journal->findBySource($supplierId, 'bank', $txId);
                if ($live !== null && ($live['reversed_by'] ?? null) === null) {
                    return ['action' => 'skipped', 'reason' => 'overpaid_verify'];
                }
                return $this->paymentMatchSuggestion($supplierId, $tx, 'overpaid_verify');
            }
            // Nejistá křížová měna (dvojí konverze / hrubá odchylka kurzu / proforma) →
            // blokovaný návrh k ručnímu ověření (ne tichý skip). Čistý případ „CZK faktura
            // uhrazená přes cizoměnový účet" se zaúčtuje automaticky (viz buildIncomingCrossCurrencyFx).
            if (in_array($e->errorCode, ['cross_currency', 'fx_revaluation_unproven'], true)) {
                return $this->paymentMatchSuggestion($supplierId, $tx, $e->errorCode);
            }
            if ($reviewOnly && $e->errorCode === 'document_not_posted') {
                return $this->paymentMatchSuggestion($supplierId, $tx, 'document_not_posted');
            }
            // Vratku zálohy účtuje člověk (221/314). Byla-li zaúčtovaná dřív než spárovaná,
            // dorovná se zúčtování konečné faktury až teď.
            $warnings = $e->errorCode === 'refund_target_not_credit_note' && !$reviewOnly
                ? $this->afterAdvancePaymentChanged($supplierId, $txId, $userId, $amount)
                : [];
            // Běžný import ponechá fx_not_supported / document_not_posted / allocation_mismatch bez návrhu.
            return ['action' => 'skipped', 'reason' => $e->errorCode] + ($warnings !== [] ? ['warnings' => $warnings] : []);
        }

        if (!empty($build['preserve_existing'])) {
            $existing = $this->journal->findBySource($supplierId, 'bank', $txId);
            if ($existing !== null && ($existing['reversed_by'] ?? null) === null) {
                return ['action' => 'posted', 'reason' => 'already_posted', 'entry_id' => (int) $existing['id']];
            }
        }

        $debitCode = '';
        $creditCode = '';
        $debitTotal = 0.0;
        foreach ($lines as $line) {
            if (($line['side'] ?? null) === 'debit') {
                $debitCode = $debitCode ?: (string) $line['account_code'];
                $debitTotal += (float) $line['amount'];
            } else {
                $creditCode = $creditCode ?: (string) $line['account_code'];
            }
        }

        // Rewrite spárované tx je no-op, pokud živý zápis odpovídá tomu, co bychom teď
        // zaúčtovali. Bez téhle zkratky každý další průchod nad UŽ zaúčtovanou tx (rematch,
        // reimport výpisu, accept match suggestion) spadl do policy větve níž a založil nový
        // `pending` návrh — na ostrých datech se takhle nasbíralo 88 „duchů", které kartu
        // „Zaúčtuj doklady" nafukovaly proti reálné frontě. Rozdílný zápis (přepárování na
        // jinou fakturu, doúčtovaný haléřový rozdíl) touhle podmínkou neprojde a rewrite
        // i návrh proběhnou jako dřív. Porovnává se to, co se reálně zaúčtuje — tedy až po
        // withBankAnalytic(), ne syrové $build['lines'].
        //
        // Guard je záměrně AŽ za buildMatched() (potřebuje řádky) a JEŠTĚ PŘED policy->decide():
        // jinak by tx, které se mezitím přepnula politika na `suggest`/`skip`, vyrobila
        // spurious návrh, resp. `policy_off` skip proti zápisu, který už existuje.
        $postedLines = $reviewOnly ? $lines : $this->withBankAnalytic($supplierId, $tx, $lines);
        $liveEntryId = $reviewOnly ? null : $this->liveEntryMatching($supplierId, $txId, $postedLines);
        if ($liveEntryId !== null) {
            // 'posted' (ne 'skipped') — volající se ptá „ať je tahle tx zaúčtovaná takhle",
            // a ona je. postMatched() jinak vrátí null, což SampleDataGenerator bere jako
            // chybu, a FE by ukázal matoucí toast „spárováno, ale nezaúčtováno".
            // Podpis zápisu dimenze nezná: přepárování na jinou fakturu se stejnou částkou
            // nechá zápis být, dimenze nové faktury se proto dorovnají zvlášť.
            $this->posting->restampDimensions($supplierId, 'bank', $txId);
            $this->afterCardBankPosted($supplierId, $txId, $userId);
            $this->afterAdvancePaymentChanged($supplierId, $txId, $userId);
            return ['action' => 'posted', 'reason' => 'already_posted', 'entry_id' => $liveEntryId];
        }

        if ($this->policy !== null && !$activationBackfill) {
            // Podezření na DVOJÍ ÚHRADU (stejný VS i částka v okně 10 dní) se musí dostat
            // k člověku i u prokazatelně spárované platby — proto jde vlastním kanálem
            // (`duplicateSuspect` → needs_input), zatímco vybočení částky z historie
            // protistrany (`amount_zscore`) u jistoty 1.00 automatiku neblokuje, viz
            // AutoPostingPolicyService::decide().
            $codes = $this->anomalyCodes($supplierId, $tx);
            $anomaly = $codes !== [];
            $policy = $this->policy->decide($supplierId, new PolicyInput(
                OperationType::BANK_PAYMENT_MATCHED,
                'payment_match',
                1.00,
                round($debitTotal, 2),
                $this->effectiveCurrency($tx),
                (string) $tx['posted_at'],
                $debitCode,
                $creditCode,
                duplicateSuspect: in_array('duplicate_payment', $codes, true),
                anomaly: $anomaly,
            ));
            if ($policy->decision === 'skip') {
                return ['action' => 'skipped', 'reason' => 'policy_off'];
            }
            if ($policy->decision !== 'auto') {
                $result = $this->paymentMatchSuggestion(
                    $supplierId, $tx, $policy->note ?? 'policy_suggest',
                    $reviewOnly || !empty($build['preserve_existing']) ? [$debitCode, $creditCode, $debitTotal] : null,
                );
                if ($anomaly) {
                    $this->anomalies?->recordDegraded($supplierId);
                }
                return $result;
            }
        }
        if ($reviewOnly) {
            return $this->paymentMatchSuggestion($supplierId, $tx, null, [$debitCode, $creditCode, $debitTotal]);
        }

        $postedAt = (string) $tx['posted_at'];
        try {
            $period = $this->periods->ensureOpenPeriodFor($supplierId, $postedAt, forPosting: !$activationBackfill);
            if (($period['status'] ?? 'open') !== 'open') {
                return $this->paymentMatchSuggestion($supplierId, $tx, 'period_closed');
            }

            // Náhled výš kartu ani analytiku nezakládá (jen spočítá, co by vzniklo). Teď se
            // účtuje, takže se při sestavení řádků mohou založit.
            if ($this->cardClearingFor($supplierId, $tx, false) !== null) {
                $postedLines = $this->withBankAnalytic($supplierId, $tx, $this->buildMatched($supplierId, $tx, null, true)['lines']);
            }
            // Úhrada dokladu není použití pravidla: přepisuje-li zápis pohybu zaúčtovaného
            // pravidlem, dimenze pravidla z pohybu zmizí. Savepoint je vrátí, když zápis selže.
            $entryId = (new DimensionPeriodGuard($this->db))->transaction(function () use ($supplierId, $txId, $postedLines, $postedAt, $tx, $userId): int {
                (new BankRuleDimensions($this->db))->clearFromTransaction($supplierId, $txId);
                return $this->posting->postDocument($supplierId, 'bank', $txId, $postedLines, [
                    'entry_date'    => $postedAt,
                    'document_date' => $postedAt,
                    'description'   => $this->entryDescription($tx),
                    'posted'        => true,
                    'user_id'       => $userId,
                    'posted_by'     => $userId,
                ]);
            });
        } catch (PostingException $e) {
            if (in_array($e->errorCode, ['period_before_start', 'period_after_horizon', 'period_gap'], true)) {
                return $this->paymentMatchSuggestion($supplierId, $tx, $e->errorCode);
            }
            if (in_array($e->errorCode, ['period_not_open', 'no_accounting_period', 'entry_reversed'], true)) {
                return $this->paymentMatchSuggestion($supplierId, $tx, 'period_closed');
            }
            throw $e;
        }

        // Úspěšný (re)zápis → pending i auto_posted suggestion řádky tx superseded (H3).
        $this->suggestions->supersedeMatchedForTx($supplierId, $txId);
        $this->suggestions->createAutoPosted([
            'supplier_id'         => $supplierId,
            'bank_transaction_id' => $txId,
            'rule_id'             => null,
            'source'              => 'payment_match',
            'debit_account_code'  => $debitCode,
            'credit_account_code' => $creditCode,
            'amount'              => round($debitTotal, 2),
            'description'         => $this->entryDescription($tx),
            'journal_entry_id'    => $entryId,
            'confidence'          => 1.00,
            'operation_type'      => OperationType::BANK_PAYMENT_MATCHED,
        ]);
        $this->activity->log(
            'bank_match.auto_posted',
            $userId,
            'bank_transaction',
            $txId,
            ['journal_entry_id' => $entryId],
            supplierId: $supplierId,
        );
        $this->afterCardBankPosted($supplierId, $txId, $userId);
        $this->afterAdvancePaymentChanged($supplierId, $txId, $userId);
        return ['action' => 'posted', 'reason' => 'matched', 'entry_id' => $entryId];
    }

    /**
     * @param array<string,mixed> $tx
     * @return array{lines:list<array<string,mixed>>}
     */
    private function buildMatched(
        int $supplierId, array $tx, ?string $cashAccount = null, bool $createCard = false, ?float $postedPaymentRate = null,
    ): array
    {
        // Bankovní zápis platby kartou v režimu mezičlenu (378.x/221). Vypořádání s dokladem
        // staví tatáž funkce níž s $cashAccount = analytika mezičlenu místo banky.
        // $createCard = true jen těsně před skutečným zaúčtováním; náhledy a návrhy nezapisují.
        if ($cashAccount === null) {
            $card = $this->cardClearingFor($supplierId, $tx, $createCard);
            if ($card !== null) {
                return ['lines' => $this->cardBankLines($supplierId, $tx, $card['code'])];
            }
        }
        $this->assertAllocationsSettledByBank((int) $tx['id']);
        $isForeign = $this->effectiveCurrency($tx) !== 'CZK';
        if ((float) $tx['amount'] > 0) {
            return $isForeign
                ? $this->buildIncomingMatchedFx($supplierId, $tx, $cashAccount, $postedPaymentRate)
                : $this->buildIncomingMatched($supplierId, $tx, $cashAccount);
        }
        return $isForeign
            ? $this->buildOutgoingMatchedFx($supplierId, $tx, $cashAccount, $postedPaymentRate)
            : $this->buildOutgoingMatched($supplierId, $tx, $cashAccount);
    }

    /**
     * @param array<string,mixed> $tx
     * @return array{lines:list<array{account_code:string, side:string, amount:float}>}
     */
    private function buildIncomingMatched(int $supplierId, array $tx, ?string $cashAccount = null): array
    {
        $txId = (int) $tx['id'];
        $absAmount = round(abs((float) $tx['amount']), 2);

        // Alokace z invoice_payments (idempotentně přes bank_transaction_id).
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, invoice_id, amount FROM invoice_payments WHERE bank_transaction_id = ?'
        );
        $stmt->execute([$txId]);
        $allocations = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $purchaseRefunds = $this->db->pdo()->prepare(
            'SELECT purchase_invoice_id, amount FROM payment_matches
              WHERE bank_transaction_id = ? AND purchase_invoice_id IS NOT NULL'
        );
        $purchaseRefunds->execute([$txId]);
        $purchaseRefundAllocations = $purchaseRefunds->fetchAll(PDO::FETCH_ASSOC) ?: [];

        // Legacy fallback matched_invoice_id (M1).
        $usedFallback = false;
        if ($allocations === [] && $tx['matched_invoice_id'] !== null) {
            $inv = $this->loadInvoice($supplierId, (int) $tx['matched_invoice_id']);
            if ($inv !== null && (string) $inv['status'] === 'paid') {
                // paid ∧ žádný invoice_payments řádek → člověk ověří (přeplatek?).
                throw new PostingException('already_paid_verify', 'Faktura je označená jako uhrazená bez evidované platby.');
            }
            $allocations = [['invoice_id' => (int) $tx['matched_invoice_id'], 'amount' => $absAmount]];
            $usedFallback = true;
        }
        if ($allocations === [] && $purchaseRefundAllocations === []) {
            throw new PostingException('document_not_posted', 'Spárovaná příchozí platba nemá alokaci na fakturu.');
        }
        $this->assertInvoicesNotOverpaid($supplierId, $allocations, $usedFallback);

        $rule = $this->postingRules->resolve($supplierId, 'payment.receivable.bank');
        $bankAcc = $cashAccount ?? ($rule['debit_account_code'] ?? '221');
        $receivable = $rule['credit_account_code'] ?? '311';

        // CZK pohyb proti jedné cizoměnové vydané faktuře má dvě peněžní
        // hodnoty: skutečnou CZK částku banky a alokaci v měně faktury.
        // Saldokonto proto odúčtujeme kurzem předpisu a rozdíl vedeme na 563/663.
        if (count($allocations) === 1 && $purchaseRefundAllocations === []) {
            $invoiceId = (int) $allocations[0]['invoice_id'];
            $invoice = $this->loadInvoice($supplierId, $invoiceId);
            if ($invoice !== null && FxPaymentSettlement::isCzkPaymentOfForeignInvoice(
                $this->effectiveCurrency($tx),
                (string) $invoice['currency'],
            )) {
                return $this->buildIncomingCzkFx(
                    $supplierId,
                    $tx,
                    $invoiceId,
                    (float) $allocations[0]['amount'],
                    (string) $receivable,
                    (string) $bankAcc,
                    isset($allocations[0]['id']) ? (int) $allocations[0]['id'] : null,
                );
            }
        }

        $texts = $this->paymentTexts($supplierId, (string) ($tx['posted_at'] ?? ''),
            array_map(static fn (array $a): array => ['invoice', (int) $a['invoice_id']], $allocations),
            array_map(static fn (array $a): array => ['purchase_invoice', (int) $a['purchase_invoice_id']], $purchaseRefundAllocations),
        );
        $lines = [$this->line($bankAcc, 'debit', $absAmount)];
        $allocSum = 0.0;
        foreach ($allocations as $a) {
            $invId = (int) $a['invoice_id'];
            $counter = $this->incomingCounterAccount($supplierId, $invId, $receivable);
            $alloc = round((float) $a['amount'], 2);
            $allocSum += $alloc;
            $lines[] = $this->line($counter, 'credit', $alloc) + self::textOf($texts, 'invoice', $invId);
        }
        foreach ($purchaseRefundAllocations as $a) {
            $pfId = (int) $a['purchase_invoice_id'];
            $counter = $this->incomingPurchaseRefundCounter($supplierId, $pfId);
            $alloc = round((float) $a['amount'], 2);
            $allocSum += $alloc;
            $lines[] = $this->line($counter, 'credit', $alloc) + self::textOf($texts, 'purchase_invoice', $pfId);
        }

        $this->appendRounding($lines, $absAmount - round($allocSum, 2), $supplierId, (string) $tx['posted_at']);
        return ['lines' => $lines];
    }

    /**
     * Pojistka proti dvojímu odúčtování 311: na pohyb smí být navázaná jen platba, kterou
     * párování banky navázat smí ({@see InvoicePaymentService::bankReconcilableSql()}).
     * Platbu ze zápočtu dobropisu, zápočtu proti účtu, vzájemného zápočtu nebo pokladny
     * už saldokonto vyrovnalo jinou cestou. Bankovní zápis by ji odúčtoval podruhé,
     * proto pohyb jde ke kontrole.
     */
    private function assertAllocationsSettledByBank(int $txId): void
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT COUNT(*) FROM invoice_payments p
              WHERE p.bank_transaction_id = ?
                AND NOT ' . InvoicePaymentService::bankSettleableSql('p')
        );
        $stmt->execute([$txId]);
        if ((int) $stmt->fetchColumn() > 0) {
            throw new PostingException(
                'overpaid_verify',
                'Pohyb je navázaný na úhradu vyrovnanou zápočtem nebo pokladnou — ověřte, zda nejde o dvojí úhradu.',
            );
        }
    }

    /**
     * Pojistka proti dvojí úhradě: když evidované platby faktury přesahují částku
     * k úhradě, úhrada se neúčtuje automaticky (druhý zápis 221/311 by odúčtoval
     * pohledávku podruhé), ale skončí v návrhu ke kontrole. Alokace z párování bez
     * evidované platby (fallback) se k platbám přičte — faktura, kterou už kryjí
     * jiné platby, pak neprojde ani tudy.
     *
     * @param list<array<string,mixed>> $allocations
     */
    private function assertInvoicesNotOverpaid(int $supplierId, array $allocations, bool $fallback): void
    {
        $tolerance = self::ROUNDING_TOLERANCE_CENTS / 100;
        $stmt = $this->db->pdo()->prepare(
            "SELECT i.amount_to_pay,
                    (SELECT COALESCE(SUM(p.amount), 0) FROM invoice_payments p WHERE p.invoice_id = i.id) AS paid
               FROM invoices i
              WHERE i.id = ? AND i.supplier_id = ? AND i.invoice_type IN ('invoice', 'proforma')"
        );
        foreach ($allocations as $a) {
            $invoiceId = (int) $a['invoice_id'];
            $stmt->execute([$invoiceId, $supplierId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                continue;
            }
            $due = max(0.0, (float) $row['amount_to_pay']);
            $paid = (float) $row['paid'];
            if ($fallback) {
                $overpaid = $a['amount'] === null
                    ? $paid >= $due - $tolerance
                    : $paid + (float) $a['amount'] > $due + $tolerance;
            } else {
                $overpaid = $paid > $due + $tolerance;
            }
            if ($overpaid) {
                throw new PostingException(
                    'overpaid_verify',
                    'Faktura #' . $invoiceId . ' má evidované platby vyšší než částku k úhradě — ověřte, zda nejde o dvojí úhradu.',
                );
            }
        }
    }

    /**
     * CZK úhrada jedné cizoměnové vydané faktury. Bankovní noha zůstává
     * ve skutečné CZK částce, zatímco 311 se odúčtuje v CZK hodnotě alokace
     * podle kurzu předpisu. Rozdíl je realizovaný kurzový výsledek 563/663.
     * Podmínkou je kladná alokace v měně dokladu a odúčtovatelný předpis.
     *
     * @return array{lines:list<array<string,mixed>>}
     */
    private function buildIncomingCzkFx(
        int $supplierId,
        array $tx,
        int $invoiceId,
        float $foreignAmount,
        string $receivable,
        string $bankAcc,
        ?int $paymentId,
    ): array {
        $invoice = $this->loadInvoice($supplierId, $invoiceId);
        if (($invoice['invoice_type'] ?? '') === 'proforma') {
            throw new PostingException('cross_currency', 'Korunová úhrada cizoměnové proformy vyžaduje ruční ověření.');
        }
        if ($invoice === null
            || (string) $invoice['currency'] === FxPaymentSettlement::LOCAL_CURRENCY
            || $foreignAmount <= 0.0
        ) {
            throw new PostingException('fx_not_supported', 'Křížovou měnu této vydané faktury nelze automaticky zaúčtovat.');
        }

        $saldo = $this->predpisSaldo($supplierId, $this->predpis(
            $supplierId, 'invoice', $invoiceId, false,
            'Vydaná faktura #' . $invoiceId . ' nemá zaúčtovaný předpis.',
        ), $receivable);
        $rate = $this->predpisFxRate($supplierId, $saldo, $invoice);
        $foreign = round($foreignAmount, 2);
        $predpisCzk = $this->incomingPredpisAmount($supplierId, $invoice, $foreign, $rate, $paymentId, $saldo, (string) $tx['posted_at']);
        $bankCzk = round(abs((float) $tx['amount']), 2);

        $lines = [
            $this->line($bankAcc, 'debit', $bankCzk),
            $this->withFxTrace(
                $this->line($saldo['code'], 'credit', $predpisCzk),
                (string) $invoice['currency'],
                $rate,
                $foreign,
            ),
        ];
        $this->appendFxDifference($lines, $supplierId, (string) $tx['posted_at'], 0.0, true);
        return ['lines' => $lines];
    }

    /**
     * @param array<string,mixed> $tx
     * @return array{lines:list<array{account_code:string, side:string, amount:float}>}
     */
    private function buildIncomingFeeGap(int $supplierId, array $tx, float $feeAmount): array
    {
        if ((float) $tx['amount'] <= 0.0 || $this->effectiveCurrency($tx) !== 'CZK' || $feeAmount <= 0.0) {
            throw new PostingException('fee_gap_not_supported', 'Poplatek lze tímto návrhem zaúčtovat jen u příchozí korunové platby.', 409);
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT invoice_id, amount FROM invoice_payments WHERE bank_transaction_id = ? ORDER BY id'
        );
        $stmt->execute([(int) $tx['id']]);
        $allocations = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($allocations === []) {
            throw new PostingException('document_not_posted', 'Platba s poplatkem nemá alokaci na vydanou fakturu.');
        }

        $net = round(abs((float) $tx['amount']), 2);
        $fee = round($feeAmount, 2);
        $gross = round(array_sum(array_map(static fn (array $row): float => (float) $row['amount'], $allocations)), 2);
        if (abs($gross - round($net + $fee, 2)) > 0.01) {
            throw new PostingException('allocation_mismatch', 'Poplatek neodpovídá rozdílu mezi platbou a alokovanými fakturami.');
        }

        $rule = $this->postingRules->resolve($supplierId, 'payment.receivable.bank');
        $bankAcc = $rule['debit_account_code'] ?? '221';
        $receivable = $rule['credit_account_code'] ?? '311';
        $lines = [
            $this->line($bankAcc, 'debit', $net),
            FxSettlementPosting::supplementaryLine(AccountRoleResolver::fromConnection($this->db)->resolve($supplierId, 'bank.fee', (string) $tx['posted_at']), 'debit', $fee),
        ];
        $texts = $this->paymentTexts($supplierId, (string) ($tx['posted_at'] ?? ''),
            array_map(static fn (array $a): array => ['invoice', (int) $a['invoice_id']], $allocations), []);
        foreach ($allocations as $allocation) {
            $counter = $this->incomingCounterAccount($supplierId, (int) $allocation['invoice_id'], $receivable);
            $lines[] = $this->line($counter, 'credit', (float) $allocation['amount'])
                + self::textOf($texts, 'invoice', (int) $allocation['invoice_id']);
        }
        return ['lines' => $lines];
    }

    /**
     * @param array<string,mixed> $tx
     * @return array{lines:list<array{account_code:string, side:string, amount:float}>}
     */
    private function buildOutgoingMatched(int $supplierId, array $tx, ?string $cashAccount = null): array
    {
        $txId = (int) $tx['id'];
        $absAmount = round(abs((float) $tx['amount']), 2);

        $stmt = $this->db->pdo()->prepare(
            'SELECT pm.id, pm.invoice_id, pm.purchase_invoice_id, pm.amount,
                    pi.document_kind AS purchase_document_kind,
                    pi.status AS purchase_status,
                    pi.exchange_rate AS purchase_exchange_rate,
                    pi.amount_to_pay AS purchase_amount_to_pay,
                    cur.code AS purchase_currency
               FROM payment_matches pm
          LEFT JOIN purchase_invoices pi
                 ON pi.id = pm.purchase_invoice_id AND pi.supplier_id = pm.supplier_id
          LEFT JOIN currencies cur ON cur.id = pi.currency_id
              WHERE pm.bank_transaction_id = ? AND pm.supplier_id = ?
           ORDER BY pm.id
              FOR UPDATE'
        );
        $stmt->execute([$txId, $supplierId]);
        $allocations = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($allocations === []) {
            throw new PostingException('document_not_posted', 'Spárovaná odchozí platba nemá alokaci na přijatou fakturu.');
        }

        $rule = $this->postingRules->resolve($supplierId, 'payment.payable.bank');
        $payable = $rule['debit_account_code'] ?? '321';
        $bankAcc = $cashAccount ?? ($rule['credit_account_code'] ?? '221');

        if (count($allocations) > 1 && array_all(
            $allocations,
            static fn (array $allocation): bool => $allocation['invoice_id'] === null
                && $allocation['purchase_invoice_id'] !== null
                && strtoupper((string) ($allocation['purchase_currency'] ?? '')) !== ''
                && strtoupper((string) $allocation['purchase_currency']) !== FxPaymentSettlement::LOCAL_CURRENCY,
        )) {
            return $this->buildOutgoingCzkMultiFx(
                $supplierId,
                $tx,
                $allocations,
                (string) $payable,
                (string) $bankAcc,
            );
        }

        // Karetní platba z CZK účtu za cizoměnovou službu: payment_matches.amount je
        // částka transakce v CZK, zatímco závazek se musí odúčtovat v CZK hodnotě
        // předpisu cizoměnové faktury. Existující 1:1 párování je autoritativní;
        // rozdíl bankovní částky proti předpisu je kurzový výsledek 563/663.
        if (count($allocations) === 1 && $allocations[0]['purchase_invoice_id'] !== null) {
            $purchase = $this->loadPurchase($supplierId, (int) $allocations[0]['purchase_invoice_id']);
            if ($purchase !== null && (string) $purchase['currency'] !== 'CZK') {
                return $this->buildOutgoingCzkCardFx(
                    $supplierId,
                    $tx,
                    (int) $allocations[0]['purchase_invoice_id'],
                    (string) $payable,
                    (string) $bankAcc,
                );
            }
        }

        $texts = $this->paymentTexts($supplierId, (string) ($tx['posted_at'] ?? ''),
            array_map(static fn (array $a): array => ['purchase_invoice', (int) $a['purchase_invoice_id']],
                array_values(array_filter($allocations, static fn (array $a): bool => $a['invoice_id'] === null))),
            array_map(static fn (array $a): array => ['invoice', (int) $a['invoice_id']],
                array_values(array_filter($allocations, static fn (array $a): bool => $a['invoice_id'] !== null))),
        );
        $lines = [];
        $allocSum = 0.0;
        foreach ($allocations as $a) {
            if (self::isForeignAdvanceAllocation($a)) {
                $alloc = round((float) $a['amount'], 2);
                $allocSum += $alloc;
                $lines[] = $this->foreignAdvanceLine($supplierId, $tx, (int) $a['purchase_invoice_id'], $alloc, (int) $a['id'])
                    + self::textOf($texts, 'purchase_invoice', (int) $a['purchase_invoice_id']);
                continue;
            }
            $counter = $a['invoice_id'] !== null
                ? $this->outgoingIssuedRefundCounter($supplierId, (int) $a['invoice_id'])
                : $this->outgoingCounterAccount($supplierId, (int) $a['purchase_invoice_id'], $payable);
            $alloc = round((float) $a['amount'], 2);
            $allocSum += $alloc;
            $lines[] = $this->line($counter, 'debit', $alloc) + ($a['invoice_id'] !== null
                ? self::textOf($texts, 'invoice', (int) $a['invoice_id'])
                : self::textOf($texts, 'purchase_invoice', (int) $a['purchase_invoice_id']));
        }
        $lines[] = $this->line($bankAcc, 'credit', $absAmount);

        // diff = ΣMD − ΣD = allocSum − absAmount; záporné → 548 (odchozí náklad).
        $this->appendRounding($lines, round($allocSum, 2) - $absAmount, $supplierId, (string) $tx['posted_at']);
        return ['lines' => $lines];
    }

    /**
     * CZK úhrada více cizoměnových přijatých faktur. Alokace v payment_matches nesou
     * rozpad skutečné CZK částky pohybu; nominál saldokonta se pro každý doklad bere
     * z jeho celého zbytku a kurzu zaúčtovaného předpisu. Záloha předpis nemá: dostane
     * svou korunovou alokaci na účet zálohy ({@see foreignAdvanceLine()}).
     *
     * @param array<string,mixed> $tx
     * @param list<array<string,mixed>> $allocations
     * @return array{lines:list<array<string,mixed>>}
     */
    private function buildOutgoingCzkMultiFx(
        int $supplierId,
        array $tx,
        array $allocations,
        string $payable,
        string $bankAcc,
    ): array {
        $bankCzk = round(abs((float) $tx['amount']), 2);
        $allocatedCzk = round(array_sum(array_map(
            static fn (array $allocation): float => round((float) $allocation['amount'], 2),
            $allocations,
        )), 2);
        if (abs($allocatedCzk - $bankCzk) >= 0.005) {
            throw new PostingException('allocation_mismatch', 'Rozpad korunové platby neodpovídá částce bankovní transakce.');
        }

        $texts = $this->paymentTexts($supplierId, (string) ($tx['posted_at'] ?? ''),
            array_map(static fn (array $a): array => ['purchase_invoice', (int) $a['purchase_invoice_id']], $allocations), []);
        $lines = [];
        foreach ($allocations as $allocation) {
            $purchaseId = (int) $allocation['purchase_invoice_id'];
            $foreign = round((float) ($allocation['purchase_amount_to_pay'] ?? 0.0), 2);
            $currency = strtoupper((string) ($allocation['purchase_currency'] ?? ''));
            if (self::isForeignAdvanceAllocation($allocation)) {
                $lines[] = $this->foreignAdvanceLine($supplierId, $tx, $purchaseId, round((float) $allocation['amount'], 2), (int) $allocation['id'])
                    + self::textOf($texts, 'purchase_invoice', $purchaseId);
                continue;
            }
            if (!PurchasePaymentKinds::allowsCrossCurrency((string) ($allocation['purchase_document_kind'] ?? ''))
                || !in_array((string) ($allocation['purchase_status'] ?? ''), ['booked', 'paid'], true)
                || $currency === ''
                || $currency === FxPaymentSettlement::LOCAL_CURRENCY
                || $foreign <= 0.0
            ) {
                throw new PostingException('fx_not_supported', 'Křížovou měnu přijaté faktury #' . $purchaseId . ' nelze automaticky zaúčtovat.');
            }

            $saldo = $this->predpisSaldo($supplierId, $this->predpis(
                $supplierId, 'purchase_invoice', $purchaseId, true,
                'Přijatá faktura #' . $purchaseId . ' nemá zaúčtovaný předpis.',
            ), $this->purchasePayable($supplierId, $purchaseId, $payable));
            $rate = $this->predpisFxRate($supplierId, $saldo, [
                'exchange_rate' => $allocation['purchase_exchange_rate'] ?? null,
            ]);
            $czk = $this->fxSettlement()->carryingAmount($supplierId, $saldo, 'purchase_invoice', $purchaseId,
                (string) $tx['posted_at'], $foreign, 0.0, $foreign, FxPaymentSettlement::expectedLocalAmount($foreign, $rate));
            $lines[] = $this->withFxTrace(
                $this->line($saldo['code'], 'debit', $czk),
                $currency,
                $rate,
                $foreign,
            ) + self::textOf($texts, 'purchase_invoice', $purchaseId);
        }
        $lines[] = $this->line($bankAcc, 'credit', $bankCzk);
        $this->appendFxDifference($lines, $supplierId, (string) $tx['posted_at'], 0.0, false);
        return ['lines' => $lines];
    }

    /**
     * CZK karetní/bankovní úhrada jedné cizoměnové přijaté faktury. Částka 321 se
     * bere ze zbytku dokladu v cizí měně a kurzu předpisu, bankovní noha je skutečně
     * odepsaná CZK částka.
     * Rozdíl je kurzový zisk/ztráta; nejde o haléřové dorovnání 548/648. Doklad
     * musí mít vlastní splatný závazek. Záloha předpis nemá, kurzový rozdíl úhrady
     * proto nevzniká: účet zálohy dostane skutečně odepsané koruny ({@see foreignAdvanceLine()}).
     *
     * @return array{lines:list<array{account_code:string, side:string, amount:float}>}
     */
    private function buildOutgoingCzkCardFx(
        int $supplierId,
        array $tx,
        int $purchaseId,
        string $payable,
        string $bankAcc,
    ): array {
        $purchase = $this->loadPurchase($supplierId, $purchaseId);
        if (($purchase['document_kind'] ?? '') === 'advance') {
            $bankCzk = round(abs((float) $tx['amount']), 2);
            $texts = $this->paymentTexts($supplierId, (string) ($tx['posted_at'] ?? ''), [['purchase_invoice', $purchaseId]], []);
            return ['lines' => [
                $this->foreignAdvanceLine($supplierId, $tx, $purchaseId, $bankCzk)
                    + self::textOf($texts, 'purchase_invoice', $purchaseId),
                $this->line($bankAcc, 'credit', $bankCzk),
            ]];
        }
        if ($purchase === null
            || (string) $purchase['currency'] === 'CZK'
            || !PurchasePaymentKinds::allowsCrossCurrency((string) $purchase['document_kind'])
            || (float) ($purchase['amount_to_pay'] ?? 0) <= 0.0
        ) {
            throw new PostingException('fx_not_supported', 'Křížovou měnu této přijaté faktury nelze automaticky zaúčtovat.');
        }

        $saldo = $this->predpisSaldo($supplierId, $this->predpis(
            $supplierId, 'purchase_invoice', $purchaseId, false,
            'Přijatá faktura #' . $purchaseId . ' nemá zaúčtovaný předpis.',
        ), $this->purchasePayable($supplierId, $purchaseId, $payable));
        $rate = $this->predpisFxRate($supplierId, $saldo, $purchase);
        $bankCzk = round(abs((float) $tx['amount']), 2);
        if (strtoupper((string) ($tx['original_currency'] ?? '')) === strtoupper((string) $purchase['currency'])
            && abs((float) ($tx['original_amount'] ?? 0)) >= 0.005
        ) {
            return $this->buildOutgoingCzkOriginalFx($supplierId, $tx, $purchase, $saldo, $rate, $bankAcc);
        }
        // Odúčtovat se smí jen ZBYTEK dokladu (bez tohoto pohybu) a jen když ho korunová
        // platba v kurzové toleranci pokryje. Menší platba je částečná úhrada: ruční
        // párování doklad nechá otevřený ({@see FxPaymentSettlement::settlesRemaining()})
        // a SSOT {@see PurchaseSettledExpr::bankAmountSql()} ji počítá přepočtem, takže
        // odúčtovat celý nominál s rozdílem na 563 by 321 uzavřelo dřív než doklad a
        // „Vyrovnat zbytek" by závazek odúčtoval podruhé. Totéž u druhé platby už
        // uhrazeného dokladu. Obojí jde k ručnímu ověření, stejně jako příchozí křížová měna.
        $settled = PurchaseSettledExpr::settled('pi', excludeBankTransactionId: (int) $tx['id']);
        $remainingStmt = $this->db->pdo()->prepare(
            "SELECT pi.amount_to_pay - ({$settled}) FROM purchase_invoices pi WHERE pi.id = ? AND pi.supplier_id = ?"
        );
        $remainingStmt->execute([$purchaseId, $supplierId]);
        $foreign = round((float) $remainingStmt->fetchColumn(), 2);
        $docRate = (float) ($purchase['exchange_rate'] ?? 0) > 0.0 ? (float) $purchase['exchange_rate'] : $rate;
        if ($foreign <= 0.005
            || !FxPaymentSettlement::isFullCzkSettlement(
                $bankCzk,
                $foreign,
                (string) $purchase['currency'],
                $docRate,
                FxPaymentSettlement::LOCAL_CURRENCY,
                ($tx['card_last4'] ?? null) !== null,
            )
        ) {
            throw new PostingException(
                'cross_currency',
                'Korunová platba nepokrývá zbytek cizoměnové přijaté faktury #' . $purchaseId . ' v kurzové toleranci — vyžaduje ruční ověření.',
            );
        }
        $predpisCzk = $this->fxSettlement()->carryingAmount($supplierId, $saldo, 'purchase_invoice', $purchaseId,
            (string) $tx['posted_at'], (float) $purchase['amount_to_pay'], (float) $purchase['amount_to_pay'] - $foreign,
            $foreign, round($foreign * $rate, 2));

        $lines = [
            $this->withFxTrace(
                $this->line($saldo['code'], 'debit', $predpisCzk),
                (string) $purchase['currency'],
                $rate,
                $foreign,
            ),
            $this->line($bankAcc, 'credit', $bankCzk),
        ];
        $this->appendFxDifference($lines, $supplierId, (string) $tx['posted_at'], 0.0, false);
        return ['lines' => $lines];
    }

    /** Nejvyšší odchylka korunové částky od původní částky přepočtené kurzem dokladu. */
    private const ORIGINAL_FX_MAX_DEVIATION_PCT = 0.25;

    /**
     * Korunová platba cizoměnové přijaté faktury, u které banka uvádí původní částku
     * v měně dokladu (karta 5,00 USD z korunového účtu). Ta je skutečná úhrada v měně
     * dokladu, takže platba smí být i dílčí: 321 se odúčtuje původní částkou kurzem
     * předpisu, 221 skutečně odepsanými korunami a rozdíl je kurzový zisk/ztráta 563/663.
     *
     * Koruny 321 se počítají postupně v pořadí plateb (datum, id pohybu): díl je rozdíl
     * zaokrouhlených kumulativních částek, takže všechny dílčí úhrady dají dohromady
     * přesně korunovou hodnotu předpisu a závazek se uzavře bez haléřového zbytku.
     *
     * Platbu nad zbytek dokladu a hrubý nesoulad korun s původní částkou nechává
     * k ručnímu ověření (`cross_currency`).
     *
     * @param array<string,mixed> $tx
     * @param array<string,mixed> $purchase
     * @param array{code:string, entry_ids:list<int>, fx_rate:?float, opening?:bool} $saldo
     * @return array{lines:list<array<string,mixed>>}
     */
    private function buildOutgoingCzkOriginalFx(
        int $supplierId,
        array $tx,
        array $purchase,
        array $saldo,
        float $rate,
        string $bankAcc,
    ): array {
        $purchaseId = (int) $purchase['id'];
        $txId = (int) $tx['id'];
        $currency = strtoupper((string) $purchase['currency']);
        $bankCzk = round(abs((float) $tx['amount']), 2);
        $paid = round(abs((float) $tx['original_amount']), 2);
        $due = round((float) $purchase['amount_to_pay'], 2);

        $settled = PurchaseSettledExpr::settled('pi', excludeBankTransactionId: $txId);
        $later = PurchaseSettledExpr::bankAmountSql('lpm', 'lbt', 'lbs', 'pi', 'ldc');
        $stmt = $this->db->pdo()->prepare(
            "SELECT ({$settled}) AS settled,
                    COALESCE((SELECT SUM({$later})
                                FROM payment_matches lpm
                                JOIN bank_transactions lbt ON lbt.id = lpm.bank_transaction_id
                                JOIN bank_statements lbs ON lbs.id = lbt.statement_id
                                JOIN currencies ldc ON ldc.id = pi.currency_id
                               WHERE lpm.supplier_id = pi.supplier_id AND lpm.purchase_invoice_id = pi.id
                                 AND lpm.bank_transaction_id <> ?
                                 AND (lbt.posted_at > ? OR (lbt.posted_at = ? AND lbt.id > ?))), 0) AS later
               FROM purchase_invoices pi
              WHERE pi.id = ? AND pi.supplier_id = ?"
        );
        $stmt->execute([$txId, (string) $tx['posted_at'], (string) $tx['posted_at'], $txId, $purchaseId, $supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: ['settled' => 0, 'later' => 0];
        $remaining = round($due - (float) $row['settled'], 2);
        $before = max(0.0, round((float) $row['settled'] - (float) $row['later'], 2));

        if ($remaining <= 0.005 || $paid > $remaining + 0.005) {
            throw new PostingException(
                'cross_currency',
                'Platba ' . number_format($paid, 2, '.', '') . ' ' . $currency . ' převyšuje zbytek přijaté faktury #' . $purchaseId . ' - vyžaduje ruční ověření.',
            );
        }
        $expected = FxPaymentSettlement::expectedLocalAmount($paid, $rate);
        if ($expected <= 0.0 || abs($bankCzk - $expected) / $expected > self::ORIGINAL_FX_MAX_DEVIATION_PCT) {
            throw new PostingException(
                'cross_currency',
                'Korunová částka platby neodpovídá původní částce v ' . $currency . ' - vyžaduje ruční ověření.',
            );
        }

        $after = min($due, round($before + $paid, 2));
        $czk = round(round($after * $rate, 2) - round($before * $rate, 2), 2);
        $czk = $this->fxSettlement()->carryingAmount($supplierId, $saldo, 'purchase_invoice', $purchaseId,
            (string) $tx['posted_at'], $due, $before, $paid, $czk);

        $texts = $this->paymentTexts($supplierId, (string) ($tx['posted_at'] ?? ''), [['purchase_invoice', $purchaseId]], []);
        $lines = [
            $this->withFxTrace($this->line($saldo['code'], 'debit', $czk), $currency, $rate, $paid)
                + self::textOf($texts, 'purchase_invoice', $purchaseId),
            $this->line($bankAcc, 'credit', $bankCzk),
        ];
        $this->appendFxDifference($lines, $supplierId, (string) $tx['posted_at'], 0.0, false);
        return ['lines' => $lines];
    }

    /**
     * Protiúčet příchozí spárované platby (B5): proforma = inkaso přijaté zálohy 221/324
     * (proforma není daňový doklad, nemá zaúčtovaný předpis), běžná FV = saldokonto 311
     * (guard H1: CZK + zaúčtovaný nestornovaný předpis). Cizí doklad v korunové
     * hromadné alokaci vyžaduje pro každý doklad doloženou částku v jeho měně.
     */
    private function incomingCounterAccount(int $supplierId, int $invoiceId, string $receivable): string
    {
        $inv = $this->loadInvoice($supplierId, $invoiceId);
        if ($inv === null) {
            throw new PostingException('document_not_posted', 'Vydaná faktura #' . $invoiceId . ' neexistuje.');
        }
        if ((string) $inv['currency'] !== 'CZK') {
            if ((string) $inv['invoice_type'] === 'proforma') {
                throw new PostingException('cross_currency', 'Korunová úhrada cizoměnové proformy vyžaduje ruční ověření.');
            }
            throw new PostingException('fx_not_supported', 'Cizoměnovou fakturu ve smíšené korunové úhradě zaúčtujte ručně.');
        }
        if ((string) $inv['invoice_type'] === 'proforma') {
            return $this->advancePaymentAccount($supplierId, true, $invoiceId);
        }
        return $this->predpisSaldo($supplierId, $this->predpis(
            $supplierId, 'invoice', $invoiceId, false,
            'Vydaná faktura #' . $invoiceId . ' nemá zaúčtovaný předpis.',
        ), $receivable)['code'];
    }

    /**
     * Protiúčet odchozí spárované platby (B5): zálohová PF (document_kind=advance) =
     * poskytnutá záloha 314/221, běžná PF = saldokonto 321 (guard H1: CZK + zaúčtovaný
     * nestornovaný předpis). Smíšená korunová alokace může obsahovat cizí doklad
     * bez spolehlivého nominálu k odúčtování, proto zůstává k ručnímu zaúčtování.
     */
    private function outgoingCounterAccount(int $supplierId, int $pfId, string $payable): string
    {
        $pf = $this->loadPurchase($supplierId, $pfId);
        if ($pf === null) {
            throw new PostingException('document_not_posted', 'Přijatá faktura #' . $pfId . ' neexistuje.');
        }
        if ((string) $pf['currency'] !== 'CZK') {
            if ((string) $pf['document_kind'] === 'advance') {
                throw new PostingException('cross_currency', 'Korunová úhrada cizoměnové přijaté zálohy vyžaduje ruční ověření.');
            }
            throw new PostingException('fx_not_supported', 'Cizoměnovou přijatou fakturu ve smíšené korunové úhradě zaúčtujte ručně.');
        }
        // DDKP navázaný na zálohovou fakturu vlastní úhradu nemá — zaplatila se ZÁLOHA a DDKP
        // k ní jen dokládá daň (účtuje 343/314). Úhradu proto patří spárovat se zálohou;
        // jinak by vznikl fantomový zápis proti dokladu, který nemá 321 nohu.
        if ((string) $pf['document_kind'] === 'tax_document'
            && ($pf['parent_purchase_invoice_id'] ?? null) !== null
        ) {
            throw new PostingException(
                'ddkp_not_payable',
                'Daňový doklad k platbě (DDKP) #' . $pfId . ' se neplatí samostatně — úhradu spáruj se '
                    . 'zálohovou fakturou (document_kind=advance), ke které DDKP patří.',
            );
        }
        // SAMOSTATNÝ DDKP (bez zálohové faktury) naopak vlastní úhradu MÁ — je to jediný doklad,
        // který k té platbě existuje. Typicky nákup zaplacený kartou, kde prodejce vystaví
        // „daňový doklad ke dni přijaté úplaty" (§ 28/8) a fakturu na zboží pošle až s dodáním.
        // Úhrada je pak poskytnutá záloha (§ 20a/2 — daň se přiznává k přijetí úplaty), takže
        // patří na 314 stejně jako u zálohové faktury: na 314 se sejde platba (MD) i odpočet
        // DPH z DDKP (D) a zbylý základ čeká na konečnou fakturu.
        //
        // Bez téhle větve platba skončila na `ddkp_not_payable`, doklad zůstal viset a na 314
        // byl jen kredit z DPH bez protistrany.
        if ((string) $pf['document_kind'] === 'advance'
            || (string) $pf['document_kind'] === 'tax_document'
        ) {
            return $this->advancePaymentAccount($supplierId, false, $pfId);
        }
        return $this->predpisSaldo($supplierId, $this->predpis(
            $supplierId, 'purchase_invoice', $pfId, false,
            'Přijatá faktura #' . $pfId . ' nemá zaúčtovaný předpis.',
        ), $this->purchasePayable($supplierId, $pfId, $payable))['code'];
    }

    /**
     * Závazek přijatého dokladu, který úhrada odúčtuje: účet z jeho zápisu (např. 325
     * u účtenky), jinak účet z kontace úhrady ({@see PurchasePayableAccount::forPayment}).
     */
    private function purchasePayable(int $supplierId, int $pfId, string $payable): string
    {
        return (new PurchasePayableAccount($this->db))->forPayment($supplierId, $pfId, $payable);
    }

    /**
     * Aktivní předpis dokladu, proti kterému se úhrada odúčtuje ({@see FxSettlementPosting::predpis()}).
     *
     * @return array{grouped:bool, entry_ids:list<int>, doc_type:string, doc_id:int, opening?:bool}
     */
    private function predpis(int $supplierId, string $docType, int $docId, bool $requirePosted, string $notPostedMessage): array
    {
        return $this->fxSettlement()->predpis($supplierId, $docType, $docId, $requirePosted, $notPostedMessage);
    }

    /**
     * Saldokontní účet předpisu a zápisy, které ho nesou ({@see FxSettlementPosting::predpisSaldo()}).
     *
     * @param array{grouped:bool, entry_ids:list<int>, doc_type:string, doc_id:int, opening?:bool} $predpis
     * @return array{code:string, entry_ids:list<int>, fx_rate:?float, opening?:bool}
     */
    private function predpisSaldo(int $supplierId, array $predpis, string $code): array
    {
        return $this->fxSettlement()->predpisSaldo($supplierId, $predpis, $code);
    }

    private ?FxSettlementPosting $fxSettlement = null;

    /** Sdílené zaúčtování cizoměnové úhrady (banka i pokladna, {@see FxSettlementPosting}). */
    private function fxSettlement(): FxSettlementPosting
    {
        return $this->fxSettlement ??= new FxSettlementPosting($this->db, $this->postingRules, $this->journal);
    }

    /**
     * Korunová vratka přijatého dobropisu nebo přeplatku konečné faktury (vyúčtování záloh
     * s přeplatkem, `amount_to_pay` < 0: pohledávka za dodavatelem na saldokontu faktury,
     * {@see \MyInvoice\Service\PurchaseInvoice\PurchaseRefundDocument}). Cizí vratka vyžaduje doložit měnu
     * a vratkovou alokaci včetně znaménka předpisu (i červeného storna).
     */
    private function incomingPurchaseRefundCounter(int $supplierId, int $pfId): string
    {
        $pf = $this->loadPurchase($supplierId, $pfId);
        if ($pf === null) {
            throw new PostingException('document_not_posted', 'Přijatý dobropis #' . $pfId . ' neexistuje.');
        }
        // P1.15: doklad reálně existuje, jen není dobropis — platba je vratka, patří na
        // dobropis, ne na běžnou fakturu (stalo se u vratky Adaptic, bt 1171). Konečná
        // faktura se zápornou částkou k úhradě (přeplatek záloh) vratku přijmout smí.
        if ((string) $pf['document_kind'] !== 'credit_note'
            && !\MyInvoice\Service\PurchaseInvoice\PurchaseRefundDocument::isRefundDocument($pf)) {
            throw new PostingException(
                'refund_target_not_credit_note',
                'Platba je navázaná na přijatou fakturu #' . $pfId . ', ne na dobropis — vratka patří na dobropis.',
            );
        }
        if ((string) $pf['currency'] !== 'CZK') {
            throw new PostingException('fx_not_supported', 'Cizoměnová refundace dobropisu se zatím neúčtuje automaticky.');
        }
        $predpis = $this->predpis($supplierId, 'purchase_invoice', $pfId, true, 'Přijatý dobropis #' . $pfId . ' nemá zaúčtovaný předpis.');
        $rule = $this->postingRules->resolve($supplierId, 'payment.payable.bank');
        return $this->predpisSaldo($supplierId, $predpis, $this->purchasePayable($supplierId, $pfId, ($rule['debit_account_code'] ?? null) ?: '321'))['code'];
    }

    /**
     * Korunová vratka vydaného dobropisu. Vratku nelze vést běžnou FX úhradou:
     * má opačnou stranu saldokonta a alokaci v payment_matches bez měny dokladu.
     */
    private function outgoingIssuedRefundCounter(int $supplierId, int $invoiceId): string
    {
        $inv = $this->loadInvoice($supplierId, $invoiceId);
        if ($inv === null) {
            throw new PostingException('document_not_posted', 'Vydaný dobropis #' . $invoiceId . ' neexistuje.');
        }
        // P1.15: doklad reálně existuje, jen není doklad k vyplacení — platba je vratka, patří
        // na dobropis (nebo fakturu se zápornou částkou), ne na běžnou fakturu (stalo se
        // u vratky Adaptic, bt 1171). Dobropis s nekladnou částkou prochází jako dosud.
        if ((string) $inv['invoice_type'] !== 'credit_note' && !RefundDocument::isRefundDocument($inv)) {
            throw new PostingException(
                'refund_target_not_credit_note',
                'Platba je navázaná na vydanou fakturu #' . $invoiceId . ', ne na dobropis — vratka patří na dobropis.',
            );
        }
        if ((string) $inv['currency'] !== 'CZK') {
            throw new PostingException('fx_not_supported', 'Cizoměnová refundace dobropisu se zatím neúčtuje automaticky.');
        }
        $predpis = $this->predpis($supplierId, 'invoice', $invoiceId, true, 'Vydaný dobropis #' . $invoiceId . ' nemá zaúčtovaný předpis.');
        $rule = $this->postingRules->resolve($supplierId, 'payment.receivable.bank');
        return $this->predpisSaldo($supplierId, $predpis, ($rule['credit_account_code'] ?? null) ?: '311')['code'];
    }

    // ── cizoměnové spárované úhrady (B6 — kurzový rozdíl 563/663) ────────────────

    /**
     * Tolerance nealokovaného zbytku cizoměnové platby (v jednotkách cizí měny × 100).
     * Nad ní jde o přeplatek/nedoplatek, ne kurzový rozdíl → allocation_mismatch (ruční
     * zaúčtování); kurzový rozdíl sám žádný strop nemá (legitimní, ne chyba dat).
     */
    private const FX_ALLOCATION_TOLERANCE = 100;

    /**
     * Příchozí cizoměnová úhrada FV (EUR faktura, EUR platba na EUR účet): saldokonto 311
     * se odúčtuje v CZK hodnotě PŘEDPISU (cizí částka × kurz předpisu), banka 221 v CZK
     * hodnotě SKUTEČNÉ úhrady (cizí částka × kurz ČNB dne banky), rozdíl → 563 MD (ztráta) /
     * 663 D (zisk). Podporuje i částečnou / sloučenou úhradu. Přijatá záloha
     * se oceňuje kurzem platby, protože nemá předpis. FX vratka přijatého
     * dobropisu má opačnou stranu závazku a samostatnou alokaci, viz
     * {@see incomingPurchaseRefundCounter}.
     *
     * @param array<string,mixed> $tx
     * @return array{lines:list<array{account_code:string, side:string, amount:float}>}
     */
    private function buildIncomingMatchedFx(int $supplierId, array $tx, ?string $cashAccount, ?float $postedPaymentRate): array
    {
        $txId = (int) $tx['id'];
        $currency = $this->effectiveCurrency($tx);
        $absForeign = round(abs((float) $tx['amount']), 2);

        $refund = $this->db->pdo()->prepare(
            'SELECT 1 FROM payment_matches
              WHERE supplier_id = ? AND bank_transaction_id = ? AND purchase_invoice_id IS NOT NULL LIMIT 1'
        );
        $refund->execute([$supplierId, $txId]);
        if ($refund->fetchColumn() !== false) {
            throw new PostingException('fx_not_supported', 'Cizoměnovou refundaci přijatého dobropisu zaúčtujte ručně.');
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, invoice_id, amount FROM invoice_payments WHERE bank_transaction_id = ? ORDER BY id'
        );
        $stmt->execute([$txId]);
        $allocations = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $usedFallback = false;
        if ($allocations === [] && $tx['matched_invoice_id'] !== null) {
            // Parita s CZK cestou (buildIncomingMatched, M1): faktura paid bez evidované
            // platby → člověk ověří (přeplatek/duplicita). Bez guardu by fallback jiné tx
            // se stejným matched_invoice_id (idempotence je per-tx, ne per-fakturu) podruhé
            // odúčtoval 311 a rozhodil saldokonto.
            $inv = $this->loadInvoice($supplierId, (int) $tx['matched_invoice_id']);
            if ($inv !== null && (string) $inv['status'] === 'paid') {
                throw new PostingException('already_paid_verify', 'Faktura je označená jako uhrazená bez evidované platby.');
            }
            // Částku doplní až konkrétní větev (stejná měna = plná částka pohybu, CZK faktura = zbytek dluhu).
            $allocations = [['invoice_id' => (int) $tx['matched_invoice_id'], 'amount' => null]];
            $usedFallback = true;
        }
        if ($allocations === []) {
            throw new PostingException('document_not_posted', 'Spárovaná příchozí cizoměnová platba nemá alokaci na fakturu.');
        }
        $this->assertInvoicesNotOverpaid($supplierId, $allocations, $usedFallback);

        // Křížová měna: měna transakce ≠ měna faktury. Čistý případ „CZK faktura uhrazená přes
        // cizoměnový účet" (reálné inkaso AVYX — EUR na korunovou fakturu; saldokonto nativně
        // v CZK, banka v cizí měně) se zaúčtuje automaticky. Dvojí měnová konverze (faktura v
        // jiné cizí měně než úhrada) nebo směs měn → ruční ověření (blokovaný návrh).
        $class = $this->classifyIncomingFxCurrency($supplierId, $allocations, $currency);
        if ($class === 'czk_invoice') {
            return $this->buildIncomingCrossCurrencyFx($supplierId, $tx, $allocations, $currency, $absForeign, $usedFallback, $cashAccount);
        }
        if ($class === 'cross_currency') {
            throw new PostingException('cross_currency', 'Křížovou měnu (cizí úhrada × jiná cizí měna faktury) nelze zaúčtovat automaticky.');
        }

        $rule = $this->postingRules->resolve($supplierId, 'payment.receivable.bank');
        $bankAcc = $cashAccount ?? ($rule['debit_account_code'] ?? '221');
        $receivable = $rule['credit_account_code'] ?? '311';

        $paymentRate = $postedPaymentRate ?? $this->paymentRateForDay($supplierId, $currency, (string) $tx['posted_at']);
        $bankCzk = round($absForeign * $paymentRate, 2);
        $lines = [$this->withFxTrace($this->line($bankAcc, 'debit', $bankCzk), $currency, $paymentRate, $absForeign)];

        $allocForeignSum = 0.0;
        $advanceForeign = 0.0;
        foreach ($allocations as $a) {
            $invId = (int) $a['invoice_id'];
            // Fallback (bez invoice_payments) u stejnoměnové úhrady = plná částka pohybu.
            $allocForeign = $usedFallback ? $absForeign : round((float) $a['amount'], 2);
            $allocForeignSum += $allocForeign;
            [$counter, $fxRate, $amountCzk, $advance] = $this->incomingFxSaldo(
                $supplierId, $invId, $receivable, $currency, $allocForeign, $paymentRate,
                isset($a['id']) ? (int) $a['id'] : null, (string) $tx['posted_at'],
            );
            $czk = $advance
                ? $this->allocateFxAdvance($advanceForeign, $allocForeign, $paymentRate)
                : $amountCzk;
            $lines[] = $this->withFxTrace(
                $this->line($counter, 'credit', $czk),
                $currency, $fxRate, $allocForeign,
            );
        }
        $this->assertFxAllocation($absForeign, round($allocForeignSum, 2));
        $remainderCzk = $this->fxAllocationRemainder($absForeign, $allocForeignSum, $advanceForeign, $paymentRate);
        $this->appendFxDifference($lines, $supplierId, (string) $tx['posted_at'], $remainderCzk, true);
        return ['lines' => $lines];
    }

    /**
     * Klasifikace měny alokací příchozí cizoměnové úhrady vůči měně transakce:
     *   - 'same_foreign'   — všechny faktury v měně transakce (standardní B6),
     *   - 'czk_invoice'    — všechny faktury CZK (korunová faktura uhrazená cizí měnou),
     *   - 'cross_currency' — směs, nebo faktura v jiné cizí měně než úhrada (dvojí konverze)
     *                        → ruční ověření.
     *
     * @param list<array<string,mixed>> $allocations
     */
    private function classifyIncomingFxCurrency(int $supplierId, array $allocations, string $txCurrency): string
    {
        $sawSameForeign = false;
        $sawCzk = false;
        $sawOther = false;
        foreach ($allocations as $a) {
            $inv = $this->loadInvoice($supplierId, (int) $a['invoice_id']);
            if ($inv === null) {
                // Neexistující fakturu vyřeší až incomingFxSaldo (document_not_posted).
                $sawSameForeign = true;
                continue;
            }
            $c = strtoupper((string) $inv['currency']);
            if ($c === strtoupper($txCurrency)) {
                $sawSameForeign = true;
            } elseif ($c === 'CZK') {
                $sawCzk = true;
            } else {
                $sawOther = true;
            }
        }
        if ($sawOther || ($sawCzk && $sawSameForeign)) {
            return 'cross_currency';
        }
        return $sawCzk ? 'czk_invoice' : 'same_foreign';
    }

    /**
     * „CZK faktura uhrazená přes cizoměnový účet" (reálný případ AVYX — EUR inkaso na korunovou
     * fakturu 2409012). Saldokonto 311 se odúčtuje v NOMINÁLNÍ CZK hodnotě faktury (nativní,
     * bez kurzu), banka 221 v CZK hodnotě skutečné cizoměnové úhrady (cizí částka × kurz ČNB
     * dne banky), rozdíl → 563 MD (ztráta) / 663 D (zisk). Jediná noha reálně v cizí měně je
     * banka — nese cizoměnovou stopu (§4/12), symetrie s ručním zápisem i {@see buildOutgoingCzkCardFx}.
     *
     * @param array<string,mixed> $tx
     * @param list<array<string,mixed>> $allocations
     * @return array{lines:list<array{account_code:string, side:string, amount:float}>}
     */
    private function buildIncomingCrossCurrencyFx(
        int $supplierId,
        array $tx,
        array $allocations,
        string $currency,
        float $absForeign,
        bool $usedFallback,
        ?string $cashAccount = null,
    ): array {
        $rule = $this->postingRules->resolve($supplierId, 'payment.receivable.bank');
        $bankAcc = $cashAccount ?? ($rule['debit_account_code'] ?? '221');
        $receivable = $rule['credit_account_code'] ?? '311';

        $paymentRate = $this->paymentRateForDay($supplierId, $currency, (string) $tx['posted_at']);
        $bankCzk = round($absForeign * $paymentRate, 2);
        $lines = [$this->withFxTrace(
            $this->line($bankAcc, 'debit', $bankCzk),
            $currency, $paymentRate, $absForeign,
        )];

        $settledCzk = 0.0;
        foreach ($allocations as $a) {
            [$counter, $allocCzk] = $this->incomingCzkSaldo(
                $supplierId,
                (int) $a['invoice_id'],
                $receivable,
                $usedFallback ? null : ($a['amount'] ?? null),
            );
            $settledCzk += $allocCzk;
            // Saldokonto korunové faktury je nativně v CZK — žádná cizoměnová stopa.
            $lines[] = $this->line($counter, 'credit', $allocCzk);
        }

        // Pojistka: kurzový rozdíl u korunové faktury nesmí přesáhnout rozumnou odchylku od
        // skutečně inkasované částky — jinak jde spíš o špatně spárovaný doklad/přeplatek než
        // o kurzový rozdíl → ruční ověření (blokovaný návrh).
        $this->assertCrossCurrencySane($bankCzk, round($settledCzk, 2));
        $this->appendFxDifference($lines, $supplierId, (string) $tx['posted_at'], 0.0, true);
        return ['lines' => $lines];
    }

    /**
     * Saldokonto + CZK částka k odúčtování pro korunovou fakturu hrazenou cizí měnou. Guard H1
     * (zaúčtovaný nestornovaný předpis) jako u {@see incomingFxSaldo}. Proforma → ruční ověření.
     * CZK částka = evidovaná platba v měně faktury (CZK); fallback (bez evidované platby) = zbytek
     * dluhu faktury (amount_to_pay − paid_total).
     *
     * @return array{0:string, 1:float} [receivable account, CZK částka salda]
     */
    private function incomingCzkSaldo(int $supplierId, int $invoiceId, string $receivable, mixed $allocAmount): array
    {
        $inv = $this->loadInvoice($supplierId, $invoiceId);
        if ($inv === null) {
            throw new PostingException('document_not_posted', 'Vydaná faktura #' . $invoiceId . ' neexistuje.');
        }
        if (strtoupper((string) $inv['currency']) !== 'CZK') {
            throw new PostingException('cross_currency', 'Křížovou měnu faktury #' . $invoiceId . ' nelze zaúčtovat automaticky.');
        }
        if ((string) $inv['invoice_type'] === 'proforma') {
            throw new PostingException('cross_currency', 'Cizoměnová úhrada korunové proformy vyžaduje ruční ověření.');
        }
        $predpis = $this->predpis($supplierId, 'invoice', $invoiceId, false, 'Vydaná faktura #' . $invoiceId . ' nemá zaúčtovaný předpis.');
        $allocCzk = $allocAmount !== null
            ? round((float) $allocAmount, 2)
            : round((float) ($inv['amount_to_pay'] ?? 0) - (float) ($inv['paid_total'] ?? 0), 2);
        if ($allocCzk <= 0.0) {
            throw new PostingException('allocation_mismatch', 'CZK částka úhrady faktury #' . $invoiceId . ' není kladná.');
        }
        return [($predpis['opening'] ?? false) ? $this->predpisSaldo($supplierId, $predpis, $receivable)['code'] : $receivable, $allocCzk];
    }

    /**
     * Pojistka pro křížovou měnu korunové faktury: realizovaný kurzový rozdíl (|banka − saldo|)
     * nesmí přesáhnout {@see CROSS_FX_MAX_DEVIATION_PCT} inkasované částky. Nad ni jde spíš o
     * špatně spárovaný doklad/přeplatek než o legitimní kurzový pohyb → cross_currency (blokovaný
     * návrh k ručnímu ověření). Legitimní kurzový rozdíl (jednotky %) projde.
     */
    private const CROSS_FX_MAX_DEVIATION_PCT = 0.10;

    private function assertCrossCurrencySane(float $bankCzk, float $settledCzk): void
    {
        if ($settledCzk <= 0.0) {
            throw new PostingException('allocation_mismatch', 'Nulové saldo křížové úhrady.');
        }
        if (abs($bankCzk - $settledCzk) / $settledCzk > self::CROSS_FX_MAX_DEVIATION_PCT) {
            throw new PostingException(
                'cross_currency',
                'Kurzový rozdíl cizoměnové úhrady korunové faktury je nezvykle velký — vyžaduje ruční ověření.',
            );
        }
    }

    /**
     * Odchozí cizoměnová úhrada PF: saldokonto 321 se odúčtuje v CZK hodnotě předpisu,
     * banka 221 v CZK hodnotě skutečné úhrady (kurz ČNB dne banky), rozdíl → 563/663.
     * Poskytnutá záloha vzniká kurzem platby. FX vratka vydaného dobropisu
     * vyžaduje oddělené doložení alokace a předpisu, viz {@see outgoingIssuedRefundCounter}.
     *
     * @param array<string,mixed> $tx
     * @return array{lines:list<array{account_code:string, side:string, amount:float}>}
     */
    private function buildOutgoingMatchedFx(int $supplierId, array $tx, ?string $cashAccount, ?float $postedPaymentRate): array
    {
        $txId = (int) $tx['id'];
        $currency = $this->effectiveCurrency($tx);
        $absForeign = round(abs((float) $tx['amount']), 2);

        $stmt = $this->db->pdo()->prepare(
            'SELECT invoice_id, purchase_invoice_id, amount FROM payment_matches
              WHERE supplier_id = ? AND bank_transaction_id = ? ORDER BY id'
        );
        $stmt->execute([$supplierId, $txId]);
        $allocations = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if (array_any($allocations, static fn (array $a): bool => $a['invoice_id'] !== null)) {
            throw new PostingException('fx_not_supported', 'Cizoměnovou refundaci vydaného dobropisu zaúčtujte ručně.');
        }
        if ($allocations === []) {
            if ($tx['matched_invoice_id'] !== null) {
                return $this->buildOutgoingIssuedRefundFx($supplierId, $tx, $cashAccount);
            }
            throw new PostingException('document_not_posted', 'Spárovaná odchozí cizoměnová platba nemá alokaci na přijatou fakturu.');
        }

        $rule = $this->postingRules->resolve($supplierId, 'payment.payable.bank');
        $payable = $rule['debit_account_code'] ?? '321';
        $bankAcc = $cashAccount ?? ($rule['credit_account_code'] ?? '221');

        if (count($allocations) === 1) {
            $purchase = $this->loadPurchase($supplierId, (int) $allocations[0]['purchase_invoice_id']);
            $purchaseCurrency = strtoupper((string) ($purchase['currency'] ?? ''));
            if ($purchase !== null && $purchaseCurrency === 'CZK') {
                return $this->buildOutgoingForeignCzk(
                    $supplierId, $tx, $purchase, round((float) $allocations[0]['amount'], 2),
                    $bankAcc, $payable, $postedPaymentRate,
                );
            }
            if ($purchase !== null && $purchaseCurrency !== 'CZK' && $purchaseCurrency !== $currency) {
                return $this->buildOutgoingCrossCurrencyFx(
                    $supplierId, $tx, $purchase, round((float) $allocations[0]['amount'], 2),
                    (string) $payable, (string) $bankAcc,
                );
            }
        }

        $paymentRate = $postedPaymentRate ?? $this->paymentRateForDay($supplierId, $currency, (string) $tx['posted_at']);
        $bankCzk = round($absForeign * $paymentRate, 2);

        $lines = [];
        $allocForeignSum = 0.0;
        $advanceForeign = 0.0;
        foreach ($allocations as $a) {
            $pfId = (int) $a['purchase_invoice_id'];
            $allocForeign = round((float) $a['amount'], 2);
            $allocForeignSum += $allocForeign;
            [$counter, $fxRate, $amountCzk, $advance] = $this->outgoingFxSaldo(
                $supplierId, $pfId, $payable, $currency, $paymentRate, $allocForeign, $tx,
            );
            $czk = $advance
                ? $this->allocateFxAdvance($advanceForeign, $allocForeign, $paymentRate)
                : $amountCzk;
            $lines[] = $this->withFxTrace(
                $this->line($counter, 'debit', $czk),
                $currency, $fxRate, $allocForeign,
            );
        }
        $lines[] = $this->withFxTrace($this->line($bankAcc, 'credit', $bankCzk), $currency, $paymentRate, $absForeign);

        $this->assertFxAllocation($absForeign, round($allocForeignSum, 2));
        $remainderCzk = $this->fxAllocationRemainder($absForeign, $allocForeignSum, $advanceForeign, $paymentRate);
        $this->appendFxDifference($lines, $supplierId, (string) $tx['posted_at'], $remainderCzk, false);
        return ['lines' => $lines];
    }

    /** @return array{lines:list<array<string,mixed>>} */
    private function buildOutgoingForeignCzk(
        int $supplierId,
        array $tx,
        array $purchase,
        float $allocated,
        string $bankAcc,
        string $payable,
        ?float $postedPaymentRate,
    ): array {
        $purchaseId = (int) $purchase['id'];
        $foreign = round(abs((float) $tx['amount']), 2);
        $currency = $this->effectiveCurrency($tx);
        $original = strtoupper((string) ($tx['original_currency'] ?? '')) === 'CZK'
            ? round(abs((float) ($tx['original_amount'] ?? 0)), 2)
            : 0.0;
        if ($original <= 0.0 || $allocated !== $foreign) {
            throw new PostingException('cross_currency', 'Doplňte původní částku v CZK podle výpisu. Alokace musí pokrývat celý pohyb.');
        }
        $isAdvance = $purchase['document_kind'] === 'advance';
        if ((!$isAdvance && $purchase['document_kind'] !== 'invoice')
            || in_array($purchase['status'], ['draft', 'cancelled'], true)) {
            throw new PostingException('cross_currency', 'Křížová úhrada tohoto typu přijatého dokladu vyžaduje ruční ověření.');
        }

        $settled = PurchaseSettledExpr::settled('pi', excludeBankTransactionId: (int) $tx['id']);
        $remainingStmt = $this->db->pdo()->prepare(
            "SELECT pi.amount_to_pay - ({$settled}) FROM purchase_invoices pi WHERE pi.id = ? AND pi.supplier_id = ?"
        );
        $remainingStmt->execute([$purchaseId, $supplierId]);
        $remaining = round((float) $remainingStmt->fetchColumn(), 2);
        if ($original > $remaining) {
            throw new PostingException('cross_currency', 'Původní částka platby v CZK převyšuje zbývající částku dokladu.');
        }

        $date = (string) $tx['posted_at'];
        $paymentRate = $postedPaymentRate ?? $this->paymentRateForDay($supplierId, $currency, $date);
        $bankCzk = round($foreign * $paymentRate, 2);
        $this->assertCrossCurrencySane($bankCzk, $original);
        $account = $isAdvance
            ? $this->advancePaymentAccount($supplierId, false, $purchaseId)
            : $this->outgoingCounterAccount($supplierId, $purchaseId, $payable);
        $texts = $this->paymentTexts($supplierId, $date, [['purchase_invoice', $purchaseId]], []);
        $lines = [
            $this->line($account, 'debit', $original) + self::textOf($texts, 'purchase_invoice', $purchaseId),
            $this->withFxTrace($this->line($bankAcc, 'credit', $bankCzk), $currency, $paymentRate, $foreign),
        ];
        $this->appendFxDifference($lines, $supplierId, $date, 0.0, false);
        return ['lines' => $lines, 'preserve_existing' => true];
    }

    private function buildOutgoingIssuedRefundFx(int $supplierId, array $tx, ?string $cashAccount): array
    {
        $invoiceId = (int) $tx['matched_invoice_id'];
        $doc = $this->loadInvoice($supplierId, $invoiceId);
        $currency = $this->effectiveCurrency($tx);
        if ($doc === null || $doc['currency'] !== $currency || $doc['import_amount_to_pay_czk'] === null
            || !RefundDocument::isRefundDocument($doc)) {
            throw new PostingException('fx_not_supported', 'Cizoměnovou vratku nelze automaticky zaúčtovat.');
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT pm.amount, (SELECT COALESCE(SUM(prior.amount), 0) FROM payment_matches prior
                                 WHERE prior.supplier_id = pm.supplier_id AND prior.invoice_id = pm.invoice_id AND prior.id < pm.id) AS prior_amount
               FROM payment_matches pm
              WHERE pm.supplier_id = ? AND pm.bank_transaction_id = ? AND pm.invoice_id = ? AND pm.purchase_invoice_id IS NULL'
        );
        $stmt->execute([$supplierId, (int) $tx['id'], $invoiceId]);
        $payments = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($payments) !== 1) {
            throw new PostingException('allocation_mismatch', 'Cizoměnová vratka nemá jednoznačnou alokaci na vydaný doklad.');
        }
        $foreign = (float) $payments[0]['amount'];
        $bankForeign = abs((float) $tx['amount']);
        $this->assertFxAllocation($bankForeign, $foreign);

        $rule = $this->postingRules->resolve($supplierId, 'payment.receivable.bank');
        $saldo = $this->predpisSaldo($supplierId, $this->predpis(
            $supplierId, 'invoice', $invoiceId, true, 'Vydaný dobropis #' . $invoiceId . ' nemá zaúčtovaný předpis.',
        ), $rule['credit_account_code'] ?? '311');
        $rate = $this->predpisFxRate($supplierId, $saldo, $doc);
        $previous = (float) $payments[0]['prior_amount'];
        $czk = $this->fxSettlement()->carryingAmount($supplierId, $saldo, 'invoice', $invoiceId, (string) $tx['posted_at'],
            (float) $doc['amount_to_pay'], $previous, $foreign, IssuedCzkAmounts::allocated($doc, $foreign, $rate, $previous));
        $paymentRate = $this->paymentRateForDay($supplierId, $currency, (string) $tx['posted_at']);
        $lines = [
            $this->withFxTrace($this->line($saldo['code'], 'debit', $czk), $currency, $rate, $foreign),
            $this->line($cashAccount ?? ($rule['debit_account_code'] ?? '221'), 'credit', round($bankForeign * $paymentRate, 2)),
        ];
        $this->appendFxDifference($lines, $supplierId, (string) $tx['posted_at'], round(($bankForeign - $foreign) * $paymentRate, 2), false);
        return ['lines' => $lines];
    }

    /**
     * Úhrada přijaté faktury v jedné cizí měně z účtu v jiné cizí měně (dolarová služba
     * zaplacená kartou z eurového účtu). Závazek 321 se odúčtuje v nominálu zbytku dokladu
     * kurzem předpisu, banka v CZK hodnotě skutečně odepsané cizí částky kurzem dne úhrady,
     * obě nohy s cizoměnovou stopou své měny. Rozdíl je kurzový zisk/ztráta 563/663.
     *
     * Celý zbytek smí platba vypořádat jen doloženě: banka uvádí původní částku nákupu
     * v měně dokladu a ta zbytek pokrývá, nebo CZK hodnota platby leží v kurzové toleranci
     * od CZK hodnoty závazku (u karty širší). Jinak jde o částečnou nebo cizí úhradu
     * a návrh zůstane k ručnímu ověření (`cross_currency`). Záloha závazek k odúčtování
     * nemá: účet zálohy dostane korunovou hodnotu skutečné platby ({@see foreignAdvanceLine()}).
     *
     * @param array<string,mixed> $tx
     * @param array<string,mixed> $purchase
     * @return array{lines:list<array<string,mixed>>}
     */
    private function buildOutgoingCrossCurrencyFx(
        int $supplierId,
        array $tx,
        array $purchase,
        float $allocated,
        string $payable,
        string $bankAcc,
    ): array {
        $purchaseId = (int) $purchase['id'];
        $currency = $this->effectiveCurrency($tx);
        $absForeign = round(abs((float) $tx['amount']), 2);
        if ((string) $purchase['document_kind'] === 'advance') {
            $this->assertFxAllocation($absForeign, $allocated);
            $paymentRate = $this->paymentRateForDay($supplierId, $currency, (string) $tx['posted_at']);
            $bankCzk = round($absForeign * $paymentRate, 2);
            $texts = $this->paymentTexts($supplierId, (string) ($tx['posted_at'] ?? ''), [['purchase_invoice', $purchaseId]], []);
            return ['lines' => [
                $this->foreignAdvanceLine($supplierId, $tx, $purchaseId, $bankCzk)
                    + self::textOf($texts, 'purchase_invoice', $purchaseId),
                $this->withFxTrace($this->line($bankAcc, 'credit', $bankCzk), $currency, $paymentRate, $absForeign),
            ]];
        }
        if ((float) ($purchase['amount_to_pay'] ?? 0) <= 0.0) {
            throw new PostingException('fx_not_supported', 'Křížovou měnu této přijaté faktury nelze automaticky zaúčtovat.');
        }
        $this->assertFxAllocation($absForeign, $allocated);

        $saldo = $this->predpisSaldo($supplierId, $this->predpis(
            $supplierId, 'purchase_invoice', $purchaseId, false,
            'Přijatá faktura #' . $purchaseId . ' nemá zaúčtovaný předpis.',
        ), $this->purchasePayable($supplierId, $purchaseId, $payable));
        $rate = $this->predpisFxRate($supplierId, $saldo, $purchase);

        $settled = PurchaseSettledExpr::settled('pi', excludeBankTransactionId: (int) $tx['id']);
        $remainingStmt = $this->db->pdo()->prepare(
            "SELECT pi.amount_to_pay - ({$settled}) FROM purchase_invoices pi WHERE pi.id = ? AND pi.supplier_id = ?"
        );
        $remainingStmt->execute([$purchaseId, $supplierId]);
        $foreign = round((float) $remainingStmt->fetchColumn(), 2);

        $paymentRate = $this->paymentRateForDay($supplierId, $currency, (string) $tx['posted_at']);
        $bankCzk = round($absForeign * $paymentRate, 2);
        $predpisCzk = FxPaymentSettlement::expectedLocalAmount($foreign, $rate);

        $documentCurrency = strtoupper((string) $purchase['currency']);
        $original = strtoupper((string) ($tx['original_currency'] ?? '')) === $documentCurrency
            ? round(abs((float) ($tx['original_amount'] ?? 0)), 2)
            : null;
        $covers = $original !== null
            ? abs($original - $foreign) < 0.005
            : abs($bankCzk - $predpisCzk) <= FxPaymentSettlement::matchTolerance(
                $predpisCzk,
                card: ($tx['card_last4'] ?? null) !== null,
            );
        if ($foreign <= 0.005 || !$covers) {
            throw new PostingException(
                'cross_currency',
                'Platba v ' . $currency . ' nepokrývá zbytek přijaté faktury #' . $purchaseId . ' v ' . $documentCurrency . ' - vyžaduje ruční ověření.',
            );
        }

        $predpisCzk = $this->fxSettlement()->carryingAmount($supplierId, $saldo, 'purchase_invoice', $purchaseId,
            (string) $tx['posted_at'], (float) $purchase['amount_to_pay'], (float) $purchase['amount_to_pay'] - $foreign,
            $foreign, $predpisCzk);

        $lines = [
            $this->withFxTrace($this->line($saldo['code'], 'debit', $predpisCzk), $documentCurrency, $rate, $foreign),
            $this->withFxTrace($this->line($bankAcc, 'credit', $bankCzk), $currency, $paymentRate, $absForeign),
        ];
        $this->appendFxDifference($lines, $supplierId, (string) $tx['posted_at'], 0.0, false);
        return ['lines' => $lines];
    }

    /**
     * Faktura ve stejné měně se odúčtuje kurzem předpisu (u převzatého dokladu s korunami
     * ze zdroje částkou předpisu v Kč). Proforma předpis nemá, takže přijatá záloha vzniká
     * v korunové hodnotě platby.
     *
     * @return array{0:string, 1:float, 2:float, 3:bool} [účet, kurz, částka v Kč, záloha]
     */
    private function incomingFxSaldo(int $supplierId, int $invoiceId, string $receivable, string $txCurrency, float $amount, float $paymentRate, ?int $paymentId, string $date): array
    {
        $inv = $this->loadInvoice($supplierId, $invoiceId);
        if ($inv === null) {
            throw new PostingException('document_not_posted', 'Vydaná faktura #' . $invoiceId . ' neexistuje.');
        }
        if (strtoupper((string) $inv['currency']) !== $txCurrency) {
            throw new PostingException('cross_currency', 'Měna úhrady neodpovídá měně faktury #' . $invoiceId . '.');
        }
        if ((string) $inv['invoice_type'] === 'proforma') {
            return [$this->advancePaymentAccount($supplierId, true, $invoiceId), $paymentRate, round($amount * $paymentRate, 2), true];
        }
        $saldo = $this->predpisSaldo($supplierId, $this->predpis(
            $supplierId, 'invoice', $invoiceId, false,
            'Vydaná faktura #' . $invoiceId . ' nemá zaúčtovaný předpis.',
        ), $receivable);
        $rate = $this->predpisFxRate($supplierId, $saldo, $inv);
        $counter = $inv['import_amount_to_pay_czk'] !== null || ($saldo['opening'] ?? false) ? $saldo['code'] : $receivable;
        return [$counter, $rate, $this->incomingPredpisAmount($supplierId, $inv, $amount, $rate, $paymentId, $saldo, $date), false];
    }

    private function incomingPredpisAmount(int $supplierId, array $invoice, float $amount, float $rate, ?int $paymentId, array $saldo, string $date): float
    {
        $previous = 0.0;
        if ($invoice['import_amount_to_pay_czk'] !== null) {
            $previous = (float) $invoice['paid_total'];
            if ($paymentId !== null) {
                $stmt = $this->db->pdo()->prepare(
                    'SELECT COALESCE(SUM(amount), 0) FROM invoice_payments WHERE invoice_id = ? AND supplier_id = ? AND id < ?'
                );
                $stmt->execute([(int) $invoice['id'], $supplierId, $paymentId]);
                $previous = (float) $stmt->fetchColumn();
            }
        }
        return $this->fxSettlement()->carryingAmount($supplierId, $saldo, 'invoice', (int) $invoice['id'], $date,
            (float) $invoice['amount_to_pay'], $previous, $amount, IssuedCzkAmounts::allocated($invoice, $amount, $rate, $previous));
    }

    /**
     * Závazek ve stejné měně se odúčtuje kurzem předpisu, poskytnutá záloha
     * vzniká v korunové hodnotě platby (symetrie k {@see incomingFxSaldo}).
     *
     * @return array{string, float, float, bool} Protiúčet, kurz, částka v Kč a příznak zálohy.
     */
    private function outgoingFxSaldo(int $supplierId, int $pfId, string $payable, string $txCurrency, float $paymentRate, float $amount, array $tx): array
    {
        $pf = $this->loadPurchase($supplierId, $pfId);
        if ($pf === null) {
            throw new PostingException('document_not_posted', 'Přijatá faktura #' . $pfId . ' neexistuje.');
        }
        if (strtoupper((string) $pf['currency']) !== $txCurrency) {
            // Korunová PF hrazená cizí měnou i dvojí konverze (jiná cizí měna) → ruční ověření
            // (blokovaný návrh), ne tichý skip. payment_matches.amount je v měně transakce, takže
            // CZK odúčtování závazku nelze spolehlivě odvodit — proto ne automaticky.
            throw new PostingException('cross_currency', 'Měna úhrady neodpovídá měně přijaté faktury #' . $pfId . '.');
        }
        if ((string) $pf['document_kind'] === 'advance') {
            return [$this->advancePaymentAccount($supplierId, false, $pfId), $paymentRate, 0.0, true];
        }
        $payable = $this->purchasePayable($supplierId, $pfId, $payable);
        $saldo = $this->predpisSaldo($supplierId, $this->predpis(
            $supplierId, 'purchase_invoice', $pfId, false,
            'Přijatá faktura #' . $pfId . ' nemá zaúčtovaný předpis.',
        ), $payable);
        $rate = $this->predpisFxRate($supplierId, $saldo, $pf);
        $previous = function () use ($supplierId, $pfId, $tx): float {
            $settled = PurchaseSettledExpr::settled('pi', excludeBankTransactionId: (int) $tx['id']);
            $stmt = $this->db->pdo()->prepare("SELECT {$settled} FROM purchase_invoices pi WHERE pi.id = ? AND pi.supplier_id = ?");
            $stmt->execute([$pfId, $supplierId]);
            return (float) $stmt->fetchColumn();
        };
        $originalCzk = round($amount * $rate, 2);
        $czk = $this->fxSettlement()->carryingAmount($supplierId, $saldo, 'purchase_invoice', $pfId, (string) $tx['posted_at'],
            (float) $pf['amount_to_pay'], $previous, $amount, $originalCzk);
        return [$czk === $originalCzk && !($saldo['opening'] ?? false) ? $payable : $saldo['code'], $rate, $czk, false];
    }

    /**
     * Účet zálohy úhrady: přijatá záloha z předkontace, poskytnutá záloha přijatého dokladu
     * `$purchaseInvoiceId` z karty dodavatele, jinak z předkontace ({@see AdvancePaidAccount::forPayment}).
     */
    private function advancePaymentAccount(int $supplierId, bool $incoming, ?int $documentId = null): string
    {
        if (!$incoming) {
            return (new AdvancePaidAccount($this->db, $this->postingRules))->forPayment($supplierId, $documentId);
        }
        $import = OpeningBalanceDocuments::importedAccount($this->db->pdo(), $supplierId, 'invoice', $documentId ?? 0);
        if ($import !== null) {
            return $import['account_code'];
        }
        $rule = $this->postingRules->resolve($supplierId, 'advance.received.collection');
        return ($rule['credit_account_code'] ?? null) ?: '324';
    }

    /** @param array<string,mixed> $allocation řádek alokace s `purchase_document_kind` a `purchase_currency` */
    private static function isForeignAdvanceAllocation(array $allocation): bool
    {
        $currency = strtoupper((string) ($allocation['purchase_currency'] ?? ''));
        return ($allocation['invoice_id'] ?? null) === null
            && ($allocation['purchase_invoice_id'] ?? null) !== null
            && ($allocation['purchase_document_kind'] ?? '') === 'advance'
            && $currency !== ''
            && $currency !== FxPaymentSettlement::LOCAL_CURRENCY;
    }

    /**
     * Úhrada cizoměnové přijaté zálohy z účtu v jiné měně (typicky korunového).
     *
     * Záloha není daňový doklad a nemá předpis, úhrada proto žádný kurzový rozdíl
     * nevytváří: poskytnutá záloha vzniká úhradou a oceňuje se k okamžiku účetního případu
     * (§ 24 odst. 2 písm. a) a § 25 odst. 1 písm. g) ZoÚ) částkou, která za ni skutečně
     * odešla; korunová úhrada je nákupem cizí měny kurzem banky (§ 24d odst. 6 ZoÚ).
     * Na účet zálohy jde `$czk`, tedy koruny, které z účtu skutečně odešly (u cizoměnového
     * účtu jejich přepočet kurzem dne úhrady, § 24c odst. 1 ZoÚ).
     *
     * Cizoměnová stopa řádku nese část zálohy v měně dokladu, kterou platba uhradila,
     * stejným pravidlem jako úhrada dokladu ({@see PurchaseSettledExpr::bankAmountSql()}),
     * a kurz jako poměr obou částek. Z ní konečná faktura při čerpání zálohy ocení
     * čerpanou část v korunách úhrady a rozdíl proti kurzu konečné faktury zaúčtuje
     * na 563/663 ({@see PostingService::appendTracedBankAdvanceSettlement()}).
     *
     * @param array<string,mixed> $tx
     * @return array<string,mixed>
     */
    private function foreignAdvanceLine(int $supplierId, array $tx, int $purchaseId, float $czk, ?int $matchId = null): array
    {
        $settled = PurchaseSettledExpr::bankAmountSql('pm', 'bt', 'bs', 'pi', 'cur');
        $stmt = $this->db->pdo()->prepare(
            "SELECT cur.code AS currency, SUM({$settled}) AS foreign_amount
               FROM payment_matches pm
               JOIN bank_transactions bt ON bt.id = pm.bank_transaction_id
               JOIN bank_statements bs ON bs.id = bt.statement_id
               JOIN purchase_invoices pi ON pi.id = pm.purchase_invoice_id AND pi.supplier_id = pm.supplier_id
               JOIN currencies cur ON cur.id = pi.currency_id
              WHERE pm.supplier_id = ? AND pm.bank_transaction_id = ? AND pm.purchase_invoice_id = ?"
                . ($matchId !== null ? ' AND pm.id = ?' : '') . '
              GROUP BY cur.code'
        );
        $stmt->execute([$supplierId, (int) $tx['id'], $purchaseId, ...($matchId !== null ? [$matchId] : [])]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        $foreign = $row !== null ? round((float) $row['foreign_amount'], 2) : 0.0;
        $czk = round($czk, 2);
        if ($row === null || $foreign <= 0.0 || $czk <= 0.0) {
            throw new PostingException('allocation_mismatch', 'Úhradu cizoměnové zálohy #' . $purchaseId . ' nelze rozdělit na její měnu.');
        }
        return $this->withFxTrace(
            $this->line($this->advancePaymentAccount($supplierId, false, $purchaseId), 'debit', $czk),
            strtoupper((string) $row['currency']),
            round($czk / $foreign, 6),
            $foreign,
        );
    }

    /** Přidělí haléř z přepočtu rozdělené platby záloze místo účtování kurzového rozdílu. */
    private function allocateFxAdvance(float &$allocated, float $foreign, float $rate): float
    {
        $before = round($allocated * $rate, 2);
        $allocated = round($allocated + $foreign, 2);
        return round(round($allocated * $rate, 2) - $before, 2);
    }

    /** Drobný zbytek platby určené jen pro zálohy patří celý na zaokrouhlení. */
    private function fxAllocationRemainder(float $payment, float $allocated, float $advance, float $rate): float
    {
        $allocated = round($allocated, 2);
        if ($advance > 0.0 && $allocated === $advance) {
            if ($allocated > $payment) {
                throw new PostingException('allocation_mismatch', 'Alokace cizoměnových záloh převyšují částku transakce.');
            }
            return round(round($payment * $rate, 2) - round($allocated * $rate, 2), 2);
        }
        return round(($payment - $allocated) * $rate, 2);
    }

    /**
     * Kurz předpisu ({@see FxSettlementPosting::predpisFxRate()}).
     *
     * @param array{code:string, entry_ids:list<int>, fx_rate:?float, opening?:bool} $saldo
     * @param array<string,mixed> $doc
     */
    private function predpisFxRate(int $supplierId, array $saldo, array $doc): float
    {
        return $this->fxSettlement()->predpisFxRate($supplierId, $saldo, $doc);
    }

    /**
     * Vyrovnávací řádek kurzového rozdílu 563/663 ({@see FxSettlementPosting::appendFxDifference()}).
     *
     * @param list<array{account_code:string, side:string, amount:float}> $lines
     */
    private function appendFxDifference(array &$lines, int $supplierId, string $entryDate, float $remainderCzk = 0.0, bool $incoming = true): void
    {
        $this->fxSettlement()->appendFxDifference($lines, $supplierId, $entryDate, $remainderCzk, $incoming);
    }

    /** @return array{0:string, 1:string} [loss, gain] */
    private function fxResultAccounts(int $supplierId, string $entryDate): array
    {
        return $this->fxSettlement()->fxResultAccounts($supplierId, $entryDate);
    }

    /**
     * Nealokovaný zbytek cizoměnové platby nad toleranci = přeplatek/nedoplatek (ne
     * kurzový rozdíl) → allocation_mismatch. Bez toho by se zbytek cizí měny tiše zavlekl
     * do kurzového rozdílu 563/663.
     */
    private function assertFxAllocation(float $absForeign, float $allocForeignSum): void
    {
        $diffCents = (int) round(($absForeign - $allocForeignSum) * 100.0);
        if (abs($diffCents) > self::FX_ALLOCATION_TOLERANCE) {
            throw new PostingException('allocation_mismatch', 'Alokace cizoměnové platby se liší od částky transakce o víc než toleranci.');
        }
    }

    /**
     * Cizoměnová stopa saldokontního řádku ({@see FxSettlementPosting::withFxTrace()}).
     *
     * @param array{account_code:string, side:string, amount:float} $line
     * @return array{account_code:string, side:string, amount:float, currency_code:string, fx_rate:float, amount_foreign:float}
     */
    private function withFxTrace(array $line, string $currency, float $fxRate, float $foreign): array
    {
        return FxSettlementPosting::withFxTrace($line, $currency, $fxRate, $foreign);
    }

    /**
     * Memo kurzů v rámci requestu, klíč supplier|měna|den. Fronta nezaúčtovaných pohybů se
     * ptá řádek po řádku; bez memo by stejný den+měna sahal na DB (a při cache miss až na
     * HTTP ČNB) tolikrát, kolik je pohybů.
     *
     * @var array<string, float>
     */
    private array $paymentRateMemo = [];

    private ?PaymentExchangeRate $paymentRates = null;

    /** Kurz úhrady podle kurzového režimu firmy; v daily režimu ČNB. Pravidlo drží {@see PaymentExchangeRate}. */
    private function paymentRateForDay(int $supplierId, string $currency, string $date): float
    {
        $key = $supplierId . '|' . $currency . '|' . $date;
        if (isset($this->paymentRateMemo[$key])) {
            return $this->paymentRateMemo[$key];
        }
        $this->paymentRates ??= new PaymentExchangeRate($this->fixedRates, $this->cnb);
        try {
            return $this->paymentRateMemo[$key] = $this->paymentRates->forDay($supplierId, $currency, $date)['rate'];
        } catch (ExchangeRateUnavailableException) {
            throw new PostingException('fx_rate_unavailable', 'Kurz ČNB pro měnu ' . $currency . ' k ' . $date . ' není k dispozici.');
        }
    }

    /**
     * Kurz pro přepočet pohybu na CZK pro čtecí vrstvu (fronta pohybů → předvyplnění
     * rozúčtování v UI). Schválně sdílí {@see paymentRateForDay} s zaúčtováním: kdyby
     * fronta počítala kurz vlastním SQL nad `exchange_rates`, ignorovala by pevný kurz
     * firmy (§24/7) a UI by ukázalo jiný kurz, než jakým se pohyb nakonec zaúčtuje.
     *
     * CZK → 1.0; chybějící kurz → null (výpis pohybů se kvůli tomu nesmí rozbít, volající
     * jen nenabídne přepočet).
     */
    public function czkRateFor(int $supplierId, ?string $currency, string $date): ?float
    {
        $code = strtoupper(trim((string) $currency));
        if ($code === '' || $code === 'CZK') {
            return 1.0;
        }
        try {
            return $this->paymentRateForDay($supplierId, $code, $date);
        } catch (PostingException) {
            return null;
        }
    }

    /**
     * @param array<string,mixed> $tx
     * @param array{string,string,float}|null $resolved
     * @return array{action:string, reason:string, suggestion_id:int}
     */
    private function paymentMatchSuggestion(int $supplierId, array $tx, ?string $note, ?array $resolved = null): array
    {
        // Náhradní kontace pro návrh, když sestavení zápisu selhalo. Při schválení
        // se řádky znovu sestaví podle aktuálního párování a předpisů.
        $rule = $this->postingRules->resolve($supplierId, (float) $tx['amount'] > 0 ? 'payment.receivable.bank' : 'payment.payable.bank');
        $debit = $rule['debit_account_code'] ?? ((float) $tx['amount'] > 0 ? '221' : '321');
        $credit = $rule['credit_account_code'] ?? ((float) $tx['amount'] > 0 ? '311' : '221');
        // Návrh platby kartou ukazuje to, co se po schválení skutečně zaúčtuje: mezičlen/banka.
        $card = $this->cardClearingFor($supplierId, $tx, false);
        if ($card !== null) {
            [$debit, $credit] = (float) $tx['amount'] > 0 ? ['221', $card['code']] : [$card['code'], '221'];
        }
        $amount = round(abs((float) $tx['amount']), 2);
        if ($resolved !== null) {
            [$debit, $credit, $amount] = $resolved;
            $previous = $this->suggestions->pendingForTx($supplierId, (int) $tx['id']);
            if (($previous['source'] ?? null) === 'payment_match' && ($previous['status'] ?? null) === 'blocked'
                && ($previous['note'] ?? null) === 'cross_currency') {
                $this->suggestions->supersedePendingForTx($supplierId, (int) $tx['id'], 'superseded');
            }
        }
        $res = $this->suggestions->createIfNoPending([
            'supplier_id'         => $supplierId,
            'bank_transaction_id' => (int) $tx['id'],
            'rule_id'             => null,
            'source'              => 'payment_match',
            'debit_account_code'  => $debit,
            'credit_account_code' => $credit,
            'amount'              => round($amount, 2),
            'description'         => $this->entryDescription($tx),
            'note'                => $note,
            'confidence'          => 1.00,
            'operation_type'      => OperationType::BANK_PAYMENT_MATCHED,
            'status'              => in_array($note, ['period_closed', 'period_before_start', 'period_after_horizon', 'period_gap', 'cross_currency', 'fx_revaluation_unproven', 'document_not_posted'], true)
                ? 'blocked' : (in_array($note, ['already_paid_verify', 'overpaid_verify'], true) ? 'needs_input' : 'pending'),
        ]);
        return ['action' => 'suggested', 'reason' => $note ?? 'payment_match', 'suggestion_id' => $res['id']];
    }

    // ── platby kartou přes mezičlen (378.x) ─────────────────────────────────────

    /**
     * Pohyby kartou, které nejsou nákupem: výběr hotovosti (261/211) a poplatek (568)
     * se účtují dál svými pravidly, ne přes mezičlen karty.
     */
    private const CARD_NON_PURCHASE_PREFIXES = ['211', '213', '261', '568'];

    /**
     * Mezičlen pro pohyb kartou, pokud pro něj platí režim karet; jinak null.
     *
     * Režim je u pohybu LEPIVÝ: zaúčtovaný pohyb zůstává v režimu, ve kterém se zaúčtoval.
     * Pohyb zaúčtovaný před zapnutím (321/221, 548/221) se nikdy nepřeúčtuje na 378, a pohyb
     * zaúčtovaný na 378.x se po vypnutí režimu, změně syntetiky nebo analytiky karty nevrátí
     * na 321/221 — změna nastavení platí jen pro budoucí zápisy.
     *
     * @param array<string,mixed> $tx
     * @return array{code:string, card_id:?int, resolved:bool}|null
     */
    private function cardClearingFor(int $supplierId, array $tx, bool $create = false): ?array
    {
        if ($this->cardRegime === null || (string) ($tx['source'] ?? 'statement') !== 'statement') {
            return null;
        }
        // Kreditní karta: režim určuje úvěrový účet výpisu, koncovka nerozhoduje.
        $creditCard = $this->cardRegime->creditCardAccountFor($supplierId, $tx);
        if ($creditCard === null && !\MyInvoice\Service\Bank\Card\CardNumberMask::isValidLast4((string) ($tx['card_last4'] ?? ''))) {
            return null;
        }
        $liveCodes = $this->liveBankEntryCodes($supplierId, (int) $tx['id']);
        if ($liveCodes !== null) {
            foreach ($liveCodes as $code) {
                if ($this->cardRegime->isClearingCode($supplierId, $code)) {
                    return ['code' => $code, 'card_id' => null, 'resolved' => true];
                }
            }
            return null;
        }
        if ($creditCard !== null) {
            return $this->cardRegime->creditCardClearingFor($supplierId, $tx, $creditCard, $create);
        }
        if (!$this->cardRegime->isActiveOn($supplierId, (string) $tx['posted_at'])
            || $this->isCardCashOrFee($supplierId, $tx)) {
            return null;
        }
        return $this->cardRegime->clearingFor($supplierId, $tx, $create);
    }

    /**
     * Bankovní zápis platby kartou: MD 378.x / D 221 (výdaj), MD 221 / D 378.x (vratka).
     * Cizí měna: obě nohy kurzem dne platby a s cizoměnovou stopou (vzor pravidel).
     *
     * @param array<string,mixed> $tx
     * @return list<array<string,mixed>>
     */
    private function cardBankLines(int $supplierId, array $tx, string $clearingCode): array
    {
        $amount = (float) $tx['amount'];
        $foreign = round(abs($amount), 2);
        $currency = strtoupper($this->effectiveCurrency($tx));
        $rate = $currency === 'CZK' ? null : $this->paymentRateForDay($supplierId, $currency, (string) $tx['posted_at']);
        $czk = $rate === null ? $foreign : round($foreign * $rate, 2);
        $outgoing = $amount < 0;
        $rule = $this->postingRules->resolve($supplierId, $outgoing ? 'payment.payable.bank' : 'payment.receivable.bank');
        $bankAcc = (string) (($outgoing ? ($rule['credit_account_code'] ?? null) : ($rule['debit_account_code'] ?? null)) ?: '221');

        $clearing = $this->line($clearingCode, $outgoing ? 'debit' : 'credit', $czk);
        $bank = $this->line($bankAcc, $outgoing ? 'credit' : 'debit', $czk);
        if ($rate !== null) {
            $clearing = $this->withFxTrace($clearing, $currency, $rate, $foreign);
            $bank = $this->withFxTrace($bank, $currency, $rate, $foreign);
        }
        return [$clearing, $bank];
    }

    /**
     * Řádek mezičlenu karty v živém bankovním zápisu pohybu, nebo null (pohyb není
     * zaúčtovaný přes mezičlen).
     *
     * @return array{code:string, side:string, amount:float, currency_code:?string, fx_rate:?float, amount_foreign:?float}|null
     */
    public function liveCardClearingLine(int $supplierId, int $txId): ?array
    {
        if ($this->cardRegime === null) {
            return null;
        }
        $entry = $this->journal->findBySource($supplierId, 'bank', $txId);
        if ($entry === null || ($entry['reversed_by'] ?? null) !== null) {
            return null;
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT c.account_code, jel.side, jel.amount, jel.currency_code, jel.fx_rate, jel.amount_foreign, jel.pair_no
               FROM journal_entry_lines jel
               JOIN chart_of_accounts c ON c.id = jel.account_id AND c.supplier_id = jel.supplier_id
              WHERE jel.entry_id = ? AND jel.supplier_id = ?
              ORDER BY jel.line_no, jel.id'
        );
        $stmt->execute([(int) $entry['id'], $supplierId]);
        $clearing = null;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            if ($clearing === null && $this->cardRegime->isClearingCode($supplierId, (string) $row['account_code'])) {
                $clearing = [
                    'code'           => (string) $row['account_code'],
                    'side'           => (string) $row['side'],
                    'amount'         => round((float) $row['amount'], 2),
                    'currency_code'  => $row['currency_code'] !== null ? (string) $row['currency_code'] : null,
                    'fx_rate'        => $row['fx_rate'] !== null ? (float) $row['fx_rate'] : null,
                    'amount_foreign' => $row['amount_foreign'] !== null ? (float) $row['amount_foreign'] : null,
                ];
                continue;
            }
            // Zápis po dvojicích může mít mezičlen rozdělený na díly (přeúčtovaný pohyb
            // s víc protiúčty): vypořádání patří celé částce, díly se sečtou.
            if ($clearing !== null && $row['pair_no'] !== null
                && (string) $row['account_code'] === $clearing['code'] && (string) $row['side'] === $clearing['side']) {
                $clearing['amount'] = round($clearing['amount'] + (float) $row['amount'], 2);
                if ($clearing['amount_foreign'] !== null && $row['amount_foreign'] !== null) {
                    $clearing['amount_foreign'] = round($clearing['amount_foreign'] + (float) $row['amount_foreign'], 2);
                }
            }
        }
        return $clearing;
    }

    /**
     * Vypořádání platby kartou s dokladem — JEDINÉ místo, které ho staví. Volá ho každá
     * cesta, po které se pohyb kartou spáruje nebo zaúčtuje (import, ruční i automatické
     * párování, schválení návrhu, zaúčtování dokladu, který dorazil později).
     *
     * Zápis: MD 321 (kurzem předpisu) / D 378.x (částka z bankovního zápisu), kurzový rozdíl
     * 563/663, haléřový rozdíl 548/648 — stejné sestavení jako úhrada 321/221 bez mezičlenu,
     * jen s analytikou karty na místě banky. U zálohy se 314 oceňuje kurzem již
     * zaúčtovaného mezičlenu, takže ani při jeho vypořádání nevznikne kurzový rozdíl.
     * Bez párování se živé vypořádání stornuje.
     *
     * @return array{action:string, entry_id?:int, reason?:string}
     */
    public function syncCardSettlement(int $supplierId, int $txId, ?int $userId = null): array
    {
        if ($this->cardSettlement === null) {
            return ['action' => 'none', 'reason' => 'not_configured'];
        }
        $clearing = $this->liveCardClearingLine($supplierId, $txId);
        if ($clearing === null) {
            return ['action' => 'none', 'reason' => 'no_card_bank_entry'];
        }
        if ($this->policy !== null && $this->policy->levelFor($supplierId, OperationType::BANK_PAYMENT_MATCHED) === 'off') {
            return ['action' => 'skipped', 'reason' => 'policy_off'];
        }
        if ($this->hasTakenOverBankEntry($supplierId, $txId)) {
            return ['action' => 'skipped', 'reason' => 'taken_over'];
        }
        $this->normalizeRoundingFullPurchase($supplierId, $txId);
        $this->normalizeRoundingFullInvoice($supplierId, $txId);
        $tx = $this->loadTx($txId);
        if ($tx === null) {
            return ['action' => 'none', 'reason' => 'transaction_not_found'];
        }
        $lines = null;
        if (!empty($tx['has_explicit_allocation'])) {
            try {
                $lines = $this->buildMatched($supplierId, $tx, $clearing['code'], postedPaymentRate: $clearing['fx_rate'])['lines'];
            } catch (PostingException $e) {
                return ['action' => 'skipped', 'reason' => $e->errorCode];
            }
            $lines = $this->alignCardSettlement($supplierId, $lines, $clearing, (string) $tx['posted_at']);
        }
        if ($lines !== null) {
            // Doklad dorazil k platbě, kterou účetní mezitím uzavřela bez dokladu — uzavření
            // ustoupí vypořádání, jinak by 378.x byl odúčtovaný dvakrát.
            $this->cardSettlement->reverseLive($supplierId, $txId, CardSettlementService::SOURCE_WRITEOFF, ['user_id' => $userId]);
        }
        return $this->cardSettlement->sync($supplierId, $txId, CardSettlementService::SOURCE_SETTLEMENT, $lines, [
            'txDate'      => substr((string) $tx['posted_at'], 0, 10),
            // composeParts místo mb_substr: ořez na hranici slova (viz JournalDescriptionBuilder).
            'description' => \MyInvoice\Service\Accounting\JournalDescriptionBuilder::composeParts([
                'Vypořádání platby kartou',
                $this->entryDescription($tx),
            ]),
            'user_id'     => $userId,
        ]);
    }

    /**
     * Zrušení párování pohybu. Platba kartou přes mezičlen: storno jen vypořádání, bankovní
     * zápis 378.x/221 zůstává (platba kartou proběhla, jen k ní zatím není doklad). Ostatní
     * pohyby: storno bankovního zápisu jako dřív ({@see unpost()}).
     *
     * @param array{user_id?:?int, posted_by?:?int, reason?:?string} $meta
     */
    public function releaseMatch(int $supplierId, int $txId, array $meta): void
    {
        if ($this->cardSettlement !== null && $this->liveCardClearingLine($supplierId, $txId) !== null) {
            $this->cardSettlement->reverseLive($supplierId, $txId, CardSettlementService::SOURCE_SETTLEMENT, $meta);
            return;
        }
        $this->unpost($supplierId, $txId, $meta);
    }

    /**
     * Doklad se zaúčtoval (nebo změnil) — dorovnej vypořádání všech pohybů kartou, které
     * jsou na něj spárované. Vrací počet pohybů kartou, kterých se to týkalo.
     */
    public function syncCardSettlementsForPurchase(int $supplierId, int $purchaseInvoiceId, ?int $userId = null): int
    {
        if ($this->cardSettlement === null) {
            return 0;
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT DISTINCT bank_transaction_id FROM payment_matches
              WHERE supplier_id = ? AND purchase_invoice_id = ? AND bank_transaction_id IS NOT NULL'
        );
        $stmt->execute([$supplierId, $purchaseInvoiceId]);
        $count = 0;
        foreach (array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []) as $txId) {
            if ($this->liveCardClearingLine($supplierId, $txId) === null) {
                continue;
            }
            $this->afterCardBankPosted($supplierId, $txId, $userId);
            $count++;
        }
        return $count;
    }

    /** Dorovná vypořádání karty; abort celé transakce propaguje. */
    private function afterCardBankPosted(int $supplierId, int $txId, ?int $userId): void
    {
        if ($this->cardSettlement === null || $this->liveCardClearingLine($supplierId, $txId) === null) {
            return;
        }
        $pdo = $this->db->pdo();
        $inTx = $pdo->inTransaction();
        $savepoint = 'card_settlement_' . max(0, $txId);
        if ($inTx) {
            $pdo->exec('SAVEPOINT ' . $savepoint);
        }
        try {
            $this->syncCardSettlement($supplierId, $txId, $userId);
            if ($inTx) {
                $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
        } catch (\Throwable $e) {
            if (TransactionFailure::rollbackIfAborted($pdo, $e)) {
                throw $e;
            }
            if ($inTx && $pdo->inTransaction()) {
                $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            try {
                $this->activity->log('card_settlement.error', $userId, 'bank_transaction', $txId,
                    ['message' => $e->getMessage()], supplierId: $supplierId);
            } catch (\Throwable $auditFailure) {
                if (TransactionFailure::rollbackIfAborted($pdo, $auditFailure)) {
                    throw $auditFailure;
                }
            }
        }
    }

    /**
     * Noha mezičlenu ve vypořádání = přesně částka z bankovního zápisu (i s cizoměnovou
     * stopou), rozdíl vůči předpisu padne do kurzového rozdílu. Výsledkové účty rozdílů
     * se berou z nastavení účtování karet.
     *
     * @param list<array<string,mixed>> $lines
     * @param array{code:string, side:string, amount:float, currency_code:?string, fx_rate:?float, amount_foreign:?float} $clearing
     * @return list<array<string,mixed>>
     */
    private function alignCardSettlement(int $supplierId, array $lines, array $clearing, string $entryDate): array
    {
        $side = $clearing['side'] === 'debit' ? 'credit' : 'debit';
        [$loss, $gain] = $this->fxResultAccounts($supplierId, $entryDate);
        $findLeg = static function (array $lines) use ($clearing, $side): ?int {
            foreach ($lines as $i => $l) {
                if ((string) $l['account_code'] === $clearing['code'] && (string) $l['side'] === $side) {
                    return $i;
                }
            }
            return null;
        };
        $idx = $findLeg($lines);
        if ($idx !== null && abs((float) $lines[$idx]['amount'] - $clearing['amount']) >= 0.005) {
            $lines[$idx]['amount'] = $clearing['amount'];
            $lines = array_values(array_filter(
                $lines,
                static fn (array $l): bool => !in_array((string) $l['account_code'], [$loss, $gain], true),
            ));
            $this->appendFxDifference($lines, $supplierId, $entryDate, 0.0, $side === 'debit');
            $idx = $findLeg($lines);
        }
        if ($idx !== null && $clearing['currency_code'] !== null) {
            $lines[$idx]['currency_code'] = $clearing['currency_code'];
            $lines[$idx]['fx_rate'] = $clearing['fx_rate'];
            $lines[$idx]['amount_foreign'] = $clearing['amount_foreign'];
        }

        $settings = $this->cardRegime?->settings($supplierId) ?? [];
        $profile = AccountRoleResolver::fromConnection($this->db)->forDate($supplierId, $entryDate);
        $roleSettings = [
            $loss => ['fx.loss', 'fx_loss'],
            $gain => ['fx.gain', 'fx_gain'],
            $profile->account('rounding.loss') => ['rounding.loss', 'rounding_loss'],
            $profile->account('rounding.gain') => ['rounding.gain', 'rounding_gain'],
        ];
        $map = [];
        foreach ($lines as $line) {
            $code = (string) $line['account_code'];
            if ($code === $clearing['code'] || !isset($roleSettings[$code])) {
                continue;
            }
            [$role, $field] = $roleSettings[$code];
            $map[$code] = $profile->configuredAccount($role, $settings[$field . '_account_id'] ?? null, $settings[$field . '_account_code'] ?? $code);
        }
        foreach ($lines as $i => $l) {
            $code = (string) $l['account_code'];
            if ($code !== $clearing['code'] && isset($map[$code])) {
                $lines[$i]['account_code'] = (string) $map[$code];
            }
        }
        return $lines;
    }

    /**
     * Výběr hotovosti a poplatek kartou nejsou nákup — patří jim vlastní pravidlo (261/221,
     * 568/221) nebo rozpoznaný vlastní převod, ne mezičlen karty.
     *
     * @param array<string,mixed> $tx
     */
    private function isCardCashOrFee(int $supplierId, array $tx): bool
    {
        if ($this->transfers !== null && $this->transfers->detectTransaction($supplierId, (int) $tx['id']) !== null) {
            return true;
        }
        $direction = (float) $tx['amount'] > 0 ? 'incoming' : 'outgoing';
        $currency = strtoupper($this->effectiveCurrency($tx));
        $match = $this->matchTxArray($supplierId, $tx);
        foreach ($this->rules->findActive($supplierId, $direction) as $rule) {
            if (strtoupper((string) ($rule['applies_currency'] ?? 'CZK')) !== $currency
                || !$this->ruleMatcher->matching($rule, $match)) {
                continue;
            }
            if (in_array((string) ($rule['operation_type'] ?? ''), [OperationType::BANK_FEE, OperationType::BANK_TRANSFER_OWN], true)) {
                return true;
            }
            $counter = (string) ($direction === 'outgoing' ? $rule['debit_account_code'] : $rule['credit_account_code']);
            foreach (self::CARD_NON_PURCHASE_PREFIXES as $prefix) {
                if (str_starts_with($counter, $prefix)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @return list<string>|null kódy účtů živého bankovního zápisu, null = pohyb nezaúčtovaný */
    private function liveBankEntryCodes(int $supplierId, int $txId): ?array
    {
        $entry = $this->journal->findBySource($supplierId, 'bank', $txId);
        if ($entry === null || ($entry['reversed_by'] ?? null) !== null) {
            return null;
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT c.account_code FROM journal_entry_lines jel
               JOIN chart_of_accounts c ON c.id = jel.account_id AND c.supplier_id = jel.supplier_id
              WHERE jel.entry_id = ? AND jel.supplier_id = ?'
        );
        $stmt->execute([(int) $entry['id'], $supplierId]);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    // ── nespárované transakce → pravidla + učení ────────────────────────────────

    /**
     * Backfill degraduje auto pravidla na suggest ($suggestOnly = true, §7): auto se
     * při dávkovém běhu nikdy nezaúčtuje samo, jen navrhne.
     *
     * @return array{action:string, reason?:string, entry_id?:int, suggestion_id?:int}
     */
    public function applyRules(int $supplierId, int $txId, ?int $userId = null, bool $suggestOnly = false): array
    {
        return (new DimensionPeriodGuard($this->db))->transaction(
            fn (): array => $this->applyRulesLocked($supplierId, $txId, $userId, $suggestOnly),
        );
    }

    private function applyRulesLocked(int $supplierId, int $txId, ?int $userId = null, bool $suggestOnly = false): array
    {
        $tx = $this->lockTransaction($supplierId, $txId);
        if ($tx === null) {
            return ['action' => 'skipped', 'reason' => 'transaction_not_found'];
        }
        if (BankTransactionPostingScope::requiresMigrationReview($tx)) {
            return ['action' => 'skipped', 'reason' => BankTransactionPostingScope::MIGRATION_REVIEW_REASON];
        }
        if ($this->skipPayrollPayment($supplierId, $txId)) {
            return ['action' => 'skipped', 'reason' => 'payroll_payment'];
        }
        $amount = (float) $tx['amount'];
        $absCents = (int) round(abs($amount) * 100.0);
        if ($absCents === 0) {
            return ['action' => 'skipped', 'reason' => 'zero_amount'];
        }
        $direction = $amount > 0 ? 'incoming' : 'outgoing';

        $matchTx = $this->matchTxArray($supplierId, $tx);
        $matches = [];
        foreach ($this->rules->findActive($supplierId, $direction) as $rule) {
            if (strtoupper((string) ($rule['applies_currency'] ?? 'CZK')) !== strtoupper($this->effectiveCurrency($tx))) {
                continue;
            }
            if ($this->suggestions->hasRejected($supplierId, $txId, (int) $rule['id'])) {
                continue; // M3a — odmítnuté (tx, rule) už nenabízet
            }
            if ($this->ruleMatcher->matching($rule, $matchTx)) {
                $matches[] = $rule;
            }
        }

        if (count($matches) === 1
            || (count($matches) >= 2 && BankRuleMatcher::rank($matches[0]) < BankRuleMatcher::rank($matches[1]))) {
            return $this->applySingleRule($supplierId, $tx, $matches[0], $userId, $suggestOnly);
        }
        if (count($matches) >= 2) {
            // Stejná nejvyšší priorita i omezení na účet → vítěz dle hit_count, ale nikdy auto.
            return $this->ruleSuggestion($supplierId, $tx, $matches[0], 'rule_conflict');
        }

        // 0 matchů → learned detekce.
        $learned = $this->findLearnedKontace($supplierId, $tx);
        if ($learned !== null) {
            $res = $this->suggestions->createIfNoPending([
                'supplier_id'         => $supplierId,
                'bank_transaction_id' => $txId,
                'rule_id'             => null,
                'source'              => 'learned',
                'debit_account_code'  => $learned['debit_account_code'],
                'credit_account_code' => $learned['credit_account_code'],
                'amount'              => round(abs($amount), 2),
                'description'         => $this->entryDescription($tx),
                'note'                => ($learned['corrected'] ? 'corrected_from:#' : 'looks_like:#') . $learned['source_tx_id'],
                'confidence'          => 0.50,
                'operation_type'      => OperationType::BANK_LEARNED,
            ]);
            return ['action' => 'suggested', 'reason' => 'learned', 'suggestion_id' => $res['id']];
        }

        if ($this->aiSuggestions?->enqueueBank($supplierId, $txId, isset($tx['posted_at']) ? (string) $tx['posted_at'] : null)) {
            return ['action' => 'skipped', 'reason' => 'ai_queued'];
        }
        return ['action' => 'skipped', 'reason' => 'no_rule'];
    }

    /**
     * Použije při backfillu výhradně zadané pravidlo. Volající předává transakci
     * vybranou tenantovým dotazem; i zde se znovu ověří stav, směr, měna a shoda.
     *
     * @return array{action:string, reason?:string, suggestion_id?:int, created?:bool}
     */
    public function suggestRuleForBackfill(
        int $supplierId,
        int $txId,
        int $ruleId,
        ?int $userId = null,
    ): array {
        return (new DimensionPeriodGuard($this->db))->transaction(
            fn (): array => $this->suggestRuleForBackfillLocked($supplierId, $txId, $ruleId, $userId),
        );
    }

    private function suggestRuleForBackfillLocked(
        int $supplierId,
        int $txId,
        int $ruleId,
        ?int $userId = null,
    ): array {
        $rule = $this->rules->find($supplierId, $ruleId);
        if ($rule === null) {
            return ['action' => 'skipped', 'reason' => 'rule_not_found'];
        }
        if (!(bool) $rule['is_active']) {
            return ['action' => 'skipped', 'reason' => 'rule_inactive'];
        }

        $tx = $this->lockTransaction($supplierId, $txId);
        $skip = $this->ruleBackfillSkipReason($supplierId, $txId, $tx, $rule);
        if ($skip !== null) {
            return ['action' => 'skipped', 'reason' => $skip];
        }
        if ($this->transfers !== null && $this->transfers->detectUnlessOverridden($supplierId, $txId, $rule) !== null) {
            return $this->transfers->handle($supplierId, $tx, $userId, true)
                ?? ['action' => 'skipped', 'reason' => 'rule_not_matched'];
        }

        // P1.9: backfill je explicitní žádost „přepočítat návrhy pro tohle pravidlo" — starší
        // pending návrh jiného původu (jiné/starší pravidlo, learned detekce) by createIfNoPending()
        // v ruleSuggestion() jinak tiše zablokoval a pravidlo by se na tuhle transakci nikdy
        // neuplatnilo (stalo se u odvodů VZP). Vlastní pending od téhož pravidla necháme být.
        $existingPending = $this->suggestions->pendingForTx($supplierId, $txId);
        if ($existingPending !== null && (int) ($existingPending['rule_id'] ?? 0) !== $ruleId) {
            $this->suggestions->supersedePendingForTx($supplierId, $txId, 'superseded_by_rule_backfill');
        }

        return $this->applySingleRule($supplierId, $tx, $rule, $userId, true);
    }

    /**
     * Proč se zadané pravidlo na pohyb nesmí uplatnit. Společné pro backfill i převod.
     *
     * @param array<string,mixed>|null $tx
     * @param array<string,mixed> $rule
     */
    private function ruleBackfillSkipReason(int $supplierId, int $txId, ?array $tx, array $rule): ?string
    {
        if ($tx === null || (int) ($tx['statement_supplier_id'] ?? 0) !== $supplierId) {
            return 'transaction_not_found';
        }
        if (BankTransactionPostingScope::requiresMigrationReview($tx)) {
            return BankTransactionPostingScope::MIGRATION_REVIEW_REASON;
        }
        if ($this->skipPayrollPayment($supplierId, $txId)) {
            return 'payroll_payment';
        }
        $amount = (float) $tx['amount'];
        if ($amount === 0.0 || ($amount > 0 ? 'incoming' : 'outgoing') !== (string) $rule['direction']) {
            return 'rule_not_matched';
        }
        if (strtoupper((string) ($rule['applies_currency'] ?? 'CZK')) !== strtoupper($this->effectiveCurrency($tx))) {
            return 'rule_not_matched';
        }
        $entry = $this->journal->findBySource($supplierId, 'bank', $txId);
        if ($entry !== null && ($entry['reversed_by'] ?? null) === null) {
            return 'already_posted';
        }
        if ($this->suggestions->hasRejected($supplierId, $txId, (int) $rule['id'])) {
            return 'rule_rejected';
        }
        return $this->ruleMatcher->matching($rule, $this->matchTxArray($supplierId, $tx)) ? null : 'rule_not_matched';
    }

    /**
     * Návrh zaúčtování podle návrhového pravidla během převodu z jiného programu.
     *
     * Automatika je během převodu vypnutá ({@see \MyInvoice\Service\Migration\MoneyS3\AccountingUnitSwitch}),
     * takže politika v {@see applySingleRule()} by návrh zahodila jako `policy_off`. Tady se
     * proto politika nevolá: výsledkem je vždy jen čekající návrh, nikdy zápis, a jen u pravidla
     * v režimu `suggest`. Čekající návrh jiného původu zůstává, spárovaná úhrada, platba přes
     * mezičlen karty ani vlastní převod návrh nedostanou.
     *
     * @return array{action:string, reason?:?string, suggestion_id?:int, created?:bool}
     */
    public function proposeRuleForMigration(int $supplierId, int $txId, int $ruleId): array
    {
        return (new DimensionPeriodGuard($this->db))->transaction(function () use ($supplierId, $txId, $ruleId): array {
            $rule = $this->rules->find($supplierId, $ruleId);
            if ($rule === null || !(bool) $rule['is_active'] || (string) $rule['mode'] !== 'suggest') {
                return ['action' => 'skipped', 'reason' => 'rule_not_suggest'];
            }
            $tx = $this->lockTransaction($supplierId, $txId);
            $skip = $this->ruleBackfillSkipReason($supplierId, $txId, $tx, $rule);
            if ($skip !== null) {
                return ['action' => 'skipped', 'reason' => $skip];
            }
            if ((string) $tx['match_status'] !== 'unmatched'
                || !empty($tx['has_explicit_allocation'])
                || $this->cardClearingFor($supplierId, $tx, false) !== null) {
                return ['action' => 'skipped', 'reason' => 'payment_matched'];
            }
            if ($this->transfers !== null && $this->transfers->detectUnlessOverridden($supplierId, $txId, $rule) !== null) {
                return ['action' => 'skipped', 'reason' => 'own_transfer'];
            }
            return $this->ruleSuggestion($supplierId, $tx, $rule, null, 'pending', round(abs((float) $tx['amount']), 2));
        });
    }

    /**
     * Okamžité použití pravidla, které uživatel právě založil z konkrétního pohybu.
     *
     * Založení pravidla z pohybu je výslovný pokyn „tenhle pohyb účtuj takhle", proto
     * se návrh rovnou schválí stejnou cestou jako tlačítko Schválit v Automatice
     * (čítač použití, série potvrzení, embedding). Pojistky zůstávají: spárovaná
     * úhrada dokladu se pravidlem neúčtuje, uzavřené období skončí jako blokovaný
     * návrh, měna a shoda se ověří znovu. Už zaúčtovaný pohyb se nepřepisuje, volající
     * dostane informaci, zda se jeho kontace od pravidla liší, a nabídne přeúčtování.
     *
     * @return array{status:string, reason?:?string, entry_id?:int, suggestion_id?:int, same_accounts?:bool}
     */
    public function applyRuleToTransaction(int $supplierId, int $txId, int $ruleId, ?int $userId = null): array
    {
        return (new DimensionPeriodGuard($this->db))->transaction(
            fn (): array => $this->applyRuleToTransactionLocked($supplierId, $txId, $ruleId, $userId),
        );
    }

    private function applyRuleToTransactionLocked(int $supplierId, int $txId, int $ruleId, ?int $userId = null): array
    {
        $tx = $this->lockTransaction($supplierId, $txId);
        $rule = $this->rules->find($supplierId, $ruleId);
        if ($tx === null || $rule === null) {
            return ['status' => 'skipped', 'reason' => $tx === null ? 'transaction_not_found' : 'rule_not_found'];
        }
        if ((string) ($tx['source'] ?? 'statement') !== 'statement') {
            return ['status' => 'skipped', 'reason' => 'email_notice_provisional'];
        }
        if ((string) $tx['match_status'] === 'ignored') {
            return ['status' => 'skipped', 'reason' => 'ignored'];
        }
        if (BankTransactionPostingScope::requiresMigrationReview($tx)) {
            return ['status' => 'skipped', 'reason' => BankTransactionPostingScope::MIGRATION_REVIEW_REASON];
        }
        if (in_array((string) $tx['match_status'], ['auto_exact', 'auto_partial', 'manual'], true)
            || !empty($tx['has_explicit_allocation'])
            || $this->cardClearingFor($supplierId, $tx, false) !== null) {
            return ['status' => 'skipped', 'reason' => 'payment_matched'];
        }

        $entry = $this->journal->findBySource($supplierId, 'bank', $txId);
        if ($entry !== null && ($entry['reversed_by'] ?? null) === null) {
            $codes = $this->liveBankEntryCodes($supplierId, $txId) ?? [];
            $nonBank = (float) $tx['amount'] > 0
                ? (string) $rule['credit_account_code']
                : (string) $rule['debit_account_code'];
            return [
                'status' => 'already_posted',
                'entry_id' => (int) $entry['id'],
                'same_accounts' => count($codes) === 2 && in_array($nonBank, $codes, true),
            ];
        }

        $res = $this->suggestRuleForBackfill($supplierId, $txId, $ruleId, $userId);
        if (($res['action'] ?? '') !== 'suggested') {
            return ['status' => 'skipped', 'reason' => $res['reason'] ?? null];
        }
        $suggestionId = (int) ($res['suggestion_id'] ?? 0);
        $sug = $suggestionId > 0 ? $this->suggestions->find($supplierId, $suggestionId) : null;
        if ($sug === null || (int) ($sug['rule_id'] ?? 0) !== $ruleId || (string) $sug['source'] !== 'rule') {
            return ['status' => 'suggested', 'reason' => $res['reason'] ?? null, 'suggestion_id' => $suggestionId];
        }
        if ((string) $sug['status'] !== 'pending') {
            return [
                'status' => (string) $sug['status'] === 'blocked' ? 'blocked' : 'suggested',
                'reason' => $sug['note'] !== null ? (string) $sug['note'] : null,
                'suggestion_id' => $suggestionId,
            ];
        }
        try {
            $entryId = $this->approveSuggestion($supplierId, $suggestionId, ['user_id' => $userId, 'posted_by' => $userId]);
        } catch (PostingException $e) {
            return ['status' => 'suggested', 'reason' => $e->errorCode, 'suggestion_id' => $suggestionId];
        }
        return ['status' => 'posted', 'entry_id' => $entryId, 'suggestion_id' => $suggestionId];
    }

    /** @return array{action:string,reason?:string,entry_id?:int,suggestion_id?:int} */
    private function applyDetection(
        int $supplierId,
        array $tx,
        DetectionResult $detected,
        ?int $userId,
        bool $suggestOnly,
    ): array {
        if ($this->policy === null) {
            return ['action' => 'skipped', 'reason' => 'policy_unavailable'];
        }
        $txId = (int) $tx['id'];
        $existing = $this->journal->findBySource($supplierId, 'bank', $txId);
        if ($existing !== null && ($existing['reversed_by'] ?? null) === null) {
            return ['action' => 'skipped', 'reason' => 'already_posted'];
        }
        $amount = round(abs((float) $tx['amount']), 2);
        $anomaly = $this->hasAnomaly($supplierId, $tx);
        $decision = $this->policy->decide($supplierId, new PolicyInput(
            $detected->operationType,
            $detected->source,
            $detected->confidence,
            $amount,
            'CZK',
            (string) $tx['posted_at'],
            $detected->debitAccountCode,
            $detected->creditAccountCode,
            detectorKey: $detected->detectorKey,
            autoAllowed: $detected->autoAllowed,
            anomaly: $anomaly,
        ));
        $kind = $suggestOnly && $decision->decision === 'auto' ? 'suggest' : $decision->decision;
        $note = $decision->note ?? $detected->note;
        if ($kind === 'skip') {
            return ['action' => 'skipped', 'reason' => 'detector_off'];
        }
        if ($kind === 'auto') {
            $pdo = $this->db->pdo();
            $ownTx = !$pdo->inTransaction();
            if ($ownTx) {
                $pdo->beginTransaction();
            }
            try {
                $entryId = $this->posting->postDocument($supplierId, 'bank', $txId, $this->withBankAnalytic($supplierId, $tx, [
                    $this->line($detected->debitAccountCode, 'debit', $amount),
                    $this->line($detected->creditAccountCode, 'credit', $amount),
                ]), [
                    'entry_date' => (string) $tx['posted_at'],
                    'document_date' => (string) $tx['posted_at'],
                    // Popis z detektoru je VĚCNÝ OBSAH („Záloha na daň z příjmů"),
                    // ne identifikace pohybu — proto vstupuje jako detail, ne místo
                    // celého popisu. Sám o sobě je u desítek plateb shodný.
                    'description' => $this->entryDescription($tx, $detected->description),
                    'posted' => true,
                    'user_id' => $userId,
                    'posted_by' => $userId,
                ]);
                $this->markSchedulePaid($supplierId, $detected->scheduleId, $tx);
                $this->suggestions->supersedePendingForTx($supplierId, $txId, 'overwritten_by_auto');
                $suggestionId = $this->suggestions->createAutoPosted([
                    'supplier_id' => $supplierId,
                    'bank_transaction_id' => $txId,
                    'rule_id' => null,
                    'source' => $detected->source,
                    'debit_account_code' => $detected->debitAccountCode,
                    'credit_account_code' => $detected->creditAccountCode,
                    'amount' => $amount,
                    'description' => $detected->description ?: $this->entryDescription($tx),
                    'journal_entry_id' => $entryId,
                    'confidence' => $detected->confidence,
                    'detector' => $detected->detectorKey,
                    'operation_type' => $detected->operationType,
                    'tax_advance_schedule_id' => $detected->scheduleId,
                    'note' => $note,
                ]);
                if ($ownTx) {
                    $pdo->commit();
                }
            } catch (\Throwable $e) {
                if ($ownTx && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
            return ['action' => 'posted', 'reason' => 'detector', 'entry_id' => $entryId, 'suggestion_id' => $suggestionId];
        }
        $status = in_array($kind, ['needs_input', 'blocked'], true) ? $kind : 'pending';
        $pending = $this->suggestions->pendingForTx($supplierId, $txId);
        if ($pending !== null && (
            (string) $pending['source'] !== $detected->source
            || (string) ($pending['detector'] ?? '') !== $detected->detectorKey
            || (string) ($pending['operation_type'] ?? '') !== $detected->operationType
            || (int) ($pending['tax_advance_schedule_id'] ?? 0) !== (int) ($detected->scheduleId ?? 0)
            || (string) $pending['debit_account_code'] !== $detected->debitAccountCode
            || (string) $pending['credit_account_code'] !== $detected->creditAccountCode
            || abs((float) $pending['amount'] - $amount) > 0.00001
            || abs((float) ($pending['confidence'] ?? 0) - $detected->confidence) > 0.00001
            || (string) ($pending['status'] ?? '') !== $status
            || (string) ($pending['note'] ?? '') !== (string) ($note ?? '')
        )) {
            $this->suggestions->supersedePendingForTx($supplierId, $txId, 'overwritten_by_detector');
        }
        $result = $this->suggestions->createIfNoPending([
            'supplier_id' => $supplierId,
            'bank_transaction_id' => $txId,
            'rule_id' => null,
            'source' => $detected->source,
            'debit_account_code' => $detected->debitAccountCode,
            'credit_account_code' => $detected->creditAccountCode,
            'amount' => $amount,
            'description' => $detected->description ?: $this->entryDescription($tx),
            'status' => $status,
            'note' => $note,
            'confidence' => $detected->confidence,
            'detector' => $detected->detectorKey,
            'operation_type' => $detected->operationType,
            'tax_advance_schedule_id' => $detected->scheduleId,
        ]);
        if ($anomaly && $result['created']) {
            $this->anomalies?->recordDegraded($supplierId);
        }
        return ['action' => 'suggested', 'reason' => $note ?? 'detector', 'suggestion_id' => $result['id']];
    }

    /**
     * @param array<string,mixed> $tx
     * @param array<string,mixed> $rule
     * @return array{action:string, reason?:string, entry_id?:int, suggestion_id?:int}
     */
    private function applySingleRule(int $supplierId, array $tx, array $rule, ?int $userId, bool $suggestOnly = false): array
    {
        $foreignAmount = round(abs((float) $tx['amount']), 2);
        $currency = strtoupper($this->effectiveCurrency($tx));
        $fxRate = $currency === 'CZK' ? null : $this->paymentRateForDay($supplierId, $currency, (string) $tx['posted_at']);
        $absAmount = $fxRate === null ? $foreignAmount : round($foreignAmount * $fxRate, 2);
        $operationType = (string) (($rule['operation_type'] ?? null) ?: OperationType::BANK_RULE_CUSTOM);
        $anomaly = $this->hasAnomaly($supplierId, $tx);
        $decision = $this->policy?->decide($supplierId, new PolicyInput(
            $operationType,
            'rule',
            0.90,
            $absAmount,
            $currency,
            (string) $tx['posted_at'],
            (string) $rule['debit_account_code'],
            (string) $rule['credit_account_code'],
            rule: $rule,
            anomaly: $anomaly,
        ));
        $decisionKind = $decision?->decision ?? ((string) $rule['mode'] === 'auto' ? 'auto' : 'suggest');
        if ($suggestOnly && $decisionKind === 'auto') {
            $decisionKind = 'suggest';
        }
        $autoEligible = $decisionKind === 'auto';

        if ($autoEligible) {
            $postedAt = (string) $tx['posted_at'];
            try {
                $period = $this->periods->ensureOpenPeriodFor($supplierId, $postedAt);
                if (($period['status'] ?? 'open') !== 'open') {
                    return $this->ruleSuggestion($supplierId, $tx, $rule, 'period_closed', 'blocked', $absAmount);
                }
                // Dimenze pravidla a zápis buď spolu, nebo vůbec: chybějící povinná dimenze
                // vrátí obojí a pohyb skončí jako návrh k doplnění. Totéž přiřazení cílové
                // položce: zápis bez přiřazení by na jejím účtu založil přeplatek.
                $entryId = (new DimensionPeriodGuard($this->db))->transaction(function () use ($supplierId, $tx, $rule, $absAmount, $fxRate, $currency, $foreignAmount, $userId): int {
                    $entryId = $this->postByRule($supplierId, $tx, $rule, $absAmount, $fxRate, $currency, $foreignAmount, $userId);
                    $this->allocateRuleTarget($supplierId, $tx, $rule, $userId);
                    return $entryId;
                });
            } catch (\MyInvoice\Service\Accounting\OtherItemException) {
                // Položka už je uhrazená, stornovaná nebo platba převyšuje dluh: rozhodne člověk.
                return $this->ruleSuggestion($supplierId, $tx, $rule, 'other_item_unavailable', 'pending', $absAmount);
            } catch (PostingException $e) {
                if (in_array($e->errorCode, ['period_before_start', 'period_after_horizon', 'period_gap'], true)) {
                    return $this->ruleSuggestion($supplierId, $tx, $rule, $e->errorCode, 'blocked', $absAmount);
                }
                if ($e->errorCode === 'dimension_required') {
                    return $this->ruleSuggestion($supplierId, $tx, $rule, 'dimension_required', 'needs_input', $absAmount);
                }
                if (in_array($e->errorCode, ['period_not_open', 'no_accounting_period', 'entry_reversed'], true)) {
                    return $this->ruleSuggestion($supplierId, $tx, $rule, 'period_closed', 'blocked', $absAmount);
                }
                throw $e;
            }
            // Starší pending návrhy téže tx (learned / suggest éra pravidla) by po auto-postu
            // osiřely a jejich Odmítnout by falešně penalizovalo funkční pravidlo (R7).
            $this->suggestions->supersedePendingForTx($supplierId, (int) $tx['id'], 'overwritten_by_auto');
            $suggestionId = $this->suggestions->createAutoPosted([
                'supplier_id'         => $supplierId,
                'bank_transaction_id' => (int) $tx['id'],
                'rule_id'             => (int) $rule['id'],
                'source'              => 'rule',
                'debit_account_code'  => (string) $rule['debit_account_code'],
                'credit_account_code' => (string) $rule['credit_account_code'],
                'amount'              => $absAmount,
                'description'         => $this->entryDescription($tx),
                'journal_entry_id'    => $entryId,
                'confidence'          => 0.90,
                'operation_type'      => $operationType,
            ]);
            $this->rules->recordHit((int) $rule['id']);
            $this->activity->log('bank_rule.auto_posted', $userId, 'bank_transaction', (int) $tx['id'],
                ['rule_id' => (int) $rule['id'], 'entry_id' => $entryId]);
            return ['action' => 'posted', 'reason' => 'auto_rule', 'entry_id' => $entryId, 'suggestion_id' => $suggestionId];
        }

        if ($decisionKind === 'skip') {
            return ['action' => 'skipped', 'reason' => 'policy_off'];
        }
        $result = $this->ruleSuggestion(
            $supplierId,
            $tx,
            $rule,
            $decision?->note,
            in_array($decisionKind, ['needs_input', 'blocked'], true) ? $decisionKind : 'pending',
            $absAmount,
        );
        if ($anomaly) {
            $this->anomalies?->recordDegraded($supplierId);
        }
        return $result;
    }

    /**
     * Přiřadí zaúčtovaný pohyb cílové ostatní položce pravidla stejnou cestou jako ruční
     * přiřazení ({@see \MyInvoice\Service\Accounting\OtherItemService::allocate}: stav,
     * směr, měna, přeplatek a zaúčtování na účet položky). Pravidlo účtuje na účet položky
     * ({@see BankPostingRuleValidator::otherItemTarget}), takže druhý zápis nevzniká.
     *
     * @param array<string,mixed> $tx
     * @param array<string,mixed> $rule
     * @throws \MyInvoice\Service\Accounting\OtherItemException
     */
    private function allocateRuleTarget(int $supplierId, array $tx, array $rule, ?int $userId): void
    {
        if ($this->otherItems === null || ($rule['other_item_id'] ?? null) === null) {
            return;
        }
        $itemId = (int) $rule['other_item_id'];
        $txId = (int) $tx['id'];
        $amount = round(abs((float) $tx['amount']), 2);
        $this->otherItems->allocate($supplierId, $itemId, ['bank_transaction_id' => $txId, 'amount' => $amount], $userId);
        $this->db->pdo()->prepare(
            "UPDATE other_item_allocations SET auto_match_reason = 'bank_rule'
              WHERE supplier_id = ? AND other_item_id = ? AND bank_transaction_id = ? AND reversed_on IS NULL"
        )->execute([$supplierId, $itemId, $txId]);
        $this->activity->log('other_item.payment_auto_matched', $userId, 'other_item', $itemId,
            ['bank_transaction_id' => $txId, 'match' => 'bank_rule', 'rule_id' => (int) $rule['id']],
            null, null, $supplierId);
    }

    /**
     * Automatické zaúčtování pohybu podle pravidla včetně zápisu jeho dimenzí k pohybu.
     *
     * @param array<string,mixed> $tx
     * @param array<string,mixed> $rule
     */
    private function postByRule(int $supplierId, array $tx, array $rule, float $absAmount, ?float $fxRate, string $currency, float $foreignAmount, ?int $userId): int
    {
        $postedAt = (string) $tx['posted_at'];
        (new BankRuleDimensions($this->db))->applyToTransaction($supplierId, (int) $tx['id'], (int) $rule['id']);
        return $this->posting->postDocument($supplierId, 'bank', (int) $tx['id'], $this->withBankAnalytic($supplierId, $tx, [
            $fxRate === null
                ? $this->line((string) $rule['debit_account_code'], 'debit', $absAmount)
                : $this->withFxTrace($this->line((string) $rule['debit_account_code'], 'debit', $absAmount), $currency, $fxRate, $foreignAmount),
            $fxRate === null
                ? $this->line((string) $rule['credit_account_code'], 'credit', $absAmount)
                : $this->withFxTrace($this->line((string) $rule['credit_account_code'], 'credit', $absAmount), $currency, $fxRate, $foreignAmount),
        ]), [
            'entry_date'    => $postedAt,
            'document_date' => $postedAt,
            // Popis pravidla je věcný obsah, ne identifikace pohybu — viz
            // stejné místo u detektoru výš.
            'description'   => $this->entryDescription($tx, (string) ($rule['description'] ?? '')),
            'posted'        => true,
            'user_id'       => $userId,
            'posted_by'     => $userId,
        ]);
    }

    /**
     * @param array<string,mixed> $sug
     * @return array<string,mixed>|null
     */
    private function suggestionRule(int $supplierId, array $sug): ?array
    {
        return (string) $sug['source'] === 'rule' && $sug['rule_id'] !== null
            ? $this->rules->find($supplierId, (int) $sug['rule_id']) : null;
    }

    /**
     * @param array<string,mixed> $tx
     * @param array<string,mixed> $rule
     * @return array{action:string, reason:string, suggestion_id:int, created:bool}
     */
    private function ruleSuggestion(
        int $supplierId,
        array $tx,
        array $rule,
        ?string $note,
        string $status = 'pending',
        ?float $amount = null,
    ): array
    {
        $res = $this->suggestions->createIfNoPending([
            'supplier_id'         => $supplierId,
            'bank_transaction_id' => (int) $tx['id'],
            'rule_id'             => (int) $rule['id'],
            'source'              => 'rule',
            'debit_account_code'  => (string) $rule['debit_account_code'],
            'credit_account_code' => (string) $rule['credit_account_code'],
            'amount'              => $amount ?? round(abs((float) $tx['amount']), 2),
            'description'         => $this->entryDescription($tx),
            'note'                => $note,
            'status'              => $status,
            'confidence'          => (string) ($rule['mode'] ?? 'suggest') === 'auto' ? 0.90 : 0.70,
            'operation_type'      => (string) (($rule['operation_type'] ?? null) ?: OperationType::BANK_RULE_CUSTOM),
        ]);
        return [
            'action' => 'suggested',
            'reason' => $note ?? 'rule',
            'suggestion_id' => $res['id'],
            'created' => $res['created'],
        ];
    }

    // ── approve / reject / postManual / unpost ──────────────────────────────────

    /**
     * Naváže historickou úhradu zaplacené faktury na příchozí pohyb, dřív než se staví
     * řádky. Import, schválení návrhu i náhled musí projít touž cestou: bez ní skončí
     * pohyb, jehož předpis se zaúčtoval až po importu výpisu, v `already_paid_verify`
     * a z UI se s ním nedá pohnout.
     *
     * @param array<string,mixed> $tx
     */
    private function reconcileLegacyIncoming(int $supplierId, array $tx): void
    {
        if ((float) $tx['amount'] > 0.0 && $this->legacyPayments !== null) {
            $this->legacyPayments->reconcileMatchedIncoming($supplierId, (int) $tx['id']);
        }
    }

    /**
     * Řádky náhledu po rekonciliaci, kterou by provedlo zaúčtování. Náhled nic
     * nezapisuje, takže se rekonciliace po sestavení řádků vrátí zpět.
     *
     * @param array<string,mixed> $tx
     * @return list<array<string,mixed>>
     */
    private function previewMatchedLines(int $supplierId, array $tx): array
    {
        if ((float) $tx['amount'] <= 0.0 || $this->legacyPayments === null) {
            return $this->buildMatched($supplierId, $tx)['lines'];
        }
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        } else {
            $pdo->exec('SAVEPOINT preview_legacy_reconcile');
        }
        try {
            $this->reconcileLegacyIncoming($supplierId, $tx);
            return $this->buildMatched($supplierId, $tx)['lines'];
        } catch (\Throwable $e) {
            // Odvolaná transakce savepoint nemá; ROLLBACK TO ve finally by ji přemaskoval.
            TransactionFailure::rollbackIfAborted($pdo, $e);
            throw $e;
        } finally {
            if ($pdo->inTransaction()) {
                $ownTx ? $pdo->rollBack() : $pdo->exec('ROLLBACK TO SAVEPOINT preview_legacy_reconcile');
            }
        }
    }

    public function previewTransaction(int $supplierId, int $txId): array
    {
        if (!$this->txOwnedBySupplier($txId, $supplierId)) {
            throw new PostingException('not_found', 'Transakce nenalezena.', 404);
        }
        $tx = $this->loadTx($txId);
        if ($tx === null) throw new PostingException('not_found', 'Transakce nenalezena.', 404);
        $matched = !empty($tx['has_explicit_allocation'])
            || (in_array((string) $tx['match_status'], ['auto_exact', 'auto_partial', 'manual'], true)
                && (!empty($tx['matched_invoice_id']) || !empty($tx['matched_purchase_invoice_id'])));
        $bank = $this->previews?->code($supplierId, $tx, '221');
        $result = ['bank_account_code' => $bank['code'] ?? null, 'matched' => $matched,
            'lines' => [], 'resolved' => $bank['resolved'] ?? false, 'reason' => null,
            // Platba kartou: analytika mezičlenu, případně karta/analytika, která při
            // zaúčtování teprve vznikne (náhled nic nezakládá).
            'card_clearing' => $this->cardClearingFor($supplierId, $tx, false)];
        try {
            if ((string) ($tx['source'] ?? 'statement') !== 'statement') {
                throw new PostingException('email_notice_provisional', 'Avízo se neúčtuje.');
            }
            $this->assertPostableTx($tx, true, false);
            if (!$matched) return $result;
            $lines = $this->previewMatchedLines($supplierId, $tx);
            PostingService::assertBalanced($lines);
            foreach ($lines as $i => $line) {
                $preview = $this->previews?->code($supplierId, $tx, (string) $line['account_code']);
                $lines[$i]['account_code'] = $preview['code'] ?? $line['account_code'];
                $result['resolved'] = $result['resolved'] && ($preview['resolved'] ?? false);
            }
            $result['lines'] = JournalPairer::stripPairKeys($lines);
            if ($result['lines'] !== []) {
                $result['match_fingerprint'] = $this->matchedPreviewFingerprint($supplierId, $tx, $result['lines']);
            }
        } catch (PostingException $e) {
            $result['reason'] = $e->errorCode;
            $result['message'] = $e->getMessage();
        }
        return $result;
    }

    private function matchedPreviewFingerprint(int $supplierId, array $tx, array $lines): string
    {
        $txId = (int) $tx['id'];
        $stmt = $this->db->pdo()->prepare(
            'SELECT invoice_id, purchase_invoice_id, amount FROM payment_matches
              WHERE supplier_id = ? AND bank_transaction_id = ? ORDER BY id'
        );
        $stmt->execute([$supplierId, $txId]);
        $matches = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt = $this->db->pdo()->prepare(
            'SELECT invoice_id, amount, currency FROM invoice_payments
              WHERE supplier_id = ? AND bank_transaction_id = ? ORDER BY id'
        );
        $stmt->execute([$supplierId, $txId]);
        $payments = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return hash('sha256', json_encode([
            $supplierId, $txId, $tx['posted_at'], $tx['amount'], $this->effectiveCurrency($tx),
            $tx['original_amount'], $tx['original_currency'], $tx['matched_invoice_id'], $matches, $payments,
            self::matchedPreviewLinesSignature($lines),
        ], JSON_THROW_ON_ERROR));
    }

    private static function matchedPreviewLinesSignature(array $lines): array
    {
        return array_map(static fn (array $line): array => [
            $line['account_code'], $line['side'], round((float) $line['amount'], 2),
            $line['currency_code'] ?? null, $line['fx_rate'] ?? null, $line['amount_foreign'] ?? null, $line['line_text'] ?? null,
        ], $lines);
    }

    public function previewSuggestion(int $supplierId, int $suggestionId): array
    {
        $sug = $this->suggestions->find($supplierId, $suggestionId);
        if ($sug === null) {
            throw new PostingException('not_found', 'Návrh nenalezen.', 404);
        }
        if ((string) $sug['status'] !== 'pending') {
            throw new PostingException('suggestion_not_pending', 'Návrh už byl vyřízen.', 409);
        }
        if (in_array((string) $sug['source'], BankPostingSuggestionRepository::AI_SOURCES, true)) {
            throw new PostingException('ai_bulk_forbidden', 'AI návrhy nelze zpracovat hromadně.', 422);
        }

        $txId = (int) $sug['bank_transaction_id'];
        $tx = $this->loadTx($txId);
        if ($tx === null) {
            throw new PostingException('not_found', 'Transakce nenalezena.', 404);
        }
        $source = (string) $sug['source'];
        $currency = strtoupper($this->effectiveCurrency($tx));
        $existing = $this->journal->findBySource($supplierId, 'bank', $txId);
        if ($existing !== null && ($existing['reversed_by'] ?? null) === null) {
            throw new PostingException('already_posted', 'Transakce už je zaúčtovaná.', 409);
        }

        if (in_array($source, ['rule', 'learned'], true) && $this->transfers !== null) {
            $transfer = $this->transfers->detectUnlessOverridden($supplierId, $txId, $this->suggestionRule($supplierId, $sug));
            if ($transfer !== null && $transfer['cross_currency']) {
                throw new PostingException('cross_currency_manual_only', 'Převod mezi měnami se účtuje ručně.', 409);
            }
            if ($transfer !== null && !$this->transfers->matchesDetectedPosting($supplierId, $sug)) {
                throw new PostingException('suggestion_replaced', 'Návrh musí být nahrazen rozpoznáním vlastního převodu.', 409);
            }
        }

        if ($source === 'payment_match') {
            $this->assertPostableTx($tx, true, false);
            $lines = (string) ($sug['note'] ?? '') === 'fee_gap'
                ? $this->buildIncomingFeeGap($supplierId, $tx, (float) $sug['amount'])['lines']
                : $this->buildMatched($supplierId, $tx)['lines'];
        } elseif ($source === 'transfer') {
            if ($this->transfers === null) {
                throw new PostingException('not_supported', 'Vlastní převody nejsou aktivní.', 409);
            }
            $transfer = $this->transfers->detectTransaction($supplierId, $txId);
            if ($transfer === null) {
                throw new PostingException('suggestion_replaced', 'Převod už nelze bezpečně rozpoznat.', 409);
            }
            if ($transfer['cross_currency']) {
                throw new PostingException('cross_currency_manual_only', 'Převod mezi měnami se účtuje ručně.', 409);
            }
            $lines = [
                $this->line((string) $sug['debit_account_code'], 'debit', (float) $sug['amount']),
                $this->line((string) $sug['credit_account_code'], 'credit', (float) $sug['amount']),
            ];
        } else {
            $rule = $source === 'rule' && $sug['rule_id'] !== null
                ? $this->rules->find($supplierId, (int) $sug['rule_id']) : null;
            $isForeignRule = $currency !== 'CZK'
                && $rule !== null
                && strtoupper((string) ($rule['applies_currency'] ?? 'CZK')) === $currency;
            $this->assertPostableTx($tx, $isForeignRule, false);
            $debit = (string) $sug['debit_account_code'];
            $credit = (string) $sug['credit_account_code'];
            $this->assertRuleAccounts($tx, $rule, $debit, $credit, false);
            $foreignAmount = round(abs((float) $tx['amount']), 2);
            if ($isForeignRule) {
                $this->assertFxResultAccounts((float) $tx['amount'], $debit, $credit);
                $fxRate = $this->paymentRateForDay($supplierId, $currency, (string) $tx['posted_at']);
                $amount = round($foreignAmount * $fxRate, 2);
                $lines = [
                    $this->withFxTrace($this->line($debit, 'debit', $amount), $currency, $fxRate, $foreignAmount),
                    $this->withFxTrace($this->line($credit, 'credit', $amount), $currency, $fxRate, $foreignAmount),
                ];
            } else {
                $lines = [
                    $this->line($debit, 'debit', $foreignAmount),
                    $this->line($credit, 'credit', $foreignAmount),
                ];
            }
        }

        PostingService::assertBalanced($lines);
        $baseCurrency = $currency !== 'CZK' && array_filter($lines, static fn (array $line): bool => isset($line['currency_code']))
            ? 'CZK' : $currency;
        // Náhled dopadu musí ukazovat kontaci PO analytických přepisech — jinak uživatel
        // hromadně schvaluje `261/221`, kdežto do deníku spadne `261.100/221.400`.
        $resolved = true;
        foreach ($lines as $i => $line) {
            $preview = $this->previews?->code($supplierId, $tx, (string) $line['account_code']);
            if ($preview === null) {
                continue;
            }
            $lines[$i]['account_code'] = $preview['code'];
            $resolved = $resolved && $preview['resolved'];
        }
        return [
            'suggestion_id' => $suggestionId,
            'bank_transaction_id' => $txId,
            'currency' => $baseCurrency,
            'lines' => JournalPairer::stripPairKeys($lines),
            'accounts_resolved' => $resolved,
        ];
    }

    public function approveSuggestion(
        int $supplierId,
        int $suggestionId,
        array $meta,
        array $overrides = [],
        ?int $selectedRuleId = null,
    ): int
    {
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $candidate = $this->suggestions->find($supplierId, $suggestionId);
            $txId = (int) ($candidate['bank_transaction_id'] ?? 0);
            $tx = $this->lockTransaction($supplierId, $txId);
            if ($tx === null) {
                throw new PostingException('not_found', 'Transakce nenalezena.', 404);
            }
            $sug = $this->suggestions->findForUpdate($supplierId, $suggestionId);
            if ($sug !== null && (int) $sug['bank_transaction_id'] !== $txId) {
                throw new PostingException('not_found', 'Transakce nenalezena.', 404);
            }
            if ($sug === null) {
                throw new PostingException('not_found', 'Návrh nenalezen.', 404);
            }
            if (!in_array((string) $sug['status'], ['pending', 'needs_input', 'blocked'], true)) {
                throw new PostingException('suggestion_not_pending', 'Návrh už byl vyřízen.', 409);
            }
            ($this->payrollEvidence ?? new PayrollBankEvidenceGuard($this->db))
                ->assertAvailableForBankPosting((int) $sug['bank_transaction_id']);
            if (in_array((string) $sug['source'], ['rule', 'learned'], true) && $this->transfers !== null) {
                $transfer = $this->transfers->detectUnlessOverridden(
                    $supplierId,
                    (int) $sug['bank_transaction_id'],
                    $this->suggestionRule($supplierId, $sug),
                );
                if ($transfer !== null) {
                    if ($transfer['cross_currency']) {
                        throw new PostingException('cross_currency_manual_only', 'Převod mezi měnami se účtuje ručně.', 409);
                    }
                    if ($overrides !== []) {
                        throw new PostingException('override_not_allowed', 'Kontaci vlastního převodu nelze přepsat.', 422);
                    }
                    if ($this->transfers->matchesDetectedPosting($supplierId, $sug)) {
                        $entryId = $this->transfers->approveLeg($supplierId, $sug, $meta);
                        if ($ownTx) {
                            $pdo->commit();
                        }
                        $this->enqueueBankEmbedding($supplierId, (int) $sug['bank_transaction_id']);
                        return $entryId;
                    }
                    $this->transfers->replaceForReview($supplierId, (int) $sug['bank_transaction_id']);
                    if ($ownTx) $pdo->commit();
                    throw new PostingException(
                        'suggestion_replaced',
                        'Návrh byl nahrazen rozpoznáním vlastního převodu; zkontrolujte nový návrh.',
                        409,
                    );
                }
            }
            if ((string) $sug['source'] === 'transfer') {
                if ($overrides !== []) {
                    throw new PostingException('override_not_allowed', 'Kontaci vlastního převodu nelze přepsat.', 422);
                }
                if ($this->transfers === null) {
                    throw new PostingException('not_supported', 'Vlastní převody nejsou aktivní.', 409);
                }
                $entryId = $this->transfers->approveLeg($supplierId, $sug, $meta);
                if ($ownTx) {
                    $pdo->commit();
                }
                $this->enqueueBankEmbedding($supplierId, (int) $sug['bank_transaction_id']);
                return $entryId;
            }
            $txId = (int) $sug['bank_transaction_id'];
            if ($tx === null) {
                throw new PostingException('not_found', 'Transakce nenalezena.', 404);
            }
            $source = (string) $sug['source'];
            $currency = strtoupper($this->effectiveCurrency($tx));
            if ($selectedRuleId !== null) {
                $selectedRule = $this->rules->find($supplierId, $selectedRuleId);
                $direction = (float) $tx['amount'] > 0 ? 'incoming' : 'outgoing';
                if ((string) ($sug['note'] ?? '') !== 'rule_conflict'
                    || $selectedRule === null
                    || !(bool) $selectedRule['is_active']
                    || (string) $selectedRule['direction'] !== $direction
                    || !$this->ruleMatcher->matching($selectedRule, $this->matchTxArray($supplierId, $tx))) {
                    throw new PostingException('invalid_rule_selection', 'Vybrané pravidlo už této transakci neodpovídá.', 422);
                }
                $pdo->prepare(
                    'UPDATE bank_posting_suggestions
                        SET rule_id=?, source="rule", debit_account_code=?, credit_account_code=?, note=NULL
                      WHERE id=? AND supplier_id=?'
                )->execute([
                    $selectedRuleId,
                    (string) $selectedRule['debit_account_code'],
                    (string) $selectedRule['credit_account_code'],
                    $suggestionId,
                    $supplierId,
                ]);
                $sug['rule_id'] = $selectedRuleId;
                $sug['source'] = 'rule';
                $sug['debit_account_code'] = (string) $selectedRule['debit_account_code'];
                $sug['credit_account_code'] = (string) $selectedRule['credit_account_code'];
                $sug['note'] = null;
                $source = 'rule';
            }
            $rule = $source === 'rule' && $sug['rule_id'] !== null
                ? $this->rules->find($supplierId, (int) $sug['rule_id']) : null;
            $isForeignRule = $currency !== 'CZK'
                && $rule !== null
                && strtoupper((string) ($rule['applies_currency'] ?? 'CZK')) === $currency;
            $this->assertPostableTx($tx, $source === 'payment_match' || $isForeignRule);
            $existing = $this->journal->findBySource($supplierId, 'bank', $txId);
            if ($existing !== null && ($existing['reversed_by'] ?? null) === null) {
                throw new PostingException('already_posted', 'Transakce už je zaúčtovaná.', 409);
            }

            if ($source === 'payment_match') {
                if ($overrides !== []) {
                    throw new PostingException('override_not_allowed', 'Kontaci spárované platby nelze přepsat.', 422);
                }
                if ((string) ($sug['note'] ?? '') === 'fee_gap') {
                    $lines = $this->buildIncomingFeeGap($supplierId, $tx, (float) $sug['amount'])['lines'];
                } else {
                    $this->reconcileLegacyIncoming($supplierId, $tx);
                    $lines = $this->buildMatched($supplierId, $tx, null, true)['lines'];
                }
            } else {
                $debit = $overrides['debit_account_code'] ?? (string) $sug['debit_account_code'];
                $credit = $overrides['credit_account_code'] ?? (string) $sug['credit_account_code'];
                $this->assertRuleAccounts($tx, $rule, $debit, $credit, $overrides !== []);
                $foreignAmount = round(abs((float) $tx['amount']), 2);
                if ($isForeignRule) {
                    $this->assertFxResultAccounts((float) $tx['amount'], $debit, $credit);
                    $fxRate = $this->paymentRateForDay($supplierId, $currency, (string) $tx['posted_at']);
                    $absAmount = round($foreignAmount * $fxRate, 2);
                    $lines = [
                        $this->withFxTrace($this->line($debit, 'debit', $absAmount), $currency, $fxRate, $foreignAmount),
                        $this->withFxTrace($this->line($credit, 'credit', $absAmount), $currency, $fxRate, $foreignAmount),
                    ];
                } else {
                    $lines = [
                        $this->line($debit, 'debit', $foreignAmount),
                        $this->line($credit, 'credit', $foreignAmount),
                    ];
                }
            }

            // Dimenze pravidla a zápis buď spolu, nebo vůbec: schválení volané uvnitř cizí
            // transakce (použití pravidla na pohyby) při chybě zápisu nesmí nechat dimenze na pohybu.
            $entryId = (new DimensionPeriodGuard($this->db))->transaction(function () use ($supplierId, $txId, $tx, $lines, $rule, $meta): int {
                if ($rule !== null) {
                    (new BankRuleDimensions($this->db))->applyToTransaction($supplierId, $txId, (int) $rule['id']);
                }
                return $this->posting->postDocument($supplierId, 'bank', $txId, $this->withBankAnalytic($supplierId, $tx, $lines), [
                    'entry_date'    => (string) $tx['posted_at'],
                    'document_date' => (string) $tx['posted_at'],
                    'description'   => $this->entryDescription($tx),
                    'posted'        => true,
                    'user_id'       => $meta['user_id'] ?? null,
                    'posted_by'     => $meta['posted_by'] ?? ($meta['user_id'] ?? null),
                ]);
            });
            // Schválený návrh pravidla s cílovou položkou ji uhradí jako automatika. Přepsaná
            // kontace míří jinam; nedostupnou položku (uhrazenou, stornovanou) přiřadí člověk
            // z jejího detailu, zápis schválení zůstává.
            if ($rule !== null && $overrides === [] && ($rule['other_item_id'] ?? null) !== null) {
                try {
                    (new DimensionPeriodGuard($this->db))->transaction(
                        fn () => $this->allocateRuleTarget($supplierId, $tx, $rule, $meta['user_id'] ?? null),
                    );
                } catch (\MyInvoice\Service\Accounting\OtherItemException) {
                }
            }

            $this->suggestions->markApproved($supplierId, $suggestionId, $entryId, $meta['user_id'] ?? null);
            $this->markSchedulePaid($supplierId, $sug['tax_advance_schedule_id'] ?? null, $tx);
            $this->afterCardBankPosted($supplierId, $txId, $meta['user_id'] ?? null);
            $overridden = $overrides !== [];
            if ($overridden) {
                $this->corrections?->fromSuggestion(
                    $supplierId,
                    'approve_override',
                    $sug,
                    $debit,
                    $credit,
                    $meta['user_id'] ?? null,
                );
            }
            if ($rule !== null) {
                if ($this->promotion !== null) {
                    $this->promotion->onApprove($supplierId, $rule, !$overridden, $meta['user_id'] ?? null);
                } else {
                    $this->rules->recordHit((int) $sug['rule_id']);
                }
            }

            if ($ownTx) {
                $pdo->commit();
            }
            $this->recordAiDecision($supplierId, $source, $txId, $overridden ? 'overridden_count' : 'accepted_count');
            $this->enqueueBankEmbedding($supplierId, $txId);
            return $entryId;
        } catch (\Throwable $e) {
            if (TransactionFailure::rollbackIfAborted($pdo, $e)) {
                throw $e;
            }
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param array{user_id?:?int} $meta
     */
    public function rejectSuggestion(int $supplierId, int $suggestionId, array $meta, ?string $note = null): void
    {
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) $pdo->beginTransaction();
        try {
            $sug = $this->suggestions->findForUpdate($supplierId, $suggestionId);
            if ($sug === null) {
                throw new PostingException('not_found', 'Návrh nenalezen.', 404);
            }
            if (!in_array((string) $sug['status'], ['pending', 'needs_input', 'blocked'], true)) {
                throw new PostingException('suggestion_not_pending', 'Návrh už byl vyřízen.', 409);
            }
            $this->suggestions->markRejected($supplierId, $suggestionId, $note, $meta['user_id'] ?? null);
            $this->corrections?->fromSuggestion(
                $supplierId,
                'reject',
                $sug,
                null,
                null,
                $meta['user_id'] ?? null,
                $note,
            );
            if ($sug['rule_id'] !== null) {
                $res = $this->rules->recordReject((int) $sug['rule_id'], (int) $sug['bank_transaction_id']);
                if ($res['disabled']) {
                    $this->corrections?->ruleEvent(
                        $supplierId,
                        'rule_disabled',
                        (int) $sug['rule_id'],
                        $meta['user_id'] ?? null,
                        '3_rejects',
                    );
                    $this->activity->log('bank_rule.auto_disabled', $meta['user_id'] ?? null, 'bank_posting_rule',
                        (int) $sug['rule_id'], ['rejected_streak' => $res['streak']], supplierId: $supplierId);
                }
            }
            if ($ownTx) $pdo->commit();
            $this->recordAiDecision(
                $supplierId,
                (string) $sug['source'],
                (int) $sug['bank_transaction_id'],
                'rejected_count',
            );
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Ruční zaúčtování z UI. Vrací entry + volitelně založené pravidlo + learned hint.
     *
     * Dva režimy:
     *  - `debit_account_code` + `credit_account_code` → dvouřádkový zápis, obě strany na částku
     *    pohybu (dosavadní chování, beze změny),
     *  - `lines[]` → libovolný počet řádků s vlastními částkami. Nutné všude, kde se částka řádku
     *    liší od částky pohybu: prodej cenných papírů (odúčtování pořizovací ceny ≠ tržba),
     *    kurzový rozdíl, rozúčtování jedné platby na víc účtů. Dvouřádkový režim to z principu
     *    neumí — obě strany tam dostanou tutéž částku.
     *
     * Cizí měna je povolená (na rozdíl od automatiky): dvouřádkový režim přepočte částku pohybu
     * kurzem ke dni platby sám, v `lines[]` zadává uživatel částky rovnou v CZK (kurz pro
     * předvyplnění bankovní nohy dostane z fronty pohybů — {@see czkRateFor}). Cizoměnovou stopu
     * dostane bankovní noha v obou režimech.
     *
     * @param array{debit_account_code?:string, credit_account_code?:string, description?:?string,
     *   lines?:list<array{account_code:string, side:string, amount:float|int|string}>,
     *   create_rule?:array<string,mixed>} $input
     * @param array{user_id?:?int, posted_by?:?int} $meta
     * @return array{entry_id:int, rule_id:?int, rule_hint:?array<string,mixed>, warnings?:list<string>}
     */
    public function postPropertyClearing(\MyInvoice\Service\Property\Payments\Workflow\PaymentClearingIntent $intent): int
    {
        $intent->assertConnection($this->db);
        $intent->current('bank');
        return $this->journal->insertPropertyClearing($intent);
    }

    /** @param array<string,mixed> $tx */
    public function supportsEuroOtherItemStatement(int $supplierId, array $tx, bool $currentRead = false): bool
    {
        if ($this->effectiveCurrency($tx) !== 'EUR' || ($tx['statement_currency'] ?? null) !== 'EUR'
            || ($tx['source'] ?? null) !== 'statement' || !empty($tx['card_last4'])
            || BankTransactionPostingScope::requiresMigrationReview($tx)) {
            return false;
        }
        $accounts = new SupplierBankAccountRepository($this->db, new BankStatementOwnershipResolver($this->db));
        $own = $accounts->matchCounterparty($supplierId, (string) $tx['recipient_account'], $tx['recipient_bank'], false, $currentRead);
        return $own !== null && $own['currency'] === 'EUR' && $own['kind'] !== BankAnalyticAssigner::CREDIT_CARD_KIND;
    }

    /**
     * Korunový pohyb z vlastního korunového účtu, kterým banka uhradila eurovou ostatní
     * položku (směnu provedla banka). Platební karty a pohyby k revizi po převodu se nepoužijí.
     *
     * @param array<string,mixed> $tx
     */
    public function supportsCzkOtherItemForeignPayment(array $tx): bool
    {
        return $this->effectiveCurrency($tx) === 'CZK' && in_array($tx['statement_currency'] ?? null, [null, 'CZK'], true)
            && empty($tx['card_last4']) && !BankTransactionPostingScope::requiresMigrationReview($tx);
    }

    /**
     * Zaúčtuje bankovní pohyb, který hradí jednu nebo víc eurových ostatních položek.
     *
     * Eurový pohyb vlastního eurového účtu: banka v Kč kurzem dne úhrady s eurovou stopou,
     * součet úhrad položek se musí rovnat celému pohybu. Korunový pohyb: banka ve skutečné
     * částce v Kč; úrok a poplatek se přepočtou kurzem, kterým banka směnila (Kč pohybu
     * za součet úhrad v EUR). Jistina každé položky odchází v její korunové účetní hodnotě
     * s eurovou stopou a vlastním textem řádku ({@see OtherItemForeignBalance::paymentLineText}),
     * kterým zápis dokládá úhradu právě této položky. Rozdíl vyrovná 563/663.
     *
     * @param list<array{item_id:int,account:string,principal:float,carrying:float,
     *   components:list<array{account:string,amount:float}>}> $settlements
     * @param array<string,mixed> $meta
     */
    public function postOtherItemEuro(int $supplierId, int $txId, string $moneyAccount, array $settlements,
        ?string $description, array $meta): int
    {
        if (!$this->db->pdo()->inTransaction()) {
            throw new \LogicException('The EUR bank posting and its allocation require a shared transaction.');
        }
        $tx = $this->lockTransaction($supplierId, $txId);
        $euro = $tx !== null && $this->supportsEuroOtherItemStatement($supplierId, $tx, true);
        if ($tx === null || (!$euro && !$this->supportsCzkOtherItemForeignPayment($tx))) {
            throw new PostingException('foreign_payment_currency',
                'Pohyb musí pocházet z vlastního eurového účtu, nebo být korunovým pohybem z vlastního účtu.', 409);
        }
        if ($this->supplierMode($supplierId) !== 'double_entry') {
            throw new PostingException('not_double_entry', 'Firma nevede podvojné účetnictví.');
        }
        $this->assertPostableTx($tx, allowForeign: true);
        if ($this->journal->findActiveBySourceForUpdate($supplierId, 'bank', $txId) !== null) {
            throw new PostingException('already_posted', 'Transakce už je zaúčtovaná.', 409);
        }

        $amount = JournalLineAmount::cents($tx['amount']);
        $gross = abs($amount);
        $foreignTotal = 0;
        $items = [];
        foreach ($settlements as $settlement) {
            $principal = JournalLineAmount::cents($settlement['principal']);
            $carrying = JournalLineAmount::cents($settlement['carrying']);
            $parts = array_map(static fn (array $part): int => JournalLineAmount::cents($part['amount']), $settlement['components']);
            $itemId = (int) $settlement['item_id'];
            if ($principal < 0 || $carrying < 0 || ($principal > 0) !== ($carrying > 0) || isset($items[$itemId])
                || in_array(true, array_map(static fn (int $cents): bool => $cents <= 0, $parts), true)
                || $principal + array_sum($parts) <= 0) {
                throw new PostingException('allocation_mismatch', 'Složky eurové úhrady neodpovídají bankovnímu pohybu.', 409);
            }
            $items[$itemId] = true;
            $foreignTotal += $principal + array_sum($parts);
        }
        if ($gross <= 0 || $items === [] || ($euro && $foreignTotal !== $gross)) {
            throw new PostingException('allocation_mismatch', 'Složky eurové úhrady neodpovídají bankovnímu pohybu.', 409);
        }
        $bankAccount = $this->bankAnalytics?->analyticCodeFor($supplierId, $tx);
        if (!$euro) $bankAccount ??= $moneyAccount;
        if ($bankAccount === null || !str_starts_with($bankAccount, '221') || ($euro && $bankAccount === '221')
            || !in_array($moneyAccount, ['221', $bankAccount], true)) {
            throw new PostingException('foreign_payment_account', 'Pro úhradu použijte účetní analytiku bankovního účtu pohybu.', 409);
        }
        foreach ($settlements as $settlement) {
            foreach ([$settlement['account'], ...array_column($settlement['components'], 'account')] as $counter) {
                if (str_starts_with($counter, '221')) {
                    throw new PostingException('foreign_payment_account', 'Protiúčet eurové úhrady nesmí být bankovní účet.', 409);
                }
            }
        }

        $date = (string) $tx['posted_at'];
        $rate = $euro ? $this->paymentRateForDay($supplierId, 'EUR', $date) : null;
        $bankCzk = $euro ? PaymentExchangeRate::toCzkCents($gross, $rate) : $gross;
        // Korunová částka eur od začátku pohybu: kurz dne, u korunového pohybu poměr skutečně zaplacených Kč.
        $czkOf = static fn (int $foreign): int => $rate !== null
            ? PaymentExchangeRate::toCzkCents($foreign, $rate)
            : (int) bcdiv(bcadd(bcmul(bcmul((string) $gross, (string) $foreign), '2'), (string) $foreignTotal), bcmul((string) $foreignTotal, '2'), 0);
        $bankSide = $amount > 0 ? 'debit' : 'credit';
        $counterSide = $amount > 0 ? 'credit' : 'debit';
        $bankLine = $this->line($bankAccount, $bankSide, $bankCzk / 100);
        $lines = [$euro ? $this->withFxTrace($bankLine, 'EUR', $rate, $gross / 100) : $bankLine];
        $foreignSoFar = 0;
        $czkSoFar = 0;
        foreach ($settlements as $settlement) {
            foreach ($settlement['components'] as $part) {
                $foreignSoFar += JournalLineAmount::cents($part['amount']);
                $nextCzk = $czkOf($foreignSoFar);
                if ($nextCzk <= $czkSoFar) {
                    throw new PostingException('foreign_payment_component_rounding', 'Přepočet složky úhrady vychází na nulu Kč.', 409);
                }
                $lines[] = $this->line($part['account'], $counterSide, ($nextCzk - $czkSoFar) / 100);
                $czkSoFar = $nextCzk;
            }
        }
        foreach ($settlements as $settlement) {
            $principalCents = JournalLineAmount::cents($settlement['principal']);
            if ($principalCents <= 0) continue;
            if ($bankCzk <= $czkSoFar) {
                throw new PostingException('foreign_payment_component_rounding', 'Přepočet jistiny úhrady vychází na nulu Kč.', 409);
            }
            $carrying = JournalLineAmount::cents($settlement['carrying']);
            $lines[] = ['line_text' => OtherItemForeignBalance::paymentLineText((int) $settlement['item_id'])]
                + $this->withFxTrace($this->line($settlement['account'], $counterSide, $carrying / 100),
                    'EUR', $carrying / $principalCents, $principalCents / 100);
        }
        $this->appendFxDifference($lines, $supplierId, $date);
        (new BankRuleDimensions($this->db))->clearFromTransaction($supplierId, $txId);
        $entryId = $this->posting->postDocument($supplierId, 'bank', $txId, $lines, [
            'entry_date' => $date,
            'document_date' => $date,
            'description' => $description ?? $this->entryDescription($tx),
            'posted' => true,
            'user_id' => $meta['user_id'] ?? null,
            'posted_by' => $meta['posted_by'] ?? $meta['user_id'] ?? null,
        ]);
        $this->suggestions->supersedeMatchedForTx($supplierId, $txId);
        return $entryId;
    }

    public function postManual(int $supplierId, int $txId, array $input, array $meta): array
    {
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $tx = $this->lockTransaction($supplierId, $txId);
            if ($tx === null) {
                throw new PostingException('not_found', 'Transakce nenalezena.', 404);
            }
            if ($this->supplierMode($supplierId) !== 'double_entry') {
                throw new PostingException('not_double_entry', 'Firma nevede podvojné účetnictví.');
            }
            if ((string) ($tx['source'] ?? 'statement') !== 'statement') {
                throw new PostingException('email_notice_provisional', 'Avízo se neúčtuje.');
            }
            // Pravidlo z formuláře se ověří před zaúčtováním: neplatné nesmí nechat zápis
            // v deníku ani tehdy, když volající drží vnější transakci.
            $ruleData = isset($input['create_rule']) && is_array($input['create_rule']) && $input['create_rule'] !== []
                ? $this->ruleDataFromPayload($input['create_rule'])
                : null;
            // Ruční zaúčtování cizí měny povolené — automatika ji odmítá (pravidla pracují s CZK),
            // ale člověk s doklady v ruce ji zaúčtovat umí a jinak by pohyb visel navždy.
            $this->assertPostableTx($tx, allowForeign: true);
            $existing = $this->journal->findBySource($supplierId, 'bank', $txId);
            if ($existing !== null && ($existing['reversed_by'] ?? null) === null) {
                throw new PostingException('already_posted', 'Transakce už je zaúčtovaná.', 409);
            }

            $signedAmount  = (float) $tx['amount'];
            $currency      = strtoupper($this->effectiveCurrency($tx));
            $foreignAmount = round(abs($signedAmount), 2);
            $fxRate        = $currency === 'CZK'
                ? null
                : $this->paymentRateForDay($supplierId, $currency, (string) $tx['posted_at']);
            $absAmount     = $fxRate === null ? $foreignAmount : round($foreignAmount * $fxRate, 2);

            $rawLines = $input['lines'] ?? null;
            $fromMatch = ($input['from_match'] ?? false) === true;
            if ($fromMatch) {
                if ($ruleData !== null || $rawLines !== null || ($input['debit_account_code'] ?? '') !== ''
                    || ($input['credit_account_code'] ?? '') !== '') {
                    throw new PostingException('override_not_allowed', 'Kontaci spárované platby nelze přepsat.', 422);
                }
                if (BankTransactionPostingScope::requiresMigrationReview($tx)
                    || (empty($tx['has_explicit_allocation']) && empty($tx['matched_invoice_id']))) {
                    throw new PostingException('document_not_posted', 'Pohyb nemá doložené párování, podle kterého by šel zaúčtovat.');
                }
                $preview = $this->previewTransaction($supplierId, $txId);
                if (!isset($preview['match_fingerprint']) || ($input['match_fingerprint'] ?? '') !== $preview['match_fingerprint']) {
                    throw new PostingException('match_preview_changed', 'Párování nebo kontace se změnily. Otevřete zaúčtování znovu a potvrďte aktuální náhled.', 409);
                }
                $this->reconcileLegacyIncoming($supplierId, $tx);
                $lines = $this->buildMatched($supplierId, $tx, null, true)['lines'];
                [$debit, $credit] = $this->primaryPair($lines, $signedAmount);
            } elseif (is_array($rawLines) && $rawLines !== []) {
                // Pravidlo z rozúčtování nelze založit: multi-line smí saldokonta (viz manualLines),
                // pravidlo ne (H2) — jinak by se přes tuhle cestu dal blacklist obejít.
                if (isset($input['create_rule']) && is_array($input['create_rule']) && $input['create_rule'] !== []) {
                    throw new PostingException('validation_failed',
                        'Z rozúčtování na víc řádků nelze založit pravidlo — pravidlo dává smysl jen u dvojice MD/D.');
                }
                if (!empty($input['amounts_in_foreign'])) {
                    if ($fxRate === null) {
                        throw new PostingException('validation_failed', 'Částky v cizí měně jde zadat jen u cizoměnového pohybu.');
                    }
                    $lines = $this->foreignManualLines($rawLines, $signedAmount, $absAmount, $currency, $fxRate, $foreignAmount);
                } else {
                    $lines = $this->manualLines($rawLines, $signedAmount, $absAmount, $currency, $fxRate, $foreignAmount);
                }
                [$debit, $credit] = $this->primaryPair($lines, $signedAmount);
            } else {
                $debit  = trim((string) ($input['debit_account_code'] ?? ''));
                $credit = trim((string) ($input['credit_account_code'] ?? ''));
                if ($debit === '' || $credit === '') {
                    throw new PostingException('validation_failed', 'Zadej kontaci MD/D nebo řádky rozúčtování.');
                }
                // Saldokonto se tu — na rozdíl od pravidel (H2) — NEzakazuje. Zákaz mířil na
                // automatiku a do dvojice MD/D se dostal jen souběhem s R6 guardem; ruční
                // rozúčtování na víc řádků saldokonta odjakživa smí ({@see manualLines}) a
                // vzniká z něj TÝŽ zápis, takže zákaz nic nechránil — jen z nabídky vyřízl
                // celé 311/321/…, takže našeptávač po napsání „311" nenabídl ani 311.100.
                $this->assertBankSide($signedAmount, $debit, $credit);
                $lines = $fxRate === null
                    ? [
                        $this->line($debit, 'debit', $absAmount),
                        $this->line($credit, 'credit', $absAmount),
                    ]
                    : [
                        $this->withFxTrace($this->line($debit, 'debit', $absAmount), $currency, $fxRate, $foreignAmount),
                        $this->withFxTrace($this->line($credit, 'credit', $absAmount), $currency, $fxRate, $foreignAmount),
                    ];
            }

            $description = isset($input['description']) && trim((string) $input['description']) !== ''
                ? trim((string) $input['description'])
                : $this->entryDescription($tx);

            $pending = $this->suggestions->pendingForTx($supplierId, $txId);
            // Bankovní noha patří na analytiku vlastního účtu výpisu (#35) — stejně jako
            // u automatiky i schvalování návrhu. Ruční zaúčtování jako jediné tenhle krok
            // vynechávalo, takže holé '221' z modalu skončilo na syntetice a rozbilo
            // jednoúčtovou (a tím jednoměnovou) analytiku, kterou zbytek systému udržuje.
            $lines = $this->withBankAnalytic($supplierId, $tx, $lines);
            if ($fromMatch && self::matchedPreviewLinesSignature($lines) !== self::matchedPreviewLinesSignature($preview['lines'])) {
                throw new PostingException('match_preview_changed', 'Párování nebo kontace se změnily. Otevřete zaúčtování znovu a potvrďte aktuální náhled.', 409);
            }
            if (!$fromMatch && (!is_array($rawLines) || $rawLines === [])) {
                self::assertDistinctPairAccounts($lines);
            }
            $entryId = $this->posting->postDocument($supplierId, 'bank', $txId, $lines, [
                'entry_date'    => (string) $tx['posted_at'],
                'document_date' => (string) $tx['posted_at'],
                'description'   => $description,
                'posted'        => true,
                'user_id'       => $meta['user_id'] ?? null,
                'posted_by'     => $meta['posted_by'] ?? ($meta['user_id'] ?? null),
            ]);

            $ruleId = null;
            if ($ruleData !== null) {
                $ruleId = $this->rules->insert($supplierId, $ruleData, $meta['user_id'] ?? null);
                $this->activity->log('bank_rule.created', $meta['user_id'] ?? null, 'bank_posting_rule', $ruleId,
                    ['via' => 'post_manual', 'bank_transaction_id' => $txId]);
            }

            // Existující pending suggestion tx → superseded.
            $this->suggestions->supersedePendingForTx($supplierId, $txId, 'superseded');
            if ($pending !== null) {
                $this->corrections?->fromSuggestion(
                    $supplierId,
                    'manual_post',
                    $pending,
                    $debit,
                    $credit,
                    $meta['user_id'] ?? null,
                );
            } else {
                $this->corrections?->record($supplierId, [
                    'event_type' => 'manual_post',
                    'entity_type' => 'bank_transaction',
                    'entity_id' => $txId,
                    'suggestion_source' => 'manual',
                    'final_debit' => $debit,
                    'final_credit' => $credit,
                    'amount' => $absAmount,
                    'created_by' => $meta['user_id'] ?? null,
                ]);
            }

            if ($fromMatch) {
                $userId = $meta['user_id'] ?? null;
                $this->afterCardBankPosted($supplierId, $txId, $userId);
            }
            // I ruční kontace spárované úhrady nebo vratky zálohy mění, co konečná faktura zúčtuje.
            $warnings = $this->afterAdvancePaymentChanged($supplierId, $txId, $meta['user_id'] ?? null, $signedAmount);

            if ($ownTx) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if (TransactionFailure::rollbackIfAborted($pdo, $e)) {
                throw $e;
            }
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        // Ruční zaúčtování pohybu s čekajícím AI návrhem (i z dotazu „Zeptat se AI")
        // je rozhodnutí o tom návrhu: shodný protiúčet = přijatý, jiný = přepsaný.
        // Bankovní strana se bere z výpisu (analytika), rozhoduje jen protiúčet.
        if (isset($pending) && is_array($pending)) {
            $counterSide = $signedAmount >= 0 ? 'credit' : 'debit';
            $same = (string) ($pending[$counterSide . '_account_code'] ?? '') === ($counterSide === 'credit' ? $credit : $debit);
            $this->recordAiDecision($supplierId, (string) ($pending['source'] ?? ''), $txId, $same ? 'accepted_count' : 'overridden_count');
        }
        $this->enqueueBankEmbedding($supplierId, $txId);
        $hint = $ruleId === null ? $this->ruleHintFor($supplierId, $txId) : null;
        return ['entry_id' => $entryId, 'rule_id' => $ruleId, 'rule_hint' => $hint] + ($warnings !== [] ? ['warnings' => $warnings] : []);
    }

    /**
     * Řádky pro PŘEÚČTOVÁNÍ bankovního pohybu — tytéž kontroly jako u ručního
     * zaúčtování ({@see postManual}), ale bez zápisu. Volá {@see \MyInvoice\Service\Accounting\DocumentRepostService}.
     *
     * Existuje proto, že bankovní zápis má invarianty, které obecné přeúčtování
     * dokladu nezná a nesmí je obejít:
     *   - **pohyb na 221 musí sedět na částku výpisu** (Σ 221 MD − Σ 221 D = amount)
     *     — kontroluje {@see manualLines}; bez toho by se dal pohyb zaúčtovat na jinou
     *     částku, než jaká z účtu opravdu odešla,
     *   - **bankovní noha patří na analytiku vlastního účtu výpisu** (#35) — doplní
     *     {@see withBankAnalytic}; holé „221" z dialogu by skončilo na syntetice a
     *     rozbilo jednoúčtovou (a tím jednoměnovou) analytiku,
     *   - **avízo se neúčtuje** a ignorovaný pohyb taky ne,
     *   - **tenant** se ověřuje přes vlastnictví výpisu, ne přes číslo účtu
     *     (`bank_transactions` sloupec `supplier_id` nemá).
     *
     * Cizí měna se povoluje ze stejného důvodu jako u `postManual`: automatika ji
     * odmítá, ale člověk s doklady v ruce ji opravit umí.
     *
     * @param list<array<string,mixed>> $rawLines
     * @return list<array{account_code:string, side:string, amount:float}>
     */
    public function prepareRepostLines(int $supplierId, int $txId, array $rawLines, bool $currentRead = false): array
    {
        $tx = $currentRead ? $this->lockTransaction($supplierId, $txId) : $this->loadTx($txId);
        if ($tx === null || (!$currentRead && !$this->txOwnedBySupplier($txId, $supplierId))) {
            throw new PostingException('not_found', 'Transakce nenalezena.', 404);
        }
        if ($this->supplierMode($supplierId) !== 'double_entry') {
            throw new PostingException('not_double_entry', 'Firma nevede podvojné účetnictví.');
        }
        if ((string) ($tx['source'] ?? 'statement') !== 'statement') {
            throw new PostingException('email_notice_provisional', 'Avízo se neúčtuje.');
        }
        $this->assertPostableTx($tx, allowForeign: true, currentRead: $currentRead);

        $signedAmount  = (float) $tx['amount'];
        $currency      = strtoupper($this->effectiveCurrency($tx));
        if ($currency === 'EUR') {
            $existing = $this->journal->findActiveBySource($supplierId, 'bank', $txId, $currentRead);
            if ($existing !== null) {
                $this->assertNotManagedEuroEntry($supplierId, (int) $existing['id'], $currentRead);
            }
        }
        $foreignAmount = round(abs($signedAmount), 2);
        $fxRate        = $currency === 'CZK'
            ? null
            : $this->paymentRateForDay($supplierId, $currency, (string) $tx['posted_at']);
        $absAmount     = $fxRate === null ? $foreignAmount : round($foreignAmount * $fxRate, 2);

        $lines = $this->manualLines($rawLines, $signedAmount, $absAmount, $currency, $fxRate, $foreignAmount);
        foreach (array_values($rawLines) as $index => $line) {
            $lines[$index] += array_intersect_key($line, ['pair_no' => true, 'cost_center' => true, 'line_text' => true]);
        }

        return $this->withBankAnalytic($supplierId, $tx, $lines);
    }

    /**
     * Zrušení zaúčtování: reverse + detachSource (R10). Vrací id storna.
     *
     * @param array{user_id?:?int, posted_by?:?int, entry_date?:?string, description?:?string, reason?:?string} $meta
     */
    public function unpost(int $supplierId, int $txId, array $meta): int
    {
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            if ($this->lockTransaction($supplierId, $txId) === null) {
                throw new PostingException('not_found', 'Transakce nenalezena.', 404);
            }
            $scheduleId = $this->suggestions->scheduleIdForTx($supplierId, $txId);
            $existing = $this->journal->findBySource($supplierId, 'bank', $txId);
            if ($existing === null || ($existing['reversed_by'] ?? null) !== null) {
                throw new PostingException('not_found', 'K transakci není zaúčtovaný zápis ke stornu.', 404);
            }
            $entryId = (int) $existing['id'];
            $sourceSuggestion = $this->suggestions->findByEntryId($supplierId, $entryId);
            $originalDate = (string) $existing['entry_date'];
            $period = $this->periods->findForDate($supplierId, $originalDate);
            $lockStmt = $pdo->prepare('SELECT locked_until FROM accounting_supplier_settings WHERE supplier_id=?');
            $lockStmt->execute([$supplierId]);
            $lockedUntil = $lockStmt->fetchColumn();
            if ($period === null || (string) $period['status'] !== 'open'
                || ($lockedUntil !== false && $lockedUntil !== null && $originalDate <= (string) $lockedUntil)) {
                throw new PostingException(
                    'period_closed',
                    'Období původního zápisu je uzavřené nebo zamčené — storno nelze provést.',
                    409,
                );
            }
            // Bez bankového zápisu platby kartou nesmí zůstat vypořádání ani uzavření
            // proti mezičlenu — jinak by 378.x nesl protistranu k platbě, která v deníku není.
            if ($this->cardSettlement !== null) {
                $this->cardSettlement->reverseLive($supplierId, $txId, CardSettlementService::SOURCE_SETTLEMENT, $meta);
                $this->cardSettlement->reverseLive($supplierId, $txId, CardSettlementService::SOURCE_WRITEOFF, $meta);
            }
            $reversalId = $this->posting->reverse($supplierId, $entryId, [
                'entry_date' => $originalDate,
                'description' => $meta['description'] ?? ('Storno bankovního zápisu #' . $entryId),
                'user_id'    => $meta['user_id'] ?? null,
                'posted_by'  => $meta['posted_by'] ?? ($meta['user_id'] ?? null),
            ]);
            $this->journal->detachSource($entryId, $supplierId);
            $this->releasePosting(
                $supplierId,
                $txId,
                $entryId,
                $sourceSuggestion,
                $scheduleId,
                $meta,
                'reversed_by_user',
            );
            // Párování tu ještě existuje, zápis už je stornovaný — zúčtování zálohy
            // na konečné faktuře tím ztratilo krytí a musí se dorovnat.
            $this->afterAdvancePaymentChanged($supplierId, $txId, isset($meta['user_id']) ? (int) $meta['user_id'] : null);

            if ($ownTx) {
                $pdo->commit();
            }
            return $reversalId;
        } catch (\Throwable $e) {
            if (TransactionFailure::rollbackIfAborted($pdo, $e)) {
                throw $e;
            }
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function isUnmatchedWithoutPayment(int $supplierId, int $txId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT 1 FROM bank_transactions bt
              WHERE bt.id = ? AND bt.match_status = 'unmatched' AND bt.matched_invoice_id IS NULL
                AND NOT EXISTS (SELECT 1 FROM invoice_payments ip WHERE ip.supplier_id = ? AND ip.bank_transaction_id = bt.id)
                AND NOT EXISTS (SELECT 1 FROM payment_matches pm WHERE pm.supplier_id = ? AND pm.bank_transaction_id = bt.id)"
        );
        $stmt->execute([$txId, $supplierId, $supplierId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Spárování bez zaúčtování: náhrada {@see handleTransaction()} pro API token bez plného
     * zápisu (MCP, integrace), pro který je deník jen ke čtení
     * ({@see \MyInvoice\Middleware\ApiScopeMiddleware}).
     *
     * Zápis nevznikne. Čekající návrhy kontace pohybu (např. pravidlo „platba bez dokladu"
     * z doby před spárováním) se odloží, aby je nikdo neschválil proti spárované úhradě.
     * Spárovaný pohyb bez návrhu pak převezme přepočet fronty ({@see StaleSuggestionSweep})
     * a zaúčtuje nebo navrhne podle politiky automatického účtování firmy, případně ho
     * zaúčtuje uživatel v aplikaci.
     *
     * @return array{action:string, reason:string}
     */
    public function deferMatchedPosting(int $supplierId, int $txId): array
    {
        $this->suggestions->supersedePendingForTx($supplierId, $txId, 'deferred_api_token');
        return ['action' => 'deferred', 'reason' => 'api_token'];
    }

    /**
     * Guard pro ignore transakce (M3c): zaúčtovanou SPÁROVANOU tx nelze ignorovat (409),
     * zaúčtovanou nespárovanou lze (zápis zůstává), jinak pending suggestion tx → superseded.
     * Best-effort mimo double_entry (no-op).
     */
    public function onIgnore(int $supplierId, int $txId): void
    {
        (new DimensionPeriodGuard($this->db))->transaction(fn () => $this->onIgnoreLocked($supplierId, $txId));
    }

    private function onIgnoreLocked(int $supplierId, int $txId): void
    {
        (new \MyInvoice\Service\Property\Payments\Workflow\PaymentMutationContext($this->db))->assertSourceMutable($supplierId, 'bank', $txId);
        if ($this->supplierMode($supplierId) !== 'double_entry') {
            return;
        }
        // Ignorování říká jen „pohyb nečeká na spárování s dokladem". Zaúčtovaný pohyb
        // (typicky v uzavřeném období, kde zaúčtování už zrušit nejde) zůstává v deníku
        // beze změny; jeho párování převodu ani návrhy se nesmí rozvázat.
        // Spárovaný zaúčtovaný pohyb by ignorováním přišel o vazbu na doklad → dál 409.
        $existing = $this->journal->findBySource($supplierId, 'bank', $txId);
        if ($existing !== null && ($existing['reversed_by'] ?? null) === null) {
            if (!$this->isUnmatchedWithoutPayment($supplierId, $txId)) {
                throw new PostingException('posted_transaction_cannot_be_ignored',
                    'Zaúčtovanou spárovanou transakci nelze ignorovat — nejdřív zrušte spárování.', 409);
            }
            return;
        }
        $this->transfers?->releasePairs($supplierId, $txId);
        $this->suggestions->supersedePendingForTx($supplierId, $txId, 'superseded');
    }

    // ── learned hint (§4.2 / §4.3) ──────────────────────────────────────────────

    /**
     * Learned hint pro UI po ručním zaúčtování (§4.2).
     *
     * @return array<string,mixed>|null
     */
    public function ruleHintFor(int $supplierId, int $txId): ?array
    {
        $tx = $this->loadTx($txId);
        if ($tx === null) {
            return null;
        }
        $cands = $this->learnedCandidates($supplierId, $tx);
        if (count($cands) < 1) {
            return null;
        }
        // Aktivní pravidlo tx nechytá (jinak by hint duplikoval pravidlo).
        $direction = (float) $tx['amount'] > 0 ? 'incoming' : 'outgoing';
        $matchTx = $this->matchTxArray($supplierId, $tx);
        foreach ($this->rules->findActive($supplierId, $direction) as $rule) {
            if ($this->ruleMatcher->matching($rule, $matchTx)) {
                return null;
            }
        }
        // Jediná distinctní 2-řádková kontace shodná napříč kandidáty.
        $kontace = $this->distinctKontace($cands);
        if ($kontace === null) {
            return null;
        }
        $amounts = array_map(static fn (array $c): float => abs((float) $c['amount']), $cands);
        $amounts[] = abs((float) $tx['amount']);
        $vs = VariableSymbolNormalizer::digits((string) ($tx['variable_symbol'] ?? ''));

        return [
            'previous_count' => count($cands),
            'prefill' => [
                'name'                 => (string) ($tx['counterparty_name'] ?? ''),
                'direction'            => $direction,
                'counterparty_account' => $tx['counterparty_account'] !== null
                    ? AccountNumberNormalizer::normalize((string) $tx['counterparty_account']) : null,
                'counterparty_bank'    => $tx['counterparty_bank'] !== null ? (string) $tx['counterparty_bank'] : null,
                'variable_symbol'      => $vs !== '' ? $vs : null,
                'message_contains'     => $this->commonMessagePrefix($cands, $tx),
                'amount_min'           => floor(min($amounts) * 0.9),
                'amount_max'           => ceil(max($amounts) * 1.1),
                'debit_account_code'   => $kontace['debit_account_code'],
                'credit_account_code'  => $kontace['credit_account_code'],
                'mode'                 => 'suggest',
            ],
        ];
    }

    /**
     * Learned kontace pro suggestion po importu (§4.3): jediná distinctní 2-řádková
     * kontace mezi předchozími zaúčtovanými tx (mimo saldokonto).
     *
     * @param array<string,mixed> $tx
     * @return array{debit_account_code:string, credit_account_code:string, source_tx_id:int, corrected:bool}|null
     */
    private function findLearnedKontace(int $supplierId, array $tx): ?array
    {
        $corrected = $this->correctionCandidates($supplierId, $tx);
        if ($corrected !== []) {
            $seen = [];
            $kontace = null;
            foreach ($corrected as $candidate) {
                $key = (string) $candidate['final_debit'] . '/' . (string) $candidate['final_credit'];
                $seen[$key] = true;
                $kontace = [
                    'debit_account_code' => (string) $candidate['final_debit'],
                    'credit_account_code' => (string) $candidate['final_credit'],
                ];
            }
            if (count($seen) !== 1 || $kontace === null) return null;
            foreach ($kontace as $code) {
                foreach (self::SALDO_BLACKLIST as $prefix) {
                    if (str_starts_with($code, $prefix)) return null;
                }
            }
            return $kontace + ['source_tx_id' => (int) $corrected[0]['tx_id'], 'corrected' => true];
        }
        $cands = $this->learnedCandidates($supplierId, $tx);
        if ($cands === []) {
            return null;
        }
        $kontace = $this->distinctKontace($cands);
        if ($kontace === null) {
            return null;
        }
        // Obranná pojistka: learned s účtem na blacklistu se nevytvoří.
        foreach ([$kontace['debit_account_code'], $kontace['credit_account_code']] as $code) {
            foreach (self::SALDO_BLACKLIST as $prefix) {
                if (str_starts_with($code, $prefix)) {
                    return null;
                }
            }
        }
        return $kontace + ['source_tx_id' => (int) $cands[0]['tx_id'], 'corrected' => false];
    }

    /** @param array<string,mixed> $tx */
    private function hasAnomaly(int $supplierId, array $tx): bool
    {
        return $this->anomalyCodes($supplierId, $tx) !== [];
    }

    /**
     * Kódy nalezených anomálií (`amount_zscore`, `duplicate_payment`). Volající se
     * podle nich rozhoduje různě: dvojí úhrada patří vždy člověku, kdežto vybočení
     * částky z historie protistrany je u prokazatelně spárované platby jen statistika.
     *
     * @param array<string,mixed> $tx
     * @return list<string>
     */
    private function anomalyCodes(int $supplierId, array $tx): array
    {
        if ($this->anomalies === null) {
            return [];
        }
        return array_values(array_map(
            static fn (array $a): string => (string) $a['code'],
            $this->anomalies->checkBankTx($supplierId, $tx),
        ));
    }

    private function recordAiDecision(int $supplierId, string $source, int $txId, string $metric): void
    {
        if (!in_array($source, BankPostingSuggestionRepository::AI_SOURCES, true)) {
            return;
        }
        try {
            $this->aiSuggestions?->metric($supplierId, $source, $metric);
            $this->aiKillSwitch?->evaluate($supplierId, $source);
        } catch (\Throwable $failure) {
            if (TransactionFailure::rollbackIfAborted($this->db->pdo(), $failure)) {
                throw $failure;
            }
        }
    }

    /**
     * Připraví bankovní transakci na fyzické odstranění jejího zápisu v deníku.
     * Volající musí držet databázovou transakci a po návratu odstranit právě $entryId;
     * při rollbacku se tak atomicky vrátí i fronta návrhů, páry převodů a daňový předpis.
     *
     * @param array{user_id?:?int, reason?:?string} $meta
     */
    public function prepareEntryDeletion(
        int $supplierId,
        int $txId,
        int $entryId,
        array $meta,
    ): void {
        $pdo = $this->db->pdo();
        if (!$pdo->inTransaction()) {
            throw new \LogicException('Příprava smazání bankovního zápisu musí proběhnout v transakci.');
        }

        $existing = $this->journal->findBySource($supplierId, 'bank', $txId);
        if ($existing === null || (int) $existing['id'] !== $entryId || ($existing['reversed_by'] ?? null) !== null) {
            throw new PostingException('not_found', 'K transakci není odpovídající aktivní účetní zápis.', 404);
        }
        $this->assertNotManagedEuroEntry($supplierId, $entryId, true);
        if ($this->cardSettlement !== null
            && ($this->cardSettlement->hasLive($supplierId, $txId, CardSettlementService::SOURCE_SETTLEMENT)
                || $this->cardSettlement->hasLive($supplierId, $txId, CardSettlementService::SOURCE_WRITEOFF))) {
            throw new PostingException(
                'card_settlement_exists',
                'K platbě kartou existuje vypořádání s dokladem nebo uzavření bez dokladu — nejdřív zrušte párování.',
                409,
            );
        }

        $this->releasePosting(
            $supplierId,
            $txId,
            $entryId,
            $this->suggestions->findByEntryId($supplierId, $entryId),
            $this->suggestions->scheduleIdForTx($supplierId, $txId),
            $meta + ['reason' => 'delete'],
            'deleted_by_user',
        );
    }

    private function assertNotManagedEuroEntry(int $supplierId, int $entryId, bool $currentRead): void
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1 FROM other_item_allocations WHERE supplier_id = ? AND fx_entry_id = ? LIMIT 1'
            . ($currentRead ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$supplierId, $entryId]);
        if ($stmt->fetchColumn() !== false) {
            throw new PostingException('foreign_payment_managed',
                'Zaúčtovanou eurovou úhradu lze opravit stornováním a novým spárováním.', 409);
        }
    }

    /**
     * @param array<string,mixed>|null $sourceSuggestion
     * @param array{user_id?:?int, reason?:?string} $meta
     */
    private function releasePosting(
        int $supplierId,
        int $txId,
        int $entryId,
        ?array $sourceSuggestion,
        ?int $scheduleId,
        array $meta,
        string $requeueNote,
    ): void {
        // Dimenze z pravidla patří jen zápisu, který pravidlo vytvořilo.
        (new BankRuleDimensions($this->db))->clearFromTransaction($supplierId, $txId);
        if ($sourceSuggestion !== null) {
            $this->corrections?->fromSuggestion(
                $supplierId,
                'unpost',
                $sourceSuggestion,
                null,
                null,
                $meta['user_id'] ?? null,
                $meta['reason'] ?? 'unpost',
            );
            if ((string) $sourceSuggestion['source'] === 'rule' && $sourceSuggestion['rule_id'] !== null) {
                $rule = $this->rules->find($supplierId, (int) $sourceSuggestion['rule_id']);
                if ($rule !== null && (string) $rule['mode'] === 'auto') {
                    $this->promotion?->demote(
                        $supplierId,
                        (int) $sourceSuggestion['rule_id'],
                        $meta['user_id'] ?? null,
                        'unpost',
                    );
                } else {
                    $this->rules->resetApprovedStreak((int) $sourceSuggestion['rule_id']);
                }
            }
        } else {
            $codes = ['debit' => null, 'credit' => null];
            foreach ($this->journal->linesForEntry($entryId, $supplierId) as $line) {
                $codes[(string) $line['side']] = $this->accountCode((int) $line['account_id']);
            }
            $this->corrections?->record($supplierId, [
                'event_type' => 'unpost',
                'entity_type' => 'bank_transaction',
                'entity_id' => $txId,
                'suggestion_source' => 'manual',
                'suggested_debit' => $codes['debit'],
                'suggested_credit' => $codes['credit'],
                'amount' => abs((float) ($this->loadTx($txId)['amount'] ?? 0)),
                'reason' => $meta['reason'] ?? 'unpost',
                'created_by' => $meta['user_id'] ?? null,
            ]);
        }
        $this->transfers?->releasePairs($supplierId, $txId);
        $this->suggestions->supersedePendingForTx($supplierId, $txId, 'superseded');
        $this->suggestions->requeueReversedForTx($supplierId, $txId, $entryId, $requeueNote);
        if ($scheduleId !== null) {
            $this->taxSchedules?->unmatch($supplierId, $scheduleId, $txId);
        }
    }

    private function enqueueBankEmbedding(int $supplierId, int $txId): void
    {
        try {
            $this->embeddingWriter?->enqueueFromDecision($supplierId, 'bank_transaction', $txId);
        } catch (\Throwable $failure) {
            if (TransactionFailure::rollbackIfAborted($this->db->pdo(), $failure)) {
                throw $failure;
            }
        }
    }

    /** @param array<string,mixed> $tx @return list<array<string,mixed>> */
    private function correctionCandidates(int $supplierId, array $tx): array
    {
        $account = $tx['counterparty_account'] !== null ? (string) $tx['counterparty_account'] : '';
        $normalizedAccount = AccountNumberNormalizer::normalize($account);
        if ($normalizedAccount === '') return [];
        $sign = (float) $tx['amount'] > 0 ? '> 0' : '< 0';
        $bankCode = $tx['counterparty_bank'] !== null ? (string) $tx['counterparty_bank'] : null;
        $txVs = VariableSymbolNormalizer::digits((string) ($tx['variable_symbol'] ?? ''));
        $stmt = $this->db->pdo()->prepare(
            "SELECT c.entity_id AS tx_id, c.final_debit, c.final_credit, c.created_at,
                    bt.amount, bt.counterparty_account, bt.counterparty_bank, bt.variable_symbol
               FROM accounting_corrections c
               JOIN bank_transactions bt ON bt.id = c.entity_id
              WHERE c.supplier_id = ? AND c.entity_type = 'bank_transaction'
                AND c.event_type IN ('approve_override','manual_post')
                AND c.final_debit IS NOT NULL AND c.final_credit IS NOT NULL
                AND c.entity_id <> ? AND bt.amount {$sign}
                AND TRIM(LEADING '0' FROM REGEXP_REPLACE(IFNULL(bt.counterparty_account, ''), '[^0-9]', '')) = ?
                AND (? IS NULL OR bt.counterparty_bank IS NULL OR bt.counterparty_bank = ?)
                AND (? = '' OR REGEXP_REPLACE(IFNULL(bt.variable_symbol, ''), '[^0-9]', '') = ''
                     OR REGEXP_REPLACE(IFNULL(bt.variable_symbol, ''), '[^0-9]', '') = ?)
                AND c.created_at >= (NOW() - INTERVAL 400 DAY)
              ORDER BY c.created_at DESC, c.id DESC LIMIT 6"
        );
        $stmt->execute([
            $supplierId,
            (int) $tx['id'],
            $normalizedAccount,
            $bankCode,
            $bankCode,
            $txVs,
            $txVs,
        ]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            if (!AccountNumberNormalizer::equals($account, (string) ($row['counterparty_account'] ?? ''))) continue;
            if ($tx['counterparty_bank'] !== null && $row['counterparty_bank'] !== null
                && (string) $tx['counterparty_bank'] !== (string) $row['counterparty_bank']) continue;
            $candidateVs = VariableSymbolNormalizer::digits((string) ($row['variable_symbol'] ?? ''));
            if ($txVs !== '' && $candidateVs !== '' && $txVs !== $candidateVs) continue;
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Kandidáti učení: zaúčtované bank tx stejného směru a protiúčtu (H2b: jen z
     * ne-matched zdrojových tx), ≤400 dnů zpět, limit 6, VS musí sedět (má-li obě).
     *
     * @param array<string,mixed> $tx
     * @return list<array<string,mixed>>
     */
    private function learnedCandidates(int $supplierId, array $tx): array
    {
        $account = $tx['counterparty_account'] !== null ? (string) $tx['counterparty_account'] : '';
        if ($account === '') {
            return [];
        }
        $direction = (float) $tx['amount'] > 0 ? 'incoming' : 'outgoing';
        $sign = $direction === 'incoming' ? '> 0' : '< 0';
        $stmt = $this->db->pdo()->prepare(
            "SELECT je.id AS entry_id, bt.id AS tx_id, bt.amount, bt.counterparty_account,
                    bt.counterparty_bank, bt.variable_symbol, bt.description
               FROM journal_entries je
               JOIN bank_transactions bt ON bt.id = je.source_id
               JOIN bank_statements bs ON bs.id = bt.statement_id
              WHERE je.supplier_id = ? AND je.source_type = 'bank' AND je.reversed_by IS NULL
                AND bt.id <> ? AND bt.amount {$sign}
                AND bt.match_status NOT IN ('auto_exact','auto_partial','manual')
                AND je.posted_at >= (NOW() - INTERVAL 400 DAY)
              ORDER BY je.posted_at DESC
              LIMIT 6"
        );
        $stmt->execute([$supplierId, (int) $tx['id']]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $txVs = VariableSymbolNormalizer::digits((string) ($tx['variable_symbol'] ?? ''));
        $out = [];
        foreach ($rows as $r) {
            if (!AccountNumberNormalizer::equals($account, (string) ($r['counterparty_account'] ?? ''))) {
                continue;
            }
            if ($tx['counterparty_bank'] !== null && $r['counterparty_bank'] !== null
                && (string) $tx['counterparty_bank'] !== (string) $r['counterparty_bank']) {
                continue;
            }
            $candVs = VariableSymbolNormalizer::digits((string) ($r['variable_symbol'] ?? ''));
            if ($txVs !== '' && $candVs !== '' && $txVs !== $candVs) {
                continue;
            }
            $r['lines'] = $this->journal->linesForEntry((int) $r['entry_id'], $supplierId);
            $out[] = $r;
        }
        return $out;
    }

    /**
     * Jediná distinctní 2-řádková kontace napříč kandidáty, jinak null.
     *
     * @param list<array<string,mixed>> $cands
     * @return array{debit_account_code:string, credit_account_code:string}|null
     */
    private function distinctKontace(array $cands): ?array
    {
        $seen = [];
        $result = null;
        foreach ($cands as $c) {
            $lines = $c['lines'] ?? [];
            if (count($lines) !== 2) {
                return null; // složený zápis → nedeterministické
            }
            $debit = null;
            $credit = null;
            foreach ($lines as $l) {
                $code = $this->accountCode((int) $l['account_id']);
                if ($l['side'] === 'debit') {
                    $debit = $code;
                } else {
                    $credit = $code;
                }
            }
            if ($debit === null || $credit === null) {
                return null;
            }
            [$debit, $credit] = self::genericBankLeg($debit, $credit);
            $key = $debit . '/' . $credit;
            $seen[$key] = true;
            $result = ['debit_account_code' => $debit, 'credit_account_code' => $credit];
        }
        return count($seen) === 1 ? $result : null;
    }

    /**
     * Bankovní noha zpět na obecné '221' — kontace se čte ze zaúčtované HISTORIE, ale
     * míří do PRAVIDLA (resp. návrhu), který platí i pro platby na jiném vlastním účtu.
     * V deníku už na bankovní noze leží analytika účtu výpisu (#35, `221.400`); kdyby se
     * opsala do pravidla, přibila by ho k jednomu bankovnímu účtu a platba na jiném by
     * skončila na cizí analytice. Konkrétní účet dosadí až {@see withBankAnalytic()}
     * podle výpisu — přesně proto pravidla v DB vedou holé '221'.
     *
     * Převod mezi vlastními účty (obě nohy 221*) se nechává být: tam nesou obě analytiky
     * význam a která z nich je „účet výpisu" se z kontace poznat nedá.
     *
     * @return array{0:string, 1:string}
     */
    public static function genericBankLeg(string $debit, string $credit): array
    {
        $debitBank  = str_starts_with($debit, '221');
        $creditBank = str_starts_with($credit, '221');
        if ($debitBank === $creditBank) {
            return [$debit, $credit];
        }
        return $debitBank ? ['221', $credit] : [$debit, '221'];
    }

    /**
     * Smí se kontace z historie nabídnout jako návrh k pohybu daného směru? Táž pravidla, která
     * {@see assertSaldoBlacklist()} vynutí při schválení: saldokonto se páruje, ne účtuje
     * pravidlem, a bankovní strana musí sedět na směr pohybu.
     */
    public static function isProposableKontace(bool $incoming, string $debit, string $credit): bool
    {
        foreach (self::SALDO_BLACKLIST as $prefix) {
            if (str_starts_with($debit, $prefix) || str_starts_with($credit, $prefix)) {
                return false;
            }
        }
        return str_starts_with($incoming ? $debit : $credit, '221');
    }

    /**
     * Nejdelší společný prefix normalizovaných zpráv (min. 4 znaky, jinak null).
     *
     * @param list<array<string,mixed>> $cands
     * @param array<string,mixed> $tx
     */
    private function commonMessagePrefix(array $cands, array $tx): ?string
    {
        $msgs = [BankMessageNormalizer::normalize((string) ($tx['description'] ?? ''))];
        foreach ($cands as $c) {
            $msgs[] = BankMessageNormalizer::normalize((string) ($c['description'] ?? ''));
        }
        $msgs = array_filter($msgs, static fn (string $m): bool => $m !== '');
        if ($msgs === []) {
            return null;
        }
        $prefix = array_shift($msgs);
        foreach ($msgs as $m) {
            $len = min(strlen($prefix), strlen($m));
            $i = 0;
            while ($i < $len && $prefix[$i] === $m[$i]) {
                $i++;
            }
            $prefix = substr($prefix, 0, $i);
            if ($prefix === '') {
                break;
            }
        }
        $prefix = trim($prefix);
        return strlen($prefix) >= 4 ? $prefix : null;
    }

    // ── validace / helpers ──────────────────────────────────────────────────────

    /**
     * Saldokontní blacklist (H2) na OBOU stranách + R6 guard.
     *
     * Platí pro AUTOMATIKU — pravidla, šablony a schvalování návrhů: kontace účtující
     * 311 naslepo u každé odpovídající platby rozvrátí saldo ve velkém a bez dokladu
     * v ruce. Jednorázové ruční zaúčtování člověka, který doklad má, si volá jen
     * {@see assertBankSide()} (stejně jako ruční rozúčtování na víc řádků).
     */
    /**
     * Kontace návrhu: zákaz saldokonta (H2) neplatí pro účet cílové ostatní položky pravidla
     * ({@see BankPostingRuleValidator::otherItemTarget}), dokud ho uživatel nepřepsal;
     * úhradu tam páruje přiřazení k položce. Bankovní strana se hlídá vždy.
     *
     * @param array<string,mixed> $tx
     * @param array<string,mixed>|null $rule
     */
    private function assertRuleAccounts(array $tx, ?array $rule, string $debit, string $credit, bool $overridden): void
    {
        if (!$overridden && $rule !== null && ($rule['other_item_id'] ?? null) !== null
            && $debit === (string) $rule['debit_account_code'] && $credit === (string) $rule['credit_account_code']) {
            $this->assertBankSide((float) $tx['amount'], $debit, $credit);
            return;
        }
        $this->assertSaldoBlacklist((float) $tx['amount'], $debit, $credit);
    }

    private function assertSaldoBlacklist(float $amount, string $debit, string $credit): void
    {
        foreach (self::SALDO_BLACKLIST as $prefix) {
            if (str_starts_with($debit, $prefix) || str_starts_with($credit, $prefix)) {
                throw new PostingException('rule_saldo_forbidden',
                    'Platby faktur se párují, ne účtují pravidlem.');
            }
        }
        $this->assertBankSide($amount, $debit, $credit);
    }

    /** R6 guard: bankovní pohyb vždy hýbe bankou — incoming = MD 221x, outgoing = D 221x. */
    private function assertBankSide(float $amount, string $debit, string $credit): void
    {
        $bank = $amount > 0 ? $debit : $credit;
        if (!str_starts_with($bank, '221')) {
            throw new PostingException('rule_bank_side_required',
                'Bankovní strana zápisu musí být účet 221.');
        }
    }

    /** @param array<string,mixed> $tx */
    private function assertPostableTx(array $tx, bool $allowForeign = false, bool $currentRead = true): void
    {
        ($this->payrollEvidence ?? new PayrollBankEvidenceGuard($this->db))
            ->assertAvailableForBankPosting((int) $tx['id'], $currentRead);
        if ((string) $tx['match_status'] === 'ignored') {
            throw new PostingException('transaction_ignored', 'Ignorovanou transakci nelze účtovat.');
        }
        if (!$allowForeign && $this->effectiveCurrency($tx) !== 'CZK') {
            throw new PostingException('foreign_currency', 'Cizoměnovou transakci zatím nelze zaúčtovat.');
        }
    }

    /**
     * Protistrana cizoměnového pravidla podle {@see ForeignCurrencyAccountPolicy} — stejné
     * pravidlo jako při uložení pravidla, aby engine neodmítl pravidlo, které UI pustilo.
     * Obě nohy zápisu nesou FX stopu (měna, kurz dne, cizí částka), takže cizoměnový
     * zůstatek 378/379 jde k rozvahovému dni přecenit z deníku.
     *
     * Saldokonta (311/321/…) zůstávají zakázaná zvlášť přes SALDO_BLACKLIST — ta se párují,
     * ne účtují pravidlem.
     */
    private function assertFxResultAccounts(float $amount, string $debit, string $credit): void
    {
        $counter = $amount > 0 ? $credit : $debit;
        if (!ForeignCurrencyAccountPolicy::allowsRuleCounterAccount($counter)) {
            throw new PostingException(
                'rule_account_forbidden',
                'Cizoměnové pravidlo smí účtovat jen výsledkový účet, vlastní účet 221 nebo jiné pohledávky a závazky 378/379.',
            );
        }
    }

    /**
     * Data nového pravidla z formuláře ručního zaúčtování (kritéria, kontace, délky textů).
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function ruleDataFromPayload(array $payload): array
    {
        $direction = (string) ($payload['direction'] ?? '');
        if (!in_array($direction, ['incoming', 'outgoing'], true)) {
            throw new PostingException('rule_criteria_missing', 'Chybí směr pravidla.');
        }
        $data = [
            'name'                 => trim((string) ($payload['name'] ?? '')) !== '' ? trim((string) $payload['name']) : 'Pravidlo',
            'direction'            => $direction,
            'counterparty_account' => self::nn($payload['counterparty_account'] ?? null,
                static fn (string $v): string => AccountNumberNormalizer::normalize($v)),
            'counterparty_bank'    => self::nn($payload['counterparty_bank'] ?? null),
            'variable_symbol'      => self::nn($payload['variable_symbol'] ?? null,
                static fn (string $v): string => VariableSymbolNormalizer::digits($v)),
            'message_contains'     => self::nn($payload['message_contains'] ?? null,
                static fn (string $v): string => BankMessageNormalizer::normalize($v)),
            'amount_min'           => isset($payload['amount_min']) && $payload['amount_min'] !== null ? round((float) $payload['amount_min'], 2) : null,
            'amount_max'           => isset($payload['amount_max']) && $payload['amount_max'] !== null ? round((float) $payload['amount_max'], 2) : null,
            'debit_account_code'   => (string) ($payload['debit_account_code'] ?? ''),
            'credit_account_code'  => (string) ($payload['credit_account_code'] ?? ''),
            'description'          => self::nn($payload['description'] ?? null),
            'mode'                 => 'suggest', // create vždy suggest (H4e)
        ];
        if ($data['counterparty_account'] === null && $data['variable_symbol'] === null && $data['message_contains'] === null) {
            throw new PostingException('rule_criteria_missing', 'Pravidlo musí mít alespoň jedno kritérium.');
        }
        $this->assertSaldoBlacklist($direction === 'incoming' ? 1.0 : -1.0, $data['debit_account_code'], $data['credit_account_code']);
        BankPostingRuleValidator::assertTextLimits($data);
        return $data;
    }

    private static function nn(mixed $v, ?callable $transform = null): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = trim((string) $v);
        if ($s === '') {
            return null;
        }
        $s = $transform !== null ? $transform($s) : $s;
        return $s === '' ? null : $s;
    }

    /**
     * @return array{account_code:string, side:string, amount:float}
     */
    private function line(string $code, string $side, float $amount): array
    {
        return ['account_code' => $code, 'side' => $side, 'amount' => round($amount, 2)];
    }

    /**
     * Text dvojice hromadné úhrady: „Úhrada FV 2027001", „Úhrada FP 2027015", u vratky
     * „Vratka FV/FP …". Jen u pohybu s víc doklady, jehož datum zaúčtování spadá do
     * jednoduché formy zápisu (složený zápis text nedostane a zůstává beze změny). Číslo dokladu jako číslo
     * zápisu dokladu ({@see DocumentEntryNumber::sql()}), jedním dotazem na druh dokladu.
     *
     * @param list<array{0:string,1:int}> $payments doklady hrazené pohybem [typ, id]
     * @param list<array{0:string,1:int}> $refunds doklady vracené pohybem [typ, id]
     * @return array<string,string> "typ:id" => text
     */
    private function paymentTexts(int $supplierId, string $entryDate, array $payments, array $refunds): array
    {
        if (count($payments) + count($refunds) < 2 || $entryDate === ''
            || !$this->entryForms()->formAt($supplierId, $entryDate, true)->isSingle()) {
            return [];
        }
        $labels = ['invoice' => 'FV', 'purchase_invoice' => 'FP'];
        $ids = [];
        foreach ([...$payments, ...$refunds] as [$type, $id]) {
            $ids[$type][$id] = $id;
        }
        $numbers = [];
        foreach (['invoice' => 'invoices', 'purchase_invoice' => 'purchase_invoices'] as $type => $table) {
            if (empty($ids[$type])) {
                continue;
            }
            $in = implode(',', array_fill(0, count($ids[$type]), '?'));
            $stmt = $this->db->pdo()->prepare(
                'SELECT d.id, ' . DocumentEntryNumber::sql("'{$type}'", 'd.id', 'd.supplier_id') . " AS no
                   FROM {$table} d WHERE d.supplier_id = ? AND d.id IN ({$in})"
            );
            $stmt->execute([$supplierId, ...array_values($ids[$type])]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if ($row['no'] !== null) {
                    $numbers[$type . ':' . $row['id']] = (string) $row['no'];
                }
            }
        }
        $texts = [];
        foreach ([['Úhrada', $payments], ['Vratka', $refunds]] as [$verb, $docs]) {
            foreach ($docs as [$type, $id]) {
                $no = $numbers[$type . ':' . $id] ?? null;
                if ($no !== null) {
                    $texts[$type . ':' . $id] = $verb . ' ' . $labels[$type] . ' ' . $no;
                }
            }
        }
        return $texts;
    }

    /**
     * @param array<string,string> $texts
     * @return array{line_text?:string}
     */
    private static function textOf(array $texts, string $type, int $id): array
    {
        return isset($texts[$type . ':' . $id]) ? ['line_text' => $texts[$type . ':' . $id]] : [];
    }

    private ?EntryFormService $entryForms = null;

    private function entryForms(): EntryFormService
    {
        return $this->entryForms ??= new EntryFormService(
            $this->db,
            $this->activity,
            new \MyInvoice\Repository\AccountingModeRepository($this->db),
            new \MyInvoice\Security\FrameworkScopePolicy($this->db),
        );
    }

    /** Doplňkový řádek úhrady ({@see FxSettlementPosting::supplementaryLine()}). */
    private function supplementaryLine(string $code, string $side, float $amount): array
    {
        return FxSettlementPosting::supplementaryLine($code, $side, $amount);
    }

    /** @param array<string,mixed> $line */
    private function redStornoFlag(array $line, int $index): bool
    {
        if (!array_key_exists('is_red_storno', $line)) {
            return false;
        }
        if (!is_bool($line['is_red_storno'])) {
            throw new PostingException(
                'validation_failed',
                'Řádek ' . ($index + 1) . ': is_red_storno musí být boolean.',
            );
        }
        return $line['is_red_storno'];
    }

    /**
     * Validace řádků rozúčtování z UI. Vyváženost (Σ MD = Σ D) i existenci účtů ověří až
     * PostingService::postDocument(); tady se hlídá to, co je specifické pro bankovní pohyb:
     *
     *  - každý řádek má platný účet, stranu a kladnou částku,
     *  - **banka se musí pohnout přesně o částku výpisu**: Σ(221 MD) − Σ(221 D) = amount.
     *    To je klíčový invariant multi-line režimu — bez něj by šlo zaúčtovat pohyb na jinou
     *    částku, než jaká reálně odešla z účtu, a 221 by se rozešel s výpisem.
     *
     * Saldokontní účty tu — na rozdíl od pravidel (H2) — POVOLENÉ jsou (a od té doby,
     * co byl zákaz z ruční dvojice MD/D odstraněn, platí totéž i pro ni).
     * H2 míří na automatiku: pravidlo účtující 311 naslepo u každé odpovídající platby by
     * saldo rozvrátilo ve velkém a bez dokladu v ruce. Ruční rozúčtování je jednorázový
     * úkon člověka, který doklad má, a bez 311 nejde zaúčtovat legitimní případ „cizoměnová
     * úhrada korunové faktury" (311 D v částce předpisu, 221 MD kurzem dne, rozdíl 563/663).
     * Zákaz by ho nezastavil, jen odklonil do ručního zápisu v deníku (ten saldokonta
     * nijak neomezuje) — tedy bez vazby na pohyb a bez invariantu 221 = výpis.
     * Dvojí započtení úhrady tím nevzniká: postManual odmítá tx s živým zápisem
     * (`already_posted`), postDocument je idempotentní na ('bank', txId) → na pohyb je vždy
     * nejvýš JEDEN zápis, a pravidlo z multi-line založit nelze ({@see postManual}).
     *
     * @param list<array<string,mixed>> $raw
     * @param float $signedAmount částka pohybu se znaménkem (+ příchozí, − odchozí)
     * @param float $absAmount    částka v CZK (u cizí měny už přepočtená)
     * @return list<array{account_code:string, side:string, amount:float}>
     */
    private function manualLines(
        array $raw,
        float $signedAmount,
        float $absAmount,
        ?string $currency = null,
        ?float $fxRate = null,
        float $foreignAmount = 0.0,
    ): array {
        $lines = [];
        $bankCents = 0;
        foreach ($raw as $i => $r) {
            $code = trim((string) ($r['account_code'] ?? ''));
            $side = (string) ($r['side'] ?? '');
            $amount = round((float) ($r['amount'] ?? 0), 2);
            $isRedStorno = $this->redStornoFlag($r, $i);
            if ($code === '' || !in_array($side, ['debit', 'credit'], true)) {
                throw new PostingException('validation_failed', 'Řádek ' . ($i + 1) . ': chybí účet nebo strana.');
            }
            if ($amount <= 0.0) {
                throw new PostingException('validation_failed', 'Řádek ' . ($i + 1) . ': částka musí být kladná.');
            }
            $line = $this->line($code, $side, $amount);
            if ($isRedStorno) {
                $line['is_red_storno'] = true;
            }
            if (str_starts_with($code, '221')) {
                $bankCents += JournalLineAmount::signedCents($line) * ($side === 'debit' ? 1 : -1);
                // §4/12 — cizoměnový účet se vede i v cizí měně. Stopa patří na bankovní
                // nohu: jen ta je skutečně v cizí měně (protiúčty jsou korunové předpisy).
                if ($fxRate !== null && $currency !== null && $absAmount > 0.0) {
                    $line = $this->withFxTrace($line, $currency, $fxRate,
                        round($foreignAmount * $amount / $absAmount, 2));
                }
            }
            $lines[] = $line;
        }

        $expectedCents = (int) round(($signedAmount > 0 ? $absAmount : -$absAmount) * 100.0);
        if ($bankCents !== $expectedCents) {
            throw new PostingException('validation_failed', sprintf(
                'Pohyb na účtu 221 v zápisu (%s Kč) neodpovídá částce z výpisu (%s Kč).',
                number_format($bankCents / 100, 2, ',', ' '),
                number_format($expectedCents / 100, 2, ',', ' '),
            ));
        }
        return $lines;
    }

    /**
     * Rozúčtování cizoměnového pohybu zadané v měně pohybu (#59). Koruny dopočítá server
     * týmž kurzem, jakým se zaúčtuje banka: bankovní noha dostane přesně korunový
     * ekvivalent výpisu i s cizoměnovou stopou, protiúčty kurz dne. Haléřový rozdíl
     * po zaokrouhlení řádků se vyrovná na největším protiúčtu, aby zápis seděl.
     *
     * Saldokonta se tu odmítají: pohledávka i závazek se odúčtovávají kurzem předpisu,
     * ne kurzem dne platby. Patří do rozúčtování v korunách s kurzovým rozdílem
     * 563/663, jinak by rozdíl tiše zůstal na saldokontu.
     *
     * @param list<array<string,mixed>> $raw částky řádků v měně pohybu
     * @return list<array<string,mixed>>
     */
    private function foreignManualLines(
        array $raw,
        float $signedAmount,
        float $absAmount,
        string $currency,
        float $fxRate,
        float $foreignAmount,
    ): array {
        $parsed = [];
        $bankForeignCents = 0;
        $debitForeignCents = 0;
        $creditForeignCents = 0;
        foreach ($raw as $i => $r) {
            $code = trim((string) ($r['account_code'] ?? ''));
            $side = (string) ($r['side'] ?? '');
            $foreign = round((float) ($r['amount'] ?? 0), 2);
            $isRedStorno = $this->redStornoFlag($r, $i);
            if ($code === '' || !in_array($side, ['debit', 'credit'], true)) {
                throw new PostingException('validation_failed', 'Řádek ' . ($i + 1) . ': chybí účet nebo strana.');
            }
            if ($foreign <= 0.0) {
                throw new PostingException('validation_failed', 'Řádek ' . ($i + 1) . ': částka musí být kladná.');
            }
            foreach (self::SALDO_BLACKLIST as $prefix) {
                if (str_starts_with($code, $prefix)) {
                    throw new PostingException('validation_failed', 'Řádek ' . ($i + 1)
                        . ': saldokonto rozúčtuj v korunách, pohledávka i závazek se odúčtovávají kurzem předpisu.');
                }
            }
            $cents = JournalLineAmount::signedCents([
                'amount' => $foreign,
                'is_red_storno' => $isRedStorno,
            ]);
            $isBank = str_starts_with($code, '221');
            if ($isBank) {
                $bankForeignCents += $side === 'debit' ? $cents : -$cents;
            }
            if ($side === 'debit') {
                $debitForeignCents += $cents;
            } else {
                $creditForeignCents += $cents;
            }
            $parsed[] = [
                'code' => $code,
                'side' => $side,
                'foreign' => $foreign,
                'bank' => $isBank,
                'is_red_storno' => $isRedStorno,
            ];
        }

        $expectedForeignCents = (int) round(($signedAmount > 0 ? $foreignAmount : -$foreignAmount) * 100.0);
        if ($bankForeignCents !== $expectedForeignCents) {
            throw new PostingException('validation_failed', sprintf(
                'Pohyb na účtu 221 v zápisu (%s %s) neodpovídá částce z výpisu (%s %s).',
                number_format($bankForeignCents / 100, 2, ',', ' '), $currency,
                number_format($expectedForeignCents / 100, 2, ',', ' '), $currency,
            ));
        }
        if ($debitForeignCents !== $creditForeignCents) {
            throw new PostingException('validation_failed', sprintf(
                'Řádky v %s nejsou vyrovnané: MD %s, D %s.',
                $currency,
                number_format($debitForeignCents / 100, 2, ',', ' '),
                number_format($creditForeignCents / 100, 2, ',', ' '),
            ));
        }

        $czk = [];
        $largestBank = null;
        $largestCounter = null;
        foreach ($parsed as $idx => $p) {
            $czk[$idx] = $p['bank']
                ? self::centsToCzk($absAmount * 100.0 * $p['foreign'] / $foreignAmount)
                : self::centsToCzk(round($p['foreign'] * 100.0) * $fxRate);
            if ($p['bank']) {
                if ($largestBank === null || $p['foreign'] > $parsed[$largestBank]['foreign']) $largestBank = $idx;
            } elseif ($largestCounter === null || $p['foreign'] > $parsed[$largestCounter]['foreign']) {
                $largestCounter = $idx;
            }
        }
        if ($largestCounter === null) {
            throw new PostingException('validation_failed', 'Rozúčtování potřebuje aspoň jeden protiúčet mimo 221.');
        }

        // Banka musí sedět na korunový ekvivalent výpisu přesně (invariant 221 = výpis).
        $bankNetCents = 0;
        foreach ($parsed as $idx => $p) {
            if ($p['bank']) {
                $bankNetCents += JournalLineAmount::signedCents([
                    'amount' => $czk[$idx],
                    'is_red_storno' => $p['is_red_storno'],
                ]) * ($p['side'] === 'debit' ? 1 : -1);
            }
        }
        $bankFix = (int) round(($signedAmount > 0 ? $absAmount : -$absAmount) * 100.0) - $bankNetCents;
        $bankDirection = ($parsed[$largestBank]['side'] === 'debit' ? 1 : -1)
            * ($parsed[$largestBank]['is_red_storno'] ? -1 : 1);
        $czk[$largestBank] = round($czk[$largestBank] + $bankFix * $bankDirection / 100, 2);

        // Haléřový rozdíl z přepočtu protiúčtů vyrovná největší protiúčet.
        $diffCents = 0;
        foreach ($parsed as $idx => $p) {
            $diffCents += JournalLineAmount::signedCents([
                'amount' => $czk[$idx],
                'is_red_storno' => $p['is_red_storno'],
            ]) * ($p['side'] === 'debit' ? 1 : -1);
        }
        if (abs($diffCents) > count($parsed)) {
            throw new PostingException('validation_failed', 'Po přepočtu kurzem se zápis nepodařilo vyrovnat.');
        }
        $counterDirection = ($parsed[$largestCounter]['side'] === 'debit' ? 1 : -1)
            * ($parsed[$largestCounter]['is_red_storno'] ? -1 : 1);
        $adjust = -$diffCents * $counterDirection;
        $czk[$largestCounter] = round($czk[$largestCounter] + $adjust / 100, 2);
        if ($czk[$largestCounter] <= 0.0) {
            throw new PostingException('validation_failed', 'Po přepočtu kurzem vyšla částka řádku nulová.');
        }

        $lines = [];
        foreach ($parsed as $idx => $p) {
            $line = $this->line($p['code'], $p['side'], $czk[$idx]);
            if ($p['is_red_storno']) {
                $line['is_red_storno'] = true;
            }
            $lines[] = $p['bank'] ? $this->withFxTrace($line, $currency, $fxRate, $p['foreign']) : $line;
        }
        return $lines;
    }

    /**
     * Haléře → Kč s obchodním zaokrouhlením počítaným v haléřích. round() nad
     * plovoucími korunami by 180,98 × 24,25 = 4 388,765 (binárně 4 388,76499…)
     * zaokrouhlil dolů; předzaokrouhlení na 4 místa šum odstraní. Frontend
     * (PostTransactionModal) počítá stejně, aby ukázal přesně zaúčtovanou částku.
     */
    private static function centsToCzk(float $cents): float
    {
        return PaymentExchangeRate::roundCents($cents) / 100;
    }

    /**
     * Reprezentativní dvojice MD/D pro protokol oprav a nabídku pravidla. U rozúčtování bereme
     * bankovní stranu (dle znaménka) a k ní první protiúčet — pravidlo z multi-line zápisu stejně
     * nedává smysl zakládat, ale záznam v accounting_corrections má mít čím být popsaný.
     *
     * @param list<array{account_code:string, side:string, amount:float}> $lines
     * @return array{0:string, 1:string}
     */
    private function primaryPair(array $lines, float $signedAmount): array
    {
        $wantBankSide = $signedAmount > 0 ? 'debit' : 'credit';
        $bank = '';
        $counter = '';
        foreach ($lines as $l) {
            $effectiveSide = !empty($l['is_red_storno'])
                ? ($l['side'] === 'debit' ? 'credit' : 'debit')
                : $l['side'];
            if ($bank === '' && str_starts_with($l['account_code'], '221') && $effectiveSide === $wantBankSide) {
                $bank = $l['account_code'];
            } elseif ($counter === '' && !str_starts_with($l['account_code'], '221')) {
                $counter = $l['account_code'];
            }
        }
        $counter = $counter !== '' ? $counter : $bank;
        return $signedAmount > 0 ? [$bank, $counter] : [$counter, $bank];
    }

    /**
     * Alokace spárované přijaté faktury je plná úhrada, pokud pokrývá doklad v toleranci:
     * u stejné měny do 1 Kč (dorovnání 548/648), u CZK karetní platby cizoměnového dokladu
     * do 4 % vůči kurzu předpisu (kurzový rozdíl 563/663). Alokaci srovná na NOMINÁL předpisu
     * a auto_partial povýší na auto_exact; ruční párování nechá `manual` (provenience zůstává).
     *
     * PROČ: dodavatelé (typicky operátoři) platí/inkasují zaokrouhleně na celé koruny, zatímco
     * předpis má haléře. payment_matches.amount drží částku TRANSAKCE, takže bez srovnání by
     * na 321 zůstal viset haléřový zbytek a doklad by nikdy nebyl plně uhrazen. Po srovnání
     * je rozdíl mezi nominálem a skutečně zaplacenou částkou tím, čím je — provozní
     * náklad/výnos ze zaokrouhlení — a {@see self::appendRounding()} ho pošle na 548/648.
     *
     * Idempotence: po srovnání platí alokace ≠ částka tx, takže guard níž vrátí false.
     *
     * Volá se z {@see self::matchedOutcome()} (živý import) i z {@see BankPostingBackfill}
     * (dávka, kvůli reportu `normalized_full`) — jedna logika, dvě vstupní cesty (R9).
     */
    /**
     * Zrcadlo {@see self::normalizeRoundingFullPurchase()} pro VYDANOU větev.
     *
     * Alokace spárované příchozí platby je plná úhrada, pokud pokrývá doklad do 1 Kč.
     * Alokaci srovná na NOMINÁL předpisu, přepočítá `paid_total` a fakturu uzavře;
     * rozdíl mezi nominálem a skutečně přijatou částkou pak {@see self::appendRounding()}
     * pošle na 648 (přeplatek) nebo 548 (nedoplatek).
     *
     * PROČ tohle vzniklo (fáze F1, §3.5 registru SSOT): přijatá větev dorovnání měla,
     * vydaná ne — měla jen `InvoicePaymentService::TOLERANCE` = 0,05 Kč pro uzavření
     * dokladu. Rozdíl mezi 0,05 a 1,00 Kč tedy nechal fakturu viset otevřenou
     * s haléřovým zbytkem na 311 a doklad se nikdy neuzavřel.
     *
     * ⚠ VĚDOMÝ DŮSLEDEK: nedoplatek zákazníka do 1 Kč se tím automaticky odpustí
     * a z pohledávek zmizí. Rozhodnuto 26. 7. 2026 ve prospěch symetrie s přijatou
     * větví. Hranice je `ROUNDING_TOLERANCE_CENTS` v `appendRounding()`, který nad ní
     * stejně hodí `allocation_mismatch` — tolerance jsou tedy svázané, ne dvě čísla.
     *
     * Idempotence: po srovnání platí alokace ≠ částka tx, takže guard níž vrátí false.
     */
    public function normalizeRoundingFullInvoice(int $supplierId, int $txId): bool
    {
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) {
            return $this->normalizeRoundingFullInvoiceLocked($supplierId, $txId);
        }

        $pdo->beginTransaction();
        try {
            $normalized = $this->normalizeRoundingFullInvoiceLocked($supplierId, $txId);
            $pdo->commit();
            return $normalized;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function normalizeRoundingFullInvoiceLocked(int $supplierId, int $txId): bool
    {
        if ($this->hasTakenOverBankEntry($supplierId, $txId)) {
            return false;
        }
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            "SELECT bt.id, bt.source, bt.amount, bt.currency AS tx_currency, bt.match_status,
                    bs.currency AS statement_currency,
                    ip.id AS payment_id, ip.invoice_id, ip.amount AS allocated,
                    i.status, i.amount_to_pay, cur.code AS invoice_currency
               FROM bank_transactions bt
               JOIN bank_statements bs ON bs.id = bt.statement_id
               JOIN invoice_payments ip ON ip.bank_transaction_id = bt.id AND ip.supplier_id = ?
               JOIN invoices i ON i.id = ip.invoice_id AND i.supplier_id = ip.supplier_id
          LEFT JOIN currencies cur ON cur.id = i.currency_id
              WHERE bt.id = ?
              FOR UPDATE"
        );
        $stmt->execute([$supplierId, $txId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        // Jen jednoznačná 1:1 alokace — split platba i duplicitní párování se hádat nesmí.
        if (count($rows) !== 1) {
            return false;
        }
        $row = $rows[0];

        $txCurrency = strtoupper(trim((string) ($row['tx_currency'] ?: $row['statement_currency'])));
        $invoiceCurrency = strtoupper((string) ($row['invoice_currency'] ?? ''));
        $txAmount = abs((float) $row['amount']);
        $invoiceAmount = (float) $row['amount_to_pay'];

        // Cizoměnová úhrada se tu NEŘEŠÍ: rozdíl je tam kurzový (563/663), ne haléřový.
        // Přijatá větev na to má vlastní cross-currency cestu, vydaná ji nemá — a vymýšlet
        // ji naslepo by bylo horší než ji nemít.
        if ((string) $row['source'] !== 'statement'
            || (float) $row['amount'] <= 0.0
            || !in_array((string) $row['match_status'], ['auto_partial', 'auto_exact', 'manual'], true)
            || $txCurrency === ''
            || $txCurrency !== $invoiceCurrency
            || !in_array((string) $row['status'], ['issued', 'sent', 'reminded', 'paid'], true)
            || $invoiceAmount <= 0.0
            || abs((float) $row['allocated'] - $txAmount) >= 0.005
            || abs($txAmount - $invoiceAmount) > self::ROUNDING_TOLERANCE_CENTS / 100.0
            || abs($txAmount - $invoiceAmount) < 0.005
        ) {
            return false;
        }

        $updated = $pdo->prepare('UPDATE invoice_payments SET amount = ? WHERE id = ? AND amount = ?');
        $updated->execute([$invoiceAmount, (int) $row['payment_id'], (float) $row['allocated']]);
        if ($updated->rowCount() !== 1) {
            return false;
        }

        // paid_total i lifecycle drží `invoices`; po změně alokace se musí přepočítat,
        // jinak by doklad zůstal otevřený s číslem, které už neplatí.
        $pdo->prepare(
            'UPDATE invoices i
                SET i.paid_total = (SELECT COALESCE(SUM(p.amount), 0)
                                      FROM invoice_payments p WHERE p.invoice_id = i.id)
              WHERE i.id = ?'
        )->execute([(int) $row['invoice_id']]);
        $settle = $pdo->prepare(
            "UPDATE invoices
                SET status = 'paid',
                    paid_at = COALESCE(paid_at, (SELECT MAX(p.paid_on) FROM invoice_payments p
                                                  WHERE p.invoice_id = invoices.id))
              WHERE id = ? AND status IN ('issued', 'sent', 'reminded')
                AND paid_total >= amount_to_pay"
        );
        $settle->execute([(int) $row['invoice_id']]);
        if ($settle->rowCount() === 1 && (float) $row['amount_to_pay'] > 0) {
            InvoiceWebhookEvents::publish($pdo, (int) $row['invoice_id'], InvoiceWebhookEvents::PAID, InvoiceWebhookEvents::PAYMENT);
        }

        if ((string) $row['match_status'] === 'auto_partial') {
            $pdo->prepare("UPDATE bank_transactions SET match_status = 'auto_exact' WHERE id = ? AND match_status = 'auto_partial'")
                ->execute([$txId]);
        }

        return true;
    }

    /**
     * Přepíše ŽIVÝ zápis spárované úhrady podle aktuálního párování, na místě a k jeho
     * vlastnímu datu. Pro dávkové srovnání haléřového zbytku
     * ({@see PurchaseRoundingSettlementBackfill}) u úhrad, které už zaúčtované jsou,
     * často v datu zamčeném podaným DPH. Zámek tu obchází jen daňově neutrální přepis
     * ({@see \MyInvoice\Service\Accounting\TaxNeutralReclassification}), který
     * PostingService ověří znovu pod zámkem zápisu: haléřové dorovnání 321 ↔ 548/648
     * projde jen do podání DPPO, cokoli jiného skončí `date_locked`.
     *
     * Řádky staví týž {@see buildMatched()} jako živý import — žádná druhá logika.
     */
    public function repostMatchedInPlace(int $supplierId, int $txId, ?int $userId = null): int
    {
        return (new DimensionPeriodGuard($this->db))->transaction(
            fn (): int => $this->repostMatchedInPlaceLocked($supplierId, $txId, $userId),
        );
    }

    private function repostMatchedInPlaceLocked(int $supplierId, int $txId, ?int $userId = null): int
    {
        $tx = $this->lockTransaction($supplierId, $txId);
        if ($tx === null) {
            throw new PostingException('not_found', 'Transakce nenalezena.', 404);
        }
        $live = $this->journal->findBySource($supplierId, 'bank', $txId);
        if ($live === null || ($live['reversed_by'] ?? null) !== null) {
            throw new PostingException('document_not_posted', 'Pohyb nemá živý zápis, který by se dal přepsat.');
        }
        $this->assertNotManagedEuroEntry($supplierId, (int) $live['id'], true);
        if ($this->hasTakenOverBankEntry($supplierId, $txId)) {
            throw new PostingException('taken_over', 'Zápis převzatý z jiného účetního programu se automaticky nepřepisuje.');
        }
        $build = $this->buildMatched($supplierId, $tx);
        $lines = $this->withBankAnalytic($supplierId, $tx, $build['lines']);

        return $this->posting->postDocument($supplierId, 'bank', $txId, $lines, [
            'entry_date'          => (string) $live['entry_date'],
            'document_date'       => $live['document_date'] ?? null,
            'description'         => $live['description'] ?? null,
            'posted'              => true,
            'posted_at'           => $live['posted_at'] ?? null,
            'posted_by'           => isset($live['posted_by']) ? (int) $live['posted_by'] : null,
            'user_id'             => $userId,
            'tax_neutral_rewrite' => true,
        ]);
    }

    public function normalizeRoundingFullPurchase(int $supplierId, int $txId): bool
    {
        // Úhrada pohybu převzatého z jiného programu je saldo zdroje, ne haléřový zbytek.
        if ($this->hasTakenOverBankEntry($supplierId, $txId)) {
            return false;
        }
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            "SELECT bt.id, bt.source, bt.amount, bt.currency AS tx_currency, bt.match_status, bt.posted_at,
                    bt.card_last4, bs.currency AS statement_currency,
                    pm.id AS match_id, pm.invoice_id, pm.purchase_invoice_id, pm.amount AS allocated,
                    pm.match_type, pm.match_confidence,
                    pi.status, pi.amount_to_pay, pi.rounding, pi.exchange_rate, cur.code AS invoice_currency
               FROM bank_transactions bt
               JOIN bank_statements bs ON bs.id = bt.statement_id
               JOIN payment_matches pm ON pm.bank_transaction_id = bt.id AND pm.supplier_id = ?
               JOIN purchase_invoices pi ON pi.id = pm.purchase_invoice_id AND pi.supplier_id = pm.supplier_id
               JOIN currencies cur ON cur.id = pi.currency_id
              WHERE bt.id = ?
              FOR UPDATE"
        );
        $stmt->execute([$supplierId, $txId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        // Jen jednoznačná 1:1 alokace. Víc řádků = split platba (legitimní) nebo duplicitní
        // párování (datová vada) — v obou případech není co srovnávat a hádat se nesmí.
        if (count($rows) !== 1) {
            return false;
        }
        $row = $rows[0];
        $txCurrency = strtoupper(trim((string) ($row['tx_currency'] ?: $row['statement_currency'])));
        $txAmount = abs((float) $row['amount']);
        // Dobropis má amount_to_pay záporné a jeho úhradou je PŘÍCHOZÍ vratka. Srovnává
        // se v absolutní hodnotě; směr pohybu musí znaménku dokladu odpovídat (guard níž).
        $refund = (float) $row['amount_to_pay'] < 0.0;
        $invoiceAmount = abs((float) $row['amount_to_pay']);
        $invoiceCurrency = strtoupper((string) $row['invoice_currency']);
        // Ruční párování nemá confidence (NULL) — důkazem je člověk, ne skóre.
        $manualMatch = (string) $row['match_type'] === 'manual';
        $confidence = (int) ($row['match_confidence'] ?? 0);
        $sameCurrency = $txCurrency !== '' && $txCurrency === $invoiceCurrency;
        // Pohyb přesně na částku „k úhradě", kterou uvádí sám doklad (amount_to_pay +
        // rounding), je plná úhrada i při slabém skóre párování: dodavatel zaokrouhlil
        // a zaplaceno je přesně to, co žádal. Nejde o náhodnou shodu částky, kterou
        // práh 70 chrání. Bez toho zůstal doklad se zaokrouhlením na 321 s haléřovým
        // zbytkem (párování shodou částky a data má skóre 65).
        $rounding = (float) ($row['rounding'] ?? 0);
        $declaredFull = $sameCurrency
            && abs($rounding) >= 0.005
            && abs($txAmount - abs(round((float) $row['amount_to_pay'] + $rounding, 2))) < 0.005;
        $sameCurrencyFull = $sameCurrency
            && ($manualMatch || $confidence >= 70 || $declaredFull)
            && abs($txAmount - $invoiceAmount) <= FxPaymentSettlement::AMOUNT_TOLERANCE;
        $invoiceRate = (float) ($row['exchange_rate'] ?? 0);
        $expectedCzk = $invoiceRate > 0.0
            ? FxPaymentSettlement::expectedLocalAmount($invoiceAmount, $invoiceRate)
            : 0.0;
        $crossCurrencyFull = !$sameCurrency
            && !$refund
            && FxPaymentSettlement::isCzkPaymentOfForeignInvoice($txCurrency, $invoiceCurrency)
            && ($manualMatch || $confidence >= 60)
            && $expectedCzk > 0.0
            && abs($txAmount - $expectedCzk) <= FxPaymentSettlement::matchTolerance($expectedCzk, card: $row['card_last4'] !== null);
        if ((string) $row['source'] !== 'statement'
            || ($refund ? (float) $row['amount'] <= 0.0 : (float) $row['amount'] >= 0.0)
            // auto_exact patří do seznamu taky: rozdíl do EXACT_MATCH_TOLERANCE (0,05) sice
            // fakturu rovnou označí jako paid, ale alokace i tak drží částku TRANSAKCE, takže
            // haléřový zbytek zůstane viset na 321 a doklad vypadá uzavřeně, aniž by byl.
            // Je to týž jev jako u auto_partial, jen v užším pásmu — a o to bezpečnější:
            // pod 5 haléři nejde o částečnou úhradu nikdy.
            || !in_array((string) $row['match_status'], ['auto_partial', 'auto_exact', 'manual'], true)
            || $row['invoice_id'] !== null
            || $row['purchase_invoice_id'] === null
            || !in_array((string) $row['match_type'], ['auto', 'manual'], true)
            || !in_array((string) $row['status'], ['received', 'booked', 'paid'], true)
            || $invoiceAmount <= 0.0
            || abs((float) $row['allocated'] - $txAmount) >= 0.005
            || (!$sameCurrencyFull && !$crossCurrencyFull)
        ) {
            return false;
        }

        if (!(new DocumentPostingGroup($this->db))->hasActive($supplierId, 'purchase_invoice', (int) $row['purchase_invoice_id'])) {
            return false;
        }

        if ($sameCurrencyFull) {
            $updated = $pdo->prepare('UPDATE payment_matches SET amount = ? WHERE id = ? AND amount = ?');
            $updated->execute([$invoiceAmount, (int) $row['match_id'], (float) $row['allocated']]);
            if ($updated->rowCount() !== 1) {
                return false;
            }
            \MyInvoice\Service\Import\ImportedPaidPurchase::releaseForPayment($pdo, $supplierId, (int) $row['purchase_invoice_id']);
        }
        $pdo->prepare(
            "UPDATE purchase_invoices
                SET status = 'paid', paid_at = COALESCE(paid_at, ?)
              WHERE id = ? AND supplier_id = ? AND status IN ('received','booked')"
        )->execute([(string) $row['posted_at'], (int) $row['purchase_invoice_id'], $supplierId]);
        // 'manual' se nepovyšuje — ruční párování je terminální stav a pro účtování
        // stejně platí jako matched; přepsat ho na auto_exact by smazalo stopu člověka.
        $pdo->prepare(
            "UPDATE bank_transactions
                SET match_status = 'auto_exact'
              WHERE id = ? AND match_status = 'auto_partial'"
        )->execute([$txId]);
        return true;
    }

    /**
     * Dorovnání do 1,00 Kč: diff = ΣMD − ΣD. Kladné → 648 (credit), záporné → 548
     * (debit). Nad tolerancí → allocation_mismatch (ruční zaúčtování).
     *
     * @param list<array{account_code:string, side:string, amount:float}> $lines
     */
    private function appendRounding(array &$lines, float $diff, int $supplierId, string $entryDate): void
    {
        $cents = (int) round($diff * 100.0);
        if ($cents === 0) {
            return;
        }
        if (abs($cents) > self::ROUNDING_TOLERANCE_CENTS) {
            throw new PostingException('allocation_mismatch', 'Alokace plateb se liší od částky o víc než 1 Kč.');
        }
        $profile = AccountRoleResolver::fromConnection($this->db)->forDate($supplierId, $entryDate);
        if ($cents > 0) {
            $lines[] = $this->supplementaryLine($profile->account('rounding.gain'), 'credit', $cents / 100.0);
        } else {
            $lines[] = $this->supplementaryLine($profile->account('rounding.loss'), 'debit', -$cents / 100.0);
        }
    }

    /**
     * Popis bankovního zápisu. Skládání je SSOT
     * ({@see \MyInvoice\Service\Accounting\JournalDescriptionBuilder}), sdílená
     * s fakturami, pokladnou i zpětným dogenerováním — dřív tady i v
     * {@see TransferPairService} stála vlastní (a navzájem okopírovaná) verze, která
     * z pohybu vzala jen protistranu a zprávu. Výpis bez protistrany a bez zprávy
     * pak dal popis „BANK-123", několik plateb téže firmě zase popis shodný.
     *
     * `$detail` je věcný obsah nad rámec pohybu (popis z pravidla automatiky, text
     * zadaný účetní v dialogu) — do popisu se přidá jako poslední segment.
     *
     * @param array<string,mixed> $tx
     */
    private function entryDescription(array $tx, ?string $detail = null): string
    {
        // S doklady: spárovaná platba nese číslo dokladu a partnera i tehdy, když banka
        // (výpis přes API) k pohybu nepošle jméno ani zprávu — bez nich zůstal popis
        // v deníku po skrytí čísla účtu a VS prázdný.
        return (new \MyInvoice\Service\Accounting\JournalDescriptionBuilder($this->db))->forBankRowWithDocuments($tx, $detail);
    }

    /** @param array<string,mixed> $tx */
    private function hasMatchingRuleForCurrency(int $supplierId, array $tx): bool
    {
        $direction = (float) $tx['amount'] > 0 ? 'incoming' : 'outgoing';
        $currency = strtoupper($this->effectiveCurrency($tx));
        $match = $this->matchTxArray($supplierId, $tx);
        foreach ($this->rules->findActive($supplierId, $direction) as $rule) {
            if (strtoupper((string) ($rule['applies_currency'] ?? 'CZK')) === $currency
                && $this->ruleMatcher->matching($rule, $match)) {
                return true;
            }
        }
        return false;
    }

    private function markSchedulePaid(int $supplierId, mixed $scheduleId, array $tx): void
    {
        if ($scheduleId === null || $this->taxSchedules === null) {
            return;
        }
        try {
            $this->taxSchedules->markPaid(
                $supplierId,
                (int) $scheduleId,
                round(abs((float) $tx['amount']), 2),
                substr((string) $tx['posted_at'], 0, 10),
                (int) $tx['id'],
            );
        } catch (\PDOException $e) {
            if (($e->errorInfo[0] ?? null) !== '23000') {
                throw $e;
            }
            $this->activity->log('tax_advance_schedule.match_conflict', null, 'bank_transaction', (int) $tx['id'], [
                'schedule_id' => (int) $scheduleId,
            ], supplierId: $supplierId);
        }
    }

    /**
     * @param array<string,mixed> $tx
     * @return array<string,mixed>
     */
    private function matchTxArray(int $supplierId, array $tx): array
    {
        return (new StatementOwnAccount($this->db))->withOwnAccount($supplierId, BankRuleMatcher::txFields($tx), $tx);
    }

    // ── data access ─────────────────────────────────────────────────────────────

    /** @return array<string,mixed>|null */
    public function lockStatement(int $supplierId, int $statementId): ?array
    {
        return (new BankTransactionContext($this->db))->mutableStatement($supplierId, $statementId);
    }

    /** @return array<string,mixed>|null */
    public function lockTransaction(int $supplierId, int $txId): ?array
    {
        return (new BankTransactionContext($this->db))->mutableTransaction($supplierId, $txId);
    }

    /** @return array<string,mixed>|null */
    private function loadTx(int $txId): ?array
    {
        return (new BankTransactionContext($this->db))->find($txId);
    }

    /**
     * Patří transakce (přes hlavičku svého výpisu) danému supplieru?
     *
     * Jediná povolená kontrola tam, kde volající supplier už známe. Predikát je
     * sdílený s ostatními bankovními cestami ({@see BankStatementOwnershipResolver}),
     * takže „vidím výpis" a „smím z něj účtovat" nemůžou rozejít.
     */
    private function txOwnedBySupplier(int $txId, int $supplierId, bool $currentRead = false): bool
    {
        return (new BankStatementOwnershipResolver($this->db))->transactionOwned($txId, $supplierId, $currentRead);
    }

    /**
     * Distinktní supplier_id kandidáti pro číslo účtu výpisu (mirror StatementMatcher).
     *
     * POZOR: slouží VÝHRADNĚ k dohledání vlastníka transakce, jejíhož tenanta ještě
     * neznáme (automatický hook nad importem). Nikdy to není autorizační kontrola —
     * tam, kde supplier přichází ze session, patří {@see txOwnedBySupplier()}.
     *
     * @param array<string,mixed> $tx
     * @return list<int>
     */
    private function resolveSupplierCandidates(array $tx): array
    {
        $recipient = (string) ($tx['recipient_account'] ?? '');
        $ids = [];
        $txId = (int) ($tx['id'] ?? 0);
        if ($txId > 0) {
            $explicit = $this->db->pdo()->prepare(
                'SELECT supplier_id FROM invoice_payments WHERE bank_transaction_id = ?
                 UNION
                 SELECT supplier_id FROM payment_matches WHERE bank_transaction_id = ?
                 UNION
                 SELECT i.supplier_id
                   FROM invoices i
                   JOIN bank_transactions bt ON bt.matched_invoice_id = i.id
                  WHERE bt.id = ?'
            );
            $explicit->execute([$txId, $txId, $txId]);
            foreach ($explicit->fetchAll(PDO::FETCH_COLUMN) as $supplierId) {
                $ids[(int) $supplierId] = true;
            }
            if ($ids !== []) {
                return array_map('intval', array_keys($ids));
            }
        }
        if ($recipient === '') {
            return array_map('intval', array_keys($ids));
        }
        $recipientBank = isset($tx['recipient_bank']) && (string) $tx['recipient_bank'] !== '' ? (string) $tx['recipient_bank'] : null;
        $stmt = $this->db->pdo()->query(
            'SELECT supplier_id, account_number, iban, bank_code FROM currencies
              WHERE (account_number IS NOT NULL OR iban IS NOT NULL) AND supplier_id IS NOT NULL'
        );
        if ($stmt === false) {
            return [];
        }
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $iban = isset($c['iban']) && is_string($c['iban']) ? $c['iban'] : null;
            if ($recipientBank !== null) {
                $candidateBank = (string) ($c['bank_code'] ?? '');
                if ($candidateBank === '' && $iban !== null) {
                    $candidateBank = (string) AccountNumberNormalizer::czechIbanBankCode($iban);
                }
                if ($candidateBank !== '' && $candidateBank !== $recipientBank) {
                    continue;
                }
            }
            if (AccountNumberNormalizer::matchesAny($recipient, $c['account_number'] ?? null, $iban)) {
                $ids[(int) $c['supplier_id']] = true;
            }
        }
        $canonical = AccountNumberNormalizer::canonical($recipient);
        if ($canonical !== null) {
            // Kód banky striktně (zrcadlo BankStatementOwnershipResolver::bankCodeMatch()):
            // shodný, nebo prázdný na OBOU stranách. `IN ('', ?)` dělalo z neúplně
            // vyplněného vlastního účtu wildcard, který přibíral cizí firmy do kandidátů.
            $bank = AccountNumberNormalizer::canonicalBankCode($recipientBank);
            $sql = 'SELECT supplier_id FROM supplier_bank_accounts
                     WHERE is_active = 1 AND account_canonical = ? AND bank_code_norm = ?';
            $params = [$canonical, $bank ?? ''];
            $registered = $this->db->pdo()->prepare($sql);
            $registered->execute($params);
            foreach ($registered->fetchAll(PDO::FETCH_COLUMN) as $supplierId) {
                $ids[(int) $supplierId] = true;
            }
        }
        return array_map('intval', array_keys($ids));
    }

    private function supplierMode(int $supplierId): ?string
    {
        $stmt = $this->db->pdo()->prepare('SELECT accounting_mode FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        $v = $stmt->fetchColumn();
        return $v === false ? null : (string) $v;
    }

    /** @param array<string,mixed> $tx */
    private function effectiveCurrency(array $tx): string
    {
        $c = $tx['currency'] ?? $tx['statement_currency'] ?? null;
        return is_string($c) && $c !== '' ? $c : 'CZK';
    }

    /** @return array<string,mixed>|null */
    private function loadInvoice(int $supplierId, int $invoiceId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT i.id, i.invoice_type, i.status, i.exchange_rate, i.amount_to_pay, i.paid_total, i.parent_invoice_id, i.import_amount_to_pay_czk,
                    cur.code AS currency
               FROM invoices i JOIN currencies cur ON cur.id = i.currency_id
              WHERE i.id = ? AND i.supplier_id = ?'
        );
        $stmt->execute([$invoiceId, $supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @return array<string,mixed>|null */
    private function loadPurchase(int $supplierId, int $pfId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT pi.id, pi.document_kind, pi.status, pi.exchange_rate, pi.amount_to_pay,
                    pi.parent_purchase_invoice_id, cur.code AS currency
               FROM purchase_invoices pi JOIN currencies cur ON cur.id = pi.currency_id
              WHERE pi.id = ? AND pi.supplier_id = ?'
        );
        $stmt->execute([$pfId, $supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    private function accountCode(int $accountId): string
    {
        $stmt = $this->db->pdo()->prepare('SELECT account_code FROM chart_of_accounts WHERE id = ?');
        $stmt->execute([$accountId]);
        $v = $stmt->fetchColumn();
        return $v === false ? '?' : (string) $v;
    }

    /**
     * Zápisy, které automatické párování zaúčtovalo bez návrhu (záznam
     * `bank_match.auto_posted` v auditním logu). Jeden dotaz pro celou stránku: korelovaný
     * EXISTS na řádek dřív procházel JSON payload všech těchto záznamů instance pro každý zápis.
     *
     * @param list<int> $entryIds
     * @return array<int,true>
     */
    private function loggedAutoPostedEntries(int $supplierId, array $entryIds): array
    {
        if ($entryIds === []) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT DISTINCT CAST(JSON_UNQUOTE(JSON_EXTRACT(aal.payload, '$.journal_entry_id')) AS UNSIGNED) AS entry_id
               FROM activity_log aal
              WHERE aal.supplier_id = ? AND aal.action = 'bank_match.auto_posted'
                AND CAST(JSON_UNQUOTE(JSON_EXTRACT(aal.payload, '$.journal_entry_id')) AS UNSIGNED)
                    IN (" . implode(',', array_map('intval', $entryIds)) . ')'
        );
        $stmt->execute([$supplierId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $entryId) {
            $out[(int) $entryId] = true;
        }
        return $out;
    }


    /**
     * Stav zaúčtování transakcí — jediný zdroj pravdy sdílený mezi detailem výpisu
     * ({@see \MyInvoice\Action\Bank\BankStatementAction}) a záložkou „Všechny pohyby"
     * / frontou k zaúčtování ({@see \MyInvoice\Action\Accounting\Bank\BankPostingSuggestionAction}),
     * ať se stav (posted/suggested/transfer) nepočítá na dvou místech jinak. Jen double_entry
     * firma; jinak prázdné (FE gate na accounting_mode). posted = nestornovaný bank zápis,
     * suggested = pending návrh.
     *
     * @param list<int> $txIds
     * @return array<int,array<string,mixed>>
     */
    public function transactionPostingInfo(int $supplierId, array $txIds): array
    {
        if ($txIds === []) {
            return [];
        }
        $payroll = ($this->payrollEvidence ?? new PayrollBankEvidenceGuard($this->db))
            ->postingInfo($supplierId, $txIds);
        $pdo = $this->db->pdo();
        $mode = $pdo->prepare('SELECT accounting_mode FROM supplier WHERE id = ?');
        $mode->execute([$supplierId]);
        if ((string) $mode->fetchColumn() !== 'double_entry') {
            return $payroll;
        }

        $ph = implode(',', array_fill(0, count($txIds), '?'));
        $out = [];

        $entries = $pdo->prepare(
            "SELECT je.source_id AS tx_id, je.id AS entry_id, je.document_no,
                    " . \MyInvoice\Service\Bank\NonInvoiceBankTransactionScope::postedOutsideSaldoSql(
                        (int) $supplierId, 'je.source_id') . " AS outside_saldo,
                    EXISTS(SELECT 1 FROM bank_posting_suggestions aps
                            WHERE aps.supplier_id = je.supplier_id AND aps.journal_entry_id = je.id
                              AND aps.status = 'auto_posted') AS automated,
                    (SELECT aps.source FROM bank_posting_suggestions aps
                      WHERE aps.supplier_id = je.supplier_id AND aps.journal_entry_id = je.id
                        AND aps.status IN ('auto_posted', 'approved')
                      ORDER BY aps.id DESC LIMIT 1) AS automation_source,
                    (SELECT r.name FROM bank_posting_suggestions aps
                       JOIN bank_posting_rules r ON r.id = aps.rule_id AND r.supplier_id = aps.supplier_id
                      WHERE aps.supplier_id = je.supplier_id AND aps.journal_entry_id = je.id
                        AND aps.status IN ('auto_posted', 'approved')
                      ORDER BY aps.id DESC LIMIT 1) AS automation_rule_name
               FROM journal_entries je
              WHERE je.supplier_id = ? AND je.source_type = 'bank' AND je.reversed_by IS NULL
                AND je.source_id IN ($ph)"
        );
        $entries->execute(array_merge([$supplierId], $txIds));
        $entryRows = $entries->fetchAll(PDO::FETCH_ASSOC);
        $loggedAutoPosted = $this->loggedAutoPostedEntries(
            $supplierId,
            array_map(static fn (array $r): int => (int) $r['entry_id'], $entryRows),
        );
        foreach ($entryRows as $r) {
            $logged = isset($loggedAutoPosted[(int) $r['entry_id']]);
            $out[(int) $r['tx_id']] = [
                'status'           => 'posted',
                'journal_entry_id' => (int) $r['entry_id'],
                'document_no'      => $r['document_no'] !== null ? (string) $r['document_no'] : null,
                // Zaúčtováno mimo saldokontní účty (daň, poplatek, odvod, splátka) — pohyb
                // žádnou fakturu nečeká a „Nespárováno" u něj jen mate. SSOT predikátu:
                // {@see \MyInvoice\Service\Bank\NonInvoiceBankTransactionScope}.
                'outside_saldo'    => (bool) $r['outside_saldo'],
                'automated'        => (bool) $r['automated'] || $logged,
                'automation_source'=> $r['automation_source'] !== null
                    ? (string) $r['automation_source']
                    : ($logged ? 'payment_match' : null),
                'rule_name'        => $r['automation_rule_name'] !== null ? (string) $r['automation_rule_name'] : null,
            ];
        }

        foreach ($payroll as $txId => $posting) {
            $out[$txId] = isset($posting['journal_entry_id'])
                ? $posting + ($out[$txId] ?? [])
                : ($out[$txId] ?? []) + $posting;
        }
        $postedRows = [];
        foreach ($out as $txId => $posting) {
            if (isset($posting['journal_entry_id'])) {
                $postedRows[] = 'SELECT ' . (int) $txId . ' AS tx_id, ' . (int) $posting['journal_entry_id'] . ' AS entry_id';
            }
        }
        if ($postedRows !== []) {
            $counterAccounts = $pdo->prepare(
                "SELECT posted_tx.tx_id, c.account_code
                   FROM (" . implode(' UNION ALL ', $postedRows) . ") posted_tx
                   JOIN journal_entries je ON je.id = posted_tx.entry_id
                   JOIN bank_transactions bt ON bt.id = posted_tx.tx_id
                   JOIN bank_statements bs ON bs.id = bt.statement_id
                   JOIN journal_entry_lines l ON l.entry_id = je.id AND l.supplier_id = je.supplier_id
                   JOIN chart_of_accounts c ON c.id = l.account_id AND c.supplier_id = je.supplier_id
                  WHERE je.supplier_id = ? AND je.posted_at IS NOT NULL AND je.reversed_by IS NULL
                    AND c.account_code NOT LIKE '221%'
                    AND NOT (c.account_code LIKE '231%' AND EXISTS (
                        SELECT 1 FROM supplier_bank_accounts sba
                         WHERE sba.supplier_id = je.supplier_id AND sba.kind = 'credit_card'
                           AND sba.account_canonical = TRIM(LEADING '0' FROM REGEXP_REPLACE(IFNULL(bs.account_number, ''), '[^0-9]', ''))
                           AND sba.bank_code_norm = COALESCE(bs.bank_code, '')))
                  ORDER BY c.account_code"
            );
            $counterAccounts->execute([$supplierId]);
            foreach ($counterAccounts->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $txId = (int) $row['tx_id'];
                $codes = $out[$txId]['counter_account_codes'] ?? [];
                if (!in_array((string) $row['account_code'], $codes, true)) $codes[] = (string) $row['account_code'];
                $out[$txId]['counter_account_codes'] = $codes;
            }
        }

        $sugs = $pdo->prepare(
            "SELECT s.bank_transaction_id AS tx_id, s.id, s.source, s.rule_id,
                    s.debit_account_code, s.credit_account_code, s.note, r.name AS rule_name,
                    s.ai_reasoning, s.ai_raw_confidence
               FROM bank_posting_suggestions s
          LEFT JOIN bank_posting_rules r ON r.id = s.rule_id
              WHERE s.supplier_id = ? AND s.status = 'pending' AND s.bank_transaction_id IN ($ph)"
        );
        $sugs->execute(array_merge([$supplierId], $txIds));
        foreach ($sugs->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $txId = (int) $r['tx_id'];
            if (($out[$txId]['status'] ?? null) === 'posted' || !empty($out[$txId]['payroll_posting_blocked'])) {
                continue; // posted má přednost
            }
            $out[$txId] = [
                'status'              => 'suggested',
                'suggestion_id'       => (int) $r['id'],
                'suggestion_source'   => (string) $r['source'],
                'rule_id'             => $r['rule_id'] !== null ? (int) $r['rule_id'] : null,
                'rule_name'           => $r['rule_name'] !== null ? (string) $r['rule_name'] : null,
                'debit_account_code'  => (string) $r['debit_account_code'],
                'credit_account_code' => (string) $r['credit_account_code'],
                'note'                => $r['note'] !== null ? (string) $r['note'] : null,
                'ai_reasoning'        => $r['ai_reasoning'] !== null && $r['ai_reasoning'] !== '' ? (string) $r['ai_reasoning'] : null,
                'ai_confidence_band'  => in_array((string) $r['source'], BankPostingSuggestionRepository::AI_SOURCES, true)
                    ? \MyInvoice\Service\Ai\AiConfidence::band($r['ai_raw_confidence'] !== null ? (float) $r['ai_raw_confidence'] : null)
                    : null,
            ] + ($out[$txId] ?? []);
        }

        // Pohyb, který AI záměrně neklasifikovala, protože jde o zúčtovací případ (známý
        // partner, instituce, historie na saldokontních účtech): nápověda vede k párování
        // nebo k vytvoření dokladu místo čekání na AI návrh. Jen u firem se zapnutou AI.
        $aiOn = $pdo->prepare('SELECT ai_assist_enabled FROM supplier WHERE id = ?');
        $aiOn->execute([$supplierId]);
        if ((int) $aiOn->fetchColumn() === 1) {
            $hints = $pdo->prepare(
                "SELECT entity_id, last_error FROM ai_jobs
                  WHERE supplier_id = ? AND entity_type = 'bank_transaction' AND entity_id IN ($ph)
                    AND job_type = 'classify_bank_tx' AND status = 'skipped' AND last_error LIKE 'settlement\\_case:%'"
            );
            $hints->execute(array_merge([$supplierId], $txIds));
            foreach ($hints->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $txId = (int) $r['entity_id'];
                if (isset($out[$txId]['status'])) {
                    continue;
                }
                $out[$txId] = ($out[$txId] ?? []) + [
                    'ai_hint' => 'settlement_case',
                    'ai_hint_reason' => substr((string) $r['last_error'], strlen('settlement_case:')),
                ];
            }
        }

        $accountStmt = $pdo->prepare(
            'SELECT label, account_canonical, bank_code, iban
               FROM supplier_bank_accounts WHERE supplier_id = ? AND is_active = 1'
        );
        $accountStmt->execute([$supplierId]);
        $ownAccounts = $accountStmt->fetchAll(PDO::FETCH_ASSOC);
        $transfers = $pdo->prepare(
            "SELECT bt.id AS tx_id, bt.amount, bt.counterparty_account, bt.counterparty_bank,
                    CASE WHEN m.out_transaction_id = bt.id THEN m.in_transaction_id ELSE m.out_transaction_id END AS pair_tx_id,
                    pair_bt.statement_id AS pair_statement_id, pair_bt.posted_at AS pair_posted_at,
                    pair_bs.account_number AS pair_account, pair_bs.bank_code AS pair_bank,
                    pair_je.id AS pair_entry_id,
                    (SELECT ts.note FROM bank_posting_suggestions ts
                      WHERE ts.supplier_id = " . (int) $supplierId . " AND ts.bank_transaction_id = bt.id
                        AND ts.source = 'transfer' AND ts.status IN ('pending', 'needs_input', 'blocked')
                      ORDER BY ts.id DESC LIMIT 1) AS transfer_note
               FROM bank_transactions bt
          LEFT JOIN bank_transfer_matches m ON m.supplier_id = ?
                 AND (m.out_transaction_id = bt.id OR m.in_transaction_id = bt.id)
          LEFT JOIN bank_transactions pair_bt ON pair_bt.id = CASE
                    WHEN m.out_transaction_id = bt.id THEN m.in_transaction_id ELSE m.out_transaction_id END
          LEFT JOIN bank_statements pair_bs ON pair_bs.id = pair_bt.statement_id
          LEFT JOIN journal_entries pair_je ON pair_je.supplier_id = ? AND pair_je.source_type = 'bank'
                 AND pair_je.source_id = pair_bt.id AND pair_je.reversed_by IS NULL
              WHERE bt.id IN ($ph)
                AND " . \MyInvoice\Service\Bank\NonInvoiceBankTransactionScope::ownTransferSql((int) $supplierId, 'bt.id')
        );
        $transfers->execute(array_merge([$supplierId, $supplierId], $txIds));
        foreach ($transfers->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $txId = (int) $row['tx_id'];
            // Zablokovaný návrh (převod mezi měnami) nebo kontrola zdvojení nemá pending
            // návrh ani zápis, převodem ale pohyb je a fakturu nečeká.
            $out[$txId] ??= ['status' => null];
            $label = null;
            // Noha bez protiúčtu (banka uvedla jen název firmy) míří na účet spárované nohy.
            $ownAccount = trim((string) ($row['counterparty_account'] ?? '')) !== ''
                ? [(string) $row['counterparty_account'], $row['counterparty_bank']]
                : [(string) ($row['pair_account'] ?? ''), $row['pair_bank'] ?? null];
            $counterpartyCanonical = AccountNumberNormalizer::canonical($ownAccount[0]);
            $counterpartyBank = AccountNumberNormalizer::canonicalBankCode(
                $ownAccount[1] !== null ? (string) $ownAccount[1] : null,
                $ownAccount[0],
            );
            foreach ($ownAccounts as $account) {
                if ($counterpartyCanonical !== (string) $account['account_canonical']) continue;
                $accountBank = AccountNumberNormalizer::canonicalBankCode(
                    $account['bank_code'] !== null ? (string) $account['bank_code'] : null,
                    $account['iban'] !== null ? (string) $account['iban'] : null,
                );
                if ($counterpartyBank !== null && $accountBank !== null && $counterpartyBank !== $accountBank) continue;
                $label = $account['label'] !== null ? (string) $account['label'] : null;
                break;
            }
            $pair = $row['pair_tx_id'] === null ? null : [
                'tx_id' => (int) $row['pair_tx_id'],
                'statement_id' => (int) $row['pair_statement_id'],
                'posted_at' => (string) $row['pair_posted_at'],
                'entry_id' => $row['pair_entry_id'] === null ? null : (int) $row['pair_entry_id'],
            ];
            $out[$txId]['transfer'] = [
                'direction' => (float) $row['amount'] < 0 ? 'out' : 'in',
                'own_account_label' => $label,
                'pair' => $pair,
                'cross_currency' => ($row['transfer_note'] ?? null) === 'cross_currency',
            ];
            $out[$txId]['suggestion_source'] = 'transfer';
        }

        // Poznámky žijí u zápisu deníku (jediná pravda) — pohyb je jen zobrazuje
        // a edituje přes /accounting/journal/{id}/notes.
        $entryIds = [];
        foreach ($out as $txId => $posting) {
            if (isset($posting['journal_entry_id'])) {
                $entryIds[$txId] = (int) $posting['journal_entry_id'];
            }
        }
        if ($entryIds !== []) {
            $notes = (new \MyInvoice\Repository\JournalEntryNoteRepository($this->db))
                ->briefForEntries(array_values($entryIds), $supplierId);
            foreach ($entryIds as $txId => $entryId) {
                $out[$txId]['journal_notes'] = $notes[$entryId] ?? [];
            }
        }

        return $out;
    }

    private function skipPayrollPayment(int $supplierId, int $txId): bool
    {
        if (!(($this->payrollEvidence ?? new PayrollBankEvidenceGuard($this->db))->isUsedByPayrollSafely($txId))) {
            return false;
        }
        $posting = ($this->payrollEvidence ?? new PayrollBankEvidenceGuard($this->db))
            ->postingInfo($supplierId, [$txId])[$txId] ?? [];
        if (!empty($posting['payroll_posting_blocked']) || ($posting['status'] ?? null) === 'posted') {
            $this->suggestions->supersedePendingForTx($supplierId, $txId, 'payroll_payment');
        }
        return true;
    }
}
