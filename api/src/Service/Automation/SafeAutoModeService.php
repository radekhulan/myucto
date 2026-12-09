<?php

declare(strict_types=1);

namespace MyInvoice\Service\Automation;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\BankPostingRuleRepository;
use MyInvoice\Service\Accounting\AutoPostingPolicyService;
use MyInvoice\Service\Accounting\Learning\RulePromotionService;
use MyInvoice\Service\Accounting\OperationType;
use PDO;

/**
 * Automatický režim pro bezpečné kategorie (bankovní poplatky, převody mezi vlastními
 * účty): návrhové pravidlo s bezchybnou historií jde přepnout jedním klikem, pokud
 * politika automatického zaúčtování firmy pro danou kategorii automatiku povoluje.
 * Kde ji nepovoluje, se nic nemění a uživatel dostane odkaz na nastavení politiky.
 */
final class SafeAutoModeService
{
    public const MIN_HITS = 3;
    private const CATEGORIES = [OperationType::BANK_FEE, OperationType::BANK_TRANSFER_OWN];

    public function __construct(
        private readonly Connection $db,
        private readonly BankPostingRuleRepository $rules,
        private readonly AutoPostingPolicyService $policy,
        private readonly RulePromotionService $promotion,
    ) {}

    /** @return list<array{rule_id:int,name:string,category:string,debit_account_code:string,credit_account_code:string,hit_count:int,last_hit_at:?string,policy_level:string,can_enable:bool}> */
    public function candidates(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT r.id, r.name, r.direction, r.operation_type, r.debit_account_code, r.credit_account_code,
                    r.hit_count, r.last_hit_at
               FROM bank_posting_rules r
              WHERE r.supplier_id=? AND r.is_active=1 AND r.mode='suggest'
                AND r.hit_count >= ? AND r.rejected_streak=0
                AND NOT EXISTS (SELECT 1 FROM accounting_corrections ac
                                 WHERE ac.supplier_id=r.supplier_id AND ac.rule_id=r.id
                                   AND ac.event_type IN ('approve_override','reject'))
              ORDER BY r.hit_count DESC, r.id"
        );
        $stmt->execute([$supplierId, self::MIN_HITS]);
        $levels = [];
        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $rule) {
            $category = self::category($rule);
            if ($category === null) {
                continue;
            }
            $levels[$category] ??= $this->policy->levelFor($supplierId, $category);
            $result[] = [
                'rule_id' => (int) $rule['id'],
                'name' => (string) $rule['name'],
                'category' => $category,
                'debit_account_code' => (string) $rule['debit_account_code'],
                'credit_account_code' => (string) $rule['credit_account_code'],
                'hit_count' => (int) $rule['hit_count'],
                'last_hit_at' => $rule['last_hit_at'] === null ? null : (string) $rule['last_hit_at'],
                'policy_level' => $levels[$category],
                'can_enable' => $levels[$category] === 'auto',
            ];
        }
        return $result;
    }

    /** @return array{rule_id:int,category:string} */
    public function enable(int $supplierId, int $ruleId, ?int $userId): array
    {
        $candidate = null;
        foreach ($this->candidates($supplierId) as $item) {
            if ($item['rule_id'] === $ruleId) {
                $candidate = $item;
                break;
            }
        }
        if ($candidate === null) {
            throw new \DomainException('not_safe_candidate');
        }
        if (!$candidate['can_enable']) {
            throw new \DomainException('policy_not_auto');
        }
        $rule = $this->rules->find($supplierId, $ruleId);
        // Kategorie rozhoduje o úrovni politiky; pravidlo bez typu operace by šlo pod vlastní pravidla.
        if ((string) ($rule['operation_type'] ?? '') !== $candidate['category']) {
            $this->rules->update($supplierId, $ruleId, ['operation_type' => $candidate['category']]);
        }
        $this->promotion->promote($supplierId, $ruleId, $userId);
        return ['rule_id' => $ruleId, 'category' => $candidate['category']];
    }

    /** @param array<string,mixed> $rule */
    private static function category(array $rule): ?string
    {
        $type = (string) ($rule['operation_type'] ?? '');
        if (in_array($type, self::CATEGORIES, true)) {
            return $type;
        }
        if ($type !== '' && $type !== OperationType::BANK_RULE_CUSTOM) {
            return null;
        }
        $debit = (string) $rule['debit_account_code'];
        $credit = (string) $rule['credit_account_code'];
        if ($rule['direction'] === 'outgoing' && str_starts_with($debit, '568') && str_starts_with($credit, '221')) {
            return OperationType::BANK_FEE;
        }
        if ((str_starts_with($debit, '261') && str_starts_with($credit, '221'))
            || (str_starts_with($debit, '221') && str_starts_with($credit, '261'))) {
            return OperationType::BANK_TRANSFER_OWN;
        }
        return null;
    }
}
