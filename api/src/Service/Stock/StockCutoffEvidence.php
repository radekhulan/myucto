<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Http\IsoDate;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\ActivityLogger;

final class StockCutoffEvidence
{
    private const MANUAL_DEBIT = "(a.account_code LIKE '385%' OR a.account_code LIKE '388%')";
    private const MANUAL_CREDIT = "a.account_code LIKE '6%'";

    public function __construct(
        private readonly Connection $db,
        private readonly AccountingPeriodRepository $periods,
        private readonly ActivityLogger $audit,
    ) {}

    public function list(int $supplierId, string $date, int $lineId, ?int $invoiceId): array
    {
        $line = $this->stockLine($supplierId, $lineId, $date);
        $stmt = $this->db->pdo()->prepare("SELECT e.id, e.decision_on, e.quantity, e.amount, e.evidence, e.journal_entry_id,
                j.document_no, i.id invoice_id, i.varsymbol invoice_number, l.order_index invoice_line_no, e.removed_on
            FROM stock_cutoff_evidence e
            LEFT JOIN invoice_items l ON l.id = e.invoice_item_id
            LEFT JOIN invoices i ON i.supplier_id = e.supplier_id AND i.id = l.invoice_id
            LEFT JOIN journal_entries j ON j.supplier_id = e.supplier_id AND j.id = e.journal_entry_id
            WHERE e.supplier_id = ? AND e.stock_document_line_id = ? AND e.decision_on <= ?
            ORDER BY e.id DESC");
        $stmt->execute([$supplierId, $lineId, $date]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        return ['line' => $line, 'evidence' => $rows, 'invoice_lines' => $invoiceId === null
            ? [] : $this->invoiceLines($supplierId, (int) $line['stock_item_id'], $date, invoiceId: $invoiceId)];
    }

    public function record(int $supplierId, array $input, int $actor): int
    {
        $date = $input['date'] ?? null;
        $lineId = $input['line_id'] ?? null;
        $invoiceLine = $input['invoice_item_id'] ?? null;
        $entryId = $input['journal_entry_id'] ?? null;
        $quantity = $input['quantity'] ?? null;
        $amount = $input['amount'] ?? null;
        $evidence = is_string($input['evidence'] ?? null) ? trim($input['evidence']) : '';
        if (!is_string($date) || !IsoDate::isValid($date) || !is_int($lineId) || $lineId <= 0
            || ($invoiceLine === null) === ($entryId === null) || ($invoiceLine !== null && (!is_int($invoiceLine) || $invoiceLine <= 0))
            || ($entryId !== null && (!is_int($entryId) || $entryId <= 0)) || $evidence === '' || mb_strlen($evidence) > 500
            || !self::positiveDecimal($quantity, 11, 3) || ($entryId !== null && !self::positiveDecimal($amount, 13, 2))) {
            throw new StockException('stock_cutoff_evidence_invalid', 'Zkontrolujte doklad, množství, částku a podklad rozhodnutí.', 422);
        }
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $this->assertDecisionDate($supplierId, $date);
            $line = $this->stockLine($supplierId, $lineId, $date, true);
            $allocations = $pdo->prepare("SELECT id, quantity, evidence, amount, decision_on, invoice_item_id, journal_entry_id, removed_on
                FROM stock_cutoff_evidence WHERE supplier_id = ? AND stock_document_line_id = ? FOR UPDATE");
            $allocations->execute([$supplierId, $lineId]);
            $qty = StockValuation::qtyToT($quantity);
            $money = $entryId === null ? null : StockValuation::valueToC($amount);
            $usedQty = 0;
            while ($row = $allocations->fetch(\PDO::FETCH_ASSOC)) {
                if ($row['removed_on'] !== null && $row['removed_on'] <= $date) continue;
                $allocated = StockValuation::qtyToT($row['quantity']);
                if ($row['invoice_item_id'] === $invoiceLine && $row['journal_entry_id'] === $entryId && $row['decision_on'] === $date
                    && $allocated === $qty && $row['evidence'] === $evidence
                    && ($row['amount'] === null ? $money === null : StockValuation::valueToC($row['amount']) === $money)) {
                    $pdo->commit();
                    return (int) $row['id'];
                }
                $usedQty += $allocated;
            }
            if ($qty + $usedQty > StockValuation::qtyToT($line['quantity'])) {
                throw new StockException('stock_cutoff_evidence_quantity', 'Doložené množství převyšuje dodané a nevrácené množství řádku.', 409);
            }
            if ($invoiceLine !== null) {
                $invoice = $this->invoiceLines($supplierId, (int) $line['stock_item_id'], $date, invoiceItemId: $invoiceLine, lock: true)[0] ?? null;
                if ($invoice === null || $invoice['quantity'] === null
                    || $qty > StockValuation::qtyToT($invoice['quantity']) - $this->alreadyUsed($supplierId, $date, 'invoice_item_id', $invoiceLine, 'quantity')) {
                    throw new StockException('stock_cutoff_evidence_invoice', 'Řádek faktury není zaúčtovaný, patří jiné kartě nebo nemá dost volného množství v základní MJ.', 409);
                }
            } elseif ($money > $this->manualCapacity($supplierId, $date, $entryId) - $this->alreadyUsed($supplierId, $date, 'journal_entry_id', $entryId, 'amount')) {
                throw new StockException('stock_cutoff_evidence_entry', 'Zaúčtovaný a nestornovaný zápis 385/388 proti výnosu nemá dost volné částky.', 409);
            }
            $pdo->prepare('INSERT INTO stock_cutoff_evidence (supplier_id, stock_document_line_id, invoice_item_id, journal_entry_id,
                decision_on, quantity, amount, evidence, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$supplierId, $lineId, $invoiceLine, $entryId, $date, $quantity, $entryId === null ? null : $amount, $evidence, $actor]);
            $id = (int) $pdo->lastInsertId();
            $this->audit->log('stock.cutoff_evidence_recorded', $actor, 'stock_cutoff_evidence', $id, [
                'stock_document_line_id' => $lineId, 'decision_on' => $date, 'invoice_item_id' => $invoiceLine, 'journal_entry_id' => $entryId,
            ], supplierId: $supplierId);
            $pdo->commit();
            return $id;
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
    }

    public function remove(int $supplierId, int $id, string $date, int $actor): void
    {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $this->assertDecisionDate($supplierId, $date);
            $query = $pdo->prepare('SELECT decision_on, removed_on FROM stock_cutoff_evidence WHERE supplier_id = ? AND id = ? FOR UPDATE');
            $query->execute([$supplierId, $id]);
            $evidence = $query->fetch(\PDO::FETCH_ASSOC);
            if ($evidence === false || $evidence['decision_on'] > $date) {
                throw new StockException('stock_cutoff_evidence_missing', 'Podklad k rozhodnému dni neexistuje.', 404);
            }
            if ($evidence['removed_on'] === null || $evidence['removed_on'] > $date) {
                $pdo->prepare('UPDATE stock_cutoff_evidence SET removed_on = ? WHERE supplier_id = ? AND id = ?')->execute([$date, $supplierId, $id]);
                $this->audit->log('stock.cutoff_evidence_removed', $actor, 'stock_cutoff_evidence', $id, ['removed_on' => $date], supplierId: $supplierId);
            }
            $pdo->commit();
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
    }

    private function assertDecisionDate(int $supplierId, string $date): void
    {
        $pdo = $this->db->pdo();
        StockFifoAccountingService::lockSupplierForStock($pdo, $supplierId, $date, requireExclusive: true);
        $period = $this->periods->findForDateForUpdate($supplierId, $date);
        $query = $pdo->prepare('SELECT locked_until FROM accounting_supplier_settings WHERE supplier_id = ? FOR UPDATE');
        $query->execute([$supplierId]);
        $locked = $query->fetchColumn();
        if (!StockAccountingMethod::isA($pdo, $supplierId, $date, true)
            || !in_array($period['status'] ?? null, ['open', 'closing'], true) || (is_string($locked) && $date <= $locked)) {
            throw new StockException('period_not_open', 'Podklady lze měnit v nezamčeném otevřeném nebo rozpracovaném období způsobu A.', 409);
        }
    }

    private function stockLine(int $supplierId, int $lineId, string $date, bool $lock = false): array
    {
        $pdo = $this->db->pdo();
        $query = $pdo->prepare("SELECT l.id, l.stock_item_id, l.qty, d.id document_id, d.doc_number, d.doc_date, d.reversal_document_id,
                l.line_no, i.sku, i.name, i.unit
            FROM stock_document_lines l
            JOIN stock_documents d ON d.supplier_id = l.supplier_id AND d.id = l.document_id
            JOIN stock_items i ON i.supplier_id = l.supplier_id AND i.id = l.stock_item_id
            WHERE l.supplier_id = ? AND l.id = ? AND d.doc_type = 'issue' AND d.doc_date <= ? AND d.status IN ('posted','reversed')
                AND (COALESCE(l.accounting_purpose, d.accounting_purpose) = 'sale' OR (l.accounting_purpose IS NULL AND (d.origin = 'invoice'
                    OR EXISTS (SELECT 1 FROM sales_order_fulfillment_links f WHERE f.supplier_id = l.supplier_id AND f.stock_document_id = d.id))))
                AND d.history_import_job_id IS NULL
                AND NOT EXISTS (SELECT 1 FROM stock_documents o WHERE o.supplier_id = l.supplier_id AND o.reversal_document_id = d.id)"
                . ($lock ? ' FOR UPDATE' : ''));
        $query->execute([$supplierId, $lineId, $date]);
        $line = $query->fetch(\PDO::FETCH_ASSOC);
        if ($line === false) {
            throw new StockException('stock_cutoff_evidence_missing', 'Řádek zaúčtované prodejní výdejky nebyl nalezen.', 404);
        }
        $returns = $pdo->prepare("SELECT COALESCE(SUM(l.qty), 0)
            FROM stock_document_lines l JOIN stock_documents d ON d.supplier_id = l.supplier_id AND d.id = l.document_id
            LEFT JOIN stock_documents r ON r.supplier_id = l.supplier_id AND r.id = d.reversal_document_id AND r.doc_date <= ?
            WHERE l.supplier_id = ? AND l.fifo_return_issue_line_id = ? AND d.doc_date <= ?
                AND d.doc_type = 'receipt' AND d.status IN ('posted','reversed') AND r.id IS NULL");
        $returns->execute([$date, $supplierId, $lineId, $date]);
        $qty = StockValuation::qtyToT($line['qty']) - StockValuation::qtyToT((string) $returns->fetchColumn());
        $reversed = $pdo->prepare('SELECT 1 FROM stock_documents WHERE supplier_id = ? AND id = ? AND doc_date <= ?');
        $reversed->execute([$supplierId, $line['reversal_document_id'], $date]);
        $line['quantity'] = StockValuation::tToDecimal($reversed->fetchColumn() ? 0 : max(0, $qty));
        return $line;
    }

    public static function liveJournalPair(string $line, string $date): string
    {
        return "NOT EXISTS (SELECT 1 FROM journal_pair_reversals p
            JOIN journal_entries rev ON rev.supplier_id = p.supplier_id AND rev.id = p.reversal_entry_id
                AND rev.posted_at IS NOT NULL AND rev.entry_date <= {$date}
            WHERE p.supplier_id = {$line}.supplier_id AND p.entry_id = {$line}.entry_id AND p.pair_no = {$line}.pair_no)";
    }

    private function invoiceLines(int $supplierId, int $itemId, string $date, ?int $invoiceId = null, ?int $invoiceItemId = null, bool $lock = false): array
    {
        $by = $invoiceId !== null ? 'i.id' : 'l.id';
        $convert = StockUnitConverter::sqlToBase('l.quantity', 'u');
        $join = StockUnitConverter::sqlUnitJoin('u', 'i.supplier_id', 'l.stock_item_id', 'l.unit');
        $livePair = self::liveJournalPair('j', '?');
        $stmt = $this->db->pdo()->prepare("SELECT l.id, i.varsymbol invoice_number, l.order_index, l.description,
                CASE WHEN l.unit = u_si.unit OR l.unit = '' OR u.id IS NOT NULL THEN {$convert} END quantity, u_si.unit
            FROM invoices i JOIN invoice_items l ON l.invoice_id = i.id {$join}
            WHERE i.supplier_id = ? AND {$by} = ? AND i.invoice_type = 'invoice' AND l.stock_item_id = ? AND l.item_kind = 'standard' AND l.quantity > 0
                AND EXISTS (SELECT 1 FROM journal_entries e
                    JOIN journal_entry_lines j ON j.supplier_id = e.supplier_id AND j.entry_id = e.id
                    JOIN chart_of_accounts a ON a.supplier_id = j.supplier_id AND a.id = j.account_id AND a.account_code LIKE '6%'
                    LEFT JOIN journal_entries r ON r.supplier_id = e.supplier_id AND r.id = e.reversed_by AND r.entry_date <= ?
                    WHERE e.supplier_id = i.supplier_id AND e.source_type = 'invoice' AND e.source_id = i.id
                        AND e.entry_date <= ? AND e.posted_at IS NOT NULL AND r.id IS NULL AND {$livePair})
            ORDER BY l.order_index, l.id" . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId, $invoiceId ?? $invoiceItemId, $itemId, $date, $date, $date]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public static function manualPairCapacity(): string
    {
        $debit = self::MANUAL_DEBIT;
        $credit = self::MANUAL_CREDIT;
        return "(CASE WHEN SUM(IF(({$debit} AND l.side = 'debit') OR ({$credit} AND l.side = 'credit'), 0, ABS(l.signed_amount))) = 0
            THEN GREATEST(0, LEAST(SUM(IF({$debit} AND l.side = 'debit', l.signed_amount, 0)),
                SUM(IF({$credit} AND l.side = 'credit', l.signed_amount, 0)))) ELSE 0 END)";
    }

    private function manualCapacity(int $supplierId, string $date, int $entryId): int
    {
        $capacity = self::manualPairCapacity();
        $livePair = self::liveJournalPair('l', '?');
        $stmt = $this->db->pdo()->prepare("SELECT COALESCE(SUM(p.capacity), 0) FROM (
            SELECT {$capacity} capacity
            FROM journal_entries e JOIN journal_entry_lines l ON l.supplier_id = e.supplier_id AND l.entry_id = e.id
            JOIN chart_of_accounts a ON a.supplier_id = e.supplier_id AND a.id = l.account_id
            LEFT JOIN journal_entries r ON r.supplier_id = e.supplier_id AND r.id = e.reversed_by AND r.entry_date <= ?
            WHERE e.supplier_id = ? AND e.id = ? AND e.source_type = 'manual' AND e.entry_date <= ? AND e.posted_at IS NOT NULL AND r.id IS NULL AND {$livePair}
            GROUP BY l.pair_no
        ) p");
        $stmt->execute([$date, $supplierId, $entryId, $date, $date]);
        return StockValuation::valueToC((string) $stmt->fetchColumn());
    }

    private function alreadyUsed(int $supplierId, string $date, string $column, int $id, string $value): int
    {
        $stmt = $this->db->pdo()->prepare("SELECT COALESCE(SUM({$value}), 0) FROM stock_cutoff_evidence
            WHERE supplier_id = ? AND {$column} = ? AND (removed_on IS NULL OR removed_on > ?) FOR UPDATE");
        $stmt->execute([$supplierId, $id, $date]);
        $allocated = (string) $stmt->fetchColumn();
        return $value === 'quantity' ? StockValuation::qtyToT($allocated) : StockValuation::valueToC($allocated);
    }

    private static function positiveDecimal(mixed $value, int $integer, int $scale): bool
    {
        return is_string($value) && preg_match('/^\d{1,' . $integer . '}(?:\.\d{1,' . $scale . '})?$/D', $value) === 1 && (float) $value > 0;
    }
}
