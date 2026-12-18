<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Activation;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Service\Stats\StatsRecomputer;
use MyInvoice\Service\Invoice\SnapshotBuilder;
use MyInvoice\Service\Migration\OssMigrationPolicy;
use MyInvoice\Service\Migration\Shared\MigratedDocumentItem;
use MyInvoice\Service\Migration\Shared\MigratedDocumentWriter;
use MyInvoice\Service\Migration\Shared\MigratedIssuedDocument;
use MyInvoice\Service\Migration\Shared\MigratedPurchaseDocument;

final class OpeningItemWriter
{
    private const LABEL = 'Převzato z počátečních stavů';

    public function __construct(
        private readonly Connection $db,
        private readonly MigratedDocumentWriter $writer,
        private readonly SnapshotBuilder $snapshots,
        private readonly StatsRecomputer $stats,
    ) {}

    public function insert(
        int $supplierId, string $kind, array $row, int $partnerId, array $opening, int $vatRate, int $userId,
    ): int {
        $pdo = $this->db->pdo();
        $total = $row['total'];
        $paid = $row['paid'];
        $paidOn = (new \DateTimeImmutable($opening['entry_date']))->modify('-1 day')->format('Y-m-d');
        $paidAt = $row['remaining'] === 0.0 ? $paidOn : null;
        $fx = $row['currency'] === 'CZK' ? null : $row['rate'];
        if ($kind === 'issued') {
            $type = 'invoice';
            $snapshot = $this->snapshots->build($partnerId, $row['currency_id'], $supplierId, vatDate: $row['tax_date']);
            $id = $this->writer->insertIssued(new MigratedIssuedDocument(
                supplierId: $supplierId,
                invoiceType: $row['advance'] ? 'proforma' : 'invoice',
                clientId: $partnerId,
                varsymbol: $row['number'],
                issueDate: $row['issue_date'],
                taxDate: $row['tax_date'],
                dueDate: $row['due_date'],
                currencyId: $row['currency_id'],
                exchangeRate: $fx,
                pricesIncludeVat: false,
                reverseCharge: false,
                noteAboveItems: null,
                noteBelowItems: self::LABEL,
                clientSnapshot: self::json($snapshot['client']),
                totalWithoutVat: $total,
                totalVat: 0.0,
                totalWithVat: $total,
                rounding: 0.0,
                status: $paidAt === null ? 'sent' : 'paid',
                createdBy: $userId,
                paymentVariableSymbol: $row['vs'] !== '' ? $row['vs'] : null,
                paidTotal: $paid,
                paidAt: $paidAt,
                supplierSnapshot: self::json($snapshot['supplier']),
                czkSnapshot: $fx !== null ? [
                    'import_total_without_vat_czk' => round($total * $fx, 2),
                    'import_total_vat_czk' => 0.0,
                    'import_total_with_vat_czk' => round($total * $fx, 2),
                    'import_amount_to_pay_czk' => round($total * $fx, 2),
                ] : [],
            ));
            $this->writer->insertIssuedItems($id, [
                MigratedDocumentItem::issued(self::LABEL, 1.0, 'ks', $total, $vatRate, 0.0, $total, 0.0, $total, null, OssMigrationPolicy::DOMESTIC_COLUMNS),
            ]);
            if ($paid > 0.0) {
                $pdo->prepare(
                    "INSERT INTO invoice_payments
                        (supplier_id, invoice_id, paid_on, amount, currency, variable_symbol, note, source, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 'legacy', ?)"
                )->execute([$supplierId, $id, $paidOn, $paid, $row['currency'], $row['vs'] ?: null, self::LABEL, $userId]);
            }
        } else {
            $type = 'purchase_invoice';
            $snapshot = $this->snapshots->clientSnapshotFor($partnerId);
            $numberKey = self::json([$partnerId, mb_strtolower($row['number']), $row['issue_date']]);
            $id = $this->writer->insertPurchase(new MigratedPurchaseDocument(
                supplierId: $supplierId,
                vendorId: $partnerId,
                vendorIsVatPayer: !empty($snapshot['is_vat_payer']),
                varsymbol: 'PS' . substr(hash('sha256', $numberKey), 0, 18),
                vendorInvoiceNumber: $row['number'],
                documentKind: $row['advance'] ? 'advance' : 'invoice',
                issueDate: $row['issue_date'],
                taxDate: $row['tax_date'],
                dueDate: $row['due_date'],
                receivedAt: $row['issue_date'],
                receivedAtSource: 'import',
                currencyId: $row['currency_id'],
                exchangeRate: $fx,
                pricesIncludeVat: false,
                reverseCharge: false,
                vendorSnapshot: self::json($snapshot),
                totalWithoutVat: $total,
                totalVat: 0.0,
                totalWithVat: $total,
                rounding: 0.0,
                status: $paidAt === null ? 'received' : 'paid',
                vatDeduction: 'none',
                noteAboveItems: null,
                noteBelowItems: self::LABEL,
                createdBy: $userId,
                paymentVariableSymbol: $row['vs'] !== '' ? $row['vs'] : null,
                paidAt: $paidAt,
            ));
            $this->writer->insertPurchaseItems($id, [
                MigratedDocumentItem::purchase(self::LABEL, 1.0, 'ks', $total, $vatRate, 0.0, $total, 0.0, $total, 'mimo'),
            ]);
            if ($paid > 0.0) {
                $pdo->prepare('UPDATE purchase_invoices SET settled_outside_amount = ? WHERE supplier_id = ? AND id = ?')
                    ->execute([$paid, $supplierId, $id]);
            }
        }
        $pdo->prepare(
            'INSERT INTO journal_entry_document_links
                (supplier_id, entry_id, doc_type, doc_id, note, created_by, opening_account_id, opening_fx_rate, opening_amount)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$supplierId, $opening['id'], $type, $id, OpeningBalanceDocuments::NOTE, $userId, $row['account_id'], $fx, round(($row['advance'] ? $paid : $row['remaining']) * $row['rate'], 2)]);
        return $id;
    }

    public function refreshClientStats(array $clientIds): void
    {
        $pdo = $this->db->pdo();
        $outer = $pdo->inTransaction();
        try {
            TransactionFailure::retrying($pdo, fn () => $this->stats->recomputeMany($clientIds));
        } catch (\Throwable $e) {
            if ($outer && TransactionFailure::aborted($e)) {
                throw $e;
            }
            error_log('Přepočet statistik po převzetí počátečních stavů selhal: ' . $e->getMessage());
        }
    }

    private static function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
