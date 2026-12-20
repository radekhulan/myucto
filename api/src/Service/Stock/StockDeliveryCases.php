<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Http\IsoDate;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\ActivityLogger;
use PDO;

final class StockDeliveryCases
{
    public function __construct(
        private readonly Connection $db,
        private readonly StockLevelService $levels,
        private readonly ActivityLogger $audit,
    ) {}

    public function list(int $sid, array $params): array
    {
        $pdo = $this->db->pdo();
        $this->enabled($sid);
        if (isset($params['document'])) {
            $number = self::field($params, 'document', 120);
            $stmt = $pdo->prepare("SELECT l.id, l.qty, d.doc_number, d.doc_type, d.doc_date, i.sku, i.name, i.unit,
                    COALESCE(w.code, '') AS warehouse
                FROM stock_documents d JOIN stock_document_lines l ON l.document_id = d.id AND l.supplier_id = d.supplier_id
                JOIN stock_items i ON i.id = l.stock_item_id AND i.supplier_id = d.supplier_id
                JOIN warehouses w ON w.id = COALESCE(d.warehouse_to_id, d.warehouse_id) AND w.supplier_id = d.supplier_id
                WHERE d.supplier_id = ? AND d.status = 'posted' AND d.doc_number = ? ORDER BY d.id, l.line_no");
            $stmt->execute([$sid, $number]);
            return ['items' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
        }
        $closed = ($params['closed'] ?? '0') === '1';
        $where = $closed ? 'IS NOT NULL' : 'IS NULL';
        $order = $closed ? 'c.closed_on DESC, c.id DESC' : 'c.due_on, c.id';
        $offset = (max(1, min(100000, (int) ($params['page'] ?? 1))) - 1) * 50;
        $stmt = $pdo->prepare("SELECT c.*, i.sku, i.name, i.unit, d.doc_number, d.id AS document_id, d.status AS document_status,
                w.code AS warehouse, COUNT(*) OVER() AS total
            FROM stock_delivery_cases c
            JOIN stock_document_lines l ON l.id = c.stock_document_line_id AND l.supplier_id = c.supplier_id
            JOIN stock_documents d ON d.id = l.document_id AND d.supplier_id = c.supplier_id
            JOIN stock_items i ON i.id = c.stock_item_id AND i.supplier_id = c.supplier_id
            JOIN warehouses w ON w.id = c.warehouse_id AND w.supplier_id = c.supplier_id
            WHERE c.supplier_id = ? AND c.closed_on $where ORDER BY $order LIMIT 50 OFFSET $offset");
        $stmt->execute([$sid]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return ['items' => $rows, 'total' => (int) ($rows[0]['total'] ?? 0)];
    }

    public function write(int $sid, array $data, int $actor): array
    {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $this->enabled($sid);
            $result = isset($data['case_id']) ? $this->resolve($sid, $data, $actor) : $this->open($sid, $data, $actor);
            $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    private function open(int $sid, array $data, int $actor): array
    {
        $pdo = $this->db->pdo();
        $kind = $data['kind'] ?? '';
        $date = self::field($data, 'opened_on', 10);
        $due = self::field($data, 'due_on', 10);
        $key = self::field($data, 'request_key', 36);
        $owner = self::field($data, 'owner_name', 120);
        $evidence = self::field($data, 'evidence', 500);
        $qty = str_replace(',', '.', self::field($data, 'quantity', 16));
        if (!is_int($data['line_id'] ?? null) || !in_array($kind, ['quarantine', 'short', 'transit', 'credit', 'claim'], true)
            || !IsoDate::isValid($date) || !IsoDate::isValid($due) || $due < $date || $date > date('Y-m-d')
            || !preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/Di', $key)
            || !preg_match('/^\d{1,11}(?:\.\d{1,3})?$/D', $qty) || StockValuation::qtyToT($qty) <= 0) {
            throw new StockException('delivery_invalid', 'Zkontrolujte doklad, druh případu, termín a množství.');
        }
        $stmt = $pdo->prepare("SELECT l.stock_item_id, l.qty, d.doc_type, d.doc_date,
            COALESCE(d.warehouse_to_id, d.warehouse_id) AS warehouse_id
            FROM stock_document_lines l JOIN stock_documents d ON d.id = l.document_id AND d.supplier_id = l.supplier_id
            WHERE l.supplier_id = ? AND l.id = ? AND d.status = 'posted' FOR UPDATE");
        $stmt->execute([$sid, $data['line_id']]);
        $line = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$line || $date < $line['doc_date'] || !StockAccountingMethod::isA($pdo, $sid, $line['doc_date'], true)
            || !StockAccountingMethod::isA($pdo, $sid, $date, true)
            || ($kind === 'quarantine' && $line['doc_type'] === 'issue')) {
            throw new StockException('delivery_source', 'Zvolte platný doklad způsobu A. Do karantény lze dát příjem nebo převod.', 409);
        }
        $stmt = $pdo->prepare('SELECT * FROM stock_delivery_cases WHERE supplier_id = ? AND request_key = ? FOR UPDATE');
        $stmt->execute([$sid, $key]);
        $prev = $stmt->fetch(PDO::FETCH_ASSOC);
        $quantity = StockValuation::qtyToT($qty);
        if ($prev) {
            if ($prev['kind'] !== $kind || (int) $prev['stock_document_line_id'] !== $data['line_id']
                || $quantity !== StockValuation::qtyToT($prev['quantity']) || $prev['owner_name'] !== $owner
                || $prev['evidence'] !== $evidence || $prev['opened_on'] !== $date || $prev['due_on'] !== $due) {
                throw new StockException('delivery_duplicate', 'Požadavek s tímto klíčem již existuje.', 409);
            }
            return ['id' => (int) $prev['id']];
        }
        $stmt = $pdo->prepare('SELECT quantity FROM stock_delivery_cases
            WHERE supplier_id = ? AND stock_document_line_id = ? AND kind = ? AND closed_on IS NULL FOR UPDATE');
        $stmt->execute([$sid, $data['line_id'], $kind]);
        $other = array_sum(array_map(StockValuation::qtyToT(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
        if ($kind !== 'short' && $other + $quantity > StockValuation::qtyToT($line['qty'])) {
            throw new StockException('delivery_qty', 'Součet otevřených případů tohoto druhu převyšuje množství řádku.', 409);
        }
        if ($kind === 'quarantine') {
            $this->levels->changeQuarantine($sid, (int) $line['warehouse_id'], (int) $line['stock_item_id'], $quantity);
        }
        $pdo->prepare('INSERT INTO stock_delivery_cases (supplier_id, kind, stock_document_line_id, stock_item_id, warehouse_id,
            quantity, opened_on, due_on, owner_name, evidence, created_by, request_key) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$sid, $kind, $data['line_id'], $line['stock_item_id'], $line['warehouse_id'], $qty, $date, $due, $owner, $evidence, $actor, $key]);
        $id = (int) $pdo->lastInsertId();
        $this->audit->log('stock.delivery_opened', $actor, 'stock_delivery_case', $id, ['kind' => $kind, 'quantity' => $qty], supplierId: $sid);
        return ['id' => $id];
    }

    private function resolve(int $sid, array $data, int $actor): array
    {
        $pdo = $this->db->pdo();
        $date = self::field($data, 'closed_on', 10);
        $note = self::field($data, 'resolution', 500);
        if (!is_int($data['case_id']) || !IsoDate::isValid($date) || $date > date('Y-m-d')) {
            throw new StockException('delivery_invalid', 'Zkontrolujte datum vyřešení.');
        }
        $stmt = $pdo->prepare('SELECT * FROM stock_delivery_cases WHERE supplier_id = ? AND id = ? FOR UPDATE');
        $stmt->execute([$sid, $data['case_id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || $date < $row['opened_on'] || $row['closed_on'] !== null) {
            throw new StockException('delivery_closed', 'Zkontrolujte datum nebo načtěte případy znovu.', 409);
        }
        if ($row['kind'] === 'quarantine') {
            $this->levels->changeQuarantine($sid, (int) $row['warehouse_id'], (int) $row['stock_item_id'],
                -StockValuation::qtyToT($row['quantity']));
        }
        $pdo->prepare('UPDATE stock_delivery_cases SET closed_on = ?, resolution = ?, closed_by = ?, closed_at = NOW(6)
            WHERE supplier_id = ? AND id = ?')->execute([$date, $note, $actor, $sid, $data['case_id']]);
        $this->audit->log('stock.delivery_resolved', $actor, 'stock_delivery_case', $data['case_id'], ['closed_on' => $date], supplierId: $sid);
        return ['id' => $data['case_id']];
    }

    private function enabled(int $sid): void
    {
        if (!StockAccountingFeatures::enabled($this->db->pdo(), $sid, 'fulfillment')) {
            throw new StockException('delivery_disabled', 'Nejprve ve firmě zapněte dodání a reklamace.', 403);
        }
    }

    private static function field(array $data, string $key, int $max): string
    {
        $value = is_string($data[$key] ?? null) ? trim($data[$key]) : '';
        if ($value === '' || mb_strlen($value) > $max) throw new StockException('delivery_invalid', 'Vyplňte povinná pole ve správném formátu.');
        return $value;
    }
}
