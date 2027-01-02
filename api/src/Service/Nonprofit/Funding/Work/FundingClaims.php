<?php
declare(strict_types=1);
namespace MyInvoice\Service\Nonprofit\Funding\Work;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Dimension\DimensionService;
use PDO;

/**
 * Nároky zdrojů pracovní evidence čerpání (#403): jediné místo, ze kterého čte přehled, detail i soupiska dokladů,
 * kolik který zdroj z nákladu nese a v jakém je to stavu. Zdroj bez podmínek nese své vazby na řádky, zdroj z dimenzí
 * výpočet {@see FundingDimensionClaims}. Vlastní transakci ani snímek databáze neotevírá, o souběhu rozhoduje volající.
 */
final class FundingClaims
{
    public const STATE_OK = 'ok';
    public const STATE_CHANGED = 'changed';
    public const STATE_REMOVED = 'removed';
    public const STATE_REVERSED = 'reversed';
    public const PAGE = 100;
    /** Po tolika vazbách čte seznam nároků; každé čtení znovu počítá čerpání řádků zdroje. */
    private const CLAIMS = 5000;

    public function __construct(
        private readonly Connection $db,
        private readonly FundingWorkSources $sources,
        private readonly DimensionService $dimensions,
    ) {}

    /**
     * Výpočet zdrojů z dimenzí za období, null = v období žádný není. Bere vždy všechny, protože se o tentýž náklad dělí.
     *
     * @param array{id:int,starts_on:string,ends_on:string} $period @param array<int,array<string,mixed>> $draft zdroj z náhledu, který uložený není nebo se mění
     * @param array<int,list<array<string,mixed>>> $manual ruční částky zdroje z náhledu, viz {@see FundingDimensionClaims::open()}
     */
    public function dimension(int $supplier, array $period, bool $lock = false, array $draft = [], array $manual = []): ?FundingDimensionClaims
    {
        // Zdroj z náhledu, kterému se podmínky vypínají, se do výpočtu nepočítá.
        $sources = array_filter($draft + $this->sources->dimensioned($supplier, $period['id']), FundingWorkSources::fromDimensions(...));
        return $sources === [] ? null : FundingDimensionClaims::open($this->db, $this->dimensions, $supplier, $period, $sources, $lock, $manual);
    }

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
     * Totéž pro zdroj z dimenzí: jedna vazba za doklad a účet, součet je „hrazeno ze zdroje“. Částku nese platný zápis dokladu už po
     * opravách. Ostatní zápisy dokladu v období (dobropis, storno) se přidají s nulou, aby soupiska
     * nehlásila chybějící opravu a originály v balíčku nechyběly. Ke kontrole je skupina, která brání převzetí do J6.
     *
     * @return list<array<string,mixed>> tvar {@see self::costLinks()}
     */
    public function dimensionCostLinks(int $supplier, FundingDimensionClaims $dimension, int $sourceId, int $limit): array
    {
        $out = $zeros = [];
        foreach ($dimension->claims([$sourceId]) as $claim) {
            $rules = self::rules($claim['reasons']);
            $blocking = self::blocking($claim['reasons']);
            if ($claim['entry_id'] === 0 || $claim['claimed_cents'] === 0 && $blocking === null) continue;
            $own = $claim['document_type'] !== 'entry';
            $entries = $claim['document_entries'];
            $corrected = array_flip(array_filter(array_column($entries, 'corrects')));
            $standing = array_filter($entries, static fn(array $entry, int $id): bool => $entry['current'] && !$entry['credit_note'] && $entry['corrects'] === null && !isset($corrected[$id]), ARRAY_FILTER_USE_BOTH);
            $lines = array_column($claim['lines'], 'line_id', 'entry_id');
            $main = array_key_first(array_intersect_key($standing, $lines)) ?? $claim['entry_id'];
            $link = ['entry_id' => $main, 'line_id' => $lines[$main] ?? null, 'account_id' => $claim['account_id'], 'source_type' => $own ? $claim['document_type'] : null, 'source_id' => $own ? $claim['document_id'] : null,
                'date' => $entries[$main]['date'] ?? $claim['date'], 'amount_cents' => $claim['claimed_cents'], 'review' => $blocking !== null, 'reason' => $blocking ?? array_key_first($rules), 'entry_label' => null, 'document_no' => null];
            $out[] = $link;
            foreach ($entries as $id => $entry) {
                if ($id === $main || isset($standing[$id]) || !$entry['current']) continue;
                for ($root = $id, $step = 0; $step < 64 && ($entries[$root]['corrects'] ?? null) !== null; ++$step) $root = $entries[$root]['corrects'];
                $zeros[$id] = ['root' => $root, 'entry_id' => $id, 'line_id' => $entry['line_id'], 'account_id' => $entry['account_id'], 'source_type' => null, 'source_id' => null, 'date' => $entry['date'], 'amount_cents' => 0, 'review' => false,
                    'reason' => $entry['credit_note'] ? 'credit_included' : null] + $link;
            }
            if (count($out) + count($zeros) > $limit) break;
        }
        // Zápis odpojený od dokladu (oprava pod měkkým zámkem) už v Deníku k dokladu nepatří, v soupisce by byl zápisem bez dokladu.
        $detached = $this->detached($supplier, array_column($zeros, 'root'));
        foreach ($zeros as $id => $zero) if (!isset($detached[$zero['root']])) $out[] = array_diff_key($zero, ['root' => true]);
        return $out;
    }

    /** Zápisy druhu, který vždy odkazuje na doklad, ale odkaz ani skupinu zaúčtování už nemají. @param list<int> $entries @return array<int,true> */
    private function detached(int $supplier, array $entries): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($entries)), 1000) as $chunk) {
            $q = $this->db->pdo()->prepare("SELECT e.id FROM journal_entries e WHERE e.supplier_id = ? AND e.id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ") AND e.source_id IS NULL AND e.source_type IN ('invoice', 'purchase_invoice')
                AND NOT EXISTS (SELECT 1 FROM journal_document_postings d WHERE d.supplier_id = e.supplier_id AND d.entry_id = e.id)");
            $q->execute([$supplier, ...$chunk]);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) $out[(int) $id] = true;
        }
        return $out;
    }

    /** Přiřazené náklady zdroje na smazaných řádcích, jejichž účet už v osnově není, podle čísla účtu z historie. @return array<int|string,int> */
    private function deletedAccounts(int $supplier, int $sourceId): array
    {
        $q = $this->db->pdo()->prepare("SELECT x.id, x.amount_cents FROM nonprofit_funding_work_allocations x
            LEFT JOIN journal_entry_lines l ON l.id = x.line_id AND l.supplier_id = x.supplier_id LEFT JOIN chart_of_accounts a ON a.supplier_id = x.supplier_id AND a.id = x.account_id
            WHERE x.supplier_id = ? AND x.source_id = ? AND x.status = 'active' AND l.id IS NULL AND a.id IS NULL");
        $q->execute([$supplier, $sourceId]);
        $snapshots = $this->linkSnapshots($supplier, $sourceId);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $cents) {
            $code = (string) ($snapshots[$id]['account_code'] ?? '');
            $out[$code] = ($out[$code] ?? 0) + (int) $cents;
        }
        return $out;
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
     *
     * @param ?array<string,mixed> $draft neuložený zdroj ({@see FundingWorkSources::draftParams()}), jinak platí uložené zdroje
     */
    private static function linksSql(string $kind, int $count, ?array $draft = null): string
    {
        $table = $kind === 'income' ? 'nonprofit_funding_work_incomes x FORCE INDEX (idx_nfwi_source)' : 'nonprofit_funding_work_allocations x FORCE INDEX (idx_nfwa_source)';
        $dimensioned = $draft === null ? null : (FundingWorkSources::fromDimensions($draft) ? 'TRUE' : 'FALSE');
        $source = $draft === null ? 'nonprofit_funding_work_sources' : FundingWorkSources::DRAFT_SQL;
        $snapshot = $kind === 'income' ? 'x.amount_cents' : 'x.line_amount_cents';
        $current = 'ROUND(IF(l.is_red_storno = 1, -l.amount, l.amount) * 100)' . ($kind === 'income' ? " * IF(l.side = 'debit' AND " . ($dimensioned ?? 'EXISTS(SELECT 1 FROM nonprofit_funding_work_conditions sc WHERE sc.supplier_id = s.supplier_id AND sc.source_id = s.id)') . ', -1, 1)' : '');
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
                ELSE COALESCE((" . FundingWorkLedger::problemSql($kind, $dimensioned) . "), $extra) END AS review_reason
            FROM $table
            JOIN $source s ON s.supplier_id = x.supplier_id AND s.id = x.source_id
            LEFT JOIN chart_of_accounts xa ON xa.supplier_id = x.supplier_id AND xa.id = x.account_id
            LEFT JOIN journal_entry_lines l ON l.id = x.line_id AND l.supplier_id = x.supplier_id
            LEFT JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
            LEFT JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = l.supplier_id
            LEFT JOIN dimension_types t ON t.supplier_id = x.supplier_id AND t.system_key = 'activity_kind'
            LEFT JOIN journal_entry_line_dimensions d FORCE INDEX (PRIMARY) ON d.line_id = l.id AND d.dimension_type_id = t.id
            $used
            WHERE x.supplier_id = ? AND x.status = 'active' AND x.source_id IN ($marks)";
    }

    /** Parametry k linksSql (u nákladů nejdřív součet přiřazení po řádcích). @param list<int> $sourceIds */
    private static function linksParams(string $kind, int $supplier, array $sourceIds): array
    {
        return $kind === 'income' ? [$supplier, ...$sourceIds] : [$supplier, $supplier, ...$sourceIds, $supplier, ...$sourceIds];
    }

    /** @param list<int> $sourceIds @return list<array<string,mixed>> */
    public function links(int $supplier, string $kind, array $sourceIds, ?int $page, int $size = self::PAGE): array
    {
        if ($sourceIds === []) return [];
        $sql = self::linksSql($kind, count($sourceIds)) . ' ORDER BY x.entry_date, x.id';
        if ($page !== null) $sql .= ' LIMIT ' . ($size + 1) . ' OFFSET ' . (($page - 1) * $size);
        $q = $this->db->pdo()->prepare($sql);
        $q->execute(self::linksParams($kind, $supplier, $sourceIds));
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $row = self::linkRow($r);
            $row['account_code'] = $r['snapshot_account_code'];
            $row['line'] = FundingWorkLedger::line($r, $kind);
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

    /**
     * Třídy důvodů nároku ve stálém pořadí. Důvod ručně navázaného řádku ({@see self::linksSql()}) znamená vazbu ke kontrole, proto vždy
     * blokuje převzetí do J6 i konečný výsledek.
     *
     * @param array<string,mixed> $reasons @return array<string,array{blocks:bool,open:bool}>
     */
    public static function rules(array $reasons): array
    {
        return array_intersect_key(FundingDimensionClaims::REASONS, $reasons) + array_map(static fn(): array => ['blocks' => true, 'open' => true], $reasons);
    }

    /** První důvod, který brání převzetí do J6; takový doklad je „ke kontrole“ v soupisce a nepočítá se do „Doloženo“. @param array<string,mixed> $reasons */
    public static function blocking(array $reasons): ?string
    {
        return array_key_first(array_filter(self::rules($reasons), static fn(array $rule): bool => $rule['blocks']));
    }

    private static function state(?string $reason): string
    {
        return match ($reason) { null => self::STATE_OK, 'removed' => self::STATE_REMOVED, 'reversed' => self::STATE_REVERSED, default => self::STATE_CHANGED };
    }

    /**
     * Seznam nároků 1 až 50 zdrojů období pro převzetí do J6: hlavičky s výnosy a proud nároků po dávkách. Zdroj z dimenzí dává
     * nárok za doklad a účet se skutečnými řádky deníku se znaménkem; částky na ně nerozděluje. Zdroj s vazbami dává nárok za vazbu.
     * Chybějící nebo zrušený zdroj je chyba. Snímek ani transakci neotevírá; aby hlavičky a proud patřily k sobě, vlastní je volající.
     *
     * @param array{id:int,starts_on:string,ends_on:string} $period @param list<int> $ids
     * @return array{sources:array<int,array<string,mixed>>,claims:\Generator<int,array<string,mixed>>}
     */
    public function handover(int $supplier, array $period, array $ids, bool $lock = false): array
    {
        if ($ids === [] || count($ids) > 50) throw new \InvalidArgumentException('Seznam nároků se čte pro 1 až 50 zdrojů.');
        $sources = $this->sources->rows($supplier, "s.period_id = ? AND s.status = 'active' AND s.id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')', [$period['id'], ...$ids], $lock);
        // Zdroj zrušený mezi náhledem a potvrzením nesmí ze seznamu zmizet tiše.
        if (array_diff($ids, array_keys($sources)) !== []) throw new FundingWorkException('funding_work_not_found', 'Zdroj nebyl nalezen, nebo je zrušený.', 404);
        $fromDimensions = array_keys(array_filter($sources, FundingWorkSources::fromDimensions(...)));
        $dimension = $fromDimensions === [] ? null : $this->dimension($supplier, $period, $lock);
        $totals = $this->totals($supplier, $sources, $dimension);
        $incomes = [];
        foreach ($this->links($supplier, 'income', array_keys($sources), null) as $row) {
            $incomes[$row['source_id']][] = ['line_id' => $row['line_id'], 'signed_cents' => $row['amount_cents'], 'date' => $row['entry_date'], 'state' => $row['state'], 'reason' => $row['review_reason']];
        }
        $out = [];
        foreach ($sources as $id => $source) {
            $out[$id] = array_intersect_key($source, array_flip(['id', 'row_version', 'kind', 'title', 'provider_id', 'provider_label', 'contract_ref', 'budget_cents', 'valid_from', 'valid_to', 'conditions', 'account_prefixes', 'action_account_prefixes', 'action_budget_cents', 'max_share_percent', 'budget_items']))
                + ['dimension_based' => FundingWorkSources::fromDimensions($source), 'totals' => $totals[$id], 'incomes' => $incomes[$id] ?? []];
        }
        return ['sources' => $out, 'claims' => (function () use ($supplier, $period, $sources, $fromDimensions, $dimension): \Generator {
            foreach (array_diff(array_keys($sources), $fromDimensions) as $id) yield from $this->linkClaims($supplier, $period, $id);
            if ($dimension !== null) yield from $dimension->claims($fromDimensions);
        })()];
    }

    /** Nákladové nároky jednoho zdroje ve tvaru {@see self::handover()}, bez hlavičky. @param array<string,mixed> $source @return \Generator<int,array<string,mixed>> */
    public function costs(int $supplier, array $period, array $source, ?FundingDimensionClaims $dimension): \Generator
    {
        return $dimension !== null && FundingWorkSources::fromDimensions($source) ? $dimension->claims([$source['id']]) : $this->linkClaims($supplier, $period, $source['id']);
    }

    /** Všechny nákladové vazby zdroje jedním dotazem. @return list<array{id:int,line_id:?int,cents:int,review:bool}> */
    public function linkAmounts(int $supplier, int $source): array
    {
        $q = $this->db->pdo()->prepare('SELECT z.id, z.line_id, z.amount_cents, z.review_reason FROM (' . self::linksSql('cost', 1) . ') z');
        $q->execute(self::linksParams('cost', $supplier, [$source]));
        return array_map(static fn(array $r): array => ['id' => (int) $r['id'], 'line_id' => $r['line_id'] === null ? null : (int) $r['line_id'], 'cents' => (int) $r['amount_cents'], 'review' => $r['review_reason'] !== null], $q->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Vazby zdroje ve tvaru nároku {@see FundingDimensionClaims::page()}, se stejným klíčem dokladu jako zdroje z dimenzí. */
    private function linkClaims(int $supplier, array $period, int $source): \Generator
    {
        $documents = FundingDimensionClaims::open($this->db, $this->dimensions, $supplier, $period, []);
        for ($page = 1; ; ++$page) {
            $links = $this->links($supplier, 'cost', [$source], $page, self::CLAIMS);
            // Smazaný zápis zná jen snímek vazby.
            $keys = $documents->keys(array_values(array_unique(array_column($links, 'entry_id'))));
            foreach ($links as $link) $keys[$link['entry_id']] ??= $link['entry_source_id'] === null ? 'entry:' . $link['entry_id'] : $link['entry_source_type'] . ':' . $link['entry_source_id'];
            $keys = $documents->invoices($keys);
            foreach (array_slice($links, 0, self::CLAIMS) as $link) {
                $line = $link['line'];
                $assigned = $link['state'] === self::STATE_OK ? $link['amount_cents'] : 0;
                yield ['source_id' => $source, 'key' => 'allocation:' . $link['id'], 'document_key' => $keys[$link['entry_id']],
                    'entry_id' => $link['entry_id'], 'date' => $link['entry_date'], 'account_id' => $link['account_id'], 'account_code' => $link['account_code'], 'net_cents' => $link['line_amount_cents'], 'claimed_cents' => $link['amount_cents'],
                    'origin' => 'link', 'allocation' => ['id' => $link['id'], 'row_version' => $link['row_version']], 'state' => $link['state'], 'reasons' => $link['review_reason'] === null ? [] : [$link['review_reason'] => $link['amount_cents']],
                    'lines' => $line === null ? [] : [['line_id' => $line['id'], 'entry_id' => $line['entry_id'], 'period_id' => $line['period_id'], 'date' => $line['date'], 'account_id' => $line['account_id'], 'signed_cents' => $line['amount_cents'], 'assigned_cents' => $assigned]],
                    'later_cents' => 0, 'later_lines' => []];
            }
            if (count($links) <= self::CLAIMS) return;
        }
    }

    /**
     * Otisky seznamů nároků ({@see self::handover()}): změní se s částkou, výnosem, řádkem, důvodem i jeho třídou, ne s názvem,
     * poznámkou nebo pořadím čtení.
     *
     * @param array{id:int,starts_on:string,ends_on:string} $period @param list<int> $ids @return array<int,string>
     */
    public function fingerprints(int $supplier, array $period, array $ids, bool $lock = false): array
    {
        ['sources' => $sources, 'claims' => $claims] = $this->handover($supplier, $period, $ids, $lock);
        $hash = static fn(mixed $data): string => hash('sha256', json_encode($data, JSON_THROW_ON_ERROR), true);
        $parts = [];
        foreach ($claims as $claim) {
            unset($claim['allocation'], $claim['document_entries']);
            if (isset($claim['exception'])) $claim['exception'] = [$claim['exception']['amount_cents'], $claim['exception']['action_cents'], $claim['exception']['unresolved_cents']];
            $parts[$claim['source_id']][] = $claim['key'] . $hash(['classes' => self::rules($claim['reasons'])] + $claim);
        }
        $out = [];
        foreach ($sources as $id => $source) {
            $groups = $parts[$id] ?? [];
            sort($groups, SORT_STRING);
            unset($source['title'], $source['row_version'], $source['provider_label'], $source['contract_ref'], $source['budget_items']);
            // Položky rozpočtu se promítnou svými limity a částkami; název ani pořadí na nároku nic nemění.
            foreach (['dimension', 'eligible'] as $block) if (isset($source['totals'][$block]['items'])) {
                $items = array_map(static fn(array $item): array => array_diff_key($item, ['title' => true]), $source['totals'][$block]['items']);
                sort($items);
                $source['totals'][$block]['items'] = $items;
            }
            $out[$id] = bin2hex($hash([bin2hex($hash($source)), bin2hex(hash('sha256', implode('', $groups), true))]));
        }
        ksort($out);
        return $out;
    }

    /**
     * Souhrny zdrojů nad stejným výpočtem stavu jako detail; vazby sčítá databáze. Zdroj z dimenzí má navíc blok `dimension`,
     * zdroj s vazbami a položkami rozpočtu blok `eligible` ve stejném tvaru.
     *
     * @param array<int,array<string,mixed>> $sources
     * @param ?FundingDimensionClaims $dimension null = náklady zdrojů z dimenzí se nepočítají a jejich pole jsou null, nikdy 0
     * @param ?array<int,list<string>> $index výstup: pořadí skupin zdrojů pro {@see FundingDimensionClaims::page()}
     */
    public function totals(int $supplier, array $sources, ?FundingDimensionClaims $dimension, ?array &$index = null): array
    {
        return $this->withDimensions($sources, $this->linkTotals($supplier, $sources), $dimension, $index);
    }

    /**
     * Souhrny z ručních vazeb a výnosů, bez nákladů z dimenzí.
     *
     * @param array<int,array<string,mixed>> $sources @param ?array<string,mixed> $draft jediný čtený zdroj, není-li uložený nebo se mění
     * @return array{totals:array<int,array<string,mixed>>,review:array<int,array<string,array{count:int,cents:int}>>,accounts:array<int,array<int|string,int>>} `accounts` = přiřazené náklady podle čísla účtu
     */
    public function linkTotals(int $supplier, array $sources, ?array $draft = null): array
    {
        $ids = array_keys($sources);
        $out = [];
        foreach ($sources as $id => $source) {
            $out[$id] = ['budget_cents' => $source['budget_cents'], 'received_cents' => 0, 'allocated_cents' => 0, 'documented_cents' => 0, 'remaining_cents' => $source['budget_cents'],
                'review_count' => 0, 'review_cents' => 0, 'income_count' => 0, 'allocation_count' => 0];
        }
        $incomeReview = $accounts = $unknown = [];
        if ($ids === []) return ['totals' => $out, 'review' => [], 'accounts' => []];
        // Zapnutí podmínek vazby na náklady odebere, upravený zdroj z dimenzí proto žádné nemá.
        foreach ($draft !== null && FundingWorkSources::fromDimensions($draft) ? ['income'] : ['income', 'cost'] as $kind) {
            $code = $kind === 'income' ? 'NULL' : 'COALESCE(z.line_account_code, z.snapshot_account_code)';
            $q = $this->db->pdo()->prepare('SELECT z.source_id, ' . $code . ' AS code, COUNT(*) AS cnt, SUM(z.amount_cents) AS total, SUM(IF(z.review_reason IS NULL, z.amount_cents, 0)) AS ok_cents,
                SUM(z.review_reason IS NOT NULL) AS review_cnt, SUM(IF(z.review_reason IS NULL, 0, z.amount_cents)) AS review_cents
                FROM (' . self::linksSql($kind, count($ids), $draft) . ') z GROUP BY z.source_id, code');
            $q->execute([...($draft === null ? [] : FundingWorkSources::draftParams($supplier, $draft)), ...self::linksParams($kind, $supplier, $ids)]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $t = &$out[(int) $r['source_id']];
                if ($kind === 'income') {
                    $t['income_count'] = (int) $r['cnt'];
                    $t['received_cents'] = (int) $r['ok_cents'];
                    if ((int) $r['review_cnt'] > 0) $incomeReview[(int) $r['source_id']]['income_review'] = ['count' => (int) $r['review_cnt'], 'cents' => (int) $r['review_cents']];
                } else {
                    if ($r['code'] !== null) $accounts[(int) $r['source_id']][$r['code']] = (int) $r['total'];
                    elseif ($sources[(int) $r['source_id']]['budget_items'] !== []) $unknown[] = (int) $r['source_id'];
                    $t['allocation_count'] += (int) $r['cnt'];
                    $t['allocated_cents'] += (int) $r['total'];
                    $t['documented_cents'] += (int) $r['ok_cents'];
                    $t['review_cents'] += (int) $r['review_cents'];
                    $t['remaining_cents'] -= (int) $r['total'];
                }
                $t['review_count'] += (int) $r['review_cnt'];
                unset($t);
            }
        }
        foreach ($unknown as $source) foreach ($this->deletedAccounts($supplier, $source) as $code => $cents) $accounts[$source][$code] = ($accounts[$source][$code] ?? 0) + $cents;
        return ['totals' => $out, 'review' => $incomeReview, 'accounts' => $accounts];
    }

    /**
     * Doplní náklady zdrojů z dimenzí a uznatelnou dotaci k {@see self::linkTotals()}; parametry jako {@see self::totals()}.
     *
     * @param array<int,array<string,mixed>> $sources @param array{totals:array<int,array<string,mixed>>,review:array<int,array<string,array{count:int,cents:int}>>,accounts:array<int,array<int|string,int>>} $links
     * @return array<int,array<string,mixed>>
     */
    public function withDimensions(array $sources, array $links, ?FundingDimensionClaims $dimension, ?array &$index = null): array
    {
        $index = [];
        ['totals' => $out, 'review' => $incomeReview, 'accounts' => $accounts] = $links;
        foreach ($sources as $id => $source) if ($source['budget_items'] !== [] && $source['status'] === 'active' && !FundingWorkSources::fromDimensions($source)) {
            $reasons = $incomeReview[$id] ?? [];
            $count = $out[$id]['review_count'] - ($reasons['income_review']['count'] ?? 0);
            if ($count > 0) $reasons['cost_review'] = ['count' => $count, 'cents' => $out[$id]['review_cents']];
            $out[$id]['eligible'] = self::eligible($source, $out[$id]['received_cents'], ['claimed_cents' => $out[$id]['allocated_cents'], 'action_cents' => null, 'accounts' => $accounts[$id] ?? [], 'reasons' => $reasons]);
        }
        $wanted = array_filter($sources, static fn(array $source): bool => FundingWorkSources::fromDimensions($source) && $source['status'] === 'active');
        if ($wanted === []) return $out;
        if ($dimension === null) {
            foreach ($wanted as $id => $_) $out[$id] = array_replace($out[$id], array_fill_keys(['allocated_cents', 'documented_cents', 'remaining_cents', 'allocation_count', 'dimension'], null));
            return $out;
        }
        $computed = $dimension->totals(array_keys($wanted), $index);
        foreach ($wanted as $id => $source) $out[$id] = self::dimensionTotals($source, $out[$id], $computed[$id], $incomeReview[$id] ?? []);
        return $out;
    }

    /**
     * Souhrn zdroje z dimenzí: čerpání je „hrazeno“ a zbývá nejméně nula, překročení se uvádí zvlášť.
     *
     * @param array<string,mixed> $computed {@see FundingDimensionClaims::totals()} @param array<string,array{count:int,cents:int}> $incomeReview
     */
    private static function dimensionTotals(array $source, array $totals, array $computed, array $incomeReview): array
    {
        $claimed = $computed['claimed_cents'];
        return array_replace($totals, ['allocated_cents' => $claimed, 'documented_cents' => $claimed - $computed['blocked_cents'], 'remaining_cents' => min($source['budget_cents'], max(0, $source['budget_cents'] - $claimed)),
            'allocation_count' => $computed['group_count'], 'dimension' => self::eligible($source, $totals['received_cents'], ['reasons' => $computed['reasons'] + $incomeReview] + $computed)]);
    }

    /**
     * Uznatelná dotace zdroje a co ji určilo. Limity položek rozpočtu se počítají až ze součtů zdroje, částek dokladů se netýkají.
     * K vrácení a k doplacení se počítá ze zaúčtovaného výnosu, jen když je výsledek konečný.
     *
     * @param array{claimed_cents:int,action_cents:?int,accounts:array<int|string,int>,reasons:array<string,array{count:int,cents:int}>} $computed `action_cents` null = zdroj náklady akce nezná
     * @return array<string,mixed>
     */
    private static function eligible(array $source, int $received, array $computed): array
    {
        $items = $source['budget_items'] === [] ? [] : FundingClaimMath::items($source['budget_cents'], $source['budget_items'], $computed['accounts']);
        $eligible = FundingClaimMath::eligible($source['budget_cents'], $source['max_share_percent'], $source['action_budget_cents'], $computed['action_cents'], $items['limited_cents'] ?? $computed['claimed_cents']);
        $rules = self::rules($computed['reasons']);
        $final = !in_array(true, array_column($rules, 'open'), true);
        $difference = $received - $eligible['cents'];
        return ['claimed_cents' => $computed['claimed_cents'], 'action_cents' => $computed['action_cents'], 'eligible_cents' => $eligible['cents'], 'share_cents' => $eligible['share_cents'], 'decided_by' => $eligible['decided_by'],
            'exceeded_cents' => max(0, $computed['claimed_cents'] - $source['budget_cents']),
            'return_cents' => $final ? max(0, $difference) : null, 'pay_cents' => $final ? max(0, -$difference) : null,
            'final' => $final, 'blocked' => in_array(true, array_column($rules, 'blocks'), true),
            'reasons' => self::reasonRows($computed['reasons'])] + $items;
    }

    /** Důvody ve stálém pořadí s třídou. @param array<string,array{count:int,cents:int}> $reasons @return list<array{code:string,class:string,open:bool,count:int,cents:int}> */
    private static function reasonRows(array $reasons): array
    {
        $out = [];
        foreach (FundingDimensionClaims::REASONS as $code => $rule) if (isset($reasons[$code])) $out[] = ['code' => $code, 'class' => $rule['blocks'] ? 'blokuje' : 'upozorneni', 'open' => $rule['open']] + $reasons[$code];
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
