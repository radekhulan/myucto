<?php

declare(strict_types=1);

namespace MyInvoice\Service\Automation;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Hromadné založení bankovních pravidel z doporučení a jejich stav (nenabízet, odložit).
 *
 * Pravidla se zakládají z návrhu uloženého v cache doporučení na serveru, klient posílá
 * jen ID doporučení. Skupina roztříštěných návrhů založí buď jediné společné pravidlo,
 * nebo pravidla vybraných členů.
 */
final class AutomationRecommendationApplier
{
    public const MAX_RULES = 200;

    public function __construct(
        private readonly Connection $db,
        private readonly RuleProposalService $proposals,
        private readonly BankRuleOrigin $origins,
    ) {}

    /**
     * @param list<string> $ids
     * @param array<string,array{mode?:string,members?:list<string>,name?:string}> $groups
     * @return array{created:int,existing:int,skipped:list<array{name:string,code:string}>,rule_ids:list<int>,applied:list<string>}
     */
    public function apply(int $supplierId, int $userId, array $ids, array $groups = [], ?string $userAgent = null): array
    {
        $rules = [];
        $applied = [];
        foreach ($this->payloads($supplierId, $ids) as $id => $item) {
            if (($item['type'] ?? null) !== 'bank_rule') {
                continue;
            }
            $group = is_array($item['group'] ?? null) ? $item['group'] : null;
            if ($group === null) {
                if (is_array($item['rule_payload'] ?? null)) {
                    $rules[] = self::rule($item['rule_payload']);
                    $applied[] = $id;
                }
                continue;
            }
            $choice = $groups[$id] ?? [];
            $name = trim((string) ($choice['name'] ?? ''));
            if (($choice['mode'] ?? 'single') === 'single' && is_array($item['rule_payload'] ?? null)) {
                $rules[] = self::rule($item['rule_payload'], $name);
                $applied[] = $id;
                continue;
            }
            $selected = isset($choice['members']) ? array_flip(array_map('strval', (array) $choice['members'])) : null;
            foreach ((array) ($group['members'] ?? []) as $member) {
                if (is_array($member['rule_payload'] ?? null) && ($selected === null || isset($selected[(string) $member['id']]))) {
                    $rules[] = self::rule($member['rule_payload']);
                }
            }
            $applied[] = $id;
        }
        if ($rules === []) {
            throw new \DomainException('recommendations_not_found');
        }
        if (count($rules) > self::MAX_RULES) {
            throw new \DomainException('too_many_rules');
        }

        $before = $this->origins->maxRuleId($supplierId);
        $result = $this->proposals->apply($supplierId, $userId, $rules, false);
        $ruleIds = $this->origins->logCreatedSince($supplierId, $before, $userId > 0 ? $userId : null, 'recommendation', [], null, $userAgent);
        // Použité doporučení zmizí ze seznamu hned, nečeká se na přepočet cache.
        $marks = implode(',', array_fill(0, count($applied), '?'));
        $this->db->pdo()->prepare("DELETE FROM automation_recommendation_items WHERE supplier_id=? AND recommendation_id IN ({$marks})")
            ->execute([$supplierId, ...$applied]);
        return [
            'created' => (int) $result['created'],
            'existing' => (int) $result['existing'],
            'skipped' => $result['skipped'],
            'rule_ids' => $ruleIds,
            'applied' => $applied,
        ];
    }

    /** @param list<string> $ids */
    public function dismiss(int $supplierId, int $userId, array $ids, string $status, ?string $until): int
    {
        $found = array_keys($this->payloads($supplierId, $ids));
        if ($found === []) {
            return 0;
        }
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO automation_recommendation_dismissals (supplier_id,recommendation_id,status,snoozed_until,created_by)
             VALUES (?,?,?,?,?)
             ON DUPLICATE KEY UPDATE status=VALUES(status), snoozed_until=VALUES(snoozed_until),
                                     created_by=VALUES(created_by), created_at=CURRENT_TIMESTAMP'
        );
        foreach ($found as $id) {
            $stmt->execute([$supplierId, $id, $status, $status === 'snoozed' ? $until : null, $userId > 0 ? $userId : null]);
        }
        return count($found);
    }

    /** @param list<string> $ids */
    public function restore(int $supplierId, array $ids): int
    {
        if ($ids === []) {
            return 0;
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare("DELETE FROM automation_recommendation_dismissals WHERE supplier_id=? AND recommendation_id IN ({$marks})");
        $stmt->execute([$supplierId, ...$ids]);
        return $stmt->rowCount();
    }

    /**
     * @param list<string> $ids
     * @return array<string,array<string,mixed>>
     */
    private function payloads(int $supplierId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT recommendation_id, payload FROM automation_recommendation_items WHERE supplier_id=? AND recommendation_id IN ({$marks})"
        );
        $stmt->execute([$supplierId, ...$ids]);
        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $json) {
            $result[(string) $id] = (array) json_decode((string) $json, true, 512, JSON_THROW_ON_ERROR);
        }
        return $result;
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private static function rule(array $payload, string $name = ''): array
    {
        unset($payload['evidence'], $payload['tx_ids'], $payload['own_transfer']);
        $payload['mode'] = 'suggest';
        if ($name !== '') {
            $payload['name'] = mb_substr($name, 0, 120);
        }
        return $payload;
    }
}
