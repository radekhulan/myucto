<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

final class StockFifoSalesReader
{
    private const DETAIL_LIMIT = 100;
    private const LIVE_DOCUMENT = "d.status = 'posted'
        AND NOT EXISTS (SELECT 1 FROM stock_documents orig FORCE INDEX (idx_sd_reversal)
                         WHERE orig.supplier_id = d.supplier_id AND orig.reversal_document_id = d.id)";

    public function __construct(private readonly Connection $db) {}

    public function startDate(int $supplierId): ?string
    {
        $stmt = $this->db->pdo()->prepare('SELECT COALESCE(LEAST(stock_fifo_from, stock_fifo_accounting_from),
            stock_fifo_from, stock_fifo_accounting_from) FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        $date = $stmt->fetchColumn();
        return is_string($date) && $date !== '' ? $date : null;
    }

    /**
     * @param list<mixed> $params
     * @param list<array<string,mixed>> $items
     * @return list<array<string,mixed>>
     */
    public function attachRows(string $from, string $where, array $params, array $items, bool $includeSources): array
    {
        if ($items === []) {
            return [];
        }
        $ids = array_column($items, 'invoice_item_id');
        $where .= ' AND ii.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
        $params = [...$params, ...$ids];
        $cte = $this->reportCte($from, $where, '0');
        $stmt = $this->fetch($cte . ' SELECT * FROM fifo_rows', $params);
        $costs = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');
        $sources = $includeSources ? $this->sources($cte, $params) : [];
        foreach ($items as &$row) {
            $stored = $costs[$row['invoice_item_id']] ?? [
                'fifo_status' => 'unavailable', 'confirmed_t' => 0, 'base_unit' => $row['unit'],
                'cost_sign' => 1, 'cost_c' => null, 'revenue_czk' => null,
            ];
            $coveredQty = bcdiv((string) $stored['confirmed_t'], '1000', 3);
            $sign = (int) $stored['cost_sign'];
            $cost = $stored['cost_c'] === null ? null : bcdiv((string) $stored['cost_c'], '100', 2);
            $revenue = $stored['revenue_czk'] === null ? null : bcadd((string) $stored['revenue_czk'], '0', 2);
            $gross = $stored['fifo_status'] === 'complete' && $revenue !== null && $cost !== null
                ? bcsub($revenue, $cost, 2)
                : null;
            $row['fifo'] = [
                'status' => (string) $stored['fifo_status'],
                'allocated_qty' => bcmul($coveredQty, (string) $sign, 3),
                'base_unit' => (string) $stored['base_unit'],
                'cost_czk' => $cost,
                'revenue_czk' => $revenue,
                'gross_profit_czk' => $gross,
                'margin_percent' => self::margin($gross, $revenue),
            ] + ($sources[$row['invoice_item_id']] ?? []);
        }
        unset($row);
        return $items;
    }

    /**
     * @param list<mixed> $params
     * @param list<array<string,mixed>> $groups
     * @return array{summary:array<string,mixed>,groups:list<array<string,mixed>>}
     */
    public function summaries(string $from, string $where, array $params, string $groupBy, array $groups): array
    {
        $groupExpression = match ($groupBy) {
            'client' => 'COALESCE(i.client_id, 0)',
            'item' => 'si.id',
            default => '0',
        };
        $cte = $this->reportCte($from, $where, $groupExpression);
        $groupIds = array_map('intval', array_column($groups, 'id'));
        $groupKey = $groupIds === []
            ? '1'
            : 'IF(fifo_rows.group_id IN (' . implode(',', $groupIds) . '), fifo_rows.group_id, -1)';
        $sql = $cte . "
            SELECT {$groupKey} AS group_key,
                   SUM(CASE WHEN fifo_status = 'complete' THEN 1 ELSE 0 END) AS complete_lines,
                   SUM(CASE WHEN fifo_status = 'partial' THEN 1 ELSE 0 END) AS partial_lines,
                   SUM(CASE WHEN fifo_status = 'unavailable' THEN 1 ELSE 0 END) AS unavailable_lines,
                   SUM(CASE WHEN fifo_status = 'complete' THEN revenue_czk END) AS revenue_czk,
                   SUM(CASE WHEN fifo_status = 'complete' THEN cost_c END) AS cost_c
              FROM fifo_rows"
            . ($groupIds === [] ? '' : ' GROUP BY group_key WITH ROLLUP');
        $stmt = $this->fetch($sql, $params);
        $mapped = [];
        $summary = self::summaryRow([]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($groupIds === [] || $row['group_key'] === null) {
                $summary = self::summaryRow($row);
            } elseif ((int) $row['group_key'] >= 0) {
                $mapped[(int) $row['group_key']] = self::summaryRow($row);
            }
        }
        foreach ($groups as &$group) {
            $group['fifo_summary'] = $mapped[(int) ($group['id'] ?? 0)] ?? self::summaryRow([]);
        }
        unset($group);
        return ['summary' => $summary, 'groups' => $groups];
    }

    private function reportCte(string $from, string $where, string $groupExpression): string
    {
        $unitJoin = StockUnitConverter::sqlUnitJoin('fifo_unit', 'i.supplier_id', 'si.id', 'TRIM(ii.unit)');
        $baseQty = StockUnitConverter::sqlToBase('ii.quantity', 'fifo_unit');
        $live = self::LIVE_DOCUMENT;

        return "WITH sale_lines AS (
            SELECT ii.id, i.id AS invoice_id, i.supplier_id, i.invoice_type,
                   i.exchange_rate, cur.code AS currency, ii.import_tax_base_czk, ii.stock_item_id,
                   ii.quantity, ii.unit, ii.warehouse_id, ii.sales_order_line_uuid,
                   si.unit AS base_unit, ABS(ROUND({$baseQty} * 1000)) AS expected_t,
                   IF(i.invoice_type = 'credit_note' OR ii.quantity < 0, -1, 1) AS cost_sign,
                   {$groupExpression} AS group_id
              {$from} {$unitJoin} WHERE {$where}
        ), invoice_net_lines AS (
            SELECT origin.id,
                   origin.total_without_vat,
                   SUM(CASE WHEN origin.item_kind = 'discount' THEN origin.total_without_vat ELSE 0 END)
                       OVER net_group AS discount,
                   SUM(CASE WHEN origin.item_kind = 'standard' THEN origin.total_without_vat ELSE 0 END)
                       OVER net_group AS subtotal,
                   SUM(CASE WHEN origin.item_kind = 'standard' THEN origin.total_without_vat ELSE 0 END)
                       OVER (PARTITION BY origin.invoice_id, origin.vat_rate_id, origin.vat_classification_code
                             ORDER BY origin.order_index, origin.id
                             ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) AS cumulative
              FROM (SELECT DISTINCT invoice_id FROM sale_lines) selected
              STRAIGHT_JOIN invoice_items origin FORCE INDEX (idx_ii_invoice) ON origin.invoice_id = selected.invoice_id
              WINDOW net_group AS (PARTITION BY origin.invoice_id, origin.vat_rate_id, origin.vat_classification_code)
        ), order_components AS (
            SELECT s.id, s.supplier_id, link.order_id, ordered.line_uuid, ordered.warehouse_id,
                   comp.component_no, comp.stock_item_id, ROUND(comp.required_qty * 1000) AS expected_t
              FROM sale_lines s
              JOIN sales_order_invoice_links link ON link.supplier_id = s.supplier_id AND link.invoice_id = s.invoice_id
              JOIN sales_order_lines ordered ON ordered.supplier_id = link.supplier_id AND ordered.order_id = link.order_id
                   AND ordered.line_uuid = CONVERT(s.sales_order_line_uuid USING utf8mb4) COLLATE utf8mb4_unicode_ci
                   AND ordered.quantity = s.quantity AND ordered.unit = s.unit
                   AND ordered.stock_item_id = s.stock_item_id AND ordered.warehouse_id <=> s.warehouse_id
              JOIN JSON_TABLE(ordered.component_snapshot, '$[*]' COLUMNS(
                   component_no FOR ORDINALITY, stock_item_id BIGINT PATH '$.stock_item_id',
                   required_qty DECIMAL(14,3) PATH '$.quantity'
              )) comp
             WHERE s.cost_sign = 1 AND comp.required_qty > 0
        ), components AS (
            SELECT s.id, 0 AS component_no, s.expected_t
              FROM sale_lines s WHERE s.sales_order_line_uuid IS NULL
            UNION ALL
            SELECT id, component_no, expected_t FROM order_components
        ), movement_lines AS (
            SELECT s.id, 0 AS component_no, s.cost_sign, l.id AS line_id, ROUND(l.qty * 1000) AS moved_t,
                   l.stock_item_id, s.supplier_id, l.doc_date
              FROM sale_lines s
              JOIN stock_document_lines l FORCE INDEX (fk_sdl_ii) ON l.invoice_item_id = s.id AND l.supplier_id = s.supplier_id
                   AND l.stock_item_id = s.stock_item_id
              JOIN stock_documents d ON d.id = l.document_id AND d.supplier_id = s.supplier_id
                   AND d.doc_type = IF(s.cost_sign = -1, 'receipt', 'issue') AND {$live}
             WHERE s.sales_order_line_uuid IS NULL
            UNION ALL
            SELECT oc.id, oc.component_no, 1 AS cost_sign, l.id AS line_id, ROUND(l.qty * 1000) AS moved_t,
                   l.stock_item_id, oc.supplier_id, l.doc_date
              FROM order_components oc
              JOIN sales_order_fulfillment_links f ON f.supplier_id = oc.supplier_id AND f.order_id = oc.order_id
              JOIN fulfillment_shipment_items shipped ON shipped.supplier_id = oc.supplier_id
                   AND shipped.shipment_id = f.shipment_id
              JOIN fulfillment_task_lines task ON task.supplier_id = oc.supplier_id AND task.id = shipped.task_line_id
                   AND task.source_line_id = CONCAT(oc.line_uuid, '#', oc.component_no - 1)
              JOIN stock_document_lines l ON l.id = shipped.issue_document_line_id AND l.supplier_id = oc.supplier_id
                   AND l.stock_item_id = oc.stock_item_id AND l.document_id = f.stock_document_id
              JOIN stock_documents d ON d.id = l.document_id AND d.supplier_id = oc.supplier_id
                   AND d.warehouse_id = oc.warehouse_id AND d.doc_type = 'issue' AND {$live}
        ), detached_returns AS (
            SELECT DISTINCT ml.id
              FROM movement_lines ml
              STRAIGHT_JOIN fulfillment_shipment_items shipped FORCE INDEX (fk_fsi_issue_line) ON shipped.supplier_id = ml.supplier_id
                   AND shipped.issue_document_line_id = ml.line_id
              JOIN fulfillment_return_items returned ON returned.supplier_id = shipped.supplier_id
                   AND returned.shipment_item_id = shipped.id
              JOIN fulfillment_returns r ON r.supplier_id = returned.supplier_id AND r.id = returned.return_id
              JOIN stock_documents d ON d.supplier_id = r.supplier_id AND d.id = r.receipt_document_id AND {$live}
             WHERE ml.cost_sign = 1 AND NOT EXISTS (
                 SELECT 1 FROM stock_document_lines rl
                 JOIN invoice_items ri ON ri.id = rl.invoice_item_id
                 JOIN invoices credit ON credit.id = ri.invoice_id AND credit.supplier_id = rl.supplier_id
                      AND credit.invoice_type = 'credit_note' AND credit.status NOT IN ('draft', 'cancelled')
                 WHERE rl.supplier_id = r.supplier_id AND rl.document_id = r.receipt_document_id
                       AND rl.stock_item_id = ml.stock_item_id
             )
        ), confirmed_movements AS (
            SELECT ml.id, ml.component_no, ml.line_id, ml.supplier_id, ml.stock_item_id, ml.cost_sign,
                   fifo.source_line_id, fifo.basis, fifo.quantity_t, fifo.value_c
              FROM movement_lines ml
              JOIN supplier company ON company.id = ml.supplier_id
              STRAIGHT_JOIN stock_fifo_movements fifo FORCE INDEX (ix_fifo_movement_line) ON fifo.supplier_id = ml.supplier_id
                   AND fifo.stock_document_line_id = ml.line_id
                   AND fifo.movement_kind = IF(ml.cost_sign = -1, 'return', 'issue')
                   AND fifo.basis IN ('receipt', 'opening')
             WHERE company.stock_fifo_accounting_from IS NULL OR ml.doc_date < company.stock_fifo_accounting_from
            UNION ALL
            SELECT ml.id, ml.component_no, ml.line_id, ml.supplier_id, ml.stock_item_id, ml.cost_sign,
                   fifo.source_line_id, fifo.basis, fifo.quantity_t, fifo.value_c
              FROM movement_lines ml
              JOIN supplier company ON company.id = ml.supplier_id AND ml.doc_date >= company.stock_fifo_accounting_from
              STRAIGHT_JOIN stock_fifo_book_allocations fifo ON fifo.supplier_id = ml.supplier_id
                   AND fifo.stock_document_line_id = ml.line_id AND fifo.basis IN ('receipt', 'opening')
        ), confirmed_by_line AS (
            SELECT id, component_no, line_id, SUM(quantity_t) AS confirmed_t, SUM(value_c) AS value_c
              FROM confirmed_movements GROUP BY id, component_no, line_id
        ), component_costs AS (
            SELECT c.id, c.component_no, c.expected_t,
                   COALESCE(SUM(ml.moved_t), 0) AS moved_t,
                   COALESCE(SUM(cm.confirmed_t), 0) AS confirmed_t,
                   COALESCE(SUM(cm.value_c), 0) AS value_c
              FROM components c
              LEFT JOIN movement_lines ml ON ml.id = c.id AND ml.component_no = c.component_no
              LEFT JOIN confirmed_by_line cm ON cm.id = ml.id AND cm.component_no = ml.component_no AND cm.line_id = ml.line_id
             GROUP BY c.id, c.component_no, c.expected_t
        ), line_costs AS (
            SELECT id, SUM(value_c) AS value_c, SUM(moved_t) AS moved_t, SUM(confirmed_t) AS confirmed_t,
                   MIN(expected_t > 0 AND moved_t = expected_t AND confirmed_t = expected_t) AS complete,
                   MIN(CASE WHEN expected_t > 0 THEN LEAST(confirmed_t * 1.00000000 / expected_t, 1) ELSE 0 END) AS fraction
              FROM component_costs GROUP BY id
        ), status_source AS (
            SELECT s.id, s.group_id, s.cost_sign,
                   CASE WHEN s.sales_order_line_uuid IS NULL THEN COALESCE(lc.confirmed_t, 0)
                        ELSE FLOOR(COALESCE(lc.fraction, 0) * ABS(s.quantity) * 1000) END AS confirmed_t,
                   IF(s.sales_order_line_uuid IS NULL, s.base_unit, s.unit) AS base_unit,
                   lc.value_c, COALESCE(lc.confirmed_t, 0) > 0 AS has_confirmed,
                   (s.stock_item_id IS NOT NULL AND COALESCE(lc.complete, 0) AND dr.id IS NULL) AS complete,
                   CASE WHEN nl.subtotal = 0 AND nl.discount <> 0 THEN NULL
                        ELSE nl.total_without_vat
                             + ROUND(COALESCE(nl.cumulative * nl.discount * 1.0000000000 / NULLIF(nl.subtotal, 0), 0), 2)
                             - ROUND(COALESCE((nl.cumulative - nl.total_without_vat) * nl.discount * 1.0000000000 / NULLIF(nl.subtotal, 0), 0), 2)
                        END AS net,
                   s.import_tax_base_czk, s.exchange_rate, s.currency, s.invoice_type
              FROM sale_lines s
              JOIN invoice_net_lines nl ON nl.id = s.id
              LEFT JOIN line_costs lc ON lc.id = s.id
              LEFT JOIN detached_returns dr ON dr.id = s.id
        ), translated AS (
            SELECT x.*,
                   CASE WHEN x.import_tax_base_czk IS NOT NULL THEN x.import_tax_base_czk
                        WHEN x.currency = 'CZK' THEN x.net
                        WHEN x.exchange_rate > 0 THEN ROUND(x.net * x.exchange_rate, 2)
                        ELSE NULL END AS net_czk
              FROM status_source x
        ), fifo_rows AS (
            SELECT id, group_id, cost_sign, confirmed_t, base_unit,
                   CASE WHEN complete = 1 THEN cost_sign * COALESCE(value_c, 0) ELSE NULL END AS cost_c,
                   IF(invoice_type = 'credit_note', -ABS(net_czk), net_czk) AS revenue_czk,
                   CASE WHEN complete = 1 AND net_czk IS NOT NULL THEN 'complete'
                        WHEN has_confirmed OR complete = 1 THEN 'partial' ELSE 'unavailable' END AS fifo_status
              FROM translated
        )";
    }

    /** @param list<mixed> $params */
    private function sources(string $cte, array $params): array
    {
        $stmt = $this->fetch($cte . '
            , source_groups AS (
                SELECT m.id, m.supplier_id, m.stock_item_id, m.source_line_id, m.basis, m.cost_sign,
                       SUM(m.quantity_t) AS quantity_t, SUM(m.value_c) AS value_c
                  FROM confirmed_movements m
                 GROUP BY m.id, m.supplier_id, m.stock_item_id, m.source_line_id, m.basis, m.cost_sign
            ), ordered_sources AS (
                SELECT g.*, ROW_NUMBER() OVER (PARTITION BY id ORDER BY source_line_id, stock_item_id, basis) AS row_no,
                       COUNT(*) OVER (PARTITION BY id) AS source_count
                  FROM source_groups g
            )
            SELECT g.*, d.id AS stock_document_id, d.doc_number, si.unit AS base_unit
              FROM ordered_sources g
              LEFT JOIN stock_document_lines l ON l.id = g.source_line_id AND l.supplier_id = g.supplier_id
              LEFT JOIN stock_documents d ON d.id = l.document_id AND d.supplier_id = g.supplier_id
              LEFT JOIN stock_items si ON si.id = g.stock_item_id AND si.supplier_id = g.supplier_id
             WHERE g.row_no <= ' . self::DETAIL_LIMIT . ' ORDER BY g.id, g.row_no', $params);
        $details = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['id'];
            $sign = (string) $row['cost_sign'];
            $details[$id]['allocations_total'] = (int) $row['source_count'];
            $details[$id]['allocations'][] = [
                'basis' => (string) $row['basis'],
                'stock_document_line_id' => $row['source_line_id'] === null ? null : (int) $row['source_line_id'],
                'stock_document_id' => $row['stock_document_id'] === null ? null : (int) $row['stock_document_id'],
                'stock_document_number' => $row['doc_number'] === null ? null : (string) $row['doc_number'],
                'stock_item_id' => (int) $row['stock_item_id'],
                'base_unit' => (string) $row['base_unit'],
                'quantity' => bcmul(bcdiv((string) $row['quantity_t'], '1000', 3), $sign, 3),
                'cost_czk' => bcmul(bcdiv((string) $row['value_c'], '100', 2), $sign, 2),
            ];
        }
        return $details;
    }

    /** @param list<mixed> $params */
    private function fetch(string $sql, array $params): \PDOStatement
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    private static function summaryRow(array $row): array
    {
        $revenue = isset($row['revenue_czk']) ? bcadd((string) $row['revenue_czk'], '0', 2) : null;
        $cost = isset($row['cost_c']) ? bcdiv((string) $row['cost_c'], '100', 2) : null;
        $gross = $revenue !== null && $cost !== null ? bcsub($revenue, $cost, 2) : null;
        return [
            'complete_lines' => (int) ($row['complete_lines'] ?? 0),
            'partial_lines' => (int) ($row['partial_lines'] ?? 0),
            'unavailable_lines' => (int) ($row['unavailable_lines'] ?? 0),
            'revenue_czk' => $revenue,
            'cost_czk' => $cost,
            'gross_profit_czk' => $gross,
            'margin_percent' => self::margin($gross, $revenue),
        ];
    }

    private static function margin(?string $gross, ?string $revenue): ?string
    {
        return $gross !== null && $revenue !== null && bccomp($revenue, '0', 2) > 0
            ? bcround(bcdiv(bcmul($gross, '100', 2), $revenue, 12), 2)
            : null;
    }
}
