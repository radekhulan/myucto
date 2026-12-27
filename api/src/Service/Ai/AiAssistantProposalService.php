<?php

declare(strict_types=1);

namespace MyInvoice\Service\Ai;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\AccountingSupplierSettingsRepository;
use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Repository\DocumentLinkRepository;
use MyInvoice\Repository\DocumentRepository;
use MyInvoice\Repository\DocumentViewerContext;
use MyInvoice\Service\Accounting\Dimension\DimensionException;
use MyInvoice\Service\Accounting\Dimension\DimensionRuleService;
use MyInvoice\Service\Accounting\ManualJournalEntryException;
use MyInvoice\Service\Accounting\ManualJournalEntryService;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\UnbalancedEntryException;
use MyInvoice\Service\Ai\Assistant\AssistantContext;
use PDO;
use Psr\Log\LoggerInterface;

final class AiAssistantProposalService
{
    public function __construct(
        private readonly Connection $db,
        private readonly AiAssistantHistoryService $history,
        private readonly DocumentRepository $documents,
        private readonly DocumentLinkRepository $links,
        private readonly AccountingPeriodRepository $periods,
        private readonly AccountingSupplierSettingsRepository $settings,
        private readonly ChartOfAccountsRepository $accounts,
        private readonly ManualJournalEntryService $manualEntries,
        private readonly PostingService $posting,
        private readonly DimensionRuleService $dimensionRules,
        private readonly LoggerInterface $logger,
    ) {}

    public function preview(int $supplierId, int $userId, int $messageId, string $kind, int $index, DocumentViewerContext $viewer, ?AiAssistantHistoryScope $scope = null): array
    {
        $proposal = $this->history->proposal($supplierId, $userId, $messageId, $kind, $index, false, $scope);
        $plan = $this->plan($supplierId, $messageId, $kind, $index, $viewer, $proposal, false);
        return $this->result($supplierId, $kind, $proposal, $plan);
    }

    public function apply(
        int $supplierId,
        int $userId,
        int $messageId,
        string $kind,
        int $index,
        DocumentViewerContext $viewer,
        string $revision,
        string $mode,
        bool $canLink,
        callable $write,
        ?AiAssistantHistoryScope $scope = null,
    ): array {
        $pdo = $this->db->pdo();
        [$proposal, $plan, $replayed] = TransactionFailure::retrying($pdo, function () use (
            $pdo, $supplierId, $userId, $messageId, $kind, $index, $viewer, $revision, $mode, $write, $scope
        ): array {
            $own = !$pdo->inTransaction();
            if ($own) {
                $pdo->beginTransaction();
            } else {
                $pdo->exec('SAVEPOINT ai_assistant_proposal');
            }
            try {
                $proposal = $this->history->proposal($supplierId, $userId, $messageId, $kind, $index, true, $scope);
                $plan = $this->plan($supplierId, $messageId, $kind, $index, $viewer, $proposal, true);
                $replayed = $proposal['target_id'] !== null;
                if (!$replayed) {
                    if ($plan['source_blocked']) {
                        throw new AccountingAssistantException('ai_assistant.proposal_source', 'Změnu proveďte v agendě zdrojového dokladu.', 409);
                    }
                    if (!hash_equals($plan['revision'], $revision)) {
                        throw new AccountingAssistantException('ai_assistant.proposal_stale', 'Podklady návrhu se změnily. Zkontrolujte aktuální náhled a potvrďte znovu.', 409);
                    }
                    $written = $write($proposal['proposal']);
                    $targetId = (int) ($written['id'] ?? 0);
                    if ($targetId <= 0 || !$pdo->inTransaction()) {
                        throw new \LogicException('Účetní operace nevrátila cíl v transakci návrhu AI.');
                    }
                    $proposal['target_id'] = $targetId;
                    $proposal['application'] = [
                        'revision' => $revision,
                        'documents' => $plan['documents'],
                        'mode' => $mode,
                        'dimension_warnings' => $written['dimension_warnings'] ?? [],
                    ];
                    $this->history->saveProposalApplication($messageId, $kind, $index, $targetId, $proposal['applied'], $proposal['application']);
                }
                if ($own) {
                    $pdo->commit();
                } else {
                    $pdo->exec('RELEASE SAVEPOINT ai_assistant_proposal');
                }
                return [$proposal, $plan, $replayed];
            } catch (\Throwable $e) {
                if ($own && $pdo->inTransaction()) {
                    $pdo->rollBack();
                } elseif ($pdo->inTransaction() && !TransactionFailure::aborted($e)) {
                    $pdo->exec('ROLLBACK TO SAVEPOINT ai_assistant_proposal');
                    $pdo->exec('RELEASE SAVEPOINT ai_assistant_proposal');
                }
                throw $e;
            }
        });

        $result = $this->result($supplierId, $kind, $proposal, $plan);
        if ($canLink && !$pdo->inTransaction() && $result['pending_attachment_ids'] !== []) {
            $this->attach($supplierId, $viewer, $kind, $result['target_id'], $proposal['application']['documents'] ?? [], $result['pending_attachment_ids']);
            $result = $this->result($supplierId, $kind, $proposal, $plan);
        }
        return $result + ['replayed' => $replayed];
    }

    private function plan(int $supplierId, int $messageId, string $kind, int $index, DocumentViewerContext $viewer, array $state, bool $lock): array
    {
        $proposal = $state['proposal'];
        $context = $state['context'];
        $blocked = AssistantContext::sourceBound($context);
        $dates = null;
        $effect = null;
        $postingProblem = null;
        $documents = $state['application']['documents'] ?? [];
        if ($state['target_id'] === null) {
            $ids = $state['document_ids'];
            $documents = array_replace(array_fill_keys($ids, null), $this->documents->activeVersionsForSupplier($supplierId, $ids, $viewer, $lock));
            if (isset($proposal['entry_date']) && $kind !== 'other_item') {
                $date = (string) $proposal['entry_date'];
                $period = $lock ? $this->periods->findForDateForUpdate($supplierId, $date) : $this->periods->findForDate($supplierId, $date);
                $lockedUntil = $this->settings->getLockedUntil($supplierId, $lock);
                $dates = [$period['id'] ?? null, $period['row_version'] ?? null, $period['status'] ?? null, $lockedUntil];
                if ($period !== null && $period['status'] !== 'open') {
                    $postingProblem = 'Účetní období není otevřené.';
                } elseif ($lockedUntil !== null && $date <= $lockedUntil) {
                    $postingProblem = 'Datum účetního případu je uzamčené.';
                }
                try {
                    $lines = $this->manualEntries->normalizeLines($supplierId, self::journalLines($proposal));
                    $effect = $this->posting->prepareDocumentLines($supplierId, 'manual', null, $lines, $date, $lock);
                    $rules = $this->dimensionRules->check($supplierId, 'manual', $effect, $date);
                    $accounts = $this->accounts->idToAccountMap($supplierId, $date, $lock);
                    $effect = [
                        'lines' => array_map(static fn (array $line): array => [
                            'account_code' => $accounts[$line['account_id']]['code'] ?? null,
                        ] + array_intersect_key($line, array_flip([
                            'account_id', 'side', 'amount', 'dimensions', 'dimension_splits', 'pair_no', 'line_text', 'cost_center',
                        ])), $effect),
                        'dimension_warnings' => $rules,
                    ];
                } catch (ManualJournalEntryException|PostingException|UnbalancedEntryException|DimensionException $e) {
                    $postingProblem ??= $e->getMessage();
                }
            }
        }
        $payload = [$messageId, $kind, $index, $proposal, $context, $documents, $dates, $effect, $postingProblem];
        return [
            'proposal_id' => "$messageId/$kind/$index",
            'revision' => $state['application']['revision'] ?? hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
            'target_kind' => $kind,
            'source' => is_array($context) ? $context : null,
            'source_blocked' => $blocked,
            'documents' => $documents,
            'effect' => $effect,
            'posting_problem' => $postingProblem,
        ];
    }

    public static function journalLines(array $proposal): array
    {
        return array_map(static function (array $line): array {
            $input = array_intersect_key($line, array_flip([
                'account_code', 'side', 'amount', 'cost_center', 'dimensions', 'dimension_splits', 'pair_no', 'line_text',
            ]));
            if (!isset($input['line_text']) && isset($line['note'])) {
                $input['line_text'] = $line['note'];
            }
            return $input;
        }, $proposal['lines'] ?? []);
    }

    private function result(int $supplierId, string $kind, array $proposal, array $plan): array
    {
        $pending = [];
        if ($proposal['target_id'] !== null && $plan['documents'] !== []) {
            $stmt = $this->db->pdo()->prepare('SELECT document_id FROM document_links
                WHERE supplier_id = ? AND entity_type = ? AND entity_id = ? AND document_id IN ('
                . implode(',', array_fill(0, count($plan['documents']), '?')) . ')');
            $stmt->execute([$supplierId, $kind, $proposal['target_id'], ...array_keys($plan['documents'])]);
            $pending = array_values(array_diff(array_keys($plan['documents']), array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
        }
        unset($plan['documents']);
        return $plan + [
            'target_id' => $proposal['target_id'],
            'mode' => $proposal['application']['mode'] ?? null,
            'attachment_count' => count($proposal['application']['documents'] ?? $proposal['document_ids']),
            'pending_attachment_ids' => $pending,
            'dimension_warnings' => $proposal['application']['dimension_warnings'] ?? [],
        ];
    }

    private function attach(int $supplierId, DocumentViewerContext $viewer, string $kind, int $targetId, array $versions, array $ids): void
    {
        $pdo = $this->db->pdo();
        foreach ($ids as $id) {
            try {
                $pdo->beginTransaction();
                $document = $this->documents->findActiveReferenceForUpdate($id, $supplierId, $viewer);
                if ($document !== null && $document['sha256'] === $versions[$id]
                    && $this->links->entityBelongsToSupplier($kind, $targetId, $supplierId)) {
                    $this->links->attach($supplierId, $id, $kind, $targetId);
                }
                $pdo->commit();
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $this->logger->warning('Vazba přílohy návrhu AI se nepodařila.', ['exception' => $e, 'supplier_id' => $supplierId]);
            }
        }
    }
}
