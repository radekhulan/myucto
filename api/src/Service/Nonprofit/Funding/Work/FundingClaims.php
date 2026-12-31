<?php
declare(strict_types=1);
namespace MyInvoice\Service\Nonprofit\Funding\Work;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Nároky zdrojů pracovní evidence čerpání (#403): jediné místo, ze kterého čte přehled, detail i soupiska dokladů,
 * kolik který zdroj z nákladu nese a v jakém je to stavu. Vlastní transakci ani snímek databáze neotevírá, o souběhu
 * rozhoduje volající.
 */
final class FundingClaims
{
    public const STATE_OK = 'ok';
    public const STATE_CHANGED = 'changed';
    public const STATE_REMOVED = 'removed';
    public const STATE_REVERSED = 'reversed';
    public const PAGE = 100;

    public function __construct(private readonly Connection $db) {}

    /**
     * Nákladové vazby zdroje: aktuální zápis a účet řádku, u smazaného řádku snímek z přiřazení. Nejvýš `$limit + 1` vazeb.
     *
     * @return list<array{entry_id:int, line_id:?int, account_id:int, source_type:?string, source_id:?int, date:string, amount_cents:int, review:bool, reason:?string, entry_label:?string, document_no:?string}>
     */
    public function costLinks(int $supplier, int $sourceId, int $limit): array
    {
        $q = $this->db->pdo()->prepare('SELECT COALESCE(z.line_entry_id, z.entry_id) AS entry_id, COALESCE(z.line_account_id, z.account_id) AS account_id,
                COALESCE(z.line_date, z.entry_date) AS entry_date, z.id, z.line_id_now, z.line_entry_id, z.entry_source_type, z.entry_source_id, z.amount_cents, z.review_reason
            FROM (' . self::linksSql('cost', 1) . ') z ORDER BY z.id LIMIT ' . ($limit + 1));
        $q->execute(self::linksParams('cost', $supplier, [$sourceId]));
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        $snapshots = in_array(null, array_column($rows, 'line_entry_id'), true) ? $this->linkSnapshots($supplier, $sourceId) : [];
        // Doklad smazaného zápisu stačí znát z jediné vazby; starší vazby téhož zápisu ho v historii nemají.
        $documents = [];
        foreach ($snapshots as $snapshot) if (isset($snapshot['document'])) $documents[(int) $snapshot['entry_id']] = $snapshot['document'];
        return array_map(static function (array $r) use ($snapshots, $documents): array {
            $snapshot = $r['line_entry_id'] === null ? $snapshots[(int) $r['id']] ?? [] : [];
            $document = ($r['line_entry_id'] === null ? $documents[(int) $r['entry_id']] ?? null : null) ?? ['type' => $r['entry_source_type'], 'id' => $r['entry_source_id']];
            return ['entry_id' => (int) $r['entry_id'], 'line_id' => $r['line_id_now'] === null ? null : (int) $r['line_id_now'],
                'account_id' => (int) $r['account_id'], 'source_type' => $document['type'],
                'source_id' => $document['id'] === null ? null : (int) $document['id'], 'date' => $r['entry_date'],
                'amount_cents' => (int) $r['amount_cents'], 'review' => $r['review_reason'] !== null, 'reason' => $r['review_reason'],
                'entry_label' => $snapshot['document_no'] ?? null, 'document_no' => $document['document_symbol'] ?? $snapshot['document_no'] ?? null];
        }, $rows);
    }

    /**
     * Poslední snímek navázaného řádku z historie zdroje (číslo zápisu a doklad), podle id přiřazení.
     *
     * @return array<int,array<string,mixed>>
     */
    private function linkSnapshots(int $supplier, int $sourceId): array
    {
        $q = $this->db->pdo()->prepare("SELECT h.allocation_id, h.after_json FROM nonprofit_funding_work_history h
            JOIN (SELECT MAX(m.id) AS id FROM nonprofit_funding_work_history m WHERE m.supplier_id = ? AND m.source_id = ?
                AND m.action IN ('allocation_created', 'allocation_relinked') GROUP BY m.allocation_id) last ON last.id = h.id ORDER BY h.id");
        $q->execute([$supplier, $sourceId]);
        return array_map(static fn(string $json): array => (array) json_decode($json, true), $q->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /**
     * Vazby zdrojů se stavem podle snímku (jediný výpočet stavu pro přehled i detail). Důvod ke kontrole:
     * removed (řádek smazán přeúčtováním), reversed (storno), line_changed (zápis, účet, datum nebo částka),
     * důvod nezpůsobilosti z FundingWorkLedger::problemSql (např. zúžené podmínky zdroje), overallocated
     * (řádek nese víc, než má) a credit_note (nový dobropis k přijaté faktuře).
     */
    private static function linksSql(string $kind, int $count): string
    {
        $table = $kind === 'income' ? 'nonprofit_funding_work_incomes x FORCE INDEX (idx_nfwi_source)' : 'nonprofit_funding_work_allocations x FORCE INDEX (idx_nfwa_source)';
        $snapshot = $kind === 'income' ? 'x.amount_cents' : 'x.line_amount_cents';
        $current = 'ROUND(IF(l.is_red_storno = 1, -l.amount, l.amount) * 100)';
        $marks = implode(',', array_fill(0, $count, '?'));
        $extra = $kind === 'income' ? 'NULL' : "CASE WHEN COALESCE(ov.used, 0) > $current THEN 'overallocated'
            WHEN " . FundingWorkLedger::creditNotesSql() . " > x.credit_notes_seen THEN 'credit_note' ELSE NULL END";
        // Přečerpání řádku: součet přiřazení všech aktivních zdrojů jednou za řádek (stejný výpočet jako
        // FundingWorkLedger::allocatedSql), ne korelovaně pro každou vazbu (110 tis. vazeb: ~4 s navíc).
        $used = $kind === 'income' ? '' : "LEFT JOIN (SELECT y.linked_line_id, SUM(y.amount_cents) AS used FROM nonprofit_funding_work_allocations y
                JOIN nonprofit_funding_work_sources ys ON ys.supplier_id = y.supplier_id AND ys.id = y.source_id AND ys.status = 'active'
                WHERE y.supplier_id = ? AND y.status = 'active' AND y.linked_line_id IN (SELECT x2.linked_line_id FROM nonprofit_funding_work_allocations x2
                    WHERE x2.supplier_id = ? AND x2.status = 'active' AND x2.source_id IN ($marks))
                GROUP BY y.linked_line_id) ov ON ov.linked_line_id = x.linked_line_id";
        return 'SELECT x.*, xa.account_code AS snapshot_account_code, ' . FundingWorkLedger::LINE_COLUMNS . ",
            CASE WHEN l.id IS NULL THEN 'removed'
                WHEN e.reversed_by IS NOT NULL OR EXISTS(SELECT 1 FROM journal_entries r3 WHERE r3.supplier_id = e.supplier_id AND r3.reversed_by = e.id) THEN 'reversed'
                WHEN l.entry_id <> x.entry_id OR l.account_id <> x.account_id OR e.entry_date <> x.entry_date OR $current <> $snapshot THEN 'line_changed'
                ELSE COALESCE((" . FundingWorkLedger::problemSql($kind) . "), $extra) END AS review_reason
            FROM $table
            JOIN nonprofit_funding_work_sources s ON s.supplier_id = x.supplier_id AND s.id = x.source_id
            LEFT JOIN chart_of_accounts xa ON xa.supplier_id = x.supplier_id AND xa.id = x.account_id
            LEFT JOIN journal_entry_lines l ON l.id = x.line_id AND l.supplier_id = x.supplier_id
            LEFT JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
            LEFT JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = l.supplier_id
            LEFT JOIN dimension_types t ON t.supplier_id = x.supplier_id AND t.system_key = 'activity_kind'
            LEFT JOIN journal_entry_line_dimensions d ON d.line_id = l.id AND d.dimension_type_id = t.id
            $used
            WHERE x.supplier_id = ? AND x.status = 'active' AND x.source_id IN ($marks)";
    }

    /** Parametry k linksSql (u nákladů nejdřív součet přiřazení po řádcích). @param list<int> $sourceIds */
    private static function linksParams(string $kind, int $supplier, array $sourceIds): array
    {
        return $kind === 'income' ? [$supplier, ...$sourceIds] : [$supplier, $supplier, ...$sourceIds, $supplier, ...$sourceIds];
    }

    /** @param list<int> $sourceIds @return list<array<string,mixed>> */
    public function links(int $supplier, string $kind, array $sourceIds, ?int $page): array
    {
        if ($sourceIds === []) return [];
        $sql = self::linksSql($kind, count($sourceIds)) . ' ORDER BY x.entry_date, x.id';
        if ($page !== null) $sql .= ' LIMIT ' . (self::PAGE + 1) . ' OFFSET ' . (($page - 1) * self::PAGE);
        $q = $this->db->pdo()->prepare($sql);
        $q->execute(self::linksParams($kind, $supplier, $sourceIds));
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $row = self::linkRow($r);
            $row['account_code'] = $r['snapshot_account_code'];
            $row['line'] = FundingWorkLedger::line($r);
            $row['review_reason'] = $r['review_reason'];
            $row['state'] = self::state($r['review_reason']);
            $row['document_no'] = $row['line']['document_no'] ?? null;
            $out[] = $row;
        }
        // Odstraněný řádek: číslo dokladu ze zápisu podle snímku, pokud zápis ještě existuje (přeúčtování téhož zápisu).
        $missing = array_values(array_unique(array_map(static fn(array $r) => (int) $r['entry_id'], array_filter($out, static fn(array $r) => $r['line'] === null))));
        if ($missing !== []) {
            $q = $this->db->pdo()->prepare('SELECT id, document_no FROM journal_entries WHERE supplier_id = ? AND id IN (' . implode(',', array_fill(0, count($missing), '?')) . ')');
            $q->execute([$supplier, ...$missing]);
            $numbers = $q->fetchAll(PDO::FETCH_KEY_PAIR);
            foreach ($out as &$row) if ($row['line'] === null) $row['document_no'] = $numbers[(int) $row['entry_id']] ?? null;
            unset($row);
        }
        return $out;
    }

    private static function state(?string $reason): string
    {
        return match ($reason) { null => self::STATE_OK, 'removed' => self::STATE_REMOVED, 'reversed' => self::STATE_REVERSED, default => self::STATE_CHANGED };
    }

    /** Souhrny zdrojů v SQL nad stejným výpočtem stavu jako detail. @param array<int,array<string,mixed>> $sources */
    public function totals(int $supplier, array $sources): array
    {
        $ids = array_keys($sources);
        $out = [];
        foreach ($sources as $id => $source) {
            $out[$id] = ['budget_cents' => $source['budget_cents'], 'received_cents' => 0, 'allocated_cents' => 0, 'documented_cents' => 0, 'remaining_cents' => $source['budget_cents'],
                'review_count' => 0, 'review_cents' => 0, 'income_count' => 0, 'allocation_count' => 0];
        }
        if ($ids === []) return $out;
        foreach (['income', 'cost'] as $kind) {
            $q = $this->db->pdo()->prepare('SELECT z.source_id, COUNT(*) AS cnt, SUM(z.amount_cents) AS total, SUM(IF(z.review_reason IS NULL, z.amount_cents, 0)) AS ok_cents,
                SUM(z.review_reason IS NOT NULL) AS review_cnt, SUM(IF(z.review_reason IS NULL, 0, z.amount_cents)) AS review_cents
                FROM (' . self::linksSql($kind, count($ids)) . ') z GROUP BY z.source_id');
            $q->execute(self::linksParams($kind, $supplier, $ids));
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $t = &$out[(int) $r['source_id']];
                if ($kind === 'income') {
                    $t['income_count'] = (int) $r['cnt'];
                    $t['received_cents'] = (int) $r['ok_cents'];
                } else {
                    $t['allocation_count'] = (int) $r['cnt'];
                    $t['allocated_cents'] = (int) $r['total'];
                    $t['documented_cents'] = (int) $r['ok_cents'];
                    $t['review_cents'] = (int) $r['review_cents'];
                    $t['remaining_cents'] = $t['budget_cents'] - (int) $r['total'];
                }
                $t['review_count'] += (int) $r['review_cnt'];
                unset($t);
            }
        }
        return $out;
    }

    public static function linkRow(array $r): array
    {
        $out = [
            'id' => (int) $r['id'], 'source_id' => (int) $r['source_id'], 'line_id' => $r['line_id'] === null ? null : (int) $r['line_id'],
            'linked_line_id' => (int) $r['linked_line_id'], 'entry_id' => (int) $r['entry_id'],
            'entry_source_type' => $r['entry_source_type'], 'entry_source_id' => $r['entry_source_id'] === null ? null : (int) $r['entry_source_id'],
            'account_id' => (int) $r['account_id'], 'account_code' => $r['account_code'] ?? null, 'entry_date' => $r['entry_date'], 'row_version' => (int) $r['row_version'],
            'amount_cents' => (int) $r['amount_cents'],
        ];
        if (array_key_exists('line_amount_cents', $r)) {
            $out['line_amount_cents'] = (int) $r['line_amount_cents'];
            $out['note'] = $r['note'];
        }
        return $out;
    }
}
