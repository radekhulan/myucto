<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Http\IsoDate;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\WarehouseRepository;
use MyInvoice\Service\Accounting\PostingService;
use PDO;

final class StockDatedCostAdjustment
{
    public function __construct(
        private readonly Connection $db,
        private readonly AccountingPeriodRepository $periods,
        private readonly PostingService $posting,
        private readonly StockFifoAccountingService $fifo,
        private readonly StockFifoBookValuation $book,
        private readonly StockAccountingPosting $stockPosting,
        private readonly WarehouseRepository $warehouses,
        private readonly StockWarehouseAnalytics $analytics,
    ) {}

    public function dateAvailable(int $supplierId, string $date, bool $currentRead = false): bool
    {
        $pdo = $this->db->pdo();
        $period = $currentRead ? $this->periods->findForDateForUpdate($supplierId, $date) : $this->periods->findForDate($supplierId, $date);
        return $period !== null && $period['status'] === 'open' && $period['approved_at'] === null
            && StockAccountingMethod::isA($pdo, $supplierId, $date, $currentRead)
            && StockAccountingFeatures::enabled($pdo, $supplierId, 'settlements')
            && ($this->posting->currentLockedUntil($supplierId) ?? '') < $date;
    }

    public function requiresDatedCost(int $supplierId, array $doc): bool
    {
        $pdo = $this->db->pdo();
        $period = $pdo->inTransaction() ? $this->periods->findForDateForUpdate($supplierId, $doc['doc_date'])
            : $this->periods->findForDate($supplierId, $doc['doc_date']);
        if (($period !== null && ($period['status'] !== 'open' || $period['approved_at'] !== null))
            || ($this->posting->currentLockedUntil($supplierId) ?? '') >= $doc['doc_date']) {
            return true;
        }
        $query = $pdo->prepare('SELECT 1 FROM stock_dated_cost_adjustments WHERE supplier_id = ? AND document_id = ? LIMIT 1');
        $query->execute([$supplierId, (int) $doc['id']]);
        return $query->fetchColumn() !== false || $this->book->hasDependentTaxAssessment($supplierId, (int) $doc['id'], $doc['doc_date']);
    }

    public function priceCreditLineage(int $supplierId, string $date, array $lines): array
    {
        if (!$this->db->pdo()->inTransaction() || !$this->dateAvailable($supplierId, $date, true)) {
            throw new StockException('stock_dated_cost_period', 'Zvolte datum v otevřeném nezamčeném období způsobu A.', 409);
        }
        $start = $this->fifo->lockForMovement($supplierId, $date);
        $lineage = $this->book->datedCostLineage($supplierId, $lines, min(array_column($lines, 'doc_date')), $date, $start);
        foreach ($lines as $id => $line) {
            $shares = $lineage['parts'][$id] ?? [];
            self::verifyShares($shares, $line);
            $remaining = '0';
            $eligible = [];
            foreach ($shares as $share) {
                if ($share['purpose'] === 'supplier_return') {
                    continue;
                }
                $eligible[] = $share;
                $remaining = bcadd($remaining, $share['quantity_t'], 9);
            }
            if (bccomp($remaining, '0', 9) <= 0) {
                throw new StockException('stock_match_ineligible', 'Celé množství této příjemky se vrátilo dodavateli. Vyberte jinou příjemku nebo spárujte fyzickou vratku.', 409);
            }
            $lineage['parts'][$id] = $eligible;
            $lineage['eligible'][$id] = $remaining;
        }
        return $lineage;
    }

    public function plan(int $supplierId, array $doc, string $date, array $components, ?array $reverse = null,
        ?array $creditLineage = null): array
    {
        $pdo = $this->db->pdo();
        if (!$pdo->inTransaction()) {
            throw new \LogicException('Plán dodatečného ocenění zásob vyžaduje transakci.');
        }
        if (IsoDate::isValid($date)) {
            StockFifoAccountingService::lockSupplierForStock($pdo, $supplierId, $date, requireExclusive: true);
        }
        if (!IsoDate::isValid($date) || $date < $doc['doc_date'] || ($reverse !== null && $date < $reverse['correction_date'])
            || !$this->dateAvailable($supplierId, $date, true)
            || !StockAccountingMethod::isA($pdo, $supplierId, $doc['doc_date'], currentRead: true)) {
            throw new StockException('stock_dated_cost_period', 'Zvolte datum v otevřeném nezamčeném období způsobu A, nejdříve k datu zdrojového dokladu.', 409);
        }
        StockAccountingFeatures::assertNoPlannedB($pdo, $supplierId, $date);
        $start = $this->fifo->lockForMovement($supplierId, $date);
        $history = $pdo->prepare('SELECT stock_history_locked_until FROM supplier WHERE id = ? LOCK IN SHARE MODE');
        $history->execute([$supplierId]);
        $historyUntil = $history->fetchColumn();
        if (is_string($historyUntil) && $historyUntil >= $date) {
            throw new StockException('stock_history_locked', 'Datum ocenění zasahuje do převzaté historie skladu.', 409);
        }
        $this->analytics->guardHistory($supplierId, $date);
        $sourceLines = array_column($components, 'line', 'line_id');
        $sourceItems = array_values(array_unique(array_map('intval', array_column($sourceLines, 'stock_item_id'))));
        $reverseId = $reverse === null ? null : (int) $reverse['adjustment_id'];
        $modernReversal = $reverseId !== null && $this->hasBreakdown($supplierId, $reverseId);
        if ($modernReversal && count($sourceLines) !== 1) {
            throw new StockException('stock_dated_cost_lineage', 'Storno musí určit konkrétní zdrojový řádek původní opravy.', 409);
        }
        $lineage = $reverse === null || $modernReversal
            ? ($creditLineage ?? $this->book->datedCostLineage($supplierId, $sourceLines, $doc['doc_date'], $date, $start))
            : ['parts' => [], 'items' => []];
        $items = array_values(array_unique([...$sourceItems, ...$lineage['items']]));
        self::assertCanChange($pdo, $supplierId, $date, $items);
        foreach ($components as &$component) {
            $lineId = $component['line_id'];
            $shares = $lineage['parts'][$lineId] ?? [];
            if ($reverse === null) {
                $parts = $creditLineage === null
                    ? self::allocate($shares, $component['line'], $component['amount'])
                    : self::distribute($shares, $creditLineage['eligible'][$lineId], $component['amount']);
            } elseif ($modernReversal) {
                $difference = $this->book->reverseDatedDistribution($supplierId, $reverse['correction_date'],
                    $date, $items, $start, $reverseId);
                $parts = $this->reversalParts($supplierId, $difference, $shares);
            } else {
                $parts = $this->legacyReversalParts($supplierId, $doc, $component, $date, $start, $reverse);
            }
            if (array_sum(array_column($parts, 'amount_c')) !== $component['amount']) {
                throw new StockException('stock_dated_cost_lineage', 'Rozdělení ocenění nevypořádá celý cenový rozdíl.', 409);
            }
            $component['parts'] = $parts;
        }
        unset($component);

        $rows = $this->stockPosting->datedCostLines($supplierId, $date, $components);
        $breakdown = [];
        $stock = 0;
        $expense = 0;
        foreach ($components as $component) {
            foreach ($component['parts'] as $part) {
                $breakdown[] = $part + [
                    'source_line_id' => $component['line_id'],
                    'quantity' => bcdiv($part['quantity_t'], (string) StockValuation::QTY_SCALE, 12),
                    'amount' => StockValuation::cToDecimal($part['amount_c']),
                    'entry_date' => $date,
                ];
                if ($part['kind'] === 'expense') {
                    $expense += $part['amount_c'];
                } else {
                    $stock += $part['amount_c'];
                }
            }
        }
        $this->book->guardDatedBalances($supplierId, $date, $items, $start, $breakdown);
        $fingerprint = hash('sha256', json_encode([$doc['id'], $date, $reverseId, $breakdown, $rows], JSON_THROW_ON_ERROR));
        $breakdown = $this->describe($supplierId, $breakdown);
        return compact('date', 'start', 'items', 'sourceLines', 'breakdown', 'rows', 'stock', 'expense', 'fingerprint', 'reverseId');
    }

    public static function allocate(array $shares, array $line, int $amount): array
    {
        return self::distribute($shares, self::verifyShares($shares, $line), $amount);
    }

    private static function verifyShares(array $shares, array $line): string
    {
        $quantity = (string) StockValuation::qtyToT($line['qty']);
        $traced = '0';
        foreach ($shares as $share) {
            $traced = bcadd($traced, $share['quantity_t'], 9);
        }
        if ($shares === [] || bccomp($quantity, $traced, 9) !== 0) {
            throw new StockException('stock_dated_cost_lineage', 'Část původního množství nelze doložit skladovým pohybem.', 409,
                ['source_line_id' => (int) $line['id']]);
        }
        return $quantity;
    }

    private static function distribute(array $shares, string $quantity, int $amount): array
    {
        $parts = [];
        $unallocated = $amount;
        $last = array_key_last($shares);
        foreach ($shares as $index => $share) {
            $part = $index === $last ? $unallocated
                : (int) bcdiv(bcmul((string) $amount, $share['quantity_t'], 12), $quantity, 0);
            $parts[] = $share + ['amount_c' => $part];
            $unallocated -= $part;
        }
        return $parts;
    }

    private function hasBreakdown(int $supplierId, int $id): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT 1 FROM stock_dated_cost_breakdown WHERE supplier_id = ? AND adjustment_id = ? LIMIT 1');
        $stmt->execute([$supplierId, $id]);
        return $stmt->fetchColumn() !== false;
    }

    private function reversalParts(int $supplierId, array $difference, array $shares): array
    {
        $parts = [];
        foreach ($shares as $share) {
            $key = self::partKey($share);
            if (isset($parts[$key])) {
                $parts[$key]['quantity_t'] = bcadd($parts[$key]['quantity_t'], $share['quantity_t'], 9);
            } else {
                $parts[$key] = $share;
            }
        }
        $reversed = [];
        foreach ($difference['stock'] as $key => $delta) {
            $target = $parts[$key] ?? null;
            if ($target === null) {
                throw new StockException('stock_dated_cost_lineage', 'Zůstatek cenové opravy nelze při stornu přiřadit k doloženému pohybu.', 409);
            }
            $reversed[] = $target + ['amount_c' => $delta];
        }
        $missing = [];
        foreach ($difference['expenses'] as $key => $delta) {
            [$id, $basisLine, $basisWarehouse] = array_map('intval', explode(':', $key));
            if (isset($parts["issue:$key"])) {
                $reversed[] = $parts["issue:$key"] + ['amount_c' => $delta];
                continue;
            }
            $missing[$id][] = compact('basisLine', 'basisWarehouse', 'delta');
        }
        if ($missing !== []) {
            $stmt = $this->db->pdo()->prepare('SELECT l.id AS target_line_id, l.document_id AS target_document_id,
                l.stock_item_id, d.warehouse_id, i.item_type, COALESCE(l.accounting_purpose, d.accounting_purpose) AS purpose,
                l.accounting_posting_plan AS posting_plan
                FROM stock_document_lines l
                JOIN stock_documents d ON d.supplier_id = l.supplier_id AND d.id = l.document_id
                JOIN stock_items i ON i.supplier_id = l.supplier_id AND i.id = l.stock_item_id
                WHERE l.supplier_id = ? AND l.id IN (' . implode(',', array_fill(0, count($missing), '?')) . ')');
            $stmt->execute([$supplierId, ...array_keys($missing)]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                foreach ($missing[$row['target_line_id']] as $part) {
                    $reversed[] = $row + ['kind' => 'expense', 'quantity_t' => '0',
                        'basis_line_id' => $part['basisLine'], 'basis_warehouse_id' => $part['basisWarehouse'], 'amount_c' => $part['delta']];
                }
            }
        }
        return $reversed;
    }

    private static function partKey(array $part): string
    {
        $basis = $part['basis_line_id'] . ':' . $part['basis_warehouse_id'];
        return $part['kind'] === 'expense'
            ? 'issue:' . $part['target_line_id'] . ':' . $basis
            : $part['warehouse_id'] . ':' . $part['stock_item_id'] . ':' . $basis;
    }

    private function legacyReversalParts(int $supplierId, array $doc, array $component, string $date, ?string $start, array $reverse): array
    {
        $line = $component['line'];
        $item = (int) $line['stock_item_id'];
        $parts = [];
        $balances = $this->book->remainingDatedValue($supplierId, $item, $reverse['correction_date'], $date, $start, (int) $reverse['adjustment_id']);
        $target = [
            'stock_item_id' => $item, 'item_type' => $line['item_type'], 'posting_plan' => null,
            'basis_line_id' => 0, 'basis_warehouse_id' => 0, 'quantity_t' => '0',
        ];
        foreach ($balances as $warehouse => $amount) {
            $parts[] = $target + ['kind' => 'stock', 'purpose' => 'receipt', 'warehouse_id' => $warehouse,
                'target_document_id' => (int) $doc['id'], 'target_line_id' => $component['line_id'], 'amount_c' => $amount];
        }
        $remaining = $component['amount'] - array_sum($balances);
        if ($remaining !== 0) {
            $parts[] = $target + [
                'kind' => 'expense', 'purpose' => $line['item_type'] === 'goods' ? 'sale' : 'consumption',
                'warehouse_id' => (int) $doc['warehouse_id'], 'target_document_id' => null, 'target_line_id' => null, 'amount_c' => $remaining,
            ];
        }
        return $parts;
    }

    public static function breakdown(array $plan): array
    {
        $keys = array_flip(['source_line_id', 'target_document_id', 'target_line_id', 'warehouse_id', 'stock_item_id',
            'kind', 'purpose', 'quantity', 'amount', 'account_code', 'counter_account_code', 'entry_date',
            'target_doc_number', 'sku', 'item_name', 'warehouse_name']);
        return array_map(static fn (array $part): array => array_intersect_key($part, $keys), $plan['breakdown'] ?? []);
    }

    private function describe(int $supplierId, array $parts): array
    {
        if ($parts === []) {
            return [];
        }
        $keys = array_flip(['target_document_id', 'warehouse_id', 'stock_item_id']);
        $refs = array_map(static fn (array $row): array => array_intersect_key($row, $keys), $parts);
        $stmt = $this->db->pdo()->prepare("SELECT d.doc_number AS target_doc_number, i.sku, i.name AS item_name, w.name AS warehouse_name
            FROM JSON_TABLE(?, '$[*]' COLUMNS (pos FOR ORDINALITY, document_id BIGINT PATH '$.target_document_id',
                warehouse_id BIGINT PATH '$.warehouse_id', item_id BIGINT PATH '$.stock_item_id')) p
            LEFT JOIN stock_items i ON i.supplier_id = ? AND i.id = p.item_id
            LEFT JOIN warehouses w ON w.supplier_id = ? AND w.id = p.warehouse_id
            LEFT JOIN stock_documents d ON d.supplier_id = ? AND d.id = p.document_id ORDER BY p.pos");
        $stmt->execute([json_encode($refs, JSON_THROW_ON_ERROR), $supplierId, $supplierId, $supplierId]);
        return array_map(static fn (array $part, array $description): array => $part + $description,
            $parts, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function apply(int $supplierId, array $doc, array $plan, ?int $actorId, ?int $matchId = null): ?int
    {
        if (($plan['breakdown'] ?? []) === []) {
            return null;
        }
        $pdo = $this->db->pdo();
        if (!$pdo->inTransaction()) {
            throw new \LogicException('Zaúčtování dodatečného ocenění zásob vyžaduje transakci.');
        }
        $date = $plan['date'];
        $pdo->prepare('INSERT INTO stock_dated_cost_adjustments
            (supplier_id, document_id, match_id, entry_date, amount, reverse_adjustment_id, journal_required)
            VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([
                $supplierId, $doc['id'], $matchId, $date, StockValuation::cToDecimal($plan['stock'] + $plan['expense']), $plan['reverseId'],
                (int) ($plan['rows'] !== []),
            ]);
        $id = (int) $pdo->lastInsertId();
        $payload = [];
        $warehouses = [];
        $guardedItems = [];
        foreach ($plan['breakdown'] as $part) {
            if ($part['kind'] === 'expense' || $part['amount_c'] === 0) {
                continue;
            }
            $warehouse = $part['warehouse_id'];
            $item = $part['stock_item_id'];
            $source = $part['source_line_id'];
            $basis = $part['basis_line_id'];
            $basisWarehouse = $part['basis_warehouse_id'];
            $key = "$source:$item:$warehouse:$basis:$basisWarehouse";
            $payload[$key] ??= compact('source', 'item', 'warehouse', 'basis', 'basisWarehouse') + ['amount' => 0];
            $payload[$key]['amount'] += $part['amount_c'];
            $warehouses[$warehouse] = $warehouse;
            $guardedItems[$item] = true;
        }
        foreach (array_diff($plan['items'], array_keys($guardedItems)) as $item) {
            $payload[] = ['source' => array_key_first($plan['sourceLines']), 'item' => $item,
                'warehouse' => (int) $doc['warehouse_id'], 'basis' => 0, 'basisWarehouse' => 0, 'amount' => 0];
        }
        if ($warehouses !== []) {
            $this->warehouses->lockForStockOperation($supplierId, array_values($warehouses));
            $counting = $pdo->prepare("SELECT 1 FROM stock_takes WHERE supplier_id = ? AND status IN ('preparing','counting') AND warehouse_id IN ("
                . implode(',', array_fill(0, count($warehouses), '?')) . ') LIMIT 1 FOR UPDATE');
            $counting->execute([$supplierId, ...array_values($warehouses)]);
            if ($counting->fetchColumn() !== false) {
                throw new StockException('stock_take_in_progress', 'Před změnou ocenění dokončete probíhající inventuru.', 409);
            }
        }
        $pdo->prepare("INSERT INTO stock_dated_cost_parts
            (adjustment_id, supplier_id, source_line_id, stock_item_id, warehouse_id, basis_line_id, basis_warehouse_id, entry_date, amount)
            SELECT ?, ?, parts.source_id, parts.item_id, parts.warehouse_id, parts.basis_id, parts.basis_warehouse_id, ?, parts.amount / 100
              FROM JSON_TABLE(?, '$[*]' COLUMNS (source_id BIGINT PATH '$.source', item_id BIGINT PATH '$.item',
                  warehouse_id BIGINT PATH '$.warehouse', basis_id BIGINT PATH '$.basis',
                  basis_warehouse_id BIGINT PATH '$.basisWarehouse', amount BIGINT PATH '$.amount')) parts")
            ->execute([$id, $supplierId, $date, json_encode(array_values($payload), JSON_THROW_ON_ERROR)]);
        $pdo->prepare("INSERT INTO stock_dated_cost_breakdown
            (adjustment_id, supplier_id, source_line_id, target_document_id, target_line_id, warehouse_id, stock_item_id,
             kind, purpose, quantity, amount, account_code, counter_account_code, entry_date, basis_line_id, basis_warehouse_id)
            SELECT ?, ?, p.source_line_id, p.target_document_id, p.target_line_id, p.warehouse_id, p.stock_item_id,
                   p.kind, p.purpose, p.qty, p.amount, p.account_code, p.counter_account_code, ?, p.basis_line_id, p.basis_warehouse_id
              FROM JSON_TABLE(?, '$[*]' COLUMNS (
                   source_line_id BIGINT PATH '$.source_line_id', target_document_id BIGINT PATH '$.target_document_id',
                   target_line_id BIGINT PATH '$.target_line_id', warehouse_id BIGINT PATH '$.warehouse_id',
                   stock_item_id BIGINT PATH '$.stock_item_id', kind VARCHAR(10) COLLATE utf8mb4_unicode_ci PATH '$.kind', purpose VARCHAR(30) COLLATE utf8mb4_unicode_ci PATH '$.purpose',
                   qty DECIMAL(29,12) PATH '$.quantity', amount DECIMAL(17,2) PATH '$.amount', account_code VARCHAR(30) COLLATE utf8mb4_unicode_ci PATH '$.account_code',
                   counter_account_code VARCHAR(30) COLLATE utf8mb4_unicode_ci PATH '$.counter_account_code', basis_line_id BIGINT PATH '$.basis_line_id',
                   basis_warehouse_id BIGINT PATH '$.basis_warehouse_id')) p")
            ->execute([$id, $supplierId, $date, json_encode($plan['breakdown'], JSON_THROW_ON_ERROR)]);
        if ($plan['rows'] !== []) {
            $entryId = $this->stockPosting->postDatedCost($supplierId, $date, $doc, $plan['rows'], $actorId);
            $pdo->prepare('UPDATE stock_dated_cost_adjustments SET journal_entry_id = ? WHERE supplier_id = ? AND id = ?')
                ->execute([$entryId, $supplierId, $id]);
        }
        $changed = $plan['start'] === null
            ? $this->book->revalueAverage($supplierId, $date, $plan['items'])
            : $this->book->revalue($supplierId, $plan['start'], $date, $plan['items']);
        $this->stockPosting->synchronize($supplierId, $changed, $actorId);
        return $id;
    }

    public static function assertCanChange(PDO $pdo, int $supplierId, string $date, array $items, bool $includingDay = false): void
    {
        if ($items === []) {
            return;
        }
        $in = implode(',', array_fill(0, count($items), '?'));
        $operator = $includingDay ? '>=' : '>';
        $stmt = $pdo->prepare("SELECT 1 FROM stock_dated_cost_parts WHERE supplier_id = ? AND stock_item_id IN ($in)
            AND entry_date $operator ? LIMIT 1 LOCK IN SHARE MODE");
        $stmt->execute([$supplierId, ...$items, $date]);
        if ($stmt->fetchColumn() !== false) {
            throw new StockException('stock_dated_cost_history', 'Starší pohyb by mohl změnit již zaúčtovanou dodatečnou hodnotu zásob.', 409);
        }
    }
}
