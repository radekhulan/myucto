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
     * Čím se složení potvrzeného posouzení liší od dnešních nákladů zdroje. Vychází z řádků posouzení a z nároků, které už spočítal
     * souhrn zdroje, doklady znovu neprochází.
     *
     * @param array{id:int,starts_on:string,ends_on:string} $period
     * @param list<string> $index pořadí skupin zdroje z dimenzí {@see FundingDimensionClaims::totals()}
     * @param array<int,int> $used řádek nákladu v posouzení => čerpáno
     * @param int $expected kolik by zdroj čerpal dnes @param list<array<string,mixed>> $items položky rozpočtu ze souhrnu zdroje
     * @return array{same:bool,exact:bool,costs:array<string,int>,extra:array{count:int,cents:int,rows:list<array{line_id:int,date:string,document_no:?string,account_code:string,description:?string,cents:int}>}}
     *     `exact` = částky nákladů šlo porovnat, jinak jen součet a to, které náklady v posouzení jsou; `costs` = částka posouzení podle klíče skupiny, u vazby `allocation:<id>`
     */
    public function compare(int $supplier, array $period, int $source, ?FundingDimensionClaims $dimension, array $index, array $used, int $expected, array $items): array
    {
        $claimed = $lines = $review = [];
        if ($dimension !== null) $claimed = FundingDimensionClaims::claimed($index);
        else foreach ($this->claims->linkAmounts($supplier, $source) as $link) {
            $key = 'allocation:' . $link['id'];
            $claimed[$key] = $link['cents'];
            if ($link['review']) $review[$key] = true;
            if ($link['line_id'] !== null) $lines[$link['line_id']] = $key;
        }
        $keys = $this->keys($supplier, $dimension, $claimed, $lines, array_keys($used));
        $left = array_keys(array_diff_key($used, $keys));
        if ($left !== []) {
            // Náklad rozdělený společnou alokací má v posouzení místo svého řádku její cílové řádky.
            $corrections = CostCorrections::forLines($this->db, $supplier, $left, $period, false);
            $sources = [];
            foreach ($left as $line) $sources[$line] = $corrections->source($line);
            $found = $this->keys($supplier, $dimension, $claimed, $lines, array_values(array_unique($sources)));
            foreach ($sources as $line => $from) if (isset($found[$from])) $keys[$line] = $found[$from];
        }
        $costs = array_fill_keys(array_keys($claimed), 0);
        foreach ($keys as $line => $key) $costs[$key] += $used[$line];
        $extra = array_diff_key($used, $keys);
        $valid = array_diff_key($claimed, $review);
        // Snížení jiného dokladu může z nároku ubrat všechno a krácená dotace se dělí; tam se pozná jen náklad, který v posouzení chybí
        // nebo přebývá. Díl menší než haléř mohl při dělení vyjít nula, proto nejmenší možný poměr.
        $lowered = array_any($valid, static fn(int $cents): bool => $cents < 0);
        $total = array_sum($valid);
        $exact = !$lowered && $total === $expected;
        $least = 1;
        foreach ($items as $item) if ($item['claimed_cents'] > 0) $least = min($least, $item['counted_cents'] / $item['claimed_cents']);
        $same = array_sum($used) === $expected && $extra === []
            && !array_any($valid, static fn(int $cents, string $key): bool => $exact ? $costs[$key] !== $cents : (
                $costs[$key] > max(0, $cents) || ($cents > 0 && $costs[$key] === 0 && !$lowered && $cents * $least * $expected >= $total)
            ));
        return ['same' => $same, 'exact' => $exact, 'costs' => $costs, 'extra' => ['count' => count($extra), 'cents' => array_sum($extra), 'rows' => $same ? [] : $this->described($supplier, $extra)]];
    }

    /**
     * Klíče nároků, kterým řádky deníku patří; řádek bez nároku chybí.
     *
     * @param array<string,int> $claimed @param array<int,string> $links @param list<int> $lines @return array<int,string>
     */
    private function keys(int $supplier, ?FundingDimensionClaims $dimension, array $claimed, array $links, array $lines): array
    {
        if ($dimension === null) return array_intersect_key($links, array_flip($lines));
        $rows = [];
        foreach (array_chunk($lines, self::BATCH) as $batch) {
            $q = $this->db->pdo()->prepare('SELECT id, entry_id, account_id FROM journal_entry_lines WHERE supplier_id = ? AND id IN (' . self::marks($batch) . ')');
            $q->execute([$supplier, ...$batch]);
            array_push($rows, ...$q->fetchAll(PDO::FETCH_NUM));
        }
        $documents = $rows === [] ? [] : $dimension->keys(array_values(array_unique(array_map(static fn(array $row): int => (int) $row[1], $rows))));
        $out = [];
        foreach ($rows as [$line, $entry, $account]) if (isset($claimed[$key = ($documents[(int) $entry] ?? '') . ':' . $account])) $out[(int) $line] = $key;
        return $out;
    }

    /**
     * Údaje zdroje pro formulář potvrzeného zdroje. Činnosti a účty jsou z přiřazených nákladů; nemá-li je zdroj, platí jeho podmínky.
     *
     * @param array{id:int,starts_on:string,ends_on:string} $period @param array<string,mixed> $source
     * @return array<string,mixed>
     */
    public function prefill(int $supplier, array $period, array $source, ?FundingDimensionClaims $dimension): array
    {
        $claims = $lines = [];
        foreach ($this->claims->costs($supplier, $period, $source, $dimension) as $claim) {
            if ($claim['claimed_cents'] <= 0 || $claim['origin'] === 'link' && $claim['state'] !== FundingClaims::STATE_OK) continue;
            $own = array_filter($claim['lines'], static fn(array $line): bool => $line['signed_cents'] > 0 && $line['period_id'] === $period['id']);
            // Doklad může mít na účtu i řádky, na které zdroj nedosáhne; ruční částka bez podílu z dimenzí platí za celý účet dokladu.
            $own = (array_filter($own, static fn(array $line): bool => ($line['assigned_cents'] ?? $line['funded_share_cents']) > 0) ?: ($claim['origin'] === 'manual' ? $own : []));
            foreach ($own as $line) $lines[$line['line_id']] = $claim['account_code'];
        }
        $accounts = $assessed = [];
        if ($lines !== []) {
            $corrections = CostCorrections::forLines($this->db, $supplier, array_keys($lines), $period, false);
            foreach ($lines as $line => $account) if (!$corrections->of($line)['reversed']) {
                if ($account !== null) $accounts[$account] = true;
                foreach ($corrections->assessed($line) ?: [$line] as $id) $assessed[$id] = true;
            }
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
