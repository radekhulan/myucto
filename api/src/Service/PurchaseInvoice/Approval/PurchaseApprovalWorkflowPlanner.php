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

    /**
     * Null značí, že doklad používá dosavadní schvalování podle dimenzí.
     * Chyby v použité cestě se vrací s náhledem a brání spuštění kola.
     */
    public function plan(int $supplierId, int $invoiceId): ?array
    {
        $settings = $this->settings->get($supplierId);
        if (!$settings['enabled']) return null;

        $facts = $this->requirements->invoiceFacts($supplierId, $invoiceId);
        if ($facts === null) return null;

        $dimensionPaths = [];
        $kind = (string) $facts['invoice']['document_kind'];
        foreach ($facts['amounts'] as $typeId => $amounts) {
            foreach ($amounts as $valueId => $amount) {
                $amountCzk = self::amountCzk($facts, $amount);
                $rule = self::matchingRule($settings['rules'], $kind, $valueId, $amountCzk, $amount);
                if ($rule === null) continue;

                $dimension = $facts['values'][$valueId] ?? null;
                $active = $dimension !== null && $dimension['type_id'] === $typeId && $dimension['active'];
                $dimensionPaths[$valueId] = self::path($rule, $active ? $dimension['approver_user_id'] : null, $amountCzk);
                $dimensionPaths[$valueId]['dimension_name'] = $dimension['name'] ?? null;
                if (!$active) $dimensionPaths[$valueId]['errors'][] = 'inactive_dimension';
            }
        }

        $invoiceAmount = (float) $facts['invoice']['total_without_vat'];
        $invoiceCzk = self::amountCzk($facts, $invoiceAmount);
        $rule = self::matchingRule($settings['rules'], $kind, null, $invoiceCzk, $invoiceAmount);
        if ($dimensionPaths === [] && $rule === null) return null;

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
            ];
        }
        $groups = array_column($settings['groups'], 'user_ids', 'id');
        $delegates = self::activeDelegates($settings['delegations'], date('Y-m-d'));
        $fingerprints = self::fingerprints($facts);
        $paths = array_values($dimensionPaths);
        if ($rule !== null) $paths[] = self::path($rule, null, $invoiceCzk);
        $users = $this->settings->approvers($supplierId, self::referencedUsers($paths, $groups, $delegates));

        $errors = [];
        $resolvedGroups = [];
        $dimensionStages = $dimensionPaths === [] ? 0 : max(array_map(
            static fn (array $path): int => count($path['steps']), $dimensionPaths,
        ));
        foreach ($paths as $path) {
            $dimension = $path['dimension_value_id'];
            $branch = $dimension === null ? 'document' : 'dimension:' . $dimension;
            $stageOffset = $dimension === null ? $dimensionStages : 0;
            $fingerprint = $dimension === null ? $fingerprints['fingerprint'] : $fingerprints['dimension_fingerprints'][$dimension];
            foreach ($path['steps'] as $index => $step) {
                $key = $branch . ':' . $index;
                [$actors, $issues] = self::resolveStep($step, $path['owner_id'], $groups, $delegates, $users);
                array_push($issues, ...$path['errors']);
                foreach ($issues as $code) $errors[] = ['key' => $key, 'code' => $code];
                $resolvedGroups[] = [
                    'key' => $key, 'stage' => $stageOffset + $index, 'name' => $step['name'], 'mode' => $step['mode'],
                    'dimension_value_id' => $dimension, 'dimension_name' => $path['dimension_name'] ?? null,
                    'amount_czk' => $path['amount_czk'], 'fingerprint' => $fingerprint,
                    'participants' => $actors, 'rule_id' => $path['id'], 'rule_name' => $path['name'],
                ];
            }
        }
        usort($resolvedGroups, static fn (array $a, array $b): int => [$a['stage'], $a['key']] <=> [$b['stage'], $b['key']]);

        return [
            'revision' => $settings['revision'], 'groups' => $resolvedGroups, 'errors' => $errors,
            'fingerprint' => $fingerprints['fingerprint'],
        ];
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

    private static function path(array $rule, ?int $ownerId, ?float $amountCzk): array
    {
        $threshold = $rule['min_amount_czk'];
        return $rule + [
            'owner_id' => $ownerId, 'amount_czk' => $amountCzk,
            'errors' => $amountCzk === null && $threshold !== null && $threshold > 0 ? ['missing_exchange_rate'] : [],
        ];
    }

    private static function matchingRule(array $rules, string $kind, ?int $dimensionId, ?float $amountCzk, float $base): ?array
    {
        foreach ($rules as $rule) {
            if ($rule['dimension_value_id'] !== $dimensionId
                || ($rule['document_kind'] !== null && $rule['document_kind'] !== $kind)) continue;

            $threshold = $rule['min_amount_czk'];
            if ($threshold === null || ($amountCzk === null ? $base >= 0.0 : $amountCzk >= $threshold)) return $rule;
        }
        return null;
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

    private static function resolveStep(array $step, ?int $ownerId, array $groups, array $delegates, array $users): array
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
        $dimensionCommon = array_diff_key($facts['invoice'], array_flip([
            'total_without_vat', 'total_vat', 'total_with_vat', 'amount_to_pay',
        ]));
        $dimensionFingerprints = [];
        foreach ($scopes as $id => $items) {
            $dimensionFingerprints[$id] = PurchaseApprovalRequirements::fingerprint([$dimensionCommon, $items]);
        }
        return [
            'fingerprint' => PurchaseApprovalRequirements::fingerprint([$facts['invoice'], $facts['items'], $scopes]),
            'dimension_fingerprints' => $dimensionFingerprints,
        ];
    }
}
