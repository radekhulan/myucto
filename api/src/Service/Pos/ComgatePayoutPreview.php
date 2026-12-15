<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pos;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Mobile\QuickReceiptException;
use PDO;

final class ComgatePayoutPreview
{
    public function __construct(private readonly Connection $db) {}

    public function preview(int $supplierId, ?int $deviceId, string $content): array
    {
        $statement = ComgatePayoutCsv::parse($content);
        $pdo = $this->db->pdo();
        if ($deviceId !== null) {
            $device = $pdo->prepare('SELECT id FROM eet_devices WHERE supplier_id = ? AND id = ?');
            $device->execute([$supplierId, $deviceId]);
            if ($device->fetchColumn() === false) {
                throw new QuickReceiptException('pos_payout_invalid_device', 'Vyberte pokladní zařízení této firmy.');
            }
        }

        $transactionCounts = [];
        foreach ($statement['rows'] as $row) {
            if ($row['kind'] === 'payment') {
                $id = $row['transaction_id'];
                $transactionCounts[$id] = ($transactionCounts[$id] ?? 0) + 1;
            }
        }
        $attempts = $this->attempts($supplierId, $deviceId, array_keys($transactionCounts));
        $matched = 0;
        foreach ($statement['rows'] as &$row) {
            $id = $row['transaction_id'];
            $attempt = $row['kind'] === 'payment' && $transactionCounts[$id] === 1 ? ($attempts[$id] ?? null) : null;
            $row['status'] = match (true) {
                $row['kind'] !== 'payment' => $row['kind'],
                $transactionCounts[$id] > 1 => 'duplicate',
                $attempt === null => 'unmatched',
                $statement['currency'] !== 'CZK' => 'currency_mismatch',
                $row['gross'] !== (int) $attempt['amount_cents'] => 'amount_mismatch',
                $attempt['status'] === 'completed' && $attempt['invoice_id'] !== null => 'matched',
                in_array($attempt['status'], ['paid', 'completed'], true) => 'pending_receipt',
                default => 'unconfirmed',
            };
            $row['invoice_id'] = $row['status'] === 'matched' ? (int) $attempt['invoice_id'] : null;
            $row['invoice_number'] = $row['status'] === 'matched' ? $attempt['invoice_number'] : null;
            $row['device_name'] = $attempt['device_name'] ?? null;
            $row['recorded_amount'] = $attempt !== null ? (int) $attempt['amount_cents'] : null;
            $matched += (int) ($row['status'] === 'matched');
        }
        unset($row);
        return $statement + ['matched_count' => $matched];
    }

    private function attempts(int $supplierId, ?int $deviceId, array $transactionIds): array
    {
        if ($transactionIds === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($transactionIds), '?'));
        $scope = $deviceId === null ? '' : ' AND a.device_id = ?';
        $query = $this->db->pdo()->prepare("SELECT a.provider_transaction_id, a.status, a.amount_cents,
                device.name AS device_name, invoice.id AS invoice_id, invoice.varsymbol AS invoice_number
            FROM pos_terminal_attempts a
            LEFT JOIN eet_devices device ON device.supplier_id = a.supplier_id AND device.id = a.device_id
            LEFT JOIN quick_receipts receipt ON receipt.supplier_id = a.supplier_id AND receipt.id = a.receipt_id
            LEFT JOIN invoices invoice ON invoice.supplier_id = receipt.supplier_id AND invoice.id = receipt.invoice_id
            WHERE a.supplier_id = ? AND a.provider_transaction_id IN ({$placeholders}){$scope}");
        $params = [$supplierId, ...$transactionIds];
        if ($deviceId !== null) {
            $params[] = $deviceId;
        }
        $query->execute($params);
        return $query->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    }
}
