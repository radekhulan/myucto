<?php

declare(strict_types=1);

namespace MyInvoice\Service\Mobile;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\NamedLockName;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\CashRegisterRepository;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Service\Eet\EetPaymentCommand;
use MyInvoice\Service\Eet\EetValues;
use MyInvoice\Service\Eet\IdempotencyConflictException;
use MyInvoice\Service\Eet\PaymentEventService;
use MyInvoice\Service\Invoice\InvoiceCalculator;
use MyInvoice\Service\Invoice\InvoiceCreditNoteDraft;
use MyInvoice\Service\Invoice\InvoicePaidState;
use MyInvoice\Service\Invoice\InvoiceItemKind;
use MyInvoice\Service\Invoice\RefundDocument;
use MyInvoice\Service\Pos\PosTerminalReversal;
use PDO;

final class PosReceiptReturns
{
    private const STAFF_TIP_SQL = 'COALESCE(q.staff_cash_tip,
        (SELECT related.staff_cash_tip FROM quick_receipts related
          WHERE related.supplier_id = q.supplier_id AND related.payment_event_id = q.payment_event_id
            AND (related.id = q.parent_receipt_id OR related.parent_receipt_id = q.parent_receipt_id)
            AND related.staff_cash_tip IS NOT NULL LIMIT 1))';
    private const SPLIT_SQL = 'EXISTS (SELECT 1 FROM pos_receipt_tenders t WHERE t.receipt_id = q.id AND t.supplier_id = q.supplier_id)';
    private const COMPLETED = 'paid';
    private const CHANNELS = ['cash', 'card_terminal', 'bank_transfer'];

    public function __construct(
        private readonly Connection $db,
        private readonly InvoiceRepository $invoices,
        private readonly InvoiceCreditNoteDraft $drafts,
        private readonly InvoiceCalculator $calculator,
        private readonly CashRegisterRepository $registers,
        private readonly PosTerminalReversal $reversals,
    ) {}

    public function list(int $supplierId, string $search, ?int $deviceId): array
    {
        $params = [$supplierId];
        $sql = "SELECT q.id AS receipt_id, q.invoice_id, i.varsymbol AS number, q.created_at, q.channel,
                       i.amount_to_pay AS amount, i.status, " . self::STAFF_TIP_SQL . " AS staff_cash_tip, " . self::SPLIT_SQL . " AS split_payment,
                       COALESCE((SELECT -SUM(c.amount_to_pay)
                                   FROM invoices c
                                  WHERE c.parent_invoice_id = i.id AND c.supplier_id = q.supplier_id
                                    AND c.invoice_type = 'credit_note' AND c.status = 'paid'), 0) AS returned_amount
                  FROM quick_receipts q JOIN invoices i ON i.id = q.invoice_id AND i.supplier_id = q.supplier_id
                 WHERE q.supplier_id = ?";
        if ($search !== '') {
            $sql .= " AND i.varsymbol LIKE ? ESCAPE '!'";
            $params[] = strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        }
        if ($deviceId !== null) {
            $sql .= ' AND q.device_id = ?';
            $params[] = $deviceId;
        }
        $stmt = $this->db->pdo()->prepare($sql . ' ORDER BY q.created_at DESC, q.id DESC LIMIT 50');
        $stmt->execute($params);
        return array_map(static function (array $row): array {
            $row['receipt_id'] = (int) $row['receipt_id'];
            $row['invoice_id'] = (int) $row['invoice_id'];
            $row['amount'] = EetValues::amount((string) $row['amount']);
            $row['split_payment'] = (bool) $row['split_payment'];
            $row['returned_amount'] = EetValues::amount((string) $row['returned_amount']);
            return $row;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function returnHistory(int $supplierId, string $search, ?int $deviceId, bool $paid, ?int $receipt, ?int $credit): array
    {
        $params = [$supplierId];
        $sql = "SELECT r.receipt_id, i.varsymbol AS receipt_number, q.created_at AS receipt_date,
                       r.credit_note_id AS invoice_id, r.channel, c.varsymbol, c.status, c.amount_to_pay
                FROM pos_receipt_returns r
                JOIN quick_receipts q ON q.supplier_id=r.supplier_id AND q.id=r.receipt_id
                JOIN invoices i ON i.supplier_id=q.supplier_id AND i.id=q.invoice_id
                JOIN invoices c ON c.supplier_id=r.supplier_id AND c.id=r.credit_note_id AND c.parent_invoice_id=i.id
                WHERE r.supplier_id=? AND c.invoice_type='credit_note' AND c.status "
            . ($paid ? "= 'paid'" : "IN ('draft','issued','sent','reminded')");
        if ($search !== '') {
            $sql .= " AND i.varsymbol LIKE ? ESCAPE '!'";
            $params[] = strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        }
        if ($deviceId !== null) {
            $sql .= ' AND q.device_id=?';
            $params[] = $deviceId;
        }
        if ($receipt !== null && $credit !== null) {
            $sql .= ' AND (r.receipt_id < ? OR (r.receipt_id=? AND r.credit_note_id < ?))';
            array_push($params, $receipt, $receipt, $credit);
        }
        $stmt = $this->db->pdo()->prepare($sql . ' ORDER BY r.receipt_id DESC, r.credit_note_id DESC LIMIT 51');
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return ['has_more' => count($rows) > 50, 'items' => array_map(static fn (array $row): array => self::present($row) + [
            'receipt_id' => (int) $row['receipt_id'], 'receipt_number' => $row['receipt_number'], 'receipt_date' => $row['receipt_date'],
        ], array_slice($rows, 0, 50))];
    }

    public function detail(int $supplierId, int $receiptId): array
    {
        $receipt = $this->receipt($supplierId, $receiptId);
        $invoice = $this->invoice($supplierId, (int) $receipt['invoice_id']);
        $credits = $this->credits($supplierId, (int) $invoice['id']);
        $reserved = self::reserved($credits);
        $items = [];
        foreach ($invoice['items'] as $item) {
            if (!self::returnableItem($item)) {
                continue;
            }
            $id = (int) $item['id'];
            $quantity = self::thousandths((string) $item['quantity']);
            $items[] = [
                'id' => $id,
                'description' => $item['description'],
                'unit' => $item['unit'],
                'quantity' => self::quantity($quantity),
                'available_quantity' => self::quantity(max(0, $quantity - ($reserved[$id] ?? 0))),
                'unit_price' => EetValues::amount((float) $item['unit_price_without_vat']
                    * (!empty($invoice['prices_include_vat']) ? 1 : 1 + (float) $item['vat_rate_snapshot'] / 100)),
            ];
        }
        $available = array_filter($items, static fn (array $item): bool => (float) $item['available_quantity'] > 0);
        return [
            'receipt_id' => $receiptId, 'invoice_id' => (int) $invoice['id'],
            'thermal_printable' => InvoicePaidState::isEffectivelyPaid($invoice) && $invoice['currency'] === 'CZK',
            'number' => $invoice['varsymbol'], 'channel' => $receipt['channel'],
            'amount' => EetValues::amount((string) $invoice['amount_to_pay']),
            'staff_cash_tip' => $receipt['staff_cash_tip'],
            'split_payment' => (bool) $receipt['split_payment'],
            'items' => $items, 'returns' => array_values(array_map(self::present(...), array_filter($credits,
                static fn (array $credit): bool => $credit['channel'] !== null && $credit['status'] !== 'cancelled'))),
            'allow_return' => $available !== [] && self::returnable($receipt, $invoice, $credits),
            'cash_available' => RefundDocument::enabledForSupplier($this->db->pdo(), $supplierId),
        ];
    }

    public function prepare(int $supplierId, int $userId, int $receiptId, string $key, array $input, string $today): array
    {
        $key = PaymentEventService::validateKey($key);
        $selected = self::selection($input['items'] ?? null);
        $channel = $input['channel'] ?? null;
        if (!in_array($channel, self::CHANNELS, true)) {
            throw QuickReceiptException::validation('Vyberte způsob vrácení peněz.', 'channel');
        }
        $registerId = $channel === 'cash' ? filter_var($input['cash_register_id'] ?? null, FILTER_VALIDATE_INT) : null;
        $hash = hash('sha256', json_encode([$receiptId, $selected, $channel, $registerId], JSON_THROW_ON_ERROR));
        $pdo = $this->db->pdo();

        return TransactionFailure::retrying($pdo, function () use ($pdo, $supplierId, $userId, $receiptId, $key, $selected, $channel, $registerId, $hash, $today): array {
            $pdo->beginTransaction();
            try {
                $receipt = $this->receipt($supplierId, $receiptId, true);
                $old = $this->byKey($supplierId, $key);
                if ($old !== null) {
                    if ($hash !== $old['request_hash']) {
                        throw new IdempotencyConflictException();
                    }
                    $pdo->commit();
                    return self::present($old);
                }

                if ($this->reversals->blocksManual($supplierId, $receiptId)) {
                    throw new QuickReceiptException('pos_reversal_manual_blocked', 'Nejdřív dořešte storno původní terminálové platby.', 409);
                }
                $invoice = $this->invoice($supplierId, (int) $receipt['invoice_id']);
                $credits = $this->credits($supplierId, (int) $invoice['id']);
                if (!self::returnable($receipt, $invoice, $credits)) {
                    throw new QuickReceiptException('pos_return_unavailable',
                        'Účtenka není uhrazená, má jiný dobropis nebo už čeká rozpracovaná vratka.', 409);
                }
                $this->assertMethod($supplierId, (string) $receipt['channel'], $channel, $registerId);

                [$partial, $last] = $this->selectLines($supplierId, $invoice, $selected, $credits);
                $saleAmount = EetValues::toCents(EetValues::amount((string) $invoice['amount_to_pay']));
                $invoice['payment_method'] = EetPaymentCommand::DEFAULT_METHOD_BY_CHANNEL[$channel];
                $invoice['rounding_mode'] = $partial
                    ? ($channel === 'cash' ? 'auto' : 'none')
                    : ((float) $invoice['rounding'] !== 0.0 ? 'whole_czk_card' : 'none');
                $creditId = $this->drafts->create($invoice, $userId, 'Vrácení prodeje', $today);
                if ($registerId !== null) {
                    $pdo->prepare('UPDATE invoices SET cash_register_id = ? WHERE id = ? AND supplier_id = ?')
                        ->execute([$registerId, $creditId, $supplierId]);
                }
                $draft = $this->invoice($supplierId, $creditId);
                $amount = -EetValues::toCents(EetValues::amount((string) $draft['amount_to_pay']));
                $prior = array_sum(array_map(static fn (array $credit): int => $credit['status'] === self::COMPLETED
                    ? -EetValues::toCents(EetValues::amount((string) $credit['amount_to_pay'])) : 0, $credits));
                $remaining = $saleAmount - $prior;
                if ($last && $amount !== $remaining && abs($amount - $remaining) <= 50 * (count($credits) + 2)) {
                    $rounding = EetValues::toCents(EetValues::amount((string) $draft['rounding']));
                    $this->calculator->recompute($creditId, $rounding + $amount - $remaining);
                    $draft = $this->invoice($supplierId, $creditId);
                    $amount = -EetValues::toCents(EetValues::amount((string) $draft['amount_to_pay']));
                }
                if ($amount <= 0 || $amount > $remaining || ($last && $amount !== $remaining)
                    || (!$last && $amount === $remaining) || ($channel === 'cash' && $amount % 100 !== 0)) {
                    throw new QuickReceiptException('pos_return_rounding',
                        'Částka vratky neodpovídá původní úhradě. Zkontrolujte zaokrouhlení v účetnictví.', 409);
                }
                $pdo->prepare('INSERT INTO pos_receipt_returns
                    (supplier_id, receipt_id, credit_note_id, idempotency_key, request_hash, draft_fingerprint, channel, quantities_json)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$supplierId, $receiptId, $creditId, $key, $hash, self::fingerprint($draft), $channel,
                        json_encode($selected, JSON_THROW_ON_ERROR)]);
                $result = self::present($draft + ['channel' => $channel, 'invoice_id' => $creditId]);
                $pdo->commit();
                return $result;
            } catch (\Throwable $issue) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($issue instanceof \PDOException && PaymentEventService::isDuplicateKey($issue)) {
                    $old = $this->byKey($supplierId, $key);
                    if ($old !== null) {
                        if ($old['request_hash'] !== $hash) {
                            throw new IdempotencyConflictException();
                        }
                        return self::present($old);
                    }
                }
                throw $issue;
            }
        });
    }

    public function useCurrentDraftDate(int $supplierId, int $creditId, string $today): void
    {
        $this->db->pdo()->prepare("UPDATE invoices SET issue_date = ?, tax_date = ?, due_date = ?
            WHERE supplier_id = ? AND id = ? AND invoice_type = 'credit_note' AND status = 'draft' AND issue_date <> ?")
            ->execute([$today, $today, $today, $supplierId, $creditId, $today]);
    }

    public function synchronized(int $receiptId, callable $work): mixed
    {
        $pdo = $this->db->pdo();
        $name = NamedLockName::for($this->db, 'myinvoice:pos-return', $receiptId);
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 5)');
        $lock->execute([$name]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new QuickReceiptException('pos_return_busy', 'Vratku právě zpracovává jiný požadavek.', 409);
        }
        try {
            return $work();
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
        }
    }

    public function prepared(int $supplierId, int $receiptId, int $creditId): array
    {
        $receipt = $this->receipt($supplierId, $receiptId);
        $rows = $this->credits($supplierId, (int) $receipt['invoice_id']);
        $prepared = $rows[$creditId] ?? null;
        if ($prepared === null || $prepared['channel'] === null) {
            throw self::notFound();
        }
        if ($prepared['status'] === 'cancelled') {
            throw new QuickReceiptException('pos_return_cancelled', 'Vratka byla stornována.', 409);
        }
        if ($prepared['status'] !== self::COMPLETED) {
            $draft = $this->invoice($supplierId, $creditId);
            if ($prepared['draft_fingerprint'] !== self::fingerprint($draft)) {
                throw new QuickReceiptException('pos_return_changed', 'Dobropis se mezitím změnil. Dokončete vratku v účetnictví.', 409);
            }
            if ($draft['status'] === 'draft') {
                $original = $this->invoice($supplierId, (int) $receipt['invoice_id']);
                if ($original['status'] !== self::COMPLETED) {
                    throw new QuickReceiptException('pos_return_unavailable', 'Původní účtenka už není uhrazená.', 409);
                }
                $this->assertMethod($supplierId, (string) $receipt['channel'], $prepared['channel'],
                    $draft['cash_register_id'] !== null ? (int) $draft['cash_register_id'] : null);
            }
        }
        return $prepared;
    }

    public function withEetCorrections(int $supplierId, array $returns): array
    {
        $ids = array_column(array_filter($returns, static fn (array $row): bool =>
            $row['status'] === self::COMPLETED && $row['channel'] !== 'bank_transfer'), 'invoice_id');
        if (!$ids) return $returns;
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT DISTINCT a.invoice_id, r.id, r.total_amount, r.status
            FROM payment_event_allocations a
            JOIN eet_records r ON r.supplier_id=a.supplier_id AND r.payment_event_id=a.payment_event_id
            WHERE a.supplier_id=? AND a.invoice_id IN ($marks) AND r.kind='correction'");
        $stmt->execute([$supplierId, ...$ids]);
        $priority = array_flip(['confirmed', 'external', 'verification_ok', 'confirmed_warning', 'pending', 'sending', 'retry_wait', 'action_required']);
        $amounts = $states = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $record) {
            $id = (int) $record['invoice_id'];
            $amounts[$id] = ($amounts[$id] ?? 0) + EetValues::toCents(EetValues::amount((string) $record['total_amount']));
            if (($priority[$record['status']] ?? 100) > ($priority[$states[$id] ?? ''] ?? -1)) {
                $states[$id] = $record['status'];
            }
        }
        $missing = array_diff($ids, array_keys($states));
        $check = [];
        if ($missing !== []) {
            $marks = implode(',', array_fill(0, count($missing), '?'));
            $stmt = $this->db->pdo()->prepare("SELECT i.id FROM invoices i
                WHERE i.supplier_id=? AND i.id IN ($marks) AND EXISTS (
                    SELECT 1 FROM payment_events e
                    JOIN eet_records r ON r.supplier_id=e.supplier_id AND r.payment_event_id=e.id AND r.kind='sale'
                    WHERE e.supplier_id=i.supplier_id AND e.invoice_id=i.parent_invoice_id
                )");
            $stmt->execute([$supplierId, ...$missing]);
            $check = array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true);
        }
        foreach ($returns as $index => $return) {
            $id = $return['invoice_id'];
            if (isset($states[$id])) {
                $returns[$index]['eet_status'] = $states[$id];
                $returns[$index]['eet_amount'] = EetValues::fromCents($amounts[$id]);
            } elseif (isset($check[$id])) {
                $returns[$index]['eet_missing'] = true;
            }
        }
        return $returns;
    }

    public static function present(array $row): array
    {
        return [
            'invoice_id' => (int) $row['invoice_id'],
            'number' => $row['varsymbol'], 'status' => $row['status'], 'channel' => $row['channel'],
            'cash_register_id' => isset($row['cash_register_id']) ? (int) $row['cash_register_id'] : null,
            'amount' => EetValues::fromCents(-EetValues::toCents(EetValues::amount((string) $row['amount_to_pay']))),
        ];
    }

    private function receipt(int $supplierId, int $id, bool $lock = false): array
    {
        $pdo = $this->db->pdo();
        $columns = 'q.id, q.invoice_id, q.channel, q.device_id, ' . self::SPLIT_SQL . ' AS split_payment';
        if (!$lock) {
            $columns .= ', ' . self::STAFF_TIP_SQL . ' AS staff_cash_tip';
        }
        $stmt = $pdo->prepare("SELECT $columns FROM quick_receipts q
                               WHERE q.supplier_id = ? AND q.id = ? AND q.invoice_id IS NOT NULL" . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId, $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw self::notFound();
        }
        if ($lock) {
            $original = $pdo->prepare('SELECT id FROM invoices WHERE supplier_id = ? AND id = ? FOR UPDATE');
            $original->execute([$supplierId, $row['invoice_id']]);
            if ($original->fetchColumn() === false) {
                throw self::notFound();
            }
        }
        return $row;
    }

    private function invoice(int $supplierId, int $invoiceId): array
    {
        $invoice = $this->invoices->find($invoiceId);
        if ($invoice === null || (int) $invoice['supplier_id'] !== $supplierId) {
            throw self::notFound();
        }
        return $invoice;
    }

    private function credits(int $supplierId, int $invoiceId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT i.id AS invoice_id, i.varsymbol, i.status, i.amount_to_pay, i.cash_register_id,
                    r.channel, r.quantities_json, r.draft_fingerprint
               FROM invoices i LEFT JOIN pos_receipt_returns r ON r.credit_note_id = i.id AND r.supplier_id = i.supplier_id
              WHERE i.supplier_id = ? AND i.parent_invoice_id = ? AND i.invoice_type = 'credit_note'
           ORDER BY i.id DESC"
        );
        $stmt->execute([$supplierId, $invoiceId]);
        return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'invoice_id');
    }

    private function byKey(int $supplierId, string $key): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT r.credit_note_id AS invoice_id, r.request_hash, r.channel,
                   i.varsymbol, i.status, i.amount_to_pay, i.cash_register_id
              FROM pos_receipt_returns r JOIN invoices i ON i.id = r.credit_note_id AND i.supplier_id = r.supplier_id
             WHERE r.supplier_id = ? AND r.idempotency_key = ?');
        $stmt->execute([$supplierId, $key]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function selection(mixed $items): array
    {
        if (!is_array($items) || !array_is_list($items) || $items === [] || count($items) > 250) {
            throw QuickReceiptException::validation('Vyberte položky k vrácení.', 'items');
        }
        $selected = [];
        foreach ($items as $item) {
            $id = $item['id'] ?? null;
            $value = $item['quantity'] ?? null;
            if (!is_int($id) || $id <= 0 || isset($selected[$id]) || !is_string($value)
                || preg_match('/^[0-9]{1,9}(?:\.[0-9]{1,3})?$/D', $value) !== 1
                || self::thousandths($value) <= 0) {
                throw QuickReceiptException::validation('Neplatné množství nebo duplicitní položka.', 'items');
            }
            $selected[$id] = self::thousandths($value);
        }
        ksort($selected, SORT_NUMERIC);
        return $selected;
    }

    private static function reserved(array $credits): array
    {
        $reserved = [];
        foreach ($credits as $credit) {
            if ($credit['status'] === 'cancelled' || $credit['quantities_json'] === null) {
                continue;
            }
            foreach (json_decode((string) $credit['quantities_json'], true, flags: JSON_THROW_ON_ERROR) as $id => $quantity) {
                $reserved[$id] = ($reserved[$id] ?? 0) + $quantity;
            }
        }
        return $reserved;
    }

    private function selectLines(int $supplierId, array &$invoice, array $selected, array $credits): array
    {
        $reserved = self::reserved($credits);
        $picked = [];
        $partial = false;
        $last = true;
        foreach ($invoice['items'] as $item) {
            $id = (int) $item['id'];
            $initialQuantity = self::thousandths((string) $item['quantity']);
            $quantity = $selected[$id] ?? 0;
            if (self::returnableItem($item) && $quantity < $initialQuantity - ($reserved[$id] ?? 0)) {
                $last = false;
            }
            if ($quantity === 0) {
                $partial = true;
                continue;
            }
            if (!self::returnableItem($item) || $quantity > $initialQuantity - ($reserved[$id] ?? 0)) {
                throw new QuickReceiptException('pos_return_quantity', 'Vybrané množství už nelze vrátit.', 409);
            }
            if ($quantity !== $initialQuantity) {
                $partial = true;
                if (!empty($item['tracking_json']) || (int) ($item['parent_item_id'] ?? 0) > 0) {
                    throw new QuickReceiptException('pos_return_tracking', 'Část položky se šarží nebo sériovým číslem vraťte v účetnictví.', 409);
                }
                if ($item['duration_minutes'] !== null) {
                    $item['duration_minutes'] = (int) round((int) $item['duration_minutes'] * $quantity / $initialQuantity);
                }
                $item['quantity'] = self::quantity($quantity);
            }
            $picked[$id] = $item;
        }
        if (count($picked) !== count($selected)) {
            throw QuickReceiptException::validation('Položka nepatří k původní účtence.', 'items');
        }

        if ($partial) {
            $pdo = $this->db->pdo();
            $dimensions = $pdo->prepare("SELECT 1 FROM document_dimensions
                WHERE supplier_id = ? AND doc_type = 'invoice' AND doc_id = ? AND item_no > 0
                UNION ALL SELECT 1 FROM document_dimension_splits
                WHERE supplier_id = ? AND doc_type = 'invoice' AND doc_id = ? AND item_no > 0 LIMIT 1");
            $dimensions->execute([$supplierId, $invoice['id'], $supplierId, $invoice['id']]);
            if ($dimensions->fetchColumn() !== false) {
                throw new QuickReceiptException('pos_return_dimensions', 'Částečnou vratku položek s účetními dimenzemi dokončete v účetnictví.', 409);
            }
        }

        $invoice['items'] = array_values($picked);
        return [$partial, $last];
    }

    private function assertMethod(int $supplierId, string $original, string $channel, int|false|null $registerId): void
    {
        if ($channel !== 'bank_transfer' && $channel !== $original) {
            throw QuickReceiptException::validation('Použijte původní způsob úhrady nebo převod.', 'channel');
        }
        if ($channel !== 'cash') {
            return;
        }
        if (!RefundDocument::enabledForSupplier($this->db->pdo(), $supplierId)) {
            throw new QuickReceiptException('pos_return_cash_disabled', 'V nastavení firmy nejsou povoleny hotovostní vratky.', 409);
        }
        $register = $registerId ? $this->registers->find($supplierId, $registerId) : null;
        if ($register === null || !$register['is_active'] || $register['currency_code'] !== 'CZK') {
            throw QuickReceiptException::validation('Vyberte aktivní korunovou pokladnu.', 'cash_register_id');
        }
    }

    private static function returnable(array $receipt, array $invoice, array $credits): bool
    {
        if (!empty($receipt['split_payment'])) {
            return false;
        }

        if ($receipt['channel'] === 'stored_value' || $invoice['invoice_type'] !== 'invoice'
            || $invoice['status'] !== self::COMPLETED || $invoice['currency'] !== 'CZK'
            || (float) $invoice['amount_to_pay'] <= 0) {
            return false;
        }
        foreach ($credits as $credit) {
            if ($credit['status'] !== 'cancelled' && ($credit['channel'] === null || $credit['status'] !== self::COMPLETED)) {
                return false;
            }
        }
        return true;
    }

    private static function returnableItem(array $item): bool
    {
        return !InvoiceItemKind::isText($item) && (float) $item['quantity'] > 0;
    }

    private static function fingerprint(array $invoice): string
    {
        $items = array_map(static fn (array $item): array => [
            (int) $item['id'], (string) $item['description'], (string) $item['quantity'],
            (string) $item['unit_price_without_vat'], (string) $item['vat_rate_snapshot'],
            (int) ($item['stock_item_id'] ?? 0), (int) ($item['warehouse_id'] ?? 0),
        ], $invoice['items']);
        return hash('sha256', json_encode([
            EetValues::amount((string) $invoice['amount_to_pay']), $invoice['payment_method'],
            (int) $invoice['cash_register_id'], (int) $invoice['parent_invoice_id'], $items,
        ], JSON_THROW_ON_ERROR));
    }

    private static function thousandths(string $quantity): int
    {
        return (int) round((float) $quantity * 1000);
    }

    private static function quantity(int $thousandths): string
    {
        return number_format($thousandths / 1000, 3, '.', '');
    }

    private static function notFound(): QuickReceiptException
    {
        return new QuickReceiptException('receipt_not_found', 'Rychlá účtenka nebo její vratka nebyla nalezena.', 404);
    }
}
