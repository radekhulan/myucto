<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\StockValuationSnapshotRepository;
use PDO;

final class StockFifoBookValuation
{
    public function __construct(
        private readonly Connection $db,
        private readonly StockLevelService $levels,
        private readonly StockValuationSnapshotRepository $snapshots,
    ) {}

    /** @param list<int> $items */
    public function opening(int $supplierId, string $start, array $items = [], ?int $omittedAdjustment = null): array
    {
        $filter = $items === [] ? '' : ' AND l.stock_item_id IN (' . self::placeholders($items) . ')';
        $exclude = $omittedAdjustment === null ? '' : ' AND l.adjustment_id <> ?';
        $statement = $this->db->pdo()->prepare("WITH legs AS (
            SELECT d.warehouse_id, d.warehouse_to_id, d.doc_type, l.stock_item_id, l.qty, l.value_total
              FROM stock_document_lines l JOIN stock_documents d ON d.id = l.document_id AND d.supplier_id = l.supplier_id
             WHERE l.supplier_id = ? AND l.doc_date < ? AND d.status IN ('posted','reversed')
               AND NOT (d.doc_type = 'transfer' AND d.warehouse_id = d.warehouse_to_id) $filter
        ), changes AS (
            SELECT warehouse_id, stock_item_id, IF(doc_type = 'receipt', qty, -qty) AS qty,
                   IF(doc_type = 'receipt', value_total, -value_total) AS value_czk FROM legs
            UNION ALL
            SELECT warehouse_to_id, stock_item_id, qty, value_total FROM legs WHERE doc_type = 'transfer'
            UNION ALL
            SELECT warehouse_id, stock_item_id, 0, amount FROM stock_dated_cost_parts l
             WHERE l.supplier_id = ? AND l.entry_date < ? $filter $exclude
        )
        SELECT warehouse_id, stock_item_id, SUM(qty) AS qty, SUM(value_czk) AS value_czk FROM changes
         GROUP BY warehouse_id, stock_item_id HAVING qty <> 0 OR value_czk <> 0");
        $statement->execute([$supplierId, $start, ...$items, $supplierId, $start, ...$items,
            ...($omittedAdjustment === null ? [] : [$omittedAdjustment])]);
        return array_map(static fn (array $row): array => [
            'warehouse_id' => (int) $row['warehouse_id'], 'stock_item_id' => (int) $row['stock_item_id'],
            'quantity_t' => StockValuation::qtyToT((string) $row['qty']),
            'value_c' => StockValuation::valueToC((string) $row['value_czk']),
        ], $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    public function hasMovementsFrom(int $supplierId, string $start): bool
    {
        $statement = $this->db->pdo()->prepare("SELECT 1 FROM stock_documents
            WHERE supplier_id = ? AND status IN ('posted','reversed') AND doc_date >= ?
              AND NOT (doc_type = 'transfer' AND warehouse_id = warehouse_to_id) LIMIT 1");
        $statement->execute([$supplierId, $start]);
        return $statement->fetchColumn() !== false;
    }

    public function hasLaterMovements(int $supplierId, string $date, array $items, bool $opening = false): bool
    {
        $in = self::placeholders($items);
        $dateOperator = $opening ? '>=' : '>';
        $excludeOpening = $opening ? " AND (d.accounting_purpose IS NULL OR d.accounting_purpose <> 'opening')" : '';
        $stmt = $this->db->pdo()->prepare("SELECT 1 FROM stock_document_lines l
            JOIN stock_documents d ON d.supplier_id = l.supplier_id AND d.id = l.document_id
            WHERE l.supplier_id = ? AND l.doc_date $dateOperator ? AND l.stock_item_id IN ($in)
              AND d.status IN ('posted', 'reversed') AND NOT (d.doc_type = 'transfer' AND d.warehouse_id = d.warehouse_to_id)
              $excludeOpening LIMIT 1");
        $stmt->execute([$supplierId, $date, ...$items]);
        return $stmt->fetchColumn() !== false;
    }

    /** @param array<int,int> $returnSources */
    public function rememberSources(int $supplierId, int $documentId, array $returnSources, ?int $assemblyIssueId): void
    {
        $pdo = $this->db->pdo();
        if ($returnSources !== []) {
            $links = [];
            foreach ($returnSources as $lineId => $sourceId) {
                $links[] = ['line_id' => $lineId, 'source_id' => $sourceId];
            }
            $stmt = $pdo->prepare("UPDATE stock_document_lines l
                JOIN JSON_TABLE(?, '$[*]' COLUMNS(line_id BIGINT PATH '$.line_id', source_id BIGINT PATH '$.source_id')) j ON j.line_id = l.id
                SET l.fifo_return_issue_line_id = j.source_id WHERE l.supplier_id = ? AND l.document_id = ?");
            $stmt->execute([json_encode($links, JSON_THROW_ON_ERROR), $supplierId, $documentId]);
        }
        if ($assemblyIssueId !== null) {
            $stmt = $pdo->prepare('UPDATE stock_documents SET fifo_assembly_issue_document_id = ? WHERE supplier_id = ? AND id = ?');
            $stmt->execute([$assemblyIssueId, $supplierId, $documentId]);
        }
    }

    /** @param list<int> $items */
    public function revalue(int $supplierId, string $start, string $changedOn, array $items = []): array
    {
        if (!$this->db->pdo()->inTransaction()) {
            throw new \LogicException('Účetní přepočet FIFO vyžaduje transakci.');
        }
        $plan = $this->calculate($supplierId, $start, $changedOn, $items, true);
        $this->persist($supplierId, $start, $changedOn, $plan['items'], $plan['locked'], $plan['changes'],
            $plan['allocations'], $plan['balances'], $plan['pairs']);
        return $plan['documents'];
    }

    /** @param list<int> $items */
    public function revalueAverage(int $supplierId, string $changedOn, array $items): array
    {
        $pdo = $this->db->pdo();
        if (!$pdo->inTransaction()) {
            throw new \LogicException('Účetní přepočet klouzavého průměru vyžaduje transakci.');
        }
        $items = $this->relatedItems($supplierId, $changedOn, $items);
        $start = $this->averageReturnReplayStart($supplierId, $changedOn, $items);
        $replay = new StockVapAccountingReplay($this->opening($supplierId, $start, $items));
        $locked = $this->lockedPeriods($supplierId, $changedOn, true);
        $issueSources = [];
        $fulfillmentSources = $this->fulfillmentSources($supplierId, $start, $items);
        $documents = [];
        $changes = [];
        $pairs = [];
        foreach ($this->withDatedCosts($supplierId, $start, $items, average: true) as $row) {
            if (isset($row['adjustment_id'])) {
                $warehouse = (int) $row['warehouse_id'];
                $item = (int) $row['stock_item_id'];
                $replay->adjustValue($warehouse, $item, StockValuation::valueToC($row['amount']));
                if ($row['entry_date'] >= $changedOn) {
                    $pairs["$warehouse:$item"] = ['warehouse_id' => $warehouse, 'stock_item_id' => $item];
                }
                continue;
            }
            $lineId = (int) $row['id'];
            $item = (int) $row['stock_item_id'];
            $warehouse = (int) $row['warehouse_id'];
            $date = $row['doc_date'];
            $type = $row['doc_type'];
            $returnSources = self::returnSources($row, $issueSources, $fulfillmentSources);
            if ($type === 'issue' && $row['invoice_id'] !== null && $row['has_return_source']) {
                $issueSources[(int) $row['invoice_id']][$item][$warehouse][] = $lineId;
            }
            $fixed = $date < $changedOn;
            $value = $replay->apply($row, $returnSources, $fixed);
            if ($fixed) {
                continue;
            }
            $pairs[$warehouse . ':' . $item] = ['warehouse_id' => $warehouse, 'stock_item_id' => $item];
            if ($type === 'transfer') {
                $target = (int) $row['warehouse_to_id'];
                $pairs[$target . ':' . $item] = ['warehouse_id' => $target, 'stock_item_id' => $item];
            }
            if ($value === StockValuation::valueToC($row['value_total'])) {
                continue;
            }
            self::guardChangeDate($date, $changedOn, $locked);
            $documents[(int) $row['document_id']] = (int) $row['document_id'];
            $quantity = StockValuation::qtyToT($row['qty']);
            $extra = $type === 'receipt' ? StockValuation::valueToC($row['extra_cost']) : 0;
            $changes[$lineId] = [
                'value' => StockValuation::cToDecimal($value),
                'unit' => StockValuation::microToDecimal(StockValuation::avgUnitCostMicro($quantity, $value - $extra)),
                'receipt_cost' => null,
            ];
        }
        $this->writeChanges($supplierId, $changes);
        $this->writeBalances($supplierId, $start, $changedOn, $items, $replay->balances(), $pairs);
        return array_values($documents);
    }

    private static function returnSources(array $row, array $issueSources, array $fulfillmentSources): ?array
    {
        if ($row['doc_type'] !== 'receipt') {
            return null;
        }
        $source = $row['fifo_return_issue_line_id'] ?? $fulfillmentSources[(int) $row['document_id']][(int) $row['line_no']] ?? null;
        if ($source !== null) {
            return (int) $source > 0 ? [(int) $source] : [];
        }
        if (in_array($row['origin'], ['invoice', 'credit_note'], true)) {
            $warehouses = $issueSources[(int) $row['parent_invoice_id']][(int) $row['stock_item_id']] ?? [];
            $warehouse = (int) $row['warehouse_id'];
            $local = $warehouses[$warehouse] ?? [];
            if ($row['accounting_purpose'] !== 'customer_return') {
                return $local;
            }
            unset($warehouses[$warehouse]);
            return array_merge($local, ...array_values($warehouses));
        }
        return $row['accounting_purpose'] === 'customer_return' ? [] : null;
    }

    private function historicalReturns(int $supplierId, string $fifoStart, array $items): array
    {
        $filter = $items === [] ? '' : ' AND l.stock_item_id IN (' . self::placeholders($items) . ')';
        $stmt = $this->db->pdo()->prepare("SELECT 1 FROM stock_document_lines l
            JOIN stock_documents d ON d.supplier_id = l.supplier_id AND d.id = l.document_id
            WHERE l.supplier_id = ? AND l.doc_date >= ? AND d.status = 'posted' AND d.accounting_purpose = 'customer_return'
                $filter LIMIT 1");
        $stmt->execute([$supplierId, $fifoStart, ...$items]);
        if ($stmt->fetchColumn() === false) {
            return [[], []];
        }
        $start = $this->averageReturnReplayStart($supplierId, $fifoStart, $items);
        if ($start === $fifoStart) {
            return [[], []];
        }
        $replay = new StockVapAccountingReplay($this->opening($supplierId, $start, $items));
        $issueSources = [];
        $fulfillmentSources = $this->fulfillmentSources($supplierId, $start, $items, $fifoStart);
        foreach ($this->movements($supplierId, $start, $items, average: true, before: $fifoStart) as $row) {
            if ($row['doc_type'] === 'issue' && $row['invoice_id'] !== null && $row['has_return_source']) {
                $issueSources[(int) $row['invoice_id']][(int) $row['stock_item_id']][(int) $row['warehouse_id']][] = (int) $row['id'];
            }
            $replay->apply($row, self::returnSources($row, $issueSources, $fulfillmentSources), fixed: true);
        }
        return [$replay->returnableIssues(), $issueSources];
    }

    private function averageReturnReplayStart(int $supplierId, string $changedOn, array $items): string
    {
        $filter = $items === [] ? '' : ' AND l.stock_item_id IN (' . self::placeholders($items) . ')';
        $stmt = $this->db->pdo()->prepare("SELECT MIN(l.doc_date)
            FROM stock_document_lines l
            JOIN stock_documents d ON d.supplier_id = l.supplier_id AND d.id = l.document_id
            WHERE l.supplier_id = ? AND l.doc_date < ? AND d.status = 'posted'
              AND d.doc_type = 'issue' $filter AND " . self::hasReturnSourceSql());
        $stmt->execute([$supplierId, $changedOn, ...$items]);
        $date = $stmt->fetchColumn();
        return is_string($date) ? $date : $changedOn;
    }

    private static function hasReturnSourceSql(): string
    {
        return "(EXISTS (SELECT 1 FROM stock_document_lines r
                          WHERE r.supplier_id = l.supplier_id AND r.fifo_return_issue_line_id = l.id)
                 OR (d.invoice_id IS NOT NULL AND EXISTS (SELECT 1 FROM invoices c
                     JOIN stock_documents r ON r.supplier_id = c.supplier_id AND r.invoice_id = c.id
                      WHERE c.supplier_id = d.supplier_id AND c.parent_invoice_id = d.invoice_id
                        AND r.doc_type = 'receipt' AND r.origin IN ('invoice', 'credit_note') AND r.status = 'posted')))";
    }

    private function lockedPeriods(int $supplierId, string $changedOn, bool $write): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT starts_on, ends_on FROM accounting_periods
            WHERE supplier_id = ? AND ends_on >= ? AND (status <> 'open' OR approved_at IS NOT NULL)
            ORDER BY starts_on" . ($write ? ' LOCK IN SHARE MODE' : ''));
        $stmt->execute([$supplierId, $changedOn]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function comparison(int $supplierId, string $start): array
    {
        $plan = $this->calculate($supplierId, $start, $start, [], false);
        $stmt = $this->db->pdo()->prepare('SELECT COALESCE(SUM(value_total), 0) FROM stock_levels WHERE supplier_id = ?');
        $stmt->execute([$supplierId]);
        $before = StockValuation::valueToC((string) $stmt->fetchColumn());
        $after = array_sum(array_column($plan['balances'], 'value_c'));
        return [
            'valuation_before_czk' => StockValuation::cToDecimal($before),
            'valuation_after_czk' => StockValuation::cToDecimal($after),
            'valuation_difference_czk' => StockValuation::cToDecimal($after - $before),
            'affected_lines' => $plan['affectedLines'],
        ];
    }

    private function calculate(int $supplierId, string $start, string $changedOn, array $items, bool $write,
                               ?string $before = null, ?int $omittedAdjustment = null): array
    {
        $items = $this->relatedItems($supplierId, $start, $items);
        $opening = $this->opening($supplierId, $start, $items, $omittedAdjustment);
        $movementRows = $this->withDatedCosts($supplierId, $start, $items, before: $before);
        $historicalReturnSources = $this->fulfillmentSources($supplierId, $start, $items);
        $locked = $this->lockedPeriods($supplierId, $changedOn, $write);
        [$priorIssues, $issueSources] = $this->historicalReturns($supplierId, $start, $items);
        $changes = [];
        $documents = [];
        $allocations = [];
        $pairs = [];
        $affectedLines = 0;
        $replay = new StockFifoAccountingReplay($opening, $priorIssues);
        foreach ($movementRows as $row) {
            if (isset($row['adjustment_id'])) {
                if ((int) $row['adjustment_id'] === $omittedAdjustment) {
                    continue;
                }
                $warehouse = (int) $row['warehouse_id'];
                $item = (int) $row['stock_item_id'];
                $replay->adjustValue($warehouse, $item, (int) $row['source_line_id'], StockValuation::valueToC($row['amount']), $row['source_date'] < $start);
                if ($row['entry_date'] >= $changedOn) {
                    $pairs["$warehouse:$item"] = ['warehouse_id' => $warehouse, 'stock_item_id' => $item];
                }
                continue;
            }
            $lineId = (int) $row['id'];
            $itemId = (int) $row['stock_item_id'];
            $warehouse = (int) $row['warehouse_id'];
            $date = (string) $row['doc_date'];
            $type = (string) $row['doc_type'];
            $oldValue = StockValuation::valueToC((string) $row['value_total']);
            $receipt = $type === 'receipt';
            $returnSources = self::returnSources($row, $issueSources, $historicalReturnSources);
            $assemblyIssue = $row['assembly_issue'];
            $inputValue = $receipt && $row['fifo_book_receipt_cost'] !== null
                ? StockValuation::valueToC((string) $row['fifo_book_receipt_cost']) : $oldValue;
            $physicalQty = StockValuation::qtyToT((string) $row['qty']);
            $value = self::applyFifo($replay, $row, $returnSources, $inputValue, $physicalQty);
            if ($row['accounting_purpose'] === 'customer_return' && $replay->usedEstimate($lineId)) {
                throw new StockException('stock_return_source_missing', 'Vratku nelze doložit zbývající hodnotou původního výdeje.', 409,
                    ['line_id' => $lineId]);
            }
            if ($type === 'issue' && $row['invoice_id'] !== null) {
                $issueSources[(int) $row['invoice_id']][$itemId][$warehouse][] = $lineId;
            }
            if ($value !== $oldValue) {
                if ($before === null) {
                    self::guardChangeDate($date, $changedOn, $locked);
                }
                $affectedLines++;
                $documents[(int) $row['document_id']] = (int) $row['document_id'];
            }
            if (!$write || $date < $changedOn || self::dateLocked($date, $locked)) continue;
            $parts = $replay->allocations($lineId);
            if ($type !== 'receipt' || $returnSources !== null) {
                $allocations[$lineId] = $parts;
            }
            if ($value !== $oldValue || ($returnSources !== null && $row['fifo_book_receipt_cost'] === null)) {
                $extra = $receipt ? StockValuation::valueToC((string) $row['extra_cost']) : 0;
                $changes[$lineId] = [
                    'value' => StockValuation::cToDecimal($value),
                    'unit' => $receipt && $returnSources === null && $assemblyIssue === null ? $row['unit_cost']
                        : StockValuation::microToDecimal(StockValuation::avgUnitCostMicro($physicalQty, $value - $extra)),
                    'receipt_cost' => $returnSources === null ? null : StockValuation::cToDecimal($inputValue),
                ];
            }
            $pairs[$warehouse . ':' . $itemId] = ['warehouse_id' => $warehouse, 'stock_item_id' => $itemId];
            if ($row['warehouse_to_id'] !== null && $type === 'transfer') {
                $target = (int) $row['warehouse_to_id'];
                $pairs[$target . ':' . $itemId] = ['warehouse_id' => $target, 'stock_item_id' => $itemId];
            }
        }
        return compact('items', 'locked', 'changes', 'allocations', 'pairs', 'affectedLines')
            + ['balances' => $replay->balances(), 'documents' => array_values($documents)];
    }

    private static function applyFifo(StockFifoAccountingReplay $replay, array $row, ?array $sources, int $value, int $quantity): int
    {
        return $replay->apply([
            'id' => (int) $row['id'], 'document_id' => (int) $row['document_id'], 'doc_type' => $row['doc_type'],
            'warehouse_id' => (int) $row['warehouse_id'], 'warehouse_to_id' => $row['warehouse_to_id'] === null ? null : (int) $row['warehouse_to_id'],
            'stock_item_id' => (int) $row['stock_item_id'], 'quantity_t' => $quantity, 'value_c' => $value,
            'original_line_id' => null, 'return_issue_line_ids' => $sources,
            'book_historical_return' => $row['accounting_purpose'] === 'customer_return',
            'assembly_issue_document_id' => $row['assembly_issue'] === null ? null : (int) $row['assembly_issue'],
        ]);
    }

    public function remainingReceiptShares(int $supplierId, array $lines, string $receiptDate, string $date, ?string $fifoStart): array
    {
        $items = array_values(array_unique(array_map('intval', array_column($lines, 'stock_item_id'))));
        $before = date('Y-m-d', strtotime($date . ' +1 day'));
        $byId = array_column($lines, null, 'id');
        if ($fifoStart === null || $receiptDate < $fifoStart) {
            $end = $fifoStart ?? $before;
            $average = new StockAverageReceiptShare($this->opening($supplierId, $receiptDate, $items), $byId);
            $fulfillment = $this->fulfillmentSources($supplierId, $receiptDate, $items, $end);
            $issues = [];
            foreach ($this->movements($supplierId, $receiptDate, $items, average: true, before: $end) as $row) {
                if ($row['doc_type'] === 'issue' && $row['invoice_id'] !== null && $row['has_return_source']) {
                    $issues[(int) $row['invoice_id']][(int) $row['stock_item_id']][(int) $row['warehouse_id']][] = (int) $row['id'];
                }
                $average->apply($row, self::returnSources($row, $issues, $fulfillment));
            }
            $shares = $average->remaining();
            if ($fifoStart === null) {
                return $shares;
            }
        }
        $items = $this->relatedItems($supplierId, $fifoStart, $items);
        $opening = $this->opening($supplierId, $fifoStart, $items);
        [$prior, $issues] = $this->historicalReturns($supplierId, $fifoStart, $items);
        $fulfillment = $this->fulfillmentSources($supplierId, $fifoStart, $items, $before);
        $fifo = new StockFifoAccountingReplay($opening, $prior);
        foreach ($this->withDatedCosts($supplierId, $fifoStart, $items, before: $before) as $row) {
            if (isset($row['adjustment_id'])) {
                $fifo->adjustValue((int) $row['warehouse_id'], (int) $row['stock_item_id'], (int) $row['source_line_id'],
                    StockValuation::valueToC($row['amount']), $row['source_date'] < $fifoStart);
                continue;
            }
            $sources = self::returnSources($row, $issues, $fulfillment);
            self::applyFifo($fifo, $row, $sources, StockValuation::valueToC($row['fifo_book_receipt_cost'] ?? $row['value_total']), StockValuation::qtyToT($row['qty']));
            if ($row['doc_type'] === 'issue' && $row['invoice_id'] !== null) {
                $issues[(int) $row['invoice_id']][(int) $row['stock_item_id']][(int) $row['warehouse_id']][] = (int) $row['id'];
            }
        }

        $remaining = [];
        foreach ($byId as $lineId => $line) {
            $item = (int) $line['stock_item_id'];
            if ($receiptDate >= $fifoStart) {
                $remaining[$lineId] = $fifo->remainingSource($lineId);
                continue;
            }
            $openingTotals = array_column(array_filter($opening, static fn (array $row): bool => $row['stock_item_id'] === $item), 'quantity_t', 'warehouse_id');
            foreach ($fifo->remainingOpening($item) as $warehouse => $origins) {
                foreach ($origins as $origin => $quantity) {
                    if (isset($shares[$lineId][$origin]) && $openingTotals[$origin] > 0) {
                        $share = bcdiv(bcmul($shares[$lineId][$origin], (string) $quantity, 9), (string) $openingTotals[$origin], 9);
                        $remaining[$lineId][$warehouse] = bcadd($remaining[$lineId][$warehouse] ?? '0', $share, 9);
                    }
                }
            }
        }
        return $remaining;
    }

    public function remainingDatedValue(int $supplierId, int $item, string $appliedDate, string $reversalDate,
                                        ?string $fifoStart, int $adjustmentId): array
    {
        $before = date('Y-m-d', strtotime($reversalDate . ' +1 day'));
        if ($fifoStart === null) {
            $with = $this->averageBalancesAt($supplierId, $appliedDate, $before, [$item], null);
            $without = $this->averageBalancesAt($supplierId, $appliedDate, $before, [$item], $adjustmentId);
        } else {
            $with = $this->calculate($supplierId, $fifoStart, $appliedDate, [$item], false, $before)['balances'];
            $without = $this->calculate($supplierId, $fifoStart, $appliedDate, [$item], false, $before, $adjustmentId)['balances'];
        }
        $parts = [];
        foreach ($with as $key => $row) {
            [$warehouse, $stockItem] = array_map('intval', explode(':', $key));
            if ($stockItem === $item && $row['quantity_t'] > 0) {
                $delta = $row['value_c'] - ($without[$key]['value_c'] ?? 0);
                if ($delta !== 0) {
                    $parts[$warehouse] = -$delta;
                }
            }
        }
        return $parts;
    }

    private function averageBalancesAt(int $supplierId, string $changedOn, string $before, array $items, ?int $omittedAdjustment): array
    {
        $items = $this->relatedItems($supplierId, $changedOn, $items);
        $start = $this->averageReturnReplayStart($supplierId, $changedOn, $items);
        $replay = new StockVapAccountingReplay($this->opening($supplierId, $start, $items));
        $fulfillment = $this->fulfillmentSources($supplierId, $start, $items, $before);
        $sources = [];
        foreach ($this->withDatedCosts($supplierId, $start, $items, average: true, before: $before) as $row) {
            if (isset($row['adjustment_id'])) {
                if ((int) $row['adjustment_id'] !== $omittedAdjustment) {
                    $replay->adjustValue((int) $row['warehouse_id'], (int) $row['stock_item_id'], StockValuation::valueToC($row['amount']));
                }
                continue;
            }
            $returns = self::returnSources($row, $sources, $fulfillment);
            $replay->apply($row, $returns, $row['doc_date'] < $changedOn);
            if ($row['doc_type'] === 'issue' && $row['invoice_id'] !== null && $row['has_return_source']) {
                $sources[(int) $row['invoice_id']][(int) $row['stock_item_id']][(int) $row['warehouse_id']][] = (int) $row['id'];
            }
        }
        return $replay->balances();
    }

    private static function guardChangeDate(string $date, string $changedOn, array $locked): void
    {
        if ($date < $changedOn) {
            throw new StockException('fifo_book_earlier_drift', 'Přepočet by změnil již oceněný starší pohyb.', 409, ['date' => $date]);
        }
        if (self::dateLocked($date, $locked)) {
            throw new StockException('stock_recompute_locked_period', 'Přepočet FIFO by změnil ocenění v uzavřeném období.', 409, ['date' => $date]);
        }
    }

    private static function dateLocked(string $date, array $locked): bool
    {
        foreach ($locked as $period) {
            if ($date >= $period['starts_on'] && $date <= $period['ends_on']) return true;
        }
        return false;
    }

    /** @param list<int> $items */
    private function relatedItems(int $supplierId, string $start, array $items): array
    {
        $seen = array_fill_keys($items, true);
        $frontier = array_keys($seen);
        while ($frontier !== []) {
            $in = self::placeholders($frontier);
            $statement = $this->db->pdo()->prepare("WITH assemblies AS (
                SELECT a.supplier_id, a.stock_item_id AS product_id, a.issue_document_id
                  FROM product_assemblies a JOIN stock_documents receipt
                    ON receipt.supplier_id = a.supplier_id AND receipt.id = a.receipt_document_id
                 WHERE a.supplier_id = ? AND receipt.doc_date >= ?
                UNION DISTINCT
                SELECT receipt.supplier_id, product.stock_item_id, receipt.fifo_assembly_issue_document_id
                  FROM stock_documents receipt FORCE INDEX (ix_sd_fifo_assembly_issue)
                  JOIN stock_document_lines product ON product.supplier_id = receipt.supplier_id AND product.document_id = receipt.id
                 WHERE receipt.supplier_id = ? AND receipt.fifo_assembly_issue_document_id IS NOT NULL AND receipt.doc_date >= ?
            )
            SELECT DISTINCT a.product_id, component.stock_item_id AS component_id FROM assemblies a
              JOIN stock_document_lines component ON component.supplier_id = a.supplier_id AND component.document_id = a.issue_document_id
             WHERE a.product_id IN ($in) OR component.stock_item_id IN ($in)");
            $statement->execute([$supplierId, $start, $supplierId, $start, ...$frontier, ...$frontier]);
            $frontier = [];
            foreach ($statement->fetchAll(PDO::FETCH_NUM) as $edge) {
                foreach ($edge as $item) {
                    $item = (int) $item;
                    if (!isset($seen[$item])) {
                        $seen[$item] = true;
                        $frontier[] = $item;
                    }
                }
            }
        }
        return array_keys($seen);
    }

    /** @param list<int> $items */
    private function movements(int $supplierId, string $start, array $items, bool $average = false, ?string $before = null): iterable
    {
        $filter = $items === [] ? '' : ' AND l.stock_item_id IN (' . self::placeholders($items) . ')';
        $end = $before === null ? '' : ' AND l.doc_date < ?';
        $extra = $average ? ', ' . self::hasReturnSourceSql() . " AS has_return_source,
            (EXISTS (SELECT 1 FROM stock_documents r WHERE r.supplier_id = d.supplier_id
                      AND r.fifo_assembly_issue_document_id = d.id AND r.status = 'posted')
             OR EXISTS (SELECT 1 FROM product_assemblies a WHERE a.supplier_id = d.supplier_id
                         AND a.issue_document_id = d.id AND a.status = 'posted')) AS has_assembly_receipt" : '';
        $statement = $this->db->pdo()->prepare("SELECT l.id, l.document_id, l.doc_date, l.ledger_booked_at, l.line_no, l.stock_item_id, l.qty,
            l.unit_cost, l.value_total, l.extra_cost, l.fifo_return_issue_line_id, l.fifo_book_receipt_cost,
            d.warehouse_id, d.warehouse_to_id, d.doc_type, d.origin, d.accounting_purpose, d.invoice_id, i.parent_invoice_id,
            COALESCE(d.fifo_assembly_issue_document_id, a.issue_document_id) AS assembly_issue $extra
           FROM stock_document_lines l JOIN stock_documents d ON d.id = l.document_id AND d.supplier_id = l.supplier_id
           LEFT JOIN invoices i ON d.invoice_id = i.id AND i.supplier_id = l.supplier_id
           LEFT JOIN product_assemblies a ON a.receipt_document_id = d.id AND a.supplier_id = l.supplier_id
          WHERE l.supplier_id = ? AND l.doc_date >= ? $end AND d.status = 'posted'
            AND NOT (d.doc_type = 'transfer' AND d.warehouse_id = d.warehouse_to_id)
            AND NOT EXISTS (SELECT 1 FROM stock_documents original FORCE INDEX (idx_sd_reversal)
                             WHERE original.supplier_id = d.supplier_id AND original.reversal_document_id = d.id) $filter
          ORDER BY l.doc_date, l.ledger_booked_at, l.document_id, l.line_no, l.id");
        $statement->execute([$supplierId, $start, ...($before === null ? [] : [$before]), ...$items]);
        while ($row = $statement->fetch(PDO::FETCH_ASSOC)) yield $row;
    }

    private function withDatedCosts(int $supplierId, string $start, array $items, bool $average = false, ?string $before = null): iterable
    {
        $filter = $items === [] ? '' : ' AND p.stock_item_id IN (' . self::placeholders($items) . ')';
        $end = $before === null ? '' : ' AND p.entry_date < ?';
        $dated = $this->db->pdo()->prepare("SELECT p.*, a.booked_at, l.doc_date AS source_date
            FROM stock_dated_cost_parts p
            JOIN stock_dated_cost_adjustments a ON a.supplier_id = p.supplier_id AND a.id = p.adjustment_id
            JOIN stock_document_lines l ON l.supplier_id = p.supplier_id AND l.id = p.source_line_id
            WHERE p.supplier_id = ? AND p.entry_date >= ? AND p.amount <> 0 $end $filter
            ORDER BY p.entry_date, a.booked_at, a.id, p.source_line_id, p.warehouse_id");
        $dated->execute([$supplierId, $start, ...($before === null ? [] : [$before]), ...$items]);
        $cost = $dated->fetch(PDO::FETCH_ASSOC);
        foreach ($this->movements($supplierId, $start, $items, $average, $before) as $row) {
            while ($cost !== false && [$cost['entry_date'], $cost['booked_at']] <= [$row['doc_date'], $row['ledger_booked_at']]) {
                yield $cost;
                $cost = $dated->fetch(PDO::FETCH_ASSOC);
            }
            yield $row;
        }
        while ($cost !== false) {
            yield $cost;
            $cost = $dated->fetch(PDO::FETCH_ASSOC);
        }
    }

    private function fulfillmentSources(int $supplierId, string $start, array $items, ?string $before = null): array
    {
        $filter = $items === [] ? '' : ' AND EXISTS (SELECT 1 FROM stock_document_lines l
            WHERE l.supplier_id = r.supplier_id AND l.document_id = r.receipt_document_id
            AND l.stock_item_id IN (' . self::placeholders($items) . '))';
        $end = $before === null ? '' : ' AND d.doc_date < ?';
        $stmt = $this->db->pdo()->prepare("SELECT r.receipt_document_id, s.issue_document_line_id,
            ROW_NUMBER() OVER (PARTITION BY r.receipt_document_id ORDER BY ri.id) AS line_no
            FROM fulfillment_returns r
            JOIN stock_documents d ON d.id = r.receipt_document_id AND d.supplier_id = r.supplier_id
            JOIN fulfillment_return_items ri ON ri.return_id = r.id AND ri.supplier_id = r.supplier_id
            JOIN fulfillment_shipment_items s ON s.id = ri.shipment_item_id AND s.supplier_id = r.supplier_id
           WHERE r.supplier_id = ? AND d.doc_date >= ? $end AND d.status = 'posted' $filter");
        $stmt->execute([$supplierId, $start, ...($before === null ? [] : [$before]), ...$items]);
        $sources = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $sources[(int) $row['receipt_document_id']][(int) $row['line_no']] = (int) $row['issue_document_line_id'];
        }
        return $sources;
    }

    private function persist(int $supplierId, string $start, string $changedOn, array $items, array $locked,
                             array $changes, array $allocations, array $balances, array $pairs): void
    {
        $pdo = $this->db->pdo();
        $lockedSql = '';
        $lockedDates = [];
        foreach ($locked as $period) {
            $lockedSql .= ' AND l.doc_date NOT BETWEEN ? AND ?';
            array_push($lockedDates, $period['starts_on'], $period['ends_on']);
        }
        $filter = $items === [] ? '' : ' AND l.stock_item_id IN (' . self::placeholders($items) . ')';
        $stmt = $pdo->prepare("DELETE a FROM stock_fifo_book_allocations a
            JOIN stock_document_lines l ON l.supplier_id = a.supplier_id AND l.id = a.stock_document_line_id
            WHERE a.supplier_id = ? AND l.doc_date >= ? $lockedSql $filter");
        $stmt->execute([$supplierId, $changedOn, ...$lockedDates, ...$items]);
        $this->writeChanges($supplierId, $changes);
        $allocationRows = [];
        foreach ($allocations as $id => $pieces) {
            foreach ($pieces as $index => $piece) {
                $allocationRows[] = [$supplierId, $id, $index, $piece['source_line_id'], $piece['basis'], $piece['quantity_t'], $piece['value_c']];
            }
        }
        foreach (array_chunk($allocationRows, 180) as $chunk) {
            $values = implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, ?, ?)'));
            $insert = $pdo->prepare('INSERT INTO stock_fifo_book_allocations
                (supplier_id, stock_document_line_id, allocation_no, source_line_id, basis, quantity_t, value_c) VALUES ' . $values);
            $insert->execute(array_merge(...$chunk));
        }
        $this->writeBalances($supplierId, $start, $changedOn, $items, $balances, $pairs);
    }

    private function writeChanges(int $supplierId, array $changes): void
    {
        $pdo = $this->db->pdo();
        foreach (array_chunk($changes, 500, true) as $batch) {
            $payload = [];
            foreach ($batch as $id => $change) $payload[] = ['line_id' => $id] + $change;
            $write = $pdo->prepare("UPDATE stock_document_lines l JOIN JSON_TABLE(?, '$[*]' COLUMNS(
              line_id BIGINT PATH '$.line_id', value_czk DECIMAL(15,2) PATH '$.value',
              unit_cost DECIMAL(15,6) PATH '$.unit', receipt_cost DECIMAL(15,2) PATH '$.receipt_cost')) j ON j.line_id = l.id
              SET l.value_total = j.value_czk, l.unit_cost = j.unit_cost,
                  l.fifo_book_receipt_cost = COALESCE(l.fifo_book_receipt_cost, j.receipt_cost) WHERE l.supplier_id = ?");
            $write->execute([json_encode($payload, JSON_THROW_ON_ERROR), $supplierId]);
            $lineIds = array_keys($batch);
            $ids = self::placeholders($lineIds);
            $touch = $pdo->prepare("UPDATE stock_documents d JOIN stock_document_lines l ON l.document_id = d.id
                AND l.supplier_id = d.supplier_id SET d.updated_at = CURRENT_TIMESTAMP(6)
                WHERE d.supplier_id = ? AND l.id IN ($ids)");
            $touch->execute([$supplierId, ...$lineIds]);
        }
    }

    private function writeBalances(int $supplierId, string $start, string $changedOn, array $items, array $balances, array $pairs): void
    {
        $pdo = $this->db->pdo();
        $scope = $items === [] ? '' : ' AND stock_item_id IN (' . self::placeholders($items) . ')';
        $known = $pdo->prepare("SELECT warehouse_id, stock_item_id FROM stock_levels WHERE supplier_id = ? $scope
            ORDER BY warehouse_id, stock_item_id");
        $known->execute([$supplierId, ...$items]);
        foreach (array_chunk($known->fetchAll(PDO::FETCH_ASSOC), 250) as $batch) {
            $lockedBalances = $this->levels->lockLevels($supplierId, $batch);
            foreach ($batch as $pair) {
                $key = $pair['warehouse_id'] . ':' . $pair['stock_item_id'];
                $balance = $balances[$key] ?? ['quantity_t' => 0, 'value_c' => 0];
                $current = $lockedBalances[$key];
                if ($current['qtyT'] !== $balance['quantity_t'] || $current['valueC'] !== $balance['value_c']) {
                    $this->levels->setLevel($supplierId, (int) $pair['warehouse_id'], (int) $pair['stock_item_id'], $balance['quantity_t'], $balance['value_c']);
                    $pairs[$key] = $pair;
                }
            }
        }
        $this->snapshots->invalidate($supplierId, array_values($pairs), $changedOn);
        $this->updateAssemblyValues($supplierId, $start, $changedOn);
    }

    private function updateAssemblyValues(int $supplierId, string $start, string $changedOn): void
    {
        $stmt = $this->db->pdo()->prepare("UPDATE product_assemblies a
            JOIN stock_documents d ON d.id = a.receipt_document_id AND d.supplier_id = a.supplier_id
            JOIN stock_document_lines l ON l.supplier_id = d.supplier_id AND l.document_id = d.id
            SET a.value_total = l.value_total
            WHERE a.supplier_id = ? AND d.doc_date >= ? AND d.status = 'posted' AND a.value_total <> l.value_total");
        $stmt->execute([$supplierId, max($start, $changedOn)]);
    }

    private static function placeholders(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }
}
