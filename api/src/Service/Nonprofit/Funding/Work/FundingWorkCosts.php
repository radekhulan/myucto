<?php
declare(strict_types=1);
namespace MyInvoice\Service\Nonprofit\Funding\Work;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Funding\CostCorrections;
use PDO;

/** Náklady jednoho zdroje po řádcích deníku: srovnání s potvrzeným posouzením J6 a podklad pro potvrzený zdroj. */
final class FundingWorkCosts
{
    /** Kolik nákladů posouzení, které zdroj v Grantech nenese, se nejvýš vypíše. */
    private const EXTRA = 50;
    private const BATCH = 1000;

    public function __construct(private readonly Connection $db, private readonly FundingClaims $claims) {}

    /**
     * Kolik z každého nákladu zdroje má potvrzené posouzení a co má navíc.
     *
     * @param array{id:int,starts_on:string,ends_on:string} $period @param array<string,mixed> $source
     * @param array<int,int> $used řádek nákladu v posouzení => čerpáno
     * @return array{costs:array<string,int>,extra:array{count:int,cents:int,rows:list<array{line_id:int,date:string,document_no:?string,account_code:string,description:?string,cents:int}>}}
     *     `costs` podle klíče nároku {@see FundingClaims::costs()}
     */
    public function compare(int $supplier, array $period, array $source, ?FundingDimensionClaims $dimension, array $used): array
    {
        $costs = $open = [];
        foreach ($this->claims->costs($supplier, $period, $source, $dimension) as $claim) {
            $costs[$claim['key']] ??= 0;
            foreach ($claim['lines'] as $line) {
                if (isset($used[$line['line_id']])) {
                    $costs[$claim['key']] += $used[$line['line_id']];
                    unset($used[$line['line_id']]);
                } elseif ($line['period_id'] === $period['id']) {
                    $open[$line['line_id']] = $claim['key'];
                }
            }
        }
        // Náklad rozdělený společnou alokací má v posouzení místo svého řádku její cílové řádky.
        if ($used !== [] && $open !== []) {
            $corrections = CostCorrections::forLines($this->db, $supplier, array_keys($open), $period, false);
            foreach ($open as $line => $key) foreach ($corrections->assessed($line) as $id) if (isset($used[$id])) {
                $costs[$key] += $used[$id];
                unset($used[$id]);
            }
        }
        return ['costs' => $costs, 'extra' => ['count' => count($used), 'cents' => array_sum($used), 'rows' => $this->described($supplier, $used)]];
    }

    /**
     * Údaje zdroje pro formulář potvrzeného zdroje. Činnosti a účty jsou z přiřazených nákladů; nemá-li je zdroj, platí jeho podmínky.
     *
     * @param array{id:int,starts_on:string,ends_on:string} $period @param array<string,mixed> $source
     * @return array<string,mixed>
     */
    public function prefill(int $supplier, array $period, array $source, ?FundingDimensionClaims $dimension): array
    {
        $lines = $accounts = [];
        foreach ($this->claims->costs($supplier, $period, $source, $dimension) as $claim) {
            if ($claim['claimed_cents'] <= 0) continue;
            if ($claim['account_code'] !== null) $accounts[$claim['account_code']] = true;
            foreach ($claim['lines'] as $line) if ($line['signed_cents'] > 0 && $line['period_id'] === $period['id']) $lines[$line['line_id']] = true;
        }
        $assessed = [];
        if ($lines !== []) {
            $corrections = CostCorrections::forLines($this->db, $supplier, array_keys($lines), $period, false);
            foreach (array_keys($lines) as $line) foreach ($corrections->assessed($line) ?: [$line] as $id) $assessed[$id] = true;
        }
        $activities = $this->activities($supplier, array_keys($assessed));
        $accounts = array_map(strval(...), array_keys($accounts));
        sort($accounts, SORT_STRING);
        $incomes = [];
        foreach ($this->claims->links($supplier, 'income', [$source['id']], null) as $income) if ($income['line_id'] !== null) $incomes[] = (int) $income['line_id'];
        return array_intersect_key($source, array_flip(['id', 'kind', 'title', 'contract_ref', 'provider_id', 'provider_label', 'budget_cents', 'valid_from', 'valid_to', 'account_prefixes']))
            + ['income_line_ids' => $incomes, 'account_codes' => $accounts, 'activity_kind_ids' => $activities ?: $source['activity_kind_ids']];
    }

    /** @param list<int> $lines @return list<int> druhy činnosti řádků */
    private function activities(int $supplier, array $lines): array
    {
        $out = [];
        foreach (array_chunk($lines, self::BATCH) as $batch) {
            $q = $this->db->pdo()->prepare("SELECT DISTINCT d.dimension_value_id FROM journal_entry_line_dimensions d
                JOIN dimension_types t ON t.id = d.dimension_type_id AND t.supplier_id = ? AND t.system_key = 'activity_kind'
                WHERE d.line_id IN (" . self::marks($batch) . ')');
            $q->execute([$supplier, ...$batch]);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) $out[(int) $id] = true;
        }
        ksort($out);
        return array_keys($out);
    }

    /** @param array<int,int> $used @return list<array<string,mixed>> */
    private function described(int $supplier, array $used): array
    {
        if ($used === []) return [];
        ksort($used);
        $ids = array_slice(array_keys($used), 0, self::EXTRA);
        $q = $this->db->pdo()->prepare('SELECT l.id, e.entry_date, e.document_no, a.account_code, e.description
            FROM journal_entry_lines l JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
            JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = l.supplier_id
            WHERE l.supplier_id = ? AND l.id IN (' . self::marks($ids) . ') ORDER BY e.entry_date, l.id');
        $q->execute([$supplier, ...$ids]);
        return array_map(static fn(array $row): array => ['line_id' => (int) $row['id'], 'date' => $row['entry_date'], 'document_no' => $row['document_no'],
            'account_code' => $row['account_code'], 'description' => $row['description'], 'cents' => $used[(int) $row['id']]], $q->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @param list<int> $values */
    private static function marks(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }
}
