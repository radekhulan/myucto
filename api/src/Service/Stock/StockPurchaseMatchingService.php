<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Http\IsoDate;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\PostingService;
use PDO;

final class StockPurchaseMatchingService
{
    public function __construct(
        private readonly Connection $db,
        private readonly AccountingPeriodRepository $periods,
        private readonly PostingService $posting,
        private readonly StockUnitConverter $units,
        private readonly StockDocumentService $documents,
        private readonly StockDatedCostAdjustment $datedCosts,
    ) {}

    public function detail(int $supplierId, int $invoiceId, string $receiptNumber = ''): array
    {
        $invoice = $this->invoice($supplierId, $invoiceId);
        $date = $this->postingDate($supplierId, $invoice);
        if (in_array($invoice['approval_status'], ['pending', 'rejected'], true)
            || !StockAccountingMethod::isA($this->db->pdo(), $supplierId, $date)
            || !(new DocumentPostingGroup($this->db))->hasActive($supplierId, 'purchase_invoice', $invoiceId)) {
            return ['enabled' => false, 'dated_costs_enabled' => false, 'items' => [], 'receipts' => [], 'matches' => []];
        }

        $items = $this->invoiceItems($supplierId, $invoiceId, $date);
        $used = self::usedInvoiceItems($this->db->pdo(), $supplierId, $invoiceId);
        $output = [];
        foreach ($items as $item) {
            $id = (int) $item['id'];
            $remainingQty = $item['quantity_t'] - ($used[$id]['qty'] ?? 0);
            if ($remainingQty > 0) {
                $output[] = [
                    'id' => $id,
                    'stock_item_id' => $item['stock_item_id'],
                    'description' => $item['description'],
                    'remaining_qty' => StockValuation::tToDecimal($remainingQty),
                    'remaining_value' => StockValuation::cToDecimal($item['value_c'] - ($used[$id]['value'] ?? 0)),
                ];
            }
        }

        $matches = $this->db->pdo()->prepare(
            'SELECT m.id, m.quantity, m.invoice_amount, m.receipt_amount, m.match_date,
                    l.description, d.doc_number, m.partner_evidence, d.id AS stock_document_id, a.entry_date AS correction_date,
                    a.journal_entry_id AS correction_entry_id
               FROM purchase_invoices p
               JOIN purchase_invoice_items l ON l.purchase_invoice_id = p.id
               JOIN stock_purchase_matches m ON m.supplier_id = p.supplier_id AND m.purchase_invoice_item_id = l.id
               JOIN stock_document_lines dl ON dl.supplier_id = m.supplier_id AND dl.id = m.stock_document_line_id
               JOIN stock_documents d ON d.supplier_id = dl.supplier_id AND d.id = dl.document_id
               LEFT JOIN stock_dated_cost_adjustments a ON a.supplier_id = m.supplier_id AND a.match_id = m.id
              WHERE p.supplier_id = ? AND p.id = ? AND m.reversed_at IS NULL
              ORDER BY m.id'
        );
        $matches->execute([$supplierId, $invoiceId]);
        $existing = $matches->fetchAll(PDO::FETCH_ASSOC);
        $receipts = $receiptNumber === '' ? [] : $this->receiptLinesByNumber($supplierId, $receiptNumber);
        return ['enabled' => $output !== [] || $existing !== [],
            'dated_costs_enabled' => StockAccountingFeatures::enabled($this->db->pdo(), $supplierId, 'settlements'),
            'items' => $output, 'receipts' => $receipts, 'matches' => $existing];
    }

    /** @return array{id:int,invoice_amount:string,receipt_amount:string} */
    public function create(
        int $supplierId, int $invoiceId, int $itemId, int $lineId, string $quantity, bool $correctPrice, string $requestId, ?int $userId,
        ?string $expectedDifference = null, ?string $expectedImpact = null, ?string $correctionDate = null, ?string $partnerEvidence = null,
    ): array {
        if (preg_match('/^\d{1,11}(\.\d{1,3})?$/D', $quantity) !== 1 || StockValuation::qtyToT($quantity) <= 0) {
            throw new StockException('invalid_document', 'Zadejte kladné množství nejvýše na tři desetinná místa.');
        }
        if (preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $requestId) !== 1) {
            throw new StockException('invalid_document', 'Chybí platný identifikátor požadavku.');
        }
        $qty = StockValuation::qtyToT($quantity);
        return $this->transaction(function () use ($supplierId, $invoiceId, $itemId, $lineId, $qty, $correctPrice, $requestId, $userId, $expectedDifference, $expectedImpact, $correctionDate, $partnerEvidence): array {
            $date = date('Y-m-d');
            $pdo = $this->db->pdo();
            StockFifoAccountingService::lockSupplierForStock($pdo, $supplierId, $date, requireExclusive: true);
            $invoice = $this->invoice($supplierId, $invoiceId, true);
            $previous = $pdo->prepare(
                'SELECT m.id, m.purchase_invoice_item_id, m.stock_document_line_id, m.quantity, m.invoice_amount,
                        m.receipt_amount, m.partner_evidence, m.reversed_at, i.purchase_invoice_id
                   FROM stock_purchase_matches m
                   LEFT JOIN purchase_invoice_items i ON i.id = m.purchase_invoice_item_id
                  WHERE m.supplier_id = ? AND m.request_id = ? FOR UPDATE'
            );
            $previous->execute([$supplierId, $requestId]);
            $match = $previous->fetch(PDO::FETCH_ASSOC);
            if ($match !== false) {
                if (trim((string) $partnerEvidence) !== (string) $match['partner_evidence']
                    || $match['reversed_at'] !== null || (int) $match['purchase_invoice_id'] !== $invoiceId
                    || (int) $match['purchase_invoice_item_id'] !== $itemId
                    || (int) $match['stock_document_line_id'] !== $lineId || StockValuation::qtyToT($match['quantity']) !== $qty) {
                    throw new StockException('stock_match_ineligible', 'Identifikátor požadavku již patří jinému párování.', 409);
                }
                return ['id' => (int) $match['id'], 'invoice_amount' => $match['invoice_amount'], 'receipt_amount' => $match['receipt_amount']];
            }
            $invoiceDate = $this->postingDate($supplierId, $invoice, true);
            $line = $this->receiptLine($supplierId, $lineId, true);
            $group = new DocumentPostingGroup($this->db);
            $invoiceEntries = $group->active($supplierId, 'purchase_invoice', $invoiceId, true);
            if (in_array($invoice['approval_status'], ['pending', 'rejected'], true)
                || !StockAccountingMethod::isA($pdo, $supplierId, $invoiceDate, true)
                || !StockAccountingMethod::isA($pdo, $supplierId, $line['doc_date'], true)
                || $invoiceEntries === []) {
                throw new StockException('stock_match_ineligible', 'Párování vyžaduje zaúčtovanou přijatou fakturu a příjemku ve způsobu A.', 409);
            }
            $earliest = max($invoiceDate, $line['doc_date'], StockMatchEvidence::earliest($pdo, $supplierId, $itemId, $lineId));
            $matchDate = $correctionDate ?? max($date, $earliest);
            if ($matchDate < $earliest) {
                throw new StockException('stock_dated_cost_period', 'Nejdřívější datum párování je ' . $earliest . '.', 409, ['correction_date' => $earliest]);
            }

            $item = $this->invoiceItems($supplierId, $invoiceId, $invoiceDate)[$itemId] ?? null;
            if ($item === null || (int) $line['stock_item_id'] !== $item['stock_item_id']
                || ($line['order_vendor_id'] !== null && (int) $line['order_vendor_id'] !== (int) $invoice['vendor_id'])
                || ($item['purchase_order_line_id'] !== null && $line['purchase_order_line_id'] !== null
                    && (int) $item['purchase_order_line_id'] !== (int) $line['purchase_order_line_id'])) {
                throw new StockException('stock_match_ineligible', 'Položky párujte na stejné skladové kartě a u stejného dodavatele a objednávky.', 409);
            }
            try {
                $receiptAccount = $this->posting->stockAcquisitionAccountCode($supplierId, $line['item_type'], $line['doc_date'], true);
            } catch (PostingException $e) {
                throw new StockException($e->errorCode, $e->getMessage(), $e->httpStatus);
            }
            if ($item['account_code'] !== $receiptAccount) {
                throw new StockException('stock_match_ineligible', 'Faktura a příjemka mají odlišné analytiky účtu pořízení.', 409);
            }

            $vendor = $invoice['vendor_id'] === null ? null : (int) $invoice['vendor_id'];
            $evidence = StockMatchEvidence::partner($pdo, $supplierId, $lineId, $vendor, $partnerEvidence, false);
            $invoiceUsed = self::usedInvoiceItems($pdo, $supplierId, $invoiceId, true)[$itemId] ?? ['qty' => 0, 'value' => 0];
            $receivedQty = StockValuation::qtyToT($line['qty']);
            $receivedValue = StockValuation::valueToC($line['value_total']) - StockValuation::valueToC($line['extra_cost']);
            $invoiceEntryIds = array_map('intval', array_column($invoiceEntries, 'id'));
            $receiptEntryId = (int) $line['journal_entry_id'];
            $journalLines = $group->lines($supplierId, [...$invoiceEntryIds, $receiptEntryId], true);
            $purchaseProof = $item['value_c'] === 0;
            $receiptProof = $receivedValue === 0;
            foreach ($journalLines as $journal) {
                if ($journal['account_code'] !== $receiptAccount) {
                    continue;
                }
                $entry = (int) $journal['entry_id'];
                $purchaseProof = $purchaseProof || ($journal['side'] === 'debit' && in_array($entry, $invoiceEntryIds, true));
                $receiptProof = $receiptProof || ($journal['side'] === 'credit' && $entry === $receiptEntryId);
            }
            if (!$purchaseProof || !$receiptProof) {
                throw new StockException('stock_match_ineligible', 'Původní účetní zápisy neobsahují shodnou analytiku účtu pořízení.', 409);
            }
            $receiptUsed = $this->usedReceiptLine($supplierId, $lineId, true);
            if ($qty + $invoiceUsed['qty'] > $item['quantity_t'] || $qty + $receiptUsed['qty'] > $receivedQty) {
                throw new StockException('over_receipt', 'Množství přesahuje nepřiřazenou část faktury nebo příjemky.', 409);
            }
            $invoiceAmount = self::allocatedPart($item['value_c'], $item['quantity_t'], $invoiceUsed, $qty);
            $receiptAmount = self::allocatedPart($receivedValue, $receivedQty, $receiptUsed, $qty);
            if ($invoiceAmount < 0 || $receiptAmount < 0) {
                throw new StockException('stock_match_price_difference', 'Nevypořádaná část pořízení má zápornou hodnotu.', 409);
            }
            $difference = $invoiceAmount - $receiptAmount;
            $priceCorrection = 0;
            $plan = null;
            if ($difference !== 0) {
                $differenceText = StockValuation::cToDecimal($difference);
                $context = [
                    'invoice_amount' => StockValuation::cToDecimal($invoiceAmount),
                    'receipt_amount' => StockValuation::cToDecimal($receiptAmount),
                    'difference' => $differenceText,
                ];
                $doc = self::receiptDocument($line);
                if ($correctionDate !== null || $this->datedCosts->requiresDatedCost($supplierId, $doc)) {
                    $datedDate = $correctionDate ?? $matchDate;
                    if ($datedDate < max($line['doc_date'], $invoiceDate)) {
                        throw new StockException('stock_dated_cost_period', 'Datum vypořádání musí následovat po příjemce i zaúčtování faktury.', 409);
                    }
                    $context['correction_date'] = $datedDate;
                    if ($correctionDate !== null || $this->datedCosts->dateAvailable($supplierId, $datedDate, true)) {
                        $plan = $this->datedCosts->plan($supplierId, $doc, $datedDate, [self::component($line, $difference, $receiptAccount)]);
                        $context += [
                            'stock_value' => StockValuation::cToDecimal($plan['stock']),
                            'expense_value' => StockValuation::cToDecimal($plan['expense']),
                            'expected_impact' => $plan['fingerprint'],
                            'breakdown' => StockDatedCostAdjustment::breakdown($plan),
                        ];
                    }
                    if ($plan === null || !$correctPrice || $expectedDifference !== $differenceText || $expectedImpact === null
                        || !hash_equals($plan['fingerprint'], $expectedImpact)) {
                        throw new StockException('stock_match_price_difference', 'Potvrďte rozdíl pořizovací ceny a dopad dodatečného zaúčtování.', 409, $context);
                    }
                    $matchDate = $datedDate;
                } elseif ($correctPrice && $expectedDifference === $differenceText) {
                    $this->documents->correctReceiptBase(
                        $supplierId, (int) $line['document_id'], [$lineId => StockValuation::cToDecimal($receivedValue + $difference)], $userId,
                    );
                    $receiptAmount = $invoiceAmount;
                    $priceCorrection = $difference;
                } else {
                    throw new StockException('stock_match_price_difference', 'Faktura a příjemka mají rozdílnou pořizovací cenu.', 409, $context);
                }
            }
            $this->lockPeriod($supplierId, $matchDate);

            $stmt = $pdo->prepare(
                'INSERT INTO stock_purchase_matches
                    (supplier_id, purchase_invoice_item_id, stock_document_line_id, request_id, quantity,
                     invoice_amount, receipt_amount, receipt_price_correction, match_date, created_by, vendor_id, partner_evidence)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $invoiceAmount = StockValuation::cToDecimal($invoiceAmount);
            $receiptAmount = StockValuation::cToDecimal($receiptAmount);
            $stmt->execute([
                $supplierId, $itemId, $lineId, $requestId, StockValuation::tToDecimal($qty), $invoiceAmount,
                $receiptAmount, StockValuation::cToDecimal($priceCorrection), $matchDate, $userId, $vendor, $evidence,
            ]);
            $id = (int) $pdo->lastInsertId();
            if ($plan !== null) {
                $this->datedCosts->apply($supplierId, self::receiptDocument($line), $plan, $userId, $id);
            }
            return ['id' => $id, 'invoice_amount' => $invoiceAmount, 'receipt_amount' => $receiptAmount];
        });
    }

    public function unlink(int $supplierId, int $invoiceId, int $matchId, ?int $userId, ?string $correctionDate = null): void
    {
        $this->transaction(function () use ($supplierId, $invoiceId, $matchId, $userId, $correctionDate): void {
            $pdo = $this->db->pdo();
            StockFifoAccountingService::lockSupplierForStock($pdo, $supplierId, $correctionDate ?? date('Y-m-d'), requireExclusive: true);
            $this->invoice($supplierId, $invoiceId, true);
            $stmt = $this->db->pdo()->prepare(
                'SELECT m.match_date, m.reversed_at, m.stock_document_line_id, m.receipt_price_correction,
                        j.amount AS dated_amount, j.entry_date AS correction_date, j.journal_entry_id, j.id AS adjustment_id
                   FROM stock_purchase_matches m JOIN purchase_invoice_items l ON l.id = m.purchase_invoice_item_id
                   LEFT JOIN stock_dated_cost_adjustments j ON j.supplier_id = m.supplier_id AND j.match_id = m.id
                  WHERE m.supplier_id = ? AND m.id = ? AND l.purchase_invoice_id = ? ORDER BY j.id LIMIT 1 FOR UPDATE'
            );
            $stmt->execute([$supplierId, $matchId, $invoiceId]);
            $match = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($match === false) {
                throw new StockException('not_found', 'Skladové spárování nenalezeno.', 404);
            }
            if ($match['reversed_at'] !== null) {
                return;
            }
            StockAcquisitionCaseGuard::match($this->db->pdo(), $supplierId, $matchId);
            $credit = $pdo->prepare('SELECT id FROM stock_price_credits WHERE supplier_id = ? AND receipt_line_id = ?
                AND purchase_id = ? AND reversed_on IS NULL LIMIT 1 FOR UPDATE');
            $credit->execute([$supplierId, $match['stock_document_line_id'], $invoiceId]);
            if ($credit->fetchColumn()) {
                throw new StockException('stock_match_in_use', 'Před zrušením vazby stornujte cenovou slevu.', 409);
            }
            $date = $correctionDate ?? max(date('Y-m-d'), $match['match_date']);
            if ($date < $match['match_date']) {
                throw new StockException('stock_dated_cost_period', 'Storno nesmí předcházet původnímu spárování.', 409);
            }
            $this->lockPeriod($supplierId, $date);
            if ($match['dated_amount'] !== null) {
                $line = $this->receiptLine($supplierId, (int) $match['stock_document_line_id'], true);
                $accounts = $pdo->prepare('SELECT DISTINCT counter_account_code FROM stock_dated_cost_breakdown
                    WHERE supplier_id = ? AND adjustment_id = ?');
                $accounts->execute([$supplierId, $match['adjustment_id']]);
                $codes = $accounts->fetchAll(PDO::FETCH_COLUMN);
                if ($codes === []) {
                    $journal = (new DocumentPostingGroup($this->db))->lines($supplierId, [(int) $match['journal_entry_id']], true);
                    $accountPrefix = $line['item_type'] === 'material' ? '111' : '131';
                    $codes = array_values(array_filter(array_unique(array_column($journal, 'account_code')),
                        static fn (string $code): bool => str_starts_with($code, $accountPrefix)));
                }
                if (count($codes) !== 1) {
                    throw new StockException('stock_match_ineligible', 'Původní zápis opravy nemá jednoznačný účet pořízení.', 409);
                }
                $doc = self::receiptDocument($line);
                $plan = $this->datedCosts->plan($supplierId, $doc, $date, [
                    self::component($line, -StockValuation::valueToC($match['dated_amount']), $codes[0]),
                ], reverse: $match);
                $this->datedCosts->apply($supplierId, $doc, $plan, $userId, $matchId);
            }
            $correction = StockValuation::valueToC($match['receipt_price_correction']);
            if ($correction !== 0) {
                $lineId = (int) $match['stock_document_line_id'];
                $line = $this->receiptLine($supplierId, $lineId, true);
                $base = StockValuation::valueToC($line['value_total']) - StockValuation::valueToC($line['extra_cost']);
                $this->documents->correctReceiptBase(
                    $supplierId, (int) $line['document_id'], [$lineId => StockValuation::cToDecimal($base - $correction)], $userId,
                );
            }
            $this->db->pdo()->prepare('UPDATE stock_purchase_matches SET reversed_at = NOW(), reversed_by = ?, reversed_on = ?
                WHERE supplier_id = ? AND id = ?')->execute([$userId, $date, $supplierId, $matchId]);
        });
    }

    public static function guardReceiptReversal(PDO $pdo, int $supplierId, int $receiptId): void
    {
        StockAcquisitionCaseGuard::receipt($pdo, $supplierId, $receiptId);
        $credit = $pdo->prepare('SELECT c.id FROM stock_document_lines l
            JOIN stock_price_credits c ON c.supplier_id = l.supplier_id AND c.receipt_line_id = l.id
            WHERE l.supplier_id = ? AND l.document_id = ? AND c.reversed_on IS NULL LIMIT 1 FOR UPDATE');
        $credit->execute([$supplierId, $receiptId]);
        if ($credit->fetchColumn()) {
            throw new StockException('stock_match_in_use', 'Před stornem příjemky zrušte její cenovou slevu.', 409);
        }
        $stmt = $pdo->prepare(
            'SELECT 1
               FROM stock_document_lines l
               JOIN stock_purchase_matches m ON m.supplier_id = l.supplier_id AND m.stock_document_line_id = l.id
              WHERE l.supplier_id = ? AND l.document_id = ? AND m.reversed_at IS NULL
              LIMIT 1 FOR UPDATE'
        );
        $stmt->execute([$supplierId, $receiptId]);
        if ($stmt->fetchColumn() !== false) {
            throw new StockException('stock_match_in_use', 'Před stornem příjemky zrušte její spárování s přijatou fakturou.', 409);
        }
    }

    /** @return array<int,array{qty:int,value:int}> */
    public static function usedInvoiceItems(PDO $pdo, int $supplierId, int $invoiceId, bool $lock = false): array
    {
        $suffix = $lock ? ' FOR UPDATE' : '';
        $direct = $pdo->prepare(
            "SELECT l.purchase_invoice_item_id AS item_id, SUM(l.qty) AS qty, SUM(l.value_total - l.extra_cost) AS value_total
               FROM stock_documents d JOIN stock_document_lines l ON l.supplier_id = d.supplier_id AND l.document_id = d.id
              WHERE d.supplier_id = ? AND d.purchase_invoice_id = ? AND d.doc_type = 'receipt' AND d.status = 'posted'
                AND l.purchase_invoice_item_id IS NOT NULL
              GROUP BY l.purchase_invoice_item_id{$suffix}"
        );
        $direct->execute([$supplierId, $invoiceId]);
        $used = [];
        foreach ($direct->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $used[(int) $row['item_id']] = ['qty' => StockValuation::qtyToT($row['qty']), 'value' => StockValuation::valueToC($row['value_total'])];
        }
        $matched = $pdo->prepare(
            "SELECT m.purchase_invoice_item_id AS item_id, SUM(m.quantity) AS qty, SUM(m.invoice_amount) AS value_total
               FROM purchase_invoices p
               JOIN purchase_invoice_items i ON i.purchase_invoice_id = p.id
               JOIN stock_purchase_matches m ON m.supplier_id = p.supplier_id AND m.purchase_invoice_item_id = i.id
               JOIN stock_document_lines l ON l.supplier_id = m.supplier_id AND l.id = m.stock_document_line_id
               JOIN stock_documents d ON d.supplier_id = l.supplier_id AND d.id = l.document_id
              WHERE p.supplier_id = ? AND p.id = ? AND m.reversed_at IS NULL AND d.status = 'posted'
              GROUP BY m.purchase_invoice_item_id{$suffix}"
        );
        $matched->execute([$supplierId, $invoiceId]);
        foreach ($matched->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['item_id'];
            $used[$id] = [
                'qty' => ($used[$id]['qty'] ?? 0) + StockValuation::qtyToT($row['qty']),
                'value' => ($used[$id]['value'] ?? 0) + StockValuation::valueToC($row['value_total']),
            ];
        }
        return $used;
    }

    private function invoice(int $supplierId, int $invoiceId, bool $lock = false): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT id, vendor_id, tax_date, issue_date, status, approval_status
               FROM purchase_invoices
              WHERE supplier_id = ? AND id = ? AND document_kind IN ('invoice', 'receipt') AND status <> 'cancelled'"
                . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$supplierId, $invoiceId]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($invoice === false) {
            throw new StockException('stock_match_ineligible', 'Pro párování vyberte platnou přijatou fakturu nebo účtenku.', 409);
        }
        return $invoice;
    }

    private function postingDate(int $supplierId, array $invoice, bool $lock = false): string
    {
        return $this->posting->sourcePostingDate($supplierId, 'purchase_invoice', (int) $invoice['id'], $lock)
            ?? PostingService::documentPostingDate($invoice);
    }

    private function invoiceItems(int $supplierId, int $invoiceId, string $date): array
    {
        try {
            $costs = $this->posting->purchaseStockAcquisitionItems($supplierId, $invoiceId, $date);
        } catch (PostingException $e) {
            throw new StockException($e->errorCode, $e->getMessage(), $e->httpStatus);
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT i.id, i.description, i.quantity, i.unit, i.purchase_order_line_id
               FROM purchase_invoices p JOIN purchase_invoice_items i ON i.purchase_invoice_id = p.id
              WHERE p.supplier_id = ? AND p.id = ? ORDER BY i.order_index, i.id'
        );
        $stmt->execute([$supplierId, $invoiceId]);
        $rows = array_intersect_key(array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id'), $costs);
        $ratios = $this->units->ratios($supplierId, array_map(static fn (int $id): array => [
            'stock_item_id' => $costs[$id]['stock_item_id'], 'unit' => $rows[$id]['unit'],
        ], array_keys($rows)));
        $position = 0;
        foreach ($rows as $id => &$row) {
            $ratio = $ratios[$position++];
            $row += $costs[$id] + [
                'quantity_t' => StockValuation::qtyToT($costs[$id]['base_quantity'] ?? StockUnitConverter::applyRatio($row['quantity'], $ratio['numerator'], $ratio['denominator'])),
                'value_c' => StockValuation::valueToC($costs[$id]['amount']),
            ];
        }
        unset($row);
        return $rows;
    }

    private function receiptLine(int $supplierId, int $lineId, bool $lock): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT l.*, d.doc_date, d.doc_number, d.journal_entry_id, d.warehouse_id, d.description AS document_description,
                    c.item_type, o.vendor_id AS order_vendor_id
               FROM stock_document_lines l
               JOIN stock_documents d ON d.supplier_id = l.supplier_id AND d.id = l.document_id
               JOIN stock_items c ON c.supplier_id = l.supplier_id AND c.id = l.stock_item_id
               LEFT JOIN purchase_orders o ON o.supplier_id = d.supplier_id AND o.id = d.purchase_order_id
              WHERE l.supplier_id = ? AND l.id = ? AND l.purchase_invoice_item_id IS NULL
                AND d.status = 'posted' AND d.doc_type = 'receipt' AND d.accounting_purpose = 'receipt'
                AND d.journal_entry_id IS NOT NULL AND d.purchase_invoice_id IS NULL
                AND d.history_import_job_id IS NULL"
                . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$supplierId, $lineId]);
        $line = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($line === false) {
            throw new StockException('stock_match_ineligible', 'Vyberte zaúčtovanou nákupní příjemku způsobu A bez přímé vazby na fakturu.', 409);
        }
        return $line;
    }

    private static function receiptDocument(array $line): array
    {
        return ['id' => (int) $line['document_id'], 'doc_date' => $line['doc_date'], 'doc_number' => $line['doc_number'],
            'warehouse_id' => (int) $line['warehouse_id'], 'description' => $line['document_description']];
    }

    private static function component(array $line, int $amount, string $account): array
    {
        return ['line_id' => (int) $line['id'], 'line' => $line, 'amount' => $amount,
            'acquisition_account' => $account, 'source_account' => null];
    }

    private function receiptLinesByNumber(int $supplierId, string $receiptNumber): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT l.id, l.stock_item_id, i.name, d.doc_number, d.partner_name, d.id AS stock_document_id,
                    l.qty - COALESCE(SUM(m.quantity), 0) AS remaining_qty,
                    l.value_total - l.extra_cost - COALESCE(SUM(m.receipt_amount), 0) AS remaining_value
               FROM stock_documents d
               JOIN stock_document_lines l ON l.supplier_id = d.supplier_id AND l.document_id = d.id
               JOIN stock_items i ON i.supplier_id = l.supplier_id AND i.id = l.stock_item_id
               LEFT JOIN stock_purchase_matches m ON m.supplier_id = l.supplier_id AND m.stock_document_line_id = l.id AND m.reversed_at IS NULL
              WHERE d.supplier_id = ? AND d.doc_number = ? AND d.status = 'posted' AND d.doc_type = 'receipt'
                AND d.journal_entry_id IS NOT NULL AND d.purchase_invoice_id IS NULL AND d.history_import_job_id IS NULL
                AND d.accounting_purpose = 'receipt' AND l.purchase_invoice_item_id IS NULL
              GROUP BY l.id, l.stock_item_id, i.name, d.doc_number, d.partner_name, d.id, l.qty, l.value_total, l.extra_cost
              HAVING remaining_qty > 0 ORDER BY l.id"
        );
        $stmt->execute([$supplierId, $receiptNumber]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function usedReceiptLine(int $supplierId, int $lineId, bool $lock): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT COALESCE(SUM(quantity), 0) AS qty, COALESCE(SUM(receipt_amount), 0) AS value_total
               FROM stock_purchase_matches WHERE supplier_id = ? AND stock_document_line_id = ? AND reversed_at IS NULL'
                . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$supplierId, $lineId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return ['qty' => StockValuation::qtyToT($row['qty']), 'value' => StockValuation::valueToC($row['value_total'])];
    }

    private static function allocatedPart(int $value, int $quantity, array $used, int $requested): int
    {
        $free = $quantity - $used['qty'];
        return (int) round(($value - $used['value']) * ($requested / $free));
    }

    private function lockPeriod(int $supplierId, string $date): void
    {
        if (!IsoDate::isValid($date)) {
            throw new StockException('invalid_document', 'Zadejte platné datum spárování nebo storna.');
        }
        $period = $this->periods->findForDateForUpdate($supplierId, $date);
        if (($period['status'] ?? null) !== 'open' || $period['approved_at'] !== null
            || ($this->posting->currentLockedUntil($supplierId) ?? '') >= $date) {
            throw new StockException('period_not_open', 'Párování vyžaduje otevřené účetní období.', 409);
        }
    }

    private function transaction(callable $work): mixed
    {
        $pdo = $this->db->pdo();
        return TransactionFailure::retrying($pdo, function () use ($pdo, $work): mixed {
            $own = !$pdo->inTransaction();
            if ($own) {
                $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                $pdo->beginTransaction();
            }
            try {
                $result = $work();
                if ($own) {
                    $pdo->commit();
                }
                return $result;
            } catch (\Throwable $e) {
                if ($own && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        });
    }
}
