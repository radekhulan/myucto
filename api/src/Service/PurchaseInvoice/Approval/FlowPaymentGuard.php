<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice\Approval;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Support\Sql\PayablePredicate;
use MyInvoice\Service\Integration\WebhookEvents;
use PDO;

final class FlowPaymentGuard
{
    public function __construct(private readonly Connection $db) {}

    private const HASH = "CONVERT(SHA2(JSON_ARRAY(pi.id,pi.vendor_id,pi.vendor_invoice_number,pi.currency_id,pi.total_with_vat,
        pi.amount_to_pay,pi.rounding,pi.payment_account_number,pi.payment_bank_code,pi.payment_iban,pi.payment_bic,
        pi.payment_variable_symbol,pi.payment_constant_symbol,pi.payment_method,pi.pdf_path,pi.pdf_uploaded_at),256) USING ascii) COLLATE ascii_bin";

    private const CURRENT = 'pr.supplier_id = pi.supplier_id AND pr.purchase_invoice_id = pi.id
        AND pr.round = (SELECT MAX(last_run.round) FROM purchase_approval_workflow_runs last_run
            WHERE last_run.supplier_id = pi.supplier_id AND last_run.purchase_invoice_id = pi.id)';

    public static function managed(Connection $db, int $supplierId): bool
    {
        if (!$db->hasTable('purchase_approval_workflow_settings')) return false;
        $stmt = $db->pdo()->prepare("SELECT JSON_VALUE(configuration, '$.managed') FROM purchase_approval_workflow_settings WHERE supplier_id = ?");
        $stmt->execute([$supplierId]);
        return (bool) $stmt->fetchColumn();
    }

    public static function allowedSql(bool $order = false): string
    {
        $same = $order ? ' AND poi.flow_release_version IS NOT NULL AND poi.flow_release_version = pr.release_version' : '';
        return 'NOT EXISTS (SELECT 1 FROM purchase_approval_workflow_runs pr WHERE ' . self::CURRENT .
            " AND pr.hold_payment = 1 AND NOT (pr.status = 'approved' AND pi.approval_status = 'approved'
                AND pi.status IN ('received','booked') AND pi.payment_method = 'bank_transfer'
                " . PayablePredicate::excludeAdvanceVatDocument() . " AND pr.release_version IS NOT NULL AND pr.release_version = " . self::HASH . $same . '))';
    }

    public function review(int $supplierId, int $invoiceId, bool $lock = false): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT pr.id, pr.release_version, pr.released_at, pr.released_by,
            ' . self::HASH . " AS version, pi.status, pi.payment_method, pi.document_kind, pi.amount_to_pay,
            pi.payment_account_number, pi.payment_bank_code, pi.payment_iban, pi.payment_variable_symbol,
            (SELECT code FROM currencies WHERE id = pi.currency_id AND supplier_id = pi.supplier_id) AS currency
            FROM purchase_invoices pi JOIN purchase_approval_workflow_runs pr ON " . self::CURRENT .
            " WHERE pi.supplier_id = ? AND pi.id = ? AND pr.hold_payment = 1 AND pr.status = 'approved'
                AND pi.approval_status = 'approved'" . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId, $invoiceId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || !in_array($row['status'], ['received', 'booked'], true)
            || $row['payment_method'] !== 'bank_transfer' || $row['document_kind'] === 'tax_document'
            || (float) $row['amount_to_pay'] <= 0) return null;
        return [
            'run_id' => (int) $row['id'], 'version' => $row['version'],
            'released' => $row['version'] === $row['release_version'],
            'changed' => $row['release_version'] !== null && $row['version'] !== $row['release_version'],
            'account' => $row['payment_iban'] ?: ($row['payment_account_number'] ? $row['payment_account_number'] . '/' . $row['payment_bank_code'] : null),
            'amount' => (float) $row['amount_to_pay'], 'currency' => $row['currency'], 'symbol' => $row['payment_variable_symbol'],
            'has_account' => !empty($row['payment_iban']) || (!empty($row['payment_account_number']) && !empty($row['payment_bank_code'])),
            'released_by' => $row['released_by'], 'released_at' => $row['released_at'],
        ];
    }

    public function change(int $supplierId, int $invoiceId, int $actor, array $input): array
    {
        $pdo = $this->db->pdo();
        $review = $this->review($supplierId, $invoiceId, true);
        $release = $input['release'] ?? null;
        if (!$pdo->inTransaction() || $review === null || $actor <= 0 || !is_bool($release)
            || $review['version'] !== ($input['version'] ?? null) || $review['run_id'] !== ($input['run_id'] ?? null)
            || $release === $review['released'] || ($release && !$review['has_account'])) {
            throw new PurchaseApprovalException('payment_review_changed', 'Obnovte doklad a ověřte jeho platební údaje.', 409);
        }
        $stmt = $pdo->prepare('UPDATE purchase_approval_workflow_runs
            SET released_by = ?, released_at = IF(? = 1, NOW(), NULL), release_version = ?
            WHERE supplier_id = ? AND purchase_invoice_id = ? AND id = ?');
        $stmt->execute([$release ? $actor : null, (int) $release, $release ? $review['version'] : null,
            $supplierId, $invoiceId, $review['run_id']]);
        if (self::managed($this->db, $supplierId)) {
            WebhookEvents::enqueue($pdo, $supplierId, WebhookEvents::PURCHASE_FLOW, [
                'purchase_invoice_id' => $invoiceId, 'run_id' => $review['run_id'],
                'status' => $release ? 'payment_released' : 'payment_held',
            ]);
        }
        return $this->review($supplierId, $invoiceId, true) ?? throw new PurchaseApprovalException('payment_review_changed', 'Obnovte doklad.', 409);
    }

    public function qrAllowed(int $supplierId, int $invoiceId): bool
    {
        $stmt = $this->db->pdo()->prepare("SELECT 1 FROM purchase_invoices pi
            WHERE pi.supplier_id = ? AND pi.id = ? AND " . self::allowedSql() .
            " AND NOT (pi.status IN ('draft','cancelled') AND EXISTS (
                SELECT 1 FROM purchase_approval_workflow_settings s WHERE s.supplier_id = pi.supplier_id
                AND JSON_VALUE(s.configuration, '$.managed') = 1 AND JSON_VALUE(s.configuration, '$.hold_payment') = 1))");
        $stmt->execute([$supplierId, $invoiceId]);
        return (bool) $stmt->fetchColumn();
    }

    public function versions(int $supplierId, array $ids, bool $lock = false): array
    {
        if (!$ids) return [];
        $out = [];
        foreach (array_chunk(array_unique($ids), 500) as $batch) {
            $in = implode(',', array_fill(0, count($batch), '?'));
            $stmt = $this->db->pdo()->prepare('SELECT pi.id, pr.release_version FROM purchase_invoices pi
                LEFT JOIN purchase_approval_workflow_runs pr ON ' . self::CURRENT . " AND pr.hold_payment = 1
                WHERE pi.supplier_id = ? AND pi.id IN ($in) AND pi.status IN ('received','booked') " .
                PayablePredicate::excludeAdvanceVatDocument() . ' AND ' . self::allowedSql() . ($lock ? ' FOR UPDATE' : ''));
            $stmt->execute([$supplierId, ...$batch]);
            $out += $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        return $out;
    }

    public function orderAllowed(int $supplierId, int $orderId): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT 1 FROM payment_orders po
            JOIN payment_order_items poi ON poi.payment_order_id = po.id
            LEFT JOIN purchase_invoices pi ON pi.supplier_id = po.supplier_id AND pi.id = poi.purchase_invoice_id
            WHERE po.supplier_id = ? AND po.id = ? AND ((pi.id IS NULL AND poi.flow_release_version IS NOT NULL)
                OR NOT (' . self::allowedSql(true) . ')) LIMIT 1');
        $stmt->execute([$supplierId, $orderId]);
        return !$stmt->fetchColumn();
    }
}
