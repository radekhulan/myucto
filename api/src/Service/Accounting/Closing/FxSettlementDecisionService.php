<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Closing;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\ClosingRepository;
use MyInvoice\Repository\FxSettlementDecisionRepository;
use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\ActivityLogger;

/**
 * Výslovné rozhodnutí účetní o cizoměnových dokladech, jejichž zůstatek evidence úhrad nedoloží
 * a které proto zastaví krok Kurzové rozdíly ({@see FxUnprovenDocuments}).
 *
 *  - `ledger`: zůstatek v měně i v Kč se vezme z účetního deníku. Rozhodnutí se přijme jen pro
 *    doklad, jehož zůstatek z deníku jde doložit ({@see \MyInvoice\Repository\FxLedgerPositionProof}),
 *    a evidence ho ověřuje znovu při každém výpočtu.
 *  - `exclude`: doklad se z přecenění vyřadí. Jen doklad s hlavičkou v Kč (není cizoměnová
 *    položka, měna na řádku deníku je chybná stopa) nebo doklad k datu uhrazený, u kterého
 *    rozpor v evidenci úhrad zůstatek v měně nemění. Korunový zůstatek, který na dokladu
 *    případně zůstane, přecenění neřeší, vyrovná ho oprava úhrad.
 *
 * Rozhodnutí vyžaduje odůvodnění, smí ho jen uzávěrkové právo, zapisuje se do auditní stopy
 * a lze ho vzít zpět, dokud krok Kurzové rozdíly v období není zaúčtovaný. Dávka se přijme
 * celá, nebo vůbec.
 */
final class FxSettlementDecisionService
{
    private const MAX_DOCUMENTS = 2000;

    public function __construct(
        private readonly Connection $db,
        private readonly AccountingPeriodRepository $periods,
        private readonly ClosingRepository $closing,
        private readonly ActivityLogger $activity,
    ) {}

    /** @return list<array<string,mixed>> */
    public function list(int $supplierId, int $periodId): array
    {
        if ($this->periods->findById($supplierId, $periodId) === null) {
            throw new ClosingException('not_found', 'Účetní období #' . $periodId . ' neexistuje.', 404);
        }
        return (new FxSettlementDecisionRepository($this->db))->forPeriod($supplierId, $periodId);
    }

    /**
     * @param list<mixed> $documents [{doc_type, doc_id, account_id, currency_code}]
     * @param array{user_id?:?int, ip?:?string, user_agent?:?string} $meta
     * @return array{created:int, ids:list<int>}
     */
    public function decide(int $supplierId, int $periodId, string $decision, string $reason, array $documents, array $meta): array
    {
        if (!in_array($decision, FxSettlementDecisionRepository::DECISIONS, true)) {
            throw new ClosingException('validation_failed', 'Neznámé rozhodnutí o zůstatku dokladu.', 422);
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new ClosingException('fx_decision_reason_required', 'Uveďte odůvodnění rozhodnutí (nejvýše 500 znaků).', 422);
        }
        $wanted = $this->parseDocuments($documents);

        return (new DimensionPeriodGuard($this->db))->transaction(function () use ($supplierId, $periodId, $decision, $reason, $wanted, $meta): array {
            $period = $this->lockEditable($supplierId, $periodId);
            $asOf = (string) $period['ends_on'];
            $items = [];
            foreach ($this->closing->openFxItems($supplierId, $asOf) as $item) {
                $items[self::key($item)] ??= $item;
            }
            $repo = new FxSettlementDecisionRepository($this->db);
            $failed = [];
            $accepted = [];
            foreach ($wanted as $key => $document) {
                $item = $items[$key] ?? null;
                if ($item === null) {
                    $failed[] = $document + ['finding' => 'fx_decision_item_missing', 'reason' => 'Doklad nemá k rozvahovému dni cizoměnový řádek na uvedeném účtu.'];
                    continue;
                }
                if ($repo->effectiveFor($supplierId, $item, '9999-12-31', true) !== null) {
                    $failed[] = $document + ['finding' => 'fx_decision_exists', 'reason' => 'O dokladu už účetní rozhodla. Nejdřív rozhodnutí zrušte.'];
                    continue;
                }
                $proof = $this->closing->fxLedgerProof($supplierId, $item, $asOf);
                if ($decision === FxSettlementDecisionRepository::LEDGER && !($proof['complete'] ?? false)) {
                    $failed[] = $document + ['finding' => (string) $proof['finding'], 'reason' => FxUnprovenDocuments::findingText((string) $proof['finding'])];
                    continue;
                }
                if ($decision === FxSettlementDecisionRepository::EXCLUDE && !FxSettlementDecisionRepository::excludable($proof['document_currency'] ?? null, $proof['document_paid_at'] ?? null, $asOf)) {
                    $failed[] = $document + ['finding' => 'exclude_decision_open_document', 'reason' => FxUnprovenDocuments::findingText('exclude_decision_open_document')];
                    continue;
                }
                $accepted[] = [$item, $proof];
            }
            if ($failed !== []) {
                throw new ClosingException(
                    'fx_decision_unproven',
                    'Rozhodnutí nelze uložit u ' . count($failed) . ' dokladů. Žádné rozhodnutí se neuložilo.',
                    422,
                    ['documents' => $failed],
                );
            }
            $ids = [];
            $audit = [];
            foreach ($accepted as [$item, $proof]) {
                $snapshot = [
                    'as_of' => $asOf,
                    'doc_no' => (string) ($item['varsymbol'] ?? ''),
                    'account_code' => (string) $item['account_code'],
                    'line_foreign' => (string) $item['amount_foreign'],
                    'document_currency' => $proof['document_currency'] ?? null,
                    'document_paid_at' => $proof['document_paid_at'] ?? null,
                ] + array_intersect_key($proof, array_flip(['complete', 'finding', 'original_foreign', 'original_czk', 'settled_foreign', 'settled_czk', 'remaining_foreign', 'booked_czk', 'sources']));
                $ids[] = $repo->insert($supplierId, $periodId, (string) $period['starts_on'], $item, $decision, $reason, $snapshot, $meta['user_id'] ?? null);
                $audit[] = ['doc_type' => $item['doc_type'], 'doc_id' => (int) $item['doc_id']] + $snapshot;
            }
            $this->activity->log('accounting.fx_settlement_decided', $meta['user_id'] ?? null, 'accounting_period', $periodId,
                ['decision' => $decision, 'reason' => $reason, 'decision_ids' => $ids, 'documents' => $audit],
                $meta['ip'] ?? null, $meta['user_agent'] ?? null, $supplierId);
            return ['created' => count($ids), 'ids' => $ids];
        });
    }

    /** @param array{user_id?:?int, ip?:?string, user_agent?:?string} $meta */
    public function revoke(int $supplierId, int $periodId, int $decisionId, array $meta): void
    {
        (new DimensionPeriodGuard($this->db))->transaction(function () use ($supplierId, $periodId, $decisionId, $meta): void {
            $this->lockEditable($supplierId, $periodId);
            $repo = new FxSettlementDecisionRepository($this->db);
            $row = $repo->find($supplierId, $decisionId, true);
            if ($row === null || (int) $row['period_id'] !== $periodId) {
                throw new ClosingException('not_found', 'Rozhodnutí neexistuje.', 404);
            }
            $repo->delete($supplierId, $decisionId);
            $row['proof'] = json_decode((string) $row['proof'], true);
            $this->activity->log('accounting.fx_settlement_decision_revoked', $meta['user_id'] ?? null, 'accounting_period', $periodId,
                ['decision' => $row], $meta['ip'] ?? null, $meta['user_agent'] ?? null, $supplierId);
        });
    }

    /** @return array<string,mixed> */
    private function lockEditable(int $supplierId, int $periodId): array
    {
        $period = $this->periods->findForUpdate($periodId, $supplierId);
        if ($period === null) {
            throw new ClosingException('not_found', 'Účetní období #' . $periodId . ' neexistuje.', 404);
        }
        if (!in_array((string) $period['status'], ['open', 'closing'], true)) {
            throw new ClosingException('period_locked', 'Uzavřené období už rozhodnutí o kurzových rozdílech nemění.', 409);
        }
        $stmt = $this->db->pdo()->prepare("SELECT status FROM accounting_closing_steps WHERE supplier_id = ? AND period_id = ? AND step_key = 'fx_revaluation' FOR UPDATE");
        $stmt->execute([$supplierId, $periodId]);
        if ($stmt->fetchColumn() === 'done') {
            throw new ClosingException('fx_step_done', 'Krok Kurzové rozdíly je zaúčtovaný. Nejdřív přecenění zrušte, pak rozhodnutí změňte.', 409);
        }
        return $period;
    }

    /**
     * @param list<mixed> $documents
     * @return array<string,array{doc_type:string, doc_id:int, account_id:int, currency_code:string}>
     */
    private function parseDocuments(array $documents): array
    {
        if ($documents === [] || !array_is_list($documents) || count($documents) > self::MAX_DOCUMENTS) {
            throw new ClosingException('validation_failed', 'Vyberte 1 až ' . self::MAX_DOCUMENTS . ' dokladů.', 422);
        }
        $out = [];
        foreach ($documents as $document) {
            if (!is_array($document)) throw new ClosingException('validation_failed', 'Neplatný seznam dokladů.', 422);
            $type = $document['doc_type'] ?? null;
            $id = filter_var($document['doc_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $account = filter_var($document['account_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $currency = strtoupper(trim((string) ($document['currency_code'] ?? '')));
            if (!in_array($type, ['invoice', 'purchase_invoice'], true) || $id === false || $account === false || preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
                throw new ClosingException('validation_failed', 'Neplatný seznam dokladů.', 422);
            }
            $row = ['doc_type' => $type, 'doc_id' => $id, 'account_id' => $account, 'currency_code' => $currency];
            $out[self::key($row)] = $row;
        }
        return $out;
    }

    private static function key(array $item): string
    {
        return $item['doc_type'] . ':' . (int) $item['doc_id'] . ':' . (int) $item['account_id'] . ':' . strtoupper((string) $item['currency_code']);
    }
}
