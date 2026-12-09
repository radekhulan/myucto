<?php

declare(strict_types=1);

namespace MyInvoice\Service\Automation;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\ActivityLogger;
use PDO;

/**
 * Původ bankovního pravidla (průvodce, doporučení, pohyb, učení, asistent, ruční, převod)
 * zapsaný v auditním logu při založení a čtený do přehledu pravidel.
 */
final class BankRuleOrigin
{
    public const ORIGINS = ['wizard', 'recommendation', 'transaction', 'learning', 'assistant', 'manual', 'migration'];
    /** Původ, který smí poslat klient při ručním založení pravidla. */
    public const CLIENT_ORIGINS = ['recommendation', 'wizard', 'assistant', 'manual'];

    public function __construct(
        private readonly Connection $db,
        private readonly ActivityLogger $activity,
    ) {}

    public static function clientOrigin(mixed $value): ?string
    {
        return is_string($value) && in_array($value, self::CLIENT_ORIGINS, true) ? $value : null;
    }

    public function maxRuleId(int $supplierId): int
    {
        $stmt = $this->db->pdo()->prepare('SELECT COALESCE(MAX(id),0) FROM bank_posting_rules WHERE supplier_id=?');
        $stmt->execute([$supplierId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Zapíše původ pravidlům, která uživatel založil po `$afterId` (hromadné založení
     * přes službu, která ID nevrací).
     *
     * @param array<string,mixed> $extra
     * @return list<int> ID založených pravidel
     */
    public function logCreatedSince(int $supplierId, int $afterId, ?int $userId, string $origin, array $extra = [], ?string $ip = null, ?string $userAgent = null): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id,name FROM bank_posting_rules WHERE supplier_id=? AND id>? AND created_by <=> ? ORDER BY id'
        );
        $stmt->execute([$supplierId, $afterId, $userId]);
        $ids = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $ids[] = (int) $row['id'];
            $this->activity->log('bank_rule.created', $userId, 'bank_posting_rule', (int) $row['id'],
                ['name' => (string) $row['name'], 'origin' => $origin] + $extra, $ip, $userAgent, $supplierId);
        }
        return $ids;
    }

    /**
     * @param list<int> $ruleIds
     * @return array<int,string> původ podle ID pravidla; pravidla bez záznamu chybí
     */
    public function forRules(int $supplierId, array $ruleIds): array
    {
        $ruleIds = array_values(array_unique(array_filter(array_map('intval', $ruleIds), static fn (int $id): bool => $id > 0)));
        if ($ruleIds === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ruleIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT entity_id, action, payload FROM activity_log
              WHERE supplier_id=? AND action IN ('bank_rule.created','bank_rule.mined')
                AND entity_type='bank_posting_rule' AND entity_id IN ({$marks})
              ORDER BY id"
        );
        $stmt->execute([$supplierId, ...$ruleIds]);
        $origins = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['entity_id'];
            if (isset($origins[$id])) {
                continue;
            }
            $payload = json_decode((string) ($row['payload'] ?? ''), true);
            $payload = is_array($payload) ? $payload : [];
            $origins[$id] = self::fromLog((string) $row['action'], $payload);
        }
        return $origins;
    }

    /** @param array<string,mixed> $payload */
    private static function fromLog(string $action, array $payload): string
    {
        $origin = $payload['origin'] ?? null;
        if (is_string($origin) && in_array($origin, self::ORIGINS, true)) {
            return $origin;
        }
        if ($action === 'bank_rule.mined') {
            return ($payload['source'] ?? null) === 'pohoda' ? 'migration' : 'learning';
        }
        if (isset($payload['source_transaction_id']) || ($payload['via'] ?? null) === 'post_manual') {
            return 'transaction';
        }
        return 'manual';
    }
}
