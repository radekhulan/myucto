<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Http\IsoDate;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\PostingService;
use PDO;

final class StockReturnMatchingService
{
    public const SOURCE = 'stock_return_match';

    public function __construct(private readonly Connection $db, private readonly PostingService $posting) {}

    public function detail(int $supplierId, int $invoiceId, string $number): array
    {
        $matches = $this->matches($supplierId, $invoiceId);
        $invoice = $this->credit($supplierId, $invoiceId, false);
        $empty = ['enabled' => false, 'credit_entry_date' => null, 'items' => [], 'returns' => [], 'matches' => $matches];
        if (!$invoice || !StockAccountingFeatures::enabled($this->db->pdo(), $supplierId, 'settlements')
            || !StockAccountingMethod::isA($this->db->pdo(), $supplierId, $invoice['entry_date'])) {
            return $empty;
        }
        $items = $this->creditRows($supplierId, $invoice, false);
        if ($items === []) {
            $history = $this->db->pdo()->prepare('SELECT id FROM stock_price_credits WHERE supplier_id = ? AND credit_id = ? LIMIT 1');
            $history->execute([$supplierId, $invoiceId]);
            return ['enabled' => (bool) $history->fetchColumn()] + $empty;
        }
        $returns = $number === '' ? [] : $this->returnRows($supplierId, 'd.doc_number', $number, false);
        $stockIds = array_fill_keys(array_column($items, 'stock_item_id'), true);
        if ($returns !== [] && !StockAccountingMethod::isA($this->db->pdo(), $supplierId, reset($returns)['doc_date'])) {
            $returns = [];
        }
        $returns = array_filter($returns, fn (array $row): bool => isset($stockIds[(int) $row['stock_item_id']])
            && $this->sameVendor($invoice, $row) && $this->samePurchase($invoice, $row));
        return [
            'enabled' => true, 'credit_entry_date' => $invoice['entry_date'],
            'items' => $this->remaining($items, $matches, 'purchase_invoice_item_id', 'credit_amount'),
            'returns' => $returns === [] ? [] : $this->remaining(
                $returns, $this->matches($supplierId, (int) reset($returns)['stock_document_id'], byDocument: true),
                'stock_document_line_id', 'stock_amount',
            ),
            'matches' => $matches,
        ];
    }

    public function preview(int $supplierId, int $invoiceId, int $itemId, int $lineId, string $quantity, string $date, ?string $partnerEvidence = null): array
    {
        return $this->transaction($supplierId, fn (): array =>
            $this->plan($supplierId, $invoiceId, $itemId, $lineId, $quantity, $date, $partnerEvidence)['preview']);
    }

    public function create(
        int $supplierId, int $invoiceId, int $itemId, int $lineId, string $quantity, string $date,
        string $previewHash, string $requestId, ?int $actor, ?string $partnerEvidence = null,
    ): array {
        if (preg_match('/^[a-zA-Z0-9._-]{8,64}$/D', $requestId) !== 1 || preg_match('/^[0-9a-f]{64}$/D', $previewHash) !== 1) {
            throw new StockException('invalid_document', 'Obnovte náhled před potvrzením vypořádání.', 422);
        }
        $quantityT = self::quantity($quantity);
        return $this->transaction($supplierId, function () use (
            $supplierId, $invoiceId, $itemId, $lineId, $quantityT, $quantity, $date, $previewHash, $requestId, $actor, $partnerEvidence,
        ): array {
            $pdo = $this->db->pdo();
            $existing = $pdo->prepare('SELECT * FROM stock_return_matches WHERE supplier_id = ? AND request_id = ? FOR UPDATE');
            $existing->execute([$supplierId, $requestId]);
            if ($row = $existing->fetch(PDO::FETCH_ASSOC)) {
                if ((int) $row['purchase_invoice_id'] !== $invoiceId || (int) $row['purchase_invoice_item_id'] !== $itemId
                    || (int) $row['stock_document_line_id'] !== $lineId || $row['entry_date'] !== $date
                    || StockValuation::qtyToT($row['quantity']) !== $quantityT || !hash_equals($row['preview_hash'], $previewHash)) {
                    throw new StockException('stock_return_preview_changed', 'Tento požadavek již patří k jinému vypořádání.', 409);
                }
                return $this->match($supplierId, $invoiceId, (int) $row['id']);
            }
            $plan = $this->plan($supplierId, $invoiceId, $itemId, $lineId, $quantity, $date, $partnerEvidence);
            $preview = $plan['preview'];
            if (!hash_equals($preview['preview_hash'], $previewHash)) {
                throw new StockException('stock_return_preview_changed', 'Podklady se změnily. Načtěte nový náhled vypořádání.', 409);
            }
            $pdo->prepare('INSERT INTO stock_return_matches
                (supplier_id, purchase_invoice_id, purchase_invoice_item_id, credit_journal_entry_id, stock_document_id,
                 stock_document_line_id, credit_date, stock_date, entry_date, quantity, stock_account, credit_account,
                 stock_amount, credit_amount, preview_hash, request_id, created_by, vendor_id, partner_evidence)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
                $supplierId, $invoiceId, $itemId, $plan['credit_entry_id'], $plan['document_id'], $lineId,
                $plan['credit_date'], $plan['stock_date'], $date, StockValuation::tToDecimal($quantityT),
                $plan['stock_account'], $plan['credit_account'], $preview['stock_amount'], $preview['credit_amount'], $previewHash, $requestId, $actor, $plan['vendor_id'], $plan['partner_evidence'],
            ]);
            $id = (int) $pdo->lastInsertId();
            if ($preview['lines'] !== []) {
                $journal = $this->posting->postDocument($supplierId, self::SOURCE, $id, $preview['lines'], [
                    'entry_date' => $date, 'document_date' => $date, 'document_no' => $plan['doc_number'],
                    'description' => 'Vypořádání vratky dodavateli ' . $plan['doc_number'] . ' / ' . $plan['credit_number'],
                    'user_id' => $actor, 'posted_by' => $actor,
                ]);
                $pdo->prepare('UPDATE stock_return_matches SET journal_entry_id = ? WHERE supplier_id = ? AND id = ?')
                    ->execute([$journal, $supplierId, $id]);
            }
            return $this->match($supplierId, $invoiceId, $id);
        });
    }

    public function unlink(int $supplierId, int $invoiceId, int $id, string $date, ?int $actor): array
    {
        return $this->transaction($supplierId, function () use ($supplierId, $invoiceId, $id, $date, $actor): array {
            $row = $this->match($supplierId, $invoiceId, $id);
            if ($row['reversed_on'] !== null) {
                return $row;
            }
            $this->assertOpenDate($supplierId, $date, $row['entry_date']);
            $reverse = $row['journal_entry_id'] === null ? null : $this->posting->reverseStockReturnMatch(
                $supplierId, (int) $row['journal_entry_id'], $id, [
                    'entry_date' => $date, 'user_id' => $actor, 'posted_by' => $actor,
                    'description' => 'Storno vypořádání vratky dodavateli ' . $row['doc_number'],
                ],
            );
            $this->db->pdo()->prepare('UPDATE stock_return_matches SET reversed_on = ?, reversal_entry_id = ?, reversed_by = ?
                WHERE supplier_id = ? AND id = ?')->execute([$date, $reverse, $actor, $supplierId, $id]);
            return $this->match($supplierId, $invoiceId, $id);
        });
    }

    private function plan(int $supplierId, int $invoiceId, int $itemId, int $lineId, string $quantity, string $date, ?string $partnerEvidence = null): array
    {
        $quantityT = self::quantity($quantity);
        $pdo = $this->db->pdo();
        if (!StockAccountingFeatures::enabled($pdo, $supplierId, 'settlements')) {
            throw new StockException('stock_return_ineligible', 'Zapněte vypořádání pořízení zásob způsobu A.', 409);
        }
        $credit = $this->credit($supplierId, $invoiceId, true);
        $item = $credit ? ($this->creditRows($supplierId, $credit, true)[$itemId] ?? null) : null;
        $line = $this->returnRows($supplierId, 'l.id', $lineId, true)[$lineId] ?? null;
        if (!$item || !$line || (int) $item['stock_item_id'] !== (int) $line['stock_item_id']
            || !$this->sameVendor($credit, $line) || !$this->samePurchase($credit, $line)
            || !StockAccountingMethod::isA($pdo, $supplierId, $credit['entry_date'], currentRead: true)
            || !StockAccountingMethod::isA($pdo, $supplierId, $line['doc_date'], currentRead: true)) {
            throw new StockException('stock_return_ineligible', 'Vyberte zaúčtovanou vratku a položku přijatého dobropisu téže skladové karty a dodavatele ve způsobu A.', 409);
        }
        $documentId = (int) $line['stock_document_id'];
        $itemMatches = $this->matches($supplierId, $invoiceId, lock: true);
        $lineMatches = $this->matches($supplierId, $documentId, byDocument: true, lock: true);
        $this->assertOpenDate($supplierId, $date, max(
            $credit['entry_date'], $line['doc_date'], $item['last_price_reversal'],
            self::latestMatchDate($itemMatches, 'purchase_invoice_item_id', $itemId),
            self::latestMatchDate($lineMatches, 'stock_document_line_id', $lineId),
        ));
        $stockUsed = self::used($lineMatches, 'stock_document_line_id', $lineId, 'stock_amount');
        $creditUsed = self::used($itemMatches, 'purchase_invoice_item_id', $itemId, 'credit_amount');
        $stock = self::allocatedPart($line, $stockUsed, $quantityT);
        $amount = self::allocatedPart($item, $creditUsed, $quantityT);
        $synthetic = $line['item_type'] === 'material' ? '111' : '131';
        $stockAccount = $this->stockAccount($supplierId, $line, $synthetic);
        $creditAccount = $item['account_code'];
        if (!self::accountMatches($creditAccount, $synthetic)
            || !$this->creditIsPosted($supplierId, (int) $credit['entry_id'], $creditAccount)) {
            throw new StockException('stock_return_ineligible', 'Zaúčtování dobropisu neobsahuje doložený účet pořízení položky.', 409);
        }
        $expenseAccount = $this->posting->redirectedAccountCode($supplierId, $line['item_type'] === 'material' ? '501' : '504', $date, true);
        $lines = $this->postingLines($stockAccount, $creditAccount, $expenseAccount, $stock, $amount);
        foreach (array_unique(array_column($lines, 'account_code')) as $account) {
            if ($account !== $this->posting->redirectedAccountCode($supplierId, $account, $date, true)) {
                throw new StockException('stock_account_history_changed', 'Původní účet pořízení má k datu vypořádání jiné přesměrování.', 409);
            }
        }
        $vendor = $credit['vendor_id'] === null ? null : (int) $credit['vendor_id'];
        $plan = [
            'vendor_id' => $vendor, 'partner_evidence' => StockMatchEvidence::partner($pdo, $supplierId, $lineId, $vendor, $partnerEvidence, true),
            'credit_entry_id' => (int) $credit['entry_id'], 'credit_date' => $credit['entry_date'], 'credit_number' => $credit['varsymbol'],
            'document_id' => $documentId, 'stock_date' => $line['doc_date'], 'doc_number' => $line['doc_number'],
            'stock_account' => $stockAccount, 'credit_account' => $creditAccount,
        ];
        $preview = [
            'stock_amount' => StockValuation::cToDecimal($stock), 'credit_amount' => StockValuation::cToDecimal($amount),
            'difference' => StockValuation::cToDecimal($stock - $amount), 'lines' => $lines,
        ];
        $preview['preview_hash'] = hash('sha256', json_encode([
            $supplierId, $invoiceId, $itemId, $lineId, $quantityT, $date, $plan, $preview,
            $item['total_qty'], $item['total_value'], $line['total_qty'], $line['total_value'], $creditUsed, $stockUsed,
        ], JSON_THROW_ON_ERROR));
        return $plan + ['preview' => $preview];
    }

    private function credit(int $supplierId, int $invoiceId, bool $lock): array|false
    {
        $stmt = $this->db->pdo()->prepare("SELECT p.id, p.vendor_id, p.varsymbol, p.parent_purchase_invoice_id,
               j.id AS entry_id, j.entry_date
            FROM purchase_invoices p JOIN journal_entries j ON j.supplier_id = p.supplier_id
               AND j.source_type = 'purchase_invoice' AND j.source_id = p.id AND j.posted_at IS NOT NULL AND j.reversed_by IS NULL
            WHERE p.supplier_id = ? AND p.id = ? AND p.document_kind = 'credit_note'
               AND p.status NOT IN ('draft','cancelled') AND COALESCE(p.approval_status, '') NOT IN ('pending','rejected')
            ORDER BY j.id LIMIT 2" . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId, $invoiceId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return count($rows) === 1 ? $rows[0] : false;
    }

    private function creditRows(int $supplierId, array $credit, bool $lock): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT l.id, l.description, r.stock_item_id, r.account_code,
                (SELECT MAX(s.reversed_on) FROM stock_price_credits s WHERE s.supplier_id = r.supplier_id
                    AND s.credit_id = l.purchase_invoice_id AND s.credit_item_id = l.id) AS last_price_reversal,
                ABS(r.base_quantity) AS total_qty, -r.base_amount AS total_value
            FROM stock_acquisition_invoice_rows r
            JOIN purchase_invoice_items l ON l.id = r.purchase_invoice_item_id AND l.purchase_invoice_id = ?
            WHERE r.supplier_id = ? AND r.journal_entry_id = ? AND r.base_amount < 0 AND r.base_quantity <> 0
              AND NOT EXISTS (SELECT 1 FROM stock_price_credits s WHERE s.supplier_id = r.supplier_id
                  AND s.credit_id = l.purchase_invoice_id AND s.credit_item_id = l.id AND s.reversed_on IS NULL)
            ORDER BY l.order_index, l.id' . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$credit['id'], $supplierId, $credit['entry_id']]);
        return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');
    }

    private function returnRows(int $supplierId, string $field, string|int $value, bool $lock): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT l.id, d.id AS stock_document_id, l.stock_item_id,
                i.name, i.item_type, d.doc_number, d.partner_name, d.doc_date, d.purchase_invoice_id, d.journal_entry_id,
                p.vendor_id AS invoice_vendor_id, o.vendor_id AS order_vendor_id, l.line_no,
                JSON_VALUE(l.accounting_posting_plan, '$.debit') AS plan_account,
                l.qty AS total_qty, l.value_total AS total_value
            FROM stock_documents d
            JOIN stock_document_lines l ON l.supplier_id = d.supplier_id AND l.document_id = d.id
            JOIN stock_items i ON i.supplier_id = l.supplier_id AND i.id = l.stock_item_id
            LEFT JOIN purchase_invoices p ON p.supplier_id = d.supplier_id AND p.id = d.purchase_invoice_id
            LEFT JOIN purchase_orders o ON o.supplier_id = d.supplier_id AND o.id = d.purchase_order_id
            WHERE d.supplier_id = ? AND {$field} = ? AND d.status = 'posted' AND d.doc_type = 'issue'
                AND d.reversal_document_id IS NULL AND d.history_import_job_id IS NULL
                AND (l.accounting_purpose = 'supplier_return' OR (d.accounting_purpose = 'supplier_return' AND l.accounting_purpose IS NULL))
                AND NOT EXISTS (SELECT 1 FROM stock_documents original WHERE original.supplier_id = d.supplier_id AND original.reversal_document_id = d.id)
                AND i.item_type IN ('goods', 'material')
            ORDER BY l.line_no, l.id" . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId, $value]);
        return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');
    }

    private function stockAccount(int $supplierId, array $line, string $synthetic): string
    {
        $stmt = $this->db->pdo()->prepare("WITH entries AS (
              SELECT ? AS entry_id
              UNION ALL SELECT journal_entry_id FROM stock_accounting_adjustments WHERE supplier_id = ? AND document_id = ?
            ) SELECT a.account_code, SUM(IF(l.side = 'debit', l.signed_amount, -l.signed_amount)) AS balance
            FROM entries e JOIN journal_entries j ON j.supplier_id = ? AND j.id = e.entry_id
            JOIN journal_entry_lines l ON l.supplier_id = j.supplier_id AND l.entry_id = j.id
            JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
            WHERE j.posted_at IS NOT NULL AND j.reversed_by IS NULL AND l.line_text IN (?, ?)
                AND (a.account_code = ? OR a.account_code LIKE ?)
            GROUP BY a.account_code HAVING balance <> 0");
        $tag = 'stock.line.' . $line['line_no'];
        $stmt->execute([$line['journal_entry_id'], $supplierId, $line['stock_document_id'], $supplierId,
            "$tag:debit", "$tag:credit", $synthetic, $synthetic . '.%']);
        $accounts = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        if ($accounts === [] && StockValuation::valueToC($line['total_value']) === 0
            && self::accountMatches((string) $line['plan_account'], $synthetic)) {
            return $line['plan_account'];
        }
        $account = array_key_first($accounts);
        if (count($accounts) !== 1 || !self::accountMatches((string) $account, $synthetic)
            || StockValuation::valueToC($accounts[$account]) !== StockValuation::valueToC($line['total_value'])) {
            throw new StockException('stock_return_ineligible', 'Účet a hodnota vratky nesouhlasí s jejím zaúčtováním.', 409);
        }
        return (string) $account;
    }

    private function creditIsPosted(int $supplierId, int $entryId, string $code): bool
    {
        $stmt = $this->db->pdo()->prepare("SELECT a.account_code, SUM(IF(l.side = 'debit', l.signed_amount, -l.signed_amount)) AS balance
            FROM journal_entry_lines l JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
            WHERE l.supplier_id = ? AND l.entry_id = ? AND a.account_code = ? GROUP BY a.account_code
            HAVING balance < 0 AND balance = (SELECT SUM(r.base_amount) FROM stock_acquisition_invoice_rows r
                WHERE r.supplier_id = ? AND r.journal_entry_id = ? AND r.account_code = ?)");
        $stmt->execute([$supplierId, $entryId, $code, $supplierId, $entryId, $code]);
        return $stmt->fetchColumn() !== false;
    }

    private static function accountMatches(string $code, string $synthetic): bool
    {
        return $code === $synthetic || str_starts_with($code, $synthetic . '.');
    }

    private function sameVendor(array $credit, array $line): bool
    {
        foreach (['invoice_vendor_id', 'order_vendor_id'] as $field) {
            if ($line[$field] !== null && (int) $line[$field] !== (int) $credit['vendor_id']) {
                return false;
            }
        }
        return true;
    }

    private function samePurchase(array $credit, array $line): bool
    {
        return $line['purchase_invoice_id'] === null || (int) $line['purchase_invoice_id'] === (int) $credit['id']
            || (int) $line['purchase_invoice_id'] === (int) $credit['parent_purchase_invoice_id'];
    }

    private function postingLines(string $stockAccount, string $creditAccount, string $expense, int $stock, int $credit): array
    {
        $lines = [];
        $bridge = $stockAccount === $creditAccount ? 0 : min($stock, $credit);
        $pair = static function (string $debit, string $creditAccount, int $amount, string $group) use (&$lines): void {
            $amount = StockValuation::cToDecimal($amount);
            $lines[] = ['account_code' => $debit, 'side' => 'debit', 'amount' => $amount, 'pair_group' => $group];
            $lines[] = ['account_code' => $creditAccount, 'side' => 'credit', 'amount' => $amount, 'pair_group' => $group];
        };
        if ($bridge > 0) {
            $pair($creditAccount, $stockAccount, $bridge, 'stock_return_accounts');
        }
        if ($stock > $credit) {
            $pair($expense, $stockAccount, $stock - $credit, 'stock_return_difference');
        } elseif ($credit > $stock) {
            $pair($creditAccount, $expense, $credit - $stock, 'stock_return_difference');
        }
        return $lines;
    }

    private function remaining(array $rows, array $matches, string $key, string $field): array
    {
        $result = [];
        foreach ($rows as $id => $row) {
            $used = self::used($matches, $key, (int) $id, $field);
            $remaining = StockValuation::qtyToT($row['total_qty']) - $used['quantity'];
            if ($remaining > 0) {
                $result[] = array_intersect_key($row, array_flip(['id', 'description', 'stock_item_id', 'stock_document_id', 'name', 'doc_number', 'doc_date', 'partner_name'])) + [
                    'remaining_qty' => StockValuation::tToDecimal($remaining),
                    'remaining_value' => StockValuation::cToDecimal(StockValuation::valueToC($row['total_value']) - $used['value']),
                ];
            }
        }
        return $result;
    }

    private function matches(int $supplierId, int $reference, bool $byDocument = false, bool $lock = false, ?int $id = null): array
    {
        $key = $byDocument ? 'm.stock_document_id' : 'm.purchase_invoice_id';
        $match = $id === null ? '' : ' AND m.id = ?';
        $stmt = $this->db->pdo()->prepare("SELECT m.id, m.purchase_invoice_item_id, m.stock_document_line_id, m.stock_document_id,
                d.doc_number, m.partner_evidence, m.quantity, m.stock_amount, m.credit_amount, m.stock_amount - m.credit_amount AS difference,
                m.entry_date, m.journal_entry_id, m.reversed_on, m.reversal_entry_id
            FROM stock_return_matches m LEFT JOIN stock_documents d ON d.supplier_id = m.supplier_id AND d.id = m.stock_document_id
            WHERE m.supplier_id = ? AND {$key} = ?{$match} ORDER BY m.id" . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute($id === null ? [$supplierId, $reference] : [$supplierId, $reference, $id]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function match(int $supplierId, int $invoiceId, int $id): array
    {
        return $this->matches($supplierId, $invoiceId, lock: true, id: $id)[0]
            ?? throw new StockException('stock_return_match_missing', 'Vypořádání vratky nebylo nalezeno.', 404);
    }

    private static function used(array $matches, string $key, int $id, string $field): array
    {
        $used = ['quantity' => 0, 'value' => 0];
        foreach ($matches as $match) {
            if ($match['reversed_on'] === null && (int) $match[$key] === $id) {
                $used['quantity'] += StockValuation::qtyToT($match['quantity']);
                $used['value'] += StockValuation::valueToC($match[$field]);
            }
        }
        return $used;
    }

    private static function latestMatchDate(array $matches, string $key, int $id): string
    {
        $date = '';
        foreach ($matches as $match) {
            if ((int) $match[$key] === $id) {
                $date = max($date, $match['reversed_on'] ?? $match['entry_date']);
            }
        }
        return $date;
    }

    private static function allocatedPart(array $row, array $used, int $quantity): int
    {
        $remaining = StockValuation::qtyToT($row['total_qty']) - $used['quantity'];
        $value = StockValuation::valueToC($row['total_value']) - $used['value'];
        if ($quantity > $remaining || $value < 0) {
            throw new StockException('stock_return_quantity', 'Množství přesahuje volnou část vratky nebo dobropisu.', 409);
        }
        if ($quantity === $remaining) {
            return $value;
        }
        return (int) bcadd(bcdiv(bcmul((string) $value, (string) $quantity), (string) $remaining, 1), '0.5', 0);
    }

    private static function quantity(string $value): int
    {
        if (preg_match('/^\d{1,11}(\.\d{1,3})?$/D', $value) !== 1 || ($quantity = StockValuation::qtyToT($value)) <= 0) {
            throw new StockException('invalid_document', 'Zadejte kladné množství nejvýše na tři desetinná místa.', 422);
        }
        return $quantity;
    }

    private function assertOpenDate(int $supplierId, string $date, string $earliest): void
    {
        if (!IsoDate::isValid($date) || $date < $earliest) {
            throw new StockException('stock_return_date', 'Zvolte datum nejdříve ke dni obou podkladů a posledního vypořádání nebo storna.', 422);
        }
        $stmt = $this->db->pdo()->prepare('SELECT a.status, a.approved_at, s.locked_until FROM accounting_periods a
            LEFT JOIN accounting_supplier_settings s ON s.supplier_id = a.supplier_id
            WHERE a.supplier_id = ? AND ? BETWEEN a.starts_on AND a.ends_on ORDER BY a.starts_on DESC LIMIT 1 FOR UPDATE');
        $stmt->execute([$supplierId, $date]);
        $period = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$period || $period['status'] !== 'open' || $period['approved_at'] !== null
            || ($period['locked_until'] !== null && $date <= $period['locked_until'])) {
            throw new StockException('period_not_open', 'Vypořádání vyžaduje otevřené nezamčené období.', 409);
        }
        if (!StockAccountingMethod::isA($this->db->pdo(), $supplierId, $date, currentRead: true)) {
            throw new StockException('stock_return_ineligible', 'Vypořádání zaúčtujte v období způsobu A.', 409);
        }
    }

    private function transaction(int $supplierId, callable $work): array
    {
        $guard = new DimensionPeriodGuard($this->db);
        try {
            return TransactionFailure::retrying($this->db->pdo(), fn (): array =>
                $guard->transaction(function () use ($guard, $supplierId, $work): array {
                    $guard->lockPeriods($supplierId);
                    return $work();
                }));
        } catch (PostingException $e) {
            throw new StockException($e->errorCode, $e->getMessage(), $e->httpStatus, $e->context);
        }
    }
}
