<?php

declare(strict_types=1);

namespace MyInvoice\Service\Invoice;

use PDO;

final class InvoiceCancellationRecord
{
    /** @param array<string,mixed> $invoice */
    public static function create(PDO $pdo, array $invoice, int $userId, string $reason): int
    {
        $stmt = $pdo->prepare(
            'INSERT INTO invoices
               (invoice_type, parent_invoice_id, client_id, project_id, supplier_id, branding_profile_id,
                issue_date, tax_date, due_date, currency_id, language,
                note_above_items, revenue_category_id, status, created_by)
             VALUES ("cancellation", ?, ?, ?, ?, ?, CURDATE(), NULL, CURDATE(), ?, ?, ?, ?, "issued", ?)'
        );
        $stmt->execute([
            $invoice['id'],
            $invoice['client_id'],
            $invoice['project_id'],
            (int) $invoice['supplier_id'],
            $invoice['branding_profile_id'] ?? null,
            (int) $invoice['currency_id'],
            $invoice['language'],
            $reason !== '' ? "Storno faktury {$invoice['varsymbol']}: $reason" : null,
            $invoice['revenue_category_id'] ?? null,
            $userId,
        ]);
        $id = (int) $pdo->lastInsertId();
        InvoiceIssuer::record($pdo, $id, $userId);
        return $id;
    }
}
