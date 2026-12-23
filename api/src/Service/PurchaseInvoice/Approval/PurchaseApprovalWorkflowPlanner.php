<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice\Approval;

use MyInvoice\Repository\PurchaseApprovalWorkflowSettingsRepository;

final class PurchaseApprovalWorkflowPlanner
{
    public function __construct(
        private readonly PurchaseApprovalWorkflowSettingsRepository $settings,
        private readonly PurchaseApprovalRequirements $requirements,
    ) {}

    public function enabled(int $supplierId): bool
    {
        return $this->settings->enabled($supplierId);
    }

    public function options(int $supplierId): array
    {
        return $this->settings->options($supplierId);
    }

    /**
     * Null značí, že doklad používá dosavadní schvalování podle dimenzí.
     * Chyby v použité cestě se vrací s náhledem a brání spuštění kola.
     */
    public function plan(int $supplierId, int $invoiceId, ?int $submittedBy = null): ?array
    {
        $settings = $this->settings->get($supplierId);
        if (!$settings['enabled'] && empty($settings['managed'])) return null;

        $facts = $this->requirements->invoiceFacts($supplierId, $invoiceId);
        return $facts === null ? null : $this->compile($supplierId, $settings, $facts, $submittedBy);
    }

    public function compare(int $supplierId, array $current, array $proposed, ?int $invoiceId, ?array $model = null): ?array
    {
        $facts = $invoiceId === null ? $model : $this->requirements->invoiceFacts($supplierId, $invoiceId);
        if ($facts === null) return null;
        $legacy = $this->requirements->legacyRequirements($this->requirements->approvalTypes($supplierId), $facts);

        return [
            'invoice_id' => $invoiceId,
            'current' => $this->compile($supplierId, $current, $facts),
            'proposed' => $this->compile($supplierId, $proposed, $facts),
            'legacy_required' => array_map(static fn (array $requirement): array => [
                'dimension_value_id' => $requirement['value_id'], 'dimension_name' => $requirement['value_name'],
                'user_id' => $requirement['approver_user_id'], 'name' => $requirement['approver_name'],
                'amount_czk' => $facts['rate_known'] ? $requirement['amount_czk'] : null,
            ], $legacy),
        ];
    }

    public function planProcurement(
        int $supplierId,
        array $facts,
        int $submittedBy,
        array $excludedUsers,
        array $scopeRequesters,
        bool $lock = false,
    ): ?array {
        $settings = $this->settings->get($supplierId, $lock);
        $plan = $this->compile($supplierId, $settings, $facts, $submittedBy, [
            'excluded_users' => $excludedUsers, 'scope_requesters' => $scopeRequesters,
        ]);
        if ($plan === null) return null;
        $used = array_fill_keys(array_filter(array_column($plan['groups'], 'rule_id')), true);
        $plan['applied_rules'] = array_values(array_filter($settings['rules'], static fn (array $rule): bool => isset($used[$rule['id']])));
        if ($plan['fallback_used']) $plan['fallback_steps'] = $settings['fallback_steps'];
        return $plan;
    }

    private function compile(
        int $supplierId,
        array $settings,
        array $facts,
        ?int $submittedBy = null,
        ?array $procurement = null,
    ): ?array {
        $options = PurchaseApprovalWorkflowConfiguration::options($settings);
        $managed = $options['managed'];
        if (!$settings['enabled'] && !$managed) return null;

        $dimensionPaths = [];
        $additionalPaths = [];
        $matches = [];
        $kind = (string) $facts['invoice']['document_kind'];
        $vendorId = (int) ($facts['invoice']['vendor_id'] ?? 0) ?: null;
        $absoluteCredit = $managed && $kind === 'credit_note' && ($settings['credit_note_amount'] ?? null) === 'absolute';
        $rules = $settings['rules'];
        foreach ($facts['amounts'] as $typeId => $amounts) {
            foreach ($amounts as $valueId => $amount) {
                $amountCzk = self::amountCzk($facts, $amount);
                [$rule, $extras, $match] = self::matchingRules($rules, $kind, $valueId, $typeId, $vendorId, $amountCzk, $amount, $managed, $absoluteCredit);
                if ($match !== null) $matches[] = $match;
                $dimension = $facts['values'][$valueId] ?? null;
                $active = $dimension !== null && $dimension['type_id'] === $typeId && $dimension['active'];
                foreach ($extras as $extra) $additionalPaths[] = self::dimensionPath($extra, $valueId, $dimension, $active, $amountCzk);
                if ($rule !== null) $dimensionPaths[$valueId] = self::dimensionPath($rule, $valueId, $dimension, $active, $amountCzk);
            }
        }

        $invoiceAmount = (float) $facts['invoice']['total_without_vat'];
        $invoiceCzk = self::amountCzk($facts, $invoiceAmount);
        [$rule, $extras, $match] = self::matchingRules($rules, $kind, null, null, $vendorId, $invoiceCzk, $invoiceAmount, $managed, $absoluteCredit);
        if ($match !== null) $matches[] = $match;
        foreach ($extras as $extra) $additionalPaths[] = self::path($extra, null, $invoiceCzk);
        $fallbackUsed = $managed && $dimensionPaths === [] && $rule === null;
        if (!$managed && $dimensionPaths === [] && $rule === null) return null;

        $types = $this->requirements->approvalTypes($supplierId);
        foreach ($this->requirements->legacyRequirements($types, $facts) as $legacy) {
            $id = $legacy['value_id'];
            if (isset($dimensionPaths[$id])) continue;
            $dimensionPaths[$id] = [
                'id' => null, 'name' => $legacy['value_name'], 'dimension_value_id' => $id,
                'dimension_name' => $legacy['value_name'],
                'amount_czk' => $facts['rate_known'] ? $legacy['amount_czk'] : null,
                'owner_id' => $legacy['approver_user_id'], 'errors' => [],
                'steps' => [[
                    'name' => $legacy['value_name'], 'mode' => 'all',
                    'approvers' => [['kind' => 'dimension_owner']],
                ]],
            ] + ($procurement === null ? [] : ['min_amount_czk' => $types[$legacy['type_id']]['threshold']]);
        }
        $groups = array_column($settings['groups'], 'user_ids', 'id');
        $delegates = self::activeDelegates($settings['delegations'], date('Y-m-d'));
        $fingerprints = self::fingerprints($facts);
        $paths = array_values($dimensionPaths);
        if ($rule !== null) $paths[] = self::path($rule, null, $invoiceCzk);
        if ($fallbackUsed) $paths[] = [
            'id' => null, 'name' => 'Výchozí cesta', 'dimension_value_id' => null, 'fallback' => true,
            'owner_id' => null, 'amount_czk' => $invoiceCzk, 'errors' => [],
            'steps' => $settings['fallback_steps'] ?? [],
        ];
        $paths = [...$paths, ...$additionalPaths];
        $users = $this->settings->approvers($supplierId, self::referencedUsers($paths, $groups, $delegates));

        $errors = [];
        $resolvedGroups = [];
        $submitter = $submittedBy ?? ((int) ($facts['invoice']['created_by'] ?? 0) ?: null);
        $excluded = $procurement['excluded_users'] ?? ($options['exclude_self'] && $submitter !== null ? [$submitter] : []);
        $dimensionStages = $dimensionPaths === [] ? 0 : max(array_map(
            static fn (array $path): int => count($path['steps']), $dimensionPaths,
        ));
        $nextStage = $dimensionStages;
        foreach ($paths as $path) {
            $dimension = $path['dimension_value_id'];
            $branch = $dimension === null ? 'document' : 'dimension:' . $dimension;
            $stageOffset = $dimension === null ? $dimensionStages : 0;
            if (!empty($path['fallback'])) $branch = 'fallback';
            if (!empty($path['additional'])) {
                $branch .= ':additional:' . $path['id'];
                $stageOffset = $nextStage;
            }
            $nextStage = max($nextStage, $stageOffset + count($path['steps']));
            $fingerprint = $dimension === null ? $fingerprints['fingerprint'] : $fingerprints['dimension_fingerprints'][$dimension];
            foreach ($path['steps'] as $index => $step) {
                $key = $branch . ':' . $index;
                $requesters = $procurement['scope_requesters'][$dimension ?? 0] ?? [];
                [$actors, $issues] = self::resolveStep($step, $path['owner_id'], $groups, $delegates, $users, [...$excluded, ...$requesters]);
                array_push($issues, ...$path['errors']);
                foreach ($issues as $code) $errors[] = ['key' => $key, 'code' => $code];
                $resolvedGroups[] = [
                    'key' => $key, 'stage' => $stageOffset + $index, 'name' => $step['name'], 'mode' => $step['mode'],
                    'dimension_value_id' => $dimension, 'dimension_name' => $path['dimension_name'] ?? null,
                    'amount_czk' => $path['amount_czk'], 'fingerprint' => $fingerprint,
                    'participants' => $actors, 'rule_id' => $path['id'], 'rule_name' => $path['name'],
                ];
                if ($procurement !== null) {
                    $resolvedGroups[array_key_last($resolvedGroups)]['rule_fingerprint'] =
                        PurchaseApprovalRequirements::fingerprint([
                            array_diff_key($path, array_flip(['owner_id', 'amount_czk', 'errors', 'dimension_name', 'steps'])), $step,
                        ]);
                    $resolvedGroups[array_key_last($resolvedGroups)]['threshold_czk'] = $path['min_amount_czk'] ?? null;
                }
            }
        }
        if ($fallbackUsed && empty($settings['fallback_steps'])) $errors[] = ['key' => 'fallback', 'code' => 'workflow_no_matching_rule'];
        usort($resolvedGroups, static fn (array $a, array $b): int => [$a['stage'], $a['key']] <=> [$b['stage'], $b['key']]);

        return [
            'revision' => $settings['revision'], 'groups' => $resolvedGroups, 'errors' => $errors,
            'fingerprint' => $fingerprints['fingerprint'],
            'matches' => $matches, 'fallback_used' => $fallbackUsed, 'submitted_by' => $submitter,
            'amount_czk' => $invoiceCzk, 'currency' => $facts['invoice']['currency'],
            'rate' => $facts['rate_known'] ? $facts['rate'] : null,
            'credit_note_amount' => $absoluteCredit ? 'absolute' : 'signed',
            'parent_purchase_invoice_id' => isset($facts['invoice']['parent_purchase_invoice_id']) ? (int) $facts['invoice']['parent_purchase_invoice_id'] : null,
        ] + $options;
    }

    /** @return ?array{fingerprint:string,dimension_fingerprints:array<int,string>} */
    public function snapshotFacts(int $supplierId, int $invoiceId): ?array
    {
        $facts = $this->requirements->invoiceFacts($supplierId, $invoiceId);
        return $facts === null ? null : self::fingerprints($facts);
    }

    public function canApprove(int $supplierId, int $userId): bool
    {
        return isset($this->settings->approvers($supplierId, [$userId])[$userId]);
    }

    /** @param list<int> $userIds @return list<int> */
    public function eligibleApproverIds(int $supplierId, array $userIds): array
    {
        return array_keys($this->settings->approvers($supplierId, array_values(array_unique($userIds))));
    }

    public function nearDocumentThreshold(array $settings, string $kind, int $vendorId, float $baseCzk): ?array
    {
        $rules = $settings['rules'];
        [, , $current] = self::matchingRules($rules, $kind, null, null, $vendorId, $baseCzk, $baseCzk, true, false);
        $selected = $current['selected_rule_id'] ?? null;
        $additional = $current['additional_rule_ids'] ?? [];
        $thresholds = [];
        foreach ($rules as $rule) {
            $amount = $rule['min_amount_czk'];
            if ($amount !== null && $amount > $baseCzk && $baseCzk >= round($amount * 0.9, 2)) {
                $thresholds[(string) $amount] = (float) $amount;
            }
        }
        sort($thresholds, SORT_NUMERIC);
        foreach ($thresholds as $threshold) {
            [$next, $extras] = self::matchingRules($rules, $kind, null, null, $vendorId, $threshold, $threshold, true, false);
            foreach ([...($next !== null && $next['id'] !== $selected ? [$next] : []), ...$extras] as $rule) {
                if (!in_array($rule['id'], $additional, true) && (float) $rule['min_amount_czk'] === $threshold) {
                    return ['id' => $rule['id'], 'name' => $rule['name'], 'amount_czk' => $threshold];
                }
            }
        }
        return null;
    }

    private static function path(array $rule, ?int $ownerId, ?float $amountCzk): array
    {
        $threshold = $rule['min_amount_czk'];
        return $rule + [
            'owner_id' => $ownerId, 'amount_czk' => $amountCzk,
            'errors' => $amountCzk === null && $threshold !== null && $threshold > 0 ? ['missing_exchange_rate'] : [],
        ];
    }

    private static function dimensionPath(array $rule, int $id, ?array $dimension, bool $active, ?float $amountCzk): array
    {
        $rule['dimension_value_id'] = $id;
        $path = self::path($rule, $active ? $dimension['approver_user_id'] : null, $amountCzk);
        $path['dimension_name'] = $dimension['name'] ?? null;
        if (!$active) $path['errors'][] = 'inactive_dimension';
        return $path;
    }

    private static function matchingRules(
        array $rules, string $kind, ?int $dimensionId, ?int $typeId, ?int $vendorId,
        ?float $amountCzk, float $base, bool $managed, bool $absoluteCredit,
    ): array
    {
        $matching = [];
        $additional = [];
        foreach ($rules as $rule) {
            $ruleType = $rule['dimension_type_id'] ?? null;
            $ruleVendor = $rule['vendor_id'] ?? null;
            $isAdditional = $rule['additional'] ?? false;
            if (!$managed && ($ruleType !== null || $ruleVendor !== null || $isAdditional)) continue;
            if ($ruleType !== null ? $ruleType !== $typeId : $rule['dimension_value_id'] !== $dimensionId) continue;
            if ($ruleVendor !== null && $ruleVendor !== $vendorId) continue;
            if ($rule['document_kind'] !== null && $rule['document_kind'] !== $kind) continue;

            $threshold = $rule['min_amount_czk'];
            $comparedBase = $absoluteCredit ? abs($base) : $base;
            $comparedCzk = $absoluteCredit && $amountCzk !== null ? abs($amountCzk) : $amountCzk;
            if ($threshold !== null && ($comparedCzk === null ? $comparedBase < 0 : $comparedCzk < $threshold)) continue;
            if ($isAdditional) $additional[] = $rule;
            else $matching[] = $rule;
        }

        $selected = $matching[0] ?? null;
        return [$selected, $additional, $selected === null && $additional === [] ? null : [
            'dimension_value_id' => $dimensionId, 'selected_rule_id' => $selected['id'] ?? null,
            'matching_rule_ids' => array_column($matching, 'id'), 'additional_rule_ids' => array_column($additional, 'id'),
        ]];
    }

    private static function amountCzk(array $facts, float $base): ?float
    {
        if ($base === 0.0) return 0.0;
        return $facts['rate_known'] ? round($base * $facts['rate'], 2) : null;
    }

    /** @return array<int,array{user_id:int,valid_until:string}> */
    private static function activeDelegates(array $delegations, string $today): array
    {
        $active = [];
        foreach ($delegations as $delegation) {
            if ($delegation['from'] <= $today && $delegation['to'] >= $today) {
                $active[$delegation['user_id']] = [
                    'user_id' => $delegation['delegate_user_id'], 'valid_until' => $delegation['to'],
                ];
            }
        }
        return $active;
    }

    /** @return list<int> */
    private static function referencedUsers(array $paths, array $groups, array $delegates): array
    {
        $users = [];
        foreach ($paths as $path) {
            foreach ($path['steps'] as $step) {
                foreach ($step['approvers'] as $approver) {
                    foreach (self::principals($approver, $path['owner_id'], $groups) as $principal) {
                        $users[$principal] = $principal;
                        if (isset($delegates[$principal])) {
                            $delegateId = $delegates[$principal]['user_id'];
                            $users[$delegateId] = $delegateId;
                        }
                    }
                }
            }
        }
        return array_values($users);
    }

    /** @return list<int> */
    private static function principals(array $approver, ?int $ownerId, array $groups): array
    {
        return match ($approver['kind']) {
            'user' => [(int) $approver['id']],
            'group' => $groups[$approver['id']] ?? [],
            'dimension_owner' => $ownerId === null ? [] : [$ownerId],
        };
    }

    private static function resolveStep(array $step, ?int $ownerId, array $groups, array $delegates, array $users, array $excludedUsers): array
    {
        $issues = [];
        $principals = [];
        foreach ($step['approvers'] as $approver) {
            $members = self::principals($approver, $ownerId, $groups);
            if ($members === []) {
                $issues[] = $approver['kind'] === 'dimension_owner' ? 'missing_dimension_owner' : 'missing_group';
            }
            foreach ($members as $id) $principals[$id] = $id;
        }

        $actors = [];
        foreach ($principals as $principal) {
            $userId = $delegates[$principal]['user_id'] ?? $principal;
            $validUntil = $delegates[$principal]['valid_until'] ?? null;
            if (in_array($principal, $excludedUsers, true) || in_array($userId, $excludedUsers, true)) {
                $issues[] = 'self_approval_excluded';
                continue;
            }
            if (!isset($users[$principal], $users[$userId])) {
                $issues[] = 'missing_approver';
                continue;
            }
            if (!isset($actors[$userId])) {
                $actors[$userId] = [
                    'user_id' => $userId, 'principal_user_ids' => [], 'name' => $users[$userId]['name'],
                    'valid_until' => $validUntil,
                ];
            } else {
                $previous = $actors[$userId]['valid_until'];
                $actors[$userId]['valid_until'] = $previous === null || $validUntil === null ? null : max($previous, $validUntil);
            }
            $actors[$userId]['principal_user_ids'][] = $principal;
            if ($step['mode'] === 'all' && count($actors[$userId]['principal_user_ids']) > 1) {
                $issues[] = 'overlapping_delegates';
            }
        }
        if ($actors === [] && $issues === []) $issues[] = 'empty_step';
        if ($step['mode'] === 'any' && $actors !== []) $issues = [];
        return [array_values($actors), array_values(array_unique($issues))];
    }

    /** @return array{fingerprint:string,dimension_fingerprints:array<int,string>} */
    private static function fingerprints(array $facts): array
    {
        $scopes = $facts['scopes'];
        ksort($scopes, SORT_NUMERIC);
        $invoice = array_diff_key($facts['invoice'], array_flip(['created_by', 'parent_purchase_invoice_id']));
        $dimensionCommon = array_diff_key($invoice, array_flip([
            'total_without_vat', 'total_vat', 'total_with_vat', 'amount_to_pay',
        ]));
        $dimensionFingerprints = [];
        foreach ($scopes as $id => $items) {
            $dimensionFingerprints[$id] = PurchaseApprovalRequirements::fingerprint([$dimensionCommon, $items]);
        }
        return [
            'fingerprint' => PurchaseApprovalRequirements::fingerprint([$invoice, $facts['items'], $scopes]),
            'dimension_fingerprints' => $dimensionFingerprints,
        ];
    }
}
