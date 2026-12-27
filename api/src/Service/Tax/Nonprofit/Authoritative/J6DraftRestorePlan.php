<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

/**
 * Spočítaný plán obnovy konceptu J6 nad dočasnými tabulkami (J6DraftRestorePlanner). Náhled z něj
 * vypíše stránky tříd, obnova ho zapíše do konceptu. Po použití se musí zavřít (close).
 */
final class J6DraftRestorePlan
{
    public function __construct(
        private readonly J6RestoreStore $store,
        /** @var array<string,int> */
        public readonly array $counts,
        public readonly string $planHash,
        public readonly bool $postureChanged,
        public readonly array $targetHeader,
        public readonly string $targetInputHash,
    ) {}

    /**
     * Stránky jedné třídy plánu pro náhled (nejvýše 500 řádků).
     *
     * @return iterable<list<array<string,mixed>>>
     */
    public function pages(string $kind): iterable
    {
        if (!in_array($kind, J6DraftRestorePlanner::PAGE_KINDS, true)) throw new \InvalidArgumentException('Restore page kind is invalid.');
        [$table, $keys, $columns, $where, $map] = match (true) {
            in_array($kind, J6DraftRestorePlanner::DECISION_CLASSES, true) => ['{decisions}', ['source_id'], 'detail_json', 'class=?',
                static fn (array $row): array => ['source_id' => $row['source_id']] + json_decode((string) $row['detail_json'], true, flags: JSON_THROW_ON_ERROR)],
            $kind === 'new' => ['{new_rows}', ['source_id'], 'row_json', 'source_id NOT IN (SELECT source_id FROM {decisions})',
                static function (array $row): array {
                    $source = json_decode((string) $row['row_json'], true, flags: JSON_THROW_ON_ERROR);
                    return ['source_id' => $row['source_id'], 'row' => ['line_id' => $source['line_id'] ?? null, 'account_code' => $source['account_code'] ?? null,
                        'date' => $source['date'] ?? null, 'kind' => $source['kind'] ?? null, 'amount_cents' => $source['amount_cents'] ?? null,
                        'activity_kind_id' => $source['activity_kind_id'] ?? null]];
                }],
            str_starts_with($kind, 'activity_') => ['{activities}', ['activity_kind_id'], 'class', 'class=?',
                static fn (array $row): array => ['activity_kind_id' => $row['activity_kind_id']]],
            str_starts_with($kind, 'pool_') => ['{pools}', ['pool_kind', 'anchor'], 'class', 'class=?',
                static fn (array $row): array => ['pool_kind' => $row['pool_kind'], 'anchor' => $row['anchor']]],
            str_starts_with($kind, 'link_') => ['{links}', ['source_id', 'cost_id'], 'class', 'class=?',
                static fn (array $row): array => ['source_id' => $row['source_id'], 'cost_id' => $row['cost_id']]],
            default => ['{blocking}', ['source_id'], 'code,detail_json', '1',
                static fn (array $row): array => ['source_id' => $row['source_id'], 'code' => $row['code']]
                    + json_decode((string) $row['detail_json'], true, flags: JSON_THROW_ON_ERROR)],
        };
        $page = [];
        foreach (J6DraftRestorePlanner::keysetPages($this->store, $table, $keys, $columns, $where, str_contains($where, '?') ? [$kind] : []) as $row) {
            $page[] = $map($row);
            if (count($page) === 500) {
                yield $this->withVanished($page);
                $page = [];
            }
        }
        if ($page !== []) yield $this->withVanished($page);
    }

    /**
     * Kotva fondu a konce vazby, které nový podklad nemá: souhrn řádku ze snímku konceptu (`vanished`), aby je náhled
     * pojmenoval datem, účtem a částkou jako zaniklé rozhodnutí. Jeden dotaz po klíči dočasné tabulky na stránku;
     * do otisku plánu nevstupuje.
     *
     * @param list<array<string,mixed>> $page
     * @return list<array<string,mixed>>
     */
    private function withVanished(array $page): array
    {
        $ends = static fn (array $row): array => isset($row['anchor']) ? [$row['anchor']] : (isset($row['cost_id']) ? [$row['source_id'], $row['cost_id']] : []);
        $ids = array_values(array_unique(array_merge(...array_map($ends, $page))));
        if ($ids === []) return $page;
        $old = [];
        foreach ($this->store->rows('SELECT o.source_id,o.row_json FROM {old_rows} o LEFT JOIN {new_rows} n ON n.source_id=o.source_id
            WHERE n.source_id IS NULL AND o.source_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids) as $row) {
            $old[(string) $row['source_id']] = J6DraftRestorePlanner::summary(json_decode((string) $row['row_json'], true, flags: JSON_THROW_ON_ERROR));
        }
        return array_map(static function (array $row) use ($ends, $old): array {
            $vanished = array_intersect_key($old, array_flip($ends($row)));
            return $vanished === [] ? $row : $row + ['vanished' => $vanished];
        }, $page);
    }

    /**
     * Zapíše plán do konceptu, jehož hlavička a snímek už jsou posunuté na cíl (revize konceptu +1
     * proběhla ve stejné transakci). Nepřevzaté záznamy nejdřív uloží jako návrhy s původním obsahem,
     * pak je z konceptu odebere; převzaté zůstávají beze změny klíčů (párování podle id řádku).
     */
    public function apply(int $supplierId, int $draftId, int $revision): void
    {
        $key = [$supplierId, $draftId];
        $this->store->run('DELETE FROM nonprofit_tax_draft_carry_proposals WHERE supplier_id=? AND draft_id=?', $key);
        $this->store->run('INSERT INTO nonprofit_tax_draft_carry_proposals(supplier_id,draft_id,record_kind,record_key,candidate_key,reason,payload_json,detail_json,created_revision)
            SELECT ?,?,record_kind,record_key,candidate_key,reason,payload_json,detail_json,? FROM {proposals}', [...$key, $revision]);
        $dropped = "'" . implode("','", J6DraftRestorePlanner::DROPPED) . "'";
        $this->store->run("DELETE d FROM nonprofit_tax_draft_decisions d JOIN {decisions} c ON c.source_id=d.source_id
            WHERE d.supplier_id=? AND d.draft_id=? AND (c.class IN ({$dropped}) OR (c.class='review' AND c.carry_payload IS NULL))", $key);
        $this->store->run("UPDATE nonprofit_tax_draft_decisions d JOIN {decisions} c ON c.source_id=d.source_id
            SET d.payload_json=c.carry_payload,d.record_hash=c.carry_hash,d.period_record_id=NULL
            WHERE d.supplier_id=? AND d.draft_id=? AND c.class='review' AND c.carry_payload IS NOT NULL", $key);
        $this->store->run("DELETE a FROM nonprofit_tax_draft_activities a JOIN {activities} c ON c.activity_kind_id=a.activity_kind_id
            WHERE a.supplier_id=? AND a.draft_id=? AND c.class='activity_vanished'", $key);
        $this->store->run("DELETE m FROM nonprofit_tax_draft_funding_members m JOIN {pools} c ON c.pool_kind=m.pool_kind AND c.anchor=m.anchor
            WHERE m.supplier_id=? AND m.draft_id=? AND c.class='pool_review'", $key);
        $this->store->run("DELETE p FROM nonprofit_tax_draft_funding_pools p JOIN {pools} c ON c.pool_kind=p.pool_kind AND c.anchor=p.anchor
            WHERE p.supplier_id=? AND p.draft_id=? AND c.class='pool_review'", $key);
        $this->store->run("DELETE l FROM nonprofit_tax_draft_funding_links l JOIN {links} c ON c.source_id=l.source_id AND c.cost_id=l.cost_id
            WHERE l.supplier_id=? AND l.draft_id=? AND c.class='link_review'", $key);
        if ($this->postureChanged) $this->clearPeriodOrigins($key);
    }

    /** Záznamy uložené k období platí jen pro své postavení: po jeho změně zůstanou převzaté záznamy v konceptu jako ruční. */
    private function clearPeriodOrigins(array $key): void
    {
        foreach (['nonprofit_tax_draft_decisions', 'nonprofit_tax_draft_activities', 'nonprofit_tax_draft_funding_pools', 'nonprofit_tax_draft_funding_links'] as $table) {
            $this->store->run("UPDATE {$table} SET period_record_id=NULL WHERE supplier_id=? AND draft_id=? AND period_record_id IS NOT NULL", $key);
        }
    }

    public function close(): void
    {
        $this->store->close();
    }
}
