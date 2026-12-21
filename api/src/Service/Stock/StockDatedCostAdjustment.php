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
        $query = $pdo->prepare("SELECT 1 FROM stock_dated_cost_adjustments a WHERE a.supplier_id = ? AND a.document_id = ?
            UNION ALL
            SELECT 1 FROM stock_document_lines receipt
            JOIN stock_document_lines issue ON issue.supplier_id = receipt.supplier_id AND issue.stock_item_id = receipt.stock_item_id
                AND issue.doc_date >= receipt.doc_date
            JOIN stock_tax_assessments t ON t.supplier_id = issue.supplier_id AND t.active_document_id = issue.document_id
            WHERE receipt.supplier_id = ? AND receipt.document_id = ? LIMIT 1");
        $query->execute([$supplierId, (int) $doc['id'], $supplierId, (int) $doc['id']]);
        return $query->fetchColumn() !== false;
    }

    public function plan(int $supplierId, array $doc, string $date, array $components, ?array $reverse = null): array
    {
        $pdo = $this->db->pdo();
        if (!IsoDate::isValid($date) || $date < $doc['doc_date'] || !$this->dateAvailable($supplierId, $date, true)) {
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
        $items = array_values(array_unique(array_map('intval', array_column($sourceLines, 'stock_item_id'))));
        self::assertCanChange($pdo, $supplierId, $date, $items);
        $shares = $reverse === null ? $this->book->remainingReceiptShares($supplierId, $sourceLines, $doc['doc_date'], $date, $start) : [];
        $parts = [];
        $stock = 0;
        $expense = 0;
        foreach ($components as &$component) {
            $lineId = $component['line_id'];
            $line = $component['line'];
            $qty = (string) StockValuation::qtyToT($line['qty']);
            $amount = $component['amount'];
            $component['item_type'] = $line['item_type'];
            $component['balances'] = [];
            $balance = $shares[$lineId] ?? [];
            if ($reverse !== null) {
                $component['balances'] = $this->book->remainingDatedValue(
                    $supplierId, (int) $line['stock_item_id'], $reverse['correction_date'], $date, $start, (int) $reverse['adjustment_id'],
                );
                $allocated = array_sum($component['balances']);
                $parts[$lineId] = $component['balances'];
                $stock += $allocated;
                $amount -= $allocated;
            }
            ksort($balance);
            foreach ($balance as $warehouse => $quantity) {
                if (bccomp($qty, '0', 9) <= 0) {
                    break;
                }
                $quantity = bccomp((string) $quantity, $qty, 9) > 0 ? $qty : (string) $quantity;
                $allocated = StockValuation::proportionalValue($amount, $quantity, $qty);
                $qty = bcsub($qty, $quantity, 9);
                $amount -= $allocated;
                if ($allocated !== 0) {
                    $component['balances'][$warehouse] = $allocated;
                    $parts[$lineId][$warehouse] = ($parts[$lineId][$warehouse] ?? 0) + $allocated;
                    $stock += $allocated;
                }
            }
            $component['expense'] = $amount;
            $expense += $amount;
            $parts[$lineId][(int) $doc['warehouse_id']] ??= 0;
        }
        unset($component);

        $rows = $this->stockPosting->datedCostLines($supplierId, $date, $components);
        $fingerprint = hash('sha256', json_encode([$doc['id'], $date, $parts, $rows], JSON_THROW_ON_ERROR));
        return compact('date', 'start', 'items', 'sourceLines', 'parts', 'rows', 'stock', 'expense', 'fingerprint');
    }

    public function apply(int $supplierId, array $doc, array $plan, ?int $actorId, ?int $matchId = null): void
    {
        if ($plan['rows'] === []) {
            return;
        }
        $pdo = $this->db->pdo();
        $date = $plan['date'];
        $pdo->prepare('INSERT INTO stock_dated_cost_adjustments (supplier_id, document_id, match_id, entry_date, amount)
            VALUES (?, ?, ?, ?, ?)')->execute([
                $supplierId, $doc['id'], $matchId, $date, StockValuation::cToDecimal($plan['stock'] + $plan['expense']),
            ]);
        $id = (int) $pdo->lastInsertId();
        $payload = [];
        $warehouses = [];
        foreach ($plan['parts'] as $lineId => $parts) {
            $item = (int) $plan['sourceLines'][$lineId]['stock_item_id'];
            foreach ($parts as $warehouse => $amount) {
                $payload[] = ['source' => $lineId, 'item' => $item, 'warehouse' => $warehouse, 'amount' => StockValuation::cToDecimal($amount)];
                if ($amount !== 0) {
                    $warehouses[$warehouse] = $warehouse;
                }
            }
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
        $pdo->prepare("INSERT INTO stock_dated_cost_parts (adjustment_id, supplier_id, source_line_id, stock_item_id, warehouse_id, entry_date, amount)
            SELECT ?, ?, parts.source_id, parts.item_id, parts.warehouse_id, ?, parts.amount
              FROM JSON_TABLE(?, '$[*]' COLUMNS (source_id BIGINT PATH '$.source', item_id BIGINT PATH '$.item',
                  warehouse_id BIGINT PATH '$.warehouse', amount DECIMAL(17,2) PATH '$.amount')) parts")
            ->execute([$id, $supplierId, $date, json_encode($payload, JSON_THROW_ON_ERROR)]);
        $entryId = $this->stockPosting->postDatedCost($supplierId, $date, $doc, $plan['rows'], $actorId);
        $pdo->prepare('UPDATE stock_dated_cost_adjustments SET journal_entry_id = ? WHERE supplier_id = ? AND id = ?')
            ->execute([$entryId, $supplierId, $id]);
        if ($warehouses !== []) {
            $changed = $plan['start'] === null
                ? $this->book->revalueAverage($supplierId, $date, $plan['items'])
                : $this->book->revalue($supplierId, $plan['start'], $date, $plan['items']);
            $this->stockPosting->synchronize($supplierId, $changed, $actorId);
        }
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
