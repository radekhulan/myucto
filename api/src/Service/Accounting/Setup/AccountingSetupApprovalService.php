<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Setup;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingSetupRepository;
use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Repository\ExpenseClassificationRuleRepository;
use MyInvoice\Repository\PostingRuleRepository;
use MyInvoice\Service\Accounting\Expense\ExpenseKind;
use MyInvoice\Service\Accounting\Expense\ExpenseRuleText;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Automation\RuleProposalService;

final class AccountingSetupApprovalService
{
    public function __construct(
        private readonly Connection $db,
        private readonly AccountingSetupRepository $setup,
        private readonly ChartOfAccountsRepository $chart,
        private readonly ExpenseClassificationRuleRepository $expenseRules,
        private readonly PostingRuleRepository $postingRules,
        private readonly RuleProposalService $bankRules,
    ) {}

    /** Návrhy, které nejde schválit samostatně: jen upozorňují. */
    private const NOT_APPROVABLE = ['data_quality'];

    /**
     * Schválí vybrané návrhy. Návrh, který neprojde kontrolou, se přeskočí a vrátí
     * v `errors` s kódem důvodu; ostatní se schválí. Když neprojde žádný, vyhodí
     * {@see AccountingSetupApprovalException} se seznamem důvodů.
     *
     * @param list<int|string> $proposalIds
     * @return array<string,mixed>
     */
    public function approve(int $supplierId, int $runId, array $proposalIds, int $userId): array
    {
        $check = $this->validateSelection($supplierId, $runId, $proposalIds);
        if ($check['valid'] === [] && $check['errors'] !== []) {
            throw new AccountingSetupApprovalException($check['errors']);
        }
        return $this->approveValid($supplierId, $runId, $check['valid'], $userId) + ['errors' => $check['errors']];
    }

    /**
     * Kontrola výběru bez zápisu: které návrhy půjdou schválit a proč ostatní ne.
     * Analytiky navržené ve stejném výběru se počítají jako existující.
     *
     * @param list<int|string> $proposalIds
     * @return array{valid:list<int>,errors:list<array<string,mixed>>,proposals:list<array<string,mixed>>}
     */
    public function validateSelection(int $supplierId, int $runId, array $proposalIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $proposalIds), static fn (int $id): bool => $id > 0)));
        $byId = [];
        foreach ($this->setup->proposals($supplierId, $runId) as $proposal) {
            $byId[(int) $proposal['id']] = $proposal;
        }
        $valid = [];
        $errors = [];
        $accepted = [];
        $fail = static function (array $proposal, string $code, array $context = []) use (&$errors): void {
            $errors[] = [
                'proposal_id' => (int) $proposal['id'],
                'type' => (string) $proposal['proposal_type'],
                'title' => (string) $proposal['title'],
                'code' => $code,
            ] + $context;
        };
        $plannedAnalytics = [];
        $ordered = [];
        foreach ($ids as $id) {
            $proposal = $byId[$id] ?? null;
            if ($proposal === null) {
                $errors[] = ['proposal_id' => $id, 'type' => null, 'title' => '', 'code' => 'proposal_not_found'];
                continue;
            }
            if (($proposal['decision'] ?? 'pending') !== 'pending') {
                $fail($proposal, 'proposal_already_decided');
                continue;
            }
            if (in_array($proposal['proposal_type'], self::NOT_APPROVABLE, true)) {
                $fail($proposal, 'proposal_not_approvable');
                continue;
            }
            $ordered[] = $proposal;
        }
        usort($ordered, static fn (array $a, array $b): int =>
            [($a['proposal_type'] === 'chart_account') ? 0 : 1, (int) $a['id']] <=> [($b['proposal_type'] === 'chart_account') ? 0 : 1, (int) $b['id']]);
        foreach ($ordered as $proposal) {
            try {
                $code = $this->checkProposal($supplierId, $proposal, $plannedAnalytics);
                if ($code !== null) {
                    $fail($proposal, $code);
                    continue;
                }
            } catch (PostingException $e) {
                $fail($proposal, $e->errorCode, array_intersect_key($e->context, array_flip(['field', 'max_length', 'length'])));
                continue;
            } catch (\InvalidArgumentException|\RuntimeException $e) {
                $fail($proposal, $e->getMessage());
                continue;
            }
            $valid[] = (int) $proposal['id'];
            $accepted[] = $proposal;
        }
        sort($valid);
        return ['valid' => $valid, 'errors' => $errors, 'proposals' => $accepted];
    }

    /**
     * Souhrn před schválením: kolik pravidel vznikne, kolika dokladů se týkají
     * a které předkontace se změní (z čeho na co).
     *
     * @param list<int|string> $proposalIds
     * @return array<string,mixed>
     */
    public function preview(int $supplierId, int $runId, array $proposalIds): array
    {
        $check = $this->validateSelection($supplierId, $runId, $proposalIds);
        $counts = ['chart_account' => 0, 'expense_rule' => 0, 'posting_rule' => 0, 'bank_rule' => 0, 'asset_candidate' => 0];
        $documents = 0;
        $transactions = 0;
        $amount = 0.0;
        $postingChanges = [];
        $newAccounts = [];
        $autoRules = 0;
        foreach ($check['proposals'] as $proposal) {
            $type = (string) $proposal['proposal_type'];
            $counts[$type] = ($counts[$type] ?? 0) + 1;
            $json = (array) ($proposal['proposal_json'] ?? []);
            $evidence = (array) ($proposal['evidence_json'] ?? []);
            if ($type === 'bank_rule') {
                $transactions += (int) $proposal['occurrence_count'];
            } elseif ($type !== 'chart_account') {
                $documents += (int) $proposal['occurrence_count'];
            }
            $amount += (float) ($proposal['affected_amount'] ?? 0);
            if ($type === 'expense_rule' && self::historyBackedAuto($json)) {
                $autoRules++;
            }
            if ($type === 'posting_rule') {
                $postingChanges[] = [
                    'proposal_id' => (int) $proposal['id'],
                    'rule_key' => (string) ($json['rule_key'] ?? ''),
                    'description' => (string) ($json['description'] ?? $proposal['title']),
                    'current_debit' => $evidence['current_debit'] ?? null,
                    'current_credit' => $evidence['current_credit'] ?? null,
                    'debit' => (string) ($json['debit_account_code'] ?? ''),
                    'credit' => (string) ($json['credit_account_code'] ?? ''),
                ];
            }
            if ($type === 'chart_account' && ($json['create'] ?? true) !== false) {
                $newAccounts[] = ['account_code' => (string) ($json['account_code'] ?? ''), 'name' => (string) ($json['name'] ?? '')];
            }
        }
        return [
            'selected' => count($check['valid']),
            'counts' => $counts,
            'documents' => $documents,
            'bank_transactions' => $transactions,
            'affected_amount' => round($amount, 2),
            'auto_rules' => $autoRules,
            'posting_changes' => $postingChanges,
            'new_accounts' => $newAccounts,
            'errors' => $check['errors'],
        ];
    }

    /**
     * @param array<string,mixed> $proposal
     * @param array<string,true> $plannedAnalytics
     */
    private function checkProposal(int $supplierId, array $proposal, array &$plannedAnalytics): ?string
    {
        $json = (array) ($proposal['proposal_json'] ?? []);
        switch ($proposal['proposal_type']) {
            case 'chart_account':
                if (($json['create'] ?? true) === false) {
                    return null;
                }
                $code = trim((string) ($json['account_code'] ?? ''));
                $parentCode = trim((string) ($json['parent_account_code'] ?? ''));
                $name = trim((string) ($json['name'] ?? ''));
                if ($code === '' || $parentCode === '' || $name === '') {
                    return 'invalid_chart_account_proposal';
                }
                $parent = $this->chart->findByCode($supplierId, $parentCode);
                $existing = $this->chart->findByCode($supplierId, $code);
                if ($existing !== null) {
                    if (empty($existing['is_active']) || !empty($existing['is_synthetic'])
                        || (string) ($existing['name'] ?? '') !== $name || $parent === null
                        || (int) ($existing['parent_id'] ?? 0) !== (int) $parent['id']) {
                        return 'chart_account_changed';
                    }
                } elseif ($parent === null || empty($parent['is_active']) || empty($parent['is_synthetic'])) {
                    return 'chart_is_no_longer_flat';
                }
                $plannedAnalytics[$code] = true;
                return null;
            case 'expense_rule':
            case 'asset_candidate':
                if ($proposal['proposal_type'] === 'expense_rule') {
                    ExpenseRuleText::normalize('description_contains', $json['description_contains'] ?? null, ['proposal_id' => (int) $proposal['id']]);
                    ExpenseRuleText::normalize('vendor_name_contains', $json['vendor_name_contains'] ?? null, ['proposal_id' => (int) $proposal['id']]);
                }
                $target = trim((string) ($json['target_account_code'] ?? $json['expense_account_code'] ?? ''));
                if ($proposal['proposal_type'] === 'asset_candidate' && $target === '') {
                    return null;
                }
                return isset($plannedAnalytics[$target]) || $this->isActiveAnalytic($supplierId, $target) ? null : 'target_account_not_analytic';
            case 'posting_rule':
                $debit = trim((string) ($json['debit_account_code'] ?? ''));
                $credit = trim((string) ($json['credit_account_code'] ?? ''));
                if (trim((string) ($json['rule_key'] ?? '')) === '') {
                    return 'invalid_posting_rule_proposal';
                }
                $expenseRuleKeys = array_map(static fn (ExpenseKind $kind): string => $kind->ruleKey(), ExpenseKind::cases());
                if (in_array((string) $json['rule_key'], $expenseRuleKeys, true)) {
                    if (!isset($plannedAnalytics[$debit]) && !$this->isActiveAnalytic($supplierId, $debit)) {
                        return 'target_account_not_analytic';
                    }
                } elseif (!isset($plannedAnalytics[$debit]) && !$this->isActiveAccount($supplierId, $debit)) {
                    return 'target_account_not_postable';
                }
                return isset($plannedAnalytics[$credit]) || $this->isActiveAccount($supplierId, $credit) ? null : 'target_account_not_postable';
            case 'bank_rule':
                $this->bankRules->validate($supplierId, $json);
                return null;
        }
        return 'proposal_not_approvable';
    }

    /**
     * @param list<int> $proposalIds
     * @return array<string,mixed>
     */
    private function approveValid(int $supplierId, int $runId, array $proposalIds, int $userId): array
    {
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $bundle = $this->setup->approve(
                $supplierId,
                $runId,
                $proposalIds,
                $userId,
                $this->expenseRules->activeFor($supplierId),
            );
            $chartCreated = 0;
            $chartPayloads = [];
            foreach ($bundle['payload'] as $item) {
                if (($item['type'] ?? '') !== 'chart_account') {
                    continue;
                }
                $proposal = (array) ($item['proposal'] ?? []);
                if (($proposal['create'] ?? true) === false) {
                    continue;
                }
                $code = trim((string) ($proposal['account_code'] ?? ''));
                $parentCode = trim((string) ($proposal['parent_account_code'] ?? ''));
                $name = trim((string) ($proposal['name'] ?? ''));
                if ($code === '' || $parentCode === '' || $name === '') {
                    throw new \RuntimeException('invalid_chart_account_proposal');
                }
                $existing = $this->chart->findByCode($supplierId, $code);
                if ($existing !== null) {
                    $parent = $this->chart->findByCode($supplierId, $parentCode);
                    if (empty($existing['is_active']) || !empty($existing['is_synthetic'])
                        || (string) ($existing['name'] ?? '') !== $name || $parent === null
                        || (int) ($existing['parent_id'] ?? 0) !== (int) $parent['id']) {
                        throw new \RuntimeException('chart_account_changed');
                    }
                    continue;
                }
                $parent = $this->chart->findByCode($supplierId, $parentCode);
                if ($parent === null || empty($parent['is_active']) || empty($parent['is_synthetic'])) {
                    throw new \RuntimeException('chart_is_no_longer_flat');
                }
                $chartPayloads[] = [$proposal, $parent, $code, $name];
            }
            foreach ($chartPayloads as [$proposal, $parent, $code, $name]) {
                $this->chart->insert($supplierId, [
                    'account_code' => $code,
                    'name' => mb_substr($name, 0, 160),
                    'account_type' => (string) $parent['account_type'],
                    'normal_side' => $parent['normal_side'],
                    'is_synthetic' => false,
                    'parent_id' => (int) $parent['id'],
                    'is_active' => true,
                ]);
                $chartCreated++;
            }

            $expenseCreated = 0;
            $postingCreated = 0;
            $bankPayloads = [];
            foreach ($bundle['payload'] as $item) {
                $proposal = (array) ($item['proposal'] ?? []);
                if (($item['type'] ?? '') === 'expense_rule') {
                    if (($item['source'] ?? null) === 'existing') {
                        continue;
                    }
                    $this->requireActiveAnalyticAccount($supplierId, $proposal['target_account_code'] ?? null);
                    $proposal['name'] = mb_substr((string) ($proposal['name'] ?? 'Pravidlo'), 0, 120);
                    $proposal['application_mode'] = self::historyBackedAuto($proposal) ? 'auto' : 'suggest';
                    $proposal['is_active'] = true;
                    if (!$this->hasEquivalentExpenseRule($supplierId, $proposal)) {
                        $this->expenseRules->insert($supplierId, $proposal, $userId);
                        $expenseCreated++;
                    }
                } elseif (($item['type'] ?? '') === 'posting_rule') {
                    $debit = trim((string) ($proposal['debit_account_code'] ?? ''));
                    $credit = trim((string) ($proposal['credit_account_code'] ?? ''));
                    $ruleKey = trim((string) ($proposal['rule_key'] ?? ''));
                    if ($ruleKey === '') {
                        throw new \RuntimeException('invalid_posting_rule_proposal');
                    }
                    if (in_array($ruleKey, array_map(
                        static fn (ExpenseKind $kind): string => $kind->ruleKey(),
                        ExpenseKind::cases(),
                    ), true)) {
                        $this->requireActiveAnalyticAccount($supplierId, $debit);
                    } else {
                        $this->requireActiveAccount($supplierId, $debit);
                    }
                    $this->requireActiveAccount($supplierId, $credit);
                    $this->postingRules->upsertOverride(
                        $supplierId,
                        $ruleKey,
                        $debit,
                        $credit,
                        mb_substr((string) ($proposal['description'] ?? $ruleKey), 0, 255),
                    );
                    $postingCreated++;
                } elseif (($item['type'] ?? '') === 'bank_rule') {
                    $proposal['mode'] = 'suggest';
                    $bankPayloads[] = $proposal;
                }
            }
            $bank = $bankPayloads === []
                ? ['created' => 0, 'skipped' => [], 'backfilled' => 0, 'locked_skipped' => 0]
                : $this->bankRules->apply($supplierId, $userId, $bankPayloads, false, true);
            if ($ownTx) {
                $pdo->commit();
            }
            return $bundle + [
                'expense_rules_created' => $expenseCreated,
                'chart_accounts_created' => $chartCreated,
                'posting_rules_created' => $postingCreated,
                'bank_rules_created' => (int) ($bank['created'] ?? 0),
                'bank_rules_skipped' => (array) ($bank['skipped'] ?? []),
            ];
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Katalog a AI hádají, proto jejich pravidla jen navrhují. Pravidlo, které analýza
     * odvodila ze zaúčtované historie s drtivou shodou, smí účtovat samo: to, co dělá,
     * firma dělala roky.
     *
     * @param array<string,mixed> $proposal
     */
    public static function historyBackedAuto(array $proposal): bool
    {
        return ($proposal['learned_from'] ?? null) === 'history'
            && ($proposal['application_mode'] ?? null) === 'auto';
    }

    private function isActiveAccount(int $supplierId, string $code): bool
    {
        $account = $code === '' ? null : $this->chart->findByCode($supplierId, $code);
        return $account !== null && !empty($account['is_active']);
    }

    private function isActiveAnalytic(int $supplierId, string $code): bool
    {
        $account = $code === '' ? null : $this->chart->findByCode($supplierId, $code);
        return $account !== null && !empty($account['is_active']) && empty($account['is_synthetic']);
    }

    private function requireActiveAccount(int $supplierId, mixed $accountCode): void
    {
        $code = trim((string) $accountCode);
        if ($code === '') {
            throw new \RuntimeException('target_account_not_postable');
        }
        $account = $this->chart->findByCode($supplierId, $code);
        if ($account === null || empty($account['is_active'])) {
            throw new \RuntimeException('target_account_not_postable');
        }
    }

    private function requireActiveAnalyticAccount(int $supplierId, mixed $accountCode): void
    {
        $code = trim((string) $accountCode);
        $account = $code === '' ? null : $this->chart->findByCode($supplierId, $code);
        if ($account === null || empty($account['is_active']) || !empty($account['is_synthetic'])) {
            throw new \RuntimeException('target_account_not_analytic');
        }
    }

    /** @param array<string,mixed> $proposal */
    private function hasEquivalentExpenseRule(int $supplierId, array $proposal): bool
    {
        foreach ($this->expenseRules->activeFor($supplierId) as $existing) {
            if (AccountingRuleEquivalence::expense($existing, $proposal)) {
                return true;
            }
        }
        return false;
    }
}
