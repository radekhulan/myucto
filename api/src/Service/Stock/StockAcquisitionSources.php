<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingFrameworkRepository;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\PostingService;
use PDO;

final class StockAcquisitionSources
{
    public function __construct(private readonly Connection $db, private readonly PostingService $posting) {}

    /** @return array{items:list<array<string,mixed>>,has_more:bool} */
    public function page(int $supplierId, string $date, int $page, int $limit): array
    {
        $items = $this->query($supplierId, $date, null, null, $limit + 1, ($page - 1) * $limit);
        return ['items' => array_slice($items, 0, $limit), 'has_more' => count($items) > $limit];
    }

    public function candidate(int $supplierId, string $kind, int $lineId, string $date): array
    {
        $item = $this->query($supplierId, $date, $kind, $lineId, 1, 0)[0] ?? null;
        if ($item === null || !StockAccountingMethod::isA($this->db->pdo(), $supplierId, $item['source_on'], currentRead: $this->db->pdo()->inTransaction())) {
            throw new StockException('stock_acquisition_ineligible', 'Zdroj nemá k uvedenému dni otevřené pořízení způsobu A.', 409);
        }
        if ($kind === 'transit') {
            $item = $this->proveInvoice($supplierId, $item);
        } else {
            $item = $this->proveReceipt($supplierId, $item, $date);
        }
        $item['available_amount'] = StockValuation::cToDecimal(
            StockValuation::valueToC($item['source_amount']) - StockValuation::valueToC($item['fulfilled_amount'])
            - StockValuation::valueToC($item['reserved_amount'])
        );
        if (StockValuation::valueToC($item['available_amount']) <= 0) {
            throw new StockException('stock_acquisition_ineligible', 'Na řádku nezbývá kladná částka k vypořádání.', 409);
        }
        return $item;
    }

    private function proveInvoice(int $supplierId, array $item): array
    {
        $lineId = (int) $item['line_id'];
        $invoiceId = (int) $item['source_document_id'];
        try {
            $rows = $this->posting->purchaseStockAcquisitionItems($supplierId, $invoiceId, $item['source_on']);
        } catch (PostingException $e) {
            throw new StockException($e->errorCode, $e->getMessage(), $e->httpStatus);
        }
        $row = $rows[$lineId] ?? null;
        if ($row === null || $row['stock_item_id'] !== (int) $item['stock_item_id']) {
            throw new StockException('stock_acquisition_ineligible', 'Položka není doloženým pořízením zásob.', 409);
        }
        $amount = $row['amount'];
        $account = $row['account_code'];
        $codeTotal = 0;
        foreach ($rows as $source) {
            if ($source['account_code'] === $account) {
                $codeTotal += StockValuation::valueToC($source['amount']);
            }
        }
        $actual = $this->db->pdo()->prepare(
            'SELECT COALESCE(SUM(IF(l.side = \'debit\', l.signed_amount, -l.signed_amount)), 0)
               FROM journal_entry_lines l
               JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
              WHERE l.supplier_id = ? AND l.entry_id = ? AND a.account_code = ?'
        );
        $actual->execute([$supplierId, $item['source_entry_id'], $account]);
        if ($codeTotal !== StockValuation::valueToC($actual->fetchColumn())
            || ($item['source_amount'] !== null && (StockValuation::valueToC($item['source_amount']) !== StockValuation::valueToC($amount)
                || $item['account_code'] !== $account))) {
            throw new StockException('stock_acquisition_evidence_conflict',
                'Rozpad pořízení podle položek přijaté faktury se neshoduje se skutečným deníkem.', 409);
        }
        $item['account_code'] = $account;
        $item['source_amount'] = StockValuation::cToDecimal(StockValuation::valueToC($amount));
        return $item;
    }

    private function proveReceipt(int $supplierId, array $item, string $date): array
    {
        $stmt = $this->db->pdo()->prepare(
            "WITH entry_ids AS (
                SELECT ? AS id
                UNION SELECT j.journal_entry_id FROM stock_accounting_adjustments j
                JOIN journal_entries e ON e.supplier_id = j.supplier_id AND e.id = j.journal_entry_id
                 WHERE j.supplier_id = ? AND j.document_id = ? AND e.entry_date <= ? AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
            )
            SELECT a.account_code, SUM(IF(l.side = 'credit', l.signed_amount, -l.signed_amount)) AS balance
              FROM entry_ids e
              JOIN journal_entry_lines l ON l.supplier_id = ? AND l.entry_id = e.id
              JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
             WHERE (a.account_code = ? OR a.account_code LIKE CONCAT(?, '.%'))
             GROUP BY a.account_code HAVING balance <> 0"
        );
        $prefix = $item['item_type'] === 'material' ? '111' : '131';
        $stmt->execute([$item['source_entry_id'], $supplierId, $item['source_document_id'], $date, $supplierId, $prefix, $prefix]);
        $accounts = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        $receipt = $this->db->pdo()->prepare(
            'SELECT COALESCE(SUM(l.value_total - l.extra_cost), 0)
               FROM stock_document_lines l JOIN stock_items c ON c.supplier_id = l.supplier_id AND c.id = l.stock_item_id
              WHERE l.supplier_id = ? AND l.document_id = ? AND c.item_type = ?'
        );
        $receipt->execute([$supplierId, $item['source_document_id'], $item['item_type']]);
        if (count($accounts) !== 1 || StockValuation::valueToC(array_values($accounts)[0]) !== StockValuation::valueToC($receipt->fetchColumn())) {
            throw new StockException('stock_acquisition_evidence_conflict',
                'Podklad ocenění příjemky k tomuto datu nemá jedinou doloženou analytiku účtu pořízení.', 409);
        }
        $item['account_code'] = (string) array_key_first($accounts);
        return $item;
    }

    /** @return list<array<string,mixed>> */
    private function query(int $supplierId, string $date, ?string $kind, ?int $lineId, int $limit, int $offset): array
    {
        $unitJoin = StockUnitConverter::sqlUnitJoin('pack', 'ctx.sid', 'card.id', 'i.unit');
        $qty = StockUnitConverter::sqlToBase('i.quantity', 'pack');
        $extra = $kind === null ? '' : ' AND available.kind = ? AND available.line_id = ?';
        $framework = AccountingFrameworkRepository::forDateSql(correlatedSource: true);
        $sql = "WITH ctx AS (SELECT ? AS sid, CAST(? AS DATE) AS cutoff),
        first_a AS (
            SELECT MIN(m.starts_on) AS starts_on
              FROM ctx JOIN stock_accounting_methods m ON m.supplier_id = ctx.sid AND m.method = 'A'
        ), receipts AS (
            SELECT l.id AS line_id, d.id AS source_document_id, e.id AS source_entry_id, l.stock_item_id,
                   d.doc_date AS source_on, d.doc_number, l.qty AS source_quantity,
                   l.value_total - l.extra_cost AS source_amount, l.purchase_invoice_item_id, l.purchase_order_line_id,
                   c.name AS description, c.item_type, c.unit, d.created_by, d.purchase_invoice_id,
                   d.partner_name AS partner_name, p.expected_date
              FROM ctx
              JOIN stock_documents d ON d.supplier_id = ctx.sid AND d.doc_date <= ctx.cutoff
              JOIN stock_document_lines l ON l.supplier_id = d.supplier_id AND l.document_id = d.id
              JOIN stock_items c ON c.supplier_id = l.supplier_id AND c.id = l.stock_item_id
              JOIN journal_entries e ON e.supplier_id = d.supplier_id AND e.id = d.journal_entry_id AND e.posted_at IS NOT NULL
              LEFT JOIN stock_documents rev ON rev.supplier_id = d.supplier_id AND rev.id = d.reversal_document_id
              LEFT JOIN purchase_order_lines p ON p.supplier_id = l.supplier_id AND p.id = l.purchase_order_line_id
             WHERE d.doc_type = 'receipt' AND d.accounting_purpose = 'receipt'
               AND (d.status = 'posted' OR (d.status = 'reversed' AND rev.doc_date > ctx.cutoff))
               AND c.item_type IN ('goods', 'material') AND l.qty > 0
        ), direct_use AS (
            SELECT purchase_invoice_item_id AS line_id, SUM(source_quantity) AS qty, SUM(source_amount) AS amount
              FROM receipts WHERE purchase_invoice_item_id IS NOT NULL GROUP BY purchase_invoice_item_id
        ), matched AS (
            SELECT m.purchase_invoice_item_id, m.stock_document_line_id, m.quantity, m.invoice_amount, m.receipt_amount
              FROM ctx JOIN stock_purchase_matches m ON m.supplier_id = ctx.sid AND m.match_date <= ctx.cutoff
              JOIN receipts r ON r.line_id = m.stock_document_line_id
             WHERE m.reversed_at IS NULL OR COALESCE(m.reversed_on, DATE(m.reversed_at)) > ctx.cutoff
        ), used_invoice AS (
            SELECT line_id, SUM(qty) AS qty, SUM(amount) AS amount FROM (
                SELECT line_id, qty, amount FROM direct_use
                UNION ALL SELECT purchase_invoice_item_id, quantity, invoice_amount FROM matched
            ) u GROUP BY line_id
        ), used_receipt AS (
            SELECT stock_document_line_id, SUM(quantity) AS qty, SUM(receipt_amount) AS amount
              FROM matched GROUP BY stock_document_line_id
        ), reserved AS (
            SELECT c.kind, COALESCE(c.purchase_invoice_item_id, c.stock_document_line_id) AS line_id,
                   SUM(IF(e.kind = 'opening', e.quantity, -e.quantity)) AS qty,
                   SUM(IF(e.kind = 'opening', e.amount, -e.amount)) AS amount
              FROM ctx JOIN stock_acquisition_cases c ON c.supplier_id = ctx.sid
              JOIN stock_acquisition_events e ON e.supplier_id = c.supplier_id AND e.case_id = c.id
             WHERE e.document_date <= ctx.cutoff
               AND (e.reversed_on IS NULL OR e.reversed_on > ctx.cutoff)
             GROUP BY c.kind, COALESCE(c.purchase_invoice_item_id, c.stock_document_line_id)
        ), sources AS (
            SELECT 'transit' AS kind, i.id AS line_id, p.id AS source_document_id, e.id AS source_entry_id,
                   card.id AS stock_item_id, e.entry_date AS source_on,
                   COALESCE(NULLIF(p.vendor_invoice_number, ''), p.varsymbol, e.document_no) AS doc_number,
                   COALESCE(s.base_quantity, {$qty}) AS source_quantity,
                   s.base_amount AS source_amount, s.account_code,
                   COALESCE(u.qty, 0) AS fulfilled_qty, COALESCE(u.amount, 0) AS fulfilled_amount,
                   i.description, card.item_type, card.unit, p.created_by, c.company_name AS partner_name,
                   COALESCE(pol.expected_date, po.expected_date) AS expected_on, p.exchange_rate, cur.code AS currency
              FROM ctx CROSS JOIN first_a
              JOIN journal_entries e ON e.supplier_id = ctx.sid AND e.source_type = 'purchase_invoice'
               AND e.entry_date BETWEEN COALESCE(first_a.starts_on, '1900-01-01') AND ctx.cutoff AND e.posted_at IS NOT NULL
              JOIN purchase_invoices p ON p.supplier_id = e.supplier_id AND p.id = e.source_id
              JOIN purchase_invoice_items i ON i.purchase_invoice_id = p.id AND i.quantity > 0 AND i.advance_purchase_invoice_id IS NULL
               AND i.stock_direct_consumption = 0
              LEFT JOIN journal_entries rev ON rev.supplier_id = e.supplier_id AND rev.id = e.reversed_by
              LEFT JOIN purchase_order_lines pol ON pol.supplier_id = ctx.sid AND pol.id = i.purchase_order_line_id
              LEFT JOIN purchase_orders po ON po.supplier_id = ctx.sid AND po.id = pol.order_id
              JOIN stock_items card ON card.supplier_id = ctx.sid AND card.id = COALESCE(i.stock_item_id, pol.stock_item_id)
              LEFT JOIN stock_acquisition_invoice_rows s ON s.supplier_id = ctx.sid AND s.journal_entry_id = e.id AND s.purchase_invoice_item_id = i.id
              LEFT JOIN used_invoice u ON u.line_id = i.id
              LEFT JOIN clients c ON c.supplier_id = ctx.sid AND c.id = p.vendor_id
              LEFT JOIN currencies cur ON cur.supplier_id = ctx.sid AND cur.id = p.currency_id
              {$unitJoin}
             WHERE (e.reversed_by IS NULL OR rev.entry_date > ctx.cutoff) AND p.document_kind IN ('invoice', 'receipt')
               AND card.item_type IN ('goods', 'material') AND i.is_fixed_asset = 0 AND p.is_fixed_asset = 0
               AND NOT (i.expense_kind <=> 'service')
             UNION ALL
            SELECT 'unbilled', r.line_id, r.source_document_id, r.source_entry_id, r.stock_item_id, r.source_on,
                   r.doc_number, r.source_quantity, r.source_amount, NULL, COALESCE(u.qty, 0), COALESCE(u.amount, 0),
                   r.description, r.item_type, r.unit, r.created_by, r.partner_name, r.expected_date, NULL, 'CZK'
              FROM receipts r LEFT JOIN used_receipt u ON u.stock_document_line_id = r.line_id
             WHERE r.purchase_invoice_item_id IS NULL AND r.purchase_invoice_id IS NULL
        ), available AS (
            SELECT s.*, COALESCE(r.qty, 0) AS reserved_qty, COALESCE(r.amount, 0) AS reserved_amount,
                   s.source_quantity - s.fulfilled_qty - COALESCE(r.qty, 0) AS available_quantity,
                   s.source_amount - s.fulfilled_amount - COALESCE(r.amount, 0) AS available_amount,
                   DATEDIFF(ctx.cutoff, s.source_on) AS age_days, u.name AS responsible_name
              FROM sources s CROSS JOIN ctx LEFT JOIN reserved r ON r.kind = s.kind AND r.line_id = s.line_id
              LEFT JOIN user_suppliers owner ON owner.supplier_id = ctx.sid AND owner.user_id = s.created_by
              LEFT JOIN users u ON u.id = owner.user_id
        )
        SELECT available.* FROM available CROSS JOIN ctx
         WHERE available_quantity > 0 {$extra}
           AND (SELECT m.method FROM stock_accounting_methods m
                 WHERE m.supplier_id = ctx.sid AND m.starts_on <= available.source_on
                 ORDER BY m.starts_on DESC LIMIT 1) = 'A'
           AND COALESCE(({$framework}), 'cz_500') = 'cz_500'
         ORDER BY source_on, kind, line_id LIMIT {$limit} OFFSET {$offset}";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($kind === null ? [$supplierId, $date] : [$supplierId, $date, $kind, $lineId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
