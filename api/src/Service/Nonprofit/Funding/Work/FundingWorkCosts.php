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
