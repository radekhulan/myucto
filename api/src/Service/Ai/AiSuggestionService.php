<?php

declare(strict_types=1);

namespace MyInvoice\Service\Ai;

use MyInvoice\Service\Invoice\InvoiceItemKind;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\BankPostingRuleRepository;
use MyInvoice\Repository\BankPostingSuggestionRepository;
use MyInvoice\Service\Accounting\Bank\BankPostingPreview;
use MyInvoice\Service\Accounting\Bank\BankRuleMatcher;
use MyInvoice\Support\ColumnText;
use PDO;

final class AiSuggestionService
{
    /** Šířka `bank_posting_suggestions.note`, kam se ukládá dotaz „Zeptat se AI“. */
    private const BANK_NOTE_LIMIT = 255;

    public function __construct(
        private readonly Connection $db,
        private readonly AiPayloadSanitizer $sanitizer,
        private readonly EmbeddingGatewayInterface $embeddings,
        private readonly KnnSuggester $knn,
        private readonly LlmClassifierInterface $classifier,
        private readonly BankPostingSuggestionRepository $bankSuggestions,
        private readonly AiSuggestionRepository $suggestions,
        private readonly AiKillSwitchService $killSwitch,
        private readonly AiJobService $jobs,
        private readonly BankPostingRuleRepository $bankRules,
        private readonly BankRuleMatcher $ruleMatcher,
        private readonly AiAccountingScope $accountingScope,
        private readonly BankSettlementCaseDetector $settlementCases,
        private readonly BankPostingPreview $bankPreview,
        private readonly \MyInvoice\Service\Accounting\Expense\SupplierPostingHistory $vendorHistory,
    ) {}

    /**
     * `$postedAt` = datum pohybu, když ho volající má po ruce (ušetří dotaz). Pohyb mimo
     * vedené účetnictví se do fronty nezařadí ({@see AiAccountingScope}).
     */
    public function enqueueBank(int $supplierId, int $txId, ?string $postedAt = null): bool
    {
        if (!$this->scopeEnabled($supplierId, 'bank_tx')) {
            return false;
        }
        $postedAt ??= $this->bankTransaction($supplierId, $txId)['posted_at'] ?? null;
        if ($this->accountingScope->bankTransactionOutside($supplierId, is_string($postedAt) ? $postedAt : null) !== null) {
            return false;
        }
        $knnAvailable = !$this->killSwitch->isMuted($supplierId, 'knn')
            && !$this->bankSuggestions->hasRejectedSource($supplierId, $txId, 'knn');
        $llmAvailable = !$this->killSwitch->isMuted($supplierId, 'llm')
            && !$this->bankSuggestions->hasRejectedSource($supplierId, $txId, 'llm');
        return ($knnAvailable || $llmAvailable)
            && $this->jobs->enqueue($supplierId, 'classify_bank_tx', 'bank_transaction', $txId);
    }

    public function enqueuePurchase(int $supplierId, int $purchaseId): bool
    {
        return $this->scopeEnabled($supplierId, 'purchase_invoices')
            && $this->jobs->enqueue($supplierId, 'classify_purchase', 'purchase_invoice', $purchaseId);
    }

    /** @return array<string,mixed> */
    public function suggestBankNow(int $supplierId, int $txId, ?string $userQuery = null): array
    {
        if (!$this->scopeEnabled($supplierId, 'bank_tx')) {
            return ['ok' => false, 'error' => 'ai_disabled'];
        }
        $tx = $this->bankTransaction($supplierId, $txId);
        if ($tx === null) {
            return ['ok' => false, 'error' => 'not_found'];
        }
        // Job ve frontě je jen fotka stavu v okamžiku zařazení. Než ho worker vezme,
        // může tx dávno zaúčtovat pravidlo/detektor/ruční kontace (u ostrých dat i o
        // dny později) — klasifikovat ji pak znamená utratit tokeny za návrh, který je
        // duplicitní vůči živému zápisu a v UI vypadá jako práce navíc. Obě kontroly
        // běží PŘED sanitizací i rezervací limitu, takže stálý job nestojí ani token.
        if ($this->hasLiveEntry($supplierId, $txId)) {
            return ['ok' => false, 'error' => 'already_posted'];
        }
        if ($this->matchesActiveRule($supplierId, $tx)) {
            return ['ok' => false, 'error' => 'rule_matched'];
        }
        // Pohyb, ke kterému existuje doklad (spárovaný, nebo navržený k párování), se účtuje
        // přes doklad. Kontace z popisu by tu byla jen šum, typicky náklad místo 321.
        if ($userQuery === null && $this->awaitsDocument($supplierId, $tx)) {
            return ['ok' => false, 'error' => 'document_match'];
        }
        // Pohyb, který se v MyÚčtu účtovat nebude (firma účetnictví nevede, pohyb je před
        // jeho začátkem). Na výslovný dotaz účetní se odpoví i tak — ta ví, proč se ptá.
        if ($userQuery === null) {
            $outside = $this->accountingScope->bankTransactionOutside($supplierId, (string) ($tx['posted_at'] ?? ''));
            if ($outside !== null) {
                return ['ok' => false, 'error' => $outside];
            }
            // Úhrada faktury, odvod, výplata: správná odpověď je zúčtovací účet, který
            // model navrhnout nesmí. Pohyb patří k párování nebo dokladu, ne do LLM.
            $settlement = $this->settlementCases->reason($supplierId, $tx);
            if ($settlement !== null) {
                return ['ok' => false, 'error' => 'settlement_case:' . $settlement];
            }
        }
        $pending = $this->bankSuggestions->pendingForTx($supplierId, $txId);
        if ($pending !== null && $userQuery === null) {
            return ['ok' => true, 'suggestion' => $pending];
        }
        $knnRejected = $this->bankSuggestions->hasRejectedSource($supplierId, $txId, 'knn');
        $llmRejected = $this->bankSuggestions->hasRejectedSource($supplierId, $txId, 'llm');
        if ($userQuery === null && $knnRejected && $llmRejected) {
            return ['ok' => false, 'error' => 'previously_rejected'];
        }
        $sanitized = $this->sanitizer->sanitizeBankTx($supplierId, $tx, $userQuery);
        if (($sanitized['ok'] ?? false) !== true) {
            return ['ok' => false, 'error' => $sanitized['error'] ?? 'sanitize_failed'];
        }
        if (!$this->jobs->tryReserveClassification($supplierId)) {
            return ['ok' => false, 'error' => 'daily_limit'];
        }

        $result = null;
        $source = 'llm';
        if ($userQuery === null && !$knnRejected && !$this->killSwitch->isMuted($supplierId, 'knn')
            && $this->embeddings->isAvailable($supplierId) && $this->knn->isWarm($supplierId, 'bank_transaction')) {
            $embedded = $this->embeddings->embed($supplierId, [$sanitized['text']]);
            if (($embedded['ok'] ?? false) === true && is_array($embedded['embeddings'][0] ?? null)) {
                $vector = json_encode(array_map('floatval', $embedded['embeddings'][0]), JSON_THROW_ON_ERROR);
                $neighbor = $this->knn->suggestForVector($supplierId, 'bank_transaction', $vector);
                $pair = $neighbor === null ? null : $this->statementPair($supplierId, $tx, $neighbor['debit'], $neighbor['credit']);
                if ($pair !== null && $this->validBankPair($supplierId, $pair['debit'], $pair['credit'], (string) $sanitized['data']['direction'])) {
                    $source = 'knn';
                    $result = [
                        'ok' => true, 'debit' => $pair['debit'], 'credit' => $pair['credit'],
                        'confidence' => $neighbor['confidence'], 'raw_confidence' => $neighbor['raw_confidence'] ?? null,
                        'reasoning' => 'looks_like:#' . $neighbor['neighbor_tx_id'],
                        'model' => $embedded['model'] ?? null, 'provider' => $embedded['provider'] ?? null,
                        'operation_type' => 'other',
                    ];
                }
            }
        }
        if ($result === null) {
            if ($userQuery === null && $llmRejected) {
                return ['ok' => false, 'error' => 'previously_rejected'];
            }
            if ($this->killSwitch->isMuted($supplierId, 'llm')) {
                return ['ok' => false, 'error' => $knnRejected ? 'previously_rejected' : 'source_muted'];
            }
            $result = $this->classifier->classifyBankTransaction($supplierId, $sanitized['data'], $this->fewShot($supplierId, 'bank_transaction'));
            // Náklad se počítá u KAŽDÉHO volání, i u odpovědi, která se neuloží
            // (nízká jistota, nepovolený účet) — jinak metrika náklady podhodnocuje.
            $this->cost($supplierId, 'llm', $result);
        }
        if (($result['ok'] ?? false) !== true) {
            return $result;
        }
        if ($source === 'llm') {
            // Bankovní stranu určuje výpis, ne model: model volí jen protiúčet. Syntetika
            // protiúčtu s jedinou aktivní analytikou se svede na ni (stejně jako zápis).
            $pair = $this->statementPair($supplierId, $tx, (string) $result['debit'], (string) $result['credit']);
            if ($pair === null || !$this->validBankPair($supplierId, $pair['debit'], $pair['credit'], (string) $sanitized['data']['direction'])) {
                return ['ok' => false, 'error' => 'invalid_accounts:' . $result['debit'] . '/' . $result['credit']];
            }
            $result['debit'] = $pair['debit'];
            $result['credit'] = $pair['credit'];
        }
        $raw = isset($result['raw_confidence']) ? (float) $result['raw_confidence'] : null;
        // Model sám přiznal, že účel platby nepozná. Takový návrh účetní jen odmítá,
        // proto se automaticky neukládá; na výslovný dotaz se ukáže vždy.
        if ($userQuery === null && $source === 'llm' && ($raw ?? 0.0) < AiConfidence::MIN_RAW) {
            return ['ok' => false, 'error' => sprintf('low_confidence:%.2f', $raw ?? 0.0)];
        }
        // §12a — i uživatelský dotaz „Zeptat se AI" se persistuje stejnou cestou (createIfNoPending),
        // aby existoval audit trail (co AI navrhla + na jaký dotaz v note). Idempotence pending návrhů
        // zůstává: když už pending existuje, createIfNoPending vrátí ten stávající (žádná duplicita).
        // Dotaz smí mít 500 znaků, poznámka návrhu (`bank_posting_suggestions.note`) jen
        // BANK_NOTE_LIMIT: delší dotaz se v auditní stopě zkrátí s „…“, celý šel modelu.
        $note = $userQuery !== null
            ? ColumnText::fit($userQuery, self::BANK_NOTE_LIMIT)
            : ($source === 'knn' ? $result['reasoning'] : null);
        $created = $this->bankSuggestions->createIfNoPending([
            'supplier_id' => $supplierId,
            'bank_transaction_id' => $txId,
            'rule_id' => null,
            'source' => $source,
            'debit_account_code' => $result['debit'],
            'credit_account_code' => $result['credit'],
            'amount' => round(abs((float) $tx['amount']), 2),
            'description' => (string) ($tx['description'] ?? $tx['counterparty_name'] ?? ''),
            'status' => 'pending',
            'note' => $note,
            'confidence' => min(AiConfidence::STORED_CAP, (float) $result['confidence']),
            'ai_raw_confidence' => $raw,
            'operation_type' => 'ai.' . (string) ($result['operation_type'] ?? 'other'),
            'ai_reasoning' => $source === 'llm' ? (string) ($result['reasoning'] ?? '') : null,
            'ai_model' => $result['model'] ?? null,
            'ai_provider' => $result['provider'] ?? null,
            'ai_prompt_version' => 'clf-tx-v1',
        ]);
        if ($created['created']) {
            $this->metric($supplierId, $source, 'suggested_count');
        }
        $row = $this->bankSuggestions->find($supplierId, $created['id']);
        return ['ok' => true, 'suggestion' => $row];
    }

    /**
     * Návrh pro přijatou fakturu ve chvíli, kdy o ní účetní rozhoduje.
     *
     * Bez dotazu jen pro rozpracovaný doklad (editor konceptu, zbylé joby ve frontě). Job,
     * který doběhne až po přijetí dokladu, skončí `not_draft` a nic nestojí: na snímku
     * produkce se 98 % dokladů přijalo do pár sekund po uložení konceptu, takže návrh z
     * fronty přišel vždy pozdě. S dotazem (zaúčtovací popup) i pro přijatý doklad, který
     * ještě není zaúčtovaný — právě tam se účetní ptá.
     *
     * `$userQuery` = dotaz účetní ze zaúčtovacího popupu („platba za nájem serverovny").
     * Vlastní dotaz obchází čekající návrh i KNN: existující návrh je odpovědí na doklad
     * BEZ té souvislosti a soused z KNN se hledá podle podobnosti dokladů, kterou text
     * dotazu nezmění. Zeptat se a dostat zpátky starou odpověď by z tlačítka udělalo atrapu.
     *
     * @return array<string,mixed>
     */
    public function suggestPurchaseNow(int $supplierId, int $purchaseId, ?string $userQuery = null): array
    {
        if (!$this->scopeEnabled($supplierId, 'purchase_invoices')) {
            return ['ok' => false, 'error' => 'ai_disabled'];
        }
        $undecided = $userQuery !== null;
        $invoice = $this->purchaseInvoice($supplierId, $purchaseId, !$undecided);
        if ($invoice === null) {
            return ['ok' => false, 'error' => !$undecided && $this->purchaseInvoice($supplierId, $purchaseId, false) !== null ? 'not_draft' : 'not_found'];
        }
        $pending = $this->suggestions->pendingForEntity($supplierId, 'purchase_invoice', $purchaseId);
        if ($pending !== null && $userQuery === null) {
            return ['ok' => true, 'suggestion' => $pending];
        }
        if ($userQuery === null && ($decided = $this->purchaseDecidedWithoutAi($supplierId, $invoice)) !== null) {
            return ['ok' => false, 'error' => $decided];
        }
        $sanitized = $this->sanitizer->sanitizePurchaseInvoice($supplierId, $invoice, $userQuery);
        if (($sanitized['ok'] ?? false) !== true) {
            return ['ok' => false, 'error' => $sanitized['error'] ?? 'sanitize_failed'];
        }
        if (!$this->jobs->tryReserveClassification($supplierId)) {
            return ['ok' => false, 'error' => 'daily_limit'];
        }
        $result = null;
        $source = 'llm';
        if ($userQuery === null && !$this->killSwitch->isMuted($supplierId, 'knn')
            && $this->embeddings->isAvailable($supplierId) && $this->knn->isWarm($supplierId, 'purchase_invoice')) {
            $embedded = $this->embeddings->embed($supplierId, [$sanitized['text']]);
            if (($embedded['ok'] ?? false) === true && is_array($embedded['embeddings'][0] ?? null)) {
                $vector = json_encode(array_map('floatval', $embedded['embeddings'][0]), JSON_THROW_ON_ERROR);
                $neighbor = $this->knn->suggestForVector($supplierId, 'purchase_invoice', $vector);
                if ($neighbor !== null && $this->validPurchaseDebit($supplierId, $neighbor['debit'])) {
                    $source = 'knn';
                    $result = [
                        'ok' => true, 'debit' => $neighbor['debit'], 'expense_category_id' => null,
                        'confidence' => $neighbor['confidence'], 'raw_confidence' => $neighbor['raw_confidence'] ?? null,
                        'reasoning' => 'looks_like:#' . $neighbor['neighbor_tx_id'],
                        'model' => $embedded['model'] ?? null, 'provider' => $embedded['provider'] ?? null,
                    ];
                }
            }
        }
        $categories = $this->expenseCategories($supplierId);
        if ($result === null) {
            if ($this->killSwitch->isMuted($supplierId, 'llm')) {
                return ['ok' => false, 'error' => 'source_muted'];
            }
            $result = $this->classifier->suggestPurchasePosting($supplierId, $sanitized['data'], $this->fewShot($supplierId, 'purchase_invoice'), $categories);
            $this->cost($supplierId, 'llm', $result);
        }
        if (($result['ok'] ?? false) !== true) {
            return $result;
        }
        $raw = isset($result['raw_confidence']) ? (float) $result['raw_confidence'] : null;
        if ($userQuery === null && $source === 'llm' && ($raw ?? 0.0) < AiConfidence::MIN_RAW) {
            return ['ok' => false, 'error' => sprintf('low_confidence:%.2f', $raw ?? 0.0)];
        }
        $current = $this->purchaseInvoice($supplierId, $purchaseId, !$undecided);
        if ($current === null) {
            return ['ok' => false, 'error' => 'not_found'];
        }
        // Kontrola hlídá, jestli se doklad nezměnil, než odpověděl model. Dotaz proto musí
        // do obou stran srovnání — jinak by ho druhá strana neměla, hashe by se rozešly
        // a KAŽDÝ dotaz by skončil na „stale_document".
        $currentSanitized = $this->sanitizer->sanitizePurchaseInvoice($supplierId, $current, $userQuery);
        if (($currentSanitized['ok'] ?? false) !== true || !hash_equals(hash('sha256', $sanitized['text']), hash('sha256', $currentSanitized['text']))) {
            return ['ok' => false, 'error' => 'stale_document'];
        }
        // Vlastní dotaz nahrazuje dřívější čekající návrh — jinak by ho unikátní index
        // „jeden pending na doklad" odmítl a vrátila by se stará odpověď (viz repository).
        if ($userQuery !== null) {
            $this->suggestions->supersedePending($supplierId, 'purchase_invoice', $purchaseId);
        }
        $created = $this->suggestions->create([
            'supplier_id' => $supplierId, 'entity_type' => 'purchase_invoice', 'entity_id' => $purchaseId,
            'source' => $source, 'payload' => [
                'debit_account_code' => $result['debit'], 'expense_category_id' => $result['expense_category_id'] ?? null,
            ],
            // Otisk dokladu BEZ dotazu: podle něj potvrzení a zaúčtování poznají, že se doklad
            // od návrhu nezměnil ({@see purchaseInputHash()}), a dotaz do dokladu nepatří.
            'input_hash' => $userQuery === null ? hash('sha256', $currentSanitized['text']) : $this->purchaseInputHash($supplierId, $purchaseId),
            'confidence' => min(AiConfidence::STORED_CAP, (float) $result['confidence']), 'raw_confidence' => $raw,
            'model' => $result['model'] ?? null,
            'provider' => $result['provider'] ?? null, 'prompt_version' => $source === 'llm' ? 'clf-pf-v1' : null,
            // Dotaz účetní se ukládá do zdůvodnění, aby v auditní stopě zůstalo, NA CO
            // model odpovídal — bez toho je návrh s vlastním dotazem zpětně nečitelný.
            'reasoning' => $userQuery !== null
                ? mb_substr('dotaz: ' . trim($userQuery) . ' | ' . (string) ($result['reasoning'] ?? ''), 0, 500)
                : ($result['reasoning'] ?? null),
        ]);
        if ($created['created']) {
            $this->metric($supplierId, $source, 'suggested_count');
        }
        return ['ok' => true, 'suggestion' => $this->suggestions->find($supplierId, $created['id'])];
    }

    /**
     * Deterministika má přednost před AI: když každá položka už nese účet, nebo historie
     * dodavatele jednoznačně říká, kam jeho doklady patří ({@see SupplierPostingHistory}),
     * model by jen draze zopakoval známou odpověď. Vrací kód důvodu, nebo null.
     *
     * @param array<string,mixed> $invoice
     */
    private function purchaseDecidedWithoutAi(int $supplierId, array $invoice): ?string
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT COUNT(*) total, SUM(expense_account_code IS NOT NULL AND expense_account_code<>"") with_account
               FROM purchase_invoice_items WHERE purchase_invoice_id=? AND ' . InvoiceItemKind::sqlAmountLine()
        );
        $stmt->execute([(int) $invoice['id']]);
        $items = $stmt->fetch(PDO::FETCH_ASSOC) ?: ['total' => 0, 'with_account' => 0];
        if ((int) $items['total'] > 0 && (int) $items['total'] === (int) $items['with_account']) {
            return 'items_decided';
        }
        $vendorId = (int) ($invoice['vendor_id'] ?? 0);
        if ($vendorId > 0 && (string) ($invoice['document_kind'] ?? 'invoice') === 'invoice') {
            $date = $invoice['tax_date'] ?? $invoice['issue_date'] ?? null;
            if ($this->vendorHistory->forVendor($supplierId, $vendorId, $date !== null ? (string) $date : null, (int) $invoice['id']) !== null) {
                return 'vendor_history';
            }
        }
        return null;
    }

    public function purchaseInputHash(int $supplierId, int $purchaseId): ?string
    {
        $invoice = $this->purchaseInvoice($supplierId, $purchaseId, false);
        if ($invoice === null) {
            return null;
        }
        $sanitized = $this->sanitizer->sanitizePurchaseInvoice($supplierId, $invoice);
        return ($sanitized['ok'] ?? false) === true ? hash('sha256', $sanitized['text']) : null;
    }

    public function invalidatePurchase(int $supplierId, int $purchaseId): void
    {
        $this->suggestions->expireForEntity($supplierId, 'purchase_invoice', $purchaseId);
    }

    public function scopeEnabled(int $supplierId, string $scope): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT ai_assist_enabled,ai_assist_scope FROM supplier WHERE id=?');
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !(bool) $row['ai_assist_enabled']) {
            return false;
        }
        return in_array($scope, array_filter(explode(',', (string) $row['ai_assist_scope'])), true);
    }

    /**
     * Připíše náklad jednoho volání modelu do denní metriky bez ohledu na výsledek.
     *
     * @param array<string,mixed> $result
     */
    private function cost(int $supplierId, string $source, array $result): void
    {
        $cost = $this->estimatedCost($result);
        if ($cost <= 0.0) {
            return;
        }
        $this->db->pdo()->prepare(
            'INSERT INTO ai_metrics (supplier_id,source,metric_date,cost_czk) VALUES (?,?,CURDATE(),?)
             ON DUPLICATE KEY UPDATE cost_czk=cost_czk+VALUES(cost_czk)'
        )->execute([$supplierId, $source, $cost]);
    }

    public function metric(int $supplierId, string $source, string $column, float $cost = 0.0): void
    {
        if (!in_array($source, ['knn', 'llm', 'anomaly'], true)
            || !in_array($column, ['suggested_count', 'accepted_count', 'overridden_count', 'rejected_count'], true)) {
            return;
        }
        $this->db->pdo()->prepare(
            "INSERT INTO ai_metrics (supplier_id,source,metric_date,{$column},cost_czk)
             VALUES (?,?,CURDATE(),1,?)
             ON DUPLICATE KEY UPDATE {$column}={$column}+1,cost_czk=cost_czk+VALUES(cost_czk)"
        )->execute([$supplierId, $source, $cost]);
    }

    /** @return list<array<string,string>> */
    private function fewShot(int $supplierId, string $entityType): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT sanitized_text,label_debit,label_credit FROM ai_embeddings
              WHERE supplier_id=? AND entity_type=? AND label_debit IS NOT NULL ORDER BY created_at DESC LIMIT 5'
        );
        $stmt->execute([$supplierId, $entityType]);
        return array_map(static fn (array $row): array => [
            'text' => (string) $row['sanitized_text'], 'debit' => (string) $row['label_debit'],
            'credit' => (string) ($row['label_credit'] ?? ''),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Má tx živý (nestornovaný) zápis v deníku? Stejná podmínka jako guard
     * `already_posted` v BankPostingService::handleTransactionInTransaction().
     */
    /**
     * Čeká pohyb na doklad? Už spárovaný, nebo k němu párování našlo kandidáta ke kontrole
     * (důvod `*_requires_review`), případně je otevřený návrh párování.
     *
     * @param array<string,mixed> $tx
     */
    private function awaitsDocument(int $supplierId, array $tx): bool
    {
        if ((string) ($tx['match_status'] ?? 'unmatched') !== 'unmatched'
            || str_ends_with((string) ($tx['match_reason'] ?? ''), '_requires_review')) {
            return true;
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT 1 FROM payment_matches WHERE supplier_id = ? AND bank_transaction_id = ?
             UNION ALL
             SELECT 1 FROM bank_match_suggestions WHERE supplier_id = ? AND bank_transaction_id = ? AND status = 'pending'
             LIMIT 1"
        );
        $stmt->execute([$supplierId, (int) $tx['id'], $supplierId, (int) $tx['id']]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Důvod, proč by se na pohyb dnes AI už neptala: patří k dokladu, nebo ho řeší pravidlo.
     * Starší návrh pak jen zdržuje.
     */
    public function outdatedBankReason(int $supplierId, int $txId): ?string
    {
        $tx = $this->bankTransaction($supplierId, $txId);
        if ($tx === null) {
            return null;
        }
        if ($this->awaitsDocument($supplierId, $tx) || $this->settlementCases->reason($supplierId, $tx) !== null) {
            return 'awaits_document';
        }
        return $this->matchesActiveRule($supplierId, $tx) ? 'rule_matched' : null;
    }

    private function hasLiveEntry(int $supplierId, int $txId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT 1 FROM journal_entries
              WHERE supplier_id=? AND source_type='bank' AND source_id=? AND reversed_by IS NULL
              LIMIT 1"
        );
        $stmt->execute([$supplierId, $txId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Sedí na tx některé aktivní pravidlo? Pravidlo mohlo vzniknout až po zařazení
     * jobu do fronty (typicky ho uživatel založil právě proto, aby AI tenhle druh
     * pohybu nemusela řešit) — deterministická kontace má vždy přednost před LLM.
     *
     * @param array<string,mixed> $tx
     */
    private function matchesActiveRule(int $supplierId, array $tx): bool
    {
        $amount = (float) $tx['amount'];
        if ($amount === 0.0) {
            return false;
        }
        $currency = strtoupper((string) ($tx['currency'] ?? $tx['statement_currency'] ?? 'CZK'));
        $matchTx = [
            'amount'               => $amount,
            'variable_symbol'      => isset($tx['variable_symbol']) ? (string) $tx['variable_symbol'] : null,
            'counterparty_account' => isset($tx['counterparty_account']) ? (string) $tx['counterparty_account'] : null,
            'counterparty_bank'    => isset($tx['counterparty_bank']) ? (string) $tx['counterparty_bank'] : null,
            'description'          => isset($tx['description']) ? (string) $tx['description'] : null,
            'counterparty_name'    => isset($tx['counterparty_name']) ? (string) $tx['counterparty_name'] : null,
            'card_last4'           => isset($tx['card_last4']) ? (string) $tx['card_last4'] : null,
        ];
        $matchTx = (new \MyInvoice\Service\Accounting\Bank\StatementOwnAccount($this->db))->withOwnAccount($supplierId, $matchTx, $tx);
        foreach ($this->bankRules->findActive($supplierId, $amount > 0 ? 'incoming' : 'outgoing') as $rule) {
            if (strtoupper((string) ($rule['applies_currency'] ?? 'CZK')) !== $currency) {
                continue;
            }
            if ($this->bankSuggestions->hasRejected($supplierId, (int) $tx['id'], (int) $rule['id'])) {
                continue; // M3a — odmítnutou dvojici (tx, pravidlo) nenabízet, AI smí zaskočit
            }
            if ($this->ruleMatcher->matching($rule, $matchTx)) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string,mixed>|null */
    private function bankTransaction(int $supplierId, int $txId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT bt.*,bs.account_number recipient_account,bs.bank_code recipient_bank,bs.currency statement_currency
               FROM bank_transactions bt JOIN bank_statements bs ON bs.id=bt.statement_id
              WHERE bt.id=? AND bs.supplier_id=?'
        );
        $stmt->execute([$txId, $supplierId]);
        $tx = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($tx) ? $tx : null;
    }

    /**
     * `$draftOnly` = jen koncept; jinak nestornovaný doklad, který ještě nemá živý zápis
     * v deníku (o kontaci se pořád rozhoduje).
     */
    private function purchaseInvoice(int $supplierId, int $purchaseId, bool $draftOnly = true): ?array
    {
        $statusClause = $draftOnly ? ' AND pi.status="draft"' : ' AND pi.status<>"cancelled"
                AND NOT EXISTS (
                    SELECT 1 FROM journal_entries je
                     WHERE je.supplier_id=pi.supplier_id AND je.source_type="purchase_invoice"
                       AND je.source_id=pi.id AND je.reversed_by IS NULL
                )';
        $stmt = $this->db->pdo()->prepare(
            'SELECT pi.*,c.company_name vendor_name,cur.code currency,
                    CONCAT_WS(" ",pi.note_above_items,pi.note_below_items) description
               FROM purchase_invoices pi
               LEFT JOIN clients c ON c.id=pi.vendor_id AND c.supplier_id=pi.supplier_id
               LEFT JOIN currencies cur ON cur.id=pi.currency_id AND cur.supplier_id=pi.supplier_id
              WHERE pi.supplier_id=? AND pi.id=?' . $statusClause . ' AND COALESCE(pi.is_fixed_asset,0)=0
                AND NOT EXISTS (
                    SELECT 1 FROM purchase_invoice_vat_allocations piva
                     WHERE piva.supplier_id=pi.supplier_id AND piva.purchase_invoice_id=pi.id
                )'
        );
        $stmt->execute([$supplierId, $purchaseId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    private function validBankPair(int $supplierId, string $debit, string $credit, string $direction): bool
    {
        if ((str_starts_with($debit, '221') === str_starts_with($credit, '221'))
            || ($direction === 'in' && !str_starts_with($debit, '221'))
            || ($direction === 'out' && !str_starts_with($credit, '221'))
            || preg_match('/^(?:311|321|314|324|325|33|34)/', $debit) === 1
            || preg_match('/^(?:311|321|314|324|325|33|34)/', $credit) === 1) {
            return false;
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT COUNT(*) FROM chart_of_accounts WHERE supplier_id=? AND account_code IN (?,?) AND is_active=1'
        );
        $stmt->execute([$supplierId, $debit, $credit]);
        return (int) $stmt->fetchColumn() === ($debit === $credit ? 1 : 2);
    }

    /**
     * Kontace tak, jak ji zapíše deník: bankovní noha `221*` na analytiku účtu výpisu,
     * protiúčet se syntetikou s jedinou aktivní analytikou na tu analytiku
     * ({@see BankPostingPreview}). Návrh pak schvaluje přesně to, co se zaúčtuje — dřív
     * AI navrhla holé `221` a účetní ho musela opravovat na `221.100`.
     *
     * Null = pár nemá právě jednu bankovní stranu.
     *
     * @param array<string,mixed> $tx
     * @return array{debit:string,credit:string}|null
     */
    private function statementPair(int $supplierId, array $tx, string $debit, string $credit): ?array
    {
        if (!BankAccountPairNormalizer::hasExactlyOneBankSide($debit, $credit)) {
            return null;
        }
        $debitBank = str_starts_with($debit, '221');
        $debit = $debitBank ? '221' : $debit;
        $credit = $debitBank ? $credit : '221';
        $codes = $this->bankPreview->codes($supplierId, $tx, $debit, $credit);
        return ['debit' => $codes['debit'], 'credit' => $codes['credit']];
    }

    private function validPurchaseDebit(int $supplierId, string $debit): bool
    {
        if (\MyInvoice\Service\Accounting\SettlementAccounts::isSettlement($debit)) {
            return false;
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1 FROM chart_of_accounts WHERE supplier_id=? AND account_code=? AND is_active=1'
        );
        $stmt->execute([$supplierId, $debit]);
        return $stmt->fetchColumn() !== false;
    }

    /** @return list<array<string,mixed>> */
    private function expenseCategories(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT id,code FROM expense_categories WHERE supplier_id=? AND archived=0 ORDER BY code');
        $stmt->execute([$supplierId]);
        $categories = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $safeCode = $this->sanitizer->sanitizeUserContext((string) $row['code']);
            if ($safeCode !== '') {
                $categories[] = ['id' => (int) $row['id'], 'code' => $safeCode];
            }
        }
        return $categories;
    }

    /** @param array<string,mixed> $result */
    private function estimatedCost(array $result): float
    {
        $input = (int) ($result['usage']['input_tokens'] ?? 0);
        $output = (int) ($result['usage']['output_tokens'] ?? 0);
        return round(($input * 0.000004 + $output * 0.00002) * 23.5, 4);
    }
}
