<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Http\IsoDate;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Report\VatLedgerService;
use PDO;

final class StockPriceCreditService
{
    public function __construct(
        private readonly Connection $db,
        private readonly StockDatedCostAdjustment $costs,
        private readonly VatLedgerService $vat,
    ) {}

    public function detail(int $supplierId, int $creditId, array $originals = []): array
    {
        $credit = $this->credit($supplierId, $creditId, false);
        $purchases = $this->originals($credit, $originals);
        $stmt = $this->db->pdo()->prepare('SELECT c.id, c.request_id, c.entry_date, c.known_on, c.reversed_on, c.amount, c.reason,
                c.purchase_id, c.credit_item_id, d.doc_number, l.line_no, a.journal_entry_id, r.journal_entry_id AS reversal_entry_id
            FROM stock_price_credits c
            JOIN stock_dated_cost_adjustments a ON a.supplier_id = c.supplier_id AND a.id = c.adjustment_id
            LEFT JOIN stock_dated_cost_adjustments r ON r.supplier_id = c.supplier_id AND r.id = c.reversal_id
            LEFT JOIN stock_document_lines l ON l.supplier_id = c.supplier_id AND l.id = c.receipt_line_id
            LEFT JOIN stock_documents d ON d.supplier_id = l.supplier_id AND d.id = l.document_id
            WHERE c.supplier_id = ? AND c.credit_id = ? ORDER BY c.id DESC');
        $stmt->execute([$supplierId, $creditId]);
        $history = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $sources = $this->sources($supplierId, $credit, $purchases, false);
        return [
            'purchases' => $purchases, 'parent_id' => $credit['parent_purchase_invoice_id'],
            'items' => array_values($this->availableItems($supplierId, $credit, false)),
            'claim_date' => $this->vat->purchaseClaimInfo($supplierId, [$creditId])[$creditId]['claim_date'] ?? null,
            'sources' => array_map(static fn (array $row): array => array_intersect_key($row, array_flip([
                'id', 'doc_number', 'doc_date', 'line_no', 'stock_item_id', 'purchase_id', 'available', 'vat_rate_snapshot',
            ])), $sources),
            'history' => $history,
        ];
    }

    private function credit(int $supplierId, int $invoiceId, bool $lock): array
    {
        $pdo = $this->db->pdo();
        $query = $pdo->prepare("SELECT p.id, p.vendor_id, p.parent_purchase_invoice_id, j.id AS entry_id, j.entry_date
            FROM purchase_invoices p JOIN journal_entries j ON j.supplier_id = p.supplier_id
                AND j.source_type = 'purchase_invoice' AND j.source_id = p.id AND j.posted_at IS NOT NULL AND j.reversed_by IS NULL
            WHERE p.supplier_id = ? AND p.id = ? AND p.document_kind = 'credit_note' AND p.vendor_id IS NOT NULL
              AND p.status NOT IN ('cancelled','draft') AND COALESCE(p.approval_status,'') NOT IN ('pending','rejected')
            LIMIT 2" . ($lock ? ' FOR UPDATE' : ''));
        $query->execute([$supplierId, $invoiceId]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 1 || !StockAccountingFeatures::enabled($pdo, $supplierId, 'settlements')
            || !StockAccountingMethod::isA($pdo, $supplierId, $rows[0]['entry_date'], $lock)) {
            throw new StockException('stock_match_ineligible', 'Vyberte zaúčtovaný dobropis ve způsobu A se zapnutým vypořádáním pořízení.', 409);
        }
        return $rows[0];
    }

    private function originals(array $credit, array $ids): array
    {
        if ($credit['parent_purchase_invoice_id'] !== null) {
            return [(int) $credit['parent_purchase_invoice_id']];
        }
        if (count($ids) > 50 || array_filter($ids, static fn ($id) => !is_int($id) || $id <= 0)) {
            throw new StockException('invalid_document', 'Vyberte nejvýše 50 původních přijatých faktur.', 422);
        }
        return array_values(array_unique($ids));
    }

    private function availableItems(int $supplierId, array $credit, bool $lock): array
    {
        $query = $this->db->pdo()->prepare('SELECT i.id, i.description, i.vat_rate_snapshot, r.stock_item_id,
                r.account_code, -r.base_amount AS amount,
                (SELECT MAX(s.reversed_on) FROM stock_price_credits s WHERE s.supplier_id = r.supplier_id
                    AND s.credit_id = i.purchase_invoice_id AND s.credit_item_id = i.id) AS last_reversal,
                (SELECT MAX(m.reversed_on) FROM stock_return_matches m WHERE m.supplier_id = r.supplier_id
                    AND m.purchase_invoice_id = i.purchase_invoice_id AND m.purchase_invoice_item_id = i.id) AS last_return
            FROM stock_acquisition_invoice_rows r
            JOIN purchase_invoice_items i ON i.id = r.purchase_invoice_item_id AND i.purchase_invoice_id = ?
            WHERE r.supplier_id = ? AND r.journal_entry_id = ? AND r.base_amount < 0
              AND NOT EXISTS (SELECT 1 FROM stock_price_credits s WHERE s.supplier_id = r.supplier_id
                  AND s.credit_id = i.purchase_invoice_id AND s.credit_item_id = i.id AND s.reversed_on IS NULL)
              AND NOT EXISTS (SELECT 1 FROM stock_return_matches m WHERE m.supplier_id = r.supplier_id
                  AND m.purchase_invoice_id = i.purchase_invoice_id AND m.purchase_invoice_item_id = i.id AND m.reversed_on IS NULL)
            ORDER BY i.order_index, i.id' . ($lock ? ' FOR UPDATE' : ''));
        $query->execute([$credit['id'], $supplierId, $credit['entry_id']]);
        return array_column($query->fetchAll(PDO::FETCH_ASSOC), null, 'id');
    }

    private function sources(int $supplierId, array $credit, array $ids, bool $lock): array
    {
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $query = $this->db->pdo()->prepare("WITH original AS (
            SELECT p.id AS purchase_id, i.id AS item_id, i.vat_rate_snapshot, r.stock_item_id, r.account_code, e.entry_date
            FROM purchase_invoices p
            JOIN journal_entries e ON e.supplier_id = p.supplier_id AND e.source_type = 'purchase_invoice'
                AND e.source_id = p.id AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
            JOIN stock_acquisition_invoice_rows r ON r.supplier_id = e.supplier_id AND r.journal_entry_id = e.id
            JOIN purchase_invoice_items i ON i.purchase_invoice_id = p.id AND i.id = r.purchase_invoice_item_id
            WHERE p.supplier_id = ? AND p.id IN ($in) AND p.vendor_id = ? AND p.document_kind IN ('invoice','receipt')
              AND p.status NOT IN ('cancelled','draft') AND r.base_amount > 0
        ), deliveries AS (
            SELECT o.*, l.id AS line_id, l.value_total - l.extra_cost AS basis, d.doc_date AS matched_on
            FROM original o JOIN stock_documents d ON d.supplier_id = ? AND d.purchase_invoice_id = o.purchase_id
            JOIN stock_document_lines l ON l.supplier_id = d.supplier_id AND l.document_id = d.id AND l.purchase_invoice_item_id = o.item_id
            UNION ALL
            SELECT o.*, m.stock_document_line_id, m.invoice_amount, m.match_date FROM original o
            JOIN stock_purchase_matches m ON m.supplier_id = ? AND m.purchase_invoice_item_id = o.item_id AND m.reversed_at IS NULL
        ), sourced AS (
            SELECT purchase_id, line_id, stock_item_id, account_code, vat_rate_snapshot, MAX(entry_date) AS entry_date,
                   MAX(matched_on) AS matched_on, SUM(basis) AS basis
              FROM deliveries GROUP BY purchase_id, line_id, stock_item_id, account_code, vat_rate_snapshot
        )
        SELECT l.*, d.doc_number, d.warehouse_id, d.description AS document_description, d.doc_date, c.item_type,
               s.purchase_id, s.account_code, s.vat_rate_snapshot, s.entry_date, s.matched_on, s.basis,
               s.basis - COALESCE((SELECT SUM(pc.amount) FROM stock_price_credits pc WHERE pc.supplier_id = l.supplier_id
                   AND pc.receipt_line_id = l.id AND pc.purchase_id = s.purchase_id AND pc.reversed_on IS NULL), 0) AS available
        FROM sourced s JOIN stock_document_lines l ON l.supplier_id = ? AND l.id = s.line_id AND l.stock_item_id = s.stock_item_id
        JOIN stock_items c ON c.supplier_id = l.supplier_id AND c.id = l.stock_item_id
        JOIN stock_documents d ON d.supplier_id = l.supplier_id AND d.id = l.document_id
        WHERE d.status = 'posted' AND d.doc_type = 'receipt' AND d.accounting_purpose = 'receipt' AND d.history_import_job_id IS NULL
          AND d.journal_entry_id IS NOT NULL AND c.item_type IN ('goods', 'material')
        ORDER BY s.purchase_id, l.id LIMIT 501" . ($lock ? ' FOR UPDATE' : ''));
        $query->execute([$supplierId, ...$ids, $credit['vendor_id'], $supplierId, $supplierId, $supplierId]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) > 500) {
            throw new StockException('invalid_document', 'Zúžte výběr původních dodávek na nejvýše 500 řádků.', 422);
        }
        return array_values(array_filter($rows, static fn (array $r): bool => StockValuation::valueToC($r['available']) > 0));
    }

    private function limits(PDO $pdo, int $supplierId, array $lines, array $eligible): array
    {
        $limits = [];
        foreach ($lines as $id => $line) {
            $limits[$id] = StockValuation::proportionalValue(StockValuation::valueToC($line['basis']),
                $eligible[$id], StockValuation::qtyToT($line['qty']));
        }
        $marks = implode(',', array_fill(0, count($lines), '?'));
        $query = $pdo->prepare("SELECT p.receipt_line_id, p.purchase_id, p.amount, SUM(b.quantity) AS original_qty
            FROM stock_price_credits p
            LEFT JOIN stock_dated_cost_breakdown b ON b.supplier_id = p.supplier_id AND b.adjustment_id = p.adjustment_id
                AND b.source_line_id = p.receipt_line_id
            WHERE p.supplier_id = ? AND p.receipt_line_id IN ($marks) AND p.reversed_on IS NULL
            GROUP BY p.id, p.receipt_line_id, p.purchase_id, p.amount");
        $query->execute([$supplierId, ...array_keys($lines)]);
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['receipt_line_id'];
            if ((int) $row['purchase_id'] !== (int) $lines[$id]['purchase_id']) {
                continue;
            }
            $original = bcmul((string) ($row['original_qty'] ?? '0'), (string) StockValuation::QTY_SCALE, 9);
            $previous = StockValuation::valueToC($row['amount']);
            $limits[$id] -= bccomp($original, $eligible[$id], 9) > 0
                ? StockValuation::proportionalValue($previous, $eligible[$id], $original) : $previous;
        }
        return $limits;
    }

    public function settle(int $supplierId, int $creditId, array $input, ?int $actor, bool $confirm): array
    {
        $date = $input['entry_date'] ?? null;
        $known = $input['known_on'] ?? null;
        $id = $input['credit_item_id'] ?? null;
        $ids = $input['purchase_ids'] ?? [];
        $parts = $input['parts'] ?? null;
        $hash = $input['preview_hash'] ?? '';
        $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
        $key = $input['request_id'] ?? '';
        $vatReviewed = ($input['vat_reviewed'] ?? false) === true;
        if (!is_string($date) || !IsoDate::isValid($date) || !is_string($known) || !IsoDate::isValid($known)
            || $known > $date || !is_int($id) || !is_array($ids) || !is_array($parts) || !array_is_list($parts)
            || count($parts) < 1 || count($parts) > 100 || mb_strlen($reason) < 10 || mb_strlen($reason) > 500
            || ($confirm && (!is_string($hash) || !is_string($key) || !preg_match('/^[a-zA-Z0-9._-]{8,64}$/D', $key)))) {
            throw new StockException('invalid_document', 'Vyplňte položku, podklad slevy (10 až 500 znaků), data a rozdělení mezi příjemky.', 422);
        }
        return $this->transaction($supplierId, $date, function (PDO $pdo) use (
            $supplierId, $creditId, $id, $ids, $date, $known, $reason, $parts, $hash, $key, $actor, $confirm, $vatReviewed
        ): array {
            $credit = $this->credit($supplierId, $creditId, true);
            $digest = hash('sha256', json_encode([$hash, $id, $ids, $date, $known, $reason, $parts, $vatReviewed], JSON_THROW_ON_ERROR));
            if ($confirm) {
                $replay = $pdo->prepare('SELECT credit_id, credit_item_id, preview_hash, reversed_on FROM stock_price_credits
                    WHERE supplier_id = ? AND request_id = ? LIMIT 1 FOR UPDATE');
                $replay->execute([$supplierId, $key]);
                if ($prior = $replay->fetch(PDO::FETCH_ASSOC)) {
                    if ($prior['reversed_on'] !== null || (int) $prior['credit_id'] !== $creditId || (int) $prior['credit_item_id'] !== $id
                        || !hash_equals($prior['preview_hash'], $digest)) {
                        throw new StockException('stock_return_preview_changed', 'Tento požadavek již patří k jinému vypořádání.', 409);
                    }
                    return ['request_id' => $key];
                }
            }
            $item = $this->availableItems($supplierId, $credit, true)[$id] ?? null;
            if (!$item || $date < max($credit['entry_date'], $item['last_reversal'], $item['last_return'])) {
                throw new StockException('stock_match_ineligible', 'Položka dobropisu již byla použita nebo datum předchází zaúčtování či stornu.', 409);
            }
            $sources = $this->sources($supplierId, $credit, $this->originals($credit, $ids), true);
            $byLine = [];
            foreach ($sources as $row) {
                if ($row['account_code'] !== $item['account_code'] || $row['vat_rate_snapshot'] !== $item['vat_rate_snapshot']) {
                    continue;
                }
                $byLine[$row['purchase_id'] . ':' . $row['id']] = $row;
            }
            $selected = $allocations = [];
            $manual = isset($parts[0]['amount']);
            foreach ($parts as $part) {
                $lineId = $part['line_id'] ?? null;
                $purchaseId = $part['purchase_id'] ?? null;
                $amount = $part['amount'] ?? null;
                if (!is_int($lineId) || !is_int($purchaseId) || isset($selected[$lineId]) || $manual !== isset($part['amount'])
                    || ($manual && (!is_string($amount) || !preg_match('/^\d{1,14}(\.\d{1,2})?$/D', $amount)))) {
                    throw new StockException('invalid_document', 'Zkontrolujte rozdělení částky. Každý řádek příjemky vyberte pouze jednou.', 422);
                }
                $row = $byLine[$purchaseId . ':' . $lineId] ?? null;
                if (!$row || $date < max($row['doc_date'], $row['entry_date'], $row['matched_on'])
                    || (int) $row['stock_item_id'] !== (int) $item['stock_item_id']
                    || $row['account_code'] !== $item['account_code'] || $row['vat_rate_snapshot'] !== $item['vat_rate_snapshot']
                    || !StockAccountingMethod::isA($pdo, $supplierId, $row['doc_date'], true)) {
                    throw new StockException('stock_match_ineligible', 'Vyberte odpovídající příjemku stejného dodavatele, položky, účtu a sazby DPH.', 409);
                }
                $selected[$lineId] = $row;
                $allocations[$lineId] = $manual ? StockValuation::valueToC($amount) : null;
            }
            ksort($selected);
            $lineage = $this->costs->priceCreditLineage($supplierId, $date, $selected);
            $limits = $this->limits($pdo, $supplierId, $selected, $lineage['eligible']);
            if (min($limits) <= 0) {
                throw new StockException('stock_match_ineligible', 'Na vybrané příjemce po odečtení vratek a slev nezbývá částka k vypořádání.', 409);
            }
            $base = array_sum($limits);
            $remaining = StockValuation::valueToC($item['amount']);
            $preview = ['entry_date' => $date, 'known_on' => $known, 'reason' => $reason, 'total' => $item['amount'], 'parts' => [],
                'claim_date' => $this->vat->purchaseClaimInfo($supplierId, [$creditId])[$creditId]['claim_date'] ?? null];
            $plans = [];
            foreach ($selected as $lineId => $line) {
                $limit = $limits[$lineId];
                $value = $allocations[$lineId] ?? StockValuation::proportionalValue($remaining, (string) $limit, (string) $base);
                if ($value <= 0 || $value > $limit || $value > $remaining) {
                    throw new StockException('stock_match_ineligible', 'Sleva musí být kladná a nesmí překročit pořizovací cenu po odečtení vratek a předchozích slev.', 409);
                }
                $base -= $limit;
                $remaining -= $value;
                $doc = self::document($line);
                $plan = $this->costs->plan($supplierId, $doc, $date, [self::component($line, -$value, $item['account_code'])], creditLineage: $lineage);
                $preview['parts'][] = [
                    'line_id' => $lineId, 'purchase_id' => $line['purchase_id'], 'doc_number' => $doc['doc_number'],
                    'eligible_basis' => StockValuation::cToDecimal($limit),
                    'amount' => StockValuation::cToDecimal($value), 'stock' => StockValuation::cToDecimal($plan['stock']),
                    'expense' => StockValuation::cToDecimal($plan['expense']), 'fingerprint' => $plan['fingerprint'],
                    'breakdown' => StockDatedCostAdjustment::breakdown($plan),
                ];
                $plans[] = [$doc, $plan];
            }
            if ($remaining !== 0) {
                throw new StockException('invalid_document', 'Součet částek musí přesně odpovídat celé položce dobropisu.', 422);
            }
            $preview['preview_hash'] = hash('sha256', json_encode([$supplierId, $credit, $item, $preview], JSON_THROW_ON_ERROR));
            if (!$confirm) {
                return $preview;
            }
            if (!hash_equals($preview['preview_hash'], $hash)) {
                throw new StockException('stock_return_preview_changed', 'Změnily se podklady slevy. Ověřte nový náhled.', 409);
            }
            if (!$vatReviewed && $preview['claim_date'] !== null && substr($known, 0, 7) !== substr($preview['claim_date'], 0, 7)) {
                throw new StockException('invalid_document', 'Den zjištění slevy se liší od měsíce v Knize DPH. Ověřte období opravy odpočtu podle § 74 a potvrďte kontrolu.', 422);
            }
            $insert = $pdo->prepare('INSERT INTO stock_price_credits
                (supplier_id, credit_id, credit_item_id, credit_entry_id, purchase_id, receipt_line_id, adjustment_id,
                 entry_date, known_on, amount, account_code, reason, request_id, preview_hash, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($plans as $index => [$doc, $plan]) {
                $part = $preview['parts'][$index];
                $adjustment = $this->apply($supplierId, $creditId, $doc, $plan, $actor);
                $insert->execute([$supplierId, $creditId, $id, $credit['entry_id'], $part['purchase_id'], $part['line_id'],
                    $adjustment, $date, $known, $part['amount'], $item['account_code'], $reason, $key, $digest, $actor]);
            }
            return ['request_id' => $key];
        });
    }

    public function reverse(int $supplierId, int $creditId, string $key, string $date, ?int $actor): array
    {
        if (!IsoDate::isValid($date)) {
            throw new StockException('invalid_document', 'Zadejte datum storna slevy.', 422);
        }
        return $this->transaction($supplierId, $date, function (PDO $pdo) use ($supplierId, $creditId, $key, $date, $actor): array {
            $this->credit($supplierId, $creditId, true);
            $query = $pdo->prepare('SELECT l.*, d.doc_number, d.warehouse_id, d.description AS document_description,
                    d.doc_date, i.item_type, p.entry_date, p.amount, p.account_code, p.adjustment_id, p.reversed_on, p.id AS credit_part
                FROM stock_price_credits p
                JOIN stock_document_lines l ON l.supplier_id = p.supplier_id AND l.id = p.receipt_line_id
                JOIN stock_documents d ON d.supplier_id = l.supplier_id AND d.id = l.document_id
                JOIN stock_items i ON i.supplier_id = l.supplier_id AND i.id = l.stock_item_id
                WHERE p.supplier_id = ? AND p.credit_id = ? AND p.request_id = ? ORDER BY p.id DESC FOR UPDATE');
            $query->execute([$supplierId, $creditId, $key]);
            $lines = $query->fetchAll(PDO::FETCH_ASSOC);
            if (!$lines || $date < $lines[0]['entry_date']) {
                throw new StockException('stock_match_ineligible', 'Ověřte původní slevu a datum storna.', 409);
            }
            $update = $pdo->prepare('UPDATE stock_price_credits SET reversed_on = ?, reversal_id = ?, reversed_by = ?
                WHERE supplier_id = ? AND id = ?');
            foreach ($lines as $line) {
                if ($line['reversed_on'] !== null) {
                    continue;
                }
                $doc = self::document($line);
                $plan = $this->costs->plan($supplierId, $doc, $date,
                    [self::component($line, StockValuation::valueToC($line['amount']), $line['account_code'])],
                    reverse: ['correction_date' => $line['entry_date'], 'adjustment_id' => (int) $line['adjustment_id']]);
                $reversal = $this->apply($supplierId, $creditId, $doc, $plan, $actor);
                $update->execute([$date, $reversal, $actor, $supplierId, $line['credit_part']]);
            }
            return ['request_id' => $key];
        });
    }

    private function apply(int $supplierId, int $creditId, array $doc, array $plan, ?int $actor): int
    {
        $id = $this->costs->apply($supplierId, $doc, $plan, $actor);
        if (!$id) {
            throw new StockException('stock_match_ineligible', 'Chybí účetní zápis slevy.', 409);
        }
        $this->db->pdo()->prepare('UPDATE stock_dated_cost_adjustments SET price_credit_invoice_id = ?
            WHERE supplier_id = ? AND id = ?')->execute([$creditId, $supplierId, $id]);
        return $id;
    }

    private static function document(array $line): array
    {
        return ['id' => (int) $line['document_id'], 'doc_date' => $line['doc_date'], 'doc_number' => $line['doc_number'],
            'warehouse_id' => (int) $line['warehouse_id'], 'description' => $line['document_description']];
    }

    private static function component(array $line, int $amount, string $account): array
    {
        return ['line_id' => (int) $line['id'], 'line' => $line, 'amount' => $amount,
            'acquisition_account' => $account, 'source_account' => null];
    }

    private function transaction(int $supplierId, string $date, callable $work): array
    {
        $guard = new DimensionPeriodGuard($this->db);
        $pdo = $this->db->pdo();
        try {
            return TransactionFailure::retrying($pdo, fn (): array =>
                $guard->transaction(function () use ($guard, $supplierId, $date, $work, $pdo): array {
                    $guard->lockPeriods($supplierId);
                    StockFifoAccountingService::lockSupplierForStock($pdo, $supplierId, $date, requireExclusive: true);
                    return $work($pdo);
                }));
        } catch (PostingException $e) {
            throw new StockException($e->errorCode, $e->getMessage(), $e->httpStatus, $e->context);
        }
    }
}
