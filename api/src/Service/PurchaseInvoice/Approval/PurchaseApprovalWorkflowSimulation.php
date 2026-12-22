<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice\Approval;

final class PurchaseApprovalWorkflowSimulation
{
    public static function summarize(array $results, array $rules): array
    {
        $ruleCounts = [];
        foreach ($rules as $rule) $ruleCounts[$rule['id']] = ['id' => $rule['id'], 'matched' => 0, 'applied' => 0];
        $overlaps = [];
        $work = [];
        $fallbackCount = 0;
        $blockedCount = 0;
        foreach ($results as $result) {
            $proposed = $result['proposed'];
            if (!empty($proposed['fallback_used'])) $fallbackCount++;
            if (!empty($proposed['errors'])) $blockedCount++;
            foreach ($proposed['matches'] ?? [] as $match) {
                $selected = $match['selected_rule_id'];
                foreach ($match['matching_rule_ids'] as $id) {
                    $ruleCounts[$id]['matched']++;
                    if ($id === $selected) {
                        $ruleCounts[$id]['applied']++;
                        continue;
                    }
                    $key = "$selected:$id";
                    $overlaps[$key] ??= ['selected_rule_id' => $selected, 'shadowed_rule_id' => $id, 'count' => 0];
                    $overlaps[$key]['count']++;
                }
                foreach ($match['additional_rule_ids'] as $id) {
                    $ruleCounts[$id]['matched']++;
                    $ruleCounts[$id]['applied']++;
                }
            }
            foreach (['current', 'proposed'] as $scenario) {
                foreach (self::participants($result[$scenario], $result['legacy_required']) as $participant) {
                    $id = $participant['user_id'];
                    $work[$id] ??= ['user_id' => $id, 'name' => $participant['name'], 'current' => 0, 'proposed' => 0];
                    $work[$id][$scenario]++;
                }
            }
        }
        return [
            'rules' => array_values($ruleCounts), 'overlaps' => array_values($overlaps), 'work' => array_values($work),
            'fallback_count' => $fallbackCount, 'blocked_count' => $blockedCount,
        ];
    }

    private static function participants(?array $plan, array $legacy): iterable
    {
        if ($plan === null) {
            yield from $legacy;
            return;
        }
        if ($plan['errors'] !== []) return;
        foreach ($plan['groups'] as $group) yield from $group['participants'];
    }
}
