<?php
declare(strict_types=1);
namespace MyInvoice\Service\Nonprofit\Funding\Work;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Zdroje pracovní evidence čerpání (#403) s podmínkami z dimenzí. Zdroj s podmínkou „náklady akce“ bere náklady z dimenzí
 * ({@see FundingDimensionClaims}), ostatní z ručních vazeb na řádky deníku.
 */
final class FundingWorkSources
{
    public function __construct(private readonly Connection $db) {}

    /**
     * Zamykací čtení se týká jen tabulky zdrojů; popis poskytovatele a podmínky se čtou bez zámku, mění se jen se zdrojem.
     *
     * @return array<int,array<string,mixed>> podle id, v pořadí stav, název
     */
    public function rows(int $supplier, string $where, array $params, bool $lock = false): array
    {
        $q = $this->db->pdo()->prepare('SELECT s.* FROM nonprofit_funding_work_sources s WHERE s.supplier_id = ? AND ' . $where . ' ORDER BY s.status, s.title, s.id' . ($lock ? ' FOR UPDATE' : ''));
        $q->execute([$supplier, ...$params]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) return [];
        $labels = [];
        $providers = array_values(array_unique(array_map(static fn(array $r) => (int) $r['provider_id'], $rows)));
        $q = $this->db->pdo()->prepare('SELECT id, company_name, first_name, last_name FROM clients WHERE supplier_id = ? AND id IN (' . self::marks($providers) . ')');
        $q->execute([$supplier, ...$providers]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $c) $labels[(int) $c['id']] = self::partyLabel($c);
        $conditions = $this->conditions($supplier, array_map(static fn(array $r) => (int) $r['id'], $rows));
        $items = $this->items($supplier, array_map(static fn(array $r) => (int) $r['id'], $rows));
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $out[$id] = [
                'id' => $id, 'period_id' => (int) $r['period_id'], 'provider_id' => (int) $r['provider_id'], 'provider_label' => $labels[(int) $r['provider_id']] ?? '',
                'kind' => $r['kind'], 'title' => $r['title'], 'contract_ref' => $r['contract_ref'], 'budget_cents' => (int) $r['budget_cents'],
                'valid_from' => $r['valid_from'], 'valid_to' => $r['valid_to'],
                'activity_kind_ids' => array_map('intval', json_decode($r['activity_kind_ids'], true) ?: []),
                'account_prefixes' => array_map('strval', json_decode($r['account_prefixes'], true) ?: []),
                'conditions' => $conditions[$id] ?? ['action' => [], 'funded' => []],
                'action_account_prefixes' => $r['action_account_prefixes'] === null ? [] : array_map('strval', json_decode($r['action_account_prefixes'], true) ?: []),
                'action_budget_cents' => $r['action_budget_cents'] === null ? null : (int) $r['action_budget_cents'],
                'max_share_percent' => $r['max_share_percent'],
                'budget_items' => $items[$id] ?? [],
                'legacy_source_key' => $r['legacy_source_key'], 'status' => $r['status'], 'row_version' => (int) $r['row_version'],
                'created_at' => $r['created_at'], 'updated_at' => $r['updated_at'],
            ];
        }
        return $out;
    }

    /** Aktivní zdroje období, které berou náklady z dimenzí. @return array<int,array<string,mixed>> */
    public function dimensioned(int $supplier, int $period): array
    {
        return array_filter($this->rows($supplier, "s.period_id = ? AND s.status = 'active' AND EXISTS (SELECT 1 FROM nonprofit_funding_work_conditions c WHERE c.supplier_id = s.supplier_id AND c.source_id = s.id)", [$period]), self::fromDimensions(...));
    }

    /** Neuložený zdroj z náhledu místo tabulky zdrojů, se sloupci pro {@see FundingWorkLedger::problemSql()}. */
    public const DRAFT_SQL = '(SELECT CAST(? AS UNSIGNED) AS supplier_id, CAST(? AS UNSIGNED) AS id, CAST(? AS UNSIGNED) AS period_id, CAST(? AS DATE) AS valid_from, CAST(? AS DATE) AS valid_to, ? AS account_prefixes, ? AS activity_kind_ids)';

    /** Parametry k {@see self::DRAFT_SQL}. @param array<string,mixed> $draft @return list<mixed> */
    public static function draftParams(int $supplier, array $draft): array
    {
        return [$supplier, $draft['id'], $draft['period_id'], $draft['valid_from'], $draft['valid_to'], json_encode($draft['account_prefixes']), json_encode($draft['activity_kind_ids'])];
    }

    public static function fromDimensions(array $source): bool
    {
        return $source['conditions']['action'] !== [];
    }

    /** @param array{action:list<array{type_id:int,value_id:int}>,funded:list<array{type_id:int,value_id:int}>} $conditions */
    public function saveConditions(int $supplier, int $source, array $conditions): void
    {
        $this->db->pdo()->prepare('DELETE FROM nonprofit_funding_work_conditions WHERE supplier_id = ? AND source_id = ?')->execute([$supplier, $source]);
        $values = $params = [];
        foreach ($conditions as $role => $items) foreach ($items as $item) {
            $values[] = '(?, ?, ?, ?, ?)';
            array_push($params, $supplier, $source, $role, $item['type_id'], $item['value_id']);
        }
        if ($values !== []) $this->db->pdo()->prepare('INSERT INTO nonprofit_funding_work_conditions (supplier_id, source_id, role, dimension_type_id, dimension_value_id) VALUES ' . implode(', ', $values))->execute($params);
    }

    /** @param list<array{title:string,account_prefixes:list<string>,limit_cents:?int,limit_percent:?string}> $items */
    public function saveItems(int $supplier, int $source, array $items): void
    {
        $this->db->pdo()->prepare('DELETE FROM nonprofit_funding_work_items WHERE supplier_id = ? AND source_id = ?')->execute([$supplier, $source]);
        $params = [];
        foreach ($items as $position => $item) array_push($params, $supplier, $source, $position, $item['title'], json_encode($item['account_prefixes']), $item['limit_cents'], $item['limit_percent']);
        if ($items !== []) $this->db->pdo()->prepare('INSERT INTO nonprofit_funding_work_items (supplier_id, source_id, position, title, account_prefixes, limit_cents, limit_percent) VALUES ' . implode(', ', array_fill(0, count($items), '(?, ?, ?, ?, ?, ?, ?)')))->execute($params);
    }

    /** @param non-empty-list<int> $sources @return array<int,list<array{title:string,account_prefixes:list<string>,limit_cents:?int,limit_percent:?string}>> */
    private function items(int $supplier, array $sources): array
    {
        $q = $this->db->pdo()->prepare('SELECT source_id, title, account_prefixes, limit_cents, limit_percent FROM nonprofit_funding_work_items WHERE supplier_id = ? AND source_id IN (' . self::marks($sources) . ') ORDER BY source_id, position');
        $q->execute([$supplier, ...$sources]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int) $r['source_id']][] = ['title' => $r['title'], 'account_prefixes' => array_map('strval', json_decode($r['account_prefixes'], true) ?: []),
            'limit_cents' => $r['limit_cents'] === null ? null : (int) $r['limit_cents'], 'limit_percent' => $r['limit_percent']];
        return $out;
    }

    /** @param non-empty-list<int> $sources @return array<int,array{action:list<array{type_id:int,value_id:int}>,funded:list<array{type_id:int,value_id:int}>}> */
    private function conditions(int $supplier, array $sources): array
    {
        $q = $this->db->pdo()->prepare('SELECT source_id, role, dimension_type_id, dimension_value_id FROM nonprofit_funding_work_conditions WHERE supplier_id = ? AND source_id IN (' . self::marks($sources) . ') ORDER BY source_id, role, dimension_type_id, dimension_value_id');
        $q->execute([$supplier, ...$sources]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_NUM) as [$source, $role, $type, $value]) {
            $out[(int) $source] ??= ['action' => [], 'funded' => []];
            $out[(int) $source][$role][] = ['type_id' => (int) $type, 'value_id' => (int) $value];
        }
        return $out;
    }

    public static function partyLabel(array $r): string
    {
        return (string) ($r['company_name'] ?: trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')));
    }

    private static function marks(array $ids): string
    {
        return implode(',', array_fill(0, count($ids), '?'));
    }
}
